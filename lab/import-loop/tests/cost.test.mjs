import assert from 'node:assert/strict';
import test from 'node:test';
import { costOf, costSummary, formatCost, passCost, passTiming } from '../cost.mjs';
import { costNote } from '../supervise.mjs';

test('pass cost reads only what Homeboy reports', () => {
  // Shapes from `homeboy runs show wf-import-findings-loop-43f91f69a7d3`.
  const run = { resources: { cpu_seconds: 2551.1, phases: [
    { phase: 'controller.job', wall_ms: 870129, cpu_seconds: 1042.1 },
    { phase: 'workflow.step.triage', wall_ms: 376091, cpu_seconds: 291.56 },
    { phase: 'workflow.step.cook', wall_ms: 58398, cpu_seconds: 17.01 },
  ] } };
  const cooks = [{ run: 'a', timing: { minutes: 90 } }, { run: 'b', timing: { minutes: 30 } }, { outcome: 'skipped' }];
  assert.deepEqual(passCost(run, cooks), {
    steps: { triage: { wall_ms: 376091, cpu_seconds: 291.56 }, cook: { wall_ms: 58398, cpu_seconds: 17.01 } },
    cpu_seconds: 2551.1, cook_count: 2, cook_hours: 2,
  });
  assert.deepEqual(passCost(run, [{ run: 'a', timing: { minutes: null } }]).cook_hours, null);
  assert.deepEqual(passCost(null, cooks), { steps: null, cpu_seconds: null, cook_count: null, cook_hours: null });
});

test('cost ratios and the supervisor note use only outcomes from passes reporting each numerator', () => {
  const unreported = { removed: ['a'], merged: ['x#1'] };
  const cpuOnly = { cost: { cpu_seconds: 7200, cook_hours: null }, removed: ['b', 'c'], merged: ['x#2'] };
  const cookOnly = { cost: { cook_hours: 3 }, removed: ['d'], merged: ['x#3'] };
  const zeroCost = { cost: { cpu_seconds: 0, cook_hours: 0 } };
  for (const { name, lines, perRemoved, perMerged, note, blockers } of [
    {
      name: 'independent CPU and Cook hours coverage', lines: [unreported, cpuOnly, cookOnly],
      perRemoved: { cpu_hours: 1, cook_hours: 3 }, perMerged: 3,
      note: '3 merged fixes (1 in 1 pass with Cook hours: 3 Cook h each)',
      blockers: '4 blockers removed (2 in 1 pass with CPU: 1 CPU h each; 1 in 1 pass with Cook hours: 3 Cook h each)',
    },
    {
      name: 'reported zero with no covered outcomes', lines: [unreported, zeroCost],
      perRemoved: { cpu_hours: null, cook_hours: null }, perMerged: null,
      note: '1 merged fixes (0 in 1 pass with Cook hours: unknown)',
      blockers: '1 blockers removed (0 in 1 pass with CPU: unknown; 0 in 1 pass with Cook hours: unknown)',
    },
    {
      name: 'reported zero with covered outcomes', lines: [unreported, { ...zeroCost, removed: ['b'], merged: ['x#2'] }],
      perRemoved: { cpu_hours: 0, cook_hours: 0 }, perMerged: 0,
      note: '2 merged fixes (1 in 1 pass with Cook hours: 0 Cook h each)',
    },
    {
      name: 'no cost reported', lines: [unreported],
      perRemoved: { cpu_hours: null, cook_hours: null }, perMerged: null,
      note: '1 merged fixes (0 in 0 passes with Cook hours: unknown)',
    },
  ]) {
    const cost = costOf(lines);
    assert.deepEqual(cost.per_removed, perRemoved, name);
    assert.equal(cost.cook_hours_per_merged, perMerged, name);
    const [site, allSites] = costNote(costSummary({ a: lines }), 'a').split('\n');
    if (blockers) assert.ok(site.includes(blockers), `${name}: ${site}`);
    assert.ok(site.endsWith(`${note}.`), `${name}: ${site}`);
    assert.equal(allSites, site.replace('Cost, a:', 'Cost, all sites:'), name);
  }
});

