# Journée prévue : graphique « qui alimente la maison ? » (conception courte)

Date : 2026-12-17. Version visée : 0.29.0. Approuvée par l'utilisateur le 2026-12-17 (maquette E vue dans le navigateur, options 1 et 2 validées).

## Intention

Le graphique « Journée prévue » du widget superpose trois courbes sur deux échelles (kW et %), dans un petit cadre : il faut le décoder. L'utilisateur le veut plus explicite et plus ludique : savoir d'un coup d'œil, heure par heure, d'où vient le courant de la maison (soleil, batterie, EDF) et où en est la batterie par rapport à la réserve de nuit.

## Ce qu'on construit (maquette E)

- **Fond de ciel** sur toute la hauteur du graphique : nuit, aube, jour, couchant ; lune la nuit ; soleil qui glisse sur son arc entre le lever et le coucher calculés. Assombri pour que les barres restent lisibles. Décoratif seulement.
- **Étage du haut : une barre par heure**, empilée par source : soleil direct (jaune), batterie (vert), EDF heures creuses (bleu), EDF heures pleines (rouge). Heures prévues hachurées. Contour pointillé du soleil prévu. Les heures creuses sont nommées sur le fond.
- **Étage du bas : la batterie** (courbe pleine pour le réel, pointillée pour le prévu), ligne de la réserve de nuit, zone vide.
- **Curseur** (glissière sous le graphique ; toucher une barre sur mobile) : colonne de l'heure choisie en surbrillance et bulle : soleil direct, EDF, batterie (%), part de la maison couverte par le soleil. Valeurs estimées marquées « ≈ ».
- **Score d'autonomie du jour** en petit à côté du titre : (conso − achat) / conso. Aujourd'hui : compteurs configurés « achat jour » et « conso jour » (l'utilisateur les a renseignés ; règle : ne jamais recalculer une énergie dont il a un compteur). Demain, ou sans compteurs : calculé depuis le plan (EDF prévu / consommation prévue). Un jour sans consommation connue : pas de score.
- Boutons Aujourd'hui / Demain, Fermer, ligne de texte du plan : inchangés.

## Buts, non-buts

- Buts : lecture immédiate des sources, curseur par heure, score d'autonomie, rendu identique sur le tableau de bord et sur mobile.
- Non-buts : aucune modification du pilotage ni des décisions ; pas de frise des équipements pilotés (écartée, à reprendre plus tard) ; pas de batterie dessinée ni de badges kWh de la maquette C.
- Anti-but : un rendu plus joli mais moins lisible (le ciel ne doit jamais gêner la lecture des barres).

## Approches

1. Le widget déduit le découpage des courbes existantes : simple, mais approximatif et sans test PHP. Écartée.
2. **Retenue** : le plugin fournit le découpage. Passé : l'achat EDF et le flux de la batterie mesurés heure par heure, enregistrés avec le relevé horaire réel existant (cache `energyManager::real`) ; les jours déjà enregistrés sans ces colonnes retombent sur le découpage estimé (« ≈ »). Futur : la simulation du plan (`energyManagerPlan`, où le déficit est déjà calculé heure par heure) range ses résultats par heure au lieu de ne garder que les totaux `edf_hc` / `edf_hp`. Le plan publié ajoute le lever et le coucher du soleil (calcul `energyManagerSolar`, hauteur du soleil).

## Contraintes

- Le widget n'exécute aucune commande d'action ; il lit la commande info `plan` (JSON, `v` : 1) : les nouveaux champs sont ajoutés sans casser l'ancien format (un widget ou un plan ancien reste lisible, sans le nouveau découpage).
- Jeedom : `config::byKey` décode le JSON (stocker en texte) ; une propriété sans « _ » peut être prise pour une colonne MySQL.
- Fichiers PHP modifiés avec l'outil Edit (pas de script Python avec `\'`).
- Tableau de bord et mobile : mêmes scripts (test de diff des scripts de gabarits dans la CI) ; `tests/widget_check.js`, `tests/plan_test.php`, `tests/integration_test.php` à étendre ; PHPStan niveau 6 ; `php -l`.
- Mode Instantané, simulation et vacances : le graphique s'affiche comme aujourd'hui (le plan reste affiché).
- Livraison : changelog 0.29.0, documentation (guide utilisateur) mise à jour, poussée sur `main` ; tag seulement après le retour de test de l'utilisateur.

## Laissé au constructeur

- Géométrie exacte, couleurs, textes de la bulle (en français, comme le reste), accessibilité du curseur (clavier et tactile).
- Nom et forme des nouveaux champs du plan, dans la limite des contraintes ci-dessus.
- Seuil à partir duquel un découpage mesuré remplace l'estimation, et cas limites (heure sans mesure, batterie qui charge pendant l'heure : la part « batterie » n'est comptée que si elle alimente la maison).
