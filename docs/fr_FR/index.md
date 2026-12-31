# Plugin Energy Manager

## Présentation

Energy Manager pilote l'autoconsommation de votre installation : onduleur-chargeur Victron MultiPlus-II, micro-onduleurs Hoymiles (via AhoyDTU), ballon d'eau chaude, radiateurs et recharge Tesla (plugin teslasmartcharge). Il décide, toutes les 10 à 60 secondes, quels consommateurs allumer pour ne rien injecter sur le réseau et ne rien gaspiller.

> **Le plugin démarre en mode simulation** : il calcule et journalise ses décisions sans rien commander. Désactivez la simulation seulement après avoir vérifié le journal.

## Configuration du plugin

Menu **Plugins → Énergie → Energy Manager → Configuration**.

- **Sécurité et fonctionnement** : mode simulation, cadence de décision (**redémarrez le démon après un changement de cadence** : elle n'est lue qu'au démarrage), âge maximal d'une mesure (le SOC batterie n'est pas contrôlé en âge par défaut), production solaire minimale et soutirage déclenchant le délestage.
  - Si la configuration du plugin ne peut pas être lue (erreur de base de données), le cycle est **forcé en simulation** (aucun ordre n'est envoyé) et une alerte est envoyée.
- **Alertes** : commande de message Jeedom (plugin Discord) ou URL de webhook Discord (alertes horodatées, répétées en boucle), commande de message avec « ask » du plugin Discord.
- **Semaines d'habitudes** (section Batterie) : nombre de semaines d'historique de la commande Maison utilisées pour apprendre la consommation habituelle (5 par défaut). **La commande Maison doit être historisée.**
- **Soleil direct et batterie** : part de la puissance d'un consommateur que le soleil doit couvrir pour le démarrer (100 %), décharge de la batterie qui déclenche le délestage (300 W pendant 60 s), attente avant de redémarrer un consommateur coupé pour décharge (3 min), marge d'énergie « perdue sinon » pour un prêt (1 kWh), rendement aller-retour de la batterie (85 %), et deux options activées par défaut : onduleur à 0 W pendant la chauffe EDF du ballon, période grise. Voir **Soleil direct et batterie** plus bas.
- **Mesures** : puissance réseau (positive = soutirage EDF, négative = injection), production PV, batterie (puissance et SOC), maison. Les **compteurs d'énergie du jour** (kWh produits, achetés à EDF, consommés par la maison, chargés et déchargés par la batterie ; remis à zéro à minuit) s'affichent sur le schéma, et ceux de la batterie servent à mesurer son rendement (voir **Énergie du jour sur le schéma**).
- **Victron** : pour chaque levier (charge batterie, onduleur) une commande d'**ordre** et une commande de **retour**. Un ordre non confirmé par son retour déclenche une alerte. **Configurez absolument les retours** de limite (charge batterie, onduleur) : sans eux, le plugin ne connaît que sa dernière consigne envoyée et ne peut pas vérifier que l'ordre a été appliqué.
- **Hoymiles** : curseur de limitation (ordre et retour). Même recommandation : configurez le retour de limite d'AhoyDTU pour que la limite réellement appliquée soit connue.
- **Températures** : deux sondes extérieures (la présence des parents est réservée pour une version future).
- **Tarification** : plages d'heures creuses ajoutées avec le bouton **Ajouter une plage** et un sélecteur d'heure. Le reste du temps est en heures pleines. teslasmartcharge peut reprendre ces plages. Les **prix du kWh** (heures creuses et heures pleines) servent au bilan : il faut les deux pour obtenir les euros (voir **Bilan et prudence apprise**).
- **Climatisations** : marge au-dessus du talon (200 W), délai de démarrage du matin (10 min), délai d'arrêt du soir (30 min), délai entre deux pas de consigne (4 min), pas de consigne (0,5 °C), surplus perdu pour monter d'un pas (200 W), soutirage EDF ramenant la clim au repos (1 000 W). Les délais se saisissent en minutes.
- **Soleil (lever et coucher)** : deux commandes info donnant l'heure du lever et du coucher du soleil (8:41, 8h41, 841, 0841 ou horodatage Unix), utilisées pour le fond de ciel du graphique « Journée prévue ». Facultatif : sans elles, le fond reste uni.
- **Audit et journal** : journal détaillé (une ligne par cycle, 7 jours sur le serveur) et envoi quotidien vers un dépôt GitHub privé, avec un bouton **Envoyer maintenant**. Voir **Journal détaillé et envoi vers GitHub** plus bas.
- **Prévisions** : ID de l'équipement du plugin Solcast (bouton de sélection). Ses commandes sont retrouvées par leur nom (« Prévision J+0 », « Prévision J+0 avec plus de nuages », « Jour 0 entre 14h et 15h »…) : ne pas les renommer. En heure creuse de l'après-midi, le ballon attend le soleil si la prévision pessimiste couvre son besoin avant l'échéance, et bascule sur EDF au plus tard à l'heure qui permet de finir ; le plan est affiché dans l'info « Plan du ballon ». Sans Solcast, une commande donnant les kWh restants du jour peut servir à la réserve de nuit.

## Équipements

Chaque consommateur géré est un équipement du plugin.

| Type | Rôle |
|---|---|
| Consommateur simple | Radiateur piloté par un Shelly (ON/OFF), pièce avec sonde, consigne, priorité 1 à 3, capteur d'ouverture |
| Ballon d'eau chaude | Action prioritaire de la journée : passe avant la batterie et la Tesla dès que le surplus mobilisable (injection + charge batterie + Tesla) couvre toute sa puissance (réglable), **quel que soit le niveau de la batterie et l'heure** tant que sa chauffe minimale du jour n'est pas atteinte. Quand le solaire ne suffit plus (nuage), la batterie ne le complète que dans les limites d'un **prêt** calculé par le plugin : SOC minimal et puissance maximale, d'après la prévision Solcast pessimiste jusqu'au soir (nuit couverte : on peut descendre jusqu'à la réserve moins la marge, à la puissance du ballon ; nuit non couverte : pas sous la réserve, et seulement la puissance que le soleil perdu sinon rembourse ; sans prévision : aucun prêt). Hors limites, le ballon est coupé après le délai de décharge. Deux plafonds manuels (0 = calcul seul) existent dans la configuration. En heure creuse d'après-midi, si le soleil ne suffit pas, EDF le chauffe jusqu'à ce que son thermostat coupe. **Règle : une chauffe en cours pendant l'heure creuse de l'après-midi n'est jamais coupée avant le thermostat** (consommation retombée à zéro), qu'elle ait commencé sur EDF ou au soleil, même si l'eau a déjà atteint son minimum, même à l'heure limite, et sans délestage ; la batterie reste gardée (onduleur à 0 W) sauf prêt possible. Seul le **retour en heures pleines** (fin de la plage d'heures creuses, par exemple 16 h 20) l'arrête, sauf si le soleil la porte déjà (ni soutirage, ni décharge de la batterie) ; l'ordre donne la raison « retour en heures pleines ». En heures pleines, une chauffe solaire reste délestable quand le soleil s'en va (pour ne pas acheter d'EDF en heures pleines). Hors heure creuse, le ballon ne chauffe **qu'au soleil**, à n'importe quelle heure de jour, y compris après l'heure limite. Une chauffe coupée par manque de soleil **avant le thermostat reprend** à la prochaine éclaircie, sinon à l'heure creuse de l'après-midi, même si l'eau a déjà passé son minimum. Non chaud à l'heure limite (16 h) : alerte Discord ; ensuite plus de chauffe EDF lancée, seulement le soleil (et la chauffe en cours en heure creuse continue jusqu'au thermostat ou au retour en heures pleines). Minimum 50 °C par défaut (réglable ; 53 °C par exemple). **Une seule chauffe par jour** : quand le thermostat interne a coupé, le plugin passe le ballon inactif et ne le rechauffe plus jusqu'au lendemain, même si l'eau refroidit. Une eau déjà au minimum le matin (chaleur de la veille, à partir de 6 h) ne déclenche pas de chauffe ; pas d'alerte d'échéance non plus. |
| Tesla | Passe teslasmartcharge en mode Solaire dès que la voiture est branchée (une fois par branchement, détection automatique via le plugin Tesla), et envoie la priorité (voiture ou maison) et le seuil de batterie. Stand-By = voiture débranchée, géré par teslasmartcharge. Réglage d'**agressivité** : Petite (paliers de 500 W), Moyenne (1000 W) ou Grande (2000 W) = puissance libérée à la fois sur la limite des micro-onduleurs une fois la charge en cours (500 W seulement avant le début de la charge). |
| Climatisation | Un équipement par split (équipement jMQTT de l'ESP32). Le plugin règle le mode et la consigne : voir la section **Climatisation** |
| Gestionnaire | Un seul : porte le widget powerFlow et les sélecteurs |

Les consommateurs simples (radiateurs, ballon) ont trois modes : **auto**, **forcé ON**, **inactif**. Une clim n'a pas ces modes : son voyant suffit (voir plus bas). La Tesla n'a que deux modes côté energyManager : **Solaire** (piloté) ou **Non actif** (teslasmartcharge ne fait plus rien ; ce bouton n'arrête pas la charge en cours : pour l'arrêter proprement, passez le voyant de pilotage de la Tesla au rouge, ce qui envoie Stand-By puis Non actif).

## Widget

Le widget du gestionnaire reprend le principe du powerFlow : solaire, réseau, MultiPlus, maison, batterie, consommateurs, avec flux animés dont l'épaisseur suit la puissance. Sélecteurs : priorité Tesla ou batterie, cible de charge 95 % ou 100 %, simulation, mode Prévision / Instantané, vacances, et le curseur de charge de la batterie (voir plus bas).

- **Valeurs en direct** : les watts du solaire, du réseau (EDF), de la batterie, le SOC et la maison s'affichent dès que la mesure change, sans attendre le cycle du plugin (10 s par défaut) : le widget s'abonne directement aux commandes choisies comme sources. Le pilotage ne change pas : le plugin décide toujours à chaque cycle. Ce qu'il calcule (bulles de répartition, décision, plan, kWh du jour et flèches) est mis à jour à chaque cycle, d'où un petit décalage possible de quelques secondes avec les watts.
- **Batterie en jauge** : le niveau de charge teinte la case et remplit une barre, avec trois repères : la **réserve de nuit** (trait ambre), la **cible** (trait blanc) et le niveau prévu **au soir** (cercle, d'après le plan). La barre passe à l'ambre sous la réserve. À gauche, l'énergie du jour : flèche rouge ▲ chargée, verte ▼ déchargée (les mots sont dans l'infobulle). Un repère ou un compteur inconnu n'affiche rien, jamais un faux 0.
- **Case Solaire** : elle se remplit de jaune pâle, comme la case Batterie, selon la puissance solaire du moment ; le maximum est la limite solaire maximale connue du plugin (sans elle, pas de remplissage).

- **Curseur de seuil (priorité Batterie)** : avec la priorité Batterie, la batterie se charge à pleine puissance jusqu'à ce SOC, puis la Tesla passe d'abord. Le seuil est aussi envoyé à teslasmartcharge (`set_seuil_batterie_maison`).
- **Réserve de nuit** : une jauge règle le SOC à laisser au soir. Le bouton **Auto** la fait calculer par le plugin d'après la consommation de nuit mesurée (percentile 75 des 14 dernières nuits, 6 kWh tant que 3 nuits n'ont pas été mesurées) ; le bouton bascule entre automatique et manuel, et la jauge n'est utilisable qu'en manuel. Le texte sous les boutons indique l'origine de la valeur.

