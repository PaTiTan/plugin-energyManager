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

// Jeedom refuse deux commandes de même nom sur un équipement : les noms créés par postSave() du gestionnaire doivent être uniques
$src = file_get_contents($file);
$from = strpos($src, 'public function postSave()');
$block = substr($src, $from, strpos($src, 'return;', $from) - $from);
preg_match_all("/array\('([a-z0-9_]+)', '([^']+)'/", $block, $mm, PREG_SET_ORDER);
$seen = array();
$dups = array();
foreach ($mm as $m) {
	$n = strtolower($m[2]);
	if (isset($seen[$n]) && $seen[$n] !== $m[1]) {
		$dups[] = $m[2];
	}
	$seen[$n] = $m[1];
}
check('commandes du gestionnaire : aucun nom en double' . ($dups ? ' : ' . implode(', ', $dups) : ''), count($seen) > 30 && !$dups);

// Jeedom ne charge pas seul les classes pures du plugin : chaque classe energyManagerXxx:: utilisée doit être chargée par un require_once
// (dans energyManager.class.php, ou dans un fichier lui-même chargé : le moteur charge le module des clims)
$loaded = $src . file_get_contents(__DIR__ . '/../core/class/energyManagerEngine.class.php');
preg_match_all('/\b(energyManager[A-Z][A-Za-z]*)::/', $src, $cm);
$missingReq = array();
foreach (array_unique($cm[1]) as $cls) {
	if (!preg_match('/require_once[^;]*' . $cls . '\.class\.php/', $loaded) || !is_file(__DIR__ . '/../core/class/' . $cls . '.class.php')) {
		$missingReq[] = $cls;
	}
}
check('classes utilisées par energyManager.class.php : toutes chargées par require_once' . ($missingReq ? ' (manque : ' . implode(', ', $missingReq) . ')' : ''), count($cm[1]) > 5 && !$missingReq);

$info = json_decode((string) file_get_contents(__DIR__ . '/../plugin_info/info.json'), true);
check('R-INFO plugin_info/info.json est un JSON valide avec id et version', is_array($info) && ($info['id'] ?? '') === 'energyManager' && preg_match('/^\d+\.\d+\.\d+$/', (string) ($info['version'] ?? '')) === 1);

echo PHP_EOL . ($fail === 0 ? 'Tous les tests passent.' : $fail . ' test(s) en échec.') . PHP_EOL;
exit($fail === 0 ? 0 : 1);
