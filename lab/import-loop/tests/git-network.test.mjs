import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { gitNetwork } from '../git-network.mjs';

const timeout = "fatal: unable to access 'https://example.test/repo/': Connection timed out";
const missing = "fatal: couldn't find remote ref refs/heads/missing";
const forbidden = 'fatal: unable to access remote: The requested URL returned error: 403';
const exhausted = 'error: RPC failed; HTTP 503 curl 22 The requested URL returned error: 503';

test('network Git retries only transport failures within its attempt budget', async (t) => {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'loop-git-'));
  t.after(() => fs.rmSync(dir, { recursive: true, force: true }));
  fs.writeFileSync(path.join(dir, 'git'), `#!/bin/sh
printf 'attempt\\n' >> "$GIT_ATTEMPTS"
case $(wc -l < "$GIT_ATTEMPTS" | tr -d ' ') in
  1) printf '%s\\n' "$GIT_FIRST_ERROR" >&2; exit 128 ;;
esac
if [ -n "$GIT_LAST_ERROR" ]; then
  printf '%s\\n' "$GIT_LAST_ERROR" >&2
  exit 128
fi
printf 'sha\\trefs/heads/main\\n'
`, { mode: 0o755 });

  for (const { name, first, last, attempts, stderr } of [
    { name: 'timeout then success', first: timeout, attempts: 2 },
    { name: 'missing ref', first: missing, attempts: 1, stderr: missing },
    { name: 'permanent HTTP error', first: forbidden, attempts: 1, stderr: forbidden },
    { name: 'exhausted transport failures', first: timeout, last: exhausted, attempts: 3, stderr: exhausted },
  ]) {
    await t.test(name, () => {
      const log = path.join(dir, 'attempts');
      fs.writeFileSync(log, '');
      const env = { ...process.env, PATH: `${dir}:${process.env.PATH}`, IMPORT_LOOP_GIT_RETRY_DELAY: '0', GIT_ATTEMPTS: log, GIT_FIRST_ERROR: first, GIT_LAST_ERROR: last ?? '' };
      const run = () => gitNetwork(['ls-remote', 'https://example.test/repo', 'refs/heads/main'], { env, quiet: true });
      if (stderr) assert.throws(run, { status: 128, stderr: `${stderr}\n` });
      else assert.equal(run(), 'sha\trefs/heads/main\n');
      assert.equal(fs.readFileSync(log, 'utf8'), 'attempt\n'.repeat(attempts));
    });
  }
});
