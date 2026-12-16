# Energy Manager — conception

Plugin Jeedom (4.6.2, PHP 8.2, français uniquement). Objectif : **ne jamais prélever sur EDF quand le soleil ou la batterie peuvent fournir, ne jamais injecter**, et automatiser les consommateurs pour le confort.

## 1. Installation visée

| Élément | Rôle | Conséquence pour le plugin |
|---|---|---|
| Onduleur-chargeur Victron MultiPlus-II (ESS), piloté par Jeedom en Modbus TCP via un Cerbo GX | Charge la batterie avec le surplus ; sa sortie AC-out alimente un tableau secouru. Le plugin ne change pas le mode ESS. | Leviers : limite de charge, limite onduleur, SOC mini. |
| Mesure réseau | En tête de l'installation (pince de type Shelly EM et/ou capteur de courant du MultiPlus). | La puissance réseau voit toute la production, y compris celle des micro-onduleurs côté réseau. |
| Micro-onduleurs Hoymiles (AhoyDTU) | Derrière le MultiPlus (tableau secouru) et/ou côté réseau (non secouru). | Le surplus des micro-onduleurs côté réseau ne passe pas par le MultiPlus : il part sur le réseau s'il n'est pas consommé. D'où le pilotage des consommateurs et, en tout dernier recours, de la limite Hoymiles. |
| Consommateurs pilotés | Ballon, radiateurs, climatisations, borne de la voiture, de préférence sur le tableau non secouru. | Hors réseau, ils ne sont pas alimentés : le délestage n'a pas à gérer l'îlotage. |
| Batterie | Capacité réglable dans la configuration du plugin. | Sert à la réserve de nuit et au curseur de charge. |
| Abonnement | Puissance souscrite. | Délestage sur soutirage prolongé en place ; délestage selon la somme des puissances pas encore fait. |

## 2. Principes de décision

