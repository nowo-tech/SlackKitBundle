<?php

declare(strict_types=1);

namespace Nowo\SlackKitBundle\Tests\Unit\Health;

use DateTimeImmutable;
use LogicException;
use Nowo\CredentialHealthContract\CredentialKind;
use Nowo\CredentialHealthContract\CredentialRevokedEvent;
use Nowo\CredentialHealthContract\FailureCategory;
use Nowo\SlackKitBundle\Credentials\SlackInstallation;
use Nowo\SlackKitBundle\Credentials\SlackInstallationKey;
use Nowo\SlackKitBundle\Health\CredentialHealthKeys;
use Nowo\SlackKitBundle\Health\CredentialHealthRecorder;
use Nowo\SlackKitBundle\Id\SlackTeamId;
use Nowo\SlackKitBundle\Security\SlackSecret;
use Nowo\SlackKitBundle\Tests\Support\Fake;
use Nowo\SlackKitBundle\Tests\Support\RecordingDispatcher;
use Nowo\SlackKitBundle\Tests\Support\RecordingHealthStore;
use Nowo\SlackKitBundle\Tests\Support\RecordingLogger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use RuntimeException;
use Symfony\Component\Clock\MockClock;

use function json_encode;
use function str_repeat;

final class CredentialHealthRecorderTest extends TestCase
{
    private RecordingHealthStore $store;
    private RecordingDispatcher $events;
    private RecordingLogger $logger;
    private CredentialHealthRecorder $recorder;

    protected function setUp(): void
    {
        $this->store    = new RecordingHealthStore();
        $this->events   = new RecordingDispatcher();
        $this->logger   = new RecordingLogger();
        $this->recorder = new CredentialHealthRecorder($this->store, new MockClock('@' . Fake::NOW), $this->events, $this->logger);
    }

    public function testASuccessIsRecordedUnderTheInstanceOrWorkspaceKey(): void
    {
        $this->recorder->success($this->instance());
        $this->recorder->success($this->workspace());

        self::assertSame([['success', 'slack.bot_token.default'], ['success', 'slack.installation.default.t00000000']], $this->store->calls);
    }

    /**
     * @return iterable<string, array{string, int|null, string, string|null}>
     */
    public static function failures(): iterable
    {
        yield 'invalid_auth' => ['invalid_auth', 200, 'auth', '2xx'];
        yield 'not_authed' => ['not_authed', 200, 'auth', '2xx'];
        yield 'token_expired (local, no call)' => ['token_expired', null, 'expired', null];
        yield 'ratelimited (429)' => ['ratelimited', 429, 'quota', '4xx'];
        yield 'missing_scope' => ['missing_scope', 200, 'other', '2xx'];
        yield 'transport, no answer' => ['transport_error', null, 'transport', 'none'];
        yield 'transport, 5xx' => ['transport_error', 503, 'transport', '5xx'];
    }

    #[DataProvider('failures')]
    public function testSlackCodesMapToFailureCategories(string $code, ?int $status, string $category, ?string $statusClass): void
    {
        $this->recorder->failure($this->workspace(), $code, $status);

        self::assertSame([['failure', 'slack.installation.default.t00000000', $category, $statusClass, $code]], $this->store->calls);
        self::assertSame([], $this->events->events, 'not a revocation');
    }

