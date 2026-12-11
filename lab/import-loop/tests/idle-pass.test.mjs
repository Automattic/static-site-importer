// Issue #3740: a stale tools refutation must not be reused once the tools
// base moves, and a pass with nothing to Cook, judge or land stops the chain
// until one of its inputs changes.
import assert from 'node:assert/strict';
import test from 'node:test';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { decide, headPlan, idlePass, unchangedRefutation } from '../decide.mjs';
import { previousRefutations } from '../triage-history.mjs';
import { decide as supervise, stopChanges } from '../supervise.mjs';

const engine = 'blocks-engine';
const importer = 'static-site-importer';
const client = 'data-liberation-agent';
const bases = { [engine]: 'base', [importer]: 'release' };
const pr = { url: `https://github.com/Automattic/${importer}/pull/3734`, headRefOid: 'head' };
const toolsIssue = { url: `https://github.com/Automattic/${importer}/issues/3700`, repository: { name: importer }, state: 'open', lane: 'tools' };
const productIssue = { url: `https://github.com/Automattic/${engine}/issues/1`, repository: { name: engine }, state: 'open' };
const facts = { repos: [engine, importer, client], bases, history: { failed: 0, designs: 0 }, cookCap: 2, designRounds: 2 };

test('a refutation is reused only at its head, bases and, in the tools lane, tools commit', async (t) => {
  const refuted = (extra = {}) => ({ pr: pr.url, head: 'head', bases, ...extra });
  for (const [name, lane, toolsCommit, previous, reused] of [
    ['tools lane, same tools commit: reused', 'tools', 'new', refuted({ tools: 'new' }), true],
    ['tools lane, tools base moved: judged again', 'tools', 'new', refuted({ tools: 'old' }), false],
    ['tools lane, refutation recorded without tools: judged again', 'tools', 'new', refuted(), false],
    ['tools lane, pass tools commit unresolved: judged again', 'tools', null, refuted({ tools: 'new' }), false],
    ['tools lane, head moved: judged again', 'tools', 'new', refuted({ tools: 'new', head: 'older' }), false],
    ['tools lane, bases moved: judged again', 'tools', 'new', refuted({ tools: 'new', bases: { ...bases, [engine]: 'old' } }), false],
    ['product lane ignores the tools commit', 'product', 'new', refuted({ tools: 'old' }), true],
    ['product lane, refutation without tools: reused', 'product', 'new', refuted(), true],
    ['product lane, bases moved: judged again', 'product', 'new', refuted({ bases: { ...bases, [importer]: 'old' } }), false],
  ]) await t.test(name, () => {
    const tools = lane === 'tools';
    const finding = { owner_repo: tools ? importer : engine };
    const data = { ...facts, issue: tools ? toolsIssue : productIssue, pr, previous, toolsCommit };
    const action = decide(finding, data);
    assert.equal(action.type, reused ? 'wait' : 'confirm_existing');
    if (reused) assert.equal(action.reason, 'refuted at unchanged head and bases');
    const plan = headPlan(finding, { ...data, path: tools ? 'lab/import-loop' : undefined }, [pr], new Map([[pr.url, previous]]), true);
    assert.deepEqual(plan.skipped, reused ? [previous] : []);
    assert.equal(plan.measure, reused ? undefined : tools ? 'tools' : 'product');
    // confirm.mjs applies the same rule to skipped-heads.json.
    assert.equal(unchangedRefutation(pr, previous, bases, tools ? toolsCommit : undefined), reused);
  });
});

test('previousRefutations records the tools commit of tools-lane refutations only', (t) => {
  const runs = fs.mkdtempSync(path.join(os.tmpdir(), 'loop-refutations-'));
  t.after(() => fs.rmSync(runs, { recursive: true, force: true }));
  const pass = path.join(runs, 'site-s1-p14');
  const productPr = `https://github.com/Automattic/${engine}/pull/2`;
  const carried = `https://github.com/Automattic/${importer}/pull/3735`;
  fs.mkdirSync(`${pass}-triage`);
  fs.writeFileSync(`${pass}-triage/triage.json`, JSON.stringify({ bases, tools_commit: 'tools14', tracked: [
    { signature: 't', lane: 'tools', refuted: { pr: pr.url, head: 'head' } },
    { signature: 'p', refuted: { pr: productPr, head: 'h2' } },
  ] }));
  // A head skipped in pass 14 keeps the record it was skipped by.
  fs.writeFileSync(`${pass}-triage/skipped-heads.json`, JSON.stringify({ t: [{ pr: carried, head: 'h3', bases, tools: 'tools13' }] }));
  const previous = previousRefutations(pass);
  assert.deepEqual(previous.get('t').get(pr.url), { pr: pr.url, head: 'head', bases, tools: 'tools14' });
  assert.deepEqual(previous.get('t').get(carried), { pr: carried, head: 'h3', bases, tools: 'tools13' });
  assert.deepEqual(previous.get('p').get(productPr), { pr: productPr, head: 'h2', bases });
  // The carried skip was judged with older tools: a pass at tools14 re-judges it.
  assert.equal(unchangedRefutation({ url: carried, headRefOid: 'h3' }, previous.get('t').get(carried), bases, 'tools14'), false);
  assert.equal(unchangedRefutation(pr, previous.get('t').get(pr.url), bases, 'tools14'), true);
});

