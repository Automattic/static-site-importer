// SSI#3744: once a tools-lane check fix merged and the finding persisted as
// real output, the loop kept Cooking the tools issue with no way back to the
// owner lane. `Decision: check-right`, the mirror of `check-wrong`, returns the
// finding to its owner issue (or a named issue) for that site.
import assert from 'node:assert/strict';
import test from 'node:test';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { checkRightTarget, decide, destination, TOOLS_LANE } from '../decide.mjs';
import { checkRight, checkWrong, cookHistory, designScope, rerouteCause, rerouteOf, rerouteScope, COOK_NOTE, DESIGN_NOTICE, REROUTE_NOTICE } from '../lib.mjs';
import { issueEffects, toolsChoices } from '../triage-issues.mjs';

const here = path.join(path.dirname(fileURLToPath(import.meta.url)), '..');
const repos = JSON.parse(fs.readFileSync(path.join(here, 'repos.json'), 'utf8'));
const site = 'https://a.test/';
const ownerUrl = 'https://github.com/Automattic/blocks-engine/issues/5648';
const namedUrl = 'https://github.com/Automattic/blocks-engine/issues/6126';
const owner = { url: ownerUrl, number: 5648, repository: { name: 'blocks-engine' }, state: 'open' };
const toolsIssue = () => ({
  url: 'https://github.com/Automattic/static-site-importer/issues/3700', number: 3700, repository: { name: 'static-site-importer' }, state: 'open',
  body: `${rerouteScope({ site, from: ownerUrl, path: TOOLS_LANE.path })}\n## Rerouted\n\nLoop signature: \`7cbc29500fc7\``,
});
const finding = { signature: '7cbc29500fc7', stage: 'materialization', check: 'editor_list_view', subject: 'editor list view', owner_repo: 'blocks-engine', measured: true, occurrences: [{ route: '/about/', width: 1440, evidence: { failures: ['group nesting depth 9'] } }] };
const checkRightNote = 'Decision: check-right — the measurement fix merged in #3734 and the remaining occurrences are real group nesting (9 and 12 levels).';
const namedNote = `Decision: check-right reroute Automattic/blocks-engine#6126 — the nesting is the wrapper collapse that issue tracks.`;
const at = (minute, body) => ({ createdAt: `2026-12-05T09:${minute}:00Z`, body });
const toolsCook = (decision, key = 'wf-t-cook-i1-n0-a1') => at('02', `${COOK_NOTE}${key} -->\n**Summary:** ${decision}`);
const facts = (history, extra = {}) => ({ repos: Object.keys(repos), bases: {}, issue: toolsIssue(), history, cookCap: 2, designRounds: 2, ...extra });
const pick = (action, expected) => Object.fromEntries(Object.keys(expected).map((key) => [key, action[key]]));

test('rerouteOf reads check-right as a return to the owner lane, optionally to a named target', () => {
  for (const [decision, expected] of [
    ['Decision: check-right', { checkRight: true }],
    [checkRightNote, { checkRight: true }],
    ['**Summary:** Decision: `check-right`. The check is right.', { checkRight: true }],
    [namedNote, { repo: 'blocks-engine', issue: namedUrl, checkRight: true }],
    [`Decision: check-right reroute ${namedUrl}.`, { repo: 'blocks-engine', issue: namedUrl, checkRight: true }],
    ['Decision: check-right reroute blocks-engine', { repo: 'blocks-engine', checkRight: true }],
    ['Decision: check-right reroute static-site-importer/lab/import-loop', { checkRight: true }],
    ['Decision: reroute static-site-importer — not check-right.', { repo: 'static-site-importer' }],
    ['Decision: check-wrong', { ...TOOLS_LANE }],
    ['The check is right, no decision line.', null],
  ]) {
    assert.deepEqual(rerouteOf(decision), expected, decision);
    assert.equal(checkRight(decision), Boolean(expected?.checkRight), decision);
    assert.equal(checkWrong(decision), Boolean(expected?.path), decision);
  }
  assert.equal(rerouteCause(checkRightNote), 'the measurement fix merged in 3734 and the remaining occurrences are real group nesting 9 and 12 levels');
  assert.equal(rerouteCause(namedNote), 'the nesting is the wrapper collapse that issue tracks');
});

