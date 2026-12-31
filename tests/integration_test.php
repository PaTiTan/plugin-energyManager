<?php
/**
 * Tests d'intégration de la classe Jeedom du plugin (energyManager.class.php) avec une imitation de Jeedom (tests/mock/core.inc.php).
 * Lancer :  php tests/integration_test.php
 *
 * Le plugin charge Jeedom par un chemin relatif (../../../../core/php/core.inc.php) : on recopie ses classes dans un dossier
 * temporaire organisé comme Jeedom (core/php, plugins/energyManager/core/class), supprimé à la fin.
 */
date_default_timezone_set('Europe/Paris');
error_reporting(E_ALL);
$fail = 0;
function check($name, $cond) {
	global $fail;
	echo ($cond ? '[ OK ] ' : '[FAIL] ') . $name . PHP_EOL;
	if (!$cond) {
		$fail++;
	}
}
// avertissements et notices PHP comptés comme des échecs : le démon tourne en continu, un « Undefined index » répété remplit le journal
set_error_handler(function ($no, $str, $file, $line) {
	global $fail;
	echo '[FAIL] PHP ' . $no . ' : ' . $str . ' (' . basename($file) . ':' . $line . ')' . PHP_EOL;
	$fail++;
	return true;
});

$root = sys_get_temp_dir() . '/energyManager_it_' . getmypid();
$cls = $root . '/plugins/energyManager/core/class';
@mkdir($root . '/core/php', 0777, true);
@mkdir($cls, 0777, true);
copy(__DIR__ . '/mock/core.inc.php', $root . '/core/php/core.inc.php');
foreach (glob(__DIR__ . '/../core/class/*.php') as $f) {
	copy($f, $cls . '/' . basename($f));
}
@mkdir($root . '/plugins/energyManager/plugin_info', 0777, true);
copy(__DIR__ . '/../plugin_info/info.json', $root . '/plugins/energyManager/plugin_info/info.json'); // version lue par l'instantané du journal
register_shutdown_function(function () use ($root) {
	$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
	foreach ($it as $f) {
		$f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
	}
	rmdir($root);
});
require $cls . '/energyManager.class.php';
// chargement à la demande : les classes d'aide ne sont lues que lorsqu'on s'en sert (requêtes web plus légères)
$lazy = array_filter(array('energyManagerEngine', 'energyManagerPreview', 'energyManagerHabits', 'energyManagerPlan', 'energyManagerDialog',
	'energyManagerSolar', 'energyManagerVacation', 'energyManagerBilan', 'energyManagerDayCmp', 'energyManagerClim'), function ($c) {
	return class_exists($c, false);
});
$lazyFail = count($lazy);

$R = new ReflectionClass('energyManager');
/** Méthode de la classe du plugin, ou de son cycle (energyManagerCycle) quand elle y est. */
function rm($_m) {
	global $R;
	return $R->hasMethod($_m) ? $R->getMethod($_m) : (new ReflectionClass('energyManagerCycle'))->getMethod($_m);
}
function call($_m, ...$_a) {
	$f = rm($_m);
	$f->setAccessible(true);
	return $f->invoke(null, ...$_a);
}

/** Installation type : gestionnaire, mesures fraîches, limites pilotables avec retour, mode réel. */
function setup(array $_cfg = array()) {
	journalWipe();
	cron::$all = array();
	if (class_exists('energyManagerCycle', false) && property_exists('energyManagerCycle', '_lastGood')) { // nouvelle installation : aucune mesure d'avant
		$lg = new ReflectionProperty('energyManagerCycle', '_lastGood');
		$lg->setAccessible(true);
		$lg->setValue(null, array());
	}
	cache::$d = array();
	config::$d = array();
	log::$lines = array();
	message::$lines = array();
	eqLogic::$all = array();
	eqLogic::$saveFails = array();
	cmd::$map = array();
	history::$series = array();
	DB::$fail = false;
	$m = array(
		'main' => eqLogic::add(new energyManager(), 'Gestionnaire', array('eqType' => 'manager')),
		'grid' => cmd::make('Réseau', 0), 'pv' => cmd::make('Production', 2000), 'soc' => cmd::make('SOC', 60),
		'batt' => cmd::make('Batterie', 500), 'house' => cmd::make('Maison', 800),
		'hoy' => cmd::make('Limite Hoymiles', null, 'action'), 'hoy_fb' => cmd::make('Retour Hoymiles', 7600),
		'inv' => cmd::make('Limite onduleur', null, 'action'), 'inv_fb' => cmd::make('Retour onduleur', 4000),
		'charge' => cmd::make('Limite charge', null, 'action'), 'charge_fb' => cmd::make('Retour charge', 70),
	);
	config::$d = array_merge(array(
		'simulation' => 0, 'pilot_active' => 1,
		'cmd_grid' => cmd::human('Réseau'), 'cmd_pv' => cmd::human('Production'), 'cmd_soc' => cmd::human('SOC'),
		'cmd_batt' => cmd::human('Batterie'), 'cmd_house' => cmd::human('Maison'),
		'cmd_hoy_limit' => cmd::human('Limite Hoymiles'), 'cmd_hoy_limit_fb' => cmd::human('Retour Hoymiles'),
		'cmd_inv_limit' => cmd::human('Limite onduleur'), 'cmd_inv_limit_fb' => cmd::human('Retour onduleur'),
		'cmd_charge_limit' => cmd::human('Limite charge'), 'cmd_charge_limit_fb' => cmd::human('Retour charge'),
		'charge_unit' => 'A', 'charge_volt' => 52.6, 'hc_slots' => '01:00-07:00;14:00-16:00',
	), $_cfg);
	return $m;
}
function errors() {
	return array_values(array_filter(log::$lines, function ($l) {
		return strpos($l, '[error]') === 0;
	}));
}

check('LZ1 au chargement du plugin, aucune classe d\'aide lue d\'avance (' . $lazyFail . ' lue(s))', $lazyFail === 0);
check('LZ1b à l\'usage, une classe d\'aide se charge seule', class_exists('energyManagerDayCmp') && energyManagerDayCmp::TOL === 1.0);

// le code du cycle (démon) n'est pas lu par une requête web : affichage du widget, clics sur ses commandes
$m = setup(array('battery_threshold' => 80, 'night_reserve' => 50));
$m['main']->toHtml('dashboard');
foreach (array(array('sim_on', array()), array('prio_tesla', array()), array('threshold_set', array('slider' => 70)), array('reserve_set', array('slider' => 40)),
	array('vacation_set', array('message' => '')), array('dialog_read', array()), array('charge_low', array())) as $ex) {
	$c = new energyManagerCmd();
	$c->setLogicalId($ex[0]);
	$c->setType('action');
	$c->setEqLogic($m['main']);
	$c->execute($ex[1]);
}
$mainLines = count(file(__DIR__ . '/../core/class/energyManager.class.php'));
check('LZ3 le code du démon est à part (energyManagerCycle) : la classe lue par les requêtes web est allégée (' . $mainLines . ' lignes)',
	is_file(__DIR__ . '/../core/class/energyManagerCycle.class.php') && $mainLines < 2500);
check('LZ2 widget affiché et commandes cliquées : le code du cycle n\'est pas chargé', !class_exists('energyManagerCycle', false));

/* ---------- 0. Un cycle complet sans erreur ---------- */
$m = setup();
$r = energyManager::runCycle(false);
check('I0 cycle complet : décision rendue', is_array($r) && isset($r['info']['decision']) && $r['info']['decision'] !== '');
check('I0 cycle complet : aucune erreur au journal', count(errors()) === 0);
foreach (errors() as $l) {
	echo '       ', $l, PHP_EOL;
}

/* ---------- 0b. Un cycle ne relit la liste des équipements qu'une fois (une requête en base, pas une par étape) ---------- */
$m = setup();
energyManager::runCycle(false);
eqLogic::$byTypeCalls = 0;
energyManager::runCycle(false);
check('I0b cycle : liste des équipements lue au plus 2 fois (' . eqLogic::$byTypeCalls . ' lecture(s))', eqLogic::$byTypeCalls <= 2);
$n1 = eqLogic::$byTypeCalls;
eqLogic::$byTypeCalls = 0;
energyManager::mainEq();
energyManager::mainEq();
check('I0b hors cycle : chaque appel relit la base (rien de périmé entre deux cycles)', eqLogic::$byTypeCalls === 2);

/* ---------- 0c. Une commande n'est résolue qu'une fois par cycle (une requête en base chacune) ---------- */
$m = setup();
$x0 = fullInstall($m);
energyManager::runCycle(false);
cmd::$byStringLog = array();
energyManager::runCycle(false);
$dup = count(cmd::$byStringLog) - count(array_unique(cmd::$byStringLog));
check('RC1 cycle : aucune commande résolue deux fois (' . count(cmd::$byStringLog) . ' résolutions, ' . $dup . ' en double)', $dup === 0);
cmd::$byStringLog = array();
energyManager::resolveCmd(cmd::human('Réseau'));
energyManager::resolveCmd(cmd::human('Réseau'));
check('RC1b hors cycle : chaque résolution relit la base (rien de périmé)', count(cmd::$byStringLog) === 2);

/* ---------- 0e. Widget : identifiants des commandes sources (valeurs en direct) ---------- */
$m = setup();
$GLOBALS['TEST_TEMPLATE'] = 'pv=#pv_src_id# grid=#grid_src_id# batt=#batt_src_id# soc=#soc_src_id# house=#house_src_id#';
$h = $m['main']->toHtml('dashboard');
unset($GLOBALS['TEST_TEMPLATE']);
check('WS1 widget : identifiants des commandes sources transmis (production, réseau, batterie, SOC, maison)',
	$h === 'pv=' . $m['pv']->getId() . ' grid=' . $m['grid']->getId() . ' batt=' . $m['batt']->getId() . ' soc=' . $m['soc']->getId() . ' house=' . $m['house']->getId());
$m = setup(array('cmd_pv' => '', 'cmd_soc' => '#[Inconnu][Inconnu][Inconnu]#'));
$GLOBALS['TEST_TEMPLATE'] = 'pv=#pv_src_id# soc=#soc_src_id#';
$h = $m['main']->toHtml('dashboard');
unset($GLOBALS['TEST_TEMPLATE']);
check('WS2 source non configurée ou introuvable : identifiant 0, pas d\'erreur', $h === 'pv=0 soc=0' && count(errors()) === 0);

/* ---------- 0d. Commandes d'un équipement lues en une requête, pas une par commande ---------- */
$m = setup();
$e = eqLogic::add(new energyManager(), 'Lot', array('eqType' => 'simple'));
foreach (array('a' => 'info', 'b' => 'info', 'c' => 'action') as $lid => $ty) {
	$c = cmd::make('Lot ' . $lid, 1, $ty);
	$c->setLogicalId($lid);
	$c->setEqLogic($e);
}
eqLogic::$cmdLookups = 0;
cmd::$byEqLogicIdCalls = 0;
$ga = $e->getCmd(null, 'a');
$gb = $e->getCmd('info', 'b');
$gc2 = $e->getCmd('action', 'c');
check('CL1 trois commandes cherchées : une seule lecture de toutes les commandes (' . cmd::$byEqLogicIdCalls . ' lot(s), ' . eqLogic::$cmdLookups . ' recherche(s) une à une)',
	cmd::$byEqLogicIdCalls === 1 && eqLogic::$cmdLookups === 0);
$gc = $e->getCmd('info', 'c'); // existe, mais en action : cherchée normalement, rien
check('CL2 bonnes commandes rendues, le type est respecté', is_object($ga) && $ga->getLogicalId() === 'a' && is_object($gb) && $gb->getLogicalId() === 'b'
	&& !is_object($gc) && is_object($gc2) && $gc2->getType() === 'action');
$d = cmd::make('Lot d', 2);
$d->setLogicalId('d');
$d->setEqLogic($e);
$gd = $e->getCmd(null, 'd');
check('CL3 commande créée après la lecture du lot : quand même trouvée', is_object($gd) && $gd->getLogicalId() === 'd');
check('CL4 commande absente : rien, pas d\'erreur', $e->getCmd(null, 'inconnue') === null);

/* ---------- 1. Configuration mal saisie : valeur par défaut, jamais 0 ---------- */
$m = setup(array('hoy_max' => 'abc', 'inv_max' => '4 000', 'charge_max' => 'x', 'batt_kwh' => 'seize', 'talon' => '4OO'));
$c = energyManager::engineConfig();
check('I1 maximums illisibles : valeurs par défaut', $c['hoy_max'] == 7600 && $c['inv_max'] == 4000 && $c['charge_max'] == 3680 && $c['batt_kwh'] == 16 && $c['talon'] == 400);
$r = energyManager::runCycle(false);
check('I1 maximum Hoymiles illisible : le cycle pilote (pas de « donnée incohérente »)', strpos($r['info']['decision'], 'Sécurité') === false);

/* ---------- 2. Remise des limites : retour de la charge en A comparé en W ---------- */
$m = setup();
$m['inv_fb']->value = 0; // onduleur gardé à 0 W
energyManager::restoreLimits('test');
check('I2 charge déjà au maximum (70 A ≈ 3680 W) : aucun ordre', count($m['charge']->calls) === 0);
check('I2 onduleur à 0 W : remis à 4000 W', count($m['inv']->calls) === 1 && $m['inv']->calls[0]['slider'] == 4000);
check('I2 Hoymiles au maximum : aucun ordre', count($m['hoy']->calls) === 0);

/* ---------- 3. Envoi d'une limite : borné à [0 ; maximum] ---------- */
$m = setup();
call('applyAction', array('type' => 'charge_limit', 'value' => 99999, 'reason' => 't'), time());
call('applyAction', array('type' => 'hoymiles', 'value' => -300, 'reason' => 't'), time());
check('I3 charge au-delà du maximum : bornée (3680 W = 70 A)', $m['charge']->calls[0]['slider'] == 70);
check('I3 Hoymiles négatif : borné à 0', $m['hoy']->calls[0]['slider'] == 0);

/* ---------- 4. Cycle en erreur répétée : retour à l'état sûr une fois ---------- */
$m = setup();
$m['inv_fb']->value = 0;
eqLogic::$byTypeFails = true;
energyManager::daemon();
energyManager::daemon();
check('I4 deux cycles en erreur : rien encore', count($m['inv']->calls) === 0);
energyManager::daemon();
check('I4 troisième cycle en erreur : onduleur remis au maximum', count($m['inv']->calls) === 1 && $m['inv']->calls[0]['slider'] == 4000);
energyManager::daemon();
check('I4 quatrième : pas de nouvel ordre', count($m['inv']->calls) === 1);
eqLogic::$byTypeFails = false;
energyManager::daemon();
eqLogic::$byTypeFails = true;
energyManager::daemon();
energyManager::daemon();
check('I4 cycle réussi entre-temps : compteur remis à zéro', count($m['inv']->calls) === 1);
energyManager::daemon();
check('I4 nouvelle série de 3 erreurs : nouveau retour à l\'état sûr', count($m['inv']->calls) === 2);
eqLogic::$byTypeFails = false;
$m = setup(array('simulation' => 1));
$m['inv_fb']->value = 0;
eqLogic::$byTypeFails = true;
for ($i = 0; $i < 4; $i++) {
	energyManager::daemon();
}
eqLogic::$byTypeFails = false;
check('I4 simulation : jamais d\'ordre', count($m['inv']->calls) === 0);

