import assert from 'node:assert/strict';
import test from 'node:test';
import { unmeasuredFindings } from '../progress.mjs';
import { purchaseFlow } from '../commerce.mjs';
import { severityOf } from '../checks.mjs';
import { classifyToolsDifferences, compareToolsCorpus, toolsHeadRefusal, toolsSiteOutcome, touchesToolsNotCandidate } from '../gates/tools.mjs';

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

// SSI#3662: a design round rerouted a measured finding to the tools because
// the check measures it wrongly. The candidate must change or remove that
// finding and nothing else.
const wrong = { check: 'authoring_parity', signature: 'ccda24eed3e8', severity: 'blocker', occurrences: [{ route: '/accessibility/', width: 1280, evidence: { count: 2 } }, { route: '/accessibility/', width: 390, evidence: { count: 1 } }] };
const over = { check: 'theme_css_weight', signature: 'a1b2c3d4e5f6', severity: 'blocker', occurrences: [{ route: '/', evidence: { measure: { value: 125, limit: 90 } } }] };
const other = { check: 'visual_parity', signature: '0f0e0d0c0b0a', severity: 'blocker', occurrences: [{ route: '/', width: 1280 }] };
const measuredCoverage = { check: 'authoring_parity', status: 'measured' };
for (const [name, target, base, candidate, pass] of [
  ['measured target removed, nothing else changed', wrong, evaluation([wrong, other], [measuredCoverage]), evaluation([other], [measuredCoverage]), true],
  ['measured target with fewer occurrences', wrong, evaluation([wrong, other]), evaluation([{ ...wrong, occurrences: [wrong.occurrences[1]] }, other]), true],
  ['measured target with a smaller count', wrong, evaluation([wrong]), evaluation([{ ...wrong, occurrences: [{ ...wrong.occurrences[0], evidence: { count: 1 } }, wrong.occurrences[1]] }]), true],
  ['measured target with less excess', over, evaluation([over]), evaluation([{ ...over, occurrences: [{ route: '/', evidence: { measure: { value: 100, limit: 90 } } }] }]), true],
  ['measured target unchanged', wrong, evaluation([wrong, other]), evaluation([wrong, other]), false],
  ['measured target with the same cells and different raw evidence', wrong, evaluation([wrong]), evaluation([{ ...wrong, evidence: { note: 'x' } }]), false],
  ['measured target grows', wrong, evaluation([wrong]), evaluation([{ ...wrong, occurrences: [...wrong.occurrences, { route: '/', width: 1280 }] }]), false],
  ['measured target with more excess', over, evaluation([over]), evaluation([{ ...over, occurrences: [{ route: '/', evidence: { measure: { value: 130, limit: 90 } } }] }]), false],
  ['measured target removed but another finding changed', wrong, evaluation([wrong, other]), evaluation([{ ...other, occurrences: [] }]), false],
  ['measured target removed but another finding removed', wrong, evaluation([wrong, other]), evaluation(), false],
  ['measured target removed with a new finding from a known measurement', wrong, evaluation([wrong], [{ check: other.check, status: 'measured' }]), evaluation([other], [{ check: other.check, status: 'measured' }]), false],
  ['measured target removed with measured coverage lost', wrong, evaluation([wrong], [measuredCoverage]), evaluation(), false],
  ['measured target turned unmeasured', wrong, evaluation([wrong]), evaluation([{ ...wrong, measured: false }]), false],
  ['measured target replaced by not-applicable coverage', wrong, evaluation([wrong]), evaluation([], [na]), false],
  ['target missing from the pass', wrong, evaluation([other]), evaluation([other]), false],
]) test(`tools site, measured target: ${name}`, () => {
  const outcome = toolsSiteOutcome(base, candidate, target.signature);
  assert.equal(outcome.pass, pass, JSON.stringify(outcome));
});

test('tools gate accepts structural advisory transitions only when the measurements are unchanged', () => {
  const findings = ['block_wrapper_heavy', 'block_nesting_deep', 'editor_list_view', 'theme_css_weight', 'page_compile'].map((check, i) => ({
    check, signature: `${i}`.padStart(12, '0'), severity: 'blocker',
    occurrences: [{ route: '/catalog/', width: 1440, evidence: { measure: { value: 2, limit: 1.1 } } }],
  }));
  const coverage = [{ check: 'editor', status: 'measured' }];
  const base = evaluation(findings, coverage);
  const [target] = findings;
  const advisories = findings.map((finding) => ({ ...finding, severity: severityOf(finding.check) }));
  assert.deepEqual(advisories.map(({ severity }) => severity), ['advisory', 'advisory', 'advisory', 'blocker', 'blocker']);
  const candidate = evaluation(advisories, coverage);
  assert.deepEqual(compareToolsCorpus(base, candidate), []);
  for (const finding of findings.slice(0, 3)) {
    assert.equal(toolsSiteOutcome(base, candidate, finding.signature).pass, true);
  }
  assert.equal(toolsSiteOutcome(candidate, candidate, target.signature).pass, false);
  assert.notDeepEqual(compareToolsCorpus(candidate, base), [], 'not a general exemption for severity changes');
  assert.notDeepEqual(compareToolsCorpus(base, evaluation(advisories)), [], 'coverage still has to match');

  for (const occurrence of [
    { ...target.occurrences[0], width: 390 },
    { ...target.occurrences[0], evidence: { measure: { value: 2.5, limit: 1.1 } } },
  ]) {
    const changed = evaluation([{ ...advisories[0], occurrences: [occurrence] }, ...advisories.slice(1)], coverage);
    assert.notDeepEqual(compareToolsCorpus(base, changed), []);
    assert.equal(toolsSiteOutcome(base, changed, target.signature).pass, false);
  }
  for (const finding of findings.slice(3)) {
    const changed = evaluation(advisories.map((f) => f.signature === finding.signature ? { ...f, severity: 'advisory' } : f), coverage);
    assert.notDeepEqual(compareToolsCorpus(base, changed), []);
    assert.equal(toolsSiteOutcome(base, changed, target.signature).pass, false);
  }
});

// SSI#3641: purchase_flow's not_applicable, as checks.mjs copies it into coverage.
const purchaseCoverage = async (inventory) => {
  const { status, reason } = await purchaseFlow({ inventory });
  return { check: 'commerce_scorecard_purchase_flow', status, reason };
};
const legacyPurchase = { check: 'commerce_scorecard_purchase_flow', status: 'not_applicable', reason: 'woocommerce_inactive' };

test('tools corpus: a commerce not_applicable with a structural reason is earned, the old string reason is not', async () => {
  for (const inventory of [{ woocommerce: false }, { woocommerce: true, products: [] }, { woocommerce: true, products: [{ id: 14, slug: 'free', is_purchasable: true, is_in_stock: true, prices: { price: '0', currency_minor_unit: 2 } }] }]) {
    const entry = await purchaseCoverage(inventory);
    assert.deepEqual(compareToolsCorpus(evaluation([], [entry]), evaluation([], [entry])), [], JSON.stringify(entry.reason));
    // The fix replaces trunk's legacy string reason for the same check.
    assert.deepEqual(compareToolsCorpus(evaluation([], [legacyPurchase]), evaluation([], [entry])), []);
    assert.deepEqual(compareToolsCorpus(evaluation([], [{ ...entry, check: 'other_check' }]), evaluation([], [entry])), ['commerce_scorecard_purchase_flow: unearned not_applicable']);
  }
  assert.deepEqual(compareToolsCorpus(evaluation([], [legacyPurchase]), evaluation([], [legacyPurchase])), ['commerce_scorecard_purchase_flow: unearned not_applicable']);
});

test('tools corpus: a difference constant on both sides is pre-existing on trunk, one that flips is flaky', () => {
  const stuck = evaluation([], [legacyPurchase]);
  const differences = compareToolsCorpus(stuck, stuck);
  // Every self-comparison on both sides reports it: trunk has it too.
  assert.deepEqual(classifyToolsDifferences(differences, { before: stuck, again: stuck, after: stuck, afterAgain: stuck }), { differences: [], flaky: [], preexisting: differences });
  // A finding one base run has and the other lacks flips between runs.
  const base = evaluation([failure]), clean = evaluation();
  const flips = compareToolsCorpus(base, clean);
  assert.deepEqual(classifyToolsDifferences(flips, { before: base, again: clean, after: clean, afterAgain: clean }), { differences: [], flaky: flips, preexisting: [] });
  // One every pairing holds and no self-comparison reports is a real difference.
  assert.deepEqual(classifyToolsDifferences(flips, { before: base, again: base, after: clean, afterAgain: clean }), { differences: flips, flaky: [], preexisting: [] });
});

