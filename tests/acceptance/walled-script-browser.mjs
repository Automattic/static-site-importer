import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { createServer } from 'node:http';
import { chromium } from 'playwright';

const root = new URL('../../', import.meta.url);
const requests = [];
let privateRequests = 0;
const servers = [];
async function serve(handler) {
	const server = createServer(handler);
	servers.push(server);
	await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
	return `http://127.0.0.1:${server.address().port}`;
}

function markup(code, hooks = [], dataBlocks = [], unplaced = []) {
	return execFileSync('php', ['-r', `
		define('ABSPATH', __DIR__);
		require 'includes/class-static-site-importer-walled-script.php';
		echo Static_Site_Importer_Walled_Script::markup($argv[1], json_decode($argv[2], true), '/wall.js', json_decode($argv[3], true));
	`, code, JSON.stringify({ hooks, unplaced }), JSON.stringify(dataBlocks)], { cwd: root, encoding: 'utf8' });
}

const friendly = `
	const stages = [document.readyState];
	document.addEventListener('readystatechange', () => stages.push(document.readyState));
	window.addEventListener('load', () => { document.body.dataset.lifecycle = [...stages, 'load'].join(','); });
	document.addEventListener('DOMContentLoaded', () => {
	stages.push('DOMContentLoaded');
		const get = id => document.getElementById(id);
		document.title = 'Interactive wall';
		const label = document.createElement('label');
		label.htmlFor = 'added-input';
		label.textContent = 'Added input';
		const input = document.createElement('input');
		input.id = 'added-input';
		input.name = 'added-field';
		get('added').append(label, input);
		if (get('missing') !== null) throw new Error('invented a missing selector');
		document.querySelector('[data-tab]').onclick = () => {
			get('panel').hidden = false;
			get('panel').className = 'open wp-block-image';
			get('panel').setAttribute('data-wp-context', '{"panel":false}');
			get('panel').setAttribute('data-wp-interactive', 'untrusted');
			get('panel').setAttribute('data-ssi-state', 'untrusted');
			get('panel').setAttribute('aria-expanded', 'true');
		};
		get('filter').oninput = e => {
			const fruits = JSON.parse(document.querySelector('#stock').textContent).fruits;
			for (const card of get('cards').children) card.hidden = !card.textContent.includes(e.target.value);
			const cards = get('cards');
			cards.prepend(get('pear-card'));
			get('pinned-card').remove();
			get('results').replaceChildren(...fruits.filter(s => s.includes(e.target.value)).map(s => {
				const li = document.createElement('li');
				li.textContent = s;
				return li;
			}));
		};
		get('open').onclick = () => {
			get('dialog').showModal();
			get('dialog-caption').textContent = get('caption-template').content.textContent;
		};
		get('close').onclick = () => get('dialog').close();
		get('next').onclick = () => {
			const list = get('results');
			list.appendChild(list.firstChild); // Final child list is identical.
			const slide = get('slide');
			slide.textContent = 'Slide two';
			slide.style.width = '50px';
			slide.style.transform = 'translateX(-100%)';
			slide.style.setProperty('--i', '2');
			slide.style.opacity = 'calc(var(--i) / 4)';
			slide.setAttribute('title', 'Temporary');
			slide.removeAttribute('title'); // No net change: preserve the host's own title.
			slide.id = 'changed-slide'; // Existing ID changes remain refused.
			get('filter').value = 'P';
			get('filter').focus();
		};
		if (get('password') !== null) throw new Error('mirrored a password field');
		get('filter').onkeydown = e => { if (e.key === 'ArrowDown') get('panel').dataset.key = e.key; };
		window.onhashchange = () => { document.body.dataset.hashSeen = 'yes'; };
		document.body.dataset.pageData = window.document.getElementById('page-data') ? 'visible' : 'omitted';
		document.body.dataset.invalidDataType = window.document.getElementById('invalid-data-type') ? 'visible' : 'omitted';
		document.body.dataset.stockNote = JSON.parse(get('stock').textContent).note;
		document.body.dataset.ready = '</script><!--<script>' ? 'yes' : 'no';
	});
`;

