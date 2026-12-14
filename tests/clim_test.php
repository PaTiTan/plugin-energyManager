<?php
/**
 * Tests du module clim : détection des commandes jMQTT et calculs de consigne (sans Jeedom).
 * Lancer :  php tests/clim_test.php
 */
require_once __DIR__ . '/../core/class/energyManagerClim.class.php';

$fail = 0;
function check($name, $cond) {
	global $fail;
	echo ($cond ? '[ OK ] ' : '[FAIL] ') . $name . PHP_EOL;
	if (!$cond) {
		$fail++;
	}
}

$cmds = array(
	array('id' => 10, 'type' => 'action', 'subType' => 'other', 'topic' => 'esphome/clim-1/mode/command', 'request' => 'off'),
	array('id' => 11, 'type' => 'action', 'subType' => 'other', 'topic' => 'esphome/clim-1/mode/command', 'request' => 'heat'),
	array('id' => 12, 'type' => 'action', 'subType' => 'other', 'topic' => 'esphome/clim-1/mode/command', 'request' => 'cool'),
	array('id' => 13, 'type' => 'action', 'subType' => 'other', 'topic' => 'esphome/clim-1/mode/command', 'request' => 'heat_cool'),
	array('id' => 14, 'type' => 'action', 'subType' => 'slider', 'topic' => 'esphome/clim-1/target_temperature/command', 'request' => '#slider#'),
	array('id' => 20, 'type' => 'info', 'subType' => 'string', 'topic' => 'esphome/clim-1/mode/state', 'request' => ''),
	array('id' => 21, 'type' => 'info', 'subType' => 'numeric', 'topic' => 'esphome/clim-1/target_temperature/state', 'request' => ''),
	array('id' => 22, 'type' => 'info', 'subType' => 'numeric', 'topic' => 'esphome/clim-1/room_temp_jeedom/state', 'request' => ''),
	array('id' => 23, 'type' => 'info', 'subType' => 'numeric', 'topic' => 'esphome/clim-1/current_temperature/state', 'request' => ''),
	array('id' => 24, 'type' => 'info', 'subType' => 'numeric', 'topic' => 'esphome/clim-1/input_power/state', 'request' => ''),
	array('id' => 25, 'type' => 'info', 'subType' => 'string', 'topic' => 'esphome/clim-1/status', 'request' => ''),
	array('id' => 26, 'type' => 'info', 'subType' => 'numeric', 'topic' => 'esphome/clim-1/outside_temperature/state', 'request' => ''),
	array('id' => 27, 'type' => 'action', 'subType' => 'message', 'topic' => 'esphome/clim-1/room_temp/command', 'request' => '#message#'),
);
$d = energyManagerClim::detect($cmds);
check('détection : modes par valeur envoyée', $d['ids']['heat'] === 11 && $d['ids']['cool'] === 12 && $d['ids']['off'] === 10);
check('détection : consigne = curseur', $d['ids']['setpoint'] === 14);
check('détection : infos', $d['ids']['mode_info'] === 20 && $d['ids']['setpoint_info'] === 21 && $d['ids']['room_temp'] === 22
	&& $d['ids']['unit_temp'] === 23 && $d['ids']['power'] === 24 && $d['ids']['status'] === 25);
check('détection : rien ne manque', $d['missing'] === array());
check('détection : room_temp/command (envoi) n\'est pas la sonde', $d['ids']['room_temp'] !== 27);
$d2 = energyManagerClim::detect(array_slice($cmds, 3)); // sans off, heat, cool
check('détection : modes manquants listés', count($d2['missing']) === 3);
$d3 = energyManagerClim::detect(array_values(array_filter($cmds, function ($c) { return $c['id'] !== 24; })));
check('détection : puissance facultative', $d3['missing'] === array() && !isset($d3['ids']['power']));
check('repos Chaud : pièce 19,3 → 18,5', energyManagerClim::restSetpoint(19.3, 'heat') == 18.5);
check('repos Froid : pièce 26,2 → 27', energyManagerClim::restSetpoint(26.2, 'cool') == 27.0);
check('repos borné à 16', energyManagerClim::restSetpoint(15.0, 'heat') == 16.0);
check('plafond Chaud 18 + 5 = 23', energyManagerClim::ceiling(18, 'heat', 5, 26, 20) == 23.0);
check('plafond Chaud borné au garde-fou 26', energyManagerClim::ceiling(24, 'heat', 5, 26, 20) == 26.0);
check('plafond Froid 26 - 5 borné à 20 → 21', energyManagerClim::ceiling(26, 'cool', 5, 26, 20) == 21.0);
check('plafond Froid borné au garde-fou 20', energyManagerClim::ceiling(23, 'cool', 5, 26, 20) == 20.0);
check('plafond Chaud : garde-fou 25,8 → 25,5 (jamais au-delà)', energyManagerClim::ceiling(24, 'heat', 5, 25.8, 20) == 25.5);
check('plafond Froid : garde-fou 20,2 → 20,5 (jamais en deçà)', energyManagerClim::ceiling(23, 'cool', 5, 26, 20.2) == 20.5);
check('ceil05(19,3) = 19,5', energyManagerClim::ceil05(19.3) == 19.5);
check('floor05(27,2) = 27', energyManagerClim::floor05(27.2) == 27.0);

