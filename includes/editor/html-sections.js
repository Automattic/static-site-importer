(function () {
	'use strict';
	const { createElement: el, Fragment, useCallback, useEffect, useState } = wp.element;
	const { BlockControls, LinkControl, MediaUpload, MediaUploadCheck } = wp.blockEditor;
	const { Button, Modal, SelectControl, TextControl, ToolbarButton, ToolbarGroup } = wp.components;
	const { useRegistry, useSelect } = wp.data;
	const { __ } = wp.i18n;
	const store = 'core/block-editor';
	const slot = 'wp-inner-block-slot';
	const htmlNS = 'http://www.w3.org/1999/xhtml';
	const voidTag = /^(area|base|br|col|embed|hr|img|input|link|meta|param|source|track|wbr)$/;
	const opaque = /^(script|style|textarea|title|iframe|xmp|noembed|noframes|noscript|plaintext|template)$/;
	const escape = (value) => value.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
	const quote = (value) => escape(value).replace(/"/g, '&quot;').replace(/'/g, '&#39;');
	const unavailable = () => __('This HTML cannot be edited here. Use Edit code.', 'static-site-importer');

	// A deliberately strict lexer, not an HTML parser. Every lexical child must
	// correspond to a browser child at the same position, or we decline editing.
	// Offsets never come from the DOM and can only address one source fragment.
	function sourceTree(parts) {
		const root = { children: [] };
		const stack = [root];
		let order = 0;
		for (let part = 0; part < parts.length; part++) {
			const source = parts[part];
			if (source === null) {
				stack.at(-1).children.push({ tag: slot, order: order++ });
				continue;
			}
			const token = /<!--(?:[^-]|-(?!->))*-->|<\/?[a-z][\w:-]*(?:[^<>"']|"[^"]*"|'[^']*')*>|[^<]+/giy;
			for (let start = 0; start < source.length;) {
				const match = token.exec(source);
				if (!match) {
					return null;
				}
				const raw = match[0];
				const end = token.lastIndex;
				const children = stack.at(-1).children;
				const name = /^<(\/?)([a-z][\w:-]*)/i.exec(raw);
				if (!name) {
					children.push({ raw, part, start, end, comment: raw.startsWith('<!--') });
				} else {
					const tag = name[2].toLowerCase();
					if (tag === slot || opaque.test(tag)) {
						return null;
					}
					if (name[1]) {
						if (stack.length === 1 || stack.pop().tag !== tag || !/^\s*>$/.test(raw.slice(name[0].length))) {
							return null;
						}
					} else {
						const attrs = new Map();
						const attr = /\s+([^\s/<>="'`]+)(?:\s*=\s*("[^"]*"|'[^']*'|[^\s<>="'`]+))?/gy;
						attr.lastIndex = name[0].length;
						let tail = attr.lastIndex;
						for (let a; (a = attr.exec(raw)); tail = attr.lastIndex) {
							const key = a[1].toLowerCase();
							if (attrs.has(key)) {
								return null;
							}
							const at = start + attr.lastIndex - (a[2]?.length || 0);
							const delimiter = /^['"]/.test(a[2] || '') ? 1 : 0;
							attrs.set(key, { part, start: at + delimiter, end: start + attr.lastIndex - delimiter,
								from: start + a.index, to: start + attr.lastIndex, value: a[2], delimiter });
						}
						if (!/^\s*\/?>$/.test(raw.slice(tail))) {
							return null;
						}
						const foreign = tag === 'svg' || tag === 'math' || stack.at(-1).foreign;
						const entry = { tag, attrs, raw, part, insert: start + tail, children: [], foreign };
						children.push(entry);
						if (!(foreign ? /\/\s*>$/.test(raw.slice(tail)) : voidTag.test(tag))) {
							stack.push(entry);
						}
					}
				}
				start = end;
			}
		}
		return stack.length === 1 ? root : null;
	}

	function mapCanvas(canvas, parts) {
		const root = sourceTree(parts);
		if (!root) {
			return [];
		}
		const decoder = canvas.ownerDocument.createElement('textarea');
		const decode = (raw) => {
			decoder.innerHTML = raw;
			return decoder.textContent;
		};
		const targets = [];
		const elements = new Map();
		const probe = canvas.ownerDocument.createElement('template');
		const matchesAttributes = (node, entry, names) => {
			// Parse just this opening tag in an inert template. Attribute entity
			// decoding is not the same as text decoding (e.g. &not followed by =).
			probe.innerHTML = entry.raw;
			const parsed = probe.content.firstElementChild;
			return parsed?.localName === entry.tag && names.every((name) => parsed.getAttribute(name) === node.getAttribute(name));
		};
		const visible = (node) => node.getClientRects().length && !node.closest('[hidden],[aria-hidden="true"],[inert]') &&
			node.ownerDocument.defaultView.getComputedStyle(node).visibility === 'visible';
		function walk(parent, entries) {
			if (parent.childNodes.length !== entries.length) {
				return false;
			}
			return entries.every((entry, index) => {
				const node = parent.childNodes[index];
				if (entry.comment) {
					return node.nodeType === 8 && node.data === entry.raw.slice(4, -3).replace(/\r\n?/g, '\n');
				}
				if (!entry.tag) {
					const value = decode(entry.raw);
					if (node.nodeType !== 3 || node.data !== value) {
						return false;
					}
					if (value.trim() && parent.namespaceURI === htmlNS && visible(parent) &&
						!parent.closest('svg,math,select,option,button:disabled,[contenteditable="true"]')) {
						const { part, start, end } = entry;
						targets.push({ kind: 'text', node: parent, text: node, value, range: { part, start, end }, raw: entry.raw, decode });
					}
					return true;
				}
				if (node.nodeType !== 1 || node.localName.toLowerCase() !== entry.tag) {
					return false;
				}
				if (entry.tag === slot) {
					return node.getAttribute('data-slot-index') === String(entry.order);
				}
				elements.set(node, entry);
				if (node.namespaceURI === htmlNS && visible(node)) {
					if (entry.tag === 'a' && entry.attrs.has('href') && matchesAttributes(node, entry, ['href'])) {
						targets.push({ kind: 'link', node, entry, value: node.getAttribute('href') });
					}
					if (entry.tag === 'img' && matchesAttributes(node, entry, ['src', 'alt', 'srcset', 'sizes'])) {
						targets.push({ kind: 'image', node, entry, value: node.getAttribute('alt') || '' });
					}
				}
				return walk(node, entry.children);
			});
		}
		if (!walk(canvas, root.children)) {
			return [];
		}
		const editableTargets = targets.filter((target) => {
			if (target.kind !== 'image' || target.node.parentElement.localName !== 'picture') {
				return true;
			}
			const sources = [...target.node.parentElement.children].filter((node) => node.localName === 'source');
			target.sources = sources.map((node) => elements.get(node));
			return sources.every((node, index) => matchesAttributes(node, target.sources[index], ['src', 'srcset', 'sizes']));
		});
		const names = {
			image: __('Image', 'static-site-importer'),
			link: __('Link address', 'static-site-importer'),
			text: __('Text', 'static-site-importer'),
		};
		return editableTargets.map((target, index) => ({ ...target, label: `${index + 1}. ${names[target.kind]}: ${(
			target.kind !== 'text' && target.node.getAttribute('aria-label') || target.value.trim() || target.node.getAttribute('src') || target.node.localName
		).slice(0, 70)}` }));
	}

	function attribute(entry, name, value) {
		const attr = entry.attrs.get(name);
		if (!attr) {
			return { part: entry.part, start: entry.insert, end: entry.insert, value: ` ${name}="${quote(value)}"` };
		}
		if (value === null) {
			return { part: attr.part, start: attr.from, end: attr.to, value: '' };
		}
		if (attr.delimiter) {
			return { ...attr, value: quote(value) };
		}
		return { ...attr, value: attr.value === undefined ? `="${quote(value)}"` : `"${quote(value)}"` };
	}

	// Retain the spelling of unchanged text (including entities). A reference
	// expanding to multiple characters is indivisible when one of them changes.
	function textChange(target, value) {
		const units = target.raw.match(/&(?:#[xX][\da-fA-F]+;?|#\d+;?|[a-zA-Z][a-zA-Z\d]*;?)|\r\n|[\s\S]/gu) || [];
		const intended = value;
		const decoded = units.map((raw) => /^&|\r/.test(raw) ? target.decode(raw) : raw);
		let { start, end } = target.range;
		if (decoded.join('') === target.value) {
			let first = 0, last = units.length, left = 0, right = value.length;
			while (first < last && value.startsWith(decoded[first], left)) {
				start += units[first].length;
				left += decoded[first++].length;
			}
			while (first < last && right - decoded[last - 1].length >= left && value.endsWith(decoded[last - 1], right)) {
				end -= units[--last].length;
				right -= decoded[last].length;
			}
			const replacement = escape(value.slice(left, right));
			const next = target.raw.slice(0, start - target.range.start) + replacement + target.raw.slice(end - target.range.start);
			if (target.decode(next) === intended) {
				return { ...target.range, start, end, value: replacement };
			}
		}
		return null;
	}

	function EditorDialog({ targets, initial, select, close, commit }) {
		const [index, choose] = useState(initial);
		const target = targets[index];
		const [value, setValue] = useState(target.value);
		const [media, setMedia] = useState(null);
		const [error, setError] = useState('');
		const apply = (link) => {
			// LinkControl owns URL validation and normalization. It does not
			// reject every executable scheme on every supported core version.
			if (link && /^(?:javascript|vbscript|data):/i.test(link.replace(/[\x00-\x20]/g, ''))) {
				setError(__('This link address is not allowed.', 'static-site-importer'));
				return;
			}
			const changes = [];
			if (target.kind === 'text' && value !== target.value) {
				const change = textChange(target, value);
				if (!change) {
					return commit(null);
				}
				changes.push(change);
			}
			if (target.kind === 'link' && link !== target.value) {
				changes.push(attribute(target.entry, 'href', link));
			}
			if (target.kind === 'image') {
				if (value !== target.value) {
					changes.push(attribute(target.entry, 'alt', value));
				}
				if (media?.url) {
					if (media.url !== target.node.getAttribute('src')) {
						changes.push(attribute(target.entry, 'src', media.url));
					}
					for (const entry of [target.entry, ...(target.sources || [])]) {
						for (const name of ['srcset', 'sizes', ...(entry === target.entry ? [] : ['src'])]) {
							if (entry.attrs.has(name)) {
								changes.push(attribute(entry, name, null));
							}
						}
					}
				}
			}
			commit(changes);
		};
		return el(Modal, { title: target.label, onRequestClose: close },
			el(SelectControl, { label: __('Section element', 'static-site-importer'), value: String(index), options: targets.map((item, i) => ({ label: item.label, value: String(i) })),
				onChange: (next) => {
					choose(Number(next));
					select(targets[next].label);
					setValue(targets[next].value);
					setMedia(null);
					setError('');
				} }),
			target.kind === 'link' ? el(LinkControl, { key: `${index}:${error}`, value: { url: target.value }, forceIsEditingLink: true,
				settings: [], onChange: ({ url }) => apply(url) }) : el('form', { onSubmit: (event) => {
				event.preventDefault();
				apply();
			} },
			el(TextControl, { label: target.kind === 'image' ? __('Alternative text', 'static-site-importer') : __('Text', 'static-site-importer'), value, onChange: setValue }),
			target.kind === 'image' && el(MediaUploadCheck, null, el(MediaUpload, { allowedTypes: ['image'],
				onSelect: (image) => {
					setMedia(image);
					setValue(image.alt || '');
				},
				render: ({ open }) => el(Button, { variant: 'secondary', onClick: open }, media?.filename || __('Choose image', 'static-site-importer')) })),
			el(Button, { type: 'submit', variant: 'primary' }, __('Apply', 'static-site-importer'))),
			error && el('p', { role: 'alert' }, error),
			el(Button, { onClick: close }, __('Cancel', 'static-site-importer')));
	}

	function SectionEdit({ Edit, props }) {
		const { clientId, isSelected } = props;
		const registry = useRegistry();
		const [dialog, setDialog] = useState(null);
		const [label, setLabel] = useState('');
		const [notice, setNotice] = useState('');
		const parts = useSelect((select) => {
			const editor = select(store);
			return editor.getSettings().__experimentalCanUserUseUnfilteredHTML === true && editor.getBlock(clientId)?.innerContent;
		}, [clientId]);
		const canvas = useCallback(() => {
			const editorFrame = document.querySelector('iframe[name="editor-canvas"]');
			const id = `block-${clientId}`;
			return (editorFrame?.contentDocument?.getElementById(id) || document.getElementById(id))
				?.querySelector(':scope > .block-editor-inner-content');
		}, [clientId]);
		const open = useCallback((event) => {
			const content = canvas();
			if (!content || !Array.isArray(parts)) {
				setNotice(unavailable());
				return;
			}
			if (event?.target.closest(slot)) {
				return;
			}
			const targets = mapCanvas(content, parts);
			let index = 0;
			if (event) {
				const node = event.target;
				event.preventDefault();
				event.stopPropagation();
				const range = content.ownerDocument.caretRangeFromPoint?.(event.clientX, event.clientY);
				index = targets.findIndex((item) => item.kind === 'image' && item.node === node);
				if (index < 0) {
					index = targets.findIndex((item) => item.text && item.node.contains(node) && item.text === range?.startContainer);
				}
				if (index < 0) {
					index = targets.findIndex((item) => item.kind === 'link' && item.node === node.closest('a'));
				}
				if (index < 0) {
					const direct = targets.filter((item) => item.node === node);
					if (direct.length === 1) {
						index = targets.indexOf(direct[0]);
					}
				}
				registry.dispatch(store).selectBlock(clientId, null);
			}
			setNotice(index < 0 || !targets.length ? unavailable() : '');
			if (index < 0 || !targets.length) {
				return;
			}
			setLabel(targets[index].label);
			setDialog({ targets, index, parts });
		}, [canvas, clientId, parts, registry]);
		useEffect(() => {
			const content = canvas();
			if (!Array.isArray(parts) || !content) {
				return;
			}
			content.addEventListener('click', open, true);
			content.setAttribute('data-ssi-html-section-edit', '');
			return () => {
				content.removeEventListener('click', open, true);
				content.removeAttribute('data-ssi-html-section-edit');
			};
		}, [canvas, open, parts]);
		const commit = (changes) => {
			setDialog(null);
			const editor = registry.select(store);
			if (editor.getBlock(clientId)?.innerContent !== dialog.parts || !editor.getSettings().__experimentalCanUserUseUnfilteredHTML) {
				setNotice(__('The section changed. Select the element again.', 'static-site-importer'));
				return;
			}
			if (!changes) {
				return setNotice(unavailable());
			}
			if (!changes.length) {
				return;
			}
			const next = dialog.parts.slice();
			for (const { part, start, end, value } of changes.sort((a, b) => b.start - a.start || b.end - a.end)) {
				next[part] = next[part].slice(0, start) + value + next[part].slice(end);
			}
			registry.dispatch(store).updateBlock(clientId, { innerContent: next });
		};
		return el(Fragment, null,
			el(Edit, props),
			Array.isArray(parts) && isSelected && el(BlockControls, null, el(ToolbarGroup, null,
				el(ToolbarButton, { onClick: () => open() }, notice || label || __('Edit section element', 'static-site-importer')))),
			dialog && el(EditorDialog, { targets: dialog.targets, initial: dialog.index, select: setLabel, close: () => setDialog(null), commit }));
	}

	wp.hooks.addFilter('editor.BlockEdit', 'static-site-importer/html-sections', (Edit) => (props) => (
		props.name === 'core/html' ? el(SectionEdit, { Edit, props }) : el(Edit, props)
	));
})();
