import test from 'node:test';
import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { once } from 'node:events';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { checkImport } from '../checks.mjs';

// Scores as the capture client does: text, text positions and pixels of the
// captured page and the imported one, in one browser.
const ENGINE = `
import fs from 'node:fs';
import { PNG } from 'pngjs';
import pixelmatch from 'pixelmatch';
// A glyph can be smoothed differently at the same place; a tile of the page can't.
const samePixels = (a, b) => a.width === b.width && a.height === b.height && pixelmatch(a.data, b.data, null, a.width, a.height) < 48;
export async function checkFidelity({ directory, stage, candidateUrl, routes, widths }) {
  if (stage === 'capture') return { scores: routes.flatMap((route) => widths.map((viewport) => ({
    stage, route, viewport, state: 'baseline', profile: 'desktop', pass: true, failures: [],
  }))), pending: [] };
  const { chromium } = await import('playwright');
  const browser = await chromium.launch();
  const scores = [];
  const read = async (page) => ({ ...await page.evaluate(() => {
    const runs = [], walker = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT), range = document.createRange();
    while (walker.nextNode()) if (walker.currentNode.data.trim()) {
      range.selectNodeContents(walker.currentNode);
      const { x, y } = range.getBoundingClientRect();
      runs.push(walker.currentNode.data.trim() + ' ' + Math.round(x) + ',' + Math.round(y));
    }
    return { text: document.body.innerText.replace(/\\\\s+/g, ' ').trim().length, runs: runs.join('; '), height: document.documentElement.scrollHeight };
  }), pixels: PNG.sync.read(await page.screenshot({ fullPage: true })) });
  for (const route of routes) for (const viewport of widths) {
    const page = await browser.newPage({ viewport: { width: viewport, height: 600 } });
    await page.route('https://source.test/', (r) => r.fulfill({ contentType: 'text/html', body: fs.readFileSync(directory + '/website' + route + 'index.html', 'utf8') }));
    await page.goto('https://source.test/');
    const source = await read(page);
    await page.goto(candidateUrl + route, { waitUntil: 'domcontentloaded' });
    const copy = await read(page);
    const failures = [
      ...(source.text === copy.text ? [] : ['text ' + copy.text + ' chars !== source ' + source.text]),
      ...(source.height === copy.height ? [] : ['page height ' + copy.height + 'px !== source ' + source.height + 'px']),
      ...(source.runs === copy.runs ? [] : ['text position differs for 1 matched text run(s)']),
      ...(samePixels(source.pixels, copy.pixels) ? [] : ['pixel region 0,0 48x48 (1 tiles) in div']),
    ];
    scores.push({ stage: 'materialization', route, viewport, state: 'baseline', profile: 'desktop', pass: !failures.length, failures });
    await page.close();
  }
  await browser.close();
  return { scores, pending: [] };
}
`;

// The copy beside the form is centered, so it moves with the row's height.
const CSS = `body{margin:0;font:16px/1.5 sans-serif}main{display:flex;align-items:center;gap:20px;padding:20px}
main>*{flex:1}.panel{box-sizing:border-box;padding:24px;background:#fff8e8;border:1px solid #cba;border-radius:12px}
.panel label{display:block;font-weight:600}.panel .field{display:block;box-sizing:border-box;width:100%;height:40px;margin:4px 0 12px;border:1px solid #876;border-radius:6px;background:#fff;font:inherit}
.panel .go{display:block;box-sizing:border-box;width:100%;height:44px;border:0;border-radius:6px;background:#174;color:#fff;font:600 16px/1.5 sans-serif}
.mode{border:0;padding:4px 8px;background:none;color:#174;font:14px/1.5 sans-serif;text-decoration:none}form.wp{display:contents}`;
const page = (form, { after = '<p>Call the desk for help.</p>', css = CSS } = {}) =>
  `<!doctype html><html><head><meta charset="utf-8"><style>${css}</style></head><body><main><section><h1>Member area</h1><p>See your bookings.</p></section>${form}</main>${after}<footer>Front desk</footer></body></html>`;
const source = ({ mode = '<button type="button" class="mode">Log in</button><button type="button" class="mode">Create an account</button>', type = 'password' } = {}) =>
  `<form class="panel">${mode}<label for="a">Email</label><input class="field" id="a" type="email"><label for="b">Password</label><input class="field" id="b" type="${type}"><button class="go">Log in</button></form>`;
const wordpress = ({ panel = 'panel', field = 'field', go = 'go', action = '/wp-login.php', type = 'password', extra = '' } = {}) =>
  `<div class="wp-block-group ${panel} blocks-engine-login-form-1a2b3c4d"><div class="logged-out has-login-form wp-block-loginout"><form class="wp" name="loginform" action="${action}" method="post">
<label for="user_login">Username or Email Address</label><input class="${field}" id="user_login" type="text" name="log"><label for="user_pass">Password</label><input class="${field}" id="user_pass" type="${type}" name="pwd">
<label><input type="checkbox" name="rememberme"> Remember Me</label><input class="${go}" type="submit" value="Log In"></form></div>${extra}<div class="wp-block-buttons"><div class="wp-block-button"><a class="mode" href="/wp-login.php?action=register">Create an account</a></div></div></div>`;

