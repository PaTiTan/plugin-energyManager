<?php
/**
 * Imitation minimale du cœur de Jeedom pour les tests d'intégration (jamais livrée avec le plugin, jamais chargée par Jeedom).
 * tests/integration_test.php la copie dans un dossier temporaire organisé comme Jeedom (core/php/core.inc.php, plugins/energyManager).
 * Seules les méthodes que le plugin appelle sont imitées ; tout reste en mémoire.
 */

function __($_s, $_f = '') {
	return $_s;
}

/** Gabarit du widget réduit à la liste des consommateurs : les tests lisent le JSON passé au widget. */
function getTemplate($_folder, $_version, $_file, $_plugin = '') {
	return isset($GLOBALS['TEST_TEMPLATE']) ? $GLOBALS['TEST_TEMPLATE'] : '#consumers#'; // gabarit de test : voir integration_test.php
}
function template_replace($_replace, $_template) {
	return str_replace(array_keys($_replace), array_values($_replace), $_template);
}

class FakeCacheItem {
	private $v;
	public function __construct($v) {
		$this->v = $v;
	}
	public function getValue($_d = '') {
		return ($this->v === null) ? $_d : $this->v;
	}
}

class cache {
	public static $d = array();
	public static function byKey($_k) {
		return new FakeCacheItem(array_key_exists($_k, self::$d) ? self::$d[$_k] : null);
	}
	public static function set($_k, $_v, $_lifetime = 0) {
		self::$d[$_k] = $_v;
	}
	public static function delete($_k) {
		unset(self::$d[$_k]);
	}
}

class config {
	public static $d = array();
	public static function byKey($_k, $_p = 'core', $_def = '') {
		return array_key_exists($_k, self::$d) ? self::$d[$_k] : $_def;
	}
	public static function save($_k, $_v, $_p = 'core') {
		self::$d[$_k] = $_v;
	}
	public static function remove($_k, $_p = 'core') {
		unset(self::$d[$_k]);
	}
}

class DB {
	const FETCH_TYPE_ROW = 0;
	const FETCH_TYPE_ALL = 1;
	public static $fail = false;
	/** Seule requête du plugin : toute la configuration du plugin. */
	public static function Prepare($_sql, $_params, $_type = self::FETCH_TYPE_ROW) {
		if (self::$fail) {
			throw new Exception('base indisponible');
		}
		$rows = array();
		foreach (config::$d as $k => $v) {
			$rows[] = array('key' => $k, 'value' => is_array($v) ? json_encode($v) : $v);
		}
		return $rows;
	}
}

class log {
	public static $lines = array();
	public static function add($_p, $_lvl, $_m) {
		self::$lines[] = '[' . $_lvl . '] ' . $_m;
	}
	public static function getLogLevel($_log) {
		return 200;
	}
	/** Fichier du journal d'un plugin : dossier log/ de l'arborescence de test. */
	public static function getPathToLog($_log = 'core') {
		return dirname(__DIR__, 2) . '/log/' . $_log;
	}
}

/** Tâches planifiées (démon, envoi du journal) : gardées en mémoire. */
class cron {
	/** @var cron[] */
	public static $all = array();
	public $class = '';
	public $function = '';
	public $enable = 0;
	public $deamon = 0;
	public $schedule = '';
	public $timeout = 0;
	public $sleep = 0;
	public static function byClassAndFunction($_class, $_function) {
		foreach (self::$all as $c) {
			if ($c->class === $_class && $c->function === $_function) {
				return $c;
			}
		}
		return null;
	}
	public function setClass($_c) {
		$this->class = $_c;
	}
	public function setFunction($_f) {
		$this->function = $_f;
	}
	public function setEnable($_e) {
		$this->enable = $_e;
	}
	public function setDeamon($_d) {
		$this->deamon = $_d;
	}
	public function setSchedule($_s) {
		$this->schedule = $_s;
	}
	public function getSchedule() {
		return $this->schedule;
	}
	public function setTimeout($_t) {
		$this->timeout = $_t;
	}
	public function setDeamonSleepTime($_s) {
		$this->sleep = $_s;
	}
	public function running() {
		return false;
	}
	public function save() {
		if (!in_array($this, self::$all, true)) {
			self::$all[] = $this;
		}
	}
	public function remove() {
		self::$all = array_values(array_filter(self::$all, function ($c) {
			return $c !== $this;
		}));
	}
	public function halt() {
	}
	public function run() {
	}
}

class message {
	public static $lines = array();
	public static function add($_p, $_m) {
		self::$lines[] = $_m;
	}
}

