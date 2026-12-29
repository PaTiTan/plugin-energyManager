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
 * Heure du « soir » calculée : le moment où un ciel sans nuage ne donnerait plus que le talon de la maison.
 * Classe PURE : aucune fonction Jeedom.
 *
 * Modèle : puissance d'un ciel clair = K x sinus de la hauteur du soleil. K (W) est appris sur les meilleurs jours récents
 * (rapport production / sinus de la hauteur, relevé quand le soleil est assez haut) ; en attendant, la pointe du jour sert de K.
 */
class energyManagerSolar {

	const KEEP_DAYS = 14;     // jours gardés pour apprendre K
	const TOP_DAYS = 3;       // K = moyenne des meilleurs jours
	const EVENING_MIN = 840;  // 14 h : le soir n'arrive jamais avant
	const EVENING_MAX = 1320; // 22 h : ni après
	const MIN_ELEV = 10.0;    // ° : sous cette hauteur le rapport production / sinus n'est plus fiable (ombres, horizon)

	/** Hauteur du soleil en degrés (formules simplifiées NOAA) ; lat/lon en degrés, longitude positive à l'est, $utcTs horodatage Unix. */
	public static function elevation($lat, $lon, $utcTs) {
		$n = (int) gmdate('z', (int) $utcTs) + 1;
		$h = (int) gmdate('G', (int) $utcTs);
		$min = $h * 60 + (int) gmdate('i', (int) $utcTs);
		$g = 2 * M_PI / 365 * ($n - 1 + ($h - 12) / 24);
		$eq = 229.18 * (0.000075 + 0.001868 * cos($g) - 0.032077 * sin($g) - 0.014615 * cos(2 * $g) - 0.040849 * sin(2 * $g));
		$decl = 0.006918 - 0.399912 * cos($g) + 0.070257 * sin($g) - 0.006758 * cos(2 * $g) + 0.000907 * sin(2 * $g) - 0.002697 * cos(3 * $g) + 0.00148 * sin(3 * $g);
		$ha = deg2rad(($min + $eq + 4 * (float) $lon) / 4 - 180);
		$la = deg2rad((float) $lat);
		$sin = sin($la) * sin($decl) + cos($la) * cos($decl) * cos($ha);
		return rad2deg(asin(max(-1.0, min(1.0, $sin))));
	}

	/** Azimut du soleil en degrés (0 = nord, 90 = est, 180 = sud), mêmes formules que elevation() : pour retrouver les ombres dans le journal. */
	public static function azimuth($lat, $lon, $utcTs) {
		$n = (int) gmdate('z', (int) $utcTs) + 1;
		$h = (int) gmdate('G', (int) $utcTs);
		$min = $h * 60 + (int) gmdate('i', (int) $utcTs);
		$g = 2 * M_PI / 365 * ($n - 1 + ($h - 12) / 24);
		$eq = 229.18 * (0.000075 + 0.001868 * cos($g) - 0.032077 * sin($g) - 0.014615 * cos(2 * $g) - 0.040849 * sin(2 * $g));
		$decl = 0.006918 - 0.399912 * cos($g) + 0.070257 * sin($g) - 0.006758 * cos(2 * $g) + 0.000907 * sin(2 * $g) - 0.002697 * cos(3 * $g) + 0.00148 * sin(3 * $g);
		$ha = deg2rad(($min + $eq + 4 * (float) $lon) / 4 - 180);
		$la = deg2rad((float) $lat);
		$az = rad2deg(atan2(sin($ha), cos($ha) * sin($la) - tan($decl) * cos($la))) + 180;
		return fmod($az + 360, 360);
	}

	/** Puissance d'un ciel clair (W) pour un coefficient K et une hauteur du soleil ; 0 sous l'horizon. */
	public static function clearPower($k, $elev) {
		return ($elev <= 0) ? 0.0 : (float) $k * sin(deg2rad($elev));
	}