// Route: [source, import, is the form accepted, does the page still differ].
const cases = {
  '/styled/': [page(source()), page(wordpress()), true, false],
  // Outside an accepted form everything is still compared.
  '/text/': [page(source()), page(wordpress(), { after: '<p>Call the desk for hope.</p>' }), true, true],
  '/gap/': [page(source()), page(wordpress(), { after: '<p style="margin-top:42px">Call the desk for help.</p>' }), true, true],
  '/moved/': [page(source()), page(wordpress(), { css: `${CSS}.panel{position:relative;top:12px}` }), true, true],
  // A form without the author's look is not accepted.
  '/unstyled/': [page(source()), page(wordpress({ panel: '', field: '', go: '' })), false, true],
  '/no-card/': [page(source()), page(wordpress({ panel: '' }), { css: CSS.replaceAll('.panel .', '.') }), false, true],
  '/default-fields/': [page(source()), page(wordpress({ field: '' })), false, true],
  '/button-color/': [page(source()), page(wordpress(), { css: CSS.replace('background:#174', 'background:#36c') }), false, true],
  // Nor is anything but a login form that became WordPress's own.
  '/missing/': [page(source()), page('<div class="wp-block-group panel blocks-engine-login-form-1a2b3c4d"></div>'), false, true],
  '/other-action/': [page(source()), page(wordpress({ action: '/subscribe/' })), false, true],
  '/lost-content/': [page(source({ mode: '<h2>Welcome back</h2>' })), page(wordpress()), false, true],
  '/extra-content/': [page(source()), page(wordpress({ extra: '<p>Unrelated</p>' })), false, true],
  '/not-login/': [page(source({ type: 'text' })), page(wordpress({ type: 'text' })), null, true],
};

test("WordPress's own login form is accepted in the author's look, and hides nothing else", { timeout: 240_000 }, async (t) => {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'login-form-'));
  t.after(() => fs.rmSync(dir, { recursive: true, force: true }));
  const write = (file, content) => {
    fs.mkdirSync(path.dirname(path.join(dir, file)), { recursive: true });
    fs.writeFileSync(path.join(dir, file), typeof content === 'string' ? content : JSON.stringify(content));
    return path.join(dir, file);
  };
  const routes = Object.keys(cases);
  // Its own process: checkImport blocks this one while compare runs.
  const server = spawn(process.execPath, ['-e', `
    const pages = ${JSON.stringify(Object.fromEntries(routes.map((route) => [route, cases[route][1]])))};
    const server = require('node:http').createServer((request, response) => {
      response.writeHead(pages[request.url] ? 200 : 404, { 'content-type': 'text/html' });
      response.end(pages[request.url]);
    }).listen(0, '127.0.0.1', () => console.log(server.address().port));
  `], { stdio: ['ignore', 'pipe', 'inherit'] });
  t.after(() => server.kill());
  const [port] = await once(server.stdout, 'data');

  const file = (route) => `website${route}index.html`;
  const capture = 'source/example.test';
  for (const route of routes) write(`${capture}/${file(route)}`, cases[route][0]);
  write(`${capture}/capture-receipt.json`, { producer: { name: 'data-liberation', version: '0.52.7' }, routes: routes.map((route) => ({ path: file(route), url: `https://example.test${route}` })) });
  write(`${capture}/fidelity-reference.json`, { entries: routes.map((route) => ({ route, viewport: 768 })) });
  const report = 'site/wp-content/static-site-importer/run';
  write(`${report}/import-report.json`, {});
  write(`${report}/materialization-receipt.json`, {});
  write('client/capture-engine.bundle.mjs', ENGINE);
  const clientEntry = write('client/cli.mjs', '');
  fs.symlinkSync(fileURLToPath(new URL('../../../node_modules', import.meta.url)), path.join(dir, 'client/node_modules'));

  const scope = [{ cells: routes.map((route) => ({ route, width: 768 })) }];
  const { result } = await checkImport({ url: 'https://example.test/', 'wp-url': `http://127.0.0.1:${String(port).trim()}`, site: path.join(dir, 'site'), source: path.join(dir, 'source'), out: path.join(dir, 'checks'), 'wp-cli': 'false', 'check-scope': scope }, { serve: false, clientEntry });

  const failing = new Set(result.findings.filter((f) => f.check === 'visual_parity' && f.severity === 'blocker').flatMap((f) => f.occurrences.map((o) => o.source_route)));
  const forms = new Map((result.wordpress_login_forms || []).map((form) => [form.route, form]));
  assert.deepEqual(Object.fromEntries(routes.map((route) => [route, [forms.get(route)?.accepted ?? null, failing.has(route)]])),
    Object.fromEntries(routes.map((route) => [route, cases[route].slice(2)])));
  // The accepted difference stays in the findings, with where and why.
  const { source_height, imported_height, ...accepted } = forms.get('/styled/');
  assert.deepEqual(accepted, { route: '/styled/', width: 768, profile: 'desktop', accepted: true, reason: 'WordPress prints its own login form' });
  assert.notEqual(source_height, imported_height);
  assert.match(forms.get('/button-color/').differences.join(), /submit background: source rgb\(17, 119, 68\)/);
});
