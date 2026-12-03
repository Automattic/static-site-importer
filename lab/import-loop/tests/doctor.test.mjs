import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { mkdtempSync, rmSync, symlinkSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';

const doctor = fileURLToPath(new URL('../doctor.mjs', import.meta.url));
const cases = [
  {
    name: 'reports the Studio install command when PATH contains only Node',
    status: 1,
    line: /^missing studio: found none; required >=2\.4\.0; fix: npm install -g wp-studio$/m,
  },
];

for (const { name, status, line } of cases) {
  test(name, (t) => {
    const path = mkdtempSync(join(tmpdir(), 'loop-doctor-'));
    t.after(() => rmSync(path, { recursive: true, force: true }));
    symlinkSync(process.execPath, join(path, 'node'));

    const result = spawnSync(process.execPath, [doctor], {
      encoding: 'utf8',
      env: { ...process.env, PATH: path },
    });
    assert.ifError(result.error);
    assert.equal(result.status, status, result.stderr);
    assert.match(result.stdout, line);
  });
}
