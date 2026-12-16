/* Nexus Bulk Edit: dialogs, the multi-choice picker and the media frame. */
(function () {
	'use strict';
	const NBE = window.NBE;
	const h = NBE.h;

	/* ---------- dialog ---------- */

	/**
	 * @param {{title:string, body:Node|Node[], buttons?:Array<{label:string, primary?:boolean, danger?:boolean, action?:Function}>, wide?:boolean}} options
	 * A button's action may return false to keep the dialog open.
	 */
	NBE.dialog = function dialog(options) {
		const previous = document.activeElement;
		let running = false;
		const close = () => {
			overlay.remove();
			document.removeEventListener('keydown', onKey, true);
			if (previous && previous.focus) previous.focus();
		};
		const buttons = (options.buttons || [{ label: 'Close' }]).map((button) =>
			h(
				'button',
				{
					type: 'button',
					class: 'button' + (button.primary ? ' button-primary' : '') + (button.danger ? ' nbe-danger' : ''),
					onclick: async () => {
						if (running) return;
						// While an action runs the dialog cannot be closed or clicked again, so it cannot run twice.
						running = true;
						buttons.forEach((b) => (b.disabled = true));
						let result;
						try {
							result = button.action ? await button.action() : undefined;
						} finally {
							running = false;
							buttons.forEach((b) => (b.disabled = false));
						}
						if (result !== false) close();
					},
				},
				button.label
			)
		);
		const box = h(
			'div',
			{ class: 'nbe-dialog' + (options.wide ? ' nbe-dialog-wide' : '') + (options.bar ? ' nbe-dialog-bar' : ''), role: 'dialog', 'aria-modal': 'true', 'aria-label': options.title },
			h('h2', {}, options.bar ? h('i', { class: 'fa fa-database', 'aria-hidden': 'true' }) : null, options.bar ? ' ' : null, options.title),
			h('div', { class: 'nbe-dialog-body' }, options.body),
			h('div', { class: 'nbe-dialog-buttons' }, buttons)
		);
		const overlay = h('div', { class: 'nbe-overlay', onmousedown: (e) => e.target === overlay && !running && close() }, box);
		const onKey = (e) => {
			// Only the dialog on top answers Escape, and not while the media library is open over it.
			if (e.key === 'Escape' && overlay === [...document.querySelectorAll('.nbe-overlay')].pop() && !document.querySelector('.media-modal:not([style*="display: none"])')) {
				e.stopImmediatePropagation();
				if (!running) close();
			}
		};
		document.addEventListener('keydown', onKey, true);
		document.body.append(overlay);
		const first = box.querySelector('input, select, textarea, button');
		if (first) first.focus();
		return { close, box };
	};

	NBE.alert = (title, message) => NBE.dialog({ title, body: h('p', {}, message) });

	NBE.confirm = (title, message, label, danger) =>
		new Promise((resolve) => {
			let answered = false;
			const d = NBE.dialog({
				title,
				body: h('p', {}, message),
				buttons: [
					{ label: 'Cancel', action: () => { answered = true; resolve(false); } },
					{ label: label || 'OK', primary: !danger, danger, action: () => { answered = true; resolve(true); } },
				],
			});
			// Closing with Escape or a click outside counts as "no".
			const observer = new MutationObserver(() => {
				if (!document.body.contains(d.box)) {
					observer.disconnect();
					if (!answered) resolve(false);
				}
			});
			observer.observe(document.body, { childList: true });
		});

	NBE.prompt = (title, label, value) =>
		new Promise((resolve) => {
			const input = h('input', { type: 'text', class: 'regular-text', value: value || '' });
			let answered = false;
			const ok = () => {
				if (!input.value.trim()) return false;
				answered = true;
				resolve(input.value.trim());
			};
			const d = NBE.dialog({
				title,
				body: h('label', { class: 'nbe-field' }, h('span', {}, label), input),
				buttons: [
					{ label: 'Cancel', action: () => { answered = true; resolve(null); } },
					{ label: 'OK', primary: true, action: ok },
				],
			});
			input.addEventListener('keydown', (e) => {
				if (e.key === 'Enter' && ok() !== false) d.close();
			});
			const observer = new MutationObserver(() => {
				if (!document.body.contains(d.box)) {
					observer.disconnect();
					if (!answered) resolve(null);
				}
			});
			observer.observe(document.body, { childList: true });
			input.select();
		});

	/* ---------- multi-choice list ---------- */

	/**
	 * A searchable checkbox list. Returns { el, get() }.
	 * Only the first 300 matches are drawn, so long term lists stay quick.
	 */
	NBE.choiceList = function choiceList(pairs, selected, onChange) {
		const chosen = new Set((selected || []).map(String));
		const search = h('input', { type: 'search', class: 'nbe-choice-search', placeholder: 'Search…' });
		const list = h('div', { class: 'nbe-choice-list' });
		const note = h('div', { class: 'nbe-choice-note' });
		const draw = () => {
			const needle = search.value.trim().toLowerCase();
			const matches = pairs.filter(([, label]) => !needle || String(label).toLowerCase().includes(needle));
			list.replaceChildren(
				...matches.slice(0, 300).map(([value, label]) =>
					h(
						'label',
						{ class: 'nbe-choice' },
						h('input', {
							type: 'checkbox',
							checked: chosen.has(String(value)),
							onchange: (e) => {
								if (e.target.checked) chosen.add(String(value));
								else chosen.delete(String(value));
								update();
							},
						}),
						h('span', {}, label)
					)
				)
			);
			update(matches.length);
		};
		let lastTotal = pairs.length;
		const update = (total) => {
			if (total !== undefined) lastTotal = total;
			note.textContent = chosen.size + ' selected' + (lastTotal > 300 ? ' · showing 300 of ' + lastTotal + ', search to narrow' : '');
			if (onChange) onChange(get());
		};
		// A selected value the list does not contain (the list can be a little behind the shop) is kept
		// as it was given, so opening and closing the picker never removes it.
		const known = new Set(pairs.map(([value]) => String(value)));
		const extras = (selected || []).filter((value) => !known.has(String(value)));
		const get = () => pairs.filter(([value]) => chosen.has(String(value))).map(([value]) => value).concat(extras.filter((value) => chosen.has(String(value))));
		search.addEventListener('input', draw);
		const all = h('button', { type: 'button', class: 'button-link', onclick: () => { pairs.forEach(([v]) => chosen.add(String(v))); draw(); } }, 'Select all');
		const none = h('button', { type: 'button', class: 'button-link', onclick: () => { chosen.clear(); draw(); } }, 'Select none');
		const el = h('div', { class: 'nbe-choices' }, search, h('div', { class: 'nbe-choice-tools' }, all, ' · ', none), list, note);
		draw();
		return { el, get, focus: () => search.focus() };
	};

	/** A floating panel anchored under an element; closes on outside click or Escape. */
	NBE.popover = function popover(anchor, content, onClose) {
		const rect = anchor.getBoundingClientRect();
		const panel = h('div', { class: 'nbe-popover' }, content);
		document.body.append(panel);
		const width = Math.max(rect.width, 280);
		panel.style.width = width + 'px';
		panel.style.left = Math.max(8, Math.min(rect.left, window.innerWidth - width - 8)) + 'px';
		const below = window.innerHeight - rect.bottom;
		if (below < 320 && rect.top > below) {
			panel.style.bottom = window.innerHeight - rect.top + 2 + 'px';
		} else {
			panel.style.top = rect.bottom + 2 + 'px';
		}
		let closed = false;
		const close = (commit = true) => {
			if (closed) return;
			closed = true;
			panel.remove();
			document.removeEventListener('mousedown', outside, true);
			document.removeEventListener('keydown', key, true);
			if (onClose) onClose(commit);
		};
		const outside = (e) => {
			if (!panel.contains(e.target)) close(true);
		};
		const key = (e) => {
			if (e.key === 'Escape') {
				e.stopPropagation();
				close(false);
			}
		};
		setTimeout(() => {
			document.addEventListener('mousedown', outside, true);
			document.addEventListener('keydown', key, true);
		});
		return { close, panel };
	};

	/* ---------- media ---------- */

	NBE.pickMedia = function pickMedia(multiple) {
		return new Promise((resolve) => {
			const frame = window.wp.media({ title: multiple ? 'Choose images' : 'Choose an image', library: { type: 'image' }, multiple: !!multiple });
			let picked = false;
			frame.on('select', () => {
				picked = true;
				const items = frame.state().get('selection').toJSON();
				items.forEach((item) => {
					const sizes = item.sizes || {};
					NBE.data.images[String(item.id)] = (sizes.thumbnail || sizes.full || { url: item.url }).url;
				});
				resolve(items.map((item) => String(item.id)));
			});
			frame.on('close', () => setTimeout(() => !picked && resolve(null)));
			frame.open();
		});
	};
})();
