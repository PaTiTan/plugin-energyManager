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
 * Aperçu « si piloté » d'Energy Manager.
 *
 * Classe PURE (aucune dépendance à Jeedom) : elle prépare les calculs fantômes du moteur,
 * qui répondent à « que se passerait-il si je basculais ce voyant au vert ? ».
 *  - passe de base : équipements verts seulement (interrupteur général rouge ou simulation) ;
 *  - une passe par équipement rouge : les verts plus lui seul (les autres rouges ne seront pas pilotés).
 * Rien de ce qui sort d'une passe n'est jamais appliqué.
 */
class energyManagerPreview {

	/** Mot de tête affiché pour chaque verdict du moteur (info['equips']). */
	const LABELS = array(
		'on' => 'ALLUMERAIT', 'off' => 'COUPERAIT', 'wait' => 'ATTENDRAIT',
		'keep_on' => 'RESTERAIT ALLUMÉ', 'keep_off' => 'RESTERAIT ÉTEINT', 'tesla' => 'TESLA', 'none' => '—',
	);

	/**
	 * Mémoire gardée d'un cycle à l'autre : seulement les minuteries qui mesurent la situation réelle.
	 * Les traces des ordres imaginaires (last_start, last_hoy_write...) ne sont jamais gardées : sinon l'aperçu
	 * croirait avoir déjà agi et clignoterait (« stabilisation », écriture Hoymiles trop récente).
	 */
	const MEM_KEEP = array('inj_since', 'imp_since', 'inj_any_since', 'tesla_prev_w', 'tesla_off_since', 'ecs_edf');

	/**
	 * Passes fantômes à calculer.
	 * @param array $allEquips équipements construits par buildEquips() (clé 'piloted' = voyant vert)
	 * @param bool $active interrupteur général vert
	 * @param bool $simulation mode simulation actif
	 * @return array liste (base d'abord) de array('key' => 'base'|'eq<id>', 'equips' => array, 'show' => int[], 'limits' => bool) ;
	 *               vide si tout est réellement piloté
	 */
	public static function passes(array $allEquips, $active, $simulation) {
		$green = array();
		$red = array();
		foreach ($allEquips as $e) {
			if (!empty($e['piloted'])) {
				$green[] = $e;
			} else {
				$red[] = $e;
			}
		}
		$out = array();
		if (!$active || $simulation) {
			$out[] = array('key' => 'base', 'equips' => $green, 'show' => self::ids($green), 'limits' => true);
		}
		foreach ($red as $e) {
			$equips = $green;
			$equips[] = self::prepare($e);
			$out[] = array('key' => 'eq' . $e['id'], 'equips' => $equips, 'show' => array((int) $e['id']), 'limits' => false);
		}
		return $out;
	}

	/**
	 * Un équipement rouge tel qu'il serait une fois repiloté. Une Tesla laissée sur « Non actif » (ce que fait le passage au rouge)
	 * repasserait en Stand-By, puis en Solaire au branchement : on la regarde donc comme en Stand-By.
	 */
	public static function prepare(array $e) {
		if (isset($e['type']) && $e['type'] === 'tesla'
			&& ((isset($e['mode']) && $e['mode'] === 'off') || (isset($e['tesla_mode']) && $e['tesla_mode'] === 'Non actif'))) {
			$e['mode'] = 'auto';
			$e['tesla_mode'] = 'Stand-By';
			$e['active'] = false;
			$e['plug_handled'] = false;
		}
		return $e;
	}

	/**
	 * Mémoire d'une passe : minuteries de situation de la passe précédente, plus le surplus masqué par la vraie limite Hoymiles
	 * quand le vrai pilotage agit (sinon il ne trace que des réductions imaginaires).
	 * @param bool $realActs interrupteur vert ET simulation coupée
	 */
	public static function mem(array $previewMem, array $realMem, $realActs) {
		$out = array();
		foreach (self::MEM_KEEP as $k) {
			if (array_key_exists($k, $previewMem)) {
				$out[$k] = $previewMem[$k];
			}
		}
		$out['hoy_hidden'] = ($realActs && isset($realMem['hoy_hidden']) && is_numeric($realMem['hoy_hidden'])) ? (float) $realMem['hoy_hidden'] : 0.0;
		return $out;
	}

	/** Ligne affichée et recopiée dans la commande « preview » : « MOT — raison » (vide sans raison). */
	public static function line(array $avis) {
		$text = isset($avis['text']) ? trim((string) $avis['text']) : '';
		if ($text === '') {
			return '';
		}
		$verdict = isset($avis['verdict']) ? $avis['verdict'] : 'none';
		return (isset(self::LABELS[$verdict]) ? self::LABELS[$verdict] : self::LABELS['none']) . ' — ' . $text;
	}

	/** Aperçu des limites (Hoymiles, charge batterie, onduleur Victron) et de ce qui serait envoyé à teslasmartcharge. */
	public static function limits(array $actions, $teslaTxt) {
		$items = array(
			'hoymiles' => array('Hoymiles', 'Hoymiles inchangé'),
			'charge_limit' => array('charge', 'charge inchangée'),
			'inv_limit' => array('onduleur', 'onduleur inchangé'),
		);
		$parts = array();
		foreach ($items as $type => $lbl) {
			$txt = $lbl[1];
			foreach ($actions as $a) {
				if (isset($a['type']) && $a['type'] === $type) {
					$txt = $lbl[0] . ' → ' . round((float) $a['value']) . ' W (' . $a['reason'] . ')';
				}
			}
			$parts[] = $txt;
		}
		if ((string) $teslaTxt !== '') {
			$parts[] = $teslaTxt;
		}
		return implode(' · ', $parts);
	}

	private static function ids(array $equips) {
		$ids = array();
		foreach ($equips as $e) {
			$ids[] = (int) $e['id'];
		}
		return $ids;
	}
}
