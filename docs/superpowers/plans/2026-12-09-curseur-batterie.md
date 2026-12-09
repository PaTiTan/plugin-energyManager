# Curseur de charge de la batterie — plan d'implémentation

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal :** un curseur à 3 niveaux (faible / moyenne / à fond) limite la charge de la batterie ; le plugin ne le monte que si la réserve de nuit ne serait pas atteinte à 19 h, d'après la prévision Solcast pessimiste et l'énergie apprise du ballon.

**Architecture :** le moteur pur gagne `ecsNeed()` / `ecsLearnedNeed()` (besoin du ballon), `projectEvening()` (SOC prévu au soir pour un niveau) et `chargeLevel()` (niveau effectif, avec stabilité), branchés dans la section 3 (limite de charge). Le plugin Jeedom mesure l'énergie de chaque chauffe du ballon, mémorise les échantillons, expose le choix de l'utilisateur et le niveau effectif en commandes ; le widget affiche un curseur vertical à 3 crans.

**Tech Stack :** PHP 8.2 (Jeedom 4.6), JavaScript du widget. Tests : `php tests/engine_test.php`, `php tests/preview_test.php`, `php tests/charge_test.php`, `node tests/widget_check.js`.

**Spec :** `docs/superpowers/specs/2026-12-09-curseur-batterie-design.md`

## Global Constraints

- Niveaux : `low` = 1 000 W, `medium` = 2 500 W, `high` = `charge_max` (3 680 W) ; les deux premiers réglables (`charge_low`, `charge_medium`).
- Choix de l'utilisateur par défaut : `high`. Niveau effectif = max(choix, niveau automatique) ; jamais sous le choix.
- Niveau nécessaire = le plus faible dont le SOC prévu à l'heure du soir ≥ réserve de nuit + **5** points ; aucun → `high` ; pas de prévision horaire → `high`.
- Montée immédiate ; redescente du niveau automatique après **1 800 s** pendant lesquelles un niveau inférieur suffit sans interruption.
- Inchangé : priorité Tesla (0 W pendant la charge), cible 95/100 % (0 W), tampon surplus critique (`charge_max`), part du ballon.
- Ballon : 10 derniers échantillons, médiane, au moins 3 valides (≥ 0,3 kWh ; écart ≥ 5 °C quand les températures sont connues) ; sinon calcul actuel `litres × 1,163 × (nominale − eau) / 1000`.
- Texte, pas de JSON, pour ce qui est enregistré dans la configuration Jeedom.
- Tout en français ; version 0.14.0.

## Review Focus

- Prévision Solcast présente mais heures futures toutes à 0 (soir, nuit) : le calcul ne plante pas et rend un niveau (test K12, Task 2).
- Choix de l'utilisateur absent ou invalide dans la configuration : traité comme `high` (test K13, Task 2).
- Une chauffe du ballon coupée par un délestage puis reprise : l'énergie s'additionne sur la journée (test E5, Task 1 ; cumul côté Jeedom, Task 3).
- Changement de jour pendant une chauffe : l'énergie du jour repart de zéro, l'ancienne n'est pas comptée deux fois (Task 3, étape 4).
- Raison contenant « < » affichée dans le widget sans casser l'encadré (test W5, Task 4).

---

### Task 1 : besoin du ballon (moteur)

**Files :**
- Modify : `core/class/energyManagerEngine.class.php` (section 2 l. 200-208 ; `ecsForecastPlan()` l. 648)
- Create : `tests/charge_test.php` (harnais `check()`, `base()`, `rad()`, `ecs()` recopiés de `engine_test.php`)

**Interfaces :**
- Produces :
  - `public static function ecsNeed(array $e, array $cfg): float` — `$e['need_kwh']` s'il est numérique (borné à ≥ 0), sinon `ecs_liters × 1.163 × (ecs_nominal − (water_temp ?? 20)) / 1000` borné à ≥ 0.
  - `public static function ecsLearnedNeed(array $samples, $waterNow, $energyToday): ?float` — `$samples` = liste de `array('kwh' => float, 't0' => ?float, 't1' => ?float)`.
  - `public static function ecsSamplesParse(string $text): array` et `public static function ecsSamplesAdd(string $text, float $kwh, ?float $t0, ?float $t1): string` — format `kwh|t0|t1` séparés par `;`, champ vide si inconnu, 10 derniers gardés.

