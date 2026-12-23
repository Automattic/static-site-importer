// SSI#4138: a loop signature names a kind of finding, so triage reopened fixed
// hand-written bugs for unrelated findings. Only the loop's own closed record
// is reopened; closed hand-written issues are linked from a new one.
import assert from 'node:assert/strict';
import test from 'node:test';
import { execFileSync, spawnSync } from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { LOOP_DISCLOSURE, rerouteScope } from '../lib.mjs';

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

test('triage reopens only the loop\'s own closed record for a signature', async (t) => {
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'triage-closed-'));
  t.after(() => fs.rmSync(root, { recursive: true, force: true }));
  const clone = (repo) => path.join(root, 'clones', repos[repo].github.split('/')[1]);
  for (const repo of ['blocks-engine', importer, client.owner_repo]) fs.mkdirSync(clone(repo), { recursive: true });
  const git = (...argv) => execFileSync('git', ['-C', clone(importer), '-c', 'user.name=loop', '-c', 'user.email=loop@example.test', '-c', 'commit.gpgsign=false', ...argv], { encoding: 'utf8' }).trim();
  git('init', '-q');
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
  const findings = path.join(root, 'findings.json');
  fs.writeFileSync(findings, JSON.stringify({ url: site, findings: [{
    signature, stage: 'materialization', check: 'page_weight', subject: 'page weight',
    owner_repo: importer, severity: 'blocker', measured: true, occurrences: [{ evidence: {} }],
  }] }));
  const hitsFile = path.join(root, 'hits.json');
  const mergeFile = path.join(root, 'merge');
  const fix = `https://github.com/${repos[importer].github}/pull/90`;
  fs.writeFileSync(path.join(root, 'gh'), `#!/bin/sh
case "$1 $2" in
  'api --hostname') echo loop-bot ;;
  'api repos/'*) echo ${release} ;;
  'search issues') cat '${hitsFile}' ;;
  'issue view') echo '{"comments":[],"closedByPullRequestsReferences":[{"url":"${fix}","repository":{"name":"${importer}"}}]}' ;;
  'pr view') echo '{"url":"${fix}","state":"MERGED","mergedAt":"2026-12-06T06:28:34Z","mergeCommit":{"oid":"'"$(cat '${mergeFile}')"'"}}' ;;
  'pr list') echo '[]' ;;
  *) echo "Unexpected gh call: $*" >&2; exit 1 ;;
esac
`, { mode: 0o755 });

  const planned = `planned:${repos[importer].github}/${signature}`;
  for (const [index, [name, hits, merge, record, issue, related = []]] of [
    ['no issue files', [], released, 'file', planned],
    ['a closed loop-filed issue reopens', [loop(2, 'closed')], released, 'reopen', url(2)],
    ['a closed loop-filed issue is found behind a hand-written one', [hand(3, 'closed'), loop(2, 'closed')], released, 'reopen', url(2)],
    ['an open hand-written issue is tracked before a closed loop-filed one', [loop(2, 'closed'), hand(3, 'open')], released, 'track', url(3)],
    ['this site\'s closed rerouted issue reopens', [hand(3, 'closed'), scoped(4, 'closed')], released, 'reopen', url(4)],
    ['closed hand-written issues are linked from a new record', [hand(3, 'closed'), quoting(5, 'closed'), scoped(6, 'closed', 'https://b.test/')], released, 'file', planned, [url(3), url(5)]],
    ['a closed loop-filed issue awaits its release', [loop(2, 'closed')], unreleased, 'awaiting_release', url(2)],
    ['a closed hand-written issue awaits its release', [hand(3, 'closed')], unreleased, 'awaiting_release', url(3)],
  ].entries()) await t.test(name, () => {
    fs.writeFileSync(hitsFile, JSON.stringify(hits));
    fs.writeFileSync(mergeFile, merge);
    const work = path.join(root, `work-${index}`);
    fs.mkdirSync(path.join(work, `engine-${release}`, 'php-transformer'), { recursive: true });
    const run = spawnSync(process.execPath, [path.join(here, 'triage.mjs'), '--dry-run', '--findings', findings,
      '--source', root, '--blocks-engine', clone('blocks-engine'), '--trunk', release, '--ssi-zip', zip, '--iteration', '1', '--work', work], {
      encoding: 'utf8', env: { ...process.env, PATH: `${root}${path.delimiter}${process.env.PATH}`, LOOP_RUNS_DIR: root, IMPORT_LOOP_STUDIO: path.join(root, 'studio') },
    });
    assert.equal(run.status, 0, run.stderr || run.error?.message);
    const [decision] = JSON.parse(run.stdout).decisions;
    assert.deepEqual([decision.record, decision.issue_url], [record, issue]);
    const filed = path.join(work, signature, 'issue.md');
    assert.equal(fs.existsSync(filed), record === 'file');
    if (record !== 'file') return;
    const body = fs.readFileSync(filed, 'utf8');
    assert.deepEqual(body.match(/https:\/\/github\.com\/\S+\/issues\/\d+/g) ?? [], related);
    assert.ok(body.split('\n').includes(LOOP_DISCLOSURE), 'the next pass recognises the new record');
  });
});
