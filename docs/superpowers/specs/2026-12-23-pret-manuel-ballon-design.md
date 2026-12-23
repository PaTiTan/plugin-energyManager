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

- **Tesla en charge** : sa garde (onduleur à 0 W) reste prioritaire. L'onduleur est global : prêter au ballon obligerait la
  batterie à nourrir aussi la Tesla (jusqu'à 7 kW). Décision du moteur, à signaler si l'utilisateur veut l'inverse.
- Le démarrage du ballon sur le solaire n'est pas modifié : le prêt ne compte pas dans le surplus nécessaire pour démarrer.
- Le message « bloqué : raison » sur la case du ballon n'est pas dans cette livraison (la raison est déjà dans le journal et
  dans les messages : « prêt manuel au ballon : onduleur limité à X W »).
- Le plan ne modélise le prêt que pendant la chauffe EDF de l'heure creuse de l'après-midi (le cas observé) ; les heures de
  soleil restent servies par le soleil seul.

## Approches écartées

1. Plafond seul (statu quo) : c'est le défaut constaté.
2. Ordre permanent, même ballon arrêté : écarté par l'utilisateur (la batterie doit reprendre son pilotage à l'arrêt).
3. **Retenue** : ordre tant que le ballon chauffe, garde levée, prévisions alignées.
