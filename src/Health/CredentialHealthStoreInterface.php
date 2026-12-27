<?php

declare(strict_types=1);

namespace Nowo\SlackKitBundle\Health;

use DateTimeImmutable;
use Nowo\CredentialHealthContract\FailureCategory;

/**
 * Where SlackKit keeps the outcome of the calls that used each credential (1.14, Q-CH-9): last success, last failure
 * (category, status class, code) and the revocation Slack reported. Never a secret.
 *
 * Implementations MUST write an outcome change (success after a failure, a failure after a success, another failure
 * category or code) at once, MUST write the same outcome at most once a minute per credential, MUST NOT run a locking
 * read before an insert, MUST make {@see self::markRevoked()} return true for exactly one caller per transition, and
 * MUST NOT write inside (or abort) a transaction the host opened. Stateless: every call reads or writes the store.
 */
interface CredentialHealthStoreInterface
{
    /** Seconds during which the same outcome of one credential is not written again. */
    public const THROTTLE_SECONDS = 60;

    /**
     * Records a call that proved the credential works; clears a recorded revocation older than the call's start (a
     * new token works again), never one recorded while the call was in flight.
     *
     * @param DateTimeImmutable|null $startedAt when the call started (null: $at)
     */
    public function recordSuccess(string $key, DateTimeImmutable $at, ?DateTimeImmutable $startedAt = null): void;

    /**
     * Records a call that failed because of the credential (or transport).
     *
     * @param string|null $statusClass `2xx`, `4xx`, `5xx`, `none` (no answer), or null when not HTTP
     * @param string|null $code Slack machine code (allow-listed by the caller)
     */
    public function recordFailure(string $key, FailureCategory $category, ?string $statusClass, ?string $code, DateTimeImmutable $at): void;

    /**
     * Records that Slack revoked the credential. True only for the caller whose write made the transition (the
     * credential was not already revoked, or had no outcome yet); false when it already was.
     */
    public function markRevoked(string $key, string $code, DateTimeImmutable $at): bool;

    /**
     * Every stored row, in one query.
     *
     * @return iterable<CredentialHealthRow>
     */
    public function rows(): iterable;
}
