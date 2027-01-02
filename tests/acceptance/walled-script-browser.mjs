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

function markup(code, hooks = []) {
	return execFileSync('php', ['-r', `
		define('ABSPATH', __DIR__);
		require 'includes/class-static-site-importer-walled-script.php';
		echo Static_Site_Importer_Walled_Script::markup($argv[1], json_decode($argv[2], true), '/wall.js');
	`, code, JSON.stringify({ hooks })], { cwd: root, encoding: 'utf8' });
}

const friendly = `
	const get = id => document.getElementById(id);
	get('missing').addEventListener('click', () => {});
	document.querySelector('[data-tab]').onclick = () => { get('panel').hidden = false; };
	get('filter').oninput = e => {
		get('results').replaceChildren(...['Apple', 'Pear'].filter(s => s.includes(e.target.value)).map(s => {
			const li = document.createElement('li');
			li.textContent = s;
			return li;
		}));
	};
	get('open').onclick = () => get('dialog').showModal();
	get('close').onclick = () => get('dialog').close();
	get('next').onclick = () => {
		const list = get('results');
		list.appendChild(list.firstChild); // Final child list is identical.
		get('slide').textContent = 'Slide two';
		get('filter').value = 'P';
		get('filter').focus();
	};
	get('password').oninput = e => { document.body.dataset.passwordSeen = e.target.value; };
	get('filter').onkeydown = e => { if (e.key === 'ArrowDown') get('panel').dataset.key = e.key; };
	window.onhashchange = () => { document.body.dataset.hashSeen = 'yes'; };
	document.body.dataset.ready = '</script><!--<script>' ? 'yes' : 'no';
`;

const fixture = `<div id="wpadminbar"><a href="/?_wpnonce=secret">Admin</a></div>
	<form><input id="hidden" type="hidden" value="secret"><input id="password" type="password"></form>
	<a id="protected-link" href="/?nonce=secret">Protected</a>
	<main><button class="tab" type="button">Tab</button><p id="panel" hidden>Panel</p>
	<input id="filter"><ul id="results"><li>Apple</li><li>Pear</li></ul>
	<button id="open">Open</button><dialog id="dialog"><button id="close">Close</button></dialog>
	<button id="next">Next</button><p id="slide">Slide one</p></main>`;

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
			'/friendly': markup(friendly, [{ class: 'tab', attributes: { 'data-tab': 'one' } }]),
			'/isolated': markup(probe),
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
				box.innerHTML = '<li id="clobber" name="clobber" onclick="window.domProbe = true">Text</li>' +
					'<a href="javascript:void 0" target="_top">Bad link</a>' +
					'<a href="${outside}/link">Ordinary link</a>' +
					'<img src="${outside}/mirrored-src" srcset="${outside}/mirrored-srcset 1x" ' +
					'style="background:url(${outside}/mirrored-style)">' +
					'<video poster="${outside}/mirrored-poster"></video>' +
					'<svg><image href="${outside}/mirrored-svg"/></svg>' +
					'<form action="${outside}/mirrored-form"><input type="password"><input type="file">' +
					'<button formaction="${outside}/mirrored-submit">Submit</button></form>' +
					'<iframe srcdoc="text"></iframe><link rel="prefetch" href="${outside}/mirrored-link">';
				document.body.dataset.before = 'yes';
				window.document.getElementById('wpadminbar')?.remove();
			`),
			'/shape': markup(`document.body.dataset.before = 'yes';
				setTimeout(() => top.postMessage(JSON.parse('{"patches":[],"__proto__":{}}'), '*'), 100);`),
		};
		res.end(`<!doctype html><html><head><title>Wall fixture</title></head><body>${fixture}
			<iframe id="existing-frame" sandbox="allow-scripts" src="/existing-frame"></iframe>
			${pages[req.url] ?? ''}</body></html>`);
	});
	browser = await chromium.launch({ executablePath: process.env.CHROMIUM_PATH || undefined });
	const page = await browser.newPage();
	page.setDefaultTimeout(5000);
	await page.goto(`${origin}/friendly`);
	await page.waitForSelector('body[data-ready=yes]');
	await page.getByRole('button', { name: 'Tab' }).click();
	await page.waitForSelector('#panel:not([hidden])');
	await page.locator('#filter').fill('Pe');
	await page.waitForFunction(() => document.querySelector('#results').textContent === 'Pear');
	await page.getByRole('button', { name: 'Open' }).click();
	await page.waitForSelector('dialog:modal');
	await page.getByRole('button', { name: 'Close' }).click();
	await page.waitForSelector('dialog[open]', { state: 'detached' });
	await page.evaluate(() => {
		new MutationObserver(() => { document.body.dataset.listMoved = 'yes'; })
			.observe(document.querySelector('#results'), { childList: true });
	});
	await page.getByRole('button', { name: 'Next' }).click();
	await page.waitForFunction(() => document.querySelector('#slide').textContent === 'Slide two' &&
		document.activeElement.id === 'filter' && document.activeElement.value === 'P');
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
	console.log('PASS friendly tabs, filter, dialog, slideshow, input, keys, hash, protected DOM and forged sibling message rejection');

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
	assert.deepEqual(await page.locator('#results a').evaluateAll(nodes => nodes.map(n => n.getAttribute('href'))),
		[null, `${outside}/link`]);
	assert.equal(await page.locator('#results [target], #results [src], #results [srcset], #results [poster], ' +
		'#results [action], #results [formaction], #results [style], #results image[href], #results input, #results iframe, #results link').count(), 0);
	assert.equal(await page.locator('#protected-link').getAttribute('href'), '/?nonce=secret');
	assert.equal(await page.locator('#wpadminbar').textContent(), 'Admin');
	assert.deepEqual(requests, []);
	console.log('PASS unsafe DOM payloads refused and outside hyperlinks preserved');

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
