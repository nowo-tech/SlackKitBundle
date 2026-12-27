<?php

declare(strict_types=1);

/*
 * One "worker process" of the credential health race tests (CredentialHealthRaceTest). It opens its own connection to
 * the test database, waits for the shared start instant, records one outcome of the same workspace token and prints
 * "<events>:<warnings>": how many CredentialRevokedEvent it dispatched and how many store failures it logged.
 *
 * Usage: php health-race-worker.php <code> <start-at>
 *  - code: a Slack code (`token_revoked`, `invalid_auth`, ...) or `ok` for a success.
 */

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

$connection = HealthDatabase::connect();
$connection->fetchOne('SELECT 1'); // connect before the start instant
$events   = new RecordingDispatcher();
$logger   = new RecordingLogger();
$recorder = new CredentialHealthRecorder(new DbalCredentialHealthStore($connection, HealthDatabase::TABLE), new NativeClock(), $events, $logger);

while (microtime(true) < (float) $startAt) {
    usleep(200); // @phpstan-ignore frankenphp.hardening.noBlockingSleep (a CLI race process, not a worker)
}

if ($code === 'ok') {
    $recorder->success(CredentialHealthRaceTest::installation());
} else {
    $recorder->failure(CredentialHealthRaceTest::installation(), $code, 200);
}

echo count($events->of(CredentialRevokedEvent::class)) . ':' . count($logger->records);
