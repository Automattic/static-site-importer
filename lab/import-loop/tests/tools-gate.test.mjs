import assert from 'node:assert/strict';
import test from 'node:test';
import { unmeasuredFindings } from '../progress.mjs';
import { purchaseFlow } from '../commerce.mjs';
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
  ['measured target removed with a new finding', wrong, evaluation([wrong]), evaluation([other]), false],
  ['measured target removed with measured coverage lost', wrong, evaluation([wrong], [measuredCoverage]), evaluation(), false],
  ['measured target turned unmeasured', wrong, evaluation([wrong]), evaluation([{ ...wrong, measured: false }]), false],
  ['measured target replaced by not-applicable coverage', wrong, evaluation([wrong]), evaluation([], [na]), false],
  ['target missing from the pass', wrong, evaluation([other]), evaluation([other]), false],
]) test(`tools site, measured target: ${name}`, () => {
  const outcome = toolsSiteOutcome(base, candidate, target.signature);
  assert.equal(outcome.pass, pass, JSON.stringify(outcome));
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
  const candidate = tree('candidate', [{ check: 'lib_check', signature: 'from-lib', occurrences: [{ route: '/' }] }], [{ check: 'importer', signature: 'from-includes', occurrences: [{ route: '/' }] }]);
  const replay = async (mode, args, evaluate) => {
    const dir = fs.mkdtempSync(path.join(root, 'site-'));
    return { sites: [{ site: 'agency', unmeasured: [], evaluation: await evaluate({ site: 'agency', capture: path.join(root, 'capture'), wp: path.join(dir, 'wp'), url: 'http://localhost', sourceUrl: 'https://agency.example', dir, env: process.env }) }] };
  };
  try {
    const result = await toolsGate({ base, candidate, corpus: root, transformer: root, replay });
    assert.deepEqual(result.corpus[0].differences, ['lib_check: new finding from-lib without a base measurement gap']);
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
  const passUrl = 'https://sdnunca.example', corpusUrl = 'https://sdnunca.example/corpus';
  // Each tree reports findings by the source URL it evaluates: the pass (site
  // check) or the corpus site (replay).
  const tree = (name, byUrl) => {
    const dir = path.join(root, name, 'lab', 'import-loop');
    fs.mkdirSync(dir, { recursive: true });
    fs.writeFileSync(path.join(dir, 'checks.mjs'), `import fs from 'node:fs'; import path from 'node:path';
export async function checkImport(inputs) {
  fs.mkdirSync(inputs.out, { recursive: true });
  fs.writeFileSync(path.join(inputs.out, 'findings.json'), JSON.stringify({ findings: ${JSON.stringify(byUrl)}[inputs.url], coverage: [] }));
}\n`);
    return path.join(root, name);
  };
  const base = tree('base', { [passUrl]: [wrong, other], [corpusUrl]: [wrong, other] });
  const candidate = tree('candidate', { [passUrl]: [other], [corpusUrl]: corpusAfter });
  fs.mkdirSync(path.join(root, 'pass-site'));
  fs.mkdirSync(path.join(root, 'capture'));
  const findings = path.join(root, 'findings.json');
  fs.writeFileSync(findings, JSON.stringify({ site: path.join(root, 'pass-site'), url: passUrl, wp_url: 'http://localhost', findings: [wrong, other], coverage: [] }));
  const replay = async (mode, args, evaluate) => {
    const dir = fs.mkdtempSync(path.join(root, 'site-'));
    return { sites: [{ site: 'sdnunca', unmeasured: [], evaluation: await evaluate({ site: 'sdnunca', capture: path.join(root, 'capture'), wp: path.join(dir, 'wp'), url: 'http://localhost', sourceUrl: corpusUrl, dir, env: process.env }) }] };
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

// The release archive export-ignores lab/: merging a tools head writes every
// tools path, lab/import-loop and lib/, from the merged tree.
test('merge-onto writes every loop tools path of a merged head', async () => {
  const fs = await import('node:fs');
  const os = await import('node:os');
  const path = await import('node:path');
  const { execFileSync } = await import('node:child_process');
  const { TOOLS_PATHS } = await import('../tools-paths.mjs');
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'tools-merge-onto-'));
  const repo = path.join(root, 'repo');
  const git = (...a) => execFileSync('git', ['-C', repo, '-c', 'user.name=t', '-c', 'user.email=t@t', ...a], { encoding: 'utf8' }).trim();
  const write = (file, text) => { fs.mkdirSync(path.dirname(path.join(repo, file)), { recursive: true }); fs.writeFileSync(path.join(repo, file), text); };
  try {
    fs.mkdirSync(repo);
    git('init', '-q', '-b', 'main');
    write('.gitattributes', '/lab export-ignore\n');
    write('lab/import-loop/checks.mjs', 'base\n');
    write('lib/authoring-parity-runtime.php', 'base\n');
    write('includes/rest.php', 'base\n');
    git('add', '-A'); git('commit', '-q', '-m', 'base');
    const onto = git('rev-parse', 'HEAD');
    write('lib/authoring-parity-runtime.php', 'head\n');
    git('commit', '-q', '-am', 'head');
    const head = git('rev-parse', 'HEAD');
    const out = path.join(root, 'out');
    execFileSync('bash', [new URL('../gates/merge-onto.sh', import.meta.url).pathname, repo, onto, head, out, ...TOOLS_PATHS]);
    assert.equal(fs.readFileSync(path.join(out, 'lab/import-loop/checks.mjs'), 'utf8'), 'base\n');
    assert.equal(fs.readFileSync(path.join(out, 'lib/authoring-parity-runtime.php'), 'utf8'), 'head\n');
    assert.equal(fs.existsSync(path.join(out, 'includes')), false);
  } finally { fs.rmSync(root, { recursive: true, force: true }); }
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
