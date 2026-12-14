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
 * Période de vacances : classe pure (sans Jeedom), testée par tests/vacation_test.php.
 * Format stocké : « AAAA-MM-JJ HH:MM;AAAA-MM-JJ HH:MM » (texte : Jeedom décode toute valeur qui ressemble à du JSON).
 * Le mode démarre à l'heure de début et s'arrête à minuit au début du jour de fin : le jour du retour, le fonctionnement est normal.
 */
class energyManagerVacation {

	private static function one($_s) {
		if (!preg_match('/^\s*(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})/', (string) $_s, $m)) {
			return null;
		}
		return mktime((int) $m[4], (int) $m[5], 0, (int) $m[2], (int) $m[3], (int) $m[1]);
	}

	/** @return array|null from, to (horodatages) ou null si absent, illisible ou fin avant le début */
	public static function parse($_raw) {
		$p = explode(';', (string) $_raw);
		if (count($p) !== 2) {
			return null;
		}
		$a = self::one($p[0]);
		$b = self::one($p[1]);
		if ($a === null || $b === null || $b <= $a) {
			return null;
		}
		return array('from' => $a, 'to' => $b);
	}

	/** Fin effective : minuit au début du jour de fin ; si cela tombe avant le début, l'heure de fin saisie. */
	public static function endsAt(array $_v) {
		$midnight = mktime(0, 0, 0, (int) date('n', $_v['to']), (int) date('j', $_v['to']), (int) date('Y', $_v['to']));
		return ($midnight > $_v['from']) ? $midnight : (int) $_v['to'];
	}

	public static function isActive($_v, $_now) {
		return is_array($_v) && $_now >= $_v['from'] && $_now < self::endsAt($_v);
	}

	public static function ended($_v, $_now) {
		return is_array($_v) && $_now >= self::endsAt($_v);
	}

	/** « du 20/12 07:00 au 01/01 » */
	public static function label($_v) {
		if (!is_array($_v)) {
			return '';
		}
		return 'du ' . date('d/m H:i', $_v['from']) . ' au ' . date('d/m', $_v['to']);
	}

	/**
	 * Contenu de la commande « Vacances » : « off » (annuler) ou « début;fin » (valeurs d'un champ datetime-local).
	 * @return string|null « off », la valeur normalisée à stocker, ou null si illisible
	 */
	public static function command($_text) {
		$t = trim((string) $_text);
		if (strtolower($t) === 'off') {
			return 'off';
		}
		$v = self::parse($t);
		if ($v === null) {
			return null;
		}
		return date('Y-m-d H:i', $v['from']) . ';' . date('Y-m-d H:i', $v['to']);
	}
}
