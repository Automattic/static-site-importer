// SSI#3688: a design round that found the import's output correct and the
// check wrong could only report `Decision: accept`, leaving a permanent
// exception nobody fixed. `Decision: check-wrong` routes the finding to the
// tools lane through the existing reroute path, and a merged tools fix
// linking the original lifts it.
import assert from 'node:assert/strict';
import test from 'node:test';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { decide, TOOLS_LANE } from '../decide.mjs';
import { checkWrong, cookHistory, designScope, rerouteCause, rerouteOf, toolsFixNotes, withPullRequestNotes, CAP_NOTICE, COOK_NOTE, DESIGN_NOTICE, REROUTE_NOTICE } from '../lib.mjs';
import { cookChoices, designChoices, issueEffects } from '../triage-issues.mjs';

const here = path.join(path.dirname(fileURLToPath(import.meta.url)), '..');
const repos = JSON.parse(fs.readFileSync(path.join(here, 'repos.json'), 'utf8'));
const site = 'https://a.test/';
const original = { url: 'https://github.com/Automattic/blocks-engine/issues/7119', number: 7119, repository: { name: 'blocks-engine' }, state: 'open' };
const finding = { signature: 'aaaaaaaaaaaa', stage: 'materialization', check: 'authoring_parity', subject: 'title landmark', owner_repo: 'blocks-engine', measured: true, occurrences: [{ route: '/terms/', width: 1440, evidence: { failures: ['title landmark mismatch'] } }] };
const checkWrongNote = 'Decision: check-wrong — the source names this page "Terms-Conditions" in its document title, so the title landmark mismatch is correct output. The check should compare against the source document title; measured on /terms/ at 1440.';
const at = (minute, body) => ({ createdAt: `2026-12-05T09:${minute}:00Z`, body });
const designRound = (decision) => [
  at('01', `${DESIGN_NOTICE}\n${designScope({ site, instance: 'wf-a' })}\nDesign round 1 of 2.`),
  at('02', `${COOK_NOTE}wf-a-cook-i1-n0-a1 -->\n**Summary:** ${decision}`),
];
const facts = (history) => ({ repos: Object.keys(repos), bases: {}, issue: original, history, cookCap: 2, designRounds: 2 });
const pick = (action, expected) => Object.fromEntries(Object.keys(expected).map((key) => [key, action[key]]));

test('rerouteOf reads check-wrong as a tools-lane reroute', () => {
  for (const [decision, expected] of [
    ['Decision: check-wrong', { ...TOOLS_LANE }],
    [checkWrongNote, { ...TOOLS_LANE }],
    ['**Summary:** Decision: `check-wrong`. The output is right.', { ...TOOLS_LANE }],
    ['Decision: accept — no sound fix exists.', null],
    ['Decision: accept — the check should accept this instead.', null],
    ['Decision: reroute static-site-importer — the check-wrong case is elsewhere.', { repo: 'static-site-importer' }],
    ['The check is wrong, no decision line.', null],
  ]) {
    assert.deepEqual(rerouteOf(decision), expected, decision);
    assert.equal(checkWrong(decision), Boolean(expected?.path), decision);
  }
  // Its cause is the reason after the decision, like a reroute's.
  assert.equal(rerouteCause(checkWrongNote), 'the source names this page terms conditions in its document title so the title landmark mismatch is correct output');
  assert.equal(rerouteCause('Decision: check-wrong'), '');
});

