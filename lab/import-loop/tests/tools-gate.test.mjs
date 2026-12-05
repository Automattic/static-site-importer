import assert from 'node:assert/strict';
import test from 'node:test';
import { unmeasuredFindings } from '../progress.mjs';
import { compareToolsCorpus, toolsHeadRefusal, toolsSiteOutcome, touchesToolsNotCandidate } from '../gates/tools.mjs';

const failure = { check: 'authoring_parity', signature: 'failure', occurrences: [{ route: '/', evidence: { count: 1 } }] };
const gap = { ...failure, signature: 'gap', measured: false, occurrences: [{ route: null, width: null }] };
const na = { check: 'authoring_parity', status: 'not_applicable', reason: { pages: 1 } };
const evaluation = (findings = [], coverage = []) => ({ findings, coverage });

for (const [name, finding, expected] of [
  ['new check with a gap', { check: 'new_check', measured: false }, true],
  ['legacy name without a flag', { check: 'editor_unreachable' }, false],
  ['explicitly measured', { check: 'new_check', measured: true }, false],
]) test(`unmeasured findings: ${name}`, () => assert.deepEqual(unmeasuredFindings([finding]), expected ? [finding] : []));

for (const [name, base, candidate, pass] of [
  ['measured failure to pass', evaluation([failure]), evaluation(), false],
  ['implicit measured pass to not applicable', evaluation(), evaluation([], [na]), false],
  ['explicit measured pass to not applicable', evaluation([], [{ check: gap.check, status: 'measured' }]), evaluation([], [na]), false],
  ['measured coverage silently removed', evaluation([], [{ check: gap.check, status: 'measured' }]), evaluation(), false],
  ['unchanged not-applicable coverage', evaluation([], [na]), evaluation([], [na]), true],
  ['gap to measured failure', evaluation([gap]), evaluation([failure]), true],
  ['grouped gap to measured child finding', evaluation([gap]), evaluation([{ ...failure, check: 'layout_cluster', measurement: gap.check }]), true],
  ['gap to not applicable', evaluation([gap]), evaluation([], [na]), true],
  ['gap does not hide a measured cell', evaluation([gap, failure]), evaluation(), false],
  ['one route gap does not permit a new finding on another route', evaluation([{ ...gap, occurrences: [{ route: '/other' }] }]), evaluation([failure]), false],
  ['not applicable cannot replace a partially measured check', evaluation([gap, failure]), evaluation([failure], [na]), false],
  ['measured failure to unmeasured', evaluation([failure]), evaluation([gap]), false],
  ['identical measured findings', evaluation([failure]), evaluation([failure]), true],
  ['changed measured cells', evaluation([failure]), evaluation([{ ...failure, occurrences: [] }]), false],
  ['same cells with different raw evidence', evaluation([failure]), evaluation([{ ...failure, evidence: { count: 2 }, occurrences: [{ route: '/', evidence: { count: 2 } }] }]), true],
]) test(`tools corpus: ${name}`, () => assert.equal(compareToolsCorpus(base, candidate).length === 0, pass));

for (const [name, candidate, pass] of [
  ['silently removed', evaluation(), false],
  ['measured pass', evaluation([], [{ check: gap.check, status: 'measured' }]), true],
  ['measured failure', evaluation([failure]), true],
  ['structurally inapplicable', evaluation([], [na]), true],
  ['unexplained inapplicability', evaluation([], [{ ...na, reason: {} }]), false],
  ['still unmeasured', evaluation([gap], [na]), false],
  ['reports a measured child finding', evaluation([{ ...failure, check: 'layout_cluster', measurement: gap.check }]), true],
]) test(`tools site: ${name}`, () => assert.equal(toolsSiteOutcome(evaluation([gap]), candidate, gap.signature).pass, pass));

