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

require_once __DIR__ . '/energyManagerClim.class.php';

/**
 * Moteur de décision d'Energy Manager.
 *
 * Classe PURE : aucune dépendance à Jeedom, aucune entrée/sortie.
 * Elle reçoit une photo de l'installation (mesures, configuration, équipements,
 * mémoire du cycle précédent) et renvoie des décisions (actions, alertes, infos,
 * nouvelle mémoire). C'est ce qui permet le mode simulation et les tests.
 *
 * Conventions de signe :
 *   grid  > 0 : soutirage EDF      grid < 0 : injection vers EDF
 *   batt  > 0 : charge batterie    batt < 0 : décharge batterie
 */
class energyManagerEngine {

	const DEFAULTS = array(
		'soc_min'           => 10,    // % - plancher batterie
		'vac_hoy_w'         => 500,   // W - mode vacances : limite des micro-onduleurs quand la batterie est pleine et le ballon chaud (talon + marge rendue à EDF)
		'batt_target'       => 100,   // % - 95 ou 100 (95 = on garde de la place pour encaisser un surplus)
		'charge_max'        => 3680,  // W - limite de charge batterie du Victron
		'inv_max'           => 4000,  // W - limite onduleur du Victron
		'hoy_max'           => 7600,  // W - limite maximale des micro-onduleurs
		'hoy_step_up'       => 200,   // W - pas de remontée de la limite Hoymiles
		'hoy_min_delta'     => 50,    // W - écart minimal pour écrire la limite Hoymiles (flash)
		'hoy_inj_tol'       => 300,   // W - injection tolérée avant de limiter Hoymiles (dernier recours) quand la Tesla n'a pas de budget
		'hoy_write_interval'=> 60,    // s - délai mini entre 2 écritures Hoymiles (hors injection critique)
		'hoy_batt_wait'     => 240,   // s - injection durable alors que la batterie a de la place : temps laissé à sa charge pour démarrer avant de limiter
		'hoy_batt_sat'      => 120,   // s - même situation, batterie déjà à sa puissance de charge maximale
		'hoy_batt_retry'    => 1800,  // s - la batterie n'a rien pris malgré l'attente : délai avant de relâcher de nouveau la limite pour elle
		'desync_w'          => 150,   // W - solaire + réseau - batterie sous l'opposé de cette valeur : la mesure solaire est en retard, la production est estimée
		'pot_window'        => 45,    // s - âge maximal des deux relevés précédents qui confirment un surplus avant un démarrage
		'inj_critical'      => 500,   // W - injection considérée critique
		'inj_legal'         => 3000,  // W - maximum légal (jamais atteint si tout va bien)
		'inj_critical_hold' => 20,    // s - durée d'injection critique avant alerte
		'imp_off'           => 150,   // W - soutirage au-delà duquel on délestre
		'imp_hold'          => 30,    // s - durée de soutirage avant délestage
		'start_ratio'       => 1.0,   // part de la puissance théorique que le soleil doit couvrir pour démarrer (soleil direct : 100 %)
		'batt_draw_off'     => 300,   // W - décharge de la batterie au-delà de laquelle un consommateur solaire est délesté (sans prêt)
		'batt_draw_hold'    => 60,    // s - durée de cette décharge avant délestage
		'inv_zero_ecs_edf'  => 1,     // onduleur à 0 W pendant une chauffe EDF du ballon (sauf prêt possible) : 1 = activé
		'grey_hold'         => 1,     // période grise : batterie gardée (onduleur à 0 W) quand elle ne tiendrait pas la nuit : 1 = activé
		'grey_floor'        => 100,   // % - période grise : au-dessus de ce SOC, la batterie sert la maison en heures pleines (100 = garde totale ; en vacances, plancher de garde)
		'grey_floor_hyst'   => 5,     // points de SOC à regagner au-dessus du plancher avant de servir de nouveau la maison
		'grey_margin'       => 5,     // points de SOC au-dessus de la réserve de nuit pour sortir de la période grise
		'grey_eval'         => 900,   // s - période grise réévaluée au plus toutes les 15 min
		'grey_min_change'   => 3600,  // s - au plus un changement d'état de la période grise par heure
		'grey_morning'      => 360,   // minute du jour (6 h) : entrée en période grise possible de cette heure jusqu'au soir seulement
		'restart_min'       => 180,   // s - après une coupure pour décharge, attente minimale avant de redémarrer le même consommateur
		'settle'            => 30,    // s - attente après un démarrage avant le suivant
		'min_pv'            => 300,   // W - en dessous, on considère qu'il n'y a pas de soleil
		'tesla_margin'      => 300,   // W - marge laissée à teslasmartcharge en mode solaire
		'tesla_priority'    => 'tesla', // 'tesla' ou 'battery'
		'battery_threshold' => 80,    // % - en priorité Batterie : la batterie passe d'abord jusqu'à ce SOC, puis la Tesla (curseur du widget)
		'tesla_room_margin' => 500,   // W - la Tesla peut encore absorber si sa puissance est inférieure de plus que cette marge à son maximum
		'tesla_grace'       => 60,   // s - délai laissé à la Tesla (confirmation 60 s + API) avant d'agir sans elle
		'tesla_min_w'       => 460,   // W - plus petite charge de teslasmartcharge (2 A x 230 V) ; la plage va jusqu'à 32 A (~7 kW)
		'tesla_patience'    => 300,   // s - injection critique durable malgré une Tesla en solaire : on la considère bloquée (API, réveil...)
		'tesla_trigger_w'   => 500,   // W - puissance libérée pour DÉCLENCHER la charge de la Tesla (quelle que soit l'agressivité)
		'tesla_jump'        => 800,   // W - hausse brutale de la charge Tesla (réglage manuel) : la limite Hoymiles passe au maximum
		'inv_release_delay' => 30,    // s - la Tesla doit être à l'arrêt depuis ce délai avant de rendre l'onduleur à sa valeur maximale
		'hoy_band'          => 0,     // W - tolérance au-delà du budget d'injection de la Tesla avant de réduire (aucune : jamais plus que l'agressivité)
		'hoy_step_interval' => 30,    // s - délai mini entre deux paliers de libération de la limite Hoymiles
		'hoy_critical_interval' => 15, // s - délai mini entre 2 réductions critiques (le temps que Hoymiles applique)
		'tesla_hold_max'    => 1500,  // W - au-delà de cette injection, on n'attend plus la Tesla
		'ecs_pv_ok'         => 500,   // W - (réservé)
		'night_reserve'     => 50,    // % - SOC à garder pour la nuit (jauge du widget)
		'ecs_deadline'      => 960,   // minute du jour (16 h) : le ballon doit avoir atteint son thermostat
		'ecs_liters'        => 200,   // L - pour estimer l'énergie à chauffer
		'ecs_nominal'       => 60,    // °C - température visée pour cette estimation
		'evening'           => 1140,  // minute du jour : le soir, quand un ciel clair passe sous le talon (calculée par energyManagerSolar ; 19 h sans position)
		'talon'             => 400,   // W - consommation de base de la maison
		'batt_kwh'          => 16,    // kWh - capacité de la batterie
		'lost_margin_kwh'   => 1.0,   // kWh - marge de soleil « perdu sinon » exigée en plus du prêt (règle du prêt)
		'ecs_loan_max_w'    => 0,     // W - plafond manuel du prêt de la batterie au ballon (0 = calcul automatique seul)
		'ecs_loan_min_soc'  => 0,     // % - plancher manuel de SOC pour ce prêt (0 = calcul automatique seul)
		'batt_eff'          => 0.85,  // rendement aller-retour de la batterie (0-1) : réglage, ou médiane mesurée (energyManager::engineConfig)
		'charge_low'        => 1000,  // W - curseur de charge « faible »
		'charge_medium'     => 2500,  // W - curseur de charge « moyenne » (« à fond » = charge_max)
		'charge_choice'     => 'high', // choix de l'utilisateur : low, medium ou high (jamais de niveau inférieur appliqué)
		'charge_margin'     => 5,     // points de SOC ajoutés à la réserve de nuit pour choisir le niveau
		'charge_down_delay' => 1800,  // s - durée pendant laquelle un niveau inférieur doit suffire avant de redescendre
		'clim_margin'       => 200,   // W - production au-dessus du talon pour la journée des clims (seuil = talon + marge)
		'clim_start_delay'  => 600,   // s - production au-dessus du seuil depuis ce délai : allumage du matin
		'clim_stop_delay'   => 1800,  // s - production sous le seuil depuis ce délai : arrêt du soir
		'clim_step_interval'=> 240,   // s - délai mini entre deux pas de consigne d'un même groupe
		'clim_step'         => 0.5,   // °C - pas de consigne
		'clim_up_w'         => 200,   // W - surplus perdu (injection + écrêté) qui fait monter la consigne d'un pas
		'clim_cruise_w'     => 100,   // W - puissance d'un groupe de clims au-dessus de laquelle on attend son régime stable avant la priorité suivante
		'clim_cruise_s'     => 300,   // s - durée de puissance stable (et depuis le dernier pas) pour dire qu'une clim est en régime
		'clim_rest_import'  => 1000,  // W - soutirage au-delà duquel la clim revient directement à sa consigne de repos
	);

	/**
	 * @param array $s photo de l'installation :
	 *   now (timestamp), minute (minute du jour 0-1439), grid, pv, soc, batt, house,
	 *   stale (liste de clés de mesures périmées), cfg (surcharges de DEFAULTS),
	 *   hoy_limit (limite actuelle), charge_limit (limite actuelle),
	 *   hc (bool, heure creuse en cours), equips (liste), mem (mémoire précédente),
	 *   season ('heat'|'cool'|'off', saison des clims), clim_group_modes (groupe => modes lus de tous ses splits)
	 * @return array actions, alerts, info, mem
	 */
	/**
	 * Retour de sécurité (donnée périmée, absente ou incohérente) : l'onduleur gardé à 0 W (Tesla, chauffe EDF, période grise,
	 * garde de nuit) est remis à son maximum, la garde n'ayant de sens qu'avec des mesures fraîches (spec mini IA § 5.1-6).
	 * Les autres limites ne bougent pas : sans mesure du réseau, relever le Hoymiles pourrait faire injecter.
	 */
	private static function safeInverter(array $out, array $s, array $cfg) {
		$cur = (isset($s['inv_limit']) && is_numeric($s['inv_limit'])) ? (float) $s['inv_limit'] : (float) $cfg['inv_max'];
		if ($cur < (float) $cfg['inv_max'] - 5) {
			$out['actions'][] = array('type' => 'inv_limit', 'value' => round((float) $cfg['inv_max']),
				'reason' => 'état sûr (' . $out['info']['decision'] . ') : onduleur remis à sa valeur maximale');
		}
		$out['mem']['inv_hold'] = '';
		return $out;
	}

	public static function decide(array $s) {
		$out = self::decideRaw($s);
		$caps = (isset($s['caps']) && is_array($s['caps'])) ? $s['caps'] : array();
		$out['actions'] = self::applyCaps($out['actions'], $caps, $s);
		return $out;
	}

	/**
	 * Plafonds manuels des limites (curseurs du widget) : un ordre au-dessus du plafond y est ramené, un ordre qui ne
	 * changerait rien (limite déjà à 5 W près) est retiré, et une limite au-dessus de son plafond y est ramenée.
	 * 0 W est un plafond valable (décharge ou charge bloquée). Le maximum configuré, lui, ne change pas.
	 * @param array $_caps hoy, charge, inv => W ou null (pas de plafond)
	 * @param array $_s état : hoy_limit, charge_limit, inv_limit (limites actuelles)
	 */
	public static function applyCaps(array $_actions, array $_caps, array $_s) {
		$map = array('hoymiles' => array('hoy', 'hoy_limit'), 'charge_limit' => array('charge', 'charge_limit'), 'inv_limit' => array('inv', 'inv_limit'));
		$seen = array();
		$out = array();
		foreach ($_actions as $a) {
			$t = isset($a['type']) ? $a['type'] : '';
			if (!isset($map[$t]) || !isset($_caps[$map[$t][0]]) || !is_numeric($_caps[$map[$t][0]])) {
				$out[] = $a;
				continue;
			}
			$seen[$t] = true;
			$cap = (float) $_caps[$map[$t][0]];
			if ((float) $a['value'] > $cap) {
				$a['value'] = round($cap);
				$a['reason'] = (isset($a['reason']) ? $a['reason'] : '') . ' (plafond manuel ' . round($cap) . ' W)';
			}
			$cur = (isset($_s[$map[$t][1]]) && is_numeric($_s[$map[$t][1]])) ? (float) $_s[$map[$t][1]] : null;
			if ($cur !== null && abs($cur - (float) $a['value']) < 5) {
				continue;
			}
			$out[] = $a;
		}
		foreach ($map as $t => $m) {
			if (isset($seen[$t]) || !isset($_caps[$m[0]]) || !is_numeric($_caps[$m[0]])) {
				continue;
			}
			$cur = (isset($_s[$m[1]]) && is_numeric($_s[$m[1]])) ? (float) $_s[$m[1]] : null;
			if ($cur !== null && $cur > (float) $_caps[$m[0]] + 5) {
				$out[] = array('type' => $t, 'value' => round((float) $_caps[$m[0]]), 'reason' => 'plafond manuel ' . round((float) $_caps[$m[0]]) . ' W');
			}
		}
		return $out;
	}

