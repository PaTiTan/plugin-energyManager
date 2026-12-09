# Plugin Energy Manager

## Présentation

Energy Manager pilote l'autoconsommation de votre installation : onduleur-chargeur Victron MultiPlus-II, micro-onduleurs Hoymiles (via AhoyDTU), ballon d'eau chaude, radiateurs et recharge Tesla (plugin teslasmartcharge). Il décide, toutes les 10 à 60 secondes, quels consommateurs allumer pour ne rien injecter sur le réseau et ne rien gaspiller.

> **Le plugin démarre en mode simulation** : il calcule et journalise ses décisions sans rien commander. Désactivez la simulation seulement après avoir vérifié le journal.

## Configuration du plugin

Menu **Plugins → Énergie → Energy Manager → Configuration**.

- **Sécurité et fonctionnement** : mode simulation, cadence de décision (**redémarrez le démon après un changement de cadence** : elle n'est lue qu'au démarrage), âge maximal d'une mesure (le SOC batterie n'est pas contrôlé en âge par défaut), production solaire minimale et soutirage déclenchant le délestage.
  - Si la configuration du plugin ne peut pas être lue (erreur de base de données), le cycle est **forcé en simulation** (aucun ordre n'est envoyé) et une alerte est envoyée.
- **Alertes** : commande de message Jeedom (plugin Discord) ou URL de webhook Discord (alertes horodatées, répétées en boucle), commande de message avec « ask » du plugin Discord.
- **Mesures** : puissance réseau (positive = soutirage EDF, négative = injection), production PV, batterie (puissance et SOC), maison ; les compteurs du jour sont réservés pour une version future.
- **Victron** : pour chaque levier (charge batterie, onduleur) une commande d'**ordre** et une commande de **retour**. Un ordre non confirmé par son retour déclenche une alerte. **Configurez absolument les retours** de limite (charge batterie, onduleur) : sans eux, le plugin ne connaît que sa dernière consigne envoyée et ne peut pas vérifier que l'ordre a été appliqué.
- **Hoymiles** : curseur de limitation (ordre et retour). Même recommandation : configurez le retour de limite d'AhoyDTU pour que la limite réellement appliquée soit connue.
- **Températures** : deux sondes extérieures (la présence des parents est réservée pour une version future).
- **Tarification** : plages d'heures creuses ajoutées avec le bouton **Ajouter une plage** et un sélecteur d'heure. Le reste du temps est en heures pleines. teslasmartcharge peut reprendre ces plages. Les prix du kWh sont réservés pour une version future.
- **Prévisions** : ID de l'équipement du plugin Solcast (bouton de sélection). Ses commandes sont retrouvées par leur nom (« Prévision J+0 », « Prévision J+0 avec plus de nuages », « Jour 0 entre 14h et 15h »…) : ne pas les renommer. En heure creuse de l'après-midi, le ballon attend le soleil si la prévision pessimiste couvre son besoin avant l'échéance, et bascule sur EDF au plus tard à l'heure qui permet de finir ; le plan est affiché dans l'info « Plan du ballon ». Sans Solcast, une commande donnant les kWh restants du jour peut servir à la réserve de nuit.

## Équipements

Chaque consommateur géré est un équipement du plugin.

| Type | Rôle |
|---|---|
| Consommateur simple | Radiateur piloté par un Shelly (ON/OFF), pièce avec sonde, consigne, priorité 1 à 3, capteur d'ouverture |
| Ballon d'eau chaude | Action prioritaire de la journée : passe avant la batterie et la Tesla dès que le surplus mobilisable (injection + charge batterie + Tesla) atteint 70 % de sa puissance. Il ne passe avant la batterie que si elle gardera la **réserve de nuit** réglée par la jauge ; sinon : injection réelle ou heure creuse. En heure creuse d'après-midi, si le soleil ne suffit pas, EDF le chauffe jusqu'à ce que son thermostat coupe. Non chaud à l'heure limite (16 h) : OFF + alerte Discord. Minimum 50 °C par défaut (réglable). |
| Tesla | Passe teslasmartcharge en mode Solaire dès que la voiture est branchée (une fois par branchement, détection automatique via le plugin Tesla), et envoie la priorité (voiture ou maison) et le seuil de batterie. Stand-By = voiture débranchée, géré par teslasmartcharge. Réglage d'**agressivité** : Petite (paliers de 500 W), Moyenne (1000 W) ou Grande (2000 W) = puissance libérée à la fois sur la limite des micro-onduleurs une fois la charge en cours (500 W seulement avant le début de la charge). |
| Gestionnaire | Un seul : porte le widget powerFlow et les sélecteurs |

Les consommateurs simples (radiateurs, ballon) ont trois modes : **auto**, **forcé ON**, **inactif**. La Tesla n'a que deux modes côté energyManager : **Solaire** (piloté) ou **Non actif** (teslasmartcharge ne fait plus rien ; ce bouton n'arrête pas la charge en cours : pour l'arrêter proprement, passez le voyant de pilotage de la Tesla au rouge, ce qui envoie Stand-By puis Non actif).

## Widget

Le widget du gestionnaire reprend le principe du powerFlow : solaire, réseau, MultiPlus, maison, batterie, consommateurs, avec flux animés. Sélecteurs : priorité Tesla ou batterie, cible de charge 95 % ou 100 %, simulation, et le curseur de charge de la batterie (voir plus bas).

- **Curseur de seuil (priorité Batterie)** : avec la priorité Batterie, la batterie se charge à pleine puissance jusqu'à ce SOC, puis la Tesla passe d'abord. Le seuil est aussi envoyé à teslasmartcharge (`set_seuil_batterie_maison`).
- **Réserve de nuit** : une jauge règle le SOC à laisser au soir. Le bouton **Auto** la fait calculer par le plugin d'après la consommation de nuit mesurée (percentile 75 des 14 dernières nuits, 6 kWh tant que 3 nuits n'ont pas été mesurées) ; le bouton bascule entre automatique et manuel, et la jauge n'est utilisable qu'en manuel. Le texte sous les boutons indique l'origine de la valeur.

