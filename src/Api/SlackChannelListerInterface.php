<?php

declare(strict_types=1);

namespace Nowo\SlackKitBundle\Api;

use Nowo\SlackKitBundle\Channel\SlackChannelDirectoryInterface;
use Nowo\SlackKitBundle\Credentials\SlackInstallationKey;

/**
 * `conversations.list` (1.9, Symfony Beacon spec 275), one page at a time. Implemented by {@see SlackApiClient}; a
 * separate interface so {@see SlackApiClientInterface} implementations of the host keep working.
 *
 * Low-level: it checks no owner scope and no binding, and caches nothing; it lists whatever workspace the key names.
 * Multi-tenant hosts MUST use {@see SlackChannelDirectoryInterface}, which refuses a workspace not bound to the asking
 * scope and caches the list per scope and workspace.
 */
interface SlackChannelListerInterface
{
    /** Largest page Slack serves. */
    public const MAX_PAGE_SIZE = 1000;

    /** Page size Slack recommends. */
    public const DEFAULT_PAGE_SIZE = 200;

    /**
     * Public channels and the private channels the bot is a member of, archived ones excluded. Needs the bot scopes
     * `channels:read` and `groups:read` (else {@see SlackScopeException}).
     *
     * @param SlackInstallationKey $installation installation whose bot token is used
     * @param string|null $cursor `next_cursor` of the previous page, null for the first page
     * @param int $limit page size, clamped to 1…{@see self::MAX_PAGE_SIZE}
     *
     * @throws SlackApiException
     */
    public function listChannels(SlackInstallationKey $installation, ?string $cursor = null, int $limit = self::DEFAULT_PAGE_SIZE): SlackChannelPage;
}
