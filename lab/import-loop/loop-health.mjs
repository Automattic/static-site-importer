#!/usr/bin/env node
// The loop's own scoreboard: what Cook effort turns into merged fixes, where
// the rest goes, how long sites take, and which solves a human carried. Every
// file input is something the loop already writes (`<slug>-scoreboard.jsonl`,
// `<slug>-p<N>-confirm/**/confirm.json`, `interventions.jsonl`); the Cook pull
// requests' GitHub state and Homeboy history are read live at report time, so
// the numbers are reproducible from a runs directory.
//
//   node loop-health.mjs --runs <dir> [--since <ISO date>] [--json]
//
// The interventions half of the report answers the reliability question: the
// target is zero human interventions per solved site — a solve the loop earned
// on its own, not one a human carried.
import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';
import { gh } from './lib.mjs';
import { isEntry } from './entry.mjs';

const median = (values) => {
  const sorted = values.filter((v) => typeof v === 'number').sort((a, b) => a - b);
  return sorted.length ? sorted[Math.floor(sorted.length / 2)] : null;
};
const round = (n, digits = 1) => (n === null ? null : Math.round(n * 10 ** digits) / 10 ** digits);
const tally = (values) => Object.fromEntries(Object.entries(values.reduce((acc, v) => ({ ...acc, [v]: (acc[v] || 0) + 1 }), {})).sort((a, b) => b[1] - a[1]));
// Merged entries are `owner/repo#N`; Cook records carry pull request URLs.
const prKey = (ref) => { const m = String(ref).match(/([\w.-]+)\/([\w.-]+)(?:\/pull\/|#)(\d+)/); return m ? `${m[1]}/${m[2]}#${m[3]}` : String(ref); };
const repoOf = (ref) => prKey(ref).split('#')[0].split('/')[1] ?? 'unknown';
const prUrl = (ref) => { const [owner, name, n] = prKey(ref).split(/[#/]/); return `https://github.com/${owner}/${name}/pull/${n}`; };
// A chain slug is `<site>-s<N>`; its site is the slug without the chain number.
export const siteOf = (chain) => String(chain).replace(/-s\d+$/, '');

const mergedFixes = (rows) => [...new Set(rows.flatMap((row) => row.merged ?? []).map(prKey))];
const cookHoursOf = (row) => {
  // An explicitly unknown pass total stays unknown. Older scoreboards can
  // supply a total only if they recorded a complete set of Cook timings.
  if (row.cost && Object.hasOwn(row.cost, 'cook_hours')) return row.cost.cook_hours;
  if (!row.cooks?.every((c) => c.timing?.minutes != null)) return null;
  return row.cooks.reduce((n, c) => n + c.timing.minutes, 0) / 60;
};

// rows: scoreboard lines; confirms: confirm.json documents.
export function loopHealth(rows, confirms) {
  const counted = rows.filter((row) => Array.isArray(row.cooks));
  const cooks = counted.flatMap((row) => row.cooks);
  const prs = new Set(cooks.map((c) => c.pr).filter(Boolean).map(prKey));
  const merged = mergedFixes(rows);
  const timed = rows.map((row) => ({ row, hours: cookHoursOf(row) })).filter(({ hours }) => hours != null);
  const cookHours = timed.length ? timed.reduce((n, { hours }) => n + hours, 0) : null;
  const timedMerges = mergedFixes(timed.map(({ row }) => row)).length;
  const countedMerges = mergedFixes(counted).length;
  const noPr = cooks.filter((c) => !c.pr);
  const perIssueNoChange = tally(cooks.filter((c) => c.terminal === 'no_change').map((c) => c.issue));
  const perPr = tally(cooks.map((c) => c.pr).filter(Boolean));
  const refuted = confirms.flatMap((c) => c.refuted ?? []);
  const chains = new Set(rows.map((row) => row.chain ?? row.instance));
  const solved = rows.filter((row) => row.solved);
  return {
    passes: rows.length,
    chains: chains.size,
    solved_chains: solved.length,
    cooks: cooks.length,
    cook_hours: round(cookHours),
    cook_hours_per_merged_fix: timedMerges ? round(cookHours / timedMerges, 2) : null,
    cooks_per_merged_fix: countedMerges ? round(cooks.length / countedMerges, 2) : null,
    cost_coverage: {
      cook_hours: { passes: timed.length, merged_fixes: timedMerges },
      cooks: { passes: counted.length, merged_fixes: countedMerges },
    },
    unique_prs: prs.size,
    merged_fixes: merged.length,
    merged_by_repo: tally(merged.map(repoOf)),
    pr_merge_rate: prs.size ? round(merged.filter((m) => prs.has(m)).length / prs.size, 3) : null,
    cooks_without_pr: noPr.length,
    cooks_without_pr_share: cooks.length ? round(noPr.length / cooks.length, 3) : null,
    cooks_without_pr_by_cause: tally(noPr.map((c) => `${c.failure ?? c.outcome ?? 'unknown'}/${c.terminal ?? '-'}`)),
    // A no-change Cook repeated on the same issue added no new information.
    repeated_no_change: Object.fromEntries(Object.entries(perIssueNoChange).filter(([, n]) => n > 1)),
    reworked_prs: Object.values(perPr).filter((n) => n > 1).length,
    // Refutations of a head that was already refuted re-measure nothing new.
    refuted_remeasures: refuted.length - new Set(refuted.map((r) => `${r.pr} ${r.head}`)).size,
    cook_minutes_median: round(median(cooks.map((c) => c.timing?.minutes))),
    // Homeboy's schedule phase contains the provider run and dependency
    // hydration; only its remainder is waiting.
    cook_queue_minutes_median: round(median(cooks.map(({ timing }) => timing?.phases?.schedule == null ? undefined
      : Math.max(0, timing.phases.schedule - (timing.phases.provider ?? 0) - (timing.phases['stage.dependency_hydration'] ?? 0))))),
    cook_hydration_minutes_median: round(median(cooks.map((c) => c.timing?.phases?.['stage.dependency_hydration']))),
    pass_minutes_median: round(median(rows.map((row) => row.minutes))),
  };
}

// Every scoreboard line under a runs directory, with the chain it belongs to.
export const readBoards = (runs) => fs.readdirSync(runs).filter((f) => f.endsWith('-scoreboard.jsonl'))
  .flatMap((f) => fs.readFileSync(path.join(runs, f), 'utf8').split('\n').filter(Boolean).map((line) => ({ chain: f.replace(/-scoreboard\.jsonl$/, ''), ...JSON.parse(line) })));

export function readRuns(runs, since = null) {
  const inWindow = (at) => !since || (at && at >= since);
  const rows = readBoards(runs).filter((row) => inWindow(row.at));
  const confirms = [];
  for (const dir of fs.readdirSync(runs).filter((d) => d.endsWith('-confirm'))) {
    const chain = dir.match(/^(.*)-p\d+-confirm$/)?.[1] ?? null;
    for (const entry of fs.readdirSync(path.join(runs, dir), { withFileTypes: true, recursive: true })) {
      if (entry.name !== 'confirm.json') continue;
      const file = path.join(entry.parentPath ?? entry.path, entry.name);
      if (inWindow(fs.statSync(file).mtime.toISOString())) confirms.push({ chain, ...JSON.parse(fs.readFileSync(file, 'utf8')) });
    }
  }
  return { rows, confirms };
}

// The interventions ledger the ops scripts append to: one JSON object per
// line, `{at, action, slug, instance, by}`, `by: "supervisor"` for the
// supervisor's own relaunches and `"human"` for everything else.
export function readLedger(runs, since = null) {
  const file = path.join(runs, 'interventions.jsonl');
  if (!fs.existsSync(file)) return [];
  return fs.readFileSync(file, 'utf8').split('\n').filter(Boolean).flatMap((line) => {
    let entry;
    try { entry = JSON.parse(line); } catch { return []; }
    return !since || (entry.at && entry.at >= since) ? [entry] : [];
  });
}

// Homeboy's task history (`homeboy/agent-task-history/v1`) names each entry's
// candidate head (`candidate_head_sha`); a landing that `agent-task ship`
// completed is an entry with kind `landing` and state `merged`.
const entryHead = (entry) => entry.candidate_head_sha ?? entry.head ?? null;
const isMergedLanding = (entry) => entry.kind === 'landing' && entry.state === 'merged';

// The human interventions behind a window's chains: Cook pull requests that
// merged or moved a head outside the loop's records, plus the ledger's own
// lines. `pulls` maps each cooked pull request to its GitHub state at report
// time, `histories` to the Homeboy entries recorded for it (the CLI reads both
// live); pure, so the derivation is testable without the boundary.
export function humanInterventions({ rows, confirms, ledger = [], pulls = new Map(), histories = new Map(), since = null }) {
  const cookedBy = new Map();
  for (const row of rows) for (const cook of row.cooks ?? []) {
    const ref = cook.pr ? prKey(cook.pr) : null;
    if (!ref) continue;
    if (!cookedBy.has(ref)) cookedBy.set(ref, new Set());
    cookedBy.get(ref).add(row.chain);
  }
  // A merged loop PR is not a human merge when a confirm of a chain that
  // cooked it lists it merged, or Homeboy records its landing as merged.
  const landedByHomeboy = new Set([...histories].filter(([, entries]) => entries.some(isMergedLanding)).map(([url]) => prKey(url)));
  const loopLanded = (ref, chain) => landedByHomeboy.has(ref) || confirms.some((c) => (!c.chain || c.chain === chain) && (c.merged ?? []).some((m) => prKey(m) === ref));
  // Heads the loop itself recorded for a PR: its Cook publications and
  // landings in Homeboy, and the heads its confirms measured
  // (`confirmed[].head`, `refuted[].head`) and asked to merge (`merge[].sha`).
  const recordedHeads = (ref, chain, url) => {
    const heads = new Set((histories.get(url) ?? []).map(entryHead).filter(Boolean));
    for (const c of confirms) {
      if (c.chain && c.chain !== chain) continue;
      for (const verdict of [...(c.confirmed ?? []), ...(c.refuted ?? [])]) if (verdict.pr && prKey(verdict.pr) === ref && verdict.head) heads.add(verdict.head);
      for (const merge of c.merge ?? []) if (merge.sha && prKey(`${merge.github}#${merge.number}`) === ref) heads.add(merge.sha);
    }
    return heads;
  };
  const counts = () => ({ human_merges: 0, human_pushes: 0, human_launches: 0, human_cancels: 0 });
  const byChain = new Map(), bySite = new Map();
  const bump = (map, key, kind) => { const row = map.get(key) ?? counts(); row[kind]++; map.set(key, row); };
  const interventions = [], unverified = [];
  const inWindow = (at) => !since || (at && at >= since);
  for (const [ref, chains] of cookedBy) {
    const record = pulls.get(ref);
    if (!record) continue;
    const merged = record.state === 'MERGED' && inWindow(record.merged_at);
    for (const chain of chains) {
      const site = siteOf(chain);
      if (merged && !loopLanded(ref, chain)) {
        interventions.push({ kind: 'merge', chain, site, pr: record.url, merged_at: record.merged_at, evidence: `${record.url} merged ${record.merged_at} outside the loop: it is in no confirm.json merged list of a chain that cooked it and no landing entry records it merged` });
        bump(byChain, chain, 'human_merges'); bump(bySite, site, 'human_merges');
      }
      if (!record.head) continue;
      const heads = recordedHeads(ref, chain, record.url);
      if (!heads.size) unverified.push({ kind: 'push', chain, site, pr: record.url, sha: record.head, evidence: `${record.url} head ${record.head}: the boundary records no Cook publication or loop landing for it, so its head cannot be attributed` });
      else if (!heads.has(record.head)) {
        interventions.push({ kind: 'push', chain, site, pr: record.url, sha: record.head, evidence: `${record.url} head ${record.head} is neither a Cook publication nor a landing update recorded by the loop` });
        bump(byChain, chain, 'human_pushes'); bump(bySite, site, 'human_pushes');
      }
    }
  }
  // The ledger: the supervisor's own relaunches (`by: "supervisor"`) are not
  // interventions, and a site's first launch is setup, not an intervention.
  const firstLaunch = new Map();
  for (const line of ledger) {
    if (line.action !== 'launch' || !line.slug) continue;
    const site = siteOf(line.slug);
    if (!firstLaunch.has(site) || (line.at ?? '') < firstLaunch.get(site)) firstLaunch.set(site, line.at ?? '');
  }
  for (const line of ledger) {
    if (!['launch', 'cancel'].includes(line.action) || !line.slug) continue;
    if ((line.by ?? 'human') !== 'human') continue;
    const site = siteOf(line.slug);
    const kind = line.action === 'launch' ? 'human_launches' : 'human_cancels';
    if (line.action === 'launch' && (line.at ?? '') === firstLaunch.get(site)) continue;
    interventions.push({ kind: line.action, chain: line.slug, site, at: line.at ?? null, instance: line.instance ?? null, evidence: JSON.stringify(line) });
    bump(byChain, line.slug, kind); bump(bySite, site, kind);
  }
  const totals = counts();
  for (const row of bySite.values()) for (const kind of Object.keys(totals)) totals[kind] += row[kind];
  const total = totals.human_merges + totals.human_pushes + totals.human_launches + totals.human_cancels;
  const solvedSites = new Set(rows.filter((row) => row.solved).map((row) => siteOf(row.chain)));
  const withRows = (map, keys) => Object.fromEntries([...keys].sort().map((key) => {
    const row = map.get(key) ?? counts();
    return [key, { ...row, human_interventions: Object.values(row).reduce((a, b) => a + b, 0) }];
  }));
  const chainKeys = new Set([...rows.map((row) => row.chain), ...ledger.filter((l) => l.slug).map((l) => l.slug)]);
  const siteKeys = new Set([...chainKeys].map(siteOf));
  return {
    human_merges: totals.human_merges,
    human_pushes: totals.human_pushes,
    human_launches: totals.human_launches,
    human_cancels: totals.human_cancels,
    human_interventions: total,
    solved_sites: solvedSites.size,
    interventions_per_solved_site: solvedSites.size ? round(total / solvedSites.size, 2) : null,
    interventions_by_chain: withRows(byChain, chainKeys),
    interventions_by_site: withRows(bySite, siteKeys),
    interventions,
    unverified_heads: unverified,
  };
}

// The live boundary, read at report time: GitHub for a pull request's state
// and head, Homeboy for the Cook publications and landings it recorded for it.
const ghPr = (url) => JSON.parse(gh('pr', 'view', url, '--json', 'state,mergedAt,headRefOid'));
const historyOf = (url) => {
  try {
    const data = JSON.parse(execFileSync('homeboy', ['agent-task', 'history', '--task-url', url, '--limit', '100'], { encoding: 'utf8', maxBuffer: 64 << 20, stdio: ['ignore', 'pipe', 'ignore'] })).data;
    return Array.isArray(data?.entries) ? data.entries : [];
  } catch { return []; }
};

if (isEntry(import.meta.url)) {
  const flag = (name) => { const i = process.argv.indexOf(`--${name}`); return i > 0 ? process.argv[i + 1] : null; };
  const runs = flag('runs');
  if (!runs) throw new Error('loop_health_argument_missing: --runs');
  const since = flag('since');
  const { rows, confirms } = readRuns(runs, since);
  const cooked = new Map();
  for (const row of rows) for (const cook of row.cooks ?? []) if (cook.pr) cooked.set(prKey(cook.pr), prUrl(cook.pr));
  const pulls = new Map(), histories = new Map(), boundaryErrors = [];
  for (const [ref, url] of cooked) {
    try {
      const view = ghPr(url);
      pulls.set(ref, { url, state: view.state ?? null, merged_at: view.mergedAt ?? null, head: view.headRefOid ?? null });
    } catch (error) {
      pulls.set(ref, { url, state: null, merged_at: null, head: null });
      boundaryErrors.push(`${url}: ${String(error.message).split('\n')[0]}`);
    }
    histories.set(url, historyOf(url));
  }
  const health = { ...loopHealth(rows, confirms), ...humanInterventions({ rows, confirms, ledger: readLedger(runs, since), pulls, histories, since }) };
  if (boundaryErrors.length) health.boundary_errors = boundaryErrors;
  console.log(process.argv.includes('--json') ? JSON.stringify(health, null, 2) : Object.entries(health).map(([k, v]) => {
    if (v == null && k.endsWith('_per_merged_fix')) return `${k}: unknown`;
    return `${k}: ${typeof v === 'object' && v ? JSON.stringify(v) : v}`;
  }).join('\n'));
}
