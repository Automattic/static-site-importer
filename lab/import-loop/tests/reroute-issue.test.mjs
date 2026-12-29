// SSI#3682: findings sharing one root cause in another repository each
// Cooked a reroute and filed their own issue. A reroute decision can name an
// existing issue, and repository-only reroutes giving the same cause in one
// pass file one issue.
import assert from 'node:assert/strict';
import test from 'node:test';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { decide, destination } from '../decide.mjs';
import { cookHistory, loopCookNote, rerouteOf, rerouteCause, unreleasedFix, COOK_NOTE, DESIGN_NOTICE, REROUTE_NOTICE, designScope } from '../lib.mjs';
import { issueEffects, rerouteSearchGuidance } from '../triage-issues.mjs';

const here = path.join(path.dirname(fileURLToPath(import.meta.url)), '..');
const repos = JSON.parse(fs.readFileSync(path.join(here, 'repos.json'), 'utf8'));
const site = 'https://a.test/';
const engineIssue = (n) => ({ url: `https://github.com/Automattic/blocks-engine/issues/${n}`, number: n, repository: { name: 'blocks-engine' }, state: 'open' });
const named = 'https://github.com/Automattic/static-site-importer/issues/3680';
const finding = (signature, stage = 'materialization') => ({ signature, stage, check: 'visual_parity', subject: 'stylesheets', measured: false, occurrences: [{ route: '/', width: 1440, evidence: { failures: ['inert stylesheet'] } }] });

test('rerouteOf reads a repository or an existing issue from a decision', () => {
  for (const [decision, expected] of [
    ['Decision: reroute static-site-importer — the importer drops the scripts.', { repo: 'static-site-importer' }],
    ['Decision: reroute Automattic/static-site-importer#3680 — the importer drops the scripts.', { repo: 'static-site-importer', issue: named }],
    ['Decision: reroute `Automattic/static-site-importer#3680`.', { repo: 'static-site-importer', issue: named }],
    [`Decision: reroute ${named} — same cause.`, { repo: 'static-site-importer', issue: named }],
    [`Decision: reroute to <${named}>.`, { repo: 'static-site-importer', issue: named }],
    ['Decision: reroute static-site-importer#3680.', { repo: 'static-site-importer' }],
    ['Decision: reroute lab/import-loop.', { repo: 'static-site-importer', path: 'lab/import-loop' }],
    ['Decision this round: reroute, no patch', null],
  ]) assert.deepEqual(rerouteOf(decision), expected, decision);
});

test('rerouteCause reads the first sentence after the target', () => {
  for (const [a, b, same] of [
    ['Decision: reroute static-site-importer — The importer drops the device-selection scripts. More detail.', 'Decision: reroute `Automattic/static-site-importer`: the importer drops the device-selection scripts!', true],
    ['Decision: reroute static-site-importer — the importer drops the scripts.', 'Decision: reroute static-site-importer — the capture omits the font.', false],
    ['Decision: reroute static-site-importer', 'Decision: reroute static-site-importer.', true],
  ]) assert.equal(rerouteCause(a) === rerouteCause(b), same, `${a} | ${b}`);
  assert.equal(rerouteCause('Decision: reroute static-site-importer'), '');
});

test('a design decision naming an issue routes the record there', () => {
  const note = (body) => ({ body: `${COOK_NOTE}wf-a-cook-i1-n0-a1 -->\n**Summary:** ${body}` });
  const design = { body: `${DESIGN_NOTICE}\n${designScope({ site, instance: 'wf-a' })}\nDesign round 1.` };
  const facts = (decision) => ({ repos: Object.keys(repos), issue: engineIssue(6975), history: cookHistory([design, note(decision)], site) });
  for (const [name, decision, expected] of [
    ['an issue in another repository', 'Decision: reroute Automattic/static-site-importer#3680 — the importer drops the scripts.', { record: 'reroute', issue: named }],
    ['an issue in the same repository', 'Decision: reroute Automattic/blocks-engine#7000 — same cause.', { record: 'reroute', issue: 'https://github.com/Automattic/blocks-engine/issues/7000' }],
    ['the record itself', 'Decision: reroute Automattic/blocks-engine#6975 — same cause.', { record: 'track' }],
    ['a repository only', 'Decision: reroute static-site-importer — the importer drops the scripts.', { record: 'reroute', issue: undefined }],
  ]) {
    const route = destination({ ...finding('s1'), measured: true }, facts(decision));
    assert.equal(route.record, expected.record, name);
    assert.equal(route.reroute?.issue, expected.issue, name);
  }
});

