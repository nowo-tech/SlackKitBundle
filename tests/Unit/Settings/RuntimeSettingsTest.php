<?php

declare(strict_types=1);

namespace Nowo\SlackKitBundle\Tests\Unit\Settings;

use Nowo\InstanceSettingsBundle\Section\SettingField;
use Nowo\SlackKitBundle\Api\ApiPolicy;
use Nowo\SlackKitBundle\DependencyInjection\Configuration;
use Nowo\SlackKitBundle\NowoSlackKitBundle;
use Nowo\SlackKitBundle\Settings\ConfiguredSlackKitConfigProvider;
use Nowo\SlackKitBundle\Settings\InstanceSettingsSlackKitConfigProvider;
use Nowo\SlackKitBundle\Settings\SlackKitConfig;
use Nowo\SlackKitBundle\Settings\SlackKitRuntimeSettingsSection;
use Nowo\SlackKitBundle\Settings\SlackKitSettings;
use Nowo\SlackKitBundle\Tests\Support\FakeInstanceSettings;
use Nowo\SlackKitBundle\Tests\Support\MutableConfigProvider;
use Nowo\SlackKitBundle\Tests\Support\RecordingInstanceSettings;
use Nowo\SlackKitBundle\Tests\Support\RecordingLogger;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Config\Definition\ArrayNode;
use Symfony\Component\Config\Definition\NodeInterface;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\Config\Definition\PrototypedArrayNode;

use function array_keys;
use function array_map;
use function array_values;
use function iterator_to_array;
use function json_encode;
use function sort;
use function str_starts_with;

use const INF;
use const NAN;

/**
 * REQ-RUNTIME-004 (1.10): the settings port, its value object, the declared settings and the Instance Settings
 * provider and section.
 */
final class RuntimeSettingsTest extends TestCase
{
    public function testDefaultsMatchTheConfigurationDefaults(): void
    {
        $config = new SlackKitConfig();
        self::assertSame('en', $config->defaultLocale);
        self::assertSame(5.0, $config->apiTimeout);
        self::assertSame(10.0, $config->apiMaxDuration);
        self::assertSame(1_048_576, $config->apiMaxResponseBytes);
        self::assertSame(300, $config->maxRetryAfter);
        self::assertSame(3, $config->maxAttempts);
        self::assertSame(120, $config->channelsCacheTtl);
        self::assertSame(10, $config->channelsMaxPages);
        self::assertEquals(new ApiPolicy(), $config->apiPolicy());
        self::assertSame(20.0, $config->lockTtl());

        $processed = (new Processor())->processConfiguration(new Configuration(), []);
        foreach (SlackKitSettings::SETTINGS as $setting) {
            $value = $processed;
            foreach (explode('.', $setting['config']) as $part) {
                $value = $part === '<name>' ? $value['default'] : $value[$part];
            }
            self::assertSame($setting['default'], $value, $setting['config']);
        }
    }