// One classifier serves the corpus check and the confirm path (toolsHead).
test('tools head: changes lab/import-loop and no candidate path', async () => {
  const fs = await import('node:fs');
  const importer = JSON.parse(fs.readFileSync(new URL('../repos.json', import.meta.url), 'utf8'))['static-site-importer'].candidate.paths;
  const importerRefusal = 'head changes importer paths', noTools = 'head changes no lab/import-loop path';
  for (const [files, refusal] of [
    [[{ path: 'lab/import-loop/checks.mjs' }], null],
    [[{ path: 'lab/import-loop/checks.mjs' }, { path: 'docs/lab/import-loop.md' }, { path: 'test-manifest.json' }], null],
    [[{ path: 'lab/elsewhere.mjs', previous_filename: 'lab/import-loop/checks.mjs' }], null],
    [[{ path: 'lab/import-loop/checks.mjs', previous_filename: 'lab/elsewhere.mjs' }], null],
    [[{ path: 'lab/import-loop/checks.mjs' }, { path: 'includes/rest.php' }], importerRefusal],
    [[{ path: 'lab/import-loop/checks.mjs', previous_filename: 'includes/checks.php' }], importerRefusal],
    [[{ path: 'includes/rest.php' }], importerRefusal],
    [[{ path: 'docs/lab/import-loop.md' }], noTools],
    [[], noTools],
  ]) {
    assert.equal(toolsHeadRefusal(files, importer), refusal, JSON.stringify(files));
    assert.equal(touchesToolsNotCandidate(files, importer), refusal === null, JSON.stringify(files));
  }
});

// The tools gate imports checks.mjs with `node --input-type=module -e`, which
// leaves process.argv[1] as the module URL it passes. A module's command line
// must run only when that module is the entry script (entry.mjs).
test('importing a module with a URL in process.argv[1] does not run its command line', async () => {
  const { spawnSync } = await import('node:child_process');
  const path = await import('node:path');
  const { pathToFileURL, fileURLToPath } = await import('node:url');
  const module = path.join(path.dirname(fileURLToPath(import.meta.url)), '..', 'capture-dir.mjs');
  const imported = spawnSync(process.execPath, ['--input-type=module', '-e', 'await import(process.argv[1]);', pathToFileURL(module).href], { encoding: 'utf8' });
  assert.equal(imported.status, 0, imported.stderr);
  assert.equal(imported.stdout, '');
});

// SSI#3557: every tools head in a corpus-pr run shares the base tree's two
// evaluations of each site, through toolsGate's baseCache.
test('tools gate: two heads share one pair of base evaluations per site', async () => {
  const fs = await import('node:fs');
  const os = await import('node:os');
  const path = await import('node:path');
  const { toolsGate } = await import('../gates/tools.mjs');
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'tools-base-cache-'));
  const calls = path.join(root, 'calls.log');
  // A tree whose checkImport logs its name and reports the given findings.
  const tree = (name, findings) => {
    const dir = path.join(root, name, 'lab', 'import-loop');
    fs.mkdirSync(dir, { recursive: true });
    fs.writeFileSync(path.join(dir, 'checks.mjs'), `import fs from 'node:fs'; import path from 'node:path';
export async function checkImport(inputs) {
  fs.appendFileSync(process.env.CALLS, '${name}\\n');
  fs.mkdirSync(inputs.out, { recursive: true });
  fs.writeFileSync(path.join(inputs.out, 'findings.json'), JSON.stringify({ findings: ${JSON.stringify(findings)}, coverage: [] }));
}\n`);
    return path.join(root, name);
  };
  const base = tree('base', []);
  const candidate = tree('candidate', [{ check: 'x', signature: 'new', occurrences: [{ route: '/' }] }]);
  // Each head materializes the site anew, as replayCorpus does.
  const replay = async (mode, args, evaluate) => {
    const dir = fs.mkdtempSync(path.join(root, 'site-'));
    return { sites: [{ site: 'agency', unmeasured: [], evaluation: await evaluate({ site: 'agency', capture: path.join(root, 'capture'), wp: path.join(dir, 'wp'), url: 'http://localhost', sourceUrl: 'https://agency.example', dir, env: { ...process.env, CALLS: calls } }) }] };
  };
  try {
    const at = { base, candidate, corpus: root, transformer: root, baseCache: path.join(root, 'cache'), replay };
    const first = await toolsGate(at), second = await toolsGate(at);
    for (const result of [first, second]) assert.deepEqual(result.corpus[0].differences, ['x: new finding new without a base measurement gap']);
    const log = fs.readFileSync(calls, 'utf8').trim().split('\n');
    assert.deepEqual([log.filter((l) => l === 'base').length, log.filter((l) => l === 'candidate').length], [2, 4]);
  } finally { fs.rmSync(root, { recursive: true, force: true }); }
});
