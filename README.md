# Energy Manager (plugin Jeedom)

Gestionnaire d'énergie prédictif pour Jeedom 4.4+ : Victron MultiPlus-II, Hoymiles/AhoyDTU, ballon, radiateurs, climatisations, Tesla.

- Installation et essais : [docs/fr_FR/installation.md](docs/fr_FR/installation.md)
- Documentation utilisateur : [docs/fr_FR/index.md](docs/fr_FR/index.md)
- Historique des versions : [docs/fr_FR/changelog.md](docs/fr_FR/changelog.md)
- Conception : [docs/CONCEPTION.md](docs/CONCEPTION.md)
- Tous les tests : `for f in tests/*_test.php; do php "$f" || break; done` puis `node tests/widget_check.js`
- Contrôle syntaxique : `find . -name "*.php" -exec php -l {} \;`
- Ces contrôles (avec PHPStan niveau 6) tournent aussi sur GitHub à chaque envoi sur `main` : [.github/workflows/tests.yml](.github/workflows/tests.yml)

Licence AGPL. Auteur : patitan.
