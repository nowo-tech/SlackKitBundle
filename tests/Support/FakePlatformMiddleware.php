<?php

declare(strict_types=1);

namespace Nowo\SlackKitBundle\Tests\Support;

use Closure;
use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection as DriverConnection;
use Doctrine\DBAL\Driver\Middleware;
use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\ServerVersionProvider;

use function str_starts_with;
use function substr;

/**
 * DBAL middleware for the local suite: a SQLite connection that reports another platform (PostgreSQL by default, or
 * MySQL) and records (instead of running) `SET …` statements (`SELECT @@SESSION.autocommit` reads
 * {@see self::$autocommit}, another `SELECT @@SESSION.…` reads 50), so the PostgreSQL / MySQL write paths of the credential
 * health store (lock timeouts) run without a database server. The real paths run on those databases in CI.
 */
final class FakePlatformMiddleware implements Middleware
{
    /** @var list<string> */
    public array $settings = [];

    /** The MySQL server session's autocommit; a recorded `SET SESSION autocommit` changes it. */
    public int $autocommit = 1;

    /** @var (Closure(string): void)|null called after each prepared statement is asked for */
    public ?Closure $onSelect = null;

    public function __construct(public readonly AbstractPlatform $platform = new PostgreSQLPlatform())
    {
    }

    public function wrap(Driver $driver): Driver
    {
        $middleware = $this;

        return new class($driver, $middleware) extends AbstractDriverMiddleware {
            public function __construct(Driver $driver, private readonly FakePlatformMiddleware $middleware)
            {
                parent::__construct($driver);
            }

            public function connect(array $params): DriverConnection
            {
                $middleware = $this->middleware;

                return new class(parent::connect($params), $middleware) extends AbstractConnectionMiddleware {
                    public function __construct(DriverConnection $connection, private readonly FakePlatformMiddleware $middleware)
                    {
                        parent::__construct($connection);
                    }

                    public function prepare(string $sql): Statement
                    {
                        if ($this->middleware->onSelect instanceof Closure) {
                            ($this->middleware->onSelect)($sql);
                        }

                        return parent::prepare($sql);
                    }

                    public function query(string $sql): Result
                    {
                        if ($sql === 'SELECT @@SESSION.autocommit') {
                            return parent::query('SELECT ' . $this->middleware->autocommit);
                        }

                        // The session's lock wait, read before an unchecked MySQL write (1.14.2): the server default.
                        return parent::query(str_starts_with($sql, 'SELECT @@SESSION.') ? 'SELECT 50' : $sql);
                    }

                    public function exec(string $sql): int
                    {
                        if (str_starts_with($sql, 'SET ')) {
                            $this->middleware->settings[] = $sql;
                            if (str_starts_with($sql, 'SET SESSION autocommit = ')) {
                                $this->middleware->autocommit = (int) substr($sql, 25);
                            }

                            return 0;
                        }

                        return (int) parent::exec($sql);
                    }
                };
            }

            public function getDatabasePlatform(?ServerVersionProvider $versionProvider = null): AbstractPlatform
            {
                return $this->middleware->platform;
            }

            /**
             * DBAL 3 (version-aware drivers).
             */
            public function createDatabasePlatformForVersion(mixed $version): AbstractPlatform
            {
                return $this->middleware->platform;
            }
        };
    }
}
