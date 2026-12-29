/*
 * Rentec workspace for the WP-admin Rentec tab. Same screens as AJOps: it builds the resource tabs, columns,
 * badges and create forms from GET /ops/rentec/schema (AJCore_RA_Rentec_Screens) and talks to the same
 * /ajcore/v1/ops/rentec/* routes. Configuration comes from window.AJRA_RENTEC = { base, nonce }.
 */
(function () {
	'use strict';
	var cfg = window.AJRA_RENTEC || {};
	/** A link into AJOps. Without an AJOps address (AJCore › Settings › Integrations) only `plain` is shown. */
	function opsLink(path, inner, attrs, plain) {
		return cfg.ops ? '<a' + (attrs || '') + ' href="' + esc(cfg.ops + path) + '" target="_blank" rel="noopener">' + inner + '</a>' : plain;
	}
	var root = document.getElementById('ajra-rentec-app');
	if (!root || !cfg.base) { return; }

	var state = {
		schema: null, counts: {}, resource: 'work_orders', accounts: [], configured: [], selected: [],
		rows: [], total: 0, loading: false, error: '', statuses: {}, search: '', sortField: '', sortDir: 'asc',
		page: 1, pageSize: 25, expanded: null, sync: null, syncProgress: null, syncError: '', noteOpen: null,
		// Tenants: view owes | all; groups = ticked ones, null until someone picks (Residential); checking = ledgers being read for a late notice.
		view: 'owes', groups: null, activeOnly: true, checking: null, checkError: '', picked: {},
		// cases = where each eviction case stands, sent by AJOps; null until it has. caseFilter = the dashboard number picked. colFilters = text under a column's name.
		cases: null, casesError: '', caseFilter: 'all', colFilters: {},
		// Files: what is picked on its dashboard (all | level | holder | category), the search sent to Rentec's lists, and how many lists were read.
		file: fileHome(), fileQ: '', fileIndex: null, fileAll: false,
		// Leases: the count picked (soon | later | ongoing | all) and suite | residential | all.
		leaseView: 'soon', leaseType: 'all', leaseError: '', leaseWeb: {}, leaseDue: { suite: 90, residential: 60 }
	};

	function esc(v) { return String(v == null ? '' : v).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
	function url(path, params) {
		var u = cfg.base.replace(/\/$/, '') + path;
		var q = [];
		Object.keys(params || {}).forEach(function (k) { if (params[k] !== '' && params[k] != null) { q.push(encodeURIComponent(k) + '=' + encodeURIComponent(params[k])); } });
		return q.length ? u + (u.indexOf('?') > -1 ? '&' : '?') + q.join('&') : u;
	}
	function api(path, opts) {
		opts = opts || {};
		var headers = { 'X-WP-Nonce': cfg.nonce };
		var init = { method: opts.method || 'GET', headers: headers, credentials: 'same-origin' };
		if (opts.json) { headers['Content-Type'] = 'application/json'; init.body = JSON.stringify(opts.json); }
		if (opts.form) { init.body = opts.form; }
		return fetch(opts.url || url(path, opts.params), init).then(function (r) {
			return r.json().catch(function () { return {}; }).then(function (b) {
				if (!r.ok) { throw new Error(b.message || ('HTTP ' + r.status)); }
				return b;
			});
		});
	}
	function resDef(key) { return (state.schema.resources || []).filter(function (r) { return r.key === key; })[0]; }

	// ── formatting (mirrors AJOps formatCell) ──
	function fmt(field, v) {
		if (v == null || v === '') { return '—'; }
		if (typeof v === 'boolean') { return v ? 'Yes' : 'No'; }
		if (field === 'bytes' && !isNaN(Number(v))) { return Number(v) > 1048576 ? (Number(v) / 1048576).toFixed(1) + ' MB' : Math.max(1, Math.round(Number(v) / 1024)) + ' KB'; }
		if (field === 'amount' && !isNaN(Number(v))) { return Number(v).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); }
		if (['balance', '_amount_owed', 'monthly_rent', 'security_dep', 'application_fee', 'cost'].indexOf(field) > -1 && !isNaN(Number(v))) { return Number(v).toLocaleString('en-US', { style: 'currency', currency: 'USD' }); }
		if (field === 'status') {
			var st = (state.schema.work_order_statuses || []).filter(function (s) { return s[0] === v; })[0];
			if (st) { return st[1]; }
		}
		if (['date_received', 'date_resolved', '_last_notice'].indexOf(field) > -1 && /^\d{4}-\d{2}-\d{2}$/.test(String(v))) { return new Date(String(v) + 'T12:00:00').toLocaleDateString(); }
		if (['email_time', 'date_received', 'upload_date'].indexOf(field) > -1) { var d = new Date(String(v).replace(' ', 'T')); if (!isNaN(d)) { return d.toLocaleString(); } }
		if (['lease_begin', 'lease_end', 'move_in', 'move_out'].indexOf(field) > -1) { var d2 = new Date(String(v).replace(' ', 'T')); if (!isNaN(d2)) { return d2.toLocaleDateString(); } }
		var t = typeof v === 'object' ? JSON.stringify(v) : String(v);
		return t.length > 120 ? t.slice(0, 120) + '…' : t;
	}
	function canonicalStatus(v) { return v === 'Unassigned' ? 'OpenU' : (v === 'Assigned' ? 'OpenA' : String(v || '')); }
	function cmp(a, b) {
		var ae = a == null || a === '', be = b == null || b === '';
		if (ae && be) { return 0; } if (ae) { return 1; } if (be) { return -1; }
		var an = Number(a), bn = Number(b);
		return (!isNaN(an) && !isNaN(bn)) ? an - bn : String(a).localeCompare(String(b));
	}

	// ── data ──
	function load(refresh) {
		var def = resDef(state.resource);
		// A slower earlier load must not land on the tab opened after it.
		var turn = load.turn = (load.turn || 0) + 1;
		state.loading = true; state.error = ''; render();
		if (def.key === 'leases') {
			return api('', { url: cfg.leases + (cfg.leases.indexOf('?') > -1 ? '&' : '?') + 'residential=1' }).then(function (b) {
				if (turn !== load.turn) { return; }
				state.rows = b.leases || []; state.leaseError = b.residential_error || ''; state.leaseWeb = b.rentec_web || {}; state.leaseDue = b.due_days || state.leaseDue;
				state.loading = false; render();
			}).catch(function (e) { if (turn === load.turn) { state.loading = false; state.error = e.message; render(); } });
		}
		var accts = state.selected.length ? state.selected : ['1'];
		return Promise.all(accts.map(function (acct) {
			var params = { account: acct, resource: def.fetch };
			if (state.resource === 'work_orders') { params.statuses = Object.keys(state.statuses).filter(function (k) { return state.statuses[k]; }).join(','); }
			if (refresh) { params.refresh = '1'; }
			if (def.key === 'files') { params.q = state.fileQ; }
			return api('', { params: params });
		})).then(function (results) {
			if (turn !== load.turn) { return; }
			state.accounts = results[0].accounts || [];
			state.configured = state.accounts.filter(function (a) { return a.configured; }).map(function (a) { return a.id; });
			// Opened on Leases, which has no accounts: the first other tab finds them here.
			if (!state.selected.length) {
				state.selected = state.configured.length ? state.configured : ['1'];
				if (state.configured.length > 1) { return load(refresh); }
			}
			state.rows = []; state.total = 0; state.fileIndex = null;
			results.forEach(function (res) {
				if (res.file_index) { state.fileIndex = state.fileIndex || { done: 0, total: 0 }; state.fileIndex.done += res.file_index.done; state.fileIndex.total += res.file_index.total; }
				state.total += res.total || 0;
				(res.rows || []).forEach(function (row) {
					row._rentec_account = res.account;
					var a = state.accounts.filter(function (x) { return x.id === res.account; })[0];
					row._rentec_account_label = a ? a.label : ('Rentec Account ' + res.account);
					state.rows.push(row);
				});
			});
			state.page = 1; state.expanded = null; state.loading = false; render();
		}).catch(function (e) { if (turn === load.turn) { state.loading = false; state.error = e.message; render(); } });
	}
	// ── local copy (sync) ──
	function ago(sec) { return sec < 60 ? 'just now' : (sec < 3600 ? Math.round(sec / 60) + ' min ago' : Math.round(sec / 3600) + ' h ago'); }
	function loadSyncStatus() {
		return api('/sync-status').then(function (b) {
			state.sync = b;
			var bar = root.querySelector('.ajra-sync');
			if (bar && !state.syncProgress) { bar.outerHTML = syncBar(); } else { render(); }
		}).catch(function () {});
	}
	function syncNow() {
		if (!state.sync || state.syncProgress) { return; }
		// On Leases only what that screen reads, as in AJOps.
		var steps = state.sync.steps.filter(function (s) { return state.resource !== 'leases' || ['tenants', 'properties', 'leases'].indexOf(s.resource) > -1; }), i = 0, failed = [];
		state.syncError = ''; state.syncProgress = { done: 0, total: steps.length }; render();
		(function next() {
			if (i >= steps.length) {
				state.syncProgress = null;
				state.syncError = failed.length ? 'Rentec Sync failed: ' + failed.join('; ') : '';
				loadSyncStatus().then(function () { load(); loadCounts(); });
				return;
			}
			api('/sync', { method: 'POST', json: steps[i] }).catch(function (e) {
				failed.push(steps[i].resource + ': ' + e.message);
			}).then(function () {
				i++; state.syncProgress = { done: i, total: steps.length }; render(); next();
			});
		})();
	}
	function syncBar() {
		if (!state.sync) { return ''; }
		var age = state.sync.last_synced ? Math.max(0, state.sync.now - state.sync.last_synced) : null;
		return '<div class="ajra-sync"><span>' + 'Rentec Sync: ' + (age === null ? 'not run yet' : 'last ' + ago(age)) + ' · auto every ' + state.sync.interval_minutes + ' min</span> ' +
			'<button type="button" class="button" id="ajra-sync-now"' + (state.syncProgress ? ' disabled' : '') + '>' + (state.syncProgress ? 'Syncing ' + state.syncProgress.done + '/' + state.syncProgress.total + '…' : 'Rentec Sync now') + '</button>' +
			(state.syncError ? ' <span style="color:#b32d2e">' + esc(state.syncError) + '</span>' : '') + '</div>';
	}
	function loadCounts() {
		api('/counts').then(function (b) { state.counts = b.counts || {}; renderNav(); }).catch(function () {});
	}

	function visibleRows() {
		var def = resDef(state.resource), rows = state.rows.slice();
		if (def.filter === 'work_order_statuses') {
			rows = rows.filter(function (r) { return state.statuses[canonicalStatus(r.status)]; });
		} else if (def.key === 'files') {
			rows = rows.filter(function (r) { return inFileView(r, state.file); });
		} else if (def.filter === 'tenants') {
			var ticked = activeGroups(), q = state.search.trim().toLowerCase();
			var groups = byHousehold(rows.filter(function (r) { return isActive(r) && inGroups(r, ticked); })).filter(function (m) { return listed(m, state.caseFilter); });
			if (q) {
				groups = groups.filter(function (m) {
					return m.some(function (r) {
						var props = Array.isArray(r.properties) ? r.properties : [];
						var hay = [r.renter_id, r.f_name, r.l_name, r.company, r.email, r.phone, r.mphone, r._premises].concat(props.map(function (p) { return [p.nickname, p.address, p.city, p.state, p.zip].join(' '); })).join(' ').toLowerCase();
						return hay.indexOf(q) > -1;
					});
				});
			}
			rows = groups.map(function (m) {
				// The one Rentec keeps the balance on comes first.
				m = m.slice().sort(function (a, b) { return owedBy(b) - owedBy(a); });
				var line = Object.assign({}, m[0], { _members: m });
				line._case = caseLine(line);
				line._amount_owed = m.reduce(function (n, r) { return n + owedBy(r); }, 0);
				line._last_notice = m.map(function (r) { return r._last_notice || ''; }).sort().pop();
				line._property_label = m.map(function (r) {
					return r._place || (Array.isArray(r.properties) ? r.properties : []).map(function (p) { return p.nickname || ''; }).filter(Boolean).join(', ');
				}).filter(function (v, i, all) { return v && all.indexOf(v) === i; }).join(', ');
				return line;
			});
			if (!state.sortField && state.view !== 'all') { rows.sort(function (a, b) { return b._amount_owed - a._amount_owed; }); }
		}
		var columns = columnsOf(def), typed = Object.keys(state.colFilters).filter(function (f) { return columns[f] && state.colFilters[f].trim(); });
		if (typed.length) {
			var tests = typed.map(function (f) {
				var text = state.colFilters[f].trim().toLowerCase(), amount = AMOUNT_COLUMNS.indexOf(f) > -1 ? amountFilter(text, f === '_amount_owed') : null;
				return function (r) { return amount === true || (amount ? amount(r[f]) : shownText(def, f, r).toLowerCase().indexOf(text) > -1); };
			});
			rows = rows.filter(function (r) { return tests.every(function (test) { return test(r); }); });
		}
		if (state.sortField) {
			rows.sort(function (a, b) { var c = cmp(a[state.sortField], b[state.sortField]); return state.sortDir === 'asc' ? c : -c; });
		}
		return rows;
	}

	// ── tenants: groups, ledger check, late rent notice ──
	// AJOps has the same controls and dialog (RentecWorkspace.tsx, LateNoticeModal.tsx): change both together.
	var TENANT_KEY = 'ajra:rentec:tenants:v2';
	function tenantKey(r) { return r._rentec_account + ':' + Number(r.renter_id); }
	/** A residential tenant who owes less than this is not listed as behind. Same as AJOps (tenantCases.ts). */
	var MIN_RESIDENTIAL = 400;
	function owedBy(r) { return Math.max(0, -Number(r.balance || 0)); }
	function isBehind(r) { var owed = owedBy(r); return owed > 0 && (r._group !== 'Residential' || owed >= MIN_RESIDENTIAL); }
	function isActive(r) { return !state.activeOnly || r._active !== false; }
	function inGroups(r, groups) { return !r._group || groups.indexOf(r._group) > -1; }
	function usd(n) { return Number(n).toLocaleString('en-US', { style: 'currency', currency: 'USD' }); }
	/** Where the case stands goes before the balances. AJOps adds the same column. */
	function columnsOf(def) {
		if (def.filter !== 'tenants') { return def.columns; }
		var out = {};
		Object.keys(def.columns).forEach(function (f) { if (f === '_amount_owed') { out._case = 'Status'; } out[f] = def.columns[f]; });
		return out;
	}
	/** Columns with a line for each person in the household; the other columns are about the household. */
	var MEMBER_FIELDS = ['renter_id', 'f_name', 'l_name', 'company', 'email', 'phone'];
	function membersOf(r) { return r._members || [r]; }
	function shownText(def, f, r) {
		if (def.filter === 'tenants' && MEMBER_FIELDS.indexOf(f) > -1) { return membersOf(r).map(function (m) { return String(m[f] || ''); }).join(' '); }
		if (def.row_notes && f === '_notes') { return (Array.isArray(r._notes) ? r._notes : []).map(function (n) { return n.text; }).join(' '); }
		return (def.row_notes && f === 'status' ? STATUS_LABEL[canonicalStatus(r.status)] || '' : fmt(f, r[f]).replace('—', '')) + ' ' + String(r[f] == null ? '' : r[f]);
	}

	var AMOUNT_COLUMNS = ['_amount_owed', 'balance', 'monthly_rent', 'security_dep', 'application_fee', 'cost'];
	/** Amount typed under a column: ">1000", "<500", "1000-2000"; with `min`, a plain "1000" means or more. Copy of AJOps' amountFilter.ts. */
	function amountFilter(text, min) {
		var typed = text.replace(/[$,\s]/g, '');
		if (/^[<>]?=?$/.test(typed)) { return true; }
		var range = typed.match(/^(\d+(?:\.\d*)?)-(\d+(?:\.\d*)?)$/), one = typed.match(/^(>=|<=|>|<|=)?(\d+(?:\.\d*)?)$/);
		if (!range && !(one && (one[1] || min))) { return null; }
		return function (value) {
			var amount = Math.round(Number(value) * 100) / 100;
			if (value === '' || value === null || value === undefined || isNaN(amount)) { return false; }
			if (range) { return amount >= Number(range[1]) && amount <= Number(range[2]); }
			var limit = Number(one[2]);
			switch (one[1]) {
				case '>': return amount > limit;
				case '<': return amount < limit;
				case '<=': return amount <= limit;
				case '=': return amount === limit;
				default: return amount >= limit;
			}
		};
	}

	// Households and cases: the same rules as AJOps' tenantCases.ts and evictionStatus.ts. Change both together.
	/** Tenant => key of their household: people on one lease, or living at one residential property, count once. */
	function households() {
		if (households.rows === state.rows) { return households.map; }
		var primary = {}, homes = {}, same = {}, at = {};
		function resolve(h) { while (same[h]) { h = same[h]; } return h; }
		state.rows.forEach(function (r) { (Array.isArray(r.subtenants) ? r.subtenants : []).forEach(function (id) { primary[r._rentec_account + ':' + Number(id)] = tenantKey(r); }); });
		state.rows.forEach(function (r) { var k = tenantKey(r); homes[k] = Number(r.subtenant_of) ? r._rentec_account + ':' + Number(r.subtenant_of) : (primary[k] || k); });
		state.rows.forEach(function (r) {
			if (r._group !== 'Residential' || r._active === false || !Number(r._property_id)) { return; }
			var p = r._rentec_account + ':' + Number(r._property_id), home = resolve(homes[tenantKey(r)]), first = resolve(at[p] || home);
			if (first !== home) { same[home] = first; }
			at[p] = first;
		});
		Object.keys(homes).forEach(function (k) { homes[k] = resolve(homes[k]); });
		households.rows = state.rows; households.map = homes;
		return homes;
	}
	function homeKey(r) { return households()[tenantKey(r)] || tenantKey(r); }
	function byHousehold(rows) {
		var at = {}, out = [];
		rows.forEach(function (r) { var h = homeKey(r); if (!at[h]) { at[h] = []; out.push(at[h]); } at[h].push(r); });
		return out;
	}
	function todayKey() { return new Date().toLocaleDateString('sv-SE'); }
	function caseKind(c) { var s = c.stage ? c.stage.status : ''; return ['judgment', 'writ', 'lockout', 'hold'].indexOf(s) > -1 ? s : (s === 'dismissed' || s === 'closed' ? 'closed' : 'court'); }
	function isOpen(c) { return !!c && caseKind(c) !== 'closed'; }
	/** The date has come: a result to record, a writ to file, a decision to make or a padlocked case to close. */
	function caseDue(c) {
		var kind = caseKind(c), t = todayKey();
		return kind === 'court' && c.date < t ? 'Result needed' : (kind === 'judgment' && c.date <= t ? 'File writ' : (kind === 'hold' && c.date <= t ? 'Decide' : (kind === 'lockout' && c.date < t ? 'Close case' : '')));
	}
	function shortDate(d) { return d === 'new-filing' ? 'New filing · no date yet' : new Date(d + 'T12:00:00').toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' }); }
	/** ", 9:00 AM · Courtroom 5A" after a court or padlocking date; '' when neither is known. */
	function hearingText(c) {
		var t = c.time ? new Date('2000-01-01T' + c.time + ':00').toLocaleTimeString('en-US', { hour: 'numeric', minute: '2-digit' }) : '';
		var s = [t, c.room ? 'Courtroom ' + c.room : ''].filter(Boolean).join(' · ');
		return s ? ', ' + s : '';
	}
	function caseText(c) {
		var s = c.stage || {}, judged = s.judged ? 'Judgment ' + shortDate(s.judged) + ' · ' : '';
		switch (caseKind(c)) {
			case 'judgment': return judged + 'file writ ' + shortDate(c.date);
			case 'writ': return 'Writ filed ' + shortDate(c.date);
			case 'lockout': return 'Padlocking ' + shortDate(c.date) + hearingText(c);
			case 'hold': return judged + (judged ? 'giving' : 'Giving') + ' time to ' + shortDate(c.date);
			case 'closed': return s.status === 'dismissed' ? (c.date === 'new-filing' ? 'Dismissed' : 'Dismissed · court ' + shortDate(c.date)) : (s.judged ? 'Closed · judgment ' + shortDate(s.judged) : 'Closed');
			default: return c.date === 'new-filing' ? 'New filing' : (s.status === 'continued' ? 'Continued to ' : 'Court ') + shortDate(c.date) + hearingText(c);
		}
	}
	function caseOf(r) { return (state.cases || {})[tenantKey(r)]; }
	/** The household's case: the open one if there is one. */
	function caseHolder(r) {
		var held = membersOf(r).filter(caseOf);
		return held.filter(function (m) { return isOpen(caseOf(m)); })[0] || held[0];
	}
	function caseLine(r) { var h = caseHolder(r), c = h && caseOf(h); return c ? [caseDue(c), caseText(c)].filter(Boolean).join(' ') : ''; }
	function inFilter(filter, behind, cases) {
		var open = cases.filter(isOpen);
		if (filter === 'all') { return behind || open.length > 0; }
		if (filter === 'none') { return behind && !open.length; }
		if (filter === 'due') { return open.some(caseDue); }
		return open.some(function (c) { return caseKind(c) === filter; });
	}
	function listed(members, filter) {
		return (filter === 'all' && state.view === 'all') || inFilter(filter, members.some(isBehind), members.map(caseOf).filter(Boolean));
	}
	function loadCases() {
		return api('/cases').then(function (b) { state.cases = b.cases || null; state.casesError = ''; renderTenants(); }).catch(function (e) { state.casesError = e.message; renderTenants(); });
	}
	var TILES = [['none', 'No case yet'], ['due', 'Action due'], ['hold', 'Giving time'], ['court', 'Court'], ['judgment', 'Judgment'], ['writ', 'Writ filed'], ['lockout', 'Padlocking']];
	/** Counted per household, and not narrowed by the search or the columns. */
	function caseTiles() {
		var ticked = activeGroups(), homes = byHousehold(state.rows.filter(function (r) { return isActive(r) && inGroups(r, ticked); })), ready = state.rows.length > 0;
		var late = homes.filter(function (m) { return m.some(isBehind); });
		var total = late.reduce(function (n, m) { return n + m.reduce(function (k, r) { return k + owedBy(r); }, 0); }, 0);
		function tile(filter, label, value, bad) {
			return '<button type="button" class="ajra-tile' + (state.caseFilter === filter ? ' is-active' : '') + '" data-case="' + filter + '" aria-pressed="' + (state.caseFilter === filter) + '"><strong' + (bad ? ' class="ajra-bad"' : '') + '>' + value + '</strong><span>' + label + '</span></button>';
		}
		return '<div class="ajra-tiles">' + tile('all', (ticked.join('|') === 'Residential' ? 'Residential' : 'Tenants') + ' behind', ready ? late.length + ' · ' + total.toLocaleString('en-US', { style: 'currency', currency: 'USD', maximumFractionDigits: 0 }) : '–', true) + TILES.map(function (t) {
			var n = homes.filter(function (m) { return inFilter(t[0], m.some(isBehind), m.map(caseOf).filter(Boolean)); }).length;
			return tile(t[0], t[1], ready && state.cases ? n : '–', t[0] === 'due' && n > 0);
		}).join('') + '</div>' + (state.casesError ? '<div role="alert" class="ajra-bad">' + esc(state.casesError) + '</div>'
			: (state.cases ? '' : '<div class="description">Case status comes from AJOps' + opsLink('/rentec?resource=tenants', 'open Tenants there once ↗', '', '').replace(/^(?=.)/, ': ') + '</div>'));
	}
	/** [name, households the view would show], Residential first. */
	function tenantGroups() {
		var counts = {}, groups = {}, last = ['Other', 'No property'];
		state.rows.forEach(function (r) { if (r._group && isActive(r)) { (groups[r._group] = groups[r._group] || []).push(r); } });
		Object.keys(groups).forEach(function (g) { counts[g] = byHousehold(groups[g]).filter(function (m) { return listed(m, 'all'); }).length; });
		function rank(n) { return n === 'Residential' ? -1 : last.indexOf(n) + 1; }
		return Object.keys(counts).sort(function (a, b) { return rank(a) - rank(b) || a.localeCompare(b); }).map(function (n) { return [n, counts[n]]; });
	}
	function groupNames() { return tenantGroups().map(function (g) { return g[0]; }); }
	function activeGroups() {
		var names = groupNames();
		return state.groups || (names.indexOf('Residential') > -1 ? ['Residential'] : names);
	}
	function saveTenants() {
		try { window.sessionStorage.setItem(TENANT_KEY, JSON.stringify({ view: state.view, groups: state.groups, activeOnly: state.activeOnly })); } catch (er) {}
	}
	(function restoreTenants() {
		try {
			var s = JSON.parse(window.sessionStorage.getItem(TENANT_KEY) || 'null');
			if (!s) { return; }
			state.view = s.view || 'owes'; state.groups = s.groups || null; state.activeOnly = s.activeOnly !== false;
		} catch (er) {}
	})();
	// A check goes on while another tab is open; that tab must not be redrawn under someone typing a note.
	function renderTenants() { if (resDef(state.resource).filter === 'tenants') { render(); } }
	/** Late notices: the amount must be what is owed today, so the ticked tenants' ledgers are read (live Rentec, 25 per 30 seconds and account) before the dialog opens. */
	function prepareNotices() {
		if (state.checking) { return; }
		var byAccount = {}, checks = {}, total = 0;
		var lines = pickedRows().map(function (r) { return { row: r, owing: membersOf(r).filter(function (m) { return Number(m.renter_id) && isBehind(m); }) }; });
		lines.forEach(function (l) { l.owing.forEach(function (r) { (byAccount[r._rentec_account] = byAccount[r._rentec_account] || []).push(Number(r.renter_id)); total++; }); });
		state.checkError = ''; state.checking = { done: 0, total: total }; render();
		Object.keys(byAccount).reduce(function (before, account) {
			return before.then(function () {
				var pending = byAccount[account], left = Math.ceil(pending.length / 25) + 7;
				return (function next() {
					left--;
					return api('/tenants/overdue', { method: 'POST', json: { account: account, renter_ids: pending.splice(0, 25) } }).then(function (b) {
						(b.results || []).forEach(function (x) {
							checks[account + ':' + x.renter_id] = { balance: x.true_balance, overdue: x.overdue, rent: x.rent_balance, late: x.late_fee_total || 0, other: x.other_charges || 0 };
						});
						Array.prototype.push.apply(pending, b.retryable || []);
						state.checking.done = Object.keys(checks).length; renderTenants();
						if (pending.length && left > 0) { return new Promise(function (go) { window.setTimeout(go, 30000); }).then(next); }
					});
				})();
			});
		}, Promise.resolve()).then(function () {
			// A household read only in part would get the wrong amount.
			var unread = lines.filter(function (l) { return l.owing.some(function (r) { return !checks[tenantKey(r)]; }); });
			var ready = lines.filter(function (l) { return unread.indexOf(l) < 0 && l.owing.some(function (r) { return checks[tenantKey(r)].overdue; }); });
			var paid = lines.filter(function (l) { return unread.indexOf(l) < 0 && ready.indexOf(l) < 0; });
			function names(list) { return list.map(function (l) { return personName(l.row); }).join(', '); }
			state.checkError = [paid.length ? 'No notice, not overdue today: ' + names(paid) + '.' : '', unread.length ? 'Could not be checked: ' + names(unread) + '.' : ''].filter(Boolean).join(' ');
			return ready.length ? noticeHouseholds(ready.map(function (l) { return l.row; }), checks) : null;
		}).catch(function (e) { state.checkError = e.message; return null; }).then(function (items) {
			state.checking = null; renderTenants();
			if (items && resDef(state.resource).filter === 'tenants') { openNotices(items); }
		});
	}
	/** After a view or group change. */
	function showTenants() {
		state.page = 1; saveTenants(); render();
	}
	/** A ticked row hidden by a filter is never acted on. */
	function pickedRows() { return visibleRows().filter(function (r) { return state.picked[homeKey(r)]; }); }
	function tenantFilters() {
		var off = state.checking ? ' disabled' : '', ticked = activeGroups(), groups = tenantGroups(), html = '<div class="ajra-tenants">' + caseTiles() + '<div class="ajra-line">';
		if (groups.length) {
			html += '<label class="ajra-label"><input type="checkbox" id="ajra-allgroups"' + off + (groups.every(function (g) { return ticked.indexOf(g[0]) > -1; }) ? ' checked' : '') + '> All</label>' + groups.map(function (g) {
				return '<label><input type="checkbox" data-group="' + esc(g[0]) + '"' + off + (ticked.indexOf(g[0]) > -1 ? ' checked' : '') + '> ' + esc(g[0]) + ' <span class="description">' + g[1] + '</span></label>';
			}).join('');
		}
		html += '<label class="ajra-label ajra-right" title="Off also lists tenants who moved out"><input type="checkbox" id="ajra-active"' + off + (state.activeOnly ? ' checked' : '') + '> Active tenants only</label></div><div class="ajra-line"><span class="button-group">' +
			[['owes', 'Behind'], ['all', 'All tenants']].map(function (v) {
				return '<button type="button" class="button' + (state.view === v[0] ? ' button-primary' : '') + '" data-view="' + v[0] + '"' + (v[0] === 'all' ? '' : ' title="Residential from $' + MIN_RESIDENTIAL + '"') + ' aria-pressed="' + (state.view === v[0]) + '"' + (state.checking || state.loading ? ' disabled' : '') + '>' + v[1] + '</button>';
			}).join('') + '</span><input type="search" id="ajra-search" aria-label="Search tenants" placeholder="Name, email, phone, property…" value="' + esc(state.search) + '">';
		if (state.checking) { html += '<span class="description">Checking ledgers · ' + state.checking.done + '/' + state.checking.total + '</span>'; }
		if (state.checkError) { html += '<span role="alert" class="ajra-bad">' + esc(state.checkError) + '</span>'; }
		return html + '</div></div>';
	}
	function tenantActions() {
		var rows = pickedRows();
		if (!rows.length) { return ''; }
		return '<strong>' + rows.length + ' selected</strong>' + opsLink('/rentec?resource=tenants', 'Update status ↗', ' class="button button-primary" title="Cases are kept in AJOps"', '') + '<button type="button" class="button button-primary" id="ajra-notice"' + (state.checking ? ' disabled' : '') + '>' + (state.checking ? 'Checking balances…' : 'Send Late Rent Notice') + '</button><button type="button" class="button-link" id="ajra-unpick">Clear</button>';
	}
	/** Lines of the list as households: one notice names and emails everyone Rentec links together. `checks`: their ledger balances by tenantKey. */
	function noticeHouseholds(lines, checks) {
		var rows = state.rows.filter(function (r) { return Number(r.renter_id); }), primary = {}, homes = [];
		function unique(list) { return list.map(function (v) { return String(v || '').trim(); }).filter(function (v, i, all) { return v && all.indexOf(v) === i; }); }
		rows.forEach(function (r) { (Array.isArray(r.subtenants) ? r.subtenants : []).forEach(function (id) { primary[r._rentec_account + ':' + Number(id)] = tenantKey(r); }); });
		function homeOf(r) { return Number(r.subtenant_of) ? r._rentec_account + ':' + Number(r.subtenant_of) : (primary[tenantKey(r)] || tenantKey(r)); }
		// Two leases at one property are one line on the screen but get a notice each.
		lines.reduce(function (all, r) { return all.concat(membersOf(r)); }, []).filter(function (r) { var c = checks[tenantKey(r)]; return c && c.overdue; }).forEach(function (r) { if (homes.indexOf(homeOf(r)) < 0) { homes.push(homeOf(r)); } });
		return homes.map(function (home) {
			var members = rows.filter(function (r) { return homeOf(r) === home; }).sort(function (a, b) { return (tenantKey(b) === home) - (tenantKey(a) === home); });
			var owing = members.filter(function (r) { var c = checks[tenantKey(r)]; return c && c.overdue; });
			function sum(k) { return owing.reduce(function (n, r) { return n + Number(checks[tenantKey(r)][k] || 0); }, 0); }
			var balance = Math.round(-sum('balance') * 100) / 100;
			return {
				account: members[0]._rentec_account, id: Number(members[0].renter_id),
				// Whose ledgers make up the balance; the server adds up the same ones.
				renterIds: owing.map(function (r) { return Number(r.renter_id); }),
				names: unique(members.map(personName)).join(', '),
				to: unique(members.map(function (r) { return String(r.email || '').toLowerCase(); })).join(', '),
				premises: unique(members.map(function (r) { return r._premises; }))[0] || '',
				balance: balance, amount: balance.toFixed(2),
				split: [['rent', 'rent'], ['late', 'late fees'], ['other', 'other']].filter(function (p) { return sum(p[0]); }).map(function (p) { return p[1] + ' ' + usd(sum(p[0])); }).join(', '),
				lastNotice: members.map(function (r) { return r._last_notice || ''; }).sort().pop() || '', state: '', message: '', preview: null
			};
		});
	}
	/** Check the details, preview every notice, then email them: Send exists only on the preview step. */
	function openNotices(items) {
		var now = new Date(), iso = function (d) { return d.toLocaleDateString('sv-SE'); }, todayIso = iso(now);
		var step = 'edit', running = false, closed = false, urls = [], sent = 0;
		// Possession by the 15th: this month's, or next month's once that has come.
		var by = iso(new Date(now.getFullYear(), now.getMonth() + (now.getDate() < 15 ? 0 : 1), 15)), landlord = 'NANDA AND COMPANY, LLC';
		// Already served this month: left for staff to tick again on purpose.
		items.forEach(function (it) { it.include = it.lastNotice.slice(0, 7) !== todayIso.slice(0, 7); });
		var d = document.createElement('dialog');
		d.className = 'ajra-dialog ajra-notices';
		document.body.appendChild(d);
		function amountOf(it) { return Number(String(it.amount).replace(/[$,\s]/g, '')) || 0; }
		function canSend(it) { return it.state !== 'done' && it.to.trim() && it.names.trim() && it.premises.trim() && amountOf(it) > 0; }
		function queue() { return items.filter(function (it) { return it.include && canSend(it); }); }
		function ready() { return queue().filter(function (it) { return it.preview; }); }
		function count(n) { return n + ' Notice' + (n === 1 ? '' : 's'); }
		function dropPreviews() { urls.forEach(function (u) { URL.revokeObjectURL(u); }); urls = []; items.forEach(function (it) { it.preview = null; }); }
		function post(it, preview) {
			return api('/tenants/' + it.id + '/late-notice', { method: 'POST', json: { account: it.account, renter_ids: it.renterIds, to: it.to, names: it.names, premises: it.premises, landlord: landlord, amount: amountOf(it), balance: it.balance, surrender_by: by, preview: preview } });
		}
		function field(it, i, name, title, cls) { return '<input type="text" data-i="' + i + '" data-f="' + name + '" aria-label="' + title + '" placeholder="' + title + '" class="' + cls + '" value="' + esc(it[name]) + '"' + (it.state === 'done' ? ' disabled' : '') + '>'; }
		function editRow(it, i) {
			return '<div class="ajra-notice"><div class="ajra-nline"><input type="checkbox" data-include="' + i + '" aria-label="Include ' + esc(it.names) + '">' + field(it, i, 'names', 'Tenants on the notice', 'grow') +
				'<label>Rent balance ' + field(it, i, 'amount', 'Rent balance', 'amount') + '</label>' + (it.state === 'done' ? '<strong class="ajra-ok">✓ Sent</strong>' : '') + '</div>' +
				'<div class="ajra-nline">' + field(it, i, 'to', 'Email', 'grow') + field(it, i, 'premises', 'Address', 'grow') + '</div>' +
				'<div class="description">Owes ' + esc(usd(it.balance)) + (it.split ? ' (' + esc(it.split) + ')' : '') + (it.lastNotice ? ' · Last notice ' + esc(fmt('_last_notice', it.lastNotice)) : '') + '</div>' +
				(it.message ? '<div role="alert" class="ajra-bad">' + esc(it.message) + '</div>' : '') + '</div>';
		}
		/** Status line of a previewed notice; the PDF beside it is left alone, so it does not reload. */
		function status(it) {
			return it.state === 'done' ? '<strong class="ajra-ok">✓ Sent</strong>' + (it.message ? ' <span role="alert" class="ajra-bad">' + esc(it.message) + '</span>' : '') : (it.state === 'sending' ? 'Sending…' : (it.message ? '<span role="alert" class="ajra-bad">' + esc(it.message) + '</span>' : (it.preview ? '' : 'Loading preview…')));
		}
		function foot() {
			var edit = step === 'edit', n = edit ? queue().length : ready().length, dated = by > todayIso && landlord.trim();
			d.querySelector('.ajra-nfoot').innerHTML = '<span class="ajra-ok">' + (sent ? sent + ' sent. Opens are counted in the Email Log; the PDF is in Files.' : '') + '</span><button type="button" class="button" data-nclose' + (running ? ' disabled' : '') + '>' + (sent ? 'Close' : 'Cancel') + '</button>' +
				(edit ? '<button type="button" class="button button-primary" data-npreview' + (n && dated ? '' : ' disabled') + '>Preview ' + count(n) + '</button>'
					: '<button type="button" class="button" data-nback' + (running ? ' disabled' : '') + '>Back</button><button type="button" class="button button-primary" data-nsend' + (running || !n ? ' disabled' : '') + '>' + (running ? 'Working…' : 'Send ' + count(n)) + '</button>');
			if (edit) {
				d.querySelector('.ajra-ndate').textContent = by > todayIso ? '' : 'Pick a date after today.';
				d.querySelectorAll('[data-include]').forEach(function (box) { var it = items[Number(box.getAttribute('data-include'))]; box.checked = !!(it.include && canSend(it)); box.disabled = !canSend(it); });
			}
		}
		function draw() {
			d.innerHTML = '<div class="ajra-dialog-in"><div class="ajra-dialog-head"><h2>Late Rent Notice · ' + (step === 'edit' ? 'Details' : 'Preview') + '</h2><span class="description">From sandip@intlord.com · Copy to dyuti@intlord.com</span></div>' +
				(step === 'edit'
					? '<div class="ajra-nline"><label>Surrender by <input type="date" data-nby min="' + todayIso + '" value="' + esc(by) + '"></label><label>Signed <input type="text" data-nsigned class="regular-text" value="' + esc(landlord) + '"></label><span class="ajra-ndate ajra-bad"></span></div>' + items.map(editRow).join('')
					: queue().map(function (it) { var i = items.indexOf(it); return '<div class="ajra-notice"><div class="ajra-nline"><strong>' + esc(it.names) + '</strong><span>To ' + esc(it.to) + '</span><span data-status="' + i + '">' + status(it) + '</span></div><div data-preview="' + i + '"></div></div>'; }).join('')) +
				'<div class="ajra-nfoot"></div></div>';
			foot();
		}
		function update(it) {
			var el = d.querySelector('[data-status="' + items.indexOf(it) + '"]');
			if (el) { el.innerHTML = status(it); }
			foot();
		}
		/** One request at a time; stops if the dialog is gone. */
		function each(list, work) {
			running = true; foot();
			return list.reduce(function (before, it) { return before.then(function () { return closed ? null : work(it); }); }, Promise.resolve()).then(function () { running = false; if (!closed) { foot(); } });
		}
		function previewAll() {
			var list = queue();
			list.forEach(function (it) { it.message = ''; it.state = ''; });
			step = 'preview'; draw();
			each(list, function (it) {
				return post(it, true).then(function (b) {
					if (closed) { return; }
					var u = URL.createObjectURL(new Blob([Uint8Array.from(window.atob(b.pdf || ''), function (c) { return c.charCodeAt(0); })], { type: 'application/pdf' }));
					urls.push(u); it.preview = true;
					d.querySelector('[data-preview="' + items.indexOf(it) + '"]').innerHTML = '<div class="ajra-nmail"><strong>' + esc(b.subject) + '</strong>\n\n' + esc(b.message) + '</div><iframe title="Notice for ' + esc(it.names) + '" src="' + u + '"></iframe>';
				}).catch(function (e) { it.message = e.message; }).then(function () { if (!closed) { update(it); } });
			});
		}
		function sendAll() {
			each(ready(), function (it) {
				it.state = 'sending'; it.message = ''; update(it);
				return post(it, false).then(function (b) {
					it.state = 'done'; it.message = b.warning || ''; sent++;
					state.rows.forEach(function (r) { if (r._rentec_account === it.account && it.renterIds.indexOf(Number(r.renter_id)) > -1) { r._last_notice = b.date || todayIso; } });
				}).catch(function (e) { it.state = ''; it.message = e.message; }).then(function () { if (!closed) { update(it); } });
			});
		}
		d.addEventListener('click', function (e) {
			var t = e.target;
			if (t.hasAttribute('data-nclose')) { d.close(); }
			else if (t.hasAttribute('data-npreview')) { previewAll(); }
			else if (t.hasAttribute('data-nsend')) { sendAll(); }
			else if (t.hasAttribute('data-nback')) { dropPreviews(); step = 'edit'; draw(); }
		});
		d.addEventListener('input', function (e) {
			var t = e.target;
			if (t.hasAttribute('data-include')) { items[Number(t.getAttribute('data-include'))].include = t.checked; }
			else if (t.hasAttribute('data-f')) { items[Number(t.getAttribute('data-i'))][t.getAttribute('data-f')] = t.value; }
			else if (t.hasAttribute('data-nby')) { by = t.value; }
			else if (t.hasAttribute('data-nsigned')) { landlord = t.value; }
			foot();
		});
		d.addEventListener('cancel', function (e) { if (running) { e.preventDefault(); } });
		d.addEventListener('close', function () { closed = true; dropPreviews(); d.remove(); if (sent) { state.picked = {}; } renderTenants(); });
		draw();
		d.showModal();
	}

	// ── cells ──
	var STATUS_LABEL = { OpenU: 'Unassigned', OpenA: 'Assigned', Parts: 'Parts on Order', Work: 'In Progress', Finalized: 'Finalized', Closed: 'Closed' };
	function noteDate(d) { var t = new Date(String(d).replace(' ', 'T')); return isNaN(t) ? String(d || '') : t.toLocaleDateString(); }
	function cell(def, f, r, i) {
		if (def.key === 'files' && f === 'filename' && Number(r.file_id)) { return fileLink(r); }
		if (def.key === 'files' && f === '_current') {
			// Only tenant and property files: a transaction's attachment has no lease or insurance of its own. Insurance only unmarks.
			if (!r._party) { return '—'; }
			return (def.key === 'files' ? FILE_KINDS : ['Insurance']).map(function (k) {
				var on = marksOf(r).indexOf(k) > -1;
				return '<button type="button" class="ajra-mark' + (on ? ' is-on' : '') + '" data-mark="' + k + '" data-i="' + i + '" aria-pressed="' + on + '" title="' + (on ? 'Click to unmark' : 'Mark as the current ' + k.toLowerCase()) + '">' + (on ? '✓ ' : '') + k + '</button>';
			}).join(' ');
		}
		if (def.row_notes && f === 'status') {
			var k = canonicalStatus(r.status);
			return '<span class="ajra-st ajra-st-' + esc(k) + '">' + esc(STATUS_LABEL[k] || r.status || '—') + '</span>';
		}
		if (def.row_notes && f === '_notes') {
			var notes = Array.isArray(r._notes) ? r._notes : [];
			return notes.map(function (n) {
				var txt = n.text.length > 90 ? n.text.slice(0, 90) + '…' : n.text;
				return '<div class="ajra-n">' + esc(txt) + ' <small>' + esc(noteDate(n.date)) + (n.private ? ' · private' : '') + '</small></div>';
			}).join('') + '<button type="button" class="button-link" data-addnote="' + i + '">+ Add note</button>';
		}
		if (f === '_case') {
			var holder = caseHolder(r), c = holder && caseOf(holder), due = c ? caseDue(c) : '';
			var status = c ? (due ? '<span class="ajra-due">' + due + '</span>' : '') + esc(caseText(c)) : '';
			return c ? opsLink('/rentec?resource=eviction&tenant=' + encodeURIComponent(tenantKey(holder)), status, '', status) : '—';
		}
		if (def.filter === 'tenants' && MEMBER_FIELDS.indexOf(f) > -1 && membersOf(r).length > 1) {
			// A line each, at the same height in every column; a double-click opens that tenant.
			return membersOf(r).map(function (m, n) { return '<div class="ajra-m" data-member="' + n + '">' + cell(def, f, Object.assign({}, m, { _members: null }), i) + '</div>'; }).join('');
		}
		if (f === '_amount_owed' && r[f] > 0) { return '<strong class="ajra-owed">' + esc(fmt(f, r[f])) + '</strong>'; }
		if (f === 'renter_id' && r._rentec_url) { return '<a href="' + esc(r._rentec_url) + '" target="_blank" rel="noopener noreferrer" title="Open in Rentec">' + esc(r.renter_id) + ' ↗</a>'; }
		return esc(fmt(f, r[f]));
	}

	// ── rendering ──
	function renderNav() {
		var nav = document.getElementById('ajra-nav');
		if (!nav || !state.schema) { return; }
		// As in AJOps: what needs someone comes first, the largest number on top; the rest keep their order.
		function urgent(r) { return r.badge && ['work_orders', 'tenants', 'applications', 'leases'].indexOf(r.badge.key) > -1 ? state.counts[r.badge.key] || 0 : 0; }
		nav.innerHTML = state.schema.resources.slice().sort(function (a, b) { return urgent(b) - urgent(a); }).map(function (r) {
			var n = r.badge ? state.counts[r.badge.key] : 0;
			var badge = n > 0 ? ' <span class="ajra-badge" title="' + esc(r.badge.title) + '">' + n + '</span>' : '';
			return '<button type="button" class="ajra-tab' + (r.key === state.resource ? ' is-active' : '') + '" data-res="' + esc(r.key) + '">' + esc(r.label) + badge + '</button>';
		}).join('');
	}

	// ── leases: the same screen as AJOps' /leases (src/app/(app)/leases/page.tsx). Change both together. ──
	function leasesScreen() {
		var type = state.leaseType, view = state.leaseView;
		/** Days before the end from which a lease counts as ending soon: suites and residential differ. */
		function due(l) { return state.leaseDue[l.kind === 'residential' ? 'residential' : 'suite']; }
		function isDue(l) { return l.days_left !== null && l.days_left <= due(l); }
		function dueIn(kind) { return state.rows.filter(function (l) { return isDue(l) && (kind === 'all' || (l.kind === 'residential') === (kind === 'residential')); }).length; }
		var ready = !state.loading || state.rows.length > 0;
		var leases = state.rows.filter(function (l) { return type === 'all' || (l.kind === 'residential') === (type === 'residential'); });
		function inView(l, v) { return v === 'all' || (l.days_left === null ? v === 'ongoing' : (isDue(l) ? v === 'soon' : v === 'later')); }
		function count(v) { return leases.filter(function (l) { return inView(l, v); }).length; }
		function day(d) { var t = new Date(String(d || '').slice(0, 10) + 'T00:00:00'); return !d ? '—' : (isNaN(t) ? esc(d) : t.toLocaleDateString('en-US')); }
		function money(n) { return n == null ? '—' : Number(n).toLocaleString('en-US', { style: 'currency', currency: 'USD', minimumFractionDigits: 0, maximumFractionDigits: 2 }); }
		function pill(text, color) { return '<span class="ajra-st ajra-st-' + color + '">' + esc(text) + '</span>'; }
		function tenant(l, id, name) { return '<button type="button" class="button-link" data-tenant="' + Number(id) + '" data-account="' + esc(l.account || '1') + '" data-name="' + esc(name) + '">' + esc(name) + '</button>'; }
		var shown = leases.filter(function (l) { return inView(l, view); });
		var html = '<div class="ajra-card"><div class="ajra-top"><h2 class="ajra-title">Leases</h2><div class="ajra-types">' + [['all', 'All'], ['suite', 'Suites'], ['residential', 'Residential']].map(function (t) {
			return '<button type="button" class="ajra-type' + (type === t[0] ? ' is-active' : '') + '" data-leasetype="' + t[0] + '" aria-pressed="' + (type === t[0]) + '">' + t[1] + (ready && dueIn(t[0]) ? ' <span class="ajra-badge ajra-badge-due" title="Ending soon or past">' + dueIn(t[0]) + '</span>' : '') + '</button>';
		}).join('') + '</div><div class="ajra-side"><div>' + syncBar() + '</div></div></div><div class="ajra-tiles ajra-tenants">' + [
			['soon', type === 'all' ? 'Ending soon or past' : 'Ending in ' + state.leaseDue[type] + ' days or past'], ['later', 'Ending later'], ['ongoing', 'No end date'], ['all', { all: 'All leases', suite: 'Suite leases', residential: 'Residential leases' }[type]]
		].map(function (v) {
			var n = count(v[0]);
			return '<button type="button" class="ajra-tile' + (view === v[0] ? ' is-active' : '') + '" data-leaseview="' + v[0] + '" aria-pressed="' + (view === v[0]) + '"' + (v[0] === 'soon' && type === 'all' ? ' title="Suites from ' + state.leaseDue.suite + ' days, residential from ' + state.leaseDue.residential + '"' : '') + '><strong' + (v[0] === 'soon' && ready && n ? ' class="ajra-bad"' : '') + '>' + (ready ? n : '–') + '</strong><span>' + v[1] + '</span></button>';
		}).join('') + '</div></div>';
		if (state.error) { html += '<div class="notice notice-error inline"><p>Could not load leases: ' + esc(state.error) + '</p></div>'; }
		if (state.leaseError) { html += '<div class="notice notice-error inline"><p>Could not load residential leases: ' + esc(state.leaseError) + '</p></div>'; }
		return html + '<div class="ajra-scroll"><table class="widefat ajra-table ajra-tenant-rows ajra-leases"><thead><tr><th>Unit</th><th>Client</th><th>Status</th><th>Move-in</th><th>Lease start</th><th>Lease end</th><th>Left</th><th class="ajra-num">Rent</th><th class="ajra-num">Deposit</th><th>Rentec</th></tr></thead><tbody>' + shown.map(function (l) {
			var name = l.customer_name || l.customer_id || ('Tenant #' + l.renter_id), left = l.days_left;
			var color = { 'Moving out': 'red', 'Moved out': 'gray', 'Moving in': 'blue' }[l.status] || 'green';
			return '<tr><td><strong>' + esc(l.suite) + '</strong>' + (l.address && l.address !== l.suite ? '<small>' + esc(l.address) + '</small>' : '') + '</td>' +
				'<td class="ajra-client">' + (l.kind === 'residential' ? tenant(l, l.renter_id, name) : opsLink('/customers/' + encodeURIComponent(l.customer_id), esc(name), '', esc(name))) +
				(l.roommates || []).map(function (p) { return tenant(l, p.renter_id, p.name); }).join('') + '</td>' +
				'<td>' + (l.status ? pill(l.status, color) : '—') + '</td><td>' + day(l.move_in) + '</td><td>' + day(l.lease_start) + '</td><td>' + (l.lease_end ? day(l.lease_end) : 'Ongoing') + '</td>' +
				'<td>' + (left === null ? '—' : (left < 0 ? pill('ended ' + -left + 'd ago', 'red') : (isDue(l) ? pill(left + ' days', 'yellow') : left + ' days'))) + '</td>' +
				'<td class="ajra-num">' + money(l.rent) + '</td><td class="ajra-num">' + money(l.deposit) + '</td><td>' + (l.renter_id && l.property_id
					? '<a href="' + esc(state.leaseWeb[l.account] || 'https://secure.rentecdirect.com/owners/') + 'modify_lease.php?tenant_id=' + Number(l.renter_id) + '&amp;property_id=' + Number(l.property_id) + '&amp;ts=' + Math.floor(Date.now() / 1000) + '" target="_blank" rel="noopener noreferrer" style="white-space:nowrap">Update lease ↗</a>' : '—') + '</td></tr>';
		}).join('') + (shown.length ? '' : '<tr><td colspan="10">' + (state.loading ? 'Loading Leases…' : (state.rows.length ? 'No leases here.' : 'No tracked leases.')) + '</td></tr>') + '</tbody></table></div>';
	}

	// ── files: the same screen as AJOps' RentecFiles.tsx. Change both together. ──
	// Starts with who the files belong to and what they are; files are listed once something is picked or searched.
	function fileHome() { return { all: false, level: '', holder: '', category: '' }; }
	var FILE_KINDS = ['Lease', 'Insurance', 'Notice'];
	function marksOf(r) { return String(r._current || '').split(', ').filter(Boolean); }
	function fileLevels() { return [['tenant', 'Tenant', 'Tenants'], ['property', 'Property', 'Properties'], ['vendor', 'Vendor', 'Vendors'], ['transaction', 'Transaction', 'Transactions'], ['work_order', 'Work order', 'Work orders'], ['owner', 'Owner', 'Owners'], ['lead', 'Lead', 'Leads'], ['none', 'Not attached', 'Not attached']]; }
	function isNamed(level) { return ['tenant', 'property', 'vendor', 'owner'].indexOf(level) > -1; }
	function levelOf(r) { return r._level || 'none'; }
	function holderOf(r) { return r._rentec_account + '|' + (r._holder || ''); }
	/** A monthly demand letter stands for the older ones folded into it. */
	function fileCount(rows) { return rows.reduce(function (n, r) { return n + 1 + Number(r._older || 0); }, 0); }
	function inFileView(r, v) { return (!v.level || levelOf(r) === v.level) && (!v.holder || holderOf(r) === v.holder) && (!v.category || r._category === v.category); }
	function showsHolders() { var v = state.file; return state.resource === 'files' && !state.fileQ && !v.all && !v.holder && !v.category && (v.level === '' || isNamed(v.level)); }
	function fileLink(r) {
		var name = r.filename || ('File ' + r.file_id);
		return '<a href="' + esc(url('/files/' + Number(r.file_id) + '/download', { account: r._rentec_account, _wpnonce: cfg.nonce })) + '" download="' + esc(name) + '" title="Download">↓ ' + esc(name) + '</a>' + (Number(r._older) > 0 ? ' <small>+' + Number(r._older) + ' older</small>' : '');
	}
	function pickFiles(v) { state.file = v; state.page = 1; state.fileAll = false; render(); }
	function fileTiles() {
		var v = state.file, ready = !state.loading || state.rows.length > 0, byLevel = {}, byCat = {};
		state.rows.forEach(function (r) {
			var n = fileCount([r]), c = r._category || 'Other';
			byLevel[levelOf(r)] = (byLevel[levelOf(r)] || 0) + n;
			if (inFileView(r, { level: v.level, holder: v.holder, category: '' })) { byCat[c] = (byCat[c] || 0) + n; }
		});
		function tile(level, text, n, on) { return '<button type="button" class="ajra-tile' + (on ? ' is-active' : '') + '" data-flevel="' + level + '" aria-pressed="' + !!on + '"><strong>' + (ready ? n : '–') + '</strong><span>' + text + '</span></button>'; }
		var holder = v.holder ? state.rows.filter(function (r) { return holderOf(r) === v.holder; })[0] : null, idx = state.fileIndex;
		return '<div class="ajra-tenants"><div class="ajra-tiles">' + tile('all', 'All files', fileCount(state.rows), v.all) + fileLevels().filter(function (l, i) { return i < 4 || byLevel[l[0]]; }).map(function (l) { return tile(l[0], l[2], byLevel[l[0]] || 0, v.level === l[0]); }).join('') + '</div><div class="ajra-line">' +
			(v.holder ? '<button type="button" class="ajra-mark is-on" data-fback title="Back to the list">← ' + esc(holder ? holder._attached_to : 'Back') + '</button>' : '') +
			Object.keys(byCat).sort(function (a, b) { return (a === 'Other') - (b === 'Other') || byCat[b] - byCat[a]; }).map(function (c) {
				return '<button type="button" class="ajra-mark' + (v.category === c ? ' is-on' : '') + '" data-fcat="' + esc(c) + '" aria-pressed="' + (v.category === c) + '">' + esc(c) + ' ' + byCat[c] + '</button>';
			}).join('') + '<input type="search" id="ajra-fsearch" class="ajra-right" aria-label="Find files" placeholder="File, person or property" value="' + esc(state.fileTyped == null ? state.fileQ : state.fileTyped) + '"></div>' +
			(idx && idx.done < idx.total ? '<p class="description" title="Rentec gives older files one tenant, property, vendor or bank at a time. Each Rentec Sync reads some.">Still collecting older files: ' + Math.floor(idx.done / idx.total * 100) + '% read. Counts will grow.</p>' : '') + '</div>';
	}
	function fileHolders() {
		var found = {}, keys = [];
		state.rows.forEach(function (r) { if (isNamed(levelOf(r)) && inFileView(r, state.file)) { var k = holderOf(r); if (!found[k]) { found[k] = []; keys.push(k); } found[k].push(r); } });
		function newest(k) { return found[k].map(function (r) { return String(r.upload_date || ''); }).sort().pop(); }
		keys.sort(function (a, b) { return newest(b).localeCompare(newest(a)); });
		var shown = state.fileAll ? keys : keys.slice(0, 50);
		return '<div class="ajra-scroll"><table class="widefat striped ajra-table"><thead><tr><th>Name</th><th>Type</th><th>Property</th><th>Files</th><th>Newest</th><th>Current</th></tr></thead><tbody>' + shown.map(function (k) {
			var files = found[k], r = files[0], marks = files.reduce(function (all, x) { return all.concat(marksOf(x)); }, []).filter(function (m, i, all) { return all.indexOf(m) === i; }), d = new Date(newest(k).slice(0, 10) + 'T12:00:00');
			return '<tr class="ajra-click" data-fholder="' + esc(k) + '" data-flv="' + esc(levelOf(r)) + '"><td><button type="button" class="button-link">' + esc(r._name) + '</button></td><td>' + esc(fileLevels().filter(function (l) { return l[0] === levelOf(r); })[0][1]) + '</td><td>' + esc(levelOf(r) === 'property' ? '—' : r._property || '—') + '</td><td><strong>' + fileCount(files) + '</strong></td><td>' + (isNaN(d) ? '—' : d.toLocaleDateString('en-US')) + '</td><td>' + (marks.map(function (m) { return '<span class="ajra-mark is-on">✓ ' + esc(m) + '</span>'; }).join(' ') || '—') + '</td></tr>';
		}).join('') + (shown.length ? '' : '<tr><td colspan="6">' + (state.loading ? 'Loading Files…' : 'No files here.') + '</td></tr>') + '</tbody></table></div>' + (keys.length > shown.length ? '<p><button type="button" class="button" data-fall>Show all ' + keys.length + '</button></p>' : '');
	}
	/** Marks or unmarks a file as its tenant's or property's current lease, insurance or notice. */
	function markFile(r, kind, btn) {
		var on = marksOf(r).indexOf(kind) < 0;
		btn.disabled = true;
		api('/files/current', { method: 'POST', json: { account: r._rentec_account, file_id: Number(r.file_id), kind: kind.toLowerCase(), current: on } }).then(function () {
			// The mark moves off the tenant's earlier file.
			state.rows.forEach(function (x) {
				if (x._rentec_account !== r._rentec_account || x._party !== r._party) { return; }
				x._current = FILE_KINDS.filter(function (k) { return k === kind ? on && x.file_id === r.file_id : marksOf(x).indexOf(k) > -1; }).join(', ');
			});
			render();
		}).catch(function (e) { btn.disabled = false; window.alert(e.message); });
	}
	function openFile(r) {
		modal('File', '<p>' + fileLink(r) + '</p>' + dl(Object.assign({ belongs_to: r._attached_to, property: r._property, category: r._category, current: r._current }, r), ['filename']));
	}

	function render() {
		if (!state.schema) { root.innerHTML = '<p>Loading…</p>'; return; }
		var def = resDef(state.resource);
		var html = '<div id="ajra-nav" class="ajra-nav"></div>';
		if (def.key === 'leases') { root.innerHTML = html + leasesScreen(); renderNav(); return; }
		var tenants = def.filter === 'tenants', columns = columnsOf(def), rows = visibleRows();
		var shown = def.key === 'files' ? fileCount(rows) : rows.reduce(function (n, r) { return n + membersOf(r).length; }, 0);
		// Header as in AJOps: the main task on the left, less-used controls on the right.
		html += '<div class="ajra-card"><div class="ajra-top"><div class="ajra-left">' +
			(def.create ? '<button type="button" class="button button-primary" data-create="' + esc(def.create) + '">+ ' + esc(state.schema.forms[def.create].title) + '</button>' : '') + (tenants ? tenantActions() : '') + '</div><div class="ajra-side"><div>';
		if (def.filter === 'work_order_statuses') {
			html += '<span class="ajra-label">Status</span>' + state.schema.work_order_statuses.map(function (s) {
				return '<label><input type="checkbox" data-status="' + esc(s[0]) + '"' + (state.statuses[s[0]] ? ' checked' : '') + '> ' + esc(s[1]) + '</label>';
			}).join('');
		}
		html += syncBar() + (document.getElementById('ajra-diag') ? '<button type="button" class="button button-small" id="ajra-opendiag">Diagnostics</button>' : '') +
			'<button type="button" class="button button-small" id="ajra-refresh"' + (state.loading ? ' disabled' : '') + '>' + (state.loading ? 'Loading…' : 'Refresh') + '</button></div><div>' +
			'<span class="description">' + (state.selected.length > 1 ? state.selected.length + ' Rentec accounts' : esc((state.accounts.filter(function (a) { return a.id === state.selected[0]; })[0] || {}).label || '')) + ' · ' + (shown === state.total ? '' : shown + ' of ') + state.total + ' records</span>' +
			state.accounts.map(function (a) {
				return '<label><input type="checkbox" data-acct="' + esc(a.id) + '"' + (state.selected.indexOf(a.id) > -1 ? ' checked' : '') + (a.configured ? '' : ' disabled') + '> ' + esc(a.label) + (a.configured ? '' : ' (not configured)') + '</label>';
			}).join('') + '</div></div></div>' + (tenants ? tenantFilters() : (def.key === 'files' ? fileTiles() : '')) + '</div>';
		if (state.error) { html += '<div class="notice notice-error inline"><p>' + esc(state.error) + '</p></div>'; }
		if (def.hint) { html += '<div class="notice notice-warning inline"><p>' + esc(def.hint) + '</p></div>'; }
		if (state.loading && !state.rows.length) {
			html += '<p class="description">Loading ' + esc(def.label) + ' from Rentec… the first load can take a few seconds; later loads are cached.</p>';
		} else if (!state.error && showsHolders()) {
			html += fileHolders();
		} else if (!state.error) {
			var pages = Math.max(1, Math.ceil(rows.length / state.pageSize));
			if (state.page > pages) { state.page = pages; }
			var slice = rows.slice((state.page - 1) * state.pageSize, state.page * state.pageSize);
			var fields = Object.keys(columns), span = fields.length + (tenants ? 1 : 0);
			html += '<div class="ajra-scroll"><table class="widefat striped ajra-table' + (tenants ? ' ajra-tenant-rows' : '') + '"><thead><tr>' + (tenants ? '<td class="check-column" rowspan="2"><input type="checkbox" id="ajra-pickall" aria-label="Select all shown"' + (slice.length && slice.every(function (r) { return state.picked[homeKey(r)]; }) ? ' checked' : '') + '></td>' : '') + fields.map(function (f) {
				return '<th data-sort="' + esc(f) + '">' + esc(columns[f]) + (state.sortField === f ? (state.sortDir === 'asc' ? ' ▲' : ' ▼') : '') + '</th>';
			}).join('') + '</tr><tr class="ajra-colf">' + fields.map(function (f) {
				return '<th><input type="search" data-colf="' + esc(f) + '" placeholder="' + (f === '_amount_owed' ? '1000 or more' : 'Filter') + '" aria-label="Filter ' + esc(columns[f]) + '" value="' + esc(state.colFilters[f] || '') + '"></th>';
			}).join('') + '</tr></thead><tbody>';
			if (!rows.length) {
				html += '<tr><td colspan="' + span + '">' + (state.rows.length ? 'No rows match these filters.' : 'No records.') + '</td></tr></tbody></table></div>';
			} else {
				slice.forEach(function (r, i) {
					html += '<tr data-row="' + i + '" class="' + (def.detail || def.expand ? 'ajra-click' : '') + '">' + (tenants ? '<th class="check-column"><input type="checkbox" data-pick="' + i + '" aria-label="Select ' + esc(membersOf(r).map(personName).join(' and ')) + '"' + (state.picked[homeKey(r)] ? ' checked' : '') + '></th>' : '') + fields.map(function (f) { return '<td>' + cell(def, f, r, i) + '</td>'; }).join('') + '</tr>';
					if (def.row_notes && state.noteOpen === i) {
						html += '<tr class="ajra-noterow"><td colspan="' + span + '"><textarea id="ajra-note-text" rows="2" class="large-text" placeholder="Add a note to work order #' + esc(r.wo_number || r.workorder_id) + '"></textarea> <label><input type="checkbox" id="ajra-note-private" checked> Private</label> <button type="button" class="button button-primary" data-savenote="' + i + '">Save note</button> <button type="button" class="button" data-cancelnote>Cancel</button> <span id="ajra-note-msg" style="color:#b32d2e"></span></td></tr>';
					}
					if (def.expand && state.expanded === i) { html += '<tr class="ajra-expanded"><td colspan="' + span + '">' + esc(String(r[def.expand] || '').trim() || '(no message text)') + '</td></tr>'; }
				});
				html += '</tbody></table></div>';
				html += '<div class="ajra-pager"><span>' + ((state.page - 1) * state.pageSize + 1) + '–' + Math.min(state.page * state.pageSize, rows.length) + ' of ' + rows.length + '</span><select id="ajra-size">' +
					state.schema.page_sizes.map(function (n) { return '<option value="' + n + '"' + (n === state.pageSize ? ' selected' : '') + '>' + n + ' per page</option>'; }).join('') +
					'</select><button type="button" class="button" id="ajra-prev"' + (state.page <= 1 ? ' disabled' : '') + '>Prev</button><span>' + state.page + ' / ' + pages + '</span><button type="button" class="button" id="ajra-next"' + (state.page >= pages ? ' disabled' : '') + '>Next</button></div>';
			}
			root._slice = slice;
		}
		// A redraw (ledger progress, typing) keeps the cursor in the search box or column filter, and the table where it was scrolled.
		var active = document.activeElement, find = !active || !root.contains(active) ? '' : (active.id === 'ajra-search' || active.id === 'ajra-fsearch' ? '#' + active.id : (active.hasAttribute('data-colf') ? '[data-colf="' + active.getAttribute('data-colf') + '"]' : ''));
		var typing = find ? active.selectionStart : 0, old = root.querySelector('.ajra-scroll'), left = old ? old.scrollLeft : 0;
		root.innerHTML = html;
		renderNav();
		var scroll = root.querySelector('.ajra-scroll'), box = find ? root.querySelector(find) : null;
		if (scroll) { scroll.scrollLeft = left; }
		if (box) { box.focus({ preventScroll: true }); box.setSelectionRange(typing, typing); }
	}

	// ── events ──
	root.addEventListener('click', function (e) {
		var t = e.target;
		var tab = t.closest('[data-res]');
		if (tab) { switchTo(tab.getAttribute('data-res')); return; }
		if (t.id === 'ajra-sync-now') { syncNow(); return; }
		if (t.id === 'ajra-refresh') { load(true); loadCounts(); return; }
		if (t.id === 'ajra-opendiag') { var diag = document.getElementById('ajra-diag'); diag.open = true; diag.scrollIntoView({ behavior: 'smooth' }); return; }
		var person = t.closest('[data-tenant]');
		if (person) { openTenant({ renter_id: person.getAttribute('data-tenant'), _rentec_account: person.getAttribute('data-account'), f_name: person.getAttribute('data-name') }); return; }
		var leaseView = t.closest('[data-leaseview]'), leaseType = t.closest('[data-leasetype]');
		if (leaseView) { state.leaseView = leaseView.getAttribute('data-leaseview'); render(); return; }
		if (leaseType) { state.leaseType = leaseType.getAttribute('data-leasetype'); render(); return; }
		var tile = t.closest('[data-case]');
		if (tile) {
			var pick = tile.getAttribute('data-case');
			state.caseFilter = state.caseFilter === pick ? 'all' : pick;
			showTenants(); return;
		}
		var level = t.closest('[data-flevel]'), cat = t.closest('[data-fcat]'), who = t.closest('[data-fholder]'), mark = t.closest('[data-mark]'), was = state.file;
		if (level) {
			level = level.getAttribute('data-flevel');
			pickFiles(level === 'all' ? Object.assign(fileHome(), { all: !was.all }) : Object.assign(fileHome(), { level: was.level === level && !was.holder ? '' : level })); return;
		}
		if (cat) { cat = cat.getAttribute('data-fcat'); pickFiles(Object.assign({}, was, { category: was.category === cat ? '' : cat })); return; }
		if (who) { pickFiles(Object.assign(fileHome(), { level: who.getAttribute('data-flv'), holder: who.getAttribute('data-fholder') })); return; }
		if (t.hasAttribute('data-fback')) { pickFiles(Object.assign(fileHome(), { level: was.level })); return; }
		if (t.hasAttribute('data-fall')) { state.fileAll = true; render(); return; }
		if (mark) { markFile(root._slice[Number(mark.getAttribute('data-i'))], mark.getAttribute('data-mark'), mark); return; }
		if (t.hasAttribute('data-view')) { state.view = t.getAttribute('data-view'); showTenants(); return; }
		if (t.id === 'ajra-notice') { prepareNotices(); return; }
		if (t.id === 'ajra-unpick') { state.picked = {}; render(); return; }
		if (t.id === 'ajra-prev') { state.page--; render(); return; }
		if (t.id === 'ajra-next') { state.page++; render(); return; }
		var addn = t.closest('[data-addnote]');
		if (addn) { var ni = Number(addn.getAttribute('data-addnote')); state.noteOpen = state.noteOpen === ni ? null : ni; render(); var ta = document.getElementById('ajra-note-text'); if (ta) { ta.focus(); } return; }
		if (t.closest('[data-cancelnote]')) { state.noteOpen = null; render(); return; }
		var saven = t.closest('[data-savenote]');
		if (saven) { saveNote(Number(saven.getAttribute('data-savenote'))); return; }
		var create = t.closest('[data-create]');
		if (create) { openForm(create.getAttribute('data-create')); return; }
		var th = t.closest('[data-sort]');
		if (th) {
			var f = th.getAttribute('data-sort');
			if (state.sortField === f) { state.sortDir = state.sortDir === 'asc' ? 'desc' : 'asc'; } else { state.sortField = f; state.sortDir = 'asc'; }
			state.page = 1; render(); return;
		}
		var tr = t.closest('tr[data-row]');
		if (tr) {
			var def = resDef(state.resource), row = root._slice[Number(tr.getAttribute('data-row'))];
			if (def.expand) { var i = Number(tr.getAttribute('data-row')); state.expanded = state.expanded === i ? null : i; render(); }
			else if (def.detail === 'work_order') { openWorkOrder(row); }
			else if (def.detail === 'file' && !t.closest('a')) { openFile(row); }
		}
	});
	root.addEventListener('dblclick', function (e) {
		var tr = e.target.closest('a,input') ? null : e.target.closest('tr[data-row]');
		if (tr && resDef(state.resource).detail === 'tenant') {
			var line = e.target.closest('[data-member]');
			openTenant(membersOf(root._slice[Number(tr.getAttribute('data-row'))])[line ? Number(line.getAttribute('data-member')) : 0]);
		}
	});
	root.addEventListener('change', function (e) {
		var t = e.target;
		if (t.hasAttribute('data-acct')) {
			state.selected = Array.prototype.slice.call(root.querySelectorAll('[data-acct]')).filter(function (c) { return c.checked; }).map(function (c) { return c.getAttribute('data-acct'); });
			if (state.selected.length) { load(); }
		} else if (t.hasAttribute('data-status')) {
			state.statuses[t.getAttribute('data-status')] = t.checked; load();
		} else if (t.id === 'ajra-allgroups') { state.groups = t.checked ? groupNames() : []; showTenants(); }
		else if (t.hasAttribute('data-group')) {
			var g = t.getAttribute('data-group');
			state.groups = activeGroups().filter(function (n) { return n !== g; }).concat(t.checked ? [g] : []); showTenants();
		} else if (t.id === 'ajra-active') { state.activeOnly = t.checked; showTenants(); }
		else if (t.id === 'ajra-pickall') { root._slice.forEach(function (r) { state.picked[homeKey(r)] = t.checked; }); render(); }
		else if (t.hasAttribute('data-pick')) { state.picked[homeKey(root._slice[Number(t.getAttribute('data-pick'))])] = t.checked; render(); }
		else if (t.id === 'ajra-size') { state.pageSize = Number(t.value); state.page = 1; render(); }
	});
	root.addEventListener('input', function (e) {
		if (e.target.id === 'ajra-fsearch') {
			// Searched by AJCore-RA once typing stops: it also asks Rentec for matching people whose files were not read yet.
			var typed = state.fileTyped = e.target.value;
			window.clearTimeout(state.fileTimer);
			state.fileTimer = window.setTimeout(function () { var q = typed.trim(); if (state.resource === 'files' && q !== state.fileQ && q.length !== 1 && q.length !== 2) { state.fileQ = q; load(); } }, 600);
			return;
		}
		if (e.target.id === 'ajra-search') { state.search = e.target.value; state.page = 1; render(); }
		else if (e.target.hasAttribute('data-colf')) { state.colFilters[e.target.getAttribute('data-colf')] = e.target.value; state.page = 1; render(); }
	});

	function saveNote(i) {
		var row = root._slice[i], ta = document.getElementById('ajra-note-text'), msg = document.getElementById('ajra-note-msg');
		var txt = ta ? ta.value.trim() : '';
		if (!txt || !row) { return; }
		var priv = document.getElementById('ajra-note-private').checked;
		msg.textContent = 'Saving…';
		api('/work-orders/' + row.workorder_id + '/notes', { method: 'POST', json: { account: row._rentec_account, note: txt, private: priv } }).then(function () {
			row._notes = [{ text: txt, date: new Date().toISOString(), private: priv }].concat(Array.isArray(row._notes) ? row._notes : []).slice(0, 3);
			state.noteOpen = null; render();
		}).catch(function (e) { msg.textContent = e.message; });
	}

	function switchTo(key) {
		state.resource = key; state.rows = []; state.sortField = ''; state.page = 1; state.expanded = null; state.noteOpen = null; state.picked = {}; state.colFilters = {}; state.caseFilter = 'all'; state.file = fileHome(); state.fileQ = ''; state.fileTyped = null; state.fileAll = false;
		if (resDef(key).filter === 'tenants') { loadCases(); }
		try { var u = new URL(window.location.href); u.searchParams.set('rentec_resource', key); window.history.replaceState(null, '', u.toString()); } catch (er) {}
		load();
	}

	// ── modal helpers ──
	function modal(title, bodyHtml, onReady) {
		var d = document.createElement('dialog');
		d.className = 'ajra-dialog';
		d.innerHTML = '<div class="ajra-dialog-in"><div class="ajra-dialog-head"><h2>' + esc(title) + '</h2><button type="button" class="button" data-close>Close</button></div>' + bodyHtml + '</div>';
		document.body.appendChild(d);
		d.addEventListener('close', function () { d.remove(); });
		d.addEventListener('click', function (e) { if (e.target === d || e.target.hasAttribute('data-close')) { d.close(); } });
		d.showModal();
		if (onReady) { onReady(d); }
		return d;
	}

	// ── create forms ──
	var refCache = {};
	function personName(r) { return [r.f_name, r.l_name].filter(Boolean).join(' ') || String(r.company || r.name || r.contact || ''); }
	function fetchRows(acct, resource) {
		var key = acct + ':' + resource;
		if (!refCache[key]) { refCache[key] = api('', { params: { account: acct, resource: resource } }).then(function (b) { return b.rows || []; }); }
		return refCache[key];
	}
	function loadRef(acct, ref) {
		if (ref === 'properties') { return fetchRows(acct, 'properties').then(function (rows) { return rows.map(function (r) { return [String(r.property_id), r._address || r.nickname || r.property_id]; }); }); }
		if (ref === 'tenants') { return fetchRows(acct, 'tenants').then(function (rows) { return rows.map(function (r) { return [String(r.renter_id), personName(r) || ('Tenant #' + r.renter_id)]; }); }); }
		if (ref === 'vendors') { return fetchRows(acct, 'vendors').then(function (rows) { return rows.map(function (r) { return [String(r.vendor_id), personName(r) || ('Vendor #' + r.vendor_id)]; }); }); }
		if (ref === 'banks') { return fetchRows(acct, 'banks').then(function (rows) { return rows.filter(function (r) { return !r.archived; }).map(function (r) { var t = (r.payment_types || []).join(', '); return [String(r.bank_id), (r.account_name || r.bank_name || ('Bank #' + r.bank_id)) + (t ? ' (' + t + ')' : '')]; }); }); }
		if (ref === 'owners') { return fetchRows(acct, 'owners').then(function (rows) { return rows.map(function (r) { return [String(r.owner_id), personName(r) || ('Owner #' + r.owner_id)]; }); }); }
		if (ref === 'expense_products') { return fetchRows(acct, 'accounts').then(function (rows) { var tn = { O: 'Other', E: 'Expense', L: 'Liability', A: 'Asset', Q: 'Equity' }, to = 'OELAQ'; return rows.filter(function (r) { return tn[r.type] && r.class !== 'OWNERPAY' && !r.archived; }).sort(function (a, b) { return String(a.category_id) === '0' ? -1 : String(b.category_id) === '0' ? 1 : (to.indexOf(a.type) - to.indexOf(b.type)) || String(a.name).localeCompare(String(b.name)); }).map(function (r) { return [String(r.category_id), r.name + ' (' + tn[r.type] + ')']; }); }); } // as Rentec's Post Expense: non-income accounts by type, Uncategorized (0) first; not products
		return Promise.all([fetchRows(acct, 'accounts'), fetchRows(acct, 'products')]).then(function (res) {
			var want = ref === 'income_products' ? 'I' : 'E', ids = {};
			res[0].filter(function (r) { return r.type === want; }).forEach(function (r) { ids[Number(r.account_id)] = true; });
			var prods = res[1].filter(function (r) { return !r.archived; });
			var match = prods.filter(function (r) { return ids[Number(r.account_id)]; });
			return (match.length ? match : prods).map(function (r) { return [String(r.id || '').replace(/^product:/, ''), r.name]; });
		});
	}
	function today() { return new Date().toISOString().slice(0, 10); }

	function openForm(key) {
		var form = state.schema.forms[key];
		var accounts = state.accounts.filter(function (a) { return a.configured; });
		var html = '<form class="ajra-form"><div class="ajra-error notice notice-error inline" hidden></div><div class="ajra-grid">' +
			'<label class="wide">Rentec Account<select name="__account">' + accounts.map(function (a) { return '<option value="' + esc(a.id) + '">' + esc(a.label) + '</option>'; }).join('') + '</select></label>';
		if (form.note) { html += '<p class="wide description">' + esc(form.note) + '</p>'; }
		form.fields.forEach(function (f) {
			var req = f.required ? ' required' : '';
			var def = f.default === 'today' ? today() : (f.default === true ? '' : (f.default || ''));
			if (f.type === 'checkbox') { html += '<label class="check"><input type="checkbox" name="' + esc(f.name) + '"' + (f.default === true ? ' checked' : '') + '> ' + esc(f.label) + '</label>'; return; }
			html += '<label class="' + (f.wide ? 'wide' : '') + '">' + esc(f.label) + (f.required ? ' *' : '');
			if (f.type === 'textarea') { html += '<textarea name="' + esc(f.name) + '" rows="' + (f.rows || 3) + '"' + req + '></textarea>'; }
			else if (f.type === 'select') { html += '<select name="' + esc(f.name) + '"' + req + '>' + f.options.map(function (o) { return '<option value="' + esc(o[0]) + '"' + (String(o[0]) === String(def) ? ' selected' : '') + '>' + esc(o[1]) + '</option>'; }).join('') + '</select>'; }
			else if (f.type === 'ref') { html += '<select name="' + esc(f.name) + '" data-ref="' + esc(f.ref) + '" data-only="' + esc(JSON.stringify((f.only || []).map(function (n) { return String(n).toLowerCase(); }))) + '"' + req + '><option value="">Loading…</option></select>'; }
			else { html += '<input name="' + esc(f.name) + '" type="' + esc(f.type) + '"' + (f.type === 'number' ? ' step="any"' : '') + (f.max ? ' maxlength="' + f.max + '"' : '') + ' value="' + esc(def) + '"' + req + '>'; }
			html += '</label>';
		});
		if (form.special === 'party') {
			html += '<label>For<select name="__ptype"><option value="renter_id" data-l="tenant">Tenant</option><option value="owner_id" data-l="owner">Owner</option><option value="vendor_id" data-l="vendor">Vendor</option><option value="prospect_id" data-l="prospect">Lead</option></select></label>' +
				'<label>Find by name, email or phone<span style="display:flex;gap:6px"><input type="text" name="__pq"><button type="button" class="button" data-find>Search</button></span></label><div class="wide ajra-party"></div>';
		}
		if (form.special === 'file') {
			html += '<label class="wide">File * (max 20 MB)<input type="file" name="file" required></label>' +
				'<label>Attach to<select name="__attach"><option value="">Nothing (account level)</option><option value="property_id">Property</option><option value="renter_id">Tenant</option><option value="owner_id">Owner</option><option value="vendor_id">Vendor</option><option value="workorder_id">Work order</option><option value="transaction_id">Transaction</option></select></label>' +
				'<label data-attach>Rentec ID<input type="text" name="__attach_id" inputmode="numeric"></label><label class="check wide"><input type="checkbox" name="share_owner"> Share with the property owner\'s portal</label>';
		}
		html += '</div><p class="ajra-actions"><button type="button" class="button" data-close>Cancel</button> <button type="submit" class="button button-primary">' + esc(form.submit) + '</button></p></form>';
		modal(form.title, html, function (d) {
			var f = d.querySelector('form'), party = null;
			function fillRefs() {
				var acct = f.elements.__account.value;
				d.querySelectorAll('select[data-ref]').forEach(function (sel) {
					sel.innerHTML = '<option value="">Loading…</option>';
					var only = JSON.parse(sel.getAttribute('data-only') || '[]'); // schema `only`: offer just these labels, in order
					loadRef(acct, sel.getAttribute('data-ref')).then(function (opts) {
						if (only.length) { opts = only.flatMap(function (n) { return opts.filter(function (o) { return String(o[1]).replace(/ \((Other|Expense|Liability|Asset|Equity)\)$/, '').toLowerCase() === n; }); }); }
						sel.innerHTML = '<option value="">—</option>' + opts.map(function (o) { return '<option value="' + esc(o[0]) + '">' + esc(o[1]) + '</option>'; }).join('');
					}).catch(function () { sel.innerHTML = '<option value="">—</option>'; });
				});
			}
			fillRefs();
			f.elements.__account.addEventListener('change', function () { party = null; fillRefs(); });
			if (form.special === 'file') {
				var refOf = { property_id: 'properties', renter_id: 'tenants', owner_id: 'owners', vendor_id: 'vendors' }, opened = state.resource === 'files' && state.file.holder ? state.file.holder.split('|') : null;
				// By name where there is a list; work orders and transactions by Rentec's number.
				var fillAttach = function (id) {
					var field = f.elements.__attach.value, box = f.querySelector('[data-attach]'), ref = refOf[field];
					box.innerHTML = ref ? 'Name *<select name="__attach_id" required><option value="">Loading…</option></select>' : 'Rentec ID' + (field ? ' *' : '') + '<input type="text" name="__attach_id" inputmode="numeric"' + (field ? ' required' : ' disabled') + '>';
					if (!ref) { return; }
					var sel = box.querySelector('select');
					loadRef(f.elements.__account.value, ref).then(function (opts) {
						sel.innerHTML = '<option value="">—</option>' + opts.sort(function (a, b) { return String(a[1]).localeCompare(String(b[1])); }).map(function (o) { return '<option value="' + esc(o[0]) + '"' + (String(o[0]) === String(id) ? ' selected' : '') + '>' + esc(o[1]) + '</option>'; }).join('');
					}).catch(function (er) { fail(er.message); });
				};
				if (opened) { f.elements.__account.value = opened[0]; f.elements.__attach.value = opened[1].split(':')[0]; }
				fillAttach(opened ? opened[1].split(':')[1] : '');
				f.elements.__attach.addEventListener('change', function () { fillAttach(''); });
				f.elements.__account.addEventListener('change', function () { fillAttach(''); });
			}
			function fail(msg) { var er = f.querySelector('.ajra-error'); er.hidden = false; er.innerHTML = '<p>' + esc(msg) + '</p>'; }
			var find = f.querySelector('[data-find]');
			if (find) {
				find.addEventListener('click', function () {
					var box = f.querySelector('.ajra-party'), opt = f.elements.__ptype.selectedOptions[0];
					box.textContent = 'Searching…';
					api('/lookup', { params: { account: f.elements.__account.value, type: opt.getAttribute('data-l'), q: f.elements.__pq.value } }).then(function (b) {
						box.innerHTML = '';
						(b.rows || []).forEach(function (r) {
							var id = r[f.elements.__ptype.value]; if (!id) { return; }
							var btn = document.createElement('button'); btn.type = 'button'; btn.className = 'button'; btn.style.margin = '2px';
							btn.textContent = (personName(r) || '(no name)') + (r.email ? ' · ' + r.email : '');
							btn.addEventListener('click', function () { party = { field: f.elements.__ptype.value, id: id }; box.innerHTML = '<strong>To: ' + esc(btn.textContent) + '</strong>'; });
							box.appendChild(btn);
						});
						if (!box.children.length) { box.textContent = 'No match.'; }
					}).catch(function (er) { box.textContent = er.message; });
				});
			}
			f.addEventListener('submit', function (e) {
				e.preventDefault();
				var btn = f.querySelector('[type=submit]'); btn.disabled = true;
				var done = function () { d.close(); refCache = {}; load(true); loadCounts(); };
				var oops = function (er) { btn.disabled = false; fail(er.message); };
				if (form.special === 'file') {
					var fd = new FormData();
					fd.set('account', f.elements.__account.value); fd.set('file', f.elements.file.files[0]);
					if (f.elements.__attach.value && f.elements.__attach_id.value.trim()) { fd.set(f.elements.__attach.value, f.elements.__attach_id.value.trim()); }
					if (f.elements.share_owner.checked) { fd.set('share_owner', 'true'); }
					api('/' + form.post, { method: 'POST', form: fd }).then(done).catch(oops);
					return;
				}
				var data = { account: f.elements.__account.value };
				form.fields.forEach(function (fl) { var el = f.elements[fl.name]; data[fl.name] = fl.type === 'checkbox' ? el.checked : el.value; });
				if (form.special === 'party') { if (!party) { oops(new Error('Choose who the message is for.')); return; } data[party.field] = Number(party.id); }
				api('/' + form.post, { method: 'POST', json: data }).then(done).catch(oops);
			});
		});
	}

	// ── details ──
	function label(k) { return k.replace(/_/g, ' ').replace(/\b\w/g, function (c) { return c.toUpperCase(); }); }
	function dl(obj, skip) {
		return '<dl class="ajra-dl">' + Object.keys(obj).filter(function (k) { return k.charAt(0) !== '_' && (skip || []).indexOf(k) < 0; }).map(function (k) {
			return '<div><dt>' + esc(label(k)) + '</dt><dd>' + esc(fmt(k, obj[k])) + '</dd></div>';
		}).join('') + '</dl>';
	}
	function openWorkOrder(row) {
		var acct = row._rentec_account, id = row.workorder_id;
		if (!id) { return; }
		var d = modal('Work Order #' + (row.wo_number || id), '<p class="description">Loading…</p>');
		api('/work-orders/' + id, { params: { account: acct } }).then(function (b) {
			var wo = b.work_order || {}, notes = Array.isArray(wo.notes) ? wo.notes : [], files = b.files || [];
			var inner = d.querySelector('.ajra-dialog-in');
			var person = function (p) { return p && Object.keys(p).length ? (personName(p) || '—') : '—'; };
			var addr = b.property && b.property.address ? [b.property.address, [b.property.city, b.property.state, b.property.zip].filter(Boolean).join(', ')].join(', ') : '—';
			inner.insertAdjacentHTML('beforeend',
				'<p><strong>' + esc(wo.short_desc || '') + '</strong></p>' +
				'<dl class="ajra-dl"><div><dt>Property</dt><dd>' + esc(addr) + '</dd></div><div><dt>Renter</dt><dd>' + esc(person(b.renter)) + '</dd></div><div><dt>Contact renter</dt><dd>' + esc(person(b.contact_renter)) + '</dd></div><div><dt>Vendor</dt><dd>' + esc(person(b.vendor)) + '</dd></div></dl>' +
				dl(wo, ['notes']) +
				'<h3>Attachments</h3><div class="ajra-files">' + (files.length ? files.map(function (fl) {
					var u = fl.download_url || fl.file_url || fl.url || fl.link || '';
					return '<div class="ajra-file"><span>' + esc(fl.filename || fl.name || 'Attachment') + '</span>' + (u ? ' <a class="button" target="_blank" rel="noopener" href="' + esc(u) + '">Open</a>' : '') + '</div>';
				}).join('') : '<p class="description">No attachments.</p>') + '</div>' +
				'<p><input type="file" id="ajra-wo-file" accept="image/jpeg,image/png,image/gif,image/webp"> <button type="button" class="button" id="ajra-wo-upload">Upload image</button></p>' +
				'<h3>Notes</h3><div id="ajra-notes">' + (notes.length ? notes.map(function (n) { return '<div class="ajra-note"><p>' + esc(n.note || n.text || '') + '</p><small>' + esc(n.created || '') + (n.private ? ' · Private' : ' · Shared') + '</small></div>'; }).join('') : '<p class="description">No notes.</p>') + '</div>' +
				'<p><textarea id="ajra-wo-note" rows="3" class="large-text" placeholder="Add a note"></textarea></p><p><label><input type="checkbox" id="ajra-wo-private" checked> Private</label> <button type="button" class="button button-primary" id="ajra-wo-addnote">Add note</button> <span id="ajra-wo-msg"></span></p>');
			inner.querySelector('#ajra-wo-addnote').addEventListener('click', function () {
				var txt = inner.querySelector('#ajra-wo-note').value.trim(); if (!txt) { return; }
				api('/work-orders/' + id + '/notes', { method: 'POST', json: { account: acct, note: txt, private: inner.querySelector('#ajra-wo-private').checked } }).then(function () {
					inner.querySelector('#ajra-notes').insertAdjacentHTML('afterbegin', '<div class="ajra-note"><p>' + esc(txt) + '</p><small>just now</small></div>');
					inner.querySelector('#ajra-wo-note').value = '';
				}).catch(function (er) { inner.querySelector('#ajra-wo-msg').textContent = er.message; });
			});
			inner.querySelector('#ajra-wo-upload').addEventListener('click', function () {
				var file = inner.querySelector('#ajra-wo-file').files[0]; if (!file) { return; }
				var fd = new FormData(); fd.set('account', acct); fd.set('file', file);
				inner.querySelector('#ajra-wo-msg').textContent = 'Uploading…';
				api('/work-orders/' + id + '/attachments', { method: 'POST', form: fd }).then(function () { inner.querySelector('#ajra-wo-msg').textContent = 'Uploaded.'; })
					.catch(function (er) { inner.querySelector('#ajra-wo-msg').textContent = er.message; });
			});
			d.querySelector('p.description').remove();
		}).catch(function (er) { d.querySelector('p.description').textContent = er.message; });
	}
	function openTenant(row) {
		var d = modal(personName(row) || 'Tenant', '<p class="description">Loading…</p>');
		api('/tenants/' + row.renter_id, { params: { account: row._rentec_account } }).then(function (b) {
			var t = b.tenant || {}, props = Array.isArray(t.properties) ? t.properties : [];
			d.querySelector('.ajra-dialog-in').insertAdjacentHTML('beforeend', dl(t, ['properties', 'notes', 'subtenants']) + '<h3>Properties &amp; lease details</h3>' + (props.length ? props.map(function (p) { return dl(p); }).join('<hr>') : '<p class="description">No linked properties were returned.</p>'));
			d.querySelector('p.description').remove();
		}).catch(function (er) { d.querySelector('p.description').textContent = er.message; });
	}

	// ── boot ──
	var initial = (new URLSearchParams(window.location.search)).get('rentec_resource');
	api('/schema').then(function (schema) {
		state.schema = schema;
		// AJOps has Leases as a page of its own, so the shared definition does not list it.
		var after = schema.resources.map(function (r) { return r.key; }).indexOf('tenants') + 1;
		if (cfg.leases) { schema.resources.splice(after || schema.resources.length, 0, { key: 'leases', label: 'Leases', columns: {}, badge: { key: 'leases', title: 'Ending soon or past' } }); }
		schema.work_order_statuses.forEach(function (s) { state.statuses[s[0]] = s[0] !== 'Closed'; });
		state.resource = initial && resDef(initial) ? initial : 'work_orders';
		state.selected = [];
		render();
		loadCounts();
		loadSyncStatus();
		window.setInterval(loadSyncStatus, 60000);
		if (resDef(state.resource).filter === 'tenants') { loadCases(); }
		document.addEventListener('visibilitychange', function () { if (!document.hidden && resDef(state.resource).filter === 'tenants') { loadCases(); } });
		if (state.resource === 'leases') { load(); return; }
		// First fetch discovers the configured accounts, then widens to all of them (as AJOps does).
		var def = resDef(state.resource), params = { account: '1', resource: def.fetch };
		if (state.resource === 'work_orders') { params.statuses = Object.keys(state.statuses).filter(function (k) { return state.statuses[k]; }).join(','); }
		state.loading = true; render();
		var turn = load.turn = (load.turn || 0) + 1;
		api('', { params: params }).then(function (first) {
			if (turn !== load.turn) { return; }
			state.accounts = first.accounts || [];
			state.configured = state.accounts.filter(function (a) { return a.configured; }).map(function (a) { return a.id; });
			state.selected = state.configured.length ? state.configured : ['1'];
			if (state.configured.length > 1) { return load(); }
			state.rows = (first.rows || []).map(function (r) { r._rentec_account = first.account; return r; });
			state.total = first.total || 0; state.loading = false; render();
		}).catch(function (e) { state.loading = false; state.error = e.message; render(); });
	}).catch(function (e) { root.innerHTML = '<div class="notice notice-error inline"><p>' + esc(e.message) + '</p></div>'; });
})();
