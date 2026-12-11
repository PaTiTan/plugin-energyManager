# v0.16 — Soleil direct, prêt de la batterie, période grise et rendement — plan d'implémentation

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** le soleil va d'abord aux consommateurs, la batterie ne prête que ce que le soleil lui rendra, une chauffe EDF du ballon est vraiment achetée en heure creuse, la batterie se met en garde pendant les périodes grises, et son rendement est connu.

**Architecture:** toute la logique de décision va dans le moteur pur `energyManagerEngine` (et une petite retouche du module pur `energyManagerClim`), testée sans Jeedom. `energyManager.class.php` ne fait que lire la configuration, mesurer le rendement (compteurs) et exposer deux commandes.

**Tech Stack:** PHP 8.2 (Jeedom 4.6), tests PHP maison (`check()`), Node pour `tests/widget_check.js`.

**Spec:** `docs/superpowers/specs/2026-12-11-mini-ia-design.md` (§ 5.1, § 5.2, § 5.10, § 6 version 1).

## Global Constraints

- Plugin **générique** : aucune information propre à une installation (noms, heures, puissances réelles) dans le code, les tests, la doc ou les messages de commit.
- Toute propriété de classe eqLogic/cmd commence par `_` (`tests/jeedom_rules_test.php`).
- Moteur et module clim restent **purs** : aucune fonction Jeedom.
- Priorité des règles : sécurités existantes > nouvelles règles. Le retour à l'état sûr existant (données périmées, simulation, interrupteur rouge) n'est pas modifié.
- Défauts (spec § 5.10) : démarrage en soleil direct 100 % ; décharge de délestage 300 W pendant 60 s ; redémarrage après coupure 3 min ; marge « énergie perdue » 1 kWh ; rendement aller-retour 85 % ; onduleur à 0 W pendant la chauffe EDF du ballon : activé ; période grise : activée (sortie à réserve + 5 points, évaluation toutes les 15 min, au plus un changement par heure).
- Rendement mesuré : jour retenu si C ≥ 2 kWh et |ΔSOC| ≤ 10 points ; médiane des 14 derniers jours retenus, bornée à [70 %, 98 %] ; η_c = η_d = √η.
- Suite complète avant chaque commit : `for t in engine preview charge clim jeedom_rules; do php tests/${t}_test.php || exit 1; done; node tests/widget_check.js; for f in core/class/*.php core/ajax/*.php plugin_info/*.php desktop/php/*.php; do php -l "$f" >/dev/null || exit 1; done`.

## Review Focus

1. **Bruit de l'ESS** : une petite décharge (< 300 W) ou un creux court (< 60 s) ne doit couper aucun consommateur (test D3, Task 3).
2. **Période grise qui bat autour de la réserve** : hystérésis + 5 points et un changement par heure au plus (tests G3, G4, Task 4).
3. **Données manquantes** : sans `batt`, sans prévision horaire, sans compteurs, les règles se dégradent sans risque : pas de prêt, pas de coupure sur décharge, rendement par défaut (tests D6, L4, R5).
4. **Conflits sur l'onduleur** : Tesla en charge + période grise + chauffe EDF en même temps donnent un seul 0 W, raison Tesla d'abord ; à l'arrêt de la Tesla, l'onduleur reste à 0 W si la période grise dure (test G6, Task 4).
5. **Compteurs aberrants** (remise à zéro en cours de journée, compteurs côté continu) : jour rejeté hors [50 %, 110 %], médiane bornée (tests R3, R4, Task 1).

---

### Task 1: Rendement de la batterie (moteur pur) et projections

**Files:**
- Modify: `core/class/energyManagerEngine.class.php` (DEFAULTS ; `$projected` vers la ligne 226 ; boucle de `projectEvening` vers la ligne 924 ; nouvelles fonctions après `ecsSamplesAdd`)
- Test: `tests/charge_test.php` (nouvelle section « R. Rendement »), `tests/engine_test.php:502-504`

**Interfaces:**
- Produces:
  - `DEFAULTS['batt_eff'] = 0.85` (rendement aller-retour, 0-1)
  - `public static function effCharge(array $cfg): float` — √η avec η borné à [0.5, 1.0] (sert à la charge et à la décharge)
  - `public static function battEffDay(float $c, float $d, float $soc0, float $soc1, float $capKwh): ?float`
  - `public static function battEffParse(string $text): array` (liste de floats, valeurs hors ]0, 1.2] ignorées)
  - `public static function battEffAdd(string $text, float $eff): string` (« 0.861;0.842 », 3 décimales, 14 dernières)
  - `public static function battEffEffective(array $samples, float $defaultPct): array` → `array('eff' => float, 'n' => int, 'origin' => 'measured'|'default')`

- [ ] **Step 1: Write the failing tests** — dans `tests/charge_test.php`, avant le bilan final :

