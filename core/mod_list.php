<?php

/**
 * Autoupdate repository discovery and GitHub access.
 *
 * @package [Mod] Autoupdate
 */

require_once __DIR__ . '/GitHubClient.php';

/** @return array<int, array<string, string>>|false */
function getRepositorylist(): array|false
{
    $cacheFile = './mod/autoupdate/tmp/repo_list.json';
    $lastUpdate = (int)mod_get_option('LAST_REPO_LIST');
    $refreshCycle = (int)mod_get_option('CYCLEMAJ');
    $requestUrl = 'https://api.github.com/orgs/ogsteam/repos?type=all&per_page=100';
    $refresh = time() > ($lastUpdate + $refreshCycle * 3600);

    try {
        $result = autoupdate_github_cache()->fetchJson($requestUrl, $cacheFile, $refresh);
    } catch (AutoupdateGitHubException $exception) {
        autoupdate_log_github_failure($exception, $requestUrl, false);
        mod_set_option('LAST_REPO_LIST', 0);
        return false;
    }

    if ($result['refreshed']) {
        mod_set_option('LAST_REPO_LIST', time());
    } elseif ($result['stale'] && $result['error'] instanceof AutoupdateGitHubException) {
        autoupdate_log_github_failure($result['error'], $requestUrl, true);
    }

    $repositories = [];
    foreach ($result['data'] as $repository) {
        if (!is_array($repository) || !isset($repository['name'], $repository['url'])) {
            continue;
        }

        $repositoryName = (string)$repository['name'];
        if (str_starts_with($repositoryName, 'mod-')) {
            $repositoryName = substr($repositoryName, 4);
        } elseif ($repositoryName !== 'ogspy') {
            continue;
        }

        $repositories[] = [
            'nom' => $repositoryName,
            'description' => (string)($repository['description'] ?? ''),
            'resource_uri' => (string)$repository['url'],
            'owner' => 'OGSteam',
        ];
    }

    return $repositories;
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
        $result = autoupdate_github_cache()->fetchJson($requestUrl, $cacheFile, $refresh);
    } catch (AutoupdateGitHubException $exception) {
        autoupdate_log_github_failure($exception, $requestUrl, false);
        $log->error($lang['autoupdate_tableau_error1'] . $repoName);
        mod_del_option('LAST_MOD_UPDATE-' . $repoName);
        return '-1';
    }

    if ($result['refreshed']) {
        mod_set_option('LAST_MOD_UPDATE-' . $repoName, time());
    } elseif ($result['stale'] && $result['error'] instanceof AutoupdateGitHubException) {
        autoupdate_log_github_failure($result['error'], $requestUrl, true);
    }

    $versions = ['release' => '', 'beta' => ''];
    foreach ($result['data'] as $release) {
        if (!is_array($release) || !isset($release['tag_name'], $release['prerelease'])) {
            continue;
        }

        $tagName = (string)$release['tag_name'];
        $channel = $release['prerelease'] ? 'beta' : 'release';
        if ($tagName !== '' && version_compare($tagName, $versions[$channel], '>')) {
            $versions[$channel] = $tagName;
        }
    }

    if ($versions['release'] === '' && $versions['beta'] === '') {
        $log->error($lang['autoupdate_tableau_error4'] . ' ' . $repoName);
        return '-1';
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
function github_Request(string $request): string|false
{
    try {
        return autoupdate_github_client()->request($request);
    } catch (AutoupdateGitHubException $exception) {
        autoupdate_log_github_failure($exception, $request, false);
        return false;
    }
}

function autoupdate_github_client(): AutoupdateGitHubClient
{
    return new AutoupdateGitHubClient();
}

function autoupdate_github_cache(): AutoupdateGitHubCache
{
    return new AutoupdateGitHubCache(autoupdate_github_client());
}

function autoupdate_log_github_failure(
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
