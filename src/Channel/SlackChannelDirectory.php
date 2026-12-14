<?php

declare(strict_types=1);

namespace Nowo\SlackKitBundle\Channel;

use Nowo\SlackKitBundle\Api\SlackApiException;
use Nowo\SlackKitBundle\Api\SlackChannel;
use Nowo\SlackKitBundle\Api\SlackChannelListerInterface;
use Nowo\SlackKitBundle\Credentials\SlackInstallationBindingStoreInterface;
use Nowo\SlackKitBundle\Credentials\SlackInstallationKey;
use Nowo\SlackKitBundle\Credentials\SlackOwnerScope;
use Nowo\SlackKitBundle\Id\SlackChannelId;
use Nowo\SlackKitBundle\Settings\SlackKitConfigProviderInterface;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

use function array_values;
use function count;
use function hash;
use function is_array;
use function is_bool;
use function is_int;
use function is_string;
use function max;
use function strcasecmp;
use function strcmp;
use function usort;

/**
 * {@see SlackChannelDirectoryInterface} over `conversations.list` (1.9, Symfony Beacon spec 275). The owner scope must
 * hold a binding to the workspace, and only the bound installation's token is used. The list is cached as plain
 * arrays in a shared PSR-6 pool under a key of (scope, workspace), so one tenant never reads another's list. The
 * service keeps no state of its own (FrankenPHP worker mode without a kernel reset).
 */
final readonly class SlackChannelDirectory implements SlackChannelDirectoryInterface
{
    /** Default `channels.cache_ttl` in seconds. */
    public const DEFAULT_TTL = 120;

    /** Default `channels.max_pages`. */
    public const DEFAULT_MAX_PAGES = 10;

    /**
     * @param SlackChannelListerInterface $lister Slack client (`conversations.list`)
     * @param SlackInstallationBindingStoreInterface $bindings installation bindings of owner scopes
     * @param CacheItemPoolInterface $pool shared cache pool
     * @param ClockInterface $clock clock
     * @param int $ttl seconds a list stays cached; 0 disables the cache
     * @param int $maxPages pages of {@see SlackChannelListerInterface::DEFAULT_PAGE_SIZE} read at most
     * @param LoggerInterface $logger PSR-3 logger (installation keys and counts only)
     * @param SlackKitConfigProviderInterface|null $settings runtime settings (1.10, REQ-RUNTIME-004): when set,
     *                                                       `channels.cache_ttl` and `channels.max_pages` come from it
     *                                                       on every list instead of `$ttl` and `$maxPages`
     */
    public function __construct(
        private SlackChannelListerInterface $lister,
        private SlackInstallationBindingStoreInterface $bindings,
        private CacheItemPoolInterface $pool,
        private ClockInterface $clock,
        private int $ttl = self::DEFAULT_TTL,
        private int $maxPages = self::DEFAULT_MAX_PAGES,
        private LoggerInterface $logger = new NullLogger(),
        private ?SlackKitConfigProviderInterface $settings = null,
    ) {
    }

    /**
     * {@inheritDoc}
     */
    public function postableChannels(SlackOwnerScope $scope, SlackInstallationKey $installation, bool $refresh = false): array
    {
        $bound    = $this->boundInstallation($scope, $installation);
        $settings = $this->settings?->current();
        $ttl      = $settings->channelsCacheTtl ?? $this->ttl;
        $maxPages = $settings->channelsMaxPages ?? $this->maxPages;
        $now      = $this->clock->now()->getTimestamp();
        $item     = $this->pool->getItem($this->key($scope, $bound));
        if (!$refresh && $ttl > 0 && $item->isHit()) {
            $cached = $this->decode($item->get(), $now, $ttl);
            if ($cached !== null) {
                return $cached;
            }
        }

        $channels = [];
        $cursor   = null;
        $pages    = 0;
        do {
            $page = $this->lister->listChannels($bound, $cursor);
            foreach ($page->channels as $channel) {
                $channels[$channel->id] ??= $channel;
            }
            $cursor = $page->nextCursor;
        } while ($cursor !== null && ++$pages < max(1, $maxPages));
        if ($cursor !== null) {
            // The cut list is cached as it is (channels.max_pages); a warning so operators raise the cap.
            $this->logger->warning('Slack channel list truncated at the page cap.', ['installation' => $bound->key(), 'channels' => count($channels), 'max_pages' => $maxPages]);
        }

        $list = array_values($channels);
        usort($list, static fn (SlackChannel $a, SlackChannel $b): int => strcasecmp($a->name, $b->name) ?: strcmp($a->id, $b->id));
        if ($ttl > 0) {
            $item->set($this->encode($list, $now))->expiresAfter($ttl);
            $this->pool->save($item);
        }

        return $list;
    }

    /**
     * {@inheritDoc}
     */
    public function forget(SlackOwnerScope $scope, SlackInstallationKey $installation): void
    {
        $this->pool->deleteItem($this->key($scope, $installation));
    }

    /**
     * The installation key of the scope's binding to the workspace; anything else is refused before Slack is called.
     */
    private function boundInstallation(SlackOwnerScope $scope, SlackInstallationKey $installation): SlackInstallationKey
    {
        foreach ($this->bindings->bindingsFor($scope) as $binding) {
            if ($binding->scope->equals($scope) && $binding->installation->sameWorkspace($installation)) {
                return $binding->installation;
            }
        }

        throw new SlackApiException('not_bound');
    }

    private function key(SlackOwnerScope $scope, SlackInstallationKey $installation): string
    {
        return 'nowo_slack_kit.ch.' . hash('sha256', $scope->key() . '|' . $installation->workspaceKey());
    }

    /**
     * @param list<SlackChannel> $channels
     *
     * @return array{at: int, channels: list<array{0: string, 1: string, 2: bool, 3: bool}>}
     */
    private function encode(array $channels, int $now): array
    {
        $rows = [];
        foreach ($channels as $channel) {
            $rows[] = [$channel->id, $channel->name, $channel->isPrivate, $channel->isMember];
        }

        return ['at' => $now, 'channels' => $rows];
    }

    /**
     * The cached list while younger than the TTL (by the clock, not only the pool's expiry), or null.
     *
     * @return list<SlackChannel>|null
     */
    private function decode(mixed $value, int $now, int $ttl): ?array
    {
        if (!is_array($value) || !is_int($value['at'] ?? null) || !is_array($value['channels'] ?? null) || $now >= $value['at'] + $ttl || $value['at'] > $now) {
            return null;
        }
        $channels = [];
        foreach ($value['channels'] as $row) {
            if (!is_array($row) || !is_string($row[0] ?? null) || !SlackChannelId::tryFrom($row[0]) instanceof SlackChannelId
                || !is_string($row[1] ?? null) || !is_bool($row[2] ?? null) || !is_bool($row[3] ?? null)) {
                return null;
            }
            $channels[] = new SlackChannel($row[0], $row[1], $row[2], $row[3]);
        }

        return $channels;
    }
}
