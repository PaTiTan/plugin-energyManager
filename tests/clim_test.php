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
	array('id' => 10, 'type' => 'action', 'subType' => 'other', 'topic' => 'esphome/clim-chambre/mode/command', 'request' => 'off'),
	array('id' => 11, 'type' => 'action', 'subType' => 'other', 'topic' => 'esphome/clim-chambre/mode/command', 'request' => 'heat'),
	array('id' => 12, 'type' => 'action', 'subType' => 'other', 'topic' => 'esphome/clim-chambre/mode/command', 'request' => 'cool'),
	array('id' => 13, 'type' => 'action', 'subType' => 'other', 'topic' => 'esphome/clim-chambre/mode/command', 'request' => 'heat_cool'),
	array('id' => 14, 'type' => 'action', 'subType' => 'slider', 'topic' => 'esphome/clim-chambre/target_temperature/command', 'request' => '#slider#'),
	array('id' => 20, 'type' => 'info', 'subType' => 'string', 'topic' => 'esphome/clim-chambre/mode/state', 'request' => ''),
	array('id' => 21, 'type' => 'info', 'subType' => 'numeric', 'topic' => 'esphome/clim-chambre/target_temperature/state', 'request' => ''),
	array('id' => 22, 'type' => 'info', 'subType' => 'numeric', 'topic' => 'esphome/clim-chambre/room_temp_jeedom/state', 'request' => ''),
	array('id' => 23, 'type' => 'info', 'subType' => 'numeric', 'topic' => 'esphome/clim-chambre/current_temperature/state', 'request' => ''),
	array('id' => 24, 'type' => 'info', 'subType' => 'numeric', 'topic' => 'esphome/clim-chambre/input_power/state', 'request' => ''),
	array('id' => 25, 'type' => 'info', 'subType' => 'string', 'topic' => 'esphome/clim-chambre/status', 'request' => ''),
	array('id' => 26, 'type' => 'info', 'subType' => 'numeric', 'topic' => 'esphome/clim-chambre/outside_temperature/state', 'request' => ''),
	array('id' => 27, 'type' => 'action', 'subType' => 'message', 'topic' => 'esphome/clim-chambre/room_temp/command', 'request' => '#message#'),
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
check('ceil05(19,3) = 19,5', energyManagerClim::ceil05(19.3) == 19.5);

echo PHP_EOL . ($fail === 0 ? 'Tous les tests passent.' : $fail . ' test(s) en échec.') . PHP_EOL;
exit($fail === 0 ? 0 : 1);
