<?php

declare(strict_types=1);

namespace Nowo\SlackKitBundle\Tests\Integration\Functional;

use Nowo\CredentialHealthContract\CredentialHealthReport;
use Nowo\CredentialHealthContract\CredentialRevokedEvent;
use Nowo\CredentialHealthContract\CredentialSource;
use Nowo\CredentialHealthContract\CredentialStatus;
use Nowo\SlackKitBundle\Api\SlackApiClientInterface;
use Nowo\SlackKitBundle\Api\SlackAuthException;
use Nowo\SlackKitBundle\Credentials\SlackInstallationKey;
use Nowo\SlackKitBundle\Health\CredentialHealthStoreInterface;
use Nowo\SlackKitBundle\Health\DbalCredentialHealthStore;
use Nowo\SlackKitBundle\Health\SlackCredentialHealthReporter;
use Nowo\SlackKitBundle\Tests\Integration\Kernel\KernelTestCase;
use Nowo\SlackKitBundle\Tests\Support\Fake;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * 1.14 in a booted kernel (Doctrine DBAL on SQLite, the ORM schema tool creates the table through the schema
 * listener): a Web API call records its outcome, the reporter shows it, a revocation dispatches the contract event
 * once, and one kernel kept alive (worker mode, no reset) always reports the current state.
 */
final class CredentialHealthKernelTest extends KernelTestCase
{
    public function testCallsFeedTheReportAndARevocationDispatchesOnceInOneLongLivedKernel(): void
    {
        $kernel    = $this->bootKernel();
        $container = $this->container($kernel);
        self::assertInstanceOf(DbalCredentialHealthStore::class, $container->get(CredentialHealthStoreInterface::class));
        $this->settings($kernel)->save('slack', ['bot_token' => Fake::TOKEN, 'signing_secret' => Fake::SIGNING_SECRET]);

        $reporter = $container->get(SlackCredentialHealthReporter::class);
        self::assertInstanceOf(SlackCredentialHealthReporter::class, $reporter);
        $token = $this->botToken($reporter);
        self::assertSame([CredentialSource::Db, CredentialStatus::Unknown, null], [$token->source, $token->status, $token->lastSuccessAt], 'stored, never used');
        self::assertSame(['nowo_instance_settings_section', ['section' => 'slack']], [$token->manageRoute, $token->manageRouteParameters]);

        $api = $container->get(SlackApiClientInterface::class);
        self::assertInstanceOf(SlackApiClientInterface::class, $api);
        $api->authTest(SlackInstallationKey::default());
        $token = $this->botToken($reporter);
        self::assertSame(CredentialStatus::Ok, $token->status);
        self::assertNotNull($token->lastSuccessAt);

        $revoked = [];
        $events  = $container->get('event_dispatcher');
        self::assertInstanceOf(EventDispatcherInterface::class, $events);
        $events->addListener(CredentialRevokedEvent::class, static function (CredentialRevokedEvent $event) use (&$revoked): void {
            $revoked[] = $event;
        });
        $this->fakeSlack($kernel)->failWith = 'token_revoked';
        foreach ([1, 2, 3] as $attempt) {
            try {
                $api->authTest(SlackInstallationKey::default());
                self::fail('A revoked token must fail.');
            } catch (SlackAuthException) {
            }
        }

        self::assertCount(1, $revoked, 'once per transition');
        self::assertSame(['slack-kit', 'slack.bot_token.default', null], [$revoked[0]->kit, $revoked[0]->key, $revoked[0]->tenantKey]);
        $token = $this->botToken($reporter);
        self::assertSame([CredentialStatus::Revoked, 'token_revoked'], [$token->status, $token->lastFailureCode]);
    }

    private function botToken(SlackCredentialHealthReporter $reporter): CredentialHealthReport
    {
        foreach ($reporter->report() as $report) {
            if ($report->key === 'slack.bot_token.default') {
                return $report;
            }
        }
        self::fail('No bot token report.');
    }
}
