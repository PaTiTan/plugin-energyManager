<?php
/**
 * Tests de l'aperçu « si piloté » (sans Jeedom) : passes fantômes, mémoire filtrée, textes.
 * Lancer :  php tests/preview_test.php
 */
require_once __DIR__ . '/../core/class/energyManagerEngine.class.php';
require_once __DIR__ . '/../core/class/energyManagerPreview.class.php';

$fail = 0;
function check($name, $cond) {
	global $fail;
	echo ($cond ? '[ OK ] ' : '[FAIL] ') . $name . PHP_EOL;
	if (!$cond) {
		$fail++;
	}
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

$g1 = rad(1, array('piloted' => true));
$g2 = rad(2, array('piloted' => true));
$r3 = rad(3, array('piloted' => false));

// P1. pilotage complet : aucune passe
check('P1 tout piloté : aucune passe', energyManagerPreview::passes(array($g1, $g2), true, false) === array());

// P2. interrupteur rouge, un rouge : base (verts) + passe du rouge (verts + lui)
$p = energyManagerPreview::passes(array($g1, $g2, $r3), false, false);
check('P2 base = verts', $p[0]['key'] === 'base' && $p[0]['show'] === array(1, 2) && $p[0]['limits'] === true && count($p[0]['equips']) === 2);
check('P2 passe du rouge = verts + lui', $p[1]['key'] === 'eq3' && $p[1]['show'] === array(3) && count($p[1]['equips']) === 3 && $p[1]['limits'] === false);

// P3. interrupteur vert sans simulation : seulement la passe du rouge ; P3b deux rouges : chacun sans l'autre
$p = energyManagerPreview::passes(array($g1, $r3), true, false);
check('P3 pas de base quand le pilotage agit', count($p) === 1 && $p[0]['key'] === 'eq3');
$p = energyManagerPreview::passes(array($g1, $r3, rad(4, array('piloted' => false))), true, false);
check('P3b les autres rouges ne comptent pas', count($p) === 2 && count($p[0]['equips']) === 2 && count($p[1]['equips']) === 2);

// P4. simulation, tout vert : base seule ; aucun équipement, interrupteur rouge : base vide avec limites
check('P4 simulation : base', count(energyManagerPreview::passes(array($g1), true, true)) === 1);
$p = energyManagerPreview::passes(array(), false, false);
check('P4b aucun équipement : base vide', count($p) === 1 && $p[0]['equips'] === array() && $p[0]['limits'] === true);

// P5. anti-clignotement : même situation au cycle suivant, toujours « on »
$m = energyManagerPreview::mem(array(), array(), false);
$r = energyManagerEngine::decide(base(array('grid' => -1450, 'equips' => array($g1), 'mem' => $m)));
$m2 = energyManagerPreview::mem($r['mem'], array(), false);
$r2 = energyManagerEngine::decide(base(array('now' => 1000010, 'grid' => -1450, 'equips' => array($g1), 'mem' => $m2)));
check('P5 mémoire filtrée', !isset($m2['last_start']) && !isset($m2['last_hoy_write']));
check('P5 pas de stabilisation fantôme', $r2['info']['equips'][1]['verdict'] === 'on');
check('P5b hoy_hidden réel seulement si le pilotage agit', energyManagerPreview::mem(array(), array('hoy_hidden' => 800), true)['hoy_hidden'] == 800
	&& energyManagerPreview::mem(array('hoy_hidden' => 800), array('hoy_hidden' => 800), false)['hoy_hidden'] == 0);
check('P5c minuteries de situation gardées', energyManagerPreview::mem(array('imp_since' => 999970, 'last_start' => 999990), array(), false) == array('imp_since' => 999970, 'hoy_hidden' => 0.0));

// P6. Tesla rouge « Non actif »
$tNa = array('id' => 90, 'type' => 'tesla', 'name' => 'Tesla', 'mode' => 'off', 'active' => false, 'plugged' => true, 'plug_handled' => true,
	'tesla_mode' => 'Non actif', 'power_real' => 0, 'power_theo' => 7000, 'priority' => 1, 'piloted' => false);
$t = energyManagerPreview::prepare($tNa);
check('P6 Non actif vue comme Stand-By', $t['mode'] === 'auto' && $t['tesla_mode'] === 'Stand-By' && $t['active'] === false && $t['plug_handled'] === false);
check('P6 radiateur inchangé', energyManagerPreview::prepare($g1) === $g1);
$p = energyManagerPreview::passes(array($tNa), true, false);
$r = energyManagerEngine::decide(base(array('equips' => $p[0]['equips'])));
check('P6 branchée : passerait en Solaire', strpos($r['info']['equips'][90]['text'], 'Solaire') !== false);
$p = energyManagerPreview::passes(array(array_merge($tNa, array('plugged' => false))), true, false);
$r = energyManagerEngine::decide(base(array('equips' => $p[0]['equips'])));
check('P6 débranchée : pas de Solaire', strpos($r['info']['equips'][90]['text'], 'débranchée') !== false && strpos($r['info']['equips'][90]['text'], 'Solaire') === false);

// P7. textes
check('P7 ligne', energyManagerPreview::line(array('verdict' => 'on', 'text' => 'surplus 1450 W ≥ 700 W')) === 'ALLUMERAIT — surplus 1450 W ≥ 700 W');
check('P7 ligne vide', energyManagerPreview::line(array('verdict' => 'none', 'text' => '')) === '');
$lt = energyManagerPreview::limits(array(array('type' => 'hoymiles', 'value' => 3200, 'reason' => 'injection 900 W'), array('type' => 'charge_limit', 'value' => 0, 'reason' => 'priorité Tesla')), 'teslasmartcharge : priorité voiture, seuil 80 %');
check('P7 limites', $lt === 'Hoymiles → 3200 W (injection 900 W) · charge → 0 W (priorité Tesla) · onduleur inchangé · teslasmartcharge : priorité voiture, seuil 80 %');
check('P7 limites sans action ni Tesla', energyManagerPreview::limits(array(), '') === 'Hoymiles inchangé · charge inchangée · onduleur inchangé');

echo PHP_EOL . ($fail === 0 ? 'Tous les tests passent.' : $fail . ' test(s) en échec.') . PHP_EOL;
exit($fail === 0 ? 0 : 1);