	private static function decideRaw(array $s) {
		// question « sauter la chauffe EDF du ballon cet après-midi » répondue OUI (ou règle apprise) : l'heure creuse de l'après-midi ne sert pas aujourd'hui
		if (!empty($s['ecs_skip_edf'])) {
			$s['hc_afternoon'] = false;
		}
		// Surcharges de configuration : une valeur vide, nulle ou non numérique là où le défaut est numérique est ignorée (valeur Jeedom non saisie)
		$cfgIn = (isset($s['cfg']) && is_array($s['cfg'])) ? $s['cfg'] : array();
		foreach ($cfgIn as $k => $v) {
			if ($v === null || $v === '' || (array_key_exists($k, self::DEFAULTS) && is_numeric(self::DEFAULTS[$k]) && !is_numeric($v))) {
				unset($cfgIn[$k]);
			}
		}
		$cfg = array_merge(self::DEFAULTS, $cfgIn);
		// Mode vacances : le plugin ne pilote que le ballon (les autres équipements sont au rouge). La batterie vise 100 %, aucune prévision ne commande.
		$vac = !empty($s['vacation']);
		if ($vac) {
			$s['instant'] = 1;
			$cfg['batt_target'] = 100;
		}
		$greyOn = ((int) $cfg['grey_hold'] === 1); // choix de l'utilisateur, avant que le mode instantané ne l'éteigne
		// Mode instantané : les ordres ne suivent AUCUNE prévision (Solcast, habitudes) : ni période grise, ni réserve de nuit prévue,
		// ni prêt calculé, ni montée automatique du curseur de charge. Le plan, lui, continue de s'afficher (il ne commande rien).
		$instant = !empty($s['instant']);
		if ($instant) {
			foreach (array('forecast_kwh', 'forecast_low_kwh', 'forecast_hourly', 'forecast_tomorrow', 'cons_hourly') as $fk) {
				$s[$fk] = null;
			}
			$cfg['grey_hold'] = 0;
		}
		$mem = array_merge(array(
			'inj_since' => 0, 'imp_since' => 0, 'inj_any_since' => 0, 'last_start' => 0, 'last_hoy_write' => 0, 'hoy_hidden' => 0, 'tesla_prev_w' => 0, 'tesla_off_since' => 0,
			'charge_auto' => 'low', 'charge_down_since' => 0, 'draw_since' => 0, 'draw_cut' => array(),
			'grey' => 0, 'grey_eval' => 0, 'grey_changed' => 0, 'grey_low' => 0, 'hoy_inj_since' => 0, 'hoy_batt_dead' => 0, 'man_low' => 0,
		), isset($s['mem']) ? $s['mem'] : array());
		$out = array('actions' => array(), 'alerts' => array(), 'info' => array(), 'mem' => $mem);
		$now = (int) $s['now'];

		/* ---------- 1. Cohérence des données : sinon on ne pilote rien ---------- */
		$stale = isset($s['stale']) ? $s['stale'] : array();
		if (count($stale) > 0) {
			$out['alerts'][] = array('key' => 'stale', 'level' => 'critical',
				'message' => 'Donnée obsolète ou absente : ' . implode(', ', $stale) . '. Aucun pilotage.');
			$out['info']['decision'] = 'Sécurité : données obsolètes, aucun pilotage';
			$out['info']['equips'] = self::avisNone($s, $out['info']['decision']);
			$out['info']['flows'] = array();
			return self::safeInverter($out, $s, $cfg);
		}
		foreach (array('grid', 'pv', 'soc') as $k) {
			if (!isset($s[$k]) || !is_numeric($s[$k])) {
				$out['alerts'][] = array('key' => 'incoherent', 'level' => 'critical',
					'message' => 'Donnée incohérente (' . $k . ' absente). Aucun pilotage.');
				$out['info']['decision'] = 'Sécurité : donnée absente (' . $k . ')';
				$out['info']['equips'] = self::avisNone($s, $out['info']['decision']);
				$out['info']['flows'] = array();
				return self::safeInverter($out, $s, $cfg);
			}
		}
		if ($s['soc'] < 0 || $s['soc'] > 100 || $s['pv'] < -50 || $s['pv'] > $cfg['hoy_max'] * 1.3) {
			$out['alerts'][] = array('key' => 'incoherent', 'level' => 'critical',
				'message' => 'Donnée incohérente : SOC=' . $s['soc'] . '% PV=' . $s['pv'] . 'W. Aucun pilotage.');
			$out['info']['decision'] = 'Sécurité : données incohérentes';
			$out['info']['equips'] = self::avisNone($s, $out['info']['decision']);
			$out['info']['flows'] = array();
			return self::safeInverter($out, $s, $cfg);
		}

		$grid = (float) $s['grid'];
		$pv = max(0, (float) $s['pv']);
		$soc = (float) $s['soc'];
		$injection = max(0, -$grid);
		$import = max(0, $grid);
		$daytime = $pv >= $cfg['min_pv'];
		$hoyLimit = isset($s['hoy_limit']) ? (float) $s['hoy_limit'] : (float) $cfg['hoy_max'];
		$chargeLimit = isset($s['charge_limit']) ? (float) $s['charge_limit'] : (float) $cfg['charge_max'];
		// Surplus « masqué » par la limite Hoymiles : invalidé quand la limite est revenue au maximum ou que la production passe sous la limite
		// (nuage : il n'y a plus rien de masqué), et jamais supérieur à l'écart entre le maximum et la limite actuelle.
		if ($hoyLimit >= $cfg['hoy_max'] || $pv < 0.9 * $hoyLimit) {
			$mem['hoy_hidden'] = 0;
		}
		$mem['hoy_hidden'] = min((float) $mem['hoy_hidden'], max(0.0, (float) $cfg['hoy_max'] - $hoyLimit));

		// durées d'état
		$mem['inj_since'] = ($injection >= $cfg['inj_critical']) ? ($mem['inj_since'] ?: $now) : 0;
		$mem['inj_any_since'] = ($injection >= 100) ? ($mem['inj_any_since'] ?: $now) : 0;

		$equips = isset($s['equips']) ? $s['equips'] : array();

		/* ---------- 2. Tesla en mode solaire : teslasmartcharge régule seul ---------- */
		$teslaSolar = false;
		$teslaRoom = false;
		$teslaPower = 0.0;
		$teslaEq = null;
		foreach ($equips as $e) {
			if ($e['type'] === 'tesla' && $e['mode'] === 'auto' && !empty($e['active'])) {
				$teslaSolar = true;
				$teslaRoom = ((float) $e['power_real'] < (float) $e['power_theo'] - $cfg['tesla_room_margin']);
				$teslaPower = (float) $e['power_real'];
				$teslaEq = $e;
			}
		}
		// Priorité effective : en priorité Batterie, la batterie passe d'abord (charge à pleine puissance) jusqu'au seuil de SOC choisi ;
		// au-delà, la Tesla passe d'abord comme en priorité Tesla.
		$prioEff = ($cfg['tesla_priority'] === 'battery' && $soc >= $cfg['battery_threshold']) ? 'tesla' : $cfg['tesla_priority'];
		// Marge de teslasmartcharge (-300 à +300 W) : négative, elle autorise un soutirage EDF de |marge| W. On l'accepte (pas de réaction).
		$tolerance = ($teslaSolar && $teslaEq !== null && isset($teslaEq['margin']) && is_numeric($teslaEq['margin'])) ? max(0, -(float) $teslaEq['margin']) : 0;
		// Durée de soutirage (pour le délestage) : le soutirage doit dépasser le seuil de délestage ET la tolérance de la marge Tesla
		$mem['imp_since'] = ($import >= max((float) $cfg['imp_off'], $tolerance)) ? ($mem['imp_since'] ?: $now) : 0;
		// Priorité Tesla : tant qu'elle peut absorber et qu'elle a eu le temps de réagir, les autres consommateurs
		// attendent (teslasmartcharge confirme chaque changement pendant 60 s). Une grosse injection n'attend pas.
		$teslaGraceOver = $mem['inj_any_since'] > 0 && ($now - $mem['inj_any_since']) >= $cfg['tesla_grace'];
		$teslaHolds = $teslaSolar && $teslaRoom && $prioEff === 'tesla'
			&& !$teslaGraceOver && $injection < $cfg['tesla_hold_max'];

		// Tesla branchée : teslasmartcharge reste en Stand-By tant qu'on ne le met pas en Solaire. On le fait UNE fois par branchement
		// (plug_handled mémorisé côté plugin) ; jamais si le mode est "Non actif" ou "Planifié" choisi par l'utilisateur.
		foreach ($equips as $e) {
			if ($e['type'] === 'tesla' && $e['mode'] === 'auto' && !empty($e['plugged']) && empty($e['plug_handled'])
				&& isset($e['tesla_mode']) && $e['tesla_mode'] === 'Stand-By') {
				$out['actions'][] = array('type' => 'tesla_mode', 'id' => $e['id'], 'value' => 'Solaire',
					'reason' => 'voiture branchée : teslasmartcharge passe en mode Solaire');
			}
		}

		// Surplus que le BALLON peut réclamer.
		// Il est prioritaire sur la batterie et sur la Tesla, MAIS seulement si la batterie gardera de quoi tenir la nuit :
		//  - avec une prévision solaire (kWh restants) : SOC projeté au soir = SOC + (prévision - talon jusqu'au soir - énergie du ballon) / capacité
		//  - sans prévision : le SOC actuel (la batterie ne descend pas sous son SOC actuel en journée)
		// Sinon, le ballon ne prend que l'injection réelle (batterie d'abord) ou l'heure creuse EDF.
		$battCharge = (isset($s['batt']) && is_numeric($s['batt'])) ? max(0, (float) $s['batt']) : 0;
		$battNow = (isset($s['batt']) && is_numeric($s['batt'])) ? (float) $s['batt'] : 0;
		$teslaDraw = 0;
		foreach ($equips as $e) {
			if ($e['type'] === 'tesla' && $e['mode'] === 'auto' && !empty($e['active'])) {
				$teslaDraw += max(0, (float) $e['power_real']);
			}
		}
		$potential = $injection + $battCharge + $teslaDraw;
		// Le solaire est souvent relevé moins souvent que le réseau et la batterie. Une maison négative (solaire + réseau - batterie) dit
		// qu'il est en retard : la production est alors estimée avec la dernière consommation cohérente de la maison.
		$houseCalc = $pv + $grid - $battNow;
		$desync = $houseCalc < -(float) $cfg['desync_w'];
		$pvEst = $pv;
		if (!$desync) {
			$mem['house_ref'] = array('t' => $now, 'w' => max(0.0, $houseCalc));
		} else {
			$ref = (isset($mem['house_ref']['t'], $mem['house_ref']['w']) && ($now - (int) $mem['house_ref']['t']) <= 600) ? (float) $mem['house_ref']['w'] : 0.0;
			$pvEst = max($pv, $ref + $battNow - $grid);
		}
		// Surplus confirmé : le plus bas des trois derniers relevés. Un pic d'un seul relevé (passage de nuage, batterie qui dépasse un
		// instant) ne démarre rien ; sans relevé récent (démon qui vient de démarrer), celui du cycle fait foi.
		$hist = array();
		foreach ((isset($mem['pot_hist']) && is_array($mem['pot_hist'])) ? $mem['pot_hist'] : array() as $x) {
			if (isset($x['t'], $x['w']) && (int) $x['t'] < $now && ($now - (int) $x['t']) <= (int) $cfg['pot_window']) {
				$hist[] = $x;
			}
		}
		$potLow = $potential;
		foreach ($hist as $x) {
			$potLow = min($potLow, (float) $x['w']);
		}
		$hist[] = array('t' => $now, 'w' => $potential);
		$mem['pot_hist'] = array_slice($hist, -2);
		$minuteNow = isset($s['minute']) ? (int) $s['minute'] : 0;
		$forecast = (isset($s['forecast_kwh']) && is_numeric($s['forecast_kwh'])) ? (float) $s['forecast_kwh'] : null;
		$projected = $soc;
		if ($forecast !== null) {
			$hoursLeft = max(0, ((float) $cfg['evening'] - $minuteNow) / 60);
			$ecsKwh = 0;
			foreach ($equips as $e) {
				if ($e['type'] === 'ecs' && $e['mode'] === 'auto') {
					$wt = (isset($e['water_temp']) && $e['water_temp'] !== null) ? (float) $e['water_temp'] : 20.0;
					// ballon déjà chaud ou chauffé par EDF : il ne tire rien sur la batterie
					if (!empty($e['force_edf']) || !empty($e['done_today']) || !empty($e['hot_today'])) {
						continue;
					}
					$ecsKwh += self::ecsNeed($e, $cfg);
				}
			}
			// pertes de la batterie : ce qui y entre est réduit de √η, ce qui en sort coûte 1/√η
			$netKwh = $forecast - self::consBetween($s, $cfg, $minuteNow, (int) $cfg['evening']) - $ecsKwh;
			$netKwh = ($netKwh > 0) ? $netKwh * self::effCharge($cfg) : $netKwh / self::effCharge($cfg);
			$projected = $soc + ($netKwh / max(1.0, (float) $cfg['batt_kwh'])) * 100;
		}
		$projected = min(100, $projected);
		$ecsMayTake = $instant || ($projected >= $cfg['night_reserve']); // nuit couverte : pilote les priorités 1 des clims et l'information du widget
		// Le ballon froid (chauffe minimale du jour pas encore atteinte) démarre dès que le solaire le couvre (injection + charge de la
		// batterie + Tesla), quel que soit le SOC et l'heure. Ce qui est limité, c'est le PRÊT de la batterie quand le solaire ne suffit plus
		// (voir ecsLoan : SOC mini et puissance maxi, calculés d'après la prévision et plafonnés à la main).
		$ecsAvail = $potential;
		$s['_potential'] = $ecsAvail;

		// Soleil direct d'abord : un consommateur lancé au soleil ne doit pas tirer sur la batterie, sauf si elle peut le lui prêter
		// (nuit couverte ET soleil perdu d'ici le soir pour la recharger). Une décharge durable sans prêt vaut un soutirage EDF.
		$battMeasured = (isset($s['batt']) && is_numeric($s['batt']));
		$draw = $battMeasured ? max(0.0, -(float) $s['batt']) : 0.0;
		$mem['draw_since'] = ($draw >= $cfg['batt_draw_off']) ? ($mem['draw_since'] ?: $now) : 0;
		$loan = $instant ? array('ok' => false, 'why' => 'mode instantané : la batterie ne prête pas aux consommateurs')
			: self::loanAllowed($s, $cfg, $equips, $projected, $draw, $teslaSolar && $teslaRoom);
		$ecsLoan = self::ecsLoan($s, $cfg, $equips, $draw);
		$drawHeld = $battMeasured && $daytime && $mem['draw_since'] > 0 && ($now - $mem['draw_since']) >= $cfg['batt_draw_hold'];
		$drawShed = $drawHeld && !$loan['ok'];            // les autres consommateurs
		$ecsDrawShed = $drawHeld && !$ecsLoan['ok'];      // le ballon : ses propres limites de prêt
		$drawCut = is_array($mem['draw_cut']) ? $mem['draw_cut'] : array();
		foreach ($drawCut as $id => $t) {
			if ($now - (int) $t >= $cfg['restart_min']) {
				unset($drawCut[$id]);
			}
		}
		$waiting = array();

		// Priorité face à la batterie : le ballon passe d'abord ; les équipements de priorité 1 passent AVANT la batterie (si la nuit
		// reste couverte) ; ceux de priorité 2 et 3 n'allument rien tant que la batterie n'a pas atteint sa cible (95 ou 100 %),
		// sauf si elle a déjà de quoi tenir la nuit ET que la prévision lui garantit la cible malgré eux (soleil perdu sinon).
		$battFree = ($import >= 100) ? 0.0 : $battCharge; // pas de « surplus de batterie » pendant un soutirage EDF
		$firstAvail = $injection + ($ecsMayTake ? $battFree : 0.0);
		$lateAvail = null;
		if ($soc >= (float) $cfg['batt_target']) {
			$lateAvail = $injection; // batterie à sa cible : tout le surplus est pour eux
			$lateWhy = '';
		} elseif ($instant) {
			$lateWhy = 'mode instantané : la batterie passe d\'abord (' . round($soc) . ' % sous sa cible de ' . round($cfg['batt_target']) . ' %)';
		} elseif ($soc < (float) $cfg['night_reserve']) {
			$lateWhy = 'la batterie passe d\'abord (' . round($soc) . ' % sous la réserve de nuit de ' . round($cfg['night_reserve']) . ' %)';
		} else {
			$lateLoan = self::loanAllowed($s, $cfg, $equips, $projected, $battFree, $teslaSolar && $teslaRoom);
			if ($lateLoan['ok']) {
				$lateAvail = $injection + $battFree;
				$lateWhy = '';
			} else {
				$lateWhy = 'la batterie passe d\'abord (' . round($soc) . ' % sous sa cible de ' . round($cfg['batt_target']) . ' %, ' . $lateLoan['why'] . ')';
			}
		}

		// Climatisations confiées au moteur (module energyManagerClim) : contexte commun au curseur de charge et à la section 4.
		// started, last_start et rad_shed sont complétés juste avant l'appel du module (après le ballon et le délestage).
		$clims = array();
		$climNames = array();
		foreach ($equips as $e) {
			if ($e['type'] === 'clim') {
				$clims[] = $e;
				$climNames[$e['id']] = isset($e['name']) ? $e['name'] : 'Clim ' . $e['id'];
			}
		}
		$climMem = (isset($mem['clim']) && is_array($mem['clim'])) ? $mem['clim'] : array();
		$climCtx = array(
			'now' => $now, 'pv' => $pv, 'injection' => $injection, 'import' => $import,
			'hoy_hidden' => (float) $mem['hoy_hidden'], 'imp_since' => (int) $mem['imp_since'],
			'tesla_holds' => $teslaHolds, 'started' => false, 'last_start' => (int) $mem['last_start'], 'rad_shed' => false,
			'draw' => $drawShed ? $draw : 0.0, 'draw_active' => $drawShed, // décharge sans prêt : comptée comme un soutirage
			'surplus_w' => $injection + $battFree, 'avail_first' => $firstAvail, 'avail_late' => $lateAvail, 'late_why' => $lateWhy,
			'start_first' => $ecsMayTake, 'first_why' => 'la nuit ne serait pas couverte (SOC projeté ' . round($projected) . ' % < réserve ' . round($cfg['night_reserve']) . ' %)',
			'season' => (isset($s['season']) && in_array($s['season'], array('heat', 'cool', 'off'), true)) ? $s['season'] : 'off',
			'simulation' => !empty($s['simulation']), // rien n'est envoyé : la dernière consigne simulée fait foi
			'cfg' => $cfg,
		);
		if (isset($s['clim_group_modes']) && is_array($s['clim_group_modes'])) {
			$climCtx['group_modes'] = $s['clim_group_modes'];
		}
		// Le module n'est appelé que s'il y a des clims ou une mémoire de clim (un split retiré doit être oublié).
		$climRun = (count($clims) > 0 || count($climMem) > 0);

		/* ---------- 3. Limite de charge batterie ---------- */
		// niveau du curseur (faible / moyenne / à fond) : jamais sous le choix de l'utilisateur, monté si la réserve de nuit est en danger
		$cl = self::chargeLevel($s, $cfg, $equips, $mem);
		$mem['charge_auto'] = $cl['mem']['charge_auto'];
		$mem['charge_down_since'] = $cl['mem']['charge_down_since'];
		unset($cl['mem']);
		// Le curseur laisse une marge AUX AUTRES consommateurs : si aucun n'en veut (ballon chaud, pièces à température, pas de Tesla
		// en solaire), la batterie prend tout plutôt que de laisser écrêter les micro-onduleurs (Hoymiles en tout dernier recours).
		if ($cl['watts'] < (float) $cfg['charge_max']) {
			$othersWant = false;
			foreach ($equips as $e) {
				if ($e['type'] === 'tesla') {
					if ($e['mode'] === 'auto' && !empty($e['active']) && (float) $e['power_real'] < (float) $e['power_theo'] - $cfg['tesla_room_margin']) {
						$othersWant = true;
					}
					continue;
				}
				if ($e['type'] === 'clim') {
					continue; // comptées ensemble ci-dessous, par le module des clims
				}
				$w = self::wants($e, $cfg, $s, $daytime, $pv);
				if ($w['want'] && $w['source'] === 'solar') {
					$othersWant = true;
				}
			}
			// une clim qui peut encore prendre du surplus (à allumer, ou sous son plafond) est un consommateur
			if (!$othersWant && count($clims) > 0 && energyManagerClim::wantsMore($clims, $climCtx, $climMem)) {
				$othersWant = true;
			}
			if (!$othersWant) {
				$cl['level'] = 'high';
				$cl['watts'] = (float) $cfg['charge_max'];
				$cl['why'] = 'à fond : aucun autre consommateur ne prend le surplus (le choix « ' . array('low' => 'faible', 'medium' => 'moyenne', 'high' => 'à fond')[$cl['choice']] . ' » reprendra dès qu\'il y en aura un)';
			}
		}
		$newCharge = $cl['watts'];
		$reasonCharge = 'niveau de charge ' . $cl['why'];
		// Priorité Tesla : la batterie ne se charge pas du tout, la Tesla prend toute la puissance disponible. Cela tant que la Tesla est en mode
		// solaire (branchée) et qu'elle a de la place : si elle est pleine ou arrêtée par teslasmartcharge, la batterie reprend la charge.
		// Priorité Batterie (sous le seuil de SOC) : la batterie se charge à pleine puissance, la Tesla ne prend que le reste.
		if ($teslaSolar && $teslaRoom && $prioEff === 'tesla') {
			$newCharge = 0;
			$reasonCharge = 'priorité Tesla : la batterie ne charge pas, la Tesla prend toute la puissance';
		} elseif ($soc >= $cfg['batt_target']) {
			// batterie "pleine" selon le sélecteur (95 % ou 100 %)
			$newCharge = 0;
			$reasonCharge = 'batterie à ' . $cfg['batt_target'] . ' %, charge stoppée';
			// tampon : si un surplus critique arrive et qu'il reste de la place, on l'utilise le temps que les consommateurs réagissent
			if ($injection >= $cfg['inj_critical'] && $soc < 100) {
				$newCharge = $cfg['charge_max'];
				$reasonCharge = 'tampon batterie utilisé pour absorber un surplus critique';
			}
		}
		if (abs($newCharge - $chargeLimit) >= 5) {
			$out['actions'][] = array('type' => 'charge_limit', 'value' => $newCharge, 'reason' => $reasonCharge);
		}

		/* ---------- 4. Consommateurs ---------- */
		$started = false;
		$startedPower = 0.0;     // puissance des consommateurs solaires démarrés dans ce cycle : elle est libérée sur la limite Hoymiles
		$wantsPending = false;   // un consommateur voudrait démarrer mais attend
		$radShed = false;        // un radiateur coupé par le délestage dans ce cycle : les clims ne baissent pas en même temps
		$avis = array();         // avis par équipement (aperçu « si piloté ») : verdict + raison, sans le nom de l'équipement
		$cands = array();
		// ballon lancé sur EDF en HC d'après-midi : mémorisé, il y reste jusqu'au thermostat (pas de va-et-vient quand le plan se recalcule)
		$ecsEdf = (!empty($s['hc_afternoon']) && isset($mem['ecs_edf']) && is_array($mem['ecs_edf'])) ? $mem['ecs_edf'] : array();
		$s['_ecs_edf'] = $ecsEdf;
		// chauffes EDF du cycle précédent : au premier cycle après la fin de l'HC, elles disent « retour en heures pleines »
		$s['_ecs_edf_prev'] = (isset($mem['ecs_edf']) && is_array($mem['ecs_edf'])) ? $mem['ecs_edf'] : array();
		foreach ($equips as $e) {
			if ($e['type'] === 'tesla' || $e['type'] === 'clim') {
				continue; // piloté par son propre plugin / mis en stand-by
			}
			$w = self::wants($e, $cfg, $s, $daytime, $pv);
			if ($e['type'] === 'ecs' && !empty($s['hc_afternoon'])) {
				if ($w['want'] && $w['source'] === 'edf') {
					$ecsEdf[(string) $e['id']] = $now;
				} else {
					unset($ecsEdf[(string) $e['id']]);
				}
			}
			$e['_want'] = $w['want'];
			$e['_source'] = $w['source'];
			$e['_why'] = $w['why'];
			$e['_sort'] = ($e['type'] === 'ecs' ? 0 : (int) $e['priority']) * 100000 + (int) $e['id'];
			$cands[] = $e;
		}
		$mem['ecs_edf'] = $ecsEdf;
		usort($cands, function ($a, $b) { return $a['_sort'] - $b['_sort']; });

		// 4a. extinctions simples : le besoin a disparu (résistances : pas d'hystérésis)
		foreach ($cands as $e) {
			// option ballon : ne pas couper quand le thermostat a atteint sa température
			$keepOn = ($e['type'] === 'ecs' && !empty($e['done_today']) && isset($e['cut_on_zero']) && !$e['cut_on_zero']);
			if ($e['is_on'] && !$e['_want'] && $e['mode'] !== 'on' && !$keepOn) {
				$out['actions'][] = array('type' => 'equip', 'id' => $e['id'], 'cmd' => 'off', 'reason' => $e['_why']);
				$avis[$e['id']] = array('verdict' => 'off', 'text' => $e['_why']);
				$e['is_on'] = false;
			}
		}

		// 4b. délestage : soutirage durable (supérieur au seuil imp_off et à la tolérance de marge Tesla), ou plus de soleil, on coupe le moins
		// prioritaire alimenté en solaire. Pas de délestage tant que la Tesla charge réellement (c'est elle qui régule le soutirage).
		$shedding = $mem['imp_since'] > 0 && ($now - $mem['imp_since']) >= $cfg['imp_hold'] && !($teslaSolar && $teslaPower >= $cfg['tesla_min_w']);
		// décharge sans prêt seule : on nomme la vraie raison (l'énergie passerait par la batterie et ses pertes)
		$byDraw = $drawShed && !$shedding;
		$lossPct = round((1 - max(0.5, min(1.0, (float) $cfg['batt_eff']))) * 100);
		if ($shedding || $drawShed || $ecsDrawShed || !$daytime) {
			// en journée, le ballon passe avant les clims : il n'est pas délesté tant qu'une clim allumée par le plugin peut encore baisser
			$climsLower = $daytime && count($clims) > 0 && energyManagerClim::canLower($clims, $climCtx, $climMem);
			$rev = array_reverse($cands);
			foreach ($rev as $e) {
				// la décharge de la batterie ne délestera le ballon que hors de ses limites de prêt (ecsLoan), les autres consommateurs que sans prêt général
				$byDrawE = ($e['type'] === 'ecs') ? ($ecsDrawShed && !$shedding) : $byDraw;
				// vacances : le ballon chauffe aussi la nuit sur la batterie ; seuls un soutirage durable ou une décharge hors prêt le coupent
				if ($vac && $e['type'] === 'ecs' && !$shedding && !$byDrawE) {
					continue;
				}
				if (!$shedding && $daytime && !$byDrawE) {
					continue;
				}
				if ($e['is_on'] && $e['mode'] === 'auto' && $e['_source'] === 'solar'
					&& !self::alreadyOff($out['actions'], $e['id'])) {
					if ($e['type'] === 'ecs' && $climsLower) {
						$avis[$e['id']] = array('verdict' => 'keep_on', 'text' => ($byDrawE ? 'batterie en décharge de ' . round($draw) . ' W' : 'soutirage EDF de ' . round($import) . ' W') . ' : les climatisations baissent d\'abord');
						continue;
					}
					if ($byDrawE) {
						$reason = 'batterie en décharge de ' . round($draw) . ' W depuis ' . ($now - $mem['draw_since']) . ' s : ' . (isset($e['name']) ? $e['name'] : 'le consommateur')
							. ' passerait par la batterie (aller-retour ≈ ' . $lossPct . ' % de pertes) — ' . ($e['type'] === 'ecs' ? $ecsLoan['why'] : $loan['why']);
						$drawCut[(string) $e['id']] = $now;
					} else {
						$reason = $daytime ? 'soutirage EDF de ' . round($import) . ' W : délestage' : 'plus de production solaire';
					}
					$out['actions'][] = array('type' => 'equip', 'id' => $e['id'], 'cmd' => 'off', 'reason' => $reason);
					$avis[$e['id']] = array('verdict' => 'off', 'text' => end($out['actions'])['reason']);
					if ($e['type'] === 'simple') {
						$radShed = true;
					}
					if ($daytime) {
						break; // un seul par cycle quand c'est du délestage
					}
				}
			}
		}

		// (4b' supprimé : la décharge de la batterie par le ballon est limitée par son prêt — SOC mini et puissance maxi, voir ecsLoan)

		// 4c. démarrage : forcés et besoins EDF autorisés d'abord, puis surplus solaire.
		// Ordre de service : le ballon, puis les clims (module energyManagerClim), puis les radiateurs. Un seul geste qui consomme
		// plus par cycle : un démarrage OU un pas de clim vers le haut. Les radiateurs attendent tant qu'une clim est sous son plafond.
		$seq = array();
		foreach ($cands as $e) {
			if ($e['type'] === 'ecs') {
				$seq[] = $e;
			}
		}
		$seq[] = array('type' => '_clim'); // repère : passage des clims, entre le ballon et les radiateurs
		foreach ($cands as $e) {
			if ($e['type'] !== 'ecs') {
				$seq[] = $e;
			}
		}
		$climRes = null;
		$radAllowed = true;
		foreach ($seq as $e) {
			if ($e['type'] === '_clim') {
				if (!$climRun) {
					continue;
				}
				$climCtx['started'] = $started;
				$climCtx['last_start'] = (int) $mem['last_start'];
				$climCtx['rad_shed'] = $radShed;
				$climRes = energyManagerClim::decide($clims, $climCtx, $climMem);
				foreach ($climRes['actions'] as $a) {
					$out['actions'][] = $a;
				}
				foreach ($climRes['avis'] as $id => $a) {
					$avis[$id] = $a;
				}
				// un pas vers le haut compte comme le démarrage du cycle, sans rien libérer sur la limite Hoymiles
				// (pas de startedPower : la batterie fait tampon pendant que l'Inverter réagit)
				if ($climRes['stepped_up']) {
					$started = true;
					$mem['last_start'] = $now;
				}
				$radAllowed = (bool) $climRes['rad_allowed'];
				$mem['clim'] = $climRes['mem'];
				continue;
			}
			if ($e['is_on'] || !$e['_want'] || self::alreadyOff($out['actions'], $e['id'])) {
				continue;
			}
			if ($e['mode'] === 'on' || $e['_source'] === 'edf') {
				$out['actions'][] = array('type' => 'equip', 'id' => $e['id'], 'cmd' => 'on', 'reason' => $e['_why']);
				$avis[$e['id']] = array('verdict' => 'on', 'text' => $e['_why']);
				continue;
			}
			// solaire : un seul démarrage par cycle, et seulement si le surplus le justifie
			// le ballon est prioritaire : il n'attend ni la Tesla ni la batterie (sous réserve de la réserve de nuit)
			$isEcs = ($e['type'] === 'ecs');
			$prioE = (int) $e['priority'];
			if (!$isEcs && $prioE >= 2 && $lateAvail === null) {
				$wantsPending = true;
				$waiting[] = $e['name'] . ' attend : ' . $lateWhy;
				$avis[$e['id']] = array('verdict' => 'wait', 'text' => $lateWhy);
				continue;
			}
			if (!$isEcs && !$radAllowed) {
				$wantsPending = true;
				$txt = 'les climatisations passent d\'abord (consigne sous leur plafond)';
				$waiting[] = $e['name'] . ' attend : ' . $txt;
				$avis[$e['id']] = array('verdict' => 'wait', 'text' => $txt);
				continue;
			}
			if (isset($drawCut[(string) $e['id']])) {
				$wantsPending = true;
				$txt = 'coupé pour décharge de la batterie : redémarrage dans ' . max(1, (int) ceil(($cfg['restart_min'] - ($now - (int) $drawCut[(string) $e['id']])) / 60)) . ' min';
				$waiting[] = $e['name'] . ' attend : ' . $txt;
				$avis[$e['id']] = array('verdict' => 'wait', 'text' => $txt);
				continue;
			}
			if ($started || ($teslaHolds && !$isEcs)) {
				$wantsPending = true;
				$txt = $started ? 'le prochain cycle (un démarrage à la fois)' : 'que la Tesla monte en puissance (priorité Tesla)';
				$waiting[] = $e['name'] . ' attend ' . $txt;
				$avis[$e['id']] = array('verdict' => 'wait', 'text' => $txt);
				continue;
			}
			// surplus visible + surplus déjà écrêté par la limite Hoymiles : on allume d'abord le consommateur, puis on libère sa puissance
			$avail = ($isEcs ? $ecsAvail : ($prioE >= 2 ? $lateAvail : $firstAvail)) + (float) $mem['hoy_hidden'];
			// prêt manuel (curseur de la case du ballon) : décision humaine, il compte dans le surplus nécessaire (hors SOC mini)
			if ($isEcs && $e['mode'] === 'auto' && isset($e['loan_cap']) && is_numeric($e['loan_cap']) && (float) $e['loan_cap'] > 0 && $soc > (float) $cfg['soc_min']) {
				$avail += (float) $e['loan_cap'];
			}
			$need = $e['power_theo'] * $cfg['start_ratio'] + (($teslaSolar && !$isEcs) ? $cfg['tesla_margin'] : 0);
			$settled = ($now - $mem['last_start']) >= $cfg['settle'];
			// vacances : le ballon démarre sur la batterie pleine, sans exiger de surplus (la décision a déjà vérifié le SOC)
			$vacStart = ($vac && $isEcs);
			$availLow = $avail - ($potential - $potLow); // le même surplus, au plus bas des trois derniers relevés
			if (($availLow >= $need || $vacStart) && $settled) {
				$out['actions'][] = array('type' => 'equip', 'id' => $e['id'], 'cmd' => 'on',
					'reason' => $vacStart ? $e['_why'] : ('surplus ' . round($avail) . ' W ≥ ' . round($need) . ' W' . ($isEcs ? ' (prioritaire sur la batterie)' : '') . ' : ' . $e['_why']));
				$avis[$e['id']] = array('verdict' => 'on', 'text' => end($out['actions'])['reason']);
				$mem['last_start'] = $now;
				$started = true;
				$startedPower += (float) $e['power_theo'];
			} else {
				$wantsPending = true;
				$txt = ($avail >= $need && $availLow < $need && $settled)
					? 'surplus ' . round($avail) . ' W ≥ ' . round($need) . ' W, à confirmer (il était de ' . round($availLow) . ' W il y a moins de ' . (int) $cfg['pot_window'] . ' s)'
					: (($avail >= $need)
					? 'surplus ' . round($avail) . ' W ≥ ' . round($need) . ' W, stabilisation après le dernier démarrage'
					: 'surplus ' . round($avail) . ' W < ' . round($need) . ' W' . ($settled ? '' : ' (stabilisation)'));
				$waiting[] = $e['name'] . ' attend : ' . $txt;
				$avis[$e['id']] = array('verdict' => 'wait', 'text' => $txt);
			}
		}

		// sans ordre ni attente : l'équipement resterait dans son état, avec la raison de son besoin (ou de son absence de besoin)
		foreach ($cands as $e) {
			if (!isset($avis[$e['id']])) {
				$avis[$e['id']] = array('verdict' => $e['is_on'] ? 'keep_on' : 'keep_off', 'text' => $e['_why']);
			}
		}

		/* ---------- 5. Limite Hoymiles : jamais d'injection au-delà de ce que la Tesla peut absorber ---------- */
		// Règle : injection autorisée = agressivité de la Tesla (500 / 1000 / 2000 W) tant qu'elle est active et peut absorber ; sinon AUCUNE.
		// Sans Tesla active, on allume un consommateur, puis on libère sa puissance (nette de l'injection déjà visible), et ainsi de suite.
		$newHoy = $hoyLimit;
		$reasonHoy = '';
		$critical = $injection >= $cfg['inj_critical'];
		// Tesla bloquée : injection critique qui dure malgré une Tesla en solaire (API, réveil...) => elle ne compte plus comme consommateur
		$teslaStuck = ($mem['inj_since'] > 0 && ($now - $mem['inj_since']) >= $cfg['tesla_patience']);
		$teslaCan = $teslaSolar && $teslaRoom && !$teslaStuck;
		$battLimit = min($newCharge, $cfg['charge_max']);
		$battKnown = (isset($s['batt']) && is_numeric($s['batt']));   // sans mesure de batterie, on ne suppose pas de place
		$battRoomW = ($battKnown && $battLimit >= 100 && $soc < 100) ? max(0, $battLimit - $battCharge) : 0;   // puissance que la batterie pourrait encore absorber
		$forceWrite = false;
		$stepRaise = false;

		// Budget d'injection de la Tesla : pas encore en charge, 500 W juste de quoi la déclencher ; en charge, l'agressivité de l'équipement.
		$aggrW = ($teslaEq !== null && isset($teslaEq['aggr_w']) && $teslaEq['aggr_w'] > 0) ? (float) $teslaEq['aggr_w'] : 1000.0;
		$budget = null;
		if ($teslaCan) {
			$budget = ($teslaPower >= $cfg['tesla_min_w']) ? $aggrW : min((float) $cfg['tesla_trigger_w'], $aggrW);
		}
		// Réglage manuel de la charge Tesla à la hausse : la limite passe au maximum pour compenser.
		// Un palier légitime (libéré par nous, de la taille de l'agressivité) n'en est pas un : il faut dépasser agressivité + 300 W.
		// Au tout premier cycle (pas de puissance précédente en mémoire), on ne peut pas parler de hausse.
		$hadPrev = isset($s['mem']) && is_array($s['mem']) && array_key_exists('tesla_prev_w', $s['mem']);
		$teslaJump = $hadPrev && ($teslaPower - (float) $mem['tesla_prev_w']) >= max((float) $cfg['tesla_jump'], $aggrW + 300);
		$mem['tesla_prev_w'] = $teslaPower;

		$allowed = ($budget !== null) ? (float) $budget : 0.0;
		// La limitation Hoymiles est le dernier recours : pas en dessous de hoy_inj_tol d'injection (sans budget Tesla), et pas tant
		// qu'une clim peut encore monter d'un pas (sauf injection critique : le pas de clim est lent, 0,5 °C toutes les 4 min).
		$band = ($budget !== null) ? (float) $cfg['hoy_band'] : max((float) $cfg['hoy_min_delta'], (float) $cfg['hoy_inj_tol']);
		$climPending = ($climRes !== null && !$radAllowed && $injection < $cfg['inj_critical']);
		// injection qui restera quand le consommateur démarré dans ce cycle aura pris sa puissance
		$injNet = max(0.0, $injection - $startedPower);
		// Soutirage qui justifie de remettre la limite au maximum : au-delà de la tolérance Tesla et de l'écart minimal d'écriture (bruit de mesure)
		$importThr = max($tolerance, (float) $cfg['hoy_min_delta']);

		// La batterie d'abord : tant qu'elle a de la place, on ne bride pas. Elle met de quelques secondes à quelques minutes à démarrer
		// sa charge, et brider pendant ce temps supprime le surplus qui l'aurait lancée. On ne limite que si l'injection dure alors que
		// la batterie charge déjà au maximum (hoy_batt_sat), ou qu'elle ne prend rien (hoy_batt_wait), ou près du maximum légal.
		// Avec une Tesla en solaire, son budget d'injection garde sa propre règle.
		$mem['hoy_inj_since'] = ($daytime && $injNet > $allowed + $band) ? ($mem['hoy_inj_since'] ?: $now) : 0;
		if ($battCharge >= 100) {
			$mem['hoy_batt_dead'] = 0; // elle charge : l'échec d'avant est oublié
		}
		$battTakes = ($battKnown && $battLimit >= 100 && $soc < (float) $cfg['batt_target']); // batterie qui doit absorber le surplus
		$battFull = ($battTakes && $battCharge >= 0.9 * $battLimit);
		$nearLegal = ($injection >= 0.85 * (float) $cfg['inj_legal']);
		$injFor = ($mem['hoy_inj_since'] > 0) ? ($now - (int) $mem['hoy_inj_since']) : 0;
		$battWait = (!$vac && $budget === null && $battTakes && !$nearLegal && $mem['hoy_inj_since'] > 0
			&& $injFor < (int) ($battFull ? $cfg['hoy_batt_sat'] : $cfg['hoy_batt_wait']));
		// alerte d'injection : même patience, tant que la batterie peut encore démarrer sa charge
		$battStarts = $battWait || ($budget === null && $battTakes && !$nearLegal && $mem['inj_since'] > 0 && ($now - (int) $mem['inj_since']) < (int) $cfg['hoy_batt_wait']);
		$battMayTake = ((int) $mem['hoy_batt_dead'] === 0 || ($now - (int) $mem['hoy_batt_dead']) >= (int) $cfg['hoy_batt_retry']);

		// Sans soleil (production < min_pv), une "injection" vient de la régulation du Victron, pas des panneaux :
		// réduire la limite Hoymiles n'y changerait rien et userait sa mémoire flash.
		if ($vac) {
			// vacances : batterie pleine et ballon chaud => production calée à vac_hoy_w (sans sur-piloter les micro-onduleurs : une marge rendue à EDF) ;
			// batterie qui baisse (sous 97 %), ballon à chauffer ou plus de soleil => limite relâchée au maximum
			$ecsHeated = true;
			$ecsBusy = ($startedPower > 0);
			foreach ($equips as $ve) {
				if ($ve['type'] === 'ecs') {
					$ecsBusy = $ecsBusy || !empty($ve['is_on']);
					$ecsHeated = $ecsHeated && (!empty($ve['done_today']) || !empty($ve['hot_today']));
				}
			}
			$vHold = ($hoyLimit < $cfg['hoy_max']) ? ($soc >= (float) $cfg['batt_target'] - 3) : ($soc >= (float) $cfg['batt_target'] - 0.5);
			$vTarget = ($ecsHeated && !$ecsBusy && $vHold && $daytime) ? min((float) $cfg['hoy_max'], (float) $cfg['vac_hoy_w']) : (float) $cfg['hoy_max'];
			if (abs($vTarget - $hoyLimit) >= (float) $cfg['hoy_min_delta']) {
				$newHoy = $vTarget;
				$reasonHoy = ($vTarget < (float) $cfg['hoy_max'])
					? 'vacances : batterie pleine et ballon chaud, production calée à ' . round($vTarget) . ' W (talon de la maison et marge rendue à EDF)'
					: 'vacances : limite remise au maximum (batterie à recharger, ballon à chauffer ou plus de soleil)';
				$forceWrite = ($vTarget > $hoyLimit);
			}
		} elseif ($daytime && $injNet > $allowed + $band && !$climPending && $battWait) {
			$newHoy = $hoyLimit; // la batterie va prendre ce surplus : la limite ne bouge pas
		} elseif ($daytime && $injNet > $allowed + $band && !$climPending) {
			// trop d'injection : on réduit juste ce qu'il faut pour revenir au budget (zéro sans Tesla active)
			$newHoy = max(0, min($hoyLimit, $pvEst) - $injNet + $allowed);
			if ($budget !== null) {
				$reasonHoy = 'injection ' . round($injNet) . ' W > budget ' . round($budget) . ' W (Tesla ' . ($teslaPower >= $cfg['tesla_min_w'] ? 'en charge' : 'à déclencher') . ') : limitation à ' . round($newHoy) . ' W';
			} else {
				if ($battTakes && !$nearLegal) {
					$why = $battFull ? 'la batterie charge déjà au maximum depuis ' . $injFor . ' s' : 'la batterie ne prend pas ce surplus depuis ' . $injFor . ' s';
					if (!$battFull && $battCharge < 100) {
						$mem['hoy_batt_dead'] = $now;
					}
				} else {
					$why = $nearLegal ? 'proche du maximum légal' : (($battKnown && $soc >= (float) $cfg['batt_target']) ? 'batterie pleine' : 'aucune charge ne peut l\'absorber');
				}
				$reasonHoy = 'injection ' . round($injNet) . ' W (' . $why . ') : limitation à ' . round($newHoy) . ' W';
			}
			$mem['hoy_hidden'] = max((float) $mem['hoy_hidden'], $injNet - $allowed);
		} elseif ($hoyLimit < $cfg['hoy_max']) {
			if (!$daytime) {
				$newHoy = $cfg['hoy_max'];
				$reasonHoy = 'plus de soleil : limite remise au maximum';
			} elseif ($import > $importThr || $teslaJump) {
				$newHoy = $cfg['hoy_max'];
				$reasonHoy = ($teslaJump ? 'charge Tesla augmentée' : 'soutirage EDF de ' . round($import) . ' W') . ' : limite remise au maximum';
				$forceWrite = true;
			} elseif ($startedPower > 0) {
				// un consommateur vient d'être allumé : on libère sa puissance, nette de l'injection déjà visible au-delà du budget
				// (celle-ci est déjà comptée dans le calcul de réduction : ne pas la libérer deux fois)
				$release = max(0.0, $startedPower - max(0.0, $injection - $allowed));
				$newHoy = min((float) $cfg['hoy_max'], $hoyLimit + $release);
				$reasonHoy = 'consommateur démarré : +' . round($release) . ' W libérés';
				$mem['hoy_hidden'] = max(0.0, (float) $mem['hoy_hidden'] - $release);
				$forceWrite = true;
			} elseif ($budget !== null) {
				if ($pv >= 0.95 * $hoyLimit && $injection < max(100, 0.25 * $budget)) {
					// la production est bridée et la Tesla a consommé ce qui était libéré : palier suivant
					$newHoy = min($cfg['hoy_max'], $hoyLimit + $budget);
					$reasonHoy = 'Tesla consomme la puissance libérée : palier de +' . round($budget) . ' W';
					$stepRaise = true;
				}
			} elseif ($battRoomW >= 200 && $battMayTake && $pv >= 0.95 * $hoyLimit && $injection <= $cfg['hoy_min_delta']) {
				// la batterie peut absorber davantage : on libère ce qu'elle peut prendre
				$newHoy = min((float) $cfg['hoy_max'], $hoyLimit + $battRoomW);
				$reasonHoy = 'la batterie peut absorber +' . round($battRoomW) . ' W : on les libère';
				$stepRaise = true;
			}
		}
		if ($newHoy >= $cfg['hoy_max']) {
			$mem['hoy_hidden'] = 0;
		}
		$newHoy = max(0, min($cfg['hoy_max'], $newHoy));
		$delta = abs($newHoy - $hoyLimit);
		$intervalOk = ($now - $mem['last_hoy_write']) >= $cfg['hoy_write_interval'];
		$stepOk = ($now - $mem['last_hoy_write']) >= $cfg['hoy_step_interval'];
		$isReduction = $newHoy < $hoyLimit;
		// réduction critique : on n'attend pas l'intervalle normal, mais on laisse à Hoymiles le temps d'appliquer la précédente
		$critOk = ($now - $mem['last_hoy_write']) >= $cfg['hoy_critical_interval'];
		if ($reasonHoy !== '' && $delta >= $cfg['hoy_min_delta'] && ($intervalOk || $forceWrite || ($critical && $isReduction && $critOk) || ($stepRaise && $stepOk))) {
			$out['actions'][] = array('type' => 'hoymiles', 'value' => round($newHoy), 'reason' => $reasonHoy);
			$mem['last_hoy_write'] = $now;
		}

		/* ---------- 5b. Onduleur Victron : pas de décharge de la batterie maison pendant que la Tesla charge ---------- */
		// teslasmartcharge ne doit vivre que du soleil (+ sa marge EDF). Pendant la charge, la limite onduleur passe à 0 W ;
		// elle revient au maximum quand la Tesla ne charge plus (arrêtée, débranchée...), après un court délai pour éviter les va-et-vient.
		$invCurrent = (isset($s['inv_limit']) && is_numeric($s['inv_limit'])) ? (float) $s['inv_limit'] : (float) $cfg['inv_max'];
		$teslaChargingAny = false;
		foreach ($equips as $e) {
			if ($e['type'] === 'tesla' && (float) $e['power_real'] >= $cfg['tesla_min_w']) {
				$teslaChargingAny = true;
			}
		}
		$mem['tesla_off_since'] = $teslaChargingAny ? 0 : ($mem['tesla_off_since'] ?: $now);
		// Chauffe EDF du ballon : la batterie garde sa charge pour la soirée (sinon l'ESS la viderait dans le ballon), sauf prêt possible
		$ecsEdfWhy = '';
		if ((int) $cfg['inv_zero_ecs_edf'] === 1) {
			foreach ($cands as $e) {
				if ($e['type'] === 'ecs' && $e['_want'] && $e['_source'] === 'edf') {
					$need = max(0.0, (float) $e['power_theo'] + (float) $cfg['talon'] - $pv);
					if ($need > 0 && !self::loanAllowed($s, $cfg, $equips, $projected, $need, $teslaSolar && $teslaRoom)['ok']) {
						$ecsEdfWhy = 'chauffe EDF du ballon : la batterie garde sa charge pour la soirée';
					}
					break;
				}
			}
		}
		// Période grise : la batterie ne tiendrait pas la nuit de toute façon => elle se charge sans se décharger (pas de cycles au fond)
		$greyProj = null;
		if ((int) $cfg['grey_hold'] !== 1) {
			$mem['grey'] = 0;
		} elseif ($now - (int) $mem['grey_eval'] >= $cfg['grey_eval']) {
			$mem['grey_eval'] = $now;
			$greyProj = (isset($s['forecast_hourly']) && is_array($s['forecast_hourly'])) ? self::projectEvening($s, $cfg, $equips, (float) $cfg['charge_max']) : $soc;
			// La réserve de nuit est une cible du SOIR : la nuit, la batterie descend normalement en dessous. On n'entre donc en période
			// grise qu'entre le matin et le soir ; la nuit, la décision prise avant le soir tient (on peut seulement en sortir).
			$greyDay = ($minuteNow >= $cfg['grey_morning'] && $minuteNow < $cfg['evening']);
			$greyNow = ((int) $mem['grey'] === 1) ? ($greyProj < $cfg['night_reserve'] + $cfg['grey_margin']) : ($greyDay && $greyProj < $cfg['night_reserve']);
			if (($greyNow ? 1 : 0) !== (int) $mem['grey'] && ((int) $mem['grey_changed'] === 0 || $now - (int) $mem['grey_changed'] >= $cfg['grey_min_change'])) {
				$mem['grey'] = $greyNow ? 1 : 0;
				$mem['grey_changed'] = $now;
			}
			// SOC prévu AFFICHÉ (texte, widget, messages) : la nuit, la projection court jusqu'au soir suivant sans le soleil du matin et
			// descend sous zéro ; on garde celle du jour (la décision ci-dessus utilise toujours la projection réelle), jamais sous 0 %
			if ($greyDay || !isset($mem['grey_proj']) || !is_numeric($mem['grey_proj'])) {
				$mem['grey_proj'] = max(0, round($greyProj));
			}
		}
		$mem['grey'] = (int) $mem['grey'];
		// Plancher : la garde ne sert qu'à éviter les cycles au fond. Au-dessus, la batterie sert la maison en heures pleines et garde sa
		// charge en heures creuses ; arrivée au plancher, elle doit regagner quelques points avant de resservir.
		$floor = (float) $cfg['grey_floor'];
		$mem['grey_low'] = ($soc <= $floor || ((int) $mem['grey_low'] === 1 && $soc < $floor + (float) $cfg['grey_floor_hyst'])) ? 1 : 0;
		$greyFree = ($floor < 100 && $mem['grey_low'] === 0 && empty($s['hc']));
		$greyWhy = ($mem['grey'] === 1 && !$greyFree)
			? 'période grise : la batterie ne tiendrait pas la nuit (SOC prévu ' . (isset($mem['grey_proj']) ? $mem['grey_proj']
				: (isset($s['forecast_hourly']) && is_array($s['forecast_hourly']) ? round(self::projectEvening($s, $cfg, $equips, (float) $cfg['charge_max'])) : round($projected))) . ' % < réserve ' . round($cfg['night_reserve']) . ' %), elle se charge sans se décharger'
				. (($floor >= 100) ? '' : (($mem['grey_low'] === 1) ? ' (plancher de ' . round($floor) . ' %)' : ' (gardée pour les heures pleines)'))
			: '';
		// Vacances : aucune prévision ne commande, donc pas de période grise ; mais la batterie ne descend pas sous ce même plancher
		if ($vac && $greyOn && $floor < 100 && $mem['grey_low'] === 1) {
			$greyWhy = 'vacances : batterie au plancher de ' . round($floor) . ' %, elle se charge sans se décharger';
		}
		// Valeur choisie à la main sur le curseur de l'onduleur (voyant rouge) : elle est plus forte que cette garde, jusqu'au SOC mini
		// (puis il faut regagner quelques points). Ni la Tesla, ni la chauffe EDF du ballon, ni la garde de nuit ne sont concernées.
		$manInv = (isset($s['caps']['inv']) && is_numeric($s['caps']['inv']) && (float) $s['caps']['inv'] > 0) ? min((float) $cfg['inv_max'], (float) $s['caps']['inv']) : 0.0;
		$mem['man_low'] = ($manInv > 0 && ($soc <= (float) $cfg['soc_min'] || ((int) $mem['man_low'] === 1 && $soc < (float) $cfg['soc_min'] + (float) $cfg['grey_floor_hyst']))) ? 1 : 0;
		$manFree = ($manInv > 0 && $greyWhy !== '' && $mem['man_low'] === 0);
		if ($manFree) {
			$greyWhy = '';
		} elseif ($manInv > 0 && $greyWhy !== '') {
			$greyWhy .= ' (réglage manuel de ' . round($manInv) . ' W suspendu : SOC mini de ' . round((float) $cfg['soc_min']) . ' %)';
		}

		// Garde des heures creuses de la nuit (question acceptée ou règle apprise, v0.19) : la maison prend EDF au tarif creux,
		// la batterie garde sa charge pour les heures pleines du lendemain
		$nightWhy = !empty($s['night_hold']) ? 'garde des heures creuses de la nuit : la maison prend EDF au tarif creux, la batterie garde sa charge pour les heures pleines' : '';

		// Prêt manuel au ballon (curseur de sa case) : un ORDRE tant que le ballon chauffe (voulu ON, ou allumé et qui tire de la puissance),
		// plus fort que les gardes ci-dessous (période grise, chauffe EDF, nuit) mais pas que celle de la Tesla. Dès que le ballon s'arrête
		// (thermostat atteint, ordre OFF), cette branche ne s'applique plus : la batterie reprend le pilotage d'avant.
		$loanW = 0.0;
		foreach ($cands as $e) {
			if ($e['type'] === 'ecs' && $e['mode'] === 'auto' && isset($e['loan_cap']) && is_numeric($e['loan_cap']) && (float) $e['loan_cap'] > 0
				&& $soc > (float) $cfg['soc_min'] // plancher : le plugin arrête lui-même le prêt au SOC mini (il n'écrit rien au Victron)
				&& ($e['_want'] || (!empty($e['is_on']) && (float) $e['power_real'] >= 100))) {
				$loanW = max($loanW, (float) $e['loan_cap']);
			}
		}
		$wantInv = (float) $cfg['inv_max'];
		$reasonInv = 'la Tesla ne charge plus : onduleur remis à sa valeur maximale';
		$invWhy = '';
		if ($teslaChargingAny && $loanW <= 0) {
			$wantInv = 0.0;
			$reasonInv = 'Tesla en charge : la batterie ne doit pas décharger (onduleur à 0 W)';
			$invWhy = $reasonInv;
		} elseif ($loanW > 0) {
			$wantInv = min((float) $cfg['inv_max'], $loanW);
			$reasonInv = 'prêt manuel au ballon : onduleur limité à ' . round($wantInv) . ' W';
			$invWhy = $reasonInv;
		} elseif ($ecsEdfWhy !== '' || $greyWhy !== '' || $nightWhy !== '') {
			$wantInv = 0.0;
			$reasonInv = ($ecsEdfWhy !== '') ? $ecsEdfWhy : (($greyWhy !== '') ? $greyWhy : $nightWhy);
			$invWhy = $reasonInv;
		} elseif ($manFree) {
			$wantInv = $manInv;
			$reasonInv = 'réglage manuel de l\'onduleur : ' . round($manInv) . ' W, plus fort que la garde de la batterie (jusqu\'au SOC mini de ' . round((float) $cfg['soc_min']) . ' %)';
		} elseif (($now - $mem['tesla_off_since']) < $cfg['inv_release_delay']) {
			$wantInv = $invCurrent; // arrêt trop récent : on attend
			$invWhy = isset($mem['inv_hold']) ? (string) $mem['inv_hold'] : ''; // la raison de la garde est gardée : c'est elle que donnera la remise au maximum
		} elseif (isset($mem['inv_hold']) && $mem['inv_hold'] !== '' && strpos((string) $mem['inv_hold'], 'Tesla') === false) {
			$reasonInv = 'fin de la garde de la batterie (' . trim(strtok((string) $mem['inv_hold'], ':')) . ') : onduleur remis à sa valeur maximale';
		}
		$mem['inv_hold'] = $invWhy;
		if (abs($wantInv - $invCurrent) >= 5) {
			$out['actions'][] = array('type' => 'inv_limit', 'value' => round($wantInv), 'reason' => $reasonInv);
		}

		// avis de la Tesla (teslasmartcharge régule seul) ; ceux des clims viennent du module (section 4)
		foreach ($equips as $e) {
			if ($e['type'] === 'tesla') {
				$avis[$e['id']] = array('verdict' => 'tesla', 'text' => self::teslaAvis($e, $out['actions'], $cfg, $prioEff, $teslaEq, $teslaRoom, $teslaHolds));
			}
		}

		/* ---------- 6. Alertes ---------- */
		if ($mem['inj_since'] > 0 && ($now - $mem['inj_since']) >= $cfg['inj_critical_hold']
			&& !($budget !== null && $injection <= $budget + $cfg['hoy_band']) && !$battStarts) {
			$out['alerts'][] = array('key' => 'injection', 'level' => 'critical',
				'message' => 'Injection critique : ' . round($injection) . ' W depuis ' . ($now - $mem['inj_since']) . ' s.');
		}
		if ($injection >= $cfg['inj_legal']) {
			$out['alerts'][] = array('key' => 'injection_legal', 'level' => 'critical',
				'message' => 'Injection ' . round($injection) . ' W : maximum légal (' . $cfg['inj_legal'] . ' W) atteint !');
		}

		// échéance du ballon : température nominale non atteinte à l'heure limite => OFF (voir wants) + alerte Discord, une fois par jour
		// (pas en vacances : le ballon y reste froid exprès tant que la batterie n'est pas pleine)
		foreach ($equips as $e) {
			if ($e['type'] !== 'ecs' || $e['mode'] !== 'auto' || !empty($e['force_edf'])) {
				continue;
			}
			$wt = (isset($e['water_temp']) && $e['water_temp'] !== null) ? $e['water_temp'] : null;
			$coldNow = ($wt === null) || ($wt < (isset($e['min_temp']) ? $e['min_temp'] : 50));
			if (!empty($e['done_today']) || !empty($e['hot_today'])) {
				continue; // déjà chauffé (ou chaud) aujourd'hui : rien à signaler, une seule chauffe par jour
			}
			if (!$vac && $coldNow && $minuteNow >= $cfg['ecs_deadline'] && $minuteNow < $cfg['ecs_deadline'] + 120) {
				$hcRunNow = !empty($e['is_on']) && !empty($s['hc_afternoon']);
				$end = (isset($s['hc_afternoon_end']) && is_numeric($s['hc_afternoon_end'])) ? self::hm((int) $s['hc_afternoon_end']) : '';
				$out['alerts'][] = array('key' => 'ecs_deadline_' . $e['id'], 'level' => 'critical', 'once' => true,
					'message' => 'Ballon « ' . $e['name'] . ' » : température nominale non atteinte à ' . self::hm($cfg['ecs_deadline'])
						. ' (eau à ' . ($wt === null ? '?' : round($wt, 1)) . ' °C). '
						. ($hcRunNow ? 'La chauffe continue jusqu\'au thermostat ou au retour en heures pleines' . ($end !== '' ? ' (' . $end . ')' : '') . '.' : 'Il ne chauffera plus qu\'au soleil aujourd\'hui.'));
			}
		}

		/* ---------- 7. Informations de synthèse ---------- */
		$decision = count($out['actions']) ? self::summarize($out['actions'], $climNames) : 'Aucune action (injection ' . round($injection) . ' W, soutirage ' . round($import) . ' W, SOC ' . round($soc) . ' %)';
		if (count($waiting)) {
			$decision .= ' — ' . implode(' ; ', $waiting);
		}
		if ($invWhy !== '') {
			$decision .= (strpos($invWhy, 'prêt manuel') === 0 ? ' — ' : ' — onduleur à 0 W : ') . $invWhy;
		}
		// plan du ballon (prévision Solcast) : affiché dès le matin, jusqu'à l'échéance
		$ecsPlan = '';
		if (isset($s['hc_afternoon_end']) && is_numeric($s['hc_afternoon_end']) && $minuteNow < $cfg['ecs_deadline']) {
			foreach ($equips as $e) {
				if ($e['type'] !== 'ecs' || $e['mode'] !== 'auto') {
					continue;
				}
				$wt = (isset($e['water_temp']) && is_numeric($e['water_temp'])) ? (float) $e['water_temp'] : null;
				$minT = isset($e['min_temp']) ? (float) $e['min_temp'] : 50;
				if (!empty($e['done_today']) || !empty($e['hot_today'])) {
					continue;
				}
				$p = self::ecsForecastPlan($e, $cfg, $s);
				if ($p !== null) {
					$ecsPlan = ($p['edf'] ? 'EDF en heure creuse : ' : '') . $p['why'];
				}
				break;
			}
		}
		$out['info'] = array(
			'ecs_plan'  => $ecsPlan,
			'injection' => round($injection),
			'import'    => round($import),
			'daytime'   => $daytime ? 1 : 0,
			'tesla_solar' => $teslaSolar ? 1 : 0,
			'tesla_holds' => $teslaHolds ? 1 : 0,
			'ecs_may_take' => $ecsMayTake ? 1 : 0,
			'instant'   => $instant ? 1 : 0,
			'desync'    => $desync ? 1 : 0,
			'batt_wait' => $battWait ? 1 : 0,
			'hoy_budget' => ($budget === null) ? 0 : round($budget),
			'night_projected' => round($projected),
			'wants_pending' => $wantsPending ? 1 : 0,
			'decision'  => $decision,
			'waiting'   => $waiting,
			'equips'    => $avis,
			'charge_level' => $cl,
			'clim' => ($climRes !== null) ? $climRes['state'] : array(),
			'clim_events' => ($climRes !== null) ? $climRes['events'] : array(),
		);
		// Équipements que le plugin fait consommer à l'instant, et d'où vient leur énergie (widget)
		$solarSrc = ($draw >= $cfg['batt_draw_off'] && $loan['ok']) ? 'batterie' : 'soleil';
		$flows = array();
		foreach ($cands as $e) {
			if ($e['mode'] !== 'auto' || !$e['_want'] || self::alreadyOff($out['actions'], $e['id'])) {
				continue;
			}
			$onNow = $e['is_on'] || self::alreadyOn($out['actions'], $e['id']);
			if ($onNow) {
				$flows[] = array('id' => (int) $e['id'], 'src' => ($e['_source'] === 'edf') ? 'edf' : $solarSrc);
			}
		}
		if ($climRes !== null) {
			foreach ($climRes['state'] as $id => $cs) {
				if (in_array($cs['state'], array('regul', 'rest'), true)) {
					$flows[] = array('id' => (int) $id, 'src' => $solarSrc);
				}
			}
		}
		foreach ($equips as $e) {
			if ($e['type'] === 'tesla' && $e['mode'] === 'auto' && !empty($e['active']) && (float) $e['power_real'] >= $cfg['tesla_min_w']) {
				$flows[] = array('id' => (int) $e['id'], 'src' => 'soleil');
			}
		}
		$mem['draw_cut'] = $drawCut;
		$out['info']['flows'] = $flows;
		$out['info']['loan'] = $loan['why'];
		$out['info']['grey'] = $mem['grey'];
		$out['info']['grey_proj'] = isset($mem['grey_proj']) ? $mem['grey_proj'] : null;
		$out['info']['inv_why'] = $invWhy;
		$out['mem'] = $mem;
		return $out;
	}

