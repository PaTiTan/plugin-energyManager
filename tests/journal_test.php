<?php
/**
 * Tests des règles du journal détaillé (sans Jeedom) : lignes de cycle, lignes de mise à jour, jours à envoyer, purge,
 * chemins dans le dépôt, clés d'accès retirées, références de commandes, clés de cache.
 * Lancer :  php tests/journal_test.php
 */
date_default_timezone_set('Europe/Paris');
error_reporting(E_ALL);
require_once __DIR__ . '/../core/class/energyManagerJournal.class.php';

$fail = 0;
function check($name, $cond) {
	global $fail;
	echo ($cond ? '[ OK ] ' : '[FAIL] ') . $name . PHP_EOL;
	if (!$cond) {
		$fail++;
	}
}
// avertissements et notices PHP comptés comme des échecs : le démon écrit une ligne toutes les 10 s
set_error_handler(function ($no, $str, $file, $line) {
	global $fail;
	echo '[FAIL] PHP ' . $no . ' : ' . $str . ' (' . basename($file) . ':' . $line . ')' . PHP_EOL;
	$fail++;
	return true;
});

$J = 'energyManagerJournal';
$T = mktime(14, 30, 0, 12, 18, 2026);

/* ---------- Ligne de cycle ---------- */
$state = array(
	'now' => $T, 'grid' => -123.6, 'pv' => 2000.4, 'batt' => null, 'soc' => 61.25, 'house' => 800,
	'stale' => array('cmd_batt'), 'hc' => true, 'vacation' => false,
	'inv_limit' => 4000.0, 'hoy_limit' => 7600.0, 'charge_limit' => 3680.0,
	'caps' => array('hoy' => 3000.0, 'charge' => null, 'inv' => null),
	'forecast_kwh' => 12.346, 'forecast_low_kwh' => 8.0, 'prudence' => null,
	'all_equips' => array(),
);
$result = array(
	'info' => array('decision' => 'Surplus : ballon ON', 'charge_level' => array('level' => 'medium')),
	'actions' => array(array('type' => 'equip', 'id' => 12, 'cmd' => 'on', 'reason' => 'surplus 2400 W')),
	'alerts' => array(array('key' => 'stale', 'level' => 'critical', 'message' => 'Donnée obsolète')),
	'mem' => array('draw_since' => 5),
);
$meta = array('ms' => 42, 'sim' => false, 'active' => true, 'sent' => array('envoye'), 'ko' => array('Plan'), 'charge_choice' => 'low',
	'ext' => array('#[A][B][C]#' => 21.5));
$l = $J::cycleLine($state, $result, $meta);
check('J1 en-tête : heure, durée, réel, pilotage actif, hors vacances, heure creuse',
	$l['t'] === $T && $l['ms'] === 42 && $l['sim'] === 0 && $l['act'] === 1 && $l['vac'] === 0 && $l['hc'] === 1);
check('J1b mesures brutes, sans arrondi', $l['m'] === array('grid' => -123.6, 'pv' => 2000.4, 'batt' => null, 'soc' => 61.25, 'house' => 800));
check('J1c limites, plafonds, curseur de charge, prévision',
	$l['lim'] === array('inv' => 4000.0, 'hoy' => 7600.0, 'charge' => 3680.0)
	&& $l['cap'] === array('hoy' => 3000.0, 'charge' => null, 'inv' => null)
	&& $l['chg'] === array('c' => 'low', 'a' => 'medium')
	&& $l['fc'] === array('kwh' => 12.346, 'low' => 8.0, 'pru' => null));
check('J1d décision, information du moteur (sans la décision), mémoire, valeurs externes',
	$l['dec'] === 'Surplus : ballon ON' && $l['inf'] === array('charge_level' => array('level' => 'medium'))
	&& $l['mem'] === array('draw_since' => 5) && $l['x'] === array('#[A][B][C]#' => 21.5));
check('J1e actions avec leur sort, alertes, étapes en échec, mesures périmées',
	$l['ac'] === array(array('ty' => 'equip', 'id' => 12, 'c' => 'on', 'v' => null, 'r' => 'surplus 2400 W', 's' => 'envoye', 'k' => 'EQ_SURPLUS'))
	&& $l['al'] === array(array('k' => 'stale', 'l' => 'critical', 'm' => 'Donnée obsolète'))
	&& $l['ko'] === array('Plan') && $l['st'] === array('cmd_batt'));

