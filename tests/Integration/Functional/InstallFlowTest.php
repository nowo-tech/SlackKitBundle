<?php

declare(strict_types=1);

namespace Nowo\SlackKitBundle\Tests\Integration\Functional;

use DateTimeImmutable;
use Nowo\CredentialHealthContract\CredentialHealthReport;
use Nowo\CredentialHealthContract\CredentialStatus;
use Nowo\CredentialHealthContract\FailureCategory;
use Nowo\SlackKitBundle\Credentials\SlackInstallationKey;
use Nowo\SlackKitBundle\Event\SlackInstallationCompletedEvent;
use Nowo\SlackKitBundle\Health\SlackCredentialHealthReporter;
use Nowo\SlackKitBundle\Id\SlackTeamId;
use Nowo\SlackKitBundle\Settings\SlackSettingsSectionInstallation;
use Nowo\SlackKitBundle\Tests\Integration\Kernel\KernelTestCase;
use Nowo\SlackKitBundle\Tests\Integration\Kernel\SlackKitTestKernel;
use Nowo\SlackKitBundle\Tests\Support\Fake;
use Nowo\SlackKitBundle\Tests\Support\FakeInstallAuthorizer;
use Nowo\SlackKitBundle\Tests\Support\HostBindingStore;
use Nowo\SlackKitBundle\Tests\Support\HostInstallationStore;
use Nowo\SlackKitBundle\Tests\Support\RecordingLogger;
use Nowo\SlackKitBundle\Tests\Support\SectionBackedHostStore;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Twig\Environment;

use function array_filter;
use function base64_encode;
use function htmlspecialchars;
use function is_string;
use function parse_str;
use function parse_url;
use function str_starts_with;

use const ENT_QUOTES;
use const PHP_URL_QUERY;

/**
 * Spec 237 FR-003 "Add to Slack" in a DDD host (its own installation and binding stores): state bound to the session
 * and the account, single use, host authoriser at both ends, grant checks, re-install, nothing secret in logs.
 */
final class InstallFlowTest extends KernelTestCase
{
    private const CONFIG = [
        'apps'          => ['default' => ['app_id' => Fake::APP_ID, 'client_id' => Fake::CLIENT_ID, 'client_secret' => '%env(SLACK_KIT_TEST_CLIENT_SECRET)%']],
        'credentials'   => ['store' => 'test.host_store'],
        'installations' => ['binding_store' => 'test.host_bindings', 'oauth' => ['enabled' => true, 'authorizer' => 'test.install_authorizer', 'account_resolver' => 'test.accounts', 'optional_scopes' => ['users:read.email'], 'return_route' => 'test_integrations']],
    ];