// One classifier serves the corpus check and the confirm path (toolsHead). It
// reads the loop's tools from repos.json `tools.paths` (SSI#3604): the loop
// directory and the lib/ it loads into the measured site.
test('tools head: changes a loop tools path and no candidate path', async () => {
  const fs = await import('node:fs');
  const { TOOLS_PATHS } = await import('../tools-paths.mjs');
  const repo = JSON.parse(fs.readFileSync(new URL('../repos.json', import.meta.url), 'utf8'))['static-site-importer'];
  const importer = repo.candidate.paths;
  assert.deepEqual(TOOLS_PATHS, repo.tools.paths);
  assert.deepEqual(TOOLS_PATHS, ['lab/import-loop', 'lib']);
  // Importer candidate paths stay disjoint from the tools paths.
  for (const tool of TOOLS_PATHS) for (const p of importer) assert.ok(!(tool === p || tool.startsWith(`${p}/`) || p.startsWith(`${tool}/`)), `${tool} overlaps ${p}`);
  const importerRefusal = 'head changes importer paths', noTools = 'head changes no loop tools path (lab/import-loop, lib)';
  for (const [files, refusal] of [
    [[{ path: 'lab/import-loop/checks.mjs' }], null],
    [[{ path: 'lab/import-loop/checks.mjs' }, { path: 'docs/lab/import-loop.md' }, { path: 'test-manifest.json' }], null],
    [[{ path: 'lab/elsewhere.mjs', previous_filename: 'lab/import-loop/checks.mjs' }], null],
    [[{ path: 'lab/import-loop/checks.mjs', previous_filename: 'lab/elsewhere.mjs' }], null],
    // SSI#3603: the authoring-parity runtime fix, with its test.
    [[{ path: 'lib/authoring-parity-runtime.php' }, { path: 'tools/authoring-parity.test.mjs' }], null],
    [[{ path: 'lib/authoring-parity-runtime.php' }], null],
    [[{ path: 'lib/authoring-parity.mjs', previous_filename: 'lib/old-parity.mjs' }], null],
    [[{ path: 'lib/authoring-parity-runtime.php' }, { path: 'includes/rest.php' }], importerRefusal],
    [[{ path: 'lab/import-loop/checks.mjs' }, { path: 'includes/rest.php' }], importerRefusal],
    [[{ path: 'lab/import-loop/checks.mjs', previous_filename: 'includes/checks.php' }], importerRefusal],
    [[{ path: 'includes/rest.php' }], importerRefusal],
    [[{ path: 'includes/rest.php' }, { path: 'tools/authoring-parity.test.mjs' }], importerRefusal],
    [[{ path: 'library/x.mjs' }], noTools],
    [[{ path: 'tools/authoring-parity.test.mjs' }], noTools],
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

// A gate fixture: trees whose checkImport logs its name and reports findings,
// and a replay that materializes one corpus site anew, as replayCorpus does.
async function gateFixture(t) {
  const fs = await import('node:fs');
  const os = await import('node:os');
  const path = await import('node:path');
  const { toolsGate, evaluate } = await import('../gates/tools.mjs');
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'tools-gate-reuse-'));
  t.after(() => fs.rmSync(root, { recursive: true, force: true }));
  // macOS has no flock: a stand-in that runs the command without the lock.
  const { spawnSync } = await import('node:child_process');
  const bin = path.join(root, 'bin');
  fs.mkdirSync(bin);
  if (spawnSync('flock', ['--version']).error) fs.writeFileSync(path.join(bin, 'flock'), '#!/bin/sh\nshift 2\nexec "$@"\n', { mode: 0o755 });
  const PATH = process.env.PATH, CALLS = process.env.CALLS;
  process.env.PATH = `${bin}:${PATH}`;
  process.env.CALLS = path.join(root, 'calls.log');
  t.after(() => { process.env.PATH = PATH; if (CALLS === undefined) delete process.env.CALLS; else process.env.CALLS = CALLS; });
  const tree = (dir, name, findings, coverage = []) => {
    const loop = path.join(root, dir, 'lab', 'import-loop');
    fs.mkdirSync(loop, { recursive: true });
    fs.writeFileSync(path.join(loop, 'checks.mjs'), `import fs from 'node:fs'; import path from 'node:path';
export async function checkImport(inputs) {
  fs.appendFileSync(process.env.CALLS, '${name}\\n');
  if (${JSON.stringify(name)} === 'slow') await new Promise((resolve) => setTimeout(resolve, 5000));
  fs.mkdirSync(inputs.out, { recursive: true });
  const report = path.join(inputs.site ?? inputs.out, 'import-findings.json');
  const imported = fs.existsSync(report) ? JSON.parse(fs.readFileSync(report, 'utf8')) : [];
  fs.writeFileSync(path.join(inputs.out, 'findings.json'), JSON.stringify({ findings: [...${JSON.stringify(findings)}, ...imported], coverage: ${JSON.stringify(coverage)} }));
}\n`);
    return path.join(root, dir);
  };
  const corpus = path.join(root, 'corpus'), capture = path.join(corpus, 'agency', 'capture');
  fs.mkdirSync(capture, { recursive: true });
  const recapture = (id) => fs.writeFileSync(path.join(capture, 'capture-receipt.json'), JSON.stringify({ id }));
  recapture(1);
  const transformer = path.join(root, 'transformer');
  fs.mkdirSync(transformer);
  fs.mkdirSync(path.join(root, 'pass', 'site'), { recursive: true });
  const passFindings = (findings) => {
    const file = path.join(root, 'eval', 'findings.json');
    fs.mkdirSync(path.dirname(file), { recursive: true });
    fs.writeFileSync(file, JSON.stringify({ site: path.join(root, 'pass', 'site'), url: 'https://pass.example', wp_url: 'http://localhost', findings, coverage: [] }));
    return file;
  };
  const replay = async (mode, args, evaluate, imported = []) => {
    const dir = fs.mkdtempSync(path.join(root, 'site-')), wp = path.join(dir, 'wp');
    fs.mkdirSync(wp);
    fs.writeFileSync(path.join(wp, 'import-findings.json'), JSON.stringify(imported));
    return { sites: [{ site: 'agency', unmeasured: [], evaluation: await evaluate({ site: 'agency', capture, wp, url: 'http://localhost', sourceUrl: 'https://agency.example', dir, env: process.env }) }] };
  };
  const calls = () => { const log = fs.existsSync(process.env.CALLS) ? fs.readFileSync(process.env.CALLS, 'utf8').trim().split('\n') : []; fs.rmSync(process.env.CALLS, { force: true }); return log; };
  return { root, tree, corpus, capture, recapture, transformer, passFindings, replay, calls, toolsGate, evaluate, path, fs };
}

// A new measurement can report findings, but it cannot mask other differences.
const fresh = { check: 'example_new_check', signature: 'new', occurrences: [{ route: '/' }] };
const grouped = { ...fresh, check: failure.check, measurement: fresh.check };
const knownNew = `${fresh.check}: new finding new without a base measurement gap`;
const failedProbe = { ...fresh, check: 'example_failed_probe', signature: 'failed', measured: false };
for (const [name, before, after, differences, newlyMeasured, signature] of [
  ['an unknown measurement is reported, even under a known finding check', evaluation([failure]), evaluation([failure, grouped]), [], [grouped]],
  ['measured coverage makes a measurement known', evaluation([], [{ check: fresh.check, status: 'measured' }]), evaluation([fresh], [{ check: fresh.check, status: 'measured' }]), [knownNew], []],
  ['not-applicable coverage makes a measurement known', evaluation([], [{ ...na, check: fresh.check }]), evaluation([fresh]), [knownNew], []],
  ['unmeasured coverage makes a measurement known without granting a gap', evaluation([], [{ check: fresh.check, status: 'unmeasured' }]), evaluation([fresh]), [knownNew], []],
  ['a measured finding makes its measurement known', evaluation([{ ...grouped, signature: 'existing' }]), evaluation([{ ...grouped, signature: 'existing' }, fresh]), [knownNew], []],
  ['an unmeasured finding makes its measurement known outside its cells', evaluation([{ ...gap, measurement: fresh.check, occurrences: [{ route: '/other' }] }]), evaluation([fresh]), [knownNew], []],
  ['new measurements do not excuse lost coverage', evaluation([], [{ check: failure.check, status: 'measured' }]), evaluation([fresh]), [`${failure.check}: lost measured coverage`], [fresh]],
  ['new measurements do not excuse an unrelated removal', evaluation([failure]), evaluation([fresh]), [`${failure.check}: changed or removed measured finding ${failure.signature}`], [fresh]],
  ['a new gap in a known measurement still fails', evaluation([failure]), evaluation([failure, gap, fresh]), [`${gap.check}: new measurement gap`], [fresh]],
  ['a previously unknown measurement that cannot measure still fails', evaluation(), evaluation([failedProbe]), [`${failedProbe.check}: new measurement gap`], []],
  ['a new measurement can replace the declared target', evaluation([wrong]), evaluation([grouped]), [], [grouped], wrong.signature],
]) test(`tools gate, newly measured: ${name}`, async (t) => {
  const { tree, corpus, capture, transformer, passFindings, replay, toolsGate } = await gateFixture(t);
  const base = tree('base', 'base', before.findings, before.coverage);
  const candidate = tree('candidate', 'candidate', after.findings, after.coverage);
  const target = signature ? { findings: passFindings(before.findings), capture, signature } : {};
  const result = await toolsGate({ base, candidate, corpus, transformer, replay, ...target });
  if (signature) assert.deepEqual([result.site.pass, result.site.newly_measured], [true, newlyMeasured]);
  assert.deepEqual([result.pass, result.corpus[0].differences, result.corpus[0].newly_measured], [!differences.length, differences, newlyMeasured]);
});

// SSI#4508: the first base sample is shared, but a retry uses the current import.
for (const [name, imported, pass] of [
  ['a difference between imports is flaky', [other], true],
  ['a candidate-only difference still fails', [], false],
]) test(`tools gate: ${name}`, async (t) => {
  const { tree, corpus, recapture, transformer, replay, calls, toolsGate } = await gateFixture(t);
  const reason = `${other.check}: new finding ${other.signature} without a base measurement gap`;
  const coverage = [{ check: other.check, status: 'measured' }];
  const firstBase = tree('base', 'base', [], coverage), base = tree('base-again', 'base', [], coverage);
  const regression = tree('regression', 'candidate', [other], coverage), clean = tree('clean', 'clean', [], coverage);
  const gate = (base, candidate, imported) => toolsGate({ base, candidate, corpus, transformer,
    replay: (mode, args, evaluate) => replay(mode, args, evaluate, imported) });
  // Prime the cache with an import that does not produce the finding on base.
  assert.deepEqual((await gate(firstBase, regression)).corpus[0].differences, [reason]);
  assert.deepEqual(calls(), ['base', 'candidate', 'base', 'candidate']);

  const verdict = await gate(base, imported.length ? clean : regression, imported);
  assert.deepEqual([verdict.pass, verdict.corpus[0].differences, verdict.corpus[0].flaky],
    [pass, pass ? [] : [reason], pass ? [reason] : []]);
  const label = imported.length ? 'clean' : 'candidate';
  assert.deepEqual(calls(), [label, 'base', label], 'only the second base sample is fresh');

  assert.equal((await gate(base, clean)).pass, true);
  assert.deepEqual(calls(), ['clean'], 'no retry when the first samples agree');
  recapture(2);
  assert.equal((await gate(base, clean)).pass, true);
  assert.deepEqual(calls(), ['base', 'clean'], 'a recaptured site needs a fresh first sample');
});

test('tools gate: confirm reuses a passing verdict for the same tools files only', async (t) => {
  const { tree, corpus, capture, recapture, transformer, passFindings, replay, calls, toolsGate } = await gateFixture(t);
  const target = { ...failure, signature: 'target', measured: false };
  const at = { base: tree('base', 'base', []), corpus, transformer, findings: passFindings([target]), signature: 'target', capture, replay };
  const cook = tree('cook', 'candidate', [{ ...failure, signature: 'target' }]);
  // The pass had the gap; the corpus site has it on both sides.
  const same = (dir) => tree(dir, 'candidate', [{ ...failure, signature: 'target' }]);
  at.base = tree('base', 'base', [{ ...failure, signature: 'target' }]);
  const first = await toolsGate({ ...at, candidate: cook });
  assert.equal(first.pass, true, JSON.stringify(first));
  assert.equal(first.reused, undefined);
  calls();
  const published = await toolsGate({ ...at, candidate: same('head') });
  assert.deepEqual([published.pass, published.reused, published.corpus], [true, true, first.corpus]);
  assert.deepEqual(calls(), []);
  // Any other tools content, finding or capture is measured.
  const changed = await toolsGate({ ...at, candidate: tree('changed', 'changed', [{ ...failure, signature: 'target' }]) });
  assert.equal(changed.reused, undefined);
  assert.ok(calls().includes('changed'));
  recapture(2);
  assert.equal((await toolsGate({ ...at, candidate: same('head') })).reused, undefined);
});

// SSI#4115: findings with one recorded error share a Cook, whose gate checks them all.
test('tools gate: a shared Cook passes only when every target is measured, in one evaluation', async (t) => {
  const { tree, corpus, capture, transformer, passFindings, replay, calls, toolsGate } = await gateFixture(t);
  const gapOf = (signature, check) => ({ check, signature, measured: false, occurrences: [{ route: '/', width: null }] });
  const one = gapOf('one', 'x'), two = gapOf('two', 'y'), measured = [one, two].map((f) => ({ ...f, measured: true }));
  const at = { base: tree('base', 'base', measured), corpus, transformer, findings: passFindings([one, two, { ...wrong, signature: 'full' }]), capture, replay, signature: ['one', 'two'] };
  const partial = await toolsGate({ ...at, candidate: tree('partial', 'partial', [measured[0], two]) });
  assert.deepEqual([partial.pass, partial.site.reason, calls()], [false, 'y: target has no complete measurement', ['partial']]);
  const candidate = tree('candidate', 'candidate', measured);
  const passed = await toolsGate({ ...at, candidate });
  assert.deepEqual([passed.pass, passed.site.targets.map((target) => [target.signature, target.pass])], [true, [['one', true], ['two', true]]]);
  assert.deepEqual(calls(), ['candidate', 'base', 'candidate'], 'one evaluation of the pass and one corpus replay');
  // Confirm judges each finding on its own and reuses the shared verdict.
  for (const [signature, check] of [['one', 'x'], ['two', 'y']]) {
    const alone = await toolsGate({ ...at, candidate, signature });
    assert.deepEqual([alone.pass, alone.reused, alone.site.check], [true, true, check]);
  }
  assert.equal((await toolsGate({ ...at, candidate })).reused, true);
  assert.deepEqual(calls(), []);
  await assert.rejects(toolsGate({ ...at, candidate, signature: ['one', 'full'] }), /only unmeasured findings can share a tools gate/);
});

// Cooks of one pass share a scoped repro when it covers the same check and cells.
test('tools gate: the unchanged Cook base is evaluated once per scope and never against the corpus', async (t) => {
  const { tree, corpus, capture, transformer, passFindings, calls, toolsGate } = await gateFixture(t);
  const gapOf = (signature, check, route) => ({ check, signature, measured: false, occurrences: [{ route, width: null }] });
  const targets = [gapOf('one', 'x', '/'), gapOf('two', 'x', '/'), gapOf('three', 'y', '/')];
  const at = { base: tree('base', 'base', []), corpus, transformer, findings: passFindings(targets), capture, unchanged: true, replay: () => assert.fail('the corpus was replayed') };
  // The base still cannot measure x, and measures y this time.
  const candidate = tree('candidate', 'candidate', [targets[0], { ...targets[2], measured: true }]);
  for (const [signature, pass, evaluated] of [
    ['one', false, true], ['two', false, false], ['three', true, true],
    ['one', false, false], ['three', true, false],
  ]) {
    assert.equal((await toolsGate({ ...at, candidate, signature })).pass, pass, signature);
    assert.deepEqual(calls().filter(Boolean), evaluated ? ['candidate'] : [], signature);
  }
  // A re-evaluated pass is another pass, though its targets are the same.
  passFindings([...targets, other]);
  await toolsGate({ ...at, candidate, signature: 'one' });
  assert.deepEqual(calls(), ['candidate']);
});

test('tools gate: only a real occurrence change needs a second site sample', async (t) => {
  const { tree, corpus, capture, transformer, passFindings, replay, calls, toolsGate } = await gateFixture(t);
  const cell = other.occurrences[0], narrow = { ...cell, width: 390 };
  const collateral = { ...other, occurrences: [cell, narrow, cell] };
  const before = [wrong, collateral];
  const at = { base: tree('base', 'base', before), corpus, capture, transformer, replay,
    findings: passFindings(before), signature: wrong.signature };
  for (const [name, occurrences, pass, expectedCalls] of [
    ['reordered', [cell, cell, narrow], true, ['reordered', 'base', 'reordered']], // One site evaluation, then the corpus pair.
    ['changed', [cell, cell, { ...narrow, width: 768 }], false, ['changed', 'base', 'changed']], // Second site sample, no corpus replay.
    ['fewer', [cell, narrow], false, ['fewer', 'fewer']], // Reuses the base's second site sample.
  ]) {
    const verdict = await toolsGate({ ...at, candidate: tree(name, name, [{ ...collateral, occurrences }]) });
    assert.deepEqual([verdict.site.pass, verdict.corpus.length, calls()], [pass, pass ? 1 : 0, expectedCalls], name);
  }
});

test('tools gate: an unchanged Cook only re-evaluates a measured target if its tools differ from the pin', async (t) => {
  const { tree, corpus, capture, transformer, passFindings, calls, toolsGate } = await gateFixture(t);
  const base = tree('base', 'base', [wrong, other]);
  const at = { base, corpus, capture, transformer, signature: wrong.signature, findings: passFindings([wrong, other]),
    unchanged: true, replay: () => assert.fail('the corpus was replayed') };
  for (const [candidate, pass, expectedCalls] of [
    [tree('matching', 'base', [wrong, other]), false, []],
    [tree('newer', 'newer', [other]), true, ['newer']],
  ]) {
    const verdict = await toolsGate({ ...at, candidate });
    assert.deepEqual(calls(), expectedCalls);
    assert.deepEqual(verdict, { pass, corpus: [], site: { pass, check: wrong.check, measured: true,
      ...(!pass ? { reason: 'measured target is unchanged' } : {}) } });
  }
});

test('tools gate: two candidates share the pinned base second sample on the pass', async (t) => {
  const { tree, corpus, capture, transformer, passFindings, calls, toolsGate } = await gateFixture(t);
  const at = { base: tree('base', 'base', [wrong, other]), corpus, capture, transformer, signature: wrong.signature,
    findings: passFindings([wrong, other]), replay: () => assert.fail('the corpus was replayed') };
  for (const [candidate, expectedCalls] of [
    [tree('first', 'first', []), ['first', 'base', 'first']],
    [tree('second', 'second', [over]), ['second', 'second']],
  ]) {
    const { pass, site } = await toolsGate({ ...at, candidate });
    assert.equal(pass, false);
    assert.ok(site.differences.includes(`${other.check}: changed or removed measured finding ${other.signature}`));
    assert.deepEqual(calls(), expectedCalls);
  }
});

// The real checkImport, through the gate, on a two-route pass. Only the
// external probes are stubbed (the browser, WordPress and the capture client);
// each logs its name. `state` says what they answer; the site is really served.
async function servedPass(t) {
  const fs = await import('node:fs');
  const path = await import('node:path');
  const { spawn } = await import('node:child_process');
  const { once } = await import('node:events');
  const { fileURLToPath } = await import('node:url');
  const fixture = await gateFixture(t);
  const { root, corpus, transformer, calls, toolsGate, evaluate } = fixture;
  const write = (file, content) => {
    fs.mkdirSync(path.dirname(path.join(root, file)), { recursive: true });
    fs.writeFileSync(path.join(root, file), typeof content === 'string' ? content : JSON.stringify(content));
    return path.join(root, file);
  };
  const setState = (state) => write('state.json', state);
  setState({});
  const prelude = `import fs from 'node:fs'; const state = () => JSON.parse(fs.readFileSync(${JSON.stringify(path.join(root, 'state.json'))}, 'utf8')); const log = (line) => fs.appendFileSync(${JSON.stringify(process.env.CALLS)}, line + '\\n');\n`;
  // Compare scores every cell it is asked for; a pending one is not measured.
  const client = write('client.mjs', `${prelude}
const args = process.argv.slice(3);
if (args[0] === '--candidate-routes') args.splice(0, 2);
const [mode, capture, , scope] = args;
const all = ['/', '/about/'].flatMap((route) => [390, 768, 1440].map((width) => ({ route, width })));
const cells = mode === 'compare' ? all : JSON.parse(fs.readFileSync(scope, 'utf8')).flatMap((s) => s.cells).map((c) => ({ route: c.source_route ?? c.route, width: c.width }));
log(['compare', ...cells.map(({ route, width }) => route + '@' + width)].join(' '));
const pending = (c) => state().compare === c.route + '@' + c.width;
const entries = (list) => list.map(({ route, width }) => ({ stage: 'materialization', route, viewport: width, state: 'baseline', profile: 'desktop' }));
fs.mkdirSync(capture + '/compare/materialization', { recursive: true });
fs.writeFileSync(capture + '/compare/materialization/report.json', JSON.stringify({ scores: entries(cells.filter((c) => !pending(c))).map((c) => ({ ...c, pass: true, failures: [] })), pending: [...entries(cells.filter(pending)).map((c) => ({ ...c, reason: 'Observation HTTP 500' })), ...(state().declared || []).map((route) => ({ route }))] }));
`);
  const probes = {
    'editor.mjs': `export async function editorPages(url, site, cli, report, cells, widths, capture, derived, sources, { inspect = true, theme = true, themeOnlyRoutes, onThemeError } = {}) {
  const pages = [['/', '/'], ['/tag/about/', '/about/']].filter(([, source]) => !cells || cells.some((c) => c.route == null || (c.source_route ?? c.route) === source));
  if (inspect && !themeOnlyRoutes) log('editor ' + pages.map(([, source]) => source).join(' '));
  if (theme) log('theme');
  if (theme && state().theme) { if (themeOnlyRoutes) throw new Error(state().theme); onThemeError(new Error(state().theme), ['/']); }
  const failed = (route) => inspect && state().editor === route;
  for (const [route] of pages) if (failed(route)) report({ stage: 'editability', check: 'editor', measured: false, subject: 'block_editor', route, width: 1440, evidence: 'editor boot' });
  return pages.filter(([route]) => !failed(route)).map(([route]) => ({ route, blocks: [], duplicates: [] }));
}`,
    'authoring-parity.mjs': `export async function authoringParity(site, cli, routes = ['/', '/tag/about/', '/post/derived/']) { log('authoring'); const { authoring = 'pass' } = state(); if (authoring === 'siblings') return [{ cluster: 'page', pass: true, sibling: routes[0], siblings: routes.map((sibling) => ({ sibling })) }]; if (authoring === 'throws') throw new Error('no evidence'); return authoring === 'none' ? [] : [{ cluster: 'page', pass: authoring === 'pass' }]; }
export const frontPageOnly = () => ({ pages: 1 });
export async function authoringListing() { log('listing'); if (state().listing) throw new Error(state().listing); return { findings: [], measured: true, listings: 0 }; }`,
    'commerce.mjs': `export async function purchaseFlow() { log('purchase'); if (state().purchase) throw new Error(state().purchase); return { status: 'not_applicable', reason: { woocommerce_active: false } }; }
export const purchaseFlowFinding = () => null;`,
    'rendered-digests.mjs': 'export const renderedDigests = async () => ({});',
    'playwright.mjs': `export const installChromium = () => {}, assertClientBrowser = () => {}, installClient = () => 'client', rethrowMissingBrowser = () => {};
export const clientCommand = (...args) => [process.execPath, ${JSON.stringify(client)}, ...args];`,
  };
  const modules = Object.fromEntries(Object.entries(probes).map(([name, body]) => [`./${name}`, `data:text/javascript,${encodeURIComponent(prelude + body)}`]));
  const hooks = write('hooks.mjs', `import { registerHooks } from 'node:module';
const modules = ${JSON.stringify(modules)};
registerHooks({ resolve: (specifier, context, next) => /\\/lab\\/import-loop\\/(checks|visual)\\.mjs$/.test(context.parentURL ?? '') && Object.hasOwn(modules, specifier) ? { url: modules[specifier], shortCircuit: true } : next(specifier, context) });\n`);
  const NODE_OPTIONS = process.env.NODE_OPTIONS;
  t.after(() => { if (NODE_OPTIONS === undefined) delete process.env.NODE_OPTIONS; else process.env.NODE_OPTIONS = NODE_OPTIONS; });

  const html = '<!doctype html><title>Page</title><p>Page</p>';
  for (const file of ['index.html', 'about/index.html']) write(`capture/website/${file}`, html);
  write('capture/capture-receipt.json', { producer: { name: 'data-liberation', version: '1.0.0' }, routes: ['', 'about/'].map((route) => ({ path: `website/${route}index.html`, url: `https://pass.example/${route}` })) });
  write('capture/fidelity-reference.json', { entries: ['/', '/about/'].flatMap((route) => [390, 768, 1440].map((viewport) => ({ route, viewport }))) });
  // WordPress serves /about/ at another permalink: only the import report's
  // route mapping knows it, whatever check is in scope.
  write('pass/site/wp-content/static-site-importer/run/import-report.json', {});
  write('pass/site/wp-content/static-site-importer/run/materialization-receipt.json', { skipped_targets: [{ source_path: 'website/about/index.html', wordpress_route: '/tag/about/' }] });
  // Its own process: the gate blocks this one while it evaluates.
  const server = spawn(process.execPath, ['--input-type=module', '-e', `${prelude}
import http from 'node:http';
const server = http.createServer((request, response) => {
  log('GET ' + request.url);
  response.writeHead(state().down === request.url ? 404 : 200, { 'content-type': 'text/html' });
  response.end(${JSON.stringify(html)});
}).listen(0, '127.0.0.1', () => console.log(server.address().port));`], { stdio: ['ignore', 'pipe', 'inherit'] });
  t.after(() => server.kill());
  const [port] = await once(server.stdout, 'data');
  process.env.NODE_OPTIONS = [NODE_OPTIONS, `--import=${hooks}`].filter(Boolean).join(' ');

  const repo = fileURLToPath(new URL('../../../', import.meta.url)), site = path.join(root, 'pass', 'site');
  const capture = path.join(root, 'capture'), source = path.join(root, 'source');
  fs.mkdirSync(source);
  fs.symlinkSync(capture, path.join(source, 'pass.example'));
  let runs = 0;
  // A full evaluation, as evaluate.mjs makes the pass's own.
  const full = (state, scope) => {
    setState(state);
    return evaluate(repo, { url: 'https://pass.example/', 'wp-url': `http://127.0.0.1:${String(port).trim()}`, site, source, out: path.join(root, `full-${++runs}`), 'wp-cli': 'false', ...(scope ? { 'check-scope': scope } : {}) }, process.env);
  };
  const gate = (pass, signature, state, { unchanged = true } = {}) => {
    setState(state);
    const findings = write(`eval-${++runs}/findings.json`, pass);
    const replay = async () => ({ sites: [{ site: 'example', unmeasured: [] }] });
    return toolsGate({ base: repo, candidate: repo, corpus, transformer, findings, signature, capture, wpCli: 'false', unchanged, replay });
  };
  return { full, gate, calls, write };
}

// The verdict of an unmeasured target reads its own check only, so the gate
// runs only that, where the pass could not measure it, and decides as a full
// evaluation does. `ran` is every probe and request the gate made.
test('tools gate: an unmeasured target is evaluated on its own check and cells, with the verdict of a full evaluation', async (t) => {
  const { full, gate, calls, write } = await servedPass(t);
  for (const [name, check, before, after, pass, ran] of [
    ['page weight now measured', 'page_weight', { down: '/tag/about/' }, {}, true, ['GET /tag/about/']],
    ['page weight still unmeasured', 'page_weight', { down: '/tag/about/' }, { down: '/tag/about/' }, false, ['GET /tag/about/']],
    ['a compare cell now measured', 'visual_parity', { compare: '/about/@768' }, {}, true, ['GET /about/', 'compare /about/@768']],
    ['a compare cell still unmeasured', 'visual_parity', { compare: '/about/@768' }, { compare: '/about/@768' }, false, ['GET /about/', 'compare /about/@768']],
    ['one editor page now measured', 'editor', { editor: '/tag/about/' }, {}, true, ['editor /about/']],
    ['one editor page still unmeasured', 'editor', { editor: '/tag/about/' }, { editor: '/tag/about/' }, false, ['editor /about/']],
    ['theme checks now measured', 'theme_checks', { theme: 'no Site Editor' }, {}, true, ['theme']],
    ['theme checks still unmeasured, after their retry', 'theme_checks', { theme: 'no Site Editor' }, { theme: 'no Site Editor' }, false, ['theme', 'theme']],
    ['authoring now measured', 'authoring_parity', { authoring: 'throws' }, { authoring: 'fails' }, true, ['authoring']],
    ['authoring still unmeasured, after its retry', 'authoring_parity', { authoring: 'throws' }, { authoring: 'throws' }, false, ['authoring', 'authoring']],
    ['authoring structurally not applicable', 'authoring_parity', { authoring: 'throws' }, { authoring: 'none' }, true, ['authoring']],
    ['listing now measured, the capture has none', 'listing_new_post', { listing: 'publish failed' }, {}, true, ['listing']],
    ['purchase flow structurally not applicable', 'commerce_scorecard_purchase_flow', { purchase: 'no store' }, {}, true, ['purchase']],
  ]) await t.test(name, async () => {
    const base = full(before);
    const target = base.findings.find((f) => f.measured === false && (f.measurement ?? f.check) === check);
    assert.ok(target, JSON.stringify(base.findings.map((f) => [f.check, f.subject, f.measured])));
    const whole = toolsSiteOutcome(base, full(after), target.signature);
    calls();
    const verdict = await gate(base, target.signature, after);
    assert.deepEqual(calls().sort(), ran);
    assert.equal(verdict.pass, pass, JSON.stringify(verdict));
    // A failed verdict's coverage entry only says whether other routes were
    // measured, which a scoped evaluation does not ask.
    const decided = ({ coverage, ...site }) => pass ? { ...site, coverage } : site;
    assert.deepEqual(decided(verdict.site), decided(whole));
  });
  await t.test('a measured target still gets every check on every route', async () => {
    const base = full({ authoring: 'fails' });
    const target = base.findings.find((f) => f.check === 'authoring_parity' && f.measured !== false);
    calls();
    const everything = (full({}), calls().sort());
    const verdict = await gate(base, target.signature, {}, { unchanged: false });
    assert.deepEqual(calls().sort(), everything);
    assert.deepEqual(verdict.site, { pass: true, check: 'authoring_parity', measured: true });
    for (const probe of ['authoring', 'compare /@390 /@768 /@1440 /about/@390 /about/@768 /about/@1440', 'editor / /about/', 'theme', 'purchase', 'GET /']) assert.ok(everything.includes(probe), probe);
  });
  // The scopes of the other caller, acceptance: its own finding's names the
  // finding and its check, the rest names cells only.
  await t.test('a scope that names a finding runs its check only and counts it as a full evaluation does', () => {
    const whole = full({ authoring: 'fails' }).findings.find((f) => f.check === 'authoring_parity');
    calls();
    const scoped = full({ authoring: 'fails' }, [{ signature: whole.signature, check: 'authoring_parity', cells: whole.occurrences }]);
    assert.deepEqual(calls(), ['authoring']);
    assert.deepEqual(scoped.findings, [whole]);
  });
  await t.test('a scope that names cells only runs every check on them', () => {
    calls();
    full({}, [{ cells: [{ route: '/about/', width: 1440 }] }]);
    const ran = calls();
    for (const probe of ['authoring', 'compare /about/@1440', 'editor /about/', 'theme', 'purchase']) assert.ok(ran.includes(probe), `${probe}: ${ran}`);
    assert.ok(!ran.includes('GET /'), String(ran));
  });
  await t.test('visual scope does not narrow the editor or other checks', () => {
    calls();
    const cells = [{ route: '/about/', width: 768 }, { route: '/about/', width: 1440 }];
    const result = full({}, [{ cells, visualCells: cells.slice(0, 1) }]);
    const ran = calls();
    for (const probe of ['authoring', 'GET /tag/about/', 'compare /about/@768', 'editor /about/', 'theme']) assert.ok(ran.includes(probe), `${probe}: ${ran}`);
    assert.deepEqual(result.visual.map(({ route, width }) => ({ route, width })), cells.slice(0, 1));
  });
  await t.test('a derived page is recorded apart from the routes, with the checks that measured it', () => {
    const url = 'https://pass.example/derived/', at = { route: '/post/derived/', source_route: '/derived/', width: null };
    write('capture/website/derived/index.html', '<!doctype html><title>Page</title><p>Page</p>');
    write('capture/capture-receipt.json', { producer: { name: 'data-liberation', version: '1.0.0' }, discoveryDiagnostics: [{ code: 'route_template_derived', url }],
      routes: ['', 'about/', 'derived/'].map((route) => ({ path: `website/${route}index.html`, url: `https://pass.example/${route}` })) });
    const imported = (...routes) => write('pass/site/wp-content/static-site-importer/run/materialization-receipt.json', { skipped_targets: routes.map(([source, wordpress_route]) => ({ source_path: `website/${source}/index.html`, wordpress_route })) });
    const about = ['about', '/tag/about/'], authored = [{ route: '/derived/', checks: ['source_device_documents', 'authoring_parity', 'content_on_source_platform'] }];
    const held = (state, cells) => { const { routes, derived_routes } = full(state, cells && [{ cells }]); return [routes, derived_routes]; };
    imported(about, ['derived', '/post/derived/']);
    assert.deepEqual(held({ authoring: 'siblings' }), [['/', '/about/'], authored]);
    calls();
    assert.deepEqual(held({ authoring: 'siblings' }, [{ route: '/about/', width: 1440 }, at]), [['/about/'], authored], 'a scope that names it opens it');
    const ran = calls();
    assert.ok(ran.includes('editor /about/'), String(ran));
    const unopened = [{ route: '/derived/', checks: ['source_device_documents'] }];
    assert.deepEqual(held({ authoring: 'siblings' }, [{ route: '/about/', width: 1440 }]), [['/about/'], unopened], 'another scope does not');
    assert.deepEqual(held({ authoring: 'throws' }), [['/', '/about/'], [{ route: '/derived/', checks: ['source_device_documents', 'content_on_source_platform'] }]]);
    imported(about);
    assert.deepEqual(held({ authoring: 'siblings' }), [['/', '/about/'], []], 'the import does not hold it');
  });
});

test('route export coverage measures past discovery-only template omissions', async (t) => {
  const { full, write } = await servedPass(t);
  const source = 'https://pass.example/';
  const [omitted, frozen, lost] = ['recipes/cinnamon', 'recipes/lemon', 'recipes/oat'].map((route) => source + route);
  const routes = ['', 'about/'].map((route) => ({ path: `website/${route}index.html`, url: source + route }));
  write('capture/capture-receipt.json', {
    producer: { name: 'data-liberation', version: '1.0.0' },
    captureOptions: { routeLimit: 'templates', templateClusters: true },
    routes,
    discoveryDiagnostics: [omitted, frozen].map((url) => ({ url, code: 'route_omitted_by_template_sampling' })),
  });
  const cells = [...routes.map(({ url }) => url), frozen].map((sourceUrl) => ({ sourceUrl, viewport: 390 }));
  write('capture/fidelity-reference.json', { scope: { sourceUrls: [...cells.map((c) => c.sourceUrl), omitted, lost], cells }, entries: [] });
  const check = 'capture_route_unexported';
  const scope = [{ check, cells: [{ route: null, width: null }] }];
  const measured = full({ declared: [`${omitted}/`] }, scope);
  assert.deepEqual(measured.coverage.find((entry) => entry.check === check), { check, status: 'measured' });
  assert.ok(!measured.findings.some((finding) => finding.check === check));

  const result = full({ declared: [omitted, frozen, lost, `${omitted}?sort=new`] });
  const budget = result.findings.find((finding) => finding.check === 'capture_routes_omitted');
  assert.equal(budget.severity, 'blocker');
  assert.deepEqual(budget.evidence.routes.map(({ url }) => url), [omitted, frozen]);
  const gap = result.findings.find((finding) => finding.check === check);
  assert.equal(gap.measured, false);
  assert.deepEqual(gap.evidence.routes, [`${omitted}?sort=new`, frozen, lost]);
});

test('tools gate: an evaluation has its own time limit once it holds the lock', async (t) => {
  const { root, tree, evaluate, path } = await gateFixture(t);
  const inputs = { out: path.join(root, 'out') };
  assert.throws(() => evaluate(tree('slow', 'slow', []), inputs, process.env, { lock: path.join(root, 'lock'), seconds: 1 }), /evaluation exceeded 1 seconds/);
  assert.deepEqual(evaluate(tree('quick', 'quick', []), inputs, process.env, { lock: path.join(root, 'lock'), seconds: 30 }).findings, []);
});

// SSI#3604: the loop's measurement runs lib/ too, so a lib/-only head is
// replayed with the candidate's lib/ applied, and nothing else of it.
test('tools gate: a lib/-only head replays with the candidate lib/', async () => {
  const fs = await import('node:fs');
  const os = await import('node:os');
  const path = await import('node:path');
  const { toolsGate } = await import('../gates/tools.mjs');
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'tools-lib-head-'));
  // One checks.mjs in both trees; its findings come from lib/ and includes/.
  const tree = (name, findings, includes) => {
    const loop = path.join(root, name, 'lab', 'import-loop');
    fs.mkdirSync(loop, { recursive: true });
    fs.mkdirSync(path.join(root, name, 'lib'));
    fs.mkdirSync(path.join(root, name, 'includes'));
    fs.writeFileSync(path.join(loop, 'checks.mjs'), `import fs from 'node:fs'; import path from 'node:path';
import { findings } from '../../lib/findings.mjs';
export async function checkImport(inputs) {
  const included = fs.existsSync(new URL('../../includes/findings.json', import.meta.url)) ? JSON.parse(fs.readFileSync(new URL('../../includes/findings.json', import.meta.url), 'utf8')) : [];
  fs.mkdirSync(inputs.out, { recursive: true });
  fs.writeFileSync(path.join(inputs.out, 'findings.json'), JSON.stringify({ findings: [...findings, ...included], coverage: [] }));
}\n`);
    fs.writeFileSync(path.join(root, name, 'lib', 'findings.mjs'), `export const findings = ${JSON.stringify(findings)};\n`);
    fs.writeFileSync(path.join(root, name, 'includes', 'findings.json'), JSON.stringify(includes));
    return path.join(root, name);
  };
  const base = tree('base', [], []);
  fs.mkdirSync(path.join(root, 'capture'));
  fs.writeFileSync(path.join(root, 'capture', 'capture-receipt.json'), '{}');
  const candidate = tree('candidate', [{ check: 'lib_check', signature: 'from-lib', occurrences: [{ route: '/' }] }], [{ check: 'importer', signature: 'from-includes', occurrences: [{ route: '/' }] }]);
  const replay = async (mode, args, evaluate) => {
    const dir = fs.mkdtempSync(path.join(root, 'site-'));
    return { sites: [{ site: 'agency', unmeasured: [], evaluation: await evaluate({ site: 'agency', capture: path.join(root, 'capture'), wp: path.join(dir, 'wp'), url: 'http://localhost', sourceUrl: 'https://agency.example', dir, env: process.env }) }] };
  };
  try {
    const result = await toolsGate({ base, candidate, corpus: root, transformer: root, replay });
    assert.equal(result.pass, true);
    assert.deepEqual(result.corpus[0].newly_measured.map((f) => f.signature), ['from-lib']);
  } finally { fs.rmSync(root, { recursive: true, force: true }); }
});

