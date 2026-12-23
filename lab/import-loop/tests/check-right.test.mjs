// SSI#3744: once a tools-lane check fix merged and the finding persisted as
// real output, the loop kept Cooking the tools issue with no way back to the
// owner lane. `Decision: check-right`, the mirror of `check-wrong`, returns the
// finding to its owner issue (or a named issue) for that site.
import assert from 'node:assert/strict';
import test from 'node:test';
import { execFileSync, spawnSync } from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { checkRightTarget, decide, destination, TOOLS_LANE } from '../decide.mjs';
import { checkRight, checkWrong, cookHistory, designScope, loopCookNote, rerouteCause, rerouteOf, rerouteScope, COOK_NOTE, DESIGN_NOTICE, REROUTE_NOTICE } from '../lib.mjs';
import { cookChoices, issueEffects, toolsChoices } from '../triage-issues.mjs';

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
  // Nor does a tools Cook whose note names another site.
  for (const [noted, decided] of [[site, true], ['https://b.test/', false]]) {
    const note = at('02', loopCookNote('wf-t-cook-i1-n0-a1', checkRightNote, { site: noted, instance: 'wf-t' }));
    assert.equal(cookHistory([note], site).rerouted?.checkRight ?? false, decided, noted);
  }
});

test('triage dry-run writes measured owner and bisect attribution for a blocker', (t) => {
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'triage-evidence-'));
  t.after(() => fs.rmSync(root, { recursive: true, force: true }));
  // Replay a retained pass so the CLI can run without Studio or live GitHub.
  fs.writeFileSync(path.join(root, 'gh'), `#!/bin/sh
case "$1 $2" in
  'api --hostname') echo loop-bot ;;
  'issue view') echo '{"comments":[]}' ;;
  'pr list') echo '[]' ;;
  *) echo "Unexpected gh call: $*" >&2; exit 1 ;;
esac
`, { mode: 0o755 });
  const fixture = (name, data) => {
    const file = path.join(root, `${name}.json`);
    fs.writeFileSync(file, JSON.stringify(data));
    return file;
  };
  const repo = 'static-site-importer';
  const commit = 'a'.repeat(40);
  const pr = `https://github.com/Automattic/${repo}/pull/123`;
  const bases = { 'blocks-engine': 'b'.repeat(40), [repo]: commit };
  const { signature, owner_repo: measuredOwner } = finding;
  const findings = fixture('findings', { url: site, findings: [{ ...finding, severity: 'blocker', evidence: { measured_owner: measuredOwner } }] });
  const retained = fixture('retained', {
    trunk: bases['blocks-engine'], bases, reimport: { capture: root, studio: null },
    tracked: [{ signature, status: 'tracked', repo: measuredOwner, issue_url: ownerUrl, number: owner.number, cells: finding.occurrences }],
  });
  const bisect = fixture('bisect', { status: 'complete', repo, culprit: { commit, pr }, signatures: [{ signature, before: 0 }], after: { [signature]: 1 } });
  const work = path.join(root, 'work');
  const run = spawnSync(process.execPath, [path.join(here, 'triage.mjs'), '--dry-run', '--replay-triage', retained, '--findings', findings, '--bisect', bisect, '--iteration', '1', '--work', work], {
    encoding: 'utf8', env: { ...process.env, PATH: `${root}${path.delimiter}${process.env.PATH}`, LOOP_RUNS_DIR: root },
  });
  assert.equal(run.status, 0, run.stderr || run.error?.message);
  const evidence = JSON.parse(fs.readFileSync(path.join(work, 'decision-evidence.json'), 'utf8'));
  assert.deepEqual(evidence[signature], {
    bases, measuredOwner, attribution: { repo, commit, note: `The import-loop bisect reproduced the regression at ${pr} (\`${commit}\`).` },
  });
});

