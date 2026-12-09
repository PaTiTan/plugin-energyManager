# Curseur de charge de la batterie — conception

## Intention

Aujourd'hui, dès qu'elle peut charger, la batterie prend jusqu'à 3 680 W avant tout le monde. L'utilisateur veut pouvoir lui laisser moins, pour que le surplus serve aussi au confort (clims, radiateurs), **sans jamais mettre la nuit en danger**. Il choisit un niveau de charge ; le plugin ne le monte que si, d'après la prévision, la réserve de nuit ne serait pas atteinte le soir.

Ce projet est codé **avant** celui des clims : sans lui, en hiver, la batterie absorberait presque tout le surplus avant les clims.

## Objectifs

- Un **curseur vertical à 3 positions** dans l'encadré batterie du widget : **faible 1 000 W**, **moyenne 2 500 W**, **à fond 3 680 W**.
- Le niveau choisi par l'utilisateur est un **minimum** : le plugin peut le **monter** (jamais le descendre) quand la réserve de nuit ne serait pas atteinte à l'heure du « soir » (19 h).
- Le plugin explique son choix dans le widget (« moyenne insuffisante : 41 % prévus à 19 h < réserve 55 % + 5 »).
- **Énergie du ballon apprise** : ce qu'il faut réellement pour amener l'eau jusqu'à la coupure du thermostat, mesuré sur les chauffes passées. Elle sert à la projection du curseur et remplace le calcul physique partout où il est utilisé.
- Retirer « 16 kWh » de l'encadré batterie.

## Hors périmètre

- Relire l'historique Jeedom de la puissance du ballon pour avoir des valeurs dès le premier jour (l'apprentissage démarre à l'installation).
- Plus de 3 niveaux ou un réglage continu.
- La prévision du lendemain (J+1).

## Anti-objectifs

- **Une nuit non couverte** à cause du curseur : en cas de doute (pas de prévision, prévision périmée), on charge à fond.
- Un curseur qui **change de position sans cesse** (au moindre nuage).
- **Descendre sous le choix de l'utilisateur.**
- Casser les règles actuelles : priorité Tesla, cible 95/100 %, tampon sur surplus critique, part du ballon.

## Contraintes

- La limite de charge passe par la commande existante (`cmd_charge_limit`, curseur Victron), avec son retour et sa vérification actuels (`charge_limit`, `checkFeedback`).
- Réglages existants réutilisés : talon (400 W), heure du soir (19 h), réserve de nuit (manuelle ou apprise), capacité batterie, cible 95/100 %, prévision Solcast horaire et scénario « plus de nuages ».
- Moteur pur testé hors Jeedom ; widget dashboard et mobile identiques ; le widget ne lit que des commandes info.

## Approches envisagées

