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
 * Journal détaillé : classe pure (sans Jeedom), testée par tests/journal_test.php.
 * Une ligne JSON par cycle du démon (valeurs brutes : tout ce que le moteur a vu et produit), des lignes « maj » quand une
 * donnée lente change (plan, prévision, bilan…), des lignes d'événement (clics, cycle en erreur).
 * Règles de l'envoi : jours à envoyer, purge, chemins dans le dépôt, clés d'accès retirées de l'instantané.
 */
class energyManagerJournal {

	/** Jours terminés gardés sur le serveur, en plus du jour en cours. */
	const KEEP_DAYS = 7;
	/** Taille maximale d'un fichier envoyé (compressé) : au-delà, c'est anormal, il n'est pas envoyé. */
	const MAX_BYTES = 52428800;
	/** Limites pilotées (suffixe de certaines clés de cache). */
	const LIMITS = array('hoy', 'inv', 'charge');

	/* Clés de cache du plugin, sans le préfixe « energyManager:: ». tests/jeedom_rules_test.php (R-CACHE) vérifie que chaque clé
	   écrite dans les sources y figure. */
	/** Clés simples. */
	const CACHE_FIXED = array('bilan_day', 'bilan_pub', 'cycle_fails', 'day_hist', 'dialog', 'dialog_in', 'dialog_pub', 'ecs_events', 'ecs_plan',
		'eff_state', 'evening_log', 'habits_day', 'hoy_msg_last', 'journal_alert', 'journal_sig', 'journal_write_alert', 'mem', 'night_on',
		'night_sec', 'night_start', 'night_ts', 'night_wh', 'order_log', 'plan_at', 'plan_fp', 'plan_renew', 'preview_keys', 'preview_last',
		'real', 'safe_done', 'safe_try', 'season', 'sim_prev', 'simlog', 'solar_k', 'solcast_none', 'solcast_ok', 'solcast_warn',
		'solcast_why', 'sun_hours', 'vac_active', 'vac_prev');
	/** Clés suffixées par l'identifiant d'un équipement. */
	const CACHE_BY_EQ = array('clim_hold::', 'clim_known::', 'clim_last_t::', 'clim_manual::real::', 'clim_manual::sim::', 'clim_missing::',
		'clim_offline::', 'clim_sent::', 'clim_watch::', 'ecs_asked::', 'ecs_cuts::', 'ecs_done::', 'ecs_energy::', 'ecs_force::', 'ecs_hot::', 'ecs_idle::',
		'ecs_on_since::', 'ecs_ran::', 'ecs_tmax::', 'last_order::', 'no_refresh::', 'order_watch::', 'tesla_plug_handled::', 'tesla_prio::',
		'tesla_sim_logged::', 'tesla_thr::');
	/** Clés suffixées par le nom d'une limite (LIMITS). */
	const CACHE_BY_LIMIT = array('pending::', 'last_sent::');
	/** Clés à suffixe libre, hors instantané : horodatages d'alertes (les alertes sont dans les lignes du journal), aperçu. */
	const CACHE_SKIPPED = array('alert::', 'alert_clear::', 'once::', 'mem_preview::');

	/** Champs d'un équipement qui ne changent qu'avec sa configuration : écrits dans une ligne « maj » (equips), pas à chaque cycle. */
	const EQ_STATIC = array('type', 'name', 'priority', 'group', 'cmds_ok', 'missing', 'cmd_ids', 'comfort', 'max_heat', 'min_cool', 'midseason', 'power_theo',
		'power_ext', 'min_temp', 'zero_threshold', 'cut_on_zero', 'target', 'boost', 'season_heat', 'aggr_w', 'has_state');

