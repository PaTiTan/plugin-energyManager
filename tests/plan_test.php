<?php
/**
 * Tests du plan heure par heure (sans Jeedom).
 * Lancer :  php tests/plan_test.php
 */
require_once __DIR__ . '/../core/class/energyManagerPlan.class.php';

$fail = 0;
function check($name, $cond) {
	global $fail;
	echo ($cond ? '[ OK ] ' : '[FAIL] ') . $name . PHP_EOL;
	if (!$cond) {
		$fail++;
	}
}

$sun = array_fill(0, 24, 0.0); for ($h = 9; $h <= 16; $h++) { $sun[$h] = 2.5; } // 20 kWh
$cons = array_fill(0, 24, 0.5); // 12 kWh
$in = function ($over) use ($sun, $cons) { return array_merge(array('minute' => 0, 'soc' => 50, 'cap_kwh' => 10, 'target' => 100, 'soc_min' => 10, 'reserve' => 40,
	'eff' => 1.0, 'charge_max' => 3000, 'hc' => array(array(60, 420), array(840, 960)), 'hc_afternoon' => array(840, 960),
	'today' => array('sun' => $sun, 'cons' => $cons), 'tomorrow' => array('sun' => $sun, 'cons' => $cons), 'ecs' => array(),
	'grey' => false, 'grey_morning' => 360, 'grey_margin' => 5, 'evening' => 1140), $over); };
$p = energyManagerPlan::build($in(array()));
check('P1 nuit : la batterie fournit 0,5 kWh par heure', abs($p['days'][0]['soc'][1] - 45) < 0.01);
check('P2 batterie pleine dans la journée', $p['days'][0]['full_at'] !== null && $p['days'][0]['full_at'] >= 9 && $p['days'][0]['full_at'] <= 16);
check('P2b soleil en trop compté perdu', $p['days'][0]['lost'] > 0);
$p = energyManagerPlan::build($in(array('soc' => 60)));
check('P3 batterie suffisante : aucun achat', $p['days'][0]['edf_hc'] == 0 && $p['days'][0]['edf_hp'] == 0);
$p = energyManagerPlan::build($in(array('soc' => 10)));
check('P4 batterie au mini : 3 kWh en HC (1 h-7 h), 1,5 kWh en HP (0 h, 7 h, 8 h)', abs($p['days'][0]['edf_hc'] - 3.0) < 0.05 && abs($p['days'][0]['edf_hp'] - 1.5) < 0.05);
$p = energyManagerPlan::build($in(array('eff' => 0.81, 'soc' => 50, 'minute' => 600)));
check('P5 pertes : SOC plus bas qu\'à 100 %', $p['days'][0]['soc'][11] < energyManagerPlan::build($in(array('soc' => 50, 'minute' => 600)))['days'][0]['soc'][11]);
check('P5b heures passées : SOC inconnu', $p['days'][0]['soc'][5] === null);
$p = energyManagerPlan::build($in(array('tomorrow' => array('sun' => null, 'cons' => $cons))));
check('P6 demain inconnu : pas de période grise, known faux', $p['days'][1]['known'] === false && $p['days'][1]['grey_from'] === null);
$grey = array_fill(0, 24, 0.0); $grey[12] = 0.5;
$p = energyManagerPlan::build($in(array('soc' => 20, 'tomorrow' => array('sun' => $grey, 'cons' => $cons))));
check('P7 demain gris : période grise dès 6 h, batterie gardée', $p['days'][1]['grey_from'] === 6 && $p['days'][1]['soc'][7] >= $p['days'][1]['soc'][6]);
$p = energyManagerPlan::build($in(array('grey' => true, 'soc' => 30, 'minute' => 420)));
check('P7b garde en cours : levée à réserve + 5', $p['days'][0]['soc'][8] == 30 && $p['days'][0]['evening_soc'] > 45);
$ecsIn = array(array('power' => 2000, 'today' => 3.0, 'tomorrow' => 3.0));
$p = energyManagerPlan::build($in(array('ecs' => $ecsIn, 'today' => array('sun' => array_fill(0, 24, 0.0), 'cons' => $cons), 'minute' => 600)));
check('P8 ballon sans soleil : chauffé en HC l\'après-midi (3 kWh) + maison pendant la garde (1 kWh)', abs($p['days'][0]['edf_hc'] - 4.0) < 0.1);
$s = energyManagerPlan::summary(energyManagerPlan::build($in(array())), array('weekday_today' => 4, 'weekday_tomorrow' => 5, 'habits' => 'complete'));
check('P9 résumé du jour', strpos($s['line1'], 'Batterie pleine vers') === 0 && strpos($s['today'], 'un vendredi') !== false);
$s = energyManagerPlan::summary(energyManagerPlan::build($in(array('soc' => 20, 'tomorrow' => array('sun' => $grey, 'cons' => $cons)))), array('weekday_today' => 4, 'weekday_tomorrow' => 5, 'habits' => 'partial'));
check('P9b demain gris, habitudes partielles', $s['line2'] === 'Demain gris : période grise dès 6 h' && strpos($s['today'], 'habitudes partielles') !== false);
$s = energyManagerPlan::summary(energyManagerPlan::build($in(array('tomorrow' => array('sun' => null, 'cons' => $cons)))), array('weekday_today' => 4, 'weekday_tomorrow' => 5, 'habits' => 'none'));
check('P9c demain inconnu, pas d\'habitudes', $s['line2'] === 'Demain : prévision inconnue' && strpos($s['today'], 'talon') !== false);

