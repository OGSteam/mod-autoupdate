<?php

/**
 * Structured error raised by the Autoupdate GitHub client.
 *
 * Request headers are deliberately excluded from errors and logs.
 */
final class AutoupdateGitHubException extends RuntimeException
{
    public function __construct(
        private readonly string $reason,
        string $message,
        private readonly ?int $statusCode = null,
        ?Throwable $previous = null
    ) {
        parent::__construct($message, 0, $previous);
    }

    public function getReason(): string
    {
        return $this->reason;
    }

    public function getStatusCode(): ?int
    {
        return $this->statusCode;
    }
}

/**
 * Small, injectable HTTP client for GitHub API and release downloads.
 */
final class AutoupdateGitHubClient
{
    /** @var callable(string, array<int, string>, int): array{status: int, body: string|false, headers?: array<int, string>} */
    private $transport;

    public function __construct(
        private readonly int $timeoutSeconds = 15,
        ?callable $transport = null
    ) {
        if ($timeoutSeconds < 1) {
            throw new InvalidArgumentException('The GitHub timeout must be positive.');
        }

        $this->transport = $transport ?? [$this, 'streamTransport'];
    }

    public function request(string $url): string
    {
        return $this->requestResponse($url)['body'];
    }

    /** @return array<mixed> */
    public function requestJson(string $url): array
    {
        return $this->decodeJson($this->request($url));
    }

    /**
     * Fetch every page advertised by GitHub's Link response header.
     *
     * @return array<mixed>
     */
    public function requestPaginatedJson(string $url): array
    {
        $items = [];
        $nextUrl = $url;
        $pageCount = 0;

        do {
            if (++$pageCount > 100) {
                throw new AutoupdateGitHubException(
                    'pagination',
                    'GitHub pagination exceeded the safety limit.'
                );
            }

            $response = $this->requestResponse($nextUrl);
            $page = $this->decodeJson($response['body']);
            if (!array_is_list($page)) {
                throw new AutoupdateGitHubException(
                    'invalid_json',
                    'GitHub returned an unexpected paginated JSON structure.'
                );
            }

            array_push($items, ...$page);
            $candidate = $this->findNextPageUrl($response['headers']);
            if ($candidate !== null && !$this->hasSameOrigin($url, $candidate)) {
                throw new AutoupdateGitHubException(
                    'pagination',
                    'GitHub returned an unsafe pagination URL.'
                );
            }
            $nextUrl = $candidate;
        } while ($nextUrl !== null);

        return $items;
    }

    /**
     * @return array{body: string, headers: array<int, string>}
     */
    private function requestResponse(string $url): array
    {
        if (filter_var($url, FILTER_VALIDATE_URL) === false || parse_url($url, PHP_URL_SCHEME) !== 'https') {
            throw new AutoupdateGitHubException('invalid_url', 'GitHub requests require a valid HTTPS URL.');
        }

        $headers = [
            'Accept: application/vnd.github+json',
            'User-Agent: OGSpy-Autoupdate',
            'X-GitHub-Api-Version: 2022-11-28',
        ];

        try {
            $response = ($this->transport)($url, $headers, $this->timeoutSeconds);
        } catch (Throwable $exception) {
            throw new AutoupdateGitHubException(
                'network',
                'The GitHub request could not be completed.',
                null,
                $exception
            );
        }

        $status = (int)($response['status'] ?? 0);
        $body = $response['body'] ?? false;
        $responseHeaders = $response['headers'] ?? [];

        if ($body === false || $status === 0) {
            throw new AutoupdateGitHubException('network', 'The GitHub request could not be completed.');
        }

        if ($status < 200 || $status >= 300) {
            throw new AutoupdateGitHubException(
                'http',
                'GitHub returned HTTP status ' . $status . '.',
                $status
            );
        }

        return [
            'body' => $body,
            'headers' => is_array($responseHeaders) ? array_values($responseHeaders) : [],
        ];
    }

