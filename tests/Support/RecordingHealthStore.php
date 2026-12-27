<?php

declare(strict_types=1);

namespace Nowo\SlackKitBundle\Tests\Support;

use DateTimeImmutable;
use Nowo\CredentialHealthContract\FailureCategory;
use Nowo\SlackKitBundle\Health\CredentialHealthRow;
use Nowo\SlackKitBundle\Health\CredentialHealthStoreInterface;
use Nowo\SlackKitBundle\Health\ForgettableCredentialHealthStoreInterface;
use Throwable;

/**
 * Outcome store that records the calls, returns preset rows and can fail.
 */
final class RecordingHealthStore implements CredentialHealthStoreInterface, ForgettableCredentialHealthStoreInterface
{
    /** @var list<array{0: string, 1: string, 2?: string|null, 3?: string|null, 4?: string|null}> */
    public array $calls = [];

    /** @var list<CredentialHealthRow> */
    public array $rows = [];

    public bool $revokes = true;

    public ?Throwable $failWith = null;

    public int $reads = 0;

    public ?DateTimeImmutable $startedAt = null;

    public function recordSuccess(string $key, DateTimeImmutable $at, ?DateTimeImmutable $startedAt = null): void
    {
        $this->fail();
        $this->calls[]   = ['success', $key];
        $this->startedAt = $startedAt;
    }

    public function recordFailure(string $key, FailureCategory $category, ?string $statusClass, ?string $code, DateTimeImmutable $at): void
    {
        $this->fail();
        $this->calls[] = ['failure', $key, $category->value, $statusClass, $code];
    }

    public function markRevoked(string $key, string $code, DateTimeImmutable $at): bool
    {
        $this->fail();
        $this->calls[] = ['revoke', $key, $code];

        return $this->revokes;
    }

    public function forget(string $key): void
    {
        $this->fail();
        $this->calls[] = ['forget', $key];
    }

    public function rows(): iterable
    {
        ++$this->reads;

        yield from $this->rows;
    }

    private function fail(): void
    {
        if ($this->failWith instanceof Throwable) {
            throw $this->failWith;
        }
    }
}
