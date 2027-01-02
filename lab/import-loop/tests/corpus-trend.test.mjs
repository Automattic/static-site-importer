import test from 'node:test';
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { METRIC_KEYS, mergeRuns, metricChanges, metricRegressions, metricSummary, metricUnmeasured, pageSheets, routeCss } from '../corpus-metrics.mjs';
import { recheckRegressions } from '../corpus-check.mjs';
import { corpusStatus } from '../corpus-check.mjs';
import { corpusOutcome } from '../corpus-check.mjs';

const fixture = path.join(path.dirname(fileURLToPath(import.meta.url)), '..', '..', '..', 'tests', 'fixtures', 'corpus-structure');

test('structure.php counts groups, single-child groups and depth through WordPress parse_blocks', () => {
  const out = JSON.parse(execFileSync('php', [path.join(fixture, 'harness.php'), path.join(fixture, 'site.json')], { encoding: 'utf8' }).trim().split('\n').at(-1));
  // page:1 nests two single-child groups; page:2 has a two-child group; the
  // index template's main group and its column group each wrap one block
  // (depth 5: main > columns > column > group > image); the header part's
  // group is empty, so it is a group but not a single-child one.
  const { groups, single_child_groups, max_depth, documents } = out;
  assert.deepEqual([groups, single_child_groups, max_depth, documents], [6, 4, 5, 4]);
});

test('stored preset and custom settings are counted separately per block', () => {
  const fields = [ ['textColor', 'color', 'text'], ['backgroundColor', 'color', 'background'], ['gradient', 'color', 'gradient'], ['borderColor', 'border', 'color'], ['fontSize', 'typography', 'fontSize'], ['fontFamily', 'typography', 'fontFamily'] ];
  for (const [key, group, prop] of fields) {
    const attrs = { [key]: 'preset', style: { [group]: { [prop]: 'custom' } } };
    const block = `<!-- wp:group --><!-- wp:paragraph ${JSON.stringify(attrs)} /--><!-- /wp:group -->`;
    const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'ssi-palette-'));
    try {
      const file = path.join(dir, 'site.json');
      fs.writeFileSync(file, JSON.stringify(Object.fromEntries(['page:1', 'wp_template:index', 'wp_template_part:header', 'pattern:hero'].map(doc => [doc, block + '<p style="color:red">Not a setting</p>']))));
      const out = JSON.parse(execFileSync('php', [path.join(fixture, 'harness.php'), file], { encoding: 'utf8' }));
      assert.deepEqual(out.palette, Object.fromEntries(fields.map(([name]) => [name, name === key ? 4 : 0])), key);
      assert.deepEqual(out.custom, out.palette, key);
    } finally { fs.rmSync(dir, { recursive: true, force: true }); }
  }
});

test('palette and custom losses must exceed 5% and remove at least three settings', () => {
  const counts = ([palette, custom = 0]) => palette == null ? {} : { palette: { textColor: palette }, custom: { textColor: custom } };
  for (const [before, after, losses] of [
    [[154], [56], ['palette']], [[60], [57], []], [[59], [56], ['palette']], [[3], [1], []], [[3], [0], ['palette']],
    [[10], [20], []], [[null], [56], []], [[56], [null], []], [[10, 10], [20, 0], []],
    [[9, 51], [10, 47], []], [[9, 50], [10, 46], ['custom']], [[10], [7, 3], ['palette']],
  ]) {
    assert.deepEqual(metricRegressions(counts(before), counts(after)), losses.map(kind => `${kind}_textColor`), `${before}→${after}`);
  }
  assert.equal(metricSummary(metricChanges([{ site: 's', before: counts([154]), after: counts([56]) }])), 's palette_textColor 154→56');
});

test('compile-only corpus comparisons distinguish a missing capture from a measured zero', async (t) => {
  const { compareCaptureSettings } = await import('../corpus-palette.mjs');
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'ssi-compile-settings-'));
  t.after(() => fs.rmSync(root, { recursive: true, force: true }));
  const engine = path.resolve('vendor/automattic/blocks-engine-php-transformer');
  const site = 'site-000000000001';
  fs.writeFileSync(path.join(root, '.palette-captures.json'), JSON.stringify({ [site]: 'capture' }));
  assert.deepEqual(await compareCaptureSettings(root, engine, engine), [{ site, unmeasured: 'not measured: missing compile capture' }]);
  const capture = path.join(root, 'capture');
  fs.mkdirSync(path.join(capture, 'website'), { recursive: true });
  fs.writeFileSync(path.join(capture, 'capture-receipt.json'), '{"schema":"blocks-engine-capture/capture-receipt/v1","reports":["capture-receipt.json"]}');
  fs.writeFileSync(path.join(capture, 'website/index.html'), '<!doctype html><main><h1>Example</h1><p>Sample text.</p></main>');
  const [row] = await compareCaptureSettings(root, engine, engine);
  assert.deepEqual([row.before?.palette.textColor, row.after?.palette.textColor, row.cells], [0, 0, []]);
});

