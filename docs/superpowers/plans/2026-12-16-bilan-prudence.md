# Bilan mesuré et prudence apprise — plan de réalisation

> **For agentic workers:** REQUIRED SUB-SKILL: superpowers:executing-plans (exécution inline). Cases `- [ ]` pour le suivi.

**Goal :** enregistrer chaque jour les mesures utiles au coût EDF (onglet Bilan : jour / mois / saison, en kWh et en €) et caler la marge du plan sur les erreurs passées de Solcast.

**Architecture :** une classe pure `energyManagerBilan` (accumulation, ligne de jour, résumé, rapport appris) testée sans Jeedom ; le démon l'appelle à chaque cycle, stocke une ligne par jour dans la configuration (texte, jamais de JSON), publie une commande info `bilan` et injecte le rapport appris dans la prévision pessimiste de l'état ; le widget ajoute l'onglet Bilan.

**Tech Stack :** PHP 8.2, JavaScript du widget (tests `php tests/*_test.php`, `node tests/widget_check.js`).

**Spec :** `docs/superpowers/specs/2026-12-16-bilan-prudence-design.md`

## Global Constraints

- Dépôt public : aucune information personnelle ou propre à l'installation (code, tests, doc, commits). Commits en français.
- Pas de JSON dans la configuration : lignes `v;v;…` séparées par `|`, 400 jours au plus. JSON permis dans le cache et les commandes info.
- Le widget ne lit que des commandes info ; scripts identiques dans les templates dashboard et mobile.
- Jour complet : au moins 80 % de la journée mesurée (réseau). Jours incomplets : affichés, exclus des moyennes et de la prudence.
- Prudence : rapport = (solaire + bridé estimé) / prévision normale du matin ; 20e centile des jours complets des 30 derniers jours, prévision ≥ 1 kWh ; plafonné à 1 ; actif dès 10 jours valables, sinon scénario Solcast actuel.
- Prix : `price_hp`, `price_hc` existants (« 0.25 » ou « 0,25 ») ; absents ou illisibles : pas de €, les kWh restent. Coût figé au prix du jour.
- Chaque chiffre estimé (bridage, pertes batterie) est marqué « estimé ».
- Avant chaque commit : suite complète, `php -l`, scripts des deux templates identiques.

## Review Focus

- Jour sans aucune mesure ou démon arrêté (durée 0) : jamais de division par zéro, jour « incomplet ». (BL5)
- Prix vides : lignes sans €, aucun « 0 € » trompeur. (BL4)
- Prévision du matin absente ou < 1 kWh : jour exclu de la prudence. (BL9)
- Ligne corrompue dans `bilan_days` : ignorée, les autres lues. (BL6)
- Changement de jour pendant un cycle : l'ancien jour est clos avec ses mesures, le nouveau commence propre. (BL3)

---

### Task 1 : classe pure `energyManagerBilan`

**Files :** Create `core/class/energyManagerBilan.class.php` (LF) ; Create `tests/bilan_test.php`.

