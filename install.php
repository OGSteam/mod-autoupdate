<?php

/**
 * Autoupdate install script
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
// Ajout du module dans la table des mod de OGSpy
$is_ok = false;
$mod_folder = "autoupdate";
$is_ok = install_mod($mod_folder);
if ($is_ok) {
    //si besoin de créer des tables, a faire ici
    //Options par défaut.
    autoupdateEnsureConfigDefaults(
        static fn(string $name): mixed => mod_get_option($name),
        static fn(string $name, string $value): bool => mod_set_option($name, $value)
    );
} else {
    echo "<script>alert(\"Désolé, un problème a eu lieu pendant l'installation: corrigez les problèmes survenus et réessayez.\");</script>";
}
