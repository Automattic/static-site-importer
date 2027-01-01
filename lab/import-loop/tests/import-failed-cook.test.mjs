// A deterministic import failure is Cooked in its owning lane (issue #3751):
// the import_failed step freezes the failing inputs, files or tracks the
// issue, and emits one Cook item whose repro gate re-imports the frozen inputs
// with the candidate laid over them. A later pass with the same signature
// tracks the open issue and reuses its frozen inputs instead of filing again.
import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { execFileSync, spawnSync } from 'node:child_process';
import { importInputs, recordAttempt } from '../import-failure.mjs';
import { importFailedGate, planImportFailedCook } from '../import-failed-cook.mjs';

const loop = path.resolve(import.meta.dirname, '..');
const repos = JSON.parse(fs.readFileSync(path.join(loop, 'repos.json'), 'utf8'));
const tmp = (name) => fs.realpathSync(fs.mkdtempSync(path.join(os.tmpdir(), `${name}-`)));
const git = (cwd, ...argv) => execFileSync('git', ['-c', 'user.name=T', '-c', 'user.email=t@example.com', ...argv], { cwd, encoding: 'utf8' }).trim();
const oom = (bytes) => `PHP Fatal error:  Allowed memory size of 536870912 bytes exhausted (tried to allocate ${bytes} bytes) in /tmp/tmp.${bytes}/zip/static-site-importer/vendor/automattic/blocks-engine-php-transformer/src/Compose/Composer.php on line ${bytes % 400}\n`;
const ISSUE = 'https://github.com/Automattic/blocks-engine/issues/9001';

// gh as the loop calls it: one trusted account, issue search over what this
// fake filed, and a call log to count filings.
const FAKE_GH = `#!/usr/bin/env node
const fs = require('fs'); const path = require('path');
const dir = process.env.FAKE_GH_DIR; const argv = process.argv.slice(2);
fs.appendFileSync(path.join(dir, 'calls.log'), JSON.stringify(argv) + '\\n');
const read = (name, fallback) => { try { return fs.readFileSync(path.join(dir, name), 'utf8'); } catch { return fallback; } };
const [a, b] = argv;
if (a === 'api' && b === '--hostname') process.stdout.write('loop-bot\\n');
else if (a === 'api' && /commits\\//.test(b)) process.stdout.write((/static-site-importer/.test(b) ? 'c' : 'd').repeat(40) + '\\n');
else if (a === 'search') process.stdout.write(read('hits.json', '[]'));
else if (a === 'issue' && b === 'create') {
  const body = fs.readFileSync(argv[argv.indexOf('--body-file') + 1], 'utf8');
  fs.writeFileSync(path.join(dir, 'hits.json'), JSON.stringify([{ url: '${ISSUE}', number: 9001, state: 'open', repository: { name: 'blocks-engine' }, body, author: { login: 'loop-bot' } }]));
  process.stdout.write('${ISSUE}\\n');
}
else if ((a === 'issue' || a === 'pr') && b === 'view') process.stdout.write(read('comments.json', '{"comments":[]}'));
else if (a === 'pr' && b === 'list') process.stdout.write(read('prs.json', '[]'));
else process.stdout.write('[]');
`;