// P9d. la raison de l'absence de prévision est écrite dans le texte du jour concerné
$s = energyManagerPlan::summary(energyManagerPlan::build($in(array('tomorrow' => array('sun' => null, 'cons' => $cons)))), array('weekday_today' => 4, 'weekday_tomorrow' => 5, 'habits' => 'complete', 'sun_why' => array(null, 'Solcast : équipement absent')));
check('P9d raison de la prévision inconnue', strpos($s['tomorrow'], 'soleil inconnu (pas de prévision : Solcast : équipement absent)') !== false && strpos($s['today'], 'soleil inconnu') === false);

// P10. Soleil normal et scénario « plus de nuages » dans les textes (affichage)
$s = energyManagerPlan::summary(energyManagerPlan::build($in(array())), array('weekday_today' => 4, 'weekday_tomorrow' => 5, 'habits' => 'complete', 'sun_n' => array(32.5, 30)));
check('P10 texte : soleil normal puis scénario prudent', strpos($s['today'], '32,5 kWh de soleil prévus (20 si plus de nuages)') !== false);
check('P10b demain : soleil normal dans la ligne 2', strpos($s['line2'], 'Demain : 30 kWh de soleil') === 0);
$s = energyManagerPlan::summary(energyManagerPlan::build($in(array())), array('weekday_today' => 4, 'weekday_tomorrow' => 5, 'habits' => 'complete'));
check('P10c sans soleil normal : texte inchangé', strpos($s['today'], '20 kWh de soleil prévus, la maison') !== false);

// v0.19 : garde de la batterie pendant des heures données (garde des heures creuses de la nuit)
$hcN = array(array(60, 420));
$base19 = $in(array('minute' => 20 * 60, 'soc' => 80, 'hc' => $hcN, 'tomorrow' => array('sun' => null, 'cons' => $cons))); // sans prévision : pas de période grise qui masquerait l'effet
$p0 = energyManagerPlan::build($base19);
$p1 = energyManagerPlan::build(array_merge($base19, array('hold_hours' => array(25, 26, 27, 28, 29, 30))));
check('P11 garde de 1 h à 7 h demain : la batterie ne se vide pas pendant ces heures', $p1['days'][1]['soc'][1] == $p1['days'][1]['soc'][7]
	&& $p0['days'][1]['soc'][7] < $p0['days'][1]['soc'][1]);
check('P11b moins d\'achats en heures pleines, plus en heures creuses', $p1['days'][1]['edf_hp'] < $p0['days'][1]['edf_hp'] && $p1['days'][1]['edf_hc'] > $p0['days'][1]['edf_hc']);