// SSI#3665: for a measured target, the corpus replay allows the target's change
// in the allowed direction on every corpus site, as the site check does on the
// pass. The pass's own site is in the corpus; any other difference still fails.
for (const [name, corpusAfter, pass, gate = 'measured'] of [
  ['corpus target removed', [other], true],
  ['corpus target with fewer occurrences', [{ ...wrong, occurrences: [wrong.occurrences[1]] }, other], true],
  ['corpus target with a smaller count', [{ ...wrong, occurrences: [{ ...wrong.occurrences[0], evidence: { count: 1 } }, wrong.occurrences[1]] }, other], true],
  ['corpus target unchanged', [wrong, other], true],
  ['corpus target grows', [{ ...wrong, occurrences: [...wrong.occurrences, { route: '/', width: 1280 }] }, other], false],
  ['corpus target turned unmeasured', [{ ...wrong, measured: false }, other], false],
  ['corpus target removed and another finding removed', [], false],
  ['corpus target removed with a new finding', [other, over], false],
  ['corpus target unchanged and another finding changed', [wrong, { ...other, occurrences: [] }], false],
  // SSI#3671: corpus-pr.mjs passes a tools head's linked target to a
  // corpus-only gate (no findings); the same rule applies on every corpus site.
  ['corpus-only gate with a target: target removed', [other], true, 'corpus'],
  ['corpus-only gate with a target: target with fewer occurrences', [{ ...wrong, occurrences: [wrong.occurrences[1]] }, other], true, 'corpus'],
  ['corpus-only gate with a target: target with a smaller count', [{ ...wrong, occurrences: [{ ...wrong.occurrences[0], evidence: { count: 1 } }, wrong.occurrences[1]] }, other], true, 'corpus'],
  ['corpus-only gate with a target: target unchanged', [wrong, other], true, 'corpus'],
  ['corpus-only gate with a target: target grows', [{ ...wrong, occurrences: [...wrong.occurrences, { route: '/', width: 1280 }] }, other], false, 'corpus'],
  ['corpus-only gate with a target: target turned unmeasured', [{ ...wrong, measured: false }, other], false, 'corpus'],
  ['corpus-only gate with a target: target removed and another finding removed', [], false, 'corpus'],
  ['corpus-only gate with a target: target removed with a new finding', [other, over], false, 'corpus'],
  ['corpus-only gate with a target: another finding changed', [wrong, { ...other, occurrences: [] }], false, 'corpus'],
  ['corpus-only gate with two targets: both removed', [], true, 'both'],
  ['corpus-only gate with two targets: a new finding', [over], false, 'both'],
  ['corpus-only gate without a target: target removed is a difference', [other], false, 'none'],
  ['corpus-only gate without a target: target with fewer occurrences is a difference', [{ ...wrong, occurrences: [wrong.occurrences[1]] }, other], false, 'none'],
]) test(`tools gate, measured target: ${name}`, async () => {
  const fs = await import('node:fs');
  const os = await import('node:os');
  const path = await import('node:path');
  const { toolsGate } = await import('../gates/tools.mjs');
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'tools-measured-target-'));
  const passUrl = 'https://pass.example', corpusUrl = 'https://corpus.example';
  // Each tree reports findings by the source URL it evaluates: the pass (site
  // check) or the corpus site (replay).
  const tree = (name, byUrl) => {
    const dir = path.join(root, name, 'lab', 'import-loop');
    fs.mkdirSync(dir, { recursive: true });
    fs.writeFileSync(path.join(dir, 'checks.mjs'), `import fs from 'node:fs'; import path from 'node:path';
export async function checkImport(inputs) {
  fs.mkdirSync(inputs.out, { recursive: true });
  fs.writeFileSync(path.join(inputs.out, 'findings.json'), JSON.stringify({ findings: ${JSON.stringify(byUrl)}[inputs.url], coverage: [{ check: '${over.check}', status: 'measured' }] }));
}\n`);
    return path.join(root, name);
  };
  const base = tree('base', { [passUrl]: [wrong, other], [corpusUrl]: [wrong, other] });
  const candidate = tree('candidate', { [passUrl]: [other], [corpusUrl]: corpusAfter });
  fs.mkdirSync(path.join(root, 'pass-site'));
  fs.mkdirSync(path.join(root, 'capture'));
  fs.writeFileSync(path.join(root, 'capture', 'capture-receipt.json'), '{}');
  const findings = path.join(root, 'findings.json');
  fs.writeFileSync(findings, JSON.stringify({ site: path.join(root, 'pass-site'), url: passUrl, wp_url: 'http://localhost', findings: [wrong, other], coverage: [{ check: over.check, status: 'measured' }] }));
  const replay = async (mode, args, evaluate) => {
    const dir = fs.mkdtempSync(path.join(root, 'site-'));
    return { sites: [{ site: 'example', unmeasured: [], evaluation: await evaluate({ site: 'example', capture: path.join(root, 'capture'), wp: path.join(dir, 'wp'), url: 'http://localhost', sourceUrl: corpusUrl, dir, env: process.env }) }] };
  };
  try {
    const site = gate === 'measured' ? { findings, capture: path.join(root, 'capture'), out: path.join(root, 'site-check') } : {};
    const target = gate === 'none' ? {} : gate === 'measured' ? { signature: wrong.signature } : { targets: gate === 'both' ? [wrong.signature, other.signature] : [wrong.signature] };
    const result = await toolsGate({ base, candidate, corpus: root, transformer: root, replay, ...target, ...site });
    if (gate === 'measured') assert.deepEqual(result.site, { pass: true, check: wrong.check, measured: true });
    assert.equal(result.pass, pass, JSON.stringify(result));
  } finally { fs.rmSync(root, { recursive: true, force: true }); }
});

