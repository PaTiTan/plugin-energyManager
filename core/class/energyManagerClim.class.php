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
 * Pilotage des climatisations réversibles d'Energy Manager.
 *
 * Classe PURE (aucune dépendance à Jeedom) : elle retrouve les commandes jMQTT d'un split
 * à partir de leur topic (et de la valeur envoyée pour les modes), fournit les petits
 * calculs de consigne (arrondis au demi-degré, consigne de repos, plafond) et décide
 * de la journée des splits (allumage du matin, régulation de la consigne, arrêt du soir).
 */
class energyManagerClim {

	/** Consigne mini et maxi acceptée par les splits (°C). */
	const SETPOINT_MIN = 16;
	const SETPOINT_MAX = 31;

	/** Délai d'écho de l'ESP (s) : juste après un ordre, la consigne lue peut encore être l'ancienne. */
	const ECHO_DELAY = 120;

	/** Réglages de secours si le contexte ne les porte pas (les vraies valeurs sont dans energyManagerEngine::DEFAULTS). */
	const CFG_FALLBACK = array(
		'clim_margin' => 200, 'clim_start_delay' => 600, 'clim_stop_delay' => 1800, 'clim_step_interval' => 240,
		'clim_step' => 0.5, 'clim_up_w' => 200, 'clim_rest_import' => 1000, 'clim_cruise_w' => 100, 'clim_cruise_s' => 300,
		'talon' => 400, 'settle' => 30, 'imp_hold' => 30,
	);

	/**
	 * Rôles des commandes d'un split jMQTT.
	 * 'suffix' : fin du topic ; 'request' : valeur envoyée (null = sans importance) ;
	 * 'required' : sans cette commande, le split n'est pas pilotable.
	 */
	const ROLES = array(
		'heat' => array('type' => 'action', 'suffix' => '/mode/command', 'request' => 'heat', 'required' => true, 'label' => 'Mode Chaud'),
		'cool' => array('type' => 'action', 'suffix' => '/mode/command', 'request' => 'cool', 'required' => true, 'label' => 'Mode Froid'),
		'off' => array('type' => 'action', 'suffix' => '/mode/command', 'request' => 'off', 'required' => true, 'label' => 'Mode Arrêt'),
		'setpoint' => array('type' => 'action', 'suffix' => '/target_temperature/command', 'request' => null, 'required' => true, 'label' => 'Consigne (curseur)'),
		'mode_info' => array('type' => 'info', 'suffix' => '/mode/state', 'request' => null, 'required' => true, 'label' => 'Mode lu'),
		'setpoint_info' => array('type' => 'info', 'suffix' => '/target_temperature/state', 'request' => null, 'required' => true, 'label' => 'Consigne lue'),
		'room_temp' => array('type' => 'info', 'suffix' => '/room_temp_jeedom/state', 'request' => null, 'required' => true, 'label' => 'Température pièce Jeedom'),
		'status' => array('type' => 'info', 'suffix' => '/status', 'request' => null, 'required' => true, 'label' => 'État de l\'ESP'),
		'unit_temp' => array('type' => 'info', 'suffix' => '/current_temperature/state', 'request' => null, 'required' => false, 'label' => 'Température mesurée par l\'unité'),
		'power' => array('type' => 'info', 'suffix' => '/input_power/state', 'request' => null, 'required' => false, 'label' => 'Puissance électrique'),
	);

	/**
	 * Retrouve les commandes d'un split jMQTT.
	 * @param array $cmds liste de array('id' => int, 'type' => 'info'|'action', 'subType' => string, 'topic' => string, 'request' => string)
	 * @return array array('ids' => array(rôle => id), 'missing' => string[] libellés des rôles obligatoires introuvables) ;
	 *               plusieurs candidats : le plus petit id ; un rôle facultatif absent n'a pas de clé dans 'ids'
	 */
	public static function detect(array $cmds) {
		$ids = array();
		foreach (self::ROLES as $role => $def) {
			foreach ($cmds as $c) {
				if (!self::matches($role, $def, $c)) {
					continue;
				}
				$id = (int) $c['id'];
				if (!isset($ids[$role]) || $id < $ids[$role]) {
					$ids[$role] = $id;
				}
			}
		}
		$missing = array();
		foreach (self::ROLES as $role => $def) {
			if ($def['required'] && !isset($ids[$role])) {
				$missing[] = $def['label'];
			}
		}
		return array('ids' => $ids, 'missing' => $missing);
	}

	/** Une commande correspond-elle au rôle ? (type, fin du topic, valeur envoyée, curseur pour la consigne) */
	private static function matches($role, array $def, array $c) {
		if (!isset($c['type']) || $c['type'] !== $def['type']) {
			return false;
		}
		$topic = isset($c['topic']) ? (string) $c['topic'] : '';
		$suffix = $def['suffix'];
		$len = strlen($suffix);
		if (strlen($topic) < $len || substr($topic, -$len) !== $suffix) {
			return false;
		}
		if ($def['request'] !== null) {
			$request = isset($c['request']) ? (string) $c['request'] : '';
			if (strtolower(trim($request)) !== $def['request']) {
				return false;
			}
		}
		if ($role === 'setpoint' && (!isset($c['subType']) || $c['subType'] !== 'slider')) {
			return false;
		}
		return true;
	}

	/** Arrondi au demi-degré le plus proche. */
	public static function round05($v) {
		return round(((float) $v) * 2) / 2;
	}

	/** Arrondi au demi-degré supérieur (la marge de 1e-9 évite qu'un 19,5 flottant monte à 20). */
	public static function ceil05($v) {
		return ceil(((float) $v) * 2 - 1e-9) / 2;
	}

	/** Arrondi au demi-degré inférieur (même marge de 1e-9 que ceil05). */
	public static function floor05($v) {
		return floor(((float) $v) * 2 + 1e-9) / 2;
	}

