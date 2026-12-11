<?php

const AUTOUPDATE_UPGRADE_TAGS = ['release', 'beta'];

/**
 * Validate a module or OGSpy update selection without network or file access.
 *
 * @param array<string, mixed> $userData
 * @param array<string, mixed> $input
 * @param array<int, string> $allowedIdentifiers
 */
function autoupdateValidateUpgradeSelection(
    array $userData,
    array $input,
    string $kind,
    array $allowedIdentifiers
): ?string {
    $denial = autoupdateValidateUpgradeShape($userData, $input, $kind);
    if ($denial !== null) {
        return $denial;
    }

    if (autoupdateResolveTrustedIdentifier($input[$kind], $allowedIdentifiers) === null) {
        return 'invalid_identifier';
    }

    return null;
}

/**
 * Return the canonical identifier from the trusted list, never the request value.
 *
 * @param array<int, string> $allowedIdentifiers
 */
function autoupdateResolveTrustedIdentifier(mixed $requestedIdentifier, array $allowedIdentifiers): ?string
{
    if (!is_string($requestedIdentifier)) {
        return null;
    }

    foreach ($allowedIdentifiers as $trustedIdentifier) {
        if (hash_equals($trustedIdentifier, $requestedIdentifier)) {
            return $trustedIdentifier;
        }
    }

    return null;
}

/**
 * Validate authorization and input shape before reading caches or using the network.
 *
 * @param array<string, mixed> $userData
 * @param array<string, mixed> $input
 */
function autoupdateValidateUpgradeShape(array $userData, array $input, string $kind): ?string
{
    $isAdmin = ($userData['admin'] ?? 0) == 1;
    $isCoadmin = ($userData['coadmin'] ?? 0) == 1;

    if (!$isAdmin && !($kind === 'mod' && $isCoadmin)) {
        return 'access_denied';
    }

    if (!in_array($kind, ['mod', 'tool'], true)) {
        return 'invalid_kind';
    }

    $identifier = $input[$kind] ?? null;
    if (!is_string($identifier)
        || preg_match('/^[a-zA-Z0-9][a-zA-Z0-9._-]{0,99}$/', $identifier) !== 1
    ) {
        return 'invalid_identifier';
    }

    if (!is_string($input['tag'] ?? null) || !in_array($input['tag'], AUTOUPDATE_UPGRADE_TAGS, true)) {
        return 'invalid_tag';
    }

    return null;
}

/**
 * Validate all preconditions before an update can mutate the installation.
 *
 * @param array<string, mixed> $userData
 * @param array<string, mixed> $input
 * @param array<int, string> $allowedIdentifiers
 * @param callable(string): bool $tokenValidator
 */
function autoupdateValidateUpgradeExecution(
    array $userData,
    string $method,
    array $input,
    string $kind,
    array $allowedIdentifiers,
    callable $tokenValidator
): ?string {
    $denial = autoupdateValidateUpgradeSelection($userData, $input, $kind, $allowedIdentifiers);
    if ($denial !== null) {
        return $denial;
    }

    if ($method !== 'POST') {
        return 'not_post';
    }

    if (($input['confirmed'] ?? '') !== 'yes') {
        return 'invalid_confirm';
    }

    $submittedToken = $input['token'] ?? null;
    if (!is_string($submittedToken) || !$tokenValidator($submittedToken)) {
        return 'invalid_token';
    }

    return null;
}

function autoupdateUpgradeDenialMessage(string $denial): string
{
    return match ($denial) {
        'access_denied' => 'You are not allowed to perform this update.',
        'not_post' => 'Updates must be submitted with a POST request.',
        'invalid_confirm' => 'The update confirmation is invalid.',
        'invalid_token' => 'The security token is invalid or expired.',
        'invalid_tag' => 'The requested release channel is invalid.',
        'invalid_identifier', 'invalid_kind' => 'The requested update target is invalid.',
        default => 'The update request is invalid.',
    };
}

function autoupdateLogUpgradeDenial(string $denial, string $kind, mixed $identifier): void
{
    global $log, $user_data;

    $log->warning('Autoupdate request denied', [
        'reason' => $denial,
        'kind' => $kind,
        'identifier' => is_scalar($identifier) ? (string)$identifier : gettype($identifier),
        'user_id' => $user_data['id'] ?? 'unknown',
        'ip' => $_SERVER['REMOTE_ADDR'] ?? 'unknown',
    ]);
}

function autoupdateDisplayUpgradeError(string $message): void
{
    echo '<p class="og-error">' . htmlspecialchars($message, ENT_QUOTES, 'UTF-8') . '</p>';
}
