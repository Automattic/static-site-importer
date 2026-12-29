import test from 'node:test';
import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';

const CLEAN = new URL('../ops/clean.mjs', import.meta.url).pathname;
const write = (file, text = 'x') => { fs.mkdirSync(path.dirname(file), { recursive: true }); fs.writeFileSync(file, text); return file; };
const site = (dir) => { write(path.join(dir, 'wp-config.php')); write(path.join(dir, 'wp-content', 'index.php')); return dir; };
const age = (p, days = 10) => {
  const stat = fs.lstatSync(p);
  if (stat.isDirectory()) for (const name of fs.readdirSync(p)) age(path.join(p, name), days);
  const when = new Date(Date.now() - days * 86400e3);
  fs.lutimesSync(p, when, when);
};

// A loop root, a home, and a stand-in for the operator's `studio`. It answers
// `site list` from sites.json, and `site delete` logs whether the files still
// existed, unregisters the site and, without --no-files, moves it to a Trash as
// Studio does. `hook` is shell run on every call, with $n the count of lists.
function setup(t, { hook = '' } = {}) {
  const base = fs.realpathSync(fs.mkdtempSync(path.join(os.tmpdir(), 'clean-')));
  t.after(() => fs.rmSync(base, { recursive: true, force: true }));
  const [root, home, trash, log, list, count] = ['loop', 'home', 'Trash', 'studio.log', 'sites.json', 'count'].map((name) => path.join(base, name));
  for (const dir of [root, home, trash]) fs.mkdirSync(dir);
  fs.writeFileSync(log, '');
  const studio = path.join(base, 'studio');
  fs.writeFileSync(studio, `#!/usr/bin/env bash
echo "$*" >> '${log}'
[ "$2" = list ] && echo >> '${count}'
n=$(wc -l < '${count}' 2>/dev/null | tr -d ' ')
${hook}
if [ "$2" = list ]; then [ -f '${list}' ] || exit 1; echo 'Loading sites…'; cat '${list}'; echo; exit; fi
if [ "$2" = delete ]; then
  [ -d "$4" ] && echo "files present" >> '${log}'
  [ "$5" = --no-files ] || mv "$4" '${trash}'
  node -e 'const fs = require("fs"); const [, list, gone] = process.argv; fs.writeFileSync(list, JSON.stringify(JSON.parse(fs.readFileSync(list)).filter((s) => s.path !== gone)))' '${list}' "$4"
fi
`, { mode: 0o755 });
  return {
    base, root, home, trash, list,
    at: (...rel) => path.join(root, ...rel),
    register: (...sites) => fs.writeFileSync(list, JSON.stringify(sites.map((s) => (typeof s === 'string' ? { path: s, running: false } : s)))),
    registered: () => JSON.parse(fs.readFileSync(list, 'utf8')).map((s) => s.path),
    calls: () => fs.readFileSync(log, 'utf8').trim().split('\n'),
    deletes: () => fs.readFileSync(log, 'utf8').split('\n').filter((line) => line.startsWith('site delete')),
    run: (...args) => spawnSync(process.execPath, [CLEAN, ...(args[0]?.startsWith('/') ? [] : [root]), ...args, '--studio', studio], { encoding: 'utf8', env: { ...process.env, HOME: home } }),
  };
}
const kept = (run, p, why) => assert.ok(run.stdout.split('\n').some((line) => line.startsWith(`keep ${p}: `) && why.test(line)), `${p} should be kept (${why}):\n${run.stdout}${run.stderr}`);

test('a dry run lists what would go and deletes nothing', (t) => {
  const s = setup(t);
  const old = site(s.at('example'));
  const bulk = write(s.at('example-eval', 'parity-capture', 'shot.png'));
  s.register(old);
  age(s.root);
  const run = s.run();
  assert.equal(run.status, 0, run.stderr);
  assert.match(run.stdout, new RegExp(`would remove site ${old} `));
  assert.match(run.stdout, new RegExp(`would prune evaluation ${s.at('example-eval')} `));
  assert.ok(fs.existsSync(old) && fs.existsSync(bulk));
  assert.deepEqual(s.calls(), ['site list --format json']);
});

test('--apply unregisters a superseded site before removing its files, never through the Trash', (t) => {
  const s = setup(t);
  const old = site(s.at('nested', 'example'));
  // Created but never started: Studio has not written its wp-config.php.
  const unstarted = s.at('unstarted');
  write(path.join(unstarted, 'wp-load.php'));
  write(path.join(unstarted, 'wp-includes', 'version.php'));
  s.register(old, unstarted);
  age(s.root);
  const run = s.run('--apply');
  assert.equal(run.status, 0, run.stderr);
  assert.deepEqual([old, unstarted].map((p) => fs.existsSync(p)), [false, false]);
  assert.deepEqual(s.calls().filter((call) => !call.startsWith('site list')), [old, unstarted].flatMap((p) => [`site delete --path ${p} --no-files`, 'files present']));
  assert.deepEqual(s.registered(), []);
  assert.deepEqual(fs.readdirSync(s.trash), []);
});

