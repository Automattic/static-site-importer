// Time work on a host other jobs share. Load only ever stretches CPU time, so
// a time within the limit stands, and the lowest reading is the best evidence.
import os from 'node:os';

// More runnable tasks than half the CPUs: they share cores, caches and clock.
export const hostBusy = () => os.loadavg()[0] > os.cpus().length / 2;

const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

// Keep the lowest CPU reading, with its accompanying measurements. A page
// within the limit needs no more readings; otherwise take up to three total.
// Before retrying, wait for a quiet host if it was busy, sharing one wait
// budget across all pages. Running out of wait does not stop the retries.
export function quietTimer({ waitMs, pollMs = 5_000, busy = hostBusy, pause = sleep }) {
  let left = waitMs;
  return async (measure, limit) => {
    const before = busy();
    let best = measure();
    let readings = 1;
    if (best.cpu_ms > limit && left > 0 && (before || busy())) {
      while (left > 0 && busy()) {
        const ms = Math.min(pollMs, left);
        await pause(ms);
        left -= ms;
      }
    }
    while (best.cpu_ms > limit && readings < 3) {
      const next = measure();
      readings++;
      if (next.cpu_ms < best.cpu_ms) best = next;
    }
    return { ...best, readings };
  };
}
