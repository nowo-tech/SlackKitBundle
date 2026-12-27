<?php

declare(strict_types=1);

namespace Nowo\SlackKitBundle\Tests\Unit\Health;

use DateTimeImmutable;
use Nowo\CredentialHealthContract\FailureCategory;
use Nowo\SlackKitBundle\Health\CredentialHealthKeys;
use Nowo\SlackKitBundle\Health\NullCredentialHealthStore;
use PHPUnit\Framework\TestCase;

final class NullCredentialHealthStoreTest extends TestCase
{
    public function testItRecordsNothingAndNeverReportsATransition(): void
    {
        $store = new NullCredentialHealthStore();
        $at    = new DateTimeImmutable('@1');
        $store->recordSuccess('slack.bot_token.default', $at);
        $store->recordFailure('slack.bot_token.default', FailureCategory::Revoked, '2xx', 'token_revoked', $at);

        self::assertFalse($store->markRevoked('slack.bot_token.default', 'token_revoked', $at));
        self::assertSame([], $store->rows());
    }

    public function testKeys(): void
    {
        self::assertSame('slack.bot_token.default', CredentialHealthKeys::botToken('default'));
        self::assertSame('slack.client_secret.other', CredentialHealthKeys::clientSecret('other'));
    }
}