// SSI#3671: a tools head's corpus target is the `Loop signature` of the issue
// it closes or links, read only from a trusted author's issue.
test('tools target: the signature of a trusted closed or linked issue', async () => {
  const { toolsTargetSignatures } = await import('../lib.mjs');
  const github = 'Automattic/static-site-importer', url = (n) => `https://github.com/${github}/issues/${n}`;
  const issue = (login, sig) => ({ author: { login }, body: `## Finding\n\nLoop signature: \`${sig}\`\n\n---\nFiled by the loop.` });
  const issues = {
    [url(3646)]: issue('bot', 'ccda24eed3e8'),
    [url(3647)]: issue('mallory', 'a1b2c3d4e5f6'),
    [url(3648)]: issue('bot', 'a1b2c3d4e5f6'),
    [url(3650)]: issue('bot', 'ccda24eed3e8`\nLoop signature: `a1b2c3d4e5f6'),
    [url(3649)]: { author: { login: 'bot' }, body: 'No loop finding here.' },
  };
  const run = (...argv) => {
    assert.deepEqual([argv[0], argv[1], argv[3], argv[4]], ['issue', 'view', '--json', 'body,author']);
    if (!issues[argv[2]]) throw new Error('not an issue');
    return JSON.stringify(issues[argv[2]]);
  };
  const closes = (n) => ({ closingIssuesReferences: [{ url: url(n) }] });
  for (const [name, pr, expected] of [
    ['closed issue', { body: 'Fixes the check.', ...closes(3646) }, ['ccda24eed3e8']],
    ['closed issue by repository reference', { closingIssuesReferences: [{ number: 3646, repository: { owner: { login: 'Automattic' }, name: 'static-site-importer' } }] }, ['ccda24eed3e8']],
    ['linked issue URL', { body: `For ${url(3646)}.` }, ['ccda24eed3e8']],
    ['linked #N', { body: 'Repairs #3646.' }, ['ccda24eed3e8']],
    ['closed and linked naming one signature', { body: `See ${url(3646)}.`, ...closes(3646) }, ['ccda24eed3e8']],
    ['untrusted issue author', { ...closes(3647) }, []],
    ['issue without a signature', { ...closes(3649) }, []],
    ['one issue naming two signatures', { ...closes(3650) }, ['a1b2c3d4e5f6', 'ccda24eed3e8']],
    ['closed issue over a background link', { body: 'Since #3648.', ...closes(3646) }, ['ccda24eed3e8']],
    ['two linked issues naming different signatures', { body: 'For #3646 and #3648.' }, []],
    ['two closed issues naming different signatures', { closingIssuesReferences: [{ url: url(3646) }, { url: url(3648) }] }, []],
    ['#N that is not an issue', { body: 'After #9999.' }, []],
    ['issue URL on another repository', { body: 'https://github.com/Automattic/blocks-engine/issues/3646' }, []],
    ['no linked issue', { body: 'Tidies the loop.' }, []],
  ]) assert.deepEqual(toolsTargetSignatures(pr, github, ['bot'], run), expected, name);
});

