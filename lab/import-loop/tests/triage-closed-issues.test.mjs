// SSI#4138: a loop signature names a kind of finding, so triage reopened fixed
// hand-written bugs for unrelated findings. Only the loop's own closed record
// is reopened; closed hand-written issues are linked from a new one.
import assert from 'node:assert/strict';
import { createHmac } from 'node:crypto';
import test from 'node:test';
import { execFileSync, spawnSync } from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { DESIGN_NOTICE, LOOP_DISCLOSURE, REROUTE_NOTICE, designScope, failureRecord, loopCookNote, ownIssue, rerouteScope } from '../lib.mjs';
import { declareSite, siteId, siteSecret } from '../public-text.mjs';

const here = path.join(path.dirname(fileURLToPath(import.meta.url)), '..');
const repos = JSON.parse(fs.readFileSync(path.join(here, 'repos.json'), 'utf8'));
const client = JSON.parse(fs.readFileSync(path.join(here, 'compare-client.json'), 'utf8'));
const importer = 'static-site-importer';
const site = 'https://a.test/';
const signature = '123456abcdef';
const url = (number) => `https://github.com/${repos[importer].github}/issues/${number}`;
const hit = (number, state, before = '', after = '') => ({
  url: url(number), number, state, repository: { name: importer }, author: { login: 'loop-bot' },
  body: `${before}\nLoop signature: \`${signature}\`\n\n---\n${after}`,
});
const hand = (number, state) => hit(number, state, 'Pages under the category base return 404.', 'AI disclosure: drafted by a person with an assistant.');
const quoting = (number, state) => hit(number, state, `> ${LOOP_DISCLOSURE}`);
const loop = (number, state) => hit(number, state, '## Finding', LOOP_DISCLOSURE);
const scoped = (number, state, on = site) => hit(number, state, rerouteScope({ site: on, from: url(1) }));

// A pass's inputs and a fake `gh`: `triage` can plan or apply its writes.
function triagePass(t) {
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'triage-closed-'));
  t.after(() => fs.rmSync(root, { recursive: true, force: true }));
  const clone = (repo) => path.join(root, 'clones', repos[repo].github.split('/')[1]);
  for (const repo of ['blocks-engine', importer, client.owner_repo]) fs.mkdirSync(clone(repo), { recursive: true });
  const git = (...argv) => execFileSync('git', ['-C', clone(importer), '-c', 'user.name=loop', '-c', 'user.email=loop@example.test', '-c', 'commit.gpgsign=false', ...argv], { encoding: 'utf8' }).trim();
  git('init', '-qb', 'main');
  for (const file of repos[importer].candidate.paths) fs.writeFileSync(path.join(clone(importer), file), 'fixture');
  git('add', '.');
  const commits = ['merged before the release', 'release', 'merged after the release'].map((message) => {
    git('commit', '-q', '--allow-empty', '-m', message);
    return git('rev-parse', 'HEAD');
  });
  const [released, release, unreleased] = commits;
  fs.mkdirSync(path.join(clone(client.owner_repo), '.git'));

  const capture = path.join(root, new URL(site).hostname);
  fs.mkdirSync(capture);
  fs.writeFileSync(path.join(capture, 'capture-receipt.json'), JSON.stringify({ producer: { name: 'data-liberation-agent', version: '0.49.4' } }));
  const plugin = 'static-site-importer/static-site-importer.php';
  fs.mkdirSync(path.join(root, 'static-site-importer'));
  fs.writeFileSync(path.join(root, plugin), '<?php\n/**\n * Version: 1.2.3\n */\n');
  const zip = path.join(root, 'release.zip');
  execFileSync('zip', ['-q', zip, plugin], { cwd: root });
  const hitsFile = path.join(root, 'hits.json');
  const mergeFile = path.join(root, 'merge');
  const pullsFile = path.join(root, 'pulls.json');
  const fix = `https://github.com/${repos[importer].github}/pull/90`;
  fs.writeFileSync(path.join(root, 'gh'), `#!/bin/sh
case "$1 $2" in
  'api --hostname') echo loop-bot ;;
  'api repos/'*) echo ${release} ;;
  'search issues') cat '${hitsFile}' ;;
  'issue create') echo '${url(99)}' ;;
  'issue edit') cp "$5" '${root}/edited-body';;
  'issue close') printf '%s %s\\n' "$3" "$5" >> '${root}/closed';;
  'issue comment') : ;;
  'issue view') echo "$3" >> '${root}/views'; if [ -f "${root}/view-$(basename "$3").json" ]; then cat "${root}/view-$(basename "$3").json"; exit; fi
    echo '{"comments":[],"closedByPullRequestsReferences":[{"url":"${fix}","repository":{"name":"${importer}"}}]}' ;;
  'pr view')
    if [ "$5" = comments ] && [ -f '${root}/pr-comments.json' ]; then cat '${root}/pr-comments.json'; exit; fi
    if [ "$5" = 'url,state,mergeCommit,mergedAt' ] && [ -f '${root}/poll-state' ]; then
      if [ ! -f '${root}/gate-child' ]; then echo '{"state":"OPEN"}'; exit; fi
      state=$(cat '${root}/poll-state'); echo "$state" >> '${root}/polls'
      if [ "$state" = unreadable ]; then exit 1; fi
      echo '{"url":"${fix}","state":"'"$state"'","mergedAt":"2026-12-06T06:28:34Z","mergeCommit":{"oid":"'"$(cat '${mergeFile}')"'"}}'; exit
    fi
    echo '{"comments":[],"url":"${fix}","state":"MERGED","mergedAt":"2026-12-06T06:28:34Z","mergeCommit":{"oid":"'"$(cat '${mergeFile}')"'"}}' ;;
  'pr list') cat '${pullsFile}' ;;
  *) echo "Unexpected gh call: $*" >&2; exit 1 ;;
esac
`, { mode: 0o755 });

  let runs = 0;
  const triage = (findings, { hits = [], merge = released, pulls = [], options = [], dryRun = true } = {}) => {
    const work = path.join(root, `work-${runs++}`);
    const findingsFile = path.join(root, 'findings.json');
    fs.writeFileSync(findingsFile, JSON.stringify({ url: site, findings }));
    fs.writeFileSync(hitsFile, JSON.stringify(hits));
    fs.writeFileSync(mergeFile, merge);
    fs.writeFileSync(pullsFile, JSON.stringify(pulls));
    fs.mkdirSync(path.join(work, `engine-${release}`, 'php-transformer'), { recursive: true });
    const run = spawnSync(process.execPath, [path.join(here, 'triage.mjs'), ...(dryRun ? ['--dry-run'] : []), '--findings', findingsFile,
      '--source', root, '--blocks-engine', clone('blocks-engine'), '--trunk', release, '--ssi-zip', zip, '--iteration', '1', '--work', work, ...options], {
      encoding: 'utf8', timeout: 12_000, env: { ...process.env, PATH: `${root}${path.delimiter}${process.env.PATH}`, LOOP_RUNS_DIR: root, HOMEBOY_STEP_OUTPUT: path.join(work, 'output'), IMPORT_LOOP_STUDIO: path.join(root, 'studio') },
    });
    assert.equal(run.status, 0, run.stderr || run.error?.message);
    return { work, stderr: run.stderr, ...JSON.parse(dryRun ? run.stdout : fs.readFileSync(path.join(work, 'triage.json'), 'utf8')) };
  };
  return { root, git, released, unreleased, triage };
}

