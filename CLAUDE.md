# energyManager — consignes pour les assistants de code

Plugin Jeedom 4.6 (PHP 8.2) de gestion de l'énergie maison. Dépôt **public** : le plugin reste générique.
Réponds en français, au tutoiement.

## Règles absolues

- **Aucune information personnelle ou propre à une installation** dans le code, les tests, la doc, les messages de commit : ni noms, prénoms, ville, identifiants (Discord, site Solcast, numéro de série), adresses IP locales, noms de pièces, modèles ou puissances d'appareils réels. Les noms génériques du matériel géré (Victron, MultiPlus, Hoymiles, AhoyDTU, teslasmartcharge, Solcast, ESPHome) sont normaux.
- **Aucune nouvelle fonction sans l'accord du propriétaire.** Une idée se propose d'abord, elle ne se code pas.
- **Jamais de push forcé.** Toute action irréversible (envoi forcé, suppression) se confirme d'abord. Un push normal sur `main` se fait après accord.
- Commits en français.

## Règles Jeedom du projet

- Jamais de JSON dans la **configuration** (format texte `v;v`). Le JSON n'est permis que dans le cache et les commandes info.
- Le widget ne lit que des commandes **info**.
- `core/template/dashboard/energyManager.html` et `core/template/mobile/energyManager.html` gardent un **script identique**.
- Les propriétés des classes `eqLogic` et `cmd` sont préfixées par `_`.
- Le mode simulation est la valeur par défaut : seule la valeur exacte `0` donne le mode réel (`energyManager::isSimulation()`).

## Architecture

- Les classes pures (`energyManagerEngine`, `Clim`, `Plan`, `Habits`, `Dialog`, `Solar`, `Vacation`, `Preview`) se testent sans Jeedom.
- `energyManagerCycle` porte le cycle du démon (chargé à la demande, jamais par une requête web) ; il prolonge `energyManager`, dont les outils qu'il appelle sont `protected`. Les classes `energyManagerXxx` sont chargées par le chargeur de `energyManager.class.php` : pas de `require_once`.
- `tests/mock/core.inc.php` imite Jeedom pour `tests/integration_test.php`.
- `tests/widget_check.js` fait tourner le vrai script du widget dans un faux DOM (Node).
- Voir `docs/CONCEPTION.md` et `docs/fr_FR/changelog.md`.

## Méthode

1. **Test d'abord** : écris le test, vérifie qu'il échoue, puis corrige.
2. Suite complète avant chaque commit :

   ```
   for f in tests/*_test.php; do php "$f" || exit 1; done && node tests/widget_check.js
   ```

3. `php -l` sur chaque fichier PHP modifié.
4. Vérifie que les scripts des deux templates sont identiques.
5. Analyse statique : `php phpstan.phar analyse --memory-limit=1G` (configuration dans `phpstan.neon.dist`, niveau 6, bootstrap `tests/mock/core.inc.php`). PHPStan n'est pas dans le dépôt : ni `composer.json` ni `vendor/`.
6. Avant de livrer : entrée dans `docs/fr_FR/changelog.md` (français, orientée utilisateur) et version dans `plugin_info/info.json`.

## Environnement

- PHP doit avoir les extensions `mbstring`, `curl` et `openssl`.
- Fins de ligne : tout le texte est en LF dans l'index Git ; sous Windows (`core.autocrlf=true`, pas de `.gitattributes`) la copie de travail est en CRLF, sauf quelques fichiers en LF. Modifier avec l'outil Edit, pas avec un script qui écrit des `\n` à l'aveugle.
