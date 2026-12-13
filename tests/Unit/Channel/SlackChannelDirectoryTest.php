<?php

declare(strict_types=1);

namespace Nowo\SlackKitBundle\Tests\Unit\Channel;

use Nowo\SlackKitBundle\Api\ApiPolicy;
use Nowo\SlackKitBundle\Api\ClientMemory;
use Nowo\SlackKitBundle\Api\SlackApiClient;
use Nowo\SlackKitBundle\Api\SlackApiException;
use Nowo\SlackKitBundle\Api\SlackChannel;
use Nowo\SlackKitBundle\Api\SlackRateLimitedException;
use Nowo\SlackKitBundle\Channel\SlackChannelDirectory;
use Nowo\SlackKitBundle\Credentials\InMemoryInstallationBindingStore;
use Nowo\SlackKitBundle\Credentials\InMemoryInstallationStore;
use Nowo\SlackKitBundle\Credentials\SlackInstallationBinding;
use Nowo\SlackKitBundle\Credentials\SlackInstallationBindingStoreInterface;
use Nowo\SlackKitBundle\Credentials\SlackInstallationKey;
use Nowo\SlackKitBundle\Credentials\SlackOwnerScope;
use Nowo\SlackKitBundle\Id\SlackTeamId;
use Nowo\SlackKitBundle\Security\SlackSecret;
use Nowo\SlackKitBundle\Tests\Support\Fake;
use Nowo\SlackKitBundle\Tests\Support\RecordingLogger;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Throwable;

use function array_filter;
use function array_key_first;
use function array_map;
use function array_shift;
use function is_string;
use function json_encode;
use function parse_str;
use function serialize;
use function str_starts_with;
use function strlen;
use function substr;

use const ARRAY_FILTER_USE_BOTH;

/**
 * Symfony Beacon spec 275 T001: the channel picker of a bound workspace — pagination, private / member filtering,
 * cache per (owner scope, workspace) with expiry and refresh, tenant isolation, rate limits and token redaction.
 */
final class SlackChannelDirectoryTest extends TestCase
{
    private ArrayAdapter $cache;
    private MockClock $clock;
    private RecordingLogger $logger;
    private SlackOwnerScope $orgA;
    private SlackOwnerScope $orgB;

    /** @var list<array{token: string, cursor: string|null}> */
    private array $calls = [];

    /** @var list<MockResponse> */
    private array $responses = [];

    protected function setUp(): void
    {
        $this->cache  = new ArrayAdapter();
        $this->clock  = new MockClock('@' . Fake::NOW);
        $this->logger = new RecordingLogger();
        $this->orgA   = new SlackOwnerScope('organization', 'org-a');
        $this->orgB   = new SlackOwnerScope('organization', 'org-b');
    }

    public function testPaginatesFiltersAndSortsByName(): void
    {
        $this->responses = [
            $this->page([['C00000002', 'zeta', false, false], ['G00000003', 'Alpha', true, true], ['C00000009', 'gone', true, false]], 'next1'),
            $this->page([['C00000001', 'beta', false, true], ['C00000002', 'zeta', false, false]], 'next2'),
            $this->page([['C00000004', 'beta', false, true]], null),
        ];

        $channels = $this->directory()->postableChannels($this->orgA, $this->teamA());

        self::assertEquals([
            new SlackChannel('G00000003', 'Alpha', true, true),
            new SlackChannel('C00000001', 'beta', false, true),
            new SlackChannel('C00000004', 'beta', false, true),
            new SlackChannel('C00000002', 'zeta', false, false),
        ], $channels, 'deduplicated, the private channel the bot is not in dropped, sorted by name then id');
        self::assertSame([null, 'next1', 'next2'], array_map(static fn (array $c): ?string => $c['cursor'], $this->calls));
    }

    public function testStopsAtThePageCap(): void
    {
        $this->responses = [$this->page([['C00000001', 'a', false, true]], 'more'), $this->page([['C00000002', 'b', false, true]], 'evenmore')];

        $channels = $this->directory(maxPages: 2)->postableChannels($this->orgA, $this->teamA());

        self::assertCount(2, $channels);
        self::assertCount(2, $this->calls);
        self::assertContains(['level' => 'warning', 'message' => 'Slack channel list truncated at the page cap.', 'context' => ['installation' => 'default:' . Fake::TEAM, 'channels' => 2, 'max_pages' => 2]], $this->logger->records);
        $this->responses = [];
        self::assertCount(2, $this->directory(maxPages: 2)->postableChannels($this->orgA, $this->teamA()), 'the cut list is cached as it is');
    }

