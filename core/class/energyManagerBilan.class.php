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
 * Bilan quotidien mesuré et prudence apprise (classe pure, sans Jeedom).
 *
 * Chaque cycle, le démon appelle step() : les mesures du jour s'accumulent (W·s). À minuit le jour est clos, row() en tire une ligne
 * (kWh, coût figé au prix du jour), stockée en texte « v;v » dans la configuration (jamais de JSON). summary() en tire les jours,
 * mois et saisons du widget ; ratio() donne le rapport soleil réel / prévision Solcast que le plan utilise comme prudence.
 */
class energyManagerBilan {
	const KEEP_DAYS = 400;     // jours gardés
	const MAX_DT = 120;        // s - intervalle maximal intégré entre deux cycles
	const MIN_LEARN = 10;      // jours valables mini avant d'utiliser le rapport appris
	const WINDOW_DAYS = 30;    // fenêtre de la prudence
	const QUANTILE = 0.2;      // rapport atteint ou dépassé 4 jours sur 5
	const MIN_FORECAST = 1.0;  // kWh - prévision du matin mini pour compter un jour
	const CALIB_DAYS = 14;     // fenêtre de l'étalonnage de la prévision normale
	const CALIB_MIN = 5;       // jours valables mini avant d'étalonner

	/** Prix du kWh saisi (« 0.25 » ou « 0,25 ») ; null s'il est vide, illisible ou nul. */
	public static function price($_raw) {
		$v = str_replace(',', '.', trim((string) $_raw));
		return (is_numeric($v) && (float) $v > 0) ? (float) $v : null;
	}

	private static function fresh($_day) {
		return array('day' => $_day, 't' => 0, 'hp' => 0.0, 'hc' => 0.0, 'exp' => 0.0, 'pv' => 0.0, 'hid' => 0.0, 'bin' => 0.0, 'bout' => 0.0, 'secs' => 0,
			'ms' => array('R' => 0, 'S' => 0, 'D' => 0), 'soc0' => null, 'soc1' => null, 'fc' => null, 'p_hp' => null, 'p_hc' => null);
	}

	/**
	 * Intègre un échantillon dans le jour en cours.
	 * @param array $_d accumulateur du jour (vide au tout premier appel)
	 * @param array $_s pv, hidden (W bridés estimés), grid (W, > 0 = achat), batt (W, > 0 = charge), soc, mode (R réel, S simulation, D désactivé),
	 *                  slot (HC|HP), fc (prévision normale du jour, kWh), p_hp, p_hc (prix du kWh)
	 * @return array d (accumulateur), closed (accumulateur du jour qui vient de se terminer, ou null)
	 */
	public static function step(array $_d, $_now, array $_s) {
		$day = date('Ymd', $_now);
		$closed = null;
		if (!isset($_d['day']) || $_d['day'] !== $day) {
			if (isset($_d['day'])) {
				$closed = $_d;
			}
			$_d = self::fresh($day);
		}
		$dt = ((int) $_d['t'] > 0) ? min(self::MAX_DT, max(0, (int) $_now - (int) $_d['t'])) : 0;
		$_d['t'] = (int) $_now;
		if ($dt > 0) {
			if (isset($_s['grid']) && is_numeric($_s['grid'])) {
				$g = (float) $_s['grid'];
				$_d[(isset($_s['slot']) && $_s['slot'] === 'HC') ? 'hc' : 'hp'] += max(0.0, $g) * $dt;
				$_d['exp'] += max(0.0, -$g) * $dt;
				$_d['secs'] += $dt;
			}
			if (isset($_s['pv']) && is_numeric($_s['pv'])) {
				$_d['pv'] += max(0.0, (float) $_s['pv']) * $dt;
				$_d['hid'] += (isset($_s['hidden']) && is_numeric($_s['hidden'])) ? max(0.0, (float) $_s['hidden']) * $dt : 0.0;
			}
			if (isset($_s['batt']) && is_numeric($_s['batt'])) {
				$_d['bin'] += max(0.0, (float) $_s['batt']) * $dt;
				$_d['bout'] += max(0.0, -(float) $_s['batt']) * $dt;
			}
			if (isset($_s['mode'], $_d['ms'][$_s['mode']])) {
				$_d['ms'][$_s['mode']] += $dt;
			}
		}
		if (isset($_s['soc']) && is_numeric($_s['soc'])) {
			if ($_d['soc0'] === null) {
				$_d['soc0'] = (float) $_s['soc'];
			}
			$_d['soc1'] = (float) $_s['soc'];
		}
		if (isset($_s['fc']) && is_numeric($_s['fc']) && ($_d['fc'] === null || (float) $_s['fc'] > (float) $_d['fc'])) {
			$_d['fc'] = (float) $_s['fc']; // la prévision restante baisse au fil du jour : le maximum est celle du matin
		}
		foreach (array('p_hp', 'p_hc') as $k) {
			if (isset($_s[$k]) && is_numeric($_s[$k]) && (float) $_s[$k] > 0) {
				$_d[$k] = (float) $_s[$k];
			}
		}
		return array('d' => $_d, 'closed' => $closed);
	}

