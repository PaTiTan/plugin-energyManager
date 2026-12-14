<?php
/**
 * Tests de la fenêtre de dialogue (sans Jeedom) : messages, explications, bilan, imprévus, limites Discord.
 * Lancer :  php tests/dialog_test.php
 */
require_once __DIR__ . '/../core/class/energyManagerDialog.class.php';

$fail = 0;
function check($name, $cond) {
	global $fail;
	echo ($cond ? '[ OK ] ' : '[FAIL] ') . $name . PHP_EOL;
	if (!$cond) {
		$fail++;
	}
}

$D = 'energyManagerDialog';
$now = mktime(10, 0, 0, 6, 15, 2026);

/* ---------- 1. Magasin de messages ---------- */
$st = $D::emptyStore();
$st = $D::add($st, $now, 'plan', 'plan', 'Premier');
$st = $D::add($st, $now + 5, 'expl', 'charge', 'Second');
check('D1 identifiants croissants, le plus récent en tête, non lu', $st['msgs'][0]['id'] === 2 && $st['msgs'][1]['id'] === 1 && $st['msgs'][0]['x'] === 'Second' && $st['msgs'][0]['r'] === 0);

$st = $D::emptyStore();
$st = $D::add($st, $now, 'expl', 'charge', 'A', 3600);
$st = $D::add($st, $now + 1800, 'expl', 'charge', 'B', 3600);
$n1 = count($st['msgs']);
$st = $D::add($st, $now + 3601, 'expl', 'charge', 'C', 3600);
$st = $D::add($st, $now + 3611, 'expl', 'grey', 'D', 3600);
check('D2 au plus un message par sujet et par heure', $n1 === 1 && count($st['msgs']) === 3 && $st['msgs'][1]['x'] === 'C');

$st = $D::emptyStore();
$st = $D::add($st, $now - 8 * 86400, 'plan', 'plan', 'Vieux');
$st = $D::add($st, $now, 'plan', 'plan', 'Neuf');
$old = count($st['msgs']);
for ($i = 0; $i < 60; $i++) {
	$st = $D::add($st, $now + $i, 'expl', 's' . $i, 'm' . $i);
}
check('D3 plus de 7 jours supprimés, 50 au plus, les plus récents', $old === 1 && count($st['msgs']) === 50 && $st['msgs'][0]['x'] === 'm59' && $st['msgs'][49]['x'] === 'm10');

$st = $D::emptyStore();
$st = $D::add($st, $now, 'plan', 'plan', 'a');
$st = $D::add($st, $now + 100, 'expl', 'charge', 'b');
$st = $D::markRead($st, $now + 50);
check('D4 lus jusqu\'à l\'heure donnée seulement', $st['msgs'][1]['r'] === 1 && $st['msgs'][0]['r'] === 0 && $D::unread($st, $now + 200) === 1);

$st = $D::emptyStore();
$st = $D::add($st, $now, 'question', 'q1', 'Texte ?', 0, array('until' => $now + 3600, 'def' => 'je fais comme d’habitude'));
$st = $D::markRead($st, $now + 10);
check('D5 une question en attente reste comptée après lecture', $D::unread($st, $now + 20) === 1 && $st['msgs'][0]['q']['a'] === null);

$r = $D::answer($st, 1, 'oui', $now + 10);
$r2 = $D::answer($r['store'], 1, 'NON', $now + 20);
check('D6 réponse OUI enregistrée, seconde réponse refusée', $r['ok'] && $r['store']['msgs'][0]['q']['a'] === 'OUI' && $D::unread($r['store'], $now + 30) === 0 && !$r2['ok'] && $r2['why'] !== '');

$late = $D::answer($st, 1, 'OUI', $now + 3601);
$unknown = $D::answer($st, 99, 'OUI', $now);
$st2 = $D::add($st, $now, 'plan', 'plan', 'pas une question');
$notQ = $D::answer($st2, 2, 'OUI', $now);
check('D7 refus : après l\'heure limite, id inconnu, pas une question', !$late['ok'] && !$unknown['ok'] && !$notQ['ok']);

