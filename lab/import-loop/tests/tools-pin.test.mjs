// tools.sh pins a commit for a running chain. The chain's own tools.sh is an
// older pin, so the loop directory has to come from the pinned commit: when a
// commit moved the loop (tools/import-loop -> lab/import-loop), chains pinned a
// directory that did not exist and every later step failed.
import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { execFileSync, spawnSync } from 'node:child_process';

const tools = path.resolve(import.meta.dirname, '..', 'tools.sh');

// A repository whose commits each hold the loop, and a PATH where npm and curl
// stand in for the network. The current nightly is <root>/nightly (a build
// number); an archive holds bin/ and cli/ as Studio's does, and <root>/broken
// makes its download fail or its content not an archive.
function fixture(t, dirs) {
  const root = fs.realpathSync(fs.mkdtempSync(path.join(os.tmpdir(), 'tools-pin-')));
  t.after(() => fs.rmSync(root, { recursive: true, force: true }));
  const repo = path.join(root, 'repo'), runs = path.join(root, 'runs'), loops = path.join(runs, 'loops'), bin = path.join(root, 'bin');
  const git = (...args) => execFileSync('git', ['-C', repo, ...args], { encoding: 'utf8' }).trim();
  for (const dir of [repo, bin, path.join(root, 'bundle', 'bin'), path.join(root, 'bundle', 'cli')]) fs.mkdirSync(dir, { recursive: true });
  execFileSync('git', ['init', '-q', repo]);
  git('config', 'user.email', 't@localhost'); git('config', 'user.name', 't');
  fs.writeFileSync(path.join(repo, 'package.json'), '{"name":"t","version":"0.0.0"}');
  fs.writeFileSync(path.join(repo, 'package-lock.json'), '{"name":"t","version":"0.0.0","lockfileVersion":3,"packages":{"":{"name":"t","version":"0.0.0"}}}');
  const commits = dirs.map((dir, index) => {
    for (const old of ['tools', 'lab']) fs.rmSync(path.join(repo, old), { recursive: true, force: true });
    fs.mkdirSync(path.join(repo, dir), { recursive: true });
    for (const file of ['tools.sh', 'git-network.sh', 'studio-install.sh']) fs.copyFileSync(path.join(path.dirname(tools), file), path.join(repo, dir, file));
    fs.writeFileSync(path.join(repo, dir, 'loop.json'), JSON.stringify({ index }));
    git('add', '-A'); git('commit', '-qm', `${index}`);
    return git('rev-parse', 'HEAD');
  });
  // origin is the repository itself, so tools.sh's fetch succeeds offline.
  git('remote', 'add', 'origin', repo);
  fs.writeFileSync(path.join(root, 'bundle', 'bin', 'node'), '');
  fs.writeFileSync(path.join(root, 'bundle', 'cli', 'main.mjs'), 'console.log("2.8.0-dev1")\n');
  execFileSync('tar', ['-czf', path.join(root, 'studio.tgz'), '-C', path.join(root, 'bundle'), '.']);
  fs.writeFileSync(path.join(bin, 'npm'), '#!/bin/bash\n[ "$1" = ci ] && mkdir -p node_modules\n', { mode: 0o755 });
  fs.writeFileSync(path.join(bin, 'curl'), `#!/bin/bash
root=${root}; out=
broken=$(cat "$root/broken" 2> /dev/null)
while [ $# -gt 1 ]; do [ "$1" = -o ] && out=$2; shift; done
echo "$1" >> "$root/requests"
case "$1" in
  */nightly/full-install)
    [ "$broken" = resolve ] && exit 6
    case "$1" in */linux-x64/*) p=linux-x64 ;; */linux-arm64/*) p=linux-arm64 ;; */mac-silicon/*) p=darwin-arm64 ;; */mac-intel/*) p=darwin-x64 ;; esac
    printf %s "https://cdn.test/studio-cli-$p-$(cat "$root/nightly").tgz" ;;
  *.tgz)
    [ "$broken" = download ] && exit 22
    if [ "$broken" = extract ]; then echo 'not an archive' > "$out"; else cp "$root/studio.tgz" "$out"; fi ;;
  *) exit 3 ;;
esac
`, { mode: 0o755 });
  const env = { ...process.env, PATH: `${bin}:${process.env.PATH}`, HOMEBOY_STEP_OUTPUT: '' };
  for (const key of ['IMPORT_LOOP_STUDIO', 'IMPORT_LOOP_TOOLS_PINNED']) delete env[key];
  const nightly = (build, broken = '') => { fs.writeFileSync(path.join(root, 'nightly'), String(build)); fs.writeFileSync(path.join(root, 'broken'), broken); };
  nightly(506);
  const requests = () => fs.existsSync(path.join(root, 'requests')) ? fs.readFileSync(path.join(root, 'requests'), 'utf8').trim().split('\n') : [];
  const pin = (commit, extra = {}) => spawnSync('bash', [tools, repo, commit, runs], { encoding: 'utf8', env: { ...env, ...extra } });
  const age = (dir) => { const old = new Date(Date.now() - 5 * 86400e3); fs.utimesSync(dir, old, old); };
  return { root, loops, commits, env, nightly, requests, pin, age, linked: (commit) => fs.realpathSync(path.join(loops, commit, '.studio-cli')) };
}
const succeeded = (run) => { assert.equal(run.status, 0, run.stderr); return JSON.parse(run.stdout); };

