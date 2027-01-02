import assert from 'node:assert/strict';
import test from 'node:test';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { decide, headPlan } from '../decide.mjs';
import { recheckCook } from '../triage-release.mjs';
import { measurementPending } from '../acceptance.mjs';
import { cookOutcomes, stoppedCook, previousRefutations } from '../triage-history.mjs';
import { execFileSync } from 'node:child_process';
import { containsCommit, unreleasedFix, cookHistory, designScope, loopCookNote, rerouteScope, toolsFixNotes, withPullRequestNotes, CAP_NOTICE, COOK_NOTE, DESIGN_NOTICE, REROUTE_NOTICE, REWORK_NOTE } from '../lib.mjs';

const engine = 'blocks-engine';
const importer = 'static-site-importer';
const client = 'data-liberation-agent';
const issue = { url: `https://github.com/Automattic/${engine}/issues/1`, repository: { name: engine }, state: 'open' };
const pr = { url: `https://github.com/Automattic/${engine}/pull/2`, headRefOid: 'a' };
const bases = { [engine]: 'base', [importer]: 'release' };
const evidence = { bases, measuredOwner: null };
const stopped = { terminal: 'no_change', ...evidence };
const facts = { repos: [engine, importer, client], bases, issue, history: { failed: 0, designs: 0 }, cookCap: 2, designRounds: 2 };

test('only a measured disappearance on a newer release replaces a Cook', async () => {
  const finding = { check: 'page_weight', owner_repo: importer, subject: 'page weight', occurrences: [{ route: '/' }] };
  const cook = decide(finding, facts);
  const release = { [importer]: 'v1.2.4' };
  const measured = { routes: ['/'], coverage: [{ check: 'page_weight', status: 'measured' }], findings: [] };
  const run = (state) => recheckCook(cook, finding, async () => ({ release, state }));
  assert.deepEqual(await run(measured), { type: 'fixed_by_release', record: 'track', fixed_by_release: release });
  assert.equal(await run({ ...measured, findings: [finding] }), cook);
  assert.equal(await run({ ...measured, coverage: [] }), cook);
  assert.equal(await run({ ...measured, routes: [] }), cook);
  assert.equal(await recheckCook(cook, finding, async () => null), cook);
  assert.equal(await run({ ...measured, findings: [{ ...finding, check: 'reader_failure', measurement: finding.check, measured: false }] }), cook);
  assert.equal(await recheckCook(cook, finding, async () => { throw new Error('browser unavailable'); }), cook);
  const wait = { type: 'wait' };
  let checked = false;
  assert.equal(await recheckCook(wait, finding, async () => { checked = true; }), wait);
  assert.equal(checked, false);
});

test('a tools-lane item cooks only when the pass has a corpus', () => {
  const rerouted = { history: { rerouted: { repo: importer, path: 'lab/import-loop', note: 'Decision: reroute static-site-importer/lab/import-loop' } } };
  for (const [name, patch, expected, finding = {}] of [
    ['unmeasured finding without a corpus is uncooked', { corpusMissing: true }, { type: 'wait', reason: 'tools lane needs LOOP_CORPUS', uncooked: true, deferred: undefined }, { measured: false }],
    ['unmeasured finding with a corpus cooks', { corpusMissing: false }, { type: 'tools_cook', gate: 'tools', uncooked: undefined }, { measured: false }],
    ['tools reroute without a corpus is uncooked', { ...rerouted, corpusMissing: true }, { type: 'wait', reason: 'tools lane needs LOOP_CORPUS', uncooked: true }],
    ['tools reroute with a corpus cooks', rerouted, { type: 'tools_cook', gate: 'tools' }],
    ['product lane is unaffected', { corpusMissing: true }, { type: 'cook', uncooked: undefined }],
  ]) {
    const action = decide({ owner_repo: importer, ...finding }, { ...facts, ...patch });
    assert.deepEqual(Object.fromEntries(Object.keys(expected).map((key) => [key, action[key]])), expected, name);
  }
});

