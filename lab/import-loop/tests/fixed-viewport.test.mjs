import test from 'node:test';
import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { once } from 'node:events';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { checkImport } from '../checks.mjs';

// Scores as the capture client does: the capture's page and the import's in one
// browser, a phone at 390px and a desktop at 768px.
const ENGINE = `
import fs from 'node:fs';
export async function checkFidelity({ directory, stage, candidateUrl, routes, widths }) {
  // The export matches its frozen reference in this fixture. Capture checks
  // have no candidate URL and must not navigate to the imported site.
  if (stage === 'capture') return { scores: routes.flatMap((route) => widths.map((viewport) => ({
    stage, route, viewport, state: 'baseline', profile: viewport === 390 ? 'mobile' : 'desktop', pass: true, failures: [],
  }))), pending: [] };
  const { chromium } = await import('playwright');
  const browser = await chromium.launch();
  const scores = [];
  const read = (page) => page.evaluate(() => { const box = document.querySelector('p').getBoundingClientRect(); return { x: box.x, y: box.y }; });
  for (const route of routes) for (const viewport of widths) {
    const phone = viewport === 390;
    const page = await browser.newPage({ viewport: { width: viewport, height: 900 }, isMobile: phone, hasTouch: phone });
    await page.route('https://source.test/', (r) => r.fulfill({ contentType: 'text/html', body: fs.readFileSync(directory + '/website' + route + 'index.html', 'utf8') }));
    await page.goto('https://source.test/');
    const source = await read(page);
    await page.goto(candidateUrl + route);
    const copy = await read(page);
    const failures = source.x === copy.x && source.y === copy.y ? [] : ['text position differs for 1 matched text run(s): "Text" source (' + source.x + ',' + source.y + '), copy (' + copy.x + ',' + copy.y + ')'];
    scores.push({ stage: 'materialization', route, viewport, state: 'baseline', profile: phone ? 'mobile' : 'desktop', pass: !failures.length, failures });
    await page.close();
  }
  await browser.close();
  return { scores, pending: [] };
}
`;

test('a fixed-width source viewport is one advisory and hides no other difference', { timeout: 120_000 }, async (t) => {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'fixed-viewport-'));
  t.after(() => fs.rmSync(dir, { recursive: true, force: true }));
  const write = (file, content) => {
    fs.mkdirSync(path.dirname(path.join(dir, file)), { recursive: true });
    fs.writeFileSync(path.join(dir, file), typeof content === 'string' ? content : JSON.stringify(content));
    return path.join(dir, file);
  };
  const html = (viewport, top = 0) => `<!doctype html><meta name="viewport" content="${viewport}" /><style>body{margin:0}p{width:800px;margin:${top}px auto 0}</style><p>Text</p>`;
  const core = 'width=device-width, initial-scale=1';
  // Route: [source, import, the receipt names its viewport as lost].
  const cases = {
    '/same/': [html('width=1100'), html(core), true],
    '/moved/': [html('width=1100'), html(core, 40), true],
    '/unreported/': [html('width=1100'), html(core), false],
    '/responsive/': [html(core), html(core, 40), false],
  };
  const routes = Object.keys(cases);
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
  write(`${capture}/fidelity-reference.json`, { entries: routes.flatMap((route) => [390, 768].map((viewport) => ({ route, viewport }))) });
  const report = 'site/wp-content/static-site-importer/run';
  write(`${report}/import-report.json`, {});
  write(`${report}/materialization-receipt.json`, { completed: { viewport_metadata: { status: 'report_only', diagnostics: [{ reason_code: 'viewport_metadata_not_core_default', source_paths: routes.filter((route) => cases[route][2]).map(file) }] } } });
  write('client/capture-engine.bundle.mjs', ENGINE);
  const clientEntry = write('client/cli.mjs', '');
  fs.symlinkSync(fileURLToPath(new URL('../../../node_modules', import.meta.url)), path.join(dir, 'client/node_modules'));

  const scope = [{ cells: routes.flatMap((route) => [390, 768].map((width) => ({ route, width }))) }];
  const { result } = await checkImport({ url: 'https://example.test/', 'wp-url': `http://127.0.0.1:${String(port).trim()}`, site: path.join(dir, 'site'), source: path.join(dir, 'source'), out: path.join(dir, 'checks'), 'wp-cli': 'false', 'check-scope': scope }, { serve: false, clientEntry });

  const cells = (check) => result.findings.filter((f) => f.check === check).flatMap((f) => f.occurrences.map((o) => `${f.severity} ${o.source_route} ${o.width}`)).sort();
  assert.deepEqual(cells('visual_parity'), ['/moved/ 390', '/moved/ 768', '/responsive/ 390', '/responsive/ 768', '/unreported/ 390'].map((cell) => `blocker ${cell}`));
  assert.deepEqual(cells('source_fixed_viewport'), ['advisory /moved/ 390', 'advisory /same/ 390']);
  // The sideways scroll visitors get stays in the evidence.
  assert.deepEqual(result.findings.find((f) => f.check === 'source_fixed_viewport').occurrences[0].evidence, { source_viewport: 'width=1100', served_layout_width: 390, served_scroll_width: 800 });
});
