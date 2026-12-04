import assert from 'node:assert/strict';
import test from 'node:test';
import { costSummary, formatCost, passCost } from '../cost.mjs';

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
    removed: 2, merged: 2, per_removed: { cpu_hours: 1.5, cook_hours: 3 }, cook_hours_per_merged: 3,
  });
  assert.deepEqual(summary.sites.b, {
    passes: 2, unreported: { cpu_seconds: 1, cook_hours: 1 }, cpu_hours: 1, cook_hours: 1, cooks: 1,
    removed: 1, merged: 0, per_removed: { cpu_hours: 1, cook_hours: 1 }, cook_hours_per_merged: null,
  });
  assert.deepEqual(summary.sites.c, {
    passes: 1, unreported: { cpu_seconds: 1, cook_hours: 1 }, cpu_hours: null, cook_hours: null, cooks: null,
    removed: 1, merged: 1, per_removed: { cpu_hours: null, cook_hours: null }, cook_hours_per_merged: null,
  });
  assert.deepEqual(summary.total, {
    passes: 5, unreported: { cpu_seconds: 2, cook_hours: 2 }, cpu_hours: 4, cook_hours: 7, cooks: 3,
    removed: 4, merged: 3, per_removed: { cpu_hours: 1, cook_hours: 1.75 }, cook_hours_per_merged: 2.33,
  });
  assert.equal(formatCost(summary.sites.a), '3 CPU h and 6 Cook h (2 Cooks) over 2 passes; 2 blockers removed (1.5 CPU h, 3 Cook h each); 2 merged fixes (3 Cook h each)');
  assert.equal(formatCost(summary.sites.c), '? CPU h and ? Cook h (? Cooks) over 1 passes (1 without CPU, 1 without Cook hours); 1 blockers removed (? CPU h, ? Cook h each); 1 merged fixes (? Cook h each)');
});
