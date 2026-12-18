# Journal détaillé et envoi quotidien vers GitHub — conception

Date : 2026-12-18. Statut : validée par le propriétaire.

## Intention

Pouvoir **auditer le plugin** : vérifier après coup que chaque décision était la bonne, retrouver pourquoi un ordre a été donné à un instant précis, repérer les erreurs de réglage ou de code, et accumuler des mois de données pour améliorer les règles (habitudes, prudence de la prévision, curseur de charge…).

Aujourd'hui c'est impossible au-delà de quelques heures :

- Jeedom ne garde le détail des courbes que 2 h (`historyArchiveTime = 2` par défaut), puis une moyenne par heure ;
- le journal du plugin est coupé aux 500 dernières lignes (`maxLineLog = 500` par défaut) ;
- ce que le plugin décide (limites appliquées, décision, raison) n'est pas historisé.

Le plugin tiendra donc **son propre journal, à la résolution du cycle**, et pourra l'envoyer chaque nuit dans un **dépôt GitHub privé** choisi par l'utilisateur.

## Objectifs

1. **Journal détaillé** : une ligne par cycle du démon (10 s par défaut), avec les valeurs exactes lues et décidées, sans moyenne. Un fichier par jour, 7 jours gardés sur le serveur Jeedom.
2. **Instantané** : à chaque envoi, une photo de la configuration, des équipements, de l'état interne et des versions, en clair sauf les deux clés d'accès (jeton GitHub, URL du webhook Discord).
3. **Envoi quotidien** vers un dépôt GitHub **privé** : la journée complète de la veille, à 00 h 05, avec rattrapage des jours manqués.
4. **Envoi immédiat** depuis la configuration du plugin (bouton « Envoyer maintenant ») : journal du jour en cours + instantané, pour un audit sans attendre la nuit. Il sert aussi de test.

## Non-objectifs