test('triage reopens only the loop\'s own closed record for a signature', async (t) => {
  const { released, unreleased, triage } = triagePass(t);
  const finding = {
    signature, stage: 'materialization', check: 'page_weight', subject: 'page weight',
    owner_repo: importer, severity: 'blocker', measured: true, occurrences: [{ evidence: {} }],
  };
  const planned = `planned:${repos[importer].github}/${signature}`;
  for (const [name, hits, merge, record, issue, related = []] of [
    ['no issue files', [], released, 'file', planned],
    ['a closed loop-filed issue reopens', [loop(2, 'closed')], released, 'reopen', url(2)],
    ['a closed loop-filed issue is found behind a hand-written one', [hand(3, 'closed'), loop(2, 'closed')], released, 'reopen', url(2)],
    ['an open hand-written issue is tracked before a closed loop-filed one', [loop(2, 'closed'), hand(3, 'open')], released, 'track', url(3)],
    ['this site\'s closed rerouted issue reopens', [hand(3, 'closed'), scoped(4, 'closed')], released, 'reopen', url(4)],
    ['closed hand-written issues are linked from a new record', [hand(3, 'closed'), quoting(5, 'closed'), scoped(6, 'closed', 'https://b.test/')], released, 'file', planned, [url(3), url(5)]],
    ['a closed loop-filed issue awaits its release', [loop(2, 'closed')], unreleased, 'awaiting_release', url(2)],
    ['a closed hand-written issue awaits its release', [hand(3, 'closed')], unreleased, 'awaiting_release', url(3)],
  ]) await t.test(name, () => {
    const { work, decisions: [decision] } = triage([finding], { hits, merge });
    assert.deepEqual([decision.record, decision.issue_url], [record, issue]);
    const filed = path.join(work, signature, 'issue.md');
    assert.equal(fs.existsSync(filed), record === 'file');
    if (record !== 'file') return;
    const body = fs.readFileSync(filed, 'utf8');
    assert.deepEqual(body.match(/https:\/\/github\.com\/\S+\/issues\/\d+/g) ?? [], related);
    assert.ok(body.split('\n').includes(LOOP_DISCLOSURE), 'the next pass recognises the new record');
  });
});

test('a trusted site hold survives issue closure until released', (t) => {
  const { root, triage } = triagePass(t);
  const finding = { signature, stage: 'materialization', check: 'page_weight', subject: 'page weight', owner_repo: importer, severity: 'blocker', occurrences: [{ route: null, evidence: {} }] };
  const run = (...notes) => {
    const comments = notes.map(([action, login = 'loop-bot'], index) => ({ author: { login }, createdAt: `2027-01-0${index + 1}`, body: `Decision: ${action} ${siteId(site, siteSecret(root))}` }));
    fs.writeFileSync(path.join(root, 'view-2.json'), JSON.stringify({ comments }));
    return triage([finding], { hits: [scoped(2, 'closed')] }).decisions[0];
  };
  const held = run(['hold'], ['release', 'stranger']);
  assert.deepEqual([held.type, held.held, held.record], ['except', true, 'track']);
  const released = run(['hold'], ['release']);
  assert.deepEqual([released.type, released.record], ['cook', 'reopen']);
});

