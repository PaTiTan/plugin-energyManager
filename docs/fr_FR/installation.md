# Installer et tester Energy Manager

Ce tutoriel installe le plugin depuis GitHub, vérifie le code, puis le configure **en mode simulation**. Rien n'est commandé tant que vous ne désactivez pas la simulation.

## 1. Installer le plugin depuis GitHub

1. **Réglages → Système → Configuration → Mises à jour/Market → onglet Github** : cochez **Activer Github**. Le token est inutile pour un dépôt public.
2. **Plugins → Gestion des plugins**, puis l'ajout d'un plugin depuis une source (bouton Market ou « Ajouter un plugin » selon la version).
3. Source **Github** :
   - ID logique du plugin : `energyManager`
   - Utilisateur ou organisation : `PaTiTan`
   - Nom du dépôt : `plugin-energyManager`
   - Branche : `main`
4. Validez : le plugin apparaît dans la liste. Ouvrez-le et **activez-le**.
5. À l'activation, l'équipement **Gestionnaire d'énergie** est créé automatiquement.

## 2. Vérifier le code (en SSH, une seule fois)

```bash
cd /var/www/html/plugins/energyManager
find . -name "*.php" -exec php -l {} \;
for f in tests/*_test.php; do echo "== $f"; php "$f" || break; done
```

Attendu : « No syntax errors detected » pour chaque fichier, puis `Tous les tests passent.` pour chaque fichier de tests (la boucle s'arrête au premier qui échoue).
Si Node est installé, `node tests/widget_check.js` vérifie aussi le script du widget (attendu : `widget OK`).
Si une ligne est en erreur, envoyez-la : c'est le premier contrôle du code.

## 3. Configurer le plugin

**Plugins → Énergie → Energy Manager → icône Configuration.** Laissez **Mode simulation** coché.

1. **Mesures** : puissance réseau (**positive = soutirage EDF**, négative = injection), production PV, puissance et SOC batterie, puissance maison. Utilisez le bouton à droite de chaque champ pour choisir la commande. Si votre installation fournit des compteurs d'énergie du jour (**kWh produits, achetés à EDF, consommés par la maison, chargés et déchargés** par la batterie), renseignez-les dans la section « Compteurs d'énergie du jour » : ils s'affichent sur le schéma du widget (avec une flèche de comparaison avec la veille), et ceux de la batterie servent à mesurer son rendement. La **puissance batterie** est importante : sans elle, le plugin ne voit pas quand un consommateur tire sur la batterie.
   **Soleil direct et batterie** : les valeurs par défaut conviennent pour commencer ; les deux options (onduleur à 0 W pendant la chauffe EDF du ballon, période grise) sont cochées.
2. **Victron** : pour la charge batterie et l'onduleur, une commande d'**ordre** et une commande de **retour**. Configurez bien les retours : sans eux, le plugin ne peut pas vérifier que les ordres sont appliqués. (Les champs « SOC mini » sont réservés pour une version future.)
3. **Hoymiles** : le curseur de limite (ordre **et retour**, fortement recommandé), maximum 7600 W.
4. **Températures** : les 2 sondes extérieures (la présence des parents est réservée pour une version future).
5. **Tarification** : cliquez sur **Ajouter une plage** pour chaque période d'heures creuses, puis réglez le début et la fin avec le sélecteur d'heure (de 5 en 5 minutes). Par exemple : 01h00-07h00 et 14h00-16h00. Le reste du temps est en heures pleines. Saisissez aussi le **prix du kWh** en heures creuses et en heures pleines : l'onglet **Bilan** du widget calcule la facture avec (sans les deux prix, il ne donne que les kWh).
6. **Alertes** : webhook Discord (`https://discord.com/api/webhooks/...`) et, si vous voulez la question « compléter avec EDF ? », la commande de message du plugin Discord.
7. Sauvegardez.

## 4. Démarrer le démon

Sur la page du plugin, bloc **Démon** : cliquez **Démarrer** et activez la gestion automatique. Choisissez la cadence (10 s à 60 s) dans la configuration ; **après tout changement de cadence, redémarrez le démon** (elle n'est lue qu'au démarrage).

## 5. Créer les équipements

**Ajouter** sur la page du plugin, puis choisissez le type :

- **Consommateur simple (radiateur)** : commandes ON/OFF du Shelly, puissance mesurée, puissance théorique, sonde de la pièce, consigne, priorité 1 à 3, capteur d'ouverture.
- **Ballon d'eau chaude** : ON/OFF, puissance mesurée, température de l'eau, minimum 50 °C par défaut (réglable).
- **Tesla** : les commandes de teslasmartcharge `set_mode` (Définir Mode) et `set_priorite_charge` (Définir Priorité), l'info `mode_actuel` (Mode Actuel) et la puissance de charge. energyManager devient le seul décideur du mode et de la priorité : il lit le mode que teslasmartcharge choisit lui-même (Stand-By si débranchée, cible atteinte).

### Les climatisations

Une clim est un équipement par split, relié à Jeedom par jMQTT (ESP32 en ESPHome, liaison CN105). Le plugin règle le mode et la consigne.

1. **Ajouter** puis le type **Climatisation**.
2. Choisissez **l'équipement jMQTT du split** (bouton de sélection). Le plugin retrouve lui-même ses commandes par leur topic.
3. **Lisez le tableau de détection** affiché sur la page : chaque commande attendue (mode Chaud / Froid / Off, consigne, mode et consigne lus, température pièce Jeedom, disponibilité, et en option température clim et puissance) doit y être trouvée. **S'il en manque une obligatoire**, la clim n'est pas pilotable : corrigez les topics du modèle jMQTT (`…/mode/command`, `…/target_temperature/command`, `…/mode/state`, `…/target_temperature/state`, `…/room_temp_jeedom/state`, `…/status`).
4. Réglez le **Confort** (5 °C), les **garde-fous** (26 °C en Chaud, 20 °C en Froid) et la **priorité**. La case **Unité extérieure commune** est cochée par défaut : laissez-la cochée sur chacun des trois splits d'un tri-split (la puissance de l'unité extérieure est comptée une fois) et décochez-la pour un split qui a sa propre unité extérieure.
5. Enregistrez : le **voyant est rouge**. C'est voulu : vous le passerez au vert vous-même, après les essais ci-dessous.

