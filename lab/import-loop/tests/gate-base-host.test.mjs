import assert from 'node:assert/strict';
import { execFileSync, spawnSync } from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import test from 'node:test';
import { cookGateEffects } from '../triage-gate.mjs';

// #3788: the pass evaluated trunk on the controller and the Cook gate measured
// the candidate on the Lab; pixel scores from two hosts flagged every cell.
// On another host than the base's, the gate re-imports trunk beside the
// candidate and accept.mjs measures that base there (--base-site).
const repo = path.resolve(new URL('../../..', import.meta.url).pathname);
const item = { signature: 'a1b2c3d4e5f6', repo: 'static-site-importer', check: 'visual_parity', issue_url: 'https://github.com/Automattic/static-site-importer/issues/3788', cells: [{ route: '/', width: 390 }] };

// Stand-in tools: every re-import and the comparator log their arguments.
function stubTools(root, log, cached) {
  const tools = path.join(root, 'tools', 'lab', 'import-loop');
  fs.mkdirSync(path.join(tools, 'gates'), { recursive: true });
  fs.writeFileSync(path.join(tools, 'gate-env.mjs'), "import { spawnSync } from 'node:child_process';\nprocess.exitCode = spawnSync(process.argv[3], process.argv.slice(4), { stdio: 'inherit' }).status;\n");
  fs.writeFileSync(path.join(tools, 'gates', 'reimport.sh'), `echo "reimport $*" >> ${log}; echo "http://$(basename "$3")"\n`);
  fs.writeFileSync(path.join(tools, 'gates', 'client-candidate.sh'), `echo "client $*" >> ${log}; echo "http://$(basename "$6")"\n`);
  fs.writeFileSync(path.join(tools, 'gates', 'merge-onto.sh'), 'exit 0\n');
  fs.writeFileSync(path.join(tools, 'gates', 'accept.mjs'), `import fs from 'node:fs';\nfs.appendFileSync(${JSON.stringify(log)}, 'accept ' + process.argv.slice(2).join(' ') + (process.env.IMPORT_LOOP_CLIENT_PACKAGE ? ' package=' + process.env.IMPORT_LOOP_CLIENT_PACKAGE : '') + '\\n');\nif (process.argv.includes('--cache-only')) process.exitCode = ${cached ? 1 : 3};\n`);
  fs.writeFileSync(path.join(tools, 'studio.sh'), 'exit 0\n');
  return path.join(root, 'tools');
}

function runGate(host, { advance, change = true, published = true, status = 0, output = null, slot = 'importer', cached = false } = {}) {
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'gate-base-host-'));
  try {
    const log = path.join(root, 'calls.log');
    const candidate = path.join(root, 'candidate');
    const git = (...args) => execFileSync('git', ['-C', candidate, '-c', 'user.name=t', '-c', 'user.email=t@t', ...args], { encoding: 'utf8' });
    fs.mkdirSync(path.join(candidate, 'includes'), { recursive: true });
    git('init', '-q');
    fs.writeFileSync(path.join(candidate, 'includes', 'x.php'), '1');
    git('add', '-A'); git('commit', '-qm', 'trunk');
    const trunk = git('rev-parse', 'HEAD').trim();
    if (advance) {
      fs.writeFileSync(path.join(candidate, 'includes', 'y.php'), 'later trunk\n');
      git('add', '-A'); git('commit', '-qm', 'advance');
      git('update-ref', 'refs/remotes/origin/main', published ? 'HEAD' : trunk);
    }
    // Keep the candidate unstaged, but change its size so the copied Git index
    // detects the edit even if the filesystem gives both writes the same timestamp.
    if (change) fs.writeFileSync(path.join(candidate, 'includes', 'x.php'), 'candidate\n');
    const work = path.join(root, 'work');
    for (const dir of ['gate-tools', 'capture', 'studio-cli', 'engine']) fs.mkdirSync(path.join(work, dir), { recursive: true });
    const findings = path.join(root, 'findings.json');
    fs.writeFileSync(findings, JSON.stringify({ host, findings: [] }));
    const zip = path.join(root, 'ssi.zip');
    fs.writeFileSync(zip, '');
    const { acceptanceGate } = cookGateEffects({ here: path.join(repo, 'lab/import-loop'), args: { work, findings }, bases: { [item.repo]: trunk }, reimport: { capture: path.join(work, 'capture'), ssi_zip: zip, wordpress: '6.8' }, result: { url: 'https://example.com/' }, studioInstall: path.join(work, 'studio-cli'), trunkTransformer: path.join(work, 'engine') });
    acceptanceGate(item, { branch: 'main', candidate: { slot, paths: ['includes'] } });
    const env = { ...process.env, IMPORT_LOOP_TOOLS: stubTools(root, log, cached), IMPORT_LOOP_STUDIO_CLI: path.join(work, 'studio-cli'), IMPORT_LOOP_CAPTURE: path.join(work, 'capture'), IMPORT_LOOP_SSI_ZIP: zip, IMPORT_LOOP_BASE: findings, IMPORT_LOOP_TRANSFORMER: path.join(work, 'engine') };
    const run = spawnSync('bash', [path.join(work, `${item.signature}.accept.sh`)], { cwd: candidate, env, encoding: 'utf8' });
    assert.equal(run.status, status, run.stdout + run.stderr);
    if (output) assert.match(run.stdout, output);
    return fs.existsSync(log) ? fs.readFileSync(log, 'utf8').trim().split('\n') : [];
  } finally { fs.rmSync(root, { recursive: true, force: true }); }
}

