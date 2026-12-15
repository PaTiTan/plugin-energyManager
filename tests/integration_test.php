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
register_shutdown_function(function () use ($root) {
	$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
	foreach ($it as $f) {
		$f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
	}
	rmdir($root);
});
require $cls . '/energyManager.class.php';

$R = new ReflectionClass('energyManager');
function call($_m, ...$_a) {
	global $R;
	$f = $R->getMethod($_m);
	$f->setAccessible(true);
	return $f->invoke(null, ...$_a);
}

/** Installation type : gestionnaire, mesures fraîches, limites pilotables avec retour, mode réel. */
function setup(array $_cfg = array()) {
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

/* ---------- 0. Un cycle complet sans erreur ---------- */
$m = setup();
$r = energyManager::runCycle(false);
check('I0 cycle complet : décision rendue', is_array($r) && isset($r['info']['decision']) && $r['info']['decision'] !== '');
check('I0 cycle complet : aucune erreur au journal', count(errors()) === 0);
foreach (errors() as $l) {
	echo '       ', $l, PHP_EOL;
}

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
	public function getCmd($_type = null, $_logicalId = null) {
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

echo PHP_EOL . ($fail === 0 ? 'Tous les tests passent.' : $fail . ' test(s) en échec.') . PHP_EOL;
exit($fail === 0 ? 0 : 1);
