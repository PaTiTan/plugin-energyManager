<?php
/**
 * Tests du bilan quotidien et de la prudence apprise (sans Jeedom).
 * Lancer :  php tests/bilan_test.php
 */
require_once __DIR__ . '/../core/class/energyManagerBilan.class.php';
date_default_timezone_set('UTC');

$fail = 0;
function check($name, $cond) {
	global $fail;
	echo ($cond ? '[ OK ] ' : '[FAIL] ') . $name . PHP_EOL;
	if (!$cond) {
		$fail++;
	}
}

$B = 'energyManagerBilan';
$t0 = gmmktime(12, 0, 0, 12, 16, 2026);
$s = array('pv' => 0, 'hidden' => 0, 'grid' => 1000, 'batt' => 0, 'soc' => 50, 'mode' => 'R', 'slot' => 'HC', 'fc' => null, 'p_hp' => 0.25, 'p_hc' => 0.18);

/* BL1 : accumulation */
$r = $B::step(array(), $t0, $s);
check('BL1a premier échantillon : rien à clore, aucune énergie', $r['closed'] === null && $r['d']['day'] === '20261216' && $r['d']['hc'] == 0);
$d = $B::step($r['d'], $t0 + 60, $s)['d'];
check('BL1b 1000 W d\'achat HC pendant 60 s = 60000 Ws, rien en HP', $d['hc'] == 60000 && $d['hp'] == 0 && $d['secs'] == 60 && $d['ms']['R'] == 60);
$d = $B::step($d, $t0 + 120, array_merge($s, array('grid' => -500, 'slot' => 'HP')))['d'];
check('BL1c renvoi de 500 W pendant 60 s = 30000 Ws', $d['exp'] == 30000 && $d['hp'] == 0);
$d = $B::step($d, $t0 + 120 + 3600, $s)['d'];
check('BL1d intervalle plafonné à 120 s', $d['hc'] == 60000 + 120000 && $d['secs'] == 60 + 60 + 120);
$d = $B::step($d, $t0 + 120 + 3600 + 60, array_merge($s, array('pv' => 2000, 'hidden' => 500, 'batt' => 800, 'grid' => 0, 'mode' => 'S')))['d'];
check('BL1e solaire, bridé estimé, charge et mode simulation', $d['pv'] == 120000 && $d['hid'] == 30000 && $d['bin'] == 48000 && $d['ms']['S'] == 60);
$d = $B::step($d, $t0 + 120 + 3600 + 120, array_merge($s, array('batt' => -300, 'grid' => 0, 'soc' => 47, 'fc' => 6.0)))['d'];
check('BL1f décharge, SOC début et fin, prévision maximale du jour', $d['bout'] == 18000 && $d['soc0'] == 50 && $d['soc1'] == 47 && $d['fc'] == 6.0);

/* BL2 : ligne de jour */
$acc = array('day' => '20261216', 't' => 0, 'hp' => 3.6e6, 'hc' => 1.8e6, 'exp' => 0.0, 'pv' => 7.2e6, 'hid' => 0.0, 'bin' => 0.0, 'bout' => 0.0, 'secs' => 86400,
	'ms' => array('R' => 86400, 'S' => 0, 'D' => 0), 'soc0' => 40.0, 'soc1' => 35.0, 'fc' => 5.0, 'p_hp' => 0.25, 'p_hc' => 0.1);
$row = $B::row($acc);
check('BL2 kWh, coût figé au prix du jour, jour complet, mode, prévision', $row['hp'] == 1.0 && $row['hc'] == 0.5 && $row['pv'] == 2.0 && $row['cost'] == 0.30 && $row['ok'] === 1 && $row['mode'] === 'R' && $row['fc'] == 5.0);

/* BL3 : changement de jour */
$r = $B::step($acc, $t0 + 86400, $s);
check('BL3 le jour change : l\'ancien est clos avec ses mesures, le nouveau repart à zéro', $r['closed']['day'] === '20261216' && $r['closed']['hp'] == 3.6e6 && $r['d']['day'] === '20261217' && $r['d']['hp'] == 0);

/* BL4 : prix */
$noPrice = $acc;
$noPrice['p_hp'] = null;
check('BL4a prix absent : pas de coût (null, jamais 0)', $B::row($noPrice)['cost'] === null);
check('BL4b prix saisi avec virgule ou illisible', $B::price('0,25') == 0.25 && $B::price(' 0.1 ') == 0.1 && $B::price('') === null && $B::price('abc') === null && $B::price('0') === null);