test('a tools-lane Cook deciding check-right returns the finding to the owner lane for that site', async (t) => {
  for (const [name, comments, extra, expected] of [
    ['check-right without a target goes back to the original owner issue', [toolsCook(checkRightNote)], {}, { type: 'cook', repo: 'blocks-engine', record: 'reroute', reroute: { repo: 'blocks-engine', issue: ownerUrl } }],
    ['check-right tracks the owner issue directly when it is that repository\'s record', [toolsCook(checkRightNote)], { byRepo: { 'blocks-engine': owner } }, { type: 'cook', repo: 'blocks-engine', record: 'track', reroute: null }],
    ['check-right with a named issue tracks it there', [toolsCook(namedNote)], { byRepo: { 'blocks-engine': owner } }, { type: 'cook', repo: 'blocks-engine', record: 'reroute', reroute: { repo: 'blocks-engine', issue: namedUrl } }],
    ['no decision keeps cooking in the tools lane', [toolsCook('No change: the check could not be fixed.')], {}, { type: 'tools_cook', repo: TOOLS_LANE.repo, path: TOOLS_LANE.path, record: 'track' }],
    ['check-right naming an unknown repository is ignored', [toolsCook('Decision: check-right reroute nowhere/else#1')], {}, { type: 'tools_cook', repo: TOOLS_LANE.repo, record: 'track' }],
    ['guidance after check-right resets it', [toolsCook(checkRightNote), at('03', 'Keep fixing the check.')], {}, { type: 'tools_cook', repo: TOOLS_LANE.repo, record: 'track' }],
  ]) await t.test(name, () => {
    const action = decide(finding, facts(cookHistory(comments, site), extra));
    const shown = { ...pick(action, expected), ...(expected.reroute ? { reroute: pick(action.reroute, expected.reroute) } : {}) };
    assert.deepEqual(shown, expected);
  });
});

test('check-right is read only on a tools record, and a design round elsewhere does not decide it', () => {
  const history = cookHistory([toolsCook(checkRightNote)], site);
  assert.equal(history.rerouted.checkRight, true);
  // On the owner issue itself (no tools scope), check-right decides nothing.
  assert.equal(checkRightTarget({ ...facts(history), issue: owner }), null);
  assert.equal(destination(finding, { ...facts(history), issue: owner }).repo, 'blocks-engine');
  // A design round's Cook from another site does not count.
  const other = cookHistory([at('01', `${DESIGN_NOTICE}\n${designScope({ site: 'https://b.test/', instance: 'wf-a' })}\nDesign round 1 of 2.`), toolsCook(checkRightNote, 'wf-a-cook-i1-n0-a1')], site);
  assert.equal(other.rerouted, undefined);
});

// The reroute effect against a fake gh.
function effects(issues = {}) {
  const calls = [];
  const run = (...argv) => {
    calls.push(argv);
    if (argv[0] === 'issue' && argv[1] === 'view') return JSON.stringify(issues[argv[2]] ?? {});
    if (argv[0] === 'issue' && argv[1] === 'create') return `https://github.com/${argv[3]}/issues/9000\n`;
    return '';
  };
  const work = fs.mkdtempSync(path.join(os.tmpdir(), 'check-right-'));
  const { reroute } = issueEffects({ here, args: { work }, result: { url: site }, repos, dryRun: false, log: () => {}, disclosure: 'AI disclosure: test.', allowlist: ['loop-bot'], run });
  return { reroute, calls };
}

test('check-right tracks the finding on the owner issue for the site and notes the tools issue', () => {
  const route = decide(finding, facts(cookHistory([toolsCook(checkRightNote)], site)));
  const fake = effects({ [ownerUrl]: { url: ownerUrl, number: 5648, state: 'OPEN', author: { login: 'loop-bot' }, comments: [] } });
  const entry = fake.reroute(finding, toolsIssue(), route.reroute);
  assert.equal(entry.status, 'tracked');
  assert.equal(entry.issue_url, ownerUrl);
  assert.equal(entry.tracks_existing, true);
  assert.equal(entry.rerouted_from, toolsIssue().url);
  const onOwner = fake.calls.find(([a, b, url]) => a === 'issue' && b === 'comment' && url === ownerUrl);
  assert.ok(onOwner[4].startsWith(REROUTE_NOTICE) && onOwner[4].includes('a tools-lane Cook that found the check right') && onOwner[4].includes('real group nesting'));
  const onTools = fake.calls.find(([a, b, url]) => a === 'issue' && b === 'comment' && url === toolsIssue().url);
  assert.ok(onTools[4].startsWith(REROUTE_NOTICE) && onTools[4].includes(ownerUrl));
  assert.equal(fake.calls.some(([a, b]) => a === 'issue' && b === 'create'), false);
});

test('the tools-lane prompt offers check-right', () => {
  const prompt = toolsChoices(repos).join('\n');
  for (const text of ['**check-right**', 'nothing left to change in the loop tools', 'owner issue it was rerouted from', '`Decision: check-right`', 'Decision: check-right reroute <owner/repo#N>']) assert.ok(prompt.includes(text), text);
  assert.deepEqual(rerouteOf(prompt.match(/`(Decision: check-right)`/)[1]), { checkRight: true });
  assert.deepEqual(rerouteOf(prompt.match(/`(Decision: check-right reroute Automattic\/[\w-]+#123)`/)[1]), { repo: 'blocks-engine', issue: 'https://github.com/Automattic/blocks-engine/issues/123', checkRight: true });
  // The tools prompt is wired into triage's tools-lane Cook prompt.
  assert.match(fs.readFileSync(path.join(here, 'triage.mjs'), 'utf8'), /\.\.\.toolsChoices\(repos\)/);
});
