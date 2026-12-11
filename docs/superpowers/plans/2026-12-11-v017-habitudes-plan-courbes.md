# v0.17 — Habitudes, plan, courbes et équipements actifs — plan d'implémentation

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** le plugin apprend la consommation habituelle de la maison, prévoit heure par heure jusqu'au lendemain soir, nourrit ses prévisions du soir avec ces habitudes, et le widget montre ce plan (résumé repliable et courbes) ainsi que les équipements qu'il fait consommer, avec l'origine de leur énergie.

**Architecture:** deux classes pures nouvelles, `energyManagerHabits` (agrégation horaire, grille 7 × 24 de médianes) et `energyManagerPlan` (simulation heure par heure et textes), testées sans Jeedom ; le moteur reçoit la consommation horaire du jour (`$s['cons_hourly']`) et rend la liste des équipements actifs (`info['flows']`) ; `energyManager.class.php` lit l'historique Jeedom une fois par jour, enregistre le réel du jour, lit la prévision du lendemain et publie deux commandes JSON (« Plan », « Flux pilotés ») que le widget dessine.

**Tech Stack:** PHP 8.2 (Jeedom 4.6), tests PHP maison (`check()`), Node pour `tests/widget_check.js`.

**Spec:** `docs/superpowers/specs/2026-12-11-mini-ia-design.md` (§ 5.3, 5.4, 5.5, 5.5 bis, anticipation 1 du § 5.8, § 6 version 2). Maquette validée : canvas « Courbes du plan dans le widget energyManager », option B.

## Global Constraints

- Plugin **générique** : aucune information propre à une installation dans le code, les tests, la doc ou les commits.
- Classes pures sans fonction Jeedom ; propriétés de classe eqLogic/cmd préfixées `_` (`tests/jeedom_rules_test.php`).
- **Jamais de JSON dans la configuration Jeedom** (elle le décode toute seule) : la grille des habitudes est un texte « v;v;…;v » (168 valeurs, 3 décimales, vide = inconnue). Le JSON n'est utilisé que dans le cache et dans les commandes info « Plan » et « Flux pilotés ».
- Lecture d'historique au plus une fois par jour (premier cycle après 03:00) et au démarrage du démon si la grille manque.
- Le widget ne lit que des commandes **info** ; dashboard et mobile restent identiques (`tests/widget_check.js` les teste tous les deux).
- Couleurs : soleil `#f5a623`, maison `#4ec9b0`, batterie `#3ecf63`, EDF et heures creuses `#4a90d9` (HC à 12 % d'opacité), traits `#3b556b`, texte secondaire `#8fb0c4`.
- Jours de la semaine : 0 = lundi … 6 = dimanche (`date('N') - 1`). Heures locales (`date('G')`).
- Défauts : 5 semaines d'habitudes (3 à 8) ; case de la grille = médiane si au moins 3 valeurs ; jour retenu si au moins 20 heures mesurées ; heure retenue si couverte à 80 % ; plan recalculé toutes les 15 min.
- Suite complète avant chaque commit : `for t in engine preview charge clim jeedom_rules habits plan; do php tests/${t}_test.php || exit 1; done; node tests/widget_check.js; for f in core/class/*.php core/ajax/*.php plugin_info/*.php desktop/php/*.php; do php -l "$f" >/dev/null || exit 1; done`.

## Review Focus

1. **Historique absent** (commande maison non historisée, équipement sans historique) : habitudes « absentes » ou « partielles », projections au talon, aucun plantage (tests H6, H7, P8).
2. **Prévision du lendemain inconnue** : pas de période grise ni de chiffres inventés pour demain, texte « prévision inconnue » (test P6).
3. **Valeur aberrante dans l'historique** (pic d'un jour) : la médiane l'écarte (test H4).
4. **Plan ou flux illisibles dans le widget** (JSON vide ou cassé) : le résumé se masque, aucune erreur JavaScript (test W4).
5. **Plus de trois équipements actifs, noms avec caractères spéciaux** : trois cases + « +N », noms échappés (tests W6, W7).

---

### Task 1: `energyManagerHabits` (pur)

**Files:**
- Create: `core/class/energyManagerHabits.class.php`
- Create: `tests/habits_test.php` (même harnais que `tests/charge_test.php` : `check()`, bilan, code de sortie ; `date_default_timezone_set('UTC')` en tête)

