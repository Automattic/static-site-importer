import test from 'node:test';
import assert from 'node:assert/strict';
import { spawn, spawnSync } from 'node:child_process';
import { once } from 'node:events';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { claimWork, maxAgeDays, retain, sweep } from '../retain.mjs';

// A stand-in Studio CLI (IMPORT_LOOP_STUDIO, the seam studio.sh runs) that logs
// each call and answers `site list --format json` with <runs>/studio-sites.json.
function stubStudio(t, runs) {
  const log = path.join(runs, 'studio.log');
  const list = path.join(runs, 'studio-sites.json');
  const studio = path.join(runs, 'studio');
  fs.writeFileSync(studio, `#!/usr/bin/env bash
echo "$*" >> ${JSON.stringify(log)}
if [ "$1 $2" = "site list" ]; then [ -f ${JSON.stringify(list)} ] || exit 1; echo 'Loading sites…'; cat ${JSON.stringify(list)}; echo; fi
`, { mode: 0o755 });
  const previous = { cli: process.env.IMPORT_LOOP_STUDIO, home: process.env.IMPORT_LOOP_STUDIO_HOME };
  Object.assign(process.env, { IMPORT_LOOP_STUDIO: studio, IMPORT_LOOP_STUDIO_HOME: path.join(runs, 'home') });
  t.after(() => {
    for (const [key, value] of [['IMPORT_LOOP_STUDIO', previous.cli], ['IMPORT_LOOP_STUDIO_HOME', previous.home]]) if (value === undefined) delete process.env[key]; else process.env[key] = value;
  });
  return {
    calls: () => (fs.existsSync(log) ? fs.readFileSync(log, 'utf8').trim().split('\n').filter(Boolean) : []),
    register: (sites) => fs.writeFileSync(list, JSON.stringify(sites)),
  };
}

const tempRuns = (t, prefix) => {
  const runs = fs.mkdtempSync(path.join(os.tmpdir(), prefix));
  t.after(() => fs.rmSync(runs, { recursive: true, force: true }));
  return runs;
};
const write = (file, text = 'x') => { fs.mkdirSync(path.dirname(file), { recursive: true }); fs.writeFileSync(file, text); return file; };
const site = (dir) => { write(path.join(dir, 'wp-config.php'), ''); return dir; };
const age = (target, days) => {
  const when = new Date(Date.now() - days * 86400e3);
  const walk = (p) => { const stat = fs.lstatSync(p); if (stat.isDirectory() && !stat.isSymbolicLink()) for (const c of fs.readdirSync(p)) walk(path.join(p, c)); try { fs.utimesSync(p, when, when); } catch {} };
  walk(target);
};

test('retention stops a slug\'s Studio sites and drops them, keeping the scored pass site', (t) => {
  const runs = tempRuns(t, 'retain-');
  const studio = stubStudio(t, runs);

  const old = site(path.join(runs, 'wix-p1', 'site'));
  const kept = site(path.join(runs, 'wix-p2', 'site'));
  const trunk = site(path.join(runs, 'wix-p2-triage', 'trunk-site'));
  const head = site(path.join(runs, 'wix-p2-confirm', 'abc', 'heads', 'be-1-aaaa-on-bbbb-site'));
  const other = site(path.join(runs, 'other-p1', 'site'));
  const findings = write(path.join(runs, 'wix-p2-eval', 'findings.json'), '{}');

  assert.equal(retain(runs, 'wix', 2), 3);
  assert.deepEqual([old, kept, trunk, head, other, findings].map((p) => fs.existsSync(p)), [false, true, false, false, true, true]);
  assert.deepEqual(studio.calls().sort(), [
    ...[old, trunk, head].map((dir) => `site delete --path ${dir} --no-files`),
    `site stop --path ${kept}`,
  ].sort());
});