/* ---------------------------------------------------------------------------------------
 * Journée et régulation des splits
 * ------------------------------------------------------------------------------------- */

function find_action($res, $type, $extra = array()) {
	foreach ($res['actions'] as $a) {
		if ($a['type'] !== $type) {
			continue;
		}
		$ok = true;
		foreach ($extra as $k => $v) {
			if (!isset($a[$k]) || $a[$k] != $v) {
				$ok = false;
			}
		}
		if ($ok) {
			return $a;
		}
	}
	return null;
}
function clim($id, $over = array()) {
	return array_merge(array(
		'id' => $id, 'name' => 'Clim ' . $id, 'priority' => 1, 'group' => 'g', 'online' => true, 'cmds_ok' => true, 'missing' => array(),
		'mode_read' => 'off', 'setpoint' => 18, 'room_temp' => 19.3, 'comfort' => 5, 'max_heat' => 26, 'min_cool' => 20, 'midseason' => 'heat',
	), $over);
}
function ctx($over = array()) {
	return array_merge(array(
		'now' => 1000000, 'pv' => 2000, 'injection' => 0, 'import' => 0, 'hoy_hidden' => 0, 'imp_since' => 0,
		'tesla_holds' => false, 'started' => false, 'last_start' => 0, 'rad_shed' => false, 'season' => 'heat',
		'group_modes' => array('g' => array('off')),
		'cfg' => array(
			'clim_margin' => 200, 'clim_start_delay' => 600, 'clim_stop_delay' => 1800, 'clim_step_interval' => 240,
			'clim_step' => 0.5, 'clim_up_w' => 200, 'clim_rest_import' => 1000,
			'talon' => 400, 'settle' => 30, 'imp_hold' => 30,
		),
	), $over);
}

// matin : pas avant 10 min
$r = energyManagerClim::decide(array(clim(1)), ctx(), array());
check('matin : rien au premier cycle au-dessus du seuil', $r['actions'] === array());
$m = $r['mem'];
$r = energyManagerClim::decide(array(clim(1)), ctx(array('now' => 1000000 + 599)), $m);
check('matin : rien à 9 min 59', $r['actions'] === array());
$r = energyManagerClim::decide(array(clim(1)), ctx(array('now' => 1000000 + 600)), $m);
check('matin : consigne de repos puis mode Chaud', $r['actions'][0]['type'] === 'clim_setpoint' && $r['actions'][0]['value'] == 18.5
	&& $r['actions'][1]['type'] === 'clim_mode' && $r['actions'][1]['value'] === 'heat');
