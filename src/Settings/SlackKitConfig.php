<?php

declare(strict_types=1);

namespace Nowo\SlackKitBundle\Settings;

use Nowo\SlackKitBundle\Api\ApiPolicy;

use function is_finite;
use function max;
use function min;
use function preg_match;

/**
 * Effective runtime settings returned by {@see SlackKitConfigProviderInterface} (1.10, REQ-RUNTIME-004).
 *
 * The bundle validates and clamps here every value it receives from a provider (rule 9, a provider is never
 * trusted): numbers are clamped to the ranges of the `nowo_slack_kit` configuration (a non-finite float falls back
 * to the default). The locale given to the constructor is passed through as the 1.9 configuration did (only an empty
 * one becomes the default, audit ZJP-L1: `en_US.UTF-8` in a host configuration keeps working); a locale that comes
 * from the database goes through {@see self::with()} or {@see self::isLocale()}, which accept only
 * {@see self::LOCALE_PATTERN}. None of these settings deletes data or
 * controls security: the security controls of the bundle are env-only ({@see SlackKitSettings}).
 */
final readonly class SlackKitConfig
{
    public const DEFAULT_LOCALE = 'en';

    /** Locale shape accepted from a provider: `en`, `es`, `pt_BR`, `zh-Hant`… */
    public const LOCALE_PATTERN = '/^[a-z]{2,3}(?:[_-][A-Za-z0-9]{2,8}){0,2}$/D';

    public const DEFAULT_API_TIMEOUT = 5.0;
    public const MIN_API_TIMEOUT     = 1.0;
    public const MAX_API_TIMEOUT     = 30.0;

    public const DEFAULT_API_MAX_DURATION = 10.0;
    public const MIN_API_MAX_DURATION     = 1.0;
    public const MAX_API_MAX_DURATION     = 30.0;

    public const DEFAULT_API_MAX_RESPONSE_BYTES = 1_048_576;
    public const MIN_API_MAX_RESPONSE_BYTES     = 65_536;
    public const MAX_API_MAX_RESPONSE_BYTES     = 8_388_608;

    public const DEFAULT_MAX_RETRY_AFTER = 300;
    public const MIN_MAX_RETRY_AFTER     = 1;
    public const MAX_MAX_RETRY_AFTER     = 3600;

    public const DEFAULT_MAX_ATTEMPTS = 3;
    public const MIN_MAX_ATTEMPTS     = 1;
    public const MAX_MAX_ATTEMPTS     = 20;

    public const DEFAULT_CHANNELS_CACHE_TTL = 120;
    public const MIN_CHANNELS_CACHE_TTL     = 0;
    public const MAX_CHANNELS_CACHE_TTL     = 3600;

    public const DEFAULT_CHANNELS_MAX_PAGES = 10;
    public const MIN_CHANNELS_MAX_PAGES     = 1;
    public const MAX_CHANNELS_MAX_PAGES     = 50;

    /** Seconds added to `api.max_duration` for the link-from-click confirmation locks (longer than one Slack call). */
    public const LOCK_MARGIN = 10.0;

    public string $defaultLocale;
    public float $apiTimeout;
    public float $apiMaxDuration;
    public int $apiMaxResponseBytes;
    public int $maxRetryAfter;
    public int $maxAttempts;
    public int $channelsCacheTtl;
    public int $channelsMaxPages;

    /**
     * Every number is clamped to its documented range (see the class constants); an empty locale becomes the default.
     */
    public function __construct(
        string $defaultLocale = self::DEFAULT_LOCALE,
        float $apiTimeout = self::DEFAULT_API_TIMEOUT,
        float $apiMaxDuration = self::DEFAULT_API_MAX_DURATION,
        int $apiMaxResponseBytes = self::DEFAULT_API_MAX_RESPONSE_BYTES,
        int $maxRetryAfter = self::DEFAULT_MAX_RETRY_AFTER,
        int $maxAttempts = self::DEFAULT_MAX_ATTEMPTS,
        int $channelsCacheTtl = self::DEFAULT_CHANNELS_CACHE_TTL,
        int $channelsMaxPages = self::DEFAULT_CHANNELS_MAX_PAGES,
    ) {
        $this->defaultLocale       = $defaultLocale !== '' ? $defaultLocale : self::DEFAULT_LOCALE;
        $this->apiTimeout          = self::clampFloat($apiTimeout, self::MIN_API_TIMEOUT, self::MAX_API_TIMEOUT, self::DEFAULT_API_TIMEOUT);
        $this->apiMaxDuration      = self::clampFloat($apiMaxDuration, self::MIN_API_MAX_DURATION, self::MAX_API_MAX_DURATION, self::DEFAULT_API_MAX_DURATION);
        $this->apiMaxResponseBytes = self::clampInt($apiMaxResponseBytes, self::MIN_API_MAX_RESPONSE_BYTES, self::MAX_API_MAX_RESPONSE_BYTES);
        $this->maxRetryAfter       = self::clampInt($maxRetryAfter, self::MIN_MAX_RETRY_AFTER, self::MAX_MAX_RETRY_AFTER);
        $this->maxAttempts         = self::clampInt($maxAttempts, self::MIN_MAX_ATTEMPTS, self::MAX_MAX_ATTEMPTS);
        $this->channelsCacheTtl    = self::clampInt($channelsCacheTtl, self::MIN_CHANNELS_CACHE_TTL, self::MAX_CHANNELS_CACHE_TTL);
        $this->channelsMaxPages    = self::clampInt($channelsMaxPages, self::MIN_CHANNELS_MAX_PAGES, self::MAX_CHANNELS_MAX_PAGES);
    }

    /**
     * A copy with the given values over these ones (the database overlay): null keeps the current value, and so does a
     * locale that does not match {@see self::LOCALE_PATTERN}.
     */
    public function with(
        ?string $defaultLocale = null,
        ?float $apiTimeout = null,
        ?float $apiMaxDuration = null,
        ?int $apiMaxResponseBytes = null,
        ?int $maxRetryAfter = null,
        ?int $maxAttempts = null,
        ?int $channelsCacheTtl = null,
        ?int $channelsMaxPages = null,
    ): self {
        return new self(
            $defaultLocale !== null && self::isLocale($defaultLocale) ? $defaultLocale : $this->defaultLocale,
            $apiTimeout ?? $this->apiTimeout,
            $apiMaxDuration ?? $this->apiMaxDuration,
            $apiMaxResponseBytes ?? $this->apiMaxResponseBytes,
            $maxRetryAfter ?? $this->maxRetryAfter,
            $maxAttempts ?? $this->maxAttempts,
            $channelsCacheTtl ?? $this->channelsCacheTtl,
            $channelsMaxPages ?? $this->channelsMaxPages,
        );
    }

    /**
     * Transport limits of a Slack call made now.
     */
    public function apiPolicy(): ApiPolicy
    {
        return new ApiPolicy($this->apiTimeout, $this->apiMaxDuration, $this->apiMaxResponseBytes, $this->maxRetryAfter);
    }

    /**
     * Lifetime of the link-from-click confirmation locks: `api.max_duration` + {@see self::LOCK_MARGIN}.
     */
    public function lockTtl(): float
    {
        return $this->apiMaxDuration + self::LOCK_MARGIN;
    }

    /**
     * Whether the value is a locale the bundle accepts from a provider.
     */
    public static function isLocale(string $value): bool
    {
        return preg_match(self::LOCALE_PATTERN, $value) === 1;
    }

    private static function clampFloat(float $value, float $min, float $max, float $default): float
    {
        return is_finite($value) ? max($min, min($max, $value)) : $default;
    }

    private static function clampInt(int $value, int $min, int $max): int
    {
        return max($min, min($max, $value));
    }
}
