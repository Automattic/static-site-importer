import test from 'node:test';
import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { acceptanceVerdict } from '../acceptance.mjs';
import { compareToolsCorpus, measuredTargetDifferences } from '../gates/tools.mjs';
import { compareImports, improvedSignatures, occurrences, progressSummary } from '../progress.mjs';
import { FINDINGS_SCHEMA, WRAPPER_CHECK, WRAPPER_MEASUREMENT, WRAPPER_SUBJECT } from '../wrapper-check.mjs';
const finding = (signature, count, route = '/') => ({ signature, severity: 'blocker', occurrences: [{ route, width: 1440, evidence: { count } }] });
const visual = [{ route: '/', width: 1440, verified: true, scores: [{ state: 'baseline', failures: [] }] }];
const result = (...findings) => ({ findings, visual });
test('saved wrapper verdicts in the retired unit cannot prove a fix or a regression', () => {
  const cells = [{ route: '/', width: 1440 }];
  const state = (signature, subject, measurement, measure, schema) => ({
    ...result({ signature, severity: 'blocker', check: WRAPPER_CHECK, subject, measurement, occurrences: [{ ...cells[0], evidence: { measure } }] }),
    routes: ['/'], coverage: [...new Set(['editor', measurement])].map((check) => ({ check, status: 'measured' })), schema,
  });
  const before = state('old', 'block_wrappers', 'editor', { value: 2, limit: 1.1 });
  const after = state('new', WRAPPER_SUBJECT, WRAPPER_MEASUREMENT, { value: 0.2, limit: 0.1 }, FINDINGS_SCHEMA);
  const progress = compareImports(before, after, 'old');
  assert.equal(progress.pass, false);
  assert.deepEqual(progress.blockers.removed, []);
  assert.deepEqual(progress.blockers.regressed, []);
  assert.deepEqual(progress.blockers.newly_measured, [{ signature: 'new', count: 1 }]);
  const verdict = acceptanceVerdict(before, after, after, 'old', { cells, finding_cells: cells });
  assert.equal(verdict.pass, false);
  assert.equal(verdict.own_proved, false);
  assert.equal(verdict.own_site.delta, null);
  assert.deepEqual(compareToolsCorpus(before, after), []);
  assert.equal(measuredTargetDifferences(before, after, 'old').changed, false);
  const reduced = state('new', WRAPPER_SUBJECT, WRAPPER_MEASUREMENT, { value: 0.16, limit: 0.1 }, FINDINGS_SCHEMA);
  assert.equal(compareImports(after, reduced, 'new').pass, true);
});
test('unchanged captured-dialog cannot pass (5104 failure class)', () => {
  const v = compareImports(result(finding('dialog', 7)), result(finding('dialog', 7)), 'dialog');
  assert.equal(v.pass, false);
  assert.deepEqual(v.blockers.unchanged, [{ signature: 'dialog', before: 7, after: 7, delta: 0 }]);
});
test('partial 7 to 5 counts as progress, not disappearance', () => {
  const v = compareImports(result(finding('image', 7)), result(finding('image', 5)), 'image');
  assert.equal(v.pass, true);
  assert.deepEqual(v.own, { before: 7, after: 5 });
});
test('a reduction of less than a fifth is listed as removed but is no improvement, and any growth regresses', () => {
  for (const [before, after, list, improved] of [[1104, 1101, 'removed', false], [10, 8, 'removed', true], [1, 0, 'removed', true], [1101, 1104, 'regressed', false]]) {
    const v = compareImports(result(finding('a', before)), result(...(after ? [finding('a', after)] : [])), 'a');
    assert.deepEqual([v.blockers[list].map((f) => f.signature), v.pass, improvedSignatures(v.blockers)], [['a'], improved, improved ? ['a'] : []], `${before} -> ${after}`);
  }
});
test('product acceptance cannot treat an unmeasured finding as fixed', () => {
  const own = finding('a', 7);
  const gap = { ...finding('new-check', 1), check: 'new_check', measured: false };
  for (const [before, after] of [[result(own, gap), result()], [result(own), result(gap)]]) {
    assert.equal(compareImports(before, after, 'a').pass, false);
  }
});
test('improvement outside own cells does not pass', () => {
  assert.equal(compareImports(result(finding('a', 7)), result(finding('a', 5)), 'a', [{ route: '/other/' }]).pass, false);
});
test('another blocker appearing or growing fails', () => {
  for (const count of [0, 2]) assert.equal(compareImports(result(finding('a', 7), finding('b', count)), result(finding('a', 5), finding('b', count + 1)), 'a').pass, false);
});
test('unmeasured or regressed visual cell fails closed', () => {
  for (const next of [[], [{ ...visual[0], verified: false }], [{ ...visual[0], scores: [{ state: 'baseline', failures: ['lost image'] }] }]]) {
    assert.equal(compareImports(result(finding('a', 7)), { findings: [finding('a', 5)], visual: next }, 'a').pass, false);
  }
});
test('a visual cell regresses when a failure class appears or grows, not when its numbers change', () => {
  const cell = (...failures) => [{ ...visual[0], scores: [{ state: 'baseline', failures }] }];
  const was = cell('text 3173 chars !== source 3175', 'text position differs for 86 matched text run(s)');
  for (const [now, regressed] of [
    [cell('text 3176 chars !== source 3165', 'text position differs for 3 matched text run(s)'), false],
    [cell('text 3176 chars !== source 3165', 'text position differs for 3 matched text run(s)', 'page height 9365px !== source 10264px (Δ-899)'), true],
    [cell('text 3176 chars !== source 3165', 'text 12 chars !== source 40', 'text position differs for 3 matched text run(s)'), true],
  ]) assert.equal(compareImports({ findings: [finding('a', 7)], visual: was }, { findings: [finding('a', 5)], visual: now }, 'a').pass, !regressed);
});
test('a cell unmeasured on both sides is reported, not a regression; nothing measured fails', () => {
  const blind = { route: '/about/', width: 1440, verified: false, scores: [] };
  const v = compareImports({ findings: [finding('a', 7)], visual: [...visual, blind] }, { findings: [finding('a', 5)], visual: [...visual, blind] }, 'a');
  assert.deepEqual([v.pass, v.visual_regressions, v.visual_unmeasured], [true, [], ['/about/@1440']]);
  assert.equal(compareImports({ findings: [finding('a', 7)], visual: [blind] }, { findings: [finding('a', 5)], visual: [blind] }, 'a').pass, false);
});
test('visual cell transitions: newly measured is reported, newly unmeasured regresses', () => {
  const cell = (verified, failures = []) => [{ route: '/about/', width: 768, verified, scores: verified ? [{ state: 'baseline', failures }] : [] }];
  for (const [base, after, pass, regressions, unmeasured, measured] of [
    [false, false, true, [], ['/about/@768'], []],
    [false, true, true, [], [], ['/about/@768']],
    [true, false, false, ['/about/@768'], [], []],
    [true, true, true, [], [], []],
  ]) {
    const v = compareImports({ findings: [finding('a', 7)], visual: [...visual, ...cell(base)] }, { findings: [finding('a', 5)], visual: [...visual, ...cell(after)] }, 'a');
    assert.deepEqual([v.pass, v.visual_regressions, v.visual_unmeasured, v.visual_measured], [pass, regressions, unmeasured, measured], `${base} -> ${after}`);
  }
});
test('a cell whose capture reference drifted from the export is unmeasured, not a regression', () => {
  const regressed = [{ ...visual[0], scores: [{ state: 'baseline', failures: ['pixel region 0,0 48x48 (9 tiles) in core/group'] }] }];
  const drift = { signature: 'd', severity: 'blocker', check: 'capture_reference_drift', occurrences: [{ route: '/', width: 1440 }] };
  const v = compareImports({ findings: [finding('a', 7), drift], visual: [...visual, { ...visual[0], route: '/x/' }] }, { findings: [finding('a', 5), drift], visual: [...regressed, { ...visual[0], route: '/x/' }] }, 'a');
  assert.deepEqual([v.pass, v.visual_regressions, v.visual_unmeasured], [true, [], ['/@1440']]);
});
test('counts block instances rather than just cells', () => assert.equal(occurrences(finding('a', 7)), 7));
test('a threshold blocker passes on less excess at the same count, and fails on more', () => {
  const measured = (signature, value) => ({ signature, severity: 'blocker', occurrences: [{ route: '/', evidence: { measure: { value, limit: 90 } } }] });
  for (const [before, after, pass] of [[125, 100, true], [125, 125, false], [125, 130, false]]) {
    assert.equal(compareImports(result(measured('css', before)), result(measured('css', after)), 'css').pass, pass);
  }
  // Another over-budget blocker running further past its limit in the same
  // places is a warning: the fix lands as progress. Failing anywhere new refutes.
  const grown = compareImports(result(finding('a', 7), measured('css', 100)), result(finding('a', 5), measured('css', 110)), 'a');
  assert.deepEqual([grown.pass, grown.warnings.map((w) => w.signature)], [true, ['css']]);
  assert.equal(compareImports(result(finding('a', 7)), result(finding('a', 5), measured('css', 110)), 'a').pass, false);
});
test('blockers in cells the base never measured are newly measured, not regressions (a route skipped for drift, then measured)', () => {
  const parity = (count, route = '/') => ({ ...finding('p', count, route), check: 'visual_parity' });
  const drift = { signature: 'd', severity: 'blocker', check: 'capture_reference_drift', occurrences: [{ route: '/', width: 1440 }] };
  // The base skipped `/` for drift and never captured `/about/`; the
  // candidate measures both and keeps 3 parity failures on the measured `/x/`.
  const was = { routes: ['/', '/x/'], findings: [finding('a', 7), drift, parity(3, '/x/')], visual: [...visual, { ...visual[0], route: '/x/' }] };
  const now = (x) => ({ routes: ['/', '/x/', '/about/'], findings: [finding('a', 5), { ...parity(21), occurrences: [...parity(21).occurrences, ...parity(x, '/x/').occurrences] }, finding('b', 9, '/about/')], visual: [...visual, { ...visual[0], route: '/x/' }] });
  const v = compareImports(was, now(3), 'a');
  assert.deepEqual([v.pass, v.blockers.regressed, v.blockers.newly_measured], [true, [], [{ signature: 'p', count: 21 }, { signature: 'b', count: 9 }]]);
  assert.equal(progressSummary(v.blockers), '-3 removed, +0 regressed, +30 newly measured');
  // More failures in a cell the base measured still regress.
  assert.deepEqual(compareImports(was, now(4), 'a').blockers.regressed.map((f) => [f.signature, f.delta]), [['p', 1]]);
  assert.equal(compareImports(was, now(4), 'a').pass, false);
});

