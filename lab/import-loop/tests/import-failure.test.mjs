// A deterministic import failure is routed, not retried (issue #3672): the
// import step stops after one identical repeat with its inputs recorded, the
// bisect names the input whose swap reproduces the failure, and the supervisor
// waits on the routed issue instead of relaunching on unrelated tools changes.
import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { execFileSync, spawnSync } from 'node:child_process';
import { bisectImport, errorSignature, failureOwner, failureSubject, importInputs, issueAction, issueBody, lastImported, recordImport } from '../import-failure.mjs';
import { decide } from '../supervise.mjs';

const loop = path.resolve(import.meta.dirname, '..');
const script = path.join(loop, 'import-failure.mjs');
const tmp = (name) => fs.realpathSync(fs.mkdtempSync(path.join(os.tmpdir(), `${name}-`)));
const oom = (bytes, at) => `Installing static-site-importer...\n[${at}] PHP Fatal error:  Allowed memory size of 536870912 bytes exhausted (tried to allocate ${bytes} bytes) in /tmp/tmp.${bytes}/zip/static-site-importer/vendor/automattic/blocks-engine-php-transformer/src/Compose/Composer.php on line ${bytes % 400}\n`;
const capture = (root, name, version) => {
  const dir = path.join(root, name);
  fs.mkdirSync(dir, { recursive: true });
  fs.writeFileSync(path.join(dir, 'capture-receipt.json'), JSON.stringify({ producer: { name: '@automattic/data-liberation-agent', version, package: `https://example.test/dla-${version}.tgz` } }));
  return dir;
};

test('an import failure that repeats with the same error on identical inputs stops retrying after one repeat, inputs recorded', () => {
  const root = tmp('import-failure-attempt');
  try {
    const dir = path.join(root, 'site-s11-p2-import-failure');
    const log = path.join(root, 'reimport.log');
    const cap = capture(root, 'capture', '0.49.4');
    const attempt = (text) => {
      fs.writeFileSync(log, text);
      return spawnSync('node', [script, 'attempt', '--dir', dir, '--log', log, '--url', 'https://example.test/', '--capture', cap, '--importer', 'v1.47.12', '--ssi-zip', path.join(root, 'ssi.zip'), '--transformer', 'a'.repeat(40)], { encoding: 'utf8' });
    };

    // The first failure: the step fails and Homeboy retries it. Its inputs are in the failure output.
    const first = attempt(oom(20480, '12-Jun-2026 15:01:00 UTC'));
    assert.equal(first.status, 1);
    assert.match(first.stderr, /import failed \(attempt 1\): Fatal error: Allowed memory size/);
    assert.match(first.stderr, /client https:\/\/example\.test\/dla-0\.49\.4\.tgz\), importer v1\.47\.12, transformer aaaaaaaaaaaa/);
    assert.equal(fs.existsSync(path.join(dir, 'failure.json')), false);

    // A different error is not a repeat: still retrying.
    const other = attempt('Error: Studio could not create the site\n');
    assert.equal(other.status, 1);

    // The same error again (another size, time and temp dir) on identical inputs: deterministic.
    const repeat = attempt(oom(40960, '12-Jun-2026 15:07:00 UTC'));
    assert.equal(repeat.status, 0, repeat.stderr);
    const output = JSON.parse(repeat.stdout);
    assert.equal(output.imported, false);
    assert.equal(output.failure, path.join(dir, 'failure.json'));
    const failure = JSON.parse(fs.readFileSync(output.failure, 'utf8'));
    assert.equal(failure.attempts, 3);
    assert.equal(failure.url, 'https://example.test/');
    assert.equal(failure.inputs.capture.client, 'https://example.test/dla-0.49.4.tgz');
    assert.match(failure.inputs.capture.id, /^[0-9a-f]{64}$/);
    assert.equal(failure.inputs.importer.id, 'v1.47.12');
    assert.equal(failure.inputs.transformer.id, 'a'.repeat(40));
    assert.match(failure.error, /Allowed memory size/);
  } finally { fs.rmSync(root, { recursive: true, force: true }); }
});

