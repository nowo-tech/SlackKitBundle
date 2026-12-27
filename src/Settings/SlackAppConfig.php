<?php

declare(strict_types=1);

namespace Nowo\SlackKitBundle\Settings;

use InvalidArgumentException;
use Nowo\SlackKitBundle\Security\SlackSecret;

use function in_array;

/**
 * The Slack app credentials of one use (1.13): app id, OAuth client id and client secret, resolved as a unit by
 * {@see SlackAppConfigProviderInterface} together with the source they came from.
 *
 * - `db`: at least one of the three is stored in the Slack settings section, so all three come from there. A
 *   complete, well-formed set is {@see self::isOAuthReady()}; an incomplete or malformed one is "not configured"
 *   ({@see self::$incomplete}: every value null, never completed from the configuration).
 * - `env`: nothing is stored in the section; the bundle configuration (`apps.<default_app>.*`, usually `%env()%`)
 *   serves the three values as before 1.13.
 * - `none`: nothing is stored and nothing is configured (or the section could not be read: {@see self::$incomplete}).
 *
 * The client secret is a {@see SlackSecret} (redacted in dumps, never serialisable): a server-side value for the
 * `oauth.v2.access` call only. Never render it, put it in a response or log it.
 */
final readonly class SlackAppConfig
{
    /** Source: the Slack settings section (database). */
    public const SOURCE_DB = 'db';

    /** Source: the bundle configuration (environment). */
    public const SOURCE_ENV = 'env';

    /** Source: nothing stored, nothing configured. */
    public const SOURCE_NONE = 'none';

    /**
     * @param string $source {@see self::SOURCE_DB}, {@see self::SOURCE_ENV} or {@see self::SOURCE_NONE}
     * @param string|null $appId Slack app id (`A…`) the grants and `api_app_id` must match, or null
     * @param string|null $clientId OAuth client id, or null
     * @param SlackSecret|null $clientSecret OAuth client secret (kind `client_secret`), or null
     * @param bool $incomplete the section holds part of the set (or a malformed value), or could not be read: the
     *                         credentials are not configured and the checks that need the app id fail closed
     *
     * @throws InvalidArgumentException when the source is not one of the three
     */
    public function __construct(
        public string $source = self::SOURCE_NONE,
        public ?string $appId = null,
        public ?string $clientId = null,
        public ?SlackSecret $clientSecret = null,
        public bool $incomplete = false,
    ) {
        if (!in_array($source, [self::SOURCE_DB, self::SOURCE_ENV, self::SOURCE_NONE], true)) {
            throw new InvalidArgumentException('Unknown Slack app credentials source "' . $source . '" (expected db, env or none).');
        }
    }

    /**
     * Whether "Add to Slack" (and a host's own OAuth flow) can run: app id, client id and client secret are all set.
     */
    public function isOAuthReady(): bool
    {
        return $this->appId !== null && $this->clientId !== null && $this->clientSecret instanceof SlackSecret;
    }
}
