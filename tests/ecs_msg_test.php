<?php
/**
 * Tests des messages de chauffe du ballon (démarrage, thermostat atteint) : répartition solaire / EDF / batterie (sans Jeedom).
 * Lancer :  php tests/ecs_msg_test.php
 */
require_once __DIR__ . '/../core/class/energyManagerEngine.class.php';
require_once __DIR__ . '/../core/class/energyManagerDialog.class.php';
date_default_timezone_set('UTC');

$fail = 0;
function check($name, $cond) {
	global $fail;
	echo ($cond ? '[ OK ] ' : '[FAIL] ') . $name . PHP_EOL;
	if (!$cond) {
		$fail++;
	}
}
$E = 'energyManagerEngine';
$D = 'energyManagerDialog';

/* ES1 : parts du ballon par source : le solaire d'abord (plafonné à la conso du ballon), puis la décharge de la batterie, EDF est le reste */
$l = $E::ecsLive(2200, 900, -800);
check('ES1a ballon 2200 W, solaire 900, décharge 800 : sol 900, bat 800, EDF 500', $l['sol'] === 900.0 && $l['bat'] === 800.0 && $l['edf'] === 500.0);
$l = $E::ecsLive(2200, 5000, -3000);
check('ES1b solaire supérieur au ballon : tout solaire, le reste n\'est pas compté', $l['sol'] === 2200.0 && $l['bat'] === 0.0 && $l['edf'] === 0.0);
$l = $E::ecsLive(2200, 1000, -3000);
check('ES1c décharge plafonnée à ce qui reste après le solaire', $l['sol'] === 1000.0 && $l['bat'] === 1200.0 && $l['edf'] === 0.0);
$l = $E::ecsLive(2200, 0, 600);
check('ES1d batterie en charge : comptée à 0, tout EDF', $l['sol'] === 0.0 && $l['bat'] === 0.0 && $l['edf'] === 2200.0);
check('ES1e ballon à l\'arrêt ou solaire inconnu : pas de répartition', $E::ecsLive(0, 500, 0) === null && $E::ecsLive(2000, null, 0) === null && $E::ecsLive('x', 500, 0) === null);
check('ES1f batterie inconnue : comptée à 0', $E::ecsLive(2000, 500, null)['bat'] === 0.0);
check('ES1g la somme des parts fait toujours la puissance du ballon', abs(array_sum($E::ecsLive(1830, 640, -420)) - 1830) < 1e-9);
$s = $E::ecsSplit(2000, 500, -500);
check('ES1h parts pour les messages : EDF 50 %, batterie 25 %', abs($s['edf'] - 0.5) < 1e-9 && abs($s['bat'] - 0.25) < 1e-9);
check('ES1i parts pour les messages : inconnu ou arrêt = null', $E::ecsSplit(0, 500, 0) === null && $E::ecsSplit(2000, null, 0) === null);

/* ES2 : cumul par source pendant la chauffe, heure de départ et températures */
$t = 1000000;
$st = $E::ecsEnergyStep(array(), $t, '20261216', 2000, 20, 38.0, null, array('edf' => 0.25, 'bat' => 0.0));
check('ES2a premier relevé : heure de départ et température de départ gardées, rien d\'énergie encore', $st['ts'] === $t && $st['t0'] == 38.0 && $st['kwh'] == 0.0);
$st = $E::ecsEnergyStep($st, $t + 60, '20261216', 2000, 20, 38.5, null, array('edf' => 0.25, 'bat' => 0.0));
$st = $E::ecsEnergyStep($st, $t + 120, '20261216', 2000, 20, 39.0, null, array('edf' => 1.0, 'bat' => 0.0));
$kwh = 2000 * 120 / 3600000;
check('ES2b énergie totale = somme des parts', abs($st['kwh'] - $kwh) < 1e-9 && abs($st['sol'] + $st['edf'] + $st['bat'] - $kwh) < 1e-9);
check('ES2c parts : 60 s à 25 % EDF puis 60 s à 100 % EDF', abs($st['edf'] - (2000 * 60 / 3600000 * 0.25 + 2000 * 60 / 3600000)) < 1e-9 && abs($st['sol'] - 2000 * 60 / 3600000 * 0.75) < 1e-9);
$st2 = $E::ecsEnergyStep($st, $t + 180, '20261216', 2000, 20, 39.5, null, null);
check('ES2d répartition inconnue sur un relevé : énergie comptée « inconnue », totaux cohérents', abs($st2['unk'] - 2000 * 60 / 3600000) < 1e-9 && abs($st2['kwh'] - 2000 * 180 / 3600000) < 1e-9);
$st3 = $E::ecsEnergyStep($st, $t + 180, '20261216', 0, 20, 40.0, null, null);
check('ES2e ballon à l\'arrêt : rien ajouté, départ conservé', abs($st3['kwh'] - $st['kwh']) < 1e-12 && $st3['ts'] === $t);
$st4 = $E::ecsEnergyStep($st, $t + 86400, '20261217', 0, 20, 40.0, null, null);
check('ES2f nouveau jour : tout repart de zéro', $st4['kwh'] == 0.0 && $st4['ts'] === null && $st4['sol'] == 0.0);
// compteur en kWh : la variation est répartie selon la part courante
$c = $E::ecsEnergyStep(array(), $t, '20261216', 2000, 20, 38.0, 10.0, array('edf' => 0.5, 'bat' => 0.0));
$c = $E::ecsEnergyStep($c, $t + 60, '20261216', 2000, 20, 38.0, 10.4, array('edf' => 0.5, 'bat' => 0.0));
check('ES2g compteur kWh : variation 0,4 répartie 50 / 50', abs($c['kwh'] - 0.4) < 1e-9 && abs($c['edf'] - 0.2) < 1e-9 && abs($c['sol'] - 0.2) < 1e-9);

