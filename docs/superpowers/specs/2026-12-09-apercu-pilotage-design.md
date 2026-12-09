# Aperçu « si piloté » en direct — conception

## Intention

Quand le pilotage n'agit pas, l'utilisateur veut voir **en direct, dans la case de chaque équipement du widget, ce que le plugin ferait s'il avait la main** : l'ordre (allumer, couper, attendre, mode Tesla…) et les valeurs qui le justifient (surplus disponible, besoin, température, seuil).

Le but est d'observer le plugin toute une journée dans les conditions réelles, de repérer les réactions qui ne lui conviennent pas, puis de corriger ou guider le moteur. Pour cet usage, c'est plus parlant que le simulateur, où les valeurs sont saisies à la main.

## Objectifs

- Un encadré « Si piloté » dans la case de chaque équipement qui **n'est pas réellement commandé**, mis à jour à chaque cycle du démon.
- Cela couvre les deux voyants, chacun répondant à « que se passerait-il si je basculais **ce** voyant au vert ? » :
  - **interrupteur général rouge** : aperçu dans les cases **vertes** et sur les limites (Hoymiles, charge batterie, onduleur Victron), avec seulement les équipements verts, puisque ce sont les seuls que le plugin pilotera réellement ;
  - **voyant d'un équipement rouge** : aperçu dans sa case, avec les équipements verts **plus lui seul**. Les autres équipements rouges ne comptent pas.
- L'aperçu dit ce que le vrai pilotage ferait **avec ses délais** (stabilisation de 30 s, 30 s de soutirage avant délestage, un démarrage par cycle, surplus écrêté par la limite Hoymiles…).
- Les ordres que le plugin **ne donnerait pas** sont expliqués aussi (« resterait éteint : pièce à 21 °C ≥ 20 °C »). Ce sont souvent eux qu'on veut corriger.
- Une ligne de journal à chaque changement d'avis, pour relire la journée le soir.

## Hors périmètre

- Montrer l'effet d'un équipement en aperçu sur les équipements réellement pilotés (par exemple « la Tesla descendrait de 2 A ») : pas d'encadré sur les cases vertes quand le pilotage agit vraiment.
- Simuler la suite des ordres : rien n'étant exécuté, l'aperçu montre **le prochain coup** dans la situation réelle. Il ne montre pas la cascade qui suivrait (consommateur allumé, puis libération de sa puissance sur Hoymiles, puis démarrage du suivant).
- Prévoir le courant que teslasmartcharge choisirait : il régule seul. L'aperçu montre ce qu'energyManager lui enverrait (mode, priorité, seuil) et ce qu'il ferait autour (charge batterie, onduleur, attente des autres consommateurs).
- Simulateur : inchangé.

## Anti-objectifs

- **Le moindre ordre réel parti à cause de l'aperçu.** Il ne doit jamais rien envoyer : ni commande, ni curseur, ni mode Tesla, ni priorité ou seuil teslasmartcharge, ni alerte Discord, ni question Discord.
- **Modifier la mémoire ou les caches du vrai pilotage** (minuteries, `last_start`, `ecs_done`, `ecs_edf`, `tesla_plug_handled`…). Le vrai pilotage doit se comporter exactement comme sans la fonction.
- **Un encadré qui clignote** d'un cycle à l'autre sans que la situation ait changé. On le lirait comme une hésitation du moteur alors que c'est un artefact de l'aperçu.

## Contraintes

- Jeedom 4.6, PHP 8.2, français uniquement. Le moteur reste **pur** (aucune E/S) et testé par `php tests/engine_test.php`.
- Le démon tourne toutes les 10 à 60 s. Un calcul de plus par cycle est négligeable.
- Les commandes d'action ne doivent jamais être lues par le widget (rappel du correctif 0.11.0).
- Le widget existe en deux versions (dashboard et mobile) qui doivent rester alignées.
- Les équipements existants doivent recevoir les nouvelles commandes à la mise à jour du plugin (`energyManager_update` réenregistre déjà les équipements).

