# Aperçu « si piloté » en direct — plan d'implémentation

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal :** afficher dans la case de chaque équipement non réellement commandé ce que le plugin ferait s'il avait la main, avec ses raisons et ses valeurs, mis à jour à chaque cycle du démon.

**Architecture :** le moteur pur renvoie un avis par équipement (`info['equips']`). Une nouvelle classe pure `energyManagerPreview` décide quelles passes fantômes calculer (base = verts ; une par équipement rouge = verts + lui), prépare leur état et leur mémoire filtrée, et met en forme les textes. `energyManager.class.php` exécute ces passes après la vraie décision, sans jamais rien appliquer, recopie les textes dans les nouvelles commandes info `preview` (équipements) et `preview_limits` (Gestionnaire), et journalise les changements d'avis. Le widget affiche l'encadré.

**Tech Stack :** PHP 8.2 (Jeedom 4.6), JavaScript du widget (dashboard et mobile). Tests : `php tests/engine_test.php`, `php tests/preview_test.php`, `node tests/widget_check.js`.

**Spec :** `docs/superpowers/specs/2026-12-09-apercu-pilotage-design.md`

## Global Constraints

- L'aperçu n'envoie **jamais** rien : pas d'`applyAction`, `sendSlider`, `syncTesla*`, `ecsAsk`, `ecsThermostatWatch`, `handleAlerts` ou `sendAlert` dans une passe fantôme.
- La mémoire réelle (`energyManager::mem`) et les caches réels (`ecs_done`, `ecs_edf`, `tesla_plug_handled`, `last_order`…) ne sont jamais écrits par l'aperçu.
- Une case montre l'aperçu ssi l'interrupteur général est rouge **ou** la simulation est active **ou** son voyant est rouge.
- Passe de base : équipements verts seulement ; une passe par équipement rouge : verts + lui seul.
- Mémoire d'aperçu : uniquement `inj_since`, `imp_since`, `inj_any_since`, `tesla_prev_w`, `tesla_off_since`, `ecs_edf` ; `hoy_hidden` repris de la mémoire réelle si l'interrupteur est vert **et** la simulation coupée, sinon 0.
- Mots de tête : ALLUMERAIT, COUPERAIT, ATTENDRAIT, RESTERAIT ALLUMÉ, RESTERAIT ÉTEINT, TESLA, — ; format `MOT — raison`.
- Le widget ne lit que des commandes **info**.
- Tout en français. Version 0.13.0.

## Review Focus

