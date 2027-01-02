import test from 'node:test';
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import http from 'node:http';
import os from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { aloneRecord, importTimeFindings, measurePage, pageWeight, pageWeightFindings, resourceProducer } from '../performance.mjs';
import { compareImports } from '../progress.mjs';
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
  assert.deepEqual(gone.evidence, { route: '/gone/', imported: 'not served', imported_error: 'HTTP 404', source: 'not captured' });
});

test('page_weight counts a CSS background image the same as the <img> it becomes', async () => {
  const png = Buffer.alloc(30000);
  const page = (pathname, bodies) => measurePage(`https://site.invalid${pathname}`, async (url) => bodies.get(new URL(url).pathname) ?? null);
  // The source paints its hero with a linked stylesheet's background; the
  // font's fallback url() and an @import are not images.
  const source = await page('/', new Map([
    ['/', Buffer.from('<link rel="stylesheet" href="/hero.css"><section class="hero"><h1>Hello</h1></section><p style="background-image:url(&quot;/media/dot.png&quot;)">x</p>')],
    ['/hero.css', Buffer.from("@import url('/base.css');/* url(/media/commented.png) */@font-face{font-family:B;src:url(/media/b.woff2) format('woff2'),url(/media/b.woff) format('woff')}.hero{background:#00f url('/media/hero.png') center/cover}")],
    ['/base.css', Buffer.alloc(100)], ['/media/b.woff2', Buffer.alloc(500)], ['/media/hero.png', png], ['/media/dot.png', Buffer.alloc(10)],
  ]));
  assert.deepEqual(source.by_type.image, { bytes: 30010, requests: 2 });
  assert.deepEqual(source.by_type.font, { bytes: 500, requests: 1 });
  assert.deepEqual(source.missing, []);

  // The import paints the same image as a cover block's <img>.
  const imported = await page('/', new Map([
    ['/', Buffer.from('<link rel="stylesheet" href="/hero.css"><div class="wp-block-cover"><img class="wp-block-cover__image-background" src="/uploads/hero.png"><h1>Hello</h1></div><p style="background-image:url(\'/uploads/dot.png\')">x</p>')],
    ['/hero.css', Buffer.from("@import url('/base.css');@font-face{font-family:B;src:url(/media/b.woff2) format('woff2')}")],
    ['/base.css', Buffer.alloc(100)], ['/media/b.woff2', Buffer.alloc(500)], ['/uploads/hero.png', png], ['/uploads/dot.png', Buffer.alloc(10)],
  ]));
  assert.deepEqual(imported.by_type.image, { bytes: 30010, requests: 2 });
  assert.equal(pageWeight(imported, source).heavy, false);
});