check('matin : consigne d\'origine et plafond mémorisés', $r['mem']['splits'][1]['origin'] == 18 && $r['mem']['splits'][1]['ceiling'] == 23);
check('matin : avis ALLUMERAIT', $r['avis'][1]['verdict'] === 'on');
$day = $r['mem'];
// nuage de moins de 30 min : pas d'arrêt
$on = clim(1, array('mode_read' => 'heat', 'setpoint' => 18.5));
$r = energyManagerClim::decide(array($on), ctx(array('now' => 1003000, 'pv' => 300)), $day);
$r = energyManagerClim::decide(array($on), ctx(array('now' => 1003000 + 1799, 'pv' => 300)), $r['mem']);
check('nuage de 29 min 59 : pas d\'arrêt', find_action($r, 'clim_mode', array('value' => 'off')) === null);
// soir : 30 min sous le seuil
$r = energyManagerClim::decide(array($on), ctx(array('now' => 1003000 + 1800, 'pv' => 300)), $r['mem']);
check('soir : consigne d\'origine puis Off', $r['actions'][0]['value'] == 18 && $r['actions'][1]['value'] === 'off');
check('soir : split oublié', !isset($r['mem']['splits'][1]));
$r2 = energyManagerClim::decide(array(clim(1)), ctx(array('now' => 1003000 + 5000, 'pv' => 2000)), $r['mem']);
check('soir : pas de rallumage le même jour', $r2['actions'] === array());
// montée sur surplus perdu
$r = energyManagerClim::decide(array($on), ctx(array('now' => 1001000, 'injection' => 150, 'hoy_hidden' => 100)), $day);
check('montée : depuis le repos → pièce arrondie au 0,5 supérieur + 0,5 = 20', find_action($r, 'clim_setpoint', array('value' => 20.0)) !== null);
check('montée : stepped_up et rad bloqués', $r['stepped_up'] && !$r['rad_allowed']);
$r = energyManagerClim::decide(array($on), ctx(array('now' => 1001000, 'injection' => 150)), $day);
check('montée : 150 W perdus < 200 W → rien', $r['actions'] === array());
$r = energyManagerClim::decide(array($on), ctx(array('now' => 1001000, 'injection' => 600, 'tesla_holds' => true)), $day);
check('montée : Tesla prioritaire → rien', $r['actions'] === array());
// pas toutes les 4 min par groupe
$up = clim(1, array('mode_read' => 'heat', 'setpoint' => 20));
$r = energyManagerClim::decide(array($up), ctx(array('now' => 1001000, 'injection' => 600)), $day);
$r = energyManagerClim::decide(array($up), ctx(array('now' => 1001000 + 239, 'injection' => 600)), $r['mem']);
check('pas : rien avant 4 min', $r['actions'] === array());
// plafond
$top = clim(1, array('mode_read' => 'heat', 'setpoint' => 23));
$r = energyManagerClim::decide(array($top), ctx(array('now' => 1001000, 'injection' => 900)), $day);
check('plafond : pas au-delà de 23', $r['actions'] === array() && $r['rad_allowed']);
// priorité : le plus prioritaire monte, le moins prioritaire baisse
$a = clim(1, array('mode_read' => 'heat', 'setpoint' => 20, 'priority' => 2));
$b = clim(2, array('mode_read' => 'heat', 'setpoint' => 20, 'priority' => 1));
$mem2 = $day; $mem2['splits'][2] = $mem2['splits'][1];
$r = energyManagerClim::decide(array($a, $b), ctx(array('now' => 1001000, 'injection' => 600)), $mem2);
check('priorité : le split de priorité 1 monte', find_action($r, 'clim_setpoint', array('id' => 2)) !== null && find_action($r, 'clim_setpoint', array('id' => 1)) === null);
$r = energyManagerClim::decide(array($a, $b), ctx(array('now' => 1001000, 'import' => 400, 'imp_since' => 1001000 - 30)), $mem2);
check('baisse : le moins prioritaire baisse de 0,5', find_action($r, 'clim_setpoint', array('id' => 1, 'value' => 19.5)) !== null);
$r = energyManagerClim::decide(array($a, $b), ctx(array('now' => 1001000, 'import' => 400, 'imp_since' => 1001000 - 30, 'rad_shed' => true)), $mem2);
check('baisse : radiateur délesté d\'abord', $r['actions'] === array());
$r = energyManagerClim::decide(array($a, $b), ctx(array('now' => 1001000, 'import' => 1200, 'imp_since' => 1001000 - 30, 'rad_shed' => true)), $mem2);
check('baisse : > 1 000 W → repos direct', find_action($r, 'clim_setpoint', array('id' => 1, 'value' => 18.5)) !== null);
// décharge de la batterie comptée comme un soutirage (v0.16)
$r = energyManagerClim::decide(array($a, $b), ctx(array('now' => 1001000, 'draw' => 800, 'draw_active' => true)), $mem2);
$x = find_action($r, 'clim_setpoint', array('id' => 1, 'value' => 19.5));
check('décharge batterie : le moins prioritaire baisse de 0,5', $x !== null && strpos($x['reason'], 'décharge batterie 800 W') !== false);
$r = energyManagerClim::decide(array($a, $b), ctx(array('now' => 1001000, 'draw' => 1200, 'draw_active' => true)), $mem2);
check('décharge batterie > 1 000 W : repos direct', find_action($r, 'clim_setpoint', array('id' => 1, 'value' => 18.5)) !== null);
$r = energyManagerClim::decide(array($a, $b), ctx(array('now' => 1001000, 'draw' => 800, 'draw_active' => false)), $mem2);
check('décharge non retenue : rien ne baisse', find_action($r, 'clim_setpoint', array('id' => 1)) === null);
// Froid
$r = energyManagerClim::decide(array(clim(1, array('setpoint' => 25, 'room_temp' => 27.2))), ctx(array('now' => 1000600, 'season' => 'cool')), array('above_since' => 1000000));
check('Froid : repos pièce + 1 → 28 puis mode cool', $r['actions'][0]['value'] == 28.0 && $r['actions'][1]['value'] === 'cool');
// mi-saison
$r = energyManagerClim::decide(array(clim(1, array('midseason' => 'cool', 'room_temp' => 24))), ctx(array('now' => 1000600, 'season' => 'off')), array('above_since' => 1000000));
check('mi-saison : mode du commutateur', find_action($r, 'clim_mode', array('value' => 'cool')) !== null);
// conflit (Review Focus 5)
$r = energyManagerClim::decide(array(clim(1)), ctx(array('now' => 1000600, 'group_modes' => array('g' => array('off', 'cool')))), array('above_since' => 1000000));
check('conflit de mode : rien n\'est allumé', $r['actions'] === array() && strpos($r['avis'][1]['text'], 'conflit') !== false);
// déjà allumée le matin
$r = energyManagerClim::decide(array(clim(1, array('mode_read' => 'heat'))), ctx(array('now' => 1000600)), array('above_since' => 1000000));
check('déjà allumée le matin : intervention manuelle', $r['events'][0]['type'] === 'manual' && $r['actions'] === array());
check('mode auto lu = manuel', energyManagerClim::decide(array(clim(1, array('mode_read' => 'heat_cool'))), ctx(array('now' => 1000600)), array('above_since' => 1000000))['events'][0]['type'] === 'manual');
// sonde inconnue (Review Focus 4)
$r = energyManagerClim::decide(array(clim(1, array('room_temp' => null))), ctx(array('now' => 1000600)), array('above_since' => 1000000));
check('sonde inconnue : pas d\'allumage', $r['actions'] === array() && $r['avis'][1]['verdict'] === 'wait');
$r = energyManagerClim::decide(array(clim(1, array('mode_read' => 'heat', 'setpoint' => 20, 'room_temp' => null))), ctx(array('now' => 1001000, 'injection' => 900)), $day);
check('sonde inconnue : pas de montée', $r['actions'] === array());
// ESP hors ligne
$r = energyManagerClim::decide(array(clim(1, array('online' => false))), ctx(array('now' => 1000600)), array('above_since' => 1000000));
check('hors ligne : aucun ordre', $r['actions'] === array() && $r['state'][1]['state'] === 'offline');
// changement de jour sans arrêt du soir (Review Focus 3)
$old = $day; $old['day'] = '19700101';
$r = energyManagerClim::decide(array(clim(1, array('mode_read' => 'heat', 'setpoint' => 22))), ctx(array('now' => 1000600)), $old);
check('nouveau jour : origine de la veille gardée', $r['mem']['splits'][1]['origin'] == 18);
// split devenu rouge
$r = energyManagerClim::decide(array(), ctx(array('now' => 1001000)), $day);
check('split rouge : oublié par le moteur', !isset($r['mem']['splits'][1]));
// split resté allumé la veille, groupe jamais démarré aujourd'hui : arrêté après 30 min sous le seuil
$veille = array('day' => '19700101', 'above_since' => 0, 'below_since' => 0,
	'groups' => array('g' => array('started' => 1, 'stopped' => 0, 'last_step' => 0)),
	'splits' => array(1 => array('origin' => 18, 'ceiling' => 23, 'mode' => 'heat', 'on_by_us' => 1)));