test('triage and the Cook workflow keep acceptance, repro and suite gates separate', async (t) => {
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'triage-tools-cook-'));
  t.after(() => fs.rmSync(root, { recursive: true, force: true }));
  const signature = '123456abcdef';
  const commit = 'a'.repeat(40);
  const issue = { ...toolsIssue(), body: `Loop signature: \`${signature}\``, author: { login: 'loop-bot' } };
  fs.writeFileSync(path.join(root, 'gh'), `#!/bin/sh
case "$1 $2" in
  'api --hostname') echo loop-bot ;;
  'api repos/'*) echo ${commit} ;;
  'search issues') printf '%s\\n' '${JSON.stringify([issue])}' ;;
  'issue view') echo '{"comments":[]}' ;;
  'pr list') echo '[]' ;;
  *) echo "Unexpected gh call: $*" >&2; exit 1 ;;
esac
`, { mode: 0o755 });

  const capture = path.join(root, new URL(site).hostname);
  const work = path.join(root, 'work');
  const engine = path.join(root, 'clones', 'blocks-engine');
  const client = JSON.parse(fs.readFileSync(path.join(here, 'compare-client.json'), 'utf8'));
  for (const dir of [capture, path.join(work, `engine-${commit}`, 'php-transformer'), engine,
    ...[TOOLS_LANE.repo, client.owner_repo].map((repo) => path.join(root, 'clones', repos[repo].github.split('/')[1], '.git')),
    path.join(root, 'static-site-importer')]) fs.mkdirSync(dir, { recursive: true });
  fs.writeFileSync(path.join(capture, 'capture-receipt.json'), JSON.stringify({ producer: { name: 'data-liberation-agent', version: '0.49.4' } }));
  const plugin = 'static-site-importer/static-site-importer.php';
  fs.writeFileSync(path.join(root, plugin), '<?php\n/**\n * Version: 1.2.3\n */\n');
  const zip = path.join(root, 'release.zip');
  execFileSync('zip', ['-q', zip, plugin], { cwd: root });
  const findings = path.join(root, 'findings.json');
  const corpus = path.join(root, 'corpus.json');
  fs.writeFileSync(corpus, '[]');
  const scoreboard = path.join(root, 'scoreboard.jsonl');
  const workflow = JSON.parse(fs.readFileSync(path.join(here, 'loop.json'), 'utf8'));
  const cook = workflow.steps.find(({ id }) => id === 'cook').cook;

  for (const [name, measured, intermittent, flag, command] of [
    ['tools check', false, false, 'repro', /node "\$IMPORT_LOOP_TOOLS_GATE" --candidate \./],
    ['reproducible acceptance', true, false, 'repro', /bash "\$IMPORT_LOOP_GATE"/],
    ['intermittent acceptance', true, true, 'verify', /bash "\$IMPORT_LOOP_GATE"/],
  ]) await t.test(name, () => {
    fs.writeFileSync(findings, JSON.stringify({ url: site, findings: [{
      signature, stage: 'materialization', check: 'page_weight', subject: 'page weight',
      owner_repo: TOOLS_LANE.repo, severity: 'blocker', measured, occurrences: [{ evidence: {} }],
    }] }));
    fs.writeFileSync(scoreboard, JSON.stringify({ iteration: 1, cooks: intermittent ? [{ signature, failure: 'unreproduced' }] : [] }) + '\n');
    // Replay omits gate commands; use the regular dry-run path to inspect dispatch.
    const run = spawnSync(process.execPath, [path.join(here, 'triage.mjs'), '--dry-run', '--findings', findings,
      '--source', root, '--blocks-engine', engine, '--trunk', commit, '--ssi-zip', zip,
      '--corpus', corpus, '--scoreboard', scoreboard, '--iteration', '2', '--work', work], {
      encoding: 'utf8', env: { ...process.env, PATH: `${root}${path.delimiter}${process.env.PATH}`, LOOP_RUNS_DIR: root, IMPORT_LOOP_STUDIO: path.join(root, 'studio') },
    });
    assert.equal(run.status, 0, run.stderr || run.error?.message);
    const { cook_items: items } = JSON.parse(run.stdout);
    assert.equal(items.length, 1, run.stdout + run.stderr);
    const [item] = items;
    assert.equal(item.lane, measured ? 'product' : 'tools');
    if (flag !== 'verify') assert.deepEqual(item.verify, []);
    // An ordinary product Cook may move the finding, not except it; a tools Cook gets its own choices.
    const prompt = fs.readFileSync(item.prompt.slice(1), 'utf8');
    for (const line of cookChoices(repos, item.repo)) assert.equal(prompt.includes(line), measured, line);
    assert.ok(!prompt.includes('Decision: accept'));
    const field = flag.replaceAll('-', '_');
    assert.equal(cook[flag], `{{item.${field}}}`);
    assert.equal(item[field].length, 1);
    assert.match(item[field][0], command);
    if (flag !== 'repro') assert.deepEqual(item.repro, []);
    assert.equal(item.verify_require_pass, undefined);
    assert.equal(cook['verify-require-pass'], undefined);
  });
  await t.test('a Blocks Engine prompt gives the command that compiles the finding\'s routes', () => {
    const imported = path.join(root, 'site');
    const run = path.join(imported, 'wp-content/static-site-importer/direct-artifact-imports/.ssi-artifact-run-direct-test');
    for (const dir of ['page-plans', 'receipts']) fs.mkdirSync(path.join(run, dir), { recursive: true });
    for (const name of ['workspace.json', 'artifact.json', 'shared-plan.json']) fs.writeFileSync(path.join(run, name), '{}');
    fs.writeFileSync(path.join(run, 'run.json'), JSON.stringify({ payload: { refs: { pages: { 'website/index.html': {}, 'website/about/index.html': {} } } } }));
    fs.writeFileSync(path.join(run, 'final-response.json'), JSON.stringify({ kind: 'final', payload: { response: { artifact_run: { state: 'completed', progress: { page_count: 2 }, phase_timings: { compile_pages_seconds: 9 } } } } }));
    fs.writeFileSync(scoreboard, '');
    fs.mkdirSync(path.join(capture, 'website/about'), { recursive: true });
    fs.writeFileSync(path.join(capture, 'website/about/index.html'), '<h1>About</h1>');
    const gh = path.join(root, 'gh');
    const answers = fs.readFileSync(gh, 'utf8');
    for (const [owner_repo, given] of [['blocks-engine', true], [TOOLS_LANE.repo, false]]) {
      // The finding's issue is in the repository that owns it.
      fs.writeFileSync(gh, answers.replaceAll('Automattic/static-site-importer', `Automattic/${owner_repo}`).replaceAll('"name":"static-site-importer"', `"name":"${owner_repo}"`));
      fs.writeFileSync(findings, JSON.stringify({ url: site, site: imported, findings: [{
        signature, stage: 'materialization', check: 'visual_parity', subject: 'layout',
        owner_repo, severity: 'blocker', measured: true, occurrences: [{ route: '/about/', width: 1440, evidence: {} }],
      }] }));
      const triaged = spawnSync(process.execPath, [path.join(here, 'triage.mjs'), '--dry-run', '--findings', findings,
        '--source', root, '--blocks-engine', engine, '--trunk', commit, '--ssi-zip', zip,
        '--corpus', corpus, '--scoreboard', scoreboard, '--iteration', '2', '--work', work], {
        encoding: 'utf8', env: { ...process.env, PATH: `${root}${path.delimiter}${process.env.PATH}`, LOOP_RUNS_DIR: root, IMPORT_LOOP_STUDIO: path.join(root, 'studio') },
      });
      assert.equal(triaged.status, 0, triaged.stderr || triaged.error?.message);
      const { cook_items: [item] } = JSON.parse(triaged.stdout);
      assert.ok(item, triaged.stdout + triaged.stderr);
      const prompt = fs.readFileSync(item.prompt.slice(1), 'utf8');
      assert.equal(/gates\/compile-routes\.sh.*'php-transformer'.*'website\/about\/index\.html'/.test(prompt), given, owner_repo);
      assert.equal(item.provider_evidence.some((entry) => JSON.parse(entry).id === 'retained-replay'), given, owner_repo);
    }
    fs.writeFileSync(gh, answers);
  });
  await t.test('a client Cook runs its declared checks, not the inferred suite', () => {
    fs.writeFileSync(findings, JSON.stringify({ url: site, findings: [{
      signature, stage: 'capture', check: 'capture_routes', subject: 'routes',
      owner_repo: client.owner_repo, severity: 'blocker', measured: true, occurrences: [{ evidence: {} }],
    }] }));
    fs.writeFileSync(scoreboard, '');
    const run = spawnSync(process.execPath, [path.join(here, 'triage.mjs'), '--dry-run', '--findings', findings,
      '--source', root, '--blocks-engine', engine, '--trunk', commit, '--ssi-zip', zip,
      '--corpus', corpus, '--scoreboard', scoreboard, '--iteration', '2', '--work', work], {
      encoding: 'utf8', env: { ...process.env, PATH: `${root}${path.delimiter}${process.env.PATH}`, LOOP_RUNS_DIR: root, IMPORT_LOOP_STUDIO: path.join(root, 'studio') },
    });
    assert.equal(run.status, 0, run.stderr || run.error?.message);
    const { cook_items: [item] } = JSON.parse(run.stdout);
    assert.equal(item.repro.length, 1);
    assert.deepEqual(item.verify, repos[client.owner_repo].verify);
  });
  await t.test('repository suites use ordinary verify in both Cook steps', () => {
    for (const id of ['cook', 'cook_import_failed']) {
      const { cook: step } = workflow.steps.find((step) => step.id === id);
      assert.equal(step.verify, '{{item.verify}}');
      // Homeboy 0.561 removed base gates (#20917): ordinary gates run only on the candidate.
      assert.equal(step['baseline-policy'], undefined);
    }
  });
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