    public function testCacheHitExpiryRefreshAndForget(): void
    {
        $this->responses = [
            $this->page([['C00000001', 'one', false, true]], null),
            $this->page([['C00000002', 'two', false, true]], null),
            $this->page([['C00000003', 'three', false, true]], null),
            $this->page([['C00000004', 'four', false, true]], null),
        ];
        $directory = $this->directory(ttl: 60);

        self::assertSame('one', $directory->postableChannels($this->orgA, $this->teamA())[0]->name);
        $this->clock->sleep(59);
        self::assertSame('one', $directory->postableChannels($this->orgA, $this->teamA())[0]->name, 'cache hit');
        self::assertCount(1, $this->calls);

        $this->clock->sleep(1);
        self::assertSame('two', $directory->postableChannels($this->orgA, $this->teamA())[0]->name, 'expired by the clock');
        self::assertSame('three', $directory->postableChannels($this->orgA, $this->teamA(), true)[0]->name, 'refresh bypasses the cache');
        self::assertSame('three', $directory->postableChannels($this->orgA, $this->teamA())[0]->name, 'refresh stored the fresh list');

        $directory->forget($this->orgA, $this->teamA());
        self::assertSame('four', $directory->postableChannels($this->orgA, $this->teamA())[0]->name);
        self::assertCount(4, $this->calls);
    }

    public function testZeroTtlNeverCaches(): void
    {
        $this->responses = [$this->page([['C00000001', 'one', false, true]], null), $this->page([['C00000002', 'two', false, true]], null)];
        $directory       = $this->directory(ttl: 0);

        $directory->postableChannels($this->orgA, $this->teamA());
        self::assertSame('two', $directory->postableChannels($this->orgA, $this->teamA())[0]->name);
        self::assertSame([], $this->channelEntries());
    }

    public function testMalformedOrFutureCacheEntriesAreIgnored(): void
    {
        $directory       = $this->directory();
        $this->responses = [$this->page([['C00000001', 'one', false, true]], null)];
        $directory->postableChannels($this->orgA, $this->teamA());
        $key = array_key_first(array_filter($this->cache->getValues(), static fn (mixed $v, string|int $k): bool => $v !== null && str_starts_with((string) $k, 'nowo_slack_kit.ch.'), ARRAY_FILTER_USE_BOTH));
        self::assertIsString($key);

        $bad = [
            'not an array',
            ['at' => 'x', 'channels' => []],
            ['at' => Fake::NOW, 'channels' => 'x'],
            ['at' => Fake::NOW + 10, 'channels' => []],
            ['at' => Fake::NOW, 'channels' => ['x']],
            ['at' => Fake::NOW, 'channels' => [['bad id', 'n', false, true]]],
            ['at' => Fake::NOW, 'channels' => [['C00000001', 1, false, true]]],
            ['at' => Fake::NOW, 'channels' => [['C00000001', 'n', 'no', true]]],
            ['at' => Fake::NOW, 'channels' => [['C00000001', 'n', false, null]]],
        ];
        foreach ($bad as $i => $value) {
            $item = $this->cache->getItem($key);
            $this->cache->save($item->set($value));
            $this->responses = [$this->page([['C00000001', 'fresh' . $i, false, true]], null)];
            self::assertSame('fresh' . $i, $directory->postableChannels($this->orgA, $this->teamA())[0]->name, 'entry ' . $i);
        }
    }

    public function testTenantIsolation(): void
    {
        $bindings = new InMemoryInstallationBindingStore([
            new SlackInstallationBinding($this->teamA(), $this->orgA),
            new SlackInstallationBinding($this->teamA(), $this->orgB),
            new SlackInstallationBinding($this->teamB(), $this->orgB),
        ]);
        $this->responses = [
            $this->page([['C00000001', 'a-of-org-a', false, true]], null),
            $this->page([['C00000002', 'a-of-org-b', false, true]], null),
            $this->page([['C00000003', 'b-of-org-b', false, true]], null),
        ];
        $directory = $this->directory(bindings: $bindings);

        self::assertSame('a-of-org-a', $directory->postableChannels($this->orgA, $this->teamA())[0]->name);
        self::assertSame('a-of-org-b', $directory->postableChannels($this->orgB, $this->teamA())[0]->name, 'one cache entry per owner scope');
        self::assertSame('b-of-org-b', $directory->postableChannels($this->orgB, $this->teamB())[0]->name);
        self::assertSame([Fake::TOKEN, Fake::TOKEN, Fake::OTHER_TOKEN], array_map(static fn (array $c): string => $c['token'], $this->calls), 'each workspace uses its own token');

        // org-a has no binding to workspace B; an unnamed workspace, another app or a look-alike scope are refused too.
        foreach ([[$this->orgA, $this->teamB()], [$this->orgA, SlackInstallationKey::default()], [$this->orgA, new SlackInstallationKey('other', SlackTeamId::fromString(Fake::TEAM))], [new SlackOwnerScope('organization', 'ORG-A'), $this->teamA()], [new SlackOwnerScope('personal', 'org-a'), $this->teamA()]] as [$scope, $key]) {
            try {
                $directory->postableChannels($scope, $key);
                self::fail('served ' . $scope->key() . ' / ' . $key->key());
            } catch (SlackApiException $e) {
                self::assertSame('not_bound', $e->errorCode);
            }
        }
        self::assertCount(3, $this->calls, 'refused before Slack is called');
    }