	/** Borne $v dans [$lo ; $hi]. */
	public static function bound($v, $lo, $hi) {
		return (float) max($lo, min($hi, $v));
	}

	/**
	 * Consigne de repos : le split ne chauffe (ou ne refroidit) pas, sans être coupé.
	 * Chaud : pièce - 1 ; Froid : pièce + 1 ; au demi-degré, bornée à [16 ; 31].
	 */
	public static function restSetpoint($room, $mode) {
		$v = ($mode === 'heat') ? ((float) $room) - 1 : ((float) $room) + 1;
		return self::bound(self::round05($v), self::SETPOINT_MIN, self::SETPOINT_MAX);
	}

	/**
	 * Plafond de consigne atteignable.
	 * Chaud : min(origine + confort, maxi chaud, 31) ; Froid : max(origine - confort, mini froid, 16) ; au demi-degré.
	 * Le garde-fou est arrondi vers l'intérieur (demi-degré inférieur en Chaud, supérieur en Froid) : jamais au-delà.
	 * @param float $origin consigne d'origine (celle de l'utilisateur)
	 * @param string $mode 'heat' ou 'cool'
	 * @param float $comfort écart de confort maximal accepté
	 * @param float $maxHeat garde-fou haut en Chaud
	 * @param float $minCool garde-fou bas en Froid
	 */
	public static function ceiling($origin, $mode, $comfort, $maxHeat, $minCool) {
		if ($mode === 'heat') {
			$v = min(((float) $origin) + $comfort, self::floor05($maxHeat), self::SETPOINT_MAX);
		} else {
			$v = max(((float) $origin) - $comfort, self::ceil05($minCool), self::SETPOINT_MIN);
		}
		return self::round05($v);
	}

	/* ------------------------------------------------------------------------------------
	 * Journée et régulation des splits
	 * ---------------------------------------------------------------------------------- */