Un **interrupteur rouge/vert** en haut active ou coupe tout le pilotage, et chaque consommateur a son propre voyant (vert = piloté par le plugin, rouge = ignoré). La case du ballon est décrite plus bas (**Case du ballon**).

## Curseur de charge de la batterie

À droite de l'encadré batterie, un curseur vertical à trois positions règle la puissance de charge de la batterie : **fond** (en haut, charge maximale, 3 680 W par défaut), **moy.** (2 500 W) et **faible** (en bas, 1 000 W). Les deux derniers se règlent dans la configuration du plugin.

- Tu peux **cliquer** sur un cran ou **glisser** (souris ou doigt) : le repère suit, et l'ordre ne part qu'au relâchement, une seule fois. Une valeur reçue du plugin pendant un glissement est ignorée.
- Le curseur est rempli jusqu'au cran réellement **appliqué** par le plugin ; un repère blanc marque ton **choix**, et « auto ↑ » s'affiche quand le plugin a monté le cran.
- Le plugin ne descend **jamais** sous ton choix. Il peut le **monter** (« auto ↑ ») si la batterie risque de ne pas avoir sa réserve de nuit à l'heure du soir : il projette, heure par heure, la prévision Solcast pessimiste (« plus de nuages »), moins le talon de la maison, moins ce que prendra le ballon, et garde le cran le plus faible qui atteint la réserve + 5 points. La raison est affichée en infobulle et sous le widget, par exemple « auto ↑ moyenne : faible insuffisante : 49 % prévus à 19h00 < 55 % ».
- Sans prévision Solcast horaire (absente, en erreur ou trop ancienne) : à fond, par sécurité.
- Un cran monté redescend vers ton choix seulement quand le cran inférieur suffit depuis 30 min.
- La marge laissée par le curseur est pour les autres consommateurs : si aucun ne veut du surplus (ballon chaud, pièces à température, pas de Tesla en solaire), la batterie le prend à fond plutôt que de laisser écrêter les micro-onduleurs Hoymiles, qui restent le tout dernier recours.
- Les autres règles de la batterie s'appliquent comme avant : en priorité Tesla, la batterie ne charge pas pendant que la Tesla charge ; à la cible (95 ou 100 %), elle s'arrête ; un surplus critique peut toujours être absorbé à fond.

Le **besoin du ballon** utilisé dans ce calcul (et dans son plan Solcast) est appris : à chaque chauffe complète, le plugin note l'énergie consommée jusqu'à la coupure du thermostat et les températures de l'eau. Tant qu'il n'a pas 3 chauffes complètes, il utilise l'estimation théorique (litres × 1,163 × écart à la température nominale). Chaque chauffe complète est écrite dans le journal (niveau Info).

## Limites réglables à la souris

L'encadré **Limites**, en bas à droite du widget, montre trois barres : **solaire** (limite des micro-onduleurs Hoymiles), **charge** et **décharge** (limite de l'onduleur) de la batterie. Chaque barre indique la valeur actuelle sur le maximum de la configuration (sans maximum connu, elle reste vide) et se règle comme un **curseur** : la valeur suit la souris pendant le glissement et ne part qu'au relâchement, une seule fois.

- À droite de chaque barre, un **voyant** : **vert**, le plugin pilote la limite ; **rouge**, la valeur que tu as choisie est un **plafond manuel**. Elle part tout de suite à l'appareil (même en simulation ou pilotage désactivé), puis le plugin continue de décider mais n'envoie jamais plus que ce plafond. **Onduleur (décharge)** : ta valeur est aussi plus forte que la garde de la batterie (période grise, plancher en vacances) ; la batterie sert la maison à cette puissance jusqu'au **SOC mini**, puis se garde jusqu'à avoir regagné 5 points. La Tesla en charge et une chauffe EDF du ballon gardent la priorité (onduleur à 0 W). Un clic sur le voyant rouge le remet au vert : le plugin reprend la main.
- 0 W est un plafond normal (charge ou décharge bloquée), jamais pris pour une mesure fausse.
- Le plafond reste après un redémarrage ; le retour à l'état sûr remet la limite à son plafond ; le plan de la journée tient compte du plafond de charge.
- Commandes du Gestionnaire, utilisables dans un scénario : **Plafonds manuels** (info) et **Plafond manuel** (action, message `hoy;1500`, `charge;0`, `inv;auto`…) ; **Limites maximales** (info) donne les maximums affichés.
- Quand le plugin ne commande pas (interrupteur rouge ou simulation), l'encadré **Si piloté** de la case Batterie montre ce qu'il ferait des limites de charge et de décharge : « RÉGLERAIT — charge → 1500 W (raison) » ou « INCHANGÉES ».

## Case du ballon

