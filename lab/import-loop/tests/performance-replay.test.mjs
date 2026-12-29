import assert from 'node:assert/strict';
import test from 'node:test';
import { createHash } from 'node:crypto';
import { execFileSync, spawnSync } from 'node:child_process';
import { cookGateEffects, exportEngine } from '../triage-gate.mjs';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { replayTarget, replayVerdict, stageReplayRun, preparedBenchmark } from '../performance-replay.mjs';

const digest = '1'.repeat(64);
const page = (ms, overrides = {}) => ({ pages: 1, compile_ms: ms, serialized_sha256: digest, documents_sha256: digest, ...overrides });
const target = replayTarget('page_compile', { page: 'website/slow/index.html', measure: { limit: 60_000 } });

test('a page replay is red on the unchanged base and green at the declared ratio or budget', () => {
  assert.equal(target.page, 'website/slow/index.html');
  assert.equal(replayVerdict(target, page(100_000), page(100_000)).pass, false);
  assert.equal(replayVerdict(target, page(100_000), page(80_000)).pass, true);
  assert.equal(replayVerdict(target, page(65_000), page(59_000)).pass, true);
  assert.equal(replayVerdict(target, page(100_000), page(80_001)).pass, false);
  assert.equal(replayVerdict(target, page(50_000), page(49_000)).pass, false);
  assert.equal(replayVerdict(target, page(100_000), page(79_000), true).pass, false);
});

test('a fast replay cannot pass with missing evidence, multiple pages, or different output', () => {
  for (const candidate of [page(1, { pages: 2 }), page(1, { documents_sha256: '2'.repeat(64) }), page(1, { serialized_sha256: undefined }), page(1, { compile_ms: null })]) {
    assert.equal(replayVerdict(target, page(100_000), candidate).pass, false);
  }
});

test('output changes must match both digests declared in the finding', () => {
  const base = page(100_000), candidate = page(70_000, { documents_sha256: '2'.repeat(64) });
  const outputChange = { reason: 'Expected document change', base, candidate };
  assert.equal(replayVerdict({ ...target, outputChange }, base, candidate).pass, true);
  assert.equal(replayVerdict({ ...target, outputChange }, base, { ...candidate, serialized_sha256: '3'.repeat(64) }).pass, false);
});

test('page evidence stages one plan, not the rest of the site', (t) => {
  const tmp = fs.mkdtempSync(path.join(os.tmpdir(), 'page-replay-'));
  t.after(() => fs.rmSync(tmp, { force: true, recursive: true }));
  const source = path.join(tmp, 'source'), dest = path.join(tmp, 'dest');
  const pageFile = `${createHash('sha256').update(target.page).digest('hex')}.json`;
  fs.mkdirSync(path.join(source, 'page-plans'), { recursive: true });
  for (const name of ['run.json', 'shared-plan.json', `page-plans/${pageFile}`, 'page-plans/unrelated.json', 'wp-config.php']) {
    fs.writeFileSync(path.join(source, name), '{}');
  }
  stageReplayRun(source, dest, target);
  assert.deepEqual(fs.readdirSync(path.join(dest, 'page-plans')), [pageFile]);
  assert.equal(fs.existsSync(path.join(dest, 'wp-config.php')), false);
  assert.throws(() => stageReplayRun(source, dest, { ...target, page: 'missing.html' }), /Missing retained replay input/);
});

