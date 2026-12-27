<?php

declare(strict_types=1);

namespace Nowo\SlackKitBundle\Tests\Unit\Settings;

use InvalidArgumentException;
use LogicException;
use Nowo\SlackKitBundle\Credentials\InMemoryInstallationStore;
use Nowo\SlackKitBundle\Credentials\SlackAppRegistry;
use Nowo\SlackKitBundle\Security\SlackSecret;
use Nowo\SlackKitBundle\Settings\SlackAppConfig;
use Nowo\SlackKitBundle\Settings\SlackAppConfigProvider;
use Nowo\SlackKitBundle\Tests\Support\Fake;
use Nowo\SlackKitBundle\Tests\Support\FakeInstanceSettings;
use Nowo\SlackKitBundle\Tests\Support\RecordingInstanceSettings;
use Nowo\SlackKitBundle\Tests\Support\RecordingLogger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

use function json_encode;
use function ob_get_clean;
use function ob_start;
use function print_r;
use function var_dump;

/**
 * 1.13 (owner decision 2026-12-27): the default app's `app_id`, `client_id` and `client_secret` resolve `db_then_env`
 * as a unit — any of them in the Slack settings section means all three from there (an incomplete set is "not
 * configured", never completed from the environment); none there means all three from the configuration.
 */
final class SlackAppConfigProviderTest extends TestCase
{
    private const DB_APP_ID        = 'A0DBDBDB01';
    private const DB_CLIENT_ID     = '3333333333.4444444444';
    private const DB_CLIENT_SECRET = 'dbclientsecretnotreal00000000000';

    public function testEnvFallbackWhenTheSectionHoldsNoneOfTheThree(): void
    {
        foreach ([null, new FakeInstanceSettings(), new FakeInstanceSettings(['slack.app_id' => '  ', 'slack.client_id' => ''], ['slack.client_secret' => ' '])] as $settings) {
            $config = $this->provider($settings)->current();
            self::assertSame(SlackAppConfig::SOURCE_ENV, $config->source);
            self::assertSame(Fake::APP_ID, $config->appId);
            self::assertSame(Fake::CLIENT_ID, $config->clientId);
            self::assertSame(Fake::CLIENT_SECRET, $config->clientSecret?->reveal());
            self::assertSame(SlackSecret::CLIENT_SECRET, $config->clientSecret->kind);
            self::assertTrue($config->isOAuthReady());
            self::assertFalse($config->incomplete);
        }
    }

    public function testNothingStoredAndNothingConfiguredIsNone(): void
    {
        $provider = new SlackAppConfigProvider(new FakeInstanceSettings());
        self::assertSame(SlackAppConfig::SOURCE_NONE, $provider->source());
        self::assertFalse($provider->isOAuthReady());
        self::assertNull($provider->clientId());
        self::assertNull($provider->clientSecret());
        self::assertEquals(new SlackAppConfig(), $provider->current());
    }

    public function testAPartialConfigurationKeepsThe112Behaviour(): void
    {
        // An app id alone (the api_app_id check without "Add to Slack"), and a malformed configured secret.
        $config = (new SlackAppConfigProvider(appId: Fake::APP_ID, clientId: Fake::CLIENT_ID, clientSecret: 'short'))->current();
        self::assertSame(SlackAppConfig::SOURCE_ENV, $config->source);
        self::assertSame(Fake::APP_ID, $config->appId);
        self::assertSame(Fake::CLIENT_ID, $config->clientId);
        self::assertNull($config->clientSecret);
        self::assertFalse($config->isOAuthReady());
        self::assertFalse($config->incomplete, 'the configuration is never "incomplete": each value applies as before');
    }

    public function testTheSectionWinsWhenItHoldsAllThree(): void
    {
        $provider = $this->provider($this->complete());
        $config   = $provider->current();
        self::assertSame(SlackAppConfig::SOURCE_DB, $config->source);
        self::assertSame(self::DB_APP_ID, $config->appId);
        self::assertSame(self::DB_CLIENT_ID, $config->clientId);
        self::assertSame(self::DB_CLIENT_SECRET, $config->clientSecret?->reveal());
        self::assertTrue($config->isOAuthReady());
        self::assertSame(SlackAppConfig::SOURCE_DB, $provider->source());
        self::assertTrue($provider->isOAuthReady());
        self::assertSame(self::DB_CLIENT_ID, $provider->clientId());
        self::assertSame(self::DB_CLIENT_SECRET, $provider->clientSecret()?->reveal());
    }