- Une raison contenant `<`, `≥` ou une apostrophe (« surplus 300 W < 700 W », « l'utilisateur ») s'affiche telle quelle sans casser la case : échappement obligatoire (Task 4, `widget_check.js`).
- Données périmées alors que l'interrupteur est rouge : chaque case dit « — Sécurité : … », sans exception PHP et sans ordre (Task 1, test 40h).
- Tesla rouge sur « Non actif » et débranchée : l'aperçu dit « débranchée », jamais « passerait en Solaire » (Task 2, test P6).
- Retour au pilotage complet (tout vert, simulation coupée) : aucune passe, commandes vidées, mémoires d'aperçu supprimées (Task 2, test P1 ; Task 3, étape de nettoyage).
- Deux cycles de suite dans la même situation donnent le même avis, sans basculer vers « stabilisation » (Task 2, test P5).

---

### Task 1 : avis par équipement dans le moteur

**Files :**
- Modify : `core/class/energyManagerEngine.class.php` (`decide()` : sorties anticipées l. 97-118, consommateurs l. 238-340, synthèse l. 481-518)
- Test : `tests/engine_test.php` (nouvelle section « 40. Avis par équipement », avant la section des plages)

**Interfaces :**
- Produces : `$out['info']['equips']` présent dans **tous** les retours de `decide()`, indexé par `$e['id']` : `array('verdict' => 'on'|'off'|'wait'|'keep_on'|'keep_off'|'tesla'|'none', 'text' => string)`. Le texte ne contient pas le nom de l'équipement.

- [ ] **Step 1 : écrire les tests** (section 40). Tesla réutilisées : `$teslaSolaire` (l. 183), et :

```php
$teslaPlug = array('id' => 90, 'type' => 'tesla', 'name' => 'Tesla', 'mode' => 'auto', 'active' => false, 'plugged' => true, 'plug_handled' => false,
	'tesla_mode' => 'Stand-By', 'power_real' => 0, 'power_theo' => 7000, 'priority' => 1);
$v = function ($r, $id) { return isset($r['info']['equips'][$id]) ? $r['info']['equips'][$id] : array('verdict' => '?', 'text' => ''); };
// 40a. surplus suffisant : on
$r = energyManagerEngine::decide(base(array('grid' => -1450, 'equips' => array(rad(1)))));
check('avis : allumerait', $v($r, 1)['verdict'] === 'on' && strpos($v($r, 1)['text'], 'surplus 1450 W ≥ 700 W') !== false);
// 40b. surplus insuffisant : wait, sans le nom
$r = energyManagerEngine::decide(base(array('grid' => -300, 'equips' => array(rad(1)))));
check('avis : attendrait', $v($r, 1)['verdict'] === 'wait' && strpos($v($r, 1)['text'], 'surplus 300 W < 700 W') !== false && strpos($v($r, 1)['text'], 'Radiateur 1') === false);
// 40c. stabilisation
$r = energyManagerEngine::decide(base(array('grid' => -1450, 'equips' => array(rad(1)), 'mem' => array('last_start' => 1000000 - 10))));
check('avis : stabilisation', $v($r, 1)['verdict'] === 'wait' && strpos($v($r, 1)['text'], 'stabilisation') !== false);
// 40d. un démarrage par cycle : le second attend le prochain cycle
$r = energyManagerEngine::decide(base(array('grid' => -3000, 'equips' => array(rad(1), rad(2)))));
check('avis : second démarrage au prochain cycle', $v($r, 1)['verdict'] === 'on' && $v($r, 2)['verdict'] === 'wait' && strpos($v($r, 2)['text'], 'prochain cycle') !== false);
// 40e. délestage
$r = energyManagerEngine::decide(base(array('grid' => 400, 'equips' => array(rad(1, array('is_on' => true, 'power_real' => 1000))), 'mem' => array('imp_since' => 1000000 - 60))));
check('avis : couperait (délestage)', $v($r, 1)['verdict'] === 'off' && strpos($v($r, 1)['text'], 'délestage') !== false);
// 40f. pièce chaude : keep_off avec la raison
$r = energyManagerEngine::decide(base(array('grid' => -1450, 'equips' => array(rad(1, array('temp' => 23))))));
check('avis : resterait éteint', $v($r, 1)['verdict'] === 'keep_off' && strpos($v($r, 1)['text'], '23 °C ≥ 22 °C') !== false);
// 40g. allumé et encore utile : keep_on
$r = energyManagerEngine::decide(base(array('grid' => 0, 'equips' => array(rad(1, array('is_on' => true, 'power_real' => 1000))))));
check('avis : resterait allumé', $v($r, 1)['verdict'] === 'keep_on' && strpos($v($r, 1)['text'], 'pièce à 18') !== false);
// 40h. données périmées : none pour chaque équipement
$r = energyManagerEngine::decide(base(array('stale' => array('grid'), 'equips' => array(rad(1), ecs()))));
check('avis : sécurité', $v($r, 1)['verdict'] === 'none' && $v($r, 50)['verdict'] === 'none' && strpos($v($r, 1)['text'], 'obsolètes') !== false);
// 40i. Tesla branchée en Stand-By : passerait en Solaire
$r = energyManagerEngine::decide(base(array('equips' => array($teslaPlug))));
check('avis Tesla : passerait en Solaire', $v($r, 90)['verdict'] === 'tesla' && strpos($v($r, 90)['text'], 'Solaire') !== false);
// 40j. Tesla en charge : onduleur à 0 W
$r = energyManagerEngine::decide(base(array('equips' => array($teslaCharge))));
check('avis Tesla : onduleur à 0 W', strpos($v($r, 91)['text'], 'onduleur') !== false);
// 40k. Tesla prioritaire qui monte : le radiateur attend, la Tesla le dit
$r = energyManagerEngine::decide(base(array('grid' => -1200, 'cfg' => array('tesla_priority' => 'tesla'), 'equips' => array($teslaSolaire, rad(1)), 'mem' => array('inj_any_since' => 1000000 - 30))));
check('avis : radiateur retenu par la Tesla', $v($r, 1)['verdict'] === 'wait' && strpos($v($r, 1)['text'], 'priorité Tesla') !== false);
check('avis Tesla : retient les autres', strpos($v($r, 90)['text'], 'attendent') !== false);
// 40l. Tesla débranchée
$r = energyManagerEngine::decide(base(array('equips' => array(array_merge($teslaPlug, array('plugged' => false))))));
check('avis Tesla : débranchée', strpos($v($r, 90)['text'], 'débranchée') !== false && find_action($r, 'tesla_mode') === null);
// 40m. clim réservée
$r = energyManagerEngine::decide(base(array('equips' => array(array('id' => 70, 'type' => 'clim', 'name' => 'Clim', 'mode' => 'auto', 'is_on' => false, 'power_real' => 0, 'power_theo' => 2000, 'priority' => 2)))));
check('avis : clim pas encore pilotée', $v($r, 70)['verdict'] === 'none');
```

Ajouter aussi, dans le test 37a existant (ballon qui attend le soleil prévu) : `check('avis : ballon attend le soleil', $v($r, 50)['verdict'] === 'keep_off' && strpos($v($r, 50)['text'], 'soleil') !== false);` (déclarer `$v` avant la section 37).

- [ ] **Step 2 : lancer les tests.** Run : `php tests/engine_test.php | grep FAIL`. Expected : les nouveaux tests en `[FAIL]` (ou « Undefined array key »).

- [ ] **Step 3 : implémenter dans `decide()`.**
  - Sorties anticipées (sécurité) : remplir `info['equips']` avec `none` et le texte de `decision` pour chaque `$s['equips']`.
  - Tableau `$avis` rempli au fil de l'eau : à chaque `$out['actions'][] = equip on/off` → `on`/`off` avec la `reason` ; à chaque `$waiting[] = …` → `wait` avec la même phrase **sans** le préfixe `nom . ' attend '` ni le `': '` qui suit parfois (les deux formes existent : « X attend que la Tesla… », « X attend : surplus… ») ; le texte global `$waiting` reste inchangé. Une action ultérieure écrase un avis antérieur (ex. coupé par la réserve de nuit).
  - Après la section 4 : pour chaque candidat sans avis → `keep_on` (allumé) ou `keep_off` (éteint) avec `_why`.
  - Clim → `none`, texte « climatisation : pas encore pilotée ».
  - Tesla, après la section 5b : `tesla`. Texte = raison de l'action `tesla_mode` (« passerait en Solaire : voiture branchée ») si elle existe ; sinon une phrase composée de : « Non actif : rien n'est fait » (mode off) | « débranchée » (`plugged === false`) | « teslasmartcharge en <tesla_mode> » (non active) | « teslasmartcharge régule seul (priorité voiture|batterie) » (active), suivie des compléments vrais parmi « en charge <W> W : onduleur Victron à 0 W », « batterie à 0 W de charge (priorité Tesla) », « les autres consommateurs attendent qu'elle monte ».

- [ ] **Step 4 : relancer.** Run : `php -l core/class/energyManagerEngine.class.php && php tests/engine_test.php | tail -1`. Expected : `No syntax errors` puis `Tous les tests passent.`

- [ ] **Step 5 : commit.** `git commit -am "Moteur : avis par équipement (info equips)"`

---

### Task 2 : classe pure `energyManagerPreview`

**Files :**
- Create : `core/class/energyManagerPreview.class.php`
- Create : `tests/preview_test.php` (même harnais `check()` que `engine_test.php`, inclut les deux classes)

**Interfaces :**
- Consumes : `energyManagerEngine::decide()` et `info['equips']` (Task 1).
- Produces :
  - `const LABELS = array('on' => 'ALLUMERAIT', 'off' => 'COUPERAIT', 'wait' => 'ATTENDRAIT', 'keep_on' => 'RESTERAIT ALLUMÉ', 'keep_off' => 'RESTERAIT ÉTEINT', 'tesla' => 'TESLA', 'none' => '—')`
  - `const MEM_KEEP = array('inj_since', 'imp_since', 'inj_any_since', 'tesla_prev_w', 'tesla_off_since', 'ecs_edf')`
  - `passes(array $allEquips, bool $active, bool $simulation): array` → liste ordonnée (base d'abord) de `array('key' => 'base'|'eq<id>', 'equips' => array, 'show' => int[], 'limits' => bool)`. Base présente ssi `!$active || $simulation` : `equips` = verts, `show` = ids verts, `limits` = true. Une passe par rouge : `equips` = verts + `prepare(rouge)`, `show` = [id], `limits` = false. Vide si tout est réellement piloté.
  - `prepare(array $e): array` → Tesla avec `mode === 'off'` ou `tesla_mode === 'Non actif'` : `mode = 'auto'`, `tesla_mode = 'Stand-By'`, `active = false`, `plug_handled = false` ; autres équipements inchangés.
  - `mem(array $previewMem, array $realMem, bool $realActs): array` → clés de `MEM_KEEP` présentes dans `$previewMem`, plus `hoy_hidden` = `$realActs ? (float) ($realMem['hoy_hidden'] ?? 0) : 0.0`.
  - `line(array $avis): string` → `LABELS[verdict] . ' — ' . text` ; `''` si `text` est vide.
  - `limits(array $actions, string $teslaTxt): string` → éléments `Hoymiles → <v> W (<reason>)` / `Hoymiles inchangé`, `charge → <v> W (<reason>)` / `charge inchangée`, `onduleur → <v> W (<reason>)` / `onduleur inchangé`, joints par ` · `, puis ` · ` . `$teslaTxt` s'il n'est pas vide.

- [ ] **Step 1 : écrire les tests** (`rad()` et `base()` recopiés de `engine_test.php`) :

```php
$g1 = rad(1, array('piloted' => true)); $g2 = rad(2, array('piloted' => true)); $r3 = rad(3, array('piloted' => false));
// P1. pilotage complet : aucune passe
check('P1 tout piloté : aucune passe', energyManagerPreview::passes(array($g1, $g2), true, false) === array());
// P2. interrupteur rouge, un rouge : base (verts) + passe du rouge (verts + lui)
$p = energyManagerPreview::passes(array($g1, $g2, $r3), false, false);
check('P2 base = verts', $p[0]['key'] === 'base' && $p[0]['show'] === array(1, 2) && $p[0]['limits'] === true && count($p[0]['equips']) === 2);
check('P2 passe du rouge = verts + lui', $p[1]['key'] === 'eq3' && $p[1]['show'] === array(3) && count($p[1]['equips']) === 3 && $p[1]['limits'] === false);
// P3. interrupteur vert sans simulation : seulement la passe du rouge ; P3b deux rouges : chacun sans l'autre
$p = energyManagerPreview::passes(array($g1, $r3), true, false);
check('P3 pas de base quand le pilotage agit', count($p) === 1 && $p[0]['key'] === 'eq3');
$p = energyManagerPreview::passes(array($g1, $r3, rad(4, array('piloted' => false))), true, false);
check('P3b les autres rouges ne comptent pas', count($p[0]['equips']) === 2 && count($p[1]['equips']) === 2);
// P4. simulation, tout vert : base seule ; aucun équipement, interrupteur rouge : base vide avec limites
check('P4 simulation : base', count(energyManagerPreview::passes(array($g1), true, true)) === 1);
$p = energyManagerPreview::passes(array(), false, false);
check('P4b aucun équipement : base vide', count($p) === 1 && $p[0]['equips'] === array() && $p[0]['limits'] === true);
// P5. anti-clignotement : même situation au cycle suivant, toujours « on »
$m = energyManagerPreview::mem(array(), array(), false);
$r = energyManagerEngine::decide(base(array('grid' => -1450, 'equips' => array($g1), 'mem' => $m)));
$m2 = energyManagerPreview::mem($r['mem'], array(), false);
$r2 = energyManagerEngine::decide(base(array('now' => 1000010, 'grid' => -1450, 'equips' => array($g1), 'mem' => $m2)));
check('P5 mémoire filtrée', !isset($m2['last_start']) && !isset($m2['last_hoy_write']));
check('P5 pas de stabilisation fantôme', $r2['info']['equips'][1]['verdict'] === 'on');
check('P5b hoy_hidden réel seulement si le pilotage agit', energyManagerPreview::mem(array(), array('hoy_hidden' => 800), true)['hoy_hidden'] == 800
	&& energyManagerPreview::mem(array('hoy_hidden' => 800), array('hoy_hidden' => 800), false)['hoy_hidden'] == 0);
// P6. Tesla rouge « Non actif »
$tNa = array('id' => 90, 'type' => 'tesla', 'name' => 'Tesla', 'mode' => 'off', 'active' => false, 'plugged' => true, 'plug_handled' => true,
	'tesla_mode' => 'Non actif', 'power_real' => 0, 'power_theo' => 7000, 'priority' => 1, 'piloted' => false);
$t = energyManagerPreview::prepare($tNa);
check('P6 Non actif vue comme Stand-By', $t['mode'] === 'auto' && $t['tesla_mode'] === 'Stand-By' && $t['active'] === false && $t['plug_handled'] === false);
check('P6 radiateur inchangé', energyManagerPreview::prepare($g1) === $g1);
$p = energyManagerPreview::passes(array($tNa), true, false);
$r = energyManagerEngine::decide(base(array('equips' => $p[0]['equips'])));
check('P6 branchée : passerait en Solaire', strpos($r['info']['equips'][90]['text'], 'Solaire') !== false);
$p = energyManagerPreview::passes(array(array_merge($tNa, array('plugged' => false))), true, false);
$r = energyManagerEngine::decide(base(array('equips' => $p[0]['equips'])));
check('P6 débranchée : pas de Solaire', strpos($r['info']['equips'][90]['text'], 'débranchée') !== false && strpos($r['info']['equips'][90]['text'], 'Solaire') === false);
// P7. textes
check('P7 ligne', energyManagerPreview::line(array('verdict' => 'on', 'text' => 'surplus 1450 W ≥ 700 W')) === 'ALLUMERAIT — surplus 1450 W ≥ 700 W');
check('P7 ligne vide', energyManagerPreview::line(array('verdict' => 'none', 'text' => '')) === '');
$lt = energyManagerPreview::limits(array(array('type' => 'hoymiles', 'value' => 3200, 'reason' => 'injection 900 W'), array('type' => 'charge_limit', 'value' => 0, 'reason' => 'priorité Tesla')), 'teslasmartcharge : priorité voiture, seuil 80 %');
check('P7 limites', $lt === 'Hoymiles → 3200 W (injection 900 W) · charge → 0 W (priorité Tesla) · onduleur inchangé · teslasmartcharge : priorité voiture, seuil 80 %');
```

Ajouter `echo $fail === 0 ? PHP_EOL . 'Tous les tests passent.' . PHP_EOL : …; exit($fail ? 1 : 0);` comme `engine_test.php`.

- [ ] **Step 2 : lancer.** Run : `php tests/preview_test.php`. Expected : erreur « Class "energyManagerPreview" not found ».

- [ ] **Step 3 : écrire la classe** avec les signatures ci-dessus. Aucune dépendance Jeedom ; en-tête de licence identique à `energyManagerEngine.class.php`. « Vert » = `!empty($e['piloted'])`.

- [ ] **Step 4 : relancer.** Run : `php -l core/class/energyManagerPreview.class.php && php tests/preview_test.php | tail -1 && php tests/engine_test.php | tail -1`. Expected : `No syntax errors`, puis deux fois `Tous les tests passent.`

- [ ] **Step 5 : commit.** `git add core/class/energyManagerPreview.class.php tests/preview_test.php && git commit -m "Aperçu : classe pure des passes fantômes"`

---

### Task 3 : passes fantômes dans le démon et commandes Jeedom

**Files :**
- Modify : `core/class/energyManager.class.php` (`require_once` l. 19 ; `runCycle()` l. 308-325 et 391-397 ; nouvelle fonction après `mirror()` ; `postSave()` l. 1436-1500 ; `toHtml()` l. 1529-1558)

**Interfaces :**
- Consumes : `energyManagerPreview::passes/mem/line/limits` (Task 2), `info['equips']` (Task 1).
- Produces : commande info string `preview` (« Aperçu si piloté ») sur chaque consommateur ; `preview_limits` (« Aperçu des limites ») sur le Gestionnaire ; dans `toHtml()`, `#preview_limits_id#`, `#preview_limits_val#` (via `jsStr`), et `preview_id`, `preview` dans chaque élément de `#consumers#`.

- [ ] **Step 1 : commandes.** `require_once __DIR__ . '/energyManagerPreview.class.php';`. Dans `postSave()` : `array('preview_limits', 'Aperçu des limites')` dans la liste des infos texte du Gestionnaire ; `$this->createCmd('preview', 'Aperçu si piloté', 'info', 'string');` pour les consommateurs.

- [ ] **Step 2 : `private static function runPreview(array $state, array $realMem, $active, $simulation, $now)`.** Pour chaque passe : état = copie de `$state` avec `equips` = passe et `mem` = `energyManagerPreview::mem(cacheJson('energyManager::mem_preview::' . key), $realMem, $active && !$simulation)` ; `energyManagerEngine::decide()` ; écrire la mémoire **filtrée** du résultat dans le même cache ; garder `info['equips'][id]` pour les ids de `show`. Pour la passe `limits` : `energyManagerPreview::limits($r['actions'], $teslaTxt)`, où `$teslaTxt` = `'teslasmartcharge : priorité ' . ('voiture'|'maison') . ', seuil ' . round(battery_threshold) . ' %'` s'il y a une Tesla verte, sinon `''`. Les actions et alertes des passes sont **ignorées**.

- [ ] **Step 3 : recopie, journal, nettoyage (même fonction).**
  - Chaque équipement de `all_equips` : `checkAndUpdateCmd('preview', line ou '')` (`eqLogic::byId` absent : ignoré). Gestionnaire : `checkAndUpdateCmd('preview_limits', texte ou '')`.
  - Cache `energyManager::preview_last` (JSON id → verdict, plus `_limits` → types d'actions joints par `,`) : si le verdict change et que la ligne n'est pas vide, `log::add('energyManager', 'info', '[APERÇU] ' . nom . ' : ' . ligne)` ; même règle pour les limites (`[APERÇU] Limites : …`).
  - Cache `energyManager::preview_keys` (liste des clés de passes) : `cache::delete('energyManager::mem_preview::' . k)` pour chaque clé disparue.

- [ ] **Step 4 : appels dans `runCycle()`.** Branche « interrupteur rouge », avant `return` : `self::guard('Aperçu', function () use ($state, $simulation, $now) { self::runPreview($state, array(), false, $simulation, $now); });`. Branche normale, après la recopie des mesures : même appel avec `$result['mem']`, `true`.

- [ ] **Step 5 : `toHtml()`.** Ajouter `'preview_limits'` à la liste des commandes lues ; pour chaque consommateur, `'preview_id'` et `'preview'` (lecture de la commande `preview` seulement si elle est de type info, sinon `''`).

- [ ] **Step 6 : vérifier.** Run : `php -l core/class/energyManager.class.php && awk '/function runPreview/,/^\t}$/' core/class/energyManager.class.php | grep -c "applyAction\|sendSlider\|sendAlert\|handleAlerts\|sync\|ecsAsk\|ecsThermostatWatch\|energyManager::mem'"`. Expected : `No syntax errors`, puis `0`. Relancer les deux suites de tests.

- [ ] **Step 7 : commit.** `git commit -am "Démon : passes fantômes, commandes preview et preview_limits, journal [APERÇU]"`

---

### Task 4 : encadré « Si piloté » dans le widget

**Files :**
- Modify : `core/template/dashboard/energyManager.html`, `core/template/mobile/energyManager.html` (modifications identiques)
- Create : `tests/widget_check.js`

**Interfaces :**
- Consumes : `#preview_limits_id#`, `#preview_limits_val#`, `consumers[i].preview_id`, `consumers[i].preview` (Task 3).

- [ ] **Step 1 : écrire `tests/widget_check.js`** (Node, sans dépendance). Pour chaque template : extraire le `<script>`, remplacer `#consumers#` par `[]`, compiler avec `new Function(code)` (erreur de syntaxe = échec). Vérifications : le script contient `esc(c.preview` et `hook(c.preview_id`, `bind('#preview_limits_id#'`, et aucun `c.preview +` non échappé ; les scripts dashboard et mobile sont identiques. Sortie : `widget OK` et code 0, sinon le message et code 1.

- [ ] **Step 2 : lancer.** Run : `node tests/widget_check.js`. Expected : échec (`esc(c.preview` absent).

- [ ] **Step 3 : modifier les deux templates.**
  - `V.plim = '#preview_limits_val#'` ; `bind('#preview_limits_id#', 'plim')` ; `hook(c.preview_id, …)` met à jour `consumers[i].preview`.
  - Règle : `var real = String(V.act) !== '0' && String(V.sim) !== '1'` ; encadré si `!(real && c.piloted) && c.preview !== ''`.
  - Encadré : petit bloc sous le statut avec l'étiquette « Si piloté », le mot de tête coloré (`ALLUMERAIT` vert `#3ecf63`, `COUPERAIT` rouge `#d9534f`, `ATTENDRAIT` orange `#f5a623`, `RESTERAIT…` gris `#8fb0c4`, `TESLA` bleu `#4a90d9`), puis la raison en 11 px limitée à 3 lignes ; texte complet en `title`. Tout passe par `esc()`. Utiliser `span` (la règle `.tile b` agrandit les `<b>`).
  - `.tile.unpiloted` : remplacer `opacity:.55` par une couleur de texte atténuée (`color:#7f97a8`), pour que l'encadré reste lisible.
  - Sous le SVG : `<div class="dec" id="plim-#uid#"></div>`, affichant `Si piloté : ` + `V.plim` quand `!real` et `V.plim !== ''`, masqué sinon.

- [ ] **Step 4 : relancer.** Run : `node tests/widget_check.js`. Expected : `widget OK`.

- [ ] **Step 5 : commit.** `git commit -am "Widget : encadré Si piloté et aperçu des limites"`

---

### Task 5 : documentation et version 0.13.0

**Files :**
- Modify : `plugin_info/info.json` (`version`), `docs/fr_FR/changelog.md`, `docs/fr_FR/index.md`, `docs/fr_FR/installation.md`, `docs/CONCEPTION.md`

- [ ] **Step 1 : rédiger.**
  - Changelog `## 0.13.0` : l'aperçu « Si piloté », ses deux voyants et la règle des verts, la simulation, les limites, le journal `[APERÇU]`, et le fait qu'il ne montre que le prochain coup.
  - `index.md` : section « Aperçu si piloté » (quand il s'affiche, ce qu'il signifie, limites).
  - `installation.md` : vérification après mise à jour, dans cet ordre : interrupteur rouge, puis un voyant rouge avec le reste vert, puis simulation ; à chaque étape, aucun ordre dans le journal hors `[APERÇU]`.
  - `CONCEPTION.md` : principe 11 « Aperçu », architecture (`energyManagerPreview`, `tests/preview_test.php`, `tests/widget_check.js`), feuille de route (livré v0.13), et suppression de la phrase « pas de PHP sur le poste de développement » au profit des trois commandes de test.

- [ ] **Step 2 : vérifier.** Run : `php tests/engine_test.php | tail -1 && php tests/preview_test.php | tail -1 && node tests/widget_check.js && grep -n '"version"' plugin_info/info.json`. Expected : deux fois `Tous les tests passent.`, `widget OK`, `"version": "0.13.0"`.

- [ ] **Step 3 : commit.** `git commit -am "v0.13.0 : aperçu si piloté (documentation)"`
