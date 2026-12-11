// Search a monotone first-parent range. The current pass supplies the bad upper
// bound; verify both sides of the final boundary before attributing anything.
export async function bisectSearch(commits, prev, probe, regressed, baseline = false, onRange = () => {}) {
  const probes = new Map([[prev, Promise.resolve(baseline)]]);
  let low = 0;
  let high = commits.length - 1;
  const at = (commit) => {
    if (!probes.has(commit)) probes.set(commit, Promise.resolve().then(() => probe(commit)));
    return probes.get(commit);
  };
  try {
    if (!commits.length) throw new Error('no non-release commits');
    while (low < high) {
      onRange({ prev: low ? commits[low - 1] : prev, cur: commits[high] });
      const mid = Math.floor((low + high) / 2);
      if (regressed(await at(commits[mid]))) high = mid;
      else low = mid + 1;
    }
    const parent = low ? commits[low - 1] : prev;
    onRange({ prev: parent, cur: commits[low] });
    const [before, after] = await Promise.all([at(parent), at(commits[low])]);
    if (regressed(before) || !regressed(after)) throw new Error('boundary does not reproduce');
    return { status: 'complete', commit: commits[low], parent, before, after };
  } catch (error) {
    return { status: 'inconclusive', reason: error.message, range: { prev: low ? commits[low - 1] : prev, cur: commits[high] } };
  }
}

export function bisectDecision(previous, current, signatures, counts) {
  const engine = 'blocks-engine';
  const importer = 'static-site-importer';
  const client = 'data-liberation-agent';
  const changed = (repo) => previous[repo] && current[repo] && previous[repo] !== current[repo];
  const metadata = changed(client) ? { unprobeable: [client] } : {};
  const skip = (reason) => ({ status: 'skipped', reason, ...metadata });
  if (!signatures?.length) return skip('no added blockers');
  if (!previous[engine]) return skip('no previous trunk');
  const searchable = [engine, importer].filter(changed);
  if (!searchable.length) return skip('no searchable base changed');
  let [repo] = searchable;
  if (searchable.length === 2) {
    if (!counts) return { status: 'needs_attribution', ...metadata };
    // Progress can also flag increased excess at the same count. Matching
    // the previous counts is not evidence of added occurrences.
    if (signatures.every((s) => counts[s.signature] >= s.after && counts[s.signature] > s.before)) repo = importer;
    else if (!signatures.every((s) => counts[s.signature] === s.before)) {
      return { status: 'inconclusive', reason: 'attribution probe matched neither the previous counts nor all added occurrences', ...metadata };
    }
  }
  return { repo, prev: previous[repo], cur: current[repo], ...metadata };
}
