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
function stubTools(root, log) {
  const tools = path.join(root, 'tools', 'lab', 'import-loop');
  fs.mkdirSync(path.join(tools, 'gates'), { recursive: true });
  fs.writeFileSync(path.join(tools, 'gate-env.mjs'), "import { spawnSync } from 'node:child_process';\nprocess.exitCode = spawnSync(process.argv[3], process.argv.slice(4), { stdio: 'inherit' }).status;\n");
  fs.writeFileSync(path.join(tools, 'gates', 'reimport.sh'), `echo "reimport $*" >> ${log}; echo "http://$(basename "$3")"\n`);
  fs.writeFileSync(path.join(tools, 'gates', 'merge-onto.sh'), 'exit 0\n');
  fs.writeFileSync(path.join(tools, 'gates', 'accept.mjs'), `import fs from 'node:fs';\nfs.appendFileSync(${JSON.stringify(log)}, 'accept ' + process.argv.slice(2).join(' ') + '\\n');\n`);
  fs.writeFileSync(path.join(tools, 'studio.sh'), 'exit 0\n');
  return path.join(root, 'tools');
}

function runGate(host, { advance, change = true, published = true, status = 0, output = null } = {}) {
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
    acceptanceGate(item, { branch: 'main', candidate: { slot: 'importer', paths: ['includes'] } });
    const env = { ...process.env, IMPORT_LOOP_TOOLS: stubTools(root, log), IMPORT_LOOP_STUDIO_CLI: path.join(work, 'studio-cli'), IMPORT_LOOP_CAPTURE: path.join(work, 'capture'), IMPORT_LOOP_SSI_ZIP: zip, IMPORT_LOOP_BASE: findings, IMPORT_LOOP_TRANSFORMER: path.join(work, 'engine') };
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
  assert.match(here.at(-1), /--prepare-base-transformer \S+\/engine\/php-transformer --prepare-base-site \S+\/base-site /, 'the same-host gate can prepare trunk lazily for confirmation');
});

test('acceptance gate measures nothing for a branch that advanced past trunk and carries no fix', () => {
  assert.deepEqual(runGate(os.hostname(), { advance: true, change: false, status: 1 }), []);
  assert.match(runGate(os.hostname(), { advance: true }).at(-1), /^accept /, 'a change on the advanced branch is measured');
  assert.match(runGate(os.hostname(), { advance: true, change: false, published: false }).at(-1), /^accept /, 'a PR head is measured');
});