const fixture = `<div id="wpadminbar"><a href="/?_wpnonce=secret">Admin</a></div>
	<form><input id="hidden" type="hidden" value="secret"><input id="password" type="password"></form>
	<a id="protected-link" href="/?nonce=secret">Protected</a>
	<script type="application/json" id="page-data">{"nonce":"private"}</script>
	<main class="wp-block-group is-layout-constrained">
	<nav class="wp-block-navigation" data-wp-interactive="core/navigation" data-wp-context='{"overlayOpenedBy":{}}'>
		<div class="wp-block-buttons"><div class="wp-block-button"><a class="wp-block-button__link tab" href="#panel">Tab</a></div></div>
		<div id="panel" class="wp-block-group closed" data-wp-context='{"panel":true}' hidden>Panel</div>
		<button id="open">Open</button><dialog id="dialog"><p id="dialog-caption"></p><button id="close">Close</button></dialog>
	</nav>
	<div class="wp-block-group"><input id="filter">
		<ul id="cards" class="wp-block-list"><li id="apple-card" data-wp-context='{"name":"Apple"}'>Apple</li><li id="pear-card" data-wp-context='{"name":"Pear"}'>Pear</li><li id="pinned-card">Pinned <a href="/?nonce=card-secret">Action</a></li></ul>
		<ul id="results" class="wp-block-list"><li data-wp-context='{"name":"Apple"}'>Apple</li><li>Pear</li></ul>
	</div>
	<button id="next">Next</button><figure class="wp-block-image" data-wp-interactive="core/image">
		<img src="/picture.png" alt="Slide"><figcaption id="slide" style="background:url(/picture.png);color:red">Slide one</figcaption>
	</figure><div id="added" class="wp-block-group"></div></main>`;

const platformAttributes = {
	'data-wp': 'reserved', 'data-wp-interactive': 'fixture', 'data-wp-context': '{"fixture":"canary"}',
	'data-wp-bind--src': 'context.fixture', 'data-wc-cart': 'reserved', 'data-woocommerce': 'reserved',
	'data-block-name': 'reserved', 'data-jetpack-form': 'reserved', 'data-jp-form': 'reserved',
	'data-secret': 'reserved', 'data-ssi-listing-param': 'reserved', 'data-product_id': '42',
	'data-large_image': 'reserved', 'data-lazy-src': 'reserved',
};
const platformFixture = `<main id="platform-fixture">
	<div id="created-parent"></div><img id="existing-probe"><img class="hook-probe">
	<div id="platform-siblings"><p id="trusted-node" data-wp-context='{"trusted":true}'>Trusted</p><p>Old sibling</p></div>
	</main>`;
const platformProbe = `
	const attrs = ${JSON.stringify(platformAttributes)};
	const created = document.createElement('img');
	created.setAttribute('data-probe-id', 'created');
	for (const [name, value] of Object.entries(attrs)) {
		created.setAttribute(name, value);
		document.getElementById('existing-probe').setAttribute(name.toUpperCase(), value);
	}
	created.className = 'design-photo wp-lightbox-container ajax_add_to_cart';
	document.getElementById('created-parent').append(created);
	const sibling = document.createElement('p');
	sibling.textContent = 'New sibling';
	const trusted = document.getElementById('trusted-node');
	document.body.dataset.platformSnapshot = trusted.hasAttribute('data-wp-context') ? 'visible' : 'filtered';
	trusted.remove();
	document.getElementById('platform-siblings').replaceChildren(sibling);
	for (const key of ['wp', 'jQuery', 'wc_add_to_cart_params']) {
		const node = document.createElement('img');
		node.id = node.name = key;
		document.getElementById('created-parent').append(node);
	}
	const automatic = document.createElement('img');
	automatic.src = '/?%61dd-to-cart=42';
	automatic.setAttribute('data-probe-id', 'action-resource');
	document.getElementById('created-parent').append(automatic);
	const link = document.createElement('a');
	link.href = '/?%61dd-to-cart=42';
	link.textContent = 'Fixture cart link';
	document.getElementById('created-parent').append(link);
	document.body.dataset.platformReady = 'yes';
`;