```php
// R. Rendement de la batterie
$e = energyManagerEngine::battEffDay(10, 8, 50, 50, 16);
check('R1 SOC inchangé : 8 / 10 = 80 %', abs($e - 0.80) < 0.001);
$e = energyManagerEngine::battEffDay(10, 7.2, 50, 52, 16);
check('R2 SOC +2 points : ≈ 74,8 %', abs($e - 0.748) < 0.002);
check('R3 moins de 2 kWh chargés : rejeté', energyManagerEngine::battEffDay(1.5, 1, 50, 50, 16) === null);
check('R3b ΔSOC > 10 points : rejeté', energyManagerEngine::battEffDay(10, 5, 40, 55, 16) === null);
check('R3c aberrant (> 110 %) : rejeté', energyManagerEngine::battEffDay(4, 6, 50, 50, 16) === null);
check('R3d capacité nulle : rejeté', energyManagerEngine::battEffDay(10, 8, 50, 50, 0) === null);
$h = '';
foreach (array(0.9, 0.8, 0.85) as $v) { $h = energyManagerEngine::battEffAdd($h, $v); }
check('R4 historique texte', $h === '0.900;0.800;0.850');
for ($i = 0; $i < 20; $i++) { $h = energyManagerEngine::battEffAdd($h, 0.8); }
check('R4b 14 valeurs gardées', count(energyManagerEngine::battEffParse($h)) === 14);
check('R4c valeurs illisibles ignorées', energyManagerEngine::battEffParse('0.8;abc;;-1;0.9') == array(0.8, 0.9));
$r = energyManagerEngine::battEffEffective(array(0.80, 0.86, 0.90), 85);
check('R5 3 mesures : médiane, origine mesurée', abs($r['eff'] - 0.86) < 0.001 && $r['n'] === 3 && $r['origin'] === 'measured');
$r = energyManagerEngine::battEffEffective(array(0.80, 0.86), 85);
check('R5b moins de 3 mesures : réglage', abs($r['eff'] - 0.85) < 0.001 && $r['origin'] === 'default');
$r = energyManagerEngine::battEffEffective(array(0.99, 1.05, 1.0), 85);
check('R5c médiane bornée à 98 %', abs($r['eff'] - 0.98) < 0.001);
$r = energyManagerEngine::battEffEffective(array(), 'abc');
check('R5d réglage illisible : 85 %', abs($r['eff'] - 0.85) < 0.001);
check('R6 √η', abs(energyManagerEngine::effCharge(array('batt_eff' => 0.81)) - 0.9) < 0.0001);
```

Change aussi les deux attentes chiffrées existantes, qui intègrent désormais le rendement par défaut :
- `tests/engine_test.php:502-504` : commentaire `(SOC projeté = 40 + (5 - 0,4 x 7) x √0,85 / 16 x 100 = 52,7)`, nom et attente `== 53` (« SOC projeté 53 % »).
- `tests/charge_test.php:92-95` : commentaire `faible : 49 % < 55`, et `K1b` cherche `'49 %'` au lieu de `'51 %'`.

- [ ] **Step 2: Run to verify they fail**

Run: `php tests/charge_test.php | grep -E "FAIL|R1" ; php tests/engine_test.php | grep FAIL`
Expected: `Call to undefined method energyManagerEngine::battEffDay()` (erreur fatale au premier test R).

- [ ] **Step 3: Implement**
  - `battEffDay` : null si `$capKwh <= 0`, `$c < 2`, ou `abs($soc1 - $soc0) > 10` ; ΔE = (soc1 − soc0) / 100 × cap ; x = (ΔE + √(ΔE² + 4·c·d)) / (2c) ; η = x² ; null si η < 0.5 ou η > 1.1 ; sinon η.
  - `battEffEffective` : au moins 3 mesures → médiane bornée à [0.70, 0.98], `origin` `measured` ; sinon `$defaultPct` / 100 (non numérique ou hors [50, 100] → 85) borné à [0.5, 1.0], `origin` `default`.
  - `effCharge` : `sqrt(max(0.5, min(1.0, (float) $cfg['batt_eff'])))`.
  - Projections : dans `decide()`, l'énergie nette `($forecast - talon - ecs)` est multipliée par `effCharge` si positive, divisée si négative, avant d'être convertie en points de SOC. Dans `projectEvening`, même traitement de `$bat` avant `$soc = min($target, ...)`.

- [ ] **Step 4: Run the full suite** (commande des Global Constraints)
Expected: tous les fichiers « Tous les tests passent. », `widget OK`, aucun `php -l` en erreur.

- [ ] **Step 5: Commit**

```bash
git add core/class/energyManagerEngine.class.php tests/charge_test.php tests/engine_test.php
git commit -m "Rendement de la batterie : mesure journalière, médiane, projections de SOC avec pertes"
```

### Task 2: Simulation du soir, énergie perdue et règle du prêt (moteur pur)

**Files:**
- Modify: `core/class/energyManagerEngine.class.php` (`projectEvening` devient une enveloppe de `eveningSim` ; nouvelles fonctions `lostBeforeEvening`, `loanAllowed` ; DEFAULTS)
- Test: `tests/charge_test.php` (section « L. Prêt de la batterie »)

