<?php
/**
 * Tests du moteur de décision (sans Jeedom).
 * Lancer :  php tests/engine_test.php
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
		'now' => 1000000, 'minute' => 12 * 60, 'grid' => 0, 'pv' => 4000, 'soc' => 100, 'batt' => 1500, 'house' => 600,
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
// clim confiée au moteur : même forme que clim() de tests/clim_test.php
function climEq($id, $over = array()) {
	return array_merge(array(
		'id' => $id, 'type' => 'clim', 'piloted' => true, 'name' => 'Clim ' . $id, 'priority' => 1, 'group' => 'g', 'online' => true, 'cmds_ok' => true, 'missing' => array(),
		'mode_read' => 'off', 'setpoint' => 18, 'room_temp' => 19.3, 'comfort' => 5, 'max_heat' => 26, 'min_cool' => 20, 'midseason' => 'heat',
	), $over);
}

// 1. Données périmées : aucune action, alerte critique
$r = energyManagerEngine::decide(base(array('stale' => array('grid'))));
check('donnée périmée : aucune action', count($r['actions']) === 0);
check('donnée périmée : alerte', $r['alerts'][0]['key'] === 'stale');

// 1b. Données périmées ou incohérentes avec l'onduleur gardé à 0 W : état sûr, onduleur remis au maximum (spec mini IA § 5.1-6)
$r = energyManagerEngine::decide(base(array('stale' => array('grid'), 'inv_limit' => 0, 'mem' => array('inv_hold' => 'période grise : …'))));
$a = find_action($r, 'inv_limit');
check('S1 donnée périmée, onduleur à 0 W : remis au maximum', $a !== null && $a['value'] == 4000 && strpos($a['reason'], 'état sûr') !== false && $r['mem']['inv_hold'] === '');
$r = energyManagerEngine::decide(base(array('soc' => 140, 'inv_limit' => 0)));
check('S2 donnée incohérente, onduleur à 0 W : remis au maximum', ($a = find_action($r, 'inv_limit')) !== null && $a['value'] == 4000);
$r = energyManagerEngine::decide(base(array('stale' => array('grid'), 'inv_limit' => 4000, 'hoy_limit' => 500)));
check('S3 donnée périmée, onduleur déjà au maximum : aucune action (Hoymiles inchangé, injection inconnue)', count($r['actions']) === 0);

// 2. SOC incohérent
$r = energyManagerEngine::decide(base(array('soc' => 140)));
check('SOC incohérent : aucune action', count($r['actions']) === 0 && $r['alerts'][0]['key'] === 'incoherent');

// 3. Surplus suffisant : un radiateur démarre
$r = energyManagerEngine::decide(base(array('grid' => -1100, 'equips' => array(rad(1)))));
check('surplus 1100 W : radiateur ON', find_action($r, 'equip', array('id' => 1, 'cmd' => 'on')) !== null);

// 4. Surplus insuffisant : rien ne démarre
$r = energyManagerEngine::decide(base(array('grid' => -300, 'equips' => array(rad(1)))));
check('surplus 300 W : pas de démarrage', find_action($r, 'equip', array('cmd' => 'on')) === null);

// 5. Un seul démarrage par cycle, par priorité
$r = energyManagerEngine::decide(base(array('grid' => -2500, 'equips' => array(rad(1, array('priority' => 3)), rad(2, array('priority' => 1))))));
check('un seul démarrage par cycle', count(array_filter($r['actions'], function ($a) { return $a['type'] === 'equip'; })) === 1);
check('la priorité 1 passe avant la 3', find_action($r, 'equip', array('id' => 2, 'cmd' => 'on')) !== null);

// 6. Pièce assez chaude : pas de chauffe
$r = energyManagerEngine::decide(base(array('grid' => -2500, 'equips' => array(rad(1, array('temp' => 23))))));
check('pièce à 23 °C ≥ 22 : pas de chauffe', find_action($r, 'equip', array('cmd' => 'on')) === null);

// 7. Fenêtre ouverte
$r = energyManagerEngine::decide(base(array('grid' => -2500, 'equips' => array(rad(1, array('window_open' => true))))));
check('fenêtre ouverte : pas de chauffe', find_action($r, 'equip', array('cmd' => 'on')) === null);

// 8. Forcé OFF
$r = energyManagerEngine::decide(base(array('grid' => -2500, 'equips' => array(rad(1, array('mode' => 'off'))))));
check('forcé OFF respecté', find_action($r, 'equip', array('cmd' => 'on')) === null);

// 9. Forcé ON démarre sans surplus
$r = energyManagerEngine::decide(base(array('grid' => 0, 'equips' => array(rad(1, array('mode' => 'on'))))));
check('forcé ON démarre sans surplus', find_action($r, 'equip', array('id' => 1, 'cmd' => 'on')) !== null);

// 10. Délestage après soutirage durable
$mem = array('imp_since' => 1000000 - 60);
$r = energyManagerEngine::decide(base(array('grid' => 400, 'mem' => $mem, 'equips' => array(rad(1, array('is_on' => true, 'priority' => 1)), rad(2, array('is_on' => true, 'priority' => 3))))));
check('soutirage durable : le moins prioritaire est coupé', find_action($r, 'equip', array('id' => 2, 'cmd' => 'off')) !== null);
check('soutirage durable : un seul délestage', find_action($r, 'equip', array('id' => 1, 'cmd' => 'off')) === null);

// 11. Nuit : les radiateurs gérés sont coupés
$r = energyManagerEngine::decide(base(array('pv' => 0, 'equips' => array(rad(1, array('is_on' => true))))));
check('nuit : radiateur coupé', find_action($r, 'equip', array('id' => 1, 'cmd' => 'off')) !== null);

// 12. Injection critique et rien à démarrer : limitation Hoymiles
$r = energyManagerEngine::decide(base(array('grid' => -1500, 'pv' => 5000, 'equips' => array())));
$a = find_action($r, 'hoymiles');
check('injection critique sans consommateur : Hoymiles bridé', $a !== null && $a['value'] <= 3600);

// 13. Injection critique mais un consommateur peut démarrer : pas de limitation
$r = energyManagerEngine::decide(base(array('grid' => -1500, 'pv' => 5000, 'equips' => array(rad(1)))));
check('consommateur qui démarre : on ne bride que le reste (1500 - 1000 = 500 W) => 4500 W', ($a = find_action($r, 'hoymiles')) !== null && $a['value'] == 4500);
check('injection critique + consommateur dispo : démarrage', find_action($r, 'equip', array('cmd' => 'on')) !== null);

// 14. Remontée de la limite quand il n'y a plus d'injection
$r = energyManagerEngine::decide(base(array('grid' => 120, 'pv' => 3000, 'hoy_limit' => 3000)));
$a = find_action($r, 'hoymiles');
check('limite relevée après soutirage', $a !== null && $a['value'] > 3000);

// 15. Le matin : limite remise au max
$r = energyManagerEngine::decide(base(array('pv' => 0, 'hoy_limit' => 2000)));
check('plus de soleil : limite remise à 7600', ($a = find_action($r, 'hoymiles')) !== null && $a['value'] == 7600);

// 15b. La nuit : une petite injection (régulation Victron) ne réduit jamais la limite Hoymiles
$r = energyManagerEngine::decide(base(array('pv' => 0, 'grid' => -51, 'batt' => -1100, 'hoy_limit' => 7600)));
check('nuit : pas de réduction Hoymiles pour 51 W d\'injection', find_action($r, 'hoymiles') === null);

// 16. Priorité Tesla : charge batterie à 0 W
$tesla = array('id' => 90, 'type' => 'tesla', 'name' => 'Tesla', 'mode' => 'auto', 'active' => true, 'power_real' => 1500, 'power_theo' => 3680, 'priority' => 1);
$r = energyManagerEngine::decide(base(array('cfg' => array('tesla_priority' => 'tesla'), 'equips' => array($tesla))));
check('priorité Tesla : charge batterie à 0', ($a = find_action($r, 'charge_limit')) !== null && $a['value'] == 0);

// 17. Priorité batterie : la charge reste libre
$r = energyManagerEngine::decide(base(array('soc' => 60, 'cfg' => array('tesla_priority' => 'battery'), 'equips' => array($tesla))));
check('priorité batterie : charge libre', find_action($r, 'charge_limit') === null);

// 18. Batterie à la cible 95 % : charge stoppée
$r = energyManagerEngine::decide(base(array('soc' => 96, 'cfg' => array('batt_target' => 95))));
check('cible 95 % atteinte : charge stoppée', ($a = find_action($r, 'charge_limit')) !== null && $a['value'] == 0);

// 19. Cible 95 % + surplus critique : le tampon est utilisé
$r = energyManagerEngine::decide(base(array('soc' => 96, 'grid' => -1500, 'charge_limit' => 0, 'cfg' => array('batt_target' => 95))));
check('surplus critique : tampon batterie rouvert', ($a = find_action($r, 'charge_limit')) !== null && $a['value'] == 3680);

// 20. Ballon : en HC d'après-midi, soleil insuffisant, eau froide : chauffe EDF
$r = energyManagerEngine::decide(base(array('pv' => 100, 'hc_afternoon' => true, 'equips' => array(ecs()))));
check('ballon : chauffe en HC d\'après-midi sans soleil', find_action($r, 'equip', array('id' => 50, 'cmd' => 'on')) !== null);

// v0.19 : question « sauter la chauffe EDF du ballon » répondue OUI (ou règle apprise) : pas de chauffe EDF cet après-midi
$r = energyManagerEngine::decide(base(array('pv' => 100, 'hc_afternoon' => true, 'ecs_skip_edf' => true, 'equips' => array(ecs()))));
check('ballon : chauffe EDF d\'après-midi sautée sur réponse OUI', find_action($r, 'equip', array('id' => 50, 'cmd' => 'on')) === null);
$r = energyManagerEngine::decide(base(array('pv' => 100, 'hc_afternoon' => true, 'ecs_skip_edf' => false, 'equips' => array(ecs()))));
check('ballon : sans réponse OUI, la chauffe EDF d\'après-midi reste', find_action($r, 'equip', array('id' => 50, 'cmd' => 'on')) !== null);

// ---------- Mode vacances : seul le ballon est piloté ; batterie à 100 % d'abord, puis ballon sur la batterie ; Hoymiles calé à 500 W ----------
$vac = function ($over = array()) { return base(array_merge(array('vacation' => true, 'soc' => 100, 'pv' => 1500, 'batt' => 800, 'grid' => 0, 'minute' => 12 * 60, 'cfg' => array('night_reserve' => 50, 'batt_target' => 95)), $over)); };
$on = array('id' => 50, 'cmd' => 'on');
$off = array('id' => 50, 'cmd' => 'off');
$r = energyManagerEngine::decide($vac(array('soc' => 80, 'pv' => 5000, 'grid' => -3000, 'equips' => array(ecs()))));
check('V1 vacances : batterie à 80 %, le ballon attend (la batterie d\'abord, même avec beaucoup de soleil)', find_action($r, 'equip', $on) === null);
$r = energyManagerEngine::decide($vac(array('soc' => 100, 'equips' => array(ecs()))));
check('V2 vacances : batterie pleine, ballon froid : il démarre', find_action($r, 'equip', $on) !== null);
$r = energyManagerEngine::decide($vac(array('soc' => 100, 'pv' => 0, 'batt' => 0, 'minute' => 23 * 60, 'equips' => array(ecs()))));
check('V2b vacances : batterie pleine, la nuit : il démarre quand même (peu importe l\'heure)', find_action($r, 'equip', $on) !== null);
$r = energyManagerEngine::decide($vac(array('soc' => 70, 'pv' => 200, 'batt' => -2300, 'grid' => 0, 'equips' => array(ecs(array('is_on' => true, 'power_real' => 2300))))));
check('V3 vacances : ballon en chauffe, SOC 70 % > réserve 50 % : il continue sur la batterie', find_action($r, 'equip', $off) === null);
$r = energyManagerEngine::decide($vac(array('soc' => 49, 'pv' => 200, 'batt' => -2300, 'grid' => 0, 'equips' => array(ecs(array('is_on' => true, 'power_real' => 2300))))));
check('V3b vacances : la batterie atteint la réserve : le ballon s\'arrête', find_action($r, 'equip', $off) !== null);
$r = energyManagerEngine::decide($vac(array('soc' => 85, 'pv' => 200, 'batt' => 0, 'equips' => array(ecs()))));
check('V3c vacances : après l\'arrêt à la réserve, il ne repart pas avant batterie pleine', find_action($r, 'equip', $on) === null);
$r = energyManagerEngine::decide($vac(array('soc' => 100, 'equips' => array(ecs(array('done_today' => true))))));
check('V4 vacances : ballon déjà chauffé aujourd\'hui : pas de seconde chauffe', find_action($r, 'equip', $on) === null);
$r = energyManagerEngine::decide($vac(array('soc' => 100, 'pv' => 3000, 'batt' => 0, 'grid' => -250, 'equips' => array(ecs(array('done_today' => true))))));
$a = find_action($r, 'hoymiles');
check('V5 vacances : batterie pleine et ballon chaud : limite Hoymiles à 500 W', $a !== null && $a['value'] == 500);
$r = energyManagerEngine::decide($vac(array('soc' => 100, 'pv' => 3000, 'batt' => 0, 'grid' => -250, 'equips' => array(ecs()))));
check('V6 vacances : ballon froid (il va démarrer) : pas de limite à 500 W', ($a = find_action($r, 'hoymiles')) === null || $a['value'] != 500);
$r = energyManagerEngine::decide($vac(array('soc' => 90, 'pv' => 500, 'batt' => 0, 'grid' => 0, 'hoy_limit' => 500, 'equips' => array(ecs(array('done_today' => true))))));
$a = find_action($r, 'hoymiles');
check('V7 vacances : la batterie baisse sous 97 % : la limite Hoymiles est relâchée au maximum', $a !== null && $a['value'] == 7600);
$r = energyManagerEngine::decide($vac(array('soc' => 100, 'pv' => 500, 'batt' => 0, 'hoy_limit' => 500, 'equips' => array(ecs(array('done_today' => true))))));
check('V8 vacances : déjà à 500 W : aucun nouvel ordre', find_action($r, 'hoymiles') === null);

// 21. Ballon : déjà chaud pour la journée
$r = energyManagerEngine::decide(base(array('pv' => 100, 'hc_afternoon' => true, 'equips' => array(ecs(array('done_today' => true, 'water_temp' => 56))))));
check('ballon terminé et chaud : pas de chauffe', find_action($r, 'equip', array('cmd' => 'on')) === null);

// 22. Ballon : en HC d'après-midi mais le soleil est là (surplus mobilisable : la batterie en absorbe 3000 W), pas d'EDF
$r = energyManagerEngine::decide(base(array('pv' => 4000, 'grid' => 0, 'batt' => 3000, 'hc_afternoon' => true, 'equips' => array(ecs()))));
$a = find_action($r, 'equip', array('id' => 50, 'cmd' => 'on'));
check('ballon : le soleil suffit, chauffe solaire et pas EDF', $a !== null && strpos($a['reason'], 'heure creuse') === false);

// 22b. Ballon prioritaire sur la batterie, même à SOC 60 % et sans injection
$r = energyManagerEngine::decide(base(array('soc' => 60, 'pv' => 4000, 'grid' => 0, 'batt' => 3000, 'equips' => array(ecs()))));
check('ballon prioritaire sur la batterie (SOC 60 %, aucune injection)', find_action($r, 'equip', array('id' => 50, 'cmd' => 'on')) !== null);

// 22c. Ballon lancé en HC : on le laisse chauffer jusqu'au thermostat, même au-dessus de 52 °C
$r = energyManagerEngine::decide(base(array('pv' => 100, 'batt' => 0, 'hc_afternoon' => true,
	'equips' => array(ecs(array('is_on' => true, 'power_real' => 2300, 'water_temp' => 55))))));
check('ballon en HC : pas d\'arrêt avant le thermostat', find_action($r, 'equip', array('id' => 50, 'cmd' => 'off')) === null);

// 22d. Ballon prioritaire sur la Tesla (priorité Tesla) : il démarre, teslasmartcharge s'ajustera
$teslaCharge = array('id' => 91, 'type' => 'tesla', 'name' => 'Tesla', 'mode' => 'auto', 'active' => true, 'power_real' => 3000, 'power_theo' => 7000, 'priority' => 1);
$r = energyManagerEngine::decide(base(array('pv' => 4000, 'grid' => 0, 'batt' => 0, 'cfg' => array('tesla_priority' => 'tesla'), 'equips' => array($teslaCharge, ecs()))));
check('ballon prioritaire sur la Tesla', find_action($r, 'equip', array('id' => 50, 'cmd' => 'on')) !== null);

// 22e. Le message de décision explique pourquoi un consommateur attend
$r = energyManagerEngine::decide(base(array('grid' => -300, 'batt' => 0, 'equips' => array(rad(1)))));
check('décision : explique l\'attente', strpos($r['info']['decision'], 'attend') !== false);

// 23. Ballon : priorité sur les radiateurs
$r = energyManagerEngine::decide(base(array('grid' => -3000, 'pv' => 5200, 'equips' => array(rad(1, array('priority' => 1)), ecs()))));
check('ballon avant les radiateurs', find_action($r, 'equip', array('id' => 50, 'cmd' => 'on')) !== null);

// 24. Tesla solaire : on laisse sa marge avant de démarrer un autre consommateur
// (priorité Batterie sous le seuil : la Tesla ne retient pas les autres, c'est bien la marge qui bloque : 900 < 1000 x 0,7 + 300)
$r = energyManagerEngine::decide(base(array('soc' => 60, 'grid' => -900, 'cfg' => array('tesla_priority' => 'battery'), 'equips' => array($tesla, rad(1)))));
check('marge Tesla 300 W : 900 < 1000 + 300', find_action($r, 'equip', array('cmd' => 'on')) === null);

// 24b. Priorité Tesla : on attend qu'elle monte plutôt que de donner le surplus à un radiateur
$teslaSolaire = array('id' => 90, 'type' => 'tesla', 'name' => 'Tesla', 'mode' => 'auto', 'active' => true, 'power_real' => 0, 'power_theo' => 7000, 'priority' => 1);
$r = energyManagerEngine::decide(base(array('grid' => -1200, 'cfg' => array('tesla_priority' => 'tesla'), 'equips' => array($teslaSolaire, rad(1)), 'mem' => array('inj_any_since' => 1000000 - 30))));
check('priorité Tesla : le radiateur attend', find_action($r, 'equip', array('cmd' => 'on')) === null);

// 24c. Priorité Tesla : si elle ne réagit pas au bout du délai, on agit
$r = energyManagerEngine::decide(base(array('grid' => -1400, 'cfg' => array('tesla_priority' => 'tesla'), 'equips' => array($teslaSolaire, rad(1)), 'mem' => array('inj_any_since' => 1000000 - 300))));
check('Tesla sans réaction après le délai : le radiateur démarre', find_action($r, 'equip', array('id' => 1, 'cmd' => 'on')) !== null);

// 24d. Priorité Tesla : une grosse injection n'attend pas
$r = energyManagerEngine::decide(base(array('grid' => -2500, 'cfg' => array('tesla_priority' => 'tesla'), 'equips' => array($teslaSolaire, rad(1)), 'mem' => array('inj_any_since' => 1000000 - 10))));
check('grosse injection : on n\'attend pas la Tesla', find_action($r, 'equip', array('id' => 1, 'cmd' => 'on')) !== null);

// 24e. Tesla à déclencher : 500 W d'injection tolérés (budget 500 W, bande nulle), pas de bridage en dessous
$r = energyManagerEngine::decide(base(array('grid' => -450, 'pv' => 4000, 'cfg' => array('tesla_priority' => 'tesla'), 'equips' => array($teslaSolaire), 'mem' => array('inj_any_since' => 1000000 - 20))));
check('Tesla à déclencher : 450 W d\'injection (budget 500 W), Hoymiles non bridé', find_action($r, 'hoymiles') === null);
$r = energyManagerEngine::decide(base(array('grid' => -650, 'pv' => 4000, 'cfg' => array('tesla_priority' => 'tesla'), 'equips' => array($teslaSolaire), 'mem' => array('inj_any_since' => 1000000 - 20))));
check('Tesla à déclencher : 650 W > budget 500 W, aucune tolérance au-delà', ($a = find_action($r, 'hoymiles')) !== null && $a['value'] == 3850);
$r = energyManagerEngine::decide(base(array('grid' => -800, 'pv' => 4000, 'cfg' => array('tesla_priority' => 'tesla'), 'equips' => array($teslaSolaire), 'mem' => array('inj_any_since' => 1000000 - 20))));
check('Tesla à déclencher : 800 W > budget 500 W, réduction jusqu\'au budget (pas à zéro)', ($a = find_action($r, 'hoymiles')) !== null && $a['value'] == 3700);

// 24f. Tesla déjà à fond : plus de place, les autres consommateurs peuvent démarrer
$teslaPleine = array_merge($teslaSolaire, array('power_real' => 6900));
$r = energyManagerEngine::decide(base(array('grid' => -1400, 'cfg' => array('tesla_priority' => 'tesla'), 'equips' => array($teslaPleine, rad(1)))));
check('Tesla à fond : le radiateur peut démarrer', find_action($r, 'equip', array('id' => 1, 'cmd' => 'on')) !== null);

// 26. Ballon froid : il démarre sur le solaire quel que soit le SOC (le prêt de la batterie, lui, a des seuils : voir 26f et L1-L4)
$r = energyManagerEngine::decide(base(array('soc' => 40, 'pv' => 4000, 'grid' => 0, 'batt' => 3000, 'equips' => array(ecs()))));
check('SOC 40 % < réserve : le ballon démarre quand même sur le solaire', find_action($r, 'equip', array('id' => 50, 'cmd' => 'on')) !== null);
$r = energyManagerEngine::decide(base(array('soc' => 15, 'pv' => 4000, 'grid' => 0, 'batt' => 3000, 'equips' => array(ecs()))));
check('SOC 15 % : le ballon démarre aussi', find_action($r, 'equip', array('id' => 50, 'cmd' => 'on')) !== null);
$r = energyManagerEngine::decide(base(array('soc' => 40, 'pv' => 1200, 'grid' => 0, 'batt' => 500, 'equips' => array(ecs()))));
check('solaire insuffisant (500 W de charge) : le ballon ne démarre pas', find_action($r, 'equip', array('cmd' => 'on')) === null);

// 26b. SOC bas mais vraie injection (batterie déjà au maximum de charge) : le ballon l'utilise
$r = energyManagerEngine::decide(base(array('soc' => 40, 'pv' => 6800, 'grid' => -2500, 'batt' => 3680, 'equips' => array(ecs()))));
check('SOC bas + injection réelle : le ballon démarre', find_action($r, 'equip', array('id' => 50, 'cmd' => 'on')) !== null);

// 26c. SOC bas, heure creuse d'après-midi, pas de soleil : EDF chauffe
$r = energyManagerEngine::decide(base(array('soc' => 40, 'pv' => 100, 'batt' => 0, 'hc_afternoon' => true, 'equips' => array(ecs()))));
check('SOC bas + HC d\'après-midi : chauffe EDF', find_action($r, 'equip', array('id' => 50, 'cmd' => 'on')) !== null);

// 26d. Avec une prévision solaire généreuse, le SOC projeté au soir dépasse la réserve (nuit couverte) : l'information le dit
$r = energyManagerEngine::decide(base(array('soc' => 40, 'minute' => 12 * 60, 'forecast_kwh' => 12, 'pv' => 4000, 'grid' => 0, 'batt' => 3000, 'equips' => array(ecs()))));
check('prévision 12 kWh : ballon démarré, nuit couverte', find_action($r, 'equip', array('id' => 50, 'cmd' => 'on')) !== null && $r['info']['ecs_may_take'] === 1);

// 26e. Prévision faible : nuit non couverte, mais le ballon démarre quand même (c'est le prêt de la batterie qui est limité)
$r = energyManagerEngine::decide(base(array('soc' => 40, 'minute' => 12 * 60, 'forecast_kwh' => 2, 'pv' => 4000, 'grid' => 0, 'batt' => 3000, 'equips' => array(ecs()))));
check('prévision 2 kWh : ballon démarré, nuit non couverte', find_action($r, 'equip', array('id' => 50, 'cmd' => 'on')) !== null && $r['info']['ecs_may_take'] === 0);

// 26f. Le ballon alimenté en solaire ne décharge la batterie que dans les limites du prêt (SOC mini et puissance maxi calculés)
$mD = array('draw_since' => 1000000 - 1000);
$r = energyManagerEngine::decide(base(array('soc' => 40, 'pv' => 1500, 'grid' => 0, 'batt' => -800, 'mem' => $mD,
	'equips' => array(ecs(array('is_on' => true, 'power_real' => 2300))))));
$a = find_action($r, 'equip', array('id' => 50, 'cmd' => 'off'));
check('batterie qui se décharge sous la réserve, sans prévision : ballon coupé', $a !== null && strpos($a['reason'], 'décharge') !== false);
// L1-L4. Prêt de la batterie au ballon : SOC mini et puissance maxi, automatiques (prévision) et plafonnés à la main
$sunBig = array_fill(0, 24, 0.0); for ($h = 9; $h <= 18; $h++) { $sunBig[$h] = 4.0; }
$sunGrey = array_fill(0, 24, 0.0); for ($h = 9; $h <= 16; $h++) { $sunGrey[$h] = 0.3; }
$onEcs = ecs(array('is_on' => true, 'power_real' => 2300));
$ld = function ($over, $cfg = array()) use ($sunBig, $mD, $onEcs) {
	return energyManagerEngine::decide(base(array_merge(array('soc' => 92, 'minute' => 12 * 60, 'pv' => 1500, 'grid' => 0, 'batt' => -800, 'mem' => $mD,
		'forecast_kwh' => 28, 'forecast_low_kwh' => 28, 'forecast_hourly' => $sunBig, 'cfg' => $cfg, 'equips' => array($onEcs)), $over)));
};
check('L1 prévision généreuse, SOC 92 % : la batterie prête au ballon (pas de coupure)', find_action($ld(array()), 'equip', array('id' => 50, 'cmd' => 'off')) === null);
check('L2 sans prévision : pas de prêt, ballon coupé', find_action($ld(array('forecast_kwh' => null, 'forecast_low_kwh' => null, 'forecast_hourly' => null)), 'equip', array('id' => 50, 'cmd' => 'off')) !== null);
check('L3 plafond manuel de SOC mini 95 % : SOC 92 %, ballon coupé', find_action($ld(array(), array('ecs_loan_min_soc' => 95)), 'equip', array('id' => 50, 'cmd' => 'off')) !== null);
check('L3b plafond manuel de SOC mini 60 % : SOC 92 %, pas de coupure', find_action($ld(array(), array('ecs_loan_min_soc' => 60)), 'equip', array('id' => 50, 'cmd' => 'off')) === null);
check('L4 plafond manuel de 500 W : prêt de 800 W refusé, ballon coupé', find_action($ld(array(), array('ecs_loan_max_w' => 500)), 'equip', array('id' => 50, 'cmd' => 'off')) !== null);
check('L4b plafond manuel de 500 W : prêt de 400 W accepté', find_action($ld(array('batt' => -400), array('ecs_loan_max_w' => 500)), 'equip', array('id' => 50, 'cmd' => 'off')) === null);
check('L5 prévision grise + maison gourmande (soleil insuffisant à rembourser) : pas de prêt, ballon coupé', find_action($ld(array('forecast_kwh' => 2.4, 'forecast_low_kwh' => 2.4, 'forecast_hourly' => $sunGrey, 'cons_hourly' => array_fill(0, 24, 1.2))), 'equip', array('id' => 50, 'cmd' => 'off')) !== null);
// calcul seul
$cfgL = array_merge(energyManagerEngine::DEFAULTS, array());
$sL = base(array('soc' => 92, 'minute' => 12 * 60, 'forecast_kwh' => 28, 'forecast_low_kwh' => 28, 'forecast_hourly' => $sunBig, 'batt' => -800));
$lo = energyManagerEngine::ecsLoan($sL, $cfgL, array($onEcs), 800);
check('U1 ecsLoan : prévision généreuse, 800 W prêtés : ok', $lo['ok'] && $lo['min_soc'] <= 92 && $lo['max_w'] >= 800);
$lo = energyManagerEngine::ecsLoan(array_merge($sL, array('forecast_hourly' => null, 'forecast_kwh' => null)), $cfgL, array($onEcs), 800);
check('U2 ecsLoan : sans prévision, aucun prêt', !$lo['ok'] && $lo['max_w'] == 0 && strpos($lo['why'], 'prévision') !== false);
$lo = energyManagerEngine::ecsLoan(array_merge($sL, array('soc' => 30, 'forecast_kwh' => 2.4, 'forecast_low_kwh' => 2.4, 'forecast_hourly' => $sunGrey, 'cons_hourly' => array_fill(0, 24, 1.2))), array_merge($cfgL, array('night_reserve' => 50)), array($onEcs), 100);
check('U3 ecsLoan : prévision grise, SOC 30 % sous la réserve : refusé', !$lo['ok'] && $lo['min_soc'] == 50 && strpos($lo['why'], 'SOC') !== false);
$lo = energyManagerEngine::ecsLoan(array_merge($sL, array('soc' => 30)), array_merge($cfgL, array('night_reserve' => 50)), array($onEcs), 100);
check('U4 ecsLoan : prévision généreuse, SOC 30 % : la nuit est couverte, prêt accordé', $lo['ok'] && $lo['min_soc'] < 30);
// plafond manuel du prêt (curseur de la case du ballon) : remplace les limites automatiques, SOC compris
$manE = array_merge($onEcs, array('loan_cap' => 1000));
$sNo = array_merge($sL, array('forecast_hourly' => null, 'forecast_kwh' => null, 'soc' => 11));
$lo = energyManagerEngine::ecsLoan($sNo, $cfgL, array($manE), 900);
check('U5 prêt réglé à la main : 900 W accordés à SOC 11 % (au-dessus du mini) et sans prévision', $lo['ok'] && $lo['max_w'] == 1000 && strpos($lo['why'], 'à la main') !== false);
$lo = energyManagerEngine::ecsLoan(array_merge($sNo, array('soc' => 5)), $cfgL, array($manE), 900);
check('U5b prêt réglé à la main, SOC 5 % sous le mini (10 %) : refusé', !$lo['ok'] && strpos($lo['why'], 'SOC') !== false);
$lo = energyManagerEngine::ecsLoan($sNo, $cfgL, array($manE), 1196);
check('U6 prêt réglé à la main : 1196 W mesurés côté batterie (pertes de conversion comprises) restent accordés, l\'onduleur borne le prêt', $lo['ok'] && $lo['max_w'] == 1000);
$lo = energyManagerEngine::ecsLoan(array_merge($sNo, array('instant' => true)), $cfgL, array($manE), 900);
check('U7 prêt réglé à la main : même en mode instantané', $lo['ok'] && $lo['max_w'] == 1000);
$lo = energyManagerEngine::ecsLoan($sNo, $cfgL, array(array_merge($onEcs, array('loan_cap' => 0))), 50);
check('U8 prêt réglé à 0 W : la moindre décharge est refusée', !$lo['ok'] && $lo['max_w'] == 0);
$lo = energyManagerEngine::ecsLoan($sL, $cfgL, array(array_merge($onEcs, array('loan_cap' => null))), 800);
/* FS : répartition par équipement, dans l'ordre : le solaire puis la décharge de la batterie se partagent, EDF complète */
$fs = energyManagerEngine::flowShares(array(2200, 650, 480), 1500, -1000);
check('FS1 ballon d\'abord : sol 1500, bat 700, EDF 0 ; puis la clim prend le reste de la batterie, puis EDF', $fs[0] === array('sol' => 1500.0, 'bat' => 700.0, 'edf' => 0.0) && $fs[1] === array('sol' => 0.0, 'bat' => 300.0, 'edf' => 350.0) && $fs[2] === array('sol' => 0.0, 'bat' => 0.0, 'edf' => 480.0));
$fs = energyManagerEngine::flowShares(array(500, 300), 5000, 400);
check('FS2 solaire abondant, batterie en charge : tout solaire, jamais compté deux fois', $fs[0]['sol'] === 500.0 && $fs[1]['sol'] === 300.0 && $fs[0]['edf'] === 0.0);
check('FS3 solaire inconnu : pas de répartition', energyManagerEngine::flowShares(array(500), null, -100) === null);
$fs = energyManagerEngine::flowShares(array(0, 'x', 400), 100, null);
check('FS4 puissance nulle ou illisible : parts à 0 ; la somme des parts fait la puissance', $fs[0]['edf'] === 0.0 && $fs[1] === array('sol' => 0.0, 'bat' => 0.0, 'edf' => 0.0) && $fs[2] === array('sol' => 100.0, 'bat' => 0.0, 'edf' => 300.0));
check('U9 sans plafond manuel (null) : calcul automatique inchangé', $lo['ok'] && strpos($lo['why'], 'à la main') === false);

