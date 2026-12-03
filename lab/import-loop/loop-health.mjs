#!/usr/bin/env node
// The loop's own scoreboard: what Cook effort turns into merged fixes, where
// the rest goes, and how long sites take. Every input is a file the loop
// already writes (`<slug>-scoreboard.jsonl`, `<slug>-p<N>-confirm/**/confirm.json`),
// so the numbers are reproducible from a runs directory.
//
//   node loop-health.mjs --runs <dir> [--since <ISO date>] [--json]
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const median = (values) => {
  const sorted = values.filter((v) => typeof v === 'number').sort((a, b) => a - b);
  return sorted.length ? sorted[Math.floor(sorted.length / 2)] : null;
};
const round = (n, digits = 1) => (n === null ? null : Math.round(n * 10 ** digits) / 10 ** digits);
const tally = (values) => Object.fromEntries(Object.entries(values.reduce((acc, v) => ({ ...acc, [v]: (acc[v] || 0) + 1 }), {})).sort((a, b) => b[1] - a[1]));
// Merged entries are `owner/repo#N`; Cook records carry pull request URLs.
const prKey = (ref) => { const m = String(ref).match(/([\w.-]+)\/([\w.-]+)(?:\/pull\/|#)(\d+)/); return m ? `${m[1]}/${m[2]}#${m[3]}` : String(ref); };
const repoOf = (ref) => prKey(ref).split('#')[0].split('/')[1] ?? 'unknown';

// rows: scoreboard lines; confirms: confirm.json documents.
export function loopHealth(rows, confirms) {
  const cooks = rows.flatMap((row) => row.cooks ?? []);
  const prs = new Set(cooks.map((c) => c.pr).filter(Boolean).map(prKey));
  const merged = [...new Set(rows.flatMap((row) => row.merged ?? []).map(prKey))];
  const cookMinutes = cooks.reduce((n, c) => n + (c.timing?.minutes ?? 0), 0);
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
    cook_hours: round(cookMinutes / 60),
    cook_hours_per_merged_fix: merged.length ? round(cookMinutes / 60 / merged.length, 2) : null,
    cooks_per_merged_fix: merged.length ? round(cooks.length / merged.length, 2) : null,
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

export function readRuns(runs, since = null) {
  const inWindow = (at) => !since || (at && at >= since);
  const rows = fs.readdirSync(runs).filter((f) => f.endsWith('-scoreboard.jsonl'))
    .flatMap((f) => fs.readFileSync(path.join(runs, f), 'utf8').split('\n').filter(Boolean).map((line) => ({ chain: f.replace(/-scoreboard\.jsonl$/, ''), ...JSON.parse(line) })))
    .filter((row) => inWindow(row.at));
  const confirms = [];
  for (const dir of fs.readdirSync(runs).filter((d) => d.endsWith('-confirm'))) {
    for (const entry of fs.readdirSync(path.join(runs, dir), { withFileTypes: true, recursive: true })) {
      if (entry.name !== 'confirm.json') continue;
      const file = path.join(entry.parentPath ?? entry.path, entry.name);
      if (inWindow(fs.statSync(file).mtime.toISOString())) confirms.push(JSON.parse(fs.readFileSync(file, 'utf8')));
    }
  }
  return { rows, confirms };
}

if (process.argv[1] === fileURLToPath(import.meta.url)) {
  const flag = (name) => { const i = process.argv.indexOf(`--${name}`); return i > 0 ? process.argv[i + 1] : null; };
  const runs = flag('runs');
  if (!runs) throw new Error('loop_health_argument_missing: --runs');
  const { rows, confirms } = readRuns(runs, flag('since'));
  const health = loopHealth(rows, confirms);
  console.log(process.argv.includes('--json') ? JSON.stringify(health, null, 2) : Object.entries(health).map(([k, v]) => `${k}: ${typeof v === 'object' && v ? JSON.stringify(v) : v}`).join('\n'));
}