**Interfaces:**
- Consumes: `effCharge(array $cfg)` (Task 1).
- Produces:
  - `DEFAULTS['lost_margin_kwh'] = 1.0`
  - `public static function eveningSim(array $s, array $cfg, array $equips, float $levelW): ?array` → `array('soc' => float, 'lost' => float)` ; null sans `forecast_hourly`. Même boucle que `projectEvening` aujourd'hui ; `lost` (kWh) cumule, quand le net est positif, la part au-dessus de `$levelW` et la part que la batterie ne peut plus prendre au-dessus de la cible (ramenée en énergie côté maison : points de SOC au-delà de la cible × capacité / 100 / √η).
  - `projectEvening(...)` : inchangée en signature, renvoie `eveningSim(...)['soc']` (ou null).
  - `public static function lostBeforeEvening(array $s, array $cfg, array $equips): ?float` → `eveningSim($s, $cfg, $equips, $cfg['charge_max'])['lost']`, null sans prévision horaire.
  - `public static function loanAllowed(array $s, array $cfg, array $equips, float $projected, float $drawW, bool $teslaActive): array` → `array('ok' => bool, 'why' => string)`. Refus, dans cet ordre : `batt` absente (« batterie non mesurée ») ; `$teslaActive` (« la Tesla prendrait ce soleil ») ; `$projected < night_reserve` (« la nuit ne serait plus couverte (SOC projeté X % < réserve Y %) ») ; perte null (« pas de prévision horaire ») ; perte < `$drawW / 1000 + lost_margin_kwh` (« le soleil ne le lui rendrait pas (Z kWh perdus prévus < W kWh) »). Accord : « prêt accordé : Z kWh de soleil perdus sinon d'ici ce soir ».

- [ ] **Step 1: Write the failing tests**

```php
// L. Prêt de la batterie
$sun8 = array_fill(0, 24, 0.0); for ($h = 9; $h <= 18; $h++) { $sun8[$h] = 4.0; }
$dark = array_fill(0, 24, 0.0); for ($h = 9; $h <= 16; $h++) { $dark[$h] = 0.5; }
$ls = function ($over) { return base(array_merge(array('minute' => 600, 'soc' => 90, 'batt' => -600, 'forecast_kwh' => 30, 'forecast_low_kwh' => 30,
	'cfg' => array('night_reserve' => 50, 'batt_target' => 100)), $over)); };
$st = $ls(array('forecast_hourly' => $sun8));
$cfgL = array_merge(energyManagerEngine::DEFAULTS, $st['cfg']);
check('L1 soleil abondant, batterie presque pleine : du soleil perdu', energyManagerEngine::lostBeforeEvening($st, $cfgL, array()) > 5);
check('L1b même SOC que projectEvening', abs(energyManagerEngine::eveningSim($st, $cfgL, array(), 1000)['soc'] - energyManagerEngine::projectEvening($st, $cfgL, array(), 1000)) < 0.001);
$st2 = $ls(array('forecast_hourly' => $dark, 'soc' => 40));
check('L2 jour gris : rien de perdu', energyManagerEngine::lostBeforeEvening($st2, array_merge(energyManagerEngine::DEFAULTS, $st2['cfg']), array()) == 0);
check('L3 sans prévision horaire : null', energyManagerEngine::lostBeforeEvening($ls(array()), $cfgL, array()) === null);
$ok = energyManagerEngine::loanAllowed($st, $cfgL, array(), 95, 600, false);
check('L4 prêt accordé', $ok['ok'] === true && strpos($ok['why'], 'prêt accordé') !== false);
$no = energyManagerEngine::loanAllowed($st, $cfgL, array(), 95, 600, true);
check('L5 Tesla active : refusé', $no['ok'] === false && strpos($no['why'], 'Tesla') !== false);
$no = energyManagerEngine::loanAllowed($st, $cfgL, array(), 45, 600, false);
check('L6 nuit non couverte : refusé', $no['ok'] === false && strpos($no['why'], 'nuit') !== false);
$no = energyManagerEngine::loanAllowed($st2, array_merge(energyManagerEngine::DEFAULTS, $st2['cfg']), array(), 60, 600, false);
check('L7 soleil qui ne le rendrait pas : refusé', $no['ok'] === false && strpos($no['why'], 'rendrait pas') !== false);
$no = energyManagerEngine::loanAllowed($ls(array('batt' => null, 'forecast_hourly' => $sun8)), $cfgL, array(), 95, 600, false);
check('L8 batterie non mesurée : refusé', $no['ok'] === false);
$no = energyManagerEngine::loanAllowed($ls(array()), $cfgL, array(), 95, 600, false);
check('L9 sans prévision horaire : refusé', $no['ok'] === false && strpos($no['why'], 'prévision') !== false);
```

- [ ] **Step 2: Run to verify they fail**
Run: `php tests/charge_test.php | tail -3`
Expected: erreur fatale `Call to undefined method energyManagerEngine::lostBeforeEvening()`.

- [ ] **Step 3: Implement** `eveningSim`, `lostBeforeEvening`, `loanAllowed` comme décrit dans Interfaces ; `projectEvening` délègue à `eveningSim`. Textes au format des exemples, chiffres arrondis (`round(x, 1)` pour les kWh, `round()` pour les %).

- [ ] **Step 4: Run the full suite** — Expected : tout passe (les tests K du curseur sont inchangés par la délégation).

- [ ] **Step 5: Commit**