test('retention prunes check sources and parity captures but keeps the record', (t) => {
  const runs = tempRuns(t, 'retain-');
  stubStudio(t, runs);
  const checks = path.join(runs, 'wix-p2-triage', 'heads', 'be-1-site-checks-visual_parity');
  const record = ['acceptance.json', 'after/findings.json', 'after/compare.log', 'server-errors.log'].map((rel) => write(path.join(checks, rel)));
  const bulk = [write(path.join(checks, 'source', 'example.com', 'website', 'index.html')), write(path.join(checks, 'after', 'parity-capture', 'website', 'index.html'))];
  const evalDir = path.join(runs, 'wix-p2-eval');
  const triageReport = write(path.join(evalDir, 'parity-capture', 'compare', 'materialization', 'report.json'), '{"ok":true}');
  const evalBulk = write(path.join(evalDir, 'parity-capture', 'screenshots', 'a.png'));
  const evalRecord = [write(path.join(evalDir, 'findings.json')), write(path.join(runs, 'wix-p2-triage', 'triage.json')), write(path.join(runs, 'wix-p2-confirm', 'abc', 'confirm.json')), write(path.join(runs, 'wix-p2-cook', 'prompt.md'))];
  // The pass's own linked capture is not a check's: it stays, and so does its target.
  const capture = write(path.join(runs, 'captures', 'example.com', 'capture-receipt.json'));
  fs.mkdirSync(path.join(runs, 'wix-p2', 'source'), { recursive: true });
  fs.symlinkSync(path.dirname(capture), path.join(runs, 'wix-p2', 'source', 'example.com'));
  const other = write(path.join(runs, 'other-p1-triage', 'heads', 'h-checks-x', 'source', 'example.com', 'index.html'));

  retain(runs, 'wix', 2);
  assert.deepEqual(record.map((p) => fs.existsSync(p)), [true, true, true, true]);
  assert.deepEqual(bulk.map((p) => fs.existsSync(p)), [false, false]);
  assert.equal(fs.existsSync(path.join(checks, 'source')), false);
  assert.equal(fs.readFileSync(triageReport, 'utf8'), '{"ok":true}');
  assert.equal(fs.existsSync(evalBulk), false);
  assert.deepEqual(evalRecord.map((p) => fs.existsSync(p)), [true, true, true, true]);
  assert.ok(fs.existsSync(path.join(runs, 'wix-p2', 'source', 'example.com', 'capture-receipt.json')));
  assert.ok(fs.existsSync(capture));
  assert.ok(fs.existsSync(other));
});

test('the sweep age backstop removes stale entries and their Studio sites, never running or protected ones', (t) => {
  const runs = tempRuns(t, 'sweep-');
  const studio = stubStudio(t, runs);
  const stale = write(path.join(runs, 'old-p1-triage', 'heads', 'h-checks-x', 'acceptance.json'));
  const snapshot = write(path.join(runs, 'corpus.pre-v100', 'a.json'));
  const fresh = write(path.join(runs, 'new-p1-eval', 'findings.json'));
  const touched = write(path.join(runs, 'mixed-p1', 'recent.log'));
  write(path.join(runs, 'mixed-p1', 'old.log'));
  const protectedRoots = ['loops', 'corpus', 'clones'].map((root) => write(path.join(runs, root, 'x', 'file')));
  const board = write(path.join(runs, 'old-scoreboard.jsonl'), '{"iteration":1}\n');
  const status = write(path.join(runs, 'old-status.md'));
  // A chain's definition: Homeboy reads it for a next pass however old it is.
  const definition = write(path.join(runs, 'old-loop.json'), '{}');
  const live = site(path.join(runs, 'served-p1', 'site'));
  const dead = site(path.join(runs, 'dead-p1', 'site'));
  const deadHead = site(path.join(runs, 'dead-p1-confirm', 'abc', 'heads', 'be-1-site'));
  // Registered in Studio, its files already gone: the registration still goes.
  const orphan = path.join(runs, 'dead-p1-confirm', 'abc', 'heads', 'be-2-site');
  const outside = path.join(os.tmpdir(), 'not-a-loop-site');
  studio.register([
    { path: live, running: true },
    { path: dead, running: false },
    { path: deadHead, running: false },
    { path: orphan, running: false },
    { path: outside, running: true },
  ]);
  for (const entry of fs.readdirSync(runs)) if (!entry.startsWith('studio')) age(path.join(runs, entry), 10);
  fs.utimesSync(touched, new Date(), new Date());
  age(path.join(runs, 'new-p1-eval'), 1);

  const { expired } = sweep(runs, 2, 7);
  assert.deepEqual(expired.sort(), ['corpus.pre-v100', 'dead-p1', 'dead-p1-confirm', 'old-p1-triage']);
  assert.deepEqual([stale, snapshot, dead, deadHead].map((p) => fs.existsSync(p)), [false, false, false, false]);
  assert.deepEqual([fresh, touched, live, board, status, definition, ...protectedRoots].map((p) => fs.existsSync(p)), Array(9).fill(true));
  const deletes = studio.calls().filter((call) => call.startsWith('site delete')).sort();
  assert.deepEqual(deletes, [dead, deadHead, orphan].map((dir) => `site delete --path ${dir} --no-files`).sort());
});