	/**
	 * Décide des ordres du cycle pour les clims confiées au moteur (voyant vert).
	 *
	 * @param array $clims splits du cycle : id, name, priority (1-3), group, online, cmds_ok, missing, mode_read,
	 *                     setpoint, room_temp (null si inconnue ou périmée), comfort, max_heat, min_cool, midseason
	 * @param array $ctx   now, pv, injection, import, hoy_hidden, imp_since, tesla_holds, started, last_start,
	 *                     rad_shed, season ('heat'|'cool'|'off'), group_modes (groupe => modes lus), cfg,
	 *                     draw (W) et draw_active : décharge de la batterie sans prêt, comptée comme un soutirage
	 * @param array $mem   mémoire du module (day, above_since, below_since, groups, splits)
	 * @return array actions, avis, events, state, stepped_up, rad_allowed, wants_more, mem
	 */
	public static function decide(array $clims, array $ctx, array $mem) {
		$now = (int) $ctx['now'];
		$sim = !empty($ctx['simulation']);
		$mem = self::normalize($mem, $now);
		$actions = array();
		$avis = array();
		$events = array();
		$touched = array(); // splits ayant déjà reçu une consigne dans ce cycle
		$manual = array();
		$steppedUp = false;

		// Splits qui ne sont plus confiés au moteur : oubliés.
		$byId = array();
		foreach ($clims as $c) {
			$byId[(int) $c['id']] = $c;
		}
		foreach (array_keys($mem['splits']) as $id) {
			if (!isset($byId[(int) $id])) {
				unset($mem['splits'][$id]);
			}
		}

		// Minuteries matin / soir, communes à tous les groupes.
		$pv = isset($ctx['pv']) ? (float) $ctx['pv'] : 0.0;
		$threshold = self::cfg($ctx, 'talon') + self::cfg($ctx, 'clim_margin');
		if ($pv >= $threshold) {
			if ($mem['above_since'] <= 0) {
				$mem['above_since'] = $now;
			}
			$mem['below_since'] = 0;
		} else {
			if ($mem['below_since'] <= 0) {
				$mem['below_since'] = $now;
			}
			$mem['above_since'] = 0;
		}
		$startDelay = self::cfg($ctx, 'clim_start_delay');
		$stopDelay = self::cfg($ctx, 'clim_stop_delay');

		foreach (self::groupNames($clims) as $g) {
			$gs = self::groupState($mem, $g);
			$mode = self::groupMode($clims, $ctx, $g);
			$members = self::members($clims, $g);

			// Régime de croisière : puissance du groupe (portée par un seul split) ; « depuis quand elle est stable » repart à chaque écart important.
			$gpw = 0.0;
			foreach ($members as $c) {
				$gpw += isset($c['power_real']) ? max(0.0, (float) $c['power_real']) : 0.0;
			}
			if ($gs['pw'] === null || abs($gpw - (float) $gs['pw']) > max(30.0, 0.25 * max((float) $gs['pw'], $gpw))) {
				$gs['pw_since'] = $now;
			}
			$gs['pw'] = $gpw;

			// Soir : production sous le seuil depuis assez longtemps → consigne d'origine puis Off.
			// Aussi pour un split resté allumé par le plugin un jour précédent (groupe pas démarré aujourd'hui) :
			// il est arrêté, mais le groupe n'est pas marqué arrêté (le matin suivant peut encore le démarrer).
			$hasOurs = false;
			foreach ($members as $c) {
				if (self::isOurs($mem, (int) $c['id'])) {
					$hasOurs = true;
				}
			}
			if (($gs['started'] || $hasOurs) && !$gs['stopped'] && $mem['below_since'] > 0 && $now - $mem['below_since'] >= $stopDelay) {
				if ($gs['started']) {
					$gs['stopped'] = 1;
				}
				foreach ($members as $c) {
					$id = (int) $c['id'];
					if (!self::usable($c) || !self::isOurs($mem, $id)) {
						continue;
					}
					$origin = self::bound(self::round05($mem['splits'][$id]['origin']), self::SETPOINT_MIN, self::SETPOINT_MAX);
					$text = 'soir : consigne d\'origine ' . self::fmt($origin) . ' °C remise, puis Arrêt';
					$actions[] = array('type' => 'clim_setpoint', 'id' => $id, 'value' => $origin, 'reason' => $text);
					$actions[] = array('type' => 'clim_mode', 'id' => $id, 'value' => 'off', 'reason' => $text);
					$avis[$id] = array('verdict' => 'off', 'text' => $text);
					$touched[$id] = true;
					unset($mem['splits'][$id]);
				}
				$mem['groups'][$g] = $gs;
				continue;
			}

			// Matin : production au-dessus du seuil depuis assez longtemps → le groupe démarre.
			$justStarted = false;
			if (!$gs['started'] && !$gs['stopped'] && $mem['above_since'] > 0 && $now - $mem['above_since'] >= $startDelay) {
				$gs['started'] = 1;
				$gs['last_step'] = $now; // premier pas de régulation après un intervalle complet
				$justStarted = true;
			}

			// Groupe démarré : chaque split vert pas encore allumé par le plugin suit la séquence du matin.
			if ($gs['started'] && !$gs['stopped']) {
				$opposite = ($mode === 'heat') ? 'cool' : 'heat';
				$conflict = in_array($opposite, self::groupModes($clims, $ctx, $g), true);
				foreach ($members as $c) {
					$id = (int) $c['id'];
					if (!self::usable($c)) {
						continue;
					}
					$read = (isset($c['mode_read']) && $c['mode_read'] !== null) ? (string) $c['mode_read'] : null;
					$ours = self::isOurs($mem, $id);
					if ($ours) {
						if (!$justStarted || $read !== 'off') {
							if ($justStarted) {
								// Nouveau jour, split resté allumé par le plugin : il continue ; plafond recalculé
								// depuis la consigne d'origine mémorisée (jamais depuis la consigne lue).
								$ms = $mem['splits'][$id];
								$mem['splits'][$id]['ceiling'] = self::ceilingFor($ms['origin'], $ms['mode'], $c);
							}
							continue;
						}
						// Allumé par le plugin mais lu à l'arrêt au démarrage du matin : séquence refaite, origine gardée.
					} elseif ($read === null) {
						$avis[$id] = array('verdict' => 'wait', 'text' => 'mode lu inconnu : pas d\'allumage');
						continue;
					} elseif ($read !== 'off') {
						$text = $justStarted ? 'déjà allumée au démarrage du matin' : 'déjà allumée au moment de la démarrer';
						$events[] = array('type' => 'manual', 'id' => $id, 'reason' => $text);
						$avis[$id] = array('verdict' => 'manual', 'text' => $text . ' : réglage manuel, non pilotée');
						$manual[$id] = true;
						continue;
					}
					if ($conflict) {
						$avis[$id] = array('verdict' => 'wait', 'text' => 'conflit : un split du groupe est en ' . self::modeLabel($opposite) . ' (réglé à la main)');
						continue;
					}
					if (!$ours) {
						// priorité face à la batterie : une clim qui n'a pas encore le droit de consommer reste éteinte
						$sg = self::startGate($c, $ctx);
						if (!$sg['ok']) {
							$avis[$id] = array('verdict' => 'wait', 'text' => $sg['why']);
							continue;
						}
					}
					$room = self::room($c);
					if ($room === null) {
						$avis[$id] = array('verdict' => 'wait', 'text' => 'température de la pièce inconnue ou périmée');
						continue;
					}
					if ($ours) {
						$origin = (float) $mem['splits'][$id]['origin'];
					} elseif (isset($c['setpoint']) && is_numeric($c['setpoint'])) {
						$origin = (float) $c['setpoint'];
					} else {
						$avis[$id] = array('verdict' => 'wait', 'text' => 'consigne lue inconnue : pas d\'allumage');
						continue;
					}
					$ceiling = self::ceilingFor($origin, $mode, $c);
					$rest = self::restFor($room, $mode, $c);
					$text = 'en ' . self::modeLabel($mode) . ', consigne de repos ' . self::fmt($rest) . ' °C (plafond ' . self::fmt($ceiling) . ')';
					$actions[] = array('type' => 'clim_setpoint', 'id' => $id, 'value' => $rest, 'reason' => $text);
					$actions[] = array('type' => 'clim_mode', 'id' => $id, 'value' => $mode, 'reason' => $text);
					$avis[$id] = array('verdict' => 'on', 'text' => $text);
					$mem['splits'][$id] = array('origin' => $origin, 'ceiling' => $ceiling, 'mode' => $mode, 'on_by_us' => 1,
						'sent' => $rest, 'sent_at' => $now);
					$touched[$id] = true;
				}
			}
			$mem['groups'][$g] = $gs;
		}

		// Régulation : splits allumés par le plugin, groupe non arrêté, sans ordre dans ce cycle.
		// La montée demande un groupe démarré aujourd'hui ; la baisse vaut aussi pour un split resté allumé la veille.
		$stepInterval = self::cfg($ctx, 'clim_step_interval');
		$step = self::cfg($ctx, 'clim_step');
		$cands = array();
		foreach ($clims as $c) {
			$id = (int) $c['id'];
			if (!self::usable($c) || isset($touched[$id]) || !self::isOurs($mem, $id)) {
				continue;
			}
			$gs = self::groupState($mem, $c['group']);
			if ($gs['stopped']) {
				continue;
			}
			$sp = self::currentSetpoint($c, $mem['splits'][$id], $now, $sim);
			if ($sp === null) {
				continue;
			}
			$cands[] = array('c' => $c, 'id' => $id, 'g' => (string) $c['group'], 'sp' => $sp, 'started' => !empty($gs['started']),
				'ready' => ($now - (int) $gs['last_step'] >= $stepInterval));
		}
		usort($cands, function ($a, $b) {
			$pa = isset($a['c']['priority']) ? (int) $a['c']['priority'] : 1;
			$pb = isset($b['c']['priority']) ? (int) $b['c']['priority'] : 1;
			return ($pa !== $pb) ? ($pa - $pb) : ($a['id'] - $b['id']);
		});

		$done = false;
		$import = isset($ctx['import']) ? (float) $ctx['import'] : 0.0;
		$impSince = isset($ctx['imp_since']) ? (int) $ctx['imp_since'] : 0;
		$byImport = ($impSince > 0 && $now - $impSince >= self::cfg($ctx, 'imp_hold'));
		// décharge de la batterie sans prêt possible (moteur) : comptée comme un soutirage
		$drawActive = !empty($ctx['draw_active']);
		if ($drawActive) {
			$import += isset($ctx['draw']) ? (float) $ctx['draw'] : 0.0;
		}
		$word = ($drawActive && !$byImport) ? 'décharge batterie' : 'soutirage';
		if ($byImport || $drawActive) {
			// Baisser : le split le moins prioritaire au-dessus du repos.
			$toRest = $import >= self::cfg($ctx, 'clim_rest_import');
			if ($toRest || empty($ctx['rad_shed'])) {
				foreach (array_reverse($cands) as $k) {
					if (!$toRest && !$k['ready']) {
						continue;
					}
					$ms = $mem['splits'][$k['id']];
					$mode = $ms['mode'];
					$floor = self::floorFor($k['c'], $mode);
					if (!self::lower($floor, $k['sp'], $mode)) {
						continue;
					}
					if ($toRest) {
						$new = $floor;
						$text = 'retour au repos ' . self::fmt($new) . ' °C : ' . $word . ' ' . (int) round($import) . ' W';
					} else {
						$new = ($mode === 'heat') ? max(self::round05($k['sp'] - $step), $floor) : min(self::round05($k['sp'] + $step), $floor);
						$text = 'consigne ' . self::fmt($new) . ' °C (repos ' . self::fmt($floor) . ') : ' . $word . ' ' . (int) round($import) . ' W';
					}
					$new = self::bound($new, self::SETPOINT_MIN, self::SETPOINT_MAX);
					$actions[] = array('type' => 'clim_setpoint', 'id' => $k['id'], 'value' => $new, 'reason' => $text);
					$avis[$k['id']] = array('verdict' => 'down', 'text' => $text);
					$mem['splits'][$k['id']]['sent'] = $new;
					$mem['splits'][$k['id']]['sent_at'] = $now;
					$mem['groups'][$k['g']]['last_step'] = $now;
					$done = true;
					break;
				}
			}
		}

		$lost = (isset($ctx['injection']) ? (float) $ctx['injection'] : 0.0) + (isset($ctx['hoy_hidden']) ? (float) $ctx['hoy_hidden'] : 0.0);
		$lastStart = isset($ctx['last_start']) ? (int) $ctx['last_start'] : 0;
		$upW = self::cfg($ctx, 'clim_up_w');
		$visible = array_key_exists('surplus_w', $ctx) ? (float) $ctx['surplus_w'] + (isset($ctx['hoy_hidden']) ? (float) $ctx['hoy_hidden'] : 0.0) : $lost;
		if (!$done && max($lost, $visible) >= $upW && empty($ctx['tesla_holds']) && empty($ctx['started'])
			&& $now - $lastStart >= self::cfg($ctx, 'settle')) {
			// Monter, en deux temps. 1) Premiers démarrages : toutes les clims d'un niveau démarrent (l'une après l'autre) et atteignent leur
			// régime avant le niveau suivant. 2) Montée vers les plafonds : le split le plus prioritaire sous son plafond. Sonde connue.
			foreach (array(true, false) as $firstPass) {
				foreach ($cands as $k) {
					$room = self::room($k['c']);
					if (!$k['started'] || !$k['ready'] || $room === null) {
						continue;
					}
					$ms = $mem['splits'][$k['id']];
					$mode = $ms['mode'];
					$ceiling = (float) $ms['ceiling'];
					if (!self::lower($k['sp'], $ceiling, $mode)) {
						continue;
					}
					$first = self::notHeating($k['sp'], $room, $mode); // pas encore montée au-dessus de la pièce : premier démarrage
					if ($first !== $firstPass) {
						continue;
					}
					// Priorité face à la batterie : la priorité 1 passe avant elle, les autres attendent sa cible (calculé par le moteur)
					$av = self::availFor($k['c'], $ctx, $lost);
					if ($av['w'] === null) {
						$avis[$k['id']] = array('verdict' => 'wait', 'text' => $av['why']);
						continue;
					}
					if ($av['w'] < $upW) {
						continue;
					}
					// régime de croisière : une clim de priorité plus haute qui vient de monter (ou dont la puissance bouge encore) passe d'abord ;
					// un premier démarrage attend aussi le régime des clims déjà montées de son propre niveau
					$kp = isset($k['c']['priority']) ? (int) $k['c']['priority'] : 1;
					$ramping = false;
					foreach ($cands as $o) {
						$op = isset($o['c']['priority']) ? (int) $o['c']['priority'] : 1;
						if (!$o['started'] || !self::ramping($mem, $o['g'], $now, $ctx)) {
							continue;
						}
						if ($op < $kp || ($first && $op === $kp && $o['id'] !== $k['id'] && !self::notHeating($o['sp'], self::room($o['c']), $mem['splits'][$o['id']]['mode']))) {
							$ramping = true;
							break;
						}
					}
					if ($ramping) {
						$avis[$k['id']] = array('verdict' => 'wait', 'text' => 'attend : les clims qui passent avant ne sont pas encore en régime (puissance du compresseur pas stable)');
						continue;
					}
					if ($mode === 'heat') {
						// Depuis le repos : pièce arrondie au 0,5 supérieur + 0,5, pour que la clim démarre vraiment.
						$new = $first ? self::ceil05($room) + 0.5 : self::round05($k['sp'] + $step);
						$new = min($new, $ceiling);
					} else {
						$new = $first ? self::floor05($room) - 0.5 : self::round05($k['sp'] - $step);
						$new = max($new, $ceiling);
					}
					$new = self::bound($new, self::SETPOINT_MIN, self::SETPOINT_MAX);
					if (!self::lower($k['sp'], $new, $mode)) {
						continue;
					}
					$text = 'consigne ' . self::fmt($new) . ' °C (plafond ' . self::fmt($ceiling) . ') : ' . (int) round($av['w'])
						. ($av['w'] > $lost + 1 ? ' W de surplus (priorité sur la batterie)' : ' W perdus');
					$actions[] = array('type' => 'clim_setpoint', 'id' => $k['id'], 'value' => $new, 'reason' => $text);
					$avis[$k['id']] = array('verdict' => 'up', 'text' => $text);
					$mem['splits'][$k['id']]['sent'] = $new;
					$mem['splits'][$k['id']]['sent_at'] = $now;
					$mem['groups'][$k['g']]['last_step'] = $now;
					$steppedUp = true;
					break 2;
				}
			}
		}

		// État, avis par défaut et radiateurs autorisés (sur l'état après les ordres du cycle).
		$state = array();
		$radAllowed = true;
		foreach ($clims as $c) {
			$id = (int) $c['id'];
			$ms = self::isOurs($mem, $id) ? $mem['splits'][$id] : null;
			$origin = ($ms !== null) ? (float) $ms['origin'] : null;
			$ceiling = ($ms !== null) ? (float) $ms['ceiling'] : null;
			$on = (isset($c['mode_read']) && $c['mode_read'] !== null && $c['mode_read'] !== 'off');
			$gs = self::groupState($mem, $c['group']);
			if (empty($c['online'])) {
				$st = 'offline';
				$default = array('verdict' => $on ? 'keep_on' : 'keep_off', 'text' => 'ESP hors ligne');
			} elseif (empty($c['cmds_ok'])) {
				$st = 'missing';
				$missing = (isset($c['missing']) && is_array($c['missing'])) ? $c['missing'] : array();
				$default = array('verdict' => $on ? 'keep_on' : 'keep_off', 'text' => 'commandes introuvables : ' . implode(', ', $missing));
			} elseif (isset($manual[$id])) {
				$st = 'manual';
				$default = array('verdict' => 'manual', 'text' => 'réglage manuel');
			} elseif ($ms !== null) {
				$mode = $ms['mode'];
				$sp = self::currentSetpoint($c, $ms, $now, $sim);
				$room = self::room($c);
				if ($sp !== null && !self::lower($sp, $ceiling, $mode)) {
					$st = 'ceiling';
				} elseif ($sp !== null && $room !== null && !self::lower(self::restFor($room, $mode, $c), $sp, $mode)) {
					$st = 'rest';
				} else {
					$st = 'regul';
				}
				$text = 'en ' . self::modeLabel($mode) . ', consigne ' . ($sp !== null ? self::fmt($sp) . ' °C' : 'inconnue')
					. ' (plafond ' . self::fmt($ceiling) . ')';
				if ($room === null) {
					$text .= ' ; température de la pièce inconnue ou périmée : pas de montée';
				}
				$default = array('verdict' => 'keep_on', 'text' => $text);
				if ($gs['started'] && !$gs['stopped'] && self::canRise($c, $ms, $now, $sim)) {
					$radAllowed = false;
				}
			} else {
				$st = 'off';
				if ($gs['stopped']) {
					$default = array('verdict' => 'keep_off', 'text' => 'arrêtée pour aujourd\'hui');
				} elseif ($mem['above_since'] > 0) {
					$left = (int) ceil(max(0, $startDelay - ($now - $mem['above_since'])) / 60);
					$default = array('verdict' => 'wait', 'text' => 'démarrage du matin dans ' . $left . ' min');
				} else {
					$default = array('verdict' => 'keep_off', 'text' => 'production ' . (int) round($pv) . ' W sous le seuil de ' . (int) round($threshold) . ' W');
				}
			}
			$state[$id] = array('state' => $st, 'origin' => $origin, 'ceiling' => $ceiling);
			if (!isset($avis[$id])) {
				$avis[$id] = $default;
			}
		}

		return array(
			'actions' => $actions,
			'avis' => $avis,
			'events' => $events,
			'state' => $state,
			'stepped_up' => $steppedUp,
			'rad_allowed' => $radAllowed,
			'wants_more' => self::wantsMore($clims, $ctx, $mem),
			'mem' => $mem,
		);
	}

