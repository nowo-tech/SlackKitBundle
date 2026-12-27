<?php

declare(strict_types=1);

namespace Nowo\SlackKitBundle\Tests\Integration\Race;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Nowo\SlackKitBundle\Credentials\SlackInstallation;
use Nowo\SlackKitBundle\Credentials\SlackInstallationKey;
use Nowo\SlackKitBundle\Health\DbalCredentialHealthStore;
use Nowo\SlackKitBundle\Id\SlackTeamId;
use Nowo\SlackKitBundle\Security\SlackSecret;
use Nowo\SlackKitBundle\Tests\Support\Fake;
use Nowo\SlackKitBundle\Tests\Support\HealthDatabase;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

use function array_map;
use function array_sum;
use function explode;
use function implode;
use function iterator_to_array;
use function microtime;
use function sprintf;

use const PHP_BINARY;

/**
 * REQ-RUNTIME-003: real races between OS processes on the credential health table (SQLite file locally; MySQL,
 * MariaDB and PostgreSQL in CI). Concurrent revocations of one token dispatch the contract event exactly once;
 * concurrent first writes of mixed outcomes end in one row and no failed write. Audit ZRB-H1: the same races inside
 * overlapping host transactions (each holding its own host row lock) never deadlock and never roll back a host
 * transaction, because health writes run on the store's dedicated session.
 */
#[CoversNothing]
final class CredentialHealthRaceTest extends TestCase
{
    /** Host table of the in-transaction races. */
    public const HOST_TABLE = 'slack_kit_health_host_test';

    /** Processes per race. */
    private const PROCESSES = 4;

    /** Hard limit per process (s). */
    private const PROCESS_TIMEOUT = 30.0;

    private Connection $connection;

    private DbalCredentialHealthStore $store;

    /**
     * The workspace installation every process records for.
     */
    public static function installation(): SlackInstallation
    {
        $team = SlackTeamId::fromString(Fake::TEAM);

        return new SlackInstallation(new SlackInstallationKey(SlackInstallationKey::DEFAULT_APP, $team), SlackSecret::botToken(Fake::TOKEN), $team);
    }

    protected function setUp(): void
    {
        $this->connection = HealthDatabase::connect();
        $this->store      = HealthDatabase::reset($this->connection);
        if ($this->connection->createSchemaManager()->tablesExist([self::HOST_TABLE])) {
            $this->connection->executeStatement('DROP TABLE ' . self::HOST_TABLE);
        }
        $schema = new Schema();
        $schema->createTable(self::HOST_TABLE)->addColumn('id', 'string', ['length' => 16]);
        $schema->getTable(self::HOST_TABLE)->setPrimaryKey(['id']);
        foreach ($this->connection->getDatabasePlatform()->getCreateTableSQL($schema->getTable(self::HOST_TABLE)) as $sql) {
            $this->connection->executeStatement($sql);
        }
    }

    protected function tearDown(): void
    {
        $this->connection->close();
    }

    public function testConcurrentRevocationsDispatchTheEventExactlyOnce(): void
    {
        $results = $this->race(['token_revoked', 'token_revoked', 'account_inactive', 'token_revoked']);

        self::assertSame(1, array_sum(array_map(static fn (array $r): int => $r[0], $results)), sprintf('Exactly one process may dispatch: %s', $this->describe($results)));
        self::assertSame(0, array_sum(array_map(static fn (array $r): int => $r[1], $results)), 'no failed write: ' . $this->describe($results));
        $rows = iterator_to_array($this->store->rows(), false);
        self::assertCount(1, $rows);
        self::assertNotNull($rows[0]->revokedAt);
    }

