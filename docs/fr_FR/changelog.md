# Changelog

## 0.31.1

Issu des premiers jours de la 0.31.0.

- **Onduleur réglé à la main : ta valeur l'emporte sur la garde de la batterie.** Avec le curseur de décharge en manuel (voyant rouge), le plugin remettait 0 W dans les 30 s quand la batterie était sous le plancher (vacances) ou en période grise. Maintenant ta valeur est envoyée et tenue jusqu'au **SOC mini** ; la batterie est ensuite gardée jusqu'à avoir regagné 5 points. La Tesla en charge et une chauffe EDF du ballon gardent la priorité.
- **Prévision recalée en cours de journée.** À chaque heure de soleil terminée, la suite de la journée est relevée ou baissée d'après la production mesurée. Le recalage est volontairement prudent : essayé sur 13 jours d'hiver, il réduit l'erreur d'un jour bien plus beau que prévu sans dégrader les autres.
- **Capteur solaire lent : le plugin fait avec.** Le blocage des démarrages quand les mesures se contredisent (0.31.0) disparaît. À la place, un consommateur ne démarre que si le surplus suffit sur **trois relevés de suite** : sur les mêmes 13 jours, 73 % des départs sont suivis d'un surplus suffisant, contre 55 %. Quand la production est en retard, elle est estimée d'après la batterie et le réseau.
- **Vacances** : plus d'alerte « température nominale non atteinte » pour un ballon laissé froid exprès.
- Journal détaillé : rapport de recalage de la prévision (`forecast_rebase`), code `OND_MANUEL`.
- Tests : `tests/engine_test.php` (DS1 à DS8 revus, MI1 à MI9, VD1, VD2), `tests/bilan_test.php` (BR1 à BR9), `tests/integration_test.php` (RB1, RB2).

## 0.31.0

Issu de l'étude de onze jours de journal détaillé.

- **Hoymiles : la batterie absorbe avant tout bridage.** Le plugin limitait les micro-onduleurs dès 300 W injectés, même batterie à moitié vide : 61 fois en six jours, toujours avec au moins 1 000 W de place. La batterie met de quelques secondes à quelques minutes à démarrer sa charge, et le bridage supprimait le surplus qui l'aurait lancée ; un achat EDF suivait, la limite remontait, et ainsi de suite. Maintenant, sous sa cible, elle a **4 minutes** pour prendre le surplus (**2** si elle charge déjà au maximum). La limite ne baisse tout de suite que si la batterie est pleine ou si l'injection approche le maximum légal. Rejoué sur les mêmes journées : 1 réduction au lieu de 61. Avec une Tesla en mode Solaire, rien ne change. L'alerte « Injection critique » a la même patience.
- **Un relais qui n'obéit pas est signalé.** Un ordre marche / arrêt est suivi jusqu'à ce que l'état relu change : répétitions espacées (20 s, 30 s, 1 min, 2 min, puis 5 min) au lieu d'un envoi toutes les 10 s, et un message après 3 essais sans effet en une minute. Un changement fait par autre chose que le plugin est noté au journal détaillé. Demande une commande d'état sur l'équipement.
- **Période grise avec plancher** (nouveau réglage, **35 %**) : au-dessus, la batterie sert la maison en heures pleines et garde sa charge en heures creuses ; en dessous, elle est gardée comme avant, et doit regagner 5 points. Le plan et les messages en tiennent compte. **En vacances**, la batterie est gardée sous ce même plancher : elle descendait jusqu'au SOC mini et y restait. Mets **100** pour retrouver la garde totale.
- **Prévision étalonnée heure par heure** : dès 5 jours mesurés, chaque heure a son propre rapport « soleil réel / prévu » (30 à 100 %). Une ombre d'hiver l'après-midi ne fait plus baisser la prévision du matin. En attendant, l'étalonnage du jour entier continue.
- **Habitudes : plus d'heure apprise à 0 kWh.** Quand l'énergie du ballon est relevée une heure trop tôt ou trop tard, l'heure vidée est mise en commun avec sa voisine, ou laissée inconnue. Corrigé au prochain apprentissage (après 3 h).
- **Mesures décalées** : le solaire, le réseau et la batterie ne sont pas relevés au même instant. Quand elles se contredisent (maison négative de plus de 150 W), le plugin ne démarre et ne bride rien, 60 s au plus. Une mesure manquante est remplacée par sa dernière valeur pendant 30 s au lieu d'arrêter le pilotage au premier cycle.
- **Journal détaillé** : âge de chaque mesure, résultat de chaque ordre (obéi ou non, délai, essais), changements extérieurs, prévision Solcast brute, position du soleil, code court par ordre, et un champ **Commandes à ajouter au journal** (état du Victron, index du compteur, appareils…). Plus léger : la description des équipements n'est plus répétée à chaque cycle, ni une alerte quotidienne déjà donnée. La clé API du plugin n'est plus envoyée.
- Tests : `tests/engine_test.php` (HB1 à HB14, DS1 à DS5, GF1 à GF11, OW1 à OW10), `tests/bilan_test.php` (BH1 à BH11), `tests/plan_test.php` (P16), `tests/habits_test.php` (S5 à S7, H2 revu), `tests/journal_test.php` (J2 à J2e), `tests/dialog_test.php` (E3c, OD1, OD2), `tests/solar_test.php` (AZ1 à AZ3), `tests/integration_test.php` (OI, MM, JX, SH, GI, AU).

## 0.30.3