// Trunk's newer commits are not the candidate's (issue 4267): only its own change
// goes on the measured commit. The clone's origin/main stays at the measured
// commit, as in a clone nobody fetched since. The release archive export-ignores
// lab/, and every row also writes the lab/ and lib/ tools paths.
test('merge-onto puts only the own change of a candidate on the measured commit', async (t) => {
  const fs = await import('node:fs');
  const os = await import('node:os');
  const path = await import('node:path');
  const { execFileSync, spawnSync } = await import('node:child_process');
  const { TOOLS_PATHS } = await import('../tools-paths.mjs');
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'tools-merge-onto-'));
  t.after(() => fs.rmSync(root, { recursive: true, force: true }));
  const origin = path.join(root, 'origin'), clone = path.join(root, 'clone');
  const run = (dir, ...a) => execFileSync('git', ['-C', dir, '-c', 'user.name=t', '-c', 'user.email=t@t', ...a], { encoding: 'utf8' }).trim();
  const git = (...a) => run(origin, ...a);
  const commit = (files) => {
    for (const [file, text] of Object.entries(files)) {
      fs.mkdirSync(path.dirname(path.join(origin, file)), { recursive: true });
      fs.writeFileSync(path.join(origin, file), text);
    }
    git('add', '-A'); git('commit', '-q', '-m', Object.keys(files).join(' '));
    return git('rev-parse', 'HEAD');
  };
  const own = 'lab/import-loop/checks.mjs', shared = 'lib/shared.php', newer = 'lib/newer.php';
  const branch = (name, from) => git('checkout', '-q', '-b', name, from);
  fs.mkdirSync(origin);
  git('init', '-q', '-b', 'main');
  const measured = commit({ '.gitattributes': '/lab export-ignore\n', [own]: 'base\n', [shared]: 'base\n', 'includes/rest.php': 'base\n' });
  execFileSync('git', ['clone', '-q', origin, clone]);
  commit({ [newer]: 'trunk\n', 'trunk.test.ts': 'trunk\n' });
  const tip = commit({ [shared]: 'trunk\n' });
  branch('old', measured);
  const old = commit({ [own]: 'own\n' });
  branch('fresh', tip);
  const fresh = commit({ [own]: 'own\n', 'candidate.test.ts': 'own\n' });
  branch('merged', old);
  git('merge', '-q', '--no-edit', 'main');
  const merged = commit({ 'lab/import-loop/more.mjs': 'own\n' });
  branch('dependent', tip);
  const dependent = commit({ [newer]: 'own\n' });
  branch('conflicting', measured);
  const conflicting = commit({ [shared]: 'own\n' });
  run(clone, 'fetch', '-q', 'origin', 'old', 'fresh', 'merged', 'dependent', 'conflicting');
  assert.equal(run(clone, 'rev-parse', 'origin/main'), measured);
  const untouched = { [own]: 'own\n', [shared]: 'base\n', [newer]: null };
  const whole = { [own]: 'own\n', [shared]: 'trunk\n', [newer]: 'trunk\n' };
  for (const [name, { onto = measured, rev, files = {}, status = 0, log = /^$/, before = () => {}, trunk = 'main' }] of Object.entries({
    'newer trunk commits are left out': { rev: fresh, files: untouched },
    'a candidate that merged trunk in': { rev: merged, files: { ...untouched, 'lab/import-loop/more.mjs': 'own\n' } },
    'no trunk commit newer than the measured one': { rev: old, files: untouched },
    'a candidate older than the measured commit': { onto: tip, rev: old, files: whole },
    'the measured commit itself needs no trunk': { rev: measured, files: { ...untouched, [own]: 'base\n' }, trunk: '' },
    'an own change that needs a newer trunk commit': { rev: dependent, files: { [own]: 'base\n', [shared]: 'trunk\n', [newer]: 'own\n' }, log: /^merge-onto: .*does not apply to \w{8} alone; merged whole, with 2 newer trunk commit\(s\) up to \w{8}\n$/ },
    'a commit that is on trunk': { rev: tip, files: { ...whole, [own]: 'base\n' }, log: /^merge-onto: .*already on trunk; merged whole, with 2 newer trunk commit/ },
    'a real conflict': { onto: tip, rev: conflicting, status: 3, log: /^import_failed: head conflicts with \w{8} in lib\/shared\.php: / },
    'no trunk branch named': { rev: fresh, status: 1, log: /needs the trunk branch name/, trunk: '' },
    'no trunk ref anywhere': { rev: fresh, status: 1, log: /cannot find trunk/, trunk: 'missing' },
    // Last: these rows change the clone.
    'an unreadable origin falls back to the local trunk ref and says so': { rev: fresh, files: untouched, log: /merge-onto: cannot read main from origin; using the local origin\/main at \w{8}/, before: () => { run(clone, 'fetch', '-q', 'origin', 'main:refs/remotes/origin/main'); run(clone, 'remote', 'set-url', 'origin', path.join(root, 'gone')); } },
  })) await t.test(name, () => {
    before();
    const out = path.join(root, name.replaceAll(' ', '-'));
    const result = spawnSync('bash', [new URL('../gates/merge-onto.sh', import.meta.url).pathname, clone, onto, rev, out, ...TOOLS_PATHS], { encoding: 'utf8', env: { ...process.env, IMPORT_LOOP_TRUNK_BRANCH: trunk, IMPORT_LOOP_OWN_TESTS_FILE: `${out}-own-tests` } });
    assert.equal(result.status, status, result.stderr);
    if (status === 0) assert.equal(fs.readFileSync(`${out}-own-tests`, 'utf8'), rev === fresh ? 'candidate.test.ts\0' : '');
    assert.match(result.stderr, log);
    assert.equal(result.stdout, '', 'callers parse their own stdout');
    for (const [file, text] of Object.entries(files)) assert.equal(fs.existsSync(path.join(out, file)) ? fs.readFileSync(path.join(out, file), 'utf8') : null, text, file);
    assert.equal(fs.existsSync(path.join(out, 'includes')), false);
  });
});

