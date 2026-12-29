// Time work on a host other jobs share. Load only ever stretches CPU time, so
// a time within the limit stands; one over it proves something only if the
// host was quiet.
import os from 'node:os';

// More runnable tasks than half the CPUs: they share cores, caches and clock.
export const hostBusy = () => os.loadavg()[0] > os.cpus().length / 2;

const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

// A `time(measure, limit)` that measures once and, when the result is over the
// limit and the host was busy, waits for a quiet host and measures again,
// keeping the lower. All calls share one wait of `waitMs`; when it runs out
// before the host is quiet, the time already measured stands. Zero never repeats.
export function quietTimer({ waitMs, pollMs = 5_000, busy = hostBusy, pause = sleep }) {
  let left = waitMs;
  return async (measure, limit) => {
    const before = busy();
    const first = measure();
    if (first <= limit || !waitMs || !(before || busy())) return first;
    while (busy()) {
      if (left <= 0) return first;
      const ms = Math.min(pollMs, left);
      await pause(ms);
      left -= ms;
    }
    return Math.min(first, measure());
  };
}
