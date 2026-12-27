<?php

declare(strict_types=1);

namespace Nowo\SlackKitBundle\Tests\Support;

use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection as DriverConnection;
use Doctrine\DBAL\Driver\Middleware;
use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\ServerVersionProvider;

use function str_starts_with;

/**
 * DBAL middleware for the local suite: a SQLite connection that reports the PostgreSQL platform and records (instead of
 * running) `SET LOCAL …` statements, so the PostgreSQL write path of the credential health store (its own transaction
 * with a lock timeout) runs without a PostgreSQL server. The real path runs on PostgreSQL in CI.
 */
final class FakePostgreSqlMiddleware implements Middleware
{
    /** @var list<string> */
    public array $settings = [];

    public function wrap(Driver $driver): Driver
    {
        $middleware = $this;

        return new class($driver, $middleware) extends AbstractDriverMiddleware {
            public function __construct(Driver $driver, private readonly FakePostgreSqlMiddleware $middleware)
            {
                parent::__construct($driver);
            }

            public function connect(array $params): DriverConnection
            {
                $middleware = $this->middleware;

                return new class(parent::connect($params), $middleware) extends AbstractConnectionMiddleware {
                    public function __construct(DriverConnection $connection, private readonly FakePostgreSqlMiddleware $middleware)
                    {
                        parent::__construct($connection);
                    }

                    public function exec(string $sql): int
                    {
                        if (str_starts_with($sql, 'SET LOCAL')) {
                            $this->middleware->settings[] = $sql;

                            return 0;
                        }

                        return (int) parent::exec($sql);
                    }
                };
            }

            public function getDatabasePlatform(?ServerVersionProvider $versionProvider = null): PostgreSQLPlatform
            {
                return new PostgreSQLPlatform();
            }

            /**
             * DBAL 3 (version-aware drivers).
             */
            public function createDatabasePlatformForVersion(mixed $version): PostgreSQLPlatform
            {
                return new PostgreSQLPlatform();
            }
        };
    }
}
