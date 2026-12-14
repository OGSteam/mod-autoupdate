<?php

global $lang, $user_data, $log;

const AUTOUPDATE_MODULE_TEMP_ROOT = './mod/autoupdate/tmp';

if (!defined('IN_SPYOGAME')) {
    die('Hacking attempt');
}

require_once 'views/page_header.php';

$requestMethod = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$requestInput = $requestMethod === 'POST' ? $_POST : $_GET;
$identifier = $requestInput['mod'] ?? null;

$shapeDenial = autoupdateValidateUpgradeShape($user_data, $requestInput, 'mod');
if ($shapeDenial !== null) {
    $denial = $shapeDenial;
} else {
    $trustedModules = array_values(array_unique(array_merge(
        ['autoupdate'],
        array_filter(
            autoupdateCachedRepositoryNames(),
            static fn(string $name): bool => $name !== 'ogspy'
        )
    )));

    $denial = $requestMethod === 'POST'
        ? autoupdateValidateUpgradeExecution(
            $user_data,
            $requestMethod,
            $requestInput,
            'mod',
            $trustedModules,
            static fn(string $submittedToken): bool => token::statiCheckToken($submittedToken)
        )
        : autoupdateValidateUpgradeSelection($user_data, $requestInput, 'mod', $trustedModules);
}

if ($denial !== null) {
    autoupdateLogUpgradeDenial($denial, 'mod', $identifier);
    autoupdateDisplayUpgradeError(autoupdateUpgradeDenialMessage($denial));
    return;
}

$modRoot = autoupdateResolveTrustedIdentifier($identifier, $trustedModules);
if ($modRoot === null) {
    autoupdateLogUpgradeDenial('invalid_identifier', 'mod', $identifier);
    autoupdateDisplayUpgradeError(autoupdateUpgradeDenialMessage('invalid_identifier'));
    return;
}
if (autoupdateBlockedBySelfUpdate($requiredVersion = autoupdateRequiredSelfUpdate(), $modRoot)) {
    autoupdateDisplaySelfUpdateRequired($requiredVersion, $lang);
    return;
}
$modTag = (string)$requestInput['tag'];
$versions = getRepositoryVersion($modRoot);

if (!is_array($versions) || empty($versions[$modTag])) {
    $log->warning('No official module version available', [
        'module' => $modRoot,
        'tag' => $modTag,
    ]);
    autoupdateDisplayUpgradeError('No official version is available for this module and channel.');
    return;
}

$targetVersion = (string)$versions[$modTag];

if ($requestMethod === 'POST') {
    $repository = getRepositoryDetails($modRoot);
    if ($repository === false) {
        autoupdateDisplayUpgradeError('The requested module repository is unavailable.');
        return;
    }

    if (!is_writable(AUTOUPDATE_MODULE_TEMP_ROOT)) {
        $log->error('Autoupdate temporary directory is not writable', ['module' => $modRoot]);
        autoupdateDisplayUpgradeError('The Autoupdate temporary directory is not writable.');
        return;
    }

    $downloadUrl = $repository['resource_uri']
        . '/zipball/'
        . $targetVersion;

    $moduleTempDirectory = AUTOUPDATE_MODULE_TEMP_ROOT . '/stage-' . bin2hex(random_bytes(8));
    $archiveFile = null;
    try {
        $archiveFile = autoupdateSaveArchive(githubRequest($downloadUrl), AUTOUPDATE_MODULE_TEMP_ROOT);
        $sourceDirectory = autoupdateExtractModuleArchive($archiveFile, $moduleTempDirectory);
        if (!check_ogspy_version_bcopy(basename($moduleTempDirectory) . '/' . basename($sourceDirectory), $modRoot)) {
            throw new AutoupdateFilesystemException($lang['autoupdate_MaJ_errorversionogspy']);
        }
        $result = null;
        $backup = autoupdateApplyDirectory(
            $sourceDirectory,
            './mod/' . $modRoot,
            null,
            static function () use ($modRoot, &$result): void {
                $result = upgrade_ogspy_mod($modRoot);
            }
        );
        echo '<p>' . htmlspecialchars($lang['autoupdate_MaJ_unzipok'], ENT_QUOTES, 'UTF-8') . '</p>';
        echo $result;
        if ($backup !== null) {
            echo '<p>Backup: ' . htmlspecialchars($backup, ENT_QUOTES, 'UTF-8') . '</p>';
        }
    } catch (Throwable $exception) {
        $log->error('Module update failed', ['module' => $modRoot, 'exception' => $exception]);
        autoupdateDisplayUpgradeError($exception->getMessage());
    } finally {
        if (is_dir($moduleTempDirectory)) {
            try {
                autoupdateRemoveTree($moduleTempDirectory);
            } catch (Throwable $cleanupError) {
                $log->error('Module staging cleanup failed', ['exception' => $cleanupError]);
            }
        }
        if ($archiveFile !== null && is_file($archiveFile) && !unlink($archiveFile)) {
            $log->error('Module archive cleanup failed', ['archive' => $archiveFile]);
        }
    }
} else {
    $csrfToken = token::staticGetToken(600, 'autoupdate_mod_upgrade');
    ?>
    <table class="og-table og-full-table">
        <thead>
        <tr>
            <th><?= htmlspecialchars($lang['autoupdate_MaJ_wantupdate'] . $modRoot . ' ' . $targetVersion . ' ?', ENT_QUOTES, 'UTF-8') ?></th>
        </tr>
        </thead>
        <tbody>
        <tr>
            <td>
                <form action="index.php?action=autoupdate&amp;sub=mod_upgrade" method="post">
                    <input type="hidden" name="mod" value="<?= htmlspecialchars($modRoot, ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="tag" value="<?= htmlspecialchars($modTag, ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="confirmed" value="yes">
                    <input type="hidden" name="token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
                    <button class="og-button og-button-little" type="submit"><?= htmlspecialchars($lang['autoupdate_MaJ_linkupdate'], ENT_QUOTES, 'UTF-8') ?></button>
                </form>
            </td>
        </tr>
        </tbody>
    </table>
    <?php
}

echo '<p><a href="index.php?action=autoupdate">'
    . htmlspecialchars($lang['autoupdate_tableau_back'], ENT_QUOTES, 'UTF-8')
    . '</a></p>';