test('triage stops measuring a pull request that is no longer open', async (t) => {
  for (const [state, phase, decision] of [
    ['MERGED', 'comparison', 'wait'], ['CLOSED', 're-import', 'cook'], ['unreadable', 'comparison', 'confirm_existing'],
  ]) await t.test(state, (t) => {
    const { root, git, released, unreleased, triage } = triagePass(t);
    git('remote', 'add', 'origin', '.');
    git('checkout', '-q', '--detach', unreleased);
    git('update-ref', 'refs/heads/main', released);
    git('update-ref', 'refs/pull/90/head', unreleased);
    const fix = `https://github.com/${repos[importer].github}/pull/90`;
    const pr = { url: fix, number: 90, headRefOid: unreleased, headRefName: 'fix/issue-2-demo', mergeable: 'MERGEABLE',
      isCrossRepository: false, author: { login: 'loop-bot' }, headRepositoryOwner: { login: repos[importer].github.split('/')[0] } };
    const finding = { signature, stage: 'materialization', check: 'page_weight', subject: 'page weight',
      owner_repo: importer, severity: 'blocker', measured: true, occurrences: [{ route: '/', width: 768, evidence: {} }] };
    const page = path.join(root, new URL(site).hostname, 'website', 'index.html');
    fs.mkdirSync(path.dirname(page), { recursive: true });
    fs.writeFileSync(page, '<h1>Demo</h1>');
    const bash = execFileSync('which', ['bash'], { encoding: 'utf8' }).trim();
    fs.writeFileSync(path.join(root, 'poll-state'), state);
    const gate = path.join(root, 'gate');
    fs.writeFileSync(gate, `#!/bin/sh
sleep ${state === 'unreadable' ? 0.6 : 4} & child=$!
trap 'wait "$child"; exit 143' TERM
printf '%s\\n' "$child" > '${root}/gate-child'
wait "$child"
echo '{"pass":true}'
`, { mode: 0o755 });
    fs.writeFileSync(path.join(root, 'bash'), `#!/bin/sh
case "$1" in
  */gates/reimport.sh) mkdir -p "$4"; ${phase === 're-import' ? `exec '${gate}'` : 'echo http://demo.local'} ;;
  *) exec '${bash}' "$@" ;;
esac
`, { mode: 0o755 });
    fs.writeFileSync(path.join(root, 'node'), `#!/bin/sh
case "$1" in
  */gates/accept.mjs)
    while [ "$1" != '--out' ]; do shift; done
    mkdir -p "$2" "$2-base-site"
    echo '{"pass":true}' > "$2/acceptance.json"
    exec '${gate}' ;;
  *) exec '${process.execPath}' "$@" ;;
esac
`, { mode: 0o755 });
    fs.writeFileSync(path.join(root, 'studio'), `#!/bin/sh
[ "$1 $2" != 'site stop' ] || echo "$4" >> '${root}/stopped-sites'
`, { mode: 0o755 });
    const pidFile = path.join(root, 'gate-child');
    t.after(() => {
      if (fs.existsSync(pidFile)) try { process.kill(Number(fs.readFileSync(pidFile, 'utf8')), 'SIGKILL'); } catch { /* exited */ }
    });
    const output = triage([finding], { hits: [loop(2, 'open')], pulls: [pr], merge: unreleased, options: ['--pr-poll-interval-ms', '25'] });
    assert.equal(output.decisions[0].type, decision, JSON.stringify(output.decisions[0]));
    assert.ok(fs.existsSync(pidFile), output.stderr);
    assert.throws(() => process.kill(Number(fs.readFileSync(pidFile, 'utf8')), 0), { code: 'ESRCH' });
    assert.ok(fs.existsSync(path.join(root, 'polls')), 'the PR was read during the check');
    const { tracked: [record], awaiting_release } = JSON.parse(fs.readFileSync(path.join(output.work, 'triage.json'), 'utf8'));
    assert.equal(record.refuted, undefined);
    if (state === 'unreadable') {
      assert.equal(record.open_pr, fix);
      assert.equal(record.head_check.collateral.exit, 0);
    } else {
      assert.equal(record.open_pr, null);
      assert.equal(record.head_check, undefined);
      assert.match(output.stderr, new RegExp(`stopped .*: ${state.toLowerCase()}`));
      const sites = fs.readFileSync(path.join(root, 'stopped-sites'), 'utf8').trim().split('\n');
      assert.ok(sites.some((site) => /-own-on-\w+-site$/.test(site)));
      if (phase === 'comparison') {
        const baseSite = sites.find((site) => site.endsWith('-base-site'));
        assert.ok(baseSite, 'the comparison’s base site was stopped');
        assert.equal(fs.existsSync(path.join(baseSite.slice(0, -'-base-site'.length), 'acceptance.json')), false);
      }
    }
    assert.deepEqual(awaiting_release.map(({ pr, merge_commit }) => [pr, merge_commit]), state === 'MERGED' ? [[fix, unreleased]] : []);
  });
});

