import assert from 'node:assert/strict';
import { mkdirSync, mkdtempSync, readdirSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import path from 'node:path';
import test from 'node:test';
import { collectVisualParityDiagnostics } from '../collectors/visual-parity.mjs';
import { normalizeFixtureMatrixResult } from '../result.mjs';
import { compareScores, keepImages, latestRows, scoreRow, scoreRows, table } from '../score-sites.mjs';

const summary = (...gate_failure_reasons) => ({ gate_failure_reasons, passed_fixture_count: gate_failure_reasons.length ? 0 : 1, not_run_fixture_count: 0 });
const visual = { category: 'visual_mismatch', reason: 'Aligned visual parity mismatch: 250/1000 pixels (25.00%) exceed the 0.00% threshold.' };

test('a run that broke has no score, and an exact match scores zero', () => {
  assert.equal(scoreRow('a', 390, summary(visual)).mismatch, 0.25);
  assert.deepEqual([scoreRow('a', 390, summary())].map(({ status, mismatch }) => [status, mismatch]), [['passed', 0]]);
  for (const broken of [undefined, { gate_failure_reasons: [], passed_fixture_count: 0, failed_fixture_count: 0 }, summary({ category: 'runtime_execution_failed', reason: 'exit 1' })]) {
    const row = scoreRow('a', 390, broken);
    assert.deepEqual([row.status, row.mismatch], ['error', null]);
  }
});

test('two versions are compared per site and width', () => {
  const row = (site, mismatch, status = 'failed', invalid_blocks = 0) => ({ site, width: 390, status, mismatch, invalid_blocks });
  const { compared, worse, better } = compareScores(
    [row('same', 0.2), row('worse', 0.1), row('better', 0.3), row('breaks', 0.1), row('invalid', 0.1), row('gone', 0.1)],
    [row('same', 0.2005), row('worse', 0.2), row('better', 0), row('breaks', null, 'error'), row('invalid', 0.1, 'failed', 2), row('new', 0.9)],
  );
  assert.equal(compared, 5);
  assert.deepEqual(worse.map((line) => line.split('@')[0]), ['worse', 'breaks', 'invalid']);
  assert.deepEqual(better, ['better@390: 30.00% -> 0.00%']);
});

test('a repeated site counts with its newest row', () => {
  const rows = latestRows('{"site":"a","width":390,"status":"error"}\n{"site":"a","width":1280,"mismatch":0.3}\n{"site":"a","width":390,"mismatch":0.1}\n');
  assert.deepEqual(rows.map(({ width, mismatch }) => [width, mismatch]), [[390, 0.1], [1280, 0.3]]);
});

test('one import gives a row per width, each with its own difference', () => {
  const phone = { ...visual, surface_id: 'front-page-w1280', reason: visual.reason.replace('250/1000', '10/1000') };
  assert.deepEqual(scoreRows('a', [390, 1280], summary(visual, phone)).map(({ width, mismatch }) => [width, mismatch]), [[390, 0.25], [1280, 0.01]]);
  assert.deepEqual(scoreRows('a', [390, 1280], summary(phone)).map(({ status, mismatch }) => [status, mismatch]), [['passed', 0], ['failed', 0.01]]);
  assert.deepEqual(scoreRows('a', [390, 1280], undefined).map(({ status }) => status), ['error', 'error']);
});

test('differences in one payload keep the width they were compared at', () => {
  const comparison = (folder, mismatchPixels) => ({ schema: 'wp-codebox/visual-compare/v1', comparison: { mismatchPixels, totalPixels: 1000, mismatchRatio: mismatchPixels / 1000 }, files: { sourceScreenshot: `files/browser/visual-compare/${folder}/source.png`, candidateScreenshot: `files/browser/visual-compare/${folder}/candidate.png` } });
  const found = collectVisualParityDiagnostics({ comparisons: [comparison('site', 250), comparison('site--front-page-w1280', 10)] }, { gate: true });
  assert.deepEqual(found.map(({ surface_id, mismatch_pixels }) => [surface_id, mismatch_pixels]), [[undefined, 250], ['front-page-w1280', 10]]);
});

test('a page the editor shows wrong is not exact, and getting there is worse', () => {
  const site = (name, editor) => scoreRows(name, [390, 1280], summary(), {}, editor);
  const good = site('a', { status: 'passed', problems: [] });
  const bad = site('b', { status: 'failed', problems: ['other height'] });
  const text = table([...good, ...bad]);
  assert.match(text, /editor shows it right: \*\*1\*\*/);
  assert.match(text, /\| b \| 0\.00% \| 0\.00% \| \*\*other height\*\* \|/);
  assert.equal(compareScores(good, bad.map((row) => ({ ...row, site: 'a' }))).worse.length, 2);
});

test('buttons count at the widths they were pressed at', () => {
  const [pressed, other] = scoreRows('a', [390, 768], summary(), {}, { status: 'passed', problems: [] });
  const text = table([{ ...pressed, controls: { works: 2, reacts: 2, broken: [] } }, { ...other, controls: null }]);
  assert.match(text, /works in the import: 1/);
  assert.match(text, /\| ok \| 2\/2 \|/);
});

test('an editor that could not be compared says why', () => {
  const results = [{ fixture_id: 'a', status: 'passed', editor_presentation: { matched_rendering: { status: 'unavailable', equivalent_canvas_widths: false, diagnostic: 'it crashed' } } }];
  const { summary } = normalizeFixtureMatrixResult({ matrix: { fixtures: [{ id: 'a' }] }, results });
  assert.deepEqual(summary.editor_rendering, [{ fixture_id: 'a', status: 'unavailable', problems: ['not compared: it crashed'] }]);
});

test('the pictures of a run are kept by site and width', () => {
  const dir = mkdtempSync(path.join(tmpdir(), 'score-images-'));
  try {
    const png = (width) => { const bytes = Buffer.alloc(24); bytes.writeUInt32BE(width, 16); return bytes; };
    mkdirSync(path.join(dir, 'run'), { recursive: true });
    for (const [name, width] of [['1-source', 390], ['2-source', 1280], ['3-diff', 390], ['4-presentation-editor', 1280], ['5-presentation-diff', 1280], ['6-presentation-frontend', 1000]]) writeFileSync(path.join(dir, 'run', `${name}.png`), png(width));
    keepImages('a', path.join(dir, 'run'), path.join(dir, 'kept'));
    assert.deepEqual(readdirSync(path.join(dir, 'kept')).sort(), ['a-1280-source.png', 'a-390-diff.png', 'a-390-source.png', 'a-editor-page.png', 'a-editor.png']);
  } finally {
    rmSync(dir, { recursive: true, force: true });
  }
});