// 26g. SOC suffisant : la batterie peut compenser (pas de coupure)
$r = energyManagerEngine::decide(base(array('soc' => 80, 'pv' => 1500, 'grid' => 0, 'batt' => -800,
	'equips' => array(ecs(array('is_on' => true, 'power_real' => 2300))))));
check('SOC suffisant : le ballon peut être compensé par la batterie', find_action($r, 'equip', array('id' => 50, 'cmd' => 'off')) === null);

// 27. Échéance du ballon à 16 h : non chaud => alerte (une seule fois par jour côté plugin) ; ensuite il ne chauffe plus
//     qu'au soleil (règle v0.19.5 : hors heure creuse, au soleil à n'importe quelle heure de jour)
$r = energyManagerEngine::decide(base(array('minute' => 16 * 60 + 5, 'pv' => 3000, 'batt' => 0,
	'equips' => array(ecs(array('is_on' => true, 'power_real' => 2300, 'water_temp' => 45))))));
check('échéance 16 h : chauffe au soleil pas coupée', find_action($r, 'equip', array('id' => 50, 'cmd' => 'off')) === null);
$al = null;
foreach ($r['alerts'] as $x) { if (strpos($x['key'], 'ecs_deadline') === 0) { $al = $x; } }
check('échéance 16 h : alerte unique, « plus que sur le soleil »', $al !== null && !empty($al['once']) && strpos($al['message'], 'soleil') !== false && strpos($al['message'], 'mis sur OFF') === false);
$cut = null;
$mm = array();
for ($k = 0; $k < 8; $k++) {
	$r = energyManagerEngine::decide(base(array('now' => 1000000 + 10 * $k, 'minute' => 16 * 60 + 5, 'pv' => 100, 'grid' => 2000, 'batt' => 0, 'mem' => $mm,
		'equips' => array(ecs(array('is_on' => true, 'power_real' => 2300, 'water_temp' => 45))))));
	$mm = $r['mem'];
	if (($a = find_action($r, 'equip', array('id' => 50, 'cmd' => 'off'))) !== null && $cut === null) { $cut = $a['reason']; }
}
check('échéance 16 h sans soleil : coupé par le délestage', $cut !== null);

$r = energyManagerEngine::decide(base(array('minute' => 16 * 60 + 5, 'pv' => 3000, 'batt' => 0,
	'equips' => array(ecs(array('water_temp' => 56))))));
$none = true;
foreach ($r['alerts'] as $x) { if (strpos($x['key'], 'ecs_deadline') === 0) { $none = false; } }
check('échéance 16 h : ballon chaud, pas d\'alerte', $none);

$r = energyManagerEngine::decide(base(array('minute' => 15 * 60, 'pv' => 100, 'hc_afternoon' => true, 'equips' => array(ecs(array('water_temp' => 45))))));
check('avant 16 h : pas d\'alerte et chauffe EDF en HC', count($r['alerts']) === 0 && find_action($r, 'equip', array('id' => 50, 'cmd' => 'on')) !== null);

// 27b. Après l'échéance, la réponse Discord « Oui » (force_edf) permet de compléter
$r = energyManagerEngine::decide(base(array('minute' => 17 * 60, 'pv' => 100, 'equips' => array(ecs(array('water_temp' => 45, 'force_edf' => true))))));
check('après l\'échéance : complément EDF validé', find_action($r, 'equip', array('id' => 50, 'cmd' => 'on')) !== null);

// 28. Hoymiles : une charge arrive (Tesla en mode solaire avec de la place) => on libère un palier de 500 W (pas tout d'un coup)
$teslaBranchee = array('id' => 92, 'type' => 'tesla', 'name' => 'Tesla', 'mode' => 'auto', 'active' => true, 'power_real' => 0, 'power_theo' => 7000, 'priority' => 1);
$r = energyManagerEngine::decide(base(array('pv' => 2000, 'grid' => -100, 'hoy_limit' => 2000, 'equips' => array($teslaBranchee),
	'mem' => array('last_hoy_write' => 1000000 - 60))));
check('Tesla à déclencher : on libère 500 W (pas tout d\'un coup)', ($a = find_action($r, 'hoymiles')) !== null && $a['value'] == 2500);

// 28b. Rien à alimenter (batterie pleine, pas de charge) : la limite bridée reste bridée
$r = energyManagerEngine::decide(base(array('soc' => 100, 'pv' => 2000, 'grid' => -30, 'batt' => 0, 'hoy_limit' => 2000, 'equips' => array(),
	'mem' => array('last_hoy_write' => 1000000 - 500))));
check('rien à alimenter : la limite bridée reste', find_action($r, 'hoymiles') === null);

// 28c. Un consommateur voudrait démarrer et le surplus masqué par le bridage suffit : limite remise au max
$r = energyManagerEngine::decide(base(array('soc' => 100, 'pv' => 2000, 'grid' => -100, 'batt' => 0, 'hoy_limit' => 2000, 'equips' => array(rad(1)),
	'mem' => array('hoy_hidden' => 1500, 'last_hoy_write' => 1000000 - 5))));
check('surplus masqué : le consommateur démarre puis on libère +900 W (100 W déjà visibles)', ($a = find_action($r, 'hoymiles')) !== null && $a['value'] == 2900
	&& find_action($r, 'equip', array('id' => 1, 'cmd' => 'on')) !== null);

// 28d. Même cas sans surplus masqué : on ne rouvre pas pour rien (pas de bascule)
$r = energyManagerEngine::decide(base(array('soc' => 100, 'pv' => 2000, 'grid' => -30, 'batt' => 0, 'hoy_limit' => 2000, 'equips' => array(rad(1)),
	'mem' => array('hoy_hidden' => 0, 'last_hoy_write' => 1000000 - 5))));
check('consommateur en attente sans surplus masqué : limite inchangée', find_action($r, 'hoymiles') === null);

// 28e. Ballon > 50 °C : il n'est plus un consommateur à alimenter
$r = energyManagerEngine::decide(base(array('soc' => 100, 'pv' => 5000, 'grid' => -1500, 'batt' => 0,
	'equips' => array(ecs(array('water_temp' => 51, 'min_temp' => 55))), 'mem' => array('last_start' => 1000000))));
check('ballon qui ne peut pas démarrer (1500 < 1610 W) : limite bridée', ($a = find_action($r, 'hoymiles')) !== null && $a['value'] < 7600);

// 29. Tesla : jamais bridée. En charge à 1500 W (plage 460 W à 7200 W), grosse injection : la limite Hoymiles reste au max
$teslaEnCharge = array('id' => 93, 'type' => 'tesla', 'name' => 'Tesla', 'mode' => 'auto', 'active' => true, 'power_real' => 1500, 'power_theo' => 7200, 'priority' => 1);
$r = energyManagerEngine::decide(base(array('pv' => 6500, 'grid' => -2000, 'equips' => array($teslaEnCharge),
	'mem' => array('inj_any_since' => 1000000 - 400, 'inj_since' => 1000000 - 100))));
check('Tesla en charge (budget 1000 W) : réduction seulement jusqu\'au budget', ($a = find_action($r, 'hoymiles')) !== null && $a['value'] == 5500);

// 29b. Tesla bloquée (injection critique depuis plus de 5 min) : on finit par brider pour ne pas injecter
$r = energyManagerEngine::decide(base(array('pv' => 6500, 'grid' => -2000, 'equips' => array($teslaEnCharge),
	'mem' => array('inj_any_since' => 1000000 - 900, 'inj_since' => 1000000 - 400))));
check('Tesla bloquée > 5 min : limitation Hoymiles', ($a = find_action($r, 'hoymiles')) !== null && $a['value'] < 7600);

// 29c. Priorité Tesla, Tesla en mode solaire mais pas encore démarrée : la batterie ne se charge pas du tout (la Tesla prendra tout)
$teslaAttente = array_merge($teslaEnCharge, array('power_real' => 0));
$r = energyManagerEngine::decide(base(array('pv' => 3000, 'grid' => 0, 'batt' => 2000, 'cfg' => array('tesla_priority' => 'tesla'), 'equips' => array($teslaAttente))));
check('priorité Tesla : charge batterie coupée même avant le démarrage de la charge', ($a = find_action($r, 'charge_limit')) !== null && $a['value'] == 0);

