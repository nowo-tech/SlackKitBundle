<?php

declare(strict_types=1);

namespace Nowo\SlackKitBundle\Health;

use Closure;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Connections\PrimaryReadReplicaConnection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use PDO;
use Throwable;
use WeakReference;

use function is_a;
use function is_array;
use function is_object;
use function is_scalar;
use function is_string;
use function str_starts_with;
use function strtolower;
use function substr;

/**
 * The connection the credential health store reads and writes on (1.14, audit ZRB-H1).
 *
 * By default ({@see self::$dedicated} true) a dedicated DBAL connection built lazily, once per process, from the
 * configured connection's parameters and configuration: the same database in a separate session, so a health write
 * never joins, locks for or aborts a transaction the host opened on its own connection. Holds that connection only
 * (no request state). When it cannot be built (a wrapped PDO, an in-memory SQLite database, a driver refusal) the
 * configured connection is used and the store skips writes while it is inside a transaction.
 *
 * 1.14.1: a persistent configured connection (`persistent: true`, `PDO::ATTR_PERSISTENT`, a mysqli `p:` host) would
 * hand back the host's own server session, so the copied parameters are made non-persistent (primary / replica
 * parameters too). When the configured connection is already connected, the dedicated one must report another server
 * session id (MySQL / MariaDB `CONNECTION_ID()`, PostgreSQL `pg_backend_pid()`); if it does not, the configured
 * connection is used under the shared rules. The parameters come from DBAL's `Connection::getParams()` (marked
 * `@internal` by DBAL, public in DBAL 3.8 and 4; pinned by a test): no public API exposes them.
 *
 * 1.14.2 (audit ZRD-L1): when the configured connection was not connected yet while the dedicated one was built, the
 * session ids could not be compared then. {@see self::separateSession()} compares them before each write, once both
 * are connected: until then the session is unchecked (the store bounds the MySQL / MariaDB lock wait per write and
 * restores it), and a dedicated connection that reports the host's session is never written on. The result is kept for the pair of
 * native (driver) connections it compared, held through {@see WeakReference}: a reconnect of either side (a new native
 * connection) runs the check again, and a closed one is never kept alive nor mistaken for a new one. No request data.
 * A matching id is read twice before it counts (audit ZRF-L2). Behind PgBouncer in transaction pooling, ProxySQL or a
 * primary / replica connection, two client connections can report the same id by coincidence (or different ids for
 * one session): the check is a guard, not a proof. The dedicated connection always runs with auto-commit on
 * (audit ZRF-M1), whatever the configured connection's Configuration says.
 *
 * 1.14.3: with a primary / replica configured connection the dedicated one is a plain connection to the primary
 * ({@see self::dedicatedParams()}), so a row is read where it is written. While the configured connection is on a
 * replica its session id is another server's, so it is not compared (unchecked, as a connection not open yet).
 */
final class CredentialHealthConnection
{
    /** The dedicated connection, once built; the configured one when it cannot be. */
    private ?Connection $resolved = null;

    /** Whether a skipped write was already reported at `notice` by this process. */
    private bool $skipReported = false;

    /**
     * The last session check (1.14.2): the native connections it compared (weak references), whether their sessions
     * differ, and whether a same-session result was already reported at `warning`.
     *
     * @var array{configured: WeakReference<object>, own: WeakReference<object>, separate: bool, reported: bool}|null
     */
    private ?array $check = null;

    /**
     * @param Connection $configured the configured connection (`health.connection`, default the default connection)
     * @param bool $dedicated whether to open a separate session (false: `health.connection` set explicitly)
     * @param (Closure(Connection): ?string)|null $sessionId server session id of a connection, null when unknown
     *                                                       (default {@see self::sessionId()}; overridable in tests)
     */
    public function __construct(
        private readonly Connection $configured,
        private readonly bool $dedicated = true,
        private readonly ?Closure $sessionId = null,
    ) {
    }

    /**
     * The configured connection (schema generation compares it with the entity manager's).
     */
    public function configured(): Connection
    {
        return $this->configured;
    }

    /**
     * The connection to use: the dedicated one, else the configured one.
     */
    public function get(): Connection
    {
        // @igor-ignore - Process-level connection handle built once from immutable parameters; no request data.
        return $this->resolved ??= $this->dedicated ? $this->separate() : $this->configured;
    }

    /**
     * True the first time this process skips a write (reported at `notice`), false afterwards (`debug`).
     */
    public function firstSkip(): bool
    {
        if ($this->skipReported) {
            return false;
        }
        // @igor-ignore - Process-level "already reported" flag of a configuration notice; no request data.
        $this->skipReported = true;

        return true;
    }

    /**
     * Whether the dedicated connection is confirmed to be another server session than the configured one (1.14.2,
     * audit ZRD-L1): true when the ids differ (or cannot be read, as when the connection was built), false when they
     * match, null while the configured connection is not connected or is on a replica (unchecked; never opened for the
     * check) or when the configured connection itself is in use. Connects the dedicated connection; compares again after a reconnect
     * of either side.
     */
    public function separateSession(): ?bool
    {
        $own = $this->get();
        if ($own === $this->configured || !$this->comparable()) {
            return null;
        }
        $configuredNative = self::native($this->configured);
        $ownNative        = self::native($own);
        $check            = $this->check;
        if ($check !== null && $check['configured']->get() === $configuredNative && $check['own']->get() === $ownNative) {
            return $check['separate'];
        }
        $probe = $this->sessionId ?? self::sessionId(...);
        $id    = $probe($this->configured);
        // A match is confirmed by a second read of both ids before it is kept (audit ZRF-L2).
        $separate = $id === null || $probe($own) !== $id || $probe($this->configured) !== $probe($own);
        $this->remember($configuredNative, $ownNative, $separate);

        return $separate;
    }

