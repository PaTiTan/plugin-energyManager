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
		'up' => 'MONTERAIT', 'down' => 'BAISSERAIT', 'manual' => 'RÉGLÉE À LA MAIN',
	);

	/**
	 * Mémoire gardée d'un cycle à l'autre : seulement les minuteries qui mesurent la situation réelle.
	 * Les traces des ordres imaginaires (last_start, last_hoy_write...) ne sont jamais gardées : sinon l'aperçu
	 * croirait avoir déjà agi et clignoterait (« stabilisation », écriture Hoymiles trop récente).
	 */
	const MEM_KEEP = array('inj_since', 'imp_since', 'inj_any_since', 'tesla_prev_w', 'tesla_off_since', 'ecs_edf', 'charge_auto', 'charge_down_since',
		'draw_since', 'grey', 'grey_eval', 'grey_changed', 'grey_low', 'hoy_inj_since', 'pot_hist', 'house_ref', 'man_low');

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
		// Clims : on garde seulement les minuteries de situation (jour, passage au-dessus / en dessous du seuil) ;
		// les groupes lancés et les consignes d'origine (ordres imaginaires) sont oubliés, sinon l'aperçu croirait avoir déjà agi.
		if (isset($previewMem['clim']) && is_array($previewMem['clim'])) {
			$clim = array();
			foreach (array('day', 'above_since', 'below_since') as $k) {
				if (array_key_exists($k, $previewMem['clim'])) {
					$clim[$k] = $previewMem['clim'][$k];
				}
			}
			$out['clim'] = $clim;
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

	/**
	 * Un cycle d'aperçu complet : calcule chaque passe sur la photo du cycle, sans jamais rien appliquer.
	 * @param array $state photo du cycle (mesures, cfg, limites...) avec 'all_equips' (tous les équipements, clé 'piloted')
	 * @param array $realMem mémoire du vrai calcul de ce cycle (vide si l'interrupteur est rouge)
	 * @param array $mems mémoires des passes au cycle précédent, par clé de passe
	 * @param string $teslaTxt ce qui serait envoyé à teslasmartcharge (affiché avec les limites s'il y a une Tesla verte)
	 * @return array avis (id => verdict, line), limits (texte, '' sans passe de base), limits_sig (types d'actions de limite), mems (clé => mémoire filtrée)
	 */
	public static function compute(array $state, array $realMem, $active, $simulation, array $mems, $teslaTxt) {
		$realActs = $active && !$simulation;
		$all = (isset($state['all_equips']) && is_array($state['all_equips'])) ? $state['all_equips'] : array();
		$out = array('avis' => array(), 'limits' => '', 'limits_sig' => '', 'mems' => array());
		foreach (self::passes($all, $active, $simulation) as $p) {
			$s = $state;
			$s['equips'] = $p['equips'];
			$s['mem'] = self::mem((isset($mems[$p['key']]) && is_array($mems[$p['key']])) ? $mems[$p['key']] : array(), $realMem, $realActs);
			$r = energyManagerEngine::decide($s);
			$out['mems'][$p['key']] = self::mem($r['mem'], $realMem, $realActs);
			foreach ($p['show'] as $id) {
				$a = isset($r['info']['equips'][$id]) ? $r['info']['equips'][$id] : array('verdict' => 'none', 'text' => '');
				$out['avis'][$id] = array('verdict' => $a['verdict'], 'line' => self::line($a));
			}
			if (!$p['limits']) {
				continue;
			}
			if (!isset($r['info']['injection'])) {
				// sortie de sécurité du moteur (données périmées ou incohérentes) : c'est elle qu'on affiche
				$out['limits'] = (string) $r['info']['decision'];
				$out['limits_sig'] = 'securite';
				continue;
			}
			$hasTesla = false;
			foreach ($p['equips'] as $e) {
				if (isset($e['type']) && $e['type'] === 'tesla') {
					$hasTesla = true;
				}
			}
			$out['limits'] = self::limits($r['actions'], $hasTesla ? $teslaTxt : '');
			$types = array();
			foreach ($r['actions'] as $a) {
				if (in_array($a['type'], array('hoymiles', 'charge_limit', 'inv_limit'), true)) {
					$types[] = $a['type'];
				}
			}
			$out['limits_sig'] = implode(',', $types);
		}
		return $out;
	}

	/**
	 * Lignes de journal : une par équipement dont le verdict change (pas quand seuls les chiffres bougent), une pour les limites
	 * quand les limites concernées changent.
	 * @param array $prev derniers verdicts journalisés (id => verdict, '_limits' => signature)
	 * @return array lines (textes à journaliser), last (à mémoriser pour le cycle suivant)
	 */
	public static function logLines(array $prev, array $avis, array $names, $limits, $limitsSig) {
		$lines = array();
		$last = array();
		foreach ($avis as $id => $a) {
			$last[$id] = $a['verdict'];
			if ($a['line'] !== '' && (!isset($prev[$id]) || $prev[$id] !== $a['verdict'])) {
				$lines[] = '[APERÇU] ' . (isset($names[$id]) ? $names[$id] : '#' . $id) . ' : ' . $a['line'];
			}
		}
		if ((string) $limits !== '') {
			$last['_limits'] = (string) $limitsSig;
			if (!array_key_exists('_limits', $prev) || $prev['_limits'] !== (string) $limitsSig) {
				$lines[] = '[APERÇU] Limites : ' . $limits;
			}
		}
		return array('lines' => $lines, 'last' => $last);
	}

	private static function ids(array $equips) {
		$ids = array();
		foreach ($equips as $e) {
			$ids[] = (int) $e['id'];
		}
		return $ids;
	}
}