- [ ] **Step 1 : tests.**

```php
$s5 = array(array('kwh' => 3.0, 't0' => 45, 't1' => 60), array('kwh' => 4.0, 't0' => 40, 't1' => 60), array('kwh' => 2.8, 't0' => 46, 't1' => 60));
check('E1 moins de 3 échantillons : rien', energyManagerEngine::ecsLearnedNeed(array_slice($s5, 0, 2), 50, 0) === null);
// kWh/°C : 0,2 ; 0,2 ; 0,2 => médiane 0,2 ; coupure médiane 60 °C ; eau à 50 °C => 2 kWh
check('E2 avec sonde : 0,2 kWh/°C x 10 °C', abs(energyManagerEngine::ecsLearnedNeed($s5, 50, 0) - 2.0) < 0.01);
check('E3 sans sonde : médiane 3 kWh - 1 kWh déjà fournis', abs(energyManagerEngine::ecsLearnedNeed($s5, null, 1.0) - 2.0) < 0.01);
$bad = array_merge($s5, array(array('kwh' => 0.1, 't0' => 50, 't1' => 60), array('kwh' => 2.0, 't0' => 58, 't1' => 60)));
check('E4 échantillons trop petits ignorés', abs(energyManagerEngine::ecsLearnedNeed($bad, 50, 0) - 2.0) < 0.01);
$txt = '';
for ($i = 0; $i < 12; $i++) { $txt = energyManagerEngine::ecsSamplesAdd($txt, 3.0 + $i, 45, 60); }
$p = energyManagerEngine::ecsSamplesParse($txt);
check('E5 10 derniers gardés, dans l\'ordre', count($p) === 10 && $p[0]['kwh'] == 5.0 && $p[9]['kwh'] == 14.0);
check('E5b températures inconnues conservées', energyManagerEngine::ecsSamplesParse(energyManagerEngine::ecsSamplesAdd('', 3.2, null, null))[0]['t0'] === null);
check('E6 besoin appris utilisé', energyManagerEngine::ecsNeed(array_merge(ecs(), array('need_kwh' => 1.5)), energyManagerEngine::DEFAULTS) == 1.5);
check('E6b sinon calcul physique', abs(energyManagerEngine::ecsNeed(ecs(array('water_temp' => 45)), energyManagerEngine::DEFAULTS) - 3.489) < 0.01);
$plan = energyManagerEngine::ecsForecastPlan(array_merge(ecs(), array('need_kwh' => 1.5)), energyManagerEngine::DEFAULTS, base(array('forecast_hourly' => array_fill(0, 24, 1.0))));
check('E7 plan Solcast du ballon sur le besoin appris', abs($plan['need_kwh'] - 1.5) < 0.01);
```

- [ ] **Step 2 : lancer.** `php tests/charge_test.php` → erreur « Call to undefined method energyManagerEngine::ecsLearnedNeed ».
- [ ] **Step 3 : implémenter** les quatre fonctions ; remplacer le calcul physique de la section 2 (`$ecsKwh`) et de `ecsForecastPlan()` par `self::ecsNeed($e, $cfg)`.
- [ ] **Step 4 : relancer.** `php tests/charge_test.php | tail -1 && php tests/engine_test.php | tail -1 && php tests/preview_test.php | tail -1` → trois fois `Tous les tests passent.`
- [ ] **Step 5 : commit.** `git add tests/charge_test.php core/class/energyManagerEngine.class.php && git commit -m "Moteur : besoin du ballon appris (ecsNeed, ecsLearnedNeed)"`

---

### Task 2 : niveau de charge (moteur)