    public function testOtherRefusalsAreNotAboutTheCredential(): void
    {
        $this->recorder->failure($this->workspace(), 'channel_not_found', 200);
        $this->recorder->failure($this->workspace(), 'invalid_response', 502);

        self::assertSame([], $this->store->calls);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function revocations(): iterable
    {
        yield 'token_revoked' => ['token_revoked'];
        yield 'account_inactive' => ['account_inactive'];
    }

    #[DataProvider('revocations')]
    public function testARevocationIsRecordedAndTheEventDispatchedOnlyByTheWorkerThatMovedTheRow(string $code): void
    {
        $this->recorder->failure($this->workspace(), $code, 200);

        self::assertSame([['failure', 'slack.installation.default.t00000000', 'revoked', '2xx', $code], ['revoke', 'slack.installation.default.t00000000', $code]], $this->store->calls);
        $events = $this->events->of(CredentialRevokedEvent::class);
        self::assertCount(1, $events);
        self::assertSame(['slack-kit', 'slack.installation.default.t00000000', 'slack', null, FailureCategory::Revoked, $code, CredentialKind::OAuthToken, Fake::NOW], [
            $events[0]->kit, $events[0]->key, $events[0]->provider, $events[0]->tenantKey, $events[0]->category, $events[0]->code, $events[0]->kind, $events[0]->revokedAt->getTimestamp(),
        ]);

        $this->store->revokes = false; // already revoked: another worker (or an earlier call) made the transition
        $this->recorder->failure($this->workspace(), $code, 200);
        self::assertCount(1, $this->events->of(CredentialRevokedEvent::class));
    }

    public function testNoDispatcherMeansNoEventButTheRevocationIsStillRecorded(): void
    {
        $recorder = new CredentialHealthRecorder($this->store, new MockClock('@' . Fake::NOW));
        $recorder->failure($this->instance(), 'token_revoked', 200);

        self::assertSame(['revoke', 'slack.bot_token.default', 'token_revoked'], $this->store->calls[1]);
    }

    public function testAStoreFailureIsLoggedWithItsClassOnlyAndNeverBreaksTheCall(): void
    {
        $this->store->failWith = new RuntimeException('SQLSTATE: table missing, password=hunter2');
        $this->recorder->success($this->workspace());
        $this->recorder->failure($this->workspace(), 'token_revoked', 200);

        self::assertCount(2, $this->logger->records);
        $logged = (string) json_encode($this->logger->records);
        self::assertStringContainsString(RuntimeException::class, $logged);
        self::assertStringNotContainsString('hunter2', $logged);
        self::assertSame([], $this->events->events);
    }

    public function testACredentialWhoseKeyDoesNotFitIsNotTracked(): void
    {
        $installation = new SlackInstallation(new SlackInstallationKey(str_repeat('a', 32), SlackTeamId::fromString('T' . str_repeat('A', 30))), SlackSecret::botToken(Fake::TOKEN));
        self::assertNull(CredentialHealthKeys::ofInstallation($installation));

        $this->recorder->success($installation);
        $this->recorder->failure($installation, 'invalid_auth', 200);
        self::assertSame([], $this->store->calls);
    }

    public function testASuccessCarriesTheCallStartTime(): void
    {
        $startedAt = new DateTimeImmutable('@' . (Fake::NOW - 3));
        $this->recorder->success($this->workspace(), $startedAt);

        self::assertSame($startedAt, $this->store->startedAt);
    }

    public function testAnUninstallOrTokensRevokedEventRecordsTheRevocationAndDispatchesOncePerTransition(): void
    {
        $this->recorder->revoked($this->workspace(), 'app_uninstalled');

        self::assertSame([['revoke', 'slack.installation.default.t00000000', 'app_uninstalled']], $this->store->calls);
        $events = $this->events->of(CredentialRevokedEvent::class);
        self::assertCount(1, $events);
        self::assertSame(['app_uninstalled', FailureCategory::Revoked], [$events[0]->code, $events[0]->category]);

        $this->store->revokes = false;
        $this->recorder->revoked($this->workspace(), 'tokens_revoked');
        self::assertCount(1, $this->events->of(CredentialRevokedEvent::class), 'already revoked: no second event');

        $untracked = new SlackInstallation(new SlackInstallationKey(str_repeat('a', 32), SlackTeamId::fromString('T' . str_repeat('A', 30))), SlackSecret::botToken(Fake::TOKEN));
        $this->recorder->revoked($untracked, 'app_uninstalled');
        self::assertCount(2, $this->store->calls);

        $this->store->failWith = new RuntimeException('down');
        $this->recorder->revoked($this->workspace(), 'app_uninstalled');
        self::assertCount(1, $this->logger->records);
    }

    public function testAFailingListenerIsLoggedWithItsClassOnlyAndNeverBreaksTheCall(): void
    {
        $events = new class implements EventDispatcherInterface {
            public function dispatch(object $event): object
            {
                throw new LogicException('listener secret=hunter2');
            }
        };
        $recorder = new CredentialHealthRecorder($this->store, new MockClock('@' . Fake::NOW), $events, $this->logger);
        $recorder->failure($this->workspace(), 'token_revoked', 200);

        self::assertCount(1, $this->logger->records);
        $logged = (string) json_encode($this->logger->records);
        self::assertStringContainsString(LogicException::class, $logged);
        self::assertStringNotContainsString('hunter2', $logged);
    }

    public function testTheOAuthExchangeRecordsTheClientSecretOutcome(): void
    {
        $this->recorder->oauthExchange('default', null);
        $this->recorder->oauthExchange('default', 'invalid_client');
        $this->recorder->oauthExchange('default', 'invalid_code');

        self::assertSame([['success', 'slack.client_secret.default'], ['failure', 'slack.client_secret.default', 'auth', null, 'invalid_client']], $this->store->calls);

        $this->store->failWith = new RuntimeException('down');
        $this->recorder->oauthExchange('default', 'invalid_client');
        self::assertCount(1, $this->logger->records);
    }

    public function testStatusClasses(): void
    {
        self::assertSame('2xx', CredentialHealthRecorder::statusClass('invalid_auth', 200));
        self::assertSame('none', CredentialHealthRecorder::statusClass('transport_error', null));
        self::assertSame('none', CredentialHealthRecorder::statusClass('transport_error', 0));
        self::assertNull(CredentialHealthRecorder::statusClass('token_expired', null));
        self::assertNull(CredentialHealthRecorder::statusClass('invalid_auth', 600));
    }

    private function instance(): SlackInstallation
    {
        return new SlackInstallation(SlackInstallationKey::default(), SlackSecret::botToken(Fake::TOKEN), SlackTeamId::fromString(Fake::TEAM));
    }

    private function workspace(): SlackInstallation
    {
        return new SlackInstallation(new SlackInstallationKey('default', SlackTeamId::fromString(Fake::TEAM)), SlackSecret::botToken(Fake::TOKEN), SlackTeamId::fromString(Fake::TEAM));
    }
}
