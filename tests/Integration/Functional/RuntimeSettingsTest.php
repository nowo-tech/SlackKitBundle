<?php

declare(strict_types=1);

namespace Nowo\SlackKitBundle\Tests\Integration\Functional;

use Nowo\SlackKitBundle\Api\ApiPolicy;
use Nowo\SlackKitBundle\Api\SlackApiClient;
use Nowo\SlackKitBundle\Interaction\InteractionRouter;
use Nowo\SlackKitBundle\Settings\ConfiguredSlackKitConfigProvider;
use Nowo\SlackKitBundle\Settings\InstanceSettingsSlackKitConfigProvider;
use Nowo\SlackKitBundle\Settings\SlackKitConfigProviderInterface;
use Nowo\SlackKitBundle\Tests\Integration\Kernel\KernelTestCase;
use ReflectionMethod;

/**
 * REQ-RUNTIME-004 (1.10) end to end with the real Instance Settings bundle: the `slack_kit` section, and a value
 * saved while the kernel stays booted (worker mode, no container rebuild, no services reset) reaching the next use.
 */
final class RuntimeSettingsTest extends KernelTestCase
{
    private const PAGE = '/admin/settings/sections/slack_kit';

    public function testWithoutOptInTheConfigurationServesTheSettings(): void
    {
        $kernel   = $this->bootKernel(['api' => ['timeout' => 7.0]]);
        $provider = $this->container($kernel)->get(SlackKitConfigProviderInterface::class);
        self::assertInstanceOf(ConfiguredSlackKitConfigProvider::class, $provider);
        self::assertSame(7.0, $provider->current()->apiTimeout);

        $client = $this->client($kernel);
        $client->request('GET', self::PAGE);
        self::assertSame(404, $client->getResponse()->getStatusCode(), 'no slack_kit section without the opt-in');
    }

    public function testASavedValueReachesTheNextUseWithoutARebuild(): void
    {
        $kernel   = $this->bootKernel(['default_locale' => 'en', 'runtime_settings' => ['source' => 'instance_settings']]);
        $provider = $this->container($kernel)->get(SlackKitConfigProviderInterface::class);
        self::assertInstanceOf(InstanceSettingsSlackKitConfigProvider::class, $provider);
        $api    = $this->container($kernel)->get(SlackApiClient::class);
        $router = $this->container($kernel)->get(InteractionRouter::class);
        self::assertInstanceOf(SlackApiClient::class, $api);
        self::assertInstanceOf(InteractionRouter::class, $router);
        self::assertEquals(new ApiPolicy(), $this->policy($api));
        self::assertSame('en', $this->locale($router));

        $this->settings($kernel)->save('slack_kit', ['default_locale' => 'es', 'api_timeout' => 12.5, 'api_max_duration' => 20.0, 'rate_limit_max_attempts' => 6]);

        // Same service instances, same container.
        self::assertSame($api, $this->container($kernel)->get(SlackApiClient::class));
        self::assertEquals(new ApiPolicy(12.5, 20.0), $this->policy($api));
        self::assertSame('es', $this->locale($router));
        self::assertSame(6, $provider->current()->maxAttempts);
    }

    public function testTheSectionIsListedForAdmins(): void
    {
        $client = $this->client($this->bootKernel(['runtime_settings' => ['source' => 'instance_settings']]));
        $client->request('GET', self::PAGE);
        self::assertSame(200, $client->getResponse()->getStatusCode());
        $html = (string) $client->getResponse()->getContent();
        self::assertStringContainsString('Slack Kit runtime settings', $html);
        self::assertStringContainsString('Default locale', $html);
        self::assertStringContainsString('Channel list pages read at most', $html);
    }

    private function policy(SlackApiClient $api): ApiPolicy
    {
        $policy = (new ReflectionMethod($api, 'policy'))->invoke($api);
        self::assertInstanceOf(ApiPolicy::class, $policy);

        return $policy;
    }

    private function locale(InteractionRouter $router): string
    {
        $locale = (new ReflectionMethod($router, 'defaultLocale'))->invoke($router);
        self::assertIsString($locale);

        return $locale;
    }
}