    /**
     * @return iterable<string, array{0: array<string, string>, 1: array<string, string>}>
     */
    public static function partialSections(): iterable
    {
        yield 'app id only' => [['slack.app_id' => self::DB_APP_ID], []];
        yield 'client id only' => [['slack.client_id' => self::DB_CLIENT_ID], []];
        yield 'client secret only' => [[], ['slack.client_secret' => self::DB_CLIENT_SECRET]];
        yield 'app id and client id' => [['slack.app_id' => self::DB_APP_ID, 'slack.client_id' => self::DB_CLIENT_ID], []];
        yield 'app id and client secret' => [['slack.app_id' => self::DB_APP_ID], ['slack.client_secret' => self::DB_CLIENT_SECRET]];
        yield 'client id and client secret' => [['slack.client_id' => self::DB_CLIENT_ID], ['slack.client_secret' => self::DB_CLIENT_SECRET]];
        yield 'malformed app id' => [['slack.app_id' => 'B123', 'slack.client_id' => self::DB_CLIENT_ID], ['slack.client_secret' => self::DB_CLIENT_SECRET]];
        yield 'malformed client id' => [['slack.app_id' => self::DB_APP_ID, 'slack.client_id' => 'abc'], ['slack.client_secret' => self::DB_CLIENT_SECRET]];
        yield 'malformed client secret' => [['slack.app_id' => self::DB_APP_ID, 'slack.client_id' => self::DB_CLIENT_ID], ['slack.client_secret' => 'short']];
    }

    /**
     * @param array<string, string> $values
     * @param array<string, string> $secrets
     */
    #[DataProvider('partialSections')]
    public function testAPartialSectionIsNotConfiguredAndNeverMixedWithTheEnvironment(array $values, array $secrets): void
    {
        $provider = $this->provider(new FakeInstanceSettings($values, $secrets));
        $config   = $provider->current();
        self::assertSame(SlackAppConfig::SOURCE_DB, $config->source);
        self::assertTrue($config->incomplete);
        self::assertFalse($config->isOAuthReady());
        self::assertNull($config->appId, 'never the configured app id');
        self::assertNull($config->clientId, 'never the configured client id');
        self::assertNull($config->clientSecret, 'never the configured client secret');
        self::assertFalse($provider->isOAuthReady());
        self::assertNull($provider->clientId());
        self::assertNull($provider->clientSecret());
    }

    public function testEveryUseReadsTheSectionAgain(): void
    {
        $settings = new FakeInstanceSettings();
        $provider = $this->provider($settings);
        self::assertSame(SlackAppConfig::SOURCE_ENV, $provider->source());

        $settings->values['slack.app_id'] = self::DB_APP_ID;
        self::assertSame(SlackAppConfig::SOURCE_DB, $provider->source(), 'saved: the same instance sees it (worker mode)');
        self::assertFalse($provider->isOAuthReady());

        $settings->values['slack.client_id']      = self::DB_CLIENT_ID;
        $settings->secrets['slack.client_secret'] = self::DB_CLIENT_SECRET;
        self::assertTrue($provider->isOAuthReady());
        self::assertSame(self::DB_CLIENT_ID, $provider->clientId());

        unset($settings->values['slack.app_id'], $settings->values['slack.client_id'], $settings->secrets['slack.client_secret']);
        self::assertSame(SlackAppConfig::SOURCE_ENV, $provider->source(), 'all three removed: the environment again');
        self::assertSame(Fake::CLIENT_ID, $provider->clientId());
    }

    public function testTheSectionNameIsConfigurable(): void
    {
        $settings = new FakeInstanceSettings(['ops.app_id' => self::DB_APP_ID, 'ops.client_id' => self::DB_CLIENT_ID], ['ops.client_secret' => self::DB_CLIENT_SECRET]);
        self::assertSame(self::DB_CLIENT_ID, (new SlackAppConfigProvider($settings, 'ops'))->clientId());
        self::assertSame(SlackAppConfig::SOURCE_NONE, (new SlackAppConfigProvider($settings))->source(), 'another section: nothing there');
    }

    public function testAnUnreadableSectionIsNotConfiguredAndNeverFallsBackToTheEnvironment(): void
    {
        $logger   = new RecordingLogger();
        $provider = new SlackAppConfigProvider(new RecordingInstanceSettings(failWith: new RuntimeException('db down: ' . self::DB_CLIENT_SECRET)), 'slack', Fake::APP_ID, Fake::CLIENT_ID, Fake::CLIENT_SECRET, $logger);
        $config   = $provider->current();
        self::assertSame(SlackAppConfig::SOURCE_NONE, $config->source);
        self::assertTrue($config->incomplete);
        self::assertFalse($config->isOAuthReady());
        self::assertNull($config->clientSecret);
        $logged = (string) json_encode($logger->records);
        self::assertStringContainsString(RuntimeException::class, $logged);
        self::assertStringNotContainsString(self::DB_CLIENT_SECRET, $logged);
        self::assertStringNotContainsString(Fake::CLIENT_SECRET, $logged);

        // Without a logger too.
        self::assertTrue((new SlackAppConfigProvider(new RecordingInstanceSettings(failWith: new RuntimeException('x'))))->current()->incomplete);
    }