test('theme CSS per route counts theme files and the inline styles no plugin or core file explains', async () => {
  const url = 'http://127.0.0.1:9/';
  const html = (extra) => `<link rel='stylesheet' id='theme-css' href='http://127.0.0.1:9/wp-content/themes/t/style.css?ver=1' media='all' />
<link rel="stylesheet" href="/wp-includes/css/dist/block-library/style.min.css" />
<style id="global-styles-inline-css">body{color:red}</style><style id="shop-inline-css">.shop{}
/*# sourceURL=http://127.0.0.1:9/wp-content/plugins/shop/shop.css */
</style><style id="t-inline-css">${extra}</style>`;
  assert.equal(pageSheets(html(''), url).length, 5);
  const pages = { '/': html('.a{}'), '/about/': html('.about{color:blue}') };
  const files = { '/wp-content/themes/t/style.css': 'x'.repeat(100), '/wp-includes/css/dist/block-library/style.min.css': 'y'.repeat(5000) };
  const get = async (href) => { const p = new URL(href).pathname; return pages[p] ?? files[p] ?? null; };
  const css = await routeCss(url, ['/', '/about/', '/missing/'], get);
  assert.deepEqual(css, { max_route: '/about/', max_route_bytes: 118, total_bytes: 222, routes: { '/': 104, '/about/': 118, '/missing/': null } });
});

const cell = (route, pass, verified = true) => ({ route, width: 390, verified, pass: verified && pass, scores: [] });

test('the noise floor passes a cell only when both replays agree, and counts disagreements as flaky', () => {
  const one = { site: 's', cells: [cell('/', true), cell('/a/', true), cell('/b/', false), cell('/c/', true)], unmeasured: [], metrics: { groups: 3 }, seconds: 1 };
  const two = { site: 's', cells: [cell('/', true), cell('/a/', false), cell('/b/', true), cell('/c/', true, false)], unmeasured: ['/c/@390'], metrics: { groups: 3 }, seconds: 2 };
  const merged = mergeRuns([one, two]);
  assert.deepEqual(merged.cells.map((c) => [c.route, c.verified, c.pass, Boolean(c.flaky)]), [['/', true, true, false], ['/a/', true, false, true], ['/b/', true, false, true], ['/c/', false, false, false]]);
  assert.equal(merged.flaky_cells, 2);
  assert.equal(merged.replays, 2);
  assert.deepEqual(merged.unmeasured, ['/c/@390']);
  assert.deepEqual(mergeRuns([{ ...one, metrics: null, metrics_error: 'x' }, two]).metrics, { groups: 3 });
  assert.equal(mergeRuns([one]).flaky_cells, 0);
});

const metrics = (groups, scg, depth, max, total) => ({ groups, single_child_groups: scg, max_depth: depth, css: { max_route: '/', max_route_bytes: max, total_bytes: total } });

test('a pull request head reports its structure against the trunk baseline next to its cell verdict', () => {
  const replay = { sites: [
    { site: 'squarespace-bedford', regressions: [], improvements: [], unmeasured: [], baseline_metrics: metrics(906, 576, 16, 9000, 30000), metrics: metrics(906, 540, 16, 9000, 30000) },
    { site: 'agency', regressions: [], improvements: [], unmeasured: [], baseline_metrics: metrics(10, 2, 5, 100, 300), metrics: metrics(10, 2, 5, 100, 300) },
  ] };
  const outcome = corpusOutcome(replay);
  assert.deepEqual(outcome.structure, [{ site: 'squarespace-bedford', changes: { single_child_groups: [576, 540] } }]);
  assert.equal(outcome.metrics.length, 2);
  assert.deepEqual(metricChanges([{ site: 'x', before: null, after: metrics(1, 1, 1, 1, 1) }]), []);
  assert.deepEqual(corpusStatus({ failing: [], reasons: [], structure: outcome.structure }, ['squarespace-bedford', 'agency']), { state: 'success', description: 'no regression on 2 corpus sites; squarespace-bedford 1-child 576→540' });
  assert.equal(corpusStatus({ failing: [{ corpus: [{ site: 'agency', cells: ['/@390'] }] }], reasons: [], structure: outcome.structure }, []).description, 'worse on agency (1); squarespace-bedford 1-child 576→540');
});

