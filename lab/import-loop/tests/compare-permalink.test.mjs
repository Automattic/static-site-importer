import test from 'node:test';
import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { once } from 'node:events';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { checkImport } from '../checks.mjs';

// Navigates and reports as the capture client's checkFidelity does: candidate
// base plus capture route, in a browser from the client's own Playwright.
const ENGINE = `
export async function checkFidelity({ candidateUrl, routes, widths }) {
  const { chromium } = await import('playwright');
  const browser = await chromium.launch();
  const scores = [], pending = [];
  for (const route of routes) for (const viewport of widths) {
    const cell = { stage: 'materialization', route, viewport, state: 'baseline', profile: 'desktop' };
    const page = await browser.newPage();
    try {
      const url = candidateUrl + route;
      const response = await page.goto(url, { waitUntil: 'domcontentloaded' });
      if (!response.ok()) throw new Error('Observation HTTP ' + response.status() + ': ' + url);
      scores.push({ ...cell, liberated: { title: await page.title() }, pass: true, failures: [] });
    } catch (error) { pending.push({ ...cell, reason: String(error) }); }
    await page.close();
  }
  await browser.close();
  return { scores, pending };
}
`;

test('visual parity measures an archive WordPress serves only at its permalink', { timeout: 120_000 }, async (t) => {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'compare-permalink-'));
  t.after(() => fs.rmSync(dir, { recursive: true, force: true }));
  const write = (file, content) => {
    fs.mkdirSync(path.dirname(path.join(dir, file)), { recursive: true });
    fs.writeFileSync(path.join(dir, file), typeof content === 'string' ? content : JSON.stringify(content));
    return path.join(dir, file);
  };
  const moved = '/blog/tags/cam%C3%A9ra/', kept = '/blog/tags/audit/', gone = '/blog/tags/gone/';
  const pages = { '/tag/camera/': 'Permalink', [kept]: 'Capture route', '/tag/audit/': 'Permalink' };
  // Its own process: checkImport blocks this one while compare runs.
  const server = spawn(process.execPath, ['-e', `
    const pages = ${JSON.stringify(pages)};
    const server = require('node:http').createServer((request, response) => {
      const title = pages[request.url] ?? 'Not found';
      response.writeHead(pages[request.url] ? 200 : 404, { 'content-type': 'text/html' });
      response.end('<!doctype html><title>' + title + '</title><p>' + title + '</p>');
    }).listen(0, '127.0.0.1', () => console.log(server.address().port));
  `], { stdio: ['ignore', 'pipe', 'inherit'] });
  t.after(() => server.kill());
  const [port] = await once(server.stdout, 'data');

  const routes = [moved, kept, gone];
  const files = routes.map((route) => `website${route}index.html`);
  const capture = 'source/example.test';
  for (const file of files) write(`${capture}/${file}`, '<!doctype html><title>Tag</title><p>Tag</p>');
  write(`${capture}/capture-receipt.json`, { producer: { name: 'data-liberation', version: '0.52.7' }, routes: files.map((file, i) => ({ path: file, url: `https://example.test${routes[i]}` })) });
  write(`${capture}/fidelity-reference.json`, { entries: routes.flatMap((route) => [390, 768].map((viewport) => ({ route, viewport }))) });
  const report = 'site/wp-content/static-site-importer/run';
  write(`${report}/import-report.json`, {});
  write(`${report}/materialization-receipt.json`, { skipped_targets: files.map((source_path, i) => ({ source_path, wordpress_route: ['/tag/camera/', '/tag/audit/', '/tag/gone/'][i] })) });
  write('client/capture-engine.bundle.mjs', ENGINE);
  const clientEntry = write('client/cli.mjs', '');
  fs.symlinkSync(fileURLToPath(new URL('../../../node_modules', import.meta.url)), path.join(dir, 'client/node_modules'));

  const origin = `http://127.0.0.1:${String(port).trim()}`;
  // Scoped to visual cells: the editor checks measure other widths.
  const scope = [{ cells: routes.flatMap((route) => [390, 768].map((width) => ({ route, width }))) }];
  const { result } = await checkImport({ url: 'https://example.test/', 'wp-url': origin, site: path.join(dir, 'site'), source: path.join(dir, 'source'), out: path.join(dir, 'checks'), 'wp-cli': 'false', 'check-scope': scope }, { serve: false, clientEntry });

  const cells = (route) => result.visual.filter((cell) => cell.route === route);
  assert.deepEqual(cells(moved).map((cell) => [cell.verified, cell.scores[0]?.liberated.title]), Array(2).fill([true, 'Permalink']));
  // A capture route that serves is still compared there.
  assert.deepEqual(cells(kept).map((cell) => [cell.verified, cell.scores[0]?.liberated.title]), Array(2).fill([true, 'Capture route']));
  // A page served at neither address stays unmeasured.
  const missing = result.findings.filter((finding) => finding.subject === 'observation_404');
  assert.deepEqual(missing.flatMap((finding) => finding.occurrences.map((o) => o.source_route)), Array(2).fill(gone));
  assert.deepEqual(result.compare_routes, { [`${origin}${moved}`]: `${origin}/tag/camera/` });
});
