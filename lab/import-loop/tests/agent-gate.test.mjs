// A Cook's agent has two hours. Told to run a gate that takes longer, it is
// stopped mid-run and its change is not published.
import assert from 'node:assert/strict';
import test from 'node:test';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { AGENT_SESSION_MINUTES, agentGateText, agentSessionText, gateMinutes } from '../agent-gate.mjs';

test('the agent runs the acceptance gate only when this pass shows it is short', (t) => {
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'agent-gate-'));
  t.after(() => fs.rmSync(root, { recursive: true, force: true }));
  const pass = path.join(root, 'site-p1');
  const record = (phase, elapsed_seconds) => fs.writeFileSync(`${pass}-${phase}-timing.json`, JSON.stringify({ elapsed_seconds, instance: 'one' }));
  const minutes = (options) => gateMinutes({ pass, slot: 'transformer', instance: 'one', ...options });
  const runs = (value) => agentGateText(value).run.startsWith('Run the scoped acceptance check yourself');

  // Nothing recorded: no estimate, and the agent still checks its change.
  assert.equal(minutes({}), null);
  assert.ok(runs(null));

  record('import', 300);
  record('capture', 1200);
  assert.equal(minutes({ timings: { editor: 120_000, visual_parity: 180_000 } }), 10);
  assert.ok(runs(10));
  // A capture client fix captures the source again.
  assert.equal(minutes({ slot: 'client', timings: { editor: 300_000 } }), 30);
  assert.ok(!runs(30));

  // A partial record can only rule the gate out.
  assert.equal(minutes({ instance: 'two', timings: { editor: 300_000 } }), null);
  assert.equal(minutes({ instance: 'two', timings: { editor: 1_500_000 } }), 25);

  const long = Object.values(agentGateText(43)).join(' ');
  assert.match(long, /about 43 minutes/);
  assert.doesNotMatch(long, /run `bash "\$IMPORT_LOOP_GATE"`|your own run of the gate/);
});

test('the prompt states the time limit the Cook steps give the agent', () => {
  const { steps } = JSON.parse(fs.readFileSync(new URL('../loop.json', import.meta.url), 'utf8'));
  const limits = steps.map((step) => step.with?.['timeout-ms'] ?? step.args?.['timeout-ms'] ?? step.cook?.['timeout-ms']).filter(Boolean);
  assert.ok(limits.length);
  for (const limit of limits) assert.equal(limit * 3 / 60_000, AGENT_SESSION_MINUTES);
  assert.match(agentSessionText, /at most 120 minutes/);
});
