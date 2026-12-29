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
 * Habitudes de consommation de la maison (hors équipements du plugin), apprises sur l'historique Jeedom.
 *
 * Classe PURE : aucune fonction Jeedom. Énergie par heure (kWh), grille 7 jours x 24 heures (jour 0 = lundi),
 * chaque case = médiane des mêmes jour et heure sur les dernières semaines. Heures et jours en heure locale (date()).
 */
class energyManagerHabits {

	const MIN_COVER = 0.8;    // part d'une heure qui doit être couverte par des mesures
	const MIN_HOURS = 20;     // heures mesurées pour qu'un jour compte
	const MIN_VALUES = 3;     // valeurs pour qu'une case de la grille soit connue
	const MIN_DAYS = 7;       // jours retenus pour qu'une grille existe

	/**
	 * Énergie de chaque heure de [$from ; $to[ d'après une série de puissances.
	 * @param array $series liste de array(horodatage, W) triée ; une valeur vaut jusqu'au point suivant
	 * @return array horodatage du début de l'heure => kWh, pour les heures couvertes à au moins 80 %
	 */
	public static function hourlyKwh(array $series, $from, $to) {
		$out = array();
		$n = count($series);
		if ($n === 0) {
			return $out;
		}
		$i = 0;
		for ($h = (int) $from; $h < (int) $to; $h += 3600) {
			$end = $h + 3600;
			$ws = 0.0;
			$covered = 0;
			// avance jusqu'au dernier point au plus tard au début de l'heure
			while ($i + 1 < $n && (int) $series[$i + 1][0] <= $h) {
				$i++;
			}
			$j = $i;
			while ($j < $n && (int) $series[$j][0] < $end) {
				$start = max($h, (int) $series[$j][0]);
				$stop = ($j + 1 < $n) ? min($end, (int) $series[$j + 1][0]) : $end;
				if ($stop > $start) {
					$ws += max(0.0, (float) $series[$j][1]) * ($stop - $start);
					$covered += $stop - $start;
				}
				$j++;
			}
			if ($covered >= self::MIN_COVER * 3600) {
				// énergie mesurée ramenée à l'heure entière (moyenne sur la partie couverte)
				$out[$h] = $ws / $covered * 3600 / 3600000;
			}
		}
		return $out;
	}

	/**
	 * Énergie de chaque heure de [$from ; $to[ d'après un COMPTEUR en kWh (cumulé, ou remis à zéro chaque jour).
	 * Entre deux relevés, l'énergie est la différence ; une baisse du compteur est une remise à zéro (l'énergie d'après compte entière) ;
	 * l'énergie d'un intervalle est placée dans les 15 dernières minutes avant le relevé (partagée entre ses heures au prorata du temps). Une valeur reste valable jusqu'au relevé suivant.
	 * @param array $series liste de array(horodatage, kWh) triée
	 * @return array horodatage du début de l'heure => kWh, pour les heures couvertes à au moins 80 % (avant le premier relevé : absentes)
	 */
	public static function hourlyFromCounter(array $series, $from, $to) {
		$out = array();
		$n = count($series);
		if ($n === 0) {
			return $out;
		}
		$from = (int) $from;
		$kwh = array();
		for ($i = 1; $i < $n; $i++) {
			$t0 = (int) $series[$i - 1][0];
			$t1 = (int) $series[$i][0];
			if ($t1 <= $t0) {
				continue;
			}
			$d = ((float) $series[$i][1] >= (float) $series[$i - 1][1]) ? (float) $series[$i][1] - (float) $series[$i - 1][1] : (float) $series[$i][1];
			if ($d <= 0) {
				continue;
			}
			// l'historique n'enregistre un point que quand la valeur change : après un silence, l'énergie est arrivée juste avant ce relevé
			$s0 = max($t0, $t1 - 900);
			for ($h = $from + (int) floor(($s0 - $from) / 3600) * 3600; $h < $t1; $h += 3600) {
				$a = max($s0, $h);
				$b = min($t1, $h + 3600);
				if ($b > $a) {
					$kwh[$h] = (isset($kwh[$h]) ? $kwh[$h] : 0.0) + $d * ($b - $a) / ($t1 - $s0);
				}
			}
		}
		$first = (int) $series[0][0];
		for ($h = $from; $h < (int) $to; $h += 3600) {
			$covered = $h + 3600 - max($h, $first);
			if ($covered >= self::MIN_COVER * 3600) {
				$out[$h] = (isset($kwh[$h]) ? $kwh[$h] : 0.0) * 3600 / $covered;
			}
		}
		return $out;
	}