- **Température** : la case affiche la température de l'eau lue par la sonde du ballon (« eau 44,2 °C », ou « eau ? » si la sonde ne répond pas), en direct.
- **Voyant en haut à gauche** : il résume la chauffe du jour. **Vert** quand le thermostat a été atteint aujourd'hui (consommation retombée à zéro), **rouge** sinon : il est donc rouge le matin, jusqu'à la chauffe du jour. Il ne dépend pas de la température de l'eau. Commande info **Thermostat atteint aujourd'hui**. Le maximum de la température de l'eau (compté à partir de 6 h, ou pendant une chauffe, car à minuit l'eau peut encore être chaude de la veille) est dans la commande info **Eau : maximum du jour**.
- **Barre en direct** (échelle fixe de 0 à 2 200 W) : la consommation du ballon répartie entre la décharge de la batterie (vert, à gauche), le solaire (jaune) et EDF (bleu) ; le total de la barre est toujours la consommation du ballon. Répartition estimée : le solaire d'abord (dans la limite de ce que consomme le ballon), puis la batterie, EDF complète. Commande info **Répartition en direct**.
- **Prêt de la batterie réglable à la main** : le voyant à droite de la barre est **vert** quand le plugin décide du prêt (calcul automatique décrit dans **Équipements** et **Soleil direct et batterie**). Un clic le passe en **rouge** (manuel) : départ à la décharge de la batterie du moment (1 000 W si elle est nulle), et un **trait rouge** apparaît dans la barre, à glisser de 0 à 2 000 W par pas de 100. Cette valeur est la décharge de la batterie accordée (talon de la maison compris) : le SOC (sauf le SOC mini), la prévision et le mode instantané ne comptent plus pour ce prêt. **Depuis la 0.30.2, ce réglage est un ordre** : tant que le ballon chauffe (ordre ON voulu, ou allumé et qui tire de la puissance), l'onduleur est limité à ce plafond, ce qui lève la période grise, la garde « chauffe EDF du ballon » et la garde des heures creuses de la nuit. Le prêt compte dans les prévisions (simulation du soir, plan de la journée pendant la chauffe EDF de l'heure creuse). Quand le ballon s'arrête (thermostat atteint), la batterie reprend le pilotage d'avant : 0 W si une garde ou la période grise tient, sinon la valeur maximale. C'est une décision humaine : le prêt passe avant la garde de la Tesla en charge (teslasmartcharge régule seul sur le solaire disponible) et compte aussi dans le surplus nécessaire pour **démarrer** le ballon sur le solaire (surplus + prêt ≥ puissance du ballon), à toute heure et même en mode Instantané. Sans assez de soleil, le ballon ne démarre qu'en heure creuse de l'après-midi et chauffe alors avec le prêt. Seule limite : le plugin arrête lui-même le prêt au SOC mini (10 % par défaut), il n'écrit rien au Victron. Depuis la 0.30.3, c'est la limite de l'onduleur qui tient le plafond : la décharge mesurée côté batterie peut le dépasser un peu (pertes de conversion) sans que le ballon soit coupé ; le curseur à 0 W refuse toute décharge. Un clic sur le voyant rouge rend la main au plugin. Commandes : **Prêt batterie : plafond manuel** (info) et **Prêt batterie : régler le plafond** (action, message `1000` ou `auto`).
- **Relais coupé par autre chose que le plugin** (v0.30.3) : si le relais du ballon s'éteint 3 fois en 10 minutes sans ordre du plugin, l'eau déjà au minimum, la chauffe est considérée terminée pour la journée : le plugin ne le rallume plus avant le lendemain et le dit dans l'onglet Messages. Vérifiez alors qu'aucun scénario ni thermostat externe ne coupe le ballon.
- **Messages de chauffe** (onglet Messages de la fenêtre de dialogue) : le **démarrage** de la chauffe (heure, température de l'eau, puissance, parts solaire / EDF) et le **thermostat atteint** (heure, températures d'arrêt et de départ, durée, énergie totale puis parts solaire, EDF et, si elle a servi, batterie). Les parts sont des estimations, avec la même règle que la barre. Si la mesure du réseau manque trop souvent pendant la chauffe, seul le total est donné. Pas de message de démarrage au passage de minuit pendant une chauffe déjà commencée.

## Soleil direct et batterie

Chaque kWh qui passe par la batterie perd de l'énergie à la charge puis à la décharge. Le plugin envoie donc le soleil **directement** aux consommateurs autant qu'il le peut, et ne fait passer par la batterie que ce qui serait perdu autrement.

- **Démarrage** : un consommateur (ballon, radiateur) ne démarre que si le soleil couvre toute sa puissance. La puissance qui partait dans la batterie compte : c'est du soleil direct détourné.
- **Règle du prêt** : quand un nuage passe, la batterie ne « prête » de l'énergie à un consommateur lancé au soleil que si deux conditions sont réunies : la nuit reste couverte (SOC projeté au soir au-dessus de la réserve de nuit), et le soleil la lui rendra (la prévision Solcast pessimiste montre, d'ici le soir, au moins ce prêt + 1 kWh de soleil qui serait perdu, batterie pleine). Jamais pendant qu'une Tesla charge au soleil : c'est elle qui prendrait ce soleil.
- **Sans prêt**, une décharge de la batterie d'au moins 300 W pendant 60 s vaut un soutirage EDF : le moins prioritaire est coupé (radiateurs, puis les clims baissent leur consigne, puis le ballon), un par cycle. Il redémarre quand le soleil revient, au plus tôt 3 min après.
- **Chauffe EDF du ballon** (heure creuse de l'après-midi, ou complément EDF validé) : l'onduleur passe à 0 W pendant la chauffe. Sans cela, le Victron en mode ESS viderait la batterie dans le ballon, et la soirée serait achetée en heures pleines. Exception : s'il y a un peu de soleil et que la batterie peut prêter, elle complète. Un prêt manuel (curseur rouge de la case du ballon) lève aussi cette garde tant que le ballon chauffe.
- **Période grise** : quand la batterie ne tiendrait pas la nuit de toute façon (SOC prévu au soir sous la réserve de nuit), l'onduleur reste à 0 W : elle se charge avec le peu de soleil mais ne se décharge plus, ce qui lui évite des cycles au fond. La maison vit sur le soleil et EDF. La batterie est libérée dès que le SOC prévu dépasse la réserve de 5 points (évaluation toutes les 15 min, au plus un changement par heure). La période grise ne commence qu'entre 6 h et l'heure du soir : la nuit, une batterie qui avait sa réserve au soir descend normalement en dessous et finit la nuit. La nuit, le SOC prévu affiché reste celui de la journée (jamais sous 0 %).
- **Plancher de la période grise** (35 % par défaut, réglable) : au-dessus, la batterie sert la maison en **heures pleines** et garde sa charge en heures creuses ; en dessous, elle est gardée (onduleur à 0 W) jusqu'à ce qu'elle ait regagné 5 points. À **100 %**, la garde est totale, comme avant la 0.31.0. **En vacances**, sans période grise puisqu'aucune prévision ne commande, la batterie est gardée sous ce même plancher.
- Quand plusieurs raisons de garder la batterie existent, l'onduleur est à 0 W une seule fois ; la raison affichée est la première de : Tesla en charge, chauffe EDF du ballon, période grise. Le texte de décision du widget l'indique (« onduleur à 0 W : … »).
- **Rendement** : 85 % par défaut. Avec les compteurs du jour configurés, le plugin le mesure chaque nuit à minuit (journées où au moins 2 kWh ont été chargés et où le SOC a peu bougé) et utilise la médiane des 14 derniers jours dès 3 mesures. Commandes **Rendement batterie** et **Rendement batterie (origine)** du Gestionnaire ; chaque mesure est écrite dans le journal (niveau Info).

## Mode Prévision / Instantané

Deux boutons de la barre du bas choisissent ce qui commande les ordres. En **Prévision** (par défaut), le plugin utilise le plan : période grise, réserve de nuit prévue, prêt de la batterie, curseur de charge automatique. En **Instantané**, il ne regarde que l'état du moment : aucune prévision ne commande un ordre, la batterie ne prête rien aux consommateurs (ils sont délestés quand la décharge dépasse « Décharge de la batterie déclenchant le délestage », à régler à la main), et le curseur de charge garde ton choix. Le ballon est complété par la batterie tant que son SOC reste au-dessus de la jauge de réserve de nuit. Les priorités 2 à 4 attendent que la batterie atteigne sa cible. Le plan et les messages continuent de s'afficher, sans rien commander. Ce mode sert à valider le pilotage seul, indépendamment des prévisions.

## Mode vacances

Le bouton **Vacances** (barre du bas du widget) ouvre un petit panneau pour choisir un début et une fin. Pendant la période, le plugin ne pilote que le ballon d'eau chaude : les autres équipements (clims, radiateurs, Tesla) sont mis au rouge, arrêtés proprement, puis remis au vert à la fin.

1. La batterie se charge à 100 % (la cible 95 % est ignorée).
2. À 100 %, le ballon chauffe, à n'importe quelle heure, sur la batterie et le soleil, jusqu'au thermostat du ballon ou jusqu'à la réserve de nuit. Il repart quand la batterie est de nouveau pleine.
3. Batterie pleine et ballon chaud : la limite des micro-onduleurs est calée à 500 W (réglage), c'est-à-dire le talon de la maison plus une petite marge rendue à EDF. Elle revient au maximum dès que la batterie baisse, que le ballon doit chauffer ou qu'il n'y a plus de soleil.
4. L'alerte « température nominale non atteinte » du ballon se tait pendant les vacances : il reste froid exprès tant que la batterie n'est pas pleine.
5. Le mode s'arrête à minuit au début du jour de la fin : le jour du retour, fonctionnement normal (batterie, ballon à son minimum à l'heure limite, puis consommateurs sur le surplus).

