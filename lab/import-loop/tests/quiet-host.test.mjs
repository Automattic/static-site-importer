import test from 'node:test';
import assert from 'node:assert/strict';
import { quietTimer } from '../quiet-host.mjs';

// `load` lists what each look at the host sees; the last entry repeats.
function host(load, times) {
  const seen = { measured: 0, waited: 0 };
  const time = (waitMs) => quietTimer({
    waitMs,
    pollMs: 5,
    busy: () => (load.length > 1 ? load.shift() : load[0]),
    pause: async (ms) => { seen.waited += ms; },
  });
  return { seen, time, measure: () => ({ cpu_ms: times[seen.measured++], instructions: seen.measured * 100 }) };
}

test('re-timing keeps the lowest reading and waits before retrying on a busy host', async (t) => {
  for (const [name, load, times, waitMs, cpu_ms, instructions, waited] of [
    ['a time within the limit stands on a busy host', [true], [90], 100, 90, 100, 0],
    ['a quiet host needs no wait before retrying', [false], [130, 140, 150], 100, 130, 100, 0],
    ['a busy host is waited out and the page timed again', [true, true, true, true, false], [660, 90], 100, 90, 200, 15],
    ['load that starts during the measurement counts as busy', [false, true, true, false], [660, 130, 140], 100, 130, 200, 5],
    ['the lower time is kept', [true, false], [120, 125, 130], 100, 120, 100, 0],
    ['a host that never gets quiet still retries', [true], [660, 130, 120], 12, 120, 300, 12],
  ]) {
    await t.test(name, async () => {
      const { seen, time, measure } = host([...load], times);
      assert.deepEqual(await time(waitMs)(measure, 100), { cpu_ms, instructions, readings: times.length });
      assert.deepEqual(seen, { measured: times.length, waited });
    });
  }
});

test('pages share one wait', async () => {
  const { seen, time, measure } = host([true], [660, 90, 650, 80]);
  const timer = time(12);
  assert.deepEqual([await timer(measure, 100), await timer(measure, 100)], [
    { cpu_ms: 90, instructions: 200, readings: 2 },
    { cpu_ms: 80, instructions: 400, readings: 2 },
  ]);
  assert.deepEqual(seen, { measured: 4, waited: 12 });
});
