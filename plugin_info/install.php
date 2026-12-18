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

require_once dirname(__FILE__) . '/../../../core/php/core.inc.php';

function energyManager_install() {
	// Sécurité : le plugin démarre TOUJOURS en mode simulation (aucun ordre envoyé).
	config::save('simulation', 1, 'energyManager');
	config::save('tesla_priority', 'tesla', 'energyManager');
	config::save('batt_target', 100, 'energyManager');
	energyManager_defaults();
	try {
		energyManager::ensureMainEquipment();
	} catch (Throwable $e) {
		log::add('energyManager', 'error', 'Installation : ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
	}
	energyManager_journalCron();
}

/** Tâche Jeedom du journal détaillé (rangement des fichiers, envoi vers GitHub) : toutes les heures à hh:05. */
function energyManager_journalCron() {
	try {
		class_exists('energyManager'); // charge la classe du plugin et son chargeur des classes d'aide
		energyManagerAudit::ensureCron();
	} catch (Throwable $e) {
		log::add('energyManager', 'error', 'Tâche du journal détaillé : ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
	}
}

function energyManager_update() {
	// Sécurité : une mise à jour ne doit jamais laisser le mode simulation indéfini (clé absente = simulation).
	$sim = config::byKey('simulation', 'energyManager', '');
	if ($sim === '' || $sim === null) {
		config::save('simulation', 1, 'energyManager');
	}
	energyManager_defaults();
	// Une erreur sur un équipement ne doit jamais faire échouer (et donc désactiver) le plugin : elle est journalisée.
	try {
		energyManager::ensureMainEquipment();
	} catch (Throwable $e) {
		log::add('energyManager', 'error', 'Mise à jour : ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
	}
	foreach (eqLogic::byType('energyManager') as $eq) {
		try {
			$eq->save();
		} catch (Throwable $e) {
			log::add('energyManager', 'error', 'Mise à jour de « ' . $eq->getName() . ' » : ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
		}
	}
	energyManager_journalCron();
}

/**
 * Options activées par défaut et affichées en case à cocher : la clé doit exister, sinon une page de configuration
 * enregistrée sans y toucher les désactiverait (case vide = 0).
 */
function energyManager_defaults() {
	foreach (array('inv_zero_ecs_edf', 'grey_hold', 'journal_on') as $k) {
		$v = config::byKey($k, 'energyManager', '');
		if ($v === '' || $v === null) {
			config::save($k, 1, 'energyManager');
		}
	}
	// liste affichée vide tant que la clé n'existe pas (le code retombait déjà sur « ampères »)
	$u = config::byKey('charge_unit', 'energyManager', '');
	if ($u === '' || $u === null) {
		config::save('charge_unit', 'A', 'energyManager');
	}
	// les habitudes sont réapprises au prochain cycle après une mise à jour (le journal détaille alors chaque source)
	cache::set('energyManager::habits_day', '');
	// mode réel : une clim « allumée » seulement en simulation (jamais commandée pour de vrai) est oubliée, elle refera la séquence du matin
	if ((string) config::byKey('simulation', 'energyManager', 1) === '0') {
		try {
			energyManager::purgeSimClims();
		} catch (Throwable $e) {
			log::add('energyManager', 'error', 'Mise à jour : ' . $e->getMessage());
		}
	}
}

function energyManager_remove() {
	foreach (array('daemon', 'journalTask') as $fn) {
		$cron = cron::byClassAndFunction('energyManager', $fn);
		if (is_object($cron)) {
			$cron->remove();
		}
	}
}