test('tools.sh pins the loop directory the pinned commit has, and installs each Studio nightly once', (t) => {
  const dirs = ['tools/import-loop', 'lab/import-loop'];
  const f = fixture(t, dirs);
  const studio = path.join(f.loops, 'studio-nightly-506');
  for (const [index, commit] of f.commits.entries()) {
    const out = succeeded(f.pin(commit));
    assert.equal(out.dir, path.join(f.loops, commit, dirs[index]));
    assert.ok(fs.existsSync(path.join(out.dir, 'loop.json')), out.dir);
    assert.equal(f.linked(commit), studio);
  }
  assert.equal(f.requests().filter((url) => url.endsWith('.tgz')).length, 1, 'one download for two pins');
  // Only cli/, at the path studio.sh reads. Triage hands the install to Cook as
  // a gate input, which holds only regular files and directories.
  const files = fs.readdirSync(studio, { recursive: true, withFileTypes: true }).filter((e) => !e.isDirectory());
  assert.ok(files.every((e) => e.isFile()));
  assert.deepEqual(files.map((e) => path.relative(studio, path.join(e.parentPath, e.name))).sort(), ['node_modules/wp-studio/dist/cli/main.mjs', 'node_modules/wp-studio/package.json']);
  const { version, archive } = JSON.parse(fs.readFileSync(path.join(studio, 'node_modules/wp-studio/package.json'), 'utf8'));
  assert.equal(version, '0.0.0-nightly.506');
  assert.match(archive, /^https:\/\/cdn\.test\/studio-cli-[a-z]+-[a-z0-9]+-506\.tgz$/);

  // A pin keeps its build when a newer nightly appears, without asking again.
  f.nightly(507);
  const before = f.requests().length;
  succeeded(f.pin(f.commits[0]));
  assert.equal(f.linked(f.commits[0]), studio);
  assert.equal(f.requests().length, before);

  // The recorded archive installs that build, not the current nightly, for this platform.
  const scratch = path.join(f.root, 'scratch');
  execFileSync('bash', [path.join(path.dirname(tools), 'studio-install.sh'), scratch, 'https://cdn.test/studio-cli-other-cpu-506.tgz'], { env: f.env });
  assert.deepEqual(JSON.parse(fs.readFileSync(path.join(scratch, 'node_modules/wp-studio/package.json'), 'utf8')), { name: 'wp-studio', version, archive });
});

test('a Studio nightly that cannot be installed fails the pin, and the next pass retries', (t) => {
  const f = fixture(t, ['lab/import-loop']);
  const [commit] = f.commits;
  // An earlier install is no fallback.
  fs.mkdirSync(path.join(f.loops, 'studio-2.7.1-nb'), { recursive: true });
  for (const [broken, message] of [['resolve', /could not resolve the current nightly/], ['download', /could not download/], ['extract', /could not extract/]]) {
    f.nightly(506, broken);
    const run = f.pin(commit);
    assert.notEqual(run.status, 0, broken);
    assert.match(run.stderr, message);
    assert.equal(run.stdout, '');
    assert.deepEqual(fs.readdirSync(f.loops).filter((name) => name.startsWith('studio-')), ['studio-2.7.1-nb'], broken);
    assert.ok(!fs.existsSync(path.join(f.loops, commit, '.studio-cli')));
  }
  f.nightly(506);
  succeeded(f.pin(commit));
  assert.equal(f.linked(commit), path.join(f.loops, 'studio-nightly-506'));
});

test('tools.sh removes an old Studio install no pin links to', (t) => {
  const f = fixture(t, ['lab/import-loop', 'lab/import-loop']);
  const [first, second] = f.commits;
  succeeded(f.pin(first));
  for (const name of ['studio-2.7.1-nb', 'studio-nightly-505']) fs.mkdirSync(path.join(f.loops, name));
  for (const name of ['studio-2.7.1-nb', 'studio-nightly-506']) f.age(path.join(f.loops, name));
  f.nightly(507);
  succeeded(f.pin(second));
  const installs = () => fs.readdirSync(f.loops).filter((name) => name.startsWith('studio-')).sort();
  assert.deepEqual(installs(), ['studio-nightly-505', 'studio-nightly-506', 'studio-nightly-507'], 'recent or linked installs stay');
  // Its last pin goes stale: the install goes with it.
  f.age(path.join(f.loops, first));
  succeeded(f.pin(second));
  assert.deepEqual(installs(), ['studio-nightly-505', 'studio-nightly-507']);
});

test('IMPORT_LOOP_STUDIO skips the Studio install', (t) => {
  const f = fixture(t, ['lab/import-loop']);
  succeeded(f.pin(f.commits[0], { IMPORT_LOOP_STUDIO: '/usr/bin/studio' }));
  assert.deepEqual(f.requests(), []);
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
