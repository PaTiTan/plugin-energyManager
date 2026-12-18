<?php
/**
 * Tests du client GitHub du journal (sans réseau) : nom du dépôt, en-têtes, lecture du dépôt, dépôt d'un fichier,
 * textes d'erreur, jeton jamais affiché.
 * Lancer :  php tests/github_test.php
 */
error_reporting(E_ALL);
require_once __DIR__ . '/../core/class/energyManagerGithub.class.php';

$fail = 0;
function check($name, $cond) {
	global $fail;
	echo ($cond ? '[ OK ] ' : '[FAIL] ') . $name . PHP_EOL;
	if (!$cond) {
		$fail++;
	}
}
set_error_handler(function ($no, $str, $file, $line) {
	global $fail;
	echo '[FAIL] PHP ' . $no . ' : ' . $str . ' (' . basename($file) . ':' . $line . ')' . PHP_EOL;
	$fail++;
	return true;
});

$G = 'energyManagerGithub';

/**
 * Faux transport : répond selon « MÉTHODE url » (sinon 500) et garde chaque appel.
 * @param array<string, array{0: int, 1: string, 2?: string}> $_answers
 */
function fake(array $_answers, array &$_calls) {
	return function ($method, $url, array $headers, $body) use ($_answers, &$_calls) {
		$_calls[] = array('method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body);
		$k = $method . ' ' . $url;
		if (!isset($_answers[$k])) {
			return array('code' => 500, 'body' => '', 'error' => '');
		}
		$a = $_answers[$k];
		return array('code' => $a[0], 'body' => $a[1], 'error' => isset($a[2]) ? $a[2] : '');
	};
}
$API = 'https://api.github.com/repos/o/r';
$PATH = '2026/12/2026-12-18/journal.jsonl.gz';

/* ---------- Nom du dépôt ---------- */
check('G1 propriétaire/dépôt gardé tel quel', $G::normalizeRepo('owner/repo') === 'owner/repo');
check('G1b adresse copiée du navigateur (espaces, .git, / final)', $G::normalizeRepo(' https://github.com/Owner/my.repo.git/ ') === 'Owner/my.repo');
check('G1c adresse sans https', $G::normalizeRepo('github.com/a/b') === 'a/b');
check('G1d illisible ou autre site : vide', $G::normalizeRepo('a b/c') === '' && $G::normalizeRepo('owner') === '' && $G::normalizeRepo('https://exemple.com/a/b') === '' && $G::normalizeRepo('') === '');

/* ---------- En-têtes ---------- */
$calls = array();
$gh = new $G('o/r', " ghp_abc\n", fake(array('GET ' . $API => array(200, '{"private":true}')), $calls));
$gh->repo();
$h = $calls[0]['headers'];
check('G2 jeton nettoyé (espaces, retour à la ligne) dans l\'en-tête', in_array('Authorization: Bearer ghp_abc', $h, true));
check('G2b en-têtes demandés par GitHub', in_array('User-Agent: energyManager-jeedom', $h, true) && in_array('X-GitHub-Api-Version: 2022-11-28', $h, true)
	&& in_array('Accept: application/vnd.github+json', $h, true));

/* ---------- Lecture du dépôt ---------- */
$calls = array();
$r = (new $G('o/r', 'jeton_test_42', fake(array('GET ' . $API => array(200, '{"private":true,"default_branch":"main"}')), $calls)))->repo();
check('G3 dépôt privé', $r['ok'] === true && $r['private'] === true && $r['error'] === '' && $r['code'] === 200 && $calls[0]['method'] === 'GET' && $calls[0]['url'] === $API);
$r = (new $G('o/r', 'jeton_test_42', fake(array('GET ' . $API => array(200, '{"private":false}')), $calls)))->repo();
check('G3b dépôt public : lu comme tel', $r['ok'] === true && $r['private'] === false);
$r = (new $G('o/r', 'jeton_test_42', fake(array('GET ' . $API => array(401, '{"message":"Bad credentials"}')), $calls)))->repo();
check('G3c 401 : jeton refusé', $r['ok'] === false && $r['code'] === 401 && $r['error'] === 'jeton GitHub refusé ou expiré (401)');
$r = (new $G('o/r', 'jeton_test_42', fake(array('GET ' . $API => array(404, '{"message":"Not Found"}')), $calls)))->repo();
check('G3d 404 : dépôt introuvable', $r['ok'] === false && strpos($r['error'], 'dépôt GitHub introuvable (404)') === 0);
$r = (new $G('o/r', 'jeton_test_42', fake(array('GET ' . $API => array(0, '', 'Could not resolve host')), $calls)))->repo();
check('G3e pas de réseau', $r['ok'] === false && $r['error'] === 'GitHub injoignable (réseau : Could not resolve host)');
$r = (new $G('o/r', 'jeton_test_42', fake(array('GET ' . $API => array(200, 'pas du json')), $calls)))->repo();
check('G3f réponse illisible : refus prudent (on ne sait pas s\'il est privé)', $r['ok'] === false && $r['private'] === null && $r['error'] !== '');

/* ---------- Dépôt d'un fichier ---------- */
$calls = array();
$bytes = gzencode("{\"t\":1}\n");
$gh = new $G('o/r', 'jeton_test_42', fake(array('GET ' . $API . '/contents/' . $PATH => array(404, '{"message":"Not Found"}'), 'PUT ' . $API . '/contents/' . $PATH => array(201, '{}')), $calls));
$p = $gh->put($PATH, $bytes, 'energyManager : journée 2026-12-18');
$body = json_decode((string) $calls[1]['body'], true);
check('G4 nouveau fichier : créé', $p['ok'] === true && $p['code'] === 201 && $p['error'] === '');
check('G4b lecture du sha en mode « object » (valable au-delà de 1 Mo)', $calls[0]['method'] === 'GET' && in_array('Accept: application/vnd.github.object+json', $calls[0]['headers'], true));
check('G4c contenu en base64, message transmis, pas de sha', $calls[1]['method'] === 'PUT' && $body['content'] === base64_encode($bytes)
	&& $body['message'] === 'energyManager : journée 2026-12-18' && !array_key_exists('sha', $body));

$calls = array();
$gh = new $G('o/r', 'jeton_test_42', fake(array('GET ' . $API . '/contents/' . $PATH => array(200, '{"sha":"abc123","content":""}'), 'PUT ' . $API . '/contents/' . $PATH => array(200, '{}')), $calls));
$p = $gh->put($PATH, 'x', 'm');
$body = json_decode((string) $calls[1]['body'], true);
check('G5 fichier existant : remplacé avec son sha', $p['ok'] === true && $body['sha'] === 'abc123');

$calls = array();
$gh = new $G('o/r', 'jeton_test_42', fake(array('GET ' . $API . '/contents/' . $PATH => array(404, ''), 'PUT ' . $API . '/contents/' . $PATH => array(422, '{"message":"Invalid request"}')), $calls));
$p = $gh->put($PATH, 'x', 'm');
check('G6 refus 422 avec le message de GitHub', $p['ok'] === false && $p['code'] === 422 && $p['error'] === 'GitHub a refusé le fichier (422) : Invalid request');
$calls = array();
$gh = new $G('o/r', 'jeton_test_42', fake(array('GET ' . $API . '/contents/' . $PATH => array(404, '')), $calls));
$p = $gh->put($PATH, 'x', 'm');
check('G6b autre code, sans message', $p['ok'] === false && $p['error'] === 'GitHub a répondu 500');
$calls = array();
$gh = new $G('o/r', 'jeton_test_42', fake(array('GET ' . $API . '/contents/' . $PATH => array(401, '{"message":"Bad credentials"}')), $calls));
$p = $gh->put($PATH, 'x', 'm');
check('G6c lecture du sha refusée : pas de dépôt du fichier', $p['ok'] === false && $p['code'] === 401 && count($calls) === 1);

/* ---------- Jeton jamais affiché ---------- */
$calls = array();
$gh = new $G('o/r', 'ghp_abc', fake(array('GET ' . $API => array(403, '{"message":"bad ghp_abc"}', 'fail ghp_abc')), $calls));
$r = $gh->repo();
check('G7 jeton absent du texte d\'erreur', strpos($r['error'], 'ghp_abc') === false && strpos($r['error'], '(403)') !== false);
$r = (new $G('o/r', 'ghp_abc', fake(array('GET ' . $API => array(0, '', 'proxy ghp_abc refused')), $calls)))->repo();
check('G7b jeton absent d\'une erreur réseau', strpos($r['error'], 'ghp_abc') === false && strpos($r['error'], '***') !== false);

echo PHP_EOL . ($fail === 0 ? 'Tous les tests passent.' : $fail . ' test(s) en échec.') . PHP_EOL;
exit($fail === 0 ? 0 : 1);