**Interfaces:**
- Produces (toutes `public static`) :
  - `hourlyKwh(array $series, $from, $to)` : `$series` = liste de `array(ts, W)` triée ; une valeur vaut jusqu'au point suivant (le premier point peut précéder `$from`). Renvoie `array(tsDébutHeure => kWh)` pour chaque heure de `[$from, $to)` couverte à au moins 80 % (couverture = durée depuis le premier point connu) ; puissance négative comptée 0.
  - `subtract(array $house, array $others)` : par heure présente dans `$house`, `max(0, house − Σ others[i][heure] (0 si absente))`.
  - `grid(array $hourly, $weeks, $todayStart, array $exclude = array())` → `array('grid' => 168 valeurs (index jour*24+heure) ou null, 'days' => int, 'complete' => bool)` ; jours pris dans `[$todayStart − weeks × 7 jours, $todayStart)`, retenus avec au moins 20 heures, sauf ceux de `$exclude` (dates « Ymd ») ; case = médiane si au moins 3 valeurs, sinon null ; `grid` null si moins de 7 jours retenus ; `complete` vrai si au moins `weeks × 7 − 2` jours retenus.
  - `cell(array $grid, $weekday, $hour, $talonKwh)` : la case ; sinon médiane des cases non nulles de cette heure ; sinon `$talonKwh`.
  - `day(array $grid = null, $weekday, $talonKwh)` : 24 valeurs via `cell` (grille null : 24 × talon).
  - `toText(array $grid)` / `fromText($text)` : 168 valeurs séparées par « ; », 3 décimales, vide = null ; `fromText` renvoie null si le texte n'a pas 168 champs.

- [ ] **Step 1: Write the failing tests**

```php
<?php
require_once __DIR__ . '/../core/class/energyManagerHabits.class.php';
date_default_timezone_set('UTC');
// (harnais check() / bilan identique à tests/charge_test.php)
$t0 = gmmktime(0, 0, 0, 11, 2, 2026); // lundi 02/11/2026 00:00 UTC
$h = energyManagerHabits::hourlyKwh(array(array($t0 - 600, 1000), array($t0 + 1800, 3000)), $t0, $t0 + 7200);
check('H1 deux heures : 2 kWh puis 3 kWh', abs($h[$t0] - 2.0) < 0.001 && abs($h[$t0 + 3600] - 3.0) < 0.001);
$h = energyManagerHabits::hourlyKwh(array(array($t0 + 1800, 1000)), $t0, $t0 + 3600);
check('H1b heure couverte à 50 % : absente', !isset($h[$t0]));
$h = energyManagerHabits::hourlyKwh(array(array($t0 - 10, -200)), $t0, $t0 + 3600);
check('H1c puissance négative : 0', $h[$t0] == 0);
$s = energyManagerHabits::subtract(array($t0 => 3.0, $t0 + 3600 => 1.0), array(array($t0 => 2.5), array($t0 => 1.0)));
check('H2 maison moins équipements, plancher 0', $s[$t0] == 0 && $s[$t0 + 3600] == 1.0);
// 5 semaines : 0,5 kWh à toutes les heures, 1,5 kWh le lundi à 19 h
$hourly = array();
for ($d = 0; $d < 35; $d++) { for ($hh = 0; $hh < 24; $hh++) { $ts = $t0 + $d * 86400 + $hh * 3600; $hourly[$ts] = ($d % 7 === 0 && $hh === 19) ? 1.5 : 0.5; } }
$today = $t0 + 35 * 86400;
$g = energyManagerHabits::grid($hourly, 5, $today);
check('H3 grille complète', $g['grid'] !== null && $g['days'] === 35 && $g['complete'] === true);
check('H3b lundi 19 h = 1,5 ; mardi 19 h = 0,5', abs($g['grid'][0 * 24 + 19] - 1.5) < 0.001 && abs($g['grid'][1 * 24 + 19] - 0.5) < 0.001);
$hourly[$t0 + 7 * 86400 + 19 * 3600] = 9.0; // un lundi exceptionnel
check('H4 pic d\'un jour écarté par la médiane', abs(energyManagerHabits::grid($hourly, 5, $today)['grid'][19] - 1.5) < 0.001);
$short = $hourly; for ($hh = 0; $hh < 6; $hh++) { unset($short[$t0 + 14 * 86400 + $hh * 3600]); }
check('H5 jour à 18 h mesurées : écarté', energyManagerHabits::grid($short, 5, $today)['days'] === 34);
check('H5b jour exclu (absence)', energyManagerHabits::grid($hourly, 5, $today, array(gmdate('Ymd', $t0 + 21 * 86400)))['days'] === 34);
$few = array_slice($hourly, 0, 6 * 24, true);
check('H6 moins de 7 jours : pas de grille', energyManagerHabits::grid($few, 5, $today)['grid'] === null);
$g2 = array_fill(0, 168, null); $g2[2 * 24 + 8] = 0.9; $g2[3 * 24 + 8] = 0.7; $g2[4 * 24 + 8] = 0.8;
check('H7 case vide : médiane de l\'heure, sinon talon', abs(energyManagerHabits::cell($g2, 0, 8, 0.4) - 0.8) < 0.001 && abs(energyManagerHabits::cell($g2, 0, 9, 0.4) - 0.4) < 0.001);
check('H7b sans grille : 24 × talon', energyManagerHabits::day(null, 3, 0.4) == array_fill(0, 24, 0.4));
$txt = energyManagerHabits::toText($g2);
check('H8 texte aller-retour', energyManagerHabits::fromText($txt) == $g2 && substr_count($txt, ';') === 167);
check('H8b texte illisible : null', energyManagerHabits::fromText('1;2;3') === null);
```

