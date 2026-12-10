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
 * à partir de leur topic (et de la valeur envoyée pour les modes), et fournit les petits
 * calculs de consigne (arrondis au demi-degré, consigne de repos, plafond).
 */
class energyManagerClim {

	/** Consigne mini et maxi acceptée par les splits (°C). */
	const SETPOINT_MIN = 16;
	const SETPOINT_MAX = 31;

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
	 * @param float $origin consigne d'origine (celle de l'utilisateur)
	 * @param string $mode 'heat' ou 'cool'
	 * @param float $comfort écart de confort maximal accepté
	 * @param float $maxHeat garde-fou haut en Chaud
	 * @param float $minCool garde-fou bas en Froid
	 */
	public static function ceiling($origin, $mode, $comfort, $maxHeat, $minCool) {
		if ($mode === 'heat') {
			$v = min(((float) $origin) + $comfort, $maxHeat, self::SETPOINT_MAX);
		} else {
			$v = max(((float) $origin) - $comfort, $minCool, self::SETPOINT_MIN);
		}
		return self::round05($v);
	}
}