	/** Ligne de jour (kWh, € figés au prix du jour) d'un accumulateur. */
	public static function row(array $_d) {
		$k = 1 / 3600000;
		$hp = round((float) $_d['hp'] * $k, 3);
		$hc = round((float) $_d['hc'] * $k, 3);
		$best = 'R';
		foreach (array('R', 'S', 'D') as $m) {
			if ((int) $_d['ms'][$m] > (int) $_d['ms'][$best]) {
				$best = $m;
			}
		}
		return array('day' => (string) $_d['day'], 'hp' => $hp, 'hc' => $hc, 'exp' => round((float) $_d['exp'] * $k, 3), 'pv' => round((float) $_d['pv'] * $k, 3),
			'hid' => round((float) $_d['hid'] * $k, 3), 'bin' => round((float) $_d['bin'] * $k, 3), 'bout' => round((float) $_d['bout'] * $k, 3),
			'soc0' => ($_d['soc0'] === null) ? null : round((float) $_d['soc0'], 1), 'soc1' => ($_d['soc1'] === null) ? null : round((float) $_d['soc1'], 1),
			'cost' => ($_d['p_hp'] !== null && $_d['p_hc'] !== null) ? round($hp * (float) $_d['p_hp'] + $hc * (float) $_d['p_hc'], 2) : null,
			'ok' => ((int) $_d['secs'] * 5 >= 4 * 86400) ? 1 : 0, 'mode' => $best, 'fc' => ($_d['fc'] === null) ? null : round((float) $_d['fc'], 2));
	}

	/** Ligne texte « day;hp;hc;exp;pv;hid;bin;bout;soc0;soc1;cost;ok;mode;fc » (champ vide = inconnu). */
	public static function format(array $_r) {
		$n = function ($v, $d) {
			return ($v === null) ? '' : number_format((float) $v, $d, '.', '');
		};
		return implode(';', array($_r['day'], $n($_r['hp'], 3), $n($_r['hc'], 3), $n($_r['exp'], 3), $n($_r['pv'], 3), $n($_r['hid'], 3), $n($_r['bin'], 3),
			$n($_r['bout'], 3), $n($_r['soc0'], 1), $n($_r['soc1'], 1), $n($_r['cost'], 2), (int) $_r['ok'], $_r['mode'], $n($_r['fc'], 2)));
	}

