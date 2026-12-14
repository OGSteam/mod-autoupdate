<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../core/GitHubClient.php';

final class AutoupdateGitHubClientTest extends TestCase
{
    private string $temporaryDirectory;

    protected function setUp(): void
    {
        $this->temporaryDirectory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ogspy-autoupdate-' . bin2hex(random_bytes(6));
        mkdir($this->temporaryDirectory, 0700, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->temporaryDirectory . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }

        if (is_dir($this->temporaryDirectory)) {
            rmdir($this->temporaryDirectory);
        }
    }

    public function testRequestUsesOnlyPublicGitHubHeaders(): void
    {
        $capturedHeaders = [];
        $transport = static function (string $url, array $headers, int $timeout) use (&$capturedHeaders): array {
            $capturedHeaders = $headers;
            return ['status' => 200, 'body' => '[]'];
        };

        $client = new AutoupdateGitHubClient(10, $transport);

        self::assertSame('[]', $client->request('https://api.github.com/repos/OGSteam/ogspy/releases'));
        self::assertSame([], array_values(array_filter(
            $capturedHeaders,
            static fn(string $header): bool => str_starts_with($header, 'Authorization:')
        )));
    }

    public function testNonSuccessfulStatusProducesStructuredException(): void
    {
        $client = new AutoupdateGitHubClient(10, static fn(): array => [
            'status' => 403,
            'body' => '{"message":"rate limit"}',
        ]);

        try {
            $client->requestJson('https://api.github.com/rate_limit');
            self::fail('An exception was expected.');
        } catch (AutoupdateGitHubException $exception) {
            self::assertSame('http', $exception->getReason());
            self::assertSame(403, $exception->getStatusCode());
        }
    }

    public function testRateLimitedResponseIsRejectedWithoutNetworkRetry(): void
    {
        $requests = 0;
        $client = new AutoupdateGitHubClient(10, static function () use (&$requests): array {
            $requests++;
            return ['status' => 429, 'body' => '{"message":"rate limited"}'];
        });

        try {
            $client->requestJson('https://api.github.com/repos/OGSteam/ogspy/releases');
            self::fail('A rate limit error was expected.');
        } catch (AutoupdateGitHubException $exception) {
            self::assertSame('http', $exception->getReason());
            self::assertSame(429, $exception->getStatusCode());
            self::assertSame(1, $requests);
        }
    }

    public function testNetworkFailureProducesStructuredException(): void
    {
        $client = new AutoupdateGitHubClient(10, static fn(): array => [
            'status' => 0,
            'body' => false,
        ]);

        try {
            $client->request('https://api.github.com/repos/OGSteam/ogspy');
            self::fail('An exception was expected.');
        } catch (AutoupdateGitHubException $exception) {
            self::assertSame('network', $exception->getReason());
            self::assertNull($exception->getStatusCode());
        }
    }

    public function testTransportTimeoutProducesStructuredException(): void
    {
        $client = new AutoupdateGitHubClient(10, static function (): never {
            throw new RuntimeException('Operation timed out.');
        });

        try {
            $client->request('https://api.github.com/repos/OGSteam/ogspy');
            self::fail('An exception was expected.');
        } catch (AutoupdateGitHubException $exception) {
            self::assertSame('network', $exception->getReason());
        }
    }

    public function testInvalidJsonProducesStructuredException(): void
    {
        $client = new AutoupdateGitHubClient(10, static fn(): array => [
            'status' => 200,
            'body' => 'not-json',
        ]);

        try {
            $client->requestJson('https://api.github.com/repos/OGSteam/ogspy');
            self::fail('An exception was expected.');
        } catch (AutoupdateGitHubException $exception) {
            self::assertSame('invalid_json', $exception->getReason());
        }
    }

    public function testPaginatedRequestCollectsEveryPage(): void
    {
        $requestedUrls = [];
        $transport = static function (string $url) use (&$requestedUrls): array {
            $requestedUrls[] = $url;
            if (str_contains($url, 'page=2')) {
                return [
                    'status' => 200,
                    'body' => '[{"name":"mod-second"}]',
                    'headers' => ['HTTP/1.1 200 OK'],
                ];
            }

            return [
                'status' => 200,
                'body' => '[{"name":"mod-first"}]',
                'headers' => [
                    'HTTP/1.1 200 OK',
                    'Link: <https://api.github.com/orgs/OGSteam/repos?per_page=100&page=2>; rel="next", <https://api.github.com/orgs/OGSteam/repos?per_page=100&page=2>; rel="last"',
                ],
            ];
        };

        $result = (new AutoupdateGitHubClient(10, $transport))->requestPaginatedJson(
            'https://api.github.com/orgs/OGSteam/repos?per_page=100'
        );

        self::assertSame(['mod-first', 'mod-second'], array_column($result, 'name'));
        self::assertCount(2, $requestedUrls);
    }

