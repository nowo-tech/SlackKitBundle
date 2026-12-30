<?php

declare(strict_types=1);

namespace Nowo\SlackKitBundle\Tests\Integration\Health;

use DateTimeImmutable;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Connections\PrimaryReadReplicaConnection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception as DbalException;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Nowo\CredentialHealthContract\FailureCategory;
use Nowo\SlackKitBundle\Health\DbalCredentialHealthStore;
use Nowo\SlackKitBundle\Health\ServerSession;
use Nowo\SlackKitBundle\Tests\Support\Health\QueryLogMiddleware;
use Nowo\SlackKitBundle\Tests\Support\Health\SharedSessionMiddleware;
use Nowo\SlackKitBundle\Tests\Support\HealthDatabase;
use Nowo\SlackKitBundle\Tests\Support\RecordingLogger;
use PgSql\Connection as PgSqlConnection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Throwable;

use function extension_loaded;
use function iterator_to_array;
use function pg_fetch_result;
use function pg_get_result;
use function pg_send_query;
use function str_starts_with;

use const MYSQLI_INIT_COMMAND;

/**
 * 1.14.3 (credential health): what a recorded outcome leaves of the application's own database session, on real MySQL,
 * MariaDB and PostgreSQL, with PDO and with mysqli / pgsql.
 */
final class HostSessionTest extends TestCase
{
    private const HOST_TABLE = 'slack_kit_health_host';

    private const KEY = 'slack.bot_token.host_session';

    private Connection $observer;

    private DbalCredentialHealthStore $store;

    protected function setUp(): void
    {
        $this->observer = HealthDatabase::connect();
        if ($this->observer->getDatabasePlatform() instanceof SQLitePlatform) {
            self::markTestSkipped('Needs a database server (SLACK_KIT_TEST_DATABASE_URL).');
        }
        $this->store = HealthDatabase::reset($this->observer);
        $this->observer->executeStatement('DROP TABLE IF EXISTS ' . self::HOST_TABLE);
        $this->observer->executeStatement('CREATE TABLE ' . self::HOST_TABLE . ' (id INT NOT NULL PRIMARY KEY)');
    }

    /**
     * @return iterable<string, array{bool, bool}>
     */
    public static function hosts(): iterable
    {
        yield 'PDO' => [false, false];
        yield 'PDO, nested transaction' => [false, true];
        yield 'mysqli / pgsql' => [true, false];
        yield 'mysqli / pgsql, nested transaction' => [true, true];
    }

    /**
     * The application is inside a transaction and its connection ends. It gets the same error from its next statement with
     * and without a recorded outcome, and nothing it does afterwards is stored.
     */
    #[DataProvider('hosts')]
    public function testAnApplicationThatLostItsConnectionGetsItsOwnError(bool $extension, bool $nested): void
    {
        $expected = $this->lostTransaction($extension, $nested, false);
        self::assertInstanceOf(DbalException::class, $expected);
        $actual = $this->lostTransaction($extension, $nested, true);

        self::assertSame(0, $this->hostRows(), 'no row of the application is stored');
        self::assertSame([$expected::class, $expected->getMessage()], [$actual instanceof Throwable ? $actual::class : null, $actual?->getMessage()], 'the error of the next statement');
        self::assertTrue($this->recorded(), 'the outcome is recorded');
    }

    /**
     * An explicit health connection whose server session has autocommit off: the outcome is not written, and no lock nor
     * transaction stays behind.
     */
    #[DataProvider('explicitConnections')]
    public function testAnExplicitConnectionThatDoesNotCommitIsNotWrittenOn(bool $extension, bool $primaryReplica): void
    {
        $this->store->recordSuccess(self::KEY, new DateTimeImmutable('2026-12-27 09:00:00'));
        $params = $this->hostParams($extension, false);
        if ($primaryReplica) {
            // The replica commits by itself, the primary does not.
            $params = ['wrapperClass' => PrimaryReadReplicaConnection::class, 'driver' => $params['driver'], 'primary' => $params, 'replica' => [$this->hostParams($extension)]];
        }
        $explicit = DriverManager::getConnection($params); // @phpstan-ignore argument.type
        $logger   = new RecordingLogger();
        $store    = new DbalCredentialHealthStore($explicit, HealthDatabase::TABLE, false, $logger);
        $store->recordFailure(self::KEY, FailureCategory::Auth, '2xx', 'invalid_auth', new DateTimeImmutable('2026-12-27 10:00:00'));

        self::assertSame(!$this->onMySql(), $this->recorded(), 'PostgreSQL has no such setting');
        self::assertCount($this->onMySql() ? 1 : 0, $logger->records);
        $this->observer->executeStatement($this->onMySql() ? 'SET SESSION innodb_lock_wait_timeout = 1' : "SET lock_timeout = '1s'");
        self::assertSame(1, (int) $this->observer->executeStatement('UPDATE ' . HealthDatabase::TABLE . ' SET updated_at = 0 WHERE credential_key = ?', [self::KEY]), 'no row lock left');
        $explicit->close();
    }