	/** Code court d'un ordre, d'après son type et sa raison (le premier texte trouvé gagne) : compter sans lire des phrases. */
	const CODES = array(
		'hoymiles' => array('proche du maximum légal' => 'HOY_BAISSE_LEGAL', 'charge déjà au maximum' => 'HOY_BAISSE_CHARGE_MAX', 'ne prend pas ce surplus' => 'HOY_BAISSE_BATT_MUETTE',
			'(batterie pleine)' => 'HOY_BAISSE_PLEINE', 'budget' => 'HOY_BAISSE_TESLA', 'production calée' => 'HOY_BAISSE_VACANCES', 'injection' => 'HOY_BAISSE_AUTRE',
			'soutirage EDF' => 'HOY_MAX_SOUTIRAGE', 'plus de soleil' => 'HOY_MAX_NUIT', 'plafond manuel' => 'HOY_PLAFOND', 'limite remise au maximum' => 'HOY_MAX',
			'libér' => 'HOY_HAUSSE', 'palier' => 'HOY_HAUSSE'),
		'inv_limit' => array('réglage manuel de l' => 'OND_MANUEL', 'période grise' => 'OND_GRISE', 'vacances' => 'OND_VACANCES', 'garde des heures creuses' => 'OND_NUIT_HC', 'prêt manuel' => 'OND_PRET',
			'fin de la garde' => 'OND_FIN_GARDE', 'chauffe EDF' => 'OND_CHAUFFE_EDF', 'Tesla' => 'OND_TESLA', 'état sûr' => 'OND_SECURITE'),
		'equip' => array('délestage' => 'EQ_DELESTAGE', 'décharge' => 'EQ_DECHARGE', 'surplus' => 'EQ_SURPLUS', 'retour en heures pleines' => 'EQ_FIN_HC', 'heure creuse' => 'EQ_HEURE_CREUSE',
			'thermostat' => 'EQ_THERMOSTAT', 'déjà chauffé' => 'EQ_DEJA_CHAUD', 'soleil' => 'EQ_PAS_DE_SOLEIL', 'production solaire' => 'EQ_PAS_DE_SOLEIL', 'vacances' => 'EQ_VACANCES'),
	);

	public static function code($_type, $_reason) {
		foreach (isset(self::CODES[(string) $_type]) ? self::CODES[(string) $_type] : array() as $txt => $code) {
			if (strpos((string) $_reason, $txt) !== false) {
				return $code;
			}
		}
		return 'AUTRE';
	}

	/**
	 * Partie fixe des équipements (nom, type, seuils, commandes), par identifiant.
	 * @param array<int, mixed> $_equips
	 * @return array<int, array<string, mixed>>
	 */
	public static function equipStatic(array $_equips) {
		$out = array();
		foreach ($_equips as $e) {
			if (is_array($e) && isset($e['id'])) {
				$out[(int) $e['id']] = array_intersect_key($e, array_flip(self::EQ_STATIC));
			}
		}
		return $out;
	}

