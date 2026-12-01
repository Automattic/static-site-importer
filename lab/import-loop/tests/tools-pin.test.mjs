// tools.sh pins a commit for a running chain. The chain's own tools.sh is an
// older pin, so the loop directory has to come from the pinned commit: when a
// commit moved the loop (tools/import-loop -> lab/import-loop), chains pinned a
// directory that did not exist and every later step failed.
import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { execFileSync } from 'node:child_process';

const tools = path.resolve(import.meta.dirname, '..', 'tools.sh');

test('tools.sh pins the loop directory the pinned commit has', () => {
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'tools-pin-'));
  const repo = path.join(root, 'repo');
  const git = (...args) => execFileSync('git', ['-C', repo, ...args], { encoding: 'utf8' }).trim();
  try {
    fs.mkdirSync(repo);
    execFileSync('git', ['init', '-q', repo]);
    git('config', 'user.email', 't@localhost'); git('config', 'user.name', 't');
    fs.writeFileSync(path.join(repo, 'package.json'), '{"name":"t","version":"0.0.0"}');
    fs.writeFileSync(path.join(repo, 'package-lock.json'), '{"name":"t","version":"0.0.0","lockfileVersion":3,"packages":{"":{"name":"t","version":"0.0.0"}}}');
    const commits = {};
    for (const dir of ['tools/import-loop', 'lab/import-loop']) {
      fs.rmSync(path.join(repo, 'tools'), { recursive: true, force: true });
      fs.mkdirSync(path.join(repo, dir), { recursive: true });
      fs.copyFileSync(tools, path.join(repo, dir, 'tools.sh'));
      fs.writeFileSync(path.join(repo, dir, 'loop.json'), '{}');
      git('add', '-A'); git('commit', '-qm', dir);
      commits[dir] = git('rev-parse', 'HEAD');
    }
    // origin is the repository itself, so tools.sh's fetch succeeds offline.
    git('remote', 'add', 'origin', repo);
    for (const [dir, commit] of Object.entries(commits)) {
      const out = JSON.parse(execFileSync('bash', [tools, repo, commit, path.join(root, 'runs')], { encoding: 'utf8', env: { ...process.env, HOMEBOY_STEP_OUTPUT: '' } }));
      assert.equal(out.dir, path.join(root, 'runs', 'loops', commit, dir));
      assert.ok(fs.existsSync(path.join(out.dir, 'loop.json')), `${dir}: ${out.dir}`);
    }
  } finally { fs.rmSync(root, { recursive: true, force: true }); }
});
