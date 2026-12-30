<?php

declare(strict_types=1);

namespace Nowo\SlackKitBundle\Tests\Integration\Health;

use ArrayObject;
use DateTimeImmutable;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Connections\PrimaryReadReplicaConnection;
use Doctrine\DBAL\Driver\PDO\SQLite\Driver as SQLiteDriver;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use InvalidArgumentException;
use Nowo\CredentialHealthContract\FailureCategory;
use Nowo\SlackKitBundle\Health\CredentialHealthConnection;
use Nowo\SlackKitBundle\Health\CredentialHealthRow;
use Nowo\SlackKitBundle\Health\DbalCredentialHealthStore;
use Nowo\SlackKitBundle\Tests\Support\FakePlatformMiddleware;
use Nowo\SlackKitBundle\Tests\Support\Health\SharedSessionMiddleware;
use Nowo\SlackKitBundle\Tests\Support\HealthDatabase;
use Nowo\SlackKitBundle\Tests\Support\RecordingLogger;
use Nowo\SlackKitBundle\Tests\Support\SqlHookMiddleware;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use RuntimeException;
use Throwable;

use function array_filter;
use function array_map;
use function array_shift;
use function array_values;
use function count;
use function iterator_to_array;
use function microtime;
use function str_starts_with;
use function sys_get_temp_dir;

/**
 * The DBAL outcome store on the test database (SQLite locally; MySQL 8.4, MariaDB 11.4 and PostgreSQL 16 / 17 in CI
 * through SLACK_KIT_TEST_DATABASE_URL): throttling, outcome changes, revocation transitions, the dedicated session and
 * the shared-connection guard (audit ZRB-H1 / L1), the PostgreSQL lock timeout (M1), and concurrent first inserts.
 */
final class DbalCredentialHealthStoreTest extends TestCase
{
    private const KEY = 'slack.installation.default.t00000000';

    private const NOW = 1_793_836_800;

    /** PDO::MYSQL_ATTR_INIT_COMMAND (Pdo\Mysql::ATTR_INIT_COMMAND on PHP 8.4+). */
    private const MYSQL_INIT_COMMAND = 1002;

    private Connection $connection;

    private DbalCredentialHealthStore $store;

    protected function setUp(): void
    {
        $this->connection = HealthDatabase::connect();
        $this->store      = HealthDatabase::reset($this->connection);
    }

    protected function tearDown(): void
    {
        $this->connection->close();
    }

    public function testAFirstSuccessInsertsTheRow(): void
    {
        $this->store->recordSuccess(self::KEY, $this->at(0));

        $row = $this->row();
        self::assertSame(self::NOW, $row->lastSuccessAt);
        self::assertNull($row->lastFailureAt);
        self::assertNull($row->failureCategory);
        self::assertSame(0, $row->transportFailures);
        self::assertNull($row->revokedAt);
    }

    public function testTheSameSuccessIsWrittenAtMostOnceAMinute(): void
    {
        $this->store->recordSuccess(self::KEY, $this->at(0));
        $this->store->recordSuccess(self::KEY, $this->at(30));
        self::assertSame(self::NOW, $this->row()->lastSuccessAt, 'throttled: 30 s later is not written');
        $this->store->recordSuccess(self::KEY, $this->at(59));
        self::assertSame(self::NOW, $this->row()->lastSuccessAt);
        $this->store->recordSuccess(self::KEY, $this->at(60));
        self::assertSame(self::NOW + 60, $this->row()->lastSuccessAt, 'a minute later it is written');
    }

    public function testAFailureAfterASuccessIsWrittenAtOnce(): void
    {
        $this->store->recordSuccess(self::KEY, $this->at(0));
        $this->store->recordFailure(self::KEY, FailureCategory::Auth, '2xx', 'invalid_auth', $this->at(1));

        $row = $this->row();
        self::assertSame(self::NOW + 1, $row->lastFailureAt);
        self::assertSame(['auth', '2xx', 'invalid_auth'], [$row->failureCategory, $row->failureStatusClass, $row->failureCode]);
        self::assertSame(self::NOW, $row->lastSuccessAt);
    }

    public function testASuccessAfterAFailureIsWrittenAtOnceAndATieReadsAsAFailure(): void
    {
        $this->store->recordFailure(self::KEY, FailureCategory::Auth, '2xx', 'invalid_auth', $this->at(0));
        $this->store->recordSuccess(self::KEY, $this->at(0));
        $row = $this->row();
        self::assertSame(self::NOW, $row->lastSuccessAt, 'outcome change: written at once');
        self::assertSame(self::NOW, $row->lastFailureAt);

        $this->store->recordSuccess(self::KEY, $this->at(1));
        self::assertSame(self::NOW + 1, $this->row()->lastSuccessAt, 'the tie still read as a failure: the next success is written');
        $this->store->recordSuccess(self::KEY, $this->at(2));
        self::assertSame(self::NOW + 1, $this->row()->lastSuccessAt, 'now the same outcome: throttled');
    }

    public function testTheSameFailureIsThrottledButAnotherCategoryOrCodeIsWrittenAtOnce(): void
    {
        $this->store->recordFailure(self::KEY, FailureCategory::Auth, '2xx', 'invalid_auth', $this->at(0));
        $this->store->recordFailure(self::KEY, FailureCategory::Auth, '2xx', 'invalid_auth', $this->at(10));
        self::assertSame(self::NOW, $this->row()->lastFailureAt, 'same failure: throttled');

        $this->store->recordFailure(self::KEY, FailureCategory::Auth, '2xx', 'not_authed', $this->at(11));
        self::assertSame([self::NOW + 11, 'not_authed'], [$this->row()->lastFailureAt, $this->row()->failureCode], 'another code: at once');

        $this->store->recordFailure(self::KEY, FailureCategory::Quota, '4xx', 'ratelimited', $this->at(12));
        self::assertSame([self::NOW + 12, 'quota', '4xx'], [$this->row()->lastFailureAt, $this->row()->failureCategory, $this->row()->failureStatusClass], 'another category: at once');

        $this->store->recordFailure(self::KEY, FailureCategory::Other, null, null, $this->at(13));
        self::assertSame([self::NOW + 13, 'other', null, null], [$this->row()->lastFailureAt, $this->row()->failureCategory, $this->row()->failureStatusClass, $this->row()->failureCode]);
        $this->store->recordFailure(self::KEY, FailureCategory::Other, null, null, $this->at(14));
        self::assertSame(self::NOW + 13, $this->row()->lastFailureAt, 'same failure without a code: throttled');

        $this->store->recordFailure(self::KEY, FailureCategory::Other, null, null, $this->at(73));
        self::assertSame(self::NOW + 73, $this->row()->lastFailureAt, 'a minute later it is written');
    }

