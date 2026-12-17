import test from 'node:test';
import assert from 'node:assert/strict';
import { loopHealth } from '../loop-health.mjs';

test('loop health turns scoreboard rows and confirm records into the cost of a merged fix', () => {
  const be = 'https://github.com/Automattic/blocks-engine';
  const rows = [
    { instance: 'a', minutes: 60, cooks: [
      { issue: `${be}/issues/1`, pr: `${be}/pull/10`, terminal: 'published', timing: { minutes: 60, phases: { schedule: 10, provider: 6, 'stage.dependency_hydration': 3 } } },
      { issue: `${be}/issues/2`, terminal: 'no_change', failure: 'gave_up', timing: { minutes: 30, phases: { schedule: 20, provider: 12, 'stage.dependency_hydration': 5 } } },
    ], merged: [] },
    { instance: 'a', minutes: 40, solved: true, cooks: [
      { issue: `${be}/issues/1`, pr: `${be}/pull/10`, terminal: 'published', timing: { minutes: 30 } },
      { issue: `${be}/issues/2`, terminal: 'no_change', failure: 'gave_up', timing: { minutes: 30 } },
    ], merged: ['Automattic/blocks-engine#10'] },
    { instance: 'a', merged: ['Automattic/blocks-engine#11'] },
    { instance: 'a', cooks: [{ timing: { minutes: 120 } }, { timing: { minutes: null } }], merged: [] },
  ];
  const confirms = [{ refuted: [{ pr: `${be}/pull/10`, head: 'h1' }] }, { refuted: [{ pr: `${be}/pull/10`, head: 'h1' }] }];
  const health = loopHealth(rows, confirms);
  assert.equal(health.cook_hours, 2.5);
  assert.equal(health.cook_hours_per_merged_fix, 2.5);
  assert.equal(health.cooks_per_merged_fix, 6);
  assert.deepEqual(health.cost_coverage, {
    cook_hours: { passes: 2, merged_fixes: 1 },
    cooks: { passes: 3, merged_fixes: 1 },
  });
  assert.equal(health.pr_merge_rate, 1);
  assert.equal(health.cooks_without_pr_share, 0.667);
  assert.deepEqual(health.cooks_without_pr_by_cause, { 'gave_up/no_change': 2, 'unknown/-': 2 });
  assert.deepEqual(health.repeated_no_change, { [`${be}/issues/2`]: 2 });
  assert.equal(health.reworked_prs, 1);
  assert.equal(health.refuted_remeasures, 1);
  assert.equal(health.solved_chains, 1);
  assert.equal(health.cook_queue_minutes_median, 3);
  assert.equal(health.cook_hydration_minutes_median, 5);
  assert.deepEqual(health.merged_by_repo, { 'blocks-engine': 2 });

  const uncovered = loopHealth([
    { cost: { cook_hours: 0 }, cooks: [], merged: [] },
    { merged: ['Automattic/blocks-engine#11'] },
  ], []);
  assert.equal(uncovered.cook_hours, 0);
  assert.equal(uncovered.cook_hours_per_merged_fix, null);
  assert.equal(uncovered.cooks_per_merged_fix, null);

  const untimed = loopHealth([
    { cost: { cook_hours: null }, cooks: [{ timing: { minutes: 60 } }], merged: ['Automattic/blocks-engine#11'] },
  ], []);
  assert.equal(untimed.cook_hours, null);
  assert.equal(untimed.cook_hours_per_merged_fix, null);
  assert.equal(untimed.cooks_per_merged_fix, 1);
});