- **Prêt manuel au ballon : plus de coupure pour décharge**. Le 24/12, prêt réglé à 1 000 W, la batterie mesurait 1 029 à 1 196 W de décharge (pertes de conversion du MultiPlus comprises) : le plugin a coupé le ballon 5 fois (13 h 25, 13 h 59, 14 h 02, 14 h 07, 14 h 10) en croyant le plafond dépassé. Le plafond est tenu par la limite de l'onduleur : tant que le prêt manuel est actif, le ballon n'est plus coupé pour décharge de la batterie. Le délestage pour achat EDF reste actif hors heure creuse. Le prêt s'arrête au SOC mini (10 % par défaut) ; le curseur à 0 W refuse toujours toute décharge.
- **Relais du ballon coupé à répétition par autre chose que le plugin** (scénario, thermostat externe, module du relais) : 3 coupures en 10 minutes, l'eau déjà au minimum (50 °C par défaut), et la chauffe est considérée terminée pour la journée. Le plugin ne le rallume plus avant le lendemain, et un message l'explique dans l'onglet Messages. Le 24/12, un scénario réactivé avait coupé le relais 38 fois entre 14 h 36 et 15 h 05, et le plugin l'avait rallumé à chaque fois.
- **Prévision étalonnée** : Solcast était trop optimiste (14,4 kWh réels pour 22,2 prévus sur 5 jours, 9,6 pour 12,2 le 24/12). La prévision normale (aujourd'hui, demain et le profil horaire) est multipliée par la médiane de « soleil réellement atteint / prévision » des 14 derniers jours complets, bornée entre 50 % et 100 %, dès 5 jours. L'onglet Bilan l'affiche, par exemple « Prévision étalonnée : 72 % de Solcast (médiane de 7 jours) ». Le bilan garde la prévision brute : l'étalonnage n'apprend jamais sur lui-même.
- **Période grise la nuit** : le SOC prévu affiché descendait sous zéro après minuit (−4 %), puis remontait d'un point tous les quarts d'heure, car la projection courait jusqu'au soir suivant sans le soleil du matin. La nuit, le texte, le widget et les messages gardent maintenant le SOC prévu du jour, jamais sous 0 %. La décision ne change pas.
- Tests : `tests/engine_test.php` (U5 à U8, PM15, CW1 à CW7, GN1 à GN3), `tests/bilan_test.php` (BL12), `tests/integration_test.php` (CI1 à CI3, LB4).

## 0.30.2

- **Prêt manuel au ballon = un ordre** : le curseur rouge de la case du ballon n'était qu'un plafond du prêt automatique. Le 22/12, réglé à 1 000 W à 14 h 13, il n'a rien fait : à 14 h 20 la chauffe EDF de l'heure creuse a mis l'onduleur à 0 W (« la batterie garde sa charge pour la soirée », avec la période grise) et la batterie n'a rien délivré. Maintenant, tant que le ballon chauffe, l'onduleur est limité à ce plafond (au plus son maximum) : la période grise, la garde de chauffe EDF et celle des heures creuses de la nuit sont levées pour lui. Quand le ballon s'arrête (thermostat atteint), la batterie reprend le pilotage d'avant (0 W si une garde tient, sinon le maximum). Décision humaine, donc au-dessus de tout, Tesla comprise (teslasmartcharge régule seul sur le solaire disponible ; à revérifier l'été), sauf un plancher : le plugin arrête lui-même le prêt au SOC mini (il n'écrit rien au Victron).
- **Démarrage du ballon avec un prêt** : le prêt compte dans le surplus nécessaire pour démarrer sur le solaire (surplus + prêt ≥ puissance du ballon), à toute heure et même en mode Instantané. Sans assez de soleil, le ballon ne démarre qu'en heure creuse de l'après-midi et chauffe alors avec le prêt.
- **Prévisions** : la simulation du soir (prêt automatique, soleil perdu) et le plan de la journée (chauffe EDF de l'heure creuse) comptent maintenant la décharge de ce prêt.
- Tests : `tests/engine_test.php` (PM1 à PM14), `tests/plan_test.php` (P15 à P15e), `tests/dialog_test.php` (E4b).
- Conception : `docs/superpowers/specs/2026-12-23-pret-manuel-ballon-design.md`.

## 0.30.1

- **Prévision Solcast la nuit** : de minuit au premier rafraîchissement de Solcast le matin (vers 6 h), le plugin n'avait plus de prévision heure par heure pour la journée et l'écrivait chaque nuit au journal (« aucune commande « Jour 1 entre XXh et YYh » lisible, prévision horaire ignorée »). Le plugin Solcast du market ne donne en effet des heures que pour le jour même, pas pour J+1. Le total J+1 est maintenant réparti selon la forme horaire de la veille, exactement comme le plugin le faisait déjà pour « demain » juste avant minuit : le plan, le curseur de charge et le plan du ballon gardent une prévision horaire toute la nuit, et l'avertissement disparaît. Le journal l'indique (« heures du jour réparties selon la forme d'hier »).
- **Demain connu toute la nuit** : pendant ce même créneau, le lendemain était inconnu jusqu'au rafraîchissement du matin. Le plugin prend maintenant la « Prévision J+2 » de Solcast (et son scénario « avec plus de nuages »), répartie elle aussi selon la forme horaire de la veille. Le journal donne le total J+2 lu.
- Tests : `tests/integration_test.php` (SC1 à SC3 : équipement Solcast sans heures J+1, récupéré hier soir ou aujourd'hui, avec ou sans J+2).

## 0.30.0

Audit : un journal détaillé de tout ce que fait le plugin, envoyé chaque nuit dans un dépôt GitHub privé.

- **Journal détaillé** (nouvelle section **Audit et journal** de la configuration, activé par défaut). À chaque cycle, une ligne garde tout ce que le plugin a lu et décidé, valeurs brutes et sans moyenne : mesures, limites, plafonds, curseur de charge, prévision, état complet de chaque équipement, décision et raisonnement du moteur, sa mémoire (minuteries), chaque ordre avec son sort (envoyé, simulé, répété, en échec), alertes, étapes en erreur, durée du cycle, et la valeur de chaque commande liée dans la configuration. Les données lentes (plan, prévision Solcast heure par heure, bilan, dialogue, habitudes, configuration du moteur…) sont écrites quand elles changent, et chaque clic sur une commande du plugin est noté. Jusqu'ici, le journal Jeedom ne gardait que ses 500 dernières lignes et l'historique ne gardait que des moyennes horaires au-delà de 2 heures : une décision de la veille ne pouvait plus être expliquée.
- Les fichiers sont dans `data/journal` (un par jour, compressé une fois la journée finie), **7 jours** gardés, exclus des sauvegardes de Jeedom. Une écriture impossible n'arrête jamais le pilotage (une alerte par jour au plus).
- **Envoi vers GitHub** : chaque nuit à 00 h 05, la journée de la veille part dans un **dépôt GitHub privé** que vous choisissez (dépôt et jeton « fine-grained » à renseigner), avec l'état complet de l'installation et ce qu'il reste du journal Jeedom du plugin. Rattrapage des jours manqués, nouvel essai toutes les heures, alerte si le jeton est refusé ou si la veille n'est pas envoyée à midi. Bouton **Envoyer maintenant** pour envoyer le jour en cours sans attendre (il sert aussi de test). L'envoi a sa propre tâche Jeedom, hors du démon.
- **Confidentialité** : tout est envoyé en clair sauf le jeton GitHub (jamais envoyé ni journalisé) et l'URL du webhook Discord (masquée). Un dépôt public est refusé.
- Aucun changement du pilotage.
- Tests : `tests/journal_test.php` (lignes, mises à jour, jours, purge, clés d'accès), `tests/github_test.php` (client GitHub, jeton jamais affiché), `tests/integration_test.php` (écriture par le démon et les clics, instantané, envoi de nuit, rattrapage, envoi immédiat, verrou, alertes), `tests/jeedom_rules_test.php` (clés de cache toutes listées, configuration, dossier `data/` ignoré par Git).

## 0.29.0

Widget : la journée prévue se lit d'un coup d'œil.

- **Qui alimente la maison, heure par heure.** Le graphique « Journée prévue » (bouton **Voir la journée**) montre maintenant une **barre par heure**, empilée par source : soleil direct (jaune), batterie (vert), EDF en heures creuses (bleu) et EDF en heures pleines (rouge). Les heures à venir sont hachurées ; le contour pointillé garde le soleil prévu et la bande pâle le scénario « plus de nuages ». Les barres représentent la maison hors équipements pilotés, comme avant. Dessous, la batterie a son propre étage (réel en trait plein, prévu en pointillés, réserve de nuit en vert pointillé).
- **Ciel.** Le fond suit le jour : nuit, aube, jour, couchant, avec la lune la nuit et le soleil qui glisse sur son arc à l'heure affichée. Il est décoratif et assombri pour ne pas gêner la lecture. Il demande le lever et le coucher du soleil : **nouvelle section « Soleil (lever et coucher) » de la configuration**, deux commandes info (heure du lever, heure du coucher ; formats 8:41, 8h41, 841, 0841 ou horodatage Unix). Sans elles, ou avec une valeur illisible, le fond reste uni, sans soleil ni lune. Demain reprend les heures d'aujourd'hui.
- **Curseur et bulle.** Une glissière sous le graphique (utilisable au clavier, ou en touchant une barre) choisit l'heure détaillée dans une bulle : soleil direct, EDF (heures creuses ou pleines), batterie en %, et la part de la maison couverte par le soleil. La bulle s'ouvre par défaut sur l'heure en cours (midi pour demain). « pas de mesure » quand l'heure n'a pas été mesurée.
- **Score d'autonomie du jour**, à côté du titre : part de la consommation non achetée à EDF. Aujourd'hui, il vient de vos compteurs « achat jour » et « conso jour » (s'ils sont tous deux renseignés), sinon du plan ; demain, du plan.
- **Découpage mesuré.** Le relevé horaire enregistre désormais aussi la décharge de la batterie, et le plan publie l'achat EDF et la batterie réels de chaque heure passée ; les heures à venir viennent de la simulation du plan. Les heures déjà relevées avant la mise à jour, sans mesure de la batterie, sont **estimées** (valeurs précédées de « ≈ » dans la bulle) : le soleil direct est connu, le reste est attribué à la batterie si son niveau baisse, à EDF sinon.
- Aucun changement du pilotage. Plan publié : champs ajoutés seulement (`mix`, `rise`, `set`, `real.edf`, `real.bat`), un ancien widget continue de fonctionner.
- Tests : `tests/plan_test.php` (découpage par source), `tests/solar_test.php` (lecture de l'heure), `tests/integration_test.php` (relevé réel, lever et coucher dans le plan), `tests/widget_check.js` (barres, ciel, curseur, bulle, autonomie).

## 0.28.3

Widget : voyant du ballon.

- **Le voyant du ballon sur le schéma a maintenant le même aspect que les autres voyants vert / rouge du plugin** (liseré sombre, halo, mêmes teintes). Il était plus grand, sans liseré ni halo, et d'un rouge légèrement différent. La zone cliquable reste plus large que le point.
- Tests : `tests/widget_check.js` (FB4, FB4b, FB5), dashboard et mobile.

## 0.28.2

Habitudes : la consommation des clims hors des heures de pilotage est gardée.

- **Une clim allumée à la main le soir ou la nuit entre maintenant dans les habitudes.** Jusqu'ici, le plugin retirait toute la consommation de chaque clim de celle de la maison pour apprendre les habitudes : une clim que vous allumiez vous-même en soirée, l'été surtout, n'apparaissait dans aucune prévision (SOC du soir, nuit, plan), et la batterie se vidait plus vite que prévu. Le plugin ne retire maintenant la clim que pendant les heures où il la pilote : de 6 h jusqu'au soir du jour (heure du soir calculée pour chaque jour de la période apprise) plus 30 minutes, le temps de l'arrêt du soir. Le reste de sa consommation fait partie des habitudes de la maison. Rien à régler. Les habitudes sont réapprises chaque nuit après 3 h : la ligne « Habitudes : maison … ; à retirer : … » du journal indique « heures pilotées seulement » pour chaque clim.
- Tests : `tests/habits_test.php` (sélection des heures pilotées) et `tests/integration_test.php` (apprentissage complet avec une clim allumée à midi et à 22 h).

## 0.28.1

Correctifs.

- **Dialogue : un clic ne se perd plus.** Une réponse (OUI / NON), « Dialogue lu » ou « Oublier » pouvait disparaître sans un mot quand un autre clic arrivait au même instant, ou pile au moment où le plugin relevait les clics (Jeedom ne sait pas protéger une valeur du cache lue puis réécrite). Les clics et la relève passent maintenant chacun à leur tour, grâce à un verrou dans le dossier temporaire de Jeedom. Si ce verrou est impossible (dossier illisible), le plugin travaille comme avant et écrit au journal une ligne d'avertissement « Dialogue : verrou de la file impossible » (au plus une toutes les 10 minutes).
- **Retour d'une limite (Hoymiles, charge batterie, onduleur) : relecture demandée même quand sa valeur paraît bonne.** Quand le retour d'information d'une limite avait été relevé avant l'ordre, le plugin ne demandait la relecture (action « Rafraîchir » de l'équipement) que si sa valeur différait de l'ordre. Un retour périmé qui portait par hasard la valeur ordonnée pouvait donc être pris pour une confirmation sans que rien n'ait été relu. La relecture est maintenant demandée dans tous les cas (5 s après l'ordre, au plus toutes les 30 s) et l'ordre est confirmé, ou signalé, d'après la valeur relue. Si le retour ne se met pas à jour malgré la relecture, rien ne change par rapport à avant : pas d'alerte en plus.
- **Plan : le SOC du soir est calculé à la minute exacte du soir, comme dans le pilotage.** Le plan arrondissait le soir à l'heure pleine suivante (un soir à 18 h 27 comptait la consommation jusqu'à 19 h) : « Batterie à X % au soir » était de 4 à 5 points plus bas que le SOC prévu qui sert à décider (période grise, prêt de la batterie), et le plan pouvait annoncer « période grise dès 6 h » alors que le pilotage n'en déclenchait pas. Les deux calculs donnent maintenant le même résultat à un demi-point près ; si le soir est déjà passé, le SOC du soir est le SOC actuel. Les différences voulues restent : le plan s'arrête au SOC minimal de la batterie et compte les achats EDF, il suit aussi les plafonds manuels de charge du widget, que le pilotage ne regarde pas pour ses projections.
- **Configuration : les prix du kWh ne sont plus dans « Réservés ».** Ils servent au bilan depuis la 0.21.0 (facture en euros), mais la page les rangeait encore parmi les champs que le plugin ne lit pas. Ils sont maintenant dans la section « Tarification EDF », avec leur explication (les deux prix sont nécessaires pour avoir les euros). Même réglage : rien à ressaisir.
- **Documentation remise à jour** (guide utilisateur, installation, conception) pour les versions 0.18.1 à 0.28.1 : limites et plafonds manuels, case du ballon, onglets Plan et Bilan, prudence apprise, flèches de comparaison avec hier, valeurs en direct, liste de vérifications après mise à jour. Plusieurs passages devenus faux sont corrigés (heure du bilan du soir, voyant du ballon, ligne « Si piloté » sous le schéma, compteurs et prix « réservés »).
- Tests : `tests/integration_test.php` (verrou du dialogue entre plusieurs processus, relecture du retour d'une limite), `tests/plan_test.php` (le plan et le pilotage donnent le même SOC du soir, mêmes entrées) et `tests/mock/core.inc.php`. La configuration PHPStan ne contenait plus qu'une règle d'exclusion devenue sans objet : elle est retirée.

## 0.28.0

Widget : puissances affichées en direct.

- Les valeurs en W de la production solaire, du réseau (EDF), de la batterie, du SOC et de la maison s'affichent dès que la mesure change, sans attendre le cycle du plugin (10 s par défaut). Le widget s'abonne pour cela directement aux commandes configurées comme sources ; une valeur vide ou illisible est ignorée.
- Le pilotage ne change pas : le plugin décide toujours à chaque cycle. Les éléments calculés par le plugin (bulles de répartition, décision, plan, kWh du jour et flèches) restent donc mis à jour à chaque cycle, ce qui peut créer un petit décalage de quelques secondes avec les watts affichés.

## 0.27.0

Revue complète du code : plugin plus léger et plus réactif, sans changement de fonctionnement.

- Les requêtes web (affichage du widget, clic sur un bouton, page de configuration) ne chargent plus que le code dont elles ont besoin : le code du démon est à part et les modules (moteur, clims, dialogue, bilan…) se chargent à la demande. Le fichier lu à chaque requête est deux fois plus petit.
- Un cycle du démon fait beaucoup moins de requêtes en base : la liste des équipements est lue une fois au lieu de neuf, chaque commande configurée n'est cherchée qu'une fois, et les commandes d'un équipement sont lues d'un coup au lieu d'une requête par commande publiée (une soixantaine par cycle auparavant).
- Code mort et vérifications redondantes retirés.

## 0.26.1

Ballon : réglages obsolètes retirés.

- Les deux réglages « Voyant vert : eau montée au moins à » et « Voyant rouge : eau restée sous » disparaissent de l'équipement Ballon : ils ne servaient plus à rien. Le voyant du ballon dans le widget reste rouge le matin et passe au vert quand la chauffe thermostatique a été atteinte (consommation retombée à zéro).

## 0.26.0

Schéma : comparaison avec hier, case Solaire qui se remplit, flux plus lisibles.

- Sous les valeurs en W des cases Solaire, Soutirage EDF et Maison, les kWh du jour restent affichés (sans les mots « prod. jour », « achat jour », « conso jour »). À leur droite, une **petite flèche** compare l'énergie du jour avec le **total de la journée d'hier** : montante = plus haute, descendante = plus basse, horizontale bleue = à peu près égale (à 1 kWh près). La couleur dit si c'est mieux : pour le solaire, verte quand il y en a plus et rouge quand il y en a moins ; pour l'achat EDF et la maison, rouge quand c'est plus haut et verte quand c'est plus bas. Le matin, tout est logiquement plus bas qu'hier. Elle se met à jour en direct et son infobulle donne l'écart en kWh. Les compteurs de la section « Compteurs d'énergie du jour » de la configuration sont nécessaires ; la veille du premier jour n'étant pas connue, il n'y a pas de flèche ce jour-là.
- La case **Solaire** se remplit de jaune pâle, comme la case Batterie, selon la puissance solaire actuelle ; le maximum est la limite solaire maximale connue du plugin (sans elle, pas de remplissage).
- L'épaisseur des flux (solaire, EDF, batterie, maison) varie deux fois plus avec la puissance : de 2,2 à 15,8 au lieu de 2,2 à 9.
- Le plugin garde en mémoire le dernier relevé de chaque compteur du jour pour pouvoir comparer le lendemain.

## 0.25.0

Les équipements pilotés affichent leurs sources d'énergie au-dessus de la maison.

- Chaque bulle d'équipement piloté a maintenant une **barre de sources** : vert = batterie, jaune = solaire, bleu = EDF. Le total de la barre est la consommation de l'équipement. Répartition estimée : le ballon est servi d'abord, puis les autres équipements dans l'ordre d'affichage ; chacun prend le solaire puis la décharge de la batterie encore disponibles, EDF complète. Le détail s'affiche au survol.
- Le **ballon** a un rectangle deux fois plus large avec la même barre (deux fois plus haute que dans sa case) et son **voyant** : vert = le plugin décide, un clic passe en manuel et un trait rouge apparaît dans la barre, à glisser de 0 à 2 000 W par pas de 100 (plafond de décharge de la batterie) ; un clic sur le voyant rouge rend la main au plugin.
- Le haut du schéma est agrandi pour faire de la place aux bulles.
- Les flux pilotés publiés portent l'identifiant de l'équipement et ses parts par source.
- **Messages** : chaque ordre de limite Hoymiles envoyé (réduction, remise au maximum, retour à l'état sûr) laisse un message dans l'onglet Messages, de la forme « Limite Hoymiles : 7600 W → 1800 W. Raison : … ». Un même ordre répété n'est pas redit.

## 0.24.0

Barre en direct dans la case du ballon.

- Case du ballon : le curseur est remplacé par une **barre en direct** (échelle fixe de 0 à 2 200 W) qui montre la consommation du ballon répartie entre la décharge de la batterie (vert, à gauche), le solaire (jaune) et EDF (bleu) ; le total de la barre est toujours la consommation du ballon. Répartition estimée : le solaire d'abord (dans la limite de ce que consomme le ballon), puis la batterie, EDF complète.
- Le **voyant** à droite de la barre : vert = le plugin décide ; un clic passe en manuel (départ à la décharge batterie du moment, 1 000 W si elle est nulle) et un **trait rouge** apparaît dans la barre, à glisser de 0 à 2 000 W par pas de 100 ; un clic sur le voyant rouge rend la main au plugin et le trait disparaît.
- Les messages de chauffe (démarrage et thermostat atteint) utilisent la même règle de répartition (solaire, batterie, puis EDF en complément).
- Nouvelle commande info « Répartition en direct » sur le ballon.

## 0.23.0

Prêt de la batterie au ballon réglable à la main.

- Dans la case du ballon d'eau chaude, « mini 50 °C » disparaît et un **curseur de 0 à 2000 W (par pas de 100)** apparaît en bas, avec un voyant à sa droite : **vert** = le plugin décide du prêt de la batterie (comme avant), **rouge** = valeur choisie à la main. Un clic sur le voyant rouge rend la main au plugin.
- En rouge, la valeur est la décharge totale de la batterie à ne pas dépasser (talon de la maison compris) : le SOC, la prévision et le mode instantané ne comptent plus pour ce prêt. Au-delà, le ballon est coupé comme pour toute limite de prêt. Le plugin ne règle pas la puissance de la batterie, il coupe le ballon (tout ou rien) si la limite est dépassée plus longtemps que le délai de maintien.
- Deux nouvelles commandes sur le ballon : « Prêt batterie : plafond manuel » (info) et « Prêt batterie : régler le plafond » (action, message « 1000 » ou « auto »).
- Le voyant en haut à gauche de la case du ballon indique maintenant la chauffe thermostatique : **vert** quand le thermostat a été atteint aujourd'hui, **rouge** sinon (il ne dépend plus de la température de l'eau ; les réglages « Voyant vert / rouge » de l'équipement ne servent plus). Nouvelle commande info « Thermostat atteint aujourd'hui ».

## 0.22.0

Messages de chauffe du ballon.

- Dans l'onglet Messages, le **démarrage** de la chauffe du ballon est noté (heure, température de l'eau, puissance, parts solaire / EDF au démarrage), ainsi que le **thermostat atteint** : heure, température d'arrêt, température de départ, durée, énergie totale puis parts **solaire** (jaune), **EDF** (bleu) et batterie (vert, seulement si elle a servi).
- Les parts sont une estimation : le ballon est considéré comme servi en dernier, donc l'achat sur le réseau est compté d'abord, puis la décharge de la batterie, le reste est du solaire. Si la mesure du réseau manque trop souvent pendant la chauffe, seul le total est donné.
- Pas de message de démarrage au passage de minuit pendant une chauffe déjà commencée.

## 0.21.1

- Correction : les messages du widget ne disparaissent plus au hasard après l'ouverture de la page (une mise à jour échappée ou vide envoyée par Jeedom vidait la liste jusqu'au rechargement ; elle est maintenant décodée, ou ignorée si elle est illisible). Même protection pour les plans et le bilan.
- Correction : l'alerte de consommation anormale indique la fenêtre mesurée (« entre 9 h et 11 h ») au lieu de « depuis 9 h », qui laissait croire à une anomalie en cours depuis 9 h.

## 0.21.0

Bilan mesuré et prudence apprise.

- Nouvel onglet **Bilan** dans la fenêtre des messages : pour chaque jour, mois et saison, l'énergie achetée en heures pleines et en heures creuses, le renvoi au réseau, le solaire produit, l'autoconsommation, l'autonomie et la facture en euros, calculée avec les prix du kWh saisis dans les paramètres du plugin (figés au prix du jour). Les valeurs estimées (production bridée, pertes de la batterie) sont marquées « estimé ».
- Le bilan compare le coût moyen d'un jour complet **piloté** à celui d'un jour de **référence** (simulation ou pilotage désactivé) pour chiffrer ce que le pilotage change. Un jour n'est « complet » que s'il est mesuré à 80 % au moins.
- Cinq nouvelles commandes historisées : coût du jour, achat HP, achat HC, renvoi, autoconsommation (valeurs du dernier jour clos).
- **Prudence apprise** : le plan compte le soleil que Solcast a réellement atteint 4 jours sur 5 sur les 30 derniers jours, au lieu du scénario « plus de nuages » de Solcast. Elle s'active à partir de 10 jours mesurés ; la phrase « Prudence apprise : … % » apparaît dans le plan du jour. Avant cela, le scénario de Solcast reste utilisé.
- Les journées sont conservées 400 jours au format texte dans les paramètres du plugin.

## 0.20.2

- Correction : le fichier de description du plugin (`info.json`) était vide en 0.20.1, Jeedom affichait « Plugin introuvable (json invalide) ». Il est restauré, et un test vérifie désormais qu'il reste valide.

## 0.20.1

- Quand le cadre du widget est fixé, la hauteur des cases d'équipements est réservée : le schéma et l'encadré des limites ne changent plus de taille ni de place quand le pilotage passe du rouge au vert (les encadrés « Si piloté » disparaissent sans faire bouger le reste).

## 0.20.0

Limites réglables à la souris.

- L'encadré **Limites** (solaire, charge, décharge) sort du schéma et s'agrandit en bas à droite. Chaque barre devient un **curseur** : la valeur suit la souris pendant le glissement et part au relâchement, une seule fois.
- À droite de chaque barre, un **voyant** : **vert**, le plugin pilote la limite ; **rouge**, ta valeur est un **plafond manuel**. Elle part tout de suite à l'appareil (même en simulation ou pilotage désactivé), puis le plugin continue de décider mais n'envoie jamais plus que ce plafond. Un clic sur le voyant rouge le remet au vert : le plugin reprend la main.
- 0 W est un plafond normal (charge ou décharge bloquée) : il ne fait jamais croire à une mesure fausse.
- Le plafond reste après un redémarrage ; le retour à l'état sûr remet la limite à son plafond, et le plan de la journée tient compte du plafond de charge.
- Nouvelles commandes : **Plafonds manuels** (info) et **Plafond manuel** (action, message `hoy;1500`, `charge;0`, `inv;auto`…).
- Le bouton **Nouveau plan** passe à côté de l'onglet **Plan**.

## 0.19.8

Nouvel onglet **Plan** dans la fenêtre de messages.

- En haut du panneau « Messages », deux onglets : **Messages** (comme avant) et **Plan**.
- L'onglet Plan montre ce que le plugin prévoit : les plans des **24 dernières heures** (40 au plus), du plus récent au plus ancien, avec leur heure et l'étiquette **demandé** (bouton « Nouveau plan ») ou **auto**.
- Un plan automatique n'y apparaît que s'il change nettement : EDF prévu du jour qui bouge d'au moins 0,5 kWh, ou batterie prévue le soir qui bouge d'au moins 5 points. Un plan demandé apparaît toujours.
- Les plans ont leur propre liste : ils ne repoussent pas les autres messages et n'allument pas la pastille. L'onglet choisi reste ouvert quand le widget se redessine.

## 0.19.7

Refonte du schéma du widget.

- **Batterie en jauge.** Le niveau de charge teinte la case et remplit une barre, avec trois repères : la **réserve de nuit** (trait ambre), la **cible** (trait blanc) et le niveau prévu **au soir** (cercle, d'après le plan). La barre passe à l'ambre quand la charge est sous la réserve. À gauche, l'énergie du jour : flèche rouge ▲ la charge, flèche verte ▼ la décharge (les mots sont dans l'infobulle). Un repère ou un compteur inconnu n'affiche rien, jamais un faux 0.
- **Curseur de charge vertical à trois positions** (fond en haut, moy., faible en bas), comme un curseur. Tu peux **cliquer** sur un cran ou **glisser** (souris ou doigt) : le repère suit, et l'ordre ne part qu'au relâchement, une seule fois. Il est rempli jusqu'au cran réellement appliqué par le plugin, un repère blanc marque ton choix, et « auto ↑ » s'affiche quand le plugin a monté le cran. Une valeur reçue du plugin pendant un glissement est ignorée.
- **Limites en barres.** Solaire, charge et décharge : une barre « valeur actuelle sur maximum » avec la valeur au centre et le maximum à droite. Les maximums viennent de la nouvelle commande info **Limites maximales** (créée à la mise à jour du plugin, reflet de tes réglages ; une valeur illisible reprend la valeur par défaut). Sans maximum connu, la barre reste vide.
- **Fils proportionnels à la puissance** : épaisseur de 2 à 9 selon la puissance (plein à 5000 W) et tiret plus long quand le flux est fort, toujours dans la couleur de la source. Le MultiPlus devient un point de jonction avec l'injection à côté.
- **Cases plus lisibles** : liseré de couleur à gauche au lieu du cadre coloré, chiffres plus grands et en gras, libellés en minuscules (« soutirage EDF », « injection EDF »), soleil jaune dans la case Solaire.
- **Encadré « Si piloté » dans la case Batterie**, comme sur les autres équipements. Quand le plugin ne commande pas (interrupteur rouge ou simulation), il montre ce qu'il ferait des limites de **charge** et de **décharge** (onduleur) : « RÉGLERAIT — charge → 1500 W (raison) » ou « INCHANGÉES ». Les autres limites (Hoymiles, teslasmartcharge) ne s'y affichent pas, et la ligne « Si piloté : … » sous le schéma disparaît. La case Batterie ne grandit que lorsque l'encadré est affiché, et le schéma garde la même échelle que l'encadré soit visible ou non (il reste simplement un peu d'espace libre en dessous en pilotage réel).

## 0.19.6

- **Mode simulation : en cas de doute, c'est la simulation.** Seule la valeur « 0 » exacte (case « Mode simulation » décochée) fait passer le plugin en mode réel. Une valeur illisible ou inattendue dans le réglage était auparavant prise pour le mode réel ; elle est maintenant prise pour la simulation, donc sans aucun ordre envoyé. Aucun réglage à modifier : une case décochée enregistre bien « 0 ».
- **Journal : une étape qui échoue à chaque cycle ne le remplit plus.** Quand une étape du cycle (recopie des mesures, dialogue, aperçu, surveillance des clims…) est en erreur toutes les 10 secondes, la première erreur est écrite en entier, puis au plus une ligne toutes les 10 minutes par étape, avec le nombre de répétitions (« échec répété 60 fois depuis la dernière ligne »). Quand l'étape remarche, une ligne « rétablie » l'indique. Les autres étapes du cycle continuent comme avant.
- **Développement** : analyse statique PHPStan (niveau 6) configurée dans `phpstan.neon.dist`, avec les classes Jeedom imitées des tests. Elle n'est pas utilisée par le plugin.

## 0.19.5

- **Ballon : une chauffe coupée par manque de soleil reprend jusqu'au thermostat.** Jusqu'ici, dès que l'eau avait atteint son minimum (50 °C), une chauffe coupée par un nuage ne reprenait plus de la journée, ni à l'éclaircie ni à l'heure creuse. Désormais elle reprend à la prochaine éclaircie, sinon sur EDF à l'heure creuse de l'après-midi, jusqu'au thermostat. Seule une coupure du thermostat termine la journée ; l'eau encore chaude de la veille ne déclenche toujours rien.
- **Ballon : la chauffe au soleil reste permise après l'heure limite.** À 16 h, un ballon pas assez chaud n'était plus chauffé du tout, même en plein soleil (en été jusqu'à 21 h). L'heure limite envoie toujours l'alerte et empêche de lancer une chauffe EDF, mais le soleil peut encore chauffer le ballon. Alerte : « Il ne chauffera plus qu'au soleil aujourd'hui. »
- **Réglages des équipements vérifiés** : consigne, dépassement, priorité (1 à 4), température minimale du ballon, seuil de consommation nulle et délai « thermostat atteint » illisibles ou négatifs prennent leur valeur par défaut, jamais 0 (un délai lu à 0 faisait conclure « thermostat atteint » dès le premier relevé à zéro).

## 0.19.4

- **Ballon : une chauffe en cours pendant l'heure creuse de l'après-midi n'est plus jamais coupée avant le thermostat.** Deux cas restaient : l'**heure limite** (16 h par défaut) coupait une chauffe encore froide alors que l'heure creuse durait jusqu'à 16 h 20 ; une chauffe **commencée au soleil** qui atteignait son minimum restait délestable pendant l'heure creuse. Désormais, pendant l'heure creuse, toute chauffe en cours va jusqu'au thermostat (batterie gardée, onduleur à 0 W sauf prêt possible). L'alerte d'heure limite le dit (« la chauffe continue jusqu'au thermostat ou au retour en heures pleines »).
- **Retour en heures pleines** : à la fin de la plage d'heures creuses, une chauffe pas finie est arrêtée avec la raison « retour en heures pleines (fin des heures creuses à 16h20) : chauffe arrêtée avant le thermostat, eau à … °C », sauf si le soleil la porte déjà (elle continue alors sur le soleil).
- En heures pleines (le matin), une chauffe solaire reste délestable quand le soleil s'en va, comme avant.

## 0.19.3

- **Widget : voyant de la journée dans la case du ballon.** Vert quand l'eau est montée au moins à 52 °C dans la journée, rouge tant qu'elle n'a pas atteint 50 °C, rien entre les deux. Seuils réglables dans l'équipement ballon. Le maximum du jour (compté à partir de 6 h, ou pendant une chauffe) est publié dans la nouvelle commande info « Eau : maximum du jour » (créée à la mise à jour du plugin).
- **Journal : raison juste à la fin d'une garde de la batterie.** Quand la remise de l'onduleur au maximum était retardée (arrêt récent de la Tesla), l'ordre disait « la Tesla ne charge plus » même si la garde venait de la chauffe EDF ou de la période grise. Il dit maintenant « fin de la garde de la batterie (chauffe EDF du ballon) ».

## 0.19.2

- **Correctif : une chauffe EDF du ballon s'arrêtait à la température minimale, avant le thermostat.** Pendant une chauffe EDF (heure creuse de l'après-midi, ou complément validé), atteindre la température minimale du ballon faisait passer la chauffe pour une chauffe solaire. Le plugin levait alors la garde de la batterie (onduleur remis au maximum, la batterie alimentait le ballon), puis coupait le ballon environ une minute plus tard, faute de soleil ou parce que le SOC était sous la réserve. La chauffe EDF va maintenant jusqu'au thermostat, onduleur toujours à 0 W. Une chauffe solaire qui atteint le minimum ne change pas : elle continue jusqu'au thermostat tant qu'il y a du soleil.
- **Journal des ordres.** Chaque ordre envoyé est écrit au niveau **Info** avec sa raison : « Ordre : Ballon → OFF : … », « Ordre : Limite onduleur Victron → 0 W : … ». Sont concernés : les équipements, les limites Victron et Hoymiles, la Tesla (mode, priorité, seuil), les clims, le passage au rouge (voyant ou mode vacances) et les retours à l'état sûr. Avant, les ordres du mode réel n'étaient visibles qu'en Debug. Le même ordre renvoyé dans les 5 minutes n'est répété qu'en Debug. Un ordre impossible n'est pas écrit comme envoyé. En simulation : « [SIMULATION] Ordre non envoyé : … ».
- **Widget : la case du ballon affiche la température de l'eau** et le minimum du jour (« eau 44,2 °C · mini 50 °C »), mise à jour en direct ; « eau ? » si la sonde ne répond pas.

## 0.19.1

Revue complète du code : sécurité, fiabilité et retour à l'état sûr. Aucun changement de réglage à faire.

- **Mesures périmées ou incohérentes : l'onduleur revient à son maximum.** Quand le plugin cesse de piloter faute de mesures fiables, la garde de la batterie à 0 W (Tesla, chauffe EDF du ballon, période grise, garde de la nuit) est levée, comme le prévoyait la conception. La limite Hoymiles et la charge ne bougent pas (sans mesure du réseau, relever le Hoymiles pourrait faire injecter).
- **Cycle en erreur 3 fois de suite : retour à l'état sûr.** Les limites réduites par le plugin (onduleur, Hoymiles, charge) sont remises une fois à leur maximum, comme au passage en simulation ; un cycle réussi réarme la sécurité. Jamais en simulation.
- **Une panne ne bloque plus tout le cycle** : prévision Solcast illisible, sonde extérieure, prise ou marge de la Tesla, équipement qui ne s'enregistre pas à l'entrée en vacances. L'erreur est journalisée et le pilotage continue sans cette donnée.
- **Une commande action choisie par erreur à la place d'une sonde n'est plus exécutée.** Les sondes extérieures et les compteurs du jour ne lisent que des commandes info.
- **Réglages illisibles** (« 4 000 », lettres) : la valeur par défaut est utilisée, jamais 0. Un maximum Hoymiles lu à 0 faisait croire à des mesures incohérentes.
- **Ordres bornés** : une limite n'est jamais envoyée hors de [0 ; maximum configuré].
- **Correctif : passage en simulation avec une charge réglée en ampères.** La remise des limites comparait le retour en A à un maximum en W et renvoyait l'ordre inutilement.
- **Discord** : seule la personne configurée peut être mentionnée par un webhook (un nom d'équipement contenant « @everyone » ne notifie plus personne), message tronqué sous la limite de Discord.
- **Commandes du widget et des scénarios** : seuil Tesla et réserve de nuit non numériques ignorés (ils étaient lus comme 0) ; texte saisi journalisé sur une ligne.
- **Plages d'heures creuses** : une heure impossible (« 25:99 ») est ignorée au lieu de mettre toute la journée en heures creuses.
- **Avis** : « surplus 3300 W ≥ 2000 W, stabilisation après le dernier démarrage » au lieu de « 3300 W < 2000 W (stabilisation) ».
- **Tests** : nouvelle imitation de Jeedom (`tests/mock/core.inc.php`) et `tests/integration_test.php`, qui fait tourner des cycles complets (radiateur, ballon, Tesla, clim jMQTT, Solcast) en réel et en simulation, et vérifie chaque correctif.

## 0.19.0

Quatrième étape de la « mini IA » : les cinq anticipations sont là, et le plugin apprend de tes réponses.

- **Question : garder la batterie pendant les heures creuses de la nuit.** Après le bilan du soir, le plugin simule deux fois la nuit et la journée de demain : batterie libre, puis batterie gardée pendant les prochaines heures creuses de la nuit (onduleur à 0 W, la maison prend EDF au tarif creux). Il ne pose la question que si la garde fait vraiment baisser les achats en heures pleines (au moins 0,5 kWh), que demain le soleil ne remplira pas la batterie et qu'il n'y a pas déjà de période grise. Heure limite : le début des heures creuses. OUI : onduleur à 0 W pendant ces heures creuses seulement (raison affichée : « garde des heures creuses de la nuit », après la Tesla, la chauffe EDF du ballon et la période grise), puis retour au maximum.
- **Conseil Tesla.** Après le bilan, si un équipement Tesla existe et que le plan prévoit demain au moins 8 kWh de soleil perdus (réglable) : « Demain, grand soleil de 10 h à 16 h : environ 12 kWh seraient perdus. Bon jour pour charger … ». Nouveau type de message « Conseil » dans la fenêtre.
- **Absence.** Quand la maison (hors équipements pilotés) consomme moins de la moitié de son habitude sur les 48 dernières heures, le plugin demande si tu es absent, avec un message Discord court « absence probable » (hors simulation). OUI : le plan et les prévisions du soir prennent la consommation des dernières 24 h, et ces jours sont écartés de l'apprentissage des habitudes. Retour détecté quand la consommation repasse au-dessus de 80 % de l'habitude pendant 2 h : « je reprends tes habitudes ». NON : plus de question d'absence pendant 7 jours. Les jours du mode vacances sont aussi écartés de l'apprentissage. Pas de question pendant le mode vacances.
- **Règles apprises.** Les trois questions (chauffe EDF sautée, garde de la nuit, absence) suivent le même apprentissage : après 3 réponses identiques de suite, le plugin propose d'en faire une règle. Une règle appliquée est annoncée « Comme convenu le JJ/MM : … ». La page de configuration liste les règles apprises, avec leur date et un bouton **Oublier**.
- **Plan** : option interne de simulation « batterie gardée pendant certaines heures » (sert à la question de la nuit).
- Tests : `tests/dialog_test.php`, `tests/plan_test.php`, `tests/engine_test.php` et `tests/widget_check.js` complétés.

## 0.18.1

- **Mode vacances** (bouton « Vacances » du widget : début et fin au format date-heure, comme teslasmartcharge). Pendant la période, le plugin ne pilote que le ballon : les autres équipements passent au rouge (arrêt propre, comme le bouton) et reviennent au vert à la fin. La batterie vise 100 % (même si la cible est à 95 %), puis le ballon chauffe **à toute heure** sur la batterie et le soleil, jusqu'à son thermostat ou jusqu'à la réserve de nuit ; il ne repart qu'avec la batterie de nouveau pleine. Batterie pleine et ballon chaud : limite des micro-onduleurs calée à **500 W** (réglage « Mode vacances : limite… », 450 W si l'injection est trop forte), relâchée au maximum dès que la batterie passe sous 97 %, que le ballon doit chauffer ou qu'il n'y a plus de soleil. Aucune prévision ne commande en vacances. Le mode s'arrête à minuit au début du jour de la fin : ce jour-là, fonctionnement normal. Commande « Définir les vacances » (`début;fin` ou `off`) pour les scénarios.
- **v0.19 (début) : première question et règles apprises.** Avant l'heure creuse de l'après-midi, si le ballon est entre 45 °C et son minimum et que demain le soleil suffira à le chauffer, le plugin demande (OUI / NON dans la fenêtre Messages) s'il peut **sauter la chauffe EDF** du jour. Sans réponse, il chauffe comme d'habitude. Après 3 réponses identiques de suite, il propose d'en faire une **règle** (« je le fais désormais sans demander ? », ou « je ne te le propose plus ? ») ; une réponse contraire remet le compteur à zéro. Nouveaux réglages : « eau au moins à » (45 °C) et « réponses identiques avant de proposer une règle » (3). Le message d'attente des clims ne dit plus « du matin ».
- **Widget : l'énergie du jour sur le schéma, avec les mêmes mots que le powerflow, et l'encadré Limites plus étroit en trois lignes.** Sous les valeurs : « prod. jour » (solaire), « achat jour » (EDF), « conso jour » (maison), « charge jour » et « décharge jour » (batterie). Ces kWh viennent des **compteurs du jour choisis dans la configuration** (section « Compteurs d'énergie du jour ») : Wh, kWh ou MWh sont reconnus d'après l'unité de la commande, et un compteur non renseigné masque sa ligne au lieu d'afficher un faux zéro. Nouveau champ « kWh du jour produits (solaire) » ; « kWh du jour achetés à EDF » et « kWh du jour consommés (maison) » sont désormais utilisés. L'encadré Limites (Solaire, Charge, Décharge) est réduit à 150 px.
- **Configuration réorganisée** : Sécurité, Mesures instantanées, Compteurs d'énergie du jour, Victron, Hoymiles, Batterie et réserve de nuit, Soleil direct et prêt, Ballon, Climatisations, Températures, Tarification, Prévisions et habitudes, Dialogue, Alertes Discord. Les champs que le plugin ne lit pas encore (SOC mini Victron, présence des parents, prix du kWh) sont regroupés en fin de page sous « Réservés ».
- **Compteur du ballon : l'énergie est placée juste avant le relevé.** L'historique Jeedom n'enregistre un point que quand la valeur change : après un long silence, l'énergie est arrivée juste avant le relevé, elle n'est plus étalée sur la nuit. Enregistrer l'équipement ballon relance l'apprentissage des habitudes.
- **Ballon : un compteur d'énergie (kWh) pour les estimations.** Nouveau champ « Consommation du ballon (kWh) » dans l'équipement ballon : un compteur historisé et fiable, cumulé ou remis à zéro chaque jour. Il remplace la puissance (W) pour estimer l'énergie : retrait du ballon dans les habitudes de la maison (énergie heure par heure d'après les variations du compteur, une baisse étant lue comme une remise à zéro) et énergie fournie à chaque chauffe (besoin appris du ballon). La puissance en W reste utilisée pour le pilotage et la détection du thermostat. Sans ce champ, rien ne change.
- **Correctif : « Class energyManagerSolar not found » à la mise à jour 0.18.1 (heure du soir).** La nouvelle classe n'était pas chargée, le cycle du démon s'arrêtait. Un test vérifie maintenant que toutes les classes utilisées sont chargées.
- **Widget : groupe de clims éteint, rien d'affiché.** Quand la puissance du groupe de clims (unité extérieure) est sous 10 W, les cases clim n'affichent plus de puissance et les bulles au-dessus de la maison disparaissent.
- **L'heure du « soir » est calculée chaque jour.** C'est le moment où un ciel sans nuage ne donnerait plus que le talon de la maison : plus tôt en hiver, plus tard en été (vers 16 h 30 en décembre, vers 21 h en juin pour 45° N, par exemple). Elle sert aux projections du SOC du soir, à la période grise et au plan. Le plugin utilise la latitude et la longitude de Jeedom (Réglages, Système, Configuration, Informations) et un coefficient K, la production d'un ciel clair, appris sur les 3 meilleurs jours des 14 derniers (rapport production / sinus de la hauteur du soleil, la production masquée par la limite Hoymiles comptant). Elle est bornée entre 14 h et 22 h. Sans position ou sans K appris, l'ancienne heure (19 h par défaut) sert de repli, et le journal le dit (une ligne « Heure du soir » par jour).
- **Le bilan du soir arrive 15 minutes après l'heure du soir.** Les champs « Heure du soir » et « Heure du bilan du soir » disparaissent de la configuration.
- **Champ retiré : « Température au-delà de laquelle le ballon n'absorbe plus ».** Il n'était pas utilisé : le plugin agit sur l'alimentation du ballon, son thermostat coupe seul la chauffe.
- **Widget : le volet Messages (ou la journée) reste ouvert quand Jeedom redessine le widget.** L'état du volet et l'heure de lecture sont gardés dans la session du navigateur.
- **Clims : puissance mesurée par un capteur externe.** Nouveau champ « Puissance mesurée (capteur externe) » dans l'équipement clim (par exemple un Shelly EM sur l'unité extérieure). Il remplace la puissance remontée par l'ESP, jugée peu fiable. Avec une unité extérieure commune, saisis la même commande sur chaque clim : la mesure est divisée entre les clims **allumées** (une seule allumée : toute la mesure ; deux : la moitié chacune ; aucune : elle reste sur la première). Le widget affiche alors la part de chaque clim, à la place de « unité ext. » et « puissance commune ». Sans ce champ, rien ne change.
- **Correctif : les boutons Prévision / Instantané donnaient « ID de commande inconnu : 0 ».** La commande action « Mode instantané » portait le même nom que la commande info du même nom : Jeedom refusait de la créer. Les actions s'appellent maintenant « Passer en mode prévision » et « Passer en mode instantané ». Un test vérifie qu'aucune commande du gestionnaire n'a de nom en double.
- **Mode « Prévision / Instantané ».** Deux boutons dans la barre du bas. En **Instantané**, le pilotage ne se sert d'aucune prévision : pas de période grise, pas de réserve de nuit prévue, pas de montée automatique du curseur de charge, pas de prêt de la batterie aux consommateurs (délestage selon « Décharge de la batterie déclenchant le délestage », à régler à la main, par exemple 500 W). Le ballon, lui, est complété par la batterie tant que le SOC reste au-dessus de la jauge de réserve de nuit. Les priorités 2 à 4 attendent que la batterie atteigne sa cible. La chauffe EDF d'après-midi du ballon reste active. Le plan et les messages continuent de s'afficher mais ne commandent rien. Le mode est mémorisé et visible (commande « Mode instantané »).

- **Ballon : il démarre sur le solaire quel que soit le SOC.** Ballon froid (chauffe minimale du jour pas atteinte) : dès que le solaire disponible (injection + charge de la batterie + Tesla) couvre sa puissance, il est alimenté, à n'importe quelle heure, même sur un jour gris où la nuit n'est pas couverte (avant, la réserve de nuit le bloquait). Quand le solaire ne suffit plus, la batterie le complète dans les limites d'un **prêt calculé** : SOC minimal et puissance maximale d'après la prévision Solcast pessimiste (nuit couverte après ce prêt : jusqu'à la réserve moins la marge, à la puissance du ballon ; sinon : pas sous la réserve, et la puissance que le soleil perdu sinon rembourse ; sans prévision : aucun prêt). Hors limites, le ballon est coupé après le délai de décharge, avec la raison dans le journal. Deux plafonds manuels dans la configuration : « Ballon : SOC minimal du prêt » et « Ballon : puissance maximale prêtée » (0 = automatique seul). L'ancienne coupure immédiate « réserve de nuit » est remplacée par ce prêt.
- **Clims : toutes celles d'un niveau démarrent avant le niveau suivant.** Les clims d'un même niveau de priorité démarrent l'une après l'autre et attendent le régime de la précédente (puissance stable) ; le niveau suivant démarre quand tout le niveau précédent est en régime ; ensuite seulement, la montée vers les plafonds suit l'ordre des priorités.

- **Priorités 1 à 4 des clims et radiateurs.** Priorité **1** : avant la batterie (tant que la nuit reste couverte). Priorité **2** : après la batterie (cible 95/100 % atteinte, ou prévision qui la garantit). Priorité **3** : comme la 2, et en plus seulement quand les clims de priorité plus haute sont **en régime** (puissance du compresseur stable depuis 5 min, aucun pas de consigne entre-temps) : la clim 3 prend alors le surplus qui reste. Priorité **4** (nouvelle) : pour les radiateurs classiques, derrière toutes les clims. Réglages : « Durée de régime stable d'une clim » (5 min) et « Puissance de régime d'une clim » (100 W, en dessous : compresseur arrêté, la clim ne retient pas les suivantes).
- **Le démarrage du matin suit la même règle.** Une clim qui n'a pas encore le droit de consommer (priorité 2 et plus avant la cible de la batterie, priorité 1 si la nuit n'est pas couverte) reste **éteinte** au lieu de passer en Chaud au repos ; son avis dit « attend : … ». Le plugin ne touche toujours que les clims qu'il a lui-même allumées, et uniquement entre le démarrage du matin et l'arrêt du soir.
- **Période grise : le message donne le SOC prévu.** En aperçu, la ligne affichait le SOC actuel (par exemple « SOC prévu 92 % < réserve 53 % »).
- **Prévision absente : la raison est écrite dans le plan.** Quand la prévision Solcast n'est pas utilisée, le texte du jour (volet Messages, plan du jour) dit pourquoi : « soleil inconnu (pas de prévision : aucun équipement Solcast choisi… / équipement absent ou désactivé / prévision récupérée le … / aucune commande « Jour 0 entre XXh et YYh » lisible) ». Plus besoin d'ouvrir le journal pour la trouver.
- **Priorités face à la batterie.** Le ballon passe toujours d'abord. Les équipements de **priorité 1** (clims, radiateurs) passent maintenant **avant la batterie** : ils prennent le surplus qu'elle recevrait, tant que la nuit reste couverte (SOC projeté au soir au moins égal à la réserve de nuit) et sans soutirage EDF. Ceux de **priorité 2 et 3** n'allument ni ne montent rien tant que la batterie n'a pas atteint sa cible (95 ou 100 %), sauf si elle a déjà de quoi tenir la nuit ET que la prévision Solcast lui garantit la cible malgré eux (règle du prêt : assez de soleil perdu sinon). Une clim ou un radiateur retenu l'indique dans son avis (« attend : la batterie passe d'abord… »), et une clim retenue ne bloque plus le curseur de charge.
- **Correctif : la prévision Solcast était ignorée dès qu'elle avait plus de 6 h**, ce qui donnait « soleil inconnu » et « demain : prévision inconnue » en fin de journée (Solcast limite ses appels et n'est rafraîchi que quelques fois par jour). Elle reste désormais valable toute la journée où elle a été récupérée. Récupérée la veille (Solcast pas encore rafraîchi le matin), son « J+1 » devient la prévision d'aujourd'hui et demain reste inconnu ; plus ancienne, elle est ignorée.
- **Correctif : alerte « Pas de retour de valeur » dès l'activation du pilotage.** Un ordre Victron ou Ahoy resté « en attente de confirmation » pendant que le pilotage était éteint (ici 40 h) était jugé à la réactivation contre un retour périmé, d'où une alerte critique immédiate. Un ordre jamais confirmé depuis plus de 15 min est maintenant abandonné sans alerte ; si l'état voulu n'est pas atteint, le moteur renvoie l'ordre et il est vérifié avec une relecture fraîche.
- **Nouveau plan du jour** : bouton dans le volet Messages et commande du Gestionnaire. Le plan du jour n'était publié qu'une fois par jour (vers 9 h) : on peut maintenant forcer son recalcul et sa republication à tout moment. « Tout lu » est précisé : il éteint la pastille sans supprimer de message.
- **Journal Solcast** : quand la prévision n'est pas utilisée, une ligne « Solcast : prévision non utilisée : … » en donne la raison (équipement absent, erreur Solcast, récupérée il y a plus d'un jour, total illisible, commandes horaires introuvables), au plus une fois par heure et par raison.
- **Correctif : clims jamais démarrées après le passage de la simulation au réel.** Les clims « démarrées » seulement en simulation étaient oubliées uniquement quand on cliquait sur le bouton OFF de la Simulation du widget. Désactivée autrement (page de configuration, scénario), la mémoire du moteur gardait ces clims pour démarrées, sans aucun ordre vers le split, qui restait éteint (« Au repos » affiché, mode « Arrêt » lu). Le passage simulation → réel est désormais détecté d'un cycle à l'autre, et une fois à la mise à jour si le plugin est déjà en réel : les clims jamais commandées pour de vrai refont la séquence du matin avec de vrais ordres.
- **Limitation Hoymiles : vraiment le dernier recours.** Elle se déclenchait dès 50 W d'injection, et sans regarder si une clim pouvait encore monter. Sans Tesla active, elle exige maintenant plus de 300 W injectés (réglage « Injection tolérée avant limitation Hoymiles », 300 W) et attend tant qu'une clim démarrée par le plugin peut encore monter d'un pas, sauf injection critique (500 W).
- **Ballon : une seule chauffe par jour.** Avant, un ballon « terminé » dont l'eau redescendait sous le minimum était rechauffé. Maintenant, dès que l'eau a atteint le minimum (réglage de l'équipement, 53 °C par exemple) dans la journée à partir de 6 h, ou que le thermostat a coupé après une chauffe, le plugin attend la fin de la consommation, passe le ballon inactif et ne le rechauffe plus ce jour-là (ni chauffe EDF en heure creuse, ni alerte d'échéance). Le lendemain tout repart.
- **Solcast** : un indicateur « erreur de récupération » ne rend plus la prévision inutilisable (la précédente reste valable, bornée par sa date). Le journal donne une ligne par jour quand la prévision est utilisée, et, quand elle ne l'est pas, ce qui a été lu (J+0, heures, J+1) ou la liste des commandes de l'équipement.
- **Widget** : une bulle par clim au-dessus de la maison (cinq au plus, puis « +N ») ; la puissance de l'unité extérieure commune n'est affichée que sur une bulle, les autres indiquent « commune », avec mode, consigne et température de pièce en infobulle. Les boutons du bas (priorité, cible, réserve auto, simulation) ont une sélection très visible : fond plein, coche, contour, les autres estompés ; Simulation ON est en orange.
- Textes du plan : l'unité manquante est ajoutée (« la maison en consomme 0,6 kWh d'habitude »).
- **Journal des habitudes** : à chaque apprentissage, une ligne détaille le total, les heures mesurées et l'énergie d'hier de la commande Maison et de chaque équipement retiré (« Habitudes : maison 900,0 kWh sur 840 h mesurées, hier 25,0 kWh … ; à retirer : … »), pour repérer une source qui viderait la maison. Les habitudes sont réapprises après la mise à jour.
- **Garde-fou habitudes :** Un équipement dont l'énergie dépasse celle de la maison entière sur la période (historique qui ne revient jamais à 0, mauvaise unité) est maintenant ignoré, avec un avertissement dans le journal ; les habitudes passent alors en « partielles ».
- Quand l'historique d'une source est écarté, le plugin se rabat sur la puissance propre de l'équipement qu'il historise lui-même (propre, mais seulement depuis l'activation de la 0.17) ; le journal le dit.
- La liste « Unité de l'ordre et du retour de charge » était affichée vide tant que la clé n'existait pas (le plugin utilisait déjà les ampères) : elle est enregistrée à l'installation.

## 0.18.0

Troisième étape de la « mini IA » : le plugin te parle dans le widget, et te prévient quand la journée ne se passe pas comme prévu.

- **Fenêtre de dialogue** : bouton **Messages** à droite de « Pilotage actif », avec une pastille orange (messages non lus, questions en attente). Il ouvre un volet par-dessus le schéma : chaque message a son type, son heure et son texte, le plus récent en haut. Ouvrir le volet marque les messages comme lus ; **Tout lu** et **Fermer** dans l'en-tête.
- **Ce que le plugin écrit** : le **plan du jour** (au premier soleil, au plus tard 9 h) ; le **bilan du soir** à 20 h (kWh achetés à EDF, dont en heures creuses, kWh renvoyés au réseau, et ce qui est prévu demain) ; une **explication** quand une décision notable change (charge de la batterie montée ou redescendue, période grise, chauffe EDF du ballon onduleur à 0 W, prêt de la batterie, coupure pour décharge), une au plus par sujet et par heure. En simulation, les explications commencent par « Simulation : ».
- **Imprévus** : consommation de la maison (hors équipements pilotés) au-dessus de l'habitude de plus de 1 kWh et de 50 % sur les 2 dernières heures ; soleil très en dessous de la prévision (moins de 60 % depuis le matin) au point que la réserve de nuit ou la chauffe du ballon au soleil ne tiennent plus. Message dans la fenêtre et message **Discord** court : « energyManager a besoin de toi : … Viens voir la fenêtre du widget. » Au plus un par sujet et par jour, trois par jour, rien entre 22 h et 7 h (le message attend). Pas de Discord en simulation. Les alertes techniques ne changent pas.
- **Questions OUI / NON** : la commande **Répondre** et les boutons sont prêts ; les premières questions arrivent avec la 0.19.
- **Widget qui tient dans son cadre** : quand la taille du widget est fixée dans Jeedom, le schéma se réduit à la hauteur laissée par le reste ; **Voir la journée** s'ouvre désormais par-dessus le schéma (avec **Fermer**) au lieu de pousser le bas du widget. Sans taille fixée (mobile), le schéma garde sa largeur.
- **Configuration** : section « Fenêtre de dialogue et imprévus » (heure du bilan, seuils des imprévus, silence Discord).
- **Nouvelles commandes** du Gestionnaire : Dialogue (info), Répondre (`numéro;OUI` ou `numéro;NON`), Dialogue lu.
- Tests : `tests/dialog_test.php`, compléments dans `tests/widget_check.js`.

## 0.17.0

Deuxième étape de la « mini IA » : le plugin apprend tes habitudes et prévoit ta journée et celle du lendemain.

- **Habitudes de consommation** : chaque nuit après 3 h, consommation de la maison hors équipements pilotés apprise sur l'historique de la commande Maison (moins celui des équipements), heure par heure et jour par jour : médiane des 5 dernières semaines (réglable de 3 à 8), dès 7 jours complets. La commande Maison doit être historisée. Commande **Habitudes** : apprises, partielles ou absentes.
- **Prévisions du soir plus justes** : les habitudes remplacent le talon dans le curseur de charge, la réserve de nuit du ballon et le plan du ballon.
- **Plan jusqu'au lendemain soir**, recalculé toutes les 15 min : soleil pessimiste (Solcast, lendemain compris : « Prévision J+1 », « Jour 1 entre XXh et YYh », sinon le total du lendemain réparti selon la forme du jour), consommation habituelle, ballon, batterie avec ses pertes, achats EDF en heures creuses et pleines, soleil perdu, période grise. Nouvelle commande **Plan**.
- **Widget** : ligne de résumé repliable sous le schéma (mini-courbe de la batterie, batterie pleine ou SOC du soir, EDF prévu, demain) ; **Voir la journée** ouvre les courbes d'aujourd'hui ou de demain (soleil, maison, batterie, prévu et réel, heures creuses, réserve de nuit). Le soleil prévu est tracé en scénario normal, avec le scénario « plus de nuages » (celui des décisions) en bande pâle en dessous ; les textes donnent les deux.
- **Équipements actifs** au-dessus de la maison : ceux que le plugin fait consommer à l'instant, avec un flux dont la couleur dit l'origine de l'énergie (soleil, prêt de la batterie, EDF). Nouvelle commande **Flux pilotés**.
- La puissance de chaque équipement est désormais historisée (pour les habitudes).
- Tests : `tests/habits_test.php`, `tests/plan_test.php`, compléments dans `tests/charge_test.php`, `tests/engine_test.php` et `tests/widget_check.js`.

## 0.16.0

Première étape de la « mini IA » (conception : `docs/superpowers/specs/2026-12-11-mini-ia-design.md`) : le soleil va d'abord aux consommateurs, et la batterie n'est plus vidée pour rien.

- **Soleil direct d'abord** : un consommateur (ballon, radiateur) ne démarre que si le soleil couvre **toute** sa puissance (réglable de 70 à 100 %, 70 % auparavant), pour ne pas faire passer une partie de sa consommation par la batterie et ses pertes.
- **Décharge de la batterie = soutirage** : avec un Victron en ESS, un nuage faisait décharger la batterie dans les consommateurs lancés au soleil, sans aucun soutirage EDF, donc sans délestage. Désormais, une décharge d'au moins 300 W pendant 60 s coupe le moins prioritaire (radiateurs, puis les clims baissent leur consigne, puis le ballon), un par cycle, sauf si la batterie peut le lui **prêter**. Un consommateur coupé ainsi redémarre au plus tôt 3 min après.
- **Règle du prêt** : la batterie ne prête que si la nuit reste couverte (SOC projeté au soir ≥ réserve de nuit) et que le soleil la rechargera (prévision Solcast pessimiste : au moins le prêt + 1 kWh de soleil perdu d'ici le soir). Jamais pendant qu'une Tesla charge au soleil, ni sans mesure de batterie ou sans prévision horaire.
- **Chauffe EDF du ballon achetée en heure creuse** : pendant une chauffe EDF (heure creuse de l'après-midi ou complément validé), l'onduleur passe à 0 W, sauf prêt possible. Auparavant, l'ESS vidait la batterie dans le ballon et la soirée était achetée en heures pleines.
- **Période grise** : quand la batterie ne tiendrait pas la nuit de toute façon, l'onduleur reste à 0 W : elle se charge sans se décharger (pas de cycles au fond). Libération à réserve de nuit + 5 points ; évaluation toutes les 15 min, au plus un changement par heure ; entrée seulement entre 6 h et l'heure du soir (la nuit, la batterie descend normalement sous la réserve).
- **Arbitrage de l'onduleur** : une seule consigne à 0 W quand plusieurs raisons existent (Tesla en charge, chauffe EDF, période grise) ; à l'arrêt de la Tesla, l'onduleur reste à 0 W si une autre raison demeure. La raison est ajoutée au texte de décision, et la libération nomme la garde qui se termine.
- **Rendement de la batterie** : réglage (85 % par défaut) ou médiane mesurée sur les 14 derniers jours avec les compteurs « kWh du jour chargés / déchargés » (dès 3 journées mesurables). Il entre dans toutes les projections de SOC (curseur de charge, réserve de nuit du ballon) : les projections sont un peu plus prudentes.
- **Configuration** : nouvelle section « Soleil direct et batterie » (démarrage, décharge de délestage et sa durée, attente avant redémarrage, marge « énergie perdue », rendement, deux options cochées par défaut). Les compteurs de charge et de décharge du jour ne sont plus « réservés ».
- **Nouvelles commandes** du Gestionnaire : Rendement batterie (%) et Rendement batterie (origine).
- Tests : rendement, suivi des compteurs, prêt, soleil direct et onduleur dans `tests/charge_test.php` et `tests/engine_test.php` ; baisse des clims sur décharge dans `tests/clim_test.php`.

## 0.15.2

- Widget, case clim : une température de pièce inconnue (sonde absente, ou valeur reçue il y a plus de 30 min) s'affiche « pièce ? » au lieu de « pièce 0,0 °C » (Jeedom lit une info numérique vide comme 0). Même chose pour une consigne inconnue.

## 0.15.1

- **Correctif : la limite de charge de la batterie était envoyée en watts sur un registre en ampères.** La commande de charge du Victron (registre DVCC 2705) attend un courant maximal en A ; energyManager y écrivait 1000, 2500 ou 3680, lus comme autant d'ampères : le curseur de charge ne limitait rien, et le retour (3680 A, affiché 193 570 W par le widget à 52,6 V) ne correspondait jamais à l'ordre. energyManager convertit désormais les watts en ampères (3680 W → 70 A, 2500 W → 48 A, 1000 W → 19 A) et reconvertit le retour en watts.
- **Configuration du plugin** : « Unité de l'ordre et du retour de charge » (ampères par défaut, ou watts) et « Tension de conversion W ↔ A » (52,6 V par défaut).
- **Retour illisible** (au-dessus du maximum de plus de 10 %) : il est ignoré, avec une alerte qui invite à vérifier l'unité ; pour la charge, l'ordre est renvoyé une fois à la bonne valeur. Un retour négatif (-1 côté Victron, « pas de limite ») vaut le maximum.

## 0.15.0

- **Pilotage des climatisations réversibles** (un équipement par split, tri-split Mitsubishi avec ESP32 en jMQTT). Le plugin ne commande que le **mode** et la **consigne** ; la clim choisit sa puissance, la consigne sert de « robinet ».
- **Équipement jMQTT du split** : on ne choisit que lui. Les commandes sont retrouvées par leur topic (mode, consigne, état du mode, état de la consigne, température de pièce Jeedom, température clim, puissance, disponibilité). La page affiche ce qui a été trouvé ; une commande obligatoire manquante rend la clim **non pilotable**. Une nouvelle clim est créée avec son voyant **rouge** : à vous de le passer au vert.
- **Journée** : le matin, après 10 min avec une production ≥ talon + 200 W, le plugin mémorise la consigne d'origine, envoie une consigne de repos (pièce − 1 °C en Chaud, + 1 °C en Froid) puis le mode. Il monte ensuite la consigne par pas de 0,5 °C (4 min au plus entre deux pas, par groupe) tant que du surplus est perdu, jusqu'au plafond = consigne d'origine ± **confort ++** (5 °C par défaut) et dans les garde-fous (26 °C en Chaud, 20 °C en Froid). Il la baisse dès que la maison soutire sur EDF, et revient directement au repos au-delà de 1 000 W. Le soir, après 30 min sous le seuil : consigne d'origine puis Off, sans redémarrage le même jour.
- **Ordre de service** : ballon, batterie et Tesla, **clims**, radiateurs, limitation Hoymiles en tout dernier recours. Un radiateur ne démarre que si toutes les clims pilotées sont à leur plafond ; au délestage, les radiateurs coupent avant les clims, et le ballon n'est coupé qu'une fois les clims allumées par le plugin revenues à leur consigne de repos. Un pas de clim ne libère rien sur la limite Hoymiles : la batterie fait tampon le temps que l'Inverter réagisse.
- **Saison** : Chaud sous 15 °C de moyenne, Froid au-dessus de 24 °C. En mi-saison, un commutateur **Chaud / Froid** sur la case clim du widget, commun au groupe de l'unité extérieure.
- **Unité extérieure commune** : case (cochée par défaut ; à décocher pour un split qui a sa propre unité) pour les splits qui partagent l'unité extérieure ; sa puissance est comptée une fois (sur la première clim du groupe) et leur mode est commun.
- **Interventions** : consigne ou mode changés à la main (écart de plus de 2 min avec ce que le plugin a envoyé), ou clim déjà allumée au démarrage du matin : voyant au rouge, aucun ordre, une notification par jour. **ESP hors ligne** : voyant au rouge, impossible à remettre au vert tant qu'il est hors ligne, alerte, puis, au retour, si le plugin l'avait allumée : consigne d'origine puis Off (hors simulation) ; sinon info « vérifiez la clim : elle peut être restée allumée ; réactivez le voyant ». Voyant mis au rouge par l'utilisateur, interrupteur général au rouge ou simulation activée en pleine journée : consigne d'origine puis Off, une seule fois, sur les splits allumés par le plugin. Au passage de la simulation au réel, les splits démarrés seulement en simulation sont redémarrés normalement.
- **Aperçu « si piloté »** : nouveaux mots MONTERAIT, BAISSERAIT et RÉGLÉE À LA MAIN. Journal : lignes `[APERÇU]` et `[SIMULATION]` pour les clims ; en simulation, la régulation part de la dernière consigne simulée et se lit dans les lignes `[SIMULATION]`.
- Nouvelles commandes sur une clim : Confort (info) et Définir le confort (curseur), Mode de mi-saison (info), Mi-saison Chaud et Mi-saison Froid (actions), Consigne (lue sur la clim), Température pièce, Consigne d'origine, Plafond. Pas de Mode auto, Forcé ON ni Inactif.
- **Configuration du plugin** : nouvelle section « Climatisations » (marge 200 W, délai de démarrage 10 min, délai d'arrêt 30 min, délai entre pas 4 min, pas 0,5 °C (0,5 à 2 °C), surplus pour monter 200 W, soutirage de retour au repos 1 000 W).
- Widget : case clim (mode, consigne, pièce, puissance de groupe affichée une fois, commutateur de mi-saison).
- Le simulateur ne gère pas les clims.
- Tests : `tests/clim_test.php`.

## 0.14.1

- **Correctif** : impossible de créer ou d'enregistrer un équipement depuis la 0.11.0 (« [MySQL] Unknown column 'cfgMemo' in 'INSERT INTO eqLogic' »). Une propriété interne du plugin n'avait pas le préfixe « _ » exigé par Jeedom, qui la prenait pour une colonne de la base. Cela bloquait aussi le réenregistrement des équipements à la mise à jour du plugin : les commandes ajoutées depuis (aperçu « si piloté », curseur de charge…) sont créées par cette mise à jour.
- Nouveau test `tests/jeedom_rules_test.php` qui refuse toute propriété de ce genre.

## 0.14.0

- **Curseur de charge de la batterie** à 3 crans dans l'encadré batterie du widget : **faible** (1 000 W), **moyenne** (2 500 W), **à fond** (charge maximale, 3 680 W). Il laisse une part du surplus aux autres consommateurs quand on veut plus de confort.
- Le plugin ne descend **jamais sous le choix du curseur**. Il le **monte** quand, d'après la prévision Solcast heure par heure (scénario « plus de nuages »), la réserve de nuit + 5 points ne serait pas atteinte à l'heure du soir (19 h). Exemple : soleil le matin et à midi, nuages l'après-midi. Sans prévision horaire : à fond, par sécurité.
- Le curseur laisse une marge **aux autres consommateurs** : si aucun n'en veut (ballon chaud, pièces à température, pas de Tesla en solaire), la batterie prend tout le surplus à fond plutôt que de laisser écrêter les micro-onduleurs.
- Le niveau monté redescend vers le choix seulement après 30 min pendant lesquelles le niveau inférieur suffit, pour ne pas changer à chaque nuage.
- Le widget marque le cran choisi et le cran appliqué (« auto ↑ » quand le plugin l'a monté), avec la raison en infobulle et sous le widget.
- Inchangé : priorité Tesla (batterie à 0 W pendant la charge de la Tesla), cible 95/100 %, tampon en cas de surplus critique.
- **Énergie du ballon apprise** : le plugin mesure l'énergie de chaque chauffe complète (jusqu'à la coupure du thermostat, chauffes interrompues comprises) avec la température de l'eau au départ et à l'arrivée. À partir de 3 chauffes, ce besoin réel remplace le calcul théorique (litres × écart de température, sans les pertes) partout : curseur, part du ballon prise à la batterie, plan Solcast du ballon.
- Encadré batterie : « 16 kWh » retiré.
- Nouvelles commandes du Gestionnaire : choix et niveau appliqué de la charge, raison, et trois actions (faible, moyenne, à fond). Configuration : puissances « faible » et « moyenne ».
- Tests : `tests/charge_test.php`.

## 0.13.0

- **Aperçu « si piloté » en direct** : là où le plugin ne commande pas réellement, chaque case du widget montre ce qu'il ferait s'il avait la main, avec ses raisons et ses valeurs : ALLUMERAIT, COUPERAIT, ATTENDRAIT, RESTERAIT ALLUMÉ, RESTERAIT ÉTEINT, ou l'état de la Tesla. Il est mis à jour à chaque cycle, dans les conditions réelles.
- Les deux voyants répondent à « que se passerait-il si je le basculais au vert ? ». **Interrupteur général rouge** (ou **simulation**) : aperçu sur les cases vertes et sur les limites (Hoymiles, charge, onduleur, priorité et seuil envoyés à teslasmartcharge), avec seulement les équipements verts, les seuls que le plugin pilotera. **Voyant d'un équipement rouge** : aperçu dans sa case, avec les verts plus lui seul.
- L'aperçu respecte les délais du vrai pilotage (stabilisation, délestage après 30 s de soutirage, un démarrage par cycle) mais montre le **prochain coup** seulement : rien n'étant exécuté, la suite (libération de la limite, démarrage suivant) n'apparaît pas.
- Il n'envoie jamais rien (ni ordre, ni alerte, ni message à teslasmartcharge) et ne touche pas à la mémoire du vrai pilotage.
- Journal : une ligne `[APERÇU]` (niveau Info) chaque fois que l'avis d'un équipement change, pour relire la journée.
- Nouvelles commandes info : « Aperçu si piloté » sur chaque équipement, « Aperçu des limites » sur le Gestionnaire.
- Widget : une case non pilotée n'est plus estompée (texte atténué et bord en pointillés), pour que l'encadré reste lisible.
- Tests : `tests/preview_test.php` (aperçu) et `tests/widget_check.js` (script du widget, avec Node).

## 0.12.0

- **Prévisions Solcast** : nouveau champ « Équipement Solcast » dans la configuration du plugin. La prévision restante du jour sert au SOC projeté au soir (ballon avant batterie).
- **Ballon en heure creuse de l'après-midi** : il n'utilise plus EDF dès qu'un nuage passe. Il attend le soleil si la prévision horaire, en scénario « plus de nuages » et moins le talon de la maison, couvre son besoin avant l'échéance ; sinon, ou à l'heure limite qui permet encore de finir sur EDF avant la fin des heures creuses, il chauffe sur EDF. Le plan est recalculé à chaque cycle.
- **Alertes Discord** : le champ accepte maintenant une commande de message Jeedom (plugin Discord) en plus d'une URL de webhook ; un contenu invalide est signalé dans le journal (auparavant, les alertes étaient perdues sans le dire). Chaque message porte son heure.
- **Journal détaillé des ordres** (niveau debug) : heure d'exécution et commande exacte de chaque ordre ; pour les limites Victron/Hoymiles, valeur du retour avant l'ordre avec la date de la valeur et celle du dernier relevé ; vérification du retour (confirmé ou non) avec heure d'envoi, heure de vérification et état de la commande de retour. Un ordre répété à l'identique garde son heure d'envoi, pour que sa vérification ait bien lieu.
- **Retours Victron/Hoymiles relevés avant l'ordre** : ils ne sont plus pris pour la valeur actuelle (l'ordre n'est plus renvoyé à chaque cycle) ni pour un refus. 5 s après l'ordre, le plugin lance la commande « Rafraîchir » de l'équipement du retour, au plus toutes les 30 s (avertissement si elle n'existe pas). L'alerte « Retour jamais relu depuis l'ordre » n'arrive qu'une minute après le délai de confirmation.
- **Limite Hoymiles la nuit** : plus aucune réduction quand la production est sous le seuil de soleil (une petite injection la nuit vient de la régulation du Victron, pas des panneaux). Cela évite des écritures inutiles en mémoire flash.
- Nouvelle info « Plan du ballon » (widget et journal) ; le simulateur affiche ce plan.
- Une chauffe EDF lancée en heure creuse va jusqu'au thermostat, même si la prévision s'améliore (pas de va-et-vient).
- Le seuil fixe de « prévision médiocre » (8 kWh) est supprimé, y compris avec une autre source que Solcast. Sans prévision horaire (Solcast absent, en erreur, prévision de plus de 6 h ou commandes horaires introuvables, ce dernier cas étant signalé dans le journal), le ballon chauffe sur EDF dès que le soleil du moment ne suffit pas.

## 0.11.0

- **Correctif majeur : afficher le widget exécutait les commandes d'action du Gestionnaire** (priorité, simulation, pilotage, réserve). Elles pouvaient changer toutes seules, désactiver le pilotage ou le plugin. Le widget ne lit plus que les commandes d'information.
- **Fiabilité du démon** : la configuration est relue en base à chaque cycle (le démon voit enfin les changements faits depuis le widget) ; si elle est illisible, le cycle tourne en simulation avec une alerte ; une commande introuvable donne une alerte au lieu d'un cycle mort ; chaque étape du cycle est isolée (un ordre en échec n'empêche plus les autres ni les alertes) ; alertes Discord sans rafale (clé par commande manquante), avec délais de connexion et code HTTP journalisé ; journal de simulation sans fuite de cache.
- **Limite Hoymiles** : un soutirage inférieur au bruit de mesure (50 W) ne remet plus la limite au maximum ; une montée de la Tesla suivant un palier n'est plus prise pour un réglage manuel ; le surplus écrêté est oublié quand le soleil passe sous la limite ; on libère la puissance du consommateur moins l'injection déjà visible ; 15 s minimum entre deux réductions critiques ; le délestage reste possible tant que la Tesla ne charge pas.
- **Passage en simulation** : les limites Hoymiles, onduleur et charge sont remises une fois au maximum.
- Ballon : un ballon « terminé » et chaud n'est plus compté dans l'énergie à chauffer pour la réserve de nuit.
- Widget et simulateur : plusieurs widgets sur une page ne s'écrasent plus, noms échappés (sécurité), mises à jour regroupées, curseurs plus réactifs, libellé réseau qui ne déborde plus ; simulateur : plus de tuiles figées après un choix dans une liste, bouton « Réinitialiser » fiable, journal plus léger.
- Pages : défauts d'un nouvel équipement appliqués (coupure à thermostat atteint cochée), champs ajoutés (min_pv, imp_off, alert_rearm, commande de seuil Tesla), champs réservés signalés, saisie des heures creuses plus robuste, documentation alignée sur le comportement réel.

## 0.10.0

- **Limite Hoymiles : jamais d'injection au-delà de l'agressivité de la Tesla** (500 / 1000 / 2000 W, plus de bande de tolérance) ; avec la Tesla pas encore en charge, 500 W seulement.
- **Sans Tesla active (débranchée, Stand-By, pleine, bloquée) : aucune injection** (au-delà de 50 W de tolérance de mesure, la limite est réduite pour la ramener à zéro).
- **On allume d'abord un consommateur, puis on libère exactement sa puissance** sur la limite, et ainsi de suite ; un consommateur peut démarrer grâce au surplus que la limite avait écrêté. La batterie qui peut absorber davantage voit sa puissance libérée de la même façon. Un soutirage EDF remet toujours la limite au maximum.
- Les petites réductions respectent toujours l'écriture espacée du curseur (60 s) pour ménager la mémoire flash ; seules les injections de 500 W et plus sont réduites immédiatement.

## 0.9.0

- **Priorité Tesla** : la batterie ne se charge pas du tout tant que la Tesla est en mode solaire et qu'elle a de la place ; la Tesla prend toute la puissance disponible. Si la Tesla est pleine ou arrêtée, la batterie reprend la charge.
- **Priorité Batterie** : la batterie se charge à pleine puissance et la Tesla ne prend que le reste, **jusqu'à un seuil de SOC réglable avec un curseur** (widget et simulateur) ; au-delà, la Tesla passe d'abord. Le seuil est envoyé à teslasmartcharge (`set_seuil_batterie_maison`). Il remplace le 80 % fixe.

## 0.8.1

- **La Tesla n'attend plus jamais un niveau de batterie.** En priorité Batterie (teslasmartcharge « maison »), la batterie passe d'abord mais la voiture prend tout ce que la batterie n'absorbe pas (l'injection) et charge dès 2 A (460 W). Le simulateur reproduit cette règle. Nécessite teslasmartcharge 1.3.0-beta.

## 0.8.0

- **Extinction propre d'un équipement que l'on cesse de piloter** (voyant rouge ou commande « Piloté OFF ») : radiateurs et ballon sont mis à OFF ; la Tesla passe en Stand-By (ce qui arrête la charge en cours) puis en « Non actif » (teslasmartcharge ne fait plus rien : sans l'étape Stand-By, la charge en cours aurait continué). Même principe prévu pour la climatisation. Rien n'est envoyé en mode simulation. Quand la Tesla redevient pilotée, elle repasse en Stand-By et energyManager la remet en Solaire au branchement.
- Widget et simulateur : la case « Limites » est sur deux lignes (le texte débordait).

## 0.7.3

- Simulateur : la tuile de la Tesla affiche le calcul de teslasmartcharge (surplus = batterie − réseau + voiture, courant visé, mini 2 A / 460 W, délai de confirmation, plafond de puissance maximale, priorité maison). Hausses confirmées en 10 s comme dans teslasmartcharge 1.2.

## 0.7.2

- **Correctif majeur : le plugin se désactivait.** L'interrupteur « Pilotage » enregistrait son état dans la clé de configuration `active`, qui est aussi celle que Jeedom utilise pour l'activation du plugin : passer le pilotage au rouge désactivait tout le plugin (et le démon). L'état du pilotage utilise maintenant la clé `pilot_active` ; au premier démarrage le pilotage est actif.
- La question Discord « Compléter avec EDF ? » n'est plus envoyée en mode simulation.
- En simulation, un même ordre n'est journalisé qu'une fois toutes les 5 minutes (au lieu de chaque cycle).

## 0.7.1

- Robustesse : une erreur lors de l'installation ou de la mise à jour d'un équipement, ou dans un cycle du démon, est journalisée (fichier et ligne) au lieu de faire échouer ou désactiver le plugin.

## 0.7.0

- **Réserve de nuit apprise** : le plugin mesure la consommation de la maison de la tombée du jour au lever du soleil, garde les 14 dernières nuits et en déduit le SOC à laisser au soir (SOC mini + besoin de la nuit avec 15 % de marge, sur la capacité de la batterie). Mode **Auto** par défaut ; tant que 3 nuits n'ont pas été mesurées, la valeur par défaut est de 6 kWh.
- **Visible dans le widget** : le texte sous les boutons indique l'origine de la réserve (auto ou manuelle, consommation de nuit apprise, nombre de nuits, nuit en cours). Le bouton **Auto** bascule en manuel ; la jauge n'est utilisable qu'en manuel.
- teslasmartcharge 1.2.0-beta : hausses d'ampérage confirmées en 10 s ; le délai laissé à la Tesla par energyManager passe de 120 s à 60 s.

## 0.6.2

- **Retour à l'état sûr** : au passage de l'interrupteur de pilotage au rouge, les limites que le plugin avait réduites (micro-onduleurs Hoymiles, onduleur Victron, charge de la batterie) reviennent une fois à leur valeur maximale. Rien n'est envoyé en mode simulation.

## 0.6.1

- **Onduleur Victron à 0 W pendant que la Tesla charge** : la batterie maison ne décharge pas pour la Tesla ; la limite onduleur revient à son maximum quand la Tesla ne charge plus (arrêtée ou débranchée), après 30 s. Nécessite l'ordre et le retour « puissance onduleur » dans la configuration Victron. Affichée dans le widget et le simulateur.
- Correctif : plusieurs textes du fichier de tests `tests/engine_test.php` contenaient des apostrophes non échappées (le fichier ne s'exécutait pas).

## 0.6.0

- **Correctif : boucle de la limite Hoymiles** (réduction puis retour au maximum toutes les 10 s, écritures répétées du curseur et alertes en rafale).
- **Agressivité de la Tesla** (équipement Tesla) : Petite 500 W, Moyenne 1000 W, Grande 2000 W. Tant que la Tesla ne charge pas, seuls 500 W sont libérés sur la limite des micro-onduleurs pour déclencher la charge ; une fois en charge, la limite monte par paliers de l'agressivité à mesure que la Tesla consomme ce qui a été libéré. Au-delà du budget d'injection, on réduit seulement jusqu'au budget (jamais jusqu'à zéro tant que la Tesla peut absorber).
- Une hausse manuelle de la charge de la Tesla remet la limite au maximum immédiatement.
- **Marge EDF de teslasmartcharge** : lue automatiquement (`marge_actuelle`). Une marge négative autorise un soutirage EDF que energyManager accepte sans réagir.
- Alertes Discord antirebond : une alerte n'est réarmée qu'après 120 s sans réapparaître ; pas d'alerte « injection critique » pendant que la Tesla monte dans son budget.
- Simulateur : agressivité et marge de la Tesla réglables.

## 0.5.0

- **Tesla branchée = mode Solaire automatique** : energyManager lit si la voiture est branchée (`charge_port_latch` du plugin Tesla, détecté automatiquement depuis teslasmartcharge) et passe teslasmartcharge de Stand-By à Solaire, une seule fois par branchement. Il ne touche jamais aux modes « Non actif » et « Planifié ». Commande « Stand-by » retirée de l'équipement Tesla (Stand-By = voiture débranchée).
- **Ballon réchauffé si l'eau redescend** : un ballon « terminé » (thermostat atteint) mais dont l'eau est repassée sous le minimum (50 °C par défaut) est de nouveau chauffé, au soleil ou en heure creuse d'après-midi, avant l'heure limite. À l'échéance, s'il est froid : OFF et alerte Discord.
- Température minimale du ballon : 50 °C par défaut (réglable sur l'équipement).
- Simulateur : la Tesla se règle en Branchée / Débranchée / Non actif ; on voit energyManager la passer en Solaire.

## 0.4.2

- **La Tesla n'est jamais bridée** : tant qu'elle est en mode Solaire avec de la place (plage de 2 A / 460 W à 32 A / ~7 kW), la limite Hoymiles reste au maximum, même avec une forte injection. Exception : injection critique qui dure plus de 5 minutes malgré tout (Tesla bloquée) ou maximum légal atteint.
- Priorité Tesla : la batterie n'est mise à 0 W de charge qu'une fois la voiture réellement en charge (≥ 460 W). Avant, teslasmartcharge compte la charge de la batterie dans son surplus et démarre normalement ; plus d'injection perdue pendant la montée en puissance.
- Puissance maximale de la Tesla : 7200 W par défaut.
- Simulateur : la Tesla reproduit teslasmartcharge (surplus = batterie - réseau + voiture, paliers de 230 W, confirmation 60 s, coupure immédiate si la maison se vide, seuil batterie en priorité « maison »).

## 0.4.1

- Correctif : la page de configuration du plugin s'affichait vide (erreur de syntaxe PHP introduite en 0.4.0).

## 0.4.0

- **Réserve de nuit** : une jauge (widget et simulateur) indique le SOC que la batterie doit encore avoir au soir, quand la production passe sous le talon de la maison. Le ballon ne passe avant la batterie que si le SOC projeté au soir reste au-dessus (avec la prévision solaire restante si elle est configurée, sinon avec le SOC actuel). Sinon il n'utilise que l'injection réelle ou l'heure creuse EDF, et il est coupé si la batterie se décharge pour lui.
- **Échéance du ballon** : s'il n'a pas atteint la température de son thermostat à l'heure limite (16 h par défaut), il est mis sur OFF et une alerte Discord est envoyée une seule fois par jour. La réponse « Compléter avec EDF » reste possible ensuite.
- **Mention Discord** : nouveau champ « Votre identifiant Discord » ; les alertes critiques vous mentionnent.
- **Limite Hoymiles** : elle reste au maximum tant que quelque chose peut absorber la production (Tesla en mode solaire, consommateur qui démarre ou démarrerait, batterie qui peut charger, ballon sous 50 °C). Elle n'est réduite que s'il n'y a plus rien à alimenter, et revient **immédiatement** au maximum dès qu'une charge arrive.
- Simulateur : jauges « réserve de nuit » et « prévision solaire restante », indication du SOC projeté.

## 0.3.2

- Correctif : la puissance théorique et la puissance mesurée d'un ballon ou d'un radiateur n'étaient pas enregistrées (les champs de la Tesla utilisaient les mêmes clés et écrasaient la valeur à la sauvegarde). La Tesla a maintenant ses propres champs ; ses anciennes valeurs sont reprises. **Ressaisir la puissance théorique des ballons et radiateurs après la mise à jour.**

## 0.3.1

- Ballon : action prioritaire. Il démarre dès que le surplus mobilisable (injection + puissance de charge de la batterie + puissance de la Tesla) atteint 70 % de sa puissance, quel que soit le SOC, sans attendre la batterie ni la Tesla.
- Ballon en heure creuse d'après-midi : si le soleil ne suffit pas, chauffe EDF jusqu'à ce que le thermostat coupe (il n'est plus arrêté à 52 °C).
- Le message de décision explique pourquoi un consommateur attend (surplus disponible et besoin).

## 0.3.0

- Page de simulation complète (bouton « Simulateur » de la page des équipements) : widget powerFlow animé, jauges actionnables (solaire disponible, talon maison, SOC, eau du ballon, température des pièces), heure et vitesse réglables, courbe solaire de la journée.
- Le simulateur exécute le vrai moteur de décision avec la configuration réelle (équipements, priorités, plages HC) ; modèle simplifié de la batterie, du ballon, des pièces et de teslasmartcharge. Décisions, ordres et alertes affichés en direct. Rien n'est lu ni envoyé sur l'installation.
- Possibilité de tester : interrupteurs de pilotage, modes des équipements, priorité Tesla/Batterie, cible 95/100 %, panne de mesure, réponse Discord « Compléter avec EDF ».
- Jeu d'équipements de démonstration si aucun équipement n'est encore créé.

## 0.2.2

- Interrupteur général rouge/vert dans le widget : vert = energyManager pilote, rouge = il mesure et affiche seulement (aucun ordre, aucune alerte).
- Un voyant rouge/vert cliquable par consommateur : vert = piloté par le plugin, rouge = laissé de côté. Commandes `Piloté ON/OFF` disponibles sur chaque équipement.
- Le SOC batterie n'est plus contrôlé en âge par défaut (paramètre « Âge maximal du SOC batterie », 0 = aucun contrôle). Seule son absence bloque le pilotage.

## 0.2.1

- Correctif : les plages d'heures creuses n'étaient pas mémorisées (Jeedom décode automatiquement les valeurs ressemblant à du JSON). Nouveau format texte.
- Lecture du cache plus robuste.

## 0.2.0

- Intégration de teslasmartcharge : energyManager commande `set_mode` et `set_priorite_charge` et lit `mode_actuel`.
- Priorité Tesla : les autres consommateurs et le bridage Hoymiles attendent que la voiture monte en puissance.
- Plages d'heures creuses multiples avec sélecteur d'heure (remplace la saisie texte).
- Widget : sens du flux réseau corrigé (le soutirage positif va du réseau vers la maison).

## 0.1.0

- Structure du plugin au format market (info.json, install, configuration, démon).
- Moteur de décision pur et testé : surplus, délestage, limitation Hoymiles en dernier recours, tampon batterie 95 %, priorité Tesla/batterie, ballon.
- Équipements : consommateur simple, ballon, Tesla, gestionnaire.
- Mode simulation par défaut, simulateur de décisions.
- Alertes Discord en boucle, vérification des retours Victron/Ahoy.
- Widget powerFlow (dashboard et mobile).
