<?php

declare(strict_types=1);

namespace Nowo\SlackKitBundle\Tests\Integration\Functional;

use Nowo\SlackKitBundle\Api\IncomingWebhookClientInterface;
use Nowo\SlackKitBundle\Api\ResponseUrlClientInterface;
use Nowo\SlackKitBundle\Api\SlackMessage;
use Nowo\SlackKitBundle\Api\SlackResponseUrlReply;
use Nowo\SlackKitBundle\Security\SlackSecret;
use Nowo\SlackKitBundle\Tests\Integration\Kernel\KernelTestCase;
use Nowo\SlackKitBundle\Tests\Integration\Kernel\SlackKitTestKernel;
use Nowo\SlackKitBundle\Tests\Support\Fake;
use Nowo\SlackKitBundle\Tests\Support\RecordingHostClient;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpClient\MockHttpClient;

/**
 * `nowo_slack_kit.http_client` (1.12) end to end: the calls go through the host client, which cannot loosen the
 * per-call safety options the bundle sets (its own defaults allow redirects and skip TLS verification here).
 */
final class HostHttpClientTest extends KernelTestCase
{
    public function testOutboundCallsUseTheHostClientWithTheBundleSafetyOptions(): void
    {
        $kernel = $this->bootKernel(['http_client' => 'test.host_client', 'api' => ['timeout' => 4.0, 'max_duration' => 8.0]], build: static function (ContainerBuilder $container): void {
            $container->setDefinition('test.host_recorder', (new Definition(RecordingHostClient::class))->setPublic(true));
            $container->setDefinition('test.host_client', new Definition(MockHttpClient::class, [
                new Reference('test.host_recorder'),
                'https://other.example.test/',
            ]))->addMethodCall('withOptions', [['max_redirects' => 5, 'verify_peer' => false, 'verify_host' => false, 'timeout' => 60.0]], true);
        });
        $container = $this->container($kernel);

        $webhook = $container->get(IncomingWebhookClientInterface::class);
        self::assertInstanceOf(IncomingWebhookClientInterface::class, $webhook);
        $webhook->post(SlackSecret::webhookUrl(Fake::WEBHOOK), SlackMessage::plain('hi'));
        $replies = $container->get(ResponseUrlClientInterface::class);
        self::assertInstanceOf(ResponseUrlClientInterface::class, $replies);
        $replies->respond(SlackSecret::responseUrl(Fake::RESPONSE_URL), SlackResponseUrlReply::ephemeral(SlackMessage::plain('Only you')));

        $recorder = $container->get('test.host_recorder');
        self::assertInstanceOf(RecordingHostClient::class, $recorder);
        self::assertCount(2, $recorder->calls);
        self::assertSame(Fake::WEBHOOK, $recorder->calls[0]['url']);
        self::assertSame(Fake::RESPONSE_URL, $recorder->calls[1]['url']);
        foreach ($recorder->calls as $call) {
            self::assertSame(0, $call['max_redirects']);
            self::assertTrue($call['verify_peer']);
            self::assertTrue($call['verify_host']);
            self::assertSame(4.0, $call['timeout']);
            self::assertSame(8.0, $call['max_duration']);
        }
        self::assertSame([], $this->fakeApiCalls($kernel), 'the bundle clients are not used');
    }

    /**
     * @return list<mixed>
     */
    private function fakeApiCalls(SlackKitTestKernel $kernel): array
    {
        $fake = $this->container($kernel)->get('test.fake_slack_api');
        self::assertIsObject($fake);
        self::assertObjectHasProperty('calls', $fake);

        /** @var list<mixed> $calls */
        $calls = $fake->calls;

        return $calls;
    }
}