test('the import step fails once, then stops with imported: false on the identical repeat, and records each import that succeeds', () => {
  const dir = tmp('import-step-failure');
  try {
    const git = (cwd, ...argv) => execFileSync('git', argv, { cwd, encoding: 'utf8' }).trim();
    const upstream = path.join(dir, 'upstream');
    git(dir, 'init', '-q', '-b', 'trunk', upstream);
    fs.mkdirSync(path.join(upstream, 'php-transformer'));
    fs.writeFileSync(path.join(upstream, 'php-transformer', 'VERSION'), 'x');
    git(upstream, 'add', '-A');
    git(upstream, '-c', 'user.name=T', '-c', 'user.email=t@example.com', 'commit', '-qm', 'x');
    const engine = git(upstream, 'rev-parse', 'HEAD');
    const clone = path.join(dir, 'clone');
    git(dir, 'clone', '-q', upstream, clone);
    const runner = path.join(dir, 'runner');
    fs.mkdirSync(path.join(runner, 'gates'), { recursive: true });
    for (const file of ['import-step.sh', 'git-network.sh', 'git-network.mjs', 'performance-replay.mjs', 'capture.sh', 'client-cache.mjs', 'lock.mjs', 'gh.mjs', 'public-text.mjs', 'ordinary-words.txt', 'sites.json', 'import-failure.mjs', 'lib.mjs', 'evaluation-cache.mjs', 'studio.mjs', 'decide.mjs', 'tools-paths.mjs', 'gate-env.mjs', 'capture-dir.mjs', 'entry.mjs', 'repos.json', 'compare-client.json', 'studio.sh', 'loop.json']) fs.cpSync(path.join(loop, file), path.join(runner, file));
    fs.writeFileSync(path.join(runner, 'gh'), '#!/bin/bash\ncase "$1" in api) echo fixture.tgz ;; *) exit 1 ;; esac\n', { mode: 0o755 });
    fs.writeFileSync(path.join(runner, 'ssi-release.sh'), 'touch "$1"; echo "${SSI_RELEASE_TAG:-$(cat "$(dirname "$0")/newest")}"\n');
    const newest = (tag) => fs.writeFileSync(path.join(runner, 'newest'), tag);
    newest('v1.0.0');
    const runs = path.join(dir, 'runs');
    const cap = path.join(runs, 'site-s2-capture');
    fs.mkdirSync(cap, { recursive: true });
    const { capture_options: options } = JSON.parse(fs.readFileSync(path.join(runner, 'compare-client.json')));
    fs.writeFileSync(path.join(cap, 'capture-receipt.json'), JSON.stringify({ producer: { name: 'data-liberation', version: '0.42.0', package: 'fixture.tgz' }, captureOptions: { acquisition: 'browser', ...options } }));
    const reimport = (body) => fs.writeFileSync(path.join(runner, 'gates', 'reimport.sh'), body);
    const run = (pass, pinned = engine) => {
      const out = path.join(dir, `${pass}.json`);
      fs.rmSync(out, { force: true });
      const result = spawnSync('bash', [path.join(runner, 'import-step.sh'), 'https://example.com', path.join(runs, pass), cap, clone, pinned], { encoding: 'utf8', env: { ...process.env, PATH: `${runner}:${process.env.PATH}`, HOMEBOY_STEP_OUTPUT: out } });
      return { ...result, output: fs.existsSync(out) ? JSON.parse(fs.readFileSync(out, 'utf8')) : null };
    };
    reimport('mkdir -p "$3"; echo http://localhost:1234\n');
    const imported = run('site-s2-p1');
    assert.equal(imported.status, 0, imported.stderr);
    assert.equal(imported.output.imported, true);
    const ledger = fs.readFileSync(path.join(runs, 'site-imports.jsonl'), 'utf8').trim().split('\n').map((line) => JSON.parse(line));
    assert.equal(ledger.length, 1);
    assert.equal(ledger[0].pass, path.join(runs, 'site-s2-p1'));
    assert.equal(ledger[0].inputs.transformer.id, engine);

    reimport(`echo "${oom(20480, 'a').replace(/\n/g, ' ')}" >&2; exit 1\n`);
    const first = run('site-s2-p2');
    assert.equal(first.status, 1, 'the first failure is retried');
    assert.match(first.stderr, /inputs: capture [0-9a-f]{12} \(client fixture\.tgz\), importer v1\.0\.0, transformer [0-9a-f]{12}/);
    reimport(`echo "${oom(40960, 'b').replace(/\n/g, ' ')}" >&2; exit 1\n`);
    // Both inputs release while the pass runs; the retry keeps the failed attempt's.
    newest('v1.0.1');
    fs.writeFileSync(path.join(upstream, 'php-transformer', 'VERSION'), 'y');
    git(upstream, '-c', 'user.name=T', '-c', 'user.email=t@example.com', 'commit', '-qam', 'y');
    const repeat = run('site-s2-p2', '');
    assert.equal(repeat.status, 0, repeat.stderr);
    assert.equal(repeat.output.imported, false);
    assert.equal(repeat.output.failure, path.join(runs, 'site-s2-p2-import-failure', 'failure.json'));
    assert.equal(repeat.output.inputs.importer.id, 'v1.0.0');
    assert.equal(repeat.output.inputs.transformer.id, engine);
    assert.equal(fs.readFileSync(path.join(runs, 'site-imports.jsonl'), 'utf8').trim().split('\n').length, 1, 'a failed import is no baseline');
  } finally { fs.rmSync(dir, { recursive: true, force: true }); }
});

