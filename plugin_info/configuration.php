<?php
/* This file is part of Jeedom.
 *
 * Jeedom is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * Jeedom is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with Jeedom. If not, see <http://www.gnu.org/licenses/>.
 */

require_once dirname(__FILE__) . '/../../../core/php/core.inc.php';
include_file('core', 'authentification', 'php');
if (!isConnect()) {
	include_file('desktop', '404', 'php');
	die();
}

/** Ligne "sélecteur de commande". $type : info | action. */
function em_cmd_row($key, $label, $type = 'info', $help = '') {
	echo '<div class="form-group">';
	echo '<label class="col-md-4 control-label">' . $label;
	if ($help !== '') {
		echo ' <sup><i class="fas fa-question-circle tooltips" title="' . $help . '"></i></sup>';
	}
	echo '</label>';
	echo '<div class="col-md-6"><div class="input-group">';
	echo '<input class="configKey form-control roundedLeft" data-l1key="' . $key . '"/>';
	echo '<span class="input-group-btn"><a class="btn btn-default roundedRight emCmdPick" data-type="' . $type . '"><i class="fas fa-list-alt"></i></a></span>';
	echo '</div></div></div>';
}

/** Ligne "valeur simple". */
function em_val_row($key, $label, $default, $help = '', $unit = '') {
	echo '<div class="form-group">';
	echo '<label class="col-md-4 control-label">' . $label;
	if ($help !== '') {
		echo ' <sup><i class="fas fa-question-circle tooltips" title="' . $help . '"></i></sup>';
	}
	echo '</label>';
	echo '<div class="col-md-3"><input class="configKey form-control" data-l1key="' . $key . '" type="number" step="any" placeholder="' . $default . '"/></div>';
	if ($unit !== '') {
		echo '<div class="col-md-1" style="padding-top:7px">' . $unit . '</div>';
	}
	echo '</div>';
}
?>
<form class="form-horizontal">
	<fieldset>

		<legend><i class="fas fa-shield-alt"></i> {{Sécurité et fonctionnement}}</legend>
		<div class="form-group">
			<label class="col-md-4 control-label">{{Mode simulation}}
				<sup><i class="fas fa-question-circle tooltips" title="{{Calcule et journalise toutes les décisions sans envoyer aucun ordre. Actif par défaut à l'installation.}}"></i></sup>
			</label>
			<div class="col-md-3"><input type="checkbox" class="configKey" data-l1key="simulation"/> {{Aucun ordre envoyé}}</div>
		</div>
		<div class="form-group">
			<label class="col-md-4 control-label">{{Cadence de décision}}</label>
			<div class="col-md-3">
				<select class="configKey form-control" data-l1key="cycle">
					<option value="10">{{10 secondes (maximum de réactivité)}}</option>
					<option value="20">{{20 secondes}}</option>
					<option value="30">{{30 secondes}}</option>
					<option value="60">{{60 secondes}}</option>
				</select>
			</div>
		</div>
		<?php em_val_row('stale_age', '{{Âge maximal d\'une mesure}}', '300', '{{Au-delà, la donnée est périmée : aucun pilotage et alerte.}}', 's'); ?>
		<?php em_val_row('stale_age_soc', '{{Âge maximal du SOC batterie}}', '0', '{{0 = pas de contrôle d\'âge (le SOC varie peu). Seule l\'absence de valeur bloque le pilotage.}}', 's'); ?>
		<?php em_val_row('feedback_delay', '{{Délai de confirmation d\'un ordre}}', '90', '{{Un ordre Victron/Ahoy non confirmé par son retour d\'information après ce délai déclenche une alerte.}}', 's'); ?>
		<?php em_val_row('min_pv', '{{Production solaire minimale}}', '300', '{{En dessous, on considère qu\'il n\'y a pas de soleil : les consommateurs alimentés par le solaire sont arrêtés.}}', 'W'); ?>
		<?php em_val_row('imp_off', '{{Soutirage EDF déclenchant le délestage}}', '150', '{{Un soutirage au-delà de cette valeur, pendant 30 secondes, arrête le consommateur le moins prioritaire alimenté par le solaire.}}', 'W'); ?>

		<legend><i class="fas fa-solar-panel"></i> {{Mesures instantanées (puissances)}}</legend>
		<?php em_cmd_row('cmd_grid', '{{Puissance réseau (signée)}}', 'info', '{{Positif = soutirage EDF, négatif = injection.}}'); ?>
		<?php em_cmd_row('cmd_pv', '{{Production PV totale}}'); ?>
		<?php em_cmd_row('cmd_batt', '{{Puissance batterie (signée)}}', 'info', '{{Positif = charge, négatif = décharge.}}'); ?>
		<?php em_cmd_row('cmd_soc', '{{SOC batterie}}'); ?>
		<?php em_cmd_row('cmd_house', '{{Puissance maison}}'); ?>

		<legend><i class="fas fa-calendar-day"></i> {{Compteurs d'énergie du jour (kWh)}}</legend>
		<div class="alert alert-info">{{Compteurs historisés, remis à zéro à minuit (ou cumulés). L'unité Wh, kWh ou MWh est lue sur la commande Jeedom. Ils s'affichent sur le schéma du widget ; un champ vide masque la ligne correspondante.}}</div>
		<?php em_cmd_row('cmd_kwh_pv', '{{kWh du jour produits (solaire)}}', 'info', '{{Compteur de production du jour. Affiché sur le schéma du widget (« prod. jour »).}}'); ?>
		<?php em_cmd_row('cmd_kwh_grid', '{{kWh du jour achetés à EDF}}', 'info', '{{Compteur du jour. Affiché sur le schéma du widget (« achat jour »).}}'); ?>
		<?php em_cmd_row('cmd_kwh_house', '{{kWh du jour consommés (maison)}}', 'info', '{{Compteur du jour. Affiché sur le schéma du widget (« conso jour »).}}'); ?>
		<?php em_cmd_row('cmd_kwh_charge', '{{kWh du jour chargés (batterie)}}', 'info', '{{Affiché sur le schéma et utilisé pour mesurer le rendement de la batterie.}}'); ?>
		<?php em_cmd_row('cmd_kwh_discharge', '{{kWh du jour déchargés (batterie)}}', 'info', '{{Affiché sur le schéma et utilisé pour mesurer le rendement de la batterie.}}'); ?>

		<legend><i class="fas fa-sun"></i> {{Soleil (lever et coucher)}}</legend>
		<div class="alert alert-info">{{Sert au fond de ciel du graphique « Journée prévue » (lever, coucher, soleil sur son arc). Commande info donnant l'heure : 8:41, 8h41, 841 ou 0841 (HHMM), ou un horodatage Unix. Un champ vide, ou une valeur illisible, laisse le ciel uni.}}</div>
		<?php em_cmd_row('cmd_sunrise', '{{Heure du lever du soleil}}', 'info', '{{Heure locale du jour. Le coucher de demain est supposé identique à celui d\'aujourd\'hui.}}'); ?>
		<?php em_cmd_row('cmd_sunset', '{{Heure du coucher du soleil}}', 'info', '{{Heure locale du jour.}}'); ?>

		<legend><i class="fas fa-car-battery"></i> {{Victron MultiPlus-II (ordres, retours et limites)}}</legend>
		<?php em_cmd_row('cmd_charge_limit', '{{Ordre : puissance de charge batterie}}', 'action', '{{Courant de charge maximal DVCC (registre 2705, en A), ou puissance en W selon l\'unité ci-dessous.}}'); ?>
		<?php em_cmd_row('cmd_charge_limit_fb', '{{Retour : puissance de charge batterie}}', 'info', '{{Même unité que l\'ordre.}}'); ?>
		<div class="form-group">
			<label class="col-md-4 control-label">{{Unité de l'ordre et du retour de charge}}</label>
			<div class="col-md-3">
				<select class="configKey form-control" data-l1key="charge_unit">
					<option value="A">{{Ampères (registre DVCC du Victron)}}</option>
					<option value="W">{{Watts}}</option>
				</select>
			</div>
		</div>
		<?php em_val_row('charge_volt', '{{Tension de conversion W ↔ A}}', '52.6', '{{Tension moyenne de la batterie. Sert seulement si l\'unité est en ampères : 3680 W ÷ 52,6 V = 70 A.}}', 'V'); ?>
		<?php em_cmd_row('cmd_inv_limit', '{{Ordre : puissance onduleur}}', 'action', '{{0 à 4000 W, par pas de 50 W.}}'); ?>
		<?php em_cmd_row('cmd_inv_limit_fb', '{{Retour : puissance onduleur}}'); ?>
		<?php em_val_row('charge_max', '{{Charge batterie maximale}}', '3680', '', 'W'); ?>
		<?php em_val_row('charge_medium', '{{Charge batterie « moyenne »}}', '2500', '{{Niveau « moyenne » du curseur de charge du widget (« à fond » = charge maximale).}}', 'W'); ?>
		<?php em_val_row('charge_low', '{{Charge batterie « faible »}}', '1000', '{{Niveau « faible » du curseur de charge du widget. Le plugin ne descend jamais sous le choix du curseur.}}', 'W'); ?>
		<?php em_val_row('inv_max', '{{Puissance onduleur maximale}}', '4000', '', 'W'); ?>

		<legend><i class="fas fa-sun"></i> {{Micro-onduleurs Hoymiles (AhoyDTU)}}</legend>
		<?php em_cmd_row('cmd_hoy_limit', '{{Ordre : limite de puissance (curseur)}}', 'action', '{{Dernier recours : le but est de toujours le laisser au maximum et d\'allumer des consommateurs.}}'); ?>
		<?php em_cmd_row('cmd_hoy_limit_fb', '{{Retour : limite de puissance}}'); ?>
		<?php em_val_row('hoy_max', '{{Puissance maximale}}', '7600', '', 'W'); ?>
		<?php em_val_row('vac_hoy_w', '{{Mode vacances : limite quand la batterie est pleine et le ballon chaud}}', '500', '{{Talon de la maison (400 W) plus une marge rendue à EDF. Une valeur fixe évite de sur-piloter les micro-onduleurs ; descendre à 450 W si l\'injection est trop forte.}}', 'W'); ?>
		<?php em_val_row('hoy_inj_tol', '{{Injection tolérée avant limitation Hoymiles}}', '300', '{{La limitation des micro-onduleurs est le dernier recours : sans Tesla active, elle ne se déclenche qu\'au-dessus de cette injection, après avoir laissé à une batterie qui a de la place le temps de l\'absorber, et jamais tant qu\'une clim peut encore monter (sauf injection critique).}}', 'W'); ?>

		<legend><i class="fas fa-battery-three-quarters"></i> {{Batterie et réserve de nuit}}</legend>
		<?php em_val_row('batt_kwh', '{{Capacité de la batterie}}', '16', '', 'kWh'); ?>
		<div class="form-group">
			<label class="col-md-4 control-label">{{Cible de charge de la batterie}}</label>
			<div class="col-md-3">
				<select class="configKey form-control" data-l1key="batt_target">
					<option value="100">100 %</option>
					<option value="95">95 % ({{garde de la place pour un surplus}})</option>
				</select>
			</div>
		</div>
		<div class="form-group">
			<label class="col-md-4 control-label">{{Priorité de charge}}</label>
			<div class="col-md-3">
				<select class="configKey form-control" data-l1key="tesla_priority">
					<option value="tesla">{{Tesla d'abord}}</option>
					<option value="battery">{{Batterie maison d'abord}}</option>
				</select>
			</div>
		</div>
		<?php em_val_row('soc_min', '{{SOC mini de base}}', '10', '{{Doit tenir jusqu\'au lever du soleil.}}', '%'); ?>
		<?php em_val_row('night_reserve', '{{Réserve de nuit manuelle (SOC à laisser au soir)}}', '50', '{{Utilisée quand le mode Auto du widget est désactivé (jauge du widget). Le ballon ne passe avant la batterie que si le SOC projeté au soir reste au-dessus.}}', '%'); ?>
		<?php em_val_row('night_kwh_default', '{{Consommation de nuit par défaut}}', '6', '{{Utilisée en mode Auto tant que 3 nuits n\'ont pas été mesurées. La consommation de nuit est ensuite apprise (percentile 75 des 14 dernières nuits).}}', 'kWh'); ?>
		<?php em_val_row('night_margin', '{{Marge sur la consommation de nuit}}', '15', '', '%'); ?>
		<?php em_val_row('talon', '{{Talon de la maison}}', '400', '{{Consommation de base, utilisée pour projeter le SOC du soir avec la prévision solaire. C\'est aussi le seuil de l\'heure du « soir » : le moment où un ciel sans nuage ne donnerait plus que ce talon.}}', 'W'); ?>
		<?php em_val_row('batt_eff', '{{Rendement aller-retour de la batterie}}', '85', '{{Utilisé tant que moins de 3 jours ont été mesurés avec les compteurs du jour (section Mesures). La valeur utilisée est dans la commande « Rendement batterie » du Gestionnaire.}}', '%'); ?>
		<div class="form-group">
			<label class="col-md-4 control-label">{{Période grise}}
				<sup><i class="fas fa-question-circle tooltips" title="{{Quand la batterie ne tiendrait pas la nuit de toute façon (SOC prévu au soir sous la réserve de nuit), elle est gardée (onduleur à 0 W) : elle se charge avec le peu de soleil sans se décharger sous le plancher réglé ci-dessous, ce qui lui évite des cycles au fond. Elle est libérée dès que le SOC prévu dépasse la réserve de 5 points.}}"></i></sup>
			</label>
			<div class="col-md-3"><input type="checkbox" class="configKey" data-l1key="grey_hold"/> {{Garder la batterie quand elle ne tiendrait pas la nuit}}</div>
		</div>
		<?php em_val_row('grey_floor', '{{Plancher de la période grise}}', '35', '{{En période grise, au-dessus de ce SOC la batterie sert la maison en heures pleines (elle garde sa charge en heures creuses) ; en dessous, onduleur à 0 W jusqu\'à ce qu\'elle ait regagné 5 points. En vacances, la batterie est gardée sous ce même SOC. 100 = garde totale en période grise, et aucune garde en vacances.}}', '%'); ?>

		<legend><i class="fas fa-leaf"></i> {{Soleil direct, prêt de la batterie et délestage}}</legend>
		<?php em_val_row('start_ratio', '{{Démarrage en soleil direct}}', '100', '{{Part de la puissance d\'un consommateur que le soleil doit couvrir pour le démarrer. À 100 %, rien ne démarre en comptant sur la batterie.}}', '%'); ?>
		<?php em_val_row('batt_draw_off', '{{Décharge de la batterie déclenchant le délestage}}', '300', '{{Au-delà de cette décharge, pendant le délai ci-dessous, un consommateur lancé au soleil est coupé si la batterie ne peut pas le lui prêter (nuit couverte et soleil perdu d\'ici le soir pour la recharger).}}', 'W'); ?>
		<?php em_val_row('batt_draw_hold', '{{Durée de cette décharge avant délestage}}', '60', '', 's'); ?>
		<?php em_val_row('restart_min', '{{Attente avant de redémarrer un consommateur coupé pour décharge}}', '3', '', 'min'); ?>
		<?php em_val_row('lost_margin_kwh', '{{Marge d\'énergie « perdue sinon » pour un prêt}}', '1', '{{La batterie ne prête que si la prévision montre, d\'ici le soir, au moins l\'énergie prêtée plus cette marge de soleil qui serait perdue (batterie pleine).}}', 'kWh'); ?>

		<legend><i class="fas fa-tint"></i> {{Ballon d'eau chaude}}</legend>
		<?php em_val_row('ecs_deadline', '{{Heure limite du ballon}}', '16', '{{Si le ballon n\'a pas atteint la température de son thermostat à cette heure, il est mis sur OFF et une alerte Discord est envoyée.}}', 'h'); ?>
		<?php em_val_row('ecs_loan_min_soc', '{{Ballon : SOC minimal du prêt de la batterie (plancher manuel)}}', '0', '{{Le plugin calcule seul le SOC en dessous duquel la batterie ne complète plus le ballon (selon la prévision Solcast). Cette valeur, si elle est supérieure à 0, relève ce SOC. 0 = calcul automatique seul.}}', '%'); ?>
		<?php em_val_row('ecs_loan_max_w', '{{Ballon : puissance maximale prêtée par la batterie (plafond manuel)}}', '0', '{{Le plugin calcule seul la puissance que la batterie peut prêter au ballon quand le solaire ne suffit plus. Cette valeur, si elle est supérieure à 0, abaisse ce maximum. 0 = calcul automatique seul.}}', 'W'); ?>
		<div class="form-group">
			<label class="col-md-4 control-label">{{Onduleur à 0 W pendant la chauffe EDF du ballon}}
				<sup><i class="fas fa-question-circle tooltips" title="{{Pendant une chauffe du ballon sur EDF, la batterie ne se décharge pas : la chauffe est vraiment achetée au tarif de l\'heure creuse et la batterie garde sa charge pour la soirée. Sauf si la batterie peut prêter (un peu de soleil, et la prévision dit qu\'elle sera rechargée).}}"></i></sup>
			</label>
			<div class="col-md-3"><input type="checkbox" class="configKey" data-l1key="inv_zero_ecs_edf"/> {{Activé}}</div>
		</div>

		<legend><i class="fas fa-snowflake"></i> {{Climatisations}}</legend>
		<?php em_val_row('clim_margin', '{{Marge au-dessus du talon}}', '200', '{{Une clim démarre le matin quand la production dépasse le talon de la maison + cette marge ; elle s\'arrête le soir quand elle repasse dessous.}}', 'W'); ?>
		<?php em_val_row('clim_start_delay', '{{Délai de démarrage du matin}}', '10', '{{Durée sans interruption au-dessus du seuil (talon + marge) avant d\'allumer les clims.}}', 'min'); ?>
		<?php em_val_row('clim_stop_delay', '{{Délai d\'arrêt du soir}}', '30', '{{Durée sans interruption sous le seuil avant de remettre la consigne d\'origine et d\'éteindre : un nuage passe en général plus vite.}}', 'min'); ?>
		<?php em_val_row('clim_step_interval', '{{Délai entre deux pas de consigne}}', '4', '{{Au plus un pas par groupe de clims dans ce délai : l\'Inverter met plusieurs minutes à réagir.}}', 'min'); ?>
		<?php em_val_row('clim_step', '{{Pas de consigne}}', '0.5', '{{Écart de consigne appliqué à chaque pas, en montant comme en baissant.}}', '°C'); ?>
		<?php em_val_row('clim_cruise_min', '{{Durée de régime stable d\'une clim}}', '5', '{{Une clim est « en régime » quand sa puissance est stable depuis cette durée et qu\'aucun pas de consigne n\'a été envoyé pendant ce temps. Les clims de priorité plus basse attendent ce régime.}}', 'min'); ?>
		<?php em_val_row('clim_cruise_w', '{{Puissance de régime d\'une clim}}', '100', '{{En dessous de cette puissance, une clim est considérée comme ne consommant rien (compresseur arrêté) et ne retient pas les suivantes.}}', 'W'); ?>
		<?php em_val_row('clim_up_w', '{{Surplus perdu pour monter d\'un pas}}', '200', '{{Injection + surplus masqué par la limite Hoymiles à partir duquel la consigne monte d\'un pas.}}', 'W'); ?>
		<?php em_val_row('clim_rest_import', '{{Soutirage EDF ramenant la clim au repos}}', '1000', '{{Au-delà de ce soutirage, la clim la moins prioritaire revient directement à sa consigne de repos sans attendre le pas suivant.}}', 'W'); ?>

		<legend><i class="fas fa-thermometer-half"></i> {{Températures et saison}}</legend>
		<?php em_cmd_row('cmd_temp_ext_front', '{{Température extérieure devant (nord/nord-ouest)}}'); ?>
		<?php em_cmd_row('cmd_temp_ext_back', '{{Température extérieure derrière (sud/sud-est)}}'); ?>
		<?php em_val_row('season_heat_below', '{{Chauffage sous (moyenne 24 h)}}', '15', '', '°C'); ?>
		<?php em_val_row('season_cool_above', '{{Refroidissement au-dessus (moyenne 24 h)}}', '24', '', '°C'); ?>

		<legend><i class="fas fa-euro-sign"></i> {{Tarification EDF}}</legend>
		<div class="form-group">
			<label class="col-md-4 control-label">{{Plages d'heures creuses}}
				<sup><i class="fas fa-question-circle tooltips" title="{{Ajoutez une plage par période d'heures creuses. Le reste du temps est en heures pleines.}}"></i></sup>
			</label>
			<div class="col-md-6">
				<div id="emSlots"></div>
				<a class="btn btn-default btn-sm" id="emAddSlot"><i class="fas fa-plus-circle"></i> {{Ajouter une plage}}</a>
				<input type="hidden" class="configKey" data-l1key="hc_slots"/>
			</div>
		</div>

		<?php em_val_row('price_hc', '{{Prix du kWh heures creuses}}', '', '{{Sert au bilan (onglet Bilan du widget) : le coût de chaque jour est figé au prix du jour. Les deux prix sont nécessaires pour avoir les euros ; sans eux, le bilan donne seulement les kWh.}}', '€'); ?>
		<?php em_val_row('price_hp', '{{Prix du kWh heures pleines}}', '', '{{Voir le prix des heures creuses : les deux sont nécessaires pour calculer la facture du bilan.}}', '€'); ?>

		<legend><i class="fas fa-cloud-sun"></i> {{Prévisions et habitudes}}</legend>
		<div class="form-group">
			<label class="col-md-4 control-label">{{Équipement Solcast}}
				<sup><i class="fas fa-question-circle tooltips" title="{{ID de l'équipement du plugin Solcast. Sa prévision heure par heure décide si le ballon attend le soleil ou chauffe sur EDF en heure creuse de l'après-midi. Prioritaire sur la commande ci-dessous.}}"></i></sup>
			</label>
			<div class="col-md-3"><div class="input-group">
				<input class="configKey form-control roundedLeft" data-l1key="solcast_eqlogic" placeholder="3180"/>
				<span class="input-group-btn"><a class="btn btn-default roundedRight" id="emEqPick"><i class="fas fa-list-alt"></i></a></span>
			</div></div>
		</div>
		<?php em_cmd_row('cmd_forecast_kwh', '{{Autre source : prévision PV restante aujourd\'hui (kWh)}}', 'info', '{{Utilisée seulement sans équipement Solcast. Une commande donnant la production restante du jour (kWh) suffit, sans prévision horaire.}}'); ?>
		<?php em_val_row('habits_weeks', '{{Semaines d\'habitudes}}', '5', '{{Nombre de semaines d\'historique de la commande Maison utilisées pour apprendre la consommation habituelle, heure par heure et jour par jour (3 à 8). La commande Maison doit être historisée. État dans la commande « Habitudes » du Gestionnaire.}}', ''); ?>

		<legend><i class="fas fa-comments"></i> {{Fenêtre de dialogue et imprévus}}</legend>
		<?php em_val_row('imp_cons_kwh', '{{Consommation anormale : écart minimal}}', '1', '{{Imprévu quand la maison (hors équipements pilotés) consomme, sur les 2 dernières heures, plus que d\'habitude de cet écart ET du pourcentage ci-dessous. Il faut des habitudes apprises.}}', 'kWh'); ?>
		<?php em_val_row('imp_cons_pct', '{{Consommation anormale : écart minimal en % de l\'habitude}}', '50', '', '%'); ?>
		<?php em_val_row('imp_sun_pct', '{{Soleil très en dessous de la prévision}}', '60', '{{Imprévu quand le soleil mesuré depuis le matin est sous ce pourcentage de la prévision et que la réserve de nuit ou la chauffe du ballon au soleil ne tiennent plus.}}', '%'); ?>
		<?php em_val_row('quiet_from', '{{Pas de message Discord d\'imprévu à partir de}}', '22', '{{Un imprévu survenu pendant le silence attend la fin du silence. Au plus un message par sujet et par jour, trois par jour. Les alertes techniques ne sont pas concernées.}}', 'h'); ?>
		<?php em_val_row('quiet_to', '{{... jusqu\'à}}', '7', '', 'h'); ?>
		<?php em_val_row('ecs_skip_min', '{{Question « sauter la chauffe EDF du ballon » : eau au moins à}}', '45', '{{Avant l\'heure creuse de l\'après-midi, si l\'eau est entre cette température et le minimum du ballon et que demain le soleil suffira à le chauffer, le plugin demande s\'il peut sauter la chauffe EDF. Sans réponse, il chauffe comme d\'habitude.}}', '°C'); ?>
		<?php em_val_row('learn_count', '{{Réponses identiques avant de proposer une règle}}', '3', '{{Après ce nombre de OUI (ou de NON) de suite à la même question, le plugin propose d\'en faire une règle : la proposition s\'applique alors sans demander (ou n\'est plus posée).}}', ''); ?>
		<?php em_val_row('tesla_tip_kwh', '{{Conseil « bon jour pour charger la Tesla »}}', '8', '{{Après le bilan du soir, si un équipement Tesla existe et que le plan prévoit demain au moins cette énergie solaire perdue, le plugin conseille de charger la voiture et dit à quelles heures.}}', 'kWh'); ?>
		<div class="form-group">
			<label class="col-md-4 control-label">{{Règles apprises}}
				<sup><i class="fas fa-question-circle tooltips" title="{{Une règle naît quand tu acceptes de la créer après plusieurs réponses identiques. « Oublier » la retire : le plugin repose la question la prochaine fois (pris en compte au cycle suivant).}}"></i></sup>
			</label>
			<div class="col-md-8" id="emRules">
				<?php
				$emRules = class_exists('energyManager') ? energyManagerDialog::rulesList(energyManagerDialog::load(cache::byKey('energyManager::dialog')->getValue(''))) : array();
				if (count($emRules) === 0) {
					echo '<p class="form-control-static" style="opacity:0.7">{{Aucune règle apprise pour l\'instant.}}</p>';
				}
				foreach ($emRules as $emR) {
					echo '<div class="emRule" style="display:flex;gap:8px;align-items:center;margin-bottom:6px">'
						. '<span><b>' . htmlspecialchars(ucfirst($emR['label']), ENT_QUOTES, 'UTF-8') . '</b> : '
						. ($emR['rule'] === 'apply' ? '{{je le fais sans demander}}' : '{{je ne le propose plus}}')
						. ($emR['since'] > 0 ? ' ({{depuis le}} ' . date('d/m/Y', $emR['since']) . ')' : '') . '</span>'
						. '<a class="btn btn-default btn-xs emForget" data-sit="' . htmlspecialchars($emR['sit'], ENT_QUOTES, 'UTF-8') . '"><i class="fas fa-eraser"></i> {{Oublier}}</a></div>';
				}
				?>
			</div>
		</div>

		<legend><i class="fab fa-discord"></i> {{Alertes Discord}}</legend>
		<?php em_cmd_row('discord_webhook', '{{Alertes Discord : commande de message ou webhook}}', 'action', '{{Une commande de message Jeedom (plugin Discord, bouton liste) ou une URL https://discord.com/api/webhooks/... Les alertes y sont envoyées avec leur heure.}}'); ?>
		<div class="form-group">
			<label class="col-md-4 control-label">{{Votre identifiant Discord (mention)}}
				<sup><i class="fas fa-question-circle tooltips" title="{{Les alertes critiques vous mentionnent. Saisissez l'identifiant seul ou la forme <@identifiant>.}}"></i></sup>
			</label>
			<div class="col-md-4"><input class="configKey form-control" data-l1key="discord_user_id" placeholder="<@123456789012345678>"/></div>
		</div>
		<?php em_cmd_row('cmd_ask', '{{Commande de message avec "ask" (plugin Discord)}}', 'action', '{{Utilisée pour demander s\'il faut compléter le ballon avec EDF.}}'); ?>
		<?php em_val_row('alert_repeat', '{{Répétition des alertes}}', '300', '{{Une alerte est renvoyée en boucle tant que le problème persiste.}}', 's'); ?>
		<?php em_val_row('alert_rearm', '{{Délai de réarmement d\'une alerte}}', '120', '{{Une alerte disparue n\'est réarmée qu\'après ce délai sans réapparaître (antirebond).}}', 's'); ?>
		<?php em_val_row('inj_critical', '{{Injection critique}}', '500', '', 'W'); ?>
		<?php em_val_row('inj_legal', '{{Injection maximale légale}}', '3000', '', 'W'); ?>

		<legend><i class="fas fa-clipboard-list"></i> {{Audit et journal}}</legend>
		<div class="alert alert-info">{{Le journal détaillé garde, à chaque cycle, tout ce que le plugin a lu et décidé (sans moyenne), 7 jours sur ce serveur (dossier data/journal du plugin). Il peut être envoyé chaque nuit dans un dépôt GitHub privé, pour étudier et améliorer le pilotage. Le jeton GitHub et l'URL du webhook Discord ne sont jamais envoyés ; tout le reste l'est, en clair : le dépôt doit être privé (un dépôt public est refusé).}}</div>
		<div class="form-group">
			<label class="col-md-4 control-label">{{Journal détaillé}}
				<sup><i class="fas fa-question-circle tooltips" title="{{Une ligne par cycle : mesures, état de chaque équipement, décision et raisonnement du moteur, ordres et leur sort, valeurs des commandes liées. Environ 30 Mo par jour en clair, environ 1 Mo une fois compressé.}}"></i></sup>
			</label>
			<div class="col-md-3"><input type="checkbox" class="configKey" data-l1key="journal_on"/> {{Activé}}</div>
		</div>
		<div class="form-group">
			<label class="col-md-4 control-label">{{Commandes à ajouter au journal}}
				<sup><i class="fas fa-question-circle tooltips" title="{{Commandes info enregistrées à chaque cycle sans servir au pilotage : état et mode du Victron, index du compteur en heures creuses et pleines, consommation d'un appareil… Une par ligne, sous la forme #[Objet][Équipement][Commande]#.}}"></i></sup>
			</label>
			<div class="col-md-6"><textarea class="configKey form-control" data-l1key="journal_cmds" rows="4" placeholder="#[Objet][Équipement][Commande]#"></textarea></div>
		</div>
		<div class="form-group">
			<label class="col-md-4 control-label">{{Envoi quotidien vers GitHub}}
				<sup><i class="fas fa-question-circle tooltips" title="{{Chaque nuit à 00 h 05, la journée de la veille (journal, état de l'installation, journal Jeedom du plugin). En cas d'échec, nouvel essai toutes les heures et rattrapage des jours manqués.}}"></i></sup>
			</label>
			<div class="col-md-3"><input type="checkbox" class="configKey" data-l1key="github_on"/> {{Activé}}</div>
		</div>
		<div class="form-group">
			<label class="col-md-4 control-label">{{Dépôt GitHub (privé)}}
				<sup><i class="fas fa-question-circle tooltips" title="{{propriétaire/dépôt, ou l'adresse du dépôt copiée depuis le navigateur.}}"></i></sup>
			</label>
			<div class="col-md-4"><input class="configKey form-control" data-l1key="github_repo" placeholder="proprietaire/depot"/></div>
		</div>
		<div class="form-group">
			<label class="col-md-4 control-label">{{Jeton GitHub}}
				<sup><i class="fas fa-question-circle tooltips" title="{{Jeton « fine-grained » limité à ce seul dépôt, avec le droit Contents : Read and write (GitHub → Settings → Developer settings → Personal access tokens → Fine-grained tokens).}}"></i></sup>
			</label>
			<div class="col-md-4"><input type="password" class="configKey form-control" data-l1key="github_token" autocomplete="new-password"/></div>
		</div>
		<div class="form-group">
			<label class="col-md-4 control-label">{{Envoi}}</label>
			<div class="col-md-8">
				<a class="btn btn-default btn-sm" id="emSendNow"><i class="fas fa-cloud-upload-alt"></i> {{Envoyer maintenant}}</a>
				<span id="emSendNowResult" style="margin-left:8px"></span>
				<p class="form-control-static" style="opacity:0.8">
					<?php
					$emLastOk = (string) config::byKey('github_last_ok', 'energyManager', '');
					$emLastDay = (string) config::byKey('github_last_day', 'energyManager', '');
					$emLastErr = (string) config::byKey('github_last_err', 'energyManager', '');
					echo ($emLastOk !== '')
						? '{{Dernier envoi réussi :}} ' . htmlspecialchars($emLastOk, ENT_QUOTES, 'UTF-8') . ($emLastDay !== '' ? ' ({{dernière journée envoyée :}} ' . htmlspecialchars($emLastDay, ENT_QUOTES, 'UTF-8') . ')' : '')
						: '{{Aucun envoi pour l\'instant.}}';
					if ($emLastErr !== '') {
						echo '<br/><span style="color:#d9534f">{{Dernière erreur :}} ' . htmlspecialchars($emLastErr, ENT_QUOTES, 'UTF-8') . '</span>';
					}
					?>
				</p>
				<p class="help-block">{{« Envoyer maintenant » envoie le journal du jour en cours avec l'état de l'installation, sans attendre la nuit (sauvegarde d'abord la configuration). Il sert aussi de test.}}</p>
			</div>
		</div>

		<legend><i class="fas fa-hourglass-half"></i> {{Réservés (pas encore utilisés par le plugin)}}</legend>
		<div class="alert alert-warning">{{Ces champs sont enregistrés mais aucune règle ne les lit encore.}}</div>
		<?php em_cmd_row('cmd_soc_min', '{{Ordre : SOC mini}}', 'action', '{{5 à 100 %.}}'); ?>
		<?php em_cmd_row('cmd_soc_min_fb', '{{Retour : SOC mini}}'); ?>
		<?php em_cmd_row('cmd_presence_parents', '{{Présence des parents (1 ou 0)}}'); ?>

	</fieldset>
</form>

<script>
	$('.emCmdPick').off('click').on('click', function () {
		var input = $(this).closest('.input-group').find('input');
		jeedom.cmd.getSelectModal({cmd: {type: $(this).data('type')}}, function (result) {
			input.value(result.human);
		});
	});
	$('#emEqPick').off('click').on('click', function () {
		var input = $(this).closest('.input-group').find('input');
		jeedom.eqLogic.getSelectModal({}, function (result) {
			input.value(result.id);
		});
	});
</script>

<script>
(function () {
	var $store = $('.configKey[data-l1key=hc_slots]');
	var $box = $('#emSlots');

	function norm(v) { // "22:00", "22h00" ou "2200" -> "22h00"
		var m = ('0000' + String(v).replace(/\D/g, '')).slice(-4);
		return m.slice(0, 2) + 'h' + m.slice(2);
	}
	function sync() {
		// Format texte "01:00-07:00;14:00-16:00" (Jeedom décode automatiquement toute valeur qui ressemble à du JSON)
		var list = [];
		$box.find('.emSlot').each(function () {
			list.push(norm($(this).find('.emS').val()).replace('h', ':') + '-' + norm($(this).find('.emE').val()).replace('h', ':'));
		});
		$store.val(list.join(';')).trigger('change');
	}
	function picker($input) {
		$input.clockTimePicker({
			alwaysSelectHoursFirst: true, autosize: false, separator: 'h', precision: 5,
			minimum: '00h00', maximum: '23h59',
			colors: { buttonTextColor: '#0797FF', clockFaceColor: '#EEEEEE', clockInnerCircleTextColor: '#888888',
				clockInnerCircleUnselectableTextColor: '#CCCCCC', clockOuterCircleTextColor: '#000000',
				clockOuterCircleUnselectableTextColor: '#CCCCCC', hoverCircleColor: '#DDDDDD', popupBackgroundColor: '#FFFFFF',
				popupHeaderBackgroundColor: '#0797FF', popupHeaderTextColor: '#FFFFFF', selectorColor: '#0797FF', selectorNumberColor: '#FFFFFF' },
			onChange: function () { sync(); }
		});
	}
	function addRow(s, e) {
		var $r = $('<div class="emSlot" style="display:flex;gap:8px;align-items:center;margin-bottom:6px">' +
			'<span>{{De}}</span><input type="text" class="emS form-control" style="width:90px;text-align:center;font-weight:bold">' +
			'<span>{{à}}</span><input type="text" class="emE form-control" style="width:90px;text-align:center;font-weight:bold">' +
			'<a class="btn btn-danger btn-xs emDel"><i class="fas fa-trash"></i></a></div>');
		$r.find('.emS').val(norm(s));
		$r.find('.emE').val(norm(e));
		$box.append($r);
		picker($r.find('.emS'));
		picker($r.find('.emE'));
	}
	function load(v) {
		var list = [], re = /(\d{1,2})[:h](\d{2})\s*-\s*(\d{1,2})[:h](\d{2})/g, m;
		while ((m = re.exec(String(v || ''))) !== null) { list.push({ s: m[1] + ':' + m[2], e: m[3] + ':' + m[4] }); }
		$box.empty();
		list.forEach(function (sl) { addRow(sl.s, sl.e); });
	}
	$('#emAddSlot').off('click').on('click', function () { addRow('00:00', '06:00'); sync(); });
	$box.off('click', '.emDel').on('click', '.emDel', function () { $(this).closest('.emSlot').remove(); sync(); });
	$box.off('change', '.emS, .emE').on('change', '.emS, .emE', function () { $(this).val(norm($(this).val())); sync(); });

	$.getScript('plugins/energyManager/3rdparty/jquery-clock-timepicker.min.js', function () {
		var tries = 0;
		var t = setInterval(function () { // attend que Jeedom ait rempli les champs de configuration
			tries++;
			var v = $store.val();
			if (v || tries > 50) { clearInterval(t); load(v || ''); }
		}, 200);
	});
})();

// règles apprises : « Oublier » (appliqué par le démon au cycle suivant)
$('#emSendNow').off('click').on('click', function () {
	var $btn = $(this);
	var $out = $('#emSendNowResult');
	if ($btn.hasClass('disabled')) { return; }
	$btn.addClass('disabled');
	$out.css('color', '').text('{{Envoi en cours…}}');
	$.ajax({ type: 'POST', url: 'plugins/energyManager/core/ajax/energyManager.ajax.php', data: { action: 'journal_send_now' }, dataType: 'json', timeout: 330000,
		success: function (d) {
			var r = (d && d.state === 'ok' && d.result) ? d.result : { ok: false, text: String((d && d.result) || '{{Erreur}}') };
			$out.css('color', r.ok ? '#5cb85c' : '#d9534f').text(String(r.text));
		},
		error: function () { $out.css('color', '#d9534f').text('{{Pas de réponse de Jeedom.}}'); },
		complete: function () { $btn.removeClass('disabled'); } });
});
$('#emRules').off('click', '.emForget').on('click', '.emForget', function () {
	var $row = $(this).closest('.emRule');
	$.ajax({ type: 'POST', url: 'plugins/energyManager/core/ajax/energyManager.ajax.php', data: { action: 'forget_rule', sit: $(this).attr('data-sit') }, dataType: 'json',
		success: function (d) {
			if (d.state !== 'ok') { $row.append('<span style="color:#d9534f">' + String(d.result || '{{Erreur}}') + '</span>'); return; }
			$row.html('<span style="opacity:0.7">{{Règle oubliée : je reposerai la question.}}</span>');
		} });
});
</script>
