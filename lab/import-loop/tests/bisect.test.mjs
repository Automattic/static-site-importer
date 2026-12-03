import test from 'node:test';
import assert from 'node:assert/strict';
import { bisectSearch, bisectDecision } from '../bisect-search.mjs';
import { reportRegression } from '../bisect-report.mjs';

test('first-parent search: boundary, probe bound and inconclusive outcomes', async () => {
  for (const size of [1, 2, 3, 5, 8, 28, 32]) {
    for (let first = 0; first < size; first++) {
      const commits = Array.from({ length: size }, (_, i) => `c${i}`);
      const calls = [];
      const result = await bisectSearch(commits, 'prev', async (commit) => {
        calls.push(commit);
        return commit !== 'prev' && Number(commit.slice(1)) >= first;
      }, Boolean);
      assert.equal(result.status, 'complete');
      assert.equal(result.commit, commits[first]);
      assert.equal(result.before, false);
      assert.equal(result.after, true);
      assert.ok(calls.length <= Math.ceil(Math.log2(size)) + 1, `${size}/${first}: ${calls.length}`);
      assert.equal(new Set(calls).size, calls.length);
    }
  }
  for (const outcomes of [[false, false, false], [false, new Error('build failed'), true]]) {
    const commits = ['a', 'b', 'c'];
    const result = await bisectSearch(commits, 'prev', async (c) => {
      if (c === 'prev') return true;
      const outcome = outcomes[commits.indexOf(c)];
      if (outcome instanceof Error) throw outcome;
      return outcome;
    }, Boolean);
    assert.equal(result.status, 'inconclusive');
    assert.ok(result.range);
    assert.equal(result.commit, undefined);
  }
});

test('selects the first-parent range from changed bases and attribution counts', () => {
  const previous = { 'blocks-engine': 'be1', 'static-site-importer': 'ssi1', 'data-liberation-agent': 'dla1' };
  const signatures = [{ signature: 'css', before: 0, after: 8 }, { signature: 'nav', before: 1, after: 2 }];
  const engine = { repo: 'blocks-engine', prev: 'be1', cur: 'be2' };
  const importer = { repo: 'static-site-importer', prev: 'ssi1', cur: 'ssi2' };
  for (const [name, changes, counts, expected] of [
    ['BE only', { 'blocks-engine': 'be2' }, undefined, engine],
    ['SSI only', { 'static-site-importer': 'ssi2' }, undefined, importer],
    ['both need a probe', { 'blocks-engine': 'be2', 'static-site-importer': 'ssi2' }, undefined, { status: 'needs_attribution' }],
    ['both, SSI reproduces', { 'blocks-engine': 'be2', 'static-site-importer': 'ssi2' }, { css: 8, nav: 2 }, importer],
    ['both, previous counts', { 'blocks-engine': 'be2', 'static-site-importer': 'ssi2' }, { css: 0, nav: 1 }, engine],
    ['both, mixed counts', { 'blocks-engine': 'be2', 'static-site-importer': 'ssi2' }, { css: 8, nav: 1 }, { status: 'inconclusive', reason: 'attribution probe matched neither the previous counts nor all added occurrences' }],
    ['client only', { 'data-liberation-agent': 'dla2' }, undefined, { status: 'skipped', reason: 'no searchable base changed', unprobeable: ['data-liberation-agent'] }],
    ['client and SSI', { 'data-liberation-agent': 'dla2', 'static-site-importer': 'ssi2' }, undefined, { ...importer, unprobeable: ['data-liberation-agent'] }],
    ['no changes', {}, undefined, { status: 'skipped', reason: 'no searchable base changed' }],
  ]) assert.deepEqual(bisectDecision(previous, { ...previous, ...changes }, signatures, counts), expected, name);
  assert.deepEqual(bisectDecision(previous, previous, []), { status: 'skipped', reason: 'no added blockers' });
  assert.deepEqual(bisectDecision({}, previous, signatures), { status: 'skipped', reason: 'no previous trunk' });
});

test('attribution comments are retry-safe and guide only regressed findings', () => {
  const comments = new Map();
  const gh = (command, action, url, ...rest) => {
    if (action === 'view') return JSON.stringify({ comments: comments.get(url) || [] });
    const body = rest[rest.indexOf('--body') + 1];
    comments.set(url, [...(comments.get(url) || []), { body }]);
  };
  const bisect = { status: 'complete', repo: 'static-site-importer', prev: 'a', cur: 'b', culprit: { pr: 'pr', commit: 'sha', diff_stat: '1 file changed' }, signatures: [{ signature: 'sig', before: 1, cells: [{ route: '/', width: 390 }] }], after: { sig: 2 } };
  const tracked = [{ signature: 'sig', issue_url: 'issue' }, { signature: 'other', issue_url: 'other' }];
  const notes = reportRegression(bisect, tracked, 'site', gh);
  reportRegression(bisect, tracked, 'site', gh);
  assert.match(notes.get('sig'), /1 file changed/);
  assert.match(notes.get('sig'), /in static-site-importer/);
  assert.equal(notes.has('other'), false);
  assert.equal(comments.get('issue').length, 1);
  assert.equal(comments.get('pr').length, 1);
  assert.match(comments.get('issue')[0].body, /count 1 → 2 on \/@390/);
});