$left = clim(1, array('mode_read' => 'heat', 'setpoint' => 21));
$r = energyManagerClim::decide(array($left), ctx(array('now' => 1000000, 'pv' => 300)), $veille);
$r = energyManagerClim::decide(array($left), ctx(array('now' => 1000000 + 1800, 'pv' => 300)), $r['mem']);
check('resté allumé la veille : consigne d\'origine puis Off', count($r['actions']) === 2 && $r['actions'][0]['type'] === 'clim_setpoint'
	&& $r['actions'][0]['value'] == 18 && $r['actions'][1]['value'] === 'off' && !isset($r['mem']['splits'][1]));
// sonde inconnue : la baisse reste possible
$nos = $day; $nos['splits'][1]['origin'] = 21;
$r = energyManagerClim::decide(array(clim(1, array('mode_read' => 'heat', 'setpoint' => 21, 'room_temp' => null))),
	ctx(array('now' => 1001000, 'import' => 400, 'imp_since' => 1001000 - 30)), $nos);
check('sonde inconnue : baisse de 0,5 possible', count($r['actions']) === 1 && find_action($r, 'clim_setpoint', array('id' => 1, 'value' => 20.5)) !== null);

// simulation : la dernière consigne simulée fait foi (la consigne physique ne bouge pas)
$r = energyManagerClim::decide(array($on), ctx(array('now' => 1001000, 'injection' => 600, 'simulation' => true)), $day);
check('simulation : premier pas → 20', find_action($r, 'clim_setpoint', array('value' => 20.0)) !== null);
$r1 = $r['mem'];
$r = energyManagerClim::decide(array($on), ctx(array('now' => 1001000 + 240, 'injection' => 600, 'simulation' => true)), $r1);
check('simulation : second pas 4 min plus tard → 20,5 (plus haut)', find_action($r, 'clim_setpoint', array('value' => 20.5)) !== null);
$r = energyManagerClim::decide(array($on), ctx(array('now' => 1001000 + 240, 'injection' => 600)), $r1);
check('réel : après l\'écho, la consigne lue fait foi → 20 de nouveau', find_action($r, 'clim_setpoint', array('value' => 20.0)) !== null);

