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
 * Journal détaillé (partie Jeedom) : fichiers du journal, instantané, envoi vers un dépôt GitHub privé.
 * Les règles pures sont dans energyManagerJournal, le client HTTP dans energyManagerGithub.
 * Classe purement statique, jamais instanciée : elle prolonge energyManager pour en partager les outils (protégés),
 * comme energyManagerCycle. Aucune propriété statique (sinon préfixe « _ » obligatoire, voir tests/jeedom_rules_test.php).
 * Rien ici ne doit retarder ni casser un cycle de pilotage : chaque méthode publique attrape ses erreurs.
 */
class energyManagerAudit extends energyManager {

	/** Commandes info du Gestionnaire réécrites dans le journal quand leur valeur change (lignes « maj »). */
	const MAJ_CMDS = array('plan', 'ecs_plan', 'bilan', 'dialog', 'habits_text', 'charge_level_why', 'reserve_text', 'batt_eff_text',
		'limits_max', 'limits_cap', 'day_energy', 'vacation');
	/** Parties lentes de l'état du cycle réécrites quand elles changent (lignes « maj »). */
	const MAJ_STATE = array('cfg', 'forecast_raw', 'forecast_rebase', 'forecast_hourly', 'forecast_tomorrow', 'cons_hourly', 'season', 'clim_group_modes');

	/** Dossier du journal : data/journal du plugin (exclu des sauvegardes de Jeedom, voir energyManager::backupExclude ; ignoré par Git). */
	public static function dir() {
		return dirname(__DIR__, 2) . '/data/journal';
	}

	/* ****************************** Écriture ***************************** */

	/**
	 * Ligne d'un cycle, puis lignes « maj » des données lentes qui ont changé, en une seule écriture.
	 * @param array<string, mixed> $_state
	 * @param array<string, mixed> $_result
	 * @param array<string, mixed> $_meta voir energyManagerJournal::cycleLine (ext est complété ici)
	 * @return bool false si l'écriture est impossible (alerte une fois par jour), jamais d'exception
	 */
	public static function writeCycle(array $_state, array $_result, array $_meta) {
		try {
			if (!self::journalOn()) {
				return true;
			}
			$now = isset($_state['now']) ? (int) $_state['now'] : time();
			$_meta['ext'] = self::extValues();
			$text = energyManagerJournal::encode(energyManagerJournal::cycleLine($_state, $_result, $_meta));
			$day = energyManagerJournal::dayOf($now);
			$ch = energyManagerJournal::changes(self::slowValues($_state), self::cacheJson('energyManager::journal_sig'), $day);
			foreach ($ch['lines'] as $k => $v) {
				$text .= energyManagerJournal::encode(energyManagerJournal::eventLine($now, 'maj', array('k' => $k, 'v' => $v)));
			}
			if (!self::append($day, $text, $now)) {
				return false;
			}
			if (count($ch['lines']) > 0) {
				cache::set('energyManager::journal_sig', json_encode($ch['store']));
			}
			return true;
		} catch (Throwable $e) {
			self::writeFailed(time());
			return false;
		}
	}

	/**
	 * Ligne d'événement (clic, cycle en erreur).
	 * @param array<string, mixed> $_data
	 */
	public static function writeEvent($_t, $_kind, array $_data) {
		try {
			if (!self::journalOn()) {
				return true;
			}
			return self::append(energyManagerJournal::dayOf((int) $_t), energyManagerJournal::encode(energyManagerJournal::eventLine((int) $_t, $_kind, $_data)), (int) $_t);
		} catch (Throwable $e) {
			return false;
		}
	}

	/**
	 * Commande d'action exécutée sur un équipement du plugin (widget, scénario) : qui a changé quoi.
	 * @param array<string, mixed> $_options
	 */
	public static function userEvent($_eq, $_logicalId, array $_options) {
		$v = null;
		foreach (array('slider', 'message', 'select') as $k) {
			if (array_key_exists($k, $_options)) {
				$v = $_options[$k];
				break;
			}
		}
		self::writeEvent(time(), 'action', array('eq' => is_object($_eq) ? (int) $_eq->getId() : 0, 'cmd' => (string) $_logicalId, 'v' => $v));
	}

