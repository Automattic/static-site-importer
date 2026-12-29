#!/usr/bin/env node
// Frozen-corpus check for trusted open pull requests, outside the import loop.
//
// This script replays allowlisted same-repository transformer and importer
// pull requests and posts the verdict as the commit status
// `import-loop/corpus`. Run it on a cadence (corpus-pr.json) on the machine
// that holds the corpus; each head is measured once, and a regressed cell is
// rechecked on the head and its trunk baseline so flicker is reported as flaky
// and a cell trunk shows too as pre-existing on trunk.
// Heads a loop confirm is shipping (lib.mjs waitingLandings) are measured
// first, then ready pull requests, then drafts. In queue order, transformer
// and importer heads replay --concurrency at a time, and tools heads run
// alone, sharing the base tree's evaluations.
// A head (or parallel group) starts only if its estimate fits --budget-minutes.
//
// Usage: node corpus-pr.mjs --corpus <dir> --runs <dir> [--sites a,b] [--max N] [--concurrency N] [--budget-minutes N] [--wp-version <version>] [--dry-run]
import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { parseArgs } from 'node:util';
import { prepareCorpusCheck, corpusStatus } from './corpus-check.mjs';
import { toolsGate, touchesToolsNotCandidate } from './gates/tools.mjs';
import { TOOLS_PATHS } from './tools-paths.mjs';
import { CORPUS_CONTEXT, gh, headDir, mergedHead, PR_TRUST_FIELDS, repoClone, toolsTargetSignatures, treeAt, trustedAccounts, trustedPullRequest, waitingLandings } from './lib.mjs';
import { isEntry } from './entry.mjs';
import { gitNetwork } from './git-network.mjs';
import { declareSite } from './public-text.mjs';
import { claimWork, CORPUS_WORK } from './retain.mjs';
import { useWordPress } from './studio.mjs';

export const CONTEXT = CORPUS_CONTEXT;
const here = path.dirname(fileURLToPath(import.meta.url));

// Whether a pull request's changed files reach the candidate the corpus imports with.
export const touchesCandidate = (files, paths) => (files || []).some(({ path: file }) => paths.some((p) => file === p || file.startsWith(`${p}/`)));

export const corpusPullRequests = (prs, github, allowlist) => prs.filter((pr) => trustedPullRequest(pr, github, allowlist));

const log = (...a) => console.error(`[corpus-pr] ${a.join(' ')}`);

// The order heads are measured in: heads a loop confirm is waiting to ship
// (landings: [{repo, head}]) first, then ready pull requests, then drafts;
// each group longest waiting first.
// pending: [{repo: {github}, pr: {headRefOid, isDraft}, waitingSince}].
export function orderPending(pending, landings = []) {
  const waiting = new Set(landings.map((l) => `${l.repo}@${l.head}`));
  const rank = (h) => {
    if (waiting.has(`${h.repo.github}@${h.pr.headRefOid}`)) return 0;
    return h.pr.isDraft ? 2 : 1;
  };
  return [...pending].sort((a, b) => rank(a) - rank(b) || Date.parse(a.waitingSince) - Date.parse(b.waitingSince));
}

// With cached base evaluations, Lab tools heads took 10–15 minutes (#4046).
const TOOLS_HEAD_DEFAULT_MS = 20 * 60_000;
// Recent product replays took up to 28 minutes per head. Budget per parallel
// group, not per head, and raise the estimate if a group takes longer here.
const PRODUCT_GROUP_DEFAULT_MS = 30 * 60_000;

export function toolsHeadEstimate(args, runHomeboy = (...argv) => JSON.parse(execFileSync('homeboy', argv, {
  encoding: 'utf8', timeout: 1000, maxBuffer: 8 << 20, stdio: ['ignore', 'pipe', 'ignore'],
})).data) {
  let recent;
  try {
    recent = runHomeboy('runs', 'list', '--kind', 'workflow').entities
      .filter((run) => run.workflow === 'import-corpus-pr' && run.status === 'succeeded')
      .sort((a, b) => b.created_at_ms - a.created_at_ms).slice(0, 5);
  } catch { return TOOLS_HEAD_DEFAULT_MS; } // Standalone runs need no Homeboy history.
  const seconds = [];
  for (const { instance } of recent) {
    try {
      const { inputs, steps } = runHomeboy('runs', 'show', instance, '--format', 'json');
      if (inputs?.corpus !== args.corpus || inputs?.runs_dir !== args.runs || (inputs?.sites || '') !== (args.sites || '') || (inputs?.wp_version || '') !== (args['wp-version'] || '')) continue;
      const replay = steps.find((step) => step.key?.split('/')[1] === 'replay' && step.status === 'succeeded');
      for (const head of replay?.output?.measured || []) {
        if (head.description?.startsWith('tools: ') && ['success', 'failure'].includes(head.state) && Number.isFinite(head.seconds) && head.seconds > 0) seconds.push(head.seconds);
      }
    } catch { /* Skip an unavailable record without discarding other samples. */ }
  }
  // Use the upper median with 25% headroom rather than the slowest replay.
  seconds.sort((a, b) => a - b);
  return seconds.length ? seconds[Math.floor(seconds.length / 2)] * 1000 * 1.25 : TOOLS_HEAD_DEFAULT_MS;
}

