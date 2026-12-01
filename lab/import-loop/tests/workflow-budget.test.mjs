import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';

// A workflow whose step budget is smaller than its step count stops as
// `budget_exhausted` before its last step, every time (corpus-trunk.json ran
// only `tools` from 2026-11-30 until this check).
test('every loop workflow budgets at least one run per step', () => {
  const dir = new URL('../', import.meta.url);
  const definitions = fs.readdirSync(dir).filter((f) => f.endsWith('.json')).map((f) => [f, JSON.parse(fs.readFileSync(new URL(f, dir), 'utf8'))]).filter(([, d]) => d.schema === 'homeboy/workflow/v1');
  assert.ok(definitions.length >= 5);
  for (const [file, d] of definitions) assert.ok(d.budget.max_step_runs >= d.steps.length, `${file}: max_step_runs ${d.budget.max_step_runs} < ${d.steps.length} steps`);
});