	private static function journalOn() {
		return (string) self::cfg('journal_on', 1) !== '0';
	}

	private static function append($_day, $_text, $_now) {
		if ($_text === '') {
			return true;
		}
		$dir = self::dir();
		// un fichier à la place du dossier : échec sans appeler mkdir (qui avertirait à chaque cycle)
		if (!is_dir($dir) && (file_exists($dir) || (!@mkdir($dir, 0775, true) && !is_dir($dir)))) {
			self::writeFailed($_now);
			return false;
		}
		if (@file_put_contents($dir . '/' . $_day . '.jsonl', $_text, FILE_APPEND | LOCK_EX) === false) {
			self::writeFailed($_now);
			return false;
		}
		return true;
	}

	/** Écriture impossible : une alerte par jour au plus (le cycle continue). */
	private static function writeFailed($_now) {
		try {
			$day = energyManagerJournal::dayOf((int) $_now);
			if ((string) cache::byKey('energyManager::journal_write_alert')->getValue('') === $day) {
				return;
			}
			cache::set('energyManager::journal_write_alert', $day);
			self::notify('warning', 'Journal détaillé : écriture impossible dans ' . self::dir() . '.');
		} catch (Throwable $e) {
		}
	}

	/**
	 * Configuration du plugin : celle du cycle s'il est en cours, sinon relue en base.
	 * @return array<string, mixed>
	 */
	protected static function pluginConfig() {
		if (is_array(self::$_cfgMemo)) {
			return self::$_cfgMemo;
		}
		$m = array();
		$rows = DB::Prepare('SELECT `key`, `value` FROM `config` WHERE `plugin` = :plugin', array('plugin' => 'energyManager'), DB::FETCH_TYPE_ALL);
		foreach (is_array($rows) ? $rows : array() as $r) {
			$v = $r['value'];
			if (is_string($v) && $v !== '' && ($v[0] === '{' || $v[0] === '[')) {
				$d = json_decode($v, true);
				if (is_array($d)) {
					$v = $d;
				}
			}
			$m[$r['key']] = $v;
		}
		return $m;
	}

	/**
	 * Valeur brute de chaque commande info référencée (#…#) dans la configuration du plugin et de ses équipements.
	 * @return array<string, mixed> référence => valeur (null si introuvable)
	 */
	private static function extValues() {
		$src = array(self::pluginConfig());
		foreach (self::eqList() as $eq) {
			$src[] = $eq->getConfiguration();
		}
		$out = array();
		foreach (energyManagerJournal::cmdRefs($src) as $ref) {
			$cmd = self::resolveCmd($ref);
			if ($cmd === null) {
				$out[$ref] = null;
				continue;
			}
			if ($cmd->getType() !== 'info') {
				continue;
			}
			$r = self::readCmdObj($cmd);
			$out[$ref] = ($r === null) ? null : $r['value'];
		}
		return $out;
	}

	/* ****************************** Envoi vers GitHub ***************************** */

	/** Texte de refus quand le dépôt est public (les données révèlent les habitudes du foyer). */
	const PUBLIC_REFUSED = 'dépôt public : envoi refusé (les données révèlent les habitudes du foyer)';

