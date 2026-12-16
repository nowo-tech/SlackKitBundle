<?php

declare(strict_types=1);

namespace Nowo\SlackKitBundle\Tests\Support;

use Nowo\SlackKitBundle\Api\SlackApiException;
use Nowo\SlackKitBundle\Credentials\SlackInstallationKey;
use Nowo\SlackKitBundle\Unfurl\SlackUnfurlApiInterface;
use Nowo\SlackKitBundle\Unfurl\SlackUnfurlCard;
use Nowo\SlackKitBundle\Unfurl\SlackUnfurlTarget;

/**
 * `chat.unfurl` double: records every call and throws {@see self::$error} when set.
 */
final class RecordingUnfurlApi implements SlackUnfurlApiInterface
{
    /** @var list<array{installation: SlackInstallationKey, target: SlackUnfurlTarget, cards: array<string, SlackUnfurlCard>}> */
    public array $calls = [];

    public ?SlackApiException $error = null;

    /**
     * @param array<string, SlackUnfurlCard> $cards
     */
    public function unfurl(SlackInstallationKey $installation, SlackUnfurlTarget $target, array $cards): void
    {
        $this->calls[] = ['installation' => $installation, 'target' => $target, 'cards' => $cards];
        if ($this->error instanceof SlackApiException) {
            throw $this->error;
        }
    }
}