    public function testEveryValueIsClampedToItsRange(): void
    {
        $low = new SlackKitConfig('', 0.1, -3.0, 1, 0, 0, -1, 0);
        self::assertSame('en', $low->defaultLocale, 'empty locale: default');
        self::assertSame(1.0, $low->apiTimeout);
        self::assertSame(1.0, $low->apiMaxDuration);
        self::assertSame(65_536, $low->apiMaxResponseBytes);
        self::assertSame(1, $low->maxRetryAfter);
        self::assertSame(1, $low->maxAttempts);
        self::assertSame(0, $low->channelsCacheTtl);
        self::assertSame(1, $low->channelsMaxPages);

        $high = new SlackKitConfig('pt_BR', 900.0, 900.0, 99_999_999, 99_999, 999, 99_999, 999);
        self::assertSame('pt_BR', $high->defaultLocale);
        self::assertSame(30.0, $high->apiTimeout);
        self::assertSame(30.0, $high->apiMaxDuration);
        self::assertSame(8_388_608, $high->apiMaxResponseBytes);
        self::assertSame(3600, $high->maxRetryAfter);
        self::assertSame(20, $high->maxAttempts);
        self::assertSame(3600, $high->channelsCacheTtl);
        self::assertSame(50, $high->channelsMaxPages);
        self::assertSame(40.0, $high->lockTtl());

        $nonFinite = new SlackKitConfig(apiTimeout: NAN, apiMaxDuration: INF);
        self::assertSame(SlackKitConfig::DEFAULT_API_TIMEOUT, $nonFinite->apiTimeout);
        self::assertSame(SlackKitConfig::DEFAULT_API_MAX_DURATION, $nonFinite->apiMaxDuration);

        foreach (['en', 'es', 'pt_BR', 'zh-Hant', 'sr_Latn_RS'] as $locale) {
            self::assertTrue(SlackKitConfig::isLocale($locale), $locale);
        }
        foreach (['', 'EN', 'e', 'en_', '../en', 'en_US_POSIX_x', "en\n"] as $locale) {
            self::assertFalse(SlackKitConfig::isLocale($locale), json_encode($locale) ?: '');
        }
    }

    public function testWithOverlaysAndKeepsTheCurrentValues(): void
    {
        $base = new SlackKitConfig('es', 7.0, 12.0, 100_000, 60, 5, 30, 4);
        self::assertEquals($base, $base->with());
        self::assertEquals($base, $base->with(defaultLocale: 'not a locale'), 'a malformed locale keeps the current one');

        $next = $base->with('fr', 2.0, 3.0, 70_000, 10, 2, 0, 1);
        self::assertEquals(new SlackKitConfig('fr', 2.0, 3.0, 70_000, 10, 2, 0, 1), $next);
        self::assertSame(1, $base->with(channelsMaxPages: -5)->channelsMaxPages, 'overlay values are clamped too');
    }

    public function testConfiguredProviderKeepsTheConfiguration(): void
    {
        // Audit ZJP-L1: the configured locale passes through as in 1.9, even outside LOCALE_PATTERN.
        self::assertSame('en_US.UTF-8', (new ConfiguredSlackKitConfigProvider('en_US.UTF-8'))->current()->defaultLocale);
        self::assertSame('EN', (new ConfiguredSlackKitConfigProvider('EN'))->current()->defaultLocale);
        self::assertSame('en_US.UTF-8', (new ConfiguredSlackKitConfigProvider('en_US.UTF-8'))->current()->with(defaultLocale: 'bad locale!')->defaultLocale, 'a malformed database value keeps the configured one');
        $provider = new ConfiguredSlackKitConfigProvider('de', 6.0, 11.0, 200_000, 120, 4, 60, 3);
        self::assertSame($provider->current(), $provider->current(), 'built once: env and YAML are fixed');
        self::assertEquals(new SlackKitConfig('de', 6.0, 11.0, 200_000, 120, 4, 60, 3), $provider->current());
        self::assertEquals(new SlackKitConfig(), (new ConfiguredSlackKitConfigProvider())->current());
    }

    public function testInstanceSettingsProviderFallsBackFieldByField(): void
    {
        $store    = new FakeInstanceSettings();
        $provider = new InstanceSettingsSlackKitConfigProvider($store, new ConfiguredSlackKitConfigProvider('de', 6.0));
        self::assertEquals(new SlackKitConfig('de', 6.0), $provider->current(), 'empty section: the configuration');

        $store->values = [
            'slack_kit.default_locale'             => 'es',
            'slack_kit.api_timeout'                => 9,
            'slack_kit.api_max_duration'           => 15.5,
            'slack_kit.api_max_response_bytes'     => 99_999_999,
            'slack_kit.rate_limit_max_retry_after' => 30,
            'slack_kit.rate_limit_max_attempts'    => 7,
            'slack_kit.channels_cache_ttl'         => 0,
            'slack_kit.channels_max_pages'         => 2,
        ];
        self::assertEquals(new SlackKitConfig('es', 9.0, 15.5, 8_388_608, 30, 7, 0, 2), $provider->current(), 'stored values, clamped');
    }

