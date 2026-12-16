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

require_once __DIR__ . '/../../../../core/php/core.inc.php';
// classes d'aide du plugin chargées à la demande : une requête web (clic du widget, page) ne lit que ce dont elle se sert
spl_autoload_register(function ($_class) {
	if (strncmp($_class, 'energyManager', 13) === 0 && preg_match('/^energyManager[A-Z][A-Za-z]*$/', $_class) === 1 && $_class !== 'energyManagerCmd') {
		$f = __DIR__ . '/' . $_class . '.class.php';
		if (is_file($f)) {
			require_once $f;
		}
	}
});

class energyManager extends eqLogic {

	/* *************************** Constantes *************************** */


	/* ************************** Configuration ************************* */

	/** Mémo de la configuration du plugin, valable le temps d'un cycle (une seule requête au lieu d'une par paramètre). */
	private static $_cfgMemo = null; // « _ » obligatoire : sinon Jeedom (DB::save) en fait une colonne MySQL de eqLogic
	/** Mémo de la liste des équipements du plugin, valable le temps d'un cycle (sinon chaque étape relit toute la table en base). */
	private static $_eqMemo = array();
	/** Mémo des commandes résolues (forme humaine => objet ou null), valable le temps d'un cycle. */
	private static $_cmdMemo = array();

	/** Équipements du plugin : lus une seule fois par cycle ; hors cycle, toujours relus (rien de périmé). */
	private static function eqList($_onlyEnable = false) {
		if (!is_array(self::$_cfgMemo)) {
			return eqLogic::byType('energyManager', $_onlyEnable);
		}
		$k = $_onlyEnable ? 'on' : 'all';
		if (!isset(self::$_eqMemo[$k])) {
			self::$_eqMemo[$k] = eqLogic::byType('energyManager', $_onlyEnable);
		}
		return self::$_eqMemo[$k];
	}

	const GUARD_LOG_EVERY = 600; // une étape qui échoue sans cesse : au plus une ligne d'erreur toutes les 10 minutes
	/** Échecs répétés des étapes protégées par guard() : étape => array('last' => dernière ligne écrite, 'since' => échecs depuis, 'total' => échecs de suite). */
	private static $_guardFails = array();

	/** Lecture d'un paramètre du plugin avec valeur par défaut (même si la clé est vide). */
	public static function cfg($_key, $_default = '') {
		if (is_array(self::$_cfgMemo)) {
			$v = array_key_exists($_key, self::$_cfgMemo) ? self::$_cfgMemo[$_key] : '';
		} else {
			$v = config::byKey($_key, 'energyManager', '');
		}
		return ($v === '' || $v === null) ? $_default : $v;
	}

	/**
	 * Mode simulation (aucun ordre envoyé). Par sécurité, seule la valeur « 0 » exacte donne le mode réel :
	 * clé absente, vide, illisible (« abc », « oui », « 2 »...) = simulation.
	 */
	public static function isSimulation() {
		return (string) self::cfg('simulation', 1) !== '0';
	}

	/** Charge toute la configuration du plugin en mémoire pour la durée d'un cycle ; false si la lecture est impossible. */
	private static function loadCfgMemo() {
		self::$_cfgMemo = null;
		self::$_eqMemo = array();
		self::$_cmdMemo = array();
		try {
			$rows = DB::Prepare('SELECT `key`, `value` FROM `config` WHERE `plugin` = :plugin', array('plugin' => 'energyManager'), DB::FETCH_TYPE_ALL);
			if (!is_array($rows)) {
				return false;
			}
			$m = array();
			foreach ($rows as $r) {
				$v = $r['value'];
				if (is_string($v) && $v !== '' && ($v[0] === '{' || $v[0] === '[')) {
					$d = json_decode($v, true);
					if (is_array($d)) {
						$v = $d;
					}
				}
				$m[$r['key']] = $v;
			}
			self::$_cfgMemo = $m;
			return true;
		} catch (Throwable $e) {
			log::add('energyManager', 'error', 'Lecture de la configuration : ' . $e->getMessage());
			return false;
		}
	}