    /** @return array<mixed> */
    private function decodeJson(string $body): array
    {
        try {
            $data = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new AutoupdateGitHubException(
                'invalid_json',
                'GitHub returned invalid JSON.',
                null,
                $exception
            );
        }

        if (!is_array($data)) {
            throw new AutoupdateGitHubException('invalid_json', 'GitHub returned an unexpected JSON value.');
        }

        return $data;
    }

    /** @param array<int, string> $headers */
    private function findNextPageUrl(array $headers): ?string
    {
        foreach (array_reverse($headers) as $header) {
            if (stripos($header, 'Link:') !== 0) {
                continue;
            }

            if (preg_match('/<([^>]+)>;\s*rel="next"/i', $header, $matches) === 1) {
                return $matches[1];
            }
        }

        return null;
    }

    private function hasSameOrigin(string $firstUrl, string $secondUrl): bool
    {
        return strtolower((string)parse_url($firstUrl, PHP_URL_SCHEME)) === strtolower((string)parse_url($secondUrl, PHP_URL_SCHEME))
            && strtolower((string)parse_url($firstUrl, PHP_URL_HOST)) === strtolower((string)parse_url($secondUrl, PHP_URL_HOST))
            && (parse_url($firstUrl, PHP_URL_PORT) ?? 443) === (parse_url($secondUrl, PHP_URL_PORT) ?? 443);
    }

    /**
     * @param array<int, string> $headers
     * @return array{status: int, body: string|false, headers: array<int, string>}
     */
    private function streamTransport(string $url, array $headers, int $timeoutSeconds): array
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

/**
 * JSON-list cache that keeps the last valid response when GitHub is unavailable.
 */
final class AutoupdateGitHubCache
{
    public function __construct(private readonly AutoupdateGitHubClient $client)
    {
    }

    /**
     * @return array{data: array<mixed>, refreshed: bool, stale: bool, error: ?AutoupdateGitHubException}
     */
    public function fetchJson(string $url, string $cacheFile, bool $refresh): array
    {
        $cachedData = $this->readValidCache($cacheFile);

        if (!$refresh && $cachedData !== null) {
            return ['data' => $cachedData, 'refreshed' => false, 'stale' => false, 'error' => null];
        }

        try {
            $data = $this->client->requestPaginatedJson($url);
            $this->writeCache($cacheFile, $data);

            return ['data' => $data, 'refreshed' => true, 'stale' => false, 'error' => null];
        } catch (AutoupdateGitHubException $exception) {
            if ($cachedData !== null) {
                return [
                    'data' => $cachedData,
                    'refreshed' => false,
                    'stale' => true,
                    'error' => $exception,
                ];
            }

            throw $exception;
        }
    }

    /** @return array<mixed>|null */
    private function readValidCache(string $cacheFile): ?array
    {
        if (!is_readable($cacheFile)) {
            return null;
        }

        $contents = file_get_contents($cacheFile);
        if ($contents === false) {
            return null;
        }

        try {
            $data = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        return is_array($data) && array_is_list($data) ? $data : null;
    }

    /** @param array<mixed> $data */
    private function writeCache(string $cacheFile, array $data): void
    {
        $directory = dirname($cacheFile);
        if (!is_dir($directory) && !mkdir($directory, 0750, true) && !is_dir($directory)) {
            throw new AutoupdateGitHubException('cache_write', 'The GitHub cache directory cannot be created.');
        }

        try {
            $encoded = json_encode($data, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new AutoupdateGitHubException('cache_write', 'The GitHub response cannot be cached.', null, $exception);
        }

        $temporaryFile = tempnam($directory, 'github-');
        if ($temporaryFile === false || file_put_contents($temporaryFile, $encoded, LOCK_EX) === false) {
            if (is_string($temporaryFile) && file_exists($temporaryFile)) {
                unlink($temporaryFile);
            }
            throw new AutoupdateGitHubException('cache_write', 'The GitHub cache cannot be written.');
        }

        if (!rename($temporaryFile, $cacheFile)) {
            unlink($temporaryFile);
            throw new AutoupdateGitHubException('cache_write', 'The GitHub cache cannot be replaced.');
        }
    }
}
