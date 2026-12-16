<?php
/**
 * Tests de la comparaison de l'énergie du jour avec le total d'hier (flèches du schéma, sans Jeedom).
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

/* DC1 : le dernier relevé de la journée est gardé */
$h = $C::step(array(), $d1 + 10 * 3600, array('pv' => 5.0, 'imp' => 1.0));
$h = $C::step($h, $d1 + 23 * 3600 + 3500, array('pv' => 12.4, 'imp' => null));
check('DC1a relevé le plus récent gardé ; compteur nul ignoré (l\'ancien reste)', $h['last']['pv'] === 12.4 && $h['last']['imp'] === 1.0 && $h['d'] === '20261215');

/* DC2 : changement de jour : le dernier relevé de la veille devient « hier » ; un jour manquant ne laisse pas de faux « hier » */
$h2 = $C::step($h, $d2 + 60, array('pv' => 0.0));
check('DC2a nouveau jour : hier = le total de la veille, aujourd\'hui repart', $h2['y']['pv'] === 12.4 && $h2['y']['imp'] === 1.0 && $h2['d'] === '20261216' && $h2['last'] === array('pv' => 0.0));
$h3 = $C::step($h, $d2 + 86400 + 60, array('pv' => 0.0));
check('DC2b deux jours sans relevé : pas d\'« hier »', $h3['y'] === array());
$h4 = $C::step($h2, $d2 + 3600, array('pv' => 1.0));
check('DC2c dans la journée : hier reste le total de la veille', $h4['y']['pv'] === 12.4 && $h4['last']['pv'] === 1.0);

/* DC3 : comparaison avec le total d'hier : > 1 kWh = hausse, < -1 = baisse, sinon égal */
$hist = array('d' => '20261216', 'last' => array(), 'y' => array('pv' => 12.0, 'imp' => 4.0, 'house' => 9.0));
$c = $C::compare($hist, $d2 + 36000, array('pv' => 13.5, 'imp' => 4.5, 'house' => 6.0));
check('DC3a pv 13,5 contre 12,0 : hausse (+1,5)', $c['pv']['dir'] === 1 && abs($c['pv']['d'] - 1.5) < 1e-9);
check('DC3b achat 4,5 contre 4,0 : égal (0,5)', $c['imp']['dir'] === 0 && abs($c['imp']['d'] - 0.5) < 1e-9);
check('DC3c maison 6,0 contre 9,0 : baisse (-3,0) ; le matin tout est plus bas que le total d\'hier', $c['house']['dir'] === -1 && abs($c['house']['d'] + 3.0) < 1e-9);
check('DC3d écart de exactement 1 kWh : égal', $C::compare($hist, $d2 + 100, array('pv' => 13.0))['pv']['dir'] === 0);
check('DC3e juste au-dessus de 1 kWh : hausse', $C::compare($hist, $d2 + 100, array('pv' => 13.01))['pv']['dir'] === 1);

/* DC4 : pas de comparaison sans total d'hier ou sans compteur */
check('DC4a pas d\'hier pour cette clé : pas de flèche', !isset($C::compare($hist, $d2 + 100, array('bin' => 3.0))['bin']));
check('DC4b compteur absent ou illisible : pas de flèche', $C::compare($hist, $d2 + 100, array('pv' => null, 'imp' => 'x')) === array());
check('DC4c aucun historique : pas de flèche, pas d\'erreur', $C::compare(array(), $d2, array('pv' => 3.0)) === array());
check('DC4d historique d\'un autre jour (pas encore remis à jour) : pas de flèche', $C::compare($hist, $d2 + 86400 + 100, array('pv' => 3.0)) === array());

echo PHP_EOL . ($fail === 0 ? 'Tous les tests passent.' : $fail . ' test(s) en échec.') . PHP_EOL;
exit($fail === 0 ? 0 : 1);