class jeedom {
	/** Dossier temporaire imposé par un test (null : dossier propre à l'imitation, supprimé avec elle ; false : cœur sans cette méthode). */
	public static $tmpFolder = null;
	public static function versionAlias($_v) {
		return $_v;
	}
	public static function version() {
		return '4.4.0';
	}
	/** Dossier temporaire d'un plugin, créé au besoin comme celui de Jeedom. */
	public static function getTmpFolder($_plugin = null) {
		if (self::$tmpFolder === false) {
			throw new Error('Call to undefined method jeedom::getTmpFolder()');
		}
		if (self::$tmpFolder !== null) {
			return self::$tmpFolder;
		}
		$d = dirname(__DIR__, 2) . '/tmp' . (($_plugin !== null) ? '/' . $_plugin : '');
		if (!is_dir($d)) {
			mkdir($d, 0777, true);
		}
		return $d;
	}
}

class FakeHist {
	private $t;
	private $v;
	public function __construct($t, $v) {
		$this->t = $t;
		$this->v = $v;
	}
	public function getDatetime() {
		return date('Y-m-d H:i:s', $this->t);
	}
	public function getValue() {
		return $this->v;
	}
}

class history {
	/** id de commande => liste de array(horodatage, valeur) */
	public static $series = array();
	public static function all($_id, $_start, $_end) {
		$out = array();
		$a = strtotime($_start);
		$b = strtotime($_end);
		foreach ((isset(self::$series[$_id]) ? self::$series[$_id] : array()) as $p) {
			if ($p[0] >= $a && $p[0] <= $b) {
				$out[] = new FakeHist($p[0], $p[1]);
			}
		}
		return $out;
	}
	public static function getStatistique($_id, $_start, $_end) {
		$v = array();
		foreach (self::all($_id, $_start, $_end) as $h) {
			$v[] = (float) $h->getValue();
		}
		return count($v) ? array('avg' => array_sum($v) / count($v), 'min' => min($v), 'max' => max($v)) : array();
	}
}

class cmd {
	public static $map = array();   // forme humaine => cmd
	public static $byIds = array(); // id => cmd
	private static $next = 1000;
	public $calls = array();        // options reçues par execCmd (commandes action)
	public $value = null;
	public $collect = '';
	public $throws = false;
	protected $id;
	protected $type = 'info';
	protected $subType = 'numeric';
	protected $name = '';
	protected $logicalId = '';
	protected $eq = null;
	protected $configuration = array();
	protected $unite = '';
	protected $isHistorized = 0;

	/** Crée une commande (info par défaut) et l'enregistre sous sa forme humaine #[Test][Mock][nom]#. */
	public static function make($_name, $_value = null, $_type = 'info') {
		$c = new cmd();
		$c->name = $_name;
		$c->type = $_type;
		$c->value = $_value;
		$c->collect = date('Y-m-d H:i:s');
		self::$map['#[Test][Mock][' . $_name . ']#'] = $c;
		return $c;
	}
	public static function human($_name) {
		return '#[Test][Mock][' . $_name . ']#';
	}
	public function __construct() {
		$this->id = self::$next++;
		self::$byIds[$this->id] = $this;
	}
	public static $byStringLog = array(); // chaînes résolues (une requête en base chacune dans Jeedom)
	public static function byString($_s) {
		self::$byStringLog[] = $_s;
		if (!isset(self::$map[$_s])) {
			throw new Exception('Commande introuvable : ' . $_s);
		}
		return self::$map[$_s];
	}
	public static function byId($_id) {
		return isset(self::$byIds[$_id]) ? self::$byIds[$_id] : null;
	}
	public static $byEqLogicIdCalls = 0; // lectures de toutes les commandes d'un équipement (une requête)
	public static function byEqLogicId($_id) {
		self::$byEqLogicIdCalls++;
		$out = array();
		foreach (self::$byIds as $c) {
			if (is_object($c->eq) && (int) $c->eq->getId() === (int) $_id) {
				$out[] = $c;
			}
		}
		return $out;
	}
	public function execCmd($_options = null) {
		if ($this->throws) {
			throw new Exception('commande en panne');
		}
		if ($this->type === 'action') {
			$this->calls[] = $_options;
			return null;
		}
		return $this->value;
	}
	public function event($_v) {
		$this->value = $_v;
		$this->collect = date('Y-m-d H:i:s');
	}
	public function getId() {
		return $this->id;
	}
	public function getType() {
		return $this->type;
	}
	public function setType($_t) {
		$this->type = $_t;
	}
	public function getSubType() {
		return $this->subType;
	}
	public function setSubType($_t) {
		$this->subType = $_t;
	}
	public function getName() {
		return $this->name;
	}
	public function setName($_n) {
		$this->name = $_n;
	}
	public function getLogicalId() {
		return $this->logicalId;
	}
	public function setLogicalId($_l) {
		$this->logicalId = $_l;
	}
	public function getHumanName() {
		return '[Test][Mock][' . $this->name . ']';
	}
	public function getCollectDate() {
		return $this->collect;
	}
	public function getValueDate() {
		return $this->collect;
	}
	public function getEqLogic() {
		return $this->eq;
	}
	public function setEqLogic($_eq) {
		$this->eq = $_eq;
	}
	public function setEqLogic_id($_id) {
	}
	public function getConfiguration($_k = '', $_d = '') {
		return array_key_exists($_k, $this->configuration) ? $this->configuration[$_k] : $_d;
	}
	public function setConfiguration($_k, $_v) {
		$this->configuration[$_k] = $_v;
	}
	public function getUnite() {
		return $this->unite;
	}
	public function setUnite($_u) {
		$this->unite = $_u;
	}
	public function getIsHistorized() {
		return $this->isHistorized;
	}
	public function setIsHistorized($_h) {
		$this->isHistorized = $_h;
	}
	public function setIsVisible($_v) {
	}
	public function setTemplate($_a, $_b) {
	}
	public function setDisplay($_a, $_b) {
	}
	public function setOrder($_o) {
	}
	public function save() {
	}
	public function remove() {
	}
}