	/** Lignes du texte de configuration (plus ancienne d'abord) ; une ligne illisible est ignorée. */
	public static function parse($_text) {
		$out = array();
		foreach (explode('|', (string) $_text) as $line) {
			$f = explode(';', trim($line));
			if (count($f) !== 14 || !preg_match('/^\d{8}$/', $f[0]) || !in_array($f[12], array('R', 'S', 'D'), true) || !in_array($f[11], array('0', '1'), true)) {
				continue;
			}
			$bad = false;
			foreach (array(1, 2, 3, 4, 5, 6, 7) as $i) {
				$bad = $bad || !is_numeric($f[$i]);
			}
			foreach (array(8, 9, 10, 13) as $i) {
				$bad = $bad || ($f[$i] !== '' && !is_numeric($f[$i]));
			}
			if ($bad) {
				continue;
			}
			$o = function ($v) {
				return ($v === '') ? null : (float) $v;
			};
			$out[] = array('day' => $f[0], 'hp' => (float) $f[1], 'hc' => (float) $f[2], 'exp' => (float) $f[3], 'pv' => (float) $f[4], 'hid' => (float) $f[5],
				'bin' => (float) $f[6], 'bout' => (float) $f[7], 'soc0' => $o($f[8]), 'soc1' => $o($f[9]), 'cost' => $o($f[10]), 'ok' => (int) $f[11], 'mode' => $f[12], 'fc' => $o($f[13]));
		}
		usort($out, function ($a, $b) {
			return strcmp($a['day'], $b['day']);
		});
		return $out;
	}

	/** Texte de configuration avec cette ligne (celle du même jour est remplacée) ; 400 jours au plus. */
	public static function addRow($_text, array $_r) {
		$rows = array();
		foreach (self::parse($_text) as $x) {
			if ($x['day'] !== $_r['day']) {
				$rows[] = $x;
			}
		}
		$rows[] = $_r;
		usort($rows, function ($a, $b) {
			return strcmp($a['day'], $b['day']);
		});
		return implode('|', array_map(array(__CLASS__, 'format'), array_slice($rows, -self::KEEP_DAYS)));
	}

	/**
	 * Rapport « soleil atteint / prévision normale du matin » : atteint ou dépassé 4 jours sur 5 sur les 30 derniers jours
	 * (jours complets dont la prévision était d'au moins 1 kWh), jamais plus de 1. Appris dès 10 jours valables.
	 * @return array ratio (float, ou null tant qu'il y a moins de 10 jours), n (jours valables), text
	 */
	public static function ratio(array $_rows, $_now) {
		$from = date('Ymd', (int) $_now - self::WINDOW_DAYS * 86400);
		$v = array();
		foreach ($_rows as $r) {
			if ($r['ok'] === 1 && $r['fc'] !== null && $r['fc'] >= self::MIN_FORECAST && $r['day'] >= $from) {
				$v[] = ($r['pv'] + $r['hid']) / $r['fc'];
			}
		}
		$n = count($v);
		if ($n < self::MIN_LEARN) {
			return array('ratio' => null, 'n' => $n, 'text' => 'Prudence : scénario Solcast (' . $n . ' jours appris sur ' . self::MIN_LEARN . ').');
		}
		sort($v);
		$x = min(1.0, $v[min($n - 1, (int) floor(self::QUANTILE * $n))]);
		return array('ratio' => $x, 'n' => $n, 'text' => 'Prudence apprise : ' . round($x * 100) . ' % (' . $n . ' jours).');
	}

	/**
	 * Étalonnage de la prévision normale (v0.30.3) : médiane de « soleil atteint / prévision du matin » sur les 14 derniers jours
	 * (jours complets, prévision d'au moins 1 kWh), bornée à 0,5–1 : Solcast trop optimiste n'est plus cru sur parole. Dès 5 jours.
	 * Appris sur la prévision brute (colonne fc du bilan), jamais sur la prévision déjà étalonnée.
	 * @return array k (float, ou null tant qu'il y a moins de 5 jours), n (jours valables), text
	 */
	public static function calib(array $_rows, $_now) {
		$from = date('Ymd', (int) $_now - self::CALIB_DAYS * 86400);
		$v = array();
		foreach ($_rows as $r) {
			if ($r['ok'] === 1 && $r['fc'] !== null && $r['fc'] >= self::MIN_FORECAST && $r['day'] >= $from) {
				$v[] = ($r['pv'] + $r['hid']) / $r['fc'];
			}
		}
		$n = count($v);
		if ($n < self::CALIB_MIN) {
			return array('k' => null, 'n' => $n, 'text' => 'Étalonnage de la prévision : ' . $n . ' jours appris sur ' . self::CALIB_MIN . ', Solcast pris tel quel.');
		}
		sort($v);
		$med = ($n % 2 === 1) ? $v[intdiv($n, 2)] : ($v[$n / 2 - 1] + $v[$n / 2]) / 2;
		$k = min(1.0, max(0.5, $med));
		return array('k' => $k, 'n' => $n, 'text' => 'Prévision étalonnée : ' . round($k * 100) . ' % de Solcast (médiane de ' . $n . ' jours).');
	}