```bash
git add core/class/energyManagerEngine.class.php tests/charge_test.php
git commit -m "Prêt de la batterie : énergie perdue avant le soir et règle du prêt"
```

### Task 3: Soleil direct dans `decide()` : démarrage à 100 %, coupure sur décharge, redémarrage, clims

**Files:**
- Modify: `core/class/energyManagerEngine.class.php` (DEFAULTS ; mémoire par défaut de `decide()` ; après `$ecsMayTake` ; `$climCtx` ; 4b délestage ; 4c démarrage)
- Modify: `core/class/energyManagerClim.class.php:345-368` (baisse de consigne)
- Modify: `core/class/energyManagerPreview.class.php:41` (`MEM_KEEP`)
- Test: `tests/engine_test.php` (section « 41. Soleil direct d'abord » + 7 attentes existantes), `tests/clim_test.php`, `tests/preview_test.php`

**Interfaces:**
- Consumes: `loanAllowed(...)` (Task 2).
- Produces:
  - DEFAULTS : `start_ratio` 1.0, `batt_draw_off` 300, `batt_draw_hold` 60, `restart_min` 180.
  - Mémoire : `draw_since` (int, début de la décharge ≥ seuil), `draw_cut` (array id ⇒ heure de la coupure pour décharge, purgé au-delà de `restart_min`).
  - `$climCtx['draw']` (W de décharge comptés comme soutirage, 0 sinon) et `$climCtx['draw_active']` (bool).
  - `info['loan']` : texte de `loanAllowed` du cycle.
  - `energyManagerPreview::MEM_KEEP` contient aussi `draw_since`, `grey`, `grey_eval`, `grey_changed` (les trois derniers servent à la Task 4).

Règle (spec § 5.1, règles 1, 2, 3, 7) : `$draw = max(0, -batt)` si `batt` est numérique, sinon 0 ; `draw_since` suit `$draw >= batt_draw_off` ; `$loan = loanAllowed($s, $cfg, $equips, $projected, $draw, $teslaSolar && $teslaRoom)` ; `$drawShed = batt numérique && $daytime && draw_since > 0 && now − draw_since >= batt_draw_hold && !$loan['ok']`. Le délestage 4b part sur `$shedding || $drawShed` ; quand seul `$drawShed` le déclenche, la raison est `batterie en décharge de X W depuis Y s : <nom> passerait par la batterie (aller-retour ≈ N % de pertes) — <raison du refus de prêt>`, avec N = round((1 − batt_eff) × 100) et l'id coupé est noté dans `draw_cut`. Au démarrage 4c, un id présent dans `draw_cut` depuis moins de `restart_min` attend avec `coupé pour décharge de la batterie : redémarrage dans N min`.

- [ ] **Step 1: Write the failing tests** — dans `tests/engine_test.php`, avant « 25. Plages » :

```php
// 41. Soleil direct d'abord (v0.16)
$r = energyManagerEngine::decide(base(array('grid' => -900, 'equips' => array(rad(1)))));
check('D1 surplus 900 W < 100 % de 1000 W : attend', find_action($r, 'equip', array('cmd' => 'on')) === null && strpos($v($r, 1)['text'], 'surplus 900 W < 1000 W') !== false);
$r = energyManagerEngine::decide(base(array('grid' => -1000, 'equips' => array(rad(1)))));
check('D1b surplus 1000 W : démarre', find_action($r, 'equip', array('id' => 1, 'cmd' => 'on')) !== null);
$radOn = rad(1, array('is_on' => true, 'power_real' => 1000));
$r = energyManagerEngine::decide(base(array('batt' => -640, 'equips' => array($radOn), 'mem' => array('draw_since' => 1000000 - 61))));
$a = find_action($r, 'equip', array('id' => 1, 'cmd' => 'off'));
check('D2 décharge 640 W depuis 61 s, sans prévision : coupé', $a !== null && strpos($a['reason'], 'batterie en décharge de 640 W') !== false && strpos($a['reason'], '15 % de pertes') !== false);
check('D2b coupure notée pour le redémarrage', isset($r['mem']['draw_cut'][1]));
$r = energyManagerEngine::decide(base(array('batt' => -640, 'equips' => array($radOn), 'mem' => array('draw_since' => 1000000 - 30))));
check('D2c décharge depuis 30 s : pas encore', find_action($r, 'equip', array('cmd' => 'off')) === null);
$r = energyManagerEngine::decide(base(array('batt' => -640, 'equips' => array($radOn))));
check('D2d début de décharge mémorisé', $r['mem']['draw_since'] === 1000000);
$r = energyManagerEngine::decide(base(array('batt' => -200, 'equips' => array($radOn), 'mem' => array('draw_since' => 1000000 - 300))));
check('D3 décharge 200 W (bruit) : rien, minuterie remise à zéro', find_action($r, 'equip', array('cmd' => 'off')) === null && $r['mem']['draw_since'] === 0);
$sunD = array_fill(0, 24, 0.0); for ($h = 9; $h <= 18; $h++) { $sunD[$h] = 4.0; }
$r = energyManagerEngine::decide(base(array('soc' => 90, 'batt' => -640, 'forecast_kwh' => 30, 'forecast_low_kwh' => 30, 'forecast_hourly' => $sunD,
	'equips' => array($radOn), 'mem' => array('draw_since' => 1000000 - 61))));
check('D4 prêt accordé : le radiateur reste', find_action($r, 'equip', array('cmd' => 'off')) === null && strpos($r['info']['loan'], 'prêt accordé') !== false);
$teslaOn = array('id' => 90, 'type' => 'tesla', 'name' => 'Tesla', 'mode' => 'auto', 'active' => true, 'power_real' => 0, 'power_theo' => 7000, 'priority' => 1);
$r = energyManagerEngine::decide(base(array('soc' => 90, 'batt' => -640, 'forecast_kwh' => 30, 'forecast_low_kwh' => 30, 'forecast_hourly' => $sunD,
	'equips' => array($teslaOn, $radOn), 'mem' => array('draw_since' => 1000000 - 61))));
check('D5 Tesla active : pas de prêt, coupé', find_action($r, 'equip', array('id' => 1, 'cmd' => 'off')) !== null);
$r = energyManagerEngine::decide(base(array('batt' => null, 'equips' => array($radOn), 'mem' => array('draw_since' => 1000000 - 300))));
check('D6 batterie non mesurée : aucune coupure sur décharge', find_action($r, 'equip', array('cmd' => 'off')) === null);
$r = energyManagerEngine::decide(base(array('grid' => -1500, 'equips' => array(rad(1)), 'mem' => array('draw_cut' => array(1 => 1000000 - 60)))));
check('D7 coupé il y a 1 min : attend le redémarrage', find_action($r, 'equip', array('cmd' => 'on')) === null && strpos($v($r, 1)['text'], 'redémarrage dans') !== false);
$r = energyManagerEngine::decide(base(array('grid' => -1500, 'equips' => array(rad(1)), 'mem' => array('draw_cut' => array(1 => 1000000 - 200)))));
check('D7b coupé il y a plus de 3 min : redémarre, trace purgée', find_action($r, 'equip', array('id' => 1, 'cmd' => 'on')) !== null && !isset($r['mem']['draw_cut'][1]));
$r = energyManagerEngine::decide(base(array('batt' => -640, 'equips' => array(ecs(array('is_on' => true, 'power_real' => 2300)), $radOn), 'mem' => array('draw_since' => 1000000 - 61))));
check('D8 un seul par cycle, radiateur avant ballon', find_action($r, 'equip', array('id' => 1, 'cmd' => 'off')) !== null && find_action($r, 'equip', array('id' => 50, 'cmd' => 'off')) === null);
```

`$v` est la fonction d'avis déjà définie dans la section 40 : placer la section 41 après elle.

Mettre à jour les attentes existantes qui reposaient sur 70 % (même intention, seuil 100 %) :
- l. 71-72 : `grid` −900 → −1100, nom « surplus 1100 W : radiateur ON » ;
- l. 74 : nom « marge Tesla 300 W : 900 < 1000 + 300 » ;
- l. 195 (24c) et l. 212 (24f) : `grid` −1200 → −1400 ;
- l. 479 : `grid` −900 → −1100 ;
- l. 553 : texte attendu `surplus 1450 W ≥ 1000 W` ; l. 556 : `surplus 300 W < 1000 W`.

Dans `tests/clim_test.php`, juste après le test « baisse : > 1 000 W → repos direct » (l. 146, mêmes `$a`, `$b`, `$mem2`) :

```php
// décharge de la batterie comptée comme un soutirage (v0.16)
$r = energyManagerClim::decide(array($a, $b), ctx(array('now' => 1001000, 'draw' => 800, 'draw_active' => true)), $mem2);
$x = find_action($r, 'clim_setpoint', array('id' => 1, 'value' => 19.5));
check('décharge batterie : le moins prioritaire baisse de 0,5', $x !== null && strpos($x['reason'], 'décharge batterie 800 W') !== false);
$r = energyManagerClim::decide(array($a, $b), ctx(array('now' => 1001000, 'draw' => 1200, 'draw_active' => true)), $mem2);
check('décharge batterie > 1 000 W : repos direct', find_action($r, 'clim_setpoint', array('id' => 1, 'value' => 18.5)) !== null);
$r = energyManagerClim::decide(array($a, $b), ctx(array('now' => 1001000, 'draw' => 800, 'draw_active' => false)), $mem2);
check('décharge non retenue : rien ne baisse', find_action($r, 'clim_setpoint', array('id' => 1)) === null);
```

Dans `tests/preview_test.php` : `check('mémoire de l\'aperçu : minuteries v0.16 gardées', count(array_diff(array('draw_since', 'grey', 'grey_eval', 'grey_changed'), energyManagerPreview::MEM_KEEP)) === 0 && !in_array('draw_cut', energyManagerPreview::MEM_KEEP, true));`

- [ ] **Step 2: Run to verify they fail**
Run: `php tests/engine_test.php | grep -E "FAIL" ; php tests/clim_test.php | grep FAIL ; php tests/preview_test.php | grep FAIL`
Expected: D1, D2, D2b, D2d, D3 (minuterie), D4 (`info['loan']` absente), D5, D7, D7b, les deux premiers tests clim et le test preview en FAIL ; D2c, D6, D8 peuvent déjà passer (rien n'est coupé aujourd'hui) ; les 7 attentes mises à jour échouent tant que `start_ratio` vaut 0.7.

- [ ] **Step 3: Implement** la règle décrite plus haut dans `decide()` ; dans `energyManagerClim::decide`, le déclenchement de la baisse devient `(soutirage durable) || !empty($ctx['draw_active'])`, la puissance comparée à `clim_rest_import` et affichée est `import + draw` quand `draw_active`, et le mot affiché est `décharge batterie` quand seul `draw_active` déclenche (sinon `soutirage`) ; `MEM_KEEP` complété.

- [ ] **Step 4: Run the full suite** — Expected : tout passe.

- [ ] **Step 5: Commit**

```bash
git add core/class/energyManagerEngine.class.php core/class/energyManagerClim.class.php core/class/energyManagerPreview.class.php tests/engine_test.php tests/clim_test.php tests/preview_test.php
git commit -m "Soleil direct d'abord : démarrage à 100 %, coupure quand la batterie se décharge sans prêt, redémarrage différé"
```

### Task 4: Onduleur : chauffe EDF du ballon, période grise, arbitrage

**Files:**
- Modify: `core/class/energyManagerEngine.class.php` (DEFAULTS ; mémoire ; section « 5b. Onduleur Victron » ; `info` ; texte `decision`)
- Test: `tests/engine_test.php` (section « 42. Onduleur »)

**Interfaces:**
- Consumes: `loanAllowed`, `projectEvening` (Tasks 1-2), `$cands` de la section 4 (`_want`, `_source`).
- Produces:
  - DEFAULTS : `inv_zero_ecs_edf` 1, `grey_hold` 1, `grey_margin` 5, `grey_eval` 900, `grey_min_change` 3600.
  - Mémoire : `grey` (0/1, entier), `grey_eval` (heure de la dernière évaluation), `grey_changed` (heure du dernier changement), toutes à 0 par défaut dans la mémoire initiale de `decide()`.
  - `info['grey']` (0/1), `info['grey_proj']` (SOC projeté arrondi, ou null), `info['inv_why']` (raison du 0 W, '' sinon).

Règle (spec § 5.1, règles 4, 5, 6) :
- **Chauffe EDF** : un ballon de `$cands` avec `_want` et `_source === 'edf'`, si `inv_zero_ecs_edf` vaut 1. Prêt évalué avec `$drawW = max(0, power_theo + talon − pv)` : 0 W ⇒ pas de prêt nécessaire (pas de raison) ; sinon raison si `loanAllowed(...)` refuse. Raison : `chauffe EDF du ballon en heure creuse : la batterie garde sa charge pour la soirée`.
- **Période grise** (si `grey_hold` vaut 1) : évaluée quand `now − grey_eval >= 900` ; projection `gp` = `projectEvening($s, $cfg, $equips, charge_max)` si `forecast_hourly`, sinon le SOC ; entrée si `gp < night_reserve`, sortie si `gp >= night_reserve + grey_margin` ; un changement seulement si `now − grey_changed >= grey_min_change` (ou `grey_changed` à 0). Raison : `période grise : la batterie ne tiendrait pas la nuit (SOC prévu X % < réserve Y %), elle se charge sans se décharger`.
- **Arbitrage** : 0 W si une raison existe, dans l'ordre Tesla en charge, chauffe EDF, période grise ; sinon le comportement actuel (délai `inv_release_delay` après l'arrêt de la Tesla, puis maximum). Le texte de `decision` reçoit ` — onduleur à 0 W : <raison>` quand l'onduleur est voulu à 0 W.

