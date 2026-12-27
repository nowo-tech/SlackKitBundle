<?php

declare(strict_types=1);

namespace Nowo\SlackKitBundle\Api;

use DateTimeImmutable;
use JsonException;
use Nowo\SlackKitBundle\Credentials\SlackInstallation;
use Nowo\SlackKitBundle\Credentials\SlackInstallationKey;
use Nowo\SlackKitBundle\Credentials\SlackInstallationStoreInterface;
use Nowo\SlackKitBundle\Event\SlackInstallationUnhealthyEvent;
use Nowo\SlackKitBundle\Health\CredentialHealthRecorder;
use Nowo\SlackKitBundle\Id\SlackChannelId;
use Nowo\SlackKitBundle\Id\SlackUserId;
use Nowo\SlackKitBundle\Settings\SlackKitConfigProviderInterface;
use Nowo\SlackKitBundle\Unfurl\SlackUnfurlApiInterface;
use Nowo\SlackKitBundle\Unfurl\SlackUnfurlCard;
use Nowo\SlackKitBundle\Unfurl\SlackUnfurlTarget;
use Psr\Clock\ClockInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

use function ctype_digit;
use function in_array;
use function is_array;
use function is_bool;
use function is_string;
use function json_decode;
use function max;
use function min;
use function str_starts_with;
use function strlen;
use function trim;

use const JSON_THROW_ON_ERROR;
use const PHP_FLOAT_MAX;

/**
 * The Slack Web API client (contract §4): constant base URL, token in the `Authorization` header only, no redirects,
 * idle and total timeouts, a response size cap, typed errors and rate limits that are thrown, never slept on.
 */
