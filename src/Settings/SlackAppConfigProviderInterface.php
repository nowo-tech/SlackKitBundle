<?php

declare(strict_types=1);

namespace Nowo\SlackKitBundle\Settings;

use Nowo\SlackKitBundle\Security\SlackSecret;

/**
 * Host-readable source of the default Slack app's credentials (1.13): app id, OAuth client id and client secret,
 * resolved `db_then_env` **as a unit** (see {@see SlackAppConfig}):
 *
 * - any of the three stored in the Slack settings section: all three come from the section; an incomplete set is
 *   "not configured" ({@see self::isOAuthReady()} false), never completed from the configuration;
 * - none stored: all three come from `apps.<default_app>.app_id / client_id / client_secret` (the `%env()%` values),
 *   exactly as before 1.13.
 *
 * Every method resolves again on each call (nothing is memoised, nothing is compiled into the container), so a value
 * saved in the section applies to the next use, in FPM and in a FrankenPHP worker, without a restart. Call
 * {@see self::current()} once when one use needs several values, so they come from one read.
 *
 * Service id: this interface (public). The bundle's "Add to Slack" flow, its ingress `api_app_id` check and its
 * settings section use it; a host uses it for its own OAuth flows (e.g. a user-token OAuth) instead of reading the
 * `SLACK_CLIENT_*` environment variables.
 */
interface SlackAppConfigProviderInterface
{
    /**
     * The credentials and their source for a use happening now.
     */
    public function current(): SlackAppConfig;

    /**
     * Whether app id, client id and client secret are all set (from one source).
     */
    public function isOAuthReady(): bool;

    /**
     * Where the credentials come from now: {@see SlackAppConfig::SOURCE_DB}, `env` or `none`.
     */
    public function source(): string;

    /**
     * The OAuth client id, or null when the credentials are not configured.
     */
    public function clientId(): ?string;

    /**
     * Server-side API: the OAuth client secret for the `oauth.v2.access` exchange, or null when the credentials are
     * not configured. Never render it, return it in a response or log it ({@see SlackSecret} redacts itself in dumps
     * and refuses serialisation; call `reveal()` only where the value is sent to Slack).
     */
    public function clientSecret(): ?SlackSecret;
}