- [ ] **Step 1: Write the failing tests**

```php
// 42. Onduleur : chauffe EDF du ballon, période grise, arbitrage (v0.16)
$ecsCold = ecs(array('water_temp' => 40, 'min_temp' => 52));
$hcS = array('minute' => 15 * 60, 'pv' => 500, 'grid' => 0, 'batt' => 0, 'soc' => 70, 'hc_afternoon' => true, 'hc_afternoon_end' => 16 * 60, 'inv_limit' => 4000);
$r = energyManagerEngine::decide(base(array_merge($hcS, array('equips' => array($ecsCold)))));
$a = find_action($r, 'inv_limit');
check('G1 chauffe EDF du ballon : onduleur à 0 W', $a !== null && $a['value'] == 0 && strpos($a['reason'], 'chauffe EDF') !== false);
check('G1b raison dans la décision', strpos($r['info']['decision'], 'onduleur à 0 W') !== false && $r['info']['inv_why'] !== '');
$r = energyManagerEngine::decide(base(array_merge($hcS, array('cfg' => array('inv_zero_ecs_edf' => 0), 'equips' => array($ecsCold)))));
check('G1c option désactivée : onduleur inchangé', find_action($r, 'inv_limit') === null);
$r = energyManagerEngine::decide(base(array('soc' => 30, 'inv_limit' => 4000, 'cfg' => array('night_reserve' => 50))));
$a = find_action($r, 'inv_limit');
check('G2 période grise : onduleur à 0 W', $a !== null && $a['value'] == 0 && strpos($a['reason'], 'période grise') !== false && $r['mem']['grey'] === 1);
$r = energyManagerEngine::decide(base(array('soc' => 30, 'inv_limit' => 4000, 'cfg' => array('night_reserve' => 50, 'grey_hold' => 0))));
check('G2b option désactivée : rien', find_action($r, 'inv_limit') === null && $r['info']['grey'] === 0);
// tesla_off_since ancien : sinon le délai de 30 s après l'arrêt de la Tesla (règle existante) retient l'onduleur
$gm = array('grey' => 1, 'grey_eval' => 0, 'grey_changed' => 1000000 - 4000, 'tesla_off_since' => 1000000 - 600);
$r = energyManagerEngine::decide(base(array('soc' => 53, 'inv_limit' => 0, 'cfg' => array('night_reserve' => 50), 'mem' => $gm)));
check('G3 53 % < réserve + 5 : la garde continue', find_action($r, 'inv_limit') === null && $r['mem']['grey'] === 1);
$r = energyManagerEngine::decide(base(array('soc' => 56, 'inv_limit' => 0, 'cfg' => array('night_reserve' => 50), 'mem' => $gm)));
$a = find_action($r, 'inv_limit');
check('G4 56 % ≥ réserve + 5 : libérée', $a !== null && $a['value'] == 4000 && $r['mem']['grey'] === 0);
$r = energyManagerEngine::decide(base(array('soc' => 56, 'inv_limit' => 0, 'cfg' => array('night_reserve' => 50), 'mem' => array_merge($gm, array('grey_changed' => 1000000 - 100)))));
check('G4b changement il y a moins d\'une heure : attend', find_action($r, 'inv_limit') === null && $r['mem']['grey'] === 1);
$r = energyManagerEngine::decide(base(array('soc' => 30, 'inv_limit' => 4000, 'cfg' => array('night_reserve' => 50), 'mem' => array('grey' => 0, 'grey_eval' => 1000000 - 100))));
check('G5 évaluée il y a moins de 15 min : pas encore', find_action($r, 'inv_limit') === null);
$teslaCh = array('id' => 90, 'type' => 'tesla', 'name' => 'Tesla', 'mode' => 'auto', 'active' => true, 'power_real' => 2000, 'power_theo' => 7000, 'priority' => 1);
$r = energyManagerEngine::decide(base(array('soc' => 30, 'inv_limit' => 4000, 'cfg' => array('night_reserve' => 50), 'equips' => array($teslaCh))));
$a = find_action($r, 'inv_limit');
check('G6 Tesla + période grise : un seul 0 W, raison Tesla', $a !== null && $a['value'] == 0 && strpos($a['reason'], 'Tesla') !== false);
$r = energyManagerEngine::decide(base(array('soc' => 30, 'inv_limit' => 0, 'cfg' => array('night_reserve' => 50),
	'mem' => array('grey' => 1, 'grey_eval' => 1000000 - 100, 'grey_changed' => 1000000 - 100, 'tesla_off_since' => 1000000 - 600))));
check('G6b Tesla arrêtée, période grise : reste à 0 W', find_action($r, 'inv_limit') === null);
```

