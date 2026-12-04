import test from 'node:test';
import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';

const evaluate = new URL('../evaluate.mjs', import.meta.url).pathname;

// A Studio CLI that records each call (its argv and STUDIO_TAG) and fails a
// start when STUDIO_FAIL_START is set, as a stopped site's Studio would.
function fakeStudio() {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'evaluate-studio-'));
  const bin = path.join(dir, 'studio');
  const log = path.join(dir, 'calls.log');
  fs.writeFileSync(bin, `#!/usr/bin/env bash
echo "\${STUDIO_TAG:-plain} $*" >> ${JSON.stringify(log)}
if [ "$1 $2" = "site start" ] && [ -n "\${STUDIO_FAIL_START:-}" ]; then echo "site start refused" >&2; exit 3; fi
`, { mode: 0o755 });
  const site = path.join(dir, 'site');
  fs.mkdirSync(site);
  fs.writeFileSync(path.join(site, 'wp-config.php'), '<?php');
  const calls = () => (fs.existsSync(log) ? fs.readFileSync(log, 'utf8').trim().split('\n') : []);
  // No --url: evaluation stops at its argument check, after the start.
  const run = (wpCli, env = {}) => spawnSync(process.execPath, [evaluate, '--site', site, ...(wpCli ? ['--wp-cli', wpCli] : []), '--out', path.join(dir, 'eval')], { encoding: 'utf8', env: { ...process.env, ...env } });
  return { dir, bin, site, calls, run };
}

test('evaluate starts and stops the site with the Studio its --wp-cli names', async (t) => {
  await t.test('`<studio> wp` starts and stops through `<studio>`', () => {
    const { bin, site, calls, run } = fakeStudio();
    const result = run(`${bin} wp`);
    assert.match(result.stderr, /evaluate_argument_missing/);
    assert.deepEqual(calls(), [
      `plain site start --path ${site} --skip-browser --skip-log-details`,
      `plain site stop --path ${site}`,
    ]);
  });

  await t.test('a prefix before the Studio CLI is kept', () => {
    const { bin, site, calls, run } = fakeStudio();
    run(`env STUDIO_TAG=prefixed ${bin} wp`);
    assert.deepEqual(calls(), [
      `prefixed site start --path ${site} --skip-browser --skip-log-details`,
      `prefixed site stop --path ${site}`,
    ]);
  });

  await t.test('without --wp-cli the loop\'s own studio.sh serves the site', () => {
    const { dir, bin, site, calls, run } = fakeStudio();
    // studio.sh runs IMPORT_LOOP_STUDIO under its shared Studio HOME.
    run('', { IMPORT_LOOP_STUDIO: bin, IMPORT_LOOP_STUDIO_HOME: path.join(dir, 'home'), STUDIO_TAG: 'loop' });
    assert.deepEqual(calls(), [
      `loop site start --path ${site} --skip-browser --skip-log-details`,
      `loop site stop --path ${site}`,
    ]);
  });

  await t.test('a start that fails is reported, not ignored', () => {
    const { bin, site, run } = fakeStudio();
    const result = run(`${bin} wp`, { STUDIO_FAIL_START: '1' });
    assert.match(result.stderr, /studio_start_failed: /);
    assert.ok(result.stderr.includes(site), result.stderr);
    assert.match(result.stderr, /site start refused/);
  });
});