test('--apply prunes evaluation output and keeps the record', (t) => {
  const s = setup(t);
  s.register();
  const evaluation = s.at('example-eval');
  const bulk = [write(path.join(evaluation, 'parity-capture', 'website', 'open-source', 'index.html')), write(s.at('accept-checks-abc', 'source', 'example.com', 'index.html'))];
  write(path.join(evaluation, 'parity-capture', 'capture-receipt.json'));
  const record = ['findings.json', 'compare.log', 'parity-capture/compare/materialization/report.json'].map((rel) => write(path.join(evaluation, rel)));
  const fresh = write(s.at('fresh-eval', 'parity-capture', 'shot.png'));
  age(s.root);
  age(fresh, 0);
  const run = s.run('--apply');
  assert.equal(run.status, 0, run.stderr);
  assert.deepEqual(bulk.map((p) => fs.existsSync(p)), [false, false]);
  assert.ok(record.every((p) => fs.existsSync(p)));
  assert.ok(fs.existsSync(fresh));
  kept(run, s.at('fresh-eval'), /changed within/);
  age(s.root);
  kept(s.run('--apply'), evaluation, /nothing to prune/);
});

test('running, recent, Git, capture, named, unregistered and unrecognized entries are kept with a reason', (t) => {
  const s = setup(t);
  const cases = {
    running: /running/, recent: /changed within/, 'with-plugin': /Git checkout/, worktree: /Git checkout/, baseline: /--keep/,
    unregistered: /not registered/, 'example-source': /frozen capture/, 'notes': /not a site/,
  };
  for (const name of ['running', 'recent', 'with-plugin', 'worktree', 'baseline', 'unregistered', 'example-source']) site(s.at(name));
  write(s.at('with-plugin', 'wp-content', 'plugins', 'mine', '.git', 'HEAD'));
  write(s.at('worktree', '.git'), 'gitdir: /elsewhere');
  write(s.at('notes', 'deep', 'er', 'a.txt'));
  const checkoutOutput = write(s.at('x-eval', 'repo', 'parity-capture', 'a.png'));
  write(s.at('x-eval', 'repo', '.git'), 'gitdir: /elsewhere');
  s.register({ path: s.at('running'), running: true }, ...['recent', 'with-plugin', 'worktree', 'baseline', 'example-source'].map((name) => s.at(name)));
  age(s.root);
  age(s.at('recent', 'wp-content', 'index.php'), 0);
  const run = s.run('--apply', '--keep', 'baseline');
  assert.equal(run.status, 0, run.stderr);
  for (const [name, why] of Object.entries(cases)) { kept(run, s.at(name), why); assert.ok(fs.existsSync(s.at(name))); }
  assert.ok(fs.existsSync(checkoutOutput));
  assert.deepEqual(s.deletes(), []);

  // The age is configurable.
  assert.equal(s.run('--apply', '--keep', 'baseline', '--age-days', '0').status, 0);
  assert.deepEqual(s.deletes(), [`site delete --path ${s.at('recent')} --no-files`]);
});

test('an unusable Studio list keeps everything that holds a site', (t) => {
  const s = setup(t);
  const old = site(s.at('example'));
  const held = site(s.at('a-eval', 'parity-capture', 'copy'));
  const bulk = write(s.at('b-eval', 'parity-capture', 'shot.png'));
  age(s.root);
  // Studio fails, answers without a list, and lists a site without its state.
  for (const answer of [null, 'not a list', JSON.stringify([{ path: old }])]) {
    if (answer !== null) fs.writeFileSync(s.list, answer);
    const run = s.run('--apply');
    assert.equal(run.status, 0, run.stderr);
    kept(run, old, /could not list/);
    assert.ok(fs.existsSync(old) && fs.existsSync(held));
  }
  assert.equal(fs.existsSync(bulk), false);
  assert.deepEqual(s.deletes(), []);
});

test('a site Studio fails to unregister keeps its files', (t) => {
  const s = setup(t, { hook: '[ "$2" = delete ] && { echo nope >&2; exit 1; }' });
  const old = site(s.at('example'));
  s.register(old);
  age(s.root);
  const run = s.run('--apply');
  assert.equal(run.status, 1);
  assert.match(run.stderr, /did not unregister.*nope/);
  assert.ok(fs.existsSync(path.join(old, 'wp-config.php')));
});

