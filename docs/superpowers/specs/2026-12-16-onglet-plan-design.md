# Onglet « Plan » dans la fenêtre de messages — conception courte

Date : 2026-12-16. Statut : validée par le propriétaire.

## Intention

Le plan heure par heure est recalculé toutes les 15 min (plus tôt si la prévision, les habitudes ou la consommation changent), mais l'utilisateur n'en voit qu'un message par jour (« PLAN DU JOUR » du matin) et ceux qu'il demande. Il ne sait donc pas ce que le plugin prévoit au fil de la journée. On veut pouvoir **consulter ce que le plugin prévoit** : chaque nouveau plan, automatique ou demandé, s'affiche dans un onglet « Plan » de la fenêtre de messages.

## Objectifs

- Deux onglets en haut du panneau « Messages du plugin » : **Messages** (contenu actuel) et **Plan**.
- L'onglet Plan liste les plans du plus récent au plus ancien : heure, étiquette **auto** ou **demandé**, texte du plan (le même que celui du « PLAN DU JOUR »).
- Un plan automatique n'entre dans la liste que s'il change nettement par rapport au dernier plan de la liste : **EDF prévu** (heures creuses + heures pleines, aujourd'hui) qui bouge d'au moins **0,5 kWh**, ou **SOC du soir** qui bouge d'au moins **5 points**. Le premier plan de la liste vide entre toujours.
- Un plan demandé (« Nouveau plan ») entre toujours.
- Historique de **24 h**, 40 plans au plus.

## Non-objectifs

- Le calcul du plan et sa fréquence ne changent pas.
- Le « PLAN DU JOUR » du matin reste dans l'onglet Messages, comme aujourd'hui.
- Pas de courbe ni de détail heure par heure dans l'onglet (le volet « journée » existe déjà).

## Anti-objectifs

- L'onglet Plan ne doit pas repousser les autres messages (bilans, questions) : liste séparée.
- Il ne doit pas allumer la pastille de messages non lus.
- Le widget ne déborde pas du cadre 1400 × 800.

## Contraintes

- Le widget ne lit que des commandes info : la liste passe dans le magasin du dialogue déjà publié.
- Scripts identiques dans les templates dashboard et mobile.
- Pas de JSON dans la configuration (la liste vit dans le cache, avec le magasin du dialogue).

## Approches envisagées

1. **Liste séparée `plans` dans le magasin du dialogue, filtrée par seuils** (retenue) : un seul magasin publié, pas de nouvelle commande, purge à 24 h indépendante des messages.
2. Ajouter chaque plan comme message de type `plan` dans la liste commune : rejetée, repousse les autres messages (50 au plus, 7 jours).
3. Publier chaque recalcul sans filtre : rejetée, jusqu'à 96 plans par jour presque identiques.

## Laissé au constructeur

- Noms des clés et fonctions, endroit exact de l'appel (après la publication du plan).
- Présentation précise des onglets dans l'en-tête du panneau, dans le style des boutons existants.
- Texte affiché quand la liste est vide.
