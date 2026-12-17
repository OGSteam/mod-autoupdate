# Module OGSpy Autoupdate

Ce module permet de télécharger et de mettre à jour OGSpy et ses modules

## Pré Requis

* Nécessite OGSpy 4.1.0 [Dépôt OGSpy](https://github.com/ogsteam/ogspy)
* Modules PHP requies : json_decode, zip and enable allow_url_fopen

## Configuration

AutoUpdate utilise `composer.json` avec `extra.ogspy` comme seul manifeste. La version 3.2.10 se trouve dans `composer.json.version`, à côté de `name`, et non dans `extra.ogspy`. Il continue à accepter les modules qui utilisent uniquement l'ancien `version.txt` ; une archive qui contient les deux est refusée. `obsolete.list` retire l'ancien `version.txt` lors de la mise à jour.


Aucune configuration à réaliser même si des options sont disponibles pour afficher les versions développeur.

Autoupdate utilise l'accès public de GitHub. Il récupère toutes les pages de résultats, avec 100 dépôts par page, mais ne découvre que les dépôts publics.

## Métadonnées des modules

AutoUpdate accepte `composer.json` avec une section `extra.ogspy` décrivant le module, ou l'ancien `version.txt`. Un module ne doit pas contenir les deux fichiers. Un `composer.json` sans section `extra.ogspy` valide bloque la mise à jour. La version minimale d'OGSpy est indiquée par `requires_ogspy` ; le dossier et le fichier d'entrée doivent correspondre au module téléchargé. Le fichier `obsolete.list` d'AutoUpdate retire l'ancien `version.txt` lors de la mise à jour vers ce format.

## Fichiers obsolètes

Une version peut fournir un fichier `obsolete.list` à la racine d'un module, ou `install/obsolete.list` pour OGSpy. Chaque ligne contient le chemin relatif d'un fichier à retirer. Les lignes vides et celles qui commencent par `#` sont ignorées. Les fichiers absents de cette liste sont conservés, même s'ils ne figurent plus dans l'archive. Les chemins sont vérifiés avant la mise à jour ; les fichiers retirés restent dans la sauvegarde et sont restaurés si la mise à jour échoue. Pour OGSpy, la liste ne peut désigner que des fichiers, pas des répertoires.

La mise à jour d'OGSpy extrait d'abord l'archive dans un répertoire temporaire, puis copie les fichiers du cœur. Elle ignore entièrement `mod/`, même si l'archive contient des modules. Les modules installés se mettent à jour séparément.

Lorsqu'une version stable plus récente d'Autoupdate est détectée, les autres installations et mises à jour sont bloquées jusqu'à sa mise à jour. Les préversions ne déclenchent pas ce blocage.
## Pour nous contacter

* [Forum OGSteam](https://forum.ogsteam.eu) : Vous y trouverez notre équipe de support ainsi que l'invitation vers notre salon Discord

## Index Codacy

[![Codacy Badge](https://api.codacy.com/project/badge/Grade/c13a9e1d4d4f46598f1201619b54a6b2)](https://www.codacy.com/app/OGSteam/mod-autoupdate?utm_source=github.com&amp;utm_medium=referral&amp;utm_content=OGSteam/mod-autoupdate&amp;utm_campaign=Badge_Grade)

## Contact

* [Darknoon](https://github.com/darknoon29)
* (<https://www.ogsteam.eu>) ou Discord : (<https://discord.gg/Azcb67b>)

## Autoupdate (English)

Autoupdate is a mod for OGSpy that maintains all OGSpy Modules by download them or updates them. This module connects to Github API to verify updates every 24hrs.

The module is available in Franch, English, Spanish, Italian, Portuguese.

## How do I get set up?

* This module requires OGSpy to work correctly
* On server side, you need following PHP modules : json_decode, zip and enable allow_url_fopen
* Autoupdate uses GitHub's public API. It fetches every result page, with 100 repositories per page, but only discovers public repositories.

## Obsolete files

A release may provide `obsolete.list` at the module root, or `install/obsolete.list` for OGSpy. Each line names one relative path to remove; empty lines and lines beginning with `#` are ignored. Files not listed remain installed even when absent from the archive. Paths are validated before deployment, and removed files remain in the backup for rollback. OGSpy entries must name files, not directories.

An OGSpy update extracts the release into a temporary directory before copying core files. It leaves the entire `mod/` directory untouched, even when the release bundles modules. Installed modules are updated separately.

When a newer stable Autoupdate release is detected, other installations and updates are blocked until Autoupdate is updated. Prereleases do not trigger this block.

## Contribution guidelines

* As this mod can broke the OGSpy installation, the Pull Request Review is mandatory.
So if you need a modification, please Fork the mod to you user space and create the pull request when you have done all your new stuff :-)

* If possible, [read PHP Standards](https://www.php-fig.org/psr/)

## Contact (English Spoken)

* [Darknoon](https://github.com/darknoon29)
* [Forum](https://www.ogsteam.eu) ou [Discord](https://discord.gg/Azcb67b)
