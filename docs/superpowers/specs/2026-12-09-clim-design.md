# Pilotage des climatisations réversibles — conception

## Intention

Utiliser le surplus solaire dans la climatisation réversible Mitsubishi (tri-split MXZ-3F68VF4, 3 unités intérieures MSZ-AY25VGK dans les chambres de l'étage) au lieu de le perdre par écrêtage. Une clim chauffe (ou refroidit) 3 à 4 fois plus qu'un radiateur pour le même kWh : c'est le meilleur endroit où ranger le soleil de la journée.

Chaque split est piloté par un ESP32-C3 (ESPHome, liaison CN105) relié à Jeedom en MQTT (jMQTT). Le plugin ne commande que le **mode** et la **consigne** ; c'est la clim (Inverter) qui choisit sa puissance. La consigne sert donc de « robinet » : plus elle s'écarte de la température de la pièce, plus la clim consomme.

## Objectifs

- Le matin, allumer les clims en Chaud ou en Froid quand la production dépasse le talon de la maison + une marge ; le soir, remettre la consigne d'origine puis les couper.
- Pendant la journée, monter ou baisser la consigne pas à pas pour absorber le surplus qui serait perdu, sans soutirer sur EDF, jamais au-delà de « consigne d'origine + confort ++ ».
- Respecter l'ordre de priorité entre consommateurs, avec les clims intégrées aux priorités des radiateurs.
- Ne jamais contredire quelqu'un qui règle la clim à la main, ne jamais commander un ESP hors ligne.
- L'aperçu « si piloté » et le widget couvrent les clims.

## Hors périmètre

- **Apprentissage** de la consommation selon l'écart de consigne : plus tard. La régulation pas à pas sur le surplus mesuré n'en a pas besoin.
- Le soir, **remettre l'état d'avant au lieu de couper** : à étudier plus tard (feuille de route).
- Ventilation, ailettes, modes Auto et Déshumidification, prévisions MeteoFull.
- **Curseur de charge de la batterie** (faible / moyenne / à fond) : projet séparé, conçu puis **codé avant** celui-ci. Les clims prennent la part de surplus que les règles de batterie du moment leur laissent.

## Anti-objectifs

- Du **yo-yo** sur le compresseur (marche/arrêt rapprochés, consigne qui oscille à chaque cycle).
- Contredire un réglage fait à la main, ou couper le soir une clim que quelqu'un utilise.
- Une chambre surchauffée ou glacée (consigne hors des garde-fous).
- Des splits du même groupe dans des modes opposés : l'unité extérieure ne peut pas chauffer et refroidir à la fois.
- Un ordre envoyé à un ESP hors ligne.
- Des clims qui prennent du surplus à la batterie ou à la Tesla contre les règles actuelles.

## Contraintes

- Commandes jMQTT de chaque split (topics `esphome/<nom>/…`) : actions Mode Off / Chaud / Froid (`mode/command` : `off`, `heat`, `cool`), Consigne (curseur 16 à 31 °C, `target_temperature/command`) ; infos Mode (`mode/state`), Consigne état (`target_temperature/state`), Température clim (`current_temperature/state`), Température pièce Jeedom (`room_temp_jeedom/state`, la sonde Jeedom renvoyée à l'ESP), Puissance (`input_power/state`, en W), Disponibilité (`status` : `online` / `offline`).
- La puissance mesurée est celle de l'**unité extérieure**, la même dans les 3 équipements.
- L'Inverter met plusieurs minutes à réagir à un changement de consigne ; la batterie absorbe les écarts pendant ce temps.
- Jeedom 4.6, PHP 8.2, français. Moteur pur testé hors Jeedom (`php tests/…`). Widget en deux versions (dashboard, mobile) identiques. Le widget ne lit que des commandes info.

## Approches envisagées

1. **Module pur séparé appelé par le moteur (retenue)** : `energyManagerClim` reçoit le surplus restant après le ballon, la batterie, la Tesla et les radiateurs plus prioritaires, et rend ses ordres et sa mémoire. Testable hors Jeedom ; l'aperçu le couvre sans travail en plus ; l'apprentissage s'y greffera.
2. **Tout dans `energyManagerEngine::decide()`** : moins de fichiers, mais le moteur (≈ 750 lignes) mélangerait marche/arrêt et régulation lente ; plus dur à tester et à faire évoluer.
3. **Régulation dans le démon hors du moteur** (comme teslasmartcharge chez lui) : écartée, non testable ici et aveugle aux priorités, au délestage et à l'aperçu.

L'utilisateur a laissé le choix ; approche 1 retenue.

## Conception

### Équipement clim (page de configuration)

Le type « Climatisation » remplace l'entrée réservée « tri-split (à venir) ». Un équipement par split.

- **Équipement jMQTT du split** (révision du 2026-12-10) : l'utilisateur choisit seulement l'équipement jMQTT ; le plugin retrouve ses commandes par leur **topic** (et, pour les modes, la valeur envoyée), d'après le modèle jMQTT appliqué à tous les ESP : actions `…/mode/command` = `heat` / `cool` / `off`, curseur `…/target_temperature/command` (16 à 31 °C, pas de 0,5) ; infos `…/mode/state`, `…/target_temperature/state`, `…/room_temp_jeedom/state` (**sonde de décision**), `…/current_temperature/state` (affichée), `…/input_power/state`, `…/status`. Les commandes sont recherchées à chaque cycle. La page affiche ce qui a été trouvé ; s'il manque une commande obligatoire (toutes sauf température clim et puissance), l'équipement reste non pilotable (voyant rouge, remise au vert refusée avec la liste).
- **Commandes créées sur la clim** : communes (Puissance, Statut, Mode, Dernière décision, Aperçu si piloté, Piloté, Piloté ON/OFF), **sans** Mode auto / Forcé ON / Inactif ; propres : Confort ++ (info + curseur), Mi-saison (info + actions Chaud/Froid), Consigne, Température pièce, Consigne d'origine, Plafond du jour. Puissance d'un groupe global : sur la première clim du groupe seulement, 0 W sur les autres (pas de double compte).
- Mode lu `heat_cool`, `dry` ou `fan_only` : réglage manuel.
- **Équipement global** (case à cocher) : « la puissance mesurée est celle de l'unité extérieure, commune à toutes les clims cochées ». Cochée : les clims cochées forment **un groupe** (même unité extérieure) ; leur puissance n'est comptée qu'une fois et leur mode est commun. Décochée : la clim est seule, avec sa propre puissance.
- **Confort ++** : 0 à 10 °C, curseur, défaut 5 °C. Aussi exposé en commandes Jeedom (info + action curseur) pour le régler depuis un scénario ou le dashboard.
- **Garde-fous**, affichés et réglables : consigne maximale en Chaud **26 °C**, minimale en Froid **20 °C**.
- **Priorité** 1 à 3 entre clims, défaut **1** (les clims passent toujours avant les radiateurs, voir plus bas).

### Mode : saison et mi-saison

- Saison de chauffe (moyenne extérieure sur 24 h < 15 °C) : **Chaud**. Saison froide (> 24 °C) : **Froid**.
- Mi-saison : un **commutateur Chaud/Froid sur la case clim du widget**. Il est commun au groupe : le basculer sur une clim globale le bascule sur toutes. Il est mémorisé et ne sert qu'en mi-saison ; hors mi-saison, la case montre le mode imposé par la saison.
- Une clim seule (non globale) a son propre commutateur.

### La journée d'une clim

États par split : **ARRÊT** → **RÉGULATION** → **ARRÊT**.

1. **Matin** : production PV ≥ talon (réglage existant, 400 W) + **marge clim** (nouveau réglage, 200 W) pendant **10 min** sans interruption → pour chaque split du groupe dont le voyant est vert et l'ESP en ligne :
   - mémoriser la **consigne d'origine** (info Consigne) ;
   - envoyer la **consigne de repos** (1 °C sous la température de la pièce en Chaud, 1 °C au-dessus en Froid), puis le mode (Chaud ou Froid). La consigne part d'abord, pour que la clim ne démarre pas sur une ancienne consigne haute.
2. **Journée** : régulation (ci-dessous).
3. **Soir** : production < talon + marge pendant **30 min** sans interruption (un nuage passe en général plus vite) → pour chaque split que le plugin a allumé aujourd'hui : remettre la consigne d'origine, puis Off. Il ne rallume pas avant le matin suivant.

Un split **déjà allumé au moment du démarrage du matin** est considéré comme utilisé par quelqu'un : le plugin le traite comme une intervention manuelle (voir plus bas) et n'y touche pas.

Un split dont le voyant est **remis au vert pendant la journée** (groupe déjà démarré) suit la même séquence que le matin au cycle suivant : consigne d'origine mémorisée, consigne de repos, mode.

Une clim est considérée **allumée** quand son info Mode n'est pas `off` (la puissance ne sert pas à le savoir : elle est commune au groupe).

### Régulation de la consigne

- **Plafond** : consigne d'origine + confort ++ en Chaud (18 + 5 = 23 °C), consigne d'origine − confort ++ en Froid. Il est figé pour la journée, borné par les garde-fous et par la plage de l'ESP (16 à 31 °C).
- **Plancher** : consigne de repos (pièce − 1 °C en Chaud, + 1 °C en Froid), recalculée à chaque pas.
- **Un pas toutes les 4 min au plus par groupe**, de **0,5 °C** :
  - **monter** (vers le plafond) si du surplus est encore perdu : injection + surplus masqué par la limite Hoymiles ≥ **200 W**. Le premier pas depuis le repos va directement à « température de la pièce arrondie au 0,5 °C supérieur + 0,5 °C », pour que la clim démarre vraiment. On monte le split **le plus prioritaire** qui n'est pas au plafond ;
  - **baisser** (vers le plancher) si le soutirage EDF dépasse le seuil de délestage existant (150 W) : on baisse le split **le moins prioritaire** qui n'est pas au repos. Au-delà de **1 000 W** de soutirage, ce split revient directement au repos sans attendre le pas suivant.
- Rien ne monte tant que la Tesla prioritaire monte en puissance (même règle que les radiateurs, `teslaHolds`), ni tant que la température de la pièce est inconnue ou périmée.
- La surface « surplus » est la même que pour les radiateurs : injection + surplus masqué par Hoymiles. La batterie et la Tesla gardent donc leur priorité actuelle.

### Priorités avec les radiateurs

Règle de l'utilisateur : **consommer le surplus d'abord ; limiter les micro-onduleurs Hoymiles (AhoyDTU) seulement en tout dernier recours**, quand plus aucun consommateur ne peut le prendre. Les **radiateurs**, gros consommateurs à puissance connue, sont **toujours en dernier** : ils servent à ne jamais donner de puissance à EDF quand tout le reste est servi.

Ordre de service du surplus : ballon → batterie et Tesla (règles actuelles) → **clims** → **radiateurs** → limitation Hoymiles. La priorité 1 à 3 classe les clims entre elles, et les radiateurs entre eux ; elle ne fait jamais passer un radiateur avant une clim.

- Un radiateur ne démarre que si toutes les clims pilotées (voyant vert, ESP en ligne, journée démarrée) sont à leur plafond, ou s'il n'y en a aucune.
- Délestage : les radiateurs d'abord, puis les clims (la moins prioritaire baisse en premier).
- Un seul geste qui consomme plus par cycle : soit un radiateur démarre, soit une clim monte d'un pas, jamais les deux (sinon le même surplus serait compté deux fois). La règle existante « un démarrage par cycle, 30 s de stabilisation » s'applique aussi à la montée d'une clim.

### Interventions et sécurité

- **Quelqu'un touche la clim** : si le mode ou la consigne lus diffèrent de ce que le plugin a envoyé pendant plus de **2 min** (délai d'écho ESPHome), le voyant du split passe au **rouge** (non piloté), sans aucun ordre. Une ligne dans le journal et une notification de niveau information. Le soir, il n'est pas coupé.
- **ESP hors ligne** (Disponibilité ≠ `online`) : aucun ordre ; le voyant passe au rouge et **ne peut pas être remis au vert** tant que l'ESP est hors ligne (le clic est refusé avec un message). Une alerte au passage hors ligne, une autre au retour (« de nouveau en ligne : réactivez le voyant »). Le voyant reste rouge au retour : c'est l'utilisateur qui le remet au vert.
- **Voyant mis au rouge par l'utilisateur** (clic) : si le plugin a allumé le split aujourd'hui, consigne d'origine puis Off, comme le soir.
- **Interrupteur général rouge ou simulation** : rien n'est envoyé (comme pour les autres équipements) ; l'aperçu montre ce qui se passerait. **Au passage** de l'interrupteur au rouge ou en simulation, en pleine journée, les splits que le plugin a allumés aujourd'hui reçoivent une dernière fois la consigne d'origine puis Off, comme le soir et comme les limites remises au maximum (`safeState`, `restoreLimits`). Sinon une clim resterait toute la nuit à une consigne de « confort ++ ».
- **Température de la pièce inconnue ou de plus de 30 min** : pas de montée ; la clim reste où elle est (une baisse reste possible).
- **Conflit de mode** : si un split du groupe tourne dans le mode opposé (réglé à la main), le plugin n'allume pas les autres et le dit dans l'aperçu.
- **Bornes** : aucune consigne envoyée hors de [16 ; 31] °C ni au-delà des garde-fous.

### Module `energyManagerClim` (pur)

- Appelé par `energyManagerEngine::decide()` dans la section des consommateurs, au rang de priorité des clims.
- Entrées : les clims du cycle (mode, consigne, températures, puissance, en ligne, groupe, voyant), le contexte (heure, PV, talon, marge, surplus disponible, soutirage, `teslaHolds`, saison, mode de mi-saison, réglages) et sa mémoire.
- Sorties : actions `clim_setpoint` (id, valeur, raison) et `clim_mode` (id, `heat`/`cool`/`off`, raison), avis par split pour `info['equips']`, mémoire (consigne d'origine et plafond par split, dernière consigne et dernier mode envoyés, heure du dernier pas par groupe, minuteries matin/soir, splits allumés aujourd'hui).
- La mémoire de ce module fait partie de la mémoire du moteur. L'aperçu « si piloté » la filtre comme les autres : il garde les minuteries matin/soir, mais pas les traces de ses propres ordres imaginaires.

### Côté Jeedom (`energyManager.class.php`)

- `buildEquips()` lit les commandes clim ; pour un groupe global, la puissance est lue une fois.
- `applyAction()` applique `clim_setpoint` (curseur) et `clim_mode` (commande du mode), mémorise la dernière valeur envoyée (détection d'intervention) et écrit la raison dans « Dernière décision ».
- Détection d'intervention et d'ESP hors ligne, passage du voyant au rouge, refus du clic vert pendant la panne, alertes.
- Commandes nouvelles de l'équipement clim : confort ++ (info + curseur), mode de mi-saison (info + 2 actions).

### Aperçu « si piloté »

Nouveaux mots de tête : **MONTERAIT** (consigne vers X °C) et **BAISSERAIT**, en plus d'ALLUMERAIT (en Chaud/Froid), COUPERAIT, RESTERAIT… Exemple : « MONTERAIT — consigne 21,5 °C (plafond 23) : 600 W perdus ».

### Widget

Case clim : nom, mode et consigne (« Chaud 21,5 °C · pièce 19,3 °C »), voyant, commutateur Chaud/Froid en mi-saison. La puissance d'un groupe global est affichée **une seule fois** (sur la première case du groupe : « unité ext. 850 W »), les autres cases du groupe indiquant « puissance commune ».

### Réglages généraux (configuration du plugin)

Marge clim 200 W, délai de démarrage 10 min, délai d'arrêt 30 min, intervalle entre pas 4 min, pas 0,5 °C, surplus pour monter 200 W, soutirage pour revenir au repos 1 000 W.

### Tests

Module clim : démarrage après 10 min au-dessus du talon + marge (pas avant), nuage de moins de 30 min sans arrêt, arrêt du soir (consigne d'origine puis Off), montée sur surplus, baisse sur soutirage, retour au repos au-delà de 1 000 W, plafond et garde-fous, un pas toutes les 4 min par groupe, ordre de priorité entre splits, Tesla prioritaire, radiateur bloqué tant que les clims pilotées ne sont pas au plafond, délestage des radiateurs avant les clims, mi-saison selon le commutateur, conflit de mode, ESP hors ligne, split touché, température inconnue, split déjà allumé le matin. Aperçu : nouveaux verdicts. Widget : case clim, puissance de groupe affichée une fois, commutateur en mi-saison.

### Documentation et version

Version suivante après celle du curseur de batterie. Changelog, `index.md` (section Climatisation : principe, journée type, réglages, interventions), `installation.md` (configuration d'un split jMQTT, vérification pas à pas en simulation), `CONCEPTION.md` (principe, architecture, feuille de route : « soir : Off ou état d'avant », apprentissage).

## Décisions de l'utilisateur

- Allumage quand la production dépasse le talon + une petite marge ; arrêt le soir dans les mêmes conditions ; le soir, consigne d'origine remise puis **Off systématique** (option « état d'avant » à étudier plus tard).
- Pilotage de la consommation par la **consigne**, avec un réglage **confort ++** de 0 à 10 °C.
- **Plafond = consigne d'origine + confort ++** (− en Froid).
- Case **« équipement global »** : puissance de l'unité extérieure commune, comptée une fois.
- Les deux sondes sont dans l'équipement (clim au plafond, Jeedom à 1 m).
- **Intervention manuelle → équipement désactivé** (voyant rouge).
- **Garde-fous** acceptés, valeurs affichées dans l'équipement.
- **Mi-saison** : piloté si activé, mode choisi par un **commutateur Chaud/Froid** dans le widget, commun aux splits du tri-split.
- **ESP hors ligne** : désactivé, non activable, utilisateur prévenu.
- Un ordre de priorité entre consommateurs (hors ballon).
- Ordre des travaux : conception clim, puis conception du curseur de batterie, **code du curseur de batterie en premier**.
- **La fiabilité avant tout.**
- **Radiateurs toujours en dernier** (après les clims) ; **limitation Hoymiles en tout dernier recours**, seulement quand aucun consommateur ne peut prendre le surplus.
- Les choix ci-dessous sont acceptés pour le moment.

## Mes choix (acceptés par l'utilisateur pour le moment)

- Régulation pas à pas sur le surplus mesuré, au lieu d'un apprentissage préalable.
- Consigne de repos = pièce − 1 °C (Chaud) / + 1 °C (Froid) : la clim coupe son compresseur sans s'arrêter. *À vérifier sur la clim réelle.*
- Décisions sur la **sonde Jeedom** (celle que l'ESP reçoit) ; la sonde de la clim est seulement affichée.
- Délais : 10 min au-dessus du seuil pour démarrer, 30 min en dessous pour arrêter, un pas de 0,5 °C toutes les 4 min par groupe ; marge 200 W ; montée dès 200 W de surplus perdu ; retour au repos au-delà de 1 000 W de soutirage.
- Garde-fous par défaut : 26 °C en Chaud, 20 °C en Froid. Confort ++ par défaut : 5 °C.
- Priorité par défaut des clims : 1.
- Un split déjà allumé le matin est traité comme une intervention manuelle.
- Au retour en ligne d'un ESP, le voyant reste rouge jusqu'à ce que l'utilisateur le réactive.
- Conflit de mode dans le groupe : les autres splits ne sont pas allumés.
- Interrupteur rouge ou simulation activés en pleine journée : consigne d'origine puis Off une dernière fois sur les splits allumés par le plugin.
- Un seul geste « qui consomme plus » par cycle, radiateur ou clim.
- Sonde de pièce considérée périmée au-delà de 30 min.

## Laissé au développeur

- Le découpage exact des fonctions du module et le format de sa mémoire.
- La façon d'arrondir la consigne au 0,5 °C et d'écrire les phrases des avis.
- La mise en page de la case clim, dans le style des cases existantes.
