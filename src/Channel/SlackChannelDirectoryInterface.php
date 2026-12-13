<?php

declare(strict_types=1);

namespace Nowo\SlackKitBundle\Channel;

use Nowo\SlackKitBundle\Api\SlackApiException;
use Nowo\SlackKitBundle\Api\SlackChannel;
use Nowo\SlackKitBundle\Api\SlackRateLimitedException;
use Nowo\SlackKitBundle\Api\SlackScopeException;
use Nowo\SlackKitBundle\Credentials\SlackInstallationKey;
use Nowo\SlackKitBundle\Credentials\SlackOwnerScope;

/**
 * The channels an owner scope may pick for a bound workspace (1.9, Symfony Beacon spec 275): what the workspace's bot
 * can post to, for a channel picker. Registered when `installations.binding_store` is configured.
 */
interface SlackChannelDirectoryInterface
{
    /**
     * Public channels and the private channels the bot is a member of, archived ones excluded, sorted by name. Read
     * from a short cache keyed by owner scope and workspace (`channels.cache_ttl`); `$refresh` skips the cached list
     * and stores a fresh one. Each refresh costs up to `channels.max_pages` calls of the workspace's shared Slack
     * budget: rate-limit it per scope. A list cut at `channels.max_pages` is returned and cached as it is (a warning
     * is logged).
     *
     * @param SlackOwnerScope $scope host owner scope (tenant) asking
     * @param SlackInstallationKey $installation workspace installation; it must be bound to `$scope`
     * @param bool $refresh ask Slack even when a cached list exists
     *
     * @throws SlackApiException `not_bound` when the installation is not bound to the scope; Slack errors otherwise
     *                           ({@see SlackRateLimitedException} on 429, {@see SlackScopeException} without
     *                           `channels:read` / `groups:read`)
     *
     * @return list<SlackChannel>
     */
    public function postableChannels(SlackOwnerScope $scope, SlackInstallationKey $installation, bool $refresh = false): array;

    /**
     * Drops the cached list of the scope and workspace (after a bot joined or left a channel, an unbinding…).
     *
     * @param SlackOwnerScope $scope host owner scope
     * @param SlackInstallationKey $installation workspace installation
     */
    public function forget(SlackOwnerScope $scope, SlackInstallationKey $installation): void;
}
