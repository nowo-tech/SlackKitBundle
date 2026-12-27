<?php

declare(strict_types=1);

namespace Nowo\SlackKitBundle\Health;

use DateTimeImmutable;
use Nowo\CredentialHealthContract\FailureCategory;

/**
 * The outcome store used when no DBAL connection is available (1.14): records nothing, so the reports carry the
 * configuration state only (source and status, no outcome dates).
 */
final readonly class NullCredentialHealthStore implements CredentialHealthStoreInterface
{
    /**
     * Records nothing.
     */
    public function recordSuccess(string $key, DateTimeImmutable $at, ?DateTimeImmutable $startedAt = null): void
    {
    }

    /**
     * Records nothing.
     */
    public function recordFailure(string $key, FailureCategory $category, ?string $statusClass, ?string $code, DateTimeImmutable $at): void
    {
    }

    /**
     * Never a transition.
     */
    public function markRevoked(string $key, string $code, DateTimeImmutable $at): bool
    {
        return false;
    }

    /**
     * No rows.
     */
    public function rows(): iterable
    {
        return [];
    }
}
