<?php

declare(strict_types=1);

namespace Nowo\SlackKitBundle\Tests\Unit\Settings;

use Nowo\SlackKitBundle\Api\ApiPolicy;
use Nowo\SlackKitBundle\Api\ClientMemory;
use Nowo\SlackKitBundle\Api\IncomingWebhookClient;
use Nowo\SlackKitBundle\Api\ResponseUrlClient;
use Nowo\SlackKitBundle\Api\SlackApiClient;
use Nowo\SlackKitBundle\Api\SlackApiException;
use Nowo\SlackKitBundle\Api\SlackChannel;
use Nowo\SlackKitBundle\Api\SlackChannelListerInterface;
use Nowo\SlackKitBundle\Api\SlackChannelPage;
use Nowo\SlackKitBundle\Api\SlackMessage;
use Nowo\SlackKitBundle\Api\SlackRateLimitedException;
use Nowo\SlackKitBundle\Api\SlackResponseUrlReply;
use Nowo\SlackKitBundle\Channel\SlackChannelDirectory;
use Nowo\SlackKitBundle\Credentials\InMemoryInstallationBindingStore;
use Nowo\SlackKitBundle\Credentials\SlackInstallationBinding;
use Nowo\SlackKitBundle\Credentials\SlackInstallationKey;
use Nowo\SlackKitBundle\Credentials\SlackOwnerScope;
use Nowo\SlackKitBundle\Id\SlackTeamId;
use Nowo\SlackKitBundle\Install\SlackOAuthClient;
use Nowo\SlackKitBundle\Install\SlackOAuthExchange;
use Nowo\SlackKitBundle\Messenger\RateLimitRetryMiddleware;
use Nowo\SlackKitBundle\Security\SlackSecret;
use Nowo\SlackKitBundle\Settings\SlackKitConfig;
use Nowo\SlackKitBundle\Tests\Support\Fake;
use Nowo\SlackKitBundle\Tests\Support\MutableConfigProvider;
use PHPUnit\Framework\TestCase;
use stdClass;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\Exception\RecoverableMessageHandlingException;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\StackInterface;
use Symfony\Component\Messenger\Middleware\StackMiddleware;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;

/**
 * REQ-RUNTIME-004 rule 3 (1.10): every consumer asks the settings port on each use, so a value changed in the
 * database applies to the next use of the same service instance (worker mode, no container rebuild, no reset).
 */
final class RuntimeSettingsConsumersTest extends TestCase
{
    public function testSlackApiClientTakesTheLimitsOfEachCall(): void
    {
        $seen     = [];
        $settings = new MutableConfigProvider(new SlackKitConfig(apiTimeout: 3.0, apiMaxDuration: 4.0));
        $http     = new MockHttpClient(static function (string $method, string $url, array $options) use (&$seen): MockResponse {
            $seen[] = [$options['timeout'], $options['max_duration']];

            return Fake::ok(['team' => 'Fake team', 'team_id' => Fake::TEAM, 'user' => 'fakebot', 'user_id' => 'U0000000B', 'bot_id' => 'B00000000']);
        });
        $client = new SlackApiClient($http, Fake::store(), new ApiPolicy(), new ClientMemory(new ArrayAdapter()), new MockClock('@' . Fake::NOW), settings: $settings);

        $client->authTest(SlackInstallationKey::default());
        $settings->config = $settings->config->with(apiTimeout: 9.0, apiMaxDuration: 12.0);
        $client->authTest(SlackInstallationKey::default());

        self::assertSame([[3.0, 4.0], [9.0, 12.0]], $seen);
    }

    public function testSlackApiClientCapsRetryAfterWithTheCurrentSetting(): void
    {
        $settings = new MutableConfigProvider(new SlackKitConfig(maxRetryAfter: 5));
        $http     = new MockHttpClient(static fn (): MockResponse => new MockResponse('', ['http_code' => 429, 'response_headers' => ['retry-after' => '600']]));
        $client   = new SlackApiClient($http, Fake::store(), new ApiPolicy(), new ClientMemory(new ArrayAdapter()), new MockClock('@' . Fake::NOW), settings: $settings);
        try {
            $client->authTest(SlackInstallationKey::default());
            self::fail('not rate limited');
        } catch (SlackRateLimitedException $e) {
            self::assertSame(5, $e->retryAfterSeconds());
        }
    }