**Files :**
- Modify : `core/class/energyManagerEngine.class.php` (`DEFAULTS`, mémoire l. 91, section 3 l. 216-236, info finale)
- Modify : `core/class/energyManagerPreview.class.php` (`MEM_KEEP`)
- Test : `tests/charge_test.php`, `tests/preview_test.php` (P5c)

**Interfaces :**
- Consumes : `ecsNeed()` (Task 1).
- Produces :
  - `DEFAULTS` : `'charge_low' => 1000`, `'charge_medium' => 2500`, `'charge_choice' => 'high'`, `'charge_margin' => 5`, `'charge_down_delay' => 1800`.
  - `public static function projectEvening(array $s, array $cfg, array $equips, float $levelW): ?float` — SOC prévu à `evening` ; `null` sans prévision horaire.
  - `public static function chargeLevel(array $s, array $cfg, array $equips, array $mem): array` → `array('choice' => string, 'auto' => string, 'level' => string, 'watts' => float, 'why' => string, 'mem' => array('charge_auto' => string, 'charge_down_since' => int))`.
  - `$out['info']['charge_level']` = le résultat de `chargeLevel()` sans `mem` ; mémoire du moteur : `charge_auto` (défaut `'low'`), `charge_down_since` (défaut 0).
  - `MEM_KEEP` de l'aperçu complété de `'charge_auto'`, `'charge_down_since'`.

- [ ] **Step 1 : tests** (heures en kWh, scénario pessimiste = J+0 par défaut).

