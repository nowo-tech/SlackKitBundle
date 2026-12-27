<?php

declare(strict_types=1);

namespace Nowo\SlackKitBundle\Health;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Schema\Schema;
use InvalidArgumentException;
use Nowo\CredentialHealthContract\FailureCategory;
use SensitiveParameter;
use Throwable;

use function is_numeric;
use function is_string;
use function preg_match;

/**
 * The DBAL outcome store (1.14): one row per credential in its own table (default `slack_kit_credential_health`).
 *
 * Writes (REQ-RUNTIME-003, MySQL / MariaDB rule): a conditional `UPDATE` first (the same outcome only when the stored
 * one is a minute old, an outcome change always); when it moves nothing, a plain non-locking `SELECT` tells a throttled
 * write (row present: done) from a first write, which inserts; a concurrent first insert (duplicate key) falls back to
 * the same conditional `UPDATE`. Inside an open transaction each statement runs in a savepoint rolled back on failure,
 * so a failed statement never aborts the caller's PostgreSQL transaction. Dates are Unix seconds (BIGINT) on every
 * platform. Stateless: nothing is kept between calls.
 */
final readonly class DbalCredentialHealthStore implements CredentialHealthStoreInterface
{
    /** Default table name. */
    public const DEFAULT_TABLE = 'slack_kit_credential_health';

    /** Table name format (`health.table`). */
    public const TABLE_PATTERN = '/^[a-z][a-z0-9_]{0,62}$/';

    /** Savepoint name of the bundle's statements inside a caller's transaction. */
    public const SAVEPOINT = 'nowo_slack_kit_health';

    /**
     * @param Connection $connection DBAL connection of the table (`health.connection`)
     * @param string $table table name (`health.table`)
     *
     * @throws InvalidArgumentException when the table name is malformed
     */
    public function __construct(
        private Connection $connection,
        private string $table = self::DEFAULT_TABLE,
    ) {
        if (preg_match(self::TABLE_PATTERN, $table) !== 1) {
            throw new InvalidArgumentException('Invalid Slack Kit credential health table name.');
        }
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
     * Writes the success at once after a failure or a revocation, else at most once a minute.
     */
    public function recordSuccess(string $key, DateTimeImmutable $at): void
    {
        $now = $at->getTimestamp();
        $this->upsert(
            'UPDATE ' . $this->table . ' SET last_success_at = ?, transport_failures = 0, revoked_at = NULL, revoked_code = NULL, updated_at = ?'
            . ' WHERE credential_key = ? AND (last_success_at IS NULL OR last_success_at <= ?'
            . ' OR (last_failure_at IS NOT NULL AND last_failure_at >= last_success_at) OR revoked_at IS NOT NULL)',
            [$now, $now, $key, $now - self::THROTTLE_SECONDS],
            [ParameterType::INTEGER, ParameterType::INTEGER, ParameterType::STRING, ParameterType::INTEGER],
            ['credential_key' => $key, 'last_success_at' => $now, 'transport_failures' => 0, 'updated_at' => $now],
            $key,
        );
    }

    /**
     * Writes the failure at once after a success or another failure category or code, else at most once a minute.
     */
    public function recordFailure(string $key, FailureCategory $category, ?string $statusClass, #[SensitiveParameter] ?string $code, DateTimeImmutable $at): void
    {
        $now       = $at->getTimestamp();
        $transport = $category === FailureCategory::Transport ? 1 : 0;
        $this->upsert(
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
            [
                'credential_key'       => $key,
                'last_failure_at'      => $now,
                'failure_category'     => $category->value,
                'failure_status_class' => $statusClass,
                'failure_code'         => $code,
                'transport_failures'   => $transport,
                'updated_at'           => $now,
            ],
            $key,
        );
    }

    /**
     * Sets the revocation when none is recorded: true for the one caller whose update moved the row.
     */
    public function markRevoked(string $key, #[SensitiveParameter] string $code, DateTimeImmutable $at): bool
    {
        $now = $at->getTimestamp();

        return $this->write(
            'UPDATE ' . $this->table . ' SET revoked_at = ?, revoked_code = ?, updated_at = ? WHERE credential_key = ? AND revoked_at IS NULL',
            [$now, $code, $now, $key],
            [ParameterType::INTEGER, ParameterType::STRING, ParameterType::INTEGER, ParameterType::STRING],
        ) === 1;
    }

    /**
     * Every row, in one `SELECT`.
     *
     * @return iterable<CredentialHealthRow>
     */
    public function rows(): iterable
    {
        $result = $this->connection->executeQuery(
            'SELECT credential_key, last_success_at, last_failure_at, failure_category, failure_status_class, failure_code, transport_failures, revoked_at, revoked_code FROM ' . $this->table . ' ORDER BY credential_key',
        );
        while (($row = $result->fetchAssociative()) !== false) {
            yield new CredentialHealthRow(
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
    }

    /**
     * The conditional update; on no change a plain read, and the insert of a first outcome.
     *
     * @param list<int|string|null> $params
     * @param list<ParameterType> $types
     * @param array<string, int|string|null> $row
     */
    private function upsert(string $update, #[SensitiveParameter] array $params, array $types, #[SensitiveParameter] array $row, string $key): void
    {
        if ($this->write($update, $params, $types) > 0) {
            return;
        }
        // Not a locking read: a throttled write (the row is there) costs no write at all.
        if ($this->connection->fetchOne('SELECT 1 FROM ' . $this->table . ' WHERE credential_key = ?', [$key]) !== false) {
            return;
        }
        if ($this->insertOnce($row)) {
            return;
        }
        // A concurrent first write inserted the row: apply this outcome with the same conditions.
        $this->write($update, $params, $types);
    }

    /**
     * One statement, in a savepoint when a transaction is open.
     *
     * @param list<int|string|null> $params
     * @param list<ParameterType> $types
     */
    private function write(string $sql, #[SensitiveParameter] array $params, array $types): int
    {
        if (!$this->connection->isTransactionActive()) {
            return (int) $this->connection->executeStatement($sql, $params, $types);
        }
        $this->connection->createSavepoint(self::SAVEPOINT);
        try {
            $count = (int) $this->connection->executeStatement($sql, $params, $types);
        } catch (Throwable $failure) {
            $this->rollbackSavepoint();

            throw $failure;
        }
        $this->connection->releaseSavepoint(self::SAVEPOINT);

        return $count;
    }

    /**
     * Inserts the first row; false when a concurrent writer inserted it first (duplicate key).
     *
     * @param array<string, int|string|null> $row
     */
    private function insertOnce(#[SensitiveParameter] array $row): bool
    {
        $nested = $this->connection->isTransactionActive();
        if ($nested) {
            $this->connection->createSavepoint(self::SAVEPOINT);
        }
        try {
            $this->connection->insert($this->table, $row);
        } catch (Throwable $failure) {
            if ($nested) {
                $this->rollbackSavepoint();
            }
            if (!$failure instanceof UniqueConstraintViolationException) {
                throw $failure;
            }

            return false;
        }
        if ($nested) {
            $this->connection->releaseSavepoint(self::SAVEPOINT);
        }

        return true;
    }

    private function rollbackSavepoint(): void
    {
        try {
            $this->connection->rollbackSavepoint(self::SAVEPOINT);
        } catch (Throwable) {
            // MySQL / MariaDB drop the savepoint on a deadlock: the original failure is what the caller needs.
        }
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