	/**
	 * Tâche horaire (hh:05, tâche Jeedom propre au plugin) : compresse les jours terminés, purge au-delà de 7 jours, puis envoie
	 * chaque jour terminé pas encore envoyé (rattrapage), l'état et le journal Jeedom avec le dernier. Un échec est retenté l'heure suivante.
	 */
	public static function task($_now, ?callable $_http = null) {
		$_now = (int) $_now;
		$today = energyManagerJournal::dayOf($_now);
		try {
			self::compressClosedDays($today);
			self::purge($today);
		} catch (Throwable $e) {
			log::add('energyManager', 'warning', 'Journal détaillé : rangement des fichiers impossible (' . $e->getMessage() . ').');
		}
		if ((string) self::cfg('github_on', 0) !== '1') {
			return;
		}
		try {
			self::sendDays($_now, $today, $_http);
		} catch (Throwable $e) {
			log::add('energyManager', 'error', 'Envoi GitHub : ' . $e->getMessage());
		}
		// la veille n'est toujours pas envoyée en début d'après-midi : on prévient (une alerte par jour au plus)
		$yesterday = energyManagerJournal::dayOf((int) strtotime($today . ' 12:00:00 -1 day'));
		if ((int) date('G', $_now) >= 12 && (string) self::cfg('github_last_day', '') < $yesterday) {
			$err = (string) self::cfg('github_last_err', '');
			self::alertOnce('Envoi GitHub : la journée du ' . $yesterday . ' n\'est pas encore envoyée' . ($err !== '' ? ' (' . $err . ')' : '') . '.', $_now);
		}
	}

	/**
	 * Bouton « Envoyer maintenant » : journal du jour en cours, état et journal Jeedom, dans le dossier du jour (l'envoi de la nuit
	 * les remplacera par la journée complète). Ne demande pas que l'envoi quotidien soit coché : il sert aussi de test.
	 * @return array{ok: bool, text: string}
	 */
	public static function sendNow($_now, ?callable $_http = null) {
		$_now = (int) $_now;
		@set_time_limit(300);
		$gh = self::client($_http);
		if ($gh === null) {
			return array('ok' => false, 'text' => 'Renseigne le dépôt GitHub (privé) et le jeton, puis sauvegarde la configuration.');
		}
		$lock = self::lock();
		if ($lock === null) {
			return array('ok' => false, 'text' => 'Un envoi est déjà en cours, réessaie dans une minute.');
		}
		try {
			$err = self::repoCheck($gh, $_now, false);
			if ($err === '') {
				$day = energyManagerJournal::dayOf($_now);
				$files = array();
				$j = self::dayFile($day);
				if ($j !== null) {
					$files['journal.jsonl.gz'] = $j;
				}
				$files += self::stateFiles($_now);
				$err = self::upload($gh, $day, $files, 'energyManager : envoi immédiat ' . date('Y-m-d H:i', $_now), $_now);
			}
		} catch (Throwable $e) {
			$err = 'erreur interne : ' . $e->getMessage();
		} finally {
			self::unlock($lock);
		}
		config::save('github_last_err', $err, 'energyManager');
		if ($err !== '') {
			return array('ok' => false, 'text' => 'Envoi impossible : ' . $err . '.');
		}
		config::save('github_last_ok', date('Y-m-d H:i', $_now), 'energyManager');
		return array('ok' => true, 'text' => 'Envoyé à ' . date('H:i', $_now) . ' dans ' . dirname(energyManagerJournal::repoPath(energyManagerJournal::dayOf($_now), 'x')) . '/.');
	}

	/** Tâche Jeedom de l'envoi (energyManager::journalTask, hh:05), créée ou corrigée à l'installation et à la mise à jour. */
	public static function ensureCron() {
		$c = cron::byClassAndFunction('energyManager', 'journalTask');
		if (!is_object($c)) {
			$c = new cron();
			$c->setClass('energyManager');
			$c->setFunction('journalTask');
		}
		$c->setEnable(1);
		$c->setDeamon(0);
		$c->setSchedule('5 * * * *');
		$c->setTimeout(10);
		$c->save();
	}