	/**
	 * Un équipement a-t-il besoin d'énergie, et de quelle source ?
	 * @return array want (bool), source ('solar'|'edf'|'forced'), why (texte)
	 */
	public static function wants(array $e, array $cfg, array $s, $daytime, $pv) {
		$no = function ($why) { return array('want' => false, 'source' => 'solar', 'why' => $why); };
		if ($e['mode'] === 'off') {
			return $no('équipement inactif (forcé OFF)');
		}
		if ($e['mode'] === 'on') {
			return array('want' => true, 'source' => 'forced', 'why' => 'forcé ON par l\'utilisateur');
		}

		if ($e['type'] === 'ecs') {
			$water = isset($e['water_temp']) ? $e['water_temp'] : null;
			$minT = isset($e['min_temp']) ? $e['min_temp'] : 50;
			$cold = ($water === null) || ($water < $minT);
			// une seule chauffe par jour : thermostat atteint, ou température minimale atteinte sans chauffe aujourd'hui (eau de la veille).
			// Une chauffe d'aujourd'hui coupée avant le thermostat (manque de soleil) reprend : au soleil dès l'éclaircie, sinon à l'HC.
			if (!empty($e['done_today'])) {
				return $no('ballon déjà chauffé aujourd\'hui (une seule chauffe par jour)');
			}
			$running = !empty($e['is_on']);
			// surplus solaire que le ballon peut réclamer (batterie et Tesla comprises si la réserve de nuit le permet), calculé par decide()
			$pot = isset($s['_potential']) ? (float) $s['_potential'] : 0.0;
			$solarEnough = $daytime && $pot >= $e['power_theo'] * $cfg['start_ratio'];
			// Règle : une chauffe en cours pendant l'heure creuse de l'après-midi n'est jamais coupée avant le thermostat
			// (ni par l'heure limite, ni par le délestage) ; seul le retour en heures pleines peut l'arrêter. Pas en vacances (pas d'EDF).
			$hcRun = $running && !empty($s['hc_afternoon']) && empty($s['vacation']);
			$hcEnd = isset($s['hc_afternoon_end']) && is_numeric($s['hc_afternoon_end']) ? self::hm((int) $s['hc_afternoon_end']) : '';
			// premier cycle après la fin de l'HC : une chauffe EDF pas finie s'arrête, sauf si le soleil la porte
			if ($running && empty($s['hc_afternoon']) && empty($s['vacation']) && empty($e['force_edf']) && isset($s['_ecs_edf_prev'][(string) $e['id']])) {
				// le soleil porte déjà la chauffe : ni soutirage, ni décharge de la batterie au-delà du seuil de délestage
				$tol = (float) $cfg['imp_off'];
				if ($daytime && (float) $s['grid'] <= $tol && (float) $s['batt'] >= -$tol) {
					return array('want' => true, 'source' => 'solar', 'why' => 'retour en heures pleines : la chauffe continue sur le soleil');
				}
				return $no('retour en heures pleines' . ($hcEnd !== '' ? ' (fin des heures creuses à ' . $hcEnd . ')' : '')
					. ' : chauffe arrêtée avant le thermostat, eau à ' . ($water === null ? '?' : $water) . ' °C');
			}
			// chauffe d'aujourd'hui interrompue avant le thermostat (manque de soleil, retour en heures pleines) : elle reprendra
			$resume = !$running && !empty($e['hot_today']) && !empty($e['ran_today']);
			if (!empty($e['hot_today']) && !$resume) {
				if ($running) {
					// chauffe EDF en cours (HC d'après-midi, ou complément validé) : elle reste une chauffe EDF jusqu'au thermostat.
					// Repassée « solaire », elle levait la garde de l'onduleur (la batterie chauffait le ballon) puis était coupée
					// faute de soleil ou de batterie, avant le thermostat.
					$edfRun = !empty($e['force_edf']) || $hcRun;
					if ($edfRun) {
						return array('want' => true, 'source' => 'edf', 'why' => 'chauffe EDF : ' . $minT . ' °C atteints, on la laisse finir jusqu\'au thermostat');
					}
					return array('want' => true, 'source' => 'solar', 'why' => 'ballon : température atteinte, on le laisse finir jusqu\'à son thermostat');
				}
				return $no('ballon : ' . $minT . ' °C atteints aujourd\'hui, une seule chauffe par jour');
			}
			// vacances : la batterie d'abord ; à 100 %, le ballon chauffe (à toute heure) sur la batterie et le soleil, jusqu'à son thermostat
			// ou jusqu'à la réserve de nuit ; il ne repart qu'avec la batterie de nouveau pleine
			if (!empty($s['vacation'])) {
				$vsoc = (float) $s['soc'];
				$vjauge = max((float) $cfg['night_reserve'], isset($cfg['ecs_loan_min_soc']) ? (float) $cfg['ecs_loan_min_soc'] : 0.0);
				if (!empty($e['is_on']) && $vsoc > $vjauge) {
					return array('want' => true, 'source' => 'solar', 'why' => 'vacances : le ballon chauffe sur la batterie et le soleil (SOC ' . round($vsoc) . ' % au-dessus de la réserve de ' . round($vjauge) . ' %)');
				}
				if ($vsoc >= (float) $cfg['batt_target'] - 0.5) {
					return array('want' => true, 'source' => 'solar', 'why' => 'vacances : batterie pleine, le ballon chauffe');
				}
				return $no('vacances : la batterie se charge d\'abord (' . round($vsoc) . ' % sur ' . round((float) $cfg['batt_target']) . ' %)');
			}
			// besoin EDF validé par l'utilisateur (réponse Discord) ou chauffe en HC de l'après-midi
			if (!empty($e['force_edf'])) {
				return array('want' => true, 'source' => 'edf', 'why' => 'complément EDF validé par l\'utilisateur');
			}
			// échéance : température nominale non atteinte à l'heure limite => decide() alerte ; ensuite plus de chauffe EDF lancée,
			// le ballon ne chauffe plus qu'au soleil (à n'importe quelle heure de jour). Une chauffe en cours pendant l'heure creuse
			// va, elle, jusqu'au thermostat ou au retour en heures pleines.
			if ($cold && isset($s['minute']) && (int) $s['minute'] >= $cfg['ecs_deadline'] && !$hcRun) {
				if ($daytime) {
					return array('want' => true, 'source' => 'solar', 'why' => 'après l\'heure limite (' . self::hm($cfg['ecs_deadline']) . ') : chauffe au soleil seulement, eau à ' . ($water === null ? '?' : $water) . ' °C');
				}
				return $no('ballon : température nominale non atteinte à ' . self::hm($cfg['ecs_deadline']) . ', pas de soleil');
			}
			// HC d'après-midi.
			//  - avec la prévision Solcast : EDF seulement si le soleil prévu d'ici l'échéance ne suffira pas, ou à l'heure limite
			//    qui permet encore de finir sur EDF ; sinon on attend le soleil (le ballon reste délestable) ;
			//  - sans prévision : EDF dès que le soleil du moment ne suffit pas.
			// Une fois lancé sur EDF, on laisse chauffer jusqu'à ce que son thermostat coupe (la consommation retombe à zéro => "terminé").
			if (!empty($s['hc_afternoon']) && ($cold || $running || $resume)) {
				if ($resume && !$cold) {
					// reprise d'une chauffe interrompue (eau déjà au minimum) : au pire à l'heure creuse, jusqu'au thermostat
					if ($solarEnough) {
						return array('want' => true, 'source' => 'solar', 'why' => 'reprise de la chauffe interrompue (thermostat pas atteint), au soleil');
					}
					return array('want' => true, 'source' => 'edf', 'why' => 'heure creuse de l\'après-midi : reprise de la chauffe interrompue (thermostat pas atteint), eau à ' . ($water === null ? '?' : $water) . ' °C');
				}
				if ($running && isset($s['_ecs_edf'][(string) $e['id']])) {
					return array('want' => true, 'source' => 'edf', 'why' => 'heure creuse de l\'après-midi : chauffe EDF lancée, on laisse finir jusqu\'au thermostat');
				}
				if ($hcRun) {
					// chauffe commencée au soleil : pendant l'HC elle n'est plus délestable, elle finit au thermostat
					return array('want' => true, 'source' => 'edf', 'why' => 'heure creuse de l\'après-midi : chauffe en cours, on la laisse finir jusqu\'au thermostat');
				}
				$plan = self::ecsForecastPlan($e, $cfg, $s);
				if ($plan === null) {
					if (!$solarEnough) {
						return array('want' => true, 'source' => 'edf', 'why' => 'heure creuse de l\'après-midi, soleil insuffisant, eau à ' . ($water === null ? '?' : $water) . ' °C');
					}
				} elseif ($plan['edf']) {
					return array('want' => true, 'source' => 'edf', 'why' => 'heure creuse de l\'après-midi, ' . $plan['why'] . ', eau à ' . ($water === null ? '?' : $water) . ' °C');
				} elseif ($solarEnough || $running) {
					return array('want' => true, 'source' => 'solar', 'why' => 'ballon : soleil ; ' . $plan['why']);
				} else {
					return $no('ballon : attend le soleil prévu (' . $plan['why'] . ')');
				}
			}
			if ($daytime) {
				return array('want' => true, 'source' => 'solar', 'why' => $resume ? 'reprise de la chauffe interrompue (thermostat pas atteint), au soleil' : 'ballon : puits d\'énergie solaire');
			}
			return $no('ballon : pas de soleil ni d\'heure creuse d\'après-midi');
		}

		// consommateur simple (radiateur) : chauffer seulement en journée, avec le soleil
		if (!$daytime) {
			return $no('pas de soleil');
		}
		if (empty($e['season_heat'])) {
			return $no('saison : pas de chauffage');
		}
		if (!empty($e['window_open'])) {
			return $no('fenêtre ouverte');
		}
		if (!isset($e['temp']) || $e['temp'] === null) {
			return $no('température de pièce inconnue');
		}
		$limit = $e['target'] + (isset($e['boost']) ? $e['boost'] : 0);
		if ($e['temp'] < $limit) {
			return array('want' => true, 'source' => 'solar',
				'why' => 'pièce à ' . $e['temp'] . ' °C < ' . $limit . ' °C (consigne ' . $e['target'] . ' + boost solaire)');
		}
		return $no('pièce à ' . $e['temp'] . ' °C ≥ ' . $limit . ' °C');
	}