// réglages bornés : pas de 0,5 à 2 °C
$cfgBase = ctx()['cfg'];
$r = energyManagerClim::decide(array($up), ctx(array('now' => 1001000, 'injection' => 600, 'cfg' => array_merge($cfgBase, array('clim_step' => 5)))), $day);
check('pas de 5 °C borné à 2 : 20 → 22', find_action($r, 'clim_setpoint', array('value' => 22.0)) !== null);
$r = energyManagerClim::decide(array($up), ctx(array('now' => 1001000, 'injection' => 600, 'cfg' => array_merge($cfgBase, array('clim_step' => 0)))), $day);
check('pas de 0 °C borné à 0,5 : 20 → 20,5', find_action($r, 'clim_setpoint', array('value' => 20.5)) !== null);

// canLower : une clim allumée par le plugin au-dessus de son plancher peut encore baisser
check('canLower : 21 au-dessus du repos 18,5', energyManagerClim::canLower(array(clim(1, array('mode_read' => 'heat', 'setpoint' => 21))), ctx(array('now' => 1001000)), $day));
check('canLower : au repos, non', !energyManagerClim::canLower(array(clim(1, array('mode_read' => 'heat', 'setpoint' => 18.5))), ctx(array('now' => 1001000)), $day));
check('canLower : pas allumée par le plugin, non', !energyManagerClim::canLower(array(clim(1, array('mode_read' => 'heat', 'setpoint' => 21))), ctx(array('now' => 1001000)), array()));
check('canLower : hors ligne, non', !energyManagerClim::canLower(array(clim(1, array('mode_read' => 'heat', 'setpoint' => 21, 'online' => false))), ctx(array('now' => 1001000)), $day));

/* ---------------------------------------------------------------------------------------
 * Intervention manuelle : écart entre ce qui est lu et ce qui a été envoyé (Review Focus 1)
 * ------------------------------------------------------------------------------------- */

$sent = array('mode' => 'heat', 'sp' => 20.0, 't' => 1000);
$w = energyManagerClim::touched($sent, 'heat', 19.5, array(), 1010, 120);
check('écho en retard : pas encore touché', !$w['touched']);
$w = energyManagerClim::touched($sent, 'heat', 19.5, $w['watch'], 1129, 120);
check('écart de 1 min 59 : pas touché', !$w['touched']);
$w = energyManagerClim::touched($sent, 'heat', 19.5, $w['watch'], 1131, 120);
check('écart de 2 min : touché', $w['touched']);
$w = energyManagerClim::touched(array('mode' => 'heat', 'sp' => 20.5, 't' => 1125), 'heat', 20.0, array('since' => 1010), 1200, 120);
check('nouvel ordre : la minuterie repart de l\'ordre', !$w['touched']);
$w = energyManagerClim::touched($sent, 'heat', 20.0, array('since' => 1010), 1300, 120);
check('écho arrivé : plus d\'écart', !$w['touched'] && $w['watch']['since'] === 0);
check('mode changé à la main', energyManagerClim::touched($sent, 'off', 20.0, array('since' => 1000), 1200, 120)['touched']);
check('écart de 0,2 °C : ignoré', !energyManagerClim::touched($sent, 'heat', 20.2, array('since' => 1000), 1300, 120)['touched']);
check('mode et consigne lus inconnus : pas d\'écart', !energyManagerClim::touched($sent, null, null, array('since' => 1000), 1300, 120)['touched']);

