import test from 'node:test';
import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { collateralResult, cookHistory, withPullRequestNotes, nearMiss, fixesIssue, designScope, ownIssue, rerouteScope, COOK_NOTE, CAP_NOTICE, DESIGN_NOTICE, REROUTE_NOTICE, REWORK_NOTE, UNREPRODUCED_NOTE } from '../lib.mjs';

test('Cook history counts failures and design rounds since guidance', () => {
  const note = { body: `${COOK_NOTE}wf-x -->\n### Cook stopped without a pull request` };
  // The design round's own Cook, run by the pass that opened it.
  const ran = { body: `${COOK_NOTE}wf-a-cook-i1-n0-a1 -->\n### Cook stopped without a pull request` };
  const accept = { body: `${COOK_NOTE}wf-a-cook-i1-n0-a1 -->\n**Summary:** Decision: accept — the nesting mirrors the source.` };
  const reroute = { body: `${COOK_NOTE}wf-a-cook-i1-n0-a1 -->\n**Summary:** Decision: reroute to \`Org/capture-repo\` — the badge is host residue the capture keeps.` };
  const guidance = { body: 'Root cause and architectural plan: #6160.' };
  const cap = { body: `${CAP_NOTICE}\nThe import loop has stopped cooking this issue.` };
  const design = { body: `${DESIGN_NOTICE}\n${designScope({ site: 'https://a.test/', instance: 'wf-a' })}\nDesign round 1 of 2.` };
  // A design round on another site's capture accepts nothing here.
  const elsewhere = { body: `${DESIGN_NOTICE}\n${designScope({ site: 'https://b.test/', instance: 'wf-b' })}\nDesign round 1 of 2.` };
  // A refuted PR's rework reports on the PR; triage's issue note is what counts it.
  const rework = { body: `${REWORK_NOTE}\nPass 3 on https://a.test/ refuted #6023 at head \`82aa72eb\`.` };
  const reworkElsewhere = { body: `${REWORK_NOTE}\nPass 3 on https://b.test/ refuted #6024 at head \`91bb83fc\`.` };
  // An intermittent finding's Cook counts like a rework, for its own site.
  const unreproduced = (site) => ({ body: `${UNREPRODUCED_NOTE}\nPass 2 on ${site} did not reproduce on a fresh base capture.` });
  for (const [comments, history] of [
    [[], { failed: 0, designs: 0, accepted: false }],
    [[note, note, guidance, note], { failed: 1, designs: 0, accepted: false }],
    [[note, note, cap, note], { failed: 3, designs: 0, accepted: false }],
    [[note, note, design, ran, note, design, ran], { failed: 1, designs: 2, accepted: false }],
    [[note, note, design, accept], { failed: 1, designs: 1, accepted: true }],
    [[accept, note], { failed: 2, designs: 0, accepted: false }],
    [[note, design, accept, cap, guidance], { failed: 0, designs: 0, accepted: false }],
    [[rework, rework, design, rework], { failed: 1, designs: 1, accepted: false }],
    [[unreproduced('https://a.test/'), guidance, unreproduced('https://a.test/'), unreproduced('https://a.test/')], { failed: 2, designs: 0, accepted: false }],
    [[note, design, ran, unreproduced('https://b.test/'), unreproduced('https://a.test/')], { failed: 2, designs: 1, accepted: false }],
    [[note, note, elsewhere, accept], { failed: 3, designs: 0, accepted: false }],
    // A reroute holds for its site, and the loop's own notice re-arms nothing.
    [[note, note, design, reroute, { body: `${REROUTE_NOTICE}\nRerouted.` }], { failed: 1, designs: 1, accepted: false, rerouted: { repo: 'capture-repo', note: reroute.body } }],
    [[note, note, elsewhere, reroute], { failed: 3, designs: 0, accepted: false }],
    // Guidance that names the site and decides a reroute reroutes it; guidance for another site only re-arms.
    [[note, cap, { body: 'On https://a.test/ the classes are the importer\'s. Decision: reroute static-site-importer' }], { failed: 0, designs: 0, accepted: false, rerouted: { repo: 'static-site-importer', note: 'On https://a.test/ the classes are the importer\'s. Decision: reroute static-site-importer' } }],
    [[note, cap, { body: 'On https://b.test/: Decision: reroute static-site-importer' }], { failed: 0, designs: 0, accepted: false }],
    // Inside a site's design round, other sites' refutations do not spend it.
    [[rework, rework, design, reworkElsewhere, elsewhere, { body: `${COOK_NOTE}wf-b-cook-i1-n0-a1 -->\nstopped` }, reworkElsewhere, ran], { failed: 1, designs: 1, accepted: false }],
    [[reworkElsewhere, reworkElsewhere, design, rework, reworkElsewhere], { failed: 1, designs: 1, accepted: false }],
    // A round whose pass was cancelled before its Cook ran is not spent: a
    // later pass's Cook reports next, and the round opens on the next triage.
    [[note, note, design, { body: `${COOK_NOTE}wf-later-cook-i1-n0-a1 -->\nstopped` }], { failed: 3, designs: 0, accepted: false }],
    [[note, note, design, rework, note], { failed: 2, designs: 1, accepted: false }],
    [[note, note, design, ran], { failed: 1, designs: 1, accepted: false }],
    // Two sites opening rounds together use up neither's rounds.
    [[note, note, design, elsewhere, elsewhere, ran], { failed: 1, designs: 1, accepted: false }],
  ]) assert.deepEqual(cookHistory(comments, 'https://a.test/'), history);
});

