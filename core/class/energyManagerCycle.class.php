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
 * Cycle de pilotage du plugin, exécuté par le démon : lire les mesures, décider, appliquer, publier, apprendre.
 * Chargé à la demande (chargeur de energyManager.class.php) : une requête web (widget, clic, page de configuration) ne lit pas ce code.
 * Classe purement statique, jamais instanciée : elle prolonge energyManager pour en partager la configuration du cycle
 * et les outils (méthodes et propriétés protégées).
 */
class energyManagerCycle extends energyManager {

	/** Étapes protégées (guard) en échec pendant le cycle en cours : écrites dans la ligne du journal détaillé. */
	private static $_cycleKo = array();
	/** Mesure manquante : durée (s) pendant laquelle sa dernière valeur lue la remplace. */
	const BRIDGE_S = 30;
	/** Dernière valeur lue de chaque mesure (clé de configuration => v, t), gardée d'un cycle à l'autre par le démon. */
	private static $_lastGood = array();
	/** Âge (s) des mesures du cycle, et clés des mesures reprises de leur dernière valeur. */
	private static $_ages = array();
	private static $_bridged = array();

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
			self::$_cycleKo[] = $_label;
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

	/** Mesure numérique du plugin (clé de configuration) ; null si absente ou non numérique. */
	private static function measure($_key, &$_stale, $_staleAge) {
		$r = self::readCmd(self::cfg($_key));
		$name = substr((string) $_key, 4);
		self::$_ages[$name] = ($r === null) ? null : (int) $r['age'];
		if ($r === null || !is_numeric($r['value'])) {
			// une lecture manquante (relevé vide pendant une seconde) ne vaut pas une panne : dernière valeur reprise 30 s au plus
			$g = isset(self::$_lastGood[$_key]) ? self::$_lastGood[$_key] : null;
			if ($g !== null && (time() - (int) $g['t']) <= self::BRIDGE_S) {
				self::$_bridged[] = $_key;
				return (float) $g['v'];
			}
			$_stale[] = $_key;
			return null;
		}
		self::$_lastGood[$_key] = array('v' => (float) $r['value'], 't' => time());
		if ($_staleAge > 0 && $r['age'] > $_staleAge) {
			$_stale[] = $_key . ' (' . $r['age'] . ' s)';
		}
		return (float) $r['value'];
	}