	/**
	 * Énergie (kWh) qu'il faut encore au ballon pour atteindre la coupure de son thermostat :
	 * le besoin appris (need_kwh, calculé côté Jeedom à partir des chauffes passées) s'il est connu,
	 * sinon le calcul physique litres x 1,163 x écart à la température nominale (pertes ignorées).
	 */
	public static function ecsNeed(array $e, array $cfg) {
		if (isset($e['need_kwh']) && is_numeric($e['need_kwh'])) {
			return max(0.0, (float) $e['need_kwh']);
		}
		$wt = (isset($e['water_temp']) && is_numeric($e['water_temp'])) ? (float) $e['water_temp'] : 20.0;
		return max(0.0, (float) $cfg['ecs_liters'] * 1.163 * ((float) $cfg['ecs_nominal'] - $wt) / 1000);
	}

	/**
	 * Besoin restant du ballon d'après ses chauffes complètes passées (échantillons kwh, t0 = eau au départ, t1 = eau à la coupure).
	 * Échantillons ignorés : moins de 0,3 kWh, ou moins de 5 °C d'écart quand les deux températures sont connues.
	 *  - eau connue et au moins 3 échantillons avec températures : médiane(kWh/°C) x (médiane(coupure) - eau maintenant) ;
	 *  - sinon, au moins 3 échantillons : médiane(kWh) - énergie déjà fournie aujourd'hui ;
	 *  - sinon : null (le calcul physique s'applique).
	 */
	public static function ecsLearnedNeed(array $samples, $waterNow, $energyToday) {
		$withT = array();
		$all = array();
		foreach ($samples as $sm) {
			$kwh = isset($sm['kwh']) && is_numeric($sm['kwh']) ? (float) $sm['kwh'] : 0.0;
			if ($kwh < 0.3) {
				continue;
			}
			$t0 = (isset($sm['t0']) && is_numeric($sm['t0'])) ? (float) $sm['t0'] : null;
			$t1 = (isset($sm['t1']) && is_numeric($sm['t1'])) ? (float) $sm['t1'] : null;
			if ($t0 !== null && $t1 !== null) {
				if ($t1 - $t0 < 5) {
					continue;
				}
				$withT[] = array('ratio' => $kwh / ($t1 - $t0), 't1' => $t1);
			}
			$all[] = $kwh;
		}
		if ($waterNow !== null && is_numeric($waterNow) && count($withT) >= 3) {
			$ratio = self::median(array_column($withT, 'ratio'));
			$cut = self::median(array_column($withT, 't1'));
			return max(0.0, $ratio * ($cut - (float) $waterNow));
		}
		if (count($all) >= 3) {
			return max(0.0, self::median($all) - max(0.0, (float) $energyToday));
		}
		return null;
	}

