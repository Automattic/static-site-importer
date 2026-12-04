import assert from 'node:assert/strict';
import test from 'node:test';
import { unmeasuredFindings } from '../progress.mjs';
import { compareToolsCorpus, toolsOnly, toolsSiteOutcome } from '../gates/tools.mjs';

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

for (const [files, expected] of [
  [[{ path: 'lab/import-loop/checks.mjs' }], true],
  [[{ path: 'lab/import-loop/checks.mjs' }, { path: 'includes/rest.php' }], false],
  [[{ path: 'lab/import-loop/checks.mjs', previous_filename: 'lab/elsewhere.mjs' }], false],
  [[], false],
]) test(`tools-only scope: ${JSON.stringify(files)}`, () => assert.equal(toolsOnly(files), expected));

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
