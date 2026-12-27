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

/**
 * DBAL middleware that calls a hook with every SQL string before it runs (prepare, query, exec): the tests use it to
 * interleave a second writer at an exact point, or to make one statement fail.
 */
final class SqlHookMiddleware implements Middleware
{
    /** @var Closure(string): void */
    public Closure $hook;

    public function __construct()
    {
        $this->hook = static function (string $sql): void {
        };
    }

    public function wrap(Driver $driver): Driver
    {
        $middleware = $this;

        return new class($driver, $middleware) extends AbstractDriverMiddleware {
            public function __construct(Driver $driver, private readonly SqlHookMiddleware $middleware)
            {
                parent::__construct($driver);
            }

            public function connect(array $params): DriverConnection
            {
                $middleware = $this->middleware;

                return new class(parent::connect($params), $middleware) extends AbstractConnectionMiddleware {
                    public function __construct(DriverConnection $connection, private readonly SqlHookMiddleware $middleware)
                    {
                        parent::__construct($connection);
                    }

                    public function prepare(string $sql): Statement
                    {
                        ($this->middleware->hook)($sql);

                        return parent::prepare($sql);
                    }

                    public function query(string $sql): Result
                    {
                        ($this->middleware->hook)($sql);

                        return parent::query($sql);
                    }

                    public function exec(string $sql): int
                    {
                        ($this->middleware->hook)($sql);

                        return (int) parent::exec($sql);
                    }
                };
            }
        };
    }
}
