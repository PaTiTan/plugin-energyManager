<?php
/**
 * Tests de l'heure du « soir » calculée (hauteur du soleil, puissance d'un ciel clair, coefficient K appris), sans Jeedom.
 * Lancer :  php tests/solar_test.php
 */
require_once __DIR__ . '/../core/class/energyManagerSolar.class.php';

$fail = 0;
function check($name, $cond) {
	global $fail;
	echo ($cond ? '[ OK ] ' : '[FAIL] ') . $name . PHP_EOL;
	if (!$cond) {
		$fail++;
	}
}

// ---- hauteur du soleil ----
$noonWinter = gmmktime(12, 0, 0, 12, 21, 2026); // lon 0 : midi solaire ≈ 12 h UTC (à l'équation du temps près)
$best = 0.0;
for ($m = 11 * 60; $m <= 13 * 60; $m += 5) {
	$best = max($best, energyManagerSolar::elevation(45.0, 0.0, gmmktime(0, 0, 0, 12, 21, 2026) + $m * 60));
}
check('E1 midi du solstice d\'hiver à 45° N : environ 21,5°', abs($best - 21.56) < 1.0);
$best = 0.0;
for ($m = 11 * 60; $m <= 13 * 60; $m += 5) {
	$best = max($best, energyManagerSolar::elevation(45.0, 0.0, gmmktime(0, 0, 0, 6, 21, 2026) + $m * 60));
}
check('E2 midi du solstice d\'été à 45° N : environ 68,5°', abs($best - 68.44) < 1.0);
check('E3 minuit : le soleil est sous l\'horizon', energyManagerSolar::elevation(45.0, 0.0, gmmktime(0, 0, 0, 12, 21, 2026)) < 0);
check('E4 puissance d\'un ciel clair : K x sinus de la hauteur, 0 la nuit', abs(energyManagerSolar::clearPower(8000, 30.0) - 4000) < 1 && energyManagerSolar::clearPower(8000, -5.0) == 0.0);

// ---- heure du soir : le ciel clair ne donne plus que le talon ----
$in = function ($date, $tz, $over = array()) {
	return array_merge(array('lat' => 45.0, 'lon' => 0.0, 'ts' => $date, 'tz' => $tz, 'k' => 8000.0, 'talon' => 400.0, 'fallback' => 1140), $over);
};
$w = energyManagerSolar::evening($in(gmmktime(12, 0, 0, 12, 21, 2026), 60));
$s = energyManagerSolar::evening($in(gmmktime(12, 0, 0, 6, 21, 2026), 120));
check('V1 en hiver, le soir arrive entre 15 h 30 et 17 h 30 (' . $w['min'] . ' min)', $w['min'] >= 15.5 * 60 && $w['min'] <= 17.5 * 60);
check('V2 en été, le soir arrive bien plus tard qu\'en hiver (' . $s['min'] . ' min)', $s['min'] > $w['min'] + 180);
$big = energyManagerSolar::evening($in(gmmktime(12, 0, 0, 12, 21, 2026), 60, array('k' => 20000.0)));
$small = energyManagerSolar::evening($in(gmmktime(12, 0, 0, 12, 21, 2026), 60, array('k' => 3000.0)));
check('V3 une installation plus puissante atteint le talon plus tard', $big['min'] > $small['min']);
$hi = energyManagerSolar::evening($in(gmmktime(12, 0, 0, 12, 21, 2026), 60, array('talon' => 1500.0)));
check('V4 un talon plus haut avance le soir', $hi['min'] < $w['min']);
$nolat = energyManagerSolar::evening($in(gmmktime(12, 0, 0, 12, 21, 2026), 60, array('lat' => null)));
check('V5 latitude absente : valeur de repli et raison écrite', $nolat['min'] === 1140 && $nolat['why'] !== '');
$nok = energyManagerSolar::evening($in(gmmktime(12, 0, 0, 12, 21, 2026), 60, array('k' => null)));
check('V6 sans coefficient K : valeur de repli et raison écrite', $nok['min'] === 1140 && $nok['why'] !== '');
$lo = energyManagerSolar::evening($in(gmmktime(12, 0, 0, 12, 21, 2026), 60, array('k' => 500.0, 'talon' => 400.0)));
check('V7 borné : jamais avant 14 h', $lo['min'] >= 14 * 60);
$hiK = energyManagerSolar::evening($in(gmmktime(12, 0, 0, 6, 21, 2026), 120, array('k' => 900000.0)));
check('V8 borné : jamais après 22 h', $hiK['min'] <= 22 * 60);