	/**
	 * Un cycle complet : lire, décider, appliquer (sauf simulation), alerter.
	 * @param bool $_dry true : ne rien envoyer (utilisé par le simulateur côté serveur)
	 */
	public static function runCycle($_dry = false) {
		$t0 = microtime(true);
		self::$_cycleKo = array();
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
			self::$_ages = array();
			self::$_bridged = array();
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
			$state['ages'] = self::$_ages;       // journal : âge de chaque mesure (elles ne sont pas relevées au même instant)
			$state['bridged'] = self::$_bridged; // journal : mesures manquantes reprises de leur dernière valeur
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
			$state['forecast_raw'] = $fc; // journal : prévision brute, avant étalonnage
			$hoursRows = array();
			self::guard('Soleil heure par heure', function () use ($state, $now, $fc, &$hoursRows) {
				$hoursRows = self::learnSunHours($state, $now, $fc);
			});
			self::guard('Position du soleil', function () use (&$state, $now) {
				$state['sun'] = self::sunNow($state, $now);
			});
			// v0.21 : bilan du jour et prudence apprise (le soleil réellement atteint remplace le scénario pessimiste de Solcast)
			$prudence = null;
			self::guard('Bilan', function () use ($state, $now, $active, $simulation, &$fc, &$prudence, $hoursRows) {
				$prudence = self::recordBilan($state, $now, !$active ? 'D' : ($simulation ? 'S' : 'R'), $fc, $hoursRows);
				if ($prudence['ratio'] !== null) {
					$fc = energyManagerBilan::applyRatio($fc, $prudence['ratio']);
				}
				// v0.30.3 : prévision normale étalonnée sur le soleil réellement atteint (le bilan garde la prévision brute)
				// v0.31.0 : heure par heure dès 5 jours mesurés (une ombre l'après-midi ne pénalise plus le matin)
				if (isset($prudence['hours']['k'])) {
					$fc = energyManagerBilan::applyHours($fc, $prudence['hours']['k'], $prudence['calib']['k']);
				} elseif (isset($prudence['calib']['k'])) {
					$fc = energyManagerBilan::applyCalib($fc, $prudence['calib']['k']);
				}
			});
			$state['prudence'] = (is_array($prudence) && $prudence['ratio'] !== null) ? $prudence['text'] : null;
			// v0.31.1 : la suite de la journée est recalée sur le soleil déjà mesuré depuis ce matin
			$state['forecast_rebase'] = null;
			self::guard('Prévision recalée', function () use (&$state, &$fc, $now) {
				$rb = energyManagerBilan::rebase($fc, self::cacheJson('energyManager::sun_hours'), $now);
				$fc = $rb['fc'];
				$state['forecast_rebase'] = ($rb['x'] === null) ? null : round($rb['x'], 2);
				if ($rb['x'] !== null && abs($rb['x'] - 1) >= 0.1 && (int) date('G', $now) < 18) {
					$state['prudence'] = trim((string) $state['prudence'] . ' Prévision ' . ($rb['x'] > 1 ? 'relevée' : 'baissée') . ' de ' . round(abs($rb['x'] - 1) * 100) . ' % d\'après le soleil de ce matin.');
				}
			});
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
				if (!$_dry) {
					self::journal($state, $result, $t0, $simulation, false, array());
				}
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
			// suivi des ordres marche / arrêt : répétitions espacées, relais qui n'obéit pas, changement venu d'ailleurs
			$hold = array();
			if (!$simulation) {
				self::guard('Suivi des ordres', function () use ($state, $result, $now, &$hold) {
					$hold = self::watchOrders($state['equips'], $result['actions'], $now);
				});
			}
			$sent = array(); // sort de chaque ordre, pour le journal détaillé : simule, repete, envoye, attente, echec
			foreach ($result['actions'] as $ai => $a) {
				if ($simulation && $a['type'] === 'tesla_mode') {
					$sk = 'energyManager::tesla_sim_logged::' . $a['id'];
					if ((int) cache::byKey($sk)->getValue(0) === 1) {
						$sent[$ai] = 'repete';
						continue;
					}
					cache::set($sk, 1);
				}
				$line = self::describeAction($a);
				if ($simulation) {
					$sig = md5($a['type'] . '|' . (isset($a['id']) ? $a['id'] : '') . '|' . (isset($a['cmd']) ? $a['cmd'] : '') . '|' . (isset($a['value']) ? $a['value'] : ''));
					if (isset($simlog[$sig])) {
						$sent[$ai] = 'repete';
						continue;
					}
					$simlog[$sig] = $now;
				}
				if ($simulation) {
					log::add('energyManager', 'info', '[SIMULATION] Ordre non envoyé : ' . $line);
					$sent[$ai] = 'simule';
				} elseif (isset($hold[$ai])) {
					$sent[$ai] = 'attente'; // même ordre déjà envoyé, pas encore obéi : prochain essai plus tard
				} else {
					try {
						$sent[$ai] = (self::applyAction($a, $now) === false) ? 'echec' : 'envoye';
					} catch (Throwable $e) {
						$sent[$ai] = 'echec';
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
			self::guard('Alertes', function () use (&$result, $now) {
				$result['alerts'] = self::handleAlerts($result['alerts'], $now);
			});
			self::guard('Aperçu', function () use ($state, $result, $simulation) {
				self::runPreview($state, $result['mem'], true, $simulation);
			});
			if (!$_dry) {
				self::journal($state, $result, $t0, $simulation, true, $sent);
			}
			return $result;
		} finally {
			self::$_cfgMemo = null;
		self::$_eqMemo = array();
		self::$_cmdMemo = array();
		}
	}

	/**
	 * Journal détaillé : la ligne du cycle (tout ce que le moteur a vu et produit), en dernière étape protégée.
	 * @param array<string, mixed> $_state
	 * @param array<string, mixed> $_result
	 * @param array<int|string, string> $_sent sort de chaque ordre, indexé comme $_result['actions']
	 */
	private static function journal(array $_state, array $_result, $_t0, $_simulation, $_active, array $_sent) {
		self::guard('Journal', function () use ($_state, $_result, $_t0, $_simulation, $_active, $_sent) {
			$sent = array();
			foreach (array_keys(isset($_result['actions']) && is_array($_result['actions']) ? $_result['actions'] : array()) as $k) {
				$sent[] = isset($_sent[$k]) ? $_sent[$k] : '';
			}
			energyManagerAudit::writeCycle($_state, $_result, array(
				'ms' => (int) round((microtime(true) - $_t0) * 1000), 'sim' => $_simulation, 'active' => $_active, 'sent' => $sent,
				'ko' => self::$_cycleKo, 'charge_choice' => (string) self::cfg('charge_choice', 'high'),
			));
		});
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
		$eveByDay = null; // soir de chaque jour de la période (calculé une fois, seulement s'il y a une clim)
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
			if ($type === 'clim') {
				// une clim n'est retirée que pendant les heures où le plugin la pilote ; le reste (soirée, nuit d'été) fait partie des habitudes
				if ($eveByDay === null) {
					$eveByDay = array();
					for ($d = $from; $d < $todayStart; $d += 86400) {
						$eveByDay[date('Ymd', $d)] = (int) self::eveningFor($d + 43200)['min'];
					}
				}
				$hourlyEq = energyManagerHabits::pilotedHours($hourlyEq, 360, $eveByDay, (int) self::eveningMinute());
			}
			$others[] = $hourlyEq;
			$detail[] = '« ' . $eq->getName() . ' » ' . self::describeHourly(end($others), $weeks) . ' (' . $cmd->getHumanName() . ')' . ($type === 'clim' ? ' heures pilotées seulement' : '');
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
	private static function recordBilan(array $_state, $_now, $_mode, array $_fc, array $_hours = array()) {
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
		$pr['calib'] = energyManagerBilan::calib($rows, $_now);
		$pr['hours'] = energyManagerBilan::hoursRatio($_hours, $_now, $pr['calib']['k']);
		if (is_object($main) && ($closedNow || $_now - (int) cache::byKey('energyManager::bilan_pub')->getValue(0) >= 300)) {
			$sum = energyManagerBilan::summary($rows, $st['d'], $_now, self::cfgNum('batt_kwh', 16));
			$sum['prudence'] = $pr;
			if ($pr['hours']['k'] !== null) {
				$sum['prudence']['calib']['text'] = $pr['hours']['text']; // l'onglet Bilan montre l'étalonnage réellement appliqué
			}
			unset($sum['prudence']['hours']);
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
			$r['h'][$hh] = array(0, 0, 0, 0, 0, 0, 0, 0);
		}
		// v0.18 : achat EDF, renvoi au réseau (W·s) et durée mesurée du réseau ; une heure enregistrée avant la mise à jour est complétée
		// v0.29 : décharge de la batterie (W·s) et durée mesurée de la batterie, pour le découpage par source du graphique
		$r['h'][$hh] = array_pad($r['h'][$hh], 8, 0);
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
		if ($dt > 0 && is_numeric($_state['batt'])) {
			$r['h'][$hh][6] += max(0, -(float) $_state['batt']) * $dt;
			$r['h'][$hh][7] += $dt;
		}
		if (!isset($r['soc'][$hh]) && is_numeric($_state['soc'])) {
			$r['soc'][$hh] = round((float) $_state['soc'], 1);
		}
		cache::set('energyManager::real', json_encode($r));
	}

	/** Heure (minutes du jour) lue sur une commande info de la configuration (lever ou coucher du soleil) ; null si absente ou illisible. */
	private static function sunMinute($_key, $_ts) {
		$h = trim((string) self::cfg($_key, ''));
		if ($h === '') {
			return null;
		}
		$c = self::resolveCmd($h);
		if (!is_object($c) || $c->getType() !== 'info') {
			return null;
		}
		$r = self::readCmdObj($c);
		return ($r === null) ? null : energyManagerSolar::clockMinute($r['value'], (int) round((int) date('Z', $_ts) / 60));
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
				'tomorrow' => ($learned !== null) ? $learned : (float) $cfg['ecs_liters'] * 1.163 * 10 / 1000,
				'loan' => (isset($e['loan_cap']) && is_numeric($e['loan_cap'])) ? (float) $e['loan_cap'] : 0.0); // prêt manuel (curseur de la case)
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
			'grey_morning' => 360, 'grey_margin' => 5, 'grey_floor' => (float) $cfg['grey_floor'], 'evening' => (int) $cfg['evening'],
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
		// lever et coucher (commandes de la configuration) : les mêmes pour demain ; incohérents ou absents : ciel uni
		$rise = self::sunMinute('cmd_sunrise', $_now);
		$set = self::sunMinute('cmd_sunset', $_now);
		if ($rise === null || $set === null || $rise >= $set) {
			$rise = null;
			$set = null;
		}
		foreach (array(0, 1) as $dd) {
			$plan['days'][$dd]['rise'] = $rise;
			$plan['days'][$dd]['set'] = $set;
		}
		$sm = energyManagerPlan::summary($plan, array('weekday_today' => $wd, 'weekday_tomorrow' => ($wd + 1) % 7, 'habits' => self::habitsState()['state'],
			'sun_n' => array($sunTodayN === null ? null : array_sum($sunTodayN), $sunTomorrowN === null ? null : array_sum($sunTomorrowN)),
			'sun_why' => self::cacheJson('energyManager::solcast_why'), 'prudence' => isset($_state['prudence']) ? $_state['prudence'] : null));
		$plan['days'][0]['text'] = $sm['today'];
		$plan['days'][1]['text'] = $sm['tomorrow'];
		// journée réelle : moyennes horaires (kW = kWh de l'heure) et SOC au début de chaque heure
		$r = self::cacheJson('energyManager::real');
		$real = array('sun' => array(), 'cons' => array(), 'soc' => array(), 'edf' => array(), 'bat' => array());
		$nowH = intdiv($minute, 60);
		if (isset($r['day']) && $r['day'] === date('Ymd', $_now)) {
			for ($h = 0; $h <= $nowH; $h++) {
				$c = isset($r['h'][(string) $h]) ? $r['h'][(string) $h] : null;
				$real['sun'][] = ($c !== null && $c[2] > 0) ? round($c[0] / $c[2] / 1000, 3) : null;
				$real['cons'][] = ($c !== null && $c[2] > 0) ? round($c[1] / $c[2] / 1000, 3) : null;
				$real['soc'][] = isset($r['soc'][(string) $h]) ? (float) $r['soc'][(string) $h] : null;
				// achat EDF et décharge de la batterie mesurés (kW moyens sur le temps mesuré) ; null si l'heure n'a pas été mesurée
				$real['edf'][] = ($c !== null && isset($c[5]) && $c[5] > 0) ? round($c[3] / $c[5] / 1000, 3) : null;
				$real['bat'][] = ($c !== null && isset($c[7]) && $c[7] > 0) ? round($c[6] / $c[7] / 1000, 3) : null;
			}
		}
		$json = array('v' => 1, 'at' => date('H:i', $_now), 'now_h' => round($minute / 60, 2), 'reserve' => round($reserve), 'hc' => $hc,
			'days' => $plan['days'], 'soc_now' => $plan['soc_now'], 'real' => $real, 'line1' => $sm['line1'], 'line2' => $sm['line2'], 'night' => $night);
		$main->checkAndUpdateCmd('plan', json_encode($json, JSON_UNESCAPED_UNICODE));
		$main->checkAndUpdateCmd('habits_text', self::habitsText());
		cache::set('energyManager::plan_at', $_now);
		cache::set('energyManager::plan_fp', $fp);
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
		$in = self::dialogTake();
		if (count($in) > 0) {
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
				'reserve' => (float) $cfg['night_reserve'], 'grey_floor' => (float) $cfg['grey_floor'],
				'inv_edf' => strpos(isset($info['inv_why']) ? (string) $info['inv_why'] : '', 'chauffe EDF') === 0,
				'inv_loan' => (isset($info['inv_why']) && preg_match('/^prêt manuel au ballon : onduleur limité à (\d+) W/u', (string) $info['inv_why'], $lm)) ? (int) $lm[1] : 0,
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
					$done[] = ((float) $_state['cfg']['grey_floor'] < 100) ? 'période grise (la batterie se garde en dessous de ' . round((float) $_state['cfg']['grey_floor']) . ' %)' : 'période grise (la batterie ne se décharge plus)';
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
			if (isset($e['mode_read'])) {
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
			if (isset($e['mode_read'])) {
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
		$t2 = array('kwh' => null, 'low_kwh' => null); // J+2 (totaux seulement) : le lendemain quand la prévision date d'hier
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
			if ($name === 'prévision j+2' || $name === 'prévision j+2 avec plus de nuages') {
				try {
					$v2 = $cmd->execCmd();
				} catch (Throwable $e) {
					continue;
				}
				$t2[($name === 'prévision j+2') ? 'kwh' : 'low_kwh'] = is_numeric($v2) ? (float) $v2 / 1000 : null;
				continue;
			}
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
			. (($t2['kwh'] === null) ? '' : ', J+2 ' . round($t2['kwh'], 1) . ' kWh')
			. ($fetchError ? ', erreur de récupération signalée' : '');
		$shift = energyManagerEngine::solcastShift($age, time());
		if ($shift === null) {
			return self::solcastNone($none, 'prévision récupérée le ' . date('d/m H:i', (int) $age) . ' (plus de 1 jour) ; ' . $seen);
		}
		$spreadToday = false;
		if ($shift === 1) {
			// récupérée hier (Solcast n'a pas été rafraîchi depuis minuit) : son J+1 est la prévision d'aujourd'hui, son J+2 celle de demain.
			// Le plugin Solcast ne donne pas d'heures pour J+1 : le total J+1 est réparti selon la forme horaire d'hier, exactement
			// comme « demain » l'était juste avant minuit (sinon le jour n'avait plus de prévision horaire jusqu'au rafraîchissement du matin).
			$kwh = $t1['kwh'];
			$low = $t1['low_kwh'];
			if (count(array_filter($t1['hourly'], 'is_numeric')) === 0) {
				$spread = self::spreadByShape($hourly, $t1['kwh']);
				$spreadToday = ($spread !== null);
				$hourly = ($spread !== null) ? $spread : $t1['hourly'];
			} else {
				$hourly = $t1['hourly'];
			}
			// demain = J+2 de la prévision d'hier (totaux seulement : réparti plus bas selon la forme horaire du jour)
			$t1 = array('kwh' => $t2['kwh'], 'low_kwh' => $t2['low_kwh'], 'hourly' => array_fill(0, 24, null));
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
		} elseif (is_array($hourly) && ($spread = self::spreadByShape($hourly, $t1['kwh'])) !== null) {
			$tomorrow = array('kwh' => $t1['kwh'], 'low_kwh' => $t1['low_kwh'], 'hourly' => $spread);
		}
		$whyTomorrow = ($tomorrow !== null) ? null : (($shift === 1)
			? 'Solcast n\'a pas encore été rafraîchi depuis minuit et sa « Prévision J+2 » est illisible (demain sera connu à son prochain rafraîchissement)'
			: 'ni « Prévision J+1 » ni « Jour 1 entre XXh et YYh » lisibles dans l\'équipement Solcast');
		self::solcastWhy($whyToday, $whyTomorrow);
		if ((string) cache::byKey('energyManager::solcast_ok')->getValue('') !== date('YmdH')) {
			cache::set('energyManager::solcast_ok', date('YmdH')); // une ligne par heure : le journal dit toujours où en est la prévision
			log::add('energyManager', 'info', 'Solcast : prévision utilisée (' . $seen . ($shift === 1 ? ' ; récupérée hier, J+1 pris comme aujourd\'hui' : '')
				. ($spreadToday ? ', heures du jour réparties selon la forme d\'hier (Solcast ne donne pas d\'heures pour J+1)' : '') . ').');
		}
		return array('kwh' => $kwh, 'low_kwh' => $low, 'hourly' => $hourly, 'tomorrow' => $tomorrow);
	}

	/**
	 * Répartit un total (kWh) heure par heure selon une forme horaire (valeurs de Solcast d'un autre jour).
	 * @param array<int, mixed> $_shape heure 0-23 => kWh ou null
	 * @param mixed $_kwh total à répartir
	 * @return array<int, float>|null 24 valeurs (0 là où la forme est vide) ; null sans total ou sans forme
	 */
	private static function spreadByShape(array $_shape, $_kwh) {
		$tot = array_sum(array_filter($_shape, 'is_numeric'));
		if (!is_numeric($_kwh) || $tot <= 0) {
			return null;
		}
		$out = array();
		foreach ($_shape as $v) {
			$out[] = is_numeric($v) ? (float) $v / $tot * (float) $_kwh : 0.0;
		}
		return $out;
	}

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
			// relais coupé à répétition par autre chose que le plugin, l'eau déjà au minimum : chauffe finie (voir energyManagerEngine::ecsCutWatch)
			$cutKey = 'energyManager::ecs_cuts::' . $e['id'];
			$water = isset($e['water_temp']) ? $e['water_temp'] : null;
			$cw = energyManagerEngine::ecsCutWatch(self::cacheJson($cutKey), !empty($e['is_on']), self::cacheJson('energyManager::last_order::' . $e['id']), $water, $e['min_temp'], $_now);
			cache::set($cutKey, json_encode($cw['mem']));
			if ($cw['cut']) {
				log::add('energyManager', 'info', 'Ballon « ' . $e['name'] . ' » : relais coupé par autre chose que le plugin (eau à ' . $water . ' °C), ' . $cw['n'] . ' fois en 10 minutes.');
			}
			if ($cw['done'] && !$_simulation && (string) cache::byKey('energyManager::ecs_done::' . $e['id'])->getValue('') !== date('Ymd')) {
				cache::set('energyManager::ecs_done::' . $e['id'], date('Ymd'));
				self::ecsEvent('ecs_cuts_' . $e['id'] . '_' . date('Ymd', $_now), energyManagerDialog::ecsCutsText($e['name'], $cw['n'], $water, $e['min_temp']), $_now);
				log::add('energyManager', 'warning', 'Ballon « ' . $e['name'] . ' » : coupé ' . $cw['n'] . ' fois en 10 minutes par autre chose que le plugin, chauffe considérée terminée pour aujourd\'hui.');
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
			// retour relevé avant l'ordre : il ne dit rien de l'ordre, même si sa valeur est la bonne (le retour n'est relu qu'à la demande).
			// 5 s après l'envoi, on demande une relecture (au plus toutes les 30 s) ; si elle ne change rien, un retour conforme confirme l'ordre.
			$staleFb = (time() - $fb['age']) < (int) $p['t'];
			if ($staleFb && ($_now - $p['t']) >= 5 && ($_now - (int) (isset($p['refresh']) ? $p['refresh'] : 0)) >= 30) {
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
				energyManagerAudit::writeEvent($_now, 'ordre', array('eq' => 0, 'cmd' => $name, 'v' => $p['value'], 'res' => 'obei', 's' => $_now - (int) $p['t'], 'n' => 1));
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

	/** @return array alertes à écrire au journal détaillé : une alerte « une fois par jour » déjà donnée n'y revient pas à chaque cycle */
	private static function handleAlerts(array $_alerts, $_now) {
		$active = array();
		$new = array();
		foreach ($_alerts as $al) {
			$active[$al['key']] = true;
			if (!empty($al['once'])) {
				// alerte unique par jour (ex. ballon non chaud à l'échéance) : pas de boucle
				$k = 'energyManager::once::' . $al['key'];
				if ((string) cache::byKey($k)->getValue('') !== date('Ymd')) {
					cache::set($k, date('Ymd'));
					self::notify($al['level'], $al['message']);
					$new[] = $al;
				}
				continue;
			}
			$new[] = $al;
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
		return $new;
	}

	/**
	 * Suit chaque ordre marche / arrêt des équipements dont l'état est relu (voir energyManagerEngine::orderWatch).
	 * @param array<int, array<string, mixed>> $_equips équipements pilotés
	 * @param array<int, array<string, mixed>> $_actions ordres du cycle
	 * @return array<int, bool> index des ordres à ne pas répéter dans ce cycle
	 */
	private static function watchOrders(array $_equips, array $_actions, $_now) {
		$hold = array();
		foreach ($_equips as $e) {
			if (empty($e['has_state'])) {
				continue;
			}
			$idx = null;
			foreach ($_actions as $i => $a) {
				if ($a['type'] === 'equip' && (int) $a['id'] === (int) $e['id']) {
					$idx = $i; // le dernier ordre du cycle fait foi
				}
			}
			$key = 'energyManager::order_watch::' . $e['id'];
			$mem = self::cacheJson($key);
			if (!isset($mem['tk']) || ($_now - (int) $mem['tk']) > 60) {
				unset($mem['on']); // équipement pas suivi juste avant (voyant rouge, démon arrêté) : son état d'avant ne dit rien
			}
			$w = energyManagerEngine::orderWatch($mem, ($idx === null) ? null : (string) $_actions[$idx]['cmd'], !empty($e['is_on']),
				self::cacheJson('energyManager::last_order::' . $e['id']), $_now);
			cache::set($key, json_encode($w['mem'] + array('tk' => (int) $_now)));
			foreach ($_actions as $i => $a) {
				if ($a['type'] === 'equip' && (int) $a['id'] === (int) $e['id'] && ($i !== $idx || !$w['send'])) {
					$hold[$i] = true;
				}
			}
			foreach ($w['events'] as $ev) {
				if ($ev['k'] === 'externe') {
					energyManagerAudit::writeEvent($_now, 'externe', array('eq' => (int) $e['id'], 'cmd' => $ev['cmd']));
					continue;
				}
				energyManagerAudit::writeEvent($_now, 'ordre', array('eq' => (int) $e['id'], 'cmd' => $ev['cmd'], 'res' => $ev['k'], 's' => $ev['s'], 'n' => $ev['n']));
				if ($ev['k'] === 'ignore') {
					$txt = energyManagerDialog::orderDeadText($e['name'], $ev['cmd'], $ev['n'], $ev['s']);
					log::add('energyManager', 'warning', $txt);
					self::notify('critical', $txt);
				}
			}
		}
		return $hold;
	}

	/**
	 * Soleil réel et prévu de chaque heure du jour ; à la fin du jour, une ligne de plus dans la configuration (solar_hours, 14 jours).
	 * @return array lignes connues (voir energyManagerBilan::hoursParse)
	 */
	private static function learnSunHours(array $_state, $_now, array $_fc) {
		$hid = (isset($_state['mem']['hoy_hidden']) && is_numeric($_state['mem']['hoy_hidden'])) ? (float) $_state['mem']['hoy_hidden'] : 0.0;
		$st = energyManagerBilan::hoursStep(self::cacheJson('energyManager::sun_hours'), $_now, $_state['pv'], $hid, isset($_fc['hourly']) ? $_fc['hourly'] : null);
		cache::set('energyManager::sun_hours', json_encode($st['d']));
		$txt = (string) self::cfg('solar_hours', '');
		$row = ($st['closed'] !== null) ? energyManagerBilan::hoursRow($st['closed']) : null;
		if ($row !== null) {
			$txt = energyManagerBilan::hoursAdd($txt, $row);
			config::save('solar_hours', $txt, 'energyManager');
			if (is_array(self::$_cfgMemo)) {
				self::$_cfgMemo['solar_hours'] = $txt;
			}
		}
		return energyManagerBilan::hoursParse($txt);
	}

	/** Position du soleil et puissance d'un ciel clair, pour le journal ; null sans latitude ou longitude dans Jeedom. */
	private static function sunNow(array $_state, $_now) {
		$lat = self::jeedomCoord('info::latitude');
		$lon = self::jeedomCoord('info::longitude');
		if ($lat === null || $lon === null) {
			return null;
		}
		$el = energyManagerSolar::elevation($lat, $lon, $_now);
		$k = energyManagerSolar::kValue(self::cacheJson('energyManager::solar_k'), null);
		return array('el' => round($el, 1), 'az' => round(energyManagerSolar::azimuth($lat, $lon, $_now), 1),
			'clr' => ($k === null) ? null : (int) round(energyManagerSolar::clearPower($k, $el)));
	}

	private static function mirror(array $_state, array $_result, $_slot, $_simulation) {
		$main = self::mainEq();
		if (!is_object($main)) {
			return;
		}
		$map = array('pv' => 'pv', 'grid' => 'grid', 'batt' => 'batt', 'soc' => 'soc', 'house' => 'house');
		foreach ($map as $k => $logical) {
			if (isset($_state[$k])) {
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
}
