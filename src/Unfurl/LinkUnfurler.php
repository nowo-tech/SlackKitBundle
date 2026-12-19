<?php

declare(strict_types=1);

namespace Nowo\SlackKitBundle\Unfurl;

use Nowo\SlackKitBundle\Api\SlackApiException;
use Nowo\SlackKitBundle\Api\SlackRateLimitedException;
use Nowo\SlackKitBundle\Credentials\SlackInstallationKey;
use Nowo\SlackKitBundle\Id\SlackTeamId;
use Nowo\SlackKitBundle\Id\SlackUserId;
use Nowo\SlackKitBundle\Support\ExceptionClass;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;

use function array_key_exists;
use function count;
use function hrtime;
use function in_array;
use function is_array;
use function is_string;
use function preg_match;

/**
 * Link unfurling (1.11, SK-UNFURL): a verified `link_shared` event of an installed workspace is turned into one
 * `chat.unfurl` call with the cards the host resolver returned, sent with that workspace's bot token. Nothing is sent
 * when the resolver returns no card. Best effort and time-bound: any failure of the step (resolver, Slack refusal,
 * rate limit, cache or installation store) is logged (exception class and reason code only, never a URL or a token)
 * and the unfurl is dropped, so the event, whose listeners already ran, is never failed or retried for it (audit
 * ZLM-L1); a 429 is remembered per workspace with its `Retry-After`, so no `chat.unfurl` is sent until it passes.
 * With a resolver budget (inline ingress), a resolver slower than the budget gets no Slack call (ZLM-L2).
 */
final readonly class LinkUnfurler
{
    /** Most links passed to the resolver per event. */
    public const MAX_LINKS = 10;

    /** Longest URL passed to the resolver. */
    public const MAX_URL_LENGTH = 3000;

    /**
     * Resolver budget in seconds with `ingress.async: false`: with `chat.unfurl` capped at 2 s, the answer stays within
     * Slack's 3 seconds.
     */
    public const INLINE_RESOLVER_BUDGET = 0.8;

    /**
     * @param SlackLinkUnfurlResolverInterface $resolver host port (`ingress.link_unfurl_resolver`)
     * @param SlackUnfurlApiInterface $api `chat.unfurl` client
     * @param LoggerInterface $logger PSR-3 logger (codes and counts only)
     * @param float|null $resolverBudget seconds the resolver may take before the unfurl is skipped (set when the
     *                                   Events API is handled inline, {@see self::INLINE_RESOLVER_BUDGET}); null: none
     */
    public function __construct(
        private SlackLinkUnfurlResolverInterface $resolver,
        private SlackUnfurlApiInterface $api,
        private LoggerInterface $logger = new NullLogger(),
        private ?float $resolverBudget = null,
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
            $this->unfurl($installation, $team, $user, $target, $urls);
        } catch (SlackRateLimitedException $e) {
            $this->logger->warning('Slack link unfurl dropped: rate limited.', ['installation' => $installation->key(), 'reason' => 'ratelimited', 'retry_after' => $e->retryAfterSeconds]);
        } catch (SlackApiException $e) {
            $this->logger->warning('Slack link unfurl refused.', ['installation' => $installation->key(), 'reason' => $e->errorCode]);
        } catch (Throwable $e) {
            $this->logger->error('Slack link unfurl failed.', ['installation' => $installation->key(), 'reason' => 'unfurl', 'exception' => ExceptionClass::of($e)]);
        }
    }

    /**
     * Asks the resolver and sends the cards it returned for the requested URLs.
     *
     * @param list<string> $urls
     */
    private function unfurl(SlackInstallationKey $installation, SlackTeamId $team, SlackUserId $user, SlackUnfurlTarget $target, array $urls): void
    {
        $started = hrtime(true);
        $answer  = $this->resolver->unfurl($team->value, $user->value, $urls);
        $elapsed = (hrtime(true) - $started) / 1e9;
        $cards   = [];
        foreach ($answer as $url => $card) {
            if ($card instanceof SlackUnfurlCard && in_array($url, $urls, true) && !array_key_exists($url, $cards)) {
                $cards[$url] = $card;
            }
        }
        if ($cards === []) {
            return;
        }
        if ($this->resolverBudget !== null && $elapsed > $this->resolverBudget) {
            $this->logger->warning('Slack link unfurl skipped: resolver over budget.', ['installation' => $installation->key(), 'reason' => 'resolver_budget', 'cards' => count($cards)]);

            return;
        }

        $this->api->unfurl($installation, $target, $cards);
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
            if (!is_string($url) || in_array($url, $urls, true) || preg_match('#^https?://[\x21-\x7e]{1,' . self::MAX_URL_LENGTH . '}\z#', $url) !== 1 || preg_match('/[<>|]/', $url) === 1) {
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
