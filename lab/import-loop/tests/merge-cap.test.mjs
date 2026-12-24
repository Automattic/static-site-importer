import assert from 'node:assert/strict';
import test from 'node:test';
import { decide } from '../decide.mjs';
import { cookHistory, withPullRequestNotes } from '../lib.mjs';
import { unimprovedMerges } from '../triage-history.mjs';

// Blocks Engine 6145 (theme_css_weight): each merged Cook closed the issue,
// the next pass still measured the blocker, and the loop Cooked it again.
const site = 'https://a.test/';
const issue = { url: 'https://github.com/Automattic/blocks-engine/issues/6145', repository: { name: 'blocks-engine' }, state: 'open' };
const sig = 'e0097a4a7dd7';
const cook = (n) => ({ issue: issue.url, signature: sig, pr: `https://github.com/Automattic/blocks-engine/pull/${n}` });
// A pass that measured the blocker at `value` (limit 90) and merged `merged`.
const pass = (at, value, merged = []) => ({ at: `2026-12-0${at}T00:00:00.000Z`, blockers: { [sig]: 1 }, measures: { [sig]: { value, limit: 90 } }, cooks: merged.map(cook), merged: merged.map((n) => `Automattic/blocks-engine#${n}`) });
const guidance = (at) => ({ body: 'Split the theme stylesheet per route first.', createdAt: `2026-12-0${at}T12:00:00.000Z` });
const facts = { repos: ['blocks-engine', 'static-site-importer'], bases: {}, issue, cookCap: 2, designRounds: 2 };

test('a merged Cook whose blocker holds counts toward the Cook cap unless its measure moved toward its limit', () => {
  for (const [name, chain, comments, expected] of [
    ['merges with no improvement use up the cap', [pass(1, 125, [1]), pass(2, 125, [2]), pass(3, 125)], [], { failed: 2, action: 'design' }],
    ['merges that move the measure toward its limit do not count', [pass(1, 125, [1]), pass(2, 110, [2]), pass(3, 100)], [], { failed: 0, action: 'cook' }],
    ['a merge that moves the measure by a fraction counts', [pass(1, 125, [1]), pass(2, 124)], [], { failed: 1, action: 'cook' }],
    ['a merge that moves the measure away from its limit counts', [pass(1, 125, [1]), pass(2, 110, [2]), pass(3, 130)], [], { failed: 1, action: 'cook' }],
    ['a merge whose blocker is gone does not count', [pass(1, 125, [1]), { at: '2026-12-02T00:00:00.000Z', blockers: {}, measures: {} }], [], { failed: 0, action: 'cook' }],
    ['a merge whose blocker remains only in newly measured cells does not count', [pass(1, 125, [1]), { ...pass(2, 125), newly_measured: [sig] }], [], { failed: 0, action: 'cook' }],
    ['a merge that leaves fewer occurrences does not count', [pass(1, 125, [1]), { ...pass(2, 125), improved: [sig] }], [], { failed: 0, action: 'cook' }],
    ['guidance resets the count', [pass(1, 125, [1]), pass(2, 125, [2]), pass(3, 125)], [guidance(2)], { failed: 0, action: 'cook' }],
    ['guidance before the merges does not', [pass(2, 125, [1]), pass(3, 125, [2]), pass(4, 125)], [guidance(1)], { failed: 2, action: 'design' }],
  ]) {
    const merges = unimprovedMerges([chain]).filter((merge) => merge.issue === issue.url);
    const history = cookHistory(withPullRequestNotes(comments, [], merges), site);
    assert.equal(history.failed, expected.failed, name);
    assert.equal(decide({ owner_repo: 'blocks-engine' }, { ...facts, history }).type, expected.action, name);
  }
});

test('an exhausted cap after the design rounds excepts the issue', () => {
  const merges = unimprovedMerges([[pass(1, 125, [1]), pass(2, 125, [2]), pass(3, 125)]]);
  const history = { ...cookHistory(withPullRequestNotes([], [], merges), site), designs: 2 };
  assert.deepEqual(decide({ owner_repo: 'blocks-engine' }, { ...facts, history }).type, 'except');
});