1. **Données** : si une mesure est périmée (> `stale_age`) ou incohérente, **aucun pilotage** et alerte Discord en boucle.
2. **Batterie d'abord** : le MultiPlus (ESS) charge la batterie avec le surplus. L'injection mesurée (puissance réseau négative) n'apparaît donc que lorsque la limite de charge est atteinte ou la batterie pleine. Le plugin n'intervient que sur cette injection.
3. **Cible de charge** : 100 % ou 95 % (sélecteur du widget). À la cible, la charge est coupée (0 W). Sur 95 %, la marge restante sert de **tampon** : si une injection critique apparaît, la charge est rouverte immédiatement le temps que les consommateurs démarrent.
4. **Tesla** (via teslasmartcharge, qui régule seul : surplus = puissance batterie (charge +) − réseau (soutirage +) + puissance déjà prise par la voiture, paliers de 230 W, de 2 A / 460 W à 32 A / ~7 kW, hausse confirmée 10 s, baisse 60 s, coupure immédiate si la batterie se décharge). energyManager envoie seulement la priorité (`set_priorite_charge` : voiture / maison), le seuil de batterie (`set_seuil_batterie_maison`) et lit `mode_actuel`. **Il ne bride jamais la Tesla en dessous de ce qu'elle peut absorber** : l'injection tolérée sur la limite Hoymiles est limitée au budget de la Tesla (agressivité de l'équipement : 500 / 1000 / 2000 W, 500 W avant le début de la charge) ; sans Tesla active (débranchée, Stand-By, pleine, bloquée) la limite est ramenée à zéro injection. On allume d'abord, puis on libère. Elle revient au maximum dès un soutirage EDF. Priorité Tesla : batterie à 0 W de charge dès que la Tesla est en mode solaire et a de la place ; les autres consommateurs (hors ballon) attendent qu'elle monte (1 min au plus, injection < 1 500 W).
4a. **Réserve de nuit apprise** : consommation de la maison (hors équipements pilotés) intégrée de la tombée du jour (production < 300 W après 17 h) au lever du soleil ; historique des 14 dernières nuits (texte `5.2;4.8;...`), besoin = percentile 75 (6 kWh par défaut avant 3 nuits), réserve = SOC mini + besoin × 1,15 / capacité. Mode Auto par défaut, manuel avec la jauge du widget ; l'origine est affichée dans le widget.
4b. **Pas de décharge de la batterie pour la Tesla** : pendant qu'elle charge (≥ 460 W), la limite onduleur Victron passe à 0 W ; retour au maximum 30 s après l'arrêt ou le débranchement, sauf si une autre raison de garder la batterie demeure (principe 14). teslasmartcharge ne vit déjà que du solaire : son surplus = batterie − réseau + voiture = production − maison, sans la batterie (une marge négative tolère un peu d'EDF).
4c. **Ballon et prévision Solcast** : en heure creuse de l'après-midi, le ballon chauffe sur EDF seulement si le soleil prévu d'ici l'échéance (prévision horaire Solcast ramenée au scénario « plus de nuages », moins le talon) ne couvre pas son besoin (litres × 1,163 × écart à 60 °C), ou à l'heure limite = min(fin HC, échéance) − besoin ÷ puissance. Sinon il attend le soleil et reste délestable. Recalculé à chaque cycle ; plan affiché dans le widget. Sans Solcast (absent, en erreur, prévision de plus de 6 h) : EDF dès que le soleil du moment ne suffit pas.
5. **Consommateurs** (un démarrage par cycle, 30 s de stabilisation) : ordre ballon → pièces par priorité 1 à 3. Un consommateur ne démarre que si le soleil couvre `start_ratio` de sa puissance (100 % par défaut, principe 14). Résistances : pas d'hystérésis ; après une coupure pour décharge de la batterie, 3 min avant de redémarrer.
6. **Délestage** : soutirage ≥ 150 W pendant 30 s, décharge de la batterie ≥ 300 W pendant 60 s sans prêt possible (principe 14), ou plus de soleil → coupe le moins prioritaire alimenté en solaire.
7. **Hoymiles : jamais d'injection au-delà de ce que la Tesla peut absorber.** Injection autorisée = agressivité de l'équipement Tesla (500 / 1000 / 2000 W) tant qu'elle est active et a de la place (500 W seulement avant qu'elle charge) ; sinon **aucune**. La limite est réduite pour ramener l'injection à ce budget, puis libérée à mesure que la consommation suit : paliers de l'agressivité pour la Tesla, puissance exacte d'un consommateur qu'on vient d'allumer, puissance que la batterie peut encore absorber. Soutirage EDF ou réglage manuel de la Tesla à la hausse : limite remise au maximum. Écritures espacées (flash) sauf injection ≥ 500 W.
8. **Ballon, action prioritaire de la journée (sous réserve de la réserve de nuit : SOC projeté au soir ≥ jauge, sinon injection réelle ou HC EDF seulement ; échéance 16 h : OFF + alerte Discord)** : il passe **avant la batterie et avant la Tesla**, quel que soit le SOC. Il démarre dès que le surplus mobilisable (injection + puissance qui part dans la batterie + puissance prise par la Tesla) couvre toute sa puissance (`start_ratio`, 100 % par défaut) ; la batterie et teslasmartcharge s'ajustent ensuite. Minimum 50 °C par défaut (réglable), pas de maximum (thermostat interne). Chauffe solaire en journée ; chauffe EDF en heure creuse de l'après-midi (selon vos plages) uniquement si soleil insuffisant ; quand la consommation retombe à 0 après avoir tourné, le ballon est « terminé » pour la journée (et coupé, option). Si le ballon est encore froid à la fin de l'HC : demande Discord (ask) pour compléter avec EDF hors HC — jamais avec la batterie.
9. **Chauffage / clim solaire** : on profite du soleil en journée pour économiser le soir, quitte à dépasser la consigne (« boost »). Les thermostats existants gèrent le soir. Saison automatique selon la moyenne 24 h des 2 sondes extérieures (chauffage < 15 °C, froid > 24 °C). Les clims suivent le principe 13.
10. **Batterie jamais chargée par EDF.**
11. **Aperçu « si piloté »** : là où le plugin ne commande pas réellement (interrupteur rouge, simulation, voyant rouge), le moteur est appelé à blanc et l'avis de chaque équipement (verdict + raison, `info['equips']`) est affiché dans sa case. Chaque voyant répond à « si je le basculais au vert » : passe de base = équipements verts seuls (interrupteur rouge ou simulation, avec l'aperçu des limites) ; une passe par équipement rouge = verts + lui seul. Chaque passe a sa propre mémoire, réduite aux minuteries de situation (`inj_since`, `imp_since`, `inj_any_since`, `tesla_prev_w`, `tesla_off_since`, `ecs_edf`), jamais les traces de ses ordres imaginaires, pour ne pas clignoter. `hoy_hidden` est repris de la mémoire réelle quand le vrai pilotage agit. Rien n'est jamais appliqué, et la mémoire réelle n'est pas touchée.
12. **Curseur de charge de la batterie** : niveau appliqué = max(choix de l'utilisateur, niveau automatique). Le niveau automatique est le plus faible (faible / moyenne / à fond) dont le SOC projeté à l'heure du soir atteint la réserve de nuit + 5 points ; projection heure par heure sur Solcast pessimiste, talon déduit, ballon servi d'abord avec son besoin appris. Sans prévision horaire : à fond. Il monte tout de suite et redescend après 30 min. Les règles priorité Tesla, cible et tampon critique sont inchangées.

13. **Climatisations** (spec `docs/superpowers/specs/2026-12-09-clim-design.md`) : le plugin ne règle que le mode et la **consigne**, qui sert de robinet (la clim Inverter choisit sa puissance). Ordre de service du surplus : ballon → batterie / Tesla → **clims** → **radiateurs** → limitation Hoymiles en tout dernier recours. Un pas de clim ne libère rien sur la limite Hoymiles : la batterie fait tampon. Un seul geste qui consomme plus par cycle (radiateur ou clim).
    - **Journée d'un groupe** (même unité extérieure, case « équipement global ») : matin après 10 min avec production ≥ talon + 200 W → consigne d'origine mémorisée, consigne de repos (pièce ∓ 1 °C), puis mode ; régulation par pas de 0,5 °C, au plus un toutes les 4 min par groupe, vers le plafond (origine ± confort ++, dans les garde-fous 26 / 20 °C et la plage 16–31 °C) quand ≥ 200 W seraient perdus (injection + surplus masqué par Hoymiles), vers le repos sous soutirage EDF (après 30 s ; radiateurs délestés d'abord), directement au repos au-delà de 1 000 W ; soir après 30 min sous le seuil → consigne d'origine puis Off, pas de redémarrage le jour même.
    - **Sécurité** : réglage manuel (écart de plus de 2 min avec l'ordre envoyé), split déjà allumé au matin, ESP hors ligne → voyant rouge, aucun ordre, une notification par jour ; l'ESP hors ligne interdit la remise au vert ; rien ne monte avec la Tesla en montée ou une sonde de pièce inconnue ou de plus de 30 min ; mode lu hors off/heat/cool = manuel ; conflit de mode dans le groupe = aucun allumage ; voyant rouge, interrupteur rouge ou simulation en pleine journée = consigne d'origine puis Off une seule fois sur les splits allumés par le plugin.
    - **Détection des commandes** : l'équipement désigne l'équipement jMQTT du split ; les commandes sont retrouvées par topic (`…/mode/command` + valeur `heat`/`cool`/`off`, `…/target_temperature/command`, `…/mode/state`, `…/target_temperature/state`, `…/room_temp_jeedom/state` = sonde de décision, `…/status`, facultatives `…/current_temperature/state` et `…/input_power/state`). Commande obligatoire manquante = non pilotable. Nouvelle clim = voyant rouge.
    - **Mémoire** : `mem['clim']`, qui survit à l'interrupteur rouge pour pouvoir remettre la consigne d'origine. Minuteries matin/soir communes ; journée et dernier pas par groupe. La détection d'intervention (lu ≠ envoyé) se fait côté Jeedom, sur les seuls ordres réellement exécutés (jamais en simulation).
    - Le simulateur n'inclut pas les clims.

14. **Soleil direct d'abord, prêt de la batterie, période grise** (spec `docs/superpowers/specs/2026-12-11-mini-ia-design.md`, § 5.1-5.2) : chaque passage par la batterie coûte de l'énergie (rendement aller-retour η, réglage 85 % ou médiane mesurée avec les compteurs du jour ; √η à la charge et à la décharge, compté dans toutes les projections de SOC).
    - **Démarrage** à 100 % de la puissance couverte par le soleil (réglable de 70 à 100 %).
    - **Règle du prêt** : la batterie ne prête à un consommateur que le soleil ne couvre pas que si la nuit reste couverte (SOC projeté au soir ≥ réserve) et que le soleil le lui rendra (prévision pessimiste : au moins le prêt + 1 kWh de soleil perdu d'ici le soir). Jamais pendant qu'une Tesla est active, ni sans mesure de batterie ou sans prévision horaire.
    - **Décharge sans prêt = soutirage** : un consommateur solaire est délesté (radiateurs, puis clims vers le repos, puis ballon) après 60 s de décharge ≥ 300 W ; il redémarre au plus tôt 3 min après.
    - **Chauffe EDF du ballon** (heure creuse, complément validé) : onduleur à 0 W pendant la chauffe, sauf prêt possible (option, activée).
    - **Période grise** : quand le SOC prévu au soir (prévision pessimiste, sinon SOC actuel) est sous la réserve de nuit, onduleur à 0 W en continu ; libération à réserve + 5 points ; réévaluée toutes les 15 min, au plus un changement par heure (option, activée). Entrée seulement entre 6 h et l'heure du soir : la réserve est une cible du soir, et la nuit la batterie descend normalement en dessous.
    - **Arbitrage de l'onduleur** : 0 W s'il y a au moins une raison, dans l'ordre Tesla en charge, chauffe EDF du ballon, période grise ; sinon maximum (30 s après l'arrêt de la Tesla).

15. **Habitudes et plan** (spec § 5.3-5.5 bis) : consommation de la maison hors équipements du plugin apprise une fois par jour sur l'historique de la commande Maison (moins l'historique des équipements), grille 7 jours × 24 heures de médianes sur 5 semaines (3 à 8), case connue dès 3 valeurs, jour retenu à 20 heures mesurées, grille dès 7 jours. Ces habitudes remplacent le talon dans les prévisions du soir (curseur de charge, réserve de nuit du ballon, plan du ballon). Plan heure par heure jusqu'au lendemain 24:00 (soleil pessimiste, habitudes, ballon, batterie avec ses pertes, achats EDF HC/HP, soleil perdu, période grise), recalculé toutes les 15 min et publié dans la commande « Plan » ; le widget en montre un résumé repliable et les courbes. Les équipements que le plugin fait consommer apparaissent au-dessus de la maison, la couleur du flux disant l'origine de l'énergie (soleil, prêt de la batterie, EDF).

16. **Le plugin explique, il n'attend jamais** (spec § 5.6-5.7) : fenêtre de dialogue dans le widget (plan du jour, bilan du soir, explications des décisions notables, imprévus, questions OUI / NON non bloquantes). Les imprévus (consommation anormale, soleil très en dessous de la prévision au point que le plan ne tient plus) envoient un message Discord court, au plus un par sujet et par jour, trois par jour, jamais la nuit. Logique dans la classe pure `energyManagerDialog` ; magasin en cache, commande info « Dialogue » ; les clics du widget passent par une file appliquée par le démon (une seule écriture du magasin).

## 3. Architecture

```
plugin_info/   info.json, install.php, configuration.php, packages.json, icône
3rdparty/      sélecteur d'heure (jquery-clock-timepicker) des plages d'heures creuses
core/class/    energyManager.class.php        eqLogic + cmd + E/S Jeedom : configuration, commandes, widget, clics, démon (démarrage) ;
                                              chargeur à la demande des autres classes (une requête web ne lit que ce dont elle se sert)
               energyManagerCycle.class.php   cycle du démon (lire, décider, appliquer, publier, apprendre) : lu par le démon seulement ;
                                              prolonge energyManager (méthodes protégées partagées), jamais instancié
               energyManagerEngine.class.php  moteur PUR (aucune E/S), testé et simulable
               energyManagerPreview.class.php aperçu « si piloté » PUR : passes fantômes, mémoires, textes, journal
               energyManagerClim.class.php    clims PUR, appelé par le moteur : détection des commandes jMQTT, matin/soir, régulation de consigne, avis, mémoire
               energyManagerHabits.class.php  habitudes PUR : énergie horaire d'une série, grille 7 x 24 de médianes, texte
               energyManagerPlan.class.php    plan PUR : simulation heure par heure jusqu'au lendemain soir, textes du résumé
               energyManagerDialog.class.php  dialogue PUR : messages, explications, bilan, imprévus, limites Discord
               (moteur : chargeLevel/projectEvening pour le curseur de charge, ecsNeed/ecsLearnedNeed/ecsEnergyStep pour le ballon)
core/ajax/     simulateur (moteur sur valeurs saisies)
core/template/ widget powerFlow (dashboard + mobile)
desktop/       page des équipements, simulateur, JS, CSS
docs/          documentation utilisateur (fr_FR) et ce document
tests/         php tests/engine_test.php (moteur), php tests/preview_test.php (aperçu), php tests/charge_test.php (curseur, ballon), php tests/clim_test.php (clims), php tests/jeedom_rules_test.php (règles Jeedom), php tests/habits_test.php (habitudes), php tests/plan_test.php (plan), php tests/dialog_test.php (dialogue), php tests/solar_test.php (heure du soir), php tests/vacation_test.php (vacances), php tests/integration_test.php (classe Jeedom avec une imitation de Jeedom, tests/mock/core.inc.php), node tests/widget_check.js (widget)
```

Équipements : `manager` (un seul, porte le widget et les sélecteurs), `simple` (radiateur), `ecs`, `tesla`, `clim` (un par split).
Démon : cron Jeedom en mode démon, cadence 10/20/30/60 s (sélecteur).
Coût d'un cycle : la configuration du plugin est lue en une requête, la liste des équipements une fois, chaque commande
configurée résolue une fois, et les commandes d'un équipement lues en un lot (au lieu d'une requête par commande publiée).
Ces mémos ne valent que le temps d'un cycle : rien de périmé d'un cycle à l'autre.

## 4. Sécurité

- **Mode simulation activé à l'installation** : tout est calculé et journalisé, rien n'est envoyé.
- **Configuration illisible = simulation forcée** : si la lecture de la configuration échoue, le cycle ne s'exécute qu'en simulation (aucun ordre) et une alerte est envoyée.
- Les lignes `[SIMULATION]` sont journalisées au niveau Info (niveau Debug pour les ordres réels) : régler le niveau de log du plugin en conséquence.
- Chaque ordre Victron / Ahoy est vérifié par son **retour d'information** (alerte si non confirmé). **Configurer les retours de limite est fortement recommandé** : sans eux, la limite « actuelle » n'est connue que par la dernière consigne envoyée.
- La cadence du démon n'est lue qu'au démarrage : le redémarrer après un changement.
- Alertes Discord (webhook) en boucle : donnée périmée/incohérente, injection ≥ 500 W prolongée, injection ≥ 3 000 W, ordre sans retour.

## 5. Feuille de route

Livré (voir le changelog) :

- **v0.1 à v0.3** : structure, configuration, équipements simple/ballon/Tesla, moteur, widget, alertes, plages d'heures creuses multiples, intégration de teslasmartcharge, page de simulation complète.
- **v0.4 à v0.7** : réserve de nuit (apprise sur les 14 dernières nuits, mode Auto ou manuel), échéance du ballon, mention Discord, onduleur Victron à 0 W pendant la charge Tesla, retour à l'état sûr, robustesse des cycles.
- **v0.8 à v0.10** : extinction propre d'un équipement que l'on cesse de piloter, priorités Tesla / Batterie revues avec seuil de SOC réglable, jamais d'injection au-delà de l'agressivité de la Tesla (zéro sans Tesla active).
- **v0.11 à v0.13** : fiabilité du démon, prévisions Solcast pour le ballon, aperçu « si piloté » en direct dans le widget.
- **v0.14** : curseur de charge de la batterie (jamais sous le choix, monté si la réserve de nuit est en danger), énergie du ballon apprise.
- **v0.15** : pilotage des climatisations (tri-split Mitsubishi, ESP32 en jMQTT) par la consigne, module `energyManagerClim`, widget et aperçu.
- **v0.16** : soleil direct d'abord, règle du prêt de la batterie, chauffe EDF du ballon onduleur à 0 W, période grise, rendement de la batterie (première version de la « mini IA », spec `2026-12-11-mini-ia-design.md`).
- **v0.17** : habitudes de consommation, plan jusqu'au lendemain soir, résumé repliable et courbes dans le widget, équipements actifs au-dessus de la maison.
- **v0.18** : fenêtre de dialogue (plan du jour, bilan, explications, imprévus avec message Discord), widget qui tient dans son cadre.
- **v0.19** : les cinq anticipations (chauffe EDF sautée, garde des heures creuses de la nuit décidée par deux simulations du plan, conseil Tesla, absence) et l'apprentissage des réponses (règles, liste et « Oublier » dans la configuration).

À venir :

- Délestage selon la somme des puissances (puissance souscrite), planning de présence et confort/éco par pièce, ouvertures, widget : barre HC/HP, statistiques.
- MeteoFull (températures prévues) pour la clim et les radiateurs, coûts HC/HP, panel.
- Climatisation : le soir, « Off » ou « état d'avant » (remettre l'état d'avant la journée au lieu de couper) ; **apprentissage** de la consommation de la clim selon l'écart de consigne ; simulateur avec clims ; ventilation, ailettes, modes Auto et Déshumidification ; MeteoFull.
- **v1.0** : documentation complète, tests sur Jeedom réel, soumission au market.

## 6. Points ouverts

- Habitudes et prévision du lendemain (0.17) : à vérifier sur un Jeedom réel, la lecture de l'historique (`history::all`) et les noms des commandes Solcast du lendemain (« Prévision J+1 », « Prévision J+1 avec plus de nuages », « Jour 1 entre XXh et YYh »).
- Rendement de la batterie (0.16) : selon les compteurs choisis (côté batterie en continu, ou côté alternatif), la mesure inclut ou non les pertes du chargeur et de l'onduleur ; à confirmer sur une installation réelle.
- Climatisation tri-split : codée en 0.15, à valider sur la clim réelle (consigne de repos pièce ∓ 1 °C : la clim coupe-t-elle bien son compresseur sans s'arrêter ? délai d'écho de l'ESP à confirmer) ; mise en service en simulation d'abord.
- Prévisions : Solcast en place pour le ballon (0.12) ; MeteoFull réservé à la clim et aux radiateurs ; prévision J+1 non utilisée.
- Plugin teslasmartcharge : dépôt https://github.com/PaTiTan/plugin-teslasmartcharge ; energyManager pilote `set_mode` et `set_priorite_charge` et lit `mode_actuel`. Sondes de teslasmartcharge : habitation = Puissance live EDF (soutirage positif), batterie = SOC et puissance, voiture = puissance live Tesla.
- Format exact de la réponse « ask » du plugin Discord : à vérifier sur le Jeedom réel (un bouton « Compléter avec EDF » existe en secours).
- Avant tout déploiement : `php -l` sur chaque fichier, `php tests/engine_test.php`, `php tests/preview_test.php`, `php tests/charge_test.php`, `php tests/clim_test.php`, `php tests/jeedom_rules_test.php`, `php tests/integration_test.php` et `node tests/widget_check.js` (en pratique : tous les `tests/*_test.php`). `tests/integration_test.php` fait tourner des cycles complets de la classe Jeedom avec une imitation de Jeedom (`tests/mock/core.inc.php`, jamais livrée au plugin) : elle couvre les commandes, les caches, le démon et les retours à l'état sûr, mais pas le comportement réel des équipements ; suivre aussi « Vérifier l'aperçu » dans `installation.md` sur le Jeedom réel.
