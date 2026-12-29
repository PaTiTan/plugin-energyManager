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
 * Fenêtre de dialogue du widget : messages (plan du jour, bilan, explications, imprévus, questions),
 * explications des décisions, imprévus et limites des messages Discord.
 *
 * Classe PURE : aucune fonction Jeedom. Le magasin est un tableau (gardé en cache JSON par energyManager) ;
 * chaque fonction reçoit le magasin et renvoie le magasin modifié. Heures en heure locale (date()).
 */
class energyManagerDialog {

	const KEEP_DAYS = 7;   // un message est gardé 7 jours...
	const KEEP_MAX = 50;   // ... et 50 messages au plus
	const PLAN_KEEP_S = 86400;  // onglet Plan : 24 h d'historique...
	const PLAN_KEEP_MAX = 40;   // ... et 40 plans au plus
	const PLAN_EDF_KWH = 0.5;   // changement net : EDF prévu du jour qui bouge d'au moins 0,5 kWh...
	const PLAN_SOC_PTS = 5;     // ... ou SOC du soir qui bouge d'au moins 5 points
	const KINDS = array('plan', 'bilan', 'expl', 'imprevu', 'question', 'conseil');

	/* ---------- Magasin ---------- */

	public static function emptyStore() {
		return array('seq' => 0, 'msgs' => array(), 'plans' => array(), 'last' => array(), 'done' => array(), 'prev' => array(), 'morning' => array(), 'imp_eval' => 0, 'learn' => array(),
			'hours' => array(), 'absence' => array(), 'absence_no' => 0, 'night' => array(),
			'discord' => array('day' => '', 'n' => 0, 'subj' => array(), 'queue' => array()));
	}

	/** Magasin lu du cache (tableau ou JSON) ; illisible : magasin vide ; clés manquantes complétées. */
	public static function load($_raw) {
		$d = is_array($_raw) ? $_raw : (is_string($_raw) ? json_decode($_raw, true) : null);
		$e = self::emptyStore();
		if (!is_array($d)) {
			return $e;
		}
		$out = array_merge($e, array_intersect_key($d, $e));
		foreach (array('msgs', 'plans', 'last', 'done', 'prev', 'morning', 'learn', 'hours', 'absence', 'night') as $k) {
			if (!is_array($out[$k])) {
				$out[$k] = array();
			}
		}
		$out['seq'] = (int) $out['seq'];
		$out['imp_eval'] = (int) $out['imp_eval'];
		$out['absence_no'] = (int) $out['absence_no'];
		$out['discord'] = is_array($out['discord']) ? array_merge($e['discord'], $out['discord']) : $e['discord'];
		foreach (array('subj', 'queue') as $k) {
			if (!is_array($out['discord'][$k])) {
				$out['discord'][$k] = array();
			}
		}
		$msgs = array();
		foreach ($out['msgs'] as $m) {
			if (is_array($m) && isset($m['id'], $m['t'], $m['k'], $m['x']) && is_scalar($m['x'])) {
				$msgs[] = $m;
			}
		}
		$out['msgs'] = $msgs;
		// file Discord : entrées complètes seulement (cache abîmé)
		$out['discord']['queue'] = array_values(array_filter($out['discord']['queue'], function ($q) {
			return is_array($q) && isset($q['s'], $q['topic'], $q['t']);
		}));
		return $out;
	}

	/**
	 * Ajoute un message en tête.
	 * @param int $_minGap au plus un message du même sujet pendant ce délai (s) ; 0 = pas de limite
	 * @param array|null $_q question : array('until' => horodatage limite, 'def' => ce que fait le plugin sans réponse)
	 */
	public static function add(array $_st, $_now, $_kind, $_subject, $_text, $_minGap = 0, $_q = null) {
		$s = (string) $_subject;
		if ($_minGap > 0 && isset($_st['last'][$s]) && ($_now - (int) $_st['last'][$s]) < $_minGap) {
			return $_st;
		}
		$_st['seq'] = (int) $_st['seq'] + 1;
		$m = array('id' => $_st['seq'], 't' => (int) $_now, 'k' => in_array($_kind, self::KINDS, true) ? $_kind : 'expl', 's' => $s, 'x' => (string) $_text, 'r' => 0);
		if (is_array($_q)) {
			$m['q'] = array('until' => (int) $_q['until'], 'def' => isset($_q['def']) ? (string) $_q['def'] : '', 'a' => null, 'at' => null);
			if (isset($_q['sit']) && $_q['sit'] !== '') {
				$m['q']['sit'] = (string) $_q['sit']; // situation : sert à apprendre les réponses
			}
		}
		array_unshift($_st['msgs'], $m);
		$_st['last'][$s] = (int) $_now;
		return self::prune($_st, $_now);
	}

	/**
	 * Onglet Plan : ajoute le plan du jour ($_day = days[0] du plan) s'il est demandé, si la liste est vide, ou s'il change
	 * nettement (EDF prévu du jour, SOC du soir) par rapport au dernier plan de la liste ; garde 24 h et 40 plans au plus.
	 */
	public static function addPlan(array $_st, $_now, array $_day, $_asked) {
		$e = round((isset($_day['edf_hc']) ? (float) $_day['edf_hc'] : 0.0) + (isset($_day['edf_hp']) ? (float) $_day['edf_hp'] : 0.0), 1);
		$s = (isset($_day['evening_soc']) && is_numeric($_day['evening_soc'])) ? (float) $_day['evening_soc'] : null;
		$add = $_asked || count($_st['plans']) === 0;
		if (!$add) {
			$last = $_st['plans'][0];
			$ls = (isset($last['s']) && is_numeric($last['s'])) ? (float) $last['s'] : null;
			$add = abs($e - (float) $last['e']) >= self::PLAN_EDF_KWH - 1e-9
				|| (($s === null) !== ($ls === null))
				|| ($s !== null && $ls !== null && abs($s - $ls) >= self::PLAN_SOC_PTS);
		}
		if ($add) {
			array_unshift($_st['plans'], array('t' => (int) $_now, 'a' => $_asked ? 1 : 0, 'x' => isset($_day['text']) ? (string) $_day['text'] : '', 'e' => $e, 's' => $s));
		}
		$keep = array();
		foreach ($_st['plans'] as $p) {
			if (($_now - (int) $p['t']) <= self::PLAN_KEEP_S) {
				$keep[] = $p;
			}
		}
		$_st['plans'] = array_slice($keep, 0, self::PLAN_KEEP_MAX);
		return $_st;
	}

