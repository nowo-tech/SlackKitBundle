<?php

declare(strict_types=1);

namespace Nowo\SlackKitBundle\Api;

/**
 * One page of `conversations.list` (1.9): the channels and the cursor of the next page, if any.
 */
final readonly class SlackChannelPage
{
    /**
     * @param list<SlackChannel> $channels channels of the page
     * @param string|null $nextCursor cursor of the next page, null on the last page
     */
    public function __construct(
        public array $channels,
        public ?string $nextCursor,
    ) {
    }
}