// prudence apprise : phrase ajoutée au texte du jour, étiquette du scénario pessimiste adaptée
$pl = energyManagerPlan::build($in(array()));
$ctx = array('weekday_today' => 4, 'weekday_tomorrow' => 5, 'habits' => 'complete', 'sun_n' => array(9.0, 5.0));
$s0 = energyManagerPlan::summary($pl, $ctx);
$s1 = energyManagerPlan::summary($pl, array_merge($ctx, array('prudence' => 'Prudence apprise : 72 % (30 jours).')));
check('P12 prudence apprise : phrase en fin du texte du jour, « si plus de nuages » remplacé', substr($s1['today'], -strlen('Prudence apprise : 72 % (30 jours).')) === 'Prudence apprise : 72 % (30 jours).'
	&& strpos($s1['today'], 'si plus de nuages') === false && strpos($s1['today'], 'avec la prudence apprise') !== false && strpos($s0['today'], 'si plus de nuages') !== false);
check('P12b sans prudence : texte inchangé ; demain : étiquette apprise mais sans la phrase', strpos($s0['today'], 'Prudence') === false && strpos($s0['tomorrow'], 'si plus de nuages') !== false
	&& strpos($s1['tomorrow'], 'avec la prudence apprise') !== false && strpos($s1['tomorrow'], 'Prudence apprise') === false);

// v0.28.1 : le SOC du soir du plan est celui de la MINUTE du soir, comme dans le moteur (il était arrondi à l'heure pleine suivante :
// 4 à 5 points de moins, et une période grise annoncée par le plan que le moteur ne déclenchait pas)
require_once __DIR__ . '/../core/class/energyManagerEngine.class.php';
$bell = array(0, 0, 0, 0, 0, 0, 0, 0.3, 0.8, 1.4, 1.9, 2.2, 2.3, 2.2, 1.9, 1.4, 0.9, 0.5, 0.2, 0, 0, 0, 0, 0);
$consH = array();
for ($h = 0; $h < 24; $h++) {
	$consH[] = ($h >= 18 && $h <= 21) ? 1.2 : (($h >= 7 && $h <= 17) ? 0.5 : 0.35);
}
/** Mêmes entrées pour le moteur (eveningSim) et pour le plan : array(SOC du soir du moteur, jour 0 du plan). */
$both = function ($evening, $total, $soc, $minute) use ($bell, $consH) {
	$k = $total / array_sum($bell);
	$sunH = array_map(function ($v) use ($k) { return $v * $k; }, $bell);
	$cfg = array_merge(energyManagerEngine::DEFAULTS, array('batt_kwh' => 16, 'batt_target' => 100, 'talon' => 400, 'charge_max' => 3680,
		'batt_eff' => 0.85, 'evening' => $evening, 'night_reserve' => 53));
	$s = array('forecast_hourly' => $sunH, 'forecast_kwh' => $total, 'forecast_low_kwh' => $total, 'soc' => $soc, 'minute' => $minute, 'cons_hourly' => $consH);
	$eng = energyManagerEngine::eveningSim($s, $cfg, array(), 3680);
	$pl = energyManagerPlan::build(array('minute' => $minute, 'soc' => $soc, 'cap_kwh' => 16, 'target' => 100, 'soc_min' => 10, 'reserve' => 53, 'eff' => 0.85,
		'charge_max' => 3680, 'hc' => array(), 'hc_afternoon' => null, 'today' => array('sun' => $sunH, 'cons' => $consH),
		'tomorrow' => array('sun' => null, 'cons' => $consH), 'ecs' => array(), 'grey' => false, 'evening' => $evening));
	return array($eng['soc'], $pl['days'][0]);
};
list($e, $d) = $both(1107, 8, 40, 480); // soir à 18 h 27, jour gris
check('P13 soir à 18 h 27 : SOC du soir du plan = celui du moteur (' . round($e, 1) . ' %)', abs($d['evening_soc'] - $e) < 0.6);
list($e, $d) = $both(1139, 16, 30, 480); // soir à 18 h 59
check('P13b soir à 18 h 59 : même SOC que le moteur (' . round($e, 1) . ' %)', abs($d['evening_soc'] - $e) < 0.6);
list($e, $d) = $both(1107, 8, 60, 1090); // 18 h 10, soir à 18 h 27 : il reste 17 minutes
check('P13c en cours d\'heure, soir dans la même heure : même SOC que le moteur (' . round($e, 1) . ' %)', abs($d['evening_soc'] - $e) < 0.6);
list($e, $d) = $both(1080, 8, 40, 480); // soir pile à 18 h : déjà identiques avant
check('P13d soir pile à l\'heure : même SOC que le moteur (' . round($e, 1) . ' %)', abs($d['evening_soc'] - $e) < 0.6);
list($e, $d) = $both(1107, 8, 47, 1130); // 18 h 50 : le soir est passé
check('P13e soir déjà passé (même heure) : le SOC du soir est le SOC actuel', $d['evening_soc'] === 47 && abs($e - 47) < 0.01);
list($e, $d) = $both(1107, 8, 47, 1200); // 20 h : le soir est passé
check('P13f soir déjà passé (heure suivante) : le SOC du soir est le SOC actuel', $d['evening_soc'] === 47 && abs($e - 47) < 0.01);
// période grise : le plan l'annonce quand le moteur la déclenche, et pas autrement (réserve 53 %)
list($e, $d) = $both(1107, 10, 36, 360);
check('P13g SOC prévu 55 % ≥ réserve (moteur) : le plan n\'annonce pas de période grise (' . round($e, 1) . ' %)', $e >= 53 && $d['grey_from'] === null);
list($e, $d) = $both(1107, 10, 31, 360);
check('P13h SOC prévu 50 % < réserve (moteur) : le plan annonce la période grise dès 6 h (' . round($e, 1) . ' %)', $e < 53 && $d['grey_from'] === 6);