    public function testAddToSlackInstallsBindsAndReinstalls(): void
    {
        $kernel   = $this->bootKernel(self::CONFIG);
        $client   = $this->client($kernel);
        $recorder = new class {
            /** @var list<SlackInstallationCompletedEvent> */
            public array $events = [];
        };
        $this->dispatcher($kernel)->addListener(SlackInstallationCompletedEvent::class, static function (SlackInstallationCompletedEvent $e) use ($recorder): void {
            $recorder->events[] = $e;
        });

        $crawler = $client->request('GET', '/test/integrations');
        self::assertSame('http://localhost/slack-kit/install/callback', $crawler->filter('[data-testid="redirect"]')->text());
        $query = $this->start($client);
        self::assertSame(Fake::CLIENT_ID, $query['client_id']);
        self::assertSame('chat:write,channels:read,groups:read,users:read,users:read.email', $query['scope']);
        self::assertSame('http://localhost/slack-kit/install/callback', $query['redirect_uri']);

        $this->fakeSlack($kernel)->oauth = $this->grant();
        $client->request('GET', '/slack-kit/install/callback', ['code' => 'fake-code-1', 'state' => $query['state']]);
        self::assertSame('/test/integrations', $client->getResponse()->headers->get('Location'));
        $client->followRedirect();
        self::assertStringContainsString('Slack is installed in Fake team two.', (string) $client->getResponse()->getContent());

        $exchange = $this->fakeSlack($kernel)->calls[0];
        self::assertSame('https://slack.com/api/oauth.v2.access', $exchange['url']);
        self::assertSame('Authorization: Basic ' . base64_encode(Fake::CLIENT_ID . ':' . Fake::CLIENT_SECRET), $exchange['auth']);
        parse_str($exchange['body'], $sent);
        self::assertSame(['code' => 'fake-code-1', 'redirect_uri' => 'http://localhost/slack-kit/install/callback'], $sent);

        $key          = new SlackInstallationKey('default', SlackTeamId::fromString(Fake::OTHER_TEAM));
        $installation = $this->hostStore($kernel)->find($key);
        self::assertSame(Fake::OTHER_TOKEN, $installation?->botToken->reveal());
        self::assertSame(Fake::APP_ID, $installation->appId);
        self::assertSame('Fake team two', $installation->teamName);
        self::assertSame(['chat:write', 'channels:read', 'groups:read', 'users:read', 'users:read.email'], $installation->scopes);
        self::assertTrue($installation->allowEmailLookup);
        self::assertSame('U0000000B', $installation->botUserId);
        self::assertSame(Fake::USER, $installation->installerUserId?->value);
        self::assertNotNull($installation->installedAt);
        self::assertNull($installation->signingSecret);
        self::assertCount(1, $this->hostBindings($kernel)->bindingsOf($key));
        self::assertSame('admin', $this->hostBindings($kernel)->bindingsOf($key)[0]->boundByAccountId);
        self::assertCount(1, $recorder->events);
        self::assertFalse($recorder->events[0]->reinstalled);
        self::assertSame('organization:org-1', $recorder->events[0]->scope->key());
        self::assertSame('admin', $recorder->events[0]->accountId);

        // The same state cannot be used twice.
        $client->request('GET', '/slack-kit/install/callback', ['code' => 'fake-code-1', 'state' => $query['state']]);
        $client->followRedirect();
        self::assertStringContainsString('invalid or expired', (string) $client->getResponse()->getContent());

        // Re-installing the same workspace for the same scope updates the token and keeps one binding.
        $query                           = $this->start($client);
        $this->fakeSlack($kernel)->oauth = ['access_token' => 'xoxb-test-not-a-real-token-three'] + $this->grant();
        $client->request('GET', '/slack-kit/install/callback', ['code' => 'fake-code-2', 'state' => $query['state']]);
        self::assertSame('xoxb-test-not-a-real-token-three', $this->hostStore($kernel)->find($key)?->botToken->reveal());
        self::assertCount(1, $this->hostBindings($kernel)->bindingsOf($key));
        self::assertCount(2, $recorder->events);
        self::assertTrue($recorder->events[1]->reinstalled);

        // The bundle's own log lines (the framework's router logs the request URI of every request, query included).
        $logs = (string) json_encode(array_filter($this->logger($kernel)->records, static fn (array $r): bool => str_starts_with($r['message'], 'Slack')));
        self::assertStringContainsString('Slack app installed.', $logs);
        foreach (['fake-code', 'xoxb-test', Fake::CLIENT_SECRET, $query['state']] as $secret) {
            self::assertStringNotContainsString($secret, $logs, 'no code, token, client secret or state in logs');
        }
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>, 1: string|null, 2: string}>
     */
    public static function refusedGrants(): iterable
    {
        yield 'missing required scope' => [['scope' => 'chat:write'], null, 'Slack did not grant every permission the app needs (missing: channels:read, groups:read, users:read).'];
        yield 'another Slack app' => [['app_id' => Fake::OTHER_APP_ID], null, 'Slack returned an installation of another Slack app.'];
        yield 'org-wide install' => [['is_enterprise_install' => true, 'enterprise' => ['id' => Fake::ENTERPRISE]], null, 'Org-wide Enterprise Grid installs are not supported: install the app into one workspace.'];
        yield 'token rotation' => [['refresh_token' => Fake::REFRESH_TOKEN, 'expires_in' => 43200], null, 'turn it off in the Slack app settings and install again'];
        yield 'user token only' => [['token_type' => 'user', 'access_token' => 'xoxp-not-a-bot'], null, 'Slack did not return a usable bot installation.'];
        yield 'no workspace' => [['team' => null], null, 'Slack did not return a usable bot installation.'];
        yield 'slack refuses the code' => [[], 'invalid_code', 'invalid_code'];
    }