Aucune prévision ne commande en vacances. L'information « Présence » ne déclenche pas le mode : il se règle à la main (bouton, ou commande « Définir les vacances » avec `AAAA-MM-JJ HH:MM;AAAA-MM-JJ HH:MM` ou `off`).

## Énergie du jour sur le schéma

Sous les valeurs en W des cases Solaire, Soutirage EDF et Maison, le widget affiche l'énergie du jour en kWh (produite, achetée à EDF, consommée par la maison) ; la case Batterie affiche l'énergie chargée (▲) et déchargée (▼) du jour. Les valeurs viennent des compteurs choisis dans la section « Compteurs d'énergie du jour » de la configuration (Wh, kWh ou MWh d'après l'unité de la commande). Un compteur non renseigné masque simplement sa ligne.

À droite des kWh du solaire, de l'achat EDF et de la maison, une **petite flèche** compare l'énergie du jour avec le **total de la journée d'hier** : montante = plus haute, descendante = plus basse, horizontale bleue = à peu près égale (à 1 kWh près). La couleur dit si c'est mieux : pour le solaire, verte quand il y en a plus et rouge quand il y en a moins ; pour l'achat EDF et la maison, rouge quand c'est plus haut et verte quand c'est plus bas. Le matin, tout est logiquement plus bas qu'hier. La flèche se met à jour en direct et son infobulle donne l'écart en kWh. Le plugin garde en mémoire le dernier relevé de chaque compteur pour la comparaison du lendemain : la veille du premier jour n'étant pas connue, il n'y a pas de flèche ce jour-là.

## Compteur d'énergie du ballon

Dans l'équipement ballon, le champ **Consommation du ballon (kWh)** accepte un compteur d'énergie historisé (cumulé, ou remis à zéro chaque jour). Quand il est renseigné, le plugin s'en sert pour estimer l'énergie du ballon (habitudes de la maison, énergie de chaque chauffe) à la place de la puissance, dont l'historique peut être trompeur. La puissance en W sert toujours au pilotage.

## Heure du soir

L'heure du « soir » n'est plus saisie : le plugin la calcule chaque jour. C'est le moment où un ciel sans nuage ne donnerait plus que ton talon (400 W par défaut), donc plus tôt en hiver et plus tard en été. Il lui faut la latitude et la longitude de Jeedom (Réglages, Système, Configuration, Informations) et un coefficient K, la production d'un ciel clair, qu'il apprend sur tes meilleurs jours récents. Tant que K n'est pas connu, ou sans position, l'heure de repli est 19 h. Le journal affiche une ligne « Heure du soir » par jour. Le bilan du soir est écrit 15 minutes plus tard.

## Habitudes, plan et courbes

- **Habitudes** : chaque nuit après 3 h, le plugin lit l'historique de la commande Maison et celui de ses équipements, et apprend la consommation de la maison hors équipements pilotés, heure par heure, pour chaque jour de la semaine (médiane des 5 dernières semaines : un jour exceptionnel ne la déforme pas). Les clims ne sont retirées que pendant les heures où le plugin les pilote (de 6 h au soir du jour, plus 30 min) : une clim allumée à la main en soirée ou la nuit reste dans les habitudes, donc dans les prévisions. Il lui faut 7 jours complets. Le compteur d'un équipement et la mesure de la maison ne tombent pas toujours dans la même heure : une heure vidée par ce décalage est mise en commun avec sa voisine, ou laissée inconnue, jamais apprise à zéro. Un équipement sans historique rend les habitudes « partielles » ; le plugin historise désormais lui-même la puissance de ses équipements. État dans la commande **Habitudes** du Gestionnaire.
- Les habitudes remplacent le talon dans les prévisions du soir : curseur de charge, réserve de nuit du ballon, plan du ballon.
- **Plan** : toutes les 15 minutes, le plugin prévoit heure par heure jusqu'à demain soir le soleil (scénario pessimiste de Solcast, celui de demain compris), la consommation habituelle, le ballon, la batterie avec ses pertes, les achats EDF en heures creuses et pleines, le soleil perdu et la période grise.
- **Dans le widget**, sous le schéma : une ligne de résumé avec une petite courbe de la batterie (« Batterie pleine vers 15 h · EDF prévu 2,4 kWh (1,9 en HC) », puis demain). **Voir la journée** ouvre le graphique par-dessus le schéma (**Fermer** pour revenir au schéma) :
  - **En haut, une barre par heure** : de quelle source vient le courant de la maison (hors équipements pilotés) : soleil direct (jaune), batterie (vert), EDF en heures creuses (bleu), EDF en heures pleines (rouge). Heures à venir hachurées. Le contour pointillé est le soleil prévu ; la bande pâle montre le scénario « plus de nuages », celui que le plugin suit pour ses décisions.
  - **En bas, la batterie** : réel jusqu'à maintenant (trait plein), puis prévu (pointillés), et la ligne de la réserve de nuit.
  - **Fond de ciel** (si le lever et le coucher du soleil sont configurés), heures creuses nommées en fond.
  - **Curseur** sous le graphique (ou toucher une barre) : une bulle détaille l'heure choisie (soleil direct, EDF, batterie, part de la maison couverte par le soleil). « ≈ » signale une valeur estimée (heure relevée avant la 0.29.0).
  - **Autonomie** à côté du titre : part de la consommation du jour non achetée à EDF, d'après vos compteurs « achat jour » et « conso jour » (sinon d'après le plan).
  - Bascule **Aujourd'hui / Demain** ; une phrase résume le jour affiché.
- **Équipements actifs** : au-dessus de la case Maison apparaissent les équipements que le plugin fait consommer à l'instant (ballon ou radiateur qu'il a allumé, clim qu'il a démarrée, Tesla qui charge au soleil), avec leur puissance. Chaque bulle a une **barre de sources** : vert = batterie, jaune = solaire, bleu = EDF ; le total de la barre est la consommation de l'équipement. Répartition estimée : le ballon est servi d'abord, puis les autres équipements dans l'ordre d'affichage ; chacun prend le solaire puis la décharge de la batterie encore disponibles, EDF complète. Le détail s'affiche au survol. Le ballon a une bulle deux fois plus large, avec son voyant (voir **Case du ballon**). Chaque clim a sa propre bulle ; les clims d'une même unité extérieure partagent une puissance, affichée sur une seule (les autres indiquent « commune »), et l'infobulle donne le mode, la consigne et la température de la pièce. Cinq bulles au plus, puis « +N ». Rien en simulation ni interrupteur rouge.

## Fenêtre de dialogue et imprévus

Le plugin explique ce qu'il fait dans une fenêtre du widget. Il n'attend jamais de réponse : il suit ses règles, et te prévient quand il a besoin de toi.

