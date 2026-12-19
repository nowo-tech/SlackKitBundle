<?php

declare(strict_types=1);

namespace Nowo\SlackKitBundle\Tests\Support;

use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Response factory of the host HttpClient of the functional `http_client` test (1.12): records the URL and the
 * safety options of every call and answers like the fake Slack API.
 */
final class RecordingHostClient
{
    /** @var list<array{url: string, max_redirects: mixed, verify_peer: mixed, verify_host: mixed, timeout: mixed, max_duration: mixed}> */
    public array $calls = [];

    private FakeSlackApi $api;

    public function __construct()
    {
        $this->api = new FakeSlackApi();
    }

    /**
     * @param array<string, mixed> $options
     */
    public function __invoke(string $method, string $url, array $options): MockResponse
    {
        $this->calls[] = [
            'url'           => $url,
            'max_redirects' => $options['max_redirects'] ?? null,
            'verify_peer'   => $options['verify_peer'] ?? null,
            'verify_host'   => $options['verify_host'] ?? null,
            'timeout'       => $options['timeout'] ?? null,
            'max_duration'  => $options['max_duration'] ?? null,
        ];

        return ($this->api)($method, $url, $options);
    }
}