```php
$morning = array_fill(0, 24, 0.0); foreach (array(9, 10, 11, 12) as $h) { $morning[$h] = 4.0; } foreach (array(13, 14, 15, 16, 17, 18) as $h) { $morning[$h] = 0.3; }
$sunny = array_fill(0, 24, 0.0); for ($h = 9; $h <= 18; $h++) { $sunny[$h] = 4.0; }
$st = function ($over) { return base(array_merge(array('minute' => 540, 'soc' => 30, 'charge_limit' => 3680, 'forecast_kwh' => 10, 'forecast_low_kwh' => 10, 'cfg' => array('night_reserve' => 50, 'charge_choice' => 'low')), $over)); };
// faible : 51,25 % < 55 ; moyenne : 88,75 % => moyenne
$r = energyManagerEngine::decide($st(array('forecast_hourly' => $morning)));
check('K1 soleil le matin : monte à moyenne', $r['info']['charge_level']['level'] === 'medium' && find_action($r, 'charge_limit')['value'] == 2500);
check('K1b raison chiffrée', strpos($r['info']['charge_level']['why'], '51 %') !== false && strpos($r['info']['charge_level']['why'], '55 %') !== false);
$r = energyManagerEngine::decide($st(array('forecast_hourly' => $sunny)));
check('K2 choix suffisant gardé', $r['info']['charge_level']['level'] === 'low' && find_action($r, 'charge_limit')['value'] == 1000);
$r = energyManagerEngine::decide($st(array('forecast_hourly' => $sunny, 'cfg' => array('night_reserve' => 50, 'charge_choice' => 'high'))));
check('K3 jamais sous le choix', $r['info']['charge_level']['level'] === 'high' && find_action($r, 'charge_limit') === null);
$r = energyManagerEngine::decide($st(array('forecast_hourly' => null)));
check('K4 sans prévision : à fond', $r['info']['charge_level']['level'] === 'high' && strpos($r['info']['charge_level']['why'], 'pas de prévision') !== false);
$r = energyManagerEngine::decide($st(array('soc' => 10, 'forecast_hourly' => array_fill(0, 24, 0.2))));
check('K5 aucun niveau suffisant : à fond', $r['info']['charge_level']['level'] === 'high' && strpos($r['info']['charge_level']['why'], 'aucun niveau') !== false);
$r = energyManagerEngine::decide($st(array('forecast_hourly' => $sunny, 'mem' => array('charge_auto' => 'high'))));
check('K6 redescente retardée', $r['info']['charge_level']['level'] === 'high' && $r['mem']['charge_down_since'] == 1000000);
$r = energyManagerEngine::decide($st(array('forecast_hourly' => $sunny, 'mem' => array('charge_auto' => 'high', 'charge_down_since' => 1000000 - 1800))));
check('K6b redescente après 30 min', $r['info']['charge_level']['level'] === 'low');
$r = energyManagerEngine::decide($st(array('minute' => 1150, 'forecast_hourly' => $morning)));
check('K7 après le soir : choix de l\'utilisateur', $r['info']['charge_level']['level'] === 'low');
$r = energyManagerEngine::decide($st(array('forecast_hourly' => $morning, 'cfg' => array('night_reserve' => 50, 'charge_choice' => 'low', 'tesla_priority' => 'tesla'), 'equips' => array($teslaCharge))));
check('K8 priorité Tesla inchangée', find_action($r, 'charge_limit')['value'] == 0);
$r = energyManagerEngine::decide($st(array('soc' => 100, 'forecast_hourly' => $morning)));
check('K9 cible atteinte inchangée', find_action($r, 'charge_limit')['value'] == 0);
$r = energyManagerEngine::decide($st(array('soc' => 96, 'grid' => -600, 'charge_limit' => 0, 'forecast_hourly' => $morning, 'cfg' => array('night_reserve' => 50, 'charge_choice' => 'low', 'batt_target' => 95))));
check('K10 tampon surplus critique inchangé', find_action($r, 'charge_limit')['value'] == 3680);
$cfgK = array_merge(energyManagerEngine::DEFAULTS, array('night_reserve' => 50));
$sK = $st(array('forecast_hourly' => $morning));
check('K11 ballon servi avant la batterie', energyManagerEngine::projectEvening($sK, $cfgK, array(ecs(array('water_temp' => 45))), 1000) < energyManagerEngine::projectEvening($sK, $cfgK, array(), 1000));
$r = energyManagerEngine::decide($st(array('minute' => 1100, 'forecast_hourly' => array_fill(0, 24, 0.0))));
check('K12 heures restantes à zéro : un niveau rendu', in_array($r['info']['charge_level']['level'], array('low', 'medium', 'high'), true));
$r = energyManagerEngine::decide($st(array('forecast_hourly' => $sunny, 'cfg' => array('night_reserve' => 50, 'charge_choice' => 'n\'importe quoi'))));
check('K13 choix invalide : à fond', $r['info']['charge_level']['choice'] === 'high');
```

Dans `tests/preview_test.php`, ajouter : `check('P5d minuteries du curseur gardées', energyManagerPreview::mem(array('charge_auto' => 'high', 'charge_down_since' => 5), array(), false)['charge_auto'] === 'high');`

`$teslaCharge` (id 91, `active`, 3 000 W) et `find_action()` sont recopiés de `engine_test.php`.

- [ ] **Step 2 : lancer.** `php tests/charge_test.php | grep FAIL` → les tests K en échec (« Undefined array key "charge_level" »), P5d en échec.
- [ ] **Step 3 : implémenter.**
  - `projectEvening()` : de `minute` à `evening`, heure par heure au prorata ; soleil = prévision horaire × (J+0 nuages / J+0, borné à [0 ; 1], 1 si inconnu) ; net = soleil − talon ; chaque ballon `ecs`, `mode` `auto`, ni `force_edf` ni terminé (`done_today` et eau ≥ `min_temp`), prend d'abord min(net positif, `power_theo` × durée, besoin restant `ecsNeed()`) ; batterie = min(net, niveau × durée) si net > 0, sinon net ; SOC borné à `batt_target` à chaque pas.
  - `chargeLevel()` : choix invalide → `high` ; après `evening` ou SOC ≥ `batt_target` → niveau nécessaire `low` ; sans prévision → `high` ; sinon le premier de `low`, `medium`, `high` tel que `projectEvening() ≥ night_reserve + charge_margin`, sinon `high`. Stabilité sur `charge_auto` : plus haut → immédiat et `charge_down_since = 0` ; plus bas → `charge_down_since` démarre (si 0), application seulement après `charge_down_delay`. Niveau = max(choix, `charge_auto`). Raisons : « faible (1000 W) : choix de l'utilisateur » ; « auto ↑ moyenne : faible insuffisante, 51 % prévus à 19h < 55 % » ; « pas de prévision : à fond par sécurité » ; « aucun niveau n'atteint 55 % à 19h : à fond ».
  - Section 3 : le cas « charge libre » utilise `watts` et `why` ; les autres branches sont inchangées. `info['charge_level']` posé dans la synthèse finale, et aussi sur les sorties de sécurité (avec `why` = décision de sécurité).