	/**
	 * Maximum du jour de l'eau du ballon (voyant du widget), texte « AAAAMMJJ;max » (jamais du JSON dans la configuration).
	 * Compté à partir de 6 h, ou pendant une chauffe : à minuit l'eau peut encore être chaude de la veille (même règle que
	 * « température atteinte aujourd'hui »). Un nouveau jour repart de zéro ; une sonde illisible ne change rien.
	 */
	public static function ecsDayMax($_prev, $_now, $_water, $_heating) {
		$day = date('Ymd', $_now);
		$max = self::ecsDayMaxValue($_prev, $_now);
		if (is_numeric($_water) && ((int) date('G', $_now) >= 6 || $_heating)) {
			$max = ($max === null) ? (float) $_water : max($max, (float) $_water);
		}
		return $day . ';' . ($max === null ? '' : (string) round($max, 1));
	}

	/** Maximum du jour lu dans le texte de ecsDayMax (null : rien aujourd'hui). */
	public static function ecsDayMaxValue($_text, $_now) {
		$p = explode(';', (string) $_text);
		if (count($p) !== 2 || $p[0] !== date('Ymd', $_now) || !is_numeric($p[1])) {
			return null;
		}
		return (float) $p[1];
	}

	/**
	 * Parts de la puissance du ballon par source à cet instant : le solaire d'abord (plafonné à la consommation du ballon), puis la décharge
	 * de la batterie, EDF est le reste. La somme des parts fait toujours la puissance du ballon. Estimation par attribution, pas une mesure.
	 * @param mixed $power puissance du ballon (W), $pv production solaire (W), $batt batterie (W, > 0 = charge, < 0 = décharge ; inconnue = 0)
	 * @return array|null sol, bat, edf (W) ; null si le ballon ne chauffe pas ou si la production solaire est inconnue
	 */
	public static function ecsLive($power, $pv, $batt) {
		if (!is_numeric($power) || (float) $power <= 0 || $pv === null || !is_numeric($pv)) {
			return null;
		}
		$p = (float) $power;
		$sol = min($p, max(0.0, (float) $pv));
		$bat = min($p - $sol, (is_numeric($batt) && (float) $batt < 0) ? -(float) $batt : 0.0);
		return array('sol' => $sol, 'bat' => $bat, 'edf' => $p - $sol - $bat);
	}