## Approches envisagées

1. **Calcul fantôme dans le démon (retenue)** : à chaque cycle, après la vraie décision, le moteur est appelé une seconde fois, à blanc, comme si tout était piloté (interrupteur vert, tous les voyants verts), avec sa propre mémoire. Rien n'est appliqué. Le résultat est rangé dans des commandes info que le widget écoute. On garde les délais, l'aperçu tourne même quand personne ne regarde, ce qui permet le journal, et ça coûte un appel de plus au moteur pur.
2. **Calcul à la demande depuis le widget** (AJAX, comme le simulateur, avec les vraies mesures) : rien dans le démon. Écartée parce qu'il n'y a pas de mémoire entre deux calculs : les délais seraient faux, donc l'aperçu tromperait justement sur les réactions à juger, et il n'y aurait rien quand personne ne regarde.
3. **Inclure les équipements rouges dans le vrai calcul en jetant leurs ordres** : écartée. Leurs démarrages imaginaires bloqueraient de vrais démarrages (un seul par cycle) et fausseraient la mémoire du vrai pilotage.

L'utilisateur a validé l'approche 1 et le périmètre des deux voyants.

## Conception

### Quand l'aperçu est calculé

Une case affiche l'encadré quand son équipement **n'est pas réellement commandé**, c'est-à-dire quand l'interrupteur général est rouge, **ou** que le mode simulation est actif, **ou** que le voyant de l'équipement est rouge.

*Mon choix : le mode simulation est traité comme l'interrupteur rouge, puisque rien n'est commandé. L'utilisateur y verra l'aperçu partout au lieu de devoir lire le journal.*

Il y a deux sortes de calculs fantômes, chacun répondant à « que se passerait-il si je basculais ce voyant au vert ? » :