/* ---------- 5. Vacances : un équipement qui ne s'enregistre pas n'arrête pas le reste ---------- */
$m = setup(array('vacation' => date('Y-m-d H:i', time() - 3600) . ';' . date('Y-m-d H:i', time() + 3 * 86400)));
$r1 = eqLogic::add(new energyManager(), 'Radiateur A', array('eqType' => 'simple', 'piloted' => 1));
$r2 = eqLogic::add(new energyManager(), 'Radiateur B', array('eqType' => 'simple', 'piloted' => 1));
eqLogic::$saveFails = array($r1->getId());
$ok = true;
try {
	energyManager::vacationStep(time());
} catch (Throwable $e) {
	$ok = false;
}
check('I5 vacances : pas d\'exception', $ok);
check('I5 vacances : l\'autre équipement passe au rouge', (int) $r2->getConfiguration('piloted', 1) === 0 && (string) cache::byKey('energyManager::vac_active')->getValue('') === '1');
check('I5 vacances : l\'équipement en échec est signalé', count(array_filter(log::$lines, function ($l) { return strpos($l, 'Radiateur A') !== false; })) > 0);

/* ---------- 6. Prévision Solcast en panne : le cycle continue ---------- */
class BrokenSolcast extends eqLogic {
	public function getCmd($_type = null, $_logicalId = null, $_visible = null, $_multiple = false) {
		throw new Exception('équipement Solcast en panne');
	}
}
$m = setup();
$sc = eqLogic::add(new BrokenSolcast(), 'Solcast', array(), 'solcast');
config::$d['solcast_eqlogic'] = $sc->getId();
$r = null;
try {
	$r = energyManager::runCycle(false);
} catch (Throwable $e) {
	echo '       ', $e->getMessage(), PHP_EOL;
}
check('I6 Solcast en panne : décision rendue quand même', is_array($r) && isset($r['info']['decision']));
check('I6 Solcast en panne : erreur journalisée', count(array_filter(errors(), function ($l) { return strpos($l, 'Solcast') !== false; })) > 0);

/* ---------- 7. Commandes du widget : valeurs non numériques ignorées, texte journalisé assaini ---------- */
$m = setup(array('battery_threshold' => 80, 'night_reserve' => 50));
$mk = function ($lid) use ($m) {
	$c = new energyManagerCmd();
	$c->setLogicalId($lid);
	$c->setType('action');
	$c->setEqLogic($m['main']);
	return $c;
};
$mk('threshold_set')->execute(array('slider' => 'abc'));
$mk('reserve_set')->execute(array('slider' => ''));
check('I7 seuil non numérique : inchangé', (float) config::$d['battery_threshold'] == 80);
check('I7 réserve vide : inchangée', (float) config::$d['night_reserve'] == 50 && !isset(config::$d['reserve_auto']));
$mk('vacation_set')->execute(array('message' => "n'importe quoi\n[error] fausse ligne " . str_repeat('x', 500)));
$w = array_values(array_filter(log::$lines, function ($l) { return strpos($l, 'Vacances : valeur illisible') !== false; }));
check('I7 texte saisi : une seule ligne, tronquée', count($w) === 1 && strpos($w[0], "\n") === false && strlen($w[0]) < 300);

check('I7 texte en UTF-8 invalide : rendu sans avertissement', is_string(energyManager::logText("\xff\xfe abc\n")) && strpos(energyManager::logText("\xff\xfe abc\n"), 'abc') !== false);

/* ---------- 8. File du dialogue : bornée ---------- */
$m = setup();
for ($i = 0; $i < 30; $i++) {
	energyManager::dialogInbox('answer', array($i, 'yes', time()));
	energyManager::dialogInbox('forget', 'ecs_skip_edf');
}
$in = json_decode(cache::$d['energyManager::dialog_in'], true);
check('I8 file du dialogue : 20 réponses au plus (les plus récentes)', count($in['answers']) === 20 && $in['answers'][19][0] === 29);
check('I8 file du dialogue : 20 oublis au plus', count($in['forget']) === 20);

/* ---------- 9. Installation complète : radiateur, ballon, Tesla, clim jMQTT, Solcast, historique ---------- */
/** Ajoute à $m une installation de chaque type d'équipement ; renvoie les commandes utiles. */
function fullInstall(array &$m) {
	$act = function ($n) {
		return cmd::make($n, null, 'action');
	};
	$x = array();
	// radiateur
	$x['rad_p'] = cmd::make('Radiateur puissance', 0);
	$x['rad_on'] = $act('Radiateur on');
	$x['rad_off'] = $act('Radiateur off');
	cmd::make('Radiateur température', 18.5);
	$x['rad'] = eqLogic::add(new energyManager(), 'Radiateur', array('eqType' => 'simple', 'mode' => 'auto', 'piloted' => 1, 'priority' => 2, 'power_theo' => 1000,
		'cmd_power' => cmd::human('Radiateur puissance'), 'cmd_on' => cmd::human('Radiateur on'), 'cmd_off' => cmd::human('Radiateur off'),
		'cmd_temp' => cmd::human('Radiateur température'), 'target' => 20));
	// ballon
	$x['ecs_p'] = cmd::make('Ballon puissance', 0);
	$x['ecs_on'] = $act('Ballon on');
	$x['ecs_off'] = $act('Ballon off');
	cmd::make('Ballon eau', 42);
	$x['ecs'] = eqLogic::add(new energyManager(), 'Ballon', array('eqType' => 'ecs', 'mode' => 'auto', 'piloted' => 1, 'power_theo' => 2000,
		'cmd_power' => cmd::human('Ballon puissance'), 'cmd_on' => cmd::human('Ballon on'), 'cmd_off' => cmd::human('Ballon off'),
		'cmd_water_temp' => cmd::human('Ballon eau'), 'min_temp' => 50));
	// Tesla (teslasmartcharge)
	cmd::make('Tesla puissance', 0);
	cmd::make('Tesla mode', 'Stand-By');
	$x['tesla_set'] = $act('Tesla set_mode');
	$x['tesla_plug'] = cmd::make('Tesla prise', 'engagé');
	cmd::make('Tesla marge', -100);
	$x['tesla'] = eqLogic::add(new energyManager(), 'Voiture', array('eqType' => 'tesla', 'piloted' => 1, 'tesla_power_max' => 7200,
		'tesla_cmd_power' => cmd::human('Tesla puissance'), 'cmd_mode_info' => cmd::human('Tesla mode'), 'cmd_set_mode' => cmd::human('Tesla set_mode'),
		'cmd_plugged' => cmd::human('Tesla prise'), 'cmd_margin' => cmd::human('Tesla marge')));
	// clim : split jMQTT (topics ESPHome)
	$jm = eqLogic::add(new eqLogic(), 'Split', array(), 'jMQTT');
	$j = function ($n, $type, $suffix, $req, $val, $sub = 'other') use ($jm) {
		$c = cmd::make('Split ' . $n, $val, $type);
		$c->setEqLogic($jm);
		$c->setConfiguration('topic', 'esp/clim' . $suffix);
		$c->setConfiguration('request', $req);
		$c->setSubType($sub);
		return $c;
	};
	$x['clim_heat'] = $j('chaud', 'action', '/mode/command', 'heat', null);
	$j('froid', 'action', '/mode/command', 'cool', null);
	$x['clim_off'] = $j('arrêt', 'action', '/mode/command', 'off', null);
	$x['clim_sp'] = $j('consigne', 'action', '/target_temperature/command', '', null, 'slider');
	$x['clim_mode'] = $j('mode lu', 'info', '/mode/state', '', 'off');
	$j('consigne lue', 'info', '/target_temperature/state', '', 20);
	$j('pièce', 'info', '/room_temp_jeedom/state', '', 19);
	$j('état', 'info', '/status', '', 'online');
	$j('puissance', 'info', '/input_power/state', '', 0);
	$x['clim'] = eqLogic::add(new energyManager(), 'Clim', array('eqType' => 'clim', 'piloted' => 1, 'clim_eqlogic' => $jm->getId()));
	// Solcast (Wh) : récupérée maintenant, 10 kWh aujourd'hui et demain
	$sc = eqLogic::add(new eqLogic(), 'Solcast', array(), 'solcast');
	$s = function ($n, $v) use ($sc) {
		$c = cmd::make('Solcast ' . $n, $v);
		$c->setName($n);
		$c->setEqLogic($sc);
		return $c;
	};
	foreach (array(0, 1) as $d) {
		$s('Prévision J+' . $d, 10000);
		$s('Prévision J+' . $d . ' avec plus de nuages', 7000);
		for ($h = 8; $h < 18; $h++) {
			$s('Jour ' . $d . ' entre ' . $h . 'h et ' . ($h + 1) . 'h', 1000);
		}
	}
	$s('Erreur de récupération des données', 0);
	config::$d['solcast_eqlogic'] = $sc->getId();
	// historique de la maison (habitudes) et sondes extérieures (saison)
	$m['house']->setIsHistorized(1);
	$t0 = strtotime('today') - 40 * 86400;
	for ($d = 0; $d < 40; $d++) {
		history::$series[$m['house']->getId()][] = array($t0 + $d * 86400, 600);
		history::$series[$m['house']->getId()][] = array($t0 + $d * 86400 + 18 * 3600, 1500);
		history::$series[$m['house']->getId()][] = array($t0 + $d * 86400 + 22 * 3600, 600);
	}
	cmd::make('Extérieur', 8);
	config::$d['cmd_temp_ext_front'] = cmd::human('Extérieur');
	return $x;
}
foreach (array(0, 1) as $sim) {
	$m = setup(array('simulation' => $sim));
	$x = fullInstall($m);
	cmd::make('Lever', '8:41'); cmd::make('Coucher', '17:05');
	config::$d['cmd_sunrise'] = cmd::human('Lever'); config::$d['cmd_sunset'] = cmd::human('Coucher');
	$lab = $sim ? 'simulation' : 'réel';
	// 1) soleil et injection ; 2) Tesla qui charge, clim allumée ; 3) nuage : soutirage ; 4) mesures périmées
	$steps = array(
		array('pv' => 5000, 'grid' => -2500, 'soc' => 95, 'batt' => 0),
		array('pv' => 6000, 'grid' => -300, 'soc' => 96, 'batt' => 0, 'tesla' => 'Solaire', 'tesla_p' => 3000, 'clim' => 'heat'),
		array('pv' => 400, 'grid' => 1800, 'soc' => 60, 'batt' => -1500, 'tesla' => 'Solaire', 'tesla_p' => 3000, 'clim' => 'heat'),
		array('pv' => 400, 'grid' => 300, 'soc' => 60, 'batt' => 0, 'stale' => true),
	);
	$ok = true;
	foreach ($steps as $i => $st) {
		$m['pv']->event($st['pv']);
		$m['grid']->event($st['grid']);
		$m['soc']->event($st['soc']);
		$m['batt']->event($st['batt']);
		if (!empty($st['stale'])) {
			$m['grid']->collect = date('Y-m-d H:i:s', time() - 3600);
		}
		cmd::$map[cmd::human('Tesla mode')]->value = isset($st['tesla']) ? $st['tesla'] : 'Stand-By';
		cmd::$map[cmd::human('Tesla puissance')]->value = isset($st['tesla_p']) ? $st['tesla_p'] : 0;
		$x['clim_mode']->value = isset($st['clim']) ? $st['clim'] : 'off';
		try {
			$r = energyManager::runCycle(false);
		} catch (Throwable $e) {
			$ok = false;
			echo '       étape ', $i, ' : ', $e->getMessage(), ' (', basename($e->getFile()), ':', $e->getLine(), ')', PHP_EOL;
			continue;
		}
		if (!isset($r['info']['decision'])) {
			$ok = false;
		}
	}
	check('I9 installation complète (' . $lab . ') : 4 cycles sans exception', $ok);
	// erreurs attendues : l'alerte de l'étape 4 (mesure périmée) et, si le test tourne après l'heure limite du ballon, son alerte
	$errs = array_values(array_filter(errors(), function ($l) {
		return strpos($l, 'Donnée obsolète') === false && strpos($l, 'température nominale non atteinte') === false;
	}));
	check('I9 installation complète (' . $lab . ') : aucune autre erreur au journal', count($errs) === 0);
	foreach ($errs as $l) {
		echo '       ', $l, PHP_EOL;
	}
	$plan = json_decode((string) $m['main']->getCmd(null, 'plan')->execCmd(), true);
	check('I9 installation complète (' . $lab . ') : plan publié sur 2 jours', is_array($plan) && count($plan['days']) === 2);
	check('I9b installation complète (' . $lab . ') : découpage par source (24 h par jour) et EDF / batterie réels de même longueur que la maison',
		count($plan['days'][0]['mix']) === 24 && count($plan['days'][1]['mix']) === 24 && count($plan['real']['edf']) === count($plan['real']['cons']) && count($plan['real']['bat']) === count($plan['real']['cons']));
	check('I9c installation complète (' . $lab . ') : lever 8 h 41 et coucher 17 h 05 publiés pour les deux jours',
		$plan['days'][0]['rise'] === 521 && $plan['days'][0]['set'] === 1025 && $plan['days'][1]['rise'] === 521 && $plan['days'][1]['set'] === 1025);
	$dv = json_decode((string) $m['main']->getCmd(null, 'dialog')->execCmd(), true);
	check('I9 installation complète (' . $lab . ') : plan automatique dans l\'onglet Plan', isset($dv['plans'][0]) && $dv['plans'][0]['a'] === 0);
	energyManager::renewDailyPlan();
	cache::$d['energyManager::plan_at'] = time() - 1; // demande postérieure au dernier plan
	energyManager::runCycle(false);
	$dv = json_decode((string) $m['main']->getCmd(null, 'dialog')->execCmd(), true);
	check('I9 installation complète (' . $lab . ') : plan demandé en tête de l\'onglet Plan', isset($dv['plans'][0]) && $dv['plans'][0]['a'] === 1);
	$sent = count($x['rad_on']->calls) + count($x['ecs_on']->calls) + count($x['tesla_set']->calls) + count($x['clim_heat']->calls) + count($x['clim_sp']->calls)
		+ count($m['hoy']->calls) + count($m['inv']->calls) + count($m['charge']->calls);
	check('I9 installation complète (' . $lab . ') : ' . ($sim ? 'aucun ordre envoyé' : 'des ordres envoyés'), $sim ? $sent === 0 : $sent > 0);
}