- **Bouton Messages** (à droite de « Pilotage actif ») : la pastille orange compte les messages non lus et les questions en attente. Il ouvre un volet par-dessus le schéma, avec trois onglets : **Messages**, **Plan** (voir plus bas) et **Bilan** (voir **Bilan et prudence apprise**). L'onglet choisi reste ouvert quand le widget se redessine. Ouvrir le volet marque les messages comme lus, donc **Tout lu** ne change quelque chose que si un message est arrivé pendant que le volet était ouvert (il éteint la pastille, il ne supprime aucun message). **Nouveau plan** recalcule le plan sans attendre et publie un nouveau message « plan du jour » (utile après un changement de prévision, d'habitudes ou de réglage ; la commande « Nouveau plan du jour » fait la même chose). **Voir la journée** s'ouvre au même endroit : un seul des deux à la fois.
- **Plan du jour** : au premier soleil (au plus tard 9 h), la phrase du plan d'aujourd'hui.
- **Onglet Plan** : les plans calculés ces **24 dernières heures** (40 au plus), du plus récent au plus ancien, avec leur heure et l'étiquette **demandé** (bouton **Nouveau plan**) ou **auto**. Un plan automatique n'y figure que s'il change nettement (EDF prévu du jour qui bouge d'au moins 0,5 kWh, ou batterie prévue le soir qui bouge d'au moins 5 points) ; un plan demandé y figure toujours. Les plans ont leur propre liste : ils ne repoussent pas les autres messages et n'allument pas la pastille.
- **Limite Hoymiles** : chaque ordre de limite envoyé aux micro-onduleurs (réduction, remise au maximum, retour à l'état sûr) laisse un message de la forme « Limite Hoymiles : 7600 W → 1800 W. Raison : … ». Un même ordre répété n'est pas redit.
- **Bilan du soir** (15 minutes après l'heure du soir, voir **Heure du soir**) : kWh achetés à EDF, dont en heures creuses, kWh renvoyés au réseau, puis ce qui est prévu demain. « Mesures incomplètes » si la commande Réseau n'a pas été lue une bonne partie de la journée.
- **Explications** : quand une décision notable change (charge de la batterie montée ou redescendue, période grise, onduleur à 0 W pendant une chauffe EDF du ballon, prêt de la batterie, coupure d'un équipement pour décharge), une phrase avec la raison ; une au plus par sujet et par heure. Le détail de chaque marche / arrêt reste dans le journal et l'aperçu.
- **Imprévus** : la maison consomme beaucoup plus que d'habitude (plus de 1 kWh et de 50 % au-dessus sur les 2 dernières heures : un appareil oublié ?), ou le soleil est très en dessous de la prévision (moins de 60 % depuis le matin) au point que la réserve de nuit ou la chauffe du ballon au soleil ne tiennent plus. Le plugin l'écrit dans la fenêtre et envoie un message **Discord** court sur le canal des alertes : « energyManager a besoin de toi : … Viens voir la fenêtre du widget. » Au plus un message par sujet et par jour, trois par jour, aucun entre 22 h et 7 h (il attend la fin du silence). Rien sur Discord en simulation ; rien du tout interrupteur rouge (le plan du jour et le bilan restent).
- **Questions** : OUI / NON, avec une heure limite et ce que le plugin fait sans réponse. Une réponse n'est prise qu'avant l'heure limite ; ensuite la question se grise (« Sans réponse, j'ai gardé ma règle. »). Trois questions :
  - **Sauter la chauffe EDF du ballon cet après-midi** : avant l'heure creuse de l'après-midi, si l'eau est entre 45 °C (réglable) et le minimum du ballon et que demain le soleil suffira à la chauffer.
  - **Garder la batterie pendant les heures creuses de la nuit** : après le bilan du soir. Le plugin simule la nuit et demain avec et sans la garde, et ne demande que si la garde fait baisser les achats en heures pleines d'au moins 0,5 kWh, que demain le soleil ne remplira pas la batterie et qu'il n'y a pas de période grise. OUI : onduleur à 0 W pendant ces heures creuses (la maison prend EDF au tarif creux), puis retour au maximum.
  - **Absence** : la maison consomme moins de la moitié de son habitude depuis 48 h. OUI : le plan prend la consommation des dernières 24 h et ces jours ne comptent pas dans les habitudes ; le retour est détecté tout seul (plus de 80 % de l'habitude pendant 2 h). NON : plus de question pendant 7 jours. Un message Discord « absence probable » accompagne la question (hors simulation).
- **Conseil Tesla** : après le bilan, si un équipement Tesla existe et que demain au moins 8 kWh de soleil seraient perdus (réglable), le plugin conseille de charger la voiture et dit à quelles heures.
- **Règles apprises** : après 3 réponses identiques de suite (réglable) à la même question, le plugin propose d'en faire une règle : « je le fais désormais sans demander ? » ou « je ne te le propose plus ? ». Une règle appliquée est annoncée « Comme convenu le JJ/MM ». La page de configuration liste les règles, avec leur date et un bouton **Oublier** (pris en compte au cycle suivant). Une règle reste sous les sécurités habituelles (données périmées, simulation, interrupteur rouge).
- **Commandes** du Gestionnaire : **Dialogue** (JSON des messages), **Répondre** (message `numéro;OUI` ou `numéro;NON`, utilisable dans un scénario), **Dialogue lu**.
- **Réglages** (section « Fenêtre de dialogue et imprévus ») : seuils des deux imprévus, heures de silence Discord, température minimale de la question du ballon, nombre de réponses identiques avant une règle, énergie solaire perdue qui déclenche le conseil Tesla.
- **Taille du widget** : quand elle est fixée (redimensionnement Jeedom), tout tient dans le cadre : le schéma se réduit à la hauteur laissée par le résumé, les équipements et les réglages, et les volets défilent si besoin.

## Bilan et prudence apprise

Le plugin mesure chaque jour ce qui s'est vraiment passé, et s'en sert pour deux choses : un **bilan** et une **prudence** pour ses prévisions.

- **Onglet Bilan** (fenêtre des messages), avec trois boutons **Jour**, **Mois** et **Saison** : pour chaque période, l'énergie achetée en heures pleines (HP) et en heures creuses (HC), le renvoi au réseau, le solaire produit, l'autoconsommation, l'autonomie et la **facture en euros**. Le coût de chaque jour est calculé avec les prix du kWh saisis dans la configuration (section Tarification EDF) et figé au prix du jour ; sans les deux prix, l'onglet écrit « Prix du kWh non renseignés » et ne donne que les kWh. Les valeurs estimées (solaire bridé, pertes de la batterie) sont marquées « estimé ». Chaque jour porte le mode dans lequel il a eu lieu : **piloté**, **simulation** ou **pilotage désactivé** ; un jour n'est **complet** que s'il a été mesuré à 80 % au moins, sinon il est étiqueté « jour incomplet ».
- **Piloté ou référence** : le bilan compare le coût moyen d'un jour complet **piloté** à celui d'un jour de **référence** (simulation ou pilotage désactivé), pour chiffrer ce que le pilotage change, par exemple « Jour complet moyen : piloté 2,10 € · référence 3,40 € · écart −1,30 € ».
- **Commandes** du Gestionnaire (historisées, valeurs du dernier jour clos) : **Bilan : coût du jour**, **Bilan : achat heures pleines**, **Bilan : achat heures creuses**, **Bilan : renvoi réseau** et **Bilan : autoconsommation**. Les journées sont conservées 400 jours, en texte, dans les paramètres du plugin.
- **Prudence apprise** : Solcast donne deux scénarios, normal et « avec plus de nuages », et le plugin décide d'après le second. À partir de **10 jours complets mesurés**, il le remplace par la **prévision normale multipliée par le rapport que le soleil a réellement atteint ou dépassé 4 jours sur 5** sur les 30 derniers jours : le plan, la période grise, le prêt de la batterie et la montée automatique du curseur de charge en profitent. Une fois apprise, la phrase « Prudence apprise : 72 % (N jours) » est ajoutée au plan du jour ; elle ouvre aussi l'onglet Bilan, qui dit « Prudence : scénario Solcast (N jours appris sur 10) » tant que moins de 10 jours sont mesurés (le scénario de Solcast reste alors utilisé).

- **Prévision étalonnée** (v0.30.3) : dès **5 jours complets mesurés**, la prévision normale de Solcast (aujourd'hui, demain, heure par heure) est multipliée par la **médiane** de « soleil réellement atteint / prévision » des 14 derniers jours, bornée entre 50 % et 100 % : une prévision régulièrement trop optimiste n'est plus crue sur parole. La prudence ci-dessus reste calculée sur la prévision brute. L'onglet Bilan affiche « Prévision étalonnée : N % de Solcast » ou, avant 5 jours, où en est l'apprentissage.
- **Étalonnage heure par heure** (v0.31.0) : le plugin mémorise chaque jour le soleil réel et la prévision du matin, heure par heure. Dès **5 jours** mesurés, chaque heure a son propre rapport (entre 30 % et 100 %) : une ombre d'hiver l'après-midi ne fait plus baisser la prévision du matin. L'onglet Bilan l'affiche (« Prévision étalonnée heure par heure… »).
- **Prévision recalée en cours de journée** (v0.31.1) : à chaque heure de soleil terminée, le plugin compare la production mesurée à la prévision et relève ou baisse la suite de la journée (de moitié à 2,5 fois), avec prudence : l'effet s'atténue d'heure en heure. Le plan l'indique (« Prévision relevée de N % d'après le soleil de ce matin »).

## Journal des ordres

Chaque ordre envoyé par le plugin est écrit dans le journal `energyManager` au niveau **Info**, sur une ligne, avec sa raison :

```
Ordre : Ballon → OFF : ballon : thermostat atteint (consommation à zéro), passage inactif pour la journée
Ordre : Limite onduleur Victron → 0 W : chauffe EDF du ballon : la batterie garde sa charge pour la soirée
Ordre : Voiture → priorité de charge « voiture » : choix Tesla / Batterie du widget
```

Cela couvre les marches et arrêts des équipements, les limites Victron et Hoymiles, les modes de la Tesla, les consignes et modes des clims, le passage au rouge (voyant, mode vacances) et les retours à l'état sûr. Filtre le journal sur « Ordre : » pour ne voir qu'eux. Un ordre impossible (commande absente) n'est pas écrit comme envoyé : il donne une alerte. Le même ordre renvoyé dans les 5 minutes (retour pas encore confirmé) n'est répété qu'au niveau Debug, avec la commande Jeedom exacte et la valeur du retour avant l'ordre. En simulation, la ligne commence par `[SIMULATION] Ordre non envoyé :`. La dernière raison de chaque équipement est aussi dans sa commande info **Dernière décision**.

## Capteur solaire plus lent que les autres

Le compteur solaire peut ne changer de valeur que toutes les 15 à 20 secondes, alors que le réseau et la batterie changent plus vite. Le plugin fait avec, sans réglage :

- un consommateur démarre seulement si le surplus suffit sur **trois relevés de suite** (20 à 30 s) : un pic d'un instant ne démarre rien ;
- quand la production est en retard (la maison calculée devient négative), elle est **estimée** d'après la batterie, le réseau et la dernière consommation connue de la maison ;
- une mesure manquante est remplacée par sa dernière valeur pendant 30 s.

## Journal détaillé et envoi vers GitHub

Le journal Jeedom ne garde que ses 500 dernières lignes et l'historique de Jeedom moyenne les valeurs par heure au bout de 2 heures : impossible, avec eux seuls, de retrouver pourquoi le plugin a coupé le ballon hier à 14 h 32. Le **journal détaillé** garde tout, à la résolution du cycle.

**Ce qui est enregistré** (section **Audit et journal** de la configuration, case **Journal détaillé**, activée par défaut) :

- **une ligne par cycle** (toutes les 10 s par défaut), valeurs brutes, sans moyenne : mesures (réseau, PV, batterie, SOC, maison), mesures périmées, limites lues (onduleur, Hoymiles, charge), plafonds manuels, curseur de charge (choix et niveau appliqué), prévision utilisée et prudence, **l'état de chaque équipement** (piloté ou non ; nom, type et réglages sont dans la ligne « maj » `equips`), **toute la sortie du moteur** (décision, avis par équipement, flux, prêt de la batterie, période grise, budget Hoymiles, projection de la nuit…) et **sa mémoire** (minuteries de délestage, de décharge, de démarrage), chaque ordre avec son code court et son sort (`envoye`, `simule`, `repete`, `attente` : déjà envoyé et pas encore obéi, `echec`), l'âge de chaque mesure, la position du soleil, les alertes, les étapes en erreur, la durée du cycle et la valeur de **chaque commande liée** dans la configuration (températures, compteurs du jour, lever et coucher du soleil, retours Victron et Hoymiles…) ;
- **une ligne « maj »** quand une donnée lente change (et au premier cycle de chaque jour) : configuration du moteur, prévision Solcast brute puis étalonnée, heure par heure, d'aujourd'hui et de demain, description des équipements, consommation habituelle, saison, plan, plan du ballon, bilan, dialogue, habitudes, réserve de nuit, rendement batterie, limites, énergie du jour, vacances ;
- **une ligne « action »** à chaque commande du plugin exécutée (widget, scénario) : quoi, sur quel équipement, avec quelle valeur ; et une ligne « erreur_cycle » si un cycle entier échoue ;
- **une ligne « ordre »** quand un relais ou une limite obéit (`obei`, avec le délai et le nombre d'essais) ou n'obéit pas (`ignore`) ; **une ligne « externe »** quand un équipement piloté change d'état sans ordre du plugin (scénario, bouton) ;
- **les commandes de ton choix** (champ **Commandes à ajouter au journal**) : état du Victron, index du compteur, consommation d'un appareil…

Les fichiers sont dans le dossier `data/journal` du plugin, un par jour (`AAAA-MM-JJ.jsonl`, une ligne JSON par enregistrement), compressés une fois la journée terminée (`.jsonl.gz`) et gardés **7 jours**. Ce dossier est exclu des sauvegardes de Jeedom, pour ne pas les alourdir. Compter environ 30 Mo par jour en clair et environ 1 Mo une fois compressé. Une écriture impossible (disque plein, droits) n'arrête jamais le pilotage : une alerte par jour au plus.

**Envoi vers un dépôt GitHub privé** :

1. Sur GitHub, crée un **nouveau dépôt privé** vide (par exemple `energyManager-data`).
2. Crée un **jeton** : *Settings → Developer settings → Personal access tokens → Fine-grained tokens → Generate new token* ; *Repository access* : **Only select repositories**, ce seul dépôt ; *Permissions → Repository permissions → Contents* : **Read and write**. Choisis une date d'expiration et note-la : à l'expiration, l'envoi s'arrête avec une alerte.
3. Dans la configuration du plugin, section **Audit et journal** : renseigne le **dépôt** (`proprietaire/depot`, ou l'adresse copiée du navigateur) et le **jeton**, coche **Envoi quotidien vers GitHub**, sauvegarde.
4. Clique **Envoyer maintenant** : le journal du jour en cours part tout de suite, avec l'état de l'installation. Le résultat s'affiche à côté du bouton.

Chaque nuit à **00 h 05**, la journée de la veille est envoyée dans `AAAA/MM/AAAA-MM-JJ/` : `journal.jsonl.gz`, `etat.json.gz` (versions, réglages Jeedom utiles, configuration du plugin, équipements et commandes avec leurs valeurs, commandes liées, état interne du plugin) et `jeedom.log.gz` (ce qu'il reste du journal Jeedom du plugin). En cas d'échec (internet coupé, GitHub indisponible), le plugin réessaie toutes les heures et rattrape les jours manqués tant qu'ils sont encore sur le serveur. Il prévient (Discord, message Jeedom ; une alerte par jour au plus) si GitHub refuse le jeton ou ne trouve pas le dépôt, et si la journée de la veille n'est toujours pas envoyée à midi. L'envoi tourne dans sa propre tâche Jeedom : il ne ralentit jamais le pilotage.

**Confidentialité** : l'état envoyé est **en clair** (noms des équipements, réglages, identifiant Discord…), sauf les deux clés d'accès : le **jeton GitHub** n'est jamais envoyé ni écrit dans un journal, et l'**URL du webhook Discord** est remplacée par « masqué ». Comme ces données révèlent les habitudes du foyer (présences, absences, vacances), **le plugin refuse d'envoyer vers un dépôt public**.

## Aperçu « si piloté »

Là où le plugin ne commande pas réellement, la case de l'équipement affiche un encadré **Si piloté** : ce qu'il ferait s'il avait la main, avec la raison et les valeurs du moment. Par exemple « ALLUMERAIT — surplus 1450 W ≥ 700 W : pièce à 18 °C < 22 °C », « ATTENDRAIT — surplus 300 W < 700 W » ou « RESTERAIT ÉTEINT — pièce à 23 °C ≥ 22 °C ». Il est recalculé à chaque cycle dans les conditions réelles : c'est le moyen d'observer le plugin toute une journée avant de lui confier un équipement.

Chaque voyant répond à « que se passerait-il si je le basculais au vert ? » :

- **Interrupteur général rouge, ou mode simulation** : encadré sur les cases vertes, calculé avec les seuls équipements verts (ce sont les seuls que le plugin pilotera). Dans la case Batterie, l'encadré **Si piloté** montre ce que deviendraient les limites de charge et de décharge (onduleur) ; le texte complet, avec la limite Hoymiles ainsi que la priorité et le seuil envoyés à teslasmartcharge, est dans la commande **Aperçu des limites** du Gestionnaire.
- **Voyant d'un équipement rouge** : encadré dans sa case, calculé avec les équipements verts plus lui seul. Les autres équipements rouges ne comptent pas.

À savoir :

- L'aperçu montre le **prochain coup**. Rien n'étant exécuté, un radiateur que le plugin « allumerait » reste éteint, et l'encadré continue de dire « ALLUMERAIT » tant que les conditions tiennent. La suite (libération de sa puissance sur la limite Hoymiles, démarrage du consommateur suivant) n'apparaît pas.
- Les délais du vrai pilotage sont respectés : 30 s de stabilisation entre deux démarrages, délestage après 30 s de soutirage, un démarrage par cycle.
- Une Tesla passée au rouge est vue telle qu'elle serait une fois repilotée : Stand-By, puis Solaire au branchement.
- L'aperçu n'envoie **jamais** rien (ni ordre, ni alerte, ni message à teslasmartcharge) et ne modifie pas la mémoire du vrai pilotage.
- Chaque changement d'avis est écrit dans le journal avec le préfixe `[APERÇU]` (niveau **Info**). Les textes sont aussi dans les commandes « Aperçu si piloté » (équipements) et « Aperçu des limites » (Gestionnaire), utilisables dans un scénario.

## Climatisation

### Principe

Une clim chauffe (ou refroidit) 3 à 4 fois plus qu'un radiateur pour le même kWh : c'est le meilleur endroit où ranger le soleil de la journée. Le plugin ne commande que le **mode** (Chaud, Froid, Off) et la **consigne**. C'est la clim (Inverter) qui choisit sa puissance : la **consigne est le robinet**. Plus elle s'écarte de la température de la pièce, plus la clim consomme.

**Ordre de service du surplus** : ballon, batterie et Tesla (règles habituelles), **clims**, **radiateurs**, et enfin la limitation des micro-onduleurs Hoymiles, en tout dernier recours. La priorité 1 à 3 classe les clims entre elles, jamais un radiateur avant une clim. La priorité règle aussi le rapport à la batterie : une priorité **1** passe **avant** la batterie (tant que la nuit reste couverte) ; une priorité **2** attend que la batterie ait atteint sa cible (95 ou 100 %), ou qu'elle ait déjà de quoi tenir la nuit et que la prévision Solcast lui garantisse la cible malgré la consommation (soleil perdu sinon) ; une priorité **3** suit la même règle et attend en plus que les clims de priorité plus haute soient **en régime** (puissance du compresseur stable) ; une priorité **4** est faite pour les radiateurs classiques, derrière toutes les clims. Le démarrage du matin d'une clim suit la même règle : tant qu'elle n'a pas le droit de consommer, elle reste éteinte. Un pas de consigne **ne libère rien** sur la limite Hoymiles : la batterie fait tampon (elle charge moins fort) pendant que l'Inverter réagit, ce qui prend plusieurs minutes. Au soutirage EDF, l'ordre s'inverse : les radiateurs sont délestés d'abord, puis les clims baissent leur consigne pas à pas ; le ballon n'est coupé que lorsque les clims allumées par le plugin sont revenues à leur consigne de repos.

### Équipement

Un équipement par split. Vous ne choisissez que **l'équipement jMQTT du split** ; le plugin retrouve ses commandes par leur **topic** :

| Commande | Topic |
|---|---|
| Mode Chaud / Froid / Off (actions) | `…/mode/command` (`heat`, `cool`, `off`) |
| Consigne (curseur, 16 à 31 °C) | `…/target_temperature/command` |
| Mode (info) | `…/mode/state` |
| Consigne lue (info) | `…/target_temperature/state` |
| Température pièce Jeedom (info, **sonde de décision**) | `…/room_temp_jeedom/state` |
| Disponibilité (info) | `…/status` |
| Température clim (info, facultative, affichée seulement) | `…/current_temperature/state` |
| Puissance (info, facultative) | `…/input_power/state` |

La page de l'équipement affiche ce qui a été trouvé (tableau « Commandes retrouvées »). **S'il manque une commande obligatoire, la clim n'est pas pilotable** : voyant rouge, et remise au vert refusée avec la liste des manquantes.

Réglages de l'équipement :

- **Unité extérieure commune** (case à cocher, **cochée par défaut**) : la puissance mesurée est celle de l'**unité extérieure**, commune aux splits cochés. Ils forment un groupe : puissance comptée **une seule fois** (sur la première clim du groupe, 0 W sur les autres), mode commun, un seul pas de consigne à la fois. **Décochez-la pour un split qui a sa propre unité extérieure** : il est seul avec sa propre puissance.
- **Confort** (« confort ++ » dans ce texte) : de 0 à 10 °C, 5 °C par défaut. C'est l'écart maximal que le plugin s'autorise au-dessus (Chaud) ou au-dessous (Froid) de votre consigne d'origine. Réglable aussi par la commande « Définir le confort » (scénario, dashboard).
- **Garde-fous** : consigne maximale en Chaud **26 °C**, minimale en Froid **20 °C**. Aucune consigne n'est envoyée au-delà, ni hors de 16 à 31 °C.
- **Priorité** de 1 à 3 entre clims (1 par défaut).

Une **nouvelle clim est créée avec son voyant rouge** : vérifiez la détection des commandes, essayez en simulation, puis passez-la au vert vous-même.

### Une journée type

1. **Matin** : la production reste au moins 10 min sans interruption au-dessus du **talon + 200 W**. Pour chaque split vert, en ligne, le plugin mémorise votre **consigne d'origine**, envoie une **consigne de repos** (pièce − 1 °C en Chaud, + 1 °C en Froid : la clim coupe son compresseur sans s'arrêter), puis le mode. La consigne part d'abord pour que la clim ne démarre pas sur une ancienne consigne haute.
2. **Journée** : régulation par pas de **0,5 °C**, au plus un pas toutes les **4 min** par groupe.
   - **Monter** vers le plafond quand du surplus est encore perdu : injection + surplus masqué par la limite Hoymiles ≥ **200 W**. Le premier pas depuis le repos va directement, en Chaud, à la température de la pièce arrondie au 0,5 °C supérieur + 0,5 °C (en Froid : arrondie au 0,5 °C inférieur − 0,5 °C), pour que la clim démarre vraiment. On monte d'abord la clim la plus prioritaire.
   - **Baisser** vers le repos quand la maison soutire sur EDF (au-delà du seuil de délestage, après 30 s) : les radiateurs coupent d'abord, puis la clim la moins prioritaire baisse. Au-delà de **1 000 W** de soutirage, elle revient directement au repos.
   - **Plafond du jour** = consigne d'origine + confort ++ en Chaud (par exemple 18 + 5 = 23 °C), − confort ++ en Froid, figé pour la journée et borné par les garde-fous.
   - Rien ne monte tant que la Tesla prioritaire monte en puissance, ni tant que la température de la pièce est inconnue ou plus vieille de 30 min (une baisse reste possible).
   - Un radiateur ne démarre que si toutes les clims pilotées sont à leur plafond. Un seul geste qui consomme plus par cycle : un radiateur démarre **ou** une clim monte, jamais les deux.
3. **Soir** : production sous le seuil pendant **30 min** sans interruption (un nuage passe en général plus vite) : consigne d'origine remise, puis **Off**, pour chaque split que le plugin a allumé. Il ne rallume pas avant le matin suivant.

Une clim est « allumée » quand son info Mode n'est pas `off`. Une clim dont le voyant est remis au vert en pleine journée suit la même séquence que le matin au cycle suivant.

### Saison et mi-saison

**Chaud** quand la moyenne extérieure sur 24 h est sous 15 °C, **Froid** au-dessus de 24 °C. Entre les deux (mi-saison), un commutateur **Chaud / Froid** sur la case clim du widget choisit le mode ; il est mémorisé et **partagé par tout le groupe** de l'unité extérieure (l'unité ne peut pas chauffer et refroidir à la fois). Hors mi-saison, la case montre le mode imposé par la saison. Une clim non globale a son propre commutateur.

### Interventions et sécurité

- **Quelqu'un règle la clim à la main** : si le mode ou la consigne lus diffèrent de ce que le plugin a envoyé pendant plus de **2 min** (délai d'écho de l'ESP), le voyant passe au **rouge**, sans aucun ordre. Une ligne dans le journal, une notification par jour. Le soir, la clim n'est pas coupée. Un mode `heat_cool`, `dry` ou `fan_only` compte comme un réglage manuel. **En simulation, aucun ordre n'étant envoyé, un réglage manuel est seulement écrit dans le journal** (ligne `[SIMULATION]`) : le voyant ne change pas.
- **Clim déjà allumée au démarrage du matin** : considérée comme utilisée par quelqu'un, traitée comme une intervention manuelle.
- **ESP hors ligne** (ou commandes du split introuvables) : aucun ordre, voyant au rouge, **impossible de le remettre au vert** tant que l'ESP est hors ligne. Le plugin garde la consigne d'origine du split. Au retour, si c'est lui qui avait allumé la clim (et hors simulation), il remet la consigne d'origine puis l'éteint, et le dit : « ESP de nouveau en ligne ; remise à sa consigne d'origine et éteinte. Réactivez le voyant pour la piloter. » Sinon, l'info est : « vérifiez la clim : elle peut être restée allumée ; réactivez le voyant ». Le voyant reste rouge : c'est à vous de le remettre au vert.
- **Voyant mis au rouge par vous** : si le plugin a allumé le split, consigne d'origine puis Off, comme le soir.
- **Interrupteur général au rouge, ou simulation activée en pleine journée** : une dernière fois, consigne d'origine puis Off sur les splits allumés par le plugin (sinon une clim resterait toute la nuit à une consigne de « confort ++ »). Au passage de la simulation au réel, les splits démarrés **seulement en simulation** sont redémarrés normalement.
- **Conflit de mode** : si un split du groupe tourne dans le mode opposé (réglé à la main), les autres ne sont pas allumés et l'aperçu le dit.

Le champ **Puissance mesurée (capteur externe)** accepte une commande info de puissance (Shelly EM, par exemple). Il remplace la puissance remontée par l'ESP. Avec une unité extérieure commune, saisis la même commande sur chaque clim : le plugin divise la mesure entre les clims allumées (une seule allumée : toute la mesure ; deux : la moitié chacune). Chaque clim affiche sa part dans le widget.

### Commandes de l'équipement

Communes : Puissance, Statut, Mode, Dernière décision, Aperçu si piloté, Piloté (et Piloté ON / OFF). Pas de Mode auto, Forcé ON ni Inactif. Propres à la clim :

- **Confort** (info) et **Définir le confort** (curseur de 0 à 10 °C) ;
- **Mode de mi-saison** (info), **Mi-saison Chaud** et **Mi-saison Froid** (actions) ;
- **Consigne** (la consigne lue sur la clim, pas celle que le plugin vise), **Température pièce** (la sonde de décision), **Consigne d'origine**, **Plafond** (plafond du jour).

### Aperçu et widget

L'aperçu « si piloté » ajoute les mots **MONTERAIT** (consigne vers X °C), **BAISSERAIT** et **RÉGLÉE À LA MAIN**, en plus d'ALLUMERAIT, COUPERAIT, RESTERAIT… Exemple : « MONTERAIT — consigne 21,5 °C (plafond 23) : 600 W perdus ». En simulation, l'encadré **Si piloté** d'une clim recalcule la journée comme si elle n'était pas encore allumée : il montre ALLUMERAIT ou RESTERAIT… ; les pas de régulation (montée, baisse) se lisent dans les lignes `[SIMULATION]` du journal, où le plugin part de la dernière consigne simulée. La case clim du widget montre le mode, la consigne et la pièce (« Chaud 21,5 °C · pièce 19,3 °C »), le voyant et, en mi-saison, le commutateur Chaud / Froid. La puissance d'un groupe n'est affichée que sur sa première case (« unité ext. 850 W »), les autres indiquant « puissance commune ». Le simulateur ne gère pas les clims.

## Simulateur

Deux outils distincts :

- **Mode simulation** (configuration du plugin, bouton du widget) : le plugin lit les vraies mesures et calcule ses décisions, mais n'envoie aucun ordre. Pour voir les lignes `[SIMULATION]` dans **Analyse → Logs → energyManager**, réglez le niveau de log du plugin sur **Info** (configuration des logs de Jeedom, par défaut le niveau est « Erreur ») ; réglez-le sur **Debug** pour voir aussi les ordres réellement envoyés.
- **Page Simulateur** (bouton **Simulateur** de la page des équipements) : une installation entièrement virtuelle. Le widget est animé, des jauges permettent de régler le solaire disponible, le talon de la maison, le SOC, la température du ballon et des pièces, l'heure et la vitesse. Le vrai moteur de décision est exécuté à chaque cycle avec votre configuration (équipements, priorités, plages d'heures creuses) et ses ordres, décisions et alertes sont affichés en direct. Rien n'est lu ni commandé sur l'installation. Le modèle de la batterie, du ballon, des pièces et de teslasmartcharge est simplifié.

## FAQ

**Pourquoi la batterie s'arrête à 95 % ?** C'est le choix « 95 % » : la marge sert de tampon pour encaisser un surplus soudain le temps que les consommateurs démarrent.

**Pourquoi le curseur Hoymiles baisse alors que j'ai du soleil ?** Le plugin n'accepte d'injecter que ce que la Tesla peut absorber : son budget est l'agressivité de l'équipement Tesla (500, 1000 ou 2000 W), et seulement 500 W tant que la charge n'a pas commencé. Sans Tesla active (débranchée, Stand-By, pleine, bloquée), la limite ne bouge que **au-dessus de 300 W injectés** (réglage « Injection tolérée avant limitation Hoymiles ») : c'est le dernier recours. Depuis la 0.31.0, **la batterie passe d'abord** : tant qu'elle est sous sa cible, le plugin lui laisse le temps d'absorber le surplus (4 minutes, 2 si elle charge déjà au maximum) et ne limite que si l'injection dure, si la batterie est pleine ou si l'injection approche le maximum légal. Elle attend aussi tant qu'une clim peut encore monter d'un pas, sauf injection critique (500 W). Quand elle agit, la limite est réduite pour ramener l'injection au budget (zéro sans Tesla active). On allume d'abord un consommateur, puis on libère sa puissance (moins l'injection déjà visible) sur la limite, et ainsi de suite. Dès qu'un soutirage EDF significatif apparaît (au-delà de 50 W et de la marge négative éventuelle de teslasmartcharge), la limite revient au maximum.

**Le ballon n'a pas chauffé.** Si l'heure creuse d'après-midi est passée et qu'il est resté froid, une demande vous est envoyée sur Discord pour compléter avec EDF.

**L'onglet Bilan écrit « Prix du kWh non renseignés ».** Les euros ne sont calculés que si les deux prix (heures creuses et heures pleines) sont saisis dans la configuration, section Tarification EDF. Les jours déjà mesurés sans les prix restent sans euros : le coût est figé au prix du jour.

**Message « … n'obéit pas ».** Le plugin a envoyé au moins 3 fois le même ordre en une minute et l'état relu du relais n'a pas changé. Vérifie que le module répond (réseau, MQTT) et qu'aucun scénario ne le commande. Le plugin espace alors ses essais (au plus un toutes les 5 minutes). Ce suivi demande une commande d'état sur l'équipement.

**Le plan annonce « période grise dès 6 h ».** Le plugin prévoit que la batterie ne tiendrait pas la nuit : elle sert la maison en heures pleines jusqu'au plancher réglé (35 % par défaut), puis elle est gardée (onduleur à 0 W). L'option se désactive dans la configuration (« Garder la batterie quand elle ne tiendrait pas la nuit »), ou en mode Instantané.

## Avec teslasmartcharge

energyManager est le seul décideur de la priorité : le sélecteur « Tesla / Batterie » du widget envoie `voiture` ou `maison` à teslasmartcharge. Le mode est lu dans `mode_actuel` (teslasmartcharge bascule seul en Stand-By si la voiture est débranchée ou la cible atteinte).

Avec la priorité Tesla, la limite de charge de la batterie passe à 0 W et le surplus part vers la voiture. Comme teslasmartcharge confirme une hausse pendant 10 s et une baisse pendant 60 s, energyManager laisse la voiture monter (1 minute au plus, tant que l'injection reste sous 1500 W) avant de donner le surplus à un autre consommateur ou de brider les Hoymiles.

Avec la priorité Batterie, la batterie se charge à pleine puissance jusqu'au seuil de SOC réglé avec le curseur du widget ; au-delà, la Tesla passe d'abord. Ce seuil est envoyé à la commande « Définir Seuil Bat Maison » de teslasmartcharge (détectée automatiquement ; un champ facultatif de l'équipement Tesla permet de la désigner à la main).