<?php

/** @return array<int, string> */
function autoupdateAppliedOgspyMigrations($db, string $tablePrefix): array
{
    $result = $db->sql_query("SELECT migration FROM `{$tablePrefix}migrations` WHERE success = 1");
    $versions = [];
    while ($row = $db->sql_fetch_assoc($result)) {
        $versions[] = (string)$row['migration'];
    }
    return $versions;
}

function autoupdateOgspyDbVersion($db, string $tablePrefix): ?string
{
    $result = $db->sql_query("SELECT value FROM `{$tablePrefix}config` WHERE name = 'version'");
    $row = $db->sql_fetch_assoc($result);
    return $row === false || $row === null ? null : (string)$row['value'];
}

function autoupdateRunOgspyUpgrade($db, string $tablePrefix, object $migrationManager, object $upgradeManager): void
{
    $before = autoupdateAppliedOgspyMigrations($db, $tablePrefix);
    $previousVersion = autoupdateOgspyDbVersion($db, $tablePrefix);

    try {
        $result = $upgradeManager->checkAndUpgrade();
        if (($result['status'] ?? null) !== 'success') {
            throw new AutoupdateFilesystemException('OGSpy migration failed: ' . ($result['error'] ?? $result['message'] ?? 'unknown error'));
        }
    } catch (Throwable $failure) {
        try {
            $applied = array_diff(autoupdateAppliedOgspyMigrations($db, $tablePrefix), $before);
            rsort($applied, SORT_STRING);
            foreach ($applied as $version) {
                $migrationManager->rollbackMigration($version);
            }
            if ($previousVersion !== null) {
                $escapedVersion = $db->sql_escape_string($previousVersion);
                $db->sql_query("UPDATE `{$tablePrefix}config` SET value = '{$escapedVersion}' WHERE name = 'version'");
            }
        } catch (Throwable $rollbackFailure) {
            throw new AutoupdateFilesystemException('OGSpy SQL rollback failed after upgrade error: ' . $failure->getMessage(), 0, $rollbackFailure);
        }
        throw $failure;
    }
}
