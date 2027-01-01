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
const installer = path.join(path.dirname(tools), 'studio-install.sh');

// A repository whose commits each hold the loop, and a PATH where npm and curl
// stand in for the network. The current nightly's month and upload suffix are
// read from <root>/nightly; an archive holds bin/ and cli/ as Studio's does, and <root>/broken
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
    read -r month suffix < "$root/nightly"
    printf %s "https://cdn.test/wp-content/uploads/$month/studio-cli-$p$suffix.tgz" ;;
  *.tgz)
    [ "$broken" = download ] && exit 22
    if [ "$broken" = extract ]; then echo 'not an archive' > "$out"; else cp "$root/studio.tgz" "$out"; fi ;;
  *) exit 3 ;;
esac
`, { mode: 0o755 });
  const env = { ...process.env, PATH: `${bin}:${process.env.PATH}`, HOMEBOY_STEP_OUTPUT: '' };
  for (const key of ['IMPORT_LOOP_STUDIO', 'IMPORT_LOOP_TOOLS_PINNED']) delete env[key];
  const nightly = (month = '2027/01', suffix = '', broken = '') => { fs.writeFileSync(path.join(root, 'nightly'), `${month} ${suffix}\n`); fs.writeFileSync(path.join(root, 'broken'), broken); };
  nightly();
  const requests = () => fs.existsSync(path.join(root, 'requests')) ? fs.readFileSync(path.join(root, 'requests'), 'utf8').trim().split('\n') : [];
  const pin = (commit, extra = {}) => spawnSync('bash', [tools, repo, commit, runs], { encoding: 'utf8', env: { ...env, ...extra } });
  const age = (dir) => { const old = new Date(Date.now() - 5 * 86400e3); fs.utimesSync(dir, old, old); };
  return { root, repo, runs, git, loops, commits, env, nightly, requests, pin, age, linked: (commit) => fs.realpathSync(path.join(loops, commit, '.studio-cli')) };
}
const succeeded = (run) => { assert.equal(run.status, 0, run.stderr); return JSON.parse(run.stdout); };

test('tools.sh pins the loop directory the pinned commit has, and installs each Studio nightly once', (t) => {
  const dirs = ['tools/import-loop', 'lab/import-loop'];
  const f = fixture(t, dirs);
  const studio = path.join(f.loops, 'studio-nightly-2027.01.0');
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
  assert.equal(version, '0.0.0-nightly.2027.01.0');
  assert.match(archive, /^https:\/\/cdn\.test\/wp-content\/uploads\/2027\/01\/studio-cli-[a-z]+-[a-z0-9]+\.tgz$/);

  // A pin keeps its archive when a newer nightly appears, without asking again.
  f.nightly('2027/02');
  const before = f.requests().length;
  succeeded(f.pin(f.commits[0]));
  assert.equal(f.linked(f.commits[0]), studio);
  assert.equal(f.requests().length, before);

  // Existing pins still run from the old directory naming scheme.
  const legacy = path.join(f.loops, 'studio-nightly-506');
  fs.cpSync(studio, legacy, { recursive: true });
  fs.writeFileSync(path.join(legacy, 'node_modules/wp-studio/package.json'), JSON.stringify({ name: 'wp-studio', version: '0.0.0-nightly.506', archive: archive.replace('.tgz', '-506.tgz') }));
  const link = path.join(f.loops, f.commits[0], '.studio-cli');
  fs.unlinkSync(link);
  fs.symlinkSync(legacy, link, 'dir');
  succeeded(f.pin(f.commits[0]));
  assert.equal(f.linked(f.commits[0]), legacy);
  assert.equal(f.requests().length, before);
});

test('studio-install.sh preserves the recorded month and suffix when changing platforms', (t) => {
  const f = fixture(t, []);
  const origin = 'https://cdn.test/wp-content/uploads/2026/12/studio-cli-';
  f.nightly('2026/12', '-684');
  const archive = execFileSync('bash', [installer, '--latest'], { encoding: 'utf8', env: f.env }).trim();
  const other = `${origin}${archive.includes('linux-x64') ? 'darwin-arm64' : 'linux-x64'}-684.tgz`;
  const scratch = path.join(f.root, 'scratch');
  f.nightly(); // Reinstall the recorded archive, not the current redirect.
  execFileSync('bash', [installer, scratch, other], { env: f.env });
  assert.deepEqual(read(path.join(scratch, 'node_modules/wp-studio/package.json')), { name: 'wp-studio', version: '0.0.0-nightly.2026.12.684', archive });
  assert.equal(f.requests().at(-1), archive);

  f.nightly('2027/01', '', 'download');
  const run = spawnSync('bash', [installer, scratch, other], { encoding: 'utf8', env: f.env });
  assert.notEqual(run.status, 0);
  assert.ok(run.stderr.includes(`could not download ${archive}`));
  assert.match(run.stderr, /upload suffixes can differ between platforms/);
  assert.equal(f.requests().length, 3, 'no fallback or redirect lookup');
});

test('studio-install.sh rejects a release URL before downloading', (t) => {
  const f = fixture(t, []);
  for (const url of ['https://cdn.test/releases/studio-cli-linux-x64-506.tgz', 'https://cdn.test/wp-content/uploads/2027/01/studio-cli-linux-x64-2.8.0.tgz']) {
    const run = spawnSync('bash', [installer, path.join(f.root, 'scratch'), url], { encoding: 'utf8', env: f.env });
    assert.notEqual(run.status, 0);
    assert.match(run.stderr, /not a Studio nightly archive URL/);
  }
  assert.deepEqual(f.requests(), []);
});

test('a Studio nightly that cannot be installed fails the pin, and the next pass retries', (t) => {
  const f = fixture(t, ['lab/import-loop']);
  const [commit] = f.commits;
  // An earlier install is no fallback.
  fs.mkdirSync(path.join(f.loops, 'studio-2.7.1-nb'), { recursive: true });
  for (const [broken, message] of [['resolve', /could not resolve the current nightly/], ['download', /could not download/], ['extract', /could not extract/]]) {
    f.nightly('2027/01', '', broken);
    const run = f.pin(commit);
    assert.notEqual(run.status, 0, broken);
    assert.match(run.stderr, message);
    assert.equal(run.stdout, '');
    assert.deepEqual(fs.readdirSync(f.loops).filter((name) => name.startsWith('studio-')), ['studio-2.7.1-nb'], broken);
    assert.ok(!fs.existsSync(path.join(f.loops, commit, '.studio-cli')));
  }
  f.nightly();
  succeeded(f.pin(commit));
  assert.equal(f.linked(commit), path.join(f.loops, 'studio-nightly-2027.01.0'));
});

test('tools.sh removes an old Studio install no pin links to', (t) => {
  const f = fixture(t, ['lab/import-loop', 'lab/import-loop']);
  const [first, second] = f.commits;
  succeeded(f.pin(first));
  for (const name of ['studio-2.7.1-nb', 'studio-nightly-505']) fs.mkdirSync(path.join(f.loops, name));
  for (const name of ['studio-2.7.1-nb', 'studio-nightly-2027.01.0']) f.age(path.join(f.loops, name));
  f.nightly('2027/02');
  succeeded(f.pin(second));
  assert.equal(f.linked(second), path.join(f.loops, 'studio-nightly-2027.02.0'));
  const installs = () => fs.readdirSync(f.loops).filter((name) => name.startsWith('studio-')).sort();
  assert.deepEqual(installs(), ['studio-nightly-2027.01.0', 'studio-nightly-2027.02.0', 'studio-nightly-505'], 'recent or linked installs stay');
  // Its last pin goes stale: the install goes with it.
  f.age(path.join(f.loops, first));
  succeeded(f.pin(second));
  assert.deepEqual(installs(), ['studio-nightly-2027.02.0', 'studio-nightly-505']);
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

// A chain runs its own definition file (run.sh), and Homeboy reads it again for
// each next pass. Each case merges definitions to the ref one pass at a time;
// `pass` expects the index of the commit pinned and of the definition the file
// holds afterwards. Every commit's tools.sh differs from the one the chain
// calls, so each pin is finished by the pinned commit's own.
const step = (id, program = 'node') => ({ id, exec: { program, args: [`${id}.mjs`] } });
const definition = (steps, more = {}) => ({ inputs: { url: { required: true } }, env: { public: ['PATH'] }, steps, ...more });
const base = definition([step('import'), step('bisect'), step('score')]);
const without = definition([step('import'), step('score')]);
const renamed = definition([step('import'), step('rate')]);
const held = (next, reason) => ({ next_pass: next, reason });
const adopted = held(true, /newest tools that match it; the next pass runs the new definition/);
const cases = {
  'an unchanged definition takes the current tools, whatever its formatting': [
    { merge: [base, Object.fromEntries(Object.entries(base).reverse())], pinned: 1, next: 0 },
  ],
  'a step removed together with its script': [
    { merge: [base, base, without, without], pinned: 1, next: 2, report: adopted, has: 'bisect.mjs' },
    { merge: [], pinned: 3, next: 2, lacks: 'bisect.mjs' },
  ],
  'two changes in a row, the second while the first is taken up': [
    { merge: [base, without], pinned: 0, next: 1, report: adopted },
    { merge: [without, renamed], pinned: 2, next: 3, report: adopted },
    { merge: [], pinned: 3, next: 3 },
  ],
  'two changes within one pass': [
    { merge: [base, without, renamed], pinned: 0, next: 2, report: adopted },
    { merge: [], pinned: 2, next: 2 },
  ],
  'another environment is held until it is undone': [
    { merge: [base, { ...without, env: { public: ['PATH', 'NEW'] } }], pinned: 0, next: 0, report: held(false, /another environment.*new launch/) },
    { merge: [without], pinned: 0, next: 2, report: adopted },
  ],
  'a program the chain did not admit': [
    { merge: [base, definition([step('import', 'python3')])], pinned: 0, next: 0, report: held(false, /program python3/) },
  ],
  'a required input the chain was not given': [
    { merge: [base, { ...base, inputs: { ...base.inputs, token: { required: true } } }], pinned: 0, next: 0, report: held(false, /required input token/) },
  ],
  'a pinned commit holds nothing': [
    { ref: 0, merge: [base, without], pinned: 0, next: 0 },
    { ref: 1, merge: [], pinned: 1, next: 0 },
  ],
};

// A repository on `main` whose merges each hold one definition and its scripts.
function chain(t) {
  const f = fixture(t, []);
  const loop = path.join(f.repo, 'lab/import-loop');
  const commits = [];
  f.git('checkout', '-q', '-b', 'main');
  const merge = (content) => {
    fs.rmSync(loop, { recursive: true, force: true });
    fs.mkdirSync(loop, { recursive: true });
    for (const file of ['tools.sh', 'run.sh', 'git-network.sh', 'studio-install.sh']) fs.copyFileSync(path.join(path.dirname(tools), file), path.join(loop, file));
    fs.appendFileSync(path.join(loop, 'tools.sh'), `# commit ${commits.length}\n`);
    for (const { exec } of content.steps) fs.writeFileSync(path.join(loop, exec.args[0]), '');
    fs.writeFileSync(path.join(loop, 'loop.json'), JSON.stringify(content, null, commits.length % 3));
    f.git('add', '-A'); f.git('commit', '-qm', `${commits.length}`);
    commits.push(f.git('rev-parse', 'HEAD'));
  };
  return { ...f, commits, merge };
}
const read = (file) => JSON.parse(fs.readFileSync(file, 'utf8'));
// The arguments the real loop.json gives its tools step.
const toolsArgs = (inputs) => read(path.join(path.dirname(tools), 'loop.json')).steps.find((s) => s.id === 'tools').exec.args.slice(1)
  .map((arg) => arg.replace(/\{\{inputs\.(\w+)\}\}/g, (_, name) => inputs[name]));