	/**
	 * Prévision normale (aujourd'hui et demain, total et profil horaire) × étalonnage ; le scénario pessimiste n'est jamais au-dessus.
	 * Une prévision inconnue reste inconnue.
	 */
	public static function applyCalib(array $_fc, $_k) {
		$k = min(1.0, max(0.0, (float) $_k));
		$one = function ($f) use ($k) {
			if (!is_array($f)) {
				return $f;
			}
			if (isset($f['kwh']) && is_numeric($f['kwh'])) {
				$f['kwh'] = (float) $f['kwh'] * $k;
				if (isset($f['low_kwh']) && is_numeric($f['low_kwh'])) {
					$f['low_kwh'] = min((float) $f['low_kwh'], $f['kwh']);
				}
			}
			if (isset($f['hourly']) && is_array($f['hourly'])) {
				foreach ($f['hourly'] as $h => $v) {
					$f['hourly'][$h] = is_numeric($v) ? (float) $v * $k : $v;
				}
			}
			return $f;
		};
		$out = $one($_fc);
		if (isset($_fc['tomorrow'])) {
			$out['tomorrow'] = $one($_fc['tomorrow']);
		}
		return $out;
	}

	/**
	 * Remplace le scénario pessimiste de Solcast (aujourd'hui et demain) par « prévision normale × rapport appris ».
	 * Une prévision inconnue reste inconnue : rien n'est inventé.
	 */
	public static function applyRatio(array $_fc, $_ratio) {
		$r = min(1.0, max(0.0, (float) $_ratio));
		if (isset($_fc['kwh']) && is_numeric($_fc['kwh'])) {
			$_fc['low_kwh'] = (float) $_fc['kwh'] * $r;
		}
		if (isset($_fc['tomorrow']) && is_array($_fc['tomorrow']) && isset($_fc['tomorrow']['kwh']) && is_numeric($_fc['tomorrow']['kwh'])) {
			$_fc['tomorrow']['low_kwh'] = (float) $_fc['tomorrow']['kwh'] * $r;
		}
		return $_fc;
	}

	/** Maison = solaire + achat − renvoi + décharge − charge (kWh). */
	private static function house(array $_r) {
		return $_r['pv'] + $_r['hp'] + $_r['hc'] - $_r['exp'] + $_r['bout'] - $_r['bin'];
	}

	/** Cumul d'une liste de lignes : kWh, coût, autoconsommation, autonomie, pertes de batterie (estimées), coûts moyens piloté / référence. */
	private static function agg(array $_rows, $_cap) {
		$o = array('n' => count($_rows), 'nok' => 0, 'hp' => 0.0, 'hc' => 0.0, 'exp' => 0.0, 'pv' => 0.0, 'hid' => 0.0, 'cost' => null, 'auto' => null, 'auton' => null,
			'loss' => null, 'cp' => null, 'cr' => null);
		$house = 0.0;
		$loss = null;
		$p = array();
		$r = array();
		foreach ($_rows as $x) {
			foreach (array('hp', 'hc', 'exp', 'pv', 'hid') as $k) {
				$o[$k] += $x[$k];
			}
			$house += self::house($x);
			if ($x['cost'] !== null) {
				$o['cost'] = (float) $o['cost'] + $x['cost'];
			}
			if ($x['soc0'] !== null && $x['soc1'] !== null) {
				$loss = (float) $loss + $x['bin'] - $x['bout'] - ($x['soc1'] - $x['soc0']) / 100 * $_cap;
			}
			if ($x['ok'] === 1) {
				$o['nok']++;
				if ($x['cost'] !== null) {
					if ($x['mode'] === 'R') {
						$p[] = $x['cost'];
					} else {
						$r[] = $x['cost'];
					}
				}
			}
		}
		$o['auto'] = ($o['pv'] > 0) ? (int) max(0, min(100, round(100 * ($o['pv'] - $o['exp']) / $o['pv']))) : null;
		$o['auton'] = ($house > 0) ? (int) max(0, min(100, round(100 * ($house - $o['hp'] - $o['hc']) / $house))) : null;
		$o['loss'] = ($loss === null) ? null : round($loss, 1);
		$o['cp'] = count($p) ? round(array_sum($p) / count($p), 2) : null;
		$o['cr'] = count($r) ? round(array_sum($r) / count($r), 2) : null;
		foreach (array('hp', 'hc', 'exp', 'pv', 'hid') as $k) {
			$o[$k] = round($o[$k], 3);
		}
		if ($o['cost'] !== null) {
			$o['cost'] = round($o['cost'], 2);
		}
		return $o;
	}