$eqs = array(
	array('id' => 5, 'type' => 'clim', 'name' => 'Clim', 'is_on' => true, 'power_real' => 850.4, 'piloted' => true, 'mode' => 'auto', 'setpoint' => 21.5, 'room_temp' => 19.04),
	array('id' => 7, 'type' => 'ecs', 'name' => 'Ballon', 'is_on' => false, 'power_real' => null, 'piloted' => false, 'mode' => 'auto', 'water_temp' => 52.36, 'need_kwh' => 1.234),
);
$l2 = $J::cycleLine(array('now' => $T, 'all_equips' => $eqs), array(), array());
check('J2 équipements : tout ce qui bouge, sans arrondi ; la description n\'est plus répétée à chaque cycle', $l2['eq'] === array(
	array('id' => 5, 'is_on' => true, 'power_real' => 850.4, 'piloted' => true, 'mode' => 'auto', 'setpoint' => 21.5, 'room_temp' => 19.04),
	array('id' => 7, 'is_on' => false, 'power_real' => null, 'piloted' => false, 'mode' => 'auto', 'water_temp' => 52.36, 'need_kwh' => 1.234)));
check('J2b description des équipements : écrite à part, par identifiant', $J::equipStatic($eqs) === array(5 => array('type' => 'clim', 'name' => 'Clim'), 7 => array('type' => 'ecs', 'name' => 'Ballon')));

$la = $J::cycleLine(array('now' => $T, 'ages' => array('pv' => 12, 'grid' => 0), 'bridged' => array('cmd_pv'), 'sun' => array('el' => 18.2, 'az' => 170.1, 'clr' => 4100)), array(
	'actions' => array(array('type' => 'hoymiles', 'value' => 800, 'reason' => 'injection 800 W (batterie pleine) : limitation à 800 W'))), array());
check('J2c âge des mesures, mesures reprises, position du soleil', $la['age'] === array('pv' => 12, 'grid' => 0) && $la['rep'] === array('cmd_pv') && $la['sun']['az'] === 170.1);
check('J2d code court de chaque ordre', $la['ac'][0]['k'] === 'HOY_BAISSE_PLEINE');
$codes = array(
	array('hoymiles', 'soutirage EDF de 300 W : limite remise au maximum', 'HOY_MAX_SOUTIRAGE'),
	array('hoymiles', 'injection 400 W (la batterie charge déjà au maximum depuis 130 s) : limitation à 4400 W', 'HOY_BAISSE_CHARGE_MAX'),
	array('hoymiles', 'injection 400 W (la batterie ne prend pas ce surplus depuis 240 s) : limitation à 800 W', 'HOY_BAISSE_BATT_MUETTE'),
	array('inv_limit', 'période grise : la batterie ne tiendrait pas la nuit', 'OND_GRISE'), array('inv_limit', 'vacances : batterie au plancher de 35 %', 'OND_VACANCES'),
	array('equip', 'soutirage EDF de 1200 W : délestage', 'EQ_DELESTAGE'), array('equip', 'surplus 2400 W ≥ 2200 W (prioritaire sur la batterie) : x', 'EQ_SURPLUS'),
	array('equip', 'heure creuse de l\'après-midi, soleil insuffisant', 'EQ_HEURE_CREUSE'), array('equip', 'raison jamais vue', 'AUTRE'));
$badC = array();
foreach ($codes as $c) { if ($J::code($c[0], $c[1]) !== $c[2]) { $badC[] = $c[2] . '=' . $J::code($c[0], $c[1]); } }
check('J2e codes des raisons' . ($badC ? ' : ' . implode(', ', $badC) : ''), $badC === array());

$l3 = $J::cycleLine(array('now' => $T), array(), array());
check('J3 état et résultat presque vides : champs vides, aucun avertissement',
	$l3['dec'] === '' && $l3['ac'] === array() && $l3['al'] === array() && $l3['m']['grid'] === null && $l3['inf'] === array()
	&& $l3['mem'] === array() && $l3['x'] === array() && $l3['ms'] === 0 && $l3['sim'] === 0 && $l3['act'] === 0 && $l3['chg'] === array('c' => '', 'a' => null));

/* ---------- Ligne d'événement et encodage ---------- */
check('J4 ligne d\'événement', $J::eventLine($T, 'action', array('eq' => 3, 'cmd' => 'limit_set', 'v' => 'hoy;3000'))
	=== array('t' => $T, 'ev' => 'action', 'eq' => 3, 'cmd' => 'limit_set', 'v' => 'hoy;3000'));

$enc = $J::encode($l);
check('J5 une ligne JSON terminée par un retour à la ligne, sans autre retour', substr($enc, -1) === "\n" && substr_count($enc, "\n") === 1);
check('J5b relue à l\'identique, accents écrits tels quels', json_decode($enc, true) === $l && strpos($enc, 'Donnée') !== false);
$bad = $J::cycleLine(array('now' => $T), array('info' => array('decision' => "Chauffe \xC3 coupée")), array());
$encBad = $J::encode($bad);
$back = json_decode($encBad, true);
check('J5c UTF-8 invalide : ligne quand même écrite, caractère de remplacement', $encBad !== '' && is_array($back) && strpos($back['dec'], "\u{FFFD}") !== false);
$multi = $J::encode(array('t' => $T, 'v' => "deux\nlignes"));
check('J5d retour à la ligne dans une valeur : échappé, une seule ligne', substr_count($multi, "\n") === 1);