    public function testTheClientSecretIsNeverDumpedOrSerialised(): void
    {
        $config = $this->provider($this->complete())->current();
        foreach ([print_r($config, true), (string) $config->clientSecret] as $dump) {
            self::assertStringNotContainsString(self::DB_CLIENT_SECRET, $dump);
        }
        $this->expectException(LogicException::class);
        json_encode($config);
    }

    /**
     * 1.13.1: the configured client secret is kept as a SlackSecret, so neither a dump of the provider nor its
     * var_dump shows it; a malformed one alone still makes the configuration the source (1.12 behaviour).
     */
    public function testTheConfiguredClientSecretIsNeverDumpedFromTheProvider(): void
    {
        $provider = $this->provider(null);
        self::assertStringNotContainsString(Fake::CLIENT_SECRET, print_r($provider, true));
        ob_start();
        var_dump($provider);
        self::assertStringNotContainsString(Fake::CLIENT_SECRET, (string) ob_get_clean());
        self::assertSame(Fake::CLIENT_SECRET, $provider->clientSecret()?->reveal());

        $malformed = (new SlackAppConfigProvider(clientSecret: 'short'))->current();
        self::assertSame(SlackAppConfig::SOURCE_ENV, $malformed->source);
        self::assertNull($malformed->clientSecret);
        self::assertSame(SlackAppConfig::SOURCE_NONE, (new SlackAppConfigProvider(clientSecret: '  '))->source());
    }

    public function testAnUnknownSourceIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new SlackAppConfig('vault');
    }

    public function testTryClientSecret(): void
    {
        self::assertNull(SlackSecret::tryClientSecret(null));
        self::assertNull(SlackSecret::tryClientSecret('  '));
        self::assertNull(SlackSecret::tryClientSecret('not-valid!'));
        self::assertSame(Fake::CLIENT_SECRET, SlackSecret::tryClientSecret(' ' . Fake::CLIENT_SECRET . ' ')?->reveal());
    }

    public function testTheRegistryResolvesTheDefaultAppThroughTheProviderOnEveryCall(): void
    {
        $settings = new FakeInstanceSettings();
        $apps     = [
            'default' => ['app_id' => Fake::APP_ID, 'signing_secret' => null, 'client_id' => Fake::CLIENT_ID, 'client_secret' => Fake::CLIENT_SECRET],
            'ops'     => ['app_id' => Fake::OTHER_APP_ID, 'signing_secret' => null, 'client_id' => '5555555555.6666666666', 'client_secret' => Fake::CLIENT_SECRET],
        ];
        $registry = new SlackAppRegistry('default', $apps, new InMemoryInstallationStore(), $this->provider($settings));
        self::assertTrue($registry->canInstall('default'));
        self::assertSame(Fake::APP_ID, $registry->appId('default'));

        $settings->values['slack.client_id'] = self::DB_CLIENT_ID;
        self::assertFalse($registry->canInstall('default'), 'a partial section: not configured');
        self::assertNull($registry->appId('default'));
        self::assertNull($registry->clientId('default'));
        self::assertNull($registry->clientSecret('default'));
        self::assertTrue($registry->config('default')->incomplete);

        $settings->values['slack.app_id']         = self::DB_APP_ID;
        $settings->secrets['slack.client_secret'] = self::DB_CLIENT_SECRET;
        self::assertTrue($registry->canInstall('default'));
        self::assertSame(self::DB_APP_ID, $registry->appId('default'));
        self::assertSame(self::DB_CLIENT_SECRET, $registry->clientSecret('default')?->reveal());

        // Other apps keep their configured values; an unknown app has none.
        self::assertSame(Fake::OTHER_APP_ID, $registry->appId('ops'));
        self::assertSame(SlackAppConfig::SOURCE_ENV, $registry->config('ops')->source);
        self::assertTrue($registry->canInstall('ops'));
        self::assertSame(SlackAppConfig::SOURCE_NONE, $registry->config('missing')->source);
        self::assertFalse($registry->canInstall('missing'));

        // Without a provider (1.12 wiring) the default app keeps its configured values.
        self::assertSame(Fake::CLIENT_ID, (new SlackAppRegistry('default', $apps, new InMemoryInstallationStore()))->clientId('default'));
    }

    private function provider(?FakeInstanceSettings $settings): SlackAppConfigProvider
    {
        return new SlackAppConfigProvider($settings, 'slack', Fake::APP_ID, Fake::CLIENT_ID, Fake::CLIENT_SECRET);
    }

    private function complete(): FakeInstanceSettings
    {
        return new FakeInstanceSettings(['slack.app_id' => self::DB_APP_ID, 'slack.client_id' => self::DB_CLIENT_ID], ['slack.client_secret' => self::DB_CLIENT_SECRET]);
    }
}