test('without Studio\'s site list the age backstop keeps every entry holding a site', (t) => {
  const runs = tempRuns(t, 'sweep-');
  const studio = stubStudio(t, runs);
  const held = site(path.join(runs, 'held-p1', 'site'));
  const stale = write(path.join(runs, 'old-p1-eval', 'findings.json'));
  for (const entry of fs.readdirSync(runs)) if (!entry.startsWith('studio')) age(path.join(runs, entry), 10);

  const { expired } = sweep(runs, 2, 7);
  assert.deepEqual(expired, ['old-p1-eval']);
  assert.deepEqual([held, stale].map((p) => fs.existsSync(p)), [true, false]);
  assert.equal(studio.calls().filter((call) => call.startsWith('site delete')).length, 0);
});

test('a site\'s shared captures expire by their last use, one site at a time', (t) => {
  const runs = tempRuns(t, 'captures-');
  stubStudio(t, runs).register([]);
  const used = path.join(runs, 'captures', 'used.example');
  const unused = path.join(runs, 'captures', 'unused.example');
  for (const home of [used, unused]) { write(path.join(home, 'capture', 'capture-receipt.json')); age(home, 30); }
  // A pass that reuses a capture touches its site directory (site-capture.mjs).
  fs.utimesSync(used, new Date(), new Date());
  assert.deepEqual(sweep(runs).expired, [path.join('captures', 'unused.example')]);
  assert.ok(fs.existsSync(path.join(used, 'capture', 'capture-receipt.json')));
});

// Every path under `dir` with its inode and change time, which any write moves.
const written = (dir) => fs.readdirSync(dir, { recursive: true }).sort().map((rel) => { const { ino, ctimeMs } = fs.lstatSync(path.join(dir, rel)); return [rel, ino, ctimeMs]; });

test('pruning a pass does not make it look recently used, so a later sweep still expires it', (t) => {
  const runs = tempRuns(t, 'sweep-');
  stubStudio(t, runs).register([]);
  write(path.join(runs, 'wix-scoreboard.jsonl'), '{"iteration":2}\n');
  const capture = path.join(runs, 'wix-p1-eval', 'parity-capture');
  const report = write(path.join(capture, 'compare', 'materialization', 'report.json'), '{"ok":true}');
  const bulk = [write(path.join(capture, 'website', 'index.html')), write(path.join(capture, 'compare', 'materialization', 'a.png')), write(path.join(capture, 'compare', 'other', 'b.png'))];
  // No report to keep, a check's source, and an old site: each goes whole.
  const whole = [path.join(runs, 'wix-p1-triage', 'heads', 'h-checks-x', 'after', 'parity-capture'), path.join(runs, 'wix-p1-triage', 'heads', 'h-checks-x', 'source')];
  for (const dir of whole) write(path.join(dir, 'index.html'));
  site(path.join(runs, 'wix-p1', 'site'));
  write(path.join(runs, 'wix-p1', 'import.log'));
  const passes = ['wix-p1', 'wix-p1-eval', 'wix-p1-triage'];
  for (const name of [...passes, 'wix-scoreboard.jsonl']) age(path.join(runs, name), 5);

  assert.deepEqual(sweep(runs, 2, 7), { stale: [{ slug: 'wix', removed: 1 }], expired: [] });
  assert.deepEqual([...bulk, ...whole].filter((p) => fs.existsSync(p)), []);
  assert.equal(fs.readFileSync(report, 'utf8'), '{"ok":true}');
  const pruned = passes.map((name) => written(path.join(runs, name)));

  assert.deepEqual(sweep(runs, 2, 7).expired, []);
  assert.deepEqual(passes.map((name) => written(path.join(runs, name))), pruned);

  assert.deepEqual(sweep(runs, 2, 4).expired.sort(), passes);
});