- [ ] **Step 2: Run to verify they fail**
Run: `php tests/engine_test.php | grep FAIL`
Expected: G1, G1b, G2, G4, G6b (aujourd'hui l'onduleur repasse au maximum) en FAIL ; G1c, G2b, G3, G4b, G5, G6 peuvent passer par hasard (pas d'action), c'est attendu.

- [ ] **Step 3: Implement** la règle décrite plus haut dans la section 5b de `decide()` et les clés `info`.

- [ ] **Step 4: Run the full suite** — Expected : tout passe.

- [ ] **Step 5: Commit**

```bash
git add core/class/energyManagerEngine.class.php tests/engine_test.php
git commit -m "Onduleur : chauffe EDF du ballon achetée en heure creuse, période grise, arbitrage des raisons"
```

### Task 5: Côté Jeedom : configuration, mesure du rendement, commandes

**Files:**
- Modify: `core/class/energyManager.class.php` (`engineConfig` ; nouvelle `learnBattEff` appelée dans `runCycle` après `learnNight` ; `postSave` du Gestionnaire ; mise à jour des commandes en fin de cycle)
- Modify: `plugin_info/configuration.php` (nouvelle section ; libellés des compteurs)
- Modify: `plugin_info/install.php` (défauts des deux cases à cocher)
- Test: `tests/jeedom_rules_test.php` (inchangé, doit passer) ; `php -l`

**Interfaces:**
- Consumes: `battEffDay`, `battEffParse`, `battEffAdd`, `battEffEffective` (Task 1) ; clés DEFAULTS des Tasks 1-4.
- Produces:
  - Clés de configuration : `start_ratio` (%, défaut 100), `batt_draw_off` (W, 300), `batt_draw_hold` (s, 60), `restart_min` (min, 3), `lost_margin_kwh` (kWh, 1), `batt_eff` (%, 85), `inv_zero_ecs_edf` (case, 1), `grey_hold` (case, 1) ; historique `batt_eff_history` (texte).
  - `engineConfig()` : `start_ratio` = %/100 borné à [0.7, 1.0] ; `restart_min` en secondes ; `batt_eff` = `battEffEffective(...)['eff']` ; les autres tels quels.
  - Commandes info du Gestionnaire : `batt_eff_info` « Rendement batterie » (numérique, %) et `batt_eff_text` « Rendement batterie (origine) » (texte : « mesuré sur N jours » ou « réglage, N mesure(s) sur 3 »).

- [ ] **Step 1: Implement `learnBattEff($_state, $_now)`** (même style que `learnNight`, protégée par try/catch dans `runCycle`) : sans les deux compteurs (`cmd_kwh_charge`, `cmd_kwh_discharge`) lisibles, ne fait rien. Cache : `eff_day` (Ymd), `eff_soc0` (SOC au premier cycle du jour), `eff_c`, `eff_d`, `eff_soc1`, `eff_t` (dernier relevé). Même jour : met à jour `eff_c`, `eff_d`, `eff_soc1`, `eff_t`. Nouveau jour : si le dernier relevé date de moins de 30 min avant minuit, calcule `battEffDay(eff_c, eff_d, eff_soc0, eff_soc1, batt_kwh)` ; une valeur non nulle est ajoutée à `batt_eff_history` (mise à jour aussi de `self::$_cfgMemo`), journalisée au niveau info (« Rendement batterie du JJ/MM : 86 % (chargé X kWh, déchargé Y kWh) ») ; un jour rejeté est journalisé en debug avec la raison. Puis repart sur le jour courant.

- [ ] **Step 2: Implement** `engineConfig()`, les deux commandes dans `postSave()` (liste des infos numériques et texte du Gestionnaire) et leur mise à jour à chaque cycle avec `battEffEffective(battEffParse(cfg('batt_eff_history')), cfg('batt_eff', 85))`.

- [ ] **Step 3: Implement la page de configuration** : section `<legend><i class="fas fa-leaf"></i> {{Soleil direct et batterie}}</legend>` après « Batterie : réserve de nuit et ballon », avec `em_val_row` pour les six valeurs (aides : démarrage « part de la puissance d'un consommateur que le soleil doit couvrir pour le démarrer » ; décharge « au-delà, pendant ce délai, un consommateur lancé au soleil est coupé si la batterie ne peut pas le lui prêter » ; marge « énergie perdue » ; rendement « utilisé tant que moins de 3 jours ont été mesurés ; valeur utilisée dans la commande Rendement batterie »), et deux cases à cocher sur le modèle de « Mode simulation » : « Onduleur à 0 W pendant la chauffe EDF du ballon » et « Période grise : garder la batterie quand elle ne tiendrait pas la nuit ». Les libellés de `cmd_kwh_charge` et `cmd_kwh_discharge` perdent « (réservé, pas encore utilisé) » et gagnent l'aide « Compteurs du jour, remis à zéro à minuit : servent à mesurer le rendement de la batterie. ».

- [ ] **Step 4: Implement `install.php`** : dans `energyManager_install()` et `energyManager_update()`, pour `inv_zero_ecs_edf` et `grey_hold`, `config::save(<clé>, 1, 'energyManager')` si la clé est absente ou vide (même modèle que `simulation`), pour qu'une page de configuration enregistrée sans y toucher ne les désactive pas.

- [ ] **Step 5: Run the full suite** — Expected : tout passe, `php -l` sans erreur, `jeedom_rules_test` OK.

- [ ] **Step 6: Commit**

```bash
git add core/class/energyManager.class.php plugin_info/configuration.php plugin_info/install.php
git commit -m "Configuration du soleil direct, mesure du rendement par les compteurs du jour, commandes Rendement batterie"
```

### Task 6: Documentation et version 0.16.0

**Files:**
- Modify: `docs/fr_FR/changelog.md`, `plugin_info/info.json` (`version` 0.16.0), `docs/CONCEPTION.md` (§ 2 : principes 5, 6 et 4b mis à jour, nouveau principe 14 ; § 5 « Livré » v0.16 ; § 6 point ouvert « compteurs côté AC ou DC »), `docs/fr_FR/index.md` et `docs/fr_FR/installation.md` (nouvelle section de configuration, compteurs, comportement des deux règles d'onduleur et de la coupure sur décharge)

- [ ] **Step 1: Write** l'entrée `## 0.16.0` du changelog, dans le style des précédentes : soleil direct (démarrage à 100 %, coupure sur décharge, redémarrage après 3 min, clims), règle du prêt, chauffe EDF du ballon onduleur à 0 W, période grise, rendement (réglage, mesure, projections), nouvelles commandes et réglages, tests ajoutés. Aucune valeur propre à une installation.

- [ ] **Step 2: Verify** : balayage des données personnelles avec le script de la session, gardé **hors du dépôt** (ses motifs ne doivent jamais y entrer), sur tous les fichiers modifiés depuis `a0e4699`. Expected : aucune correspondance nouvelle par rapport à `a0e4699`. Puis la suite complète.

- [ ] **Step 3: Commit**

```bash
git add docs/ plugin_info/info.json
git commit -m "v0.16.0 : documentation et changelog (soleil direct, prêt, période grise, rendement)"
```
