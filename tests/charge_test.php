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

// E8-E11. Énergie du jour du ballon (cumul pendant les chauffes)
$z = energyManagerEngine::ecsEnergyStep(array(), 1000000, '20261209', 2300, 20, 45);
check('E8 premier relevé : rien de cumulé, départ noté', $z['kwh'] == 0 && $z['t0'] == 45 && $z['d'] === '20261209' && $z['t'] == 1000000);
$z = energyManagerEngine::ecsEnergyStep($z, 1000060, '20261209', 2300, 20, 46);
check('E9 60 s à 2300 W : 0,0383 kWh, départ inchangé', abs($z['kwh'] - 2300 * 60 / 3600000) < 0.0001 && $z['t0'] == 45);
$z2 = energyManagerEngine::ecsEnergyStep($z, 1000060 + 900, '20261209', 2300, 20, 50);
check('E10 trou de 15 min : compté 120 s au plus', abs($z2['kwh'] - $z['kwh'] - 2300 * 120 / 3600000) < 0.0001);
$z3 = energyManagerEngine::ecsEnergyStep($z2, 1000060 + 960, '20261209', 5, 20, 50);
check('E10b sous le seuil : rien ajouté (délestage)', $z3['kwh'] == $z2['kwh']);
$z4 = energyManagerEngine::ecsEnergyStep($z3, 1000060 + 1020, '20261210', 2300, 20, 30);
check('E11 nouveau jour : repart de zéro', $z4['kwh'] == 0 && $z4['t0'] == 30 && $z4['d'] === '20261210');
$z5 = energyManagerEngine::ecsEnergyStep(array('d' => '20261209', 'kwh' => 1.0, 't0' => null, 't' => 1000000), 1000030, '20261209', 2300, 20, null);
check('E11b sans sonde d\'eau : cumul quand même', $z5['kwh'] > 1.0 && $z5['t0'] === null);

// E12-E16. Même cumul, d'après le compteur en kWh du ballon (fiable) : la puissance ne sert plus à compter l'énergie
$c0 = energyManagerEngine::ecsEnergyStep(array(), 1000000, '20261209', 0, 20, 45, 120.0);
check('E12 premier relevé du compteur : rien de cumulé, valeur du compteur notée', $c0['kwh'] == 0 && $c0['c'] == 120.0);
$c1 = energyManagerEngine::ecsEnergyStep($c0, 1000060, '20261209', 2300, 20, 46, 120.5);
check('E13 le compteur monte de 0,5 kWh : 0,5 kWh cumulés (et non 60 s x 2300 W), départ noté', abs($c1['kwh'] - 0.5) < 1e-9 && $c1['t0'] == 46 && $c1['c'] == 120.5);
$c2 = energyManagerEngine::ecsEnergyStep($c1, 1000120, '20261209', 0, 20, 47, 120.9);
check('E14 puissance lue à 0 mais compteur en hausse : l\'énergie compte quand même', abs($c2['kwh'] - 0.9) < 1e-9);
$c3 = energyManagerEngine::ecsEnergyStep($c2, 1000180, '20261209', 2300, 20, 48, 0.2);
check('E15 compteur remis à zéro (compteur du jour) : l\'énergie d\'après compte', abs($c3['kwh'] - 1.1) < 1e-9 && $c3['c'] == 0.2);
$c4 = energyManagerEngine::ecsEnergyStep($c3, 1000240, '20261210', 2300, 20, 30, 0.3);
check('E16 nouveau jour : cumul à zéro, compteur gardé comme point de départ', $c4['kwh'] == 0 && $c4['c'] == 0.3 && $c4['d'] === '20261210');
$c5 = energyManagerEngine::ecsEnergyStep($c3, 1000240, '20261209', 2300, 20, 49, null);
check('E17 compteur illisible : retour au calcul par la puissance', $c5['kwh'] > $c3['kwh'] && abs($c5['kwh'] - $c3['kwh'] - 2300 * 60 / 3600000) < 0.0001);

