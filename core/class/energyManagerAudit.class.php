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