// The reroute effect against a fake gh: records every call it makes.
function effects(issues = {}, unreleased = undefined) {
  const calls = [];
  let next = 9000;
  const run = (...argv) => {
    calls.push(argv);
    if (argv[0] === 'issue' && argv[1] === 'view') {
      if (!issues[argv[2]]) throw new Error('not found');
      return JSON.stringify({ url: argv[2], number: Number(argv[2].split('/').pop()), comments: [], ...issues[argv[2]] });
    }
    if (argv[0] === 'issue' && argv[1] === 'create') return `https://github.com/${argv[3]}/issues/${next++}\n`;
    return '';
  };
  const work = fs.mkdtempSync(path.join(os.tmpdir(), 'reroute-'));
  const { reroute, servedBy } = issueEffects({ here, args: { work }, result: { url: site }, repos, dryRun: false, log: () => {}, disclosure: 'AI disclosure: test.', allowlist: ['loop-bot'], unreleased, run });
  return { reroute, servedBy, calls, created: () => calls.filter(([a, b]) => a === 'issue' && b === 'create'), comments: () => calls.filter(([a, b]) => a === 'issue' && b === 'comment') };
}
const trusted = { state: 'OPEN', author: { login: 'loop-bot' } };

test('a reroute naming an issue tracks it there, else files as before', () => {
  const decision = 'Decision: reroute Automattic/static-site-importer#3680 — the importer drops the scripts.';
  for (const [name, issues, target, expected] of [
    ['open, trusted, loop-owned: tracks it', { [named]: trusted }, named, { issue_url: named, filed: false, tracks_existing: true, created: 0, comments: 2 }],
    ['closed: files a new issue', { [named]: { ...trusted, state: 'CLOSED' } }, named, { filed: true, created: 1, comments: 1 }],
    ['untrusted author: files a new issue', { [named]: { ...trusted, author: { login: 'stranger' } } }, named, { filed: true, created: 1, comments: 1 }],
    ['missing: files a new issue', {}, named, { filed: true, created: 1, comments: 1 }],
    ['outside the loop repositories: files a new issue', { 'https://github.com/Other/static-site-importer/issues/1': trusted }, 'https://github.com/Other/static-site-importer/issues/1', { filed: true, created: 1, comments: 1 }],
    ['already tracked for this site: posts nothing again', { [named]: { ...trusted, comments: [{ body: `${REROUTE_NOTICE}\n<!-- import-loop:reroute-scope ${JSON.stringify({ site, from: engineIssue(6975).url, signature: 's1' })} -->` }] } }, named, { issue_url: named, filed: false, tracks_existing: true, created: 0, comments: 0 }],
  ]) {
    const fake = effects(issues);
    const entry = fake.reroute(finding('s1'), engineIssue(6975), { repo: 'static-site-importer', note: decision, issue: target });
    assert.equal(entry.status, 'tracked', name);
    assert.equal(entry.filed, expected.filed, name);
    assert.equal(entry.rerouted_from, engineIssue(6975).url, name);
    if (expected.issue_url) assert.equal(entry.issue_url, expected.issue_url, name);
    if (expected.tracks_existing) assert.equal(entry.tracks_existing, true, name);
    assert.equal(fake.created().length, expected.created, name);
    assert.equal(fake.comments().length, expected.comments, name);
  }
  // The tracking note on the named issue is the loop's notice, scoped to the site and finding.
  const fake = effects({ [named]: trusted });
  fake.reroute(finding('s1'), engineIssue(6975), { repo: 'static-site-importer', note: decision, issue: named });
  const [onTarget, onOriginal] = fake.comments();
  assert.equal(onTarget[2], named);
  assert.ok(onTarget[4].startsWith(REROUTE_NOTICE));
  assert.ok(onTarget[4].includes(`"site":"${site}"`) && onTarget[4].includes('"signature":"s1"'));
  assert.equal(onOriginal[2], engineIssue(6975).url);
  assert.ok(onOriginal[4].startsWith(REROUTE_NOTICE) && onOriginal[4].includes(named));
});

