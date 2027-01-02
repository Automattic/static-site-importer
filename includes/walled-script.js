/** Walled client scripts. The mirror is untrusted; only the parent enforces the DOM policy. */
(() => {
	'use strict';
	const configElement = document.currentScript?.previousElementSibling;
	if (!configElement?.matches('script[type="application/json"][data-ssi-wall-config]') ||
		!/^https?:$/.test(window.location.protocol) || configElement.textContent.length > 2000000) {return;}
	let payload;
	try {
		payload = JSON.parse(configElement.textContent);
	} catch {
		return;
	}
	if (!payload || !Array.isArray(payload.code) || !payload.code.length || !payload.code.every((code) => typeof code === 'string') || !Array.isArray(payload.hooks)) {return;}

	const HTML = 'http://www.w3.org/1999/xhtml';
	const SVG = 'http://www.w3.org/2000/svg';
	const FIRST_CREATED_ID = 1000000;
	const MAX_CREATED = 2000;
	const MAX_BATCH = 256;
	const MAX_STRING = 16384;
	const MAX_DEPTH = 24;
	const MAX_WORK_PER_SECOND = 1600;
	const words = (s) => new Set(s.split(' '));
	const htmlTags = words('a abbr article aside b blockquote br button caption cite code dd del details dfn dialog div dl dt em fieldset figcaption figure footer form h1 h2 h3 h4 h5 h6 header hr i img input ins kbd label legend li main mark nav ol optgroup option output p picture pre q s samp section select small source span strong sub summary sup table tbody td textarea tfoot th thead time tr u ul var video');
	const svgTags = words('svg path g circle rect line polyline polygon ellipse defs clipPath linearGradient radialGradient stop use symbol image text tspan title');
	const common = words('title role lang dir hidden tabindex');
	const htmlAttrs = words('alt width height disabled readonly required checked selected multiple placeholder min max step maxlength minlength rows cols size controls loop muted playsinline colspan rowspan datetime');
	const svgAttrs = words('viewBox preserveAspectRatio d x y x1 x2 y1 y2 cx cy r rx ry width height points transform opacity fill fill-opacity fill-rule stroke stroke-width stroke-opacity stroke-linecap stroke-linejoin stroke-dasharray offset stop-color stop-opacity');
	const inputTypes = words('text search email tel url number range date time month week datetime-local color checkbox radio button reset submit');
	const valueTags = words('input textarea select option');
	// Host commands, not design metadata: Core Interactivity/router, block editor
	// and embed, WooCommerce legacy gallery/cart, Jetpack, SSI, and lazy media.
	const PLATFORM_ATTRIBUTES = [
		/^data-(?:wp(?:-|$)|wc(?:-|$)|woocommerce|jetpack|jp(?:-|$)|ssi-|blocks-engine-)/i,
		/^data-(?:block(?:-name)?|secret|product_id|product_sku|quantity|image-id|o_src|o_srcset)$/i,
		/^data-(?:large_image(?:_width|_height)?|thumb(?:-alt|-srcset|-sizes)?)$/i,
		/^data-(?:src|srcset|poster|lazy-src(?:set)?|original(?:-src)?|background(?:-image)?|bg)$/i,
	];
	// Reserve class selectors used for discovery/initialization or delegated actions.
	const PLATFORM_CLASSES = [
		/^(?:wp-(?:lightbox|embed|block|playlist|video|audio)(?:-|$)|wp-post-image$|mejs-)/i,
		/^(?:woocommerce(?:[-_]|$)|wc-blocks?[-_]|jetpack[-_]|grunion[-_]|contact-form[-_]|ssi-)/i,
		/^(?:cart|variations|quantity|qty|ajax_add_to_cart|single_add_to_cart_button|add_to_cart_button)$/i,
	];
	// Reserve globals even when the scripts that will define them are deferred.
	const PLATFORM_NAMES = /^(?:_*wp|jquery|ajaxurl$|wc(?:[_-]|$)|woocommerce|jetpack|tinymce|quicktags|plupload|mejs|pagenow$|typenow$|adminpage$|userSettings$|(?:cart|checkout|add_to_cart|single_product|password_strength_meter)_params$)/i;
	const ACTION_PARAMETERS = words('add-to-cart remove_item undo_item remove_coupon wc-ajax wc-api rest_route _method action customize_changeset_uuid');
	const ACTION_PATH = /(?:^|\/)wp-(?:admin|json)(?:\/|$)|(?:^|\/)wp-(?:login|logout|cron|comments-post)\.php(?:\/|$)/i;
	const classTokens = (value) => (value ?? '').split(/[\t\n\f\r ]+/).filter(Boolean);
	const platformClass = (name) => PLATFORM_CLASSES.some((pattern) => pattern.test(name));
	const platformAttribute = (name) => PLATFORM_ATTRIBUTES.some((pattern) => pattern.test(name));
	const urlBase = new URL(window.location.href);
	urlBase.username = urlBase.password = urlBase.hash = urlBase.search = '';
	const origin = urlBase.origin;
	const isRecord = (value) => typeof value === 'object' && value !== null && Object.getPrototypeOf(value) === Object.prototype;
	const isString = (value) => typeof value === 'string' && value.length <= MAX_STRING;
	const isId = (value) => Number.isSafeInteger(value) && value > 0;
	const tagAllowed = (ns, tag) => ns === HTML ? htmlTags.has(tag) : ns === SVG && svgTags.has(tag);
	const privateInput = (e) => e.namespaceURI === HTML && e.localName === 'input' && /^(password|file|hidden)$/.test(e.type);

	function address(value) {
		try {
			return new URL(value, urlBase);
		} catch {
			return null;
		}
	}

	function hasNonce(value) {
		const url = address(value);
		return url && ([...url.searchParams.keys()].some((key) => /nonce/i.test(key)) || /nonce/i.test(url.hash));
	}

	function platformAction(url) {
		return url.origin === origin && (
			[...url.searchParams.keys()].some((key) => ACTION_PARAMETERS.has(key.toLowerCase().split('[')[0])) ||
			ACTION_PATH.test(url.pathname.replace(/%[0-9a-f]{2}/gi, (byte) => String.fromCharCode(parseInt(byte.slice(1), 16))))
		);
	}

	function resource(value, rasterOnly = false) {
		const url = address(value);
		if (!url || hasNonce(value) || platformAction(url)) {return null;}
		if (/^data:image\/(?:png|jpeg|gif|webp|avif);base64,[a-z0-9+/=]+$/i.test(value)) {return value;}
		return !rasterOnly && url.origin === origin && /^https?:$/.test(url.protocol) &&
			!url.username && !url.password ? url.href : null;
	}

	function sourceSet(value) {
		// Accept the common URL + density/width subset, not the full srcset grammar.
		const candidates = value.split(',').map((candidate) => {
			const match = /^\s*(\S+)(?:\s+(\d+w|\d*\.?\d+x))?\s*$/.exec(candidate);
			const url = match && resource(match[1]);
			return url && !url.includes(',') ? [url, match[2]].filter(Boolean).join(' ') : null;
		});
		return candidates.every(Boolean) ? candidates.join(', ') : null;
	}

	const cssFunctions = words('translate translatex translatey translatez translate3d scale scalex scaley scalez scale3d rotate rotatex rotatey rotatez rotate3d skew skewx skewy perspective matrix matrix3d calc min max clamp var rgb rgba hsl hsla hwb linear-gradient radial-gradient conic-gradient repeating-linear-gradient repeating-radial-gradient repeating-conic-gradient cubic-bezier steps');
	// var() can resolve to a host declaration we have not checked. Only admit it
	// in properties whose grammar cannot load resources, not in custom properties.
	const cssVariableTargets = words('transform translate rotate scale opacity color background-color width height top right bottom left margin padding gap z-index font-size line-height border-color border-width');
	const cssParser = document.createElement('div').style;
	const validProperty = (name) => name.length <= 80 && /^(?:--[\w-]+|[a-z][a-z0-9-]*)$/.test(name);

	function setStyle(element, name, value, priority) {
		if (!validProperty(name) || !element.style) {return;}
		if (value === null) {
			element.style.removeProperty(name);
			return;
		}
		// Work on a single declaration. Reject CSS escapes, comments, strings and
		// every function outside the vocabulary before handing it to the parser.
		if (!/^[\w\s.,%#+*/()-]+$/.test(value) || value.includes('/*')) {return;}
		for (const [, fn] of value.toLowerCase().matchAll(/([\w-]+)\(/g)) {
			if (!cssFunctions.has(fn) || (fn === 'var' && !cssVariableTargets.has(name))) {return;}
		}
		cssParser.cssText = '';
		cssParser.setProperty(name, value, priority);
		const parsed = cssParser.getPropertyValue(name);
		if (parsed && (element.style.getPropertyValue(name) !== parsed || element.style.getPropertyPriority(name) !== priority)) {
			element.style.setProperty(name, parsed, priority);
		}
	}

	const cleanName = (value) => /^[a-zA-Z][\w-]{0,79}$/.test(value) &&
		!PLATFORM_NAMES.test(value) && !(value in window || value in document || value in window.HTMLFormElement.prototype);

	function setAttribute(element, name, value, snapshot = false, createdElement = false, reservedIds = null, previousClass = null) {
		if (!isString(name) || name.length > 80 || (value !== null && !isString(value))) {return;}
		const ns = element.namespaceURI;
		const tag = element.localName;
		if (!tagAllowed(ns, tag) && !(ns === HTML && /^(html|body)$/.test(tag))) {return;}
		if (ns === HTML) {name = name.toLowerCase();}
		if (platformAttribute(name)) {return;}
		if (name === 'class') {
			const desired = new Set(classTokens(value).filter((token) => !platformClass(token)));
			// Project only the design's token delta. Host-only tokens (including
			// platform classes not exposed in the copy) are not part of that delta.
			const previous = new Set(classTokens(previousClass).filter((token) => !platformClass(token)));
			const removed = [...previous].filter((token) => !desired.has(token) && element.classList.contains(token));
			const added = [...desired].filter((token) => !previous.has(token) && !element.classList.contains(token));
			if (removed.length) {element.classList.remove(...removed);}
			if (added.length) {element.classList.add(...added);}
			return;
		}
		if (common.has(name) || /^(?:aria|data)-[a-z0-9_.-]+$/.test(name)) {
			// Plain presentation attributes.
		} else if (snapshot && /^(id|name|for|open)$/.test(name)) {
			// Existing lookup keys can be read in the mirror, not changed on the page.
		} else if (createdElement && /^(id|name|for)$/.test(name)) {
			if (name === 'for' && !(ns === HTML && tag === 'label')) {return;}
			if (value !== null) {
				if (element.getAttribute(name) === value || !cleanName(value)) {return;}
				if (name === 'id') {
					if (reservedIds?.has(value) || document.getElementById(value)) {return;}
					// Also check IDs reserved by detached nodes in this replacement.
					reservedIds?.add(value);
				}
			}
		} else if (ns === SVG && svgAttrs.has(name)) {
			if (value !== null && !/^[a-z0-9\s.#%,()+\-]*$/i.test(value)) {return;}
			if (value !== null && /[()]/.test(value) && name !== 'transform') {return;}
			if (name === 'transform' && value !== null && /url/i.test(value)) {return;}
		} else if (ns === HTML && htmlTags.has(tag) && htmlAttrs.has(name)) {
			// Inert HTML control and media attributes.
		} else if (ns === HTML && name === 'value' && /^(input|option|button)$/.test(tag)) {
			// Value attributes set the default; current values use the value operation.
		} else if (ns === HTML && name === 'type' && /^(input|button)$/.test(tag)) {
			if (value !== null && !(tag === 'input' ? inputTypes.has(value.toLowerCase()) : /^(button|submit|reset)$/i.test(value))) {return;}
		} else if (ns === HTML && tag === 'a' && name === 'href') {
			const existing = address(element.getAttribute('href') ?? '');
			if (existing && element.hasAttribute('href') && platformAction(existing)) {return;}
			if (value !== null) {
				const url = address(value);
				if (!url || hasNonce(value) || platformAction(url) || !/^(https?|mailto|tel):$/.test(url.protocol)) {return;}
				value = url.href;
			}
		} else if (ns === SVG && tag === 'use' && /^(href|xlink:href)$/.test(name)) {
			if (value !== null && (!/^#[\w.-]+$/.test(value) || (!snapshot &&
				new URL(value, document.baseURI).href !== new URL(value, window.location.href).href))) {return;}
			name = 'href';
		} else if ((ns === HTML && tag === 'img' && name === 'src') ||
			(ns === HTML && tag === 'video' && name === 'poster') ||
			(ns === SVG && tag === 'image' && name === 'href')) {
			if (value !== null && !(value = resource(value))) {return;}
		} else if (ns === HTML && /^(img|source)$/.test(tag) && name === 'srcset') {
			if (value !== null && !(value = sourceSet(value))) {return;}
		} else {
			return;
		}
		if (value === null) {
			element.removeAttribute(name);
		} else if (element.getAttribute(name) !== value) {
			element.setAttribute(name, value);
		}
	}

	function initialAttribute(element, name, value, snapshot = false, reservedIds = null) {
		if (name.toLowerCase() !== 'style') {
			setAttribute(element, name, value, snapshot, reservedIds !== null, reservedIds);
		} else if (isString(value)) {
			const declarations = document.createElement('div').style;
			declarations.cssText = value;
			for (const property of declarations) {
				setStyle(element, property, declarations.getPropertyValue(property), declarations.getPropertyPriority(property));
			}
		}
	}

	// Serialized as trusted bootstrap code into the opaque frame.
	function runMirror(config) {
		const elements = new Map();
		const ids = new WeakMap();
		let nextId = config.firstId;
		const real = document;
		const host = window.parent.parent;
		const post = host.postMessage.bind(host);
		const send = (data) => post(data, '*');
		const pending = [];
		let flushScheduled = false;
		function enqueue(patch) {
			if (pending.length <= config.batch) {pending.push(patch);}
			if (flushScheduled) {return;}
			flushScheduled = true;
			queueMicrotask(() => {
				flushScheduled = false;
				send({ patches: pending.splice(0) });
			});
		}

		for (const element of real.querySelectorAll('[data-ssi-wall-node]')) {
			const id = Number(element.getAttribute('data-ssi-wall-node'));
			element.removeAttribute('data-ssi-wall-node');
			elements.set(id, element);
			ids.set(element, id);
		}

		function describe(node, depth = 0) {
			if (node.nodeType === 3) {return { text: node.data };}
			if (node.nodeType !== 1) {return null;}
			if (ids.has(node)) {return { id: ids.get(node) };}
			const tag = node.localName;
			const { namespaceURI } = node;
			const tags = namespaceURI === config.html ? config.htmlTags : config.svgTags;
			if ((namespaceURI !== config.html && namespaceURI !== config.svg) || !tags.includes(tag) || node.matches('input[type=password],input[type=file],input[type=hidden]')) {return null;}
			if (depth >= config.depth || nextId >= config.firstId + config.created) {
				send({ stop: true });
				return null;
			}
			const id = nextId++;
			ids.set(node, id);
			elements.set(id, node);
			return {
				id, tag, ns: node.namespaceURI,
				attrs: [...node.attributes].map(({ name, value }) => [name, value]),
				children: [...node.childNodes].map((child) => describe(child, depth + 1)).filter(Boolean),
			};
		}

		function mirrorProperty(element, op, extra = {}) {
			const id = ids.get(element);
			if (id && element.isConnected) {enqueue({ id, op, ...extra });}
		}

		const focus = window.HTMLElement.prototype.focus;
		window.HTMLElement.prototype.focus = function (...args) {
			focus.apply(this, args);
			mirrorProperty(this, 'focus');
		};
		for (const [method, op] of [['showModal', 'show'], ['show', 'show'], ['close', 'close']]) {
			const native = window.HTMLDialogElement.prototype[method];
			window.HTMLDialogElement.prototype[method] = function (...args) {
				native.apply(this, args);
				mirrorProperty(this, op, op === 'show' ? { modal: method === 'showModal' } : {});
			};
		}
		window.Element.prototype.scrollIntoView = function () { mirrorProperty(this, 'view'); };
		window.Element.prototype.scrollTo = window.Element.prototype.scroll = function (x, y) {
			if (x && typeof x === 'object') {({ left: x, top: y } = x);}
			mirrorProperty(this, 'scroll', { x: Number(x) || 0, y: Number(y) || 0 });
		};
		const valueAccessors = new Map();
		for (const ctor of [window.HTMLInputElement, window.HTMLTextAreaElement, window.HTMLSelectElement]) {
			const native = Object.getOwnPropertyDescriptor(ctor.prototype, 'value');
			valueAccessors.set(ctor.prototype, native);
			Object.defineProperty(ctor.prototype, 'value', {
				...native,
				set(value) {
					native.set.call(this, value);
					mirrorProperty(this, 'value', { value: native.get.call(this) });
				},
			});
		}

		// These are compatibility shims, not privileges granted to the design.
		const storage = new Map();
		Object.defineProperty(window, 'localStorage', { value: {
			getItem: (key) => storage.get(String(key)) ?? null,
			setItem: (key, value) => storage.set(String(key), String(value)),
			removeItem: (key) => storage.delete(String(key)),
			clear: () => storage.clear(),
		} });
		for (const name of ['RTCPeerConnection', 'webkitRTCPeerConnection', 'RTCIceGatherer', 'RTCIceTransport', 'WebTransport']) {
			Object.defineProperty(window, name, { value: undefined, configurable: false, writable: false });
		}
		const standIns = config.unplaced.map(({ markup, ancestors }) => {
			const template = real.createElement('template');
			template.innerHTML = markup;
			return { node: real.adoptNode(template.content.firstElementChild), ancestors };
		});
		// Split only outside quoted values, attributes, escapes and pseudo-class arguments.
		const lastParts = (selector) => {
			const parts = [];
			selector = selector.trim();
			let start = 0, nesting = 0, quote = '';
			for (let i = 0; i < selector.length; i++) {
				const c = selector[i];
				if (c === '\\') {i++; continue;}
				if (quote) {if (quote === c) {quote = '';} continue;}
				if (c === '"' || c === "'") {quote = c; continue;}
				if (c === '[' || c === '(') {nesting++;}
				if (c === ']' || c === ')') {nesting--;}
				if (nesting) {continue;}
				if (c === ',') {parts.push(selector.slice(start, i).trim()); start = i + 1;}
				else if (/[\s>+~]/.test(c)) {start = i + 1;}
			}
			return [...parts, selector.slice(start).trim()].filter(Boolean);
		};
		const standIn = (matches, scope) => standIns.find(({ node, ancestors }) => node &&
			(!scope?.id || !ancestors || ancestors.includes(scope.id)) && matches(node))?.node ?? null;
		const bySelector = (selector, scope) => {
			const parts = lastParts(String(selector));
			return standIn((node) => parts.some((part) => node.matches(part)), scope);
		};
		const elementQuery = window.Element.prototype.querySelector;
		window.Element.prototype.querySelector = function (selector) {
			return elementQuery.call(this, selector) || bySelector(selector, this);
		};

		const beforeStyle = real.createElement('div').style;
		function reportStyle(node, previous) {
			beforeStyle.cssText = previous ?? '';
			for (const name of new Set([...beforeStyle, ...node.style])) {
				const value = node.style.getPropertyValue(name);
				const priority = node.style.getPropertyPriority(name);
				if (value !== beforeStyle.getPropertyValue(name) || priority !== beforeStyle.getPropertyPriority(name)) {
					mirrorProperty(node, 'style', { name, value: value || null, priority });
				}
			}
		}

		const observer = new window.MutationObserver((records) => {
			if (records.length > config.batch) {return send({ stop: true });}
			const parents = new Set();
			const attributes = new Map();
			for (const record of records) {
				if (record.type === 'attributes') {
					if (!ids.has(record.target)) {continue;}
					if (!attributes.has(record.target)) {attributes.set(record.target, new Map());}
					const first = attributes.get(record.target);
					if (!first.has(record.attributeName)) {first.set(record.attributeName, record.oldValue);}
					continue;
				}
				const node = record.type === 'characterData' ? record.target.parentElement : record.target;
				if (ids.has(node) && node.isConnected) {parents.add(node);}
			}
			// New nodes already carry their final attributes in their descriptions.
			for (const [node, changes] of attributes) {
				for (const [name, previous] of changes) {
					const value = node.getAttribute(name);
					if (value === previous) {continue;}
					if (name === 'style') {reportStyle(node, previous);}
					else if (name === 'class') {mirrorProperty(node, 'class', { previous, value });}
					else {mirrorProperty(node, 'attribute', { name, value });}
				}
			}
			for (const node of parents) {
				mirrorProperty(node, 'children', { children: [...node.childNodes].map((child) => describe(child)).filter(Boolean) });
			}
		});

		let started = false;
		real.addEventListener('readystatechange', () => {
			if (real.readyState !== 'interactive' || started) {return;}
			started = true;
			// Design-owned data never comes from the live document or goes back to it.
			for (const { id, type, text } of config.dataBlocks) {
				if (real.getElementById(id)) {continue;}
				const block = real.createElement(type === 'template' ? 'template' : 'script');
				block.id = id;
				if (type === 'template') {
					block.innerHTML = text;
				} else {
					block.type = type;
					block.textContent = text;
				}
				real.body.append(block);
			}
			// Keep classic script boundaries and shared globals. The native event
			// dispatcher isolates exceptions in handlers without stopping the bridge.
			const query = real.querySelector.bind(real);
			const byId = real.getElementById.bind(real);
			real.querySelector = (selector) => query(selector) || bySelector(selector);
			real.getElementById = (id) => byId(id) || standIn((node) => node.id === String(id));
			observer.observe(real.body, { attributes: true, attributeOldValue: true, childList: true, subtree: true, characterData: true });
			observer.observe(real.documentElement, { attributes: true, attributeOldValue: true });
			let title = real.title;
			new window.MutationObserver(() => {
				if (real.title === title) {return;}
				title = real.title;
				mirrorProperty(real.body, 'title', { value: title });
			}).observe(real.head, { childList: true, subtree: true, characterData: true });
			// Start as parsing finishes, before the native DOMContentLoaded and load.
			let failed = false;
			const startupError = () => {failed = true;};
			window.addEventListener('error', startupError);
			for (const code of config.code) {
				const script = real.createElement('script');
				script.textContent = code;
				real.head.append(script);
				if (failed) {
					pending.length = 0;
					observer.disconnect();
					send({ stop: true });
					break;
				}
			}
			window.removeEventListener('error', startupError);
		});

		window.addEventListener('message', ({ source, data }) => {
			if (source !== host || !data) {return;}
			const target = data.event === 'hashchange' ? window : elements.get(data.id);
			if (!started || !target) {return;}
			const native = valueAccessors.get(Object.getPrototypeOf(target));
			if (native && data.value !== undefined) {native.set.call(target, data.value);}
			if (typeof data.checked === 'boolean') {target.checked = data.checked;}
			const options = { bubbles: true, cancelable: true };
			let event;
			if (data.event === 'click') {event = new window.MouseEvent('click', { ...options, clientX: data.x, clientY: data.y });}
			else if (data.event === 'keydown' || data.event === 'keyup') {event = new window.KeyboardEvent(data.event, { ...options, key: data.key });}
			else if (data.event === 'submit') {event = new window.SubmitEvent('submit', options);}
			else if (data.event === 'hashchange') {event = new window.HashChangeEvent('hashchange', { oldURL: data.oldURL, newURL: data.newURL });}
			else {
				event = new Event(data.event, options);
				if (data.event.startsWith('touch')) {
					event.changedTouches = [{ clientX: data.x, clientY: data.y }];
					event.touches = data.event === 'touchend' ? [] : event.changedTouches;
				}
			}
			target.dispatchEvent(event);
		});
		window.addEventListener('click', (event) => {
			if (event.target.closest('a')) {event.preventDefault();}
		});
		window.addEventListener('submit', (event) => event.preventDefault());
	}

	const nodes = new Map();
	const ids = new WeakMap();
	// A container may contain a protected descendant. Never detach such a container.
	const pinned = new WeakSet();
	const liveBody = document.body;
	const inert = document.implementation.createHTMLDocument('');
	const mirrorNodes = new Map();
	function indexNode(live, copy) {
		const id = nodes.size + 1;
		ids.set(live, id);
		nodes.set(id, live);
		mirrorNodes.set(live, copy);
		copy.setAttribute('data-ssi-wall-node', id);
	}

	function omitted(element) {
		return element.id === 'wpadminbar' || privateInput(element) || element.hasAttribute('nonce') ||
			['href', 'src', 'action'].some((name) => element.hasAttribute(name) && hasNonce(element.getAttribute(name)));
	}

	const hookTargets = new Map();
	const svgPictures = new Map();
	for (const hook of payload.hooks.slice(0, 500)) {
		if (!isRecord(hook) || !isString(hook.class) || !hook.class || /\s/.test(hook.class)) {continue;}
		const matches = [...document.getElementsByClassName(hook.class)];
		for (const carrier of Number.isInteger(hook.occurrence) ? matches.slice(hook.occurrence - 1, hook.occurrence) : matches) {
			if (omitted(carrier)) {continue;}
			let target = carrier;
			if (isString(hook.tag) && carrier.localName !== hook.tag) {
				const inner = carrier.getElementsByTagName(hook.tag);
				if (inner.length === 1 && !omitted(inner[0])) {target = inner[0];}
				else if (hook.tag === 'svg') {
					const pictures = carrier.getElementsByTagName('img');
					if (pictures.length === 1 && !omitted(pictures[0])) {target = pictures[0];}
				}
			}
			if (hook.id) {
				const wrapper = target !== carrier ? carrier : carrier.parentElement;
				if (wrapper?.id === hook.id) {hookTargets.set(wrapper, { omitId: true });}
			}
			hookTargets.set(target, hook);
		}
	}
	function sourceAttributes(copy, hook) {
		if (isRecord(hook.attributes)) {
			for (const [name, value] of Object.entries(hook.attributes).slice(0, 64)) {
				const svgName = copy.namespaceURI === SVG && [...svgAttrs].find((attr) => attr.toLowerCase() === name.toLowerCase());
				initialAttribute(copy, svgName || name, value, true);
			}
		}
		if (isString(hook.id) && hook.id) {initialAttribute(copy, 'id', hook.id, true);}
		if (Array.isArray(hook.classes)) {
			initialAttribute(copy, 'class', [copy.getAttribute('class'), ...hook.classes.filter(isString)].join(' '), true);
		}
	}

	function copyChildren(live, copy, depth = 0) {
		for (const node of live.childNodes) {
			if (node.nodeType === 3) {
				copy.append(inert.createTextNode(node.data));
				continue;
			}
			if (node.nodeType !== 1 || depth >= 128 || omitted(node) || !tagAllowed(node.namespaceURI, node.localName) || nodes.size >= 50000) {
				for (let ancestor = live; ancestor; ancestor = ancestor.parentElement) {pinned.add(ancestor);}
				continue;
			}
			const tag = hookTargets.get(node)?.tag;
			const ns = tag === 'svg' ? SVG : node.namespaceURI;
			const otherTag = tag !== node.localName && tagAllowed(ns, tag) ? tag : node.localName;
			const child = inert.createElementNS(otherTag === tag ? ns : node.namespaceURI, otherTag);
			indexNode(node, child);
			if (otherTag === 'svg' && node.localName === 'img') {svgPictures.set(node, child);}
			copyChildren(node, child, depth + 1);
			copy.append(child);
		}
	}

	indexNode(document.documentElement, inert.documentElement);
	indexNode(liveBody, inert.body);
	copyChildren(liveBody, inert.body);
	for (const [live, copy] of mirrorNodes) {
		const hook = hookTargets.get(live);
		for (const { name, value } of live.attributes) {
			if (name !== 'id' || !hook?.omitId) {initialAttribute(copy, name, value, true);}
		}
		if (hook) {
			// Keep source identity in the mirror. Legacy explicit markup callers
			// also expect their admitted attribute declarations on the live node.
			if (!hook.tag && isRecord(hook.attributes)) {
				for (const [name, value] of Object.entries(hook.attributes).slice(0, 64)) {initialAttribute(live, name, value);}
			}
			sourceAttributes(copy, hook);
		}
		if (live.namespaceURI === HTML && live.localName === 'input') {
			setAttribute(copy, 'checked', live.checked ? '' : null);
			// Only the HTML default is copied here, not a browser-filled current value.
			setAttribute(copy, 'value', live.defaultValue);
		}
	}

	const meta = inert.createElement('meta');
	meta.httpEquiv = 'Content-Security-Policy';
	meta.content = `default-src 'none'; script-src 'unsafe-inline'; style-src 'unsafe-inline' ${origin} data:; ` +
		`img-src ${origin} data:; connect-src 'none'; font-src 'none'; frame-src 'none'; worker-src 'none'; ` +
		`form-action 'none'; base-uri 'none'; object-src 'none'; webrtc 'block'`;
	inert.head.prepend(meta);
	const dns = inert.createElement('meta');
	dns.httpEquiv = 'x-dns-prefetch-control';
	dns.content = 'off';
	inert.head.append(dns);
	inert.title = document.title;
	// Only head stylesheets are mirrored. Never copy arbitrary link/meta elements.
	for (const element of document.head.querySelectorAll('style, link[rel="stylesheet"][href]')) {
		if (omitted(element)) {continue;}
		if (element.localName === 'style' && !/<\/style/i.test(element.textContent)) {
			const style = inert.createElement('style');
			style.textContent = element.textContent;
			inert.head.append(style);
		} else if (element.localName === 'link') {
			const href = resource(element.getAttribute('href'));
			if (!href) {continue;}
			const link = inert.createElement('link');
			link.rel = 'stylesheet';
			link.href = href;
			inert.head.append(link);
		}
	}
	const bootstrap = inert.createElement('script');
	const dataTypes = words('application/json application/ld+json text/template text/html text/x-template template');
	const dataBlocks = Array.isArray(payload.data) ? payload.data.slice(0, 500).filter((block) =>
		isRecord(block) && typeof block.id === 'string' && /^[^\s]+$/.test(block.id) && block.id.length <= 256 &&
		dataTypes.has(block.type) && typeof block.text === 'string') : [];
	const unplaced = [];
	for (const row of Array.isArray(payload.unplaced) ? payload.unplaced.slice(0, 500) : []) {
		if (!isRecord(row) || (row.tag === 'input' && /^(password|file|hidden)$/i.test(row.attributes?.type ?? ''))) {continue;}
		const ns = row.tag === 'svg' ? SVG : HTML;
		if (!tagAllowed(ns, row.tag)) {continue;}
		const node = inert.createElementNS(ns, row.tag);
		sourceAttributes(node, row);
		if (privateInput(node)) {continue;}
		node.textContent = isString(row.text) ? row.text : '';
		unplaced.push({ markup: node.outerHTML, ancestors: Array.isArray(row.ancestors) ? row.ancestors.filter(isString) : null });
	}
	const settings = { html: HTML, svg: SVG, htmlTags: [...htmlTags], svgTags: [...svgTags], dataBlocks, unplaced,
		firstId: FIRST_CREATED_ID, batch: MAX_BATCH, created: MAX_CREATED, depth: MAX_DEPTH, code: payload.code };
	// The HTML parser sees only escaped JSON, never the design's script syntax.
	bootstrap.textContent = `(${runMirror})(${JSON.stringify(settings).replace(/</g, '\\u003c')});`;
	inert.body.append(bootstrap);
	const snapshot = '<!doctype html>' + inert.documentElement.outerHTML;

	// Restrict navigation in a dedicated, scriptless wrapper instead of changing
	// the top page's frame-src (which would also constrain its unrelated frames).
	const wrapper = document.createElement('iframe');
	wrapper.setAttribute('data-ssi-wall', '');
	wrapper.setAttribute('aria-hidden', 'true');
	wrapper.tabIndex = -1;
	wrapper.referrerPolicy = 'no-referrer';
	wrapper.style.cssText = 'position:fixed;inset:0;width:100%;height:100%;border:0;opacity:0;pointer-events:none;z-index:-1';
	wrapper.srcdoc = `<!doctype html><meta http-equiv="Content-Security-Policy" content="frame-src about:; object-src 'none'; base-uri 'none'">`;
	wrapper.setAttribute('allow', "camera 'none'; microphone 'none'; geolocation 'none'; display-capture 'none'; payment 'none'");
	const listeners = new AbortController();
	const signal = listeners.signal;
	let frame;
	let ready = false;
	const stop = () => {
		ready = false;
		listeners.abort();
		wrapper.remove();
	};
	wrapper.addEventListener('load', () => {
		if (frame || !wrapper.contentDocument) {return stop();}
		frame = wrapper.contentDocument.createElement('iframe');
		frame.setAttribute('sandbox', 'allow-scripts');
		frame.referrerPolicy = 'no-referrer';
		frame.style.cssText = 'width:100%;height:100%;border:0';
		frame.srcdoc = snapshot;
		let loaded = false;
		frame.addEventListener('load', () => {
			if (loaded) {return stop();}
			loaded = true;
		}, { signal });
		wrapper.contentDocument.body.style.margin = '0';
		wrapper.contentDocument.body.style.height = '100vh';
		// Patches from document startup can arrive before the frame's first load.
		wrapper.contentDocument.body.append(frame);
		ready = true;
	}, { signal });

	let created = 0;
	let windowStart = performance.now();
	let work = 0;
	const own = (record, key) => Object.hasOwn(record, key);
	const dense = (list) => {
		for (let i = 0; i < list.length; i++) {
			if (!own(list, i)) { return false; }
		}
		return true;
	};
	const exact = (record, names) => Object.keys(record).length === names.length && names.every((name) => own(record, name));
	const allowedId = (id) => isId(id) && id >= FIRST_CREATED_ID && id < FIRST_CREATED_ID + MAX_CREATED;
	const coordinate = (n) => Number.isFinite(n) && Math.abs(n) <= 1000000;

	/**
	 * Validate an entire message before any of its operations can touch the DOM.
	 * @param {unknown} message Data received from the mirror.
	 */
	function validate(message) {
		if (!isRecord(message) || !exact(message, ['patches']) || !Array.isArray(message.patches) ||
			!message.patches.length || message.patches.length > MAX_BATCH) {return false;}
		let units = message.patches.length + 1;
		let bytes = 0;
		const newIds = new Set();
		const string = (value) => isString(value) && (bytes += value.length) <= 131072;
		function children(list, depth = 0) {
			if (!Array.isArray(list) || depth > MAX_DEPTH || (units += list.length) > 1000 || !dense(list)) {return false;}
			const siblings = new Set();
			return list.every((node) => {
				if (!isRecord(node)) {return false;}
				if (exact(node, ['text'])) {return string(node.text);}
				if (!isId(node.id) || siblings.has(node.id)) {return false;}
				siblings.add(node.id);
				if (exact(node, ['id'])) {return true;}
				if (!exact(node, ['id', 'tag', 'ns', 'attrs', 'children']) || !allowedId(node.id) ||
					nodes.has(node.id) || newIds.has(node.id) || !string(node.tag) || !string(node.ns) ||
					!Array.isArray(node.attrs) || node.attrs.length > 64 || (units += node.attrs.length) > 1000 || !dense(node.attrs)) {return false;}
				newIds.add(node.id);
				return node.attrs.every((pair) => Array.isArray(pair) && pair.length === 2 &&
					string(pair[0]) && string(pair[1])) && children(node.children, depth + 1);
			});
		}
		for (const patch of message.patches) {
			if (!isRecord(patch) || !isId(patch.id)) {return false;}
			const fields = ['id', 'op'];
			switch (patch.op) {
				case 'attribute':
					if (!exact(patch, [...fields, 'name', 'value']) || !string(patch.name) ||
						!(patch.value === null || string(patch.value))) {return false;}
					break;
				case 'class':
					if (!exact(patch, [...fields, 'previous', 'value']) ||
						!(patch.previous === null || string(patch.previous)) ||
						!(patch.value === null || string(patch.value))) {return false;}
					break;
				case 'children':
					if (!exact(patch, [...fields, 'children']) || !children(patch.children)) {return false;}
					break;
				case 'style':
					if (!exact(patch, [...fields, 'name', 'value', 'priority']) || !string(patch.name) ||
						!(patch.value === null || string(patch.value)) || !['', 'important'].includes(patch.priority)) {return false;}
					break;
				case 'title': case 'value':
					if (!exact(patch, [...fields, 'value']) || !string(patch.value)) {return false;}
					break;
				case 'scroll':
					if (!exact(patch, [...fields, 'x', 'y']) || !coordinate(patch.x) || !coordinate(patch.y)) {return false;}
					break;
				case 'show':
					if (!exact(patch, [...fields, 'modal']) || typeof patch.modal !== 'boolean') {return false;}
					break;
				case 'close': case 'focus': case 'view':
					if (!exact(patch, fields)) {return false;}
					break;
				default: return false;
			}
		}
		work += units + Math.ceil(bytes / 512);
		return work <= MAX_WORK_PER_SECOND && created + newIds.size <= MAX_CREATED;
	}

	const mutable = (node) => node?.isConnected && !node.closest('#wpadminbar') && !omitted(node) &&
		(node === document.documentElement || liveBody.contains(node));

	function build(description, reservedIds) {
		if (own(description, 'text')) {return document.createTextNode(description.text);}
		if (!tagAllowed(description.ns, description.tag)) {return null;}
		if (description.tag === 'input' && description.attrs.some(([name, value]) =>
			name.toLowerCase() === 'type' && /^(password|file|hidden)$/i.test(value))) {return null;}
		// Allocate no custom elements; SVG and HTML are separate tag vocabularies.
		const element = document.createElementNS(description.ns, description.tag);
		nodes.set(description.id, element);
		ids.set(element, description.id);
		created++;
		for (const [name, value] of description.attrs) {initialAttribute(element, name, value, false, reservedIds);}
		for (const child of description.children) {
			const built = build(child, reservedIds);
			if (built) {element.append(built);}
		}
		return element;
	}

	function replaceChildren(element, descriptions) {
		if (element === document.documentElement) {return;}
		const old = [];
		let walker;
		for (const node of element.childNodes) {
			if (++work > MAX_WORK_PER_SECOND) {return stop();}
			if (node.nodeType === 3) {old.push(node);}
			if (node.nodeType !== 1 || pinned.has(node) || !ids.has(node) || !mutable(node)) {continue;}
			// Also pin containers into which the real page added private or unknown nodes.
			walker ??= document.createTreeWalker(element, window.NodeFilter.SHOW_ELEMENT);
			walker.currentNode = node;
			let protectedChild = false;
			for (let child = walker.firstChild(); child && node.contains(child); child = walker.nextNode()) {
				if (++work > MAX_WORK_PER_SECOND) {return stop();}
				if (!ids.has(child) || !mutable(child)) {
					protectedChild = true;
					break;
				}
			}
			if (!protectedChild) {old.push(node);}
		}
		if (old.length === descriptions.length && descriptions.every((child, index) => own(child, 'text') ?
			old[index].nodeType === 3 && old[index].data === child.text : nodes.get(child.id) === old[index])) {return;}

		const movable = new Set(old);
		const textPool = old.filter((node) => node.nodeType === 3);
		const reservedIds = new Set();
		const desired = descriptions.map((child) => {
			if (own(child, 'text')) {
				const index = textPool.findIndex((node) => node.data === child.text);
				return index === -1 ? build(child, reservedIds) : textPool.splice(index, 1)[0];
			}
			if (own(child, 'tag')) {return build(child, reservedIds);}
			const node = nodes.get(child.id);
			// Existing nodes can only be reordered among their own siblings.
			return movable.has(node) ? node : null;
		}).filter(Boolean);
		const retained = new Set(desired);
		for (const node of old) {
			if (!retained.has(node)) { node.remove(); }
		}
		let cursor = element.firstChild;
		for (const node of desired) {
			while (cursor && !movable.has(cursor)) {cursor = cursor.nextSibling;}
			if (node === cursor) {cursor = cursor.nextSibling;}
			else {element.insertBefore(node, cursor);}
		}
	}

	function apply(patch) {
		let element = nodes.get(patch.id);
		if (!mutable(element)) {return;}
		const picture = svgPictures.get(element);
		if (picture) {
			if (patch.op === 'attribute') {setAttribute(picture, patch.name, patch.value);}
			if (patch.op === 'style') {setStyle(picture, patch.name, patch.value, patch.priority);}
			if (patch.op !== 'children' || !patch.children.some((child) => child.ns === SVG)) {return;}
			const svg = document.createElementNS(SVG, 'svg');
			for (const { name, value } of picture.attributes) {
				if (name !== 'data-ssi-wall-node' && name !== 'id') {initialAttribute(svg, name, value, true);}
			}
			if (element.id) {svg.id = element.id;}
			element.replaceWith(svg);
			nodes.set(patch.id, svg);
			ids.set(svg, patch.id);
			svgPictures.delete(element);
			element = svg;
		}
		switch (patch.op) {
			case 'attribute': setAttribute(element, patch.name, patch.value, false, allowedId(patch.id)); break;
			case 'class': setAttribute(element, 'class', patch.value, false, false, null, patch.previous); break;
			case 'style': setStyle(element, patch.name, patch.value, patch.priority); break;
			case 'title': if (element === liveBody && document.title !== patch.value) {document.title = patch.value;} break;
			case 'children': replaceChildren(element, patch.children); break;
			case 'value':
				if (element.namespaceURI === HTML && valueTags.has(element.localName)) {element.value = patch.value;}
				break;
			case 'show':
				if (element instanceof window.HTMLDialogElement && !element.open) {
					if (patch.modal) {element.showModal();}
					else {element.show();}
				} else if (hookTargets.get(element)?.tag === 'dialog') {element.hidden = false;}
				break;
			case 'close':
				if (element instanceof window.HTMLDialogElement) {element.close();}
				else if (hookTargets.get(element)?.tag === 'dialog') {element.hidden = true;}
				break;
			case 'focus': element.focus({ preventScroll: true }); break;
			case 'view': element.scrollIntoView(); break;
			case 'scroll': element.scrollTo(patch.x, patch.y); break;
		}
	}

	window.addEventListener('message', (event) => {
		if (!ready || event.source !== frame.contentWindow || event.origin !== 'null') {return;}
		const now = performance.now();
		if (now - windowStart >= 1000) {
			windowStart = now;
			work = 0;
		}
		if (!validate(event.data)) {return stop();}
		for (const patch of event.data.patches) {
			if (!ready) {break;}
			try {
				apply(patch);
			} catch {
				// Native DOM state (for example, an active popover) can refuse a valid patch.
				stop();
			}
		}
	}, { signal });

	// One owner per press. A nested icon/text node belongs to its closest
	// interactive control, not to a second listener in the mirror.
	function nativePress(target) {
		const directive = (node) => node.getAttributeNames().some((name) => /^data-wp-on(?:-async)?--click(?:--|$)/.test(name));
		const controls = 'a[href],button,input,select,textarea,summary,details,[role="button"],[tabindex]';
		let control = null;
		for (let node = target; node; node = node.parentElement) {
			if (directive(node)) {return true;}
			if (!control && node.matches(controls)) {control = node;}
		}
		if (!control) {return false;}
		if (control.matches('details,summary')) {return true;}
		if (control.matches('a[href]')) {
			const url = address(control.getAttribute('href'));
			const here = new URL(window.location.href);
			return !!url && (url.origin !== here.origin || url.pathname !== here.pathname || url.search !== here.search ||
				control.hasAttribute('download') || (control.target && control.target !== '_self'));
		}
		return control.type === 'submit' && !!control.form?.closest('.wp-block-jetpack-contact-form,.jetpack-contact-form,.wp-block-woocommerce-checkout,[data-ssi-provider-form]');
	}

	const navKeys = words('ArrowUp ArrowDown ArrowLeft ArrowRight Escape Enter Home End Tab PageUp PageDown');
	function forward(eventData, target) {
		if (!ready) {return;}
		if (target) {
			if (!ids.has(target) || !mutable(target)) {return;}
			eventData.id = ids.get(target);
		}
		frame.contentWindow.postMessage(eventData, '*');
	}
	for (const type of ['click', 'input', 'change', 'submit', 'keydown', 'keyup', 'touchstart', 'touchend']) {
		document.addEventListener(type, (event) => {
			const target = event.target;
			if (!(target instanceof window.Element)) {return;}
			if ((type === 'click' || type.startsWith('touch') || (type.startsWith('key') && ['Enter', ' '].includes(event.key))) && nativePress(target)) {return;}
			const forwarded = { event: type };
			if (type === 'keydown' || type === 'keyup') {
				if (event.key !== ' ' && !navKeys.has(event.key)) {return;}
				forwarded.key = event.key;
			} else if (type === 'click' || type.startsWith('touch')) {
				const point = type === 'click' ? event : event.changedTouches[0];
				if (!point) {return;}
				forwarded.x = point.clientX;
				forwarded.y = point.clientY;
			} else if (type === 'input' || type === 'change') {
				if (valueTags.has(target.localName) && isString(target.value)) {forwarded.value = target.value;}
				if (typeof target.checked === 'boolean') {forwarded.checked = target.checked;}
			}
			forward(forwarded, target);
		}, { capture: true, passive: true, signal });
	}
	window.addEventListener('hashchange', (event) => {
		const fragment = (value) => {
			const hash = address(value)?.hash;
			return hash && isString(hash) && !hasNonce(hash) ? hash : '';
		};
		forward({ event: 'hashchange', oldURL: fragment(event.oldURL), newURL: fragment(event.newURL) });
	}, { signal });
	document.documentElement.append(wrapper);
})();
