<?php
/**
 * Comparaison de l'énergie du jour avec le total de la veille (flèches du schéma). Classe pure, sans Jeedom.
 * Historique : array('d' => jour Ymd, 'last' => dernier relevé du jour, 'y' => total d'hier), chacun array(clé => kWh).
 */
class energyManagerDayCmp {

	const TOL = 1.0;    // kWh - écart en dessous duquel les deux jours sont dits égaux

	/**
	 * Garde le dernier relevé de chaque compteur. Au changement de jour, le dernier relevé de la veille devient « hier »
	 * (si l'historique date bien de la veille, sinon hier est vide).
	 * @param array $_values clé => kWh (null ou illisible : ignoré, l'ancien relevé reste)
	 */
	public static function step(array $_hist, $_now, array $_values) {
		$day = date('Ymd', (int) $_now);
		$h = array('d' => isset($_hist['d']) ? (string) $_hist['d'] : '', 'last' => (isset($_hist['last']) && is_array($_hist['last'])) ? $_hist['last'] : array(),
			'y' => (isset($_hist['y']) && is_array($_hist['y'])) ? $_hist['y'] : array());
		if ($h['d'] !== $day) {
			$h['y'] = ($h['d'] === date('Ymd', (int) $_now - 86400)) ? $h['last'] : array();
			$h['last'] = array();
			$h['d'] = $day;
		}
		foreach ($_values as $k => $v) {
			if ($v !== null && is_numeric($v)) {
				$h['last'][$k] = (float) $v;
			}
		}
		return $h;
	}

	/**
	 * Écart entre l'énergie du jour et le total d'hier.
	 * @return array clé => array('dir' => 1 plus haut, -1 plus bas, 0 égal à 1 kWh près ; 'd' => écart en kWh) ; clé absente si pas de donnée comparable
	 */
	public static function compare(array $_hist, $_now, array $_values) {
		$out = array();
		if (!isset($_hist['d'], $_hist['y']) || (string) $_hist['d'] !== date('Ymd', (int) $_now) || !is_array($_hist['y'])) {
			return $out;
		}
		foreach ($_values as $k => $v) {
			if ($v === null || !is_numeric($v) || !isset($_hist['y'][$k]) || !is_numeric($_hist['y'][$k])) {
				continue;
			}
			$d = round((float) $v - (float) $_hist['y'][$k], 3);
			$out[$k] = array('dir' => (abs($d) <= self::TOL + 1e-9) ? 0 : (($d > 0) ? 1 : -1), 'd' => $d);
		}
		return $out;
	}
}