test('a product finding waits only for a gap in its own check and cells', () => {
  const finding = { check: 'non_core_block', measurement: 'editor', occurrences: [{ route: '/a/', width: 1440 }] };
  const gap = (patch) => ({ check: 'editor_saved_image', measurement: 'editor', measured: false, occurrences: [{ route: '/a/', width: 1440 }], ...patch });
  for (const [name, gaps, expected, subject = finding] of [
    ['no gap', [], false],
    ['its check on its route', [gap()], true],
    ['its check nowhere (a site-wide failure)', [gap({ occurrences: [{ route: null, width: null }] })], true],
    ['its check on another route', [gap({ occurrences: [{ route: '/b/', width: 1440 }] })], false],
    ['another check on its route', [gap({ check: 'visual_parity', measurement: undefined })], false],
    ['a site-wide finding', [gap()], true, { ...finding, occurrences: [{ route: null }] }],
    ['the unmeasured finding itself', [gap()], false, gap()],
  ]) assert.equal(measurementPending(subject, gaps), expected, name);
});

test('triage precedence and what re-arms a Cook', async (t) => {
  for (const [name, patch, expected, finding = {}] of [
    ['measured owner outranks design', { measuredOwner: importer, history: { rerouted: { repo: client } } }, { type: 'cook', repo: importer }],
    ['a matched record in the stronger owner avoids duplicate filing', { measuredOwner: importer, byRepo: { [importer]: { ...issue, repository: { name: importer } } } }, { type: 'cook', repo: importer, record: 'track', reroute: null }],
    ['existing issue owns the default repair', {}, { type: 'cook', repo: engine }],
    ['design redirects the existing record absent stronger evidence', { history: { rerouted: { repo: client } } }, { type: 'cook', repo: client }],
    ['declared owner without a record', { issue: null }, { type: 'cook', repo: importer }],
    ['unknown repository', { issue: null }, { type: 'wait', reason: 'no repository config' }, { owner_repo: 'unknown' }],
    ['closed record reopens', { issue: { ...issue, state: 'closed' } }, { type: 'cook', record: 'reopen' }],
    ['predicate gap', { predicateGap: true }, { type: 'wait', reason: 'predicate gap' }],
    ['product waits during tools repair', { measurementPending: true }, { type: 'wait', reason: 'measurement repair pending', deferred: true }],
    ['unchanged refutation waits even when history wants design', { pr, previous: { pr: pr.url, head: 'a', bases }, stopped }, { type: 'wait', reason: 'refuted at unchanged head and bases' }],
    ['changed head is confirmed', { pr: { ...pr, headRefOid: 'b' }, previous: { pr: pr.url, head: 'a', bases } }, { type: 'confirm_existing', pr: pr.url }],
    ['changed base measures again', { pr, previous: { pr: pr.url, head: 'a', bases: { ...bases, [importer]: 'old' } } }, { type: 'confirm_existing' }],
    ['accepted exception', { history: { accepted: true }, pr, refuted: {} }, { type: 'except', reason: 'accepted by design round' }],
    ['a site hold excepts a product finding before measurement deferral or confirm', { history: { held: true }, recordHistory: { failed: 1, held: false }, measurementPending: true, pr }, { type: 'except', held: true, reason: 'held by comment for this site', failed_cooks: 1 }],
    ['a site hold excepts a tools finding before a tools Cook', { history: { held: true }, corpusMissing: true }, { type: 'except', held: true }, { measured: false }],
    ['a released finding can cook again', { history: cookHistory([{ body: 'Decision: hold https://a.test/' }, { body: 'Decision: release https://a.test/' }], 'https://a.test/') }, { type: 'cook', held: undefined }],
    ['failed rounds exhaust design budget', { history: { failed: 2, designs: 2 } }, { type: 'except', reason: '2 design rounds failed' }],
    ['linked healthy head before dispatch', { pr }, { type: 'confirm_existing', pr: pr.url }],
    ['unmeasured finding waits on the repair of its recorded error', { sharedRepair: 'https://github.com/x/y/issues/9', budgetSpent: true }, { type: 'wait', shared_with: 'https://github.com/x/y/issues/9', deferred: undefined }, { measured: false }],
    ['duplicate issue waits', { alreadyScheduled: true }, { type: 'wait', reason: 'issue already scheduled' }],
    ['dispatch budget defers design too', { budgetSpent: true, stopped }, { type: 'wait', deferred: true }],
    ['no change needs design below the cap', { stopped }, { type: 'design', round: 1 }],
    ['decline needs design even on a refuted branch', { pr, refuted: {}, stopped: { ...stopped, terminal: 'agent_declined' } }, { type: 'design', gate: 'repro', task: pr.url }],
    ['new guidance re-arms', { stopped, guidanceAfterStop: true }, { type: 'cook' }],
    ['changed base re-arms', { stopped: { ...stopped, bases: { ...bases, [engine]: 'old' } } }, { type: 'cook' }],
    ['changed provenance re-arms even with same issue', { stopped, measuredOwner: engine }, { type: 'cook' }],
    ['cap still opens design for other failures', { history: { failed: 2, designs: 1 } }, { type: 'design', round: 2 }],
    ['intermittent finding requires acceptance to pass without requiring a reproduction', { unreproduced: true }, { type: 'cook', gate: 'verify-require-pass', intermittent: true }],
    ...Object.entries({
      'remaining occurrences': { collateral: ['comparison output\n{"pass":false,"own":{"before":3,"after":3}}\n', ''] },
      'no remaining occurrences': { collateral: ['{"pass":false,"own":{"before":3,"after":0}}\n', ''] },
      'import failure': { cells: [{ exit: 'import_failed' }] },
      'merge conflict': { conflicting: true, cells: [{ exit: 'import_failed', reason: 'import_failed: head conflicts with 12345678 in file' }] },
      'CI-only failure': { ci: ['lint'] },
    }).map(([reason, refuted]) => [`refuted head uses repro after ${reason}`, { pr, refuted, unreproduced: true }, { type: 'cook', gate: 'repro', intermittent: false, task: pr.url }]),
    ['tools ignore competing owners and product design history', { measurementPending: true, measuredOwner: engine, history: { accepted: true }, stopped, issue: null }, { type: 'tools_cook', repo: importer, path: 'lab/import-loop', gate: 'tools' }, { measured: false }],
    ['tools head goes to confirm', { pr }, { type: 'confirm_existing' }, { measured: false }],
    ['design reroute to the loop tools files in the tools lane', { history: { rerouted: { repo: importer, path: 'lab/import-loop', note: 'Decision: reroute static-site-importer/lab/import-loop' } } }, { type: 'tools_cook', repo: importer, path: 'lab/import-loop', record: 'reroute', reroute: { repo: importer, path: 'lab/import-loop', note: 'Decision: reroute static-site-importer/lab/import-loop', measured: undefined }, gate: 'tools' }],
    ['a tools-lane reroute record keeps cooking in the tools lane', { issue: { ...issue, repository: { name: importer }, body: `<!-- import-loop:reroute-scope ${JSON.stringify({ site: 'https://a.test/', from: issue.url, path: 'lab/import-loop' })} -->` } }, { type: 'tools_cook', repo: importer, path: 'lab/import-loop', record: 'track' }],
    ['a product reroute record stays in the product lane', { issue: { ...issue, repository: { name: importer }, body: `<!-- import-loop:reroute-scope ${JSON.stringify({ site: 'https://a.test/', from: issue.url })} -->` } }, { type: 'cook', repo: importer, path: undefined }],
  ]) await t.test(name, () => {
    const input = { owner_repo: importer, ...finding };
    const data = { ...facts, ...patch };
    const action = decide(input, data);
    assert.deepEqual(Object.fromEntries(Object.keys(expected).map((key) => [key, action[key]])), expected);
    assert.deepEqual(decide(input, data), action);
    if (action.held && data.pr) assert.deepEqual(headPlan(input, data, [data.pr], new Map(), true), { skipped: [] });
    if (data.pr && data.previous) {
      const measurement = headPlan(input, data, [data.pr], new Map([[data.pr.url, data.previous]]), true);
      assert.equal(measurement.measure, expected.type === 'wait' ? undefined : 'product');
      assert.deepEqual(measurement.skipped, expected.type === 'wait' ? [data.previous] : []);
    }
  });

  await t.test('a closed issue whose merged fix the measured base lacks awaits release', async (t) => {
    const clone = fs.mkdtempSync(path.join(os.tmpdir(), 'loop-release-'));
    t.after(() => fs.rmSync(clone, { recursive: true, force: true }));
    const git = (...argv) => execFileSync('git', ['-C', clone, '-c', 'user.name=loop', '-c', 'user.email=loop@example.test', '-c', 'commit.gpgsign=false', ...argv], { encoding: 'utf8' }).trim();
    git('init', '-q');
    git('commit', '-q', '--allow-empty', '-m', 'release');
    const release = git('rev-parse', 'HEAD');
    git('commit', '-q', '--allow-empty', '-m', 'merge fix');
    const merge = git('rev-parse', 'HEAD');
    git('commit', '-q', '--allow-empty', '-m', 'next release');
    const next = git('rev-parse', 'HEAD');
    assert.equal(containsCommit(clone, release, merge), false);
    assert.equal(containsCommit(clone, next, merge), true);
    const closed = { url: `https://github.com/Automattic/${client}/issues/2488`, repository: { name: client }, state: 'closed', number: 2488 };
    const fix = `https://github.com/Automattic/${client}/pull/2491`;
    const run = (...argv) => JSON.stringify(argv[0] === 'issue'
      ? { closedByPullRequestsReferences: [{ url: fix, repository: { name: client } }] }
      : { url: fix, state: 'MERGED', mergeCommit: { oid: merge }, mergedAt: '2026-12-06T06:28:34Z' });
    for (const [name, base, expected] of [
      ['release base without the merge: tracked, not reopened, not cooked', release, { type: 'wait', reason: 'awaiting release', record: 'awaiting_release', gate: undefined, task: undefined }],
      ['base containing the merge: reopens and cooks as before', next, { type: 'cook', record: 'reopen', gate: 'repro', task: closed.url }],
      ['trunk-measured repository containing the merge reopens', merge, { type: 'cook', record: 'reopen' }],
    ]) await t.test(name, () => {
      const measured = { ...bases, [client]: base };
      const pending = unreleasedFix(closed, measured, { [client]: clone }, { run });
      const action = decide({ owner_repo: client }, { ...facts, bases: measured, issue: closed, unreleased: pending ? { [closed.url]: pending } : {} });
      assert.deepEqual(Object.fromEntries(Object.keys(expected).map((key) => [key, action[key]])), expected);
      if (expected.record === 'awaiting_release') assert.deepEqual(action.awaiting_release, { pr: fix, repo: client, merge_commit: merge, merged_at: '2026-12-06T06:28:34Z', base: release });
    });
    await t.test('an open issue or an unmerged closing PR keeps the existing record', () => {
      assert.equal(unreleasedFix({ ...closed, state: 'open' }, { [client]: release }, { [client]: clone }, { run }), null);
      const unmerged = (...argv) => JSON.stringify(argv[0] === 'issue' ? { closedByPullRequestsReferences: [{ url: fix, repository: { name: client } }] } : { url: fix, state: 'CLOSED', mergeCommit: null });
      assert.equal(unreleasedFix(closed, { [client]: release }, { [client]: clone }, { run: unmerged }), null);
    });
  });

  await t.test('a merged tools change linking an excepted issue lifts the exception', async (t) => {
    const site = 'https://a.test/';
    const at = (minute, body) => ({ createdAt: `2026-12-05T09:${minute}:00Z`, body });
    const accepted = [
      at('01', `${DESIGN_NOTICE}\n${designScope({ site, instance: 'wf-a' })}\nDesign round 1 of 2.`),
      at('02', `${COOK_NOTE}wf-a-cook-i1-n0-a1 -->\nDecision: accept`),
      at('03', `${CAP_NOTICE}\nStopped.`),
    ];
    const failed = [...accepted.slice(0, 1), at('02', `${COOK_NOTE}wf-a-cook-i1-n0-a1 -->\nstopped`),
      at('03', `${DESIGN_NOTICE}\n${designScope({ site, instance: 'wf-b' })}\nDesign round 2 of 2.`), at('04', `${COOK_NOTE}wf-b-cook-i2-n0-a1 -->\nstopped`), at('05', `${COOK_NOTE}wf-b-cook-i3-n0-a1 -->\nstopped`)];
    const tools = (closes) => ({ url: 'https://github.com/Automattic/static-site-importer/pull/3600', mergedAt: '2026-12-05T10:00:00Z', closes });
    const linking = tools([{ url: issue.url, body: '' }]);
    const unrelated = tools([{ url: 'https://github.com/Automattic/static-site-importer/issues/3590', body: `Another check; see ${issue.url}.` }]);
    for (const [name, comments, pulls, expected] of [
      ['accepted, then a linking tools PR, reopens the design decision', accepted, [linking], { type: 'design', reason: 'a tools fix reopened the design decision', round: 2 }],
      ['accepted, then an unrelated tools PR, stays excepted', accepted, [unrelated], { type: 'except', reason: 'accepted by design round' }],
      ['accepted, then an old regressed-by comment of the loop, stays excepted', [...accepted, at('04', '<!-- import-loop:regressed-by -->\nRegressed.')], [], { type: 'except', reason: 'accepted by design round' }],
      ['failed rounds, then a linking tools PR, reopens the design decision', failed, [linking], { type: 'design', reason: 'a tools fix reopened the design decision', round: 3 }],
      ['failed rounds, then an unrelated tools PR, stays excepted', failed, [unrelated], { type: 'except', reason: '2 design rounds failed' }],
    ]) await t.test(name, () => {
      const history = cookHistory(withPullRequestNotes(comments, [], [], toolsFixNotes(issue.url, pulls)), site);
      const action = decide({ owner_repo: engine }, { ...facts, history });
      assert.deepEqual(Object.fromEntries(Object.keys(expected).map((key) => [key, action[key]])), expected);
    });
  });

  await t.test('retained Cook and confirm facts feed the same rules', (t) => {
    const runs = fs.mkdtempSync(path.join(os.tmpdir(), 'loop-history-'));
    t.after(() => fs.rmSync(runs, { recursive: true, force: true }));
    const chain = path.join(runs, 'site');
    const board = `${chain}-scoreboard.jsonl`;
    fs.writeFileSync(board, JSON.stringify({ iteration: 1, at: '2026-01-01', cooks: [{ issue: issue.url, signature: 'x', terminal: 'no_change' }] }) + '\n');
    const pass = `${chain}-p1`;
    fs.mkdirSync(`${pass}-triage`);
    fs.writeFileSync(`${pass}-triage/triage.json`, JSON.stringify({ bases, tracked: [{ signature: 'x', issue_url: issue.url }] }));
    fs.writeFileSync(`${pass}-triage/decision-evidence.json`, JSON.stringify({ x: evidence }));
    fs.mkdirSync(`${pass}-confirm/uncooked`, { recursive: true });
    fs.writeFileSync(`${pass}-confirm/uncooked/confirm.json`, JSON.stringify({ refuted: [{ pr: pr.url, head: pr.headRefOid, cells: [{ signature: 'x' }] }] }));
    const outcome = cookOutcomes(runs, board, 2).get(issue.url);
    const decision = (extra) => decide({ owner_repo: engine }, { ...facts, ...extra }).type;
    assert.equal(decision(stoppedCook(outcome, [{ body: '<!-- import-loop:regressed-by -->', createdAt: '2026-01-02' }])), 'design');
    assert.equal(decision(stoppedCook(outcome, [{ body: 'Try a smaller fix.', createdAt: '2026-01-02' }])), 'cook');
    assert.equal(decision(stoppedCook(outcome, [{ body: 'Decision: hold https://a.test/', createdAt: '2026-01-02' }])), 'design');
    assert.equal(decision(stoppedCook(outcome, [{ body: 'Decision: release https://a.test/', createdAt: '2026-01-02' }])), 'cook');
    assert.equal(decision(stoppedCook(outcome, toolsFixNotes(issue.url, [{ url: 'https://github.com/Automattic/static-site-importer/pull/9', mergedAt: '2026-01-02', closes: [{ url: issue.url, body: '' }] }]))), 'cook');
    const previous = previousRefutations(pass).get('x').get(pr.url);
    assert.equal(decision({ pr, previous }), 'wait');
  });
});

