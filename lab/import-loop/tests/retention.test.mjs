import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { retain } from '../retain.mjs';

test('retention stops a slug\'s Studio sites and drops them, keeping the scored pass site', (t) => {
  const runs = fs.mkdtempSync(path.join(os.tmpdir(), 'retain-'));
  t.after(() => fs.rmSync(runs, { recursive: true, force: true }));
  // A stand-in Studio CLI (IMPORT_LOOP_STUDIO, the seam studio.sh runs) that logs each call.
  const log = path.join(runs, 'studio.log');
  const studio = path.join(runs, 'studio');
  fs.writeFileSync(studio, `#!/usr/bin/env bash\necho "$*" >> ${JSON.stringify(log)}\n`, { mode: 0o755 });
  const previous = { cli: process.env.IMPORT_LOOP_STUDIO, home: process.env.IMPORT_LOOP_STUDIO_HOME };
  Object.assign(process.env, { IMPORT_LOOP_STUDIO: studio, IMPORT_LOOP_STUDIO_HOME: path.join(runs, 'home') });
  t.after(() => {
    for (const [key, value] of [['IMPORT_LOOP_STUDIO', previous.cli], ['IMPORT_LOOP_STUDIO_HOME', previous.home]]) if (value === undefined) delete process.env[key]; else process.env[key] = value;
  });

  const site = (dir) => { fs.mkdirSync(dir, { recursive: true }); fs.writeFileSync(path.join(dir, 'wp-config.php'), ''); return dir; };
  const old = site(path.join(runs, 'wix-p1', 'site'));
  const kept = site(path.join(runs, 'wix-p2', 'site'));
  const trunk = site(path.join(runs, 'wix-p2-triage', 'trunk-site'));
  const head = site(path.join(runs, 'wix-p2-confirm', 'abc', 'heads', 'be-1-aaaa-on-bbbb-site'));
  const other = site(path.join(runs, 'other-p1', 'site'));
  const findings = path.join(runs, 'wix-p2-eval', 'findings.json');
  fs.mkdirSync(path.dirname(findings)); fs.writeFileSync(findings, '{}');

  assert.equal(retain(runs, 'wix', 2), 3);
  assert.deepEqual([old, kept, trunk, head, other, findings].map((p) => fs.existsSync(p)), [false, true, false, false, true, true]);
  const calls = fs.readFileSync(log, 'utf8').trim().split('\n').sort();
  assert.deepEqual(calls, [
    ...[old, trunk, head].map((dir) => `site delete --path ${dir} --no-files`),
    `site stop --path ${kept}`,
  ].sort());
});
