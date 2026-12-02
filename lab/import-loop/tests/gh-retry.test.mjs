import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';

// The loop's cadences run for days, and GitHub's API times out now and then
// ("TLS handshake timeout"). lib.mjs's `gh` retries those; a script that runs
// `gh` itself fails its whole step on the first one (corpus-pr.mjs did).
test('loop scripts reach GitHub only through lib.mjs gh, which retries transient failures', () => {
  const dir = new URL('../', import.meta.url);
  const direct = fs.readdirSync(dir).filter((f) => f.endsWith('.mjs') && f !== 'lib.mjs').filter((f) => /(execFileSync|spawnSync|spawn|execSync)\(\s*['"]gh['"]/.test(fs.readFileSync(new URL(f, dir), 'utf8')));
  assert.deepEqual(direct, []);
});