// 29c2. Priorité Tesla mais Tesla pleine (plus de place) : la batterie reprend la charge
$teslaPleineP = array_merge($teslaEnCharge, array('power_real' => 7100));
$r = energyManagerEngine::decide(base(array('soc' => 80, 'pv' => 7600, 'grid' => 0, 'batt' => 0, 'charge_limit' => 0, 'cfg' => array('tesla_priority' => 'tesla'), 'equips' => array($teslaPleineP), 'mem' => array('tesla_prev_w' => 7100))));
check('priorité Tesla, Tesla pleine : la batterie recharge', ($a = find_action($r, 'charge_limit')) !== null && $a['value'] == 3680);

// 29c3. Priorité Batterie sous le seuil de SOC : la batterie charge à pleine puissance, pas de coupure
$r = energyManagerEngine::decide(base(array('soc' => 60, 'charge_limit' => 3680, 'cfg' => array('tesla_priority' => 'battery', 'battery_threshold' => 80), 'equips' => array($teslaEnCharge), 'mem' => array('tesla_prev_w' => 1500))));
check('priorité Batterie sous le seuil : charge batterie à pleine puissance', find_action($r, 'charge_limit') === null);

// 29c4. Priorité Batterie au-dessus du seuil : la Tesla passe d\'abord (batterie à 0 W)
$r = energyManagerEngine::decide(base(array('soc' => 85, 'charge_limit' => 3680, 'cfg' => array('tesla_priority' => 'battery', 'battery_threshold' => 80), 'equips' => array($teslaEnCharge), 'mem' => array('tesla_prev_w' => 1500))));
check('priorité Batterie au-dessus du seuil : la Tesla passe d\'abord', ($a = find_action($r, 'charge_limit')) !== null && $a['value'] == 0);

// 29c5. Le seuil est un curseur : à 100 %, la batterie passe toujours d\'abord
$r = energyManagerEngine::decide(base(array('soc' => 95, 'charge_limit' => 3680, 'cfg' => array('tesla_priority' => 'battery', 'battery_threshold' => 100), 'equips' => array($teslaEnCharge), 'mem' => array('tesla_prev_w' => 1500))));
check('seuil à 100 % : la batterie passe d\'abord', find_action($r, 'charge_limit') === null);

// 29d. Tesla en charge (>= 460 W) et priorité Tesla : batterie à 0 W
$r = energyManagerEngine::decide(base(array('pv' => 3000, 'grid' => 0, 'batt' => 500, 'cfg' => array('tesla_priority' => 'tesla'), 'equips' => array($teslaEnCharge))));
check('Tesla en charge + priorité Tesla : charge batterie à 0 W', ($a = find_action($r, 'charge_limit')) !== null && $a['value'] == 0);

// 30. Une seule chauffe par jour : ballon « terminé » (thermostat atteint), l'eau redescend sous le minimum : on ne le rechauffe pas
$r = energyManagerEngine::decide(base(array('minute' => 13 * 60, 'pv' => 4000, 'grid' => 0, 'batt' => 3000,
	'equips' => array(ecs(array('done_today' => true, 'water_temp' => 45))))));
check('ballon terminé mais froid (solaire) : pas de réchauffage', find_action($r, 'equip', array('id' => 50, 'cmd' => 'on')) === null);

$r = energyManagerEngine::decide(base(array('minute' => 15 * 60, 'pv' => 100, 'batt' => 0, 'hc_afternoon' => true,
	'equips' => array(ecs(array('done_today' => true, 'water_temp' => 45))))));
check('ballon terminé mais froid (HC d\'après-midi) : pas de chauffe EDF', find_action($r, 'equip', array('id' => 50, 'cmd' => 'on')) === null);

$r = energyManagerEngine::decide(base(array('minute' => 16 * 60 + 5, 'pv' => 3000, 'batt' => 0,
	'equips' => array(ecs(array('done_today' => true, 'water_temp' => 45))))));
$al = null;
foreach ($r['alerts'] as $x) { if (strpos($x['key'], 'ecs_deadline') === 0) { $al = $x; } }
check('ballon terminé mais froid à l\'échéance : ni chauffe ni alerte (une seule chauffe par jour)', find_action($r, 'equip', array('cmd' => 'on')) === null && $al === null);

// 30b. Température minimale atteinte dans la journée : on le laisse finir jusqu'à son thermostat, puis plus de chauffe
$r = energyManagerEngine::decide(base(array('minute' => 12 * 60, 'pv' => 4000, 'grid' => 0, 'batt' => 3000,
	'equips' => array(ecs(array('hot_today' => true, 'min_temp' => 53, 'water_temp' => 53.5, 'is_on' => true, 'power_real' => 2300))))));
check('53 °C atteints, ballon qui chauffe : on ne le coupe pas', find_action($r, 'equip', array('id' => 50, 'cmd' => 'off')) === null);
$r = energyManagerEngine::decide(base(array('minute' => 13 * 60, 'pv' => 4000, 'grid' => 0, 'batt' => 3000,
	'equips' => array(ecs(array('hot_today' => true, 'min_temp' => 53, 'water_temp' => 50, 'is_on' => false))))));
check('53 °C atteints plus tôt, eau redescendue, ballon à l\'arrêt : pas de nouvelle chauffe', find_action($r, 'equip', array('id' => 50, 'cmd' => 'on')) === null);
$r = energyManagerEngine::decide(base(array('minute' => 15 * 60, 'pv' => 100, 'batt' => 0, 'hc_afternoon' => true,
	'equips' => array(ecs(array('hot_today' => true, 'min_temp' => 53, 'water_temp' => 50, 'is_on' => false))))));
check('53 °C atteints, HC d\'après-midi : pas de chauffe EDF', find_action($r, 'equip', array('id' => 50, 'cmd' => 'on')) === null);
$r = energyManagerEngine::decide(base(array('minute' => 16 * 60 + 5, 'pv' => 3000, 'batt' => 0,
	'equips' => array(ecs(array('hot_today' => true, 'min_temp' => 53, 'water_temp' => 50, 'is_on' => false))))));
$al = null;
foreach ($r['alerts'] as $x) { if (strpos($x['key'], 'ecs_deadline') === 0) { $al = $x; } }
check('53 °C atteints plus tôt : pas d\'alerte d\'échéance', $al === null);
$r = energyManagerEngine::decide(base(array('minute' => 9 * 60, 'pv' => 4000, 'grid' => 0, 'batt' => 3000,
	'equips' => array(ecs(array('min_temp' => 53, 'water_temp' => 45))))));
check('jour suivant (rien atteint) : le ballon chauffe', find_action($r, 'equip', array('id' => 50, 'cmd' => 'on')) !== null);

// 30c. Chauffe EDF de l'après-midi lancée, température minimale atteinte pendant la chauffe : elle reste une chauffe EDF
//      jusqu'au thermostat (ni garde de l'onduleur levée, ni coupure faute de soleil ou de batterie). Cas réel : SOC 45 %,
//      réserve 80 %, mode instantané, eau à 50 °C pour un minimum de 50 °C.
$hc = array('minute' => 14 * 60 + 36, 'pv' => 490, 'soc' => 45, 'house' => 600, 'hc_afternoon' => true, 'hc_afternoon_end' => 16 * 60, 'instant' => 1,
	'cfg' => array('night_reserve' => 80));
$hcMem = array('tesla_off_since' => 1000000 - 86400, 'ecs_edf' => array('50' => 1000000 - 960), 'inv_hold' => 'chauffe EDF du ballon : la batterie garde sa charge pour la soirée');
$hotEcs = ecs(array('hot_today' => true, 'min_temp' => 50, 'water_temp' => 50.1, 'is_on' => true, 'power_real' => 2300));
$r = energyManagerEngine::decide(base(array_merge($hc, array('grid' => 2900, 'batt' => 0, 'inv_limit' => 0, 'mem' => $hcMem, 'equips' => array($hotEcs)))));
check('EDF 1 minimum atteint pendant la chauffe EDF : la garde de l\'onduleur reste (pas de remise au maximum)', find_action($r, 'inv_limit') === null);
check('EDF 2 minimum atteint pendant la chauffe EDF : le ballon n\'est pas coupé', find_action($r, 'equip', array('id' => 50, 'cmd' => 'off')) === null);
check('EDF 3 minimum atteint pendant la chauffe EDF : toujours mémorisée comme chauffe EDF', isset($r['mem']['ecs_edf']['50']));
check('EDF 4 avis : chauffe EDF jusqu\'au thermostat', strpos($r['info']['equips'][50]['text'], 'EDF') !== false && strpos($r['info']['equips'][50]['text'], 'thermostat') !== false);
// soutirage prolongé : pas de délestage de la chauffe EDF (cycles suivants, mémoire du moteur reprise)
$m2 = $r['mem'];
$cut = false;
for ($k = 1; $k <= 12; $k++) {
	$r = energyManagerEngine::decide(base(array_merge($hc, array('now' => 1000000 + 10 * $k, 'grid' => 2900, 'batt' => 0, 'inv_limit' => 0, 'mem' => $m2, 'equips' => array($hotEcs)))));
	$m2 = $r['mem'];
	$cut = $cut || find_action($r, 'equip', array('id' => 50, 'cmd' => 'off')) !== null || find_action($r, 'inv_limit') !== null;
}
check('EDF 5 deux minutes de soutirage : ni délestage du ballon, ni onduleur relâché', !$cut);
// complément EDF validé par l'utilisateur (force_edf) : même règle
$r = energyManagerEngine::decide(base(array_merge($hc, array('hc_afternoon' => false, 'grid' => 2900, 'batt' => 0, 'inv_limit' => 0, 'mem' => array('tesla_off_since' => 1000000 - 86400),
	'equips' => array(array_merge($hotEcs, array('force_edf' => true)))))));
check('EDF 6 complément EDF validé, minimum atteint : ni coupure ni onduleur relâché', find_action($r, 'equip', array('id' => 50, 'cmd' => 'off')) === null && find_action($r, 'inv_limit') === null);
// chauffe solaire qui atteint le minimum : inchangé (elle peut être délestée si le soleil s'en va)
$r = energyManagerEngine::decide(base(array('minute' => 12 * 60, 'pv' => 4000, 'grid' => 0, 'batt' => 3000,
	'equips' => array(ecs(array('hot_today' => true, 'min_temp' => 53, 'water_temp' => 53.5, 'is_on' => true, 'power_real' => 2300))))));
check('EDF 7 chauffe solaire au minimum : avis « on le laisse finir », source solaire', strpos($r['info']['equips'][50]['text'], 'EDF') === false);

// 30f. Règle : une chauffe en cours n'est jamais coupée avant le thermostat pendant l'heure creuse de l'après-midi,
//      seulement au retour en heures pleines. HC 14:00-16:20, heure limite 16 h, soleil faible, onduleur à 0 W.
$hcR = function ($minute, $over = array(), $ecsOver = array()) {
	return base(array_merge(array('minute' => $minute, 'pv' => 300, 'soc' => 45, 'house' => 600, 'grid' => 2600, 'batt' => 0, 'inv_limit' => 0,
		'hc_afternoon' => ($minute >= 840 && $minute < 980), 'hc_afternoon_end' => 980,
		'mem' => array('tesla_off_since' => 1000000 - 86400), 'equips' => array(ecs(array_merge(array('is_on' => true, 'power_real' => 2300, 'water_temp' => 46, 'min_temp' => 50), $ecsOver)))), $over));
};
$runFor = function ($st, $cycles) {
	$cut = null;
	for ($k = 0; $k < $cycles; $k++) {
		$st['now'] = 1000000 + 10 * $k;
		$r = energyManagerEngine::decide($st);
		$st['mem'] = $r['mem'];
		foreach ($r['actions'] as $a) {
			if ($a['type'] === 'equip' && $a['cmd'] === 'off' && $cut === null) {
				$cut = $a['reason'];
			}
		}
	}
	return array($cut, $r);
};
list($cut, $r) = $runFor($hcR(16 * 60, array('mem' => array('tesla_off_since' => 1000000 - 86400, 'ecs_edf' => array('50' => 1000000 - 600)))), 12);
check('HC1 16 h (heure limite) mais heure creuse jusqu\'à 16 h 20 : chauffe EDF pas coupée', $cut === null);
$al = null;
foreach ($r['alerts'] as $x) { if (strpos($x['key'], 'ecs_deadline') === 0) { $al = $x; } }
check('HC1 alerte d\'heure limite : la chauffe continue (pas « mis sur OFF »)', $al === null || (strpos($al['message'], 'mis sur OFF') === false && strpos($al['message'], '16h20') !== false));
list($cut, $r) = $runFor($hcR(15 * 60, array(), array('hot_today' => true, 'water_temp' => 51)), 12);
check('HC2 chauffe solaire en cours, minimum atteint, nuages pendant l\'HC : pas délestée', $cut === null);
list($cut, $r) = $runFor($hcR(15 * 60, array('grid' => 0, 'batt' => -2600, 'inv_limit' => 4000)), 12);
check('HC3 chauffe solaire en cours, la batterie la couvrirait, HC : pas coupée', $cut === null);
list($cut, $r) = $runFor($hcR(16 * 60 + 20, array('pv' => 100, 'mem' => array('tesla_off_since' => 1000000 - 86400, 'ecs_edf' => array('50' => 1000000 - 600)))), 3);
check('HC4 16 h 20, retour en heures pleines, chauffe EDF pas finie : coupée, raison « heures pleines »', $cut !== null && strpos($cut, 'heures pleines') !== false);
list($cut, $r) = $runFor($hcR(16 * 60 + 20, array('pv' => 100, 'mem' => array('tesla_off_since' => 1000000 - 86400, 'ecs_edf' => array('50' => 1000000 - 600))), array('hot_today' => true, 'water_temp' => 51)), 3);
check('HC5 16 h 20, minimum atteint, pas de soleil : coupée, raison « heures pleines »', $cut !== null && strpos($cut, 'heures pleines') !== false);
list($cut, $r) = $runFor($hcR(16 * 60 + 20, array('pv' => 4500, 'grid' => -1600, 'mem' => array('tesla_off_since' => 1000000 - 86400, 'ecs_edf' => array('50' => 1000000 - 600))), array('hot_today' => true, 'water_temp' => 51)), 6);
check('HC6 16 h 20 avec du soleil : la chauffe continue sur le soleil', $cut === null);
list($cut, $r) = $runFor($hcR(11 * 60, array(), array()), 12);
check('HC7 heures pleines (11 h), chauffe solaire, nuages : délestée (inchangé)', $cut !== null && strpos($cut, 'délestage') !== false);
$r = energyManagerEngine::decide($hcR(16 * 60 + 5, array(), array('is_on' => false, 'power_real' => 0)));
check('HC8 après l\'heure limite, ballon arrêté : pas de nouvelle chauffe (inchangé)', find_action($r, 'equip', array('id' => 50, 'cmd' => 'on')) === null);

// 30g. Règle : hors heure creuse, le ballon ne chauffe qu'au soleil, à n'importe quelle heure de jour. Une chauffe coupée par
//      manque de soleil avant le thermostat reprend à la prochaine éclaircie, sinon à l'heure creuse, même si l'eau a passé son minimum.
$askOn = function ($minute, $pv, $grid, $hcAft, $ecsOver) {
	$mem = array('tesla_off_since' => 1000000 - 86400);
	$on = null;
	$out = null;
	for ($k = 0; $k < 12 && $on === null; $k++) {
		$out = energyManagerEngine::decide(base(array('now' => 1000000 + 10 * $k, 'minute' => $minute, 'pv' => $pv, 'grid' => $grid, 'batt' => 0, 'soc' => 60, 'house' => 600,
			'inv_limit' => 4000, 'hc_afternoon' => $hcAft, 'hc_afternoon_end' => 980, 'cfg' => array('night_reserve' => 50), 'mem' => $mem,
			'equips' => array(ecs(array_merge(array('min_temp' => 50, 'water_temp' => 51), $ecsOver))))));
		$mem = $out['mem'];
		$on = find_action($out, 'equip', array('id' => 50, 'cmd' => 'on'));
	}
	return array($on, $out);
};
list($on, $r) = $askOn(720, 4500, -3000, false, array('hot_today' => true, 'ran_today' => true));
check('RP1 éclaircie 12 h, chauffe interrompue à 51 °C (thermostat pas atteint) : reprend au soleil', $on !== null && strpos($on['reason'], 'reprise') !== false);
list($on, $r) = $askOn(900, 100, 500, true, array('hot_today' => true, 'ran_today' => true));
check('RP2 heure creuse sans soleil, chauffe interrompue à 51 °C : reprend sur EDF', $on !== null && strpos($on['reason'], 'reprise') !== false && strpos($on['reason'], 'heure creuse') !== false);
list($on, $r) = $askOn(720, 4500, -3000, false, array('hot_today' => true, 'ran_today' => false, 'water_temp' => 55));
check('RP3 eau chaude de la veille, pas de chauffe aujourd\'hui : pas de chauffe (inchangé)', $on === null);
list($on, $r) = $askOn(900, 100, 500, true, array('hot_today' => true, 'ran_today' => true, 'done_today' => true));
check('RP4 thermostat atteint aujourd\'hui : plus de chauffe (inchangé)', $on === null);
list($on, $r) = $askOn(17 * 60, 4500, -3000, false, array('water_temp' => 46));
check('RP5 17 h (après l\'heure limite), eau 46 °C, soleil : chauffe au soleil', $on !== null);
list($on, $r) = $askOn(17 * 60, 100, 500, false, array('water_temp' => 46));
check('RP6 17 h sans soleil : pas de chauffe (pas d\'EDF hors heure creuse)', $on === null);
list($on, $r) = $askOn(16 * 60 + 5, 100, 500, true, array('water_temp' => 46));
check('RP7 heure creuse après l\'heure limite, eau froide, ballon arrêté : pas de chauffe EDF lancée (inchangé)', $on === null);
list($on, $r) = $askOn(17 * 60, 100, 500, false, array('water_temp' => 46, 'hot_today' => true, 'ran_today' => true));
check('RP8 chauffe interrompue, 17 h sans soleil : pas d\'EDF hors heure creuse', $on === null);

// 30d. Fin d'une garde de l'onduleur retardée (arrêt récent d'une Tesla) : la raison reste celle de la garde
$gm = array('tesla_off_since' => 1000000 - 5, 'inv_hold' => 'chauffe EDF du ballon : la batterie garde sa charge pour la soirée');
$r = energyManagerEngine::decide(base(array('inv_limit' => 0, 'mem' => $gm)));
check('GR1 garde finie, délai en cours : onduleur gardé, raison mémorisée', find_action($r, 'inv_limit') === null && strpos((string) $r['mem']['inv_hold'], 'chauffe EDF') === 0);
$r = energyManagerEngine::decide(base(array('now' => 1000000 + 120, 'inv_limit' => 0, 'mem' => $r['mem'])));
$a = find_action($r, 'inv_limit');
check('GR2 délai écoulé : « fin de la garde (chauffe EDF du ballon) », pas « la Tesla ne charge plus »', $a !== null && strpos($a['reason'], 'fin de la garde de la batterie (chauffe EDF du ballon)') === 0);

// 30e. Maximum du jour de l'eau du ballon (voyant du widget) : compté à partir de 6 h, ou pendant une chauffe
$t6 = strtotime('2026-12-15 06:30:00');
$t3 = strtotime('2026-12-15 03:00:00');
check('MX1 premier relevé du jour', energyManagerEngine::ecsDayMax('', $t6, 44.2, false) === '20261215;44.2');
check('MX2 le maximum monte, ne redescend pas', energyManagerEngine::ecsDayMax('20261215;44.2', $t6, 53, false) === '20261215;53' && energyManagerEngine::ecsDayMax('20261215;53', $t6, 47, false) === '20261215;53');
check('MX3 nouveau jour : on repart de zéro', energyManagerEngine::ecsDayMax('20261214;58', $t6, 40, false) === '20261215;40');
check('MX4 avant 6 h, sans chauffe : la chaleur de la veille ne compte pas', energyManagerEngine::ecsDayMax('20261214;58', $t3, 55, false) === '20261215;');
check('MX5 avant 6 h, pendant une chauffe : compte', energyManagerEngine::ecsDayMax('20261215;', $t3, 51, true) === '20261215;51');
check('MX6 sonde illisible : maximum inchangé', energyManagerEngine::ecsDayMax('20261215;44', $t6, null, false) === '20261215;44' && energyManagerEngine::ecsDayMax('20261215;44', $t6, 'abc', false) === '20261215;44');
check('MX7 valeur du jour', energyManagerEngine::ecsDayMaxValue('20261215;53', $t6) === 53.0 && energyManagerEngine::ecsDayMaxValue('20261214;53', $t6) === null && energyManagerEngine::ecsDayMaxValue('20261215;', $t6) === null && energyManagerEngine::ecsDayMaxValue('n\'importe', $t6) === null);