test('the report sums cost per site and in total against blockers removed and fixes merged', () => {
  const line = (cpu, hours, removed, merged) => ({ cost: cpu == null ? null : { cpu_seconds: cpu, cook_hours: hours, cook_count: 1 }, removed, merged });
  const summary = costSummary({
    a: [line(3600, 2, [], ['x#1']), line(7200, 4, ['s1', 's2'], ['x#2'])],
    b: [line(3600, 1, null, []), { removed: ['s3'], merged: [] }],
    // Scored before cost was recorded: nothing to sum, nothing estimated.
    c: [{ removed: ['s4'], merged: ['x#3'] }],
  });
  assert.deepEqual(summary.sites.a, {
    passes: 2, unreported: { cpu_seconds: 0, cook_hours: 0 }, cpu_hours: 3, cook_hours: 6, cooks: 2,
    removed: 2, merged: 2, coverage: { cpu_hours: { passes: 2, removed: 2 }, cook_hours: { passes: 2, removed: 2, merged: 2 } },
    per_removed: { cpu_hours: 1.5, cook_hours: 3 }, cook_hours_per_merged: 3,
  });
  assert.deepEqual(summary.sites.b, {
    passes: 2, unreported: { cpu_seconds: 1, cook_hours: 1 }, cpu_hours: 1, cook_hours: 1, cooks: 1,
    removed: 1, merged: 0, coverage: { cpu_hours: { passes: 1, removed: 0 }, cook_hours: { passes: 1, removed: 0, merged: 0 } },
    per_removed: { cpu_hours: null, cook_hours: null }, cook_hours_per_merged: null,
  });
  assert.deepEqual(summary.sites.c, {
    passes: 1, unreported: { cpu_seconds: 1, cook_hours: 1 }, cpu_hours: null, cook_hours: null, cooks: null,
    removed: 1, merged: 1, coverage: { cpu_hours: { passes: 0, removed: 0 }, cook_hours: { passes: 0, removed: 0, merged: 0 } },
    per_removed: { cpu_hours: null, cook_hours: null }, cook_hours_per_merged: null,
  });
  assert.deepEqual(summary.total, {
    passes: 5, unreported: { cpu_seconds: 2, cook_hours: 2 }, cpu_hours: 4, cook_hours: 7, cooks: 3,
    removed: 4, merged: 3, coverage: { cpu_hours: { passes: 3, removed: 2 }, cook_hours: { passes: 3, removed: 2, merged: 2 } },
    per_removed: { cpu_hours: 2, cook_hours: 3.5 }, cook_hours_per_merged: 3.5,
  });
  assert.equal(formatCost(summary.sites.a), '3 CPU h and 6 Cook h (2 Cooks) over 2 passes; 2 blockers removed (2 in 2 passes with CPU: 1.5 CPU h each; 2 in 2 passes with Cook hours: 3 Cook h each); 2 merged fixes (2 in 2 passes with Cook hours: 3 Cook h each)');
  assert.equal(formatCost(summary.sites.c), '? CPU h and ? Cook h (? Cooks) over 1 pass (1 without CPU, 1 without Cook hours); 1 blockers removed (0 in 0 passes with CPU: unknown; 0 in 0 passes with Cook hours: unknown); 1 merged fixes (0 in 0 passes with Cook hours: unknown)');
});

// A record shaped like `homeboy runs show wf-import-findings-loop-895e8a81ccb8`,
// times in ms from the pass start.
const T0 = 1797705725425;
const iso = (ms) => new Date(T0 + ms).toISOString();
const step = (start, extra = {}) => ({ started_at_ms: start == null ? null : T0 + start, attempt: start == null ? 0 : 1, reused: false, items: [], attempts: [], ...extra });
const item = (index, start, wall, extra = {}) => ({ index, ...step(start), usage: { wall_ms: wall }, ...extra });
const skipped = step(null, { outcome: 'skipped' });
const phase = (id, wall_ms, instances = 1) => ({ phase: `workflow.step.${id}`, wall_ms, instances });
const passRecord = () => ({
  job: { created_at_ms: T0, finished_at_ms: T0 + 1000 },
  steps: {
    tools: step(0), capture: step(10), import: step(100), import_failed: skipped, cook_import_failed: skipped, cook_note_import_failed: skipped, confirm_import_failed: skipped,
    evaluate: step(200), bisect: step(300), triage: step(300),
    cook: step(null, { items: [item(0, 400, 300), item(1, 400, 200)] }),
    confirm: step(null, { items: [item(0, 700, 50), item(1, 600, 350)] }),
    confirm_uncooked: step(400), cook_note: step(700), score: step(950),
  },
  resources: { phases: [phase('tools', 10), phase('capture', 90), phase('import', 100), phase('evaluate', 100), phase('bisect', 5), phase('triage', 100), phase('confirm_uncooked', 60), phase('cook_note', 5), phase('cook', 500, 2), phase('confirm', 400, 2)] },
});
const pathOf = (timing) => timing.critical_path?.map((s) => [s.item == null ? s.step : `${s.step}#${s.item}`, s.ms]) ?? null;