	/**
	 * Parts par source de plusieurs équipements servis dans l'ordre donné : le solaire disponible se partage d'abord, puis la décharge de la
	 * batterie, EDF complète. Une source n'est jamais comptée deux fois. Estimation par attribution, pas une mesure.
	 * @param array $powers puissances (W) dans l'ordre de service ; une valeur nulle ou illisible compte pour 0
	 * @param mixed $pv production solaire (W), $batt batterie (W, < 0 = décharge ; inconnue = 0)
	 * @return array|null une entrée sol, bat, edf (W) par puissance, dans le même ordre ; null si la production solaire est inconnue
	 */
	public static function flowShares(array $powers, $pv, $batt) {
		if ($pv === null || !is_numeric($pv)) {
			return null;
		}
		$poolS = max(0.0, (float) $pv);
		$poolB = (is_numeric($batt) && (float) $batt < 0) ? -(float) $batt : 0.0;
		$out = array();
		foreach ($powers as $p) {
			$p = (is_numeric($p) && (float) $p > 0) ? (float) $p : 0.0;
			$sol = min($p, $poolS);
			$poolS -= $sol;
			$bat = min($p - $sol, $poolB);
			$poolB -= $bat;
			$out[] = array('sol' => $sol, 'bat' => $bat, 'edf' => $p - $sol - $bat);
		}
		return $out;
	}

	/** Mêmes parts que ecsLive, en proportion de la puissance du ballon (0 à 1) : edf et bat, le solaire est le reste. Null comme ecsLive. */
	public static function ecsSplit($power, $pv, $batt) {
		$l = self::ecsLive($power, $pv, $batt);
		return ($l === null) ? null : array('edf' => $l['edf'] / (float) $power, 'bat' => $l['bat'] / (float) $power);
	}

	/**
	 * Énergie fournie au ballon aujourd'hui, cumulée cycle après cycle pendant qu'il chauffe (puissance > seuil de consommation nulle),
	 * quelle que soit la source ; une chauffe interrompue (délestage) puis reprise s'additionne. Un trou entre deux relevés compte
	 * 120 s au plus. t0 = température de l'eau au début de la première chauffe du jour, ts = heure de ce début.
	 * Chaque ajout est réparti entre sol, edf et bat selon $split (voir ecsSplit) ; sans répartition il va dans unk. Nouveau jour : repart de zéro.
	 * @param array $prev état précédent (d = jour Ymd, kwh, t0, ts, sol, edf, bat, unk, t = horodatage du relevé)
	 * @param array|null $split edf, bat : parts de la puissance de ce relevé
	 * @return array nouvel état (d, kwh, t0, ts, sol, edf, bat, unk, t)
	 */
	public static function ecsEnergyStep(array $prev, $now, $date, $power, $zero, $water, $counter = null, $split = null) {
		$same = isset($prev['d'], $prev['kwh'], $prev['t']) && (string) $prev['d'] === (string) $date;
		$num = function ($k) use ($prev, $same) {
			return ($same && isset($prev[$k]) && is_numeric($prev[$k])) ? (float) $prev[$k] : 0.0;
		};
		$st = $same
			? array('d' => (string) $date, 'kwh' => (float) $prev['kwh'], 't0' => (isset($prev['t0']) && is_numeric($prev['t0'])) ? (float) $prev['t0'] : null, 't' => (int) $prev['t'])
			: array('d' => (string) $date, 'kwh' => 0.0, 't0' => null, 't' => (int) $now);
		$st['ts'] = ($same && isset($prev['ts']) && is_numeric($prev['ts'])) ? (int) $prev['ts'] : null;
		foreach (array('sol', 'edf', 'bat', 'unk') as $k) {
			$st[$k] = $num($k);
		}
		$before = $st['kwh'];
		$hasCounter = ($counter !== null && is_numeric($counter));
		// dernier relevé du compteur gardé d'un cycle à l'autre (même d'un jour à l'autre : c'est le point de départ du jour)
		if (isset($prev['c']) && is_numeric($prev['c'])) {
			$st['c'] = (float) $prev['c'];
		}
		$delta = 0.0;
		if ($hasCounter) {
			// compteur en kWh (fiable) : l'énergie est sa variation ; une baisse est une remise à zéro (compteur du jour)
			if ($same && isset($prev['c']) && is_numeric($prev['c'])) {
				$delta = ((float) $counter >= (float) $prev['c']) ? (float) $counter - (float) $prev['c'] : (float) $counter;
				$st['kwh'] += $delta;
			}
			$st['c'] = (float) $counter;
		}
		$heating = is_numeric($power) && (float) $power > (float) $zero;
		if ($heating && !$hasCounter && $same) {
			$st['kwh'] += (float) $power * min(120, max(0, (int) $now - $st['t'])) / 3600000;
		}
		if (($heating || $delta > 0) && $st['t0'] === null && is_numeric($water)) {
			$st['t0'] = (float) $water;
		}
		if (($heating || $delta > 0) && $st['ts'] === null) {
			$st['ts'] = (int) $now;
		}
		$added = $st['kwh'] - $before;
		if ($added > 0) {
			if (is_array($split) && isset($split['edf'], $split['bat'])) {
				$e = min(1.0, max(0.0, (float) $split['edf']));
				$b = min(1.0 - $e, max(0.0, (float) $split['bat']));
				$st['edf'] += $added * $e;
				$st['bat'] += $added * $b;
				$st['sol'] += $added * (1.0 - $e - $b);
			} else {
				$st['unk'] += $added;
			}
		}
		$st['t'] = (int) $now;
		return $st;
	}

	/** Échantillons du ballon au format texte « kwh|t0|t1;... » (champ vide si inconnu) : jamais du JSON dans la configuration Jeedom. */
	public static function ecsSamplesParse($text) {
		$out = array();
		foreach (explode(';', (string) $text) as $part) {
			$f = explode('|', trim($part));
			if (count($f) !== 3 || !is_numeric($f[0])) {
				continue;
			}
			$out[] = array('kwh' => (float) $f[0], 't0' => is_numeric($f[1]) ? (float) $f[1] : null, 't1' => is_numeric($f[2]) ? (float) $f[2] : null);
		}
		return $out;
	}

	/** Ajoute un échantillon et garde les 10 derniers. */
	public static function ecsSamplesAdd($text, $kwh, $t0, $t1) {
		$list = self::ecsSamplesParse($text);
		$list[] = array('kwh' => (float) $kwh, 't0' => is_numeric($t0) ? (float) $t0 : null, 't1' => is_numeric($t1) ? (float) $t1 : null);
		$list = array_slice($list, -10);
		$parts = array();
		foreach ($list as $sm) {
			$parts[] = round($sm['kwh'], 3) . '|' . ($sm['t0'] === null ? '' : round($sm['t0'], 1)) . '|' . ($sm['t1'] === null ? '' : round($sm['t1'], 1));
		}
		return implode(';', $parts);
	}

	/* ***************************** Rendement de la batterie ****************************** */

	/** √η : part gardée à la charge, et à la décharge (même perte supposée des deux côtés). η borné à [0,5 ; 1]. */
	public static function effCharge(array $cfg) {
		$eta = (isset($cfg['batt_eff']) && is_numeric($cfg['batt_eff'])) ? (float) $cfg['batt_eff'] : (float) self::DEFAULTS['batt_eff'];
		return sqrt(max(0.5, min(1.0, $eta)));
	}

	/**
	 * Rendement aller-retour d'une journée, d'après les compteurs du jour (kWh chargés C, déchargés D) et le SOC de début et de fin.
	 * Avec x = √η : C·x − D/x = ΔE (énergie gagnée par la batterie). Jour rejeté (null) : capacité inconnue, moins de 2 kWh chargés,
	 * SOC qui a bougé de plus de 10 points (mesure trop sensible à l'erreur du SOC), ou résultat aberrant (hors [50 % ; 110 %]).
	 */
	public static function battEffDay($c, $d, $soc0, $soc1, $capKwh) {
		$c = (float) $c;
		$d = (float) $d;
		$cap = (float) $capKwh;
		if ($cap <= 0 || $c < 2 || $d < 0 || abs((float) $soc1 - (float) $soc0) > 10) {
			return null;
		}
		$dE = ((float) $soc1 - (float) $soc0) / 100 * $cap;
		$x = ($dE + sqrt($dE * $dE + 4 * $c * $d)) / (2 * $c);
		$eta = $x * $x;
		return ($eta < 0.5 || $eta > 1.1) ? null : $eta;
	}

	/**
	 * Suivi des compteurs du jour (kWh chargés / déchargés, remis à zéro à minuit) pour mesurer le rendement.
	 * Au premier relevé d'un nouveau jour, la journée précédente est fermée : son rendement est calculé si son dernier relevé
	 * date de moins de 30 min avant minuit (sinon les compteurs n'ont pas été lus jusqu'au bout : journée rejetée).
	 * @param array $prev état précédent (day, soc0, c, dis, soc1, t) ou vide
	 * @param int $dayStart horodatage de 00:00 du jour courant
	 * @param float|null $c,$d compteurs du jour (null = illisible : dernière valeur gardée)
	 * @return array state (nouvel état), closed (journée fermée ou null), eff (rendement ou null), why (raison d'un rejet)
	 */
	public static function battEffStep(array $prev, $now, $date, $dayStart, $c, $d, $soc, $capKwh) {
		$out = array('state' => $prev, 'closed' => null, 'eff' => null, 'why' => '');
		if (!isset($prev['day']) || $prev['day'] !== (string) $date) {
			if (isset($prev['day'])) {
				$out['closed'] = $prev;
				if ((int) $prev['t'] < (int) $dayStart - 1800) {
					$out['why'] = 'dernier relevé plus de 30 min avant minuit';
				} else {
					$out['eff'] = self::battEffDay($prev['c'], $prev['dis'], $prev['soc0'], $prev['soc1'], $capKwh);
					if ($out['eff'] === null) {
						$out['why'] = 'journée non mesurable (moins de 2 kWh chargés, SOC trop changeant ou valeur aberrante)';
					}
				}
			}
			$out['state'] = array('day' => (string) $date, 'soc0' => (float) $soc, 'c' => is_numeric($c) ? (float) $c : 0.0,
				'dis' => is_numeric($d) ? (float) $d : 0.0, 'soc1' => (float) $soc, 't' => (int) $now);
			return $out;
		}
		if (is_numeric($c)) {
			$out['state']['c'] = (float) $c;
		}
		if (is_numeric($d)) {
			$out['state']['dis'] = (float) $d;
		}
		$out['state']['soc1'] = (float) $soc;
		$out['state']['t'] = (int) $now;
		return $out;
	}

	/** Historique des rendements au format texte « 0.861;0.842 » : valeurs hors ]0 ; 1,2] ignorées. */
	public static function battEffParse($text) {
		$out = array();
		foreach (explode(';', (string) $text) as $part) {
			$part = trim($part);
			if (is_numeric($part) && (float) $part > 0 && (float) $part <= 1.2) {
				$out[] = (float) $part;
			}
		}
		return $out;
	}

	/** Ajoute un rendement et garde les 14 derniers. */
	public static function battEffAdd($text, $eff) {
		$list = self::battEffParse($text);
		$list[] = (float) $eff;
		$list = array_slice($list, -14);
		return implode(';', array_map(function ($v) { return sprintf('%.3f', $v); }, $list));
	}

	/**
	 * Rendement utilisé : médiane des mesures dès 3 jours retenus (bornée à [70 % ; 98 %]), sinon le réglage en % (85 si illisible).
	 * @return array eff (0-1), n (nombre de mesures), origin ('measured'|'default')
	 */
	public static function battEffEffective(array $samples, $defaultPct) {
		$n = count($samples);
		if ($n >= 3) {
			return array('eff' => max(0.70, min(0.98, self::median($samples))), 'n' => $n, 'origin' => 'measured');
		}
		$pct = (is_numeric($defaultPct) && (float) $defaultPct >= 50 && (float) $defaultPct <= 100) ? (float) $defaultPct : 85.0;
		return array('eff' => max(0.5, min(1.0, $pct / 100)), 'n' => $n, 'origin' => 'default');
	}

	/** Consommation de la maison (hors équipements) pendant une fraction de l'heure $h : habitudes du jour, sinon le talon. */
	private static function consKwh(array $s, array $cfg, $h, $frac) {
		$v = (isset($s['cons_hourly']) && is_array($s['cons_hourly']) && isset($s['cons_hourly'][(int) $h])) ? $s['cons_hourly'][(int) $h] : null;
		return (is_numeric($v) ? (float) $v : (float) $cfg['talon'] / 1000) * $frac;
	}

	/** Consommation de la maison (hors équipements) entre deux minutes du jour (kWh). */
	private static function consBetween(array $s, array $cfg, $fromMin, $toMin) {
		$sum = 0.0;
		for ($h = (int) floor($fromMin / 60); $h < 24 && $h * 60 < $toMin; $h++) {
			$overlap = min($toMin, ($h + 1) * 60) - max($fromMin, $h * 60);
			if ($overlap > 0) {
				$sum += self::consKwh($s, $cfg, $h, $overlap / 60);
			}
		}
		return $sum;
	}

