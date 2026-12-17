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
  const root = fs.realpathSync(fs.mkdtempSync(path.join(os.tmpdir(), 'tools-pin-')));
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
      for (const file of ['tools.sh', 'git-network.sh']) {
        fs.copyFileSync(path.join(path.dirname(tools), file), path.join(repo, dir, file));
      }
      fs.writeFileSync(path.join(repo, dir, 'loop.json'), '{}');
      git('add', '-A'); git('commit', '-qm', dir);
      commits[dir] = git('rev-parse', 'HEAD');
    }
    // origin is the repository itself, so tools.sh's fetch succeeds offline.
    git('remote', 'add', 'origin', repo);
    // npm stands in for the registry: the latest wp-studio is 9.9.9.
    const bin = path.join(root, 'bin');
    fs.mkdirSync(bin);
    fs.writeFileSync(path.join(bin, 'npm'), `#!/bin/bash
case "$1" in
  ci) mkdir -p node_modules ;;
  view) echo 9.9.9 ;;
  install) prefix=; links=1; while [ $# -gt 0 ]; do [ "$1" = --prefix ] && prefix=$2; [ "$1" = --no-bin-links ] && links=; shift; done
    mkdir -p "$prefix/node_modules/wp-studio/dist/cli"; echo 'console.log("studio 9.9.9")' > "$prefix/node_modules/wp-studio/dist/cli/main.mjs"
    [ -n "$links" ] && mkdir -p "$prefix/node_modules/.bin" && ln -s ../wp-studio/dist/cli/main.mjs "$prefix/node_modules/.bin/studio"
    echo install >> "${path.join(root, 'installs')}" ;;
esac
`, { mode: 0o755 });
    const env = { ...process.env, PATH: `${bin}:${process.env.PATH}`, HOMEBOY_STEP_OUTPUT: '' };
    delete env.IMPORT_LOOP_STUDIO;
    for (const [dir, commit] of Object.entries(commits)) {
      const out = JSON.parse(execFileSync('bash', [tools, repo, commit, path.join(root, 'runs')], { encoding: 'utf8', env }));
      assert.equal(out.dir, path.join(root, 'runs', 'loops', commit, dir));
      assert.ok(fs.existsSync(path.join(out.dir, 'loop.json')), `${dir}: ${out.dir}`);
      // The pin runs the latest wp-studio release, installed once per version.
      assert.equal(fs.realpathSync(path.join(root, 'runs', 'loops', commit, '.studio-cli')), path.join(root, 'runs', 'loops', 'studio-9.9.9-nb'));
    }
    // Triage hands the install to Cook as a gate input, which holds only
    // regular files and directories.
    const links = fs.readdirSync(path.join(root, 'runs', 'loops', 'studio-9.9.9-nb'), { recursive: true, withFileTypes: true }).filter((e) => !e.isFile() && !e.isDirectory());
    assert.deepEqual(links.map((e) => e.name), []);
    assert.equal(fs.readFileSync(path.join(root, 'installs'), 'utf8'), 'install\n');
  } finally { fs.rmSync(root, { recursive: true, force: true }); }
});

// A chain's tools.sh is its previous pin; a commit that adds a step to its pin
// (the Studio CLI) needs that step run by the commit's own tools.sh.
test('tools.sh hands a pin to the pinned commit\'s own tools.sh', () => {
  const root = fs.realpathSync(fs.mkdtempSync(path.join(os.tmpdir(), 'tools-own-')));
  const repo = path.join(root, 'repo');
  const git = (...args) => execFileSync('git', ['-C', repo, ...args], { encoding: 'utf8' }).trim();
  try {
    fs.mkdirSync(path.join(repo, 'lab/import-loop'), { recursive: true });
    execFileSync('git', ['init', '-q', repo]);
    git('config', 'user.email', 't@localhost'); git('config', 'user.name', 't');
    fs.writeFileSync(path.join(repo, 'package-lock.json'), '{"lockfileVersion":3,"packages":{}}');
    fs.writeFileSync(path.join(repo, 'lab/import-loop/loop.json'), '{}');
    fs.writeFileSync(path.join(repo, 'lab/import-loop/tools.sh'), 'echo "{\\"dir\\":\\"newer\\",\\"commit\\":\\"$2\\"}"\n');
    git('add', '-A'); git('commit', '-qm', 'newer tools.sh');
    git('remote', 'add', 'origin', repo);
    const bin = path.join(root, 'bin');
    fs.mkdirSync(bin);
    fs.writeFileSync(path.join(bin, 'npm'), '#!/bin/bash\n[ "$1" = ci ] && mkdir -p node_modules\n', { mode: 0o755 });
    const env = { ...process.env, PATH: `${bin}:${process.env.PATH}`, HOMEBOY_STEP_OUTPUT: '' };
    delete env.IMPORT_LOOP_TOOLS_PINNED;
    const out = JSON.parse(execFileSync('bash', [tools, repo, 'HEAD', path.join(root, 'runs')], { encoding: 'utf8', env }));
    assert.deepEqual(out, { dir: 'newer', commit: git('rev-parse', 'HEAD') });
  } finally { fs.rmSync(root, { recursive: true, force: true }); }
});