// 31. Tesla branchée : passage automatique en Solaire, une seule fois par branchement
$teslaStandby = array('id' => 95, 'type' => 'tesla', 'name' => 'Tesla', 'mode' => 'auto', 'active' => false, 'power_real' => 0, 'power_theo' => 7200,
	'priority' => 1, 'tesla_mode' => 'Stand-By', 'plugged' => true, 'plug_handled' => false);
$r = energyManagerEngine::decide(base(array('equips' => array($teslaStandby))));
check('Tesla branchée en Stand-By : passage en Solaire', ($a = find_action($r, 'tesla_mode', array('id' => 95))) !== null && $a['value'] === 'Solaire');

$r = energyManagerEngine::decide(base(array('equips' => array(array_merge($teslaStandby, array('plug_handled' => true))))));
check('Tesla déjà prise en charge pour ce branchement : rien', find_action($r, 'tesla_mode') === null);

$r = energyManagerEngine::decide(base(array('equips' => array(array_merge($teslaStandby, array('plugged' => false))))));
check('Tesla débranchée : rien', find_action($r, 'tesla_mode') === null);

$r = energyManagerEngine::decide(base(array('equips' => array(array_merge($teslaStandby, array('mode' => 'off', 'tesla_mode' => 'Non actif'))))));
check('Tesla « Non actif » : on n\'y touche pas', find_action($r, 'tesla_mode') === null);

$r = energyManagerEngine::decide(base(array('equips' => array(array_merge($teslaStandby, array('tesla_mode' => 'Planifié'))))));
check('Tesla « Planifié » choisi par l\'utilisateur : on n\'y touche pas', find_action($r, 'tesla_mode') === null);

$r = energyManagerEngine::decide(base(array('equips' => array(array_merge($teslaStandby, array('plugged' => null))))));
check('Tesla : branchement inconnu : rien', find_action($r, 'tesla_mode') === null);

// 32. Agressivité grande (2000 W) : paliers plus larges une fois la charge en cours
$teslaGrande = array_merge($teslaEnCharge, array('aggr_w' => 2000, 'power_real' => 3000));
$r = energyManagerEngine::decide(base(array('pv' => 7000, 'grid' => -3000, 'equips' => array($teslaGrande),
	'mem' => array('tesla_prev_w' => 3000, 'inj_since' => 1000000 - 30))));
check('agressivité grande : budget 2000 W', ($a = find_action($r, 'hoymiles')) !== null && $a['value'] == 6000);

// 32b. Même agressivité mais Tesla pas encore en charge : seulement 500 W pour la déclencher
$teslaGrandeAttente = array_merge($teslaGrande, array('power_real' => 0));
$r = energyManagerEngine::decide(base(array('pv' => 4000, 'grid' => -800, 'equips' => array($teslaGrandeAttente))));
check('agressivité grande mais Tesla à l\'arrêt : budget 500 W', ($a = find_action($r, 'hoymiles')) !== null && $a['value'] == 3700);

// 32c. Tesla en charge qui a consommé ce qui était libéré : palier suivant (+budget)
$teslaMoyenne = array_merge($teslaEnCharge, array('aggr_w' => 1000, 'power_real' => 3000));
$r = energyManagerEngine::decide(base(array('pv' => 5000, 'grid' => -100, 'hoy_limit' => 5000, 'equips' => array($teslaMoyenne),
	'mem' => array('tesla_prev_w' => 3000, 'last_hoy_write' => 1000000 - 60))));
check('Tesla consomme la puissance libérée : palier de +1000 W', ($a = find_action($r, 'hoymiles')) !== null && $a['value'] == 6000);

// 32d. Réglage manuel de la charge Tesla à la hausse : limite au maximum immédiatement
$teslaManuelle = array_merge($teslaEnCharge, array('power_real' => 5000));
$r = energyManagerEngine::decide(base(array('pv' => 3000, 'grid' => 0, 'hoy_limit' => 3000, 'equips' => array($teslaManuelle),
	'mem' => array('tesla_prev_w' => 0, 'last_hoy_write' => 1000000 - 5))));
check('charge Tesla augmentée à la main : limite au maximum', ($a = find_action($r, 'hoymiles')) !== null && $a['value'] == 7600);

// 32e. Marge EDF de teslasmartcharge (négative = soutirage toléré) : un soutirage inférieur ne déclenche pas de réaction
$teslaMarge = array_merge($teslaBranchee, array('margin' => -300));
$r = energyManagerEngine::decide(base(array('pv' => 3000, 'grid' => 200, 'hoy_limit' => 3000, 'equips' => array($teslaMarge),
	'mem' => array('tesla_prev_w' => 0, 'last_hoy_write' => 1000000 - 60))));
check('marge EDF -300 W : soutirage de 200 W toléré (pas de retour au maximum)', ($a = find_action($r, 'hoymiles')) === null || $a['value'] != 7600);
$r = energyManagerEngine::decide(base(array('pv' => 3000, 'grid' => 200, 'hoy_limit' => 3000, 'equips' => array($teslaBranchee),
	'mem' => array('tesla_prev_w' => 0, 'last_hoy_write' => 1000000 - 60))));
check('sans marge : soutirage de 200 W, limite au maximum', ($a = find_action($r, 'hoymiles')) !== null && $a['value'] == 7600);

// 32f. Pas d'alerte « injection critique » pendant que la Tesla monte dans son budget
$r = energyManagerEngine::decide(base(array('pv' => 5000, 'grid' => -1500, 'equips' => array($teslaGrande),
	'mem' => array('tesla_prev_w' => 3000, 'inj_since' => 1000000 - 60))));
$k = false;
foreach ($r['alerts'] as $x) { if ($x['key'] === 'injection') { $k = true; } }
check('Tesla dans son budget : pas d\'alerte d\'injection critique', !$k);
$r = energyManagerEngine::decide(base(array('pv' => 5000, 'grid' => -1500, 'equips' => array(), 'mem' => array('inj_since' => 1000000 - 60))));
$k = false;
foreach ($r['alerts'] as $x) { if ($x['key'] === 'injection') { $k = true; } }
check('sans Tesla : alerte d\'injection critique', $k);

// 33. Onduleur Victron : à 0 W pendant que la Tesla charge (pas de décharge de la batterie maison)
$r = energyManagerEngine::decide(base(array('inv_limit' => 4000, 'equips' => array($teslaEnCharge), 'mem' => array('tesla_prev_w' => 1500))));
check('Tesla en charge : onduleur à 0 W', ($a = find_action($r, 'inv_limit')) !== null && $a['value'] == 0);

$r = energyManagerEngine::decide(base(array('inv_limit' => 0, 'equips' => array($teslaEnCharge), 'mem' => array('tesla_prev_w' => 1500))));
check('Tesla en charge, onduleur déjà à 0 W : rien à envoyer', find_action($r, 'inv_limit') === null);

$teslaArret = array_merge($teslaEnCharge, array('power_real' => 0));
$r = energyManagerEngine::decide(base(array('inv_limit' => 0, 'equips' => array($teslaArret), 'mem' => array('tesla_off_since' => 1000000 - 60))));
check('Tesla à l\'arrêt depuis 60 s : onduleur remis au maximum', ($a = find_action($r, 'inv_limit')) !== null && $a['value'] == 4000);

$r = energyManagerEngine::decide(base(array('inv_limit' => 0, 'equips' => array($teslaArret), 'mem' => array())));
check('Tesla qui vient de s\'arrêter : on attend avant de rendre l\'onduleur', find_action($r, 'inv_limit') === null);

$r = energyManagerEngine::decide(base(array('inv_limit' => 0, 'equips' => array(), 'mem' => array('tesla_off_since' => 1000000 - 60))));
check('Tesla débranchée / absente : onduleur remis au maximum', ($a = find_action($r, 'inv_limit')) !== null && $a['value'] == 4000);

$teslaNonActif = array_merge($teslaEnCharge, array('mode' => 'off', 'active' => false, 'power_real' => 3000));
$r = energyManagerEngine::decide(base(array('inv_limit' => 4000, 'equips' => array($teslaNonActif))));
check('Tesla qui charge même hors mode solaire : onduleur à 0 W', ($a = find_action($r, 'inv_limit')) !== null && $a['value'] == 0);

// 34. Réserve de nuit apprise
check('nuit : moins de 3 mesures, valeur par défaut', energyManagerEngine::nightNeed(array(5.0, 5.5), 6) == 6.0);
check('nuit : 3 mesures identiques', energyManagerEngine::nightNeed(array(5, 5, 5), 6) == 5.0);
check('nuit : percentile 75 des mesures', energyManagerEngine::nightNeed(array(4, 5, 6, 7, 8), 6) == 7.0);
check('nuit : valeurs invalides ignorées', energyManagerEngine::nightNeed(array('x', 0, -3, 4, 4, 4), 6) == 4.0);
$cfgNuit = array('soc_min' => 10, 'batt_kwh' => 16, 'night_margin' => 15);
check('réserve : 6 kWh + 15 % de marge sur 16 kWh + SOC mini = 53 %', energyManagerEngine::reserveFromNeed(6, $cfgNuit) == 53.0);
check('réserve : plafonnée à 95 %', energyManagerEngine::reserveFromNeed(40, $cfgNuit) == 95.0);
check('réserve : au moins SOC mini + 10 %', energyManagerEngine::reserveFromNeed(0.1, $cfgNuit) == 20.0);

// 35. Sans Tesla active : au-delà de la tolérance de 300 W (dernier recours), l'injection est ramenée à zéro
$r = energyManagerEngine::decide(base(array('pv' => 3000, 'grid' => -400, 'batt' => 0, 'soc' => 100, 'equips' => array())));
check('sans Tesla : injection de 400 W ramenée à zéro', ($a = find_action($r, 'hoymiles')) !== null && $a['value'] == 2600);

$teslaDebranchee = array_merge($teslaEnCharge, array('active' => false, 'power_real' => 0, 'tesla_mode' => 'Stand-By', 'plugged' => false));
$r = energyManagerEngine::decide(base(array('pv' => 3000, 'grid' => -400, 'batt' => 0, 'soc' => 100, 'equips' => array($teslaDebranchee))));
check('Tesla non active : injection de 400 W ramenée à zéro', ($a = find_action($r, 'hoymiles')) !== null && $a['value'] == 2600);

// 35b. La batterie peut absorber davantage : on libère ce qu'elle peut prendre
$r = energyManagerEngine::decide(base(array('soc' => 60, 'pv' => 3000, 'grid' => -20, 'batt' => 1000, 'hoy_limit' => 3000, 'equips' => array(),
	'mem' => array('last_hoy_write' => 1000000 - 60))));
check('batterie qui peut absorber +2680 W : libérés sur la limite', ($a = find_action($r, 'hoymiles')) !== null && $a['value'] == 5680);

// 35c. Injection sous la tolérance de mesure : pas de réduction pour rien
$r = energyManagerEngine::decide(base(array('pv' => 3000, 'grid' => -40, 'batt' => 0, 'soc' => 100, 'equips' => array())));
check('injection de 40 W : pas de réduction', find_action($r, 'hoymiles') === null);

// 36. A3 : le moindre soutirage (bruit de mesure de 30 W) ne remet pas la limite au maximum
$r = energyManagerEngine::decide(base(array('pv' => 3000, 'grid' => 30, 'batt' => 3680, 'hoy_limit' => 3000, 'mem' => array('last_hoy_write' => 1000000 - 5))));
check('soutirage de 30 W (bruit) : aucune écriture Hoymiles', find_action($r, 'hoymiles') === null);

// 36b. A4 : Tesla déjà à 3000 W au tout premier cycle (aucune puissance précédente en mémoire) : pas de « réglage manuel »
$t = array_merge($teslaEnCharge, array('power_real' => 3000));
$r = energyManagerEngine::decide(base(array('pv' => 3000, 'grid' => 0, 'hoy_limit' => 3000, 'equips' => array($t), 'mem' => array('last_hoy_write' => 1000000 - 5))));
check('premier cycle, Tesla déjà à 3000 W : pas de faux réglage manuel', find_action($r, 'hoymiles') === null);

// 36c. A4 : palier légitime (+920 W < agressivité 1000 W + 300 W) : pas de réglage manuel
$t = array_merge($teslaEnCharge, array('power_real' => 3920));
$r = energyManagerEngine::decide(base(array('pv' => 4000, 'grid' => 0, 'hoy_limit' => 4000, 'equips' => array($t), 'mem' => array('tesla_prev_w' => 3000, 'last_hoy_write' => 1000000 - 5))));
check('palier de la Tesla (+920 W) : pas de remise au maximum', find_action($r, 'hoymiles') === null);

// 36d. A5 : surplus masqué périmé (production sous la limite, nuage) : il n'autorise plus de démarrage
$r = energyManagerEngine::decide(base(array('soc' => 100, 'pv' => 1000, 'grid' => -100, 'batt' => 0, 'hoy_limit' => 2000, 'equips' => array(rad(1)),
	'mem' => array('hoy_hidden' => 1500, 'last_hoy_write' => 1000000 - 5))));
check('surplus masqué périmé (pv sous la limite) : aucun démarrage', find_action($r, 'equip', array('cmd' => 'on')) === null);

// 36e. A6 : configuration vide / nulle / capacité nulle : valeurs par défaut, sans erreur
$r = energyManagerEngine::decide(base(array('cfg' => array('inj_critical' => '', 'talon' => null, 'batt_kwh' => 0), 'forecast_kwh' => 5, 'grid' => -1100, 'equips' => array(rad(1)))));
check('configuration vide ou nulle : valeurs par défaut, le radiateur démarre', find_action($r, 'equip', array('id' => 1, 'cmd' => 'on')) !== null);

// 36f. A8 : délestage pendant que la Tesla est en solaire mais ne charge pas encore
$r = energyManagerEngine::decide(base(array('grid' => 400, 'equips' => array($teslaSolaire, rad(1, array('is_on' => true, 'priority' => 1))), 'mem' => array('imp_since' => 1000000 - 60))));
check('Tesla en solaire sans charge, soutirage durable : le radiateur est délesté', find_action($r, 'equip', array('id' => 1, 'cmd' => 'off')) !== null);

// 36g. A8 : pas de délestage pendant que la Tesla charge réellement
$r = energyManagerEngine::decide(base(array('grid' => 400, 'equips' => array($teslaEnCharge, rad(1, array('is_on' => true, 'priority' => 1))), 'mem' => array('imp_since' => 1000000 - 60))));
check('Tesla en charge, soutirage durable : pas de délestage', find_action($r, 'equip', array('cmd' => 'off')) === null);

// 36h. A9 : réduction critique trop rapprochée de la précédente écriture (5 s) : on attend que Hoymiles applique
$r = energyManagerEngine::decide(base(array('pv' => 5000, 'grid' => -1500, 'hoy_limit' => 5000, 'mem' => array('last_hoy_write' => 1000000 - 5))));
check('réduction critique 5 s après la précédente : pas de nouvelle écriture', find_action($r, 'hoymiles') === null);

// 36i. A9 : 20 s après la précédente : la réduction critique passe
$r = energyManagerEngine::decide(base(array('pv' => 5000, 'grid' => -1500, 'hoy_limit' => 5000, 'mem' => array('last_hoy_write' => 1000000 - 20))));
check('réduction critique 20 s après la précédente : limite à 3500 W', ($a = find_action($r, 'hoymiles')) !== null && $a['value'] == 3500);

// 36j. A11 : sans mesure de batterie, on ne suppose pas qu'elle peut absorber
$r = energyManagerEngine::decide(base(array('batt' => null, 'soc' => 60, 'pv' => 3000, 'grid' => -20, 'hoy_limit' => 3000, 'mem' => array('last_hoy_write' => 1000000 - 60))));
check('batterie inconnue : aucune libération de la limite', find_action($r, 'hoymiles') === null);

// 36k. A12 : un ballon déjà chaud et terminé ne compte pas dans l'énergie à chauffer (SOC projeté = 40 + (5 - 0,4 x 7) x √0,85 / 16 x 100 = 52,7)
$r = energyManagerEngine::decide(base(array('soc' => 40, 'forecast_kwh' => 5, 'equips' => array(ecs(array('done_today' => true, 'water_temp' => 55))))));
check('ballon chaud et terminé : SOC projeté 53 %', $r['info']['night_projected'] == 53);

// avis par équipement (info['equips']) : utilisé par l'aperçu « si piloté »
$v = function ($r, $id) { return isset($r['info']['equips'][$id]) ? $r['info']['equips'][$id] : array('verdict' => '?', 'text' => ''); };

// 37. Prévision Solcast : plan du ballon en HC d'après-midi (besoin 200 L de 45 à 60 °C = 3,49 kWh, 2,3 kW => 91 min)
// 37a. soleil prévu suffisant : on attend, pas d'EDF ; plan affiché avec l'heure limite (16h00 - 91 min = 14h28)
$h = array_fill(0, 24, 0); $h[14] = 4.0; $h[15] = 4.0;
$st = array('minute' => 840, 'pv' => 100, 'batt' => 0, 'hc_afternoon' => true, 'hc_afternoon_end' => 980,
	'forecast_kwh' => 6, 'forecast_low_kwh' => 6, 'forecast_hourly' => $h, 'equips' => array(ecs(array('water_temp' => 45))));
$r = energyManagerEngine::decide(base($st));
check('Solcast suffisant : pas de chauffe EDF', find_action($r, 'equip', array('id' => 50, 'cmd' => 'on')) === null);
check('Solcast suffisant : plan affiché avec heure limite', strpos($r['info']['ecs_plan'], 'EDF au plus tard à 14h28') !== false);
check('avis : ballon attend le soleil', $v($r, 50)['verdict'] === 'keep_off' && strpos($v($r, 50)['text'], 'soleil') !== false);
// 37b. soleil prévu insuffisant : EDF tout de suite
$h2 = array_fill(0, 24, 0); $h2[14] = 0.5; $h2[15] = 0.5;
$r = energyManagerEngine::decide(base(array_merge($st, array('forecast_kwh' => 1, 'forecast_low_kwh' => 1, 'forecast_hourly' => $h2))));
check('Solcast insuffisant : chauffe EDF', ($a = find_action($r, 'equip', array('id' => 50, 'cmd' => 'on'))) !== null && strpos($a['reason'], 'heure creuse') !== false);
// 37c. heure limite atteinte (14h30 >= 14h28) : EDF même si le soleil prévu suffit
$r = energyManagerEngine::decide(base(array_merge($st, array('minute' => 870))));
check('heure limite atteinte : chauffe EDF', find_action($r, 'equip', array('id' => 50, 'cmd' => 'on')) !== null);
// 37d. prévision pessimiste = moitié : (4 + 4) x 0,5 - 0,4 x 2 = 3,2 < 3,49 => EDF
$r = energyManagerEngine::decide(base(array_merge($st, array('forecast_low_kwh' => 3))));
check('prévision pessimiste prise en compte : chauffe EDF', find_action($r, 'equip', array('id' => 50, 'cmd' => 'on')) !== null);
// 37e. sans prévision horaire : règle actuelle (EDF car soleil insuffisant)
$r = energyManagerEngine::decide(base(array('minute' => 870, 'pv' => 100, 'hc_afternoon' => true, 'equips' => array(ecs(array('water_temp' => 45))))));
check('sans Solcast : règle actuelle', find_action($r, 'equip', array('id' => 50, 'cmd' => 'on')) !== null);
// 37f. heures vides, J+0 nul, puissance nulle : pas d'erreur, plan EDF
$p = energyManagerEngine::ecsForecastPlan(ecs(array('water_temp' => 45, 'power_theo' => 0)), energyManagerEngine::DEFAULTS,
	array('minute' => 870, 'hc_afternoon_end' => 980, 'forecast_kwh' => 0, 'forecast_low_kwh' => 0, 'forecast_hourly' => array_fill(0, 24, '')));
check('valeurs vides et nulles : plan EDF sans erreur', is_array($p) && $p['edf'] === true);
// 37g. ballon déjà en chauffe pendant l'HC, même avec du soleil prévu : il finit au thermostat (règle v0.19.4 : jamais coupé
//      avant le thermostat pendant l'heure creuse), donc source EDF, non délestable
$w = energyManagerEngine::wants(ecs(array('water_temp' => 45, 'is_on' => true, 'power_real' => 2300)), energyManagerEngine::DEFAULTS,
	base(array_merge($st, array('_potential' => 0))), true, 2000);
check('ballon en chauffe pendant l\'HC, soleil prévu : finit au thermostat (source EDF)', $w['want'] === true && $w['source'] === 'edf' && strpos($w['why'], 'thermostat') !== false);
// 37g'. ballon lancé sur EDF (mémorisé) : il y reste même si le plan se recalcule en faveur du soleil
$r = energyManagerEngine::decide(base(array_merge($st, array('minute' => 875, 'pv' => 100, 'mem' => array('ecs_edf' => array('50' => 1000000 - 60)),
	'equips' => array(ecs(array('water_temp' => 55, 'is_on' => true, 'power_real' => 2300)))))));