- [ ] **Step 2: Run to verify they fail** — `php tests/habits_test.php` → Expected : erreur fatale (fichier de classe absent).

- [ ] **Step 3: Implement** `core/class/energyManagerHabits.class.php` (en-tête de licence comme les autres classes, aucune dépendance), fonctions selon Interfaces ; médiane recopiée de `energyManagerEngine::median` (privée là-bas).

- [ ] **Step 4: Run the full suite** — Expected : tout passe, dont `habits`.

- [ ] **Step 5: Commit** — `git add core/class/energyManagerHabits.class.php tests/habits_test.php && git commit -m "Habitudes de consommation : agrégation horaire et grille 7 × 24 de médianes"`

### Task 2: `energyManagerPlan` (pur)

**Files:**
- Create: `core/class/energyManagerPlan.class.php`
- Create: `tests/plan_test.php`

**Interfaces:**
- Produces :
  - `public static function build(array $in)` avec `$in` : `minute` (0-1439), `soc`, `cap_kwh`, `target`, `soc_min`, `reserve` (%), `eff` (aller-retour 0-1), `charge_max` (W), `hc` (liste de `[début, fin]` en minutes, plages HC seulement ; une plage peut passer minuit), `hc_afternoon` (`[début, fin]` ou null), `today` et `tomorrow` : `array('sun' => 24 kWh pessimistes ou null, 'cons' => 24 kWh)`, `ecs` : liste de `array('power' => W, 'today' => kWh restant, 'tomorrow' => kWh)`, `grey` (bool : garde en cours), `grey_morning` (360), `grey_margin` (5), `evening` (1140).
    Renvoie `array('days' => array(jour0, jour1), 'soc_now' => soc)` ; chaque jour : `sun`, `cons` (24, sun null si inconnu), `soc` (25 bornes : `soc[h]` = SOC au début de l'heure h ; aujourd'hui null pour h < heure en cours, `soc[heure en cours]` = SOC actuel), `edf_hc`, `edf_hp`, `lost` (kWh, arrondis à 0,1), `full_at` (heure entière où la cible est atteinte ou null), `grey_from` (heure ou null), `evening_soc` (% arrondi), `known` (bool : soleil connu).
  - `public static function summary(array $plan, array $ctx)` avec `$ctx` : `weekday_today`, `weekday_tomorrow` (0-6), `habits` (`'complete'|'partial'|'none'`) → `array('line1', 'line2', 'today', 'tomorrow')`.

Simulation (spec § 5.4), heure par heure depuis l'heure en cours (au prorata) jusqu'à demain 24:00 :
- `net = sun − cons` (sun inconnu = 0, et jour marqué `known = false`) ; ballon servi d'abord avec le net positif (au plus sa puissance, jusqu'à son besoin du jour) ;
- net positif restant : batterie `min(net, charge_max)` × √η jusqu'à la cible, le reste en `lost` ;
- net négatif : la batterie fournit `|net| / √η` jusqu'au SOC mini, sauf **garde** ; le reste est acheté (HC ou HP selon la plage où tombe le début de l'heure) ;
- **chauffe EDF du ballon** : au début de l'heure creuse de l'après-midi, le besoin restant du jour est acheté en HC pendant la plage (au plus sa puissance × durée), batterie gardée pendant ces heures ;
- **garde (période grise)** : aujourd'hui elle part de `grey` ; chaque jour, à `grey_morning`, si elle n'est pas active, on simule sans garde jusqu'au soir et on l'active si le SOC du soir serait sous la réserve (`grey_from` = cette heure) ; elle se lève dès que le SOC atteint réserve + marge.

Textes de `summary` (chiffres français, virgule décimale) :
- `line1` : « Batterie pleine vers 15 h · EDF prévu 2,4 kWh (1,9 en HC) » ; sans `full_at` : « Batterie à 62 % au soir · … » ; EDF nul : « aucun achat EDF prévu ».
- `line2` : `known` faux → « Demain : prévision inconnue » ; `grey_from` → « Demain gris : période grise dès 6 h » ; sinon « Demain : 17 kWh de soleil, batterie pleine vers 13 h » (ou « batterie à 48 % au soir »).
- `today` / `tomorrow` : « Aujourd’hui : 17 kWh de soleil prévus, la maison en consomme 18 d’habitude un vendredi. Batterie pleine vers 15 h. EDF prévu : 2,4 kWh, dont 1,9 en heures creuses. » ; `habits` partiel → « (habitudes partielles) » après le jour ; absent → « la maison consomme environ 10 kWh (talon, habitudes pas encore apprises) ».

- [ ] **Step 1: Write the failing tests** (`tests/plan_test.php`, harnais identique) :

