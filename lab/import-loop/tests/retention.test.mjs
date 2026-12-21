import test from 'node:test';
import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { maxAgeDays, retain, sweep } from '../retain.mjs';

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
  assert.deepEqual([fresh, touched, live, board, status, ...protectedRoots].map((p) => fs.existsSync(p)), Array(8).fill(true));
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
