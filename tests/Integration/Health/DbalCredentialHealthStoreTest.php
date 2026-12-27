<?php

declare(strict_types=1);

namespace Nowo\SlackKitBundle\Tests\Integration\Health;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use InvalidArgumentException;
use Nowo\CredentialHealthContract\FailureCategory;
use Nowo\SlackKitBundle\Health\CredentialHealthRow;
use Nowo\SlackKitBundle\Health\DbalCredentialHealthStore;
use Nowo\SlackKitBundle\Tests\Support\HealthDatabase;
use Nowo\SlackKitBundle\Tests\Support\SqlHookMiddleware;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

use function iterator_to_array;
use function str_starts_with;

/**
 * The DBAL outcome store on the test database (SQLite locally; MySQL 8.4, MariaDB 11.4 and PostgreSQL 16 / 17 in CI
 * through SLACK_KIT_TEST_DATABASE_URL): throttling, outcome changes, revocation transitions, savepoints, and a
 * concurrent first insert.
 */
final class DbalCredentialHealthStoreTest extends TestCase
{
    private const KEY = 'slack.installation.default.t00000000';

    private const NOW = 1_793_836_800;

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
        self::assertFalse($this->store->markRevoked(self::KEY, 'token_revoked', $this->at(0)), 'no row: no transition');

        $this->store->recordFailure(self::KEY, FailureCategory::Revoked, '2xx', 'token_revoked', $this->at(0));
        self::assertTrue($this->store->markRevoked(self::KEY, 'token_revoked', $this->at(0)));
        self::assertFalse($this->store->markRevoked(self::KEY, 'account_inactive', $this->at(5)), 'already revoked');
        self::assertSame([self::NOW, 'token_revoked'], [$this->row()->revokedAt, $this->row()->revokedCode]);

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

    public function testWritesInsideACallerTransactionUseSavepointsAndAFailureLeavesTheTransactionUsable(): void
    {
        $this->connection->beginTransaction();
        $this->store->recordSuccess(self::KEY, $this->at(0));
        $this->store->recordFailure(self::KEY, FailureCategory::Auth, '2xx', 'invalid_auth', $this->at(1));
        self::assertTrue($this->store->markRevoked(self::KEY, 'token_revoked', $this->at(1)));

        $missing = new DbalCredentialHealthStore($this->connection, 'slack_kit_missing_table');
        try {
            $missing->recordSuccess(self::KEY, $this->at(2));
            self::fail('A missing table must fail.');
        } catch (Throwable) {
        }
        // The caller's transaction still works (PostgreSQL would refuse every statement after an unrolled failure).
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM ' . HealthDatabase::TABLE));
        $this->connection->commit();
        self::assertSame(self::NOW + 1, $this->row()->revokedAt);
    }

    public function testAConcurrentFirstInsertFallsBackToTheConditionalUpdate(): void
    {
        $hook   = new SqlHookMiddleware();
        $racing = HealthDatabase::connect($hook);
        $other  = new DbalCredentialHealthStore(HealthDatabase::connect(), HealthDatabase::TABLE);
        $done   = false;
        // Between this worker's "is there a row?" read and its insert, another worker inserts a success.
        $hook->hook = static function (string $sql) use (&$done, $other): void {
            if (!$done && str_starts_with($sql, 'INSERT')) {
                $done = true;
                $other->recordSuccess(self::KEY, new DateTimeImmutable('@' . self::NOW));
            }
        };
        (new DbalCredentialHealthStore($racing, HealthDatabase::TABLE))->recordFailure(self::KEY, FailureCategory::Auth, '2xx', 'invalid_auth', $this->at(1));

        $row = $this->row();
        self::assertSame(self::NOW, $row->lastSuccessAt, 'the other worker\'s insert');
        self::assertSame(self::NOW + 1, $row->lastFailureAt, 'this worker\'s outcome change, applied by the fallback update');
    }

    public function testAConcurrentFirstInsertInsideATransactionRollsBackItsSavepoint(): void
    {
        $hook   = new SqlHookMiddleware();
        $racing = HealthDatabase::connect($hook);
        $state  = ['read' => false, 'done' => false];
        // Inside the caller's transaction, after the "is there a row?" read and right before the insert savepoint, the
        // row appears (SQLite allows one writer, so it is written through the same connection, outside the savepoint).
        $hook->hook = static function (string $sql) use (&$state, $racing): void {
            if (str_starts_with($sql, 'SELECT 1')) {
                $state['read'] = true;
            } elseif ($state['read'] && !$state['done'] && str_starts_with($sql, 'SAVEPOINT')) {
                $state['done'] = true;
                $racing->insert(HealthDatabase::TABLE, ['credential_key' => self::KEY, 'last_success_at' => self::NOW, 'transport_failures' => 0, 'updated_at' => self::NOW]);
            }
        };
        $racing->beginTransaction();
        (new DbalCredentialHealthStore($racing, HealthDatabase::TABLE))->recordFailure(self::KEY, FailureCategory::Auth, '2xx', 'invalid_auth', $this->at(1));
        $racing->commit();

        self::assertTrue($state['done']);
        $row = $this->row();
        self::assertSame(self::NOW, $row->lastSuccessAt);
        self::assertSame(self::NOW + 1, $row->lastFailureAt, 'the duplicate key rolled back only its savepoint; the fallback update applied the outcome');
    }

    public function testAnInsertFailureOtherThanADuplicateIsRethrownAfterTheSavepointRollback(): void
    {
        $hook       = new SqlHookMiddleware();
        $broken     = HealthDatabase::connect($hook);
        $hook->hook = static function (string $sql): void {
            if (str_starts_with($sql, 'INSERT') || str_starts_with($sql, 'ROLLBACK TO SAVEPOINT')) {
                throw new RuntimeException('injected');
            }
        };
        $store = new DbalCredentialHealthStore($broken, HealthDatabase::TABLE);
        try {
            $store->recordSuccess(self::KEY, $this->at(0));
            self::fail('The insert failure must surface.');
        } catch (RuntimeException $e) {
            self::assertSame('injected', $e->getMessage());
        }

        $broken->beginTransaction();
        try {
            $store->recordSuccess(self::KEY, $this->at(0));
            self::fail('The insert failure must surface inside a transaction too, even when the savepoint is gone.');
        } catch (RuntimeException $e) {
            self::assertSame('injected', $e->getMessage());
        }
        $broken->rollBack();
        self::assertSame([], iterator_to_array($this->store->rows(), false));
    }

    private function at(int $offset): DateTimeImmutable
    {
        return new DateTimeImmutable('@' . (self::NOW + $offset));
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