    public function testAStoreThatAnswersAnotherScopeIsNotTrusted(): void
    {
        $careless = new class($this->teamA(), $this->orgB) implements SlackInstallationBindingStoreInterface {
            public function __construct(private readonly SlackInstallationKey $key, private readonly SlackOwnerScope $scope)
            {
            }

            public function bind(SlackInstallationBinding $binding): void
            {
            }

            public function unbind(SlackInstallationKey $installation, SlackOwnerScope $scope): void
            {
            }

            public function bindingsOf(SlackInstallationKey $installation): array
            {
                return [];
            }

            public function bindingsFor(SlackOwnerScope $scope): array
            {
                return [new SlackInstallationBinding($this->key, $this->scope)];
            }
        };

        $this->expectExceptionMessage('Slack API error: not_bound');
        $this->directory(bindings: $careless)->postableChannels($this->orgA, $this->teamA());
    }

    public function testRateLimitIsThrownAndNothingIsCached(): void
    {
        $this->responses = [
            $this->page([['C00000001', 'one', false, true]], 'next'),
            new MockResponse('', ['http_code' => 429, 'response_headers' => ['retry-after' => '42']]),
        ];
        $directory = $this->directory();
        try {
            $directory->postableChannels($this->orgA, $this->teamA());
            self::fail('no exception');
        } catch (SlackRateLimitedException $e) {
            self::assertSame(42, $e->retryAfterSeconds);
            self::assertSame('ratelimited', $e->errorCode);
        }
        self::assertSame([], $this->channelEntries(), 'a partial list is never cached');

        // The 429 is remembered: no further HTTP call until Retry-After passes.
        $this->expectException(SlackRateLimitedException::class);
        $directory->postableChannels($this->orgA, $this->teamA());
    }

    public function testTheTokenNeverReachesLogsExceptionsOrTheCache(): void
    {
        $this->responses = [
            $this->page([['C00000001', 'one', false, true]], 'more'),
            $this->page([], 'evenmore'),
            Fake::error('invalid_auth'),
        ];
        $directory = $this->directory(maxPages: 2);
        $directory->postableChannels($this->orgA, $this->teamA());
        try {
            $directory->postableChannels($this->orgA, $this->teamA(), true);
            self::fail('no exception');
        } catch (SlackApiException $e) {
            for ($t = $e; $t instanceof Throwable; $t = $t->getPrevious()) {
                self::assertStringNotContainsString(Fake::TOKEN, $t->getMessage());
            }
        }

        self::assertNotSame([], $this->logger->records);
        self::assertStringNotContainsString(Fake::TOKEN, (string) json_encode($this->logger->records));
        self::assertStringNotContainsString(Fake::TOKEN, serialize($this->cache->getValues()));
    }

    /**
     * @return list<mixed>
     */
    private function channelEntries(): array
    {
        $entries = [];
        foreach ($this->cache->getValues() as $key => $value) {
            if ($value !== null && str_starts_with((string) $key, 'nowo_slack_kit.ch.')) {
                $entries[] = $value;
            }
        }

        return $entries;
    }

    private function teamA(): SlackInstallationKey
    {
        return new SlackInstallationKey(SlackInstallationKey::DEFAULT_APP, SlackTeamId::fromString(Fake::TEAM));
    }

    private function teamB(): SlackInstallationKey
    {
        return new SlackInstallationKey(SlackInstallationKey::DEFAULT_APP, SlackTeamId::fromString(Fake::OTHER_TEAM));
    }

    /**
     * @param list<array{0: string, 1: string, 2: bool, 3: bool}> $channels
     */
    private function page(array $channels, ?string $next): MockResponse
    {
        return Fake::ok([
            'channels'          => array_map(static fn (array $c): array => ['id' => $c[0], 'name' => $c[1], 'is_private' => $c[2], 'is_member' => $c[3]], $channels),
            'response_metadata' => ['next_cursor' => $next ?? ''],
        ]);
    }

    private function directory(int $ttl = 120, int $maxPages = 10, ?SlackInstallationBindingStoreInterface $bindings = null): SlackChannelDirectory
    {
        $store = new InMemoryInstallationStore(
            [SlackInstallationKey::DEFAULT_APP => SlackSecret::signingSecret(Fake::SIGNING_SECRET)],
            [Fake::installation(Fake::TEAM, Fake::TOKEN), Fake::installation(Fake::OTHER_TEAM, Fake::OTHER_TOKEN)],
        );
        $http = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            parse_str((string) $options['body'], $form);
            $this->calls[] = ['token' => substr((string) ($options['normalized_headers']['authorization'][0] ?? ''), strlen('Authorization: Bearer ')), 'cursor' => isset($form['cursor']) && is_string($form['cursor']) ? $form['cursor'] : null];

            return array_shift($this->responses) ?? self::fail('unexpected Slack call');
        });
        $client = new SlackApiClient($http, $store, new ApiPolicy(), new ClientMemory($this->cache), $this->clock, null, $this->logger);

        return new SlackChannelDirectory(
            $client,
            $bindings ?? new InMemoryInstallationBindingStore([new SlackInstallationBinding($this->teamA(), $this->orgA)]),
            $this->cache,
            $this->clock,
            $ttl,
            $maxPages,
            $this->logger,
        );
    }
}
