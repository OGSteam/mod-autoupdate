<?php

/**
 * Autoupdate common functions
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

require_once __DIR__ . '/ModManifest.php';

/**
 * Returns an array of installed mods with their name, root, and version.
 * Each entry in the array is an associative array with keys 'name', 'root', and 'version'.
 * @return array
 */
function get_installed_mod_list()
{

    global $db;
    $sql = "SELECT title,root,version from " . TABLE_MOD;
    $res = $db->sql_query($sql, false, true);

    $i = 0;
    while (list($modname, $modroot, $modversion) = $db->sql_fetch_row($res)) {
        $installed_mods[$i]['name'] = $modname;
        $installed_mods[$i]['root'] = $modroot;
        $installed_mods[$i++]['version'] = $modversion;
    }
    return $installed_mods;
}

/**
 *
 */
function versionmod()
{
    global $db, $pub_action;
    $sql = "SELECT version FROM " . TABLE_MOD . " WHERE action = '" . $pub_action . "' LIMIT 1";
    $query = $db->sql_query($sql);
    $fetch = $db->sql_fetch_assoc($query);
    return $fetch['version'];
}

/**
 * @param $mod
 * @return string
 */
function upgrade_ogspy_mod($mod)
{
    global $db, $lang, $log;
    // On vérifie si le mod est déjà installé
    $check = "SELECT title FROM " . TABLE_MOD . " WHERE root='" . $mod . "'";
    $query_check = $db->sql_query($check);
    $result_check = $db->sql_numrows($query_check);

    if ($result_check != 0) {
        // Si le mod existe, on fait une mise à jour
        if (file_exists("mod/" . $mod . "/update.php")) {
            require_once("mod/" . $mod . "/update.php");
            generate_mod_cache();
            $log->info("Module update completed successfully", [
                'module' => $mod,
                'action' => 'mod_update',
                'update_file' => "mod/" . $mod . "/update.php"
            ]);
            $maj = $lang['autoupdate_tableau_uptodateok'] . "<br>\n<br>\n";
        } else {
            $log->warning("Module update file missing", [
                'module' => $mod,
                'action' => 'mod_update_failed',
                'missing_file' => "mod/" . $mod . "/update.php",
                'message' => "Update file update.php not found for module {$mod}"
            ]);
            throw new AutoupdateFilesystemException('Module update.php is missing.');
        }
        return $maj;
    } else {
        // Si le mod n'existe pas, on fait une installation
        if (file_exists("mod/" . $mod . "/install.php")) {
            require_once("mod/" . $mod . "/install.php");
            generate_all_cache();
            $log->info("Module installation completed successfully", [
                'module' => $mod,
                'action' => 'mod_install',
                'install_file' => "mod/" . $mod . "/install.php"
            ]);
            $maj = $lang['autoupdate_tableau_installok'] . "<br><br>";
        } else {
            $log->warning("Module installation file missing", [
                'module' => $mod,
                'action' => 'mod_install_failed',
                'missing_file' => "mod/" . $mod . "/install.php",
                'message' => "Install file install.php not found for module {$mod}"
            ]);
            throw new AutoupdateFilesystemException('Module install.php is missing.');
        }
        return $maj;
    }
}

/**
 * @param $dir
 */
function rrmdir($dir)
{
    if (is_dir($dir)) {
        $objects = scandir($dir);
        foreach ($objects as $object) {
            if ($object != "." && $object != "..") {
                if (filetype($dir . "/" . $object) == "dir") {
                    rrmdir($dir . "/" . $object);
                } else {
                    unlink($dir . "/" . $object);
                }
            }
        }
        reset($objects);
        rmdir($dir);
    }
}

// copies files and non-empty directories
/**
 * @param $src
 * @param $dst
 */
function rcopy($src, $dst)
{
    if (is_dir($src)) {
        if (!is_dir($dst)) {
            mkdir($dst);
        }
        $files = scandir($src);
        foreach ($files as $file) {
            if ($file != "." && $file != "..") {
                rcopy("$src/$file", "$dst/$file");
            }
        }
    } elseif (file_exists($src)) {
        copy($src, $dst);
    }
}

/**
 * Affiche sous forme de tableau table à 2 colonnes les fichiers du zip et son état.
 * @param $tableau
 * @param string $type
 */
function tableau($tableau, string $type = "maj")
{
    global $lang;

    foreach ($tableau as $key => $value) {
        $fichier = explode("/", $key);
        $nom = "";
        for ($i = 1; $i < count($fichier); $i++) {
            if (count($fichier) >= 3 && count($fichier) != $i && $i > 1) {
                $slash = "/";
            } else {
                $slash = "";
            }
            $nom .= $slash . $fichier[$i];
        }
        $explode = explode(".", $key);
        if ($nom != "" && $explode[0] != $key) {
            if ($type == "maj") {
                $etat = $lang['autoupdate_MaJ_uptodateok'];
            } elseif ($type == "down") {
                $etat = $lang['autoupdate_MaJ_downok'];
            }
            echo "\t" . '<tr>' . "\n";
            echo "\t\t" . '<td class="a">' . $nom . '</td>' . "\n";
            echo "\t\t" . '<td class="a">' . $etat . '</td>' . "\n";
            echo "\t" . '</tr>' . "\n";
        }
    }
}

/**
 * Vérifie la version d'ogspy avant installation
 *
 * @param $mod_folder
 * @return bool
 */
function check_ogspy_version_bcopy($mod_folder, ?string $expectedRoot = null)
{
    global $server_config, $log;
    $directory = 'mod/autoupdate/tmp/' . $mod_folder;
    try {
        $manifest = autoupdateLoadModManifest($directory, $expectedRoot);
    } catch (Throwable $exception) {
        $log->error('Invalid module manifest', [
            'module' => $mod_folder,
            'error' => $exception->getMessage(),
        ]);
        return false;
    }

    if (version_compare($manifest['requires_ogspy'], $server_config['version']) > 0) {
        $log->error('Insufficient OGSpy version for module', [
            'module' => $mod_folder,
            'required_version' => $manifest['requires_ogspy'],
            'current_version' => $server_config['version'],
        ]);
        return false;
    }
    return true;
}