test('triage does not reuse a hand-written issue based only on a first-divergence category', async (t) => {
  const { root, triage } = triagePass(t);
  const page = path.join(root, new URL(site).hostname, 'website', 'index.html');
  fs.mkdirSync(path.dirname(page), { recursive: true });
  fs.writeFileSync(page, '<h1>Today’s specials</h1>');
  const occurrence = { route: '/', width: 768, evidence: { count: 1, failures: ['pixel region 48,96 96x48 (2 tiles) in div'] } };
  for (const [stage, check, owner_repo] of [
    ['materialization', 'visual_parity', importer],
    ['capture', 'capture_visual_parity', client.owner_repo],
  ]) await t.test(check, () => {
    const finding = {
      signature, stage, check, subject: 'first_divergence:div',
      owner_repo, severity: 'blocker', occurrences: [occurrence],
    };
    const inRepo = (issue) => ({ ...issue, url: `https://github.com/${repos[owner_repo].github}/issues/${issue.number}`, repository: { name: owner_repo } });
    const handWritten = inRepo(hit(1, 'open', 'Grouped option indicators are invisible.'));
    const { work, decisions: [decision] } = triage([finding], { hits: [handWritten] });
    assert.equal(decision.record, 'file');

    const body = fs.readFileSync(path.join(work, signature, 'issue-facts.md'), 'utf8');
    const filed = inRepo({ ...loop(2, 'open'), body });
    const recordFor = (current) => triage([current], { hits: [handWritten, filed] }).decisions[0];
    assert.equal(recordFor(finding).issue_url, filed.url);
    assert.equal(recordFor({ ...finding, occurrences: [{ ...occurrence, width: 390 }] }).record, 'file');
  });
});

test('triage keeps one loop issue as a first-divergence finding changes', async (t) => {
  const { root, triage } = triagePass(t);
  const page = path.join(root, new URL(site).hostname, 'website', 'index.html');
  fs.mkdirSync(path.dirname(page), { recursive: true });
  fs.writeFileSync(page, '<h1>Demo</h1>');
  const finding = (...widths) => ({
    signature, stage: 'materialization', check: 'visual_parity', subject: 'first_divergence:div',
    owner_repo: importer, severity: 'blocker', occurrences: widths.map((width) => ({
      route: '/', width, evidence: { count: 1, failures: ['pixel region 48,96 96x48 (2 tiles) in div'] },
    })),
  });
  const recorded = (number, ...widths) => {
    const { work } = triage([finding(...widths)]);
    return { ...loop(number, 'open'), body: fs.readFileSync(path.join(work, signature, 'issue-facts.md'), 'utf8') };
  };
  const older = recorded(7, 390, 768);
  const newer = recorded(8, 768, 1440);
  const view = (number, data) => fs.writeFileSync(path.join(root, `view-${number}.json`), JSON.stringify(data));
  const note = (body) => ({ body, author: { login: 'loop-bot' }, createdAt: '2026-12-24T15:10:00Z' });
  view(7, { comments: [note(loopCookNote('cook-1', 'No fix.')), note(loopCookNote('cook-2', 'Still no fix.'))] });
  const pull = { headRefName: 'fix/issue-7-parity', closingIssuesReferences: [{ number: 7 }] };
  const reroute = note(`<!-- import-loop:rerouted -->\nRerouted for ${site}: tracked at ${url(90)}.`);
  const closed = path.join(root, 'closed');
  const edited = path.join(root, 'edited-body');
  const one = recorded(9, 768);
  const cells = finding(768).occurrences.map(({ route, width, evidence }) => JSON.stringify([route, width, evidence.failures]));
  const secret = fs.readFileSync(path.join(root, 'site-id-secret'), 'utf8');
  const legacyKey = createHmac('sha256', secret).update(JSON.stringify([site, signature, cells])).digest('hex');
  const legacy = hit(10, 'open', `<!-- import-loop:divergence-record ${legacyKey} -->`, LOOP_DISCLOSURE);
  for (const [name, widths, hits, picked, duplicates, protection] of [
    ['losing a cell retains the issue and Cook cap', [768], [older], 7, [], 'cap'],
    ['no shared failure files a new issue', [1024], [older], 99, []],
    ['equal overlap prefers the newer issue and closes the older', [768], [older, newer], 8, [7]],
    ['greater overlap beats recency', [390, 768], [newer, older], 7, [8]],
    ['an open pull request protects the duplicate', [768], [older, newer], 8, [], 'pull'],
    ['an open reroute protects the duplicate', [768], [older, newer], 8, [], 'open reroute'],
    ['a closed reroute does not protect the duplicate', [768], [older, newer], 8, [7], 'closed reroute'],
    ['a hand-written issue with a copied marker is neither picked nor closed', [768], [{ ...newer, body: newer.body.replace(LOOP_DISCLOSURE, '') }, older], 7, []],
    ['a legacy exact match is reused without rewriting its body', [768], [legacy], 10, [], 'legacy'],
  ]) await t.test(name, () => {
    for (const file of [closed, edited]) fs.rmSync(file, { force: true });
    if (protection?.endsWith('reroute')) {
      view(7, { comments: [reroute] });
      view(90, { state: protection === 'open reroute' ? 'OPEN' : 'CLOSED' });
    }
    const { tracked: [record], design } = triage([finding(...widths)], { hits, dryRun: false, pulls: protection === 'pull' ? [pull] : [] });
    assert.equal(record.issue_url, url(picked));
    if (protection === 'cap') {
      assert.deepEqual(design, [{ issue_url: url(7), round: 1 }]);
      const marker = (body) => body.split('\n').find((line) => line.startsWith('<!-- import-loop:divergence-'));
      const updated = fs.readFileSync(edited, 'utf8');
      assert.notEqual(marker(older.body), marker(one.body));
      assert.equal(updated, older.body.replace(marker(older.body), marker(one.body)));
    }
    if (protection === 'legacy') assert.equal(fs.existsSync(edited), false);
    const closures = fs.existsSync(closed) ? fs.readFileSync(closed, 'utf8').trim().split('\n') : [];
    assert.equal(closures.length, duplicates.length);
    for (const [index, number] of duplicates.entries()) {
      assert.ok(closures[index].startsWith(`${url(number)} `));
      assert.ok(closures[index].includes(url(picked)));
    }
  });
});

