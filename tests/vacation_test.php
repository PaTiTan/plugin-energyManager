<?php
/**
 * Tests de la période de vacances (sans Jeedom) : lecture, activité, fin le jour du retour, texte.
 * Lancer :  php tests/vacation_test.php
 */
require_once __DIR__ . '/../core/class/energyManagerVacation.class.php';

$fail = 0;
function check($name, $cond) {
	global $fail;
	echo ($cond ? '[ OK ] ' : '[FAIL] ') . $name . PHP_EOL;
	if (!$cond) {
		$fail++;
	}
}
$V = 'energyManagerVacation';
$ts = function ($d, $h = 0, $m = 0) { return mktime($h, $m, 0, (int) substr($d, 5, 2), (int) substr($d, 8, 2), (int) substr($d, 0, 4)); };

$v = $V::parse('2026-12-20 07:00;2027-01-01 15:00');
check('P1 période lue : début et fin', $v !== null && $v['from'] === $ts('2026-12-20', 7) && $v['to'] === $ts('2027-01-01', 15));
$v2 = $V::parse('2026-12-20T07:00;2027-01-01T15:00');
check('P1b format du champ datetime-local (avec T) accepté', $v2 === $v);
check('P2 texte vide ou illisible : pas de période', $V::parse('') === null && $V::parse('n\'importe quoi') === null && $V::parse('2026-12-20 07:00') === null);
check('P2b fin avant le début : pas de période', $V::parse('2027-01-01 07:00;2026-12-20 15:00') === null);

check('P3 avant le début : inactif', $V::isActive($v, $ts('2026-12-20', 6, 59)) === false);
check('P3b au début : actif', $V::isActive($v, $ts('2026-12-20', 7, 0)) === true);
check('P3c en plein milieu : actif', $V::isActive($v, $ts('2026-12-27', 3)) === true);
check('P3d veille du retour à 23 h 59 : actif', $V::isActive($v, $ts('2026-12-31', 23, 59)) === true);
check('P3e le jour du retour à minuit : inactif (fonctionnement normal toute la journée du retour)', $V::isActive($v, $ts('2027-01-01', 0, 0)) === false);
check('P3f aucune période : inactif', $V::isActive(null, $ts('2026-12-27', 3)) === false);

$short = $V::parse('2026-12-20 07:00;2026-12-20 15:00');
check('P4 début et fin le même jour : actif jusqu\'à l\'heure de fin saisie', $V::isActive($short, $ts('2026-12-20', 12)) === true && $V::isActive($short, $ts('2026-12-20', 15, 1)) === false);

check('P5 ended : vrai une fois la période terminée', $V::ended($v, $ts('2027-01-01', 0, 0)) === true && $V::ended($v, $ts('2026-12-27', 3)) === false && $V::ended(null, 1) === false);

check('P6 texte du widget', $V::label($v) === 'du 20/12 07:00 au 01/01');
check('P6b pas de période : texte vide', $V::label(null) === '');

check('P7 commande « off » : annulation', $V::command('off') === 'off');
$c = $V::command('2026-12-20T07:00;2027-01-01T15:00');
check('P7b commande avec dates : valeur normalisée du champ', $c === '2026-12-20 07:00;2027-01-01 15:00');
check('P7c commande illisible : null', $V::command('bonjour') === null);

echo PHP_EOL . ($fail === 0 ? 'Tous les tests passent.' : $fail . ' test(s) en échec.') . PHP_EOL;
exit($fail === 0 ? 0 : 1);