    public function testAValueSavedWhileTheWorkerRunsAppliesToTheNextUse(): void
    {
        // Worker mode: one provider instance, no container rebuild, no kernel reset between the two uses.
        $store    = new FakeInstanceSettings(['slack_kit.rate_limit_max_attempts' => 4]);
        $provider = new InstanceSettingsSlackKitConfigProvider($store, new ConfiguredSlackKitConfigProvider());
        self::assertSame(4, $provider->current()->maxAttempts);
        $store->values['slack_kit.rate_limit_max_attempts'] = 9;
        self::assertSame(9, $provider->current()->maxAttempts);
        unset($store->values['slack_kit.rate_limit_max_attempts']);
        self::assertSame(3, $provider->current()->maxAttempts, 'cleared field: the configuration again');
    }

    public function testEnvOnlySettingsAreNeverReadFromTheDatabase(): void
    {
        $store = new RecordingInstanceSettings();
        foreach (array_keys(SlackKitSettings::SETTINGS) as $key) {
            $store->values['slack_kit.' . $key] = 1;
        }
        (new InstanceSettingsSlackKitConfigProvider($store, new ConfiguredSlackKitConfigProvider()))->current();

        $expected = array_map(static fn (string $key): string => 'slack_kit.' . $key, SlackKitSettings::runtimeKeys());
        $read     = array_values(array_unique($store->keys));
        sort($expected);
        sort($read);
        self::assertSame($expected, $read, 'only the runtime keys are read');
        self::assertSame([], $store->secretKeys, 'no secret is read through the port');
    }

    public function testAMalformedStoredLocaleIsIgnoredAndNeverLogged(): void
    {
        $logger   = new RecordingLogger();
        $provider = new InstanceSettingsSlackKitConfigProvider(new FakeInstanceSettings(['slack_kit.default_locale' => '<script>']), new ConfiguredSlackKitConfigProvider('it'), $logger);
        self::assertSame('it', $provider->current()->defaultLocale);
        $logged = (string) json_encode($logger->records);
        self::assertStringContainsString('is not a valid locale', $logged);
        self::assertStringNotContainsString('script', $logged);

        $empty = new InstanceSettingsSlackKitConfigProvider(new FakeInstanceSettings(['slack_kit.default_locale' => '']), new ConfiguredSlackKitConfigProvider('it'), $logger);
        self::assertSame('it', $empty->current()->defaultLocale);
    }

    public function testAnUnreadableStoreFallsBackToTheConfigurationWithoutAValue(): void
    {
        $logger   = new RecordingLogger();
        $fallback = new MutableConfigProvider(new SlackKitConfig('nl'));
        $provider = new InstanceSettingsSlackKitConfigProvider(new RecordingInstanceSettings(failWith: new RuntimeException('db down: password=hunter2')), $fallback, $logger);
        self::assertSame($fallback->config, $provider->current());
        $logged = (string) json_encode($logger->records);
        self::assertStringContainsString(RuntimeException::class, $logged);
        self::assertStringNotContainsString('hunter2', $logged);

        // Without a logger it still falls back.
        self::assertSame($fallback->config, (new InstanceSettingsSlackKitConfigProvider(new RecordingInstanceSettings(failWith: new RuntimeException('x')), $fallback))->current());
    }