	/**
	 * Ligne d'un cycle. Valeurs brutes, sans arrondi.
	 * @param array<string, mixed> $_state état construit par le cycle (energyManagerCycle::runCycle)
	 * @param array<string, mixed> $_result sortie du moteur (actions, alerts, info, mem)
	 * @param array<string, mixed> $_meta ms, sim, active, sent (sort de chaque action), ko (étapes en échec), charge_choice, ext (valeurs externes)
	 * @return array<string, mixed>
	 */
	public static function cycleLine(array $_state, array $_result, array $_meta) {
		$get = function (array $a, $k) {
			return array_key_exists($k, $a) ? $a[$k] : null;
		};
		$info = (isset($_result['info']) && is_array($_result['info'])) ? $_result['info'] : array();
		$inf = $info;
		unset($inf['decision']);
		$sent = (isset($_meta['sent']) && is_array($_meta['sent'])) ? array_values($_meta['sent']) : array();
		$ac = array();
		$actions = (isset($_result['actions']) && is_array($_result['actions'])) ? array_values($_result['actions']) : array();
		foreach ($actions as $i => $a) {
			$a = is_array($a) ? $a : array();
			$ac[] = array('ty' => $get($a, 'type'), 'id' => $get($a, 'id'), 'c' => $get($a, 'cmd'), 'v' => $get($a, 'value'),
				'r' => $get($a, 'reason'), 's' => isset($sent[$i]) ? (string) $sent[$i] : '', 'k' => self::code($get($a, 'type'), $get($a, 'reason')));
		}
		$al = array();
		$alerts = (isset($_result['alerts']) && is_array($_result['alerts'])) ? $_result['alerts'] : array();
		foreach ($alerts as $a) {
			$a = is_array($a) ? $a : array();
			$al[] = array('k' => $get($a, 'key'), 'l' => $get($a, 'level'), 'm' => $get($a, 'message'));
		}
		$cl = (isset($info['charge_level']) && is_array($info['charge_level']) && isset($info['charge_level']['level'])) ? $info['charge_level']['level'] : null;
		return array(
			't' => (int) $get($_state, 'now'),
			'ms' => (int) $get($_meta, 'ms'),
			'sim' => empty($_meta['sim']) ? 0 : 1,
			'act' => empty($_meta['active']) ? 0 : 1,
			'vac' => empty($_state['vacation']) ? 0 : 1,
			'hc' => empty($_state['hc']) ? 0 : 1,
			'm' => array('grid' => $get($_state, 'grid'), 'pv' => $get($_state, 'pv'), 'batt' => $get($_state, 'batt'),
				'soc' => $get($_state, 'soc'), 'house' => $get($_state, 'house')),
			// âge (s) de chaque mesure à la lecture ; mesures manquantes remplacées par leur dernière valeur (30 s au plus)
			'age' => (isset($_state['ages']) && is_array($_state['ages'])) ? $_state['ages'] : array(),
			'rep' => (isset($_state['bridged']) && is_array($_state['bridged'])) ? array_values($_state['bridged']) : array(),
			// hauteur et azimut du soleil (°), puissance estimée d'un ciel clair (W)
			'sun' => isset($_state['sun']) ? $_state['sun'] : null,
			'st' => (isset($_state['stale']) && is_array($_state['stale'])) ? array_values($_state['stale']) : array(),
			'lim' => array('inv' => $get($_state, 'inv_limit'), 'hoy' => $get($_state, 'hoy_limit'), 'charge' => $get($_state, 'charge_limit')),
			'cap' => (isset($_state['caps']) && is_array($_state['caps'])) ? $_state['caps'] : array(),
			'chg' => array('c' => (string) $get($_meta, 'charge_choice'), 'a' => $cl),
			'fc' => array('kwh' => $get($_state, 'forecast_kwh'), 'low' => $get($_state, 'forecast_low_kwh'), 'pru' => $get($_state, 'prudence')),
			'eq' => array_map(function ($e) {
				return is_array($e) ? array_diff_key($e, array_flip(self::EQ_STATIC)) : $e;
			}, (isset($_state['all_equips']) && is_array($_state['all_equips'])) ? array_values($_state['all_equips']) : array()),
			'dec' => isset($info['decision']) ? (string) $info['decision'] : '',
			'inf' => $inf,
			'mem' => (isset($_result['mem']) && is_array($_result['mem'])) ? $_result['mem'] : array(),
			'ac' => $ac,
			'al' => $al,
			'ko' => (isset($_meta['ko']) && is_array($_meta['ko'])) ? array_values($_meta['ko']) : array(),
			'x' => (isset($_meta['ext']) && is_array($_meta['ext'])) ? $_meta['ext'] : array(),
		);
	}

	/**
	 * Ligne d'événement : clic (« action »), cycle en erreur (« erreur_cycle »), donnée lente changée (« maj »).
	 * @param array<string, mixed> $_data
	 * @return array<string, mixed>
	 */
	public static function eventLine($_t, $_kind, array $_data) {
		return array('t' => (int) $_t, 'ev' => (string) $_kind) + $_data;
	}

