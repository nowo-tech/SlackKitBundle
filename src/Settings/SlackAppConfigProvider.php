<?php

declare(strict_types=1);

namespace Nowo\SlackKitBundle\Settings;

use Nowo\InstanceSettingsBundle\Settings\InstanceSettingsInterface;
use Nowo\SlackKitBundle\Security\SlackSecret;
use Nowo\SlackKitBundle\Support\ExceptionClass;
use Psr\Log\LoggerInterface;
use SensitiveParameter;
use Throwable;

use function is_string;
use function preg_match;
use function trim;

/**
 * Default {@see SlackAppConfigProviderInterface} (1.13): the default app's `app_id`, `client_id` and `client_secret`
 * from the Slack settings section (`client_secret` encrypted, write-only), else from the bundle configuration, as a
 * unit (`db_then_env`, see {@see SlackAppConfig}).
 *
 * Without a settings section (no InstanceSettings, or a host store without `credentials.settings_section: true`) the
 * configuration is the only source. The configured values are the processed `apps.<default_app>` values: an
 * `%env()%` placeholder is resolved by the container when this service is created, never when the container is
 * compiled. The section is read on every call and nothing is kept (worker-safe). A section that cannot be read gives
 * "not configured" ({@see SlackAppConfig::$incomplete}) and a warning with the exception class only: the configuration
 * is not used in its place, because the section may hold another app's credentials.
 */
final readonly class SlackAppConfigProvider implements SlackAppConfigProviderInterface
{
    /** Section field of the Slack app id (plain). */
    public const APP_ID = 'app_id';

    /** Section field of the OAuth client id (plain). */
    public const CLIENT_ID = 'client_id';

    /** Section field of the OAuth client secret (encrypted secret, write-only). */
    public const CLIENT_SECRET = 'client_secret';

    /** Slack app id format (`A` followed by capital letters and digits), same as the grant check. */
    public const APP_ID_PATTERN = '/^A[A-Z0-9]{2,30}$/';

    /** OAuth client id format accepted from the section (Slack issues `<digits>.<digits>`). */
    public const CLIENT_ID_PATTERN = '/^[0-9]{1,30}\.[0-9]{1,30}$/';

    /** The configured client secret (1.13.1: kept only as a {@see SlackSecret}, so a dump never shows it; null when missing or malformed). */
    private ?SlackSecret $clientSecret;

    /** Whether a client secret is configured at all (a malformed one still makes the configuration the source, as in 1.12). */
    private bool $clientSecretConfigured;

    /**
     * @param InstanceSettingsInterface|null $settings Instance Settings holding the Slack section (null: configuration only)
     * @param string $section Slack section name (`slack`, or `credentials.settings_section`)
     * @param string|null $appId configured `apps.<default_app>.app_id`
     * @param string|null $clientId configured `apps.<default_app>.client_id`
     * @param string|null $clientSecret configured `apps.<default_app>.client_secret` (an `%env()%` value)
     * @param LoggerInterface|null $logger `slack` channel (an unreadable section; never a value)
     */
    public function __construct(
        private ?InstanceSettingsInterface $settings = null,
        private string $section = 'slack',
        private ?string $appId = null,
        private ?string $clientId = null,
        #[SensitiveParameter]
        ?string $clientSecret = null,
        private ?LoggerInterface $logger = null,
    ) {
        $this->clientSecretConfigured = $this->text($clientSecret) !== null;
        $this->clientSecret           = SlackSecret::tryClientSecret($clientSecret);
    }

    /**
     * The section's set when it holds any of the three values, else the configured set.
     */
    public function current(): SlackAppConfig
    {
        if ($this->settings instanceof InstanceSettingsInterface) {
            try {
                $appId    = $this->text($this->settings->getString($this->section . '.' . self::APP_ID));
                $clientId = $this->text($this->settings->getString($this->section . '.' . self::CLIENT_ID));
                $secret   = $this->text($this->settings->getSecret($this->section . '.' . self::CLIENT_SECRET));
            } catch (Throwable $e) {
                // The exception class only: a store error message is not needed and could quote a value.
                $this->logger?->warning('Slack app credentials could not be read from the Slack settings section ({exception_class}); "Add to Slack" is off until it can be read.', ['exception_class' => ExceptionClass::of($e)]);

                return new SlackAppConfig(SlackAppConfig::SOURCE_NONE, incomplete: true);
            }
            if ($appId !== null || $clientId !== null || $secret !== null) {
                return $this->fromSection($appId, $clientId, $secret);
            }
        }

        return $this->fromConfiguration();
    }

    /**
     * Whether the current set is complete.
     */
    public function isOAuthReady(): bool
    {
        return $this->current()->isOAuthReady();
    }

    /**
     * The current source.
     */
    public function source(): string
    {
        return $this->current()->source;
    }

    /**
     * The current client id.
     */
    public function clientId(): ?string
    {
        return $this->current()->clientId;
    }

    /**
     * The current client secret (server-side only).
     */
    public function clientSecret(): ?SlackSecret
    {
        return $this->current()->clientSecret;
    }

    /**
     * All three from the section, or "not configured" when one is missing or malformed (never completed from the
     * configuration).
     */
    private function fromSection(?string $appId, ?string $clientId, #[SensitiveParameter] ?string $secret): SlackAppConfig
    {
        $clientSecret = SlackSecret::tryClientSecret($secret);
        if ($appId === null || preg_match(self::APP_ID_PATTERN, $appId) !== 1
            || $clientId === null || preg_match(self::CLIENT_ID_PATTERN, $clientId) !== 1
            || !$clientSecret instanceof SlackSecret) {
            return new SlackAppConfig(SlackAppConfig::SOURCE_DB, incomplete: true);
        }

        return new SlackAppConfig(SlackAppConfig::SOURCE_DB, $appId, $clientId, $clientSecret);
    }

    /**
     * The configured values, each as before 1.13 (a missing or malformed client secret is null).
     */
    private function fromConfiguration(): SlackAppConfig
    {
        $appId    = $this->text($this->appId);
        $clientId = $this->text($this->clientId);
        if ($appId === null && $clientId === null && !$this->clientSecretConfigured) {
            return new SlackAppConfig();
        }

        return new SlackAppConfig(SlackAppConfig::SOURCE_ENV, $appId, $clientId, $this->clientSecret);
    }

    /**
     * A non-empty trimmed string, or null.
     */
    private function text(#[SensitiveParameter] mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $value = trim($value);

        return $value === '' ? null : $value;
    }
}