	/**
	 * Exécute une étape du cycle en isolant ses erreurs : une étape en échec n'empêche pas les suivantes.
	 * Une étape qui échoue à chaque cycle (toutes les 10 s) ne remplit pas le journal : la première erreur est écrite,
	 * puis au plus une ligne toutes les 10 minutes par étape (avec le nombre de répétitions), puis une ligne « rétablie ».
	 */
	private static function guard($_label, $_fn) {
		try {
			$_fn();
			if (isset(self::$_guardFails[$_label])) {
				$total = self::$_guardFails[$_label]['total'];
				unset(self::$_guardFails[$_label]);
				log::add('energyManager', 'info', $_label . ' : rétablie (après ' . $total . ' échec(s)).');
			}
			return true;
		} catch (Throwable $e) {
			$line = $_label . ' : ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')';
			$now = time();
			if (!isset(self::$_guardFails[$_label])) {
				self::$_guardFails[$_label] = array('last' => $now, 'since' => 0, 'total' => 1);
				log::add('energyManager', 'error', $line);
			} else {
				self::$_guardFails[$_label]['total']++;
				self::$_guardFails[$_label]['since']++;
				if ($now - self::$_guardFails[$_label]['last'] >= self::GUARD_LOG_EVERY) {
					log::add('energyManager', 'error', $line . ' : échec répété ' . self::$_guardFails[$_label]['since'] . ' fois depuis la dernière ligne');
					self::$_guardFails[$_label]['last'] = $now;
					self::$_guardFails[$_label]['since'] = 0;
				}
			}
			return false;
		}
	}

	/** Dernière valeur envoyée à un équipement de limite (repli quand le retour d'information n'est pas configuré). */
	private static function lastSent($_name, $_default) {
		$v = cache::byKey('energyManager::last_sent::' . $_name)->getValue('');
		return is_numeric($v) ? (float) $v : (float) $_default;
	}

	/**
	 * Valeur actuelle d'une limite (Victron / Hoymiles) pour le moteur.
	 * Retour d'information absent ou illisible : dernière valeur envoyée (sinon le maximum).
	 * Retour relevé AVANT le dernier ordre en attente de confirmation : il est périmé, on retient la valeur envoyée
	 * (sinon l'ordre serait renvoyé à chaque cycle jusqu'à la relecture).
	 */
	private static function limitNow($_name, $_fbKey, $_default) {
		$fb = self::readCmd(self::cfg($_fbKey));
		if ($fb === null || !is_numeric($fb['value'])) {
			return self::lastSent($_name, $_default);
		}
		$p = self::cacheJson('energyManager::pending::' . $_name);
		if (isset($p['t'], $p['value']) && (time() - $fb['age']) < (int) $p['t']) {
			return (float) $p['value'];
		}
		$w = self::fbWatts($_name, $fb['value'], $_default);
		if ($w !== null) {
			return $w;
		}
		// retour hors de la plage possible (unité mal réglée, registre mal décodé) : alerte, et on ne s'y fie pas
		$unit = self::limitUnit($_name);
		$labels = array('hoy' => 'limite Hoymiles', 'charge' => 'limite de charge batterie', 'inv' => 'limite onduleur Victron');
		self::sendAlert('fb_range_' . $_name, 'warning', 'Retour illisible pour la ' . (isset($labels[$_name]) ? $labels[$_name] : $_name) . ' : ' . self::cmdTrace(self::cfg($_fbKey))
			. ' (attendu entre 0 et ' . $_default . ' W' . ($unit === 'A' ? ', lu en A' : '') . '). Vérifie l\'unité de la commande dans la configuration du plugin.', time());
		if (isset($p['t'], $p['value'])) {
			return (float) $p['value']; // un ordre attend déjà sa confirmation : on ne le renvoie pas à chaque cycle
		}
		// limite de charge : -1 fait renvoyer une fois l'ordre à la bonne valeur (le moteur ne s'en sert que pour comparer)
		return ($_name === 'charge') ? -1.0 : self::lastSent($_name, $_default);
	}

	/** Unité de la commande d'une limite : la charge du Victron peut être en A (registre DVCC 2705), les autres sont en W. */
	private static function limitUnit($_name) {
		return ($_name === 'charge' && (string) self::cfg('charge_unit', 'A') === 'A') ? 'A' : 'W';
	}

	/** Retour d'une limite ramené en W (null s'il est hors de la plage possible). */
	private static function fbWatts($_name, $_value, $_max) {
		return energyManagerEngine::limitFbWatts($_value, self::limitUnit($_name), self::cfgNum('charge_volt', 52.6), $_max);
	}

	/** Heure lisible (HH:MM:SS) d'un timestamp, pour les journaux. */
	private static function hms($_ts) {
		return date('H:i:s', (int) $_ts);
	}

	/**
	 * Trace d'une commande info pour les journaux : nom, valeur, date de la valeur et date du dernier relevé.
	 * Exemple : #[Objet][Équipement][Commande]# = 0 (valeur du JJ/MM hh:mm:ss, relevée à hh:mm:ss)
	 */
	private static function cmdTrace($_human) {
		$cmd = self::resolveCmd($_human);
		if ($cmd === null) {
			return '« ' . (string) $_human . ' » (commande introuvable)';
		}
		try {
			$v = ($cmd->getType() === 'info') ? $cmd->execCmd() : null;
		} catch (Throwable $e) {
			$v = '? (' . $e->getMessage() . ')';
		}
		$vd = (string) $cmd->getValueDate();
		$cd = (string) $cmd->getCollectDate();
		$fmt = function ($d) { return ($d === '' || strtotime($d) === false) ? 'inconnue' : date('d/m H:i:s', strtotime($d)); };
		return $cmd->getHumanName() . ($cmd->getType() === 'info' ? ' = ' . (is_scalar($v) ? $v : json_encode($v)) . ' (valeur du ' . $fmt($vd) . ', relevée le ' . $fmt($cd) . ')' : '');
	}

	/** Texte reçu d'une commande (scénario, widget) pour le journal : une seule ligne, sans caractère de contrôle, 80 caractères au plus. */
	public static function logText($_v) {
		// octets de contrôle remplacés octet par octet (sans /u : un texte en UTF-8 invalide ne doit pas tout effacer)
		$t = trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', is_scalar($_v) ? (string) $_v : (string) json_encode($_v)));
		return (mb_strlen($t, 'UTF-8') > 80) ? mb_substr($t, 0, 80, 'UTF-8') . '…' : $t;
	}

	/** Échappe une valeur pour l'insérer dans une chaîne JavaScript entre apostrophes ou guillemets. */
	private static function jsStr($_v) {
		$j = json_encode((string) $_v, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
		return ($j === false || strlen($j) < 2) ? '' : substr($j, 1, -1);
	}

	/** Résout une commande depuis sa forme humaine (#[Objet][Equipement][Commande]#). */
	public static function resolveCmd($_human) {
		if (!is_string($_human) || trim($_human) === '') {
			return null;
		}
		$memo = is_array(self::$_cfgMemo); // pendant un cycle : une commande n'est cherchée en base qu'une fois
		if ($memo && array_key_exists($_human, self::$_cmdMemo)) {
			return self::$_cmdMemo[$_human];
		}
		try {
			$cmd = cmd::byString($_human);
		} catch (Throwable $e) {
			$cmd = null;
		}
		$cmd = is_object($cmd) ? $cmd : null;
		if ($memo) {
			self::$_cmdMemo[$_human] = $cmd;
		}
		return $cmd;
	}

	/**
	 * Lit la valeur d'une commande info.
	 * @return array|null array(value, age en secondes) ou null si la commande est absente
	 */
	public static function readCmd($_human) {
		return self::readCmdObj(self::resolveCmd($_human));
	}

	/**
	 * Lit la valeur d'une commande info déjà résolue (objet cmd).
	 * @return array|null array(value, age en secondes) ou null si la commande est absente ou n'est pas une info
	 */
	public static function readCmdObj($cmd) {
		if (!is_object($cmd) || $cmd->getType() != 'info') {
			return null;
		}
		try {
			$value = $cmd->execCmd();
		} catch (Throwable $e) {
			return null;
		}
		$date = $cmd->getCollectDate();
		$age = ($date === '' || $date === null) ? 0 : max(0, time() - strtotime($date));
		return array('value' => $value, 'age' => $age);
	}

	/** Mesure numérique du plugin (clé de configuration) ; null si absente ou non numérique. */
	private static function measure($_key, &$_stale, $_staleAge) {
		$r = self::readCmd(self::cfg($_key));
		if ($r === null || !is_numeric($r['value'])) {
			$_stale[] = $_key;
			return null;
		}
		if ($_staleAge > 0 && $r['age'] > $_staleAge) {
			$_stale[] = $_key . ' (' . $r['age'] . ' s)';
		}
		return (float) $r['value'];
	}

	/* ****************************** Démon ***************************** */

	public static function deamon_info() {
		$return = array('log' => 'energyManager', 'state' => 'nok', 'launchable' => 'ok', 'launchable_message' => '');
		$cron = cron::byClassAndFunction(__CLASS__, 'daemon');
		if (is_object($cron) && $cron->running()) {
			$return['state'] = 'ok';
		}
		return $return;
	}

	public static function deamon_start() {
		self::deamon_stop();
		$info = self::deamon_info();
		if ($info['launchable'] != 'ok') {
			throw new Exception(__('Veuillez vérifier la configuration', __FILE__));
		}
		$cron = cron::byClassAndFunction(__CLASS__, 'daemon');
		if (!is_object($cron)) {
			$cron = new cron();
			$cron->setClass(__CLASS__);
			$cron->setFunction('daemon');
			$cron->setEnable(1);
			$cron->setDeamon(1);
			$cron->setTimeout(1440);
			$cron->setSchedule('* * * * *');
		}
		$cycle = max(5, min(60, (int) self::cfg('cycle', 10)));
		$cron->setDeamonSleepTime($cycle);
		$cron->save();
		$cron->run();
	}

	public static function deamon_stop() {
		$cron = cron::byClassAndFunction(__CLASS__, 'daemon');
		if (is_object($cron)) {
			$cron->halt();
		}
	}

	/** Lit une valeur JSON du cache Jeedom (texte JSON ou valeur déjà décodée). */
	private static function cacheJson($_key) {
		$v = cache::byKey($_key)->getValue('');
		if (is_array($v)) {
			return $v;
		}
		$d = json_decode((string) $v, true);
		return is_array($d) ? $d : array();
	}

	/** Un tour de boucle du démon (Jeedom le rappelle toutes les "cycle" secondes). */
	public static function daemon() {
		try {
			self::runCycle(false);
			if ((int) cache::byKey('energyManager::cycle_fails')->getValue(0) !== 0) {
				cache::set('energyManager::cycle_fails', 0);
			}
		} catch (Throwable $e) {
			// Throwable : attrape aussi les erreurs PHP (TypeError...), sinon le démon s'arrête sans rien dire
			log::add('energyManager', 'error', 'Cycle en erreur : ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
			try {
				self::sendAlert('cycle_error', 'critical', 'Cycle du démon en erreur : ' . $e->getMessage(), time());
			} catch (Throwable $e2) {
			}
			self::cycleFailed();
		}
	}

	/**
	 * Cycle en erreur 3 fois de suite : plus personne ne pilote. Les limites réduites par le plugin (onduleur gardé à 0 W,
	 * Hoymiles, charge) sont remises une fois à leur maximum, comme au passage en simulation ; un cycle réussi réarme.
	 */
	private static function cycleFailed() {
		try {
			$n = (int) cache::byKey('energyManager::cycle_fails')->getValue(0) + 1;
			cache::set('energyManager::cycle_fails', $n);
			if ($n === 3 && !self::isSimulation()) {
				log::add('energyManager', 'error', 'Cycle en erreur 3 fois de suite : limites remises à leur valeur maximale (état sûr) en attendant un cycle réussi.');
				self::restoreLimits('cycle en erreur répétée : limite remise à sa valeur maximale (état sûr)');
			}
		} catch (Throwable $e) {
			log::add('energyManager', 'error', 'Retour à l\'état sûr après erreurs : ' . $e->getMessage());
		}
	}

	/* ************************** Cycle de décision ********************* */

	/**
	 * Un cycle complet : lire, décider, appliquer (sauf simulation), alerter.
	 * @param bool $_dry true : ne rien envoyer (utilisé par le simulateur côté serveur)
	 */
	public static function runCycle($_dry = false) {
		$cfgOk = self::loadCfgMemo(); // la configuration est lue une seule fois pour tout le cycle
		try {
			$now = time();
			$staleAge = (int) self::cfg('stale_age', 300);
			$stale = array();
			$ignored = array();
			// configuration illisible : on ne sait pas si la simulation est voulue, donc aucun ordre
			$simulation = $_dry || !$cfgOk || self::isSimulation();
			if (!$cfgOk) {
				self::guard('Alerte configuration', function () use ($now) {
					self::sendAlert('cfg_read', 'critical', 'Lecture de la configuration impossible : cycle exécuté en simulation (aucun ordre).', $now);
				});
			}

			$minute = (int) date('G', $now) * 60 + (int) date('i', $now);
			$hcI = self::hcInfo($minute);
			$slot = $hcI['slot'];
			$hcAfternoon = $hcI['afternoon'];
			$hcAfternoonEnd = $hcI['afternoon_end'];

			// passage simulation -> réel détecté d'un cycle à l'autre, quel que soit le moyen (bouton du widget, page de configuration, scénario) :
			// les clims « allumées » seulement en simulation sont oubliées et refont la séquence du matin avec de vrais ordres
			$simNow = $simulation ? '1' : '0';
			if ((string) cache::byKey('energyManager::sim_prev')->getValue('') === '1' && $simNow === '0') {
				self::purgeSimClims();
			}
			cache::set('energyManager::sim_prev', $simNow);

			// mode vacances : début (équipements au rouge), fin (retour au vert), état publié pour le widget
			// (en erreur : on garde l'état du cycle précédent, le pilotage continue)
			$vacActive = ((string) cache::byKey('energyManager::vac_active')->getValue('0') === '1');
			self::guard('Mode vacances', function () use ($now, &$vacActive) {
				$vacActive = self::vacationStep($now);
			});

			$dlgStore = energyManagerDialog::load(cache::byKey('energyManager::dialog')->getValue(''));
			$state = array(
				'now' => $now, 'minute' => $minute,
				'grid' => self::measure('cmd_grid', $stale, $staleAge),
				'pv' => self::measure('cmd_pv', $stale, $staleAge),
				// le SOC bouge peu : pas de contrôle d'âge par défaut (stale_age_soc = 0), seule son absence bloque
				'soc' => self::measure('cmd_soc', $stale, (int) self::cfg('stale_age_soc', 0)),
				// batterie et maison sont informatives : leur absence ne bloque pas le pilotage
				'batt' => self::measure('cmd_batt', $ignored, $staleAge),
				'house' => self::measure('cmd_house', $ignored, $staleAge),
				'stale' => $stale,
				'hc' => ($slot === 'HC'), 'hc_afternoon' => $hcAfternoon, 'hc_afternoon_end' => $hcAfternoonEnd,
				'cfg' => self::engineConfig(),
				'equips' => array(),
				'mem' => self::cacheJson('energyManager::mem'),
				'vacation' => $vacActive,
				// réponse OUI du jour (ou règle apprise) à « sauter la chauffe EDF du ballon cet après-midi »
				'ecs_skip_edf' => energyManagerDialog::skipEdfToday($dlgStore, $now),
				// garde de la batterie pendant les heures creuses de la nuit (réponse OUI ou règle apprise, v0.19)
				'night_hold' => energyManagerDialog::nightHoldActive($dlgStore, $now),
			);
			// seuls les équipements "pilotés" (voyant vert) sont confiés au moteur ; les autres restent juste mesurés
			$state['all_equips'] = self::buildEquips($now, $minute, $hcAfternoonEnd);
			foreach ($state['all_equips'] as $e) {
				if ($e['piloted']) {
					$state['equips'][] = $e;
				}
			}
			// clims : saison (Chaud / Froid / mi-saison) et modes lus de tous les splits de chaque groupe (voyant rouge compris)
			$state['season'] = self::season();
			$state['simulation'] = $simulation; // clims : en simulation, la dernière consigne simulée fait foi (régulation visible)
			$state['instant'] = ((int) self::cfg('instant_mode', 0) === 1); // mode instantané : les ordres ignorent toute prévision
			$state['clim_group_modes'] = self::climGroupModes($state['all_equips']);
			$active = ((int) self::cfg('pilot_active', 1) === 1);
			try {
				self::learnNight($state, $now, $minute); // apprentissage de la consommation de nuit (indépendant du pilotage)
			} catch (Throwable $e) {
				log::add('energyManager', 'error', 'Apprentissage de la nuit : ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
			}
			self::guard('Habitudes', function () use ($now) {
				self::learnHabits($now); // une fois par jour, après 3 h (lecture de l'historique)
			});
			self::guard('Journée réelle', function () use ($state, $now) {
				self::recordReal($state, $now);
			});
			$habitsGrid = energyManagerHabits::fromText((string) self::cfg('habits_grid', ''));
			if ($habitsGrid !== null) {
				// consommation habituelle du jour (hors équipements) : prévisions du soir du moteur
				$state['cons_hourly'] = energyManagerHabits::day($habitsGrid, (int) date('N', $now) - 1, self::cfgNum('talon', 400) / 1000);
			}
			// absence (v0.19) : la consommation prévue est celle des dernières 24 h, pas l'habitude
			$absCons = energyManagerDialog::absenceCons($dlgStore, $now);
			if ($absCons !== null) {
				$state['cons_hourly'] = $absCons;
			}
			self::guard('Production de référence', function () use ($state, $now) {
				self::learnSolar($state, $now); // coefficient K du ciel clair, pour l'heure du soir
			});
			self::guard('Rendement batterie', function () use ($state, $now) {
				self::learnBattEff($state, $now); // mesure du rendement par les compteurs du jour (indépendante du pilotage)
			});
			self::guard('Énergie du ballon', function () use ($state, $now) {
				self::ecsEnergyWatch($state['all_equips'], $now, $state['pv'], $state['batt']); // mesure des chauffes (indépendante du pilotage)
			});
			self::guard('Maximum du jour du ballon', function () use ($state, $now) {
				self::ecsDayMaxWatch($state['all_equips'], $now); // voyant vert / rouge du widget (indépendant du pilotage)
			});
			// prévision en erreur : on pilote sans elle (comme sans Solcast) plutôt que de perdre le cycle
			$fc = array('kwh' => null, 'low_kwh' => null, 'hourly' => null, 'tomorrow' => null);
			self::guard('Prévision Solcast', function () use (&$fc) {
				$fc = self::readSolcast();
			});
			// v0.21 : bilan du jour et prudence apprise (le soleil réellement atteint remplace le scénario pessimiste de Solcast)
			$prudence = null;
			self::guard('Bilan', function () use ($state, $now, $active, $simulation, &$fc, &$prudence) {
				$prudence = self::recordBilan($state, $now, !$active ? 'D' : ($simulation ? 'S' : 'R'), $fc);
				if ($prudence['ratio'] !== null) {
					$fc = energyManagerBilan::applyRatio($fc, $prudence['ratio']);
				}
			});
			$state['prudence'] = (is_array($prudence) && $prudence['ratio'] !== null) ? $prudence['text'] : null;
			$state['forecast_kwh'] = $fc['kwh'];
			$state['forecast_low_kwh'] = $fc['low_kwh'];
			$state['forecast_hourly'] = $fc['hourly'];
			$state['forecast_tomorrow'] = isset($fc['tomorrow']) ? $fc['tomorrow'] : null;
			// retour d'information absent ou illisible : on se replie sur la dernière valeur réellement envoyée (sinon le maximum)
			$state['inv_limit'] = self::limitNow('inv', 'cmd_inv_limit_fb', $state['cfg']['inv_max']);
			$state['hoy_limit'] = self::limitNow('hoy', 'cmd_hoy_limit_fb', $state['cfg']['hoy_max']);
			$state['charge_limit'] = self::limitNow('charge', 'cmd_charge_limit_fb', $state['cfg']['charge_max']);
			$state['caps'] = self::limitCaps();

			if (!$active) {
				// interrupteur général rouge : on mesure et on affiche, mais aucune décision, aucun ordre, aucune alerte
				$result = array('actions' => array(), 'alerts' => array(), 'mem' => array(),
					'info' => array('decision' => 'Pilotage désactivé (interrupteur rouge)'));
				// seule la mémoire des clims est gardée : elle porte la consigne d'origine des splits allumés par le plugin
				$keep = (isset($state['mem']['clim']) && is_array($state['mem']['clim'])) ? array('clim' => $state['mem']['clim']) : array();
				cache::set('energyManager::mem', json_encode((object) $keep));
				if (!$simulation) {
					self::guard('Retour à l\'état sûr', function () use ($state, $now) {
						self::safeState($state, $now);
					});
				}
				self::guard('Recopie des mesures', function () use ($state, $result, $slot, $simulation) {
					self::mirror($state, $result, $slot, $simulation);
				});
				self::guard('Plan', function () use ($state, $result, $now) {
					self::publishPlan($state, $result, $now);
				});
				self::guard('Dialogue', function () use ($state, $result, $now, $simulation) {
					self::dialogCycle($state, $result, $now, $simulation, false);
				});
				self::guard('Alertes', function () use ($now) {
					self::handleAlerts(array(), $now);
				});
				self::guard('Aperçu', function () use ($state, $simulation) {
					self::runPreview($state, array(), false, $simulation);
				});
				return $result;
			}
			if ((int) cache::byKey('energyManager::safe_done')->getValue(0) === 1) {
				cache::set('energyManager::safe_done', 0); // pilotage réactivé : le prochain passage au rouge refera le retour à l'état sûr
			}

			$result = energyManagerEngine::decide($state);
			cache::set('energyManager::mem', json_encode($result['mem']));

			// post-traitement ballon : thermostat atteint = consommation retombée à zéro
			self::guard('Surveillance du thermostat du ballon', function () use ($state, $now, $simulation, &$result) {
				self::ecsThermostatWatch($state['equips'], $now, $simulation, $result);
			});

			// en simulation rien n'est envoyé, donc le même ordre revient à chaque cycle : on ne le journalise que toutes les 5 minutes
			$simlog = self::cacheJson('energyManager::simlog');
			foreach ($simlog as $sk => $st) {
				if (!is_numeric($st) || ($now - (int) $st) >= 300) {
					unset($simlog[$sk]);
				}
			}
			foreach ($result['actions'] as $a) {
				if ($simulation && $a['type'] === 'tesla_mode') {
					$sk = 'energyManager::tesla_sim_logged::' . $a['id'];
					if ((int) cache::byKey($sk)->getValue(0) === 1) {
						continue;
					}
					cache::set($sk, 1);
				}
				$line = self::describeAction($a);
				if ($simulation) {
					$sig = md5($a['type'] . '|' . (isset($a['id']) ? $a['id'] : '') . '|' . (isset($a['cmd']) ? $a['cmd'] : '') . '|' . (isset($a['value']) ? $a['value'] : ''));
					if (isset($simlog[$sig])) {
						continue;
					}
					$simlog[$sig] = $now;
				}
				if ($simulation) {
					log::add('energyManager', 'info', '[SIMULATION] Ordre non envoyé : ' . $line);
				} else {
					try {
						self::applyAction($a, $now);
					} catch (Throwable $e) {
						log::add('energyManager', 'error', 'Ordre en échec : ' . $line . ' : ' . $e->getMessage());
						self::sendAlert('order_' . $a['type'] . (isset($a['id']) ? '_' . $a['id'] : ''), 'critical', 'Ordre non exécuté (' . $line . ') : ' . $e->getMessage(), $now);
					}
				}
			}
			if ($simulation) {
				cache::set('energyManager::simlog', json_encode($simlog));
			}
			// clims : ESP hors ligne, commandes manquantes, réglage manuel (voyant mis au rouge, jamais d'ordre)
			self::guard('Surveillance des clims', function () use ($state, $result, $now, $simulation) {
				self::climWatch($state, $result, $now, $simulation);
			});
			if (!$simulation) {
				self::guard('Priorité Tesla', function () {
					self::syncTeslaPriority();
				});
				self::guard('Seuil Tesla', function () {
					self::syncTeslaThreshold();
				});
			}
			self::guard('Vérification des retours', function () use ($now) {
				self::checkFeedback($now);
			});
			if (!$simulation) {
				// la question Discord est un ordre : pas en simulation
				self::guard('Question Discord du ballon', function () use ($state, $minute, $hcAfternoonEnd) {
					self::ecsAsk($state['equips'], $minute, $hcAfternoonEnd);
				});
			}
			self::guard('Recopie des mesures', function () use ($state, $result, $slot, $simulation) {
				self::mirror($state, $result, $slot, $simulation);
			});
			self::guard('Plan', function () use ($state, $result, $now) {
				self::publishPlan($state, $result, $now);
			});
			self::guard('Dialogue', function () use ($state, $result, $now, $simulation) {
				self::dialogCycle($state, $result, $now, $simulation, true);
			});
			self::guard('Alertes', function () use ($result, $now) {
				self::handleAlerts($result['alerts'], $now);
			});
			self::guard('Aperçu', function () use ($state, $result, $simulation) {
				self::runPreview($state, $result['mem'], true, $simulation);
			});
			return $result;
		} finally {
			self::$_cfgMemo = null;
		self::$_eqMemo = array();
		self::$_cmdMemo = array();
		}
	}

	/**
	 * Mode vacances, appelé à chaque cycle : à l'entrée, les équipements autres que le ballon passent au rouge (arrêt propre, comme le bouton) ;
	 * à la sortie (minuit le jour de la fin, ou annulation), ceux que le plugin avait mis au rouge reviennent au vert.
	 * @return bool vrai si le mode vacances est actif
	 */
	public static function vacationStep($_now) {
		$raw = (string) self::cfg('vacation', '');
		$v = energyManagerVacation::parse($raw);
		$active = energyManagerVacation::isActive($v, $_now);
		$was = ((string) cache::byKey('energyManager::vac_active')->getValue('0') === '1');
		if ($active && !$was) {
			self::vacationEnter();
		} elseif (!$active && $was) {
			self::vacationLeave();
		}
		cache::set('energyManager::vac_active', $active ? '1' : '0');
		if ($raw !== '' && ($v === null || energyManagerVacation::ended($v, $_now))) {
			config::save('vacation', '', 'energyManager'); // période terminée ou illisible : on la retire
			log::add('energyManager', 'info', 'Vacances terminées : fonctionnement normal.');
			$v = null;
		}
		$main = self::mainEq();
		if (is_object($main)) {
			$main->checkAndUpdateCmd('vacation', is_array($v) ? json_encode(array('set' => 1, 'active' => $active ? 1 : 0, 'label' => energyManagerVacation::label($v),
				'from' => date('Y-m-d\TH:i', $v['from']), 'to' => date('Y-m-d\TH:i', $v['to']))) : '');
		}
		return $active;
	}

	private static function vacationEnter() {
		$ids = array();
		foreach (self::eqList(true) as $eq) {
			$type = $eq->getConfiguration('eqType', 'simple');
			if (($type === 'clim' || $type === 'simple' || $type === 'tesla') && (int) $eq->getConfiguration('piloted', 1) === 1) {
				// un équipement en échec est signalé sans bloquer les autres (sinon l'entrée serait retentée, et le cycle perdu, à chaque tour)
				try {
					$eq->setConfiguration('piloted', 0);
					$eq->save(true);
					$ids[] = (int) $eq->getId();
					$eq->checkAndUpdateCmd('piloted_info', 0);
					self::releaseEquipment($eq, 'mode vacances (équipement au rouge jusqu\'à la fin des vacances)');
				} catch (Throwable $e) {
					log::add('energyManager', 'warning', 'Mode vacances : « ' . $eq->getName() . ' » n\'a pas pu passer au rouge (' . $e->getMessage() . ').');
				}
			}
		}
		cache::set('energyManager::vac_prev', implode(',', $ids));
		log::add('energyManager', 'info', 'Mode vacances : ' . count($ids) . ' équipement(s) au rouge, seul le ballon reste piloté.');
	}

	private static function vacationLeave() {
		$ids = array_filter(explode(',', (string) cache::byKey('energyManager::vac_prev')->getValue('')), 'strlen');
		$n = 0;
		foreach ($ids as $id) {
			$eq = eqLogic::byId((int) $id);
			if (!is_object($eq) || (int) $eq->getConfiguration('piloted', 1) === 1) {
				continue;
			}
			try {
				if ($eq->getConfiguration('eqType') === 'clim') {
					self::climCheckEngage($eq);
				}
				$eq->setConfiguration('piloted', 1);
				$eq->save(true);
				$eq->checkAndUpdateCmd('piloted_info', 1);
				self::engageEquipment($eq);
				$n++;
			} catch (Throwable $e) {
				log::add('energyManager', 'warning', 'Fin des vacances : « ' . $eq->getName() . ' » reste au rouge (' . $e->getMessage() . ').');
			}
		}
		cache::set('energyManager::vac_prev', '');
		log::add('energyManager', 'info', 'Fin du mode vacances : ' . $n . ' équipement(s) remis au vert.');
	}

	/**
	 * Créneau tarifaire à une minute du jour (0-1439) d'après les plages d'heures creuses configurées.
	 * @return array slot ('HC'|'HP'), afternoon (bool : en HC d'après-midi), afternoon_end, afternoon_start (minutes de l'HC d'après-midi ou null)
	 */
	public static function hcInfo($_minute) {
		$slots = energyManagerEngine::parseSlots(self::cfg('hc_slots', ''));
		$out = array('slot' => energyManagerEngine::slotAt($slots, $_minute), 'afternoon' => false, 'afternoon_end' => null, 'afternoon_start' => null);
		foreach ($slots as $sl) {
			if ($sl[2] === 'HC' && $sl[0] >= 720 && $sl[0] < 1080) {
				$out['afternoon_end'] = $sl[1];
				$out['afternoon_start'] = $sl[0];
				if ($_minute >= $sl[0] && $_minute < $sl[1]) {
					$out['afternoon'] = true;
				}
			}
		}
		return $out;
	}

	/* ************ Équipement que l'on cesse (ou recommence) de piloter ************ */

	/**
	 * Un équipement passe en « non piloté » : on l'éteint proprement avant de le laisser tranquille.
	 *  - radiateur, ballon : commande OFF ;
	 *  - Tesla : « Stand-By » (qui arrête la charge en cours) puis « Non actif » (teslasmartcharge ne fait plus rien) ;
	 *  - climatisation : si le plugin a allumé le split, consigne d'origine puis Off (restoreClims), comme le soir ;
	 *    un split que le plugin n'a pas allumé n'est pas touché.
	 * En simulation, rien n'est envoyé (l'intention est seulement journalisée).
	 * Appelé seulement quand l'utilisateur met le voyant au rouge : le passage automatique au rouge d'une clim
	 * (ESP hors ligne, commandes manquantes, réglage manuel) n'envoie jamais d'ordre.
	 */
	public static function releaseEquipment($_eq, $_why = 'voyant mis au rouge (équipement non piloté)') {
		$type = $_eq->getConfiguration('eqType');
		$name = $_eq->getName();
		$sim = (self::isSimulation());
		try {
			if ($type === 'tesla') {
				$mc = self::resolveCmd($_eq->getConfiguration('cmd_set_mode'));
				if ($mc === null) {
					log::add('energyManager', 'warning', $name . ' : commande set_mode introuvable, la Tesla n\'a pas pu être mise sur Non actif.');
					return;
				}
				if ($sim) {
					log::add('energyManager', 'info', '[SIMULATION] Ordre non envoyé : ' . $name . ' → Stand-By puis Non actif : ' . $_why);
					return;
				}
				$mc->execCmd(array('select' => 'Stand-By'));
				$mc->execCmd(array('select' => 'Non actif'));
				$_eq->checkAndUpdateCmd('mode_info', 'Non actif');
				cache::set('energyManager::tesla_plug_handled::' . $_eq->getId(), 0);
				log::add('energyManager', 'info', 'Ordre : ' . $name . ' → Stand-By puis Non actif : ' . $_why . ' (charge arrêtée)');
			} elseif ($type === 'simple' || $type === 'ecs') {
				$off = self::resolveCmd($_eq->getConfiguration('cmd_off'));
				if ($off === null) {
					log::add('energyManager', 'warning', $name . ' : commande OFF introuvable, l\'équipement n\'a pas pu être éteint.');
					return;
				}
				if ($sim) {
					log::add('energyManager', 'info', '[SIMULATION] Ordre non envoyé : ' . $name . ' → OFF : ' . $_why);
					return;
				}
				$off->execCmd();
				$_eq->checkAndUpdateCmd('last_reason', $_why);
				log::add('energyManager', 'info', 'Ordre : ' . $name . ' → OFF : ' . $_why);
			} elseif ($type === 'clim') {
				// voyant mis au rouge par l'utilisateur : la mémoire gardée d'un passage automatique au rouge est oubliée
				cache::set('energyManager::clim_hold::' . $_eq->getId(), '');
				if ($sim) {
					log::add('energyManager', 'info', '[SIMULATION] Ordre non envoyé : ' . $name . ' → consigne d\'origine puis Off si le plugin l\'a allumée : ' . $_why);
					return;
				}
				self::restoreClims($_why . ' : consigne d\'origine puis Off', $_eq->getId());
			}
		} catch (Throwable $e) {
			log::add('energyManager', 'error', 'Extinction de ' . $name . ' : ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
		}
	}

	/** Un équipement redevient piloté : une Tesla laissée sur « Non actif » repasse en Stand-By (le passage en Solaire est repris au branchement). */
	public static function engageEquipment($_eq) {
		if ($_eq->getConfiguration('eqType') !== 'tesla' || (self::isSimulation())) {
			return;
		}
		try {
			$m = self::readCmd($_eq->getConfiguration('cmd_mode_info'));
			$mc = self::resolveCmd($_eq->getConfiguration('cmd_set_mode'));
			if ($m !== null && $mc !== null && (string) $m['value'] === 'Non actif') {
				$mc->execCmd(array('select' => 'Stand-By'));
				$_eq->checkAndUpdateCmd('mode_info', 'Stand-By');
				cache::set('energyManager::tesla_plug_handled::' . $_eq->getId(), 0);
				log::add('energyManager', 'info', 'Ordre : ' . $_eq->getName() . ' → mode Stand-By : de nouveau piloté (teslasmartcharge était sur Non actif)');
			}
		} catch (Throwable $e) {
			log::add('energyManager', 'error', 'Remise en service de ' . $_eq->getName() . ' : ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
		}
	}

	/* ******************** Réserve de nuit apprise ******************** */

	/** Historique des consommations de nuit (kWh), texte "5.2;4.8;..." (jamais du JSON : Jeedom le décoderait). */
	public static function nightHistory() {
		$raw = self::cfg('night_history', '');
		if (is_array($raw)) {
			$raw = implode(';', $raw);
		}
		$out = array();
		foreach (explode(';', (string) $raw) as $v) {
			if (is_numeric(trim($v)) && (float) $v > 0) {
				$out[] = (float) $v;
			}
		}
		return $out;
	}

	public static function nightNeedKwh() {
		return energyManagerEngine::nightNeed(self::nightHistory(), self::cfgNum('night_kwh_default', 6));
	}

	public static function reserveAuto() {
		return ((int) self::cfg('reserve_auto', 1) === 1);
	}

	/** Réserve de nuit appliquée (%) : calculée d'après les nuits mesurées, ou réglée à la main avec la jauge. */
	public static function effectiveReserve() {
		if (!self::reserveAuto()) {
			return self::cfgNum('night_reserve', 50);
		}
		return energyManagerEngine::reserveFromNeed(self::nightNeedKwh(), array(
			'soc_min' => self::cfgNum('soc_min', 10), 'batt_kwh' => self::cfgNum('batt_kwh', 16),
			'night_margin' => self::cfgNum('night_margin', 15),
		));
	}

	/** Texte affiché dans le widget : d'où vient la réserve. */
	public static function reserveText() {
		$r = round(self::effectiveReserve());
		if (!self::reserveAuto()) {
			return 'manuelle : ' . $r . ' %';
		}
		$n = count(self::nightHistory());
		$need = number_format(self::nightNeedKwh(), 1, ',', '');
		$t = 'auto : ' . $r . ' % (' . ($n >= 3
			? 'consommation de nuit apprise ' . $need . ' kWh sur ' . $n . ' nuits'
			: 'apprentissage ' . $n . '/3 nuits, valeur par défaut ' . $need . ' kWh') . ')';
		if ((int) cache::byKey('energyManager::night_on')->getValue(0) === 1) {
			$t .= ' · nuit en cours : ' . number_format((float) cache::byKey('energyManager::night_wh')->getValue(0) / 1000, 1, ',', '') . ' kWh';
		}
		return $t;
	}

	/**
	 * Mesure la consommation de la maison pendant la nuit (de la tombée du jour au lever du soleil) et l'ajoute à l'historique.
	 * Consommation = puissance « maison » moins les équipements pilotés (sinon la décharge de la batterie), cycle après cycle.
	 */
	private static function learnNight(array $_state, $_now, $_minute) {
		$pv = $_state['pv'];
		if ($pv === null) {
			return;
		}
		$managed = 0.0;
		foreach ($_state['all_equips'] as $e) {
			$managed += (float) $e['power_real'];
		}
		if ($_state['house'] !== null) {
			$w = max(0, (float) $_state['house'] - $managed);
		} elseif ($_state['batt'] !== null) {
			$w = max(0, -(float) $_state['batt']);
		} else {
			return;
		}
		$last = (int) cache::byKey('energyManager::night_ts')->getValue(0);
		cache::set('energyManager::night_ts', $_now);
		$dt = ($last > 0) ? min(120, max(0, $_now - $last)) : 0;
		$minPv = self::cfgNum('min_pv', 300);
		$on = ((int) cache::byKey('energyManager::night_on')->getValue(0) === 1);
		if (!$on) {
			if ($pv < $minPv && $_minute >= 17 * 60) {
				cache::set('energyManager::night_on', 1);
				cache::set('energyManager::night_wh', 0);
				cache::set('energyManager::night_sec', 0);
				cache::set('energyManager::night_start', $_now);
			}
			return;
		}
		$start = (int) cache::byKey('energyManager::night_start')->getValue(0);
		if (($_now - $start) > 20 * 3600) { // nuit jamais terminée (plugin arrêté) : on l'abandonne
			cache::set('energyManager::night_on', 0);
			return;
		}
		$wh = (float) cache::byKey('energyManager::night_wh')->getValue(0) + $w * $dt / 3600;
		$sec = (int) cache::byKey('energyManager::night_sec')->getValue(0) + $dt;
		cache::set('energyManager::night_wh', $wh);
		cache::set('energyManager::night_sec', $sec);
		if ($pv >= $minPv && $_minute >= 4 * 60 && $_minute < 12 * 60) {
			// lever du soleil : la nuit est terminée. On ne retient que les nuits complètes et bien mesurées.
			cache::set('energyManager::night_on', 0);
			$duration = $_now - $start;
			if ($duration >= 4 * 3600 && $sec >= 0.8 * $duration && $wh > 300) {
				$h = self::nightHistory();
				$h[] = round($wh / 1000, 2);
				$h = array_slice($h, -14);
				config::save('night_history', implode(';', $h), 'energyManager');
				if (is_array(self::$_cfgMemo)) {
					self::$_cfgMemo['night_history'] = implode(';', $h);
				}
				log::add('energyManager', 'info', 'Nuit mesurée : ' . round($wh / 1000, 2) . ' kWh sur ' . round($duration / 3600, 1) . ' h. Réserve de nuit : ' . self::reserveText());
			} else {
				log::add('energyManager', 'info', 'Nuit ignorée (trop courte ou mal mesurée) : ' . round($wh / 1000, 2) . ' kWh, ' . round($duration / 3600, 1) . ' h, mesures sur ' . round($sec / 3600, 1) . ' h.');
			}
		}
	}

	/**
	 * Retour à l'état sûr au passage de l'interrupteur au rouge (une seule fois) : les limites que le plugin a pu réduire
	 * (micro-onduleurs Hoymiles, onduleur Victron, charge de la batterie) reviennent à leur valeur maximale.
	 */
	private static function safeState(array $_state, $_now) {
		if ((int) cache::byKey('energyManager::safe_done')->getValue(0) === 1) {
			return;
		}
		// pas plus d'une tentative par minute (si un ordre échoue, on réessaie au cycle suivant après ce délai)
		if (time() - (int) cache::byKey('energyManager::safe_try')->getValue(0) < 60) {
			return;
		}
		cache::set('energyManager::safe_try', time());
		// clims allumées par le plugin : consigne d'origine puis Off ; chaque split remis en état est retiré de la mémoire,
		// il ne reçoit donc jamais ces ordres deux fois ; un split injoignable reste en mémoire mais n'empêche pas safe_done
		// (il n'est réessayé que si le retour à l'état sûr est retenté pour une limite)
		self::restoreClims('pilotage désactivé : consigne d\'origine puis Off');
		$ok = true;
		$cfg = $_state['cfg'];
		$todo = array(
			array('type' => 'hoymiles', 'value' => self::capped('hoy', $cfg['hoy_max']), 'cur' => $_state['hoy_limit']),
			array('type' => 'inv_limit', 'value' => self::capped('inv', $cfg['inv_max']), 'cur' => $_state['inv_limit']),
			array('type' => 'charge_limit', 'value' => self::capped('charge', $cfg['charge_max']), 'cur' => $_state['charge_limit']),
		);
		foreach ($todo as $a) {
			if ((float) $a['cur'] < (float) $a['value'] - 5) {
				$a['reason'] = 'pilotage désactivé : limite remise à sa valeur maximale';
				try {
					if (self::applyAction($a, $_now) === false) {
						$ok = false; // commande de pilotage absente : rien n'a été remis au maximum, on réessaiera
					}
				} catch (Throwable $e) {
					$ok = false;
					log::add('energyManager', 'error', 'Retour à l\'état sûr : ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
				}
			}
		}
		if ($ok) {
			cache::set('energyManager::safe_done', 1);
		}
	}

	/**
	 * Remet les limites que le plugin a pu réduire (Hoymiles, onduleur Victron, charge batterie) à leur valeur maximale.
	 * Utilisé au passage en simulation : ordre unique et volontaire, car ensuite plus aucun ordre ne partira.
	 */
	public static function restoreLimits($_reason) {
		$cfg = self::engineConfig();
		$todo = array(
			array('type' => 'hoymiles', 'value' => self::capped('hoy', $cfg['hoy_max']), 'fb' => 'cmd_hoy_limit_fb', 'name' => 'hoy'),
			array('type' => 'inv_limit', 'value' => self::capped('inv', $cfg['inv_max']), 'fb' => 'cmd_inv_limit_fb', 'name' => 'inv'),
			array('type' => 'charge_limit', 'value' => self::capped('charge', $cfg['charge_max']), 'fb' => 'cmd_charge_limit_fb', 'name' => 'charge'),
		);
		foreach ($todo as $a) {
			try {
				// retour ramené en W (la charge peut être lue en A) ; absent, illisible ou hors plage : dernière valeur envoyée
				$fb = self::readCmd(self::cfg($a['fb']));
				$cur = ($fb !== null) ? self::fbWatts($a['name'], $fb['value'], $a['value']) : null;
				if ($cur === null) {
					$cur = self::lastSent($a['name'], $a['value']);
				}
				if ($cur < (float) $a['value'] - 60) {
					$a['reason'] = $_reason;
					self::applyAction($a, time());
				}
			} catch (Throwable $e) {
				log::add('energyManager', 'error', 'Remise des limites : ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
			}
		}
	}

	/**
	 * Remet en état les splits allumés par le plugin (mem['clim']['splits'], on_by_us) : consigne d'origine puis Off.
	 * Chaque split remis en état est retiré de la mémoire (jamais deux fois). Un split dont l'ESP est hors ligne ou dont
	 * les commandes manquent ne reçoit rien (avertissement) et reste en mémoire. Ne lève jamais d'exception.
	 * @param string $_reason raison journalisée et écrite dans « Dernière décision »
	 * @param int|null $_onlyId seulement ce split (voyant mis au rouge par l'utilisateur)
	 */
	public static function restoreClims($_reason, $_onlyId = null) {
		try {
			$mem = self::cacheJson('energyManager::mem');
			$splits = (isset($mem['clim']['splits']) && is_array($mem['clim']['splits'])) ? $mem['clim']['splits'] : array();
			$changed = false;
			foreach ($splits as $id => $ms) {
				if (($_onlyId !== null && (int) $id !== (int) $_onlyId) || !is_array($ms) || empty($ms['on_by_us'])) {
					continue;
				}
				try {
					if (self::restoreClim((int) $id, $ms, $_reason)) {
						unset($mem['clim']['splits'][$id]);
						$changed = true;
					}
				} catch (Throwable $e) {
					log::add('energyManager', 'error', 'Remise en état de la clim #' . $id . ' : ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
				}
			}
			if ($changed) {
				cache::set('energyManager::mem', json_encode((object) $mem));
			}
		} catch (Throwable $e) {
			log::add('energyManager', 'error', 'Remise en état des clims : ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
		}
	}

	/**
	 * Passage simulation → réel : retire de mem['clim']['splits'] chaque split sans ordre réellement exécuté
	 * (pas de clim_sent). Le moteur le voit alors non allumé dans un groupe déjà démarré et refait la séquence
	 * du matin (consigne d'origine relue, consigne de repos, puis mode). Ne lève jamais d'exception.
	 */
	public static function purgeSimClims() {
		try {
			$mem = self::cacheJson('energyManager::mem');
			if (!isset($mem['clim']['splits']) || !is_array($mem['clim']['splits'])) {
				return;
			}
			$changed = false;
			foreach (array_keys($mem['clim']['splits']) as $id) {
				$sent = self::cacheJson('energyManager::clim_sent::' . $id);
				if (!isset($sent['t'])) {
					unset($mem['clim']['splits'][$id]);
					$changed = true;
				}
			}
			if ($changed) {
				cache::set('energyManager::mem', json_encode((object) $mem));
				log::add('energyManager', 'info', 'Passage en réel : clims allumées seulement en simulation oubliées, elles suivront la séquence du matin.');
			}
		} catch (Throwable $e) {
			log::add('energyManager', 'error', 'Passage en réel des clims : ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
		}
	}

	/**
	 * Un split : consigne d'origine puis Off.
	 * @param array|null $_sent dernier ordre réellement exécuté (null : lu dans clim_sent)
	 * @return bool true si le split peut être oublié (remis en état, supprimé, ou jamais réellement commandé)
	 */
	private static function restoreClim($_id, array $_ms, $_reason, $_sent = null) {
		$eq = eqLogic::byId($_id);
		if (!is_object($eq)) {
			return true; // équipement supprimé : plus rien à remettre en état
		}
		$name = $eq->getName();
		// dernier ordre exécuté : celui gardé avec la mémoire du split (clim_hold) s'il est fourni, sinon clim_sent
		$sent = is_array($_sent) ? $_sent : self::cacheJson('energyManager::clim_sent::' . $_id);
		if (!isset($sent['t'])) {
			// allumé seulement en simulation (aucun ordre réellement exécuté) : rien à remettre en état
			log::add('energyManager', 'info', $name . ' : aucun ordre réellement envoyé, rien à remettre en état.');
			return true;
		}
		$cc = self::climCommands($eq);
		if (count($cc['missing']) > 0) {
			log::add('energyManager', 'warning', $name . ' : commandes introuvables (' . implode(', ', $cc['missing']) . '), consigne d\'origine et Off non envoyés.');
			return false;
		}
		if (!self::climOnline($cc)) {
			log::add('energyManager', 'warning', $name . ' : ESP hors ligne, consigne d\'origine et Off non envoyés.');
			return false;
		}
		$todo = array();
		if (isset($_ms['origin']) && is_numeric($_ms['origin'])) {
			$origin = energyManagerClim::bound(energyManagerClim::round05($_ms['origin']), 16, 31);
			$todo[] = array('type' => 'clim_setpoint', 'id' => $_id, 'value' => $origin, 'reason' => $_reason);
		}
		$todo[] = array('type' => 'clim_mode', 'id' => $_id, 'value' => 'off', 'reason' => $_reason);
		foreach ($todo as $a) {
			if (self::applyAction($a, time()) === false) {
				return false;
			}
		}
		// remis en état : rien de périmé ne doit rester (sinon purgeSimClims croirait à un ordre réel plus tard)
		self::climForget($_id);
		return true;
	}

	/**
	 * Minute du jour du « soir » : quand un ciel clair ne donne plus que le talon de la maison (hauteur du soleil, coefficient K appris).
	 * Sans latitude/longitude de Jeedom ou sans K appris : l'ancienne heure saisie (clé evening_hour, 19 h par défaut). Une ligne de journal par jour.
	 */
	public static function eveningMinute() {
		$now = time();
		$fallback = (int) round(self::cfgNum('evening_hour', 19) * 60);
		$st = self::cacheJson('energyManager::solar_k');
		$r = energyManagerSolar::evening(array(
			'lat' => self::jeedomCoord('info::latitude'), 'lon' => self::jeedomCoord('info::longitude'),
			'ts' => $now, 'tz' => (int) round((int) date('Z', $now) / 60),
			'k' => energyManagerSolar::kValue($st, null), 'talon' => self::cfgNum('talon', 400), 'fallback' => $fallback,
		));
		$day = date('Ymd', $now);
		if ((string) cache::byKey('energyManager::evening_log')->getValue('') !== $day) {
			cache::set('energyManager::evening_log', $day);
			log::add('energyManager', 'info', 'Heure du soir : ' . sprintf('%dh%02d', intdiv($r['min'], 60), $r['min'] % 60)
				. ($r['why'] === '' ? ' (le ciel clair passe sous le talon de ' . round(self::cfgNum('talon', 400)) . ' W, production de référence ' . round((float) energyManagerSolar::kValue($st, null)) . ' W)'
					: ' (valeur de repli : ' . $r['why'] . ')'));
		}
		return $r['min'];
	}

	/** Latitude ou longitude saisie dans la configuration de Jeedom ; null si absente. */
	private static function jeedomCoord($_key) {
		$v = config::byKey($_key);
		return (is_numeric($v) && abs((float) $v) > 0.0001) ? (float) $v : null;
	}

	/** Apprentissage du coefficient K (production d'un ciel clair) : le meilleur rapport production / sinus de la hauteur du soleil de chaque jour. */
	private static function learnSolar(array $_state, $_now) {
		$lat = self::jeedomCoord('info::latitude');
		$lon = self::jeedomCoord('info::longitude');
		if ($lat === null || $lon === null || !isset($_state['pv']) || !is_numeric($_state['pv'])) {
			return;
		}
		// la production masquée par la limite Hoymiles compte : le ciel aurait donné cette puissance
		$hid = (isset($_state['mem']['hoy_hidden']) && is_numeric($_state['mem']['hoy_hidden'])) ? max(0.0, (float) $_state['mem']['hoy_hidden']) : 0.0;
		$sample = energyManagerSolar::kSample((float) $_state['pv'] + $hid, energyManagerSolar::elevation($lat, $lon, $_now), self::cfgNum('min_pv', 300));
		if ($sample === null) {
			return;
		}
		$st = self::cacheJson('energyManager::solar_k');
		$day = date('Ymd', $_now);
		if (isset($st['days'][$day]) && (float) $st['days'][$day] >= $sample) {
			return; // rien de mieux aujourd'hui : pas d'écriture
		}
		cache::set('energyManager::solar_k', json_encode(energyManagerSolar::kUpdate($st, $day, $sample)));
	}

	/** Paramètres du moteur : valeurs du plugin + sélecteurs du widget. */
	/** Plafonds manuels des limites (curseurs du widget) : hoy, charge, inv => W, ou null quand le plugin pilote librement. */
	public static function limitCaps() {
		$maxes = array('hoy' => array('hoy_max', 7600), 'charge' => array('charge_max', 3680), 'inv' => array('inv_max', 4000));
		$out = array();
		foreach ($maxes as $n => $mx) {
			$v = trim((string) self::cfg('cap_' . $n, ''));
			$out[$n] = is_numeric($v) ? max(0.0, min(self::cfgNum($mx[0], $mx[1]), (float) $v)) : null;
		}
		return $out;
	}

	/** Valeur bornée par le plafond manuel de la limite (s'il y en a un). */
	private static function capped($_name, $_value) {
		$c = self::limitCaps();
		return isset($c[$_name]) ? min((float) $_value, (float) $c[$_name]) : (float) $_value;
	}

	/**
	 * Curseur du widget : « auto » efface le plafond (voyant vert, le plugin reprend la main) ; un nombre de W devient le plafond
	 * (voyant rouge) et part tout de suite à l'appareil, même en simulation ou pilotage désactivé : c'est l'ordre de l'utilisateur.
	 */
	public static function setLimitCap($_name, $_value) {
		$maxes = array('hoy' => array('hoy_max', 7600, 'hoymiles'), 'charge' => array('charge_max', 3680, 'charge_limit'), 'inv' => array('inv_max', 4000, 'inv_limit'));
		if (!isset($maxes[$_name])) {
			return;
		}
		$v = trim((string) $_value);
		if ($v === 'auto') {
			config::save('cap_' . $_name, '', 'energyManager');
			log::add('energyManager', 'info', 'Plafond manuel « ' . $_name . ' » effacé : le plugin pilote de nouveau cette limite.');
		} elseif (is_numeric($v) && (float) $v >= 0) {
			$w = (int) round(min(self::cfgNum($maxes[$_name][0], $maxes[$_name][1]), (float) $v));
			config::save('cap_' . $_name, (string) $w, 'energyManager');
			log::add('energyManager', 'info', 'Plafond manuel « ' . $_name . ' » réglé à ' . $w . ' W depuis le widget.');
			self::applyAction(array('type' => $maxes[$_name][2], 'value' => $w, 'reason' => 'plafond manuel ' . $w . ' W (curseur du widget)'), time());
		} else {
			return;
		}
		$main = self::mainEq();
		if (is_object($main)) {
			$main->checkAndUpdateCmd('limits_cap', json_encode(self::limitCaps()));
		}
	}

	/**
	 * Curseur de la case du ballon : « auto » rend la main au plugin (voyant vert) ; un nombre de W (0 à 2000) devient le plafond de ce que
	 * la batterie peut ajouter au solaire et à EDF pour ce ballon (voyant rouge ; voir energyManagerEngine::ecsLoan).
	 */
	public static function setEcsCap($_eqId, $_value) {
		$eq = eqLogic::byId($_eqId);
		if (!is_object($eq) || $eq->getEqType_name() !== 'energyManager' || $eq->getConfiguration('eqType') !== 'ecs') {
			return;
		}
		$v = trim((string) $_value);
		if ($v === 'auto') {
			config::save('ecs_cap_' . $eq->getId(), '', 'energyManager');
			log::add('energyManager', 'info', $eq->getName() . ' : prêt de la batterie au ballon : le plugin décide de nouveau.');
			$shown = '';
		} elseif (is_numeric($v) && (float) $v >= 0) {
			$w = (int) round(min(2000.0, (float) $v));
			config::save('ecs_cap_' . $eq->getId(), (string) $w, 'energyManager');
			log::add('energyManager', 'info', $eq->getName() . ' : prêt de la batterie au ballon réglé à la main à ' . $w . ' W (curseur du widget).');
			$shown = $w;
		} else {
			return;
		}
		if (is_array(self::$_cfgMemo)) {
			self::$_cfgMemo['ecs_cap_' . $eq->getId()] = (string) $shown;
		}
		$eq->checkAndUpdateCmd('ecs_cap', $shown);
	}

	public static function engineConfig() {
		// valeurs numériques lues par cfgNum : une saisie illisible (« 4 000 », « abc ») donne le défaut, jamais 0
		// (un maximum Hoymiles ou onduleur à 0 couperait la production ou ferait croire à des mesures incohérentes)
		return array(
			'soc_min' => self::cfgNum('soc_min', 10),
			'batt_target' => (int) self::cfgNum('batt_target', 100),
			'charge_max' => self::cfgNum('charge_max', 3680),
			'inv_max' => self::cfgNum('inv_max', 4000),
			'hoy_max' => self::cfgNum('hoy_max', 7600),
			'inj_critical' => self::cfgNum('inj_critical', 500),
			'inj_legal' => self::cfgNum('inj_legal', 3000),
			'hoy_inj_tol' => self::cfgNum('hoy_inj_tol', 300),
			'vac_hoy_w' => self::cfgNum('vac_hoy_w', 500),
			'imp_off' => self::cfgNum('imp_off', 150),
			'min_pv' => self::cfgNum('min_pv', 300),
			'tesla_priority' => self::cfg('tesla_priority', 'tesla'),
			'night_reserve' => self::effectiveReserve(),
			'battery_threshold' => self::cfgNum('battery_threshold', 80),
			'ecs_deadline' => self::cfgNum('ecs_deadline', 16) * 60,
			'evening' => (float) self::eveningMinute(),
			'talon' => self::cfgNum('talon', 400),
			'batt_kwh' => self::cfgNum('batt_kwh', 16),
			'charge_low' => self::cfgNum('charge_low', 1000),
			'charge_medium' => self::cfgNum('charge_medium', 2500),
			'charge_choice' => (string) self::cfg('charge_choice', 'high'),
			// climatisations : délais saisis en minutes, le moteur les lit en secondes
			'clim_margin' => self::cfgNum('clim_margin', 200),
			'clim_start_delay' => self::cfgNum('clim_start_delay', 10) * 60,
			'clim_stop_delay' => self::cfgNum('clim_stop_delay', 30) * 60,
			'clim_step_interval' => self::cfgNum('clim_step_interval', 4) * 60,
			'clim_step' => self::cfgNum('clim_step', 0.5),
			'clim_up_w' => self::cfgNum('clim_up_w', 200),
			'clim_cruise_w' => self::cfgNum('clim_cruise_w', 100),
			'clim_cruise_s' => self::cfgNum('clim_cruise_min', 5) * 60,
			'clim_rest_import' => self::cfgNum('clim_rest_import', 1000),
			// soleil direct et batterie (v0.16) : % et minutes saisis, le moteur lit une part (0-1) et des secondes
			'start_ratio' => max(0.7, min(1.0, self::cfgNum('start_ratio', 100) / 100)),
			'batt_draw_off' => self::cfgNum('batt_draw_off', 300),
			'batt_draw_hold' => self::cfgNum('batt_draw_hold', 60),
			'restart_min' => self::cfgNum('restart_min', 3) * 60,
			'lost_margin_kwh' => self::cfgNum('lost_margin_kwh', 1),
			'ecs_loan_max_w' => self::cfgNum('ecs_loan_max_w', 0),
			'ecs_loan_min_soc' => self::cfgNum('ecs_loan_min_soc', 0),
			'batt_eff' => self::battEff()['eff'],
			'inv_zero_ecs_edf' => (int) self::cfgNum('inv_zero_ecs_edf', 1),
			'grey_hold' => (int) self::cfgNum('grey_hold', 1),
		);
	}

	/**
	 * Réglage numérique d'un équipement : défaut si vide, illisible ou hors de [min ; max] (jamais 0 par erreur de saisie).
	 */
	private static function eqNum($_eq, $_key, $_default, $_min = null, $_max = null) {
		$v = $_eq->getConfiguration($_key, '');
		if (!is_numeric($v) || ($_min !== null && (float) $v < $_min) || ($_max !== null && (float) $v > $_max)) {
			return (float) $_default;
		}
		return (float) $v;
	}

	/** Valeur numérique de la configuration ; défaut si vide ou illisible. */
	private static function cfgNum($_key, $_default) {
		$v = self::cfg($_key, $_default);
		return is_numeric($v) ? (float) $v : (float) $_default;
	}

	/** Rendement aller-retour de la batterie utilisé : médiane mesurée (3 jours au moins) ou réglage. */
	public static function battEff() {
		return energyManagerEngine::battEffEffective(energyManagerEngine::battEffParse((string) self::cfg('batt_eff_history', '')), self::cfg('batt_eff', 85));
	}

	/** Texte de l'origine du rendement, pour la commande « Rendement batterie (origine) ». */
	public static function battEffText() {
		$b = self::battEff();
		return ($b['origin'] === 'measured')
			? 'mesuré sur ' . $b['n'] . ' jours'
			: 'réglage, ' . $b['n'] . ' mesure' . ($b['n'] > 1 ? 's' : '') . ' sur 3';
	}

	/**
	 * Mesure du rendement de la batterie avec les compteurs du jour (kWh chargés / déchargés), indépendante du pilotage.
	 * Sans les deux compteurs ou sans SOC, ne fait rien. Chaque journée fermée ajoute un rendement à l'historique (14 derniers).
	 */
	private static function learnBattEff(array $_state, $_now) {
		if (trim((string) self::cfg('cmd_kwh_charge', '')) === '' || trim((string) self::cfg('cmd_kwh_discharge', '')) === ''
			|| !isset($_state['soc']) || !is_numeric($_state['soc'])) {
			return;
		}
		$c = self::readCmd(self::cfg('cmd_kwh_charge'));
		$d = self::readCmd(self::cfg('cmd_kwh_discharge'));
		$cv = ($c !== null && is_numeric($c['value'])) ? (float) $c['value'] : null;
		$dv = ($d !== null && is_numeric($d['value'])) ? (float) $d['value'] : null;
		$step = energyManagerEngine::battEffStep(self::cacheJson('energyManager::eff_state'), $_now, date('Ymd', $_now), strtotime('today', $_now),
			$cv, $dv, (float) $_state['soc'], self::cfgNum('batt_kwh', 16));
		cache::set('energyManager::eff_state', json_encode($step['state']));
		if ($step['closed'] === null) {
			return;
		}
		$cl = $step['closed'];
		$day = substr($cl['day'], 6, 2) . '/' . substr($cl['day'], 4, 2);
		$detail = 'chargé ' . round($cl['c'], 2) . ' kWh, déchargé ' . round($cl['dis'], 2) . ' kWh, SOC ' . round($cl['soc0']) . ' → ' . round($cl['soc1']) . ' %';
		if ($step['eff'] === null) {
			log::add('energyManager', 'debug', 'Rendement batterie du ' . $day . ' non retenu : ' . $step['why'] . ' (' . $detail . ').');
			return;
		}
		$h = energyManagerEngine::battEffAdd((string) self::cfg('batt_eff_history', ''), $step['eff']);
		config::save('batt_eff_history', $h, 'energyManager');
		if (is_array(self::$_cfgMemo)) {
			self::$_cfgMemo['batt_eff_history'] = $h;
		}
		log::add('energyManager', 'info', 'Rendement batterie du ' . $day . ' : ' . round($step['eff'] * 100) . ' % (' . $detail . '). Utilisé : ' . round(self::battEff()['eff'] * 100) . ' % (' . self::battEffText() . ').');
	}

	/* ************************ Habitudes, journée réelle, plan (v0.17) ************************ */

	/** Série array(horodatage, valeur) de l'historique Jeedom d'une commande, triée. */
	private static function historySeries($_cmdId, $_start, $_end) {
		$out = array();
		foreach (history::all($_cmdId, date('Y-m-d H:i:s', $_start), date('Y-m-d H:i:s', $_end)) as $h) {
			$v = $h->getValue();
			$t = strtotime($h->getDatetime());
			if (is_numeric($v) && $t !== false) {
				$out[] = array($t, (float) $v);
			}
		}
		usort($out, function ($a, $b) { return $a[0] - $b[0]; });
		return $out;
	}

	/**
	 * Apprentissage des habitudes : une fois par jour (premier cycle après 3 h, ou tout de suite si rien n'est appris).
	 * Maison (historique de la commande Maison) moins chaque équipement du plugin (historique de sa commande de puissance
	 * source, sinon de sa propre commande Puissance), heure par heure, puis grille 7 x 24 des médianes.
	 */
	private static function learnHabits($_now) {
		$today = date('Ymd', $_now);
		if ((string) cache::byKey('energyManager::habits_day')->getValue('') === $today) {
			return;
		}
		if ((int) date('G', $_now) < 3 && trim((string) self::cfg('habits_grid', '')) !== '') {
			return;
		}
		cache::set('energyManager::habits_day', $today); // une tentative par jour, même en échec
		$weeks = (int) max(3, min(8, self::cfgNum('habits_weeks', 5)));
		$todayStart = strtotime('today', $_now);
		$from = $todayStart - $weeks * 7 * 86400;
		$save = function ($grid, $meta) {
			if ($grid !== null) {
				config::save('habits_grid', $grid, 'energyManager');
			}
			config::save('habits_meta', $meta, 'energyManager');
			if (is_array(self::$_cfgMemo)) {
				if ($grid !== null) {
					self::$_cfgMemo['habits_grid'] = $grid;
				}
				self::$_cfgMemo['habits_meta'] = $meta;
			}
		};
		$house = self::resolveCmd(self::cfg('cmd_house'));
		if (!is_object($house) || (int) $house->getIsHistorized() !== 1) {
			$save(null, $today . '|0|none');
			log::add('energyManager', 'warning', 'Habitudes : la commande Maison est absente ou n\'est pas historisée, rien à apprendre (le talon reste utilisé).');
			return;
		}
		$hourlyHouse = energyManagerHabits::hourlyKwh(self::historySeries($house->getId(), $from - 86400, $todayStart), $from, $todayStart);
		$others = array();
		$detail = array();
		$partial = false;
		foreach (self::eqList() as $eq) {
			$type = $eq->getConfiguration('eqType', 'simple');
			if ($type === 'manager') {
				continue;
			}
			$src = '';
			if ($type === 'tesla') {
				$src = (string) $eq->getConfiguration('tesla_cmd_power', '');
				if (trim($src) === '') {
					$src = (string) $eq->getConfiguration('cmd_power', '');
				}
			} elseif ($type !== 'clim') {
				$src = (string) $eq->getConfiguration('cmd_power', '');
			}
			$cmd = (trim($src) !== '') ? self::resolveCmd($src) : null;
			// ballon : son compteur d'énergie (kWh, historisé) est la source la plus fiable
			$isCounter = false;
			if ($type === 'ecs' && trim((string) $eq->getConfiguration('cmd_energy', '')) !== '') {
				$ecmd = self::resolveCmd((string) $eq->getConfiguration('cmd_energy', ''));
				if (is_object($ecmd) && (int) $ecmd->getIsHistorized() === 1) {
					$cmd = $ecmd;
					$isCounter = true;
				} else {
					log::add('energyManager', 'warning', 'Habitudes : le compteur d\'énergie du ballon n\'est pas historisé ou est introuvable, la puissance est utilisée à la place.');
				}
			}
			if (!$isCounter && (!is_object($cmd) || (int) $cmd->getIsHistorized() !== 1)) {
				$own = $eq->getCmd(null, 'power');
				$cmd = (is_object($own) && (int) $own->getIsHistorized() === 1) ? $own : null;
			}
			if ($cmd === null) {
				$partial = true;
				continue;
			}
			$series = self::historySeries($cmd->getId(), $from - 86400, $todayStart);
			if (count($series) === 0 || $series[0][0] > $from + 86400) {
				$partial = true; // historique plus court que la période apprise (commande historisée depuis peu)
			}
			$hourlyEq = $isCounter ? energyManagerHabits::hourlyFromCounter($series, $from, $todayStart) : energyManagerHabits::hourlyKwh($series, $from, $todayStart);
			if (energyManagerHabits::incoherent($hourlyEq, $hourlyHouse)) {
				$partial = true;
				// repli : la puissance propre de l'équipement, historisée par le plugin (propre, mais seulement depuis son activation)
				$ownCmd = $eq->getCmd(null, 'power');
				$ownH = array();
				if (is_object($ownCmd) && (int) $ownCmd->getIsHistorized() === 1 && (int) $ownCmd->getId() !== (int) $cmd->getId()) {
					$ownH = energyManagerHabits::hourlyKwh(self::historySeries($ownCmd->getId(), $from - 86400, $todayStart), $from, $todayStart);
				}
				$useOwn = count($ownH) > 0 && !energyManagerHabits::incoherent($ownH, $hourlyHouse);
				log::add('energyManager', 'warning', 'Habitudes : l\'historique de « ' . $cmd->getHumanName() . ' » (' . self::describeHourly($hourlyEq, $weeks)
					. ') dépasse celui de la maison (' . self::describeHourly($hourlyHouse, $weeks) . ') : il est ignoré'
					. ($useOwn ? ' ; remplacé par la puissance propre de l\'équipement (' . self::describeHourly($ownH, $weeks) . ').' : '.'));
				if (!$useOwn) {
					continue;
				}
				$hourlyEq = $ownH;
				$cmd = $ownCmd;
			}
			$others[] = $hourlyEq;
			$detail[] = '« ' . $eq->getName() . ' » ' . self::describeHourly(end($others), $weeks) . ' (' . $cmd->getHumanName() . ')';
		}
		log::add('energyManager', 'info', 'Habitudes : maison ' . self::describeHourly($hourlyHouse, $weeks) . ' (' . $house->getHumanName() . ') ; à retirer : '
			. (count($detail) ? implode(' ; ', $detail) : 'aucun équipement'));
		// jours d'absence et de vacances écartés (v0.19)
		$g = energyManagerHabits::grid(energyManagerHabits::subtract($hourlyHouse, $others), $weeks, $todayStart, self::absenceDays());
		if ($g['grid'] === null) {
			$save(null, $today . '|' . $g['days'] . '|none');
			log::add('energyManager', 'info', 'Habitudes : seulement ' . $g['days'] . ' jour(s) complet(s) dans l\'historique, il en faut 7 (le talon reste utilisé).');
			return;
		}
		$state = ($partial || !$g['complete']) ? 'partial' : 'complete';
		$save(energyManagerHabits::toText($g['grid']), $today . '|' . $g['days'] . '|' . $state);
		log::add('energyManager', 'info', 'Habitudes apprises sur ' . $g['days'] . ' jours (' . ($state === 'complete' ? 'complètes' : 'partielles') . ').');
	}

	/** Jours d'absence et de vacances notés (« Ymd ») : écartés de l'apprentissage des habitudes. */
	private static function absenceDays() {
		return array_values(array_filter(array_map('trim', explode(';', (string) self::cfg('absence_days', ''))), function ($d) {
			return preg_match('/^\d{8}$/', $d) === 1;
		}));
	}

	/** Note le jour comme jour d'absence (70 jours gardés), une seule écriture par jour. */
	private static function noteAbsenceDay($_now) {
		$today = date('Ymd', $_now);
		$keep = array();
		foreach (self::absenceDays() as $d) {
			if ($d !== $today && $d >= date('Ymd', $_now - 70 * 86400)) {
				$keep[] = $d;
			}
		}
		$keep[] = $today;
		config::save('absence_days', implode(';', $keep), 'energyManager');
		if (is_array(self::$_cfgMemo)) {
			self::$_cfgMemo['absence_days'] = implode(';', $keep);
		}
	}

	/** Résumé d'une série horaire pour le journal d'apprentissage : total, heures mesurées, énergie d'hier. */
	private static function describeHourly(array $_hourly, $_weeks) {
		$yStart = strtotime('today') - 86400;
		$yesterday = 0.0;
		foreach ($_hourly as $ts => $kwh) {
			if ((int) $ts >= $yStart && (int) $ts < $yStart + 86400) {
				$yesterday += (float) $kwh;
			}
		}
		$f = function ($v) {
			return str_replace('.', ',', sprintf('%.1f', $v));
		};
		return $f(array_sum($_hourly)) . ' kWh sur ' . count($_hourly) . ' h mesurées, hier ' . $f($yesterday) . ' kWh';
	}

	/** État des habitudes : complete, partial ou none, et nombre de jours. */
	public static function habitsState() {
		$meta = explode('|', (string) self::cfg('habits_meta', ''));
		$grid = energyManagerHabits::fromText((string) self::cfg('habits_grid', ''));
		$state = (count($meta) === 3 && in_array($meta[2], array('complete', 'partial'), true) && $grid !== null) ? $meta[2] : 'none';
		return array('state' => $state, 'days' => (count($meta) === 3) ? (int) $meta[1] : 0);
	}

	/** Texte de la commande « Habitudes ». */
	public static function habitsText() {
		$h = self::habitsState();
		if ($h['state'] === 'complete') {
			return 'apprises sur ' . $h['days'] . ' jours';
		}
		if ($h['state'] === 'partial') {
			return 'partielles : ' . $h['days'] . ' jours, certains équipements sans historique';
		}
		$house = self::resolveCmd(self::cfg('cmd_house'));
		if (!is_object($house) || (int) $house->getIsHistorized() !== 1) {
			return 'absentes : commande Maison non historisée';
		}
		return 'pas encore apprises (' . $h['days'] . ' jour(s) complet(s), il en faut 7)';
	}

	/**
	 * Bilan du jour (v0.21) : intègre les mesures du cycle, clôt le jour à minuit (ligne en configuration, au format texte « v;v »)
	 * et publie le résumé du widget (au plus toutes les 5 min, et à la clôture).
	 * @return array rapport de prudence apprise (ratio, n, text)
	 */
	private static function recordBilan(array $_state, $_now, $_mode, array $_fc) {
		$rows = energyManagerBilan::parse((string) self::cfg('bilan_days', ''));
		$sample = array('mode' => $_mode, 'slot' => energyManagerEngine::slotAt(energyManagerEngine::parseSlots((string) self::cfg('hc_slots', '')), (int) $_state['minute']),
			'fc' => $_fc['kwh'], 'p_hp' => energyManagerBilan::price(self::cfg('price_hp', '')), 'p_hc' => energyManagerBilan::price(self::cfg('price_hc', '')),
			'pv' => $_state['pv'], 'grid' => $_state['grid'], 'batt' => $_state['batt'], 'soc' => $_state['soc'],
			'hidden' => (isset($_state['mem']['hoy_hidden']) && is_numeric($_state['mem']['hoy_hidden'])) ? (float) $_state['mem']['hoy_hidden'] : 0.0);
		$st = energyManagerBilan::step(self::cacheJson('energyManager::bilan_day'), $_now, $sample);
		cache::set('energyManager::bilan_day', json_encode($st['d']));
		$main = self::mainEq();
		$closedNow = false;
		if ($st['closed'] !== null) {
			$row = energyManagerBilan::row($st['closed']);
			$txt = energyManagerBilan::addRow((string) self::cfg('bilan_days', ''), $row);
			config::save('bilan_days', $txt, 'energyManager');
			if (is_array(self::$_cfgMemo)) {
				self::$_cfgMemo['bilan_days'] = $txt;
			}
			$rows = energyManagerBilan::parse($txt);
			$closedNow = true;
			log::add('energyManager', 'info', 'Bilan du ' . $row['day'] . ' : achat HP ' . $row['hp'] . ' kWh, HC ' . $row['hc'] . ' kWh, renvoi ' . $row['exp'] . ' kWh'
				. ($row['cost'] !== null ? ', ' . $row['cost'] . ' €' : '') . ($row['ok'] === 1 ? '' : ' (jour incomplet)'));
			if (is_object($main)) {
				foreach (array('bilan_cost' => $row['cost'], 'bilan_hp' => $row['hp'], 'bilan_hc' => $row['hc'], 'bilan_exp' => $row['exp'],
					'bilan_auto' => ($row['pv'] > 0) ? round(100 * ($row['pv'] - $row['exp']) / $row['pv']) : null) as $k => $v) {
					if ($v !== null) {
						$main->checkAndUpdateCmd($k, $v);
					}
				}
			}
		}
		$pr = energyManagerBilan::ratio($rows, $_now);
		if (is_object($main) && ($closedNow || $_now - (int) cache::byKey('energyManager::bilan_pub')->getValue(0) >= 300)) {
			$sum = energyManagerBilan::summary($rows, $st['d'], $_now, self::cfgNum('batt_kwh', 16));
			$sum['prudence'] = $pr;
			$json = json_encode($sum, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
			if ($json !== false) {
				$main->checkAndUpdateCmd('bilan', $json);
				cache::set('energyManager::bilan_pub', $_now);
			}
		}
		return $pr;
	}

	/** Journée réelle : soleil et maison hors équipements (moyennes horaires) et SOC au début de chaque heure, en cache. */
	private static function recordReal(array $_state, $_now) {
		$day = date('Ymd', $_now);
		$r = self::cacheJson('energyManager::real');
		if (!isset($r['day']) || $r['day'] !== $day) {
			$r = array('day' => $day, 't' => 0, 'h' => array(), 'soc' => array());
		}
		$dt = ((int) $r['t'] > 0) ? min(120, max(0, $_now - (int) $r['t'])) : 0;
		$r['t'] = $_now;
		$hh = (string) (int) date('G', $_now);
		if (!isset($r['h'][$hh])) {
			$r['h'][$hh] = array(0, 0, 0, 0, 0, 0);
		}
		// v0.18 : achat EDF, renvoi au réseau (W·s) et durée mesurée du réseau ; une heure enregistrée avant la mise à jour est complétée
		$r['h'][$hh] = array_pad($r['h'][$hh], 6, 0);
		$managed = 0.0;
		foreach ($_state['all_equips'] as $e) {
			$managed += (float) $e['power_real'];
		}
		if ($dt > 0 && $_state['pv'] !== null && $_state['house'] !== null) {
			$r['h'][$hh][0] += max(0, (float) $_state['pv']) * $dt;
			$r['h'][$hh][1] += max(0, (float) $_state['house'] - $managed) * $dt;
			$r['h'][$hh][2] += $dt;
		}
		if ($dt > 0 && is_numeric($_state['grid'])) {
			$g = (float) $_state['grid'];
			$r['h'][$hh][3] += max(0, $g) * $dt;
			$r['h'][$hh][4] += max(0, -$g) * $dt;
			$r['h'][$hh][5] += $dt;
		}
		if (!isset($r['soc'][$hh]) && is_numeric($_state['soc'])) {
			$r['soc'][$hh] = round((float) $_state['soc'], 1);
		}
		cache::set('energyManager::real', json_encode($r));
	}

	/** Soleil pessimiste heure par heure (kWh) d'une prévision, ou null. */
	private static function sunHourly($_fc, $_ratioFallback) {
		if (!is_array($_fc) || !isset($_fc['hourly']) || !is_array($_fc['hourly'])) {
			return null;
		}
		$ratio = (is_numeric($_fc['kwh']) && is_numeric($_fc['low_kwh']) && (float) $_fc['kwh'] > 0) ? min(1.0, max(0.0, (float) $_fc['low_kwh'] / (float) $_fc['kwh'])) : $_ratioFallback;
		$out = array();
		for ($h = 0; $h < 24; $h++) {
			$v = isset($_fc['hourly'][$h]) ? $_fc['hourly'][$h] : null;
			$out[] = is_numeric($v) ? (float) $v * $ratio : 0.0;
		}
		return $out;
	}

	/** Plan heure par heure publié dans la commande « Plan » (toutes les 15 min, ou quand la prévision change). */
	private static function publishPlan(array $_state, array $_result, $_now) {
		$main = self::mainEq();
		if (!is_object($main)) {
			return;
		}
		$fp = md5(json_encode(array($_state['forecast_hourly'], isset($_state['forecast_tomorrow']) ? $_state['forecast_tomorrow'] : null, self::cfg('habits_meta', ''), self::cacheJson('energyManager::solcast_why'),
			isset($_state['cons_hourly']) ? $_state['cons_hourly'] : null)));
		$forced = (int) cache::byKey('energyManager::plan_renew')->getValue(0) > (int) cache::byKey('energyManager::plan_at')->getValue(0);
		if (!$forced && $_now - (int) cache::byKey('energyManager::plan_at')->getValue(0) < 900 && (string) cache::byKey('energyManager::plan_fp')->getValue('') === $fp) {
			return;
		}
		$cfg = array_merge(energyManagerEngine::DEFAULTS, $_state['cfg']);
		$minute = (int) $_state['minute'];
		$talonK = (float) $cfg['talon'] / 1000;
		$grid = energyManagerHabits::fromText((string) self::cfg('habits_grid', ''));
		$wd = (int) date('N', $_now) - 1;
		$ratio = (is_numeric($_state['forecast_kwh']) && is_numeric($_state['forecast_low_kwh']) && (float) $_state['forecast_kwh'] > 0)
			? min(1.0, max(0.0, (float) $_state['forecast_low_kwh'] / (float) $_state['forecast_kwh'])) : 1.0;
		$sunToday = self::sunHourly(array('hourly' => $_state['forecast_hourly'], 'kwh' => $_state['forecast_kwh'], 'low_kwh' => $_state['forecast_low_kwh']), $ratio);
		$sunTomorrow = self::sunHourly(isset($_state['forecast_tomorrow']) ? $_state['forecast_tomorrow'] : null, $ratio);
		$ecs = array();
		foreach ($_state['equips'] as $e) {
			if ($e['type'] !== 'ecs' || $e['mode'] !== 'auto') {
				continue;
			}
			$hot = !empty($e['done_today']) || !empty($e['hot_today']);
			$learned = energyManagerEngine::ecsLearnedNeed(energyManagerEngine::ecsSamplesParse((string) self::cfg('ecs_samples_' . $e['id'], '')), null, 0);
			$ecs[] = array('power' => (float) $e['power_theo'], 'today' => $hot ? 0.0 : energyManagerEngine::ecsNeed($e, $cfg),
				'tomorrow' => ($learned !== null) ? $learned : (float) $cfg['ecs_liters'] * 1.163 * 10 / 1000);
		}
		$hc = array();
		$aft = null;
		foreach (energyManagerEngine::parseSlots(self::cfg('hc_slots', '')) as $sl) {
			if ($sl[2] === 'HC') {
				$hc[] = array((int) $sl[0], (int) $sl[1]);
				if ($sl[0] >= 720 && $sl[0] < 1080) {
					$aft = array((int) $sl[0], (int) $sl[1]);
				}
			}
		}
		$mem = isset($_result['mem']) && is_array($_result['mem']) ? $_result['mem'] : array();
		$reserve = (float) $cfg['night_reserve'];
		$absCons = energyManagerDialog::absenceCons(energyManagerDialog::load(cache::byKey('energyManager::dialog')->getValue('')), $_now);
		$planIn = array(
			'minute' => $minute, 'soc' => is_numeric($_state['soc']) ? (float) $_state['soc'] : 50, 'cap_kwh' => (float) $cfg['batt_kwh'],
			'target' => (float) $cfg['batt_target'], 'soc_min' => (float) $cfg['soc_min'], 'reserve' => $reserve, 'eff' => (float) $cfg['batt_eff'],
			'charge_max' => self::capped('charge', (float) $cfg['charge_max']), 'hc' => $hc, 'hc_afternoon' => $aft,
			'today' => array('sun' => $sunToday, 'cons' => ($absCons !== null) ? $absCons : energyManagerHabits::day($grid, $wd, $talonK)),
			'tomorrow' => array('sun' => $sunTomorrow, 'cons' => ($absCons !== null) ? $absCons : energyManagerHabits::day($grid, ($wd + 1) % 7, $talonK)),
			'ecs' => $ecs, 'grey' => isset($mem['grey']) && (int) $mem['grey'] === 1,
			'grey_morning' => 360, 'grey_margin' => 5, 'evening' => (int) $cfg['evening'],
		);
		$plan = energyManagerPlan::build($planIn);
		// garde des heures creuses de la nuit (v0.19) : le plan est simulé une seconde fois, batterie gardée pendant la prochaine
		// fenêtre d'heures creuses de la nuit ; la question n'est posée que si les achats en heures pleines baissent vraiment
		$night = null;
		$todayStart = strtotime('today', $_now);
		$win = energyManagerDialog::nightHcWindow(energyManagerEngine::parseSlots(self::cfg('hc_slots', '')), $_now);
		if ($win !== null && $win['to'] <= $todayStart + 2 * 86400) {
			$hold = array();
			for ($t = $win['from'] - ($win['from'] % 3600); $t < $win['to']; $t += 3600) {
				$idx = (int) floor(($t - $todayStart) / 86400) * 24 + (int) date('G', $t);
				if ($idx >= 0 && $idx < 48) {
					$hold[] = $idx;
				}
			}
			$planH = energyManagerPlan::build(array_merge($planIn, array('hold_hours' => $hold)));
			$socTo = energyManagerDialog::planSocAt($plan, $todayStart, $win['to']);
			$socToH = energyManagerDialog::planSocAt($planH, $todayStart, $win['to']);
			$night = array('from' => $win['from'], 'to' => $win['to'],
				'hp' => round($plan['days'][0]['edf_hp'] + $plan['days'][1]['edf_hp'], 1), 'hp_hold' => round($planH['days'][0]['edf_hp'] + $planH['days'][1]['edf_hp'], 1),
				'held' => ($socTo !== null && $socToH !== null) ? round(($socToH - $socTo) / 100 * (float) $cfg['batt_kwh'], 1) : 0.0);
		}
		// affichage : prévision normale (le plan, lui, suit le scénario prudent « plus de nuages »)
		$sunTodayN = self::sunHourly(array('hourly' => $_state['forecast_hourly'], 'kwh' => null, 'low_kwh' => null), 1.0);
		$sunTomorrowN = self::sunHourly(isset($_state['forecast_tomorrow']) && is_array($_state['forecast_tomorrow'])
			? array('hourly' => $_state['forecast_tomorrow']['hourly'], 'kwh' => null, 'low_kwh' => null) : null, 1.0);
		$plan['days'][0]['sun_n'] = $sunTodayN;
		$plan['days'][1]['sun_n'] = $sunTomorrowN;
		$sm = energyManagerPlan::summary($plan, array('weekday_today' => $wd, 'weekday_tomorrow' => ($wd + 1) % 7, 'habits' => self::habitsState()['state'],
			'sun_n' => array($sunTodayN === null ? null : array_sum($sunTodayN), $sunTomorrowN === null ? null : array_sum($sunTomorrowN)),
			'sun_why' => self::cacheJson('energyManager::solcast_why'), 'prudence' => isset($_state['prudence']) ? $_state['prudence'] : null));
		$plan['days'][0]['text'] = $sm['today'];
		$plan['days'][1]['text'] = $sm['tomorrow'];
		// journée réelle : moyennes horaires (kW = kWh de l'heure) et SOC au début de chaque heure
		$r = self::cacheJson('energyManager::real');
		$real = array('sun' => array(), 'cons' => array(), 'soc' => array());
		$nowH = intdiv($minute, 60);
		if (isset($r['day']) && $r['day'] === date('Ymd', $_now)) {
			for ($h = 0; $h <= $nowH; $h++) {
				$c = isset($r['h'][(string) $h]) ? $r['h'][(string) $h] : null;
				$real['sun'][] = ($c !== null && $c[2] > 0) ? round($c[0] / $c[2] / 1000, 3) : null;
				$real['cons'][] = ($c !== null && $c[2] > 0) ? round($c[1] / $c[2] / 1000, 3) : null;
				$real['soc'][] = isset($r['soc'][(string) $h]) ? (float) $r['soc'][(string) $h] : null;
			}
		}
		$json = array('v' => 1, 'at' => date('H:i', $_now), 'now_h' => round($minute / 60, 2), 'reserve' => round($reserve), 'hc' => $hc,
			'days' => $plan['days'], 'soc_now' => $plan['soc_now'], 'real' => $real, 'line1' => $sm['line1'], 'line2' => $sm['line2'], 'night' => $night);
		$main->checkAndUpdateCmd('plan', json_encode($json, JSON_UNESCAPED_UNICODE));
		$main->checkAndUpdateCmd('habits_text', self::habitsText());
		cache::set('energyManager::plan_at', $_now);
		cache::set('energyManager::plan_fp', $fp);
	}

	/* ************************* Fenêtre de dialogue (v0.18) ************************* */

	/** Clic du widget (« Dialogue lu », « Répondre ») mis en file : le démon l'applique au cycle suivant (une seule écriture du magasin). */
	public static function dialogInbox($_kind, $_value) {
		$in = self::cacheJson('energyManager::dialog_in');
		if ($_kind === 'read') {
			$in['read'] = (int) $_value;
		} elseif ($_kind === 'forget') {
			$in['forget'] = (isset($in['forget']) && is_array($in['forget'])) ? $in['forget'] : array();
			$in['forget'][] = (string) $_value;
			$in['forget'] = array_slice($in['forget'], -20); // démon arrêté et clics répétés : la file reste petite
		} else {
			$in['answers'] = (isset($in['answers']) && is_array($in['answers'])) ? $in['answers'] : array();
			$in['answers'][] = $_value;
			$in['answers'] = array_slice($in['answers'], -20);
		}
		cache::set('energyManager::dialog_in', json_encode($in));
	}

	/**
	 * « Nouveau plan du jour » : le plan est recalculé au prochain cycle (sans attendre ses 15 min), puis un nouveau message
	 * « plan du jour » est publié (voir dialogStep). Le moteur n'est pas touché.
	 */
	public static function renewDailyPlan() {
		cache::set('energyManager::plan_renew', time());
		log::add('energyManager', 'info', 'Nouveau plan du jour demandé : recalcul au prochain cycle.');
	}

	/**
	 * Énergie du jour pour le schéma (compteurs choisis dans la configuration) et, pour le solaire, l'achat et la maison, sa comparaison avec
	 * le total d'hier (cmp : dir 1 plus haut, -1 plus bas, 0 égal à 1 kWh près ; d = écart). Le dernier relevé du jour est gardé en cache.
	 */
	private static function dayEnergy($_now) {
		$de = array('pv' => self::kwhCounter('cmd_kwh_pv'), 'imp' => self::kwhCounter('cmd_kwh_grid'), 'house' => self::kwhCounter('cmd_kwh_house'),
			'bin' => self::kwhCounter('cmd_kwh_charge'), 'bout' => self::kwhCounter('cmd_kwh_discharge'));
		$cmpKeys = array('pv' => $de['pv'], 'imp' => $de['imp'], 'house' => $de['house']);
		$hist = energyManagerDayCmp::step(self::cacheJson('energyManager::day_hist'), $_now, $cmpKeys);
		cache::set('energyManager::day_hist', json_encode($hist));
		$de['cmp'] = energyManagerDayCmp::compare($hist, $_now, $cmpKeys);
		return $de;
	}

	/** Compteur d'énergie du jour choisi dans la configuration, en kWh (unité de sa commande prise en compte) ; null s'il n'est pas renseigné ou illisible. */
	private static function kwhCounter($_key) {
		$h = trim((string) self::cfg($_key, ''));
		if ($h === '') {
			return null;
		}
		$c = self::resolveCmd($h);
		if (!is_object($c) || $c->getType() !== 'info') {
			return null;
		}
		$r = self::readCmdObj($c);
		$v = ($r === null) ? null : energyManagerHabits::toKwh($r['value'], (string) $c->getUnite());
		return ($v === null) ? null : round($v, 3);
	}

	/** Mesures du jour pour le bilan : kWh achetés en heures creuses et pleines, kWh renvoyés au réseau, journée bien mesurée. */
	private static function dayMeasures($_now, $_minute) {
		$out = array('edf_hc' => 0.0, 'edf_hp' => 0.0, 'export' => 0.0, 'complete' => false);
		$r = self::cacheJson('energyManager::real');
		if (!isset($r['day']) || $r['day'] !== date('Ymd', $_now) || !isset($r['h']) || !is_array($r['h'])) {
			return $out;
		}
		$slots = energyManagerEngine::parseSlots(self::cfg('hc_slots', ''));
		$secs = 0;
		foreach ($r['h'] as $h => $c) {
			$c = array_pad(is_array($c) ? $c : array(), 6, 0);
			// une heure entière compte dans le créneau de sa demi-heure
			$out[(energyManagerEngine::slotAt($slots, (int) $h * 60 + 30) === 'HC') ? 'edf_hc' : 'edf_hp'] += (float) $c[3] / 3600000;
			$out['export'] += (float) $c[4] / 3600000;
			$secs += (int) $c[5];
		}
		$out['complete'] = ($secs >= 0.8 * max(1, (int) $_minute * 60));
		return $out;
	}

	/**
	 * Fenêtre de dialogue : plan du jour, bilan du soir, explications des décisions, imprévus (et leur message Discord).
	 * Commande « Dialogue » publiée quand son contenu change. Interrupteur rouge : plan du jour et bilan seulement.
	 */
	private static function dialogCycle(array $_state, array $_result, $_now, $_simulation, $_active) {
		$main = self::mainEq();
		if (!is_object($main)) {
			return;
		}
		$st = energyManagerDialog::load(cache::byKey('energyManager::dialog')->getValue(''));
		$in = self::cacheJson('energyManager::dialog_in');
		if (count($in) > 0) {
			cache::set('energyManager::dialog_in', '');
			if (isset($in['read']) && (int) $in['read'] > 0) {
				$st = energyManagerDialog::markRead($st, (int) $in['read']);
			}
			foreach ((isset($in['answers']) && is_array($in['answers'])) ? $in['answers'] : array() as $a) {
				if (!is_array($a) || count($a) < 3) {
					continue;
				}
				$r = energyManagerDialog::answer($st, (int) $a[0], (string) $a[1], (int) $a[2]);
				log::add('energyManager', $r['ok'] ? 'info' : 'warning', 'Réponse ' . $a[1] . ' au message ' . (int) $a[0] . ($r['ok'] ? ' enregistrée.' : ' refusée : ' . $r['why'] . '.'));
				$st = $r['store'];
				if ($r['ok']) {
					$st = energyManagerDialog::learnFromAnswer($st, (int) $a[0], max(2, (int) self::cfg('learn_count', 3)), $_now);
				}
			}
			foreach ((isset($in['forget']) && is_array($in['forget'])) ? $in['forget'] : array() as $sit) {
				$st = energyManagerDialog::forgetRule($st, (string) $sit, $_now);
				log::add('energyManager', 'info', 'Règle apprise oubliée : ' . $sit . '.');
			}
		}
		// chauffes du ballon (démarrage, thermostat atteint) mises en attente par la surveillance
		$evq = self::cacheJson('energyManager::ecs_events');
		if (count($evq) > 0) {
			cache::set('energyManager::ecs_events', '');
			foreach ($evq as $q) {
				if (is_array($q) && isset($q['s'], $q['x'], $q['t'])) {
					$st = energyManagerDialog::add($st, (int) $q['t'], 'expl', (string) $q['s'], (string) $q['x']);
				}
			}
		}
		// réponses aux questions de la garde de nuit et de l'absence
		$st = energyManagerDialog::nightFromAnswers($st);
		$st = energyManagerDialog::absenceFromAnswers($st, $_now);
		$convenu = function ($sit) use (&$st) {
			$d = energyManagerDialog::ruleSince($st, $sit);
			return 'Comme convenu' . ($d !== '' ? ' le ' . $d : '');
		};
		$cfg = array_merge(energyManagerEngine::DEFAULTS, $_state['cfg']);
		$minute = (int) $_state['minute'];
		$pc = $main->getCmd(null, 'plan');
		$plan = (is_object($pc) && $pc->getType() === 'info') ? json_decode((string) $pc->execCmd(), true) : null;
		$plan = (is_array($plan) && isset($plan['days'][0], $plan['days'][1])) ? $plan : null;
		$info = (isset($_result['info']) && is_array($_result['info'])) ? $_result['info'] : array();
		$mem = (isset($_result['mem']) && is_array($_result['mem'])) ? $_result['mem'] : array();
		$ecsEdf = (strpos(isset($info['ecs_plan']) ? (string) $info['ecs_plan'] : '', 'EDF en heure creuse') === 0) ? 1 : 0;

		// plan du jour : premier cycle avec du soleil, au plus tard 9 h
		$pvOk = is_numeric($_state['pv']) && (float) $_state['pv'] >= (float) $cfg['min_pv'];
		// demande « Nouveau plan du jour » : on republie dès que le plan a été recalculé après la demande, à n'importe quelle heure
		$renewAt = (int) cache::byKey('energyManager::plan_renew')->getValue(0);
		$renewed = ($renewAt > 0 && (int) cache::byKey('energyManager::plan_at')->getValue(0) >= $renewAt);
		if ($renewed) {
			cache::set('energyManager::plan_renew', 0);
			unset($st['done']['plan']);
		}
		// onglet Plan : chaque plan demandé, et chaque plan automatique qui change nettement
		if ($plan !== null) {
			$st = energyManagerDialog::addPlan($st, $_now, $plan['days'][0], $renewed);
		}
		if ($plan !== null && !energyManagerDialog::doneToday($st, 'plan', $_now) && ($renewed || ($minute >= 300 && ($pvOk || $minute >= 540)))) {
			$d0 = $plan['days'][0];
			$st = energyManagerDialog::add($st, $_now, 'plan', 'plan', (string) $d0['text']);
			$st = energyManagerDialog::setDone($st, 'plan', $_now);
			$st['morning'] = array('day' => date('Ymd', $_now),
				'ok' => ($d0['full_at'] !== null || (is_numeric($d0['evening_soc']) && (float) $d0['evening_soc'] >= (float) $plan['reserve'])) ? 1 : 0,
				'ecs_edf' => $ecsEdf);
		}
		// bilan et demain : une fois par jour, à l'heure du message du soir
		if ($plan !== null && !energyManagerDialog::doneToday($st, 'bilan', $_now) && $minute >= (int) $cfg['evening'] + 15) {
			$st = energyManagerDialog::add($st, $_now, 'bilan', 'bilan', energyManagerDialog::bilanText(self::dayMeasures($_now, $minute), (string) $plan['days'][1]['text']));
			$st = energyManagerDialog::setDone($st, 'bilan', $_now);
		}
		$vacation = !empty($_state['vacation']);
		// question : garder la batterie pendant les heures creuses de la nuit (après le bilan, une fois par jour)
		if ($plan !== null && $_active && !$vacation && energyManagerDialog::doneToday($st, 'bilan', $_now) && !energyManagerDialog::doneToday($st, 'q_night', $_now)) {
			$st = energyManagerDialog::setDone($st, 'q_night', $_now);
			$nightRule = energyManagerDialog::ruleFor($st, 'night_hold');
			$win = (isset($plan['night']['from'], $plan['night']['to'])) ? $plan['night'] : null;
			if ($nightRule !== 'mute' && $win !== null && $win['from'] - $_now >= 900) {
				$nq = energyManagerDialog::nightHoldQuestion(array('lost_tomorrow' => isset($plan['days'][1]['lost']) ? (float) $plan['days'][1]['lost'] : 0.0,
					'hp' => isset($win['hp']) ? $win['hp'] : null, 'hp_hold' => isset($win['hp_hold']) ? $win['hp_hold'] : null, 'held' => isset($win['held']) ? $win['held'] : 0.0,
					'grey' => isset($mem['grey']) && (int) $mem['grey'] === 1, 'from' => (int) $win['from'], 'to' => (int) $win['to']));
				if ($nq !== null && $nightRule === 'apply') {
					$st['night'] = array('id' => 0, 'from' => $win['from'], 'to' => $win['to'], 'ok' => 1);
					$st = energyManagerDialog::add($st, $_now, 'expl', 'q_night', $convenu('night_hold') . ' : je garde la batterie pendant les heures creuses de cette nuit (de '
						. date('H:i', $win['from']) . ' à ' . date('H:i', $win['to']) . ') ; environ ' . energyManagerDialog::kwh($nq['gain']) . ' kWh achetés en heures creuses au lieu de pleines.');
				} elseif ($nq !== null) {
					$st = energyManagerDialog::add($st, $_now, 'question', 'q_night', $nq['text'], 0,
						array('until' => $win['from'], 'def' => 'la batterie se décharge comme d\'habitude', 'sit' => 'night_hold'));
					$st['night'] = array('id' => $st['seq'], 'from' => $win['from'], 'to' => $win['to'], 'ok' => 0);
				}
			}
		}
		// conseil Tesla : demain beaucoup de soleil en trop (après le bilan, une fois par jour)
		if ($plan !== null && !$vacation && energyManagerDialog::doneToday($st, 'bilan', $_now) && !energyManagerDialog::doneToday($st, 'tip', $_now)) {
			$st = energyManagerDialog::setDone($st, 'tip', $_now);
			foreach ($_state['all_equips'] as $e) {
				if ($e['type'] === 'tesla') {
					$tip = energyManagerDialog::teslaTip(isset($plan['days'][1]['sun']) && is_array($plan['days'][1]['sun']) ? $plan['days'][1]['sun'] : array(),
						isset($plan['days'][1]['cons']) && is_array($plan['days'][1]['cons']) ? $plan['days'][1]['cons'] : array(),
						isset($plan['days'][1]['lost']) ? (float) $plan['days'][1]['lost'] : 0.0, self::cfgNum('tesla_tip_kwh', 8), (string) $e['name']);
					if ($tip !== null) {
						$st = energyManagerDialog::add($st, $_now, 'conseil', 'tesla', $tip);
					}
					break;
				}
			}
		}
		// jours d'absence et de vacances : écartés de l'apprentissage des habitudes
		if ((isset($st['absence']['since']) || $vacation) && !energyManagerDialog::doneToday($st, 'absday', $_now)) {
			$st = energyManagerDialog::setDone($st, 'absday', $_now);
			self::noteAbsenceDay($_now);
		}

		// question : sauter la chauffe EDF du ballon cet après-midi (une fois par jour, dans les 3 h avant l'heure creuse)
		$hcI = self::hcInfo($minute);
		$skipRule = energyManagerDialog::ruleFor($st, 'skip_edf');
		if ($plan !== null && $_active && $hcI['afternoon_start'] !== null && $minute >= (int) $hcI['afternoon_start'] - 180 && $minute < (int) $hcI['afternoon_start']
			&& $skipRule !== 'mute' && !energyManagerDialog::doneToday($st, 'q_skip_edf', $_now)) {
			foreach ($_state['equips'] as $e) {
				if ($e['type'] !== 'ecs' || $e['mode'] !== 'auto' || !empty($e['done_today']) || !empty($e['hot_today'])) {
					continue;
				}
				$text = energyManagerDialog::skipEdfQuestion(array('water' => $e['water_temp'], 'min_temp' => $e['min_temp'],
					'skip_min' => self::cfgNum('ecs_skip_min', 45), 'need_kwh' => energyManagerEngine::ecsNeed($e, $cfg),
					'tomorrow_kwh' => isset($plan['days'][1]['lost']) ? (float) $plan['days'][1]['lost'] : 0.0));
				if ($text !== null) {
					if ($skipRule === 'apply') {
						$st = energyManagerDialog::add($st, $_now, 'expl', 'q_skip_edf', $convenu('skip_edf') . ' : pas de chauffe EDF du ballon cet après-midi, demain le soleil le chauffera.');
					} else {
						$st = energyManagerDialog::add($st, $_now, 'question', 'q_skip_edf', $text, 0,
							array('until' => $_now + ((int) $hcI['afternoon_start'] - $minute) * 60, 'def' => 'chauffe EDF comme d\'habitude', 'sit' => 'skip_edf'));
					}
					$st = energyManagerDialog::setDone($st, 'q_skip_edf', $_now);
				}
				break;
			}
		}

		$names = array();
		foreach ($_state['all_equips'] as $e) {
			$names[(string) $e['id']] = (string) $e['name'];
		}
		$name = function ($id) use ($names) { return isset($names[(string) $id]) ? $names[(string) $id] : 'Équipement ' . $id; };
		if (!$_active || !isset($info['charge_level']) || !is_array($info['charge_level'])) {
			// rien de décidé : rien à expliquer ; au retour, le premier cycle sert de point de départ
			if (!$_active) {
				$st['prev'] = array();
			}
		} else {
			$draw = is_numeric($_state['batt']) ? max(0.0, -(float) $_state['batt']) : 0.0;
			$cut = array();
			foreach ((isset($mem['draw_cut']) && is_array($mem['draw_cut'])) ? $mem['draw_cut'] : array() as $id => $t) {
				$cut[(string) $id] = array('name' => $name($id), 'draw' => $draw);
			}
			$loan = array();
			foreach ((isset($info['flows']) && is_array($info['flows'])) ? $info['flows'] : array() as $f) {
				if ($f['src'] === 'batterie' && !in_array($name($f['id']), $loan, true)) {
					$loan[] = $name($f['id']);
				}
			}
			// niveau de charge expliqué : celui de l'anticipation, max(choix, automatique). Pas la recharge « à fond » faute d'autre
			// consommateur (elle va et vient avec le ballon), ni un changement de choix fait par l'utilisateur lui-même.
			$cl = $info['charge_level'];
			$ord = array('low' => 0, 'medium' => 1, 'high' => 2);
			$ch = (isset($cl['choice']) && isset($ord[$cl['choice']])) ? $cl['choice'] : 'high';
			$au = (isset($cl['auto']) && isset($ord[$cl['auto']])) ? $cl['auto'] : $ch;
			$lvE = ($ord[$au] > $ord[$ch]) ? $au : $ch;
			$whyE = ($lvE === $cl['level']) ? preg_replace('/^(auto ↑ )?(faible|moyenne|à fond)( \(\d+ W\))? : /u', '', (string) $cl['why']) : '';
			if (isset($st['prev']['charge_choice']) && $st['prev']['charge_choice'] !== $ch) {
				$st['prev']['charge'] = $lvE;
			}
			$ev = energyManagerDialog::events($st['prev'], array(
				// raison sans le niveau en tête (« auto ↑ moyenne : … », « faible (1000 W) : … »)
				'charge' => array('level' => $lvE, 'why' => $whyE),
				'grey' => isset($mem['grey']) ? (int) $mem['grey'] : 0, 'grey_proj' => isset($mem['grey_proj']) ? $mem['grey_proj'] : null,
				'reserve' => (float) $cfg['night_reserve'],
				'inv_edf' => strpos(isset($info['inv_why']) ? (string) $info['inv_why'] : '', 'chauffe EDF') === 0,
				'loan' => $loan, 'loan_why' => isset($info['loan']) ? (string) $info['loan'] : '',
				'cut' => $cut, 'cut_why' => isset($info['loan']) ? (string) $info['loan'] : '',
				'sim' => (bool) $_simulation,
			));
			$st['prev'] = $ev['prev'];
			$st['prev']['charge_choice'] = $ch;
			foreach ($ev['events'] as $e) {
				$st = energyManagerDialog::add($st, $_now, 'expl', $e['s'], $e['x'], 3600);
			}
		}

		// imprévus : au plus toutes les 15 min, pilotage actif seulement
		if ($_active && ($_now - (int) $st['imp_eval']) >= 900) {
			$st['imp_eval'] = $_now;
			$found = array();
			$r = self::cacheJson('energyManager::real');
			$today = isset($r['day'], $r['h']) && $r['day'] === date('Ymd', $_now) && is_array($r['h']);
			$hour = intdiv($minute, 60);
			$grid = energyManagerHabits::fromText((string) self::cfg('habits_grid', ''));
			// consommation des heures complètes (pour l'absence) : 50 h gardées dans le magasin
			if ($today) {
				$complete = array();
				foreach ($r['h'] as $k => $c) {
					if ((int) $k < $hour) {
						$complete[(int) $k] = (is_array($c) && isset($c[2]) && (int) $c[2] >= 2880) ? (float) $c[1] / (int) $c[2] / 1000 : null;
					}
				}
				$st = energyManagerDialog::hoursUpdate($st, $complete, strtotime('today', $_now), $_now);
			}
			if ($grid !== null && empty($_state['vacation'])) {
				$h0 = $_now - ($_now % 3600);
				$byDay = array();
				$habitByTs = array();
				for ($t = $h0 - 48 * 3600; $t < $h0; $t += 3600) {
					$wdT = (int) date('N', $t) - 1;
					if (!isset($byDay[$wdT])) {
						$byDay[$wdT] = energyManagerHabits::day($grid, $wdT, (float) $cfg['talon'] / 1000);
					}
					$habitByTs[$t] = $byDay[$wdT][(int) date('G', $t)];
				}
				if (energyManagerDialog::returnCheck($st, $habitByTs, $_now)) {
					$st['absence'] = array();
					$st = energyManagerDialog::add($st, $_now, 'expl', 'absence', 'Retour détecté : la maison consomme de nouveau comme d’habitude, je reprends tes habitudes.');
				} else {
					$ab = energyManagerDialog::absenceCheck($st, $habitByTs, $_now);
					$absRule = energyManagerDialog::ruleFor($st, 'absence');
					if ($ab !== null && $absRule === 'apply') {
						$st['absence'] = array('since' => $_now);
						$st = energyManagerDialog::add($st, $_now, 'expl', 'absence', $convenu('absence') . ' : la maison consomme bien moins que d’habitude (' . energyManagerDialog::kwh($ab['actual'])
							. ' kWh en 48 h au lieu de ' . energyManagerDialog::kwh($ab['habit']) . '), je passe en mode absence.');
					} elseif ($ab !== null && $absRule !== 'mute') {
						$st = energyManagerDialog::add($st, $_now, 'question', 'absence', 'La maison consomme bien moins que d’habitude depuis 48 h (' . energyManagerDialog::kwh($ab['actual'])
							. ' kWh au lieu de ' . energyManagerDialog::kwh($ab['habit']) . '). Tu es absent ? Si oui, je prévois avec la consommation des dernières 24 h et ces jours ne comptent pas dans tes habitudes.',
							0, array('until' => $_now + 12 * 3600, 'def' => 'je garde tes habitudes', 'sit' => 'absence'));
						$st['absence'] = array('q' => $st['seq']);
						if (!$_simulation) {
							$st = energyManagerDialog::discordQueue($st, 'absence', 'absence probable', $_now);
						}
					}
				}
			}
			if ($today && $grid !== null) {
				$real = array();
				foreach ($r['h'] as $k => $c) {
					// énergie de l'heure = puissance moyenne mesurée, si l'heure est couverte à 80 %
					$real[(int) $k] = (is_array($c) && isset($c[2]) && (int) $c[2] >= 2880) ? (float) $c[1] / (int) $c[2] / 1000 : null;
				}
				$habit = energyManagerHabits::day($grid, (int) date('N', $_now) - 1, (float) $cfg['talon'] / 1000);
				$a = energyManagerDialog::consAnomaly($real, $habit, $hour, array('kwh' => self::cfgNum('imp_cons_kwh', 1), 'pct' => self::cfgNum('imp_cons_pct', 50)));
				if ($a !== null) {
					$found[] = array('conso', energyManagerDialog::consText($a), energyManagerDialog::consTopic($a));
				}
			}
			if ($today && $plan !== null && isset($st['morning']['day']) && $st['morning']['day'] === date('Ymd', $_now)) {
				$sunReal = 0.0;
				$sunFc = 0.0;
				for ($k = 0; $k < $hour; $k++) {
					$c = isset($r['h'][(string) $k]) ? $r['h'][(string) $k] : null;
					if (!is_array($c) || !isset($c[2]) || (int) $c[2] < 2880 || !isset($plan['days'][0]['sun'][$k])) {
						continue;
					}
					$sunReal += (float) $c[0] / (int) $c[2] / 1000;
					$sunFc += (float) $plan['days'][0]['sun'][$k];
				}
				$d0 = $plan['days'][0];
				$done = array();
				if (isset($lvE, $ch) && $lvE !== $ch) {
					$done[] = 'charge de la batterie montée sur « ' . energyManagerDialog::LEVELS[$lvE] . ' »';
				}
				if (isset($mem['grey']) && (int) $mem['grey'] === 1) {
					$done[] = 'période grise (la batterie ne se décharge plus)';
				}
				$s = energyManagerDialog::sunShortfall(array('sun_real' => $sunReal, 'sun_fc' => $sunFc, 'pct' => self::cfgNum('imp_sun_pct', 60),
					'evening_soc' => ($d0['full_at'] !== null) ? null : $d0['evening_soc'], 'reserve' => (float) $plan['reserve'],
					'morning_ok' => !empty($st['morning']['ok']), 'ecs_edf_now' => (bool) $ecsEdf, 'ecs_edf_morning' => !empty($st['morning']['ecs_edf']), 'done' => $done));
				if ($s !== null) {
					$found[] = array('soleil', $s['text'], $s['topic']);
				}
			}
			foreach ($found as $f) {
				$seq = $st['seq'];
				$st = energyManagerDialog::add($st, $_now, 'imprevu', $f[0], $f[1], 10800);
				// simulation : fenêtre seulement (comme les autres messages d'information)
				if ($st['seq'] !== $seq && !$_simulation) {
					$st = energyManagerDialog::discordQueue($st, $f[0], $f[2], $_now);
				}
			}
		}

		$fl = energyManagerDialog::discordFlush($st, $_now, array('quiet_from' => (int) round(self::cfgNum('quiet_from', 22) * 60),
			'quiet_to' => (int) round(self::cfgNum('quiet_to', 7) * 60), 'max_day' => 3));
		$st = $fl['store'];
		foreach ($fl['send'] as $t) {
			self::notify('warning', $t);
		}
		cache::set('energyManager::dialog', json_encode($st, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
		$json = json_encode(energyManagerDialog::view($st, $_now), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
		if ($json !== false && md5($json) !== (string) cache::byKey('energyManager::dialog_pub')->getValue('')) {
			$main->checkAndUpdateCmd('dialog', $json);
			cache::set('energyManager::dialog_pub', md5($json));
		}
	}

	/**
	 * Équipements que le plugin fait consommer, pour le widget : nom, puissance, origine (soleil, batterie, edf), du plus gros au plus petit.
	 * Chaque clim a sa bulle. Les clims d'une même unité extérieure partagent une puissance : elle n'est portée que par la première
	 * (w = null pour les autres, le widget écrit « commune »), et les bulles d'un groupe restent côte à côte.
	 * Interrupteur rouge ou simulation : aucun.
	 */
	private static function flowsList(array $_state, array $_result, $_simulation) {
		if ($_simulation || (int) self::cfg('pilot_active', 1) !== 1 || !isset($_result['info']['flows']) || !is_array($_result['info']['flows'])) {
			return array();
		}
		$byId = array();
		foreach ($_state['all_equips'] as $e) {
			$byId[(int) $e['id']] = $e;
		}
		$short = function ($n) {
			return trim((string) preg_replace('/^energy\s+/iu', '', (string) $n));
		};
		$out = array();
		$sum = array();
		$best = array(); // groupe => array(puissance, id) de la clim qui porte la puissance commune (la plus chargée, puis la première)
		foreach ($_result['info']['flows'] as $f) {
			$e = isset($byId[(int) $f['id']]) ? $byId[(int) $f['id']] : null;
			if ($e === null) {
				continue;
			}
			if ($e['type'] !== 'clim') {
				$out[] = array('n' => $short($e['name']), 'w' => (float) $e['power_real'], 's' => $f['src'], '_k' => (float) $e['power_real'], '_c' => 1, '_q' => (int) $e['id'], '_ty' => $e['type']);
				continue;
			}
			$shared = (isset($e['group']) && $e['group'] === 'global' && empty($e['power_split'])); // puissance répartie : une bulle chacune
			$g = $shared ? 'global' : ('own' . (int) $e['id']);
			$sum[$g] = (isset($sum[$g]) ? $sum[$g] : 0.0) + (float) $e['power_real'];
			$tip = array();
			if (isset($e['mode_read']) && $e['mode_read'] !== null) {
				$tip[] = self::climModeLabel($e['mode_read']);
			}
			if (isset($e['setpoint']) && is_numeric($e['setpoint'])) {
				$tip[] = 'consigne ' . str_replace('.', ',', (string) round((float) $e['setpoint'], 1)) . ' °C';
			}
			if (isset($e['room_temp']) && is_numeric($e['room_temp'])) {
				$tip[] = 'pièce ' . str_replace('.', ',', (string) round((float) $e['room_temp'], 1)) . ' °C';
			}
			$p = (float) $e['power_real'];
			if (!isset($best[$g]) || $p > $best[$g][0] || ($p == $best[$g][0] && (int) $e['id'] < $best[$g][1])) {
				$best[$g] = array($p, (int) $e['id']);
			}
			$out[] = array('n' => $short($e['name']), 'w' => 0.0, 's' => $f['src'], 't' => implode(' · ', $tip), '_g' => $g, '_id' => (int) $e['id'], '_k' => 0.0, '_c' => 0, '_q' => (int) $e['id'], '_ty' => $e['type']);
		}
		foreach ($out as $i => $o) {
			if (isset($o['_g']) && $sum[$o['_g']] < 10.0) {
				unset($out[$i]); // groupe de clims éteint (moins de 10 W) : pas de bulle
			}
		}
		foreach ($out as $i => $o) {
			if (isset($o['_g'])) {
				$carrier = ($best[$o['_g']][1] === $o['_id']);
				$out[$i]['_k'] = $sum[$o['_g']];
				$out[$i]['_c'] = $carrier ? 1 : 0;
				$out[$i]['w'] = $carrier ? $sum[$o['_g']] : null;
			}
		}
		// du plus gros au plus petit ; les clims d'un même groupe restent ensemble, celle qui porte la puissance d'abord
		usort($out, function ($a, $b) {
			if ($b['_k'] != $a['_k']) {
				return ($b['_k'] <=> $a['_k']);
			}
			return ($b['_c'] <=> $a['_c']);
		});
		// parts par source de chaque bulle : le ballon est servi d'abord, puis les autres dans l'ordre d'affichage ; une unité de clims partagée compte une fois
		$units = array();
		foreach (array(true, false) as $ecsFirst) {
			foreach ($out as $o) {
				$key = isset($o['_g']) ? $o['_g'] : 'q' . $o['_q'];
				if (($o['_ty'] === 'ecs') === $ecsFirst && !isset($units[$key])) {
					$units[$key] = $o['_k'];
				}
			}
		}
		$keys = array_keys($units);
		$shares = energyManagerEngine::flowShares(array_values($units), isset($_state['pv']) ? $_state['pv'] : null, isset($_state['batt']) ? $_state['batt'] : null);
		return array_map(function ($o) use ($keys, $shares) {
			$r = array('n' => $o['n'], 'w' => ($o['w'] === null) ? null : round($o['w']), 's' => $o['s'], 'q' => $o['_q']);
			if (isset($o['t']) && $o['t'] !== '') {
				$r['t'] = $o['t'];
			}
			if ($shares !== null) {
				$k = array_search(isset($o['_g']) ? $o['_g'] : 'q' . $o['_q'], $keys, true);
				$r['x'] = array((int) round($shares[$k]['sol']), (int) round($shares[$k]['bat']), (int) round($shares[$k]['edf']));
			}
			return $r;
		}, $out);
	}

	/** Construit la liste des équipements gérés pour le moteur. */
	public static function buildEquips($_now, $_minute, $_hcEnd) {
		$list = array();
		$season = self::season();
		$climPower = array(); // index dans $list => puissance lue sur le split (W) ou null
		foreach (self::eqList(true) as $eq) {
			$type = $eq->getConfiguration('eqType', 'simple');
			if ($type === 'manager') {
				continue;
			}
			if ($type === 'clim') {
				$w = null;
				$list[] = self::climEquip($eq, $w);
				$climPower[count($list) - 1] = $w;
				continue;
			}
			// la Tesla a ses propres champs (clés distinctes de celles du ballon et des radiateurs, sinon Jeedom écrase l'un par l'autre)
			$isTesla = ($type === 'tesla');
			$powerCmd = $eq->getConfiguration($isTesla ? 'tesla_cmd_power' : 'cmd_power');
			if ($isTesla && trim((string) $powerCmd) === '') {
				$powerCmd = $eq->getConfiguration('cmd_power');
			}
			$theo = $eq->getConfiguration($isTesla ? 'tesla_power_max' : 'power_theo');
			if ($isTesla && ($theo === '' || $theo === null)) {
				$theo = $eq->getConfiguration('power_theo');
			}
			$theo = (is_numeric($theo) && (float) $theo > 0) ? (float) $theo : ($isTesla ? 7200 : 1000);
			$pr = self::readCmd($powerCmd);
			$st = self::readCmd($eq->getConfiguration('cmd_state'));
			$power = ($pr !== null && is_numeric($pr['value'])) ? (float) $pr['value'] : 0;
			$zero = self::eqNum($eq, 'zero_threshold', 20, 0);
			$isOn = null;
			if ($st !== null) {
				$sv = $st['value'];
				if (is_bool($sv)) {
					$isOn = $sv;
				} elseif (is_numeric($sv)) {
					$isOn = ((float) $sv > 0);
				} elseif (is_string($sv)) {
					$sl = mb_strtolower(trim($sv));
					if (in_array($sl, array('on', 'true'), true)) {
						$isOn = true;
					} elseif (in_array($sl, array('off', 'false'), true)) {
						$isOn = false;
					}
				}
			}
			if ($isOn === null) {
				$isOn = ($power > $zero);
			}
			$e = array(
				'id' => $eq->getId(), 'type' => $type, 'name' => $eq->getName(),
				'mode' => $eq->getConfiguration('mode', 'auto'),
				'piloted' => ((int) $eq->getConfiguration('piloted', 1) === 1),
				'is_on' => $isOn, 'power_real' => $power,
				'power_theo' => $theo,
				'priority' => (int) self::eqNum($eq, 'priority', 2, 1, 4),
			);
			if ($type === 'simple') {
				$t = self::readCmd($eq->getConfiguration('cmd_temp'));
				$w = self::readCmd($eq->getConfiguration('cmd_window'));
				$e['temp'] = ($t !== null && is_numeric($t['value'])) ? (float) $t['value'] : null;
				$e['target'] = self::eqNum($eq, 'target', 20);
				$e['boost'] = self::eqNum($eq, 'boost', 2, 0);
				$e['window_open'] = ($w !== null && (int) $w['value'] === 1);
				$e['season_heat'] = ($season === 'heat');
			} elseif ($type === 'ecs') {
				$t = self::readCmd($eq->getConfiguration('cmd_water_temp'));
				$e['water_temp'] = ($t !== null && is_numeric($t['value'])) ? (float) $t['value'] : null;
				$e['min_temp'] = self::eqNum($eq, 'min_temp', 50);
				$cv = trim((string) self::cfg('ecs_cap_' . $eq->getId(), ''));
				$e['loan_cap'] = is_numeric($cv) ? max(0.0, min(2000.0, (float) $cv)) : null; // curseur de la case du ballon (null : le plugin décide)
				$e['done_today'] = ((string) cache::byKey('energyManager::ecs_done::' . $eq->getId())->getValue('') === date('Ymd'));
				// température minimale atteinte à un moment de la journée (voir ecsThermostatWatch) : une seule chauffe par jour
				$e['hot_today'] = ((string) cache::byKey('energyManager::ecs_hot::' . $eq->getId())->getValue('') === date('Ymd'));
				// une chauffe a eu lieu aujourd'hui (vue par ecsDayMaxWatch) : coupée avant le thermostat, elle reprend au soleil ou à l'HC
				$e['ran_today'] = ((string) cache::byKey('energyManager::ecs_ran::' . $eq->getId())->getValue('') === date('Ymd'));
				$e['force_edf'] = ((string) cache::byKey('energyManager::ecs_force::' . $eq->getId())->getValue('') === date('Ymd'));
				$e['zero_threshold'] = $zero;
				// besoin restant appris sur les chauffes complètes passées (null tant qu'il n'y en a pas 3 : le moteur garde le calcul physique)
				$en = self::cacheJson('energyManager::ecs_energy::' . $eq->getId());
				$today = (isset($en['d'], $en['kwh']) && (string) $en['d'] === date('Ymd')) ? (float) $en['kwh'] : 0.0;
				$e['need_kwh'] = energyManagerEngine::ecsLearnedNeed(energyManagerEngine::ecsSamplesParse((string) self::cfg('ecs_samples_' . $eq->getId(), '')), $e['water_temp'], $today);
				$e['cut_on_zero'] = (int) $eq->getConfiguration('cut_on_zero', 1);
				// compteur d'énergie du ballon (kWh), s'il est renseigné : base des estimations d'énergie
				$ec = trim((string) $eq->getConfiguration('cmd_energy', '')) !== '' ? self::readCmd($eq->getConfiguration('cmd_energy')) : null;
				$e['energy_counter'] = ($ec !== null && is_numeric($ec['value'])) ? (float) $ec['value'] : null;
			} elseif ($type === 'tesla') {
				// le mode est décidé et mémorisé par teslasmartcharge (il bascule seul en Stand-By si débranchée ou cible atteinte)
				$m = self::readCmd($eq->getConfiguration('cmd_mode_info'));
				$tm = ($m !== null) ? (string) $m['value'] : '';
				$e['mode'] = ($tm === 'Non actif') ? 'off' : 'auto';
				$e['active'] = ($tm === 'Solaire');
				$e['tesla_mode'] = $tm;
				$e['plugged'] = self::teslaPlugged($eq);
				$e['margin'] = self::teslaMargin($eq);
				$aggr = array('small' => 500, 'medium' => 1000, 'large' => 2000);
				$ag = $eq->getConfiguration('aggressiveness', 'medium');
				$e['aggr_w'] = isset($aggr[$ag]) ? $aggr[$ag] : 1000;
				$e['plug_handled'] = ((int) cache::byKey('energyManager::tesla_plug_handled::' . $eq->getId())->getValue(0) === 1);
				if ($e['plugged'] === false) {
					// débranchée : le prochain branchement sera de nouveau pris en charge (on n'écrit que si nécessaire)
					foreach (array('energyManager::tesla_plug_handled::', 'energyManager::tesla_sim_logged::') as $ck) {
						if ((int) cache::byKey($ck . $eq->getId())->getValue(0) !== 0) {
							cache::set($ck . $eq->getId(), 0);
						}
					}
					$e['plug_handled'] = false;
				}
			}
			$list[] = $e;
		}
		// Puissance des clims : celle d'un groupe global est la puissance de l'unité extérieure commune ; elle est portée
		// par le split de plus petit id du groupe (lue sur le premier split qui la donne), 0 W sur les autres.
		// Capteur externe : sa mesure est répartie entre les clims allumées du groupe (voir energyManagerClim::distributePower).
		$items = array();
		foreach ($climPower as $i => $w) {
			$items[] = array('id' => (int) $list[$i]['id'], 'group' => $list[$i]['group'], 'is_on' => !empty($list[$i]['is_on']), 'w' => $w, 'ext' => !empty($list[$i]['power_ext']));
		}
		$dist = energyManagerClim::distributePower($items);
		foreach ($climPower as $i => $w) {
			$d = $dist[(int) $list[$i]['id']];
			$list[$i]['power_real'] = $d['w'];
			$list[$i]['power_split'] = $d['split'];
		}
		return $list;
	}

	/**
	 * Commandes du split jMQTT d'une clim, retrouvées par leur topic (et la valeur envoyée pour les modes).
	 * Recalculé à chaque appel (aucune mémoire des ids : un split reconfiguré dans jMQTT est relu au cycle suivant).
	 * @return array array('ids' => array(rôle => id), 'missing' => string[] libellés des rôles obligatoires introuvables,
	 *               'cmds' => array(rôle => objet cmd), 'error' => string (vide si l'équipement jMQTT est trouvé))
	 */
	public static function climCommands($_eq) {
		return self::climCommandsById((int) $_eq->getConfiguration('clim_eqlogic', 0));
	}

	/** Comme climCommands(), à partir de l'id de l'équipement jMQTT (utilisé aussi par la page de l'équipement). */
	public static function climCommandsById($_jid) {
		$missingAll = array();
		foreach (energyManagerClim::ROLES as $def) {
			if ($def['required']) {
				$missingAll[] = $def['label'];
			}
		}
		$none = array('ids' => array(), 'missing' => $missingAll, 'cmds' => array(), 'error' => 'équipement jMQTT non choisi ou introuvable');
		try {
			$jm = ((int) $_jid > 0) ? eqLogic::byId((int) $_jid) : null;
			if (!is_object($jm) || $jm->getEqType_name() !== 'jMQTT') {
				return $none;
			}
			$str = function ($v) { return is_scalar($v) ? trim((string) $v) : ''; };
			$list = array();
			$byId = array();
			foreach (cmd::byEqLogicId($jm->getId()) as $c) {
				if (!is_object($c)) {
					continue;
				}
				$byId[(int) $c->getId()] = $c;
				$list[] = array(
					'id' => (int) $c->getId(), 'type' => $str($c->getType()), 'subType' => $str($c->getSubType()),
					'topic' => $str($c->getConfiguration('topic', '')), 'request' => $str($c->getConfiguration('request', '')),
				);
			}
			$d = energyManagerClim::detect($list);
			$d['cmds'] = array();
			foreach ($d['ids'] as $role => $id) {
				if (isset($byId[$id])) {
					$d['cmds'][$role] = $byId[$id];
				}
			}
			$d['error'] = '';
			return $d;
		} catch (Throwable $e) {
			log::add('energyManager', 'error', 'Lecture des commandes jMQTT du split (id ' . (int) $_jid . ') : ' . $e->getMessage());
			return $none;
		}
	}

	/**
	 * Remise au vert d'une clim demandée par l'utilisateur : refusée (exception, message affiché par Jeedom) si des commandes
	 * manquent ou si l'ESP est hors ligne. Acceptée : le dernier ordre mémorisé et l'avis de réglage manuel du jour sont oubliés.
	 */
	public static function climCheckEngage($_eq) {
		$cc = self::climCommands($_eq);
		if (count($cc['missing']) > 0) {
			throw new Exception($_eq->getName() . ' : commandes du split introuvables (' . implode(', ', $cc['missing']) . ') : réactivation impossible');
		}
		if (!self::climOnline($cc)) {
			throw new Exception($_eq->getName() . ' : ESP hors ligne : réactivation impossible');
		}
		if ((int) $_eq->getConfiguration('piloted', 1) !== 1) {
			// seulement au passage rouge → vert : un split déjà vert garde son dernier ordre (remise en état du soir).
			// Mémoire gardée d'un passage automatique au rouge pas encore traitée : remise en état d'abord (hors simulation),
			// sinon le split allumé par le plugin serait vu « déjà allumé » et repasserait au rouge.
			self::climHoldRestore($_eq, (self::isSimulation()));
			cache::set('energyManager::clim_hold::' . $_eq->getId(), '');
			self::climForget($_eq->getId());
			cache::set('energyManager::clim_manual::real::' . $_eq->getId(), '');
			cache::set('energyManager::clim_manual::sim::' . $_eq->getId(), '');
		}
	}

	/** L'ESP du split est-il en ligne ? (commande « État de l'ESP » lue à « online ») */
	public static function climOnline(array $_cc) {
		$st = isset($_cc['cmds']['status']) ? self::readCmdObj($_cc['cmds']['status']) : null;
		return ($st !== null && is_scalar($st['value']) && mb_strtolower(trim((string) $st['value'])) === 'online');
	}

	/** La clim fait-elle partie du groupe global (unité extérieure commune) ? Oui par défaut. */
	public static function climIsGlobal($_eq) {
		$g = $_eq->getConfiguration('clim_global', '');
		return ($g === '' || $g === null) ? true : ((int) $g === 1);
	}

	/**
	 * Équipement clim pour le moteur (champs attendus par energyManagerClim::decide, plus is_on, power_real, power_theo, mode, unit_temp).
	 * Ne lève jamais d'exception : en cas de problème, le split est marqué hors ligne avec ses commandes manquantes.
	 * @param float|null $_power puissance lue sur le split (W), null si absente ; répartie par groupe dans buildEquips()
	 */
	private static function climEquip($_eq, &$_power) {
		$_power = null;
		$num = function ($k, $d) use ($_eq) {
			$v = $_eq->getConfiguration($k, '');
			return is_numeric($v) ? (float) $v : (float) $d;
		};
		$global = self::climIsGlobal($_eq);
		$prio = (int) $_eq->getConfiguration('clim_priority', 1);
		$e = array(
			'id' => $_eq->getId(), 'type' => 'clim', 'name' => $_eq->getName(),
			'mode' => 'auto',
			'piloted' => ((int) $_eq->getConfiguration('piloted', 1) === 1),
			'priority' => ($prio >= 1 && $prio <= 4) ? $prio : 1,
			'group' => $global ? 'global' : 'eq' . $_eq->getId(),
			'online' => false, 'cmds_ok' => false, 'missing' => array(), 'cmd_ids' => array(),
			'mode_read' => null, 'setpoint' => null, 'room_temp' => null, 'unit_temp' => null,
			'comfort' => max(0.0, min(10.0, $num('clim_comfort', 5))),
			'max_heat' => $num('clim_max_heat', 26),
			'min_cool' => $num('clim_min_cool', 20),
			'midseason' => ($_eq->getConfiguration('clim_midseason', 'heat') === 'cool') ? 'cool' : 'heat',
			'is_on' => false, 'power_real' => 0.0, 'power_theo' => 0, 'power_ext' => false, 'power_split' => false,
		);
		try {
			$cc = self::climCommands($_eq);
			$e['missing'] = $cc['missing'];
			$e['cmds_ok'] = (count($cc['missing']) === 0);
			$e['cmd_ids'] = $cc['ids'];
			$read = function ($role) use ($cc) {
				return isset($cc['cmds'][$role]) ? self::readCmdObj($cc['cmds'][$role]) : null;
			};
			$fnum = function ($r) {
				return ($r !== null && is_numeric($r['value'])) ? (float) $r['value'] : null;
			};
			$e['online'] = self::climOnline($cc);
			$m = $read('mode_info');
			$mv = ($m !== null && is_scalar($m['value'])) ? mb_strtolower(trim((string) $m['value'])) : '';
			$e['mode_read'] = ($mv === '') ? null : $mv;
			$e['is_on'] = ($e['mode_read'] !== null && $e['mode_read'] !== 'off');
			$e['setpoint'] = $fnum($read('setpoint_info'));
			// sonde de la pièce : inconnue si absente ou plus vieille que 30 min
			$rt = $read('room_temp');
			$e['room_temp'] = ($rt !== null && $rt['age'] <= 1800) ? $fnum($rt) : null;
			$e['unit_temp'] = $fnum($read('unit_temp'));
			$_power = $fnum($read('power'));
			// capteur de puissance externe (Shelly EM...) : plus fiable que la puissance remontée par l'ESP ; répartie ensuite entre
			// les clims allumées du groupe (voir energyManagerClim::distributePower)
			$extCmd = trim((string) $_eq->getConfiguration('clim_power_cmd', ''));
			if ($extCmd !== '') {
				$xr = self::readCmd($extCmd);
				if ($xr !== null && is_numeric($xr['value'])) {
					$_power = (float) $xr['value'];
					$e['power_ext'] = true;
				}
			}
		} catch (Throwable $ex) {
			log::add('energyManager', 'error', 'Lecture de la clim ' . $_eq->getName() . ' : ' . $ex->getMessage());
			$e['online'] = false;
			$e['cmds_ok'] = false;
			if (count($e['missing']) === 0) {
				$e['missing'] = array('lecture impossible');
			}
		}
		return $e;
	}

	/**
	 * Modes lus des splits de chaque groupe de clims, voyant rouge compris (un split réglé à la main dans le mode opposé
	 * empêche d'allumer les autres splits d'un groupe global).
	 * @return array groupe => string[] modes lus
	 */
	public static function climGroupModes(array $_allEquips) {
		$out = array();
		foreach ($_allEquips as $e) {
			if (!isset($e['type']) || $e['type'] !== 'clim') {
				continue;
			}
			$g = (string) $e['group'];
			if (!isset($out[$g])) {
				$out[$g] = array();
			}
			if (isset($e['mode_read']) && $e['mode_read'] !== null) {
				$out[$g][] = (string) $e['mode_read'];
			}
		}
		return $out;
	}

	/**
	 * Surveillance des clims après les ordres du cycle : commandes manquantes, ESP hors ligne, réglage manuel.
	 * Le voyant passe au rouge SANS aucun ordre (jamais releaseEquipment ici) ; le moteur oublie le split au cycle suivant.
	 */
	private static function climWatch(array $_state, array $_result, $_now, $_simulation) {
		$manual = array();
		$events = isset($_result['info']['clim_events']) && is_array($_result['info']['clim_events']) ? $_result['info']['clim_events'] : array();
		foreach ($events as $ev) {
			if (isset($ev['type'], $ev['id']) && $ev['type'] === 'manual') {
				$manual[(int) $ev['id']] = isset($ev['reason']) ? (string) $ev['reason'] : 'réglage manuel';
			}
		}
		foreach ($_state['all_equips'] as $e) {
			if ($e['type'] !== 'clim') {
				continue;
			}
			$eq = eqLogic::byId($e['id']);
			if (!is_object($eq)) {
				continue;
			}
			if (!self::climMissingWatch($eq, $e, $_now) || !self::climOnlineWatch($eq, $e, $_now, $_simulation)) {
				continue;
			}
			if (!$e['piloted']) {
				// split rouge de nouveau joignable (commandes retrouvées, ou nouvel essai après un échec) : remise en état
				// d'une mémoire gardée lors d'un passage automatique au rouge
				if (self::climHoldRestore($eq, $_simulation)) {
					self::notify('info', $eq->getName() . ' : split de nouveau joignable ; remise à sa consigne d\'origine et éteinte. Réactivez le voyant pour la piloter.');
				}
				continue;
			}
			$why = isset($manual[(int) $e['id']]) ? $manual[(int) $e['id']] : null;
			// juste après notre propre ordre (Off, remise en état), l'écho de l'ESP peut manquer : pas de « déjà allumée »
			$lastT = (int) cache::byKey('energyManager::clim_last_t::' . $e['id'])->getValue(0);
			if ($why !== null && $lastT > 0 && $_now - $lastT < energyManagerClim::ECHO_DELAY) {
				$why = null;
			}
			if ($why === null && !$_simulation && self::climTouchedWatch($e, $_now)) {
				$why = 'mode ou consigne différents du dernier ordre depuis plus de 2 min';
			}
			if ($why !== null) {
				self::climManual($eq, $why, $_now, $_simulation);
			}
		}
	}

	/**
	 * Voyant de la clim mis au rouge par le plugin, sans aucun ordre. Le dernier ordre mémorisé est oublié :
	 * sinon, au retour au vert, l'écart avec ce vieil ordre ferait aussitôt repasser le voyant au rouge.
	 * @param bool $_hold passage automatique pour ESP hors ligne ou commandes manquantes : la mémoire du split (consigne
	 *                    d'origine...) et son dernier ordre sont gardés dans clim_hold avant que le moteur ne l'oublie, pour
	 *                    le remettre en état au retour ; réglage manuel : rien n'est gardé
	 */
	private static function climRed($_eq, $_hold = false) {
		if ($_hold) {
			self::climHoldSave($_eq->getId());
		} else {
			cache::set('energyManager::clim_hold::' . $_eq->getId(), '');
		}
		$_eq->setConfiguration('piloted', 0);
		$_eq->save(true);
		$_eq->checkAndUpdateCmd('piloted_info', 0);
		self::climForget($_eq->getId());
	}

	/**
	 * Garde la mémoire d'un split allumé par le plugin (origine, mode) et son dernier ordre réellement exécuté
	 * (clim_sent) dans energyManager::clim_hold::<id>. Rien à garder : la clé est vidée.
	 */
	private static function climHoldSave($_id) {
		$k = 'energyManager::clim_hold::' . $_id;
		$mem = self::cacheJson('energyManager::mem');
		$ms = (isset($mem['clim']['splits'][$_id]) && is_array($mem['clim']['splits'][$_id])) ? $mem['clim']['splits'][$_id] : null;
		if ($ms === null || empty($ms['on_by_us'])) {
			cache::set($k, '');
			return;
		}
		$hold = array(
			'ms' => array(
				'origin' => isset($ms['origin']) ? $ms['origin'] : null,
				'mode' => isset($ms['mode']) ? $ms['mode'] : null,
				'on_by_us' => 1,
			),
			'sent' => self::cacheJson('energyManager::clim_sent::' . $_id),
		);
		cache::set($k, json_encode($hold));
	}

	/**
	 * Remise en état d'un split gardé dans clim_hold (voyant rouge, ESP en ligne, commandes présentes) :
	 * si le plugin l'avait allumé avec un ordre réellement exécuté et hors simulation, consigne d'origine puis Off.
	 * La clé est vidée après une remise en état réussie, ou quand il n'y a rien à remettre en état (en simulation :
	 * journal seulement). Après un échec elle est gardée (nouvel essai au cycle suivant). Ne lève jamais d'exception.
	 * @return bool true si la consigne d'origine et l'Off ont été envoyés
	 */
	private static function climHoldRestore($_eq, $_simulation) {
		$k = 'energyManager::clim_hold::' . $_eq->getId();
		try {
			$hold = self::cacheJson($k);
			if (count($hold) === 0) {
				return false;
			}
			$ms = (isset($hold['ms']) && is_array($hold['ms'])) ? $hold['ms'] : array();
			$sent = (isset($hold['sent']) && is_array($hold['sent'])) ? $hold['sent'] : array();
			if (empty($ms['on_by_us']) || !isset($sent['t'])) {
				cache::set($k, ''); // pas allumé par le plugin, ou jamais réellement commandé : rien à remettre en état
				return false;
			}
			if ($_simulation) {
				log::add('energyManager', 'info', '[SIMULATION] ' . $_eq->getName() . ' : de nouveau joignable : consigne d\'origine puis Off (non envoyé).');
				cache::set($k, '');
				return false;
			}
			if (self::restoreClim((int) $_eq->getId(), $ms, 'de nouveau joignable : consigne d\'origine puis Off', $sent)) {
				cache::set($k, '');
				return true;
			}
		} catch (Throwable $e) {
			log::add('energyManager', 'error', 'Remise en état de ' . $_eq->getName() . ' : ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
		}
		return false;
	}

	/** Oublie le dernier ordre envoyé au split et la minuterie d'écart. */
	public static function climForget($_id) {
		cache::set('energyManager::clim_sent::' . $_id, '');
		cache::set('energyManager::clim_watch::' . $_id, '');
	}

	/**
	 * Commandes manquantes : un split vert passe au rouge, alerte avec la liste (une fois par changement de la liste).
	 * @return bool true si toutes les commandes obligatoires sont trouvées
	 */
	private static function climMissingWatch($_eq, array $_e, $_now) {
		$k = 'energyManager::clim_missing::' . $_e['id'];
		if (!empty($_e['cmds_ok'])) {
			if ((string) cache::byKey($k)->getValue('') !== '') {
				cache::set($k, '');
			}
			return true;
		}
		if (!$_e['piloted']) {
			return false;
		}
		$list = implode(', ', is_array($_e['missing']) ? $_e['missing'] : array());
		self::climRed($_eq, true);
		if ((string) cache::byKey($k)->getValue('') !== $list) {
			cache::set($k, $list);
			self::notify('critical', $_eq->getName() . ' : commandes du split introuvables (' . $list . ') : voyant mis au rouge, la clim n\'est plus pilotée.');
		}
		return false;
	}

	/**
	 * ESP hors ligne : un split vert passe au rouge (même en simulation : aucun ordre en jeu), alerte au passage hors ligne ;
	 * au retour en ligne, un avis (une fois) : le voyant reste rouge, c'est l'utilisateur qui le remet au vert.
	 * Au retour en ligne, un split que le plugin avait allumé (mémoire gardée dans clim_hold) est d'abord remis à sa
	 * consigne d'origine puis éteint (hors simulation) : il ne reste pas en confort toute la nuit.
	 * @return bool true si l'ESP est en ligne
	 */
	private static function climOnlineWatch($_eq, array $_e, $_now, $_simulation = false) {
		$k = 'energyManager::clim_offline::' . $_e['id'];
		$was = ((int) cache::byKey($k)->getValue(0) === 1);
		if (!empty($_e['online'])) {
			if ($was) {
				cache::set($k, 0);
				if (self::climHoldRestore($_eq, $_simulation)) {
					self::notify('info', $_eq->getName() . ' : ESP de nouveau en ligne ; remise à sa consigne d\'origine et éteinte. Réactivez le voyant pour la piloter.');
				} else {
					self::notify('info', $_eq->getName() . ' : ESP de nouveau en ligne : vérifiez la clim : elle peut être restée allumée ; réactivez le voyant');
				}
			}
			return true;
		}
		if ($_e['piloted']) {
			self::climRed($_eq, true);
			cache::set($k, 1);
			self::sendAlert('clim_offline_' . $_e['id'], 'critical', $_eq->getName() . ' : ESP hors ligne : voyant mis au rouge, aucun ordre envoyé.', $_now);
		}
		return false;
	}

	/**
	 * Réglage manuel détecté par écart entre lu et dernier ordre réellement exécuté (jamais en simulation : rien n'est envoyé).
	 * Le dernier ordre est oublié quand le plugin a envoyé Off et que le split est lu à l'arrêt.
	 * @return bool true si le split a été réglé à la main
	 */
	private static function climTouchedWatch(array $_e, $_now) {
		$sk = 'energyManager::clim_sent::' . $_e['id'];
		$wk = 'energyManager::clim_watch::' . $_e['id'];
		$sent = self::cacheJson($sk);
		if (!isset($sent['t'])) {
			return false;
		}
		if (isset($sent['mode']) && $sent['mode'] === 'off' && $_e['mode_read'] === 'off') {
			self::climForget($_e['id']);
			return false;
		}
		$old = self::cacheJson($wk);
		$w = energyManagerClim::touched($sent, $_e['mode_read'], $_e['setpoint'], $old, $_now, energyManagerClim::ECHO_DELAY);
		if ((isset($old['since']) ? (int) $old['since'] : 0) !== $w['watch']['since']) {
			cache::set($wk, json_encode($w['watch']));
		}
		return $w['touched'];
	}

	/**
	 * Clim réglée à la main : hors simulation, voyant au rouge sans ordre ; journal et notification une fois par jour et par split.
	 * En simulation, seulement journalisé une fois par jour (ni notification, ni changement du voyant).
	 */
	private static function climManual($_eq, $_why, $_now, $_simulation) {
		if (!$_simulation) {
			self::climRed($_eq);
		}
		// clé du jour distincte en simulation et en réel : un avis simulé n'empêche pas l'avis réel du même jour
		$k = 'energyManager::clim_manual::' . ($_simulation ? 'sim' : 'real') . '::' . $_eq->getId();
		if ((string) cache::byKey($k)->getValue('') === date('Ymd', $_now)) {
			return;
		}
		cache::set($k, date('Ymd', $_now));
		$msg = $_simulation
			? '[SIMULATION] ' . $_eq->getName() . ' réglée à la main (' . $_why . ') : elle serait mise au rouge (plus pilotée)'
			: $_eq->getName() . ' réglée à la main (' . $_why . ') : elle n\'est plus pilotée';
		log::add('energyManager', 'info', $msg);
		if (!$_simulation) {
			self::notify('info', $msg); // en simulation : journal seulement (ni message Jeedom ni Discord)
		}
	}

	/**
	 * Commande info liée à la Tesla : champ facultatif de l'équipement, sinon détection automatique via la commande set_mode
	 * (équipement teslasmartcharge) : commande « $_tscLogical » de teslasmartcharge ou « $_teslaLogical » de l'équipement Tesla.
	 */
	private static function teslaInfoCmd($_eq, $_cfgKey, $_tscLogical, $_teslaLogical = '') {
		$cmd = self::resolveCmd($_eq->getConfiguration($_cfgKey));
		if ($cmd !== null) {
			return $cmd;
		}
		$mode = self::resolveCmd($_eq->getConfiguration('cmd_set_mode'));
		$tsc = ($mode !== null) ? $mode->getEqLogic() : null;
		if (!is_object($tsc)) {
			return null;
		}
		if ($_tscLogical !== '') {
			$c = $tsc->getCmd(null, $_tscLogical);
			if (is_object($c)) {
				return $c;
			}
		}
		if ($_teslaLogical !== '') {
			$teslaEq = eqLogic::byId($tsc->getConfiguration('tesla_eqlogic_id'));
			if (is_object($teslaEq)) {
				$c = $teslaEq->getCmd(null, $_teslaLogical);
				if (is_object($c)) {
					return $c;
				}
			}
		}
		return null;
	}

	/**
	 * La voiture est-elle branchée ? Lit « charge_port_latch » du plugin Tesla.
	 * @return bool|null null si impossible à déterminer
	 */
	public static function teslaPlugged($_eq) {
		$cmd = self::teslaInfoCmd($_eq, 'cmd_plugged', '', 'charge_port_latch');
		if (!is_object($cmd)) {
			return null;
		}
		$r = self::readCmdObj($cmd); // commande en panne : état inconnu, sans arrêter le cycle
		$v = ($r !== null && is_scalar($r['value'])) ? mb_strtolower(trim((string) $r['value'])) : '';
		if ($v === '') {
			return null;
		}
		return in_array($v, array('engagé', 'engage', 'engaged', 'connected', 'plugged', '1', 'true'), true);
	}

	/** Marge de teslasmartcharge (W, -300 à +300) : négative = soutirage EDF toléré. 0 si inconnue. */
	public static function teslaMargin($_eq) {
		$r = self::readCmdObj(self::teslaInfoCmd($_eq, 'cmd_margin', 'marge_actuelle'));
		return ($r !== null && is_numeric($r['value'])) ? (float) $r['value'] : 0.0;
	}

	/** Saison de chauffe/refroidissement selon les 2 sondes extérieures (moyenne 24 h). */
	public static function season() {
		$c = self::cacheJson('energyManager::season');
		if (is_array($c) && isset($c['t']) && (time() - $c['t']) < 600) {
			return $c['v'];
		}
		$vals = array();
		foreach (array('cmd_temp_ext_front', 'cmd_temp_ext_back') as $k) {
			$cmd = self::resolveCmd(self::cfg($k));
			// commande info seulement : une commande action choisie par erreur serait exécutée à chaque lecture
			if ($cmd === null || $cmd->getType() !== 'info') {
				continue;
			}
			$avg = null;
			try {
				$stat = history::getStatistique($cmd->getId(), date('Y-m-d H:i:s', time() - 86400), date('Y-m-d H:i:s'));
				if (isset($stat['avg']) && is_numeric($stat['avg']) && $stat['avg'] !== '') {
					$avg = (float) $stat['avg'];
				}
			} catch (Throwable $e) {
			}
			if ($avg === null) {
				$r = self::readCmdObj($cmd); // sonde en panne : ignorée, sans arrêter le cycle
				$avg = ($r !== null && is_numeric($r['value'])) ? (float) $r['value'] : null;
			}
			if ($avg !== null) {
				$vals[] = $avg;
			}
		}
		$v = 'off';
		if (count($vals) > 0) {
			$m = array_sum($vals) / count($vals);
			if ($m < self::cfgNum('season_heat_below', 15)) {
				$v = 'heat';
			} elseif ($m > self::cfgNum('season_cool_above', 24)) {
				$v = 'cool';
			}
		}
		cache::set('energyManager::season', json_encode(array('t' => time(), 'v' => $v)));
		return $v;
	}

	/** Raison de l'absence de prévision (aujourd'hui, demain) : écrite dans le texte du plan pour être lue sans ouvrir le journal. */
	private static function solcastWhy($_today, $_tomorrow) {
		cache::set('energyManager::solcast_why', json_encode(array($_today, $_tomorrow), JSON_UNESCAPED_UNICODE));
	}

	/** Prévision ignorée : une trace par heure et par raison dans le journal, puis la réponse « inconnu ». */
	private static function solcastNone(array $_none, $_why) {
		// une trace par heure et par raison : la prévision est lue à chaque cycle
		self::solcastWhy($_why, $_why);
		$k = date('YmdH') . '|' . $_why;
		if ((string) cache::byKey('energyManager::solcast_none')->getValue('') !== $k) {
			cache::set('energyManager::solcast_none', $k);
			log::add('energyManager', 'info', 'Solcast : prévision non utilisée : ' . $_why . '.');
		}
		return $_none;
	}

	/**
	 * Prévision solaire : équipement Solcast (commandes retrouvées par leur nom, valeurs en Wh),
	 * sinon la commande générique cmd_forecast_kwh (kWh restants, sans détail horaire).
	 * Solcast en erreur ou prévision récupérée un autre jour qu'aujourd'hui : ignorée (le ballon suit alors le soleil du moment).
	 * @return array kwh (restant aujourd'hui), low_kwh (pessimiste), hourly (heure 0-23 => kWh ou null) ; null si inconnu
	 */
	public static function readSolcast() {
		$none = array('kwh' => null, 'low_kwh' => null, 'hourly' => null, 'tomorrow' => null);
		$id = (int) self::cfg('solcast_eqlogic', 0);
		if ($id <= 0) {
			$fc = self::readCmd(self::cfg('cmd_forecast_kwh'));
			$none['kwh'] = ($fc !== null && is_numeric($fc['value'])) ? (float) $fc['value'] : null;
			self::solcastWhy('aucun équipement Solcast choisi dans la configuration (section Prévisions)', 'aucun équipement Solcast choisi dans la configuration (section Prévisions)');
			if ((string) cache::byKey('energyManager::solcast_none')->getValue('') !== date('YmdH') . '|noid') {
				cache::set('energyManager::solcast_none', date('YmdH') . '|noid');
				log::add('energyManager', 'info', 'Solcast : aucun équipement choisi dans la configuration (valeur lue : « ' . (string) self::cfg('solcast_eqlogic', '') . ' »), prévision non utilisée.');
			}
			return $none;
		}
		$eq = eqLogic::byId($id);
		if (!is_object($eq) || !$eq->getIsEnable()) {
			return self::solcastNone($none, 'équipement Solcast ' . $id . ' absent ou désactivé');
		}
		$kwh = null;
		$low = null;
		$age = null;
		$fetchError = false;
		$hourly = array_fill(0, 24, null);
		$t1 = array('kwh' => null, 'low_kwh' => null, 'hourly' => array_fill(0, 24, null));
		foreach ($eq->getCmd('info') as $cmd) {
			$name = mb_strtolower(trim(preg_replace('/\s+/u', ' ', (string) $cmd->getName())), 'UTF-8');
			$isJ0 = ($name === 'prévision j+0');
			$isLow = ($name === 'prévision j+0 avec plus de nuages');
			$isErr = ($name === 'erreur de récupération des données');
			$hour = preg_match('/^jour 0 entre (\d{1,2}) ?h et \d{1,2} ?h$/u', $name, $m) ? (int) $m[1] : null;
			// lendemain (v0.17) : mêmes noms avec J+1 / Jour 1
			$isJ1 = ($name === 'prévision j+1');
			$isLow1 = ($name === 'prévision j+1 avec plus de nuages');
			$hour1 = preg_match('/^jour 1 entre (\d{1,2}) ?h et \d{1,2} ?h$/u', $name, $m1) ? (int) $m1[1] : null;
			if ($isJ1 || $isLow1 || $hour1 !== null) {
				try {
					$v1 = $cmd->execCmd();
				} catch (Throwable $e) {
					continue;
				}
				if ($isJ1) {
					$t1['kwh'] = is_numeric($v1) ? (float) $v1 / 1000 : null;
				} elseif ($isLow1) {
					$t1['low_kwh'] = is_numeric($v1) ? (float) $v1 / 1000 : null;
				} elseif ($hour1 >= 0 && $hour1 < 24) {
					$t1['hourly'][$hour1] = is_numeric($v1) ? (float) $v1 / 1000 : null;
				}
				continue;
			}
			if (!$isJ0 && !$isLow && !$isErr && $hour === null) {
				continue;
			}
			try {
				$v = $cmd->execCmd();
			} catch (Throwable $e) {
				continue;
			}
			if ($isErr) {
				// la dernière récupération a échoué : la prévision précédente reste valable (sa date de collecte la borne)
				$fetchError = ((int) $v === 1);
			} elseif ($isJ0) {
				$kwh = is_numeric($v) ? (float) $v / 1000 : null;
				$date = $cmd->getCollectDate();
				$age = ($date === '' || $date === null) ? null : strtotime($date);
			} elseif ($isLow) {
				$low = is_numeric($v) ? (float) $v / 1000 : null;
			} elseif ($hour >= 0 && $hour < 24) {
				$hourly[$hour] = is_numeric($v) ? (float) $v / 1000 : null;
			}
		}
		$seen = 'J+0 ' . (($kwh === null) ? '?' : round($kwh, 1) . ' kWh') . ', heures J0 ' . count(array_filter($hourly, 'is_numeric')) . '/24, J+1 '
			. (($t1['kwh'] === null) ? '?' : round($t1['kwh'], 1) . ' kWh') . ', heures J1 ' . count(array_filter($t1['hourly'], 'is_numeric')) . '/24'
			. ($fetchError ? ', erreur de récupération signalée' : '');
		$shift = energyManagerEngine::solcastShift($age, time());
		if ($shift === null) {
			return self::solcastNone($none, 'prévision récupérée le ' . date('d/m H:i', (int) $age) . ' (plus de 1 jour) ; ' . $seen);
		}
		if ($shift === 1) {
			// récupérée hier (Solcast n'a pas été rafraîchi depuis minuit) : son J+1 est la prévision d'aujourd'hui, demain est inconnu
			$kwh = $t1['kwh'];
			$low = $t1['low_kwh'];
			$hourly = $t1['hourly'];
			$t1 = array('kwh' => null, 'low_kwh' => null, 'hourly' => array_fill(0, 24, null));
		}
		if ($kwh === null) {
			return self::solcastNone($none, 'total « Prévision J+' . $shift . ' » illisible (récupérée le ' . (($age === null) ? '?' : date('d/m H:i', (int) $age)) . ') ; ' . $seen);
		}
		if (count(array_filter($hourly, 'is_numeric')) === 0) {
			// commandes horaires introuvables (renommées ?) : pas de plan horaire plutôt qu'un soleil compté à zéro (EDF tous les jours)
			if ((string) cache::byKey('energyManager::solcast_warn')->getValue('') !== date('Ymd')) {
				cache::set('energyManager::solcast_warn', date('Ymd'));
				$names = array();
				foreach ($eq->getCmd('info') as $c) {
					$names[] = (string) $c->getName();
				}
				log::add('energyManager', 'warning', 'Solcast : aucune commande « Jour ' . $shift . ' entre XXh et YYh » lisible (récupérée le ' . (($age === null) ? '?' : date('d/m H:i', (int) $age))
					. '), prévision horaire ignorée. Commandes info de l\'équipement : ' . implode(' | ', array_slice($names, 0, 60)) . '.');
			}
			$hourly = null;
		}
		$whyToday = ($hourly === null) ? 'aucune commande « Jour ' . $shift . ' entre XXh et YYh » lisible dans l\'équipement Solcast' : null;
		// lendemain : horaire de Solcast, sinon le total J+1 réparti selon la forme horaire du jour ; rien de lisible : null
		$tomorrow = null;
		if (count(array_filter($t1['hourly'], 'is_numeric')) > 0) {
			$tomorrow = array('kwh' => $t1['kwh'], 'low_kwh' => $t1['low_kwh'], 'hourly' => $t1['hourly']);
		} elseif (is_numeric($t1['kwh']) && is_array($hourly) && array_sum(array_filter($hourly, 'is_numeric')) > 0) {
			$tot = array_sum(array_filter($hourly, 'is_numeric'));
			$spread = array();
			foreach ($hourly as $v) {
				$spread[] = is_numeric($v) ? (float) $v / $tot * (float) $t1['kwh'] : 0.0;
			}
			$tomorrow = array('kwh' => $t1['kwh'], 'low_kwh' => $t1['low_kwh'], 'hourly' => $spread);
		}
		$whyTomorrow = ($tomorrow !== null) ? null : (($shift === 1)
			? 'Solcast n\'a pas encore été rafraîchi depuis minuit (demain sera connu à son prochain rafraîchissement)'
			: 'ni « Prévision J+1 » ni « Jour 1 entre XXh et YYh » lisibles dans l\'équipement Solcast');
		self::solcastWhy($whyToday, $whyTomorrow);
		if ((string) cache::byKey('energyManager::solcast_ok')->getValue('') !== date('YmdH')) {
			cache::set('energyManager::solcast_ok', date('YmdH')); // une ligne par heure : le journal dit toujours où en est la prévision
			log::add('energyManager', 'info', 'Solcast : prévision utilisée (' . $seen . ($shift === 1 ? ' ; récupérée hier, J+1 pris comme aujourd\'hui' : '') . ').');
		}
		return array('kwh' => $kwh, 'low_kwh' => $low, 'hourly' => $hourly, 'tomorrow' => $tomorrow);
	}

	/* ***************************** Ballon ECS ********************************** */

	/**
	 * Thermostat interne atteint : l'équipement était allumé et sa consommation est retombée à zéro.
	 * Le ballon est alors "terminé" pour la journée (et coupé si l'option est active).
	 */
	private static function ecsThermostatWatch(array $_equips, $_now, $_simulation, array &$_result) {
		foreach ($_equips as $e) {
			if ($e['type'] !== 'ecs') {
				continue;
			}
			$key = 'energyManager::ecs_on_since::' . $e['id'];
			$eq = eqLogic::byId($e['id']);
			if (!is_object($eq)) {
				continue;
			}
			// température minimale atteinte à un moment de la journée : le ballon ne sera plus chauffé aujourd'hui (une seule chauffe par jour)
			$hotKey = 'energyManager::ecs_hot::' . $e['id'];
			// (à partir de 6 h, ou pendant une chauffe : à minuit l'eau peut encore être chaude de la veille, sans que la journée soit « faite »)
			$dayStarted = ((int) date('G', $_now) >= 6) || ($e['is_on'] && $e['power_real'] > $e['zero_threshold']);
			if ($dayStarted && isset($e['water_temp']) && is_numeric($e['water_temp']) && (float) $e['water_temp'] >= (float) $e['min_temp']
				&& (string) cache::byKey($hotKey)->getValue('') !== date('Ymd')) {
				cache::set($hotKey, date('Ymd'));
				log::add('energyManager', 'info', 'Ballon « ' . $e['name'] . ' » : ' . $e['water_temp'] . ' °C atteints (minimum ' . $e['min_temp'] . ' °C), pas d\'autre chauffe aujourd\'hui : on attend son thermostat.');
			}
			$hotToday = ((string) cache::byKey($hotKey)->getValue('') === date('Ymd'));
			$idleKey = 'energyManager::ecs_idle::' . $e['id'];
			if ($e['is_on'] && $e['power_real'] > $e['zero_threshold']) {
				cache::set($idleKey, 0);
				if (cache::byKey($key)->getValue(0) == 0) {
					cache::set($key, $_now);
				}
				continue;
			}
			$since = (int) cache::byKey($key)->getValue(0);
			if ($e['is_on'] && $since > 0 && ($_now - $since) >= (int) self::eqNum($eq, 'zero_delay', 120, 0)) {
				// la résistance a tourné puis ne consomme plus : le thermostat a coupé
				cache::set('energyManager::ecs_done::' . $e['id'], date('Ymd'));
				$en = self::cacheJson('energyManager::ecs_energy::' . $e['id']);
				if (isset($en['d'], $en['kwh']) && (string) $en['d'] === date('Ymd', $_now) && (float) $en['kwh'] > 0) {
					self::ecsEvent('ecs_stop_' . $e['id'], energyManagerDialog::ecsStopText($e['name'], $_now, isset($e['water_temp']) ? $e['water_temp'] : null, $en), $_now);
				}
				self::ecsRecordSample($e, $_now);
				cache::set($key, 0);
				if ($eq->getConfiguration('cut_on_zero', 1)) {
					$_result['actions'][] = array('type' => 'equip', 'id' => $e['id'], 'cmd' => 'off',
						'reason' => 'ballon : thermostat atteint (consommation à zéro), passage inactif pour la journée');
				}
			} elseif ($e['is_on'] && $hotToday && $since === 0) {
				// température atteinte et résistance allumée mais déjà coupée par son thermostat : plus rien à attendre
				$idle = (int) cache::byKey($idleKey)->getValue(0);
				if ($idle === 0) {
					cache::set($idleKey, $_now);
				} elseif (($_now - $idle) >= (int) self::eqNum($eq, 'zero_delay', 120, 0)) {
					cache::set('energyManager::ecs_done::' . $e['id'], date('Ymd'));
					cache::set($idleKey, 0);
					if ($eq->getConfiguration('cut_on_zero', 1)) {
						$_result['actions'][] = array('type' => 'equip', 'id' => $e['id'], 'cmd' => 'off',
							'reason' => 'ballon : température atteinte et thermostat coupé, passage inactif pour la journée');
					}
				}
			} elseif (!$e['is_on']) {
				cache::set($key, 0);
				cache::set($idleKey, 0);
			}
		}
	}

	/**
	 * Maximum du jour de l'eau de chaque ballon (voir energyManagerEngine::ecsDayMax), publié dans sa commande
	 * « Eau : maximum du jour » quand il change : le widget en tire son voyant vert / rouge.
	 */
	private static function ecsDayMaxWatch(array $_equips, $_now) {
		foreach ($_equips as $e) {
			if ($e['type'] !== 'ecs') {
				continue;
			}
			$key = 'energyManager::ecs_tmax::' . $e['id'];
			// thermostat atteint aujourd'hui (voir ecsThermostatWatch) : voyant de la case du ballon, remis à 0 chaque nouveau jour
			$eqd = eqLogic::byId($e['id']);
			if (is_object($eqd)) {
				$eqd->checkAndUpdateCmd('thermostat_done', ((string) cache::byKey('energyManager::ecs_done::' . $e['id'])->getValue('') === date('Ymd', $_now)) ? 1 : 0);
			}
			$prev = (string) cache::byKey($key)->getValue('');
			$heating = !empty($e['is_on']) && (float) $e['power_real'] > (float) $e['zero_threshold'];
			// une chauffe a eu lieu aujourd'hui : coupée avant le thermostat, elle pourra reprendre (voir energyManagerEngine::wants)
			$ranKey = 'energyManager::ecs_ran::' . $e['id'];
			if ($heating && (string) cache::byKey($ranKey)->getValue('') !== date('Ymd', $_now)) {
				cache::set($ranKey, date('Ymd', $_now));
			}
			$next = energyManagerEngine::ecsDayMax($prev, $_now, isset($e['water_temp']) ? $e['water_temp'] : null, $heating);
			if ($next === $prev) {
				continue;
			}
			cache::set($key, $next);
			$eq = eqLogic::byId($e['id']);
			if (is_object($eq)) {
				$v = energyManagerEngine::ecsDayMaxValue($next, $_now);
				$eq->checkAndUpdateCmd('water_max', ($v === null) ? '' : $v);
			}
		}
	}

	/** Cumule l'énergie fournie aujourd'hui à chaque ballon (voir energyManagerEngine::ecsEnergyStep). */
	private static function ecsEnergyWatch(array $_equips, $_now, $_pv = null, $_batt = null) {
		foreach ($_equips as $e) {
			if ($e['type'] !== 'ecs') {
				continue;
			}
			$k = 'energyManager::ecs_energy::' . $e['id'];
			$prev = self::cacheJson($k);
			$split = energyManagerEngine::ecsSplit($e['power_real'], $_pv, $_batt);
			// barre en direct de la case du ballon : puissance et parts par source (W) ; répartition inconnue = parts à 0
			$live = energyManagerEngine::ecsLive($e['power_real'], $_pv, $_batt);
			$eqL = eqLogic::byId($e['id']);
			if (is_object($eqL)) {
				$pw = (is_numeric($e['power_real']) && (float) $e['power_real'] > 0) ? (float) $e['power_real'] : 0.0;
				$eqL->checkAndUpdateCmd('ecs_live', json_encode(array('c' => (int) round($pw), 's' => (int) round($live ? $live['sol'] : 0), 'b' => (int) round($live ? $live['bat'] : 0), 'e' => (int) round($live ? $live['edf'] : 0))));
			}
			$st = energyManagerEngine::ecsEnergyStep($prev, $_now, date('Ymd', $_now), $e['power_real'], $e['zero_threshold'], $e['water_temp'], isset($e['energy_counter']) ? $e['energy_counter'] : null, $split);
			cache::set($k, json_encode($st));
			// début de chauffe vu pour la première fois : message (pas au passage de minuit pendant une chauffe déjà commencée)
			if ($st['ts'] !== null && empty($prev['ts'])) {
				self::ecsEvent('ecs_start_' . $e['id'], energyManagerDialog::ecsStartText($e['name'], $st['ts'], $e['water_temp'], $e['power_real'], $split), $_now);
			}
		}
	}

	/** Met un message de ballon en attente : le dialogue le publie au prochain cycle (onglet Messages). */
	private static function ecsEvent($_subject, $_text, $_now) {
		$q = self::cacheJson('energyManager::ecs_events');
		$q[] = array('s' => (string) $_subject, 'x' => (string) $_text, 't' => (int) $_now);
		cache::set('energyManager::ecs_events', json_encode(array_slice($q, -20)));
	}

	/**
	 * Chauffe complète (thermostat coupé) : on mémorise l'énergie consommée depuis le début de la chauffe et les températures de l'eau,
	 * puis le compteur repart de zéro (une 2e chauffe dans la journée donnera son propre échantillon).
	 */
	private static function ecsRecordSample(array $_e, $_now) {
		$k = 'energyManager::ecs_energy::' . $_e['id'];
		$en = self::cacheJson($k);
		if (!isset($en['d'], $en['kwh']) || (string) $en['d'] !== date('Ymd', $_now) || (float) $en['kwh'] <= 0) {
			return;
		}
		$key = 'ecs_samples_' . $_e['id'];
		$t0 = (isset($en['t0']) && is_numeric($en['t0'])) ? (float) $en['t0'] : null;
		$t1 = (isset($_e['water_temp']) && is_numeric($_e['water_temp'])) ? (float) $_e['water_temp'] : null;
		$txt = energyManagerEngine::ecsSamplesAdd((string) self::cfg($key, ''), (float) $en['kwh'], $t0, $t1);
		config::save($key, $txt, 'energyManager');
		if (is_array(self::$_cfgMemo)) {
			self::$_cfgMemo[$key] = $txt;
		}
		cache::set($k, json_encode(array('d' => date('Ymd', $_now), 'kwh' => 0.0, 't0' => null, 't' => (int) $_now)));
		log::add('energyManager', 'info', 'Ballon : chauffe complète, ' . round((float) $en['kwh'], 2) . ' kWh'
			. ($t0 !== null && $t1 !== null ? ' de ' . round($t0, 1) . ' à ' . round($t1, 1) . ' °C' : '') . ' (mémorisé pour estimer les prochaines chauffes).');
	}

	/** Demande Discord (ask) quand l'heure creuse d'après-midi est finie et que le ballon est resté froid. */
	private static function ecsAsk(array $_equips, $_minute, $_hcEnd) {
		if ($_hcEnd === null || $_minute < $_hcEnd || $_minute > $_hcEnd + 180) {
			return;
		}
		foreach ($_equips as $e) {
			if ($e['type'] !== 'ecs' || $e['mode'] !== 'auto' || $e['force_edf']) {
				continue;
			}
			if ($e['water_temp'] === null || $e['water_temp'] >= $e['min_temp']) {
				continue;
			}
			$k = 'energyManager::ecs_asked::' . $e['id'];
			if ((string) cache::byKey($k)->getValue('') === date('Ymd')) {
				continue;
			}
			cache::set($k, date('Ymd'));
			$msg = 'Le ballon « ' . $e['name'] . ' » est à ' . $e['water_temp'] . ' °C (minimum ' . $e['min_temp'] . ' °C) et l\'heure creuse est passée. Compléter avec EDF (hors heures creuses) ?';
			$ask = self::resolveCmd(self::cfg('cmd_ask'));
			$main = self::mainEq();
			$answerCmd = is_object($main) ? $main->getCmd(null, 'ecs_answer') : null;
			if ($ask !== null && is_object($answerCmd)) {
				try {
					$ask->execCmd(array(
						'title' => 'Energy Manager',
						'message' => $msg,
						'answer' => array('Oui', 'Non'),
						'timeout' => 7200,
						'cmd' => $answerCmd->getId(),
					));
				} catch (Throwable $ex) {
					log::add('energyManager', 'error', 'Ask Discord impossible : ' . $ex->getMessage());
				}
			}
			self::notify('warning', $msg . ' (bouton « Compléter avec EDF » sur l\'équipement).');
		}
	}

	/* ************************** Application des ordres ********************* */

	private static function describeAction(array $a) {
		switch ($a['type']) {
			case 'equip':
				$eq = eqLogic::byId($a['id']);
				return (is_object($eq) ? $eq->getName() : '#' . $a['id']) . ' → ' . strtoupper($a['cmd']) . ' : ' . $a['reason'];
			case 'hoymiles':
				return 'Limite Hoymiles → ' . $a['value'] . ' W : ' . $a['reason'];
			case 'inv_limit':
				return 'Limite onduleur Victron → ' . $a['value'] . ' W : ' . $a['reason'];
			case 'charge_limit':
				return 'Limite de charge batterie → ' . $a['value'] . ' W : ' . $a['reason'];
			case 'tesla_mode':
				$te = eqLogic::byId($a['id']);
				return (is_object($te) ? $te->getName() : '#' . $a['id']) . ' → mode ' . $a['value'] . ' : ' . $a['reason'];
			case 'clim_setpoint':
			case 'clim_mode':
				$ce = eqLogic::byId($a['id']);
				$labels = array('heat' => 'Chaud', 'cool' => 'Froid', 'off' => 'Arrêt');
				$what = ($a['type'] === 'clim_setpoint') ? 'consigne ' . energyManagerClim::fmt($a['value']) . ' °C'
					: 'mode ' . (isset($labels[$a['value']]) ? $labels[$a['value']] : $a['value']);
				return (is_object($ce) ? $ce->getName() : '#' . $a['id']) . ' → ' . $what . ' : ' . $a['reason'];
		}
		return json_encode($a);
	}

	/**
	 * Envoie un ordre puis l'écrit au journal (niveau info) avec sa raison : « Ordre : <cible> → <valeur> : <raison> ».
	 * Un ordre impossible (commande absente) n'est pas écrit comme envoyé : son alerte suffit.
	 */
	private static function applyAction(array $a, $_now) {
		$ok = self::sendOrder($a, $_now);
		if ($ok !== false) {
			self::logOrder($a, $_now);
		}
		return $ok;
	}

	/**
	 * Ligne « Ordre » du journal. Le même ordre renvoyé à la même cible dans les 5 minutes (retour pas encore confirmé)
	 * n'est écrit qu'en debug : le journal info ne garde que les changements.
	 */
	private static function logOrder(array $a, $_now) {
		$target = $a['type'] . '|' . (isset($a['id']) ? $a['id'] : '');
		$val = isset($a['cmd']) ? (string) $a['cmd'] : (isset($a['value']) ? (string) $a['value'] : '');
		$seen = self::cacheJson('energyManager::order_log');
		$repeat = isset($seen[$target]) && is_array($seen[$target]) && isset($seen[$target][0], $seen[$target][1])
			&& (string) $seen[$target][0] === $val && ((int) $_now - (int) $seen[$target][1]) < 300;
		if ($repeat) {
			log::add('energyManager', 'debug', 'Ordre répété : ' . self::describeAction($a));
			return;
		}
		$seen[$target] = array($val, (int) $_now);
		foreach ($seen as $k => $v) {
			if (!is_array($v) || !isset($v[1]) || ((int) $_now - (int) $v[1]) >= 86400) {
				unset($seen[$k]);
			}
		}
		cache::set('energyManager::order_log', json_encode($seen));
		log::add('energyManager', 'info', 'Ordre : ' . self::describeAction($a));
		// limite Hoymiles : un message dans l'onglet Messages avec la raison (le dialogue le publie au prochain cycle)
		if ($a['type'] === 'hoymiles' && isset($a['value'])) {
			$to = max(0.0, min(self::capped('hoy', self::cfgNum('hoy_max', 7600)), (float) $a['value']));
			$prevHoy = cache::byKey('energyManager::hoy_msg_last')->getValue('');
			self::ecsEvent('hoy_' . (int) $_now, energyManagerDialog::hoyText(is_numeric($prevHoy) ? (float) $prevHoy : null, $to, isset($a['reason']) ? $a['reason'] : ''), $_now);
			cache::set('energyManager::hoy_msg_last', $to);
		}
	}

	private static function sendOrder(array $a, $_now) {
		switch ($a['type']) {
			case 'equip':
				$eq = eqLogic::byId($a['id']);
				if (!is_object($eq)) {
					return false;
				}
				$cmd = self::resolveCmd($eq->getConfiguration($a['cmd'] === 'on' ? 'cmd_on' : 'cmd_off'));
				if ($cmd === null) {
					self::sendAlert('missing_cmd_' . $a['type'] . '_' . $a['id'], 'critical', 'Commande ' . $a['cmd'] . ' introuvable pour « ' . $eq->getName() . ' ».', $_now);
					return false;
				}
				$cmd->execCmd();
				log::add('energyManager', 'debug', 'Ordre exécuté à ' . self::hms($_now) . ' : ' . $cmd->getHumanName() . ' (' . $eq->getName() . ' → ' . strtoupper($a['cmd']) . ')');
				cache::set('energyManager::last_order::' . $a['id'], json_encode(array('cmd' => $a['cmd'], 't' => $_now)));
				$eq->checkAndUpdateCmd('last_reason', $a['reason']);
				break;
			case 'tesla_mode':
				$te = eqLogic::byId($a['id']);
				if (!is_object($te)) {
					return false;
				}
				$mc = self::resolveCmd($te->getConfiguration('cmd_set_mode'));
				if ($mc === null) {
					self::sendAlert('missing_cmd_' . $a['type'] . '_' . $a['id'], 'critical', 'Commande set_mode de teslasmartcharge introuvable pour « ' . $te->getName() . ' ».', $_now);
					return false;
				}
				$mc->execCmd(array('select' => $a['value']));
				log::add('energyManager', 'debug', 'Ordre exécuté à ' . self::hms($_now) . ' : ' . $mc->getHumanName() . ' ← ' . $a['value']);
				cache::set('energyManager::tesla_plug_handled::' . $a['id'], 1);
				$te->checkAndUpdateCmd('mode_info', $a['value']);
				break;
			case 'hoymiles':
				return self::sendSlider('cmd_hoy_limit', $a['value'], 'hoy', $_now);
			case 'inv_limit':
				return self::sendSlider('cmd_inv_limit', $a['value'], 'inv', $_now);
			case 'charge_limit':
				return self::sendSlider('cmd_charge_limit', $a['value'], 'charge', $_now);
			case 'clim_setpoint':
			case 'clim_mode':
				return self::applyClim($a, $_now);
		}
		return true;
	}

	/**
	 * Ordre à un split : consigne (curseur jMQTT, toujours dans [16 ; 31]) ou mode (commande du mode).
	 * Mémorise le dernier ordre réellement exécuté (clim_sent : détection d'un réglage manuel).
	 */
	private static function applyClim(array $a, $_now) {
		$eq = eqLogic::byId($a['id']);
		if (!is_object($eq)) {
			return false;
		}
		$isSp = ($a['type'] === 'clim_setpoint');
		$role = $isSp ? 'setpoint' : (string) $a['value'];
		$cc = self::climCommands($eq);
		if (!in_array($role, array('setpoint', 'heat', 'cool', 'off'), true) || !isset($cc['cmds'][$role])) {
			self::sendAlert('missing_cmd_clim_' . $a['id'], 'critical', 'Commande « ' . $role . ' » du split jMQTT introuvable pour « ' . $eq->getName() . ' ».', $_now);
			return false;
		}
		$cmd = $cc['cmds'][$role];
		$key = 'energyManager::clim_sent::' . $a['id'];
		$sent = self::cacheJson($key);
		if ($isSp) {
			$v = energyManagerClim::bound(energyManagerClim::round05($a['value']), 16, 31);
			$cmd->execCmd(array('slider' => $v));
			$sent['sp'] = $v;
			$what = 'consigne ' . energyManagerClim::fmt($v) . ' °C';
		} else {
			$cmd->execCmd();
			$sent['mode'] = $role;
			$what = 'mode ' . $role;
		}
		$sent['t'] = (int) $_now;
		cache::set($key, json_encode($sent));
		// heure du dernier ordre, gardée même quand clim_sent est oublié (écho de l'ESP attendu : voir climWatch)
		cache::set('energyManager::clim_last_t::' . $a['id'], (int) $_now);
		log::add('energyManager', 'debug', 'Ordre exécuté à ' . self::hms($_now) . ' : ' . $cmd->getHumanName() . ' (' . $eq->getName() . ' → ' . $what . ')');
		if (isset($a['reason'])) {
			$eq->checkAndUpdateCmd('last_reason', $a['reason']);
		}
		return true;
	}

	private static function sendSlider($_cfgKey, $_value, $_fbName, $_now) {
		$cmd = self::resolveCmd(self::cfg($_cfgKey));
		if ($cmd === null) {
			self::sendAlert('missing_cmd_' . $_cfgKey, 'critical', 'Commande de pilotage « ' . $_cfgKey . ' » non configurée.', $_now);
			return false;
		}
		$fbKey = array('hoy' => 'cmd_hoy_limit_fb', 'charge' => 'cmd_charge_limit_fb', 'inv' => 'cmd_inv_limit_fb');
		// dernière barrière : jamais d'ordre hors de [0 ; maximum configuré], quelle que soit la valeur calculée
		$maxes = array('hoy' => array('hoy_max', 7600), 'charge' => array('charge_max', 3680), 'inv' => array('inv_max', 4000));
		if (isset($maxes[$_fbName])) {
			$_value = max(0.0, min(self::capped($_fbName, self::cfgNum($maxes[$_fbName][0], $maxes[$_fbName][1])), (float) $_value));
		}
		$before = isset($fbKey[$_fbName]) && trim((string) self::cfg($fbKey[$_fbName])) !== '' ? self::cmdTrace(self::cfg($fbKey[$_fbName])) : 'aucun retour configuré';
		$unit = self::limitUnit($_fbName);
		$send = energyManagerEngine::chargeCmdValue($_value, $unit, self::cfgNum('charge_volt', 52.6));
		$cmd->execCmd(array('slider' => $send));
		log::add('energyManager', 'debug', 'Ordre exécuté à ' . self::hms($_now) . ' : ' . $cmd->getHumanName() . ' ← ' . $_value . ' W'
			. ($unit === 'A' ? ' (' . $send . ' A)' : '') . ' ; retour avant l\'ordre : ' . $before);
		// une confirmation déjà en attente pour la même valeur garde son heure d'envoi (sinon un ordre répété à chaque cycle ne serait jamais vérifié)
		$prev = self::cacheJson('energyManager::pending::' . $_fbName);
		$t = (isset($prev['t'], $prev['value']) && abs((float) $prev['value'] - (float) $_value) < 1) ? (int) $prev['t'] : $_now;
		cache::set('energyManager::last_sent::' . $_fbName, $_value);
		cache::set('energyManager::pending::' . $_fbName, json_encode(array('value' => $_value, 't' => $t, 'cmd' => $cmd->getHumanName())));
		return true;
	}

	/**
	 * Envoie à teslasmartcharge la priorité choisie dans energyManager (voiture ou maison).
	 * Ne renvoie l'ordre que si la valeur a changé (ou si la Tesla vient d'être ajoutée).
	 */
	public static function syncTeslaPriority() {
		if ((int) self::cfg('pilot_active', 1) !== 1) {
			return; // pilotage général désactivé : on n'envoie rien à teslasmartcharge
		}
		$wanted = (self::cfg('tesla_priority', 'tesla') === 'tesla') ? 'voiture' : 'maison';
		foreach (self::eqList(true) as $eq) {
			if ($eq->getConfiguration('eqType') !== 'tesla' || (int) $eq->getConfiguration('piloted', 1) !== 1) {
				continue;
			}
			$key = 'energyManager::tesla_prio::' . $eq->getId();
			if ((string) cache::byKey($key)->getValue('') === $wanted) {
				continue;
			}
			$cmd = self::resolveCmd($eq->getConfiguration('cmd_set_priority'));
			if ($cmd === null) {
				continue;
			}
			$cmd->execCmd(array('select' => $wanted));
			cache::set($key, $wanted);
			log::add('energyManager', 'info', 'Ordre : ' . $eq->getName() . ' → priorité de charge « ' . $wanted . ' » : choix Tesla / Batterie du widget');
		}
	}

	/**
	 * Envoie à teslasmartcharge le seuil de batterie choisi dans le widget (commande set_seuil_batterie_maison),
	 * seulement s'il a changé : energyManager est le seul décideur de la priorité et de son seuil.
	 */
	public static function syncTeslaThreshold() {
		if ((int) self::cfg('pilot_active', 1) !== 1) {
			return;
		}
		$wanted = (int) round(self::cfgNum('battery_threshold', 80));
		foreach (self::eqList(true) as $eq) {
			if ($eq->getConfiguration('eqType') !== 'tesla' || (int) $eq->getConfiguration('piloted', 1) !== 1) {
				continue;
			}
			$key = 'energyManager::tesla_thr::' . $eq->getId();
			if ((string) cache::byKey($key)->getValue('') === (string) $wanted) {
				continue;
			}
			$cmd = self::teslaInfoCmd($eq, 'cmd_set_threshold', 'set_seuil_batterie_maison');
			if ($cmd === null) {
				continue;
			}
			$cmd->execCmd(array('slider' => $wanted));
			cache::set($key, (string) $wanted);
			log::add('energyManager', 'info', 'Ordre : ' . $eq->getName() . ' → seuil de batterie maison ' . $wanted . ' % : réglage « jusqu\'à » du widget');
		}
	}

	/** Les ordres Victron / Ahoy doivent être confirmés par leur retour d'information. */
	private static function checkFeedback($_now) {
		$map = array('hoy' => 'cmd_hoy_limit_fb', 'charge' => 'cmd_charge_limit_fb', 'inv' => 'cmd_inv_limit_fb');
		$delay = (int) self::cfg('feedback_delay', 90);
		foreach ($map as $name => $fbKey) {
			$p = self::cacheJson('energyManager::pending::' . $name);
			if (!is_array($p) || !isset($p['t'], $p['value'])) {
				continue;
			}
			if (($_now - (int) $p['t']) > 900) {
				// ordre jamais confirmé depuis plus de 15 min (pilotage resté éteint, plugin arrêté…) : il ne dit plus rien de l'état actuel.
				// On l'abandonne sans alerte ; si l'état voulu n'est pas atteint, le moteur renvoie l'ordre et il sera vérifié avec une relecture fraîche.
				cache::set('energyManager::pending::' . $name, '{}');
				log::add('energyManager', 'debug', 'Ordre ' . $name . ' en attente depuis ' . ($_now - (int) $p['t']) . ' s (envoyé à ' . self::hms($p['t']) . ') : abandonné sans alerte.');
				continue;
			}
			$fb = self::readCmd(self::cfg($fbKey));
			if ($fb === null) {
				continue; // pas de retour configuré : rien à vérifier
			}
			$tol = ($name === 'hoy') ? 100 : 60;
			$maxes = array('hoy' => array('hoy_max', 7600), 'charge' => array('charge_max', 3680), 'inv' => array('inv_max', 4000));
			$fbW = self::fbWatts($name, $fb['value'], self::cfgNum($maxes[$name][0], $maxes[$name][1]));
			$match = $fbW !== null && abs($fbW - (float) $p['value']) <= $tol;
			// retour relevé avant l'ordre : il ne dit rien de l'ordre. 5 s après l'envoi, on demande une relecture (au plus toutes les 30 s).
			$staleFb = (time() - $fb['age']) < (int) $p['t'];
			if (!$match && $staleFb && ($_now - $p['t']) >= 5 && ($_now - (int) (isset($p['refresh']) ? $p['refresh'] : 0)) >= 30) {
				self::refreshFeedback(self::cfg($fbKey), $_now);
				$p['refresh'] = $_now;
				cache::set('energyManager::pending::' . $name, json_encode($p));
			}
			if (($_now - $p['t']) < $delay) {
				continue;
			}
			$labels = array('hoy' => 'limite Hoymiles', 'charge' => 'limite de charge batterie', 'inv' => 'limite onduleur Victron');
			$detail = 'ordre ' . $p['value'] . ' W (' . $labels[$name] . ') envoyé à ' . self::hms($p['t'])
				. (isset($p['cmd']) ? ' via ' . $p['cmd'] : '') . ', vérifié à ' . self::hms($_now) . ' (' . ($_now - (int) $p['t']) . ' s plus tard) ; retour : ' . self::cmdTrace(self::cfg($fbKey));
			if (!$match && $staleFb && ($_now - $p['t']) < $delay + 60) {
				log::add('energyManager', 'debug', 'Retour pas encore relu depuis l\'ordre, on attend : ' . $detail);
			} elseif (!$match) {
				log::add('energyManager', 'debug', 'Retour non conforme : ' . $detail);
				self::sendAlert('feedback_' . $name, 'critical', ($staleFb ? 'Retour jamais relu depuis l\'ordre : ' : 'Pas de retour de valeur : ') . $detail . '.', $_now);
			} else {
				log::add('energyManager', 'debug', 'Ordre confirmé : ' . $detail);
				cache::set('energyManager::pending::' . $name, '{}');
				cache::set('energyManager::alert::feedback_' . $name, 0);
			}
		}
	}

	/**
	 * Demande la relecture d'une commande de retour : commande « Rafraîchir » (logicalId refresh ou nom) de son équipement.
	 */
	private static function refreshFeedback($_human, $_now) {
		$cmd = self::resolveCmd($_human);
		if ($cmd === null) {
			return;
		}
		$eq = $cmd->getEqLogic();
		if (!is_object($eq)) {
			return;
		}
		$refresh = $eq->getCmd('action', 'refresh');
		if (!is_object($refresh)) {
			$refresh = null;
			foreach ($eq->getCmd('action') as $c) {
				$n = str_replace(array('î', 'Î'), 'i', mb_strtolower(trim((string) $c->getName()), 'UTF-8'));
				if ($n === 'rafraichir' || $n === 'refresh') {
					$refresh = $c;
					break;
				}
			}
		}
		if ($refresh === null) {
			$k = 'energyManager::no_refresh::' . $eq->getId();
			if ((string) cache::byKey($k)->getValue('') !== date('Ymd')) {
				cache::set($k, date('Ymd'));
				log::add('energyManager', 'warning', 'Pas de commande « Rafraîchir » sur ' . $eq->getHumanName() . ' : le retour ' . $cmd->getHumanName() . ' ne peut pas être relu à la demande (réglez sa relecture périodique).');
			}
			return;
		}
		try {
			$refresh->execCmd();
			log::add('energyManager', 'debug', 'Relecture demandée à ' . self::hms($_now) . ' : ' . $refresh->getHumanName() . ' (retour ' . $cmd->getHumanName() . ' relevé avant l\'ordre)');
		} catch (Throwable $e) {
			log::add('energyManager', 'warning', 'Relecture impossible à ' . self::hms($_now) . ' via ' . $refresh->getHumanName() . ' : ' . $e->getMessage());
		}
	}

	/* ******************************* Alertes ********************************** */

	private static function handleAlerts(array $_alerts, $_now) {
		$active = array();
		foreach ($_alerts as $al) {
			$active[$al['key']] = true;
			if (!empty($al['once'])) {
				// alerte unique par jour (ex. ballon non chaud à l'échéance) : pas de boucle
				$k = 'energyManager::once::' . $al['key'];
				if ((string) cache::byKey($k)->getValue('') !== date('Ymd')) {
					cache::set($k, date('Ymd'));
					self::notify($al['level'], $al['message']);
				}
				continue;
			}
			self::sendAlert($al['key'], $al['level'], $al['message'], $_now);
		}
		foreach (array('stale', 'incoherent', 'injection', 'injection_legal') as $k) {
			// réarmement antirebond : une alerte n'est réarmée qu'après alert_rearm secondes (120) sans réapparaître,
			// pour éviter qu'un problème qui clignote ne renvoie un message Discord à chaque va-et-vient
			$ck = 'energyManager::alert_clear::' . $k;
			if (isset($active[$k])) {
				if ((int) cache::byKey($ck)->getValue(0) !== 0) {
					cache::set($ck, 0);
				}
				continue;
			}
			$since = (int) cache::byKey($ck)->getValue(0);
			if ($since === 0) {
				cache::set($ck, $_now);
			} elseif (($_now - $since) >= (int) self::cfg('alert_rearm', 120)) {
				if ((int) cache::byKey('energyManager::alert::' . $k)->getValue(0) !== 0) {
					cache::set('energyManager::alert::' . $k, 0);
				}
			}
		}
	}

	/** Envoie une alerte en boucle (toutes les "alert_repeat" secondes) tant qu'elle persiste. */
	private static function sendAlert($_key, $_level, $_message, $_now) {
		$last = (int) cache::byKey('energyManager::alert::' . $_key)->getValue(0);
		if (($_now - $last) < (int) self::cfg('alert_repeat', 300)) {
			return;
		}
		cache::set('energyManager::alert::' . $_key, $_now);
		self::notify($_level, $_message);
	}

	/** Mention Discord de l'utilisateur : accepte l'identifiant seul ou la forme <@identifiant>. */
	public static function discordMention() {
		$v = trim((string) self::cfg('discord_user_id', ''));
		if (preg_match('/(\d{5,})/', $v, $m)) {
			return '<@' . $m[1] . '>';
		}
		return '';
	}

	/** Message Jeedom + webhook Discord d'urgence. */
	public static function notify($_level, $_message) {
		log::add('energyManager', $_level === 'critical' ? 'error' : 'warning', $_message);
		try {
			message::add('energyManager', $_message);
		} catch (Throwable $e) {
			log::add('energyManager', 'error', 'Message Jeedom impossible : ' . $e->getMessage());
		}
		$hook = trim((string) self::cfg('discord_webhook', ''));
		if ($hook === '') {
			return;
		}
		$mention = self::discordMention();
		$text = ($_level === 'critical' ? '🚨 ' . ($mention !== '' ? $mention . ' ' : '') : '⚠️ ') . '**Energy Manager** (' . date('d/m H:i:s') . ') : ' . $_message;
		if (strpos($hook, '#') === 0) {
			// commande de message Jeedom (ex. plugin Discord : #[Communication][Discord][Envoi message]#)
			$cmd = self::resolveCmd($hook);
			if ($cmd === null || $cmd->getType() !== 'action') {
				log::add('energyManager', 'warning', 'Notification Discord impossible à ' . date('H:i:s') . ' : la commande « ' . $hook . ' » est introuvable ou n\'est pas une commande d\'action.');
				return;
			}
			try {
				$cmd->execCmd(array('title' => 'Energy Manager', 'message' => $text));
				log::add('energyManager', 'debug', 'Notification Discord envoyée à ' . date('H:i:s') . ' via ' . $cmd->getHumanName());
			} catch (Throwable $e) {
				log::add('energyManager', 'error', 'Notification Discord en échec à ' . date('H:i:s') . ' via ' . $cmd->getHumanName() . ' : ' . $e->getMessage());
			}
			return;
		}
		if (strpos($hook, 'https://discord.com/api/webhooks/') !== 0) {
			log::add('energyManager', 'warning', 'Notification Discord impossible : le champ « Webhook Discord d\'urgence » doit contenir une URL https://discord.com/api/webhooks/… ou une commande de message Jeedom.');
			return;
		}
		if (!function_exists('curl_init')) {
			log::add('energyManager', 'warning', 'Notification Discord impossible : l\'extension PHP curl est absente.');
			return;
		}
		try {
			$payload = energyManagerDialog::webhookPayload($text, preg_replace('/\D/', '', $mention));
			if ($payload === false) {
				log::add('energyManager', 'warning', 'Notification Discord impossible : message non encodable en JSON.');
				return;
			}
			$ch = curl_init($hook);
			curl_setopt_array($ch, array(
				CURLOPT_POST => true, CURLOPT_POSTFIELDS => $payload, CURLOPT_RETURNTRANSFER => true,
				CURLOPT_HTTPHEADER => array('Content-Type: application/json'),
				CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_TIMEOUT => 5,
			));
			curl_exec($ch);
			$code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
			$err = curl_error($ch);
			curl_close($ch);
			if ($code < 200 || $code >= 300) {
				log::add('energyManager', 'warning', 'Notification Discord non remise à ' . date('H:i:s') . ' (code HTTP ' . $code . ($err !== '' ? ', ' . $err : '') . ').');
			} else {
				log::add('energyManager', 'debug', 'Notification Discord envoyée à ' . date('H:i:s') . ' (webhook).');
			}
		} catch (Throwable $e) {
			log::add('energyManager', 'error', 'Notification Discord en échec : ' . $e->getMessage());
		}
	}

	/* ****************** Recopie dans les commandes Jeedom ********************* */

	private static function mirror(array $_state, array $_result, $_slot, $_simulation) {
		$main = self::mainEq();
		if (!is_object($main)) {
			return;
		}
		$map = array('pv' => 'pv', 'grid' => 'grid', 'batt' => 'batt', 'soc' => 'soc', 'house' => 'house');
		foreach ($map as $k => $logical) {
			if (isset($_state[$k]) && $_state[$k] !== null) {
				$main->checkAndUpdateCmd($logical, $_state[$k]);
			}
		}
		// maximums réglés des trois limites : le widget en fait les barres de l'encadré Limites (illisible = valeur par défaut, jamais 0)
		$main->checkAndUpdateCmd('limits_cap', json_encode(self::limitCaps()));
		$main->checkAndUpdateCmd('limits_max', json_encode(array('hoy' => self::cfgNum('hoy_max', 7600), 'charge' => self::cfgNum('charge_max', 3680), 'inv' => self::cfgNum('inv_max', 4000))));
		$main->checkAndUpdateCmd('hoy_limit', $_state['hoy_limit']);
		$main->checkAndUpdateCmd('inv_limit', $_state['inv_limit']);
		$main->checkAndUpdateCmd('charge_limit', $_state['charge_limit']);
		$main->checkAndUpdateCmd('slot', $_slot);
		$main->checkAndUpdateCmd('season', self::season());
		$main->checkAndUpdateCmd('sim_info', $_simulation ? 1 : 0);
		$main->checkAndUpdateCmd('instant_info', (int) self::cfg('instant_mode', 0) === 1 ? 1 : 0);
		$main->checkAndUpdateCmd('tesla_priority_info', self::cfg('tesla_priority', 'tesla'));
		$main->checkAndUpdateCmd('batt_target_info', self::cfg('batt_target', 100));
		$main->checkAndUpdateCmd('charge_level', (string) self::cfg('charge_choice', 'high'));
		if (isset($_result['info']['charge_level']) && is_array($_result['info']['charge_level'])) {
			$main->checkAndUpdateCmd('charge_level_eff', $_result['info']['charge_level']['level']);
			$main->checkAndUpdateCmd('charge_level_why', $_result['info']['charge_level']['why']);
		}
		if (isset($_result['info']['decision'])) {
			$main->checkAndUpdateCmd('decision', ($_simulation ? '[SIMULATION] ' : '') . $_result['info']['decision']);
		}
		if (isset($_result['info']['injection'])) {
			$main->checkAndUpdateCmd('injection', $_result['info']['injection']);
		}
		if (isset($_result['info']['ecs_plan'])) {
			$plan = (string) $_result['info']['ecs_plan'];
			$main->checkAndUpdateCmd('ecs_plan', $plan);
			if ($plan !== '' && $plan !== (string) cache::byKey('energyManager::ecs_plan')->getValue('')) {
				log::add('energyManager', 'info', 'Plan du ballon : ' . $plan);
			}
			cache::set('energyManager::ecs_plan', $plan);
		}
		$main->checkAndUpdateCmd('active_info', (int) self::cfg('pilot_active', 1));
		$main->checkAndUpdateCmd('threshold_info', self::cfgNum('battery_threshold', 80));
		$main->checkAndUpdateCmd('reserve_info', self::effectiveReserve());
		$main->checkAndUpdateCmd('reserve_text', self::reserveText());
		$main->checkAndUpdateCmd('reserve_auto_info', self::reserveAuto() ? 1 : 0);
		$main->checkAndUpdateCmd('batt_eff_info', round(self::battEff()['eff'] * 100));
		$main->checkAndUpdateCmd('batt_eff_text', self::battEffText());
		$main->checkAndUpdateCmd('flows', json_encode(self::flowsList($_state, $_result, $_simulation), JSON_UNESCAPED_UNICODE));
		// énergie du jour affichée sur le schéma : les compteurs choisis dans la configuration (section Compteurs d'énergie du jour)
		$main->checkAndUpdateCmd('day_energy', json_encode(self::dayEnergy(time())));
		foreach ($_state['all_equips'] as $e) {
			$eq = eqLogic::byId($e['id']);
			if (!is_object($eq)) {
				continue;
			}
			// lu sur l'équipement, pas dans $_state : une clim a pu passer au rouge pendant ce cycle (climWatch)
			$eq->checkAndUpdateCmd('piloted_info', ((int) $eq->getConfiguration('piloted', 1) === 1) ? 1 : 0);
			$eq->checkAndUpdateCmd('power', $e['power_real']);
			if ($e['type'] === 'clim') {
				self::mirrorClim($eq, $e, $_state, $_result);
				continue;
			}
			$eq->checkAndUpdateCmd('status', $e['is_on'] ? 'ON' : 'OFF');
			$eq->checkAndUpdateCmd('mode_info', $e['type'] === 'tesla' ? (string) $e['tesla_mode'] : $eq->getConfiguration('mode', 'auto'));
		}
	}

	/** Libellé du mode lu sur un split (heat → Chaud, cool → Froid, off → Arrêt, sinon le mode lu tel quel). */
	public static function climModeLabel($_mode) {
		$labels = array('heat' => 'Chaud', 'cool' => 'Froid', 'off' => 'Arrêt');
		$m = ($_mode === null) ? '' : (string) $_mode;
		return isset($labels[$m]) ? $labels[$m] : $m;
	}

	/**
	 * Recopie d'une clim : état (d'après le moteur, sinon déduit des lectures), mode, consigne, pièce, consigne d'origine, plafond,
	 * confort et mode de mi-saison. La puissance (celle du groupe sur le premier split) est recopiée par mirror().
	 */
	private static function mirrorClim($_eq, array $_e, array $_state, array $_result) {
		$texts = array('off' => 'Arrêt', 'rest' => 'Au repos', 'regul' => 'Régulation', 'ceiling' => 'Au plafond',
			'manual' => 'Réglée à la main', 'offline' => 'Hors ligne', 'missing' => 'Commandes manquantes');
		$id = (int) $_e['id'];
		$cs = (isset($_result['info']['clim'][$id]) && is_array($_result['info']['clim'][$id])) ? $_result['info']['clim'][$id] : null;
		$running = ($_e['mode_read'] !== null && $_e['mode_read'] !== 'off');
		if ($cs !== null && isset($cs['state']) && isset($texts[$cs['state']]) && !($cs['state'] === 'off' && $running)) {
			$status = $texts[$cs['state']];
		} elseif ($cs !== null && isset($cs['state']) && $cs['state'] === 'off' && $running) {
			// état « off » du moteur mais split allumé (lu) : pas de contradiction affichée
			$status = 'En marche';
		} elseif (empty($_e['online'])) {
			$status = 'Hors ligne';
		} elseif (empty($_e['cmds_ok'])) {
			$status = 'Commandes manquantes';
		} else {
			// moteur non lancé (interrupteur rouge) : seulement allumée ou non
			$status = $running ? 'En marche' : 'Arrêt';
		}
		$_eq->checkAndUpdateCmd('status', $status);
		$_eq->checkAndUpdateCmd('mode_info', self::climModeLabel($_e['mode_read']));
		// valeur inconnue : vide, pour ne pas afficher un chiffre périmé
		$_eq->checkAndUpdateCmd('setpoint', ($_e['setpoint'] !== null) ? $_e['setpoint'] : '');
		$_eq->checkAndUpdateCmd('room_temp', ($_e['room_temp'] !== null) ? $_e['room_temp'] : '');
		// Jeedom lit une info numérique vide comme 0 : le widget saura ainsi qu'elles sont inconnues (pas « 0,0 °C »)
		cache::set('energyManager::clim_known::' . $_eq->getId(), json_encode(array('setpoint' => $_e['setpoint'] !== null, 'room' => $_e['room_temp'] !== null)));
		// consigne d'origine et plafond : connus seulement pour un split allumé par le plugin (moteur, sinon sa mémoire)
		$split = (isset($_state['mem']['clim']['splits'][$id]) && is_array($_state['mem']['clim']['splits'][$id])) ? $_state['mem']['clim']['splits'][$id] : null;
		$src = ($cs !== null) ? $cs : $split;
		$origin = ($src !== null && isset($src['origin'])) ? $src['origin'] : null;
		$ceiling = ($src !== null && isset($src['ceiling'])) ? $src['ceiling'] : null;
		$_eq->checkAndUpdateCmd('origin_setpoint', ($origin !== null) ? $origin : '');
		$_eq->checkAndUpdateCmd('ceiling', ($ceiling !== null) ? $ceiling : '');
		$_eq->checkAndUpdateCmd('comfort_info', $_e['comfort']);
		$_eq->checkAndUpdateCmd('midseason_info', $_e['midseason']);
	}

	/* ****************** Aperçu « si piloté » ********************* */

	/**
	 * Calculs fantômes du moteur pour les équipements qui ne sont pas réellement commandés (interrupteur rouge, simulation, voyant rouge).
	 * Rien n'est JAMAIS appliqué ici : ni ordre, ni alerte, ni message à teslasmartcharge. La mémoire réelle n'est pas touchée.
	 * On recopie l'avis de chaque case dans sa commande « preview », l'aperçu des limites dans « preview_limits »
	 * et on journalise les changements d'avis ([APERÇU]).
	 */
	private static function runPreview(array $_state, array $_realMem, $_active, $_simulation) {
		$prevKeys = self::cacheJson('energyManager::preview_keys');
		$mems = array();
		foreach ($prevKeys as $k) {
			$mems[$k] = self::cacheJson('energyManager::mem_preview::' . $k);
		}
		$teslaTxt = 'teslasmartcharge : priorité ' . ((self::cfg('tesla_priority', 'tesla') === 'tesla') ? 'voiture' : 'maison')
			. ', seuil ' . round(self::cfgNum('battery_threshold', 80)) . ' %';
		$res = energyManagerPreview::compute($_state, $_realMem, $_active, $_simulation, $mems, $teslaTxt);

		// mémoires des passes (distinctes de energyManager::mem) ; celles des passes disparues sont supprimées
		foreach ($res['mems'] as $k => $m) {
			cache::set('energyManager::mem_preview::' . $k, json_encode($m));
		}
		foreach ($prevKeys as $k) {
			if (!isset($res['mems'][$k])) {
				cache::delete('energyManager::mem_preview::' . $k);
			}
		}
		cache::set('energyManager::preview_keys', json_encode(array_keys($res['mems'])));

		// recopie : une case réellement commandée a un aperçu vide
		$names = array();
		foreach ($_state['all_equips'] as $e) {
			$names[$e['id']] = $e['name'];
			$eq = eqLogic::byId($e['id']);
			if (!is_object($eq)) {
				continue;
			}
			$eq->checkAndUpdateCmd('preview', isset($res['avis'][$e['id']]) ? $res['avis'][$e['id']]['line'] : '');
		}
		$main = self::mainEq();
		if (is_object($main)) {
			$main->checkAndUpdateCmd('preview_limits', $res['limits']);
		}

		// journal : seulement quand un avis change de verdict (pas quand seuls les chiffres bougent)
		$lg = energyManagerPreview::logLines(self::cacheJson('energyManager::preview_last'), $res['avis'], $names, $res['limits'], $res['limits_sig']);
		foreach ($lg['lines'] as $line) {
			log::add('energyManager', 'info', $line);
		}
		cache::set('energyManager::preview_last', json_encode($lg['last']));
	}

	public static function mainEq() {
		foreach (self::eqList() as $eq) {
			if ($eq->getConfiguration('eqType') === 'manager') {
				return $eq;
			}
		}
		return null;
	}

	/** Crée l'équipement principal (widget powerFlow) s'il n'existe pas. */
	public static function ensureMainEquipment() {
		if (self::mainEq() !== null) {
			return;
		}
		$eq = new energyManager();
		$eq->setName('Gestionnaire d\'énergie');
		$eq->setEqType_name('energyManager');
		$eq->setIsEnable(1);
		$eq->setIsVisible(1);
		$eq->setConfiguration('eqType', 'manager');
		$eq->save();
	}

	/* ************************ Création des commandes ************************** */

	public function preSave() {
		if ($this->getConfiguration('eqType', '') === '') {
			$this->setConfiguration('eqType', 'simple');
		}
		// une clim naît voyant ROUGE : l'utilisateur la confie au plugin quand le split jMQTT est choisi et vérifié
		if ($this->getConfiguration('eqType') === 'clim' && (string) $this->getConfiguration('piloted', '') === '') {
			$this->setConfiguration('piloted', 0);
		}
	}

	public function postSave() {
		$type = $this->getConfiguration('eqType', 'simple');
		if ($type === 'ecs') {
			cache::set('energyManager::habits_day', ''); // source d'énergie du ballon changée : les habitudes sont réapprises au prochain cycle
		}
		if ($type === 'manager') {
			foreach (array(
				array('pv', 'Production PV', 'W'), array('grid', 'Réseau', 'W'), array('batt', 'Batterie', 'W'),
				array('soc', 'SOC batterie', '%'), array('house', 'Maison', 'W'), array('injection', 'Injection', 'W'),
				array('hoy_limit', 'Limite Hoymiles', 'W'), array('charge_limit', 'Limite charge batterie', 'W'), array('inv_limit', 'Limite onduleur', 'W'),
				array('active_info', 'Pilotage actif', ''), array('reserve_info', 'Réserve de nuit', '%'), array('reserve_auto_info', 'Réserve automatique', ''), array('threshold_info', 'Seuil batterie prioritaire', '%'),
				array('batt_eff_info', 'Rendement batterie', '%'),
			) as $c) {
				$this->createCmd($c[0], $c[1], 'info', 'numeric', $c[2]);
			}
			foreach (array(array('bilan_cost', 'Bilan : coût du jour', '€'), array('bilan_hp', 'Bilan : achat heures pleines', 'kWh'), array('bilan_hc', 'Bilan : achat heures creuses', 'kWh'),
				array('bilan_exp', 'Bilan : renvoi réseau', 'kWh'), array('bilan_auto', 'Bilan : autoconsommation', '%')) as $c) {
				$bc = $this->createCmd($c[0], $c[1], 'info', 'numeric', $c[2]);
				if ((int) $bc->getIsHistorized() !== 1) {
					$bc->setIsHistorized(1);
					$bc->save();
				}
			}
			foreach (array(
				array('decision', 'Décision'), array('slot', 'Créneau tarifaire'), array('season', 'Saison'),
				array('tesla_priority_info', 'Priorité Tesla/Batterie'), array('batt_target_info', 'Cible batterie'),
				array('sim_info', 'Simulation'), array('instant_info', 'Mode instantané'), array('reserve_text', 'Réserve de nuit (origine)'), array('ecs_plan', 'Plan du ballon'), array('day_energy', 'Énergie du jour'), array('vacation', 'Vacances'), array('limits_max', 'Limites maximales'), array('limits_cap', 'Plafonds manuels'),
				array('preview_limits', 'Aperçu des limites'),
				array('charge_level', 'Charge batterie (choix)'), array('charge_level_eff', 'Charge batterie (appliquée)'), array('charge_level_why', 'Charge batterie (raison)'),
				array('batt_eff_text', 'Rendement batterie (origine)'),
				array('plan', 'Plan'), array('flows', 'Flux pilotés'), array('habits_text', 'Habitudes'),
				array('dialog', 'Dialogue'), array('bilan', 'Bilan'),
			) as $c) {
				$this->createCmd($c[0], $c[1], 'info', 'string');
			}
			foreach (array(
				array('prio_tesla', 'Priorité Tesla'), array('prio_battery', 'Priorité batterie'),
				array('target_95', 'Cible batterie 95 %'), array('target_100', 'Cible batterie 100 %'),
				array('sim_on', 'Simulation ON'), array('sim_off', 'Simulation OFF'),
				array('mode_forecast', 'Passer en mode prévision'), array('mode_instant', 'Passer en mode instantané'),
				array('active_on', 'Pilotage ON'), array('active_off', 'Pilotage OFF'), array('reserve_auto_on', 'Réserve automatique ON'), array('reserve_auto_off', 'Réserve automatique OFF'),
				array('charge_low', 'Charge batterie faible'), array('charge_medium', 'Charge batterie moyenne'), array('charge_high', 'Charge batterie à fond'),
				array('dialog_read', 'Dialogue lu'), array('dialog_plan', 'Nouveau plan du jour'),
			) as $c) {
				$this->createCmd($c[0], $c[1], 'action', 'other');
			}
			$this->createCmd('ecs_answer', 'Réponse ballon (ask)', 'action', 'message');
			$this->createCmd('dialog_reply', 'Répondre', 'action', 'message'); // « numéro;OUI » ou « numéro;NON »
			$this->createCmd('vacation_set', 'Définir les vacances', 'action', 'message');
			$this->createCmd('limit_set', 'Plafond manuel', 'action', 'message'); // « hoy|charge|inv;W » ou « …;auto » // « début;fin » (AAAA-MM-JJ HH:MM) ou « off »
			$th = $this->createCmd('threshold_set', 'Définir le seuil batterie prioritaire', 'action', 'slider');
			if ($th->getConfiguration('minValue', '') === '') {
				$th->setConfiguration('minValue', 0);
				$th->setConfiguration('maxValue', 100);
				$th->save();
			}
			$rs = $this->createCmd('reserve_set', 'Définir la réserve de nuit', 'action', 'slider');
			if ($rs->getConfiguration('minValue', '') === '') {
				$rs->setConfiguration('minValue', 0);
				$rs->setConfiguration('maxValue', 100);
				$rs->save();
			}
			return;
		}
		$pw = $this->createCmd('power', 'Puissance', 'info', 'numeric', 'W');
		if ((int) $pw->getIsHistorized() !== 1) {
			// historisée pour que les habitudes de la maison puissent la déduire (v0.17)
			$pw->setIsHistorized(1);
			$pw->save();
		}
		$this->createCmd('status', 'Statut', 'info', 'string');
		$this->createCmd('mode_info', 'Mode', 'info', 'string');
		$this->createCmd('last_reason', 'Dernière décision', 'info', 'string');
		$this->createCmd('preview', 'Aperçu si piloté', 'info', 'string');
		$this->createCmd('piloted_info', 'Piloté', 'info', 'numeric');
		$this->createCmd('pilot_on', 'Piloté ON', 'action', 'other');
		$this->createCmd('pilot_off', 'Piloté OFF', 'action', 'other');
		if ($type === 'tesla') {
			$this->createCmd('mode_solar', 'Mode solaire', 'action', 'other');
			$old = $this->getCmd(null, 'mode_standby');
			if (is_object($old)) {
				$old->remove(); // retirée : Stand-By = voiture débranchée, géré par teslasmartcharge
			}
			$this->createCmd('mode_inactive', 'Non actif', 'action', 'other');
		} elseif ($type === 'clim') {
			// pas de Mode auto / Forcé ON / Inactif : une clim suit sa journée (voyant vert) ou est laissée à la main (voyant rouge)
			foreach (array('mode_auto', 'mode_on', 'mode_off') as $lid) {
				$old = $this->getCmd(null, $lid);
				if (is_object($old)) {
					$old->remove();
				}
			}
			$this->createCmd('comfort_info', 'Confort', 'info', 'numeric', '°C');
			$cs = $this->createCmd('comfort_set', 'Définir le confort', 'action', 'slider');
			if ($cs->getConfiguration('minValue', '') === '') {
				$cs->setConfiguration('minValue', 0);
				$cs->setConfiguration('maxValue', 10);
				$cs->save();
			}
			$this->createCmd('midseason_info', 'Mode de mi-saison', 'info', 'string');
			$this->createCmd('midseason_heat', 'Mi-saison Chaud', 'action', 'other');
			$this->createCmd('midseason_cool', 'Mi-saison Froid', 'action', 'other');
			$this->createCmd('setpoint', 'Consigne', 'info', 'numeric', '°C');
			$this->createCmd('room_temp', 'Température pièce', 'info', 'numeric', '°C');
			$this->createCmd('origin_setpoint', 'Consigne d\'origine', 'info', 'numeric', '°C');
			$this->createCmd('ceiling', 'Plafond', 'info', 'numeric', '°C');
		} else {
			$this->createCmd('mode_auto', 'Mode auto', 'action', 'other');
			$this->createCmd('mode_on', 'Forcé ON', 'action', 'other');
			$this->createCmd('mode_off', 'Inactif', 'action', 'other');
		}
		if ($type === 'ecs') {
			$this->createCmd('force_edf', 'Compléter avec EDF', 'action', 'other');
			$this->createCmd('water_max', 'Eau : maximum du jour', 'info', 'numeric', '°C');
			$this->createCmd('thermostat_done', 'Thermostat atteint aujourd\'hui', 'info', 'numeric'); // 1 = chauffe terminée aujourd'hui : voyant vert de la case du ballon
			$this->createCmd('ecs_live', 'Répartition en direct', 'info', 'string'); // JSON {c, s, b, e} en W : consommation du ballon, solaire, batterie, EDF (barre de la case)
			$this->createCmd('ecs_cap', 'Prêt batterie : plafond manuel', 'info', 'numeric', 'W');
			$this->createCmd('ecs_cap_set', 'Prêt batterie : régler le plafond', 'action', 'message'); // « 1000 » ou « auto »
		}
	}

	private function createCmd($_logicalId, $_name, $_type, $_subType, $_unit = '') {
		$cmd = $this->getCmd(null, $_logicalId);
		if (!is_object($cmd)) {
			$cmd = new energyManagerCmd();
			$cmd->setLogicalId($_logicalId);
			$cmd->setEqLogic_id($this->getId());
			$cmd->setName(__($_name, __FILE__));
			$cmd->setType($_type);
			$cmd->setSubType($_subType);
			if ($_unit !== '') {
				$cmd->setUnite($_unit);
			}
			$cmd->save();
		}
		return $cmd;
	}

	/* ******************************** Widget ********************************** */

	public function toHtml($_version = 'dashboard') {
		if ($this->getConfiguration('eqType') !== 'manager') {
			return parent::toHtml($_version);
		}
		$replace = $this->preToHtml($_version);
		if (!is_array($replace)) {
			return $replace;
		}
		$version = jeedom::versionAlias($_version);
		foreach (array('pv', 'grid', 'batt', 'soc', 'house', 'injection', 'hoy_limit', 'charge_limit', 'inv_limit', 'decision', 'sim_info',
			'tesla_priority_info', 'batt_target_info', 'slot', 'season', 'prio_tesla', 'prio_battery', 'target_95', 'target_100',
			'sim_on', 'sim_off', 'instant_info', 'mode_forecast', 'mode_instant', 'active_info', 'active_on', 'active_off', 'reserve_info', 'reserve_set', 'reserve_auto_info', 'reserve_text', 'reserve_auto_on', 'reserve_auto_off', 'threshold_info', 'threshold_set', 'preview_limits',
			'charge_level', 'charge_level_eff', 'charge_level_why', 'charge_low', 'charge_medium', 'charge_high', 'plan', 'flows',
			'dialog', 'dialog_reply', 'dialog_read', 'dialog_plan', 'day_energy', 'vacation', 'vacation_set', 'limits_max', 'limits_cap', 'limit_set', 'bilan') as $l) {
			$c = $this->getCmd(null, $l);
			$replace['#' . $l . '_id#'] = is_object($c) ? $c->getId() : 0;
			// seules les commandes INFO sont lues : execCmd() sur une commande ACTION l'EXÉCUTE (priorité, simulation, pilotage...)
			$replace['#' . $l . '_val#'] = (is_object($c) && $c->getType() === 'info') ? self::jsStr($c->execCmd()) : '';
		}
		$consumers = array();
		$eqs = self::eqList(true);
		// premier split du groupe global (plus petit id) : c'est lui qui porte la puissance de l'unité extérieure
		$firstGlobal = null;
		foreach ($eqs as $eq) {
			if ($eq->getConfiguration('eqType') === 'clim' && self::climIsGlobal($eq) && ($firstGlobal === null || (int) $eq->getId() < $firstGlobal)) {
				$firstGlobal = (int) $eq->getId();
			}
		}
		// valeur d'une commande INFO seulement (execCmd() sur une action l'exécuterait)
		$info = function ($c) {
			return (is_object($c) && $c->getType() === 'info') ? $c->execCmd() : null;
		};
		$cid = function ($c) {
			return is_object($c) ? $c->getId() : 0;
		};
		foreach ($eqs as $eq) {
			if ($eq->getConfiguration('eqType') === 'manager') {
				continue;
			}
			$p = $eq->getCmd(null, 'power');
			$s = $eq->getCmd(null, 'status');
			$pi = $eq->getCmd(null, 'piloted_info');
			$pon = $eq->getCmd(null, 'pilot_on');
			$poff = $eq->getCmd(null, 'pilot_off');
			$pv = $eq->getCmd(null, 'preview');
			$entry = array(
				'piloted' => ((int) $eq->getConfiguration('piloted', 1) === 1) ? 1 : 0,
				'piloted_id' => is_object($pi) ? $pi->getId() : 0,
				'pilot_on_id' => is_object($pon) ? $pon->getId() : 0,
				'pilot_off_id' => is_object($poff) ? $poff->getId() : 0,
				'eq' => $eq->getId(), 'name' => $eq->getName(), 'type' => $eq->getConfiguration('eqType'),
				'power_id' => is_object($p) ? $p->getId() : 0, 'power' => is_object($p) ? (float) $p->execCmd() : 0,
				'status_id' => is_object($s) ? $s->getId() : 0, 'status' => is_object($s) ? (string) $s->execCmd() : '',
				// commande INFO seulement (execCmd() sur une action l'exécuterait)
				'preview_id' => is_object($pv) ? $pv->getId() : 0, 'preview' => (is_object($pv) && $pv->getType() === 'info') ? (string) $pv->execCmd() : '',
			);
			if ($eq->getConfiguration('eqType') === 'ecs') {
				// sonde de l'eau (commande info d'un autre plugin) : valeur et id pour la mise à jour en direct
				$wc = self::resolveCmd($eq->getConfiguration('cmd_water_temp'));
				$wc = (is_object($wc) && $wc->getType() === 'info') ? $wc : null;
				try {
					$wv = ($wc !== null) ? $info($wc) : null;
				} catch (Throwable $e) {
					$wv = null; // sonde en panne : « eau ? », le widget s'affiche quand même
				}
				// voyant : vert si l'eau est montée à « ok » aujourd'hui, rouge si elle n'a pas atteint « ko » (réglages du ballon)
				$wm = $eq->getCmd(null, 'water_max');
				$mx = $info($wm);
				$cfgT = function ($k, $d) use ($eq) {
					$v = $eq->getConfiguration($k, $d);
					return is_numeric($v) ? (float) $v : (float) $d;
				};
				$entry['ecs'] = array('water' => is_numeric($wv) ? round((float) $wv, 1) : null, 'water_id' => $cid($wc),
					'min' => $cfgT('min_temp', 50),
					'max' => is_numeric($mx) ? (float) $mx : null, 'max_id' => $cid($wm),
					'done' => ((string) cache::byKey('energyManager::ecs_done::' . $eq->getId())->getValue('') === date('Ymd')) ? 1 : 0, 'done_id' => $cid($eq->getCmd(null, 'thermostat_done')),
					'cap' => is_numeric(self::cfg('ecs_cap_' . $eq->getId(), '')) ? (float) self::cfg('ecs_cap_' . $eq->getId(), '') : null, 'cap_id' => $cid($eq->getCmd(null, 'ecs_cap')), 'cap_set_id' => $cid($eq->getCmd(null, 'ecs_cap_set')),
					'live' => (string) $info($eq->getCmd(null, 'ecs_live')), 'live_id' => $cid($eq->getCmd(null, 'ecs_live')));
			}
			if ($eq->getConfiguration('eqType') === 'clim') {
				$global = self::climIsGlobal($eq);
				$mo = $eq->getCmd(null, 'mode_info');
				$sp = $eq->getCmd(null, 'setpoint');
				$rt = $eq->getCmd(null, 'room_temp');
				$mi = $eq->getCmd(null, 'midseason_info');
				$num = function ($v) {
					return (is_numeric($v)) ? (float) $v : null;
				};
				$mid = (string) $info($mi);
				if ($mid !== 'heat' && $mid !== 'cool') {
					$mid = ($eq->getConfiguration('clim_midseason', 'heat') === 'cool') ? 'cool' : 'heat';
				}
				$known = self::cacheJson('energyManager::clim_known::' . $eq->getId());
				$entry['clim'] = array(
					'mode' => (string) $info($mo),
					'setpoint' => (isset($known['setpoint']) && !$known['setpoint']) ? null : $num($info($sp)),
					'room' => (isset($known['room']) && !$known['room']) ? null : $num($info($rt)),
					'group' => $global ? 'global' : 'eq' . $eq->getId(),
					'first' => (!$global || (int) $eq->getId() === $firstGlobal),
					'ext' => (trim((string) $eq->getConfiguration('clim_power_cmd', '')) !== ''), // puissance mesurée à part et répartie : une valeur par clim
					'mid' => $mid,
					'mid_heat_id' => $cid($eq->getCmd(null, 'midseason_heat')), 'mid_cool_id' => $cid($eq->getCmd(null, 'midseason_cool')),
					'mid_id' => $cid($mi), 'mode_id' => $cid($mo), 'setpoint_id' => $cid($sp), 'room_id' => $cid($rt),
				);
			}
			$consumers[] = $entry;
		}
		$consumersJson = json_encode($consumers, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE);
		$replace['#consumers#'] = ($consumersJson === false) ? '[]' : $consumersJson;
		$html = template_replace($replace, getTemplate('core', $version, 'energyManager', 'energyManager'));
		return $this->postToHtml($_version, $html);
	}
}

class energyManagerCmd extends cmd {

	/** Les commandes info ne peuvent pas être supprimées depuis la page de configuration (elles sont recréées à l'enregistrement). */
	public function dontRemoveCmd() {
		return ($this->getType() == 'info');
	}

	public function execute($_options = array()) {
		$eq = $this->getEqLogic();
		$id = $this->getLogicalId();
		$type = $eq->getConfiguration('eqType');

		if ($type === 'manager') {
			switch ($id) {
				case 'prio_tesla':
					config::save('tesla_priority', 'tesla', 'energyManager');
					$eq->checkAndUpdateCmd('tesla_priority_info', 'tesla');
					if (!energyManager::isSimulation()) { energyManager::syncTeslaPriority(); }
					break;
				case 'prio_battery':
					config::save('tesla_priority', 'battery', 'energyManager');
					$eq->checkAndUpdateCmd('tesla_priority_info', 'battery');
					if (!energyManager::isSimulation()) { energyManager::syncTeslaPriority(); }
					break;
				case 'mode_forecast':
					config::save('instant_mode', 0, 'energyManager');
					$eq->checkAndUpdateCmd('instant_info', 0);
					break;
				case 'mode_instant':
					config::save('instant_mode', 1, 'energyManager');
					$eq->checkAndUpdateCmd('instant_info', 1);
					break;
				case 'target_95':
					config::save('batt_target', 95, 'energyManager');
					$eq->checkAndUpdateCmd('batt_target_info', 95);
					break;
				case 'target_100':
					config::save('batt_target', 100, 'energyManager');
					$eq->checkAndUpdateCmd('batt_target_info', 100);
					break;
				case 'charge_low':
				case 'charge_medium':
				case 'charge_high':
					// choix de l'utilisateur : le plugin ne descend jamais en dessous (il peut monter si la réserve de nuit est en danger)
					$lv = substr($id, strlen('charge_'));
					config::save('charge_choice', $lv, 'energyManager');
					$eq->checkAndUpdateCmd('charge_level', $lv);
					break;
				case 'sim_on':
					$wasReal = (!energyManager::isSimulation());
					config::save('simulation', 1, 'energyManager');
					$eq->checkAndUpdateCmd('sim_info', 1);
					if ($wasReal) {
						// plus aucun ordre ne partira : on rend d'abord les limites réduites à leur valeur maximale
						energyManager::restoreLimits('passage en simulation : limite remise à sa valeur maximale');
						energyManager::restoreClims('passage en simulation : consigne d\'origine puis Off');
					}
					break;
				case 'sim_off':
					if (energyManager::isSimulation()) {
						// splits « allumés » seulement en simulation : oubliés, le moteur refera la séquence du matin
						energyManager::purgeSimClims();
					}
					config::save('simulation', 0, 'energyManager');
					$eq->checkAndUpdateCmd('sim_info', 0);
					break;
				case 'threshold_set':
					// valeur non numérique (scénario mal écrit, champ vide) : ignorée, jamais lue comme 0
					if (!isset($_options['slider']) || !is_numeric($_options['slider'])) {
						log::add('energyManager', 'warning', 'Seuil Tesla : valeur illisible « ' . energyManager::logText(isset($_options['slider']) ? $_options['slider'] : '') . ' », réglage inchangé.');
						break;
					}
					$v = max(0, min(100, round((float) $_options['slider'])));
					config::save('battery_threshold', $v, 'energyManager');
					$eq->checkAndUpdateCmd('threshold_info', $v);
					if (!energyManager::isSimulation()) { energyManager::syncTeslaThreshold(); }
					break;
				case 'reserve_set':
					if (!isset($_options['slider']) || !is_numeric($_options['slider'])) {
						log::add('energyManager', 'warning', 'Réserve de nuit : valeur illisible « ' . energyManager::logText(isset($_options['slider']) ? $_options['slider'] : '') . ' », réglage inchangé.');
						break;
					}
					$v = max(0, min(100, round((float) $_options['slider'])));
					config::save('night_reserve', $v, 'energyManager');
					config::save('reserve_auto', 0, 'energyManager'); // un réglage à la main passe en manuel
					$eq->checkAndUpdateCmd('reserve_info', $v);
					$eq->checkAndUpdateCmd('reserve_auto_info', 0);
					break;
				case 'reserve_auto_on':
					config::save('reserve_auto', 1, 'energyManager');
					$eq->checkAndUpdateCmd('reserve_auto_info', 1);
					$eq->checkAndUpdateCmd('reserve_info', energyManager::effectiveReserve());
					break;
				case 'reserve_auto_off':
					config::save('night_reserve', round(energyManager::effectiveReserve()), 'energyManager'); // on garde la valeur du moment
					config::save('reserve_auto', 0, 'energyManager');
					$eq->checkAndUpdateCmd('reserve_auto_info', 0);
					$eq->checkAndUpdateCmd('reserve_info', energyManager::effectiveReserve());
					break;
				case 'active_on':
					config::save('pilot_active', 1, 'energyManager'); // jamais la clé "active" : c'est l'état d'activation du plugin dans Jeedom
					$eq->checkAndUpdateCmd('active_info', 1);
					break;
				case 'active_off':
					config::save('pilot_active', 0, 'energyManager');
					$eq->checkAndUpdateCmd('active_info', 0);
					break;
				case 'vacation_set':
					$vc = energyManagerVacation::command(isset($_options['message']) ? $_options['message'] : '');
					if ($vc === null) {
						log::add('energyManager', 'warning', 'Vacances : valeur illisible « ' . energyManager::logText(isset($_options['message']) ? $_options['message'] : '') . ' » (attendu : AAAA-MM-JJ HH:MM;AAAA-MM-JJ HH:MM ou off).');
						break;
					}
					config::save('vacation', ($vc === 'off') ? '' : $vc, 'energyManager');
					log::add('energyManager', 'info', ($vc === 'off') ? 'Vacances annulées.' : 'Vacances enregistrées : ' . energyManagerVacation::label(energyManagerVacation::parse($vc)) . '.');
					energyManager::vacationStep(time()); // effet immédiat (équipements au rouge ou retour au vert) sans attendre le prochain cycle
					break;
				case 'dialog_reply':
					$reply = energyManagerDialog::parseReply(isset($_options['message']) ? $_options['message'] : '');
					if ($reply === null) {
						log::add('energyManager', 'warning', 'Réponse illisible : « ' . energyManager::logText(isset($_options['message']) ? $_options['message'] : '') . ' » (attendu : numéro;OUI ou numéro;NON).');
						break;
					}
					energyManager::dialogInbox('answer', array($reply[0], $reply[1], time()));
					break;
				case 'limit_set':
					$lp = explode(';', isset($_options['message']) ? (string) $_options['message'] : '');
					energyManager::setLimitCap(trim($lp[0]), isset($lp[1]) ? trim($lp[1]) : '');
					break;
				case 'dialog_plan':
					energyManager::renewDailyPlan();
					break;
				case 'dialog_read':
					energyManager::dialogInbox('read', time());
					break;
				case 'ecs_answer':
					$answer = isset($_options['answer']) ? $_options['answer'] : (isset($_options['message']) ? $_options['message'] : '');
					if (stripos((string) $answer, 'oui') === 0) {
						foreach (eqLogic::byType('energyManager', true) as $e) {
							if ($e->getConfiguration('eqType') === 'ecs') {
								cache::set('energyManager::ecs_force::' . $e->getId(), date('Ymd'));
							}
						}
						log::add('energyManager', 'info', 'Complément EDF du ballon validé par l\'utilisateur.');
					}
					break;
			}
			return;
		}

		if ($id === 'pilot_on' && $type === 'clim') {
			energyManager::climCheckEngage($eq); // refus (exception) si l'ESP est hors ligne ou si des commandes manquent
		}
		if ($id === 'pilot_on' || $id === 'pilot_off') {
			$eq->setConfiguration('piloted', ($id === 'pilot_on') ? 1 : 0);
			$eq->save(true);
			$eq->checkAndUpdateCmd('piloted_info', ($id === 'pilot_on') ? 1 : 0);
			if ($id === 'pilot_off') {
				energyManager::releaseEquipment($eq);
			} else {
				energyManager::engageEquipment($eq);
			}
			return;
		}
		if ($id === 'ecs_cap_set') {
			energyManager::setEcsCap($eq->getId(), isset($_options['message']) ? (string) $_options['message'] : '');
			return;
		}
		if ($id === 'force_edf') {
			cache::set('energyManager::ecs_force::' . $eq->getId(), date('Ymd'));
			return;
		}
		if ($type === 'tesla') {
			// teslasmartcharge : set_mode attend select = Solaire | Stand-By | Non actif
			$map = array('mode_solar' => 'Solaire', 'mode_inactive' => 'Non actif');
			if (isset($map[$id])) {
				$target = energyManager::resolveCmd($eq->getConfiguration('cmd_set_mode'));
				if ($target === null) {
					throw new Exception(__('Commande set_mode de teslasmartcharge non configurée', __FILE__));
				}
				if (energyManager::isSimulation()) {
					log::add('energyManager', 'info', '[SIMULATION] Ordre non envoyé : ' . $eq->getName() . ' → mode ' . $map[$id] . ' : bouton de l\'équipement');
					return;
				}
				$target->execCmd(array('select' => $map[$id]));
				$eq->checkAndUpdateCmd('mode_info', $map[$id]);
				log::add('energyManager', 'info', 'Ordre : ' . $eq->getName() . ' → mode ' . $map[$id] . ' : bouton de l\'équipement');
			}
			return;
		}
		if ($type === 'clim') {
			$this->executeClim($eq, $id, $_options);
			return;
		}
		$modes = array('mode_auto' => 'auto', 'mode_on' => 'on', 'mode_off' => 'off');
		if (isset($modes[$id])) {
			$eq->setConfiguration('mode', $modes[$id]);
			$eq->save(true);
			$eq->checkAndUpdateCmd('mode_info', $modes[$id]);
		}
	}

	/** Commandes propres à une clim : confort ++ (0 à 10 °C) et mode de mi-saison (aussi sur les autres clims du groupe global). */
	private function executeClim($_eq, $_id, $_options) {
		if ($_id === 'comfort_set') {
			$v = isset($_options['slider']) && is_numeric($_options['slider']) ? (float) $_options['slider'] : (float) $_eq->getConfiguration('clim_comfort', 5);
			$v = energyManagerClim::bound($v, 0, 10);
			$_eq->setConfiguration('clim_comfort', $v);
			$_eq->save(true);
			$_eq->checkAndUpdateCmd('comfort_info', $v);
			return;
		}
		if ($_id !== 'midseason_heat' && $_id !== 'midseason_cool') {
			return;
		}
		$v = ($_id === 'midseason_cool') ? 'cool' : 'heat';
		$targets = array($_eq);
		if (energyManager::climIsGlobal($_eq)) {
			// groupe global : une seule unité extérieure, donc un seul mode pour tous ses splits
			foreach (eqLogic::byType('energyManager') as $o) {
				if ($o->getId() != $_eq->getId() && $o->getConfiguration('eqType') === 'clim' && energyManager::climIsGlobal($o)) {
					$targets[] = $o;
				}
			}
		}
		foreach ($targets as $t) {
			$t->setConfiguration('clim_midseason', $v);
			$t->save(true);
			$t->checkAndUpdateCmd('midseason_info', $v);
		}
	}
}