check('D8 lecture des réponses', $D::parseReply('12;OUI') === array(12, 'OUI') && $D::parseReply(' 7 ; non ') === array(7, 'NON')
	&& $D::parseReply('x;OUI') === null && $D::parseReply('12;PEUT-ÊTRE') === null && $D::parseReply('') === null);

$l1 = $D::load('{cassé');
$l2 = $D::load(null);
$l3 = $D::load(json_encode(array('seq' => 3)));
check('D9 cache illisible : magasin vide ; clés manquantes complétées', $l1 === $D::emptyStore() && $l2 === $D::emptyStore()
	&& $l3['seq'] === 3 && $l3['msgs'] === array() && isset($l3['discord']['queue']));

$st = $D::emptyStore();
$st = $D::add($st, $now, 'imprevu', 'conso', '<b>"x"</b> l\'eau');
$st = $D::add($st, $now + 1, 'question', 'q1', 'Q ?', 0, array('until' => $now + 3600, 'def' => 'd'));
$v = $D::view($st, $now + 2);
$js = json_encode($v, JSON_UNESCAPED_UNICODE);
check('D10 vue : non lus, ordre, q sur les questions seulement, JSON valide', $v['v'] === 1 && $v['unread'] === 2 && $v['msgs'][0]['k'] === 'question'
	&& isset($v['msgs'][0]['q']) && !isset($v['msgs'][1]['q']) && $js !== false && json_decode($js, true)['msgs'][1]['x'] === '<b>"x"</b> l\'eau');

$st = $D::emptyStore();
$a = $D::doneToday($st, 'plan', $now);
$st = $D::setDone($st, 'plan', $now);
check('D11 une fois par jour', !$a && $D::doneToday($st, 'plan', $now + 3600) && !$D::doneToday($st, 'plan', $now + 86400));

check('D12 kWh à la française', $D::kwh(3.04) === '3' && $D::kwh(2.66) === '2,7' && $D::kwh(0) === '0');

/* ---------- 2. Explications des décisions ---------- */
$base = array('charge' => array('level' => 'low', 'why' => 'faible (1000 W) : choix de l\'utilisateur'), 'grey' => 0, 'grey_proj' => null, 'reserve' => 50,
	'inv_edf' => false, 'loan' => array(), 'loan_why' => '', 'cut' => array(), 'cut_why' => '', 'sim' => false);
$cur = function ($over) use ($base) { return array_merge($base, $over); };
$e = $D::events(array(), $base);
check('E1 premier appel : rien, état gardé', $e['events'] === array() && $e['prev'] !== array());
$p0 = $e['prev'];

$e = $D::events($p0, $cur(array('charge' => array('level' => 'medium', 'why' => 'nuages prévus à 15 h, la réserve de nuit manquerait'))));
$up = $e['events'];
$e2 = $D::events($e['prev'], $cur(array('charge' => array('level' => 'low', 'why' => 'faible suffit de nouveau'))));
check('E2 charge montée puis redescendue', count($up) === 1 && $up[0]['s'] === 'charge'
	&& strpos($up[0]['x'], 'Charge de la batterie montée sur « moyenne » : ') === 0 && substr($up[0]['x'], -strlen('la réserve de nuit manquerait.')) === 'la réserve de nuit manquerait.'
	&& count($e2['events']) === 1 && strpos($e2['events'][0]['x'], 'redescendue sur « faible »') !== false);

$e = $D::events($p0, $cur(array('grey' => 1, 'grey_proj' => 38)));
$e2 = $D::events($e['prev'], $cur(array('grey' => 0, 'grey_proj' => 57)));
check('E3 période grise : entrée et sortie', count($e['events']) === 1 && $e['events'][0]['s'] === 'grey' && strpos($e['events'][0]['x'], 'Période grise') === 0
	&& strpos($e['events'][0]['x'], '38 %') !== false && strpos($e['events'][0]['x'], '50 %') !== false
	&& count($e2['events']) === 1 && strpos($e2['events'][0]['x'], 'Fin de la période grise') === 0);

