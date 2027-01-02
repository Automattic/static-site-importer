import test from 'node:test';
import assert from 'node:assert/strict';
import { quietRate, quietTimer, timeOf } from '../quiet-host.mjs';
import { QUALITY } from '../quality.mjs';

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
  for (const [name, load, times, waitMs, cpu_ms, instructions, waited, state] of [
    ['a time within the limit stands on a busy host', [true], [90], 100, 90, 100, 0, 'busy'],
    ['a quiet host needs no wait before retrying', [false], [130, 140, 150], 100, 130, 100, 0, 'quiet'],
    ['a busy host is waited out and the page timed again', [true, true, true, true, false], [660, 90], 100, 90, 200, 15, 'quiet'],
    ['load that starts during the measurement counts as busy', [false, true, true, false], [660, 130, 140], 100, 130, 200, 5, 'quiet'],
    ['the lower time is kept', [true, false], [120, 125, 130], 100, 120, 100, 0, 'quiet'],
    ['a host that never gets quiet still retries, and says so', [true], [660, 130, 120], 12, 120, 300, 12, 'busy'],
  ]) {
    await t.test(name, async () => {
      const { seen, time, measure } = host([...load], times);
      assert.deepEqual(await time(waitMs)(measure, 100), { cpu_ms, instructions, readings: times.length, host: state });
      assert.deepEqual(seen, { measured: times.length, waited });
    });
  }
});

test('pages share one wait', async () => {
  const { seen, time, measure } = host([true], [660, 90, 650, 80]);
  const timer = time(12);
  assert.deepEqual([await timer(measure, 100), await timer(measure, 100)], [
    { cpu_ms: 90, instructions: 200, readings: 2, host: 'busy' },
    { cpu_ms: 80, instructions: 400, readings: 2, host: 'busy' },
  ]);
  assert.deepEqual(seen, { measured: 4, waited: 12 });
});

const record = {
  quiet_host: { cpu: 'the quiet host', measured: '2027-01-02' },
  reference: { rounds: 20, result_sha256: 'result' },
  platforms: {
    'linux-x86_64': { php: '8.4.1 sha256:a', reference_instructions: 20e9, instructions_per_second: 9e9 },
    'darwin-arm64': { php: '8.4.1 sha256:b', reference_instructions: 26e9, instructions_per_second: 13e9 },
  },
};
const ran = (platform, instructions, php = '8.4.1 sha256:a') => ({ platform, instructions, php, sha256: 'result' });

test('a page takes the same time on every platform and PHP build', () => {
  const linux = quietRate(ran('linux-x86_64', 20e9), record), mac = quietRate(ran('darwin-arm64', 26e9), record);
  const limit = QUALITY.page_compile_ms;
  assert.equal(timeOf(9e6 * limit, linux), limit);
  assert.equal(timeOf(13e6 * limit, mac), limit);
  // A build that needs 2.8 times the instructions needs them for the page too.
  const slow = quietRate(ran('linux-x86_64', 56e9, '8.4.0 sha256:old'), record);
  assert.equal(timeOf(25.2e6 * limit, slow), limit);
  assert.deepEqual(slow, {
    instructions_per_second: 25.2e9, platform: 'linux-x86_64', php: '8.4.0 sha256:old', reference_instructions: 56e9,
    from: { record: 'reference-rate.json', host: 'the quiet host', measured: '2027-01-02', php: '8.4.1 sha256:a', instructions_per_second: 9e9, reference_instructions: 20e9 },
  });
});

test('without a count, a known platform or the recorded work there is no quiet rate', () => {
  for (const [reference, why] of [
    [{ unmeasured: 'no perf here' }, /no perf here/],
    [ran('linux-aarch64', 20e9), /no quiet rate for linux-aarch64/],
    [{ ...ran('linux-x86_64', 20e9), sha256: 'other' }, /another result/],
  ]) assert.match(quietRate(reference, record).unavailable, why);
});

test('the recorded rates are for the reference work as it is', async () => {
  const fs = await import('node:fs');
  const { createHash } = await import('node:crypto');
  const { reference, platforms } = JSON.parse(fs.readFileSync(new URL('../reference-rate.json', import.meta.url), 'utf8'));
  const work = fs.readFileSync(new URL('../gates/reference-work.php', import.meta.url));
  assert.equal(createHash('sha256').update(work).digest('hex'), reference.script_sha256, 'reference-work.php changed: measure reference-rate.json again');
  for (const platform of Object.values(platforms)) assert.ok(platform.reference_instructions > 0 && platform.instructions_per_second > 0);
});