final readonly class SlackApiClient implements SlackApiClientInterface, SlackUserDirectoryInterface, SlackChannelListerInterface, SlackUnfurlApiInterface
{
    /** The only host the client talks to. */
    public const BASE_URL = 'https://slack.com/api/';

    /** Methods that take form arguments; the others take JSON. */
    public const FORM_METHODS = ['auth.test', 'users.lookupByEmail', 'users.info', 'conversations.list'];

    /** Longest `next_cursor` accepted from or sent to Slack. */
    public const MAX_CURSOR_LENGTH = 512;

    /** Default `User-Agent` header of the Slack calls. */
    public const USER_AGENT = 'nowo-slack-kit/1.0';

    /** Default wait when Slack rate limits without `Retry-After`. */
    public const DEFAULT_RETRY_AFTER = 30;

    /**
     * Longest idle and total time of a `chat.unfurl` call, in seconds (1.11): it may run before the Events API answer,
     * which Slack expects within 3 seconds.
     */
    public const UNFURL_MAX_DURATION = 2.0;

    /**
     * @param HttpClientInterface $http Symfony HttpClient: `nowo_slack_kit.http_client` or the framework `http_client`
     *                                  (a MockHttpClient in tests and the demo)
     * @param SlackInstallationStoreInterface $store installation store
     * @param ApiPolicy $policy timeouts and caps
     * @param ClientMemory $memory remembered rate limits and unhealthy reports
     * @param ClockInterface $clock clock
     * @param EventDispatcherInterface|null $events dispatcher of {@see SlackInstallationUnhealthyEvent}
     * @param LoggerInterface $logger PSR-3 logger (codes only)
     * @param string $userAgent `User-Agent` header
     * @param SlackKitConfigProviderInterface|null $settings runtime settings (1.10, REQ-RUNTIME-004): when set, the
     *                                                       limits of each call come from it instead of `$policy`
     * @param CredentialHealthRecorder|null $health credential health recorder (1.14, `health.enabled`): the outcome of
     *                                              each call that used a bot token, for the credential health report
     */
    public function __construct(
        private HttpClientInterface $http,
        private SlackInstallationStoreInterface $store,
        private ApiPolicy $policy,
        private ClientMemory $memory,
        private ClockInterface $clock,
        private ?EventDispatcherInterface $events = null,
        private LoggerInterface $logger = new NullLogger(),
        private string $userAgent = self::USER_AGENT,
        private ?SlackKitConfigProviderInterface $settings = null,
        private ?CredentialHealthRecorder $health = null,
    ) {
    }

    /**
     * `auth.test`.
     */
    public function authTest(SlackInstallationKey $installation): AuthTestResult
    {
        $data = $this->call($installation, 'auth.test', []);

        return new AuthTestResult($this->string($data, 'team'), $this->string($data, 'team_id'), $this->string($data, 'user'), $this->string($data, 'user_id'), $this->string($data, 'bot_id'));
    }

    /**
     * `conversations.open`.
     */
    public function openDirectMessage(SlackInstallationKey $installation, SlackUserId $user): SlackChannelId
    {
        $data    = $this->call($installation, 'conversations.open', ['users' => $user->value]);
        $channel = $data['channel'] ?? null;

        return SlackChannelId::tryFrom(is_array($channel) ? ($channel['id'] ?? null) : null) ?? throw new SlackApiException('invalid_response');
    }

    /**
     * `chat.postMessage`.
     */
    public function postMessage(SlackInstallationKey $installation, SlackChannelId $channel, SlackMessage $message): PostedMessage
    {
        $data = $this->call($installation, 'chat.postMessage', ['channel' => $channel->value] + $message->toArguments());
        $ts   = $this->string($data, 'ts');
        if ($ts === '') {
            throw new SlackApiException('invalid_response');
        }

        return new PostedMessage($this->string($data, 'channel') !== '' ? $this->string($data, 'channel') : $channel->value, $ts);
    }

    /**
     * `chat.update`.
     */
    public function updateMessage(SlackInstallationKey $installation, PostedMessage $target, SlackMessage $message): void
    {
        $arguments = ['channel' => $target->channel, 'ts' => $target->ts] + $message->toArguments();
        unset($arguments['unfurl_links'], $arguments['unfurl_media'], $arguments['thread_ts']);
        $this->call($installation, 'chat.update', $arguments);
    }

    /**
     * `chat.delete`.
     */
    public function deleteMessage(SlackInstallationKey $installation, PostedMessage $target): void
    {
        $this->call($installation, 'chat.delete', ['channel' => $target->channel, 'ts' => $target->ts]);
    }

    /**
     * `chat.postEphemeral`.
     */
    public function postEphemeral(SlackInstallationKey $installation, SlackChannelId $channel, SlackUserId $user, SlackMessage $message): void
    {
        $arguments = ['channel' => $channel->value, 'user' => $user->value] + $message->toArguments();
        unset($arguments['unfurl_links'], $arguments['unfurl_media']);
        $this->call($installation, 'chat.postEphemeral', $arguments);
    }

    /**
     * `users.lookupByEmail`.
     */
    public function lookupUserByEmail(SlackInstallationKey $installation, string $email): ?SlackUserId
    {
        $resolved = $this->installation($installation);
        if (!$resolved->allowEmailLookup) {
            throw new EmailLookupDisabledException();
        }
        try {
            $data = $this->call($installation, 'users.lookupByEmail', ['email' => $email], $resolved);
        } catch (SlackApiException $e) {
            if ($e->errorCode === 'users_not_found') {
                return null;
            }
            throw $e;
        }
        $user = $data['user'] ?? null;

        return SlackUserId::tryFrom(is_array($user) ? ($user['id'] ?? null) : null);
    }

    /**
     * `users.info` (1.4).
     */
    public function userProfile(SlackInstallationKey $installation, SlackUserId $user): SlackUserProfile
    {
        $data    = $this->call($installation, 'users.info', ['user' => $user->value]);
        $member  = is_array($data['user'] ?? null) ? $data['user'] : [];
        $profile = is_array($member['profile'] ?? null) ? $member['profile'] : [];
        if (!$user->equals(SlackUserId::tryFrom($member['id'] ?? null))) {
            throw new SlackApiException('invalid_response');
        }
        $name = '';
        foreach ([$profile['display_name'] ?? null, $profile['real_name'] ?? null, $member['name'] ?? null] as $candidate) {
            if (is_string($candidate) && trim($candidate) !== '') {
                $name = trim($candidate);
                break;
            }
        }
        $email = is_string($profile['email'] ?? null) && trim($profile['email']) !== '' ? trim($profile['email']) : null;

        $confirmed = $member['is_email_confirmed'] ?? null;

        return new SlackUserProfile($user, $name !== '' ? $name : $user->value, $email, ($member['is_bot'] ?? false) === true, ($member['deleted'] ?? false) === true, is_bool($confirmed) ? $confirmed : null);
    }

    /**
     * `conversations.list` (1.9): public channels and the private channels the bot is in, archived ones excluded.
     * Entries with a malformed id or name, direct messages and private channels the bot is not a member of are
     * dropped.
     */
    public function listChannels(SlackInstallationKey $installation, ?string $cursor = null, int $limit = SlackChannelListerInterface::DEFAULT_PAGE_SIZE): SlackChannelPage
    {
        $arguments = [
            'types'            => 'public_channel,private_channel',
            'exclude_archived' => 'true',
            'limit'            => (string) max(1, min(SlackChannelListerInterface::MAX_PAGE_SIZE, $limit)),
        ];
        if ($cursor !== null && $cursor !== '') {
            if (strlen($cursor) > self::MAX_CURSOR_LENGTH) {
                throw new SlackApiException('invalid_cursor');
            }
            $arguments['cursor'] = $cursor;
        }
        $data     = $this->call($installation, 'conversations.list', $arguments);
        $channels = [];
        foreach (is_array($data['channels'] ?? null) ? $data['channels'] : [] as $entry) {
            $channel = is_array($entry) ? $this->channel($entry) : null;
            if ($channel instanceof SlackChannel) {
                $channels[] = $channel;
            }
        }
        $metadata = is_array($data['response_metadata'] ?? null) ? $data['response_metadata'] : [];
        $next     = $metadata['next_cursor'] ?? null;

        return new SlackChannelPage($channels, is_string($next) && $next !== '' && strlen($next) <= self::MAX_CURSOR_LENGTH ? $next : null);
    }

    /**
     * `chat.unfurl` (1.11): the cards keyed by URL, each sent as an escaped message attachment. Time-bound by
     * {@see self::UNFURL_MAX_DURATION}.
     *
     * @param array<string, SlackUnfurlCard> $cards
     */
    public function unfurl(SlackInstallationKey $installation, SlackUnfurlTarget $target, array $cards): void
    {
        $unfurls = [];
        foreach ($cards as $url => $card) {
            $unfurls[$url] = $card->toUnfurl();
        }
        $this->call($installation, 'chat.unfurl', $target->arguments + ['unfurls' => $unfurls], null, self::UNFURL_MAX_DURATION);
    }

    /**
     * @param array<string, mixed> $arguments
     * @param float $durationCap upper bound of the idle and total timeouts of this call, in seconds
     *
     * @return array<string, mixed>
     */
    private function call(SlackInstallationKey $key, string $method, array $arguments, ?SlackInstallation $installation = null, float $durationCap = PHP_FLOAT_MAX): array
    {
        $installation ??= $this->installation($key);
        $startedAt = DateTimeImmutable::createFromInterface($this->clock->now());
        $now       = $startedAt->getTimestamp();
        // Rate limits are remembered per installation (one bucket per app and workspace, spec 237 FR-018).
        $memoryKey = $installation->storageKey()->workspaceKey();
        $wait      = $this->memory->rateLimitedFor($memoryKey, $method, $now);
        if ($wait > 0) {
            throw new SlackRateLimitedException($wait);
        }

        $policy  = $this->policy();
        $cap     = $policy->maxResponseBytes;
        $options = [
            'headers'       => ['Authorization' => 'Bearer ' . $installation->botToken->reveal(), 'User-Agent' => $this->userAgent],
            'timeout'       => min($policy->timeout, $durationCap),
            'max_duration'  => min($policy->maxDuration, $durationCap),
            'max_redirects' => 0,
            'verify_peer'   => true,
            'verify_host'   => true,
            // @igor-ignore - Per-request HttpClient option; captures only the immutable byte cap, no request state.
            'on_progress' => static function (int $downloaded, int $total) use ($cap): void {
                if ($downloaded > $cap || $total > $cap) {
                    throw new SlackApiException('response_too_large');
                }
            },
        ];
        $options[in_array($method, self::FORM_METHODS, true) ? 'body' : 'json'] = $arguments;

        try {
            $response = $this->http->request('POST', self::BASE_URL . $method, $options);
            $status   = $response->getStatusCode();
            if ($status === 429) {
                $retryAfter = $response->getHeaders(false)['retry-after'][0] ?? '';
                $seconds    = min($policy->maxRetryAfter, ctype_digit($retryAfter) ? max(1, (int) $retryAfter) : self::DEFAULT_RETRY_AFTER);
                $this->memory->rememberRateLimit($memoryKey, $method, $now, $seconds);
                $this->logger->warning('Slack rate limited a call.', ['installation' => $key->key(), 'method' => $method, 'retry_after' => $seconds]);
                $this->health?->failure($installation, 'ratelimited', $status);

                throw new SlackRateLimitedException($seconds);
            }
            $content = $response->getContent(false);
        } catch (ExceptionInterface $e) {
            $this->health?->failure($installation, 'transport_error', null);

            throw new SlackApiException('transport_error', RedactedTransportException::from($e));
        }

        try {
            $data = json_decode($content, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            $this->recordServerError($installation, $status);

            throw new SlackApiException('invalid_response', $e);
        }
        if (!is_array($data)) {
            $this->recordServerError($installation, $status);

            throw new SlackApiException('invalid_response');
        }
        /** @var array<string, mixed> $data */
        if (($data['ok'] ?? null) === true) {
            $this->health?->success($installation, $startedAt);

            return $data;
        }
        if ($status >= 500) {
            $this->recordServerError($installation, $status);
        }

        $error = is_string($data['error'] ?? null) ? $data['error'] : 'unknown_error';
        $this->logger->info('Slack refused a call.', ['installation' => $key->key(), 'method' => $method, 'error' => (new SlackApiException($error))->errorCode]);
        if ($status < 500) {
            $this->health?->failure($installation, $error, $status);
        }
        if ($error === 'ratelimited') {
            $seconds = min($policy->maxRetryAfter, self::DEFAULT_RETRY_AFTER);
            $this->memory->rememberRateLimit($memoryKey, $method, $now, $seconds);

            throw new SlackRateLimitedException($seconds);
        }
        if (in_array($error, SlackAuthException::CODES, true)) {
            if ($this->events instanceof EventDispatcherInterface && $this->memory->shouldReportUnhealthy($memoryKey)) {
                $this->events->dispatch(new SlackInstallationUnhealthyEvent($key, $error));
            }

            throw new SlackAuthException($error);
        }
        if ($error === 'missing_scope') {
            throw new SlackScopeException($data['needed'] ?? null);
        }

        throw new SlackApiException($error);
    }

    /**
     * The installation of the key. A store answer for another workspace (a store that ignores part of the key) is
     * refused like a missing installation: one workspace's token never serves another (spec 237).
     */
    private function installation(SlackInstallationKey $key): SlackInstallation
    {
        $installation = $this->store->find($key);
        if (!$installation instanceof SlackInstallation || $installation->isRevoked() || !$key->admits($installation)) {
            throw new SlackApiException('not_installed');
        }
        if ($installation->isTokenExpired($this->clock->now())) {
            $this->health?->failure($installation, 'token_expired', null);

            throw new SlackAuthException('token_expired');
        }

        return $installation;
    }

    /**
     * A 5xx answer without a usable body is a transport failure for the credential health report (1.14).
     */
    private function recordServerError(SlackInstallation $installation, int $status): void
    {
        if ($status >= 500) {
            $this->health?->failure($installation, 'transport_error', $status);
        }
    }

    /**
     * A channel entry of `conversations.list`, or null when it is not a postable channel of the bot.
     *
     * @param array<mixed> $entry
     */
    private function channel(array $entry): ?SlackChannel
    {
        $id   = SlackChannelId::tryFrom($entry['id'] ?? null);
        $name = $entry['name'] ?? null;
        if (!$id instanceof SlackChannelId || !is_string($name) || trim($name) === '' || ($entry['is_archived'] ?? false) === true
            || ($entry['is_im'] ?? false) === true || ($entry['is_mpim'] ?? false) === true || str_starts_with($id->value, 'D')) {
            return null;
        }
        $private = ($entry['is_private'] ?? false) === true || ($entry['is_group'] ?? false) === true;
        $member  = $entry['is_member'] ?? null;
        if ($private && $member === false) {
            // A bot token only lists the private channels it is in; anything else is not postable.
            return null;
        }

        return new SlackChannel($id->value, trim($name), $private, $private || $member === true);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function string(array $data, string $key): string
    {
        return is_string($data[$key] ?? null) ? $data[$key] : '';
    }

    /**
     * Transport limits of a call made now: the runtime settings when wired, else the configured policy.
     */
    private function policy(): ApiPolicy
    {
        return $this->settings?->current()->apiPolicy() ?? $this->policy;
    }
}