for (const [name, passes] of Object.entries(cases)) test(`one version of the definition and its tools: ${name}`, (t) => {
  const f = chain(t);
  const file = path.join(f.runs, 'site-loop.json'), output = path.join(f.root, 'output.json');
  const merged = passes.flatMap((pass) => pass.merge);
  fs.mkdirSync(f.runs, { recursive: true });
  fs.writeFileSync(file, JSON.stringify(merged[0]));
  for (const pass of passes) {
    pass.merge.forEach(f.merge);
    const args = toolsArgs({ tools_repo: f.repo, tools_ref: 'ref' in pass ? f.commits[pass.ref] : 'origin/main', runs_dir: f.runs, definition: file });
    const run = () => spawnSync('bash', [tools, ...args], { encoding: 'utf8', env: { ...f.env, HOMEBOY_STEP_OUTPUT: output } });
    // A pin that fails is retried, so it leaves the pass's own definition.
    if (!fs.existsSync(path.join(f.loops, f.commits[pass.pinned]))) {
      const before = fs.readFileSync(file, 'utf8');
      f.nightly('2027/01', '', 'resolve');
      assert.notEqual(run().status, 0);
      assert.equal(fs.readFileSync(file, 'utf8'), before);
      f.nightly();
    }
    const done = run();
    assert.equal(done.status, 0, done.stderr);
    const out = read(output);
    assert.equal(f.commits.indexOf(out.commit), pass.pinned);
    assert.equal(out.dir, path.join(f.loops, out.commit, 'lab/import-loop'));
    assert.deepEqual(read(file), merged[pass.next]);
    assert.ok(fs.lstatSync(file).isFile());
    if (pass.has) assert.ok(fs.existsSync(path.join(out.dir, pass.has)));
    if (pass.lacks) assert.ok(!fs.existsSync(path.join(out.dir, pass.lacks)));
    if (!pass.report) { assert.equal(out.definition, undefined); continue; }
    assert.equal(out.definition.commit, f.commits.at(-1));
    assert.equal(out.definition.next_pass, pass.report.next_pass);
    assert.match(out.definition.reason, pass.report.reason);
  }
  assert.deepEqual(fs.readdirSync(f.runs).sort(), ['loops', 'site-loop.json'], 'no partial definition is left');
});