/* BL5 : jour complet = au moins 80 % mesuré */
$z = $acc;
$z['secs'] = 0;
check('BL5a jour sans mesure : incomplet, aucune division par zéro', $B::row($z)['ok'] === 0);
$z['secs'] = 69119;
check('BL5b 69119 s : incomplet', $B::row($z)['ok'] === 0);
$z['secs'] = 69120;
check('BL5c 69120 s (80 %) : complet', $B::row($z)['ok'] === 1);

/* BL6 : texte de configuration */
$mk = function ($day, $hp, $hc, $exp, $pv, $bin, $bout, $s0, $s1, $cost, $ok, $mode, $fc, $hid = 0.0) {
	return array('day' => $day, 'hp' => $hp, 'hc' => $hc, 'exp' => $exp, 'pv' => $pv, 'hid' => $hid, 'bin' => $bin, 'bout' => $bout, 'soc0' => $s0, 'soc1' => $s1,
		'cost' => $cost, 'ok' => $ok, 'mode' => $mode, 'fc' => $fc);
};
$a = $mk('20261201', 4.0, 2.0, 0.0, 5.0, 3.0, 2.0, 40.0, 42.0, 1.5, 1, 'R', 8.0);
$line = $B::format($a);
check('BL6a format sans JSON, 14 champs', strpos($line, '{') === false && count(explode(';', $line)) === 14);
check('BL6b aller-retour', $B::parse($line) == array($a));
$bad = $line . '|garbage|20261202;x;1;1;1;1;1;1;1;1;;1;R;|' . $B::format($mk('20261203', 1, 1, 0, 1, 0, 0, null, null, null, 0, 'S', null));
$p = $B::parse($bad);
check('BL6c lignes illisibles ignorées, les autres lues', count($p) === 2 && $p[1]['day'] === '20261203' && $p[1]['cost'] === null && $p[1]['soc0'] === null);
$t = $B::addRow($line, $mk('20261201', 9.0, 0, 0, 0, 0, 0, null, null, null, 1, 'R', null));
check('BL6d même jour : remplacé', count($B::parse($t)) === 1 && $B::parse($t)[0]['hp'] == 9.0);
$t = '';
for ($i = 0; $i < 405; $i++) {
	$t = $B::addRow($t, $mk(gmdate('Ymd', $t0 - (405 - $i) * 86400), 1, 1, 0, 0, 0, 0, null, null, null, 1, 'R', null));
}
$all = $B::parse($t);
check('BL6e 400 jours au plus, les plus anciens perdus, ordre croissant', count($all) === 400 && $all[0]['day'] < $all[399]['day'] && $all[399]['day'] === gmdate('Ymd', $t0 - 86400));

/* BL7 : résumé, mois, saison, pertes de batterie */
$b = $mk('20270105', 2.0, 0.0, 1.0, 3.0, 0.0, 0.0, null, null, 2.0, 1, 'R', 6.0);
$sum = $B::summary(array($a, $b), array(), $t0, 10.0);
$m = null;
foreach ($sum['months'] as $x) { if ($x['k'] === '202612') { $m = $x; } }
check('BL7a mois : autoconsommation, autonomie (maison = pv + achat − renvoi + décharge − charge), pertes estimées',
	$m !== null && $m['n'] === 1 && $m['auto'] == 100 && $m['auton'] == 40 && abs($m['loss'] - 0.8) < 1e-9 && $m['cost'] == 1.5);
check('BL7b décembre et janvier : même saison', count($sum['seasons']) === 1 && $sum['seasons'][0]['k'] === '2026H' && $sum['seasons'][0]['n'] === 2 && $sum['seasons'][0]['cost'] == 3.5);
$sum = $B::summary(array($a), $acc, $t0, 10.0);
check('BL7c aujourd\'hui en tête des jours, puis les jours clos du plus récent au plus ancien', $sum['days'][0]['today'] === true && $sum['days'][0]['k'] === '20261216' && $sum['days'][1]['k'] === '20261201');

/* BL8 : comparaison piloté / référence */
$rows = array($mk('20261201', 1, 1, 0, 1, 0, 0, null, null, 1.0, 1, 'R', null), $mk('20261202', 1, 1, 0, 1, 0, 0, null, null, 3.0, 1, 'R', null),
	$mk('20261203', 1, 1, 0, 1, 0, 0, null, null, 4.0, 1, 'S', null), $mk('20261204', 1, 1, 0, 1, 0, 0, null, null, 9.0, 0, 'D', null));