test('the same error on changed inputs is not a repeat', () => {
  const root = tmp('import-failure-inputs');
  try {
    const dir = path.join(root, 'p1-import-failure');
    const log = path.join(root, 'reimport.log');
    fs.writeFileSync(log, oom(1024, 'x'));
    const cap = capture(root, 'capture', '0.49.4');
    const run = (transformer) => spawnSync('node', [script, 'attempt', '--dir', dir, '--log', log, '--url', 'https://example.test/', '--capture', cap, '--importer', 'v1', '--ssi-zip', path.join(root, 'z'), '--transformer', transformer], { encoding: 'utf8' });
    assert.equal(run('a'.repeat(40)).status, 1);
    assert.equal(run('b'.repeat(40)).status, 1);
    assert.equal(run('b'.repeat(40)).status, 0);
  } finally { fs.rmSync(root, { recursive: true, force: true }); }
});

test('the error signature drops what varies between runs, and the crashing code names the owner', () => {
  assert.equal(errorSignature(oom(1, 'a')), errorSignature(oom(99999, 'b')));
  assert.equal(failureSubject(oom(1, 'a')), 'Fatal error: Allowed memory size of N bytes exhausted (tried to allocate N bytes) in blocks-engine-php-transformer/src/Compose/Composer.php on line N');
  assert.equal(failureOwner(oom(1, 'a')), 'blocks-engine');
  assert.equal(failureOwner('PHP Fatal error: Uncaught TypeError in /tmp/x/zip/static-site-importer/includes/class-static-site-importer-media.php:12'), 'static-site-importer');
  assert.equal(failureOwner('Error: killed', { axis: 'transformer' }), 'blocks-engine');
  assert.equal(failureOwner('Error: killed', { axis: 'capture' }), 'static-site-importer');
  assert.match(failureSubject('{"code":"static_site_importer_bundle_invalid"}\n{"reason_code":"x_y"}'), /import refused: static_site_importer_bundle_invalid, x_y/);
});