test('page_weight retries a served page the server dropped once, and says why a page stayed unserved', async (t) => {
  const hits = new Map();
  const server = http.createServer((request, response) => {
    const n = (hits.get(request.url) || 0) + 1;
    hits.set(request.url, n);
    if (request.url === '/' && n === 1) { response.writeHead(503).end(); return; }
    if (request.url === '/broken/') { response.writeHead(500).end(); return; }
    response.writeHead(200).end('<p>page</p>');
  });
  await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
  t.after(() => server.close());
  const wpUrl = `http://127.0.0.1:${server.address().port}`;
  const { findings, routes } = await pageWeightFindings({ wpUrl, captureRoot: path.join(fixture, 'capture'), site, routes: ['/', '/broken/'] });

  assert.ok(routes['/'], 'the home page is measured after one retry');
  assert.ok(!findings.some((f) => f.route === '/' && f.measured === false));
  const broken = findings.find((f) => f.route === '/broken/');
  assert.equal(broken.measured, false);
  assert.equal(broken.evidence.imported_error, 'HTTP 500');
  assert.equal(hits.get('/broken/'), 2);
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

// Imported-site fixtures in the shapes a real import writes: the receipt
// reimport.sh keeps, and the artifact run's final response with its sibling
// run.json (step timings live only there).
const GiB = 1024 ** 3;
const limit = QUALITY.page_compile_ms;
const pageMsAt = (ratio) => Math.round(limit * ratio);
const step = (name, seconds, calls = 1) => ({ step: name, ms: seconds * 1000, calls });
function importedSite(t, { pages, phases, pageMs, pageCpu, composeCpu, peak, compose = [], compile = [], materialize, receipt = true, sharedPlan = false }) {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'import-budget-'));
  t.after(() => fs.rmSync(dir, { recursive: true, force: true }));
  const ids = Array.from({ length: pages }, (_, i) => (i ? `website/p${i}/index.html` : 'website/index.html'));
  const artifact_run = { state: 'completed', progress: { phase: 'completed', page_count: pages }, phase_timings: Object.fromEntries(Object.entries(phases).map(([k, s]) => [`${k}_seconds`, s])) };
  const observations = {};
  if (pageMs) observations.page_compile_ms = Object.fromEntries(ids.map((id, i) => [id, pageMs(i)]));
  if (pageCpu) observations.page_compile_cpu_ms = Object.fromEntries(ids.map((id, i) => [id, pageCpu(i)]));
  if (composeCpu != null) observations.compose_cpu_ms = composeCpu;
  if (peak) observations.peak_memory_bytes = peak;
  const run = path.join(dir, 'wp-content/static-site-importer/direct-artifact-imports/.ssi-artifact-run-direct-abc');
  fs.mkdirSync(run, { recursive: true });
  if (sharedPlan) fs.writeFileSync(path.join(run, 'shared-plan.json'), '{}');
  if (receipt) {
    fs.mkdirSync(path.join(dir, '.studio-import'));
    fs.writeFileSync(path.join(dir, '.studio-import/receipt.log'), 'Importing...\n' + JSON.stringify({ schema: 'static-site-importer/import-cli-receipt/v1', status: 'completed', response: { success: true, artifact_run: { ...artifact_run, ...observations } } }) + '\n');
  }
  fs.writeFileSync(path.join(run, 'run.json'), JSON.stringify({ schema: 'static-site-importer/direct-artifact-run/v1', payload: { state: 'completed', page_ids: ids, timings: artifact_run.phase_timings, step_timings: { compose, compile, materialize }, ...observations } }));
  fs.writeFileSync(path.join(run, 'final-response.json'), JSON.stringify({ kind: 'final', payload: { response: { success: true, artifact_run } } }));
  return dir;
}
const fastPhases = { freeze: 1, prepare_shared: 5, prepare_pages: 2, compile_pages: 90, compose: 70, materialize: 20 };
const fastCompose = [step('compose.receipt_validation', 3), step('compose.site_plan', 40), step('compose.site_plan.stylesheets', 20)];
const fastCompile = [step('transform.source_parse', 30, 10), step('transform.conversion', 60, 10)];

