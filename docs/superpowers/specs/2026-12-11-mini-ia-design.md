# « Mini IA » : anticipation et dialogue — conception

Date : 2026-12-11. Statut : validée (v0.16 livrée ; maquette de la v0.17 validée).

## 1. Intention

energyManager réagit aujourd'hui cycle par cycle, avec des règles fixes et deux valeurs apprises (réserve de nuit, énergie d'une chauffe du ballon). On veut qu'il devienne une « mini IA » :

- **il anticipe** la journée en cours et celle du lendemain, à partir des **habitudes de consommation** de la maison et de la **prévision solaire** ;
- **il parle** : il explique ses choix et fait des propositions dans une **fenêtre de dialogue du widget**, auxquelles l'utilisateur répond par **OUI / NON** ;
- **il apprend des réponses** : une proposition acceptée plusieurs fois dans la même situation lui fait proposer d'en faire une règle.

**But économique** : acheter le moins de kWh possible à EDF ; quand l'achat est inévitable, l'acheter en heure creuse. Pas de calcul en euros.

**Principe physique à respecter** : chaque passage par la batterie coûte de l'énergie (micro-onduleur → chargeur → batterie → onduleur au retour). Le soleil utilisé directement ne subit que la perte du micro-onduleur. Le plugin ne fait jamais passer par la batterie ce qu'un consommateur peut prendre directement, sauf si cette énergie serait perdue autrement.

**Fiabilité avant tout** : les règles actuelles et leurs sécurités restent le socle. L'« IA » apprend des valeurs, prévoit, explique et propose ; elle ne contourne jamais une sécurité et ne change jamais une règle sans un OUI de l'utilisateur.

## 2. Objectifs, non-objectifs, anti-objectifs

**Objectifs**

1. Soleil direct d'abord, règle du prêt, chauffe EDF vraiment achetée en heure creuse, période grise (§ 5.1), et rendement de la batterie connu (§ 5.2).
2. Habitudes de consommation apprises sur l'historique Jeedom (§ 5.3).
3. Plan heure par heure jusqu'au lendemain soir, qui nourrit les règles existantes (§ 5.4).
4. Courbes du plan et du réel dans le widget (§ 5.5).
5. Fenêtre de dialogue : explications, questions OUI / NON, imprévus signalés sur Discord (§ 5.6, 5.7).
6. Cinq anticipations (§ 5.8) et apprentissage des réponses (§ 5.9).

**Non-objectifs**

- Pas d'IA générative, pas de modèle d'apprentissage (Python, réseau de neurones) : statistiques simples et règles explicables.
- Pas de tarifs ni de calcul en euros (les statistiques en euros pourront venir plus tard).
- Pas de reconnaissance des appareils dans la courbe globale.
- Pas de saisie libre dans la fenêtre : OUI / NON seulement.
- La demande Discord existante (« ask » du ballon resté froid en fin d'heure creuse) reste telle quelle.
- La réserve de nuit automatique (percentile 75 des 14 dernières nuits) reste telle quelle : c'est un plancher de sécurité.
- Le simulateur n'est pas étendu.

**Anti-objectifs** (échec même si « ça marche »)

- Un ordre que l'utilisateur ne peut pas comprendre en lisant la fenêtre.
- Une réponse tardive appliquée à une situation déjà passée.
- Une règle changée, ou une sécurité levée, sans OUI explicite.
- Des consommateurs qui claquent à chaque nuage, ou un onduleur qui bascule sans cesse.
- Des messages Discord en rafale ou la nuit pour autre chose qu'une alerte technique.
- Une dépendance à un service ou à une machine extérieure.
- Une information propre à une installation dans le dépôt (le plugin est public et générique).

## 3. Contraintes

- Jeedom 4.6, PHP 8.2, aucune dépendance nouvelle. Logique dans des classes **pures** testables sans Jeedom, comme `energyManagerEngine`, `energyManagerPreview` et `energyManagerClim` ; les entrées/sorties Jeedom restent dans `energyManager.class.php`.
- Toute propriété de classe eqLogic/cmd porte le préfixe `_` (règle `DB::getFields`, test `tests/jeedom_rules_test.php`).
- Le widget ne lit que des commandes **info** ; les actions passent par `jeedom.cmd.execute`. Dashboard et mobile restent identiques.
- Lectures d'historique coûteuses : au plus une fois par jour (et au démarrage du démon si rien n'est en mémoire), jamais à chaque cycle.
- Tout est paramétrable dans la configuration du plugin, avec des défauts neutres.
- Discord passe par `sendAlert` (webhook ou commande de message), avec clé de déduplication.
- **Simulation** : plan, courbes, messages et questions fonctionnent ; une proposition acceptée ne produit que des lignes `[SIMULATION]`. **Aperçu « si piloté »** : les nouvelles raisons apparaissent dans les avis.
- **Priorité des règles** (de la plus forte à la plus faible) : sécurités existantes (données périmées, batterie jamais chargée par EDF, réserve de nuit, règles Tesla, Hoymiles en dernier recours) > réponses et règles apprises de l'utilisateur > plan > règles par défaut.