test('corpus-pr children expire one at a time, never a live, recent or unknown one', (t) => {
  const runs = tempRuns(t, 'corpus-work-');
  const studio = stubStudio(t, runs);
  const work = path.join(runs, 'corpus-pr');
  const replay = (name) => site(path.join(work, name, 'run-a', 'agency', 'site'));
  const old = replay('replay-old'), served = replay('replay-served'), held = replay('replay-held');
  const orphan = path.join(work, 'replay-orphan', 'run-a', 'agency', 'site');
  write(path.join(work, 'replay-orphan', 'run-a', 'reimport.log'));
  replay('replay-recent');
  for (const tree of ['trunk-old', 'trunk-held', 'trunk-week', 'trunk-tip', 'importer-old', 'importer-tip', 'heads/be-1-old', 'heads/be-2-held', 'heads/be-3-week', 'bare-wp', 'other']) write(path.join(work, tree, 'php-transformer', 'a.php'));
  write(path.join(work, 'static-site-importer.zip'));
  studio.register([{ path: old, running: false }, { path: orphan, running: false }, { path: served, running: true }, { path: held, running: false }]);
  age(work, 30);
  for (const [name, days] of [['replay-recent', 1], ['trunk-week', 5], ['heads/be-3-week', 5], ['trunk-tip', 20], ['importer-tip', 20]]) age(path.join(work, name), days);
  const claims = claimWork(work);
  t.after(claims.release);
  for (const name of ['replay-held', 'trunk-held', 'heads/be-2-held']) { claims.hold(path.join(work, name)); age(path.join(work, name), 30); }

  // The newest trunk is trunk-week here, so trunk-tip is an old one like any other.
  assert.deepEqual(sweep(runs, 2, 7).expired.sort(), ['heads/be-1-old', 'importer-old', 'replay-old', 'replay-orphan', 'trunk-old', 'trunk-tip'].map((name) => path.join('corpus-pr', name)));
  assert.deepEqual(fs.readdirSync(work).sort(), ['.claims', 'bare-wp', 'heads', 'importer-tip', 'other', 'replay-held', 'replay-recent', 'replay-served', 'static-site-importer.zip', 'trunk-held', 'trunk-week']);
  assert.deepEqual(fs.readdirSync(path.join(work, 'heads')).sort(), ['be-2-held', 'be-3-week']);
  assert.deepEqual(studio.calls().filter((call) => call.startsWith('site delete')).sort(), [old, orphan].map((dir) => `site delete --path ${dir} --no-files`).sort());

  // Its claims end with the run; the site Studio serves still stays.
  claims.release();
  assert.deepEqual(sweep(runs, 2, 7).expired.sort(), ['heads/be-2-held', 'replay-held', 'trunk-held'].map((name) => path.join('corpus-pr', name)));
  assert.ok(fs.existsSync(served));
});

test('a tree a corpus-pr run reuses expires by its last use', (t) => {
  const runs = tempRuns(t, 'corpus-work-');
  stubStudio(t, runs).register([]);
  const work = path.join(runs, 'corpus-pr');
  for (const name of ['trunk-reused', 'trunk-idle', 'trunk-tip']) { write(path.join(work, name, 'a.php')); age(path.join(work, name), 30); }
  const claims = claimWork(work);
  claims.hold(path.join(work, 'trunk-reused'));
  claims.release();
  age(path.join(work, 'trunk-tip'), 0);
  assert.deepEqual(sweep(runs).expired, [path.join('corpus-pr', 'trunk-idle')]);
});

