<?php

declare(strict_types=1);

/*
 * One "worker process" of the credential health race tests (CredentialHealthRaceTest). It opens its own connection to
 * the test database, waits for the shared start instant, records one outcome of the same workspace token and prints
 * "<events>:<warnings>": how many CredentialRevokedEvent it dispatched and how many store failures it logged.
 *
 * Usage: php health-race-worker.php <code> <start-at> [<host-row> [persistent]]
 *  - code: a Slack code (`token_revoked`, `invalid_auth`, ...) or `ok` for a success.
 *  - host-row: record inside a host transaction (audit ZRB-H1): the process opens a transaction on its connection,
 *    writes its own row of the host table (not on SQLite: one writer per file), records the outcome through the store's
 *    default dedicated session, waits a moment so the transactions overlap, then commits. It then also prints
 *    ":<committed>" (1 when the host commit succeeded).
 *  - persistent (1.14.1): the host connection is persistent (`persistent: true`); the store's dedicated session must
 *    still be a separate server session.
 */

use Doctrine\DBAL\Platforms\SQLitePlatform;
use Nowo\CredentialHealthContract\CredentialRevokedEvent;
use Nowo\SlackKitBundle\Health\CredentialHealthRecorder;
use Nowo\SlackKitBundle\Health\DbalCredentialHealthStore;
use Nowo\SlackKitBundle\Tests\Integration\Race\CredentialHealthRaceTest;
use Nowo\SlackKitBundle\Tests\Support\HealthDatabase;
use Nowo\SlackKitBundle\Tests\Support\RecordingDispatcher;
use Nowo\SlackKitBundle\Tests\Support\RecordingLogger;
use Symfony\Component\Clock\NativeClock;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

[, $code, $startAt] = $argv;
$hostRow            = $argv[3] ?? null;

$connection = HealthDatabase::connect();
$connection->fetchOne('SELECT 1'); // connect before the start instant
$events   = new RecordingDispatcher();
$logger   = new RecordingLogger();
$store    = new DbalCredentialHealthStore($connection, HealthDatabase::TABLE, $hostRow !== null, $logger); // a skipped write counts as a failure
$recorder = new CredentialHealthRecorder($store, new NativeClock(), $events, $logger);
if ($hostRow !== null) {
    $store->connections()->get()->fetchOne('SELECT 1'); // open the dedicated session before the start instant too
}

while (microtime(true) < (float) $startAt) {
    usleep(200); // @phpstan-ignore frankenphp.hardening.noBlockingSleep (a CLI race process, not a worker)
}

if ($hostRow !== null) {
    $connection->beginTransaction();
    if (!$connection->getDatabasePlatform() instanceof SQLitePlatform) {
        $connection->insert(CredentialHealthRaceTest::HOST_TABLE, ['id' => $hostRow]);
    }
}
if ($code === 'ok') {
    $recorder->success(CredentialHealthRaceTest::installation());
} else {
    $recorder->failure(CredentialHealthRaceTest::installation(), $code, 200);
}
$committed = 0;
if ($hostRow !== null) {
    usleep(300_000); // @phpstan-ignore frankenphp.hardening.noBlockingSleep (a CLI race process, not a worker)
    try {
        $connection->commit();
        $committed = 1;
    } catch (Throwable) {
    }
}

echo count($events->of(CredentialRevokedEvent::class)) . ':' . count($logger->records) . ($hostRow !== null ? ':' . $committed : '');
