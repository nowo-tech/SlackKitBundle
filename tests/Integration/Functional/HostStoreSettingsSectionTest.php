<?php

declare(strict_types=1);

namespace Nowo\SlackKitBundle\Tests\Integration\Functional;

use Nowo\SlackKitBundle\Credentials\SlackInstallationKey;
use Nowo\SlackKitBundle\Credentials\SlackInstallationStoreInterface;
use Nowo\SlackKitBundle\Id\SlackTeamId;
use Nowo\SlackKitBundle\Ingress\EventsHandler;
use Nowo\SlackKitBundle\Settings\SlackSettingsSectionInstallation;
use Nowo\SlackKitBundle\Tests\Integration\Kernel\KernelTestCase;
use Nowo\SlackKitBundle\Tests\Integration\Kernel\SlackKitTestKernel;
use Nowo\SlackKitBundle\Tests\Support\Fake;
use Nowo\SlackKitBundle\Tests\Support\RecordingLogger;
use Nowo\SlackKitBundle\Tests\Support\SectionBackedHostStore;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

use function json_encode;

/**
 * `credentials.settings_section: true` (1.8, spec 237 T001): a host installation store keeps the InstanceSettings
 * Slack section and *Test connection* as its default installation, end to end, against the fake Slack API.
 */
final class HostStoreSettingsSectionTest extends KernelTestCase
{
    private const PAGE = '/admin/settings/sections/slack';
    private const TEST = '/slack-kit/settings/test-connection';

    public function testSectionAndTestConnectionReadTheDefaultInstallationThroughTheHostStore(): void
    {
        $kernel = $this->hostKernel();
        $client = $this->client($kernel);

        $client->request('GET', self::PAGE);
        self::assertSame(200, $client->getResponse()->getStatusCode());
        $html = (string) $client->getResponse()->getContent();
        self::assertStringContainsString('Bot token', $html);
        self::assertStringContainsString('Slack is not configured', $html);
        self::assertStringNotContainsString(self::TEST, $html);

        $this->settings($kernel)->save('slack', ['bot_token' => Fake::TOKEN, 'signing_secret' => Fake::SIGNING_SECRET]);
        $crawler = $client->request('GET', self::PAGE);
        $html    = (string) $client->getResponse()->getContent();
        self::assertStringContainsString('Uninstalling the app or revoking its token in Slack does not clear them', $html);
        self::assertStringNotContainsString(Fake::TOKEN, $html);
        self::assertStringNotContainsString(Fake::SIGNING_SECRET, $html);
        $client->submit($crawler->filter('form[action="' . self::TEST . '"]')->form());

        self::assertSame(303, $client->getResponse()->getStatusCode());
        $client->followRedirect();
        $html = (string) $client->getResponse()->getContent();
        self::assertStringContainsString('Connected to Fake team (' . Fake::TEAM . ') as fakebot.', $html);
        self::assertStringNotContainsString(Fake::TOKEN, $html);
        self::assertSame(Fake::TEAM, $this->settings($kernel)->getString('slack.team_id'), 'saved through the host store into the section');
        self::assertSame('Fake team', $this->settings($kernel)->getString('slack.team_name'));
        self::assertSame('Fake team', $this->hostStore($kernel)->find(SlackInstallationKey::default())?->teamName, 'teamName read through the host store');
        self::assertSame(['auth.test'], $this->fakeSlack($kernel)->methods());
        self::assertSame([], $this->hostStore($kernel)->rows->rows, 'nothing written to the host storage');
    }

    public function testAccessCsrfAndMethodGuards(): void
    {
        $kernel = $this->hostKernel();
        $this->settings($kernel)->save('slack', ['bot_token' => Fake::TOKEN, 'signing_secret' => Fake::SIGNING_SECRET, 'team_id' => Fake::TEAM]);

        $client = $this->client($kernel);
        $client->request('POST', self::TEST, ['csrf_only' => ['_token' => 'forged']]);
        self::assertSame(403, $client->getResponse()->getStatusCode());
        $client->request('GET', self::TEST);
        self::assertSame(405, $client->getResponse()->getStatusCode());

        $viewer = $this->client($this->hostKernel(), 'viewer');
        $viewer->request('POST', self::TEST, ['csrf_only' => ['_token' => 'x']]);
        self::assertSame(403, $viewer->getResponse()->getStatusCode());
        $viewer->request('GET', self::PAGE);
        self::assertSame(403, $viewer->getResponse()->getStatusCode());
        self::assertSame([], $this->fakeSlack($kernel)->methods());
    }

    public function testUninstallOfTheDefaultInstallationNeverClearsTheSection(): void
    {
        $kernel = $this->hostKernel();
        $this->settings($kernel)->save('slack', ['bot_token' => Fake::TOKEN, 'signing_secret' => Fake::SIGNING_SECRET, 'team_id' => Fake::TEAM]);
        $handler = $this->container($kernel)->get(EventsHandler::class);
        self::assertInstanceOf(EventsHandler::class, $handler);

        $handler->handle('default', ['team_id' => Fake::TEAM, 'event_id' => 'Ev0001', 'event_time' => Fake::NOW, 'event' => ['type' => 'app_uninstalled']]);
        $handler->handle('default', ['team_id' => Fake::TEAM, 'event_id' => 'Ev0002', 'event_time' => Fake::NOW, 'event' => ['type' => 'tokens_revoked', 'tokens' => ['bot' => [Fake::USER]]]]);

        self::assertTrue($this->settings($kernel)->hasSecret('slack.bot_token'), 'the bot token stays until an administrator removes it');
        self::assertTrue($this->settings($kernel)->hasSecret('slack.signing_secret'));
        $store = $this->container($kernel)->get(SlackInstallationStoreInterface::class);
        self::assertInstanceOf(SlackInstallationStoreInterface::class, $store);
        self::assertNotNull($store->find(new SlackInstallationKey('default', SlackTeamId::fromString(Fake::TEAM))));

        $logger = $this->container($kernel)->get('logger');
        self::assertInstanceOf(RecordingLogger::class, $logger);
        self::assertContains('Slack revoked the default installation; the Slack settings section keeps its credentials until an administrator removes the bot token.', $logger->messages());
        self::assertStringNotContainsString(Fake::TOKEN, (string) json_encode($logger->records));
    }

    private function hostKernel(): SlackKitTestKernel
    {
        return $this->bootKernel(
            ['credentials' => ['store' => 'test.section_store', 'settings_section' => true], 'ingress' => ['events_enabled' => true]],
            build: static function (ContainerBuilder $container): void {
                $container->register('test.section_store', SectionBackedHostStore::class)
                    ->setArguments([new Reference(SlackSettingsSectionInstallation::class)])
                    ->setPublic(true);
            },
        );
    }

    private function hostStore(SlackKitTestKernel $kernel): SectionBackedHostStore
    {
        $store = $this->container($kernel)->get('test.section_store');
        self::assertInstanceOf(SectionBackedHostStore::class, $store);

        return $store;
    }
}
