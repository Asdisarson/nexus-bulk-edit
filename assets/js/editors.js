/* Nexus Bulk Edit: the editor that opens on a cell, and the "edit all checked" dialogs. */
(function () {
	'use strict';
	const NBE = window.NBE;
	const h = NBE.h;
	const boot = NBE.boot;
	const data = NBE.data;

	/* ---------- shared rules ---------- */

	/** The choices a select column offers on one row. */
	function choicesFor(col, row) {
		let pairs = NBE.optionsFor(col);
		const isVariation = !!row.parent;
		if (col.key === 'status' && isVariation) {
			pairs = pairs.filter(([value]) => ['publish', 'private', 'trash', boot.deleteValue].includes(value));
		}
		if (col.key === 'tax_class' && !isVariation) {
			pairs = pairs.filter(([value]) => value !== 'parent');
		}
		if (col.key.startsWith('var_attr:')) pairs = [['', 'Any']].concat(pairs);
		if (col.key.startsWith('def_attr:')) pairs = [['', 'No default']].concat(pairs);
		return pairs;
	}

	/** Returns an error message, or '' when the value may be stored. */
	function problem(col, id, value) {
		if (col.type === 'number' || col.type === 'currency') {
			if (String(value).trim() !== '' && !/^-?\d*(?:[.,]\d+)?$/.test(String(value).trim())) return 'Enter a number, digits only.';
			if (String(value).trim() !== '' && !isFinite(NBE.num(value))) return 'Enter a number.';
		}
		if (col.key === 'sale_price' && String(value).trim() !== '') {
			const regular = NBE.num(NBE.value(id, 'regular_price'));
			if (isFinite(regular) && NBE.num(value) > regular) return 'The sale price cannot be higher than the regular price.';
		}
		if (col.key === 'regular_price' && String(value).trim() !== '') {
			const sale = NBE.num(NBE.value(id, 'sale_price'));
			if (isFinite(sale) && sale > NBE.num(value)) return 'The regular price cannot be lower than the sale price.';
		}
		return '';
	}

	const normal = (col, value) => {
		if (col.type === 'number' || col.type === 'currency') {
			const text = String(value).trim().replace(',', '.');
			return text;
		}
		return value;
	};

	/* ---------- inline editor ---------- */

	let open = null; // { close(commit) }

	function closeOpen(commit) {
		if (open) open.close(commit);
	}

	function nextCell(index, key, dCol, dRow) {
		const cols = NBE.grid.visible();
		let c = cols.findIndex((col) => col.key === key);
		let r = index;
		for (let guard = 0; guard < 5000; guard++) {
			if (dCol) {
				c += dCol;
				if (c >= cols.length) { c = 0; r++; }
				if (c < 0) { c = cols.length - 1; r--; }
			} else {
				r += dRow;
			}
			if (r < 0 || r >= data.ids.length) return null;
			const row = data.rows.get(data.ids[r]);
			if (!row) return dCol ? null : { index: r, col: cols[c] }; // not loaded yet: reveal() loads it
			if (NBE.editable(row, cols[c]) && !['checkbox', 'image', 'images'].includes(cols[c].type)) return { index: r, col: cols[c] };
		}
		return null;
	}

	async function go(target) {
		if (!target) return;
		try {
			await NBE.ensureOptions(target.col);
		} catch (e) {
			NBE.emit('error', e);
			return;
		}
		await NBE.grid.reveal(target.index, target.col.key);
		const row = data.rows.get(data.ids[target.index]);
		if (row && NBE.editable(row, target.col)) openEditor(target.index, target.col);
	}

	function openEditor(index, col) {
		closeOpen(true);
		closeOpen(false); // still open means its value was refused: drop it
		const id = data.ids[index];
		const row = data.rows.get(id);
		if (!row || !(col.key in row.v)) return;
		// Never open on a choice list that has not arrived: an empty list would read as "nothing chosen".
		if (NBE.optionsPending(col)) {
			NBE.ensureOptions(col).then(() => openEditor(index, col), (e) => NBE.emit('error', e));
			return;
		}
		const current = NBE.value(id, col.key);
		const original = row.v[col.key];

		if (col.type === 'image' || col.type === 'images') {
			imageEditor(id, col, current);
			return;
		}

		const rect = NBE.grid.rect(index, col.key);
		const error = h('div', { class: 'nbe-editor-error', role: 'alert' });
		let read;
		let field;

		if (col.type === 'select') {
			field = h('select', {}, choicesFor(col, row).map(([value, label]) => h('option', { value: String(value), selected: String(value) === String(current) }, label)));
			if (![...field.options].some((o) => o.selected) && current !== undefined && current !== '') {
				field.prepend(h('option', { value: String(current), selected: true }, String(current)));
			}
			read = () => field.value;
			field.addEventListener('change', () => finish(true));
		} else if (col.type === 'multiselect') {
			const list = NBE.choiceList(NBE.optionsFor(col), current || []);
			field = list.el;
			read = () => list.get();
			setTimeout(list.focus);
		} else if (col.type === 'textarea') {
			field = h('textarea', { rows: 8, value: current || '' });
			read = () => field.value;
		} else {
			field = h('input', {
				type: col.type === 'date' ? 'date' : 'text',
				value: current ?? '',
				inputMode: col.type === 'number' || col.type === 'currency' ? 'decimal' : null,
				placeholder: col.type === 'datetime' ? 'YYYY-MM-DD HH:MM:SS' : null,
			});
			read = () => field.value;
		}

		const self = {};
		const finish = (commit, then) => {
			if (open !== self) return;
			if (commit) {
				const value = normal(col, read());
				const message = problem(col, id, value);
				if (message) {
					error.textContent = message;
					return;
				}
				open = null;
				box.remove();
				NBE.edit([{ id, key: col.key, value }]);
			} else {
				open = null;
				box.remove();
			}
			document.removeEventListener('mousedown', outside, true);
			if (then) then();
		};

		const fits = col.type !== 'textarea' && col.type !== 'multiselect';
		// Where the tick and cross go, so the editor never leaves its cell:
		// beside the input when there is room, small ones in a narrow cell, and none where they
		// would crowd it out (a choice commits when picked; Enter, Tab or a click away accept, Esc cancels).
		const mode = col.type === 'select' || (col.type === 'date' && rect.width < 190) || rect.width < 96 ? 'nbe-editor-bare' : rect.width >= 190 ? 'nbe-editor-inside' : 'nbe-editor-inside nbe-editor-tight';
		const button = (label, title, action, kind) => h('button', { type: 'button', class: 'button nbe-editor-button' + (kind ? ' nbe-editor-' + kind : ''), title, 'aria-label': title, onclick: action }, label);
		const box = h(
			'div',
			{
				// A one-line editor sits exactly on its own cell; only the long-text and multi-choice editors open as a panel.
				class: 'nbe-editor nbe-editor-' + col.type + (row.parent ? ' nbe-editor-on-variation' : '') + (fits ? ' nbe-editor-fit ' + mode : ''),
				style: fits
					? { left: rect.left + 'px', top: rect.top + 'px', width: rect.width + 'px', height: rect.height + 'px' }
					: { left: rect.left + 'px', top: rect.top + 'px', minWidth: rect.width + 'px', minHeight: rect.height + 'px' },
				onkeydown: (e) => {
					if (e.key === 'Escape') {
						e.preventDefault();
						e.stopPropagation();
						finish(false);
					} else if (e.key === 'Tab') {
						e.preventDefault();
						finish(true, () => go(nextCell(index, col.key, e.shiftKey ? -1 : 1, 0)));
					} else if (e.key === 'Enter' && (col.type !== 'textarea' || e.metaKey || e.ctrlKey) && e.target.type !== 'checkbox' && e.target.type !== 'search') {
						e.preventDefault();
						finish(true, () => go(nextCell(index, col.key, 0, e.shiftKey ? -1 : 1)));
					}
				},
			},
			field,
			h(
				'div',
				{ class: 'nbe-editor-buttons' },
				button(h('i', { class: 'fa fa-check', 'aria-hidden': 'true' }), 'Accept', () => finish(true), 'ok'),
				button(h('i', { class: 'fa fa-times', 'aria-hidden': 'true' }), 'Cancel', () => finish(false), 'cancel'),
				NBE.same(current, original)
					? null
					: button('↺', 'Back to the saved value', () => {
							if (open !== self) return;
							open = null;
							box.remove();
							document.removeEventListener('mousedown', outside, true);
							NBE.edit([{ id, key: col.key, value: original }]);
					  })
			),
			error
		);
		const outside = (e) => {
			if (!box.contains(e.target) && !e.target.closest('.nbe-popover')) finish(true);
		};
		NBE.grid.body().append(box);
		// Keep the whole editor inside the visible part of the grid.
		const gridEl = NBE.grid.el();
		const maxLeft = gridEl.scrollLeft + gridEl.clientWidth - box.offsetWidth - 6;
		if (!fits && rect.left > maxLeft) box.style.left = Math.max(gridEl.scrollLeft, maxLeft) + 'px';
		const maxTop = gridEl.scrollTop + gridEl.clientHeight - box.offsetHeight - NBE.grid.ROW - 6;
		if (!fits && rect.top > maxTop) box.style.top = Math.max(gridEl.scrollTop, maxTop) + 'px';
		// On the last rows there is no room underneath, so the buttons go above the cell instead.
		// A message (a refused value) drops below the cell, or above it on the last rows.
		if (fits && rect.top + rect.height + 40 > gridEl.scrollTop + gridEl.clientHeight) box.classList.add('nbe-editor-up');
		self.close = (commit) => finish(commit);
		open = self;
		setTimeout(() => document.addEventListener('mousedown', outside, true));
		if (field.focus && col.type !== 'multiselect') {
			field.focus();
			if (field.select && col.type !== 'date') field.select();
		}
	}

	function imageEditor(id, col, current) {
		const multiple = col.type === 'images';
		NBE.dialog({
			title: col.label,
			body: h('p', {}, multiple ? 'Choose the gallery images for this product, or remove them all.' : 'Choose an image for this row, or remove it.'),
			buttons: [
				{ label: 'Cancel' },
				{ label: multiple ? 'Remove all' : 'Remove image', action: () => { NBE.edit([{ id, key: col.key, value: '' }]); } },
				{
					label: 'Choose…',
					primary: true,
					action: async () => {
						const ids = await NBE.pickMedia(multiple);
						if (ids) NBE.edit([{ id, key: col.key, value: multiple ? ids.join(',') : ids[0] || '' }]);
					},
				},
			],
		});
	}

	NBE.on('cell', ({ index, col }) => openEditor(index, col));
	NBE.on('result', () => closeOpen(false));
	NBE.closeEditor = closeOpen;

	/* ---------- bulk edit ---------- */

	const check = (label, checked) => {
		const input = h('input', { type: 'checkbox', checked: !!checked });
		return { el: h('label', { class: 'nbe-bulk-check' }, input, ' ' + label), input };
	};
	const text = (attrs) => h('input', Object.assign({ type: 'text' }, attrs || {}));

	/**
	 * A column of radio choices; the inputs that belong to a choice show only while it is selected.
	 * @param {Array<{value:string,label:string,fields?:Node[]}>} defs
	 */
	function modeList(defs, label) {
		const name = 'nbe-mode-' + Math.random().toString(36).slice(2);
		const radios = [];
		const details = h('div', { class: 'nbe-bulk-details' });
		const show = () => {
			const index = radios.findIndex((r) => r.checked);
			const def = defs[index];
			const fields = (def && def.fields) || [];
			details.replaceChildren(...(def && def.prompt ? [h('div', { class: 'nbe-bulk-prompt' }, def.prompt.replace('%s', label || ''))] : []), ...fields);
			details.hidden = !fields.length;
			const first = details.querySelector('input, select, textarea');
			if (first) first.focus();
		};
		const list = h(
			'fieldset',
			{ class: 'nbe-bulk-modes' },
			defs.map((def) => {
				const radio = h('input', { type: 'radio', name, value: def.value, onchange: show });
				radios.push(radio);
				return h('label', { class: 'nbe-bulk-mode' }, radio, ' ' + def.label);
			})
		);
		details.hidden = true;
		const form = h('form', { class: 'nbe-bulk' }, list, details);
		return {
			form,
			mode() {
				const chosen = radios.find((r) => r.checked);
				if (!chosen) throw new Error('Choose what to do first.');
				return chosen.value;
			},
		};
	}

	const proper = (value) => value.toLowerCase().replace(/(^|[\s\-(/])(\p{L})/gu, (m, lead, letter) => lead + letter.toUpperCase());
	const escapeRegex = (value) => value.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');

	/** Search-and-replace inputs shared by text and currency columns. */
	function replaceFields() {
		const find = text({ placeholder: 'Search for' });
		const replace = text({ placeholder: 'Replace with' });
		const caseSensitive = check('Case sensitive', false);
		const regex = check('Use regular expressions', false);
		return {
			fields: [find, replace, caseSensitive.el, regex.el],
			build() {
				if (!find.value) throw new Error('Enter the text to search for.');
				let pattern;
				try {
					pattern = new RegExp(regex.input.checked ? find.value : escapeRegex(find.value), caseSensitive.input.checked ? 'gu' : 'giu');
				} catch (e) {
					throw new Error('That regular expression is not valid.');
				}
				const withText = regex.input.checked ? replace.value : replace.value.replace(/\$/g, '$$$$');
				return (old) => String(old ?? '').replace(pattern, withText);
			},
		};
	}

	function textForm(col) {
		const big = col.type === 'textarea';
		const input = () => (big ? h('textarea', { rows: 4 }) : text({}));
		const rep = replaceFields();
		const before = input();
		const after = input();
		const fixed = input();
		const list = modeList([
			{ value: 'replace', label: 'Search and replace', fields: rep.fields },
			{ value: 'prepend', label: 'Prepend (add before)', fields: [before] },
			{ value: 'append', label: 'Append (add after)', fields: [after] },
			{ value: 'upper', label: 'UPPERCASE' },
			{ value: 'lower', label: 'lowercase' },
			{ value: 'proper', label: 'Proper Case' },
			{ value: 'set', label: 'Set to specific text', fields: [fixed] },
			{ value: 'clear', label: 'Clear value (set to n/a)' },
		]);
		return {
			form: list.form,
			build() {
				const m = list.mode();
				if (m === 'replace') return rep.build();
				if (m === 'prepend') { const v = before.value; return (old) => v + String(old ?? ''); }
				if (m === 'append') { const v = after.value; return (old) => String(old ?? '') + v; }
				if (m === 'upper') return (old) => String(old ?? '').toUpperCase();
				if (m === 'lower') return (old) => String(old ?? '').toLowerCase();
				if (m === 'proper') return (old) => proper(String(old ?? ''));
				if (m === 'clear') return () => '';
				const v = fixed.value;
				return () => v;
			},
		};
	}

	function numberForm(col) {
		const currency = col.type === 'currency';
		const amount = (placeholder) => text({ inputMode: 'decimal', placeholder: placeholder || '', class: 'nbe-bulk-amount' });
		const setTo = amount();
		const inc = amount();
		const dec = amount();
		const incp = amount('%');
		const decp = amount('%');
		const rep = replaceFields();
		const options = () => {
			const rounding = h(
				'select',
				{},
				h('option', { value: '' }, 'No rounding'),
				h('option', { value: 'standard' }, 'Round to this many decimals:'),
				h('option', { value: 'up' }, 'Round up to a whole number'),
				h('option', { value: 'down' }, 'Round down to a whole number')
			);
			const precision = h('input', { type: 'number', min: 0, max: 6, value: boot.decimals, class: 'small-text' });
			const factor = check('Increase by factor instead of by percent', false);
			return { rounding, precision, factor };
		};
		const up = options();
		const down = options();
		down.factor.el.lastChild.textContent = ' Decrease by factor instead of by percent';
		const negative = check('Allow amounts to be less than zero', false);
		const fromRegular = col.key === 'sale_price' ? check('Use Regular Price for adjustment', false) : null;
		const shared = h('div', { class: 'nbe-bulk-shared' }, fromRegular ? fromRegular.el : null, negative.el);
		const defs = currency
			? [
					{ value: 'set', label: 'Set to specific amount', prompt: 'Set %s to the following amount:', fields: [setTo] },
					{ value: 'inc', label: 'Increase by specific amount', prompt: 'Increase %s by the following amount:', fields: [inc] },
					{ value: 'dec', label: 'Decrease by specific amount', prompt: 'Decrease %s by the following amount:', fields: [dec] },
					{ value: 'incp', label: 'Increase by percentage', prompt: 'Increase %s by the following percentage:', fields: [incp, h('div', { class: 'nbe-bulk-line' }, up.rounding, up.precision), up.factor.el] },
					{ value: 'decp', label: 'Decrease by percentage', prompt: 'Decrease %s by the following percentage:', fields: [decp, h('div', { class: 'nbe-bulk-line' }, down.rounding, down.precision), down.factor.el] },
					{ value: 'replace', label: 'Search and replace', fields: rep.fields },
					{ value: 'clear', label: 'Clear value (set to n/a)' },
			  ]
			: [
					{ value: 'set', label: 'Set to fixed value', prompt: 'Set %s to the following value:', fields: [setTo] },
					{ value: 'inc', label: 'Increase by value', prompt: 'Increase %s by the following value:', fields: [inc] },
					{ value: 'dec', label: 'Decrease by value', prompt: 'Decrease %s by the following value:', fields: [dec] },
					{ value: 'clear', label: 'Clear value (set to n/a)' },
			  ];
		const list = modeList(defs, col.label);
		list.form.append(shared);
		return {
			form: list.form,
			build() {
				const m = list.mode();
				if (m === 'clear') return () => '';
				if (m === 'replace') return rep.build();
				const source = { set: setTo, inc, dec, incp, decp }[m];
				const n = NBE.num(source.value);
				if (!isFinite(n) || !/^-?\d*(?:[.,]\d+)?$/.test(source.value.trim())) throw new Error('Enter a number.');
				if (m === 'set' && n < 0 && !negative.input.checked) throw new Error('Tick "Allow amounts to be less than zero" to set a negative value.');
				const opt = m === 'incp' ? up : m === 'decp' ? down : null;
				const round = (x) => {
					if (!opt || !opt.rounding.value) return NBE.fmt(Math.round(x * 1e6) / 1e6);
					if (opt.rounding.value === 'up') return NBE.fmt(Math.ceil(x), 0);
					if (opt.rounding.value === 'down') return NBE.fmt(Math.floor(x), 0);
					return NBE.fmt(x, Math.max(0, Math.min(6, Number(opt.precision.value) || 0)));
				};
				if (m === 'set') return () => round(n);
				return (old, id) => {
					const base = NBE.num(fromRegular && fromRegular.input.checked ? NBE.value(id, 'regular_price') : old);
					// An empty cell is left alone: an empty price means "not for sale", and 0 would mean "free".
					if (!isFinite(base)) return undefined;
					let result;
					if (m === 'inc') result = base + n;
					else if (m === 'dec') result = base - n;
					else if (opt.factor.input.checked) result = m === 'incp' ? base * n : base / (n || 1);
					else result = m === 'incp' ? base * (1 + n / 100) : base * (1 - n / 100);
					if (result < 0 && !negative.input.checked) result = 0;
					return round(result);
				};
			},
		};
	}

	function dateForm() {
		const date = h('input', { type: 'date' });
		const add = h('input', { type: 'number', min: 1, value: 1, class: 'small-text' });
		const remove = h('input', { type: 'number', min: 1, value: 1, class: 'small-text' });
		const list = modeList([
			{ value: 'set', label: 'Set to fixed date', fields: [date] },
			{ value: 'add', label: 'Add days', fields: [add] },
			{ value: 'sub', label: 'Remove days', fields: [remove] },
			{ value: 'clear', label: 'Clear value (set to n/a)' },
		]);
		return {
			form: list.form,
			build() {
				const m = list.mode();
				if (m === 'clear') return () => '';
				if (m === 'set') {
					if (!date.value) throw new Error('Choose a date.');
					const value = date.value;
					return () => value;
				}
				const shift = m === 'add' ? Number(add.value) || 0 : -(Number(remove.value) || 0);
				return (old) => {
					if (!old) return undefined;
					const d = new Date(String(old).slice(0, 10) + 'T12:00:00Z');
					if (isNaN(d)) return undefined;
					d.setUTCDate(d.getUTCDate() + shift);
					return d.toISOString().slice(0, 10) + String(old).slice(10);
				};
			},
		};
	}

	function selectForm(col) {
		const pairs = NBE.optionsFor(col);
		const all = col.key.startsWith('var_attr:') ? [['', 'Any']].concat(pairs) : col.key.startsWith('def_attr:') ? [['', 'No default']].concat(pairs) : pairs;
		const select = h('select', {}, all.map(([value, label]) => h('option', { value: String(value) }, label)));
		return {
			form: h('form', { class: 'nbe-bulk' }, select),
			build() {
				const value = select.value;
				return (old, id) => {
					const row = data.rows.get(id);
					// A choice a row cannot take (a draft variation, say) leaves that row alone.
					return choicesFor(col, row).some(([v]) => String(v) === value) ? value : undefined;
				};
			},
		};
	}

	function checkboxForm(col) {
		const box = check(col.label, true);
		return { form: h('form', { class: 'nbe-bulk' }, box.el), build: () => { const v = box.input.checked ? 'yes' : 'no'; return () => v; } };
	}

	function multiForm(col) {
		const list = NBE.choiceList(NBE.optionsFor(col), []);
		const modes = modeList([
			{ value: 'add', label: 'Add' },
			{ value: 'remove', label: 'Remove' },
			{ value: 'set', label: 'Replace with' },
			{ value: 'clear', label: 'Clear value (set to n/a)' },
		]);
		modes.form.classList.add('nbe-bulk-inline');
		const form = h('div', {}, modes.form, list.el);
		return {
			form,
			build() {
				const m = modes.mode();
				const picked = list.get().map(String);
				if (m !== 'clear' && !picked.length) throw new Error('Choose at least one value.');
				const cast = (values) => values.map((v) => (typeof (NBE.optionsFor(col)[0] || [])[0] === 'number' ? Number(v) : v));
				return (old) => {
					const have = (old || []).map(String);
					if (m === 'clear') return [];
					if (m === 'set') return cast(picked);
					if (m === 'remove') return cast(have.filter((v) => !picked.includes(v)));
					return cast([...new Set(have.concat(picked))]);
				};
			},
		};
	}

	function imageForm(col) {
		const multiple = col.type === 'images';
		let ids = [];
		const preview = h('span', { class: 'nbe-na' }, 'Nothing chosen');
		const choose = h(
			'button',
			{
				type: 'button',
				class: 'button',
				onclick: async () => {
					const picked = await NBE.pickMedia(multiple);
					if (!picked) return;
					ids = picked;
					preview.replaceChildren(...ids.map((id) => h('img', { class: 'nbe-thumb', src: data.images[id] || boot.placeholder, alt: '' })));
				},
			},
			multiple ? 'Select images' : 'Select an image'
		);
		const modes = modeList(
			multiple
				? [
						{ value: 'set', label: 'Specific images' },
						{ value: 'add', label: 'Add images' },
						{ value: 'remove', label: 'Remove images' },
						{ value: 'clear', label: 'Clear value (set to n/a)' },
				  ]
				: [
						{ value: 'set', label: 'Specific image' },
						{ value: 'clear', label: 'Clear value (set to n/a)' },
				  ]
		);
		const form = h('div', {}, modes.form, h('div', { class: 'nbe-bulk-line' }, choose, ' ', preview));
		return {
			form,
			build() {
				const m = modes.mode();
				if (m === 'clear') return () => '';
				if (!ids.length) throw new Error('Select an image first.');
				if (!multiple) return () => ids[0];
				return (old) => {
					const have = String(old || '').split(',').filter(Boolean);
					if (m === 'set') return ids.join(',');
					if (m === 'remove') return have.filter((id) => !ids.includes(id)).join(',');
					return [...new Set(have.concat(ids))].join(',');
				};
			},
		};
	}

	const FORMS = { text: textForm, textarea: textForm, number: numberForm, currency: numberForm, date: dateForm, datetime: textForm, select: selectForm, checkbox: checkboxForm, multiselect: multiForm, image: imageForm, images: imageForm };

	async function bulk(col) {
		closeOpen(true);
		closeOpen(false);
		const ids = NBE.checkedIds();
		if (!ids.length) {
			NBE.alert('Nothing is checked', 'Check at least one row first.');
			return;
		}
		const maker = FORMS[col.type](col);
		const status = h('div', { class: 'nbe-bulk-status', role: 'status' });
		(maker.form.tagName === 'FORM' ? [maker.form] : [...maker.form.querySelectorAll('form')]).forEach((f) => f.addEventListener('submit', (e) => e.preventDefault()));
		NBE.dialog({
			title: 'Bulk Edit ' + col.label,
			bar: true,
			body: [h('p', { class: 'nbe-bulk-intro' }, 'The Bulk Editor will make changes to all checked items in the grid (' + NBE.count(ids.length, 'row') + ').'), maker.form, status],
			wide: col.type === 'multiselect',
			buttons: [
				{
					label: 'Apply',
					primary: true,
					action: async () => {
						let change;
						try {
							change = maker.build();
						} catch (e) {
							status.textContent = e.message;
							return false;
						}
						try {
							await NBE.loadAll(ids, (done, total) => (status.textContent = 'Loading rows… ' + done + ' of ' + total));
						} catch (e) {
							status.textContent = e.message;
							return false;
						}
						const edits = [];
						let skipped = 0;
						for (const id of ids) {
							const row = data.rows.get(id);
							if (!row || !NBE.editable(row, col)) continue;
							let value = change(NBE.value(id, col.key), id);
							if (value === undefined) continue;
							value = normal(col, value);
							const numeric = col.type === 'number' || col.type === 'currency';
							if (numeric && String(value) !== '' && !/^-?\d*(?:\.\d+)?$/.test(String(value))) {
								skipped++;
								continue;
							}
							if (col.key === 'sale_price' && String(value) !== '') {
								// A sale price is never allowed above the regular price; it is capped instead.
								const regular = NBE.num(NBE.value(id, 'regular_price'));
								if (isFinite(regular) && NBE.num(value) > regular) value = NBE.fmt(regular);
							} else if (problem(col, id, value)) {
								skipped++;
								continue;
							}
							edits.push({ id, key: col.key, value });
						}
						const changed = NBE.edit(edits);
						NBE.emit('notice', NBE.count(changed, 'cell') + ' changed' + (skipped ? ', ' + skipped + ' skipped because the value was not valid there' : '') + '. Nothing is saved until you click Save Changes.');
					},
				},
				{ label: 'Cancel' },
			],
		});
	}

	NBE.on('bulk', bulk);
})();
