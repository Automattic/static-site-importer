import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import http from 'node:http';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { importTime, importTimeFindings, measurePage, pageWeight, pageWeightFindings, resourceProducer } from '../performance.mjs';
import { QUALITY } from '../quality.mjs';

const fixture = path.join(path.dirname(fileURLToPath(import.meta.url)), 'fixtures', 'performance');
const site = path.join(fixture, 'site');

// Serves the imported site's files as WordPress would: a route is its index.html.
async function serve(t) {
  const server = http.createServer((request, response) => {
    let file = path.join(site, decodeURIComponent(new URL(request.url, 'http://x').pathname));
    if (fs.existsSync(file) && fs.statSync(file).isDirectory()) file = path.join(file, 'index.html');
    if (!file.startsWith(site + path.sep) || !fs.existsSync(file)) { response.writeHead(404).end('Not found'); return; }
    response.writeHead(200).end(fs.readFileSync(file));
  });
  await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
  t.after(() => server.close());
  return `http://127.0.0.1:${server.address().port}`;
}

test('page_weight fires on a route heavier than its captured source page by more than the ratio, and stays silent within it', async (t) => {
  const wpUrl = await serve(t);
  const { findings, routes } = await pageWeightFindings({ wpUrl, captureRoot: path.join(fixture, 'capture'), site, routes: ['/', '/about/', '/gone/'] });

  // Home: the generated theme's CSS and font, core CSS and the upload weigh
  // 1.18 times the source page; the inert script is no request.
  assert.deepEqual(routes['/'], { bytes: 9111, requests: 5 });
  assert.ok(!findings.some((f) => f.route === '/'), 'home is within the ratio');

  // About: a full-size upload instead of the captured image.
  const about = findings.find((f) => f.route === '/about/');
  assert.equal(about.check, 'page_weight');
  assert.equal(about.stage, 'performance');
  assert.deepEqual(about.evidence.measure, { value: 5.95, limit: QUALITY.page_weight_ratio });
  assert.deepEqual(about.evidence.imported.by_type.image, { bytes: 40000, requests: 1 });
  assert.deepEqual(about.evidence.source.by_type, { document: { bytes: 310, requests: 1 }, css: { bytes: 1936, requests: 1 }, js: { bytes: 1000, requests: 1 }, image: { bytes: 3000, requests: 1 }, font: { bytes: 1500, requests: 1 } });
  assert.deepEqual(about.evidence.largest[0], { type: 'image', path: '/wp-content/uploads/team-full.jpg', bytes: 40000 });
  // The owner is measured from who made the bytes: the importer's Media
  // Library upload outweighs the engine's theme stylesheet and font.
  assert.deepEqual(about.evidence.by_producer, { unknown: 2618, 'blocks-engine': 3500, 'static-site-importer': 40000 });
  assert.equal(about.evidence.plugin_runtime_bytes, 0);
  assert.equal(about.owner_repo, 'static-site-importer');

  // A route the import does not serve is unmeasured, never passed.
  const gone = findings.find((f) => f.route === '/gone/');
  assert.equal(gone.measured, false);
  assert.deepEqual(gone.evidence, { route: '/gone/', imported: 'not served', source: 'not captured' });
});

