import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import http from 'node:http';
import os from 'node:os';
import path from 'node:path';
import { checkImport } from '../checks.mjs';

// Stand in for the comparison client, which scores the exported (scripted)
// presentation. The loop still has to measure the original upload itself.
const ENGINE = `
export async function checkFidelity({ routes, widths, stage }) {
  return { scores: routes.flatMap(route => widths.map(viewport => {
    const [textChars, sourceChars] = route === '/tarts.html' ? [8, 18] : [7, 8];
    const failures = stage === 'capture' ? [] : ['text ' + textChars + ' chars !== source ' + sourceChars, 'page height 100px !== source 150px'];
    return { route, viewport, stage, profile: 'desktop', state: 'baseline', pass: !failures.length, failures,
      source: { textChars: sourceChars }, liberated: { textChars } };
  })) };
}
`;

test('visual parity uses inert upload text without clearing genuine text loss or layout findings', { timeout: 30_000 }, async (t) => {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'inert-upload-text-'));
  t.after(() => fs.rmSync(dir, { recursive: true, force: true }));
  const write = (file, contents) => {
    const target = path.join(dir, file);
    fs.mkdirSync(path.dirname(target), { recursive: true });
    fs.writeFileSync(target, typeof contents === 'string' ? contents : JSON.stringify(contents));
    return target;
  };
  const host = 'site-0123456789ab.upload.invalid', url = `https://${host}/`;
  const capture = `source/${host}`;
  const upload = '<!doctype html><link rel="stylesheet" href="/menu.css"><p>Rye bread</p><p id="offers">Fresh batch</p><script>document.querySelector("#offers").style.display = "block";</script>';
  const exported = '<!doctype html><p>Rye bread</p><p>Fresh batch</p>';
  const routes = ['/', '/tarts.html'];
  const files = ['index.html', 'tarts.html'];
  write(`${capture}/.loop-upload/index.html`, '<!doctype html><p>Rye bread</p>');
  write(`${capture}/website/index.html`, '<!doctype html><p>Rye bread</p>');
  write(`${capture}/.loop-upload/tarts.html`, upload);
  write(`${capture}/website/tarts.html`, exported);
  write(`${capture}/.loop-upload/menu.css`, '#offers { display: none }');
  write(`${capture}/.loop-upload-input`, 'a'.repeat(64) + '\n');
  write(`${capture}/capture-receipt.json`, { producer: { name: 'data-liberation', version: '0.67.0' }, routes: files.map((file, i) => ({ path: `website/${file}`, url: new URL(routes[i], url).href })) });
  write(`${capture}/fidelity-reference.json`, { entries: routes.map(route => ({ route, viewport: 390, viewportHeight: 900, profile: 'desktop', state: 'baseline' })) });
  write('client/capture-engine.bundle.mjs', ENGINE);
  const clientEntry = write('client/cli.mjs', '');
  fs.symlinkSync(new URL('../../../node_modules', import.meta.url), path.join(dir, 'client/node_modules'));
  const server = http.createServer((req, res) => {
    res.setHeader('content-type', 'text/html');
    res.end(req.url === '/' ? '<p>Ry bread</p>' : '<p>Rye bread</p>');
  });
  await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
  t.after(() => server.close());
  const { result } = await checkImport({ url, 'wp-url': `http://127.0.0.1:${server.address().port}`, site: path.join(dir, 'site'),
    source: path.join(dir, 'source'), out: path.join(dir, 'checks'), 'wp-cli': 'false',
    'check-scope': [{ check: 'visual_parity', cells: routes.map(route => ({ route, width: 390 })) }],
  }, { serve: false, clientEntry });

  const findings = result.findings.filter(f => f.check === 'visual_parity');
  assert.deepEqual(findings.find(f => f.subject === 'text_content')?.occurrences.map(o => [o.source_route, o.evidence.failures]), [['/', ['text 7 chars !== source 8']]]);
  assert.deepEqual(findings.find(f => f.subject === 'first_divergence:page_height')?.occurrences.map(o => o.source_route).sort(), routes);
  assert.equal(result.visual.find(c => c.route === '/tarts.html').scores[0].inert_upload_text_chars, 8);
  assert.ok(result.coverage.some(c => c.check === 'visual_parity' && c.status === 'measured'));
});