    public function testDeclaredSettingsCoverEveryConfigurationLeaf(): void
    {
        self::assertSame(SlackKitSettings::SETTINGS, SlackKitSettings::settings());
        self::assertSame([
            SlackKitSettings::DEFAULT_LOCALE,
            SlackKitSettings::API_TIMEOUT,
            SlackKitSettings::API_MAX_DURATION,
            SlackKitSettings::API_MAX_RESPONSE_BYTES,
            SlackKitSettings::RATE_LIMIT_MAX_RETRY_AFTER,
            SlackKitSettings::RATE_LIMIT_MAX_ATTEMPTS,
            SlackKitSettings::CHANNELS_CACHE_TTL,
            SlackKitSettings::CHANNELS_MAX_PAGES,
        ], SlackKitSettings::runtimeKeys());

        $declared = array_map(static fn (array $s): string => $s['config'], array_values(SlackKitSettings::SETTINGS));
        $leaves   = $this->leaves((new Configuration())->getConfigTreeBuilder()->buildTree(), '');
        sort($declared);
        sort($leaves);
        self::assertSame($leaves, $declared, 'every configuration leaf is classified (rule 5)');

        foreach (SlackKitSettings::SETTINGS as $key => $setting) {
            self::assertSame($setting['source'] === SlackKitSettings::SOURCE_CONFIG, $setting['env_only'], $key);
            if ($setting['source'] === SlackKitSettings::SOURCE_INSTALLATION_STORE) {
                self::assertTrue($setting['secret'], $key . ': only credentials come from the installation store');
            }
            if ($setting['source'] === SlackKitSettings::SOURCE_PORT) {
                self::assertFalse($setting['secret'], $key . ': the port serves no secret');
            }
        }
        // Security controls stay env-only (rule 6).
        foreach (['ingress.max_skew_seconds', 'ingress.max_secret_candidates', 'ingress.max_body_bytes', 'interactions.value_ttl', 'interactions.legacy_until', 'linking.from_click.allow_http', 'installations.own_app_actors', 'runtime_settings.source'] as $key) {
            self::assertTrue(SlackKitSettings::settings()[$key]['env_only'], $key);
        }
        // 1.13 (owner decision 2026-12-27): the default app's credentials come from the Slack settings section, then
        // the configuration, as a unit; the client secret is the only secret of the three.
        foreach (['apps.<name>.app_id' => false, 'apps.<name>.client_id' => false, 'apps.<name>.client_secret' => true] as $key => $secret) {
            self::assertSame(SlackKitSettings::SOURCE_SETTINGS_SECTION, SlackKitSettings::settings()[$key]['source'], $key);
            self::assertFalse(SlackKitSettings::settings()[$key]['env_only'], $key);
            self::assertSame($secret, SlackKitSettings::settings()[$key]['secret'], $key);
        }
    }

    public function testSectionListsTheRuntimeSettings(): void
    {
        $section = new SlackKitRuntimeSettingsSection();
        self::assertSame('slack_kit', $section->getName());
        self::assertSame('settings.slack_kit.label', $section->getLabel());
        self::assertSame(NowoSlackKitBundle::TRANSLATION_DOMAIN, $section->getTranslationDomain());
        self::assertSame('settings.slack_kit.intro', $section->getIntro());
        self::assertSame('tabler:adjustments', $section->getIcon());
        $names = array_map(static fn (SettingField $f): string => $f->name, iterator_to_array($section->getFields(), false));
        self::assertSame(SlackKitSettings::runtimeKeys(), $names);
    }

    /**
     * @return list<string>
     */
    private function leaves(NodeInterface $node, string $path): array
    {
        if ($node instanceof PrototypedArrayNode) {
            $prototype = $node->getPrototype();
            if ($prototype instanceof ArrayNode && !$prototype instanceof PrototypedArrayNode) {
                return $this->leaves($prototype, $path . '.<name>');
            }

            return [$path];
        }
        if ($node instanceof ArrayNode) {
            $leaves = [];
            foreach ($node->getChildren() as $name => $child) {
                $leaves = [...$leaves, ...$this->leaves($child, ($path === '' ? '' : $path . '.') . $name)];
            }

            return $leaves;
        }

        return [str_starts_with($path, '.') ? substr($path, 1) : $path];
    }
}
