import assert from 'node:assert/strict';
import test from 'node:test';
import { costOf, costSummary, formatCost, passCost } from '../cost.mjs';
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
