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
 * Plan heure par heure, de maintenant jusqu'au lendemain 24:00, et ses textes.
 *
 * Classe PURE : aucune fonction Jeedom. Heure par heure : soleil (prévision pessimiste) moins consommation habituelle ;
 * le ballon est servi d'abord en soleil direct ; le reste charge la batterie (avec ses pertes, jusqu'à la cible) ou est
 * perdu ; un manque est pris sur la batterie (jusqu'au SOC mini) sauf garde, puis acheté à EDF (heure creuse ou pleine).
 * Le ballon resté froid est chauffé sur EDF pendant l'heure creuse de l'après-midi, batterie gardée.
 * Période grise : à l'heure du matin, si le SOC du soir serait sous la réserve, la batterie est gardée jusqu'à réserve + marge.
 */
class energyManagerPlan {

	const DAYS = array('lundi', 'mardi', 'mercredi', 'jeudi', 'vendredi', 'samedi', 'dimanche');

	/**
	 * @param array $in minute, soc, cap_kwh, target, soc_min, reserve, eff, charge_max, hc, hc_afternoon, today, tomorrow, ecs,
	 *                   grey, grey_morning, grey_margin, grey_floor (SOC sous lequel la garde est totale, 100 = toujours), evening (voir le plan d'implémentation v0.17)
	 * @return array days (aujourd'hui, demain), soc_now
	 */
	public static function build(array $in) {
		$p = array_merge(array('minute' => 0, 'soc' => 50, 'cap_kwh' => 16, 'target' => 100, 'soc_min' => 10, 'reserve' => 50, 'eff' => 0.85,
			'charge_max' => 3680, 'hc' => array(), 'hc_afternoon' => null, 'today' => array(), 'tomorrow' => array(), 'ecs' => array(),
			'grey' => false, 'grey_morning' => 360, 'grey_margin' => 5, 'evening' => 1140, 'hold_hours' => array(), 'grey_floor' => 100), $in);
		// heures où la batterie est gardée (garde des heures creuses de la nuit, v0.19) : index jour × 24 + heure
		$holdSet = array_flip(array_map('intval', is_array($p['hold_hours']) ? $p['hold_hours'] : array()));
		$p['ec'] = sqrt(max(0.5, min(1.0, (float) $p['eff'])));
		$p['cap_kwh'] = max(1.0, (float) $p['cap_kwh']);
		$minute = max(0, min(1439, (int) $p['minute']));
		$st = array('soc' => (float) $p['soc'], 'hold' => !empty($p['grey']));
		$days = array();
		foreach (array(0, 1) as $d) {
			$src = ($d === 0) ? $p['today'] : $p['tomorrow'];
			$sun = (isset($src['sun']) && is_array($src['sun'])) ? array_values($src['sun']) : null;
			$cons = (isset($src['cons']) && is_array($src['cons'])) ? array_values($src['cons']) : array_fill(0, 24, 0.0);
			$needs = array();
			foreach ($p['ecs'] as $e) {
				// 'loan' (W, facultatif) : prêt manuel de la batterie au ballon (curseur de sa case), appliqué pendant sa chauffe EDF de l'heure creuse
				$needs[] = array('kw' => max(0.0, (float) $e['power']) / 1000, 'need' => max(0.0, (float) ($d === 0 ? $e['today'] : $e['tomorrow'])),
					'loan' => (isset($e['loan']) && is_numeric($e['loan'])) ? max(0.0, (float) $e['loan']) / 1000 : 0.0);
			}
			$day = array('sun' => $sun, 'cons' => $cons, 'soc' => array_fill(0, 25, null), 'edf_hc' => 0.0, 'edf_hp' => 0.0, 'lost' => 0.0,
				'full_at' => null, 'grey_from' => null, 'evening_soc' => null, 'known' => ($sun !== null),
				'mix' => array_fill(0, 24, null)); // v0.29 : par heure, array(soleil direct, batterie, EDF) en kW pour la maison seule
			$startH = ($d === 0) ? intdiv($minute, 60) : 0;
			$frac0 = ($d === 0) ? 1 - ($minute % 60) / 60 : 1.0;
			$day['soc'][$startH] = round($st['soc'], 1);
			$gm = (int) ceil((int) $p['grey_morning'] / 60);
			// le soir est une MINUTE (comme dans le moteur) : heure pleine qui le contient et part de cette heure écoulée au soir (0 : il tombe pile)
			$eveH = min(24, intdiv((int) $p['evening'], 60));
			$eveFrac = ((int) $p['evening'] % 60) / 60;
			if ($d === 0 && ($startH > $eveH || ($startH === $eveH && ($eveFrac <= 0 || ($minute % 60) / 60 >= $eveFrac)))) {
				$day['evening_soc'] = (int) round($st['soc']); // le soir est déjà passé : c'est le SOC actuel
			}
			for ($h = $startH; $h < 24; $h++) {
				$frac = ($h === $startH) ? $frac0 : 1.0;
				// période grise : décidée à l'heure du matin, d'après le SOC du soir sans garde ; jamais sans prévision de soleil
				if ($h === $gm && !$st['hold'] && $sun !== null && ($d === 1 || $startH <= $gm)) {
					$probe = $st;
					$probeNeeds = $needs;
					$probeDay = $day;
					for ($k = $h; $k < $eveH; $k++) {
						self::step($p, $probe, $probeNeeds, $probeDay, $k, 1.0, false);
					}
					if ($eveFrac > 0 && $h <= $eveH) {
						self::step($p, $probe, $probeNeeds, $probeDay, $eveH, $eveFrac, false); // jusqu'à la minute du soir
					}
					if ($probe['soc'] < (float) $p['reserve']) {
						$st['hold'] = true;
						$day['grey_from'] = $h;
						$day['grey_floor'] = (float) $p['grey_floor'];
					}
				}
				if ($st['hold'] && $st['soc'] >= (float) $p['reserve'] + (float) $p['grey_margin']) {
					$st['hold'] = false;
				}
				$before = $st['soc'];
				$holdNow = $st['hold'] || isset($holdSet[$d * 24 + $h]);
				// période grise avec plancher (comme le moteur) : en heures pleines, la batterie sert la maison jusqu'au plancher
				$p['_floor'] = ($st['hold'] && !isset($holdSet[$d * 24 + $h]) && (float) $p['grey_floor'] < 100 && !self::isHc($p['hc'], $h * 60)) ? (float) $p['grey_floor'] : null;
				// l'heure du soir, jusqu'à la minute du soir seulement (depuis maintenant si c'est l'heure en cours)
				$evePart = $eveFrac - (($d === 0 && $h === $startH) ? ($minute % 60) / 60 : 0.0);
				if ($h === $eveH && $eveFrac > 0 && $evePart > 0) {
					$eveSt = $st;
					$eveNeeds = $needs;
					$eveDay = $day;
					self::step($p, $eveSt, $eveNeeds, $eveDay, $h, $evePart, $holdNow);
					$day['evening_soc'] = (int) round($eveSt['soc']);
				}
				self::step($p, $st, $needs, $day, $h, $frac, $holdNow);
				$day['soc'][$h + 1] = round($st['soc'], 1);
				if ($day['full_at'] === null && $before < (float) $p['target'] - 0.01 && $st['soc'] >= (float) $p['target'] - 0.01) {
					$day['full_at'] = $h + 1;
				}
				if ($eveFrac <= 0 && $h + 1 === $eveH) {
					$day['evening_soc'] = (int) round($st['soc']);
				}
			}
			foreach (array('edf_hc', 'edf_hp', 'lost') as $k) {
				$day[$k] = round($day[$k], 1);
			}
			$days[] = $day;
		}
		return array('days' => $days, 'soc_now' => round((float) $p['soc'], 1));
	}

	/** Une heure (ou une fraction de l'heure en cours) de la simulation. */
	private static function step(array $p, array &$st, array &$needs, array &$day, $h, $frac, $hold) {
		$sun = ($day['sun'] !== null && isset($day['sun'][$h]) && is_numeric($day['sun'][$h])) ? (float) $day['sun'][$h] * $frac : 0.0;
		$cons = (isset($day['cons'][$h]) && is_numeric($day['cons'][$h])) ? (float) $day['cons'][$h] * $frac : 0.0;
		$net = $sun - $cons;
		$direct = min($sun, $cons);
		$give = 0.0;
		// le ballon est servi d'abord en soleil direct
		foreach ($needs as $i => $b) {
			if ($net <= 0) {
				break;
			}
			$take = min($net, $b['kw'] * $frac, $b['need']);
			$needs[$i]['need'] -= $take;
			$net -= $take;
		}
		// heure creuse de l'après-midi : le besoin restant est acheté sur EDF, batterie gardée pendant la chauffe
		$ecsEdf = false;
		$aft = $p['hc_afternoon'];
		if (is_array($aft) && count($aft) === 2 && $h * 60 >= (int) $aft[0] && $h * 60 < (int) $aft[1]) {
			foreach ($needs as $i => $b) {
				$buy = min($b['need'], $b['kw'] * $frac);
				if ($buy > 0) {
					$needs[$i]['need'] -= $buy;
					// prêt manuel : la batterie fournit jusqu'au plafond (et jusqu'à son SOC mini), EDF le reste
					$lend = 0.0;
					if ($b['loan'] > 0) {
						$avail = max(0.0, ($st['soc'] - (float) $p['soc_min']) / 100 * (float) $p['cap_kwh']) * (float) $p['ec'];
						$lend = min($buy, $b['loan'] * $frac, $avail);
						$st['soc'] -= $lend / (float) $p['ec'] / (float) $p['cap_kwh'] * 100;
					}
					$day['edf_hc'] += $buy - $lend;
					$ecsEdf = true;
				}
			}
		}
		$cap = (float) $p['cap_kwh'];
		$ec = (float) $p['ec'];
		if ($net >= 0) {
			$bat = min($net, (float) $p['charge_max'] / 1000 * $frac);
			$room = max(0.0, ((float) $p['target'] - $st['soc']) / 100 * $cap) / $ec; // énergie côté maison que la batterie peut encore prendre
			$absorbed = min($bat, $room);
			$st['soc'] += $absorbed * $ec / $cap * 100;
			$day['lost'] += $net - $absorbed;
			self::mix($day, $h, $frac, $direct, 0.0, 0.0);
			return;
		}
		$deficit = -$net;
		$floor = ($hold && isset($p['_floor'])) ? max((float) $p['soc_min'], (float) $p['_floor']) : null;
		if ((!$hold || $floor !== null) && !$ecsEdf) {
			$avail = max(0.0, ($st['soc'] - (($floor !== null) ? $floor : (float) $p['soc_min'])) / 100 * $cap) * $ec;
			$give = min($deficit, $avail);
			$st['soc'] -= $give / $ec / $cap * 100;
			$deficit -= $give;
		}
		if ($deficit > 0) {
			if (self::isHc($p['hc'], $h * 60)) {
				$day['edf_hc'] += $deficit;
			} else {
				$day['edf_hp'] += $deficit;
			}
		}
		self::mix($day, $h, $frac, $direct, $give, max(0.0, $deficit));
	}

	/** Découpage de la maison de l'heure $h : soleil direct, batterie, EDF, en kW (ramenés à l'heure pleine quand $frac < 1). */
	private static function mix(array &$day, $h, $frac, $direct, $bat, $edf) {
		if ($frac > 0) {
			$day['mix'][$h] = array(round($direct / $frac, 3), round($bat / $frac, 3), round($edf / $frac, 3));
		}
	}

	/** Minute du jour dans une plage d'heures creuses (une plage peut passer minuit). */
	private static function isHc(array $slots, $m) {
		foreach ($slots as $sl) {
			$a = (int) $sl[0];
			$b = (int) $sl[1];
			if (($a < $b && $m >= $a && $m < $b) || ($a > $b && ($m >= $a || $m < $b))) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Textes du plan : deux lignes de résumé (widget replié) et une phrase par jour (widget ouvert).
	 * @param array $ctx weekday_today, weekday_tomorrow (0 = lundi), habits ('complete'|'partial'|'none'),
	 *                   sun_n (facultatif) : soleil prévu en scénario normal, aujourd'hui et demain (kWh) ; le plan, lui, suit le scénario prudent
	 * @return array line1, line2, today, tomorrow
	 */
	public static function summary(array $plan, array $ctx) {
		$t = $plan['days'][0];
		$m = $plan['days'][1];
		$sunN = (isset($ctx['sun_n']) && is_array($ctx['sun_n'])) ? $ctx['sun_n'] : array(null, null);
		$line1 = self::battery($t, true) . ' · ' . self::edf($t, true);
		if (!$m['known']) {
			$line2 = 'Demain : prévision inconnue';
		} elseif ($m['grey_from'] !== null) {
			$line2 = 'Demain gris : période grise dès ' . $m['grey_from'] . ' h';
		} else {
			$line2 = 'Demain : ' . self::kwh(is_numeric($sunN[1] ?? null) ? $sunN[1] : array_sum($m['sun'])) . ' kWh de soleil, ' . self::battery($m, false);
		}
		$habits = isset($ctx['habits']) ? $ctx['habits'] : 'none';
		$why = (isset($ctx['sun_why']) && is_array($ctx['sun_why'])) ? $ctx['sun_why'] : array(null, null);
		$pru = (isset($ctx['prudence']) && is_string($ctx['prudence']) && $ctx['prudence'] !== '') ? $ctx['prudence'] : null;
		return array(
			'line1' => $line1,
			'line2' => $line2,
			'today' => self::dayText('Aujourd’hui', $t, isset($ctx['weekday_today']) ? (int) $ctx['weekday_today'] : 0, $habits, $sunN[0] ?? null, $why[0] ?? null, $pru, true),
			'tomorrow' => self::dayText('Demain', $m, isset($ctx['weekday_tomorrow']) ? (int) $ctx['weekday_tomorrow'] : 0, $habits, $sunN[1] ?? null, $why[1] ?? null, $pru, false),
		);
	}

	private static function dayText($label, array $d, $weekday, $habits, $sunNormal = null, $sunWhy = null, $prudence = null, $withNote = false) {
		$cons = self::kwh(array_sum($d['cons']));
		$wd = self::DAYS[max(0, min(6, $weekday))];
		$txt = $label . ' : ';
		if (!$d['known']) {
			$txt .= 'soleil inconnu (pas de prévision' . ((is_string($sunWhy) && $sunWhy !== '') ? ' : ' . $sunWhy : '') . '), ';
		} elseif (is_numeric($sunNormal)) {
			$txt .= self::kwh($sunNormal) . ' kWh de soleil prévus (' . self::kwh(array_sum($d['sun'])) . ($prudence !== null ? ' avec la prudence apprise' : ' si plus de nuages') . '), ';
		} else {
			$txt .= self::kwh(array_sum($d['sun'])) . ' kWh de soleil prévus, ';
		}
		if ($habits === 'none') {
			$txt .= 'la maison consomme environ ' . $cons . ' kWh (talon, habitudes pas encore apprises).';
		} else {
			$txt .= 'la maison en consomme ' . $cons . ' kWh d’habitude un ' . $wd . ($habits === 'partial' ? ' (habitudes partielles)' : '') . '.';
		}
		if ($d['grey_from'] !== null) {
			$txt .= ' Période grise dès ' . $d['grey_from'] . ' h : ' . ((isset($d['grey_floor']) && (float) $d['grey_floor'] < 100)
				? 'la batterie sert la maison en heures pleines jusqu’à ' . round((float) $d['grey_floor']) . ' %, puis se garde.'
				: 'la batterie se charge sans se décharger.');
		} else {
			$txt .= ' ' . ucfirst(self::battery($d, false)) . '.';
		}
		$txt .= ' ' . self::edf($d, false);
		if ($withNote && $prudence !== null) {
			$txt .= ' ' . $prudence;
		}
		return $txt;
	}

	private static function battery(array $d, $capital) {
		if ($d['full_at'] !== null) {
			return ($capital ? 'B' : 'b') . 'atterie pleine vers ' . $d['full_at'] . ' h';
		}
		if ($d['evening_soc'] !== null) {
			return ($capital ? 'B' : 'b') . 'atterie à ' . $d['evening_soc'] . ' % au soir';
		}
		return ($capital ? 'B' : 'b') . 'atterie : soir déjà passé';
	}

	private static function edf(array $d, $short) {
		$total = $d['edf_hc'] + $d['edf_hp'];
		if ($total < 0.05) {
			return $short ? 'aucun achat EDF prévu' : 'Aucun achat EDF prévu.';
		}
		if ($d['edf_hc'] < 0.05 || $d['edf_hp'] < 0.05) {
			$all = ($d['edf_hc'] < 0.05) ? ($short ? 'HP' : 'en heures pleines') : ($short ? 'tout en HC' : 'tout en heures creuses');
			return $short ? 'EDF prévu ' . self::kwh($total) . ' kWh (' . $all . ')' : 'EDF prévu : ' . self::kwh($total) . ' kWh, ' . $all . '.';
		}
		return $short
			? 'EDF prévu ' . self::kwh($total) . ' kWh (' . self::kwh($d['edf_hc']) . ' en HC)'
			: 'EDF prévu : ' . self::kwh($total) . ' kWh, dont ' . self::kwh($d['edf_hc']) . ' en heures creuses.';
	}

	/** kWh à la française : une décimale, virgule, sans « ,0 ». */
	private static function kwh($v) {
		$r = round((float) $v, 1);
		return (abs($r - round($r)) < 0.001) ? (string) (int) round($r) : str_replace('.', ',', sprintf('%.1f', $r));
	}
}