// Walk the queue once. Tools heads run alone, while consecutive product heads
// share a check and run in groups up to concurrency. Never start past the first
// head that does not fit, or post a status for anything we did not start.
export async function admitHeads(heads, { deadline, toolsMs = TOOLS_HEAD_DEFAULT_MS, productMs = PRODUCT_GROUP_DEFAULT_MS, concurrency = 1, measureTools, measureProduct, now = Date.now }) {
  let i = 0;
  while (i < heads.length) {
    const head = heads[i];
    const start = now();
    if (start + (head.tools ? toolsMs : productMs) > deadline) break;
    if (head.tools) {
      await measureTools(head);
      const duration = now() - start;
      head.seconds = duration / 1000;
      if (head.status?.state !== 'error') toolsMs = Math.max(toolsMs, duration);
      i++;
    } else {
      const first = i++;
      while (i < heads.length && i - first < concurrency && !heads[i].tools) i++;
      await measureProduct(heads.slice(first, i));
      productMs = Math.max(productMs, now() - start);
    }
  }
  return heads.slice(i);
}

// Blocks Engine trunk tip, the latest importer release and a bare WordPress,
// as the corpus measures every head against them. `claims` holds each tree of the
// work directory this run uses, before it looks for one an earlier run left, so
// a pass scored meanwhile does not remove it (retain.mjs).
export function trunkSetup(runsDir, workName = CORPUS_WORK) {
  const repos = JSON.parse(fs.readFileSync(path.join(here, 'repos.json'), 'utf8'));
  const runs = path.resolve(runsDir), work = path.join(runs, workName);
  fs.mkdirSync(work, { recursive: true });
  const claims = claimWork(work);
  // Clones are fetched once per run; trunk is the transformer every importer head runs on.
  const clone = (name) => repoClone(repos[name].github, runs);
  const tip = (name) => { gitNetwork(['-C', clone(name), 'fetch', '-q', 'origin', repos[name].branch]); return execFileSync('git', ['-C', clone(name), 'rev-parse', 'FETCH_HEAD'], { encoding: 'utf8' }).trim(); };
  const be = repos['blocks-engine'], trunk = tip('blocks-engine');
  const trunkDir = treeAt(trunk, claims.hold(path.join(work, `trunk-${trunk.slice(0, 12)}`)), { clone: clone('blocks-engine'), paths: be.candidate.paths });
  const zip = path.join(work, 'static-site-importer.zip');
  const release = execFileSync('bash', [path.join(here, 'ssi-release.sh'), zip], { encoding: 'utf8', env: { ...process.env, SSI_ZIP: '' } }).trim().split('\n').pop();
  const triage = { trunk, bases: { 'static-site-importer': release }, transformer: path.join(trunkDir, be.candidate.paths[0]), reimport: { ssi_zip: zip } };
  return { repos, work, claims, clone, tip, trunk, release, triage };
}

