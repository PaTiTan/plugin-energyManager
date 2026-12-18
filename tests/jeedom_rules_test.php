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
$cycleFile = __DIR__ . '/../core/class/energyManagerCycle.class.php'; // le cycle du démon prolonge la classe eqLogic du plugin
$auditFile = __DIR__ . '/../core/class/energyManagerAudit.class.php'; // le journal détaillé prolonge aussi la classe eqLogic du plugin
$tokens = array_merge(token_get_all(file_get_contents($file)), token_get_all(file_get_contents($cycleFile)), token_get_all((string) @file_get_contents($auditFile)));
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
$src = file_get_contents($file) . file_get_contents($cycleFile);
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

// Jeedom ne charge pas seul les classes pures du plugin : energyManager.class.php enregistre un chargeur à la demande ; chaque classe
// energyManagerXxx:: utilisée doit donc exister sous core/class/energyManagerXxx.class.php
preg_match_all('/\b(energyManager[A-Z][A-Za-z]*)::/', $src, $cm);
$missingReq = array();
foreach (array_unique($cm[1]) as $cls) {
	if ($cls !== 'energyManagerCmd' && !is_file(__DIR__ . '/../core/class/' . $cls . '.class.php')) {
		$missingReq[] = $cls;
	}
}
check('classes utilisées par energyManager.class.php : chargeur à la demande enregistré et fichiers présents' . ($missingReq ? ' (manque : ' . implode(', ', $missingReq) . ')' : ''),
	count($missingReq) === 0 && strpos($src, 'spl_autoload_register(') !== false);
// hors de la classe du plugin (ajax, page de configuration), elle doit être chargée avant toute classe d'aide : sinon le chargeur n'existe pas encore
foreach (array('core/ajax/energyManager.ajax.php', 'plugin_info/configuration.php', 'plugin_info/install.php') as $f) {
	$t = (string) file_get_contents(__DIR__ . '/../' . $f);
	$first = preg_match('/\benergyManager[A-Z][A-Za-z]*::/', $t, $mm2, PREG_OFFSET_CAPTURE) ? $mm2[0][1] : -1;
	$load = strpos($t, "class_exists('energyManager')");
	check('R-LOAD ' . $f . ' : la classe du plugin est chargée avant ses classes d\'aide', $first < 0 || ($load !== false && $load < $first));
}

// instantané du journal détaillé : chaque clé de cache écrite par le plugin doit être listée dans energyManagerJournal,
// sinon elle manquerait à l'audit sans que personne ne s'en aperçoive
require_once __DIR__ . '/../core/class/energyManagerJournal.class.php';
$listed = array_merge(energyManagerJournal::CACHE_FIXED, energyManagerJournal::CACHE_BY_EQ, energyManagerJournal::CACHE_BY_LIMIT, energyManagerJournal::CACHE_SKIPPED);
$srcFiles = array();
foreach (array('core', 'plugin_info', 'desktop') as $dir) {
	$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__ . '/../' . $dir, FilesystemIterator::SKIP_DOTS));
	foreach ($it as $f) {
		if (substr($f->getFilename(), -4) === '.php') {
			$srcFiles[] = $f->getPathname();
		}
	}
}
$unlisted = array();
foreach ($srcFiles as $f) {
	preg_match_all("/'energyManager::([a-zA-Z0-9_:]+)'/", (string) file_get_contents($f), $ck);
	foreach (array_unique($ck[1]) as $x) {
		$ok = false;
		foreach ($listed as $L) {
			if ($x === $L || strpos($L, $x) === 0 || (substr($L, -2) === '::' && strpos($x, $L) === 0)) {
				$ok = true;
				break;
			}
		}
		if (!$ok) {
			$unlisted[] = $x;
		}
	}
}
check('R-CACHE clés de cache listées pour l\'instantané' . ($unlisted ? ' (manque : ' . implode(', ', array_unique($unlisted)) . ')' : ''), count($srcFiles) > 10 && $unlisted === array());

// journal détaillé : réglages et bouton d'envoi présents dans la configuration ; données locales hors du dépôt Git
$conf = (string) file_get_contents(__DIR__ . '/../plugin_info/configuration.php');
check('R-CONF configuration : journal, envoi GitHub, dépôt, jeton masqué, bouton « Envoyer maintenant »',
	strpos($conf, 'data-l1key="journal_on"') !== false && strpos($conf, 'data-l1key="github_on"') !== false && strpos($conf, 'data-l1key="github_repo"') !== false
	&& preg_match('/<input[^>]*type="password"[^>]*data-l1key="github_token"|<input[^>]*data-l1key="github_token"[^>]*type="password"/', $conf) === 1
	&& strpos($conf, 'id="emSendNow"') !== false && strpos($conf, "action: 'journal_send_now'") !== false);
$gi = (string) @file_get_contents(__DIR__ . '/../.gitignore');
check('R-CONF .gitignore : le dossier data/ (journal local) n\'est jamais versé au dépôt public', preg_match('/^data\/\s*$/m', $gi) === 1);

$info = json_decode((string) file_get_contents(__DIR__ . '/../plugin_info/info.json'), true);
check('R-INFO plugin_info/info.json est un JSON valide avec id et version', is_array($info) && ($info['id'] ?? '') === 'energyManager' && preg_match('/^\d+\.\d+\.\d+$/', (string) ($info['version'] ?? '')) === 1);

echo PHP_EOL . ($fail === 0 ? 'Tous les tests passent.' : $fail . ' test(s) en échec.') . PHP_EOL;
exit($fail === 0 ? 0 : 1);