// K. Niveau de charge de la batterie
$morning = array_fill(0, 24, 0.0); foreach (array(9, 10, 11, 12) as $h) { $morning[$h] = 4.0; } foreach (array(13, 14, 15, 16, 17, 18) as $h) { $morning[$h] = 0.3; }
$sunny = array_fill(0, 24, 0.0); for ($h = 9; $h <= 18; $h++) { $sunny[$h] = 4.0; }
// un radiateur qui veut du soleil (pièce à 18 °C) : le curseur a quelqu'un à qui laisser de la marge
$st = function ($over) { return base(array_merge(array('minute' => 540, 'soc' => 30, 'charge_limit' => 3680, 'forecast_kwh' => 10, 'forecast_low_kwh' => 10, 'cfg' => array('night_reserve' => 50, 'charge_choice' => 'low'), 'equips' => array(rad(1))), $over)); };
// faible : 49 % < 55 (rendement de la batterie compté) ; moyenne => moyenne
$r = energyManagerEngine::decide($st(array('forecast_hourly' => $morning)));
check('K1 soleil le matin : monte à moyenne', $r['info']['charge_level']['level'] === 'medium' && find_action($r, 'charge_limit')['value'] == 2500);
check('K1b raison chiffrée', strpos($r['info']['charge_level']['why'], '49 %') !== false && strpos($r['info']['charge_level']['why'], '55 %') !== false);
$r = energyManagerEngine::decide($st(array('forecast_hourly' => $sunny)));
check('K2 choix suffisant gardé', $r['info']['charge_level']['level'] === 'low' && find_action($r, 'charge_limit')['value'] == 1000);
$r = energyManagerEngine::decide($st(array('forecast_hourly' => $sunny, 'cfg' => array('night_reserve' => 50, 'charge_choice' => 'high'))));
check('K3 jamais sous le choix', $r['info']['charge_level']['level'] === 'high' && find_action($r, 'charge_limit') === null);
$r = energyManagerEngine::decide($st(array('forecast_hourly' => null)));
check('K4 sans prévision : à fond', $r['info']['charge_level']['level'] === 'high' && strpos($r['info']['charge_level']['why'], 'pas de prévision') !== false);
$r = energyManagerEngine::decide($st(array('soc' => 10, 'forecast_hourly' => array_fill(0, 24, 0.2))));
check('K5 aucun niveau suffisant : à fond', $r['info']['charge_level']['level'] === 'high' && strpos($r['info']['charge_level']['why'], 'aucun niveau') !== false);
$r = energyManagerEngine::decide($st(array('forecast_hourly' => $sunny, 'mem' => array('charge_auto' => 'high'))));
check('K6 redescente retardée', $r['info']['charge_level']['level'] === 'high' && $r['mem']['charge_down_since'] == 1000000);
$r = energyManagerEngine::decide($st(array('forecast_hourly' => $sunny, 'mem' => array('charge_auto' => 'high', 'charge_down_since' => 1000000 - 1800))));
check('K6b redescente après 30 min', $r['info']['charge_level']['level'] === 'low');
$r = energyManagerEngine::decide($st(array('minute' => 1150, 'forecast_hourly' => $morning)));
check('K7 après le soir : choix de l\'utilisateur', $r['info']['charge_level']['level'] === 'low');
$r = energyManagerEngine::decide($st(array('forecast_hourly' => $morning, 'cfg' => array('night_reserve' => 50, 'charge_choice' => 'low', 'tesla_priority' => 'tesla'), 'equips' => array($teslaCharge))));
check('K8 priorité Tesla inchangée', find_action($r, 'charge_limit')['value'] == 0);
$r = energyManagerEngine::decide($st(array('soc' => 100, 'forecast_hourly' => $morning)));
check('K9 cible atteinte inchangée', find_action($r, 'charge_limit')['value'] == 0);
$r = energyManagerEngine::decide($st(array('soc' => 96, 'grid' => -600, 'charge_limit' => 0, 'forecast_hourly' => $morning, 'cfg' => array('night_reserve' => 50, 'charge_choice' => 'low', 'batt_target' => 95))));
check('K10 tampon surplus critique inchangé', find_action($r, 'charge_limit')['value'] == 3680);
$cfgK = array_merge(energyManagerEngine::DEFAULTS, array('night_reserve' => 50));
$sK = $st(array('forecast_hourly' => $morning));
check('K11 ballon servi avant la batterie', energyManagerEngine::projectEvening($sK, $cfgK, array(ecs(array('water_temp' => 45))), 3680) < energyManagerEngine::projectEvening($sK, $cfgK, array(), 3680));
$r = energyManagerEngine::decide($st(array('minute' => 1100, 'forecast_hourly' => array_fill(0, 24, 0.0))));
check('K12 heures restantes à zéro : un niveau rendu', in_array($r['info']['charge_level']['level'], array('low', 'medium', 'high'), true));
$r = energyManagerEngine::decide($st(array('forecast_hourly' => $sunny, 'cfg' => array('night_reserve' => 50, 'charge_choice' => 'n\'importe quoi'))));
check('K13 choix invalide : à fond', $r['info']['charge_level']['choice'] === 'high');

