<?php

declare(strict_types=1);

namespace Nowo\SlackKitBundle\Tests\Unit\Api;

use DateTimeImmutable;
use LogicException;
use Nowo\CredentialHealthContract\CredentialRevokedEvent;
use Nowo\SlackKitBundle\Api\ApiPolicy;
use Nowo\SlackKitBundle\Api\ClientMemory;
use Nowo\SlackKitBundle\Api\SlackApiClient;
use Nowo\SlackKitBundle\Api\SlackApiException;
use Nowo\SlackKitBundle\Api\SlackAuthException;
use Nowo\SlackKitBundle\Api\SlackRateLimitedException;
use Nowo\SlackKitBundle\Api\SlackScopeException;
use Nowo\SlackKitBundle\Credentials\InMemoryInstallationStore;
use Nowo\SlackKitBundle\Credentials\SlackInstallation;
use Nowo\SlackKitBundle\Credentials\SlackInstallationKey;
use Nowo\SlackKitBundle\Health\CredentialHealthRecorder;
use Nowo\SlackKitBundle\Id\SlackTeamId;
use Nowo\SlackKitBundle\Security\SlackSecret;
use Nowo\SlackKitBundle\Tests\Support\Fake;
use Nowo\SlackKitBundle\Tests\Support\RecordingDispatcher;
use Nowo\SlackKitBundle\Tests\Support\RecordingHealthStore;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Throwable;

/**
 * 1.14: the Web API client records the outcome of every call that used a bot token (credential health).
 */
final class CredentialHealthRecordingTest extends TestCase
{
    private const INSTANCE = 'slack.bot_token.default';

    private const WORKSPACE = 'slack.installation.default.t00000001';

    private RecordingHealthStore $store;
    private RecordingDispatcher $events;

    protected function setUp(): void
    {
        $this->store  = new RecordingHealthStore();
        $this->events = new RecordingDispatcher();
    }

    public function testASuccessfulCallRecordsASuccessForTheInstanceToken(): void
    {
        $this->client(Fake::ok(['team' => 'x', 'team_id' => Fake::TEAM]))->authTest(SlackInstallationKey::default());

        self::assertSame([['success', self::INSTANCE]], $this->store->calls);
    }

    public function testAWorkspaceCallRecordsUnderItsWorkspaceKey(): void
    {
        $store = new InMemoryInstallationStore([], [Fake::installation()]);
        $this->client(Fake::ok(), $store)->authTest(new SlackInstallationKey('default', SlackTeamId::fromString(Fake::OTHER_TEAM)));

        self::assertSame([['success', self::WORKSPACE]], $this->store->calls);
    }

    /**
     * @return iterable<string, array{MockResponse, class-string<Throwable>, list<mixed>}>
     */
    public static function failures(): iterable
    {
        yield 'invalid_auth' => [Fake::error('invalid_auth'), SlackAuthException::class, ['failure', self::INSTANCE, 'auth', '2xx', 'invalid_auth']];
        yield 'not_authed' => [Fake::error('not_authed'), SlackAuthException::class, ['failure', self::INSTANCE, 'auth', '2xx', 'not_authed']];
        yield 'ratelimited in the body' => [Fake::error('ratelimited'), SlackRateLimitedException::class, ['failure', self::INSTANCE, 'quota', '2xx', 'ratelimited']];
        yield 'HTTP 429' => [new MockResponse('', ['http_code' => 429, 'response_headers' => ['retry-after' => '5']]), SlackRateLimitedException::class, ['failure', self::INSTANCE, 'quota', '4xx', 'ratelimited']];
        yield 'missing_scope' => [Fake::error('missing_scope', ['needed' => 'chat:write']), SlackScopeException::class, ['failure', self::INSTANCE, 'other', '2xx', 'missing_scope']];
        yield 'HTTP 503, not JSON' => [new MockResponse('<html>down</html>', ['http_code' => 503]), SlackApiException::class, ['failure', self::INSTANCE, 'transport', '5xx', 'transport_error']];
        yield 'HTTP 500, JSON scalar' => [new MockResponse('"oops"', ['http_code' => 500]), SlackApiException::class, ['failure', self::INSTANCE, 'transport', '5xx', 'transport_error']];
        yield 'HTTP 502 with a Slack error' => [new MockResponse('{"ok":false,"error":"invalid_auth"}', ['http_code' => 502]), SlackAuthException::class, ['failure', self::INSTANCE, 'transport', '5xx', 'transport_error']];
    }