    public function testTransportFailuresAreCountedAndResetBySuccessOrAnotherCategory(): void
    {
        $this->store->recordFailure(self::KEY, FailureCategory::Transport, 'none', 'transport_error', $this->at(0));
        self::assertSame(1, $this->row()->transportFailures);
        $this->store->recordFailure(self::KEY, FailureCategory::Transport, 'none', 'transport_error', $this->at(30));
        self::assertSame(1, $this->row()->transportFailures, 'a throttled failure is not counted');
        $this->store->recordFailure(self::KEY, FailureCategory::Transport, 'none', 'transport_error', $this->at(60));
        $this->store->recordFailure(self::KEY, FailureCategory::Transport, '5xx', null, $this->at(61));
        self::assertSame(3, $this->row()->transportFailures);

        $this->store->recordFailure(self::KEY, FailureCategory::Auth, '2xx', 'invalid_auth', $this->at(62));
        self::assertSame(0, $this->row()->transportFailures);
        $this->store->recordFailure(self::KEY, FailureCategory::Transport, 'none', 'transport_error', $this->at(63));
        $this->store->recordSuccess(self::KEY, $this->at(64));
        self::assertSame(0, $this->row()->transportFailures);
    }

    public function testARevocationMovesTheRowOnceAndASuccessReArmsIt(): void
    {
        self::assertTrue($this->store->markRevoked(self::KEY, 'app_uninstalled', $this->at(0)), 'no row yet: the revocation inserts it');
        self::assertFalse($this->store->markRevoked(self::KEY, 'account_inactive', $this->at(5)), 'already revoked');
        self::assertSame([self::NOW, 'app_uninstalled'], [$this->row()->revokedAt, $this->row()->revokedCode]);
        self::assertNull($this->row()->lastSuccessAt);

        $this->store->recordSuccess(self::KEY, $this->at(6));
        self::assertNull($this->row()->revokedAt, 'a working token clears the revocation');
        self::assertNull($this->row()->revokedCode);
        $this->store->recordFailure(self::KEY, FailureCategory::Revoked, '2xx', 'token_revoked', $this->at(7));
        self::assertTrue($this->store->markRevoked(self::KEY, 'token_revoked', $this->at(7)), 're-armed');
    }

    public function testASuccessIsWrittenAtOnceWhileRevoked(): void
    {
        $this->store->recordSuccess(self::KEY, $this->at(0));
        $this->store->recordFailure(self::KEY, FailureCategory::Revoked, '2xx', 'token_revoked', $this->at(1));
        self::assertTrue($this->store->markRevoked(self::KEY, 'token_revoked', $this->at(1)));
        $this->store->recordSuccess(self::KEY, $this->at(2));
        self::assertSame(self::NOW + 2, $this->row()->lastSuccessAt);
        self::assertNull($this->row()->revokedAt);
    }

    public function testRowsAreReadInOneQuerySortedByKey(): void
    {
        $this->store->recordSuccess('slack.installation.default.t2', $this->at(0));
        $this->store->recordSuccess('slack.bot_token.default', $this->at(0));
        $this->store->recordFailure('slack.installation.default.t1', FailureCategory::Auth, '2xx', 'invalid_auth', $this->at(0));

        $queries    = 0;
        $hook       = new SqlHookMiddleware();
        $hook->hook = static function (string $sql) use (&$queries): void {
            ++$queries;
        };
        $reader = new DbalCredentialHealthStore(HealthDatabase::connect($hook), HealthDatabase::TABLE);
        $rows   = iterator_to_array($reader->rows(), false);

        self::assertSame(['slack.bot_token.default', 'slack.installation.default.t1', 'slack.installation.default.t2'], array_map(static fn (CredentialHealthRow $r): string => $r->key, $rows));
        self::assertSame(1, $queries);
    }

    public function testATableNameMustBeSafeAndTheSchemaIsDefinedOnce(): void
    {
        $schema = new Schema();
        $this->store->defineSchema($schema);
        $this->store->defineSchema($schema);
        self::assertTrue($schema->hasTable(HealthDatabase::TABLE));
        self::assertSame(HealthDatabase::TABLE, $this->store->table());
        self::assertSame(DbalCredentialHealthStore::DEFAULT_TABLE, (new DbalCredentialHealthStore($this->connection))->table());

        $this->expectException(InvalidArgumentException::class);
        new DbalCredentialHealthStore($this->connection, 'bad; DROP TABLE x');
    }

    public function testASuccessWhoseCallStartedBeforeTheRevocationKeepsIt(): void
    {
        self::assertTrue($this->store->markRevoked(self::KEY, 'tokens_revoked', $this->at(10)));
        // A call in flight when Slack revoked the token: its success is recorded, the revocation stays.
        $this->store->recordSuccess(self::KEY, $this->at(12), $this->at(9));
        self::assertSame([self::NOW + 12, self::NOW + 10], [$this->row()->lastSuccessAt, $this->row()->revokedAt]);
        // Started in the same second: still not proven newer.
        $this->store->recordSuccess(self::KEY, $this->at(13), $this->at(10));
        self::assertSame([self::NOW + 12, self::NOW + 10], [$this->row()->lastSuccessAt, $this->row()->revokedAt], 'throttled, revocation kept');
        // The first call of a reinstalled or rotated token starts after the revocation.
        $this->store->recordSuccess(self::KEY, $this->at(14), $this->at(11));
        self::assertSame([self::NOW + 14, null, null], [$this->row()->lastSuccessAt, $this->row()->revokedAt, $this->row()->revokedCode]);
    }

    public function testASharedConnectionInsideAHostTransactionIsNeverWrittenNorAborted(): void
    {
        $logger = new RecordingLogger();
        $shared = new DbalCredentialHealthStore($this->connection, HealthDatabase::TABLE, false, $logger);
        $this->store->recordSuccess('slack.bot_token.default', $this->at(0));

        $this->connection->beginTransaction();
        $shared->recordSuccess(self::KEY, $this->at(0));
        $shared->recordFailure(self::KEY, FailureCategory::Auth, '2xx', 'invalid_auth', $this->at(1));
        self::assertFalse($shared->markRevoked(self::KEY, 'token_revoked', $this->at(1)));
        self::assertSame(['notice', 'debug', 'debug'], array_map(static fn (array $r): string => $r['level'], $logger->records), 'once per process at notice, then at debug');
        $shared->forget(self::KEY);
        self::assertCount(4, $logger->records, 'a skipped forget is logged too');
        self::assertSame(['slack.bot_token.default'], array_map(static fn (CredentialHealthRow $r): string => $r->key, iterator_to_array($shared->rows(), false)), 'the report reads in a savepoint');

        $missing = new DbalCredentialHealthStore($this->connection, 'slack_kit_missing_table');
        try {
            iterator_to_array($missing->rows(), false);
            self::fail('A missing table must fail.');
        } catch (Throwable) {
        }
        // The host transaction still works (PostgreSQL would refuse every statement after an unrolled failure).
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM ' . HealthDatabase::TABLE));
        $this->connection->commit();
        self::assertTrue($shared->connections()->isShared());
        self::assertSame($this->connection, $shared->connections()->configured());
    }