test('a design round reworking a refuted fix decides through the note its Cook posted on the pull request', () => {
  const at = (minute, body) => ({ createdAt: `2026-12-01T09:${minute}:00Z`, body });
  const issue = [
    at('10', `${REWORK_NOTE}\nPass 6 on https://a.test/ refuted #7618 at head \`4e30c220\`.`),
    at('11', `${REWORK_NOTE}\nPass 7 on https://a.test/ refuted #7618 at head \`d5d91efb\`.`),
    at('12', `${DESIGN_NOTICE}\n${designScope({ site: 'https://a.test/', instance: 'wf-a' })}\nDesign round 1 of 2.`),
  ];
  const decision = at('40', `${COOK_NOTE}wf-a-cook-i7-n0-a1 -->\n**Summary:** Decision: reroute static-site-importer — the opaque classes are the importer's.`);
  const pr = [at('05', 'Draft fix.'), at('30', `${COOK_NOTE}wf-z-cook-i6-n0-a1 -->\nstopped`), decision];
  assert.deepEqual(cookHistory(withPullRequestNotes(issue, [pr]), 'https://a.test/'), { failed: 0, designs: 1, accepted: false, rerouted: { repo: 'static-site-importer', note: decision.body } });
});

test('A site tracks a finding on its own rerouted issue, else the shared one', () => {
  const hit = (repo, state, body = '') => ({ url: `${repo}#${state}`, state, author: { login: 'operator' }, repository: { name: repo }, body: `${body}\nLoop signature: \`abc\`` });
  const shared = hit('engine', 'open');
  const mine = (state) => hit('capture', state, rerouteScope({ site: 'https://a.test/', from: shared.url }));
  const theirs = hit('capture', 'open', rerouteScope({ site: 'https://b.test/', from: shared.url }));
  for (const [hits, picked] of [
    [[shared], shared],
    [[shared, mine('open')], mine('open')],
    // A fixed reroute that returns reopens its own record, not the shared one.
    [[shared, mine('closed')], mine('closed')],
    [[theirs, shared], shared],
    [[theirs], null],
    [[hit('elsewhere', 'open')], null],
  ]) assert.deepEqual(ownIssue(hits, 'abc', 'https://a.test/', ['engine', 'capture'], ['operator']), picked);
});