test('import budgets report what the hosted importer would fail on', async (t) => {
  const cases = [
    {
      name: 'a 130-page import that passes a per-page average breaks every hosted limit',
      site: () => importedSite(t, {
        pages: 130,
        phases: { freeze: 7, prepare_shared: 63, prepare_pages: 21, compile_pages: 781, compose: 2600, materialize: 207 },
        pageMs: (i) => (i === 7 ? limit * 9.5 : i === 9 ? limit * 1.2 : limit * 0.4),
        pageCpu: (i) => (i === 7 ? limit * 9 : i === 9 ? pageMsAt(1.1) : pageMsAt(0.3)),
        composeCpu: 35_000,
        peak: { freeze: 0.2 * GiB, compile_pages: 1.4 * GiB, compose: 6 * GiB, materialize: 2 * GiB, max: 6 * GiB },
        compose: [step('compose.receipt_validation', 3), step('compose.site_plan', 1700), step('compose.site_plan.pages', 1200), step('compose.site_plan.stylesheets', 420, 3), step('compose.artifact_assembly', 138, 2)],
        compile: [step('transform.source_preparation', 114, 260), step('transform.conversion', 500, 130)],
      }),
      findings: [
        { check: 'import_wall', owner_repo: 'blocks-engine', subject: 'import_wall', measure: { value: 3_679_000, limit: QUALITY.import_wall_ms } },
        { check: 'page_compile', owner_repo: 'blocks-engine', subject: 'page_compile', route: '/p7/', measure: { value: limit * 9, limit } },
        { check: 'peak_memory', owner_repo: 'blocks-engine', subject: 'peak_memory', measure: { value: 6 * GiB, limit: QUALITY.peak_memory_bytes } },
        // compose.site_plan's time is almost all in its two over-budget steps.
        { check: 'compose_step', owner_repo: 'blocks-engine', subject: 'compose_step:compose.site_plan.pages', measure: { value: 1_200_000, limit: QUALITY.compose_step_ms } },
        { check: 'compose_step', owner_repo: 'blocks-engine', subject: 'compose_step:compose.site_plan.stylesheets', measure: { value: 420_000, limit: QUALITY.compose_step_ms } },
      ],
      time: (time) => assert.equal(time.cpu_ms_per_page, (35_000 + limit * 9 + pageMsAt(1.1) + 128 * pageMsAt(0.3)) / 130),
      evidence: (by) => {
        assert.deepEqual(by.import_wall.slowest_steps.compose.map((s) => s.step), ['compose.site_plan', 'compose.site_plan.pages', 'compose.site_plan.stylesheets', 'compose.artifact_assembly', 'compose.receipt_validation']);
        assert.deepEqual(by.import_wall.slowest_steps.compile[0], { step: 'transform.conversion', ms: 500_000, calls: 130 });
        assert.equal(by.import_wall.phase_ms.compose, 2_600_000);
        assert.equal(by.page_compile.page, 'website/p7/index.html');
        assert.equal(by.page_compile.pages_over, 2);
        assert.deepEqual([by.page_compile.clock, by.page_compile.ms, by.page_compile.cpu_ms], ['cpu', limit * 9.5, limit * 9]);
        assert.equal(by.peak_memory.phase, 'compose');
        assert.deepEqual(by['compose_step:compose.site_plan.stylesheets'], { step: 'compose.site_plan.stylesheets', ms: 420_000, calls: 3, measure: { value: 420_000, limit: QUALITY.compose_step_ms } });
      },
    },
    {
      name: 'a parent step with most of its time outside over-budget steps is the finding',
      site: () => importedSite(t, { pages: 10, phases: fastPhases, pageMs: () => limit * 0.9, peak: { materialize: 1.5 * GiB, max: 1.5 * GiB }, compose: [step('compose.site_plan', 1000), step('compose.site_plan.pages', 350), step('compose.site_plan.routes', 200)] }),
      findings: [
        { check: 'peak_memory', owner_repo: 'static-site-importer', subject: 'peak_memory', measure: { value: 1.5 * GiB, limit: QUALITY.peak_memory_bytes } },
        { check: 'compose_step', owner_repo: 'blocks-engine', subject: 'compose_step:compose.site_plan', measure: { value: 1_000_000, limit: QUALITY.compose_step_ms } },
        { check: 'compose_step', owner_repo: 'blocks-engine', subject: 'compose_step:compose.site_plan.pages', measure: { value: 350_000, limit: QUALITY.compose_step_ms } },
      ],
      evidence: (by) => assert.equal(by.peak_memory.phase, 'materialize'),
    },
    {
      name: 'an over-budget materialize step is the importer\'s finding',
      site: () => importedSite(t, { pages: 87, phases: { ...fastPhases, materialize: 3325 }, pageMs: () => limit * 0.9, peak: { max: 0.5 * GiB }, compose: fastCompose, compile: fastCompile, materialize: [step('materialize.theme_files', 12, 40), step('materialize.pages', 2900, 87), step('materialize.media_uploads', 300, 210)] }),
      findings: [
        { check: 'import_wall', owner_repo: 'static-site-importer', subject: 'import_wall', measure: { value: 3_493_000, limit: QUALITY.import_wall_ms } },
        { check: 'materialize_step', owner_repo: 'static-site-importer', subject: 'materialize_step:materialize.pages', measure: { value: 2_900_000, limit: QUALITY.compose_step_ms } },
      ],
      evidence: (by) => {
        assert.deepEqual(by.import_wall.slowest_steps.materialize.map((s) => s.step), ['materialize.pages', 'materialize.media_uploads', 'materialize.theme_files']);
        assert.deepEqual(by.materialize_step, { step: 'materialize.pages', ms: 2_900_000, calls: 87, measure: { value: 2_900_000, limit: QUALITY.compose_step_ms } });
      },
    },
    {
      name: 'a fast import is clean, read from a by-hand import with no receipt',
      site: () => importedSite(t, { pages: 10, phases: fastPhases, pageMs: () => limit * 0.9, pageCpu: () => limit * 0.5, composeCpu: 30_000, peak: { compile_pages: 0.3 * GiB, compose: 0.5 * GiB, max: 0.5 * GiB }, compose: fastCompose, compile: fastCompile, receipt: false }),
      findings: [],
      time: (time) => {
        assert.deepEqual(time.page_compile.heaviest, { page: 'website/index.html', ms: limit * 0.9, cpu_ms: limit * 0.5, value: limit * 0.5, route: '/' });
        assert.equal(time.cpu_ms_per_page, 3000 + limit * 0.5);
      },
    },
    {
      name: 'a loaded host slows every page without failing page_compile',
      site: () => importedSite(t, { pages: 10, phases: fastPhases, pageMs: (i) => (i === 3 ? limit * 2.5 : limit * 1.7), pageCpu: (i) => (i === 5 ? limit * 0.8 : limit * 0.6), composeCpu: 30_000, peak: { max: 0.5 * GiB } }),
      findings: [],
      time: (time) => assert.deepEqual(time.page_compile, { pages: 10, clock: 'cpu', heaviest: { page: 'website/p5/index.html', ms: limit * 1.7, cpu_ms: limit * 0.8, value: limit * 0.8, route: '/p5/' } }),
    },
    ...[
      ['passes when each page is under the limit alone', { p5: limit * 0.7, p3: limit * 0.65 }],
      ['fails on the page that is over the limit alone too', { p5: limit * 0.7, p3: limit * 1.05 }, { route: '/p3/', value: limit * 1.05 }],
      ['reports the slowest alone when both were timed and are over', { p5: limit * 1.05, p3: limit * 1.075 }, { route: '/p3/', value: limit * 1.075 }],
      ['keeps its recorded time when it was not timed alone', null, { route: '/p5/', value: limit * 1.2 }],
    ].map(([name, alone, over]) => ({
      name: `a page over the limit during the import ${name}`,
      site: () => {
        const site = importedSite(t, { pages: 10, phases: fastPhases, pageMs: () => limit * 1.3, pageCpu: (i) => (i === 5 ? limit * 1.2 : i === 3 ? limit * 1.1 : limit * 0.6), composeCpu: 30_000, peak: { max: 0.5 * GiB } });
        if (alone) fs.writeFileSync(aloneRecord(site), JSON.stringify(Object.fromEntries(Object.entries(alone).map(([page, ms]) => [`website/${page}/index.html`, ms]))));
        return site;
      },
      findings: over ? [{ check: 'page_compile', owner_repo: 'blocks-engine', subject: 'page_compile', route: over.route, measure: { value: over.value, limit } }] : [],
    })),
    ...[
      ['no CPU times', undefined],
      ['a CPU time missing for one page', (i) => (i === 4 ? null : limit * 0.6)],
      ['a CPU clock that is always zero', () => 0],
    ].map(([name, pageCpu]) => ({
      name: `page_compile compares wall time for a run with ${name}`,
      site: () => importedSite(t, { pages: 10, phases: fastPhases, pageMs: (i) => (i === 3 ? limit * 2.5 : limit * 0.9), pageCpu, peak: { max: 0.5 * GiB } }),
      findings: [{ check: 'page_compile', owner_repo: 'blocks-engine', subject: 'page_compile', route: '/p3/', measure: { value: limit * 2.5, limit } }],
      evidence: (by) => assert.deepEqual([by.page_compile.clock, by.page_compile.ms, by.page_compile.pages_over], ['wall', limit * 2.5, 1]),
    })),
    {
      name: 'a run from an importer before #3824 skips the page and memory budgets',
      site: () => importedSite(t, { pages: 10, phases: fastPhases, compose: fastCompose, compile: fastCompile }),
      findings: [],
      time: (time) => assert.deepEqual(time.skipped.map((s) => s.split(':')[0]), ['page_compile', 'peak_memory']),
    },
    {
      // bizcasual's corpus import: four pages, phase wall times summing to 1939 ms.
      name: 'a real reimport.sh receipt without observations',
      site: () => site,
      findings: [],
      time: (time) => {
        assert.deepEqual({ pages: time.pages, wall_ms: time.wall_ms, ms_per_page: time.ms_per_page }, { pages: 4, wall_ms: 1939, ms_per_page: 485 });
        assert.deepEqual(time.phase_ms, { freeze: 43, prepare_shared: 419, prepare_pages: 25, compile_pages: 616, compose: 539, materialize: 298 });
        assert.equal(time.skipped.length, 2);
        assert.equal(time.cpu_ms_per_page, undefined);
      },
    },
    {
      // A by-hand `studio site create --from` import: only the retained final response.
      name: 'a real by-hand Studio final response',
      site: () => path.join(fixture, 'studio-site'),
      findings: [],
      time: (time) => assert.deepEqual({ pages: time.pages, wall_ms: time.wall_ms }, { pages: 3, wall_ms: 123542 }),
    },
  ];
  for (const c of cases) {
    await t.test(c.name, () => {
      const { findings, time } = importTimeFindings(c.site());
      assert.deepEqual(findings.map(({ check, owner_repo, subject, route, evidence }) => ({ check, owner_repo, subject, ...(route ? { route } : {}), measure: evidence.measure })), c.findings);
      assert.ok(findings.every((f) => f.stage === 'performance' && f.measured === undefined));
      c.evidence?.(Object.fromEntries(findings.map((f) => [f.check === 'compose_step' ? f.subject : f.check, f.evidence])));
      c.time?.(time);
    });
  }

  // A site with no import record at all is a tools gap.
  const [missing] = importTimeFindings(path.join(fixture, 'capture')).findings;
  assert.deepEqual([missing.check, missing.measured], ['import_wall', false]);
});

