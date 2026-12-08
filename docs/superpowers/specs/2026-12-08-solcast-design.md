# Prévisions Solcast pour le ballon — conception

## Intention

Le ballon chauffe **tous les jours** (règle primordiale). La prévision solaire sert à choisir, chaque jour, entre attendre le soleil et chauffer sur EDF en heures creuses de l'après-midi. Le plugin doit s'adapter en continu : la prévision Solcast change dans la journée et le plan est recalculé à chaque cycle.

Aujourd'hui, ce choix se fait sur le surplus **du moment** : un nuage pendant les HC déclenche EDF même si le soleil revient une heure plus tard.

## Objectifs

- Choix de l'équipement Solcast dans la configuration du plugin (ID 3180 chez l'utilisateur).
- Pendant les HC d'après-midi, n'utiliser EDF que si le soleil prévu ne suffira pas, sans jamais risquer l'eau froide.
- SOC projeté au soir (ballon avant batterie) calculé avec Solcast J+0.
- Plan du ballon visible (widget, simulateur, log).

## Hors périmètre

- MeteoFull : gardé pour la clim et les radiateurs (températures prévues), plus tard.
- Prévision J+1 : non utilisée.
- Fusion de plusieurs sources.

## Contraintes

- Batterie jamais chargée par EDF ; ballon sur EDF seulement en HC d'après-midi (inchangé).
- Échéance du ballon (16 h) inchangée.
- Sans Solcast ou avec des données en erreur : comportement actuel (surplus du moment).
- Piège Jeedom : config stockée en texte.

## Approches envisagées

1. **Simple** : Solcast remplace la commande générique ; « prévision médiocre » = soleil restant < besoin du ballon. Peu adaptatif.
2. **Dernier moment** (retenue) : décision recalculée à chaque cycle d'après la prévision horaire jusqu'à l'échéance ; EDF tout de suite si le soleil ne suffira pas, sinon on attend, avec une heure limite de bascule sur EDF.
3. **Plan du jour figé dès le matin** : écartée car trop rigide. Son esprit est repris dans la 2 : le plan est affiché et réévalué à chaque cycle.

## Conception (approche 2)

**Lecture Solcast** (`energyManager.class.php`) : commandes retrouvées **par leur nom** dans l'équipement choisi :
- `Prévision J+0` (Wh restants aujourd'hui) ;
- `Prévision J+0 avec plus de nuages` (pessimiste) ;
- `Jour 0 entre HHh et HHh` (Wh par heure) ;
- `Erreur de récupération des données` (1 = ignorer Solcast).

Les valeurs sont converties en kWh et passées au moteur dans `state` : `forecast_kwh` et un tableau horaire `forecast_hourly`.

**Prévision pessimiste horaire** *(mon choix)* : Solcast ne donne le pessimiste qu'en total. On l'obtient par heure en multipliant les valeurs horaires par (J+0 plus de nuages ÷ J+0). L'heure en cours est comptée au prorata des minutes restantes.

**Décision du ballon** (`energyManagerEngine`, pendant les HC d'après-midi, ballon froid ou en chauffe) :
- besoin = litres × 1,163 × (nominal − eau) ÷ 1000 kWh. Il est recalculé à chaque cycle, donc le soleil déjà reçu le diminue ;
- soleil attendu = prévision pessimiste de maintenant à l'échéance − talon × heures restantes *(mon choix : le talon de la maison est servi d'abord)* ;
- heure limite EDF = min(fin des HC, échéance) − besoin ÷ puissance du ballon ;
- **EDF** si soleil attendu < besoin, ou si l'heure limite est atteinte ;
- sinon **attente du soleil** (raison affichée : « soleil prévu X kWh ≥ besoin Y kWh, EDF au plus tard à HHhMM ») ;
- sans prévision valable, la règle actuelle s'applique.

`forecast_poor` et le seuil fixe `forecast_min_kwh` disparaissent, remplacés par cette comparaison.

**SOC projeté au soir** : il utilise `forecast_kwh` issu de Solcast J+0 (prévision normale). Formule inchangée.

**Configuration** : section « Prévisions » avec un sélecteur d'équipement (`solcast_eqlogic`). La commande générique `cmd_forecast_kwh` reste en secours pour une autre source *(mon choix, utile pour le market)* ; Solcast est prioritaire.

**Affichage** *(mon choix)* : nouvelle info texte « Plan du ballon » (widget) et ligne de log quand le plan change. Simulateur : une jauge « soleil prévu d'ici l'échéance » remplace la jauge actuelle et le plan s'affiche.

**Tests** : cas dans `tests/engine_test.php` : soleil suffisant (attente), insuffisant (EDF immédiat), heure limite atteinte, pas de prévision (règle actuelle), Solcast en erreur.

**Docs** : changelog 0.12.0, index.md (Prévisions), CONCEPTION.md (points ouverts).

## Laissé au développeur

Le format exact du nom horaire (tolérer espaces et majuscules) et l'emplacement de la jauge dans le simulateur.