test('repository-only reroutes in one pass file one issue per target, stage and cause', () => {
  const scripts = 'Decision: reroute static-site-importer — the importer drops the device-selection scripts.';
  const scriptsAgain = 'Decision: reroute `Automattic/static-site-importer`: The importer drops the device-selection scripts. Every stylesheet stays inert.';
  for (const [name, reroutes, filed] of [
    ['same repository and cause: one issue', [['s1', 6975, { repo: 'static-site-importer', note: scripts }], ['s2', 6264, { repo: 'static-site-importer', note: scriptsAgain }]], 1],
    ['different cause: two issues', [['s1', 6975, { repo: 'static-site-importer', note: scripts }], ['s2', 6264, { repo: 'static-site-importer', note: 'Decision: reroute static-site-importer — the importer drops the fonts.' }]], 2],
    ['different repository: two issues', [['s1', 6975, { repo: 'static-site-importer', note: scripts }], ['s2', 6264, { repo: 'data-liberation-agent', note: 'Decision: reroute data-liberation-agent — the importer drops the device-selection scripts.' }]], 2],
    ['different stage: two issues', [['s1', 6975, { repo: 'static-site-importer', note: scripts }], ['s2', 6264, { repo: 'static-site-importer', note: scripts }, 'capture']], 2],
    ['measured reroutes keep their own issues', [['s1', 6975, { repo: 'static-site-importer', note: 'The route\'s stylesheet provenance assigns this finding to static-site-importer.', measured: true }], ['s2', 6264, { repo: 'static-site-importer', note: 'The route\'s stylesheet provenance assigns this finding to static-site-importer.', measured: true }]], 2],
    ['no cause given: two issues', [['s1', 6975, { repo: 'static-site-importer', note: 'Decision: reroute static-site-importer' }], ['s2', 6264, { repo: 'static-site-importer', note: 'Decision: reroute static-site-importer' }]], 2],
  ]) {
    const fake = effects();
    const entries = reroutes.map(([signature, n, target, stage]) => fake.reroute(finding(signature, stage), engineIssue(n), target));
    assert.equal(fake.created().length, filed, name);
    assert.equal(new Set(entries.map((entry) => entry.issue_url)).size, filed, name);
    if (filed === 1) {
      assert.deepEqual(entries.map((entry) => [entry.filed, Boolean(entry.tracks_existing), entry.rerouted_from]), [[true, false, engineIssue(6975).url], [false, true, engineIssue(6264).url]], name);
      // The second finding is tracked on the filed issue, with a notice on its original.
      assert.ok(fake.comments().some(([, , url, , body]) => url === entries[0].issue_url && body.includes('"signature":"s2"')), name);
      assert.ok(fake.comments().some(([, , url, , body]) => url === engineIssue(6264).url && body.startsWith(REROUTE_NOTICE)), name);
    }
  }
});

