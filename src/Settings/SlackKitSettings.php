<?php

declare(strict_types=1);

namespace Nowo\SlackKitBundle\Settings;

use function array_filter;
use function array_keys;

/**
 * Declared settings of the bundle (1.10, REQ-RUNTIME-004 rule 5), the same list as the table in
 * docs/CONFIGURATION.md.
 *
 * - `source: port`: runtime settings served by {@see SlackKitConfigProviderInterface}; they may come from the
 *   database (`env_only` false). `key` is the Instance Settings field name (section {@see self::SECTION}).
 * - `source: installation_store`: a Slack credential that may come from the encrypted installation store
 *   (`SlackInstallationStoreInterface`, the `slack` Instance Settings section by default) when the configuration
 *   leaves it null (`env_only` false, `secret` true).
 * - `source: settings_section` (1.13): the default app's `app_id`, `client_id` and `client_secret`, from the Slack
 *   settings section (`client_secret` encrypted, write-only) else from the configuration, as a unit (`db_then_env`,
 *   {@see SlackAppConfigProviderInterface}); other apps keep their configured values.
 * - `source: config`: env-only settings (`env_only` true): compile-time wiring, security controls and system signing
 *   keys, read from the bundle configuration when the container is built and never from the database. `key` is the
 *   configuration path.
 *
 * `config` is the `nowo_slack_kit` configuration path (`<name>` is an app name); `env` is the environment variable
 * the recipe uses (null when the host chooses it in its YAML).
 */
final class SlackKitSettings
{
    /** Instance Settings section name of the runtime settings (key prefix `slack_kit.`). */
    public const SECTION = 'slack_kit';

    public const DEFAULT_LOCALE             = 'default_locale';
    public const API_TIMEOUT                = 'api_timeout';
    public const API_MAX_DURATION           = 'api_max_duration';
    public const API_MAX_RESPONSE_BYTES     = 'api_max_response_bytes';
    public const RATE_LIMIT_MAX_RETRY_AFTER = 'rate_limit_max_retry_after';
    public const RATE_LIMIT_MAX_ATTEMPTS    = 'rate_limit_max_attempts';
    public const CHANNELS_CACHE_TTL         = 'channels_cache_ttl';
    public const CHANNELS_MAX_PAGES         = 'channels_max_pages';

    /** {@see self::SETTINGS} `source` of the settings served by {@see SlackKitConfigProviderInterface}. */
    public const SOURCE_PORT = 'port';

    /** {@see self::SETTINGS} `source` of the Slack credentials the installation store may hold. */
    public const SOURCE_INSTALLATION_STORE = 'installation_store';

    /** {@see self::SETTINGS} `source` of the default app's credentials (1.13, {@see SlackAppConfigProviderInterface}). */
    public const SOURCE_SETTINGS_SECTION = 'settings_section';

    /** {@see self::SETTINGS} `source` of the env-only settings. */
    public const SOURCE_CONFIG = 'config';