$e = $D::events($p0, $cur(array('inv_edf' => true)));
$e2 = $D::events($e['prev'], $cur(array('inv_edf' => false)));
check('E4 chauffe EDF : explication au début seulement', count($e['events']) === 1 && $e['events'][0]['s'] === 'inv_edf'
	&& strpos($e['events'][0]['x'], 'Chauffe EDF du ballon : onduleur à 0 W') === 0 && $e2['events'] === array());

$why = 'prêt accordé : 3,2 kWh de soleil perdus sinon d\'ici ce soir';
$e = $D::events($p0, $cur(array('loan' => array('Radiateur 1'), 'loan_why' => $why)));
$e2 = $D::events($e['prev'], $cur(array('loan' => array('Radiateur 1'), 'loan_why' => $why)));
check('E5 prêt de la batterie : une fois au début', count($e['events']) === 1 && $e['events'][0]['s'] === 'loan'
	&& strpos($e['events'][0]['x'], 'Radiateur 1') !== false && strpos($e['events'][0]['x'], $why) !== false && $e2['events'] === array());

$cut = array(3 => array('name' => 'Radiateur 1', 'draw' => 640));
$cw = 'prêt refusé : la nuit ne serait plus couverte (SOC projeté 41 % < réserve 50 %)';
$e = $D::events($p0, $cur(array('cut' => $cut, 'cut_why' => $cw)));
$e2 = $D::events($e['prev'], $cur(array('cut' => $cut, 'cut_why' => $cw)));
check('E6 coupure pour décharge : une fois par coupure', count($e['events']) === 1 && $e['events'][0]['s'] === 'cut_3'
	&& strpos($e['events'][0]['x'], 'Radiateur 1 coupé : la batterie se déchargeait de 640 W') === 0 && strpos($e['events'][0]['x'], $cw) !== false && $e2['events'] === array());

$e = $D::events($p0, $cur(array('grey' => 1, 'grey_proj' => 38, 'sim' => true)));
check('E7 simulation : textes préfixés', count($e['events']) === 1 && strpos($e['events'][0]['x'], 'Simulation : ') === 0);

$e = $D::events($p0, $base);
check('E8 rien ne change : rien', $e['events'] === array());

/* ---------- 3. Bilan, imprévus, limites Discord ---------- */
check('B1 bilan', $D::bilanText(array('edf_hc' => 2.6, 'edf_hp' => 0.5, 'export' => 0.4, 'complete' => true), 'Demain : x.')
	=== 'Aujourd’hui : 3,1 kWh achetés à EDF (2,6 en heures creuses), 0,4 kWh renvoyés au réseau. Demain : x.');
$b0 = $D::bilanText(array('edf_hc' => 0, 'edf_hp' => 0.01, 'export' => 0, 'complete' => true), 'Demain : x.');
$bhc = $D::bilanText(array('edf_hc' => 4.2, 'edf_hp' => 0, 'export' => 0, 'complete' => true), 'Demain : x.');
check('B2 aucun achat, rien renvoyé ; tout en heures creuses', $b0 === 'Aujourd’hui : aucun achat à EDF, rien renvoyé au réseau. Demain : x.'
	&& strpos($bhc, '4,2 kWh achetés à EDF (tout en heures creuses)') !== false);
check('B3 mesures incomplètes signalées', strpos($D::bilanText(array('edf_hc' => 1, 'edf_hp' => 1, 'export' => 0, 'complete' => false), ''), '(mesures incomplètes)') !== false);

