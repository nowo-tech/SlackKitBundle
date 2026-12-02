<?php

declare(strict_types=1);

namespace Nowo\SlackKitBundle\Tests\Support;

use Symfony\Component\HttpClient\Response\MockResponse;

use function is_array;
use function is_string;
use function str_starts_with;

/**
 * A fake https://slack.com/api/ for the test kernel (`framework.http_client.mock_response_factory`). It never reaches
 * the network; it records the calls.
 */
final class FakeSlackApi
{
    /** @var list<array{method: string, url: string, body: string, auth: string}> */
    public array $calls = [];

    /** @var array<string, mixed> answer of `oauth.v2.access` (ok:true is added) */
    public array $oauth = [];

    /** @var array<string, mixed> `users.info` profile of every member (`users:read.email` included) */
    public array $profile = ['display_name' => 'Ana Slack', 'email' => 'admin@example.test'];

    /** When set, `oauth.v2.access` answers `ok:false` with this error. */
    public ?string $oauthError = null;

    /** When set, every call answers `ok:false` with this error. */
    public ?string $failWith = null;

    /** Workspace name `auth.test` answers. */
    public string $teamName = 'Fake team';

    /**
     * @param array<string, mixed> $options
     */
    public function __invoke(string $method, string $url, array $options): MockResponse
    {
        $body          = is_string($options['body'] ?? null) ? $options['body'] : '';
        $headers       = is_array($options['normalized_headers']['authorization'] ?? null) ? $options['normalized_headers']['authorization'] : [];
        $this->calls[] = ['method' => $method, 'url' => $url, 'body' => $body, 'auth' => is_string($headers[0] ?? null) ? $headers[0] : ''];
        $api           = (string) preg_replace('#^https://slack\.com/api/#', '', $url);
        if (str_starts_with($url, 'https://hooks.slack.com/actions/')) {
            return Fake::ok();
        }
        if ($api === 'oauth.v2.access') {
            return $this->oauthError !== null ? Fake::error($this->oauthError) : Fake::ok($this->oauth);
        }
        if ($this->failWith !== null) {
            return Fake::error($this->failWith);
        }

        return match ($api) {
            'auth.test'           => Fake::ok(['team' => $this->teamName, 'team_id' => Fake::TEAM, 'user' => 'fakebot', 'user_id' => 'U0000000B', 'bot_id' => 'B00000000']),
            'chat.update'         => Fake::ok(['channel' => Fake::CHANNEL, 'ts' => '1793836800.000100']),
            'users.info'          => Fake::ok(['user' => ['id' => $this->member($body), 'profile' => $this->profile]]),
            'conversations.open'  => Fake::ok(['channel' => ['id' => Fake::DM]]),
            'chat.postMessage'    => Fake::ok(['channel' => Fake::DM, 'ts' => '1793836800.000100']),
            'users.lookupByEmail' => Fake::ok(['user' => ['id' => Fake::USER]]),
            default               => Fake::ok(),
        };
    }

    private function member(string $body): string
    {
        parse_str($body, $fields);

        return is_string($fields['user'] ?? null) ? $fields['user'] : '';
    }

    /**
     * @return list<string>
     */
    public function methods(): array
    {
        return array_map(static fn (array $c): string => (string) preg_replace('#^https://slack\.com/api/#', '', $c['url']), $this->calls);
    }
}
