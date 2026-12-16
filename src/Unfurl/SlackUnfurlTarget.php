<?php

declare(strict_types=1);

namespace Nowo\SlackKitBundle\Unfurl;

use InvalidArgumentException;
use Nowo\SlackKitBundle\Id\SlackChannelId;

use function is_string;
use function preg_match;

/**
 * Where `chat.unfurl` attaches the cards (1.11): a posted message (`channel` + `ts`) or a message being written
 * (`unfurl_id` + `source`, from the event's own values).
 */
final readonly class SlackUnfurlTarget
{
    /** Accepted message timestamp / unfurl id. */
    public const TS_PATTERN = '/^[0-9]{1,12}\.[0-9]{1,8}$/D';

    /** Accepted `source` values. */
    public const SOURCE_PATTERN = '/^[a-z_]{1,40}$/D';

    /**
     * @param array<string, string> $arguments the `chat.unfurl` arguments naming the target
     */
    private function __construct(public array $arguments)
    {
    }

    /**
     * A posted message.
     *
     * @throws InvalidArgumentException when the timestamp is malformed
     */
    public static function message(SlackChannelId $channel, string $ts): self
    {
        if (preg_match(self::TS_PATTERN, $ts) !== 1) {
            throw new InvalidArgumentException('Malformed Slack message timestamp.');
        }

        return new self(['channel' => $channel->value, 'ts' => $ts]);
    }

    /**
     * A message being written (`unfurl_id` and `source` of the event).
     *
     * @throws InvalidArgumentException when a value is malformed
     */
    public static function unfurlId(string $unfurlId, string $source): self
    {
        if (preg_match('/^[A-Za-z0-9._\-]{1,128}$/D', $unfurlId) !== 1 || preg_match(self::SOURCE_PATTERN, $source) !== 1) {
            throw new InvalidArgumentException('Malformed Slack unfurl id or source.');
        }

        return new self(['unfurl_id' => $unfurlId, 'source' => $source]);
    }

    /**
     * The target of a `link_shared` event, or null when it names none: `unfurl_id` + `source` when present, else
     * `channel` + `message_ts`.
     *
     * @param array<mixed> $event
     */
    public static function fromEvent(array $event): ?self
    {
        try {
            $unfurlId = $event['unfurl_id'] ?? null;
            $source   = $event['source'] ?? null;
            if (is_string($unfurlId) && is_string($source)) {
                return self::unfurlId($unfurlId, $source);
            }
            $channel = SlackChannelId::tryFrom($event['channel'] ?? null);
            $ts      = $event['message_ts'] ?? null;

            return $channel instanceof SlackChannelId && is_string($ts) ? self::message($channel, $ts) : null;
        } catch (InvalidArgumentException) {
            return null;
        }
    }
}