    public function testTheDefaultDedicatedSessionWritesOutsideTheHostTransaction(): void
    {
        $dedicated = new DbalCredentialHealthStore($this->connection, HealthDatabase::TABLE, true);
        self::assertFalse($dedicated->connections()->isShared());
        self::assertSame($dedicated->connections()->get(), $dedicated->connections()->get(), 'built once');

        $this->connection->beginTransaction();
        $dedicated->recordFailure(self::KEY, FailureCategory::Revoked, '2xx', 'token_revoked', $this->at(0));
        self::assertTrue($dedicated->markRevoked(self::KEY, 'token_revoked', $this->at(0)));
        $this->connection->rollBack();

        // The host rolled back: the health outcome, written in its own session, stays.
        self::assertSame(self::NOW, $this->row()->revokedAt);
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM ' . HealthDatabase::TABLE));
    }

    public function testForgetDeletesTheRow(): void
    {
        $this->store->recordFailure(self::KEY, FailureCategory::Auth, null, 'invalid_client', $this->at(0));
        $this->store->recordSuccess('slack.bot_token.default', $this->at(0));
        $this->store->forget(self::KEY);

        self::assertSame(['slack.bot_token.default'], array_map(static fn (CredentialHealthRow $r): string => $r->key, iterator_to_array($this->store->rows(), false)));
    }

    public function testTheDedicatedSessionIsNeverPersistent(): void
    {
        $params = CredentialHealthConnection::nonPersistent([
            'driver'        => 'pdo_mysql',
            'host'          => 'p:db.example.test',
            'persistent'    => true,
            'driverOptions' => [PDO::ATTR_PERSISTENT => true, PDO::ATTR_TIMEOUT => 5],
            'primary'       => ['host' => 'P:primary.example.test', 'persistent' => true, 'driverOptions' => [PDO::ATTR_PERSISTENT => true]],
            'replica'       => [['host' => 'p:replica.example.test'], 'not-an-array'],
        ]);

        self::assertSame([false, 'db.example.test', [PDO::ATTR_TIMEOUT => 5]], [$params['persistent'], $params['host'], $params['driverOptions']]);
        self::assertSame(['host' => 'primary.example.test', 'persistent' => false, 'driverOptions' => []], $params['primary']);
        self::assertSame([['host' => 'replica.example.test', 'persistent' => false], 'not-an-array'], $params['replica']);
        self::assertSame(['driver' => 'pdo_sqlite', 'persistent' => false], CredentialHealthConnection::nonPersistent(['driver' => 'pdo_sqlite']));
    }

    public function testThePersistentHostConnectionGetsASeparateDedicatedSession(): void
    {
        $persistent = HealthDatabase::connect(null, true);
        $persistent->fetchOne('SELECT 1');
        $connections = new CredentialHealthConnection($persistent);

        self::assertFalse($connections->isShared());
        self::assertFalse($connections->get()->getParams()['persistent'] ?? true);
        $id = CredentialHealthConnection::sessionId($persistent);
        if ($id !== null) {
            self::assertNotSame($id, CredentialHealthConnection::sessionId($connections->get()), 'another server session');
        }
        $persistent->close();
    }

    public function testAMatchingSessionIdFallsBackToTheSharedRules(): void
    {
        $this->connection->fetchOne('SELECT 1');
        $same = new CredentialHealthConnection($this->connection, true, static fn (Connection $c): string => '42');
        self::assertTrue($same->isShared(), 'the dedicated connection turned out to be the host\'s session');

        $unknown = new CredentialHealthConnection($this->connection, true, static fn (Connection $c): ?string => null);
        self::assertFalse($unknown->isShared(), 'no session id to compare: separate parameters are trusted');

        $calls       = 0;
        $notOpen     = HealthDatabase::connect();
        $notCompared = new CredentialHealthConnection($notOpen, true, static function (Connection $c) use (&$calls): string {
            ++$calls;

            return '42';
        });
        self::assertFalse($notCompared->isShared());
        self::assertSame(0, $calls, 'a configured connection that is not connected is never opened for the check');
        self::assertFalse($notOpen->isConnected());
    }

