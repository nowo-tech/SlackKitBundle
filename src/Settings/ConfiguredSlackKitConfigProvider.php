<?php

declare(strict_types=1);

namespace Nowo\SlackKitBundle\Settings;

/**
 * {@see SlackKitConfigProviderInterface} that reads only the bundle configuration (and the `%env()%` values in it):
 * the 1.9 behaviour, and the default unless the host opts in to `runtime_settings.source: instance_settings` or
 * aliases the port to its own provider.
 *
 * The values are fixed for the process (they come from env and YAML), so the provider builds its settings once.
 * Immutable and stateless: worker-safe.
 */
final readonly class ConfiguredSlackKitConfigProvider implements SlackKitConfigProviderInterface
{
    private SlackKitConfig $config;

    /**
     * @param string $defaultLocale `default_locale`
     * @param float $apiTimeout `api.timeout`
     * @param float $apiMaxDuration `api.max_duration`
     * @param int $apiMaxResponseBytes `api.max_response_bytes`
     * @param int $maxRetryAfter `rate_limit.max_retry_after`
     * @param int $maxAttempts `rate_limit.max_attempts`
     * @param int $channelsCacheTtl `channels.cache_ttl`
     * @param int $channelsMaxPages `channels.max_pages`
     */
    public function __construct(
        string $defaultLocale = SlackKitConfig::DEFAULT_LOCALE,
        float $apiTimeout = SlackKitConfig::DEFAULT_API_TIMEOUT,
        float $apiMaxDuration = SlackKitConfig::DEFAULT_API_MAX_DURATION,
        int $apiMaxResponseBytes = SlackKitConfig::DEFAULT_API_MAX_RESPONSE_BYTES,
        int $maxRetryAfter = SlackKitConfig::DEFAULT_MAX_RETRY_AFTER,
        int $maxAttempts = SlackKitConfig::DEFAULT_MAX_ATTEMPTS,
        int $channelsCacheTtl = SlackKitConfig::DEFAULT_CHANNELS_CACHE_TTL,
        int $channelsMaxPages = SlackKitConfig::DEFAULT_CHANNELS_MAX_PAGES,
    ) {
        $this->config = new SlackKitConfig($defaultLocale, $apiTimeout, $apiMaxDuration, $apiMaxResponseBytes, $maxRetryAfter, $maxAttempts, $channelsCacheTtl, $channelsMaxPages);
    }

    /**
     * The configured settings.
     */
    public function current(): SlackKitConfig
    {
        return $this->config;
    }
}
