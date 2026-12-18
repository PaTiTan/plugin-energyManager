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
	const MAJ_STATE = array('cfg', 'forecast_hourly', 'forecast_tomorrow', 'cons_hourly', 'season', 'clim_group_modes');

	/** Dossier du journal : data/journal du plugin (gardé par la sauvegarde de Jeedom, ignoré par Git). */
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

	/* ****************************** Instantané ***************************** */

	/**
	 * Photo de l'installation au moment de l'envoi : versions, réglages Jeedom utiles, démon, configuration du plugin (en clair,
	 * sauf le jeton GitHub et l'URL du webhook Discord), équipements et leurs commandes, commandes liées, état interne (cache).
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