$habit = array_fill(0, 24, 0.5); $habit[14] = 0.6; $habit[15] = 0.7;
$real = array(14 => 2.0, 15 => 2.1);
$cc = array('kwh' => 1.0, 'pct' => 50);
$a = $D::consAnomaly($real, $habit, 16, $cc);
check('A1 consommation anormale sur les 2 dernières heures', $a !== null && abs($a['extra'] - 2.8) < 0.001 && $a['from'] === 14 && $a['to'] === 16
	&& abs($a['actual'] - 4.1) < 0.001 && abs($a['habit'] - 1.3) < 0.001);
$h2 = array_fill(0, 24, 2.0);
check('A2 écart sous 1 kWh, ou sous 50 % : rien', $D::consAnomaly(array(14 => 0.95, 15 => 0.95), array_fill(0, 24, 0.5), 16, $cc) === null
	&& $D::consAnomaly(array(14 => 2.6, 15 => 2.6), $h2, 16, $cc) === null);
check('A3 avant 2 h ou heure non mesurée : rien', $D::consAnomaly(array(0 => 5, 1 => 5), $habit, 1, $cc) === null && $D::consAnomaly(array(14 => 3.0, 15 => null), $habit, 16, $cc) === null);
check('A4 texte', $D::consText($a) === 'La maison consomme 2,8 kWh de plus que d’habitude entre 14 h et 16 h (4,1 kWh au lieu de 1,3). Un appareil oublié ?');
check('A5 sujet Discord', $D::consTopic($a) === 'consommation anormale depuis 14 h');

$si = function ($over) { return array_merge(array('sun_real' => 2.1, 'sun_fc' => 4.5, 'pct' => 60, 'evening_soc' => 38, 'reserve' => 50, 'morning_ok' => true,
	'ecs_edf_now' => false, 'ecs_edf_morning' => false, 'done' => array()), $over); };
$s1 = $D::sunShortfall($si(array()));
check('S1 soleil très en dessous, réserve compromise', $s1 !== null && strpos($s1['text'], '2,1 kWh depuis ce matin au lieu de 4,5') !== false
	&& strpos($s1['text'], '38 % ce soir (réserve 50 %)') !== false && $s1['topic'] === 'soleil très en dessous de la prévision');
check('S2 soleil à 67 % ou prévision trop faible : rien', $D::sunShortfall($si(array('sun_real' => 3.0))) === null && $D::sunShortfall($si(array('sun_fc' => 0.8, 'sun_real' => 0.1))) === null);
$s3 = $D::sunShortfall($si(array('morning_ok' => false, 'ecs_edf_now' => true)));
check('S3 plan du matin déjà sous la réserve : rien ; ballon passé sur EDF : imprévu', $D::sunShortfall($si(array('morning_ok' => false))) === null
	&& $s3 !== null && strpos($s3['text'], 'ballon') !== false && strpos($s3['text'], 'heure creuse') !== false);
$s4 = $D::sunShortfall($si(array('done' => array('charge de la batterie à fond'))));
check('S4 ce que le plugin a déjà changé', $s4 !== null && strpos($s4['text'], 'Déjà fait : charge de la batterie à fond.') !== false);

$qc = array('quiet_from' => 1320, 'quiet_to' => 420, 'max_day' => 3);
$t10 = mktime(10, 0, 0, 6, 15, 2026);
$st = $D::discordQueue($D::emptyStore(), 'conso', 'consommation anormale depuis 14 h', $t10);
$f = $D::discordFlush($st, $t10, $qc);
check('Q1 envoi immédiat en journée, file vidée', $f['send'] === array('energyManager a besoin de toi : consommation anormale depuis 14 h. Viens voir la fenêtre du widget.')
	&& $f['store']['discord']['queue'] === array());
