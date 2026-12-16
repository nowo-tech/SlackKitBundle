<?php

declare(strict_types=1);

namespace Nowo\SlackKitBundle\Tests\Unit\Unfurl;

use Nowo\SlackKitBundle\Api\ApiPolicy;
use Nowo\SlackKitBundle\Api\ClientMemory;
use Nowo\SlackKitBundle\Api\SlackApiClient;
use Nowo\SlackKitBundle\Credentials\InMemoryInstallationStore;
use Nowo\SlackKitBundle\Credentials\SlackInstallationStoreInterface;
use Nowo\SlackKitBundle\Event\SlackEventReceivedEvent;
use Nowo\SlackKitBundle\Tests\Support\Fake;
use Nowo\SlackKitBundle\Tests\Support\FakeUnfurlResolver;
use Nowo\SlackKitBundle\Tests\Support\Ingress;
use Nowo\SlackKitBundle\Tests\Support\RecordingLogger;
use Nowo\SlackKitBundle\Unfurl\LinkUnfurler;
use Nowo\SlackKitBundle\Unfurl\SlackUnfurlCard;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemPoolInterface;
use RuntimeException;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Request;

use function array_filter;
use function array_map;
use function array_shift;
use function array_values;
use function is_array;
use function json_decode;
use function json_encode;

/**
 * 1.11 SK-UNFURL end to end: signed Events API request → `link_shared` → host resolver → `chat.unfurl` (mocked
 * HttpClient) with the workspace's bot token.
 */
final class LinkUnfurlFlowTest extends TestCase
{
    private const URL       = 'https://beacon.example/wiki/page-1';
    private const OTHER_URL = 'https://beacon.example/wiki/restricted';

    /** @var list<array{method: string, url: string, options: array<string, mixed>}> */
    private array $requests = [];

    /** @var list<MockResponse> */
    private array $responses = [];

    private RecordingLogger $logger;

    private FakeUnfurlResolver $resolver;

    protected function setUp(): void
    {
        $this->logger   = new RecordingLogger();
        $this->resolver = new FakeUnfurlResolver();
    }

    public function testSignatureBadStaleAndGood(): void
    {
        $ingress = $this->ingress();
        $body    = $this->event('Ev00000001');

        self::assertSame(401, $ingress->controller->events($this->request($body, Fake::signed($body, Fake::NOW, Fake::OTHER_SECRET)))->getStatusCode(), 'bad signature');
        self::assertSame(401, $ingress->controller->events($this->request($body, Fake::signed($body, Fake::NOW - 301)))->getStatusCode(), 'stale timestamp');
        self::assertSame(401, $ingress->controller->events($this->request($body, []))->getStatusCode(), 'unsigned');
        self::assertSame([], $this->resolver->calls, 'the resolver never sees an unverified request');

        self::assertSame(200, $ingress->controller->events($this->request($body, Fake::signed($body)))->getStatusCode());
        self::assertSame([['team' => Fake::TEAM, 'user' => Fake::USER, 'urls' => [self::URL]]], $this->resolver->calls);
    }

    public function testUrlVerificationChallenge(): void
    {
        $ingress  = $this->ingress();
        $body     = (string) json_encode(['type' => 'url_verification', 'challenge' => 'fake_challenge-2']);
        $response = $ingress->controller->events($this->request($body, Fake::signed($body)));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('{"challenge":"fake_challenge-2"}', $response->getContent());
        self::assertSame([], $this->resolver->calls);
    }

    public function testADuplicateEventIdAndASlackRetryAreHandledOnce(): void
    {
        $this->resolver->cards = [self::URL => new SlackUnfurlCard('Page one')];
        $this->responses[]     = Fake::ok();
        $ingress               = $this->ingress();
        $body                  = $this->event('Ev00000002');

        self::assertSame(200, $ingress->controller->events($this->request($body, Fake::signed($body)))->getStatusCode());
        // Same event id, new signature (a duplicate delivery), then a Slack retry with its headers.
        self::assertSame(200, $ingress->controller->events($this->request($body, Fake::signed($body, Fake::NOW + 1)))->getStatusCode());
        $retry = $this->request($body, Fake::signed($body, Fake::NOW + 2) + ['HTTP_X_SLACK_RETRY_NUM' => '1', 'HTTP_X_SLACK_RETRY_REASON' => 'http_timeout']);
        self::assertSame(200, $ingress->controller->events($retry)->getStatusCode());

        self::assertCount(1, $this->resolver->calls);
        self::assertCount(1, $this->requests, 'one chat.unfurl only');
        self::assertCount(1, $ingress->events->of(SlackEventReceivedEvent::class));
    }