// K14. Personne d'autre ne veut le surplus : la batterie le prend à fond plutôt que de l'écrêter (Hoymiles en dernier recours)
$r = energyManagerEngine::decide($st(array('forecast_hourly' => $sunny, 'charge_limit' => 1000, 'equips' => array(rad(1, array('temp' => 23))))));
check('K14 aucun autre consommateur : à fond', find_action($r, 'charge_limit')['value'] == 3680 && strpos($r['info']['charge_level']['why'], 'aucun autre consommateur') !== false);
$r = energyManagerEngine::decide($st(array('forecast_hourly' => $sunny, 'equips' => array())));
check('K14b aucun équipement : à fond', find_action($r, 'charge_limit') === null && $r['info']['charge_level']['level'] === 'high');
$r = energyManagerEngine::decide($st(array('forecast_hourly' => $sunny, 'equips' => array(ecs(array('water_temp' => 45))))));
check('K14c le ballon veut le soleil : le curseur s\'applique', find_action($r, 'charge_limit')['value'] == 1000);

// --- Commande de charge du Victron en ampères (registre DVCC 2705) ---
check('U1 en W : valeur envoyée telle quelle', energyManagerEngine::chargeCmdValue(2500, 'W', 52.6) == 2500);
check('U2 en A : 3680 W → 70 A', energyManagerEngine::chargeCmdValue(3680, 'A', 52.6) === 70);
check('U3 en A : 2500 W → 48 A', energyManagerEngine::chargeCmdValue(2500, 'A', 52.6) === 48);
check('U4 en A : 1000 W → 19 A', energyManagerEngine::chargeCmdValue(1000, 'A', 52.6) === 19);
check('U5 en A : 0 W → 0 A', energyManagerEngine::chargeCmdValue(0, 'A', 52.6) === 0);
check('U6 tension absurde : 52,6 V par défaut', energyManagerEngine::chargeCmdValue(3680, 'A', 0) === 70);
check('U7 retour 70 A → 3682 W', abs(energyManagerEngine::limitFbWatts(70, 'A', 52.6, 3680) - 3682) < 1);
check('U8 retour en W inchangé', energyManagerEngine::limitFbWatts(2500, 'W', 52.6, 3680) == 2500);
check('U9 retour -1 (pas de limite DVCC) = maximum', energyManagerEngine::limitFbWatts(-1, 'A', 52.6, 3680) == 3680);
check('U10 retour 3680 lu en A (ancien bug) : illisible', energyManagerEngine::limitFbWatts(3680, 'A', 52.6, 3680) === null);
check('U11 retour 193570 W : illisible', energyManagerEngine::limitFbWatts(193570, 'W', 52.6, 3680) === null);
check('U12 retour non numérique : illisible', energyManagerEngine::limitFbWatts('', 'W', 52.6, 3680) === null);
check('U13 retour un peu au-dessus du maximum (arrondi) : accepté', energyManagerEngine::limitFbWatts(3700, 'W', 52.6, 3680) == 3700);

