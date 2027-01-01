import assert from 'node:assert/strict';
import { createHash } from 'node:crypto';
import { once } from 'node:events';
import { createServer } from 'node:http';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';
import { checkImport } from '../checks.mjs';

const artwork = '<svg xmlns="http://www.w3.org/2000/svg" width="60" height="60"><circle cx="30" cy="30" r="26" fill="orange"/></svg>';
const assetHash = createHash('sha256').update(artwork).digest('hex');
const page = (hidden, extra = 0) => `<!doctype html><style>body{margin:0}button:not([hidden]){display:block;height:40px}img{display:block;margin-top:${extra}px}</style><button type="button"${hidden ? ' hidden' : ''}>Show ingredients</button><img src="/muffin.svg" alt="Muffin">`;
const imageFailure = (offset) => `image geometry differs for 1 matched image(s): muffin source 60x60 at (0,40), copy 60x60 at (0,${offset})`;
const otherFailure = 'text 21 chars !== source 26';

test('image parity uses the inert upload when revealing its hidden button caused the entire mismatch', { timeout: 120_000 }, async (t) => {
  const scratch = fs.mkdtempSync(path.join(os.tmpdir(), 'upload-parity-'));
  t.after(() => fs.rmSync(scratch, { recursive: true, force: true }));
  const write = (relative, content) => {
    const file = path.join(scratch, relative);
    fs.mkdirSync(path.dirname(file), { recursive: true });
    fs.writeFileSync(file, typeof content === 'string' ? content : JSON.stringify(content));
    return file;
  };
  const url = 'https://example-bakery.test/';
  const capture = 'source/example-bakery.test';
  const routes = ['/', '/menu/'];
  const scope = [{ check: 'visual_parity', cells: routes.map((route) => ({ route, width: 390 })) }];
  const pages = { '/': page(true), '/menu/': page(true, 18) };
  const server = createServer((req, res) => {
    res.writeHead(pages[req.url] || req.url === '/muffin.svg' ? 200 : 404, { 'Content-Type': req.url === '/muffin.svg' ? 'image/svg+xml' : 'text/html' });
    res.end(req.url === '/muffin.svg' ? artwork : pages[req.url]);
  }).listen(0, '127.0.0.1');
  t.after(() => server.close());
  await once(server, 'listening');
  write(`${capture}/.loop-upload-input`, 'invented revision');
  write(`${capture}/.loop-upload/muffin.svg`, artwork);
  for (const route of routes) {
    write(`${capture}/.loop-upload${route}index.html`, `${page(true)}<script>document.querySelector('button').hidden = false;</script>`);
    write(`${capture}/website${route}index.html`, page(false));
  }
  write(`${capture}/reference/page.html`, page(false));
  write(`${capture}/capture-receipt.json`, { producer: { name: 'data-liberation', version: '0.52.7' }, routes: routes.map((route) => ({ path: `website${route}index.html`, url: new URL(route, url).href })) });
  write(`${capture}/fidelity-reference.json`, { entries: routes.map((route) => ({ route, viewport: 390, profile: 'desktop', state: 'baseline', document: { path: 'reference/page.html' } })) });
  write('site/wp-content/static-site-importer/run/import-report.json', {});
  const scores = routes.map((route) => {
    const offset = route === '/' ? 0 : 18;
    const observation = (y) => ({ docWidth: 390, docHeight: 900, images: [{ assetHash, x: 0, y, width: 60, height: 60 }] });
    return { route, viewport: 390, state: 'baseline', profile: 'desktop', stage: 'materialization', pass: false, failures: [imageFailure(offset), otherFailure], source: observation(40), liberated: observation(offset) };
  });
  write('client/capture-engine.bundle.mjs', `export async function checkFidelity({stage}) { return { scores: stage === 'capture' ? [] : ${JSON.stringify(scores)}, pending: [] }; }`);
  const clientEntry = write('client/cli.mjs', '');
  fs.symlinkSync(fileURLToPath(new URL('../../../node_modules', import.meta.url)), path.join(scratch, 'client/node_modules'));
  const { result } = await checkImport({ url, 'wp-url': `http://127.0.0.1:${server.address().port}`, site: path.join(scratch, 'site'), source: path.join(scratch, 'source'), out: path.join(scratch, 'checks'), 'wp-cli': 'false', 'check-scope': scope }, { serve: false, clientEntry });
  const images = result.findings.find((f) => f.subject === 'image_geometry');
  assert.deepEqual(images?.occurrences.map((o) => [o.route, o.width, o.evidence.failures]), [['/menu/', 390, [imageFailure(18)]]]);
  assert.deepEqual(result.visual.map((cell) => [cell.verified, cell.scores[0].failures.includes(otherFailure)]), [[true, true], [true, true]]);
});
