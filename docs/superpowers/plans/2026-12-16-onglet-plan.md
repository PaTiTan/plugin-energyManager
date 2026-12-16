# Onglet « Plan » — plan de réalisation

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal :** chaque nouveau plan (automatique s'il change nettement, ou demandé) est listé dans un onglet « Plan » de la fenêtre de messages, historique 24 h.

**Architecture :** une liste `plans` séparée dans le magasin du dialogue (`energyManagerDialog`), alimentée par `dialogCycle` à partir de la commande info « Plan », publiée au widget via `view()`. Le widget ajoute deux onglets dans l'en-tête du panneau.

**Tech Stack :** PHP 8.2 (classes pures + tests `php tests/*_test.php`), JavaScript du widget (test Node `tests/widget_check.js`).

**Spec :** `docs/superpowers/specs/2026-12-16-onglet-plan-design.md`

## Global Constraints

- Aucune information personnelle ou propre à une installation (code, tests, doc, commits).
- Pas de JSON dans la configuration ; la liste vit dans le cache (magasin du dialogue).
- Le widget ne lit que des commandes info ; scripts identiques dans `core/template/dashboard/energyManager.html` et `core/template/mobile/energyManager.html`.
- Seuils : EDF prévu du jour (`edf_hc + edf_hp`) ≥ **0,5 kWh** d'écart, ou SOC du soir ≥ **5 points** d'écart. Plan demandé : toujours ajouté.
- Historique : **24 h**, **40** plans au plus.
- L'onglet Plan n'allume pas la pastille ; cadre 1400 × 800 inchangé.
- Fins de ligne : classes PHP en LF ; `tests/widget_check.js` et `tests/integration_test.php` en CRLF.
- Avant chaque commit : suite complète, `php -l`, scripts des deux templates identiques.

## Review Focus

- SOC du soir `null` (pas de soleil prévu) dans l'ancien ou le nouveau plan : un passage null ↔ nombre compte comme un changement net ; null → null ne compte pas. (test DP4)
- Magasin ancien sans clé `plans` (mise à jour du plugin) : `load()` donne une liste vide, rien ne casse. (test DP6)
- Texte de plan avec `<` ou `&` : échappé dans l'onglet. (test W-P4)
- Volet ouvert sur l'onglet Plan puis widget redessiné : l'onglet reste choisi. (test W-P5)
- Une demande « Nouveau plan » au même texte qu'avant : ajoutée quand même, étiquette « demandé ». (test DP3)

---

### Task 1 : liste des plans dans le magasin du dialogue

**Files :**
- Modify : `core/class/energyManagerDialog.class.php`
- Test : `tests/dialog_test.php`

**Interfaces :**
- Produces :
  - `energyManagerDialog::addPlan(array $_st, int $_now, array $_day, bool $_asked): array` — `$_day` = `$plan['days'][0]` (clés `text`, `edf_hc`, `edf_hp`, `evening_soc`). Ajoute en tête de `$_st['plans']` l'entrée `array('t' => $_now, 'a' => 0|1, 'x' => text, 'e' => round(edf_hc+edf_hp, 1), 's' => evening_soc|null)` si `$_asked`, ou si la liste est vide, ou si l'écart avec `plans[0]` dépasse un seuil ; puis purge (> 24 h, 40 au plus).
  - Constantes `PLAN_KEEP_S = 86400`, `PLAN_KEEP_MAX = 40`, `PLAN_EDF_KWH = 0.5`, `PLAN_SOC_PTS = 5`.
  - `emptyStore()` et `load()` gèrent la clé `plans` (tableau).
  - `view()` renvoie aussi `'plans' => [ {t, a, x} ... ]`.

- [ ] **Step 1 : écrire les tests DP1 à DP7** (section « Liste des plans » avant le résumé final), avec `$day = fn($edf, $soc, $x) => array('text' => $x, 'edf_hc' => $edf, 'edf_hp' => 0.0, 'evening_soc' => $soc)` :
  - DP1 liste vide : premier plan auto ajouté, `a === 0`, `x` conservé.
  - DP2 écart faible (EDF +0,4, SOC +4) : pas ajouté ; EDF +0,5 : ajouté ; SOC −5 : ajouté.
  - DP3 `$_asked = true` avec un plan identique : ajouté, `a === 1`.
  - DP4 SOC `null` → 40 : ajouté ; `null` → `null` à EDF égal : pas ajouté.
  - DP5 purge : entrée de plus de 24 h retirée ; 45 ajouts demandés → 40 gardés, le plus récent en tête.
  - DP6 `load('{"seq":3,"msgs":[]}')['plans'] === array()` ; `load` d'un `plans` non tableau → `array()`.
  - DP7 `view()` contient `plans` avec `t`, `a`, `x` et rien d'autre ; `unread` inchangé par l'ajout de plans.
- [ ] **Step 2 : lancer `php tests/dialog_test.php`** — attendu : DP1 à DP7 en `[FAIL]` (ou erreur de méthode absente).
- [ ] **Step 3 : implémenter** `addPlan`, les constantes, `plans` dans `emptyStore`/`load`/`view`.
- [ ] **Step 4 : `php -l` puis `php tests/dialog_test.php`** — attendu : « Tous les tests passent. »
- [ ] **Step 5 : commit** `Dialogue : liste des plans (24 h, changements nets)`.

### Task 2 : alimentation par le démon

**Files :**
- Modify : `core/class/energyManager.class.php` (`dialogCycle`)
- Test : `tests/integration_test.php`

**Interfaces :**
- Consumes : `energyManagerDialog::addPlan` (Task 1).
- Dans `dialogCycle`, juste après le calcul de `$renewed` et la lecture de `$plan` : si `$plan !== null`, `$st = energyManagerDialog::addPlan($st, $_now, $plan['days'][0], $renewed);`. Indépendant de l'interrupteur et du mode simulation (le plan est publié dans les deux cas).

- [ ] **Step 1 : test d'intégration** : après un cycle avec un plan publié, la commande « Dialogue » contient `plans` avec une entrée `a === 0` ; après `renewDailyPlan()` et un cycle qui recalcule le plan, une entrée `a === 1` en tête. S'inspirer des cycles déjà simulés dans `tests/integration_test.php`.
- [ ] **Step 2 : lancer `php tests/integration_test.php`** — attendu : échec des nouveaux tests.
- [ ] **Step 3 : ajouter l'appel** dans `dialogCycle`.
- [ ] **Step 4 : `php -l` puis suite complète** — attendu : tout passe.
- [ ] **Step 5 : commit** `Démon : chaque nouveau plan rejoint la liste des plans`.

### Task 3 : onglets Messages / Plan dans le widget

**Files :**
- Modify : `core/template/dashboard/energyManager.html`, `core/template/mobile/energyManager.html` (même script, même balisage du panneau)
- Test : `tests/widget_check.js`

**Interfaces :**
- Consumes : `plans` dans la valeur de la commande « Dialogue » (Task 1).
- Balisage : dans `.dlgh`, à la place du titre seul, deux boutons `btn btn-xs btn-default` : `id="dtab-m-#uid#"` « Messages » et `id="dtab-p-#uid#"` « Plan » (classe `active` sur l'onglet choisi) ; les boutons Tout lu / Nouveau plan / Fermer restent. Liste unique `dlist` réutilisée.
- Variable `dtab` (`'m'` ou `'p'`), gardée dans `memSave()` / sessionStorage comme `panel`.
- Onglet Plan : chaque entrée = en-tête `PLAN` (couleur `#4ec9b0`) + `tlabel(t)` + étiquette « auto » ou « demandé », puis le texte échappé. Liste vide : « Aucun plan dans les dernières 24 h. ».
- La pastille et `unreadOf` ne lisent que `msgs`.

- [ ] **Step 1 : tests W-P1 à W-P5** dans `widget_check.js` :
  - W-P1 onglet Messages par défaut : liste des messages comme avant, onglet Messages `active`.
  - W-P2 clic sur « Plan » : liste des plans, plus récent en tête, « demandé » / « auto » affichés.
  - W-P3 deux plans dans `plans` et aucun message non lu : pastille masquée.
  - W-P4 texte `a < b & c` affiché échappé.
  - W-P5 onglet Plan choisi puis widget redessiné : l'onglet Plan reste actif.
- [ ] **Step 2 : `node tests/widget_check.js`** — attendu : W-P1 à W-P5 en échec.
- [ ] **Step 3 : implémenter** dans le template dashboard, puis recopier script et balisage du panneau dans le template mobile.
- [ ] **Step 4 : vérifier les scripts identiques** (`diff` des blocs `<script>` des deux templates) puis suite complète — attendu : tout passe.
- [ ] **Step 5 : commit** `Widget : onglet Plan dans la fenêtre de messages`.

### Task 4 : livraison

**Files :**
- Modify : `docs/fr_FR/changelog.md`, `plugin_info/info.json`

- [ ] **Step 1 :** entrée de changelog (français, pour l'utilisateur) : nouvel onglet « Plan » dans les messages, ce qui y apparaît (plans automatiques qui changent nettement, plans demandés), 24 h d'historique.
- [ ] **Step 2 :** version suivante dans `info.json` et en tête du changelog, au format des entrées existantes.
- [ ] **Step 3 :** suite complète + PHPStan (`php phpstan.phar analyse --memory-limit=1G`) — attendu : aucune erreur nouvelle.
- [ ] **Step 4 : commit** `Version x.y.z : onglet Plan`.
