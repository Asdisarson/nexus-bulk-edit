/* Nexus Bulk Edit: the filter builder (nested all/any groups) and saved filters. */
(function () {
	'use strict';
	const NBE = window.NBE;
	const h = NBE.h;
	const boot = NBE.boot;

	const OP_LABELS = {
		contains: 'contains',
		not_contains: 'does not contain',
		is: 'is',
		is_not: 'is not',
		begins: 'begins with',
		ends: 'ends with',
		empty: 'is empty',
		not_empty: 'is not empty',
		gt: 'is greater than',
		lt: 'is less than',
		between: 'is in the range',
		any: 'is any of',
		none: 'is none of',
		all: 'is all of',
		checked: 'is checked',
		unchecked: 'is not checked',
		set: 'is set',
		not_set: 'is not set',
	};
	const NO_VALUE = ['empty', 'not_empty', 'checked', 'unchecked', 'set', 'not_set'];

	const fields = NBE.columns.filter((col) => col.filterable).sort((a, b) => a.label.localeCompare(b.label));

	// A new row starts as "Product name contains", as the old editor's did.
	const newRule = () => ({ type: 'rule', field: NBE.col.name ? 'name' : '', op: NBE.col.name ? 'contains' : '', value: '', value2: '', values: [] });
	const newGroup = (join) => ({ type: 'group', join: join || 'and', items: [newRule()] });

	let root = { type: 'group', join: 'and', items: [newRule()] };
	let showAll = false;
	let sort = { field: 'name', dir: 'asc' };
	let mountEl = null;
	let loadedFilter = null; // { id, name } of the saved filter last opened

	function opsFor(col) {
		return (boot.operators[col.kind] || []).filter((op) => !(col.key === 'visibility' && (op === 'empty' || op === 'not_empty')));
	}

	function valueEditor(rule, col) {
		if (!col || NO_VALUE.includes(rule.op)) return null;
		if (col.kind === 'string' || col.kind === 'numeric') {
			const input = (prop, placeholder) =>
				h('input', {
					type: 'text',
					class: 'nbe-filter-value',
					value: rule[prop],
					placeholder,
					inputMode: col.kind === 'numeric' ? 'decimal' : 'text',
					oninput: (e) => (rule[prop] = e.target.value),
					onkeydown: (e) => e.key === 'Enter' && NBE.emit('search'),
				});
			if (rule.op === 'between') return h('span', { class: 'nbe-filter-range' }, input('value', 'from'), ' to ', input('value2', 'to'));
			return input('value', '');
		}
		// select and multi: a button that opens the choice list.
		const summary = () => {
			if (!rule.values.length) return 'Choose…';
			const names = rule.values.map((value) => NBE.label(col, value));
			return names.length > 3 ? names.slice(0, 3).join(', ') + ' +' + (names.length - 3) : names.join(', ');
		};
		const button = h(
			'button',
			{
				type: 'button',
				class: 'button nbe-filter-choices',
				onclick: async () => {
					try {
						await NBE.ensureOptions(col);
					} catch (e) {
						NBE.emit('error', e);
						return;
					}
					const pairs = NBE.optionsFor(col).filter(([value]) => value !== boot.deleteValue);
					button.textContent = summary();
					const list = NBE.choiceList(pairs, rule.values, (values) => {
						rule.values = values.map(String);
						button.textContent = summary();
					});
					NBE.popover(button, list.el);
					list.focus();
				},
			},
			summary()
		);
		return button;
	}

	function ruleRow(rule, parent) {
		const col = NBE.col[rule.field];
		const fieldSelect = h(
			'select',
			{
				class: 'nbe-filter-field',
				onchange: (e) => {
					rule.field = e.target.value;
					const next = NBE.col[rule.field];
					rule.op = next ? opsFor(next)[0] : '';
					rule.value = rule.value2 = '';
					rule.values = [];
					draw();
				},
			},
			h('option', { value: '' }, 'Choose a field…'),
			fields.map((field) => h('option', { value: field.key, selected: field.key === rule.field }, field.label))
		);
		const opSelect = col
			? h(
					'select',
					{
						class: 'nbe-filter-op',
						onchange: (e) => {
							rule.op = e.target.value;
							draw();
						},
					},
					opsFor(col).map((op) => h('option', { value: op, selected: op === rule.op }, OP_LABELS[op]))
			  )
			: null;
		const add = h(
			'button',
			{ type: 'button', class: 'nbe-filter-link nbe-filter-plus', title: 'Add a filter', 'aria-label': 'Add a filter', onclick: () => { parent.items.splice(parent.items.indexOf(rule) + 1, 0, newRule()); draw(); } },
			icon('plus-square-o')
		);
		// The only rule of the top group has nothing to remove it for.
		const removable = parent !== root || root.items.length > 1;
		return h('div', { class: 'nbe-filter-row' }, fieldSelect, opSelect, valueEditor(rule, col), h('span', { class: 'nbe-spacer' }), removable ? removeButton(rule, parent) : null, add);
	}

	function removeButton(item, parent) {
		return h(
			'button',
			{
				type: 'button',
				class: 'button-link nbe-filter-remove',
				title: 'Remove',
				'aria-label': 'Remove',
				onclick: () => {
					parent.items.splice(parent.items.indexOf(item), 1);
					draw();
				},
			},
			icon('minus-square-o')
		);
	}

	const icon = (name) => h('i', { class: 'fa fa-fw fa-' + name, 'aria-hidden': 'true' });

	function addLinks(group) {
		return h(
			'div',
			{ class: 'nbe-filter-add' },
			h('button', { type: 'button', class: 'nbe-filter-link', onclick: () => { group.items.push(newRule()); draw(); } }, icon('plus-square-o'), ' Add a filter'),
			h('button', { type: 'button', class: 'nbe-filter-link', onclick: () => { group.items.push(newGroup(group.join === 'or' ? 'and' : 'or')); draw(); } }, icon('plus-square-o'), ' Add a group of filters')
		);
	}

	function groupBox(group, parent) {
		const join = h(
			'select',
			{ onchange: (e) => (group.join = e.target.value) },
			h('option', { value: 'and', selected: group.join !== 'or' }, 'all'),
			h('option', { value: 'or', selected: group.join === 'or' }, 'any')
		);
		const head = parent
			? h('div', { class: 'nbe-filter-head' }, 'Match ', join, ' of the following rules:', removeButton(group, parent))
			: h('div', { class: 'nbe-filter-head nbe-filter-head-main' }, 'Find products that match ', join, ' of the following rules:');
		const items = group.items.map((item) => (item.type === 'group' ? groupBox(item, group) : ruleRow(item, group)));
		return h('div', { class: 'nbe-filter-group' + (parent ? ' nbe-filter-nested' : '') }, head, items, addLinks(group));
	}

	let collapsed = false;

	/** The filter in one line, for the folded panel: "Product name contains "x" and Status is any of Draft". */
	function summary() {
		const describe = (group) => {
			const parts = group.items
				.map((item) => {
					if (item.type === 'group') {
						const inner = describe(item);
						return inner ? '(' + inner + ')' : '';
					}
					const col = NBE.col[item.field];
					if (!col || !item.op || unfinished(item)) return '';
					let value = '';
					if (['any', 'none', 'all'].includes(item.op)) {
						const names = item.values.map((v) => NBE.label(col, v));
						value = ' ' + (names.length > 3 ? names.slice(0, 3).join(', ') + ' +' + (names.length - 3) : names.join(', '));
					} else if (item.op === 'between') {
						value = ' ' + item.value + ' to ' + item.value2;
					} else if (!NO_VALUE.includes(item.op)) {
						value = ' "' + item.value + '"';
					}
					return col.label + ' ' + OP_LABELS[item.op] + value;
				})
				.filter(Boolean);
			return parts.join(group.join === 'or' ? ' or ' : ' and ');
		};
		return (describe(root) || 'All products') + (showAll ? ' · all variations shown' : '');
	}

	function draw() {
		if (!mountEl) return;
		const presets = [
			['name', 'Name (A-Z)'],
			['popularity', 'Popularity'],
			['newest', 'Newest first'],
			['oldest', 'Oldest first'],
		];
		const current = sort.preset || (sort.field === 'name' && sort.dir !== 'desc' ? 'name' : '');
		const order = h(
			'select',
			{
				onchange: (e) => {
					sort = e.target.value === 'name' ? { field: 'name', dir: 'asc' } : { preset: e.target.value };
					NBE.emit('sort');
				},
			},
			current ? null : h('option', { value: '', selected: true }, ((NBE.col[sort.field] || {}).label || '') + (sort.dir === 'desc' ? ' (Z-A)' : ' (A-Z)')),
			presets.map(([value, label]) => h('option', { value, selected: value === current }, label))
		);
		const tab = (name, title, action) => h('button', { type: 'button', class: 'nbe-filter-tab', title, 'aria-label': title, onclick: action }, icon(name));
		const tabs = h(
			'div',
			{ class: 'nbe-filter-tabs' },
			tab('file-o', 'Create a new filter', () => { NBE.filters.setState(null); }),
			tab('save', 'Save this filter', saveCurrent),
			tab('folder-open-o', 'Open a saved filter', openSaved)
		);
		const toggle = h(
			'button',
			{ type: 'button', class: 'nbe-filter-link nbe-filter-toggle', onclick: () => { collapsed = !collapsed; draw(); NBE.emit('layout'); } },
			icon(collapsed ? 'eye' : 'eye-slash'),
			collapsed ? ' Show Filters' : ' Hide Filters'
		);
		const body = collapsed
			? h('button', { type: 'button', class: 'nbe-filter-summary', title: 'Show the filters', onclick: () => { collapsed = false; draw(); NBE.emit('layout'); } }, icon('filter'), ' ' + summary())
			: [
					groupBox(root, null),
					h('hr', { class: 'nbe-filter-rule' }),
					h('label', { class: 'nbe-filter-check' }, h('input', { type: 'checkbox', checked: showAll, onchange: (e) => (showAll = e.target.checked) }), ' Show all Variations for Variable Products'),
					h('label', { class: 'nbe-filter-order' }, 'Order results by ', order),
					h('div', {}, h('button', { type: 'button', class: 'button nbe-search', onclick: () => NBE.emit('search') }, icon('search'), ' Search')),
			  ];
		const link = (name, label, event) => h('button', { type: 'button', class: 'nbe-top-link', onclick: () => NBE.emit(event) }, icon(name), ' ' + label);
		const tabRow = h('div', { class: 'nbe-filter-tabrow' }, tabs, h('span', { class: 'nbe-spacer' }), link('cog', 'Settings', 'settings'), link('life-ring', 'Help', 'help'));
		mountEl.replaceChildren(tabRow, h('div', { class: 'nbe-filter-panel' + (collapsed ? ' nbe-filter-collapsed' : '') }, toggle, body));
		mountEl.parentNode && mountEl.parentNode.classList.toggle('nbe-top-collapsed', collapsed);
	}

	/** A rule that needs a value and has none yet: left out of the search instead of failing it. */
	function unfinished(rule) {
		if (NO_VALUE.includes(rule.op)) return false;
		if (['any', 'none', 'all'].includes(rule.op)) return !rule.values.length;
		if (rule.op === 'between') return String(rule.value).trim() === '' || String(rule.value2).trim() === '';
		return String(rule.value).trim() === '';
	}

	/** Drops rules that were never filled in, so a half-built row does not block a search. */
	function clean(group) {
		const items = [];
		for (const item of group.items) {
			if (item.type === 'group') {
				const sub = clean(item);
				if (sub.items.length) items.push(sub);
			} else if (item.field && item.op && !unfinished(item)) {
				items.push({ type: 'rule', field: item.field, op: item.op, value: item.value, value2: item.value2, values: item.values });
			}
		}
		return { type: 'group', join: group.join, items };
	}

	let dropped = 0; // rules left out by the last hydrate() because their column is gone

	function hydrate(group) {
		return {
			type: 'group',
			join: group && group.join === 'or' ? 'or' : 'and',
			items: ((group && group.items) || [])
				.map((item) => {
					if (item && item.type === 'group') return hydrate(item);
					if (!item || !NBE.col[item.field] || !NBE.col[item.field].filterable) {
						if (item && item.field) dropped++;
						return null;
					}
					// An operator the column does not offer would show as one thing and search as another.
					const ops = opsFor(NBE.col[item.field]);
					return { type: 'rule', field: item.field, op: ops.includes(item.op) ? item.op : ops[0] || '', value: item.value || '', value2: item.value2 || '', values: (Array.isArray(item.values) ? item.values : []).map(String) };
				})
				.filter(Boolean),
		};
	}

	/* ---------- saved filters ---------- */

	async function saveCurrent() {
		const name = await NBE.prompt('Save filter', 'Name', loadedFilter ? loadedFilter.name : '');
		if (!name) return;
		const existing = boot.filters.find((f) => f.name.toLowerCase() === name.toLowerCase());
		if (existing && !(await NBE.confirm('Replace filter?', 'A filter called "' + existing.name + '" already exists. Replace it?', 'Replace'))) return;
		try {
			const result = await NBE.api('/filters', 'POST', { name, state: NBE.filters.getState(), id: existing ? existing.id : 0 });
			boot.filters = result.filters;
			loadedFilter = { id: result.id, name };
		} catch (e) {
			NBE.alert('Could not save the filter', e.message);
		}
	}

	function openSaved() {
		const list = h('div', { class: 'nbe-saved-list' });
		let dialog = null;
		const render = () => {
			if (!boot.filters.length) {
				list.replaceChildren(h('p', {}, 'No saved filters yet. Build a filter and choose "Save filter".'));
				return;
			}
			list.replaceChildren(
				...boot.filters.map((filter) =>
					h(
						'div',
						{ class: 'nbe-saved-row' },
						h(
							'button',
							{
								type: 'button',
								class: 'button-link nbe-saved-name',
								onclick: () => {
									NBE.filters.setState(filter.state);
									loadedFilter = { id: filter.id, name: filter.name };
									dialog.close();
									NBE.emit('search');
								},
							},
							filter.name
						),
						h(
							'button',
							{
								type: 'button',
								class: 'button-link',
								onclick: async () => {
									const name = await NBE.prompt('Rename filter', 'Name', filter.name);
									if (!name) return;
									try {
										boot.filters = (await NBE.api('/filters/' + filter.id, 'POST', { name })).filters;
									} catch (e) {
										NBE.alert('Could not rename the filter', e.message);
									}
									render();
								},
							},
							'Rename'
						),
						h(
							'button',
							{
								type: 'button',
								class: 'button-link nbe-danger-link',
								onclick: async () => {
									if (!(await NBE.confirm('Delete filter?', 'Delete the saved filter "' + filter.name + '"?', 'Delete', true))) return;
									try {
										boot.filters = (await NBE.api('/filters/' + filter.id, 'DELETE')).filters;
									} catch (e) {
										NBE.alert('Could not delete the filter', e.message);
									}
									render();
								},
							},
							'Delete'
						)
					)
				)
			);
		};
		const body = [list];
		if (boot.legacy && (boot.legacy.filters || boot.legacy.views || boot.legacy.settings)) {
			body.push(
				h(
					'p',
					{ class: 'nbe-legacy' },
					'The old bulk editor has ' + boot.legacy.filters + ' saved filters, ' + boot.legacy.views + ' views and ' + boot.legacy.settings + ' settings. They were copied here the first time this page opened. ',
					h(
						'button',
						{
							type: 'button',
							class: 'button',
							onclick: async (e) => {
								e.target.disabled = true;
								try {
									const report = await NBE.api('/import-legacy', 'POST', {});
									boot.filters = report.filters;
									boot.views = report.views;
									NBE.emit('views');
									render();
									e.target.replaceWith(
										'Copied ' + report.imported_filters + ' filters, ' + report.imported_views + ' views and ' + (report.imported_settings || []).length + ' settings' +
											(report.skipped_rules ? '; ' + report.skipped_rules + ' rules used fields this editor does not have and were left out.' : '.') +
											(report.failed_filters ? ' ' + report.failed_filters + ' filters could not be copied because they were too large or unreadable.' : '')
									);
								} catch (err) {
									e.target.disabled = false;
									NBE.alert('Could not copy', err.message);
								}
							},
						},
						'Copy again'
					)
				)
			);
		}
		render();
		dialog = NBE.dialog({ title: 'Saved filters', body });
	}

	/* ---------- public ---------- */

	NBE.filters = {
		mount(el) {
			mountEl = el;
			draw();
		},
		getState() {
			return { filter: clean(root), show_all_variations: showAll, sort };
		},
		setState(state) {
			dropped = 0;
			root = hydrate(state && state.filter);
			if (dropped) {
				NBE.emit('notice', NBE.count(dropped, 'rule') + ' in this filter used a column that no longer exists and ' + (dropped === 1 ? 'was' : 'were') + ' left out. The filter is wider than it was when saved: check it before editing.');
			}
			if (!root.items.length) root.items.push(newRule());
			showAll = !!(state && state.show_all_variations);
			sort = state && state.sort && (state.sort.preset || state.sort.field) ? state.sort : { field: 'name', dir: 'asc' };
			if (!state) loadedFilter = null;
			draw();
		},
		setSort(next) {
			sort = next;
			draw();
		},
		getSort: () => sort,
		/** Folds the panel down to a one-line summary (after a search) or opens it again. */
		collapse(value) {
			if (collapsed === !!value) return;
			collapsed = !!value;
			draw();
			NBE.emit('layout');
		},
	};
})();