$sum = $B::summary($rows, array(), $t0, 10.0);
check('BL8a coût moyen d\'un jour complet : piloté et référence, jour incomplet exclu', $sum['months'][0]['cp'] == 2.0 && $sum['months'][0]['cr'] == 4.0);
$sum = $B::summary(array_slice($rows, 0, 2), array(), $t0, 10.0);
check('BL8b sans jour de référence : null', $sum['months'][0]['cp'] == 2.0 && $sum['months'][0]['cr'] === null);

/* BL9 : prudence apprise */
$ratios = function ($rs, $fc = 5.0, $ok = 1, $from = 1) use ($mk) {
	$out = array();
	foreach ($rs as $i => $r) {
		$out[] = $mk(gmdate('Ymd', gmmktime(12, 0, 0, 12, $from + $i, 2026)), 0, 0, 0, $fc * $r, 0, 0, null, null, null, $ok, 'R', $fc);
	}
	return $out;
};
$res = $B::ratio($ratios(array_fill(0, 9, 0.5)), $t0);
check('BL9a moins de 10 jours : pas de rapport appris, le texte dit où on en est', $res['ratio'] === null && $res['n'] === 9 && strpos($res['text'], '9') !== false);
$res = $B::ratio($ratios(array(0.5, 0.6, 0.7, 0.8, 0.9, 1.0, 1.1, 1.2, 1.3, 1.4)), $t0);
check('BL9b 10 jours : 20e centile (atteint ou dépassé 8 jours sur 10)', abs($res['ratio'] - 0.7) < 1e-9 && $res['n'] === 10 && strpos($res['text'], '70 %') !== false);
$more = array_merge($ratios(array(0.5, 0.6, 0.7, 0.8, 0.9, 1.0, 1.1, 1.2, 1.3, 1.4)), $ratios(array(0.01), 0.5, 1, 11), $ratios(array(0.01), 5.0, 0, 12),
	array($mk('20261101', 0, 0, 0, 0.1, 0, 0, null, null, null, 1, 'R', 5.0)));
check('BL9c exclus : prévision < 1 kWh, jour incomplet, plus de 30 jours', abs($B::ratio($more, $t0)['ratio'] - 0.7) < 1e-9 && $B::ratio($more, $t0)['n'] === 10);
check('BL9d jamais plus que la prévision normale', $B::ratio($ratios(array_fill(0, 10, 1.5)), $t0)['ratio'] == 1.0);
$h = $mk('20261201', 0, 0, 0, 1.0, 0, 0, null, null, null, 1, 'R', 3.0, 0.5);
$res = $B::ratio(array_merge(array_fill(0, 10, $h)), $t0);
check('BL9e le soleil bridé estimé compte dans le soleil atteint', abs($res['ratio'] - 0.5) < 1e-9);

/* BL11 : le rapport appris remplace le scénario pessimiste de Solcast (aujourd'hui et demain), sans dépasser la prévision normale */
$fc = array('kwh' => 8.0, 'low_kwh' => 2.0, 'hourly' => array(), 'tomorrow' => array('kwh' => 6.0, 'low_kwh' => 1.0, 'hourly' => array()));
$o = $B::applyRatio($fc, 0.6);
check('BL11a aujourd\'hui et demain : pessimiste = normal × rapport', abs($o['low_kwh'] - 4.8) < 1e-9 && abs($o['tomorrow']['low_kwh'] - 3.6) < 1e-9 && $o['kwh'] == 8.0);
$o = $B::applyRatio(array('kwh' => null, 'low_kwh' => null, 'hourly' => null, 'tomorrow' => null), 0.6);
check('BL11b prévision inconnue : rien d\'inventé', $o['low_kwh'] === null && $o['tomorrow'] === null);
/* BL12 : étalonnage de la prévision normale (v0.30.3) : médiane de « soleil atteint / prévision » sur 14 jours, bornée à 0,5–1, dès 5 jours */
$rc = function ($rs, $fc = 5.0, $ok = 1, $from = 5) use ($ratios) { return $ratios($rs, $fc, $ok, $from); }; // jours du 5 au 15/12, dans la fenêtre
$res = $B::calib($rc(array(0.6, 0.7, 0.65, 0.8)), $t0);
check('BL12a moins de 5 jours : pas d\'étalonnage, le texte dit où on en est', $res['k'] === null && $res['n'] === 4 && strpos($res['text'], '4') !== false);
$res = $B::calib($rc(array(0.6, 0.7, 0.65, 0.8, 0.9)), $t0);
check('BL12b 5 jours : médiane 0,7', abs($res['k'] - 0.7) < 1e-9 && $res['n'] === 5 && strpos($res['text'], '70 %') !== false);
check('BL12c bornée à 0,5 (prévision très optimiste)', $B::calib($rc(array_fill(0, 6, 0.2)), $t0)['k'] == 0.5);
check('BL12d bornée à 1 (jamais au-dessus de Solcast)', $B::calib($rc(array_fill(0, 6, 1.4)), $t0)['k'] == 1.0);
$old = array_merge($rc(array_fill(0, 5, 0.9)), $rc(array_fill(0, 5, 0.6)));
foreach ($old as $i => $r) { if ($i < 5) { $old[$i]['day'] = '20261101'; } }
check('BL12e jours de plus de 14 jours exclus', $B::calib($old, $t0)['n'] === 5 && abs($B::calib($old, $t0)['k'] - 0.6) < 1e-9);
$fc = array('kwh' => 10.0, 'low_kwh' => 9.0, 'hourly' => array(12 => 2.0, 13 => null), 'tomorrow' => array('kwh' => 6.0, 'low_kwh' => 1.0, 'hourly' => array(12 => 1.0)));
$o = $B::applyCalib($fc, 0.7);
check('BL12f prévision normale × 0,7 aujourd\'hui et demain, profil horaire compris', abs($o['kwh'] - 7.0) < 1e-9 && abs($o['hourly'][12] - 1.4) < 1e-9 && $o['hourly'][13] === null
	&& abs($o['tomorrow']['kwh'] - 4.2) < 1e-9 && abs($o['tomorrow']['hourly'][12] - 0.7) < 1e-9);