/* ES3 : textes (les balises {sol} {edf} {bat} sont colorées par le widget) */
$t0 = strtotime('2026-12-16 11:10:00 UTC');
$sx = $D::ecsStartText('Ballon', $t0, 38.0, 2200, array('edf' => 0.25, 'bat' => 0.0));
check('ES3a démarrage : heure, eau, puissance, parts du démarrage', $sx === 'Ballon : chauffe démarrée à 11:10, eau à 38 °C, 2,2 kW ({sol}solaire 1,7 kW{/sol}, {edf}EDF 550 W{/edf}).');
check('ES3b démarrage sans répartition : pas de parenthèse', $D::ecsStartText('Ballon', $t0, null, 2200, null) === 'Ballon : chauffe démarrée à 11:10, 2,2 kW.');
$en = array('kwh' => 4.3, 'sol' => 3.1, 'edf' => 1.2, 'bat' => 0.0, 'unk' => 0.0, 'ts' => $t0, 't0' => 38.0);
$tx = $D::ecsStopText('Ballon', $t0 + 5880, 58.0, $en);
check('ES3c arrêt : heure, température d\'arrêt, départ, durée, total puis parts', $tx === 'Ballon : thermostat atteint à 12:48, eau à 58 °C (38 °C au départ). Chauffe de 1 h 38 : 4,3 kWh au total ({sol}solaire 3,1 kWh{/sol}, {edf}EDF 1,2 kWh{/edf}).');
$en['bat'] = 0.5; $en['sol'] = 2.6;
check('ES3d batterie ≥ 0,05 kWh : part ajoutée', strpos($D::ecsStopText('Ballon', $t0 + 5880, 58.0, $en), '{bat}batterie 0,5 kWh{/bat}') !== false);
$en['unk'] = 2.0;
check('ES3e répartition trop incomplète (> 10 % inconnu) : total seul', strpos($D::ecsStopText('Ballon', $t0 + 5880, 58.0, $en), '{sol}') === false && strpos($D::ecsStopText('Ballon', $t0 + 5880, 58.0, $en), '4,3 kWh au total') !== false);
check('ES3f température d\'arrêt inconnue : phrase sans température', strpos($D::ecsStopText('Ballon', $t0 + 600, null, array('kwh' => 1.0, 'sol' => 1.0, 'edf' => 0.0, 'bat' => 0.0, 'unk' => 0.0, 'ts' => $t0, 't0' => null)), 'eau à') === false);

/* HY : message de chaque ordre de limite Hoymiles, avec la raison */
check('HY1 limite connue avant : « de X à Y » et la raison', $D::hoyText(7600, 1800, 'injection 450 W : aucune charge ne peut l\'absorber, limitation à 1800 W') === 'Limite Hoymiles : 7600 W → 1800 W. Raison : injection 450 W : aucune charge ne peut l\'absorber, limitation à 1800 W.');
check('HY2 limite d\'avant inconnue : seulement la nouvelle valeur', $D::hoyText(null, 3200, 'plus de soleil : limite remise au maximum') === 'Limite Hoymiles : 3200 W. Raison : plus de soleil : limite remise au maximum.');
check('HY3 raison vide : pas de « Raison »', $D::hoyText(1000, 0, '') === 'Limite Hoymiles : 1000 W → 0 W.');

echo PHP_EOL . ($fail === 0 ? 'Tous les tests passent.' : $fail . ' test(s) en échec.') . PHP_EOL;
exit($fail === 0 ? 0 : 1);