Un **interrupteur rouge/vert** en haut active ou coupe tout le pilotage, et chaque consommateur a son propre voyant (vert = piloté par le plugin, rouge = ignoré).

## Curseur de charge de la batterie

À droite de l'encadré batterie, trois crans règlent la puissance de charge de la batterie : **fond** (charge maximale, 3 680 W par défaut), **moy.** (2 500 W) et **faible** (1 000 W). Les deux derniers se règlent dans la configuration du plugin.

- Le cran **choisi** (cliqué) est entouré ; le cran **appliqué** est allumé en vert.
- Le plugin ne descend **jamais** sous ton choix. Il peut le **monter** (« auto ↑ ») si la batterie risque de ne pas avoir sa réserve de nuit à l'heure du soir : il projette, heure par heure, la prévision Solcast pessimiste (« plus de nuages »), moins le talon de la maison, moins ce que prendra le ballon, et garde le cran le plus faible qui atteint la réserve + 5 points. La raison est affichée en infobulle et sous le widget, par exemple « auto ↑ moyenne : faible insuffisante : 51 % prévus à 19h00 < 55 % ».
- Sans prévision Solcast horaire (absente, en erreur ou trop ancienne) : à fond, par sécurité.
- Un cran monté redescend vers ton choix seulement quand le cran inférieur suffit depuis 30 min.
- La marge laissée par le curseur est pour les autres consommateurs : si aucun ne veut du surplus (ballon chaud, pièces à température, pas de Tesla en solaire), la batterie le prend à fond plutôt que de laisser écrêter les micro-onduleurs Hoymiles, qui restent le tout dernier recours.
- Les autres règles de la batterie s'appliquent comme avant : en priorité Tesla, la batterie ne charge pas pendant que la Tesla charge ; à la cible (95 ou 100 %), elle s'arrête ; un surplus critique peut toujours être absorbé à fond.

Le **besoin du ballon** utilisé dans ce calcul (et dans son plan Solcast) est appris : à chaque chauffe complète, le plugin note l'énergie consommée jusqu'à la coupure du thermostat et les températures de l'eau. Tant qu'il n'a pas 3 chauffes complètes, il utilise l'estimation théorique (litres × 1,163 × écart à la température nominale). Chaque chauffe complète est écrite dans le journal (niveau Info).

## Aperçu « si piloté »

Là où le plugin ne commande pas réellement, la case de l'équipement affiche un encadré **Si piloté** : ce qu'il ferait s'il avait la main, avec la raison et les valeurs du moment. Par exemple « ALLUMERAIT — surplus 1450 W ≥ 700 W : pièce à 18 °C < 22 °C », « ATTENDRAIT — surplus 300 W < 700 W » ou « RESTERAIT ÉTEINT — pièce à 23 °C ≥ 22 °C ». Il est recalculé à chaque cycle dans les conditions réelles : c'est le moyen d'observer le plugin toute une journée avant de lui confier un équipement.

Chaque voyant répond à « que se passerait-il si je le basculais au vert ? » :