$f2 = $D::discordFlush($D::discordQueue($f['store'], 'conso', 'encore', $t10 + 600), $t10 + 600, $qc);
check('Q2 même sujet le même jour : rien, entrée retirée', $f2['send'] === array() && $f2['store']['discord']['queue'] === array());
$st = $D::emptyStore();
$sent = 0;
foreach (array('a', 'b', 'c', 'd') as $i => $s) {
	$f = $D::discordFlush($D::discordQueue($st, $s, 'sujet ' . $s, $t10 + $i * 60), $t10 + $i * 60, $qc);
	$sent += count($f['send']);
	$st = $f['store'];
}
check('Q3 trois messages par jour au plus', $sent === 3 && $st['discord']['queue'] === array());
$t23 = mktime(23, 0, 0, 6, 15, 2026);
$st = $D::discordQueue($D::emptyStore(), 'soleil', 'soleil très en dessous de la prévision', $t23);
$fa = $D::discordFlush($st, $t23, $qc);
$fb = $D::discordFlush($fa['store'], mktime(6, 59, 0, 6, 16, 2026), $qc);
$fc = $D::discordFlush($fb['store'], mktime(7, 0, 0, 6, 16, 2026), $qc);
check('Q4 silence de 22 h à 7 h : le message attend', $fa['send'] === array() && $fb['send'] === array() && count($fc['send']) === 1);
$st = $D::discordQueue($D::emptyStore(), 'soleil', 'x', $t23 - 6 * 3600);
$fd = $D::discordFlush($st, mktime(7, 0, 0, 6, 16, 2026), $qc);
check('Q5 entrée de plus de 12 h : retirée sans envoi', $fd['send'] === array() && $fd['store']['discord']['queue'] === array());
$st = $D::discordFlush($D::discordQueue($D::emptyStore(), 'conso', 'x', $t10), $t10, $qc)['store'];
$fe = $D::discordFlush($D::discordQueue($st, 'conso', 'y', $t10 + 86400), $t10 + 86400, $qc);
check('Q6 nouveau jour : compteurs remis à zéro', count($fe['send']) === 1);

/* ---------- v0.19 : questions, règles apprises, chauffe EDF du ballon sautée ---------- */
$t0 = mktime(12, 0, 0, 6, 15, 2026);
$ask = function ($st, $at, $sit) use ($D) { // pose une question de la situation, retourne [store, id]
	$st = $D::add($st, $at, 'question', 'skip_edf', 'Sauter ?', 0, array('until' => $at + 3600, 'def' => 'chauffe EDF', 'sit' => $sit));
	return array($st, (int) $st['msgs'][0]['id']);
};
$reply = function ($st, $id, $a, $at) use ($D) { // répond puis apprend, comme le démon
	$r = $D::answer($st, $id, $a, $at);
	return $D::learnFromAnswer($r['store'], $id, 3, $at);
};

list($st, $id) = $ask($D::emptyStore(), $t0, 'skip_edf');
$st = $reply($st, $id, 'OUI', $t0 + 10);
check('L1 une réponse OUI est comptée, pas encore de règle proposée', $st['learn']['skip_edf']['yes'] === 1 && $D::ruleFor($st, 'skip_edf') === null && count($st['msgs']) === 1);

$st = $D::emptyStore();
for ($i = 0; $i < 3; $i++) {
	list($st, $id) = $ask($st, $t0 + $i * 86400, 'skip_edf');
	$st = $reply($st, $id, 'OUI', $t0 + $i * 86400 + 10);
}
$rq = $st['msgs'][0];
check('L2 trois OUI de suite : une question de règle est posée', $rq['k'] === 'question' && $rq['q']['sit'] === 'rule|skip_edf|apply' && $rq['q']['a'] === null);
$n = count($st['msgs']);
list($st, $id4) = $ask($st, $t0 + 2 * 86400 + 600, 'skip_edf');
$st = $reply($st, $id4, 'OUI', $t0 + 2 * 86400 + 610);
$rules = 0;
foreach ($st['msgs'] as $m) { if (isset($m['q']['sit']) && $m['q']['sit'] === 'rule|skip_edf|apply') { $rules++; } }
check('L2b la question de règle n\'est pas posée en double tant qu\'elle attend', $rules === 1);

