import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import test from 'node:test';
import { cookGateEffects } from '../triage-gate.mjs';
import { toolsGateCommand } from '../gates/tools.mjs';

// SSI#3728: a Cook on Static Site Importer added a test file without declaring
// it in test-manifest.json; both Cook gates passed and CI's Test Inventory
// failed after publication. SSI's contracts (repos.json) run Test Inventory in
// the gate the loop writes, in the importer lane and in the tools lane.
const repo = path.resolve(new URL('../../..', import.meta.url).pathname);
const repos = JSON.parse(fs.readFileSync(path.join(repo, 'lab/import-loop/repos.json'), 'utf8'));
const item = { signature: 'a1b2c3d4e5f6', repo: 'static-site-importer', check: 'authoring_parity', issue_url: 'https://github.com/Automattic/static-site-importer/issues/3728', cells: [] };

// A candidate checkout with the real Test Inventory and one loop test, declared or not.
function candidate(dir, declared) {
  fs.mkdirSync(dir);
  const git = (...args) => spawnSync('git', ['-C', dir, ...args], { encoding: 'utf8' });
  fs.mkdirSync(path.join(dir, 'tools'), { recursive: true });
  fs.mkdirSync(path.join(dir, 'includes'), { recursive: true });
  fs.mkdirSync(path.join(dir, 'lab/import-loop/tests'), { recursive: true });
  fs.copyFileSync(path.join(repo, 'tools/run-test-manifest.mjs'), path.join(dir, 'tools/run-test-manifest.mjs'));
  fs.writeFileSync(path.join(dir, 'package.json'), JSON.stringify({ name: 'candidate', private: true, type: 'module', scripts: { 'test:inventory': 'node tools/run-test-manifest.mjs --check' } }));
  fs.writeFileSync(path.join(dir, 'homeboy.json'), '{}');
  fs.writeFileSync(path.join(dir, 'lab/import-loop/tests/flake.test.mjs'), '');
  fs.writeFileSync(path.join(dir, 'test-manifest.json'), JSON.stringify({ schema: 'static-site-importer/test-manifest/v1', tests: declared ? [{ path: 'lab/import-loop/tests/flake.test.mjs', environment: 'node' }] : [] }));
  assert.equal(git('init', '-q').status, 0);
  return dir;
}

// The gates' heartbeat sleeps a minute after the gate ends and holds any pipe it
// inherits, so the gate writes to a file and the test returns when bash does.
function gate(repro, cwd, env, scratch) {
  const log = path.join(scratch, 'gate.log');
  const fd = fs.openSync(log, 'w');
  try { return { status: spawnSync('bash', ['-c', repro], { cwd, env, stdio: ['ignore', fd, fd] }).status, output: fs.readFileSync(log, 'utf8') }; } finally { fs.closeSync(fd); }
}

function importerLane(scratch, cwd) {
  const work = path.join(scratch, 'work');
  fs.mkdirSync(path.join(work, 'gate-tools'), { recursive: true });
  const studio = path.join(scratch, 'studio-cli');
  fs.mkdirSync(studio);
  const { acceptanceGate } = cookGateEffects({ here: path.join(repo, 'lab/import-loop'), args: { work, findings: path.join(scratch, 'findings.json') }, bases: {}, reimport: {}, result: {}, studioInstall: studio, trunkTransformer: null });
  const acceptance = acceptanceGate(item, repos['static-site-importer']);
  const env = { ...process.env, IMPORT_LOOP_GATE: path.join(work, `${item.signature}.accept.sh`), IMPORT_LOOP_TOOLS: repo, IMPORT_LOOP_STUDIO_CLI: studio };
  return gate(acceptance.repro, cwd, env, scratch);
}

function toolsLane(scratch, cwd) {
  const tools = toolsGateCommand(item, { base: repo }, 'studio');
  // The comparator itself needs the pass and its corpus: stand it in with a pass.
  const stub = path.join(scratch, 'tools-gate.mjs');
  fs.writeFileSync(stub, 'process.exit(0);\n');
  const env = { ...process.env, ...Object.fromEntries(tools.gate_env.map((line) => [line.slice(0, line.indexOf('=')), line.slice(line.indexOf('=') + 1)])), IMPORT_LOOP_TOOLS_GATE: stub };
  return gate(tools.repro, cwd, env, scratch);
}

for (const [lane, run] of [['importer', importerLane], ['tools', toolsLane]]) {
  test(`${lane} lane gate fails a candidate that adds an undeclared test file`, () => {
    for (const declared of [false, true]) {
      const scratch = fs.mkdtempSync(path.join(os.tmpdir(), 'contracts-gate-'));
      try {
        const result = run(scratch, candidate(path.join(scratch, 'candidate'), declared));
        const { output } = result;
        if (declared) assert.equal(result.status, 0, output);
        else {
          assert.notEqual(result.status, 0, output);
          assert.match(output, /undeclared executable test: lab\/import-loop\/tests\/flake\.test\.mjs/);
        }
      } finally { fs.rmSync(scratch, { recursive: true, force: true }); }
    }
  });
}