- **Interrupteur général rouge, ou mode simulation** : encadré sur les cases vertes, calculé avec les seuls équipements verts (ce sont les seuls que le plugin pilotera). Sous le schéma, une ligne montre ce que deviendraient les limites Hoymiles, charge batterie et onduleur, ainsi que la priorité et le seuil envoyés à teslasmartcharge.
- **Voyant d'un équipement rouge** : encadré dans sa case, calculé avec les équipements verts plus lui seul. Les autres équipements rouges ne comptent pas.

À savoir :

- L'aperçu montre le **prochain coup**. Rien n'étant exécuté, un radiateur que le plugin « allumerait » reste éteint, et l'encadré continue de dire « ALLUMERAIT » tant que les conditions tiennent. La suite (libération de sa puissance sur la limite Hoymiles, démarrage du consommateur suivant) n'apparaît pas.
- Les délais du vrai pilotage sont respectés : 30 s de stabilisation entre deux démarrages, délestage après 30 s de soutirage, un démarrage par cycle.
- Une Tesla passée au rouge est vue telle qu'elle serait une fois repilotée : Stand-By, puis Solaire au branchement.
- L'aperçu n'envoie **jamais** rien (ni ordre, ni alerte, ni message à teslasmartcharge) et ne modifie pas la mémoire du vrai pilotage.
- Chaque changement d'avis est écrit dans le journal avec le préfixe `[APERÇU]` (niveau **Info**). Les textes sont aussi dans les commandes « Aperçu si piloté » (équipements) et « Aperçu des limites » (Gestionnaire), utilisables dans un scénario.

## Simulateur

Deux outils distincts :

- **Mode simulation** (configuration du plugin, bouton du widget) : le plugin lit les vraies mesures et calcule ses décisions, mais n'envoie aucun ordre. Pour voir les lignes `[SIMULATION]` dans **Analyse → Logs → energyManager**, réglez le niveau de log du plugin sur **Info** (configuration des logs de Jeedom, par défaut le niveau est « Erreur ») ; réglez-le sur **Debug** pour voir aussi les ordres réellement envoyés.
- **Page Simulateur** (bouton **Simulateur** de la page des équipements) : une installation entièrement virtuelle. Le widget est animé, des jauges permettent de régler le solaire disponible, le talon de la maison, le SOC, la température du ballon et des pièces, l'heure et la vitesse. Le vrai moteur de décision est exécuté à chaque cycle avec votre configuration (équipements, priorités, plages d'heures creuses) et ses ordres, décisions et alertes sont affichés en direct. Rien n'est lu ni commandé sur l'installation. Le modèle de la batterie, du ballon, des pièces et de teslasmartcharge est simplifié.

## FAQ

**Pourquoi la batterie s'arrête à 95 % ?** C'est le choix « 95 % » : la marge sert de tampon pour encaisser un surplus soudain le temps que les consommateurs démarrent.

**Pourquoi le curseur Hoymiles baisse alors que j'ai du soleil ?** Le plugin n'accepte d'injecter que ce que la Tesla peut absorber : son budget est l'agressivité de l'équipement Tesla (500, 1000 ou 2000 W), et seulement 500 W tant que la charge n'a pas commencé. Sans Tesla active (débranchée, Stand-By, pleine, bloquée), aucune injection n'est tolérée. Quand l'injection dépasse ce budget, la limite est réduite pour la ramener au budget. On allume d'abord un consommateur, puis on libère sa puissance (moins l'injection déjà visible) sur la limite, et ainsi de suite. Dès qu'un soutirage EDF significatif apparaît (au-delà de 50 W et de la marge négative éventuelle de teslasmartcharge), la limite revient au maximum.

**Le ballon n'a pas chauffé.** Si l'heure creuse d'après-midi est passée et qu'il est resté froid, une demande vous est envoyée sur Discord pour compléter avec EDF.

## Avec teslasmartcharge

energyManager est le seul décideur de la priorité : le sélecteur « Tesla / Batterie » du widget envoie `voiture` ou `maison` à teslasmartcharge. Le mode est lu dans `mode_actuel` (teslasmartcharge bascule seul en Stand-By si la voiture est débranchée ou la cible atteinte).

Avec la priorité Tesla, la limite de charge de la batterie passe à 0 W et le surplus part vers la voiture. Comme teslasmartcharge confirme une hausse pendant 10 s et une baisse pendant 60 s, energyManager laisse la voiture monter (1 minute au plus, tant que l'injection reste sous 1500 W) avant de donner le surplus à un autre consommateur ou de brider les Hoymiles.

Avec la priorité Batterie, la batterie se charge à pleine puissance jusqu'au seuil de SOC réglé avec le curseur du widget ; au-delà, la Tesla passe d'abord. Ce seuil est envoyé à la commande « Définir Seuil Bat Maison » de teslasmartcharge (détectée automatiquement ; un champ facultatif de l'équipement Tesla permet de la désigner à la main).