<?php

declare(strict_types=1);

namespace Nowo\SlackKitBundle\Tests\Unit\Interaction;

use DateTimeImmutable;
use Nowo\SlackKitBundle\BlockKit\BlockKitLimitException;
use Nowo\SlackKitBundle\BlockKit\Blocks;
use Nowo\SlackKitBundle\Id\SlackTeamId;
use Nowo\SlackKitBundle\Id\SlackUserId;
use Nowo\SlackKitBundle\Ingress\UnverifiedPayloadPeek;
use Nowo\SlackKitBundle\Interaction\ButtonValueCodec;
use Nowo\SlackKitBundle\Linking\SlackLink;
use Nowo\SlackKitBundle\Tests\Support\Fake;
use Nowo\SlackKitBundle\Tests\Support\Ingress;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\Request;

use function array_map;
use function explode;
use function mb_strlen;
use function range;
use function str_repeat;
use function strlen;
use function substr;

/**
 * Symfony Beacon spec 275 T001 / T006: `static_select` menus whose options carry signed `nsk1` values, routed like
 * buttons (the Assign dropdown).
 */
final class StaticSelectTest extends TestCase
{
    private const ACTION = 'beacon.issue.resolve';

    /** A Beacon account id (UUID), the realistic payload of an Assign option. */
    private const MEMBER = '00000000-0000-4000-8000-0000000000aa';

    public function testBuildsTheElement(): void
    {
        $codec   = $this->codec();
        $ana     = Blocks::option('Ana', $codec->sign(self::ACTION, ['a' => self::MEMBER], SlackTeamId::fromString(Fake::TEAM)), 'ana@example.test');
        $me      = Blocks::option('Assign to me', $codec->sign(self::ACTION, ['me' => true], SlackTeamId::fromString(Fake::TEAM)));
        $select  = Blocks::staticSelect(self::ACTION, [$ana, $me], 'Assign…', $me);
        $actions = Blocks::actions([$select]);

        self::assertSame('static_select', $select['type']);
        self::assertSame(self::ACTION, $select['action_id']);
        self::assertSame([$ana, $me], $select['options']);
        self::assertSame(['type' => 'plain_text', 'text' => 'Assign…', 'emoji' => true], $select['placeholder']);
        self::assertSame($me, $select['initial_option']);
        self::assertSame(['type' => 'plain_text', 'text' => 'Ana', 'emoji' => true], $ana['text']);
        self::assertSame(['type' => 'plain_text', 'text' => 'ana@example.test', 'emoji' => true], $ana['description'] ?? null);
        self::assertArrayNotHasKey('description', $me);
        self::assertSame([$select], $actions['elements']);
        self::assertLessThanOrEqual(Blocks::MAX_OPTION_VALUE, strlen($ana['value']), 'a UUID and the workspace fit Slack\'s option value cap');

        $bare = Blocks::staticSelect(self::ACTION, [$ana]);
        self::assertArrayNotHasKey('placeholder', $bare);
        self::assertArrayNotHasKey('initial_option', $bare);
    }

