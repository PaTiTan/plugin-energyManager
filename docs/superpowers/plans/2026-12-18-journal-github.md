# Journal détaillé et envoi quotidien vers GitHub — plan de réalisation

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal :** le plugin écrit une ligne par cycle (valeurs exactes lues et décidées) dans un journal local de 7 jours, et l'envoie chaque nuit, avec une photo de son état, dans un dépôt GitHub **privé** ; un bouton « Envoyer maintenant » fait la même chose pour le jour en cours.

**Architecture :** trois nouvelles classes chargées à la demande. `energyManagerJournal` (PURE) : format des lignes, masquage, choix des jours, chemins, liste des clés de cache. `energyManagerGithub` (PURE, transport HTTP injectable) : lecture du dépôt et dépôt d'un fichier par l'API *contents*. `energyManagerAudit` (prolonge `energyManager`, comme `energyManagerCycle`) : fichiers du journal, instantané, tâche horaire, envoi immédiat, tâche cron. Le cycle du démon appelle `energyManagerAudit::writeCycle()` à sa fin ; l'envoi tourne dans sa propre tâche Jeedom (`energyManager::journalTask`, `5 * * * *`).

**Tech Stack :** PHP 8.2 (`curl`, `zlib`, `json`), tests `php tests/*_test.php` (sans Jeedom) et `tests/integration_test.php` (imitation de Jeedom), page de configuration Jeedom (jQuery).

**Spec :** `docs/superpowers/specs/2026-12-18-journal-github-design.md`

## Global Constraints

