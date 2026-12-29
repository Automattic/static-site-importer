// SSI#3721: corpus-pr and the tools gate share one flake rule (flake.mjs). A
// difference that flips between runs, or that the base (trunk) shows too, is
// not a regression; one the candidate repeats while the base stays steady is.
import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import test from 'node:test';
import { splitFlaky } from '../flake.mjs';
import { recheckRegressions } from '../corpus-check.mjs';
import { compareToolsCorpus, recheckToolsSite, toolsGate, toolsSiteOutcome } from '../gates/tools.mjs';

// A measured target the candidate removes, and the visual_parity motion
// finding that appears in some evaluations of one import and not others.
const target = { check: 'authoring_parity', signature: 'ccda24eed3e8', occurrences: [{ route: '/accessibility/', width: 1280 }] };
const motion = { check: 'visual_parity', signature: 'bef4614d433d', occurrences: [{ route: '/about/', width: 1280 }] };
const fresh = { check: 'theme_css_weight', signature: 'a1b2c3d4e5f6', occurrences: [{ route: '/' }] };
// The base measures this check even when it reports no finding for it.
const coverage = [{ check: fresh.check, status: 'measured' }];
const evaluation = (findings = []) => ({ findings, coverage });
const removedMotion = `visual_parity: changed or removed measured finding ${motion.signature}`;
const newFresh = `theme_css_weight: new finding ${fresh.signature} without a base measurement gap`;

// The rule itself, as both consumers call it.
for (const [name, differences, samples, expected] of [
  ['candidate rerun drops it: flaky', ['a'], { repeated: [], onBase: [] }, { regressed: [], flaky: ['a'], preexisting: [] }],
  ['candidate repeats it, base steady: regression', ['a'], { repeated: ['a'], onBase: [] }, { regressed: ['a'], flaky: [], preexisting: [] }],
  ['candidate repeats it, base shows it too: pre-existing', ['a'], { repeated: ['a'], onBase: ['a'] }, { regressed: [], flaky: [], preexisting: ['a'] }],
  ['candidate repeats it, but it flips between base runs: flaky', ['a'], { repeated: ['a'], flipping: ['a'] }, { regressed: [], flaky: ['a'], preexisting: [] }],
  ['predicates work as sets', ['a', 'b'], { repeated: (d) => d === 'b', onBase: new Set() }, { regressed: ['b'], flaky: ['a'], preexisting: [] }],
]) test(`flake rule: ${name}`, () => assert.deepEqual(splitFlaky(differences, samples), expected));

// corpus-pr's product check reads the same rule per regressed cell.
test('flake rule: corpus-pr recheckRegressions uses it per site', () => {
  const first = [{ site: 'sdnunca', cells: ['/@390', '/about/@1280', 'page_bytes_max_route'] }];
  assert.deepEqual(recheckRegressions(first, [{ site: 'sdnunca', cells: ['/about/@1280', 'page_bytes_max_route'] }], [{ site: 'sdnunca', cells: ['/about/@1280'] }]), {
    regressed: [{ site: 'sdnunca', cells: ['page_bytes_max_route'] }],
    flaky: [{ site: 'sdnunca', cells: ['/@390'] }],
    preexisting: [{ site: 'sdnunca', cells: ['/about/@1280'] }],
  });
});

// The tools gate's site check for a measured target: the pass had the motion
// finding; the candidate removed the target, and the motion finding differs.
const pass = evaluation([target, motion]);
for (const [name, after, again, afterAgain, expected] of [
  ['non-target finding flips on the candidate rerun', evaluation(), evaluation([target, motion]), evaluation([motion]), { pass: true, flaky: [removedMotion] }],
  ['non-target finding flips between base runs', evaluation(), evaluation([target]), evaluation(), { pass: true, flaky: [removedMotion] }],
  ['repeated finding from a known measurement while the base stays steady', evaluation([motion, fresh]), evaluation([target, motion]), evaluation([motion, fresh]), { pass: false, differences: [newFresh] }],
  ['repeated finding from a known measurement beside one that flips between base runs', evaluation([fresh]), evaluation([target]), evaluation([fresh]), { pass: false, differences: [newFresh], flaky: [removedMotion] }],
]) test(`flake rule, tools site: ${name}`, () => {
  const first = toolsSiteOutcome(pass, after, target.signature);
  assert.equal(first.pass, false, 'one sample alone fails the site');
  const site = recheckToolsSite(first, { before: pass, again, after, afterAgain });
  assert.equal(site.pass, expected.pass, JSON.stringify(site));
  assert.deepEqual(site.differences, expected.differences);
  assert.deepEqual(site.flaky, expected.flaky);
});

// Through toolsGate: the candidate's checkImport reports the motion finding on
// alternate evaluations, so the site check takes a second sample and passes.
test('flake rule, tools gate: a run-to-run finding on the pass does not fail the site check', async () => {
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'tools-flake-'));
  const counter = path.join(root, 'count');
  const tree = (name, runs) => {
    const dir = path.join(root, name, 'lab', 'import-loop');
    fs.mkdirSync(dir, { recursive: true });
    fs.writeFileSync(path.join(dir, 'checks.mjs'), `import fs from 'node:fs'; import path from 'node:path';
export async function checkImport(inputs) {
  const file = ${JSON.stringify(counter)} + '.${name}';
  const n = fs.existsSync(file) ? Number(fs.readFileSync(file, 'utf8')) : 0;
  fs.writeFileSync(file, String(n + 1));
  const runs = ${JSON.stringify(runs)};
  fs.mkdirSync(inputs.out, { recursive: true });
  fs.writeFileSync(path.join(inputs.out, 'findings.json'), JSON.stringify({ findings: runs[n % runs.length], coverage: ${JSON.stringify(coverage)} }));
}\n`);
    return path.join(root, name);
  };
  const base = tree('base', [[target, motion], [target]]);
  const candidate = tree('candidate', [[], [motion]]);
  fs.mkdirSync(path.join(root, 'pass-site'));
  fs.mkdirSync(path.join(root, 'capture'));
  const findings = path.join(root, 'findings.json');
  fs.writeFileSync(findings, JSON.stringify({ site: path.join(root, 'pass-site'), url: 'https://sdnunca.example', wp_url: 'http://localhost', ...pass }));
  try {
    const result = await toolsGate({ base, candidate, corpus: root, transformer: root, replay: async () => ({ sites: [] }), findings, signature: target.signature, capture: path.join(root, 'capture'), out: path.join(root, 'site-check') });
    assert.equal(result.site.pass, true, JSON.stringify(result.site));
    assert.deepEqual(result.site.flaky, [removedMotion]);
    assert.deepEqual(compareToolsCorpus(pass, evaluation([target])), [removedMotion]);
  } finally { fs.rmSync(root, { recursive: true, force: true }); }
});