test('the design prompt asks the Cook to name an existing issue with the same cause', () => {
  const guidance = rerouteSearchGuidance(repos);
  for (const text of ['search the target repository\'s open issues for the same cause', 'other reroutes filed in this pass', '`owner/repo#N`', 'Automattic/static-site-importer']) assert.ok(guidance.includes(text), text);
  assert.deepEqual(rerouteOf(guidance.match(/`(Decision: reroute [^`]+)`/)[1]), { repo: 'blocks-engine', issue: 'https://github.com/Automattic/blocks-engine/issues/123' });
});

// SSI#4329: a decision naming an issue that was fixed since filed a new issue
// in the named repository instead of cooking the finding at its owner again.
test('a reroute to an issue completed after the decision is served: its owner cooks the finding again', async (t) => {
  const bakery = 'https://example-bakery.test/';
  const at = (minute, body) => ({ createdAt: `2026-12-24T15:${minute}:00Z`, body });
  const cook = (minute, instance, summary) => at(minute, loopCookNote(`${instance}-cook-i1-n0-a1`, summary, { site: bakery, instance }));
  const byIssue = 'Decision: reroute Automattic/static-site-importer#3680 — it blocks every fix here.';
  const byRepository = 'Decision: reroute static-site-importer — the importer drops the scripts.';
  const failed = cook('01', 'wf-a', 'Stopped.');
  const ordinary = [failed, cook('10', 'wf-b', byIssue)];
  const round = [failed, cook('02', 'wf-b', 'Stopped.'), at('05', `${DESIGN_NOTICE}\n${designScope({ site: bakery, instance: 'wf-d' })}\nDesign round 1 of 2.`), cook('10', 'wf-d', byIssue)];
  const toolsRecord = { url: 'https://github.com/Automattic/static-site-importer/issues/3700', number: 3700, repository: { name: 'static-site-importer' }, state: 'open',
    body: `<!-- import-loop:reroute-scope ${JSON.stringify({ site: bakery, from: engineIssue(6975).url, path: 'lab/import-loop' })} -->` };
  const checkRight = [cook('10', 'wf-t', 'Decision: check-right reroute Automattic/static-site-importer#3680 — the occurrences are real.')];
  const fix = { url: 'https://github.com/Automattic/static-site-importer/pull/3681', repository: { name: 'static-site-importer' } };
  const closed = (stateReason, minute) => ({ ...trusted, state: 'CLOSED', stateReason, closedAt: `2026-12-24T15:${minute}:00Z`, closedByPullRequestsReferences: [fix] });
  const completed = closed('COMPLETED', '24');
  const owner = { type: 'cook', repo: 'blocks-engine', record: 'track', reroute: null, task: engineIssue(6975).url };
  const waits = { type: 'wait', reason: 'awaiting release', repo: 'blocks-engine', record: 'awaiting_release', reroute: null };
  const moves = { type: 'cook', repo: 'static-site-importer', record: 'reroute' };
  for (const [name, comments, issue, expected, counted, { released = true, record = engineIssue(6975) } = {}] of [
    ['completed after the decision: the owner cooks it', ordinary, completed, owner, { failed: 1, designs: 0 }],
    ['completed after a design round\'s decision: the round is not spent', round, completed, owner, { failed: 0, designs: 0 }],
    ['a later failed Cook counts from there', [...round, cook('30', 'wf-e', 'Stopped.')], completed, owner, { failed: 1, designs: 0 }],
    ['completed, not released: waits', ordinary, completed, waits, { failed: 1, designs: 0 }, { released: false }],
    ['completed, not released, after a design round: waits', round, completed, waits, { failed: 0, designs: 0 }, { released: false }],
    ['completed after a tools Cook\'s check-right: back to the issue the tools record came from', checkRight, completed, { type: 'cook', repo: 'blocks-engine', record: 'reroute' }, { failed: 1, designs: 0 }, { record: toolsRecord }],
    ['completed, not released, after check-right: waits', checkRight, completed, { type: 'wait', record: 'awaiting_release' }, { failed: 1, designs: 0 }, { record: toolsRecord, released: false }],
    ['closed as not planned: moves as before', ordinary, closed('NOT_PLANNED', '24'), moves, { failed: 1, designs: 0 }],
    ['closed when the decision was written: moves as before', ordinary, closed('COMPLETED', '09'), moves, { failed: 1, designs: 0 }],
    ['a design round\'s unserved decision still counts', round, closed('NOT_PLANNED', '24'), moves, { failed: 1, designs: 1 }],
    ['an issue that cannot be read: moves as before', ordinary, null, moves, { failed: 1, designs: 0 }],
    ['an untrusted issue: moves as before', ordinary, { ...completed, author: { login: 'stranger' } }, moves, { failed: 1, designs: 0 }],
    ['a repository only: moves as before', [failed, cook('10', 'wf-b', byRepository)], completed, moves, { failed: 1, designs: 0 }],
  ]) await t.test(name, () => {
    const bases = { 'static-site-importer': 'release' };
    const run = () => JSON.stringify({ url: fix.url, state: 'MERGED', mergeCommit: { oid: 'merge' }, mergedAt: completed.closedAt });
    const fake = effects(issue ? { [named]: issue } : {}, (read) => unreleasedFix(read, bases, bases, { run, contains: () => released }));
    const history = cookHistory(comments, bakery, null, fake.servedBy);
    assert.deepEqual({ failed: history.failed, designs: history.designs }, counted);
    const action = decide({ ...finding('s1'), measured: true, owner_repo: 'blocks-engine' }, { repos: Object.keys(repos), bases, issue: record, history, cookCap: 2, designRounds: 2 });
    assert.deepEqual(Object.fromEntries(Object.keys(expected).map((key) => [key, action[key]])), expected);
    if (record === toolsRecord && released) assert.equal(action.reroute.issue, engineIssue(6975).url);
    if (!released) assert.equal(action.awaiting_release.pr, fix.url);
    // Another finding whose Cook named the same issue does not read it again.
    cookHistory(comments, bakery, null, fake.servedBy);
    assert.equal(fake.calls.length, history.rerouted.issue ? 1 : 0);
  });
});
