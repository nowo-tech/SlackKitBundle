<?php

declare(strict_types=1);

namespace Nowo\SlackKitBundle\Tests\Support;

use Nowo\SlackKitBundle\Unfurl\SlackLinkUnfurlResolverInterface;
use Nowo\SlackKitBundle\Unfurl\SlackUnfurlCard;
use RuntimeException;

/**
 * Host resolver double: records every call and answers {@see self::$cards}, or throws when {@see self::$fail}.
 */
final class FakeUnfurlResolver implements SlackLinkUnfurlResolverInterface
{
    /** @var list<array{team: string, user: string, urls: list<string>}> */
    public array $calls = [];

    /** @var array<mixed> */
    public array $cards = [];

    public bool $fail = false;

    /**
     * @param list<string> $urls
     *
     * @return array<string, SlackUnfurlCard>
     */
    public function unfurl(string $teamId, string $slackUserId, array $urls): array
    {
        $this->calls[] = ['team' => $teamId, 'user' => $slackUserId, 'urls' => $urls];
        if ($this->fail) {
            throw new RuntimeException('host failure ' . ($urls[0] ?? ''));
        }

        /* @var array<string, SlackUnfurlCard> */
        return $this->cards;
    }
}
