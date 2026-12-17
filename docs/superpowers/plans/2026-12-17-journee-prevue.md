# Journée prévue (0.29.0) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Remplacer le graphique « Journée prévue » du widget par des barres horaires empilées par source (soleil direct, batterie, EDF), un fond de ciel, un étage batterie, un curseur à bulle et un score d'autonomie du jour.

**Architecture:** Le plugin fournit le découpage par source : heures passées mesurées (nouvelles colonnes du relevé horaire `energyManager::real`), heures à venir issues de la simulation `energyManagerPlan` ; le plan publié gagne `days[d].mix`, `days[d].rise/set` et `real.edf/bat`. Le widget (script identique pour le tableau de bord et le mobile) dessine tout en SVG ; sans les nouveaux champs il estime le découpage.

**Tech Stack:** PHP 8.2 (classes Jeedom, tests `php tests/*_test.php`), JavaScript du widget (SVG, `node tests/widget_check.js`), PHPStan niveau 6.

**Spec:** `docs/superpowers/specs/2026-12-17-journee-prevue-design.md`. Maquette de référence (couleurs, géométrie, textes) : `docs/superpowers/specs/2026-12-17-journee-prevue-maquette.svg`.

## Global Constraints

- Le plan reste la commande info `plan` (JSON, `"v": 1`) : champs ajoutés seulement, un JSON ancien doit rester lisible.
- Aucun changement du pilotage ni des décisions.
- Le widget n'exécute aucune commande d'action ; tout texte est en français ; tout texte venu des données passe par `esc()`.
- `core/template/dashboard/energyManager.html` et `core/template/mobile/energyManager.html` : scripts identiques (le test `dashboard et mobile identiques` et la CI le vérifient) ; chaque modification du script se fait dans les deux fichiers.
- Énergie du jour : compteurs configurés d'abord (`den.imp` = achat jour, `den.house` = conso jour, via `has('imp')` / `has('house')`), jamais d'intégration interne.
- Valeurs découpées estimées marquées « ≈ » ; heures prévues hachurées.
- Couleurs : soleil `#f5a623`, maison `#4ec9b0`, batterie `#3ecf63`, EDF heures creuses `#4a90d9`, EDF heures pleines `#e2574c`.
- PHP modifié avec l'outil Edit (pas de script Python : les `\'` se perdent). Fins de ligne : ne pas convertir.
- Version `0.29.0` (`plugin_info/info.json`), `docs/fr_FR/changelog.md`, guide utilisateur et `docs/CONCEPTION.md` mis à jour. Poussée sur `main` seulement après vérification complète ; pas de tag avant le retour de test de l'utilisateur.
- Vérifier avant chaque commit : `php -l` sur les fichiers PHP modifiés, `for f in tests/*_test.php; do php $f; done` (aucun `[FAIL]`), `node tests/widget_check.js`, diff des scripts de gabarits (voir `.github/workflows/tests.yml`), PHPStan (`php phpstan.phar analyse --memory-limit=1G` si le phar est présent ; sinon la CI le fait). `php` : `C:\Users\patit\AppData\Local\Microsoft\WinGet\Packages\PHP.PHP.8.2_Microsoft.Winget.Source_8wekyb3d8bbwe\php.exe`, `node` : `C:\Program Files\nodejs\node.exe`. Le shell s'ouvre dans l'ancien dossier : toujours `cd /c/Users/patit/Plugin-jeedom-energy-nouveau`.
- Identité git locale du clone (`Claude <noreply@anthropic.com>`), messages terminés par `Co-Authored-By: Claude Sonnet 5.5 <noreply@anthropic.com>`.

## Review Focus

- Plan ou relevé ancien (sans `mix`, `rise/set`, `real.edf/bat`) : le widget n'échoue pas, il estime ; testé en Task 4.
- Heure sans mesure (`real.cons[h]` nul) : pas de barre, pas d'erreur, la bulle dit « pas de mesure » ; Task 4 et 5.
- Soleil supérieur à la maison, ou batterie qui se charge pendant l'heure : barre entièrement jaune, aucune hauteur négative, la charge n'est pas comptée comme fourniture de la batterie ; Task 2 et 4.
- Latitude/longitude absentes ou jour polaire : `rise`/`set` nuls, le ciel devient un fond de nuit uni sans soleil ni lune ; Task 1 et 4.
- Compteur « conso jour » nul ou absent, « achat jour » supérieur à la conso : pas de score, ou score borné à 0 ; Task 6.