test('a capture-only finding cooks in its capture owner or the tools lane, never in a product repository', () => {
  const capture = { stage: 'capture', check: 'source_device_documents', owner_repo: client };
  const named = `https://github.com/Automattic/${client}/issues/1095`;
  const clientIssue = { url: `https://github.com/Automattic/${client}/issues/7`, repository: { name: client }, state: 'open' };
  for (const [name, patch, expected, finding = capture] of [
    ['a product issue carrying its signature files an owner record', {}, { type: 'cook', repo: client, record: 'file', reroute: null, task: undefined }],
    ['an owner record already tracked is used', { byRepo: { [client]: clientIssue } }, { type: 'cook', repo: client, record: 'track', task: clientIssue.url }],
    ['stylesheet provenance does not move it', { measuredOwner: importer }, { type: 'cook', repo: client }],
    ['a design reroute to a product repository is ignored', { history: { rerouted: { repo: importer, note: 'Decision: reroute static-site-importer' } } }, { type: 'cook', repo: client, record: 'file' }],
    ['a decision naming the owner issue moves the record there', { history: { rerouted: { repo: client, issue: named, note: `Decision: reroute Automattic/${client}#1095` } } }, { type: 'cook', repo: client, record: 'reroute', reroute: { repo: client, note: `Decision: reroute Automattic/${client}#1095`, measured: undefined, issue: named } }],
    ['the check can still be rerouted to the tools lane', { history: { rerouted: { repo: importer, path: 'lab/import-loop', note: 'Decision: reroute static-site-importer/lab/import-loop' } } }, { type: 'tools_cook', repo: importer, path: 'lab/import-loop' }],
    ['an unmeasured capture check stays in the tools lane', { issue: null }, { type: 'tools_cook', repo: importer }, { ...capture, measured: false }],
    ['a materialization finding still follows its product issue', {}, { type: 'cook', repo: engine, record: 'track' }, { stage: 'materialization', owner_repo: engine }],
  ]) {
    const action = decide(finding, { ...facts, ...patch });
    assert.deepEqual(Object.fromEntries(Object.keys(expected).map((key) => [key, action[key]])), expected, name);
  }
});