- Dépôt public : aucune information personnelle ou propre à une installation dans le code, les tests, la doc, les commits. Exemples de dépôt : `proprietaire/energyManager-data`.
- Pas de JSON dans la configuration : `journal_on`, `github_on`, `github_repo`, `github_token`, `github_last_day`, `github_last_ok`, `github_last_err` sont du texte simple.
- Le jeton n'apparaît dans **aucun** journal, instantané, message Jeedom, message Discord ni texte d'erreur. L'URL du webhook Discord est remplacée par `masqué` dans l'instantané. Tout le reste part **en clair** (dépôt privé).
- Journal : une ligne par cycle, fichier `data/journal/AAAA-MM-JJ.jsonl` (date locale de l'horodatage du cycle), jours terminés en `.jsonl.gz`, **7 jours** gardés en plus du jour en cours.
- Envoi : tâche dédiée `5 * * * *` (premier essai 00 h 05) ; jamais dans le cycle du démon ni dans `cron5`/`cronHourly`. Connexion 10 s, 60 s par fichier. Fichier compressé de plus de **50 Mo** (52 428 800 octets) : pas envoyé, alerte.
- Dépôt public : envoi refusé. Alertes d'envoi : **au plus une par jour** (Discord via `energyManager::notify('warning', …)`).
- Arborescence du dépôt : `AAAA/MM/AAAA-MM-JJ/journal.jsonl.gz`, `etat.json.gz`, `jeedom.log.gz`.
- `core/class/energyManager.class.php` reste sous 2 500 lignes (test LZ3) ; un clic du widget ne charge pas `energyManagerCycle` (test LZ2).
- Propriétés statiques des classes qui prolongent `energyManager` : préfixées par `_` (test des règles).
- Chaque étape avant commit : `for f in tests/*_test.php; do php "$f" || exit 1; done && node tests/widget_check.js`, `php -l` sur chaque fichier PHP touché, PHPStan niveau 6 si `phpstan.phar` est disponible.
- Fins de ligne : modifier avec l'outil Edit (copie de travail Windows en CRLF, index en LF).
- Commits en français.

## Review Focus

- Dépôt saisi sous forme d'adresse copiée du navigateur (`https://github.com/proprietaire/depot`, avec `.git` ou `/` final, espaces) : accepté et ramené à `proprietaire/depot`. (test G1, Task 2)
- Jeton collé avec un espace ou un retour à la ligne : retiré avant usage, sinon GitHub répond 401. (test G2, Task 2)
- Nom d'équipement ou raison contenant de l'UTF-8 invalide : la ligne est quand même écrite (caractère de remplacement), jamais perdue. (test J5, Task 1)
- Double clic sur « Envoyer maintenant », ou clic pendant l'envoi de la nuit : un seul envoi, l'autre répond « Un envoi est déjà en cours ». (test GH8, Task 5)
- Cycle de 23 h 59 min 58 s écrit après minuit : la ligne va dans le fichier du jour de son horodatage, pas de l'heure d'écriture. (test JR6, Task 3)

---

### Task 1 : règles pures du journal (`energyManagerJournal`)

**Files :**
- Create : `core/class/energyManagerJournal.class.php`
- Create : `tests/journal_test.php`
- Modify : `tests/jeedom_rules_test.php` (couverture des clés de cache)

**Interfaces :**
- Produces (toutes `public static`) :
  - `const KEEP_DAYS = 7;` `const MAX_BYTES = 52428800;` `const LIMITS = array('hoy', 'inv', 'charge');`
  - `const CACHE_FIXED`, `CACHE_BY_EQ`, `CACHE_BY_LIMIT`, `CACHE_SKIPPED` : noms sans le préfixe `energyManager::` (listes ci-dessous).
  - `cycleLine(array $_state, array $_result, array $_meta): array` — `$_meta` : `ms` (int), `sim` (bool), `active` (bool), `sent` (string[] alignée sur `$_result['actions']`), `ko` (string[]), `charge_choice` (string).
  - `eventLine(int $_t, string $_kind, array $_data): array` → `array('t' => $_t, 'ev' => $_kind) + $_data`.
  - `encode(array $_line): string` — une ligne JSON terminée par `"\n"` (`JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE`), `''` seulement si l'encodage échoue.
  - `dayOf(int $_ts): string` (`Y-m-d`, heure locale).
  - `daysToSend(array $_days, string $_lastSent, string $_today): array` — jours uniques, triés, `> $_lastSent` et `< $_today`.
  - `toPurge(array $_days, string $_today): array` — jours `< date(today − KEEP_DAYS jours)`.
  - `repoPath(string $_day, string $_file): string`.
  - `mask(array $_cfg): array`.
  - `cmdRefs($_value): array` — chaînes `#…#` trouvées récursivement, uniques, dans l'ordre d'apparition.
  - `cacheKeys(array $_eqIds): array` — noms complets (`energyManager::…`) : fixes, × identifiants d'équipement, × `LIMITS` ; jamais les `CACHE_SKIPPED`.
  - `tooBig(int $_bytes): bool` — `> MAX_BYTES`.
  - `changes(array $_values, array $_store, string $_day): array` (voir plus bas).

Listes de clés (relevées dans les sources au 2026-12-18) :
- `CACHE_FIXED` : `bilan_day, bilan_pub, cycle_fails, day_hist, dialog, dialog_in, dialog_pub, ecs_events, ecs_plan, eff_state, evening_log, habits_day, hoy_msg_last, journal_alert, journal_sig, journal_write_alert, mem, night_on, night_sec, night_start, night_ts, night_wh, order_log, plan_at, plan_fp, plan_renew, preview_keys, preview_last, real, safe_done, safe_try, season, sim_prev, simlog, solar_k, solcast_none, solcast_ok, solcast_warn, solcast_why, vac_active, vac_prev`
- `CACHE_BY_EQ` : `clim_hold::, clim_known::, clim_last_t::, clim_manual::real::, clim_manual::sim::, clim_missing::, clim_offline::, clim_sent::, clim_watch::, ecs_asked::, ecs_done::, ecs_energy::, ecs_force::, ecs_hot::, ecs_idle::, ecs_on_since::, ecs_ran::, ecs_tmax::, last_order::, no_refresh::, tesla_plug_handled::, tesla_prio::, tesla_sim_logged::, tesla_thr::`
- `CACHE_BY_LIMIT` : `pending::, last_sent::`
- `CACHE_SKIPPED` (horodatages d'alertes et clés à suffixe libre ; les alertes sont dans les lignes du journal) : `alert::, alert_clear::, once::, mem_preview::`

Forme d'une ligne de cycle (clés exactes ; valeurs **brutes**, sans arrondi : le propriétaire veut le plus d'informations possible) :

| clé | contenu |
|---|---|
| `t`, `ms` | `$_state['now']`, `$_meta['ms']` |
| `sim`, `act`, `vac`, `hc` | 0/1 : `$_meta['sim']`, `$_meta['active']`, `$_state['vacation']`, `$_state['hc']` |
| `m` | `grid`, `pv`, `batt`, `soc`, `house` tels quels (`null` si absent) |
| `st` | `$_state['stale']` |
| `lim` | `inv`, `hoy`, `charge` (`*_limit` de l'état) |
| `cap` | `$_state['caps']` |
| `chg` | `c` = `$_meta['charge_choice']`, `a` = `$_result['info']['charge_level']['level']` ou `null` |
| `fc` | `kwh` = `forecast_kwh`, `low` = `forecast_low_kwh`, `pru` = `prudence` |
| `eq` | `$_state['all_equips']` tel quel (tous les champs de chaque équipement) |
| `dec` | `$_result['info']['decision']` ou `''` |
| `inf` | `$_result['info']` sans `decision` |
| `mem` | `$_result['mem']` |
| `ac` | pour chaque action : `ty`, `id`, `c` (cmd), `v` (value), `r` (reason), `s` (`$_meta['sent'][i]` ou `''`) ; champ absent → `null` |
| `al` | pour chaque alerte : `k`, `l`, `m` (key, level, message) |
| `ko` | `$_meta['ko']` |
| `x` | `$_meta['ext']` : `référence #…# => valeur` des commandes externes (rempli par `energyManagerAudit`) |

Lignes de mise à jour : `changes(array $_values, array $_store, string $_day): array{lines: array<string, mixed>, store: array}` — `$_values` : `clé => valeur` ; une clé part dans `lines` si l'empreinte (`md5(json_encode(valeur))`) diffère de `$_store['s'][clé]` ou si `$_store['d'] !== $_day` (tout repart au premier cycle du jour) ; `store` = `array('d' => $_day, 's' => empreintes à jour)`. Chaque entrée de `lines` s'écrit `eventLine($t, 'maj', array('k' => clé, 'v' => valeur))`.

`mask()` : retire la clé `github_token` ; `discord_webhook` commençant par `http` → `'masqué'` (une référence `#…#` est gardée) ; **tout le reste en clair** (identifiant Discord compris).

- [ ] **Step 1 : écrire `tests/journal_test.php`** (même en-tête `check()` que `tests/vacation_test.php`, plus un `set_error_handler` qui compte avertissements et notices comme des échecs, comme `tests/integration_test.php`). `$T = mktime(14, 30, 0, 12, 18, 2026)`.
  - J1 ligne complète : état `grid -123.6, pv 2000.4, batt null, soc 61.25, house 800, stale ['cmd_batt'], hc true, vacation false, inv_limit 4000.0, hoy_limit 7600.0, charge_limit 3680.0, caps ['hoy' => 3000.0, 'charge' => null, 'inv' => null], forecast_kwh 12.346, forecast_low_kwh 8.0, prudence null, all_equips []` ; résultat `info.decision 'Surplus : ballon ON'`, `info.charge_level.level 'medium'`, une action `equip` id 12 cmd `on` reason `'surplus 2400 W'`, une alerte `stale/critical/'Donnée obsolète'` ; résultat `mem ['draw_since' => 5]` ; meta `ms 42, sim false, active true, sent ['envoye'], ko ['Plan'], charge_choice 'low', ext ['#[A][B][C]#' => 21.5]`. Attendu :
    ```php
    $l['t'] === $T && $l['ms'] === 42 && $l['sim'] === 0 && $l['act'] === 1 && $l['vac'] === 0 && $l['hc'] === 1
    $l['m'] === array('grid' => -123.6, 'pv' => 2000.4, 'batt' => null, 'soc' => 61.25, 'house' => 800)
    $l['lim'] === array('inv' => 4000.0, 'hoy' => 7600.0, 'charge' => 3680.0)
    $l['cap'] === array('hoy' => 3000.0, 'charge' => null, 'inv' => null)
    $l['chg'] === array('c' => 'low', 'a' => 'medium') && $l['fc'] === array('kwh' => 12.346, 'low' => 8.0, 'pru' => null)
    $l['inf'] === array('charge_level' => array('level' => 'medium')) && $l['mem'] === array('draw_since' => 5) && $l['x'] === array('#[A][B][C]#' => 21.5)
    $l['ac'] === array(array('ty' => 'equip', 'id' => 12, 'c' => 'on', 'v' => null, 'r' => 'surplus 2400 W', 's' => 'envoye'))
    $l['al'] === array(array('k' => 'stale', 'l' => 'critical', 'm' => 'Donnée obsolète')) && $l['ko'] === array('Plan') && $l['st'] === array('cmd_batt')
    ```
  - J2 équipements : `all_equips` de deux équipements (une clim avec `name`, `setpoint 21.5`, `room_temp 19.04`, un ballon avec `water_temp 52.36`) → `$l['eq'] === $state['all_equips']` (rien de retiré ni d'arrondi).
  - J3 état et résultat presque vides (`array('now' => $T)`, `array()`, meta minimal) : aucun avertissement PHP ; `dec === ''`, `ac === array()`, `m['grid'] === null`, `inf === array()`, `mem === array()`, `x === array()`.
  - J4 `eventLine($T, 'action', array('eq' => 3, 'cmd' => 'limit_set', 'v' => 'hoy;3000')) === array('t' => $T, 'ev' => 'action', 'eq' => 3, 'cmd' => 'limit_set', 'v' => 'hoy;3000')`.
  - J5 `encode` : se termine par `"\n"`, aucun autre `"\n"`, `json_decode` redonne la ligne, `é` écrit tel quel ; une décision contenant `"\xC3"` seul → `encode() !== ''` et la décision relue contient `"\u{FFFD}"`.
  - J6 `dayOf(mktime(23, 59, 59, 12, 18, 2026)) === '2026-12-18'` et `dayOf(mktime(0, 0, 0, 12, 19, 2026)) === '2026-12-19'`.
  - J7 `daysToSend(array('2026-12-15', '2026-12-17', '2026-12-16', '2026-12-18', '2026-12-17'), '2026-12-15', '2026-12-18') === array('2026-12-16', '2026-12-17')` ; avec `$_lastSent = ''` → `array('2026-12-15', '2026-12-16', '2026-12-17')`.
  - J8 `toPurge(array('2026-12-10', '2026-12-11', '2026-12-17', '2026-12-18'), '2026-12-18') === array('2026-12-10')`.
  - J9 `repoPath('2026-12-18', 'journal.jsonl.gz') === '2026/12/2026-12-18/journal.jsonl.gz'`.
  - J10 `mask(array('github_token' => 'ghp_x', 'discord_webhook' => 'https://discord.com/api/webhooks/1/abc', 'discord_user_id' => '<@123>', 'cmd_grid' => '#[A][B][C]#'))` : pas de clé `github_token`, webhook `'masqué'`, `discord_user_id === '<@123>'` et `cmd_grid` inchangés ; webhook `'#[Com][Discord][Envoi]#'` inchangé.
  - J11 `cmdRefs(array('a' => '#[X][Y][Z]#', 'b' => array('c' => 'texte #12# et #[P][Q][R]#', 'e' => '#[X][Y][Z]#'), 'd' => 5)) === array('#[X][Y][Z]#', '#12#', '#[P][Q][R]#')`.
  - J12 `cacheKeys(array(7))` contient `energyManager::dialog`, `energyManager::ecs_done::7`, `energyManager::pending::hoy`, `energyManager::last_sent::charge` ; aucune clé ne contient `alert::`.
  - J13 `tooBig(52428800) === false`, `tooBig(52428801) === true`.
  - J14 `changes(array('plan' => 'A', 'cfg' => array(1)), array(), '2026-12-18')` → `lines` contient `plan` et `cfg` ; rappel avec le `store` rendu et les mêmes valeurs → `lines === array()` ; `plan` passé à `'B'` → `lines === array('plan' => 'B')` ; mêmes valeurs mais jour `'2026-12-19'` → les deux clés reviennent.
- [ ] **Step 2 : ajouter R-CACHE à `tests/jeedom_rules_test.php`** : `require_once` de la classe ; relever par `/'energyManager::([a-zA-Z0-9_:]+)'/` tous les littéraux de `core/` et `plugin_info/` (récursif, `*.php`) ; un littéral `x` est couvert si une entrée `L` des quatre listes vérifie `x === L`, ou `L` commence par `x`, ou (`L` finit par `::` et `x` commence par `L`). Message : `R-CACHE clés de cache listées pour l'instantané` + liste des manquantes.
- [ ] **Step 3 : lancer** `php tests/journal_test.php` et `php tests/jeedom_rules_test.php` — attendu : échec (classe absente).
- [ ] **Step 4 : écrire `core/class/energyManagerJournal.class.php`** (en-tête de licence comme les autres classes, PHPDoc des tableaux pour PHPStan niveau 6).
- [ ] **Step 5 : relancer les deux tests puis la suite complète** — attendu : « Tous les tests passent. »
- [ ] **Step 6 : commit** `Journal : règles pures (lignes, jours, masquage, clés de cache)`.

### Task 2 : client GitHub (`energyManagerGithub`)

**Files :**
- Create : `core/class/energyManagerGithub.class.php`
- Create : `tests/github_test.php`

**Interfaces :**
- Produces :
  - `public function __construct(string $_repo, string $_token, ?callable $_http = null)` — jeton passé par `trim()` ; `$_http` par défaut : `array(self::class, 'curlHttp')`.
  - Transport : `callable(string $method, string $url, string[] $headers, ?string $body): array{code: int, body: string, error: string}` (`code` 0 = pas de réponse).
  - `public static function normalizeRepo(string $_s): string` — `proprietaire/depot` ou `''` si illisible.
  - `public function repo(): array{ok: bool, code: int, private: ?bool, error: string}` — `GET https://api.github.com/repos/{repo}`.
  - `public function put(string $_path, string $_bytes, string $_message): array{ok: bool, code: int, error: string}` — `GET …/contents/{path}` avec `Accept: application/vnd.github.object+json` (donne le `sha` même au-delà de 1 Mo), puis `PUT …/contents/{path}` avec `{"message", "content": base64, "sha"?}`.
  - `public static function errorText(int $_code, string $_body, string $_netError): string`.
  - `public static function curlHttp(string $_method, string $_url, array $_headers, ?string $_body): array` — `CURLOPT_CONNECTTIMEOUT 10`, `CURLOPT_TIMEOUT 60`, `CURLOPT_CUSTOMREQUEST`.
- En-têtes de chaque requête : `Authorization: Bearer <jeton>`, `Accept: application/vnd.github+json` (sauf le GET du `sha`), `X-GitHub-Api-Version: 2022-11-28`, `User-Agent: energyManager-jeedom`.
- Textes d'erreur exacts (`msg` = champ `message` du JSON de réponse s'il existe) :
  - 0 → `GitHub injoignable (réseau)` ou `GitHub injoignable (réseau : <erreur>)`
  - 401 → `jeton GitHub refusé ou expiré (401)`
  - 403 → `accès refusé par GitHub (403) : vérifie les droits du jeton (Contents : Read and write)`
  - 404 → `dépôt GitHub introuvable (404) : vérifie le nom du dépôt et les droits du jeton`
  - 422 → `GitHub a refusé le fichier (422)` + ` : msg`
  - autre → `GitHub a répondu <code>` + ` : msg`
  - Toute occurrence du jeton dans un texte renvoyé est remplacée par `***`.

- [ ] **Step 1 : écrire `tests/github_test.php`** avec un faux transport qui enregistre `(method, url, headers, body)` et répond selon `"METHOD url"` :
  - G1 `normalizeRepo` : `'owner/repo'` → `'owner/repo'` ; `' https://github.com/Owner/my.repo.git/ '` → `'Owner/my.repo'` ; `'github.com/a/b'` → `'a/b'` ; `'a b/c'`, `'owner'`, `'https://exemple.com/a/b'` → `''`.
  - G2 jeton `" ghp_abc\n"` : l'en-tête envoyé vaut exactement `'Authorization: Bearer ghp_abc'` ; `User-Agent` et `X-GitHub-Api-Version` présents.
  - G3 `repo()` : 200 `{"private":true}` → `ok true, private true, error ''` ; 200 `{"private":false}` → `private false` ; 401 → `error 'jeton GitHub refusé ou expiré (401)'` ; 404 → commence par `'dépôt GitHub introuvable (404)'` ; code 0, erreur `'Could not resolve host'` → `'GitHub injoignable (réseau : Could not resolve host)'` ; URL appelée `https://api.github.com/repos/o/r`.
  - G4 nouveau fichier : GET 404 puis PUT 201 → `ok true, code 201` ; GET avec `Accept: application/vnd.github.object+json` sur `https://api.github.com/repos/o/r/contents/2026/12/2026-12-18/journal.jsonl.gz` ; corps du PUT : `content === base64_encode($bytes)`, `message` transmis, pas de clé `sha`.
  - G5 fichier existant : GET 200 `{"sha":"abc123","content":""}` → corps du PUT avec `sha === 'abc123'` ; PUT 200 → `ok true`.
  - G6 PUT 422 `{"message":"Invalid request"}` → `error 'GitHub a refusé le fichier (422) : Invalid request'` ; PUT 500 sans corps → `'GitHub a répondu 500'`.
  - G7 réponse 403 dont le corps et l'erreur réseau contiennent `ghp_abc` → `strpos($r['error'], 'ghp_abc') === false`.
- [ ] **Step 2 : lancer** `php tests/github_test.php` — attendu : échec.
- [ ] **Step 3 : écrire `core/class/energyManagerGithub.class.php`.**
- [ ] **Step 4 : relancer le test puis la suite complète** — attendu : tout passe.
- [ ] **Step 5 : commit** `GitHub : client minimal (dépôt, dépôt d'un fichier), jeton jamais affiché`.

### Task 3 : écriture du journal par le démon et par les clics

**Files :**
- Create : `core/class/energyManagerAudit.class.php`
- Modify : `core/class/energyManagerCycle.class.php` (`runCycle`, `guard`)
- Modify : `core/class/energyManager.class.php` (`daemon`, `execute`)
- Modify : `tests/integration_test.php`, `tests/jeedom_rules_test.php` (ajouter `energyManagerAudit.class.php` aux fichiers dont les propriétés sont contrôlées)

**Interfaces :**
- Consumes : `energyManagerJournal::cycleLine`, `eventLine`, `encode`, `dayOf` (Task 1).
- Produces (`class energyManagerAudit extends energyManager`, aucune propriété statique) :
  - `public static function dir(): string` — `dirname(__DIR__, 2) . '/data/journal'`.
  - `public static function writeCycle(array $_state, array $_result, array $_meta): bool` — rien si `journal_on` vaut `0` ; sinon complète `$_meta['ext']` (valeur de chaque `cmdRefs` de la configuration du plugin et des configurations d'équipements, lue par `resolveCmd` + `readCmdObj`, commandes `action` exclues, référence introuvable → `null`), ajoute `encode(cycleLine(...))` puis les lignes `maj` de `changes()` à `dir()/dayOf($_state['now']).jsonl` (`FILE_APPEND | LOCK_EX`, une seule écriture, dossier créé en `0775`). Empreintes des mises à jour dans le cache `energyManager::journal_sig` (JSON).
  - Valeurs suivies par les lignes `maj` : `cfg`, `forecast_hourly`, `forecast_tomorrow`, `cons_hourly`, `season`, `clim_group_modes` (de `$_state`) et les commandes info du Gestionnaire `plan`, `ecs_plan`, `bilan`, `dialog`, `habits_text`, `charge_level_why`, `reserve_text`, `batt_eff_text`, `limits_max`, `limits_cap`, `day_energy`, `vacation` (clé = logicalId, valeur JSON décodée si c'est un objet ou un tableau).
  - `public static function writeEvent(int $_t, string $_kind, array $_data): bool` — même fichier, `eventLine`.
  - `public static function userEvent($_eq, string $_logicalId, array $_options): void` — `writeEvent(time(), 'action', array('eq' => (int) id, 'cmd' => $_logicalId, 'v' => slider ?? message ?? select ?? null))`.
  - Échec d'écriture (dossier ou fichier impossible) : `false`, et au plus une fois par jour (`cache energyManager::journal_write_alert` = jour) `energyManager::notify('warning', 'Journal détaillé : écriture impossible dans ' . dir() . '.')`. Jamais d'exception.
- Dans `runCycle` : `$t0 = microtime(true)` au début ; nouvelle propriété `private static $_cycleKo = array();` vidée au début et complétée dans le `catch` de `guard()` par le libellé ; tableau `$sent` aligné sur `$result['actions']` : `simule` (écrit au journal), `repete` (simulation, ordre sauté : `tesla_sim_logged` ou `simlog`), `envoye` (`applyAction` différent de `false`), `echec` (`false` ou exception). Juste avant chacun des deux `return $result` (pilotage actif et interrupteur rouge), si `!$_dry` : `self::guard('Journal', fn …)` qui appelle `writeCycle($state, $result, array('ms' => …, 'sim' => $simulation, 'active' => $active, 'sent' => $sent, 'ko' => self::$_cycleKo, 'charge_choice' => (string) self::cfg('charge_choice', 'high')))`. `$sent` vaut `array()` dans la branche interrupteur rouge.
- `energyManager::daemon()` : dans le `catch`, `try { energyManagerAudit::writeEvent(time(), 'erreur_cycle', array('m' => $e->getMessage())); } catch (Throwable $e3) {}`.
- `energyManager::execute()` : en tête, pour une commande `action`, `try { energyManagerAudit::userEvent($eq, $id, is_array($_options) ? $_options : array()); } catch (Throwable $e) {}`.
- `tests/integration_test.php` : `setup()` vide aussi `energyManagerAudit::dir()` (fichiers et dossier) ; helper `journalLines(): array` (lignes décodées du fichier du jour).

- [ ] **Step 1 : tests d'intégration JR1 à JR6** (nouvelle section « Journal détaillé » avant le résumé final) :
  - JR1 `setup()` puis `runCycle(false)` : une ligne, `sim === 0`, `act === 1`, `m['pv'] === 2000`, `m['grid'] === 0`, clés `t, ms, lim, eq, dec, ac, ko` présentes, `ms >= 0`.
  - JR2 situation du test O1 (`fullInstall`, pv 5000, réseau −2500, SOC 95, batterie 0) avec `config::$d['simulation'] = 1` : au 1er cycle chaque `ac[i]['s'] === 'simule'` et `count(ac) > 0` ; au 2e cycle immédiat, chaque `s === 'repete'`. Même situation en réel : chaque `s === 'envoye'`.
  - JR3 `setup(array('pilot_active' => 0))` : une ligne, `act === 0`, `dec === 'Pilotage désactivé (interrupteur rouge)'`. `setup(array('journal_on' => 0))` : aucun fichier.
  - JR4 dossier impossible (créer un **fichier** à l'emplacement de `dir()`) : deux cycles se terminent sans exception, aucune ligne `[error]` liée au journal, exactement un `message::$lines` contenant `Journal détaillé`.
  - JR5 clic : `energyManagerCmd` `limit_set` exécutée avec `array('message' => 'hoy;3000')` → ligne `ev === 'action'`, `cmd === 'limit_set'`, `v === 'hoy;3000'` ; et `class_exists('energyManagerCycle', false)` reste faux dans le test LZ2 existant.
  - JR6 `energyManagerAudit::writeCycle(array('now' => mktime(23, 59, 58, 12, 18, 2026)) + état minimal, array(), meta)` exécuté à n'importe quelle heure → écrit dans `2026-12-18.jsonl`.
  - JR7 deux cycles de suite après `setup()` : la ligne de cycle a `x[cmd::human('Production')] === 2000` (valeur brute) ; le 1er cycle écrit des lignes `ev === 'maj'` dont une `k === 'plan'` ; le 2e cycle, rien n'ayant changé, n'en écrit aucune pour `plan`.
- [ ] **Step 2 : lancer** `php tests/integration_test.php` — attendu : JR1 à JR7 en échec.
- [ ] **Step 3 : écrire `energyManagerAudit` (partie journal) et les trois accroches.**
- [ ] **Step 4 : `php -l`, suite complète** — attendu : tout passe, LZ2 et LZ3 compris.
- [ ] **Step 5 : commit** `Journal détaillé : une ligne par cycle et par action, 7 jours sur le serveur`.

### Task 4 : instantané

**Files :**
- Modify : `core/class/energyManagerAudit.class.php`
- Modify : `tests/mock/core.inc.php` (classe `cron` minimale, `log::getPathToLog()`, `jeedom::version()`)
- Modify : `tests/integration_test.php`

**Interfaces :**
- Consumes : `energyManagerJournal::mask`, `cmdRefs`, `cacheKeys` (Task 1) ; `energyManager::readCmdObj`, `resolveCmd`, `deamon_info`.
- Produces :
  - `public static function snapshot(int $_now): array` — clés : `genere` (`date('c', $_now)`), `fuseau`, `versions` (`plugin` lu dans `plugin_info/info.json`, `jeedom` = `jeedom::version()` si la méthode existe sinon `''`, `php`), `jeedom` (`log_niveau` = `log::getLogLevel('energyManager')` si la méthode existe, `maxLineLog`, `historyArchiveTime`), `demon` (`deamon_info()['state']`), `reglages` (toute la configuration du plugin lue comme `loadCfgMemo`, passée par `mask`), `equipements`, `commandes_externes`, `cache`.
  - `equipements[]` : `id, nom, type (eqType), actif, configuration, commandes[]` ; `commandes[]` : `id, logicalId, nom, type, sousType, unite, valeur, date, historisee`.
  - `commandes_externes[]` : pour chaque `cmdRefs` de `reglages` et des configurations d'équipements, plus toutes les commandes des équipements dont l'identifiant est dans `solcast_eqlogic` (réglage), `clim_eqlogic` ou `tesla_eqlogic_id` (équipement) : `ref, id, nom, valeur, date, unite, historisee` ; référence introuvable → `id null`.
  - `cache` : `clé => valeur` pour `cacheKeys(ids des équipements)`, chaîne JSON décodée quand elle est un objet ou un tableau, clés vides omises.
  - `public static function jeedomLog(): string` — contenu de `log::getPathToLog('energyManager')` si la méthode et le fichier existent, sinon `''`.
- Mock : `class cron` avec `public static $all = array()`, `byClassAndFunction($_c, $_f)`, `setClass`, `setFunction`, `setEnable`, `setDeamon`, `setSchedule`, `getSchedule`, `setTimeout`, `setDeamonSleepTime`, `running()` (false), `save()`, `remove()`, `halt()`, `run()` ; `log::getPathToLog($_log)` → `dirname(__DIR__, 2) . '/log/' . $_log` ; `jeedom::version()` → `'4.4.0'`.

- [ ] **Step 1 : tests SN1 à SN5** (section « Instantané ») après `setup()` + `fullInstall()` et quelques valeurs de cache :
  - SN1 `json_encode(snapshot(time()))` ne contient ni la valeur de `github_token` (`'ghp_test_secret'`) ni l'URL du webhook (`'https://discord.com/api/webhooks/1/secret'`) ; `reglages['discord_webhook'] === 'masqué'` ; `reglages['discord_user_id']` en clair.
  - SN2 `versions['plugin']` égal à la version de `plugin_info/info.json` ; `versions['php'] === PHP_VERSION`.
  - SN3 chaque équipement de `fullInstall` est dans `equipements` avec ses commandes ; la commande `power` du ballon a `historisee === 1`.
  - SN4 `commandes_externes` contient `cmd::human('Réseau')` avec `valeur` 0 et les commandes de l'équipement Solcast de `fullInstall`.
  - SN5 `cache['energyManager::mem']` est un tableau décodé ; aucune clé `energyManager::alert::…`.
- [ ] **Step 2 : lancer** `php tests/integration_test.php` — attendu : SN1 à SN5 en échec.
- [ ] **Step 3 : écrire `snapshot()`, `jeedomLog()` et compléter le mock.**
- [ ] **Step 4 : `php -l`, suite complète** — attendu : tout passe.
- [ ] **Step 5 : commit** `Journal : instantané de la configuration et de l'état, secrets masqués`.

### Task 5 : tâche d'envoi, envoi immédiat, tâche Jeedom

**Files :**
- Modify : `core/class/energyManagerAudit.class.php`
- Modify : `core/class/energyManager.class.php` (`journalTask`)
- Modify : `plugin_info/install.php`, `core/ajax/energyManager.ajax.php`
- Modify : `tests/integration_test.php`, `tests/jeedom_rules_test.php` (R-LOAD : ajouter `plugin_info/install.php`)

**Interfaces :**
- Consumes : `energyManagerJournal::daysToSend`, `toPurge`, `repoPath`, `tooBig`, `dayOf` ; `energyManagerGithub` ; `snapshot`, `jeedomLog` (Task 4).
- Produces :
  - `public static function task(int $_now, ?callable $_http = null): void`, dans cet ordre :
    1. compresse chaque `AAAA-MM-JJ.jsonl` d'un jour `< dayOf($_now)` en `.jsonl.gz` (`gzencode` niveau 6), supprime le `.jsonl` ;
    2. supprime les fichiers des jours de `toPurge` ;
    3. si `github_on !== '1'` : fin ; dépôt (`normalizeRepo`) ou jeton vide : `github_last_err = 'dépôt ou jeton GitHub non renseigné'`, fin ;
    4. verrou non bloquant (`flock` sur `dir()/send.lock`) ; occupé : fin ;
    5. `repo()` : échec → `github_last_err`, alerte du jour si code 401, 403 ou 404 ; `private === false` → `github_last_err = 'dépôt public : envoi refusé (les données révèlent les habitudes du foyer)'` + alerte du jour ; fin ;
    6. jours = `daysToSend(jours présents localement + veille, github_last_day, aujourd'hui)` ; pour chacun : `journal.jsonl.gz` s'il existe ; pour le **dernier** jour de la série seulement, `etat.json.gz` (`gzencode(json_encode(snapshot()))`) et `jeedom.log.gz` ; message de commit `energyManager : journée AAAA-MM-JJ` ; fichier `tooBig` → pas envoyé, `github_last_err`, alerte du jour, arrêt ; premier échec → `github_last_err`, arrêt (nouvel essai l'heure suivante) ; jour réussi → `github_last_day = jour`, `github_last_ok = date('Y-m-d H:i', $_now)`, `github_last_err = ''` ;
    7. après 12 h, si `github_last_day` < veille : alerte du jour `Envoi GitHub : la journée du <veille> n'est pas encore envoyée` + ` (<github_last_err>)` si non vide + `.`
  - Alerte du jour : `cache energyManager::journal_alert` = `dayOf($_now)` ; déjà ce jour → rien ; sinon `energyManager::notify('warning', $texte)`.
  - `public static function sendNow(int $_now, ?callable $_http = null): array{ok: bool, text: string}` — n'exige pas `github_on` ; mêmes contrôles (dépôt, jeton, verrou, `repo()`, dépôt public) ; envoie dans le dossier du jour en cours le journal partiel (`gzencode` du `.jsonl` du jour s'il existe), `etat.json.gz`, `jeedom.log.gz`, message `energyManager : envoi immédiat AAAA-MM-JJ HH:MM` ; ne touche pas `github_last_day` ; succès → `github_last_ok`, `github_last_err = ''`, texte `Envoyé à HH:MM dans AAAA/MM/AAAA-MM-JJ/.` ; verrou occupé → `Un envoi est déjà en cours, réessaie dans une minute.` ; échec → texte d'erreur.
  - `public static function ensureCron(): void` — `cron` `energyManager` / `journalTask`, `setEnable(1)`, `setDeamon(0)`, `setSchedule('5 * * * *')`, `setTimeout(10)`, créé s'il manque, horaire corrigé s'il diffère.
  - `energyManager::journalTask()` (public static) → `energyManagerAudit::task(time())`.
  - `install.php` : `energyManager_install()` et `energyManager_update()` appellent `class_exists('energyManager'); energyManagerAudit::ensureCron();` dans un `try/catch` journalisé ; `energyManager_defaults()` ajoute `journal_on` à la liste des options cochées par défaut ; `energyManager_remove()` supprime aussi la tâche `journalTask`.
  - Ajax : action `journal_send_now` → `ajax::success(energyManagerAudit::sendNow(time()))`.
- Faux GitHub des tests : `fakeGithub(array $_codes = array())` renvoie `array($http, &$calls)` ; par défaut `GET /repos/o/r` → 200 `{"private":true}`, `GET …/contents/…` → 404, `PUT` → 201 ; `$_codes` remplace une réponse (`'repo' => 401`, `'repo_public' => true`, `'put' => 500`).

- [ ] **Step 1 : tests GH1 à GH10** (section « Envoi GitHub »), réglages `github_on 1`, `github_repo 'o/r'`, `github_token 'ghp_test_secret'`, `$now = mktime(0, 5, 0, 12, 18, 2026)`, fichiers de journal créés à la main :
  - GH1 fichiers `2026-12-16.jsonl` et `2026-12-17.jsonl`, `github_last_day ''` : après `task()`, les deux sont en `.jsonl.gz` ; PUT dans l'ordre sur `…/2026-12-16/journal.jsonl.gz` puis `…/2026-12-17/journal.jsonl.gz`, `etat.json.gz`, `jeedom.log.gz` (état et journal Jeedom seulement sous `2026-12-17`) ; `github_last_day === '2026-12-17'`, `github_last_err === ''`.
  - GH2 jour en cours (`2026-12-18.jsonl`) jamais envoyé ni compressé par `task()`.
  - GH3 purge : `2026-12-10.jsonl.gz` supprimé, `2026-12-11.jsonl.gz` gardé.
  - GH4 dépôt public : aucun PUT, `github_last_err` commence par `dépôt public`, un message d'alerte ; deuxième `task()` le même jour : pas de deuxième alerte.
  - GH5 401 : aucun PUT, `github_last_err === 'jeton GitHub refusé ou expiré (401)'`, une alerte.
  - GH6 PUT 500 sur le premier jour : arrêt, `github_last_day` inchangé ; `task()` suivant avec un GitHub rétabli envoie les deux jours.
  - GH7 `github_on 0` : aucune requête, compression et purge faites quand même.
  - GH8 verrou pris par le test (`flock` sur `dir()/send.lock`) : `sendNow()` renvoie `ok false`, texte `Un envoi est déjà en cours, réessaie dans une minute.`, aucune requête ; `task()` ne fait aucune requête.
  - GH9 `sendNow($now)` sans `github_on` : PUT sous `2026/12/2026-12-18/`, `ok true`, texte commençant par `Envoyé à 00:05`, `github_last_day` inchangé.
  - GH10 jeton absent partout : `ghp_test_secret` ne figure dans aucun `log::$lines`, `message::$lines`, ni dans `config::$d['github_last_err']`, ni dans les corps des PUT décodés (`etat.json.gz`).
  - GH11 `ensureCron()` deux fois : une seule tâche `energyManager/journalTask`, horaire `5 * * * *`.
  - GH12 à `mktime(13, 0, 0, 12, 18, 2026)`, `github_last_day '2026-12-16'`, PUT en échec : une alerte contenant `la journée du 2026-12-17 n'est pas encore envoyée`.
  - GH13 `journal_on 0`, aucun fichier de journal, `github_last_day '2026-12-16'` : `task()` envoie seulement `…/2026-12-17/etat.json.gz` et `…/2026-12-17/jeedom.log.gz`, puis `github_last_day === '2026-12-17'`.
- [ ] **Step 2 : lancer** `php tests/integration_test.php` — attendu : GH1 à GH13 en échec.
- [ ] **Step 3 : écrire `task`, `sendNow`, `ensureCron`, `journalTask`, les modifications d'`install.php` et l'action ajax.**
- [ ] **Step 4 : `php -l` (dont `install.php` et l'ajax), suite complète** — attendu : tout passe, R-LOAD compris.
- [ ] **Step 5 : commit** `Envoi quotidien vers un dépôt GitHub privé, rattrapage, envoi immédiat`.

### Task 6 : page de configuration, documentation, version

**Files :**
- Modify : `plugin_info/configuration.php`
- Modify : `docs/fr_FR/index.md`, `docs/fr_FR/changelog.md`, `docs/CONCEPTION.md`, `plugin_info/info.json`, `.gitignore`
- Modify : `tests/jeedom_rules_test.php`

**Interfaces :**
- Consumes : action ajax `journal_send_now` (Task 5) ; réglages `journal_on`, `github_on`, `github_repo`, `github_token`, `github_last_ok`, `github_last_err`, `github_last_day`.
- Section `<legend><i class="fas fa-clipboard-list"></i> {{Audit et journal}}</legend>` placée avant « Réservés » :
  - case `journal_on` « Journal détaillé » (aide : une ligne par cycle, 7 jours gardés dans le dossier `data/journal` du plugin) ;
  - case `github_on` « Envoi quotidien vers GitHub » (aide : chaque nuit à 00 h 05, la journée de la veille ; le dépôt doit être privé) ;
  - champ texte `github_repo` « Dépôt GitHub (privé) », `placeholder="proprietaire/depot"` ;
  - champ `github_token` « Jeton GitHub », `type="password"`, `autocomplete="new-password"` (aide : jeton « fine-grained » limité à ce dépôt, droit *Contents : Read and write*) ;
  - bouton `#emSendNow` « Envoyer maintenant » : POST `journal_send_now`, affiche `result.text` à côté du bouton (vert si `ok`, rouge sinon), bouton désactivé pendant l'envoi ;
  - ligne d'état rendue côté serveur par `config::byKey` : « Dernier envoi : `github_last_ok` (journée `github_last_day`) » ou « Aucun envoi pour l'instant », et `github_last_err` en rouge s'il n'est pas vide, échappés par `htmlspecialchars`.
- Documentation : section « Journal détaillé et envoi vers GitHub » dans `docs/fr_FR/index.md` (ce qui est enregistré, où, combien de temps ; créer un dépôt privé ; créer le jeton : *Settings → Developer settings → Personal access tokens → Fine-grained tokens*, accès à ce seul dépôt, *Contents : Read and write* ; tester avec « Envoyer maintenant » ; alertes) ; entrée **0.30.0** du changelog (orientée utilisateur, liste des tests) ; `info.json` → `0.30.0` ; trois lignes de classes dans l'arborescence de `docs/CONCEPTION.md` et un principe « Journal et audit » ; `.gitignore` : `data/`.

- [ ] **Step 1 : test R-CONF** dans `tests/jeedom_rules_test.php` : `plugin_info/configuration.php` contient `data-l1key="journal_on"`, `data-l1key="github_on"`, `data-l1key="github_repo"`, un champ `type="password"` avec `data-l1key="github_token"`, `id="emSendNow"` et `action: 'journal_send_now'` ; `.gitignore` contient une ligne `data/`.
- [ ] **Step 2 : lancer** `php tests/jeedom_rules_test.php` — attendu : R-CONF en échec.
- [ ] **Step 3 : écrire la section, la documentation, le changelog, la version, `.gitignore`.**
- [ ] **Step 4 : `php -l plugin_info/configuration.php`, suite complète, scripts des deux templates identiques (non modifiés)** — attendu : tout passe.
- [ ] **Step 5 : essai réel (propriétaire)** : dépôt privé et jeton créés, « Envoyer maintenant » → fichiers visibles dans le dépôt ; un dépôt public de test → refus affiché.
- [ ] **Step 6 : commit** `0.30.0 : journal détaillé et envoi vers GitHub (configuration, documentation)`.