/* ---------- 10. Commande Tesla en panne : le cycle continue ---------- */
$m = setup();
$x = fullInstall($m);
$x['tesla_plug']->throws = true;
cmd::$map[cmd::human('Tesla marge')]->throws = true;
$r = null;
try {
	$r = energyManager::runCycle(false);
} catch (Throwable $e) {
	echo '       ', $e->getMessage(), PHP_EOL;
}
check('I10 prise Tesla illisible : décision rendue', is_array($r) && isset($r['info']['decision']));
// sonde extérieure en panne (saison) : le cycle continue, et une commande ACTION choisie par erreur n'est jamais exécutée
$m = setup();
$x = fullInstall($m);
cmd::$map[cmd::human('Extérieur')]->throws = true;
$wrong = cmd::make('Bouton choisi par erreur', null, 'action');
config::$d['cmd_temp_ext_back'] = cmd::human('Bouton choisi par erreur');
cache::$d = array();
$r = null;
try {
	$r = energyManager::runCycle(false);
} catch (Throwable $e) {
	echo '       ', $e->getMessage(), PHP_EOL;
}
check('I10 sonde extérieure en panne : décision rendue', is_array($r) && isset($r['info']['decision']));
check('I10 commande action à la place d\'une sonde : jamais exécutée', count($wrong->calls) === 0);

/* ---------- 11. Journal des ordres : chaque ordre envoyé, une ligne info avec sa raison ---------- */
function infos($_needle) {
	return array_values(array_filter(log::$lines, function ($l) use ($_needle) {
		return strpos($l, '[info] ') === 0 && strpos($l, $_needle) !== false;
	}));
}
$m = setup();
$x = fullInstall($m);
$m['pv']->event(5000);
$m['grid']->event(-2500);
$m['soc']->event(95);
$m['batt']->event(0);
$r = energyManager::runCycle(false);
$sentActs = array_values(array_filter($r['actions'], function ($a) { return $a['type'] !== 'tesla_mode'; }));
$all = count($sentActs) > 0;
foreach ($r['actions'] as $a) {
	$l = infos('Ordre : ');
	$hit = array_filter($l, function ($line) use ($a) { return strpos($line, $a['reason']) !== false; });
	if (count($hit) !== 1) {
		$all = false;
		echo '       sans ligne « Ordre » : ', json_encode($a, JSON_UNESCAPED_UNICODE), PHP_EOL;
	}
}
check('O1 cycle réel : chaque ordre envoyé a sa ligne info « Ordre : … : raison »', $all);
// même ordre renvoyé dans les 5 minutes (retour pas encore confirmé) : pas de doublon au niveau info
$m = setup();
$a = array('type' => 'inv_limit', 'value' => 0, 'reason' => 'chauffe EDF du ballon : la batterie garde sa charge pour la soirée');
call('applyAction', $a, time());
call('applyAction', $a, time() + 20);
check('O2 même ordre répété : une seule ligne info', count(infos('Ordre : Limite onduleur Victron → 0 W')) === 1 && count($m['inv']->calls) === 2);
call('applyAction', array('type' => 'inv_limit', 'value' => 4000, 'reason' => 'fin de la garde'), time() + 30);
check('O2 ordre différent : nouvelle ligne info', count(infos('Ordre : Limite onduleur Victron → 4000 W : fin de la garde')) === 1);
// ordre impossible (commande non configurée) : pas de ligne « Ordre » trompeuse
$m = setup(array('cmd_hoy_limit' => ''));
call('applyAction', array('type' => 'hoymiles', 'value' => 3000, 'reason' => 'test'), time());
check('O3 commande absente : aucune ligne « Ordre »', count(infos('Ordre : ')) === 0);
// énergie du jour comparée au total d'hier (flèches du schéma)
$m = setup(array('cmd_kwh_pv' => cmd::human('Compteur PV'), 'cmd_kwh_grid' => cmd::human('Compteur achat'), 'cmd_kwh_house' => cmd::human('Compteur maison')));
cmd::make('Compteur PV', 7.0); cmd::make('Compteur achat', 3.0); cmd::make('Compteur maison', 4.0);
$tn = time();
cache::set('energyManager::day_hist', json_encode(array('d' => date('Ymd', $tn), 'last' => array(), 'y' => array('pv' => 5.0, 'imp' => 3.5, 'house' => 6.0))));
$de = call('dayEnergy', $tn);
check('DE1 énergie du jour : valeurs inchangées et comparaison avec le total d\'hier (pv plus haut, achat égal, maison plus bas)', $de['pv'] === 7.0 && $de['cmp']['pv']['dir'] === 1 && $de['cmp']['imp']['dir'] === 0 && $de['cmp']['house']['dir'] === -1);
$hq = json_decode((string) cache::byKey('energyManager::day_hist')->getValue(''), true);
check('DE2 le dernier relevé du jour est gardé pour demain', (float) $hq['last']['pv'] === 7.0 && (float) $hq['y']['pv'] === 5.0);
$m = setup();
$de = call('dayEnergy', time());
check('DE3 sans compteur ni historique : pas de comparaison, pas d\'erreur', $de['pv'] === null && count($de['cmp']) === 0 && count(errors()) === 0);
// v0.29 : relevé réel avec la décharge de la batterie, et lever / coucher du soleil lus sur les commandes de la configuration
$m = setup();
$tr = mktime(10, 0, 0, 12, 17, 2026);
$stR = array('pv' => 500, 'house' => 800, 'grid' => 200, 'batt' => -300, 'soc' => 50, 'all_equips' => array());
call('recordReal', $stR, $tr);
call('recordReal', $stR, $tr + 10);
$rr = json_decode((string) cache::byKey('energyManager::real')->getValue(''), true);
check('RR1 relevé réel : 8 colonnes par heure, décharge de la batterie (300 W pendant 10 s) et durée mesurée', count($rr['h']['10']) === 8 && abs($rr['h']['10'][6] - 3000) < 0.1 && $rr['h']['10'][7] == 10);
$stR['batt'] = 400; // la batterie se charge : aucune fourniture à la maison, mais la durée est mesurée
call('recordReal', $stR, $tr + 20);
$rr = json_decode((string) cache::byKey('energyManager::real')->getValue(''), true);
check('RR2 batterie en charge : décharge inchangée, durée mesurée augmentée', abs($rr['h']['10'][6] - 3000) < 0.1 && $rr['h']['10'][7] == 20);
cache::set('energyManager::real', json_encode(array('day' => '20261217', 't' => $tr, 'h' => array('10' => array(1, 2, 3, 4, 5, 6)), 'soc' => array())));
call('recordReal', $stR, $tr + 10);
$rr = json_decode((string) cache::byKey('energyManager::real')->getValue(''), true);
check('RR3 ancien relevé à 6 colonnes : complété à 8 sans perdre les mesures', count($rr['h']['10']) === 8 && $rr['h']['10'][0] > 1 && $rr['h']['10'][5] == 6 + 10 && $rr['h']['10'][7] == 10);
$m = setup(array('cmd_sunrise' => cmd::human('Lever'), 'cmd_sunset' => cmd::human('Coucher')));
cmd::make('Lever', '8:41'); cmd::make('Coucher', 1705);
check('SU1 lever et coucher lus sur les commandes (minutes du jour)', call('sunMinute', 'cmd_sunrise', $tr) === 521 && call('sunMinute', 'cmd_sunset', $tr) === 1025);
cmd::make('Lever', 'inconnu');
check('SU2 valeur illisible : null', call('sunMinute', 'cmd_sunrise', $tr) === null);
$m = setup();
check('SU3 commande non configurée : null, sans erreur', call('sunMinute', 'cmd_sunrise', $tr) === null && count(errors()) === 0);
// message de chaque ordre Hoymiles dans la file des messages (onglet Messages), avec la raison ; un ordre répété n'en refait pas
$m = setup();
cache::set('energyManager::ecs_events', '');
call('applyAction', array('type' => 'hoymiles', 'value' => 1800, 'reason' => 'injection 450 W : limitation à 1800 W'), time());
$hq = json_decode((string) cache::byKey('energyManager::ecs_events')->getValue(''), true);
check('HX1 ordre Hoymiles : un message avec la valeur et la raison', is_array($hq) && count($hq) === 1 && strpos($hq[0]['s'], 'hoy_') === 0 && strpos($hq[0]['x'], 'Limite Hoymiles : 1800 W') !== false && strpos($hq[0]['x'], 'Raison : injection 450 W') !== false);
call('applyAction', array('type' => 'hoymiles', 'value' => 1800, 'reason' => 'injection 450 W : limitation à 1800 W'), time() + 20);
$hq = json_decode((string) cache::byKey('energyManager::ecs_events')->getValue(''), true);
check('HX2 même ordre répété : pas de second message', count($hq) === 1);
call('applyAction', array('type' => 'hoymiles', 'value' => 7600, 'reason' => 'soutirage EDF de 300 W : limite remise au maximum'), time() + 40);
$hq = json_decode((string) cache::byKey('energyManager::ecs_events')->getValue(''), true);
check('HX3 ordre suivant : « 1800 W → 7600 W » et sa raison', count($hq) === 2 && strpos($hq[1]['x'], '1800 W → 7600 W') !== false && strpos($hq[1]['x'], 'Raison : soutirage EDF de 300 W') !== false);
$m = setup();
cache::set('energyManager::ecs_events', '');
call('applyAction', array('type' => 'inv_limit', 'value' => 0, 'reason' => 'x'), time());
check('HX4 autre limite que Hoymiles : pas de message', (string) cache::byKey('energyManager::ecs_events')->getValue('') === '');
$m = setup(array('cmd_hoy_limit' => ''));
cache::set('energyManager::ecs_events', '');
call('applyAction', array('type' => 'hoymiles', 'value' => 3000, 'reason' => 'test'), time());
check('HX5 ordre impossible (commande absente) : pas de message', (string) cache::byKey('energyManager::ecs_events')->getValue('') === '');
// remise des limites : une ligne, pas deux
$m = setup();
$m['inv_fb']->value = 0;
energyManager::restoreLimits('passage en simulation : limite remise à sa valeur maximale');
check('O4 remise des limites : une seule ligne « Ordre » pour l\'onduleur', count(infos('Limite onduleur Victron → 4000 W')) === 1 && count(infos('Ordre : Limite onduleur Victron → 4000 W : passage en simulation')) === 1);
// voyant mis au rouge par l'utilisateur, mode vacances
$m = setup();
$x = fullInstall($m);
energyManager::releaseEquipment($x['rad']);
check('O5 voyant au rouge : « Ordre : Radiateur → OFF : … »', count(infos('Ordre : Radiateur → OFF : voyant mis au rouge')) === 1);
energyManager::releaseEquipment($x['ecs'], 'mode vacances');
check('O5 vacances : raison « mode vacances »', count(infos('Ordre : Ballon → OFF : mode vacances')) === 1);
energyManager::releaseEquipment($x['tesla']);
check('O5 Tesla au rouge : « Ordre : Voiture → Stand-By puis Non actif »', count(infos('Ordre : Voiture → Stand-By puis Non actif : voyant mis au rouge')) === 1);
$x['tesla']->setConfiguration('piloted', 1);
$prio = cmd::make('Tesla set_priority', null, 'action');
$x['tesla']->setConfiguration('cmd_set_priority', cmd::human('Tesla set_priority'));
config::$d['tesla_priority'] = 'tesla';
energyManager::syncTeslaPriority();
check('O6 priorité envoyée à teslasmartcharge : ligne « Ordre »', count($prio->calls) === 1 && count(infos('Ordre : Voiture → priorité de charge « voiture »')) === 1);
// simulation : rien n'est envoyé, et la ligne le dit
$m = setup(array('simulation' => 1));
$x = fullInstall($m);
$m['pv']->event(5000);
$m['grid']->event(-2500);
$m['soc']->event(95);
$m['batt']->event(0);
$r = energyManager::runCycle(false);
check('O7 simulation : « [SIMULATION] Ordre non envoyé : … »', count($r['actions']) > 0 && count(infos('[SIMULATION] Ordre non envoyé : ')) >= 1 && count(infos('] Ordre : ')) === 0);

/* ---------- 12. Widget : température de l'eau du ballon ---------- */
$m = setup();
$x = fullInstall($m);
$x['ecs']->setConfiguration('min_temp', 50);
$cons = json_decode($m['main']->toHtml('dashboard'), true);
$b = null;
foreach ((array) $cons as $c) {
	if ($c['type'] === 'ecs') {
		$b = $c;
	}
}
$probe = cmd::$map[cmd::human('Ballon eau')];
check('W1 widget : eau du ballon transmise (valeur, id de la sonde, minimum)', is_array($b) && isset($b['ecs']) && $b['ecs']['water'] == 42 && $b['ecs']['water_id'] == $probe->getId() && $b['ecs']['min'] == 50);
$probe->throws = true;
$cons = json_decode($m['main']->toHtml('dashboard'), true);
$b = null;
foreach ((array) $cons as $c) {
	if ($c['type'] === 'ecs') {
		$b = $c;
	}
}
check('W1 widget : sonde en panne, le widget s\'affiche (eau inconnue)', is_array($b) && $b['ecs']['water'] === null);

/* ---------- 13. Voyant du ballon : maximum du jour de l'eau, seuils vert / rouge ---------- */
$m = setup();
$x = fullInstall($m);
$probe = cmd::$map[cmd::human('Ballon eau')];
$t = strtotime('today 15:00');
$probe->value = 53.4;
call('ecsDayMaxWatch', energyManager::buildEquips($t, 900, null), $t);
$probe->value = 47;
call('ecsDayMaxWatch', energyManager::buildEquips($t, 900, null), $t + 60);
$wm = $x['ecs']->getCmd(null, 'water_max');
check('V1 maximum du jour publié (commande « water_max »), ne redescend pas', is_object($wm) && (float) $wm->execCmd() === 53.4);
call('ecsDayMaxWatch', energyManager::buildEquips($t, 900, null), $t + 86400);
check('V1 nouveau jour : maximum repart du relevé du jour', (float) $wm->execCmd() === 47.0);
$cons = json_decode($m['main']->toHtml('dashboard'), true);
$b = null;
foreach ((array) $cons as $c) {
	if ($c['type'] === 'ecs') {
		$b = $c;
	}
}
check('V2 widget : maximum et id transmis, plus de seuils de température (le voyant suit la chauffe thermostatique)', is_array($b) && $b['ecs']['max'] == 47 && $b['ecs']['max_id'] == $wm->getId() && !array_key_exists('ok', $b['ecs']) && !array_key_exists('ko', $b['ecs']));
// le cycle complet le met à jour, pilotage coupé compris
$m = setup(array('pilot_active' => 0));
$x = fullInstall($m);
energyManager::runCycle(false);
$wm = $x['ecs']->getCmd(null, 'water_max');
check('V3 cycle (pilotage coupé) : maximum du jour suivi quand même', (int) date('G') < 6 || (is_object($wm) && (float) $wm->execCmd() === 42.0));
// commande créée à l'enregistrement d'un ballon
$src = file_get_contents(__DIR__ . '/../core/class/energyManager.class.php');
check('V4 commande « Eau : maximum du jour » créée pour le ballon', strpos($src, "createCmd('water_max', 'Eau : maximum du jour', 'info', 'numeric', '°C')") !== false);

