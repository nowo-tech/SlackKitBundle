<?php

declare(strict_types=1);

namespace Nowo\SlackKitBundle\Tests\Unit\Api;

use Nowo\SlackKitBundle\Api\ApiPolicy;
use Nowo\SlackKitBundle\Api\ClientMemory;
use Nowo\SlackKitBundle\Api\PostedMessage;
use Nowo\SlackKitBundle\Api\SlackApiClient;
use Nowo\SlackKitBundle\Api\SlackMessage;
use Nowo\SlackKitBundle\Credentials\SlackInstallationKey;
use Nowo\SlackKitBundle\Id\SlackChannelId;
use Nowo\SlackKitBundle\Tests\Support\Fake;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

use function array_column;
use function array_shift;
use function json_decode;
use function strlen;
use function substr;

/**
 * Symfony Beacon spec 275 T001 / FR-008: a root post returns its channel and `ts`, a thread reply carries `thread_ts`
 * and returns its own `ts`, and `chat.update` edits by channel and `ts`.
 */
final class PostAndUpdateTest extends TestCase
{
    public function testRootPostThreadReplyAndUpdate(): void
    {
        $calls     = [];
        $responses = [
            Fake::ok(['channel' => Fake::CHANNEL, 'ts' => '1793836800.000100']),
            Fake::ok(['channel' => Fake::CHANNEL, 'ts' => '1793836900.000200']),
            Fake::ok(['channel' => Fake::CHANNEL, 'ts' => '1793836800.000100']),
        ];
        $http = new MockHttpClient(static function (string $method, string $url, array $options) use (&$calls, &$responses): MockResponse {
            $calls[] = ['method' => substr($url, strlen(SlackApiClient::BASE_URL)), 'body' => json_decode($options['body'], true)];

            return array_shift($responses) ?? self::fail('unexpected Slack call');
        });
        $client  = new SlackApiClient($http, Fake::store(), new ApiPolicy(), new ClientMemory(new ArrayAdapter()), new MockClock('@' . Fake::NOW));
        $key     = SlackInstallationKey::default();
        $channel = SlackChannelId::fromString(Fake::CHANNEL);

        $root = $client->postMessage($key, $channel, SlackMessage::plain('New issue'));
        self::assertEquals(new PostedMessage(Fake::CHANNEL, '1793836800.000100'), $root);

        $reply = $client->postMessage($key, $channel, new SlackMessage('Regression', threadTs: $root->ts));
        self::assertEquals(new PostedMessage(Fake::CHANNEL, '1793836900.000200'), $reply);

        $client->updateMessage($key, $root, new SlackMessage('Resolved', threadTs: $root->ts));

        self::assertSame(['chat.postMessage', 'chat.postMessage', 'chat.update'], array_column($calls, 'method'));
        self::assertArrayNotHasKey('thread_ts', $calls[0]['body']);
        self::assertSame('1793836800.000100', $calls[1]['body']['thread_ts']);
        self::assertSame(Fake::CHANNEL, $calls[2]['body']['channel']);
        self::assertSame('1793836800.000100', $calls[2]['body']['ts']);
        self::assertSame('Resolved', $calls[2]['body']['text']);
        self::assertArrayNotHasKey('thread_ts', $calls[2]['body'], 'chat.update never moves a message into a thread');
    }
}