/* ---------------------------------------------------------------------------------------
 * Priorités face à la batterie : démarrage du matin soumis à la règle, régime de croisière avant la priorité 3
 * ------------------------------------------------------------------------------------- */
$gOpen = array('surplus_w' => 900, 'avail_first' => 900, 'avail_late' => 900, 'late_why' => '', 'start_first' => true);
$gLate = array('surplus_w' => 900, 'avail_first' => 900, 'avail_late' => null, 'late_why' => 'la batterie passe d\'abord (80 % sous sa cible)', 'start_first' => true);
$gNight = array('surplus_w' => 0, 'avail_first' => 0, 'avail_late' => null, 'late_why' => 'la batterie passe d\'abord', 'start_first' => false, 'first_why' => 'la nuit ne serait pas couverte');
$m0 = energyManagerClim::decide(array(clim(1)), ctx(), array())['mem'];
$r = energyManagerClim::decide(array(clim(1, array('priority' => 2))), ctx(array_merge($gLate, array('now' => 1000600))), $m0);
check('S1 priorité 2 : batterie sous sa cible, la clim ne démarre pas', $r['actions'] === array() && $r['avis'][1]['verdict'] === 'wait' && strpos($r['avis'][1]['text'], 'batterie') !== false);
$r = energyManagerClim::decide(array(clim(1, array('priority' => 2))), ctx(array_merge($gOpen, array('now' => 1000600))), $m0);
check('S2 priorité 2 : autorisée, la clim démarre', find_action($r, 'clim_mode', array('value' => 'heat')) !== null);
$r = energyManagerClim::decide(array(clim(1, array('priority' => 1))), ctx(array_merge($gNight, array('now' => 1000600))), $m0);
check('S3 priorité 1 : nuit non couverte, la clim ne démarre pas', $r['actions'] === array() && strpos($r['avis'][1]['text'], 'nuit') !== false);
$r = energyManagerClim::decide(array(clim(1, array('priority' => 1))), ctx(array_merge($gOpen, array('now' => 1000600))), $m0);
check('S4 priorité 1 : nuit couverte, la clim démarre', find_action($r, 'clim_mode', array('value' => 'heat')) !== null);
// régime de croisière : la priorité 3 attend que les clims de priorité plus haute (déjà allumées) soient en régime
$cm = function ($last, $pw, $pwSince) {
	return array('day' => date('Ymd', 1000000), 'above_since' => 990000, 'below_since' => 0,
		'groups' => array('a' => array('started' => 1, 'stopped' => 0, 'last_step' => $last, 'pw' => $pw, 'pw_since' => $pwSince),
			'b' => array('started' => 1, 'stopped' => 0, 'last_step' => 0)),
		'splits' => array(1 => array('origin' => 18, 'ceiling' => 23, 'mode' => 'heat', 'on_by_us' => 1, 'sent' => 23, 'sent_at' => 0),
			2 => array('origin' => 18, 'ceiling' => 23, 'mode' => 'heat', 'on_by_us' => 1, 'sent' => 18.5, 'sent_at' => 0)));
};
$p2 = function ($pw) { return clim(1, array('priority' => 2, 'group' => 'a', 'mode_read' => 'heat', 'setpoint' => 23, 'power_real' => $pw)); };
$p3 = clim(2, array('priority' => 3, 'group' => 'b', 'mode_read' => 'heat', 'setpoint' => 18.5));
$n = 1001000;
$r = energyManagerClim::decide(array($p2(800), $p3), ctx(array_merge($gOpen, array('now' => $n))), $cm($n - 100, 800, $n - 100));
check('K1 priorité 3 : la priorité 2 vient de monter (montée de compresseur), elle attend', find_action($r, 'clim_setpoint', array('id' => 2)) === null
	&& $r['avis'][2]['verdict'] === 'wait' && strpos($r['avis'][2]['text'], 'régime') !== false);
