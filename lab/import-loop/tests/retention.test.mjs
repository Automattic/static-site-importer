import test from 'node:test';
import assert from 'node:assert/strict';
import { spawn, spawnSync } from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { maxAgeDays, retain, sweep } from '../retain.mjs';

test('retention stops a slug\'s servers and removes its sites, keeping the scored pass site', async () => {
  const runs = fs.mkdtempSync(path.join(os.tmpdir(), 'retain-'));
  const site = (dir) => { fs.mkdirSync(dir, { recursive: true }); fs.writeFileSync(path.join(dir, 'wp-config.php'), ''); return dir; };
  const old = site(path.join(runs, 'wix-p1', 'site'));
  const kept = site(path.join(runs, 'wix-p2', 'site'));
  const trunk = site(path.join(runs, 'wix-p2-triage', 'trunk-site'));
  const head = site(path.join(runs, 'wix-p2-confirm', 'abc', 'heads', 'be-1-aaaa-on-bbbb-site'));
  const other = site(path.join(runs, 'other-p1', 'site'));
  const findings = path.join(runs, 'wix-p2-eval', 'findings.json');
  fs.mkdirSync(path.dirname(findings)); fs.writeFileSync(findings, '{}');
  // A served site: a process group like reimport.sh's setsid server.
  const server = spawn('sleep', ['60'], { detached: true, stdio: 'ignore' });
  fs.writeFileSync(path.join(kept, '.server.pid'), String(server.pid));
  const exited = new Promise((resolve) => server.on('exit', (code, signal) => resolve(signal)));

  assert.equal(retain(runs, 'wix', 2), 3);
  assert.equal(await exited, 'SIGTERM');
  assert.deepEqual([old, kept, trunk, head, other, findings].map((p) => fs.existsSync(p)), [false, true, false, false, true, true]);
});

const write = (file, text = 'x') => { fs.mkdirSync(path.dirname(file), { recursive: true }); fs.writeFileSync(file, text); return file; };
const age = (target, days) => {
  const when = new Date(Date.now() - days * 86400e3);
  const walk = (p) => { if (fs.lstatSync(p).isDirectory() && !fs.lstatSync(p).isSymbolicLink()) for (const c of fs.readdirSync(p)) walk(path.join(p, c)); try { fs.utimesSync(p, when, when); } catch {} };
  walk(target);
};

test('retention prunes check sources and parity captures but keeps the record', () => {
  const runs = fs.mkdtempSync(path.join(os.tmpdir(), 'retain-'));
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

test('the sweep age backstop removes stale entries but never live or protected ones', async () => {
  const runs = fs.mkdtempSync(path.join(os.tmpdir(), 'sweep-'));
  const stale = write(path.join(runs, 'old-p1-triage', 'heads', 'h-checks-x', 'acceptance.json'));
  const snapshot = write(path.join(runs, 'corpus.pre-v100', 'a.json'));
  const fresh = write(path.join(runs, 'new-p1-eval', 'findings.json'));
  const touched = write(path.join(runs, 'mixed-p1', 'recent.log'));
  write(path.join(runs, 'mixed-p1', 'old.log'));
  const protectedRoots = ['loops', 'corpus', 'clones'].map((root) => write(path.join(runs, root, 'x', 'file')));
  const board = write(path.join(runs, 'old-scoreboard.jsonl'), '{"iteration":1}\n');
  const status = write(path.join(runs, 'old-status.md'));
  const live = path.join(runs, 'served-p1', 'site');
  write(path.join(live, 'wp-config.php'));
  const dead = path.join(runs, 'dead-p1', 'site');
  write(path.join(dead, 'wp-config.php'));
  const server = spawn('sleep', ['60'], { detached: true, stdio: 'ignore' });
  write(path.join(live, '.server.pid'), String(server.pid));
  const gone = spawn('true', [], { detached: true, stdio: 'ignore' });
  await new Promise((resolve) => gone.on('exit', resolve));
  write(path.join(dead, '.server.pid'), String(gone.pid));
  for (const entry of fs.readdirSync(runs)) age(path.join(runs, entry), 10);
  fs.utimesSync(touched, new Date(), new Date());
  age(path.join(runs, 'new-p1-eval'), 1);

  const { expired } = sweep(runs, 2, 7);
  server.kill('SIGKILL');
  assert.deepEqual(expired.sort(), ['corpus.pre-v100', 'dead-p1', 'old-p1-triage']);
  assert.deepEqual([stale, snapshot, dead].map((p) => fs.existsSync(p)), [false, false, false]);
  assert.deepEqual([fresh, touched, live, board, status, ...protectedRoots].map((p) => fs.existsSync(p)), Array(8).fill(true));
});

test('the age backstop defaults to 7 days and reads its override', () => {
  assert.equal(maxAgeDays(undefined), 7);
  assert.equal(maxAgeDays(''), 7);
  assert.equal(maxAgeDays('0'), 7);
  assert.equal(maxAgeDays('nope'), 7);
  assert.equal(maxAgeDays('3'), 3);
});

test('accept links the capture into its source instead of copying it', () => {
  const work = fs.mkdtempSync(path.join(os.tmpdir(), 'accept-'));
  const capture = write(path.join(work, 'capture', 'capture-receipt.json'), '{}');
  const out = path.join(work, 'out');
  // A missing base fails the gate after it lays out the source.
  const run = spawnSync('node', [new URL('../gates/accept.mjs', import.meta.url).pathname, '--base-findings', path.join(work, 'missing.json'), '--candidate-url', 'http://127.0.0.1:1', '--candidate-site', work, '--capture', path.dirname(capture), '--url', 'https://example.com/', '--signature', 's', '--wp-cli', 'wp', '--out', out], { encoding: 'utf8' });
  assert.notEqual(run.status, 0);
  const linked = path.join(out, 'source', 'example.com');
  assert.ok(fs.lstatSync(linked).isSymbolicLink());
  assert.equal(fs.realpathSync(linked), fs.realpathSync(path.dirname(capture)));
});