check('ballon lancé sur EDF : pas d\'arrêt', find_action($r, 'equip', array('id' => 50, 'cmd' => 'off')) === null);
check('ballon lancé sur EDF : mémorisé', isset($r['mem']['ecs_edf']['50']));
// 37h. le matin, hors HC : le plan est déjà affiché
$r = energyManagerEngine::decide(base(array_merge($st, array('minute' => 600, 'hc_afternoon' => false))));
check('plan affiché le matin', strpos($r['info']['ecs_plan'], 'soleil prévu') !== false);

// 40. Avis par équipement (aperçu « si piloté »)
$teslaPlug = array('id' => 90, 'type' => 'tesla', 'name' => 'Tesla', 'mode' => 'auto', 'active' => false, 'plugged' => true, 'plug_handled' => false,
	'tesla_mode' => 'Stand-By', 'power_real' => 0, 'power_theo' => 7000, 'priority' => 1);
// 40a. surplus suffisant : on
$r = energyManagerEngine::decide(base(array('grid' => -1450, 'equips' => array(rad(1)))));
check('avis : allumerait', $v($r, 1)['verdict'] === 'on' && strpos($v($r, 1)['text'], 'surplus 1450 W ≥ 1000 W') !== false);
// 40b. surplus insuffisant : wait, sans le nom
$r = energyManagerEngine::decide(base(array('grid' => -300, 'equips' => array(rad(1)))));
check('avis : attendrait', $v($r, 1)['verdict'] === 'wait' && strpos($v($r, 1)['text'], 'surplus 300 W < 1000 W') !== false && strpos($v($r, 1)['text'], 'Radiateur 1') === false);
// 40c. stabilisation
$r = energyManagerEngine::decide(base(array('grid' => -1450, 'equips' => array(rad(1)), 'mem' => array('last_start' => 1000000 - 10))));
check('avis : stabilisation', $v($r, 1)['verdict'] === 'wait' && strpos($v($r, 1)['text'], 'stabilisation') !== false);
// 40c'. surplus suffisant pendant la stabilisation : le texte ne dit pas « 1450 W < 1000 W »
check('avis : stabilisation avec surplus suffisant, comparaison juste', $v($r, 1)['verdict'] === 'wait' && strpos($v($r, 1)['text'], ' < ') === false && strpos($v($r, 1)['text'], '≥') !== false);
// 40d. un démarrage par cycle : le second attend le prochain cycle
$r = energyManagerEngine::decide(base(array('grid' => -3000, 'pv' => 5200, 'equips' => array(rad(1), rad(2)))));
check('avis : second démarrage au prochain cycle', $v($r, 1)['verdict'] === 'on' && $v($r, 2)['verdict'] === 'wait' && strpos($v($r, 2)['text'], 'prochain cycle') !== false);
// 40e. délestage
$r = energyManagerEngine::decide(base(array('grid' => 400, 'equips' => array(rad(1, array('is_on' => true, 'power_real' => 1000))), 'mem' => array('imp_since' => 1000000 - 60))));
check('avis : couperait (délestage)', $v($r, 1)['verdict'] === 'off' && strpos($v($r, 1)['text'], 'délestage') !== false);
// 40f. pièce chaude : keep_off avec la raison
$r = energyManagerEngine::decide(base(array('grid' => -1450, 'equips' => array(rad(1, array('temp' => 23))))));
check('avis : resterait éteint', $v($r, 1)['verdict'] === 'keep_off' && strpos($v($r, 1)['text'], '23 °C ≥ 22 °C') !== false);
// 40g. allumé et encore utile : keep_on
$r = energyManagerEngine::decide(base(array('grid' => 0, 'equips' => array(rad(1, array('is_on' => true, 'power_real' => 1000))))));
check('avis : resterait allumé', $v($r, 1)['verdict'] === 'keep_on' && strpos($v($r, 1)['text'], 'pièce à 18') !== false);
// 40h. données périmées : none pour chaque équipement
$r = energyManagerEngine::decide(base(array('stale' => array('grid'), 'equips' => array(rad(1), ecs()))));
check('avis : sécurité', $v($r, 1)['verdict'] === 'none' && $v($r, 50)['verdict'] === 'none' && strpos($v($r, 1)['text'], 'obsolètes') !== false);
// 40i. Tesla branchée en Stand-By : passerait en Solaire
$r = energyManagerEngine::decide(base(array('equips' => array($teslaPlug))));
check('avis Tesla : passerait en Solaire', $v($r, 90)['verdict'] === 'tesla' && strpos($v($r, 90)['text'], 'Solaire') !== false);
// 40j. Tesla en charge : onduleur à 0 W
$r = energyManagerEngine::decide(base(array('equips' => array($teslaCharge))));
check('avis Tesla : onduleur à 0 W', strpos($v($r, 91)['text'], 'onduleur') !== false);
// 40k. Tesla prioritaire qui monte : le radiateur attend, la Tesla le dit
$r = energyManagerEngine::decide(base(array('grid' => -1200, 'cfg' => array('tesla_priority' => 'tesla'), 'equips' => array($teslaSolaire, rad(1)), 'mem' => array('inj_any_since' => 1000000 - 30))));
check('avis : radiateur retenu par la Tesla', $v($r, 1)['verdict'] === 'wait' && strpos($v($r, 1)['text'], 'priorité Tesla') !== false);
check('avis Tesla : retient les autres', strpos($v($r, 90)['text'], 'attendent') !== false);
// 40l. Tesla débranchée
$r = energyManagerEngine::decide(base(array('equips' => array(array_merge($teslaPlug, array('plugged' => false))))));
check('avis Tesla : débranchée', strpos($v($r, 90)['text'], 'débranchée') !== false && find_action($r, 'tesla_mode') === null);
// 40m. clim : l'avis vient du module des clims (plus « pas encore pilotée »)
$r = energyManagerEngine::decide(base(array('season' => 'heat', 'equips' => array(climEq(70)))));
check('avis : clim pilotée par le module', $v($r, 70)['verdict'] !== 'none' && isset($r['info']['clim'][70]));

// 41. Clims : servies après le ballon, avant les radiateurs
// radiateur bloqué tant qu'une clim pilotée n'est pas au plafond
$m = array('clim' => array('day' => date('Ymd', 1000000), 'above_since' => 990000, 'below_since' => 0,
	'groups' => array('g' => array('started' => 1, 'stopped' => 0, 'last_step' => 0)),
	'splits' => array(7 => array('origin' => 18, 'ceiling' => 23, 'mode' => 'heat', 'on_by_us' => 1))));
$r = energyManagerEngine::decide(base(array('grid' => -1500, 'season' => 'heat', 'equips' => array(rad(1), climEq(7, array('mode_read' => 'heat', 'setpoint' => 20))), 'mem' => $m)));
check('clim avant radiateur : la clim monte', find_action($r, 'clim_setpoint', array('id' => 7)) !== null);
check('clim avant radiateur : radiateur pas démarré', find_action($r, 'equip', array('id' => 1, 'cmd' => 'on')) === null);
check('clim avant radiateur : avis du radiateur', $v($r, 1)['verdict'] === 'wait' && strpos($v($r, 1)['text'], 'climatisations passent d\'abord') !== false);
check('clim avant radiateur : état de la clim transmis', $r['info']['clim'][7]['state'] === 'regul' && $r['mem']['clim']['splits'][7]['sent'] == 20.5);
$r = energyManagerEngine::decide(base(array('grid' => -1500, 'season' => 'heat', 'equips' => array(rad(1), climEq(7, array('mode_read' => 'heat', 'setpoint' => 23))), 'mem' => $m)));
check('clim au plafond : le radiateur démarre', find_action($r, 'equip', array('id' => 1, 'cmd' => 'on')) !== null);
// un pas de clim ne libère rien sur la limite Hoymiles (la batterie fait tampon)
$mh = array_merge($m, array('hoy_hidden' => 500, 'last_hoy_write' => 0));
$r = energyManagerEngine::decide(base(array('grid' => 0, 'pv' => 5000, 'batt' => 3680, 'hoy_limit' => 5000, 'season' => 'heat', 'equips' => array(climEq(7, array('mode_read' => 'heat', 'setpoint' => 20))), 'mem' => $mh)));
check('pas de clim : la clim monte sur le surplus masqué', find_action($r, 'clim_setpoint', array('id' => 7)) !== null);
check('pas de clim : limite Hoymiles non relevée', find_action($r, 'hoymiles') === null);
// un seul geste : le ballon démarre, la clim attend
$r = energyManagerEngine::decide(base(array('grid' => -3000, 'pv' => 5200, 'season' => 'heat', 'equips' => array(ecs(), climEq(7, array('mode_read' => 'heat', 'setpoint' => 20))), 'mem' => $m)));
check('un geste par cycle : ballon puis clim', find_action($r, 'equip', array('id' => 50, 'cmd' => 'on')) !== null && find_action($r, 'clim_setpoint') === null);
// délestage : radiateur d'abord
$mi = array_merge($m, array('imp_since' => 1000000 - 60));
$r = energyManagerEngine::decide(base(array('grid' => 400, 'season' => 'heat', 'equips' => array(rad(1, array('is_on' => true)), climEq(7, array('mode_read' => 'heat', 'setpoint' => 21))), 'mem' => $mi)));
check('délestage : radiateur coupé, clim inchangée', find_action($r, 'equip', array('id' => 1, 'cmd' => 'off')) !== null && find_action($r, 'clim_setpoint') === null);
// délestage : le ballon passe avant les clims, il n'est pas coupé tant qu'une clim allumée par le plugin peut baisser
$r = energyManagerEngine::decide(base(array('grid' => 400, 'season' => 'heat', 'equips' => array(ecs(array('is_on' => true)), climEq(7, array('mode_read' => 'heat', 'setpoint' => 21))), 'mem' => $mi)));
check('délestage : ballon gardé, la clim baisse d\'abord', find_action($r, 'equip', array('id' => 50, 'cmd' => 'off')) === null
	&& find_action($r, 'clim_setpoint', array('id' => 7, 'value' => 20.5)) !== null);
$r = energyManagerEngine::decide(base(array('grid' => 400, 'season' => 'heat', 'equips' => array(ecs(array('is_on' => true)), climEq(7, array('mode_read' => 'heat', 'setpoint' => 18.5))), 'mem' => $mi)));
check('délestage : clim au repos, le ballon est coupé', find_action($r, 'equip', array('id' => 50, 'cmd' => 'off')) !== null);
// la clim compte comme consommateur pour le curseur de charge
$r = energyManagerEngine::decide(base(array('grid' => -500, 'season' => 'heat', 'cfg' => array('charge_choice' => 'low'), 'equips' => array(climEq(7, array('mode_read' => 'heat', 'setpoint' => 20))), 'mem' => $m)));
check('curseur : une clim sous son plafond est un consommateur', strpos($r['info']['charge_level']['why'], 'aucun autre consommateur') === false);
// avis transmis
check('avis de la clim (plus « pas encore pilotée »)', $r['info']['equips'][7]['verdict'] !== 'none');
// curseur avec prévision (le niveau « faible » suffit) : la clim sous son plafond garde le choix, au plafond la batterie prend tout
$sunC = array_fill(0, 24, 0.0); for ($h = 9; $h <= 18; $h++) { $sunC[$h] = 4.0; }
$sc = array('minute' => 540, 'soc' => 30, 'forecast_kwh' => 10, 'forecast_low_kwh' => 10, 'forecast_hourly' => $sunC, 'season' => 'heat',
	'cfg' => array('night_reserve' => 50, 'charge_choice' => 'low'), 'mem' => $m);
$r = energyManagerEngine::decide(base(array_merge($sc, array('equips' => array(climEq(7, array('mode_read' => 'heat', 'setpoint' => 20)))))));
check('curseur (prévision) : clim sous son plafond, le choix « faible » s\'applique', $r['info']['charge_level']['level'] === 'low');
$r = energyManagerEngine::decide(base(array_merge($sc, array('equips' => array(climEq(7, array('mode_read' => 'heat', 'setpoint' => 23)))))));
check('curseur (prévision) : clim au plafond, la batterie prend tout', $r['info']['charge_level']['level'] === 'high' && strpos($r['info']['charge_level']['why'], 'aucun autre consommateur') !== false);
// données périmées : la mémoire des clims est gardée telle quelle
$r = energyManagerEngine::decide(base(array('stale' => array('grid'), 'season' => 'heat', 'equips' => array(climEq(7)), 'mem' => $m)));
check('données périmées : mémoire des clims gardée', $r['mem']['clim'] === $m['clim']);

// 41b. Priorités face à la batterie : priorité 1 avant la batterie, priorités 2 et 3 après la cible (ou si la prévision la garantit)
$cl = function ($prio, $sp = 20) { return climEq(7, array('priority' => $prio, 'mode_read' => 'heat', 'setpoint' => $sp)); };
$sunP = array_fill(0, 24, 0.0); for ($h = 9; $h <= 18; $h++) { $sunP[$h] = 4.0; }
$sunN = array_fill(0, 24, 0.0); for ($h = 9; $h <= 18; $h++) { $sunN[$h] = 0.3; }
// priorité 1 : la clim prend le surplus que la batterie recevrait (nuit couverte)
$r = energyManagerEngine::decide(base(array('soc' => 80, 'batt' => 1500, 'grid' => 0, 'season' => 'heat', 'equips' => array($cl(1)), 'mem' => $m)));
check('P1 priorité 1 : la clim monte sur le surplus de la batterie', find_action($r, 'clim_setpoint', array('id' => 7)) !== null);
$r = energyManagerEngine::decide(base(array('soc' => 40, 'batt' => 1500, 'grid' => 0, 'season' => 'heat', 'equips' => array($cl(1)), 'mem' => $m)));
check('P2 priorité 1 : nuit non couverte, la batterie passe d\'abord', find_action($r, 'clim_setpoint') === null);
// priorité 2 : attend la cible de la batterie
$r = energyManagerEngine::decide(base(array('soc' => 80, 'batt' => 1500, 'grid' => -1500, 'season' => 'heat', 'equips' => array($cl(2)), 'mem' => $m)));
check('P3 priorité 2 : batterie sous la cible, la clim attend', find_action($r, 'clim_setpoint') === null
	&& $v($r, 7)['verdict'] === 'wait' && strpos($v($r, 7)['text'], 'batterie') !== false);
$r = energyManagerEngine::decide(base(array('soc' => 100, 'batt' => 0, 'grid' => -1500, 'season' => 'heat', 'equips' => array($cl(2)), 'mem' => $m)));
check('P4 priorité 2 : batterie à la cible, la clim monte', find_action($r, 'clim_setpoint', array('id' => 7)) !== null);
// priorité 2 : la prévision garantit la cible malgré la clim
$r = energyManagerEngine::decide(base(array('soc' => 80, 'batt' => 1500, 'grid' => 0, 'forecast_kwh' => 28, 'forecast_low_kwh' => 28, 'forecast_hourly' => $sunP,
	'season' => 'heat', 'equips' => array($cl(2)), 'mem' => $m)));
check('P5 priorité 2 : prévision généreuse, la clim monte', find_action($r, 'clim_setpoint', array('id' => 7)) !== null);
$r = energyManagerEngine::decide(base(array('soc' => 80, 'batt' => 1500, 'grid' => 0, 'forecast_kwh' => 2, 'forecast_low_kwh' => 2, 'forecast_hourly' => $sunN,
	'season' => 'heat', 'equips' => array($cl(2)), 'mem' => $m)));
check('P6 priorité 2 : prévision faible, la clim attend', find_action($r, 'clim_setpoint') === null);
$r = energyManagerEngine::decide(base(array('soc' => 40, 'batt' => 1500, 'grid' => 0, 'forecast_kwh' => 28, 'forecast_low_kwh' => 28, 'forecast_hourly' => $sunP,
	'season' => 'heat', 'equips' => array($cl(2)), 'mem' => $m)));
check('P6b priorité 2 : batterie sous la réserve de nuit, la clim attend même avec du soleil', find_action($r, 'clim_setpoint') === null);
// radiateurs : priorité 1 avant la batterie, priorité 3 après la cible
$r = energyManagerEngine::decide(base(array('soc' => 80, 'batt' => 1500, 'grid' => 0, 'equips' => array(rad(1, array('priority' => 1))))));
check('P7 radiateur priorité 1 : démarre sur le surplus de la batterie', find_action($r, 'equip', array('id' => 1, 'cmd' => 'on')) !== null);
$r = energyManagerEngine::decide(base(array('soc' => 80, 'batt' => 0, 'grid' => -1500, 'equips' => array(rad(1, array('priority' => 3))))));
check('P8 radiateur priorité 3 : batterie sous la cible, il attend', find_action($r, 'equip', array('cmd' => 'on')) === null
	&& $v($r, 1)['verdict'] === 'wait' && strpos($v($r, 1)['text'], 'batterie') !== false);
$r = energyManagerEngine::decide(base(array('soc' => 100, 'batt' => 0, 'grid' => -1500, 'equips' => array(rad(1, array('priority' => 3))))));
check('P9 radiateur priorité 3 : batterie à la cible, il démarre', find_action($r, 'equip', array('id' => 1, 'cmd' => 'on')) !== null);
// priorité 4 (radiateurs classiques) : comme les priorités 2 et 3, après la batterie
$r = energyManagerEngine::decide(base(array('soc' => 80, 'batt' => 0, 'grid' => -1500, 'equips' => array(rad(1, array('priority' => 4))))));
check('P8b radiateur priorité 4 : batterie sous la cible, il attend', find_action($r, 'equip', array('cmd' => 'on')) === null && $v($r, 1)['verdict'] === 'wait');
$r = energyManagerEngine::decide(base(array('soc' => 100, 'batt' => 0, 'grid' => -1500, 'equips' => array(rad(1, array('priority' => 4))))));
check('P9b radiateur priorité 4 : batterie à la cible, il démarre', find_action($r, 'equip', array('id' => 1, 'cmd' => 'on')) !== null);
// clims : le démarrage du matin suit la règle (priorité 2 : pas avant la cible de la batterie ; priorité 1 : nuit couverte)
$mS = array('clim' => array('day' => date('Ymd', 1000000), 'above_since' => 990000, 'below_since' => 0, 'groups' => array(), 'splits' => array()));
$cs = function ($prio) { return climEq(7, array('priority' => $prio, 'mode_read' => 'off', 'setpoint' => 18)); };
$r = energyManagerEngine::decide(base(array('soc' => 80, 'batt' => 1500, 'season' => 'heat', 'equips' => array($cs(2)), 'mem' => $mS)));
check('S5 clim priorité 2 : batterie sous la cible, elle reste éteinte', find_action($r, 'clim_mode') === null && $v($r, 7)['verdict'] === 'wait');
$r = energyManagerEngine::decide(base(array('soc' => 100, 'batt' => 0, 'season' => 'heat', 'equips' => array($cs(2)), 'mem' => $mS)));
check('S6 clim priorité 2 : batterie à la cible, elle démarre', find_action($r, 'clim_mode', array('value' => 'heat')) !== null);
$r = energyManagerEngine::decide(base(array('soc' => 80, 'batt' => 1500, 'season' => 'heat', 'equips' => array($cs(1)), 'mem' => $mS)));
check('S7 clim priorité 1 : nuit couverte, elle démarre', find_action($r, 'clim_mode', array('value' => 'heat')) !== null);
$r = energyManagerEngine::decide(base(array('soc' => 30, 'batt' => 1500, 'season' => 'heat', 'equips' => array($cs(1)), 'mem' => $mS)));
check('S8 clim priorité 1 : nuit non couverte, elle reste éteinte', find_action($r, 'clim_mode') === null && $v($r, 7)['verdict'] === 'wait');
// période grise : le message donne le SOC prévu, jamais le SOC actuel quand l'évaluation n'a pas eu lieu ce cycle
$sunG = array_fill(0, 24, 0.0); for ($h = 9; $h <= 16; $h++) { $sunG[$h] = 0.5; }
$r = energyManagerEngine::decide(base(array('minute' => 10 * 60, 'soc' => 90, 'batt' => 0, 'grid' => 400, 'forecast_kwh' => 4, 'forecast_low_kwh' => 4, 'forecast_hourly' => $sunG,
	'mem' => array('grey' => 1, 'grey_eval' => 1000000 - 5, 'grey_changed' => 1000000 - 60))));
