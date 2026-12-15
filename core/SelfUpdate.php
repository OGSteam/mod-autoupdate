<?php

function autoupdateRequiredSelfUpdateVersion(?string $installedVersion, array|string $availableVersions): ?string
{
    if ($installedVersion === null || $installedVersion === '' || !is_array($availableVersions)) {
        return null;
    }
    $release = $availableVersions['release'] ?? null;
    return is_string($release) && $release !== '' && version_compare($release, $installedVersion, '>')
        ? $release
        : null;
}

function autoupdateBlockedBySelfUpdate(?string $requiredVersion, string $target): bool
{
    return $requiredVersion !== null && $target !== 'autoupdate';
}

function autoupdateRequiredSelfUpdate(): ?string
{
    global $db;

    static $checked = false;
    static $required = null;
    if ($checked) {
        return $required;
    }
    $checked = true;

    $query = "SELECT version FROM " . TABLE_MOD . " WHERE root = 'autoupdate' LIMIT 1";
    $result = $db->sql_query($query);
    $row = $db->sql_fetch_assoc($result);
    $installed = is_array($row) ? (string)($row['version'] ?? '') : null;
    $required = autoupdateRequiredSelfUpdateVersion($installed, getRepositoryVersion('autoupdate'));
    return $required;
}

function autoupdateDisplaySelfUpdateRequired(string $version, array $lang): void
{
    $message = $lang['autoupdate_self_update_required']
        ?? 'Update Autoupdate before installing or updating OGSpy or other modules.';
    $action = $lang['autoupdate_self_update_action'] ?? 'Update Autoupdate';
    echo '<div class="og-msg og-msg-warning autoupdate-update-required"><p>'
        . htmlspecialchars($message, ENT_QUOTES, 'UTF-8') . '</p>'
        . '<a class="og-button" href="index.php?action=autoupdate&amp;sub=mod_upgrade&amp;mod=autoupdate&amp;tag=release">'
        . htmlspecialchars($action . ' ' . $version, ENT_QUOTES, 'UTF-8') . '</a></div>';
}