test('the bisect swaps one changed input at a time into the last inputs that imported and names the one that reproduces', async () => {
  const root = tmp('import-failure-bisect');
  try {
    const ledger = path.join(root, 'site-imports.jsonl');
    const oldCapture = capture(root, 'site-s10-capture', '0.49.3');
    const newCapture = capture(root, 'site-s11-capture', '0.49.4');
    for (const zip of ['old.zip', 'new.zip']) fs.writeFileSync(path.join(root, zip), '');
    const good = importInputs({ capture: oldCapture, importer: 'v1.47.11', ssiZip: path.join(root, 'old.zip'), transformer: 'a'.repeat(40) });
    const bad = importInputs({ capture: newCapture, importer: 'v1.47.12', ssiZip: path.join(root, 'new.zip'), transformer: 'b'.repeat(40) });
    recordImport(ledger, { pass: path.join(root, 'site-s10-p4'), inputs: good });
    // A pass that imported on the failing inputs is not a baseline.
    assert.equal(lastImported(ledger, good), null);
    const baseline = lastImported(ledger, bad);
    assert.equal(baseline.pass, path.join(root, 'site-s10-p4'));

    const signature = errorSignature(oom(1, 'a'));
    // Fake reimport: only the new capture fails, with the same error.
    const fake = (culprit) => {
      const probes = [];
      return { probes, probe: async (inputs, axis) => {
        probes.push(axis);
        return inputs[culprit].id === bad[culprit].id ? { ok: false, error_signature: signature, subject: failureSubject(oom(1, 'a')) } : { ok: true };
      } };
    };
    const capturing = fake('capture');
    const byCapture = await bisectImport({ good: baseline, bad, signature, probe: capturing.probe });
    assert.equal(byCapture.status, 'complete');
    assert.deepEqual(byCapture.culprit, { axis: 'capture', from: good.capture.id, to: bad.capture.id });
    assert.deepEqual(byCapture.changed, ['capture', 'importer', 'transformer']);
    assert.deepEqual(capturing.probes, ['capture'], 'stops at the input that flips the outcome');

    const transforming = fake('transformer');
    const byTransformer = await bisectImport({ good: baseline, bad, signature, probe: transforming.probe });
    assert.equal(byTransformer.culprit.axis, 'transformer');
    assert.deepEqual(transforming.probes, ['capture', 'importer', 'transformer']);
    assert.deepEqual(byTransformer.probes.map((p) => [p.axis, p.outcome, p.reproduces]), [['capture', 'imported', false], ['importer', 'imported', false], ['transformer', 'failed', true]]);

    // A different error is not a reproduction.
    const other = await bisectImport({ good: baseline, bad, signature, probe: async () => ({ ok: false, error_signature: 'other' }) });
    assert.equal(other.status, 'inconclusive');

    // An earlier input no longer on disk is reported, not probed.
    fs.rmSync(oldCapture, { recursive: true });
    const gone = fake('importer');
    const missing = await bisectImport({ good: baseline, bad, signature, probe: gone.probe });
    assert.equal(missing.probes[0].outcome, 'unavailable');
    assert.equal(missing.culprit.axis, 'importer');

    assert.equal((await bisectImport({ good: null, bad, signature, probe: gone.probe })).status, 'skipped');

    const body = issueBody({ failure: { url: 'https://example.test/', attempts: 2, error: oom(1, 'a'), inputs: bad }, bisect: byCapture, good: baseline, signature: 'abc123def456', owner: 'blocks-engine', tools: 'deadbee', untrustedData: (d) => d, disclosure: 'AI disclosure: test' });
    assert.match(body, /Swapping only the capture/);
    assert.match(body, /\| capture \| `[0-9a-f]{12}` \| `[0-9a-f]{12}` \| failed: Fatal error: Allowed memory size/);
    assert.match(body, /Loop signature: `abc123def456`/);
  } finally { fs.rmSync(root, { recursive: true, force: true }); }
});

