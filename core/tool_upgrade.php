<?php

use Ogsteam\Ogspy\Model\Config_Model;

global $lang, $user_data, $log, $db, $table_prefix;

const AUTOUPDATE_OGSPY_TARGET = 'ogspy';
const AUTOUPDATE_OGSPY_ARCHIVE = './mod/autoupdate/tmp/ogspy.zip';
const AUTOUPDATE_OGSPY_TEMP_DIRECTORY = './mod/autoupdate/tmp/ogspy';

if (!defined('IN_SPYOGAME')) {
    die('Hacking attempt');
}

require_once 'views/page_header.php';

$requestMethod = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$requestInput = $requestMethod === 'POST' ? $_POST : $_GET;
$identifier = $requestInput['tool'] ?? null;
$trustedTools = [AUTOUPDATE_OGSPY_TARGET];

$denial = $requestMethod === 'POST'
    ? autoupdateValidateUpgradeExecution(
        $user_data,
        $requestMethod,
        $requestInput,
        'tool',
        $trustedTools,
        static fn(string $submittedToken): bool => token::statiCheckToken($submittedToken)
    )
    : autoupdateValidateUpgradeSelection($user_data, $requestInput, 'tool', $trustedTools);

if ($denial !== null) {
    autoupdateLogUpgradeDenial($denial, 'tool', $identifier);
    autoupdateDisplayUpgradeError(autoupdateUpgradeDenialMessage($denial));
    return;
}

$toolRoot = AUTOUPDATE_OGSPY_TARGET;
$toolTag = (string)$requestInput['tag'];
$versions = getRepositoryVersion('ogspy');

if (!is_array($versions) || empty($versions[$toolTag])) {
    $log->warning('No official OGSpy version available', ['tag' => $toolTag]);
    autoupdateDisplayUpgradeError('No official OGSpy version is available for this channel.');
    return;
}

$targetVersion = (string)$versions[$toolTag];

if ($requestMethod === 'POST') {
    if (!is_writable('.') || !is_writable('./install')) {
        $log->error('OGSpy update directories are not writable');
        autoupdateDisplayUpgradeError('The OGSpy root and install directories must be writable.');
        return;
    }

    $downloadUrl = 'https://github.com/OGSteam/'
        . $toolRoot
        . '/releases/download/'
        . $targetVersion
        . '/'
        . $toolRoot
        . '-'
        . $targetVersion
        . '.zip';

    echo "<table class='og-table og-full-table'>\n<thead>\n";
    echo '<tr><th>' . $lang['autoupdate_MaJ_rightscheck'] . "</th></tr>\n</thead>\n<tbody>\n";
    echo '<tr><td>' . $lang['autoupdate_MaJ_startdownload'] . "</td></tr>\n";

    $archive = githubRequest($downloadUrl);
    $archiveFile = AUTOUPDATE_OGSPY_ARCHIVE;
    if ($archive === false || file_put_contents($archiveFile, $archive) === false) {
        autoupdateDisplayUpgradeError($lang['autoupdate_tableau_error1'] . $toolRoot);
        echo '</tbody></table>';
        return;
    }

    $stagingDirectory = AUTOUPDATE_OGSPY_TEMP_DIRECTORY . '-' . bin2hex(random_bytes(8));
    try {
        $sourceDirectory = autoupdateExtractArchive($archiveFile, $stagingDirectory, false);
        autoupdateCopyTree($sourceDirectory, '.');
    } catch (Throwable $exception) {
        $log->error('OGSpy archive preparation failed', ['exception' => $exception]);
        autoupdateDisplayUpgradeError($lang['autoupdate_MaJ_unzipnotok']);
        echo '</tbody></table>';
        return;
    } finally {
        if (is_dir($stagingDirectory)) {
            autoupdateRemoveTree($stagingDirectory);
        }
        if (is_file($archiveFile)) {
            unlink($archiveFile);
        }
    }

    echo '<tr><td>' . $lang['autoupdate_MaJ_downok'] . "</td></tr>\n";

    $configModel = new Config_Model();
    $configModel->update_one(0, 'debug_log');
    $configModel->update_one(0, 'log_phperror');
    generate_config_cache();

    echo '<tr><td>Démarrage de la mise à jour automatique...</td></tr>' . "\n";
    try {
        require_once './install/MigrationManager.php';
        require_once './install/AutoUpgradeManager.php';
        require_once './install/version.php';

        $upgradeManager = new AutoUpgradeManager($db, $log, $table_prefix);
        $result = $upgradeManager->performUpgrade();

        if ($result['success']) {
            echo '<tr><td style="color: green;">✓ ' . $lang['autoupdate_MaJ_uptodateok'] . '</td></tr>' . "\n";
            if (!empty($result['migrations_applied'])) {
                echo '<tr><td>Migrations appliquées: '
                    . htmlspecialchars(implode(', ', $result['migrations_applied']), ENT_QUOTES, 'UTF-8')
                    . '</td></tr>' . "\n";
            }
        } else {
            echo '<tr><td class="og-error">Erreur: '
                . htmlspecialchars($result['error'], ENT_QUOTES, 'UTF-8')
                . '</td></tr>' . "\n";
        }
    } catch (Throwable $exception) {
        $log->error('Automatic OGSpy update failed', ['exception' => $exception]);
        echo '<tr><td class="og-error">Erreur lors de la mise à jour: '
            . htmlspecialchars($exception->getMessage(), ENT_QUOTES, 'UTF-8')
            . '</td></tr>' . "\n";
    }

    echo '<tr><td>' . $lang['autoupdate_MaJ_unzipok'] . "</td></tr>\n</tbody>\n</table>\n";
    redirection('index.php');
} else {
    $csrfToken = token::staticGetToken(600, 'autoupdate_tool_upgrade');
    ?>
    <table class="og-table og-full-table">
        <thead>
        <tr>
            <th><span style="color: red"><?= htmlspecialchars($lang['autoupdate_MaJtool_wantbackup'], ENT_QUOTES, 'UTF-8') ?></span></th>
        </tr>
        </thead>
        <tbody>
        <tr>
            <td><?= htmlspecialchars($lang['autoupdate_MaJtool_wantupdate'] . $toolRoot . ' ' . $targetVersion . ' ?', ENT_QUOTES, 'UTF-8') ?></td>
        </tr>
        <tr>
            <td>
                <form action="index.php?action=autoupdate&amp;sub=tool_upgrade" method="post">
                    <input type="hidden" name="tool" value="<?= htmlspecialchars($toolRoot, ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="tag" value="<?= htmlspecialchars($toolTag, ENT_QUOTES, 'UTF-8') ?>">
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
