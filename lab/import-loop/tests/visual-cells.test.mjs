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