test('triage tracks check-only findings by their measured failures', async (t) => {
  const { root, triage } = triagePass(t);
  const page = path.join(root, new URL(site).hostname, 'website', 'index.html');
  fs.mkdirSync(path.dirname(page), { recursive: true });
  fs.writeFileSync(page, '<h1>Demo</h1>');
  const check = 'editor_block_controls';
  const finding = (failing) => ({
    signature, stage: 'editability', check, subject: check, owner_repo: importer, severity: 'blocker', measured: true,
    occurrences: [{ route: '/', width: 1440, evidence: failing ? { count: failing.length, failing } : { count: 1 } }],
  });
  const paragraph = (n) => ({ name: 'core/paragraph', className: `demo-content-${n} intro`, missing: [`text color rgb(0, 0, 0) on <strong class="demo-text-${n}">`] });
  const heading = { name: 'core/heading', className: 'demo-title', missing: ['font-size 32px'] };
  const both = finding([paragraph(2), heading]);
  const remaining = finding([paragraph(7)]);
  const unrelated = hand(11, 'open');
  const view = (issue, comments) => fs.writeFileSync(path.join(root, `view-${issue.number}.json`), JSON.stringify({ ...issue, comments }));
  const note = (body) => ({ body, author: { login: 'loop-bot' }, createdAt: '2026-12-24T15:10:00Z' });
  view(unrelated, [note(loopCookNote('cook-1', 'No fix.')), note(loopCookNote('cook-2', 'Still no fix.'))]);
  const first = triage([both], { dryRun: false });
  const body = (work) => fs.readFileSync(path.join(work, signature, 'issue-facts.md'), 'utf8');
  const own = { ...loop(99, 'open'), body: body(first.work) };
  const otherSite = 'https://b.test/';
  declareSite({ site: otherSite, runs: root });
  const other = hit(12, 'open', failureRecord(both, otherSite)?.marker, LOOP_DISCLOSURE);
  declareSite({ site, runs: root });
  const planned = `planned:${repos[importer].github}/${signature}`;
  for (const [name, current, hits, expected, related] of [
    ['a hand-written issue does not lend its Cook cap', both, [unrelated], planned, unrelated.url],
    ['one surviving fault keeps the issue after class renumbering', remaining, [own], own.url],
    ['a record from another site is only related', both, [other], planned, other.url],
    ['a finding with no failure list still uses the signature', finding(), [unrelated], unrelated.url],
    ['a previous record for a different fault does not lend history', finding([{ ...heading, missing: ['padding-top 0px'] }]), [own], planned, own.url],
  ]) await t.test(name, () => {
    const record = failureRecord(current, site);
    assert.equal(ownIssue(hits, signature, site, [importer], ['loop-bot'], undefined, record)?.url ?? planned, expected);
    const result = triage([current], { hits });
    assert.equal(result.decisions[0].issue_url, expected);
    if (related) {
      assert.ok(body(result.work).includes(related));
      assert.notEqual(result.decisions[0].type, 'design');
    }
  });

  await t.test('a named reroute stays tracked on the next pass', () => {
    const target = { ...unrelated, body: 'The same fault in a hand-written issue.' };
    view(own, [note(loopCookNote('wf-cook-i1-n0-a1', `Decision: reroute ${target.url}`, { site, instance: 'wf' }))]);
    view(target, []);
    assert.equal(triage([both], { hits: [own] }).decisions[0].issue_url, target.url);
    view(target, [note(`${REROUTE_NOTICE}\n${rerouteScope({ site, from: own.url, signature })}`)]);
    // The original issue may be missing from search results on a later pass.
    assert.equal(triage([remaining], { dryRun: false }).tracked[0].issue_url, target.url);
    const edited = fs.readFileSync(path.join(root, 'edited-body'), 'utf8');
    assert.ok(edited.includes(failureRecord(remaining, site).marker));
    assert.ok(!edited.includes(failureRecord(both, site).marker));
  });
});

test('triage neither confirms nor cooks a finding with a held pull request', (t) => {
  const { root, triage } = triagePass(t);
  const issue = loop(7, 'open');
  const pr = { url: issue.url.replace('/issues/', '/pull/'), number: 7, headRefName: 'fix/issue-7-demo', headRefOid: 'a'.repeat(40),
    author: { login: 'loop-bot' }, isCrossRepository: false, headRepositoryOwner: { login: repos[importer].github.split('/')[0] } };
  // Confirm, not triage, measures bounded performance fixes.
  const finding = { signature, stage: 'performance', check: 'page_compile', subject: 'page compile',
    owner_repo: importer, severity: 'blocker', measured: true, occurrences: [{ evidence: { page: '/', measure: { limit: 100 } } }] };
  const run = (...bodies) => {
    fs.writeFileSync(path.join(root, 'pr-comments.json'), JSON.stringify({ comments: bodies.map((body, i) => ({
      body, author: pr.author, createdAt: `2026-01-0${i + 1}T00:00:00Z`,
    })) }));
    const { work, ...plan } = triage([finding], { hits: [issue], pulls: [pr] });
    return { ...plan, tracked: JSON.parse(fs.readFileSync(path.join(work, 'triage.json'), 'utf8')).tracked };
  };
  for (const scope of ['', ` ${site}`]) {
    const hold = `Decision: hold${scope}`;
    const held = run(hold);
    assert.deepEqual(held.tracked[0].held_on, [pr.url]);
    assert.equal(held.decisions[0].held, true);
    assert.equal(held.tracked[0].head_check, undefined);
    assert.deepEqual(held.cook_items, []);
    const released = run(hold, `Decision: release${scope}`);
    assert.equal(released.tracked[0].held_on, undefined);
    assert.equal(released.decisions[0].type, 'confirm_existing');
  }
});

