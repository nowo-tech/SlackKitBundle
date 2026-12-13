<?php

declare(strict_types=1);

namespace Nowo\SlackKitBundle\Api;

/**
 * A channel the bot of an installation can see (`conversations.list`, 1.9, Symfony Beacon spec 275): a public channel,
 * or a private channel the bot is a member of.
 */
final readonly class SlackChannel
{
    /**
     * @param string $id conversation id (`C…` / `G…`)
     * @param string $name channel name, without `#`
     * @param bool $isPrivate private channel
     * @param bool $isMember the bot is a member (always true for a private channel; a public channel without it needs
     *                       `chat:write.public` to be posted to)
     */
    public function __construct(
        public string $id,
        public string $name,
        public bool $isPrivate,
        public bool $isMember,
    ) {
    }
}
