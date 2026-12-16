<?php

declare(strict_types=1);

namespace Nowo\SlackKitBundle\Tests\Unit\Unfurl;

use InvalidArgumentException;
use Nowo\SlackKitBundle\Api\SlackApiException;
use Nowo\SlackKitBundle\BlockKit\BlockKitLimitException;
use Nowo\SlackKitBundle\Credentials\SlackInstallationKey;
use Nowo\SlackKitBundle\Id\SlackChannelId;
use Nowo\SlackKitBundle\Id\SlackTeamId;
use Nowo\SlackKitBundle\Tests\Support\Fake;
use Nowo\SlackKitBundle\Tests\Support\FakeUnfurlResolver;
use Nowo\SlackKitBundle\Tests\Support\RecordingLogger;
use Nowo\SlackKitBundle\Tests\Support\RecordingUnfurlApi;
use Nowo\SlackKitBundle\Unfurl\LinkUnfurler;
use Nowo\SlackKitBundle\Unfurl\SlackUnfurlCard;
use Nowo\SlackKitBundle\Unfurl\SlackUnfurlTarget;
use PHPUnit\Framework\TestCase;
use stdClass;

use function array_keys;
use function array_map;
use function json_encode;
use function range;
use function str_repeat;

/**
 * 1.11 SK-UNFURL pieces: card cleaning and limits, the unfurl target and the unfurler's filtering and failures.
 */
final class UnfurlPiecesTest extends TestCase
{
    public function testCardFieldsAreCleanedAndLimited(): void
    {
        $card = new SlackUnfurlCard(" Title\r\nwith\tbreaks\x07 ", "Line\r\none\x00\nline two\r", null, '  ');
        self::assertSame('Title with breaks', $card->title);
        self::assertSame("Line\none\nline two", $card->text);
        self::assertNull($card->footer, 'a blank footer is dropped');
        self::assertSame(['fallback' => 'Title with breaks', 'title' => 'Title with breaks', 'text' => "Line\none\nline two"], $card->toUnfurl());

        $long = new SlackUnfurlCard(str_repeat('é', 400), str_repeat('a', 2000), null, str_repeat('f', 400));
        self::assertSame(str_repeat('é', SlackUnfurlCard::MAX_TITLE - 1) . '…', $long->title);
        self::assertSame(str_repeat('a', SlackUnfurlCard::MAX_TEXT - 1) . '…', $long->text);
        self::assertSame(str_repeat('f', SlackUnfurlCard::MAX_FOOTER - 1) . '…', $long->footer);

        $exact = new SlackUnfurlCard(str_repeat('x', SlackUnfurlCard::MAX_TITLE));
        self::assertSame(str_repeat('x', SlackUnfurlCard::MAX_TITLE), $exact->title);

        self::assertSame("Bad \u{FFFD} byte", (new SlackUnfurlCard("Bad \xC3 byte"))->title, 'invalid UTF-8 is replaced');

        // ZLM-I4: bidi overrides and isolates, zero-width characters and the BOM are removed from every field.
        $hidden = "\u{202E}A\u{202A}\u{200B}B\u{200F}\u{2066}C\u{2069}\u{FEFF}";
        $card   = new SlackUnfurlCard($hidden, $hidden . "\n" . $hidden, null, $hidden);
        self::assertSame('ABC', $card->title);
        self::assertSame("ABC\nABC", $card->text);
        self::assertSame('ABC', $card->footer);
    }

