# Prêt manuel de la batterie au ballon : le curseur devient un ordre

Conception courte (petit changement), décidée avec l'utilisateur le 23/12/2026 d'après le journal du 22/12.

## Intention

Le 22/12 à 14:13, l'utilisateur règle le curseur du ballon (voyant rouge) à 1000 W. À 14:20 la chauffe EDF de l'heure creuse
démarre et le plugin met l'onduleur à 0 W (« la batterie garde sa charge pour la soirée » + période grise) : la batterie ne
délivre rien. Aujourd'hui le curseur n'est qu'un **plafond** du prêt automatique (`ecsLoan`), il ne lève aucune garde.
L'utilisateur le veut comme un **ordre de prêt**.

## Règle retenue (décidée par l'utilisateur)

- Le curseur est un ordre de prêt **pour le ballon seulement, et seulement tant qu'il chauffe** (ordre ON voulu par le plugin,
  ou relais allumé avec une puissance d'au moins 100 W).
- Pendant ce temps, l'onduleur est limité à ce plafond (au plus `inv_max`) : la période grise et la garde « chauffe EDF du
  ballon » (et la garde des heures creuses de la nuit) sont levées pour le ballon.
- Quand le ballon s'arrête (thermostat atteint, ordre OFF), la batterie reprend le pilotage d'avant, sans rien mémoriser :
  grise ou gardée → 0 W, sinon valeur maximale.
- Le prêt est pris en compte dans les prévisions : la simulation du soir (`eveningSim`, qui sert au prêt automatique, à la
  période grise du moteur et au soleil perdu) et le plan heure par heure (`energyManagerPlan`, chauffe EDF de l'heure creuse).

## Hors périmètre / limites

- **Tesla en charge** (révisé le 23/12 par l'utilisateur) : le prêt passe AVANT sa garde. Il a codé teslasmartcharge pour réguler
  sur la puissance solaire disponible, donc la Tesla ne mange pas la batterie ; à revérifier l'été (pas assez de soleil l'hiver).
  Le plugin n'a aucun ordre de puissance sur la Tesla (seulement le mode Solaire une fois au branchement).
- **Plancher** : le plugin arrête lui-même le prêt au SOC mini (`soc_min`, 10 %). Il n'écrit rien au Victron : les commandes
  `cmd_soc_min` de la configuration ne sont lues nulle part.
- **Démarrage du ballon** (révisé) : le prêt compte dans le surplus nécessaire pour démarrer sur le solaire (surplus + prêt ≥
  puissance), à toute heure, mode Instantané compris. Sans assez de soleil, le ballon ne démarre qu'en heure creuse de
  l'après-midi (règle existante) et chauffe alors avec le prêt. Décision humaine : au-dessus de tout, sauf le plancher.
- Le message « bloqué : raison » sur la case du ballon n'est pas dans cette livraison (la raison est déjà dans le journal et
  dans les messages : « prêt manuel au ballon : onduleur limité à X W »).
- Le plan ne modélise le prêt que pendant la chauffe EDF de l'heure creuse de l'après-midi (le cas observé) ; les heures de
  soleil restent servies par le soleil seul.

## Approches écartées

1. Plafond seul (statu quo) : c'est le défaut constaté.
2. Ordre permanent, même ballon arrêté : écarté par l'utilisateur (la batterie doit reprendre son pilotage à l'arrêt).
3. **Retenue** : ordre tant que le ballon chauffe, garde levée, prévisions alignées.
