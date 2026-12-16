<?php

declare(strict_types=1);

namespace Nowo\SlackKitBundle\Unfurl;

use Nowo\SlackKitBundle\Api\SlackApiException;
use Nowo\SlackKitBundle\Api\SlackRateLimitedException;
use Nowo\SlackKitBundle\Credentials\SlackInstallationKey;
use Nowo\SlackKitBundle\Id\SlackTeamId;
use Nowo\SlackKitBundle\Id\SlackUserId;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;

use function array_key_exists;
use function count;
use function in_array;
use function is_array;
use function is_string;
use function preg_match;

/**
 * Link unfurling (1.11, SK-UNFURL): a verified `link_shared` event of an installed workspace is turned into one
 * `chat.unfurl` call with the cards the host resolver returned, sent with that workspace's bot token. Nothing is sent
 * when the resolver returns no card. Best effort and time-bound: a resolver failure, a Slack refusal or a rate limit
 * is logged (codes and counts only, never a URL or a token) and the unfurl is dropped, so the event is never failed or
 * retried for it; a 429 is remembered per workspace with its `Retry-After`, so no `chat.unfurl` is sent until it
 * passes.
 */
final readonly class LinkUnfurler
{
    /** Most links passed to the resolver per event. */
    public const MAX_LINKS = 10;

    /** Longest URL passed to the resolver. */
    public const MAX_URL_LENGTH = 3000;

    /**
     * @param SlackLinkUnfurlResolverInterface $resolver host port (`ingress.link_unfurl_resolver`)
     * @param SlackUnfurlApiInterface $api `chat.unfurl` client
     * @param LoggerInterface $logger PSR-3 logger (codes and counts only)
     */
    public function __construct(
        private SlackLinkUnfurlResolverInterface $resolver,
        private SlackUnfurlApiInterface $api,
        private LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /**
     * Unfurls the links of one verified `link_shared` event of the installation.
     *
     * @param array<mixed> $event the event (`event` of the envelope)
     */
    public function handle(SlackInstallationKey $installation, array $event): void
    {
        $team   = $installation->team;
        $user   = SlackUserId::tryFrom($event['user'] ?? null);
        $target = SlackUnfurlTarget::fromEvent($event);
        $urls   = $this->urls($event['links'] ?? null);
        if (!$team instanceof SlackTeamId || !$user instanceof SlackUserId || !$target instanceof SlackUnfurlTarget || $urls === []) {
            return;
        }

        try {
            $answer = $this->resolver->unfurl($team->value, $user->value, $urls);
        } catch (Throwable $e) {
            $this->logger->error('Slack link unfurl resolver failed.', ['installation' => $installation->key(), 'reason' => 'resolver', 'exception' => $e::class]);

            return;
        }
        $cards = [];
        foreach ($answer as $url => $card) {
            if ($card instanceof SlackUnfurlCard && in_array($url, $urls, true) && !array_key_exists($url, $cards)) {
                $cards[$url] = $card;
            }
        }
        if ($cards === []) {
            return;
        }

        try {
            $this->api->unfurl($installation, $target, $cards);
        } catch (SlackRateLimitedException $e) {
            $this->logger->warning('Slack link unfurl dropped: rate limited.', ['installation' => $installation->key(), 'reason' => 'ratelimited', 'retry_after' => $e->retryAfterSeconds, 'cards' => count($cards)]);
        } catch (SlackApiException $e) {
            $this->logger->warning('Slack link unfurl refused.', ['installation' => $installation->key(), 'reason' => $e->errorCode, 'cards' => count($cards)]);
        }
    }

    /**
     * The distinct, well-formed `http(s)` URLs of the event's links, at most {@see self::MAX_LINKS}.
     *
     * @return list<string>
     */
    private function urls(mixed $links): array
    {
        $urls = [];
        foreach (is_array($links) ? $links : [] as $link) {
            $url = is_array($link) ? ($link['url'] ?? null) : null;
            if (!is_string($url) || in_array($url, $urls, true) || preg_match('#^https?://[\x21-\x7e]{1,' . self::MAX_URL_LENGTH . '}$#', $url) !== 1 || preg_match('/[<>|]/', $url) === 1) {
                continue;
            }
            $urls[] = $url;
            if (count($urls) === self::MAX_LINKS) {
                break;
            }
        }

        return $urls;
    }
}