    public function testNoCardMeansNoSlackCall(): void
    {
        $ingress = $this->ingress();
        $body    = $this->event('Ev00000003');

        self::assertSame(200, $ingress->controller->events($this->request($body, Fake::signed($body)))->getStatusCode());
        self::assertCount(1, $this->resolver->calls);
        self::assertSame([], $this->requests, 'no "not found" unfurl');
    }

    public function testCardsAreSentWithTheWorkspaceToken(): void
    {
        $this->resolver->cards = [
            self::URL       => new SlackUnfurlCard('Page one', "First line\nsecond line", self::URL, 'Wiki', 'https://beacon.example/thumb.png'),
            'https://other' => new SlackUnfurlCard('Never asked for'),
        ];
        $this->responses[] = Fake::ok();
        $ingress           = $this->ingress(true);
        $body              = $this->event('Ev00000004', Fake::OTHER_TEAM, [self::URL, self::OTHER_URL]);

        self::assertSame(200, $ingress->controller->events($this->request($body, Fake::signed($body)))->getStatusCode());
        self::assertSame([['team' => Fake::OTHER_TEAM, 'user' => Fake::USER, 'urls' => [self::URL, self::OTHER_URL]]], $this->resolver->calls);
        self::assertCount(1, $this->requests);
        $request = $this->requests[0];
        self::assertSame('POST', $request['method']);
        self::assertSame('https://slack.com/api/chat.unfurl', $request['url']);
        $headers = $request['options']['normalized_headers'] ?? [];
        self::assertSame(['Authorization: Bearer ' . Fake::OTHER_TOKEN], is_array($headers) ? $headers['authorization'] : null);
        self::assertLessThanOrEqual(SlackApiClient::UNFURL_MAX_DURATION, $request['options']['timeout']);
        self::assertLessThanOrEqual(SlackApiClient::UNFURL_MAX_DURATION, $request['options']['max_duration']);
        self::assertSame([
            'channel' => Fake::CHANNEL,
            'ts'      => '1793836800.000100',
            'unfurls' => [self::URL => [
                'fallback'   => 'Page one',
                'title'      => 'Page one',
                'title_link' => self::URL,
                'text'       => "First line\nsecond line",
                'footer'     => 'Wiki',
                'thumb_url'  => 'https://beacon.example/thumb.png',
            ]],
        ], json_decode((string) $request['options']['body'], true));
    }

    public function testHostileTitlesAreEscaped(): void
    {
        $this->resolver->cards = [self::URL => new SlackUnfurlCard('<!channel> & <https://evil.example|click>', '<@U00000009> hi', null, '<!here>')];
        $this->responses[]     = Fake::ok();
        $ingress               = $this->ingress();
        $body                  = $this->event('Ev00000005');

        self::assertSame(200, $ingress->controller->events($this->request($body, Fake::signed($body)))->getStatusCode());
        $sent = json_decode((string) $this->requests[0]['options']['body'], true);
        self::assertIsArray($sent);
        self::assertSame([
            'fallback' => '&lt;!channel&gt; &amp; &lt;https://evil.example|click&gt;',
            'title'    => '&lt;!channel&gt; &amp; &lt;https://evil.example|click&gt;',
            'text'     => '&lt;@U00000009&gt; hi',
            'footer'   => '&lt;!here&gt;',
        ], $sent['unfurls'][self::URL]);
    }

    public function testAnUnknownWorkspaceIsRefusedBeforeTheResolver(): void
    {
        $ingress = $this->ingress();
        $body    = $this->event('Ev00000006', 'T00000077');

        self::assertSame(403, $ingress->controller->events($this->request($body, Fake::signed($body)))->getStatusCode());
        self::assertSame([], $this->resolver->calls);
        self::assertSame([], $this->requests);
    }

