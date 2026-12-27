<?php

declare(strict_types=1);

namespace Nowo\SlackKitBundle\Health;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Throwable;

/**
 * The connection the credential health store reads and writes on (1.14, audit ZRB-H1).
 *
 * By default ({@see self::$dedicated} true) a dedicated DBAL connection built lazily, once per process, from the
 * configured connection's parameters and configuration: the same database in a separate session, so a health write
 * never joins, locks for or aborts a transaction the host opened on its own connection. Holds that connection only
 * (no request state). When it cannot be built (a wrapped PDO, an in-memory SQLite database, a driver refusal) the
 * configured connection is used and the store skips writes while it is inside a transaction.
 */
final class CredentialHealthConnection
{
    /** The dedicated connection, once built; the configured one when it cannot be. */
    private ?Connection $resolved = null;

    /**
     * @param Connection $configured the configured connection (`health.connection`, default the default connection)
     * @param bool $dedicated whether to open a separate session (false: `health.connection` set explicitly)
     */
    public function __construct(
        private readonly Connection $configured,
        private readonly bool $dedicated = true,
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
        return $this->resolved ??= $this->dedicated ? (self::open($this->configured) ?? $this->configured) : $this->configured;
    }

    /**
     * Whether the connection in use is the configured one (shared with the host).
     */
    public function isShared(): bool
    {
        return $this->get() === $this->configured;
    }

    private static function open(Connection $configured): ?Connection
    {
        $params = $configured->getParams();
        // A wrapped PDO is the same session; an in-memory SQLite database is another database per connection.
        if (isset($params['pdo']) || ($params['memory'] ?? false) === true || ($params['path'] ?? null) === ':memory:') {
            return null;
        }
        try {
            return DriverManager::getConnection($params, $configured->getConfiguration());
        } catch (Throwable) {
            return null;
        }
    }
}
