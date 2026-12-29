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
check('H2 maison moins équipements : heure trop vidée mise en commun avec sa voisine (0,5 kWh à deux), jamais négatif', abs($s[$t0] - 0.25) < 1e-9 && abs($s[$t0 + 3600] - 0.25) < 1e-9);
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

// ---- clims : leur énergie n'est retirée de la maison que pendant les heures où le plugin les pilote (0.28.2) ----
$cl = array();
for ($hh = 0; $hh < 24; $hh++) { $cl[$t0 + $hh * 3600] = 0.8 + $hh / 100; }
$hrs = function ($arr) { $o = array(); foreach ($arr as $ts => $v) { $o[] = (int) gmdate('G', $ts); } return $o; };
$k = energyManagerHabits::pilotedHours($cl, 360, array(), 1140);
check('K1 soir 19 h, marge 30 min : heures 6 à 19 gardées, la nuit et l\'heure de 20 h écartées', $hrs($k) === range(6, 19));
check('K1b les valeurs gardées sont inchangées', abs($k[$t0 + 10 * 3600] - 0.9) < 1e-9);
$k = energyManagerHabits::pilotedHours($cl, 360, array(), 1170);
check('K2 soir 19 h 30 : la clim peut tourner jusqu\'à 20 h (arrêt après 30 min), l\'heure de 20 h est libre', $hrs($k) === range(6, 19));
$k = energyManagerHabits::pilotedHours($cl, 360, array(), 1171);
check('K3 soir 19 h 31 : l\'heure de 20 h est encore pilotée', $hrs($k) === range(6, 20));
$d2 = $t0 + 86400;
$both = $cl + array($d2 + 10 * 3600 => 1.0, $d2 + 17 * 3600 => 1.0, $d2 + 20 * 3600 => 1.0);
$k = energyManagerHabits::pilotedHours($both, 360, array(gmdate('Ymd', $t0) => 1020, gmdate('Ymd', $d2) => 1260), 1140);
check('K4 le soir de chaque jour compte : lundi (17 h) garde 17 h mais plus 18 h, mardi (21 h) garde 17 h et 20 h', isset($k[$t0 + 17 * 3600]) && !isset($k[$t0 + 18 * 3600]) && isset($k[$d2 + 17 * 3600]) && isset($k[$d2 + 20 * 3600]));
$k = energyManagerHabits::pilotedHours($both, 360, array(gmdate('Ymd', $t0) => 1020), 1140);
check('K5 jour sans soir connu : le soir par défaut', isset($k[$d2 + 17 * 3600]) && !isset($k[$d2 + 20 * 3600]));
check('K6 série vide : vide', energyManagerHabits::pilotedHours(array(), 360, array(), 1140) === array());
$house = array_fill_keys(array_keys($cl), 1.5);
$s = energyManagerHabits::subtract($house, array(energyManagerHabits::pilotedHours($cl, 360, array(), 1140)));
check('K7 maison moins clims pilotées : la clim de nuit et de soirée reste dans la maison (habitudes d\'été), celle de midi est retirée', abs($s[$t0 + 2 * 3600] - 1.5) < 1e-9 && abs($s[$t0 + 22 * 3600] - 1.5) < 1e-9 && abs($s[$t0 + 12 * 3600] - (1.5 - 0.92)) < 1e-9);

// ---- compteurs d'énergie du jour : conversion en kWh d'après l'unité de la commande ----
check('U1 en kWh : inchangé', energyManagerHabits::toKwh(4.84, 'kWh') === 4.84 && energyManagerHabits::toKwh(4.84, 'KWH') === 4.84);
check('U2 en Wh : divisé par 1000', abs(energyManagerHabits::toKwh(5917, 'Wh') - 5.917) < 1e-9 && abs(energyManagerHabits::toKwh(5917, ' wh ') - 5.917) < 1e-9);
check('U3 en MWh : multiplié par 1000', abs(energyManagerHabits::toKwh(0.004, 'MWh') - 4.0) < 1e-9);
check('U4 sans unité : pris pour des kWh', energyManagerHabits::toKwh(10.14, '') === 10.14);
check('U5 valeur non numérique : inconnue', energyManagerHabits::toKwh('abc', 'kWh') === null && energyManagerHabits::toKwh(null, 'Wh') === null);
/* ---------- v0.31.0 : énergie d'un équipement relevée une heure trop tôt ---------- */
// maison 0,6 kWh/h + ballon 1,5 (14 h) et 1,7 (15 h) ; son compteur place 2,9 à 14 h et 0,3 à 15 h
$s = energyManagerHabits::subtract(array($t0 => 0.6, $t0 + 3600 => 2.1, $t0 + 7200 => 2.3, $t0 + 10800 => 0.6), array(array($t0 + 3600 => 2.9, $t0 + 7200 => 0.3)));
check('S5 heure vidée par le décalage : mise en commun avec sa voisine (0,6 chacune)', abs($s[$t0 + 3600] - 0.6) < 0.01 && abs($s[$t0 + 7200] - 0.6) < 0.01);
check('S5b les heures normales ne changent pas', $s[$t0] == 0.6 && $s[$t0 + 10800] == 0.6);
$s = energyManagerHabits::subtract(array($t0 => 1.0, $t0 + 3600 => 0.5), array(array($t0 => 4.0)));
check('S6 rien à récupérer chez la voisine : heure inconnue plutôt que zéro', !isset($s[$t0]) && $s[$t0 + 3600] == 0.5);
$s = energyManagerHabits::subtract(array($t0 => 0.0, $t0 + 3600 => 0.5), array());
check('S7 maison vraiment à zéro, sans équipement : gardée', $s[$t0] === 0.0);


echo PHP_EOL . ($fail === 0 ? 'Tous les tests passent.' : $fail . ' test(s) en échec.') . PHP_EOL;
exit($fail === 0 ? 0 : 1);