	/**
	 * Une clim peut-elle encore prendre du surplus ? (sans effet : utilisée par le curseur de charge du moteur)
	 * Vrai si un split en ligne et pilotable, d'un groupe non arrêté : groupe non démarré avec la production
	 * au-dessus du seuil, ou split allumé par le plugin sous son plafond (sonde connue), ou split à allumer.
	 */
	public static function wantsMore(array $clims, array $ctx, array $mem) {
		$now = (int) $ctx['now'];
		$mem = self::normalize($mem, $now);
		$pv = isset($ctx['pv']) ? (float) $ctx['pv'] : 0.0;
		$threshold = self::cfg($ctx, 'talon') + self::cfg($ctx, 'clim_margin');
		foreach ($clims as $c) {
			if (!self::usable($c)) {
				continue;
			}
			$id = (int) $c['id'];
			$gs = self::groupState($mem, $c['group']);
			if ($gs['stopped']) {
				continue;
			}
			$ours = self::isOurs($mem, $id);
			if (!$ours && (!isset($c['mode_read']) || $c['mode_read'] !== 'off')) {
				continue; // allumée à la main (ou mode inconnu) : pas pour nous
			}
			if (self::availFor($c, $ctx, 0.0)['w'] === null && $gs['started']) {
				continue; // bloquée par la batterie (priorité 2 ou 3 avant sa cible) : ne prend rien pour le moment
			}
			if (!$gs['started']) {
				if ($pv >= $threshold) {
					return true;
				}
				continue;
			}
			if ($ours) {
				if (self::canRise($c, $mem['splits'][$id], $now, !empty($ctx['simulation']))) {
					return true;
				}
				continue;
			}
			// Split vert pas encore allumé dans un groupe démarré : il le sera s'il n'y a ni conflit ni sonde inconnue.
			$mode = self::groupMode($clims, $ctx, $c['group']);
			$opposite = ($mode === 'heat') ? 'cool' : 'heat';
			if (self::room($c) !== null && isset($c['setpoint']) && is_numeric($c['setpoint'])
				&& !in_array($opposite, self::groupModes($clims, $ctx, $c['group']), true)) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Une clim allumée par le plugin peut-elle encore baisser ? (sans effet : utilisée par le délestage du moteur,
	 * qui ne coupe pas le ballon tant que les clims peuvent rendre de la puissance)
	 * Vrai si un split allumé par le plugin, en ligne et pilotable, d'un groupe non arrêté, a une consigne connue
	 * au-dessus de son plancher (même plancher que la baisse de decide()).
	 */
	public static function canLower(array $clims, array $ctx, array $mem) {
		$now = (int) $ctx['now'];
		$sim = !empty($ctx['simulation']);
		$mem = self::normalize($mem, $now);
		foreach ($clims as $c) {
			$id = (int) $c['id'];
			if (!self::usable($c) || !self::isOurs($mem, $id)) {
				continue;
			}
			$gs = self::groupState($mem, $c['group']);
			if ($gs['stopped']) {
				continue;
			}
			$ms = $mem['splits'][$id];
			$sp = self::currentSetpoint($c, $ms, $now, $sim);
			if ($sp !== null && self::lower(self::floorFor($c, $ms['mode']), $sp, $ms['mode'])) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Quelqu'un a-t-il réglé le split à la main ? Écart entre ce qui est lu et le dernier ordre réellement exécuté :
	 * mode lu différent du mode envoyé, ou consigne lue à 0,25 °C ou plus de la consigne envoyée (valeur lue inconnue : pas d'écart).
	 * L'écart compte à partir de max(début de l'écart, heure de l'ordre) : l'écho en retard de l'ESP après notre propre ordre
	 * ne compte pas, et un nouvel ordre remet la minuterie à zéro. Touché quand l'écart dure au moins $delay secondes.
	 * @param array $sent array('mode' => string, 'sp' => float|null, 't' => int) dernier ordre exécuté
	 * @param string|null $modeRead mode lu
	 * @param float|null $spRead consigne lue
	 * @param array $watch array('since' => int) début de l'écart observé (0 : pas d'écart)
	 * @return array array('touched' => bool, 'watch' => array('since' => int))
	 */
	public static function touched(array $sent, $modeRead, $spRead, array $watch, $now, $delay) {
		$now = (int) $now;
		$modeDiff = ($modeRead !== null && isset($sent['mode']) && (string) $sent['mode'] !== ''
			&& (string) $modeRead !== (string) $sent['mode']);
		$spDiff = (isset($sent['sp']) && is_numeric($sent['sp']) && $spRead !== null && is_numeric($spRead)
			&& abs((float) $spRead - (float) $sent['sp']) >= 0.25);
		if (!$modeDiff && !$spDiff) {
			return array('touched' => false, 'watch' => array('since' => 0));
		}
		$since = (isset($watch['since']) && (int) $watch['since'] > 0) ? (int) $watch['since'] : $now;
		$t = isset($sent['t']) ? (int) $sent['t'] : 0;
		$since = max($since, $t);
		return array('touched' => ($now - $since >= (int) $delay), 'watch' => array('since' => $since));
	}

	/** Mémoire remise en forme pour le jour de $now : un nouveau jour remet les groupes à zéro, garde minuteries et splits. */
	private static function normalize(array $mem, $now) {
		$day = date('Ymd', (int) $now);
		$sameDay = isset($mem['day']) && (string) $mem['day'] === $day;
		return array(
			'day' => $day,
			'above_since' => isset($mem['above_since']) ? (int) $mem['above_since'] : 0,
			'below_since' => isset($mem['below_since']) ? (int) $mem['below_since'] : 0,
			'groups' => ($sameDay && isset($mem['groups']) && is_array($mem['groups'])) ? $mem['groups'] : array(),
			'splits' => (isset($mem['splits']) && is_array($mem['splits'])) ? $mem['splits'] : array(),
		);
	}

	/**
	 * Le split a-t-il le droit de démarrer (séquence du matin) ? Priorité 1 : nuit couverte ; priorités 2 et suivantes : après la cible
	 * de la batterie ou prévision qui la garantit (valeurs du moteur). Sans ces valeurs dans $ctx : toujours.
	 * @return array ok (bool), why (texte)
	 */
	private static function startGate(array $c, array $ctx) {
		if (!array_key_exists('avail_first', $ctx)) {
			return array('ok' => true, 'why' => '');
		}
		$prio = isset($c['priority']) ? (int) $c['priority'] : 1;
		if ($prio <= 1) {
			if (!array_key_exists('start_first', $ctx) || !empty($ctx['start_first'])) {
				return array('ok' => true, 'why' => '');
			}
			return array('ok' => false, 'why' => 'attend : ' . ((isset($ctx['first_why']) && $ctx['first_why'] !== '') ? $ctx['first_why'] : 'la nuit ne serait pas couverte'));
		}
		if (isset($ctx['avail_late'])) {
			return array('ok' => true, 'why' => '');
		}
		return array('ok' => false, 'why' => 'attend : ' . (isset($ctx['late_why']) ? (string) $ctx['late_why'] : 'la batterie passe d\'abord'));
	}

	/** La consigne est-elle encore au repos, c'est-à-dire pas au-dessus de la pièce (Chaud) ou pas en dessous (Froid) ? Sans sonde : non. */
	private static function notHeating($sp, $room, $mode) {
		if ($room === null || $sp === null) {
			return false;
		}
		return ($mode === 'heat') ? ((float) $sp <= (float) $room) : ((float) $sp >= (float) $room);
	}

	/** Le groupe monte-t-il encore en puissance ? Vrai si un pas vient d'être envoyé, ou si sa puissance (au-dessus du minimum) n'est pas stable depuis assez longtemps. */
	private static function ramping(array $mem, $g, $now, array $ctx) {
		$gs = self::groupState($mem, $g);
		$cs = self::cfg($ctx, 'clim_cruise_s');
		if ($now - (int) $gs['last_step'] < $cs) {
			return true;
		}
		$pw = ($gs['pw'] === null) ? 0.0 : (float) $gs['pw'];
		if ($gs['pw'] === null || $pw >= self::cfg($ctx, 'clim_cruise_w')) {
			return ($now - (int) $gs['pw_since']) < $cs;
		}
		return false;
	}

	/**
	 * Puissance dont le split peut disposer, selon sa priorité face à la batterie (valeurs calculées par le moteur) :
	 * priorité 1 = le surplus avant la batterie ; priorités 2 et 3 = après la cible de la batterie (ou si la prévision la garantit).
	 * Sans ces valeurs dans $ctx : le surplus perdu $lost, comme avant.
	 * @return array w (float|null : null = bloqué), why (texte)
	 */
	private static function availFor(array $c, array $ctx, $lost) {
		if (!array_key_exists('avail_first', $ctx)) {
			return array('w' => (float) $lost, 'why' => '');
		}
		$hid = isset($ctx['hoy_hidden']) ? (float) $ctx['hoy_hidden'] : 0.0;
		$prio = isset($c['priority']) ? (int) $c['priority'] : 1;
		if ($prio <= 1) {
			return array('w' => (float) $ctx['avail_first'] + $hid, 'why' => '');
		}
		if (!isset($ctx['avail_late'])) {
			return array('w' => null, 'why' => 'attend : ' . (isset($ctx['late_why']) ? (string) $ctx['late_why'] : 'la batterie passe d\'abord'));
		}
		return array('w' => (float) $ctx['avail_late'] + $hid, 'why' => '');
	}

	/**
	 * Répartit la puissance mesurée d'un groupe de clims entre ses splits.
	 * - mesure d'un capteur externe (Shelly EM...) : elle est divisée entre les splits ALLUMÉS du groupe (un seul allumé : la mesure
	 *   entière ; deux : la moitié chacun...) ; aucun allumé : la première clim du groupe la garde, rien n'est perdu ;
	 * - mesure lue sur le split lui-même (ESP) : celle de l'unité extérieure, portée par la première clim du groupe (comme avant).
	 * La mesure du groupe est celle de la clim de plus petit id qui en a une (la même commande peut être saisie sur chaque fiche).
	 * @param array $items liste de array('id' => int, 'group' => string, 'is_on' => bool, 'w' => float|null, 'ext' => bool)
	 * @return array id => array('w' => float, 'split' => bool) ; split = puissance répartie (le widget l'affiche sur chaque clim)
	 */
	public static function distributePower(array $items) {
		$groups = array();
		foreach ($items as $it) {
			$groups[(string) $it['group']][] = $it;
		}
		$out = array();
		foreach ($groups as $members) {
			usort($members, function ($a, $b) {
				return ((int) $a['id'] <=> (int) $b['id']);
			});
			$src = null;
			foreach ($members as $m) {
				if ($m['w'] !== null && is_numeric($m['w'])) {
					$src = $m;
					break;
				}
			}
			$w = ($src === null) ? 0.0 : (float) $src['w'];
			$ext = ($src !== null && !empty($src['ext']));
			$on = array();
			foreach ($members as $m) {
				if (!empty($m['is_on'])) {
					$on[] = (int) $m['id'];
				}
			}
			foreach ($members as $i => $m) {
				$id = (int) $m['id'];
				if ($ext && count($on) > 0) {
					$p = in_array($id, $on, true) ? $w / count($on) : 0.0;
				} else {
					$p = ($i === 0) ? $w : 0.0;
				}
				$out[$id] = array('w' => $p, 'split' => $ext);
			}
		}
		return $out;
	}

	/** Réglage lu dans $ctx['cfg'], valeur de secours sinon. */
	private static function cfg(array $ctx, $key) {
		if (isset($ctx['cfg'][$key]) && is_numeric($ctx['cfg'][$key])) {
			$v = (float) $ctx['cfg'][$key];
		} else {
			$v = (float) self::CFG_FALLBACK[$key];
		}
		// réglages saisis par l'utilisateur, remis dans des bornes sûres : pas de 0,5 à 2 °C (au demi-degré), seuils et délais positifs
		if ($key === 'clim_step') {
			return self::bound(self::round05($v), 0.5, 2);
		}
		if (in_array($key, array('clim_up_w', 'clim_rest_import', 'clim_start_delay', 'clim_stop_delay', 'clim_step_interval', 'clim_cruise_w', 'clim_cruise_s'), true)) {
			return max(0.0, $v);
		}
		return $v;
	}

	/** Le split est-il pilotable dans ce cycle ? (ESP en ligne, commandes trouvées) */
	private static function usable(array $c) {
		return !empty($c['online']) && !empty($c['cmds_ok']);
	}

	/** Le split a-t-il été allumé par le plugin ? */
	private static function isOurs(array $mem, $id) {
		return isset($mem['splits'][$id]) && !empty($mem['splits'][$id]['on_by_us']);
	}

	/** Température de la pièce, null si inconnue ou périmée. */
	private static function room(array $c) {
		return (isset($c['room_temp']) && is_numeric($c['room_temp'])) ? (float) $c['room_temp'] : null;
	}

	/**
	 * Consigne actuelle du split : la dernière envoyée tant que l'écho de l'ESP peut manquer, la consigne lue sinon.
	 * En simulation, rien n'est envoyé : la dernière consigne simulée fait foi tant qu'elle existe (sinon la régulation
	 * repartirait chaque fois de la consigne physique, inchangée).
	 * @param bool $sim mode simulation
	 * @return float|null
	 */
	private static function currentSetpoint(array $c, array $ms, $now, $sim = false) {
		if (isset($ms['sent']) && is_numeric($ms['sent'])
			&& ($sim || (isset($ms['sent_at']) && $now - (int) $ms['sent_at'] < self::ECHO_DELAY))) {
			return (float) $ms['sent'];
		}
		return (isset($c['setpoint']) && is_numeric($c['setpoint'])) ? (float) $c['setpoint'] : null;
	}

	/** $a est-il du côté « repos » de $b ? (Chaud : plus bas ; Froid : plus haut) */
	private static function lower($a, $b, $mode) {
		return ($mode === 'heat') ? ($a < $b - 1e-6) : ($a > $b + 1e-6);
	}

	/** Le split allumé par le plugin peut-il encore monter ? (sonde connue, consigne sous le plafond) */
	private static function canRise(array $c, array $ms, $now, $sim = false) {
		if (!self::usable($c) || self::room($c) === null) {
			return false;
		}
		$sp = self::currentSetpoint($c, $ms, $now, $sim);
		return $sp !== null && self::lower($sp, (float) $ms['ceiling'], $ms['mode']);
	}

	/**
	 * Plancher de la baisse : consigne de repos ; sonde inconnue → la borne de l'ESP (16 en Chaud, 31 en Froid),
	 * la baisse reste possible.
	 */
	private static function floorFor(array $c, $mode) {
		$room = self::room($c);
		if ($room !== null) {
			return self::restFor($room, $mode, $c);
		}
		return ($mode === 'heat') ? (float) self::SETPOINT_MIN : (float) self::SETPOINT_MAX;
	}

	/** Plafond du split, borné à [16 ; 31]. */
	private static function ceilingFor($origin, $mode, array $c) {
		$comfort = isset($c['comfort']) ? (float) $c['comfort'] : 5.0;
		$maxHeat = isset($c['max_heat']) ? (float) $c['max_heat'] : 26.0;
		$minCool = isset($c['min_cool']) ? (float) $c['min_cool'] : 20.0;
		return self::bound(self::ceiling($origin, $mode, $comfort, $maxHeat, $minCool), self::SETPOINT_MIN, self::SETPOINT_MAX);
	}

	/** Consigne de repos du split, aussi dans les garde-fous (jamais au-dessus du maxi Chaud, ni sous le mini Froid). */
	private static function restFor($room, $mode, array $c) {
		$rest = self::restSetpoint($room, $mode);
		if ($mode === 'heat') {
			$maxHeat = isset($c['max_heat']) ? self::floor05($c['max_heat']) : 26.0;
			$rest = min($rest, $maxHeat);
		} else {
			$minCool = isset($c['min_cool']) ? self::ceil05($c['min_cool']) : 20.0;
			$rest = max($rest, $minCool);
		}
		return self::bound($rest, self::SETPOINT_MIN, self::SETPOINT_MAX);
	}

	/** Groupes présents, dans l'ordre d'apparition. */
	private static function groupNames(array $clims) {
		$out = array();
		foreach ($clims as $c) {
			$g = (string) $c['group'];
			if (!in_array($g, $out, true)) {
				$out[] = $g;
			}
		}
		return $out;
	}

	/** Splits d'un groupe, par id croissant. */
	private static function members(array $clims, $g) {
		$out = array();
		foreach ($clims as $c) {
			if ((string) $c['group'] === (string) $g) {
				$out[] = $c;
			}
		}
		usort($out, function ($a, $b) {
			return (int) $a['id'] - (int) $b['id'];
		});
		return $out;
	}

	/** Journée d'un groupe (démarré, arrêté, dernier pas). */
	private static function groupState(array $mem, $g) {
		$def = array('started' => 0, 'stopped' => 0, 'last_step' => 0, 'pw' => null, 'pw_since' => 0);
		return isset($mem['groups'][$g]) ? array_merge($def, $mem['groups'][$g]) : $def;
	}

	/** Mode du groupe : celui de la saison, sinon (mi-saison) le commutateur du premier split du groupe. */
	private static function groupMode(array $clims, array $ctx, $g) {
		$season = isset($ctx['season']) ? $ctx['season'] : 'off';
		if ($season === 'heat' || $season === 'cool') {
			return $season;
		}
		$members = self::members($clims, $g);
		return (!empty($members) && isset($members[0]['midseason']) && $members[0]['midseason'] === 'cool') ? 'cool' : 'heat';
	}

	/** Modes lus de tous les splits du groupe (rouges compris, fournis par le moteur), sinon ceux des splits reçus. */
	private static function groupModes(array $clims, array $ctx, $g) {
		if (isset($ctx['group_modes'][$g]) && is_array($ctx['group_modes'][$g])) {
			return $ctx['group_modes'][$g];
		}
		$modes = array();
		foreach (self::members($clims, $g) as $c) {
			if (isset($c['mode_read']) && $c['mode_read'] !== null) {
				$modes[] = (string) $c['mode_read'];
			}
		}
		return $modes;
	}

	/** Valeur en °C pour les avis : virgule décimale, sans « ,0 » (23 ; 21,5). */
	public static function fmt($v) {
		$s = number_format((float) $v, 1, ',', '');
		return (substr($s, -2) === ',0') ? substr($s, 0, -2) : $s;
	}

	/** Libellé d'un mode. */
	private static function modeLabel($mode) {
		return ($mode === 'cool') ? 'Froid' : 'Chaud';
	}
}
