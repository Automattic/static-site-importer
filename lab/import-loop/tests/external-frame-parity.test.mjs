import test from 'node:test';
import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { createHash } from 'node:crypto';
import { once } from 'node:events';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { checkImport } from '../checks.mjs';

const frame = 'https://widget.example-bakery.test/designer';
const page = (src = frame, top = 0) => `<!doctype html><title>Design a cake</title><iframe src="${src}" style="display:block;border:0;width:300px;height:240px;margin-top:${top}px"></iframe>`;
const ENGINE = `
import fs from 'node:fs';
import { createServer } from 'node:http';
export async function serveCapture(directory) {
  const server = createServer((req, res) => {
    res.setHeader('Content-Type', 'text/html');
    res.end(fs.readFileSync(directory + '/website' + req.url + 'index.html'));
  });
  await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
  return { url: 'http://127.0.0.1:' + server.address().port, close: () => new Promise(resolve => server.close(resolve)) };
}
export async function checkFidelity({ routes }) {
  const observation = { embeddedFrames: ['widget.example-bakery.test'], docHeight: 900 };
  return { pending: [], scores: routes.map(route => ({ route, viewport: 390, profile: 'desktop', state: 'baseline',
    pass: false, source: observation, liberated: observation, failures: ['pixel region 48,48 96x96 (4 tiles) in iframe',
      ...(route === '/other-paint/' ? ['pixel region 0,480 96x96 (4 tiles) in main'] : []),
      ...(route === '/edge/' ? ['pixel region 0,144 48x48 (1 tile) in iframe'] : [])] })) };
}
`;

test('visual parity excludes foreign iframe paint only when the embed is preserved', { timeout: 120_000 }, async (t) => {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'frame-parity-'));
  t.after(() => fs.rmSync(dir, { recursive: true, force: true }));
  const write = (name, value) => {
    const file = path.join(dir, name);
    fs.mkdirSync(path.dirname(file), { recursive: true });
    fs.writeFileSync(file, typeof value === 'string' ? value : JSON.stringify(value));
    return file;
  };
  const pages = { '/matched/': page(), '/moved/': page(frame, 24), '/changed/': page(`${frame}?recipe=other`), '/other-paint/': page(), '/edge/': page() };
  const sourceUrl = 'https://example-bakery.test';
  const capture = 'source/example-bakery.test';
  const routes = Object.keys(pages);
  const documents = routes.map(route => {
    const file = `website${route}index.html`;
    write(`${capture}/${file}`, page());
    return { path: file, url: sourceUrl + route };
  });
  write(`${capture}/capture-receipt.json`, { producer: { name: 'data-liberation', version: '0.60.5' }, routes: documents });
  const document = { path: 'reference/source.html', sha256: createHash('sha256').update(page()).digest('hex') };
  write(`${capture}/${document.path}`, page());
  write(`${capture}/fidelity-reference.json`, { entries: routes.map(route => ({ route, viewport: 390, document,
    viewportHeight: 900, profile: 'desktop', state: 'baseline', browserProfile: { isMobile: false, hasTouch: false }, fullPageReduction: 1,
  })) });
  const server = spawn(process.execPath, ['-e', `
    const pages = ${JSON.stringify(pages)};
    const server = require('node:http').createServer((req, res) => {
      res.writeHead(pages[req.url] ? 200 : 404, {'content-type': 'text/html'});
      res.end(pages[req.url] ?? 'Not found');
    }).listen(0, '127.0.0.1', () => console.log(server.address().port));
  `], { stdio: ['ignore', 'pipe', 'inherit'] });
  t.after(() => server.kill());
  const [port] = await once(server.stdout, 'data');
  const clientEntry = write('client/cli.mjs', '');
  write('client/capture-engine.bundle.mjs', ENGINE);
  fs.symlinkSync(fileURLToPath(new URL('../../../node_modules', import.meta.url)), path.join(dir, 'client/node_modules'));
  write('site/wp-content/static-site-importer/run/import-report.json', {});
  const { result } = await checkImport({
    url: sourceUrl, 'wp-url': `http://127.0.0.1:${String(port).trim()}`, site: path.join(dir, 'site'),
    source: path.join(dir, 'source'), out: path.join(dir, 'checks'), 'wp-cli': 'false',
    'check-scope': [{ cells: routes.map(route => ({ route, width: 390 })) }],
  }, { serve: false, clientEntry });
  const findings = Object.fromEntries(result.findings.filter(f => f.check === 'visual_parity').map(f => [f.subject, f.occurrences.map(o => o.source_route).sort()]));
  assert.deepEqual(findings, { 'first_divergence:iframe': ['/changed/', '/edge/', '/moved/'], 'first_divergence:main': ['/other-paint/'] });
  assert.equal(result.visual.find(c => c.route === '/edge/').scores[0].failures.length, 1);
  assert.equal(result.visual.find(c => c.route === '/matched/').scores[0].pass, true);
  assert.deepEqual(result.coverage.find(c => c.check === 'visual_parity'), { check: 'visual_parity', status: 'measured' });
});