check('BL12g scénario bas jamais au-dessus de la prévision étalonnée', abs($o['low_kwh'] - 7.0) < 1e-9 && abs($o['tomorrow']['low_kwh'] - 1.0) < 1e-9);
$o = $B::applyCalib(array('kwh' => null, 'low_kwh' => null, 'hourly' => null, 'tomorrow' => null), 0.7);
check('BL12h prévision inconnue : rien d\'inventé', $o['kwh'] === null && $o['tomorrow'] === null);

/* ---------- BH : étalonnage heure par heure (v0.31.0) ---------- */
$fc24 = array_fill(0, 24, 0.0); $fc24[10] = 1.0; $fc24[14] = 1.0;
$d0 = mktime(0, 0, 0, 12, 10, 2026);
$acc = array(); $closed = null;
for ($t = $d0; $t <= $d0 + 86400; $t += 60) {
	$h = (int) date('G', $t);
	$r = $B::hoursStep($acc, $t, ($h === 10) ? 900 : (($h === 14) ? 500 : 0), 0, ($h >= 6) ? $fc24 : null);
	$acc = $r['d'];
	if ($r['closed'] !== null) { $closed = $r['closed']; }
}
$row = $B::hoursRow($closed);
check('BH1 jour fermé : soleil réel par heure et prévision du matin', $row !== null && $row['day'] === '20261210' && abs($row['pv'][10] - 0.9) < 0.02 && abs($row['pv'][14] - 0.5) < 0.02 && $row['fc'][10] == 1.0);
$nofc = $closed; $nofc['fc'] = null;
check('BH2 sans prévision du matin : jour ignoré', $B::hoursRow($nofc) === null);
$hole = $closed; $hole['s'][10] = 600;
check('BH3 heure ensoleillée mal mesurée (10 min) : jour ignoré', $B::hoursRow($hole) === null);
$txt = '';
for ($i = 1; $i <= 16; $i++) { $txt = $B::hoursAdd($txt, array_merge($row, array('day' => date('Ymd', $d0 + $i * 86400)))); }
$rows = $B::hoursParse($txt);
check('BH4 texte sans JSON, 14 jours gardés, relu à l\'identique', count($rows) === 14 && strpos($txt, '{') === false && strpos($txt, '[') === false && abs($rows[0]['pv'][10] - $row['pv'][10]) < 0.001 && $rows[13]['day'] === date('Ymd', $d0 + 16 * 86400));
$now = $d0 + 17 * 86400;
$hr = $B::hoursRatio($rows, $now, 0.7);
check('BH5 le matin garde ~89 %, l\'après-midi ~51 %', abs($hr['k'][10] - 0.89) < 0.02 && abs($hr['k'][14] - 0.51) < 0.02);
check('BH6 heure sans soleil prévu : étalonnage du jour entier', abs($hr['k'][3] - 0.7) < 1e-9);
check('BH7 moins de 5 jours : rien', $B::hoursRatio(array_slice($rows, -4), $now, 0.7)['k'] === null);
$big = $rows; foreach ($big as $i => $x) { $big[$i]['pv'][10] = 3.0; $big[$i]['pv'][14] = 0.0; }
$hb = $B::hoursRatio($big, $now, 0.7);
check('BH8 bornes : jamais au-dessus de Solcast, jamais sous 30 %', $hb['k'][10] == 1.0 && $hb['k'][14] == 0.3);
$k = array_fill(0, 24, 0.7); $k[10] = 0.9; $k[14] = 0.5;
$o = $B::applyHours(array('kwh' => 2.0, 'low_kwh' => 1.8, 'hourly' => $fc24, 'tomorrow' => array('kwh' => 4.0, 'low_kwh' => 1.0, 'hourly' => $fc24)), $k, 0.6);
check('BH9 chaque heure a son rapport, le total suit (2 × 70 %)', abs($o['hourly'][10] - 0.9) < 1e-9 && abs($o['hourly'][14] - 0.5) < 1e-9 && abs($o['kwh'] - 1.4) < 1e-9 && abs($o['low_kwh'] - 1.4) < 1e-9);
check('BH10 demain aussi', abs($o['tomorrow']['kwh'] - 2.8) < 1e-9 && abs($o['tomorrow']['low_kwh'] - 1.0) < 1e-9);
$o = $B::applyHours(array('kwh' => 2.0, 'low_kwh' => 1.8, 'hourly' => null, 'tomorrow' => null), $k, 0.6);
check('BH11 sans prévision horaire : étalonnage du jour entier', abs($o['kwh'] - 1.2) < 1e-9 && $o['hourly'] === null);