test('a pass with nothing to Cook, judge or land is idle', async (t) => {
  const waiting = { type: 'wait', reason: 'refuted at unchanged head and bases' };
  const skipped = { pr: pr.url, head: 'head', skipped: true };
  for (const [name, input, idle] of [
    ['every head skipped as refuted, every decision waits', { decisions: [waiting, waiting], heads: [skipped, { ...skipped, pr: 'b' }] }, true],
    ['exceptions and waits without heads', { decisions: [{ type: 'except' }, { type: 'wait', reason: 'awaiting release' }], heads: [] }, true],
    ['a Cook item', { cooks: 1, decisions: [{ type: 'cook' }], heads: [] }, false],
    ['a tools Cook', { decisions: [{ type: 'tools_cook' }], heads: [] }, false],
    ['a design round', { decisions: [{ type: 'design' }], heads: [] }, false],
    ['a head to confirm', { decisions: [{ type: 'confirm_existing' }], heads: [{ ...skipped, skipped: false }] }, false],
    ['a linked head no decision measured is still judged by confirm', { decisions: [waiting], heads: [skipped, { pr: 'other', head: 'x', skipped: false }] }, false],
    ['a deferred wait (budget or tools repair)', { decisions: [{ type: 'wait', deferred: true }], heads: [] }, false],
    ['a landing in progress', { decisions: [waiting], heads: [skipped], landings: 1 }, false],
  ]) await t.test(name, () => assert.equal(idlePass(input), idle));
});

test('an idle chain resumes when a skipped head, a trunk or an exception changes', async (t) => {
  const triage = { bases: { ...bases, [client]: 'client' }, tracked: [{ repo: engine }, { repo: importer }], idle: { heads: [{ pr: pr.url, head: 'head' }] } };
  const same = { heads: { [pr.url]: { state: 'OPEN', head: 'head' } }, bases: { [engine]: 'base', [importer]: 'release' } };
  for (const [name, record, live, expected] of [
    ['nothing moved', triage, same, []],
    ['a skipped head moved', triage, { ...same, heads: { [pr.url]: { state: 'OPEN', head: 'newhead1' } } }, [`${pr.url} head moved (head -> newhead1)`]],
    ['a skipped head merged', triage, { ...same, heads: { [pr.url]: { state: 'MERGED', head: 'head' } } }, [`${pr.url} merged`]],
    ['Blocks Engine trunk moved', triage, { ...same, bases: { ...same.bases, [engine]: 'trunk2' } }, [`${engine} moved (base -> trunk2)`]],
    ['a new importer release', triage, { ...same, bases: { ...same.bases, [importer]: 'release2' } }, [`${importer} moved (release -> release2)`]],
    ['an unresolved trunk is not a change', triage, { ...same, bases: { [engine]: null } }, []],
    ['a trunk owning none of its blockers is not a change', { ...triage, tracked: [{ repo: importer }] }, { ...same, bases: { ...same.bases, [engine]: 'trunk2' } }, []],
    ['a pass that was neither idle nor stopped unchanged watches nothing extra', { ...triage, idle: null, continue: false }, { ...same, bases: { [engine]: 'trunk2' } }, []],
  ]) await t.test(name, () => assert.deepEqual(stopChanges(record, live), expected));

  const last = { at: '2026-01-01T00:00:00Z', iteration: 15, blocker_count: 4, occurrences: 9, idle: true };
  const chain = { slug: 's-s14', n: 14, last, tail: { instance: 'wf-a', status: 'succeeded' } };
  const waitingDecision = supervise({ site: 's', chain });
  assert.equal(waitingDecision.action, 'report');
  assert.match(waitingDecision.message, /idle \(nothing to Cook, judge or land\)/);
  for (const changes of [stopChanges(triage, { heads: { [pr.url]: { state: 'OPEN', head: 'newhead1' } } }), ['loop tools changed (abc)'], [`guidance on ${toolsIssue.url}`]]) {
    const resumed = supervise({ site: 's', chain, changes });
    assert.equal(resumed.action, 'launch');
    assert.equal(resumed.slug, 's-s15');
  }
});