test('a site that starts or changes after planning is kept', (t) => {
  for (const [change, why] of [
    [(s) => `sed -i.bak 's/false/true/' '${s.list}'`, /running/],
    [(s) => `echo x > '${s.at('example', 'new.txt')}'`, /changed/],
    // Changed, but with an old timestamp.
    [(s) => `echo longer > '${s.at('example', 'wp-config.php')}'; touch -t 202001010000 '${s.at('example', 'wp-config.php')}'`, /changed during/],
  ]) {
    const s = setup(t, { hook: `[ "$2 $n" = "list 2" ] && . "$(dirname "$0")/change"` });
    fs.writeFileSync(path.join(s.base, 'change'), change(s));
    const old = site(s.at('example'));
    s.register(old);
    age(s.root);
    const run = s.run('--apply');
    kept(run, old, why);
    assert.ok(fs.existsSync(old));
    assert.deepEqual(s.deletes(), []);
  }
});

test('a site registered through another spelling of the root is matched, as /tmp and /private/tmp are', (t) => {
  const s = setup(t);
  const alias = path.join(s.base, 'alias');
  fs.mkdirSync(path.join(s.base, 'private'));
  const old = site(path.join(s.base, 'private', 'loop', 'old'));
  const live = site(path.join(s.base, 'private', 'loop', 'live'));
  fs.symlinkSync(path.join(s.base, 'private'), alias);
  const given = (name) => path.join(alias, 'loop', name);
  s.register(given('old'), { path: given('live'), running: true });
  age(path.join(s.base, 'private'));
  // The root is given resolved, then through the alias.
  kept(s.run(path.join(s.base, 'private', 'loop')), live, /running/);
  const run = s.run(path.join(alias, 'loop'), '--apply');
  assert.equal(run.status, 0, run.stderr);
  kept(run, live, /running/);
  assert.equal(fs.existsSync(old), false);
  assert.deepEqual(s.deletes(), [`site delete --path ${given('old')} --no-files`]);
});

test('symlinks are never followed out of the root', (t) => {
  const s = setup(t);
  const outside = site(path.join(s.base, 'outside', 'site'));
  const capture = write(path.join(s.base, 'outside', 'capture', 'index.html'));
  fs.symlinkSync(outside, s.at('linked'));
  const old = site(s.at('example'));
  fs.symlinkSync(path.dirname(capture), path.join(old, 'wp-content', 'capture'));
  fs.mkdirSync(s.at('x-eval', 'parity-capture'), { recursive: true });
  fs.symlinkSync(path.dirname(capture), s.at('x-eval', 'parity-capture', 'website'));
  s.register(outside, s.at('linked'), old);
  age(s.root);
  age(path.join(s.base, 'outside'));
  const run = s.run('--apply');
  assert.equal(run.status, 0, run.stderr);
  kept(run, s.at('linked'), /symlink/);
  assert.equal(fs.existsSync(old), false);
  assert.equal(fs.existsSync(s.at('x-eval', 'parity-capture', 'website')), false);
  assert.ok(fs.existsSync(path.join(outside, 'wp-config.php')) && fs.existsSync(capture));
  assert.deepEqual(s.deletes(), [`site delete --path ${old} --no-files`]);
});

test('unsafe roots and bad arguments are refused before Studio is asked', (t) => {
  const s = setup(t);
  const link = path.join(s.base, 'link');
  fs.symlinkSync(s.root, link);
  fs.mkdirSync(path.join(s.home, 'Studio'));
  write(path.join(s.base, 'repo', '.git', 'HEAD'));
  fs.mkdirSync(path.join(s.base, 'repo', 'loop'));
  fs.mkdirSync(path.join(s.base, 'example-source'));
  for (const root of ['/', '/tmp', '/usr', os.tmpdir(), s.home, path.join(s.home, 'Studio'), s.base, link, `${link}/`, path.join(s.base, 'missing'), site(path.join(s.base, 'site')), path.join(s.base, 'repo', 'loop'), path.join(s.base, 'example-source')]) {
    // Dry run: a missing guard must fail this test, not delete anything.
    const run = s.run(root);
    assert.equal(run.status, 2, `${root}: ${run.stdout}`);
    assert.match(run.stderr, /refusing/);
  }
  for (const args of [['--age-days', '-1'], ['--age-days', 'soon'], ['--age-days', ''], ['--keep', 'typo'], ['--force']]) assert.equal(s.run(...args).status, 2, args.join(' '));
  assert.deepEqual(s.calls(), ['']);
});
