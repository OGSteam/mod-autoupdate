# Module OGSpy Autoupdate

Ce module permet de télécharger et de mettre à jour OGSpy et ses modules

## Pré Requis

* Nécessite OGSpy 3.3.2 [Dépot OGSpy](https://github.com/ogsteam/ogspy)
* Modules PHP requies : json_decode, zip and enable allow_url_fopen

## Configuration

Cette version intermédiaire conserve uniquement `version.txt` comme manifeste du module AutoUpdate. Elle sait télécharger des modules utilisant `composer.json` avec `extra.ogspy` ou l'ancien `version.txt` ; une archive qui contient les deux est refusée. Elle doit être publiée avant les modules qui migrent vers Composer.


Aucune configuration à réaliser même si des options sont disponibles pour afficher les versions développeur.

Autoupdate utilise l'accès public de GitHub. Il récupère toutes les pages de résultats, avec 100 dépôts par page, mais ne découvre que les dépôts publics.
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

## Contribution guidelines

* As this mod can broke the OGSpy installation, the Pull Request Review is mandatory.
So if you need a modification, please Fork the mod to you user space and create the pull request when you have done all your new stuff :-)

* If possible, [read PHP Standards](https://www.php-fig.org/psr/)

## Contact (English Spoken)

* [Darknoon](https://github.com/darknoon29)
* [Forum](https://www.ogsteam.eu) ou [Discord](https://discord.gg/Azcb67b)
