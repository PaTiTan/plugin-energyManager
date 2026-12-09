<?php
/**
 * Tests du curseur de charge de la batterie et du besoin appris du ballon (sans Jeedom).
 * Lancer :  php tests/charge_test.php
 */
require_once __DIR__ . '/../core/class/energyManagerEngine.class.php';

$fail = 0;
function check($name, $cond) {
	global $fail;
	echo ($cond ? '[ OK ] ' : '[FAIL] ') . $name . PHP_EOL;
	if (!$cond) {
		$fail++;
	}
}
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
function base($over = array()) {
	return array_merge(array(
		'now' => 1000000, 'minute' => 12 * 60, 'grid' => 0, 'pv' => 4000, 'soc' => 80, 'batt' => 1500, 'house' => 600,
		'stale' => array(), 'cfg' => array(), 'hoy_limit' => 7600, 'charge_limit' => 3680, 'hc_afternoon' => false, 'hc_afternoon_end' => null,
		'equips' => array(), 'mem' => array(),
	), $over);
}
function rad($id, $over = array()) {
	return array_merge(array(
		'id' => $id, 'type' => 'simple', 'name' => 'Radiateur ' . $id, 'mode' => 'auto', 'is_on' => false,
		'power_real' => 0, 'power_theo' => 1000, 'priority' => 2, 'temp' => 18, 'target' => 20, 'boost' => 2,
		'window_open' => false, 'season_heat' => true,
	), $over);
}
function ecs($over = array()) {
	return array_merge(array(
		'id' => 50, 'type' => 'ecs', 'name' => 'Ballon', 'mode' => 'auto', 'is_on' => false,
		'power_real' => 0, 'power_theo' => 2300, 'priority' => 1, 'water_temp' => 40, 'min_temp' => 52, 'done_today' => false,
	), $over);
}
$teslaCharge = array('id' => 91, 'type' => 'tesla', 'name' => 'Tesla', 'mode' => 'auto', 'active' => true, 'power_real' => 3000, 'power_theo' => 7000, 'priority' => 1);

// E. Besoin appris du ballon
$s5 = array(array('kwh' => 3.0, 't0' => 45, 't1' => 60), array('kwh' => 4.0, 't0' => 40, 't1' => 60), array('kwh' => 2.8, 't0' => 46, 't1' => 60));
check('E1 moins de 3 échantillons : rien', energyManagerEngine::ecsLearnedNeed(array_slice($s5, 0, 2), 50, 0) === null);
// kWh/°C : 0,2 ; 0,2 ; 0,2 => médiane 0,2 ; coupure médiane 60 °C ; eau à 50 °C => 2 kWh
check('E2 avec sonde : 0,2 kWh/°C x 10 °C', abs(energyManagerEngine::ecsLearnedNeed($s5, 50, 0) - 2.0) < 0.01);
check('E3 sans sonde : médiane 3 kWh - 1 kWh déjà fournis', abs(energyManagerEngine::ecsLearnedNeed($s5, null, 1.0) - 2.0) < 0.01);
$bad = array_merge($s5, array(array('kwh' => 0.1, 't0' => 50, 't1' => 60), array('kwh' => 2.0, 't0' => 58, 't1' => 60)));
check('E4 échantillons trop petits ignorés', abs(energyManagerEngine::ecsLearnedNeed($bad, 50, 0) - 2.0) < 0.01);
$txt = '';
for ($i = 0; $i < 12; $i++) { $txt = energyManagerEngine::ecsSamplesAdd($txt, 3.0 + $i, 45, 60); }
$p = energyManagerEngine::ecsSamplesParse($txt);
check('E5 10 derniers gardés, dans l\'ordre', count($p) === 10 && $p[0]['kwh'] == 5.0 && $p[9]['kwh'] == 14.0);
check('E5b températures inconnues conservées', energyManagerEngine::ecsSamplesParse(energyManagerEngine::ecsSamplesAdd('', 3.2, null, null))[0]['t0'] === null);
check('E6 besoin appris utilisé', energyManagerEngine::ecsNeed(array_merge(ecs(), array('need_kwh' => 1.5)), energyManagerEngine::DEFAULTS) == 1.5);
check('E6b sinon calcul physique', abs(energyManagerEngine::ecsNeed(ecs(array('water_temp' => 45)), energyManagerEngine::DEFAULTS) - 3.489) < 0.01);
$plan = energyManagerEngine::ecsForecastPlan(array_merge(ecs(), array('need_kwh' => 1.5)), energyManagerEngine::DEFAULTS, base(array('forecast_hourly' => array_fill(0, 24, 1.0))));
check('E7 plan Solcast du ballon sur le besoin appris', abs($plan['need_kwh'] - 1.5) < 0.01);

echo PHP_EOL . ($fail === 0 ? 'Tous les tests passent.' : $fail . ' test(s) en échec.') . PHP_EOL;
exit($fail === 0 ? 0 : 1);
