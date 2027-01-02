import assert from 'node:assert/strict';
import { execFileSync, spawnSync } from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { headDir, stageGateTools } from '../lib.mjs';

const loop = new URL('../', import.meta.url);
const repos = JSON.parse(fs.readFileSync(new URL('repos.json', loop)));
const github = repos['static-site-importer'].github;
const origin = `https://github.com/${github}`;
const pr = (n) => `${origin}/pull/${n}`;
const issue = (n) => `${origin}/issues/${n}`;
const head = (n) => n.toString(16).repeat(40);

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
  const historyCases = [
    { n: 1, slow: 1, attempts: 2, state: 'merged' },
    { n: 7, slow: 0, attempts: 1, state: 'blocked', reason: 'no recorded Cook publication for this PR' },
    { n: 9, slow: 2, attempts: 2, state: 'blocked', reason: 'spawnSync homeboy ETIMEDOUT' },
  ];
  const url = 'https://startbootstrap.github.io/startbootstrap-agency/';
  const tracked = Array.from({ length: 11 }, (_, i) => {
    const n = i + 1;
    return {
      signature: `finding-${n}`, issue_url: issue(n), repo: 'static-site-importer', lane: 'tools',
      ...(n === 6 ? { lane: 'product' } : { tools_check: { head: head(n), verdict: { pass: n !== 5 } } }),
    };
  });
  const triage = path.join(root, 'triage.json');
  fs.writeFileSync(triage, JSON.stringify({ url, tracked, reimport: { capture: root } }));
  const homeboyLog = path.join(root, 'homeboy.jsonl');
  const fake = (name, source) => fs.writeFileSync(path.join(root, name), `#!/usr/bin/env node\n${source}`, { mode: 0o755 });
  fake('gh', `
    const a = process.argv.slice(2);
    const numbers = ${JSON.stringify(tracked.map((_, i) => i + 1))};
    const login = 'loop-author';
    if (a[0] === 'api' && a.includes('user')) console.log(login);
    else if (a[0] === 'api' && a.some(arg => arg.includes('/pulls?state=open'))) console.log('[[]]');
    else if (a[1] === 'list' && a.includes('merged')) console.log('[]');
    else if (a[0] === 'pr' && a[1] === 'list') console.log(JSON.stringify(numbers.map(n => ({
      number: n, url: ${JSON.stringify(origin)} + '/pull/' + n, headRefOid: n.toString(16).repeat(40),
      headRefName: 'fix-issue-' + n + '-loop', mergeable: 'MERGEABLE', author: { login }, isCrossRepository: false,
      headRepositoryOwner: { login: ${JSON.stringify(github.split('/')[0])} },
    }))));
    else if (a[0] === 'pr' && a[1] === 'view') {
      const n = Number(a[2].split('/').at(-1));
      const sha = n.toString(16).repeat(40);
      console.log(JSON.stringify({ headRefOid: n === 8 ? 'moved' : sha, comments: [] }));
    } else if (a[0] === 'issue' && a[1] === 'view' && a[3] === '--json' && a[4] === 'comments') {
      const n = Number(a[2].split('/').at(-1));
      if (n === 11) {
        console.error('HTTP 403: cannot read comments');
        process.exit(1);
      }
      // The hold was posted after triage wrote its snapshot.
      const hold = { body: ${JSON.stringify(`Decision: hold ${url}`)}, author: { login } };
      console.log(JSON.stringify({ comments: n === 10 ? [hold] : n === 1 ? [{ ...hold, author: { login: 'outsider' } }] : [] }));
    } else throw Error(a.join(' '));
  `);
  fake('homeboy', `
    const fs = require('node:fs'), log = ${JSON.stringify(homeboyLog)};
    fs.appendFileSync(log, JSON.stringify(process.argv.slice(2)) + '\\n');
    const a = process.argv.slice(2);
    const result = (data) => console.log(JSON.stringify({ schema: 'homeboy/command-result/v3', data }));
    if (a[0] === 'agent-task' && a[1] === 'history') {
      const pr = a[a.indexOf('--task-url') + 1];
      const n = Number(pr.split('/').at(-1));
      const slow = ${JSON.stringify(historyCases.map(({ n, slow }) => [n, slow]))}.find(([id]) => id === n)?.[1] ?? 0;
      const attempts = fs.readFileSync(log, 'utf8').trim().split('\\n').map(JSON.parse).filter((args) => args[1] === 'history' && args.includes(pr)).length;
      const answer = () => result({ entries: [{ cook_id: 'targeted-only', pr_url: pr, kind: 'cook', outcome: 'no_change' },
        ...(n === 7 ? [] : [{ cook_id: 'cook-' + n, pr_url: pr, kind: 'attempt', outcome: 'published' }])] });
      if (attempts <= slow) setTimeout(answer, 60_000);
      else answer();
    } else if (a[0] === 'agent-task' && a[1] === 'ship') {
      // SSI#3657: the landings ship waits on are recorded where corpus-pr reads them.
      const dir = ${JSON.stringify(path.join(root, 'landings'))};
      fs.writeFileSync(${JSON.stringify(path.join(root, 'landings-at-ship.json'))}, JSON.stringify(fs.readdirSync(dir).map((f) => JSON.parse(fs.readFileSync(dir + '/' + f, 'utf8')))));
      const children = a.flatMap((arg, i) => arg === '--child' ? [a[i + 1].split('=')] : []);
      const states = [['merged'], ['waiting', 'checks pending', true], ['repair_requested', 'Rebase onto the PR base', true], ['blocked', 'repair budget exhausted']];
      result({ schema: 'homeboy/ship/v1', complete: false, children: children.map(([cook_id, pr], i) => {
        const [state, operator_reason, timed_out] = states[i] ?? ['blocked'];
        return { cook_id, pr, merged: i === 0, state, operator_reason, timed_out };
      }) });
      process.exitCode = 1;
    } else throw Error(a.join(' '));
  `);
  const work = path.join(root, 'confirm');
  const outputPath = path.join(root, 'step.json');
  const env = { ...process.env, PATH: `${root}${path.delimiter}${process.env.PATH}`, HOMEBOY_STEP_OUTPUT: outputPath,
    IMPORT_LOOP_HISTORY_TIMEOUT_MS: '3000', HOMEBOY_NOTIFICATION_TRANSPORT: 'test.transport', HOMEBOY_NOTIFICATION_ROUTE: 'test-route' };
  const run = (...extra) => {
    execFileSync(process.execPath, [fileURLToPath(new URL('confirm.mjs', loop)), '--triage', triage,
      '--blocks-engine', path.join(root, 'clones', 'blocks-engine'), '--work', work, ...extra], { env, stdio: 'pipe', timeout: 30_000 });
    const output = JSON.parse(fs.readFileSync(path.join(work, 'confirm.json')));
    assert.deepEqual(output, JSON.parse(fs.readFileSync(outputPath)));
    return output;
  };
  assert.deepEqual(run().merged, []);
  assert.equal(fs.existsSync(homeboyLog), false);
  const output = run('--merge', '1');
  const calls = fs.readFileSync(homeboyLog, 'utf8').trim().split('\n').map(JSON.parse);
  const history = calls.filter((a) => a[1] === 'history').map((a) => a[a.indexOf('--task-url') + 1]);
  for (const { n, attempts, state, reason } of historyCases) {
    assert.equal(history.filter((url) => url === pr(n)).length, attempts, `history attempts for PR ${n}`);
    const outcome = output.landing.find((v) => v.pr === pr(n));
    assert.deepEqual([outcome.state, outcome.reason], [state, reason], `landing outcome for PR ${n}`);
  }
  assert.deepEqual(history.filter((url) => !historyCases.some(({ n }) => url === pr(n))), [2, 3, 4].map(pr));
  const batches = calls.filter((a) => a[1] === 'ship');
  assert.equal(batches.length, 1);
  assert.deepEqual(batches[0], [
    'agent-task', 'ship', '--required-check', 'import-loop/corpus', '--timeout-seconds', '3000',
    ...[1, 2, 3, 4].flatMap((n) => ['--child', `cook-${n}=${pr(n)}`]),
    '--notification-transport', 'test.transport', '--notification-route', 'test-route',
  ]);
  const atShip = JSON.parse(fs.readFileSync(path.join(root, 'landings-at-ship.json')));
  assert.deepEqual(atShip.map(({ repo, pr, head }) => [repo, pr, head]).sort(), [1, 2, 3, 4].map((n) => [github, pr(n), head(n)]));
  assert.deepEqual(fs.readdirSync(path.join(root, 'landings')), [], 'confirm clears its landings once ship returns');
  assert.deepEqual(output.confirmed.map((v) => v.pr), [1, 2, 3, 4, 7, 8, 9, 10, 11].map(pr));
  assert.deepEqual(output.refuted.map((v) => v.pr), [pr(5)]);
  assert.deepEqual(output.unconfirmed.map((v) => v.pr), [pr(6)]);
  assert.deepEqual(output.merged, [`${github}#1`]);
  assert.deepEqual(output.landing.map(({ pr, state }) => [pr, state]), [
    [pr(1), 'merged'], [pr(2), 'waiting'], [pr(3), 'repair_requested'], [pr(4), 'blocked'],
    [pr(7), 'blocked'], [pr(8), 'waiting'], [pr(9), 'blocked'], [pr(10), 'blocked'], [pr(11), 'blocked'],
  ]);
  assert.match(output.landing.find((v) => v.pr === pr(10)).reason, /hold/);
  assert.match(output.landing.find((v) => v.pr === pr(11)).reason, /could not read comments/);
  assert.equal(output.landing[1].reason, 'checks pending');
  assert.equal(output.landing[2].reason, 'Rebase onto the PR base');
  assert.equal(output.landing[3].reason, 'repair budget exhausted');
  assert.deepEqual(output.landing.slice(0, 4).map(({ timed_out }) => timed_out), [false, true, true, false]);
});