/* ---------- Jours ---------- */
check('J6 jour local de l\'horodatage', $J::dayOf(mktime(23, 59, 59, 12, 18, 2026)) === '2026-12-18' && $J::dayOf(mktime(0, 0, 0, 12, 19, 2026)) === '2026-12-19');
check('J7 jours à envoyer : après le dernier envoyé, avant aujourd\'hui, triés, sans doublon',
	$J::daysToSend(array('2026-12-15', '2026-12-17', '2026-12-16', '2026-12-18', '2026-12-17'), '2026-12-15', '2026-12-18') === array('2026-12-16', '2026-12-17'));
check('J7b aucun envoi encore : tous les jours terminés', $J::daysToSend(array('2026-12-17', '2026-12-15', '2026-12-16', '2026-12-18'), '', '2026-12-18') === array('2026-12-15', '2026-12-16', '2026-12-17'));
check('J8 purge : plus de 7 jours avant aujourd\'hui', $J::toPurge(array('2026-12-10', '2026-12-11', '2026-12-17', '2026-12-18'), '2026-12-18') === array('2026-12-10'));
check('J8b purge au passage d\'un mois', $J::toPurge(array('2026-11-30', '2026-12-01'), '2026-12-08') === array('2026-11-30'));
check('J9 chemin dans le dépôt', $J::repoPath('2026-12-18', 'journal.jsonl.gz') === '2026/12/2026-12-18/journal.jsonl.gz');

/* ---------- Clés d'accès ---------- */
$mk = $J::mask(array('github_token' => 'ghp_x', 'api' => 'crypt:x', 'discord_webhook' => 'https://discord.com/api/webhooks/1/abc', 'discord_user_id' => '<@123>', 'cmd_grid' => '#[A][B][C]#'));
check('J10 jeton retiré, URL du webhook masquée, le reste en clair',
	!array_key_exists('github_token', $mk) && !array_key_exists('api', $mk) && $mk['discord_webhook'] === 'masqué' && $mk['discord_user_id'] === '<@123>' && $mk['cmd_grid'] === '#[A][B][C]#');
check('J10b webhook donné par une commande Jeedom : gardé', $J::mask(array('discord_webhook' => '#[Com][Discord][Envoi]#'))['discord_webhook'] === '#[Com][Discord][Envoi]#');

/* ---------- Références de commandes ---------- */
check('J11 références #…# trouvées partout, uniques, dans l\'ordre',
	$J::cmdRefs(array('a' => '#[X][Y][Z]#', 'b' => array('c' => 'texte #12# et #[P][Q][R]#', 'e' => '#[X][Y][Z]#'), 'd' => 5)) === array('#[X][Y][Z]#', '#12#', '#[P][Q][R]#'));

/* ---------- Clés de cache ---------- */
$keys = $J::cacheKeys(array(7));
$noAlert = true;
foreach ($keys as $k) {
	if (strpos($k, 'alert::') !== false) {
		$noAlert = false;
	}
}
check('J12 clés de cache : fixes, par équipement, par limite ; jamais les horodatages d\'alerte',
	in_array('energyManager::dialog', $keys, true) && in_array('energyManager::ecs_done::7', $keys, true)
	&& in_array('energyManager::pending::hoy', $keys, true) && in_array('energyManager::last_sent::charge', $keys, true) && $noAlert);

check('J13 taille maximale d\'un fichier envoyé : 50 Mo', $J::tooBig(52428800) === false && $J::tooBig(52428801) === true);

/* ---------- Lignes de mise à jour ---------- */
$c1 = $J::changes(array('plan' => 'A', 'cfg' => array(1)), array(), '2026-12-18');
check('J14 premier passage : tout est écrit', $c1['lines'] === array('plan' => 'A', 'cfg' => array(1)) && $c1['store']['d'] === '2026-12-18');
$c2 = $J::changes(array('plan' => 'A', 'cfg' => array(1)), $c1['store'], '2026-12-18');
check('J14b rien de changé : rien d\'écrit', $c2['lines'] === array());
$c3 = $J::changes(array('plan' => 'B', 'cfg' => array(1)), $c2['store'], '2026-12-18');
check('J14c une valeur change : elle seule', $c3['lines'] === array('plan' => 'B'));
$c4 = $J::changes(array('plan' => 'B', 'cfg' => array(1)), $c3['store'], '2026-12-19');
check('J14d nouveau jour : tout est réécrit (chaque fichier se suffit)', $c4['lines'] === array('plan' => 'B', 'cfg' => array(1)));
$c5 = $J::changes(array('plan' => 'B'), array('d' => '2026-12-18', 's' => 'illisible'), '2026-12-18');
check('J14e mémoire illisible : tout est réécrit', $c5['lines'] === array('plan' => 'B'));

echo PHP_EOL . ($fail === 0 ? 'Tous les tests passent.' : $fail . ' test(s) en échec.') . PHP_EOL;
exit($fail === 0 ? 0 : 1);
