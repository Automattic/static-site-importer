import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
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