test('routing files a new issue, tracks an open one, and waits on a closed one whose fix the inputs lack', () => {
  assert.equal(issueAction(null, null), 'file');
  assert.equal(issueAction({ state: 'OPEN' }, null), 'track');
  assert.equal(issueAction({ state: 'CLOSED' }, { pr: 'x' }), 'awaiting_release');
  assert.equal(issueAction({ state: 'CLOSED' }, null), 'reopen');
});

test('the workflow routes a repeated import failure instead of evaluating it', () => {
  const steps = Object.fromEntries(JSON.parse(fs.readFileSync(path.join(loop, 'loop.json'), 'utf8')).steps.map((step) => [step.id, step]));
  assert.deepEqual(steps.evaluate.when, { step: 'import', output: '/imported', equals: true });
  assert.deepEqual(steps.import_failed.when, { step: 'import', output: '/imported', equals: false });
  assert.deepEqual(steps.import_failed.exec.args.slice(0, 2), ['import-failure.mjs', 'route']);
  assert.ok(steps.score.needs.includes('import_failed'));
  assert.ok(steps.score.always);
});

const issue = 'https://github.com/Automattic/blocks-engine/issues/8039';
const failedLine = { at: '2026-12-06T14:00:00.000Z', instance: 'wf-a', iteration: 2, solved: null, blocker_count: null, occurrences: null, import_failed: { signature: 'abc', owner_repo: 'blocks-engine', issue_url: issue, subject: 'Fatal error: Allowed memory size', inputs: { importer: 'v1.47.12' } } };
const failedChain = { slug: 'sdnunca-s11', n: 11, last: failedLine, tail: { instance: 'wf-a', status: 'succeeded' } };

test('the supervisor waits on an import_failed issue and relaunches only on a change that can fix it', () => {
  for (const [name, input, action] of [
    ['nothing changed', {}, 'report'],
    ['an unrelated tools change', { changes: ['loop tools changed (7ecf496a)'], tooled: true }, 'report'],
    ['an unrelated tools change on a halted site', { changes: ['loop tools changed (7ecf496a)'], tooled: true, memory: { strikes: 2 } }, 'report'],
    ['a Homeboy upgrade', { changes: ['Homeboy upgraded (homeboy 9.9.9)'] }, 'report'],
    ['its issue closed', { changes: [`${issue} closed`] }, 'launch'],
    ['guidance on its issue', { changes: [`guidance on ${issue}`], guided: true }, 'launch'],
    ['a tools fix linking its issue', { changes: ['loop tools changed (abc)', `tools fix https://github.com/Automattic/static-site-importer/pull/1 links ${issue}`], guided: true, tooled: true }, 'launch'],
    ['a capture client release', { changes: ['capture client v0.49.5 released'] }, 'launch'],
    ['an importer release', { changes: ['importer v1.47.13 released'] }, 'launch'],
  ]) {
    const decision = decide({ site: 'sdnunca', chain: failedChain, ...input });
    assert.equal(decision.action, action, name);
    if (action === 'report') assert.match(decision.message, /import failed deterministically .*8039\. Waiting on that issue/, name);
    if (action === 'launch') assert.equal(decision.slug, 'sdnunca-s12', name);
  }
  assert.equal(decide({ site: 'sdnunca', chain: failedChain, changes: ['loop tools changed (abc)'], tooled: true, memory: { strikes: 2 } }).state.strikes, 2, 'a tools change does not lift the halt');
});

