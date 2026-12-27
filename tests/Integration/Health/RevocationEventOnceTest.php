<?php

declare(strict_types=1);

namespace Nowo\SlackKitBundle\Tests\Integration\Health;

use Nowo\CredentialHealthContract\CredentialRevokedEvent;
use Nowo\SlackKitBundle\Health\CredentialHealthRecorder;
use Nowo\SlackKitBundle\Health\DbalCredentialHealthStore;
use Nowo\SlackKitBundle\Tests\Integration\Race\CredentialHealthRaceTest;
use Nowo\SlackKitBundle\Tests\Support\Fake;
use Nowo\SlackKitBundle\Tests\Support\HealthDatabase;
use Nowo\SlackKitBundle\Tests\Support\RecordingDispatcher;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

/**
 * Two workers (own connection, own recorder) see the same revocation: one event per transition, re-armed by a
 * working token.
 */
final class RevocationEventOnceTest extends TestCase
{
    public function testTheEventFiresOncePerTransitionAcrossWorkers(): void
    {
        $setup = HealthDatabase::connect();
        HealthDatabase::reset($setup);
        $clock  = new MockClock('@' . Fake::NOW);
        $events = new RecordingDispatcher();
        $a      = new CredentialHealthRecorder(new DbalCredentialHealthStore(HealthDatabase::connect(), HealthDatabase::TABLE), $clock, $events);
        $b      = new CredentialHealthRecorder(new DbalCredentialHealthStore(HealthDatabase::connect(), HealthDatabase::TABLE), $clock, $events);
        $token  = CredentialHealthRaceTest::installation();

        $a->failure($token, 'invalid_auth', 200);
        self::assertSame([], $events->events, 'a single invalid_auth is not a revocation');

        $a->failure($token, 'token_revoked', 200);
        $b->failure($token, 'token_revoked', 200);
        $clock->modify('+5 minutes');
        $b->failure($token, 'account_inactive', 200);
        self::assertCount(1, $events->of(CredentialRevokedEvent::class));

        $a->success($token); // reinstalled: the new token works
        $clock->modify('+1 second');
        $b->failure($token, 'token_revoked', 200);
        self::assertCount(2, $events->of(CredentialRevokedEvent::class), 're-armed by the new token');
        $setup->close();
    }
}