// SSI#4229: an ordinary Cook that found the defect elsewhere, or the check
// wrong, was never read, so a later design round repeated its work.
test('an ordinary Cook\'s reroute or check-wrong counts for its own site, and a return becomes a design round', async (t) => {
  const site = 'https://a.test/', other = 'https://b.test/';
  const at = (minute, body, extra) => ({ createdAt: `2026-12-20T09:${minute}:00Z`, body, ...extra });
  const note = (minute, summary, scope = {}) => at(minute, loopCookNote(`wf-o-cook-i1-n${minute}-a1`, summary, { site, instance: 'wf-o', ...scope }));
  const design = (minute, instance = 'wf-d') => at(minute, `${DESIGN_NOTICE}\n${designScope({ site, instance })}\nDesign round.`);
  const reroute = `Decision: reroute ${importer}\nThe importer drops the attribute.`;
  const back = `Decision: reroute ${engine}\nThe engine emits it.`;
  const url = (repo, n) => `https://github.com/Automattic/${repo}/issues/${n}`;
  const record = (repo, n, from) => ({ url: url(repo, n), number: n, repository: { name: repo }, state: 'open', body: from ? `${rerouteScope({ site, from })}\n## Rerouted` : '' });
  const rerouted = record(importer, 9, url(engine, 1));
  const toolsFix = toolsFixNotes(url(engine, 1), [{ url: 'https://github.com/Automattic/static-site-importer/pull/8', mergedAt: '2026-12-20T09:05:00Z', commit: 'fix', closes: [{ url: url(engine, 1), body: '' }] }]);
  const moved = { type: 'cook', repo: importer, record: 'reroute' };
  const stays = { type: 'cook', repo: engine, record: 'track' };
  for (const [name, comments, expected, failed, patch = {}] of [
    ['reroute moves the finding', [note('01', reroute)], moved, 0],
    ['check-wrong moves it to the tools lane', [note('01', 'Decision: check-wrong\nThe output is correct.')], { type: 'tools_cook', repo: importer, path: 'lab/import-loop', record: 'reroute' }, 0],
    ['another site\'s reroute is ignored and is no failed Cook', [note('01', reroute, { site: other })], stays, 0],
    ['a note without a site keeps its meaning', [at('01', loopCookNote('wf-o-cook-i1-n0-a1', reroute))], stays, 1],
    ['a Homeboy note keeps its meaning', [at('01', `${COOK_NOTE}wf-o-cook-i1-n0-a1 -->\n${reroute}`)], stays, 1],
    ['accept is not an ordinary Cook\'s to make', [note('01', 'Decision: accept\nNo sound fix exists.')], stays, 1],
    ['no decision is a failed Cook', [note('01', 'Stopped.')], stays, 1],
    ['a rework\'s decision takes back the Cook its rework note counted', [at('01', `${REWORK_NOTE}\nPass 2 on ${site} refuted x.`), { ...note('02', reroute), via: 'pull_request' }], moved, 0],
    ['guidance resets it', [note('01', reroute), at('02', 'Fix it here.')], stays, 0],
    ['a tools fix clears it', [note('01', reroute), ...toolsFix], stays, 0],
    ['a decision made with tools older than the fix is not honoured', [...toolsFix, note('06', reroute, { instance: 'wf-old' })], stays, 0],
    ['a decision made with the fixed tools is honoured', [...toolsFix, note('06', reroute)], moved, 0],
    ['a return to the repository it came from is a design round', [note('01', back)], { type: 'design', repo: importer, record: 'track', round: 1 }, 0, { issue: rerouted }],
    ['a return over two moves is a design round', [note('01', back)], { type: 'design', repo: client, record: 'track', round: 1 }, 0, { issue: record(client, 5, rerouted.url), byRepo: { [importer]: rerouted, [engine]: record(engine, 1) } }],
    ['a return from an issue that only tracks it is a design round', [at('01', `${REROUTE_NOTICE}\n${rerouteScope({ site, from: url(engine, 1), signature: 'x' })}\nTracked here.`), note('02', back)], { type: 'design', repo: importer, record: 'track' }, 0, { issue: record(importer, 9) }],
    ['another site\'s move is no return', [at('01', `${REROUTE_NOTICE}\n${rerouteScope({ site: other, from: url(engine, 1), signature: 'x' })}\nTracked here.`), note('02', back)], { type: 'cook', repo: engine, record: 'reroute' }, 0, { issue: record(importer, 9) }],
    ['a decision the record cannot follow is a design round', [note('01', 'Decision: reroute nowhere')], { type: 'design', repo: engine, record: 'track' }, 0],
    ['a design round replaces the ordinary decision', [note('01', back), design('02'), at('03', loopCookNote('wf-d-cook-i2-n0-a1', 'Decision: narrow\nPart of it.', { site, instance: 'wf-d' }))], { type: 'cook', repo: importer, record: 'track' }, 1, { issue: rerouted }],
    ['a design round may still send it back', [design('02'), at('03', loopCookNote('wf-d-cook-i2-n0-a1', back, { site, instance: 'wf-d' }))], { type: 'cook', repo: engine, record: 'reroute' }, 1, { issue: rerouted }],
    ['a return after the last design round is an exception', [design('01'), at('02', loopCookNote('wf-d-cook-i1-n0-a1', 'Decision: narrow', { site, instance: 'wf-d' })), design('02', 'wf-e'), at('03', loopCookNote('wf-e-cook-i2-n0-a1', 'Decision: narrow', { site, instance: 'wf-e' })), note('04', back)], { type: 'except', repo: importer }, 1, { issue: rerouted }],
  ]) await t.test(name, () => {
    const history = cookHistory(comments, site, (instance) => instance !== 'wf-old');
    assert.equal(history.failed, failed);
    assert.equal(history.accepted, false);
    const action = decide({ owner_repo: engine }, { ...facts, history, ...patch });
    assert.deepEqual(Object.fromEntries(Object.keys(expected).map((key) => [key, action[key]])), expected);
  });
});
