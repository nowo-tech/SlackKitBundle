<?php

declare(strict_types=1);

namespace Nowo\SlackKitBundle\Tests\Integration\Functional;

use Nowo\SlackKitBundle\Api\IncomingWebhookClientInterface;
use Nowo\SlackKitBundle\Api\ResponseUrlClientInterface;
use Nowo\SlackKitBundle\Api\SlackApiClientInterface;
use Nowo\SlackKitBundle\Api\SlackMessage;
use Nowo\SlackKitBundle\Api\SlackResponseUrlReply;
use Nowo\SlackKitBundle\Credentials\SlackInstallation;
use Nowo\SlackKitBundle\Credentials\SlackInstallationKey;
use Nowo\SlackKitBundle\Id\SlackTeamId;
use Nowo\SlackKitBundle\Install\SlackOAuthClientInterface;
use Nowo\SlackKitBundle\Install\SlackOAuthExchange;
use Nowo\SlackKitBundle\Security\SlackSecret;
use Nowo\SlackKitBundle\Tests\Integration\Kernel\KernelTestCase;
use Nowo\SlackKitBundle\Tests\Support\Fake;
use Nowo\SlackKitBundle\Tests\Support\FakeSlackApi;
use Nowo\SlackKitBundle\Tests\Support\HostInstallationStore;
use Nowo\SlackKitBundle\Tests\Support\RecordingHostClient;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpClient\MockHttpClient;
use Throwable;

/**
 * `nowo_slack_kit.http_client` (1.12) end to end: the Web API calls go through the host client, which cannot loosen
 * the per-call safety options (its own defaults allow redirects and skip TLS verification here); incoming webhooks,
 * response_url replies and the OAuth exchange never do (audit ZNB-M1: their URL or body is a secret).
 */
final class HostHttpClientTest extends KernelTestCase
{
    private const CONFIG = [
        'http_client'   => 'test.host_client',
        'api'           => ['timeout' => 4.0, 'max_duration' => 8.0],
        'apps'          => ['default' => ['app_id' => Fake::APP_ID, 'client_id' => Fake::CLIENT_ID, 'client_secret' => '%env(SLACK_KIT_TEST_CLIENT_SECRET)%']],
        'credentials'   => ['store' => 'test.host_store'],
        'installations' => ['binding_store' => 'test.host_bindings', 'oauth' => ['enabled' => true, 'authorizer' => 'test.install_authorizer', 'account_resolver' => 'test.accounts', 'return_route' => 'test_integrations']],
    ];

    public function testOnlyTheWebApiUsesTheHostClientWithTheBundleSafetyOptions(): void
    {
        $kernel = $this->bootKernel(self::CONFIG, build: static function (ContainerBuilder $container): void {
            $container->setDefinition('test.host_recorder', (new Definition(RecordingHostClient::class))->setPublic(true));
            $container->setDefinition('test.host_client', new Definition(MockHttpClient::class, [
                new Reference('test.host_recorder'),
                'https://other.example.test/',
            ]))->addMethodCall('withOptions', [['max_redirects' => 5, 'verify_peer' => false, 'verify_host' => false, 'timeout' => 60.0]], true);
        });
        $container = $this->container($kernel);
        $store     = $container->get('test.host_store');
        self::assertInstanceOf(HostInstallationStore::class, $store);
        $team = SlackTeamId::fromString(Fake::TEAM);
        $key  = new SlackInstallationKey(SlackInstallationKey::DEFAULT_APP, $team);
        $store->save(new SlackInstallation($key, SlackSecret::botToken(Fake::TOKEN), $team));

        $api = $container->get(SlackApiClientInterface::class);
        self::assertInstanceOf(SlackApiClientInterface::class, $api);
        $api->authTest($key);

        $webhook = $container->get(IncomingWebhookClientInterface::class);
        self::assertInstanceOf(IncomingWebhookClientInterface::class, $webhook);
        $webhook->post(SlackSecret::webhookUrl(Fake::WEBHOOK), SlackMessage::plain('hi'));
        $replies = $container->get(ResponseUrlClientInterface::class);
        self::assertInstanceOf(ResponseUrlClientInterface::class, $replies);
        $replies->respond(SlackSecret::responseUrl(Fake::RESPONSE_URL), SlackResponseUrlReply::ephemeral(SlackMessage::plain('Only you')));
        $oauth = $container->get(SlackOAuthClientInterface::class);
        self::assertInstanceOf(SlackOAuthClientInterface::class, $oauth);
        try {
            $oauth->exchange(new SlackOAuthExchange(Fake::CLIENT_ID, SlackSecret::clientSecret(Fake::CLIENT_SECRET), 'fake-code', 'https://example.test/cb'));
        } catch (Throwable) {
            // The fake grant is empty; only where the call went matters here.
        }

        $recorder = $container->get('test.host_recorder');
        self::assertInstanceOf(RecordingHostClient::class, $recorder);
        self::assertSame(['https://slack.com/api/auth.test'], array_column($recorder->calls, 'url'), 'only the Web API call reached the host client');
        $call = $recorder->calls[0];
        self::assertSame(0, $call['max_redirects']);
        self::assertTrue($call['verify_peer']);
        self::assertTrue($call['verify_host']);
        self::assertSame(4.0, $call['timeout']);
        self::assertSame(8.0, $call['max_duration']);

        $fake = $container->get('test.fake_slack_api');
        self::assertInstanceOf(FakeSlackApi::class, $fake);
        self::assertSame([Fake::WEBHOOK, Fake::RESPONSE_URL, 'https://slack.com/api/oauth.v2.access'], array_column($fake->calls, 'url'), 'webhook, response_url and OAuth stay on the logger-free client');
    }
}
