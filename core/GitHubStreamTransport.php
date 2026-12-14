<?php

/**
 * Native HTTPS transport used by the GitHub client in production.
 *
 * It is kept separate from the client so request handling can be unit tested
 * without making real network calls.
 */
final class AutoupdateGitHubStreamTransport
{
    /**
     * @param array<int, string> $headers
     * @return array{status: int, body: string|false, headers: array<int, string>}
     */
    public function __invoke(string $url, array $headers, int $timeoutSeconds): array
    {
        $context = stream_context_create([
            'http' => [
                'method' => 'GET',
                'header' => implode("\r\n", $headers),
                'ignore_errors' => true,
                'timeout' => $timeoutSeconds,
                'follow_location' => 1,
                'max_redirects' => 5,
            ],
        ]);

        $body = @file_get_contents($url, false, $context);
        $status = 0;

        foreach ($http_response_header ?? [] as $header) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#i', $header, $matches) === 1) {
                $status = (int)$matches[1];
            }
        }

        return [
            'status' => $status,
            'body' => $body,
            'headers' => $http_response_header ?? [],
        ];
    }
}