$ruleId = 0;
foreach ($st['msgs'] as $m) { if ($m['q']['sit'] === 'rule|skip_edf|apply') { $ruleId = (int) $m['id']; } }
$st2 = $reply($st, $ruleId, 'OUI', $t0 + 2 * 86400 + 3600);
check('L3 OUI à la question de règle : règle apprise « apply »', $D::ruleFor($st2, 'skip_edf') === 'apply');
$st3 = $reply($st, $ruleId, 'NON', $t0 + 2 * 86400 + 3600);
check('L3b NON à la question de règle : aucune règle, compteurs remis à zéro', $D::ruleFor($st3, 'skip_edf') === null && $st3['learn']['skip_edf']['yes'] === 0);

$st = $D::emptyStore();
list($st, $id) = $ask($st, $t0, 'skip_edf');
$st = $reply($st, $id, 'OUI', $t0 + 10);
list($st, $id) = $ask($st, $t0 + 86400, 'skip_edf');
$st = $reply($st, $id, 'NON', $t0 + 86400 + 10);
check('L4 une réponse contraire remet le compteur à zéro', $st['learn']['skip_edf']['yes'] === 0 && $st['learn']['skip_edf']['no'] === 1);

$st = $D::emptyStore();
for ($i = 0; $i < 3; $i++) {
	list($st, $id) = $ask($st, $t0 + $i * 86400, 'skip_edf');
	$st = $reply($st, $id, 'NON', $t0 + $i * 86400 + 10);
}
check('L5 trois NON de suite : question « je ne te propose plus ça ? »', $st['msgs'][0]['q']['sit'] === 'rule|skip_edf|mute');
$st = $reply($st, (int) $st['msgs'][0]['id'], 'OUI', $t0 + 2 * 86400 + 3600);
check('L5b OUI : la question est coupée (règle « mute »)', $D::ruleFor($st, 'skip_edf') === 'mute');

list($st, $id) = $ask($D::emptyStore(), $t0, 'skip_edf');
check('L6 question sans réponse : on ne saute pas la chauffe', $D::skipEdfToday($st, $t0 + 60) === false);
$stY = $reply($st, $id, 'OUI', $t0 + 60);
check('L6b OUI aujourd\'hui : chauffe EDF sautée', $D::skipEdfToday($stY, $t0 + 120) === true);
check('L6c OUI d\'hier : la chauffe n\'est plus sautée', $D::skipEdfToday($stY, $t0 + 86400 + 120) === false);
$stN = $reply($st, $id, 'NON', $t0 + 60);
check('L6d NON : chauffe EDF maintenue', $D::skipEdfToday($stN, $t0 + 120) === false);
$stR = $D::emptyStore();
$stR['learn']['skip_edf'] = array('yes' => 0, 'no' => 0, 'rule' => 'apply', 'since' => $t0);
check('L6e règle apprise : la chauffe est sautée sans question', $D::skipEdfToday($stR, $t0 + 120) === true);

$q = array('water' => 47.0, 'min_temp' => 53.0, 'skip_min' => 45.0, 'need_kwh' => 2.0, 'tomorrow_kwh' => 6.0);
check('L7 question possible : eau entre 45 °C et le minimum, demain assez de soleil', is_string($D::skipEdfQuestion($q)));
check('L7b eau sous 45 °C : pas de question', $D::skipEdfQuestion(array_merge($q, array('water' => 40.0))) === null);
check('L7c eau au minimum : pas de question', $D::skipEdfQuestion(array_merge($q, array('water' => 53.0))) === null);
check('L7d demain trop faible : pas de question', $D::skipEdfQuestion(array_merge($q, array('tomorrow_kwh' => 2.5))) === null);
check('L7e eau inconnue : pas de question', $D::skipEdfQuestion(array_merge($q, array('water' => null))) === null);

echo PHP_EOL . ($fail === 0 ? 'Tous les tests passent.' : $fail . ' test(s) en échec.') . PHP_EOL;
exit($fail === 0 ? 0 : 1);