// page-compile-alone.mjs on an imported site, with a stand-in for Studio's PHP
// (what it runs and how long that takes) and for perf (what it counts). `stretch`
// is what the host's load does to CPU time, and `load` what the host says of it.
function timeAlone(t, { work, cpuRatios = [0.6, 1.2, 0.6, 1.3, 0.6, 1.4], stretch = [1], load = 0, canCount = true, platform = 'linux-x86_64', build = 1 }) {
  const site = importedSite(t, { pages: cpuRatios.length, phases: fastPhases, pageMs: (i) => limit * (20 - i) / 10, pageCpu: (i) => limit * cpuRatios[i], peak: { max: 0.5 * GiB }, sharedPlan: true });
  const at = (name) => path.join(site, name);
  fs.writeFileSync(at('wp-calls.log'), '');
  fs.writeFileSync(at('stub-studio'), `#!/usr/bin/env node
const fs = require('node:fs');
const args = process.argv.slice(2);
if (args[2] === 'eval') {
  const dir = args[3].match(/file_put_contents\\( '([^']+)\\/version'/)[1];
  fs.writeFileSync(dir + '/cmdline', process.argv.join('\\0') + '\\0');
  fs.writeFileSync(dir + '/environ', 'STUB=1\\0');
  fs.writeFileSync(dir + '/version', 'stub PHP');
  fs.writeFileSync(dir + '/platform', '${platform}');
  process.exit();
}
const boot = 3e9, [script, ...rest] = args.slice(3);
let instructions = boot, out;
if (script.endsWith('reference-work.php')) {
  const { reference, platforms } = ${JSON.stringify(rates)};
  if (rest[0] !== '0') instructions += platforms['${platform}'].reference_instructions * ${build};
  out = { cpu_ms: 1, sha256: reference.result_sha256 };
} else if (rest[2] === 'prepare') {
  instructions += 1e9;
  out = { cpu_ms: 0 };
} else {
  const stretch = ${JSON.stringify(stretch)}, calls = fs.readFileSync('${at('wp-calls.log')}', 'utf8').split('\\n').length - 1;
  fs.appendFileSync('${at('wp-calls.log')}', rest[1] + '\\n');
  const { instructions: ran, ms } = ${JSON.stringify(Object.fromEntries(Object.entries(work).map(([page, w]) => [`website/${page}/index.html`, w])))}[rest[1]];
  instructions += 1e9 + ran * ${build};
  out = { cpu_ms: ms * stretch[Math.min(calls, stretch.length - 1)] };
}
fs.writeFileSync('${at('ran')}', String(instructions));
console.log(JSON.stringify(out));
`, { mode: 0o755 });
  fs.writeFileSync(at('perf'), `#!/usr/bin/env bash
${canCount ? `if [ "$3" != -o ]; then echo '1,,instructions:u' >&2; exit; fi
out=$4
while [ "$1" != -- ]; do shift; done
shift
"$@" || exit $?
echo "$(< '${at('ran')}'),,instructions:u" > "$out"` : 'exit 127'}
`, { mode: 0o755 });
  // A host that can count nothing: neither perf nor macOS's time -l.
  fs.writeFileSync(at('uname'), '#!/bin/sh\necho Linux\n', { mode: 0o755 });
  fs.writeFileSync(at('load.cjs'), `require('node:os').loadavg = () => [${load}, 0, 0];\n`);
  execFileSync(process.execPath, ['--require', at('load.cjs'), fileURLToPath(new URL('../page-compile-alone.mjs', import.meta.url)), site], { env: { ...process.env, PATH: `${site}:${process.env.PATH}`, IMPORT_LOOP_STUDIO: at('stub-studio'), IMPORT_LOOP_STUDIO_HOME: at('home'), IMPORT_LOOP_QUIET_WAIT_MS: '0' } });
  return { calls: fs.readFileSync(at('wp-calls.log'), 'utf8').trim().split('\n').map((page) => page.split('/')[1]), finding: importTimeFindings(site).findings.find(({ check }) => check === 'page_compile') };
}
const rates = JSON.parse(fs.readFileSync(new URL('../reference-rate.json', import.meta.url), 'utf8'));
// The instructions a page taking `ms` on the quiet host runs on a platform.
const taking = (ms, platform = 'linux-x86_64') => ({ instructions: Math.round(rates.platforms[platform].instructions_per_second * ms / 1000), ms });
const overLimitMs = Math.round(limit * 1.25);