test('without Studio\'s site list a replay holding a site stays', (t) => {
  const runs = tempRuns(t, 'corpus-work-');
  const studio = stubStudio(t, runs);
  const work = path.join(runs, 'corpus-pr');
  const held = site(path.join(work, 'replay-site', 'run-a', 'agency', 'site'));
  write(path.join(work, 'replay-logs', 'run-a', 'reimport.log'));
  age(work, 10);
  assert.deepEqual(sweep(runs).expired, [path.join('corpus-pr', 'replay-logs')]);
  assert.ok(fs.existsSync(held));
  assert.equal(studio.calls().filter((call) => call.startsWith('site delete')).length, 0);
});

test('a claim whose run has exited expires, and one that cannot be read keeps everything', (t) => {
  const runs = tempRuns(t, 'corpus-work-');
  stubStudio(t, runs).register([]);
  const work = path.join(runs, 'corpus-pr');
  write(path.join(work, 'replay-old', 'reimport.log'));
  age(work, 10);
  const gone = spawnSync(process.execPath, ['-e', '']).pid;
  const dead = write(path.join(work, '.claims', 'held-dead.json'), JSON.stringify({ pid: gone, paths: ['replay-old'] }));
  const torn = write(path.join(work, '.claims', 'held-torn.json'), '{"pid":');
  assert.deepEqual(sweep(runs).expired, []);
  fs.rmSync(torn);
  assert.deepEqual(sweep(runs).expired, [path.join('corpus-pr', 'replay-old')]);
  assert.equal(fs.existsSync(dead), false);
});

test('a run that wants a tree a sweep in another process is removing waits until it is gone', async (t) => {
  const runs = tempRuns(t, 'corpus-work-');
  const studio = stubStudio(t, runs);
  const work = path.join(runs, 'corpus-pr');
  const tree = path.join(work, 'heads', 'be-1');
  studio.register([{ path: site(path.join(tree, 'site')), running: false }]);
  age(work, 10);
  // Hold the sweep inside its removal: its second question to Studio waits for <runs>/go.
  const cli = process.env.IMPORT_LOOP_STUDIO, asked = path.join(runs, 'asked'), go = path.join(runs, 'go');
  fs.writeFileSync(path.join(runs, 'slow-studio'), `#!/usr/bin/env bash
if [ "$1 $2" = "site list" ] && ls ${JSON.stringify(path.join(work, '.claims'))}/condemned-* >/dev/null 2>&1; then touch ${JSON.stringify(asked)}; until [ -f ${JSON.stringify(go)} ] || [ ! -d ${JSON.stringify(runs)} ]; do sleep 0.05; done; fi
exec ${JSON.stringify(cli)} "$@"
`, { mode: 0o755 });
  const module = JSON.stringify(new URL('../retain.mjs', import.meta.url).href);
  const start = (code, env = {}) => {
    const child = spawn(process.execPath, ['--input-type=module', '-e', `import fs from 'node:fs'; import { claimWork, expireCorpusWork } from ${module}; ${code}`], { env: { ...process.env, ...env }, stdio: ['ignore', 'pipe', 'inherit'] });
    const result = { child, out: '', closed: once(child, 'close') };
    child.stdout.on('data', (chunk) => { result.out += chunk; });
    return result;
  };
  const until = async (ready) => { for (const from = Date.now(); !ready();) { assert.ok(Date.now() - from < 20_000, 'timed out'); await new Promise((resolve) => setTimeout(resolve, 20)); } };
  const sweeping = start(`console.log(JSON.stringify(expireCorpusWork(${JSON.stringify(runs)}, 7)));`, { IMPORT_LOOP_STUDIO: path.join(runs, 'slow-studio') });
  await until(() => fs.existsSync(asked));
  const running = start(`claimWork(${JSON.stringify(work)}).hold(${JSON.stringify(tree)}); console.log(fs.existsSync(${JSON.stringify(tree)}));`);
  await until(() => fs.readdirSync(path.join(work, '.claims')).some((name) => name.startsWith('held-')));
  await new Promise((resolve) => setTimeout(resolve, 200));
  assert.equal(running.out, '');
  fs.writeFileSync(go, '');
  await Promise.all([sweeping.closed, running.closed]);
  assert.deepEqual(JSON.parse(sweeping.out), [path.join('corpus-pr', 'heads', 'be-1')]);
  assert.equal(running.out.trim(), 'false');
  assert.deepEqual(fs.readdirSync(path.join(work, '.claims')), []);
});