- **Passe de base** : équipements **verts seulement**, interrupteur supposé vert. Calculée quand l'interrupteur est rouge ou la simulation active. Elle alimente les cases vertes et l'aperçu des limites.
- **Une passe par équipement rouge** : équipements verts **plus cet équipement seul**, interrupteur supposé vert. Calculée dès que son voyant est rouge, quelle que soit la position de l'interrupteur. Elle n'alimente que la case de cet équipement. Les autres rouges sont absents, car le plugin ne les pilotera pas (décision de l'utilisateur).

Nombre de passes par cycle : 1 + nombre d'équipements rouges au plus. Le moteur est pur et rapide, et le parc compte une dizaine d'équipements. Une passe qui n'est plus nécessaire ne tourne plus ; ses commandes sont vidées et sa mémoire est supprimée.

### Le calcul fantôme (`energyManager.class.php`)

Dans `runCycle()`, y compris dans la branche « interrupteur rouge » qui aujourd'hui sort tôt, pour chaque passe :

1. On reprend la photo `$state` déjà construite (mesures, prévisions, limites, configuration). Aucune relecture.
2. `equips` = les équipements de la passe (voir ci-dessus), comme s'ils étaient pilotés.
3. **Tesla rouge** (dans sa propre passe) : `releaseEquipment()` l'a mise sur « Non actif », que le moteur lit comme `mode = off`. Pour l'aperçu, on la traite comme `engageEquipment()` la laisserait : `tesla_mode = 'Stand-By'`, `mode = 'auto'`, `active = false`, `plug_handled = false`. L'aperçu peut ainsi dire « passerait en Solaire (voiture branchée) ». *Une Tesla mise sur « Non actif » par l'utilisateur lui-même n'est pas distinguable : le même traitement s'applique, et c'est acceptable puisqu'on demande « si je l'activais ».*
4. **Mémoire propre à chaque passe** : caches `energyManager::mem_preview::base` et `energyManager::mem_preview::<id>`, distincts de `energyManager::mem`. Pour éviter le clignotement, elle ne garde **que les minuteries qui mesurent la situation** : `inj_since`, `imp_since`, `inj_any_since`, `tesla_prev_w`, `tesla_off_since`, `ecs_edf`. Elle ne garde jamais les traces des ordres imaginaires : `last_start` et `last_hoy_write` repartent de 0 à chaque cycle, donc l'aperçu répond toujours à « si j'activais maintenant ». `hoy_hidden` est repris de la mémoire réelle quand le vrai pilotage agit (interrupteur vert **et** simulation coupée) : le surplus masqué par la vraie limite existe vraiment. Sinon il vaut 0, car en simulation il ne trace que des réductions imaginaires. `ecs_edf` est gardé : il n'a d'effet que si le ballon chauffe réellement, et il évite un va-et-vient. *Mon choix, principe à respecter ; la liste exacte des champs est à revalider si le moteur en ajoute.*
5. `energyManagerEngine::decide($previewState)`. Ses `actions` et `alerts` sont **ignorées** : seules `info` et la mémoire filtrée sont gardées. Pas de `ecsThermostatWatch`, `ecsAsk`, `syncTesla*`, `checkFeedback` ni `handleAlerts` pour l'aperçu.
6. Recopie dans les commandes (voir plus bas), puis journal.

Quand l'interrupteur est vert, la simulation coupée et tous les voyants verts, rien de tout cela ne tourne.

### Moteur : un avis par équipement (`energyManagerEngine::decide`)

Nouvelle entrée `info['equips']`, indexée par id d'équipement, présente dans **tous** les appels (vrai calcul comme aperçu) :

```
info['equips'][id] = array(
	'verdict' => 'on' | 'off' | 'wait' | 'keep_on' | 'keep_off' | 'tesla' | 'none',
	'text'    => phrase avec ses valeurs,
)
```

| Cas dans `decide()` | verdict | texte (exemple) |
|---|---|---|
| action `equip` `on` | `on` | « surplus 1 450 W ≥ 1 000 W : pièce à 18 °C < 22 °C (consigne 20 + boost solaire) » |
| action `equip` `off` | `off` | « soutirage EDF de 420 W : délestage » |
| ajouté à `$waiting` | `wait` | « surplus 300 W < 700 W » ou « que la Tesla monte en puissance (priorité Tesla) » |
| allumé, pas d'action | `keep_on` | raison `_why` du besoin |
| éteint, pas de besoin | `keep_off` | raison `_why` (« pièce à 21 °C ≥ 20 °C », « pas de soleil », « fenêtre ouverte »…) |
| Tesla | `tesla` | action `tesla_mode` si elle existe (« passerait en Solaire : voiture branchée ») ; sinon un état : « teslasmartcharge régule seul · priorité voiture · retient les autres consommateurs » / « charge : onduleur Victron à 0 W » / « débranchée » / « Stand-By » |
| clim (réservé) ou sécurité (données périmées) | `none` | « Climatisation : pas encore pilotée » / texte de sécurité |

Les textes réutilisent les raisons déjà produites par le moteur, sans le nom de l'équipement que la case affiche déjà. `$waiting` reste inchangé pour le texte global « décision ». Une sortie anticipée sur données périmées ou incohérentes donne `none` avec la raison de sécurité pour chaque équipement reçu.

### Commandes Jeedom

- **Chaque équipement consommateur** : info texte `preview` (« Aperçu si piloté »), créée dans `postSave()`. Valeur lisible telle quelle dans Jeedom (scénarios, historique) : `ALLUMERAIT — surplus 1 450 W ≥ 1 000 W : …`. Mots de tête fixes : ALLUMERAIT, COUPERAIT, ATTENDRAIT, RESTERAIT ALLUMÉ, RESTERAIT ÉTEINT, TESLA, —. Valeur vide quand l'équipement est réellement commandé.
- **Gestionnaire** : info texte `preview_limits` (« Aperçu des limites »). Elle est remplie seulement quand l'interrupteur est rouge ou la simulation active, à partir des actions `hoymiles`, `charge_limit` et `inv_limit` de la **passe de base**, ainsi que de la priorité et du seuil qui seraient envoyés à teslasmartcharge. Exemple : « Hoymiles → 3 200 W (injection 900 W > budget 500 W) · charge → 0 W (priorité Tesla) · onduleur inchangé ». Sinon elle est vide.
- Recopie avec `checkAndUpdateCmd` (pas d'événement si rien ne change).

### Journal

Une ligne au niveau Info **quand le verdict d'un équipement change** (pas quand seuls les chiffres bougent, pour ne pas inonder le journal). Exemple : `[APERÇU] Radiateur bureau : ALLUMERAIT — surplus 1 450 W ≥ 1 000 W : …`. Même règle pour `preview_limits` quand la liste des limites concernées change. Les derniers verdicts sont gardés dans le cache `energyManager::preview_last`.

### Widget (dashboard et mobile)

- `toHtml()` ajoute `preview_id` et `preview` (lecture de la commande **info** seulement) à chaque consommateur, ainsi que `#preview_limits_id#` et `#preview_limits_val#`.
- Le widget s'abonne à `preview` comme il le fait déjà pour `power`, `status` et `piloted`.
- Encadré dans la case, affiché quand la case n'est pas réellement commandée (même règle que le serveur, d'après `act`, `sim` et `piloted` déjà connus du widget) **et** que le texte n'est pas vide :

```
┌ Radiateur bureau ─────── ● ┐
│ 0 W · OFF                   │
│ ┌ Si piloté ──────────────┐ │
│ │ ALLUMERAIT              │ │
│ │ surplus 1 450 W ≥ 1 000 │ │
│ └─────────────────────────┘ │
```

- Couleur du mot de tête : vert pour allumer, rouge pour couper, orange pour attendre, gris pour rester tel quel et neutre pour la Tesla. La phrase est en petit (11 px), coupée à environ 3 lignes, avec le texte complet en infobulle.
- `preview_limits` s'affiche sous la ligne « Limites » quand l'interrupteur est rouge ou la simulation active.

### Tests (`tests/engine_test.php`)

Pour `info['equips']` : allumage sur surplus (`on` avec les valeurs), attente faute de surplus (`wait`), attente de stabilisation, délestage (`off`), pièce chaude (`keep_off`), radiateur allumé qui reste utile (`keep_on`), Tesla à mettre en Solaire (`tesla`), données périmées (`none`), et ballon en attente du soleil prévu (`keep_off` avec le plan).

La partie Jeedom ne peut pas être testée hors Jeedom. Vérification manuelle à décrire dans la doc d'installation : interrupteur rouge, puis un voyant rouge avec le reste vert, puis simulation.

### Documentation et version

Version **0.13.0** : `info.json`, changelog, `index.md` (section « Aperçu si piloté » avec la règle d'affichage et les limites de l'aperçu), `CONCEPTION.md` (principes, feuille de route).

## Décisions de l'utilisateur

- Fonction voulue telle que reformulée ; périmètre : **les deux voyants** (interrupteur général et voyant de chaque équipement).
- Approche : calcul fantôme dans le démon.
- L'aperçu ne compte que les équipements verts, les seuls que le plugin pilotera réellement. Un équipement rouge est montré « s'il était activé seul » (verts + lui).
- Le reste de la conception est validé.

## Mes choix (validés par l'utilisateur)

- Le mode simulation affiche l'aperçu comme l'interrupteur rouge.
- Pas d'encadré sur les cases vertes réellement pilotées. L'effet d'un équipement en aperçu sur les autres n'est pas montré.
- Mémoire de l'aperçu : seulement les minuteries de situation, jamais les traces des ordres imaginaires (anti-clignotement).
- Une Tesla en « Non actif » est vue comme en « Stand-By » dans l'aperçu.
- Journal seulement aux changements de verdict.

## Laissé au développeur

- Le libellé exact des phrases d'état de la Tesla et la troncature à l'écran.
- Le découpage du code de recopie et de journal (nouvelle fonction `mirrorPreview()` ou extension de `mirror()`).
- Le moment exact où vider les commandes d'aperçu quand on repasse en pilotage complet (au cycle suivant suffit).