$r = energyManagerClim::decide(array($p2(800), $p3), ctx(array_merge($gOpen, array('now' => $n))), $cm($n - 400, 800, $n - 400));
check('K2 priorité 3 : la priorité 2 est en régime stable, la 3 monte', find_action($r, 'clim_setpoint', array('id' => 2)) !== null);
$r = energyManagerClim::decide(array($p2(1500), $p3), ctx(array_merge($gOpen, array('now' => $n))), $cm($n - 400, 800, $n - 400));
check('K3 priorité 3 : la puissance de la priorité 2 vient de changer (800 → 1500 W), elle attend', find_action($r, 'clim_setpoint', array('id' => 2)) === null);
$r = energyManagerClim::decide(array($p2(20), $p3), ctx(array_merge($gOpen, array('now' => $n))), $cm($n - 400, 20, $n - 400));
check('K4 priorité 3 : la priorité 2 ne consomme rien (au plafond), la 3 monte', find_action($r, 'clim_setpoint', array('id' => 2)) !== null);
$r = energyManagerClim::decide(array($p2(800), $p3), ctx(array_merge($gOpen, array('now' => $n))), $cm($n - 400, null, 0));
check('K5 première mesure de puissance : régime pas encore établi, la priorité 3 attend', find_action($r, 'clim_setpoint', array('id' => 2)) === null);

// Ordre de démarrage : toutes les clims d'un niveau démarrent (l'une après l'autre) et atteignent leur régime, puis le niveau suivant ;
// ensuite seulement, la montée vers les plafonds, dans l'ordre des priorités.
// $spec : id => array(groupe, last_step, pw, pw_since) ; consigne lue : $sp[id] ; priorité : $pr[id]
$mk = function ($spec, $sp, $pr) use ($n) {
	$groups = array(); $splits = array(); $list = array();
	foreach ($spec as $id => $sd) {
		$groups[$sd[0]] = array('started' => 1, 'stopped' => 0, 'last_step' => $sd[1], 'pw' => $sd[2], 'pw_since' => $sd[3]);
		$splits[$id] = array('origin' => 18, 'ceiling' => 23, 'mode' => 'heat', 'on_by_us' => 1, 'sent' => $sp[$id], 'sent_at' => 0);
		$list[] = clim($id, array('priority' => $pr[$id], 'group' => $sd[0], 'mode_read' => 'heat', 'setpoint' => $sp[$id], 'power_real' => $sd[2] === null ? 0 : $sd[2]));
	}
	return array($list, array('day' => date('Ymd', 1000000), 'above_since' => 990000, 'below_since' => 0, 'groups' => $groups, 'splits' => $splits));
};
$pr = array(1 => 2, 2 => 2, 3 => 3);
$old = $n - 400;
// F1 : tout au repos : la première clim de priorité 2 démarre, seule
list($l, $mm) = $mk(array(1 => array('a', 0, 0, $old), 2 => array('b', 0, 0, $old), 3 => array('c', 0, 0, $old)), array(1 => 18.5, 2 => 18.5, 3 => 18.5), $pr);
$r = energyManagerClim::decide($l, ctx(array_merge($gOpen, array('now' => $n))), $mm);
check('F1 premier démarrage : la clim 1 (priorité 2) seule', find_action($r, 'clim_setpoint', array('id' => 1)) !== null && count($r['actions']) === 1);
// F2 : la clim 1 est en régime : la clim 2 démarre à son tour (pas la 3, pas la montée de la 1)
list($l, $mm) = $mk(array(1 => array('a', $old, 600, $old), 2 => array('b', 0, 0, $old), 3 => array('c', 0, 0, $old)), array(1 => 20, 2 => 18.5, 3 => 18.5), $pr);
$r = energyManagerClim::decide($l, ctx(array_merge($gOpen, array('now' => $n))), $mm);
check('F2 la clim 1 en régime : la clim 2 démarre', find_action($r, 'clim_setpoint', array('id' => 2)) !== null && count($r['actions']) === 1);
// F3 : la clim 1 vient de monter : la 2 (même niveau) et la 3 attendent son régime
list($l, $mm) = $mk(array(1 => array('a', $n - 100, 600, $n - 100), 2 => array('b', 0, 0, $old), 3 => array('c', 0, 0, $old)), array(1 => 20, 2 => 18.5, 3 => 18.5), $pr);
$r = energyManagerClim::decide($l, ctx(array_merge($gOpen, array('now' => $n))), $mm);
check('F3 la clim 1 monte encore en puissance : personne ne démarre', $r['actions'] === array());
// F4 : les deux clims de priorité 2 en régime (sous leur plafond) : la clim 3 démarre
list($l, $mm) = $mk(array(1 => array('a', $old, 600, $old), 2 => array('b', $old, 600, $old), 3 => array('c', 0, 0, $old)), array(1 => 20, 2 => 20, 3 => 18.5), $pr);
$r = energyManagerClim::decide($l, ctx(array_merge($gOpen, array('now' => $n))), $mm);
check('F4 toutes les clims de priorité 2 en régime : la clim 3 démarre', find_action($r, 'clim_setpoint', array('id' => 3)) !== null && count($r['actions']) === 1);
// F5 : tout le monde a démarré et est en régime : la montée suit l'ordre des priorités
list($l, $mm) = $mk(array(1 => array('a', $old, 600, $old), 2 => array('b', $old, 600, $old), 3 => array('c', $old, 600, $old)), array(1 => 20, 2 => 20, 3 => 20), $pr);
$r = energyManagerClim::decide($l, ctx(array_merge($gOpen, array('now' => $n))), $mm);
check('F5 tout démarré : la montée va à la clim la plus prioritaire', find_action($r, 'clim_setpoint', array('id' => 1)) !== null && count($r['actions']) === 1);
// F6 : la clim 2 vient de monter : la clim 3 attend
list($l, $mm) = $mk(array(1 => array('a', $old, 600, $old), 2 => array('b', $n - 100, 600, $n - 100), 3 => array('c', 0, 0, $old)), array(1 => 20, 2 => 20, 3 => 18.5), $pr);
$r = energyManagerClim::decide($l, ctx(array_merge($gOpen, array('now' => $n))), $mm);
check('F6 la clim 2 monte encore en puissance : la clim 3 attend', find_action($r, 'clim_setpoint', array('id' => 3)) === null);

