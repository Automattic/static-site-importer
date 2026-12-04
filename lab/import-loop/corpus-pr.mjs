#!/usr/bin/env node
// Frozen-corpus check for trusted open pull requests, outside the import loop.
//
// This script replays allowlisted same-repository transformer and importer
// pull requests and posts the verdict as the commit status
// `import-loop/corpus`. Run it on a cadence (corpus-pr.json) on the machine
// that holds the corpus; each head is measured once, and a regressed cell is
// rechecked on the head and its trunk baseline so flicker is reported as flaky.
//
// Usage: node corpus-pr.mjs --corpus <dir> --runs <dir> [--sites a,b] [--max N] [--dry-run]
import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { parseArgs } from 'node:util';
import { corpusCheck } from './corpus-check.mjs';
import { TOOLS_PATH, toolsGate, toolsOnly } from './gates/tools.mjs';
import { metricSummary } from './corpus-metrics.mjs';
import { CORPUS_CONTEXT, gh, mergedHead, PR_TRUST_FIELDS, repoClone, trustedAccounts, trustedPullRequest } from './lib.mjs';

export const CONTEXT = CORPUS_CONTEXT;
const here = path.dirname(fileURLToPath(import.meta.url));

// The status a replay verdict posts: GitHub caps descriptions at 140 characters.
// Structure and weight that moved against the trunk baseline follow the cell verdict.
// Cells that flipped between runs (corpus-check.mjs) are counted as flaky, never failing.
export function corpusStatus({ failing, reasons, structure = [], flaky = [] }, sites) {
  const regressed = failing.flatMap((f) => f.corpus || []);
  const moved = structure.length ? `; ${metricSummary(structure)}` : '';
  const flickered = flaky.length ? ` (${flaky.reduce((n, f) => n + f.cells.length, 0)} flaky: ${flaky.map((f) => f.site).join(', ')})` : '';
  if (regressed.length) return { state: 'failure', description: `worse on ${regressed.map((r) => `${r.site} (${r.cells.length})`).join(', ')}${flickered}${moved}`.slice(0, 140) };
  if (reasons.length) return { state: 'error', description: reasons[0].slice(0, 140) };
  return { state: 'success', description: `no regression on ${sites.length} corpus sites${flickered}${moved}`.slice(0, 140) };
}

// Whether a pull request's changed files reach the candidate the corpus imports with.
export const touchesCandidate = (files, paths) => (files || []).some(({ path: file }) => paths.some((p) => file === p || file.startsWith(`${p}/`)));

export const corpusPullRequests = (prs, github, allowlist) => prs.filter((pr) => trustedPullRequest(pr, github, allowlist));

const log = (...a) => console.error(`[corpus-pr] ${a.join(' ')}`);

// Blocks Engine trunk tip, the latest importer release and a bare WordPress,
// as the corpus measures every head against them.
export function trunkSetup(runsDir, workName = 'corpus-pr') {
  const repos = JSON.parse(fs.readFileSync(path.join(here, 'repos.json'), 'utf8'));
  const runs = path.resolve(runsDir), work = path.join(runs, workName);
  fs.mkdirSync(work, { recursive: true });
  // Clones are fetched once per run; trunk is the transformer every importer head runs on.
  const clone = (name) => repoClone(repos[name].github, runs);
  const tip = (name) => { execFileSync('git', ['-C', clone(name), 'fetch', '-q', 'origin', repos[name].branch]); return execFileSync('git', ['-C', clone(name), 'rev-parse', 'FETCH_HEAD'], { encoding: 'utf8' }).trim(); };
  const be = repos['blocks-engine'], trunk = tip('blocks-engine');
  const trunkDir = path.join(work, `trunk-${trunk.slice(0, 12)}`);
  if (!fs.existsSync(trunkDir)) execFileSync('bash', [path.join(here, 'gates', 'merge-onto.sh'), clone('blocks-engine'), trunk, trunk, trunkDir, ...be.candidate.paths]);
  const zip = path.join(work, 'static-site-importer.zip');
  const release = execFileSync('bash', [path.join(here, 'ssi-release.sh'), zip], { encoding: 'utf8', env: { ...process.env, SSI_ZIP: '' } }).trim().split('\n').pop();
  const triage = { trunk, bases: { 'static-site-importer': release }, transformer: path.join(trunkDir, be.candidate.paths[0]), reimport: { ssi_zip: zip } };
  return { repos, work, clone, tip, trunk, release, triage };
}

