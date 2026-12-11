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

echo PHP_EOL . ($fail === 0 ? 'Tous les tests passent.' : $fail . ' test(s) en échec.') . PHP_EOL;
exit($fail === 0 ? 0 : 1);
