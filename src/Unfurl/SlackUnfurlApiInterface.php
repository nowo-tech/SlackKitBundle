<?php

declare(strict_types=1);

namespace Nowo\SlackKitBundle\Unfurl;

use Nowo\SlackKitBundle\Api\SlackApiException;
use Nowo\SlackKitBundle\Credentials\SlackInstallationKey;

/**
 * `chat.unfurl` (1.11), with the bot token of the named installation.
 */
interface SlackUnfurlApiInterface
{
    /**
     * Attaches the cards to the target, keyed by the shared URL.
     *
     * @param array<string, SlackUnfurlCard> $cards at least one
     *
     * @throws SlackApiException
     */
    public function unfurl(SlackInstallationKey $installation, SlackUnfurlTarget $target, array $cards): void;
}
