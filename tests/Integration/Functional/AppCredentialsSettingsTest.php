<?php

declare(strict_types=1);

namespace Nowo\SlackKitBundle\Tests\Integration\Functional;

use Nowo\InstanceSettingsBundle\Event\SettingsChangedEvent;
use Nowo\SlackKitBundle\Credentials\SlackInstallationKey;
use Nowo\SlackKitBundle\Id\SlackTeamId;
use Nowo\SlackKitBundle\Settings\SlackAppConfig;
use Nowo\SlackKitBundle\Settings\SlackAppConfigProviderInterface;
use Nowo\SlackKitBundle\Settings\SlackSettingsSectionInstallation;
use Nowo\SlackKitBundle\Tests\Integration\Kernel\KernelTestCase;
use Nowo\SlackKitBundle\Tests\Integration\Kernel\SlackKitTestKernel;
use Nowo\SlackKitBundle\Tests\Support\Fake;
use Nowo\SlackKitBundle\Tests\Support\RecordingLogger;
use Nowo\SlackKitBundle\Tests\Support\SectionBackedHostStore;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\DomCrawler\Field\InputFormField;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

use function base64_encode;
use function is_string;
use function json_encode;
use function parse_str;
use function parse_url;
use function str_contains;

use const PHP_URL_QUERY;

/**
 * 1.13 (owner decision 2026-12-27): the default app's `app_id`, `client_id` and `client_secret` are edited in the
 * Slack settings section (client secret encrypted and write-only) and resolve `db_then_env` as a unit, end to end:
 * source notice, audit change set, "Add to Slack" with the stored client in the same kernel (no restart), and the
 * environment again once the three are removed.
 */
final class AppCredentialsSettingsTest extends KernelTestCase
{
    private const PAGE = '/admin/settings/sections/slack';

    private const DB_APP_ID        = 'A0DBDBDB01';
    private const DB_CLIENT_ID     = '3333333333.4444444444';
    private const DB_CLIENT_SECRET = 'dbclientsecretnotreal00000000000';

    private const CONFIG = [
        'apps'          => ['default' => ['app_id' => Fake::APP_ID, 'client_id' => Fake::CLIENT_ID, 'client_secret' => '%env(SLACK_KIT_TEST_CLIENT_SECRET)%']],
        'credentials'   => ['store' => 'test.section_store', 'settings_section' => true],
        'installations' => ['binding_store' => 'test.host_bindings', 'oauth' => ['enabled' => true, 'authorizer' => 'test.install_authorizer', 'account_resolver' => 'test.accounts', 'return_route' => 'test_integrations']],
    ];