    /**
     * One native connection behind the configured and the dedicated connection is one session, whatever the ids.
     */
    public function testOneNativeConnectionIsNoDedicatedSession(): void
    {
        $configuration = new Configuration();
        $configuration->setMiddlewares([new SharedSessionMiddleware()]);
        $configured = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => sys_get_temp_dir() . '/slack-kit-one-native-connection.sqlite'], $configuration);
        $configured->fetchOne('SELECT 1');
        $connections = new CredentialHealthConnection($configured, true, static fn (Connection $c): string => $c === $configured ? '1' : '2');

        self::assertTrue($connections->isShared());
        $configured->close();
    }

    public function testSessionIds(): void
    {
        $id       = CredentialHealthConnection::sessionId($this->connection);
        $platform = $this->connection->getDatabasePlatform();
        self::assertSame($platform instanceof AbstractMySQLPlatform || $platform instanceof PostgreSQLPlatform, $id !== null && $id !== '');

        $fake          = new FakePlatformMiddleware(new MySQLPlatform());
        $configuration = new Configuration();
        $configuration->setMiddlewares([$fake]);
        $mysqlOnSqlite = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $configuration);
        self::assertNull(CredentialHealthConnection::sessionId($mysqlOnSqlite), 'an unreadable id is unknown');
    }

    public function testDoctrineConnectionParametersStayReadable(): void
    {
        // CredentialHealthConnection relies on Connection::getParams() (DBAL @internal, public in 3.8 and 4).
        self::assertTrue((new ReflectionMethod(Connection::class, 'getParams'))->isPublic());
        $params = HealthDatabase::connect(null, true)->getParams();
        self::assertSame(HealthDatabase::params()['driver'] ?? null, $params['driver'] ?? null);
        self::assertTrue($params['persistent'] ?? false);
    }

    public function testTheMySqlDedicatedSessionBoundsItsLockWait(): void
    {
        $fake          = new FakePlatformMiddleware(new MySQLPlatform());
        $configuration = new Configuration();
        $configuration->setMiddlewares([$fake]);
        $params = ['driver' => 'pdo_sqlite', 'path' => sys_get_temp_dir() . '/slack-kit-health-fake-mysql.sqlite'];
        $setup  = DriverManager::getConnection($params);
        HealthDatabase::reset($setup);
        $setup->close();

        $configured = DriverManager::getConnection($params, $configuration);
        $configured->fetchOne('SELECT 1');
        $dedicated = new DbalCredentialHealthStore($configured, HealthDatabase::TABLE, true, new RecordingLogger(), static fn (Connection $c): string => $c === $configured ? '1' : '2');
        $dedicated->recordSuccess(self::KEY, $this->at(0));
        $dedicated->recordFailure(self::KEY, FailureCategory::Auth, '2xx', 'invalid_auth', $this->at(1));
        self::assertSame(['SET SESSION innodb_lock_wait_timeout = 2', 'SET SESSION innodb_lock_wait_timeout = 2'], $fake->settings);

        $fake->settings = [];
        (new DbalCredentialHealthStore($configured, HealthDatabase::TABLE))->recordFailure(self::KEY, FailureCategory::Auth, '2xx', 'not_authed', $this->at(2));
        self::assertSame([], $fake->settings, 'never set on a connection shared with the host');
        $configured->close();
    }

    public function testALazyConfiguredConnectionIsCheckedOnTheFirstWriteOnceConnected(): void
    {
        [$configured, $fake, $params] = $this->fakeMySql('slack-kit-health-lazy.sqlite');
        $calls                        = new ArrayObject();
        $dedicated                    = new DbalCredentialHealthStore($configured, HealthDatabase::TABLE, true, new RecordingLogger(), static function (Connection $c) use ($calls, $configured): string {
            $calls->append($c);

            return $c === $configured ? '1' : '2';
        });

        // Not connected yet: the write goes through the dedicated session, unchecked, its lock wait bounded for the
        // write only and restored afterwards.
        $dedicated->recordSuccess(self::KEY, $this->at(0));
        self::assertFalse($configured->isConnected(), 'never opened for the check');
        self::assertNull($dedicated->connections()->separateSession());
        self::assertSame([['SET SESSION innodb_lock_wait_timeout = 2', 'SET SESSION innodb_lock_wait_timeout = 50'], 0], [$fake->settings, $calls->count()]);
        $fake->settings = [];

        // Connected later: the first write compares the sessions, then the result is kept for these connections.
        $configured->fetchOne('SELECT 1');
        $dedicated->recordFailure(self::KEY, FailureCategory::Auth, '2xx', 'invalid_auth', $this->at(1));
        $dedicated->recordFailure(self::KEY, FailureCategory::Auth, '2xx', 'not_authed', $this->at(2));
        self::assertSame(['SET SESSION innodb_lock_wait_timeout = 2', 'SET SESSION innodb_lock_wait_timeout = 2'], $fake->settings, 'confirmed: the plain SET');
        self::assertCount(2, $calls, 'one comparison (different ids: no second read)');

        // A reconnect of the configured connection compares again.
        $configured->close();
        $configured->fetchOne('SELECT 1');
        self::assertTrue($dedicated->connections()->separateSession());
        self::assertCount(4, $calls);

        $check = DriverManager::getConnection($params);
        self::assertSame('not_authed', $check->fetchOne('SELECT failure_code FROM ' . HealthDatabase::TABLE . ' WHERE credential_key = ?', [self::KEY]));
        $check->close();
        $configured->close();
    }

    public function testTheSameSessionFoundOnTheFirstWriteIsNeverWrittenOn(): void
    {
        [$configured, $fake] = $this->fakeMySql('slack-kit-health-same.sqlite');
        $logger              = new RecordingLogger();
        $dedicated           = new DbalCredentialHealthStore($configured, HealthDatabase::TABLE, true, $logger, static fn (Connection $c): string => '42');
        $dedicated->recordSuccess(self::KEY, $this->at(0));
        self::assertFalse($dedicated->connections()->isShared(), 'not comparable when it was built');

        $configured->fetchOne('SELECT 1');
        $dedicated->recordFailure(self::KEY, FailureCategory::Auth, '2xx', 'invalid_auth', $this->at(1));
        self::assertFalse($dedicated->markRevoked(self::KEY, 'token_revoked', $this->at(1)));
        $dedicated->forget(self::KEY);

        self::assertFalse($dedicated->connections()->separateSession());
        self::assertSame(['warning', 'debug', 'debug'], array_map(static fn (array $r): string => $r['level'], $logger->records), 'no exception to the host, a warning once');
        self::assertStringContainsString('same database session', $logger->records[0]['message']);
        self::assertSame(['SET SESSION innodb_lock_wait_timeout = 2', 'SET SESSION innodb_lock_wait_timeout = 50'], $fake->settings, 'only the unchecked first write, restored; never a SET once the same session was found');
        $rows = iterator_to_array($dedicated->rows(), false);
        self::assertCount(1, $rows, 'the report reads under the shared rules');
        self::assertSame([self::NOW, null, null], [$rows[0]->lastSuccessAt, $rows[0]->lastFailureAt, $rows[0]->revokedAt], 'nothing written once the same session was found');

        // In a host transaction the report still reads in a savepoint of the configured connection.
        $configured->beginTransaction();
        self::assertCount(1, iterator_to_array($dedicated->rows(), false));
        $configured->rollBack();
        $configured->close();
    }

    public function testALazyConfiguredConnectionIsCheckedOnTheRealDatabase(): void
    {
        $sql        = [];
        $hook       = new SqlHookMiddleware();
        $hook->hook = static function (string $statement) use (&$sql): void {
            $sql[] = $statement;
        };
        $configured = HealthDatabase::connect($hook);
        $dedicated  = new DbalCredentialHealthStore($configured, HealthDatabase::TABLE, true);
        $dedicated->recordSuccess(self::KEY, $this->at(0));
        $sets  = static fn (array $sql): array => array_values(array_filter($sql, static fn (string $s): bool => str_starts_with($s, 'SET SESSION')));
        $mysql = $dedicated->connections()->get()->getDatabasePlatform() instanceof AbstractMySQLPlatform;
        $saved = $mysql ? $dedicated->connections()->get()->fetchOne('SELECT @@SESSION.innodb_lock_wait_timeout') : null;
        self::assertSame($mysql ? ['SET SESSION innodb_lock_wait_timeout = 2', 'SET SESSION innodb_lock_wait_timeout = ' . $saved] : [], $sets($sql), 'unchecked: bounded for the write, then restored');
        self::assertFalse($configured->isConnected());
        $sql = [];

        $configured->fetchOne('SELECT 1');
        $dedicated->recordFailure(self::KEY, FailureCategory::Auth, '2xx', 'invalid_auth', $this->at(1));
        self::assertSame($this->onServer() ? true : null, $dedicated->connections()->separateSession(), 'a separate session on every server; SQLite has no session id');
        self::assertSame($mysql ? ['SET SESSION innodb_lock_wait_timeout = 2'] : [], $sets($sql));
        self::assertSame('invalid_auth', $this->row()->failureCode);
        $configured->close();
    }

    public function testTheDedicatedConnectionCommitsWhateverTheHostAutoCommitSetting(): void
    {
        $configuration = new Configuration();
        $configuration->setAutoCommit(false);
        $configured = DriverManager::getConnection(HealthDatabase::params(), $configuration); // @phpstan-ignore argument.type
        $dedicated  = new DbalCredentialHealthStore($configured, HealthDatabase::TABLE, true);
        $dedicated->recordFailure(self::KEY, FailureCategory::Auth, '2xx', 'invalid_auth', $this->at(0));
        $dedicated->recordSuccess(self::KEY, $this->at(1));

        $own = $dedicated->connections()->get();
        self::assertNotSame($configured, $own);
        self::assertTrue($own->isAutoCommit());
        self::assertFalse($own->isTransactionActive(), 'no transaction left open');
        self::assertFalse($configuration->getAutoCommit(), 'the shared Configuration is untouched');
        // Another session sees both writes.
        self::assertSame([self::NOW, self::NOW + 1], [$this->row()->lastFailureAt, $this->row()->lastSuccessAt]);
        $own->close();
    }

    /**
     * 1.14.3: a server session whose autocommit an init command turned off (DBAL cannot see it), with the configured
     * connection open or not yet open: every write commits, and no read leaves a snapshot open behind it.
     */
    #[DataProvider('hostStates')]
    public function testAnInitCommandThatTurnsAutocommitOffNeverDropsTheWrites(bool $connected): void
    {
        $params = HealthDatabase::params();
        $mysql  = $this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform;
        if ($mysql) {
            $params['driverOptions'] = [self::MYSQL_INIT_COMMAND => 'SET autocommit = 0'];
        }
        $configured = DriverManager::getConnection($params); // @phpstan-ignore argument.type
        if ($connected) {
            $configured->fetchOne('SELECT 1');
        }
        $dedicated = new DbalCredentialHealthStore($configured, HealthDatabase::TABLE, true);
        $dedicated->recordFailure(self::KEY, FailureCategory::Auth, '2xx', 'invalid_auth', $this->at(0));
        self::assertSame(['invalid_auth'], array_map(static fn (CredentialHealthRow $r): ?string => $r->failureCode, iterator_to_array($this->store->rows(), false)), 'the first write is committed');
        self::assertCount(1, iterator_to_array($dedicated->rows(), false));
        $this->store->recordSuccess('slack.bot_token.default', $this->at(0));
        self::assertCount(2, iterator_to_array($dedicated->rows(), false), 'the report is not read from an old snapshot');

        $dedicated->recordSuccess(self::KEY, $this->at(1));
        self::assertSame(self::NOW + 1, $this->rowOf($this->store)->lastSuccessAt);
        $dedicated->recordSuccess(self::KEY, $this->at(2)); // throttled: one read
        self::assertTrue($this->store->markRevoked(self::KEY, 'token_revoked', $this->at(3)));
        self::assertFalse($dedicated->markRevoked(self::KEY, 'token_revoked', $this->at(4)), 'another session recorded it');
        $dedicated->forget(self::KEY);
        self::assertCount(1, iterator_to_array($this->store->rows(), false), 'the delete is committed');

        if ($mysql) {
            self::assertSame($connected ? 1 : 0, (int) $dedicated->connections()->get()->fetchOne('SELECT @@SESSION.autocommit'), 'a session not checked yet gets its own value back');
            self::assertSame(0, (int) $configured->fetchOne('SELECT @@SESSION.autocommit'), 'the session of the host is untouched');
        }
        $dedicated->connections()->get()->close();
        $configured->close();
    }

    /**
     * 1.14.3, on a fake MySQL session (the real ones run in CI): autocommit is turned on around each statement of a
     * session not checked yet and its value given back; a session confirmed to be another one keeps it on.
     */
    public function testAutocommitIsTurnedOnOnlyWhereItIsOff(): void
    {
        [$configured, $fake] = $this->fakeMySql('slack-kit-health-autocommit.sqlite');
        $fake->autocommit    = 0;
        $dedicated           = new DbalCredentialHealthStore($configured, HealthDatabase::TABLE, true, new RecordingLogger(), static fn (Connection $c): string => $c === $configured ? '1' : '2');
        $around              = ['SET SESSION autocommit = 1', 'SET SESSION autocommit = 0'];

        self::assertSame([], iterator_to_array($dedicated->rows(), false));
        self::assertSame($around, $fake->settings);
        $fake->settings = [];
        $dedicated->recordSuccess(self::KEY, $this->at(0));
        self::assertSame([...$around, 'SET SESSION autocommit = 1', 'SET SESSION innodb_lock_wait_timeout = 2', 'SET SESSION innodb_lock_wait_timeout = 50', 'SET SESSION autocommit = 0'], $fake->settings, 'the read, then the write');

        $configured->fetchOne('SELECT 1');
        $fake->settings = [];
        $dedicated->recordFailure(self::KEY, FailureCategory::Auth, '2xx', 'invalid_auth', $this->at(1));
        self::assertSame(['SET SESSION autocommit = 1', 'SET SESSION innodb_lock_wait_timeout = 2'], $fake->settings, 'confirmed: once, and kept');

        $fake->autocommit = 0;
        $fake->settings   = [];
        $shared           = new DbalCredentialHealthStore($configured, HealthDatabase::TABLE);
        $shared->recordSuccess(self::KEY, $this->at(2));
        self::assertCount(1, iterator_to_array($shared->rows(), false));
        self::assertSame([], $fake->settings, 'never on a connection shared with the host');
        $configured->close();
    }

    /**
     * 1.14.3: a health connection that would keep the outcome uncommitted is not written on.
     */
    public function testAnExplicitConnectionThatDoesNotCommitByItselfIsSkipped(): void
    {
        [$configured, $fake] = $this->fakeMySql('slack-kit-health-explicit.sqlite');
        $fake->autocommit    = 0;
        $logger              = new RecordingLogger();
        $shared              = new DbalCredentialHealthStore($configured, HealthDatabase::TABLE, false, $logger);
        $shared->recordSuccess(self::KEY, $this->at(0));
        $fake->autocommit = 1;
        $configured->executeStatement('BEGIN');
        $shared->recordSuccess(self::KEY, $this->at(0));
        $configured->executeStatement('ROLLBACK');
        // PDO's own SQLite flag follows an SQL BEGIN since PHP 8.4 only; a server's is read in HostSessionTest.
        self::assertGreaterThanOrEqual(1, count($logger->records));
        self::assertStringContainsString('does not commit by itself', $logger->records[0]['message']);
        self::assertSame([], iterator_to_array($shared->rows(), false));
        self::assertSame([], $fake->settings);
        $configured->close();

        $configuration = new Configuration();
        $configuration->setAutoCommit(false);
        $manual = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => sys_get_temp_dir() . '/slack-kit-health-explicit.sqlite'], $configuration);
        $store  = new DbalCredentialHealthStore($manual, HealthDatabase::TABLE, false, $logger);
        $store->recordSuccess(self::KEY, $this->at(0));
        self::assertFalse($manual->isConnected(), 'auto_commit off: not even opened');
    }

    /**
     * 1.14.3: the write of an explicit primary / replica connection goes to the primary, checked there again.
     */
    public function testAnExplicitPrimaryReplicaConnectionIsCheckedOnThePrimary(): void
    {
        $path     = sys_get_temp_dir() . '/slack-kit-health-explicit-primary.sqlite';
        $setup    = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $path]);
        $store    = HealthDatabase::reset($setup);
        $explicit = DriverManager::getConnection(['wrapperClass' => PrimaryReadReplicaConnection::class, 'driver' => 'pdo_sqlite', 'primary' => ['path' => $path], 'replica' => [['path' => $path]]]);
        $health   = new DbalCredentialHealthStore($explicit, HealthDatabase::TABLE);
        $health->recordFailure(self::KEY, FailureCategory::Auth, '2xx', 'invalid_auth', $this->at(0));
        self::assertSame('invalid_auth', $this->rowOf($store)->failureCode);
        $explicit->close();
        $setup->close();

        $fake          = new FakePlatformMiddleware(new MySQLPlatform());
        $configuration = new Configuration();
        $configuration->setMiddlewares([$fake]);
        $explicit       = DriverManager::getConnection(['wrapperClass' => PrimaryReadReplicaConnection::class, 'driver' => 'pdo_sqlite', 'primary' => ['path' => $path], 'replica' => [['path' => $path]]], $configuration);
        $logger         = new RecordingLogger();
        $fake->onSelect = static function (string $sql) use ($fake): void {
            // The replica's session commits, the primary's does not.
            if (str_starts_with($sql, 'SELECT credential_key')) {
                $fake->autocommit = 0;
            }
        };
        (new DbalCredentialHealthStore($explicit, HealthDatabase::TABLE, false, $logger))->recordSuccess(self::KEY, $this->at(1));
        self::assertCount(1, $logger->records);
        $explicit->close();
    }

    /**
     * 1.14.3: a dedicated connection that a driver layer opens on a session with a transaction in progress.
     */
    public function testATransactionOpenInAnUncheckedSessionIsLeftAlone(): void
    {
        $path             = sys_get_temp_dir() . '/slack-kit-health-shared-session.sqlite';
        $setup            = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $path]);
        $store            = HealthDatabase::reset($setup);
        $fake             = new FakePlatformMiddleware(new MySQLPlatform());
        $fake->autocommit = 0;
        $configuration    = new Configuration();
        $configuration->setMiddlewares([$fake, new SharedSessionMiddleware()]);
        $owner = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $path], $configuration);
        $owner->beginTransaction();
        $logger    = new RecordingLogger();
        $dedicated = new DbalCredentialHealthStore(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $path], $configuration), HealthDatabase::TABLE, true, $logger);
        $dedicated->recordSuccess(self::KEY, $this->at(0));

        self::assertCount(1, $logger->records);
        self::assertSame([], iterator_to_array($dedicated->rows(), false), 'a report read leaves the setting alone too');
        self::assertSame([], $fake->settings);
        $owner->rollBack();
        self::assertSame([], iterator_to_array($store->rows(), false));
        $owner->close();
        $setup->close();
    }

    public function testTheDedicatedParametersAreThoseOfThePrimary(): void
    {
        self::assertSame(
            ['host' => 'primary.example.test', 'driver' => 'pdo_mysql', 'serverVersion' => '8.4', 'persistent' => false],
            CredentialHealthConnection::dedicatedParams([
                'wrapperClass'  => PrimaryReadReplicaConnection::class,
                'driver'        => 'pdo_mysql',
                'serverVersion' => '8.4',
                'keepReplica'   => true,
                'primary'       => ['host' => 'p:primary.example.test'],
                'replica'       => [['host' => 'replica.example.test']],
            ]),
        );
        self::assertSame(Connection::class, CredentialHealthConnection::dedicatedParams(['wrapperClass' => Connection::class, 'primary' => ['host' => 'db'], 'replica' => []])['wrapperClass'] ?? null, 'another wrapper class is kept');
        self::assertSame(['host' => 'db', 'persistent' => false], CredentialHealthConnection::dedicatedParams(['host' => 'db']));
    }

    /**
     * 1.14.3: a session id read on a replica is another server's; it is compared once the host is on the primary.
     */
    public function testASessionOnAReplicaIsNotCompared(): void
    {
        $path       = sys_get_temp_dir() . '/slack-kit-health-primary.sqlite';
        $configured = DriverManager::getConnection(['wrapperClass' => PrimaryReadReplicaConnection::class, 'driver' => 'pdo_sqlite', 'primary' => ['path' => $path], 'replica' => [['path' => $path]]]);
        self::assertInstanceOf(PrimaryReadReplicaConnection::class, $configured);
        $configured->fetchOne('SELECT 1');
        $connections = new CredentialHealthConnection($configured, true, static fn (Connection $c): string => '42');

        self::assertFalse($connections->isShared());
        self::assertNull($connections->separateSession(), 'on a replica: unchecked');
        $configured->ensureConnectedToPrimary();
        self::assertFalse($connections->separateSession());
        $configured->close();
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function hostStates(): iterable
    {
        yield 'configured connection open' => [true];
        yield 'configured connection not open yet' => [false];
    }

    /**
     * 1.14.3: with a primary / replica connection the dedicated session is a plain one on the primary; the replica here
     * has no table, so a read there fails.
     */
    public function testThePrimaryIsReadAndWrittenWithAPrimaryReplicaConnection(): void
    {
        $replica    = ['path' => sys_get_temp_dir() . '/slack-kit-health-replica.sqlite', 'driverOptions' => [PDO::ATTR_PERSISTENT => true]];
        $primary    = ['path' => sys_get_temp_dir() . '/slack-kit-health-primary.sqlite', 'driverOptions' => [PDO::ATTR_PERSISTENT => true, PDO::ATTR_TIMEOUT => 10]];
        $reader     = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $primary['path']]);
        $store      = HealthDatabase::reset($reader);
        $configured = DriverManager::getConnection(['wrapperClass' => PrimaryReadReplicaConnection::class, 'driver' => 'pdo_sqlite', 'keepReplica' => true, 'primary' => $primary, 'replica' => [$replica]]);
        $configured->fetchOne('SELECT 1'); // on the replica

        $dedicated = new DbalCredentialHealthStore($configured, HealthDatabase::TABLE, true);
        $dedicated->recordFailure(self::KEY, FailureCategory::Auth, '2xx', 'invalid_auth', $this->at(0));
        $dedicated->recordSuccess(self::KEY, $this->at(1));

        self::assertSame(self::NOW + 1, $this->rowOf($store)->lastSuccessAt);
        self::assertSame(self::NOW + 1, $this->rowOf($dedicated)->lastSuccessAt, 'the report reads the primary');
        $own = $dedicated->connections()->get();
        self::assertNotInstanceOf(PrimaryReadReplicaConnection::class, $own);
        self::assertSame([$primary['path'], [PDO::ATTR_TIMEOUT => 10]], [$own->getParams()['path'] ?? null, $own->getParams()['driverOptions'] ?? null]);
        $own->close();
        $configured->close();
        $reader->close();
    }

    public function testASingleCoincidentalIdMatchIsNotKept(): void
    {
        [$configured] = $this->fakeMySql('slack-kit-health-coincidence.sqlite');
        $configured->fetchOne('SELECT 1');
        $ids      = new ArrayObject(['7', '7', '7', '8']);
        $sequence = static function (Connection $c) use ($ids): string {
            $queue = $ids->getArrayCopy();
            $id    = (string) array_shift($queue);
            $ids->exchangeArray($queue);

            return $id;
        };
        $connections = new CredentialHealthConnection($configured, true, $sequence);
        self::assertFalse($connections->isShared(), 'the resolver\'s second read differed');

        $ids->exchangeArray(['7', '7', '7', '7']);
        $refused = new CredentialHealthConnection($configured, true, $sequence);
        self::assertTrue($refused->isShared(), 'a confirmed match falls back to the shared rules');
        $configured->close();
    }

    public function testAWriteIsRefusedWhenTheSessionCheckChangesBeforeIt(): void
    {
        /** @var ArrayObject<string, Connection> $late */
        $late       = new ArrayObject();
        $hook       = new SqlHookMiddleware();
        $hook->hook = static function (string $sql) use ($late): void {
            // The configured connection connects between the store's read and its write.
            $configured = $late['configured'] ?? null;
            if ($configured instanceof Connection && !$configured->isConnected() && str_starts_with($sql, 'SELECT credential_key')) {
                $configured->fetchOne('SELECT 1');
            }
        };
        $configured         = HealthDatabase::connect($hook);
        $late['configured'] = $configured;
        $logger             = new RecordingLogger();
        $dedicated          = new DbalCredentialHealthStore($configured, HealthDatabase::TABLE, true, $logger, static fn (Connection $c): string => '42');
        $dedicated->recordSuccess(self::KEY, $this->at(0));

        self::assertTrue($configured->isConnected());
        self::assertSame(['warning', 'debug'], array_map(static fn (array $r): string => $r['level'], $logger->records), 'the insert, then the update after the re-read: both refused');
        self::assertSame([], iterator_to_array($this->store->rows(), false), 'nothing written');
        $configured->close();
    }

    public function testARealMySqlLockWaitOfAnUncheckedSessionGivesUp(): void
    {
        $configured = HealthDatabase::connect();
        $dedicated  = new DbalCredentialHealthStore($configured, HealthDatabase::TABLE, true);
        $dedicated->recordSuccess(self::KEY, $this->at(0));
        self::assertNull($dedicated->connections()->separateSession(), 'unchecked');
        if (!$configured->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
            self::assertNotNull($this->row()->lastSuccessAt);

            return;
        }
        $before = (string) $dedicated->connections()->get()->fetchOne('SELECT @@SESSION.innodb_lock_wait_timeout');
        $holder = HealthDatabase::connect();
        $holder->beginTransaction();
        $holder->executeStatement('UPDATE ' . HealthDatabase::TABLE . ' SET updated_at = updated_at + 1 WHERE credential_key = ?', [self::KEY]);
        $started = microtime(true);
        try {
            $dedicated->recordFailure(self::KEY, FailureCategory::Auth, '2xx', 'invalid_auth', $this->at(1));
            self::fail('The write must give up after the lock wait timeout.');
        } catch (Throwable) {
            self::assertLessThan(10.0, microtime(true) - $started);
        } finally {
            $holder->rollBack();
            $holder->close();
        }
        self::assertSame($before, (string) $dedicated->connections()->get()->fetchOne('SELECT @@SESSION.innodb_lock_wait_timeout'), 'restored after the failed write');
    }

    private function onServer(): bool
    {
        return !$this->connection->getDatabasePlatform() instanceof SQLitePlatform;
    }

    /**
     * A lazy (not connected) SQLite connection that reports MySQL, on a fresh copy of the test table.
     *
     * @return array{Connection, FakePlatformMiddleware, array<string, mixed>}
     */
    private function fakeMySql(string $file): array
    {
        $fake          = new FakePlatformMiddleware(new MySQLPlatform());
        $configuration = new Configuration();
        $configuration->setMiddlewares([$fake]);
        $params = ['driver' => 'pdo_sqlite', 'path' => sys_get_temp_dir() . '/' . $file];
        $setup  = DriverManager::getConnection($params);
        HealthDatabase::reset($setup);
        $setup->close();

        return [DriverManager::getConnection($params, $configuration), $fake, $params];
    }

    public function testARealMySqlLockWaitGivesUpInsteadOfHangingTheRequest(): void
    {
        $dedicated = new DbalCredentialHealthStore($this->connection, HealthDatabase::TABLE, true);
        $dedicated->recordSuccess(self::KEY, $this->at(0));
        if (!$this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
            self::assertNotNull($this->row()->lastSuccessAt);

            return;
        }
        $holder = HealthDatabase::connect();
        $holder->beginTransaction();
        $holder->executeStatement('UPDATE ' . HealthDatabase::TABLE . ' SET updated_at = updated_at + 1 WHERE credential_key = ?', [self::KEY]);
        $started = microtime(true);
        try {
            $dedicated->recordFailure(self::KEY, FailureCategory::Auth, '2xx', 'invalid_auth', $this->at(1));
            self::fail('The write must give up after the lock wait timeout.');
        } catch (Throwable) {
            self::assertLessThan(10.0, microtime(true) - $started);
        } finally {
            $holder->rollBack();
            $holder->close();
        }
    }

    public function testNoDedicatedSessionForAnInMemoryDatabaseOrUnusableParameters(): void
    {
        $memory = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        self::assertTrue((new CredentialHealthConnection($memory))->isShared());

        $unusable = new Connection(['driver' => 'no_such_driver'], new SQLiteDriver()); // @phpstan-ignore argument.type (deliberately unusable parameters)
        self::assertSame($unusable, (new CredentialHealthConnection($unusable))->get());
    }

    public function testPostgreSqlWritesRunWithALockTimeout(): void
    {
        $sql        = [];
        $hook       = new SqlHookMiddleware();
        $hook->hook = static function (string $statement) use (&$sql): void {
            $sql[] = $statement;
        };
        $connection = HealthDatabase::connect($hook);
        $store      = new DbalCredentialHealthStore($connection, HealthDatabase::TABLE);
        $store->recordSuccess(self::KEY, $this->at(0));
        $store->recordFailure(self::KEY, FailureCategory::Auth, '2xx', 'invalid_auth', $this->at(1));
        $store->recordFailure(self::KEY, FailureCategory::Auth, '2xx', 'invalid_auth', $this->at(2));

        $timeouts = array_values(array_filter($sql, static fn (string $s): bool => str_starts_with($s, 'SET LOCAL lock_timeout')));
        $writes   = array_values(array_filter($sql, static fn (string $s): bool => str_starts_with($s, 'INSERT') || str_starts_with($s, 'UPDATE')));
        self::assertCount(2, $writes, 'a throttled call is one read and no write');
        $postgres = $connection->getDatabasePlatform() instanceof PostgreSQLPlatform;
        self::assertSame($postgres ? ["SET LOCAL lock_timeout = '" . DbalCredentialHealthStore::LOCK_TIMEOUT . "'", "SET LOCAL lock_timeout = '" . DbalCredentialHealthStore::LOCK_TIMEOUT . "'"] : [], $timeouts);
        if (!$postgres) {
            return;
        }
        // Another session holds the row: the write gives up after the lock timeout instead of hanging the request.
        $holder = HealthDatabase::connect();
        $holder->beginTransaction();
        $holder->executeStatement('UPDATE ' . HealthDatabase::TABLE . ' SET updated_at = updated_at WHERE credential_key = ?', [self::KEY]);
        $started = microtime(true);
        try {
            $store->recordSuccess(self::KEY, $this->at(3));
            self::fail('The write must time out.');
        } catch (Throwable) {
            self::assertLessThan(10.0, microtime(true) - $started);
        } finally {
            $holder->rollBack();
            $holder->close();
        }
        self::assertFalse($connection->isTransactionActive(), 'the write\'s own transaction was rolled back');
    }

    public function testAConcurrentFirstFailureFallsBackToTheConditionalUpdate(): void
    {
        $hook  = new SqlHookMiddleware();
        $other = new DbalCredentialHealthStore(HealthDatabase::connect(), HealthDatabase::TABLE);
        $done  = false;
        // Between this worker's read (no row) and its insert, another worker inserts a success.
        $hook->hook = static function (string $sql) use (&$done, $other): void {
            if (!$done && str_starts_with($sql, 'INSERT')) {
                $done = true;
                $other->recordSuccess(self::KEY, new DateTimeImmutable('@' . self::NOW));
            }
        };
        (new DbalCredentialHealthStore(HealthDatabase::connect($hook), HealthDatabase::TABLE))->recordFailure(self::KEY, FailureCategory::Auth, '2xx', 'invalid_auth', $this->at(1));

        $row = $this->row();
        self::assertSame(self::NOW, $row->lastSuccessAt, 'the other worker\'s insert');
        self::assertSame(self::NOW + 1, $row->lastFailureAt, 'this worker\'s outcome change, applied by the conditional update');
    }

    public function testThePostgreSqlWritePathRunsEachWriteInItsOwnTransactionWithALockTimeout(): void
    {
        $fake          = new FakePlatformMiddleware();
        $hook          = new SqlHookMiddleware();
        $configuration = new Configuration();
        $configuration->setMiddlewares([$fake, $hook]);
        $params = ['driver' => 'pdo_sqlite', 'path' => sys_get_temp_dir() . '/slack-kit-health-fake-pg.sqlite'];
        $setup  = DriverManager::getConnection($params);
        HealthDatabase::reset($setup);
        $setup->close();
        $connection = DriverManager::getConnection($params, $configuration);
        self::assertInstanceOf(PostgreSQLPlatform::class, $connection->getDatabasePlatform());
        $store = new DbalCredentialHealthStore($connection, HealthDatabase::TABLE);

        $store->recordSuccess(self::KEY, $this->at(0));
        $store->recordFailure(self::KEY, FailureCategory::Auth, '2xx', 'invalid_auth', $this->at(1));
        self::assertSame(["SET LOCAL lock_timeout = '2s'", "SET LOCAL lock_timeout = '2s'"], $fake->settings);
        self::assertFalse($connection->isTransactionActive());
        self::assertSame([self::NOW, self::NOW + 1], [$this->rowOf($store)->lastSuccessAt, $this->rowOf($store)->lastFailureAt]);

        // A concurrent first insert: the duplicate key rolls this write's own transaction back, the conditional update
        // then records the revocation, and nothing stays open.
        $other      = DriverManager::getConnection($params);
        $done       = false;
        $hook->hook = static function (string $sql) use (&$done, $other): void {
            if (!$done && str_starts_with($sql, 'INSERT')) {
                $done = true;
                $other->insert(HealthDatabase::TABLE, ['credential_key' => 'slack.bot_token.default', 'transport_failures' => 0, 'updated_at' => self::NOW]);
            }
        };
        self::assertTrue($store->markRevoked('slack.bot_token.default', 'token_revoked', $this->at(2)));
        self::assertTrue($done);
        self::assertFalse($connection->isTransactionActive());
        $other->close();
        $connection->close();
    }

    public function testAConcurrentFirstRevocationFallsBackToTheConditionalUpdate(): void
    {
        $hook       = new SqlHookMiddleware();
        $other      = new DbalCredentialHealthStore(HealthDatabase::connect(), HealthDatabase::TABLE);
        $done       = false;
        $hook->hook = static function (string $sql) use (&$done, $other): void {
            if (!$done && str_starts_with($sql, 'INSERT')) {
                $done = true;
                $other->recordFailure(self::KEY, FailureCategory::Revoked, '2xx', 'token_revoked', new DateTimeImmutable('@' . self::NOW));
            }
        };
        self::assertTrue((new DbalCredentialHealthStore(HealthDatabase::connect($hook), HealthDatabase::TABLE))->markRevoked(self::KEY, 'app_uninstalled', $this->at(1)));
        self::assertSame([self::NOW, self::NOW + 1, 'app_uninstalled'], [$this->row()->lastFailureAt, $this->row()->revokedAt, $this->row()->revokedCode]);
    }

    public function testAConcurrentFirstSuccessFallsBackToTheConditionalUpdate(): void
    {
        $hook       = new SqlHookMiddleware();
        $other      = new DbalCredentialHealthStore(HealthDatabase::connect(), HealthDatabase::TABLE);
        $done       = false;
        $hook->hook = static function (string $sql) use (&$done, $other): void {
            if (!$done && str_starts_with($sql, 'INSERT')) {
                $done = true;
                $other->recordFailure(self::KEY, FailureCategory::Auth, '2xx', 'invalid_auth', new DateTimeImmutable('@' . self::NOW));
            }
        };
        (new DbalCredentialHealthStore(HealthDatabase::connect($hook), HealthDatabase::TABLE))->recordSuccess(self::KEY, $this->at(1));
        self::assertSame([self::NOW, self::NOW + 1], [$this->row()->lastFailureAt, $this->row()->lastSuccessAt]);
    }

    public function testAnInsertFailureOtherThanADuplicateIsRethrown(): void
    {
        $hook       = new SqlHookMiddleware();
        $hook->hook = static function (string $sql): void {
            if (str_starts_with($sql, 'INSERT')) {
                throw new RuntimeException('injected');
            }
        };
        $broken = HealthDatabase::connect($hook);
        try {
            (new DbalCredentialHealthStore($broken, HealthDatabase::TABLE))->recordSuccess(self::KEY, $this->at(0));
            self::fail('The insert failure must surface.');
        } catch (RuntimeException $e) {
            self::assertSame('injected', $e->getMessage());
        }
        self::assertFalse($broken->isTransactionActive());
        self::assertSame([], iterator_to_array($this->store->rows(), false));
    }

    private function at(int $offset): DateTimeImmutable
    {
        return new DateTimeImmutable('@' . (self::NOW + $offset));
    }

    private function rowOf(DbalCredentialHealthStore $store): CredentialHealthRow
    {
        foreach ($store->rows() as $row) {
            if ($row->key === self::KEY) {
                return $row;
            }
        }
        self::fail('No row for ' . self::KEY);
    }

    private function row(): CredentialHealthRow
    {
        foreach ($this->store->rows() as $row) {
            if ($row->key === self::KEY) {
                return $row;
            }
        }
        self::fail('No row for ' . self::KEY);
    }
}