	private static function median(array $values) {
		sort($values);
		$n = count($values);
		if ($n === 0) {
			return 0.0;
		}
		return ($n % 2) ? (float) $values[intdiv($n, 2)] : ((float) $values[$n / 2 - 1] + (float) $values[$n / 2]) / 2;
	}

	/** Rapport scénario pessimiste / normal de Solcast (« J+0 avec plus de nuages » / « J+0 »), borné à [0 ; 1] ; 1 s'il est inconnu. */
	private static function cloudRatio(array $s) {
		$normal = isset($s['forecast_kwh']) ? $s['forecast_kwh'] : null;
		$low = isset($s['forecast_low_kwh']) ? $s['forecast_low_kwh'] : null;
		return (is_numeric($normal) && is_numeric($low) && (float) $normal > 0) ? min(1.0, max(0.0, (float) $low / (float) $normal)) : 1.0;
	}

	/**
	 * SOC prévu à l'heure du soir si la batterie charge au plus à $levelW, d'après la prévision Solcast horaire pessimiste.
	 * @return float|null null sans prévision horaire
	 */
	public static function projectEvening(array $s, array $cfg, array $equips, $levelW) {
		$sim = self::eveningSim($s, $cfg, $equips, $levelW);
		return ($sim === null) ? null : $sim['soc'];
	}

	/**
	 * Simulation jusqu'à l'heure du soir, d'après la prévision Solcast horaire pessimiste.
	 * Heure par heure (au prorata de l'heure en cours) : net = soleil - talon ; le ballon est servi d'abord (puissance théorique,
	 * dans la limite de son besoin restant) ; la batterie prend min(net, niveau) avec ses pertes, ou fournit le manque quand le net
	 * est négatif. Est « perdu » le soleil que ni la maison, ni le ballon, ni la batterie ne prennent : la part au-dessus du niveau
	 * de charge, et ce qui dépasserait la cible de la batterie (ramené côté maison).
	 * @return array|null soc (%), lost (kWh) ; null sans prévision horaire
	 */
	public static function eveningSim(array $s, array $cfg, array $equips, $levelW) {
		if (!isset($s['forecast_hourly']) || !is_array($s['forecast_hourly'])) {
			return null;
		}
		$minute = isset($s['minute']) ? (int) $s['minute'] : 0;
		$end = (int) $cfg['evening'];
		$ratio = self::cloudRatio($s);
		$cap = max(1.0, (float) $cfg['batt_kwh']);
		$target = (float) $cfg['batt_target'];
		$soc = (float) $s['soc'];
		$eff = self::effCharge($cfg);
		$lost = 0.0;
		$ecs = array();
		foreach ($equips as $e) {
			if ($e['type'] !== 'ecs' || $e['mode'] !== 'auto' || !empty($e['force_edf'])) {
				continue;
			}
			$wt = (isset($e['water_temp']) && is_numeric($e['water_temp'])) ? (float) $e['water_temp'] : 20.0;
			if (!empty($e['done_today']) || !empty($e['hot_today'])) {
				continue; // déjà chauffé pour la journée
			}
			// prêt manuel (curseur de la case) : tant que le ballon chauffe, la batterie le sert jusqu'à ce plafond (kW)
			$loanKw = (isset($e['loan_cap']) && is_numeric($e['loan_cap']) && (float) $e['loan_cap'] > 0 && (!empty($e['is_on']) || (float) $e['power_real'] >= 100))
				? (float) $e['loan_cap'] / 1000 : 0.0;
			$ecs[] = array('kw' => max(0.0, (float) $e['power_theo']) / 1000, 'need' => self::ecsNeed($e, $cfg), 'loan' => $loanKw);
		}
		for ($h = (int) floor($minute / 60); $h < 24 && $h * 60 < $end; $h++) {
			$overlap = min($end, ($h + 1) * 60) - max($minute, $h * 60);
			if ($overlap <= 0) {
				continue;
			}
			$frac = $overlap / 60;
			$v = isset($s['forecast_hourly'][$h]) ? $s['forecast_hourly'][$h] : null;
			$net = (is_numeric($v) ? (float) $v * $ratio * $frac : 0.0) - self::consKwh($s, $cfg, $h, $frac);
			foreach ($ecs as $i => $b) {
				if ($net <= 0 && $b['loan'] <= 0) {
					continue;
				}
				$take = max(0.0, min($net, $b['kw'] * $frac, $b['need']));
				$ecs[$i]['need'] -= $take;
				$net -= $take;
				if ($b['loan'] > 0 && $ecs[$i]['need'] > 0) {
					// prêt manuel : la chauffe continue sans le soleil, la batterie fournit jusqu'au plafond, EDF complète
					$rest = max(0.0, min($ecs[$i]['need'], $b['kw'] * $frac - $take));
					// ... jusqu'au SOC mini : en dessous, le plugin arrête le prêt
					$room = max(0.0, ($soc - (float) $cfg['soc_min']) / 100 * $cap * $eff);
					$net -= min($rest, $b['loan'] * $frac, $room);
					$ecs[$i]['need'] -= $rest;
				}
			}
			if ($net > 0) {
				$bat = min($net, (float) $levelW / 1000 * $frac);
				$lost += $net - $bat;
				$next = $soc + $bat * $eff / $cap * 100;
				// ce que la batterie ne peut plus prendre au-delà de sa cible, ramené côté maison
				$lost += max(0.0, $next - max($soc, $target)) / 100 * $cap / $eff;
				$soc = min($target, $next);
			} else {
				$soc = $soc + $net / $eff / $cap * 100;
			}
		}
		return array('soc' => $soc, 'lost' => $lost);
	}

	/** Soleil qui serait perdu d'ici le soir (kWh), batterie chargeant à fond ; null sans prévision horaire. */
	public static function lostBeforeEvening(array $s, array $cfg, array $equips) {
		$sim = self::eveningSim($s, $cfg, $equips, (float) $cfg['charge_max']);
		return ($sim === null) ? null : $sim['lost'];
	}

	/**
	 * Coupures du relais du ballon par autre chose que le plugin (scénario, thermostat externe, module du relais) : le relais
	 * passe d'allumé à éteint sans que le dernier ordre du plugin soit un « off » de moins d'une minute, l'eau déjà au minimum.
	 * Trois en 10 minutes : la chauffe est considérée finie pour la journée (le plugin arrête de le rallumer).
	 * @param array $_mem état d'avant : on (relais au cycle précédent), cuts (horodatages des coupures)
	 * @param array|null $_lastOrder dernier ordre du plugin à ce ballon : cmd, t
	 * @return array mem, cut (coupure extérieure à ce cycle), n (coupures dans les 10 minutes), done
	 */
	public static function ecsCutWatch(array $_mem, $_isOn, $_lastOrder, $_water, $_minTemp, $_now) {
		$cuts = array();
		foreach ((isset($_mem['cuts']) && is_array($_mem['cuts'])) ? $_mem['cuts'] : array() as $c) {
			if (is_numeric($c) && ((int) $_now - (int) $c) < 600) {
				$cuts[] = (int) $c;
			}
		}
		$cut = false;
		$wasOn = isset($_mem['on']) && $_mem['on'] === true;
		if ($wasOn && !$_isOn) {
			$byPlugin = is_array($_lastOrder) && isset($_lastOrder['cmd'], $_lastOrder['t']) && $_lastOrder['cmd'] === 'off' && ((int) $_now - (int) $_lastOrder['t']) < 60;
			if (!$byPlugin && $_water !== null && is_numeric($_water) && (float) $_water >= (float) $_minTemp) {
				$cut = true;
				$cuts[] = (int) $_now;
			}
		}
		return array('mem' => array('on' => (bool) $_isOn, 'cuts' => $cuts), 'cut' => $cut, 'n' => count($cuts), 'done' => $cut && count($cuts) >= 3);
	}

	/** Attente (s) avant de répéter un ordre pas encore obéi, selon le nombre d'envois ; au-delà : 5 min. */
	const ORDER_WAIT = array(1 => 20, 2 => 30, 3 => 60, 4 => 120);

	/**
	 * Suivi d'un ordre marche / arrêt jusqu'à ce que l'état relu du relais lui obéisse : répétitions espacées, relais muet signalé
	 * une fois, changement venu d'ailleurs (scénario, bouton) noté. Réservé aux équipements dont une commande donne l'état.
	 * @param array $_mem mémoire de l'équipement : on (état précédent), cmd, t0, last, n, dead (ordre en attente)
	 * @param string|null $_want ordre voulu par le moteur dans ce cycle : on, off ou null
	 * @param array|null $_lastOrder dernier ordre vraiment envoyé à l'équipement : cmd, t
	 * @return array mem, send (envoyer l'ordre de ce cycle), events : obei (cmd, s, n), ignore (cmd, s, n), externe (cmd)
	 */
	public static function orderWatch(array $_mem, $_want, $_isOn, $_lastOrder, $_now) {
		$isOn = (bool) $_isOn;
		$now = (int) $_now;
		$events = array();
		$pend = (isset($_mem['cmd'], $_mem['t0'], $_mem['last'], $_mem['n'])) ? $_mem : null;
		$state = $isOn ? 'on' : 'off';
		if (isset($_mem['on']) && (bool) $_mem['on'] !== $isOn && ($pend === null || $pend['cmd'] !== $state)) {
			$ours = is_array($_lastOrder) && isset($_lastOrder['cmd'], $_lastOrder['t']) && $_lastOrder['cmd'] === $state && ($now - (int) $_lastOrder['t']) < 60;
			if (!$ours) {
				$events[] = array('k' => 'externe', 'cmd' => $state);
			}
		}
		if ($pend !== null) {
			if ($pend['cmd'] === $state) {
				$events[] = array('k' => 'obei', 'cmd' => $state, 's' => $now - (int) $pend['t0'], 'n' => (int) $pend['n']);
				$pend = null;
			} elseif (($_want !== null && $_want !== $pend['cmd']) || ($_want === null && ($now - (int) $pend['last']) >= 120 && empty($pend['dead']))
				|| ($now - (int) $pend['last']) >= 900) {
				$pend = null; // ordre contraire, ou plus demandé par le moteur : oublié
			}
		}
		$send = false;
		if ($_want !== null && $_want !== $state) {
			if ($pend === null) {
				$pend = array('cmd' => $_want, 't0' => $now, 'last' => $now, 'n' => 1);
				$send = true;
			} elseif (($now - (int) $pend['last']) >= (isset(self::ORDER_WAIT[(int) $pend['n']]) ? self::ORDER_WAIT[(int) $pend['n']] : 300)) {
				$pend['last'] = $now;
				$pend['n'] = (int) $pend['n'] + 1;
				$send = true;
			}
		}
		if ($pend !== null && empty($pend['dead']) && (int) $pend['n'] >= 3 && ($now - (int) $pend['t0']) >= 60) {
			$pend['dead'] = 1;
			$events[] = array('k' => 'ignore', 'cmd' => $pend['cmd'], 's' => $now - (int) $pend['t0'], 'n' => (int) $pend['n']);
		}
		$mem = array('on' => $isOn);
		if ($pend !== null) {
			foreach (array('cmd', 't0', 'last', 'n', 'dead') as $k) {
				if (isset($pend[$k])) {
					$mem[$k] = $pend[$k];
				}
			}
		}
		return array('mem' => $mem, 'send' => $send, 'events' => $events);
	}

	/**
	 * Prêt de la batterie au BALLON quand le solaire ne suffit plus (il a démarré sur le solaire, un nuage passe).
	 * Deux limites, calculées d'après la prévision Solcast pessimiste jusqu'au soir (eveningSim, ballon servi d'abord), puis plafonnées à la main :
	 *  - SOC mini : nuit couverte au soir avec marge m (points de SOC) => on peut descendre jusqu'à (réserve - m), au plus bas plancher + 5 ;
	 *    nuit non couverte => on ne descend pas sous la réserve ;
	 *  - puissance maxi : nuit couverte => celle du ballon ; sinon, ce que le soleil perdu sinon rembourse pendant la durée de chauffe restante ;
	 *    sans prévision horaire : aucun prêt.
	 * Réglages manuels (0 = automatique seul) : ecs_loan_min_soc relève le SOC mini, ecs_loan_max_w abaisse la puissance maxi.
	 * @param float $drawW décharge de la batterie (W)
	 * @return array ok (bool), why (texte), min_soc (%), max_w (W)
	 */
	public static function ecsLoan(array $s, array $cfg, array $equips, $drawW) {
		if (!isset($s['batt']) || !is_numeric($s['batt']) || !isset($s['soc']) || !is_numeric($s['soc'])) {
			return array('ok' => false, 'why' => 'prêt au ballon refusé : batterie non mesurée', 'min_soc' => null, 'max_w' => 0);
		}
		$soc = (float) $s['soc'];
		$reserve = (float) $cfg['night_reserve'];
		$floor = isset($cfg['soc_min']) ? (float) $cfg['soc_min'] : 10.0;
		$ecs = null;
		foreach ($equips as $e) {
			if ($e['type'] === 'ecs' && $e['mode'] === 'auto') {
				$ecs = $e;
				break;
			}
		}
		$power = ($ecs !== null) ? max(1.0, (float) $ecs['power_theo']) : 2000.0;
		if ($ecs !== null && isset($ecs['loan_cap']) && is_numeric($ecs['loan_cap'])) {
			// réglage manuel (curseur de la case du ballon, voyant rouge) : un ordre de prêt, quels que soient la prévision et le mode.
			// Le plafond est tenu par la limite de l'onduleur (voir decide) : la décharge mesurée côté batterie, pertes de conversion
			// comprises, peut le dépasser sans couper le ballon. Seuls le SOC mini (le plugin arrête le prêt) et le curseur à 0 W refusent.
			$cap = max(0.0, (float) $ecs['loan_cap']);
			if ($cap > 0 && $soc <= $floor) {
				return array('ok' => false, 'why' => 'prêt au ballon réglé à la main : SOC ' . round($soc) . ' % au mini (' . round($floor) . ' %), plus de prêt', 'min_soc' => $floor, 'max_w' => $cap);
			}
			return ($cap > 0 || (float) $drawW <= $cap)
				? array('ok' => true, 'why' => 'prêt au ballon réglé à la main : maximum ' . round($cap) . ' W (décharge ' . round((float) $drawW) . ' W)', 'min_soc' => 0.0, 'max_w' => $cap)
				: array('ok' => false, 'why' => 'prêt au ballon réglé à la main : ' . round((float) $drawW) . ' W > ' . round($cap) . ' W', 'min_soc' => 0.0, 'max_w' => $cap);
		}
		if (!empty($s['instant'])) {
			// mode instantané : la batterie complète le ballon tant que son SOC dépasse la jauge (réserve de nuit, ou le plancher manuel s'il est plus haut)
			$jauge = max($reserve, isset($cfg['ecs_loan_min_soc']) ? (float) $cfg['ecs_loan_min_soc'] : 0.0);
			return ($soc >= $jauge)
				? array('ok' => true, 'why' => 'mode instantané : la batterie complète le ballon (SOC ' . round($soc) . ' % ≥ jauge ' . round($jauge) . ' %)', 'min_soc' => $jauge, 'max_w' => $power)
				: array('ok' => false, 'why' => 'mode instantané : SOC ' . round($soc) . ' % sous la jauge de ' . round($jauge) . ' %, la batterie ne complète pas le ballon', 'min_soc' => $jauge, 'max_w' => 0.0);
		}
		$sim = self::eveningSim($s, $cfg, $equips, (float) $cfg['charge_max']);
		if ($sim === null) {
			$minSoc = $reserve;
			$maxW = 0.0;
			$how = 'pas de prévision horaire : aucun prêt';
		} else {
			$need = ($ecs !== null) ? self::ecsNeed($ecs, $cfg) : 3.0;
			$hours = max(0.25, $need / ($power / 1000));
			// marge du soir, une fois retirée l'énergie que ce prêt coûterait à la batterie (la simulation ne la compte pas)
			$cost = ((float) $drawW / 1000 * $hours) / (max(1.0, (float) $cfg['batt_kwh']) * self::effCharge($cfg)) * 100;
			$m = (float) $sim['soc'] - $reserve - $cost;
			if ($m >= 0) {
				$minSoc = max($floor + 5, $reserve - $m);
				$maxW = $power;
				$how = 'nuit couverte avec ' . round($m) . ' points de marge après ce prêt';
			} else {
				$minSoc = $reserve;
				$maxW = max(0.0, min($power, (((float) $sim['lost'] - (float) $cfg['lost_margin_kwh']) / $hours) * 1000));
				$how = 'nuit non couverte après ce prêt (SOC prévu ' . round((float) $sim['soc'] - $cost) . ' % < ' . round($reserve) . ' %), soleil perdu ' . round((float) $sim['lost'], 1) . ' kWh';
			}
		}
		if (isset($cfg['ecs_loan_min_soc']) && (float) $cfg['ecs_loan_min_soc'] > 0) {
			$minSoc = max($minSoc, (float) $cfg['ecs_loan_min_soc']);
		}
		if (isset($cfg['ecs_loan_max_w']) && (float) $cfg['ecs_loan_max_w'] > 0) {
			$maxW = min($maxW, (float) $cfg['ecs_loan_max_w']);
		}
		$limits = 'SOC mini ' . round($minSoc) . ' %, maximum ' . round($maxW) . ' W (' . $how . ')';
		if ($soc < $minSoc) {
			return array('ok' => false, 'why' => 'prêt au ballon refusé : SOC ' . round($soc) . ' % sous le minimum de ' . round($minSoc) . ' % — ' . $limits, 'min_soc' => $minSoc, 'max_w' => $maxW);
		}
		if ((float) $drawW > $maxW) {
			return array('ok' => false, 'why' => 'prêt au ballon refusé : ' . round((float) $drawW) . ' W > ' . round($maxW) . ' W — ' . $limits, 'min_soc' => $minSoc, 'max_w' => $maxW);
		}
		return array('ok' => true, 'why' => 'prêt au ballon accordé : ' . $limits, 'min_soc' => $minSoc, 'max_w' => $maxW);
	}

