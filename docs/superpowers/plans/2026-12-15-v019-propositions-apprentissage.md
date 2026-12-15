# v0.19 — Propositions et apprentissage : plan d'implémentation

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** terminer les cinq anticipations (spec § 5.8) et l'apprentissage des réponses (§ 5.9) : garde de la batterie pendant les heures creuses de la nuit, conseil Tesla, absence, liste des règles apprises avec « Oublier ».

**Architecture:** la question 3 (sauter la chauffe EDF) et l'apprentissage générique (`learnFromAnswer`, `ruleFor`, questions de règle) existent déjà. On ajoute à la classe pure `energyManagerDialog` les décisions des questions 2 et 5 et du conseil 4 ; `energyManager.class.php` les branche dans `dialogCycle`, transmet la garde de nuit au moteur (`night_hold`) et la consommation d'absence au plan ; le moteur ajoute la garde de nuit à l'arbitrage de l'onduleur.

**Tech Stack:** PHP 8.2 (Jeedom 4.4+), JavaScript ES5 du template, tests `php tests/*.php`, `node tests/widget_check.js`.

**Spec:** `docs/superpowers/specs/2026-12-11-mini-ia-design.md` (§ 5.1-6, 5.7-3, 5.8, 5.9).

## Global Constraints

- Dépôt public : aucune donnée personnelle ni propre à une installation (noms, lieux, créneaux réels, identifiants), ni dans le code, les tests, les docs ou les messages de commit.
- Pas de JSON en configuration Jeedom (texte « v;v;… ») ; JSON seulement en cache et dans les commandes info.
- Une question n'est jamais bloquante : sans réponse, le comportement par défaut s'applique ; une question expirée ne compte pas pour l'apprentissage.
- Une règle apprise n'applique qu'une proposition validée et reste sous les sécurités (états sûrs, simulation, interrupteur rouge).
- Arbitrage de l'onduleur (§ 5.1-6) : 0 W s'il y a au moins une raison (Tesla en charge, chauffe EDF du ballon sans prêt, période grise, garde des heures creuses de la nuit), sinon maximum ; raison affichée = la première de cette liste.
- Conseil Tesla : `tesla_tip_kwh` = 8 kWh par défaut. Absence : < 50 % de l'habitude sur 48 h ; retour > 80 % pendant 2 h ; NON → plus de question pendant 7 jours.

## Décisions prises ici

- **Fenêtre de la nuit** : heures creuses dont le début n'est pas l'après-midi (12 h-18 h), cherchées à partir de maintenant ; un créneau à cheval sur minuit compte d'un seul tenant.
- **Question 2** posée juste après le bilan, si : énergie perdue prévue demain < 0,5 kWh, pas de période grise, et la garde fait baisser les achats en heures pleines d'au moins 0,5 kWh. Ce gain vient de **deux simulations du plan** (batterie libre / batterie gardée pendant la fenêtre de nuit, option `hold_hours` du plan) : une période grise prévue demain peut annuler le gain, une simple différence de SOC ne le verrait pas (constaté au test de fumée).
- **Consommation des dernières 48 h** : heures complètes du relevé du jour (couverture 80 %) recopiées dans le magasin du dialogue ; il en faut au moins 40 sur 48, et au moins 4 kWh d'habitude sur ces heures.
- **Absence** : la consommation du plan et du moteur devient la moyenne horaire des 24 dernières heures connues ; les jours d'absence et de vacances sont notés en configuration (`absence_days`, texte `Ymd;Ymd`, 70 jours) et écartés de l'apprentissage. Message Discord « absence probable » (imprévu 3), hors simulation. Pas de question d'absence pendant le mode vacances.
- **Conseil Tesla** : un message de type « conseil » juste après le bilan ; heures = première et dernière heure où le soleil prévu demain dépasse la consommation habituelle de 0,3 kWh.
- **« Oublier »** : bouton de la page de configuration → action Ajax → file du dialogue (comme les clics du widget) → appliqué au cycle suivant.
- **« Comme convenu le JJ/MM »** : date de la règle dans le message d'une règle appliquée (y compris la chauffe EDF sautée).

## Review Focus

1. Garde de nuit acceptée puis démon redémarré au milieu de la nuit : la garde continue jusqu'à la fin des heures creuses, puis l'onduleur revient au maximum.
2. Fenêtre de nuit à cheval sur minuit, ou commençant après minuit : bonne heure limite et bonne fin.
3. Absence sans habitudes apprises, ou avec trop peu d'heures mesurées : pas de question.
4. Retour d'absence : fin du mode même si la question de règle est en attente.
5. Une règle « Oublier » pendant qu'une question de règle attend : la situation repart de zéro, sans erreur.