    public function testWebhookAndResponseUrlClientsTakeTheLimitsOfEachCall(): void
    {
        $seen     = [];
        $settings = new MutableConfigProvider(new SlackKitConfig(apiTimeout: 2.0));
        $http     = new MockHttpClient(static function (string $method, string $url, array $options) use (&$seen): MockResponse {
            $seen[] = $options['timeout'];

            return new MockResponse('ok');
        });
        $webhook   = new IncomingWebhookClient($http, new ApiPolicy(), $settings);
        $responses = new ResponseUrlClient($http, new ApiPolicy(), $settings);

        $webhook->post(SlackSecret::webhookUrl(Fake::WEBHOOK), SlackMessage::plain('hi'));
        $responses->respond(SlackSecret::responseUrl(Fake::RESPONSE_URL), SlackResponseUrlReply::delete());
        $settings->config = $settings->config->with(apiTimeout: 8.0);
        $webhook->post(SlackSecret::webhookUrl(Fake::WEBHOOK), SlackMessage::plain('hi'));
        $responses->respond(SlackSecret::responseUrl(Fake::RESPONSE_URL), SlackResponseUrlReply::delete());

        self::assertSame([2.0, 2.0, 8.0, 8.0], $seen);
    }

    public function testOAuthClientTakesTheLimitsOfEachCall(): void
    {
        $seen     = [];
        $settings = new MutableConfigProvider(new SlackKitConfig(apiMaxDuration: 6.0));
        $http     = new MockHttpClient(static function (string $method, string $url, array $options) use (&$seen): MockResponse {
            $seen[] = $options['max_duration'];

            return new MockResponse('{"ok":false,"error":"invalid_code"}');
        });
        $client   = new SlackOAuthClient($http, new ApiPolicy(), $settings);
        $exchange = new SlackOAuthExchange(Fake::CLIENT_ID, SlackSecret::clientSecret(Fake::CLIENT_SECRET), 'fake-code', 'https://example.test/cb');
        foreach ([6.0, 14.0] as $duration) {
            $settings->config = $settings->config->with(apiMaxDuration: $duration);
            try {
                $client->exchange($exchange);
                self::fail('accepted');
            } catch (SlackApiException $e) {
                self::assertSame('invalid_code', $e->errorCode);
            }
        }

        self::assertSame([6.0, 14.0], $seen);
    }

    public function testRetryMiddlewareReadsMaxAttemptsOnEachFailure(): void
    {
        $settings   = new MutableConfigProvider(new SlackKitConfig(maxAttempts: 1));
        $middleware = new RateLimitRetryMiddleware(10, $settings);
        $envelope   = new Envelope(new stdClass(), [new RedeliveryStamp(1)]);
        try {
            $middleware->handle($envelope, $this->failing());
            self::fail('retried although max_attempts is 1');
        } catch (HandlerFailedException) {
        }

        $settings->config = $settings->config->with(maxAttempts: 5);
        $this->expectException(RecoverableMessageHandlingException::class);
        $middleware->handle($envelope, $this->failing());
    }

    public function testChannelDirectoryReadsTheCacheAndPageCapOnEachList(): void
    {
        $lister = new class implements SlackChannelListerInterface {
            public int $pages = 0;

            public function listChannels(SlackInstallationKey $installation, ?string $cursor = null, int $limit = self::DEFAULT_PAGE_SIZE): SlackChannelPage
            {
                ++$this->pages;

                return new SlackChannelPage([new SlackChannel('C0000000' . $this->pages, 'c' . $this->pages, false, true)], 'next');
            }
        };
        $scope        = new SlackOwnerScope('organization', 'org-a');
        $installation = new SlackInstallationKey(SlackInstallationKey::DEFAULT_APP, SlackTeamId::fromString(Fake::TEAM));
        $settings     = new MutableConfigProvider(new SlackKitConfig(channelsCacheTtl: 0, channelsMaxPages: 2));
        $directory    = new SlackChannelDirectory($lister, new InMemoryInstallationBindingStore([new SlackInstallationBinding($installation, $scope)]), new ArrayAdapter(), new MockClock('@' . Fake::NOW), 600, 40, settings: $settings);

        self::assertCount(2, $directory->postableChannels($scope, $installation));
        self::assertSame(2, $lister->pages, 'max_pages 2 from the port, not 40');

        $settings->config = $settings->config->with(channelsCacheTtl: 60, channelsMaxPages: 3);
        self::assertCount(3, $directory->postableChannels($scope, $installation));
        self::assertSame(5, $lister->pages);
        self::assertCount(3, $directory->postableChannels($scope, $installation), 'cached now that cache_ttl is 60');
        self::assertSame(5, $lister->pages);

        $settings->config = $settings->config->with(channelsCacheTtl: 0);
        $directory->postableChannels($scope, $installation);
        self::assertSame(8, $lister->pages, 'cache_ttl 0 from the port: the cached list is ignored');
    }

    private function failing(): StackMiddleware
    {
        return new StackMiddleware(new class implements MiddlewareInterface {
            public function handle(Envelope $envelope, StackInterface $stack): Envelope
            {
                throw new HandlerFailedException($envelope, [new SlackRateLimitedException(5)]);
            }
        });
    }
}