- **Pas de bouton d'export zip** : l'envoi immédiat le remplace (le propriétaire a proposé de s'en passer). Un export local pourra être ajouté plus tard pour qui n'utilise pas GitHub.
- Pas d'analyse automatique dans le plugin : il enregistre et envoie, l'analyse se fait ailleurs.
- Pas de lecture depuis GitHub : envoi seul.
- Pas de changement de l'historique Jeedom ni de ses réglages.
- Pas d'autre destination que GitHub.

## Anti-objectifs (échec même si « ça marche »)

- Le journal ou l'envoi **retarde ou bloque un cycle de pilotage**.
- Des données de consommation finissent dans un **dépôt public** (elles révèlent présences, absences, vacances).
- Le jeton GitHub apparaît dans un journal, un instantané, un message d'erreur ou un message Discord.
- Le disque se remplit (plus de 7 jours gardés, fichier qui grossit sans limite).
- Discord reçoit une alerte d'envoi à chaque heure.

## Contraintes

- Plugin générique, dépôt public : aucune donnée d'installation dans le code, les tests, la doc. Le dossier de données (`data/`) est ajouté au `.gitignore`.
- Pas de JSON dans la configuration : dépôt, jeton, date du dernier envoi en texte simple.
- PHP 8.2 avec `curl` (déjà requis) et `zlib`.
- Les règles pures (format d'une ligne, masquage, choix des jours à envoyer, chemins, purge) vont dans une classe pure testable sans Jeedom ; l'appel HTTP est isolé pour pouvoir être remplacé dans les tests.
- L'envoi ne tourne **jamais** dans le cycle du démon ni dans les crons partagés de Jeedom (`cron5`, `cronHourly`… tournent l'un après l'autre pour tous les plugins : un envoi lent les bloquerait). Il a sa propre tâche Jeedom, comme le démon.

## Approches envisagées

**Portée de l'audit**

1. Export seul (photo de l'instant) : rejeté, ne permet pas de retrouver une décision passée.
2. **Export + journal propre au plugin** : retenu par le propriétaire.

**Résolution du journal**

1. Une ligne par minute : rejeté, cache les délais de 30 s (délestage) et 60 s (décharge) que l'audit doit vérifier.
2. **Une ligne par cycle** : retenu.

**Destination**

1. Dépôt public du plugin : rejeté, publierait les habitudes du foyer.
2. **Dépôt privé séparé, écrit par l'API HTTP de GitHub** : retenu, pas de git ni de clé SSH sur le serveur, jeton limité à un seul dépôt.
3. Git installé sur le serveur Jeedom : rejeté, dépendance et configuration en plus, plus fragile.

**Sortie à la demande**

1. Bouton d'export zip : rejeté au profit de 2 (deux chemins à maintenir pour le même besoin).
2. **Bouton « Envoyer maintenant »** vers le même dépôt : retenu.

## Conception

### 1. Journal détaillé

- **Écriture** : à la fin de chaque cycle du démon, dans tous les cas (réel, simulation, pilotage désactivé), dans une étape isolée comme les autres (`guard`). Une erreur d'écriture ne touche jamais au pilotage ; elle est signalée au plus une fois par jour.
- **Fichier** : `data/journal/AAAA-MM-JJ.jsonl` (date locale de Jeedom), une ligne JSON par enregistrement, ajout avec verrou. Le jour terminé est compressé en `.jsonl.gz`. Les fichiers de plus de 7 jours sont supprimés. Le dossier est exclu des sauvegardes de Jeedom (`backupExclude`), qu'il alourdirait de plusieurs dizaines de Mo.
- **Ligne de cycle** : le propriétaire veut **le plus d'informations possible** (révision du 2026-12-18) : les valeurs sont écrites brutes, sans arrondi, et la ligne reprend tout ce que le moteur a vu et produit. Elle contient :
  - l'heure (horodatage Unix), la durée du cycle (ms), simulation 0/1, pilotage actif 0/1, vacances 0/1, créneau HC/HP ;
  - les mesures telles que le moteur les a vues : réseau, PV, batterie, SOC, maison, et la liste des mesures périmées ;
  - les limites lues (onduleur, Hoymiles, charge), les plafonds manuels, le curseur de charge (choix et niveau appliqué) ;
  - la prévision utilisée : kWh restants, prévision basse, prudence appliquée ;
  - **tous les équipements** (pilotés ou non), avec **tout** l'état construit pour le moteur (nom, puissance, marche, mode, consigne et température des clims, eau du ballon, état de la Tesla, besoins appris…) ;
  - **toute la sortie d'information du moteur** (décision, avis par équipement, flux, prêt de la batterie, période grise, budget Hoymiles, projection de la nuit…) et **sa mémoire** (minuteries de délestage, de décharge, de démarrage…) ;
  - chaque action décidée (type, cible, valeur, raison) avec son sort : `envoyé`, `simulé`, `répété` (même ordre dans les 5 min, non réécrit au journal Jeedom), `échec` ;
  - les alertes émises dans le cycle et les étapes en échec (libellé du `guard`) ;
  - **la valeur de chaque commande externe référencée** dans la configuration du plugin et des équipements (températures extérieures, compteurs du jour, lever et coucher du soleil, retours Victron et Hoymiles…), commandes d'action exclues.
- **Ligne de mise à jour**, écrite seulement quand la valeur change (et au premier cycle de chaque jour, pour que chaque fichier se suffise) : configuration du moteur, prévision Solcast heure par heure d'aujourd'hui et de demain, consommation habituelle du jour, saison, modes des groupes de clims, et commandes info du Gestionnaire : plan, plan du ballon, bilan, dialogue, habitudes, raison du curseur de charge, réserve de nuit, rendement batterie, limites maximales, plafonds, énergie du jour, vacances.
- **Ligne d'événement**, écrite hors cycle :
  - action de l'utilisateur sur une commande du Gestionnaire ou d'un équipement (pilotage ON/OFF, simulation, curseurs, plafonds, réponses OUI/NON, vacances, confort, mi-saison…) : heure, commande, valeur ;
  - cycle entier en erreur (exception attrapée par le démon) : heure, message.
- **Volume** : 4 à 6 Ko par ligne avec une dizaine d'équipements, soit environ 35 à 50 Mo par jour en clair et, les lignes se répétant beaucoup, quelques Mo par jour une fois compressé : de l'ordre de 1 à 2 Go par an sur GitHub. Si le dépôt grossit trop, un dépôt par an.

### 2. Instantané

Un fichier `etat.json`, construit au moment de l'envoi :

- versions : plugin (`plugin_info/info.json`), Jeedom, PHP ; fuseau horaire ; heure de construction ;
- réglages Jeedom utiles à l'audit : niveau de journal du plugin, `maxLineLog`, `historyArchiveTime` ;
- état du démon ;
- **réglages du plugin** (toutes les clés), **en clair** : le dépôt est privé, le propriétaire ne veut rien masquer. Seules les deux clés d'accès, inutiles à l'étude, restent hors des envois : le jeton GitHub (jamais présent) et l'URL du webhook Discord (remplacée par « masqué » ; une référence de commande Jeedom est gardée) ;
- **équipements** du plugin : identifiant, nom, type, activé, configuration, et chaque commande (identifiant, logicalId, nom, type, sous-type, unité, valeur actuelle, date de valeur, historisée) ;
- **commandes externes référencées** par les réglages du plugin et des équipements (`#…#`), plus celles des équipements désignés par leur identifiant (split MQTT d'une clim, équipement Solcast, équipement Tesla) : nom humain, identifiant, valeur actuelle, date de valeur, unité, historisée ;
- **état interne** : toutes les clés de cache `energyManager::…`, y compris celles suffixées par un identifiant d'équipement. La liste des clés est tenue dans le code ; un test vérifie que chaque clé de cache écrite dans les sources y figure.

Le journal Jeedom du plugin (ce qu'il en reste) est joint tel quel (`jeedom.log`).

### 3. Envoi vers GitHub

- **Dépôt** : `propriétaire/nom`, branche par défaut. Avant chaque série d'envois, le plugin lit les métadonnées du dépôt et **refuse d'envoyer si le dépôt n'est pas privé** (alerte, voir plus bas).
- **Arborescence** :

  ```
  AAAA/MM/AAAA-MM-JJ/journal.jsonl.gz
  AAAA/MM/AAAA-MM-JJ/etat.json.gz
  AAAA/MM/AAAA-MM-JJ/jeedom.log.gz
  ```

  Un envoi immédiat écrit dans le dossier du jour en cours (journal partiel, état du moment) ; l'envoi de la nuit le remplace par la journée complète.
- **Tâche dédiée** : une tâche Jeedom propre au plugin (objet `cron` comme le démon), toutes les heures à hh:05, créée à l'installation et à la mise à jour, supprimée à la désinstallation. À chaque passage :
  1. purge des fichiers locaux de plus de 7 jours ;
  2. si l'envoi est activé : envoie, du plus ancien au plus récent, chaque jour terminé encore présent localement et pas encore envoyé ;
  3. retient le dernier jour envoyé et l'heure du dernier succès (configuration, en texte).

  Premier essai à 00 h 05 (à 23 h 55 il manquerait les dernières minutes), puis toutes les heures en cas d'échec.
- **Un seul envoi à la fois** : un verrou empêche la tâche de la nuit et le bouton « Envoyer maintenant » de tourner ensemble.
- **Délais** : connexion 10 s, 60 s au plus par fichier. Un fichier compressé anormalement gros (plus de 50 Mo) n'est pas envoyé et déclenche une alerte.
- **Échecs** :
  - réseau ou GitHub indisponible : avertissement au journal Jeedom, nouvel essai l'heure suivante ;
  - alerte Discord (niveau avertissement) si la veille n'est toujours pas envoyée à midi, ou dès que GitHub refuse le jeton ou ne trouve pas le dépôt (401, 403, 404), ou si le dépôt est public ; **au plus une alerte d'envoi par jour** ;
  - le texte des erreurs ne contient jamais le jeton.
- **Sans journal** (case décochée) : l'envoi part quand même avec l'instantané et le journal Jeedom.

### 4. Configuration du plugin

Nouvelle section « Audit et journal », en bas de la page :

- case **Journal détaillé** (cochée par défaut, ajoutée aux options par défaut de l'installation) ;
- case **Envoi quotidien vers GitHub** (décochée par défaut) ;
- **Dépôt GitHub** (`propriétaire/nom`) ;
- **Jeton GitHub** (champ masqué), avec une aide : jeton « fine-grained » limité à ce seul dépôt, droit *Contents : Read and write* ;
- bouton **Envoyer maintenant** (réservé aux administrateurs) : envoie le jour en cours et l'instantané, puis affiche « Envoyé à HH:MM » ou l'erreur en clair (jeton refusé, dépôt introuvable, dépôt public, réseau) ;
- ligne d'état : dernier envoi réussi (date et heure, jour envoyé), dernière erreur.

La documentation utilisateur explique comment créer le dépôt privé et le jeton.

## Tests attendus

- Classe pure : format d'une ligne (clés, sort de chaque action), lignes de mise à jour, retrait des clés d'accès, choix des jours à envoyer (rattrapage, ordre, jour en cours exclu la nuit), chemins dans le dépôt, purge à 7 jours.
- Intégration (mock Jeedom) : une ligne écrite par cycle en réel, en simulation et pilotage désactivé ; un échec d'écriture n'empêche pas le cycle ; dépôt public refusé ; jeton absent de toute sortie ; une seule alerte par jour.
- Couverture des clés de cache (voir Instantané).

## Laissé au constructeur

- Noms exacts des classes, fonctions, clés de configuration et clés JSON (dans le respect des principes ci-dessus).
- API GitHub utilisée (fichier par fichier ou un seul commit par jour) et message de commit.
- Moment de la compression d'un jour terminé (au changement de jour ou au passage de la tâche).
- Présentation exacte de la section dans la page de configuration et texte d'aide.
