import os from 'node:os';

// Leave room for the reducer, Studio and other work on the host. A predicate
// can run PHP with a 4 GiB heap, or launch a browser alongside WordPress.
export const predicateSlots = () => Math.max(1, Math.min(os.availableParallelism(), Math.floor(os.freemem() / (4 * 2 ** 30))));

export function poolWidth(value, fallback) {
  const width = Number(value);
  return Number.isSafeInteger(width) && width > 0 ? width : fallback;
}

export const candidateWidth = (slots = predicateSlots()) => poolWidth(process.env.REDUCE_FINDING_CANDIDATE_CONCURRENCY, Math.min(4, slots));
