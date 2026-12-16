<?php

declare(strict_types=1);

namespace Nowo\SlackKitBundle\Unfurl;

/**
 * Host port of link unfurling (1.11, `ingress.link_unfurl_resolver`): decides which links a Slack member may see a
 * preview of. Called for every verified `link_shared` event of an installed workspace, with the URLs of the event's
 * domains. Return a card only for the URLs the poster may read; a URL left out is not unfurled (nothing is sent to
 * Slack, never a "not found" preview). Keep it fast (it runs before the Events API answer unless `ingress.async` is on)
 * and never trust the URLs: they are what the member typed.
 *
 * The poster may belong to **another workspace** than `$teamId` (Slack Connect channels, Enterprise Grid): resolve the
 * `($teamId, $slackUserId)` pair to an account, never the member id alone (audit ZLM-I1).
 */
interface SlackLinkUnfurlResolverInterface
{
    /**
     * Cards of the URLs to unfurl, keyed by the URL exactly as given; any other key is ignored.
     *
     * @param string $teamId the workspace (`T…`) of the verified event
     * @param string $slackUserId the member (`U…`/`W…`) who posted the links
     * @param list<string> $urls the shared links (at most {@see LinkUnfurler::MAX_LINKS}, de-duplicated)
     *
     * @return array<string, SlackUnfurlCard>
     */
    public function unfurl(string $teamId, string $slackUserId, array $urls): array;
}
