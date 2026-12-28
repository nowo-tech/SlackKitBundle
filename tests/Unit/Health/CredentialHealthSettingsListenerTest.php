<?php

declare(strict_types=1);

namespace Nowo\SlackKitBundle\Tests\Unit\Health;

use Nowo\InstanceSettingsBundle\Event\SettingsChangedEvent;
use Nowo\SlackKitBundle\Health\CredentialHealthSettingsListener;
use Nowo\SlackKitBundle\Health\NullCredentialHealthStore;
use Nowo\SlackKitBundle\Tests\Support\RecordingHealthStore;
use Nowo\SlackKitBundle\Tests\Support\RecordingLogger;
use PHPUnit\Framework\TestCase;
use RuntimeException;

use function json_encode;

/**
 * 1.14.1 (audit ZRB-v-L3): saving new app credentials forgets the client secret outcome.
 */
final class CredentialHealthSettingsListenerTest extends TestCase
{
    public function testNewAppCredentialsForgetTheClientSecretOutcome(): void
    {
        $store    = new RecordingHealthStore();
        $listener = new CredentialHealthSettingsListener($store, 'slack', 'default');

        $listener(new SettingsChangedEvent('slack', ['client_secret'], ['client_secret']));
        $listener(new SettingsChangedEvent('slack', ['app_id', 'client_id']));

        self::assertSame([['forget', 'slack.client_secret.default'], ['forget', 'slack.client_secret.default']], $store->calls);
    }

    public function testOtherSectionsOrFieldsAndStoresThatCannotForgetAreIgnored(): void
    {
        $store    = new RecordingHealthStore();
        $listener = new CredentialHealthSettingsListener($store, 'slack', 'default');
        $listener(new SettingsChangedEvent('mail', ['client_secret']));
        $listener(new SettingsChangedEvent('slack', ['bot_token', 'signing_secret']));
        self::assertSame([], $store->calls);

        (new CredentialHealthSettingsListener(new NullCredentialHealthStore(), 'slack', 'default'))(new SettingsChangedEvent('slack', ['client_secret']));
        $this->addToAssertionCount(1);
    }

    public function testAStoreFailureIsLoggedWithItsClassOnly(): void
    {
        $store           = new RecordingHealthStore();
        $store->failWith = new RuntimeException('SQLSTATE password=hunter2');
        $logger          = new RecordingLogger();
        (new CredentialHealthSettingsListener($store, 'slack', 'default', $logger))(new SettingsChangedEvent('slack', ['client_id']));

        $logged = (string) json_encode($logger->records);
        self::assertSame(['Slack client secret health outcome could not be cleared after the app credentials changed ({exception_class}).'], $logger->messages());
        self::assertStringContainsString(RuntimeException::class, $logged);
        self::assertStringNotContainsString('hunter2', $logged);
    }
}
