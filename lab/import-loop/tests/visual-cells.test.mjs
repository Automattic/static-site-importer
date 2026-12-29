import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { PNG } from 'pngjs';
import { parityCellReports } from '../checks.mjs';
import { visualCells } from '../visual.mjs';

test('visual parity accounts for every width named by a grouped compare diagnostic', (t) => {
  const capture = fs.mkdtempSync(path.join(os.tmpdir(), 'visual-cells-'));
  t.after(() => fs.rmSync(capture, { recursive: true, force: true }));
  const url = 'https://example.test/';
  const route = '/gallery/';
  const reference = { entries: [390, 768, 1440].map(viewport => ({ route, viewport })) };
  fs.writeFileSync(path.join(capture, 'fidelity-reference.json'), JSON.stringify(reference));

  const grouped = {
    route, viewport: 390, state: 'baseline', profile: 'desktop', affectedViewports: [390, 768],
    reason: 'Source evidence unready: frozen viewport entrance never played',
  };
  const single = { route, viewport: 1440, state: 'baseline', profile: 'desktop', reason: 'Error: compare crashed' };
  const score = { route, viewport: 768, state: 'baseline', profile: 'mobile', pass: false, failures: ['title "Copy" !== source "Source"'] };
  const { cells } = visualCells(capture, [route], { pending: [grouped, single] }, url);

  assert.deepEqual(cells.map(cell => parityCellReports(cell).map(report => [report.subject, report.measured !== false])), [
    [['source_unready', true]],
    [['source_unready', true]],
    [['no_score', false]],
  ]);
  assert.deepEqual(cells.map(cell => cell.pending), [[grouped], [grouped], [single]]);

  const partial = visualCells(capture, [route], { pending: [grouped], scores: [score] }, url).cells[1];
  assert.equal(partial.verified, false);
  assert.deepEqual(partial.scores, [score]);
  assert.deepEqual(parityCellReports(partial).map(report => report.subject), ['title', 'source_unready']);
});

test('baseline parity excludes a source-only focus ring but keeps a change to its text', (t) => {
  const capture = fs.mkdtempSync(path.join(os.tmpdir(), 'visual-focus-'));
  t.after(() => fs.rmSync(capture, { recursive: true, force: true }));
  const route = '/menu/', width = 390;
  const output = path.join(capture, 'compare', 'materialization', 'menu');
  fs.mkdirSync(output, { recursive: true });
  fs.writeFileSync(path.join(capture, 'fidelity-reference.json'), JSON.stringify({ entries: [{ route, viewport: width }] }));
  const rect = (image, x, y, w, h, paint) => {
    for (let row = y; row < y + h; row++) for (let col = x; col < x + w; col++) image.data.writeUInt32BE(paint, (row * width + col) * 4);
  };
  const page = new PNG({ width, height: 240 });
  rect(page, 0, 0, width, page.height, 0xddddeeff);
  rect(page, 105, 100, 108, 9, 0x111111ff);
  const file = (name) => path.join(output, `${name}.png`);
  const write = (name) => fs.writeFileSync(file(name), PNG.sync.write(page));
  write('liberated');
  for (const args of [[98, 94, 124, 2], [98, 114, 124, 2], [98, 96, 2, 18], [220, 96, 2, 18]]) rect(page, ...args, 0x3366ccff);
  for (const args of [[100, 96, 120, 1], [100, 113, 120, 1], [100, 97, 1, 16], [219, 97, 1, 16]]) rect(page, ...args, 0xffffffff);
  write('source');
  const observation = { docWidth: width, docHeight: 240, typography: [{ key: 'invented', left: 100, top: 96, advance: 120, lineHeight: 18 }] };
  const score = { route, viewport: width, profile: 'desktop', state: 'baseline', pass: false,
    source: observation, liberated: observation, failures: ['pixel region 96,48 144x96 (3 tiles) in div'], notes: [`pixel evidence → ${file('diff')}`] };
  const reports = (view) => parityCellReports(visualCells(capture, [route], { scores: [view] }, 'https://example-bakery.test/').cells[0]);
  assert.deepEqual(reports(score), []);
  assert.equal(reports({ ...score, state: 'keyboard' })[0].subject, 'first_divergence:div');
  rect(page, 98, 94, 124, 22, 0xddddeeff);
  rect(page, 105, 100, 80, 9, 0x111111ff);
  write('liberated');
  assert.equal(reports(score)[0].subject, 'first_divergence:div');
});

test('a cell records the views its reference declares, and nothing when the reference does not say', (t) => {
  const capture = fs.mkdtempSync(path.join(os.tmpdir(), 'visual-cells-'));
  t.after(() => fs.rmSync(capture, { recursive: true, force: true }));
  // A source served under a subdirectory: scope cells name its URL, entries its route.
  const url = 'https://example.test/shop';
  const view = (profile, viewport, make) => ({ profile, viewport, state: 'baseline', ...make });
  const declared = (reference, scored) => {
    fs.writeFileSync(path.join(capture, 'fidelity-reference.json'), JSON.stringify(reference));
    return visualCells(capture, ['/about/'], { scores: scored.map((s) => ({ route: '/about/', failures: [], pass: true, ...s })) }, url).cells.map((cell) => (cell.declared_views ? { here: cell.declared_views.map((v) => v.profile), elsewhere: cell.declared_elsewhere } : null));
  };
  const sourceUrl = `${url}/about`;
  const entry = (profile, viewport) => view(profile, viewport, { route: '/about/', sourceUrl });
  const reference = { scope: { cells: [view('desktop', 390, { sourceUrl }), view('mobile', 390, { sourceUrl }), view('desktop', 1440, { sourceUrl })] }, entries: [entry('desktop', 390), entry('desktop', 1440)] };
  assert.deepEqual(declared(reference, [view('desktop', 390), view('desktop', 1440)]), [{ here: ['desktop', 'mobile'], elsewhere: ['desktop'] }, null, { here: ['desktop'], elsewhere: ['desktop', 'mobile'] }]);
  assert.deepEqual(declared(reference, [view('tablet', 390)])[0], null, 'a scored view the reference does not declare');
  assert.deepEqual(declared({ entries: [{ route: '/about/', viewport: 390 }] }, [view('desktop', 390)])[0], null, 'a reference naming no profile');
});

test('a members-only page held as an owner note has no visual cell', () => {
  const capture = fs.mkdtempSync(path.join(os.tmpdir(), 'visual-gated-'));
  fs.writeFileSync(path.join(capture, 'capture-receipt.json'), JSON.stringify({ routes: [
    { url: 'https://example.com/about', path: 'website/about/index.html' },
    { url: 'https://example.com/members', path: 'website/members/index.html', accessGate: { rule: 'wix-members-gate', provider: 'Wix' } },
  ] }));
  const parity = { scores: [], pending: [{ route: '/members/', viewport: 390, reason: 'entrance never played' }] };
  const { cells, gated } = visualCells(capture, ['/about/', '/members/'], parity, 'https://example.com/');
  assert.deepEqual([...new Set(cells.map((cell) => cell.route))], ['/about/']);
  assert.deepEqual(gated, ['/members/']);
});