test('run.sh starts each chain on its own definition file, and a relaunch replaces it', (t) => {
  const f = chain(t);
  f.merge(base);
  fs.mkdirSync(path.join(f.runs, 'clones/blocks-engine/.git'), { recursive: true });
  const calls = path.join(f.root, 'homeboy-args');
  fs.writeFileSync(path.join(f.root, 'bin', 'homeboy'), `#!/bin/bash\nprintf '%s\\n' "$@" > ${calls}\n`, { mode: 0o755 });
  const launch = (slug, ...more) => {
    execFileSync('bash', [path.join(f.repo, 'lab/import-loop/run.sh'), 'https://example.com/', slug, ...more], { env: { ...f.env, LOOP_RUNS_DIR: f.runs, LOOP_COOK_MODEL: 'm', LOOP_TOOLS_REF: 'origin/main', IMPORT_LOOP_STUDIO: '/usr/bin/studio' }, stdio: 'pipe' });
    const args = fs.readFileSync(calls, 'utf8').trim().split('\n');
    assert.deepEqual(args.slice(0, 2), ['workflow', 'run']);
    assert.ok(args.includes(`definition=${args[2]}`));
    assert.ok(args.includes(`loop_dir=${path.join(f.loops, f.commits.at(-1), 'lab/import-loop')}`));
    assert.ok(fs.lstatSync(args[2]).isFile());
    return { file: args[2], args };
  };
  const one = launch('one'), two = launch('two');
  assert.deepEqual([one.file, two.file], ['one', 'two'].map((slug) => path.join(f.runs, `${slug}-loop.json`)));
  f.merge(without);
  const again = launch('one', '--resume-from', 'wf-1');
  assert.equal(again.file, one.file);
  assert.deepEqual(again.args.slice(-2), ['--resume-from', 'wf-1']);
  assert.deepEqual([read(one.file), read(two.file)], [without, base]);
});