    public function testARateLimitIsAcknowledgedAndHonoured(): void
    {
        $this->resolver->cards = [self::URL => new SlackUnfurlCard('Page one')];
        $this->responses[]     = new MockResponse('', ['http_code' => 429, 'response_headers' => ['retry-after' => '20']]);
        $ingress               = $this->ingress();

        $first = $this->event('Ev00000007');
        self::assertSame(200, $ingress->controller->events($this->request($first, Fake::signed($first)))->getStatusCode(), 'the event is still acknowledged');
        $second = $this->event('Ev00000008');
        self::assertSame(200, $ingress->controller->events($this->request($second, Fake::signed($second)))->getStatusCode());

        self::assertCount(1, $this->requests, 'no call until Retry-After passed');
        self::assertCount(2, $this->resolver->calls);
        $dropped = array_values(array_filter($this->logger->records, static fn (array $r): bool => $r['message'] === 'Slack link unfurl dropped: rate limited.'));
        self::assertCount(2, $dropped);
        self::assertSame(20, $dropped[0]['context']['retry_after']);
        self::assertStringNotContainsString(Fake::TOKEN, (string) json_encode($this->logger->records));
        self::assertStringNotContainsString(self::URL, (string) json_encode($this->logger->records), 'URLs are never logged');
    }

    public function testTheFeatureIsOffWithoutAResolver(): void
    {
        $ingress = new Ingress();
        $body    = $this->event('Ev00000009');

        self::assertSame(200, $ingress->controller->events($this->request($body, Fake::signed($body)))->getStatusCode());
        self::assertCount(1, $ingress->events->of(SlackEventReceivedEvent::class));
    }

    public function testInfrastructureFailuresNeverFailTheEvent(): void
    {
        $this->resolver->cards = [self::URL => new SlackUnfurlCard('Page one')];
        $cache                 = $this->createStub(CacheItemPoolInterface::class);
        $cache->method('getItem')->willThrowException(new RuntimeException('cache down'));
        $store = $this->createStub(SlackInstallationStoreInterface::class);
        $store->method('find')->willThrowException(new RuntimeException('store down'));

        foreach (['cache' => $this->ingress(false, $cache), 'store' => $this->ingress(false, null, $store)] as $case => $ingress) {
            $body = $this->event('Ev0000001' . ($case === 'cache' ? 'A' : 'B'));
            self::assertSame(200, $ingress->controller->events($this->request($body, Fake::signed($body)))->getStatusCode(), $case);
            self::assertCount(1, $ingress->events->of(SlackEventReceivedEvent::class), $case . ': listeners ran once, no retry');
        }

        self::assertSame([], $this->requests);
        $failed = array_values(array_filter($this->logger->records, static fn (array $r): bool => $r['message'] === 'Slack link unfurl failed.'));
        self::assertCount(2, $failed);
        self::assertSame(['installation' => 'default:' . Fake::TEAM, 'reason' => 'unfurl', 'exception' => RuntimeException::class], $failed[0]['context']);
        self::assertStringNotContainsString('down', (string) json_encode($this->logger->records), 'only the exception class is logged');
    }

    private function ingress(bool $otherWorkspace = false, ?CacheItemPoolInterface $cache = null, ?SlackInstallationStoreInterface $clientStore = null): Ingress
    {
        $store = $clientStore ?? Fake::store();
        if ($otherWorkspace && $store instanceof InMemoryInstallationStore) {
            $store->save(Fake::installation(Fake::OTHER_TEAM, Fake::OTHER_TOKEN));
        }
        $http = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            $this->requests[] = ['method' => $method, 'url' => $url, 'options' => $options];

            return array_shift($this->responses) ?? Fake::ok();
        });
        $client  = new SlackApiClient($http, $store, new ApiPolicy(), new ClientMemory($cache ?? new ArrayAdapter()), new MockClock('@' . Fake::NOW), null, $this->logger);
        $ingress = new Ingress(unfurler: new LinkUnfurler($this->resolver, $client, $this->logger));
        if ($otherWorkspace) {
            $ingress->store->save(Fake::installation(Fake::OTHER_TEAM, Fake::OTHER_TOKEN));
        }

        return $ingress;
    }

    /**
     * @param list<string> $urls
     */
    private function event(string $id, string $team = Fake::TEAM, array $urls = [self::URL]): string
    {
        return (string) json_encode([
            'type'       => 'event_callback',
            'team_id'    => $team,
            'api_app_id' => Fake::APP_ID,
            'event_id'   => $id,
            'event_time' => Fake::NOW,
            'event'      => [
                'type'       => 'link_shared',
                'user'       => Fake::USER,
                'channel'    => Fake::CHANNEL,
                'message_ts' => '1793836800.000100',
                'links'      => array_map(static fn (string $url): array => ['domain' => 'beacon.example', 'url' => $url], $urls),
            ],
        ]);
    }

    /**
     * @param array<string, string> $server
     */
    private function request(string $body, array $server): Request
    {
        return Request::create('/slack/events', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'] + $server, $body);
    }
}
