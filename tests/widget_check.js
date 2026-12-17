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
function run (code, vals, consumers, pre) {
	// Node récent : sessionStorage existe en natif et garderait le volet ouvert d'un essai à l'autre ; chaque essai repart d'un navigateur neuf
	if (typeof sessionStorage !== 'undefined' && typeof sessionStorage.clear === 'function') { sessionStorage.clear() }
	const els = Object.assign({}, pre || {})
	const calls = []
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
	const updates = {}
	const jeedom = { cmd: { update: updates, addUpdateFunction (id, fn) { updates[id] = fn }, execute (o) { calls.push(o) } } }
	new Function('document', 'jeedom', 'setTimeout', src)(document, jeedom, (fn) => fn())
	Object.defineProperty(els, '__calls', { value: calls, enumerable: false })
	Object.defineProperty(els, '__update', { value: jeedom.cmd.update, enumerable: false })
	return els
}

const base = { active_info_val: '1', sim_info_val: '0', preview_limits_val: '' }
const tile = (over) => Object.assign({ piloted: 1, piloted_id: 0, pilot_on_id: 0, pilot_off_id: 0, eq: 1, name: 'Radiateur 1', type: 'simple',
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

	// encadré « Si piloté » au bas de la case Batterie : ce que le plugin ferait des limites de charge et de décharge (onduleur)
	const html0 = fs.readFileSync(path.join(__dirname, '..', 'core', 'template', version, 'energyManager.html'), 'utf8')
	check(version + ' P1 la ligne « Si piloté » sous le schéma n\'existe plus', html0.indexOf('id="plim-#uid#"') === -1)
	const lim = 'Hoymiles → 3200 W (injection 900 W > budget 500 W) · charge → 1500 W (SOC bas) · onduleur inchangé · teslasmartcharge : priorité voiture'
	const box = (over) => run(code, Object.assign({}, base, over), [])
	d = box({ active_info_val: '0', preview_limits_val: lim })
	check(version + ' P2 interrupteur rouge : encadré dans la case Batterie, charge et décharge seulement', d['batfo-u1'].style.display !== 'none'
		&& d['batpv-u1'].innerHTML.indexOf('Si piloté') !== -1 && d['batpv-u1'].innerHTML.indexOf('RÉGLERAIT') !== -1 && d['batpv-u1'].innerHTML.indexOf('charge → 1500 W (SOC bas)') !== -1
		&& d['batpv-u1'].innerHTML.indexOf('Hoymiles') === -1 && d['batpv-u1'].innerHTML.indexOf('teslasmartcharge') === -1)
	check(version + ' P2b la case Batterie s\'agrandit, le schéma aussi', d['batr-u1'].attrs.height === 118 && d['batclipr-u1'].attrs.height === 118 && d['batfill-u1'].attrs.height === 118)
	d = box({ sim_info_val: '1', preview_limits_val: 'Hoymiles inchangé · charge inchangée · onduleur inchangé' })
	check(version + ' P3 simulation, rien à changer : « INCHANGÉES » (vert)', d['batfo-u1'].style.display !== 'none' && d['batpv-u1'].innerHTML.indexOf('INCHANGÉES') !== -1 && d['batpv-u1'].innerHTML.indexOf('v-keep') !== -1)
	d = box({ active_info_val: '0', preview_limits_val: 'Sécurité : mesures périmées, aucune décision' })
	check(version + ' P4 texte libre (sécurité) : affiché en entier', d['batpv-u1'].innerHTML.indexOf('Sécurité : mesures périmées, aucune décision') !== -1 && d['batpv-u1'].innerHTML.indexOf('ATTENDRAIT') !== -1)
	d = box({ preview_limits_val: lim })
	check(version + ' P5 le pilotage agit : encadré masqué, cases à leur taille d\'origine', d['batfo-u1'].style.display === 'none' && d['batpv-u1'].innerHTML === '' && d['batr-u1'].attrs.height === 72 && d['batclipr-u1'].attrs.height === 72)
	// le dessin garde la même hauteur avec ou sans l'encadré : sinon tout le widget change d'échelle quand il apparaît ou disparaît
	{
		const vb = (html0.match(/<svg class="schema"[^>]*viewBox="([^"]+)"/) || [])[1]
		const on = box({ active_info_val: '0', preview_limits_val: lim }), off = box({ preview_limits_val: lim })
		check(version + ' P8 hauteur du dessin constante : viewBox fixe et jamais modifié par le script', vb === '0 0 560 338' && code.indexOf("el('schema')") === -1 && on['schema-u1'] === undefined && off['schema-u1'] === undefined)
	}
	d = box({ active_info_val: '0', preview_limits_val: '' })
	check(version + ' P6 aucun aperçu des limites : encadré masqué', d['batfo-u1'].style.display === 'none' && d['batr-u1'].attrs.height === 72)
	d = box({ active_info_val: '0', preview_limits_val: 'charge → 1500 W (a < b & "c")' })
	check(version + ' P7 raison échappée', d['batpv-u1'].innerHTML.indexOf('a &lt; b') !== -1 && d['batpv-u1'].innerHTML.indexOf('a < b') === -1)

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

	// v0.17 : résumé repliable, courbes du plan, équipements actifs au-dessus de la maison
	const planOk = JSON.stringify({ v: 1, at: '14:30', now_h: 14.5, reserve: 55, hc: [[60, 420], [840, 960]],
		days: [{ sun: Array(24).fill(0.5), cons: Array(24).fill(0.4), soc: Array(25).fill(60), edf_hc: 1.9, edf_hp: 0.5, lost: 0, full_at: 15, grey_from: null, known: true, text: 'Aujourd’hui : test' },
			{ sun: Array(24).fill(0.1), cons: Array(24).fill(0.5), soc: Array(25).fill(45), edf_hc: 5, edf_hp: 11, lost: 0, full_at: null, grey_from: 6, known: true, text: 'Demain : test' }],
		real: { sun: [0, 0.1], cons: [0.4, 0.5], soc: [60, 59] }, line1: 'Batterie pleine vers 15 h · EDF prévu 2,4 kWh (1,9 en HC)', line2: 'Demain gris : période grise dès 6 h' })
	let w = run(code, Object.assign({}, base, { plan_val: planOk, flows_val: '[]' }), [])
	check(version + ' W1 résumé affiché', w['s1-u1'].textContent.indexOf('Batterie pleine vers 15 h') === 0 && w['s2-u1'].textContent === 'Demain gris : période grise dès 6 h')
	check(version + ' W2 replié par défaut', w['day-u1'].style.display === 'none' && w['tog-u1'].textContent === 'Voir la journée')
	w['tog-u1'].onclick()
	check(version + ' W3 ouvert : courbe et texte du jour', w['day-u1'].style.display !== 'none' && w['chart-u1'].innerHTML.indexOf('<polyline') !== -1 && w['dtxt-u1'].textContent === 'Aujourd’hui : test')
	w['dm-u1'].onclick()
	check(version + ' W3b demain : texte de demain, pas de trait « maintenant »', w['dtxt-u1'].textContent === 'Demain : test' && w['chart-u1'].innerHTML.indexOf('14:30') === -1)
	w = run(code, Object.assign({}, base, { plan_val: '{cassé', flows_val: 'x' }), [])
	check(version + ' W4 plan et flux illisibles : résumé masqué, aucun équipement', w['sum-u1'].style.display === 'none' && w['act-u1'].innerHTML === '')
	const fl = (n) => JSON.stringify(Array.from({ length: n }, (_, i) => ({ n: 'Équip ' + i, w: 1000 - i, s: ['soleil', 'batterie', 'edf'][i % 3] })))
	w = run(code, Object.assign({}, base, { plan_val: planOk, flows_val: fl(2) }), [])
	check(version + ' W5 deux équipements : deux cases, flux orange et vert', (w['act-u1'].innerHTML.match(/class="bub/g) || []).length === 2 && w['act-u1'].innerHTML.indexOf('#3ecf63') !== -1)
	w = run(code, Object.assign({}, base, { plan_val: planOk, flows_val: fl(5) }), [])
	check(version + ' W6 cinq équipements : cinq cases, pas de +N', (w['act-u1'].innerHTML.match(/class="bub/g) || []).length === 5 && w['act-u1'].innerHTML.indexOf('>+') === -1)
	w = run(code, Object.assign({}, base, { plan_val: planOk, flows_val: fl(7) }), [])
	check(version + ' W6b sept équipements : cinq cases et +2', (w['act-u1'].innerHTML.match(/class="bub/g) || []).length === 5 && w['act-u1'].innerHTML.indexOf('+2') !== -1)
	// chaque clim a sa bulle : la puissance de l'unité commune sur une seule, « commune » sur les autres, détail en infobulle
	const climFl = JSON.stringify([{ n: 'Clim chambre', w: 222, s: 'soleil', c: 1, t: 'Chaud · consigne 21,5 °C · pièce 19,1 °C' }, { n: 'Clim bureau', w: null, s: 'soleil', c: 1, t: 'Chaud · consigne 20 °C' }, { n: 'Clim salon', w: null, s: 'soleil', c: 1 }])
	w = run(code, Object.assign({}, base, { plan_val: planOk, flows_val: climFl }), [])
	check(version + ' W9 trois clims : trois bulles, 222 W une fois, « commune » deux fois, infobulle',
		(w['act-u1'].innerHTML.match(/class="bub/g) || []).length === 3 && (w['act-u1'].innerHTML.match(/222 W/g) || []).length === 1
		&& (w['act-u1'].innerHTML.match(/commune/g) || []).length === 2 && w['act-u1'].innerHTML.indexOf('<title>Chaud · consigne 21,5 °C · pièce 19,1 °C</title>') !== -1)
	// soleil normal en pointillés, scénario prudent en bande pâle (quand le plan fournit sun_n)
	const planN = JSON.parse(planOk); planN.days[0].sun_n = Array(24).fill(1.0); planN.days[1].sun_n = Array(24).fill(0.3)
	w = run(code, Object.assign({}, base, { plan_val: JSON.stringify(planN), flows_val: '[]' }), [])
	w['tog-u1'].onclick()
	check(version + ' W8 bande du scénario prudent sous la prévision normale', w['chart-u1'].innerHTML.indexOf('data-k="band"') !== -1)
	w = run(code, Object.assign({}, base, { plan_val: planOk, flows_val: '[]' }), [])
	w['tog-u1'].onclick()
	check(version + ' W8b sans prévision normale : pas de bande', w['chart-u1'].innerHTML.indexOf('data-k="band"') === -1)
	// v0.29 : barres par source, ciel, étage batterie
	const planMix = JSON.parse(planOk)
	planMix.days[0].mix = Array.from({ length: 24 }, () => [0.1, 0.2, 0.1]); planMix.days[1].mix = Array.from({ length: 24 }, () => [0, 0.3, 0.2])
	planMix.days[0].rise = 521; planMix.days[0].set = 1025; planMix.days[1].rise = 521; planMix.days[1].set = 1025
	planMix.real = { sun: [0, 0, 0.5], cons: [0.4, null, 0.5], soc: [60, 59, 58], edf: [0.1, null, 0.1], bat: [0.3, null, 0.2] }
	const chartOf = (plan, tomorrow) => { const x = run(code, Object.assign({}, base, { plan_val: JSON.stringify(plan), flows_val: '[]' }), []); x['tog-u1'].onclick(); if (tomorrow) { x['dm-u1'].onclick() } return x['chart-u1'].innerHTML }
	let ch = chartOf(planMix)
	check(version + ' W10 barres par source : heure 0 (batterie et EDF), heure 2 (soleil), plus de courbe de maison', ch.indexOf('class="bar" data-h="0"') !== -1 && /class="bar" data-h="0"[^>]*fill="#3ecf63"/.test(ch) && /class="bar" data-h="2"[^>]*fill="#f5a623"/.test(ch) && ch.indexOf('#4ec9b0') === -1)
	check(version + ' W10b plan ancien (sans mix ni EDF réels) : barres estimées, sans erreur', chartOf(JSON.parse(planOk)).indexOf('class="bar"') !== -1)
	check(version + ' W10c heure sans mesure : pas de barre, ni NaN ni undefined', ch.indexOf('class="bar" data-h="1"') === -1 && ch.indexOf('NaN') === -1 && ch.indexOf('undefined') === -1)
	const planSun = JSON.parse(JSON.stringify(planMix)); planSun.real = { sun: [2], cons: [0.4], soc: [60], edf: [0], bat: [0] }
	ch = chartOf(planSun)
	const cols0 = (ch.match(/class="bar" data-h="0"[^>]*fill="(#[0-9a-f]{6})"/g) || []).map((s) => s.match(/fill="(#[0-9a-f]{6})"/)[1])
	check(version + ' W10d soleil plus fort que la maison : barre entièrement jaune, aucune hauteur négative', cols0.length >= 1 && cols0.every((c) => c === '#f5a623') && ch.indexOf('height="-') === -1)
	const planNoSky = JSON.parse(JSON.stringify(planMix)); delete planNoSky.days[0].rise; delete planNoSky.days[0].set
	ch = chartOf(planNoSky)
	check(version + ' W10e sans lever ni coucher : ni soleil ni lune', ch.indexOf('☀') === -1 && ch.indexOf('🌙') === -1 && chartOf(planMix).indexOf('🌙') !== -1 && chartOf(planMix).indexOf('id="sky-u1"') !== -1)
	ch = chartOf(planMix)
	check(version + ' W10f EDF en heures creuses (bleu, 15 h) et en heures pleines (rouge, 17 h)', /class="bar" data-h="15"[^>]*fill="#4a90d9"/.test(ch) && /class="bar" data-h="17"[^>]*fill="#e2574c"/.test(ch))
	{ const tmw = chartOf(planMix, true); check(version + ' W10g demain : toutes les heures prévues, trait « maintenant » absent', tmw.indexOf('class="bar" data-h="0"') !== -1 && tmw.indexOf('14:30') === -1) }
	// v0.29 : curseur d'heure et bulle de détail
	const dayOf = (plan) => { const x = run(code, Object.assign({}, base, { plan_val: JSON.stringify(plan), flows_val: '[]' }), []); x['tog-u1'].onclick(); return x }
	const setCur = (x, v) => { x['cur-u1'].value = v; x['cur-u1'].oninput() }
	let cw = dayOf(planMix)
	check(version + ' W11 bulle ouverte sur l\'heure courante par défaut, curseur placé dessus', cw['chart-u1'].innerHTML.indexOf('data-k="bubble"') !== -1 && cw['cur-u1'].value === '14' && cw['chart-u1'].innerHTML.indexOf('14 h') !== -1)
	setCur(cw, '0')
	check(version + ' W11a heure mesurée : « 0 h · réel », soleil direct, EDF heures pleines, batterie en %', /0 h · réel/.test(cw['chart-u1'].innerHTML) && cw['chart-u1'].innerHTML.indexOf('Soleil direct') !== -1 && cw['chart-u1'].innerHTML.indexOf('EDF heures pleines') !== -1 && cw['chart-u1'].innerHTML.indexOf('60 %') !== -1 && cw['chart-u1'].innerHTML.indexOf('≈') === -1)
	setCur(cw, '17')
	check(version + ' W11b heure à venir : « 17 h · prévu »', /17 h · prévu/.test(cw['chart-u1'].innerHTML))
	cw['chart-u1'].onclick({ target: { getAttribute: (k) => (k === 'data-h' ? '5' : null) } })
	check(version + ' W11c toucher une barre (heure déjà passée) : bulle sur 5 h et curseur déplacé', /5 h · réel/.test(cw['chart-u1'].innerHTML) && cw['cur-u1'].value === '5')
	cw['chart-u1'].onclick({ target: { getAttribute: () => null } })
	check(version + ' W11d toucher le fond : rien ne change', /5 h · réel/.test(cw['chart-u1'].innerHTML))
	setCur(cw, '13')
	check(version + ' W11e heure réelle sans mesure : « pas de mesure »', cw['chart-u1'].innerHTML.indexOf('pas de mesure') !== -1)
	cw = dayOf(JSON.parse(planOk)); setCur(cw, '17')
	check(version + ' W11f plan ancien : valeurs estimées marquées ≈', cw['chart-u1'].innerHTML.indexOf('≈') !== -1)
	cw = dayOf(planMix); setCur(cw, '3'); cw['dm-u1'].onclick()
	check(version + ' W11g demain : curseur remis à midi, bulle « prévu »', cw['cur-u1'].value === '12' && /12 h · prévu/.test(cw['chart-u1'].innerHTML))
	setCur(cw, 'abc'); const lo = cw['cur-u1'].value; setCur(cw, '99')
	check(version + ' W11h valeur hors limites ou illisible : ramenée entre 0 et 23, sans erreur', lo === '0' && cw['cur-u1'].value === '23' && /23 h/.test(cw['chart-u1'].innerHTML))
	// v0.29 : score d'autonomie du jour
	const autoOf = (plan, den, tomorrow) => { const x = run(code, Object.assign({}, base, { plan_val: JSON.stringify(plan), flows_val: '[]', day_energy_val: den === undefined ? '' : JSON.stringify(den) }), []); x['tog-u1'].onclick(); if (tomorrow) { x['dm-u1'].onclick() } return x['auto-u1'] }
	let au = autoOf(JSON.parse(planOk), { imp: 4.9, house: 14.8 })
	check(version + ' W12 compteurs du jour : « Autonomie 67 % », infobulle sur les compteurs', au.textContent === 'Autonomie 67 %' && /compteurs/.test(au.attrs.title || ''))
	check(version + ' W12b achat supérieur à la conso : borné à 0 %', autoOf(JSON.parse(planOk), { imp: 20, house: 10 }).textContent === 'Autonomie 0 %')
	const planZero = JSON.parse(planOk); planZero.days[0].cons = Array(24).fill(0); planZero.days[1].cons = Array(24).fill(0)
	check(version + ' W12c conso nulle partout (compteur et plan) : pas de score', autoOf(planZero, { imp: 0, house: 0 }).textContent === '')
	au = autoOf(JSON.parse(planOk), undefined)
	check(version + ' W12d sans compteurs : calculé depuis le plan (1 − 2,4 / 9,6 = 75 %), infobulle « plan »', au.textContent === 'Autonomie 75 %' && /plan/.test(au.attrs.title || ''))
	check(version + ' W12e demain : toujours d\'après le plan, jamais les compteurs d\'aujourd\'hui (16 kWh d\'EDF pour 12 kWh : 0 %)', autoOf(JSON.parse(planOk), { imp: 4.9, house: 14.8 }, true).textContent === 'Autonomie 0 %')
	check(version + ' W12f un seul compteur renseigné : retombe sur le plan', autoOf(JSON.parse(planOk), { imp: null, house: 14.8 }).textContent === 'Autonomie 75 %')
	w = run(code, Object.assign({}, base, { plan_val: planOk, flows_val: JSON.stringify([{ n: '<b>x</b>', w: 500, s: 'soleil' }]) }), [])
	check(version + ' W7 nom échappé', w['act-u1'].innerHTML.indexOf('<b>') === -1 && w['act-u1'].innerHTML.indexOf('&lt;b&gt;') !== -1)

	// v0.18 : fenêtre de dialogue (bouton Messages, volet par-dessus le schéma), journée par-dessus le schéma, schéma ajusté au cadre
	const t0 = Math.floor(Date.now() / 1000)
	const dlg = (msgs) => JSON.stringify({ v: 1, unread: 0, msgs: msgs })
	const two = dlg([{ id: 2, t: t0 - 60, k: 'imprevu', x: 'La maison <b>consomme</b> plus', r: 0 }, { id: 1, t: t0 - 3600, k: 'plan', x: 'Aujourd’hui : plan', r: 0 }])
	w = run(code, Object.assign({}, base, { plan_val: planOk, dialog_val: two }), [])
	check(version + ' W9 pastille : nombre de non lus', w['msgn-u1'].textContent === '2' && w['msgn-u1'].style.display !== 'none')
	w = run(code, Object.assign({}, base, { plan_val: planOk, dialog_val: dlg([{ id: 1, t: t0 - 60, k: 'plan', x: 'lu', r: 1 }]) }), [])
	check(version + ' W9b aucun non lu : pastille masquée', w['msgn-u1'].style.display === 'none')
	w = run(code, Object.assign({}, base, { plan_val: planOk, dialog_val: two, dialog_read_id: '77' }), [])
	w['tog-u1'].onclick()
	w['msg-u1'].onclick()
	const readCalls = w.__calls.filter((c) => String(c.id) === '77')
	check(version + ' W10 Messages : volet ouvert, journée fermée, « lu » envoyé', w['dlg-u1'].style.display !== 'none' && w['day-u1'].style.display === 'none' && readCalls.length === 1
		&& w['msgn-u1'].style.display === 'none')
	w['msg-u1'].onclick()
	check(version + ' W10b second clic : volet fermé', w['dlg-u1'].style.display === 'none')
	const list = w['dlist-u1'].innerHTML
	check(version + ' W11 liste : type, texte échappé, plus récent en tête', list.indexOf('IMPRÉVU') !== -1 && list.indexOf('IMPRÉVU') < list.indexOf('PLAN DU JOUR')
		&& list.indexOf('<b>consomme') === -1 && list.indexOf('&lt;b&gt;consomme') !== -1)
	const qWait = dlg([{ id: 5, t: t0 - 60, k: 'question', x: 'Je garde la batterie ?', r: 0, q: { until: t0 + 3600, def: 'je fais comme d’habitude', a: null } }])
	w = run(code, Object.assign({}, base, { plan_val: planOk, dialog_val: qWait, dialog_reply_id: '88' }), [])
	const hq = w['dlist-u1'].innerHTML
	check(version + ' W12 question : OUI / NON', hq.indexOf('data-a="OUI"') !== -1 && hq.indexOf('data-a="NON"') !== -1 && hq.indexOf('sinon je fais comme d’habitude') !== -1)
	const yes = { getAttribute: (k) => ({ 'data-q': '5', 'data-a': 'OUI' })[k] === undefined ? null : ({ 'data-q': '5', 'data-a': 'OUI' })[k] }
	w['dlist-u1'].onclick({ target: yes })
	const rep = w.__calls.filter((c) => String(c.id) === '88')
	check(version + ' W12b clic OUI : réponse envoyée et affichée', rep.length === 1 && rep[0].value.message === '5;OUI' && w['dlist-u1'].innerHTML.indexOf('Ta réponse : OUI') !== -1
		&& w['dlist-u1'].innerHTML.indexOf('data-a="OUI"') === -1)
	const qExp = dlg([{ id: 6, t: t0 - 7200, k: 'question', x: 'Ancienne question ?', r: 1, q: { until: t0 - 60, def: 'd', a: null } }])
	w = run(code, Object.assign({}, base, { plan_val: planOk, dialog_val: qExp }), [])
	check(version + ' W13 question expirée', w['dlist-u1'].innerHTML.indexOf('Sans réponse, j’ai gardé ma règle.') !== -1 && w['dlist-u1'].innerHTML.indexOf('data-a=') === -1
		&& w['msgn-u1'].style.display === 'none')
	w = run(code, Object.assign({}, base, { plan_val: planOk, dialog_val: two }), [])
	w['msg-u1'].onclick()
	w['tog-u1'].onclick()
	check(version + ' W14 journée : messages fermés, « Fermer la journée »', w['dlg-u1'].style.display === 'none' && w['day-u1'].style.display !== 'none' && w['tog-u1'].textContent === 'Fermer la journée')
	w['dayx-u1'].onclick()
	check(version + ' W14b Fermer : journée fermée', w['day-u1'].style.display === 'none' && w['tog-u1'].textContent === 'Voir la journée')
	// mode Prévision / Instantané : le bouton actif est repéré, un clic envoie la bonne commande
	w = run(code, Object.assign({}, base, { plan_val: planOk, instant_info_val: '0', mode_forecast_id: '31', mode_instant_id: '32' }), [])
	check(version + ' W20 mode Prévision actif par défaut', /\bactive\b/.test(w['bmf-u1'].className) && !/\bactive\b/.test(w['bmi-u1'].className))
	w = run(code, Object.assign({}, base, { plan_val: planOk, instant_info_val: '1', mode_forecast_id: '31', mode_instant_id: '32' }), [])
	check(version + ' W20b mode Instantané actif', /\bactive\b/.test(w['bmi-u1'].className) && !/\bactive\b/.test(w['bmf-u1'].className))
	w['bmf-u1'].onclick(); w['bmi-u1'].onclick()
	check(version + ' W20c clics : commandes Prévision puis Instantané', w.__calls.filter((c) => String(c.id) === '31').length === 1 && w.__calls.filter((c) => String(c.id) === '32').length === 1)
	// le volet ouvert survit à un redessin du widget par Jeedom (état gardé dans la session du navigateur)
	const store = {}
	globalThis.sessionStorage = { getItem: (k) => (k in store ? store[k] : null), setItem: (k, v) => { store[k] = String(v) } }
	w = run(code, Object.assign({}, base, { plan_val: planOk, dialog_val: two, dialog_read_id: '77' }), [])
	w['msg-u1'].onclick()
	w = run(code, Object.assign({}, base, { plan_val: planOk, dialog_val: two, dialog_read_id: '77' }), [])
	check(version + ' W21 widget redessiné : le volet Messages reste ouvert avec sa liste', w['dlg-u1'].style.display !== 'none' && w['dlist-u1'].innerHTML.indexOf('IMPRÉVU') !== -1 && w['msgn-u1'].style.display === 'none')
	w['msg-u1'].onclick()
	w = run(code, Object.assign({}, base, { plan_val: planOk, dialog_val: two }), [])
	check(version + ' W21b volet fermé par l\'utilisateur : reste fermé après redessin', w['dlg-u1'].style.display === 'none')
	// v0.20 : onglet Plan (plans des dernières 24 h, ne compte pas dans la pastille)
	const wp = JSON.stringify({ v: 1, unread: 0, msgs: [{ id: 1, t: t0 - 60, k: 'expl', x: 'Explication', r: 1 }],
		plans: [{ t: t0 - 60, a: 1, x: 'Plan récent a < b & c' }, { t: t0 - 1800, a: 0, x: 'Plan ancien' }] })
	w = run(code, Object.assign({}, base, { plan_val: planOk, dialog_val: wp }), [])
	w['msg-u1'].onclick()
	check(version + ' W-P1 onglet Messages par défaut', / active/.test(w['dtab-m-u1'].className) && !/ active/.test(w['dtab-p-u1'].className) && w['dlist-u1'].innerHTML.indexOf('Explication') !== -1 && w['dlist-u1'].innerHTML.indexOf('Plan ancien') === -1)
	w['dtab-p-u1'].onclick()
	const lp = w['dlist-u1'].innerHTML
	check(version + ' W-P2 onglet Plan : plans, plus récent en tête, demandé / auto', / active/.test(w['dtab-p-u1'].className) && lp.indexOf('Explication') === -1
		&& lp.indexOf('Plan récent') !== -1 && lp.indexOf('Plan récent') < lp.indexOf('Plan ancien') && lp.indexOf('demandé') !== -1 && lp.indexOf('auto') !== -1)
	check(version + ' W-P3 les plans n\'allument pas la pastille', w['msgn-u1'].style.display === 'none')
	check(version + ' W-P4 texte du plan échappé', lp.indexOf('a &lt; b &amp; c') !== -1 && lp.indexOf('a < b') === -1)
	w = run(code, Object.assign({}, base, { plan_val: planOk, dialog_val: wp }), [])
	check(version + ' W-P5 widget redessiné : l\'onglet Plan reste choisi', w['dlg-u1'].style.display !== 'none' && / active/.test(w['dtab-p-u1'].className) && w['dlist-u1'].innerHTML.indexOf('Plan récent') !== -1)
	w = run(code, Object.assign({}, base, { plan_val: planOk, dialog_val: dlg([]) }), [])
	check(version + ' W-P6 aucun plan : texte d\'attente', w['dlist-u1'].innerHTML.indexOf('Aucun plan dans les dernières 24 h.') !== -1)
	// v0.21 : onglet Bilan (jour / mois / saison, piloté contre référence, prudence apprise)
	const grp = (k, over) => Object.assign({ k: k, m: 'R', ok: 1, today: false, n: 1, nok: 1, hp: 3, hc: 1, exp: 0.8, pv: 6, hid: 0.5, cost: 1.23, auto: 87, auton: 72, loss: null, cp: null, cr: null }, over)
	const bil = JSON.stringify({ days: [grp('20261216', { today: true, ok: 0, nok: 0, hp: 1.5, hc: 2.25, cost: 0.7, loss: 0.4 }), grp('20261215')],
		months: [grp('202612', { n: 2, nok: 1, cost: 1.93, cp: 1.23, cr: 2.4 })], seasons: [grp('2026H', { n: 2, nok: 1, cost: 1.93, cp: 1.23, cr: 2.4 })],
		last30: grp('', {}), prudence: { ratio: 0.72, n: 30, text: 'Prudence apprise : 72 % (30 jours).' } })
	const bclick = (w, per) => w['dlist-u1'].onclick({ target: { getAttribute: (k) => (k === 'data-b' ? per : null) } })
	w = run(code, Object.assign({}, base, { plan_val: planOk, dialog_val: wp, bilan_val: bil }), [])
	w['msg-u1'].onclick(); w['dtab-b-u1'].onclick()
	const bj = w['dlist-u1'].innerHTML
	check(version + ' WB1 onglet Bilan : jours, aujourd\'hui en tête, coût en euros', / active/.test(w['dtab-b-u1'].className) && !/ active/.test(w['dtab-m-u1'].className)
		&& bj.indexOf('aujourd’hui') !== -1 && bj.indexOf('0,70 €') !== -1 && bj.indexOf('1,23 €') !== -1 && bj.indexOf('aujourd’hui') < bj.indexOf('15/12') && bj.indexOf('Explication') === -1)
	check(version + ' WB2 prudence apprise affichée, estimations et jour incomplet signalés', bj.indexOf('Prudence apprise : 72 % (30 jours).') !== -1 && bj.indexOf('estimé') !== -1 && bj.indexOf('en cours') !== -1)
	bclick(w, 'm')
	const bm = w['dlist-u1'].innerHTML
	check(version + ' WB3 période Mois : mois, coût et comparaison piloté / référence', bm.indexOf('12/2026') !== -1 && bm.indexOf('1,93 €') !== -1 && bm.indexOf('2,40 €') !== -1 && bm.indexOf('1,17') !== -1 && bm.indexOf('aujourd’hui') === -1)
	bclick(w, 's')
	check(version + ' WB4 période Saison : « Hiver 2026-2027 »', w['dlist-u1'].innerHTML.indexOf('Hiver 2026-2027') !== -1)
	check(version + ' WB5 le bilan n\'allume pas la pastille', w['msgn-u1'].style.display === 'none')
	w = run(code, Object.assign({}, base, { plan_val: planOk, dialog_val: wp, bilan_val: bil }), [])
	check(version + ' WB6 widget redessiné : onglet Bilan et période Saison gardés', / active/.test(w['dtab-b-u1'].className) && w['dlist-u1'].innerHTML.indexOf('Hiver 2026-2027') !== -1)
	w = run(code, Object.assign({}, base, { plan_val: planOk, dialog_val: wp, bilan_val: 'pas du json' }), [])
	check(version + ' WB7 bilan illisible : pas d\'erreur, texte d\'attente', w['dlist-u1'].innerHTML.indexOf('Pas encore de bilan') !== -1)
	w['dtab-m-u1'].onclick()
	// v0.21.1 : une mise à jour de Jeedom dont la valeur est échappée (HTML) ou vide ne vide plus les messages
	w = run(code, Object.assign({}, base, { plan_val: planOk, dialog_val: wp, dialog_id: '55' }), [])
	w['dtab-m-u1'].onclick(); w['msg-u1'].onclick()
	w.__update['55']({ display_value: wp.replace(/"/g, '&quot;') })
	check(version + ' WD1 valeur échappée (&quot;) : les messages restent affichés', w['dlist-u1'].innerHTML.indexOf('Explication') !== -1)
	w.__update['55']({ value: '', display_value: '' })
	check(version + ' WD2 valeur vide : les messages restent affichés', w['dlist-u1'].innerHTML.indexOf('Explication') !== -1)
	w.__update['55']({ value: JSON.stringify({ v: 1, unread: 0, msgs: [{ id: 9, t: t0, k: 'expl', x: 'Nouveau message', r: 1 }], plans: [] }) })
	check(version + ' WD3 valeur valide : la liste est remplacée', w['dlist-u1'].innerHTML.indexOf('Nouveau message') !== -1 && w['dlist-u1'].innerHTML.indexOf('Explication') === -1)
	// v0.22 : parts du ballon colorées dans les messages (jaune solaire, bleu EDF, vert batterie) ; le texte reste échappé
	const tm = JSON.stringify({ v: 1, unread: 0, plans: [], msgs: [{ id: 5, t: t0, k: 'expl', x: 'Ballon : thermostat atteint, 4,3 kWh au total ({sol}solaire 3,1 kWh{/sol}, {edf}EDF 1,2 kWh{/edf}, {bat}batterie 0,1 kWh{/bat}) <b>x</b>.', r: 1 }] })
	w = run(code, Object.assign({}, base, { plan_val: planOk, dialog_val: tm }), [])
	w['dtab-m-u1'].onclick(); w['msg-u1'].onclick()
	const tj = w['dlist-u1'].innerHTML
	check(version + ' WT1 parts colorées : jaune solaire, bleu EDF, vert batterie', tj.indexOf('<span style="color:#f5a623">solaire 3,1 kWh</span>') !== -1 && tj.indexOf('<span style="color:#4a90d9">EDF 1,2 kWh</span>') !== -1
		&& tj.indexOf('<span style="color:#3ecf63">batterie 0,1 kWh</span>') !== -1 && tj.indexOf('{sol}') === -1 && tj.indexOf('{/edf}') === -1)
	check(version + ' WT2 le reste du texte est toujours échappé', tj.indexOf('<b>x</b>') === -1 && tj.indexOf('&lt;b&gt;x&lt;/b&gt;') !== -1)
	w['dtab-m-u1'].onclick(); w['msg-u1'].onclick()
	delete globalThis.sessionStorage
	// énergie du jour sur le schéma et encadré Limites en trois lignes
	w = run(code, Object.assign({}, base, { plan_val: planOk, day_energy_val: JSON.stringify({ pv: 4.844, imp: 5.917, house: 9.99, bin: 1.59, bout: 0.82 }), hoy_limit_val: '7600', charge_limit_val: '999', inv_limit_val: '4000' }), [])
	check(version + ' W22 énergie du jour sous les valeurs : les kWh seuls, sans les mots « prod. jour / achat jour / conso jour »', w['pvk-u1'].textContent === '4,84 kWh' && w['gridk-u1'].textContent === '5,92 kWh' && w['housek-u1'].textContent === '9,99 kWh')
	// case batterie : à gauche, flèche rouge + charge du jour, en dessous flèche verte + décharge du jour (le bas de la case reste libre)
	check(version + ' W22a batterie : charge et décharge du jour, une flèche chacune', w['batk-u1'].textContent === '1,59 kWh' && w['batk2-u1'].textContent === '0,82 kWh'
		&& w['batka-u1'].style.display !== 'none' && w['batkb-u1'].style.display !== 'none')
	{
		const html = fs.readFileSync(path.join(__dirname, '..', 'core', 'template', version, 'energyManager.html'), 'utf8')
		const bat = (html.match(/<g class="node bat"[\s\S]*?<\/g><g class="cl"/) || [''])[0]
		const arrow = (cls, glyph) => new RegExp('id="batk' + cls + '-#uid#"[^>]*>' + glyph + '<').test(bat)
		check(version + ' W22e batterie : ▲ pour la charge (rouge), ▼ pour la décharge (vert), à gauche de la case',
			/class="arw chg" id="batka-#uid#" x="(\d+)"/.test(bat) && arrow('a', '▲') && arrow('b', '▼') && /class="arw dis" id="batkb-#uid#"/.test(bat)
			&& /\.arw\.chg \{ fill:#e5484d \}/.test(html) && /\.arw\.dis \{ fill:#3ecf63 \}/.test(html)
			&& Number(bat.match(/id="batka-#uid#" x="(\d+)"/)[1]) < 30 && Number(bat.match(/id="bat-#uid#" x="(\d+)"/)[1]) > 80)
		// case Solaire : le soleil est jaune comme le cadre de la case
		const pv = (html.match(/<g class="node pv"[\s\S]*?<\/g>/) || [''])[0]
		check(version + ' W22g solaire : le soleil ☀ est dans une marque jaune', /<tspan class="sun">☀<\/tspan> solaire/.test(pv) && /\.sun \{ fill:#f5a623[; }]/.test(html))
		// le bas de la case porte l'encadré « Si piloté » (sous la jauge et sa légende)
		check(version + ' W22f batterie : l\'encadré est placé sous la jauge (y = 75)', /<foreignObject id="batfo-#uid#" x="5" y="75"/.test(html))
	}
	check(version + ' W22b limites : trois valeurs Solaire / Charge / Décharge', w['lim-u1'].textContent === '7600 W' && w['lim2-u1'].textContent === '999 W' && w['lim3-u1'].textContent === '4000 W')
	w = run(code, Object.assign({}, base, { plan_val: planOk, day_energy_val: JSON.stringify({ pv: null, imp: 5.917, house: null, bin: 0, bout: null }) }), [])
	check(version + ' W22c compteur non renseigné : rien d\'affiché pour lui (pas de faux 0)', w['pvk-u1'].textContent === '' && w['housek-u1'].textContent === '' && w['batk2-u1'].textContent === '' && w['gridk-u1'].textContent === '5,92 kWh' && w['batk-u1'].textContent === '0,00 kWh'
		&& w['batka-u1'].style.display !== 'none' && w['batkb-u1'].style.display === 'none')
	w = run(code, Object.assign({}, base, { plan_val: planOk, day_energy_val: '' }), [])
	check(version + ' W22d énergie du jour absente : rien d\'affiché, pas d\'erreur', w['batk-u1'].textContent === '' && w['batka-u1'].style.display === 'none' && w['batkb-u1'].style.display === 'none')
	// flèches de comparaison avec le total d'hier, à droite des kWh du jour (solaire, achat EDF, maison)
	const cmpDen = (c) => JSON.stringify({ pv: 4.8, imp: 5.9, house: 9.9, bin: 1, bout: 1, cmp: c })
	const RED = '#e5484d', GRN = '#3ecf63', BLU = '#4a90d9'
	w = run(code, Object.assign({}, base, { plan_val: planOk, day_energy_val: cmpDen({ pv: { dir: 1, d: 1.54 }, imp: { dir: -1, d: -2 }, house: { dir: 0, d: 0.2 } }) }), [])
	check(version + ' WF1 solaire plus haut qu\'hier : flèche VERTE montante, écart en infobulle', w['pva-u1'].style.display !== 'none' && w['pva-u1'].attrs.fill === GRN && /rotate\(-45\)/.test(w['pva-u1'].attrs.transform) && w['pvat-u1'].textContent.includes('+1,5 kWh') && w['pvat-u1'].textContent.includes('hier'))
	check(version + ' WF2 achat EDF plus bas qu\'hier : flèche VERTE descendante', w['gra-u1'].attrs.fill === GRN && /rotate\(45\)/.test(w['gra-u1'].attrs.transform) && w['grat-u1'].textContent.includes('-2 kWh'))
	check(version + ' WF3 maison égale à 1 kWh près : flèche bleue horizontale', w['hsa-u1'].attrs.fill === BLU && /rotate\(0\)/.test(w['hsa-u1'].attrs.transform))
	w = run(code, Object.assign({}, base, { plan_val: planOk, day_energy_val: cmpDen({ pv: { dir: -1, d: -3 }, imp: { dir: 1, d: 2 }, house: { dir: 1, d: 4 } }) }), [])
	check(version + ' WF3b solaire plus bas : rouge descendante ; achat EDF et maison plus hauts : rouges montantes', w['pva-u1'].attrs.fill === RED && /rotate\(45\)/.test(w['pva-u1'].attrs.transform) && w['gra-u1'].attrs.fill === RED && /rotate\(-45\)/.test(w['gra-u1'].attrs.transform) && w['hsa-u1'].attrs.fill === RED)
	w = run(code, Object.assign({}, base, { plan_val: planOk, day_energy_val: cmpDen({ pv: { dir: 1, d: 3 } }) }), [])
	check(version + ' WF4 sans comparaison pour une valeur : flèche cachée', w['pva-u1'].style.display !== 'none' && w['gra-u1'].style.display === 'none' && w['hsa-u1'].style.display === 'none')
	w = run(code, Object.assign({}, base, { plan_val: planOk, day_energy_val: JSON.stringify({ pv: 4.8 }) }), [])
	check(version + ' WF5 pas de comparaison du tout : trois flèches cachées, pas d\'erreur', w['pva-u1'].style.display === 'none' && w['gra-u1'].style.display === 'none' && w['hsa-u1'].style.display === 'none')
	{
		const html = fs.readFileSync(path.join(__dirname, '..', 'core', 'template', version, 'energyManager.html'), 'utf8')
		const pos = (k) => { const m = html.match(new RegExp('id="' + k + '-#uid#"[^>]*transform="translate\\((\\d+),(\\d+)\\)')); return m ? [Number(m[1]), Number(m[2])] : [0, 0] }
		check(version + ' WF6 chaque flèche est à droite des kWh (sous la valeur en W), à l\'intérieur de sa case', ['pva', 'gra', 'hsa'].every((k) => pos(k)[0] > 85 && pos(k)[0] < 100 && pos(k)[1] > 44 && pos(k)[1] < 56))
		check(version + ' WF6b les valeurs en W restent centrées (x = 58), les kWh sont gardés sous elles', /id="pv-#uid#" x="58" y="39"/.test(html) && /id="pvk-#uid#" x="58" y="53"/.test(html))
	}
	// case Solaire : se remplit de jaune pâle selon la puissance actuelle, le maximum étant la limite solaire maximale
	const lm = JSON.stringify({ hoy: 7600, charge: 3680, inv: 4000 })
	w = run(code, Object.assign({}, base, { pv_val: '3800', limits_max_val: lm }), [])
	check(version + ' WP1 solaire à la moitié du maximum : la case est remplie à moitié (55 sur 110)', Math.abs(Number(w['pvfill-u1'].attrs.width) - 55) < 0.2)
	w = run(code, Object.assign({}, base, { pv_val: '9000', limits_max_val: lm }), [])
	check(version + ' WP2 au-delà du maximum : case pleine, jamais plus', Number(w['pvfill-u1'].attrs.width) === 110)
	w = run(code, Object.assign({}, base, { pv_val: '3800' }), [])
	check(version + ' WP3 maximum inconnu : pas de remplissage', Number(w['pvfill-u1'].attrs.width) === 0)
	w = run(code, Object.assign({}, base, { pv_val: '-50', limits_max_val: lm }), [])
	check(version + ' WP4 puissance négative ou nulle : vide', Number(w['pvfill-u1'].attrs.width) === 0)
	{
		const html = fs.readFileSync(path.join(__dirname, '..', 'core', 'template', version, 'energyManager.html'), 'utf8')
		check(version + ' WP5 jaune pâle, découpé aux coins arrondis de la case comme la batterie', /id="pvfill-#uid#"[^>]*clip-path="url\(#pvclip-#uid#\)"/.test(html) && /\.pvt \{ fill:#f5a623; opacity:\.\d+ \}/.test(html))
	}
	// valeurs de puissance en direct : le widget s'abonne aussi aux commandes sources (sans attendre le cycle de 10 s)
	w = run(code, Object.assign({}, base, { pv_val: '1000', grid_val: '200', house_val: '1500', batt_val: '300', soc_val: '50', pv_src_id: '71', grid_src_id: '72', batt_src_id: '73', soc_src_id: '74', house_src_id: '75' }), [])
	w.__update['71']({ value: '2400' })
	w.__update['72']({ value: '-350' })
	w.__update['73']({ value: '-800' })
	w.__update['74']({ value: '62' })
	w.__update['75']({ value: '1900' })
	check(version + ' WD1 source solaire/réseau/batterie/SOC/maison changée : affichée tout de suite', w['pv-u1'].textContent.includes('2400') && w['house-u1'].textContent.includes('1900') && w['grid-u1'].textContent.includes('350') && w['bat-u1'].textContent.includes('62') && w['bat-u1'].textContent.includes('800'))
	w.__update['71']({ value: '' })
	w.__update['71']({ value: 'abc' })
	w.__update['71']({ display_value: 'N/A' })
	w.__update['72']({ value: null })
	check(version + ' WD2 valeur source vide ou illisible : ignorée, la dernière valeur reste', w['pv-u1'].textContent.includes('2400') && w['grid-u1'].textContent.includes('350'))
	w.__update['71']({ value: '2400.0', display_value: '2,4 kW' })
	check(version + ' WD3 valeur numérique avec valeur d\'affichage : la valeur est prise (pas le texte)', w['pv-u1'].textContent.includes('2400'))
	w = run(code, Object.assign({}, base, { pv_val: '1000', pv_id: '41', pv_src_id: '71' }), [])
	w.__update['71']({ value: '3000' })
	w.__update['41']({ value: '1000' })
	check(version + ' WD4 le cycle (commande du plugin) reste pris en compte aussi', w['pv-u1'].textContent.includes('1000'))
	w = run(code, Object.assign({}, base, { pv_val: '1000' }), [])
	check(version + ' WD5 source non résolue (id 0) : aucun abonnement, rien ne casse', Object.keys(w.__update).length === 0 && w['pv-u1'].textContent.includes('1000'))

	// flux : l'épaisseur du trait suit la puissance, avec une variation double (2,2 à 15,8)
	w = run(code, Object.assign({}, base, { pv_val: '5000', grid_val: '0' }), [])
	check(version + ' WG1 flux à pleine puissance : trait de 15,8 (variation doublée)', Math.abs(Number(w['fpv-u1'].style.strokeWidth) - 15.8) < 0.01)
	w = run(code, Object.assign({}, base, { pv_val: '2500', grid_val: '0' }), [])
	check(version + ' WG2 mi-puissance : 9', Math.abs(Number(w['fpv-u1'].style.strokeWidth) - 9) < 0.01)
	w = run(code, Object.assign({}, base, { pv_val: '0', grid_val: '0' }), [])
	check(version + ' WG3 flux à l\'arrêt : trait de base 2,2', Math.abs(Number(w['fpv-u1'].style.strokeWidth) - 2.2) < 0.01)
	// case batterie : un texte long (100 % et 4 chiffres de puissance) est réduit pour ne pas toucher les valeurs de gauche
	w = run(code, Object.assign({}, base, { soc_val: '100', batt_val: '-1850' }), [])
	const longTxt = w['bat-u1'].textContent, longSize = w['bat-u1'].style.fontSize
	w = run(code, Object.assign({}, base, { soc_val: '62', batt_val: '850' }), [])
	check(version + ' W22h batterie : texte long réduit (' + longTxt + '), texte court à sa taille normale (' + w['bat-u1'].textContent + ')', longSize === '12px' && (w['bat-u1'].style.fontSize || '') === '')

	// ---- refonte du schéma : libellés, fils, jauge de la batterie, barres des limites, curseur de charge vertical
	w = run(code, Object.assign({}, base, { grid_val: '-250', inj_val: '' }), [])
	check(version + ' D1 réseau : « injection EDF » quand on renvoie, « soutirage EDF » sinon', w['gridl-u1'].textContent === '⚡ injection EDF'
		&& run(code, Object.assign({}, base, { grid_val: '435' }), [])['gridl-u1'].textContent === '⚡ soutirage EDF')
	w = run(code, Object.assign({}, base, { pv_val: '4200', grid_val: '300', house_val: '0' }), [])
	const sw = (id) => Number(w[id + '-u1'].style.strokeWidth)
	check(version + ' D2 fils : l\'épaisseur suit la puissance (4200 W plus épais que 300 W, 0 W le plus fin), fond du fil plus large de 2', sw('fpv') > sw('fgrid') && sw('fgrid') > sw('fhouse') && Math.abs(sw('wpv') - (sw('fpv') + 2)) < 1e-9 && sw('fhouse') < 2.5)
	check(version + ' D2b fils : le tiret s\'allonge avec le flux, la période reste 16', w['fpv-u1'].style.strokeDasharray.split(' ').reduce((a, b) => a + Number(b), 0) === 16 && Number(w['fpv-u1'].style.strokeDasharray.split(' ')[0]) > Number(w['fgrid-u1'].style.strokeDasharray.split(' ')[0]))
	w = run(code, Object.assign({}, base, { pv_val: '99999' }), [])
	check(version + ' D2c fils : épaisseur plafonnée à 15,8 (variation doublée)', Math.abs(sw('fpv') - 15.8) < 1e-9)
	const planEve = JSON.stringify({ v: 1, reserve: 30, days: [{ evening_soc: 39 }, {}], soc_now: 39, real: {}, line1: '', line2: '' })
	w = run(code, Object.assign({}, base, { soc_val: '39', reserve_info_val: '30', batt_target_info_val: '95', plan_val: planEve }), [])
	const tr = (id) => w[id + '-u1'].attrs.transform
	check(version + ' D3 jauge batterie : remplissage de la case et de la barre selon le SOC', w['batfill-u1'].attrs.width === 78 && Math.abs(w['batbar-u1'].attrs.width - 39 * 1.12) < 1e-9 && w['batbar-u1'].getAttribute('class') === 'bar')
	check(version + ' D3b jauge batterie : repères réserve, cible et soir à leur place (12 + % × 1,12)', tr('batrsv') === 'translate(' + (12 + 30 * 1.12) + ',0)' && tr('batcib') === 'translate(' + (12 + 95 * 1.12) + ',0)' && tr('batsoir') === 'translate(' + (12 + 39 * 1.12) + ',0)'
		&& w['batrsv-u1'].style.display === '' && w['batsoir-u1'].style.display === '')
	check(version + ' D3c jauge batterie : légende réserve / cible / soir', w['batlr-u1'].textContent === 'réserve 30 %' && w['batlc-u1'].textContent === 'cible 95 %' && w['batls-u1'].textContent === '○ soir 39 %')
	w = run(code, Object.assign({}, base, { soc_val: '20', reserve_info_val: '30', batt_target_info_val: '100' }), [])
	check(version + ' D3d jauge batterie : barre ambre sous la réserve de nuit', w['batbar-u1'].getAttribute('class') === 'bar low')
	w = run(code, Object.assign({}, base, { soc_val: '55', reserve_info_val: '', batt_target_info_val: '', plan_val: '' }), [])
	check(version + ' D3e jauge batterie : repère inconnu = masqué et sans légende (pas de faux 0 %)', w['batrsv-u1'].style.display === 'none' && w['batcib-u1'].style.display === 'none' && w['batsoir-u1'].style.display === 'none'
		&& w['batlr-u1'].textContent === '' && w['batlc-u1'].textContent === '' && w['batls-u1'].textContent === '' && w['batfill-u1'].attrs.width === 110)
	w = run(code, Object.assign({}, base, { soc_val: '140' }), [])
	check(version + ' D3f jauge batterie : SOC hors limites borné à 100 %', w['batfill-u1'].attrs.width === 200 && Math.abs(w['batbar-u1'].attrs.width - 112) < 1e-9)
	const lmx = JSON.stringify({ hoy: 7600, charge: 3680, inv: 4000 })
	w = run(code, Object.assign({}, base, { limits_max_val: lmx, hoy_limit_val: '3800', charge_limit_val: '3680', inv_limit_val: '0' }), [])
	check(version + ' D4 barres des limites : valeur sur maximum (largeur en %)', w['limb-u1'].style.width === '50%' && w['limb2-u1'].style.width === '100%' && w['limb3-u1'].style.width === '0%'
		&& w['limm-u1'].textContent === 'max 7600 W' && w['limm2-u1'].textContent === 'max 3680 W' && w['limm3-u1'].textContent === 'max 4000 W')
	w = run(code, Object.assign({}, base, { limits_max_val: lmx, hoy_limit_val: '9000' }), [])
	check(version + ' D4b barres des limites : au-delà du maximum, barre pleine (jamais plus large)', w['limb-u1'].style.width === '100%')
	w = run(code, Object.assign({}, base, { limits_max_val: '', hoy_limit_val: '3800' }), [])
	check(version + ' D4c barres des limites : maximum inconnu, barre vide et pas de « max 0 W »', w['limb-u1'].style.width === '0%' && w['limm-u1'].textContent === '' && w['lim-u1'].textContent === '3800 W')
	w = run(code, Object.assign({}, base, { limits_max_val: '{"hoy":0,"charge":"x"}' }), [])
	check(version + ' D4d barres des limites : maximum nul ou illisible, barre vide', w['limb-u1'].style.width === '0%' && w['limb2-u1'].style.width === '0%' && w['limm2-u1'].textContent === '')
	// v0.20 : curseurs des limites et voyants (vert = plugin, rouge = plafond manuel)
	const capv = JSON.stringify({ hoy: null, charge: null, inv: 1500 })
	w = run(code, Object.assign({}, base, { limits_max_val: lmx, limits_cap_val: capv, inv_limit_val: '1500', inv_limit_id: '41', limit_set_id: '90' }), [])
	check(version + ' L-1 voyants : vert piloté par le plugin, rouge plafond manuel', / g/.test(' ' + w['limk-u1'].className) && / r/.test(' ' + w['limk3-u1'].className) && !/ r/.test(' ' + w['limk-u1'].className)
		&& w['lin3-u1'].attrs.max === 4000 && String(w['lin3-u1'].value) === '1500')
	w['lin3-u1'].value = '800'
	w['lin3-u1'].oninput()
	w.__update['41']({ display_value: '1500', value: '1500' })
	check(version + ' L-2 glissement : la valeur suit la souris, mise à jour reçue ignorée, rien n\'envoyé', w['lim3-u1'].textContent === '800 W' && w['limb3-u1'].style.width === '20%' && w.__calls.length === 0)
	w['lin3-u1'].onchange()
	const sent = w.__calls.filter((c) => String(c.id) === '90')
	check(version + ' L-3 relâchement : plafond envoyé une seule fois, voyant rouge', sent.length === 1 && sent[0].value.message === 'inv;800' && / r/.test(' ' + w['limk3-u1'].className))
	w['limk-u1'].onclick()
	check(version + ' L-4 clic sur un voyant vert : rien n\'envoyé', w.__calls.filter((c) => String(c.id) === '90').length === 1)
	w['limk3-u1'].onclick()
	const back = w.__calls.filter((c) => String(c.id) === '90')
	check(version + ' L-5 clic sur le voyant rouge : rendu au plugin, voyant vert', back.length === 2 && back[1].value.message === 'inv;auto' && / g/.test(' ' + w['limk3-u1'].className))
	w['lin2-u1'].value = '0'; w['lin2-u1'].oninput(); w['lin2-u1'].onchange()
	check(version + ' L-6 0 W est une valeur normale (charge bloquée)', w.__calls.filter((c) => String(c.id) === '90').pop().value.message === 'charge;0' && w['lim2-u1'].textContent === '0 W')
	const htm0 = fs.readFileSync(path.join(__dirname, '..', 'core', 'template', version, 'energyManager.html'), 'utf8')
	check(version + ' L-8 cadre fixé : hauteur des cases réservée, le schéma ne change pas de taille quand le pilotage passe au vert', /\.sch\.fit ~ \.cons \.tile \{[^}]*min-height:\s*\d+px/.test(htm0))
	const htm = fs.readFileSync(path.join(__dirname, '..', 'core', 'template', version, 'energyManager.html'), 'utf8')
	check(version + ' L-7 « Nouveau plan » à côté de l\'onglet Plan, limites hors du schéma', htm.indexOf('id="dtab-p-#uid#"') < htm.indexOf('id="dplan-#uid#"') && htm.indexOf('id="dplan-#uid#"') < htm.indexOf('class="dlgt"') + 600
		&& htm.indexOf('class="node lim"') === -1 && htm.indexOf('id="limp-#uid#"') !== -1)
	w = run(code, Object.assign({}, base, { charge_level_val: 'low', charge_level_eff_val: 'medium' }), [])
	check(version + ' D5 curseur vertical : rempli jusqu\'au cran appliqué, repère sur le choix', /sel/.test(cls(w['chg-low-u1'])) && /fill/.test(cls(w['chg-low-u1'])) && !/eff/.test(cls(w['chg-low-u1']))
		&& /fill/.test(cls(w['chg-medium-u1'])) && /eff/.test(cls(w['chg-medium-u1'])) && !/sel/.test(cls(w['chg-medium-u1'])) && !/fill|eff|sel/.test(cls(w['chg-high-u1'])))
	{
		const hh = fs.readFileSync(path.join(__dirname, '..', 'core', 'template', version, 'energyManager.html'), 'utf8')
		const pos = (id) => Number((hh.match(new RegExp('id="chg-' + id + '-#uid#"><rect x="164" y="([\\d.]+)"')) || [0, -1])[1])
		check(version + ' D5b curseur vertical : fond en haut, moy. au milieu, faible en bas, d un seul tenant', pos('high') < pos('medium') && pos('medium') < pos('low') && pos('medium') - pos('high') === 17 && pos('low') - pos('medium') === 17)
		check(version + ' D5c curseur vertical : une zone de saisie couvre les trois crans, sans ancien clic par cran', /<rect class="chgsl" id="chgsl-#uid#" x="164" y="5" width="30" height="51"/.test(hh) && /\.chgsl \{[^}]*touch-action:none/.test(hh)
			&& ['low', 'medium', 'high'].every((k) => hh.indexOf("act('chg-" + k + "'") === -1))
	}
	// ---- curseur de charge : un clic sur une zone ou un glissement ; l'ordre ne part qu'au relâchement
	{
		const mk = (over) => run(code, Object.assign({}, base, { charge_high_id: '11', charge_medium_id: '12', charge_low_id: '13', charge_level_id: '21', charge_level_val: 'high', charge_level_eff_val: 'high' }, over || {}), [],
			{ 'chgsl-u1': { getBoundingClientRect: () => ({ top: 100, height: 60 }), setPointerCapture () {}, style: {} } })
		const sel = (c) => ['high', 'medium', 'low'].filter((k) => / sel/.test(cls(c['chg-' + k + '-u1'])))
		let c = mk(), hit = c['chgsl-u1']
		hit.onpointerdown({ clientY: 150, pointerId: 1 }); hit.onpointerup({ clientY: 150 })
		check(version + ' C1 clic sur la zone du bas : un ordre « faible » (commande 13)', c.__calls.length === 1 && c.__calls[0].id === '13' && sel(c).join() === 'low')
		c = mk(); hit = c['chgsl-u1']
		hit.onpointerdown({ clientY: 110, pointerId: 1 }); hit.onpointermove({ clientY: 130 })
		check(version + ' C2 glissement : le repère suit le doigt, rien n\'est encore envoyé', sel(c).join() === 'medium' && c.__calls.length === 0)
		hit.onpointermove({ clientY: 155 }); hit.onpointerup({ clientY: 155 })
		check(version + ' C3 relâché en bas : un seul ordre « faible », même après plusieurs crans traversés', c.__calls.length === 1 && c.__calls[0].id === '13' && sel(c).join() === 'low')
		c = mk(); hit = c['chgsl-u1']
		hit.onpointerdown({ clientY: 150, pointerId: 1 }); hit.onpointercancel()
		check(version + ' C4 glissement annulé : le choix d\'avant revient, aucun ordre', sel(c).join() === 'high' && c.__calls.length === 0)
		c = mk(); hit = c['chgsl-u1']
		hit.onpointerdown({ clientY: -40, pointerId: 1 }); hit.onpointermove({ clientY: 999 }); const lowSel = sel(c).join(); hit.onpointerup({ clientY: 999 })
		check(version + ' C5 doigt hors du curseur : borné au cran du haut ou du bas', lowSel === 'low' && c.__calls.length === 1 && c.__calls[0].id === '13')
		c = mk(); hit = c['chgsl-u1']
		hit.onpointerdown({ clientY: 150, pointerId: 1 }); c.__update['21']({ value: 'high' })
		check(version + ' C6 valeur du plugin reçue pendant le glissement : ignorée, le curseur ne saute pas', sel(c).join() === 'low')
		hit.onpointerup({ clientY: 150 })
		c.__update['21']({ value: 'low' })
		check(version + ' C7 après le relâchement, les valeurs du plugin sont de nouveau suivies', sel(c).join() === 'low' && c.__calls.length === 1)
		c = mk(); hit = c['chgsl-u1']
		hit.onpointerdown({ button: 2, clientY: 150, pointerId: 1 }); hit.onpointerup({ clientY: 150 })
		check(version + ' C8 clic droit : sans effet', c.__calls.length === 0 && sel(c).join() === 'high')
		c = mk(); hit = c['chgsl-u1']
		hit.onpointerup({ clientY: 150 })
		check(version + ' C9 relâchement sans appui préalable : sans effet', c.__calls.length === 0)
	}
	// W23 mode vacances : bouton surligné et période affichée ; rien de tel sans période
	w = run(code, Object.assign({}, base, { plan_val: planOk, vacation_val: JSON.stringify({ set: 1, active: 1, label: 'du 20/12 07:00 au 01/01', from: '2026-12-20T07:00', to: '2027-01-01T15:00' }) }), [])
	check(version + ' W23 vacances en cours : bouton actif et période affichée', /\bactive\b/.test(w['bvac-u1'].className) && w['vaclab-u1'].textContent === 'du 20/12 07:00 au 01/01')
	w = run(code, Object.assign({}, base, { plan_val: planOk, vacation_val: JSON.stringify({ set: 1, active: 0, label: 'du 20/12 07:00 au 01/01', from: '2026-12-20T07:00', to: '2027-01-01T15:00' }) }), [])
	check(version + ' W23b vacances programmées, pas encore commencées : période affichée, bouton non actif', !/\bactive\b/.test(w['bvac-u1'].className) && w['vaclab-u1'].textContent === 'du 20/12 07:00 au 01/01')
	w = run(code, Object.assign({}, base, { plan_val: planOk, vacation_val: '' }), [])
	check(version + ' W23c pas de vacances : rien d\'affiché, bouton non actif', !/\bactive\b/.test(w['bvac-u1'].className) && w['vaclab-u1'].textContent === '')
	w['bvac-u1'].onclick()
	check(version + ' W23d le bouton ouvre le choix des dates', w['vacp-u1'].style.display !== 'none')
	const root = { style: { height: '800px' }, clientHeight: 800, getBoundingClientRect: () => ({ top: 100 }) }
	const pre = () => ({ 'emw-u1': { id: 'emw-u1', style: {}, attrs: {}, offsetHeight: 900, parentNode: root, getBoundingClientRect: () => ({ top: 130 }), setAttribute () {}, getAttribute () { return null } },
		'sch-u1': { id: 'sch-u1', style: {}, attrs: {}, className: 'sch', offsetHeight: 600, setAttribute () {}, getAttribute () { return null } } })
	w = run(code, Object.assign({}, base, { plan_val: planOk }), [], pre())
	check(version + ' W15 cadre fixé : schéma à la hauteur libre', w['sch-u1'].style.height === '466px' && /\bfit\b/.test(w['sch-u1'].className))
	root.style.height = ''
	w = run(code, Object.assign({}, base, { plan_val: planOk }), [], pre())
	check(version + ' W15b cadre libre : hauteur naturelle', w['sch-u1'].style.height === '' && !/\bfit\b/.test(w['sch-u1'].className))
	w = run(code, Object.assign({}, base, { plan_val: planOk, dialog_val: dlg([{ id: 9, t: t0 - 60, k: 'conseil', x: 'Demain, grand soleil', r: 0 }]) }), [])
	check(version + ' W17 message « conseil »', w['dlist-u1'].innerHTML.indexOf('CONSEIL') !== -1)
	let crash = false
	try { w = run(code, Object.assign({}, base, { plan_val: planOk, dialog_val: '{cassé' }), []) } catch (e) { crash = true }
	check(version + ' W16 dialogue illisible : pas d\'erreur, pastille masquée, liste vide', !crash && w['msgn-u1'].style.display === 'none' && w['dlist-u1'].innerHTML.indexOf('class="dm') === -1)
}
check('dashboard et mobile identiques', scriptOf('dashboard').replace(/\s+/g, ' ') === scriptOf('mobile').replace(/\s+/g, ' '))

// case clim : mode et consigne, puissance du groupe une seule fois, commutateur de mi-saison
const climA = { eq: 7, name: 'Chambre 1', type: 'clim', piloted: 1, power: 850, status: 'Régulation', preview: '', clim: { mode: 'Chaud', setpoint: 21.5, room: 19.3, group: 'global', first: true, mid: 'heat', mid_heat_id: 91, mid_cool_id: 92 } }
const climB = Object.assign({}, climA, { eq: 8, name: 'Chambre 2', power: 0, clim: Object.assign({}, climA.clim, { first: false }) })
for (const v of ['dashboard', 'mobile']) {
	const els = run(scriptOf(v), { season_val: 'off' }, [climA, climB])
	const html = els['cons-u1'].innerHTML
	check(v + ' : mode et consigne', html.includes('Chaud 21,5 °C · pièce 19,3 °C'))
	check(v + ' : puissance du groupe une seule fois', html.includes('unité ext. 850 W') && html.includes('puissance commune'))
	check(v + ' : commutateur en mi-saison', html.includes('data-mid="cool"'))
	// groupe éteint (puissance du groupe sous 10 W) : aucune puissance affichée sur les clims
	const off = run(scriptOf(v), { season_val: 'off' }, [Object.assign({}, climA, { power: 5 }), Object.assign({}, climB, { power: 0 })])['cons-u1'].innerHTML
	check(v + ' : groupe sous 10 W : rien d\'affiché (ni « 5 W », ni « unité ext. », ni « puissance commune »)', !/\b5 W/.test(off) && !off.includes('unité ext.') && !off.includes('puissance commune') && off.includes('Chambre 1'))
	const on10 = run(scriptOf(v), { season_val: 'off' }, [Object.assign({}, climA, { power: 10 }), Object.assign({}, climB, { power: 0 })])['cons-u1'].innerHTML
	check(v + ' : groupe à 10 W : affiché', on10.includes('unité ext. 10 W'))
	// capteur de puissance externe : la mesure est répartie, chaque clim affiche sa part (plus de « puissance commune »)
	const ext = (c) => Object.assign({}, c, { clim: Object.assign({}, c.clim, { ext: true }) })
	const hx = run(scriptOf(v), { season_val: 'off' }, [ext(Object.assign({}, climA, { power: 450 })), ext(Object.assign({}, climB, { power: 450 }))])['cons-u1'].innerHTML
	check(v + ' : puissance répartie, 450 W sur chaque clim', (hx.match(/450 W/g) || []).length === 2 && !hx.includes('puissance commune') && !hx.includes('unité ext.'))

	const els2 = run(scriptOf(v), { season_val: 'heat' }, [climA])
	check(v + ' : pas de commutateur hors mi-saison', !els2['cons-u1'].innerHTML.includes('data-mid='))
	const climC = Object.assign({}, climA, { clim: Object.assign({}, climA.clim, { mode: 'Arrêt', setpoint: 18, room: null }) })
	const html3 = run(scriptOf(v), { season_val: 'heat' }, [climC])['cons-u1'].innerHTML
	check(v + ' : pièce inconnue affichée « ? »', html3.includes('Arrêt 18,0 °C · pièce ?') && !html3.includes('pièce 0,0'))
}
// case ballon : température de l'eau (et minimum du jour), mise à jour en direct par la sonde
const ecsT = { eq: 9, name: 'Ballon', type: 'ecs', piloted: 1, power: 0, status: 'OFF', preview: '', ecs: { water: 44.2, water_id: 77, min: 50 } }
for (const v of ['dashboard', 'mobile']) {
	const h = run(scriptOf(v), {}, [ecsT])['cons-u1'].innerHTML
	check(v + ' : ballon, eau affichée sans « mini »', h.includes('eau 44,2 °C') && !h.includes('mini'))
	const h2 = run(scriptOf(v), {}, [Object.assign({}, ecsT, { ecs: { water: null, water_id: 0, min: 50 } })])['cons-u1'].innerHTML
	check(v + ' : ballon, sonde inconnue : « eau ? », pas de faux 0,0 °C', h2.includes('eau ?') && !h2.includes('0,0 °C') && !h2.includes('mini'))
	const h3 = run(scriptOf(v), {}, [tile({})])['cons-u1'].innerHTML
	check(v + ' : radiateur : pas de ligne « eau »', !h3.includes('eau '))
	check(v + ' : sonde du ballon suivie en direct', /c\.ecs\.water_id/.test(scriptOf(v)))
}
// barre du ballon : consommation par source en direct, trait rouge du plafond batterie en manuel, voyant vert (plugin) / rouge (manuel)
const LV = '{"c":2200,"s":900,"b":800,"e":500}'
const ecsC = (cap, live) => Object.assign({}, ecsT, { ecs: Object.assign({}, ecsT.ecs, { cap, cap_id: 88, cap_set_id: 89, live: live === undefined ? LV : live, live_id: 87 }) })
const LED = (k) => ({ target: { getAttribute: (a) => (a === 'data-ecled' ? '0' : null) } })
for (const v of ['dashboard', 'mobile']) {
	const hc = run(scriptOf(v), {}, [ecsC(null)])['cons-u1'].innerHTML
	check(v + ' WE1 auto : barre vert/jaune/bleu aux bonnes largeurs, voyant vert, ni trait ni curseur', /class="eb" style="width:36\.36%">800 W/.test(hc) && /class="es" style="width:40\.91%">900 W/.test(hc) && /class="ee" style="width:22\.73%">500 W/.test(hc) && /class="led g" data-ecled="0"/.test(hc) && !hc.includes('ecur') && !hc.includes('ecin'))
	const hm = run(scriptOf(v), {}, [ecsC(1000)])['cons-u1'].innerHTML
	check(v + ' WE2 manuel 1000 W : voyant rouge, trait à 45,45 %, valeur, curseur 0-2200 par 100', /class="led r" data-ecled/.test(hm) && /class="ecur" style="left:45\.45%"><b>1000 W<\/b>/.test(hm) && /<input[^>]*class="ecin"[^>]*data-e="0"[^>]*max="2200"[^>]*step="100"[^>]*value="1000"/.test(hm))
	const h0 = run(scriptOf(v), {}, [ecsC(null, '{"c":0,"s":0,"b":0,"e":0}')])['cons-u1'].innerHTML
	check(v + ' WE2b ballon à l\'arrêt : barre vide, pas de segment', !/class="(eb|es|ee)"/.test(h0))
	const hu = run(scriptOf(v), {}, [ecsC(null, '')])['cons-u1'].innerHTML
	check(v + ' WE2c répartition inconnue : barre vide sans erreur', !/class="(eb|es|ee)"/.test(hu) && /class="led g"/.test(hu))
	const w = run(scriptOf(v), {}, [ecsC(null)])
	w['cons-u1'].onclick(LED())
	check(v + ' WE3 clic sur le voyant vert : passage en manuel à la décharge du moment (800 W), trait et voyant rouge', w.__calls.filter((c) => String(c.id) === '89' && c.value.message === '800').length === 1 && /class="led r" data-ecled/.test(w['cons-u1'].innerHTML) && w['cons-u1'].innerHTML.includes('800 W</b>'))
	w['cons-u1'].onchange({ target: { getAttribute: (k) => (k === 'data-e' ? '0' : null), max: '2200', value: '1200' } })
	check(v + ' WE4 glisser le trait : ordre « 1200 », trait à 1200 W', w.__calls.filter((c) => String(c.id) === '89' && c.value.message === '1200').length === 1 && w['cons-u1'].innerHTML.includes('1200 W</b>'))
	w['cons-u1'].onchange({ target: { getAttribute: (k) => (k === 'data-e' ? '0' : null), max: '2200', value: '2200' } })
	check(v + ' WE4b au-delà de 2000 W : borné à 2000', w.__calls.filter((c) => String(c.id) === '89' && c.value.message === '2000').length === 1)
	w['cons-u1'].onclick(LED())
	check(v + ' WE5 clic sur le voyant rouge : retour « auto », trait disparu, voyant vert', w.__calls.filter((c) => String(c.id) === '89' && c.value.message === 'auto').length === 1 && /class="led g" data-ecled/.test(w['cons-u1'].innerHTML) && !w['cons-u1'].innerHTML.includes('ecur'))
	const w0 = run(scriptOf(v), {}, [ecsC(null, '{"c":2200,"s":2200,"b":0,"e":0}')])
	w0.__calls.length = 0
	w0['cons-u1'].onclick(LED())
	check(v + ' WE5b décharge nulle : départ à 1000 W', w0.__calls.filter((c) => String(c.id) === '89' && c.value.message === '1000').length === 1)
	w.__update['88']({ value: '500' })
	check(v + ' WE6 plafond mis à jour en direct (500 W puis vide = auto)', w['cons-u1'].innerHTML.includes('500 W</b>'))
	w.__update['88']({ value: '' })
	check(v + ' WE6b valeur vide : retour à auto', /class="led g" data-ecled/.test(w['cons-u1'].innerHTML))
	w.__update['87']({ value: '{"c":2000,"s":0,"b":0,"e":2000}' })
	check(v + ' WE7 répartition mise à jour en direct : tout bleu', /class="ee" style="width:90\.91%">2000 W/.test(w['cons-u1'].innerHTML) && !/class="eb"/.test(w['cons-u1'].innerHTML))
	w.__update['87']({ value: '' })
	w.__update['87']({ value: 'pas du json' })
	check(v + ' WE7b valeur vide ou illisible : la barre précédente reste', /class="ee" style="width:90\.91%">2000 W/.test(w['cons-u1'].innerHTML))
	check(v + ' WE8 commande de répartition suivie en direct', /c\.ecs\.live_id/.test(scriptOf(v)))
}
// bulles du haut (v0.24) : rectangle du ballon (barre de sources + voyant auto/manuel), petites bulles des autres équipements avec la même barre sans commande
const flB = JSON.stringify([{ n: 'Clim', w: 480, s: 'edf', q: 5, x: [0, 0, 480] }, { n: 'Ballon', w: 2200, s: 'soleil', q: 9, x: [900, 800, 500] }])
for (const v of ['dashboard', 'mobile']) {
	const w = run(scriptOf(v), { flows_val: flB }, [ecsC(null)])
	const a = w['act-u1'].innerHTML
	check(v + ' FB1 ballon : un rectangle large, un voyant, la clim garde sa petite bulle sans voyant', (a.match(/class="bub bubw"[^>]*width="132"|width="132"[^>]*class="bub bubw"/g) || []).length === 1 && (a.match(/data-ecled="0"/g) || []).length === 1 && (a.match(/class="bub"/g) || []).length === 1)
	check(v + ' FB2 barre du ballon : vert 800, jaune 900, bleu 500 ; pas de ligne de texte « auto »', /class="bs bsb"/.test(a) && /class="bs bss"/.test(a) && /class="bs bse"/.test(a) && a.includes('800 W') && a.includes('900 W') && !a.includes('auto'))
	check(v + ' FB3 la clim a la barre de ses sources (tout EDF) sans chiffres de segment', (a.match(/class="bs bse"/g) || []).length === 2 && (a.match(/class="bs bsb"/g) || []).length === 1)
	check(v + ' FB4 voyant vert en auto, pas de trait ni de zone de glissement', /class="ledc g"/.test(a) && !/class="ledc r"/.test(a) && !a.includes('bcur') && !a.includes('data-ecdrag'))
	w['act-u1'].onclick({ target: { getAttribute: (k) => (k === 'data-ecled' ? '0' : null) } })
	const m = w['act-u1'].innerHTML
	check(v + ' FB5 clic sur le voyant : passage en manuel à la décharge du moment (800 W), trait rouge et zone de glissement', w.__calls.filter((c) => String(c.id) === '89' && c.value.message === '800').length === 1 && m.includes('bcur') && m.includes('data-ecdrag="0"') && /class="ledc r"/.test(m) && !/class="ledc g"/.test(m))
	// le voyant du schéma est le même que les autres voyants du plugin : liseré sombre, halo, mêmes teintes (vert #3ecf63, rouge #d9534f)
	const htmlV = fs.readFileSync(path.join(__dirname, '..', 'core', 'template', v, 'energyManager.html'), 'utf8')
	check(v + ' FB4b voyant du ballon sur le schéma : même style que les autres voyants (liseré #0b1620, halo, vert #3ecf63 / rouge #d9534f)', /\.ledc \{[^}]*stroke:#0b1620/.test(htmlV) && /\.ledc\.g \{[^}]*fill:#3ecf63[^}]*drop-shadow\(0 0 \d+px #3ecf63\)/.test(htmlV) && /\.ledc\.r \{[^}]*fill:#d9534f[^}]*drop-shadow\(0 0 \d+px #d9534f\)/.test(htmlV) && !/<circle[^>]*data-ecled[^>]*fill="#(3ecf63|e24b4a)"/.test(htmlV))
	const bar = { getBoundingClientRect: () => ({ left: 100, width: 200 }) }
	const dr = (k, x) => ({ clientX: x, pointerId: 1, target: Object.assign({ getAttribute: (a) => (a === 'data-ecdrag' ? '0' : (a === 'data-sc' ? '2200' : null)) }, bar) })
	w['act-u1'].onpointerdown(dr('d', 200))
	w['act-u1'].onpointermove(dr('m', 200))
	w['act-u1'].onpointerup(dr('u', 200))
	check(v + ' FB6 glisser le trait au milieu de la barre : ordre « 1100 » à la relâche', w.__calls.filter((c) => String(c.id) === '89' && c.value.message === '1100').length === 1 && w['act-u1'].innerHTML.includes('1100 W'))
	w['act-u1'].onpointerup(dr('u', 400))
	w['act-u1'].onpointerdown(dr('d', 1000))
	w['act-u1'].onpointerup(dr('u', 1000))
	check(v + ' FB6b au-delà de la barre : borné à 2000 W', w.__calls.filter((c) => String(c.id) === '89' && c.value.message === '2000').length === 1)
	w['act-u1'].onclick({ target: { getAttribute: (k) => (k === 'data-ecled' ? '0' : null) } })
	check(v + ' FB7 clic sur le voyant rouge : retour « auto », trait disparu', w.__calls.filter((c) => String(c.id) === '89' && c.value.message === 'auto').length === 1 && !w['act-u1'].innerHTML.includes('bcur'))
	const w2 = run(scriptOf(v), { flows_val: flB }, [])
	check(v + ' FB8 ballon sans équipement correspondant dans les cases : petite bulle, pas de voyant', !w2['act-u1'].innerHTML.includes('data-ecled') && (w2['act-u1'].innerHTML.match(/class="bub"/g) || []).length === 2)
	const w3 = run(scriptOf(v), { flows_val: JSON.stringify([{ n: 'Clim', w: 480, s: 'edf', q: 5 }]) }, [ecsC(null)])
	check(v + ' FB9 répartition inconnue : bulle avec barre vide, sans erreur', !/class="bs /.test(w3['act-u1'].innerHTML) && (w3['act-u1'].innerHTML.match(/class="bub"/g) || []).length === 1)
	const w4 = run(scriptOf(v), { flows_val: '[]' }, [ecsC(null)])
	check(v + ' FB10 rien de piloté : aucune bulle', w4['act-u1'].innerHTML === '')
}
// voyant du ballon dans un coin de sa case : vert quand la chauffe thermostatique est atteinte aujourd'hui, rouge sinon
const ecsV = (done) => Object.assign({}, ecsT, { ecs: Object.assign({}, ecsT.ecs, { done, done_id: 78 }) })
for (const v of ['dashboard', 'mobile']) {
	const g = run(scriptOf(v), {}, [ecsV(1)])['cons-u1'].innerHTML
	check(v + ' : thermostat atteint aujourd\'hui : voyant vert', g.includes('ecs_ok.png') && !g.includes('ecs_ko.png') && g.includes('hermostat atteint'))
	const r = run(scriptOf(v), {}, [ecsV(0)])['cons-u1'].innerHTML
	check(v + ' : thermostat pas atteint : voyant rouge', r.includes('ecs_ko.png') && !r.includes('ecs_ok.png'))
	const u = run(scriptOf(v), {}, [ecsV(null)])['cons-u1'].innerHTML
	check(v + ' : état inconnu : voyant rouge (pas atteint)', u.includes('ecs_ko.png') && !u.includes('ecs_ok.png'))
	const w = run(scriptOf(v), {}, [ecsV(0)])
	w.__update['78']({ value: '1' })
	check(v + ' : suivi en direct : le voyant passe au vert quand le thermostat est atteint', w['cons-u1'].innerHTML.includes('ecs_ok.png') && !w['cons-u1'].innerHTML.includes('ecs_ko.png'))
	w.__update['78']({ value: '0' })
	check(v + ' : et repasse au rouge (nouveau jour)', w['cons-u1'].innerHTML.includes('ecs_ko.png'))
	check(v + ' : radiateur : pas de voyant', !run(scriptOf(v), {}, [tile({})])['cons-u1'].innerHTML.includes('ecsm'))
	check(v + ' : voyant suivi en direct', /c\.ecs\.done_id/.test(scriptOf(v)))
}
check('icônes du voyant livrées', fs.existsSync(path.join(__dirname, '..', 'core', 'img', 'ecs_ok.png')) && fs.existsSync(path.join(__dirname, '..', 'core', 'img', 'ecs_ko.png')))
check('aperçu : MONTERAIT et BAISSERAIT colorés', /'MONTERAIT'\s*:\s*'on'/.test(scriptOf('dashboard')) && /'BAISSERAIT'\s*:\s*'off'/.test(scriptOf('dashboard')))

console.log(fail === 0 ? '\nwidget OK' : '\n' + fail + ' test(s) en échec.')
process.exit(fail === 0 ? 0 : 1)