$inv = find_action($r, 'inv_limit');
check('G1 période grise : le message n\'affiche pas le SOC actuel comme SOC prévu', $inv !== null && strpos($inv['reason'], 'SOC prévu 90 %') === false && strpos($inv['reason'], 'SOC prévu') !== false);
// Mode instantané : les ordres ne suivent aucune prévision (ni période grise, ni réserve de nuit prévue, ni prêt calculé)
$mI = array('draw_since' => 1000000 - 1000);
$ins = function ($over, $cfg = array()) use ($sunBig, $mS) {
	return energyManagerEngine::decide(base(array_merge(array('instant' => true, 'minute' => 12 * 60, 'forecast_kwh' => 28, 'forecast_low_kwh' => 28, 'forecast_hourly' => $sunBig, 'cfg' => $cfg), $over)));
};
// I1 : période grise ignorée (la prévision disait « batterie vide au soir »)
$sunNone = array_fill(0, 24, 0.0);
$r = energyManagerEngine::decide(base(array('minute' => 10 * 60, 'soc' => 60, 'batt' => 0, 'forecast_kwh' => 0.5, 'forecast_low_kwh' => 0.5, 'forecast_hourly' => $sunNone, 'cons_hourly' => array_fill(0, 24, 1.5), 'inv_limit' => 4000)));
check('I1a sans mode instantané : période grise (onduleur à 0 W)', ($a = find_action($r, 'inv_limit')) !== null && $a['value'] == 0);
$r = energyManagerEngine::decide(base(array('instant' => true, 'minute' => 10 * 60, 'soc' => 60, 'batt' => 0, 'forecast_kwh' => 0.5, 'forecast_low_kwh' => 0.5, 'forecast_hourly' => $sunNone, 'cons_hourly' => array_fill(0, 24, 1.5), 'inv_limit' => 4000)));
check('I1b mode instantané : pas de période grise', find_action($r, 'inv_limit') === null && ($r['mem']['grey'] ?? 0) === 0);
// I2 : curseur de charge = ton choix, sans montée automatique
$cfgC = array_merge(energyManagerEngine::DEFAULTS, array('charge_choice' => 'low'));
$sC = base(array('minute' => 9 * 60, 'soc' => 30, 'instant' => true, 'forecast_kwh' => 1, 'forecast_low_kwh' => 1, 'forecast_hourly' => $sunNone));
$lv = energyManagerEngine::chargeLevel($sC, $cfgC, array(), array());
check('I2a curseur : ton choix « faible », pas de montée automatique', $lv['level'] === 'low' && strpos($lv['why'], 'instantané') !== false);
$lv = energyManagerEngine::chargeLevel(array_merge($sC, array('instant' => false)), $cfgC, array(), array());
check('I2b sans mode instantané : la prévision monte le curseur', $lv['level'] !== 'low');
// I3 : le ballon est complété par la batterie tant que le SOC dépasse la jauge (réserve de nuit), coupé sinon
$onE = ecs(array('is_on' => true, 'power_real' => 2300));
$r = $ins(array('soc' => 70, 'pv' => 1500, 'grid' => 0, 'batt' => -800, 'mem' => $mI, 'equips' => array($onE), 'forecast_kwh' => null, 'forecast_low_kwh' => null, 'forecast_hourly' => null), array('night_reserve' => 50));
check('I3a SOC 70 % > jauge 50 % : la batterie complète le ballon', find_action($r, 'equip', array('id' => 50, 'cmd' => 'off')) === null);
$r = $ins(array('soc' => 40, 'pv' => 1500, 'grid' => 0, 'batt' => -800, 'mem' => $mI, 'equips' => array($onE)), array('night_reserve' => 50));
check('I3b SOC 40 % < jauge 50 % : ballon coupé (la prévision généreuse n\'y change rien)', find_action($r, 'equip', array('id' => 50, 'cmd' => 'off')) !== null);
// I4 : priorité 2 : seule la cible de la batterie compte, la prévision garantissant la cible est ignorée
$cl4 = climEq(7, array('priority' => 2, 'mode_read' => 'heat', 'setpoint' => 20));
$r = $ins(array('soc' => 80, 'batt' => 1500, 'grid' => 0, 'season' => 'heat', 'equips' => array($cl4), 'mem' => $m));
check('I4a priorité 2 : batterie à 80 % sous la cible, la clim attend malgré la prévision généreuse', find_action($r, 'clim_setpoint') === null);
$r = $ins(array('soc' => 100, 'batt' => 0, 'grid' => -1500, 'season' => 'heat', 'equips' => array($cl4), 'mem' => $m));
check('I4b priorité 2 : batterie à la cible, la clim monte', find_action($r, 'clim_setpoint', array('id' => 7)) !== null);
// I5 : priorité 1 : pas de garde-fou de nuit en instantané
$cl5 = climEq(7, array('priority' => 1, 'mode_read' => 'heat', 'setpoint' => 20));
$r = $ins(array('soc' => 30, 'batt' => 1500, 'grid' => 0, 'season' => 'heat', 'equips' => array($cl5), 'mem' => $m));
check('I5 priorité 1 : SOC 30 %, la clim monte quand même (pas de nuit à couvrir en instantané)', find_action($r, 'clim_setpoint', array('id' => 7)) !== null);
// I6 : les autres consommateurs ne sont jamais complétés par la batterie
$r = $ins(array('soc' => 90, 'pv' => 800, 'grid' => 0, 'batt' => -800, 'mem' => $mI, 'equips' => array(rad(1, array('is_on' => true, 'power_real' => 1000)))));
check('I6 radiateur allumé et batterie qui se décharge : délesté, même à 90 %', find_action($r, 'equip', array('id' => 1, 'cmd' => 'off')) !== null);
// le ballon reste prioritaire sur tout
$r = energyManagerEngine::decide(base(array('soc' => 80, 'batt' => 2500, 'grid' => 0, 'equips' => array(ecs(), rad(1, array('priority' => 1))))));
check('P10 ballon d\'abord, puis les priorités 1', find_action($r, 'equip', array('id' => 50, 'cmd' => 'on')) !== null && find_action($r, 'equip', array('id' => 1, 'cmd' => 'on')) === null);
// une clim de priorité 2 bloquée ne compte pas comme consommateur pour le curseur de charge
$r = energyManagerEngine::decide(base(array_merge($sc, array('equips' => array($cl(1))))));
check('P11a curseur : clim priorité 1 sous son plafond, le choix « faible » s\'applique', $r['info']['charge_level']['level'] === 'low');
$r = energyManagerEngine::decide(base(array_merge($sc, array('equips' => array($cl(2))))));
check('P11b curseur : clim priorité 2 bloquée par la batterie, elle ne retient pas la charge', $r['info']['charge_level']['level'] === 'high' && strpos($r['info']['charge_level']['why'], 'aucun autre consommateur') !== false);


// 41. Soleil direct d'abord (v0.16)
$r = energyManagerEngine::decide(base(array('grid' => -900, 'equips' => array(rad(1)))));
check('D1 surplus 900 W < 100 % de 1000 W : attend', find_action($r, 'equip', array('cmd' => 'on')) === null && strpos($v($r, 1)['text'], 'surplus 900 W < 1000 W') !== false);
$r = energyManagerEngine::decide(base(array('grid' => -1000, 'equips' => array(rad(1)))));
check('D1b surplus 1000 W : démarre', find_action($r, 'equip', array('id' => 1, 'cmd' => 'on')) !== null);
$radOn = rad(1, array('is_on' => true, 'power_real' => 1000));
$r = energyManagerEngine::decide(base(array('batt' => -640, 'equips' => array($radOn), 'mem' => array('draw_since' => 1000000 - 61))));
$a = find_action($r, 'equip', array('id' => 1, 'cmd' => 'off'));
check('D2 décharge 640 W depuis 61 s, sans prévision : coupé', $a !== null && strpos($a['reason'], 'batterie en décharge de 640 W') !== false && strpos($a['reason'], '15 % de pertes') !== false);
check('D2b coupure notée pour le redémarrage', isset($r['mem']['draw_cut'][1]));
$r = energyManagerEngine::decide(base(array('batt' => -640, 'equips' => array($radOn), 'mem' => array('draw_since' => 1000000 - 30))));
check('D2c décharge depuis 30 s : pas encore', find_action($r, 'equip', array('cmd' => 'off')) === null);
$r = energyManagerEngine::decide(base(array('batt' => -640, 'equips' => array($radOn))));
check('D2d début de décharge mémorisé', $r['mem']['draw_since'] === 1000000);
$r = energyManagerEngine::decide(base(array('batt' => -200, 'equips' => array($radOn), 'mem' => array('draw_since' => 1000000 - 300))));
check('D3 décharge 200 W (bruit) : rien, minuterie remise à zéro', find_action($r, 'equip', array('cmd' => 'off')) === null && $r['mem']['draw_since'] === 0);
$sunD = array_fill(0, 24, 0.0); for ($h = 9; $h <= 18; $h++) { $sunD[$h] = 4.0; }
$r = energyManagerEngine::decide(base(array('soc' => 90, 'batt' => -640, 'forecast_kwh' => 30, 'forecast_low_kwh' => 30, 'forecast_hourly' => $sunD,
	'equips' => array($radOn), 'mem' => array('draw_since' => 1000000 - 61))));
check('D4 prêt accordé : le radiateur reste', find_action($r, 'equip', array('cmd' => 'off')) === null && strpos($r['info']['loan'], 'prêt accordé') !== false);
$teslaOn = array('id' => 90, 'type' => 'tesla', 'name' => 'Tesla', 'mode' => 'auto', 'active' => true, 'power_real' => 0, 'power_theo' => 7000, 'priority' => 1);
$r = energyManagerEngine::decide(base(array('soc' => 90, 'batt' => -640, 'forecast_kwh' => 30, 'forecast_low_kwh' => 30, 'forecast_hourly' => $sunD,
	'equips' => array($teslaOn, $radOn), 'mem' => array('draw_since' => 1000000 - 61))));
check('D5 Tesla active : pas de prêt, coupé', find_action($r, 'equip', array('id' => 1, 'cmd' => 'off')) !== null);
$r = energyManagerEngine::decide(base(array('batt' => null, 'equips' => array($radOn), 'mem' => array('draw_since' => 1000000 - 300))));
check('D6 batterie non mesurée : aucune coupure sur décharge', find_action($r, 'equip', array('cmd' => 'off')) === null);
$r = energyManagerEngine::decide(base(array('grid' => -1500, 'equips' => array(rad(1)), 'mem' => array('draw_cut' => array(1 => 1000000 - 60)))));
check('D7 coupé il y a 1 min : attend le redémarrage', find_action($r, 'equip', array('cmd' => 'on')) === null && strpos($v($r, 1)['text'], 'redémarrage dans') !== false);
$r = energyManagerEngine::decide(base(array('grid' => -1500, 'equips' => array(rad(1)), 'mem' => array('draw_cut' => array(1 => 1000000 - 200)))));
check('D7b coupé il y a plus de 3 min : redémarre, trace purgée', find_action($r, 'equip', array('id' => 1, 'cmd' => 'on')) !== null && !isset($r['mem']['draw_cut'][1]));
$r = energyManagerEngine::decide(base(array('batt' => -640, 'equips' => array(ecs(array('is_on' => true, 'power_real' => 2300)), $radOn), 'mem' => array('draw_since' => 1000000 - 61))));
check('D8 un seul par cycle, radiateur avant ballon', find_action($r, 'equip', array('id' => 1, 'cmd' => 'off')) !== null && find_action($r, 'equip', array('id' => 50, 'cmd' => 'off')) === null);

// 42. Onduleur : chauffe EDF du ballon, période grise, arbitrage (v0.16)
$ecsCold = ecs(array('water_temp' => 40, 'min_temp' => 52));
$hcS = array('minute' => 15 * 60, 'pv' => 500, 'grid' => 0, 'batt' => 0, 'soc' => 70, 'hc_afternoon' => true, 'hc_afternoon_end' => 16 * 60, 'inv_limit' => 4000);
$r = energyManagerEngine::decide(base(array_merge($hcS, array('equips' => array($ecsCold)))));
$a = find_action($r, 'inv_limit');
check('G1 chauffe EDF du ballon : onduleur à 0 W', $a !== null && $a['value'] == 0 && strpos($a['reason'], 'chauffe EDF') !== false);
check('G1b raison dans la décision', strpos($r['info']['decision'], 'onduleur à 0 W') !== false && $r['info']['inv_why'] !== '');
$r = energyManagerEngine::decide(base(array_merge($hcS, array('cfg' => array('inv_zero_ecs_edf' => 0), 'equips' => array($ecsCold)))));
check('G1c option désactivée : onduleur inchangé', find_action($r, 'inv_limit') === null);
$r = energyManagerEngine::decide(base(array('soc' => 30, 'inv_limit' => 4000, 'cfg' => array('night_reserve' => 50))));
$a = find_action($r, 'inv_limit');
check('G2 période grise : onduleur à 0 W', $a !== null && $a['value'] == 0 && strpos($a['reason'], 'période grise') !== false && $r['mem']['grey'] === 1);
$r = energyManagerEngine::decide(base(array('soc' => 30, 'inv_limit' => 4000, 'cfg' => array('night_reserve' => 50, 'grey_hold' => 0))));
check('G2b option désactivée : rien', find_action($r, 'inv_limit') === null && $r['info']['grey'] === 0);
// tesla_off_since ancien : sinon le délai de 30 s après l'arrêt de la Tesla (règle existante) retient l'onduleur
$gm = array('grey' => 1, 'grey_eval' => 0, 'grey_changed' => 1000000 - 4000, 'tesla_off_since' => 1000000 - 600);
$r = energyManagerEngine::decide(base(array('soc' => 53, 'inv_limit' => 0, 'cfg' => array('night_reserve' => 50), 'mem' => $gm)));
check('G3 53 % < réserve + 5 : la garde continue', find_action($r, 'inv_limit') === null && $r['mem']['grey'] === 1);
$r = energyManagerEngine::decide(base(array('soc' => 56, 'inv_limit' => 0, 'cfg' => array('night_reserve' => 50), 'mem' => $gm)));
$a = find_action($r, 'inv_limit');
check('G4 56 % ≥ réserve + 5 : libérée', $a !== null && $a['value'] == 4000 && $r['mem']['grey'] === 0);
$r = energyManagerEngine::decide(base(array('soc' => 56, 'inv_limit' => 0, 'cfg' => array('night_reserve' => 50), 'mem' => array_merge($gm, array('inv_hold' => 'période grise : ...')))));
check('G4c raison de la libération : fin de la période grise', strpos(find_action($r, 'inv_limit')['reason'], 'fin de la garde de la batterie (période grise)') !== false);
$r = energyManagerEngine::decide(base(array('soc' => 56, 'inv_limit' => 0, 'cfg' => array('night_reserve' => 50), 'mem' => array_merge($gm, array('grey_changed' => 1000000 - 100)))));
check('G4b changement il y a moins d\'une heure : attend', find_action($r, 'inv_limit') === null && $r['mem']['grey'] === 1);
$r = energyManagerEngine::decide(base(array('soc' => 30, 'inv_limit' => 4000, 'cfg' => array('night_reserve' => 50), 'mem' => array('grey' => 0, 'grey_eval' => 1000000 - 100))));
check('G5 évaluée il y a moins de 15 min : pas encore', find_action($r, 'inv_limit') === null);
// v0.19 : garde de la batterie pendant les heures creuses de la nuit (réponse OUI ou règle apprise)
$nm = array('tesla_off_since' => 1000000 - 600, 'grey' => 0, 'grey_eval' => 1000000 - 100);
$r = energyManagerEngine::decide(base(array('minute' => 120, 'pv' => 0, 'soc' => 70, 'inv_limit' => 4000, 'night_hold' => true, 'mem' => $nm)));
$a = find_action($r, 'inv_limit');
check('NH1 garde de la nuit : onduleur à 0 W', $a !== null && $a['value'] == 0 && strpos($a['reason'], 'garde des heures creuses de la nuit') === 0
	&& strpos($r['info']['inv_why'], 'garde des heures creuses de la nuit') === 0);
$r = energyManagerEngine::decide(base(array('minute' => 120, 'pv' => 0, 'soc' => 70, 'inv_limit' => 4000, 'night_hold' => true, 'mem' => array_merge($nm, array('grey' => 1, 'grey_proj' => 40)))));
check('NH2 période grise et garde de la nuit : la période grise est la raison affichée', strpos(find_action($r, 'inv_limit')['reason'], 'période grise') === 0);
$r = energyManagerEngine::decide(base(array('minute' => 420, 'pv' => 0, 'soc' => 60, 'inv_limit' => 0, 'night_hold' => false,
	'mem' => array_merge($nm, array('inv_hold' => 'garde des heures creuses de la nuit : …')))));
$a = find_action($r, 'inv_limit');
check('NH3 fin des heures creuses : onduleur remis au maximum', $a !== null && $a['value'] == 4000 && strpos($a['reason'], 'fin de la garde de la batterie (garde des heures creuses de la nuit)') !== false);
$teslaCh = array('id' => 90, 'type' => 'tesla', 'name' => 'Tesla', 'mode' => 'auto', 'active' => true, 'power_real' => 2000, 'power_theo' => 7000, 'priority' => 1);
$r = energyManagerEngine::decide(base(array('soc' => 30, 'inv_limit' => 4000, 'cfg' => array('night_reserve' => 50), 'equips' => array($teslaCh))));
$a = find_action($r, 'inv_limit');
check('G6 Tesla + période grise : un seul 0 W, raison Tesla', $a !== null && $a['value'] == 0 && strpos($a['reason'], 'Tesla') !== false);
$r = energyManagerEngine::decide(base(array('soc' => 30, 'inv_limit' => 0, 'cfg' => array('night_reserve' => 50),
	'mem' => array('grey' => 1, 'grey_eval' => 1000000 - 100, 'grey_changed' => 1000000 - 100, 'tesla_off_since' => 1000000 - 600))));
check('G6b Tesla arrêtée, période grise : reste à 0 W', find_action($r, 'inv_limit') === null);
// relecture finale : la nuit, la batterie descend normalement sous la réserve (cible du soir) : ce n'est pas une période grise
$r = energyManagerEngine::decide(base(array('minute' => 22 * 60, 'pv' => 0, 'batt' => -500, 'soc' => 40, 'inv_limit' => 4000, 'cfg' => array('night_reserve' => 50),
	'mem' => array('tesla_off_since' => 1000000 - 600))));
check('G7 nuit, SOC sous la réserve : pas d\'entrée en période grise', find_action($r, 'inv_limit') === null && $r['mem']['grey'] === 0);
$r = energyManagerEngine::decide(base(array('minute' => 3 * 60, 'pv' => 0, 'batt' => -500, 'soc' => 25, 'inv_limit' => 4000, 'cfg' => array('night_reserve' => 50),
	'mem' => array('tesla_off_since' => 1000000 - 600))));
check('G7b 3 h du matin : la batterie finit la nuit', find_action($r, 'inv_limit') === null && $r['mem']['grey'] === 0);
$r = energyManagerEngine::decide(base(array('minute' => 7 * 60, 'pv' => 100, 'soc' => 25, 'inv_limit' => 4000, 'cfg' => array('night_reserve' => 50),
	'mem' => array('tesla_off_since' => 1000000 - 600))));
check('G7c matin gris (7 h) : entrée en période grise', ($a = find_action($r, 'inv_limit')) !== null && $a['value'] == 0 && $r['mem']['grey'] === 1);
$r = energyManagerEngine::decide(base(array('minute' => 22 * 60, 'pv' => 0, 'soc' => 30, 'inv_limit' => 0, 'cfg' => array('night_reserve' => 50),
	'mem' => array('grey' => 1, 'grey_changed' => 1000000 - 4000, 'tesla_off_since' => 1000000 - 600))));
check('G7d période grise la nuit : la garde continue', find_action($r, 'inv_limit') === null && $r['mem']['grey'] === 1);

// 43. Équipements actifs et origine de leur énergie (v0.17)
$fl = function ($r) { $o = array(); foreach ($r['info']['flows'] as $f) { $o[$f['id']] = $f['src']; } return $o; };
$r = energyManagerEngine::decide(base(array('grid' => -1100, 'equips' => array(rad(1)))));
check('F1 radiateur allumé ce cycle au soleil', $fl($r) === array(1 => 'soleil'));
$r = energyManagerEngine::decide(base(array('equips' => array(rad(1, array('is_on' => true, 'power_real' => 1000, 'mode' => 'on'))))));
check('F2 forcé ON à la main : absent', $fl($r) === array());
$r = energyManagerEngine::decide(base(array('equips' => array(rad(1, array('is_on' => false))))));
check('F3 vert mais éteint : absent', $fl($r) === array());
$r = energyManagerEngine::decide(base(array_merge($hcS, array('equips' => array($ecsCold)))));
check('F4 chauffe EDF du ballon : edf', $fl($r) === array(50 => 'edf'));
$r = energyManagerEngine::decide(base(array('soc' => 90, 'batt' => -640, 'forecast_kwh' => 30, 'forecast_low_kwh' => 30, 'forecast_hourly' => $sunD,
	'equips' => array($radOn), 'mem' => array('draw_since' => 1000000 - 61))));