```php
<?php
require_once __DIR__ . '/../core/class/energyManagerPlan.class.php';
$sun = array_fill(0, 24, 0.0); for ($h = 9; $h <= 16; $h++) { $sun[$h] = 2.5; } // 20 kWh
$cons = array_fill(0, 24, 0.5); // 12 kWh
$in = function ($over) use ($sun, $cons) { return array_merge(array('minute' => 0, 'soc' => 50, 'cap_kwh' => 10, 'target' => 100, 'soc_min' => 10, 'reserve' => 40,
	'eff' => 1.0, 'charge_max' => 3000, 'hc' => array(array(60, 420), array(840, 960)), 'hc_afternoon' => array(840, 960),
	'today' => array('sun' => $sun, 'cons' => $cons), 'tomorrow' => array('sun' => $sun, 'cons' => $cons), 'ecs' => array(),
	'grey' => false, 'grey_morning' => 360, 'grey_margin' => 5, 'evening' => 1140), $over); };
$p = energyManagerPlan::build($in(array()));
check('P1 nuit : la batterie fournit 0,5 kWh par heure', abs($p['days'][0]['soc'][1] - 45) < 0.01);
check('P2 batterie pleine dans la journée', $p['days'][0]['full_at'] !== null && $p['days'][0]['full_at'] >= 9 && $p['days'][0]['full_at'] <= 16);
check('P2b soleil en trop compté perdu', $p['days'][0]['lost'] > 0);
$p = energyManagerPlan::build($in(array('soc' => 60)));
check('P3 batterie suffisante : aucun achat', $p['days'][0]['edf_hc'] == 0 && $p['days'][0]['edf_hp'] == 0);
$p = energyManagerPlan::build($in(array('soc' => 10)));
check('P4 batterie au mini : 3 kWh en HC (1 h-7 h), 1,5 kWh en HP (0 h, 7 h, 8 h)', abs($p['days'][0]['edf_hc'] - 3.0) < 0.05 && abs($p['days'][0]['edf_hp'] - 1.5) < 0.05);
$p = energyManagerPlan::build($in(array('eff' => 0.81, 'soc' => 50, 'minute' => 600)));
check('P5 pertes : SOC plus bas qu\'à 100 %', $p['days'][0]['soc'][11] < energyManagerPlan::build($in(array('soc' => 50, 'minute' => 600)))['days'][0]['soc'][11]);
check('P5b heures passées : SOC inconnu', $p['days'][0]['soc'][5] === null);
$p = energyManagerPlan::build($in(array('tomorrow' => array('sun' => null, 'cons' => $cons))));
check('P6 demain inconnu : pas de période grise, known faux', $p['days'][1]['known'] === false && $p['days'][1]['grey_from'] === null);
$grey = array_fill(0, 24, 0.0); $grey[12] = 0.5;
$p = energyManagerPlan::build($in(array('soc' => 20, 'tomorrow' => array('sun' => $grey, 'cons' => $cons))));
check('P7 demain gris : période grise dès 6 h, batterie gardée', $p['days'][1]['grey_from'] === 6 && $p['days'][1]['soc'][7] >= $p['days'][1]['soc'][6]);
$p = energyManagerPlan::build($in(array('grey' => true, 'soc' => 30, 'minute' => 420)));
check('P7b garde en cours : levée à réserve + 5', $p['days'][0]['soc'][8] == 30 && $p['days'][0]['evening_soc'] > 45);
$ecsIn = array(array('power' => 2000, 'today' => 3.0, 'tomorrow' => 3.0));
$p = energyManagerPlan::build($in(array('ecs' => $ecsIn, 'today' => array('sun' => array_fill(0, 24, 0.0), 'cons' => $cons), 'minute' => 600)));
check('P8 ballon sans soleil : chauffé en HC l\'après-midi (3 kWh) + maison pendant la garde (1 kWh)', abs($p['days'][0]['edf_hc'] - 4.0) < 0.1);
$s = energyManagerPlan::summary(energyManagerPlan::build($in(array())), array('weekday_today' => 4, 'weekday_tomorrow' => 5, 'habits' => 'complete'));
check('P9 résumé du jour', strpos($s['line1'], 'Batterie pleine vers') === 0 && strpos($s['today'], 'un vendredi') !== false);
$s = energyManagerPlan::summary(energyManagerPlan::build($in(array('soc' => 20, 'tomorrow' => array('sun' => $grey, 'cons' => $cons)))), array('weekday_today' => 4, 'weekday_tomorrow' => 5, 'habits' => 'partial'));
check('P9b demain gris, habitudes partielles', $s['line2'] === 'Demain gris : période grise dès 6 h' && strpos($s['today'], 'habitudes partielles') !== false);
$s = energyManagerPlan::summary(energyManagerPlan::build($in(array('tomorrow' => array('sun' => null, 'cons' => $cons)))), array('weekday_today' => 4, 'weekday_tomorrow' => 5, 'habits' => 'none'));
check('P9c demain inconnu, pas d\'habitudes', $s['line2'] === 'Demain : prévision inconnue' && strpos($s['today'], 'talon') !== false);
```

- [ ] **Step 2: Run to verify they fail** — `php tests/plan_test.php` → Expected : erreur fatale (classe absente).