async function main() {
  const { values: args } = parseArgs({ options: { corpus: { type: 'string' }, runs: { type: 'string' }, sites: { type: 'string' }, max: { type: 'string' }, 'dry-run': { type: 'boolean' } } });
  if (!args.corpus || !args.runs) throw new Error('usage: corpus-pr.mjs --corpus <dir> --runs <dir> [--sites a,b] [--max N] [--dry-run]');
  const { repos, work, clone, tip, trunk, release, triage } = trunkSetup(args.runs);

  // Heads not yet measured, most recently updated first, at most --max per run.
  const pending = [];
  const allowlist = trustedAccounts();
  for (const [name, repo] of Object.entries(repos)) {
    if (!['transformer', 'importer'].includes(repo.candidate.slot)) continue;
    const prs = JSON.parse(gh('pr', 'list', '-R', repo.github, '--state', 'open', '--base', repo.branch, '--limit', '200', '--json', `number,headRefOid,url,updatedAt,files,${PR_TRUST_FIELDS}`));
    for (const pr of corpusPullRequests(prs, repo.github, allowlist)) {
      const statuses = JSON.parse(gh('api', `repos/${repo.github}/commits/${pr.headRefOid}/statuses?per_page=100`));
      // A verdict stands; a replay that could not measure (`error`) runs again.
      // GitHub lists a commit's statuses newest first.
      const tools = name === 'static-site-importer' && toolsOnly(pr.files);
      const prior = statuses.find((s) => s.context === CONTEXT);
      // Recheck tools heads previously given a no-op importer status.
      if (['success', 'failure'].includes(prior?.state) && (!tools || prior.description?.startsWith('tools: '))) continue;
      // A head that changes none of the candidate's paths imports exactly as
      // its base does: a replay measures only noise, so it passes unreplayed.
      if (!tools && !touchesCandidate(pr.files, repo.candidate.paths)) {
        log(pr.url, 'changes no candidate path; not replayed');
        if (!args['dry-run']) gh('api', `repos/${repo.github}/statuses/${pr.headRefOid}`, '-f', 'state=success', '-f', `context=${CONTEXT}`, '-f', `description=changes no ${repo.candidate.slot} path; nothing to replay`);
        continue;
      }
      pending.push({ name, repo, pr, tools });
    }
  }
  pending.sort((a, b) => b.pr.updatedAt.localeCompare(a.pr.updatedAt));
  const max = Number(args.max || 4);
  log(`${pending.length} unmeasured heads; measuring up to ${max} at trunk ${trunk.slice(0, 8)} and ${release}`);
  const bases = { 'static-site-importer': tip('static-site-importer') };
  const heads = [];
  for (const { name, repo, pr, tools } of pending) {
    if (heads.length >= max) break;
    const base = name === 'blocks-engine' ? trunk : bases[name];
    const dir = mergedHead({ repo: name }, pr, { clone: clone(name), candidate: tools ? { paths: [TOOLS_PATH] } : repo.candidate, base, work });
    // A head that conflicts with its base cannot ship as is; GitHub reports that conflict itself.
    if (!fs.existsSync(dir)) { log(pr.url, 'conflicts with its base; skipped'); continue; }
    const verdict = { failing: [], reasons: [] };
    heads.push({ verdict, key: pr.url, pr, repo, dir, tools, ...(repo.candidate.slot === 'transformer' ? { transformer: path.join(dir, repo.candidate.paths[0]) } : { transformer: triage.transformer, importer: dir }) });
    if (!args['dry-run']) gh('api', `repos/${repo.github}/statuses/${pr.headRefOid}`, '-f', 'state=pending', '-f', `context=${CONTEXT}`, '-f', 'description=replaying the frozen capture corpus');
  }
  const { summary } = corpusCheck({ corpus: args.corpus, sites: args.sites, triage, here, log: (...a) => log(...a), heads: heads.filter((h) => !h.tools) });
  for (const head of heads) {
    if (head.tools) {
      try {
        const result = await toolsGate({ base: path.resolve(here, '../..'), candidate: head.dir, corpus: args.corpus, sites: args.sites, transformer: triage.transformer, zip: triage.reimport.ssi_zip });
        const failing = result.corpus.filter((r) => r.differences.length).map((r) => ({ site: r.site, cells: r.differences }));
        if (failing.length) head.verdict.failing.push({ corpus: failing });
        for (const { site, cells } of failing) log(head.key, `tools ${site}:`, cells.join('; '));
        const flaky = result.corpus.filter((r) => r.flaky.length).map((r) => ({ site: r.site, cells: r.flaky }));
        if (flaky.length) head.verdict.flaky = [...(head.verdict.flaky || []), ...flaky];
        for (const { site, cells } of flaky) log(head.key, `tools ${site} flaky:`, cells.join('; '));
        for (const r of result.corpus.filter((r) => r.errors.length)) head.verdict.reasons.push(`${r.site}: ${r.errors.join('; ')}`);
        head.toolsSites = result.corpus.map((r) => r.site);
        if (!result.pass && !head.verdict.failing.length && !head.verdict.reasons.length) head.verdict.reasons.push('tools gate did not measure the corpus');
      } catch (error) { head.verdict.reasons.push(error.message); }
    }
    head.status = corpusStatus(head.verdict, head.toolsSites || summary.sites || []);
    if (head.tools) head.status.description = `tools: ${head.status.description}`.slice(0, 140);
    const status = head.status;
    log(head.key, status.state, status.description);
    if (!args['dry-run']) gh('api', `repos/${head.repo.github}/statuses/${head.pr.headRefOid}`, '-f', `state=${status.state}`, '-f', `context=${CONTEXT}`, '-f', `description=${status.description}`);
    fs.rmSync(head.dir, { recursive: true, force: true });
  }
  const output = { trunk, release, pending: pending.length, measured: heads.map((h) => ({ pr: h.key, ...h.status, structure: h.verdict.structure || [] })), corpus: summary };
  const notify = !args['dry-run'] && baselineDownNotice(summary);
  fs.writeFileSync(process.env.HOMEBOY_STEP_OUTPUT || '/dev/stdout', `${JSON.stringify(notify ? { ...output, notify } : output)}\n`);
}

// Without a baseline every measured head posts `error`, so no pull request
// can pass the corpus gate. Announce that once per baseline (trunk and
// importer release), through the step's `notify` output, not every run.
export function baselineDownNotice(summary) {
  if (summary.status !== 'checked' || !summary.baseline || summary.sites?.length) return null;
  const marker = `${summary.baseline}.down-reported`;
  if (fs.existsSync(marker)) return null;
  fs.writeFileSync(marker, new Date().toISOString());
  const why = (summary.unbaselined || []).join('; ').slice(0, 1500);
  return { title: 'Import loop corpus gate is down', body: `No corpus baseline could be recorded at ${path.basename(summary.baseline)}, so every pull request's import-loop/corpus status is \`error\` until one is. Unmeasured: ${why}` };
}
if (process.argv[1] && path.resolve(process.argv[1]) === fileURLToPath(import.meta.url)) await main();