- [ ] **Step 4 : relancer.** `php tests/charge_test.php | tail -1 && php tests/engine_test.php | tail -1 && php tests/preview_test.php | tail -1` → trois fois `Tous les tests passent.` (les tests existants qui attendent 3 680 W en charge libre restent verts : choix par défaut `high`).
- [ ] **Step 5 : commit.** `git commit -am "Moteur : niveau de charge de la batterie (projection au soir, jamais sous le choix)"`

---

### Task 3 : Jeedom — commandes, configuration, apprentissage du ballon

**Files :**
- Modify : `core/class/energyManager.class.php` (`engineConfig()`, `runCycle()`, `buildEquips()` partie ballon, `ecsThermostatWatch()`, `mirror()`, `postSave()`, `toHtml()`, `execute()`)
- Modify : `plugin_info/configuration.php` (après `charge_max`)

**Interfaces :**
- Consumes : `ecsLearnedNeed()`, `ecsSamplesParse()`, `ecsSamplesAdd()` (Task 1) ; `info['charge_level']` (Task 2).
- Produces : commandes du Gestionnaire `charge_level` (info texte : choix), `charge_level_eff` (info texte : niveau effectif), `charge_level_why` (info texte), actions `charge_low`, `charge_medium`, `charge_high` ; dans `toHtml()` les `#…_id#` / `#…_val#` de ces commandes ; configuration `charge_choice`, `charge_low`, `charge_medium`, `ecs_samples_<id>`.

- [ ] **Step 1 : configuration.** `engineConfig()` ajoute `charge_low` (1000), `charge_medium` (2500), `charge_choice` (`high`). `configuration.php` : deux champs « Charge batterie faible » et « moyenne » (W) sous « Charge batterie maximale ».
- [ ] **Step 2 : commandes.** `postSave()` du Gestionnaire crée les 3 infos et les 3 actions. `execute()` : `charge_low|medium|high` → `config::save('charge_choice', …)` puis `checkAndUpdateCmd('charge_level', …)`. `mirror()` recopie `charge_level` (configuration), `charge_level_eff` et `charge_level_why` (moteur). `toHtml()` ajoute les 6 commandes à sa liste.
- [ ] **Step 3 : besoin appris dans `buildEquips()`** : pour un ballon, `need_kwh` = `ecsLearnedNeed(ecsSamplesParse(cfg('ecs_samples_<id>')), water_temp, énergie du jour)` (null tant qu'il n'y a pas 3 échantillons).
- [ ] **Step 4 : mesure de l'énergie.** Nouvelle `private static function ecsEnergyWatch(array $_equips, $_now)`, appelée à chaque cycle juste après `learnNight()` sur `all_equips` (indépendante du pilotage) : cache `energyManager::ecs_energy::<id>` = `{"d": "Ymd", "kwh": float, "t0": ?float, "t": int}` ; changement de jour → remise à zéro ; si puissance > seuil de consommation nulle : `kwh += puissance × min(durée depuis t, 120 s) / 3 600 000`, et `t0` = température de l'eau à la première chauffe du jour ; `t` = maintenant.
- [ ] **Step 5 : échantillon** dans `ecsThermostatWatch()`, au moment où `ecs_done` est posé : `config::save('ecs_samples_<id>', ecsSamplesAdd(…, kwh du jour, t0, eau maintenant))` et une ligne Info « Ballon : chauffe complète, X kWh de Y à Z °C ».
- [ ] **Step 6 : vérifier.** `php -l core/class/energyManager.class.php && php -l plugin_info/configuration.php && php tests/charge_test.php | tail -1 && php tests/engine_test.php | tail -1 && php tests/preview_test.php | tail -1` → `No syntax errors` deux fois, puis trois fois `Tous les tests passent.`
- [ ] **Step 7 : commit.** `git commit -am "Jeedom : choix du niveau de charge, recopie du niveau effectif, énergie des chauffes du ballon"`

