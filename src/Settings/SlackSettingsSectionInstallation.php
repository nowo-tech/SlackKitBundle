<?php

declare(strict_types=1);

namespace Nowo\SlackKitBundle\Settings;

use DateTimeImmutable;
use Nowo\InstanceSettingsBundle\Settings\InstanceSettingsInterface;
use Nowo\SlackKitBundle\Credentials\InstanceSettingsInstallationStore;
use Nowo\SlackKitBundle\Credentials\SlackInstallation;
use Nowo\SlackKitBundle\Credentials\SlackInstallationKey;
use Nowo\SlackKitBundle\Id\SlackTeamId;
use Nowo\SlackKitBundle\Security\SlackSecret;
use Psr\Log\LoggerInterface;

/**
 * The default installation kept in the InstanceSettings **Slack** section while `credentials.store` is a host
 * service (`credentials.settings_section: true`, 1.8). Inject it into your `SlackInstallationStoreInterface` and
 * delegate the default installation to it:
 *
 * - {@see self::handles()} names the keys of the default installation: the default app with no workspace, or with the
 *   workspace stored in the section while the section holds a bot token;
 * - {@see self::find()} and {@see self::findSigningSecret()} read the section (secrets stay encrypted in
 *   InstanceSettings; nothing is memoised, so a FrankenPHP worker reads the current values on every call);
 * - {@see self::save()} stores the workspace id *Test connection* found, and returns false for any other installation
 *   (an "Add to Slack" grant belongs to your own storage);
 * - {@see self::markRevoked()} refuses to clear the section: an uninstall or `tokens_revoked` of the default
 *   installation is logged as a warning and the credentials stay until an administrator removes the bot token in the
 *   section ("Remove the saved value").
 */
final readonly class SlackSettingsSectionInstallation
{
    private InstanceSettingsInstallationStore $section;

    /**
     * @param InstanceSettingsInterface $settings instance settings store (encrypts secrets)
     * @param string $sectionName section name (`slack`)
     * @param string $app default app (`default_app`)
     * @param LoggerInterface|null $logger `slack` channel (the refused revocation; never a secret)
     */
    public function __construct(
        private InstanceSettingsInterface $settings,
        private string $sectionName = 'slack',
        private string $app = SlackInstallationKey::DEFAULT_APP,
        private ?LoggerInterface $logger = null,
    ) {
        $this->section = new InstanceSettingsInstallationStore($settings, $sectionName, $app);
    }

    /**
     * Whether the key names the default installation: the default app without a workspace, or the default app in the
     * section's workspace while the section holds a well-formed bot token (audit ZHG-M1: a section without a token
     * never shadows the host's own installation of that workspace).
     */
    public function handles(SlackInstallationKey $key): bool
    {
        if ($key->app !== $this->app) {
            return false;
        }
        if (!$key->team instanceof SlackTeamId) {
            return true;
        }

        return $key->team->equals(SlackTeamId::tryFrom($this->settings->getString($this->sectionName . '.team_id')))
            && SlackSecret::tryBotToken($this->settings->getSecret($this->sectionName . '.bot_token')) instanceof SlackSecret;
    }

    /**
     * The default installation, when a well-formed bot token is stored and the key names it.
     */
    public function find(SlackInstallationKey $key): ?SlackInstallation
    {
        return $this->section->find($key);
    }

    /**
     * The signing secret stored in the section for the default app, or null.
     */
    public function findSigningSecret(string $app): ?SlackSecret
    {
        return $this->section->findSigningSecret($app);
    }

    /**
     * Stores the workspace id of the default installation (read from the section: the default app without a
     * workspace in its key).
     *
     * @return bool true when the installation was the section's; false when it belongs to the host storage
     */
    public function save(SlackInstallation $installation): bool
    {
        if ($installation->key->app !== $this->app || $installation->key->team instanceof SlackTeamId) {
            return false;
        }
        $this->section->save($installation);

        return true;
    }

    /**
     * Refuses to clear the section when Slack revokes the default installation: logs a warning (app and workspace,
     * never a secret) and keeps the credentials until an administrator removes the bot token explicitly.
     *
     * @return bool true when the key named the default installation (nothing was written); false when it belongs
     *              to the host storage
     */
    public function markRevoked(SlackInstallationKey $key, DateTimeImmutable $at): bool
    {
        if (!$this->handles($key)) {
            return false;
        }
        $this->logger?->warning('Slack revoked the default installation; the Slack settings section keeps its credentials until an administrator removes the bot token.', [
            'app'        => $key->app,
            'team'       => $key->team?->value,
            'revoked_at' => $at->format(DateTimeImmutable::ATOM),
        ]);

        return true;
    }
}
