import test from 'node:test';
import assert from 'node:assert/strict';
import { execFileSync, spawnSync } from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { collateralResult, compareRun, cookHistory, withPullRequestNotes, toolsFixNotes, toolsFixesSince, toolsPulls, nearMiss, fixesIssue, designScope, passInstance, containsCommit, ownIssue, rerouteScope, COOK_NOTE, CAP_NOTICE, DESIGN_NOTICE, REROUTE_NOTICE, REWORK_NOTE, UNREPRODUCED_NOTE } from '../lib.mjs';
import { passToolsCommit } from '../triage-history.mjs';

test('Cook history counts failures and design rounds since guidance', () => {
  const note = { body: `${COOK_NOTE}wf-x -->\n### Cook stopped without a pull request` };
  // The design round's own Cook, run by the pass that opened it.
  const ran = { body: `${COOK_NOTE}wf-a-cook-i1-n0-a1 -->\n### Cook stopped without a pull request` };
  const accept = { body: `${COOK_NOTE}wf-a-cook-i1-n0-a1 -->\n**Summary:** Decision: accept — the nesting mirrors the source.` };
  const reroute = { body: `${COOK_NOTE}wf-a-cook-i1-n0-a1 -->\n**Summary:** Decision: reroute to \`Org/capture-repo\` — the badge is host residue the capture keeps.` };
  const guidance = { body: 'Root cause and architectural plan: #6160.' };
  const hold = { body: 'Decision: hold HTTPS://A.TEST:443/#top' };
  const release = { body: 'Decision: release https://a.test/' };
  const elsewhereHold = { body: 'Decision: hold https://b.test/' };
  const elsewhereRelease = { body: 'Decision: release https://b.test/' };
  const cap = { body: `${CAP_NOTICE}\nThe import loop has stopped cooking this issue.` };
  const design = { body: `${DESIGN_NOTICE}\n${designScope({ site: 'https://a.test/', instance: 'wf-a' })}\nDesign round 1 of 2.` };
  // A design round on another site's capture accepts nothing here.
  const elsewhere = { body: `${DESIGN_NOTICE}\n${designScope({ site: 'https://b.test/', instance: 'wf-b' })}\nDesign round 1 of 2.` };
  // A refuted PR's rework reports on the PR; triage's issue note is what counts it.
  const rework = { body: `${REWORK_NOTE}\nPass 3 on https://a.test refuted #6023 at head \`82aa72eb\`.` };
  const reworkElsewhere = { body: `${REWORK_NOTE}\nPass 3 on https://b.test/ refuted #6024 at head \`91bb83fc\`.` };
  // An intermittent finding's Cook counts like a rework, for its own site.
  const unreproduced = (site) => ({ body: `${UNREPRODUCED_NOTE}\nPass 2 on ${site} did not reproduce on a fresh base capture.` });
  for (const [comments, history] of [
    [[], { failed: 0, designs: 0, accepted: false }],
    [[note, note, guidance, note], { failed: 1, designs: 0, accepted: false }],
    [[note, hold], { failed: 1, designs: 0, accepted: false, held: true }],
    [[note, hold, elsewhereRelease], { failed: 1, designs: 0, accepted: false, held: true }],
    [[note, hold, guidance], { failed: 0, designs: 0, accepted: false, held: true }],
    [[note, hold, release], { failed: 0, designs: 0, accepted: false }],
    [[note, hold, release, note, guidance], { failed: 0, designs: 0, accepted: false }],
    [[note, elsewhereHold], { failed: 1, designs: 0, accepted: false }],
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
    [[note, cap, { body: 'On https://a.test the classes are the importer\'s. Decision: reroute static-site-importer' }], { failed: 0, designs: 0, accepted: false, rerouted: { repo: 'static-site-importer', note: 'On https://a.test the classes are the importer\'s. Decision: reroute static-site-importer' } }],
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

test('a recorded accept still counts when the pass uses an equivalent site URL', () => {
  for (const [recorded, site] of [
    ['https://x.test/', 'https://x.test'],
    ['https://x.test', 'https://x.test/'],
    ['HTTPS://X.TEST:443?view=wide#top', 'https://x.test/?view=wide'],
  ]) {
    // Write the historical scope as-is; today's scope writer canonicalizes it.
    const design = { body: `${DESIGN_NOTICE}\n<!-- import-loop:design-scope ${JSON.stringify({ site: recorded, instance: 'wf-x' })} -->` };
    const accept = { body: `${COOK_NOTE}wf-x-cook-i1-n0-a1 -->\nDecision: accept` };
    const cap = { body: `${CAP_NOTICE}\nIt counts as an accepted exception to ${recorded}'s import.` };
    assert.deepEqual(cookHistory([design, accept], site), { failed: 1, designs: 1, accepted: true }, `${recorded} → ${site}`);
    assert.equal(cookHistory([cap], site).accepted, true);
  }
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

test('a merged loop tools change that links an excepted issue lifts its exception like guidance', () => {
  const site = 'https://a.test/';
  const excepted = 'https://github.com/Automattic/blocks-engine/issues/6975';
  const at = (minute, body) => ({ createdAt: `2026-12-05T09:${minute}:00Z`, body });
  const comments = [
    at('01', `${COOK_NOTE}wf-x -->\nstopped`),
    at('02', `${COOK_NOTE}wf-x -->\nstopped`),
    at('03', `${DESIGN_NOTICE}\n${designScope({ site, instance: 'wf-a' })}\nDesign round 1 of 2.`),
    at('04', `${COOK_NOTE}wf-a-cook-i1-n0-a1 -->\n**Summary:** Decision: accept — one template cannot satisfy every cluster.`),
    at('05', `${CAP_NOTICE}\nThe import loop has stopped cooking this issue.`),
  ];
  const tools = (n, closes = []) => ({ url: `https://github.com/Automattic/static-site-importer/pull/${n}`, mergedAt: '2026-12-05T10:00:00Z', closes });
  const closes = (url, body = '') => [{ url, body }];
  const accepted = { failed: 1, designs: 1, accepted: true };
  const recooks = { failed: 0, designs: 1, accepted: false, reopened: true };
  for (const [name, pulls, history, after = []] of [
    ['no tools change keeps the exception', [], accepted],
    ['a linking tools PR leaves a site hold in place', [tools(3601, closes(excepted))], { ...recooks, held: true }, [at('06', `Decision: hold ${site}`)]],
    ['a tools PR closing the issue re-cooks', [tools(3601, closes(excepted))], recooks],
    ['a tools PR closing a tools issue rerouted from it re-cooks', [tools(3603, closes('https://github.com/Automattic/static-site-importer/issues/3597', `${rerouteScope({ site, from: excepted })}\n## Rerouted`))], recooks],
    ['an unrelated tools PR stays excepted', [tools(3604, closes('https://github.com/Automattic/static-site-importer/issues/3590', 'Unrelated check timeout.'))], accepted],
    ['a tools PR merged before the exception lifts nothing', [{ ...tools(3607, closes(excepted)), mergedAt: '2026-12-05T08:00:00Z' }], accepted],
  ]) assert.deepEqual(cookHistory(withPullRequestNotes([...comments, ...after], [], [], toolsFixNotes(excepted, pulls)), site), history, name);
});

test('a tools fix reopens the design decision: the next design Cook on the site re-accepts it', () => {
  const site = 'https://a.test/';
  const excepted = 'https://github.com/Automattic/blocks-engine/issues/7048';
  const at = (time, body) => ({ createdAt: `2026-12-05T${time}:00Z`, body });
  const design = (time, instance, scope = site) => at(time, `${DESIGN_NOTICE}\n${designScope({ site: scope, instance })}\nDesign round.`);
  const cook = (time, key, summary) => at(time, `${COOK_NOTE}${key} -->\n**Summary:** ${summary}`);
  const before = [
    cook('09:01', 'wf-x', 'stopped'),
    cook('09:02', 'wf-x', 'stopped'),
    design('09:03', 'wf-a'),
    cook('09:04', 'wf-a-cook-i1-n0-a1', 'Decision: accept — one template cannot satisfy every cluster.'),
    at('09:05', `${CAP_NOTICE}\nThe import loop has stopped cooking this issue: accepted by design round. It counts as an accepted exception to ${site}'s import.`),
  ];
  const pulls = [{ url: 'https://github.com/Automattic/static-site-importer/pull/3603', mergedAt: '2026-12-05T10:00:00Z', closes: [{ url: excepted, body: '' }] }];
  for (const [name, after, history] of [
    ['without a Cook after the lift the exception stays lifted', [], { failed: 0, designs: 1, accepted: false, reopened: true }],
    ['a Cook in the site\'s design scope accepting again re-excepts', [cook('11:00', 'wf-a-cook-i2-n0-a1', 'Decision: accept — still source layout.')], { failed: 1, designs: 1, accepted: true }],
    ['the design round triage opens after the lift re-accepts', [design('11:00', 'wf-b'), cook('11:30', 'wf-b-cook-i2-n0-a1', 'Decision: accept — still source layout.')], { failed: 1, designs: 2, accepted: true }],
    ['a design Cook after the lift that does not accept stays lifted', [design('11:00', 'wf-b'), cook('11:30', 'wf-b-cook-i2-n0-a1', 'stopped')], { failed: 1, designs: 2, accepted: false }],
    ['another site\'s design Cook accepting does not re-except this site', [design('11:00', 'wf-c', 'https://b.test/'), cook('11:30', 'wf-c-cook-i2-n0-a1', 'Decision: accept — source layout.')], { failed: 0, designs: 1, accepted: false, reopened: true }],
    ['guidance after the lift re-arms from scratch', [at('11:00', 'Try narrowing to the hero.')], { failed: 0, designs: 0, accepted: false }],
  ]) assert.deepEqual(cookHistory(withPullRequestNotes([...before, ...after], [], [], toolsFixNotes(excepted, pulls)), site), history, name);
});

test('a site\'s cap notice keeps its design-round exception after the pull request carrying the decision closes', () => {
  const issueUrl = 'https://github.com/Automattic/blocks-engine/issues/7900';
  const at = (minute, body) => ({ createdAt: `2026-12-05T12:${minute}:00Z`, body });
  const capNotice = (minute, reason, site) => at(minute, `${CAP_NOTICE}\nThe import loop has stopped cooking this issue: ${reason}. It counts as an accepted exception to ${site}'s import. Comment with guidance, or merge a loop tools change that links this issue, and the next pass cooks it again.`);
  const note = (minute) => at(minute, `${COOK_NOTE}wf-x -->\n### Cook stopped without a pull request`);
  const rework = (minute) => at(minute, `${REWORK_NOTE}\nPass 4 on https://a.test/ refuted #7929 at head \`82aa72eb\`.`);
  const design = at('20', `${DESIGN_NOTICE}\n${designScope({ site: 'https://a.test/', instance: 'wf-a' })}\nDesign round 1 of 2.`);
  const accept = at('30', `${COOK_NOTE}wf-a-cook-i4-n0-a1 -->\n**Summary:** Decision: accept — the nesting mirrors the source.`);
  const guidance = at('50', 'Root cause and architectural plan: #6160.');
  const toolsFix = [{ url: 'https://github.com/Automattic/static-site-importer/pull/3610', mergedAt: '2026-12-05T12:55:00Z', closes: [{ url: issueUrl, body: '' }] }];
  const accepted = capNotice('43', 'accepted by design round', 'https://a.test/');
  const failed = capNotice('43', '2 design rounds failed', 'https://a.test/');
  const issue = [note('01'), note('02'), design, rework('25')];
  const excepted = { failed: 1, designs: 1, accepted: true };
  const rearmed = { failed: 0, designs: 0, accepted: false };
  const reopened = { failed: 0, designs: 1, accepted: false, reopened: true };
  for (const [name, comments, pr, site, history, pulls = []] of [
    ['the open pull request carries the accept', issue, [accept], 'https://a.test/', excepted],
    ['after the cap notice the closed pull request is no longer read', [...issue, accepted], [], 'https://a.test/', excepted],
    ['without the cap notice the closed decision is lost', issue, [], 'https://a.test/', { failed: 1, designs: 1, accepted: false }],
    ['the cap notice excepts only its own site', [...issue, accepted], [], 'https://b.test/', { failed: 3, designs: 0, accepted: false }],
    ['exhausted design rounds stay excepted', [...issue, failed], [], 'https://a.test/', excepted],
    ['guidance after the cap notice re-arms an accept', [...issue, accepted, guidance], [], 'https://a.test/', rearmed],
    ['guidance after the cap notice re-arms exhausted rounds', [...issue, failed, guidance], [], 'https://a.test/', rearmed],
    ['a tools fix after the cap notice reopens an accept', [...issue, accepted], [], 'https://a.test/', reopened, toolsFix],
    ['a tools fix after the cap notice reopens exhausted rounds', [...issue, failed], [], 'https://a.test/', reopened, toolsFix],
    ['a cap notice after a tools fix excepts again', [...issue, accepted], [], 'https://a.test/', { failed: 0, designs: 1, accepted: true }, [{ ...toolsFix[0], mergedAt: '2026-12-05T12:40:00Z' }]],
  ]) assert.deepEqual(cookHistory(withPullRequestNotes(comments, [pr], [], toolsFixNotes(issueUrl, pulls)), site), history, name);
});

test('a tools fix links an issue only when it closes it or a tools issue rerouted from it', () => {
  // toolsFixNotes and toolsFixesSince share the rule; prose mentions link nothing.
  const issue = 'https://github.com/Automattic/blocks-engine/issues/6975';
  const other = 'https://github.com/Automattic/blocks-engine/issues/7000';
  const toolsIssue = 'https://github.com/Automattic/static-site-importer/issues/3597';
  const since = Date.parse('2026-12-05T14:15:00Z');
  const pr = (n, closes = [], mergedAt = '2026-12-05T19:07:00Z') => ({ url: `https://github.com/Automattic/static-site-importer/pull/${n}`, mergedAt, closes });
  for (const [name, pull, links, after = true] of [
    ['closing the issue counts', pr(1, [{ url: issue, body: '' }]), true],
    ['closing a tools issue whose reroute scope names it as from counts', pr(2, [{ url: toolsIssue, body: `${rerouteScope({ site: 'https://a.test/', from: issue, path: 'lab/import-loop' })}\n## Rerouted` }]), true],
    ['closing a tools issue rerouted from another issue does not count', pr(3, [{ url: toolsIssue, body: `${rerouteScope({ site: 'https://a.test/', from: other })}\nSee ${issue}.` }]), false],
    ['a prose mention in the pull request body does not count', { ...pr(4), body: `Fixes the check behind ${issue} and Automattic/blocks-engine#6975.` }, false],
    ['a prose mention in a closed issue body does not count', pr(5, [{ url: toolsIssue, body: `Root causes: ${issue}` }]), false],
    ['a reroute scope later in a closed issue body does not count', pr(6, [{ url: toolsIssue, body: `Context.\n${rerouteScope({ site: 'https://a.test/', from: issue })}` }]), false],
    ['closing the issue before the pass counts only as a note', pr(7, [{ url: issue, body: '' }], '2026-12-05T12:00:00Z'), true, false],
  ]) {
    assert.equal(toolsFixNotes(issue, [pull]).length, links ? 1 : 0, name);
    assert.deepEqual(toolsFixesSince([issue], [pull], since), links && after ? [{ pr: pull.url, issue }] : [], name);
  }
});

test('toolsPulls lists trusted merged pull requests that changed the loop tools', () => {
  const github = 'Automattic/static-site-importer';
  const trusted = { isCrossRepository: false, headRepositoryOwner: { login: 'Automattic' }, author: { login: 'bot' } };
  const prs = [
    { ...trusted, url: 'u/1', mergedAt: '2026-12-05T19:07:00Z', files: [{ path: 'lab/import-loop/checks.mjs' }], closingIssuesReferences: [{ url: 'https://github.com/Automattic/static-site-importer/issues/3597' }] },
    { ...trusted, url: 'u/2', mergedAt: 'x', body: '', files: [{ path: 'includes/rest.php' }] },
    { ...trusted, author: { login: 'stranger' }, url: 'u/3', mergedAt: 'x', body: '', files: [{ path: 'lab/import-loop/checks.mjs' }] },
  ];
  const run = (...argv) => JSON.stringify(argv[0] === 'pr' ? prs.map((pr) => ({ ...pr, mergeCommit: { oid: 'abc' } })) : { body: 'links #6975', author: { login: 'bot' } });
  assert.deepEqual(toolsPulls(github, ['bot'], { clone: '/tools', base: 'HEAD' }, run, () => true), [{ url: 'u/1', mergedAt: '2026-12-05T19:07:00Z', commit: 'abc', closes: [{ url: 'https://github.com/Automattic/static-site-importer/issues/3597', body: 'links #6975' }] }]);
});

test('a tools fix lifts an exception only for a pass whose tools base contains its merge commit', () => {
  // A real tools checkout: `before` is a base without the fix, `fixed` merged it.
  const clone = fs.mkdtempSync(path.join(os.tmpdir(), 'tools-base-'));
  const git = (...argv) => execFileSync('git', ['-C', clone, '-c', 'user.name=t', '-c', 'user.email=t@t', ...argv], { encoding: 'utf8' }).trim();
  git('init', '-q');
  git('commit', '-q', '--allow-empty', '-m', 'base');
  const before = git('rev-parse', 'HEAD');
  git('commit', '-q', '--allow-empty', '-m', 'fix the check (#3691)');
  const fixed = git('rev-parse', 'HEAD');
  const github = 'Automattic/static-site-importer';
  const site = 'https://a.test/';
  const excepted = 'https://github.com/Automattic/blocks-engine/issues/5648';
  const linking = { isCrossRepository: false, headRepositoryOwner: { login: 'Automattic' }, author: { login: 'bot' }, url: `https://github.com/${github}/pull/3691`, mergedAt: '2026-12-05T10:00:00Z', mergeCommit: { oid: fixed }, files: [{ path: 'lab/import-loop/checks.mjs' }], closingIssuesReferences: [{ url: excepted }] };
  const run = (...argv) => JSON.stringify(argv[0] === 'pr' ? [linking] : { body: '', author: { login: 'bot' } });
  const at = (minute, body) => ({ createdAt: `2026-12-05T09:${minute}:00Z`, body });
  const comments = [
    at('01', `${COOK_NOTE}wf-x -->\nstopped`),
    at('03', `${DESIGN_NOTICE}\n${designScope({ site, instance: 'wf-a' })}\nDesign round 1 of 2.`),
    at('04', `${COOK_NOTE}wf-a-cook-i1-n0-a1 -->\n**Summary:** Decision: accept — the source layout.`),
    at('05', `${CAP_NOTICE}\nThe import loop has stopped cooking this issue.`),
  ];
  const since = Date.parse('2026-12-05T09:30:00Z');
  for (const [name, base, history, fixes] of [
    ['the merge commit not in the tools base stays excepted', before, { failed: 1, designs: 1, accepted: true }, []],
    ['the merge commit in the tools base reopens', fixed, { failed: 0, designs: 1, accepted: false, reopened: true }, [{ pr: linking.url, issue: excepted }]],
    ['an unresolvable tools base stays excepted', 'f'.repeat(40), { failed: 1, designs: 1, accepted: true }, []],
  ]) {
    const pulls = toolsPulls(github, ['bot'], { clone, base }, run);
    assert.deepEqual(cookHistory(withPullRequestNotes(comments, [], [], toolsFixNotes(excepted, pulls)), site), history, name);
    assert.deepEqual(toolsFixesSince([excepted], pulls, since), fixes, name);
  }
  fs.rmSync(clone, { recursive: true, force: true });
});

test('a decision after a tools fix consumes it only from a pass whose tools base contains the fix', () => {
  // A real tools checkout: `older` lacks the fix, `fixed` merged it.
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'tools-decision-'));
  const clone = path.join(root, 'tools');
  fs.mkdirSync(clone);
  const git = (...argv) => execFileSync('git', ['-C', clone, '-c', 'user.name=t', '-c', 'user.email=t@t', ...argv], { encoding: 'utf8' }).trim();
  git('init', '-q');
  git('commit', '-q', '--allow-empty', '-m', 'base');
  const older = git('rev-parse', 'HEAD');
  git('commit', '-q', '--allow-empty', '-m', 'measure the structural checks (#3691)');
  const fixed = git('rev-parse', 'HEAD');
  // Each pass's triage.json records its tools; its scoreboard line names its instance.
  const runs = path.join(root, 'runs');
  fs.mkdirSync(runs);
  const passes = [['wf-old', 5, { tools_base: clone, tools_commit: older }], ['wf-new', 7, { tools_base: clone, tools_commit: fixed }], ['wf-legacy', 6, { tools_base: clone }]];
  for (const [instance, iteration, triage] of passes) {
    fs.mkdirSync(path.join(runs, `site-p${iteration}-triage`));
    fs.writeFileSync(path.join(runs, `site-p${iteration}-triage`, 'triage.json'), JSON.stringify(triage));
  }
  fs.writeFileSync(path.join(runs, 'site-scoreboard.jsonl'), passes.map(([instance, iteration]) => JSON.stringify({ instance, iteration })).join('\n'));
  // triage.mjs: resolve the deciding pass's tools, then check ancestry.
  const passTools = passToolsCommit(runs, { instance: 'wf-current', commit: fixed });
  const fixInPass = (instance, commit) => { const base = passTools(instance); return base ? containsCommit(clone, base, commit) : null; };

  const site = 'https://a.test/';
  const excepted = 'https://github.com/Automattic/blocks-engine/issues/7048';
  const at = (time, body) => ({ createdAt: `2026-12-05T${time}:00Z`, body });
  const design = (time, instance) => at(time, `${DESIGN_NOTICE}\n${designScope({ site, instance })}\nDesign round.`);
  const accept = (time, instance) => at(time, `${COOK_NOTE}${instance}-cook-i2-n0-a1 -->\n**Summary:** Decision: accept — still source layout.`);
  const cap = (time, instance) => at(time, `${CAP_NOTICE}\n${passInstance(instance)}\nThe import loop has stopped cooking this issue: accepted by design round. It counts as an accepted exception to ${site}'s import.`);
  // Pass 5 (tools without F) opened the design round and accepted.
  const before = [design('09:03', 'wf-old'), accept('09:04', 'wf-old'), cap('09:05', 'wf-old')];
  // F merged at t0 = 10:00; the decisions below come at t1 > t0.
  const fix = [{ url: 'https://github.com/Automattic/static-site-importer/pull/3691', mergedAt: '2026-12-05T10:00:00Z', commit: fixed, closes: [{ url: excepted, body: '' }] }];
  const reopened = { failed: 0, designs: 1, accepted: false, reopened: true };
  const excepts = { failed: 1, designs: 1, accepted: true };
  for (const [name, after, history] of [
    ['an accept from a pass whose tools lack the fix stays reopened', [accept('11:00', 'wf-old'), cap('11:10', 'wf-old')], reopened],
    ['a design round and accept from a pass whose tools lack the fix stay reopened', [design('11:00', 'wf-old'), accept('11:30', 'wf-old'), cap('11:40', 'wf-old')], reopened],
    ['the same decision from a pass whose tools contain the fix excepts', [design('11:00', 'wf-new'), accept('11:30', 'wf-new')], { failed: 1, designs: 2, accepted: true }],
    ['a cap notice from a pass whose tools contain the fix excepts', [cap('11:40', 'wf-new')], { failed: 0, designs: 1, accepted: true }],
    ['the running pass with the fix decides', [design('11:00', 'wf-current'), accept('11:30', 'wf-current')], { failed: 1, designs: 2, accepted: true }],
    ['a pass recorded before tools_commit resolves through its tools_base checkout', [design('11:00', 'wf-legacy'), accept('11:30', 'wf-legacy')], { failed: 1, designs: 2, accepted: true }],
    ['a pass that cannot be resolved stays reopened', [design('11:00', 'wf-unknown'), accept('11:30', 'wf-unknown')], reopened],
    ['a cap notice without an instance stays reopened', [at('11:40', `${CAP_NOTICE}\nThe import loop has stopped cooking this issue. It counts as an accepted exception to ${site}'s import.`)], reopened],
    ['a stale pass, then one with the fix, excepts', [design('11:00', 'wf-old'), accept('11:30', 'wf-old'), design('12:00', 'wf-new'), accept('12:30', 'wf-new')], { failed: 1, designs: 2, accepted: true }],
  ]) {
    const notes = withPullRequestNotes([...before, ...after], [], [], toolsFixNotes(excepted, fix));
    assert.deepEqual(cookHistory(notes, site, fixInPass), history, name);
  }
  // Without a fix, the same pass's decisions except as before.
  assert.deepEqual(cookHistory([...before, accept('11:00', 'wf-old')], site, fixInPass), { failed: 2, designs: 1, accepted: true });
  fs.rmSync(root, { recursive: true, force: true });
});

test('reroute decisions parse, and the loop tools reroute to the tools lane', () => {
  const site = 'https://a.test/';
  const design = { body: `${DESIGN_NOTICE}\n${designScope({ site, instance: 'wf-a' })}\nDesign round 1 of 2.` };
  const decided = (summary) => ({ body: `${COOK_NOTE}wf-a-cook-i1-n0-a1 -->\n**Summary:** ${summary}` });
  for (const [summary, rerouted] of [
    ['Decision: reroute static-site-importer — the importer owns it.', { repo: 'static-site-importer' }],
    ['Decision: reroute `Automattic/static-site-importer`.', { repo: 'static-site-importer' }],
    ['Decision: reroute static-site-importer/lab/import-loop — the parity check never matches `&` titles.', { repo: 'static-site-importer', path: 'lab/import-loop' }],
    ['Decision: reroute lab/import-loop.', { repo: 'static-site-importer', path: 'lab/import-loop' }],
    ['Decision: reroute blocks-engine.', { repo: 'blocks-engine' }],
    ['Decision this round: reroute, no patch', null],
  ]) {
    const note = decided(summary);
    const history = cookHistory([design, note], site);
    assert.deepEqual(history.rerouted ?? null, rerouted && { ...rerouted, note: note.body }, summary);
  }
});

test('A site tracks a finding on its own rerouted issue, else the shared one', () => {
  const hit = (repo, state, body = '') => ({ url: `${repo}#${state}`, state, author: { login: 'operator' }, repository: { name: repo }, body: `${body}\nLoop signature: \`abc\`` });
  const shared = hit('engine', 'open');
  const mine = (state) => hit('capture', state, rerouteScope({ site: 'https://a.test', from: shared.url }));
  const legacy = hit('capture', 'open', '<!-- import-loop:reroute-scope {"site":"https://a.test"} -->');
  const theirs = hit('capture', 'open', rerouteScope({ site: 'https://b.test/', from: shared.url }));
  assert.match(mine('open').body, /"site":"https:\/\/a\.test\/"/);
  for (const [hits, picked] of [
    [[shared], shared],
    [[shared, mine('open')], mine('open')],
    [[shared, legacy], legacy],
    // A fixed reroute that returns reopens its own record, not the shared one.
    [[shared, mine('closed')], mine('closed')],
    [[theirs, shared], shared],
    [[theirs], null],
    [[hit('elsewhere', 'open')], null],
  ]) assert.deepEqual(ownIssue(hits, 'abc', 'https://a.test/', ['engine', 'capture'], ['operator']), picked);
});

test('Head comparison passes only acceptance cell coordinates even with large evidence', (t) => {
  const work = fs.mkdtempSync(path.join(os.tmpdir(), 'loop-compare-'));
  t.after(() => fs.rmSync(work, { recursive: true, force: true }));
  const coordinates = { route: '/imported/', source_route: '/original/', width: 1440 };
  const [argv] = compareRun({ signature: 'abc', cells: [{ ...coordinates, evidence: 'x'.repeat(300 * 1024) }] }, path.join(work, 'head'), {
    reimport: { capture: path.join(work, 'capture') },
    base_findings: path.join(work, 'findings.json'),
    candidate: { slot: 'importer' },
    url: 'https://example.com/',
  });
  const cellsArg = argv.indexOf('--cells');
  assert.notEqual(cellsArg, -1);
  const cells = JSON.parse(argv[cellsArg + 1]);
  assert.deepEqual(Object.keys(cells[0]).sort(), ['route', 'source_route', 'width']);
  assert.deepEqual(cells, [coordinates]);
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
  const verdict = (own) => [`{"pass":false,"own":${JSON.stringify(own)},"blockers_regressed":[],"visual_regressions":["/booking/school-catering/@390"]}\n`, ''];
  const collateral = { pr: 'pr', head: 'h', cells: [], collateral: verdict({ before: 113, after: 33 }) };
  for (const [refuted, own] of [
    [collateral, { before: 113, after: 33 }],
    [{ ...collateral, collateral: verdict({ before: 113, after: 113 }) }, null],
    [{ ...collateral, ci: [{ name: 'test' }] }, null],
    [{ ...collateral, cells: [{ exit: 'import_failed' }] }, null],
    [{ pr: 'pr', head: 'h', cells: [], conflicting: true }, null],
  ]) assert.deepEqual(nearMiss(refuted), own);
});