    /**
     * @return iterable<string, array{bool, bool}>
     */
    public static function explicitConnections(): iterable
    {
        yield 'PDO' => [false, false];
        yield 'PDO, primary / replica' => [false, true];
        yield 'mysqli / pgsql' => [true, false];
    }

    /**
     * A driver that shares one session between two connections: no write, and the open transaction is not committed.
     */
    #[DataProvider('sessions')]
    public function testATransactionOpenInASharedSessionIsLeftAlone(bool $extension, bool $autocommit): void
    {
        $configuration = new Configuration();
        $configuration->setMiddlewares([new SharedSessionMiddleware()]);
        $params = $this->hostParams($extension, $autocommit);
        $owner  = DriverManager::getConnection($params, $configuration);
        $owner->beginTransaction();
        $owner->executeStatement('INSERT INTO ' . self::HOST_TABLE . ' (id) VALUES (1)');

        $this->record(DriverManager::getConnection($params, $configuration));

        self::assertSame(0, $this->hostRows(), 'not committed');
        if ($this->onMySql()) {
            self::assertSame($autocommit ? 1 : 0, (int) $owner->fetchOne('SELECT @@SESSION.autocommit'), 'the setting is untouched');
        }
        $owner->rollBack();
        self::assertSame(0, $this->hostRows(), 'the application rolled back');
        self::assertFalse($this->recorded());
        $owner->close();
    }

    /**
     * @return iterable<string, array{bool, bool}>
     */
    public static function sessions(): iterable
    {
        yield 'PDO' => [false, true];
        yield 'PDO, autocommit off' => [false, false];
        yield 'mysqli / pgsql' => [true, true];
        yield 'mysqli / pgsql, autocommit off' => [true, false];
    }

    /**
     * A worker that records one outcome after another: each one is stored.
     */
    #[DataProvider('workers')]
    public function testEveryOutcomeInARowIsStored(bool $extension, string $application): void
    {
        $host = DriverManager::getConnection($this->hostParams($extension));
        if ($application === 'open') {
            $host->fetchOne('SELECT 1');
        }
        $logger = new RecordingLogger();
        $store  = new DbalCredentialHealthStore($host, HealthDatabase::TABLE, !str_starts_with($application, 'explicit'), $logger);
        for ($i = 0; $i < 12; ++$i) {
            if ($application === 'explicit, in use') {
                $host->executeStatement('INSERT INTO ' . self::HOST_TABLE . ' (id) VALUES (' . $i . ')');
            }
            $store->recordFailure(self::KEY, FailureCategory::Auth, '2xx', 'code_' . $i, new DateTimeImmutable('2026-12-27 10:00:' . (10 + $i)));
            self::assertSame('code_' . $i, $this->observer->fetchOne('SELECT failure_code FROM ' . HealthDatabase::TABLE), 'outcome ' . $i);
        }
        self::assertSame([], $logger->records);
        $store->connections()->get()->close();
        $host->close();
    }

    /**
     * @return iterable<string, array{bool, string}>
     */
    public static function workers(): iterable
    {
        foreach (['PDO' => false, 'mysqli / pgsql' => true] as $driver => $extension) {
            foreach (['open', 'not open', 'explicit', 'explicit, in use'] as $application) {
                yield $driver . ', ' . $application => [$extension, $application];
            }
        }
    }