    /**
     * @param array<string, mixed> $override
     */
    #[DataProvider('refusedGrants')]
    public function testRefusedGrantsSaveNothing(array $override, ?string $error, string $message): void
    {
        $kernel                               = $this->bootKernel(self::CONFIG);
        $client                               = $this->client($kernel);
        $query                                = $this->start($client);
        $this->fakeSlack($kernel)->oauth      = $override + $this->grant();
        $this->fakeSlack($kernel)->oauthError = $error;

        $client->request('GET', '/slack-kit/install/callback', ['code' => 'fake-code-1', 'state' => $query['state']]);
        $client->followRedirect();

        $content = (string) $client->getResponse()->getContent();
        self::assertStringContainsString(htmlspecialchars($message, ENT_QUOTES), $content, 'one clear translated message per reason (PZ-L1)');
        foreach (['token_rotation_unsupported', 'enterprise_install', 'app_mismatch', 'missing_scope', 'invalid_grant'] as $code) {
            self::assertStringNotContainsString($code, $content, 'no raw reason code shown');
        }
        self::assertSame([], $this->hostStore($kernel)->rows);
        self::assertSame([], $this->hostBindings($kernel)->rows);
    }

    /**
     * Audit ZRB-L6: Slack refusing the client secret (`invalid_client`) shows on the client secret's credential health
     * report until an exchange succeeds.
     */
    public function testAnInvalidClientSecretShowsInTheCredentialHealthReport(): void
    {
        $kernel                          = $this->bootKernel(self::CONFIG);
        $client                          = $this->client($kernel);
        $query                           = $this->start($client);
        $this->fakeSlack($kernel)->oauth = $this->grant();
        $client->request('GET', '/slack-kit/install/callback', ['code' => 'fake-code-1', 'state' => $query['state']]);

        $secret = $this->clientSecretReport($kernel);
        self::assertSame([CredentialStatus::Warning, null], [$secret->status, $secret->lastFailureAt], 'the exchange worked (secret configured through the environment)');
        self::assertNotNull($secret->lastSuccessAt);

        $query                                = $this->start($client);
        $this->fakeSlack($kernel)->oauthError = 'invalid_client';
        $client->request('GET', '/slack-kit/install/callback', ['code' => 'fake-code-2', 'state' => $query['state']]);
        $secret = $this->clientSecretReport($kernel);
        self::assertSame([CredentialStatus::Failing, FailureCategory::Auth, 'invalid_client'], [$secret->status, $secret->lastFailureCategory, $secret->lastFailureCode]);
    }

    /**
     * Audit PZ-L2: "Add to Slack" never replaces an active own-app installation of the same workspace; a revoked one
     * may be replaced.
     */
    public function testAnOwnAppInstallationIsNeverReplaced(): void
    {
        $kernel = $this->bootKernel(self::CONFIG);
        $client = $this->client($kernel);
        $own    = Fake::installation(Fake::OTHER_TEAM, Fake::TOKEN, null, Fake::OTHER_APP_ID, Fake::OTHER_SECRET);
        $this->hostStore($kernel)->save($own);

        $query                           = $this->start($client);
        $this->fakeSlack($kernel)->oauth = $this->grant();
        $client->request('GET', '/slack-kit/install/callback', ['code' => 'fake-code-1', 'state' => $query['state']]);
        $client->followRedirect();
        self::assertStringContainsString('already connected through its own Slack app', (string) $client->getResponse()->getContent());
        $kept = $this->hostStore($kernel)->find(new SlackInstallationKey('default', SlackTeamId::fromString(Fake::OTHER_TEAM)));
        self::assertSame(Fake::OTHER_SECRET, $kept?->signingSecret?->reveal(), 'the own app is untouched');
        self::assertSame(Fake::TOKEN, $kept->botToken->reveal());
        self::assertSame([], $this->hostBindings($kernel)->rows);

        $this->hostStore($kernel)->markRevoked(new SlackInstallationKey('default', SlackTeamId::fromString(Fake::OTHER_TEAM)), new DateTimeImmutable('@1'));
        $query = $this->start($client);
        $client->request('GET', '/slack-kit/install/callback', ['code' => 'fake-code-2', 'state' => $query['state']]);
        self::assertSame(Fake::OTHER_TOKEN, $this->hostStore($kernel)->find(new SlackInstallationKey('default', SlackTeamId::fromString(Fake::OTHER_TEAM)))?->botToken->reveal());
    }