// ---- v0.29 : découpage horaire par source (mix = soleil direct, batterie, EDF ; kW de la maison seule) ----
$near = function ($m, $a) { return is_array($m) && count($m) === 3 && abs($m[0] - $a[0]) < 0.001 && abs($m[1] - $a[1]) < 0.001 && abs($m[2] - $a[2]) < 0.001; };
$p = energyManagerPlan::build($in(array()));
check('P14 mix : 24 heures par jour', count($p['days'][0]['mix']) === 24 && count($p['days'][1]['mix']) === 24);
check('P14a nuit : la batterie fournit la maison', $near($p['days'][0]['mix'][2], array(0, 0.5, 0)));
$p = energyManagerPlan::build($in(array('soc' => 10)));
check('P14b batterie au mini : EDF fournit la maison', $near($p['days'][0]['mix'][2], array(0, 0, 0.5)));
$p = energyManagerPlan::build($in(array()));
check('P14c soleil > maison : tout en soleil direct, la charge n\'est pas de la fourniture batterie', $near($p['days'][0]['mix'][12], array(0.5, 0, 0)));
$p = energyManagerPlan::build($in(array('minute' => 600)));
check('P14d heures passées : null ; heures à venir : renseignées', $p['days'][0]['mix'][5] === null && $p['days'][0]['mix'][11] !== null && $p['days'][1]['mix'][5] !== null);
$p = energyManagerPlan::build($in(array('minute' => 30)));
check('P14e heure partielle : valeurs ramenées à l\'heure pleine', $near($p['days'][0]['mix'][0], array(0, 0.5, 0)));
$p = energyManagerPlan::build($in(array('soc' => 10)));
$sumEdf = 0.0;
foreach ($p['days'][0]['mix'] as $mx) { $sumEdf += $mx[2]; }
check('P14f les achats du mix égalent edf_hc + edf_hp du jour (sans ballon)', abs($sumEdf - ($p['days'][0]['edf_hc'] + $p['days'][0]['edf_hp'])) < 0.11);
$p = energyManagerPlan::build($in(array('today' => array('sun' => null, 'cons' => $cons))));
check('P14g soleil inconnu : aucun soleil direct, la batterie (50 %, 10 kWh) est vide à midi donc EDF', $near($p['days'][0]['mix'][1], array(0, 0.5, 0)) && $near($p['days'][0]['mix'][12], array(0, 0, 0.5)));