class eqLogic {
	public static $all = array();
	public static $saveFails = array(); // ids dont save() lève une exception
	public static $byTypeFails = false; // byType() lève une exception (base indisponible)
	private static $next = 1;
	protected $id;
	protected $eqType_name = '';
	protected $name = '';
	protected $isEnable = 1;
	protected $configuration = array();
	/** logicalId => cmd */
	public $cmds = array();
	public $saved = 0;

	/** Crée et enregistre un équipement du plugin. */
	public static function add($_obj, $_name, array $_cfg, $_type = null) {
		$_obj->eqType_name = ($_type === null) ? get_class($_obj) : $_type;
		$_obj->name = $_name;
		$_obj->configuration = $_cfg;
		self::$all[] = $_obj;
		return $_obj;
	}
	public function __construct() {
		$this->id = self::$next++;
	}
	public static $byTypeCalls = 0; // nombre de lectures de la liste des équipements (une requête en base chacune)
	public static function byType($_type, $_onlyEnable = false) {
		self::$byTypeCalls++;
		if (self::$byTypeFails) {
			throw new Exception('base indisponible');
		}
		return array_values(array_filter(self::$all, function ($e) use ($_type) {
			return $e->eqType_name === $_type;
		}));
	}
	public static function byId($_id) {
		foreach (self::$all as $e) {
			if ((int) $e->getId() === (int) $_id) {
				return $e;
			}
		}
		return null;
	}
	public function getId() {
		return $this->id;
	}
	public function getName() {
		return $this->name;
	}
	public function setName($_n) {
		$this->name = $_n;
	}
	public function getHumanName() {
		return '[Test][' . $this->name . ']';
	}
	public function getEqType_name() {
		return $this->eqType_name;
	}
	public function getIsEnable() {
		return $this->isEnable;
	}
	public function setIsEnable($_e) {
		$this->isEnable = $_e;
	}
	public function setIsVisible($_v) {
	}
	public function setEqType_name($_n) {
	}
	public function getConfiguration($_k = '', $_d = '') {
		if ($_k === '') {
			return $this->configuration;
		}
		return (array_key_exists($_k, $this->configuration) && $this->configuration[$_k] !== '') ? $this->configuration[$_k] : $_d;
	}
	public function setConfiguration($_k, $_v) {
		$this->configuration[$_k] = $_v;
	}
	public function save($_direct = false) {
		if (in_array($this->id, self::$saveFails, true)) {
			throw new Exception('enregistrement impossible');
		}
		$this->saved++;
	}
	public function remove() {
	}
	/** Commande par logicalId (créée à la volée comme commande info) ; sans logicalId : toutes les commandes du type. */
	public static $cmdLookups = 0; // recherches d'une commande par logicalId (une requête chacune dans Jeedom)
	public function getCmd($_type = null, $_logicalId = null, $_visible = null, $_multiple = false) {
		if ($_logicalId !== null) {
			self::$cmdLookups++;
		}
		if ($_logicalId === null) {
			$out = array();
			foreach (array_merge(array_values($this->cmds), cmd::byEqLogicId($this->id)) as $c) {
				if (($_type === null || $c->getType() === $_type) && !in_array($c, $out, true)) {
					$out[] = $c;
				}
			}
			return $out;
		}
		if (isset($this->cmds[$_logicalId])) {
			return $this->cmds[$_logicalId];
		}
		foreach (cmd::byEqLogicId($this->id) as $c) {
			if ($c->getLogicalId() === $_logicalId && ($_type === null || $c->getType() === $_type)) {
				return $c;
			}
		}
		return null;
	}
	public function checkAndUpdateCmd($_logicalId, $_value) {
		if (!isset($this->cmds[$_logicalId])) {
			$c = new cmd();
			$c->setLogicalId($_logicalId);
			$c->setName($_logicalId);
			$c->setEqLogic($this);
			$this->cmds[$_logicalId] = $c;
		}
		$this->cmds[$_logicalId]->event($_value);
	}
	public function refreshWidget() {
	}
	public function preToHtml($_version = 'dashboard') {
		return array('#id#' => $this->id, '#uid#' => 'u1');
	}
	public function postToHtml($_version, $_html) {
		return $_html;
	}
	public function toHtml($_version = 'dashboard') {
		return '';
	}
}