    /**
     * Audit ZHG-L1: "Add to Slack" never shadows the default installation (the settings section a host store keeps
     * with credentials.settings_section: true); once its token is removed the workspace can be installed.
     */
    public function testTheDefaultInstallationIsNeverShadowed(): void
    {
        $config                = self::CONFIG;
        $config['credentials'] = ['store' => 'test.section_store', 'settings_section' => true];
        $kernel                = $this->bootKernel($config, build: static function (ContainerBuilder $container): void {
            $container->register('test.section_store', SectionBackedHostStore::class)
                ->setArguments([new Reference(SlackSettingsSectionInstallation::class)])
                ->setPublic(true);
        });
        $this->settings($kernel)->save('slack', ['bot_token' => Fake::TOKEN, 'signing_secret' => Fake::SIGNING_SECRET, 'team_id' => Fake::OTHER_TEAM]);
        $client                          = $this->client($kernel);
        $query                           = $this->start($client);
        $this->fakeSlack($kernel)->oauth = $this->grant();
        $client->request('GET', '/slack-kit/install/callback', ['code' => 'fake-code-1', 'state' => $query['state']]);
        $client->followRedirect();
        self::assertStringContainsString('already connected as the default Slack installation of this site', (string) $client->getResponse()->getContent());
        $store = $this->container($kernel)->get('test.section_store');
        self::assertInstanceOf(SectionBackedHostStore::class, $store);
        self::assertSame([], $store->rows->rows, 'nothing saved');
        self::assertSame([], $this->hostBindings($kernel)->rows);
        self::assertSame(Fake::TOKEN, $store->find(new SlackInstallationKey('default', SlackTeamId::fromString(Fake::OTHER_TEAM)))?->botToken->reveal());
        self::assertContains(['level' => 'warning', 'message' => 'Slack install refused.', 'context' => ['app' => 'default', 'reason' => 'default_installation']], $this->logger($kernel)->records);

        $this->settings($kernel)->save('slack', ['bot_token' => null]);
        $query = $this->start($client);
        $client->request('GET', '/slack-kit/install/callback', ['code' => 'fake-code-2', 'state' => $query['state']]);
        self::assertSame(Fake::OTHER_TOKEN, $store->find(new SlackInstallationKey('default', SlackTeamId::fromString(Fake::OTHER_TEAM)))?->botToken->reveal(), 'installed into the host storage');
    }

    public function testCancelledStaleForeignAndRevokedAttempts(): void
    {
        $kernel = $this->bootKernel(self::CONFIG);
        $client = $this->client($kernel);

        $query = $this->start($client);
        $client->request('GET', '/slack-kit/install/callback', ['error' => 'access_denied', 'state' => $query['state']]);
        $client->followRedirect();
        self::assertStringContainsString('The Slack install was cancelled.', (string) $client->getResponse()->getContent());

        $client->request('GET', '/slack-kit/install/callback', ['code' => 'fake-code-1']);
        $client->followRedirect();
        self::assertStringContainsString('invalid or expired', (string) $client->getResponse()->getContent());

        // A state started in another browser session (login CSRF) is refused.
        $query    = $this->start($client);
        $attacker = $this->browser($kernel, 'admin');
        $attacker->request('GET', '/slack-kit/install/callback', ['code' => 'fake-code-1', 'state' => $query['state']]);
        self::assertSame([], $this->hostStore($kernel)->rows);

        // The authoriser is asked again on the way back.
        $query                            = $this->start($client);
        $this->authorizer($kernel)->allow = false;
        $this->fakeSlack($kernel)->oauth  = $this->grant();
        $client->request('GET', '/slack-kit/install/callback', ['code' => 'fake-code-1', 'state' => $query['state']]);
        $client->followRedirect();
        self::assertStringContainsString('You are no longer allowed to install Slack here.', (string) $client->getResponse()->getContent());
        self::assertSame([], $this->hostStore($kernel)->rows);
        self::assertSame([], $this->fakeSlack($kernel)->calls, 'the code is never exchanged for a refused attempt');

        $client->request('GET', '/slack-kit/install/callback', ['state' => 'x.y']);
        self::assertSame(303, $client->getResponse()->getStatusCode());

        // A callback without a usable code.
        $this->authorizer($kernel)->allow = true;
        foreach ([[], ['code' => 'not a code']] as $code) {
            $query = $this->start($client);
            $client->request('GET', '/slack-kit/install/callback', $code + ['state' => $query['state']]);
            $client->followRedirect();
            self::assertStringContainsString('invalid_request', (string) $client->getResponse()->getContent());
        }
        self::assertSame([], $this->fakeSlack($kernel)->calls);
    }