test('the speed ratchet compares instructions, not CPU or wall time', () => {
  const perf = (instructions, cpu = 100, wall = 200) => ({ import: { instructions_per_page: instructions, cpu_ms_per_page: cpu, ms_per_page: wall } });
  const refused = { import: { cpu_ms_per_page: 100, instructions_unmeasured: 'needs kernel.perf_event_paranoid at 2 or lower (here: 4)' } };
  const key = 'import_instructions_per_page';
  for (const [label, before, after, regressions, unmeasured] of [
    ['5% more instructions', perf(1000), perf(1050), [key], []],
    ['movement within the noise', perf(1000), perf(1005), [], []],
    ['CPU and wall swing alone', perf(1000), perf(1000, 300, 900), [], []],
    ['baseline without a count', perf(undefined), perf(1000), [], [`${key}: no baseline measurement: the import recorded no instruction count`]],
    ['a kernel that refuses', perf(1000), refused, [], [`${key}: no head measurement: needs kernel.perf_event_paranoid at 2 or lower (here: 4)`]],
  ]) {
    assert.deepEqual(metricRegressions(before, after), regressions, label);
    assert.deepEqual(metricUnmeasured({ baseline: before, head: after }), unmeasured, label);
  }
});

test('page weight and import time are corpus metrics: the median of repeat recordings, and a regression past the noise floor', () => {
  for (const key of ['page_bytes_max_route', 'page_requests_max_route', 'import_ms_per_page', 'import_cpu_ms_per_page', 'import_instructions_per_page']) assert.ok(METRIC_KEYS.some(([k]) => k === key), key);
  const perf = (bytes, requests, ms) => ({ groups: 3, page: { max_route_bytes: bytes, max_route_requests: requests }, import: { pages: 4, ms_per_page: ms } });
  // Import time is the median over replays; page weight is read once.
  const runs = [[900, 850, 72], [3000, 900, 70], [1000, 800, 71]].map(([wall, cpu, instructions]) => ({
    site: 's', cells: [], unmeasured: [], metrics: { ...perf(9000, 12, wall), import: { pages: 4, ms_per_page: wall, cpu_ms_per_page: cpu, instructions_per_page: instructions, php: '8.4' } }, seconds: 1,
  }));
  assert.equal(mergeRuns(runs).metrics.import.ms_per_page, 1000);
  assert.equal(mergeRuns(runs).metrics.import.cpu_ms_per_page, 850);
  assert.equal(mergeRuns(runs).metrics.import.instructions_per_page, 71);
  assert.equal(mergeRuns(runs).metrics.import.php, '8.4');
  assert.deepEqual(mergeRuns(runs).metrics.page, { max_route_bytes: 9000, max_route_requests: 12 });

  const baseline = perf(10000, 12, 1000);
  assert.deepEqual(metricRegressions(baseline, perf(10100, 12, 1000)), []);
  assert.deepEqual(metricRegressions(baseline, perf(10500, 13, 2000)), ['page_bytes_max_route', 'page_requests_max_route']);
  // Lighter and faster is never a regression; an unmeasured side is not compared.
  assert.deepEqual(metricRegressions(baseline, perf(5000, 8, 500)), []);
  assert.deepEqual(metricRegressions(baseline, { groups: 3 }), []);

  // A replay lists them beside its regressed cells, and they stand only when
  // the head's recheck repeats them and trunk's does not. One trunk's own
  // replay also reports is pre-existing on trunk (SSI#3641); one the head's
  // recheck drops flipped and is flaky.
  const first = [{ site: 'agency', cells: ['/@390', 'commerce_scorecard', 'page_bytes_max_route'] }];
  assert.deepEqual(recheckRegressions(first, [{ site: 'agency', cells: ['commerce_scorecard', 'page_bytes_max_route'] }], [{ site: 'agency', cells: ['commerce_scorecard'] }]), {
    regressed: [{ site: 'agency', cells: ['page_bytes_max_route'] }],
    flaky: [{ site: 'agency', cells: ['/@390'] }],
    preexisting: [{ site: 'agency', cells: ['commerce_scorecard'] }],
  });
  // A reason constant on both sides on every site is pre-existing, never flaky.
  const constant = ['agency', 'bizcasual'].map((site) => ({ site, cells: ['commerce_scorecard_purchase_flow'] }));
  assert.deepEqual(recheckRegressions(constant, constant, constant), { regressed: [], flaky: [], preexisting: constant });
  const moved = metricChanges([{ site: 'agency', before: baseline, after: perf(10500, 13, 2000) }]);
  assert.deepEqual(metricChanges([{ site: 'agency', before: baseline, after: perf(10100, 12, 1000) }]), [], 'movement within the noise floor is not a change');
  assert.equal(metricSummary(moved), 'agency page max 10000→10500 requests max 12→13 ms/page 1000→2000');
});
