<?php

declare(strict_types=1);

namespace Nowo\SlackKitBundle\Tests\Unit\Api;

use Nowo\SlackKitBundle\Api\ApiPolicy;
use Nowo\SlackKitBundle\Api\ClientMemory;
use Nowo\SlackKitBundle\Api\SlackApiClient;
use Nowo\SlackKitBundle\Api\SlackApiException;
use Nowo\SlackKitBundle\Api\SlackChannel;
use Nowo\SlackKitBundle\Api\SlackChannelListerInterface;
use Nowo\SlackKitBundle\Api\SlackScopeException;
use Nowo\SlackKitBundle\Credentials\SlackInstallationKey;
use Nowo\SlackKitBundle\Tests\Support\Fake;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

use function str_repeat;

/**
 * Symfony Beacon spec 275 T001: `conversations.list`, one page.
 */
final class ListChannelsTest extends TestCase
{
    public function testSendsFormArgumentsAndParsesThePage(): void
    {
        $calls  = [];
        $client = $this->client(static function (string $method, string $url, array $options) use (&$calls): MockResponse {
            $calls[] = ['url' => $url, 'options' => $options];

            return Fake::ok([
                'channels' => [
                    ['id' => 'C00000001', 'name' => 'general', 'is_private' => false, 'is_member' => true],
                    ['id' => 'C00000002', 'name' => 'random', 'is_private' => false, 'is_member' => false],
                    ['id' => 'G00000003', 'name' => 'ops', 'is_private' => true, 'is_member' => true],
                    ['id' => 'C00000004', 'name' => ' legacy ', 'is_group' => true],
                    ['id' => 'C00000005', 'name' => 'hidden', 'is_private' => true, 'is_member' => false],
                    ['id' => 'C00000006', 'name' => 'old', 'is_archived' => true],
                    ['id' => 'D00000007', 'name' => 'dm'],
                    ['id' => 'C00000008', 'name' => 'imflag', 'is_im' => true],
                    ['id' => 'C00000009', 'name' => 'mpim', 'is_mpim' => true],
                    ['id' => 'bad id', 'name' => 'x'],
                    ['id' => 'C00000010', 'name' => ''],
                    ['id' => 'C00000011'],
                    'not an array',
                ],
                'response_metadata' => ['next_cursor' => 'dGVhbTpDMDAwMDAwMTE='],
            ]);
        });

        $page = $client->listChannels(SlackInstallationKey::default(), 'Y3Vyc29y', 5000);

        self::assertEquals([
            new SlackChannel('C00000001', 'general', false, true),
            new SlackChannel('C00000002', 'random', false, false),
            new SlackChannel('G00000003', 'ops', true, true),
            new SlackChannel('C00000004', 'legacy', true, true),
        ], $page->channels);
        self::assertSame('dGVhbTpDMDAwMDAwMTE=', $page->nextCursor);
        self::assertSame('https://slack.com/api/conversations.list', $calls[0]['url']);
        self::assertSame('types=public_channel%2Cprivate_channel&exclude_archived=true&limit=1000&cursor=Y3Vyc29y', $calls[0]['options']['body']);
        self::assertContains('Authorization: Bearer ' . Fake::TOKEN, $calls[0]['options']['headers']);
        self::assertSame(0, $calls[0]['options']['max_redirects']);
    }

    public function testLastPageAndDefaults(): void
    {
        $bodies = [];
        $client = $this->client(static function (string $method, string $url, array $options) use (&$bodies): MockResponse {
            $bodies[] = $options['body'];

            return Fake::ok(['channels' => 'x', 'response_metadata' => ['next_cursor' => '']]);
        });

        $page = $client->listChannels(SlackInstallationKey::default());
        self::assertSame([], $page->channels);
        self::assertNull($page->nextCursor);
        $client->listChannels(SlackInstallationKey::default(), '', 0);
        self::assertSame([
            'types=public_channel%2Cprivate_channel&exclude_archived=true&limit=' . SlackChannelListerInterface::DEFAULT_PAGE_SIZE,
            'types=public_channel%2Cprivate_channel&exclude_archived=true&limit=1',
        ], $bodies);
    }

    public function testOversizedCursorsAreRefused(): void
    {
        $client = $this->client(static fn (): MockResponse => Fake::ok(['channels' => [], 'response_metadata' => ['next_cursor' => str_repeat('a', 513)]]));
        self::assertNull($client->listChannels(SlackInstallationKey::default())->nextCursor);

        try {
            $client->listChannels(SlackInstallationKey::default(), str_repeat('a', 513));
            self::fail('accepted');
        } catch (SlackApiException $e) {
            self::assertSame('invalid_cursor', $e->errorCode);
        }
    }

    public function testMissingScopeIsTyped(): void
    {
        $client = $this->client(static fn (): MockResponse => Fake::error('missing_scope', ['needed' => 'groups:read']));
        try {
            $client->listChannels(SlackInstallationKey::default());
            self::fail('accepted');
        } catch (SlackScopeException $e) {
            self::assertSame('groups:read', $e->neededScope);
        }
    }

    /**
     * @param callable(string, string, array<string, mixed>): MockResponse $responder
     */
    private function client(callable $responder): SlackApiClient
    {
        return new SlackApiClient(new MockHttpClient($responder), Fake::store(), new ApiPolicy(), new ClientMemory(new ArrayAdapter()), new MockClock('@' . Fake::NOW));
    }
}
