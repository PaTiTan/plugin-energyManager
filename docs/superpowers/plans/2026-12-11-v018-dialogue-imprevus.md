# v0.18 — Fenêtre de dialogue et imprévus : plan d'implémentation

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** le plugin parle dans une fenêtre du widget (plan du jour, bilan du soir, explications de ses décisions, imprévus) et prévient sur Discord quand la réalité s'écarte du plan.

**Architecture:** une classe pure `energyManagerDialog` (messages, explications, imprévus, limites Discord, phrases) testée sans Jeedom ; `energyManager.class.php` la nourrit à chaque cycle (`dialogCycle`) et publie une commande info « Dialogue » (JSON) ; le widget ajoute un bouton Messages, un volet par-dessus le schéma, la journée par-dessus le schéma et ajuste le schéma à la hauteur du cadre.

**Tech Stack:** PHP 8.2 (Jeedom 4.4+), JavaScript ES5 dans le template, tests `php tests/*.php` et `node tests/widget_check.js`.

**Spec:** `docs/superpowers/specs/2026-12-11-mini-ia-design.md` (§ 5.5, 5.6, 5.7, 6).

## Global Constraints

- Dépôt public : aucune donnée personnelle ni propre à une installation (noms, lieux, heures creuses réelles, identifiants), ni dans le code, ni dans les tests, ni dans les docs, ni dans les messages de commit.
- Propriétés des classes eqLogic/cmd préfixées par `_` ; jamais de JSON dans la configuration Jeedom (JSON seulement en cache et dans les commandes info).
- Le widget ne lit que des commandes **info** ; templates dashboard et mobile identiques.
- Conservation des messages : 7 jours ou 50 messages. Explication : au plus une par sujet et par heure.
- Discord des imprévus : « energyManager a besoin de toi : <sujet>. Viens voir la fenêtre du widget. » ; au plus un par sujet et par jour, trois par jour, aucun entre 22:00 et 07:00 (le message attend).
- Imprévu 1 : consommation hors équipements > habitude + max(1 kWh, 50 %) sur les 2 dernières heures.
- Plan du jour : premier cycle où la production dépasse `min_pv`, au plus tard 09:00. Bilan : `evening_msg` (défaut 20:00).
- Les alertes techniques existantes ne changent pas. Une question n'est jamais bloquante.

## Décisions prises ici (le spec laisse le choix au builder)