test('the generated Cook gate carries the retained plan and measures the merged worktree', (t) => {
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'cook-replay-'));
  t.after(() => fs.rmSync(root, { recursive: true, force: true }));
  const candidate = path.join(root, 'candidate'), work = path.join(root, 'work'), site = path.join(root, 'site');
  const run = path.join(site, 'wp-content/static-site-importer/direct-artifact-imports/.ssi-artifact-run-direct-test');
  const engine = path.join(root, 'engine'), tools = path.join(work, 'gate-tools');
  const pageName = `page-plans/${createHash('sha256').update(target.page).digest('hex')}.json`;
  const write = (dir, name, contents) => {
    const file = path.join(dir, name);
    fs.mkdirSync(path.dirname(file), { recursive: true });
    fs.writeFileSync(file, contents);
    return file;
  };
  write(run, 'final-response.json', JSON.stringify({ kind: 'final', payload: { response: { artifact_run: { state: 'completed', progress: { page_count: 1 }, phase_timings: { compile_pages_seconds: 90 } } } } }));
  for (const name of ['run.json', 'shared-plan.json', pageName]) write(run, name, '{}');
  const zip = write(root, 'ssi.zip', '');
  const gateDir = path.join(tools, 'lab/import-loop');
  for (const file of ['entry.mjs', 'gate-env.mjs', 'git-network.sh', 'gates/merge-onto.sh']) {
    write(gateDir, file, fs.readFileSync(new URL(`../${file}`, import.meta.url)));
  }
  write(gateDir, 'gates/performance-replay.sh', `set -eu\ntest -f "$2/${pageName}"\nprintf '%s:%s' "$IMPORT_LOOP_UNCHANGED" "$(<"$4/fixture")"\n`);
  const git = (...argv) => execFileSync('git', ['-C', candidate, '-c', 'user.name=Test', '-c', 'user.email=test@example.com', ...argv], { encoding: 'utf8' }).trim();
  write(candidate, 'php-transformer/fixture', 'base');
  // The engine's release archives leave its tools out; the gate needs the benchmark.
  write(candidate, 'php-transformer/tools/benchmarks/compile-page-steps.php', '');
  write(candidate, 'php-transformer/tools/other.php', '');
  write(candidate, '.gitattributes', '/php-transformer/tools export-ignore\n');
  git('init', '-q', '-b', 'trunk'); git('remote', 'add', 'origin', candidate); git('add', '.'); git('commit', '-qm', 'base');
  exportEngine(candidate, git('rev-parse', 'HEAD'), engine, ['php-transformer']);
  assert.equal(fs.readFileSync(path.join(engine, 'php-transformer/fixture'), 'utf8'), 'base');
  assert.equal(fs.existsSync(path.join(engine, 'php-transformer/tools/other.php')), false);
  const { performanceGate } = cookGateEffects({ args: { work }, bases: { 'blocks-engine': git('rev-parse', 'HEAD') }, reimport: { ssi_zip: zip }, result: { site }, trunkTransformer: engine });
  const gate = performanceGate({ signature: 'slow', repo: 'blocks-engine' }, { branch: 'trunk', candidate: { slot: 'transformer', paths: ['php-transformer'] } }, target);
  const inputs = gate.gate_inputs.map(JSON.parse);
  assert.deepEqual(inputs.map(({ id }) => id), ['performance-gate', 'import-loop-tools', 'retained-replay', 'ssi-zip', 'transformer']);
  const env = { ...process.env, ...Object.fromEntries(inputs.map(({ env, source }) => [env, source])) };
  const runGate = () => {
    const result = spawnSync('bash', ['-c', gate.acceptance], { cwd: candidate, env, encoding: 'utf8', timeout: 10_000 });
    assert.equal(result.status, 0, result.stderr);
    return result.stdout;
  };
  assert.equal(runGate(), '1:base');
  write(candidate, 'php-transformer/fixture', 'candidate');
  assert.equal(runGate(), '0:candidate');
  assert.equal(git('status', '--short'), 'M php-transformer/fixture');
});

test('benchmark adapter preserves the driver and refuses an unknown input contract', () => {
  const source = `<?php
$transformerRoot = '';
$shared = $compiler->prepareShared($artifact);
$profiler = null;
$receipts = $compiler->compilePreparedPages($shared, array_values($pages));
    'pages' => count($receipts),
`;
  const adapted = preparedBenchmark(source);
  assert.doesNotMatch(adapted, /prepareShared/);
  assert.match(adapted, /compilePreparedPages\(\$shared, array_values\(\$pages\), \$reader\)/);
  assert.throws(() => preparedBenchmark('<?php'), /Unsupported/);
});

test('compose-dominant wall time holds the remaining phases fixed', () => {
  const evidence = { phase_ms: { compose: 400, compile_pages: 150 }, measure: { value: 550, limit: 500 } };
  const wall = replayTarget('import_wall', evidence);
  assert.equal(wall.limit, 350);
  assert.equal(replayVerdict(wall, { sha256: digest, compose_ms: 400 }, { sha256: digest, compose_ms: 349 }).pass, true);
  assert.equal(replayTarget('import_wall', { ...evidence, phase_ms: { compose: 150, compile_pages: 400 } }), null);
});

test('compose memory compares measured bytes and ignores speed', () => {
  const evidence = { phase: 'compose', measure: { limit: 1_000 } };
  const memory = replayTarget('peak_memory', evidence);
  const base = { sha256: digest, peak_memory_bytes: 1_100, compose_ms: 200 };
  assert.equal(replayVerdict(memory, base, { ...base, compose_ms: 100 }).pass, false);
  assert.equal(replayVerdict(memory, base, { ...base, peak_memory_bytes: 900, compose_ms: 300 }).pass, true);
  assert.equal(replayTarget('peak_memory', { ...evidence, phase: 'compile_pages' }), null);
});

test('compose compares the named step and the output, not aggregate replay time', () => {
  const target = replayTarget('compose_step', { step: 'compose.site_plan.pages', measure: { limit: 300_000 } });
  const compose = (ms, sha256 = digest) => ({ sha256, step_timings: [{ step: 'compose.site_plan.pages', ms }, { step: 'other', ms: 1 }] });
  assert.equal(replayVerdict(target, compose(500_000), compose(390_000)).pass, true);
  assert.equal(replayVerdict(target, compose(500_000), compose(390_000, '2'.repeat(64))).pass, false);
  assert.equal(replayVerdict(target, compose(500_000), { sha256: digest, step_timings: [] }).pass, false);
});
