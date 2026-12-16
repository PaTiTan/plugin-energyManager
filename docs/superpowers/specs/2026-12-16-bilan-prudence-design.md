# Bilan mesuré et prudence apprise — conception

Date : 2026-12-16. Statut : en attente de validation.

## 1. Intention

Le but de l'utilisateur est de **payer le moins cher possible à EDF** (facture globale, heures pleines et creuses). Aujourd'hui le plugin ne mesure pas son résultat : impossible de savoir s'il atteint ce but ni quelle règle rapporte. Deux évolutions :

1. **Bilan mesuré** : chaque jour enregistré, consultable par jour, mois et saison, en kWh et en €, avec une comparaison entre jours pilotés et jours de référence (simulation, pilotage désactivé).
2. **Prudence apprise** : le plan cale la marge sur les erreurs passées de Solcast au lieu du scénario fixe « plus de nuages ».

## 2. Objectifs, non-objectifs, anti-objectifs

**Objectifs**
- Une ligne de mesures par jour, gardée 400 jours.
- Onglet **Bilan** dans la fenêtre Messages (avec Messages et Plan), boutons **Jour / Mois / Saison**.
- Coût en € figé au prix du jour (`price_hp`, `price_hc` existants).
- Commandes info historisées du jour pour les courbes Jeedom.
- Plan solaire = prévision normale × rapport appris (« 4 jours sur 5 »), affiché.

**Non-objectifs**
- Pas de calcul « et si j'avais rechargé en HC » (idée notée pour plus tard).
- Pas d'abonnement ni de taxes : le coût est l'énergie achetée × prix du kWh.
- Pas de reconstitution d'un historique antérieur à la mise à jour.

**Anti-objectifs**
- Un chiffre estimé présenté comme mesuré (bridage, pertes : toujours marqués « estimé »).
- Une journée mal mesurée (démon arrêté) qui fausse moyennes ou prudence.
- Un plan plus optimiste que la prévision normale de Solcast.
- Du JSON dans la configuration.

## 3. Mesures d'une journée

Accumulées à chaque cycle (comme `recordReal`), puis figées au premier cycle après minuit :

| Mesure | Source |
|---|---|
| Achat EDF en HP / en HC (kWh) | réseau > 0, classé par créneau tarifaire au moment du cycle |
| Renvoi au réseau (kWh) | réseau < 0 |
| Solaire (kWh) | production |
| Charge / décharge batterie (kWh) | puissance batterie |
| SOC au début / à la fin | premier / dernier cycle du jour |
| Soleil bridé (kWh, estimé) | estimation du moteur (`hoy_hidden`) intégrée |
| Durée mesurée, durée par mode | réel piloté / simulation / pilotage désactivé |
| Prévision Solcast normale et prudente du jour | premières prévisions du jour |
| Prix HP et HC du jour | configuration |

Calculs : maison = solaire + achat − renvoi + décharge − charge ; coût = HP × prix HP + HC × prix HC ; autoconsommation = (solaire − renvoi) / solaire ; autonomie = (maison − achat) / maison ; pertes batterie (estimé) = charge − décharge − (SOC fin − SOC début) × capacité.

Un jour est **complet** si au moins 80 % de la journée a été mesurée ; son **mode** est celui qui a duré le plus. Les jours incomplets sont affichés mais exclus des moyennes et de la prudence. Prix non renseignés : pas de €, les kWh restent.

**Stockage** : clé de configuration `bilan_days`, une ligne par jour au format texte `v;v;…`, lignes séparées par `|`, 400 jours au plus. Le jour en cours vit dans le cache.

## 4. Onglet Bilan

- **Jour** : aujourd'hui (en cours) et les 7 jours précédents, une ligne chacun : coût, achat HP/HC, renvoi, autoconsommation, autonomie, mode.
- **Mois** : mois en cours et précédents (12 au plus) : totaux, coût, moyenne par jour.
- **Saison** : hiver (déc.–fév.), printemps, été, automne : mêmes totaux.
- Sous chaque période : **comparaison** coût moyen par jour complet « piloté » contre « référence » (simulation + désactivé), quand les deux existent ; sinon « pas encore de jours de référence : passe quelques jours en simulation pour comparer ».
- Bridage et pertes en gris avec la mention « estimé ».
- Le widget lit une commande info **Bilan** (JSON résumé calculé par le démon, publiée quand elle change).

Commandes info historisées, mises à jour à la clôture du jour : **Coût du jour (€)**, **Achat HP du jour**, **Achat HC du jour**, **Renvoi du jour**, **Autoconsommation du jour (%)**.

## 5. Prudence apprise

- Pour chaque jour complet dont la prévision normale du matin est d'au moins 1 kWh : rapport = (solaire + bridé estimé) / prévision normale.
- Rapport retenu = le **20e centile** des rapports des 30 derniers jours valables (atteint ou dépassé 4 jours sur 5), plafonné à 1.
- Au moins **10** jours valables : le plan et le prêt au ballon utilisent prévision normale × rapport retenu, partout où le scénario prudent servait. Moins de 10 jours : scénario actuel (« plus de nuages »).
- Affiché dans le résumé du plan et dans l'onglet Bilan : « prudence apprise : 72 % (30 jours) » ou « prudence : scénario Solcast (6 jours appris sur 10) ».

## 6. Approches envisagées

1. **Mesures accumulées par le démon + ligne par jour en configuration texte** (retenue) : indépendant des compteurs utilisateur (facultatifs), précis au créneau tarifaire près, durable.
2. Relire l'historique Jeedom des compteurs du jour : dépend de compteurs facultatifs, pas de découpage HP/HC fiable, pas de batterie ni de mode.
3. Stocker dans le cache seul : perdu à un vidage du cache ; rejetée pour 400 jours de bilan.

## 7. Laissé au constructeur

Ordre exact des champs d'une ligne, noms des fonctions, mise en page de l'onglet dans le style existant, découpage des tests.
