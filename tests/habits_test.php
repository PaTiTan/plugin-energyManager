<?php
/**
 * Tests des habitudes de consommation (sans Jeedom).
 * Lancer :  php tests/habits_test.php
 */
require_once __DIR__ . '/../core/class/energyManagerHabits.class.php';
date_default_timezone_set('UTC');

$fail = 0;
function check($name, $cond) {
	global $fail;
	echo ($cond ? '[ OK ] ' : '[FAIL] ') . $name . PHP_EOL;
	if (!$cond) {
		$fail++;
	}
}

$t0 = gmmktime(0, 0, 0, 11, 2, 2026); // lundi 02/11/2026 00:00 UTC
$h = energyManagerHabits::hourlyKwh(array(array($t0 - 600, 1000), array($t0 + 1800, 3000)), $t0, $t0 + 7200);
check('H1 deux heures : 2 kWh puis 3 kWh', abs($h[$t0] - 2.0) < 0.001 && abs($h[$t0 + 3600] - 3.0) < 0.001);
$h = energyManagerHabits::hourlyKwh(array(array($t0 + 1800, 1000)), $t0, $t0 + 3600);
check('H1b heure couverte à 50 % : absente', !isset($h[$t0]));
$h = energyManagerHabits::hourlyKwh(array(array($t0 - 10, -200)), $t0, $t0 + 3600);
check('H1c puissance négative : 0', $h[$t0] == 0);
$s = energyManagerHabits::subtract(array($t0 => 3.0, $t0 + 3600 => 1.0), array(array($t0 => 2.5), array($t0 => 1.0)));
check('H2 maison moins équipements, plancher 0', $s[$t0] == 0 && $s[$t0 + 3600] == 1.0);
// 5 semaines : 0,5 kWh à toutes les heures, 1,5 kWh le lundi à 19 h
$hourly = array();
for ($d = 0; $d < 35; $d++) { for ($hh = 0; $hh < 24; $hh++) { $ts = $t0 + $d * 86400 + $hh * 3600; $hourly[$ts] = ($d % 7 === 0 && $hh === 19) ? 1.5 : 0.5; } }
$today = $t0 + 35 * 86400;
$g = energyManagerHabits::grid($hourly, 5, $today);
check('H3 grille complète', $g['grid'] !== null && $g['days'] === 35 && $g['complete'] === true);
check('H3b lundi 19 h = 1,5 ; mardi 19 h = 0,5', abs($g['grid'][0 * 24 + 19] - 1.5) < 0.001 && abs($g['grid'][1 * 24 + 19] - 0.5) < 0.001);
$hourly[$t0 + 7 * 86400 + 19 * 3600] = 9.0; // un lundi exceptionnel
check('H4 pic d\'un jour écarté par la médiane', abs(energyManagerHabits::grid($hourly, 5, $today)['grid'][19] - 1.5) < 0.001);
$short = $hourly; for ($hh = 0; $hh < 6; $hh++) { unset($short[$t0 + 14 * 86400 + $hh * 3600]); }
check('H5 jour à 18 h mesurées : écarté', energyManagerHabits::grid($short, 5, $today)['days'] === 34);
check('H5b jour exclu (absence)', energyManagerHabits::grid($hourly, 5, $today, array(gmdate('Ymd', $t0 + 21 * 86400)))['days'] === 34);
$few = array_slice($hourly, 0, 6 * 24, true);
check('H6 moins de 7 jours : pas de grille', energyManagerHabits::grid($few, 5, $today)['grid'] === null);
$g2 = array_fill(0, 168, null); $g2[2 * 24 + 8] = 0.9; $g2[3 * 24 + 8] = 0.7; $g2[4 * 24 + 8] = 0.8;
check('H7 case vide : médiane de l\'heure, sinon talon', abs(energyManagerHabits::cell($g2, 0, 8, 0.4) - 0.8) < 0.001 && abs(energyManagerHabits::cell($g2, 0, 9, 0.4) - 0.4) < 0.001);
check('H7b sans grille : 24 × talon', energyManagerHabits::day(null, 3, 0.4) == array_fill(0, 24, 0.4));
$txt = energyManagerHabits::toText($g2);
check('H8 texte aller-retour', energyManagerHabits::fromText($txt) == $g2 && substr_count($txt, ';') === 167);
check('H8b texte illisible : null', energyManagerHabits::fromText('1;2;3') === null);

// Source incohérente : un équipement qui « consomme » plus que la maison entière (historique qui ne revient pas à 0)
$hs = array(0 => 1.0, 3600 => 1.0, 7200 => 1.0);
check('H9 équipement plus gros que la maison : incohérent', energyManagerHabits::incoherent(array(0 => 2.0, 3600 => 2.0, 7200 => 2.0), $hs) === true);
check('H9b équipement plausible : gardé', energyManagerHabits::incoherent(array(0 => 0.0, 3600 => 0.4, 7200 => 0.2), $hs) === false);
check('H9c équipement sans mesure : pas incohérent', energyManagerHabits::incoherent(array(), $hs) === false);