---

### Task 1: Lever et coucher du soleil

**Files:**
- Modify: `core/class/energyManagerSolar.class.php`
- Test: `tests/solar_test.php`

**Interfaces:**
- Produces: `public static function energyManagerSolar::sunTimes($lat, $lon, $ts, $tz): array` → `array('rise' => ?int, 'set' => ?int)`, minutes du jour local (0–1439) ; `$ts` = un horodatage Unix du jour voulu, `$tz` = décalage local en minutes (comme `evening()`). `null` pour les deux si `$lat`/`$lon` non numériques ou si le soleil ne franchit pas −0,833° ce jour-là.

- [ ] **Step 1: Write the failing tests** dans `tests/solar_test.php` (même style `check`) :
  - `S-lever Paris 17/12/2026` : `sunTimes(48.85, 2.35, gmmktime(11,0,0,12,17,2026), 60)` donne `rise` entre 512 et 532 et `set` entre 1004 et 1024.
  - `S-lever été` : 21/06/2026, `tz` 120 → `rise` entre 338 et 358, `set` entre 1308 et 1328.
  - `S-polaire` : lat 80, 17/12 → `rise === null && set === null`.
  - `S-sans coordonnées` : `sunTimes(null, null, …)` → deux `null`.
- [ ] **Step 2: Run** `php tests/solar_test.php` → les 4 nouveaux tests échouent (méthode absente).
- [ ] **Step 3: Implement `sunTimes`** : balayer la journée locale par pas de 5 min avec `elevation()` (comme `evening()`), premier franchissement montant et dernier descendant de −0,833°.
- [ ] **Step 4: Run** `php tests/solar_test.php` → aucun `[FAIL]`.
- [ ] **Step 5: Commit** `git add core/class/energyManagerSolar.class.php tests/solar_test.php && git commit -m "Soleil : lever et coucher calculés (sunTimes)"`.

### Task 2: Découpage par source dans le plan

**Files:**
- Modify: `core/class/energyManagerPlan.class.php`
- Test: `tests/plan_test.php`