test('the slowest page takes the same time whatever the load, the machine or the PHP build', (t) => {
  const cases = [
    ['a quiet host', {}],
    ['a busy host', { stretch: [2.4], load: 999 }],
    ['a load that changes', { stretch: [2.4, 1.3], load: 999 }],
    ['a machine twice as fast', { stretch: [0.5] }],
    ['a PHP build that needs 2.8 times the instructions', { build: 2.8, stretch: [2] }],
    ['the other platform', { platform: 'darwin-arm64', stretch: [1.8], load: 999 }],
  ];
  for (const [name, { platform, ...host }] of cases) {
    const over = timeAlone(t, { work: { p5: taking(overLimitMs, platform) }, platform, ...host });
    assert.deepEqual(over.calls, ['p5', 'p5'], name);
    assert.equal(over.finding.measured, undefined, name);
    assert.equal(over.finding.route, '/p5/', name);
    assert.deepEqual(over.finding.evidence.measure, { value: overLimitMs, limit }, name);
    const within = timeAlone(t, { work: { p5: taking(limit * 0.99, platform), p3: taking(limit * 0.9, platform), p1: taking(limit * 0.8, platform) }, platform, ...host });
    assert.deepEqual([within.calls, within.finding], [['p5', 'p3', 'p1'], undefined], name);
  }
});