**Interfaces — Produces :**
- `energyManagerBilan::step(array $_d, int $_now, array $_s): array` → `array('d' => accumulateur, 'closed' => accumulateur clos|null)`. `$_d` vide ou d'un autre jour : `closed` = l'ancien (si non vide), `d` = nouveau. `$_s` : `pv`, `hidden`, `grid`, `batt` (W, positif = charge), `soc` (null permis), `mode` (`R` réel, `S` simulation, `D` pilotage désactivé), `slot` (`HC`/`HP`), `fc`, `fcl` (prévisions kWh ou null), `p_hp`, `p_hc` (prix ou null). Intervalle plafonné à 120 s ; accumulateur : `day`, `t`, `hp`, `hc`, `exp`, `pv`, `hid`, `bin`, `bout` (Ws), `secs` (durée réseau mesurée), `ms` (secondes par mode), `soc0`, `soc1`, `fc` (maximum vu dans la journée), `p_hp`, `p_hc` (derniers prix).
- `energyManagerBilan::row(array $_d): array` — ligne de jour : `day`, `hp`, `hc`, `exp`, `pv`, `hid`, `bin`, `bout` (kWh, 3 décimales), `soc0`, `soc1`, `cost` (€, 2 décimales, null sans prix), `ok` (0|1), `mode` (`R`|`S`|`D`, le plus long), `fc` (kWh ou null).
- `energyManagerBilan::format(array $_row): string` et `parse(string $_text): array` (liste de lignes, plus ancienne d'abord, lignes illisibles ignorées) ; champs dans l'ordre `day;hp;hc;exp;pv;hid;bin;bout;soc0;soc1;cost;ok;mode;fc`, vide = null.
- `energyManagerBilan::addRow(string $_text, array $_row): string` — remplace la ligne du même jour, trie, garde 400 jours.
- `energyManagerBilan::ratio(array $_rows, int $_now): array` → `array('ratio' => float|null, 'n' => int, 'text' => string)`.
- `energyManagerBilan::summary(array $_rows, array $_today, int $_now, float $_battKwh): array` — `days` (aujourd'hui + 7 jours précédents), `months` (12 au plus), `seasons` (4 au plus), chacun avec `hp`, `hc`, `exp`, `cost`, `auto` (%), `auton` (%), `n`, `cp`/`cr` (coût moyen par jour complet piloté / référence, null si absent), `loss` (pertes batterie estimées, kWh), `hid`.
- `energyManagerBilan::price($_raw): ?float`.

- [ ] **Step 1 : tests BL1 à BL10** dans `tests/bilan_test.php` (même squelette que `tests/habits_test.php`, `date_default_timezone_set('UTC')`) :
  - BL1 `step` intègre 1000 W d'achat HC pendant 60 s → `hc` = 60000 Ws ; achat HP et renvoi dans leurs champs ; intervalle > 120 s plafonné.
  - BL2 `row` : 3,6e6 Ws d'achat HP → `hp` = 1.0 kWh ; coût = hp × p_hp + hc × p_hc arrondi à 0,01.
  - BL3 changement de jour : `closed` contient l'ancien jour, `d['day']` est le nouveau et `hp` = 0.
  - BL4 prix absents → `cost` null ; `price('0,25')` = 0.25, `price('')` et `price('abc')` = null.
  - BL5 journée sans mesure : `ok` = 0 ; 0,8 × 86400 s de réseau mesurées → `ok` = 1.
  - BL6 `format`/`parse` aller-retour ; ligne corrompue ignorée ; `addRow` remplace le même jour, garde 400 jours.
  - BL7 `summary` : autoconsommation = (pv − exp) / pv, autonomie = (maison − achat) / maison avec maison = pv + hp + hc − exp + bout − bin ; mois et saison (déc. 2026 → « hiver » ; janvier 2027 même saison).
  - BL8 comparaison : `cp` = moyenne des jours `R` complets, `cr` = moyenne des jours `S` et `D` ; `cr` null sans jour de référence ; jours incomplets exclus.
  - BL9 `ratio` : 9 jours valables → null et texte « jours appris » ; 10 jours avec rapports 0,5 à 1,4 → 20e centile ≤ 1 ; jour à prévision < 1 kWh ou incomplet exclu ; hors fenêtre de 30 jours exclu ; rapport jamais > 1.
  - BL10 pertes batterie = bin − bout − (soc1 − soc0)/100 × capacité.
- [ ] **Step 2 : `php tests/bilan_test.php`** — attendu : échec (classe absente).
- [ ] **Step 3 : implémenter la classe** (méthodes pures, sans Jeedom, sans `date()` hors fuseau du `$_now` fourni). Rapport : valeurs triées croissant, centile = `valeurs[min(n−1, floor(0,2 × n))]`.
- [ ] **Step 4 : `php -l` puis `php tests/bilan_test.php`** — attendu : « Tous les tests passent. »
- [ ] **Step 5 : commit** `Bilan : classe pure (accumulation, ligne de jour, résumé, prudence apprise)`.

### Task 2 : démon, stockage, commandes, prudence injectée

**Files :** Modify `core/class/energyManager.class.php`, `core/class/energyManagerPlan.class.php` ; Test `tests/integration_test.php`, `tests/plan_test.php`.

**Interfaces — Consumes :** Task 1. **Produces :** commande info string `bilan` (JSON du résumé + `prudence` texte) ; infos numériques `bilan_cost` (€), `bilan_hp`, `bilan_hc`, `bilan_exp` (kWh), `bilan_auto` (%), historisées ; clé de configuration `bilan_days` ; cache `energyManager::bilan_day`.

- [ ] **Step 1 : tests** :
  - LB1 (intégration) deux cycles à 60 s d'écart avec achat 1000 W : le cache `energyManager::bilan_day` contient `hp` ou `hc` > 0 ; mode `R` en réel, `S` en simulation, `D` pilotage désactivé.
  - LB2 le jour change (cache `energyManager::bilan_day` daté d'hier avec 20 h mesurées) : un cycle ajoute une ligne à la configuration `bilan_days`, sans JSON, et la commande `bilan` est publiée.
  - LB3 avec 12 lignes de jours complets (rapport solaire/prévision à 0,6) dans `bilan_days` et une prévision Solcast : `forecast_low_kwh` de l'état vaut `forecast_kwh × ratio appris` (le plan s'aligne) ; avec 3 lignes : valeur Solcast inchangée.
  - LB4 `plan_test.php` : `summary()` avec le contexte `prudence` = « Prudence apprise : 72 % (30 jours). » ajoute cette phrase à la fin du texte du jour ; sans `prudence` : texte inchangé.
- [ ] **Step 2 : lancer les tests** — attendu : échec des nouveaux tests.
- [ ] **Step 3 : implémenter dans `energyManager.class.php`** :
  - `private static function recordBilan(array $_state, $_now, $_mode)` appelé dans un `guard('Bilan', …)` juste après `recordReal` ; mode = `D` si `!$active`, sinon `S` si simulation, sinon `R` ; créneau par `energyManagerEngine::slotAt(parseSlots(cfg('hc_slots')), minute)` ; bridé = `$_state['mem']['hoy_hidden']` (0 si absent) ; prévision = `forecast_kwh` / `forecast_low_kwh` de l'état (qui doit donc être calculé avant : placer l'appel après la lecture de Solcast).
  - clôture d'un jour : `config::save('bilan_days', addRow(...))` (et le mémo de configuration comme `batt_eff_history`), une ligne `info` au journal.
  - publication de `bilan` et des cinq infos au plus toutes les 5 minutes, et à la clôture (valeurs du jour clos).
  - après `readSolcast` : `$state['prudence']` = `ratio()` ; si `ratio` non nul : `forecast_low_kwh` = `forecast_kwh × ratio` et, pour demain, `low_kwh` = `kwh × ratio` quand ces valeurs sont numériques.
  - création des commandes dans `postSave` (infos) et ajout à la liste de remplacement du widget : `bilan`.
  - `publishPlan` : passer `'prudence' => $_state['prudence']['text']` au contexte de `summary()` ; `summary()` ajoute la phrase après le texte du jour.
- [ ] **Step 4 : `php -l` puis suite complète** — attendu : tout passe.
- [ ] **Step 5 : commit** `Démon : bilan quotidien, prudence apprise injectée dans le plan`.

### Task 3 : onglet Bilan du widget

**Files :** Modify `core/template/dashboard/energyManager.html` puis copie identique dans `mobile` ; Test `tests/widget_check.js`.

**Interfaces — Consumes :** valeur de la commande `bilan` (`#bilan_val#`, `#bilan_id#`).

- [ ] **Step 1 : tests WB1 à WB6** : onglet Bilan présent ; clic → boutons Jour / Mois / Saison (Jour par défaut) ; ligne du jour avec coût en « € » et « estimé » sur bridage et pertes ; changement de période par clic sur un bouton (`data-b`) ; sans jour de référence : phrase « pas encore de jours de référence » ; bilan vide : « Aucun jour enregistré pour l'instant. » ; textes échappés ; l'onglet et la période survivent à un redessin ; la pastille ne change pas.
- [ ] **Step 2 : `node tests/widget_check.js`** — attendu : échec des nouveaux tests.
- [ ] **Step 3 : implémenter** : bouton `id="dtab-b-#uid#"`, variable `btab` gardée avec `dtab` dans `memSave`, rendu dans `drawDialog` (même liste `dlist`, clics gérés par le gestionnaire délégué existant avec `data-b`), CSS dans le style existant.
- [ ] **Step 4 : scripts identiques** (`diff` des blocs `<script>`) puis suite complète — attendu : tout passe.
- [ ] **Step 5 : commit** `Widget : onglet Bilan (jour, mois, saison)`.

### Task 4 : livraison

**Files :** Modify `docs/fr_FR/changelog.md`, `plugin_info/info.json`, `docs/CONCEPTION.md` (une section courte).

- [ ] **Step 1 :** changelog 0.21.0 (orienté utilisateur : onglet Bilan, prudence apprise, prix à renseigner, jours de référence en simulation) ; version `0.21.0` dans `info.json` **par édition ciblée**, puis vérifier que `php tests/jeedom_rules_test.php` (R-INFO) passe.
- [ ] **Step 2 :** suite complète + PHPStan (`php /tmp/phpstan.phar analyse --memory-limit=1G`) — attendu : aucune erreur.
- [ ] **Step 3 : commit** `Version 0.21.0 : bilan mesuré et prudence apprise`.
