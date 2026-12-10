<?php
/**
 * Règles Jeedom vérifiables sans Jeedom.
 * Lancer :  php tests/jeedom_rules_test.php
 *
 * DB::save() de Jeedom traite TOUTE propriété d'une classe eqLogic/cmd dont le nom ne commence pas par « _ »
 * (statiques et privées comprises) comme une colonne de la table : « Unknown column 'xxx' in 'INSERT INTO eqLogic' ».
 */
$fail = 0;
function check($name, $cond) {
	global $fail;
	echo ($cond ? '[ OK ] ' : '[FAIL] ') . $name . PHP_EOL;
	if (!$cond) {
		$fail++;
	}
}

$file = __DIR__ . '/../core/class/energyManager.class.php';
$tokens = token_get_all(file_get_contents($file));
$bad = array();
$depth = 0;         // profondeur d'accolades
$classDepth = -1;   // profondeur du corps de la classe en cours
$pendingClass = false;
$modifier = false;  // un modificateur de propriété vient d'être lu au niveau de la classe
foreach ($tokens as $t) {
	if (is_array($t)) {
		list($id, $text) = $t;
		if ($id === T_CLASS) {
			$pendingClass = true;
		} elseif ($depth === $classDepth + 1 && $classDepth >= 0 && in_array($id, array(T_PUBLIC, T_PRIVATE, T_PROTECTED, T_VAR, T_STATIC), true)) {
			$modifier = true;
		} elseif ($id === T_FUNCTION || $id === T_CONST) {
			$modifier = false;
		} elseif ($id === T_VARIABLE && $modifier) {
			if (substr($text, 1, 1) !== '_') {
				$bad[] = $text;
			}
			$modifier = false;
		} elseif ($id === T_CURLY_OPEN || $id === T_DOLLAR_OPEN_CURLY_BRACES) {
			$depth++;
		}
	} else {
		if ($t === '{') {
			if ($pendingClass) {
				$classDepth = $depth;
				$pendingClass = false;
			}
			$depth++;
		} elseif ($t === '}') {
			$depth--;
			if ($depth === $classDepth) {
				$classDepth = -1;
			}
		} elseif ($t === ';') {
			$modifier = false;
		}
	}
}
check('propriétés des classes eqLogic/cmd préfixées par « _ » (sinon colonnes MySQL inconnues)' . ($bad ? ' : ' . implode(', ', $bad) : ''), $bad === array());

echo PHP_EOL . ($fail === 0 ? 'Tous les tests passent.' : $fail . ' test(s) en échec.') . PHP_EOL;
exit($fail === 0 ? 0 : 1);