---

### Task 1: questions et conseil (classe pure)

**Files:** Modify `core/class/energyManagerDialog.class.php` ; Test `tests/dialog_test.php`

**Interfaces (Produces, toutes `public static`) :**
- `nightHcWindow(array $slots, $now): ?array` → `array('from' => ts, 'to' => ts)` ; `$slots` au format `energyManagerEngine::parseSlots`.
- `nightHoldQuestion(array $in): ?array` — `$in` : `lost_tomorrow`, `edf_hp_tomorrow`, `soc_from`, `soc_to` (SOC du plan aux bornes), `cap_kwh`, `grey` (bool), `from`, `to` (ts) → `array('text', 'gain')` ou `null`.
- `nightHoldActive(array $st, $now): bool` — garde acceptée (réponse OUI à la question en cours, ou règle appliquée) et `from <= now < to`.
- `teslaTip(array $sun, array $cons, $lostKwh, $minKwh, $name): ?string`.
- `hoursUpdate(array $st, array $realHours, $todayStart): array` (heure ts → kWh, 50 h gardées) ; `absenceCheck(array $st, array $habitByTs, $now): ?array` → `array('actual', 'habit')` ; `returnCheck(array $st, array $habitByTs, $now): bool` (2 dernières heures > 80 %) ; `absenceCons(array $st, $now): ?array` (24 valeurs = moyenne des 24 dernières heures connues, si absence active).
- `forgetRule(array $st, $sit): array` ; `rulesList(array $st): array` (sit, label, rule, since).
- `ruleSince(array $st, $sit): string` (« JJ/MM »).
- `KINDS` gagne `conseil` ; `SITUATIONS` gagne `night_hold` et `absence`.

- [ ] Tests N1-N6 (fenêtre : 01:00-07:00 depuis 20:00 → from 01:00 le lendemain ; 22:00-06:00 → d'un tenant ; créneau de l'après-midi ignoré ; aucun créneau → null ; déjà dans la fenêtre → from = now ; question : conditions et texte avec le gain), NA1-NA3 (garde active : OUI dans la fenêtre, avant/après, règle), T1-T2 (conseil : 12 kWh de 10 h à 16 h ; < 8 kWh → null), AB1-AB6 (heures gardées 50 h ; absence < 50 % ; habitudes trop faibles / heures trop rares → null ; retour > 80 % 2 h ; consommation d'absence), R1-R3 (oublier, liste, date).
- [ ] Lancer `php tests/dialog_test.php` — FAIL ; implémenter ; relancer — OK ; commit.

### Task 2: garde de la nuit dans le moteur

**Files:** Modify `core/class/energyManagerEngine.class.php` ; Test `tests/engine_test.php`

- [ ] Tests : `night_hold` vrai → action `inv_limit` 0 avec la raison « garde des heures creuses de la nuit … » ; avec la période grise active → raison de la période grise (ordre) ; `night_hold` faux après une garde → retour au maximum avec « fin de la garde ».
- [ ] FAIL ; implémenter (`$nightWhy` dans l'arbitrage, après la période grise) ; OK ; commit.

### Task 3: branchement Jeedom

**Files:** Modify `core/class/energyManager.class.php`, `core/ajax/energyManager.ajax.php`, `plugin_info/configuration.php`

- [ ] État du cycle : `night_hold` (lu du magasin du dialogue) ; consommation d'absence pour `cons_hourly` et pour le plan ; `learnHabits` écarte `absence_days`.
- [ ] `dialogCycle` : file « forget » ; réponse OUI à la garde de nuit → `night_hold` ; après le bilan : question 2 (ou règle appliquée, ou rien si « ne plus proposer ») et conseil Tesla ; toutes les 15 min : heures de consommation, absence (question, règle, Discord), retour ; jours d'absence et de vacances notés.
- [ ] Page de configuration : réglage `tesla_tip_kwh` ; liste des règles apprises (date, « Oublier ») ; action Ajax `forget_rule`.
- [ ] Suite complète + test de fumée ; commit.

### Task 4: widget, documentation, version

**Files:** templates dashboard/mobile, `tests/widget_check.js`, `docs/fr_FR/changelog.md`, `docs/fr_FR/index.md`, `docs/CONCEPTION.md`, `plugin_info/info.json`, spec (§ 6 : livré)

- [ ] Test W : un message `conseil` s'affiche « CONSEIL » ; FAIL ; libellé ajouté ; OK.
- [ ] Changelog 0.19.0, index (questions, règles, absence, conseil), CONCEPTION, version 0.19.0 ; suite ; scan des données personnelles ; commit.