    public function testConcurrentFirstWritesOfMixedOutcomesEndInOneRow(): void
    {
        $results = $this->race(['ok', 'invalid_auth', 'ok', 'ratelimited']);

        self::assertSame(0, array_sum(array_map(static fn (array $r): int => $r[1], $results)), 'no failed write: ' . $this->describe($results));
        $rows = iterator_to_array($this->store->rows(), false);
        self::assertCount(1, $rows);
        self::assertNotNull($rows[0]->lastSuccessAt);
        self::assertNotNull($rows[0]->lastFailureAt, 'a failure after or alongside a success is never hidden by the throttle');
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function hostConnections(): iterable
    {
        yield 'host connection' => [false];
        yield 'persistent host connection (1.14.1)' => [true];
    }

    #[DataProvider('hostConnections')]
    public function testRevocationsInsideOverlappingHostTransactionsNeverDeadlockNorRollBackTheHost(bool $persistent): void
    {
        $results = $this->race(['token_revoked', 'account_inactive', 'token_revoked', 'invalid_auth'], true, $persistent);

        self::assertSame(self::PROCESSES, array_sum(array_map(static fn (array $r): int => $r[2], $results)), 'every host transaction committed: ' . $this->describe($results));
        self::assertSame(0, array_sum(array_map(static fn (array $r): int => $r[1], $results)), 'no failed or skipped write: ' . $this->describe($results));
        self::assertSame(1, array_sum(array_map(static fn (array $r): int => $r[0], $results)), 'exactly one event: ' . $this->describe($results));
        self::assertSame($this->hostRows(), (int) $this->connection->fetchOne('SELECT COUNT(*) FROM ' . self::HOST_TABLE));
        self::assertNotNull(iterator_to_array($this->store->rows(), false)[0]->revokedAt);
    }

    #[DataProvider('hostConnections')]
    public function testFirstWritesInsideOverlappingHostTransactionsNeverDeadlockNorRollBackTheHost(bool $persistent): void
    {
        $results = $this->race(['ok', 'invalid_auth', 'ok', 'ratelimited'], true, $persistent);

        self::assertSame(self::PROCESSES, array_sum(array_map(static fn (array $r): int => $r[2], $results)), 'every host transaction committed: ' . $this->describe($results));
        self::assertSame(0, array_sum(array_map(static fn (array $r): int => $r[1], $results)), 'no failed or skipped write: ' . $this->describe($results));
        self::assertSame($this->hostRows(), (int) $this->connection->fetchOne('SELECT COUNT(*) FROM ' . self::HOST_TABLE));
        self::assertCount(1, iterator_to_array($this->store->rows(), false));
    }

    /**
     * Host rows the workers write (none on SQLite, one writer per file).
     */
    private function hostRows(): int
    {
        return $this->connection->getDatabasePlatform() instanceof SQLitePlatform ? 0 : self::PROCESSES;
    }

    /**
     * @param list<string> $codes one per process
     * @param bool $inHostTransaction whether each process records inside its own host transaction
     * @param bool $persistent whether the host connections are persistent
     *
     * @return list<array{int, int, int}> per process: events dispatched, store failures logged, host committed
     */
    private function race(array $codes, bool $inHostTransaction = false, bool $persistent = false): array
    {
        self::assertCount(self::PROCESSES, $codes);
        $startAt   = microtime(true) + 1.5;
        $processes = [];
        foreach ($codes as $index => $code) {
            $command = [PHP_BINARY, __DIR__ . '/health-race-worker.php', $code, sprintf('%.6F', $startAt)];
            if ($inHostTransaction) {
                $command[] = 'p' . $index;
                if ($persistent) {
                    $command[] = 'persistent';
                }
            }
            $process = new Process($command);
            $process->setTimeout(self::PROCESS_TIMEOUT);
            $process->start();
            $processes[] = $process;
        }
        $results = [];
        foreach ($processes as $process) {
            $process->wait();
            self::assertTrue($process->isSuccessful(), $process->getErrorOutput() . $process->getOutput());
            [$events, $warnings, $committed] = explode(':', $process->getOutput()) + [1 => '0', 2 => '0'];
            $results[]                       = [(int) $events, (int) $warnings, (int) $committed];
        }

        return $results;
    }

    /**
     * @param list<array{int, int, int}> $results
     */
    private function describe(array $results): string
    {
        return implode(',', array_map(static fn (array $r): string => $r[0] . ':' . $r[1] . ':' . $r[2], $results));
    }
}