// Triage's merged tools pull requests (toolsPulls) and the supervisor's
// "loop tools changed" trigger read the same tools paths.
test('loop tools paths: one definition for every consumer', async () => {
  const { isToolsPath } = await import('../tools-paths.mjs');
  for (const [file, tools] of [
    ['lab/import-loop/checks.mjs', true],
    ['lib/authoring-parity-runtime.php', true],
    ['lib', true],
    ['library/x.mjs', false],
    ['lab/elsewhere.mjs', false],
    ['tools/authoring-parity.test.mjs', false],
    ['includes/rest.php', false],
  ]) assert.equal(isToolsPath(file), tools, file);
});

// The scope check counts only the candidate's own changes: importer commits
// that landed upstream between the pass's tools pin and the Cook base are not
// the candidate's (issue 3652).
test('tools scope: upstream commits after the pin are not candidate changes', async () => {
  const fs = await import('node:fs');
  const os = await import('node:os');
  const path = await import('node:path');
  const { execFileSync } = await import('node:child_process');
  const { verifyToolsScope } = await import('../gates/tools.mjs');
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'tools-scope-'));
  const git = (dir, ...a) => execFileSync('git', ['-C', dir, '-c', 'user.name=t', '-c', 'user.email=t@t', ...a], { encoding: 'utf8' }).trim();
  const write = (dir, file, text) => { fs.mkdirSync(path.dirname(path.join(dir, file)), { recursive: true }); fs.writeFileSync(path.join(dir, file), text); };
  const upstream = path.join(root, 'upstream');
  const pin = path.join(root, 'pin');
  const cook = path.join(root, 'cook');
  try {
    fs.mkdirSync(upstream);
    git(upstream, 'init', '-q', '-b', 'main');
    write(upstream, 'lab/import-loop/checks.mjs', 'a\n');
    write(upstream, 'includes/rest.php', 'a\n');
    git(upstream, 'add', '-A'); git(upstream, 'commit', '-q', '-m', 'A');
    // The pass pins its tools at A.
    execFileSync('git', ['clone', '-q', upstream, pin]);
    // Importer commit B lands upstream after the pin.
    write(upstream, 'includes/rest.php', 'b\n');
    write(upstream, 'tests/smoke-b.php', 'b\n');
    git(upstream, 'add', '-A'); git(upstream, 'commit', '-q', '-m', 'B');
    // The Cook worktree starts from B and changes only the loop tools.
    execFileSync('git', ['clone', '-q', upstream, cook]);
    write(cook, 'lab/import-loop/checks.mjs', 'candidate\n');
    write(cook, 'lab/import-loop/new-check.mjs', 'candidate\n');
    assert.doesNotThrow(() => verifyToolsScope(cook, pin));
    // Committed on a candidate branch, the same change still passes.
    git(cook, 'checkout', '-q', '-b', 'candidate'); git(cook, 'add', '-A'); git(cook, 'commit', '-q', '-m', 'candidate');
    assert.doesNotThrow(() => verifyToolsScope(cook, pin));
    // An empty candidate passes too.
    const empty = path.join(root, 'empty');
    execFileSync('git', ['clone', '-q', upstream, empty]);
    assert.doesNotThrow(() => verifyToolsScope(empty, pin));
    // The candidate also changing importer code fails, tracked or untracked.
    write(cook, 'includes/rest.php', 'candidate\n');
    assert.throws(() => verifyToolsScope(cook, pin), /outside the loop tools.*includes\/rest\.php/);
    git(cook, 'checkout', '-q', '--', 'includes/rest.php');
    write(cook, 'includes/new.php', 'candidate\n');
    assert.throws(() => verifyToolsScope(cook, pin), /outside the loop tools.*includes\/new\.php/);
  } finally { fs.rmSync(root, { recursive: true, force: true }); }
});