// ---- Puissance mesurée par une commande externe (Shelly EM...) : répartie entre les clims allumées du groupe ----
$dp = function ($items) { return energyManagerClim::distributePower($items); };
$it = function ($id, $g, $on, $w, $ext) { return array('id' => $id, 'group' => $g, 'is_on' => $on, 'w' => $w, 'ext' => $ext); };
$r = $dp(array($it(1, 'global', false, 900.0, true), $it(2, 'global', true, null, true), $it(3, 'global', false, null, true)));
check('D1 une seule clim allumée : la mesure lui revient en totalité', $r[2]['w'] == 900.0 && $r[1]['w'] == 0.0 && $r[3]['w'] == 0.0);
$r = $dp(array($it(1, 'global', false, 900.0, true), $it(2, 'global', true, null, true), $it(3, 'global', true, null, true)));
check('D2 deux clims allumées : mesure divisée par 2', $r[2]['w'] == 450.0 && $r[3]['w'] == 450.0 && $r[1]['w'] == 0.0);
$r = $dp(array($it(1, 'global', true, 900.0, true), $it(2, 'global', true, 900.0, true), $it(3, 'global', true, 900.0, true)));
check('D3 trois allumées, même Shelly sur chaque fiche : 300 W chacune (pas 900 x 3)', $r[1]['w'] == 300.0 && $r[2]['w'] == 300.0 && $r[3]['w'] == 300.0);
$r = $dp(array($it(1, 'global', false, 120.0, true), $it(2, 'global', false, null, true)));
check('D4 aucune allumée : la mesure reste sur la première (rien n\'est perdu)', $r[1]['w'] == 120.0 && $r[2]['w'] == 0.0);
check('D5 mesure externe : puissance « répartie » (plus de « puissance commune »)', $r[1]['split'] === true);
$r = $dp(array($it(1, 'global', true, 300.0, false), $it(2, 'global', true, null, false)));
check('D6 sans mesure externe (ESP) : comportement d\'avant, la première porte tout', $r[1]['w'] == 300.0 && $r[2]['w'] == 0.0 && $r[1]['split'] === false);
$r = $dp(array($it(1, 'eq1', true, 50.0, false), $it(2, 'eq2', true, 700.0, true), $it(3, 'eq2', false, null, true)));
check('D7 groupes séparés : chacun garde sa mesure', $r[1]['w'] == 50.0 && $r[2]['w'] == 700.0 && $r[3]['w'] == 0.0);
$r = $dp(array($it(1, 'global', true, null, true), $it(2, 'global', true, null, true)));
check('D8 aucune mesure : 0 W partout', $r[1]['w'] == 0.0 && $r[2]['w'] == 0.0);

echo PHP_EOL . ($fail === 0 ? 'Tous les tests passent.' : $fail . ' test(s) en échec.') . PHP_EOL;
exit($fail === 0 ? 0 : 1);