// ---- apprentissage de K : meilleurs jours récents ----
check('K1 échantillon : puissance / sinus de la hauteur', abs(energyManagerSolar::kSample(2000.0, 30.0, 300.0) - 4000.0) < 1);
check('K2 trop bas sur l\'horizon : pas d\'échantillon', energyManagerSolar::kSample(500.0, 8.0, 300.0) === null);
check('K3 production sous le minimum : pas d\'échantillon', energyManagerSolar::kSample(100.0, 40.0, 300.0) === null);
$st = array();
check('K4 rien appris : K inconnu', energyManagerSolar::kValue($st, null) === null);
check('K5 en attendant : la pointe du jour sert de K', energyManagerSolar::kValue($st, 5000.0) == 5000.0);
$st = energyManagerSolar::kUpdate($st, '20261210', 6000.0);
$st = energyManagerSolar::kUpdate($st, '20261210', 5000.0);
check('K6 une journée garde sa meilleure valeur', $st['days']['20261210'] == 6000.0);
foreach (array('20261211' => 9000.0, '20261212' => 3000.0, '20261213' => 8000.0, '20261214' => 7000.0) as $d => $v) {
	$st = energyManagerSolar::kUpdate($st, $d, $v);
}
check('K7 K = moyenne des 3 meilleurs jours (9000, 8000, 7000)', abs(energyManagerSolar::kValue($st, null) - 8000.0) < 1);
$st = array();
for ($i = 1; $i <= 20; $i++) {
	$st = energyManagerSolar::kUpdate($st, sprintf('202611%02d', $i), 1000.0 * $i);
}
check('K8 seuls les 14 derniers jours sont gardés', count($st['days']) === 14 && !isset($st['days']['20261101']) && isset($st['days']['20261120']));
$st = energyManagerSolar::kUpdate(array('days' => array('20261201' => 100.0)), '20261202', 4000.0);
check('K9 moins de 3 jours : moyenne des jours connus', abs(energyManagerSolar::kValue($st, null) - 2050.0) < 1);

// ---- heure de lever / coucher lue sur une commande info (clockMinute) ----
$cm = function ($v, $tz = 0) { return energyManagerSolar::clockMinute($v, $tz); };
check('H1 « 8:41 » = 521 min', $cm('8:41') === 521);
check('H2 « 08:41:30 » (avec secondes) = 521 min', $cm('08:41:30') === 521);
check('H3 « 8h41 » = 521 min', $cm('8h41') === 521);
check('H4 nombre 841 (format HMM de Jeedom) = 521 min', $cm(841) === 521 && $cm('841') === 521);
check('H5 « 0841 » et 1705 = 521 et 1025 min', $cm('0841') === 521 && $cm(1705) === 1025);
check('H6 horodatage Unix : 7 h 41 UTC avec tz 60 = 8 h 41 = 521 min', $cm(gmmktime(7, 41, 0, 12, 17, 2026), 60) === 521);
check('H7 valeurs illisibles : null', $cm('abc') === null && $cm('') === null && $cm(null) === null && $cm('25:00') === null && $cm(2575) === null && $cm('8:75') === null);
check('H8 zéro (commande sans valeur) : null', $cm(0) === null && $cm('0') === null);
check('H9 nombre décimal ambigu (« 17.05 », « 8,41 ») : null plutôt qu\'une heure fausse', $cm('17.05') === null && $cm(17.05) === null && $cm('8,41') === null);
check('H10 entier écrit avec une décimale nulle (« 841.0 ») : lu comme 841', $cm('841.0') === 521);
// ---- azimut du soleil (v0.31.0) ----
$az = function ($h, $m = 0, $mo = 6, $d = 21) { return energyManagerSolar::azimuth(48.0, 0.0, gmmktime($h, $m, 0, $mo, $d, 2026)); };
check('AZ1 midi solaire : plein sud', abs($az(12, 2) - 180) < 3);
check('AZ2 le matin à l\'est, le soir à l\'ouest', $az(7) > 60 && $az(7) < 110 && $az(17) > 250 && $az(17) < 300);
check('AZ3 lever d\'hiver au sud-est', $az(8, 0, 12, 21) > 120 && $az(8, 0, 12, 21) < 135);


echo PHP_EOL . ($fail === 0 ? 'Tous les tests passent.' : $fail . ' test(s) en échec.') . PHP_EOL;
exit($fail === 0 ? 0 : 1);
