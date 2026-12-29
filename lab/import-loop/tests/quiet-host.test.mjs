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
  return { seen, time, measure: () => times[seen.measured++] };
}

test('a time over the limit counts only from a quiet host', async (t) => {
  for (const [name, load, times, waitMs, expected] of [
    ['a time within the limit stands on a busy host', [true], [90], 100, { value: 90, measured: 1, waited: 0 }],
    ['a time over the limit on a quiet host stands', [false], [130], 100, { value: 130, measured: 1, waited: 0 }],
    ['a busy host is waited out and the page timed again', [true, true, true, true, false], [660, 90], 100, { value: 90, measured: 2, waited: 15 }],
    ['load that starts during the measurement counts as busy', [false, true, true, false], [660, 130], 100, { value: 130, measured: 2, waited: 5 }],
    ['the lower time is kept', [true, false], [120, 125], 100, { value: 120, measured: 2, waited: 0 }],
    ['a host that never gets quiet keeps the time it has', [true], [660, 90], 12, { value: 660, measured: 1, waited: 12 }],
  ]) {
    await t.test(name, async () => {
      const { seen, time, measure } = host([...load], times);
      assert.deepEqual({ value: await time(waitMs)(measure, 100), ...seen }, expected);
    });
  }
});

test('pages share one wait', async () => {
  const { seen, time, measure } = host([true], [660, 650]);
  const timer = time(12);
  assert.deepEqual([await timer(measure, 100), await timer(measure, 100)], [660, 650]);
  assert.equal(seen.waited, 12);
});