---

### Task 4 : curseur dans le widget

**Files :**
- Modify : `core/template/dashboard/energyManager.html`, `core/template/mobile/energyManager.html` (identiques)
- Modify : `tests/widget_check.js`

**Interfaces :**
- Consumes : `#charge_level_id#`, `#charge_level_val#`, `#charge_level_eff_id#`, `#charge_level_eff_val#`, `#charge_level_why_id#`, `#charge_level_why_val#`, `#charge_low_id#`, `#charge_medium_id#`, `#charge_high_id#` (Task 3).

- [ ] **Step 1 : tests** dans `widget_check.js`, pour chaque version (`run()` existant) :
  - W1 : le HTML ne contient plus « 16 kWh ».
  - W2 : choix `low`, effectif `low` → l'élément `chg-low-u1` a la classe `sel` et `eff`, aucun texte « auto ».
  - W3 : choix `low`, effectif `high` → `chg-low-u1` a `sel`, `chg-high-u1` a `eff`, l'élément `chga-u1` contient « auto ↑ ».
  - W4 : la ligne `chw-u1` affiche « Charge batterie : » + la raison.
  - W5 : raison « faible insuffisante : 51 % < 55 % » → `chw-u1.textContent` la contient telle quelle (texte, pas HTML).
- [ ] **Step 2 : lancer.** `node tests/widget_check.js` → échecs W1 à W5.
- [ ] **Step 3 : templates.** Encadré batterie : « 🔋 BATTERIE », valeur décalée vers la gauche ; à droite, 3 crans SVG empilés (`chg-high` en haut, `chg-medium`, `chg-low`), classe `sel` sur le choix, `eff` sur le niveau effectif, texte `chga` « auto ↑ » quand effectif > choix, infobulle = raison ; clic sur un cran → `jeedom.cmd.execute` de l'action correspondante. Ligne `<div class="dec" id="chw-#uid#">` sous la décision. `bind` des 3 infos.
- [ ] **Step 4 : relancer.** `node tests/widget_check.js` → `widget OK`.
- [ ] **Step 5 : commit.** `git commit -am "Widget : curseur de charge batterie à 3 crans"`

---

### Task 5 : documentation et version 0.14.0

**Files :** `plugin_info/info.json`, `docs/fr_FR/changelog.md`, `docs/fr_FR/index.md`, `docs/CONCEPTION.md`

- [ ] **Step 1 : rédiger.** Changelog 0.14.0 (curseur, jamais sous le choix, projection pessimiste au soir, sans prévision à fond, redescente après 30 min, énergie apprise du ballon et où elle sert, « 16 kWh » retiré). `index.md` : section « Curseur de charge de la batterie ». `CONCEPTION.md` : principe 12, architecture (`tests/charge_test.php`), feuille de route (livré v0.14 ; clims ensuite).
- [ ] **Step 2 : vérifier.** `php tests/engine_test.php | tail -1 && php tests/preview_test.php | tail -1 && php tests/charge_test.php | tail -1 && node tests/widget_check.js | tail -1 && grep '"version"' plugin_info/info.json` → trois fois `Tous les tests passent.`, `widget OK`, `"version": "0.14.0"`.
- [ ] **Step 3 : commit.** `git commit -am "v0.14.0 : curseur de charge de la batterie (documentation)"`
