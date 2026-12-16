/* Nexus Bulk Edit: the page: toolbar, search, save, views and export. */
(function () {
	'use strict';
	const NBE = window.NBE;
	const h = NBE.h;
	const boot = NBE.boot;
	const data = NBE.data;

	const mount = document.getElementById('nbe-app');
	if (!mount) return;

	let view = boot.selectedView;
	let busy = false;
	let searchToken = 0;
	let shownState = null; // the search the grid is showing

	const icon = (name) => h('i', { class: 'fa fa-fw fa-' + name, 'aria-hidden': 'true' });
	const tip = (name, text) => h('li', {}, icon(name), h('span', {}, text));

	const filtersEl = h('div', { class: 'nbe-filters' });
	const tipsEl = h(
		'aside',
		{ class: 'nbe-tips' },
		h('h2', {}, icon('lightbulb-o'), ' Tips'),
		h(
			'ul',
			{},
			tip('magic', 'Click any header to bulk edit.'),
			tip('percent', 'Use a percent sign as a wildcard in text filters.'),
			tip('external-link', 'Click the link icon to view a product in WooCommerce.'),
			tip('keyboard-o', 'Use the Tab or Enter keys while editing to move around.'),
			tip('check-square-o', 'Hold the Shift key while clicking a checkbox to select a range.')
		)
	);
	const recordsEl = h('div', { class: 'nbe-records' });
	const toolbarEl = h('div', { class: 'nbe-toolbar', hidden: true });
	const noticeEl = h('div', { class: 'nbe-notice', role: 'status', hidden: true });
	const beginEl = h(
		'div',
		{ class: 'nbe-begin' },
		h('p', {}, 'To begin, add a filter and then click on the Search button.'),
		h('p', {}, 'Matching products will appear here.')
	);
	const gridWrap = h('div', { class: 'nbe-grid-wrap', hidden: true });
	mount.append(h('div', { class: 'nbe-top' }, filtersEl, tipsEl), recordsEl, toolbarEl, noticeEl, beginEl, gridWrap);
	let searched = false;

	function notice(message, kind) {
		noticeEl.hidden = !message;
		noticeEl.className = 'nbe-notice' + (kind ? ' nbe-notice-' + kind : '');
		noticeEl.textContent = message || '';
	}
	NBE.on('notice', (message) => notice(message));
	NBE.on('error', (e) => notice(e.message || String(e), 'error'));

	/* ---------- toolbar ---------- */

	function attributeEdited() {
		for (const fields of data.dirty.values()) {
			if (Object.keys(fields).some((key) => key.startsWith('attr:'))) return true;
		}
		return false;
	}

	function drawToolbar() {
		const changes = NBE.dirtyCount();
		const viewSelect = h(
			'select',
			{ 'aria-label': 'View', onchange: (e) => setView(e.target.value) },
			Object.entries(boot.views).map(([id, v]) => h('option', { value: id, selected: id === view }, v.name))
		);
		const checked = data.ids.length - data.unchecked.size;
		const auto = attributeEdited()
			? h(
					'span',
					{ class: 'nbe-auto' },
					h('label', {}, h('input', { type: 'checkbox', checked: boot.prefs.auto_create, onchange: (e) => savePrefs({ auto_create: e.target.checked }) }), ' Create missing variations when attribute values are added'),
					boot.prefs.auto_create
						? h('label', {}, h('input', { type: 'checkbox', checked: boot.prefs.new_values_only, onchange: (e) => savePrefs({ new_values_only: e.target.checked }) }), ' Only for the newly added values')
						: null
			  )
			: null;
		const sortNow = NBE.filters.getSort();
		const sortValue = sortNow.preset || (sortNow.field === 'name' && sortNow.dir !== 'desc' ? 'name' : '');
		const orderSelect = h(
			'select',
			{
				'aria-label': 'Order by',
				onchange: (e) => {
					NBE.filters.setSort(e.target.value === 'name' ? { field: 'name', dir: 'asc' } : { preset: e.target.value });
					search(false);
				},
			},
			sortValue ? null : h('option', { value: '', selected: true }, ((NBE.col[sortNow.field] || {}).label || '') + (sortNow.dir === 'desc' ? ' (Z-A)' : ' (A-Z)')),
			[['name', 'Name (A-Z)'], ['popularity', 'Popularity'], ['newest', 'Newest first'], ['oldest', 'Oldest first']].map(([value, label]) => h('option', { value, selected: value === sortValue }, label))
		);
		const iconButton = (name, title, disabled, action) => h('button', { type: 'button', class: 'button nbe-icon-button', title, 'aria-label': title, disabled, onclick: action }, icon(name));
		const items = [
			h('button', { type: 'button', class: 'button nbe-save' + (changes ? ' button-primary' : ''), disabled: !changes || busy, onclick: save }, icon('save'), changes ? ' Save Changes (' + changes + ')' : ' Save Changes'),
			iconButton('undo', 'Undo', !data.undo.length || busy, NBE.undo),
			iconButton('repeat', 'Redo', !data.redo.length || busy, NBE.redo),
			iconButton('refresh', 'Discard All Changes', !changes || busy, discard),
			h('button', { type: 'button', class: 'button nbe-export', disabled: !data.ids.length, title: 'Export results as CSV file', onclick: exportCsv }, icon('file-text-o'), ' Export CSV'),
			h('label', { class: 'nbe-toolbar-field' }, h('strong', {}, 'Order by'), orderSelect),
			h('label', { class: 'nbe-toolbar-field' }, h('strong', {}, 'View'), viewSelect),
			h('button', { type: 'button', class: 'nbe-view-icon', title: 'Edit or copy this view', 'aria-label': 'Edit or copy this view', onclick: editView }, icon('files-o')),
			auto,
		];
		const dirtyRows = data.dirty.size;
		recordsEl.replaceChildren(
			...[
				searched ? NBE.count(data.ids.length, 'record') + ' found' : '',
				changes ? h('span', { class: 'nbe-pending' }, NBE.count(changes, 'unsaved change') + ' in ' + NBE.count(dirtyRows, 'row')) : null,
				searched && checked !== data.ids.length ? h('span', { class: 'nbe-checked' }, checked + ' of ' + data.ids.length + ' checked') : null,
			].filter((part) => part !== null)
		);
		recordsEl.title = NBE.count(data.products, 'product') + ', ' + NBE.count(data.variations, 'variation') + ', ' + checked + ' checked';
		toolbarEl.replaceChildren(...items.filter(Boolean));
	}

	async function savePrefs(change) {
		Object.assign(boot.prefs, change);
		drawToolbar();
		try {
			await NBE.api('/prefs', 'POST', boot.prefs);
		} catch (e) {
			/* a preference that did not stick is not worth interrupting for */
		}
	}

	async function discard() {
		if (await NBE.confirm('Discard changes?', NBE.count(NBE.dirtyCount(), 'unsaved change') + ' will be lost.', 'Discard', true)) {
			NBE.closeEditor(false);
			NBE.discard();
			notice('');
		}
	}

	/* ---------- search ---------- */

	async function search(skipConfirm, sameSearch) {
		if (busy) return;
		NBE.closeEditor(true);
		if (!skipConfirm && NBE.dirtyCount() && !(await NBE.confirm('Search again?', 'You have unsaved changes. Changes to rows that are no longer listed will be lost.', 'Search'))) return;
		const token = ++searchToken;
		const started = performance.now();
		notice('Searching…');
		try {
			const state = sameSearch && shownState ? shownState : NBE.filters.getState();
			const fields = NBE.freshFields();
			const result = await NBE.api('/search', 'POST', Object.assign({}, state, { fields }));
			if (token !== searchToken) return;
			// The view changed while the search ran: its first rows carry the old columns, so they are fetched again.
			if (fields !== NBE.fields()) delete result.first;
			shownState = state;
			// The grid gets the screen once there are results; the filters fold to one line and open on a click.
			if (!sameSearch) NBE.filters.collapse(true);
			searched = true;
			toolbarEl.hidden = false;
			gridWrap.hidden = false;
			beginEl.hidden = true;
			NBE.setResult(result);
			notice('');
			toolbarEl.dataset.ms = String(Math.round(performance.now() - started));
		} catch (e) {
			if (token === searchToken) notice(e.message, 'error');
		}
	}
	NBE.on('search', () => search(false));
	NBE.on('result', () => NBE.grid.el() && NBE.grid.redraw());

	/* ---------- save ---------- */

	async function save() {
		if (busy) return;
		NBE.closeEditor(true);
		const changes = [...data.dirty.entries()].map(([id, fields]) => ({ id, fields: Object.assign({}, fields) }));
		if (!changes.length) return;
		const deletes = changes.filter((c) => c.fields.status === boot.deleteValue).length;
		if (deletes && !(await NBE.confirm('Delete ' + NBE.count(deletes, 'row') + '?', NBE.count(deletes, 'row') + ' set to "Delete permanently" will be removed for good, not moved to the trash. This cannot be undone.', 'Delete permanently', true))) return;

		busy = true;
		drawToolbar();
		// Parents first, so a product's own changes land before its variations'.
		changes.sort((a, b) => (data.parents[data.index.get(a.id)] ? 1 : 0) - (data.parents[data.index.get(b.id)] ? 1 : 0));
		const size = boot.limits.products;
		const errors = {};
		let saved = 0;
		let structural = false;
		try {
			for (let i = 0; i < changes.length; i += size) {
				notice('Saving… ' + Math.min(i + size, changes.length) + ' of ' + changes.length + ' rows');
				const generation = data.generation;
				const result = await NBE.api('/save', 'POST', { changes: changes.slice(i, i + size), auto_create: boot.prefs.auto_create, new_values_only: boot.prefs.new_values_only, fields: NBE.fields() });
				if (generation === data.generation) {
					NBE.addRows(result);
				} else {
					// The view changed meanwhile: these rows would carry the old columns, so they are read again when shown.
					(result.rows || []).forEach((row) => { data.rows.delete(row.id); data.answered.delete(Math.floor(data.index.get(row.id) / NBE.chunkSize)); });
				}
				// Clear only what was sent: a cell changed again while this request ran stays unsaved.
				const sent = new Map(changes.slice(i, i + size).map((c) => [c.id, c.fields]));
				result.saved.forEach((id) => {
					const now = data.dirty.get(id);
					if (!now) return;
					for (const [key, value] of Object.entries(sent.get(id) || {})) {
						if (key in now && NBE.same(now[key], value)) delete now[key];
					}
					if (!Object.keys(now).length) data.dirty.delete(id);
				});
				result.deleted.forEach((id) => data.dirty.delete(id));
				saved += result.saved.length + result.deleted.length;
				Object.assign(errors, result.errors);
				if (result.deleted.length || result.created.length) structural = true;
			}
		} catch (e) {
			notice('Saving stopped: ' + e.message + ' Rows already saved are kept; the rest are still marked as changed.', 'error');
			busy = false;
			data.undo = [];
			data.redo = [];
			NBE.emit('dirty');
			return;
		}
		busy = false;
		data.undo = [];
		data.redo = [];
		NBE.emit('dirty');

		const failed = Object.keys(errors).length;
		if (structural) await search(true, true);
		if (failed) {
			notice(NBE.count(saved, 'row') + ' saved, ' + failed + ' not saved and still marked as changed.', 'error');
			NBE.dialog({
				title: NBE.count(failed, 'row') + ' not saved',
				body: h('ul', { class: 'nbe-error-list' }, Object.entries(errors).map(([id, message]) => h('li', {}, h('strong', {}, (data.rows.get(Number(id)) || {}).title || '#' + id), ': ' + message))),
			});
		} else {
			notice(NBE.count(saved, 'row') + ' saved.', 'success');
		}
	}

	/* ---------- views ---------- */

	function setView(id, skipSave) {
		if (!boot.views[id]) id = 'standard';
		view = id;
		NBE.grid.setHidden(boot.views[id].hidden);
		drawToolbar();
		if (!skipSave) NBE.api('/view', 'POST', { id }).catch(() => {});
	}

	async function storeView(name, hidden) {
		const result = await NBE.api('/views', 'POST', { name, hidden });
		boot.views = result.views;
		setView(result.id, true);
	}

	NBE.on('hide', async (col) => {
		const hidden = NBE.grid.hidden().concat(col.key);
		try {
			if (boot.views[view].builtin) {
				const name = await NBE.prompt('Hide column', 'The built-in views cannot be changed. Name for a new view without "' + col.label + '":', '');
				if (name) await storeView(name, hidden);
			} else {
				await storeView(boot.views[view].name, hidden);
			}
		} catch (e) {
			notice(e.message, 'error');
		}
	});

	function editView() {
		const current = boot.views[view];
		const hiddenNow = new Set(NBE.grid.hidden());
		const name = h('input', { type: 'text', class: 'regular-text', value: current.builtin ? '' : current.name, placeholder: 'Name of the view' });
		const list = NBE.choiceList(
			NBE.columns.map((col) => [col.key, col.label]),
			NBE.columns.filter((col) => !hiddenNow.has(col.key)).map((col) => col.key)
		);
		const status = h('div', { class: 'nbe-bulk-status', role: 'status' });
		const buttons = [
			{ label: 'Cancel' },
			{
				label: 'Save view',
				primary: true,
				action: async () => {
					if (!name.value.trim()) {
						status.textContent = 'Give the view a name.';
						return false;
					}
					const shown = new Set(list.get());
					if (!shown.size) {
						status.textContent = 'Show at least one column.';
						return false;
					}
					try {
						const oldId = view;
						const renamed = !current.builtin && name.value.trim() !== current.name;
						await storeView(name.value.trim(), NBE.columns.filter((col) => !shown.has(col.key)).map((col) => col.key));
						if (renamed) {
							boot.views = (await NBE.api('/views', 'DELETE', { id: oldId })).views;
							setView(view, true);
						}
					} catch (e) {
						status.textContent = e.message;
						return false;
					}
				},
			},
		];
		if (!current.builtin) {
			buttons.splice(1, 0, {
				label: 'Delete view',
				danger: true,
				action: async () => {
					try {
						const result = await NBE.api('/views', 'DELETE', { id: view });
						boot.views = result.views;
						setView(result.selectedView, true);
					} catch (e) {
						status.textContent = e.message;
						return false;
					}
				},
			});
		}
		NBE.dialog({
			title: 'Edit view',
			wide: true,
			body: [h('label', { class: 'nbe-field' }, h('span', {}, current.builtin ? 'Save as a new view called' : 'View name'), name), h('p', {}, 'Columns to show:'), list.el, status],
			buttons,
		});
	}
	NBE.on('views', () => setView(view, true));

	/* ---------- settings and help ---------- */

	NBE.on('settings', () => {
		const chunk = h('input', { type: 'number', min: 1, max: 200, value: boot.settings.chunk, class: 'small-text' });
		const defaultView = h('select', {}, Object.entries(boot.views).map(([id, v]) => h('option', { value: id, selected: id === boot.settings.default_view }, v.name)));
		const status = h('div', { class: 'nbe-bulk-status', role: 'status' });
		NBE.dialog({
			title: 'Settings',
			bar: true,
			body: h(
				'div',
				{ class: 'nbe-settings' },
				h('label', {}, 'Products saved per request', chunk),
				h('p', { class: 'description' }, 'Lower this if saving times out on your server. 1 to 200.'),
				h('label', {}, 'View for people who have not chosen one', defaultView),
				h('p', { class: 'description' }, 'These two settings apply to everyone who uses the editor.'),
				status
			),
			buttons: [
				{
					label: 'Save',
					primary: true,
					action: async () => {
						try {
							boot.settings = await NBE.api('/settings', 'POST', { chunk: Number(chunk.value), default_view: defaultView.value });
							boot.limits.products = boot.settings.chunk;
						} catch (e) {
							status.textContent = e.message;
							return false;
						}
					},
				},
				{ label: 'Cancel' },
			],
		});
	});

	NBE.on('help', () => {
		const row = (keys, text) => h('tr', {}, h('th', {}, keys), h('td', {}, text));
		NBE.dialog({
			title: 'Help',
			bar: true,
			wide: true,
			body: [
				h('p', {}, 'Add filters, click Search, then edit cells one at a time or click a column header to change every checked row at once. Nothing is written to the shop until you click Save Changes.'),
				h(
					'table',
					{ class: 'nbe-help' },
					row('Click a cell', 'Edit that value.'),
					row('Tab / Shift+Tab', 'Accept and move to the next or previous cell.'),
					row('Enter / Shift+Enter', 'Accept and move down or up.'),
					row('Esc', 'Cancel the edit.'),
					row('Click a header', 'Edit all checked products, sort, or hide the column.'),
					row('Shift+click a checkbox', 'Check or uncheck a range of rows.'),
					row('Ctrl/Cmd+Z, Ctrl/Cmd+Y', 'Undo and redo.'),
					row('Ctrl/Cmd+S', 'Save changes.'),
					row('% in a text filter', 'Matches any text, for example "red%shirt".'),
					row('Up-sells, Cross-sells', 'Type SKUs separated by commas, or # and a product ID.')
				),
			],
			buttons: [{ label: 'Close', primary: true }],
		});
	});

	/* ---------- export ---------- */

	function exportCsv() {
		const form = h(
			'form',
			{ method: 'post', action: boot.exportUrl, target: '_blank', hidden: true },
			h('input', { type: 'hidden', name: 'action', value: 'nbe_export' }),
			h('input', { type: 'hidden', name: '_wpnonce', value: boot.exportNonce }),
			h('input', { type: 'hidden', name: 'state', value: JSON.stringify(shownState || NBE.filters.getState()) }),
			h('input', { type: 'hidden', name: 'columns', value: JSON.stringify(NBE.grid.visible().map((col) => col.key)) })
		);
		document.body.append(form);
		form.submit();
		form.remove();
		if (NBE.dirtyCount()) notice('The export holds the saved values. Your unsaved changes are not in it.');
	}

	/* ---------- start ---------- */

	NBE.filters.mount(filtersEl);
	NBE.grid.mount(gridWrap);
	setView(view, true);
	drawToolbar();
	NBE.on('dirty', drawToolbar);
	NBE.on('result', drawToolbar);
	NBE.on('checked', drawToolbar);

	document.addEventListener('keydown', (e) => {
		if (busy || !(e.metaKey || e.ctrlKey) || e.target.closest('input, textarea, select')) return;
		if (e.key === 'z' && !e.shiftKey) { e.preventDefault(); NBE.undo(); }
		else if ((e.key === 'z' && e.shiftKey) || e.key === 'y') { e.preventDefault(); NBE.redo(); }
		else if (e.key === 's') { e.preventDefault(); save(); }
	});
	window.addEventListener('beforeunload', (e) => {
		if (NBE.dirtyCount()) {
			e.preventDefault();
			e.returnValue = '';
		}
	});

	NBE.on('sort', () => searched && search(false));

	/* The grid takes whatever height is left in the window, so the page itself never scrolls and the toolbar stays in view. */
	function fit() {
		const grid = NBE.grid.el();
		if (!grid || gridWrap.hidden) return;
		const top = grid.getBoundingClientRect().top + window.scrollY;
		const height = Math.max(280, window.innerHeight - top - 24) + 'px';
		if (grid.style.height === height) return;
		grid.style.height = height;
		grid.dispatchEvent(new Event('scroll')); // draw the rows the new height uncovers
	}
	let fitTimer = 0;
	const fitSoon = () => { clearTimeout(fitTimer); fitTimer = setTimeout(fit, 30); };
	window.addEventListener('resize', fitSoon);
	['layout', 'result', 'notice', 'dirty'].forEach((name) => NBE.on(name, fitSoon));
	new MutationObserver(fitSoon).observe(noticeEl, { attributes: true, childList: true, characterData: true, subtree: true });
})();
