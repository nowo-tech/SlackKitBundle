<?php

declare(strict_types=1);

namespace Nowo\SlackKitBundle\Health;

use Nowo\CredentialHealthContract\CredentialHealthReport;
use Nowo\SlackKitBundle\Credentials\SlackInstallation;
use Nowo\SlackKitBundle\Id\SlackTeamId;

use function preg_match;
use function strtolower;

/**
 * The stable credential keys SlackKit reports (1.14, credential-health-contract): built from the app name and the
 * workspace id only, never from a secret, so a key survives a rotation of the value.
 *
 * - `slack.bot_token.<app>`: the bot token of an installation stored without a workspace in its key (the instance
 *   installation of the Slack settings section, `credentials.store: instance_settings`);
 * - `slack.installation.<app>.<team>`: the bot token of one workspace of a multi-installation store (`<team>` is the
 *   Slack workspace id in lower case: `T0123ABCD` → `t0123abcd`);
 * - `slack.client_secret.<app>`: the OAuth client secret of the default app.
 *
 * Stateless (static methods only).
 */
final class CredentialHealthKeys
{
    /** Kit id of every report and event (`CredentialHealthReporterInterface::kit()`). */
    public const KIT = 'slack-kit';

    /** Provider id of every report and event. */
    public const PROVIDER = 'slack';

    /** Prefix of an instance bot token key. */
    public const BOT_TOKEN_PREFIX = 'slack.bot_token.';

    /** Prefix of a workspace installation key. */
    public const INSTALLATION_PREFIX = 'slack.installation.';

    /** Prefix of an app client secret key. */
    public const CLIENT_SECRET_PREFIX = 'slack.client_secret.';

    /**
     * The key of the token an installation holds, or null when the app name and workspace id do not fit a key
     * (longer than 64 characters together): such a credential is not tracked.
     */
    public static function ofInstallation(SlackInstallation $installation): ?string
    {
        $team = $installation->key->team;

        return self::valid($team instanceof SlackTeamId
            ? self::INSTALLATION_PREFIX . $installation->key->app . '.' . strtolower($team->value)
            : self::BOT_TOKEN_PREFIX . $installation->key->app);
    }

    /**
     * The key of the instance bot token of an app.
     */
    public static function botToken(string $app): string
    {
        return self::BOT_TOKEN_PREFIX . $app;
    }

    /**
     * The key of the OAuth client secret of an app.
     */
    public static function clientSecret(string $app): string
    {
        return self::CLIENT_SECRET_PREFIX . $app;
    }

    private static function valid(string $key): ?string
    {
        return preg_match(CredentialHealthReport::KEY_PATTERN, $key) === 1 ? $key : null;
    }
}
