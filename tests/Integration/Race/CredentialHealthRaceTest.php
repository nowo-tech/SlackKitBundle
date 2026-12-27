<?php

declare(strict_types=1);

namespace Nowo\SlackKitBundle\Tests\Integration\Race;

use Doctrine\DBAL\Connection;
use Nowo\SlackKitBundle\Credentials\SlackInstallation;
use Nowo\SlackKitBundle\Credentials\SlackInstallationKey;
use Nowo\SlackKitBundle\Health\DbalCredentialHealthStore;
use Nowo\SlackKitBundle\Id\SlackTeamId;
use Nowo\SlackKitBundle\Security\SlackSecret;
use Nowo\SlackKitBundle\Tests\Support\Fake;
use Nowo\SlackKitBundle\Tests\Support\HealthDatabase;
use PHPUnit\Framework\Attributes\CoversNothing;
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
 * concurrent first writes of mixed outcomes end in one row and no failed write.
 */
#[CoversNothing]
final class CredentialHealthRaceTest extends TestCase
{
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
     * @param list<string> $codes one per process
     *
     * @return list<array{int, int}> per process: events dispatched, store failures logged
     */
    private function race(array $codes): array
    {
        self::assertCount(self::PROCESSES, $codes);
        $startAt   = microtime(true) + 1.5;
        $processes = [];
        foreach ($codes as $code) {
            $process = new Process([PHP_BINARY, __DIR__ . '/health-race-worker.php', $code, sprintf('%.6F', $startAt)]);
            $process->setTimeout(self::PROCESS_TIMEOUT);
            $process->start();
            $processes[] = $process;
        }
        $results = [];
        foreach ($processes as $process) {
            $process->wait();
            self::assertTrue($process->isSuccessful(), $process->getErrorOutput() . $process->getOutput());
            [$events, $warnings] = explode(':', $process->getOutput()) + [1 => '0'];
            $results[]           = [(int) $events, (int) $warnings];
        }

        return $results;
    }

    /**
     * @param list<array{int, int}> $results
     */
    private function describe(array $results): string
    {
        return implode(',', array_map(static fn (array $r): string => $r[0] . ':' . $r[1], $results));
    }
}