    /**
     * @param class-string<Throwable> $exception
     * @param list<mixed> $call
     */
    #[DataProvider('failures')]
    public function testCredentialFailuresAreRecordedAndTheCallFailsAsBefore(MockResponse $response, string $exception, array $call): void
    {
        try {
            $this->client($response)->authTest(SlackInstallationKey::default());
            self::fail('The call must fail.');
        } catch (Throwable $e) {
            self::assertInstanceOf($exception, $e);
        }

        self::assertSame([$call], $this->store->calls);
        self::assertSame([], $this->events->of(CredentialRevokedEvent::class));
    }

    public function testATransportFailureIsRecordedWithoutAStatus(): void
    {
        $http = new MockHttpClient(static fn (): MockResponse => throw new TransportException('Could not resolve host'));
        try {
            $this->client($http)->authTest(SlackInstallationKey::default());
            self::fail('The call must fail.');
        } catch (SlackApiException $e) {
            self::assertSame('transport_error', $e->errorCode);
        }

        self::assertSame([['failure', self::INSTANCE, 'transport', 'none', 'transport_error']], $this->store->calls);
    }

    public function testARefusalThatIsNotAboutTheTokenRecordsNothing(): void
    {
        try {
            $this->client(Fake::error('channel_not_found'))->authTest(SlackInstallationKey::default());
            self::fail('The call must fail.');
        } catch (SlackApiException) {
        }

        self::assertSame([], $this->store->calls);
    }

    public function testARememberedRateLimitMakesNoCallAndRecordsNothingMore(): void
    {
        $cache  = new ArrayAdapter();
        $client = $this->client(new MockResponse('', ['http_code' => 429, 'response_headers' => ['retry-after' => '30']]), cache: $cache);
        foreach ([1, 2] as $attempt) {
            try {
                $client->authTest(SlackInstallationKey::default());
            } catch (SlackRateLimitedException) {
            }
        }

        self::assertCount(1, $this->store->calls);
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
    public function testARevocationDispatchesTheContractEventOnce(string $code): void
    {
        $client = $this->client(Fake::error($code), dispatcher: true);
        foreach ([1, 2] as $attempt) {
            try {
                $client->authTest(SlackInstallationKey::default());
            } catch (SlackAuthException) {
            }
            $this->store->revokes = false; // the stored row is revoked now: no further transition
        }

        $events = $this->events->of(CredentialRevokedEvent::class);
        self::assertCount(1, $events);
        self::assertSame([self::INSTANCE, $code], [$events[0]->key, $events[0]->code]);
    }

    public function testALocallyExpiredTokenRecordsAnExpiredFailureWithoutACall(): void
    {
        $store = new InMemoryInstallationStore([], [new SlackInstallation(SlackInstallationKey::default(), SlackSecret::botToken(Fake::TOKEN), tokenExpiresAt: new DateTimeImmutable('@' . (Fake::NOW - 1)))]);
        $http  = new MockHttpClient(static fn (): MockResponse => throw new LogicException('no call'));
        try {
            $this->client($http, $store)->authTest(SlackInstallationKey::default());
            self::fail('The call must fail.');
        } catch (SlackAuthException $e) {
            self::assertSame('token_expired', $e->errorCode);
        }

        self::assertSame([['failure', self::INSTANCE, 'expired', null, 'token_expired']], $this->store->calls);
    }

    public function testWithoutARecorderTheClientBehavesAsBefore(): void
    {
        $client = new SlackApiClient(new MockHttpClient(Fake::ok()), Fake::store(false), new ApiPolicy(), new ClientMemory(new ArrayAdapter()), new MockClock('@' . Fake::NOW));
        $client->authTest(SlackInstallationKey::default());

        self::assertSame([], $this->store->calls);
    }

    private function client(MockResponse|MockHttpClient $response, ?InMemoryInstallationStore $store = null, bool $dispatcher = false, ?ArrayAdapter $cache = null): SlackApiClient
    {
        $http  = $response instanceof MockHttpClient ? $response : new MockHttpClient(static fn (): MockResponse => clone $response);
        $clock = new MockClock('@' . Fake::NOW);

        return new SlackApiClient(
            $http,
            $store ?? Fake::store(false),
            new ApiPolicy(),
            new ClientMemory($cache ?? new ArrayAdapter()),
            $clock,
            null,
            health: new CredentialHealthRecorder($this->store, $clock, $dispatcher ? $this->events : null),
        );
    }
}
