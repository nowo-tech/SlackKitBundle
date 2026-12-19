<?php

declare(strict_types=1);

namespace Nowo\SlackKitBundle\Settings;

use Nowo\InstanceSettingsBundle\Settings\InstanceSettingsInterface;
use Nowo\SlackKitBundle\Support\ExceptionClass;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * {@see SlackKitConfigProviderInterface} over the `slack_kit` Instance Settings section
 * ({@see SlackKitRuntimeSettingsSection}); every field left empty falls back to the bundle configuration
 * ({@see ConfiguredSlackKitConfigProvider}). Selected with `runtime_settings.source: instance_settings`.
 *
 * Only the runtime keys of {@see SlackKitSettings::runtimeKeys()} are read: an env-only setting is never taken from
 * the database. Every value goes through the clamps of {@see SlackKitConfig}.
 *
 * Reads the store on every call and keeps nothing (Instance Settings memoizes per request and clears its memo when a
 * section is saved), so a saved value applies to the next use, in FPM and in worker mode. A store that cannot be read
 * never breaks a Slack call: the bundle configuration applies and a warning without any value is logged.
 */
final readonly class InstanceSettingsSlackKitConfigProvider implements SlackKitConfigProviderInterface
{
    /**
     * @param InstanceSettingsInterface $settings Instance Settings (the `slack_kit` section)
     * @param SlackKitConfigProviderInterface $fallback bundle configuration ({@see ConfiguredSlackKitConfigProvider})
     * @param LoggerInterface|null $logger warnings without any stored value
     */
    public function __construct(
        private InstanceSettingsInterface $settings,
        private SlackKitConfigProviderInterface $fallback,
        private ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * Stored values over the bundle configuration.
     */
    public function current(): SlackKitConfig
    {
        $fallback = $this->fallback->current();

        try {
            $locale = $this->settings->getString($this->key(SlackKitSettings::DEFAULT_LOCALE));
            if ($locale !== null && $locale !== '' && !SlackKitConfig::isLocale($locale)) {
                // Say why the stored value is not used, without the value.
                $this->logger?->warning('Slack Kit: the stored slack_kit.default_locale is not a valid locale and is ignored; using the configured default_locale.');
                $locale = null;
            }

            return $fallback->with(
                defaultLocale: $locale,
                apiTimeout: $this->settings->getFloat($this->key(SlackKitSettings::API_TIMEOUT)),
                apiMaxDuration: $this->settings->getFloat($this->key(SlackKitSettings::API_MAX_DURATION)),
                apiMaxResponseBytes: $this->settings->getInt($this->key(SlackKitSettings::API_MAX_RESPONSE_BYTES)),
                maxRetryAfter: $this->settings->getInt($this->key(SlackKitSettings::RATE_LIMIT_MAX_RETRY_AFTER)),
                maxAttempts: $this->settings->getInt($this->key(SlackKitSettings::RATE_LIMIT_MAX_ATTEMPTS)),
                channelsCacheTtl: $this->settings->getInt($this->key(SlackKitSettings::CHANNELS_CACHE_TTL)),
                channelsMaxPages: $this->settings->getInt($this->key(SlackKitSettings::CHANNELS_MAX_PAGES)),
            );
        } catch (Throwable $e) {
            // The exception class only: a store error message is not needed and could quote a value.
            $this->logger?->warning('Slack Kit settings could not be read from the instance settings ({exception_class}); using the bundle configuration.', ['exception_class' => ExceptionClass::of($e)]);

            return $fallback;
        }
    }

    private function key(string $field): string
    {
        return SlackKitSettings::SECTION . '.' . $field;
    }
}
