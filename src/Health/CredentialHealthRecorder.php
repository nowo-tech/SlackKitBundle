<?php

declare(strict_types=1);

namespace Nowo\SlackKitBundle\Health;

use DateTimeImmutable;
use Nowo\CredentialHealthContract\CredentialKind;
use Nowo\CredentialHealthContract\CredentialRevokedEvent;
use Nowo\CredentialHealthContract\FailureCategory;
use Nowo\SlackKitBundle\Credentials\SlackInstallation;
use Nowo\SlackKitBundle\Support\ExceptionClass;
use Psr\Clock\ClockInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;

use function in_array;
use function intdiv;

/**
 * Records the outcome of the Web API calls that used an installation's bot token (1.14), for the credential health
 * report: a success, or a failure Slack blamed on the token (or transport). On `token_revoked` / `account_inactive` it
 * also records the revocation and, when this worker's write made the transition and an event dispatcher is wired,
 * dispatches {@see CredentialRevokedEvent} once. A single `invalid_auth` is a failure, never a revocation.
 *
 * `app_uninstalled` / `tokens_revoked` events record the revocation the same way ({@see self::revoked()}), and the
 * OAuth install records the default app's client secret outcome (`invalid_client`, {@see self::oauthExchange()}).
 *
 * Recording never breaks a call: a store failure (table not created yet, database down, a lock timeout) is logged as a
 * warning with the exception class only, and so is a failing listener of the event. The store writes on its own
 * session, never in the host's transaction (audit ZRB-H1). Stateless.
 */
final readonly class CredentialHealthRecorder
{
    /** Slack codes recorded as a failure, with their category; any other refusal is not about the credential. */
    public const CATEGORIES = [
        'invalid_auth'     => FailureCategory::Auth,
        'not_authed'       => FailureCategory::Auth,
        'token_revoked'    => FailureCategory::Revoked,
        'account_inactive' => FailureCategory::Revoked,
        'token_expired'    => FailureCategory::Expired,
        'ratelimited'      => FailureCategory::Quota,
        'missing_scope'    => FailureCategory::Other,
        'transport_error'  => FailureCategory::Transport,
    ];

    /** Codes that are clear revocation evidence: they record the revocation and dispatch the event. */
    public const REVOCATION_CODES = ['token_revoked', 'account_inactive'];

    /** `oauth.v2.access` code recorded as a client secret failure. */
    public const INVALID_CLIENT = 'invalid_client';

    /**
     * @param CredentialHealthStoreInterface $store outcome store
     * @param ClockInterface $clock clock
     * @param EventDispatcherInterface|null $events dispatcher of {@see CredentialRevokedEvent} (null: no event)
     * @param LoggerInterface $logger PSR-3 logger (store failures: exception class only)
     */
    public function __construct(
        private CredentialHealthStoreInterface $store,
        private ClockInterface $clock,
        private ?EventDispatcherInterface $events = null,
        private LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /**
     * A call with the installation's token succeeded (`ok: true`).
     *
     * @param DateTimeImmutable|null $startedAt when the call started (a revocation recorded later is kept; null: now)
     */
    public function success(SlackInstallation $installation, ?DateTimeImmutable $startedAt = null): void
    {
        $key = CredentialHealthKeys::ofInstallation($installation);
        if ($key === null) {
            return;
        }
        try {
            $this->store->recordSuccess($key, $this->now(), $startedAt);
        } catch (Throwable $e) {
            $this->failed($e);
        }
    }

    /**
     * A call with the installation's token failed with a Slack code (or `transport_error`). Codes outside
     * {@see self::CATEGORIES} are ignored.
     *
     * @param int|null $httpStatus HTTP status of the answer, null when there was none (transport) or no call
     *                             (a locally expired token)
     */
    public function failure(SlackInstallation $installation, string $code, ?int $httpStatus): void
    {
        $category = self::CATEGORIES[$code] ?? null;
        $key      = CredentialHealthKeys::ofInstallation($installation);
        if (!$category instanceof FailureCategory || $key === null) {
            return;
        }
        $now = $this->now();
        try {
            $this->store->recordFailure($key, $category, self::statusClass($code, $httpStatus), $code, $now);
            if (!in_array($code, self::REVOCATION_CODES, true)) {
                return;
            }
        } catch (Throwable $e) {
            $this->failed($e);

            return;
        }
        $this->revoke($key, $code, $now);
    }

    /**
     * Slack told the app its token is gone (`app_uninstalled`, `tokens_revoked` event): records the revocation and
     * dispatches the event once per transition, like a `token_revoked` answer.
     */
    public function revoked(SlackInstallation $installation, string $code): void
    {
        $key = CredentialHealthKeys::ofInstallation($installation);
        if ($key !== null) {
            $this->revoke($key, $code, $this->now());
        }
    }

    /**
     * The outcome of an `oauth.v2.access` exchange with an app's client secret: null for a success, a Slack code for a
     * refusal; only `invalid_client` is about the secret (other codes are ignored).
     */
    public function oauthExchange(string $app, ?string $code): void
    {
        if ($code !== null && $code !== self::INVALID_CLIENT) {
            return;
        }
        $key = CredentialHealthKeys::clientSecret($app);
        try {
            if ($code === null) {
                $this->store->recordSuccess($key, $this->now());
            } else {
                $this->store->recordFailure($key, FailureCategory::Auth, null, $code, $this->now());
            }
        } catch (Throwable $e) {
            $this->failed($e);
        }
    }

    /**
     * `2xx`…`5xx` for an HTTP answer, `none` for a transport failure without one, null when no call was made.
     */
    public static function statusClass(string $code, ?int $httpStatus): ?string
    {
        if ($httpStatus !== null && $httpStatus >= 100 && $httpStatus <= 599) {
            return intdiv($httpStatus, 100) . 'xx';
        }

        return $code === 'transport_error' ? 'none' : null;
    }

    /**
     * Records the revocation; the worker whose conditional write made the transition dispatches the event, after the
     * durable write. A failing listener is logged (class only), never thrown into the Slack call.
     */
    private function revoke(string $key, string $code, DateTimeImmutable $now): void
    {
        try {
            if (!$this->store->markRevoked($key, $code, $now)) {
                return;
            }
        } catch (Throwable $e) {
            $this->failed($e);

            return;
        }
        try {
            $this->events?->dispatch(new CredentialRevokedEvent(
                CredentialHealthKeys::KIT,
                $key,
                CredentialHealthKeys::PROVIDER,
                CredentialKind::OAuthToken,
                null,
                $now,
                FailureCategory::Revoked,
                $code,
            ));
        } catch (Throwable $e) {
            $this->logger->warning('Slack credential revoked event listener failed ({exception_class}).', ['exception_class' => ExceptionClass::of($e)]);
        }
    }

    private function now(): DateTimeImmutable
    {
        return DateTimeImmutable::createFromInterface($this->clock->now());
    }

    private function failed(Throwable $e): void
    {
        $this->logger->warning('Slack credential health outcome could not be recorded ({exception_class}).', ['exception_class' => ExceptionClass::of($e)]);
    }
}
