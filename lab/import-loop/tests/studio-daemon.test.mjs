import test from 'node:test';
import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';

const studioSh = new URL('../studio.sh', import.meta.url).pathname;
const runtime = `/run/user/${process.getuid?.()}`;
const systemd = fs.existsSync(`${runtime}/bus`)
  && spawnSync('systemd-run', ['--user', '--scope', '--quiet', 'true'], { env: { ...process.env, XDG_RUNTIME_DIR: runtime }, timeout: 3000 }).status === 0;

test('a site command starts the Studio daemon in its own unit, once', { skip: !systemd && 'needs a systemd user manager' }, () => {
  // A Homeboy TMPDIR can make the Unix socket path exceed Linux's limit.
  const dir = fs.mkdtempSync('/tmp/studio-daemon-');
  const home = path.join(dir, 'home');
  const pids = path.join(home, 'pids');
  fs.writeFileSync(path.join(dir, 'main.mjs'), '');
  fs.writeFileSync(path.join(dir, 'process-manager-daemon.mjs'), `import fs from 'node:fs'; import net from 'node:net';
const dir = process.env.HOME + '/.studio/daemon'; fs.mkdirSync(dir, { recursive: true });
fs.appendFileSync(process.env.HOME + '/pids', process.pid + ' ' + (process.env.HOMEBOY_JOB_MARK ?? 'clean') + '\\n');
net.createServer(socket => socket.end()).listen(dir + '/daemon.sock');`);
  const run = (...args) => spawnSync('bash', [studioSh, ...args], {
    encoding: 'utf8', timeout: 10000,
    env: { ...process.env, XDG_RUNTIME_DIR: path.join(dir, 'private'), HOMEBOY_JOB_MARK: 'job', IMPORT_LOOP_STUDIO: path.join(dir, 'main.mjs'), IMPORT_LOOP_STUDIO_HOME: home, IMPORT_LOOP_WP_VERSION: '6.9' },
  });
  let pid;
  try {
    assert.equal(run('wp', 'option', 'get', 'home').status, 0);
    assert.ok(!fs.existsSync(pids), 'wp needs no daemon');
    for (const verb of ['start', 'stop']) {
      const result = run('site', verb, '--path', dir);
      assert.equal(result.status, 0, result.stderr);
    }
    const started = fs.readFileSync(pids, 'utf8').trim().split('\n');
    assert.equal(started.length, 1, 'a daemon that answers is reused');
    let mark;
    [pid, mark] = started[0].split(' ');
    assert.equal(mark, 'clean', "the daemon does not inherit the job's environment");
    assert.match(fs.readFileSync(`/proc/${pid}/cgroup`, 'utf8'), /import-loop-studio-\d+\.service/);
  } finally {
    if (pid) process.kill(Number(pid));
    fs.rmSync(dir, { recursive: true, force: true });
  }
});