check('F5 décharge avec prêt accordé : batterie', $fl($r) === array(1 => 'batterie'));
$r = energyManagerEngine::decide(base(array('equips' => array($teslaCh))));
check('F6 Tesla qui charge en solaire : soleil', $fl($r) === array(90 => 'soleil'));
$r = energyManagerEngine::decide(base(array('stale' => array('grid'), 'equips' => array($radOn))));
check('F7 données périmées : aucun flux', empty($r['info']['flows']));
$r = energyManagerEngine::decide(base(array('season' => 'heat', 'equips' => array(climEq(7, array('mode_read' => 'heat', 'setpoint' => 20))), 'mem' => $m)));
check('F8 clim allumée et régulée par le plugin : soleil', $fl($r) === array(7 => 'soleil'));
$r = energyManagerEngine::decide(base(array('season' => 'heat', 'equips' => array(climEq(7, array('mode_read' => 'off'))))));
check('F8b clim éteinte : absente', $fl($r) === array());

// 25. Plages d'heures creuses (texte du sélecteur)
$slots = energyManagerEngine::parseSlots('01:00-07:00;14:00-16:00');
check('plages : 2 plages lues', count($slots) === 2);
check('plages : 15h = HC', energyManagerEngine::slotAt($slots, 15 * 60) === 'HC');
check('plages : 10h = HP', energyManagerEngine::slotAt($slots, 10 * 60) === 'HP');
check('plages : 3h = HC', energyManagerEngine::slotAt($slots, 3 * 60) === 'HC');
check('plages : 00h30 = HP', energyManagerEngine::slotAt($slots, 30) === 'HP');
$nuit = energyManagerEngine::parseSlots('22:00-06:00');
check('plage à cheval sur minuit : 23h = HC', energyManagerEngine::slotAt($nuit, 23 * 60) === 'HC');
check('plage à cheval sur minuit : 7h = HP', energyManagerEngine::slotAt($nuit, 7 * 60) === 'HP');
check('plages : texte invalide = aucune plage', count(energyManagerEngine::parseSlots('n\'importe quoi')) === 0);
// heure impossible (saisie à la main) : plage ignorée, sinon « 25:99-26:00 » ferait toute la journée en heures creuses
$bad = energyManagerEngine::parseSlots('25:99-26:00;14:00-16:00;10:60-11:00');
check('plages : heure impossible ignorée', count($bad) === 1 && $bad[0][0] === 840 && energyManagerEngine::slotAt($bad, 600) === 'HP');
check('plages : valeur déjà décodée par Jeedom = aucune plage, sans erreur', count(energyManagerEngine::parseSlots(array(array('s' => '01:00')))) === 0);
check('plages : format 22h00 accepté', count(energyManagerEngine::parseSlots('22h00-06h00')) === 1);

// Fraîcheur de la prévision Solcast : récupérée aujourd'hui = valable toute la journée (Solcast limite ses appels), hier ou jamais = ignorée
$noon = strtotime('2026-12-11 17:07:00');
check('Solcast récupéré à 6 h, lu à 17 h : décalage 0 (valable)', energyManagerEngine::solcastShift(strtotime('2026-12-11 06:12:00'), $noon) === 0);
check('Solcast récupéré hier soir, lu à 9 h : décalage 1 (son J+1 est aujourd\'hui)', energyManagerEngine::solcastShift(strtotime('2026-12-11 20:45:04'), strtotime('2026-12-12 09:00:00')) === 1);
check('Solcast récupéré il y a 2 jours : ignoré', energyManagerEngine::solcastShift(strtotime('2026-12-10 20:45:00'), strtotime('2026-12-12 09:00:00')) === null);
check('Solcast sans date de collecte : décalage 0 (comme avant)', energyManagerEngine::solcastShift(null, $noon) === 0);
check('Solcast daté du futur (horloge) : décalage 0', energyManagerEngine::solcastShift($noon + 600, $noon) === 0);

// Limitation Hoymiles = dernier recours : seuil de 300 W injectés, et pas tant qu'une clim peut encore monter
$r = energyManagerEngine::decide(base(array('grid' => -79, 'pv' => 4000, 'equips' => array())));
check('Hoymiles : 79 W injectés, pas de limitation (seuil 300 W)', find_action($r, 'hoymiles') === null);
$r = energyManagerEngine::decide(base(array('grid' => -280, 'pv' => 4000, 'equips' => array())));
check('Hoymiles : 280 W injectés, pas de limitation', find_action($r, 'hoymiles') === null);
$r = energyManagerEngine::decide(base(array('grid' => -350, 'pv' => 4000, 'equips' => array())));
check('Hoymiles : 350 W injectés et rien à démarrer, limitation à 3650 W', ($a = find_action($r, 'hoymiles')) !== null && $a['value'] == 3650);
$mc = array('clim' => array('day' => date('Ymd', 1000000), 'above_since' => 990000, 'below_since' => 0,
	'groups' => array('g' => array('started' => 1, 'stopped' => 0, 'last_step' => 0)),
	'splits' => array(7 => array('origin' => 18, 'ceiling' => 23, 'mode' => 'heat', 'on_by_us' => 1))));
$r = energyManagerEngine::decide(base(array('grid' => -400, 'season' => 'heat', 'equips' => array(climEq(7, array('mode_read' => 'heat', 'setpoint' => 20))), 'mem' => $mc)));
check('Hoymiles : 400 W injectés, clim sous son plafond : la clim monte, Hoymiles attend', find_action($r, 'clim_setpoint', array('id' => 7)) !== null && find_action($r, 'hoymiles') === null);
$r = energyManagerEngine::decide(base(array('grid' => -700, 'season' => 'heat', 'equips' => array(climEq(7, array('mode_read' => 'heat', 'setpoint' => 20))), 'mem' => $mc)));
check('Hoymiles : 700 W (injection critique) : limitation malgré la clim', find_action($r, 'hoymiles') !== null);
$r = energyManagerEngine::decide(base(array('grid' => -400, 'season' => 'heat', 'equips' => array(climEq(7, array('mode_read' => 'heat', 'setpoint' => 23))), 'mem' => $mc)));
check('Hoymiles : 400 W injectés, clim au plafond : limitation', find_action($r, 'hoymiles') !== null);

/* ---------- Plafonds manuels des limites (v0.20) ---------- */
$E = 'energyManagerEngine';
$ok = method_exists($E, 'applyCaps');
check('CAP0 applyCaps existe', $ok);
if ($ok) {
	$cur = array('hoy_limit' => 7600, 'inv_limit' => 4000, 'charge_limit' => 3680);
	$acts = array(array('type' => 'inv_limit', 'value' => 4000, 'reason' => 'r'), array('type' => 'hoymiles', 'value' => 3000, 'reason' => 'h'));
	$r = $E::applyCaps($acts, array('inv' => 1500, 'hoy' => null, 'charge' => null), array('hoy_limit' => 7600, 'inv_limit' => 2000, 'charge_limit' => 3680));
	$inv = null; $hoy = null;
	foreach ($r as $a) { if ($a['type'] === 'inv_limit') { $inv = $a; } if ($a['type'] === 'hoymiles') { $hoy = $a; } }
	check('CAP1 ordre ramené au plafond, autre limite intacte', $inv !== null && $inv['value'] == 1500 && $hoy !== null && $hoy['value'] == 3000);
	$r = $E::applyCaps(array(array('type' => 'inv_limit', 'value' => 4000, 'reason' => 'r')), array('inv' => 1500), array('inv_limit' => 1500));
	check('CAP2 déjà au plafond : aucun ordre répété', count($r) === 0);
	$r = $E::applyCaps(array(), array('charge' => 0), $cur);
	check('CAP3 au-dessus du plafond sans ordre : ordre au plafond (0 W permis)', count($r) === 1 && $r[0]['type'] === 'charge_limit' && $r[0]['value'] == 0);
	$r = $E::applyCaps(array(array('type' => 'inv_limit', 'value' => 0, 'reason' => 'ballon')), array('inv' => 1500), array('inv_limit' => 4000));
	check('CAP4 ordre sous le plafond : inchangé', count($r) === 1 && $r[0]['value'] == 0 && $r[0]['reason'] === 'ballon');
	$r = $E::applyCaps($acts, array(), $cur);
	check('CAP5 sans plafond : ordres inchangés', $r === $acts);
	$d = $E::decide(array('now' => mktime(12, 0, 0, 6, 15, 2026), 'minute' => 720, 'grid' => 0, 'pv' => 0, 'soc' => 50, 'batt' => 0, 'house' => 300, 'stale' => array(),
		'hoy_limit' => 7600, 'inv_limit' => 4000, 'charge_limit' => 3680, 'hc' => false, 'equips' => array(), 'mem' => array(), 'caps' => array('inv' => 1000)));
	$found = false;
	foreach ($d['actions'] as $a) { if ($a['type'] === 'inv_limit' && $a['value'] == 1000) { $found = true; } }
	check('CAP6 decide applique les plafonds de l\'état', $found);
}

// 31. Prêt manuel au ballon (curseur de la case, v0.30.2) : un ORDRE de prêt tant que le ballon chauffe, plus fort que les gardes
$pmR = function ($ecsOver, $over = array()) use ($hcR) { return $hcR(15 * 60, $over, array_merge(array('loan_cap' => 1000), $ecsOver)); };
$r = energyManagerEngine::decide($pmR(array()));
$a = find_action($r, 'inv_limit');
check('PM1 ballon en chauffe EDF (HC), prêt réglé à 1000 W : onduleur limité à 1000 W, raison « prêt manuel »', $a !== null && $a['value'] == 1000 && strpos($a['reason'], 'prêt manuel au ballon') === 0);
check('PM1b la raison de la garde mémorisée est celle du prêt', strpos((string) $r['mem']['inv_hold'], 'prêt manuel au ballon') === 0);
check('PM1c texte de décision : « prêt manuel au ballon : onduleur limité à 1000 W », jamais « onduleur à 0 W : prêt… »', strpos($r['info']['decision'], 'prêt manuel au ballon : onduleur limité à 1000 W') !== false && strpos($r['info']['decision'], 'onduleur à 0 W : prêt') === false);
$r = energyManagerEngine::decide($pmR(array('loan_cap' => 5000)));
$a = find_action($r, 'inv_limit');
check('PM2 plafond au-dessus du maximum de l\'onduleur : borné à inv_max', $a !== null && $a['value'] == 4000);
$r = energyManagerEngine::decide($pmR(array(), array('inv_limit' => 1000)));
check('PM3 onduleur déjà à 1000 W : aucune écriture', find_action($r, 'inv_limit') === null);
$r = energyManagerEngine::decide($pmR(array('loan_cap' => 0)));
check('PM4 curseur à 0 W : pas de prêt, la garde tient (onduleur à 0 W, aucune écriture)', find_action($r, 'inv_limit') === null);
$r = energyManagerEngine::decide($pmR(array('loan_cap' => null)));
check('PM5 sans curseur (le plugin décide) : la garde tient, comme avant', find_action($r, 'inv_limit') === null);
$r = energyManagerEngine::decide($pmR(array('mode' => 'off')));
check('PM6 ballon pas en mode auto : pas de prêt manuel', find_action($r, 'inv_limit', array('value' => 1000)) === null);
// thermostat atteint : le relais est encore allumé mais la puissance est tombée, le ballon est chaud : la batterie reprend son pilotage d'avant
$stop = array('power_real' => 0, 'done_today' => true, 'hot_today' => true, 'water_temp' => 57);
$r = energyManagerEngine::decide($pmR($stop, array('inv_limit' => 1000, 'night_hold' => true)));
$a = find_action($r, 'inv_limit');
check('PM7 thermostat atteint, garde des heures creuses de la nuit : l\'onduleur repasse à 0 W', $a !== null && $a['value'] == 0);
$r = energyManagerEngine::decide($pmR($stop, array('inv_limit' => 1000, 'hc_afternoon' => false, 'minute' => 17 * 60, 'cfg' => array('grey_hold' => 0), 'mem' => array('tesla_off_since' => 1000000 - 86400, 'inv_hold' => 'prêt manuel au ballon : onduleur limité à 1000 W'))));
$a = find_action($r, 'inv_limit');
check('PM8 thermostat atteint, aucune garde : onduleur remis au maximum, « fin de la garde (prêt manuel au ballon) »', $a !== null && $a['value'] == 4000 && strpos($a['reason'], 'fin de la garde de la batterie (prêt manuel au ballon)') === 0);
$r = energyManagerEngine::decide($pmR($stop, array('inv_limit' => 1000, 'hc_afternoon' => false, 'minute' => 17 * 60, 'mem' => array('tesla_off_since' => 1000000 - 86400, 'inv_hold' => 'prêt manuel au ballon : onduleur limité à 1000 W'))));
$a = find_action($r, 'inv_limit');
check('PM8b thermostat atteint, période grise (SOC 45 % < réserve) : l\'onduleur repasse à 0 W, raison « période grise »', $a !== null && $a['value'] == 0 && strpos($a['reason'], 'période grise') === 0);
$r = energyManagerEngine::decide($pmR(array(), array('equips' => array($teslaEnCharge, ecs(array('is_on' => true, 'power_real' => 2300, 'water_temp' => 46, 'loan_cap' => 1000))))));
check('PM9 Tesla en charge : le prêt manuel passe avant sa garde (onduleur à 1000 W ; teslasmartcharge régule seul sur le solaire)', ($a = find_action($r, 'inv_limit', array('value' => 1000))) !== null && strpos($a['reason'], 'prêt manuel au ballon') === 0);
// prévisions : la simulation du soir compte la décharge du prêt
$zero = array_fill(0, 24, 0.0);
$sP = base(array('soc' => 80, 'minute' => 14 * 60, 'forecast_kwh' => 0, 'forecast_low_kwh' => 0, 'forecast_hourly' => $zero, 'cons_hourly' => $zero));
$cfgP = array_merge(energyManagerEngine::DEFAULTS, array());
$ecsOn = ecs(array('is_on' => true, 'power_real' => 2300, 'water_temp' => 30));
$s0 = energyManagerEngine::eveningSim($sP, $cfgP, array($ecsOn), 3680);
$s1 = energyManagerEngine::eveningSim($sP, $cfgP, array(array_merge($ecsOn, array('loan_cap' => 1000))), 3680);
check('PM10 simulation du soir : le prêt de 1000 W fait baisser le SOC prévu', $s1['soc'] < $s0['soc'] - 1);
$s2 = energyManagerEngine::eveningSim($sP, $cfgP, array(array_merge($ecsOn, array('loan_cap' => 1000, 'is_on' => false, 'power_real' => 0))), 3680);
check('PM11 ballon arrêté : le curseur ne retire rien du SOC prévu', abs($s2['soc'] - $s0['soc']) < 0.01);
// plancher du prêt : le plugin l'arrête lui-même au SOC mini (10 %), il n'écrit rien au Victron
$r = energyManagerEngine::decide($pmR(array(), array('soc' => 10, 'inv_limit' => 1000)));
$a = find_action($r, 'inv_limit');
check('PM12 SOC au mini (10 %) : plus de prêt, l\'onduleur reprend sa garde (0 W)', $a !== null && $a['value'] == 0 && strpos($a['reason'], 'prêt manuel') === false);
$r = energyManagerEngine::decide($pmR(array(), array('soc' => 11, 'inv_limit' => 1000)));
check('PM12b SOC 11 % (au-dessus du mini) : le prêt tient, onduleur gardé à 1000 W', find_action($r, 'inv_limit') === null);
// démarrage sur le solaire : le prêt compte dans le surplus nécessaire (surplus 1400 W + prêt 1000 W >= 2300 W), à toute heure, même sans prévision
$stSol = function ($ecsOver, $over = array()) { return base(array_merge(array('minute' => 12 * 60, 'pv' => 1500, 'grid' => -1400, 'batt' => 0, 'soc' => 50, 'hc_afternoon' => false,
	'mem' => array('tesla_off_since' => 1000000 - 86400), 'equips' => array(ecs(array_merge(array('water_temp' => 30), $ecsOver)))), $over)); };
$r = energyManagerEngine::decide($stSol(array()));
check('PM13 sans prêt : surplus 1400 W < 2300 W, le ballon attend', find_action($r, 'equip', array('id' => 50, 'cmd' => 'on')) === null);
$r = energyManagerEngine::decide($stSol(array('loan_cap' => 1000)));
check('PM13b prêt de 1000 W : 1400 + 1000 >= 2300, le ballon démarre', find_action($r, 'equip', array('id' => 50, 'cmd' => 'on')) !== null);
$r = energyManagerEngine::decide($stSol(array('loan_cap' => 800)));
check('PM13c prêt de 800 W : 1400 + 800 < 2300, le ballon attend', find_action($r, 'equip', array('id' => 50, 'cmd' => 'on')) === null);
$r = energyManagerEngine::decide($stSol(array('loan_cap' => 1000), array('soc' => 10)));
check('PM13d SOC au mini : le prêt ne compte pas, le ballon attend', find_action($r, 'equip', array('id' => 50, 'cmd' => 'on')) === null);
$r = energyManagerEngine::decide($stSol(array('loan_cap' => 1000), array('instant' => true)));
check('PM13e mode instantané : le prêt manuel compte aussi', find_action($r, 'equip', array('id' => 50, 'cmd' => 'on')) !== null);
$r = energyManagerEngine::decide($stSol(array('loan_cap' => 1000, 'mode' => 'off')));
check('PM13f ballon pas en mode auto : pas de démarrage', find_action($r, 'equip', array('id' => 50, 'cmd' => 'on')) === null);
// la simulation du soir ne descend pas sous le SOC mini à cause du prêt
$sQ = base(array('soc' => 12, 'minute' => 14 * 60, 'forecast_kwh' => 0, 'forecast_low_kwh' => 0, 'forecast_hourly' => $zero, 'cons_hourly' => $zero));
$s3 = energyManagerEngine::eveningSim($sQ, $cfgP, array(array_merge($ecsOn, array('loan_cap' => 2000))), 3680);
check('PM14 simulation du soir : le prêt s\'arrête au SOC mini (10 %)', $s3['soc'] >= 10 - 0.01 && $s3['soc'] <= 12);
// prêt manuel actif : la décharge mesurée côté batterie dépasse le curseur (pertes du MultiPlus), le ballon n'est PAS coupé pour décharge
$dr = array('batt' => -1196, 'grid' => 0, 'pv' => 1300, 'mem' => array('tesla_off_since' => 1000000 - 86400, 'draw_since' => 1000000 - 900));
$r = energyManagerEngine::decide($stSol(array('loan_cap' => 1000, 'is_on' => true, 'power_real' => 2300), $dr));
check('PM15 prêt manuel de 1000 W, batterie à 1196 W depuis 15 min : le ballon continue (pas de coupure pour décharge)', find_action($r, 'equip', array('id' => 50, 'cmd' => 'off')) === null);
$r = energyManagerEngine::decide($stSol(array('loan_cap' => 0, 'is_on' => true, 'power_real' => 2300), $dr));
check('PM15b curseur à 0 W, même décharge : le ballon est coupé', find_action($r, 'equip', array('id' => 50, 'cmd' => 'off')) !== null);

/* CW : coupures du relais du ballon par autre chose que le plugin (v0.30.3) : 3 en 10 min avec l'eau au minimum = chauffe finie */
$cw = function ($mem, $on, $order, $water, $t) { return energyManagerEngine::ecsCutWatch($mem, $on, $order, $water, 50, $t); };
$t = 2000000;
$ordOn = array('cmd' => 'on', 't' => $t - 120);
$m = $cw(array(), true, $ordOn, 57, $t);
$c = $cw($m['mem'], false, $ordOn, 57, $t + 10);
check('CW1 relais coupé sans ordre du plugin, eau 57 °C : une coupure extérieure comptée, pas encore finie', $c['cut'] && $c['n'] === 1 && !$c['done']);
$c = $cw($cw($c['mem'], true, array('cmd' => 'on', 't' => $t + 20), 57, $t + 20)['mem'], false, array('cmd' => 'on', 't' => $t + 20), 57, $t + 60);
$c = $cw($cw($c['mem'], true, array('cmd' => 'on', 't' => $t + 70), 57, $t + 70)['mem'], false, array('cmd' => 'on', 't' => $t + 70), 57, $t + 110);
check('CW2 trois coupures extérieures en 10 min : chauffe considérée finie', $c['cut'] && $c['n'] === 3 && $c['done']);
$c = $cw($m['mem'], false, array('cmd' => 'off', 't' => $t + 5), 57, $t + 10);
check('CW3 le plugin a lui-même coupé il y a 5 s : pas une coupure extérieure', !$c['cut'] && $c['n'] === 0);
$c = $cw($m['mem'], false, $ordOn, 45, $t + 10);
check('CW4 eau à 45 °C sous le minimum (50 °C) : pas comptée', !$c['cut'] && !$c['done']);
$c = $cw($m['mem'], false, $ordOn, null, $t + 10);
check('CW5 température de l\'eau inconnue : pas comptée', !$c['cut']);
$c = array('mem' => array('on' => true, 'cuts' => array($t - 700, $t - 300)));
$c = $cw($c['mem'], false, $ordOn, 57, $t + 10);
check('CW6 trois coupures étalées sur plus de 10 min : pas finie (deux seulement dans la fenêtre)', $c['cut'] && $c['n'] === 2 && !$c['done']);
$c = $cw(array(), false, $ordOn, 57, $t);
check('CW7 premier passage, relais déjà éteint : rien compté (état d\'avant inconnu)', !$c['cut'] && $c['mem']['on'] === false);