	/** Messages de plus de 7 jours supprimés, 50 au plus (les plus récents). */
	public static function prune(array $_st, $_now) {
		$keep = array();
		foreach ($_st['msgs'] as $m) {
			if (($_now - (int) $m['t']) <= self::KEEP_DAYS * 86400) {
				$keep[] = $m;
			}
		}
		$_st['msgs'] = array_slice($keep, 0, self::KEEP_MAX);
		foreach ($_st['last'] as $k => $t) {
			if (($_now - (int) $t) > 2 * 86400) {
				unset($_st['last'][$k]);
			}
		}
		return $_st;
	}

	/** Messages lus jusqu'à cet horodatage (fenêtre ouverte). */
	public static function markRead(array $_st, $_upTo) {
		foreach ($_st['msgs'] as $i => $m) {
			if ((int) $m['t'] <= $_upTo) {
				$_st['msgs'][$i]['r'] = 1;
			}
		}
		return $_st;
	}

	/**
	 * Réponse à une question, seulement avant son heure limite.
	 * @return array store, ok (bool), why (raison d'un refus)
	 */
	public static function answer(array $_st, $_id, $_answer, $_at) {
		$a = strtoupper(trim((string) $_answer));
		if ($a !== 'OUI' && $a !== 'NON') {
			return array('store' => $_st, 'ok' => false, 'why' => 'réponse illisible');
		}
		foreach ($_st['msgs'] as $i => $m) {
			if ((int) $m['id'] !== (int) $_id) {
				continue;
			}
			if (!isset($m['q']) || !is_array($m['q'])) {
				return array('store' => $_st, 'ok' => false, 'why' => 'ce message n\'est pas une question');
			}
			if ($m['q']['a'] !== null) {
				return array('store' => $_st, 'ok' => false, 'why' => 'question déjà répondue (' . $m['q']['a'] . ')');
			}
			if ($_at > (int) $m['q']['until']) {
				return array('store' => $_st, 'ok' => false, 'why' => 'réponse après l\'heure limite');
			}
			$_st['msgs'][$i]['q']['a'] = $a;
			$_st['msgs'][$i]['q']['at'] = (int) $_at;
			$_st['msgs'][$i]['r'] = 1;
			return array('store' => $_st, 'ok' => true, 'why' => '');
		}
		return array('store' => $_st, 'ok' => false, 'why' => 'message inconnu');
	}

	/** Contenu de la commande « Répondre » : « id;OUI » ou « id;NON ». */
	public static function parseReply($_text) {
		if (!preg_match('/^\s*(\d+)\s*;\s*(oui|non)\s*$/i', (string) $_text, $m)) {
			return null;
		}
		return array((int) $m[1], strtoupper($m[2]));
	}

	/* ---------- Apprentissage des réponses et chauffe EDF du ballon sautée (v0.19) ---------- */

	/** Règle apprise d'une situation : 'apply' (le plugin le fait sans demander), 'mute' (il ne le propose plus) ou null. */
	public static function ruleFor(array $_st, $_sit) {
		$r = isset($_st['learn'][$_sit]['rule']) ? $_st['learn'][$_sit]['rule'] : null;
		return ($r === 'apply' || $r === 'mute') ? $r : null;
	}