test('a design round deciding check-wrong routes to the tools lane; accept still excepts', async (t) => {
  for (const [name, comments, expected] of [
    ['check-wrong files a tools issue for the site and cooks the check fix there', designRound(checkWrongNote), { type: 'tools_cook', gate: 'tools', repo: TOOLS_LANE.repo, path: TOOLS_LANE.path, record: 'reroute' }],
    ['accept stays an exception', [...designRound('Decision: accept — no sound fix exists.'), at('03', `${CAP_NOTICE}\nStopped: exception to ${site}'s import.`)], { type: 'except', reason: 'accepted by design round', record: 'track' }],
    ['check-wrong from another site does not reroute this one', designRound(checkWrongNote).map((c, i) => (i ? c : at('01', `${DESIGN_NOTICE}\n${designScope({ site: 'https://b.test/', instance: 'wf-a' })}\nDesign round 1 of 2.`))), { type: 'cook', repo: 'blocks-engine', record: 'track' }],
  ]) await t.test(name, () => {
    const action = decide(finding, facts(cookHistory(comments, site)));
    assert.deepEqual(pick(action, expected), expected);
    if (expected.record === 'reroute') assert.deepEqual(pick(action.reroute, { repo: TOOLS_LANE.repo, path: TOOLS_LANE.path }), { repo: TOOLS_LANE.repo, path: TOOLS_LANE.path });
  });
});

// The reroute effect against a fake gh.
function effects() {
  const calls = [];
  const run = (...argv) => {
    calls.push(argv);
    if (argv[0] === 'issue' && argv[1] === 'create') return `https://github.com/${argv[3]}/issues/3700\n`;
    return '';
  };
  const work = fs.mkdtempSync(path.join(os.tmpdir(), 'check-wrong-'));
  const { reroute } = issueEffects({ here, args: { work }, result: { url: site }, repos, dryRun: false, log: () => {}, disclosure: 'AI disclosure: test.', allowlist: ['loop-bot'], run });
  return { reroute, calls, work };
}

test('check-wrong files a tools issue linking the original, and a tools fix linking it lifts the exception', () => {
  const history = cookHistory(designRound(checkWrongNote), site);
  const route = decide(finding, facts(history));
  const fake = effects();
  const entry = fake.reroute(finding, original, route.reroute);
  assert.equal(entry.status, 'tracked');
  assert.equal(entry.rerouted_from, original.url);
  const [create] = fake.calls.filter(([a, b]) => a === 'issue' && b === 'create');
  assert.equal(create[3], repos[TOOLS_LANE.repo].github);
  const body = fs.readFileSync(path.join(fake.work, finding.signature, 'issue.md'), 'utf8');
  for (const text of [`"path":"${TOOLS_LANE.path}"`, `"from":"${original.url}"`, `Rerouted from ${original.url}`, 'found the output correct and the check wrong', 'title landmark mismatch is correct output']) assert.ok(body.includes(text), text);
  const notice = fake.calls.find(([a, b, url]) => a === 'issue' && b === 'comment' && url === original.url);
  assert.ok(notice[4].startsWith(REROUTE_NOTICE) && notice[4].includes(entry.issue_url));

  // The existing rule: a merged tools fix closing the tools issue, whose reroute
  // scope names the original as `from`, lifts the decision there (covered once here).
  const fix = { url: 'https://github.com/Automattic/static-site-importer/pull/3701', mergedAt: '2026-12-05T10:00:00Z', closes: [{ url: entry.issue_url, body }] };
  const lifted = cookHistory(withPullRequestNotes(designRound(checkWrongNote), [], [], toolsFixNotes(original.url, [fix])), site);
  assert.equal(lifted.rerouted, undefined);
  assert.equal(lifted.reopened, true);
});

test('design rounds and ordinary Cooks are offered check-wrong and reroute in the same words; only a design round may accept', () => {
  const design = designChoices(repos, 'blocks-engine');
  const ordinary = cookChoices(repos, 'blocks-engine');
  for (const start of ['- **check-wrong**', '- **reroute <repo>**', '- Before you reroute']) {
    const line = design.find((text) => text.startsWith(start));
    assert.ok(line && ordinary.includes(line), start);
  }
  for (const [name, prompt, own] of [['design', design.join('\n'), true], ['ordinary', ordinary.join('\n'), false]]) {
    assert.deepEqual(rerouteOf(prompt.match(/`(Decision: check-wrong)`/)[1]), { ...TOOLS_LANE }, name);
    for (const text of ['**narrow**', '**approach**', '**accept**: the output is imperfect and no sound fix exists', '`Decision: accept`', '`accept` ends cooking']) assert.equal(prompt.includes(text), own, `${name}: ${text}`);
  }
});
