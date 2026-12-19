<?php

declare(strict_types=1);

namespace Nowo\SlackKitBundle\Api;

use Nowo\SlackKitBundle\Security\SlackSecret;
use Nowo\SlackKitBundle\Settings\SlackKitConfigProviderInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

use function ctype_digit;
use function max;
use function min;
use function preg_match;
use function trim;

/**
 * Posts to a Slack incoming webhook (`https://hooks.slack.com/services/…` only, enforced by {@see SlackSecret::webhookUrl()}):
 * no redirects, timeouts, a response cap, and Slack's plain-text error codes mapped to {@see SlackApiException}.
 */
final readonly class IncomingWebhookClient implements IncomingWebhookClientInterface
{
    /**
     * @param HttpClientInterface $http logger-free, untraced HttpClient (`nowo_slack_kit.webhook_http_client`, never the
     *                                  host `http_client` option): the URL is a credential
     * @param ApiPolicy $policy timeouts and caps
     * @param SlackKitConfigProviderInterface|null $settings runtime settings (1.10, REQ-RUNTIME-004): when set, the
     *                                                       limits of each call come from it instead of `$policy`
     */
    public function __construct(
        private HttpClientInterface $http,
        private ApiPolicy $policy,
        private ?SlackKitConfigProviderInterface $settings = null,
    ) {
    }

    /**
     * {@inheritDoc}
     */
    public function post(SlackSecret $webhookUrl, SlackMessage $message): void
    {
        if ($webhookUrl->kind !== SlackSecret::WEBHOOK_URL) {
            throw new SlackApiException('invalid_webhook_url');
        }
        $policy = $this->policy();
        $cap    = $policy->maxResponseBytes;
        try {
            $response = $this->http->request('POST', $webhookUrl->reveal(), [
                'json'          => $message->toArguments(),
                'timeout'       => $policy->timeout,
                'max_duration'  => $policy->maxDuration,
                'max_redirects' => 0,
                'verify_peer'   => true,
                'verify_host'   => true,
                // @igor-ignore - Per-request HttpClient option; captures only the immutable byte cap, no request state.
                'on_progress' => static function (int $downloaded, int $total) use ($cap): void {
                    if ($downloaded > $cap || $total > $cap) {
                        throw new SlackApiException('response_too_large');
                    }
                },
            ]);
            $status = $response->getStatusCode();
            if ($status === 429) {
                $retryAfter = $response->getHeaders(false)['retry-after'][0] ?? '';

                throw new SlackRateLimitedException(min($policy->maxRetryAfter, ctype_digit($retryAfter) ? max(1, (int) $retryAfter) : SlackApiClient::DEFAULT_RETRY_AFTER));
            }
            $body = trim($response->getContent(false));
        } catch (ExceptionInterface $e) {
            throw new SlackApiException('transport_error', RedactedTransportException::from($e));
        }
        if ($status === 200) {
            return;
        }

        throw new SlackApiException(preg_match('/^[a-z0-9_]{1,64}$/', $body) === 1 ? $body : 'http_' . $status);
    }

    /**
     * Transport limits of a call made now: the runtime settings when wired, else the configured policy.
     */
    private function policy(): ApiPolicy
    {
        return $this->settings?->current()->apiPolicy() ?? $this->policy;
    }
}