async function main() {
  const started = Date.now();
  const { values: args } = parseArgs({ options: { corpus: { type: 'string' }, runs: { type: 'string' }, sites: { type: 'string' }, max: { type: 'string' }, concurrency: { type: 'string' }, 'budget-minutes': { type: 'string' }, 'wp-version': { type: 'string' }, 'dry-run': { type: 'boolean' } } });
  if (!args.corpus || !args.runs) throw new Error('usage: corpus-pr.mjs --corpus <dir> --runs <dir> [--sites a,b] [--max N] [--concurrency N] [--budget-minutes N] [--wp-version <version>] [--dry-run]');
  // Every replay and baseline runs one WordPress version (empty: the loop's pin).
  useWordPress(args['wp-version']);
  // Results name every other corpus site by its id already (corpus-sites.mjs).
  declareSite({ site: null });
  const concurrency = Number(args.concurrency || 2);
  if (!Number.isInteger(concurrency) || concurrency < 1) throw new Error('--concurrency must be a positive integer');
  const deadline = args['budget-minutes'] ? started + Number(args['budget-minutes']) * 60_000 : Infinity;
  if (Number.isNaN(deadline)) throw new Error('--budget-minutes must be a number');
  const { repos, work, claims, clone, tip, trunk, release, triage } = trunkSetup(args.runs);
  const replayOut = claims.hold(fs.mkdtempSync(path.join(work, 'replay-')));
  log(`replay work directory: ${replayOut}`);
  const keptPaths = [];
  const onKept = (dir) => { keptPaths.push(dir); log(`kept replay evidence: ${dir}`); };

  // Collect unmeasured heads; measure at most --max in queue order.
  const pending = [];
  const allowlist = trustedAccounts();
  for (const [name, repo] of Object.entries(repos)) {
    if (!['transformer', 'importer'].includes(repo.candidate.slot)) continue;
    const prs = JSON.parse(gh('pr', 'list', '-R', repo.github, '--state', 'open', '--base', repo.branch, '--limit', '200', '--json', `number,headRefOid,isDraft,url,files,body,closingIssuesReferences,${PR_TRUST_FIELDS}`));
    for (const pr of corpusPullRequests(prs, repo.github, allowlist)) {
      const statuses = JSON.parse(gh('api', `repos/${repo.github}/commits/${pr.headRefOid}/statuses?per_page=100`));
      // A verdict stands; a replay that could not measure (`error`) runs again.
      // GitHub lists a commit's statuses newest first.
      const tools = name === 'static-site-importer' && touchesToolsNotCandidate(pr.files, repo.candidate.paths);
      const prior = statuses.find((s) => s.context === CONTEXT);
      // Recheck tools heads previously given a no-op importer status
      // ("nothing to replay"), including those that also change docs.
      if (['success', 'failure'].includes(prior?.state) && (!tools || prior.description?.startsWith('tools: '))) continue;
      // A head that changes none of the candidate's paths imports exactly as
      // its base does: a replay measures only noise, so it passes unreplayed.
      if (!tools && !touchesCandidate(pr.files, repo.candidate.paths)) {
        log(pr.url, 'changes no candidate path; not replayed');
        if (!args['dry-run']) gh('api', `repos/${repo.github}/statuses/${pr.headRefOid}`, '-f', 'state=success', '-f', `context=${CONTEXT}`, '-f', `description=changes no ${repo.candidate.slot} path; nothing to replay`);
        continue;
      }
      // A head waits from its commit, or from its last unfinished attempt, so
      // one that keeps failing to measure does not hold the front of the queue.
      const committed = JSON.parse(gh('api', `repos/${repo.github}/commits/${pr.headRefOid}`)).commit.committer.date;
      pending.push({ name, repo, pr, tools, waitingSince: prior && Date.parse(prior.created_at) > Date.parse(committed) ? prior.created_at : committed });
    }
  }
  const landings = waitingLandings(args.runs);
  const ordered = orderPending(pending, landings);
  const max = Number(args.max || 4);
  const shipping = ordered.filter((h) => landings.some((l) => l.repo === h.repo.github && l.head === h.pr.headRefOid)).length;
  log(`${pending.length} unmeasured heads (${shipping} a confirm is shipping); measuring up to ${max}, ${concurrency} at a time, at trunk ${trunk.slice(0, 8)} and ${release}`);
  const bases = { 'static-site-importer': tip('static-site-importer') };
  const heads = [];
  for (const { name, repo, pr, tools } of ordered) {
    if (heads.length >= max) break;
    const base = name === 'blocks-engine' ? trunk : bases[name];
    claims.hold(headDir({ repo: name }, pr, { base, work }));
    const dir = mergedHead({ repo: name }, pr, { clone: clone(name), candidate: tools ? { paths: TOOLS_PATHS } : repo.candidate, base, work });
    // A head that conflicts with its base cannot ship as is; GitHub reports that conflict itself.
    if (!fs.existsSync(dir)) { log(pr.url, 'conflicts with its base; skipped'); continue; }
    const verdict = { failing: [], reasons: [] };
    // The importer sources the head was merged onto: its recheck compares it with them (baseRecheck).
    const importerBase = tools || repo.candidate.slot !== 'importer' ? {} : { importerBase: treeAt(base, claims.hold(path.join(work, `importer-${base.slice(0, 12)}`)), { clone: clone(name), paths: repo.candidate.paths }) };
    heads.push({ verdict, key: pr.url, pr, repo, dir, tools, ...(repo.candidate.slot === 'transformer' ? { transformer: path.join(dir, repo.candidate.paths[0]) } : { transformer: triage.transformer, importer: dir, ...importerBase }) });
  }
  // A head gets `pending` when its measurement starts, so an unstarted head keeps no stale status.
  const post = (head, state, description) => { if (!args['dry-run']) gh('api', `repos/${head.repo.github}/statuses/${head.pr.headRefOid}`, '-f', `state=${state}`, '-f', `context=${CONTEXT}`, '-f', `description=${description}`); };
  const replaying = (head) => post(head, 'pending', 'replaying the frozen capture corpus');
  const finish = (head, sites) => {
    head.status = corpusStatus(head.verdict, sites);
    if (head.tools) head.status.description = `tools: ${head.status.description}`.slice(0, 140);
    log(head.key, head.status.state, head.status.description);
    post(head, head.status.state, head.status.description);
    fs.rmSync(head.dir, { recursive: true, force: true });
  };
  const summary = { status: 'checked', heads: [] };
  let check;
  const toolsBase = path.resolve(here, '../..');
  const deferred = await admitHeads(heads, {
    deadline, concurrency,
    toolsMs: Number.isFinite(deadline) && heads.some((h) => h.tools) ? toolsHeadEstimate(args) : undefined,
    measureProduct: async (group) => {
      group.forEach(replaying);
      const start = Date.now(), prior = summary.heads.length;
      check ??= prepareCorpusCheck({ corpus: args.corpus, sites: args.sites, triage, here, log, summary, replayOut, onKept });
      await check(group, concurrency);
      const times = new Map(summary.heads.slice(prior).map((h) => [h.pr, h.seconds]));
      for (const head of group) {
        head.seconds = times.get(head.key) ?? (Date.now() - start) / 1000;
        finish(head, summary.sites || []);
      }
    },
    measureTools: async (head) => {
      replaying(head);
      try {
        // The measured targets the head repairs, from its trusted linked or
        // closed issue: their allowed change is not a corpus difference.
        const targets = toolsTargetSignatures(head.pr, head.repo.github, allowlist);
        if (targets.length) log(head.key, `tools target ${targets.join(', ')}`);
        const result = await toolsGate({ base: toolsBase, candidate: head.dir, corpus: args.corpus, sites: args.sites, transformer: triage.transformer, zip: triage.reimport.ssi_zip, replayOut, targets });
        if (result.kept_path) onKept(result.kept_path);
        const failing = result.corpus.filter((r) => r.differences.length).map((r) => ({ site: r.site, cells: r.differences }));
        if (failing.length) head.verdict.failing.push({ corpus: failing });
        for (const { site, cells } of failing) log(head.key, `tools ${site}:`, cells.join('; '));
        const flaky = result.corpus.filter((r) => r.flaky.length).map((r) => ({ site: r.site, cells: r.flaky }));
        if (flaky.length) head.verdict.flaky = [...(head.verdict.flaky || []), ...flaky];
        for (const { site, cells } of flaky) log(head.key, `tools ${site} flaky:`, cells.join('; '));
        const preexisting = result.corpus.filter((r) => r.preexisting?.length).map((r) => ({ site: r.site, cells: r.preexisting }));
        if (preexisting.length) head.verdict.preexisting = [...(head.verdict.preexisting || []), ...preexisting];
        for (const { site, cells } of preexisting) log(head.key, `tools ${site} pre-existing on trunk:`, cells.join('; '));
        for (const r of result.corpus.filter((r) => r.errors.length)) head.verdict.reasons.push(`${r.site}: ${r.errors.join('; ')}`);
        head.toolsSites = result.corpus.map((r) => r.site);
        if (!result.pass && !head.verdict.failing.length && !head.verdict.reasons.length) head.verdict.reasons.push('tools gate did not measure the corpus');
      } catch (error) { head.verdict.reasons.push(error.message); }
      finish(head, head.toolsSites || []);
    },
  });
  for (const head of deferred) {
    log(head.key, 'deferred: the next measurement in queue order does not fit the remaining budget');
    fs.rmSync(head.dir, { recursive: true, force: true });
  }
  const output = {
    trunk, release, pending: pending.length,
    measured: heads.filter((h) => h.status).map((h) => ({ pr: h.key, ...h.status, seconds: h.seconds, structure: h.verdict.structure || [] })),
    deferred: deferred.map((h) => h.key),
    corpus: summary,
    kept_paths: keptPaths,
  };
  if (!fs.readdirSync(replayOut).length) fs.rmdirSync(replayOut);
  else output.replay_dir = replayOut;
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
if (isEntry(import.meta.url)) await main();
