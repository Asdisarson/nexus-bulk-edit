/* Nexus Bulk Edit: shared state, server calls and small helpers. */
(function () {
	'use strict';

	const boot = window.NBE_BOOT || {};
	const NBE = (window.NBE = { boot });

	/* ---------- DOM helper ---------- */

	NBE.h = function h(tag, attrs, ...children) {
		const el = document.createElement(tag);
		for (const [key, value] of Object.entries(attrs || {})) {
			if (value === null || value === undefined || value === false) continue;
			// Never a route for markup: these are set from fixed code only, and this keeps it that way.
			if (key === 'innerHTML' || key === 'outerHTML' || key === 'srcdoc') continue;
			if (key === 'class') el.className = value;
			else if (key === 'style' && typeof value === 'object') Object.assign(el.style, value);
			else if (key.startsWith('on') && typeof value === 'function') el.addEventListener(key.slice(2), value);
			else if (key === 'dataset') Object.assign(el.dataset, value);
			else if (key in el && key !== 'list') el[key] = value;
			else el.setAttribute(key, value === true ? '' : value);
		}
		for (const child of children.flat(Infinity)) {
			if (child === null || child === undefined || child === false) continue;
			el.append(child.nodeType ? child : document.createTextNode(String(child)));
		}
		return el;
	};

	/* ---------- events ---------- */

	const listeners = {};
	NBE.on = (name, fn) => (listeners[name] = listeners[name] || []).push(fn);
	NBE.emit = (name, payload) => (listeners[name] || []).forEach((fn) => fn(payload));

	/* ---------- server ---------- */

	// WordPress sends a fresh nonce with its heartbeat once the page's own is half way to expiring.
	if (window.jQuery) {
		window.jQuery(document).on('heartbeat-tick', (event, tick) => {
			if (tick && tick.rest_nonce) boot.nonce = tick.rest_nonce;
		});
	}

	async function freshNonce() {
		const response = await fetch(boot.ajaxUrl + '?action=rest-nonce', { credentials: 'same-origin' });
		const text = response.ok ? (await response.text()).trim() : '';
		if (!/^[a-f0-9]{6,}$/i.test(text)) return false;
		boot.nonce = text;
		return true;
	}

	NBE.api = async function api(path, method = 'GET', body, retried) {
		const response = await fetch(boot.rest + path, {
			method,
			credentials: 'same-origin',
			headers: { 'X-WP-Nonce': boot.nonce, 'Content-Type': 'application/json' },
			body: body === undefined ? undefined : JSON.stringify(body),
		});
		// A page left open overnight has an expired nonce: get a new one and try once more, so no edits are lost.
		if (response.status === 403 && !retried) {
			const failure = await response.clone().json().catch(() => null);
			if (failure && failure.code === 'rest_cookie_invalid_nonce' && (await freshNonce())) {
				return api(path, method, body, true);
			}
		}
		let data = null;
		try {
			data = await response.json();
		} catch (e) {
			/* handled below */
		}
		if (!response.ok) {
			throw new Error((data && data.message) || 'The server returned an error (' + response.status + ').');
		}
		return data;
	};

	/* ---------- schema ---------- */

	NBE.columns = boot.columns || [];
	NBE.col = {};
	NBE.columns.forEach((col) => (NBE.col[col.key] = col));

	NBE.labels = {};
	NBE.setOptions = function setOptions(options) {
		boot.options = options;
		NBE.labels = {};
		for (const [name, pairs] of Object.entries(options || {})) {
			const map = new Map();
			pairs.forEach(([value, label]) => map.set(String(value), label));
			NBE.labels[name] = map;
		}
	};
	NBE.setOptions(boot.options);

	NBE.optionsFor = (col) => (col.options && boot.options[col.options]) || [];

	// Very long choice lists are not in the page's start-up data; they are fetched the first time they are needed.
	const lazy = new Set(boot.lazyOptions || []);
	const fetching = new Map();
	NBE.optionsPending = (col) => !!col.options && lazy.has(col.options);
	NBE.ensureOptions = function ensureOptions(col) {
		const name = col && col.options;
		if (!name || !lazy.has(name)) return Promise.resolve();
		if (!fetching.has(name)) {
			fetching.set(
				name,
				NBE.api('/options?name=' + encodeURIComponent(name))
					.then((result) => {
						boot.options[name] = result.options;
						const map = new Map();
						result.options.forEach(([value, label]) => map.set(String(value), label));
						NBE.labels[name] = map;
						lazy.delete(name);
						NBE.emit('options', name);
					})
					.finally(() => fetching.delete(name))
			);
		}
		return fetching.get(name);
	};
	NBE.label = (col, value) => {
		const map = col.options && NBE.labels[col.options];
		return (map && map.get(String(value))) || String(value);
	};

	/* ---------- data ---------- */

	const data = (NBE.data = {
		ids: [],
		parents: [],
		index: new Map(), // id -> position in ids
		rows: new Map(), // id -> row from the server
		images: {},
		unchecked: new Set(),
		answered: new Set(), // chunk numbers the server has answered for the current list
		dirty: new Map(), // id -> { field: value }
		undo: [],
		redo: [],
		products: 0,
		variations: 0,
	});

	NBE.same = function same(a, b) {
		if (Array.isArray(a) || Array.isArray(b)) {
			if (!Array.isArray(a) || !Array.isArray(b) || a.length !== b.length) return false;
			const x = a.map(String).sort();
			const y = b.map(String).sort();
			return x.every((value, i) => value === y[i]);
		}
		return String(a ?? '') === String(b ?? '');
	};

	NBE.setResult = function setResult(result) {
		data.ids = result.ids;
		data.parents = result.parents;
		data.products = result.products;
		data.variations = result.variations;
		data.index = new Map();
		data.ids.forEach((id, i) => data.index.set(id, i));
		data.rows = new Map();
		data.answered = new Set();
		data.generation++;
		if (result.first) {
			// The first screenful arrived with the list.
			(result.first.rows || []).forEach((row) => data.rows.set(row.id, row));
			Object.assign(data.images, result.first.images || {});
			addLabels(result.first.labels);
			data.answered.add(0);
		}
		data.unchecked = new Set();
		// Unsaved edits survive a new search only for rows that are still listed.
		for (const id of [...data.dirty.keys()]) {
			if (!data.index.has(id)) data.dirty.delete(id);
		}
		data.undo = [];
		data.redo = [];
		NBE.emit('result');
		NBE.emit('dirty');
	};

	/** Names for the few choices a batch of rows uses from a long list that has not been fetched. */
	function addLabels(labels) {
		for (const [name, pairs] of Object.entries(labels || {})) {
			if (!lazy.has(name)) continue; // the whole list is already here
			const map = NBE.labels[name] || (NBE.labels[name] = new Map());
			for (const [value, label] of Object.entries(pairs)) map.set(String(value), label);
		}
	}

	NBE.addRows = function addRows(payload) {
		addLabels(payload.labels);
		(payload.rows || []).forEach((row) => data.rows.set(row.id, row));
		Object.assign(data.images, payload.images || {});
	};

	NBE.value = function value(id, key) {
		const changed = data.dirty.get(id);
		if (changed && key in changed) return changed[key];
		const row = data.rows.get(id);
		return row ? row.v[key] : undefined;
	};

	NBE.isDirty = (id, key) => {
		const changed = data.dirty.get(id);
		return !!changed && key in changed;
	};

	NBE.dirtyCount = function dirtyCount() {
		let count = 0;
		data.dirty.forEach((fields) => (count += Object.keys(fields).length));
		return count;
	};

	/** Whether this column may be edited on this row. */
	NBE.editable = function editable(row, col) {
		if (!row || col.readonly) return false;
		const isVariation = row.parent !== 0;
		if (col.scope === 'parent' && isVariation) return false;
		if (col.scope === 'variation' && !isVariation) return false;
		if (col.scope === 'parent_variation' && !isVariation && boot.variableTypes.includes(row.ptype)) return false;
		if ((col.key === 'product_url' || col.key === 'button_text') && row.ptype !== 'external') return false;
		// Visibility and default only make sense for an attribute the product has.
		if (col.key.startsWith('attr_vis:') || col.key.startsWith('def_attr:')) {
			const values = NBE.value(row.id, 'attr:' + col.key.slice(col.key.indexOf(':') + 1));
			if (!values || !values.length) return false;
		}
		return true;
	};

	/**
	 * Sets or clears an unsaved value. `base` is the saved value as it was when the edit
	 * was made; it is used when the row is not in memory (after a view change dropped it),
	 * so undo and redo still work on rows that are off screen.
	 */
	function write(id, key, value, base) {
		const row = data.rows.get(id);
		const saved = row && key in row.v ? row.v[key] : base;
		let changed = data.dirty.get(id);
		if (NBE.same(saved, value)) {
			if (changed) {
				delete changed[key];
				if (!Object.keys(changed).length) data.dirty.delete(id);
			}
		} else {
			if (!changed) data.dirty.set(id, (changed = {}));
			changed[key] = value;
		}
	}

	/**
	 * Applies a list of edits as one undo step.
	 * @param {Array<{id:number,key:string,value:*}>} edits
	 */
	NBE.edit = function edit(edits) {
		const step = [];
		for (const { id, key, value } of edits) {
			const row = data.rows.get(id);
			// A cell whose saved value is not loaded cannot be compared, so it is never edited blind.
			if (!row || !(key in row.v)) continue;
			const from = NBE.value(id, key);
			if (NBE.same(from, value)) continue;
			step.push({ id, key, from, to: value, base: row.v[key] });
			write(id, key, value, row.v[key]);
		}
		if (step.length) {
			data.undo.push(step);
			data.redo = [];
			NBE.emit('dirty', step.map((s) => s.id));
		}
		return step.length;
	};

	NBE.undo = function undo() {
		const step = data.undo.pop();
		if (!step) return;
		for (let i = step.length - 1; i >= 0; i--) write(step[i].id, step[i].key, step[i].from, step[i].base);
		data.redo.push(step);
		NBE.emit('dirty', step.map((s) => s.id));
	};

	NBE.redo = function redo() {
		const step = data.redo.pop();
		if (!step) return;
		step.forEach((s) => write(s.id, s.key, s.to, s.base));
		data.undo.push(step);
		NBE.emit('dirty', step.map((s) => s.id));
	};

	NBE.discard = function discard() {
		data.dirty = new Map();
		data.undo = [];
		data.redo = [];
		NBE.emit('dirty');
	};

	/* ---------- loading rows ---------- */

	const pending = new Map(); // chunk number -> promise
	NBE.chunkSize = (boot.limits && boot.limits.rows) || 200;

	/**
	 * The columns to fetch: what the grid shows, plus the few that rules depend on
	 * (prices for the sale-price check, an attribute's values for its visibility and default cells).
	 */
	let need = null; // what the current view shows
	let have = null; // what the rows in memory were fetched with
	data.generation = 0; // goes up whenever the rows in memory are dropped
	NBE.fields = () => have;
	NBE.setFields = function setFields(visibleKeys) {
		const next = new Set(visibleKeys.concat(['name', 'regular_price', 'sale_price']).filter((key) => NBE.col[key]));
		visibleKeys.forEach((key) => {
			if (key.startsWith('attr_vis:') || key.startsWith('def_attr:')) {
				const base = 'attr:' + key.slice(key.indexOf(':') + 1);
				if (NBE.col[base]) next.add(base);
			}
		});
		need = [...next];
		if (have !== null && need.every((key) => have.includes(key))) return false;
		// The view shows something the rows in memory do not carry: fetch again. Unsaved edits are kept.
		have = need;
		data.generation++;
		data.rows = new Map();
		data.answered = new Set();
		pending.clear();
		return true;
	};
	/** A new search replaces every row anyway, so it asks for exactly what the view shows. */
	NBE.freshFields = function freshFields() {
		if (need) have = need;
		return have;
	};

	NBE.loadChunk = function loadChunk(chunk) {
		if (pending.has(chunk)) return pending.get(chunk);
		const ids = data.ids.slice(chunk * NBE.chunkSize, (chunk + 1) * NBE.chunkSize);
		const token = data.ids;
		const generation = data.generation;
		const promise = NBE.api('/rows', 'POST', { ids, fields: NBE.fields() })
			.then((payload) => {
				// A newer search or a view change may have happened while this was in flight;
				// its rows would carry the wrong list or the wrong columns.
				if (token === data.ids && generation === data.generation) {
					NBE.addRows(payload);
					data.answered.add(chunk);
					NBE.emit('rows', chunk);
				}
			})
			.finally(() => {
				if (pending.get(chunk) === promise) pending.delete(chunk);
			});
		pending.set(chunk, promise);
		return promise;
	};
	NBE.on('result', () => pending.clear());

	/** Makes sure every listed row is loaded; used before a bulk edit touches them. */
	NBE.loadAll = async function loadAll(ids, onProgress) {
		const chunks = new Set();
		ids.forEach((id) => {
			const chunk = Math.floor(data.index.get(id) / NBE.chunkSize);
			if (!data.rows.has(id) && !data.answered.has(chunk)) chunks.add(chunk);
		});
		let done = 0;
		const queue = [...chunks];
		const worker = async () => {
			while (queue.length) {
				await NBE.loadChunk(queue.shift());
				done++;
				if (onProgress) onProgress(done, chunks.size);
			}
		};
		await Promise.all([worker(), worker(), worker()]);
	};

	NBE.checkedIds = () => data.ids.filter((id) => !data.unchecked.has(id));

	/* ---------- numbers and text ---------- */

	NBE.num = function num(value) {
		if (value === null || value === undefined) return NaN;
		const text = String(value).trim().replace(',', '.');
		return text === '' ? NaN : Number(text);
	};

	NBE.fmt = function fmt(number, decimals) {
		if (!isFinite(number)) return '';
		const fixed = number.toFixed(decimals === undefined ? 6 : decimals);
		return decimals === undefined && fixed.includes('.') ? fixed.replace(/\.?0+$/, '') : fixed;
	};

	/** "1 row" / "2 rows" */
	NBE.count = (n, word) => n + ' ' + word + (n === 1 ? '' : 's');

	NBE.plain = function plain(html) {
		const text = String(html ?? '');
		if (!text.includes('<') && !text.includes('&')) return text;
		const doc = new DOMParser().parseFromString(text, 'text/html');
		return doc.body.textContent || '';
	};
})();
