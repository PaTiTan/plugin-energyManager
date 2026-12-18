<?php
/* This file is part of Jeedom.
 *
 * Jeedom is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * Jeedom is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with Jeedom. If not, see <http://www.gnu.org/licenses/>.
 */

/**
 * Client GitHub minimal du journal détaillé : lire un dépôt (est-il privé ?) et y déposer un fichier (API « contents »).
 * Classe pure : le transport HTTP est injectable (tests/github_test.php), curl par défaut.
 * Le jeton n'apparaît jamais dans un texte renvoyé (remplacé par ***).
 */
class energyManagerGithub {

	const API = 'https://api.github.com';

	/** @var string propriétaire/dépôt */
	private $_repo;
	/** @var string */
	private $_token;
	/** @var callable transport : (méthode, url, en-têtes, corps) => array('code' => int, 'body' => string, 'error' => string) */
	private $_http;

	public function __construct($_repo, $_token, ?callable $_http = null) {
		$this->_repo = self::normalizeRepo((string) $_repo);
		$this->_token = trim((string) $_token);
		$this->_http = ($_http !== null) ? $_http : array(self::class, 'curlHttp');
	}

	/**
	 * « propriétaire/dépôt » depuis ce que l'utilisateur a saisi : le nom seul, ou l'adresse copiée du navigateur
	 * (https://github.com/…, .git ou / final, espaces). Chaîne vide si ce n'est pas un dépôt GitHub lisible.
	 */
	public static function normalizeRepo($_s) {
		$s = trim((string) $_s);
		$s = (string) preg_replace('#^git@github\.com:#i', '', $s);
		$s = (string) preg_replace('#^https?://#i', '', $s);
		$s = (string) preg_replace('#^(www\.)?github\.com/#i', '', $s);
		$s = rtrim($s, '/');
		if (strtolower(substr($s, -4)) === '.git') {
			$s = substr($s, 0, -4);
		}
		return (preg_match('#^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$#', $s) === 1) ? $s : '';
	}

	/**
	 * Lecture du dépôt.
	 * @return array{ok: bool, code: int, private: ?bool, error: string}
	 */
	public function repo() {
		$r = $this->call('GET', self::API . '/repos/' . $this->_repo, 'application/vnd.github+json', null);
		if ($r['code'] !== 200) {
			return array('ok' => false, 'code' => $r['code'], 'private' => null, 'error' => $this->clean(self::errorText($r['code'], $r['body'], $r['error'])));
		}
		$d = json_decode($r['body'], true);
		if (!is_array($d) || !isset($d['private']) || !is_bool($d['private'])) {
			return array('ok' => false, 'code' => 200, 'private' => null, 'error' => 'réponse de GitHub illisible : impossible de savoir si le dépôt est privé');
		}
		return array('ok' => true, 'code' => 200, 'private' => $d['private'], 'error' => '');
	}

	/**
	 * Crée ou remplace un fichier du dépôt (branche par défaut). Le sha d'un fichier existant est lu en mode « object »,
	 * valable jusqu'à 100 Mo (le mode par défaut refuse les fichiers de plus de 1 Mo).
	 * @return array{ok: bool, code: int, error: string}
	 */
	public function put($_path, $_bytes, $_message) {
		$url = self::API . '/repos/' . $this->_repo . '/contents/' . implode('/', array_map('rawurlencode', explode('/', (string) $_path)));
		$g = $this->call('GET', $url, 'application/vnd.github.object+json', null);
		$sha = null;
		if ($g['code'] === 200) {
			$d = json_decode($g['body'], true);
			if (is_array($d) && isset($d['sha']) && is_string($d['sha'])) {
				$sha = $d['sha'];
			}
		} elseif ($g['code'] !== 404) {
			return array('ok' => false, 'code' => $g['code'], 'error' => $this->clean(self::errorText($g['code'], $g['body'], $g['error'])));
		}
		$body = array('message' => (string) $_message, 'content' => base64_encode((string) $_bytes));
		if ($sha !== null) {
			$body['sha'] = $sha;
		}
		$p = $this->call('PUT', $url, 'application/vnd.github+json', (string) json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
		if ($p['code'] === 200 || $p['code'] === 201) {
			return array('ok' => true, 'code' => $p['code'], 'error' => '');
		}
		return array('ok' => false, 'code' => $p['code'], 'error' => $this->clean(self::errorText($p['code'], $p['body'], $p['error'])));
	}

	/** Texte d'erreur en français à partir du code HTTP (0 : pas de réponse), du corps de la réponse et de l'erreur réseau. */
	public static function errorText($_code, $_body, $_netError) {
		$d = json_decode((string) $_body, true);
		$msg = (is_array($d) && isset($d['message']) && is_string($d['message'])) ? trim($d['message']) : '';
		$tail = ($msg !== '') ? ' : ' . $msg : '';
		switch ((int) $_code) {
			case 0:
				return 'GitHub injoignable (réseau' . (trim((string) $_netError) !== '' ? ' : ' . trim((string) $_netError) : '') . ')';
			case 401:
				return 'jeton GitHub refusé ou expiré (401)';
			case 403:
				return 'accès refusé par GitHub (403) : vérifie les droits du jeton (Contents : Read and write)';
			case 404:
				return 'dépôt GitHub introuvable (404) : vérifie le nom du dépôt et les droits du jeton';
			case 422:
				return 'GitHub a refusé le fichier (422)' . $tail;
		}
		return 'GitHub a répondu ' . (int) $_code . $tail;
	}

	/**
	 * Transport par défaut (curl) : connexion 10 s, 60 s au plus par requête.
	 * @param string[] $_headers
	 * @return array{code: int, body: string, error: string}
	 */
	public static function curlHttp($_method, $_url, array $_headers, $_body) {
		if (!function_exists('curl_init')) {
			return array('code' => 0, 'body' => '', 'error' => 'extension PHP curl absente');
		}
		$ch = curl_init((string) $_url);
		$opts = array(
			CURLOPT_CUSTOMREQUEST => (string) $_method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $_headers,
			CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 60,
		);
		if ($_body !== null) {
			$opts[CURLOPT_POSTFIELDS] = (string) $_body;
		}
		curl_setopt_array($ch, $opts);
		$out = curl_exec($ch);
		$code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
		$err = curl_error($ch);
		curl_close($ch);
		return array('code' => ($out === false) ? 0 : $code, 'body' => is_string($out) ? $out : '', 'error' => (string) $err);
	}

	/**
	 * @return array{code: int, body: string, error: string}
	 */
	private function call($_method, $_url, $_accept, $_body) {
		$headers = array(
			'Authorization: Bearer ' . $this->_token,
			'Accept: ' . $_accept,
			'X-GitHub-Api-Version: 2022-11-28',
			'User-Agent: energyManager-jeedom',
		);
		if ($_body !== null) {
			$headers[] = 'Content-Type: application/json';
		}
		try {
			$r = call_user_func($this->_http, $_method, $_url, $headers, $_body);
		} catch (Throwable $e) {
			$r = array('code' => 0, 'body' => '', 'error' => $e->getMessage());
		}
		return array(
			'code' => (is_array($r) && isset($r['code'])) ? (int) $r['code'] : 0,
			'body' => (is_array($r) && isset($r['body'])) ? (string) $r['body'] : '',
			'error' => (is_array($r) && isset($r['error'])) ? (string) $r['error'] : '',
		);
	}

	/** Retire le jeton d'un texte. */
	private function clean($_text) {
		return ($this->_token !== '') ? str_replace($this->_token, '***', (string) $_text) : (string) $_text;
	}
}