// SSI#4115: one cause left two checks unmeasured with the same error, and each
// finding got its own Cook on the same function.
test('unmeasured findings that recorded the same error share one Cook', async (t) => {
  const { root, triage } = triagePass(t);
  const corpus = path.join(root, 'corpus');
  fs.mkdirSync(corpus);
  const unsaved = 'Editor did not save the probe edit';
  const gap = (id, check, ...evidence) => ({
    signature: id.repeat(12), stage: 'editability', check, subject: check, owner_repo: importer, severity: 'blocker', measured: false,
    occurrences: evidence.map((value) => ({ route: null, width: 1440, evidence: value })),
  });
  const controls = gap('a', 'editor_block_controls', unsaved);
  const image = gap('b', 'editor_saved_image', { image: 'img:/a.svg', error: unsaved });
  const [A, B, C] = ['a', 'b', 'c'].map((id) => id.repeat(12));
  const issue = (id, number) => ({ ...loop(number, 'open'), body: `Loop signature: \`${id.repeat(12)}\`\n${LOOP_DISCLOSURE}` });
  const refused = { url: `https://github.com/${repos[importer].github}/pull/91`, number: 91, headRefName: 'fix/issue-7-editor', headRefOid: 'e'.repeat(40), isDraft: false,
    mergeable: 'MERGEABLE', statusCheckRollup: [], closingIssuesReferences: [{ number: 7 }], author: { login: 'loop-bot' }, isCrossRepository: false, headRepositoryOwner: { login: 'Automattic' } };
  // Each Cook as the signatures its gate checks.
  for (const [name, findings, cooks, options = {}] of [
    ['the same error, as text and in an object', [controls, image], [[A, B]]],
    ['three findings with the same error', [controls, image, gap('c', 'editor_saved_text', unsaved)], [[A, B, C]]],
    ['a shared Cook spends one of the pass\'s Cooks', [controls, image, gap('c', 'theme_checks', 'Timeout')], [[A, B], [C]], { options: ['--max-cooks', '2'] }],
    ['different errors stay separate', [controls, gap('b', 'editor_saved_image', { image: 'img:/a.svg', error: 'Timeout' })], [[A], [B]]],
    ['a finding with a further error stays separate', [gap('a', 'editor_block_controls', unsaved, 'Timeout'), image], [[A], [B]]],
    ['evidence without an error stays separate', [gap('a', 'page_weight', { imported: 'not served' }), gap('b', 'visual_parity', { imported: 'not served' })], [[A], [B]]],
    ['a measured finding with the same text is not a tools repair', [controls, { ...image, measured: true, owner_repo: 'data-liberation-agent' }], [[A]], { tools: true }],
    ['findings on one issue still get one Cook', [controls, gap('b', 'editor_saved_image', 'Timeout')], [[A]], { hits: [{ ...issue('a', 7), body: `${issue('a', 7).body}\n${issue('b', 7).body}` }] }],
    ['a refused fix is reworked for every finding', [controls, image], [[A, B]], { hits: [issue('a', 7), issue('b', 8)], pulls: [refused], task: refused.url }],
    ['without a corpus nothing cooks', [controls, image], [], { corpus: false }],
  ]) await t.test(name, () => {
    const { tools, task, corpus: configured = true, options: flags = [], ...inputs } = options;
    const { cook_items } = triage(findings, { ...inputs, options: [...flags, ...(configured ? ['--corpus', corpus] : [])] });
    const items = cook_items.filter((item) => !tools || item.lane === 'tools');
    assert.deepEqual(items.map(({ repro }) => [...repro[0].matchAll(/--signature (\S+)/g)].map((m) => m[1])), cooks);
    if (task) assert.equal(items[0].task_url, task);
    for (const [n, signatures] of cooks.entries()) {
      const prompt = fs.readFileSync(items[n].prompt.slice(1), 'utf8');
      const acceptance = prompt.slice(prompt.indexOf('Done looks like:'));
      for (const { signature: id, check } of findings) {
        const affected = signatures.length > 1 && signatures.includes(id);
        assert.equal(prompt.includes(`${check} on ${check} (${id})`), affected, `${check} in the prompt`);
        assert.equal(acceptance.includes(`\`${check}\` (\`${id}\`)`), affected, `${check} in the acceptance`);
      }
      assert.deepEqual((items[n].shared || []).map((other) => other.signature), signatures.slice(1));
    }
  });
});