// R. Rendement de la batterie
$e = energyManagerEngine::battEffDay(10, 8, 50, 50, 16);
check('R1 SOC inchangé : 8 / 10 = 80 %', abs($e - 0.80) < 0.001);
$e = energyManagerEngine::battEffDay(10, 7.2, 50, 52, 16);
check('R2 SOC +2 points : ≈ 74,8 %', abs($e - 0.748) < 0.002);
check('R3 moins de 2 kWh chargés : rejeté', energyManagerEngine::battEffDay(1.5, 1, 50, 50, 16) === null);
check('R3b ΔSOC > 10 points : rejeté', energyManagerEngine::battEffDay(10, 5, 40, 55, 16) === null);
check('R3c aberrant (> 110 %) : rejeté', energyManagerEngine::battEffDay(4, 6, 50, 50, 16) === null);
check('R3d capacité nulle : rejeté', energyManagerEngine::battEffDay(10, 8, 50, 50, 0) === null);
$h = '';
foreach (array(0.9, 0.8, 0.85) as $v) { $h = energyManagerEngine::battEffAdd($h, $v); }
check('R4 historique texte', $h === '0.900;0.800;0.850');
for ($i = 0; $i < 20; $i++) { $h = energyManagerEngine::battEffAdd($h, 0.8); }
check('R4b 14 valeurs gardées', count(energyManagerEngine::battEffParse($h)) === 14);
check('R4c valeurs illisibles ignorées', energyManagerEngine::battEffParse('0.8;abc;;-1;0.9') == array(0.8, 0.9));
$r = energyManagerEngine::battEffEffective(array(0.80, 0.86, 0.90), 85);
check('R5 3 mesures : médiane, origine mesurée', abs($r['eff'] - 0.86) < 0.001 && $r['n'] === 3 && $r['origin'] === 'measured');
$r = energyManagerEngine::battEffEffective(array(0.80, 0.86), 85);
check('R5b moins de 3 mesures : réglage', abs($r['eff'] - 0.85) < 0.001 && $r['origin'] === 'default');
$r = energyManagerEngine::battEffEffective(array(0.99, 1.05, 1.0), 85);
check('R5c médiane bornée à 98 %', abs($r['eff'] - 0.98) < 0.001);
$r = energyManagerEngine::battEffEffective(array(), 'abc');
check('R5d réglage illisible : 85 %', abs($r['eff'] - 0.85) < 0.001);
check('R6 √η', abs(energyManagerEngine::effCharge(array('batt_eff' => 0.81)) - 0.9) < 0.0001);

// L. Prêt de la batterie
$sun8 = array_fill(0, 24, 0.0); for ($h = 9; $h <= 18; $h++) { $sun8[$h] = 4.0; }
$dark = array_fill(0, 24, 0.0); for ($h = 9; $h <= 16; $h++) { $dark[$h] = 0.5; }
$ls = function ($over) { return base(array_merge(array('minute' => 600, 'soc' => 90, 'batt' => -600, 'forecast_kwh' => 30, 'forecast_low_kwh' => 30,
	'cfg' => array('night_reserve' => 50, 'batt_target' => 100)), $over)); };
$st = $ls(array('forecast_hourly' => $sun8));
$cfgL = array_merge(energyManagerEngine::DEFAULTS, $st['cfg']);
check('L1 soleil abondant, batterie presque pleine : du soleil perdu', energyManagerEngine::lostBeforeEvening($st, $cfgL, array()) > 5);
check('L1b même SOC que projectEvening', abs(energyManagerEngine::eveningSim($st, $cfgL, array(), 1000)['soc'] - energyManagerEngine::projectEvening($st, $cfgL, array(), 1000)) < 0.001);
$st2 = $ls(array('forecast_hourly' => $dark, 'soc' => 40));
check('L2 jour gris : rien de perdu', energyManagerEngine::lostBeforeEvening($st2, array_merge(energyManagerEngine::DEFAULTS, $st2['cfg']), array()) == 0);
check('L3 sans prévision horaire : null', energyManagerEngine::lostBeforeEvening($ls(array()), $cfgL, array()) === null);
$ok = energyManagerEngine::loanAllowed($st, $cfgL, array(), 95, 600, false);
check('L4 prêt accordé', $ok['ok'] === true && strpos($ok['why'], 'prêt accordé') !== false);
$no = energyManagerEngine::loanAllowed($st, $cfgL, array(), 95, 600, true);
check('L5 Tesla active : refusé', $no['ok'] === false && strpos($no['why'], 'Tesla') !== false);
$no = energyManagerEngine::loanAllowed($st, $cfgL, array(), 45, 600, false);
check('L6 nuit non couverte : refusé', $no['ok'] === false && strpos($no['why'], 'nuit') !== false);
$no = energyManagerEngine::loanAllowed($st2, array_merge(energyManagerEngine::DEFAULTS, $st2['cfg']), array(), 60, 600, false);
check('L7 soleil qui ne le rendrait pas : refusé', $no['ok'] === false && strpos($no['why'], 'rendrait pas') !== false);
$no = energyManagerEngine::loanAllowed($ls(array('batt' => null, 'forecast_hourly' => $sun8)), $cfgL, array(), 95, 600, false);
check('L8 batterie non mesurée : refusé', $no['ok'] === false);
$no = energyManagerEngine::loanAllowed($ls(array()), $cfgL, array(), 95, 600, false);
check('L9 sans prévision horaire : refusé', $no['ok'] === false && strpos($no['why'], 'prévision') !== false);