    /**
     * True the first time the current same-session result is reported (`warning`), false afterwards (`debug`).
     */
    public function firstSameSession(): bool
    {
        if ($this->check === null || $this->check['reported']) {
            return false;
        }
        // @igor-ignore - Process-level "already reported" flag of the current session check; no request data.
        $this->check['reported'] = true;

        return true;
    }

    /**
     * The parameters of the dedicated connection (1.14.3): never persistent, and those of the primary alone for a
     * primary / replica connection (its own parameters over the shared ones, without the replicas and the wrapper class).
     *
     * @param array<array-key, mixed> $params
     *
     * @return array<array-key, mixed>
     */
    public static function dedicatedParams(array $params): array
    {
        if (is_array($params['primary'] ?? null)) {
            $primary = $params['primary'];
            unset($params['primary'], $params['replica'], $params['keepReplica']);
            if (is_string($params['wrapperClass'] ?? null) && is_a($params['wrapperClass'], PrimaryReadReplicaConnection::class, true)) {
                unset($params['wrapperClass']);
            }
            $params = $primary + $params;
        }

        return self::nonPersistent($params);
    }

    /**
     * The connection parameters with every persistence option removed (also in `primary` / `replica`).
     *
     * @param array<array-key, mixed> $params
     *
     * @return array<array-key, mixed>
     */
    public static function nonPersistent(array $params): array
    {
        $params['persistent'] = false;
        if (is_array($params['driverOptions'] ?? null)) {
            unset($params['driverOptions'][PDO::ATTR_PERSISTENT]);
        }
        if (is_string($params['host'] ?? null) && str_starts_with(strtolower($params['host']), 'p:')) {
            $params['host'] = substr($params['host'], 2);
        }
        if (is_array($params['primary'] ?? null)) {
            $params['primary'] = self::nonPersistent($params['primary']);
        }
        if (is_array($params['replica'] ?? null)) {
            foreach ($params['replica'] as $index => $replica) {
                if (is_array($replica)) {
                    $params['replica'][$index] = self::nonPersistent($replica);
                }
            }
        }

        return $params;
    }

    /**
     * The server session id of a connection (MySQL / MariaDB `CONNECTION_ID()`, PostgreSQL `pg_backend_pid()`), null
     * for other platforms or when it cannot be read.
     */
    public static function sessionId(Connection $connection): ?string
    {
        try {
            $platform = $connection->getDatabasePlatform();
            $sql      = match (true) {
                $platform instanceof AbstractMySQLPlatform => 'SELECT CONNECTION_ID()',
                $platform instanceof PostgreSQLPlatform    => 'SELECT pg_backend_pid()',
                default                                    => null,
            };
            $id = $sql !== null ? $connection->fetchOne($sql) : null;
        } catch (Throwable) {
            return null;
        }

        return is_scalar($id) ? (string) $id : null;
    }

    private function separate(): Connection
    {
        $own = self::open($this->configured);
        if (!$own instanceof Connection) {
            return $this->configured;
        }
        // Only an already connected configured connection is compared: never open it just for the check.
        if ($this->comparable()) {
            $probe      = $this->sessionId ?? self::sessionId(...);
            $configured = $probe($this->configured);
            if ($configured !== null && $probe($own) === $configured && $probe($this->configured) === $probe($own)) {
                $own->close();

                return $this->configured;
            }
            $this->remember(self::native($this->configured), self::native($own), true);
        }

        return $own;
    }

    /**
     * Whether the configured connection has a session on the dedicated connection's server to compare with.
     */
    private function comparable(): bool
    {
        return $this->configured instanceof PrimaryReadReplicaConnection ? $this->configured->isConnectedToPrimary() : $this->configured->isConnected();
    }

    /**
     * Whether the connection in use is the configured one (shared with the host).
     */
    public function isShared(): bool
    {
        return $this->get() === $this->configured;
    }

    /**
     * Keeps a session check result for the pair of native connections it compared.
     */
    private function remember(object $configured, object $own, bool $separate): void
    {
        // @igor-ignore - Session check result keyed to the native connections it compared (weak references); no request data.
        $this->check = ['configured' => WeakReference::create($configured), 'own' => WeakReference::create($own), 'separate' => $separate, 'reported' => false];
    }

    /**
     * The native (driver) connection, or the DBAL connection when the driver hands back a resource.
     */
    private static function native(Connection $connection): object
    {
        $native = $connection->getNativeConnection();

        return is_object($native) ? $native : $connection;
    }

    private static function open(Connection $configured): ?Connection
    {
        $params = self::dedicatedParams($configured->getParams());
        // A wrapped PDO is the same session; an in-memory SQLite database is another database per connection.
        if (isset($params['pdo']) || ($params['memory'] ?? false) === true || ($params['path'] ?? null) === ':memory:') {
            return null;
        }
        try {
            $own = DriverManager::getConnection($params, $configured->getConfiguration());
        } catch (Throwable) {
            return null;
        }
        // 1.14.2 (audit ZRF-M1): a host Configuration with auto_commit false (DoctrineBundle `auto_commit: false`) would
        // open an implicit transaction that is never committed; the shared Configuration itself is left untouched.
        $own->setAutoCommit(true);

        return $own;
    }
}