test('the age backstop defaults to 7 days and reads its override', () => {
  assert.equal(maxAgeDays(undefined), 7);
  assert.equal(maxAgeDays(''), 7);
  assert.equal(maxAgeDays('0'), 7);
  assert.equal(maxAgeDays('nope'), 7);
  assert.equal(maxAgeDays('3'), 3);
});

test('accept links the capture into its source instead of copying it', (t) => {
  const work = tempRuns(t, 'accept-');
  const capture = write(path.join(work, 'capture', 'capture-receipt.json'), '{}');
  const out = path.join(work, 'out');
  // A missing base fails the gate after it lays out the source.
  const run = spawnSync('node', [new URL('../gates/accept.mjs', import.meta.url).pathname, '--base-findings', path.join(work, 'missing.json'), '--candidate-url', 'http://127.0.0.1:1', '--candidate-site', work, '--capture', path.dirname(capture), '--url', 'https://example.com/', '--signature', 's', '--wp-cli', 'wp', '--out', out], { encoding: 'utf8' });
  assert.notEqual(run.status, 0);
  const linked = path.join(out, 'source', 'example.com');
  assert.ok(fs.lstatSync(linked).isSymbolicLink());
  assert.equal(fs.realpathSync(linked), fs.realpathSync(path.dirname(capture)));
});

test('scoring a pass expires unused source observations and client archives', (t) => {
  const runs = tempRuns(t, 'retain-observations-');
  stubStudio(t, runs);
  const shared = path.join(process.env.IMPORT_LOOP_STUDIO_HOME, 'source-observations');
  const npmCache = path.join(runs, 'npm-cache'), clients = path.join(npmCache, 'import-loop-clients');
  const entry = (name, stored, used, dir = shared) => { const file = write(path.join(dir, name)); fs.utimesSync(file, new Date(Date.now() - used * 86400e3), new Date(Date.now() - stored * 86400e3)); };
  entry('reused.json', 30, 1);
  entry('stored.json', 1, 1);
  entry('unused.json', 30, 5);
  entry('.unused.interrupted.tmp', 5, 5);
  const recent = `${'a'.repeat(64)}.tgz`, old = `${'b'.repeat(64)}.tgz`;
  entry(recent, 1, 1, clients);
  entry(old, 5, 5, clients);
  entry(`${old}.part`, 5, 5, clients);
  const score = (days) => {
    const run = spawnSync(process.execPath, [new URL('../score.mjs', import.meta.url).pathname, '--runs', runs, '--slug', 'wix', '--iteration', '1', '--instance', 'observations', '--max-age-days', days], { encoding: 'utf8', env: { ...process.env, PATH: `${runs}${path.delimiter}${process.env.PATH}`, HOMEBOY_STEP_OUTPUT: path.join(runs, 'step.json'), npm_config_cache: npmCache } });
    assert.equal(run.status, 0, run.stderr);
    return run.stderr;
  };
  write(path.join(runs, 'homeboy'), '#!/bin/sh\nexit 1\n');
  fs.chmodSync(path.join(runs, 'homeboy'), 0o755);
  assert.doesNotMatch(score('7'), /source observations expired/);
  assert.equal(fs.readdirSync(shared).length, 4);
  assert.deepEqual(fs.readdirSync(clients).sort(), [recent, old, `${old}.part`]);
  assert.match(score('4'), /2 source observations expired/);
  assert.deepEqual(fs.readdirSync(shared).sort(), ['reused.json', 'stored.json']);
  assert.deepEqual(fs.readdirSync(clients), [recent]);
});