test('triage shares a Cook for the same signed shift on the same source route', async (t) => {
  const { root, triage } = triagePass(t);
  const corpus = path.join(root, 'corpus');
  fs.mkdirSync(corpus);
  for (const route of ['', 'source', 'other']) {
    const dir = path.join(root, new URL(site).hostname, 'website', route);
    fs.mkdirSync(dir, { recursive: true });
    fs.writeFileSync(path.join(dir, 'index.html'), '<h1>Demo</h1>');
  }
  const finding = (id, subject, width, evidence, source_route = '/source/', measured = true) => ({
    signature: id.repeat(12), stage: 'materialization', check: 'visual_parity', subject,
    owner_repo: importer, severity: 'blocker', measured,
    occurrences: [{ route: '/', source_route, width, evidence }],
  });
  const height = finding('a', 'first_divergence:page_height', 768, { failures: ['page height 970px !== source 1000px (Δ-30)'] });
  const text = (y, route) => finding('b', 'first_divergence:text_position', 1440, { failures: [`text position differs for 1 matched text run(s): "Text" source (10,100), copy (20,${y})`] }, route);
  const captured = (finding) => ({ ...finding, stage: 'capture', check: 'capture_visual_parity', measurement: 'visual_parity', owner_repo: client.owner_repo });
  for (const [name, first, second, actions] of [
    ['same source route and shift across widths', height, text(70), ['cook', 'wait']],
    ['capture-owned shifts share a Cook', captured(height), captured(text(70)), ['cook', 'wait']],
    ['capture and import shifts do not share a Cook', captured(height), text(70), ['cook', 'cook']],
    ['image position shares the shift even when its size differs', height, finding('b', 'image_geometry', 390, { failures: ['image geometry differs for 1 matched image(s): img:/demo.svg source 80x64 at (0,100), copy 120x50 at (20,70)'] }), ['cook', 'wait']],
    ['opposite shifts on the same route', height, text(130), ['cook', 'cook']],
    ['horizontal-only shifts do not share a Cook', { ...text(100), signature: height.signature }, text(100), ['cook', 'cook']],
    ['same shift on different source routes', height, text(70, '/other/'), ['cook', 'cook']],
    ['same error in unmeasured findings', finding('a', 'gap_a', 768, 'Timeout', '/', false), finding('b', 'gap_b', 1440, { error: 'Timeout' }, '/other/', false), ['tools_cook', 'wait']],
  ]) await t.test(name, () => {
    const { decisions, cook_items } = triage([first, second], { options: ['--corpus', corpus] });
    assert.deepEqual(decisions.map(({ type }) => type), actions);
    const shared = actions[1] === 'wait';
    assert.deepEqual(cook_items.map(({ signature }) => signature), shared ? [first.signature] : [first.signature, second.signature]);
    if (!shared) return;
    assert.equal(decisions[1].shared_with, decisions[0].issue_url);
    assert.equal(decisions[1].deferred, undefined);
    const prompt = fs.readFileSync(cook_items[0].prompt.slice(1), 'utf8');
    assert.ok(prompt.includes(second.signature) && prompt.includes(`at ${second.occurrences[0].width}px`));
  });
});

test('triage follows the newest site decision across records and shows both sides of a return', async (t) => {
  const { root, triage } = triagePass(t);
  const engine = 'blocks-engine';
  const owner = { ...loop(7, 'open'), url: `https://github.com/${repos[engine].github}/issues/7`, repository: { name: engine } };
  const peer = loop(8, 'open');
  const finding = { signature, stage: 'theme', check: 'demo_check', subject: 'demo', owner_repo: engine, severity: 'blocker', occurrences: [{ evidence: {} }] };
  const out = `Decision: reroute ${importer}`;
  const back = `Decision: reroute ${repos[engine].github}#7`;
  const note = (day, body) => ({ author: { login: 'loop-bot' }, createdAt: `2026-12-${day}T00:00:00Z`, body });
  const cook = (day, decision, on = site, instance = `wf-${day}`) => note(day, loopCookNote(`${instance}-cook-i1-n0-a1`, decision, { site: on, instance }));
  const design = (day) => note(day, `${DESIGN_NOTICE}\n${designScope({ site, instance: `wf-${day}` })}`);
  const track = (day, from) => note(day, `${REROUTE_NOTICE}\n${rerouteScope({ site, from, signature })}`);
  const arrival = track('02', owner.url);
  const closedPeer = { ...peer, state: 'closed' };
  const toTools = `Decision: reroute ${importer}/lab/import-loop`;
  const closedNotes = [design('01'), cook('02', 'Decision: narrow', site, 'wf-01'), cook('03', toTools)];
  for (const [name, ownerNotes, peerNotes, type, target, hits = [owner, peer], round] of [
    ['newer decision on the other record', [cook('01', out)], [cook('03', back)], 'cook', owner.url],
    ['a named record without the signature in its body', [cook('01', `Decision: reroute ${peer.url}`)], [cook('03', back)], 'cook', owner.url, [owner]],
    ['the other record cannot decide for another site', [cook('01', out)], [cook('03', back, 'https://b.test/')], 'cook', peer.url],
    ['guidance clears the newer decision on its record', [cook('01', out)], [cook('03', back), note('04', 'Keep this in the importer.')], 'cook', peer.url],
    ['ordinary return opens a design round at its source', [cook('01', out)], [arrival, cook('03', back)], 'design', peer.url],
    ['design can send it back', [cook('01', out)], [arrival, cook('03', back), design('04'), cook('05', back, site, 'wf-04')], 'cook', owner.url],
    ['narrowing replaces the return without reviving the older reroute', [cook('01', out)], [arrival, cook('03', back), design('04'), cook('05', 'Decision: narrow', site, 'wf-04')], 'cook', peer.url],
    ['exhausted reroute rounds leave the blocker active', [design('01'), cook('02', out, site, 'wf-01'), track('06', peer.url), cook('07', out)], [arrival, design('04'), cook('05', back, site, 'wf-04')], 'wait', owner.url],
    ['a new defect with the same signature cooks at its owner', [], closedNotes, 'cook', owner.url, [owner, closedPeer]],
    ['a closed record does not spend another issue’s design rounds', [track('05', peer.url), cook('06', out)], closedNotes, 'design', owner.url, [owner, closedPeer], 1],
    ['reopening the same defect keeps its decisions and rounds', [], closedNotes, 'design', peer.url, [closedPeer], 2],
  ]) await t.test(name, () => {
    for (const [issue, comments] of [[owner, ownerNotes], [hits.find(({ url }) => url === peer.url) ?? peer, peerNotes]]) {
      fs.writeFileSync(path.join(root, `view-${issue.number}.json`), JSON.stringify({ ...issue, comments }));
    }
    // A previous pass tracked the named issue before it reported a decision.
    if (!hits.some(({ url }) => url === peer.url)) {
      fs.writeFileSync(path.join(root, `view-${peer.number}.json`), JSON.stringify({ ...peer, body: 'Demo issue', comments: [] }));
      triage([finding], { hits });
      fs.writeFileSync(path.join(root, `view-${peer.number}.json`), JSON.stringify({ ...peer, body: 'Demo issue', comments: peerNotes }));
    }
    const { decisions: [decision], cook_items } = triage([finding], { hits });
    assert.deepEqual([decision.type, decision.issue_url], [type, target]);
    if (type === 'wait') assert.equal(decision.reason, 'design rounds exhausted after reroutes');
    if (peerNotes === closedNotes) {
      assert.deepEqual(cook_items.map(({ repo, task_url }) => [repo, task_url]), [[target === owner.url ? engine : importer, target]]);
      assert.equal(decision.round, round);
      const prompt = fs.readFileSync(cook_items[0].prompt.slice(1), 'utf8');
      assert.ok(prompt.includes(toTools), prompt);
    } else if (type === 'design') {
      const prompt = fs.readFileSync(cook_items[0].prompt.slice(1), 'utf8');
      assert.ok(prompt.includes(out) && prompt.includes(back), prompt);
    }
  });
});

