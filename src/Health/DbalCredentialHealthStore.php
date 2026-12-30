<?php

declare(strict_types=1);

namespace Nowo\SlackKitBundle\Health;

use Closure;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Connections\PrimaryReadReplicaConnection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use InvalidArgumentException;
use Nowo\CredentialHealthContract\FailureCategory;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use Psr\Log\NullLogger;
use SensitiveParameter;
use Throwable;

use function is_numeric;
use function is_string;
use function preg_match;

/**
 * The DBAL outcome store (1.14): one row per credential in its own table (default `slack_kit_credential_health`).
 *
 * Connection (audit ZRB-H1): a dedicated session on the configured connection's database ({@see CredentialHealthConnection}),
 * so health writes never join, lock for or abort a transaction of the host. With an explicit `health.connection` (or
 * when no dedicated session can be built) the configured connection is shared: writes are skipped while it is inside a
 * transaction or does not commit by itself (`auto_commit: false`, a server session with `autocommit=0`), and the
 * report's read runs in a savepoint.
 *
 * Writes (REQ-RUNTIME-003, MySQL / MariaDB rule): a plain non-locking `SELECT` of the row first; PHP decides whether a
 * write is due (the same outcome only when the stored one is a minute old, an outcome change always), so a throttled
 * call is one read and no lock. A due write is a conditional `UPDATE` (the same conditions in SQL, so concurrent
 * writers stay correct) or, for a first outcome, an `INSERT` whose duplicate-key failure (a concurrent first write)
 * reads the row again. Every statement autocommits on its own (on MySQL / MariaDB also when an init command turned the
 * server session's autocommit off: 1.14.3); on PostgreSQL it runs in its own short transaction with
 * `SET LOCAL lock_timeout` ({@see self::LOCK_TIMEOUT}), and on MySQL / MariaDB the dedicated session's
 * `innodb_lock_wait_timeout` is {@see self::MYSQL_LOCK_WAIT_TIMEOUT} s (before the session check, for each write only,
 * restoring the previous value: 1.14.2), so a write never hangs a request. Failures
 * are thrown to the recorder, which logs them. Dates are Unix seconds (BIGINT) on every platform. Stateless: nothing
 * is kept between calls but the connection.
 */