    public function testCardRefusals(): void
    {
        foreach ([
            static fn (): SlackUnfurlCard => new SlackUnfurlCard(" \x01\n "),
        ] as $build) {
            try {
                $build();
                self::fail('An empty title is refused.');
            } catch (InvalidArgumentException $e) {
                self::assertNotInstanceOf(BlockKitLimitException::class, $e);
            }
        }
        foreach ([
            static fn (): SlackUnfurlCard => new SlackUnfurlCard('T', '', 'http://beacon.example/x'),
            static fn (): SlackUnfurlCard => new SlackUnfurlCard('T', '', 'javascript:alert(1)'),
            static fn (): SlackUnfurlCard => new SlackUnfurlCard('T', '', 'https://beacon.example/a|b'),
            static fn (): SlackUnfurlCard => new SlackUnfurlCard('T', '', null, null, 'http://beacon.example/i.png'),
            static fn (): SlackUnfurlCard => new SlackUnfurlCard('T', '', null, null, 'data:image/png;base64,AAAA'),
        ] as $i => $build) {
            try {
                $build();
                self::fail('Only https URLs: case ' . $i);
            } catch (BlockKitLimitException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testTargets(): void
    {
        self::assertSame(['channel' => Fake::CHANNEL, 'ts' => '1.2'], SlackUnfurlTarget::message(SlackChannelId::fromString(Fake::CHANNEL), '1.2')->arguments);
        self::assertSame(['unfurl_id' => 'C123.456', 'source' => 'composer'], SlackUnfurlTarget::fromEvent(['unfurl_id' => 'C123.456', 'source' => 'composer', 'channel' => 'COMPOSER', 'message_ts' => '1.2'])?->arguments);
        self::assertSame(['channel' => Fake::CHANNEL, 'ts' => '1793836800.000100'], SlackUnfurlTarget::fromEvent(['channel' => Fake::CHANNEL, 'message_ts' => '1793836800.000100'])?->arguments);

        foreach ([
            [],
            ['channel' => Fake::CHANNEL],
            ['channel' => 'not-a-channel', 'message_ts' => '1.2'],
            ['channel' => Fake::CHANNEL, 'message_ts' => '<!channel>'],
            ['unfurl_id' => 'bad id', 'source' => 'composer'],
            ['unfurl_id' => 'C1.2', 'source' => 'Composer!'],
            ['unfurl_id' => 'C1.2'],
            ['channel' => Fake::CHANNEL, 'message_ts' => "1.2\n"],
            ['unfurl_id' => "C1.2\n", 'source' => 'composer'],
            ['unfurl_id' => 'C1.2', 'source' => "composer\n"],
        ] as $event) {
            self::assertNull(SlackUnfurlTarget::fromEvent($event), (string) json_encode($event));
        }
    }

    public function testTheUnfurlerSkipsIncompleteEvents(): void
    {
        [$unfurler, $resolver, $api] = $this->unfurler();
        $key                         = $this->key();
        $good                        = $this->linkShared();

        $unfurler->handle(SlackInstallationKey::default(), $good);
        $unfurler->handle($key, ['user' => 'not-a-user'] + $good);
        $unfurler->handle($key, ['message_ts' => 'x'] + $good);
        $unfurler->handle($key, ['links' => 'x'] + $good);
        $unfurler->handle($key, ['links' => [['url' => 'ftp://beacon.example/x'], ['url' => 'https://a.example/<x>'], ['url' => 'https://a.example/b|c'], ['url' => 'https://' . str_repeat('a', 3001)], ['url' => "https://beacon.example/x\n"], ['url' => 3], 'x']] + $good);

        self::assertSame([], $resolver->calls);
        self::assertSame([], $api->calls);
    }

    public function testTheUnfurlerPassesDistinctLinksAndKeepsOnlyRequestedCards(): void
    {
        [$unfurler, $resolver, $api] = $this->unfurler();
        $links                       = array_map(static fn (int $i): array => ['url' => 'https://beacon.example/p/' . $i], range(1, 15));
        $resolver->cards             = [
            'https://beacon.example/p/1'  => new SlackUnfurlCard('One'),
            'https://beacon.example/p/2'  => new stdClass(),
            'https://beacon.example/p/12' => new SlackUnfurlCard('Beyond the cap'),
        ];

        $unfurler->handle($this->key(), ['links' => [['url' => 'https://beacon.example/p/1'], ...$links]] + $this->linkShared());

        self::assertCount(LinkUnfurler::MAX_LINKS, $resolver->calls[0]['urls']);
        self::assertSame('https://beacon.example/p/1', $resolver->calls[0]['urls'][0]);
        self::assertSame('https://beacon.example/p/2', $resolver->calls[0]['urls'][1], 'duplicates are passed once');
        self::assertCount(1, $api->calls);
        self::assertSame(['https://beacon.example/p/1'], array_keys($api->calls[0]['cards']));
        self::assertSame('default:' . Fake::TEAM, $api->calls[0]['installation']->key());
    }

    public function testResolverAndSlackFailuresAreLoggedAndDropped(): void
    {
        [$unfurler, $resolver, $api, $logger] = $this->unfurler();
        $resolver->fail                       = true;
        $unfurler->handle($this->key(), $this->linkShared());
        self::assertSame([], $api->calls);

        $resolver->fail  = false;
        $resolver->cards = ['https://beacon.example/wiki/1' => new SlackUnfurlCard('One')];
        $api->error      = new SlackApiException('cannot_unfurl_url');
        $unfurler->handle($this->key(), $this->linkShared());
        self::assertCount(1, $api->calls);

        self::assertSame(['Slack link unfurl failed.', 'Slack link unfurl refused.'], $logger->messages());
        self::assertSame('cannot_unfurl_url', $logger->records[1]['context']['reason']);
        self::assertStringNotContainsString('beacon.example', (string) json_encode($logger->records));
    }

    public function testASlowResolverGetsNoSlackCallInline(): void
    {
        $resolver        = new FakeUnfurlResolver();
        $resolver->cards = ['https://beacon.example/wiki/1' => new SlackUnfurlCard('One')];
        $api             = new RecordingUnfurlApi();
        $logger          = new RecordingLogger();

        (new LinkUnfurler($resolver, $api, $logger, 0.0))->handle($this->key(), $this->linkShared());

        self::assertCount(1, $resolver->calls);
        self::assertSame([], $api->calls);
        self::assertSame(['Slack link unfurl skipped: resolver over budget.'], $logger->messages());
        self::assertSame('resolver_budget', $logger->records[0]['context']['reason']);
    }

    /**
     * @return array{0: LinkUnfurler, 1: FakeUnfurlResolver, 2: RecordingUnfurlApi, 3: RecordingLogger}
     */
    private function unfurler(): array
    {
        $resolver = new FakeUnfurlResolver();
        $logger   = new RecordingLogger();
        $api      = new RecordingUnfurlApi();

        return [new LinkUnfurler($resolver, $api, $logger), $resolver, $api, $logger];
    }

    private function key(): SlackInstallationKey
    {
        return new SlackInstallationKey('default', SlackTeamId::fromString(Fake::TEAM));
    }

    /**
     * @return array<string, mixed>
     */
    private function linkShared(): array
    {
        return [
            'type'       => 'link_shared',
            'user'       => Fake::USER,
            'channel'    => Fake::CHANNEL,
            'message_ts' => '1793836800.000100',
            'links'      => [['domain' => 'beacon.example', 'url' => 'https://beacon.example/wiki/1']],
        ];
    }
}