test('the critical path follows the item the pass waited for, not the longest step sum', () => {
  const timing = passTiming(passRecord());
  assert.equal(timing.pass_wall_ms, 1000);
  // Cook 0 ran longest, but the pass waited for Cook 1's confirm.
  assert.deepEqual(pathOf(timing), [['tools', 10], ['capture', 90], ['import', 100], ['evaluate', 100], ['triage', 100], ['cook#1', 200], ['confirm#1', 350], ['score', 50]]);
  assert.deepEqual(timing.critical_path[6], { step: 'confirm', item: 1, ms: 350, share: 0.35 });
});

test('step times are only what Homeboy reports: no finish is null, never start plus duration', () => {
  const run = passRecord();
  run.steps.import.finished_at = iso(199);
  for (const [n, i] of run.steps.confirm.items.entries()) i.finished_at = iso([750, 949][n]);
  run.steps.cook.items[0].finished_at = iso(699);
  const { step_times: times } = passTiming(run);
  assert.deepEqual(times.import, { start_ms: 100, end_ms: 199 });
  assert.deepEqual(times.confirm, { start_ms: 600, end_ms: 949 });
  assert.deepEqual(times.cook, { start_ms: 400, end_ms: null });
  assert.deepEqual(times.triage, { start_ms: 300, end_ms: null });
  assert.deepEqual(times.import_failed, { start_ms: null, end_ms: null });
});

test('a pass being scored is measured up to now, and one without a record is null', () => {
  const run = passRecord();
  run.job.finished_at_ms = null;
  const timing = passTiming(run, { now: T0 + 1200 });
  assert.equal(timing.pass_wall_ms, 1200);
  assert.deepEqual(pathOf(timing).at(-1), ['score', 250]);
  assert.deepEqual(passTiming(null), { pass_wall_ms: null, step_times: null, critical_path: null });
});

test('a retried step keeps its earlier attempts on the path', () => {
  const run = passRecord();
  // Homeboy reports only the last attempt's launch once the first job is gone.
  Object.assign(run.steps.triage, { attempt: 3, started_at_ms: T0 + 380 });
  Object.assign(run.resources.phases.find((p) => p.phase.endsWith('.triage')), { instances: 3, wall_ms: 60 });
  let timing = passTiming(run);
  assert.deepEqual(timing.step_times.triage, { start_ms: null, end_ms: null });
  assert.deepEqual(pathOf(timing)[4], ['triage', 100]);
  run.steps.triage.attempts = [{ attempt: 1, queued_at: iso(305) }, { attempt: 3, queued_at: iso(381) }];
  timing = passTiming(run);
  assert.equal(timing.step_times.triage.start_ms, 305);
  assert.deepEqual(pathOf(timing)[4], ['triage', 95]);
});

test('a skipped need leads to what settled it', () => {
  const run = passRecord();
  // Triage failed: score waited for it through every skipped step after it.
  for (const id of ['cook', 'confirm', 'confirm_uncooked', 'cook_note']) run.steps[id] = skipped;
  run.steps.triage.attempt = 2;
  assert.deepEqual(pathOf(passTiming(run)).slice(-2), [['triage', 650], ['score', 50]]);
});

test('the path is null when the record cannot tell which need settled last', () => {
  const run = passRecord();
  // A retried confirm_uncooked is bounded by its attempts' total run time.
  const uncooked = run.resources.phases.find((p) => p.phase.endsWith('.confirm_uncooked'));
  run.steps.confirm_uncooked.attempt = 2;
  Object.assign(uncooked, { instances: 2, wall_ms: 500 });
  assert.equal(pathOf(passTiming(run)).at(-2)[0], 'confirm#1');
  uncooked.wall_ms = 600;
  assert.equal(passTiming(run).critical_path, null);
  assert.equal(passTiming(run).pass_wall_ms, 1000);
});
