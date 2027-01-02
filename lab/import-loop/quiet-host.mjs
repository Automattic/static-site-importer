// Time work on a host other jobs share. Load stretches CPU time (slower cores,
// shared caches, lower clock), up to 2.5 times for a page compile, but not the
// instructions PHP runs. So a page's time is its instructions over a rate that
// was measured once on a quiet host (reference-rate.json), and only where they
// cannot be counted is it the CPU time, with what the host was doing.
import os from 'node:os';

// The time `instructions` take at the quiet rate of this PHP. `reference` is
// what gates/reference-work.php ran here: { instructions, sha256, php, platform }.
//
// The rate belongs to the platform, never to the machine: a faster or slower
// machine gives a page the same time. Platforms need different instructions for
// one compile, so each has a rate that gives the same pages the same time. Another PHP
// build also compiles the same work to another number of instructions: the fixed
// reference work shows by how much, and the rate moves with it.
export function quietRate(reference, record) {
  if (!(reference?.instructions > 0)) return { unavailable: reference?.unmeasured || 'no instruction count' };
  const known = record.platforms[reference.platform];
  if (!known) return { unavailable: `no quiet rate for ${reference.platform} in reference-rate.json` };
  if (reference.sha256 !== record.reference.result_sha256) return { unavailable: 'the reference work gave another result than reference-rate.json records' };
  return {
    instructions_per_second: Math.round(known.instructions_per_second * reference.instructions / known.reference_instructions),
    platform: reference.platform, php: reference.php, reference_instructions: reference.instructions,
    from: { record: 'reference-rate.json', host: record.quiet_host.cpu, measured: record.quiet_host.measured, php: known.php, instructions_per_second: known.instructions_per_second, reference_instructions: known.reference_instructions },
  };
}
export const timeOf = (instructions, rate) => Math.round(instructions / rate.instructions_per_second * 1000);

// More runnable tasks than half the CPUs: they share cores, caches and clock.
export const hostBusy = () => os.loadavg()[0] > os.cpus().length / 2;

const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

// Keep the lowest CPU reading: load only ever stretches CPU time, so a time
// within the limit stands whatever the load. Otherwise take up to three in
// total. Before retrying, wait for a quiet host if it was busy, sharing one wait
// budget across all pages. Running out of wait does not stop the retries, but
// `host` is then `busy`: no reading was taken while the host was quiet, and a
// time over the limit proves nothing.
export function quietTimer({ waitMs, pollMs = 5_000, busy = hostBusy, pause = sleep }) {
  let left = waitMs;
  return async (measure, limit) => {
    let best = null, readings = 0, quiet = false;
    const take = () => {
      const before = busy();
      const next = measure();
      readings++;
      if (!before && !busy()) quiet = true;
      if (!best || next.cpu_ms < best.cpu_ms) best = next;
    };
    take();
    while (best.cpu_ms > limit && !quiet && left > 0 && busy()) {
      const ms = Math.min(pollMs, left);
      await pause(ms);
      left -= ms;
    }
    while (best.cpu_ms > limit && readings < 3) take();
    return { ...best, readings, host: quiet ? 'quiet' : 'busy' };
  };
}
