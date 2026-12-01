import { test } from 'node:test';
import assert from 'node:assert/strict';
import { execFileSync, spawnSync } from 'node:child_process';
import fs from 'node:fs';
import net from 'node:net';
import os from 'node:os';
import path from 'node:path';

// gates/serve.sh writes <site>/.serve.sh, which evaluate.mjs and every gate
// run to serve a site. macOS has no setsid(1), and timeout(1) only with
// Homebrew coreutils: the script must still start a server that leads its own
// process group, so `kill -- -<pid>` stops it with its workers.
const serve = path.resolve(new URL('../gates/serve.sh', import.meta.url).pathname);
const which = (name) => spawnSync('bash', ['-c', `command -v ${name}`], { encoding: 'utf8' }).stdout.trim();
const freePort = () => new Promise((resolve) => {
  const server = net.createServer().listen(0, '127.0.0.1', () => { const { port } = server.address(); server.close(() => resolve(port)); });
});
const alive = (pid) => { try { process.kill(pid, 0); return true; } catch { return false; } };

// A PATH holding only the tools the script needs, so setsid and timeout are
// absent whatever the host has.
function bareBin(root) {
  const bin = path.join(root, 'bin');
  fs.mkdirSync(bin);
  for (const tool of ['bash', 'curl', 'php', 'perl', 'seq', 'sleep', 'cat']) {
    const found = which(tool);
    if (!found) return null;
    fs.symlinkSync(found, path.join(bin, tool));
  }
  return bin;
}

for (const [name, minimal] of [['with the host PATH', false], ['without setsid or timeout on PATH', true]]) {
  test(`serve.sh starts a stoppable server ${name}`, async (t) => {
    const root = fs.mkdtempSync(path.join(os.tmpdir(), 'serve-'));
    const site = path.join(root, 'site');
    fs.mkdirSync(site);
    fs.writeFileSync(path.join(site, 'index.php'), '<?php echo "served";');
    const env = { ...process.env };
    if (minimal) {
      const bin = bareBin(root);
      if (!bin) return t.skip('bash, curl, php, perl, seq, sleep and cat are required');
      env.PATH = bin;
      assert.equal(spawnSync(path.join(bin, 'bash'), ['-c', 'command -v setsid || command -v timeout || command -v gtimeout'], { env }).status, 1);
    }
    const port = await freePort();
    let pid;
    try {
      execFileSync(which('bash'), [serve, site, String(port)], { env, stdio: ['ignore', 'pipe', 'pipe'] });
      pid = Number(fs.readFileSync(path.join(site, '.server.pid'), 'utf8'));
      const response = await fetch(`http://127.0.0.1:${port}/`);
      assert.equal(await response.text(), 'served');
      // Its own process group leader, as `kill -- -<pid>` requires.
      assert.equal(Number(execFileSync('ps', ['-o', 'pgid=', '-p', String(pid)], { encoding: 'utf8' }).trim()), pid);
      // Run again while it answers: a no-op that keeps the same server.
      execFileSync(which('bash'), [path.join(site, '.serve.sh')], { env });
      assert.equal(Number(fs.readFileSync(path.join(site, '.server.pid'), 'utf8')), pid);
      process.kill(-pid, 'SIGTERM');
      for (let i = 0; i < 50 && alive(pid); i++) await new Promise((r) => setTimeout(r, 100));
      assert.equal(alive(pid), false, 'kill -- -<pid> stops the server');
      pid = null;
    } finally {
      if (pid) try { process.kill(-pid, 'SIGKILL'); } catch {}
      fs.rmSync(root, { recursive: true, force: true });
    }
  });
}