// ---- compteur d'énergie (kWh) : énergie de chaque heure ----
$d0 = mktime(0, 0, 0, 12, 1, 2026);
$t = function ($h, $m = 0) use ($d0) { return $d0 + $h * 3600 + $m * 60; };
$c = energyManagerHabits::hourlyFromCounter(array(array($t(9), 5.0), array($t(10), 5.0), array($t(11), 7.0), array($t(12), 7.0)), $t(9), $t(12));
check('C1 compteur cumulé : 2 kWh dans l\'heure où il monte, 0 ailleurs', abs($c[$t(10)] - 2.0) < 1e-9 && $c[$t(9)] == 0.0 && $c[$t(11)] == 0.0);
$c = energyManagerHabits::hourlyFromCounter(array(array($t(9), 3.0), array($t(10), 5.0), array($t(10, 30), 0.0), array($t(11), 1.5)), $t(9), $t(11));
check('C2 remise à zéro du compteur (du jour) : l\'énergie d\'après la remise à zéro est comptée', abs($c[$t(9)] - 2.0) < 1e-9 && abs($c[$t(10)] - 1.5) < 1e-9);
// l'historique n'enregistre un point que quand la valeur change : après un long silence, l'énergie est arrivée juste avant le relevé
$c = energyManagerHabits::hourlyFromCounter(array(array($t(9, 30), 1.0), array($t(11, 30), 5.0)), $t(9), $t(12));
check('C3 long silence puis 4 kWh : l\'énergie est placée juste avant le relevé (11 h), pas étalée sur la nuit', !isset($c[$t(9)]) && abs($c[$t(10)]) < 1e-9 && abs($c[$t(11)] - 4.0) < 1e-9);
$c = energyManagerHabits::hourlyFromCounter(array(array($t(15, 30), 3.6), array($t(24 + 14), 0.6), array($t(24 + 14, 20), 2.4)), $t(15), $t(24 + 15));
check('C3b compteur du jour sans point à zéro : les 0,6 kWh du lendemain sont juste avant le relevé (13 h), les 1,8 kWh suivants à 14 h, rien la nuit', abs($c[$t(24 + 13)] - 0.6) < 1e-9 && abs($c[$t(24 + 14)] - 1.8) < 1e-9 && abs($c[$t(20)]) < 1e-9 && abs($c[$t(24 + 3)]) < 1e-9);
$c = energyManagerHabits::hourlyFromCounter(array(array($t(11), 2.0), array($t(11, 30), 2.5)), $t(9), $t(13));
check('C4b heures avant le premier relevé absentes, après le dernier : 0 kWh (valeur gardée)', !isset($c[$t(9)]) && !isset($c[$t(10)]) && isset($c[$t(12)]) && $c[$t(12)] == 0.0);
check('C5 aucun relevé : rien', energyManagerHabits::hourlyFromCounter(array(), $t(9), $t(12)) === array());
$c = energyManagerHabits::hourlyFromCounter(array(array($t(9), 100.0), array($t(10), 101.0), array($t(11), 103.5)), $t(9), $t(12));
check('C6 compteur cumulé haut (jamais remis à zéro) : seule la différence compte', abs($c[$t(9)] - 1.0) < 1e-9 && abs($c[$t(10)] - 2.5) < 1e-9);

// ---- énergie du jour (kWh) : intégrée cycle après cycle depuis les puissances mesurées ----
$z = energyManagerHabits::dayTotalsStep(array(), 3600, array('pv' => 2000.0, 'grid' => 500.0, 'house' => 1500.0, 'batt' => 1000.0));
$k = energyManagerHabits::dayTotalsKwh($z);
check('T1 une heure : 2 kWh solaire, 0,5 kWh achetés, 1,5 kWh maison, 1 kWh chargés', abs($k['pv'] - 2.0) < 1e-9 && abs($k['imp'] - 0.5) < 1e-9 && abs($k['house'] - 1.5) < 1e-9 && abs($k['bin'] - 1.0) < 1e-9 && $k['exp'] == 0.0 && $k['bout'] == 0.0);
$z = energyManagerHabits::dayTotalsStep($z, 1800, array('pv' => 0.0, 'grid' => -200.0, 'house' => 800.0, 'batt' => -600.0));
$k = energyManagerHabits::dayTotalsKwh($z);
check('T2 demi-heure ensuite : renvoi au réseau et décharge comptés à part, le reste s\'additionne', abs($k['exp'] - 0.1) < 1e-9 && abs($k['bout'] - 0.3) < 1e-9 && abs($k['pv'] - 2.0) < 1e-9 && abs($k['house'] - 1.9) < 1e-9);
$z = energyManagerHabits::dayTotalsStep($z, 600, array('pv' => null, 'grid' => 'x', 'house' => null, 'batt' => null));
check('T3 mesure absente ou illisible : rien d\'ajouté pour cette grandeur', energyManagerHabits::dayTotalsKwh($z) == $k);
$z0 = energyManagerHabits::dayTotalsStep(array(), 0, array('pv' => 5000.0, 'grid' => 0.0, 'house' => 1.0, 'batt' => 0.0));
check('T4 durée nulle : rien d\'ajouté', energyManagerHabits::dayTotalsKwh($z0)['pv'] == 0.0);
check('T5 aucune donnée : zéros', energyManagerHabits::dayTotalsKwh(array()) === array('pv' => 0.0, 'imp' => 0.0, 'exp' => 0.0, 'house' => 0.0, 'bin' => 0.0, 'bout' => 0.0));

echo PHP_EOL . ($fail === 0 ? 'Tous les tests passent.' : $fail . ' test(s) en échec.') . PHP_EOL;
exit($fail === 0 ? 0 : 1);