## 4. Approches

| | Approche | Pour | Contre |
|---|---|---|---|
| **A (retenue)** | Module PHP dans le plugin, statistiques simples (médianes), règles, phrases préparées | Tourne sur tout Jeedom, testable comme le reste, chaque chiffre s'explique en une phrase | Ne voit pas seul l'effet de la température sur la consommation (ajout possible plus tard) |
| B | Démon Python avec un modèle d'apprentissage (heure, jour, température) | Prévision un peu meilleure quand la météo joue | Dépendances à installer, plus lourd, difficile à tester, ne sait pas expliquer ses chiffres |
| C | IA générative (LLM) qui lit les données, rédige, voire décide | Dialogue plus naturel | Dépend d'une machine ou d'un service, peut inventer un chiffre, pas générique ; au mieux, reformulation plus tard |

L'utilisateur a choisi **A**.

## 5. Conception

### 5.1 Soleil direct d'abord, prêt de la batterie, période grise

Constat dans le code actuel :

- le ballon démarre quand le surplus mobilisable (injection + charge batterie + Tesla) atteint **70 %** de sa puissance (`start_ratio`) : le reste peut venir de la batterie ;
- le délestage ne se déclenche que sur **soutirage EDF** (ou la nuit). Avec un Victron en ESS, un nuage fait **décharger la batterie** sans soutirage : un ballon ou un radiateur lancé au soleil continue alors sur la batterie. Seule la règle de réserve de nuit coupe le ballon, et seulement si le SOC projeté passe sous la réserve ;
- la limite onduleur n'est mise à 0 W que pendant la charge de la Tesla. Une **chauffe EDF du ballon** en heure creuse est donc, en ESS, alimentée par la batterie : elle la vide pour la soirée, qui est alors achetée en heures pleines.

Nouvelles règles :