// P15 : prêt manuel au ballon (curseur de sa case) pendant la chauffe EDF de l'heure creuse de l'après-midi (14 h-16 h)
$noSun = array_fill(0, 24, 0.0);
$pl = function ($loan, $over = array()) use ($in, $noSun, $cons) {
	$e = array('power' => 2000, 'today' => 3.0, 'tomorrow' => 0.0);
	if ($loan !== null) { $e['loan'] = $loan; }
	return energyManagerPlan::build($in(array_merge(array('minute' => 13 * 60, 'ecs' => array($e), 'today' => array('sun' => $noSun, 'cons' => $cons)), $over)));
};
$p0 = $pl(null);
$p1 = $pl(1000);
check('P15 prêt de 1000 W pendant la chauffe EDF (3 kWh, 2 kW) : la batterie fournit 2 kWh (20 points sur 10 kWh)', abs(($p0['days'][0]['soc'][16] - $p1['days'][0]['soc'][16]) - 20) < 0.5);
check('P15b ... et le ballon achète d\'autant moins sur EDF (2 kWh de moins en HC)', abs(($p0['days'][0]['edf_hc'] - $p1['days'][0]['edf_hc']) - 2.0) < 0.05);
$p2 = $pl(0);
check('P15c plafond à 0 W : plan inchangé', abs($p2['days'][0]['soc'][16] - $p0['days'][0]['soc'][16]) < 0.01 && abs($p2['days'][0]['edf_hc'] - $p0['days'][0]['edf_hc']) < 0.01);
$p3 = $pl(1000, array('soc' => 10));
$p4 = $pl(null, array('soc' => 10));
check('P15d batterie au minimum : rien à prêter, plan inchangé', abs($p3['days'][0]['soc'][16] - $p4['days'][0]['soc'][16]) < 0.01 && abs($p3['days'][0]['edf_hc'] - $p4['days'][0]['edf_hc']) < 0.01);
$p5 = $pl(1000, array('hc_afternoon' => null));
$p6 = $pl(null, array('hc_afternoon' => null));
check('P15e pas d\'heure creuse l\'après-midi : le soleil seul sert le ballon, le prêt ne change pas le plan', abs($p5['days'][0]['soc'][16] - $p6['days'][0]['soc'][16]) < 0.01);
// P16 : période grise avec plancher (v0.31.0) : au-dessus du plancher la batterie sert en heures pleines, pas en heures creuses
$gp = $in(array('grey' => true, 'soc' => 50, 'reserve' => 80, 'grey_floor' => 40, 'hc' => array(array(60, 420)), 'hc_afternoon' => null,
	'today' => array('sun' => array_fill(0, 24, 0.0), 'cons' => $cons), 'tomorrow' => array('sun' => array_fill(0, 24, 0.0), 'cons' => $cons)));
$p = energyManagerPlan::build($gp);
check('P16 0 h (heures pleines) : la batterie sert', $p['days'][0]['soc'][1] < 50);
check('P16b 1 h à 7 h (heures creuses) : elle garde sa charge', $p['days'][0]['soc'][7] == $p['days'][0]['soc'][1]);
check('P16c elle s\'arrête au plancher', abs($p['days'][0]['soc'][24] - 40) < 0.1);
$p = energyManagerPlan::build(array_merge($gp, array('grey_floor' => 100)));
check('P16d plancher à 100 % : garde totale, comme avant', $p['days'][0]['soc'][24] == 50);
$s = energyManagerPlan::summary(energyManagerPlan::build($in(array('soc' => 20, 'grey_floor' => 35, 'tomorrow' => array('sun' => $grey, 'cons' => $cons)))), array('weekday_today' => 4, 'weekday_tomorrow' => 5, 'habits' => 'complete'));
check('P16e le texte annonce le plancher', strpos($s['tomorrow'], 'jusqu’à 35 %') !== false);


echo PHP_EOL . ($fail === 0 ? 'Tous les tests passent.' : $fail . ' test(s) en échec.') . PHP_EOL;
exit($fail === 0 ? 0 : 1);