    public function testCredentialsSavedInTheSectionReplaceTheEnvironmentWithoutARestart(): void
    {
        $kernel   = $this->kernel();
        $client   = $this->client($kernel);
        $provider = $this->provider($kernel);
        self::assertSame(SlackAppConfig::SOURCE_ENV, $provider->source(), 'nothing stored: the environment');

        $html = $this->page($client);
        self::assertStringContainsString('Slack app id', $html);
        self::assertStringContainsString('Client secret', $html);
        self::assertStringContainsString('Slack app credentials: taken from the environment', $html);
        self::assertStringNotContainsString(Fake::CLIENT_SECRET, $html, 'the environment secret is never shown');

        // "Add to Slack" with the environment client.
        self::assertSame(Fake::CLIENT_ID, $this->start($client)['client_id']);

        // An administrator saves the three values in the section (the audit change set never carries the secret).
        $audit = $this->recordChanges($kernel);
        $this->save($client, ['app_id' => self::DB_APP_ID, 'client_id' => self::DB_CLIENT_ID, 'client_secret' => self::DB_CLIENT_SECRET]);
        self::assertCount(1, $audit->events);
        $event = $audit->events[0];
        self::assertSame('slack', $event->section);
        self::assertSame(SettingsChangedEvent::ORIGIN_FORM, $event->origin);
        self::assertSame(['from' => null, 'to' => self::DB_APP_ID], $event->changes['app_id'] ?? null);
        self::assertSame(['from' => null, 'to' => self::DB_CLIENT_ID], $event->changes['client_id'] ?? null);
        self::assertSame(['changed' => true], $event->changes['client_secret'] ?? null, 'the secret only as changed');
        self::assertContains('client_secret', $event->secretFields);
        self::assertStringNotContainsString(self::DB_CLIENT_SECRET, (string) json_encode([$event->section, $event->changedFields, $event->secretFields, $event->changes, $event->fileChanges]));
        self::assertTrue($this->settings($kernel)->hasSecret('slack.client_secret'), 'stored encrypted');

        // The page shows the source, never the value, and offers no reveal.
        $html = $this->page($client);
        self::assertStringContainsString('Slack app credentials: taken from this section.', $html);
        self::assertStringContainsString(self::DB_CLIENT_ID, $html, 'the client id is a plain field');
        self::assertStringNotContainsString(self::DB_CLIENT_SECRET, $html, 'write-only');
        self::assertStringNotContainsString('data-nowo-reveal-field="client_secret"', $html);
        self::assertSame(SlackAppConfig::SOURCE_DB, $provider->source());

        // Same kernel, same services: "Add to Slack" now runs with the stored client.
        $query = $this->start($client);
        self::assertSame(self::DB_CLIENT_ID, $query['client_id']);
        $this->fakeSlack($kernel)->oauth = $this->grant(Fake::APP_ID);
        $client->request('GET', '/slack-kit/install/callback', ['code' => 'fake-code-1', 'state' => $query['state']]);
        $client->followRedirect();
        self::assertStringContainsString('Slack returned an installation of another Slack app.', (string) $client->getResponse()->getContent(), 'the grant must be for the stored app id');
        self::assertSame('Authorization: Basic ' . base64_encode(self::DB_CLIENT_ID . ':' . self::DB_CLIENT_SECRET), $this->fakeSlack($kernel)->calls[0]['auth'], 'exchanged with the stored client');

        $query                           = $this->start($client);
        $this->fakeSlack($kernel)->oauth = $this->grant(self::DB_APP_ID);
        $client->request('GET', '/slack-kit/install/callback', ['code' => 'fake-code-2', 'state' => $query['state']]);
        $client->followRedirect();
        self::assertStringContainsString('Slack is installed in Fake team two.', (string) $client->getResponse()->getContent());
        self::assertSame(self::DB_APP_ID, $this->sectionStore($kernel)->find(new SlackInstallationKey('default', SlackTeamId::fromString(Fake::OTHER_TEAM)))?->appId);

        $logs = (string) json_encode($this->logger($kernel)->records);
        self::assertStringNotContainsString(self::DB_CLIENT_SECRET, $logs);
        self::assertStringNotContainsString(Fake::CLIENT_SECRET, $logs);
    }

    public function testAPartialSetIsNotConfiguredAndRemovingAllThreeReturnsToTheEnvironment(): void
    {
        $kernel = $this->kernel();
        $client = $this->client($kernel);
        $this->settings($kernel)->save('slack', ['client_id' => self::DB_CLIENT_ID]);

        $html = $this->page($client);
        self::assertStringContainsString('Slack app credentials: incomplete in this section.', $html);
        self::assertFalse($this->provider($kernel)->isOAuthReady());
        self::assertNull($this->provider($kernel)->clientId(), 'never the environment client id');
        self::assertCount(0, $client->request('GET', '/test/integrations')->filter('form'), 'no "Add to Slack" while incomplete');
        $client->request('POST', '/slack-kit/install/default/organization/org-1');
        self::assertSame(404, $client->getResponse()->getStatusCode());

        $this->settings($kernel)->save('slack', ['app_id' => self::DB_APP_ID, 'client_secret' => self::DB_CLIENT_SECRET]);
        self::assertTrue($this->provider($kernel)->isOAuthReady());
        self::assertSame(self::DB_CLIENT_SECRET, $this->provider($kernel)->clientSecret()?->reveal());

        $this->settings($kernel)->save('slack', ['app_id' => null, 'client_id' => null, 'client_secret' => null]);
        self::assertSame(SlackAppConfig::SOURCE_ENV, $this->provider($kernel)->source());
        self::assertSame(Fake::CLIENT_ID, $this->start($client)['client_id'], 'the environment again');
    }