    /**
     * An explicit connection inside a transaction DBAL does not know of: left alone, and each one after it is stored.
     */
    #[DataProvider('drivers')]
    public function testAnExplicitConnectionInsideAnSqlTransactionIsNotWrittenOn(bool $extension): void
    {
        $host   = DriverManager::getConnection($this->hostParams($extension));
        $logger = new RecordingLogger();
        $store  = new DbalCredentialHealthStore($host, HealthDatabase::TABLE, false, $logger);
        $host->executeStatement('BEGIN');
        $host->executeStatement('INSERT INTO ' . self::HOST_TABLE . ' (id) VALUES (1)');
        $store->recordFailure(self::KEY, FailureCategory::Auth, '2xx', 'invalid_auth', new DateTimeImmutable('2026-12-27 10:00:00'));
        self::assertCount(1, $logger->records);
        $host->executeStatement('ROLLBACK');
        self::assertSame(0, $this->hostRows());
        self::assertFalse($this->recorded());

        $store->recordFailure(self::KEY, FailureCategory::Auth, '2xx', 'invalid_auth', new DateTimeImmutable('2026-12-27 10:00:01'));
        self::assertTrue($this->recorded());
        $host->close();
    }

    /**
     * One native connection behind two DBAL connections: the same session, told without a statement.
     */
    #[DataProvider('drivers')]
    public function testTwoConnectionsWithOneNativeConnectionAreTheSameSession(bool $extension): void
    {
        $queries       = new QueryLogMiddleware();
        $configuration = new Configuration();
        $configuration->setMiddlewares([new SharedSessionMiddleware(), $queries]);
        $params = $this->hostParams($extension);
        $host   = DriverManager::getConnection($params, $configuration);
        $second = DriverManager::getConnection($params, $configuration);
        $host->getNativeConnection();

        self::assertTrue(ServerSession::same($host, $second));
        self::assertFalse(ServerSession::same($host, $this->observer));
        self::assertTrue((new DbalCredentialHealthStore($host, HealthDatabase::TABLE, true))->connections()->isShared(), 'no session of its own');
        self::assertSame([], $queries->statements);
        $second->close();
        $host->close();
    }