test('tools gate: a corpus site with chosen routes is evaluated on those routes, and other routes are another base evaluation', async (t) => {
  const { root, tree, corpus, transformer, replay, toolsGate, path, fs } = await gateFixture(t);
  const scopes = path.join(root, 'scopes.log');
  const base = tree('base', 'base', []), checks = path.join(base, 'lab', 'import-loop', 'checks.mjs');
  fs.appendFileSync(checks, `const plain = checkImport; export { scoped as checkImport };
async function scoped(inputs) { fs.appendFileSync(${JSON.stringify(scopes)}, JSON.stringify(inputs['check-scope'] ?? null) + '\\n'); return plain(inputs); }\n`);
  fs.writeFileSync(checks, fs.readFileSync(checks, 'utf8').replace('export async function checkImport', 'async function checkImport'));
  const gate = async (routes) => {
    await toolsGate({ base, candidate: base, corpus, transformer, replay: (mode, args, evaluate) => replay(mode, args, (site) => evaluate({ ...site, routes })) });
    const lines = fs.readFileSync(scopes, 'utf8').trim().split('\n').map((line) => JSON.parse(line));
    fs.rmSync(scopes);
    return lines.map((scope) => scope && scope[0].cells.map((cell) => `${cell.route}@${cell.width}`));
  };
  const cells = (route) => [390, 768, 1440].map((width) => `${route}@${width}`);
  assert.deepEqual(await gate(['/about/']), [cells('/about/'), cells('/about/')]);
  assert.deepEqual(await gate(['/about/']), [cells('/about/')], 'the base evaluation is shared');
  assert.deepEqual(await gate(['/']), [cells('/'), cells('/')]);
  assert.deepEqual(await gate(undefined), [null, null]);
});