	private static function sendDays($_now, $_today, ?callable $_http) {
		$gh = self::client($_http);
		if ($gh === null) {
			config::save('github_last_err', 'dépôt ou jeton GitHub non renseigné', 'energyManager');
			return;
		}
		$lock = self::lock();
		if ($lock === null) {
			return; // le bouton « Envoyer maintenant » est en train d'envoyer : on réessaiera l'heure suivante
		}
		try {
			$err = self::repoCheck($gh, $_now, true);
			if ($err !== '') {
				config::save('github_last_err', $err, 'energyManager');
				return;
			}
			$yesterday = energyManagerJournal::dayOf((int) strtotime($_today . ' 12:00:00 -1 day'));
			$days = energyManagerJournal::daysToSend(array_merge(self::localDays(), array($yesterday)), (string) self::cfg('github_last_day', ''), $_today);
			$last = count($days) - 1;
			foreach ($days as $i => $day) {
				$files = array();
				$j = self::dayFile($day);
				if ($j !== null) {
					$files['journal.jsonl.gz'] = $j;
				}
				if ($i === $last) {
					$files += self::stateFiles($_now);
				}
				$err = self::upload($gh, $day, $files, 'energyManager : journée ' . $day, $_now);
				if ($err !== '') {
					config::save('github_last_err', $err, 'energyManager');
					log::add('energyManager', 'warning', 'Envoi GitHub de la journée du ' . $day . ' : ' . $err . ' (nouvel essai dans une heure).');
					return;
				}
				config::save('github_last_day', $day, 'energyManager');
				config::save('github_last_ok', date('Y-m-d H:i', $_now), 'energyManager');
				config::save('github_last_err', '', 'energyManager');
				log::add('energyManager', 'info', 'Envoi GitHub : journée du ' . $day . ' envoyée (' . implode(', ', array_keys($files)) . ').');
			}
		} finally {
			self::unlock($lock);
		}
	}

	/** Client GitHub d'après la configuration ; null si le dépôt ou le jeton manque. */
	private static function client(?callable $_http) {
		$repo = energyManagerGithub::normalizeRepo((string) self::cfg('github_repo', ''));
		$token = trim((string) self::cfg('github_token', ''));
		if ($repo === '' || $token === '') {
			return null;
		}
		return new energyManagerGithub($repo, $token, $_http);
	}

	/**
	 * Dépôt lisible et privé ? '' si oui, sinon le texte de l'erreur ; jeton refusé, dépôt introuvable ou public : alerte du jour.
	 */
	private static function repoCheck(energyManagerGithub $_gh, $_now, $_alert) {
		$r = $_gh->repo();
		if (!$r['ok']) {
			if ($_alert && in_array($r['code'], array(401, 403, 404), true)) {
				self::alertOnce('Envoi GitHub impossible : ' . $r['error'] . '.', $_now);
			}
			return $r['error'];
		}
		if ($r['private'] !== true) {
			if ($_alert) {
				self::alertOnce('Envoi GitHub refusé : ' . self::PUBLIC_REFUSED . '.', $_now);
			}
			return self::PUBLIC_REFUSED;
		}
		return '';
	}

	/**
	 * Dépose les fichiers d'un jour. Un fichier anormalement gros est sauté (alerte), les autres partent.
	 * @param array<string, string> $_files nom => contenu compressé
	 * @return string '' si tout est parti, sinon le texte de la première erreur
	 */
	private static function upload(energyManagerGithub $_gh, $_day, array $_files, $_message, $_now) {
		foreach ($_files as $name => $bytes) {
			$path = energyManagerJournal::repoPath($_day, $name);
			if (energyManagerJournal::tooBig(strlen($bytes))) {
				self::alertOnce('Envoi GitHub : ' . $path . ' fait ' . round(strlen($bytes) / 1048576) . ' Mo compressé, il n\'est pas envoyé (anormal).', $_now);
				continue;
			}
			$r = $_gh->put($path, $bytes, $_message);
			if (!$r['ok']) {
				return $r['error'];
			}
		}
		return '';
	}