test('acceptance gate re-measures trunk beside the candidate only on another host than the base', () => {
  const elsewhere = runGate('the-controller', { output: /^import-loop-gate phase=base_reimport reason=other_host seconds=\d+$/m });
  assert.equal(elsewhere.filter((call) => call.startsWith('reimport')).length, 2, elsewhere.join('\n'));
  assert.ok(elsewhere.some((call) => /^reimport \S+\/engine\/php-transformer \S+ \S+\/base-site$/.test(call)), 'trunk re-imported on the gate host');
  assert.match(elsewhere.at(-1), /^accept .*--base-site \S+\/base-site --base-url http:\/\/base-site /);

  const here = runGate(os.hostname());
  assert.equal(here.filter((call) => call.startsWith('reimport')).length, 1, here.join('\n'));
  assert.doesNotMatch(here.at(-1), /--base-site/);
  assert.match(here.at(-1), /--prepare-base-transformer \S+\/engine\/php-transformer .*--prepare-base-site \S+\/base-site /, 'the same-host gate can prepare trunk lazily for confirmation');
});

test('the client Cook gate delegates release preparation to acceptance on either host', () => {
  for (const host of [os.hostname(), 'the-controller']) {
    const calls = runGate(host, { slot: 'client' });
    assert.equal(calls.length, 3, calls.join('\n'));
    assert.match(calls[0], /^accept .*--cache-only 1$/);
    assert.match(calls[1], /^client \S+\/merged https:\/\/example\.com\/ \S+\/work\/capture \S+\/capture \S+\/engine\/php-transformer \S+\/site$/);
    assert.match(calls[2], /^accept .*--prepare-base-transformer \S+\/engine\/php-transformer --base-capture \S+\/work\/capture .*--prepare-base-site \S+\/base-site .*package=\S+\/capture\/\.client\.tgz$/);
    assert.match(calls[2], /--client-repo \. --client-tests \S+\/merged-own-tests /);
    assert.doesNotMatch(calls[2], /--base-site /);
  }
});

test('the client Cook gate skips re-export when acceptance has a saved refusal', () => {
  const calls = runGate(os.hostname(), { slot: 'client', cached: true, status: 1 });
  assert.equal(calls.length, 1);
  assert.match(calls[0], /^accept .*--cache-only 1$/);
});

test('the client gate resumes with a released package without building it', (t) => {
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'client-package-'));
  t.after(() => fs.rmSync(root, { recursive: true, force: true }));
  const tools = path.join(root, 'tools'), gates = path.join(tools, 'gates');
  const bin = path.join(root, 'bin'), frozen = path.join(root, 'frozen'), output = path.join(root, 'export');
  for (const dir of [gates, bin, frozen]) fs.mkdirSync(dir, { recursive: true });
  for (const file of ['gates/client-candidate.sh', 'capture-dir.mjs', 'client-cache.mjs', 'studio.mjs', 'lock.mjs', 'entry.mjs', 'compare-client.json', 'loop.json']) {
    fs.copyFileSync(path.join(repo, 'lab/import-loop', file), path.join(tools, file));
  }
  const pkg = 'https://example.test/releases/client.tgz', url = 'https://example.com/';
  const receipt = 'capture-receipt.json';
  fs.writeFileSync(path.join(frozen, receipt), '{}');
  fs.writeFileSync(path.join(bin, 'npm'), '#!/bin/sh\nexit 99\n', { mode: 0o755 });
  fs.writeFileSync(path.join(bin, 'curl'), `#!/bin/bash
while [[ "$1" != --output ]]; do shift; done
[ "$4" = '${pkg}' ] && tar -czf "$2" -C '${frozen}' '${receipt}'
`, { mode: 0o755 });
  fs.writeFileSync(path.join(bin, 'npx'), `#!/bin/bash
set -e
[[ "$2" == --package='${root}/studio-home/clients/'*.tgz ]]
[ "$7" = '${url}' ]
[ "$8" = '--output' ]
[ "\${10}" = '--resume' ]
[ "\${11}" = '--producer-package' ]
[ "\${12}" = '${pkg}' ]
work=("$9"/*)
[ -f "\${work[0]}/${receipt}" ]
printf '%s' '{"producer":{"package":"${pkg}"}}' > "\${work[0]}/${receipt}"
`, { mode: 0o755 });
  fs.writeFileSync(path.join(gates, 'reimport.sh'), 'test -f "$2/capture-receipt.json" && echo http://demo.local\n');
  const run = spawnSync('bash', [path.join(gates, 'client-candidate.sh'), pkg, url, frozen, output, 'trunk', 'site'], {
    env: { ...process.env, PATH: `${bin}${path.delimiter}${process.env.PATH}`, IMPORT_LOOP_STUDIO_HOME: path.join(root, 'studio-home') }, encoding: 'utf8',
  });
  assert.equal(run.status, 0, run.stderr);
  assert.equal(run.stdout.trim(), 'http://demo.local');
  assert.equal(JSON.parse(fs.readFileSync(path.join(output, receipt), 'utf8')).producer.package, pkg);
  assert.equal(fs.existsSync(path.join(output, '.client.tgz')), false);
  assert.equal(fs.readFileSync(path.join(frozen, receipt), 'utf8'), '{}');
});

test('acceptance gate measures nothing for a branch that advanced past trunk and carries no fix', () => {
  assert.deepEqual(runGate(os.hostname(), { advance: true, change: false, status: 1 }), []);
  assert.match(runGate(os.hostname(), { advance: true }).at(-1), /^accept /, 'a change on the advanced branch is measured');
  assert.match(runGate(os.hostname(), { advance: true, change: false, published: false }).at(-1), /^accept /, 'a PR head is measured');
});