    public function testPaginationCannotFollowAnotherOrigin(): void
    {
        $client = new AutoupdateGitHubClient(10, static fn(): array => [
            'status' => 200,
            'body' => '[]',
            'headers' => ['Link: <https://example.com/repos?page=2>; rel="next"'],
        ]);

        try {
            $client->requestPaginatedJson('https://api.github.com/orgs/OGSteam/repos?per_page=100');
            self::fail('An exception was expected.');
        } catch (AutoupdateGitHubException $exception) {
            self::assertSame('pagination', $exception->getReason());
        }
    }

    public function testValidRemoteResponseReplacesCache(): void
    {
        $cacheFile = $this->temporaryDirectory . DIRECTORY_SEPARATOR . 'releases.json';
        file_put_contents($cacheFile, '[{"tag_name":"1.0.0"}]');
        $client = new AutoupdateGitHubClient(10, static fn(): array => [
            'status' => 200,
            'body' => '[{"tag_name":"2.0.0"}]',
        ]);

        $result = (new AutoupdateGitHubCache($client))->fetchJson(
            'https://api.github.com/repos/OGSteam/ogspy/releases',
            $cacheFile,
            true
        );

        self::assertTrue($result['refreshed']);
        self::assertFalse($result['stale']);
        self::assertSame('2.0.0', $result['data'][0]['tag_name']);
        self::assertSame($result['data'], json_decode((string)file_get_contents($cacheFile), true));
    }

    public function testLastValidCacheIsUsedWhenRefreshFails(): void
    {
        $cacheFile = $this->temporaryDirectory . DIRECTORY_SEPARATOR . 'releases.json';
        file_put_contents($cacheFile, '[{"tag_name":"1.0.0"}]');
        $client = new AutoupdateGitHubClient(10, static fn(): array => [
            'status' => 503,
            'body' => '{"message":"unavailable"}',
        ]);

        $result = (new AutoupdateGitHubCache($client))->fetchJson(
            'https://api.github.com/repos/OGSteam/ogspy/releases',
            $cacheFile,
            true
        );

        self::assertFalse($result['refreshed']);
        self::assertTrue($result['stale']);
        self::assertSame('1.0.0', $result['data'][0]['tag_name']);
        self::assertInstanceOf(AutoupdateGitHubException::class, $result['error']);
    }

    public function testUnexpectedJsonObjectDoesNotReplaceValidListCache(): void
    {
        $cacheFile = $this->temporaryDirectory . DIRECTORY_SEPARATOR . 'releases.json';
        file_put_contents($cacheFile, '[{"tag_name":"1.0.0"}]');
        $client = new AutoupdateGitHubClient(10, static fn(): array => [
            'status' => 200,
            'body' => '{"message":"unexpected response"}',
        ]);

        $result = (new AutoupdateGitHubCache($client))->fetchJson(
            'https://api.github.com/repos/OGSteam/ogspy/releases',
            $cacheFile,
            true
        );

        self::assertTrue($result['stale']);
        self::assertSame('1.0.0', $result['data'][0]['tag_name']);
        self::assertSame('invalid_json', $result['error']?->getReason());
        self::assertSame('[{"tag_name":"1.0.0"}]', file_get_contents($cacheFile));
    }

    public function testFailureWithoutValidCacheIsNotHidden(): void
    {
        $cacheFile = $this->temporaryDirectory . DIRECTORY_SEPARATOR . 'releases.json';
        file_put_contents($cacheFile, 'invalid-json');
        $client = new AutoupdateGitHubClient(10, static fn(): array => [
            'status' => 503,
            'body' => '{"message":"unavailable"}',
        ]);

        $this->expectException(AutoupdateGitHubException::class);
        (new AutoupdateGitHubCache($client))->fetchJson(
            'https://api.github.com/repos/OGSteam/ogspy/releases',
            $cacheFile,
            true
        );
    }
}
