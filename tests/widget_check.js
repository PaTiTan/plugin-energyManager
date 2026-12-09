// Vérifie le script du widget (dashboard et mobile) sans Jeedom : syntaxe, encadré « Si piloté », échappement.
// Lancer :  node tests/widget_check.js
'use strict'
const fs = require('fs')
const path = require('path')

let fail = 0
function check (name, cond) {
	console.log((cond ? '[ OK ] ' : '[FAIL] ') + name)
	if (!cond) { fail++ }
}

function scriptOf (version) {
	const html = fs.readFileSync(path.join(__dirname, '..', 'core', 'template', version, 'energyManager.html'), 'utf8')
	const m = html.match(/<script>([\s\S]*)<\/script>/)
	return m ? m[1] : ''
}

function jsStr (v) {
	return JSON.stringify(String(v)).slice(1, -1).replace(/'/g, '\\u0027').replace(/</g, '\\u003C').replace(/>/g, '\\u003E').replace(/&/g, '\\u0026')
}

// Exécute le script du widget dans un faux DOM et renvoie les éléments créés.
function run (code, vals, consumers) {
	const els = {}
	const el = (id) => {
		if (!els[id]) {
			els[id] = { id, textContent: '', innerHTML: '', className: '', value: '', disabled: false, style: {}, attrs: {},
				setAttribute (k, v) { this.attrs[k] = v }, getAttribute (k) { return this.attrs[k] === undefined ? null : this.attrs[k] }, blur () {} }
		}
		return els[id]
	}
	const src = code.replace(/#consumers#/g, JSON.stringify(consumers)).replace(/#([a-z0-9_]+)#/g, (all, k) => {
		if (k === 'uid') { return 'u1' }
		// les valeurs _val passent par jsStr() côté PHP : json_encode avec JSON_HEX_APOS/QUOT/TAG/AMP, sans les guillemets
		if (Object.prototype.hasOwnProperty.call(vals, k)) { return jsStr(vals[k]) }
		return /_id$/.test(k) ? '0' : ''
	})
	const document = { getElementById: el, activeElement: null }
	const jeedom = { cmd: { update: {}, addUpdateFunction () {}, execute () {} } }
	new Function('document', 'jeedom', 'setTimeout', src)(document, jeedom, (fn) => fn())
	return els
}

const base = { active_info_val: '1', sim_info_val: '0', preview_limits_val: '' }
const tile = (over) => Object.assign({ piloted: 1, piloted_id: 0, pilot_on_id: 0, pilot_off_id: 0, eq: 1, name: 'Radiateur bureau', type: 'simple',
	power_id: 0, power: 0, status_id: 0, status: 'OFF', preview_id: 0, preview: '' }, over)
const reason = "ATTENDRAIT — surplus 300 W < 700 W (l'injection)"

for (const version of ['dashboard', 'mobile']) {
	const code = scriptOf(version)
	let ok = true
	try { new Function(code.replace(/#consumers#/g, '[]')) } catch (e) { ok = false; console.log(e.message) }
	check(version + ' : syntaxe', ok)

	let d = run(code, base, [tile({ preview: reason })])
	check(version + ' : case réellement pilotée, pas d\'encadré', d['cons-u1'].innerHTML.indexOf('Si piloté') === -1)

	d = run(code, base, [tile({ piloted: 0, preview: reason })])
	const h = d['cons-u1'].innerHTML
	check(version + ' : voyant rouge, encadré affiché', h.indexOf('Si piloté') !== -1 && h.indexOf('ATTENDRAIT') !== -1)
	check(version + ' : raison échappée', h.indexOf('300 W &lt; 700 W') !== -1 && h.indexOf('300 W < 700') === -1 && h.indexOf("l'injection") === -1)

	d = run(code, Object.assign({}, base, { active_info_val: '0' }), [tile({ preview: reason })])
	check(version + ' : interrupteur rouge, encadré sur une case verte', d['cons-u1'].innerHTML.indexOf('Si piloté') !== -1)

	d = run(code, Object.assign({}, base, { sim_info_val: '1' }), [tile({ preview: reason })])
	check(version + ' : simulation, encadré affiché', d['cons-u1'].innerHTML.indexOf('Si piloté') !== -1)

	d = run(code, Object.assign({}, base, { active_info_val: '0' }), [tile({ preview: '' })])
	check(version + ' : aperçu vide, pas d\'encadré', d['cons-u1'].innerHTML.indexOf('Si piloté') === -1)

	const none = { textContent: '', style: { display: 'none' } }
	d = run(code, Object.assign({}, base, { active_info_val: '0', preview_limits_val: 'Hoymiles → 3200 W (injection 900 W > budget 500 W)' }), [])
	check(version + ' : limites affichées interrupteur rouge', (d['plim-u1'] || none).textContent.indexOf('Si piloté : Hoymiles → 3200 W') === 0 && (d['plim-u1'] || none).style.display !== 'none')
	d = run(code, Object.assign({}, base, { preview_limits_val: 'Hoymiles inchangé' }), [])
	check(version + ' : limites masquées quand le pilotage agit', d['plim-u1'] !== undefined && d['plim-u1'].style.display === 'none')

	// curseur de charge de la batterie
	const html = fs.readFileSync(path.join(__dirname, '..', 'core', 'template', version, 'energyManager.html'), 'utf8')
	check(version + ' : W1 plus de « 16 kWh »', html.indexOf('16 kWh') === -1)
	const cls = (e) => (e && e.getAttribute('class')) || ''
	d = run(code, Object.assign({}, base, { charge_level_val: 'low', charge_level_eff_val: 'low', charge_level_why_val: 'faible (1000 W) : choix de l\'utilisateur' }), [])
	check(version + ' : W2 choix = appliqué', / sel/.test(cls(d['chg-low-u1'])) && / eff/.test(cls(d['chg-low-u1'])) && !/ eff/.test(cls(d['chg-high-u1'])) && (d['chga-u1'] || {}).textContent === '')
	d = run(code, Object.assign({}, base, { charge_level_val: 'low', charge_level_eff_val: 'high', charge_level_why_val: 'auto ↑ à fond : faible insuffisante : 51 % prévus à 19h00 < 55 %' }), [])
	check(version + ' : W3 monté par le plugin', / sel/.test(cls(d['chg-low-u1'])) && / eff/.test(cls(d['chg-high-u1'])) && ((d['chga-u1'] || {}).textContent || '').indexOf('auto ↑') !== -1)
	check(version + ' : W4 raison affichée', ((d['chw-u1'] || {}).textContent || '') === 'Charge batterie : auto ↑ à fond : faible insuffisante : 51 % prévus à 19h00 < 55 %')
	check(version + ' : W5 raison en texte, pas en HTML', d['chw-u1'] !== undefined && d['chw-u1'].innerHTML === '')
}
check('dashboard et mobile identiques', scriptOf('dashboard').replace(/\s+/g, ' ') === scriptOf('mobile').replace(/\s+/g, ' '))

console.log(fail === 0 ? '\nwidget OK' : '\n' + fail + ' test(s) en échec.')
process.exit(fail === 0 ? 0 : 1)