// R7. Suivi journalier des compteurs (rendement)
$d0 = mktime(0, 0, 0, 12, 10, 2026); // 10/12 à 00:00
$z = energyManagerEngine::battEffStep(array(), $d0 + 8 * 3600, '20261210', $d0, 0.1, 0.2, 40, 16);
check('R7 premier relevé : jour ouvert, rien de fermé', $z['state']['day'] === '20261210' && $z['state']['soc0'] == 40 && $z['closed'] === null && $z['eff'] === null);
$z = energyManagerEngine::battEffStep($z['state'], $d0 + 23 * 3600 + 55 * 60, '20261210', $d0, 10, 8, 40, 16);
check('R7b même jour : compteurs et SOC de fin mis à jour', $z['state']['c'] == 10 && $z['state']['dis'] == 8 && $z['state']['soc1'] == 40 && $z['closed'] === null);
$z2 = energyManagerEngine::battEffStep($z['state'], $d0 + 86400 + 30, '20261211', $d0 + 86400, 0, 0, 40, 16);
check('R7c nouveau jour : journée fermée, rendement calculé', abs($z2['eff'] - 0.80) < 0.001 && $z2['closed']['day'] === '20261210' && $z2['state']['day'] === '20261211' && $z2['state']['soc0'] == 40);
$late = $z['state']; $late['t'] = $d0 + 22 * 3600;
$z3 = energyManagerEngine::battEffStep($late, $d0 + 86400 + 30, '20261211', $d0 + 86400, 0, 0, 40, 16);
check('R7d dernier relevé plus de 30 min avant minuit : rejeté', $z3['eff'] === null && $z3['closed'] !== null && $z3['why'] !== '');
$z4 = energyManagerEngine::battEffStep($z['state'], $d0 + 23 * 3600 + 56 * 60, '20261210', $d0, null, null, 41, 16);
check('R7e compteurs illisibles : dernières valeurs gardées', $z4['state']['c'] == 10 && $z4['state']['dis'] == 8 && $z4['state']['soc1'] == 41);

// C. Habitudes dans les projections (anticipation 1)
$st = base(array('minute' => 540, 'soc' => 30, 'charge_limit' => 3680, 'forecast_kwh' => 10, 'forecast_low_kwh' => 10, 'forecast_hourly' => $morning,
	'cfg' => array('night_reserve' => 50, 'charge_choice' => 'low')));
$cfgC = array_merge(energyManagerEngine::DEFAULTS, $st['cfg']);
$flat = energyManagerEngine::projectEvening($st, $cfgC, array(), 3000);
$heavy = energyManagerEngine::projectEvening(array_merge($st, array('cons_hourly' => array_fill(0, 24, 1.0))), $cfgC, array(), 3000);
check('C1 habitudes plus fortes que le talon : soir plus bas', $heavy < $flat - 10);
check('C1b habitudes égales au talon : même résultat', abs(energyManagerEngine::projectEvening(array_merge($st, array('cons_hourly' => array_fill(0, 24, 0.4))), $cfgC, array(), 3000) - $flat) < 0.001);
$r1 = energyManagerEngine::decide(base(array('soc' => 40, 'forecast_kwh' => 5)));
$r2 = energyManagerEngine::decide(base(array('soc' => 40, 'forecast_kwh' => 5, 'cons_hourly' => array_fill(0, 24, 0.1))));
check('C2 réserve de nuit du ballon : habitudes faibles, SOC projeté plus haut', $r2['info']['night_projected'] > $r1['info']['night_projected']);

echo PHP_EOL . ($fail === 0 ? 'Tous les tests passent.' : $fail . ' test(s) en échec.') . PHP_EOL;
exit($fail === 0 ? 0 : 1);