- [ ] **Step 3: Implement** `build` et `summary` selon Interfaces et la simulation décrite. Une fonction privée `simDay(...)` simule un jour à partir d'une heure et d'un état (SOC, garde, besoin du ballon) : `build` l'appelle pour aujourd'hui puis demain, et pour la projection de la période grise à `grey_morning`.

- [ ] **Step 4: Run the full suite** — Expected : tout passe.

- [ ] **Step 5: Commit** — `git add core/class/energyManagerPlan.class.php tests/plan_test.php && git commit -m "Plan heure par heure jusqu'au lendemain soir : batterie, ballon, EDF HC/HP, période grise, textes"`

### Task 3: Moteur : habitudes dans les projections, équipements actifs

**Files:**
- Modify: `core/class/energyManagerEngine.class.php` (`decide()` : `$projected` et fin de cycle ; `eveningSim` ; `ecsForecastPlan` ; nouvelle fonction privée `consKwh`)
- Test: `tests/charge_test.php` (section « C. Habitudes »), `tests/engine_test.php` (section « 43. Flux »)

**Interfaces:**
- Consumes : `$s['cons_hourly']` (24 kWh, consommation hors équipements du jour) — absent = talon, comme aujourd'hui.
- Produces :
  - `private static function consKwh(array $s, array $cfg, $h, $frac)` : `cons_hourly[h] × frac` si numérique, sinon `talon / 1000 × frac`. Utilisée partout où le talon est déduit : `$projected` (somme de l'heure en cours au soir), `eveningSim`, `ecsForecastPlan`.
  - `info['flows']` : liste de `array('id' => int, 'src' => 'soleil'|'batterie'|'edf')`, un élément par équipement actif en fin de cycle (spec § 5.5 bis) : ballon ou radiateur en mode auto, voulu et allumé à la fin du cycle (déjà allumé sans ordre OFF, ou ordre ON ce cycle) ; `src` = `edf` si sa source est `edf`, sinon `batterie` si la batterie se décharge d'au moins `batt_draw_off` avec prêt accordé, sinon `soleil` ; clim dont l'état du module vaut `regul` ou `rest` (même règle soleil / batterie) ; Tesla en mode auto, active, qui charge (≥ `tesla_min_w`) : `soleil`. Données périmées : liste vide.

- [ ] **Step 1: Write the failing tests**

Dans `tests/charge_test.php` :

```php
// C. Habitudes dans les projections (anticipation 1)
$st = base(array('minute' => 540, 'soc' => 30, 'charge_limit' => 3680, 'forecast_kwh' => 10, 'forecast_low_kwh' => 10, 'forecast_hourly' => $morning,
	'cfg' => array('night_reserve' => 50, 'charge_choice' => 'low')));
$cfgC = array_merge(energyManagerEngine::DEFAULTS, $st['cfg']);
$flat = energyManagerEngine::projectEvening($st, $cfgC, array(), 3000);
$heavy = energyManagerEngine::projectEvening(array_merge($st, array('cons_hourly' => array_fill(0, 24, 1.0))), $cfgC, array(), 3000);
check('C1 habitudes plus fortes que le talon : soir plus bas', $heavy < $flat - 10);
check('C1b habitudes égales au talon : même résultat', abs(energyManagerEngine::projectEvening(array_merge($st, array('cons_hourly' => array_fill(0, 24, 0.4))), $cfgC, array(), 3000) - $flat) < 0.001);
$r1 = energyManagerEngine::decide(base(array('soc' => 40, 'forecast_kwh' => 5)));
$r2 = energyManagerEngine::decide(base(array('soc' => 40, 'forecast_kwh' => 5, 'cons_hourly' => array_fill(0, 24, 0.1))));
check('C2 réserve de nuit du ballon : habitudes faibles, SOC projeté plus haut', $r2['info']['night_projected'] > $r1['info']['night_projected']);
```

Dans `tests/engine_test.php`, avant « 25. Plages » :

```php
// 43. Équipements actifs et origine de leur énergie (v0.17)
$fl = function ($r) { $o = array(); foreach ($r['info']['flows'] as $f) { $o[$f['id']] = $f['src']; } return $o; };
$r = energyManagerEngine::decide(base(array('grid' => -1100, 'equips' => array(rad(1)))));
check('F1 radiateur allumé ce cycle au soleil', $fl($r) === array(1 => 'soleil'));
$r = energyManagerEngine::decide(base(array('equips' => array(rad(1, array('is_on' => true, 'power_real' => 1000, 'mode' => 'on'))))));
check('F2 forcé ON à la main : absent', $fl($r) === array());
$r = energyManagerEngine::decide(base(array('equips' => array(rad(1, array('is_on' => false))))));
check('F3 vert mais éteint : absent', $fl($r) === array());
$r = energyManagerEngine::decide(base(array_merge($hcS, array('equips' => array($ecsCold)))));
check('F4 chauffe EDF du ballon : edf', $fl($r) === array(50 => 'edf'));
$r = energyManagerEngine::decide(base(array('soc' => 90, 'batt' => -640, 'forecast_kwh' => 30, 'forecast_low_kwh' => 30, 'forecast_hourly' => $sunD,
	'equips' => array($radOn), 'mem' => array('draw_since' => 1000000 - 61))));
check('F5 décharge avec prêt accordé : batterie', $fl($r) === array(1 => 'batterie'));
$r = energyManagerEngine::decide(base(array('equips' => array($teslaCh))));
check('F6 Tesla qui charge en solaire : soleil', $fl($r) === array(90 => 'soleil'));
$r = energyManagerEngine::decide(base(array('stale' => array('grid'), 'equips' => array($radOn))));
check('F7 données périmées : aucun flux', empty($r['info']['flows']));
```

(`$hcS`, `$ecsCold`, `$sunD`, `$radOn`, `$teslaCh` sont définis dans les sections 41 et 42 : placer la section 43 après elles. Le test d'une clim active passe par `tests/clim_test.php` existant : ajouter `check('F8 clim en régulation : état regul', ...)` seulement si l'état `regul` n'est pas déjà couvert, sinon s'appuyer sur lui.)

- [ ] **Step 2: Run to verify they fail** — Expected : C1, C2 et F1-F7 en FAIL ou en avertissement « Undefined array key "flows" » ; C1b passe déjà.

- [ ] **Step 3: Implement** `consKwh`, son usage dans les trois calculs, et `info['flows']` (plus `'flows' => array()` dans l'`info` des retours anticipés de sécurité).

- [ ] **Step 4: Run the full suite** — Expected : tout passe (sans `cons_hourly`, les attentes existantes ne bougent pas).

- [ ] **Step 5: Commit** — `git commit -am "Moteur : habitudes dans les projections du soir, équipements actifs et origine de leur énergie"`

### Task 4: Côté Jeedom : apprentissage, réel du jour, prévision du lendemain, plan, commandes

**Files:**
- Modify: `core/class/energyManager.class.php`, `plugin_info/configuration.php`, `core/php/energyManager.inc.php` (inclusion des deux nouvelles classes, comme les autres)
- Test: `tests/jeedom_rules_test.php` (doit passer), `php -l`

**Interfaces:**
- Consumes : `energyManagerHabits::*`, `energyManagerPlan::build/summary`, `info['flows']`.
- Produces :
  - Configuration : `habits_weeks` (défaut 5, borné 3-8) dans la section « Batterie : réserve de nuit et ballon » ; textes `habits_grid` (168 valeurs) et `habits_meta` (« Ymd|jours|complete|partial|none ») gérés par le plugin.
  - Commandes info du Gestionnaire : `plan` « Plan » (texte JSON), `flows` « Flux pilotés » (texte JSON), `habits_text` « Habitudes » (texte : « apprises sur 35 jours », « partielles : 12 jours », « absentes : commande maison non historisée »…).
  - `readSolcast()` rend aussi `tomorrow` : `array('kwh', 'low_kwh', 'hourly')` d'après « Prévision J+1 », « Prévision J+1 avec plus de nuages » et « Jour 1 entre XXh et YYh » ; sans horaire, le total J+1 est réparti selon la forme horaire du jour ; rien de lisible : null.
  - `$state['cons_hourly']` = `energyManagerHabits::day(grille, jour, talon / 1000)` avant `decide()`.

- [ ] **Step 1: Implement `learnHabits($_now)`** (protégée par `guard`) : au premier cycle après 03:00 (cache `habits_day` ≠ aujourd'hui) ou si `habits_grid` est vide au démarrage du démon. Lit `history::all` de `cmd_house` et, pour chaque équipement du plugin, de sa commande de puissance source si elle est historisée, sinon de sa propre commande « Puissance » si elle l'est, sur `habits_weeks × 7 + 1` jours ; construit les séries `array(ts, W)`, calcule `hourlyKwh` (de `aujourd'hui − semaines` à aujourd'hui 00:00), `subtract`, `grid` (exclusions : aucune en v0.17) ; enregistre `habits_grid` et `habits_meta` ; journal Info « Habitudes apprises : N jours (complètes|partielles) ». Commande maison absente ou non historisée : `habits_meta` « …|none », une alerte de journal (warning) par jour. Un équipement sans historique rend les habitudes « partielles ».

- [ ] **Step 2: Implement l'historisation** : dans `postSave()`, la commande « Puissance » de chaque équipement (hors Gestionnaire) est historisée (`setIsHistorized(1)` si elle ne l'est pas, puis `save()`), pour que les habitudes puissent l'utiliser plus tard.

- [ ] **Step 3: Implement le réel du jour** (`recordReal($_state, $_now)`, après `learnNight`) : cache JSON `energyManager::real` `{day, h: {heure: [Ws soleil, Ws maison hors équipements, secondes]}, soc: {heure: dernier SOC}}`, remis à zéro au changement de jour ; pas maximal de 120 s entre deux relevés (comme `learnNight`).

- [ ] **Step 4: Implement la prévision du lendemain** dans `readSolcast()` (Interfaces).

- [ ] **Step 5: Implement le plan** (`publishPlan($_state, $_result, $_now)`, appelée après `mirror`, toutes les 15 min ou quand la prévision a changé — empreinte en cache) : entrées de `build` depuis l'état (SOC, capacité, cible, SOC mini, réserve effective, rendement, `charge_max`, plages HC de `hc_slots`, HC de l'après-midi de `hcInfo`, soleil pessimiste horaire du jour et du lendemain avec le rapport « plus de nuages », habitudes du jour et du lendemain, ballons pilotés : puissance, besoin du jour (`need_kwh` ou calcul théorique), besoin de demain (`ecsLearnedNeed(échantillons, null, 0)`, sinon litres × 1,163 × 10 °C / 1000), garde = `mem['grey']`) ; publie dans `plan` le JSON `{v:1, at:"HH:MM", now_h, reserve, hc, days:[{sun,cons,soc,edf_hc,edf_hp,lost,full_at,grey_from,known,text}], real:{sun,cons,soc}, line1, line2}` (réel en kWh par heure = moyenne horaire / 1000) ; `habits_text`.

- [ ] **Step 6: Implement les flux** dans `mirror()` : `flows` = JSON trié par puissance décroissante `[{n: nom, w: W, s: soleil|batterie|edf}]` d'après `info['flows']` ; clims d'un même groupe global fusionnées (« Clims », puissance du groupe, une case). Interrupteur rouge ou simulation : `[]` (le plugin ne fait rien consommer).

- [ ] **Step 7: Implement la page de configuration** (`habits_weeks`, aide : « Nombre de semaines d'historique de la commande Maison utilisées pour apprendre la consommation habituelle, heure par heure et jour par jour. ») et l'inclusion des deux classes.

- [ ] **Step 8: Run the full suite** — Expected : tout passe, `php -l` sans erreur.

- [ ] **Step 9: Commit** — `git commit -am "Jeedom : apprentissage des habitudes, réel du jour, prévision du lendemain, plan et flux publiés"`

### Task 5: Widget : résumé repliable, courbes, équipements actifs

**Files:**
- Modify: `core/template/dashboard/energyManager.html` et `core/template/mobile/energyManager.html` (identiques), `core/class/energyManager.class.php` (`toHtml` : `plan` et `flows` dans la liste des infos lues)
- Test: `tests/widget_check.js`

**Interfaces:**
- Consumes : `#plan_val#`, `#flows_val#` (texte JSON, échappé par `jsStr`), leurs `_id` pour les mises à jour.
- Produces (DOM) : `act-#uid#` (groupe SVG au-dessus de la maison), `sum-#uid#` (ligne de résumé), `sumsvg-#uid#` (mini-courbe), `s1-#uid#` et `s2-#uid#` (deux lignes), `tog-#uid#` (bouton), `day-#uid#` (bloc ouvert : boutons `dt-#uid#` Aujourd'hui / `dm-#uid#` Demain, `chart-#uid#`, `dtxt-#uid#`).

Dessin (spec § 5.5 et 5.5 bis, maquette B) :
- **Équipements actifs** : au plus 3 cases de 80 × 42 aux x 455 (une), 380/470 (deux), 290/380/470 (trois), y = 6 ; fil `M495 95 V72 H<cx> V48` (`M495 95 V48` si cx = 495) en `#3b556b`, flux animé (classe `flow on`) de la couleur de l'origine ; texte : nom (10 px), puissance (12 px), origine (« soleil », « prêt batterie », « EDF », 9 px, de la couleur) ; au-delà de 3 : texte « +N » à droite de la dernière case.
- **Résumé** : mini-courbe 120 × 30 (SOC réel en trait plein, prévu en pointillés depuis maintenant, réserve en pointillés fins), `line1`, `line2` en `#8fb0c4`, bouton « Voir la journée » / « Replier ». Plan illisible ou absent : `sum` masqué.
- **Courbe** (viewBox 600 × 192, x = 36 + h × 22,5 ; bande kW 8-96, 3,5 kW max ; bande SOC 112-172) : rectangles HC, réserve, soleil prévu (pointillés) et réel (trait + aire 22 %), maison prévue / réelle, SOC réel puis prévu, trait « maintenant » (aujourd'hui seulement), graduations 0/6/12/18/24 h, « 3 kW », « 0 », « 100 % », « 0 % » ; légende ; `text` du jour affiché.

- [ ] **Step 1: Write the failing tests** — dans `tests/widget_check.js`, pour chaque version :

```js
const planOk = JSON.stringify({ v: 1, at: '14:30', now_h: 14.5, reserve: 55, hc: [[60, 420], [840, 960]],
	days: [{ sun: Array(24).fill(0.5), cons: Array(24).fill(0.4), soc: Array(25).fill(60), edf_hc: 1.9, edf_hp: 0.5, lost: 0, full_at: 15, grey_from: null, known: true, text: 'Aujourd’hui : test' },
		{ sun: Array(24).fill(0.1), cons: Array(24).fill(0.5), soc: Array(25).fill(45), edf_hc: 5, edf_hp: 11, lost: 0, full_at: null, grey_from: 6, known: true, text: 'Demain : test' }],
	real: { sun: [0, 0.1], cons: [0.4, 0.5], soc: [60, 59] }, line1: 'Batterie pleine vers 15 h · EDF prévu 2,4 kWh (1,9 en HC)', line2: 'Demain gris : période grise dès 6 h' })
let w = run(code, Object.assign({}, base, { plan_val: planOk, flows_val: '[]' }), [])
check(version + ' W1 résumé affiché', w['s1-u1'].textContent.indexOf('Batterie pleine vers 15 h') === 0 && w['s2-u1'].textContent === 'Demain gris : période grise dès 6 h')
check(version + ' W2 replié par défaut', w['day-u1'].style.display === 'none' && w['tog-u1'].textContent === 'Voir la journée')
w['tog-u1'].onclick()
check(version + ' W3 ouvert : courbe et texte du jour', w['day-u1'].style.display !== 'none' && w['chart-u1'].innerHTML.indexOf('<polyline') !== -1 && w['dtxt-u1'].textContent === 'Aujourd’hui : test')
w['dm-u1'].onclick()
check(version + ' W3b demain : texte de demain, pas de trait « maintenant »', w['dtxt-u1'].textContent === 'Demain : test' && w['chart-u1'].innerHTML.indexOf('14:30') === -1)
w = run(code, Object.assign({}, base, { plan_val: '{cassé', flows_val: 'x' }), [])
check(version + ' W4 plan et flux illisibles : résumé masqué, aucun équipement', w['sum-u1'].style.display === 'none' && w['act-u1'].innerHTML === '')
const fl = (n) => JSON.stringify(Array.from({ length: n }, (_, i) => ({ n: 'Équip ' + i, w: 1000 - i, s: ['soleil', 'batterie', 'edf'][i % 3] })))
w = run(code, Object.assign({}, base, { plan_val: planOk, flows_val: fl(2) }), [])
check(version + ' W5 deux équipements : deux cases, flux orange et vert', (w['act-u1'].innerHTML.match(/<rect /g) || []).length === 2 && w['act-u1'].innerHTML.indexOf('#3ecf63') !== -1)
w = run(code, Object.assign({}, base, { plan_val: planOk, flows_val: fl(5) }), [])
check(version + ' W6 cinq équipements : trois cases et +2', (w['act-u1'].innerHTML.match(/<rect /g) || []).length === 3 && w['act-u1'].innerHTML.indexOf('+2') !== -1)
w = run(code, Object.assign({}, base, { plan_val: planOk, flows_val: JSON.stringify([{ n: '<b>x</b>', w: 500, s: 'soleil' }]) }), [])
check(version + ' W7 nom échappé', w['act-u1'].innerHTML.indexOf('<b>') === -1 && w['act-u1'].innerHTML.indexOf('&lt;b&gt;') !== -1)
```

Le faux DOM de `run()` doit accepter `onclick` sur les éléments (déjà le cas : simples objets) ; ajouter `style` initialisé à `{}` (déjà présent).

- [ ] **Step 2: Run to verify they fail** — `node tests/widget_check.js` → Expected : W1 à W7 en FAIL (éléments absents).

- [ ] **Step 3: Implement** dans les deux templates (copie identique) : groupe `act-#uid#` dans le SVG du schéma (avant les cases, pour que les fils passent dessous), bloc résumé + bloc ouvert après le SVG, styles dans la balise `<style>` existante, fonctions `drawActive()`, `drawSummary()`, `drawChart()` appelées par `render()` ; `JSON.parse` dans un try/catch ; tout texte venu des commandes passe par `esc()`. `toHtml` ajoute `plan` et `flows` à sa liste.

- [ ] **Step 4: Run the full suite** — Expected : tout passe (dont `widget OK`).

- [ ] **Step 5: Commit** — `git commit -am "Widget : résumé repliable et courbes du plan, équipements pilotés actifs au-dessus de la maison"`

### Task 6: Documentation et version 0.17.0

**Files:**
- Modify: `docs/fr_FR/changelog.md`, `plugin_info/info.json` (0.17.0), `docs/CONCEPTION.md` (principe 15 « Habitudes et plan », architecture : deux classes, tests ; feuille de route), `docs/fr_FR/index.md` (section « Habitudes, plan et courbes », widget, configuration), `docs/fr_FR/installation.md` (historiser la commande Maison ; « Vérifier le plan (0.17.0) » ; liste des tests)

- [ ] **Step 1: Write** l'entrée `## 0.17.0` du changelog et les docs, dans le style existant, sans valeur propre à une installation.
- [ ] **Step 2: Verify** : balayage des données personnelles hors dépôt sur les fichiers modifiés depuis le début de la version (aucune nouvelle correspondance), puis la suite complète.
- [ ] **Step 3: Commit** — `git commit -am "v0.17.0 : documentation et changelog (habitudes, plan, courbes, équipements actifs)"`