test('the progress report shows each site\'s last passes and reads older ones from Homeboy', (t) => {
  const runs = fs.mkdtempSync(path.join(os.tmpdir(), 'progress-'));
  t.after(() => fs.rmSync(runs, { recursive: true, force: true }));
  const board = (chain, ...lines) => fs.writeFileSync(path.join(runs, `${chain}-scoreboard.jsonl`), lines.map((l) => `${JSON.stringify(l)}\n`).join(''));
  const critical_path = [['import', 60, 0.1], ['triage', 180, 0.3], ['cook', 300, 0.5], ['confirm', 60.5, 0.1]].map(([step, min, share]) => ({ step, ms: min * 60_000, share }));
  board('acme-s1', { at: '2026-01-01', instance: 'wf-dropped', iteration: 1 }, { at: '2026-01-02', instance: 'wf-old', iteration: 2 });
  board('acme-s2', { at: '2026-01-03', instance: 'wf-new', iteration: 1, pass_wall_ms: 36_000_000, critical_path, phase_timing: { capture: { seconds_per_route: 65.25 }, import: null } });
  board('other-s1', { at: '2026-01-03', instance: 'wf-expired', iteration: 1 });
  const run = { job: { created_at_ms: 1000, finished_at_ms: 601_000 }, steps: { tools: { started_at_ms: 1000, attempt: 1, items: [] }, score: { started_at_ms: 541_000, attempt: 1, items: [] } } };
  fs.mkdirSync(path.join(runs, 'bin'));
  // Homeboy exits nonzero for a failed pass, record printed.
  fs.writeFileSync(path.join(runs, 'bin', 'homeboy'), `#!/usr/bin/env bash
echo "$3" >> '${runs}/reads'
[ "$3" = wf-old ] && echo '${JSON.stringify({ data: run })}'
exit 1
`, { mode: 0o755 });
  const report = (...argv) => {
    const result = spawnSync('node', [new URL('../progress.mjs', import.meta.url).pathname, '--runs', runs, '--passes', '2', ...argv], { encoding: 'utf8', env: { ...process.env, PATH: `${runs}/bin:${process.env.PATH}` } });
    assert.equal(result.status, 0, result.stderr);
    return result.stdout;
  };
  const text = report();
  assert.ok(text.includes('| acme-s1 p2 | 10 min | ? | ? | tools 9 min (90%), score 1 min (10%) |'), text);
  assert.ok(text.includes('| acme-s2 p1 | 600 min | 65.3 | ? | cook 300 min (50%), triage 180 min (30%), confirm 61 min (10%) |'), text);
  assert.ok(text.includes('| other-s1 p1 | ? | ? | ? | ? |'), text);
  assert.deepEqual(fs.readFileSync(path.join(runs, 'reads'), 'utf8').trim().split('\n').sort(), ['wf-expired', 'wf-old']);
  const trend = JSON.parse(report('--sites', 'acme', '--json'));
  assert.deepEqual(Object.keys(trend), ['acme']);
  assert.deepEqual(trend.acme.map((p) => p.pass_wall_ms), [600_000, 36_000_000]);
});