	/**
	 * Valeur d'un compteur d'énergie convertie en kWh d'après l'unité de sa commande Jeedom (Wh, kWh, MWh ; sans unité : kWh).	
	 * @return float|null null si la valeur n'est pas numérique
	 */
	public static function toKwh($_value, $_unit) {
		if (!is_numeric($_value)) {
			return null;
		}
		$u = strtolower(trim((string) $_unit));
		if ($u === 'wh') {
			return (float) $_value / 1000;
		}
		if ($u === 'mwh') {
			return (float) $_value * 1000;
		}
		return (float) $_value;
	}

	/**
	 * Un équipement dont l'énergie dépasse celle de la maison entière sur la période a un historique faux
	 * (valeur qui ne revient jamais à 0, mauvaise unité) : on ne le retire pas, il viderait la maison.
	 */
	public static function incoherent(array $source, array $house) {
		return count($source) > 0 && array_sum($source) > array_sum($house);
	}

	/**
	 * Heures où le plugin pilote les clims : de $morningMin (minute du jour) jusqu'au soir du jour + $marginMin (arrêt du soir),
	 * heure pleine suivante comprise si elle est entamée. Seules ces heures de la série d'une clim sont gardées : en dehors, la clim
	 * (allumée à la main, l'été surtout) reste dans la consommation de la maison apprise, car aucune prévision ne la compte.
	 * @param array $hourly horodatage du début de l'heure => kWh
	 * @param array $eveningByDay « Ymd » => minute du soir de ce jour ; $defaultEvening pour les jours absents
	 */
	public static function pilotedHours(array $hourly, $morningMin, array $eveningByDay, $defaultEvening, $marginMin = 30) {
		$out = array();
		$fromHour = (int) floor((int) $morningMin / 60);
		foreach ($hourly as $ts => $kwh) {
			$day = date('Ymd', (int) $ts);
			$evening = isset($eveningByDay[$day]) ? (int) $eveningByDay[$day] : (int) $defaultEvening;
			$h = (int) date('G', (int) $ts);
			if ($h >= $fromHour && $h < (int) ceil(($evening + (int) $marginMin) / 60)) {
				$out[$ts] = $kwh;
			}
		}
		return $out;
	}

	const SKEW_MIN = 0.1;     // kWh - moyenne minimale de deux heures mises en commun : en dessous, il n'y avait rien à reprendre
	const SKEW_PART = 0.15;   // part de la maison sous laquelle un reste est suspect (équipement retiré dans la mauvaise heure)

	/**
	 * Maison moins équipements, heure par heure (heure absente chez un équipement = 0), jamais négatif.
	 * Le compteur d'un équipement et la mesure de la maison ne tombent pas toujours dans la même heure : l'heure où on lui en retire trop
	 * se vide, sa voisine en garde trop. Leur somme est juste : une heure vidée est donc mise en commun avec sa voisine la plus chargée ;
	 * s'il n'y a rien à y reprendre, elle est inconnue (absente) plutôt que comptée à zéro.
	 */
	public static function subtract(array $house, array $others) {
		$out = array();
		$raw = array();
		foreach ($house as $ts => $kwh) {
			$raw[$ts] = (float) $kwh;
			foreach ($others as $o) {
				$raw[$ts] -= isset($o[$ts]) ? (float) $o[$ts] : 0.0;
			}
		}
		$done = array();
		foreach ($house as $ts => $kwh) {
			$v = (float) $kwh;
			foreach ($others as $o) {
				if (isset($o[$ts])) {
					$v -= (float) $o[$ts];
				}
			}
			if (isset($done[$ts])) {
				continue; // déjà mise en commun avec l'heure d'avant
			}
			if ($v < (float) $kwh && $v < self::SKEW_PART * (float) $kwh) {
				$best = null;
				foreach (array($ts - 3600, $ts + 3600) as $n) {
					if (isset($raw[$n]) && !isset($done[$n]) && ($best === null || $raw[$n] > $raw[$best])) {
						$best = $n;
					}
				}
				$mean = ($best === null) ? null : ($v + $raw[$best]) / 2;
				if ($mean !== null && $mean >= self::SKEW_MIN) {
					$out[$ts] = $mean;
					$out[$best] = $mean;
					$done[$ts] = true;
					$done[$best] = true;
				}
				continue;
			}
			$out[$ts] = max(0.0, $v);
		}
		ksort($out);
		return $out;
	}

