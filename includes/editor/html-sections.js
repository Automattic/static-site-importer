(function () {
	'use strict';
	const { createElement: el, Fragment, useLayoutEffect, useRef, useState } = wp.element;
	const { BlockControls, LinkControl, MediaReplaceFlow } = wp.blockEditor;
	const { MenuItem, Popover, TextControl, ToolbarButton, ToolbarDropdownMenu, ToolbarGroup } = wp.components;
	const { useRegistry, useSelect } = wp.data;
	const { __ } = wp.i18n;
	const store = 'core/block-editor';
	const slot = 'wp-inner-block-slot';
	const htmlNS = 'http://www.w3.org/1999/xhtml';
	const voidTag = /^(area|base|br|col|embed|hr|img|input|link|meta|param|source|track|wbr)$/;
	const rawText = /^(script|style|textarea|title|iframe|xmp|noembed|noframes|noscript|plaintext)$/;
	const closed = /^(template|select|object|video|audio|canvas|datalist)$/;
	const escape = (value) => value.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
	const quote = (value) => escape(value).replace(/"/g, '&quot;').replace(/'/g, '&#39;');
	const unavailable = () => __('This HTML cannot be edited here. Use Edit code.', 'static-site-importer');

	// A lexer, not an HTML parser. Only aligned canvas children can be edited.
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
			const token = /<!--[\s\S]*?-->|<\/?[a-z][\w:-]*(?:[^<>"']|"[^"]*"|'[^']*')*>|(?:[^<]|<(?!\/?[a-z]|!--))+/giy;
			for (let start = 0; start < source.length;) {
				const match = token.exec(source);
				if (!match) {
					return null;
				}
				const raw = match[0];
				let end = token.lastIndex;
				const children = stack.at(-1).children;
				const name = /^<(\/?)([a-z][\w:-]*)/i.exec(raw);
				if (!name) {
					children.push({ raw, part, start, end, comment: raw.startsWith('<!--') });
				} else {
					const tag = name[2].toLowerCase();
					if (name[1]) {
						const index = stack.findLastIndex((entry) => entry.tag === tag);
						if (index > 0) {
							stack[index].leaf ||= index !== stack.length - 1;
							stack.length = index;
						}
					} else {
						const attrs = new Map();
						const attr = /\s+([^\s/<>="'`]+)(?:\s*=\s*("[^"]*"|'[^']*'|[^\s<>="'`]+))?/gy;
						attr.lastIndex = name[0].length;
						let tail = attr.lastIndex, ambiguous = false;
						for (let a; (a = attr.exec(raw)); tail = attr.lastIndex) {
							const key = a[1].toLowerCase();
							ambiguous ||= attrs.has(key);
							const at = start + attr.lastIndex - (a[2]?.length || 0);
							const delimiter = /^['"]/.test(a[2] || '') ? 1 : 0;
							attrs.set(key, { part, start: at + delimiter, end: start + attr.lastIndex - delimiter,
								from: start + a.index, to: start + attr.lastIndex, value: a[2], delimiter });
						}
						const foreign = tag === 'svg' || tag === 'math' || stack.at(-1).foreign;
						const isRaw = !foreign && rawText.test(tag);
						const leaf = isRaw || closed.test(tag) || ambiguous || tag === slot || !/^\s*\/?>$/.test(raw.slice(tail));
						const entry = { tag, attrs, raw, part, insert: start + tail, children: [], foreign, leaf };
						children.push(entry);
						if (isRaw) {
							const close = new RegExp(`</${tag}(?=[\\t\\n\\f\\r />])(?:[^>"']|"[^"]*"|'[^']*')*>`, 'gi');
							close.lastIndex = end;
							end = tag !== 'plaintext' && close.test(source) ? close.lastIndex : source.length;
							token.lastIndex = end;
						} else if (!(foreign ? /\/\s*>$/.test(raw.slice(tail)) : voidTag.test(tag))) {
							stack.push(entry);
						}
					}
				}
				start = end;
			}
		}
		if (stack[1]) {stack[1].leaf = true;}
		return root;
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
		const matchesAttributes = (node, entry) => {
			// Parse just this opening tag in an inert template. Attribute entity
			// decoding is not the same as text decoding (e.g. &not followed by =).
			probe.innerHTML = entry.raw;
			const parsed = probe.content.firstElementChild;
			if (parsed?.localName !== entry.tag) {return false;}
			const attrs = [...parsed.attributes].filter(({ name }) => !name.startsWith('on'));
			return [...node.attributes].filter(({ name }) => name !== 'data-ssi-html-image-selected').length === attrs.length && attrs.every(({ name, value }) => node.getAttribute(name) === value);
		};
		const visible = (node) => node.getClientRects().length && !node.closest('[hidden],[inert]') &&
			node.ownerDocument.defaultView.getComputedStyle(node).visibility === 'visible';
		const matches = (node, entry) => {
			if (!entry.tag) {return entry.comment ? node.nodeType === 8 && node.data === entry.raw.slice(4, -3).replace(/\r\n?/g, '\n') : node.nodeType === 3 && node.data === decode(entry.raw);}
			if (node.nodeType !== 1 || node.localName.toLowerCase() !== entry.tag) {return false;}
			if (entry.tag === slot) {return node.getAttribute('data-slot-index') === String(entry.order);}
			return matchesAttributes(node, entry);
		};
		function walk(parent, entries) {
			const nodes = [...parent.childNodes];
			// Core removes HTML scripts. Do not expect their fallback contents in the canvas.
			if (!nodes.some((node) => node.localName === 'script' && node.namespaceURI === htmlNS)) {
				entries = entries.filter(({ tag, foreign }) => tag !== 'script' || foreign);
			}
			const aligned = nodes.length === entries.length && entries.every((entry, i) => matches(nodes[i], entry));
			// If siblings no longer line up, recover only ordered, unambiguous matches.
			const pairs = aligned ? entries.map((entry, i) => [entry, i]) : entries.flatMap((entry) => {
				const indexes = nodes.map((node, i) => matches(node, entry) ? i : -1).filter((i) => i >= 0);
				return indexes.length === 1 && entries.filter((other) => matches(nodes[indexes[0]], other)).length === 1 ? [[entry, indexes[0]]] : [];
			});
			if (pairs.some(([, i], j) => j && pairs[j - 1][1] >= i)) {return;}
			for (const [entry, i] of pairs) {
				const node = nodes[i];
				if (entry.leaf || entry.comment || entry.tag === slot || entry.foreign) {continue;}
				if (!entry.tag) {
					if (aligned && parent.namespaceURI === htmlNS && visible(parent) && !canvas.contains(parent.closest('[contenteditable]')) && !parent.querySelector(slot)) {
						const { part, start, end, raw } = entry;
						targets.push({ kind: 'text', node: parent, text: node, value: node.data, range: { part, start, end }, raw, decode });
					}
					continue;
				}
				elements.set(node, entry);
				if (entry.tag === 'a' && node.namespaceURI === htmlNS && visible(node) && entry.attrs.has('href')) {targets.push({ kind: 'link', node, entry, value: node.getAttribute('href') });}
				if (entry.tag === 'img' && node.namespaceURI === htmlNS && visible(node)) {targets.push({ kind: 'image', node, entry, value: node.getAttribute('alt') || '' });}
				walk(node, entry.children);
			}
		}
		walk(canvas, root.children);
		const editableTargets = targets.filter((target) => {
			if (target.kind !== 'image' || target.node.parentElement.localName !== 'picture') {
				return true;
			}
			const sources = [...target.node.parentElement.children].filter((node) => node.localName === 'source');
			target.sources = sources.map((node) => elements.get(node));
			return target.sources.every(Boolean) && target.sources.length === elements.get(target.node.parentElement)?.children.filter((entry) => entry.tag === 'source').length;
		});
		return editableTargets.filter((target) => !target.text || (target.value.trim() && editableTargets.find((item) => item.text && item.node === target.node && item.value.trim()) === target)).map((target) => ({ ...target,
			runs: target.text && targets.filter((item) => item.text && item.node === target.node),
		}));
	}

	function targetName({ kind, node, value }) {
		const name = (node.getAttribute('aria-label') || (kind === 'link' ? node.innerText || node.querySelector('img')?.alt : value)?.trim() || value || node.getAttribute('src') || '').slice(0, 70);
		if (kind === 'text') {return name;}
		if (kind === 'link') {
			/* translators: %s: link label or address. */
			return name ? wp.i18n.sprintf(__('Link: %s', 'static-site-importer'), name) : __('Link', 'static-site-importer');
		}
		/* translators: %s: image description or address. */
		return name ? wp.i18n.sprintf(__('Image: %s', 'static-site-importer'), name) : __('Image', 'static-site-importer');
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

	// Keep the editing host and its children in place. Browser edits that change
	// the structure are rolled back, not translated to source HTML.
	function editText(target, caret, openLink, finish) {
		const { node, runs } = target, doc = node.ownerDocument;
		const selection = doc.getSelection();
		const data = new Map(runs.map(({ text, value }) => [text, value]));
		const editable = node.getAttribute('contenteditable');
		const tabIndex = node.getAttribute('tabindex');
		node.setAttribute('tabindex', '-1');
		node.setAttribute('data-ssi-html-typing', '');
		node.setAttribute('contenteditable', 'plaintext-only');
		if (node.contentEditable !== 'plaintext-only') {node.contentEditable = 'true';}
		const listeners = new AbortController();
		const on = (type, callback) => node.addEventListener(type, callback, { signal: listeners.signal, capture: true });
		const mutations = [];
		const watch = new doc.defaultView.MutationObserver((records) => mutations.push(...records));
		watch.observe(node, { subtree: true, childList: true, attributes: true, attributeOldValue: true, characterData: true, characterDataOldValue: true });
		const close = (apply) => {
			listeners.abort();
			mutations.push(...watch.takeRecords());
			watch.disconnect();
			// Attributes are restored below and never read back into the source.
			const invalid = mutations.some((record) => record.type === 'childList' ||
				(record.type === 'characterData' && !data.has(record.target)));
			const changes = apply && !invalid ? runs.filter(({ text, value }) => text.data !== value).map((run) => textChange(run, run.text.data)) : [];
			// Restore the preview before core renders the new source (or on cancel).
			for (const record of mutations.reverse()) {
				const subject = record.target;
				if (record.type === 'characterData') {subject.data = record.oldValue;}
				if (record.type === 'attributes') {
					if (record.oldValue === null) {subject.removeAttribute(record.attributeName);}
					else {subject.setAttribute(record.attributeName, record.oldValue);}
				}
				if (record.type === 'childList') {
					for (const child of record.addedNodes) {child.remove();}
					for (const child of record.removedNodes) {subject.insertBefore(child, record.nextSibling);}
				}
			}
			node.removeAttribute('data-ssi-html-typing');
			if (tabIndex === null) {node.removeAttribute('tabindex');}
			else {node.setAttribute('tabindex', tabIndex);}
			if (editable === null) {node.removeAttribute('contenteditable');}
			else {node.setAttribute('contenteditable', editable);}
			finish(changes.includes(null) ? null : changes, invalid);
		};
		// Plain replacements inside one mapped run, including deleting its last
		// character. Do not let the browser replace an empty run with a <br>.
		const replace = (range, value) => {
			if (!range || range.startContainer !== range.endContainer) {return;}
			const { startContainer: text, startOffset: start, endOffset: end } = range;
			if (!data.has(text)) {return;}
			text.replaceData(start, end - start, value);
			selection.collapse(text, start + value.length);
		};
		on('beforeinput', (event) => {
			event.stopPropagation();
			if (event.isComposing) {return;}
			event.preventDefault();
			const { inputType } = event;
			if (!/^(insertText|insertReplacementText|delete.*)$/.test(inputType)) {return;}
			const targetRange = event.getTargetRanges?.()[0];
			if (!targetRange && selection.isCollapsed && /^delete.*(?:Backward|Forward)$/.test(inputType)) {
				selection.modify?.('extend', inputType.endsWith('Backward') ? 'backward' : 'forward', inputType.includes('Word') ? 'word' : 'character');
			}
			replace(targetRange || (selection.rangeCount && selection.getRangeAt(0)), event.data || '');
		});
		on('paste', (event) => {
			event.preventDefault();
			event.stopPropagation();
			replace(selection.rangeCount && selection.getRangeAt(0), event.clipboardData.getData('text/plain').replace(/\r\n?|\n/g, ' '));
		});
		const button = node.closest('button');
		let lineRun;
		for (const type of ['keydown', 'keyup', 'keypress', 'input', 'cut', 'drop']) {on(type, (event) => {
			event.stopPropagation();
			if (type === 'drop' || type === 'cut') {event.preventDefault();}
			// Chromium's End can land in an inline child outside the mapped runs.
			if (!event.isComposing && !event.shiftKey && !event.ctrlKey && !event.metaKey && !event.altKey && event.key === 'End') {
				if (type === 'keydown' && !event.repeat) {lineRun = selection.isCollapsed && data.has(selection.anchorNode) && selection.anchorNode;}
				if (type === 'keyup' && lineRun && selection.isCollapsed && selection.anchorNode !== node && !data.has(selection.anchorNode)) {
					selection.collapse(lineRun, lineRun.length);
				}
			}
			// Buttons can consume Space before beforeinput (or activate on keyup).
			if (button && event.key === ' ' && !event.isComposing) {
				event.preventDefault();
				if (type === 'keydown') {replace(selection.rangeCount && selection.getRangeAt(0), ' ');}
			}
			if (type === 'keydown' && !event.isComposing && (event.metaKey || event.ctrlKey) && event.key.toLowerCase() === 'k' && openLink) {
				event.preventDefault();
				close(true);
				openLink();
			}
			if (type === 'keydown' && !event.isComposing && ['Enter', 'Escape'].includes(event.key)) {
				event.preventDefault();
				close(event.key === 'Enter');
			}
		});}
		on('focusout', (event) => { if (!node.contains(event.relatedTarget)) {close(true);} });
		node.focus({ preventScroll: true });
		const text = data.has(caret?.startContainer) ? caret.startContainer : target.text;
		selection.collapse(text, text === caret?.startContainer ? caret.startOffset : text.length);
		return { node, close };
	}

	function imageChanges({ node, entry, sources = [], value }, media) {
		if (!media?.url || /^(?:blob|data):/i.test(media.url)) {return [];}
		const changes = media.url === node.getAttribute('src') ? [] : [attribute(entry, 'src', media.url)];
		if ((media.alt || '') !== value) {changes.push(attribute(entry, 'alt', media.alt || ''));}
		for (const tag of [entry, ...sources]) {
			for (const name of ['srcset', 'sizes', ...(tag === entry ? [] : ['src'])]) {
				if (tag.attrs.has(name)) {changes.push(attribute(tag, name, null));}
			}
		}
		return changes;
	}

	function AltText({ value, apply }) {
		const [draft, setDraft] = useState(value);
		return el('form', { style: { padding: 12, width: 'min(280px, 80vw)' }, onSubmit: (event) => { event.preventDefault(); apply(draft); } },
			el(TextControl, { label: __('Alternative text', 'static-site-importer'), value: draft, onChange: setDraft, __nextHasNoMarginBottom: true }),
			el(wp.components.Button, { type: 'submit', variant: 'primary' }, __('Apply', 'static-site-importer')));
	}

	// A path remembers the last selection, not a source offset. Every edit
	// re-maps the selected node against the current source before writing.
	function nodePath(node, canvas) {
		const path = [];
		for (; node !== canvas; node = node.parentElement) {path.unshift([...node.parentElement.children].indexOf(node));}
		return path;
	}

	function controlsFor(targets, node, target) {
		return {
			link: targets.find((item) => item.kind === 'link' && item.node === node.closest('a')),
			image: target?.kind === 'image' ? target : undefined,
		};
	}

	function getCanvas(clientId) {
		const frame = document.querySelector('iframe[name="editor-canvas"]');
		const id = `block-${clientId}`;
		return (frame?.contentDocument?.getElementById(id) || document.getElementById(id))?.querySelector(':scope > .block-editor-inner-content');
	}

	function SectionEdit({ Edit, props }) {
		const { clientId, isSelected } = props;
		const registry = useRegistry();
		const [popover, setPopover] = useState(null);
		const [selection, setSelection] = useState(null);
		const pending = useRef(null);
		const previousParts = useRef(null);
		const pendingClick = useRef(null);
		const linkButton = useRef(null);
		const altButton = useRef(null);
		const [notice, setNotice] = useState('');
		const [linkError, setLinkError] = useState(0);
		const active = useRef(null);
		const parts = useSelect((select) => {
			const editor = select(store);
			return editor.getSettings().__experimentalCanUserUseUnfilteredHTML === true && editor.getBlock(clientId)?.innerContent;
		}, [clientId]);
		const commit = (original, changes) => {
			const editor = registry.select(store);
			if (editor.getBlock(clientId)?.innerContent !== original || !editor.getSettings().__experimentalCanUserUseUnfilteredHTML) {
				return setNotice(__('The section changed. Select the element again.', 'static-site-importer'));
			}
			if (!changes) {return setNotice(unavailable());}
			if (!changes.length) {return;}
			const next = original.slice();
			for (const { part, start, end, value } of changes.sort((a, b) => b.start - a.start || b.end - a.end)) {
				next[part] = next[part].slice(0, start) + value + next[part].slice(end);
			}
			pending.current = next;
			registry.dispatch(store).updateBlock(clientId, { innerContent: next });
		};
		const start = (target, targets, node, content, caret) => {
			setNotice('');
			setPopover(null);
			const controls = controlsFor(targets, node, target);
			setSelection(controls.link || controls.image ? { ...controls, parts, path: nodePath((controls.image || controls.link).node, content) } : null);
			if (!target?.text) {return;}
			active.current = editText(target, caret, controls.link && (() => setPopover('link')), (changes, invalid) => {
				active.current = null;
				if (invalid) {setNotice(__('The HTML structure changed. Your edit was not saved.', 'static-site-importer'));}
				else if (changes === null || changes.length) {commit(parts, changes);}
			});
		};
		const pick = (node, content, x, y) => {
			const targets = mapCanvas(content, parts);
			const doc = content.ownerDocument;
			const position = doc.caretPositionFromPoint?.(x, y);
			const caret = position ? { startContainer: position.offsetNode, startOffset: position.offset } : doc.caretRangeFromPoint?.(x, y);
			const target = targets.find((item) => item.kind === 'image' && item.node === node) ||
				targets.find((item) => item.runs?.some(({ text }) => text === caret?.startContainer && node.contains(text))) ||
				targets.find((item) => item.text && item.node === node);
			start(target, targets, node, content, caret);
		};
		const pickCurrent = useRef(pick);
		pickCurrent.current = pick;
		const current = useRef(null);
		current.current = (event, content) => {
			const { target: node, clientX: x, clientY: y } = event;
			if (content.contains(node.closest(slot))) {return;}
			event.preventDefault();
			event.stopPropagation();
			// Let core finish moving focus before focusing our editing host.
			wp.element.flushSync(() => registry.dispatch(store).selectBlock(clientId, null));
			if (active.current?.node === node) {return;}
			active.current?.close(true);
			if (pending.current) {pendingClick.current = { path: nodePath(node, content), x, y };}
			else {pick(node, content, x, y);}
		};
		// Keep listeners and the live editing host across ordinary Edit rerenders.
		useLayoutEffect(() => {
			const content = getCanvas(clientId);
			if (!Array.isArray(parts) || !content) {return;}
			const click = (event) => current.current(event, content);
			const mouseDown = (event) => {
				// Keep raw controls from moving editor focus before the captured click.
				if (event.button === 0 && !content.contains(event.target.closest(slot)) && (event.target.closest('a[href],button') || active.current) && !active.current?.node.contains(event.target)) {
					event.preventDefault();
				}
			};
			content.addEventListener('mousedown', mouseDown, true);
			content.addEventListener('click', click, true);
			content.setAttribute('data-ssi-html-section-edit', '');
			return () => {
				active.current?.close(false);
				content.removeEventListener('mousedown', mouseDown, true);
				content.removeEventListener('click', click, true);
				content.removeAttribute('data-ssi-html-section-edit');
			};
		}, [clientId, parts]);
		useLayoutEffect(() => {
			const ownEdit = pending.current === parts;
			pending.current = null;
			const click = pendingClick.current;
			pendingClick.current = null;
			const changed = previousParts.current !== parts;
			previousParts.current = parts;
			if (!isSelected || (changed && !ownEdit)) {setSelection(null); setPopover(null); return;}
			if (!ownEdit) {return;}
			const content = getCanvas(clientId);
			const node = (click || selection)?.path.reduce((parent, index) => parent?.children[index], content);
			if (click) {
				if (node) {pickCurrent.current(node, content, click.x, click.y);}
				else {setSelection(null); setPopover(null);}
			} else if (node) {
				const targets = mapCanvas(content, parts);
				setSelection({ ...selection, ...controlsFor(targets, node, targets.find((item) => item.node === node && item.kind === 'image')), parts });
			}
		}, [clientId, isSelected, parts, selection]);
		const { link, image } = isSelected && selection?.parts === parts ? selection : {};
		useLayoutEffect(() => {
			image?.node.setAttribute('data-ssi-html-image-selected', '');
			return () => image?.node.removeAttribute('data-ssi-html-image-selected');
		}, [image]);
		const close = () => setPopover(null);
		const apply = (target, name, value) => {
			close();
			commit(parts, value === target.value ? [] : [attribute(target.entry, name, value)]);
		};
		return el(Fragment, null, el(Edit, props),
			isSelected && Array.isArray(parts) && el(BlockControls, null, el(ToolbarGroup, null,
				el(ToolbarDropdownMenu, { label: __('Select element in this section', 'static-site-importer'), icon: 'list-view' }, ({ onClose }) => {
					const content = getCanvas(clientId);
					const targets = content ? mapCanvas(content, parts) : [];
					return targets.length ? targets.filter((target) => !target.text || !targets.some((item) => item.kind === 'link' && item.node === target.node)).map((target, index) => el(MenuItem, { key: index, onClick: () => {
						onClose();
						const text = target.kind === 'link' && targets.find((item) => item.text && target.node.contains(item.node));
						start(text || target, targets, target.node, content);
					} }, targetName(target))) : el(MenuItem, { disabled: true }, unavailable());
				}),
				link && el(ToolbarButton, { icon: 'admin-links', label: __('Edit link', 'static-site-importer'), ref: linkButton, 'aria-haspopup': 'dialog', onClick: () => setPopover(popover === 'link' ? null : 'link'), 'aria-expanded': popover === 'link' }),
				image && el(MediaReplaceFlow, { variant: 'toolbar', mediaURL: image.node.getAttribute('src'), allowedTypes: ['image'], onSelect: (media) => commit(parts, imageChanges(image, media)), onError: setNotice }),
				image && el(ToolbarButton, { label: __('Alternative text', 'static-site-importer'), ref: altButton, 'aria-haspopup': 'dialog', onClick: () => setPopover(popover === 'alt' ? null : 'alt'), 'aria-expanded': popover === 'alt' }, __('Alternative text', 'static-site-importer')))),
			link && popover === 'link' && el(Popover, { anchor: linkButton.current, onClose: close, placement: 'bottom-start' },
				el(LinkControl, { key: linkError, value: { url: link.value }, forceIsEditingLink: true, settings: [], onChange: ({ url }) => {
					if (/^(?:javascript|vbscript|data):/i.test(url.replace(/[\x00-\x20]/g, ''))) {
						setNotice(__('This link address is not allowed.', 'static-site-importer'));
						setLinkError((count) => count + 1);
					} else {setNotice(''); apply(link, 'href', url);}
				}, onCancel: close })),
			image && popover === 'alt' && el(Popover, { anchor: altButton.current, onClose: close, placement: 'bottom-start' },
				el(AltText, { value: image.value, apply: (value) => apply(image, 'alt', value) })),
			isSelected && notice && el('span', { className: 'screen-reader-text', role: 'status' }, notice));
	}

	wp.hooks.addFilter('editor.BlockEdit', 'static-site-importer/html-sections', (Edit) => (props) => (
		props.name === 'core/html' ? el(SectionEdit, { Edit, props }) : el(Edit, props)
	));
})();