let browser;
try {
	const outside = await serve((req, res) => {
		requests.push(req.url);
		res.end('outside');
	});
	// All requests target disposable listeners; the cookie fixture is not a real login.
	const probe = `
		const attempt = (fn) => { try { fn(); } catch {} };
		const add = (tag, attrs) => {
			const node = document.createElement(tag);
			for (const [name, value] of Object.entries(attrs)) node.setAttribute(name, value);
			document.head.append(node);
			return node;
		};
		attempt(() => { document.body.dataset.parentProbe = parent.document.title; });
		attempt(() => { document.body.dataset.storageProbe = parent.localStorage.length; });
		attempt(() => navigator.sendBeacon('${outside}/beacon', 'fixture'));
		attempt(() => new WebSocket('${outside.replace('http:', 'ws:')}/socket'));
		attempt(() => new Worker('${outside}/worker'));
		attempt(() => new Worker(URL.createObjectURL(new Blob(['postMessage(1)']))));
		add('script', { src: '${outside}/script' });
		add('link', { rel: 'stylesheet', href: '${outside}/stylesheet' });
		add('link', { rel: 'dns-prefetch', href: '${outside}' });
		add('style', {}).textContent = '@import "${outside}/import";';
		add('iframe', { src: '${outside}/nested' });
		add('object', { data: '${outside}/object' });
		add('embed', { src: '${outside}/embed' });
		add('base', { href: '${outside}/base/' });
		const form = document.createElement('form');
		form.action = '${outside}/form';
		form.method = 'post';
		document.body.append(form);
		if (parent !== window) {
			form.submit();
			add('meta', { 'http-equiv': 'refresh', content: '0;url=${outside}/refresh' });
			attempt(() => { top.location = '${outside}/top'; });
			attempt(() => open('${outside}/popup'));
			document.body.dataset.rtc = typeof RTCPeerConnection;
			setTimeout(() => { location.href = '${outside}/navigate'; }, 400);
		}
		try { document.body.dataset.cookieProbe = document.cookie ? 'visible' : 'empty'; }
		catch { document.body.dataset.cookieProbe = 'blocked'; }
		document.body.dataset.privateNodes = ['wpadminbar', 'hidden', 'protected-link']
			.some(id => window.document.getElementById(id)) ? 'visible' : 'omitted';
		fetch('${outside}/connect', { mode: 'no-cors' }).catch(() => {});
		fetch('/fixture-private', { credentials: 'include' }).catch(() => {});
		new Image().src = '${outside}/image';
		document.body.dataset.probe = 'ran';
	`;
	servers[0].on('upgrade', (req, socket) => {
		requests.push(req.url);
		socket.destroy();
	});
	const origin = await serve((req, res) => {
		if (req.url === '/picture.png') {
			res.setHeader('Content-Type', 'image/png');
			res.end(Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jRZkAAAAASUVORK5CYII=', 'base64'));
			return;
		}
		if (req.url === '/wall.js') {
			res.setHeader('Content-Type', 'text/javascript');
			res.end(readFileSync(new URL('includes/walled-script.js', root)));
			return;
		}
		res.setHeader('Content-Type', 'text/html');
		if (req.url === '/fixture-private') {
			privateRequests++;
			res.end('private fixture');
			return;
		}
		res.setHeader('Set-Cookie', 'fixture_login=browser-test; Path=/; SameSite=Lax');
		if (req.url === '/existing-frame') {
			res.end(`<p>Existing frame</p><script>
				addEventListener('message', () => {
					top.postMessage({ patches: [{ id: 2, op: 'attribute', name: 'data-forged', value: 'yes' }] }, '*');
					top.postMessage('forgery attempted', '*');
				});
			</script>`);
			return;
		}
		const pages = {
			'/friendly': markup(friendly, [{ class: 'tab', attributes: { 'data-tab': 'one' } }], [
				{ id: 'stock', type: 'application/json', text: JSON.stringify({ fruits: ['Apple', 'Pear'], note: '</script>' }) },
				{ id: 'caption-template', type: 'template', text: '<span>Design caption</span>' },
				{ id: 'invalid-data-type', type: 'text/javascript', text: '' },
			]),
			'/stand-ins': markup(`
				const scope = document.getElementById('panel');
				const node = scope.querySelector('div > button[data-close]');
				if (node?.id !== 'lost-close' || node !== document.getElementById('lost-close') ||
					document.getElementById('slide').querySelector('button[data-close]') !== null ||
					document.querySelectorAll('button[data-close]').length || node.isConnected) throw Error('bad stand-in');
				document.body.dataset.standIns = 'ok';
			`, [], [], [{ tag: 'button', id: 'lost-close', attributes: { 'data-close': '' }, ancestors: ['panel'] }]),
			'/svg-carrier': `<figure class="image-hook"><img id="drawing" src="/picture.png" alt="Drawing" data-theme-state="block"></figure><button id="draw">Draw</button>${markup(`
				const svg = document.querySelector('svg#source-drawing');
				svg.setAttribute('viewBox', '0 0 10 10');
				document.getElementById('draw').addEventListener('click', () => {
					const circle = document.createElementNS('http://www.w3.org/2000/svg', 'circle');
					circle.setAttribute('r', '4');
					svg.append(circle);
				});
			`, [{ class: 'image-hook', tag: 'svg', id: 'source-drawing', classes: ['source-drawing', 'wp-lightbox-container'], attributes: {
				'data-season': 'summer', 'data-theme-state': 'source', 'data-wp-interactive': 'untrusted', alt: 'Source alt',
			} }])}`,
			'/startup-error': markup(`document.body.dataset.partial = 'kept'; throw Error('startup failure');`),
			'/isolated': markup(probe),
			'/platform': `${platformFixture}${markup(platformProbe, [{ class: 'hook-probe', attributes: {
				...platformAttributes, 'data-hook-ready': 'yes',
			} }])}`,
			'/direct': `<script>${probe}</script>`,
			'/navigation': markup(`document.body.dataset.before = 'yes';
				setTimeout(() => { location.href = 'about:blank'; }, 100);`),
			'/flood': markup(`document.body.dataset.before = 'yes';
				setTimeout(() => {
					for (let i = 0; i < 512; i++) document.body.setAttribute('data-flood', i);
				}, 100);`),
			'/creation-limit': markup(`document.body.dataset.before = 'yes';
				setTimeout(() => {
					const list = document.getElementById('results');
					let count = 0;
					const timer = setInterval(() => {
						list.replaceChildren(...Array.from({length: 100}, () => document.createElement('li')));
						if (++count === 21) clearInterval(timer);
					}, 150);
				}, 100);`),
			'/attributes': markup(`
				const box = document.getElementById('results');
				box.innerHTML = '<li id="location" name="getElementById" onclick="window.domProbe = true">Text</li>' +
					'<a href="javascript:void 0" target="_top">Bad link</a>' +
					'<a href="${outside}/link">Ordinary link</a>' +
					'<img src="${outside}/mirrored-src" srcset="${outside}/mirrored-srcset 1x" ' +
					'style="background:url(${outside}/mirrored-style)">' +
					'<video poster="${outside}/mirrored-poster"></video>' +
					'<svg><image href="${outside}/mirrored-svg"/></svg>' +
					'<form action="${outside}/mirrored-form"><input type="password"><input type="file">' +
					'<button formaction="${outside}/mirrored-submit">Submit</button></form>' +
					'<iframe srcdoc="text"></iframe><link rel="prefetch" href="${outside}/mirrored-link">';
				const slide = document.getElementById('slide');
				slide.style.setProperty('--remote', 'url(${outside}/custom)');
				slide.style.setProperty('--escaped', String.fromCharCode(92) + '75rl(${outside}/escaped)');
				slide.style.backgroundImage = 'image-set("${outside}/image-set" 1x)';
				const duplicate = document.createElement('span');
				duplicate.id = 'slide';
				box.append(duplicate);
				document.body.dataset.before = 'yes';
				window.document.getElementById('wpadminbar')?.remove();
			`),
			'/shape': markup(`document.body.dataset.before = 'yes';
				setTimeout(() => top.postMessage(JSON.parse('{"patches":[],"__proto__":{}}'), '*'), 100);`),
		};
		res.end(`<!doctype html><html><head><title>Wall fixture</title></head><body class="home page wp-embed-responsive wp-theme-twentytwentyfive">${fixture}
			<iframe id="existing-frame" sandbox="allow-scripts" src="/existing-frame"></iframe>
			${pages[req.url] ?? ''}</body></html>`);
	});
	browser = await chromium.launch({ executablePath: process.env.CHROMIUM_PATH || undefined });
	const page = await browser.newPage();
	page.setDefaultTimeout(5000);

	await page.goto(`${origin}/stand-ins`);
	await page.waitForSelector('body[data-stand-ins="ok"]');
	assert.equal(await page.locator('#lost-close').count(), 0);
	await page.goto(`${origin}/startup-error`);
	await page.waitForSelector('body[data-partial="kept"]');
	assert.equal(await page.locator('iframe[data-ssi-wall]').count(), 1);
	console.log('PASS evidence-backed scoped stand-ins and patches before a startup error');
	await page.goto(`${origin}/svg-carrier`);
	const picture = page.locator('figure.image-hook img#drawing.source-drawing[data-season="summer"]');
	await picture.waitFor();
	assert.equal(await picture.getAttribute('data-theme-state'), 'block');
	assert.equal(await picture.getAttribute('alt'), 'Drawing');
	assert.equal(await picture.getAttribute('data-wp-interactive'), null);
	assert.equal(await page.locator('.wp-lightbox-container').count(), 0);
	await page.getByRole('button', { name: 'Draw' }).click();
	await page.locator('figure.image-hook svg#drawing circle[r="4"]').waitFor({ state: 'attached' });
	assert.equal(await page.locator('svg#drawing').getAttribute('viewBox'), '0 0 10 10');
	console.log('PASS live hook attributes and classes preserve block values, IDs and platform protections; SVG replaces the inner image only after drawing');
	await page.goto(`${origin}/friendly`);
	await page.waitForSelector('body[data-ready=yes][data-lifecycle="interactive,DOMContentLoaded,complete,load"]');
	assert.equal(await page.title(), 'Interactive wall');
	assert.equal(await page.getByLabel('Added input').getAttribute('name'), 'added-field');
	await page.locator('#slide').evaluate(node => { node.title = 'Host-only update'; });
	assert.equal(await page.locator('body').getAttribute('data-stock-note'), '</script>');
	assert.equal(await page.locator('body').getAttribute('data-page-data'), 'omitted');
	assert.equal(await page.locator('body').getAttribute('data-invalid-data-type'), 'omitted');
	assert.equal(await page.locator('#stock, #caption-template').count(), 0);
	assert.equal(await page.locator('#page-data').textContent(), '{"nonce":"private"}');
	await page.locator('#panel').evaluate(node => { node.classList.add('host-only'); });
	await page.getByRole('link', { name: 'Tab' }).click();
	await page.waitForSelector('#panel.wp-block-group.open.host-only[aria-expanded=true]:not([hidden], .closed, .wp-block-image)');
	assert.equal(await page.locator('#panel').getAttribute('data-wp-context'), '{"panel":true}');
	assert.equal(await page.locator('#panel').getAttribute('data-wp-interactive'), null);
	await page.locator('#pear-card').evaluate(node => { node.retained = true; });
	await page.locator('#filter').fill('Pe');
	await page.waitForFunction(() => document.querySelector('#results').textContent === 'Pear');
	await page.waitForSelector('#apple-card[hidden]', { state: 'attached' });
	await page.waitForSelector('#cards > #pear-card:first-child');
	assert.equal(await page.locator('#pear-card').evaluate(node => node.retained), true);
	assert.equal(await page.locator('#pear-card').getAttribute('data-wp-context'), '{"name":"Pear"}');
	assert.equal(await page.locator('#results [data-wp-context]').count(), 0);
	assert.equal(await page.locator('#pinned-card a').getAttribute('href'), '/?nonce=card-secret');
	await page.getByRole('button', { name: 'Open' }).click();
	await page.waitForSelector('dialog:modal');
	await page.getByText('Design caption', { exact: true }).waitFor();
	await page.getByRole('button', { name: 'Close' }).click();
	await page.waitForSelector('dialog[open]', { state: 'detached' });
	await page.evaluate(() => {
		new MutationObserver(() => { document.body.dataset.listMoved = 'yes'; })
			.observe(document.querySelector('#results'), { childList: true });
	});
	await page.getByRole('button', { name: 'Next' }).click();
	await page.waitForFunction(() => document.querySelector('#slide').textContent === 'Slide two' &&
		document.activeElement.id === 'filter' && document.activeElement.value === 'P');
	assert.deepEqual(await page.locator('#slide').evaluate(node => [node.style.backgroundImage, node.style.color,
		node.style.width, node.style.transform, node.style.getPropertyValue('--i'), node.style.opacity, node.title]),
	['url("/picture.png")', 'red', '50px', 'translateX(-100%)', '2', 'calc(var(--i) / 4)', 'Host-only update']);
	assert.equal(await page.locator('body').getAttribute('data-list-moved'), null);
	await page.keyboard.press('ArrowDown');
	await page.waitForSelector('#panel[data-key=ArrowDown]');
	await page.locator('#password').fill('not-forwarded');
	await page.evaluate(() => { location.hash = 'panel'; });
	await page.waitForSelector('body[data-hash-seen=yes]');
	assert.equal(await page.locator('body').getAttribute('data-password-seen'), null);
	assert.equal(await page.locator('#wpadminbar').textContent(), 'Admin');
	await page.evaluate(() => {
		const frame = document.querySelector('#existing-frame').contentWindow;
		addEventListener('message', (event) => {
			if (event.source === frame && event.origin === 'null' && event.data === 'forgery attempted') {
				document.body.dataset.forgeryAttempted = 'yes';
			}
		});
		frame.postMessage('test', '*');
	});
	await page.waitForSelector('body[data-forgery-attempted=yes]');
	assert.equal(await page.locator('body').getAttribute('data-forged'), null);
	console.log('PASS WordPress blocks: lifecycle, tabs, class tokens, filter hide/rebuild/reorder, dialog, slideshow, input and mirror-only data');

	await page.goto(`${origin}/isolated`);
	await page.waitForSelector('body[data-probe=ran]');
	assert.equal(await page.locator('body').getAttribute('data-cookie-probe'), 'blocked');
	assert.equal(await page.locator('body').getAttribute('data-private-nodes'), 'omitted');
	assert.equal(await page.locator('body').getAttribute('data-parent-probe'), null);
	assert.equal(await page.locator('body').getAttribute('data-storage-probe'), null);
	assert.equal(await page.locator('body').getAttribute('data-rtc'), 'undefined');
	await page.frameLocator('#existing-frame').getByText('Existing frame').waitFor();
	await page.waitForFunction(() => !document.querySelector('[data-ssi-wall]'));
	assert.deepEqual(requests, []);
	assert.equal(privateRequests, 0);
	console.log('PASS opaque isolation, existing frame, and zero outside HTTP requests (including navigation)');

	await page.goto(`${origin}/attributes`);
	await page.waitForSelector('body[data-before=yes]');
	assert.deepEqual(await page.locator('#results li').evaluateAll(nodes => nodes.map(n => n.outerHTML)), ['<li>Text</li>']);
	await page.locator('#results li').click();
	assert.equal(await page.evaluate(() => window.domProbe), undefined);
	assert.equal(await page.locator('#slide').count(), 1);
	assert.deepEqual(await page.locator('#slide').evaluate(node => [node.style.backgroundImage,
		node.style.getPropertyValue('--remote'), node.style.getPropertyValue('--escaped')]),
	['url("/picture.png")', '', '']);
	assert.deepEqual(await page.locator('#results a').evaluateAll(nodes => nodes.map(n => n.getAttribute('href'))),
		[null, `${outside}/link`]);
	assert.equal(await page.locator('#results img').evaluate(node => node.style.backgroundImage), '');
	assert.equal(await page.locator('#results [target], #results [src], #results [srcset], #results [poster], ' +
		'#results [action], #results [formaction], #results image[href], #results input, #results iframe, #results link').count(), 0);
	assert.equal(await page.locator('#protected-link').getAttribute('href'), '/?nonce=secret');
	assert.equal(await page.locator('#wpadminbar').textContent(), 'Admin');
	assert.deepEqual(requests, []);
	console.log('PASS unsafe attributes, resource-loading CSS and clobbering refused; outside hyperlinks preserved');

	await page.goto(`${origin}/platform`);
	await page.waitForSelector('body[data-platform-ready=yes]');
	await page.waitForSelector('#created-parent [data-probe-id=created]', { state: 'attached' });
	await page.getByText('New sibling').waitFor();
	assert.equal(await page.locator('.hook-probe').getAttribute('data-hook-ready'), 'yes');
	// Inspect what a trusted runtime would see after all three update paths have run.
	const platformDirectives = await page.evaluate(async ({ outside, names }) => {
		// A trusted, deliberately late consumer of a fixed fixture binding. Its
		// three recorder paths are test canaries, not public network destinations.
		const probes = [
			['created', document.querySelector('[data-probe-id=created]')],
			['existing', document.querySelector('#existing-probe')],
			['hook', document.querySelector('.hook-probe')],
		];
		await Promise.all(probes.map(([path, node]) => {
			if (node.getAttribute('data-wp-interactive') !== 'fixture' ||
				node.getAttribute('data-wp-bind--src') !== 'context.fixture' ||
				JSON.parse(node.getAttribute('data-wp-context') ?? '{}').fixture !== 'canary') {return;}
			return new Promise(resolve => {
				node.onload = node.onerror = resolve;
				node.src = `${outside}/late-binding/${path}`;
			});
		}));
		return probes.map(([, node]) => node.getAttributeNames().filter(name => names.includes(name)));
	}, { outside, names: Object.keys(platformAttributes) });
	assert.deepEqual(requests, [], 'the trusted runtime loaded a recorder URL from projected directives');
	assert.deepEqual(platformDirectives, [[], [], []], 'reserved attributes reached the host (created, existing, hook)');
	assert.equal(await page.locator('body').getAttribute('data-platform-snapshot'), 'filtered');
	assert.equal(await page.locator('#trusted-node').count(), 0);
	assert.equal(await page.locator('[data-probe-id=created]').getAttribute('class'), 'design-photo');
	assert.equal(await page.locator('[data-probe-id=action-resource]').getAttribute('src'), null);
	assert.equal(await page.getByText('Fixture cart link').getAttribute('href'), null);
	assert.deepEqual(await page.evaluate(() => [window.wp, window.jQuery, window.wc_add_to_cart_params].map(value => typeof value)),
		['undefined', 'undefined', 'undefined']);
	assert.deepEqual(requests, []);
	console.log('PASS platform directives refused on all three paths; reserved classes, action URLs and globals protected');

	for (const route of ['navigation', 'flood', 'creation-limit', 'shape']) {
		await page.goto(`${origin}/${route}`);
		await page.waitForSelector('body[data-before=yes]');
		await page.waitForFunction(() => !document.querySelector('[data-ssi-wall]'));
		assert.equal(await page.locator('body').getAttribute('data-flood'), null);
	}
	console.log('PASS navigation, mutation flood, creation cap, and malformed message teardown');

	const connect = page.waitForResponse(response => response.url() === `${outside}/connect`);
	await page.goto(`${origin}/direct`);
	await connect;
	assert.equal(await page.locator('body').getAttribute('data-cookie-probe'), 'visible');
	assert.ok(requests.includes('/connect') && requests.includes('/image'), JSON.stringify(requests));
	console.log('PASS direct control reaches the recorder (fetch and image)');
} finally {
	await browser?.close();
	for (const server of servers) {
		server.closeAllConnections();
		await new Promise(resolve => server.close(resolve));
	}
}