// SSI#4329: the named issue is fixed, so the finding's owner is cooked again.
test('triage cooks the owner issue again once the issue its Cook named is fixed', async (t) => {
  const { root, released, unreleased, triage } = triagePass(t);
  const engine = 'blocks-engine';
  const ownerIssue = `https://github.com/${repos[engine].github}/issues/7`;
  const finding = {
    signature, stage: 'materialization', check: 'page_weight', subject: 'page weight',
    owner_repo: engine, severity: 'blocker', measured: true, occurrences: [{ evidence: {} }],
  };
  const run = 'wf-o-cook-i1-n0-a1';
  const decision = `Decision: reroute ${repos[importer].github}#8 — it blocks every fix here.`;
  const view = (number, data) => fs.writeFileSync(path.join(root, `view-${number}.json`), JSON.stringify(data));
  view(7, { comments: [{ author: { login: 'loop-bot' }, createdAt: '2026-12-24T15:10:00Z', body: loopCookNote(run, decision, { site, instance: 'wf-o' }) }] });
  const fix = `https://github.com/${repos[importer].github}/pull/90`;
  const named = (stateReason) => view(8, { url: url(8), number: 8, state: 'CLOSED', stateReason, closedAt: '2026-12-24T15:24:24Z', author: { login: 'loop-bot' }, comments: [],
    closedByPullRequestsReferences: [{ url: fix, repository: { name: importer } }] });
  // The Cook that reported the decision changed nothing.
  const scoreboard = path.join(root, 'bakery-scoreboard.jsonl');
  fs.writeFileSync(scoreboard, `${JSON.stringify({ iteration: 1, at: '2026-12-24T15:11:00Z', cooks: [{ issue: ownerIssue, signature, run, terminal: 'no_change' }] })}\n`);
  const pass = (merge) => {
    fs.rmSync(path.join(root, 'views'), { force: true });
    return triage([finding], { hits: [{ ...loop(7, 'open'), url: ownerIssue, repository: { name: engine } }], merge, options: ['--iteration', '2', '--scoreboard', scoreboard] });
  };
  const filed = (work) => fs.existsSync(path.join(work, signature, 'issue.md'));

  named('COMPLETED');
  const fixed = pass(released);
  assert.equal(filed(fixed.work), false);
  assert.deepEqual(fixed.decisions.map(({ type, record, issue_url }) => [type, record, issue_url]), [['cook', 'track', ownerIssue]]);
  assert.deepEqual(fixed.cook_items.map((item) => [item.repo, item.task_url]), [[engine, ownerIssue]]);
  const prompt = fs.readFileSync(fixed.cook_items[0].prompt.slice(1), 'utf8');
  assert.ok(prompt.includes(decision) && prompt.includes(`${url(8)} is fixed (${fix})`), prompt);
  assert.ok(prompt.indexOf(decision) < prompt.indexOf(`${url(8)} is fixed`));
  assert.equal(fs.readFileSync(path.join(root, 'views'), 'utf8').split('\n').filter((viewed) => viewed === url(8)).length, 1);

  const waiting = pass(unreleased);
  assert.equal(filed(waiting.work), false);
  assert.deepEqual(waiting.cook_items, []);
  assert.deepEqual(waiting.decisions.map(({ type, record, issue_url, awaiting_release }) => [type, record, issue_url, awaiting_release.pr]), [['wait', 'awaiting_release', ownerIssue, fix]]);

  named('NOT_PLANNED');
  const refused = pass(released);
  assert.equal(filed(refused.work), true);
  assert.deepEqual(refused.decisions.map(({ record }) => record), ['reroute']);
});