1. **Projection heure par heure jusqu'au soir (retenue)** : à partir de la prévision Solcast pessimiste, on simule chaque niveau (du choix de l'utilisateur vers le haut) et on garde le premier qui atteint la réserve de nuit à 19 h. Elle tient compte de la forme de la journée (soleil le matin, nuages l'après-midi) et s'explique simplement.
2. **Règle simple sur le SOC et l'heure** (« à fond si moins de X % à 13 h ») : écartée, elle ignore la forme de la journée, précisément le cas visé.
3. **Suivi d'une trajectoire de SOC** corrigée en continu : écartée, elle repose sur la même prévision pour plus de complexité.

Pour l'énergie du ballon : **apprentissage par le plugin** pendant les chauffes (retenu), plutôt que relire l'historique Jeedom (dépend de sa durée de conservation, plus lourd).

L'utilisateur a laissé le choix ; approche 1 et apprentissage par le plugin retenus.

## Conception

### Le curseur

- **Niveaux** : faible, moyenne, à fond. Puissances réglables dans la configuration du plugin, défauts **1 000 / 2 500 / 3 680 W** ; « à fond » vaut toujours la limite maximale de charge (`charge_max`).
- **Choix de l'utilisateur** : mémorisé (configuration du plugin). Défaut : **à fond**, pour qu'une mise à jour ne change rien tant que l'utilisateur n'a pas touché au curseur.
- **Niveau effectif** = max(choix de l'utilisateur, niveau nécessaire). C'est lui qui remplace les 3 680 W du cas « charge libre » et de la priorité Batterie (sous le seuil de SOC).
- **Personne d'autre ne veut le surplus** (ajout de la relecture finale) : si aucun consommateur piloté ne veut d'énergie solaire à cet instant (ballon, radiateurs, Tesla en solaire avec de la place), le curseur ne bride pas la batterie : à fond, avec la raison. Sinon le surplus serait écrêté par Hoymiles, contre la règle « consommer d'abord, Hoymiles en dernier recours ».
- **Inchangé** : priorité Tesla pendant que la Tesla charge (0 W), batterie à sa cible 95/100 % (0 W), tampon « surplus critique » (à fond), part du ballon quand le SOC prévu au soir dépasse la réserve.

### Calcul du niveau nécessaire (moteur, pur)

Pour chaque niveau, du choix de l'utilisateur vers « à fond », projection de maintenant jusqu'à l'heure du soir, heure par heure (au prorata pour l'heure en cours) :

1. Soleil de l'heure = prévision Solcast horaire × rapport « plus de nuages » / J+0 (même scénario pessimiste que le ballon).
2. Net = soleil − talon de la maison.
3. Le **ballon** est servi d'abord (puissance théorique, dans la limite de son **besoin restant**), s'il n'est ni terminé ni prévu sur EDF.
4. **Batterie** = min(niveau, net − ballon) quand le net est positif ; quand il est négatif, la batterie fournit le manque (elle se décharge).
5. SOC du soir = SOC + Σ batterie / capacité, borné par la cible 95/100 %.

Le **niveau nécessaire** est le plus faible qui donne un SOC du soir ≥ **réserve de nuit + 5 points**. Si aucun n'y arrive : à fond.

- **Pas de prévision horaire** (Solcast absent, en erreur ou de plus de 6 h) : à fond, avec la raison « pas de prévision : à fond par sécurité ».
- **Après l'heure du soir**, ou batterie déjà à sa cible : le niveau nécessaire est le choix de l'utilisateur (la limite n'a plus d'effet ou d'autres règles s'appliquent).
- **Stabilité** : on monte tout de suite ; on redescend (jamais sous le choix de l'utilisateur) seulement quand le niveau inférieur suffit depuis **30 min** sans interruption. Ce délai ne vaut que pour la montée automatique : un nouveau choix de l'utilisateur s'applique tout de suite (sauf si la projection impose plus haut).
- **Priorité Tesla** : pendant que la Tesla charge en priorité Tesla, la batterie reste à 0 W comme aujourd'hui ; le curseur ne contourne pas cette règle et la projection ne la modélise pas (on ne sait pas quand la Tesla aura fini). C'est la priorité Batterie, avec son seuil, qui protège la batterie dans ce cas, comme aujourd'hui.
- Le moteur rend `info['charge_level']` (choix, niveau effectif, SOC prévu au soir pour chaque niveau essayé, raison) pour le widget, le journal et l'aperçu.

### Énergie du ballon apprise

- **Mesure** : pendant la journée, chaque cycle où le ballon chauffe (puissance > seuil de consommation nulle), on ajoute puissance × durée à l'énergie du jour, quelle que soit la source (soleil, batterie, EDF), y compris si la chauffe est interrompue par un délestage. On note la température de l'eau au début de la première chauffe du jour.
- **Échantillon** : quand le thermostat coupe (détection existante « thermostat atteint »), on enregistre {énergie, température de départ, température d'arrivée}. On garde les **10 derniers** ; on ignore ceux de moins de 0,3 kWh ou de moins de 5 °C d'écart.
- **Estimation du besoin restant** :
  - avec une sonde d'eau : kWh par °C = médiane des échantillons ; température de coupure = médiane des températures d'arrivée ; besoin = kWh/°C × (coupure − eau maintenant). La température mesurée intègre déjà ce qui a été chauffé dans la journée : on ne retire rien d'autre ;
  - sans sonde d'eau : besoin = médiane des énergies − énergie déjà fournie aujourd'hui ;
  - moins de **3** échantillons : calcul actuel (litres × 1,163 × écart à la température nominale).
- **Utilisée partout** où le calcul physique l'était : projection du curseur, SOC prévu au soir pour la part du ballon, plan Solcast du ballon (besoin et heure limite sur EDF).
- Mémorisée côté Jeedom (cache, texte simple, comme l'historique des nuits) ; le moteur la reçoit dans l'état du cycle (`ecs_need_kwh` par ballon).

### Widget

- Encadré batterie : « 🔋 BATTERIE » (sans « 16 kWh »), SOC et puissance à gauche ; **à droite, un curseur vertical à 3 crans** (à fond en haut, moyenne, faible en bas).
- Le cran choisi par l'utilisateur est marqué ; quand le plugin a monté le niveau, le cran effectif est allumé avec « auto ↑ » et la raison en infobulle.
- Un clic sur un cran envoie le choix (commande action).
- Le texte de raison est aussi repris sous le widget avec les autres lignes de décision.

### Commandes Jeedom (Gestionnaire)

- Info `charge_level` (choix de l'utilisateur : `low`/`medium`/`high`), info `charge_level_eff` (effectif), info texte `charge_level_why`.
- Actions `charge_low`, `charge_medium`, `charge_high` (choix de l'utilisateur).
- Configuration du plugin : puissances des 3 niveaux.

### Aperçu « si piloté »

L'aperçu des limites indique le niveau qui serait appliqué : « charge → 2 500 W (moyenne, choix de l'utilisateur) » ou « charge → 3 680 W (auto ↑ : 41 % prévus à 19 h < 60 %) ».

### Tests (moteur)

Niveau de l'utilisateur suffisant (gardé) ; soleil surtout le matin (monté à fond) ; aucun niveau suffisant (à fond) ; pas de prévision (à fond) ; jamais sous le choix ; redescente seulement après 30 min ; après 19 h (choix de l'utilisateur) ; priorité Tesla, cible atteinte et tampon critique inchangés ; ballon servi avant la batterie dans la projection. Énergie apprise : moins de 3 échantillons (calcul actuel), médiane avec sonde, sans sonde, échantillons trop petits ignorés, chauffe interrompue cumulée. Widget : 3 crans, choix marqué, « auto ↑ », plus de « 16 kWh ».

### Documentation et version

Version 0.14.0 : changelog, `index.md` (le curseur, la règle « jamais en dessous de ton choix », la projection, l'énergie apprise du ballon), `CONCEPTION.md` (principe, feuille de route).

## Décisions de l'utilisateur

- Curseur vertical à 3 positions dans l'encadré batterie : faible 1 000 W, moyenne 2 500 W, à fond 3 680 W, pour laisser de la marge aux autres consommateurs.
- Le plugin pilote aussi le curseur pour garantir la réserve de nuit, et le met à fond si nécessaire (soleil le matin plutôt que l'après-midi).
- **Vers le haut seulement** : jamais sous le choix de l'utilisateur.
- L'énergie nécessaire au ballon jusqu'à la coupure du thermostat doit venir de l'historique ou d'un apprentissage interne.
- Retirer « 16 kWh » de l'encadré batterie.
- Ce projet est codé avant celui des clims.

## Mes choix (à vérifier)

- Projection sur le scénario pessimiste Solcast, réserve + **5 points** de marge.
- Sans prévision horaire : à fond.
- Choix par défaut : à fond (rien ne change avant que l'utilisateur ne touche au curseur).
- Montée immédiate, redescente après 30 min.
- Apprentissage du ballon : 10 derniers échantillons, médiane, au moins 3 avant de s'en servir, échantillons de moins de 0,3 kWh ou 5 °C ignorés.
- Puissances des niveaux réglables dans la configuration du plugin.
- La priorité Tesla garde sa règle actuelle (batterie à 0 W pendant la charge de la Tesla) ; la projection ne la modélise pas.

## Laissé au développeur

- La forme exacte du curseur vertical dans le SVG ou par-dessus.
- Le format de stockage des échantillons du ballon.
- Le texte exact des raisons.
