import fs from 'node:fs';
import path from 'node:path';
import { setTimeout as delay } from 'node:timers/promises';

const sleep = (ms) => Atomics.wait(new Int32Array(new SharedArrayBuffer(4)), 0, 0, ms);

function holderAlive(lock) {
  let pid;
  try { pid = Number(fs.readFileSync(path.join(lock, 'pid'), 'utf8')); } catch { return true; } // still being written
  try { process.kill(pid, 0); return true; } catch (error) { return error.code === 'EPERM'; }
}

function* acquire(lock, { wait = true, purpose }) {
  const limit = 2 * 3600_000;
  for (const start = Date.now(); ;) {
    try { fs.mkdirSync(lock); } catch (error) {
      if (error.code !== 'EEXIST') throw error;
      const stat = fs.statSync(lock, { throwIfNoEntry: false });
      if (!stat) continue;
      // A lock whose holder has exited, or older than the longest job, is stale.
      if (!holderAlive(lock) || Date.now() - stat.mtimeMs > limit) { fs.rmSync(lock, { recursive: true, force: true }); continue; }
      if (!wait) return;
      if (Date.now() - start > limit) throw new Error(`${purpose}_lock_timeout: ${lock}`);
      yield 250;
      continue;
    }
    break;
  }
  try {
    fs.writeFileSync(path.join(lock, 'pid'), String(process.pid));
  } catch (error) {
    fs.rmSync(lock, { recursive: true, force: true });
    throw error;
  }
  return () => fs.rmSync(lock, { recursive: true, force: true });
}

export function withLock(lock, fn, options = {}) {
  const attempts = acquire(lock, options);
  for (let step = attempts.next(); ; step = attempts.next()) {
    if (!step.done) { sleep(step.value); continue; }
    if (!step.value) return;
    try { return fn(); } finally { step.value(); }
  }
}

export async function withAsyncLock(lock, fn, { signal, ...options } = {}) {
  const attempts = acquire(lock, options);
  for (;;) {
    signal?.throwIfAborted();
    const step = attempts.next();
    if (!step.done) { await delay(step.value, undefined, { signal }); continue; }
    if (!step.value) return;
    try { return await fn(); } finally { step.value(); }
  }
}