test('confirm ships a client head without posting its corpus status, but posts the transformer verdict', (t) => {
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'loop-confirm-corpus-'));
  t.after(() => fs.rmSync(root, { recursive: true, force: true }));
  for (const repo of Object.values(repos)) execFileSync('git', ['init', '-q', path.join(root, 'clones', repo.github.split('/')[1])]);
  const work = path.join(root, 'confirm'), corpus = path.join(root, 'corpus');
  const trunk = 'a'.repeat(40), release = 'v1.0.0';
  const bases = { 'blocks-engine': trunk, 'data-liberation-agent': 'b'.repeat(40), 'static-site-importer': release };
  const pulls = ['data-liberation-agent', 'blocks-engine'].map((repo, i) => {
    const number = i + 1, github = repos[repo].github;
    return { repo, github, number, url: `https://github.com/${github}/pull/${number}`, headRefOid: head(number),
      headRefName: `fix-issue-${number}-loop`, mergeable: 'MERGEABLE', author: { login: 'loop-author' }, isCrossRepository: false,
      headRepositoryOwner: { login: github.split('/')[0] } };
  });
  const tracked = pulls.map((pr) => {
    const dir = headDir(pr, pr, { base: bases[pr.repo], work });
    // The pass already prepared and measured these exact heads.
    fs.mkdirSync(dir, { recursive: true });
    if (repos[pr.repo].candidate.slot === 'client') fs.writeFileSync(`${dir}-own-tests`, '');
    const cells = [{ route: '/', width: 390, exit: 'pass' }];
    return { signature: `finding-${pr.number}`, issue_url: pr.url.replace('/pull/', '/issues/'), repo: pr.repo, cells,
      head_check: { pr: pr.url, head: pr.headRefOid, cells, collateral: { exit: 0, report: [] } } };
  });
  const triage = path.join(root, 'triage.json');
  fs.writeFileSync(triage, JSON.stringify({ tracked, trunk, bases, transformer: path.join(root, 'transformer'), reimport: { capture: root } }));
  const log = path.join(root, 'calls.jsonl');
  const fake = (name, source) => fs.writeFileSync(path.join(root, name), `#!${process.execPath}\n${source}`, { mode: 0o755 });
  fake('gh', `
    const a = process.argv.slice(2), pulls = ${JSON.stringify(pulls)};
    if (a[0] === 'api' && a.includes('user')) console.log('loop-author');
    else if (a[0] === 'api' && a.some(arg => arg.includes('/pulls?state=open'))) console.log('[[]]');
    else if (a[1] === 'list' && a.includes('merged')) console.log('[]');
    else if (a[0] === 'pr' && a[1] === 'list') console.log(JSON.stringify(pulls.filter(pr => a.includes(pr.github))));
    else if (a[0] === 'pr' && a[1] === 'view') console.log(JSON.stringify({ ...pulls.find(pr => pr.url === a[2]), comments: [] }));
    else if (a[0] === 'issue' && a[1] === 'view' && a[4] === 'comments') console.log(JSON.stringify({ comments: [] }));
    else if (a[0] === 'api' && a[1].includes('/statuses/')) require('node:fs').appendFileSync(${JSON.stringify(log)}, JSON.stringify(a) + '\\n');
    else throw Error(a.join(' '));
  `);
  fake('homeboy', `
    const a = process.argv.slice(2), pr = a.at(-1);
    if (a[1] === 'history') console.log(JSON.stringify({ data: { entries: [{ pr_url: pr, outcome: 'published', cook_id: 'cook-' + pr.split('/').at(-1) }] } }));
    else if (a[1] === 'ship') {
      require('node:fs').appendFileSync(${JSON.stringify(log)}, JSON.stringify(a) + '\\n');
      console.log(JSON.stringify({ data: { children: [] } }));
    } else throw Error(a.join(' '));
  `);
  // Supply the corpus subprocess reports without running a browser or WordPress.
  fake('node', `
    const [file, mode, ...args] = process.argv.slice(2);
    if (!file.endsWith('/corpus.mjs')) throw Error(file);
    if (mode === 'record') {
      const fs = require('node:fs'), baseline = args[args.indexOf('--baseline') + 1];
      fs.mkdirSync(baseline, { recursive: true });
      fs.writeFileSync(baseline + '/fixture.json', '{}');
    } else if (mode !== 'replay') throw Error(mode);
    console.log(JSON.stringify({ sites: [{ site: 'fixture' }] }));
  `);
  const run = spawnSync(process.execPath, [fileURLToPath(new URL('confirm.mjs', loop)), '--triage', triage,
    '--blocks-engine', path.join(root, 'clones', 'blocks-engine'), '--work', work, '--corpus', corpus, '--merge', '1'],
  { env: { ...process.env, PATH: `${root}${path.delimiter}${process.env.PATH}`, HOMEBOY_STEP_OUTPUT: path.join(root, 'step.json') }, encoding: 'utf8', timeout: 15_000 });
  assert.equal(run.status, 0, run.stderr);
  const output = JSON.parse(fs.readFileSync(path.join(work, 'confirm.json')));
  assert.deepEqual(output.confirmed.map(({ pr }) => pr), pulls.map(({ url }) => url));
  const calls = fs.readFileSync(log, 'utf8').trim().split('\n').map(JSON.parse);
  const [client, transformer] = pulls;
  assert.deepEqual(calls.filter(([command]) => command === 'api'), [[
    'api', `repos/${transformer.github}/statuses/${transformer.headRefOid}`, '-f', 'state=success',
    '-f', 'context=import-loop/corpus', '-f', 'description=no regression on 1 corpus sites',
  ]]);
  const ship = calls.find((a) => a[1] === 'ship');
  assert.equal(ship[ship.indexOf('--required-check') + 1], 'import-loop/corpus');
  assert.equal(ship[ship.indexOf('--timeout-seconds') + 1], '6300');
  assert.ok(ship.includes(`cook-1=${client.url}`));
});