final readonly class DbalCredentialHealthStore implements CredentialHealthStoreInterface, ForgettableCredentialHealthStoreInterface
{
    /** Default table name. */
    public const DEFAULT_TABLE = 'slack_kit_credential_health';

    /** Table name format (`health.table`). */
    public const TABLE_PATTERN = '/^[a-z][a-z0-9_]{0,62}$/';

    /** Savepoint name of the report's read inside a transaction of a shared connection. */
    public const SAVEPOINT = 'nowo_slack_kit_health';

    /** PostgreSQL `lock_timeout` of a health write. */
    public const LOCK_TIMEOUT = '2s';

    /** MySQL / MariaDB `innodb_lock_wait_timeout` (seconds) of the dedicated session, set before each write (1.14.1). */
    public const MYSQL_LOCK_WAIT_TIMEOUT = 2;

    private const COLUMNS = 'credential_key, last_success_at, last_failure_at, failure_category, failure_status_class, failure_code, transport_failures, revoked_at, revoked_code';

    private CredentialHealthConnection $connections;

    /**
     * @param Connection $connection DBAL connection of the table (`health.connection`, default the default connection)
     * @param string $table table name (`health.table`)
     * @param bool $dedicated whether to write on a dedicated session of that connection's database (false when
     *                        `health.connection` is set explicitly: that connection is used as is)
     * @param LoggerInterface $logger PSR-3 logger (skipped writes)
     * @param (Closure(Connection): ?string)|null $sessionId server session id of a connection (tests; default
     *                                                       {@see CredentialHealthConnection::sessionId()})
     *
     * @throws InvalidArgumentException when the table name is malformed
     */
    public function __construct(
        Connection $connection,
        private string $table = self::DEFAULT_TABLE,
        bool $dedicated = false,
        private LoggerInterface $logger = new NullLogger(),
        ?Closure $sessionId = null,
    ) {
        if (preg_match(self::TABLE_PATTERN, $table) !== 1) {
            throw new InvalidArgumentException('Invalid Slack Kit credential health table name.');
        }
        $this->connections = new CredentialHealthConnection($connection, $dedicated, $sessionId);
    }

    /**
     * The connection holder (the configured connection and the session the store uses).
     */
    public function connections(): CredentialHealthConnection
    {
        return $this->connections;
    }

    /**
     * Adds the table to a schema (ORM `postGenerateSchema`, tests, `doctrine:migrations:diff`).
     */
    public function defineSchema(Schema $schema): void
    {
        if ($schema->hasTable($this->table)) {
            return;
        }
        $table = $schema->createTable($this->table);
        $table->addColumn('credential_key', 'string', ['length' => 64]);
        $table->addColumn('last_success_at', 'bigint', ['notnull' => false]);
        $table->addColumn('last_failure_at', 'bigint', ['notnull' => false]);
        $table->addColumn('failure_category', 'string', ['length' => 16, 'notnull' => false]);
        $table->addColumn('failure_status_class', 'string', ['length' => 4, 'notnull' => false]);
        $table->addColumn('failure_code', 'string', ['length' => 64, 'notnull' => false]);
        $table->addColumn('transport_failures', 'integer', ['default' => 0]);
        $table->addColumn('revoked_at', 'bigint', ['notnull' => false]);
        $table->addColumn('revoked_code', 'string', ['length' => 64, 'notnull' => false]);
        $table->addColumn('updated_at', 'bigint');
        $table->setPrimaryKey(['credential_key']);
    }

    /**
     * The table name.
     */
    public function table(): string
    {
        return $this->table;
    }

    /**
     * Writes the success at once after a failure, or after a revocation older than the call; else at most once a minute.
     * A success clears the revocation only when its call started after it (audit ZRB-L3): a call in flight when the
     * token was revoked never hides the revocation. A reinstall or a rotation is covered by the first call of the new
     * token, which starts after the revocation.
     */
    public function recordSuccess(string $key, DateTimeImmutable $at, ?DateTimeImmutable $startedAt = null): void
    {
        $connection = $this->writable();
        if (!$connection instanceof Connection) {
            return;
        }
        $now     = $at->getTimestamp();
        $started = ($startedAt ?? $at)->getTimestamp();
        $row     = $this->find($connection, $key);
        if (!$row instanceof CredentialHealthRow) {
            if ($this->insert($connection, ['credential_key' => $key, 'last_success_at' => $now, 'transport_failures' => 0, 'updated_at' => $now])) {
                return;
            }
            $row = $this->find($connection, $key);
        }
        if ($row instanceof CredentialHealthRow && !self::successDue($row, $now, $started)) {
            return;
        }
        // revoked_code is assigned before revoked_at: MySQL evaluates SET assignments left to right.
        $this->statement(
            $connection,
            'UPDATE ' . $this->table . ' SET last_success_at = ?, transport_failures = 0,'
            . ' revoked_code = CASE WHEN revoked_at < ? THEN NULL ELSE revoked_code END,'
            . ' revoked_at = CASE WHEN revoked_at < ? THEN NULL ELSE revoked_at END, updated_at = ?'
            . ' WHERE credential_key = ? AND (last_success_at IS NULL OR last_success_at <= ?'
            . ' OR (last_failure_at IS NOT NULL AND last_failure_at >= last_success_at) OR revoked_at < ?)',
            [$now, $started, $started, $now, $key, $now - self::THROTTLE_SECONDS, $started],
            [
                ParameterType::INTEGER, ParameterType::INTEGER, ParameterType::INTEGER, ParameterType::INTEGER, ParameterType::STRING,
                ParameterType::INTEGER, ParameterType::INTEGER,
            ],
        );
    }

    /**
     * Writes the failure at once after a success or another failure category or code, else at most once a minute.
     */
    public function recordFailure(string $key, FailureCategory $category, ?string $statusClass, #[SensitiveParameter] ?string $code, DateTimeImmutable $at): void
    {
        $connection = $this->writable();
        if (!$connection instanceof Connection) {
            return;
        }
        $now       = $at->getTimestamp();
        $transport = $category === FailureCategory::Transport ? 1 : 0;
        $row       = $this->find($connection, $key);
        if (!$row instanceof CredentialHealthRow) {
            $inserted = $this->insert($connection, [
                'credential_key'       => $key,
                'last_failure_at'      => $now,
                'failure_category'     => $category->value,
                'failure_status_class' => $statusClass,
                'failure_code'         => $code,
                'transport_failures'   => $transport,
                'updated_at'           => $now,
            ]);
            if ($inserted) {
                return;
            }
            $row = $this->find($connection, $key);
        }
        if ($row instanceof CredentialHealthRow && !self::failureDue($row, $category, $code, $now)) {
            return;
        }
        $this->statement(
            $connection,
            'UPDATE ' . $this->table . ' SET last_failure_at = ?, failure_category = ?, failure_status_class = ?, failure_code = ?,'
            . ' transport_failures = transport_failures * ? + ?, updated_at = ?'
            . ' WHERE credential_key = ? AND (last_failure_at IS NULL OR last_failure_at <= ?'
            . ' OR (last_success_at IS NOT NULL AND last_success_at > last_failure_at)'
            . ' OR failure_category IS NULL OR failure_category <> ? OR COALESCE(failure_code, ?) <> ?)',
            [$now, $category->value, $statusClass, $code, $transport, $transport, $now, $key, $now - self::THROTTLE_SECONDS, $category->value, '', $code ?? ''],
            [
                ParameterType::INTEGER, ParameterType::STRING, ParameterType::STRING, ParameterType::STRING, ParameterType::INTEGER,
                ParameterType::INTEGER, ParameterType::INTEGER, ParameterType::STRING, ParameterType::INTEGER, ParameterType::STRING,
                ParameterType::STRING, ParameterType::STRING,
            ],
        );
    }

    /**
     * Sets the revocation when none is recorded (inserting the row when the credential has no outcome yet): true for
     * the one caller whose write made the transition.
     */
    public function markRevoked(string $key, #[SensitiveParameter] string $code, DateTimeImmutable $at): bool
    {
        $connection = $this->writable();
        if (!$connection instanceof Connection) {
            return false;
        }
        $now = $at->getTimestamp();
        $row = $this->find($connection, $key);
        if ($row instanceof CredentialHealthRow && $row->revokedAt !== null) {
            return false;
        }
        if (!$row instanceof CredentialHealthRow
            && $this->insert($connection, ['credential_key' => $key, 'transport_failures' => 0, 'revoked_at' => $now, 'revoked_code' => $code, 'updated_at' => $now])) {
            return true;
        }

        return $this->statement(
            $connection,
            'UPDATE ' . $this->table . ' SET revoked_at = ?, revoked_code = ?, updated_at = ? WHERE credential_key = ? AND revoked_at IS NULL',
            [$now, $code, $now, $key],
            [ParameterType::INTEGER, ParameterType::STRING, ParameterType::INTEGER, ParameterType::STRING],
        ) === 1;
    }

    /**
     * Deletes a credential's row (1.14.1: new app credentials were saved, the old outcome no longer describes them).
     */
    public function forget(string $key): void
    {
        $connection = $this->writable();
        if ($connection instanceof Connection) {
            $this->statement($connection, 'DELETE FROM ' . $this->table . ' WHERE credential_key = ?', [$key], [ParameterType::STRING]);
        }
    }

    /**
     * Every row, in one `SELECT` (in a savepoint inside a transaction of a shared connection, so a failure never
     * aborts it).
     *
     * @return iterable<CredentialHealthRow>
     */
    public function rows(): iterable
    {
        $connection = $this->connections->get();
        if ($this->connections->separateSession() === false) {
            // The dedicated connection reported the host's session (1.14.2): read under the shared rules.
            $connection = $this->connections->configured();
        }
        $sql = 'SELECT ' . self::COLUMNS . ' FROM ' . $this->table . ' ORDER BY credential_key';
        if (!$connection->isTransactionActive()) {
            $rows = $this->autocommitting($connection, static fn (Connection $c): array => $c->fetchAllAssociative($sql));
        } else {
            $connection->createSavepoint(self::SAVEPOINT);
            try {
                $rows = $connection->fetchAllAssociative($sql);
            } catch (Throwable $failure) {
                $connection->rollbackSavepoint(self::SAVEPOINT);

                throw $failure;
            }
            $connection->releaseSavepoint(self::SAVEPOINT);
        }
        foreach ($rows as $row) {
            yield self::row($row);
        }
    }

    /**
     * Whether a success must be written over the stored row.
     */
    public static function successDue(CredentialHealthRow $row, int $now, int $startedAt): bool
    {
        return $row->lastSuccessAt === null
            || $row->lastSuccessAt <= $now - self::THROTTLE_SECONDS
            || ($row->lastFailureAt !== null && $row->lastFailureAt >= $row->lastSuccessAt)
            || ($row->revokedAt !== null && $row->revokedAt < $startedAt);
    }

    /**
     * Whether a failure must be written over the stored row.
     */
    public static function failureDue(CredentialHealthRow $row, FailureCategory $category, #[SensitiveParameter] ?string $code, int $now): bool
    {
        return $row->lastFailureAt === null
            || $row->lastFailureAt <= $now - self::THROTTLE_SECONDS
            || ($row->lastSuccessAt !== null && $row->lastSuccessAt > $row->lastFailureAt)
            || $row->failureCategory !== $category->value
            || ($row->failureCode ?? '') !== ($code ?? '');
    }

    /**
     * The connection to write on, or null (logged) when it is shared with the host and inside a transaction, or when
     * the dedicated connection turned out to be the host's session (1.14.2, audit ZRD-L1).
     */
    private function writable(): ?Connection
    {
        $connection = $this->connections->get();
        $separate   = $this->connections->separateSession();
        if ($separate === false) {
            $this->refuseSameSession();

            return null;
        }
        if ($connection->isTransactionActive() || ($separate !== true && !$this->commitsByItself($connection))) {
            $this->skip();

            return null;
        }

        return $connection;
    }

    /**
     * Whether a write on a connection not confirmed to be another session than the host's would be committed at once
     * and alone (1.14.3): DBAL in auto-commit mode, no transaction open in the server session (also one DBAL does not
     * know of) and, on MySQL / MariaDB, its autocommit on. A dedicated session with autocommit off and certainly no
     * transaction open is accepted: {@see self::autocommitting()} turns it on for each statement.
     */
    private function commitsByItself(Connection $connection): bool
    {
        if (!$connection->isAutoCommit()) {
            return false;
        }
        $open = ServerSession::transactionOpen($connection);
        if ($open === true) {
            return false;
        }

        return !$connection->getDatabasePlatform() instanceof AbstractMySQLPlatform
            || self::autocommit($connection)
            || ($open === false && !$this->connections->isShared());
    }

    /**
     * The server session's autocommit (MySQL / MariaDB); an unreadable value counts as on, the server's default.
     */
    private static function autocommit(Connection $connection): bool
    {
        $autocommit = $connection->fetchOne('SELECT @@SESSION.autocommit');

        return !is_numeric($autocommit) || (int) $autocommit !== 0;
    }

    /**
     * Logs a write skipped because it could join a transaction or stay uncommitted.
     */
    private function skip(): void
    {
        // Once per process at notice (a configuration to fix), then at debug: never a log line per Slack call.
        $this->logger->log(
            $this->connections->firstSkip() ? LogLevel::NOTICE : LogLevel::DEBUG,
            'Slack credential health outcome skipped: the health connection is inside a transaction or does not commit by itself (set health.connection to a connection with autocommit on that the application does not wrap in transactions).',
        );
    }

    /**
     * Logs a write refused because the dedicated connection reported the host's session: once per check at warning
     * (the host's session must never be written on), then at debug.
     */
    private function refuseSameSession(): void
    {
        $this->logger->log(
            $this->connections->firstSameSession() ? LogLevel::WARNING : LogLevel::DEBUG,
            'Slack credential health outcome not written: the dedicated health connection reported the same database session as the configured connection.',
        );
    }

    /**
     * The stored row of a credential, by a plain (non-locking) read.
     */
    private function find(Connection $connection, string $key): ?CredentialHealthRow
    {
        $sql = 'SELECT ' . self::COLUMNS . ' FROM ' . $this->table . ' WHERE credential_key = ?';
        $row = $this->autocommitting($connection, static fn (Connection $c): array|false => $c->fetchAssociative($sql, [$key], [ParameterType::STRING]));

        return $row !== false ? self::row($row) : null;
    }

    /**
     * Inserts a first row; false when a concurrent writer inserted it first (duplicate key) or the write was refused.
     *
     * @param array<string, int|string|null> $row
     */
    private function insert(Connection $connection, #[SensitiveParameter] array $row): bool
    {
        $table = $this->table;
        try {
            return $this->atomically($connection, static fn (Connection $c): int => (int) $c->insert($table, $row)) !== null;
        } catch (UniqueConstraintViolationException) {
            return false;
        }
    }

    /**
     * One write statement; the number of rows it changed, null when the write was refused.
     *
     * @param list<int|string|null> $params
     * @param list<ParameterType> $types
     */
    private function statement(Connection $connection, string $sql, #[SensitiveParameter] array $params, array $types): ?int
    {
        return $this->atomically($connection, static fn (Connection $c): int => (int) $c->executeStatement($sql, $params, $types));
    }

    /**
     * Runs a write on its own: autocommit, or on PostgreSQL a short transaction with `SET LOCAL lock_timeout`; null
     * (logged) when the session check now finds the host's session (audit ZRF-I1).
     *
     * @param Closure(Connection): int $write
     */
    private function atomically(Connection $connection, Closure $write): ?int
    {
        $separate = $this->connections->separateSession();
        if ($separate === false) {
            $this->refuseSameSession();

            return null;
        }
        if ($this->connections->isShared() && $connection instanceof PrimaryReadReplicaConnection) {
            // The write goes to the primary: another session than the one checked before the read.
            $connection->ensureConnectedToPrimary();
            if (!$this->commitsByItself($connection)) {
                $this->skip();

                return null;
            }
        }
        $platform = $connection->getDatabasePlatform();
        if ($platform instanceof AbstractMySQLPlatform && !$this->connections->isShared()) {
            return $this->autocommitting($connection, static function (Connection $c) use ($write, $separate): int {
                if ($separate !== true) {
                    return self::boundedMySqlWrite($c, $write);
                }
                // 1.14.1: bound the row lock wait of the dedicated session, confirmed to be another session (1.14.2).
                $c->executeStatement('SET SESSION innodb_lock_wait_timeout = ' . self::MYSQL_LOCK_WAIT_TIMEOUT);

                return $write($c);
            });
        }
        if (!$platform instanceof PostgreSQLPlatform) {
            return $write($connection);
        }

        return $connection->transactional(static function (Connection $c) use ($write): int {
            $c->executeStatement("SET LOCAL lock_timeout = '" . self::LOCK_TIMEOUT . "'");

            return $write($c);
        });
    }

    /**
     * Runs work on the dedicated session with its autocommit on (1.14.3). An init command of the host (PDO
     * `MYSQL_ATTR_INIT_COMMAND`, mysqli init) can turn it off on a MySQL / MariaDB server session, which DBAL's
     * auto-commit mode cannot see: writes would then never be committed, and a read would leave a snapshot open that
     * later reads keep seeing. In a session not confirmed to be another one than the host's, it is left alone unless
     * certainly no transaction is open there (turning it on would commit it), and gets its value back afterwards. Never
     * touches a connection shared with the host.
     *
     * @template T
     *
     * @param Closure(Connection): T $work
     *
     * @return T
     */
    private function autocommitting(Connection $connection, Closure $work): mixed
    {
        if ($connection === $this->connections->configured() || !$connection->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
            return $work($connection);
        }
        if (self::autocommit($connection)) {
            return $work($connection);
        }
        $separate = $this->connections->separateSession();
        if ($separate !== true && ServerSession::transactionOpen($connection) !== false) {
            return $work($connection);
        }
        $connection->executeStatement('SET SESSION autocommit = 1');
        if ($separate === true) {
            return $work($connection);
        }
        try {
            return $work($connection);
        } finally {
            self::restore($connection, 'SET SESSION autocommit = 0');
        }
    }

    /**
     * A MySQL / MariaDB write on a session not checked yet (1.14.2, audit ZRF-L1): the lock wait is bounded for this
     * write only, and the session's previous value is restored afterwards (`DEFAULT` when it could not be read).
     *
     * @param Closure(Connection): int $write
     */
    private static function boundedMySqlWrite(Connection $connection, Closure $write): int
    {
        $saved = $connection->fetchOne('SELECT @@SESSION.innodb_lock_wait_timeout');
        $connection->executeStatement('SET SESSION innodb_lock_wait_timeout = ' . self::MYSQL_LOCK_WAIT_TIMEOUT);
        try {
            return $write($connection);
        } finally {
            self::restore($connection, 'SET SESSION innodb_lock_wait_timeout = ' . (is_numeric($saved) ? (string) (int) $saved : 'DEFAULT'));
        }
    }

    /**
     * Gives a session its value back, unless the connection was lost (its session is gone; never reconnect for it).
     */
    private static function restore(Connection $connection, string $sql): void
    {
        if ($connection->isConnected()) {
            $connection->executeStatement($sql);
        }
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function row(array $row): CredentialHealthRow
    {
        return new CredentialHealthRow(
            self::text($row['credential_key'] ?? null) ?? '',
            self::int($row['last_success_at'] ?? null),
            self::int($row['last_failure_at'] ?? null),
            self::text($row['failure_category'] ?? null),
            self::text($row['failure_status_class'] ?? null),
            self::text($row['failure_code'] ?? null),
            self::int($row['transport_failures'] ?? null) ?? 0,
            self::int($row['revoked_at'] ?? null),
            self::text($row['revoked_code'] ?? null),
        );
    }

    private static function int(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
