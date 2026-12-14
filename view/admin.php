<?php

global $lang, $user_data, $log;

if (!defined('IN_SPYOGAME')) {
    die('Hacking attempt');
}

require_once __DIR__ . '/../core/Config.php';

if (($user_data['admin'] ?? 0) != 1) {
    autoupdateDisplayUpgradeError($lang['autoupdate_MaJ_rights']);
    return;
}

$errors = [];
$saved = false;
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $submittedToken = $_POST['token'] ?? null;
    if (!is_string($submittedToken) || !token::statiCheckToken($submittedToken)) {
        $errors[] = 'invalid_token';
    } else {
        $validation = autoupdateValidateConfigInput($_POST);
        $errors = $validation['errors'];
        if ($errors === []) {
            $previousValues = [
                'CYCLEMAJ' => (string)mod_get_option('CYCLEMAJ'),
                'MAJ_BETA' => (string)mod_get_option('MAJ_BETA'),
            ];
            foreach ($validation['values'] as $name => $value) {
                mod_set_option($name, $value);
            }
            $log->info('Autoupdate configuration changed', [
                'previous' => $previousValues,
                'current' => $validation['values'],
                'user_id' => $user_data['id'] ?? 'unknown',
            ]);
            $saved = true;
        }
    }
}

$cycleValue = (string)mod_get_option('CYCLEMAJ');
$betaValue = (string)mod_get_option('MAJ_BETA');
$csrfToken = token::staticGetToken(600, 'autoupdate_admin');

foreach ($errors as $error) {
    autoupdateDisplayUpgradeError(autoupdateConfigErrorMessage($error, $lang));
}
if ($saved) {
    echo '<p class="og-success">'
        . htmlspecialchars($lang['autoupdate_admin_saved'] ?? 'Configuration saved.', ENT_QUOTES, 'UTF-8')
        . '</p>';
}
?>
<form action="index.php?action=autoupdate&amp;sub=admin" method="post">
    <input type="hidden" name="token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
    <table class="og-table og-full-table">
        <thead>
        <tr>
            <th><?= $lang['autoupdate_admin_option'] ?></th>
            <th><?= $lang['autoupdate_admin_value'] ?><br><?= $lang['autoupdate_admin_value1'] ?></th>
        </tr>
        </thead>
        <tbody>
        <tr>
            <td><?= $lang['autoupdate_admin_beta'] ?><br><?= $lang['autoupdate_admin_beta1'] ?></td>
            <td>
                <label><input type="radio" name="majbeta" value="1" <?= $betaValue === '1' ? 'checked' : '' ?>> <?= $lang['autoupdate_admin_yes'] ?? 'Yes' ?></label>
                <span>|</span>
                <label><input type="radio" name="majbeta" value="0" <?= $betaValue === '0' ? 'checked' : '' ?>> <?= $lang['autoupdate_admin_no'] ?? 'No' ?></label>
            </td>
        </tr>
        <tr>
            <td><?= $lang['autoupdate_admin_frequency'] ?></td>
            <td>
                <label>
                    <input name="cycle" type="number" min="<?= AUTOUPDATE_CYCLE_MIN_HOURS ?>"
                           max="<?= AUTOUPDATE_CYCLE_MAX_HOURS ?>" required
                           value="<?= htmlspecialchars($cycleValue, ENT_QUOTES, 'UTF-8') ?>">
                </label>
            </td>
        </tr>
        <tr>
            <td colspan="2"><button class="og-button og-button-little" type="submit"><?= $lang['autoupdate_admin_valid'] ?></button></td>
        </tr>
        </tbody>
    </table>
</form>