- **Simulation** : messages dans la fenêtre (préfixe « Simulation : » pour les explications), **pas** de Discord (comme les autres messages d'information en simulation). Interrupteur rouge : plan du jour et bilan seulement.
- **Bilan** : « kWh perdus » mesurés = kWh **renvoyés au réseau** (l'écrêtage des micro-onduleurs n'est pas mesurable). HC/HP : chaque heure comptée selon le créneau de sa demi-heure.
- **Imprévu dans la fenêtre** : au plus un par sujet toutes les 3 h (Discord : un par sujet et par jour).
- **Imprévu 2** : soleil mesuré depuis le matin < 60 % du soleil prévu (scénario prudent) sur au moins 1 kWh prévu, **et** le plan ne tient plus : SOC du soir prévu sous la réserve alors que le plan du matin la tenait, ou ballon passé en chauffe EDF alors que le matin il devait chauffer au soleil.
- **Réponses et « lu »** : les commandes action écrivent dans une file en cache (`energyManager::dialog_in`), appliquée par le démon au cycle suivant (pas d'écriture concurrente du même cache). La réponse garde l'heure du clic, comparée à l'heure limite.
- **Questions** : la commande « Répondre » et les boutons sont livrés ; aucune question n'est créée avant la v0.19.

## Review Focus

1. Démon redémarré, cache vide ou JSON cassé : la fenêtre repart vide, aucun avertissement PHP, aucun message en double (plan, bilan).
2. Minuit : bilan d'hier jamais recalculé avec les mesures du jour ; consommation anormale non évaluée avant 2 h (pas de données d'hier).
3. Un nom d'équipement ou un texte avec `<`, `"` ou `'` : échappé dans le widget, JSON valide.
4. Widget sans taille fixée (mobile) : le schéma garde sa largeur, rien ne s'écrase.
5. Interrupteur rouge ou simulation : aucun Discord d'imprévu ; pas d'explication si rien n'est décidé.

---

### Task 1: `energyManagerDialog` — magasin de messages

**Files:**
- Create: `core/class/energyManagerDialog.class.php`
- Test: `tests/dialog_test.php`

**Interfaces:**
- Produces (toutes `public static`, classe pure) :
  - `emptyStore(): array` → `array('seq' => 0, 'msgs' => array(), 'last' => array(), 'done' => array(), 'prev' => array(), 'morning' => array(), 'imp_eval' => 0, 'discord' => array('day' => '', 'n' => 0, 'subj' => array(), 'queue' => array()))`
  - `load($raw): array` — tableau ou JSON du cache ; illisible → `emptyStore()` ; clés manquantes complétées.
  - `add(array $st, $now, $kind, $subject, $text, $minGap = 0, $q = null): array` — `$kind` ∈ plan, bilan, expl, imprevu, question ; ignoré si `$minGap > 0` et un message du même sujet date de moins de `$minGap` s ; message `array('id', 't', 'k', 's', 'x', 'r' => 0)` en tête, plus `'q' => array('until', 'def', 'a' => null, 'at' => null)` si `$q` (`array('until' => ts, 'def' => texte)`) ; puis `prune`.
  - `prune(array $st, $now): array` — plus vieux que 7 jours supprimés, 50 au plus.
  - `markRead(array $st, $upTo): array` — `r = 1` pour les messages de `t <= $upTo`.
  - `answer(array $st, $id, $answer, $at): array` → `array('store', 'ok', 'why')` ; refus : id inconnu, pas une question, déjà répondue, `$at > until`.
  - `parseReply($text): ?array` — `"12;OUI"` → `array(12, 'OUI')` (casse et espaces libres), sinon `null`.
  - `unread(array $st, $now): int` — non lus + questions en attente.
  - `view(array $st, $now): array` → `array('v' => 1, 'unread' => n, 'msgs' => liste de array('id','t','k','x','r'[,'q' => array('until','def','a')]))`.
  - `doneToday(array $st, $key, $now): bool`, `setDone(array $st, $key, $now): array` (jour `Ymd`).
  - `kwh($v): string` — une décimale, virgule, sans « ,0 ».

- [ ] **Step 1: Écrire les tests D1–D12** dans `tests/dialog_test.php` (même harnais `check()` que `plan_test.php`) :
  - D1 `add` : id 1 puis 2, le plus récent en tête, `r === 0`.
  - D2 `add` avec `$minGap = 3600` : second message du même sujet à +1800 s ignoré ; à +3601 s ajouté ; autre sujet à +10 s ajouté.
  - D3 `prune` : un message de 8 jours supprimé ; 60 ajouts → 50 gardés, les plus récents.
  - D4 `markRead($st, $t)` : messages jusqu'à `$t` lus, un message postérieur reste non lu.
  - D5 question : `add(..., 'question', 'q1', 'Texte ?', 0, array('until' => $now + 3600, 'def' => 'je fais comme d’habitude'))` ; `unread` la compte même après `markRead`.
  - D6 `answer` OUI à `$now + 10` : ok, `a === 'OUI'`, plus comptée en attente ; seconde réponse refusée (`why` non vide).
  - D7 `answer` à `until + 1` refusée ; id inconnu refusé ; id d'un message non-question refusé.
  - D8 `parseReply` : `"12;OUI"`, `" 7 ; non "` → `array(7, 'NON')`, `"x;OUI"`, `"12;PEUT-ÊTRE"`, `""` → `null`.
  - D9 `load('{cassé')` et `load(null)` → `emptyStore()` ; `load(json_encode(array('seq' => 3)))` complète les clés.
  - D10 `view` : `unread`, ordre, `q` présent seulement sur les questions ; `json_encode` du résultat valide avec un texte `<b>"x"</b>`.
  - D11 `doneToday`/`setDone` : faux, puis vrai le même jour, faux le lendemain.
  - D12 `kwh(3.04) === '3'`, `kwh(2.66) === '2,7'`, `kwh(0) === '0'`.
- [ ] **Step 2: Lancer** `php tests/dialog_test.php` — Expected: erreur fatale, classe absente.
- [ ] **Step 3: Implémenter** la classe (en-tête GPL comme les autres classes pures, commentaire de classe « Classe PURE : aucune fonction Jeedom »). Constantes `KEEP_DAYS = 7`, `KEEP_MAX = 50`. `last` (sujet → horodatage) purgé au-delà de 2 jours dans `prune`.
- [ ] **Step 4: Lancer** `php tests/dialog_test.php` — Expected: tous OK, aucun avertissement.
- [ ] **Step 5: Commit** `git add core/class/energyManagerDialog.class.php tests/dialog_test.php && git commit -m "Dialogue : magasin de messages (ajout, conservation, lu, réponses)"`

### Task 2: explications des décisions

**Files:**
- Modify: `core/class/energyManagerDialog.class.php`
- Test: `tests/dialog_test.php`

**Interfaces:**
- Consumes: Task 1.
- Produces: `events(array $prev, array $cur): array` → `array('events' => liste de array('s' => sujet, 'x' => texte), 'prev' => array)`.
  `$cur` : `'charge' => array('level' => 'low'|'medium'|'high', 'why' => string)|null`, `'grey' => 0|1`, `'grey_proj' => int|null`, `'reserve' => float`, `'inv_edf' => bool`, `'loan' => liste de noms`, `'loan_why' => string`, `'cut' => array(id => array('name' => string, 'draw' => W))`, `'cut_why' => string`, `'sim' => bool`.
  Sujets : `charge`, `grey`, `inv_edf`, `loan`, `cut_<id>`.

- [ ] **Step 1: Tests E1–E8** :
  - E1 premier appel (`$prev` vide) : aucun événement, `prev` rempli.
  - E2 charge `low` → `medium` : un événement `charge`, texte commençant par « Charge de la batterie montée sur « moyenne » : » et finissant par la raison ; `medium` → `low` : « redescendue sur « faible » ».
  - E3 grey 0 → 1 avec `grey_proj` 38, `reserve` 50 : texte contenant « Période grise » et « 38 % » et « 50 % » ; 1 → 0 : « Fin de la période grise ».
  - E4 `inv_edf` false → true : « Chauffe EDF du ballon : onduleur à 0 W » ; true → false : aucun événement.
  - E5 `loan` vide → `array('Radiateur 1')` : sujet `loan`, texte contenant « Radiateur 1 » et `loan_why` ; même liste au cycle suivant : rien.
  - E6 `cut` nouvel id 3 (`name` « Radiateur 1 », `draw` 640) : sujet `cut_3`, texte « Radiateur 1 coupé : la batterie se déchargeait de 640 W » ; id déjà présent au cycle précédent : rien.
  - E7 `sim => true` : textes préfixés par « Simulation : ».
  - E8 rien ne change : aucun événement.
- [ ] **Step 2: Lancer** — Expected: FAIL (méthode absente).
- [ ] **Step 3: Implémenter** `events()` ; libellés de niveau : low « faible », medium « moyenne », high « à fond ».
- [ ] **Step 4: Lancer** `php tests/dialog_test.php` — Expected: tous OK.
- [ ] **Step 5: Commit** `"Dialogue : explications des décisions notables"`

### Task 3: bilan, imprévus et limites Discord

**Files:**
- Modify: `core/class/energyManagerDialog.class.php`
- Test: `tests/dialog_test.php`

**Interfaces:**
- Consumes: Task 1 (`kwh`).
- Produces:
  - `bilanText(array $m, $tomorrowText): string` — `$m` : `edf_hc`, `edf_hp`, `export` (kWh), `complete` (bool).
  - `consAnomaly(array $real, array $habit, $hour, array $cfg): ?array` — `$real` : heure → kWh mesurés ou `null` ; fenêtre = heures `$hour-2` et `$hour-1` ; `$cfg` : `kwh` (1), `pct` (50). Renvoie `array('from', 'to', 'actual', 'habit', 'extra')` ou `null` (heure < 2, une heure inconnue, écart insuffisant).
  - `consText(array $a): string`, `consTopic(array $a): string`.
  - `sunShortfall(array $in): ?array` — `$in` : `sun_real`, `sun_fc` (kWh, mêmes heures), `pct` (60), `evening_soc` (plan actuel, ou `null` si batterie pleine prévue), `reserve`, `morning_ok`, `ecs_edf_now`, `ecs_edf_morning`, `done` (liste de textes). Renvoie `array('text', 'topic')` ou `null`.
  - `discordQueue(array $st, $subject, $topic, $now): array` — une entrée par sujet.
  - `discordFlush(array $st, $now, array $cfg): array` → `array('store', 'send' => liste de textes)` ; `$cfg` : `quiet_from`, `quiet_to` (minutes), `max_day` (3).

- [ ] **Step 1: Tests B1–B3, A1–A5, S1–S4, Q1–Q6** :
  - B1 `bilanText(array('edf_hc' => 2.6, 'edf_hp' => 0.5, 'export' => 0.4, 'complete' => true), 'Demain : x.')` === « Aujourd’hui : 3,1 kWh achetés à EDF (2,6 en heures creuses), 0,4 kWh renvoyés au réseau. Demain : x. »
  - B2 aucun achat, rien renvoyé : « Aujourd’hui : aucun achat à EDF, rien renvoyé au réseau. … » ; tout en HC : « (tout en heures creuses) ».
  - B3 `complete => false` : contient « (mesures incomplètes) ».
  - A1 réel 14 h = 2.0, 15 h = 2.1, habitude 0.6 et 0.7, heure 16 → `extra` 2.8, `from` 14, `to` 16.
  - A2 écart 0.9 kWh sur une habitude de 0.5 + 0.5 (90 % mais < 1 kWh) → `null` ; écart 1.2 sur 4 kWh d'habitude (30 %) → `null`.
  - A3 heure 1 → `null` ; une heure `null` → `null`.
  - A4 `consText` : « La maison consomme 2,8 kWh de plus que d’habitude entre 14 h et 16 h (4,1 kWh au lieu de 1,3). Un appareil oublié ? »
  - A5 `consTopic` : « consommation anormale depuis 14 h ».
  - S1 `sun_real` 2.1, `sun_fc` 4.5, `evening_soc` 38, `reserve` 50, `morning_ok` true → texte contenant « 2,1 kWh depuis ce matin au lieu de 4,5 » et « 38 % ce soir (réserve 50 %) » ; `topic` « soleil très en dessous de la prévision ».
  - S2 même chose avec `sun_real` 3.0 (67 %) → `null` ; `sun_fc` 0.8 → `null`.
  - S3 `morning_ok` false et ballon inchangé → `null` ; ballon passé en EDF (`ecs_edf_now` true, `ecs_edf_morning` false) → texte contenant « ballon » et « heure creuse ».
  - S4 `done` = `array('charge de la batterie à fond')` → texte contenant « Déjà fait : charge de la batterie à fond. »
  - Q1 file + flush à 10:00 : un envoi « energyManager a besoin de toi : consommation anormale depuis 14 h. Viens voir la fenêtre du widget. », file vide.
  - Q2 même sujet le même jour : rien envoyé, entrée retirée.
  - Q3 quatre sujets dans la journée : trois envoyés, le quatrième retiré.
  - Q4 file à 23:00 : rien à 23:00 ni à 06:59, envoyé à 07:00.
  - Q5 entrée de plus de 12 h : retirée sans envoi.
  - Q6 changement de jour : compteurs remis à zéro (sujet d'hier renvoyable).
- [ ] **Step 2: Lancer** — Expected: FAIL.
- [ ] **Step 3: Implémenter.** Silence : minute du jour `m` en silence si `quiet_from > quiet_to ? (m >= quiet_from || m < quiet_to) : (m >= quiet_from && m < quiet_to)`.
- [ ] **Step 4: Lancer** — Expected: tous OK.
- [ ] **Step 5: Commit** `"Dialogue : bilan, imprévus (consommation, soleil) et limites Discord"`

### Task 4: intégration Jeedom

**Files:**
- Modify: `core/class/energyManager.class.php` (require, `recordReal`, `runCycle`, nouvelle `dialogCycle`, `postSave`, `toHtml`, `execute`)
- Modify: `plugin_info/configuration.php` (section « Fenêtre de dialogue et imprévus »)
- Modify: `tests/jeedom_rules_test.php` seulement si une règle nouvelle s'impose (sinon inchangé)

**Interfaces:**
- Consumes: Tasks 1–3.
- Produces: commande info `dialog` (« Dialogue », JSON de `view()`), actions `dialog_reply` (« Répondre », sous-type message), `dialog_read` (« Dialogue lu », other) ; cache `energyManager::dialog` (magasin) et `energyManager::dialog_in` (file des clics : `array('read' => ts|0, 'answers' => liste de array(id, a, at))`).

- [ ] **Step 1: `recordReal`** : chaque heure devient `array(pv, maison, durée, achat, renvoi)` en W·s (`grid > 0` achat, `< 0` renvoi) ; une heure ancienne à 3 cases est complétée.
- [ ] **Step 2: `dialogCycle(array $state, array $result, $now, $simulation, $active)`**, appelée par `guard('Dialogue', …)` après `publishPlan` dans les deux branches de `runCycle` :
  1. `load` du cache ; appliquer `dialog_in` (lu jusqu'à `read`, réponses avec leur `at`) puis le vider.
  2. Plan du jour : `!doneToday('plan')` et minute ≥ 300 et (`pv >= min_pv` ou minute ≥ 540) → texte `days[0].text` de la commande Plan ; `morning` = `array('day', 'ok' => evening_soc >= réserve ou full_at connu, 'ecs_edf' => ecs_plan commence par « EDF en heure creuse »)`.
  3. Bilan : `!doneToday('bilan')` et minute ≥ `evening_msg_hour × 60` → mesures du jour (`recordReal`), heures HC/HP via `hc_slots`, `complete` si ≥ 80 % de la journée écoulée mesurée ; texte + `days[1].text`.
  4. Si `$active` : `events()` (charge : `info.charge_level`, gris : `mem.grey`/`grey_proj`, chauffe EDF : `info.inv_why` commence par « chauffe EDF », prêt : `flows` d'origine batterie, coupures : `mem.draw_cut` avec nom et décharge) ; chaque événement `add(..., 'expl', s, x, 3600)`.
  5. Si `$active`, au plus toutes les 15 min : `consAnomaly` (habitudes du jour, réel des heures couvertes à 80 %) et `sunShortfall` (soleil mesuré et prévu des heures complètes depuis le matin, plan actuel) ; `add(..., 'imprevu', s, x, 10800)` ; si ajouté et pas `$simulation` : `discordQueue`.
  6. `discordFlush` → `notify('warning', texte)` pour chaque envoi.
  7. Sauver le cache ; publier `dialog` si le JSON a changé.
- [ ] **Step 3: Commandes** dans `postSave` (manager) ; `toHtml` passe `dialog`, `dialog_reply`, `dialog_read` (ids, valeur de `dialog`) ; `execute` : `dialog_reply` → `parseReply` puis file `dialog_in` (refus journalisé si illisible) ; `dialog_read` → `read = time()`.
- [ ] **Step 4: Configuration** : `evening_msg_hour` (20, h), `imp_cons_kwh` (1, kWh), `imp_cons_pct` (50, %), `imp_sun_pct` (60, %), `quiet_from` (22, h), `quiet_to` (7, h), avec aide.
- [ ] **Step 5: Vérifier** `bash /home/claude/clean/suite.sh` (avec `dialog` ajouté à la liste) — Expected: tout OK ; puis test de fumée `/tmp/jsmoke` : un cycle à 10:00 avec pv 2000 W crée « plan du jour » ; à 20:05 le bilan ; une charge qui monte crée une explication ; la commande `dialog` contient du JSON valide.
- [ ] **Step 6: Commit** `"Dialogue : intégration Jeedom (cycle, commandes, configuration)"`

### Task 5: widget — Messages, volets, schéma ajusté

**Files:**
- Modify: `core/template/dashboard/energyManager.html` puis copie identique dans `core/template/mobile/energyManager.html`
- Test: `tests/widget_check.js`

**Interfaces:**
- Consumes: valeurs `#dialog_val#`, `#dialog_id#`, `#dialog_reply_id#`, `#dialog_read_id#` (Task 4).
- Produces: ids `msg`, `msgn`, `sch`, `dlg`, `dlist`, `dread`, `dclose`, `dayx` ; `day` passe dans `sch`.

- [ ] **Step 1: Tests W9–W16** (le faux DOM reçoit `parentNode` pour `emw`, et `execute` enregistre ses appels) :
  - W9 deux non lus → `msgn` affiche « 2 » ; aucun → masqué.
  - W10 clic sur `msg` : `dlg` visible, `day` masqué, appel à `dialog_read` ; second clic : `dlg` masqué.
  - W11 liste : type et texte, plus récent en tête, `<b>` échappé.
  - W12 question en attente : boutons OUI/NON ; clic OUI → `execute` avec `{ message: '5;OUI' }` et « Ta réponse : OUI » affiché.
  - W13 question expirée : « Sans réponse, j’ai gardé ma règle. », pas de bouton.
  - W14 `tog` ouvre la journée et ferme les messages ; libellé « Fermer la journée ».
  - W15 cadre fixé (racine `style.height = '800px'`, hauteurs simulées) : `sch.style.height` = hauteur libre en px ; cadre libre : `sch.style.height === ''`.
  - W16 `dialog` illisible : pastille masquée, liste vide, pas d'exception.
  - Les tests W1–W8b restent verts (journée repliée par défaut, ouverte par `tog`).
- [ ] **Step 2: Lancer** `node tests/widget_check.js` — Expected: W9–W16 FAIL.
- [ ] **Step 3: Implémenter** : bouton et pastille dans `.master` ; enveloppe `.sch` (position relative) autour du schéma, du volet journée (`.ovl`, plein) et du volet messages (`.ovl.msgs`, à droite, `width: min(500px, 100%)`), défilement ; `fit()` appelé en fin de `render()` et par `ResizeObserver` s'il existe : cadre fixé (`style.height` en px sur la racine) → hauteur du schéma = hauteur de la racine − ce qui est au-dessus − les autres blocs, au moins 140 px, SVG en `meet` sur toute l'enveloppe ; sinon hauteur libre et 320 px minimum quand un volet est ouvert. Heures : `HH:MM`, `hier HH:MM`, `JJ/MM HH:MM`. Lu localement à l'ouverture (horodatage), réponse affichée localement en attendant le démon.
- [ ] **Step 4: Copier** le template dashboard vers mobile ; lancer `node tests/widget_check.js` — Expected: tout OK.
- [ ] **Step 5: Vérifier le rendu** dans Chrome (`/tmp/wview`, cadre 1400 × 800 et 600 px libre) : rien ne dépasse, volets lisibles.
- [ ] **Step 6: Commit** `"Widget : messages, journée par-dessus le schéma, schéma ajusté au cadre"`

### Task 6: documentation et version

**Files:**
- Modify: `docs/fr_FR/changelog.md`, `docs/fr_FR/index.md`, `docs/fr_FR/installation.md`, `docs/CONCEPTION.md`, `plugin_info/info.json`

- [ ] **Step 1:** changelog 0.18.0 ; index : section « Fenêtre de dialogue et imprévus » (messages, Discord et ses limites, réglages) ; installation : « Vérifier la fenêtre (0.18.0) » et `php tests/dialog_test.php` dans la liste des tests ; CONCEPTION : principe 16 (le plugin explique, n'attend jamais) ; `info.json` 0.18.0.
- [ ] **Step 2:** `bash /home/claude/clean/suite.sh` et recherche des données personnelles (`/home/claude/audit/scan_clean.py`) — Expected: tout OK, aucun terme sensible.
- [ ] **Step 3: Commit** `"v0.18.0 : documentation et changelog (fenêtre de dialogue, imprévus)"`