**Interfaces:**
- Consumes: `energyManagerPlan::build()` / `step()` existants.
- Produces: chaque `days[d]` gagne `'mix'` : tableau de 24 entrées ; entrée = `array(sun, bat, edf)` en kW (kWh sur une heure pleine, arrondis à 3 décimales) pour la maison seule (équipements pilotés exclus, comme `cons`), ou `null` pour les heures déjà passées du jour 0. `sun = min(soleil, conso)` ; `bat` = énergie fournie par la batterie (`$give` dans `step()`) ; `edf` = déficit restant après batterie (heures creuses et pleines confondues ; la couleur se décide à l'affichage). Heure partielle (première heure du jour 0) : valeurs ramenées à l'heure pleine (divisées par `$frac`). Une batterie qui se charge ne produit aucune entrée `bat`.

- [ ] **Step 1: Write the failing tests** dans `tests/plan_test.php`, avec les fixtures `$in(...)` existantes :
  - `P10 nuit : mix = batterie` : `build($in(array()))` → `days[0].mix[2]` ≈ `[0, 0.5, 0]` (tolérance 0,001).
  - `P10b batterie au mini : mix = EDF` : `$in(array('soc' => 10))` → `mix[2]` ≈ `[0, 0, 0.5]`.
  - `P10c soleil > maison : tout en soleil direct, rien d'autre` : à 12 h (soleil 2,5, conso 0,5) → `mix[12]` ≈ `[0.5, 0, 0]`.
  - `P10d heures passées : null` : `minute => 600` → `mix[5] === null`, `mix[11]` non nul ; heure partielle : `mix[10]` égal à celui d'une journée complète (même valeur par heure pleine).
  - `P10e cohérence des totaux` : somme des `edf` de `mix` hors ballon = `edf_hc + edf_hp` de la même journée (cas `soc => 10`, sans ballon).
- [ ] **Step 2: Run** `php tests/plan_test.php` → les nouveaux tests échouent.
- [ ] **Step 3: Implement** : `$day['mix'] = array_fill(0, 24, null)` dans `build()` ; `step()` y range `array(min(sun, cons) / frac, give / frac, edf_déficit / frac)` quand `$frac > 0`. Les copies de simulation (`$probeDay`, `$eveDay`) sont déjà des copies par valeur : ne rien changer d'autre.
- [ ] **Step 4: Run** `php tests/plan_test.php` et `php tests/integration_test.php` → aucun `[FAIL]`.
- [ ] **Step 5: Commit** `git add core/class/energyManagerPlan.class.php tests/plan_test.php && git commit -m "Plan : découpage horaire par source (mix)"`.

### Task 3: Relevé réel et plan publié

**Files:**
- Modify: `core/class/energyManagerCycle.class.php` (`recordReal`, `publishPlan`)
- Test: `tests/integration_test.php`

**Interfaces:**
- Consumes: `energyManagerSolar::sunTimes` (Task 1), `days[d].mix` (Task 2).
- Produces : relevé `energyManager::real` : `h[hh]` passe de 6 à 8 colonnes : `[6]` = décharge batterie en W·s (`max(0, -$_state['batt'])` × dt), `[7]` = durée (s) où `batt` était mesuré ; anciennes heures complétées par `array_pad(..., 8, 0)`. Plan publié : `real.edf[]` et `real.bat[]` (un élément par heure 0..nowH ; kW moyens, `null` si durée mesurée nulle : `edf` = `c[3]/c[5]/1000`, `bat` = `c[6]/c[7]/1000`), `days[0].rise/set` et `days[1].rise/set` (minutes du jour local ou `null`, par `sunTimes` avec `jeedomCoord('info::latitude'/'info::longitude')` ; demain = `strtotime('tomorrow 12:00', $_now)`).

- [ ] **Step 1: Write the failing tests** dans `tests/integration_test.php`, dans le scénario I9 existant (ou un scénario voisin) :
  - `I10 relevé réel : 8 colonnes` : après les cycles, `json_decode(cache::$d['energyManager::real'], true)['h'][date('G')]` a 8 éléments.
  - `I10b plan : découpage publié` : `$plan['days'][0]['mix']` est un tableau de 24 éléments, `array_key_exists('rise', $plan['days'][0])`, `$plan['real']['edf']` et `['bat']` ont la même longueur que `$plan['real']['cons']`.
  - `I10c ancien relevé à 6 colonnes` : mettre dans le cache un relevé du jour dont une heure n'a que 6 valeurs, lancer un cycle : pas d'exception, `real.edf` / `real.bat` valent `null` pour cette heure.
- [ ] **Step 2: Run** `php tests/integration_test.php` → les nouveaux tests échouent.
- [ ] **Step 3: Implement** `recordReal` (init à 8 colonnes, `array_pad` à 8) et l'ajout dans `publishPlan` ; vérifier que les autres lecteurs de `energyManager::real` (lignes autour de 936, 987, 1208) ne supposent pas 6 colonnes.
- [ ] **Step 4: Run** tous les tests PHP + `php -l` → aucun `[FAIL]`.
- [ ] **Step 5: Commit** `git add core/class/energyManagerCycle.class.php tests/integration_test.php && git commit -m "Relevé réel : décharge batterie ; plan publié : mix, lever, coucher, EDF et batterie réels"`.

### Task 4: Dessin du graphique (ciel, barres, étage batterie)

**Files:**
- Modify: `core/template/dashboard/energyManager.html`, `core/template/mobile/energyManager.html` (identiques côté script ; CSS et légende aussi)
- Test: `tests/widget_check.js`

**Interfaces:**
- Consumes: plan JSON enrichi (Tasks 2-3) ou ancien.
- Produces (dans le script, après `drawSummary`) :
  - `sourceMix(plan, d, h)` → `{s, b, e, x, cons, est}` en kW (`x` = part non attribuée, `est` vrai si estimé) ou `null` si l'heure n'a pas de mesure. Règles : jour 0 et `h <= now_h` : `cons = real.cons[h]` (nul → `null`), `s = min(real.sun[h], cons)`, si `real.edf[h]` et `real.bat[h]` non nuls : `e = min(edf, cons - s)`, `b = min(bat, cons - s - e)`, `x = cons - s - e - b` ; sinon estimation (`est`) : reste `cons - s` attribué à la batterie si le SOC baisse sur l'heure (`real.soc[h+1]` ou `soc_now` pour l'heure en cours), à EDF sinon. Heures à venir : `days[d].mix[h]` (`cons = days[d].cons[h]`, `x = 0`) ; sans `mix` (plan ancien) : estimation avec `days[d].sun/cons/soc` selon la même règle.
  - `isHcHour(plan, h)` → booléen (`plan.hc` en minutes, plage pouvant passer minuit).
  - `drawChart(plan)` réécrit : viewBox de l'étage haut (barres 0–1,6 kW par défaut, échelle qui monte si une barre dépasse) et étage bas (batterie 0–100 %), mêmes proportions que la maquette ; contour pointillé du soleil prévu (`sun_n` sinon `sun`) ; ligne et libellé « réserve de nuit » ; heures creuses nommées ; trait et libellé de l'heure courante ; hachures sur les heures à venir ; chaque barre porte `data-h`.
  - Ciel : dégradé selon `days[d].rise/set` (mêmes teintes que la maquette), lune la nuit, soleil sur son arc à l'heure du plan (`now_h` aujourd'hui, 12 h demain) ; `rise`/`set` absents → fond uni `#0a1030` sans astres.
  - La légende HTML `.leg` et l'`aria-label` du SVG sont réécrits (soleil direct, batterie, EDF heures creuses, EDF heures pleines, hachuré = prévu).