test('page_weight reports plugin runtime bytes without charging them to the budget', async (t) => {
  const origin = 'https://import.invalid';
  const css = '/wp-content/themes/imported/style.css';
  const core = '/wp-includes/css/core.css';
  const pluginCss = '/wp-content/plugins/forms/form.css';
  const pluginJs = '/wp-content/plugins/forms/form.js?ver=1';
  const otherPluginJs = '/wp-content/plugins/other/view.js';
  const html = `<link rel="stylesheet" href="${css}"><link rel="stylesheet" href="${core}"><link rel="stylesheet" href="${pluginCss}"><script src="${pluginJs}"></script><script src="${otherPluginJs}"></script>`;
  const source = await measurePage('https://capture.invalid/', async () => Buffer.alloc(1000));

  for (const [name, themeBytes, value, heavy] of [
    ['heavy only with plugins', 500, 1.5, false],
    ['heavy even without plugins', 1700, 2.7, true],
  ]) {
    await t.test(name, async () => {
      const bodies = new Map([
        ['/', Buffer.from(html.padEnd(500))], [css, Buffer.alloc(themeBytes)], [core, Buffer.alloc(500)],
        [pluginCss, Buffer.alloc(1000)], [pluginJs, Buffer.alloc(2500)], [otherPluginJs, Buffer.alloc(100)],
      ]);
      const imported = await measurePage(origin + '/', async (url) => {
        const { pathname, search } = new URL(url);
        return bodies.get(pathname + search) ?? null;
      });
      const result = pageWeight(imported, source, resourceProducer(site));
      assert.equal(result.heavy, heavy);
      assert.deepEqual(result.measure, { value, limit: QUALITY.page_weight_ratio });
      assert.deepEqual(result.by_producer, { unknown: 1000, 'blocks-engine': themeBytes, 'plugin:forms': 3500, 'plugin:other': 100 });
      assert.equal(result.plugin_runtime_bytes, 3600);
      assert.equal(result.imported.bytes, 4600 + themeBytes);
      assert.equal(result.imported.requests, 6);
      assert.deepEqual(result.largest[0], { type: 'js', path: '/wp-content/plugins/forms/form.js', bytes: 2500 });
      assert.equal(result.measured_owner, 'blocks-engine');
    });
  }
});

test('import_time derives wall time per page from a real import receipt', () => {
  // bizcasual's corpus import: four pages, phase wall times summing to 1939 ms.
  const { findings, time } = importTimeFindings(site);
  assert.equal(time.pages, 4);
  assert.equal(time.wall_ms, 1939);
  assert.equal(time.ms_per_page, 485);
  assert.deepEqual(time.phase_ms, { freeze: 43, prepare_shared: 419, prepare_pages: 25, compile_pages: 616, compose: 539, materialize: 298 });
  assert.equal(time.peak_memory_bytes, undefined, 'this receipt records no peak memory');
  const receipt = JSON.stringify({ schema: 'static-site-importer/import-cli-receipt/v1', response: { artifact_run: { progress: { page_count: 4 }, phase_timings: { compile_pages_seconds: 1 }, peak_memory_bytes: { compile_pages: 8388608, max: 8388608 } } } });
  assert.equal(importTime(receipt).peak_memory_bytes, 8388608, 'the lab uses the overall peak from the phase map');
  assert.deepEqual(findings, [], 'within the limit');

  // Over the limit, the finding is owned by the layer whose phases took longest.
  const limit = QUALITY.import_ms_per_page;
  QUALITY.import_ms_per_page = 400;
  let over;
  try { [over] = importTimeFindings(site).findings; } finally { QUALITY.import_ms_per_page = limit; }
  assert.equal(over.check, 'import_time');
  assert.equal(over.owner_repo, 'blocks-engine');
  assert.deepEqual(over.evidence.measure, { value: 485, limit: 400 });

  // A site without an import receipt is unmeasured.
  const [missing] = importTimeFindings(path.join(fixture, 'capture')).findings;
  assert.equal(missing.measured, false);
});

test('import_time reads a by-hand Studio import from the final response the import keeps in the site', () => {
  // ellenbauer's `studio site create --from` import: no reimport.sh receipt, only
  // the artifact run's retained final-response.json, three pages.
  const studio = path.join(fixture, 'studio-site');
  assert.equal(fs.existsSync(path.join(studio, '.studio-import', 'receipt.log')), false);
  const { findings, time } = importTimeFindings(studio);
  assert.equal(time.pages, 3);
  assert.equal(time.wall_ms, 123542);
  assert.equal(time.ms_per_page, 41181);
  assert.deepEqual(time.phase_ms, { freeze: 1940, prepare_shared: 41710, prepare_pages: 7453, compile_pages: 45069, compose: 20409, materialize: 6962 });
  assert.equal(findings.length, 1);
  assert.equal(findings[0].measured, undefined, 'measured, not a tools gap');
  assert.equal(findings[0].owner_repo, 'blocks-engine');
  assert.deepEqual(findings[0].evidence.measure, { value: 41181, limit: QUALITY.import_ms_per_page });
});