test('a site\'s cap notice keeps its design-round exception after the pull request carrying the decision closes', () => {
  const at = (minute, body) => ({ createdAt: `2026-12-05T12:${minute}:00Z`, body });
  const capNotice = (minute, reason, site) => at(minute, `${CAP_NOTICE}\nThe import loop has stopped cooking this issue: ${reason}. It counts as an accepted exception to ${site}'s import. Comment with guidance and the next pass cooks it again.`);
  const note = (minute) => at(minute, `${COOK_NOTE}wf-x -->\n### Cook stopped without a pull request`);
  const rework = (minute) => at(minute, `${REWORK_NOTE}\nPass 4 on https://a.test/ refuted #7929 at head \`82aa72eb\`.`);
  const design = at('20', `${DESIGN_NOTICE}\n${designScope({ site: 'https://a.test/', instance: 'wf-a' })}\nDesign round 1 of 2.`);
  const accept = at('30', `${COOK_NOTE}wf-a-cook-i4-n0-a1 -->\n**Summary:** Decision: accept — the nesting mirrors the source.`);
  const guidance = at('50', 'Root cause and architectural plan: #6160.');
  const accepted = capNotice('43', 'accepted by design round', 'https://a.test/');
  const failed = capNotice('43', '2 design rounds failed', 'https://a.test/');
  const issue = [note('01'), note('02'), design, rework('25')];
  for (const [name, comments, pr, site, history] of [
    ['the open pull request carries the accept', issue, [accept], 'https://a.test/', { failed: 1, designs: 1, accepted: true }],
    ['after the cap notice the closed pull request is no longer read', [...issue, accepted], [], 'https://a.test/', { failed: 1, designs: 1, accepted: true }],
    ['without the cap notice the closed decision is lost', issue, [], 'https://a.test/', { failed: 1, designs: 1, accepted: false }],
    ['the cap notice excepts only its own site', [...issue, accepted], [], 'https://b.test/', { failed: 3, designs: 0, accepted: false }],
    ['exhausted design rounds stay excepted', [...issue, failed], [], 'https://a.test/', { failed: 1, designs: 1, accepted: true }],
    ['guidance after the cap notice re-arms an accept', [...issue, accepted, guidance], [], 'https://a.test/', { failed: 0, designs: 0, accepted: false }],
    ['guidance after the cap notice re-arms exhausted rounds', [...issue, failed, guidance], [], 'https://a.test/', { failed: 0, designs: 0, accepted: false }],
  ]) assert.deepEqual(cookHistory(withPullRequestNotes(comments, [pr]), site), history, name);
});

test('Only a printed verdict refutes a head; a crashed comparison leaves it unconfirmed', () => {
  const run = (code) => spawnSync('node', ['--input-type=module', '-e', code], { encoding: 'utf8' });
  for (const [code, exit] of [
    ['console.log(JSON.stringify({ pass: false })); process.exitCode = 1;', 1],
    ["await import('./gate-tools/lib/authoring-parity.mjs');", 2],
    ['console.log(JSON.stringify({ pass: true }));', 0],
  ]) assert.equal(collateralResult(run(code)).exit, exit);
});

test('Only a closing link or an issue branch makes a pull request the issue\'s fix', () => {
  for (const [pr, fixes] of [
    [{ headRefName: 'fix/issue-3265-static-site-importer', closingIssuesReferences: [{ number: 3265 }] }, true],
    [{ headRefName: 'fix/issue-3265-static-site-importer-2', closingIssuesReferences: [] }, true],
    // A loop fix citing the issue as evidence (SSI#3270 on #3265).
    [{ headRefName: 'fix/rework-acceptance-as-verify', body: 'Both rework Cooks for SSI#3265 stopped', closingIssuesReferences: [] }, false],
    [{ headRefName: 'fix/issue-32650-x', closingIssuesReferences: [{ number: 32650 }] }, false],
  ]) assert.equal(fixesIssue(pr, 3265), fixes);
});

test('a head refuted only by collateral while its own finding improves is a near miss', () => {
  // base44-imb s10 pass 8: blocks-engine#7508, refuted by one visual cell.
  const verdict = (own) => [`{"pass":false,"own":${JSON.stringify(own)},"blockers_added":[],"visual_regressions":["/booking/school-catering/@390"]}\n`, ''];
  const collateral = { pr: 'pr', head: 'h', cells: [], collateral: verdict({ before: 113, after: 33 }) };
  for (const [refuted, own] of [
    [collateral, { before: 113, after: 33 }],
    [{ ...collateral, collateral: verdict({ before: 113, after: 113 }) }, null],
    [{ ...collateral, ci: [{ name: 'test' }] }, null],
    [{ ...collateral, cells: [{ exit: 'import_failed' }] }, null],
    [{ pr: 'pr', head: 'h', cells: [], conflicting: true }, null],
  ]) assert.deepEqual(nearMiss(refuted), own);
});