- [ ] **Step 1: Write the failing tests** dans `tests/widget_check.js` (boucle des deux versions, fixtures `planOk` enrichies) :
  - `W10 barres par source` : plan avec `days[0].mix`, `real.edf/bat`, ouvert via `tog` → `chart-u1.innerHTML` contient `data-h="3"`, les 4 couleurs de source, et `#3ecf63` pour la batterie ; ne contient plus `<polyline` pour la consommation `#4ec9b0`.
  - `W10b plan ancien (sans mix ni real.edf)` : `planOk` actuel → pas d'exception, au moins une barre, bulle d'estimation (voir Task 5).
  - `W10c heure sans mesure` : `real.cons = [0.4, null, 0.5]` → pas de barre `data-h="1"`, aucune valeur `NaN` ni `undefined` dans le SVG.
  - `W10d soleil > maison` : `real.sun = [2], real.cons = [0.4]` → barre sans `height="-"` ; seule la couleur soleil pour l'heure 0.
  - `W10e sans lever/coucher` : `rise`/`set` absents → pas d'emoji `☀️`/`🌙` dans le SVG.
  - `W10f EDF creuses/pleines` : une heure dans `plan.hc` en bleu `#4a90d9`, une autre en rouge `#e2574c`.
  - `W3`/`W3b`/`W8`/`W8b` existants adaptés à la nouvelle structure (bande du scénario prudent conservée : `data-k="band"` si `sun_n`, voir la maquette pour son rendu) ; « 14:30 » reste absent de demain.
- [ ] **Step 2: Run** `node tests/widget_check.js` → les nouveaux tests échouent.
- [ ] **Step 3: Implement** `sourceMix`, `isHcHour`, `drawChart` dans le script des **deux** gabarits ; adapter le CSS du bloc `.chw`/`.leg` si la hauteur change (le widget doit toujours tenir dans son cadre).
- [ ] **Step 4: Run** `node tests/widget_check.js` + diff des scripts → tout vert, scripts identiques.
- [ ] **Step 5: Commit** `git add core/template tests/widget_check.js && git commit -m "Widget : journée prévue en barres par source, ciel et étage batterie"`.

### Task 5: Curseur et bulle

**Files:**
- Modify: les deux gabarits ; Test: `tests/widget_check.js`

