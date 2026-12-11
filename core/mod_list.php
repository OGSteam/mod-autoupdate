<?php

/**
 * Autoupdate repository discovery and GitHub access.
 *
 * @package [Mod] Autoupdate
 */

require_once __DIR__ . '/GitHubClient.php';

const AUTOUPDATE_GITHUB_ORGANIZATION = 'OGSteam';

/** @return array<int, array<string, string>>|false */
function getRepositorylist(): array|false
{
    $cacheFile = './mod/autoupdate/tmp/repo_list.json';
    $lastUpdate = (int)mod_get_option('LAST_REPO_LIST');
    $refreshCycle = (int)mod_get_option('CYCLEMAJ');
    $requestUrl = 'https://api.github.com/orgs/ogsteam/repos?type=all&per_page=100';
    $refresh = time() > ($lastUpdate + $refreshCycle * 3600);

    try {
        $result = autoupdateGithubCache()->fetchJson($requestUrl, $cacheFile, $refresh);
    } catch (AutoupdateGitHubException $exception) {
        autoupdateLogGithubFailure($exception, $requestUrl, false);
        mod_set_option('LAST_REPO_LIST', 0);
        return false;
    }

    if ($result['refreshed']) {
        mod_set_option('LAST_REPO_LIST', time());
    } elseif ($result['stale'] && $result['error'] instanceof AutoupdateGitHubException) {
        autoupdateLogGithubFailure($result['error'], $requestUrl, true);
    }

    return autoupdateMapRepositories($result['data']);
}

/**
 * @param array<mixed> $data
 * @return array<int, array<string, string>>
 */
function autoupdateMapRepositories(array $data): array
{
    $repositories = [];
    foreach ($data as $repository) {
        if (!is_array($repository) || !isset($repository['name'])) {
            continue;
        }

        $githubRepositoryName = (string)$repository['name'];
        if ($githubRepositoryName === 'ogspy') {
            $repositoryName = 'ogspy';
        } elseif (preg_match('/^mod-([a-zA-Z0-9][a-zA-Z0-9._-]{0,95})$/D', $githubRepositoryName, $matches) === 1) {
            $repositoryName = $matches[1];
        } else {
            continue;
        }

        $repositories[] = [
            'nom' => $repositoryName,
            'description' => (string)($repository['description'] ?? ''),
            'resource_uri' => 'https://api.github.com/repos/'
                . AUTOUPDATE_GITHUB_ORGANIZATION
                . '/'
                . $githubRepositoryName,
            'owner' => AUTOUPDATE_GITHUB_ORGANIZATION,
        ];
    }

    return $repositories;
}

/** @return array<int, string> */
function autoupdateCachedRepositoryNames(string $cacheFile = './mod/autoupdate/tmp/repo_list.json'): array
{
    $repositoryNames = [];
    if (is_readable($cacheFile)) {
        $contents = file_get_contents($cacheFile);
        if ($contents !== false) {
            try {
                $data = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                $data = null;
            }

            if (is_array($data) && array_is_list($data)) {
                $repositoryNames = array_column(autoupdateMapRepositories($data), 'nom');
            }
        }
    }

    return $repositoryNames;
}

/**
 * @return array<string, string>|false
 */
function getRepositoryDetails(string $repoName): array|false
{
    $repositories = getRepositorylist();
    if (!is_array($repositories)) {
        return false;
    }

    foreach ($repositories as $repository) {
        if ($repository['nom'] === $repoName) {
            return $repository;
        }
    }

    return false;
}

/**
 * @return array{release: string, beta: string|null}|string
 */
function getRepositoryVersion(string $repoName): array|string
{
    global $lang, $log;

    $repository = getRepositoryDetails($repoName);
    if ($repository === false) {
        return '-1';
    }

    $requestUrl = $repository['resource_uri'] . '/releases';
    $cacheFile = './mod/autoupdate/tmp/' . $repoName . '.json';
    $lastUpdate = (int)mod_get_option('LAST_MOD_UPDATE-' . $repoName);
    $refreshCycle = (int)mod_get_option('CYCLEMAJ');
    $refresh = time() > ($lastUpdate + $refreshCycle * 3600);

    try {
        $result = autoupdateGithubCache()->fetchJson($requestUrl, $cacheFile, $refresh);
    } catch (AutoupdateGitHubException $exception) {
        autoupdateLogGithubFailure($exception, $requestUrl, false);
        $log->error($lang['autoupdate_tableau_error1'] . $repoName);
        mod_del_option('LAST_MOD_UPDATE-' . $repoName);
        return '-1';
    }

    if ($result['refreshed']) {
        mod_set_option('LAST_MOD_UPDATE-' . $repoName, time());
    } elseif ($result['stale'] && $result['error'] instanceof AutoupdateGitHubException) {
        autoupdateLogGithubFailure($result['error'], $requestUrl, true);
    }

    $versions = autoupdateSelectRepositoryVersions($result['data']);

    if ($versions['release'] === '' && $versions['beta'] === '') {
        $log->error($lang['autoupdate_tableau_error4'] . ' ' . $repoName);
        $versions = '-1';
    }

    return $versions;
}

/**
 * @param array<mixed> $releases
 * @return array{release: string, beta: string|null}
 */
function autoupdateSelectRepositoryVersions(array $releases): array
{
    $versions = ['release' => '', 'beta' => ''];

    foreach ($releases as $release) {
        if (!is_array($release) || !isset($release['tag_name'], $release['prerelease'])) {
            continue;
        }

        $tagName = (string)$release['tag_name'];
        $channel = $release['prerelease'] ? 'beta' : 'release';
        if ($tagName !== '' && version_compare($tagName, $versions[$channel], '>')) {
            $versions[$channel] = $tagName;
        }
    }

    if ($versions['beta'] !== '' && version_compare($versions['release'], $versions['beta'], '>')) {
        $versions['beta'] = null;
    }

    return $versions;
}

/**
 * Compatibility wrapper used by update downloads.
 *
 * @return string|false
 */
function githubRequest(string $request): string|false
{
    try {
        return autoupdateGithubClient()->request($request);
    } catch (AutoupdateGitHubException $exception) {
        autoupdateLogGithubFailure($exception, $request, false);
        return false;
    }
}

function autoupdateGithubClient(): AutoupdateGitHubClient
{
    return new AutoupdateGitHubClient();
}

function autoupdateGithubCache(): AutoupdateGitHubCache
{
    return new AutoupdateGitHubCache(autoupdateGithubClient());
}

function autoupdateLogGithubFailure(
    AutoupdateGitHubException $exception,
    string $requestUrl,
    bool $usingCachedResponse
): void {
    global $log;

    $log->warning('Autoupdate GitHub request failed', [
        'reason' => $exception->getReason(),
        'status_code' => $exception->getStatusCode(),
        'request_url' => $requestUrl,
        'using_cached_response' => $usingCachedResponse,
    ]);
}