	private static function pendingSit(array $_st, $_sit, $_now) {
		foreach ($_st['msgs'] as $m) {
			if (isset($m['q']['sit']) && $m['q']['sit'] === $_sit && self::pending($m, $_now)) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Tient les comptes après la réponse donnée à la question $_id : OUI ou NON de suite pour une situation ; au bout de
	 * $_learnCount identiques, pose la question de règle ; la réponse à une question de règle la crée (OUI) ou remet à zéro (NON).
	 */
	public static function learnFromAnswer(array $_st, $_id, $_learnCount, $_now) {
		$msg = null;
		foreach ($_st['msgs'] as $m) {
			if ((int) $m['id'] === (int) $_id) {
				$msg = $m;
			}
		}
		if ($msg === null || !isset($msg['q']['sit'], $msg['q']['a']) || $msg['q']['a'] === null) {
			return $_st;
		}
		$sit = (string) $msg['q']['sit'];
		$yes = ($msg['q']['a'] === 'OUI');
		if (strpos($sit, 'rule|') === 0) {
			$p = explode('|', $sit);
			if (count($p) !== 3) {
				return $_st;
			}
			$base = $p[1];
			$c = isset($_st['learn'][$base]) ? $_st['learn'][$base] : array('yes' => 0, 'no' => 0, 'rule' => null, 'since' => 0);
			if ($yes) {
				$c['rule'] = $p[2];
				$c['since'] = (int) $_now;
			}
			$c['yes'] = 0;
			$c['no'] = 0;
			$_st['learn'][$base] = $c;
			return $_st;
		}
		$c = isset($_st['learn'][$sit]) ? $_st['learn'][$sit] : array('yes' => 0, 'no' => 0, 'rule' => null, 'since' => 0);
		if ($yes) {
			$c['yes'] = (int) $c['yes'] + 1;
			$c['no'] = 0;
		} else {
			$c['no'] = (int) $c['no'] + 1;
			$c['yes'] = 0;
		}
		$_st['learn'][$sit] = $c;
		if ($c['rule'] === null && max((int) $c['yes'], (int) $c['no']) >= (int) $_learnCount) {
			$kind = $yes ? 'apply' : 'mute';
			$rsit = 'rule|' . $sit . '|' . $kind;
			if (!self::pendingSit($_st, $rsit, $_now)) {
				$what = isset(self::SITUATIONS[$sit]) ? self::SITUATIONS[$sit] : $sit;
				$text = $yes
					? 'Tu as accepté ' . (int) $_learnCount . ' fois de suite : ' . $what . '. Je le fais désormais sans demander ?'
					: 'Tu as refusé ' . (int) $_learnCount . ' fois de suite : ' . $what . '. Je ne te le propose plus ?';
				$_st = self::add($_st, $_now, 'question', 'rule_' . $sit, $text, 0,
					array('until' => $_now + 12 * 3600, 'def' => $yes ? 'je continue de te demander' : 'je continue de te le proposer', 'sit' => $rsit));
			}
		}
		return $_st;
	}

	const SITUATIONS = array(
		'skip_edf' => 'sauter la chauffe EDF du ballon quand demain le chauffera au soleil',
		'night_hold' => 'garder la batterie pendant les heures creuses de la nuit avant une journée sans soleil en trop',
		'absence' => 'passer en mode absence quand la maison consomme bien moins que d\'habitude',
	);

	/** Règles apprises (pour la page de configuration) : situation, libellé, règle (apply ou mute), date. */
	public static function rulesList(array $_st) {
		$out = array();
		foreach ($_st['learn'] as $sit => $c) {
			$r = self::ruleFor($_st, $sit);
			if ($r !== null) {
				$out[] = array('sit' => (string) $sit, 'label' => isset(self::SITUATIONS[$sit]) ? self::SITUATIONS[$sit] : (string) $sit, 'rule' => $r,
					'since' => isset($c['since']) ? (int) $c['since'] : 0);
			}
		}
		return $out;
	}

	/** Date d'une règle apprise, « JJ/MM » (vide si inconnue) : « comme convenu le JJ/MM ». */
	public static function ruleSince(array $_st, $_sit) {
		$t = isset($_st['learn'][$_sit]['since']) ? (int) $_st['learn'][$_sit]['since'] : 0;
		return ($t > 0) ? date('d/m', $t) : '';
	}

	/** « Oublier » une règle : la situation repart de zéro ; une question de règle encore en attente expire. */
	public static function forgetRule(array $_st, $_sit, $_now) {
		$_st['learn'][$_sit] = array('yes' => 0, 'no' => 0, 'rule' => null, 'since' => 0);
		foreach ($_st['msgs'] as $i => $m) {
			if (isset($m['q']['sit']) && strpos((string) $m['q']['sit'], 'rule|' . $_sit . '|') === 0 && self::pending($m, $_now)) {
				$_st['msgs'][$i]['q']['until'] = (int) $_now - 1;
				$_st['msgs'][$i]['r'] = 1;
			}
		}
		return $_st;
	}

	/* ---------- Garde de la batterie pendant les heures creuses de la nuit (v0.19) ---------- */

	/**
	 * Prochaine fenêtre d'heures creuses de la nuit (créneau HC dont le début n'est pas l'après-midi, 12 h-18 h),
	 * d'un seul tenant même à cheval sur minuit. Déjà dedans : début = maintenant.
	 * @param array $_slots créneaux array(début, fin, 'HC') en minutes (format de energyManagerEngine::parseSlots)
	 * @return array|null from, to (horodatages)
	 */
	public static function nightHcWindow(array $_slots, $_now) {
		$night = function ($t) use ($_slots) {
			$m = (int) date('G', $t) * 60 + (int) date('i', $t);
			foreach ($_slots as $sl) {
				if ($sl[2] !== 'HC' || ($sl[0] >= 720 && $sl[0] < 1080)) {
					continue;
				}
				if (($sl[0] <= $sl[1]) ? ($m >= $sl[0] && $m < $sl[1]) : ($m >= $sl[0] || $m < $sl[1])) {
					return true;
				}
			}
			return false;
		};
		$t = (int) $_now - ((int) $_now % 60);
		$from = null;
		for ($i = 0; $i <= 36 * 60; $i++, $t += 60) {
			if ($night($t)) {
				$from = ($i === 0) ? (int) $_now : $t;
				break;
			}
		}
		if ($from === null) {
			return null;
		}
		for ($j = 0; $j <= 24 * 60; $j++, $t += 60) {
			if (!$night($t)) {
				return array('from' => $from, 'to' => $t);
			}
		}
		return null; // heures creuses toute la journée : pas de « nuit »
	}

	/** SOC prévu par le plan au début de l'heure de $_ts (aujourd'hui ou demain), ou null. */
	public static function planSocAt(array $_plan, $_todayStart, $_ts) {
		$d = (int) floor(((int) $_ts - (int) $_todayStart) / 86400);
		if ($d < 0 || $d > 1) {
			return null;
		}
		$h = (int) date('G', $_ts);
		$v = isset($_plan['days'][$d]['soc'][$h]) ? $_plan['days'][$d]['soc'][$h] : null;
		return is_numeric($v) ? (float) $v : null;
	}

	/**
	 * Question « garder la batterie pendant les heures creuses de la nuit », ou null. Le plan est simulé deux fois (sans et avec
	 * la garde) : la question n'est posée que si la garde fait vraiment baisser les achats en heures pleines (≥ 0,5 kWh),
	 * que demain le soleil ne remplira pas la batterie (pas d'énergie perdue) et qu'il n'y a pas déjà de période grise.
	 * @param array $_in lost_tomorrow, hp, hp_hold (kWh achetés en heures pleines d'ici demain soir, sans et avec la garde),
	 *                   held (kWh gardés à la fin des heures creuses), grey, from, to
	 * @return array|null text, gain (kWh achetés en heures creuses au lieu de pleines)
	 */
	public static function nightHoldQuestion(array $_in) {
		if (!empty($_in['grey']) || !is_numeric($_in['hp']) || !is_numeric($_in['hp_hold']) || (float) $_in['lost_tomorrow'] >= 0.5) {
			return null;
		}
		$gain = (float) $_in['hp'] - (float) $_in['hp_hold'];
		if ($gain < 0.5) {
			return null;
		}
		$text = 'Demain, le soleil ne remplira pas la batterie. Si je la garde pendant les heures creuses de cette nuit (de ' . date('H:i', (int) $_in['from'])
			. ' à ' . date('H:i', (int) $_in['to']) . '), la maison prendra EDF au tarif creux et la batterie (' . self::kwh(max(0.0, (float) $_in['held']))
			. ' kWh gardés) servira ensuite en heures pleines : environ ' . self::kwh($gain) . ' kWh achetés en heures creuses au lieu de pleines. Je garde la batterie cette nuit ?';
		return array('text' => $text, 'gain' => $gain);
	}

	/** Réponse OUI à la question de garde en cours : la garde est décidée. */
	public static function nightFromAnswers(array $_st) {
		$n = $_st['night'];
		if (!isset($n['id']) || !empty($n['ok'])) {
			return $_st;
		}
		foreach ($_st['msgs'] as $m) {
			if ((int) $m['id'] === (int) $n['id'] && isset($m['q']['a']) && $m['q']['a'] === 'OUI') {
				$_st['night']['ok'] = 1;
			}
		}
		return $_st;
	}

	/** Garde de la nuit en cours : décidée (OUI ou règle) et dans sa fenêtre. */
	public static function nightHoldActive(array $_st, $_now) {
		$n = $_st['night'];
		return !empty($n['ok']) && isset($n['from'], $n['to']) && $_now >= (int) $n['from'] && $_now < (int) $n['to'];
	}

	/* ---------- Conseil Tesla (v0.19) ---------- */

	/** « Demain, grand soleil de 10 h à 16 h… » si au moins $_minKwh seraient perdus demain ; sinon null. */
	public static function teslaTip(array $_sun, array $_cons, $_lostKwh, $_minKwh, $_name) {
		if ((float) $_lostKwh < (float) $_minKwh) {
			return null;
		}
		$first = null;
		$last = null;
		for ($h = 0; $h < 24; $h++) {
			$sun = (isset($_sun[$h]) && is_numeric($_sun[$h])) ? (float) $_sun[$h] : 0.0;
			$cons = (isset($_cons[$h]) && is_numeric($_cons[$h])) ? (float) $_cons[$h] : 0.0;
			if ($sun - $cons > 0.3) {
				$first = ($first === null) ? $h : $first;
				$last = $h;
			}
		}
		if ($first === null) {
			return null;
		}
		return 'Demain, grand soleil de ' . $first . ' h à ' . ($last + 1) . ' h : environ ' . self::kwh($_lostKwh) . ' kWh seraient perdus. Bon jour pour charger « ' . $_name . ' ».';
	}

	/* ---------- Absence (v0.19) ---------- */

	/** Recopie les heures complètes mesurées du jour (heure => kWh hors équipements, null si mal mesurée) ; 50 h gardées. */
	public static function hoursUpdate(array $_st, array $_realHours, $_todayStart, $_now) {
		foreach ($_realHours as $h => $kwh) {
			if ($kwh !== null && is_numeric($kwh)) {
				$_st['hours'][(string) ((int) $_todayStart + (int) $h * 3600)] = round((float) $kwh, 3);
			}
		}
		foreach ($_st['hours'] as $ts => $v) {
			if ((int) $ts < (int) $_now - 50 * 3600) {
				unset($_st['hours'][$ts]);
			}
		}
		ksort($_st['hours']);
		return $_st;
	}

	/** Heures connues de [$_from ; $_to[ : liste de array(ts, kWh). */
	private static function knownHours(array $_st, $_from, $_to) {
		$out = array();
		foreach ($_st['hours'] as $ts => $v) {
			if ((int) $ts >= $_from && (int) $ts < $_to) {
				$out[] = array((int) $ts, (float) $v);
			}
		}
		return $out;
	}

	/**
	 * Absence probable : sur les 48 dernières heures (40 heures mesurées au moins), consommation hors équipements
	 * sous 50 % de l'habitude (4 kWh d'habitude au moins). Rien si déjà absent ou si NON il y a moins de 7 jours.
	 * @param array $_habitByTs début d'heure => kWh habituels
	 * @return array|null actual, habit (kWh sur les heures mesurées)
	 */
	public static function absenceCheck(array $_st, array $_habitByTs, $_now) {
		if (isset($_st['absence']['since']) || isset($_st['absence']['q']) || (int) $_st['absence_no'] > $_now) {
			return null;
		}
		$known = self::knownHours($_st, (int) $_now - 48 * 3600, (int) $_now);
		if (count($known) < 40) {
			return null;
		}
		$actual = 0.0;
		$habit = 0.0;
		foreach ($known as $k) {
			if (!isset($_habitByTs[$k[0]]) || !is_numeric($_habitByTs[$k[0]])) {
				continue;
			}
			$actual += $k[1];
			$habit += (float) $_habitByTs[$k[0]];
		}
		if ($habit < 4.0 || $actual >= 0.5 * $habit) {
			return null;
		}
		return array('actual' => $actual, 'habit' => $habit);
	}

	/** Réponse à la question d'absence : OUI → mode absence ; NON → plus de question pendant 7 jours ; expirée → pas avant 12 h. */
	public static function absenceFromAnswers(array $_st, $_now) {
		if (!isset($_st['absence']['q'])) {
			return $_st;
		}
		foreach ($_st['msgs'] as $m) {
			if ((int) $m['id'] !== (int) $_st['absence']['q'] || !isset($m['q'])) {
				continue;
			}
			if ($m['q']['a'] === 'OUI') {
				$_st['absence'] = array('since' => (int) $_now);
			} elseif ($m['q']['a'] === 'NON') {
				$_st['absence'] = array();
				$_st['absence_no'] = (int) $_now + 7 * 86400;
			} elseif ($_now > (int) $m['q']['until']) {
				$_st['absence'] = array();
				$_st['absence_no'] = (int) $_now + 12 * 3600;
			}
			return $_st;
		}
		$_st['absence'] = array(); // question disparue (conservation) : on repart de zéro
		return $_st;
	}

	/** Retour détecté : absent, et les 2 dernières heures complètes dépassent 80 % de l'habitude. */
	public static function returnCheck(array $_st, array $_habitByTs, $_now) {
		if (!isset($_st['absence']['since'])) {
			return false;
		}
		$h0 = (int) $_now - ((int) $_now % 3600);
		$actual = 0.0;
		$habit = 0.0;
		foreach (array($h0 - 7200, $h0 - 3600) as $ts) {
			if (!isset($_st['hours'][(string) $ts]) || !isset($_habitByTs[$ts]) || !is_numeric($_habitByTs[$ts])) {
				return false;
			}
			$actual += (float) $_st['hours'][(string) $ts];
			$habit += (float) $_habitByTs[$ts];
		}
		return $habit > 0 && $actual > 0.8 * $habit;
	}

	/** Absent : consommation du plan = moyenne horaire des 24 dernières heures mesurées (12 au moins) ; sinon null. */
	public static function absenceCons(array $_st, $_now) {
		if (!isset($_st['absence']['since'])) {
			return null;
		}
		$known = self::knownHours($_st, (int) $_now - 24 * 3600, (int) $_now);
		if (count($known) < 12) {
			return null;
		}
		$sum = 0.0;
		foreach ($known as $k) {
			$sum += $k[1];
		}
		return array_fill(0, 24, round($sum / count($known), 3));
	}

	/** Vrai si la chauffe EDF de l'après-midi du ballon doit être sautée aujourd'hui (réponse OUI du jour, ou règle apprise). */
	public static function skipEdfToday(array $_st, $_now) {
		if (self::ruleFor($_st, 'skip_edf') === 'apply') {
			return true;
		}
		$day = date('Ymd', $_now);
		foreach ($_st['msgs'] as $m) {
			if (isset($m['q']['sit']) && $m['q']['sit'] === 'skip_edf' && $m['q']['a'] === 'OUI' && date('Ymd', (int) $m['t']) === $day) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Texte de la question « sauter la chauffe EDF du ballon cet après-midi » ou null si elle n'a pas lieu d'être :
	 * eau sous son minimum mais au-dessus de $_in['skip_min'], et demain assez de soleil pour tout chauffer en direct.
	 * @param array $_in water (°C ou null), min_temp, skip_min, need_kwh (énergie d'une chauffe), tomorrow_kwh (soleil libre demain)
	 */
	public static function skipEdfQuestion(array $_in) {
		if (!isset($_in['water']) || !is_numeric($_in['water'])) {
			return null;
		}
		$w = (float) $_in['water'];
		if ($w >= (float) $_in['min_temp'] || $w < (float) $_in['skip_min']) {
			return null;
		}
		if ((float) $_in['tomorrow_kwh'] < (float) $_in['need_kwh'] + 1.0) {
			return null;
		}
		return 'Le ballon est à ' . str_replace('.', ',', (string) round($w, 1)) . ' °C (minimum ' . str_replace('.', ',', (string) round((float) $_in['min_temp'], 1))
			. ' °C). Demain, le soleil devrait suffire à le chauffer seul (' . self::kwh($_in['tomorrow_kwh']) . ' libres pour ' . self::kwh($_in['need_kwh'])
			. '). Je saute la chauffe EDF de cet après-midi ? Sans réponse, je chauffe comme d\'habitude.';
	}

	private static function pending(array $_m, $_now) {
		return isset($_m['q']) && is_array($_m['q']) && $_m['q']['a'] === null && $_now <= (int) $_m['q']['until'];
	}

	/** Messages non lus et questions en attente. */
	public static function unread(array $_st, $_now) {
		$n = 0;
		foreach ($_st['msgs'] as $m) {
			if ((int) $m['r'] === 0 || self::pending($m, $_now)) {
				$n++;
			}
		}
		return $n;
	}

	/** Contenu de la commande info « Dialogue ». */
	public static function view(array $_st, $_now) {
		$msgs = array();
		foreach ($_st['msgs'] as $m) {
			$o = array('id' => (int) $m['id'], 't' => (int) $m['t'], 'k' => (string) $m['k'], 'x' => (string) $m['x'], 'r' => (int) $m['r']);
			if (isset($m['q']) && is_array($m['q'])) {
				$o['q'] = array('until' => (int) $m['q']['until'], 'def' => (string) $m['q']['def'], 'a' => $m['q']['a']);
			}
			$msgs[] = $o;
		}
		$plans = array();
		foreach ($_st['plans'] as $p) {
			$plans[] = array('t' => (int) $p['t'], 'a' => (int) $p['a'], 'x' => (string) $p['x']);
		}
		return array('v' => 1, 'unread' => self::unread($_st, $_now), 'msgs' => $msgs, 'plans' => $plans);
	}

	/* ---------- Explications des décisions notables ---------- */

	const LEVELS = array('low' => 'faible', 'medium' => 'moyenne', 'high' => 'à fond');

	/** Relais qui n'obéit pas à un ordre du plugin (voir energyManagerEngine::orderWatch). */
	public static function orderDeadText($_name, $_cmd, $_n, $_s) {
		$on = ($_cmd === 'on');
		return '« ' . $_name . ' » n\'obéit pas : ordre de ' . ($on ? 'MARCHE' : 'ARRÊT') . ' envoyé ' . (int) $_n . ' fois en ' . (int) $_s . ' s, le relais est toujours '
			. ($on ? 'éteint' : 'allumé') . '. Vérifie le module (réseau, MQTT) et qu\'aucun scénario ne le commande. Le plugin réessaie plus rarement (toutes les 5 min).';
	}

	/**
	 * Décisions notables qui changent depuis le cycle précédent (pas un message par marche / arrêt).
	 * @param array $_prev état du cycle précédent (vide au premier appel : rien n'est expliqué)
	 * @param array $_cur charge (level, why) ou null, grey (0|1), grey_proj, reserve, inv_edf (bool), loan (noms prêtés par la batterie),
	 *                    loan_why, cut (id => name, draw), cut_why, sim (bool)
	 * @return array events (liste de array(s => sujet, x => texte)), prev (état à garder)
	 */
	public static function events(array $_prev, array $_cur) {
		$lv = (isset($_cur['charge']['level']) && isset(self::LEVELS[$_cur['charge']['level']])) ? $_cur['charge']['level'] : null;
		$next = array(
			'charge' => $lv,
			'grey' => empty($_cur['grey']) ? 0 : 1,
			'inv_edf' => empty($_cur['inv_edf']) ? 0 : 1,
			'inv_loan' => (isset($_cur['inv_loan']) && is_numeric($_cur['inv_loan']) && (float) $_cur['inv_loan'] > 0) ? (int) round((float) $_cur['inv_loan']) : 0, // prêt manuel au ballon (W)
			'loan' => (isset($_cur['loan']) && is_array($_cur['loan']) && count($_cur['loan']) > 0) ? 1 : 0,
			'cut' => (isset($_cur['cut']) && is_array($_cur['cut'])) ? array_map('strval', array_keys($_cur['cut'])) : array(),
		);
		if ($_prev === array()) {
			return array('events' => array(), 'prev' => $next);
		}
		$ev = array();
		$why = function ($t) { $t = trim((string) $t); return ($t === '') ? '' : ' : ' . rtrim($t, '.') . '.'; };
		$order = array_keys(self::LEVELS);
		if ($lv !== null && isset($_prev['charge']) && $_prev['charge'] !== null && $_prev['charge'] !== $lv) {
			$upw = array_search($lv, $order, true) > array_search($_prev['charge'], $order, true);
			$ev[] = array('s' => 'charge', 'x' => 'Charge de la batterie ' . ($upw ? 'montée' : 'redescendue') . ' sur « ' . self::LEVELS[$lv] . ' »'
				. $why(isset($_cur['charge']['why']) ? $_cur['charge']['why'] : ''));
		}
		$reserve = isset($_cur['reserve']) ? round((float) $_cur['reserve']) : null;
		$proj = (isset($_cur['grey_proj']) && is_numeric($_cur['grey_proj'])) ? round((float) $_cur['grey_proj']) : null;
		if ($next['grey'] !== (int) (isset($_prev['grey']) ? $_prev['grey'] : 0)) {
			$ev[] = ($next['grey'] === 1)
				? array('s' => 'grey', 'x' => 'Période grise : la batterie ne tiendrait pas la nuit (SOC prévu ' . ($proj === null ? '?' : $proj) . ' % < réserve '
					. ($reserve === null ? '?' : $reserve) . ' %) ; ' . ((isset($_cur['grey_floor']) && is_numeric($_cur['grey_floor']) && (float) $_cur['grey_floor'] < 100)
						? 'elle sert la maison en heures pleines jusqu’à ' . round((float) $_cur['grey_floor']) . ' %, puis se garde.' : 'elle se charge sans se décharger.'))
				: array('s' => 'grey', 'x' => 'Fin de la période grise : SOC prévu ' . ($proj === null ? '?' : $proj) . ' % au soir ; la batterie peut de nouveau se décharger.');
		}
		if ($next['inv_edf'] === 1 && (int) (isset($_prev['inv_edf']) ? $_prev['inv_edf'] : 0) === 0) {
			$ev[] = array('s' => 'inv_edf', 'x' => 'Chauffe EDF du ballon : onduleur à 0 W, la batterie garde sa charge pour la soirée.');
		}
		$prevLoan = (int) (isset($_prev['inv_loan']) ? $_prev['inv_loan'] : 0);
		if ($next['inv_loan'] > 0 && $prevLoan === 0) {
			$ev[] = array('s' => 'inv_loan', 'x' => 'Prêt manuel au ballon : la batterie le sert jusqu\'à ' . $next['inv_loan'] . ' W (onduleur limité à ' . $next['inv_loan'] . ' W), tant qu\'il chauffe.');
		} elseif ($next['inv_loan'] === 0 && $prevLoan > 0) {
			$ev[] = array('s' => 'inv_loan', 'x' => 'Fin du prêt manuel au ballon : la batterie reprend son pilotage.');
		}
		if ($next['loan'] === 1 && (int) (isset($_prev['loan']) ? $_prev['loan'] : 0) === 0) {
			$ev[] = array('s' => 'loan', 'x' => 'La batterie prête son énergie à ' . implode(', ', $_cur['loan'])
				. $why(isset($_cur['loan_why']) ? $_cur['loan_why'] : ''));
		}
		$prevCut = (isset($_prev['cut']) && is_array($_prev['cut'])) ? $_prev['cut'] : array();
		foreach ($next['cut'] as $id) {
			if (in_array($id, $prevCut, true)) {
				continue;
			}
			$c = $_cur['cut'][$id];
			$ev[] = array('s' => 'cut_' . $id, 'x' => (isset($c['name']) ? $c['name'] : 'Équipement ' . $id) . ' coupé : la batterie se déchargeait de '
				. round(isset($c['draw']) ? (float) $c['draw'] : 0) . ' W' . $why(isset($_cur['cut_why']) ? $_cur['cut_why'] : ''));
		}
		if (!empty($_cur['sim'])) {
			foreach ($ev as $i => $e) {
				$ev[$i]['x'] = 'Simulation : ' . $e['x'];
			}
		}
		return array('events' => $ev, 'prev' => $next);
	}

	/* ---------- Bilan du soir ---------- */

	/**
	 * @param array $_m edf_hc, edf_hp (kWh achetés), export (kWh renvoyés au réseau), complete (journée bien mesurée)
	 * @param string $_tomorrowText phrase de demain du plan
	 */
	public static function bilanText(array $_m, $_tomorrowText) {
		$hc = max(0.0, (float) $_m['edf_hc']);
		$hp = max(0.0, (float) $_m['edf_hp']);
		$total = $hc + $hp;
		if ($total < 0.05) {
			$txt = 'aucun achat à EDF';
		} elseif ($hp < 0.05) {
			$txt = self::kwh($total) . ' kWh achetés à EDF (tout en heures creuses)';
		} elseif ($hc < 0.05) {
			$txt = self::kwh($total) . ' kWh achetés à EDF (en heures pleines)';
		} else {
			$txt = self::kwh($total) . ' kWh achetés à EDF (' . self::kwh($hc) . ' en heures creuses)';
		}
		$exp = max(0.0, (float) $_m['export']);
		$txt .= ($exp < 0.05) ? ', rien renvoyé au réseau' : ', ' . self::kwh($exp) . ' kWh renvoyés au réseau';
		if (empty($_m['complete'])) {
			$txt .= ' (mesures incomplètes)';
		}
		return trim('Aujourd’hui : ' . $txt . '. ' . trim((string) $_tomorrowText));
	}

	/* ---------- Imprévus ---------- */

	/**
	 * Consommation hors équipements anormale sur les deux heures complètes précédentes.
	 * @param array $_real heure => kWh mesurés (null : heure mal mesurée)
	 * @param array $_habit 24 valeurs : consommation habituelle du jour (kWh)
	 * @param int $_hour heure en cours (la fenêtre est [$_hour - 2 ; $_hour[)
	 * @param array $_cfg kwh (écart minimal, 1), pct (écart minimal en % de l'habitude, 50)
	 * @return array|null from, to, actual, habit, extra
	 */
	public static function consAnomaly(array $_real, array $_habit, $_hour, array $_cfg) {
		$h = (int) $_hour;
		if ($h < 2) {
			return null;
		}
		$actual = 0.0;
		$habit = 0.0;
		for ($k = $h - 2; $k < $h; $k++) {
			if (!isset($_real[$k]) || !is_numeric($_real[$k]) || !isset($_habit[$k]) || !is_numeric($_habit[$k])) {
				return null;
			}
			$actual += (float) $_real[$k];
			$habit += (float) $_habit[$k];
		}
		$min = max(isset($_cfg['kwh']) ? (float) $_cfg['kwh'] : 1.0, $habit * (isset($_cfg['pct']) ? (float) $_cfg['pct'] : 50) / 100);
		$extra = $actual - $habit;
		if ($extra <= $min) {
			return null;
		}
		return array('from' => $h - 2, 'to' => $h, 'actual' => $actual, 'habit' => $habit, 'extra' => $extra);
	}

	public static function consText(array $_a) {
		return 'La maison consomme ' . self::kwh($_a['extra']) . ' kWh de plus que d’habitude entre ' . $_a['from'] . ' h et ' . $_a['to'] . ' h ('
			. self::kwh($_a['actual']) . ' kWh au lieu de ' . self::kwh($_a['habit']) . '). Un appareil oublié ?';
	}

	public static function consTopic(array $_a) {
		return 'consommation anormale entre ' . $_a['from'] . ' h et ' . $_a['to'] . ' h';
	}

	/**
	 * Soleil très en dessous de la prévision au point que le plan ne tient plus.
	 * @param array $_in sun_real, sun_fc (kWh depuis le matin, mêmes heures), pct (seuil, 60), evening_soc (plan actuel, null si pleine),
	 *                   reserve, morning_ok (le plan du matin tenait la réserve), ecs_edf_now, ecs_edf_morning (chauffe EDF prévue), done (textes)
	 * @return array|null text, topic
	 */
	public static function sunShortfall(array $_in) {
		$real = (float) $_in['sun_real'];
		$fc = (float) $_in['sun_fc'];
		$pct = isset($_in['pct']) ? (float) $_in['pct'] : 60;
		if ($fc < 1.0 || $real >= $fc * $pct / 100) {
			return null;
		}
		$soc = (isset($_in['evening_soc']) && is_numeric($_in['evening_soc'])) ? (float) $_in['evening_soc'] : null;
		$reserve = (float) $_in['reserve'];
		$nightLost = !empty($_in['morning_ok']) && $soc !== null && $soc < $reserve;
		$ecsLost = !empty($_in['ecs_edf_now']) && empty($_in['ecs_edf_morning']);
		if (!$nightLost && !$ecsLost) {
			return null;
		}
		$txt = 'Le soleil est très en dessous de la prévision : ' . self::kwh($real) . ' kWh depuis ce matin au lieu de ' . self::kwh($fc) . '.';
		if ($nightLost) {
			$txt .= ' La batterie n’atteindrait que ' . round($soc) . ' % ce soir (réserve ' . round($reserve) . ' %).';
		}
		if ($ecsLost) {
			$txt .= ' Le ballon ne sera pas chauffé au soleil : chauffe EDF en heure creuse.';
		}
		$done = (isset($_in['done']) && is_array($_in['done'])) ? array_values(array_filter($_in['done'], 'strlen')) : array();
		if (count($done) > 0) {
			$txt .= ' Déjà fait : ' . implode(' ; ', $done) . '.';
		}
		return array('text' => $txt, 'topic' => 'soleil très en dessous de la prévision');
	}

	/* ---------- Messages Discord des imprévus ---------- */

	/** Met un imprévu en attente d'envoi (une entrée par sujet). */
	public static function discordQueue(array $_st, $_subject, $_topic, $_now) {
		foreach ($_st['discord']['queue'] as $q) {
			if ($q['s'] === (string) $_subject) {
				return $_st;
			}
		}
		$_st['discord']['queue'][] = array('s' => (string) $_subject, 'topic' => (string) $_topic, 't' => (int) $_now);
		return $_st;
	}

	/**
	 * Envoie ce qui peut l'être : un message par sujet et par jour, max_day par jour, rien pendant le silence (le message attend),
	 * une attente de plus de 12 h est abandonnée.
	 * @param array $_cfg quiet_from, quiet_to (minutes du jour), max_day
	 * @return array store, send (textes à envoyer)
	 */
	public static function discordFlush(array $_st, $_now, array $_cfg) {
		$d = $_st['discord'];
		$day = date('Ymd', $_now);
		if ($d['day'] !== $day) {
			$d['day'] = $day;
			$d['n'] = 0;
			$d['subj'] = array();
		}
		$m = (int) date('G', $_now) * 60 + (int) date('i', $_now);
		$from = isset($_cfg['quiet_from']) ? (int) $_cfg['quiet_from'] : 1320;
		$to = isset($_cfg['quiet_to']) ? (int) $_cfg['quiet_to'] : 420;
		$quiet = ($from === $to) ? false : (($from > $to) ? ($m >= $from || $m < $to) : ($m >= $from && $m < $to));
		$max = isset($_cfg['max_day']) ? (int) $_cfg['max_day'] : 3;
		$send = array();
		$keep = array();
		foreach ($d['queue'] as $q) {
			if (($_now - (int) $q['t']) > 12 * 3600) {
				continue;
			}
			if ($quiet) {
				$keep[] = $q;
				continue;
			}
			if (isset($d['subj'][$q['s']]) || $d['n'] >= $max) {
				continue;
			}
			$send[] = 'energyManager a besoin de toi : ' . $q['topic'] . '. Viens voir la fenêtre du widget.';
			$d['n']++;
			$d['subj'][$q['s']] = 1;
		}
		$d['queue'] = $keep;
		$_st['discord'] = $d;
		return array('store' => $_st, 'send' => $send);
	}

	/**
	 * Corps JSON d'un webhook Discord : contenu tenu à 1900 caractères (limite Discord : 2000) et mentions limitées à l'utilisateur
	 * configuré (un nom d'équipement ou un texte contenant « @everyone » ne notifie personne d'autre).
	 * @param string $_mentionId identifiant Discord de l'utilisateur ('' : aucune mention)
	 * @return string|false
	 */
	public static function webhookPayload($_text, $_mentionId) {
		$t = mb_convert_encoding((string) $_text, 'UTF-8', 'UTF-8');
		if (mb_strlen($t, 'UTF-8') > 1900) {
			$t = mb_substr($t, 0, 1899, 'UTF-8') . '…';
		}
		$allowed = array('parse' => array());
		if (preg_match('/^\d{5,}$/', (string) $_mentionId)) {
			$allowed['users'] = array((string) $_mentionId);
		}
		return json_encode(array('content' => $t, 'allowed_mentions' => $allowed), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
	}

	/* ---------- Une fois par jour ---------- */

	public static function doneToday(array $_st, $_key, $_now) {
		return isset($_st['done'][$_key]) && $_st['done'][$_key] === date('Ymd', $_now);
	}

	public static function setDone(array $_st, $_key, $_now) {
		$_st['done'][$_key] = date('Ymd', $_now);
		return $_st;
	}

	/** kWh à la française : une décimale, virgule, sans « ,0 ». */
	public static function kwh($_v) {
		$r = round((float) $_v, 1);
		return (abs($r - round($r)) < 0.001) ? (string) (int) round($r) : str_replace('.', ',', sprintf('%.1f', $r));
	}
	/* ---------- Chauffe du ballon : démarrage et thermostat atteint ---------- */
	// Les balises {sol}…{/sol}, {edf}…{/edf} et {bat}…{/bat} entourent les parts par source : le widget les colore (jaune, bleu, vert).

	/** Message de chaque ordre de limite Hoymiles : de l'ancienne valeur (si connue) à la nouvelle, puis la raison donnée par le calcul. */
	public static function hoyText($_from, $_to, $_reason) {
		$t = 'Limite Hoymiles : ' . (is_numeric($_from) ? (int) round((float) $_from) . ' W → ' : '') . (int) round((float) $_to) . ' W';
		$r = trim((string) $_reason);
		return $t . ($r !== '' ? '. Raison : ' . $r : '') . '.';
	}

	private static function ecsPower($_w) {
		return ((float) $_w >= 1000) ? self::kwh((float) $_w / 1000) . ' kW' : (string) (int) round((float) $_w) . ' W';
	}

	/** Message de démarrage : heure, eau, puissance et parts de la puissance au démarrage (null : répartition inconnue). */
	public static function ecsStartText($_name, $_ts, $_water, $_power, $_split) {
		$t = $_name . ' : chauffe démarrée à ' . date('H:i', (int) $_ts);
		if ($_water !== null && is_numeric($_water)) {
			$t .= ', eau à ' . self::kwh($_water) . ' °C';
		}
		$t .= ', ' . self::ecsPower($_power);
		if (is_array($_split) && isset($_split['edf'], $_split['bat'])) {
			$p = (float) $_power;
			$parts = array(array('sol', 'solaire', $p * (1 - $_split['edf'] - $_split['bat'])), array('edf', 'EDF', $p * $_split['edf']), array('bat', 'batterie', $p * $_split['bat']));
			$out = array();
			foreach ($parts as $x) {
				if ($x[2] >= 50) {
					$out[] = '{' . $x[0] . '}' . $x[1] . ' ' . self::ecsPower($x[2]) . '{/' . $x[0] . '}';
				}
			}
			if (count($out) > 0) {
				$t .= ' (' . implode(', ', $out) . ')';
			}
		}
		return $t . '.';
	}

	/**
	 * Message des coupures extérieures répétées du relais du ballon (voir energyManagerEngine::ecsCutWatch).
	 */
	public static function ecsCutsText($_name, $_n, $_water, $_min) {
		return $_name . ' : relais coupé ' . (int) $_n . ' fois en 10 minutes par autre chose que le plugin (eau à ' . round((float) $_water) . ' °C, minimum '
			. round((float) $_min) . ' °C). Chauffe considérée terminée pour aujourd\'hui : le plugin ne le rallume plus avant demain. '
			. 'Vérifiez qu\'aucun scénario ni thermostat externe ne coupe le ballon.';
	}

	/**
	 * Message du thermostat atteint : heure, température d'arrêt, départ, durée, énergie totale puis parts par source.
	 * @param array $_en état de la chauffe (kwh, sol, edf, bat, unk, ts, t0)
	 */
	public static function ecsStopText($_name, $_now, $_water, array $_en) {
		$t = $_name . ' : thermostat atteint à ' . date('H:i', (int) $_now);
		$hasW = ($_water !== null && is_numeric($_water));
		if ($hasW) {
			$t .= ', eau à ' . self::kwh($_water) . ' °C';
			if (isset($_en['t0']) && is_numeric($_en['t0'])) {
				$t .= ' (' . self::kwh($_en['t0']) . ' °C au départ)';
			}
		}
		$t .= '. Chauffe';
		if (isset($_en['ts']) && is_numeric($_en['ts']) && $_now > $_en['ts']) {
			$min = (int) round(($_now - (int) $_en['ts']) / 60);
			$t .= ' de ' . (($min >= 60) ? intdiv($min, 60) . ' h ' . sprintf('%02d', $min % 60) : $min . ' min');
		}
		$kwh = (float) $_en['kwh'];
		$t .= ' : ' . self::kwh($kwh) . ' kWh au total';
		$sum = (float) $_en['sol'] + (float) $_en['edf'] + (float) $_en['bat'];
		if ($kwh > 0 && $sum > 0 && (float) $_en['unk'] <= 0.1 * $kwh) {
			$out = array();
			foreach (array(array('sol', 'solaire'), array('edf', 'EDF'), array('bat', 'batterie')) as $x) {
				if ((float) $_en[$x[0]] >= 0.05) {
					$out[] = '{' . $x[0] . '}' . $x[1] . ' ' . self::kwh($_en[$x[0]]) . ' kWh{/' . $x[0] . '}';
				}
			}
			if (count($out) > 0) {
				$t .= ' (' . implode(', ', $out) . ')';
			}
		}
		return $t . '.';
	}
}