function fixture() {
  const root = tmp('import-failed-cook');
  const runs = path.join(root, 'runs');
  // Blocks Engine: the failing transformer commit.
  const upstream = path.join(root, 'blocks-engine-upstream');
  fs.mkdirSync(path.join(upstream, 'php-transformer', 'src'), { recursive: true });
  for (const file of ['php-transformer.php', 'VERSION', 'src/Composer.php']) fs.writeFileSync(path.join(upstream, 'php-transformer', file), `${file}\n`);
  git(root, 'init', '-q', '-b', 'trunk', upstream);
  git(upstream, 'add', '-A');
  git(upstream, 'commit', '-qm', 'trunk');
  const engine = git(upstream, 'rev-parse', 'HEAD');
  const clone = path.join(runs, 'clones', 'blocks-engine');
  fs.mkdirSync(path.dirname(clone), { recursive: true });
  git(root, 'clone', '-q', upstream, clone);
  // The importer release zip the import ran.
  const release = path.join(root, 'release', 'static-site-importer');
  fs.mkdirSync(release, { recursive: true });
  fs.writeFileSync(path.join(release, 'static-site-importer.php'), '<?php\n/**\n * Plugin Name: Static Site Importer\n * Version: 1.48.22\n */\n');
  const bin = path.join(root, 'bin');
  fs.mkdirSync(bin);
  fs.writeFileSync(path.join(bin, 'gh'), FAKE_GH, { mode: 0o755 });
  const ghDir = path.join(root, 'gh');
  fs.mkdirSync(ghDir);
  // The Studio CLI install the pass pinned (studio.mjs).
  const studio = path.join(root, 'studio-cli');
  fs.mkdirSync(path.join(studio, 'node_modules', 'wp-studio', 'dist', 'cli'), { recursive: true });
  fs.writeFileSync(path.join(studio, 'node_modules', 'wp-studio', 'package.json'), '{"version":"0.0.0-nightly.506","archive":"https://cdn.test/wp-content/uploads/2026/12/studio-cli-linux-x64-506.tgz"}');
  fs.writeFileSync(path.join(studio, 'node_modules', 'wp-studio', 'dist', 'cli', 'main.mjs'), '');
  const env = { ...process.env, PATH: `${bin}:${process.env.PATH}`, FAKE_GH_DIR: ghDir, IMPORT_LOOP_STUDIO: path.join(studio, 'node_modules', 'wp-studio', 'dist', 'cli', 'main.mjs') };
  delete env.HOMEBOY_WORKFLOW_INSTANCE;

  // One pass whose import failed deterministically: its capture, release zip
  // and extracted transformer, and failure.json as the import step writes it.
  const failedPass = (slug, pass, client) => {
    const dir = path.join(runs, `${slug}-p${pass}`);
    const capture = path.join(runs, `${slug}-capture`);
    fs.mkdirSync(path.join(capture, 'website'), { recursive: true });
    fs.writeFileSync(path.join(capture, 'capture-receipt.json'), JSON.stringify({ title: 'Site', producer: { name: 'data-liberation-agent', version: client, package: `https://example.test/dla-${client}.tgz` } }));
    fs.writeFileSync(path.join(capture, 'website', 'index.html'), '<h1>Home</h1>');
    fs.mkdirSync(dir, { recursive: true });
    const zip = path.join(dir, 'static-site-importer.zip');
    execFileSync('zip', ['-qr', zip, 'static-site-importer'], { cwd: path.dirname(release) });
    execFileSync('bash', ['-c', 'git -C "$1" archive "$2" php-transformer | tar -x -C "$3"', '_', clone, engine, dir]);
    const inputs = importInputs({ capture, importer: 'v1.48.22', ssiZip: zip, transformer: engine });
    const work = `${dir}-import-failure`;
    recordAttempt(work, { log: oom(1024), inputs, url: 'https://example.test/' });
    const { failure_path } = recordAttempt(work, { log: oom(2048), inputs, url: 'https://example.test/' });
    return failure_path;
  };
  const route = (failure, extra = []) => {
    const out = path.join(root, 'out.json');
    fs.rmSync(out, { force: true });
    const run = spawnSync('node', [path.join(loop, 'import-failure.mjs'), 'route', '--failure', failure, '--runs', runs, '--blocks-engine', clone, ...extra], { encoding: 'utf8', env: { ...env, HOMEBOY_STEP_OUTPUT: out } });
    assert.equal(run.status, 0, run.stderr);
    return { ...JSON.parse(fs.readFileSync(out, 'utf8')), stderr: run.stderr };
  };
  const calls = () => fs.readFileSync(path.join(ghDir, 'calls.log'), 'utf8').trim().split('\n').map((line) => JSON.parse(line));
  return { root, runs, upstream, engine, ghDir, studio, failedPass, route, calls };
}

