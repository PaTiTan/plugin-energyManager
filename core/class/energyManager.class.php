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

	/* ************************** Configuration ************************* */

	/** Mémo de la configuration du plugin, valable le temps d'un cycle (une seule requête au lieu d'une par paramètre). */
	protected static $_cfgMemo = null; // « _ » obligatoire : sinon Jeedom (DB::save) en fait une colonne MySQL de eqLogic
	/** Mémo de la liste des équipements du plugin, valable le temps d'un cycle (sinon chaque étape relit toute la table en base). */
	protected static $_eqMemo = array();
	/** Mémo des commandes résolues (forme humaine => objet ou null), valable le temps d'un cycle. */
	protected static $_cmdMemo = array();

	/** Équipements du plugin : lus une seule fois par cycle ; hors cycle, toujours relus (rien de périmé). */
	protected static function eqList($_onlyEnable = false) {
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
	protected static $_guardFails = array();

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

	/** Dernière valeur envoyée à un équipement de limite (repli quand le retour d'information n'est pas configuré). */
	protected static function lastSent($_name, $_default) {
		$v = cache::byKey('energyManager::last_sent::' . $_name)->getValue('');
		return is_numeric($v) ? (float) $v : (float) $_default;
	}

	/** Unité de la commande d'une limite : la charge du Victron peut être en A (registre DVCC 2705), les autres sont en W. */
	protected static function limitUnit($_name) {
		return ($_name === 'charge' && (string) self::cfg('charge_unit', 'A') === 'A') ? 'A' : 'W';
	}

	/** Retour d'une limite ramené en W (null s'il est hors de la plage possible). */
	protected static function fbWatts($_name, $_value, $_max) {
		return energyManagerEngine::limitFbWatts($_value, self::limitUnit($_name), self::cfgNum('charge_volt', 52.6), $_max);
	}

	/** Heure lisible (HH:MM:SS) d'un timestamp, pour les journaux. */
	protected static function hms($_ts) {
		return date('H:i:s', (int) $_ts);
	}

	/**
	 * Trace d'une commande info pour les journaux : nom, valeur, date de la valeur et date du dernier relevé.
	 * Exemple : #[Objet][Équipement][Commande]# = 0 (valeur du JJ/MM hh:mm:ss, relevée à hh:mm:ss)
	 */
	protected static function cmdTrace($_human) {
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
	protected static function cacheJson($_key) {
		$v = cache::byKey($_key)->getValue('');
		if (is_array($v)) {
			return $v;
		}
		$d = json_decode((string) $v, true);
		return is_array($d) ? $d : array();
	}

	/**
	 * Un cycle complet : lire, décider, appliquer (sauf simulation), alerter. Son code est dans energyManagerCycle,
	 * chargé à la demande : seul le démon (et le simulateur) le lit, pas les requêtes web.
	 * @param bool $_dry true : ne rien envoyer (utilisé par le simulateur côté serveur)
	 */
	public static function runCycle($_dry = false) {
		return energyManagerCycle::runCycle($_dry);
	}

	/**
	 * Dossiers du plugin exclus des sauvegardes de Jeedom : le journal détaillé (plusieurs dizaines de Mo) gonflerait chaque
	 * sauvegarde et la sauvegarde en ligne ; il est déjà envoyé vers GitHub.
	 * @return string[]
	 */
	public static function backupExclude() {
		return array('data/journal');
	}

	/** Tâche Jeedom du journal détaillé (hh:05) : rangement des fichiers et envoi vers GitHub, hors du démon. */
	public static function journalTask($_options = null) {
		energyManagerAudit::task(time());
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
			try {
				energyManagerAudit::writeEvent(time(), 'erreur_cycle', array('m' => $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')'));
			} catch (Throwable $e3) {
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

	/* ************************** Vacances ********************* */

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
		$st = self::cacheJson('energyManager::solar_k');
		$r = self::eveningFor($now);
		$day = date('Ymd', $now);
		if ((string) cache::byKey('energyManager::evening_log')->getValue('') !== $day) {
			cache::set('energyManager::evening_log', $day);
			log::add('energyManager', 'info', 'Heure du soir : ' . sprintf('%dh%02d', intdiv($r['min'], 60), $r['min'] % 60)
				. ($r['why'] === '' ? ' (le ciel clair passe sous le talon de ' . round(self::cfgNum('talon', 400)) . ' W, production de référence ' . round((float) energyManagerSolar::kValue($st, null)) . ' W)'
					: ' (valeur de repli : ' . $r['why'] . ')'));
		}
		return $r['min'];
	}

	/** Soir calculé pour le jour de l'horodatage $_ts (même calcul qu'eveningMinute) : array min, why. */
	protected static function eveningFor($_ts) {
		return energyManagerSolar::evening(array(
			'lat' => self::jeedomCoord('info::latitude'), 'lon' => self::jeedomCoord('info::longitude'),
			'ts' => $_ts, 'tz' => (int) round((int) date('Z', $_ts) / 60),
			'k' => energyManagerSolar::kValue(self::cacheJson('energyManager::solar_k'), null), 'talon' => self::cfgNum('talon', 400),
			'fallback' => (int) round(self::cfgNum('evening_hour', 19) * 60),
		));
	}

	/** Latitude ou longitude saisie dans la configuration de Jeedom ; null si absente. */
	protected static function jeedomCoord($_key) {
		$v = config::byKey($_key);
		return (is_numeric($v) && abs((float) $v) > 0.0001) ? (float) $v : null;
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
	protected static function capped($_name, $_value) {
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
			'grey_floor' => max(0, min(100, self::cfgNum('grey_floor', 35))),
		);
	}

	/**
	 * Réglage numérique d'un équipement : défaut si vide, illisible ou hors de [min ; max] (jamais 0 par erreur de saisie).
	 */
	protected static function eqNum($_eq, $_key, $_default, $_min = null, $_max = null) {
		$v = $_eq->getConfiguration($_key, '');
		if (!is_numeric($v) || ($_min !== null && (float) $v < $_min) || ($_max !== null && (float) $v > $_max)) {
			return (float) $_default;
		}
		return (float) $v;
	}

	/** Valeur numérique de la configuration ; défaut si vide ou illisible. */
	protected static function cfgNum($_key, $_default) {
		$v = self::cfg($_key, $_default);
		return is_numeric($v) ? (float) $v : (float) $_default;
	}

	/** Rendement aller-retour de la batterie utilisé : médiane mesurée (3 jours au moins) ou réglage. */
	public static function battEff() {
		return energyManagerEngine::battEffEffective(energyManagerEngine::battEffParse((string) self::cfg('batt_eff_history', '')), self::cfg('batt_eff', 85));
	}

	/* ************************* Fenêtre de dialogue (v0.18) ************************* */

	/** Clic du widget (« Dialogue lu », « Répondre ») mis en file : le démon l'applique au cycle suivant (une seule écriture du magasin). */
	public static function dialogInbox($_kind, $_value) {
		self::dialogLocked(function () use ($_kind, $_value) {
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
		});
	}

	/**
	 * Relève de la file par le démon : lue et vidée d'un seul tenant, sous le même verrou que les clics.
	 * File vide : pas de verrou (un clic arrivé juste après est relevé au cycle suivant).
	 */
	protected static function dialogTake() {
		if (count(self::cacheJson('energyManager::dialog_in')) === 0) {
			return array();
		}
		return self::dialogLocked(function () {
			$in = self::cacheJson('energyManager::dialog_in');
			if (count($in) > 0) {
				cache::set('energyManager::dialog_in', '');
			}
			return $in;
		});
	}

	/** Dernier avertissement « verrou impossible » (une ligne toutes les 10 minutes au plus par processus). */
	protected static $_dialogLockWarnAt = 0;

	/**
	 * Exécute $_fn sous un verrou court (fichier, flock) : le cache de Jeedom n'a aucune opération atomique, donc un clic arrivé entre
	 * la lecture et le vidage de la file par le démon, ou deux clics presque simultanés, se perdaient. Le verrou lie les processus de la
	 * machine (requêtes web, démon) et le système le libère si l'un d'eux meurt. Attente d'une seconde au plus ; verrou impossible
	 * (dossier temporaire inutilisable, système de fichiers sans verrou) : on travaille comme avant plutôt que de bloquer le dialogue.
	 */
	protected static function dialogLocked($_fn) {
		try {
			$dir = jeedom::getTmpFolder('energyManager');
		} catch (Throwable $e) {
			$dir = sys_get_temp_dir(); // le cœur de Jeedom n'offre pas (ou plus) cette méthode
		}
		$file = $dir . '/dialog.lock';
		$h = false;
		if (is_dir($dir) && (file_exists($file) ? is_writable($file) : is_writable($dir))) {
			$h = fopen($file, 'c');
		}
		$locked = false;
		if (is_resource($h)) {
			$tries = 0;
			while (!($locked = flock($h, LOCK_EX | LOCK_NB)) && ++$tries < 50) {
				usleep(20000);
			}
		}
		if (!$locked && time() - self::$_dialogLockWarnAt >= 600) {
			self::$_dialogLockWarnAt = time();
			log::add('energyManager', 'warning', 'Dialogue : verrou de la file impossible (' . (is_resource($h) ? 'occupé depuis plus d\'une seconde' : 'dossier temporaire ' . $dir . ' inutilisable')
				. '), la file est lue sans verrou : un clic simultané pourrait se perdre.');
		}
		try {
			return $_fn();
		} finally {
			if (is_resource($h)) {
				if ($locked) {
					flock($h, LOCK_UN);
				}
				fclose($h);
			}
		}
	}

	/**
	 * « Nouveau plan du jour » : le plan est recalculé au prochain cycle (sans attendre ses 15 min), puis un nouveau message
	 * « plan du jour » est publié (voir dialogStep). Le moteur n'est pas touché.
	 */
	public static function renewDailyPlan() {
		cache::set('energyManager::plan_renew', time());
		log::add('energyManager', 'info', 'Nouveau plan du jour demandé : recalcul au prochain cycle.');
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
				'is_on' => $isOn, 'has_state' => ($st !== null), 'power_real' => $power,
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
	 * Remise en état d'un split gardé dans clim_hold (voyant rouge, ESP en ligne, commandes présentes) :
	 * si le plugin l'avait allumé avec un ordre réellement exécuté et hors simulation, consigne d'origine puis Off.
	 * La clé est vidée après une remise en état réussie, ou quand il n'y a rien à remettre en état (en simulation :
	 * journal seulement). Après un échec elle est gardée (nouvel essai au cycle suivant). Ne lève jamais d'exception.
	 * @return bool true si la consigne d'origine et l'Off ont été envoyés
	 */
	protected static function climHoldRestore($_eq, $_simulation) {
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
				if (isset($stat['avg']) && is_numeric($stat['avg'])) {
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

	/* ***************************** Ballon ECS ********************************** */

	/** Met un message de ballon en attente : le dialogue le publie au prochain cycle (onglet Messages). */
	protected static function ecsEvent($_subject, $_text, $_now) {
		$q = self::cacheJson('energyManager::ecs_events');
		$q[] = array('s' => (string) $_subject, 'x' => (string) $_text, 't' => (int) $_now);
		cache::set('energyManager::ecs_events', json_encode(array_slice($q, -20)));
	}

	/* ************************** Application des ordres ********************* */

	protected static function describeAction(array $a) {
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
	protected static function applyAction(array $a, $_now) {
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

	/* ******************************* Alertes ********************************** */

	/** Envoie une alerte en boucle (toutes les "alert_repeat" secondes) tant qu'elle persiste. */
	protected static function sendAlert($_key, $_level, $_message, $_now) {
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

	/** Commandes de l'équipement par logicalId, lues en une seule requête à la première recherche, pour la durée de vie de l'objet. */
	private $_cmdByLid = null;

	/**
	 * Recherche d'une commande par logicalId : toutes les commandes de l'équipement sont lues d'un coup (une requête au lieu
	 * d'une par commande ; le cycle en publie une soixantaine). Une commande absente du lot (créée depuis) est cherchée
	 * normalement ; les autres formes de recherche passent par Jeedom sans changement.
	 */
	public function getCmd($_type = null, $_logicalId = null, $_visible = null, $_multiple = false) {
		if ($_logicalId === null || $_visible !== null || $_multiple || (int) $this->getId() <= 0) {
			return parent::getCmd($_type, $_logicalId, $_visible, $_multiple);
		}
		if ($this->_cmdByLid === null) {
			$this->_cmdByLid = array();
			foreach ((array) cmd::byEqLogicId($this->getId()) as $c) {
				if (is_object($c)) {
					$c->setEqLogic($this);
					$this->_cmdByLid[(string) $c->getLogicalId()][] = $c;
				}
			}
		}
		if (isset($this->_cmdByLid[$_logicalId])) {
			foreach ($this->_cmdByLid[$_logicalId] as $c) {
				if ($_type === null || $c->getType() === $_type) {
					return $c;
				}
			}
		}
		return parent::getCmd($_type, $_logicalId, $_visible, $_multiple);
	}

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
		$this->_cmdByLid = null; // équipement enregistré : ses commandes sont relues à la prochaine recherche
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
				$this->_cmdByLid = null; // lot des commandes relu à la prochaine recherche
			}
			$this->createCmd('mode_inactive', 'Non actif', 'action', 'other');
		} elseif ($type === 'clim') {
			// pas de Mode auto / Forcé ON / Inactif : une clim suit sa journée (voyant vert) ou est laissée à la main (voyant rouge)
			foreach (array('mode_auto', 'mode_on', 'mode_off') as $lid) {
				$old = $this->getCmd(null, $lid);
				if (is_object($old)) {
					$old->remove();
					$this->_cmdByLid = null; // lot des commandes relu à la prochaine recherche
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
		// commandes sources des mesures (production, réseau, batterie, SOC, maison) : le widget s'y abonne pour afficher les valeurs en direct,
		// sans attendre le cycle du démon ; 0 = non configurée ou introuvable (pas d'abonnement)
		foreach (array('pv', 'grid', 'batt', 'soc', 'house') as $k) {
			$src = self::resolveCmd(self::cfg('cmd_' . $k));
			$replace['#' . $k . '_src_id#'] = (is_object($src) && $src->getType() === 'info') ? (int) $src->getId() : 0;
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
		try {
			energyManagerAudit::userEvent($eq, (string) $id, is_array($_options) ? $_options : array()); // journal détaillé : qui a changé quoi
		} catch (Throwable $e) {
		}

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
