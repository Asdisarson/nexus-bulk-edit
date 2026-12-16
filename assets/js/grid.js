/* Nexus Bulk Edit: the results grid. Only the rows on screen exist in the page. */
(function () {
	'use strict';
	const NBE = window.NBE;
	const h = NBE.h;
	const boot = NBE.boot;
	const data = NBE.data;

	let ROW = 31; // 55 while a thumbnail column is shown, as in the old editor
	const BUFFER = 12;
	const CHECK_WIDTH = 72; // checkbox plus the link to the product
	const WIDTHS = { image: 80, images: 126, text: 200, textarea: 300, number: 110, currency: 114, date: 122, datetime: 170, checkbox: 110, select: 130, multiselect: 230 };

	let hidden = new Set();
	let visible = [];
	let offsets = {};
	let totalWidth = 0;
	let gridEl = null;
	let headEl = null;
	let bodyEl = null;
	let emptyEl = null;
	const drawn = new Map(); // row index -> element
	let frame = 0;
	let lastChecked = null;

	const defaultWidth = (col) => (col.key === 'name' ? 391 : col.key === 'status' ? 90 : col.key === 'sku' ? 150 : WIDTHS[col.type] || 160);

	// Column widths the user dragged, remembered in this browser.
	const WIDTH_KEY = 'nbe-column-widths';
	let custom = {};
	try {
		custom = JSON.parse(window.localStorage.getItem(WIDTH_KEY) || '{}') || {};
	} catch (e) {
		custom = {};
	}
	const saveWidths = () => {
		try {
			window.localStorage.setItem(WIDTH_KEY, JSON.stringify(custom));
		} catch (e) {
			/* private mode: the widths simply last until the page is closed */
		}
	};
	const widthOf = (col) => (Number(custom[col.key]) >= 40 ? Number(custom[col.key]) : defaultWidth(col));

	let resized = false; // a drag just ended: the click that follows must not open the header menu
	function startResize(e, col) {
		e.preventDefault();
		e.stopPropagation();
		const startX = e.clientX;
		const startWidth = widthOf(col);
		const guide = h('div', { class: 'nbe-resize-guide' });
		const place = (width) => (guide.style.left = offsets[col.key].left + width - gridEl.scrollLeft + 'px');
		gridEl.parentNode.style.position = 'relative';
		gridEl.parentNode.append(guide);
		place(startWidth);
		let width = startWidth;
		const move = (ev) => {
			width = Math.max(40, Math.min(900, startWidth + ev.clientX - startX));
			place(width);
		};
		const up = () => {
			document.removeEventListener('mousemove', move);
			document.removeEventListener('mouseup', up);
			guide.remove();
			resized = true;
			setTimeout(() => (resized = false), 0);
			if (width !== startWidth) {
				custom[col.key] = width;
				saveWidths();
				drawAll();
			}
		};
		document.addEventListener('mousemove', move);
		document.addEventListener('mouseup', up);
	}

	function layout() {
		visible = NBE.columns.filter((col) => !hidden.has(col.key));
		offsets = {};
		let left = CHECK_WIDTH;
		visible.forEach((col) => {
			offsets[col.key] = { left, width: widthOf(col) };
			left += widthOf(col);
		});
		totalWidth = left;
		// A row is as tall as a thumbnail while an image column is on screen, otherwise one line of text.
		ROW = visible.some((col) => col.type === 'image' || col.type === 'images') ? 55 : 31;
		if (gridEl) gridEl.style.setProperty('--nbe-row-height', ROW + 'px');
	}

	/* ---------- cells ---------- */

	function thumb(id) {
		return h('img', { class: 'nbe-thumb', src: data.images[String(id)] || boot.placeholder, alt: '', loading: 'lazy' });
	}

	const NA = () => h('span', { class: 'nbe-na' }, 'n/a');
	const note = (text) => h('span', { class: 'nbe-note' }, text);

	function content(row, col, value, editable) {
		if (col.key === 'name') {
			// Shown as the shop shows it ("&amp;" reads as "&"); the editor still opens on the stored text.
			return h('span', { class: 'nbe-name-text' }, NBE.plain(row.parent ? row.title : value));
		}
		if (!editable) {
			// Cells that belong to the other kind of row say so, in small print, as the old editor did.
			const variable = boot.variableTypes.includes(row.ptype);
			if (col.scope === 'parent_variation' && !row.parent) return note('Variable product');
			if (col.scope === 'variation' && !row.parent) return note(variable ? 'Variable product' : 'Variation field');
			if (col.scope === 'parent' && row.parent) {
				if (col.key === 'gallery') return NA();
				return note(col.key === 'type' || col.isAttr ? 'Variation' : 'Same as parent');
			}
		}
		switch (col.type) {
			case 'image':
				// No image: the shop's placeholder picture, as the old editor showed.
				return value && value !== '0' ? thumb(value) : h('img', { class: 'nbe-thumb nbe-placeholder', src: boot.placeholder, alt: 'No image' });
			case 'images': {
				const ids = String(value || '').split(',').filter(Boolean);
				if (!ids.length) return NA();
				return [ids.slice(0, 3).map(thumb), ids.length > 3 ? h('span', { class: 'nbe-na' }, '+' + (ids.length - 3)) : null];
			}
			case 'checkbox':
				return value === 'yes' ? 'yes' : 'no';
			case 'select':
				// "Move to trash" and "Delete permanently" are pending actions; a product already in the trash just says so.
				if (col.key === 'status' && value === 'trash' && !NBE.isDirty(row.id, 'status')) return 'Trash';
				if (col.key === 'status' && (value === boot.deleteValue || value === 'trash')) return h('span', { class: 'nbe-delete' }, NBE.label(col, value));
				if (value === undefined || value === null) return NA();
				// The empty value can have a label of its own (the standard tax class).
				return value === '' && !(NBE.labels[col.options] || new Map()).has('') ? NA() : NBE.label(col, value);
			case 'multiselect':
				return 'Edit (' + (value || []).length + ')';
			case 'textarea': {
				const text = NBE.plain(value).trim();
				return text ? text.slice(0, 200) : NA();
			}
			default:
				return value === undefined || value === null || value === '' ? NA() : String(value);
		}
	}

	function cell(row, col) {
		const editable = NBE.editable(row, col);
		const value = NBE.value(row.id, col.key);
		const at = offsets[col.key];
		return h(
			'div',
			{
				class:
					'nbe-cell nbe-t-' + col.type + ' nbe-c-' + col.key.replace(/[^a-z0-9_]/gi, '-') +
					(editable ? ' nbe-editable' : ' nbe-locked') +
					(NBE.isDirty(row.id, col.key) ? ' nbe-dirty' : ''),
				dataset: { key: col.key },
				style: { width: at.width + 'px' },
				title: col.type === 'multiselect' ? (value || []).map((v) => NBE.label(col, v)).join(', ') : col.type === 'textarea' || col.type === 'text' ? String(typeof value === 'string' ? NBE.plain(value).slice(0, 600) : '') : null,
			},
			content(row, col, value, editable)
		);
	}

	function rowEl(index) {
		const id = data.ids[index];
		const row = data.rows.get(id);
		const el = h('div', { class: 'nbe-row' + (data.parents[index] ? ' nbe-variation' : '') + (row ? '' : ' nbe-loading'), dataset: { id, index }, style: { top: index * ROW + 'px', width: totalWidth + 'px' } });
		el.append(
			h(
				'div',
				{ class: 'nbe-cell nbe-check', style: { width: CHECK_WIDTH + 'px' } },
				h('input', { type: 'checkbox', checked: !data.unchecked.has(id), 'aria-label': 'Include this row in bulk edits' }),
				row && row.edit && !row.parent
					? h('a', { class: 'nbe-open', href: row.edit, target: '_blank', rel: 'noopener', title: 'View this product in WooCommerce', 'aria-label': 'View this product in WooCommerce' }, h('i', { class: 'fa fa-fw fa-external-link', 'aria-hidden': 'true' }))
					: null
			)
		);
		if (row) {
			visible.forEach((col) => el.append(cell(row, col)));
			if (data.dirty.has(id)) el.classList.add('nbe-row-dirty');
		} else {
			const gone = data.answered.has(Math.floor(index / NBE.chunkSize));
			el.append(h('div', { class: 'nbe-cell nbe-skeleton', style: { width: totalWidth - CHECK_WIDTH + 'px' } }, gone ? 'This product no longer exists. Search again to refresh the list.' : 'Loading…'));
		}
		return el;
	}

	/* ---------- rendering ---------- */

	function render() {
		frame = 0;
		if (!gridEl) return;
		const total = data.ids.length;
		const first = Math.max(0, Math.floor(gridEl.scrollTop / ROW) - BUFFER);
		const last = Math.min(total - 1, Math.ceil((gridEl.scrollTop + gridEl.clientHeight) / ROW) + BUFFER);
		for (const [index, el] of drawn) {
			if (index < first || index > last) {
				el.remove();
				drawn.delete(index);
			}
		}
		const needed = new Set();
		for (let index = first; index <= last; index++) {
			if (!drawn.has(index)) {
				const el = rowEl(index);
				drawn.set(index, el);
				bodyEl.append(el);
			}
			const chunk = Math.floor(index / NBE.chunkSize);
			// A chunk is asked for once. A row still missing after its answer no longer exists on the server.
			if (!data.rows.has(data.ids[index]) && !data.answered.has(chunk)) needed.add(chunk);
		}
		needed.forEach((chunk) => NBE.loadChunk(chunk).catch((e) => NBE.emit('error', e)));
	}

	const schedule = () => {
		if (!frame) frame = requestAnimationFrame(render);
	};

	function redraw(ids) {
		if (!ids) {
			drawn.forEach((el) => el.remove());
			drawn.clear();
		} else {
			new Set(ids).forEach((id) => {
				const index = data.index.get(id);
				const el = drawn.get(index);
				if (el) {
					el.remove();
					drawn.delete(index);
				}
			});
		}
		schedule();
	}

	function drawHead() {
		const allChecked = data.unchecked.size === 0;
		headEl.style.width = totalWidth + 'px';
		headEl.replaceChildren(
			h(
				'div',
				{ class: 'nbe-cell nbe-check', style: { width: CHECK_WIDTH + 'px' } },
				h('input', {
					type: 'checkbox',
					checked: allChecked,
					title: 'Check or uncheck every row',
					'aria-label': 'Check or uncheck every row',
					onchange: (e) => {
						data.unchecked = e.target.checked ? new Set() : new Set(data.ids);
						redraw();
						NBE.emit('checked');
					},
				})
			),
			...visible.map((col) => {
				const sort = NBE.filters.getSort();
				const arrow = !sort.preset && sort.field === col.key ? (sort.dir === 'desc' ? ' ˅' : ' ^') : '';
				return h(
					'button',
					{
						type: 'button',
						class: 'nbe-cell nbe-head-cell nbe-c-' + col.key.replace(/[^a-z0-9_]/gi, '-'),
						style: { width: offsets[col.key].width + 'px' },
						title: col.label,
						onclick: (e) => !resized && !e.target.closest('.nbe-resize') && headMenu(e.currentTarget, col),
					},
					h('span', { class: 'nbe-head-label' }, col.label + arrow),
					h('span', {
						class: 'nbe-resize',
						title: 'Drag to resize. Double-click to reset.',
						onmousedown: (e) => startResize(e, col),
						onclick: (e) => e.stopPropagation(),
						ondblclick: (e) => {
							e.stopPropagation();
							delete custom[col.key];
							saveWidths();
							drawAll();
						},
					})
				);
			})
		);
	}

	function headMenu(anchor, col) {
		let pop = null;
		const item = (name, label, action) =>
			h('button', { type: 'button', class: 'nbe-menu-item', onclick: () => { pop.close(false); action(); } }, h('i', { class: 'fa fa-fw fa-' + name, 'aria-hidden': 'true' }), ' ' + label);
		const items = [];
		if (!col.readonly) items.push(item('pencil-square-o', 'Edit All Checked Products', () => NBE.ensureOptions(col).then(() => NBE.emit('bulk', col), (err) => NBE.emit('error', err))));
		if (col.sortable) {
			items.push(item('sort-amount-asc', 'Sort Ascending', () => { NBE.filters.setSort({ field: col.key, dir: 'asc' }); NBE.emit('search'); }));
			items.push(item('sort-amount-desc', 'Sort Descending', () => { NBE.filters.setSort({ field: col.key, dir: 'desc' }); NBE.emit('search'); }));
		}
		items.push(item('eye-slash', 'Hide Column', () => NBE.emit('hide', col)));
		pop = NBE.popover(anchor, h('div', { class: 'nbe-menu' }, items));
		pop.panel.style.width = '220px';
	}

	function drawAll() {
		layout();
		bodyEl.style.height = data.ids.length * ROW + 'px';
		bodyEl.style.width = totalWidth + 'px';
		emptyEl.hidden = data.ids.length > 0;
		drawHead();
		redraw();
	}

	/* ---------- interaction ---------- */

	function onClick(e) {
		const rowNode = e.target.closest('.nbe-row');
		if (!rowNode) return;
		const id = Number(rowNode.dataset.id);
		const index = Number(rowNode.dataset.index);
		const cellNode = e.target.closest('.nbe-cell');
		if (!cellNode) return;

		if (cellNode.classList.contains('nbe-check')) {
			const box = cellNode.querySelector('input');
			if (e.target.closest('.nbe-open')) return;
			if (e.target !== box) box.checked = !box.checked;
			const range = e.shiftKey && lastChecked !== null ? [Math.min(lastChecked, index), Math.max(lastChecked, index)] : [index, index];
			for (let i = range[0]; i <= range[1]; i++) {
				if (box.checked) data.unchecked.delete(data.ids[i]);
				else data.unchecked.add(data.ids[i]);
			}
			lastChecked = index;
			if (range[0] !== range[1]) redraw();
			drawHead();
			NBE.emit('checked');
			return;
		}

		const col = NBE.col[cellNode.dataset.key];
		const row = data.rows.get(id);
		if (!col || !row) return;
		if (!NBE.editable(row, col)) return;
		if (col.type === 'checkbox') {
			e.preventDefault();
			NBE.edit([{ id, key: col.key, value: NBE.value(id, col.key) === 'yes' ? 'no' : 'yes' }]);
			return;
		}
		NBE.ensureOptions(col).then(() => NBE.emit('cell', { id, index, col }), (err) => NBE.emit('error', err));
	}

	/* ---------- public ---------- */

	NBE.grid = {
		get ROW() {
			return ROW;
		},
		mount(el) {
			headEl = h('div', { class: 'nbe-head' });
			bodyEl = h('div', { class: 'nbe-body', onclick: onClick });
			emptyEl = h('div', { class: 'nbe-empty', hidden: true }, 'No products match this filter.');
			gridEl = h('div', { class: 'nbe-grid', onscroll: schedule, tabIndex: 0 }, headEl, bodyEl, emptyEl);
			el.append(gridEl);
			window.addEventListener('resize', schedule);
			drawAll();
		},
		setHidden(keys) {
			hidden = new Set(keys);
			const before = ROW;
			layout();
			// Rows change height with the view; keep the same rows in sight.
			if (gridEl && before !== ROW) gridEl.scrollTop = Math.round((gridEl.scrollTop / before) * ROW);
			// A view that shows columns not fetched yet reloads the rows on screen; edits are kept.
			NBE.setFields(visible.map((col) => col.key));
			if (gridEl) drawAll();
		},
		hidden: () => [...hidden],
		visible: () => visible,
		body: () => bodyEl,
		el: () => gridEl,
		/** Position of a cell inside the grid body, for placing an editor over it. */
		rect(index, key) {
			return { left: offsets[key].left, top: index * ROW, width: offsets[key].width, height: ROW };
		},
		/** Scrolls a cell into view (loading its rows if needed). */
		async reveal(index, key) {
			const top = index * ROW;
			const viewTop = gridEl.scrollTop + ROW; // below the sticky header
			if (top < viewTop) gridEl.scrollTop = Math.max(0, top - ROW);
			else if (top + ROW > gridEl.scrollTop + gridEl.clientHeight) gridEl.scrollTop = top + ROW * 2 - gridEl.clientHeight;
			const at = offsets[key];
			if (at) {
				if (at.left < gridEl.scrollLeft + CHECK_WIDTH) gridEl.scrollLeft = Math.max(0, at.left - CHECK_WIDTH);
				else if (at.left + at.width > gridEl.scrollLeft + gridEl.clientWidth) gridEl.scrollLeft = at.left + at.width - gridEl.clientWidth + 8;
			}
			const chunk = Math.floor(index / NBE.chunkSize);
			if (!data.rows.has(data.ids[index]) && !data.answered.has(chunk)) await NBE.loadChunk(chunk);
			render();
		},
		redraw,
		drawHead,
	};

	NBE.on('result', () => {
		if (!gridEl) return;
		lastChecked = null;
		gridEl.scrollTop = 0;
		drawAll();
	});
	NBE.on('rows', (chunk) => {
		const from = chunk * NBE.chunkSize;
		for (const [index, el] of drawn) {
			if (index >= from && index < from + NBE.chunkSize) {
				el.remove();
				drawn.delete(index);
			}
		}
		schedule();
	});
	NBE.on('dirty', (ids) => redraw(ids));
	NBE.on('options', () => redraw());
})();
