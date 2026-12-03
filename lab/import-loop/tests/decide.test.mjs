import assert from 'node:assert/strict';
import test from 'node:test';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { decide, headPlan } from '../decide.mjs';
import { cookOutcomes, stoppedCook, previousRefutations } from '../triage-history.mjs';

const engine = 'blocks-engine';
const importer = 'static-site-importer';
const client = 'data-liberation-agent';
const issue = { url: `https://github.com/Automattic/${engine}/issues/1`, repository: { name: engine }, state: 'open' };
const pr = { url: `https://github.com/Automattic/${engine}/pull/2`, headRefOid: 'a' };
const bases = { [engine]: 'base', [importer]: 'release' };
const evidence = { bases, measuredOwner: null, attribution: null };
const stopped = { terminal: 'no_change', ...evidence };
const facts = { repos: [engine, importer, client], bases, issue, history: { failed: 0, designs: 0 }, cookCap: 2, designRounds: 2 };

test('triage precedence and what re-arms a Cook', async (t) => {
  for (const [name, patch, expected, finding = {}] of [
    ['archive replay uses the recorded destination without changing measured ownership', { recordedRepo: engine, measuredOwner: importer, stopped: { ...stopped, measuredOwner: importer } }, { type: 'design', repo: engine }],
    ['measured owner outranks bisect and design', { measuredOwner: importer, bisect: { repo: client }, history: { rerouted: { repo: client } } }, { type: 'cook', repo: importer }],
    ['bisect outranks an existing record', { bisect: { repo: client, note: 'culprit' } }, { type: 'cook', repo: client, record: 'reroute', reroute: { repo: client, note: 'culprit', measured: undefined } }],
    ['a matched record in the stronger owner avoids duplicate filing', { measuredOwner: importer, byRepo: { [importer]: { ...issue, repository: { name: importer } } } }, { type: 'cook', repo: importer, record: 'track', reroute: null }],
    ['existing issue owns the default repair', {}, { type: 'cook', repo: engine }],
    ['design redirects the existing record absent stronger evidence', { history: { rerouted: { repo: client } } }, { type: 'cook', repo: client }],
    ['declared owner without a record', { issue: null }, { type: 'cook', repo: importer }],
    ['unknown repository', { issue: null }, { type: 'wait', reason: 'no repository config' }, { owner_repo: 'unknown' }],
    ['closed record reopens', { issue: { ...issue, state: 'closed' } }, { type: 'cook', record: 'reopen' }],
    ['predicate gap', { predicateGap: true }, { type: 'wait', reason: 'predicate gap' }],
    ['product waits during tools repair', { repairTools: true }, { type: 'wait', reason: 'measurement repair pending', deferred: true }],
    ['unchanged refutation waits even when history wants design', { pr, previous: { pr: pr.url, head: 'a', bases }, stopped }, { type: 'wait', reason: 'refuted at unchanged head and bases' }],
    ['changed head is confirmed', { pr: { ...pr, headRefOid: 'b' }, previous: { pr: pr.url, head: 'a', bases } }, { type: 'confirm_existing', pr: pr.url }],
    ['changed base measures again', { pr, previous: { pr: pr.url, head: 'a', bases: { ...bases, [importer]: 'old' } } }, { type: 'confirm_existing' }],
    ['accepted exception', { history: { accepted: true }, pr, refuted: {} }, { type: 'except', reason: 'accepted by design round' }],
    ['failed rounds exhaust design budget', { history: { failed: 2, designs: 2 } }, { type: 'except', reason: '2 design rounds failed' }],
    ['linked healthy head before dispatch', { pr }, { type: 'confirm_existing', pr: pr.url }],
    ['duplicate issue waits', { alreadyScheduled: true }, { type: 'wait', reason: 'issue already scheduled' }],
    ['dispatch budget defers design too', { budgetSpent: true, stopped }, { type: 'wait', deferred: true }],
    ['no change needs design below the cap', { stopped }, { type: 'design', round: 1 }],
    ['decline needs design even on a refuted branch', { pr, refuted: {}, stopped: { ...stopped, terminal: 'agent_declined' } }, { type: 'design', task: pr.url }],
    ['same attribution is not new', { bisect: { repo: engine, commit: 'a' }, stopped: { ...stopped, attribution: { repo: engine, commit: 'a' } } }, { type: 'design' }],
    ['new bisect re-arms even with same owner', { bisect: { repo: engine, commit: 'b' }, stopped }, { type: 'cook' }],
    ['disappearing bisect is not new attribution', { stopped: { ...stopped, attribution: { repo: engine, commit: 'a' } } }, { type: 'design' }],
    ['new guidance re-arms', { stopped, guidanceAfterStop: true }, { type: 'cook' }],
    ['changed base re-arms', { stopped: { ...stopped, bases: { ...bases, [engine]: 'old' } } }, { type: 'cook' }],
    ['changed provenance re-arms even with same issue', { stopped, measuredOwner: engine }, { type: 'cook' }],
    ['cap still opens design for other failures', { history: { failed: 2, designs: 1 } }, { type: 'design', round: 2 }],
    ['intermittent finding verifies instead of reproducing', { unreproduced: true }, { type: 'cook', gate: 'verify' }],
    ['tools ignore competing owners and product design history', { repairTools: true, measuredOwner: engine, history: { accepted: true }, stopped, issue: null }, { type: 'tools_cook', repo: importer, path: 'lab/import-loop', gate: 'tools' }, { measured: false }],
    ['tools head goes to confirm', { pr }, { type: 'confirm_existing' }, { measured: false }],
  ]) await t.test(name, () => {
    const input = { owner_repo: importer, ...finding };
    const data = { ...facts, ...patch };
    const action = decide(input, data);
    assert.deepEqual(Object.fromEntries(Object.keys(expected).map((key) => [key, action[key]])), expected);
    assert.deepEqual(decide(input, data), action);
    if (data.pr && data.previous) {
      const measurement = headPlan(input, data, [data.pr], new Map([[data.pr.url, data.previous]]), true);
      assert.equal(measurement.measure, expected.type === 'wait' ? undefined : 'product');
      assert.deepEqual(measurement.skipped, expected.type === 'wait' ? [data.previous] : []);
    }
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
    const previous = previousRefutations(pass).get('x').get(pr.url);
    assert.equal(decision({ pr, previous }), 'wait');
  });
});