	/**
	 * Règle du prêt : la batterie ne prête à un consommateur que le soleil ne couvre pas que si la nuit reste couverte
	 * ET que le soleil le lui rendra (assez de soleil perdu d'ici le soir pour la recharger).
	 * @param float $projected SOC projeté au soir (calcul de decide())
	 * @param float $drawW puissance prêtée (W), comptée sur une heure
	 * @param bool $teslaActive Tesla en solaire avec de la place : c'est elle qui prendrait ce soleil
	 * @return array ok (bool), why (texte)
	 */
	public static function loanAllowed(array $s, array $cfg, array $equips, $projected, $drawW, $teslaActive) {
		if (!isset($s['batt']) || !is_numeric($s['batt'])) {
			return array('ok' => false, 'why' => 'prêt refusé : batterie non mesurée');
		}
		if ($teslaActive) {
			return array('ok' => false, 'why' => 'prêt refusé : la Tesla prendrait ce soleil');
		}
		if ((float) $projected < (float) $cfg['night_reserve']) {
			return array('ok' => false, 'why' => 'prêt refusé : la nuit ne serait plus couverte (SOC projeté ' . round($projected) . ' % < réserve ' . round($cfg['night_reserve']) . ' %)');
		}
		$lost = self::lostBeforeEvening($s, $cfg, $equips);
		if ($lost === null) {
			return array('ok' => false, 'why' => 'prêt refusé : pas de prévision horaire');
		}
		$need = max(0.0, (float) $drawW) / 1000 + (float) $cfg['lost_margin_kwh'];
		if ($lost < $need) {
			return array('ok' => false, 'why' => 'prêt refusé : le soleil ne le lui rendrait pas (' . round($lost, 1) . ' kWh perdus prévus < ' . round($need, 1) . ' kWh)');
		}
		return array('ok' => true, 'why' => 'prêt accordé : ' . round($lost, 1) . ' kWh de soleil perdus sinon d\'ici ce soir');
	}

	/**
	 * Niveau de charge de la batterie : max(choix de l'utilisateur, niveau automatique). Le niveau automatique est le plus faible
	 * qui atteint la réserve de nuit + marge à l'heure du soir ; il monte tout de suite et ne redescend qu'après charge_down_delay.
	 * @return array choice, auto, level, watts, why, mem (charge_auto, charge_down_since)
	 */
	/**
	 * Valeur à écrire sur la commande de charge du Victron pour une limite en W.
	 * En A (registre DVCC 2705, courant de charge maximal) : conversion avec la tension de la batterie, arrondie à l'ampère.
	 */
	public static function chargeCmdValue($watts, $unit, $volt) {
		if ($unit !== 'A') {
			return $watts;
		}
		$volt = ((float) $volt >= 10) ? (float) $volt : 52.6;
		return (int) max(0, round((float) $watts / $volt));
	}

	/**
	 * Retour d'une limite (Victron, Hoymiles) ramené en W, ou null s'il est illisible :
	 * non numérique, ou au-dessus du maximum avec une marge de 10 % (unité mal réglée, registre mal décodé).
	 * Une valeur négative (-1 côté Victron) veut dire « pas de limite » : le maximum.
	 */
	public static function limitFbWatts($value, $unit, $volt, $max) {
		if (!is_numeric($value)) {
			return null;
		}
		$v = (float) $value;
		if ($v < 0) {
			return (float) $max;
		}
		if ($unit === 'A') {
			$v = $v * (((float) $volt >= 10) ? (float) $volt : 52.6);
		}
		return ($v > (float) $max * 1.1) ? null : $v;
	}

	public static function chargeLevel(array $s, array $cfg, array $equips, array $mem) {
		$watts = array('low' => (float) $cfg['charge_low'], 'medium' => (float) $cfg['charge_medium'], 'high' => (float) $cfg['charge_max']);
		$order = array('low' => 0, 'medium' => 1, 'high' => 2);
		$names = array('low' => 'faible', 'medium' => 'moyenne', 'high' => 'à fond');
		$choice = (is_string($cfg['charge_choice']) && isset($watts[$cfg['charge_choice']])) ? $cfg['charge_choice'] : 'high';
		$now = (int) $s['now'];
		$minute = isset($s['minute']) ? (int) $s['minute'] : 0;
		$goal = (float) $cfg['night_reserve'] + (float) $cfg['charge_margin'];
		$at = ' à ' . self::hm((int) $cfg['evening']);

		$needWhy = '';
		if (!empty($s['instant'])) {
			// mode instantané : ton choix, sans montée automatique d'après la prévision
			return array('choice' => $choice, 'auto' => 'low', 'level' => $choice, 'watts' => $watts[$choice],
				'why' => $names[$choice] . ' (' . round($watts[$choice]) . ' W) : choix de l\'utilisateur (mode instantané, pas de montée automatique)',
				'mem' => array('charge_auto' => 'low', 'charge_down_since' => 0));
		}
		if ($minute >= (int) $cfg['evening'] || (float) $s['soc'] >= (float) $cfg['batt_target']) {
			$needed = 'low';
		} elseif (!isset($s['forecast_hourly']) || !is_array($s['forecast_hourly'])) {
			$needed = 'high';
			$needWhy = 'pas de prévision : à fond par sécurité';
		} else {
			$needed = null;
			$last = null;
			foreach ($watts as $lv => $w) {
				$p = self::projectEvening($s, $cfg, $equips, $w);
				if ($p >= $goal) {
					$needed = $lv;
					break;
				}
				$last = array($lv, $p);
			}
			if ($needed === null) {
				$needed = 'high';
				$needWhy = 'aucun niveau n\'atteint ' . round($goal) . ' %' . $at . ' (' . round($last[1]) . ' % prévus à fond) : à fond';
			} elseif ($last !== null) {
				$needWhy = $names[$last[0]] . ' insuffisante : ' . round($last[1]) . ' % prévus' . $at . ' < ' . round($goal) . ' %';
			}
		}

		// stabilité : on monte tout de suite, on ne redescend qu'après charge_down_delay sans interruption
		$auto = (isset($mem['charge_auto']) && is_string($mem['charge_auto']) && isset($order[$mem['charge_auto']])) ? $mem['charge_auto'] : 'low';
		$down = isset($mem['charge_down_since']) ? (int) $mem['charge_down_since'] : 0;
		if ($order[$needed] >= $order[$auto]) {
			$auto = $needed;
			$down = 0;
		} else {
			if ($down === 0) {
				$down = $now;
			}
			if ($now - $down >= (int) $cfg['charge_down_delay']) {
				$auto = $needed;
				$down = 0;
			}
		}
		$level = ($order[$auto] > $order[$choice]) ? $auto : $choice;
		if ($level === $choice) {
			$why = $names[$choice] . ' (' . round($watts[$choice]) . ' W) : choix de l\'utilisateur';
		} elseif ($auto !== $needed) {
			$why = 'auto ↑ ' . $names[$level] . ' : maintenu avant de redescendre (' . $names[$order[$needed] > $order[$choice] ? $needed : $choice] . ' suffit depuis ' . round(($now - $down) / 60) . ' min)';
		} else {
			$why = 'auto ↑ ' . $names[$level] . ' : ' . $needWhy;
		}
		return array('choice' => $choice, 'auto' => $auto, 'level' => $level, 'watts' => $watts[$level], 'why' => $why,
			'mem' => array('charge_auto' => $auto, 'charge_down_since' => $down));
	}

	/**
	 * Plan du ballon d'après la prévision solaire horaire (Solcast).
	 * Soleil attendu = prévision horaire de maintenant à l'échéance, ramenée au scénario pessimiste
	 * (rapport J+0 "plus de nuages" / J+0), moins le talon de la maison sur la même durée.
	 * Heure limite = min(fin de l'HC d'après-midi, échéance) - temps de chauffe sur EDF.
	 * @return array|null need_kwh, sun_kwh, latest (minute), edf (bool), why ; null sans prévision horaire
	 */
	public static function ecsForecastPlan(array $e, array $cfg, array $s) {
		if (!isset($s['forecast_hourly']) || !is_array($s['forecast_hourly'])) {
			return null;
		}
		$minute = isset($s['minute']) ? (int) $s['minute'] : 0;
		$end = (int) $cfg['ecs_deadline'];
		$need = self::ecsNeed($e, $cfg);

		$sun = 0.0;
		for ($h = (int) floor($minute / 60); $h < 24 && $h * 60 < $end; $h++) {
			$v = isset($s['forecast_hourly'][$h]) ? $s['forecast_hourly'][$h] : null;
			if (!is_numeric($v)) {
				continue;
			}
			$overlap = min($end, ($h + 1) * 60) - max($minute, $h * 60);
			if ($overlap > 0) {
				$sun += (float) $v * $overlap / 60;
			}
		}
		$sun = max(0.0, $sun * self::cloudRatio($s) - self::consBetween($s, $cfg, $minute, $end));

		$hcEnd = (isset($s['hc_afternoon_end']) && is_numeric($s['hc_afternoon_end'])) ? (int) $s['hc_afternoon_end'] : $end;
		$power = max(0.001, (isset($e['power_theo']) ? (float) $e['power_theo'] : 0) / 1000);
		$latest = (int) floor(min($hcEnd, $end) - $need / $power * 60);

		$f = function ($x) { return number_format($x, 1, ',', ''); };
		if ($sun < $need) {
			$edf = true;
			$why = 'soleil prévu ' . $f($sun) . ' kWh < besoin ' . $f($need) . ' kWh';
		} elseif ($minute >= $latest) {
			$edf = true;
			$why = 'heure limite ' . self::hm(max(0, $latest)) . ' atteinte';
		} else {
			$edf = false;
			$why = 'soleil prévu ' . $f($sun) . ' kWh ≥ besoin ' . $f($need) . ' kWh, EDF au plus tard à ' . self::hm($latest);
		}
		return array('need_kwh' => $need, 'sun_kwh' => $sun, 'latest' => $latest, 'edf' => $edf, 'why' => $why);
	}

	/** Avis « aucun pilotage » (sécurité) pour chaque équipement reçu. */
	private static function avisNone(array $s, $text) {
		$out = array();
		foreach ((isset($s['equips']) && is_array($s['equips'])) ? $s['equips'] : array() as $e) {
			if (isset($e['id'])) {
				$out[$e['id']] = array('verdict' => 'none', 'text' => $text);
			}
		}
		return $out;
	}

	/** Phrase d'état de la Tesla : ce qu'energyManager lui enverrait, ou ce qu'il ferait autour d'elle. */
	private static function teslaAvis(array $e, array $actions, array $cfg, $prioEff, $teslaEq, $teslaRoom, $teslaHolds) {
		foreach ($actions as $a) {
			if ($a['type'] === 'tesla_mode' && $a['id'] == $e['id']) {
				return 'passerait en mode ' . $a['value'] . ' (voiture branchée)';
			}
		}
		$isMain = ($teslaEq !== null && $teslaEq['id'] == $e['id']);
		$parts = array();
		if ($e['mode'] === 'off') {
			$parts[] = 'Non actif : rien n\'est fait';
		} elseif (isset($e['plugged']) && $e['plugged'] === false) {
			$parts[] = 'débranchée';
		} elseif (empty($e['active'])) {
			$parts[] = 'teslasmartcharge en ' . ((isset($e['tesla_mode']) && $e['tesla_mode'] !== '') ? $e['tesla_mode'] : 'attente');
		} else {
			$parts[] = 'teslasmartcharge régule seul (priorité ' . ($prioEff === 'tesla' ? 'Tesla' : 'Batterie') . ')';
			if ($isMain && $teslaRoom && $prioEff === 'tesla') {
				$parts[] = 'batterie à 0 W de charge (priorité Tesla)';
			}
			if ($isMain && $teslaHolds) {
				$parts[] = 'les autres consommateurs attendent qu\'elle monte';
			}
		}
		if ((float) $e['power_real'] >= $cfg['tesla_min_w']) {
			$parts[] = 'en charge ' . round((float) $e['power_real']) . ' W : onduleur Victron à 0 W';
		}
		return implode(' · ', $parts);
	}

	private static function hm($_minute) {
		return sprintf('%02dh%02d', floor($_minute / 60), $_minute % 60);
	}

	private static function alreadyOn(array $actions, $id) {
		foreach ($actions as $a) {
			if ($a['type'] === 'equip' && $a['id'] == $id && $a['cmd'] === 'on') {
				return true;
			}
		}
		return false;
	}

	private static function alreadyOff(array $actions, $id) {
		foreach ($actions as $a) {
			if ($a['type'] === 'equip' && $a['id'] == $id && $a['cmd'] === 'off') {
				return true;
			}
		}
		return false;
	}

	/**
	 * Résumé des actions du cycle. Les ordres de clim portent le nom du split (leur raison ne le dit pas),
	 * et la consigne suivie du mode (même raison) n'apparaît qu'une fois.
	 * @param array $climNames id => nom des clims
	 */
	private static function summarize(array $actions, array $climNames = array()) {
		$t = array();
		foreach ($actions as $a) {
			if ($a['type'] === 'clim_setpoint' || $a['type'] === 'clim_mode') {
				$txt = (isset($climNames[$a['id']]) ? $climNames[$a['id']] : 'Clim ' . $a['id']) . ' : ' . $a['reason'];
				if (!in_array($txt, $t, true)) {
					$t[] = $txt;
				}
				continue;
			}
			$t[] = $a['reason'];
		}
		return implode(' | ', $t);
	}

	/** Détecte un créneau HC/HP. $slots : liste de array(debutMin, finMin, 'HC'|'HP'). */
	public static function slotAt(array $slots, $minute) {
		foreach ($slots as $sl) {
			if ($sl[0] <= $sl[1]) {
				if ($minute >= $sl[0] && $minute < $sl[1]) {
					return $sl[2];
				}
			} elseif ($minute >= $sl[0] || $minute < $sl[1]) { // créneau à cheval sur minuit
				return $sl[2];
			}
		}
		return 'HP';
	}

	/**
	 * Lit les plages d'heures creuses : texte "01:00-07:00;14:00-16:00".
	 * (pas de JSON : Jeedom décode automatiquement les valeurs de configuration qui en ont l'allure)
	 * @return array liste de array(debutMin, finMin, 'HC')
	 */
	public static function parseSlots($text) {
		$slots = array();
		if (!is_string($text)) {
			return $slots;
		}
		if (preg_match_all('/(\d{1,2})\s*[:h]\s*(\d{2})\s*-\s*(\d{1,2})\s*[:h]\s*(\d{2})/', $text, $mm, PREG_SET_ORDER)) {
			foreach ($mm as $m) {
				if ((int) $m[1] > 23 || (int) $m[2] > 59 || (int) $m[3] > 24 || (int) $m[4] > 59 || ((int) $m[3] === 24 && (int) $m[4] > 0)) {
					continue; // heure impossible : plage ignorée (24:00 accepté comme fin de journée)
				}
				$a = $m[1] * 60 + $m[2];
				$b = $m[3] * 60 + $m[4];
				if ($a != $b) {
					$slots[] = array($a, $b, 'HC');
				}
			}
		}
		return $slots;
	}

	/**
	 * Besoin de la nuit (kWh) d'après l'historique des dernières nuits : percentile 75 (on préfère voir un peu large),
	 * ou la valeur par défaut tant qu'il y a moins de $minSamples nuits mesurées.
	 */
	public static function nightNeed(array $history, $default, $minSamples = 3) {
		$h = array();
		foreach ($history as $v) {
			if (is_numeric($v) && (float) $v > 0) {
				$h[] = (float) $v;
			}
		}
		if (count($h) < $minSamples) {
			return (float) $default;
		}
		sort($h);
		$idx = (int) ceil(0.75 * count($h)) - 1;
		return round($h[max(0, min(count($h) - 1, $idx))], 2);
	}

	/**
	 * SOC (%) à avoir au soir pour tenir la nuit : SOC mini + besoin de la nuit (avec marge) / capacité.
	 * @param array $cfg soc_min, batt_kwh, night_margin (%)
	 */
	public static function reserveFromNeed($needKwh, array $cfg) {
		$socMin = isset($cfg['soc_min']) ? (float) $cfg['soc_min'] : 10;
		$cap = (isset($cfg['batt_kwh']) && $cfg['batt_kwh'] > 0) ? (float) $cfg['batt_kwh'] : 16;
		$margin = isset($cfg['night_margin']) ? (float) $cfg['night_margin'] : 15;
		$r = $socMin + ((float) $needKwh * (1 + $margin / 100) / $cap) * 100;
		return round(max($socMin + 10, min(95, $r)));
	}

	/**
	 * Âge d'une prévision Solcast en jours : 0 = récupérée aujourd'hui (valable toute la journée, Solcast limite ses appels
	 * et n'est rafraîchi que quelques fois), 1 = récupérée hier (son J+1 est la prévision d'aujourd'hui), null = trop ancienne.
	 * Sans date de collecte : 0.
	 */
	public static function solcastShift($collectTs, $now) {
		if ($collectTs === null || $collectTs === false) {
			return 0;
		}
		$diff = (int) round((strtotime(date('Y-m-d', (int) $now)) - strtotime(date('Y-m-d', (int) $collectTs))) / 86400);
		if ($diff <= 0) {
			return 0;
		}
		return ($diff === 1) ? 1 : null;
	}
}