test('a supervisor tick does not relaunch an import_failed site on a tools change that does not link its issue', () => {
  const root = tmp('supervisor-import-failed');
  try {
    const tools = path.join(root, 'pin', 'lab', 'import-loop');
    fs.cpSync(loop, tools, { recursive: true, filter: (src) => !src.includes(`${path.sep}tests`) });
    // The loop's tools changed after the failed pass scored.
    const repo = path.join(root, 'repo');
    fs.mkdirSync(path.join(repo, 'lab', 'import-loop'), { recursive: true });
    fs.writeFileSync(path.join(repo, 'lab', 'import-loop', 'x'), '');
    for (const argv of [['init', '-q', '-b', 'main'], ['add', '-A'], ['-c', 'user.email=t@localhost', '-c', 'user.name=t', 'commit', '-qm', 'tools'], ['remote', 'add', 'origin', repo], ['fetch', '-q', 'origin']]) execFileSync('git', ['-C', repo, ...argv]);
    const bin = path.join(root, 'bin');
    fs.mkdirSync(bin);
    const pulls = path.join(root, 'pulls.json');
    fs.writeFileSync(pulls, '[]');
    const old = '2001-01-01T00:00:00Z';
    fs.writeFileSync(path.join(bin, 'gh'), `#!/bin/sh
case "$1 $2" in
  "issue view") echo '{"state":"OPEN","closedAt":null,"comments":[],"body":"","author":{"login":"bot"}}' ;;
  "release view") echo '{"tagName":"v1","publishedAt":"${old}"}' ;;
  "pr list") cat '${pulls}' ;;
  "api --hostname") echo bot ;;
  *) echo '[]' ;;
esac
`, { mode: 0o755 });
    const homeboy = path.join(bin, 'homeboy');
    fs.writeFileSync(homeboy, '#!/bin/sh\n[ "$1" = --version ] && { echo "homeboy 9.9.9"; exit; }\necho \'{"data":{"entities":[]}}\'\n', { mode: 0o755 });
    const launcher = path.join(root, 'launch.sh');
    fs.writeFileSync(launcher, '#!/bin/sh\necho wf-import-findings-loop-0123456789ab\n', { mode: 0o755 });
    const runs = path.join(root, 'runs');
    fs.mkdirSync(runs);
    fs.writeFileSync(path.join(runs, 'sdnunca-s11-scoreboard.jsonl'), `${JSON.stringify({ ...failedLine, at: '2010-01-01T00:00:00Z', instance: 'wf-import-findings-loop-aaaaaaaaaaaa' })}\n`);
    const out = path.join(root, 'out.json');
    const env = { ...process.env, PATH: `${bin}:${process.env.PATH}`, HOMEBOY_STEP_OUTPUT: out };
    const tick = () => {
      execFileSync('node', [path.join(tools, 'supervise.mjs'), '--sites', 'sdnunca', '--runs', runs, '--launcher', launcher, '--repo', repo], { env, stdio: 'ignore' });
      return JSON.parse(fs.readFileSync(out, 'utf8')).decisions[0];
    };
    // Tools changed and Homeboy was upgraded since the pass: neither links the issue.
    const waiting = tick();
    assert.equal(waiting.action, 'report');
    assert.match(waiting.message, /Waiting on that issue/);
    // A merged tools fix that closes the issue relaunches once origin/main,
    // the tools the relaunch measures with, contains its merge commit.
    const fix = (oid) => JSON.stringify([{ url: 'https://github.com/Automattic/static-site-importer/pull/9', mergedAt: new Date().toISOString(), mergeCommit: { oid }, files: [{ path: 'lab/import-loop/import-step.sh' }], closingIssuesReferences: [{ url: issue }], author: { login: 'bot' }, isCrossRepository: false, headRepositoryOwner: { login: 'Automattic' } }]);
    fs.writeFileSync(pulls, fix('f'.repeat(40)));
    assert.equal(tick().action, 'report', 'a fix origin/main lacks does not relaunch');
    fs.writeFileSync(pulls, fix(execFileSync('git', ['-C', repo, 'rev-parse', 'origin/main'], { encoding: 'utf8' }).trim()));
    const relaunch = tick();
    assert.equal(relaunch.action, 'launch');
    assert.match(relaunch.message, /tools fix https:\/\/github\.com\/Automattic\/static-site-importer\/pull\/9 links/);
  } finally { fs.rmSync(root, { recursive: true, force: true }); }
});