    public function testSlackLimits(): void
    {
        $codec   = $this->codec();
        $options = array_map(static fn (int $i): array => Blocks::option(str_repeat('n', 200), $codec->sign(self::ACTION, ['i' => $i])), range(1, 100));
        $select  = Blocks::staticSelect(self::ACTION, $options, str_repeat('p', 300));

        self::assertCount(100, $select['options']);
        self::assertSame(75, mb_strlen($options[0]['text']['text']), 'option text capped at 75 with an ellipsis');
        self::assertStringEndsWith('…', $options[0]['text']['text']);
        self::assertSame(150, mb_strlen($select['placeholder']['text']));
        self::assertSame(75, mb_strlen(Blocks::option('x', $options[0]['value'], str_repeat('d', 100))['description']['text'] ?? ''));

        $refusals = [
            'too many options' => static fn (): array => Blocks::staticSelect(self::ACTION, [...$options, Blocks::option('x', $codec->sign(self::ACTION, ['i' => 101]))]),
            'no option'        => static fn (): array => Blocks::staticSelect(self::ACTION, []),
            'bad action id'    => static fn (): array => Blocks::staticSelect('Bad Id', [$options[0]]),
            'duplicate values' => static fn (): array => Blocks::staticSelect(self::ACTION, [$options[0], $options[0]]),
            'foreign initial'  => static fn (): array => Blocks::staticSelect(self::ACTION, [$options[0]], null, $options[1]),
            'unsigned value'   => static fn (): array => Blocks::option('x', 'member-1'),
            'value over 150'   => static fn (): array => Blocks::option('x', $codec->sign(self::ACTION, ['a' => str_repeat('a', 80)])),
            'empty value'      => static fn (): array => Blocks::option('x', ''),
        ];
        foreach ($refusals as $case => $make) {
            try {
                $make();
                self::fail($case);
            } catch (BlockKitLimitException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testSignedOptionRoundTripsToTheHandler(): void
    {
        $ingress = $this->ingress();
        $value   = $ingress->codec->sign(self::ACTION, ['a' => self::MEMBER], SlackTeamId::fromString(Fake::TEAM));

        $response = $ingress->controller->interactions($this->request($this->selectPayload($value)));

        self::assertSame(200, $response->getStatusCode());
        self::assertCount(1, $ingress->handler->seen);
        $seen = $ingress->handler->seen[0];
        self::assertSame(self::ACTION, $seen->actionId);
        self::assertSame(['a' => self::MEMBER], $seen->data);
        self::assertSame('acc-1', $seen->actor?->accountId, 'the host checks permission on the actor, as for buttons');
        self::assertFalse($seen->legacy);
    }

    public function testTamperedForeignAndUnsignedOptionsAreRefused(): void
    {
        $ingress = new Ingress();
        $ingress->identities->saveLink(new SlackLink('acc-1', SlackTeamId::fromString(Fake::TEAM), SlackUserId::fromString(Fake::USER), new DateTimeImmutable('@1'), new DateTimeImmutable('@1')));
        $team              = SlackTeamId::fromString(Fake::TEAM);
        $good              = $ingress->codec->sign(self::ACTION, ['a' => self::MEMBER], $team);
        $other             = new ButtonValueCodec(ButtonValueCodec::deriveKey('another-install-kernel-secret-not-real'), [], new MockClock('@' . Fake::NOW));
        [, $payload, $mac] = explode('.', $good);
        $forgedPayload     = ButtonValueCodec::base64UrlEncode(ButtonValueCodec::canonicalJson(['d' => ['a' => '00000000-0000-4000-8000-0000000000bb'], 'exp' => Fake::NOW + 3600, 't' => Fake::TEAM]));

        $cases = [
            'tampered payload'      => 'nsk1.' . $forgedPayload . '.' . $mac,
            'tampered mac'          => 'nsk1.' . $payload . '.' . substr($mac, 0, -1) . ($mac[-1] === 'A' ? 'B' : 'A'),
            'other workspace'       => $ingress->codec->sign(self::ACTION, ['a' => self::MEMBER], SlackTeamId::fromString(Fake::OTHER_TEAM)),
            'other install key'     => $other->sign(self::ACTION, ['a' => self::MEMBER], $team),
            'other action'          => $ingress->codec->sign('beacon.issue.assign', ['a' => self::MEMBER], $team),
            'unsigned legacy-shape' => '{"a":"resolve"}',
            'no value'              => null,
        ];
        foreach ($cases as $case => $value) {
            $response = $ingress->controller->interactions($this->request($this->selectPayload($value)));
            self::assertSame(403, $response->getStatusCode(), $case);
            self::assertSame('Button no longer valid', $response->getContent(), $case);
        }
        self::assertSame([], $ingress->handler->seen);
    }

    public function testThePeekReadsTheSelectedOption(): void
    {
        $value = $this->codec()->sign(self::ACTION, ['d' => 'dest-1']);
        self::assertSame('dest-1', (new UnverifiedPayloadPeek(Fake::form($this->selectPayload($value))))->actionDataString('d', '/^dest-\d$/'));
        self::assertNull((new UnverifiedPayloadPeek(Fake::form($this->selectPayload(null))))->actionDataString('d', '/.*/'));
        self::assertSame('', ButtonValueCodec::actionValue(['selected_option' => ['value' => 1]]));
        self::assertSame('', ButtonValueCodec::actionValue(['selected_option' => 'x']));
    }

    private function codec(): ButtonValueCodec
    {
        return new ButtonValueCodec(ButtonValueCodec::deriveKey(Fake::KERNEL_SECRET), [], new MockClock('@' . Fake::NOW));
    }

    private function ingress(): Ingress
    {
        $ingress = new Ingress();
        $ingress->identities->saveLink(new SlackLink('acc-1', SlackTeamId::fromString(Fake::TEAM), SlackUserId::fromString(Fake::USER), new DateTimeImmutable('@1'), new DateTimeImmutable('@1')));

        return $ingress;
    }

    /**
     * A `block_actions` payload of a `static_select` choice (no `value`, the option in `selected_option`).
     *
     * @return array<string, mixed>
     */
    private function selectPayload(?string $value): array
    {
        $payload = Fake::blockActions(self::ACTION, 'unused');
        $action  = ['type' => 'static_select', 'action_id' => self::ACTION, 'block_id' => 'b1', 'action_ts' => '1793836801.000200'];
        if ($value !== null) {
            $action['selected_option'] = ['text' => ['type' => 'plain_text', 'text' => 'Ana'], 'value' => $value];
        }
        $payload['actions'] = [$action];

        return $payload;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function request(array $payload): Request
    {
        $body = Fake::form($payload);

        return Request::create('/slack/interactions', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'] + Fake::signed($body), $body);
    }
}
