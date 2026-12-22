import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { parityCellReports } from '../checks.mjs';
import { WIDTHS, visualCells } from '../visual.mjs';

// The capture timed out on one route's tablet document (#4083): the reference
// scopes the profile but holds no entry for it, and the receipt says why.
const url = 'https://example.test/';
const reason = 'Error: Source observation missing or ambiguous';
const why = 'tablet/evaluate: source baseline reset unproven: Error: evaluate timeout after 5000ms';
const reports = (t, frozenProfiles, profile = 'tablet') => {
  const capture = fs.mkdtempSync(path.join(os.tmpdir(), 'profile-unfrozen-'));
  t.after(() => fs.rmSync(capture, { recursive: true, force: true }));
  const each = (profiles, make) => profiles.flatMap((p) => WIDTHS.map((viewport) => ({ ...make, profile: p, viewport, state: 'baseline' })));
  fs.writeFileSync(path.join(capture, 'fidelity-reference.json'), JSON.stringify({
    scope: { cells: each(['desktop', 'mobile', 'tablet'], { sourceUrl: url }) },
    entries: [...each(frozenProfiles, { route: '/' }), ...each(['tablet'], { route: '/about/' })],
  }));
  fs.writeFileSync(path.join(capture, 'capture-receipt.json'), JSON.stringify({ discoveryDiagnostics: [{ code: 'route_profile_uncaptured', url, reason: why, profile: 'tablet' }] }));
  const parity = {
    scores: each(['mobile'], { route: '/', pass: false, failures: ['title "Copy" !== source "Source"'] }),
    pending: each([profile], { route: '/', reason }),
  };
  return visualCells(capture, ['/'], parity, url).cells.map(parityCellReports);
};

test('a device profile the capture never froze is the capture\'s measured finding, with its reason', (t) => {
  for (const found of reports(t, ['desktop', 'mobile'])) {
    assert.deepEqual(found.map((r) => r.subject), ['title', 'profile_unfrozen']);
    assert.deepEqual(found[1], {
      stage: 'capture', check: 'capture_profile_unfrozen', measurement: 'visual_parity', owner_repo: 'data-liberation-agent', subject: 'profile_unfrozen',
      evidence: { route: '/', profiles: [{ profile: 'tablet', capture_reason: why }] },
    });
  }
});

test('an unobserved profile the reference holds, or an unnamed one, stays unmeasured', (t) => {
  for (const [frozen, pending] of [[['desktop', 'mobile', 'tablet'], 'tablet'], [['desktop', 'mobile', 'tablet', 'tablet'], 'tablet'], [['desktop', 'mobile'], null]]) {
    for (const cell of reports(t, frozen, pending)) assert.deepEqual(cell.map((r) => [r.subject, r.measured !== false]), [['title', true], ['source_unobserved', false]]);
  }
});
