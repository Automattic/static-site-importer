import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';

const loop = new URL('../', import.meta.url);
const repos = JSON.parse(fs.readFileSync(new URL('repos.json', loop)));
const github = repos['static-site-importer'].github;
const origin = `https://github.com/${github}`;
const pr = (n) => `${origin}/pull/${n}`;
const issue = (n) => `${origin}/issues/${n}`;
const head = (n) => String(n).repeat(40);

// Reuse triage's exact-head measurements, just as a pass with unchanged heads
// does. Run the real confirm CLI; stand in for the remote GitHub/Cook data.
test('confirm lands confirmed Cook PRs and records partial ship results', (t) => {
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'loop-confirm-'));
  t.after(() => fs.rmSync(root, { recursive: true, force: true }));
  for (const repo of Object.values(repos)) {
    const clone = path.join(root, 'clones', repo.github.split('/')[1]);
    fs.mkdirSync(clone, { recursive: true });
    execFileSync('git', ['init', '-q', clone]);
  }
  const tracked = Array.from({ length: 8 }, (_, i) => {
    const n = i + 1;
    return {
      signature: `finding-${n}`, issue_url: issue(n), repo: 'static-site-importer', lane: 'tools',
      ...(n === 6 ? { lane: 'product' } : { tools_check: { head: head(n), verdict: { pass: n !== 5 } } }),
    };
  });
  const triage = path.join(root, 'triage.json');
  fs.writeFileSync(triage, JSON.stringify({ tracked, reimport: { capture: root } }));
  const homeboyLog = path.join(root, 'homeboy.jsonl');
  const fake = (name, source) => fs.writeFileSync(path.join(root, name), `#!/usr/bin/env node\n${source}`, { mode: 0o755 });
  fake('gh', `
    const a = process.argv.slice(2);
    const numbers = ${JSON.stringify(tracked.map((_, i) => i + 1))};
    const login = 'loop-author';
    if (a[0] === 'api' && a.includes('user')) console.log(login);
    else if (a[0] === 'pr' && a[1] === 'list') console.log(JSON.stringify(numbers.map(n => ({
      number: n, url: ${JSON.stringify(origin)} + '/pull/' + n, headRefOid: String(n).repeat(40),
      headRefName: 'fix-issue-' + n + '-loop', mergeable: 'MERGEABLE', author: { login }, isCrossRepository: false,
      headRepositoryOwner: { login: ${JSON.stringify(github.split('/')[0])} },
    }))));
    else if (a[0] === 'pr' && a[1] === 'view') {
      const n = Number(a[2].split('/').at(-1));
      const sha = String(n).repeat(40);
      console.log(JSON.stringify({ headRefOid: n === 8 ? 'moved' : sha }));
    } else throw Error(a.join(' '));
  `);
  fake('homeboy', `
    require('node:fs').appendFileSync(${JSON.stringify(homeboyLog)}, JSON.stringify(process.argv.slice(2)) + '\\n');
    const a = process.argv.slice(2);
    const result = (data) => console.log(JSON.stringify({ schema: 'homeboy/command-result/v3', data }));
    if (a[0] === 'agent-task' && a[1] === 'history') {
      const pr = a[a.indexOf('--task-url') + 1];
      const n = Number(pr.split('/').at(-1));
      result({ entries: [{ cook_id: 'targeted-only', pr_url: pr, kind: 'cook', outcome: 'no_change' },
        ...(n === 7 ? [] : [{ cook_id: 'cook-' + n, pr_url: pr, kind: 'attempt', outcome: 'published' }])] });
    } else if (a[0] === 'agent-task' && a[1] === 'ship') {
      // SSI#3657: the landings ship waits on are recorded where corpus-pr reads them.
      const fs = require('node:fs'), dir = ${JSON.stringify(path.join(root, 'landings'))};
      fs.writeFileSync(${JSON.stringify(path.join(root, 'landings-at-ship.json'))}, JSON.stringify(fs.readdirSync(dir).map((f) => JSON.parse(fs.readFileSync(dir + '/' + f, 'utf8')))));
      const children = a.flatMap((arg, i) => arg === '--child' ? [a[i + 1].split('=')] : []);
      const states = [['merged'], ['waiting', 'checks pending', true], ['repair_requested', 'Rebase onto the PR base', true], ['blocked', 'repair budget exhausted']];
      result({ schema: 'homeboy/ship/v1', complete: false, children: children.map(([cook_id, pr], i) => ({
        cook_id, pr, merged: i === 0, state: states[i][0], operator_reason: states[i][1], ...(states[i][2] ? { timed_out: true } : {}),
      })) });
      process.exitCode = 1;
    } else throw Error(a.join(' '));
  `);
  const work = path.join(root, 'confirm');
  const outputPath = path.join(root, 'step.json');
  const env = { ...process.env, PATH: `${root}${path.delimiter}${process.env.PATH}`, HOMEBOY_STEP_OUTPUT: outputPath,
    HOMEBOY_NOTIFICATION_TRANSPORT: 'test.transport', HOMEBOY_NOTIFICATION_ROUTE: 'test-route' };
  const run = (...extra) => {
    execFileSync(process.execPath, [fileURLToPath(new URL('confirm.mjs', loop)), '--triage', triage,
      '--blocks-engine', path.join(root, 'clones', 'blocks-engine'), '--work', work, ...extra], { env, stdio: 'pipe' });
    const output = JSON.parse(fs.readFileSync(path.join(work, 'confirm.json')));
    assert.deepEqual(output, JSON.parse(fs.readFileSync(outputPath)));
    return output;
  };
  assert.deepEqual(run().merged, []);
  assert.equal(fs.existsSync(homeboyLog), false);
  const output = run('--merge', '1');
  const calls = fs.readFileSync(homeboyLog, 'utf8').trim().split('\n').map(JSON.parse);
  assert.deepEqual(calls.filter((a) => a[1] === 'history').map((a) => a[a.indexOf('--task-url') + 1]), [1, 2, 3, 4, 7].map(pr));
  const batches = calls.filter((a) => a[1] === 'ship');
  assert.equal(batches.length, 1);
  const [batch] = batches;
  assert.deepEqual(batch.flatMap((arg, i) => arg === '--child' ? [batch[i + 1]] : []), [1, 2, 3, 4].map((n) => `cook-${n}=${pr(n)}`));
  for (const [flag, value] of [['--required-check', 'import-loop/corpus'], ['--notification-transport', 'test.transport'], ['--notification-route', 'test-route']]) {
    assert.equal(batch[batch.indexOf(flag) + 1], value);
  }
  const atShip = JSON.parse(fs.readFileSync(path.join(root, 'landings-at-ship.json')));
  assert.deepEqual(atShip.map(({ repo, pr, head }) => [repo, pr, head]).sort(), [1, 2, 3, 4].map((n) => [github, pr(n), head(n)]));
  assert.deepEqual(fs.readdirSync(path.join(root, 'landings')), [], 'confirm clears its landings once ship returns');
  assert.deepEqual(output.confirmed.map((v) => v.pr), [1, 2, 3, 4, 7, 8].map(pr));
  assert.deepEqual(output.refuted.map((v) => v.pr), [pr(5)]);
  assert.deepEqual(output.unconfirmed.map((v) => v.pr), [pr(6)]);
  assert.deepEqual(output.merged, [`${github}#1`]);
  assert.deepEqual(output.landing.map(({ pr, state }) => [pr, state]),
    [[pr(1), 'merged'], [pr(2), 'waiting'], [pr(3), 'repair_requested'], [pr(4), 'blocked'], [pr(7), 'blocked'], [pr(8), 'waiting']]);
  assert.equal(output.landing[1].reason, 'checks pending');
  assert.equal(output.landing[2].reason, 'Rebase onto the PR base');
  assert.equal(output.landing[3].reason, 'repair budget exhausted');
  assert.deepEqual(output.landing.slice(0, 4).map(({ timed_out }) => timed_out), [false, true, true, false]);
});