	/** Clé de saison : année de début + H (déc.-fév.), P, E, A ; décembre de 2026 et janvier de 2027 donnent « 2026H ». */
	private static function season($_day) {
		$y = (int) substr($_day, 0, 4);
		$m = (int) substr($_day, 4, 2);
		if ($m === 12) {
			return $y . 'H';
		}
		if ($m <= 2) {
			return ($y - 1) . 'H';
		}
		return $y . (($m <= 5) ? 'P' : (($m <= 8) ? 'E' : 'A'));
	}

	/**
	 * Données du widget : aujourd'hui puis les 7 jours précédents, 12 mois, 4 saisons, et le cumul des 30 derniers jours.
	 * @param array $_today accumulateur du jour en cours (vide si inconnu)
	 */
	public static function summary(array $_rows, array $_today, $_now, $_cap) {
		$cap = max(1.0, (float) $_cap);
		$todayRow = (isset($_today['day']) && isset($_today['ms'])) ? self::row($_today) : null;
		$closed = array();
		foreach ($_rows as $r) {
			if ($todayRow === null || $r['day'] !== $todayRow['day']) {
				$closed[] = $r;
			}
		}
		$days = array();
		if ($todayRow !== null) {
			$days[] = array_merge(array('k' => $todayRow['day'], 'm' => $todayRow['mode'], 'ok' => $todayRow['ok'], 'today' => true), self::agg(array($todayRow), $cap));
		}
		foreach (array_slice(array_reverse($closed), 0, 7) as $r) {
			$days[] = array_merge(array('k' => $r['day'], 'm' => $r['mode'], 'ok' => $r['ok'], 'today' => false), self::agg(array($r), $cap));
		}
		$all = $closed;
		if ($todayRow !== null) {
			$all[] = $todayRow;
		}
		$by = function ($key) use ($all) {
			$g = array();
			foreach ($all as $r) {
				$g[$key($r['day'])][] = $r;
			}
			return $g;
		};
		$months = array();
		$g = $by(function ($d) {
			return substr($d, 0, 6);
		});
		krsort($g);
		foreach (array_slice($g, 0, 12, true) as $k => $rs) {
			$months[] = array_merge(array('k' => (string) $k), self::agg($rs, $cap));
		}
		$seasons = array();
		$g = $by(array(__CLASS__, 'season'));
		uksort($g, function ($a, $b) {
			$o = array('P' => 1, 'E' => 2, 'A' => 3, 'H' => 4);
			return ((int) $b * 10 + $o[substr($b, -1)]) - ((int) $a * 10 + $o[substr($a, -1)]);
		});
		foreach (array_slice($g, 0, 4, true) as $k => $rs) {
			$seasons[] = array_merge(array('k' => (string) $k), self::agg($rs, $cap));
		}
		$from = date('Ymd', (int) $_now - self::WINDOW_DAYS * 86400);
		$recent = array_values(array_filter($all, function ($r) use ($from) {
			return $r['day'] >= $from;
		}));
		return array('days' => $days, 'months' => $months, 'seasons' => $seasons, 'last30' => self::agg($recent, $cap));
	}
}