    /**
     * No statement goes through the application's connection, and its driver gives an id with nothing sent or left behind.
     */
    #[DataProvider('drivers')]
    public function testTheSessionIdIsReadOnTheNativeConnection(bool $extension): void
    {
        $queries       = new QueryLogMiddleware();
        $configuration = new Configuration();
        $configuration->setMiddlewares([$queries]);
        $host                = DriverManager::getConnection($this->hostParams($extension), $configuration);
        $id                  = (string) $host->fetchOne($this->onMySql() ? 'SELECT CONNECTION_ID()' : 'SELECT pg_backend_pid()');
        $queries->statements = [];

        self::assertSame($id, ServerSession::id($host));
        self::assertSame([], $queries->statements);
        self::assertSame(2, (int) $host->fetchOne('SELECT 1 + 1'));
        $host->beginTransaction();
        self::assertSame($id, ServerSession::id($host));
        $host->executeStatement('INSERT INTO ' . self::HOST_TABLE . ' (id) VALUES (1)');
        $host->commit();
        self::assertSame(1, $this->hostRows());

        $other = DriverManager::getConnection($this->hostParams($extension));
        self::assertNotSame($id, ServerSession::id($other));
        self::assertFalse(ServerSession::transactionOpen($other));
        $other->beginTransaction();
        self::assertTrue(ServerSession::transactionOpen($other));
        $other->rollBack();
        $other->close();
        $host->close();
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function drivers(): iterable
    {
        yield 'PDO' => [false];
        yield 'mysqli / pgsql' => [true];
    }

    /**
     * Begins a transaction, ends the connection from another session, records an outcome or not, and goes on.
     *
     * @return Throwable|null the first error the application gets
     */
    private function lostTransaction(bool $extension, bool $nested, bool $record): ?Throwable
    {
        $host = DriverManager::getConnection($this->hostParams($extension));
        $id   = (int) $host->fetchOne($this->onMySql() ? 'SELECT CONNECTION_ID()' : 'SELECT pg_backend_pid()');
        $host->beginTransaction();
        $host->executeStatement('INSERT INTO ' . self::HOST_TABLE . ' (id) VALUES (1)');
        $this->end($id);
        if ($record) {
            $this->record($host);
        }
        try {
            if ($nested) {
                $host->transactional(static fn (Connection $c): int|string => $c->executeStatement('INSERT INTO ' . self::HOST_TABLE . ' (id) VALUES (2)'));
            } else {
                $host->executeStatement('INSERT INTO ' . self::HOST_TABLE . ' (id) VALUES (2)');
            }
            $host->commit();
        } catch (Throwable $error) {
            return $error;
        } finally {
            $host->close();
        }

        return null;
    }

    /**
     * An asynchronous query the application started on the native connection keeps its results.
     */
    public function testAnUnreadResultOfTheApplicationIsNotTaken(): void
    {
        $host   = DriverManager::getConnection($this->hostParams(true));
        $native = $host->getNativeConnection();
        if (!$native instanceof PgSqlConnection) {
            self::assertFalse(ServerSession::transactionOpen($host), 'pgsql only');
            $host->close();

            return;
        }
        pg_send_query($native, 'SELECT 42');
        $this->observer->fetchOne('SELECT pg_sleep(0.05)');
        $logger = new RecordingLogger();
        (new DbalCredentialHealthStore($host, HealthDatabase::TABLE, false, $logger))->recordSuccess(self::KEY, new DateTimeImmutable('2026-12-27 10:00:00'));

        self::assertCount(1, $logger->records);
        $result = pg_get_result($native);
        self::assertNotFalse($result);
        self::assertSame('42', pg_fetch_result($result, 0, 0));
        while (pg_get_result($native) !== false) {
        }
        self::assertFalse(ServerSession::transactionOpen($host));
        $host->close();
    }

    private function end(int $id): void
    {
        $this->observer->executeStatement($this->onMySql() ? 'KILL ' . $id : 'SELECT pg_terminate_backend(' . $id . ')');
        $pause = $this->onMySql() ? 'SELECT SLEEP(0.05)' : 'SELECT pg_sleep(0.05)';
        $gone  = 'SELECT COUNT(*) FROM ' . ($this->onMySql() ? 'information_schema.processlist WHERE id = ' : 'pg_stat_activity WHERE pid = ') . $id;
        for ($i = 0; $i < 100 && (int) $this->observer->fetchOne($gone) !== 0; ++$i) {
            $this->observer->fetchOne($pause);
        }
        $this->observer->fetchOne($pause);
    }

    /**
     * @return array<string, mixed>
     */
    private function hostParams(bool $extension, bool $autocommit = true): array
    {
        $params = $this->databaseParams();
        $init   = 'SET autocommit = ' . ($autocommit ? '1' : '0');
        if (!$extension) {
            // 1002: PDO::MYSQL_ATTR_INIT_COMMAND (Pdo\Mysql::ATTR_INIT_COMMAND on PHP 8.4+).
            return $this->onMySql() ? ['driverOptions' => [1002 => $init]] + $params : $params;
        }
        $driver = $this->onMySql() ? 'mysqli' : 'pgsql';
        if (!extension_loaded($driver)) {
            self::markTestSkipped('Needs ext-' . $driver . '.');
        }

        return ['driver' => $driver] + ($this->onMySql() ? ['driverOptions' => [MYSQLI_INIT_COMMAND => $init]] : []) + $params;
    }

    private function onMySql(): bool
    {
        return $this->observer->getDatabasePlatform() instanceof AbstractMySQLPlatform;
    }

    private function hostRows(): int
    {
        return (int) $this->observer->fetchOne('SELECT COUNT(*) FROM ' . self::HOST_TABLE);
    }

    /**
     * @return array<string, mixed>
     */
    private function databaseParams(): array
    {
        return HealthDatabase::params();
    }

    private function record(Connection $host): void
    {
        $store = new DbalCredentialHealthStore($host, HealthDatabase::TABLE, true);
        $store->recordFailure(self::KEY, FailureCategory::Auth, '2xx', 'invalid_auth', new DateTimeImmutable('2026-12-27 10:00:00'));
        iterator_to_array($store->rows(), false);
        if ($store->connections()->get() !== $host) {
            $store->connections()->get()->close();
        }
    }

    private function recorded(): bool
    {
        return (int) $this->observer->fetchOne('SELECT COUNT(*) FROM ' . HealthDatabase::TABLE . " WHERE failure_code = 'invalid_auth'") === 1;
    }
}