**Interfaces:**
- Consumes: `sourceMix`, `drawChart` (Task 4).
- Produces : `<input type="range" id="cur-#uid#" min="0" max="23" step="1">` sous le graphique (clavier et tactile natifs) ; variable `curH` (défaut : heure courante aujourd'hui, 12 demain) ; `el('cur').oninput` fixe `curH` puis redessine ; `el('chart').onclick(e)` lit `e.target.getAttribute('data-h')` et fait de même ; `drawChart` ajoute colonne de l'heure choisie en surbrillance, point sur la batterie et bulle (`<g data-k="bubble">`) : « `H h · réel|prévu` », « maison X kW », ligne soleil direct, ligne EDF (« heures creuses » ou « heures pleines »), ligne batterie « N % », phrase « Le soleil couvre N % de la maison à cette heure » ; valeurs précédées de « ≈ » si `est`, « pas de mesure » si `sourceMix` renvoie `null`.

- [ ] **Step 1: Write the failing tests** :
  - `W11 curseur : la bulle suit l'heure` : ouvrir, `w['cur-u1'].value = '13'; w['cur-u1'].oninput()` → `chart-u1.innerHTML` contient `data-k="bubble"` et `13 h`.
  - `W11b toucher une barre` : `w['chart-u1'].onclick({ target: { getAttribute: () => '5' } })` → bulle sur `5 h`.
  - `W11c heure sans mesure` : bulle contient `pas de mesure`.
  - `W11d estimation` : plan ancien → bulle contient `≈`.
  - `W11e changement de jour` : après `dm-u1.onclick()`, la bulle indique `prévu` et `curH` revient à 12.
  - `W11f entrée hors limites` : `oninput` avec `value = 'abc'` ou `'99'` → pas d'exception, valeur ramenée à 0–23.
- [ ] **Step 2: Run** `node tests/widget_check.js` → échecs attendus.
- [ ] **Step 3: Implement** dans les deux gabarits (markup `cur`, CSS, handlers, bulle ; la valeur de `curH` est conservée entre deux redessins du widget comme `dayIdx`).
- [ ] **Step 4: Run** `node tests/widget_check.js` + diff des scripts → vert.
- [ ] **Step 5: Commit** `git add core/template tests/widget_check.js && git commit -m "Widget : curseur d'heure et bulle de détail sur la journée prévue"`.

### Task 6: Score d'autonomie

**Files:**
- Modify: les deux gabarits ; Test: `tests/widget_check.js`

**Interfaces:**
- Produces : `autonomy(plan, d)` → entier 0–100 ou `null` ; affiché dans `<span id="auto-#uid#">` de l'en-tête `.dayhd` : « Autonomie N % », `title` = « (consommation − achat EDF) / consommation ; compteurs du jour » ou « … ; d'après le plan ». Règles : jour 0 avec `has('imp')` et `has('house')` et `den.house > 0` → `round(100 * (1 - imp / house))` ; sinon `1 - (edf_hc + edf_hp) / sum(days[d].cons)` ; borné 0–100 ; `null` (élément vidé) si la consommation est ≤ 0.

- [ ] **Step 1: Write the failing tests** :
  - `W12 compteurs : 67 %` : `den_val` avec `imp: 4.9, house: 14.8` → `auto-u1.textContent === 'Autonomie 67 %'`.
  - `W12b achat > conso : 0 %`, `W12c conso nulle : texte vide`, `W12d sans compteurs : valeur du plan` (jour 0 et demain), `W12e demain : toujours le plan`.
- [ ] **Step 2: Run** → échecs.
- [ ] **Step 3: Implement** `autonomy`, le span et son rafraîchissement à chaque rendu (les compteurs bougent sans que le plan change : ne pas le mettre dans le cache `lastChart`).
- [ ] **Step 4: Run** `node tests/widget_check.js` + diff → vert.
- [ ] **Step 5: Commit** `git add core/template tests/widget_check.js && git commit -m "Widget : score d'autonomie du jour"`.

### Task 7: Version, documentation, vérification complète

**Files:**
- Modify: `plugin_info/info.json` (0.29.0), `docs/fr_FR/changelog.md` (section 0.29.0 en tête, ton des sections voisines), guide utilisateur `docs/fr_FR/index.md` (description du graphique, bulle, curseur, autonomie, ≈), `docs/CONCEPTION.md` (ligne de l'historique de versions)

- [ ] **Step 1:** rédiger changelog, guide et conception (français, mêmes conventions que les versions précédentes) ; mentionner que les jours déjà enregistrés sans mesure de batterie sont estimés (« ≈ ») jusqu'au lendemain.
- [ ] **Step 2: Run** la vérification complète des Global Constraints (`php -l` sur tout `core/` et `plugin_info/`, tous les `tests/*_test.php`, `node tests/widget_check.js`, diff des scripts, PHPStan) → tout vert, compter les vérifications en fin de sortie.
- [ ] **Step 3: Commit** `git add plugin_info/info.json docs && git commit -m "0.29.0 : journée prévue en barres par source, ciel, curseur et autonomie"` puis, après relecture finale de `git status` propre, `git push` normal (jamais de force). Pas de tag.
- [ ] **Step 4:** noter dans la mémoire du projet l'état (0.29.0 poussée, en attente du retour de test, tag à faire ensuite).