	/**
	 * État et journal Jeedom, compressés.
	 * @return array<string, string>
	 */
	private static function stateFiles($_now) {
		$state = json_encode(self::snapshot($_now), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
		return array('etat.json.gz' => (string) gzencode((string) $state, 6), 'jeedom.log.gz' => (string) gzencode(self::jeedomLog(), 6));
	}

	/** Journal compressé d'un jour (fichier .gz du jour terminé, ou fichier du jour en cours compressé à la volée) ; null s'il n'existe pas. */
	private static function dayFile($_day) {
		$gz = self::dir() . '/' . $_day . '.jsonl.gz';
		$raw = self::dir() . '/' . $_day . '.jsonl';
		if (is_file($gz) && !is_file($raw)) {
			return (string) file_get_contents($gz);
		}
		if (is_file($raw)) {
			$prev = is_file($gz) ? (string) gzdecode((string) file_get_contents($gz)) : '';
			return self::gzFile($raw, $prev);
		}
		return null;
	}

	/** Compresse un fichier par morceaux (un journal du jour peut peser des dizaines de Mo), précédé de $_prefix. */
	private static function gzFile($_path, $_prefix = '') {
		$z = deflate_init(ZLIB_ENCODING_GZIP, array('level' => 6));
		$out = ($_prefix !== '') ? (string) deflate_add($z, $_prefix, ZLIB_NO_FLUSH) : '';
		$h = fopen($_path, 'rb');
		if ($h !== false) {
			while (!feof($h)) {
				$chunk = fread($h, 1048576);
				if ($chunk === false) {
					break;
				}
				$out .= (string) deflate_add($z, $chunk, ZLIB_NO_FLUSH);
			}
			fclose($h);
		}
		return $out . (string) deflate_add($z, '', ZLIB_FINISH);
	}

	/** Jours terminés : AAAA-MM-JJ.jsonl compressé en AAAA-MM-JJ.jsonl.gz (un .gz déjà là est complété). */
	private static function compressClosedDays($_today) {
		$list = glob(self::dir() . '/????-??-??.jsonl');
		foreach (is_array($list) ? $list : array() as $f) {
			$day = basename((string) $f, '.jsonl');
			if ($day >= $_today) {
				continue;
			}
			$gz = self::dayFile($day);
			$tmp = self::dir() . '/' . $day . '.jsonl.gz.tmp';
			if ($gz !== null && file_put_contents($tmp, $gz) !== false && rename($tmp, self::dir() . '/' . $day . '.jsonl.gz')) {
				unlink((string) $f);
			}
		}
	}

	/** Supprime les jours de plus de 7 jours. */
	private static function purge($_today) {
		foreach (energyManagerJournal::toPurge(self::localDays(), $_today) as $day) {
			foreach (array('.jsonl', '.jsonl.gz') as $ext) {
				if (is_file(self::dir() . '/' . $day . $ext)) {
					unlink(self::dir() . '/' . $day . $ext);
				}
			}
		}
	}

	/**
	 * Jours présents sur le serveur.
	 * @return string[]
	 */
	private static function localDays() {
		$out = array();
		$list = glob(self::dir() . '/????-??-??.jsonl*');
		foreach (is_array($list) ? $list : array() as $f) {
			if (preg_match('/(\d{4}-\d{2}-\d{2})\.jsonl(\.gz)?$/', (string) $f, $m)) {
				$out[$m[1]] = true;
			}
		}
		return array_keys($out);
	}

	/** Verrou des envois (nuit et bouton) ; null s'il est déjà pris. @return resource|null */
	private static function lock() {
		$dir = self::dir();
		if (!is_dir($dir) && (file_exists($dir) || (!@mkdir($dir, 0775, true) && !is_dir($dir)))) {
			return null;
		}
		$h = @fopen($dir . '/send.lock', 'c');
		if ($h === false) {
			return null;
		}
		if (!flock($h, LOCK_EX | LOCK_NB)) {
			fclose($h);
			return null;
		}
		return $h;
	}

	/** @param resource $_h */
	private static function unlock($_h) {
		flock($_h, LOCK_UN);
		fclose($_h);
	}

	/** Alerte d'envoi : une par jour au plus (journal Jeedom, message, Discord). */
	private static function alertOnce($_text, $_now) {
		$day = energyManagerJournal::dayOf((int) $_now);
		if ((string) cache::byKey('energyManager::journal_alert')->getValue('') === $day) {
			log::add('energyManager', 'warning', $_text);
			return;
		}
		cache::set('energyManager::journal_alert', $day);
		self::notify('warning', $_text);
	}

	/* ****************************** Instantané ***************************** */

	/**
	 * Photo de l'installation au moment de l'envoi : versions, réglages Jeedom utiles, démon, configuration du plugin (en clair,
	 * sauf le jeton GitHub, la clé API du plugin et l'URL du webhook Discord), équipements et leurs commandes, commandes liées, état interne (cache).
	 * @return array<string, mixed>
	 */
	public static function snapshot($_now) {
		$infoFile = dirname(__DIR__, 2) . '/plugin_info/info.json';
		$info = is_file($infoFile) ? json_decode((string) file_get_contents($infoFile), true) : null;
		$demon = '';
		try {
			$di = self::deamon_info();
			$demon = (string) $di['state'];
		} catch (Throwable $e) {
		}
		$cfg = self::pluginConfig();
		$eqs = self::eqList();
		$ids = array();
		$equips = array();
		foreach ($eqs as $eq) {
			$ids[] = $eq->getId();
			$cmds = array();
			foreach (cmd::byEqLogicId($eq->getId()) as $c) {
				$cmds[] = self::cmdInfo($c);
			}
			$equips[] = array('id' => (int) $eq->getId(), 'nom' => $eq->getName(), 'type' => $eq->getConfiguration('eqType', ''),
				'actif' => (int) $eq->getIsEnable(), 'configuration' => $eq->getConfiguration(), 'commandes' => $cmds);
		}
		return array(
			'genere' => date('c', (int) $_now),
			'fuseau' => date_default_timezone_get(),
			'versions' => array(
				'plugin' => (is_array($info) && isset($info['version'])) ? (string) $info['version'] : '',
				'jeedom' => self::safe(function () { return (string) jeedom::version(); }, ''),
				'php' => PHP_VERSION,
			),
			'jeedom' => array(
				'log_niveau' => self::safe(function () { return log::getLogLevel('energyManager'); }, null),
				'maxLineLog' => config::byKey('maxLineLog'),
				'historyArchiveTime' => config::byKey('historyArchiveTime'),
			),
			'demon' => $demon,
			'reglages' => energyManagerJournal::mask($cfg),
			'equipements' => $equips,
			'commandes_externes' => self::linkedCommands($cfg, $eqs),
			'cache' => self::cacheValues($ids),
		);
	}

	/** Contenu du journal Jeedom du plugin (ce que Jeedom en a gardé), '' s'il est illisible. */
	public static function jeedomLog() {
		try {
			$f = (string) log::getPathToLog('energyManager');
			return is_file($f) ? (string) file_get_contents($f) : '';
		} catch (Throwable $e) {
			return '';
		}
	}

	/**
	 * Valeur rendue par $_fn, ou $_default si elle échoue (méthode du cœur absente d'une ancienne version de Jeedom...).
	 * @return mixed
	 */
	private static function safe(callable $_fn, $_default) {
		try {
			return $_fn();
		} catch (Throwable $e) {
			return $_default;
		}
	}

	/**
	 * Description et valeur d'une commande.
	 * @return array<string, mixed>
	 */
	private static function cmdInfo($_cmd) {
		$isInfo = ($_cmd->getType() === 'info');
		$r = $isInfo ? self::readCmdObj($_cmd) : null;
		return array(
			'id' => (int) $_cmd->getId(), 'logicalId' => (string) $_cmd->getLogicalId(), 'nom' => (string) $_cmd->getName(),
			'type' => (string) $_cmd->getType(), 'sousType' => (string) $_cmd->getSubType(), 'unite' => (string) $_cmd->getUnite(),
			'valeur' => ($r === null) ? null : $r['value'], 'date' => $isInfo ? $_cmd->getCollectDate() : null,
			'historisee' => (int) $_cmd->getIsHistorized(),
		);
	}

	/**
	 * Commandes liées au plugin : références #…# de ses réglages et des réglages des équipements, et toutes les commandes des
	 * équipements désignés par leur identifiant (Solcast, split MQTT d'une clim, voiture). « sources » : où elles sont citées.
	 * @param array<string, mixed> $_cfg
	 * @param array<int, mixed> $_eqs
	 * @return array<int, array<string, mixed>>
	 */
	private static function linkedCommands(array $_cfg, array $_eqs) {
		$out = array();
		$add = function ($ref, $cmd, $source) use (&$out) {
			if (!isset($out[$ref])) {
				$e = is_object($cmd) ? self::cmdInfo($cmd) : array('id' => null, 'valeur' => null);
				$out[$ref] = array('ref' => $ref, 'nom' => is_object($cmd) ? (string) $cmd->getHumanName() : '', 'sources' => array()) + $e;
			}
			if (!in_array($source, $out[$ref]['sources'], true)) {
				$out[$ref]['sources'][] = $source;
			}
		};
		$byEq = function ($eqId, $source) use ($add) {
			if (!is_numeric($eqId) || (int) $eqId <= 0) {
				return;
			}
			foreach (cmd::byEqLogicId((int) $eqId) as $c) {
				$add('#' . $c->getId() . '#', $c, $source);
			}
		};
		foreach ($_cfg as $k => $v) {
			foreach (energyManagerJournal::cmdRefs($v) as $ref) {
				$add($ref, self::resolveCmd($ref), (string) $k);
			}
		}
		$byEq(isset($_cfg['solcast_eqlogic']) ? $_cfg['solcast_eqlogic'] : '', 'solcast_eqlogic');
		foreach ($_eqs as $eq) {
			foreach ((array) $eq->getConfiguration() as $k => $v) {
				$src = 'eq' . $eq->getId() . ':' . $k;
				foreach (energyManagerJournal::cmdRefs($v) as $ref) {
					$add($ref, self::resolveCmd($ref), $src);
				}
				if ($k === 'clim_eqlogic' || $k === 'tesla_eqlogic_id') {
					$byEq($v, $src);
				}
			}
		}
		return array_values($out);
	}

	/**
	 * Valeurs du cache du plugin (JSON décodé), clés vides omises.
	 * @param array<int|string> $_ids
	 * @return array<string, mixed>
	 */
	private static function cacheValues(array $_ids) {
		$out = array();
		foreach (energyManagerJournal::cacheKeys($_ids) as $k) {
			$v = cache::byKey($k)->getValue('');
			if ($v === '' || $v === null) {
				continue;
			}
			if (is_string($v) && ($v[0] === '{' || $v[0] === '[')) {
				$d = json_decode($v, true);
				$v = is_array($d) ? $d : $v;
			}
			$out[$k] = $v;
		}
		return $out;
	}

	/**
	 * Données lentes suivies par les lignes « maj ».
	 * @param array<string, mixed> $_state
	 * @return array<string, mixed>
	 */
	private static function slowValues(array $_state) {
		$v = array();
		foreach (self::MAJ_STATE as $k) {
			$v[$k] = array_key_exists($k, $_state) ? $_state[$k] : null;
		}
		$v['equips'] = energyManagerJournal::equipStatic((isset($_state['all_equips']) && is_array($_state['all_equips'])) ? $_state['all_equips'] : array());
		$main = self::mainEq();
		if (is_object($main)) {
			foreach (self::MAJ_CMDS as $lid) {
				$r = self::readCmdObj($main->getCmd('info', $lid));
				$val = ($r === null) ? null : $r['value'];
				if (is_string($val) && $val !== '' && ($val[0] === '{' || $val[0] === '[')) {
					$d = json_decode($val, true);
					$val = is_array($d) ? $d : $val;
				}
				$v[$lid] = $val;
			}
		}
		return $v;
	}
}