    public function testTheProviderIsAPublicServiceAndTheSectionOnlyEchoesPlainValues(): void
    {
        $kernel = $this->kernel();
        self::assertSame(SlackAppConfig::SOURCE_ENV, $this->provider($kernel)->current()->source);
        $this->settings($kernel)->save('slack', ['app_id' => self::DB_APP_ID, 'client_id' => self::DB_CLIENT_ID, 'client_secret' => self::DB_CLIENT_SECRET]);
        $section = $this->settings($kernel)->getSection('slack');
        self::assertStringNotContainsString(self::DB_CLIENT_SECRET, (string) json_encode($section), 'getSection never returns the secret');
    }

    private function kernel(): SlackKitTestKernel
    {
        return $this->bootKernel(self::CONFIG, build: static function (ContainerBuilder $container): void {
            $container->register('test.section_store', SectionBackedHostStore::class)
                ->setArguments([new Reference(SlackSettingsSectionInstallation::class)])
                ->setPublic(true);
        });
    }

    private function page(KernelBrowser $client): string
    {
        $client->request('GET', self::PAGE);
        self::assertSame(200, $client->getResponse()->getStatusCode());

        return (string) $client->getResponse()->getContent();
    }

    /**
     * Submits the section form with the given values (a secret field is typed into its input).
     *
     * @param array<string, string> $values
     */
    private function save(KernelBrowser $client, array $values): void
    {
        $crawler = $client->request('GET', self::PAGE);
        $form    = $crawler->filter('form')->reduce(static fn ($node): bool => $node->filter('input[name$="[app_id]"]')->count() > 0)->form();
        foreach ($form->all() as $name => $field) {
            foreach ($values as $key => $value) {
                if ($field instanceof InputFormField && str_contains($name, '[' . $key . ']')) {
                    $field->setValue($value);
                }
            }
        }
        $client->submit($form);
        self::assertLessThan(400, $client->getResponse()->getStatusCode(), (string) $client->getResponse()->getContent());
    }

    /**
     * @return object{events: list<SettingsChangedEvent>}
     */
    private function recordChanges(SlackKitTestKernel $kernel): object
    {
        $recorder = new class {
            /** @var list<SettingsChangedEvent> */
            public array $events = [];
        };
        $dispatcher = $this->container($kernel)->get('event_dispatcher');
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);
        $dispatcher->addListener(SettingsChangedEvent::class, static function (SettingsChangedEvent $e) use ($recorder): void {
            $recorder->events[] = $e;
        });

        return $recorder;
    }

    /**
     * @return array<string, string>
     */
    private function start(KernelBrowser $client): array
    {
        $crawler = $client->request('GET', '/test/integrations');
        $client->submit($crawler->filter('form')->form());
        $location = (string) $client->getResponse()->headers->get('Location');
        self::assertStringStartsWith('https://slack.com/oauth/v2/authorize?', $location);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $parsed);
        $query = [];
        foreach ($parsed as $name => $value) {
            $query[(string) $name] = is_string($value) ? $value : '';
        }

        return $query;
    }

    /**
     * @return array<string, mixed>
     */
    private function grant(string $appId): array
    {
        return [
            'access_token'          => Fake::OTHER_TOKEN,
            'token_type'            => 'bot',
            'scope'                 => 'chat:write,channels:read,groups:read,users:read',
            'bot_user_id'           => 'U0000000B',
            'app_id'                => $appId,
            'team'                  => ['id' => Fake::OTHER_TEAM, 'name' => 'Fake team two'],
            'enterprise'            => null,
            'authed_user'           => ['id' => Fake::USER],
            'is_enterprise_install' => false,
        ];
    }

    private function provider(SlackKitTestKernel $kernel): SlackAppConfigProviderInterface
    {
        $provider = $this->container($kernel)->get(SlackAppConfigProviderInterface::class);
        self::assertInstanceOf(SlackAppConfigProviderInterface::class, $provider);

        return $provider;
    }

    private function sectionStore(SlackKitTestKernel $kernel): SectionBackedHostStore
    {
        $store = $this->container($kernel)->get('test.section_store');
        self::assertInstanceOf(SectionBackedHostStore::class, $store);

        return $store;
    }

    private function logger(SlackKitTestKernel $kernel): RecordingLogger
    {
        $logger = $this->container($kernel)->get('logger');
        self::assertInstanceOf(RecordingLogger::class, $logger);

        return $logger;
    }
}