test('the evidence names the instructions, the rate and where it came from', (t) => {
  const { finding: { evidence } } = timeAlone(t, { work: { p5: taking(limit * 0.9), p3: taking(overLimitMs) }, stretch: [3, 2, 2.5], load: 999 });
  const known = rates.platforms['linux-x86_64'];
  assert.deepEqual(evidence, {
    page: 'website/p3/index.html', route: '/p3/', ms: limit * 1.7, cpu_ms: limit * 1.3, alone_cpu_ms: 2 * overLimitMs,
    time_ms: overLimitMs, instructions: taking(overLimitMs).instructions, readings: 2, clock: 'instructions', pages_over: 2, pages: 6,
    rate: {
      instructions_per_second: known.instructions_per_second, platform: 'linux-x86_64', php: 'stub PHP', reference_instructions: known.reference_instructions,
      from: { record: 'reference-rate.json', host: rates.quiet_host.cpu, measured: rates.quiet_host.measured, php: known.php, instructions_per_second: known.instructions_per_second, reference_instructions: known.reference_instructions },
    },
    measure: { value: overLimitMs, limit },
  });
});

test('a fast machine does not clear the slowest page by its import time', (t) => {
  const { calls, finding } = timeAlone(t, { cpuRatios: [0.6, 0.5, 0.95], work: { p2: taking(overLimitMs) }, stretch: [0.7] });
  assert.deepEqual([calls, finding.route, finding.evidence.measure.value], [['p2', 'p2'], '/p2/', overLimitMs]);
});