/* ---------- 14. Ballon : une chauffe vue aujourd'hui est mémorisée (reprise si coupée avant le thermostat) ---------- */
$m = setup();
$x = fullInstall($m);
$t = strtotime('today 11:00');
$eqs = energyManager::buildEquips($t, 660, null);
$b = null;
foreach ($eqs as $e) { if ($e['type'] === 'ecs') { $b = $e; } }
check('RT1 pas de chauffe vue : ran_today faux', $b !== null && $b['ran_today'] === false);
$x['ecs_p']->value = 2100;
cache::set('energyManager::last_order::' . $x['ecs']->getId(), json_encode(array('cmd' => 'on', 't' => $t)));
$eqs = energyManager::buildEquips($t, 660, null);
call('ecsDayMaxWatch', $eqs, $t);
$x['ecs_p']->value = 0;
$eqs = energyManager::buildEquips($t + 600, 670, null);
foreach ($eqs as $e) { if ($e['type'] === 'ecs') { $b = $e; } }
check('RT2 chauffe vue (2100 W), puis arrêtée : ran_today vrai', $b['ran_today'] === true);
$eqs = energyManager::buildEquips($t + 86400, 660, null);
call('ecsDayMaxWatch', $eqs, $t + 86400);
check('RT3 lendemain sans chauffe : la marque reste celle de la veille (fausse le lendemain)', (string) cache::byKey('energyManager::ecs_ran::' . $x['ecs']->getId())->getValue('') === date('Ymd', $t));

/* ---------- 15. Réglages numériques des équipements illisibles : valeur par défaut, jamais 0 ---------- */
$m = setup();
$x = fullInstall($m);
foreach (array('target' => 'abc', 'boost' => '-3', 'priority' => '9') as $k => $v) {
	$x['rad']->setConfiguration($k, $v);
}
foreach (array('min_temp' => 'cinquante', 'zero_threshold' => 'x', 'zero_delay' => 'abc') as $k => $v) {
	$x['ecs']->setConfiguration($k, $v);
}
$eqs = energyManager::buildEquips(time(), 720, null);
$rd = $bl = null;
foreach ($eqs as $e) {
	if ($e['type'] === 'simple') { $rd = $e; }
	if ($e['type'] === 'ecs') { $bl = $e; }
}
check('EQ1 radiateur : consigne, dépassement et priorité illisibles → 20 °C, 2 °C, priorité 2', $rd['target'] == 20 && $rd['boost'] == 2 && $rd['priority'] === 2);
check('EQ2 ballon : minimum et seuil de consommation nulle illisibles → 50 °C et 20 W', $bl['min_temp'] == 50 && $bl['zero_threshold'] == 20);
// délai « thermostat atteint » illisible : 120 s par défaut, pas une coupure immédiate
$watch = function ($eqs, $t) use ($R) {
	$res = array('actions' => array());
	foreach ($eqs as $k => $e) { if ($e['type'] === 'ecs') { $eqs[$k]['is_on'] = true; } }
	$f = rm('ecsThermostatWatch');
	$f->setAccessible(true);
	$f->invokeArgs(null, array($eqs, $t, false, &$res));
	return $res;
};
$x['ecs_p']->value = 2000;
$t0 = time();
$watch(energyManager::buildEquips($t0, 720, null), $t0);
$x['ecs_p']->value = 0;
$res = $watch(energyManager::buildEquips($t0 + 30, 720, null), $t0 + 30);
check('EQ3 délai illisible : pas de « thermostat atteint » au bout de 30 s', count($res['actions']) === 0 && (string) cache::byKey('energyManager::ecs_done::' . $x['ecs']->getId())->getValue('') !== date('Ymd'));

/* ---------- Ballon : messages de démarrage et de thermostat atteint, avec la répartition solaire / EDF (v0.22) ---------- */
$m = setup();
$x = fullInstall($m);
$eid = $x['ecs']->getId();
$tt = strtotime('today 11:00');
$ew = rm('ecsEnergyWatch');
$ew->setAccessible(true);
$tw = rm('ecsThermostatWatch');
$tw->setAccessible(true);
$eqsAt = function ($t) {
	$eqs = energyManager::buildEquips($t, 660, null);
	foreach ($eqs as $k => $e) { if ($e['type'] === 'ecs') { $eqs[$k]['is_on'] = true; $eqs[$k]['water_temp'] = 38.0 + ($t - strtotime('today 11:00')) / 60 * 0.5; } }
	return $eqs;
};
$x['ecs_p']->value = 2000;
$resW = array('actions' => array());
$ew->invokeArgs(null, array($eqsAt($tt), $tt, 1500.0, 0.0));
$tw->invokeArgs(null, array($eqsAt($tt), $tt, false, &$resW));
$ev = json_decode((string) cache::byKey('energyManager::ecs_events')->getValue(''), true);
check('EM1 démarrage : un message avec l\'heure, la puissance et la part EDF', is_array($ev) && count($ev) === 1 && $ev[0]['s'] === 'ecs_start_' . $eid
	&& strpos($ev[0]['x'], 'chauffe démarrée à 11:00') !== false && strpos($ev[0]['x'], '2 kW') !== false && strpos($ev[0]['x'], '{edf}EDF 500 W{/edf}') !== false);
for ($i = 1; $i <= 30; $i++) {
	$ew->invokeArgs(null, array($eqsAt($tt + 120 * $i), $tt + 120 * $i, ($i <= 20) ? 1500.0 : 2000.0, 0.0));
}
$ev = json_decode((string) cache::byKey('energyManager::ecs_events')->getValue(''), true);
check('EM2 pas de second message de démarrage pendant la même chauffe', count($ev) === 1);
$x['ecs_p']->value = 0;
$res = array('actions' => array());
$tw->invokeArgs(null, array($eqsAt($tt + 3780), $tt + 3780, false, &$res));
$tw->invokeArgs(null, array($eqsAt($tt + 4000), $tt + 4000, false, &$res));
$ev = json_decode((string) cache::byKey('energyManager::ecs_events')->getValue(''), true);
$stop = null;
foreach ($ev as $e) { if ($e['s'] === 'ecs_stop_' . $eid) { $stop = $e; } }
check('EM3 thermostat atteint : message avec température d\'arrêt, total et parts', $stop !== null && strpos($stop['x'], 'thermostat atteint à') !== false && strpos($stop['x'], 'eau à ') !== false
	&& strpos($stop['x'], 'kWh au total') !== false && strpos($stop['x'], '{sol}solaire') !== false && strpos($stop['x'], '{edf}EDF') !== false);
energyManager::runCycle(false);
$dl = json_decode((string) cache::byKey('energyManager::dialog')->getValue(''), true);
$subs = array();
foreach ((isset($dl['msgs']) ? $dl['msgs'] : array()) as $mm) { $subs[] = $mm['s']; }
check('EM4 un cycle publie les deux messages du ballon dans l\'onglet Messages (type explication) et vide la file', in_array('ecs_start_' . $eid, $subs, true) && in_array('ecs_stop_' . $eid, $subs, true)
	&& (string) cache::byKey('energyManager::ecs_events')->getValue('') === '' && $dl['msgs'][count($dl['msgs']) - 1]['k'] === 'expl');

/* ---------- Ballon : répartition en direct de la barre (commande « ecs_live », v0.23) ---------- */
$liveJson = function () use ($x) { return json_decode((string) $x['ecs']->getCmd(null, 'ecs_live')->execCmd(), true); };
$x['ecs_p']->value = 2000;
$ew->invokeArgs(null, array($eqsAt($tt), $tt, 900.0, -800.0));
$lv = $liveJson();
check('EL1 ballon à 2000 W, solaire 900, décharge 800 : commande ecs_live = c 2000, s 900, b 800, e 300', is_array($lv) && $lv['c'] === 2000 && $lv['s'] === 900 && $lv['b'] === 800 && $lv['e'] === 300);
$ew->invokeArgs(null, array($eqsAt($tt), $tt, null, -800.0));
$lv = $liveJson();
check('EL2 solaire inconnu : puissance du ballon seule, parts à 0', $lv['c'] === 2000 && $lv['s'] === 0 && $lv['b'] === 0 && $lv['e'] === 0);
$x['ecs_p']->value = 0;
$ew->invokeArgs(null, array($eqsAt($tt), $tt, 900.0, -800.0));
$lv = $liveJson();
check('EL3 ballon à l\'arrêt : tout à 0', $lv['c'] === 0 && $lv['s'] === 0 && $lv['b'] === 0 && $lv['e'] === 0);

/* ---------- Flux pilotés : répartition par source de chaque bulle (v0.24) ---------- */
$m = setup();
$x = fullInstall($m);
$tf = strtotime('today 11:00');
$x['ecs_p']->value = 2200;
$x['rad_p']->value = 800;
$fl = rm('flowsList');
$fl->setAccessible(true);
$eqsF = energyManager::buildEquips($tf, 660, null);
$resF = array('info' => array('flows' => array(array('id' => $x['rad']->getId(), 'src' => 'soleil'), array('id' => $x['ecs']->getId(), 'src' => 'edf'))));
$flows = $fl->invoke(null, array('all_equips' => $eqsF, 'pv' => 1500.0, 'batt' => -1000.0), $resF, false);
$byQ = array();
foreach ($flows as $f) { $byQ[$f['q']] = $f; }
check('FL1 chaque bulle porte l\'identifiant de l\'équipement et ses parts (W)', isset($byQ[$x['ecs']->getId()]['x'], $byQ[$x['rad']->getId()]['x']));
check('FL2 le ballon est servi d\'abord : sol 1500, batterie 700, EDF 0', $byQ[$x['ecs']->getId()]['x'] === array(1500, 700, 0));
check('FL3 puis le radiateur : le reste de la batterie (300 W), EDF 500 W, la somme fait sa puissance', $byQ[$x['rad']->getId()]['x'] === array(0, 300, 500));
$flows = $fl->invoke(null, array('all_equips' => $eqsF, 'pv' => null, 'batt' => -1000.0), $resF, false);
check('FL4 solaire inconnu : pas de parts, la bulle reste (le widget affiche une barre vide)', count($flows) === 2 && !isset($flows[0]['x']) && !isset($flows[1]['x']));

/* ---------- Ballon : plafond manuel du prêt de la batterie (curseur de la case, v0.23) ---------- */
$m = setup();
$x = fullInstall($m);
$eid = $x['ecs']->getId();
$loanCap = function () use ($eid) {
	foreach (energyManager::buildEquips(time(), 720, null) as $e) { if ($e['id'] == $eid) { return $e['loan_cap']; } }
	return 'absent';
};
check('EC1 sans réglage : pas de plafond (automatique)', $loanCap() === null);
energyManager::setEcsCap($eid, '1000');
check('EC2 réglé à 1000 W : mémorisé, lu par l\'équipement, publié sur sa commande', $loanCap() === 1000.0 && (string) config::$d['ecs_cap_' . $eid] === '1000' && (float) $x['ecs']->getCmd(null, 'ecs_cap')->execCmd() === 1000.0);
energyManager::setEcsCap($eid, '3500');
check('EC3 valeur trop haute : bornée à 2000 W', $loanCap() === 2000.0);
energyManager::setEcsCap($eid, 'abc');
energyManager::setEcsCap($eid, '-50');
check('EC4 valeur illisible ou négative : ignorée, le réglage précédent reste', $loanCap() === 2000.0);
energyManager::setEcsCap($eid, '0');
check('EC5 réglé à 0 W : plafond de 0 (la batterie ne prête rien), pas « automatique »', $loanCap() === 0.0);
energyManager::setEcsCap($eid, 'auto');
check('EC6 « auto » : le plugin décide de nouveau, commande vidée', $loanCap() === null && (string) $x['ecs']->getCmd(null, 'ecs_cap')->execCmd() === '');
energyManager::setEcsCap($x['rad']->getId(), '800');
check('EC7 équipement qui n\'est pas un ballon : ignoré', !isset(config::$d['ecs_cap_' . $x['rad']->getId()]) || (string) config::$d['ecs_cap_' . $x['rad']->getId()] === '');

/* ---------- Ballon : voyant de la case = thermostat atteint aujourd'hui (commande « thermostat_done ») ---------- */
$m = setup();
$x = fullInstall($m);
$eid = $x['ecs']->getId();
$td = function ($t) use ($x) {
	call('ecsDayMaxWatch', energyManager::buildEquips($t, 660, null), $t);
	return (string) $x['ecs']->getCmd(null, 'thermostat_done')->execCmd();
};
$tn = time();
check('TD1 thermostat pas encore atteint aujourd\'hui : 0', $td($tn) === '0');
cache::set('energyManager::ecs_done::' . $eid, date('Ymd', $tn));
check('TD2 thermostat atteint aujourd\'hui : 1', $td($tn) === '1');
check('TD3 le lendemain : de nouveau 0', $td($tn + 86400) === '0');

/* ---------- 13. Mode simulation : seule la valeur « 0 » exacte donne le mode réel ---------- */
// toute autre valeur (illisible, vide de sens, « 2 », « oui »...) est une simulation : par sécurité, aucun ordre n'est envoyé
foreach (array('abc', 'oui', '2', '00', ' 0', 'false', 'off') as $v) {
	$m = setup(array('simulation' => $v));
	$x = fullInstall($m);
	$m['pv']->event(5000);
	$m['grid']->event(-2500);
	$m['soc']->event(95);
	$m['batt']->event(0);
	$r = energyManager::runCycle(false);
	check('S1 simulation « ' . $v . ' » : des ordres décidés mais aucun envoyé', count($r['actions']) > 0 && count(infos('] Ordre : ')) === 0 && count(infos('[SIMULATION] Ordre non envoyé : ')) >= 1);
	$m = setup(array('simulation' => $v));
	$m['inv_fb']->value = 0;
	eqLogic::$byTypeFails = true;
	for ($i = 0; $i < 4; $i++) {
		energyManager::daemon();
	}
	eqLogic::$byTypeFails = false;
	check('S1 simulation « ' . $v . ' » : trois cycles en erreur, aucune limite remise', count($m['inv']->calls) === 0);
}
foreach (array('0', 0) as $v) {
	$m = setup(array('simulation' => $v));
	$x = fullInstall($m);
	$m['pv']->event(5000);
	$m['grid']->event(-2500);
	$m['soc']->event(95);
	$m['batt']->event(0);
	$r = energyManager::runCycle(false);
	check('S1 simulation « ' . var_export($v, true) . ' » : mode réel, les ordres partent', count(infos('] Ordre : ')) >= 1 && count(infos('[SIMULATION]')) === 0);
}

