import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { mkdir, mkdtemp, readFile, symlink, writeFile } from 'node:fs/promises';
import { createServer } from 'node:net';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { once } from 'node:events';
import { chromium } from 'playwright';
import { provisionWordPress } from '../../lib/disposable-wordpress.mjs';

const expect = (locator) => ({
	toBeVisible: () => locator.waitFor({state:'visible'}),
	toBeHidden: () => locator.waitFor({state:'hidden'}),
	toHaveCount: async (count) => assert.equal(await locator.count(), count),
	toHaveClass: () => locator.and(locator.page().locator('.is-menu-open')).waitFor(),
	toHaveAttribute: (name, value) => locator.and(locator.page().locator(`[${name}="${value}"]`)).waitFor(),
});

const socket = createServer().listen(0, '127.0.0.1');
await once(socket, 'listening');
const { port } = socket.address();
await new Promise(resolve => socket.close(resolve));
const origin = `http://127.0.0.1:${port}`;
const wp = await provisionWordPress({ workDir: await mkdtemp(join(tmpdir(), 'ssi-walled-')), origin });
const root = fileURLToPath(new URL('../..', import.meta.url));
let server, browser;
try {
	await symlink(root, join(wp.wpDir, 'wp-content/plugins/static-site-importer'), 'dir');
	wp.wpRun(['plugin', 'activate', 'static-site-importer']);
	wp.wpRun(['option', 'update', 'permalink_structure', '/%postname%/']);
	const importPages = (policy) => {
		process.env.SSI_WALLED_TEST_POLICY = policy;
		delete process.env.SSI_WALLED_TEST_RESUME;
		for (let i = 0; i < 8; i++) {
			const result = JSON.parse(wp.wpRun(['eval-file', join(root, 'tests/acceptance/walled-import-wordpress.php')]).stdout);
			if (!result.resume) {assert.equal(result.length, 2); return result;}
			process.env.SSI_WALLED_TEST_RESUME = JSON.stringify(result.resume);
		}
		throw new Error('Import did not finish');
	};
	const pages = importPages('walled');
	wp.wpRun(['plugin', 'deactivate', 'static-site-importer']);
	const router = join(wp.wpDir, 'ssi-test-router.php');
	await writeFile(router, `<?php
		$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
		if (is_file(__DIR__ . $path)) { return false; }
		require __DIR__ . '/index.php';`);
	server = spawn('php', ['-S', `127.0.0.1:${port}`, '-t', wp.wpDir, router], { stdio: 'ignore' });
	browser = await chromium.launch({ executablePath: process.env.CHROMIUM_PATH || undefined });
	const page = await browser.newPage({ viewport: {width: 390, height: 850} });
	page.setDefaultTimeout(12000);
	const handlerErrors = [];
	const cspWarnings = [];
	page.on('pageerror', error => handlerErrors.push(error.message));
	page.on('console', message => {
		if (/Unrecognized Content-Security-Policy directive.*webrtc/i.test(message.text())) {cspWarnings.push(message.text());}
	});
	for (const { url, id } of pages) {
		await page.goto(url);
		await expect(page.locator('body')).toHaveAttribute('data-wall-ready', 'yes');
		await expect(page.locator('body')).toHaveAttribute('data-before-throw', 'yes');
		const apple = page.locator('.fruit-card[data-season="summer"]').filter({hasText:'Apple card'});
		await expect(apple).toHaveCount(1);
		await expect(apple).toBeHidden();
		await page.getByRole('button', {name:'Filter fruit'}).click();
		await expect(page.locator('body')).toHaveAttribute('data-season', 'summer');
		await expect(page.getByText('Pear card')).toBeHidden();
		await expect(apple).toBeVisible();
		await page.getByRole('button', {name:'Open popup'}).click();
		const popupText = page.getByText(new URL(url).pathname === '/' ? 'Hello from Walled Home' : 'Hello from Walled Other');
		await expect(popupText).toBeVisible();
		await page.getByRole('button', {name:'Back', exact:true}).click();
		await expect(popupText).toBeHidden();
		await page.getByRole('button', {name:'Next slide'}).click();
		await expect(page.getByText('Slide two')).toBeVisible();
		await expect(page.locator('body')).toHaveAttribute('data-wall-last-press', 'next-slide');
		await page.locator('.wp-block-navigation__responsive-container-open').click();
		await expect(page.locator('.wp-block-navigation__responsive-container')).toHaveClass();
		assert.equal(await page.locator('body').getAttribute('data-wall-last-press'), 'next-slide');
		await expect(page.locator('[data-wall-menu-press]')).toHaveCount(0);
		const rest = await page.request.get(`${origin}/?rest_route=/wp/v2/pages/${id}`);
		assert.ok(rest.ok());
		assert.doesNotMatch(await rest.text(), /walled_script|popup-data|data-ssi-wall-config/);
	}
	assert.equal(handlerErrors.length, 2);
	assert.ok(handlerErrors.every(message => message.includes('textContent')));
	assert.deepEqual(cspWarnings, []);
	console.log('PASS both imported routes: source-attribute CSS, filter, data popup, fallback close, slideshow, startup and handler isolation, native menu and private REST metadata; importer deactivated');
	await page.goto(`${origin}/wp-login.php`);
	await page.locator('#user_login').fill('admin');
	await page.locator('#user_pass').fill('password');
	await page.locator('#wp-submit').click();
	for (const { id } of pages) {
		await page.goto(`${origin}/wp-admin/post.php?post=${id}&action=edit`);
		await page.waitForFunction(() => window.wp?.data?.select('core/block-editor')?.getBlocks()?.length > 0);
		const invalid = await page.evaluate(() => {
			const flatten = (blocks) => blocks.flatMap(b => [b, ...flatten(b.innerBlocks)]);
			return flatten(wp.data.select('core/block-editor').getBlocks()).filter(b => !b.isValid).map(b => b.name);
		});
		assert.deepEqual(invalid, []);
		assert.equal(await page.locator('[data-ssi-wall-config]').count(), 0);
	}
	console.log('PASS both pages open with valid editor blocks and no wall');
	wp.wpRun(['option', 'update', 'static_site_importer_walled_scripts', '0']);
	for (const {url} of pages) assert.doesNotMatch(await (await page.request.get(url)).text(), /data-ssi-wall-config|walled-script\.js/);
	console.log('PASS site switch removes the runtime immediately');
	wp.wpRun(['option', 'delete', 'static_site_importer_walled_scripts']);
	wp.wpRun(['plugin', 'activate', 'static-site-importer']);
	for (const {url} of importPages('inert')) {
		assert.doesNotMatch(await (await page.request.get(url)).text(), /be-hook-|data-ssi-wall-config|walled-script\.js|popup-data/);
	}
	console.log('PASS inert re-import removes private payloads and frontend hook/runtime markup');
	const source = join(wp.wpDir, 'walled-cli-source');
	await mkdir(source);
	await writeFile(join(source, 'index.html'), '<!doctype html><title>CLI wall</title><p>CLI page</p><script>document.body.dataset.cliWall = "yes";</script>');
	wp.wpRun(['static-site-importer', 'import', source, '--slug=walled-cli-proof', '--client-script-policy=walled', '--user=admin']);
	await page.goto(origin);
	await expect(page.locator('body')).toHaveAttribute('data-cli-wall', 'yes');
	console.log('PASS WP-CLI directory import honors the walled flag');
	const capture = join(wp.wpDir, 'live-capture');
	await mkdir(join(capture, 'website'), { recursive: true });
	await writeFile(join(capture, 'capture-receipt.json'), JSON.stringify({ schema: 'blocks-engine-capture/capture-receipt/v1', websiteRoot: 'website' }));
	await writeFile(join(capture, 'website', 'index.html'), '<!doctype html><title>Capture</title><p>Captured page</p><script>document.body.dataset.captureWall = "yes";</script>');
	const report = join(wp.wpDir, 'capture-import-report.json');
	wp.wpRun(['static-site-importer', 'import', capture, '--slug=capture-proof', '--client-script-policy=walled', '--user=admin', `--report=${report}`]);
	const policy = JSON.parse(await readFile(report, 'utf8')).client_script_policy;
	assert.equal(policy.policy, 'inert');
	assert.equal(policy.requested_policy, 'walled');
	assert.doesNotMatch(await (await page.request.get(origin)).text(), /data-ssi-wall-config|walled-script\.js/);
	console.log('PASS WP-CLI live capture stays inert and reports the walled downgrade');
} finally {
	await browser?.close();
	if (server && server.exitCode === null) {
		const exited = once(server, 'exit');
		server.kill();
		await exited;
	}
	await wp.close();
}
