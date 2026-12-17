/**
 * Zeller and Hildebrandt's ddmin over an ordered list.
 *
 * `test(subset)` must return true when the subset still reproduces the
 * failure. The full input is assumed to reproduce. The search first tries the
 * empty set, then splits the current list into `granularity` chunks and tries
 * each chunk on its own, then each complement (the list minus one chunk).
 * When nothing reproduces it doubles the granularity, ending with
 * single-element removals. The result is 1-minimal: removing any single
 * remaining element no longer reproduces.
 *
 * @template T
 * @param {T[]} items
 * @param {(subset: T[]) => Promise<boolean>} test
 * @param {{ shouldStop?: () => boolean, concurrency?: number }} [options]
 * @returns {Promise<T[]>}
 */
export async function ddmin(items, test, { shouldStop = () => false, concurrency = 1 } = {}) {
  const width = Number.isSafeInteger(concurrency) && concurrency > 0 ? concurrency : 1;
  let current = [...items];
  if (current.length === 0 || shouldStop()) {
    return current;
  }
  if (await test([])) {
    return [];
  }

  let granularity = 2;
  while (current.length >= 2 && !shouldStop()) {
    const chunks = splitIntoChunks(current, granularity);
    const next = await firstReproducing(chunks, current, granularity, test, shouldStop, width);
    if (next) {
      current = next.items;
      granularity = next.kind === 'subset' ? 2 : Math.max(granularity - 1, 2);
      continue;
    }
    if (granularity >= current.length) {
      break;
    }
    granularity = Math.min(granularity * 2, current.length);
  }
  return current;
}

async function firstReproducing(chunks, current, granularity, test, shouldStop, concurrency) {
  // With two chunks each complement equals the other chunk, already tested.
  const count = granularity === 2 ? chunks.length : 2 * chunks.length;
  for (let start = 0; start < count && !shouldStop(); start += concurrency) {
    const batch = [];
    for (let index = start; index < Math.min(start + concurrency, count); index++) {
      const chunk = chunks[index % chunks.length];
      const partition = index < chunks.length;
      const items = partition ? chunk : current.filter((item) => !chunk.includes(item));
      batch.push({ kind: partition ? 'subset' : 'complement', items });
    }
    // Drain this batch before moving to a new level. Resolve ties in serial
    // order even when a later candidate passes sooner.
    const results = await Promise.allSettled(batch.map(async ({ items }) => shouldStop() ? false : test(items)));
    for (const [index, result] of results.entries()) {
      if (result.status === 'rejected') throw result.reason;
      if (result.value) return batch[index];
    }
  }
  return null;
}

export function splitIntoChunks(items, count) {
  const chunks = [];
  let start = 0;
  for (let index = 0; index < count; index++) {
    const end = start + Math.floor((items.length - start) / (count - index));
    if (end > start) {
      chunks.push(items.slice(start, end));
    }
    start = end;
  }
  return chunks;
}
