<?php
/**
 * Tests de la comparaison de l'énergie du jour avec celle de la veille à la même heure (flèches du schéma, sans Jeedom).
 * Lancer :  php tests/daycmp_test.php
 */
require_once __DIR__ . '/../core/class/energyManagerDayCmp.class.php';
date_default_timezone_set('UTC');

$fail = 0;
function check($name, $cond) {
	global $fail;
	echo ($cond ? '[ OK ] ' : '[FAIL] ') . $name . PHP_EOL;
	if (!$cond) {
		$fail++;
	}
}
$C = 'energyManagerDayCmp';
$d1 = strtotime('2026-12-15 00:00:00 UTC');
$d2 = $d1 + 86400;

/* DC1 : un relevé par quart d'heure, le premier de chaque quart d'heure est gardé */
$h = $C::step(array(), $d1 + 10 * 3600 + 60, array('pv' => 5.0));
$h = $C::step($h, $d1 + 10 * 3600 + 600, array('pv' => 5.4));
check('DC1a premier relevé du quart d\'heure gardé, pas le suivant', $h['t']['pv'][40] === 5.0 && count($h['t']['pv']) === 1);
$h = $C::step($h, $d1 + 10 * 3600 + 900, array('pv' => 5.6, 'imp' => null));
check('DC1b quart d\'heure suivant ajouté ; compteur nul ignoré', $h['t']['pv'][41] === 5.6 && !isset($h['t']['imp']));

/* DC2 : changement de jour : le jour devient « hier » ; un jour manquant ne laisse pas de faux « hier » */
$h2 = $C::step($h, $d2 + 60, array('pv' => 0.0));
check('DC2a nouveau jour : hier = les relevés d\'hier, aujourd\'hui repart de zéro', $h2['y']['pv'][40] === 5.0 && $h2['d'] === '20261216' && $h2['t']['pv'][0] === 0.0);
$h3 = $C::step($h, $d2 + 86400 + 60, array('pv' => 0.0));
check('DC2b deux jours sans relevé : pas d\'« hier »', $h3['y'] === array());

/* DC3 : comparaison : écart > 1 kWh = hausse, < -1 = baisse, sinon égal ; interpolation entre deux relevés d'hier */
$hist = array('d' => '20261216', 't' => array(), 'y' => array('pv' => array(40 => 5.0, 41 => 6.0, 42 => 7.0), 'imp' => array(40 => 2.0, 41 => 2.0), 'house' => array(40 => 8.0, 41 => 8.0)));
$now = $d2 + 10 * 3600 + 450; // mi-chemin entre les quarts d'heure 40 et 41 : hier ≈ 5,5
$c = $C::compare($hist, $now, array('pv' => 7.0, 'imp' => 2.5, 'house' => 6.0));
check('DC3a pv 7,0 contre 5,5 : hausse (+1,5)', $c['pv']['dir'] === 1 && abs($c['pv']['d'] - 1.5) < 1e-9);
check('DC3b achat 2,5 contre 2,0 : égal (écart 0,5)', $c['imp']['dir'] === 0 && abs($c['imp']['d'] - 0.5) < 1e-9);
check('DC3c maison 6,0 contre 8,0 : baisse (-2,0)', $c['house']['dir'] === -1 && abs($c['house']['d'] + 2.0) < 1e-9);
$c = $C::compare($hist, $now, array('pv' => 6.5));
check('DC3d écart de exactement 1 kWh : égal', $c['pv']['dir'] === 0);
$c = $C::compare($hist, $now, array('pv' => 6.51));
check('DC3e juste au-dessus de 1 kWh : hausse', $c['pv']['dir'] === 1);

/* DC4 : pas de comparaison sans donnée d'hier proche ou sans compteur */
$c = $C::compare($hist, $d2 + 20 * 3600, array('pv' => 3.0));
check('DC4a hier sans relevé près de cette heure : pas de flèche', !isset($c['pv']));
$c = $C::compare($hist, $now, array('pv' => null, 'imp' => 'x'));
check('DC4b compteur absent ou illisible : pas de flèche', $c === array());
$c = $C::compare(array(), $now, array('pv' => 3.0));
check('DC4c aucun historique : pas de flèche, pas d\'erreur', $c === array());
$c = $C::compare(array('d' => '20261216', 't' => array(), 'y' => array('pv' => array(41 => 6.0))), $now, array('pv' => 6.2));
check('DC4d un seul relevé d\'hier à proximité : utilisé tel quel (sans interpolation)', $c['pv']['dir'] === 0 && abs($c['pv']['d'] - 0.2) < 1e-9);

echo PHP_EOL . ($fail === 0 ? 'Tous les tests passent.' : $fail . ' test(s) en échec.') . PHP_EOL;
exit($fail === 0 ? 0 : 1);
