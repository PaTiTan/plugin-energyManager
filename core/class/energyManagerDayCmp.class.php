<?php
/**
 * Comparaison de l'énergie du jour avec celle de la veille à la même heure (flèches du schéma). Classe pure, sans Jeedom.
 * Historique : array('d' => jour Ymd, 't' => aujourd'hui, 'y' => hier), chacun array(clé => array(quart d'heure => kWh)).
 */
class energyManagerDayCmp {

	const SLOT = 900;   // s - un relevé par quart d'heure
	const TOL = 1.0;    // kWh - écart en dessous duquel les deux jours sont dits égaux

	private static function slotOf($_now) {
		$sec = $_now - mktime(0, 0, 0, (int) date('n', $_now), (int) date('j', $_now), (int) date('Y', $_now));
		return array((int) floor($sec / self::SLOT), (int) ($sec % self::SLOT));
	}

	/**
	 * Ajoute les compteurs du moment : le premier relevé de chaque quart d'heure est gardé. Au changement de jour, aujourd'hui devient hier
	 * (si l'historique date bien de la veille, sinon hier est vide).
	 * @param array $_values clé => kWh (null ou illisible : ignoré)
	 */
	public static function step(array $_hist, $_now, array $_values) {
		$day = date('Ymd', (int) $_now);
		$h = array('d' => isset($_hist['d']) ? (string) $_hist['d'] : '', 't' => (isset($_hist['t']) && is_array($_hist['t'])) ? $_hist['t'] : array(), 'y' => (isset($_hist['y']) && is_array($_hist['y'])) ? $_hist['y'] : array());
		if ($h['d'] !== $day) {
			$h['y'] = ($h['d'] === date('Ymd', (int) $_now - 86400)) ? $h['t'] : array();
			$h['t'] = array();
			$h['d'] = $day;
		}
		$s = self::slotOf((int) $_now);
		foreach ($_values as $k => $v) {
			if ($v === null || !is_numeric($v)) {
				continue;
			}
			if (!isset($h['t'][$k][$s[0]])) {
				$h['t'][$k][$s[0]] = (float) $v;
			}
		}
		return $h;
	}

	/**
	 * Écart avec hier à la même heure (valeur d'hier interpolée entre deux relevés voisins).
	 * @return array clé => array('dir' => 1 plus haut, -1 plus bas, 0 égal à 1 kWh près ; 'd' => écart en kWh) ; clé absente si pas de donnée comparable
	 */
	public static function compare(array $_hist, $_now, array $_values) {
		$out = array();
		if (!isset($_hist['d'], $_hist['y']) || (string) $_hist['d'] !== date('Ymd', (int) $_now) || !is_array($_hist['y'])) {
			return $out;
		}
		$s = self::slotOf((int) $_now);
		$frac = $s[1] / self::SLOT;
		foreach ($_values as $k => $v) {
			if ($v === null || !is_numeric($v) || !isset($_hist['y'][$k]) || !is_array($_hist['y'][$k])) {
				continue;
			}
			$y = $_hist['y'][$k];
			$y0 = isset($y[$s[0]]) ? (float) $y[$s[0]] : null;
			$y1 = isset($y[$s[0] + 1]) ? (float) $y[$s[0] + 1] : null;
			if ($y0 !== null && $y1 !== null) {
				$ref = $y0 + ($y1 - $y0) * $frac;
			} elseif ($y0 !== null || $y1 !== null) {
				$ref = ($y0 !== null) ? $y0 : $y1;
			} else {
				continue;
			}
			$d = round((float) $v - $ref, 3);
			$out[$k] = array('dir' => (abs($d) <= self::TOL + 1e-9) ? 0 : (($d > 0) ? 1 : -1), 'd' => $d);
		}
		return $out;
	}
}