    /**
     * Every setting of the `nowo_slack_kit` configuration: type, default, secret, env_only, source, configuration
     * path and environment variable.
     *
     * @var array<string, array{type: string, default: bool|float|int|list<string>|string|null, secret: bool, env_only: bool, source: string, config: string, env: string|null}>
     */
    public const SETTINGS = [
        // Runtime settings (REQ-RUNTIME-004): from the bundle configuration or, when the host opts in, the database.
        self::DEFAULT_LOCALE             => ['type' => 'string', 'default' => SlackKitConfig::DEFAULT_LOCALE, 'secret' => false, 'env_only' => false, 'source' => self::SOURCE_PORT, 'config' => 'default_locale', 'env' => null],
        self::API_TIMEOUT                => ['type' => 'float', 'default' => SlackKitConfig::DEFAULT_API_TIMEOUT, 'secret' => false, 'env_only' => false, 'source' => self::SOURCE_PORT, 'config' => 'api.timeout', 'env' => null],
        self::API_MAX_DURATION           => ['type' => 'float', 'default' => SlackKitConfig::DEFAULT_API_MAX_DURATION, 'secret' => false, 'env_only' => false, 'source' => self::SOURCE_PORT, 'config' => 'api.max_duration', 'env' => null],
        self::API_MAX_RESPONSE_BYTES     => ['type' => 'int', 'default' => SlackKitConfig::DEFAULT_API_MAX_RESPONSE_BYTES, 'secret' => false, 'env_only' => false, 'source' => self::SOURCE_PORT, 'config' => 'api.max_response_bytes', 'env' => null],
        self::RATE_LIMIT_MAX_RETRY_AFTER => ['type' => 'int', 'default' => SlackKitConfig::DEFAULT_MAX_RETRY_AFTER, 'secret' => false, 'env_only' => false, 'source' => self::SOURCE_PORT, 'config' => 'rate_limit.max_retry_after', 'env' => null],
        self::RATE_LIMIT_MAX_ATTEMPTS    => ['type' => 'int', 'default' => SlackKitConfig::DEFAULT_MAX_ATTEMPTS, 'secret' => false, 'env_only' => false, 'source' => self::SOURCE_PORT, 'config' => 'rate_limit.max_attempts', 'env' => null],
        self::CHANNELS_CACHE_TTL         => ['type' => 'int', 'default' => SlackKitConfig::DEFAULT_CHANNELS_CACHE_TTL, 'secret' => false, 'env_only' => false, 'source' => self::SOURCE_PORT, 'config' => 'channels.cache_ttl', 'env' => null],
        self::CHANNELS_MAX_PAGES         => ['type' => 'int', 'default' => SlackKitConfig::DEFAULT_CHANNELS_MAX_PAGES, 'secret' => false, 'env_only' => false, 'source' => self::SOURCE_PORT, 'config' => 'channels.max_pages', 'env' => null],

        // Slack credential that the encrypted installation store may hold (configuration first, then the store).
        'apps.<name>.signing_secret' => ['type' => 'string', 'default' => null, 'secret' => true, 'env_only' => false, 'source' => self::SOURCE_INSTALLATION_STORE, 'config' => 'apps.<name>.signing_secret', 'env' => 'SLACK_SIGNING_SECRET'],

        // 1.13: the default app's credentials, Slack settings section then configuration, as a unit (db_then_env).
        'apps.<name>.app_id'        => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => false, 'source' => self::SOURCE_SETTINGS_SECTION, 'config' => 'apps.<name>.app_id', 'env' => null],
        'apps.<name>.client_id'     => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => false, 'source' => self::SOURCE_SETTINGS_SECTION, 'config' => 'apps.<name>.client_id', 'env' => null],
        'apps.<name>.client_secret' => ['type' => 'string', 'default' => null, 'secret' => true, 'env_only' => false, 'source' => self::SOURCE_SETTINGS_SECTION, 'config' => 'apps.<name>.client_secret', 'env' => 'SLACK_CLIENT_SECRET'],

        // Env-only (rule 6): wiring and existence switches.
        'runtime_settings.source'              => ['type' => 'string', 'default' => 'config', 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'runtime_settings.source', 'env' => null],
        'http_client'                          => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'http_client', 'env' => null],
        'default_app'                          => ['type' => 'string', 'default' => 'default', 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'default_app', 'env' => null],
        'credentials.store'                    => ['type' => 'string', 'default' => 'instance_settings', 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'credentials.store', 'env' => null],
        'credentials.settings_section'         => ['type' => 'string', 'default' => 'slack', 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'credentials.settings_section', 'env' => null],
        'installations.binding_store'          => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'installations.binding_store', 'env' => null],
        'installations.actor_filter'           => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'installations.actor_filter', 'env' => null],
        'installations.oauth.enabled'          => ['type' => 'bool', 'default' => false, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'installations.oauth.enabled', 'env' => null],
        'installations.oauth.authorizer'       => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'installations.oauth.authorizer', 'env' => null],
        'installations.oauth.account_resolver' => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'installations.oauth.account_resolver', 'env' => null],
        'installations.oauth.return_route'     => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'installations.oauth.return_route', 'env' => null],
        'ingress.enabled'                      => ['type' => 'bool', 'default' => true, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'ingress.enabled', 'env' => null],
        'ingress.prefix'                       => ['type' => 'string', 'default' => '/slack', 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'ingress.prefix', 'env' => null],
        'ingress.interactions_path'            => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'ingress.interactions_path', 'env' => null],
        'ingress.events_path'                  => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'ingress.events_path', 'env' => null],
        'ingress.events_enabled'               => ['type' => 'bool', 'default' => false, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'ingress.events_enabled', 'env' => null],
        'ingress.replay_lock_factory'          => ['type' => 'string', 'default' => 'lock.factory', 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'ingress.replay_lock_factory', 'env' => null],
        'ingress.signing_secret_resolver'      => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'ingress.signing_secret_resolver', 'env' => null],
        'ingress.link_unfurl_resolver'         => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'ingress.link_unfurl_resolver', 'env' => null],
        'ingress.async'                        => ['type' => 'bool', 'default' => false, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'ingress.async', 'env' => null],
        'ingress.transport'                    => ['type' => 'string', 'default' => 'async', 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'ingress.transport', 'env' => null],
        'interactions.legacy_value_key'        => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'interactions.legacy_value_key', 'env' => null],
        'interactions.legacy_action_map'       => ['type' => 'map', 'default' => [], 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'interactions.legacy_action_map', 'env' => null],
        'linking.enabled'                      => ['type' => 'bool', 'default' => false, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'linking.enabled', 'env' => null],
        'linking.identity_store'               => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'linking.identity_store', 'env' => null],
        'linking.account_resolver'             => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'linking.account_resolver', 'env' => null],
        'linking.return_route'                 => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'linking.return_route', 'env' => null],
        'linking.rate_limiter_cache_pool'      => ['type' => 'string', 'default' => 'cache.app', 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'linking.rate_limiter_cache_pool', 'env' => null],
        'linking.from_click.enabled'           => ['type' => 'bool', 'default' => false, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'linking.from_click.enabled', 'env' => null],
        'linking.from_click.email_checker'     => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'linking.from_click.email_checker', 'env' => null],
        'linking.from_click.manage_route'      => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'linking.from_click.manage_route', 'env' => null],
        'linking.from_click.layout'            => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'linking.from_click.layout', 'env' => null],
        'test_connection.enabled'              => ['type' => 'bool', 'default' => true, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'test_connection.enabled', 'env' => null],
        'channels.cache_pool'                  => ['type' => 'string', 'default' => 'cache.app', 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'channels.cache_pool', 'env' => null],
        'notifier.enabled'                     => ['type' => 'bool', 'default' => false, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'notifier.enabled', 'env' => null],
        'ui.prefix'                            => ['type' => 'string', 'default' => '/slack-kit', 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'ui.prefix', 'env' => null],
        'health.enabled'                       => ['type' => 'bool', 'default' => true, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'health.enabled', 'env' => null],
        'health.connection'                    => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'health.connection', 'env' => null],
        'health.table'                         => ['type' => 'string', 'default' => 'slack_kit_credential_health', 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'health.table', 'env' => null],
        'health.manage_route'                  => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'health.manage_route', 'env' => null],
        'health.manage_route_parameters'       => ['type' => 'map', 'default' => [], 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'health.manage_route_parameters', 'env' => null],

        // Env-only (rule 6): security controls.
        'installations.own_app_actors'              => ['type' => 'bool', 'default' => false, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'installations.own_app_actors', 'env' => null],
        'installations.oauth.scopes'                => ['type' => 'list', 'default' => ['chat:write', 'channels:read', 'groups:read', 'users:read'], 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'installations.oauth.scopes', 'env' => null],
        'installations.oauth.optional_scopes'       => ['type' => 'list', 'default' => [], 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'installations.oauth.optional_scopes', 'env' => null],
        'installations.oauth.state_ttl'             => ['type' => 'int', 'default' => 600, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'installations.oauth.state_ttl', 'env' => null],
        'ingress.max_body_bytes'                    => ['type' => 'int', 'default' => 1_048_576, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'ingress.max_body_bytes', 'env' => null],
        'ingress.max_skew_seconds'                  => ['type' => 'int', 'default' => 300, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'ingress.max_skew_seconds', 'env' => null],
        'ingress.max_secret_candidates'             => ['type' => 'int', 'default' => 2, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'ingress.max_secret_candidates', 'env' => null],
        'ingress.resolver_actors'                   => ['type' => 'bool', 'default' => false, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'ingress.resolver_actors', 'env' => null],
        'interactions.value_ttl'                    => ['type' => 'string', 'default' => 'P30D', 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'interactions.value_ttl', 'env' => null],
        'interactions.previous_secrets'             => ['type' => 'list', 'default' => [], 'secret' => true, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'interactions.previous_secrets', 'env' => null],
        'interactions.legacy_until'                 => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'interactions.legacy_until', 'env' => 'SLACK_LEGACY_UNTIL'],
        'linking.claim_ttl'                         => ['type' => 'string', 'default' => 'PT24H', 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'linking.claim_ttl', 'env' => null],
        'linking.confirmation_ttl'                  => ['type' => 'string', 'default' => 'PT24H', 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'linking.confirmation_ttl', 'env' => null],
        'linking.email_lookup'                      => ['type' => 'bool', 'default' => false, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'linking.email_lookup', 'env' => null],
        'linking.claim_per_account.limit'           => ['type' => 'int', 'default' => 10, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'linking.claim_per_account.limit', 'env' => null],
        'linking.claim_per_account.interval'        => ['type' => 'string', 'default' => '1 hour', 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'linking.claim_per_account.interval', 'env' => null],
        'linking.email_lookup_per_account.limit'    => ['type' => 'int', 'default' => 5, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'linking.email_lookup_per_account.limit', 'env' => null],
        'linking.email_lookup_per_account.interval' => ['type' => 'string', 'default' => '1 hour', 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'linking.email_lookup_per_account.interval', 'env' => null],
        'linking.confirmation_per_account.limit'    => ['type' => 'int', 'default' => 3, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'linking.confirmation_per_account.limit', 'env' => null],
        'linking.confirmation_per_account.interval' => ['type' => 'string', 'default' => '1 hour', 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'linking.confirmation_per_account.interval', 'env' => null],
        'linking.confirmation_per_target.limit'     => ['type' => 'int', 'default' => 3, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'linking.confirmation_per_target.limit', 'env' => null],
        'linking.confirmation_per_target.interval'  => ['type' => 'string', 'default' => '1 hour', 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'linking.confirmation_per_target.interval', 'env' => null],
        'linking.from_click.ttl'                    => ['type' => 'int', 'default' => 600, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'linking.from_click.ttl', 'env' => null],
        'linking.from_click.allow_http'             => ['type' => 'bool', 'default' => false, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'linking.from_click.allow_http', 'env' => null],
        'linking.from_click.rate_limit.limit'       => ['type' => 'int', 'default' => 10, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'linking.from_click.rate_limit.limit', 'env' => null],
        'linking.from_click.rate_limit.interval'    => ['type' => 'string', 'default' => '1 hour', 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'linking.from_click.rate_limit.interval', 'env' => null],
        'test_connection.rate_limit.limit'          => ['type' => 'int', 'default' => 5, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'test_connection.rate_limit.limit', 'env' => null],
        'test_connection.rate_limit.interval'       => ['type' => 'string', 'default' => '1 minute', 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'test_connection.rate_limit.interval', 'env' => null],
    ];

    /**
     * The declared settings (same as {@see self::SETTINGS}), for a host settings screen or a generic seed.
     *
     * @return array<string, array{type: string, default: bool|float|int|list<string>|string|null, secret: bool, env_only: bool, source: string, config: string, env: string|null}>
     */
    public static function settings(): array
    {
        return self::SETTINGS;
    }

    /**
     * Keys served by {@see SlackKitConfigProviderInterface} (the settings that may come from the database through
     * the port).
     *
     * @return list<string>
     */
    public static function runtimeKeys(): array
    {
        return array_keys(array_filter(self::SETTINGS, static fn (array $s): bool => $s['source'] === self::SOURCE_PORT));
    }
}
