<?php

declare(strict_types=1);

namespace Nowo\SlackKitBundle\Settings;

use Nowo\InstanceSettingsBundle\Section\AbstractSettingsSection;
use Nowo\InstanceSettingsBundle\Section\SettingField;
use Nowo\SlackKitBundle\NowoSlackKitBundle;
use Symfony\Component\Validator\Constraints\Range;
use Symfony\Component\Validator\Constraints\Regex;

/**
 * The `slack_kit` Instance Settings section (1.10, REQ-RUNTIME-004): the runtime settings of
 * {@see SlackKitSettings} that may come from the database. Registered only with
 * `runtime_settings.source: instance_settings`. Every field left empty falls back to the bundle configuration
 * ({@see InstanceSettingsSlackKitConfigProvider}). The ranges match the clamps of {@see SlackKitConfig}.
 */
final class SlackKitRuntimeSettingsSection extends AbstractSettingsSection
{
    /**
     * `slack_kit`.
     */
    public function getName(): string
    {
        return SlackKitSettings::SECTION;
    }

    /**
     * Title key.
     */
    public function getLabel(): string
    {
        return 'settings.slack_kit.label';
    }

    /**
     * `NowoSlackKitBundle`.
     */
    public function getTranslationDomain(): string
    {
        return NowoSlackKitBundle::TRANSLATION_DOMAIN;
    }

    /**
     * Intro key.
     */
    public function getIntro(): string
    {
        return 'settings.slack_kit.intro';
    }

    /**
     * UiKit icon.
     */
    public function getIcon(): string
    {
        return 'tabler:adjustments';
    }

    /**
     * Fields in form order.
     *
     * @return iterable<SettingField>
     */
    public function getFields(): iterable
    {
        yield SettingField::string(SlackKitSettings::DEFAULT_LOCALE, null, 'settings.slack_kit.default_locale', 'settings.slack_kit.default_locale_help', constraints: [
            new Regex(pattern: SlackKitConfig::LOCALE_PATTERN, message: 'A locale such as en, es or pt_BR.'),
        ]);
        yield SettingField::float(SlackKitSettings::API_TIMEOUT, null, 'settings.slack_kit.api_timeout', constraints: [new Range(min: SlackKitConfig::MIN_API_TIMEOUT, max: SlackKitConfig::MAX_API_TIMEOUT)]);
        yield SettingField::float(SlackKitSettings::API_MAX_DURATION, null, 'settings.slack_kit.api_max_duration', constraints: [new Range(min: SlackKitConfig::MIN_API_MAX_DURATION, max: SlackKitConfig::MAX_API_MAX_DURATION)]);
        yield SettingField::int(SlackKitSettings::API_MAX_RESPONSE_BYTES, null, 'settings.slack_kit.api_max_response_bytes', constraints: [new Range(min: SlackKitConfig::MIN_API_MAX_RESPONSE_BYTES, max: SlackKitConfig::MAX_API_MAX_RESPONSE_BYTES)]);
        yield SettingField::int(SlackKitSettings::RATE_LIMIT_MAX_RETRY_AFTER, null, 'settings.slack_kit.rate_limit_max_retry_after', constraints: [new Range(min: SlackKitConfig::MIN_MAX_RETRY_AFTER, max: SlackKitConfig::MAX_MAX_RETRY_AFTER)]);
        yield SettingField::int(SlackKitSettings::RATE_LIMIT_MAX_ATTEMPTS, null, 'settings.slack_kit.rate_limit_max_attempts', constraints: [new Range(min: SlackKitConfig::MIN_MAX_ATTEMPTS, max: SlackKitConfig::MAX_MAX_ATTEMPTS)]);
        yield SettingField::int(SlackKitSettings::CHANNELS_CACHE_TTL, null, 'settings.slack_kit.channels_cache_ttl', constraints: [new Range(min: SlackKitConfig::MIN_CHANNELS_CACHE_TTL, max: SlackKitConfig::MAX_CHANNELS_CACHE_TTL)]);
        yield SettingField::int(SlackKitSettings::CHANNELS_MAX_PAGES, null, 'settings.slack_kit.channels_max_pages', constraints: [new Range(min: SlackKitConfig::MIN_CHANNELS_MAX_PAGES, max: SlackKitConfig::MAX_CHANNELS_MAX_PAGES)]);
    }
}
