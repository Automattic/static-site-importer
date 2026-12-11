import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { mkdtempSync, rmSync, symlinkSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';

const doctor = fileURLToPath(new URL('../doctor.mjs', import.meta.url));
// studio.sh's own tools, without a global `studio`.
const shellTools = ['bash', 'dirname', 'mkdir'];
const which = (tool) => spawnSync('bash', ['-c', `command -v ${tool}`], { encoding: 'utf8' }).stdout.trim();
// The doctor checks the Studio CLI studio.sh runs, never a global `studio`.
const cases = [
  {
    name: 'reports the Studio CLI studio.sh runs from IMPORT_LOOP_STUDIO',
    studio: (dir) => {
      writeFileSync(join(dir, 'main.mjs'), "console.log('2.4.1');\n");
      return join(dir, 'main.mjs');
    },
    line: /^ok studio: found 2\.4\.1; required >=2\.4\.0$/m,
  },
  {
    name: 'reports the studio.sh remedy when its Studio CLI is absent',
    studio: (dir) => join(dir, 'absent.mjs'),
    line: /^missing studio: found none; required >=2\.4\.0; fix: run tools\.sh, or npm install --prefix \S+\/\.studio-cli wp-studio@latest, or set IMPORT_LOOP_STUDIO$/m,
  },
];

for (const { name, studio, line } of cases) {
  test(name, (t) => {
    const path = mkdtempSync(join(tmpdir(), 'loop-doctor-'));
    t.after(() => rmSync(path, { recursive: true, force: true }));
    symlinkSync(process.execPath, join(path, 'node'));
    for (const tool of shellTools) symlinkSync(which(tool), join(path, tool));

    const result = spawnSync(process.execPath, [doctor], {
      encoding: 'utf8',
      env: { ...process.env, PATH: path, IMPORT_LOOP_STUDIO: studio(path), IMPORT_LOOP_STUDIO_HOME: join(path, 'home') },
    });
    assert.ifError(result.error);
    assert.equal(result.status, 1, result.stderr);
    assert.match(result.stdout, line);
  });
}