test('without a count, only a quiet host proves a page over the limit', (t) => {
  const uncounted = { canCount: false };
  const quiet = timeAlone(t, { ...uncounted, work: { p5: { ms: limit * 1.05 } }, stretch: [1.1, 1, 1.05] });
  assert.deepEqual([quiet.calls, quiet.finding.route, quiet.finding.evidence.measure.value, quiet.finding.evidence.host, quiet.finding.evidence.clock], [['p5', 'p5', 'p5'], '/p5/', Math.round(limit * 1.05), 'quiet', 'cpu']);
  const busy = timeAlone(t, { ...uncounted, work: { p5: { ms: limit * 1.5 } }, stretch: [2.5, 2.6, 2.7], load: 999 });
  assert.deepEqual([busy.calls, busy.finding.measured, busy.finding.severity, busy.finding.route], [['p5', 'p5', 'p5'], false, 'advisory', undefined]);
  assert.deepEqual([busy.finding.evidence.measure.value, busy.finding.evidence.host], [Math.round(limit * 3.75), 'busy']);
  assert.match(busy.finding.evidence.uncounted, /not counted: perf stat/);
  assert.match(busy.finding.evidence.reason, /host was busy at every reading/);
  // An earlier blocker is neither fixed nor worse by it.
  const state = (signature, finding) => ({ routes: ['/p5/'], visual: [], findings: [{ severity: 'blocker', ...finding, signature, occurrences: [{ route: finding.route ?? null, width: null, evidence: finding.evidence }] }] });
  const { blockers } = compareImports(state('over', quiet.finding), state('busy', busy.finding));
  assert.deepEqual([blockers.removed, blockers.regressed], [[], []]);
  const cleared = timeAlone(t, { ...uncounted, work: { p5: { ms: limit * 0.7 }, p3: { ms: limit * 0.6 }, p1: { ms: limit * 0.5 } }, stretch: [1.3], load: 999 });
  assert.deepEqual([cleared.calls, cleared.finding], [['p5', 'p3', 'p1'], undefined]);
});
