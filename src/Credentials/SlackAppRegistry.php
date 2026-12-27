<?php

declare(strict_types=1);

namespace Nowo\SlackKitBundle\Credentials;

use Nowo\SlackKitBundle\Security\SlackSecret;
use Nowo\SlackKitBundle\Settings\SlackAppConfig;
use Nowo\SlackKitBundle\Settings\SlackAppConfigProvider;
use Nowo\SlackKitBundle\Settings\SlackAppConfigProviderInterface;

use function array_key_exists;
use function array_keys;
use function is_string;

/**
 * The configured apps (`nowo_slack_kit.apps`): optional app id and signing secret (environment only), and since 1.3
 * the OAuth client id and client secret of an app distributed with "Add to Slack". A signing secret missing from the
 * configuration is read from the installation store. For the default app, the app id, client id and client secret
 * saved together in the Slack settings section override the configured ones (see below).
 *
 * Since 1.13 the default app's app id, client id and client secret come from {@see SlackAppConfigProviderInterface}
 * (the Slack settings section, else the configuration, as a unit) and are resolved again on every call; the other
 * apps keep their configured values.
 */
final readonly class SlackAppRegistry
{
    /**
     * @param string $defaultApp `default_app`
     * @param array<string, array{app_id: string|null, signing_secret: string|null, client_id?: string|null, client_secret?: string|null}> $apps processed `apps`
     * @param SlackInstallationStoreInterface $store installation store
     * @param SlackAppConfigProviderInterface|null $defaultAppConfig credentials of the default app (1.13; null: the
     *                                                               configured values)
     */
    public function __construct(
        public string $defaultApp,
        private array $apps,
        private SlackInstallationStoreInterface $store,
        private ?SlackAppConfigProviderInterface $defaultAppConfig = null,
    ) {
    }

    /**
     * Whether the app is configured.
     */
    public function has(string $app): bool
    {
        return array_key_exists($app, $this->apps);
    }

    /**
     * Configured app names.
     *
     * @return list<string>
     */
    public function names(): array
    {
        return array_keys($this->apps);
    }

    /**
     * The app's credentials (app id, client id, client secret) for a use happening now, with their source: the
     * default app's from {@see SlackAppConfigProviderInterface}, another app's from the configuration. An unknown
     * app has none.
     */
    public function config(string $app): SlackAppConfig
    {
        if ($app === $this->defaultApp && $this->defaultAppConfig instanceof SlackAppConfigProviderInterface) {
            return $this->defaultAppConfig->current();
        }
        $configured = $this->apps[$app] ?? [];

        return (new SlackAppConfigProvider(
            appId: $this->string($configured['app_id'] ?? null),
            clientId: $this->string($configured['client_id'] ?? null),
            clientSecret: $this->string($configured['client_secret'] ?? null),
        ))->current();
    }

    /**
     * The app id that `api_app_id` must match, or null.
     */
    public function appId(string $app): ?string
    {
        return $this->config($app)->appId;
    }

    /**
     * The app's OAuth client id, or null.
     */
    public function clientId(string $app): ?string
    {
        return $this->config($app)->clientId;
    }

    /**
     * The app's OAuth client secret, or null when it is missing or malformed.
     */
    public function clientSecret(string $app): ?SlackSecret
    {
        return $this->config($app)->clientSecret;
    }

    /**
     * Whether "Add to Slack" can run for the app: app id, client id and client secret are set (from one source).
     */
    public function canInstall(string $app): bool
    {
        return $this->config($app)->isOAuthReady();
    }

    /**
     * The app's signing secret: configuration first, then the store.
     */
    public function signingSecret(string $app): ?SlackSecret
    {
        if (!$this->has($app)) {
            return null;
        }

        return SlackSecret::trySigningSecret($this->apps[$app]['signing_secret'] ?? null) ?? $this->store->findSigningSecret($app);
    }

    private function string(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }
}