test('live holds and release batches govern landing confirmed drafts', async (t) => {
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'loop-confirm-hold-'));
  t.after(() => fs.rmSync(root, { recursive: true, force: true }));
  for (const repo of Object.values(repos)) execFileSync('git', ['init', '-q', path.join(root, 'clones', repo.github.split('/')[1])]);
  const git = (...args) => execFileSync('git', ['-C', path.join(root, 'clones', 'static-site-importer'), '-c', 'user.name=loop', '-c', 'user.email=loop@example.com', ...args], { encoding: 'utf8' }).trim();
  git('commit', '-qm', 'fix', '--allow-empty');
  const fix = git('rev-parse', 'HEAD');
  git('commit', '-qm', 'batch', '--allow-empty');
  const batch = { url: pr(99), headRefName: 'release/next', mergeCommit: { oid: git('rev-parse', 'HEAD') } };
  const unrelated = git('commit-tree', 'HEAD^{tree}', '-m', `Includes ${pr(1)}`);
  const heads = [fix, head(2)];
  const url = 'https://startbootstrap.github.io/startbootstrap-agency/';
  const triage = path.join(root, 'triage.json'), work = path.join(root, 'confirm');
  fs.writeFileSync(triage, JSON.stringify({ url, reimport: { capture: root }, tracked: [1, 2].map((n) => ({
    signature: `finding-${n}`, issue_url: issue(n), repo: 'static-site-importer', lane: 'tools',
    tools_check: { head: heads[n - 1], verdict: { pass: true } },
  })) }));
  const data = path.join(root, 'comments.json'), log = path.join(root, 'writes.jsonl');
  const fake = (name, source) => fs.writeFileSync(path.join(root, name), `#!${process.execPath}
    const fs = require('node:fs'), a = process.argv.slice(2);
    const record = () => fs.appendFileSync(${JSON.stringify(log)}, JSON.stringify(a) + '\\n');
    ${source}`, { mode: 0o755 });
  fake('gh', `
    const login = 'loop-author', heads = ${JSON.stringify(heads)};
    const inputs = JSON.parse(fs.readFileSync(${JSON.stringify(data)}));
    const comments = (url) => {
      const value = inputs[url] ?? [];
      if (value === 'unreadable') process.exit(1);
      return value;
    };
    if (a[0] === 'api' && a.includes('user')) console.log(login);
    else if (a[0] === 'api' && a.some(arg => arg.includes('/pulls?state=open'))) {
      if (inputs.open === 'unreadable') process.exit(1);
      console.log(JSON.stringify([[], inputs.open ? [{ html_url: ${JSON.stringify(batch.url)}, head: { ref: 'release/next' } }] : []]));
    } else if (a[1] === 'list' && a.includes('merged')) console.log(JSON.stringify(inputs.merged ?? []));
    else if (a[0] === 'pr' && a[1] === 'list') console.log(JSON.stringify([1, 2].map(n => ({
      number: n, url: ${JSON.stringify(origin)} + '/pull/' + n, headRefOid: heads[n - 1],
      headRefName: 'fix-issue-' + n + '-loop', author: { login }, isCrossRepository: false,
      headRepositoryOwner: { login: ${JSON.stringify(github.split('/')[0])} },
    }))));
    else if (a[1] === 'view' && a[4] === 'comments') console.log(JSON.stringify({ comments: comments(a[2]) }));
    else if (a[0] === 'pr' && a[1] === 'view') console.log(JSON.stringify({ isDraft: true, headRefOid: heads[Number(a[2].at(-1)) - 1] }));
    else if (a[0] === 'pr' && ['ready', 'comment'].includes(a[1])) record();
    else throw Error(a.join(' '));
  `);
  fake('homeboy', `
    record();
    const result = (data) => console.log(JSON.stringify({ data }));
    if (a[1] === 'history') result({ entries: [{ cook_id: 'cook-' + a.at(-1).at(-1), pr_url: a.at(-1), outcome: 'published' }] });
    else if (a[1] === 'ship') result({ children: a.flatMap((arg, i) => {
      if (arg !== '--child') return [];
      const [cook_id, pr] = a[i + 1].split('=');
      return [{ pr, cook_id, state: 'merged' }];
    }) });
    else throw Error(a.join(' '));
  `);
  const run = (comments, expected, reason, landing = true) => {
    fs.writeFileSync(data, JSON.stringify(comments));
    fs.writeFileSync(log, '');
    execFileSync(process.execPath, [fileURLToPath(new URL('confirm.mjs', loop)), '--triage', triage,
      '--blocks-engine', path.join(root, 'clones', 'blocks-engine'), '--work', work, ...(landing ? ['--merge', '1'] : [])],
    { env: { ...process.env, PATH: `${root}${path.delimiter}${process.env.PATH}`, HOMEBOY_STEP_OUTPUT: path.join(root, 'step.json'),
      HOMEBOY_NOTIFICATION_TRANSPORT: '', HOMEBOY_NOTIFICATION_ROUTE: '' }, stdio: 'pipe', timeout: 15_000 });
    const output = JSON.parse(fs.readFileSync(path.join(work, 'confirm.json')));
    const calls = fs.readFileSync(log, 'utf8').trim().split('\n').map(JSON.parse);
    if (!expected) return { output, calls };
    assert.deepEqual(calls, [
      ...expected.flatMap((n) => [['pr', 'ready', pr(n)], ...(landing ? [['agent-task', 'history', '--task-url', pr(n)]] : [])]),
      ...(landing ? [['agent-task', 'ship', '--required-check', 'import-loop/corpus', '--timeout-seconds', '3000',
        ...expected.flatMap((n) => ['--child', `cook-${n}=${pr(n)}`])]] : []),
    ]);
    assert.deepEqual(output.merge.map(({ number }) => number), expected);
    assert.deepEqual(output.merged, landing ? expected.map((n) => `${github}#${n}`) : []);
    if (reason && landing) {
      const blocked = output.landing.find(({ pr: pull }) => pull === pr(1));
      assert.equal(blocked.state, 'blocked');
      assert.match(blocked.reason, reason);
    }
  };
  const comment = (body, day, author = { login: 'loop-author' }) => ({ body, author, createdAt: `2026-01-0${day}T00:00:00Z` });
  run({}, [1, 2]);
  run({ [pr(1)]: [comment('Decision: hold https://other.test/', 1)] }, [1, 2]);
  for (const [on, scope] of [[issue(1), ` ${url}`], [pr(1), ` ${url}`], [pr(1), '']]) {
    const hold = comment(`Decision: hold${scope}`, 1);
    const release = comment(`Decision: release${scope}`, 2);
    run({ [on]: [hold] }, [2], /hold on/);
    // A release on another thread or by an untrusted commenter lifts nothing.
    run({ [on]: [hold, { ...release, author: { login: 'outsider' } }], [on === pr(1) ? issue(1) : pr(1)]: [release] }, [2], /hold on/);
    run({ [on]: [release, hold] }, [1, 2]);
  }
  for (const on of [issue(1), pr(1)]) run({ [on]: 'unreadable' }, [2], /could not read comments/);
  const globalHold = comment('Decision: hold', 1);
  run({ [pr(1)]: [globalHold, comment(`Decision: release ${url}`, 2)] }, [2], /hold on/);
  run({ [pr(1)]: [globalHold] }, [2], undefined, false);
  const { url: _site, ...withoutSite } = JSON.parse(fs.readFileSync(triage));
  fs.writeFileSync(triage, JSON.stringify(withoutSite));
  run({ [pr(1)]: [globalHold] }, [2], /hold on/);
  run({ [pr(1)]: [globalHold, comment('Decision: release', 2)] }, [1, 2]);
  let notice;
  for (const [name, inputs, state, reason, notices] of [
    ['open batch', () => ({ open: true }), 'waiting', /next batch/, 1],
    ['mention in a merged batch is not containment', () => ({ open: true, merged: [{ ...batch, mergeCommit: { oid: unrelated } }] }), 'waiting', /next batch/, 1],
    ['already notified', () => ({ open: true, [pr(1)]: [comment(notice ?? '', 1)] }), 'waiting', /next batch/, 0],
    ['merged batch contains head', () => ({ merged: [batch] }), 'merged', /release batch/, 0],
    ['unreadable batch list', () => ({ open: 'unreadable' }), 'blocked', /could not read release batch/, 0],
    ['unreadable batch ancestry', () => ({ merged: [{ ...batch, mergeCommit: { oid: head(3) } }] }), 'blocked', /could not read release batch/, 0],
  ]) await t.test(name, () => {
    const { output, calls } = run({ ...inputs(), [pr(2)]: [globalHold] });
    assert.equal(output.landing[0].state, state);
    assert.match(output.landing[0].reason, reason);
    assert.deepEqual(output.merged, state === 'merged' ? [`${github}#1`] : []);
    assert.equal(calls.some(([command]) => command === 'agent-task'), false);
    const posted = calls.filter(([, action]) => action === 'comment');
    assert.equal(posted.length, notices);
    if (notices) {
      assert.deepEqual(calls[0], ['pr', 'ready', pr(1)]);
      assert.match(posted[0].at(-1), /next batch/);
      notice = posted[0].at(-1);
    }
  });
});