	/**
	 * Minute du jour (heure locale) à laquelle un ciel clair ne donne plus que le talon, après le midi solaire.
	 * @param array $in lat, lon (null : inconnue), ts (un horodatage du jour), tz (décalage local en minutes), k (W, null : inconnu),
	 *                  talon (W), fallback (minute de repli)
	 * @return array min (minute du jour), why (vide si calculée, sinon la raison de la valeur de repli)
	 */
	public static function evening(array $in) {
		$fb = (int) $in['fallback'];
		if (!isset($in['lat'], $in['lon']) || !is_numeric($in['lat']) || !is_numeric($in['lon'])) {
			return array('min' => $fb, 'why' => 'latitude ou longitude de Jeedom absente');
		}
		if (!isset($in['k']) || !is_numeric($in['k']) || (float) $in['k'] <= 0) {
			return array('min' => $fb, 'why' => 'production de référence pas encore connue');
		}
		$day0 = gmmktime(0, 0, 0, (int) gmdate('n', (int) $in['ts']), (int) gmdate('j', (int) $in['ts']), (int) gmdate('Y', (int) $in['ts']));
		$tz = (int) $in['tz'];
		// midi solaire : la minute locale de hauteur maximale ; on cherche ensuite la première minute où le ciel clair passe sous le talon
		$noon = 720;
		$top = -90.0;
		for ($m = 600; $m <= 900; $m += 5) {
			$e = self::elevation($in['lat'], $in['lon'], $day0 + ($m - $tz) * 60);
			if ($e > $top) {
				$top = $e;
				$noon = $m;
			}
		}
		$res = self::EVENING_MAX;
		for ($m = $noon; $m <= 1439; $m += 5) {
			$p = self::clearPower($in['k'], self::elevation($in['lat'], $in['lon'], $day0 + ($m - $tz) * 60));
			if ($p < (float) $in['talon']) {
				$res = $m;
				break;
			}
		}
		return array('min' => max(self::EVENING_MIN, min(self::EVENING_MAX, $res)), 'why' => '');
	}

	/**
	 * Heure du jour lue sur une commande info (lever ou coucher du soleil), en minutes depuis minuit ; null si illisible ou nulle.
	 * Formats : « 8:41 », « 08:41:30 », « 8h41 », nombre HMM ou HHMM (841, « 0841 », 1705), horodatage Unix (secondes, avec $tz = décalage local en minutes).
	 */
	public static function clockMinute($_v, $_tz = 0) {
		if ($_v === null || is_bool($_v)) {
			return null;
		}
		$s = trim((string) $_v);
		if (preg_match('/^(\d{1,2})\s*[:hH]\s*(\d{1,2})(?::\d{1,2})?$/', $s, $m)) {
			$h = (int) $m[1];
			$mn = (int) $m[2];
		} elseif (preg_match('/^\d+(?:\.(\d+))?$/', $s, $m)) {
			if (isset($m[1]) && trim($m[1], '0') !== '') {
				return null; // « 17.05 » : heure décimale ou HH.MM, ambigu : on ne devine pas
			}
			$n = (int) floor((float) $s);
			if ($n >= 100000) {
				$mod = (intdiv($n, 60) + (int) $_tz) % 1440;
				return ($mod < 0 ? $mod + 1440 : $mod) ?: null;
			}
			$h = intdiv($n, 100);
			$mn = $n % 100;
		} else {
			return null;
		}
		if ($h > 23 || $mn > 59) {
			return null;
		}
		return ($h * 60 + $mn) ?: null;
	}

	/** Échantillon de K : production / sinus de la hauteur ; null si le soleil est trop bas ou la production trop faible. */
	public static function kSample($pv, $elev, $minPv) {
		if ($pv === null || !is_numeric($pv) || (float) $pv < (float) $minPv || $elev < self::MIN_ELEV) {
			return null;
		}
		return (float) $pv / sin(deg2rad($elev));
	}

	/** Garde la meilleure valeur du jour, et les KEEP_DAYS derniers jours. */
	public static function kUpdate(array $st, $day, $sample) {
		$days = (isset($st['days']) && is_array($st['days'])) ? $st['days'] : array();
		if ($sample !== null && is_numeric($sample)) {
			$days[(string) $day] = max((float) $sample, isset($days[(string) $day]) ? (float) $days[(string) $day] : 0.0);
		}
		ksort($days);
		$st['days'] = array_slice($days, -self::KEEP_DAYS, null, true);
		return $st;
	}

	/** K : moyenne des meilleurs jours ; sans aucun jour appris, la pointe du jour ($todayPeak, peut être null). */
	public static function kValue(array $st, $todayPeak) {
		$days = (isset($st['days']) && is_array($st['days'])) ? array_values($st['days']) : array();
		if (count($days) === 0) {
			return ($todayPeak !== null && is_numeric($todayPeak)) ? (float) $todayPeak : null;
		}
		rsort($days);
		$top = array_slice($days, 0, self::TOP_DAYS);
		return array_sum($top) / count($top);
	}
}