	/**
	 * Une ligne JSON terminée par un retour à la ligne. UTF-8 invalide remplacé (la ligne n'est jamais perdue pour un caractère).
	 * @param array<string, mixed> $_line
	 * @return string '' seulement si l'encodage est impossible
	 */
	public static function encode(array $_line) {
		// PRESERVE_ZERO_FRACTION : 4000.0 reste un nombre à virgule une fois relu (valeurs brutes, types gardés)
		$j = json_encode($_line, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
		return ($j === false) ? '' : $j . "\n";
	}

	/** Jour local (AAAA-MM-JJ) d'un horodatage. */
	public static function dayOf($_ts) {
		return date('Y-m-d', (int) $_ts);
	}

	/**
	 * Jours à envoyer : terminés (avant aujourd'hui), après le dernier envoyé, sans doublon, du plus ancien au plus récent.
	 * @param string[] $_days
	 * @return string[]
	 */
	public static function daysToSend(array $_days, $_lastSent, $_today) {
		$out = array();
		foreach (array_unique($_days) as $d) {
			$d = (string) $d;
			if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) === 1 && $d < (string) $_today && $d > (string) $_lastSent) {
				$out[] = $d;
			}
		}
		sort($out);
		return $out;
	}

	/**
	 * Jours à supprimer du serveur : plus de KEEP_DAYS jours avant aujourd'hui.
	 * @param string[] $_days
	 * @return string[]
	 */
	public static function toPurge(array $_days, $_today) {
		$limit = date('Y-m-d', (int) strtotime((string) $_today . ' 12:00:00 -' . self::KEEP_DAYS . ' days'));
		$out = array();
		foreach (array_unique($_days) as $d) {
			if ((string) $d < $limit) {
				$out[] = (string) $d;
			}
		}
		sort($out);
		return $out;
	}

	/** Chemin d'un fichier dans le dépôt : AAAA/MM/AAAA-MM-JJ/fichier. */
	public static function repoPath($_day, $_file) {
		return substr((string) $_day, 0, 4) . '/' . substr((string) $_day, 5, 2) . '/' . $_day . '/' . $_file;
	}

	/**
	 * Configuration pour l'instantané : tout en clair (dépôt privé), sauf les clés d'accès, inutiles à l'étude :
	 * le jeton GitHub et la clé API Jeedom du plugin (retirés) et l'URL du webhook Discord (masquée ; une commande Jeedom est gardée).
	 * @param array<string, mixed> $_cfg
	 * @return array<string, mixed>
	 */
	public static function mask(array $_cfg) {
		unset($_cfg['github_token'], $_cfg['api']);
		if (isset($_cfg['discord_webhook']) && is_string($_cfg['discord_webhook']) && stripos(trim($_cfg['discord_webhook']), 'http') === 0) {
			$_cfg['discord_webhook'] = 'masqué';
		}
		return $_cfg;
	}

	/**
	 * Références de commandes Jeedom (#…#) trouvées dans une valeur, un tableau ou des tableaux imbriqués.
	 * @param mixed $_value
	 * @return string[] uniques, dans l'ordre d'apparition
	 */
	public static function cmdRefs($_value) {
		$out = array();
		$walk = function ($v) use (&$walk, &$out) {
			if (is_array($v)) {
				foreach ($v as $w) {
					$walk($w);
				}
			} elseif (is_string($v) && strpos($v, '#') !== false && preg_match_all('/#[^#\s][^#]*#/', $v, $m)) {
				foreach ($m[0] as $r) {
					if (!in_array($r, $out, true)) {
						$out[] = $r;
					}
				}
			}
		};
		$walk($_value);
		return $out;
	}

	/**
	 * Noms complets des clés de cache à mettre dans l'instantané.
	 * @param array<int|string> $_eqIds identifiants des équipements du plugin
	 * @return string[]
	 */
	public static function cacheKeys(array $_eqIds) {
		$out = array();
		foreach (self::CACHE_FIXED as $k) {
			$out[] = 'energyManager::' . $k;
		}
		foreach (self::CACHE_BY_EQ as $p) {
			foreach ($_eqIds as $id) {
				$out[] = 'energyManager::' . $p . $id;
			}
		}
		foreach (self::CACHE_BY_LIMIT as $p) {
			foreach (self::LIMITS as $n) {
				$out[] = 'energyManager::' . $p . $n;
			}
		}
		return $out;
	}

	/** Fichier compressé trop gros pour être envoyé (anormal). */
	public static function tooBig($_bytes) {
		return (int) $_bytes > self::MAX_BYTES;
	}

	/**
	 * Données lentes à réécrire : celles dont l'empreinte a changé, ou toutes au premier passage du jour.
	 * @param array<string, mixed> $_values clé => valeur
	 * @param array<string, mixed> $_store mémoire rendue par l'appel précédent (array('d' => jour, 's' => clé => empreinte))
	 * @return array{lines: array<string, mixed>, store: array{d: string, s: array<string, string>}}
	 */
	public static function changes(array $_values, array $_store, $_day) {
		$sigs = (isset($_store['d'], $_store['s']) && (string) $_store['d'] === (string) $_day && is_array($_store['s'])) ? $_store['s'] : array();
		$lines = array();
		foreach ($_values as $k => $v) {
			$sig = md5((string) json_encode($v, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR));
			if (!isset($sigs[$k]) || $sigs[$k] !== $sig) {
				$lines[$k] = $v;
				$sigs[$k] = $sig;
			}
		}
		return array('lines' => $lines, 'store' => array('d' => (string) $_day, 's' => $sigs));
	}
}
