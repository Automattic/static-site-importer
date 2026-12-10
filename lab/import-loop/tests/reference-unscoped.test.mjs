import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { parityCellReports } from '../checks.mjs';
import { visualCells } from '../visual.mjs';

// The frozen alephexperts.com reference (#3536): its scope lists every source
// URL, but neither its scope cells nor its observation entries hold one route,
// so compare scored nothing there and the cells read as a bare no_score.
const url = 'https://www.alephexperts.com/';
const held = '/post/comment-securiser/';
const unfrozen = '/post/comment-choisir-un-syst%C3%A8me-d-alarme-efficace/';
const capture = () => {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'reference-unscoped-'));
  const widths = [390, 768, 1440];
  const reference = {
    scope: {
      sourceUrls: [`${url}post/comment-securiser`, `${url}post/comment-choisir-un-syst%C3%A8me-d-alarme-efficace`],
      widths,
      cells: widths.map((viewport) => ({ sourceUrl: `${url}post/comment-securiser`, profile: 'desktop', viewport, state: 'baseline' })),
    },
    entries: widths.map((viewport) => ({ sourceUrl: `${url}post/comment-securiser`, route: held, viewport, profile: 'desktop', state: 'baseline' })),
  };
  fs.writeFileSync(path.join(dir, 'fidelity-reference.json'), JSON.stringify(reference));
  return dir;
};
const parity = { scores: [390, 768, 1440].map((viewport) => ({ route: held, viewport, state: 'baseline', profile: 'desktop', failures: [], pass: true })), pending: [] };

test('a route the frozen reference holds no cell for is the capture\'s measured finding, not no_score (#3536)', () => {
  const { cells, unsampled } = visualCells(capture(), [held, unfrozen], parity, url);
  assert.equal(unsampled.length, 0);
  const reports = cells.map((cell) => [cell.route, cell.width, parityCellReports(cell)]);
  for (const [route, width, found] of reports) {
    if (route === held) { assert.deepEqual(found, [], `${route}@${width}`); continue; }
    assert.deepEqual(found, [{
      stage: 'capture', check: 'capture_reference_unscoped', measurement: 'visual_parity', owner_repo: 'data-liberation-agent', subject: 'reference_unscoped',
      evidence: { route: unfrozen, width },
    }], `${route}@${width}`);
  }
  assert.equal(reports.flatMap(([, , found]) => found).some((r) => r.subject === 'no_score' || r.measured === false), false);
});

test('a frozen cell compare left unscored stays no_score', () => {
  const { cells } = visualCells(capture(), [held], { scores: [], pending: [] }, url);
  assert.deepEqual(cells.map((cell) => parityCellReports(cell).map((r) => [r.subject, r.measured])), [[['no_score', false]], [['no_score', false]], [['no_score', false]]]);
});