// SSI#3668: the loop runs confirm from triage's staged gate-tools copy, which is
// not a git checkout. A tools head is merged onto the pinned tools commit that
// triage read from its own checkout (`tools_base`), so confirm reaches a verdict.
test('confirm checks a tools head from the staged copy against triage.tools_base', (t) => {
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'loop-confirm-tools-'));
  t.after(() => fs.rmSync(root, { recursive: true, force: true }));
  const staged = path.join(root, 'gate-tools');
  stageGateTools(fileURLToPath(new URL('../..', loop)), staged);
  assert.notEqual(spawnSync('git', ['-C', staged, 'rev-parse', 'HEAD']).status, 0, 'the staged copy is not a git checkout');
  // The pinned tools checkout: trunk and the pull request change the same file.
  const tools = path.join(root, 'tools');
  const git = (...a) => execFileSync('git', ['-C', tools, '-c', 'user.name=loop', '-c', 'user.email=loop@example.com', ...a], { encoding: 'utf8' }).trim();
  const commit = (content, message) => {
    fs.mkdirSync(path.join(tools, 'lab', 'import-loop'), { recursive: true });
    fs.writeFileSync(path.join(tools, 'lab', 'import-loop', 'check.mjs'), content);
    git('add', '-A');
    git('commit', '-q', '-m', message);
    return git('rev-parse', 'HEAD');
  };
  execFileSync('git', ['init', '-q', '-b', 'main', tools]);
  const root0 = commit('export const limit = 0;\n', 'root');
  git('checkout', '-q', '-b', 'fix', root0);
  const prHead = commit('export const limit = 2;\n', 'fix');
  git('checkout', '-q', 'main');
  commit('export const limit = 1;\n', 'trunk');
  git('update-ref', 'refs/pull/9/head', prHead);
  for (const repo of Object.values(repos)) {
    const clone = path.join(root, 'clones', repo.github.split('/')[1]);
    execFileSync('git', ['init', '-q', clone]);
    if (repo.github === github) execFileSync('git', ['-C', clone, 'remote', 'add', 'origin', tools]);
  }
  const signature = 'tools-finding';
  const triage = path.join(root, 'triage.json');
  fs.writeFileSync(triage, JSON.stringify({ tracked: [{ signature, issue_url: issue(9), repo: 'static-site-importer', lane: 'tools' }], reimport: { capture: root }, tools_base: tools }));
  fs.writeFileSync(path.join(root, 'gh'), `#!/usr/bin/env node
    const a = process.argv.slice(2);
    const login = 'loop-author';
    if (a[0] === 'api' && a.includes('user')) console.log(login);
    else if (a[0] === 'api' && a.some((arg) => arg.includes('/pulls/9/files'))) console.log(JSON.stringify([[{ filename: 'lab/import-loop/check.mjs' }]]));
    else if (a[0] === 'pr' && a[1] === 'list') console.log(JSON.stringify([{
      number: 9, url: ${JSON.stringify(pr(9))}, headRefOid: ${JSON.stringify(prHead)}, headRefName: 'fix-issue-9-loop',
      mergeable: 'MERGEABLE', author: { login }, isCrossRepository: false, headRepositoryOwner: { login: ${JSON.stringify(github.split('/')[0])} },
    }]));
    else throw Error(a.join(' '));
  `, { mode: 0o755 });
  const work = path.join(root, 'confirm');
  const run = spawnSync(process.execPath, [path.join(staged, 'lab', 'import-loop', 'confirm.mjs'), '--triage', triage,
    '--blocks-engine', path.join(root, 'clones', 'blocks-engine'), '--work', work],
  { cwd: path.join(staged, 'lab', 'import-loop'), env: { ...process.env, PATH: `${root}${path.delimiter}${process.env.PATH}`, HOMEBOY_STEP_OUTPUT: path.join(root, 'step.json') }, encoding: 'utf8' });
  assert.equal(run.status, 0, run.stderr);
  const output = JSON.parse(fs.readFileSync(path.join(work, 'confirm.json')));
  assert.deepEqual(output.refuted, [{ pr: pr(9), head: prHead, cells: [{ signature, tools: { pass: false, reason: 'head conflicts with the pinned tools' } }] }]);
});