	/**
	 * Grille 7 x 24 des médianes, sur les $weeks semaines avant $todayStart.
	 * @param array $hourly horodatage du début de l'heure => kWh
	 * @param array $exclude dates « Ymd » à écarter (absences)
	 * @return array grid (168 valeurs ou null), days (jours retenus), complete (presque toutes les semaines)
	 */
	public static function grid(array $hourly, $weeks, $todayStart, array $exclude = array()) {
		$weeks = max(1, (int) $weeks);
		$from = (int) $todayStart - $weeks * 7 * 86400;
		$byDay = array();
		foreach ($hourly as $ts => $kwh) {
			$ts = (int) $ts;
			if ($ts < $from || $ts >= (int) $todayStart || !is_numeric($kwh)) {
				continue;
			}
			$byDay[date('Ymd', $ts)][(int) date('G', $ts)] = array('wd' => (int) date('N', $ts) - 1, 'kwh' => (float) $kwh);
		}
		$cells = array();
		$days = 0;
		foreach ($byDay as $day => $hours) {
			if (count($hours) < self::MIN_HOURS || in_array((string) $day, $exclude, true)) {
				continue;
			}
			$days++;
			foreach ($hours as $hh => $v) {
				$cells[$v['wd'] * 24 + $hh][] = $v['kwh'];
			}
		}
		if ($days < self::MIN_DAYS) {
			return array('grid' => null, 'days' => $days, 'complete' => false);
		}
		$grid = array_fill(0, 168, null);
		foreach ($cells as $k => $vals) {
			if (count($vals) >= self::MIN_VALUES) {
				$grid[$k] = self::median($vals);
			}
		}
		return array('grid' => $grid, 'days' => $days, 'complete' => $days >= $weeks * 7 - 2);
	}

	/** Case de la grille ; sinon médiane de cette heure sur les autres jours ; sinon le talon (kWh). */
	public static function cell(array $grid, $weekday, $hour, $talonKwh) {
		$k = (int) $weekday * 24 + (int) $hour;
		if (isset($grid[$k]) && is_numeric($grid[$k])) {
			return (float) $grid[$k];
		}
		$vals = array();
		for ($d = 0; $d < 7; $d++) {
			$v = isset($grid[$d * 24 + (int) $hour]) ? $grid[$d * 24 + (int) $hour] : null;
			if (is_numeric($v)) {
				$vals[] = (float) $v;
			}
		}
		return count($vals) ? self::median($vals) : (float) $talonKwh;
	}

	/** Les 24 heures d'un jour de la semaine (grille null : talon partout). */
	public static function day($grid, $weekday, $talonKwh) {
		$out = array();
		for ($h = 0; $h < 24; $h++) {
			$out[] = is_array($grid) ? self::cell($grid, $weekday, $h, $talonKwh) : (float) $talonKwh;
		}
		return $out;
	}

	/** Grille en texte « v;v;…;v » (168 valeurs, 3 décimales, vide = inconnue) : jamais de JSON dans la configuration Jeedom. */
	public static function toText(array $grid) {
		$parts = array();
		for ($k = 0; $k < 168; $k++) {
			$v = isset($grid[$k]) ? $grid[$k] : null;
			$parts[] = is_numeric($v) ? sprintf('%.3f', (float) $v) : '';
		}
		return implode(';', $parts);
	}

	/** Lecture du texte de la grille ; null s'il n'a pas 168 champs. */
	public static function fromText($text) {
		$parts = explode(';', (string) $text);
		if (count($parts) !== 168) {
			return null;
		}
		$grid = array();
		foreach ($parts as $p) {
			$p = trim($p);
			$grid[] = is_numeric($p) ? (float) $p : null;
		}
		return $grid;
	}

	private static function median(array $values) {
		sort($values);
		$n = count($values);
		if ($n === 0) {
			return 0.0;
		}
		return ($n % 2) ? (float) $values[intdiv($n, 2)] : ((float) $values[$n / 2 - 1] + (float) $values[$n / 2]) / 2;
	}
}