1. **Démarrage** : `start_ratio` passe à **100 %** par défaut (réglable de 70 à 100 %). Le surplus mobilisable continue de compter la puissance qui part dans la batterie et celle de la Tesla (c'est du soleil direct détourné, pas une décharge).
2. **Règle du prêt** : la batterie ne prête de l'énergie à un consommateur que le soleil ne couvre pas entièrement (consommateur solaire pendant un nuage, chauffe EDF du ballon) que si les deux conditions sont vraies :
   - (a) après le prêt, la nuit reste couverte : SOC projeté au soir ≥ réserve de nuit ;
   - (b) le soleil le lui rendra : la prévision pessimiste montre, d'ici demain soir, au moins le prêt + `lost_margin_kwh` (défaut 1 kWh) d'énergie solaire qui serait sinon perdue (batterie pleine, injection non absorbée ou écrêtage Hoymiles).

   Avant le plan (v0.17), l'horizon de (b) est ce soir, avec la projection existante. Pas de prêt pendant qu'une Tesla est active (branchée, en solaire, avec de la place) : c'est elle qui prendrait cette énergie. Sans mesure de batterie (`cmd_batt` absente), aucun prêt n'est accordé : la chauffe EDF du ballon se fait onduleur à 0 W (règle 4) et la coupure sur décharge (règle 3) est inactive faute de mesure.
3. **Prêt refusé à un consommateur solaire = délestage** : il est délesté quand la batterie **se décharge** de plus de `batt_draw_off` (défaut 300 W) pendant `batt_draw_hold` (défaut 60 s), comme pour un soutirage EDF : un seul par cycle, dans le même ordre que le délestage existant (radiateurs, puis clims vers le repos, puis ballon). Pour les clims, la décharge compte comme un soutirage dans leur régulation (pas vers le repos, puis repos direct au-delà du seuil existant).
4. **Chauffe EDF du ballon** (heure creuse de l'après-midi, complément validé) : onduleur à **0 W** pendant toute la chauffe, pour qu'elle soit vraiment achetée au tarif creux et que la batterie reste pour la soirée. Exception : si la règle du prêt l'autorise (un peu de soleil, et la prévision dit que la batterie sera rechargée), l'onduleur reste libre et la batterie complète le soleil.
5. **Période grise** : quand la batterie ne tiendrait pas la nuit de toute façon (SOC projeté au soir < réserve de nuit avec la prévision pessimiste ; sans prévision, SOC actuel < réserve), onduleur à **0 W en continu** : la batterie se charge avec le peu de soleil mais ne se décharge plus, ce qui lui évite des cycles au fond. La maison vit alors sur le soleil et EDF. Libération dès que le SOC projeté au soir atteint la réserve + 5 points. Évaluation toutes les 15 min, au plus un changement par heure.
6. **Arbitrage de l'onduleur** : 0 W s'il y a au moins une raison (Tesla en charge, chauffe EDF du ballon sans prêt, période grise, garde des heures creuses de la nuit § 5.8-2), sinon maximum. La raison affichée est la première de cette liste. Les règles 4 et 5 ont chacune une option dans la configuration (activées par défaut). Les retours à l'état sûr existants (donnée périmée, simulation, interrupteur rouge) remettent l'onduleur au maximum, comme aujourd'hui.
7. **Redémarrage** : par la règle de démarrage normale (surplus ≥ 100 % de la puissance, stabilisation de 30 s). Pour éviter le claquement : après une coupure pour décharge, un même consommateur ne redémarre pas avant `restart_min` (défaut 3 min).
8. Les règles existantes restent prioritaires (réserve de nuit, heures creuses EDF du ballon, échéance, Tesla).

Raisons affichées (avis, journal, fenêtre) : « batterie en décharge de 640 W depuis 60 s : le ballon passerait par la batterie (aller-retour ≈ 15 % de pertes) », « prêt accordé : batterie pleine prévue à 13 h, 2,3 kWh de soleil perdus sinon », « chauffe EDF en heure creuse : onduleur à 0 W, la batterie garde 4,1 kWh pour la soirée », « période grise : la batterie ne tiendrait pas la nuit (SOC prévu 38 % < réserve 55 %), elle se charge sans se décharger ».

### 5.2 Rendement de la batterie

- Réglage **rendement aller-retour** (défaut 85 %), utilisé tant qu'aucune mesure n'est disponible. On suppose la même perte à la charge et à la décharge : η_c = η_d = √η.
- **Mesure** quand les compteurs « kWh du jour chargés » et « kWh du jour déchargés » (champs déjà présents, marqués « réservé ») sont configurés : chaque jour à minuit, avec C = kWh chargés, D = kWh déchargés, ΔE = (SOC fin − SOC début) × capacité, on résout C·x − D/x = ΔE (x = √η, racine positive). Jour retenu seulement si C ≥ 2 kWh et |ΔSOC| ≤ 10 points. Médiane des 14 derniers jours retenus, bornée à [70 %, 98 %].
- La valeur utilisée et son origine (réglage ou mesure sur N jours) sont affichées dans la configuration et dans la fenêtre au besoin.
- À vérifier sur une installation réelle : si les compteurs sont mesurés côté batterie (continu), la mesure n'inclut pas les pertes du chargeur et de l'onduleur ; la documentation dira lesquels choisir, et le builder ajoute un facteur de conversion réglable si nécessaire.
- Le rendement entre dans toutes les projections de SOC (§ 5.4 et curseur de charge existant).

### 5.3 Habitudes de consommation

- **Grandeur apprise** : consommation de la maison **hors équipements du plugin**, en kWh par heure : historique de la commande « maison » (`cmd_house`) moins, pour chaque équipement du plugin, l'historique de sa commande de puissance source. Même définition que l'apprentissage de la nuit (`learnNight`).
- **Équipement sans historique de puissance** : le plugin historise désormais sa propre commande « Puissance » de chaque équipement. Pour le passé, les heures concernées sont prises sans correction et la courbe est marquée « partielle » (affichée) tant que 4 semaines complètes ne sont pas réunies.
- **Forme** : une grille 7 jours × 24 heures. Chaque case = médiane des mêmes jour et heure sur les `habits_weeks` dernières semaines (défaut 5, réglable de 3 à 8). Une case a besoin d'au moins 3 valeurs, sinon médiane de tous les jours à cette heure, sinon talon (`talon`).
- **Jours exclus** : jours d'absence (§ 5.8-5) et jours avec moins de 20 h de données.
- **Recalcul** : une fois par jour, au premier cycle après 03:00, et au démarrage du démon si la grille est absente. Stockage en configuration (JSON), comme `night_history`.
- **Classe pure** `energyManagerHabits` : agrégation horaire d'une série (date → W), soustraction, médianes, grille, repli. La lecture d'historique reste dans `energyManager.class.php`.

### 5.4 Le plan

- **Horizon** : de maintenant jusqu'au lendemain 24:00, pas horaire (heure en cours au prorata, comme `projectEvening`).
- **Entrées** : prévision horaire Solcast du jour et du lendemain ; habitudes du jour de la semaine ; besoin du ballon (appris) ; plages HC/HP ; SOC, capacité, cible, réserve de nuit ; rendement ; état des équipements.
- **Prévision du lendemain** : commandes horaires « Jour 1 entre XXh et YYh » de l'équipement Solcast si elles existent (à vérifier sur un vrai équipement Solcast), sinon le total « Prévision J+1 » réparti selon la forme horaire du jour ; sinon pas de plan pour demain (affiché « demain inconnu », et aucune proposition qui en dépend). Scénario pessimiste (rapport « plus de nuages ») pour les décisions, comme aujourd'hui.
- **Simulation heure par heure** : soleil − habitudes ; le ballon est servi d'abord en soleil direct jusqu'à son besoin ; le reste charge la batterie (× η_c, plafonné par le niveau de charge et la cible) ou est « perdu » (injection, écrêtage) ; un manque est pris sur la batterie (÷ η_d) jusqu'au SOC minimum, puis sur EDF, compté en kWh HC ou HP selon la plage.
- **Tesla** : non modélisée, comme dans les projections actuelles. « Perdu » veut dire « non absorbé par la maison, le ballon et la batterie » : une Tesla branchée peut le prendre.
- **Sorties** : par heure, soleil prévu, consommation prévue, SOC prévu, kWh EDF (HC / HP), kWh perdus ; heure de batterie pleine ; heure de fin de chauffe du ballon ; totaux du jour et du lendemain.
- **Recalcul** : toutes les 15 min et à chaque nouvelle prévision Solcast. Classe pure `energyManagerPlan`.
- **Règles existantes nourries par le plan** : `projectEvening`, `chargeLevel` et la projection du surplus du ballon (`projected`) utilisent la consommation des habitudes au lieu du talon fixe, et le rendement. Même règle, meilleures données. Sans habitudes : talon, comme aujourd'hui.
- **Réel** : le plugin agrège lui-même, par quart d'heure, production, consommation maison et SOC depuis minuit (mémoire cache, pas de lecture d'historique pour le widget).
- Commandes info nouvelles sur le Gestionnaire : « Plan » (JSON du plan et du réel), « Habitudes » (origine et état : complètes / partielles / absentes), « Rendement batterie ».

### 5.5 Courbes dans le widget (maquette validée : option B, « résumé repliable »)

- **Ligne de résumé**, toujours visible sous le schéma : une mini-courbe de la batterie d'aujourd'hui (réel en trait plein, prévu en pointillés, réserve de nuit en pointillés fins), puis deux lignes de texte : l'essentiel d'aujourd'hui (« Batterie pleine vers 15 h · EDF prévu 2,4 kWh (1,9 en HC) ») et de demain (« Demain gris : période grise dès 6 h » ou « Demain : 17 kWh de soleil, batterie pleine vers 13 h »). Un bouton **Voir la journée / Replier**.
- **Ouverte**, la courbe complète : bascule **Aujourd'hui / Demain** ; deux bandes, en haut le soleil et la consommation de la maison hors équipements pilotés (kW, prévu en pointillés sur toute la journée, réel en trait plein jusqu'à maintenant, aire sous le soleil réel), en bas la batterie (%), réel jusqu'à maintenant puis prévu à partir de maintenant, réserve de nuit en pointillés ; plages d'heures creuses en fond ; trait vertical à l'heure actuelle ; légende ; phrase de résumé du jour affiché.
- Repliée par défaut ; l'état ouvert n'est pas mémorisé d'un affichage à l'autre.
- **Depuis la v0.18** (maquette de la fenêtre de dialogue) : la journée s'ouvre **par-dessus le schéma**, à sa place, avec un bouton **Fermer** ; elle ne pousse plus le bas du widget.
- Dessin en SVG dans le template (dashboard et mobile identiques), sans bibliothèque, à partir de la commande « Plan ». Couleurs du widget : soleil #f5a623, maison #4ec9b0, batterie #3ecf63, heures creuses #4a90d9 à 12 %.