/* ---------- BR : prévision recalée en cours de journée (v0.31.1) ---------- */
$f24 = array_fill(0, 24, 0.0); foreach (array(9, 10, 11, 12, 13, 14) as $h) { $f24[$h] = 0.5; }
$fcR = array('kwh' => 3.0, 'low_kwh' => 2.4, 'hourly' => $f24, 'tomorrow' => array('kwh' => 5.0));
$dR = array('day' => '20261210', 'wh' => array_fill(0, 24, 0.0), 's' => array_fill(0, 24, 3600));
$dR['wh'][9] = 1500.0; $dR['wh'][10] = 1500.0; $dR['wh'][11] = 9999.0;
$at = $d0 + 11 * 3600 + 900; // 11 h 15 : les heures 9 et 10 sont finies (3 kWh pour 1 prévu) ; 11 h est en cours, non comptée
$o = $B::rebase($fcR, $dR, $at);
check('BR1 matin 3 fois meilleur que prévu : rapport prudent (3+2)/(1+2) = 1,67', abs($o['x'] - 5 / 3) < 0.001);
check('BR2 heures passées inchangées, heure en cours × 1,67', $o['fc']['hourly'][9] == 0.5 && abs($o['fc']['hourly'][11] - 0.5 * 5 / 3) < 0.001);
check('BR3 l\'effet s\'atténue dans l\'après-midi', abs($o['fc']['hourly'][13] - 0.5 * (1 + 2 / 3 * 0.64)) < 0.001);
$sumR = array_sum($o['fc']['hourly']);
check('BR4 total et scénario pessimiste suivent, demain inchangé', abs($o['fc']['kwh'] - $sumR) < 0.001 && abs($o['fc']['low_kwh'] / $o['fc']['kwh'] - 0.8) < 0.001 && $o['fc']['tomorrow']['kwh'] == 5.0);
check('BR5 stable pendant l\'heure (pas de nouveau plan à chaque cycle)', $B::rebase($fcR, $dR, $at + 1800)['fc'] === $o['fc']);
$dB = $dR; $dB['wh'] = array_fill(0, 24, 0.0);
check('BR6 matin sans soleil : prévision baissée', $B::rebase($fcR, $dB, $at)['x'] < 0.7);
$dH = $dR; $dH['s'][9] = 300; $dH['s'][10] = 300;
check('BR7 heures mal mesurées (démon arrêté) : rien', $B::rebase($fcR, $dH, $at)['x'] === null && $B::rebase($fcR, $dH, $at)['fc'] === $fcR);
check('BR8 mesures d\'un autre jour, ou pas de prévision horaire : rien', $B::rebase($fcR, array_merge($dR, array('day' => '20261209')), $at)['x'] === null && $B::rebase(array('kwh' => 3.0, 'hourly' => null), $dR, $at)['x'] === null);
$dX = $dR; $dX['wh'][9] = 90000.0;
check('BR9 borné à 2,5', $B::rebase($fcR, $dX, $at)['x'] == 2.5);


echo PHP_EOL . ($fail === 0 ? 'Tous les tests passent.' : $fail . ' test(s) en échec.') . PHP_EOL;
exit($fail === 0 ? 0 : 1);
