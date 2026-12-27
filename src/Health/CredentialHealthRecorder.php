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
 * Recording never breaks a call: a store failure (table not created yet, database down) is logged with the exception
 * class only and swallowed. Stateless.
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
     */
    public function success(SlackInstallation $installation): void
    {
        $key = CredentialHealthKeys::ofInstallation($installation);
        if ($key === null) {
            return;
        }
        try {
            $this->store->recordSuccess($key, $this->now());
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
            if (!in_array($code, self::REVOCATION_CODES, true) || !$this->store->markRevoked($key, $code, $now)) {
                return;
            }
        } catch (Throwable $e) {
            $this->failed($e);

            return;
        }
        // After the durable write, only by the worker whose conditional update made the transition.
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

    private function now(): DateTimeImmutable
    {
        return DateTimeImmutable::createFromInterface($this->clock->now());
    }

    private function failed(Throwable $e): void
    {
        $this->logger->warning('Slack credential health outcome could not be recorded ({exception_class}).', ['exception_class' => ExceptionClass::of($e)]);
    }
}