### 5.5 bis Équipements pilotés actifs dans le schéma

- Au-dessus de la case **Maison** du schéma apparaissent les équipements que le plugin **fait consommer à l'instant** : un ballon ou un radiateur qu'il a allumé (mode auto), une clim qu'il a démarrée et qu'il régule (ou laisse au repos), une Tesla qui charge en mode solaire. Pas un équipement seulement vert mais éteint ou en attente, ni un équipement forcé ON à la main.
- Chaque équipement : une petite case (nom, puissance, origine de l'énergie) reliée à la maison par un fil avec un **flux animé**. **La couleur dit d'où vient l'énergie** : orange = soleil direct, vert = prêt de la batterie (règle du prêt accordée pendant une décharge), bleu = EDF (chauffe EDF du ballon, complément validé).
- Les clims d'une même unité extérieure partagée forment une seule case (puissance du groupe, comptée une fois).
- Au plus trois cases, les plus gros consommateurs d'abord, puis « +N ».
- Le moteur fournit la liste (`info['flows']` : id, origine) ; le plugin l'expose dans une commande info « Flux pilotés » (JSON : nom, puissance, origine) que le widget lit.

### 5.6 Fenêtre de dialogue

- **Messages**, du plus récent au plus ancien, chacun avec heure, type et texte :
  - **plan du jour** : une fois par jour, au premier cycle où la production dépasse le seuil de soleil (au plus tard 09:00) ;
  - **bilan et demain** : une fois par jour à `evening_msg` (défaut 20:00) : ce qui s'est passé (kWh achetés HC/HP, kWh perdus) et ce qui est prévu demain ;
  - **explication** : quand une décision notable change (niveau de charge monté ou redescendu, coupure pour décharge, prêt accordé, onduleur à 0 W pour une chauffe EDF, entrée et sortie de période grise, proposition appliquée, règle apprise appliquée). Pas un message par marche/arrêt : l'aperçu et le journal gardent ce détail. Au plus un message par sujet et par heure ;
  - **question** : texte, boutons **OUI** / **NON**, heure limite, comportement sans réponse (« sinon je fais comme d'habitude ») ;
  - **imprévu** (§ 5.7).
- **Une question n'est jamais bloquante** : le plugin continue selon ses règles. À l'heure limite, la question se grise : « sans réponse, j'ai gardé ma règle ». Une réponse ne s'applique qu'avant l'heure limite.
- **États d'une question** : en attente, OUI, NON, expirée. Une réponse donnée est rappelée sous la question.
- **Conservation** : 7 jours ou 50 messages. Pastille « non lu » sur le widget tant qu'une question attend ou qu'un message n'a pas été vu (vu = fenêtre ouverte).
- **Données** : commande info « Dialogue » (JSON) ; commande action « Répondre » (sous-type message, contenu `id;OUI` ou `id;NON`) ; commande action « Dialogue lu ». La logique (création, expiration, réponse, règles apprises) est dans une classe pure `energyManagerDialog`.
- **Phrases** préparées à l'avance, complétées avec les chiffres calculés.
- **Aspect (maquette validée : option B, sur un widget de 1400 × 800)** :
  - un bouton **Messages** à droite de la ligne « Pilotage actif », avec une pastille orange portant le nombre de messages non lus et de questions en attente ;
  - il ouvre un **volet à droite, par-dessus le schéma** (500 px, toute la largeur si le widget est plus étroit) : titre, boutons **Tout lu** et **Fermer**, liste qui défile ; chaque message porte son type en couleur (plan du jour, explication, imprévu, bilan, question), son heure (« 14:02 », « hier 21:05 », « 09/12 07:42 ») et une pastille s'il est non lu ;
  - **un seul volet ouvert à la fois** (messages ou journée) ; ouvrir l'un ferme l'autre ;
  - **tout tient dans le cadre du widget** quand sa taille est fixée (redimensionnement Jeedom) : le schéma se réduit à la hauteur laissée par le résumé, les équipements et les réglages ; les volets se superposent au schéma et défilent si besoin. Sans taille fixée (mobile), le schéma garde sa largeur et un volet ouvert lui donne au moins 320 px de haut ;
  - ouvrir le volet marque les messages comme lus.

### 5.7 Imprévus

Un imprévu, c'est quand la réalité s'écarte du plan au point qu'il faille l'utilisateur. Il crée un message « imprévu » dans la fenêtre et un message **Discord court** : « energyManager a besoin de toi : <sujet>. Viens voir la fenêtre du widget. »

Imprévus de départ (seuils réglables) :

1. **Consommation anormale** : consommation hors équipements supérieure à l'habitude de plus de max(1 kWh, 50 %) sur les 2 dernières heures. Texte : écart, heure de début, « un appareil oublié ? ».
2. **Soleil très en dessous de la prévision** au point que le plan ne tient plus : réserve de nuit ou chauffe du ballon compromise. Texte : ce qui manque et ce que le plugin a déjà changé.
3. **Absence probable** (question, § 5.8-5).

Garde-fous : au plus un message Discord par sujet et par jour, trois par jour au total, aucun entre 22:00 et 07:00 (le message attend). Les alertes techniques existantes (données périmées, ordre sans retour, injection critique…) ne changent pas.

### 5.8 Les cinq anticipations

1. **Automatique** : prévisions du soir nourries par les habitudes et le rendement (§ 5.4).
2. **Question — garder la batterie pendant les heures creuses de la nuit** : posée au bilan du soir si le plan montre que le soleil de demain ne remplira pas la batterie (aucune énergie perdue prévue demain), que la batterie se viderait en partie pendant les HC de la nuit, et que la maison achèterait des kWh en HP demain avant que le soleil ne prenne le relais. OUI : limite onduleur à 0 W pendant les HC de la nuit (la maison prend EDF au tarif creux), retour au maximum à la fin des HC ou en cas d'erreur (état sûr). Le gain : autant de kWh achetés en HC au lieu de HP. Heure limite : début des HC de la nuit.
3. **Question — sauter la chauffe EDF du ballon cet après-midi** : posée avant l'heure creuse de l'après-midi quand le ballon est sous son minimum mais au-dessus de `ecs_skip_min` (défaut 45 °C) et que le plan prévoit demain assez de soleil pour le chauffer entièrement en direct. OUI : pas de chauffe EDF aujourd'hui (l'échéance et la demande Discord de fin d'HC ne s'appliquent pas ce jour-là). Heure limite : l'heure où la chauffe EDF devrait commencer.
4. **Conseil sans bouton — Tesla** : au bilan du soir, si un équipement Tesla existe et que le plan prévoit demain au moins `tesla_tip_kwh` (défaut 8 kWh) qui seraient perdus : « demain, grand soleil de 10 h à 16 h, bon jour pour charger la Tesla ».
5. **Question — absence** : consommation hors équipements inférieure à 50 % de l'habitude sur les 48 dernières heures. OUI : mode absence ; le plan prend comme consommation la moyenne horaire des dernières 24 h ; ces jours sont exclus de l'apprentissage. Retour détecté quand la consommation repasse au-dessus de 80 % de l'habitude pendant 2 h : message « retour détecté, je reprends tes habitudes ». NON : plus de question d'absence pendant 7 jours.

### 5.9 Apprentissage des réponses

- Chaque question a une **situation** (clé : type de proposition + éléments qui la déclenchent, par exemple « batterie HC nuit / demain gris »).
- Après `learn_count` (défaut 3) réponses **OUI** consécutives pour la même situation, le plugin pose une question de règle : « Tu as accepté 3 fois de suite de garder la batterie la nuit avant un jour gris. Je le fais désormais sans demander ? » OUI → **règle apprise** : la proposition s'applique d'elle-même dans cette situation, avec un message d'explication (« comme convenu le 12/12 »).
- Symétrique pour **NON** : après 3 NON consécutifs, « Je ne te propose plus ça ? » OUI → la question n'est plus posée.
- Une réponse contraire remet le compteur à zéro. Une question expirée ne compte pas.
- Les règles apprises sont listées dans la page de configuration du plugin, avec leur date et un bouton « Oublier ».
- Une règle apprise ne peut appliquer qu'une proposition déjà validée. Elle reste sous les sécurités (§ 3).

### 5.10 Configuration nouvelle (défauts)

Semaines d'habitudes 5 ; rendement aller-retour 85 % ; démarrage en soleil direct 100 % ; décharge de délestage 300 W pendant 60 s ; onduleur à 0 W pendant la chauffe EDF du ballon (activé) ; période grise (activée) ; redémarrage après coupure 3 min ; marge « énergie perdue » 1 kWh ; message du soir 20:00 ; seuil de l'eau pour sauter la chauffe EDF 45 °C ; conseil Tesla 8 kWh ; nombre de réponses avant règle 3 ; seuils d'imprévus (§ 5.7) ; silence Discord 22:00–07:00.

## 6. Livraison

Une conception, quatre versions, un plan d'implémentation par version :

1. **v0.16 — Soleil direct, prêt de la batterie, période grise et rendement** : § 5.1, 5.2.
2. **v0.17 — Habitudes, plan et courbes** : § 5.3, 5.4, 5.5, 5.5 bis et l'anticipation 1. Maquette validée (option B, plus les équipements actifs au-dessus de la maison).
3. **v0.18 — Fenêtre de dialogue et imprévus** : § 5.6, 5.7 (plan du jour, bilan, explications, imprévus 1 et 2). Maquette validée : option B (bouton Messages, volet par-dessus le schéma, journée par-dessus le schéma, tout tient dans le cadre). La commande « Répondre » et les boutons OUI / NON sont livrés ; les questions elles-mêmes arrivent en v0.19.
4. **v0.19 — Propositions et apprentissage** : § 5.8 (2 à 5), 5.9. Livrée : la question 2 est décidée par deux simulations du plan (batterie libre, batterie gardée pendant les heures creuses de la nuit) ; elle n'est posée que si les achats en heures pleines baissent d'au moins 0,5 kWh.

Tests : `tests/habits_test.php`, `tests/plan_test.php`, `tests/dialog_test.php`, compléments à `engine_test.php` (soleil direct), `charge_test.php` (projections) et `widget_check.js`. Documentation utilisateur et changelog à chaque version.

## 7. Laissé au builder

- Noms exacts des commandes horaires J+1 du plugin Solcast (à lire sur un vrai équipement).
- Côté AC ou DC des compteurs d'énergie de la batterie, et facteur de conversion éventuel (§ 5.2).
- Format JSON des commandes « Plan » et « Dialogue », découpage interne des classes pures.
- Textes exacts des messages, dans l'esprit des exemples.