test('a deterministic import failure becomes one Cook item gated on its frozen inputs; a later pass reuses the open issue and those inputs', () => {
  const f = fixture();
  try {
    const first = f.route(f.failedPass('site-s3', 2, '0.49.4'));
    assert.equal(first.action, 'file');
    assert.equal(first.owner_repo, 'blocks-engine');
    assert.equal(first.issue_url, ISSUE);
    assert.equal(first.decision, "cook", first.stderr);
    assert.equal(first.tracked, true);
    assert.equal(first.cook_count, 1);
    const [item] = first.cook_items;
    assert.equal(item.repo, 'blocks-engine');
    assert.equal(item.issue_url, ISSUE);
    assert.equal(item.task_url, ISSUE);
    assert.deepEqual(item.verify, []);
    assert.equal(item.repro.length, 1);
    assert.match(item.repro[0], /bash "\$IMPORT_LOOP_GATE"/);

    // The failing inputs are frozen under the runs directory, keyed by signature.
    const frozen = path.join(f.runs, 'site-import-failed', first.signature);
    assert.equal(first.frozen, frozen);
    assert.equal(item.frozen, frozen);
    const record = JSON.parse(fs.readFileSync(path.join(frozen, 'inputs.json'), 'utf8'));
    assert.equal(record.issue_url, ISSUE);
    assert.equal(record.inputs.transformer.id, f.engine);
    assert.equal(record.inputs.importer.id, 'v1.48.22');
    assert.ok(fs.existsSync(path.join(frozen, 'capture', 'capture-receipt.json')));
    assert.ok(fs.existsSync(path.join(frozen, 'static-site-importer.zip')));
    assert.ok(fs.existsSync(path.join(frozen, 'engine', 'php-transformer', 'php-transformer.php')));

    // The repro gate names the frozen inputs, and re-imports them with gates/reimport.sh.
    const inputs = Object.fromEntries(item.gate_inputs.map((input) => JSON.parse(input)).map((input) => [input.id, input]));
    assert.equal(inputs.capture.source, path.join(frozen, 'capture'));
    assert.equal(inputs['ssi-zip'].source, path.join(frozen, 'static-site-importer.zip'));
    assert.equal(inputs.transformer.source, path.join(frozen, 'engine'));
    assert.equal(inputs['studio-cli'].source, f.studio);
    const gate = fs.readFileSync(inputs['import-failed-gate'].source, 'utf8');
    assert.match(gate, /gates\/reimport\.sh" "\$scratch\/merged\/php-transformer" "\$IMPORT_LOOP_CAPTURE"/);
    assert.match(gate, new RegExp(`merge-onto\\.sh" \\. '${f.engine}'`));
    assert.match(fs.readFileSync(item.prompt.slice(1), 'utf8'), new RegExp(`Fix ${ISSUE}\\.[\\s\\S]*frozen failing inputs import and the site serves`));
    // The agent installs the Studio build the pass pinned, with the gate's own tools.
    assert.ok(fs.readFileSync(item.prompt.slice(1), 'utf8').includes('`bash "$IMPORT_LOOP_TOOLS/lab/import-loop/studio-install.sh" "$TMPDIR/studio-cli" https://cdn.test/wp-content/uploads/2026/12/studio-cli-linux-x64-506.tgz`'));
    assert.ok(fs.existsSync(path.join(inputs['import-loop-tools'].source, 'lab', 'import-loop', 'studio-install.sh')));

    // Confirm judges the tracked failure from its triage-shaped record.
    const triage = JSON.parse(fs.readFileSync(first.triage_path, 'utf8'));
    assert.equal(triage.tracked.length, 1);
    assert.equal(triage.tracked[0].check, 'import_failed');
    assert.equal(triage.reimport.capture, path.join(frozen, 'capture'));
    assert.equal(triage.transformer, path.join(frozen, 'engine', 'php-transformer'));
    assert.equal(triage.bases['blocks-engine'], f.engine);
    assert.equal(triage.bases['static-site-importer'], 'c'.repeat(40), 'the importer release commit is what an importer candidate merges onto');

    // A later chain on the same site fails with the same error on a newer capture.
    const second = f.route(f.failedPass('site-s4', 1, '0.50.0'));
    assert.equal(second.signature, first.signature);
    assert.equal(second.action, 'track');
    assert.equal(second.issue_url, ISSUE);
    assert.equal(second.cook_count, 1);
    assert.equal(f.calls().filter(([a, b]) => a === 'issue' && b === 'create').length, 1, 'the open issue is reused, not filed twice');
    assert.equal(second.frozen, frozen);
    const reused = JSON.parse(fs.readFileSync(path.join(frozen, 'inputs.json'), 'utf8'));
    assert.equal(reused.frozen_at, record.frozen_at);
    assert.equal(reused.from_pass, path.join(f.runs, 'site-s3-p2'));
    assert.equal(reused.inputs.capture.client, 'https://example.test/dla-0.49.4.tgz', 'the frozen capture stays the one that failed first');
    assert.deepEqual(second.cook_items[0].gate_inputs.map((input) => JSON.parse(input)).filter(({ id }) => ['capture', 'ssi-zip', 'transformer'].includes(id)).map(({ source }) => source),
      [path.join(frozen, 'capture'), path.join(frozen, 'static-site-importer.zip'), path.join(frozen, 'engine')]);

    // With a Cook's fix open on the issue, the next pass Cooks nothing new: confirm judges that fix.
    fs.writeFileSync(path.join(f.ghDir, 'prs.json'), JSON.stringify([{ number: 77, url: 'https://github.com/Automattic/blocks-engine/pull/77', headRefName: 'fix/issue-9001-oom', headRefOid: 'e'.repeat(40), isDraft: true, mergeable: 'MERGEABLE', statusCheckRollup: [], closingIssuesReferences: [{ number: 9001 }], author: { login: 'loop-bot' }, isCrossRepository: false, headRepositoryOwner: { login: 'Automattic' } }]));
    const third = f.route(path.join(f.runs, 'site-s4-p1-import-failure', 'failure.json'), ['--dry-run']);
    assert.equal(third.decision, 'confirm_existing');
    assert.equal(third.cook_count, 0);
    assert.equal(third.tracked, true);
    assert.equal(JSON.parse(fs.readFileSync(third.triage_path, 'utf8')).tracked[0].open_pr, 'https://github.com/Automattic/blocks-engine/pull/77');
  } finally { fs.rmSync(f.root, { recursive: true, force: true }); }
});

test('the repro gate fails on the base and passes once the candidate fixes the frozen import', () => {
  const f = fixture();
  try {
    const { cook_items: [item] } = f.route(f.failedPass('site-s3', 2, '0.49.4'));
    const inputs = Object.fromEntries(item.gate_inputs.map((input) => JSON.parse(input)).map((input) => [input.id, input]));
    // Loop tools whose re-import fails until the transformer carries the fix.
    const tools = path.join(f.root, 'gate-tools');
    fs.mkdirSync(path.join(tools, 'lab', 'import-loop', 'gates'), { recursive: true });
    for (const file of [...fs.globSync('*.mjs', { cwd: loop }), 'gates/merge-onto.sh', 'git-network.sh']) {
      fs.copyFileSync(path.join(loop, file), path.join(tools, 'lab', 'import-loop', file));
    }
    fs.writeFileSync(path.join(tools, 'lab', 'import-loop', 'studio.sh'), 'exit 0\n');
    fs.writeFileSync(path.join(tools, 'lab', 'import-loop', 'gates', 'reimport.sh'), [
      '[ -f "$2/capture-receipt.json" ] && [ -f "$SSI_ZIP" ] && [ -f "$1/php-transformer.php" ] || { echo "missing frozen input" >&2; exit 2; }',
      '[ -f "$1/FIXED" ] || { echo "PHP Fatal error: Allowed memory size exhausted" >&2; exit 1; }',
      'echo http://localhost:8881',
    ].join('\n'));
    const worktree = path.join(f.root, 'worktree');
    git(f.root, 'clone', '-q', f.upstream, worktree);
    const env = { ...process.env, IMPORT_LOOP_GATE: inputs['import-failed-gate'].source, IMPORT_LOOP_TOOLS: tools, IMPORT_LOOP_STUDIO_CLI: f.studio,
      IMPORT_LOOP_CAPTURE: inputs.capture.source, IMPORT_LOOP_SSI_ZIP: inputs['ssi-zip'].source, IMPORT_LOOP_TRANSFORMER: inputs.transformer.source };
    const gate = () => spawnSync('bash', [env.IMPORT_LOOP_GATE], { cwd: worktree, env, encoding: 'utf8' });
    const base = gate();
    assert.equal(base.status, 1, base.stdout + base.stderr);
    assert.match(base.stdout, /Allowed memory size exhausted[\s\S]*the frozen inputs still fail to import/);
    fs.writeFileSync(path.join(worktree, 'php-transformer', 'FIXED'), '');
    const fixed = gate();
    assert.equal(fixed.status, 0, fixed.stdout + fixed.stderr);
    assert.match(fixed.stdout, /the frozen inputs import and serve at http:\/\/localhost:8881/);
  } finally { fs.rmSync(f.root, { recursive: true, force: true }); }
});

test('an importer candidate is laid over the frozen release as SSI_SOURCE, on the frozen transformer', () => {
  const work = tmp('import-failed-gate');
  try {
    const frozen = { capture: '/frozen/capture', ssi_zip: '/frozen/static-site-importer.zip', transformer: '/frozen/engine' };
    const item = { signature: 'abc', repo: 'static-site-importer', issue_url: 'https://github.com/Automattic/static-site-importer/issues/1', url: 'https://example.test/' };
    const { inputs } = importFailedGate({ work, item, repo: repos['static-site-importer'], base: 'c'.repeat(40), frozen, gateTools: '/tools', studioInstall: '/studio' });
    const gate = fs.readFileSync(inputs.find(({ id }) => id === 'import-failed-gate').source, 'utf8');
    assert.match(gate, new RegExp(`merge-onto\\.sh" \\. '${'c'.repeat(40)}' "\\$candidate" "\\$scratch/merged" 'static-site-importer\\.php' 'includes' 'composer\\.json' 'composer\\.lock'`));
    assert.match(gate, /SSI_SOURCE="\$scratch\/merged" SSI_ZIP="\$IMPORT_LOOP_SSI_ZIP" .*gates\/reimport\.sh" "\$IMPORT_LOOP_TRANSFORMER\/php-transformer" "\$IMPORT_LOOP_CAPTURE"/);
    assert.deepEqual(inputs.filter(({ id }) => ['capture', 'ssi-zip', 'transformer'].includes(id)).map(({ source }) => source), [frozen.capture, frozen.ssi_zip, frozen.transformer]);
  } finally { fs.rmSync(work, { recursive: true, force: true }); }
});

test('import failure Cooks spend the Cook cap and design rounds as findings do', () => {
  const issue = { url: ISSUE, state: 'open', repository: { name: 'blocks-engine' } };
  const bases = { 'blocks-engine': 'a'.repeat(40), 'static-site-importer': 'b'.repeat(40) };
  const plan = (history, extra = {}) => planImportFailedCook({ signature: 'abc', owner: 'blocks-engine', subject: 'Fatal error', issue, repos, history, bases, ...extra });
  assert.equal(plan({ failed: 0, designs: 0 }).type, 'cook');
  const round = plan({ failed: 2, designs: 0 });
  assert.deepEqual([round.type, round.round], ['design', 1]);
  assert.equal(plan({ failed: 2, designs: 2 }).type, 'except');
  assert.equal(plan({ failed: 0, designs: 1, accepted: true }).type, 'except');
  const pr = { url: 'https://github.com/Automattic/blocks-engine/pull/77', headRefOid: 'e'.repeat(40) };
  assert.equal(plan({ failed: 0, designs: 0 }, { pr }).type, 'confirm_existing');
  const rework = plan({ failed: 0, designs: 0 }, { pr, refuted: { pr: pr.url, head: pr.headRefOid } });
  assert.deepEqual([rework.type, rework.gate, rework.task], ['cook', 'repro', pr.url]);
  // A repository the frozen re-import cannot run, or one with no measured commit, waits.
  assert.equal(planImportFailedCook({ signature: 'abc', owner: 'data-liberation-agent', subject: 'x', issue: { ...issue, repository: { name: 'data-liberation-agent' } }, repos, history: { failed: 0, designs: 0 }, bases }).type, 'wait');
  assert.equal(plan({ failed: 0, designs: 0 }, { bases: {} }).type, 'wait');
});

test('the workflow Cooks and confirms a routed import failure', () => {
  const steps = Object.fromEntries(JSON.parse(fs.readFileSync(path.join(loop, 'loop.json'), 'utf8')).steps.map((step) => [step.id, step]));
  assert.deepEqual(steps.cook_import_failed.needs, ['import_failed']);
  assert.equal(steps.cook_import_failed.foreach, '{{steps.import_failed.output/cook_items}}');
  assert.deepEqual(steps.cook_import_failed.when, { step: 'import_failed', output: '/cook_count', gt: 0 });
  assert.equal(steps.cook_import_failed.cook.repro, '{{item.repro}}');
  assert.equal(steps.cook_import_failed.cook['gate-input'], '{{item.gate_inputs}}');
  assert.deepEqual(steps.confirm_import_failed.needs, ['cook_import_failed']);
  assert.equal(steps.confirm_import_failed.exec.args[0], 'confirm.mjs');
  assert.ok(steps.confirm_import_failed.exec.args.includes('{{steps.import_failed.output/triage_path}}'));
  assert.ok(steps.score.needs.includes('confirm_import_failed'));
});