    public function testStartIsGuarded(): void
    {
        $kernel = $this->bootKernel(self::CONFIG);
        $admin  = $this->browser($kernel, 'admin');

        $admin->request('POST', '/slack-kit/install/default/organization/org-1', ['csrf_only' => ['_token' => 'forged']]);
        self::assertSame(403, $admin->getResponse()->getStatusCode(), 'CSRF');
        $admin->request('POST', '/slack-kit/install/ops/organization/org-1');
        self::assertSame(404, $admin->getResponse()->getStatusCode(), 'unknown app');
        $admin->request('GET', '/slack-kit/install/default/organization/org-1');
        self::assertSame(405, $admin->getResponse()->getStatusCode(), 'POST only');

        $viewer  = $this->browser($kernel, 'viewer');
        $crawler = $viewer->request('GET', '/test/integrations');
        self::assertCount(0, $crawler->filter('form'), 'no "Add to Slack" for someone the authoriser refuses');

        $crawler = $admin->request('GET', '/test/integrations');
        $form    = $crawler->filter('form')->form();
        $viewer->request('POST', '/slack-kit/install/default/organization/org-1', $form->getPhpValues());
        self::assertSame(403, $viewer->getResponse()->getStatusCode(), 'the authoriser refuses the viewer');

        $crawler                          = $admin->request('GET', '/test/integrations');
        $this->authorizer($kernel)->allow = false;
        $admin->submit($crawler->filter('form')->form());
        self::assertSame(403, $admin->getResponse()->getStatusCode(), 'the authoriser is asked when the flow starts');
        self::assertCount(0, $admin->request('GET', '/test/integrations')->filter('form'));

        $anonymous = $this->browser($kernel, null);
        $anonymous->request('GET', '/slack-kit/install/callback', ['code' => 'x', 'state' => 'y']);
        self::assertSame(401, $anonymous->getResponse()->getStatusCode(), 'sign in first');

        $twig = $this->container($kernel)->get('twig');
        self::assertInstanceOf(Environment::class, $twig);
        self::assertSame('none', $twig->createTemplate("{{ nowo_slack_kit_install_action('organization', 'org-1') is null ? 'none' : 'action' }}")->render(), 'nobody signed in outside a request');
    }

    /**
     * A browser of its own (its own cookie jar and session).
     */
    private function browser(SlackKitTestKernel $kernel, ?string $user): KernelBrowser
    {
        $browser = new KernelBrowser($kernel, $user === null ? [] : ['PHP_AUTH_USER' => $user, 'PHP_AUTH_PW' => $user]);
        $browser->disableReboot();

        return $browser;
    }

    private function clientSecretReport(SlackKitTestKernel $kernel): CredentialHealthReport
    {
        $reporter = $kernel->getContainer()->get(SlackCredentialHealthReporter::class);
        self::assertInstanceOf(SlackCredentialHealthReporter::class, $reporter);
        foreach ($reporter->report() as $report) {
            if ($report->key === 'slack.client_secret.default') {
                return $report;
            }
        }
        self::fail('No client secret report.');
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
    private function grant(): array
    {
        return [
            'access_token'          => Fake::OTHER_TOKEN,
            'token_type'            => 'bot',
            'scope'                 => 'chat:write,channels:read,groups:read,users:read,users:read.email',
            'bot_user_id'           => 'U0000000B',
            'app_id'                => Fake::APP_ID,
            'team'                  => ['id' => Fake::OTHER_TEAM, 'name' => 'Fake team two'],
            'enterprise'            => null,
            'authed_user'           => ['id' => Fake::USER, 'access_token' => 'xoxp-never-kept'],
            'is_enterprise_install' => false,
        ];
    }

    private function hostStore(SlackKitTestKernel $kernel): HostInstallationStore
    {
        $store = $this->container($kernel)->get('test.host_store');
        self::assertInstanceOf(HostInstallationStore::class, $store);

        return $store;
    }

    private function hostBindings(SlackKitTestKernel $kernel): HostBindingStore
    {
        $store = $this->container($kernel)->get('test.host_bindings');
        self::assertInstanceOf(HostBindingStore::class, $store);

        return $store;
    }

    private function authorizer(SlackKitTestKernel $kernel): FakeInstallAuthorizer
    {
        $authorizer = $this->container($kernel)->get('test.install_authorizer');
        self::assertInstanceOf(FakeInstallAuthorizer::class, $authorizer);

        return $authorizer;
    }

    private function logger(SlackKitTestKernel $kernel): RecordingLogger
    {
        $logger = $this->container($kernel)->get('logger');
        self::assertInstanceOf(RecordingLogger::class, $logger);

        return $logger;
    }

    private function dispatcher(SlackKitTestKernel $kernel): EventDispatcherInterface
    {
        $dispatcher = $this->container($kernel)->get('event_dispatcher');
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);

        return $dispatcher;
    }
}