/* ---------- 14. Étape protégée en échec à chaque cycle : le journal ne se remplit pas ---------- */
$R = new ReflectionClass('energyManager');
$guard = rm('guard');
$guard->setAccessible(true);
$gf = $R->hasProperty('_guardFails') ? $R->getProperty('_guardFails') : null; // état des échecs répétés, par étape
if ($gf !== null) {
	$gf->setAccessible(true);
	$gf->setValue(null, array());
}
$boom = function () { throw new Exception('boom'); };
$fine = function () { };
$lines = function ($needle) {
	return array_values(array_filter(log::$lines, function ($l) use ($needle) {
		return strpos($l, $needle) !== false;
	}));
};
log::$lines = array();
for ($i = 0; $i < 5; $i++) {
	$ret = $guard->invoke(null, 'Étape test', $boom);
}
check('G1 échec répété 5 fois de suite : une seule ligne d\'erreur', count($lines('Étape test')) === 1 && $ret === false);
check('G1 la première ligne est l\'erreur complète', strpos($lines('Étape test')[0], '[error] Étape test : boom (') === 0);
$guard->invoke(null, 'Autre étape', $boom);
check('G2 une autre étape en échec : sa première erreur est écrite', count($lines('Autre étape : boom')) === 1);
// dix minutes plus tard : une nouvelle ligne, avec le nombre de répétitions
if ($gf !== null) {
	$st = $gf->getValue();
	$st['Étape test']['last'] = time() - 601;
	$gf->setValue(null, $st);
}
$guard->invoke(null, 'Étape test', $boom);
$l = $lines('Étape test');
check('G3 après 10 minutes : une deuxième ligne avec le nombre de répétitions (5)', count($l) === 2 && strpos($l[1], 'boom') !== false && strpos($l[1], '5 fois') !== false);
$guard->invoke(null, 'Étape test', $boom);
check('G3 aussitôt après : pas de nouvelle ligne', count($lines('Étape test')) === 2);
// l'étape remarche : une ligne « rétablie », une seule
log::$lines = array();
$ret = $guard->invoke(null, 'Étape test', $fine);
$guard->invoke(null, 'Étape test', $fine);
$l = $lines('Étape test');
check('G4 étape rétablie : une seule ligne « rétablie » (niveau info)', $ret === true && count($l) === 1 && strpos($l[0], '[info] ') === 0 && strpos($l[0], 'rétablie') !== false);
check('G4 une étape qui n\'a jamais échoué n\'écrit rien', count($lines('Jamais en échec')) === 0 && $guard->invoke(null, 'Jamais en échec', $fine) === true && count($lines('Jamais en échec')) === 0);
// nouvel échec après rétablissement : l'erreur complète est de nouveau écrite
log::$lines = array();
$guard->invoke(null, 'Étape test', $boom);
check('G5 nouvel échec après rétablissement : erreur écrite aussitôt', count($lines('[error] Étape test : boom')) === 1);

/* ---------- 15. Limites maximales : lues par le widget pour ses barres (commande info, JSON) ---------- */
$m = setup();
energyManager::runCycle(false);
$lm = $m['main']->getCmd(null, 'limits_max');
$lmv = is_object($lm) ? json_decode((string) $lm->execCmd(), true) : null;
check('L1 limites maximales publiées (valeurs par défaut)', is_array($lmv) && $lmv['hoy'] == 7600 && $lmv['charge'] == 3680 && $lmv['inv'] == 4000);
$m = setup(array('hoy_max' => 5000, 'charge_max' => 2000, 'inv_max' => 3000));
energyManager::runCycle(false);
$lmv = json_decode((string) $m['main']->getCmd(null, 'limits_max')->execCmd(), true);
check('L2 limites maximales publiées (réglages de l\'utilisateur)', is_array($lmv) && $lmv['hoy'] == 5000 && $lmv['charge'] == 2000 && $lmv['inv'] == 3000);
$m = setup(array('hoy_max' => 'abc', 'charge_max' => '', 'inv_max' => '4 000'));
energyManager::runCycle(false);
$lmv = json_decode((string) $m['main']->getCmd(null, 'limits_max')->execCmd(), true);
check('L3 maximums illisibles : valeur par défaut, jamais 0', is_array($lmv) && $lmv['hoy'] == 7600 && $lmv['charge'] == 3680 && $lmv['inv'] == 4000);
$src = file_get_contents(__DIR__ . '/../core/class/energyManager.class.php');
check('L4 commande « Limites maximales » créée pour le gestionnaire et transmise au widget', strpos($src, "array('limits_max', 'Limites maximales')") !== false && strpos($src, "'day_energy', 'vacation', 'vacation_set', 'limits_max', 'limits_cap', 'limit_set', 'bilan') as \$l") !== false);

/* ---------- Plafonds manuels des limites (curseurs du widget, v0.20) ---------- */
$ok = method_exists('energyManager', 'setLimitCap');
check('LC0 setLimitCap existe', $ok);
if ($ok) {
	$m = setup();
	energyManager::runCycle(false);
	$m['inv']->calls = array();
	energyManager::setLimitCap('inv', '1500');
	$capv = json_decode((string) $m['main']->getCmd(null, 'limits_cap')->execCmd(), true);
	check('LC1 plafond enregistré (nombre simple), envoyé tout de suite, affiché', config::$d['cap_inv'] === '1500' && count($m['inv']->calls) === 1
		&& $m['inv']->calls[0]['slider'] == 1500 && $capv === array('hoy' => null, 'charge' => null, 'inv' => 1500));
	$m['inv_fb']->event(1500);
	$m['inv']->calls = array();
	energyManager::runCycle(false);
	$over = array_filter($m['inv']->calls, function ($c) { return $c['slider'] > 1500; });
	check('LC2 cycle suivant : jamais au-dessus du plafond, pas d\'ordre répété', count($over) === 0 && count($m['inv']->calls) === 0);
	energyManager::setLimitCap('inv', 'auto');
	$capv = json_decode((string) $m['main']->getCmd(null, 'limits_cap')->execCmd(), true);
	check('LC3 clic sur le voyant : plafond effacé, le plugin reprend la main', config::$d['cap_inv'] === '' && $capv['inv'] === null);
	$m['hoy']->calls = array();
	energyManager::setLimitCap('x', '100');
	energyManager::setLimitCap('hoy', 'abc');
	energyManager::setLimitCap('hoy', '-5');
	check('LC4 nom ou valeur illisible : rien enregistré ni envoyé', !isset(config::$d['cap_x']) && (string) energyManager::cfg('cap_hoy', '') === '' && count($m['hoy']->calls) === 0);
	energyManager::setLimitCap('hoy', '9000');
	check('LC4b au-dessus du maximum : ramené au maximum', config::$d['cap_hoy'] === '7600');
	$m = setup(array('simulation' => 1));
	energyManager::setLimitCap('charge', '0');
	check('LC5 simulation : ton ordre part quand même, 0 W accepté', config::$d['cap_charge'] === '0' && count($m['charge']->calls) === 1 && $m['charge']->calls[0]['slider'] == 0);
	$m = setup(array('cap_inv' => '1000'));
	$m['inv_fb']->event(0);
	energyManager::restoreLimits('test');
	$last = end($m['inv']->calls);
	check('LC6 retour à l\'état sûr : limite remise au plafond, pas au maximum', $last !== false && $last['slider'] == 1000);
}

/* ---------- Bilan quotidien et prudence apprise (v0.21) ---------- */
$bilanDay = function ($over = array()) {
	return json_encode(array_merge(array('day' => date('Ymd'), 't' => time() - 60, 'hp' => 0.0, 'hc' => 0.0, 'exp' => 0.0, 'pv' => 0.0, 'hid' => 0.0, 'bin' => 0.0, 'bout' => 0.0,
		'secs' => 0, 'ms' => array('R' => 0, 'S' => 0, 'D' => 0), 'soc0' => null, 'soc1' => null, 'fc' => null, 'p_hp' => null, 'p_hc' => null), $over));
};
foreach (array(array(array(), 'R'), array(array('simulation' => 1), 'S'), array(array('pilot_active' => 0), 'D')) as $case) {
	$m = setup(array_merge($case[0], array('price_hp' => '0,25', 'price_hc' => '0.18')));
	$m['grid']->value = 1000;
	cache::$d['energyManager::bilan_day'] = $bilanDay();
	energyManager::runCycle(false);
	$bd = json_decode(cache::$d['energyManager::bilan_day'], true);
	check('LB1 mode ' . $case[1] . ' : achat 1000 W pendant ~60 s intégré, mode compté, prix gardés',
		abs($bd['hp'] + $bd['hc'] - 60000) <= 2500 && $bd['ms'][$case[1]] >= 58 && $bd['p_hp'] == 0.25 && $bd['p_hc'] == 0.18);
}
$m = setup(array('price_hp' => '0.25', 'price_hc' => '0.18'));
cache::$d['energyManager::bilan_day'] = $bilanDay(array('day' => date('Ymd', time() - 86400), 'secs' => 80000, 'hp' => 3.6e6, 'ms' => array('R' => 80000, 'S' => 0, 'D' => 0),
	'p_hp' => 0.25, 'p_hc' => 0.18));
energyManager::runCycle(false);
$rows = energyManagerBilan::parse((string) config::$d['bilan_days']);
$bv = json_decode((string) $m['main']->getCmd(null, 'bilan')->execCmd(), true);
check('LB2 minuit passé : ligne de la veille en configuration (texte sans JSON), coût figé, jour complet', count($rows) === 1 && $rows[0]['hp'] == 1.0 && $rows[0]['cost'] == 0.25 && $rows[0]['ok'] === 1
	&& strpos((string) config::$d['bilan_days'], '{') === false);
check('LB2b commande « Bilan » publiée : jours, mois, saisons, prudence', is_array($bv) && isset($bv['days'], $bv['months'], $bv['seasons'], $bv['prudence']) && $bv['days'][0]['today'] === true);
check('LB2c compteurs du jour publiés (coût de la veille clos)', (float) $m['main']->getCmd(null, 'bilan_cost')->execCmd() == 0.25);
$lines = array();
for ($i = 1; $i <= 12; $i++) {
	$lines[] = energyManagerBilan::format(array('day' => date('Ymd', time() - $i * 86400), 'hp' => 1, 'hc' => 1, 'exp' => 0, 'pv' => 3.0, 'hid' => 0, 'bin' => 0, 'bout' => 0, 'soc0' => null,
		'soc1' => null, 'cost' => null, 'ok' => 1, 'mode' => 'R', 'fc' => 5.0));
}
$m = setup(array('bilan_days' => implode('|', $lines)));
energyManager::runCycle(false);
$bv = json_decode((string) $m['main']->getCmd(null, 'bilan')->execCmd(), true);
check('LB3 12 jours à 60 % de la prévision : prudence apprise 60 %', abs($bv['prudence']['ratio'] - 0.6) < 1e-9 && $bv['prudence']['n'] === 12);
$m = setup(array('bilan_days' => implode('|', array_slice($lines, 0, 3))));
energyManager::runCycle(false);
$bv = json_decode((string) $m['main']->getCmd(null, 'bilan')->execCmd(), true);
check('LB3b 3 jours : pas encore appris', $bv['prudence']['ratio'] === null && $bv['prudence']['n'] === 3);