// période grise la nuit (v0.30.3) : le SOC prévu affiché reste celui du jour, jamais négatif ; la décision ne change pas
$gn = function ($minute, $mem) { return energyManagerEngine::decide(base(array('minute' => $minute, 'pv' => 0, 'soc' => 40, 'inv_limit' => 0, 'forecast_kwh' => 0, 'forecast_low_kwh' => 0,
	'forecast_hourly' => array_fill(0, 24, 0.0), 'cons_hourly' => array_fill(0, 24, 3.0), 'cfg' => array('night_reserve' => 80),
	'mem' => array_merge(array('grey' => 1, 'grey_eval' => 0, 'grey_changed' => 1000000 - 4000, 'tesla_off_since' => 1000000 - 600), $mem)))); };
$r = $gn(30, array('grey_proj' => 31));
check('GN1 0 h 30 : le SOC prévu affiché reste celui du jour (31 %), la garde tient', $r['mem']['grey_proj'] == 31 && $r['mem']['grey'] === 1 && strpos($r['info']['decision'], 'SOC prévu 31 %') !== false);
$r = $gn(30, array());
check('GN2 la nuit sans valeur du jour : jamais un SOC prévu négatif', is_numeric($r['mem']['grey_proj']) && $r['mem']['grey_proj'] >= 0 && $r['mem']['grey'] === 1);
$r = $gn(12 * 60, array('grey_proj' => 31));
check('GN3 en journée : le SOC prévu est recalculé', $r['mem']['grey_proj'] != 31);

// prêt manuel de 1000 W donné, soleil insuffisant pour le reste : soutirage EDF durable hors heure creuse => le ballon est coupé
$im = array('batt' => -1000, 'grid' => 700, 'pv' => 600, 'mem' => array('tesla_off_since' => 1000000 - 86400, 'imp_since' => 1000000 - 120, 'draw_since' => 1000000 - 900));
$r = energyManagerEngine::decide($stSol(array('loan_cap' => 1000, 'is_on' => true, 'power_real' => 2300), $im));
$a = find_action($r, 'equip', array('id' => 50, 'cmd' => 'off'));
check('PM16 prêt de 1000 W + soleil 600 W, achat EDF 700 W durable hors heure creuse : ballon coupé (soutirage EDF)', $a !== null && strpos($a['reason'], 'soutirage EDF') === 0);
$r = energyManagerEngine::decide($stSol(array('loan_cap' => 1000, 'is_on' => true, 'power_real' => 2300), array_merge($im, array('mem' => array('tesla_off_since' => 1000000 - 86400, 'imp_since' => 1000000 - 5)))));
check('PM16b achat EDF de 5 s seulement (passage de nuage) : pas encore coupé', find_action($r, 'equip', array('id' => 50, 'cmd' => 'off')) === null);

/* ---------- v0.31.0 : la batterie absorbe avant tout bridage Hoymiles ---------- */
// batterie sous sa cible : on lui laisse le temps de démarrer sa charge (4 min), 2 min si elle charge déjà au maximum
$hb = function ($over, $since = null, $mem = array()) {
	return energyManagerEngine::decide(base(array_merge(array('soc' => 40, 'batt' => 0, 'grid' => -800, 'pv' => 1600, 'cfg' => array('grey_hold' => 0)), $over,
		array('mem' => array_merge(($since === null) ? array() : array('hoy_inj_since' => 1000000 - $since), $mem)))));
};
$r = $hb(array());
check('HB1 SOC 40 %, batterie au repos, 800 W injectés : pas de bridage, le délai démarre', find_action($r, 'hoymiles') === null && $r['mem']['hoy_inj_since'] === 1000000);
$r = $hb(array(), 200);
check('HB2 même situation depuis 200 s : on attend encore la batterie', find_action($r, 'hoymiles') === null);
$r = $hb(array(), 240);
check('HB3 rien pris par la batterie en 4 min : limitation à 800 W, avec la raison', ($a = find_action($r, 'hoymiles')) !== null && $a['value'] == 800 && strpos($a['reason'], 'la batterie ne prend pas') !== false);
$r = $hb(array('batt' => 3600, 'pv' => 5200), 119);
check('HB4 charge au maximum depuis moins de 2 min : pas de bridage', find_action($r, 'hoymiles') === null);
$r = $hb(array('batt' => 3600, 'pv' => 5200), 120);
check('HB5 charge au maximum et injection depuis 2 min : limitation', ($a = find_action($r, 'hoymiles')) !== null && $a['value'] == 4400 && strpos($a['reason'], 'charge déjà au maximum') !== false);
$r = $hb(array('soc' => 99));
check('HB6 SOC 99 % (cible 100) : la batterie prend encore, pas de bridage', find_action($r, 'hoymiles') === null);
$r = $hb(array('soc' => 100));
check('HB7 batterie pleine : limitation immédiate', ($a = find_action($r, 'hoymiles')) !== null && $a['value'] == 800 && strpos($a['reason'], 'batterie pleine') !== false);
$r = $hb(array('grid' => -2700, 'pv' => 3500));
check('HB8 injection proche du maximum légal : limitation immédiate, batterie vide ou non', ($a = find_action($r, 'hoymiles')) !== null && $a['value'] == 800);
$r = $hb(array('grid' => -100), 200);
check('HB9 injection retombée sous la tolérance : le délai repart de zéro', $r['mem']['hoy_inj_since'] === 0);
$r = $hb(array('batt' => null));
check('HB10 batterie non mesurée : on ne compte pas sur elle, limitation', find_action($r, 'hoymiles') !== null);
$r = $hb(array('cfg' => array('grey_hold' => 0, 'inj_critical' => 200)), 60, array('inj_since' => 1000000 - 60));
check('HB11 pendant l\'attente de la batterie : pas d\'alerte d\'injection critique', count(array_filter($r['alerts'], function ($x) { return $x['key'] === 'injection'; })) === 0);
$inj = function ($r) { return count(array_filter($r['alerts'], function ($x) { return $x['key'] === 'injection'; })); };
$cAl = array('cfg' => array('grey_hold' => 0, 'inj_critical' => 200), 'grid' => -250, 'pv' => 700);
$r = $hb($cAl, null, array('inj_since' => 1000000 - 60));
check('HB11b injection de 250 W (sous la tolérance), la batterie démarre sa charge : pas d\'alerte non plus', $inj($r) === 0);
$r = $hb($cAl, null, array('inj_since' => 1000000 - 300));
check('HB11c la même depuis 5 min : alerte', $inj($r) === 1);
$r = $hb(array_merge($cAl, array('soc' => 100)), null, array('inj_since' => 1000000 - 60));
check('HB11d batterie pleine : alerte sans attendre', $inj($r) === 1);
// batterie qui n'a rien pris : pas de libération toutes les 30 s (sinon va-et-vient)
$r = $hb(array('grid' => 0, 'pv' => 800, 'hoy_limit' => 800), null, array('last_hoy_write' => 1000000 - 60, 'hoy_batt_dead' => 1000000 - 60));
check('HB12 la batterie n\'a rien pris il y a 1 min : la limite n\'est pas relâchée pour elle', find_action($r, 'hoymiles') === null);
$r = $hb(array('grid' => 0, 'pv' => 800, 'hoy_limit' => 800), null, array('last_hoy_write' => 1000000 - 1900, 'hoy_batt_dead' => 1000000 - 1800));
check('HB13 30 min plus tard : nouvel essai', ($a = find_action($r, 'hoymiles')) !== null && $a['value'] > 800);
$r = $hb(array('grid' => 0, 'pv' => 1600, 'batt' => 800, 'hoy_limit' => 1600), null, array('last_hoy_write' => 1000000 - 60, 'hoy_batt_dead' => 1000000 - 60));
check('HB14 la batterie charge de nouveau : libération sans attendre', find_action($r, 'hoymiles') !== null && $r['mem']['hoy_batt_dead'] === 0);

/* ---------- v0.31.1 : surplus confirmé sur 3 relevés (la batterie et le solaire ne sont pas relevés au même instant) ---------- */
$ph = function ($a, $b) { return array('pot_hist' => array(array('t' => 1000000 - 20, 'w' => $a), array('t' => 1000000 - 10, 'w' => $b))); };
$sun = array('soc' => 60, 'pv' => 3300, 'grid' => 20, 'batt' => 2500, 'equips' => array(ecs()));
$on = function ($r) { return find_action($r, 'equip', array('id' => 50, 'cmd' => 'on')) !== null; };
$r = energyManagerEngine::decide(base(array_merge($sun, array('mem' => $ph(2450, 2400)))));
check('DS1 surplus au-dessus du besoin sur 3 relevés : le ballon démarre', $on($r));
$r = energyManagerEngine::decide(base(array_merge($sun, array('mem' => $ph(2450, 1100)))));
check('DS2 pic d\'un seul relevé : on attend, avec la raison', !$on($r) && strpos($r['info']['equips'][50]['text'], 'à confirmer') !== false && strpos($r['info']['equips'][50]['text'], '1100 W') !== false);
check('DS3 l\'historique garde les deux derniers relevés', count($r['mem']['pot_hist']) === 2 && $r['mem']['pot_hist'][1] == array('t' => 1000000, 'w' => 2500));
$r = energyManagerEngine::decide(base(array_merge($sun, array('pv' => 1300, 'mem' => $ph(2450, 2400)))));
check('DS4 mesure solaire en retard (maison négative) : le démarrage n\'est pas bloqué', $on($r) && $r['info']['desync'] === 1);
$r = energyManagerEngine::decide(base(array_merge($sun, array('mem' => array('pot_hist' => array(array('t' => 1000000 - 300, 'w' => 0)))))));
check('DS5 relevés trop vieux (démon arrêté) : ignorés', $on($r));
$r = energyManagerEngine::decide(base(array('soc' => 60, 'pv' => 1300, 'grid' => 20, 'batt' => 2500, 'minute' => 17 * 60, 'equips' => array(ecs(array('is_on' => true, 'power_real' => 2300, 'done_today' => true))))));
check('DS6 les arrêts restent immédiats', find_action($r, 'equip', array('id' => 50, 'cmd' => 'off')) !== null);
$r = energyManagerEngine::decide(base(array('soc' => 100, 'pv' => 1000, 'grid' => -1500, 'batt' => 0, 'mem' => array('house_ref' => array('t' => 1000000 - 60, 'w' => 500)))));
check('DS7 bridage batterie pleine, solaire en retard : production estimée (maison 500 + injection 1500 = 2000), limite à 500 W et pas 0', ($a = find_action($r, 'hoymiles')) !== null && $a['value'] == 500);
$r = energyManagerEngine::decide(base(array('soc' => 60, 'pv' => 2000, 'grid' => 100, 'batt' => 1500)));
check('DS8 mesures cohérentes : la maison sert de référence', $r['mem']['house_ref'] == array('t' => 1000000, 'w' => 600));

/* ---------- v0.31.0 : période grise avec plancher ---------- */
$gf = function ($soc, $over = array(), $mem = array()) {
	return energyManagerEngine::decide(base(array_merge(array('pv' => 0, 'batt' => 0, 'soc' => $soc, 'inv_limit' => 0, 'hc' => false), $over,
		array('cfg' => array_merge(array('night_reserve' => 80, 'grey_floor' => 35), isset($over['cfg']) ? $over['cfg'] : array()),
			'mem' => array_merge(array('grey' => 1, 'grey_eval' => 1000000 - 100, 'grey_changed' => 1000000 - 100, 'tesla_off_since' => 1000000 - 600), $mem)))));
};
$r = $gf(47);
check('GF1 période grise, SOC 47 % > plancher 35 %, heures pleines : la batterie sert la maison', ($a = find_action($r, 'inv_limit')) !== null && $a['value'] == 4000 && $r['mem']['grey'] === 1);
$r = $gf(47, array('hc' => true));
check('GF2 heures creuses : elle garde sa charge pour les heures pleines', find_action($r, 'inv_limit') === null && strpos($r['info']['inv_why'], 'période grise') === 0);
$r = $gf(35, array('inv_limit' => 4000));
check('GF3 au plancher : onduleur à 0 W', ($a = find_action($r, 'inv_limit')) !== null && $a['value'] == 0 && strpos($a['reason'], 'plancher de 35 %') !== false);
$r = $gf(38, array(), array('grey_low' => 1));
check('GF4 38 % après être descendue au plancher : on attend 40 %', find_action($r, 'inv_limit') === null);
$r = $gf(40, array(), array('grey_low' => 1));
check('GF5 40 % : libérée', ($a = find_action($r, 'inv_limit')) !== null && $a['value'] == 4000);
$r = $gf(47, array('cfg' => array('grey_floor' => 100)));
check('GF6 plancher à 100 % : la garde reste totale', find_action($r, 'inv_limit') === null);
$r = $gf(30, array('inv_limit' => 4000, 'vacation' => true));
check('GF7 vacances sous le plancher : la batterie est gardée', ($a = find_action($r, 'inv_limit')) !== null && $a['value'] == 0 && strpos($a['reason'], 'vacances') === 0);
$r = $gf(60, array('inv_limit' => 4000, 'vacation' => true));
check('GF8 vacances au-dessus du plancher : elle sert la maison', find_action($r, 'inv_limit') === null);
$r = $gf(30, array('inv_limit' => 4000, 'vacation' => true, 'cfg' => array('grey_hold' => 0)));
check('GF9 option décochée : pas de garde en vacances', find_action($r, 'inv_limit') === null);
$r = $gf(30, array('inv_limit' => 4000, 'vacation' => true, 'cfg' => array('grey_floor' => 100)));
check('GF10 plancher à 100 % : sans effet en vacances', find_action($r, 'inv_limit') === null);
$r = $gf(30, array('inv_limit' => 4000, 'instant' => true));
check('GF11 mode instantané hors vacances : pas de garde (inchangé)', find_action($r, 'inv_limit') === null);

/* ---------- v0.31.0 : un ordre est suivi jusqu'à ce que le relais obéisse ---------- */
$ow = function ($mem, $want, $on, $dt, $last = null) { return energyManagerEngine::orderWatch($mem, $want, $on, $last, 1000000 + $dt); };
$w = $ow(array(), 'on', false, 0);
check('OW1 premier ordre : envoyé', $w['send'] === true && $w['events'] === array());
$w2 = $ow($w['mem'], null, true, 10);
check('OW2 relais allumé 10 s plus tard : obéi, délai et nombre d\'essais', count($w2['events']) === 1 && $w2['events'][0] === array('k' => 'obei', 'cmd' => 'on', 's' => 10, 'n' => 1));
$w2 = $ow($w['mem'], 'on', false, 10);
check('OW3 pas encore obéi 10 s plus tard : l\'ordre n\'est pas répété tout de suite', $w2['send'] === false);
$mem = array(); $sent = 0; $dead = array();
for ($t = 0; $t <= 600; $t += 10) {
	$w = $ow($mem, 'off', true, $t);
	$mem = $w['mem'];
	$sent += $w['send'] ? 1 : 0;
	foreach ($w['events'] as $e) { if ($e['k'] === 'ignore') { $dead[] = $e + array('t' => $t); } }
}
check('OW4 relais qui n\'obéit pas pendant 10 min : 6 à 8 envois au lieu de 61 (' . $sent . ')', $sent >= 6 && $sent <= 8);
check('OW5 une seule alerte, au plus tard après 2 min et au moins 3 essais', count($dead) === 1 && $dead[0]['t'] <= 120 && $dead[0]['n'] >= 3 && $dead[0]['s'] >= 60);
$w = $ow($mem, null, false, 610);
check('OW6 il finit par obéir : noté avec le délai réel', $w['events'][0]['k'] === 'obei' && $w['events'][0]['s'] === 610);
$w = $ow($ow(array(), 'on', false, 0)['mem'], 'off', true, 10);
check('OW7 ordre contraire : envoyé aussitôt', $w['send'] === true);
$w = $ow($ow(array(), 'on', false, 0)['mem'], null, false, 130);
check('OW8 ordre abandonné par le moteur depuis 2 min : oublié', !isset($w['mem']['cmd']));
$w = $ow($ow(array(), null, false, 0)['mem'], null, true, 10);
check('OW9 allumé sans ordre du plugin : changement extérieur', count($w['events']) === 1 && $w['events'][0] === array('k' => 'externe', 'cmd' => 'on'));
$w = $ow($ow(array(), null, true, 0)['mem'], null, false, 10, array('cmd' => 'off', 't' => 1000000 - 20));
check('OW10 éteint 30 s après un ordre d\'arrêt du plugin (voyant mis au rouge) : pas un changement extérieur', $w['events'] === array());

/* ---------- v0.31.1 : valeur choisie à la main sur l'onduleur, plus forte que la garde de la batterie ---------- */
$cap = function ($w) { return array('caps' => array('hoy' => null, 'charge' => null, 'inv' => $w)); };
$inv = function ($r) { $a = find_action($r, 'inv_limit'); return ($a === null) ? null : $a['value']; };
$r = $gf(28, array_merge($cap(200), array('inv_limit' => 0, 'vacation' => true)));
check('MI1 vacances sous le plancher, 200 W choisis : 200 W envoyés, avec la raison', $inv($r) == 200 && strpos(find_action($r, 'inv_limit')['reason'], 'réglage manuel') === 0);
$r = $gf(28, array_merge($cap(200), array('inv_limit' => 200, 'vacation' => true)));
check('MI2 déjà à 200 W : aucun ordre (plus de retour à 0 W)', $inv($r) === null && $r['info']['inv_why'] === '');
$r = $gf(28, array_merge($cap(200), array('inv_limit' => 0)));
check('MI3 période grise : pareil', $inv($r) == 200);
$r = $gf(10, array_merge($cap(200), array('inv_limit' => 200, 'vacation' => true)));
check('MI4 SOC mini atteint : garde à 0 W', $inv($r) == 0);
$r = $gf(12, array_merge($cap(200), array('inv_limit' => 0, 'vacation' => true)), array('man_low' => 1));
check('MI5 juste au-dessus du SOC mini : on attend 5 points avant de resservir', $inv($r) === null);
$r = $gf(15, array_merge($cap(200), array('inv_limit' => 0, 'vacation' => true)), array('man_low' => 1));
check('MI6 5 points regagnés : 200 W', $inv($r) == 200);
$r = $gf(28, array_merge($cap(0), array('inv_limit' => 0, 'vacation' => true)));
check('MI7 0 W choisi : 0 W', $inv($r) === null);
$r = $gf(28, array_merge($cap(null), array('inv_limit' => 200, 'vacation' => true)));
check('MI8 voyant vert : la garde s\'applique', $inv($r) == 0);
$r = $gf(28, array_merge($cap(200), array('inv_limit' => 200, 'equips' => array(array('id' => 9, 'type' => 'tesla', 'name' => 'Voiture', 'mode' => 'auto', 'is_on' => true, 'power_real' => 3000, 'power_theo' => 7200, 'priority' => 1, 'active' => true, 'tesla_mode' => 'Rapide', 'plugged' => true, 'margin' => 0)))));
check('MI9 Tesla en charge : 0 W, comme avant', $inv($r) == 0);

/* ---------- v0.31.1 : pas d'alerte d'heure limite du ballon en vacances ---------- */
$dl = function ($vac) { return count(array_filter(energyManagerEngine::decide(base(array('minute' => 16 * 60 + 1, 'pv' => 0, 'batt' => 0, 'soc' => 30, 'vacation' => $vac, 'equips' => array(ecs()))))['alerts'],
	function ($x) { return strpos($x['key'], 'ecs_deadline') === 0; })); };
check('VD1 en vacances : silence', $dl(true) === 0);
check('VD2 hors vacances : alerte', $dl(false) === 1);


echo PHP_EOL . ($fail === 0 ? 'Tous les tests passent.' : $fail . ' test(s) en échec.') . PHP_EOL;
exit($fail === 0 ? 0 : 1);