test('confirm leaves a tools head unconfirmed when triage.json records no tools_base', (t) => {
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'loop-confirm-tools-'));
  t.after(() => fs.rmSync(root, { recursive: true, force: true }));
  for (const repo of Object.values(repos)) execFileSync('git', ['init', '-q', path.join(root, 'clones', repo.github.split('/')[1])]);
  const triage = path.join(root, 'triage.json');
  fs.writeFileSync(triage, JSON.stringify({ tracked: [{ signature: 'tools-finding', issue_url: issue(9), repo: 'static-site-importer', lane: 'tools' }], reimport: { capture: root } }));
  fs.writeFileSync(path.join(root, 'gh'), `#!/usr/bin/env node
    const a = process.argv.slice(2);
    if (a[0] === 'api' && a.includes('user')) console.log('loop-author');
    else if (a[0] === 'pr' && a[1] === 'list') console.log(JSON.stringify([{
      number: 9, url: ${JSON.stringify(pr(9))}, headRefOid: ${JSON.stringify(head(9))}, headRefName: 'fix-issue-9-loop',
      mergeable: 'MERGEABLE', author: { login: 'loop-author' }, isCrossRepository: false, headRepositoryOwner: { login: ${JSON.stringify(github.split('/')[0])} },
    }]));
    else throw Error(a.join(' '));
  `, { mode: 0o755 });
  const work = path.join(root, 'confirm');
  execFileSync(process.execPath, [fileURLToPath(new URL('confirm.mjs', loop)), '--triage', triage, '--blocks-engine', path.join(root, 'clones', 'blocks-engine'), '--work', work],
    { env: { ...process.env, PATH: `${root}${path.delimiter}${process.env.PATH}`, HOMEBOY_STEP_OUTPUT: path.join(root, 'step.json') }, stdio: 'pipe' });
  const output = JSON.parse(fs.readFileSync(path.join(work, 'confirm.json')));
  assert.deepEqual(output.refuted, []);
  assert.deepEqual(output.unconfirmed, [{ pr: pr(9), head: head(9), reason: 'triage.json records no tools_base to check tools-finding against' }]);
});