/* ---------- 16. File du dialogue : verrou entre les clics (requêtes web) et la relève du démon (v0.28.1) ---------- */
// Le cache de Jeedom n'a aucune opération atomique : un clic arrivé entre la lecture et le vidage de la file par le démon, ou deux clics
// presque simultanés, se perdaient. Un AUTRE PROCESSUS tient le verrou (fichier du dossier temporaire) : le clic et la relève doivent
// l'attendre, puis aboutir. Seuls des processus distincts se bloquent vraiment, d'où le processus enfant.
function dialogLockFile() {
	return jeedom::getTmpFolder('energyManager') . '/dialog.lock';
}
/** Processus PHP qui prend le verrou sans attendre, le garde $_ms millisecondes, puis le rend. 'ok' : verrou pris. */
function holdDialogLock($_ms) {
	global $root;
	$script = $root . '/hold_dialog_lock.php';
	file_put_contents($script, <<<'CHILD'
<?php
$h = fopen($argv[1], 'c');
if (!$h || !flock($h, LOCK_EX | LOCK_NB)) {
	echo "BUSY\n";
	exit(1);
}
echo "LOCKED\n";
fflush(STDOUT);
usleep((int) $argv[2] * 1000);
flock($h, LOCK_UN);
CHILD
	);
	$p = proc_open(array(PHP_BINARY, $script, dialogLockFile(), (string) (int) $_ms), array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
	if (!is_resource($p)) {
		return null;
	}
	return array('proc' => $p, 'pipes' => $pipes, 'ok' => trim((string) fgets($pipes[1])) === 'LOCKED');
}
/** Attend la fin du processus qui tenait le verrou. */
function releaseDialogLock($_h) {
	if ($_h === null) {
		return;
	}
	foreach ($_h['pipes'] as $pp) {
		fclose($pp);
	}
	proc_close($_h['proc']);
}

$m = setup();
$h = holdDialogLock(600);
check('I16 un autre processus tient le verrou (condition du test)', $h !== null && $h['ok']);
$t0 = microtime(true);
energyManager::dialogInbox('answer', array(7, 'OUI', time()));
$waited = microtime(true) - $t0;
releaseDialogLock($h);
$in = json_decode((string) cache::$d['energyManager::dialog_in'], true);
check('I16 un clic attend le verrou tenu ailleurs (' . round($waited * 1000) . ' ms)', $waited >= 0.15);
check('I16 le clic attendu est bien enregistré ensuite', isset($in['answers'][0]) && (int) $in['answers'][0][0] === 7);

$m = setup();
energyManager::dialogInbox('read', time()); // file non vide : la relève du démon doit prendre le verrou
$h = holdDialogLock(600);
$t0 = microtime(true);
energyManager::runCycle(false);
$waited = microtime(true) - $t0;
releaseDialogLock($h);
check('I16 la relève du démon attend le verrou tenu ailleurs (' . round($waited * 1000) . ' ms)', $waited >= 0.15);
check('I16 la relève a vidé la file', (string) cache::byKey('energyManager::dialog_in')->getValue('') === '');

$m = setup();
energyManager::dialogInbox('read', time());
$h = holdDialogLock(0);
check('I16 le verrou est rendu après un clic', $h !== null && $h['ok']);
releaseDialogLock($h);
energyManager::runCycle(false);
$h = holdDialogLock(0);
check('I16 le verrou est rendu après la relève du démon', $h !== null && $h['ok']);
releaseDialogLock($h);

$m = setup();
$h = holdDialogLock(800); // verrou tenu ailleurs, mais file vide : la relève ne doit pas l'attendre
$t0 = microtime(true);
energyManager::runCycle(false);
$idle = microtime(true) - $t0;
releaseDialogLock($h);
check('I16 file vide : le démon n\'attend pas le verrou (' . round($idle * 1000) . ' ms)', $idle < 0.5);

$m = setup();
jeedom::$tmpFolder = $root . '/dossier/absent'; // dossier temporaire inutilisable : pas de verrou possible
energyManager::dialogInbox('answer', array(8, 'NON', time()));
jeedom::$tmpFolder = null;
$in = json_decode((string) cache::$d['energyManager::dialog_in'], true);
check('I16 verrou impossible : le clic est quand même enregistré', isset($in['answers'][0]) && (int) $in['answers'][0][0] === 8);
check('I16 verrou impossible : le journal le signale', count(array_filter(log::$lines, function ($l) {
	return strpos($l, '[warning]') === 0 && stripos($l, 'verrou') !== false;
})) === 1);

$m = setup();
jeedom::$tmpFolder = false; // cœur de Jeedom sans getTmpFolder : le verrou passe par le dossier temporaire du système
energyManager::dialogInbox('answer', array(9, 'OUI', time()));
jeedom::$tmpFolder = null;
@unlink(sys_get_temp_dir() . '/dialog.lock');
$in = json_decode((string) cache::$d['energyManager::dialog_in'], true);
check('I16 getTmpFolder absent : le clic est enregistré, sans avertissement (verrou pris ailleurs)', isset($in['answers'][0]) && (int) $in['answers'][0][0] === 9
	&& count(array_filter(log::$lines, function ($l) {
		return stripos($l, 'verrou') !== false;
	})) === 0);

/* ---------- 17. Retour d'une limite relevé avant l'ordre : relecture demandée même quand sa valeur est la bonne (v0.28.1) ---------- */
// Un retour relevé AVANT l'ordre ne dit rien de l'ordre (le retour Modbus n'est relu qu'à la demande) : on demande sa relecture,
// que sa valeur coïncide avec l'ordre ou non. Sans cela, un retour périmé qui avait par hasard la bonne valeur confirmait l'ordre.
/** Équipement du retour « Retour Hoymiles » doté d'une commande Rafraîchir ; renvoie cette commande. */
function feedbackWithRefresh(array $_m) {
	$eq = eqLogic::add(new eqLogic(), 'Modbus', array(), 'modbus');
	$_m['hoy_fb']->setEqLogic($eq);
	$r = new cmd();
	$r->setType('action');
	$r->setLogicalId('refresh');
	$r->setName('Rafraîchir');
	$r->setEqLogic($eq);
	return $r;
}
/** Ordre de 7600 W en attente de confirmation depuis $_t. */
function pendingHoy($_t) {
	cache::set('energyManager::pending::hoy', json_encode(array('value' => 7600, 't' => $_t, 'cmd' => '#[Test][Mock][Limite Hoymiles]#')));
}
function pendingLeft() {
	$p = json_decode((string) cache::byKey('energyManager::pending::hoy')->getValue(''), true);
	return is_array($p) && isset($p['value']);
}
$now = time();

$m = setup();
$ref = feedbackWithRefresh($m);
$m['hoy_fb']->collect = date('Y-m-d H:i:s', $now - 600); // retour relevé il y a 10 min, valeur 7600 : celle de l'ordre
pendingHoy($now - 10);
call('checkFeedback', $now);
check('I17 retour périmé de même valeur : relecture demandée', count($ref->calls) === 1);
call('checkFeedback', $now + 5);
check('I17 relecture demandée au plus toutes les 30 s', count($ref->calls) === 1);
call('checkFeedback', $now + 40);
check('I17 puis de nouveau après 30 s', count($ref->calls) === 2);

$m = setup();
$ref = feedbackWithRefresh($m);
$m['hoy_fb']->collect = date('Y-m-d H:i:s', $now - 600);
pendingHoy($now - 100);
call('checkFeedback', $now);
check('I17 retour périmé de même valeur resté tel quel après le délai : ordre confirmé, sans alerte', !pendingLeft() && count(message::$lines) === 0);

$m = setup();
$ref = feedbackWithRefresh($m);
$m['hoy_fb']->collect = date('Y-m-d H:i:s', $now - 50); // relevé après l'ordre
pendingHoy($now - 100);
call('checkFeedback', $now);
check('I17 retour relevé après l\'ordre et conforme : ordre confirmé, aucune relecture', !pendingLeft() && count($ref->calls) === 0 && count(message::$lines) === 0);

$m = setup();
$ref = feedbackWithRefresh($m);
$m['hoy_fb']->value = 4000;
$m['hoy_fb']->collect = date('Y-m-d H:i:s', $now - 600);
pendingHoy($now - 10);
call('checkFeedback', $now);
check('I17 retour périmé de valeur différente : relecture demandée (comme avant)', count($ref->calls) === 1 && pendingLeft());

$m = setup();
$ref = feedbackWithRefresh($m);
$m['hoy_fb']->value = 4000;
$m['hoy_fb']->collect = date('Y-m-d H:i:s', $now - 50);
pendingHoy($now - 100);
call('checkFeedback', $now);
check('I17 retour relevé après l\'ordre mais différent, délai passé : alerte', pendingLeft() && count(message::$lines) === 1 && strpos(message::$lines[0], 'Pas de retour de valeur') !== false);

// ---- 18. Habitudes : la clim n'est retirée de la maison que pendant les heures où le plugin la pilote (0.28.2) ----
$m = setup();
$m['house']->setIsHistorized(1);
$clim = eqLogic::add(new energyManager(), 'Clim', array('eqType' => 'clim', 'piloted' => 1));
$pw = cmd::make('Puissance clim', 0);
$pw->setLogicalId('power');
$pw->setEqLogic($clim);
$pw->setIsHistorized(1);
for ($k = 40; $k >= 1; $k--) {
	$t = strtotime('-' . $k . ' days');
	for ($hh = 0; $hh < 24; $hh++) {
		$ts = mktime($hh, 0, 0, (int) date('n', $t), (int) date('j', $t), (int) date('Y', $t));
		$cw = ($hh === 12 || $hh === 22) ? 800 : 0; // clim allumée à midi (pilotée) et à 22 h (à la main, en soirée)
		history::$series[$pw->getId()][] = array($ts, $cw);
		history::$series[$m['house']->getId()][] = array($ts, 500 + $cw);
	}
}
call('learnHabits', time());
$grid = energyManagerHabits::fromText((string) config::$d['habits_grid']);
$wdv = function ($hh) use ($grid) { return energyManagerHabits::cell($grid, 2, $hh, 0.0); };
check('I18 habitudes apprises avec une clim', count($grid) === 168 && strpos((string) config::$d['habits_meta'], 'complete') !== false);
check('I18 midi (heure pilotée) : la clim est retirée de la maison (0,5 kWh)', abs($wdv(12) - 0.5) < 0.01);
check('I18 22 h (soirée, hors pilotage) : la clim reste dans les habitudes (1,3 kWh)', abs($wdv(22) - 1.3) < 0.01);
check('I18 heure sans clim : 0,5 kWh', abs($wdv(15) - 0.5) < 0.01 && abs($wdv(3) - 0.5) < 0.01);
check('I18 le journal dit que seules les heures pilotées sont retirées', count(array_filter(log::$lines, function ($l) { return strpos($l, 'heures pilotées seulement') !== false; })) === 1);

/* ---------- Journal détaillé : une ligne par cycle et par action (v0.30) ---------- */
/** Dossier du journal dans l'arborescence de test (sans charger energyManagerAudit). */
function journalDir() {
	global $cls;
	return dirname($cls, 2) . '/data/journal';
}
/** Vide le dossier du journal (ou le fichier mis à sa place par un test). */
function journalWipe() {
	$d = journalDir();
	if (is_file($d)) {
		unlink($d);
	} elseif (is_dir($d)) {
		foreach (glob($d . '/{,.}*', GLOB_BRACE) as $f) {
			if (is_file($f)) {
				unlink($f);
			}
		}
	}
}
/** Lignes décodées du fichier d'un jour (aujourd'hui par défaut). */
function journalLines($_day = null) {
	$f = journalDir() . '/' . ($_day === null ? date('Y-m-d') : $_day) . '.jsonl';
	if (!is_file($f)) {
		return array();
	}
	return array_map(function ($l) {
		return json_decode($l, true);
	}, array_values(array_filter(explode("\n", (string) file_get_contents($f)), 'strlen')));
}
/** Lignes de cycle seulement (sans les événements ni les mises à jour). */
function cycleLines($_day = null) {
	return array_values(array_filter(journalLines($_day), function ($l) {
		return is_array($l) && !isset($l['ev']);
	}));
}
function statuses(array $_line) {
	return array_values(array_unique(array_map(function ($a) { return $a['s']; }, $_line['ac'])));
}

$m = setup();
energyManager::runCycle(false);
$cl = cycleLines();
check('JR1 cycle réel : une ligne avec l\'en-tête, les mesures brutes et la sortie du moteur', count($cl) === 1 && $cl[0]['sim'] === 0 && $cl[0]['act'] === 1
	&& $cl[0]['m']['pv'] === 2000.0 && $cl[0]['m']['grid'] === 0.0 && $cl[0]['ms'] >= 0 && $cl[0]['dec'] !== ''
	&& isset($cl[0]['t'], $cl[0]['lim'], $cl[0]['eq'], $cl[0]['inf'], $cl[0]['mem'], $cl[0]['ac'], $cl[0]['ko'], $cl[0]['x']));
check('JR1b dossier du journal : data/journal du plugin', realpath(energyManagerAudit::dir()) === realpath(journalDir()));
check('JR1c aucune erreur au journal Jeedom', count(errors()) === 0);

$jrSituation = function (array &$m) {
	$m['pv']->event(5000);
	$m['grid']->event(-2500);
	$m['soc']->event(95);
	$m['batt']->event(0);
};
$m = setup();
fullInstall($m);
config::$d['simulation'] = 1;
$jrSituation($m);
energyManager::runCycle(false);
energyManager::runCycle(false);
$cl = cycleLines();
$s2 = count($cl) === 2 ? statuses($cl[1]) : array();
check('JR2 simulation : chaque ordre du 1er cycle est « simule »', count($cl) === 2 && count($cl[0]['ac']) > 0 && statuses($cl[0]) === array('simule') && $cl[0]['sim'] === 1);
check('JR2b simulation : le même ordre au cycle suivant est « repete »', in_array('repete', $s2, true) && array_diff($s2, array('simule', 'repete')) === array());
$m = setup();
fullInstall($m);
$jrSituation($m);
energyManager::runCycle(false);
$cl = cycleLines();
check('JR2c réel : chaque ordre est « envoye »', count($cl) === 1 && count($cl[0]['ac']) > 0 && statuses($cl[0]) === array('envoye'));

$m = setup(array('pilot_active' => 0));
energyManager::runCycle(false);
$cl = cycleLines();
check('JR3 interrupteur rouge : la ligne est écrite, pilotage inactif', count($cl) === 1 && $cl[0]['act'] === 0 && $cl[0]['dec'] === 'Pilotage désactivé (interrupteur rouge)');
$m = setup(array('journal_on' => 0));
energyManager::runCycle(false);
check('JR3b journal détaillé décoché : aucun fichier', !is_file(journalDir() . '/' . date('Y-m-d') . '.jsonl'));

$m = setup();
if (!is_dir(dirname(journalDir()))) {
	mkdir(dirname(journalDir()), 0777, true);
}
journalWipe();
if (is_dir(journalDir())) {
	rmdir(journalDir());
}
file_put_contents(journalDir(), 'un fichier à la place du dossier');
$jrOk = true;
try {
	$r1 = energyManager::runCycle(false);
	$r2 = energyManager::runCycle(false);
	$jrOk = isset($r1['info']['decision'], $r2['info']['decision']);
} catch (Throwable $e) {
	$jrOk = false;
}
$jrMsg = array_values(array_filter(message::$lines, function ($l) { return strpos($l, 'Journal détaillé') !== false; }));
check('JR4 écriture impossible : le pilotage continue, sans erreur au journal Jeedom', $jrOk && count(errors()) === 0);
check('JR4b écriture impossible : une seule alerte par jour', count($jrMsg) === 1);
journalWipe();

$m = setup();
$c = new energyManagerCmd();
$c->setLogicalId('limit_set');
$c->setType('action');
$c->setEqLogic($m['main']);
$c->execute(array('message' => 'hoy;3000'));
$ev = array_values(array_filter(journalLines(), function ($l) { return isset($l['ev']) && $l['ev'] === 'action'; }));
check('JR5 clic sur une commande : ligne « action » avec la commande et la valeur', count($ev) === 1 && $ev[0]['cmd'] === 'limit_set' && $ev[0]['v'] === 'hoy;3000'
	&& $ev[0]['eq'] === (int) $m['main']->getId());

$m = setup();
$jrT = mktime(23, 59, 58, 12, 18, 2026);
energyManagerAudit::writeCycle(array('now' => $jrT), array(), array());
$cl = cycleLines('2026-12-18');
check('JR6 ligne rangée au jour de son horodatage, pas de l\'heure d\'écriture', count($cl) === 1 && $cl[0]['t'] === $jrT);

$m = setup();
energyManager::runCycle(false);
energyManager::runCycle(false);
$all = journalLines();
$cl = cycleLines();
$majCfg = function ($from, $to) use ($all) {
	$n = 0;
	foreach ($all as $i => $l) {
		if ($i >= $from && $i < $to && isset($l['ev'], $l['k']) && $l['ev'] === 'maj' && $l['k'] === 'cfg') {
			$n++;
		}
	}
	return $n;
};
$second = 0;
foreach ($all as $i => $l) {
	if ($i > 0 && !isset($l['ev'])) {
		$second = $i;
	}
}
check('JR7 valeurs des commandes externes à chaque ligne', count($cl) === 2 && isset($cl[0]['x'][cmd::human('Production')]) && $cl[0]['x'][cmd::human('Production')] == 2000
	&& array_key_exists(cmd::human('Limite Hoymiles'), $cl[0]['x']) === false);
check('JR7b mises à jour : écrites au 1er cycle, pas au 2e sans changement', $second > 0 && $majCfg(0, $second) === 1 && $majCfg($second, count($all)) === 0);

/* ---------- Instantané : configuration, équipements, commandes liées, état interne (v0.30) ---------- */
$m = setup(array('github_token' => 'ghp_test_secret', 'discord_webhook' => 'https://discord.com/api/webhooks/1/secret', 'discord_user_id' => '<@42>'));
$x = fullInstall($m);
energyManager::runCycle(false);
$ecsPower = $x['ecs']->getCmd('info', 'power');
if (is_object($ecsPower)) {
	$ecsPower->setIsHistorized(1);
}
$snap = energyManagerAudit::snapshot(time());
$sj = (string) json_encode($snap, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
check('SN1 jeton et URL du webhook absents ; le reste en clair (identifiant Discord)', $sj !== '' && strpos($sj, 'ghp_test_secret') === false
	&& strpos($sj, 'webhooks/1/secret') === false && $snap['reglages']['discord_webhook'] === 'masqué' && $snap['reglages']['discord_user_id'] === '<@42>'
	&& !array_key_exists('github_token', $snap['reglages']));
$infoJson = json_decode((string) file_get_contents(__DIR__ . '/../plugin_info/info.json'), true);
check('SN2 versions du plugin, de Jeedom et de PHP', $snap['versions']['plugin'] === $infoJson['version'] && $snap['versions']['php'] === PHP_VERSION
	&& $snap['versions']['jeedom'] === '4.4.0' && $snap['fuseau'] === date_default_timezone_get() && isset($snap['genere'], $snap['demon'], $snap['jeedom']));
$snEq = array();
foreach ($snap['equipements'] as $e) {
	$snEq[$e['nom']] = $e;
}
$snPow = array();
foreach (isset($snEq['Ballon']) ? $snEq['Ballon']['commandes'] : array() as $c) {
	if ($c['logicalId'] === 'power') {
		$snPow = $c;
	}
}
check('SN3 chaque équipement avec sa configuration et ses commandes', isset($snEq['Gestionnaire'], $snEq['Ballon'], $snEq['Radiateur'], $snEq['Voiture'], $snEq['Clim'])
	&& $snEq['Ballon']['type'] === 'ecs' && $snEq['Ballon']['configuration']['min_temp'] === 50 && count($snEq['Gestionnaire']['commandes']) > 5
	&& isset($snPow['historisee']) && $snPow['historisee'] === 1);
$snExt = array();
foreach ($snap['commandes_externes'] as $c) {
	$snExt[$c['nom']] = $c;
}
check('SN4 commandes liées : réglages (réseau), Solcast et split de la clim (par identifiant d\'équipement)',
	isset($snExt['[Test][Mock][Réseau]']) && $snExt['[Test][Mock][Réseau]']['valeur'] === 0 && in_array('cmd_grid', $snExt['[Test][Mock][Réseau]']['sources'], true)
	&& isset($snExt['[Test][Mock][Prévision J+0]']) && isset($snExt['[Test][Mock][Split consigne lue]']));
check('SN5 état interne : cache décodé, sans les horodatages d\'alerte', isset($snap['cache']['energyManager::mem']) && is_array($snap['cache']['energyManager::mem'])
	&& count(array_filter(array_keys($snap['cache']), function ($k) { return strpos($k, 'alert::') !== false; })) === 0);
@mkdir(dirname($cls, 4) . '/log', 0777, true);
file_put_contents(dirname($cls, 4) . '/log/energyManager', "[info] ligne du journal\n");
check('SN6 journal Jeedom du plugin lu tel quel', energyManagerAudit::jeedomLog() === "[info] ligne du journal\n");

/* ---------- Envoi vers GitHub : nuit, rattrapage, envoi immédiat, tâche Jeedom (v0.30) ---------- */
/**
 * Faux GitHub : dépôt privé, fichiers absents, dépôt accepté ; $_opt : 'repo' => code de la lecture du dépôt, 'public' => true,
 * 'put' => code du dépôt d'un fichier. $_calls garde chaque requête.
 */
function fakeGithub(array $_opt, array &$_calls) {
	return function ($method, $url, array $headers, $body) use ($_opt, &$_calls) {
		$_calls[] = array('method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body);
		if ($method === 'GET' && substr($url, -strlen('/repos/o/r')) === '/repos/o/r') {
			if (isset($_opt['repo'])) {
				return array('code' => $_opt['repo'], 'body' => '', 'error' => '');
			}
			return array('code' => 200, 'body' => json_encode(array('private' => empty($_opt['public']))), 'error' => '');
		}
		if ($method === 'GET') {
			return array('code' => 404, 'body' => '', 'error' => '');
		}
		return isset($_opt['put']) ? array('code' => $_opt['put'], 'body' => '', 'error' => '') : array('code' => 201, 'body' => '{}', 'error' => '');
	};
}
/** Chemins des fichiers déposés (PUT), dans l'ordre. */
function puts(array $_calls) {
	$out = array();
	foreach ($_calls as $c) {
		if ($c['method'] === 'PUT') {
			$out[] = substr($c['url'], strpos($c['url'], '/contents/') + strlen('/contents/'));
		}
	}
	return $out;
}
/** Contenu décompressé du fichier déposé à ce chemin. */
function putContent(array $_calls, $_path) {
	foreach ($_calls as $c) {
		if ($c['method'] === 'PUT' && substr($c['url'], -strlen($_path)) === $_path) {
			$b = json_decode((string) $c['body'], true);
			return (string) gzdecode(base64_decode($b['content']));
		}
	}
	return null;
}
function journalFile($_name, $_content = "{\"t\":1}\n") {
	if (!is_dir(journalDir())) {
		mkdir(journalDir(), 0777, true);
	}
	file_put_contents(journalDir() . '/' . $_name, $_content);
}
function sendAlerts() {
	return array_values(array_filter(message::$lines, function ($l) { return strpos($l, 'Envoi GitHub') !== false; }));
}
$ghCfg = array('github_on' => 1, 'github_repo' => 'o/r', 'github_token' => 'ghp_test_secret');
$ghNow = mktime(0, 5, 0, 12, 18, 2026);

$m = setup($ghCfg);
journalFile('2026-12-16.jsonl', "{\"t\":16}\n");
journalFile('2026-12-17.jsonl', "{\"t\":17}\n");
journalFile('2026-12-18.jsonl', "{\"t\":18}\n");
$calls = array();
energyManagerAudit::task($ghNow, fakeGithub(array(), $calls));
check('GH1 jours terminés compressés', is_file(journalDir() . '/2026-12-16.jsonl.gz') && is_file(journalDir() . '/2026-12-17.jsonl.gz')
	&& !is_file(journalDir() . '/2026-12-16.jsonl') && !is_file(journalDir() . '/2026-12-17.jsonl'));
check('GH1b envoi dans l\'ordre ; état et journal Jeedom avec le dernier jour', puts($calls) === array('2026/12/2026-12-16/journal.jsonl.gz', '2026/12/2026-12-17/journal.jsonl.gz',
	'2026/12/2026-12-17/etat.json.gz', '2026/12/2026-12-17/jeedom.log.gz'));
check('GH1c contenu du journal intact', putContent($calls, '2026-12-16/journal.jsonl.gz') === "{\"t\":16}\n");
check('GH1d dernier jour envoyé, heure du succès, pas d\'erreur', config::$d['github_last_day'] === '2026-12-17' && config::$d['github_last_ok'] === '2026-12-18 00:05'
	&& config::$d['github_last_err'] === '' && count(sendAlerts()) === 0);
check('GH2 jour en cours ni compressé ni envoyé', is_file(journalDir() . '/2026-12-18.jsonl') && !is_file(journalDir() . '/2026-12-18.jsonl.gz')
	&& count(array_filter(puts($calls), function ($p) { return strpos($p, '2026-12-18') !== false; })) === 0);
$calls = array();
energyManagerAudit::task($ghNow + 3600, fakeGithub(array(), $calls));
check('GH2b passage suivant : rien de nouveau, aucun dépôt', puts($calls) === array());

$m = setup(array('github_on' => 0));
journalFile('2026-12-10.jsonl.gz', gzencode('x'));
journalFile('2026-12-11.jsonl.gz', gzencode('x'));
journalFile('2026-12-17.jsonl');
$calls = array();
energyManagerAudit::task($ghNow, fakeGithub(array(), $calls));
check('GH3 purge : plus de 7 jours supprimés, le 7e gardé', !is_file(journalDir() . '/2026-12-10.jsonl.gz') && is_file(journalDir() . '/2026-12-11.jsonl.gz'));
check('GH7 envoi désactivé : aucune requête, compression faite quand même', count($calls) === 0 && is_file(journalDir() . '/2026-12-17.jsonl.gz'));

$m = setup($ghCfg);
journalFile('2026-12-17.jsonl');
$calls = array();
energyManagerAudit::task($ghNow, fakeGithub(array('public' => true), $calls));
check('GH4 dépôt public : rien d\'envoyé, erreur et alerte', puts($calls) === array() && strpos(config::$d['github_last_err'], 'dépôt public') === 0 && count(sendAlerts()) === 1);
energyManagerAudit::task($ghNow + 3600, fakeGithub(array('public' => true), $calls));
check('GH4b même jour : pas de deuxième alerte', count(sendAlerts()) === 1);

$m = setup($ghCfg);
journalFile('2026-12-17.jsonl');
$calls = array();
energyManagerAudit::task($ghNow, fakeGithub(array('repo' => 401), $calls));
check('GH5 jeton refusé : rien d\'envoyé, erreur exacte, une alerte', puts($calls) === array() && config::$d['github_last_err'] === 'jeton GitHub refusé ou expiré (401)' && count(sendAlerts()) === 1);

$m = setup($ghCfg);
journalFile('2026-12-16.jsonl');
journalFile('2026-12-17.jsonl');
$calls = array();
energyManagerAudit::task($ghNow, fakeGithub(array('put' => 500), $calls));
check('GH6 GitHub en panne : arrêt au premier échec, rien de marqué envoyé', count(puts($calls)) === 1 && (string) config::byKey('github_last_day', 'energyManager', '') === ''
	&& config::$d['github_last_err'] === 'GitHub a répondu 500');
$calls = array();
energyManagerAudit::task($ghNow + 3600, fakeGithub(array(), $calls));
check('GH6b GitHub rétabli : les deux jours rattrapés', in_array('2026/12/2026-12-16/journal.jsonl.gz', puts($calls), true) && in_array('2026/12/2026-12-17/journal.jsonl.gz', puts($calls), true)
	&& config::$d['github_last_day'] === '2026-12-17');

$m = setup($ghCfg);
journalFile('2026-12-17.jsonl');
journalFile('send.lock', '');
$lockH = fopen(journalDir() . '/send.lock', 'c');
flock($lockH, LOCK_EX);
$calls = array();
$sn = energyManagerAudit::sendNow($ghNow, fakeGithub(array(), $calls));
energyManagerAudit::task($ghNow, fakeGithub(array(), $calls));
check('GH8 envoi déjà en cours : refusé poliment, aucune requête', $sn['ok'] === false && $sn['text'] === 'Un envoi est déjà en cours, réessaie dans une minute.' && count($calls) === 0);
flock($lockH, LOCK_UN);
fclose($lockH);

$m = setup(array('github_repo' => 'https://github.com/o/r', 'github_token' => 'ghp_test_secret', 'github_last_day' => '2026-12-16',
	'discord_webhook' => 'https://discord.com/api/webhooks/1/secret'));
journalFile('2026-12-18.jsonl', "{\"t\":18}\n");
$calls = array();
$sn = energyManagerAudit::sendNow($ghNow, fakeGithub(array(), $calls));
check('GH9 envoi immédiat (sans l\'envoi quotidien coché) : dossier du jour en cours', $sn['ok'] === true && strpos($sn['text'], 'Envoyé à 00:05') === 0
	&& puts($calls) === array('2026/12/2026-12-18/journal.jsonl.gz', '2026/12/2026-12-18/etat.json.gz', '2026/12/2026-12-18/jeedom.log.gz')
	&& putContent($calls, '2026-12-18/journal.jsonl.gz') === "{\"t\":18}\n");
check('GH9b envoi immédiat : le dernier jour envoyé la nuit ne bouge pas', config::$d['github_last_day'] === '2026-12-16' && config::$d['github_last_ok'] === '2026-12-18 00:05');
$etat = (string) putContent($calls, '2026-12-18/etat.json.gz');
$leak = false;
foreach (array_merge(log::$lines, message::$lines, array((string) config::byKey('github_last_err', 'energyManager', ''), $etat)) as $l) {
	if (strpos($l, 'ghp_test_secret') !== false || strpos($l, 'webhooks/1/secret') !== false) {
		$leak = true;
	}
}
check('GH10 jeton et URL du webhook absents des journaux, messages, erreurs et de l\'état envoyé', !$leak && strpos($etat, '"reglages"') !== false);
$sn = energyManagerAudit::sendNow($ghNow, fakeGithub(array('repo' => 404), $calls));
check('GH10b envoi immédiat en échec : texte clair', $sn['ok'] === false && strpos($sn['text'], 'dépôt GitHub introuvable (404)') !== false);
$m = setup(array('github_token' => 'ghp_test_secret'));
$sn = energyManagerAudit::sendNow($ghNow, fakeGithub(array(), $calls));
check('GH10c envoi immédiat sans dépôt : on dit quoi renseigner', $sn['ok'] === false && strpos($sn['text'], 'dépôt') !== false);

$m = setup();
energyManagerAudit::ensureCron();
energyManagerAudit::ensureCron();
$jc = array_values(array_filter(cron::$all, function ($c) { return $c->class === 'energyManager' && $c->function === 'journalTask'; }));
check('GH11 tâche Jeedom unique, toutes les heures à hh:05', count($jc) === 1 && $jc[0]->schedule === '5 * * * *' && $jc[0]->enable === 1 && $jc[0]->deamon === 0
	&& method_exists('energyManager', 'journalTask'));
check('GH11b journal exclu des sauvegardes de Jeedom (déjà envoyé vers GitHub)', energyManager::backupExclude() === array('data/journal'));

$m = setup(array_merge($ghCfg, array('github_last_day' => '2026-12-16')));
journalFile('2026-12-17.jsonl');
$calls = array();
energyManagerAudit::task(mktime(13, 5, 0, 12, 18, 2026), fakeGithub(array('put' => 500), $calls));
$al = sendAlerts();
check('GH12 après midi, la veille toujours pas envoyée : une alerte', count($al) === 1 && strpos($al[0], 'la journée du 2026-12-17 n\'est pas encore envoyée') !== false);

$m = setup(array_merge($ghCfg, array('journal_on' => 0, 'github_last_day' => '2026-12-16')));
$calls = array();
energyManagerAudit::task($ghNow, fakeGithub(array(), $calls));
check('GH13 sans journal détaillé : la veille reçoit quand même l\'état et le journal Jeedom', puts($calls) === array('2026/12/2026-12-17/etat.json.gz', '2026/12/2026-12-17/jeedom.log.gz')
	&& config::$d['github_last_day'] === '2026-12-17');

/* ---------- Solcast : pas d'heures pour J+1 ; de minuit au premier rafraîchissement du matin (v0.30.1) ---------- */
/**
 * Équipement Solcast comme celui du plugin du market : heures du jour seulement (« Jour 0 entre 06h et 07h » … 20h-21h),
 * totaux J+0 et J+1, aucune commande « Jour 1 entre … ». Toutes les valeurs récupérées à $_collect.
 */
function realSolcast($_collect) {
	$sc = eqLogic::add(new eqLogic(), 'Solcast réel', array(), 'solcast');
	$sv = function ($n, $v) use ($sc, $_collect) {
		$c = cmd::make('SolcastR ' . $n . ' ' . $_collect, $v);
		$c->setName($n);
		$c->setEqLogic($sc);
		$c->collect = $_collect;
		return $c;
	};
	$sv('Prévision J+0', 8000);
	$sv('Prévision J+0 avec plus de nuages', 5000);
	$sv('Prévision J+1', 6000);
	$sv('Prévision J+1 avec plus de nuages', 2000);
	$sv('Prévision J+2', 4000);
	$sv('Prévision J+2 avec plus de nuages', 1000);
	$shape = array(9 => 500, 10 => 1500, 11 => 2500, 12 => 2500, 13 => 1000);
	for ($h = 6; $h < 21; $h++) {
		$sv(sprintf('Jour 0 entre %02dh et %02dh', $h, $h + 1), isset($shape[$h]) ? $shape[$h] : 0);
	}
	$sv('Erreur de récupération des données', 0);
	config::$d['solcast_eqlogic'] = $sc->getId();
}
$m = setup();
realSolcast(date('Y-m-d', strtotime('yesterday')) . ' 20:45:00');
class_exists('energyManagerCycle');
$fc = energyManagerCycle::readSolcast();
check('SC1 récupérée hier soir : le total J+1 devient celui du jour', is_array($fc) && abs((float) $fc['kwh'] - 6.0) < 1e-9 && abs((float) $fc['low_kwh'] - 2.0) < 1e-9);
check('SC1b heures du jour réparties selon la forme d\'hier (comme « demain » avant minuit)', is_array($fc['hourly']) && abs(array_sum($fc['hourly']) - 6.0) < 1e-6
	&& abs($fc['hourly'][11] - 1.875) < 1e-9 && abs($fc['hourly'][9] - 0.375) < 1e-9 && (float) $fc['hourly'][3] === 0.0);
check('SC1c pas d\'avertissement « prévision horaire ignorée »', count(array_filter(log::$lines, function ($l) { return strpos($l, 'prévision horaire ignorée') !== false; })) === 0);
check('SC1d le journal dit que les heures du jour sont estimées', count(array_filter(log::$lines, function ($l) { return strpos($l, 'heures du jour réparties selon la forme d\'hier') !== false; })) === 1);
check('SC1e demain : le total J+2 réparti selon la forme d\'hier', is_array($fc['tomorrow']) && abs((float) $fc['tomorrow']['kwh'] - 4.0) < 1e-9
	&& abs((float) $fc['tomorrow']['low_kwh'] - 1.0) < 1e-9 && abs(array_sum($fc['tomorrow']['hourly']) - 4.0) < 1e-6 && abs($fc['tomorrow']['hourly'][11] - 1.25) < 1e-9);
check('SC1f le journal donne aussi le total J+2', count(array_filter(log::$lines, function ($l) { return strpos($l, 'J+2 4 kWh') !== false; })) === 1);
$m = setup();
realSolcast(date('Y-m-d', strtotime('yesterday')) . ' 20:45:00');
foreach (cmd::byEqLogicId((int) config::$d['solcast_eqlogic']) as $c) {
	if (strpos($c->getName(), 'J+2') !== false) {
		$c->value = null;
	}
}
$fc = energyManagerCycle::readSolcast();
check('SC3 J+2 illisible : demain inconnu jusqu\'au rafraîchissement, le jour garde ses heures', $fc['tomorrow'] === null && is_array($fc['hourly']));
$m = setup();
realSolcast(date('Y-m-d') . ' 00:00:01');
$fc = energyManagerCycle::readSolcast();
check('SC2 récupérée aujourd\'hui : heures du jour telles quelles, demain (J+1, pas J+2) réparti selon la forme du jour', abs($fc['hourly'][11] - 2.5) < 1e-9 && abs((float) $fc['kwh'] - 8.0) < 1e-9
	&& is_array($fc['tomorrow']) && abs(array_sum($fc['tomorrow']['hourly']) - 6.0) < 1e-6 && abs($fc['tomorrow']['hourly'][11] - 1.875) < 1e-9);
/* ---------- Ballon : coupures extérieures répétées du relais (v0.30.3) ---------- */
$m = setup();
$x = fullInstall($m);
$eid = $x['ecs']->getId();
$tc = strtotime('today 14:40');
$tw = rm('ecsThermostatWatch');
$tw->setAccessible(true);
$eqsCut = function ($on, $water) use ($tc) {
	$eqs = energyManager::buildEquips($tc, 880, null);
	foreach ($eqs as $k => $e) { if ($e['type'] === 'ecs') { $eqs[$k]['is_on'] = $on; $eqs[$k]['water_temp'] = $water; } }
	return $eqs;
};
$x['ecs_p']->value = 2000;
$resC = array('actions' => array());
for ($i = 0; $i < 3; $i++) {
	cache::set('energyManager::last_order::' . $eid, json_encode(array('cmd' => 'on', 't' => $tc + 60 * $i)));
	$tw->invokeArgs(null, array($eqsCut(true, 57.0), $tc + 60 * $i, false, &$resC));
	$tw->invokeArgs(null, array($eqsCut(false, 57.0), $tc + 60 * $i + 20, false, &$resC));
	if ($i === 1) {
		check('CI1 deux coupures extérieures : le ballon n\'est pas encore marqué fini', (string) cache::byKey('energyManager::ecs_done::' . $eid)->getValue('') !== date('Ymd'));
	}
}
$ev = json_decode((string) cache::byKey('energyManager::ecs_events')->getValue(''), true);
$cutMsg = null;
foreach ((array) $ev as $e) { if (strpos($e['s'], 'ecs_cuts_' . $eid) === 0) { $cutMsg = $e; } }
check('CI2 trois coupures extérieures en 10 min, eau 57 °C : chauffe finie pour la journée (le plugin ne le rallume plus)', (string) cache::byKey('energyManager::ecs_done::' . $eid)->getValue('') === date('Ymd'));
check('CI3 message : coupé 3 fois par autre chose que le plugin, eau 57 °C, chauffe terminée', $cutMsg !== null && strpos($cutMsg['x'], '3 fois') !== false && strpos($cutMsg['x'], '57 °C') !== false && strpos($cutMsg['x'], 'terminée pour aujourd\'hui') !== false);

/* ---------- Étalonnage de la prévision normale (v0.30.3) ---------- */
$lines = array();
for ($i = 1; $i <= 6; $i++) {
	$lines[] = energyManagerBilan::format(array('day' => date('Ymd', time() - $i * 86400), 'hp' => 1, 'hc' => 1, 'exp' => 0, 'pv' => 6.0, 'hid' => 0, 'bin' => 0, 'bout' => 0, 'soc0' => null,
		'soc1' => null, 'cost' => null, 'ok' => 1, 'mode' => 'R', 'fc' => 10.0));
}
$m = setup(array('bilan_days' => implode('|', $lines)));
$x = fullInstall($m);
energyManager::runCycle(false);
$bv = json_decode((string) $m['main']->getCmd(null, 'bilan')->execCmd(), true);
check('LB4 6 jours à 60 % de Solcast : étalonnage 60 % publié avec son texte', abs($bv['prudence']['calib']['k'] - 0.6) < 1e-9 && strpos($bv['prudence']['calib']['text'], '60 %') !== false);
$pl = json_decode((string) $m['main']->getCmd(null, 'plan')->execCmd(), true);
check('LB4b demain : 10 kWh de Solcast annoncés à 6 kWh une fois étalonnés', is_array($pl) && strpos($pl['days'][1]['text'], 'Demain : 6 kWh de soleil prévus') === 0);

/* ---------- v0.31.0 : suivi des ordres (relais qui n'obéit pas) ---------- */
$evs = function ($kind) { return array_values(array_filter(journalLines(), function ($l) use ($kind) { return isset($l['ev']) && $l['ev'] === $kind; })); };
$m = setup();
$x = fullInstall($m);
$eid = $x['ecs']->getId();
$stc = cmd::make('Ballon état', 'on');
$x['ecs']->setConfiguration('cmd_state', cmd::human('Ballon état'));
cache::set('energyManager::ecs_done::' . $eid, date('Ymd')); // déjà chauffé : le moteur veut le couper à chaque cycle
$offs = function () use ($x) { return count($x['ecs_off']->calls); };
energyManager::runCycle(false);
energyManager::runCycle(false);
$cl = cycleLines();
$sts = array();
foreach ($cl as $l) { foreach ($l['ac'] as $a) { if ($a['ty'] === 'equip' && $a['id'] === $eid) { $sts[] = $a['s']; } } }
check('OI1 arrêt demandé à deux cycles de suite : un seul envoi, le second attend', $offs() === 1 && $sts === array('envoye', 'attente'));
$owk = 'energyManager::order_watch::' . $eid;
$w = json_decode((string) cache::byKey($owk)->getValue(''), true);
cache::set($owk, json_encode(array_merge($w, array('t0' => time() - 100, 'last' => time() - 60, 'n' => 2))));
message::$lines = array();
energyManager::runCycle(false);
$o = $evs('ordre');
check('OI2 troisième essai sans effet : noté « ignore » au journal', $offs() === 2 && count($o) === 1 && $o[0]['res'] === 'ignore' && $o[0]['eq'] === $eid && $o[0]['cmd'] === 'off' && $o[0]['n'] === 3);
$al = array_filter(array_map('strval', array_merge(message::$lines, log::$lines)), function ($l) { return strpos($l, 'n\'obéit pas') !== false; });
check('OI3 l\'utilisateur est prévenu', count($al) >= 1);
$nAl = count($al);
energyManager::runCycle(false);
$al = array_filter(array_map('strval', array_merge(message::$lines, log::$lines)), function ($l) { return strpos($l, 'n\'obéit pas') !== false; });
check('OI4 une seule fois par panne', count($al) === $nAl);
$stc->value = 'off';
energyManager::runCycle(false);
$o = $evs('ordre');
check('OI5 le relais obéit enfin : noté avec son délai', count($o) === 2 && $o[1]['res'] === 'obei' && $o[1]['s'] >= 100);
$stc->value = 'on';
cache::set('energyManager::last_order::' . $eid, json_encode(array('cmd' => 'off', 't' => time() - 300)));
energyManager::runCycle(false);
$ex = $evs('externe');
check('OI6 rallumé par autre chose que le plugin : changement extérieur noté', count($ex) === 1 && $ex[0]['eq'] === $eid && $ex[0]['cmd'] === 'on');
$m = setup();
$x = fullInstall($m);
cache::set('energyManager::ecs_done::' . $x['ecs']->getId(), date('Ymd'));
$x['ecs_p']->value = 2000;
energyManager::runCycle(false);
energyManager::runCycle(false);
check('OI7 sans commande d\'état : comportement d\'avant (l\'ordre est répété)', count($x['ecs_off']->calls) === 2);

/* ---------- v0.31.0 : mesure manquante pendant quelques secondes ---------- */
$m = setup();
fullInstall($m);
energyManager::runCycle(false);
$m['pv']->value = null;
$r = energyManager::runCycle(false);
$cl = cycleLines();
check('MM1 production illisible un cycle : dernière valeur reprise, pilotage maintenu', strpos($r['info']['decision'], 'Sécurité') === false && end($cl)['m']['pv'] == 2000 && end($cl)['rep'] === array('cmd_pv') && end($cl)['st'] === array());
$lg = new ReflectionProperty('energyManagerCycle', '_lastGood');
$lg->setAccessible(true);
$v = $lg->getValue();
$v['cmd_pv']['t'] -= 60;
$lg->setValue(null, $v);
$r = energyManager::runCycle(false);
check('MM2 illisible depuis plus de 30 s : plus aucun pilotage, comme avant', strpos($r['info']['decision'], 'Sécurité') === 0);

/* ---------- v0.31.0 : journal plus riche et plus léger ---------- */
$m = setup(array('journal_cmds' => '#[Banc][Test][Extra]#'));
fullInstall($m);
$extra = cmd::make('Extra', 42);
config::$d['journal_cmds'] = cmd::human('Extra');
energyManager::runCycle(false);
energyManager::runCycle(false);
$cl = cycleLines();
$maj = array();
foreach ($evs('maj') as $l) { $maj[$l['k']][] = $l['v']; }
check('JX1 âge de chaque mesure', array_keys($cl[0]['age']) === array('grid', 'pv', 'soc', 'batt', 'house') && $cl[0]['age']['pv'] !== null);
check('JX2 description des équipements : une fois par jour, plus à chaque cycle', count($maj['equips']) === 1 && !isset($cl[1]['eq'][0]['name']) && isset(reset($maj['equips'][0])['name']));
check('JX3 prévision Solcast brute, à côté de la prévision étalonnée', isset($maj['forecast_raw'][0]['hourly']) && abs($maj['forecast_raw'][0]['kwh'] - 10.0) < 1e-9);
check('JX4 commandes ajoutées par l\'utilisateur : leur valeur est dans chaque ligne', $cl[0]['x'][cmd::human('Extra')] == 42);

/* ---------- v0.31.0 : étalonnage heure par heure ---------- */
$m = setup();
fullInstall($m);
energyManager::runCycle(false);
$sh = json_decode((string) cache::byKey('energyManager::sun_hours')->getValue(''), true);
check('SH1 soleil réel suivi heure par heure', is_array($sh) && $sh['day'] === date('Ymd') && count($sh['wh']) === 24);
$yd = date('Ymd', strtotime('yesterday'));
$full = array('day' => $yd, 't' => time() - 86400, 'wh' => array_fill(0, 24, 500.0), 's' => array_fill(0, 24, 3600), 'fc' => array_fill(0, 24, 1.0));
cache::set('energyManager::sun_hours', json_encode($full));
energyManager::runCycle(false);
$rows = energyManagerBilan::hoursParse((string) config::$d['solar_hours']);
check('SH2 la veille terminée est mémorisée', count($rows) === 1 && $rows[0]['day'] === $yd && $rows[0]['pv'][12] == 0.5);
$txt = '';
for ($i = 1; $i <= 6; $i++) {
	$pvh = array_fill(0, 24, 0.0); $fch = array_fill(0, 24, 0.0);
	for ($h = 8; $h < 18; $h++) { $fch[$h] = 1.0; $pvh[$h] = ($h < 13) ? 0.9 : 0.5; }
	$txt = energyManagerBilan::hoursAdd($txt, array('day' => date('Ymd', time() - $i * 86400), 'pv' => $pvh, 'fc' => $fch));
}
$m = setup(array('solar_hours' => $txt));
fullInstall($m);
energyManager::runCycle(false);
$maj = array();
foreach ($evs('maj') as $l) { $maj[$l['k']][] = $l['v']; }
$fh = $maj['forecast_hourly'][0];
check('SH3 prévision du matin peu réduite, celle de l\'après-midi beaucoup', $fh[10] > 0.85 && $fh[15] < 0.65);
$bv = json_decode((string) $m['main']->getCmd(null, 'bilan')->execCmd(), true);
check('SH4 l\'onglet Bilan le dit', strpos($bv['prudence']['calib']['text'], 'heure par heure') !== false);

/* ---------- v0.31.0 : plancher de la période grise ---------- */
$m = setup();
check('GI1 plancher par défaut : 35 %', energyManager::engineConfig()['grey_floor'] == 35);
config::$d['grey_floor'] = '100';
check('GI2 réglable (100 = garde totale)', energyManager::engineConfig()['grey_floor'] == 100);

/* ---------- v0.31.0 : une alerte « une fois par jour » n'est écrite qu'une fois au journal ---------- */
$m = setup();
energyManager::runCycle(false);
$ha = rm('handleAlerts');
$ha->setAccessible(true);
$one = array(array('key' => 'essai_unique', 'level' => 'warning', 'message' => 'x', 'once' => true), array('key' => 'autre', 'level' => 'warning', 'message' => 'y'));
$a1 = $ha->invoke(null, $one, time());
$a2 = $ha->invoke(null, $one, time());
check('AU1 premier passage : les deux ; ensuite, seulement celle qui peut se répéter', count($a1) === 2 && count($a2) === 1 && $a2[0]['key'] === 'autre');

/* ---------- v0.31.1 : prévision recalée en cours de journée ---------- */
$m = setup();
fullInstall($m);
$hNow = (int) date('G');
$past = array_values(array_filter(range(8, 17), function ($h) use ($hNow) { return $h < $hNow; }));
$wh = array_fill(0, 24, 0.0);
foreach ($past as $h) { $wh[$h] = 3000.0; }
cache::set('energyManager::sun_hours', json_encode(array('day' => date('Ymd'), 't' => time(), 'wh' => $wh, 's' => array_fill(0, 24, 3600), 'fc' => null)));
energyManager::runCycle(false);
$maj = array();
foreach ($evs('maj') as $l) { $maj[$l['k']][] = $l['v']; }
$x = isset($maj['forecast_rebase'][0]) ? $maj['forecast_rebase'][0] : null;
check('RB1 le journal donne le rapport appliqué (ou rien avant la première heure de soleil finie)', array_key_exists('forecast_rebase', $maj) && (count($past) ? ($x > 1.3) : ($x === null)));
check('RB2 la prévision brute n\'est pas touchée', abs($maj['forecast_raw'][0]['kwh'] - 10.0) < 1e-9);


echo PHP_EOL . ($fail === 0 ? 'Tous les tests passent.' : $fail . ' test(s) en échec.') . PHP_EOL;
exit($fail === 0 ? 0 : 1);
