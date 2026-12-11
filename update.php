<?php

/**
 * Autoupdate update script
 * @package [Mod] Autoupdate
 * @subpackage main
 * @author Bartheleway <contactbarthe@g.q-le-site.webou.net>
 * @copyright Copyright &copy; 2016, https://ogsteam.eu/
 * @license https://opensource.org/licenses/gpl-license.php GNU Public License
 * @version 2.1.9
 */
if (!defined('IN_SPYOGAME')) {
    die("Hacking attempt");
}
require_once __DIR__ . '/core/Config.php';

global $log, $user_data;

$mod_folder = "autoupdate";
$mod_name = "autoupdate";

update_mod($mod_folder, $mod_name);

$addedOptions = autoupdateEnsureConfigDefaults(
    static fn(string $name): mixed => mod_get_option($name),
    static fn(string $name, string $value): bool => mod_set_option($name, $value)
);
$legacySecretRemoved = autoupdateRemoveLegacySecret(
    static fn(string $name): mixed => mod_get_option($name),
    static fn(string $name): bool => mod_del_option($name)
);

$log->info('Autoupdate configuration migrated', [
    'added_options' => $addedOptions,
    'legacy_secret_removed' => $legacySecretRemoved,
    'user_id' => $user_data['id'] ?? 'unknown',
]);