## 6. Observer en simulation

- Commande **Décision** du Gestionnaire : ce que le plugin ferait à chaque cycle.
- **Analyse → Logs → energyManager** : chaque ordre est préfixé `[SIMULATION]`. Ces lignes sont de niveau **Info** : réglez le niveau de log du plugin sur **Info** (configuration du plugin, section Logs, ou Réglages → Système → Configuration → Logs), sinon vous ne verrez rien (Jeedom n'affiche par défaut que les erreurs). Passez-le sur **Debug** pour voir les ordres réellement envoyés une fois la simulation désactivée.
- Si la configuration du plugin est illisible (erreur de base de données), le cycle est forcé en simulation et une alerte est envoyée : aucun ordre n'est alors émis.
- Bouton **Simulateur** de la page du plugin : une installation virtuelle avec des jauges (soleil, talon, SOC, ballon, pièces), l'heure réglable et le journal des décisions en direct. À essayer avant toute mise en service.
- Placez le widget du Gestionnaire sur le dashboard.
- En simulation, chaque case affiche l'encadré **Si piloté** : ce que le plugin ferait de cet équipement, en direct (voir la documentation, « Aperçu si piloté »).

Vérifiez au moins une journée complète : démarrages au bon moment, aucun ordre incohérent, aucune alerte inattendue.

**Avant de passer une clim au vert en réel**, relisez avec elle une journée de journal (niveau Info) en simulation, pas à pas :

1. Voyant de la clim **vert**, **simulation activée** : la case affiche l'encadré **Si piloté**. Le journal ne contient que des lignes `[SIMULATION]` et `[APERÇU]`, aucun ordre n'est envoyé.
2. **Matin** : après 10 min avec une production au-dessus du talon + 200 W, l'aperçu annonce l'allumage (consigne d'origine, consigne de repos, mode). Sinon, lisez la raison (sonde de pièce inconnue, clim déjà allumée, ESP hors ligne, conflit de mode).
3. **Journée** : la régulation se lit dans les lignes `[SIMULATION]` du journal (« consigne 20,5 °C (plafond 23) : 600 W perdus » quand du surplus est perdu, « consigne 20 °C (repos 18,5) : soutirage 400 W » au soutirage EDF) : jamais plus d'un pas toutes les 4 min par groupe, jamais au-delà du plafond ni des garde-fous. En simulation, la consigne de la clim ne bouge pas : le plugin part de la dernière consigne simulée, les pas se suivent donc comme en réel. L'encadré **Si piloté** de la case, lui, recalcule la journée comme si la clim n'était pas encore allumée : il montre ALLUMERAIT ou RESTERAIT…, pas MONTERAIT / BAISSERAIT. Vérifiez que les radiateurs n'attendent que si une clim peut encore monter, et qu'au soutirage le ballon n'est coupé qu'une fois les clims revenues à leur consigne de repos.
4. **Soir** : après 30 min sous le seuil, consigne d'origine puis Off.
5. Vérifiez la tolérance aux imprévus. **En simulation, aucun ordre n'est envoyé : un réglage manuel sur la télécommande n'est pas détecté comme une intervention** et ne passe pas le voyant au rouge ; il produit seulement une ligne `[SIMULATION]` dans le journal (par exemple « déjà allumée au démarrage du matin »). Le passage au rouge après 2 min d'écart ne se teste donc qu'en réel, sur une clim que le plugin a déjà commandée. Débranchez en revanche l'ESP : même en simulation, alerte, voyant rouge, remise au vert refusée.
6. Quand tout est cohérent, **désactivez la simulation** avec **une seule clim au vert**. Surveillez la première montée de consigne : l'Inverter met plusieurs minutes à réagir. Une fois que le plugin a commandé cette clim, changez sa consigne à la télécommande : le voyant doit passer au rouge au bout de 2 min, sans ordre. Passez ensuite les autres au vert.

Le simulateur (page du plugin) ne gère pas les clims.

## 7. Passer en réel, progressivement

1. Décochez **Mode simulation** (ou le bouton OFF du widget).
2. Mettez d'abord tous les équipements en mode **Inactif** sauf un radiateur, puis ajoutez le ballon, puis la Tesla.
3. Surveillez la limite Hoymiles : elle est réduite pour que l'injection ne dépasse pas le budget de la Tesla (500 / 1000 / 2000 W selon son agressivité, 500 W avant que la charge commence), et **à zéro injection sans Tesla active** ; on allume d'abord un consommateur, puis on libère sa puissance sur la limite. Elle revient au maximum 7600 W dès qu'un soutirage EDF apparaît.
4. En cas de doute, remettez la simulation sur ON : plus aucun ordre n'est envoyé.

## 8. Mettre à jour

Quand une nouvelle version est publiée, relancez la mise à jour du plugin depuis **Plugins → Gestion des plugins**.

### Vérifier la 0.30.3

1. Avec un prêt manuel (voyant rouge, 1 000 W) pendant une chauffe : le ballon n'est plus coupé même si la batterie affiche un peu plus de 1 000 W de décharge.
2. Onglet **Bilan** : la ligne « Prévision étalonnée : N % de Solcast » (ou « N jours appris sur 5 »).
3. La nuit, en période grise, le SOC prévu affiché ne descend plus sous 0 %.

### Vérifier la 0.30.2

1. Sur la case du ballon, passez le voyant en **rouge** et réglez par exemple 1 000 W, ballon froid, pendant l'heure creuse de l'après-midi.
2. Quand le ballon chauffe, la limite de décharge (encadré **Limites**) passe à 1 000 W et un message l'explique (« prêt manuel au ballon : onduleur limité à 1000 W ») ; la batterie délivre, dans cette limite, ce que la maison et le ballon demandent en plus du soleil.
3. Quand le ballon s'arrête (thermostat atteint), la limite repart à 0 W si la période grise ou une garde tient, sinon à sa valeur maximale.

### Vérifier la 0.29.0

1. **Soleil (lever et coucher)** : dans la configuration, choisissez les deux commandes info (facultatif) puis enregistrez.
2. Ouvrez **Voir la journée** : barres par source, ciel aux bonnes heures de lever et de coucher, curseur et bulle, « Autonomie N % » à côté du titre. Les heures déjà relevées aujourd'hui avant la mise à jour affichent « ≈ » dans la bulle.
3. Le lendemain, plus aucun « ≈ » : les nouvelles heures sont mesurées (achat EDF et décharge de la batterie).

### Vérifier la 0.28.2

1. **Habitudes avec clims** : après la prochaine relève (premier cycle après 3 h), la ligne du journal « Habitudes : maison … ; à retirer : … » indique « heures pilotées seulement » pour chaque clim. Une clim que vous allumez à la main le soir ou la nuit est alors comptée dans les habitudes de ces heures.

### Vérifier la 0.28.1

1. **Clics du dialogue** : le journal ne doit pas contenir « Dialogue : verrou de la file impossible ». Si cette ligne apparaît, le plugin ne peut pas écrire dans le dossier temporaire de Jeedom : il fonctionne quand même, sans le verrou qui empêche la perte d'un clic simultané ; vérifiez les droits de ce dossier.
2. **Retour d'une limite** (journal au niveau Debug) : après un ordre de limite (Hoymiles, charge, onduleur), si le retour avait été relevé avant l'ordre, une ligne « Relecture demandée à HH:MM:SS … » apparaît 5 s après l'ordre (au plus une toutes les 30 s), puis « Ordre confirmé » quand le retour relu est conforme. Un équipement de retour sans commande « Rafraîchir » donne un avertissement par jour.
3. **Plan** : hors période grise, le niveau « Batterie à X % au soir » du plan et le « SOC prévu » du journal (texte de la période grise, raison du curseur de charge) sont calculés à la même minute du soir : ils concordent à un point ou deux près. Le plan n'annonce plus « période grise dès 6 h » quand le pilotage ne la déclenche pas.

### Vérifier les versions 0.20 à 0.28

1. **Limites** (encadré en bas à droite du widget) : glissez un curseur ; la valeur part au relâchement (journal « Plafond manuel … réglé à … W depuis le widget ») et le voyant passe au rouge. Un clic sur le voyant rouge le remet au vert (« Plafond manuel … effacé »).
2. **Bilan** : l'onglet **Bilan** (bouton Messages) montre la journée en cours (« en cours ») dès les premiers cycles, puis chaque journée close à minuit. Sans les deux prix du kWh (configuration, Tarification EDF), il écrit « Prix du kWh non renseignés ». La prudence apprise ne s'active qu'à partir de 10 jours complets mesurés.
3. **Ballon** : pendant une chauffe, la barre de la case montre la répartition en direct (vert batterie, jaune solaire, bleu EDF) ; le voyant en haut à gauche est rouge le matin et vert une fois le thermostat atteint ; un clic sur le voyant à droite de la barre passe le prêt de la batterie en manuel (trait rouge à glisser de 0 à 2 000 W), un second clic rend la main au plugin. Les messages « démarrage » et « thermostat atteint » arrivent dans l'onglet Messages.
4. **Schéma** : les kWh du jour s'affichent sous Solaire, Soutirage EDF et Maison, avec une flèche de comparaison avec hier à partir du deuxième jour ; les watts changent dès que la mesure change, sans attendre le cycle du plugin.

### Vérifier la fenêtre de dialogue (0.18.0)

1. Le bouton **Messages** apparaît à droite de « Pilotage actif ». Au premier soleil du matin (au plus tard 9 h), la pastille passe à 1 : le volet montre le **plan du jour**.
2. Le **bilan** du soir arrive 15 minutes après l'heure du soir (calculée chaque jour). Il faut que la commande Réseau soit lue ; sinon il est marqué « mesures incomplètes ».
3. Si la taille du widget est fixée, ouvrez **Messages** puis **Voir la journée** : rien ne doit dépasser du cadre.
4. Les messages Discord d'imprévu partent sur le canal des alertes, hors simulation.

### Vérifier le plan (0.17.0)

1. **Historisez la commande Maison** (sa configuration avancée, case Historiser) si ce n'est pas déjà fait : les habitudes s'apprennent sur son historique.
2. Le lendemain après 3 h (ou au démarrage du démon s'il n'a encore rien appris), le journal (niveau Info) contient « Habitudes apprises sur N jours » ; la commande **Habitudes** du Gestionnaire dit leur état.
3. Sous le schéma du widget, la ligne de résumé apparaît dans les 15 minutes ; **Voir la journée** ouvre les courbes. Sans prévision du lendemain lisible, la deuxième ligne dit « Demain : prévision inconnue » : vérifiez alors les noms des commandes J+1 de l'équipement Solcast.
4. Hors simulation, un équipement que le plugin allume apparaît au-dessus de la maison.

### Vérifier le soleil direct (0.16.0)

En simulation, journal du plugin au niveau **Info** :

1. **Un nuage pendant qu'un radiateur ou le ballon tourne au soleil** : après 60 s de décharge de la batterie, une ligne `[SIMULATION]` le coupe avec la raison « batterie en décharge de … : … passerait par la batterie », suivie de la raison du refus de prêt. Avec une batterie presque pleine et beaucoup de soleil prévu, il reste allumé (« prêt accordé »).
2. **Chauffe EDF du ballon en heure creuse** : une ligne règle l'onduleur à 0 W (« chauffe EDF du ballon »), puis le remet au maximum à la fin de la chauffe.
3. **Jour gris avec une batterie basse** : l'onduleur passe à 0 W (« période grise »). Le texte de décision du widget se termine par « onduleur à 0 W : période grise … ».
4. **Rendement** : avec les compteurs du jour, une ligne « Rendement batterie du JJ/MM » apparaît chaque nuit après minuit (ou un message de niveau Debug si la journée n'est pas mesurable).

### Vérifier l'aperçu « si piloté » (0.13.0)

Après la mise à jour, contrôlez dans cet ordre, le journal du plugin au niveau **Info** :

1. **Interrupteur général rouge** : les cases vertes affichent l'encadré **Si piloté**, et la case Batterie montre ce que deviendraient les limites de charge et de décharge (le texte complet, Hoymiles compris, est dans la commande **Aperçu des limites**). Le journal ne contient que des lignes `[APERÇU]`, aucun ordre.
2. **Interrupteur vert, simulation coupée, un seul voyant rouge** : seule la case rouge a un encadré. Les ordres réels concernent uniquement les équipements verts, et l'encadré des limites de la case Batterie disparaît.
3. **Simulation activée** : toutes les cases affichent l'encadré, et les lignes `[SIMULATION]` ne concernent que les équipements verts.
4. **Tout au vert, simulation coupée** : plus aucun encadré.
