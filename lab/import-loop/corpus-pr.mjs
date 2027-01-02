#!/usr/bin/env node
// Corpus check for trusted open pull requests and Blocks Engine releases.
//
// This script replays allowlisted same-repository transformer and importer
// pull requests and posts the verdict as the commit status
// `import-loop/corpus`. Run it on a cadence (corpus-pr.json) on the machine
// that holds the corpus; each head is measured once, and a regressed cell is
// rechecked on the head and its trunk baseline so flicker is reported as flaky
// and a cell trunk shows too as pre-existing on trunk.
// A release request reuses a matching green measurement or runs alone against
// its last release tag, before heads a loop confirm is shipping (lib.mjs
// waitingLandings), ready PRs and drafts.
// Transformer and importer PR heads replay --concurrency at a time, and
// tools and capture client heads run alone, sharing base measurements.
// A head (or parallel group) starts only if its estimate fits --budget-minutes.
//
// Usage: node corpus-pr.mjs --corpus <dir> --runs <dir> [--sites a,b] [--max N] [--concurrency N] [--budget-minutes N] [--wp-version <version>] [--measure releases|pull-requests] [--dry-run]
import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { parseArgs } from 'node:util';
import { prepareCorpusCheck, corpusStatus } from './corpus-check.mjs';
import { corpusMeasurements } from './corpus-measurements.mjs';
import { clientCorpus, clientRepo, clientStatus, CLIENT_HEAD_ESTIMATE_MS, touchesClient } from './client-corpus.mjs';
import { toolsGate, touchesToolsNotCandidate } from './gates/tools.mjs';
import { TOOLS_PATHS } from './tools-paths.mjs';
import { CORPUS_CONTEXT, gh, headDir, mergedHead, PR_TRUST_FIELDS, repoClone, toolsTargetSignatures, treeAt, trustedAccounts, trustedPullRequest, waitingLandings } from './lib.mjs';
import { isEntry } from './entry.mjs';
import { gitNetwork } from './git-network.mjs';
import { declareSite } from './public-text.mjs';
import { claimWork, CORPUS_WORK } from './retain.mjs';
import { useWordPress } from './studio.mjs';
import { withLock } from './lock.mjs';

export const CONTEXT = CORPUS_CONTEXT;
const here = path.dirname(fileURLToPath(import.meta.url));

// Whether a pull request's changed files reach the candidate the corpus imports with.
export const touchesCandidate = (files, paths) => (files || []).some(({ path: file }) => paths.some((p) => file === p || file.startsWith(`${p}/`)));

export const corpusPullRequests = (prs, github, allowlist) => prs.filter((pr) => trustedPullRequest(pr, github, allowlist));

const log = (...a) => console.error(`[corpus-pr] ${a.join(' ')}`);

// Release requests first, then heads a loop confirm is waiting to ship
// (landings: [{repo, head}]), ready pull requests, and drafts;
// each group longest waiting first.
// pending: [{repo: {github}, pr: {headRefOid, isDraft}, waitingSince}].
export function orderPending(pending, landings = []) {
  const waiting = new Set(landings.map((l) => `${l.repo}@${l.head}`));
  const rank = (h) => {
    if (h.releaseRequest) return -1;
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

// Walk the queue once. Tools, client heads and release requests run alone, while
// consecutive product PR heads share a check in groups up to concurrency.
// Never start past the first head that does not fit the budget.
export async function admitHeads(heads, { deadline, toolsMs = TOOLS_HEAD_DEFAULT_MS, productMs = PRODUCT_GROUP_DEFAULT_MS, concurrency = 1, measureClient, measureTools, measureProduct, now = Date.now }) {
  let i = 0;
  while (i < heads.length) {
    const head = heads[i];
    const start = now();
    if (start + (head.client ? CLIENT_HEAD_ESTIMATE_MS : head.tools ? toolsMs : productMs) > deadline) break;
    if (head.tools || head.client) {
      await (head.client ? measureClient : measureTools)(head);
      const duration = now() - start;
      head.seconds = duration / 1000;
      if (head.tools && head.status?.state !== 'error') toolsMs = Math.max(toolsMs, duration);
      i++;
    } else {
      const first = i++;
      while (!head.releaseRequest && i < heads.length && i - first < concurrency && !heads[i].tools && !heads[i].client && !heads[i].releaseRequest) i++;
      await measureProduct(heads.slice(first, i));
      productMs = Math.max(productMs, now() - start);
    }
  }
  return heads.slice(i);
}

// Resolve the trusted trunk before doing replay setup: a release-only poll
// often has no work. A release uses the same importer as PRs but no trunk tree.
export function trunkSetup(runsDir, workName = CORPUS_WORK) {
  const repos = JSON.parse(fs.readFileSync(path.join(here, 'repos.json'), 'utf8'));
  const runs = path.resolve(runsDir), work = path.join(runs, workName);
  const claims = claimWork(work);
  const clones = new Map();
  const locked = (name, fn) => {
    const root = path.join(runs, 'clones');
    fs.mkdirSync(root, { recursive: true });
    return withLock(path.join(root, `${name}.corpus.lock`), fn, { purpose: 'corpus_clone' });
  };
  const clone = (name) => {
    if (!clones.has(name)) clones.set(name, locked(name, () => repoClone(repos[name].github, runs)));
    return clones.get(name);
  };
  const tip = (name) => {
    const dir = clone(name), branch = repos[name].branch;
    // Other fetches (e.g. fetching a PR) can overwrite FETCH_HEAD.
    const ref = `refs/import-loop/corpus/${branch}`;
    return locked(name, () => {
      gitNetwork(['-C', dir, 'fetch', '-q', '--no-tags', '--no-write-fetch-head', 'origin', `+refs/heads/${branch}:${ref}`]);
      return localGit(dir, 'rev-parse', ref);
    });
  };
  const be = repos['blocks-engine'], trunk = tip('blocks-engine');
  const prepare = (scratch, { withTrunk }) => {
    const transformer = withTrunk ? path.join(baselineTree(trunk, { clone: clone('blocks-engine'), paths: be.candidate.paths, work, claims, scratch }), be.candidate.paths[0]) : undefined;
    const zip = path.join(scratch, 'static-site-importer.zip');
    const release = execFileSync('bash', [path.join(here, 'ssi-release.sh'), zip], { encoding: 'utf8', env: { ...process.env, SSI_ZIP: '' } }).trim().split('\n').pop();
    return { release, triage: { trunk, bases: { 'static-site-importer': release }, transformer, reimport: { ssi_zip: zip } } };
  };
  return { repos, work, claims, clone, tip, trunk, prepare };
}

// The tag for one run can be another run's trunk. Claim the shared destination
// against retention, then publish the complete tree from private scratch.
function baselineTree(sha, { clone, paths, work, claims, scratch }) {
  const name = `trunk-${sha.slice(0, 12)}`;
  const dir = claims.hold(path.join(work, name));
  if (fs.existsSync(dir)) return dir;
  const staged = path.join(scratch, name);
  try {
    treeAt(sha, staged, { clone, paths });
    try { fs.renameSync(staged, dir); }
    catch (error) { if (!['ENOTEMPTY', 'EEXIST'].includes(error.code)) throw error; }
    return dir;
  } finally { fs.rmSync(staged, { recursive: true, force: true }); }
}

const localGit = (clone, ...args) => execFileSync('git', ['-C', clone, ...args], { encoding: 'utf8' }).trim();
const isReleaseRequest = (status) => status?.state === 'pending' && status.description?.startsWith('release:');
const SUPERSEDED = 'superseded by a newer release request';
const isReleaseStatus = (status) => isReleaseRequest(status) || (status?.state === 'error' && status.description === SUPERSEDED);

// Git supplies the only eligible SHAs. Status lists are newest first; a
// fulfilled or superseded request must not be reopened by an older status.
export function selectReleaseRequest(clone, trunk, statuses, post) {
  const commits = localGit(clone, 'log', '--date-order', '-50', '--format=%H', trunk).split('\n');
  const [requested, ...older] = commits.filter((sha) => isReleaseRequest(statuses(sha).find((s) => s.context === CONTEXT)));
  for (const sha of older) post(sha, 'error', SUPERSEDED);
  return requested;
}

export function prepareReleaseHead(head, { clone, work, claims, triage, scratch }) {
  const sha = head.pr.headRefOid, paths = head.repo.candidate.paths;
  const tag = localGit(clone, 'tag', '--merged', sha, '--sort=-version:refname', '--list', 'php-transformer-v*').split('\n')[0];
  if (!tag) {
    head.verdict.reasons.push('no php-transformer release tag is an ancestor of this commit');
    return null;
  }
  const base = localGit(clone, 'rev-parse', `refs/tags/${tag}^{commit}`);
  if (!localGit(clone, 'diff', '--no-ext-diff', '--name-only', base, sha, '--', ...paths)) return null;
  const baseDir = baselineTree(base, { clone, paths, work, claims, scratch });
  head.dir = treeAt(sha, path.join(scratch, `release-${sha.slice(0, 12)}`), { clone, paths });
  head.transformer = path.join(head.dir, paths[0]);
  return { ...triage, trunk: base, transformer: path.join(baseDir, paths[0]), baselineLabel: 'the last release' };
}

export async function runCorpusPr(argv, { setup = trunkSetup, github = gh, allowlist, checkClient = clientCorpus } = {}) {
  const started = Date.now();
  const { values: args } = parseArgs({ args: argv, options: { corpus: { type: 'string' }, runs: { type: 'string' }, sites: { type: 'string' }, max: { type: 'string' }, concurrency: { type: 'string' }, 'budget-minutes': { type: 'string' }, 'wp-version': { type: 'string' }, measure: { type: 'string', default: '' }, 'dry-run': { type: 'boolean' } } });
  if (!['', 'releases', 'pull-requests'].includes(args.measure)) throw new Error('--measure must be releases or pull-requests (empty measures both)');
  if (!args.corpus || !args.runs) throw new Error('usage: corpus-pr.mjs --corpus <dir> --runs <dir> [--sites a,b] [--max N] [--concurrency N] [--budget-minutes N] [--wp-version <version>] [--measure releases|pull-requests] [--dry-run]');
  const withPullRequests = args.measure !== 'releases';
  // Every replay and baseline runs one WordPress version (empty: the loop's pin).
  useWordPress(args['wp-version']);
  // Results name every other corpus site by its id already (corpus-sites.mjs).
  declareSite({ site: null });
  const concurrency = Number(args.concurrency || 2);
  if (!Number.isInteger(concurrency) || concurrency < 1) throw new Error('--concurrency must be a positive integer');
  const deadline = args['budget-minutes'] ? started + Number(args['budget-minutes']) * 60_000 : Infinity;
  if (Number.isNaN(deadline)) throw new Error('--budget-minutes must be a number');
  const { repos, work, claims, clone, tip, trunk, prepare } = setup(args.runs);
  const summary = { status: 'checked', heads: [] };
  const statuses = (repo, sha) => {
    const endpoint = `repos/${repo.github}/commits/${sha}/statuses?per_page=100`;
    for (let page = 1; ; page++) {
      const batch = JSON.parse(github('api', page === 1 ? endpoint : `${endpoint}&page=${page}`));
      if (batch.length < 100 || batch.some((s) => s.context === CONTEXT)) return batch;
    }
  };
  const transformer = repos['blocks-engine'];
  const latestStatus = (repo, sha) => statuses(repo, sha).find((s) => s.context === CONTEXT);
  const post = (head, state, description) => {
    if (args['dry-run']) return;
    const { repo, pr: { headRefOid: sha } } = head;
    // A release can request this SHA while the separate PR run is replaying it.
    if (args.measure === 'pull-requests' && repo === transformer) {
      const latest = latestStatus(repo, sha);
      if (isReleaseStatus(latest) || ['success', 'failure'].includes(latest?.state)) return;
    }
    github('api', `repos/${repo.github}/statuses/${sha}`, '-f', `state=${state}`, '-f', `context=${CONTEXT}`, '-f', `description=${description}`);
  };
  const releaseHead = (sha) => ({ repo: transformer, pr: { headRefOid: sha }, key: `https://github.com/${transformer.github}/commit/${sha}`, releaseRequest: true, verdict: { failing: [], reasons: [] } });
  const releaseRequests = new Set();
  const requested = args.measure === 'pull-requests' ? undefined : selectReleaseRequest(clone('blocks-engine'), trunk, (sha) => statuses(transformer, sha), (sha, state, description) => {
    releaseRequests.add(sha);
    const head = releaseHead(sha);
    log(head.key, description);
    post(head, state, description);
  });
  if (requested) releaseRequests.add(requested);
  if (!withPullRequests && !requested) {
    log('no release request');
    return { trunk, pending: 0, measured: [], deferred: [], corpus: summary, kept_paths: [] };
  }

  fs.mkdirSync(work, { recursive: true });
  const replayOut = claims.hold(fs.mkdtempSync(path.join(work, 'replay-')));
  log(`replay work directory: ${replayOut}`);
  const keptPaths = [];
  const onKept = (dir) => { keptPaths.push(dir); log(`kept replay evidence: ${dir}`); };
  const { release, triage } = prepare(replayOut, { withTrunk: withPullRequests });
  const measurements = corpusMeasurements({ corpus: args.corpus, sites: args.sites, replayOut, log });

  // Collect unmeasured heads; measure at most --max in queue order.
  const pending = requested ? [releaseHead(requested)] : [];
  if (withPullRequests) allowlist ??= trustedAccounts();
  for (const [name, repo] of withPullRequests ? Object.entries(repos) : []) {
    const client = name === clientRepo && repo.candidate.slot === 'client';
    if (!client && !['transformer', 'importer'].includes(repo.candidate.slot)) continue;
    const prs = JSON.parse(github('pr', 'list', '-R', repo.github, '--state', 'open', '--base', repo.branch, '--limit', '200', '--json', `number,headRefOid,isDraft,url,files,body,closingIssuesReferences,${PR_TRUST_FIELDS}`));
    for (const pr of corpusPullRequests(prs, repo.github, allowlist)) {
      if (repo === transformer && releaseRequests.has(pr.headRefOid)) continue;
      const prior = latestStatus(repo, pr.headRefOid);
      // Leave release requests alone even outside the trusted trunk window.
      if (repo === transformer && isReleaseStatus(prior)) continue;
      // A verdict stands; a replay that could not measure (`error`) runs again.
      // GitHub lists a commit's statuses newest first.
      const tools = name === 'static-site-importer' && touchesToolsNotCandidate(pr.files, repo.candidate.paths);
      // Recheck tools heads previously given a no-op importer status
      // ("nothing to replay"), including those that also change docs.
      if (['success', 'failure'].includes(prior?.state) && (!tools || prior.description?.startsWith('tools: '))) continue;
      // A head that changes none of the candidate's paths imports exactly as
      // its base does: a replay measures only noise, so it passes unreplayed.
      if (!tools && !(client ? touchesClient(pr.files) : touchesCandidate(pr.files, repo.candidate.paths))) {
        log(pr.url, 'changes no candidate path; not replayed');
        post({ repo, pr }, 'success', client ? 'client: changes no package files; nothing to replay' : `changes no ${repo.candidate.slot} path; nothing to replay`);
        continue;
      }
      // A head waits from its commit, or from its last unfinished attempt, so
      // one that keeps failing to measure does not hold the front of the queue.
      const committed = JSON.parse(github('api', `repos/${repo.github}/commits/${pr.headRefOid}`)).commit.committer.date;
      pending.push({ name, repo, pr, tools, client, waitingSince: prior && Date.parse(prior.created_at) > Date.parse(committed) ? prior.created_at : committed });
    }
  }
  const landings = withPullRequests ? waitingLandings(args.runs) : [];
  const ordered = orderPending(pending, landings);
  const max = Number(args.max || 4);
  const shipping = ordered.filter((h) => !h.releaseRequest && landings.some((l) => l.repo === h.repo.github && l.head === h.pr.headRefOid)).length;
  log(`${pending.length} unmeasured heads (${shipping} a confirm is shipping); measuring up to ${max}, ${concurrency} at a time, at trunk ${trunk.slice(0, 8)} and ${release}`);
  let importerTip;
  const heads = [];
  for (const head of ordered) {
    if (heads.length >= max) break;
    if (head.releaseRequest || head.client) { heads.push(head); continue; }
    const { name, repo, pr, tools } = head;
    const base = name === 'blocks-engine' ? trunk : (importerTip ??= tip('static-site-importer'));
    claims.hold(headDir({ repo: name }, pr, { base, work }));
    const dir = mergedHead({ repo: name }, pr, { clone: clone(name), candidate: tools ? { paths: TOOLS_PATHS } : repo.candidate, base, work });
    // A head that conflicts with its base cannot ship as is; GitHub reports that conflict itself.
    if (!fs.existsSync(dir)) { log(pr.url, 'conflicts with its base; skipped'); continue; }
    const verdict = { failing: [], reasons: [] };
    // The importer sources the head was merged onto: its recheck compares it with them (baseRecheck).
    const importerBase = tools || repo.candidate.slot !== 'importer' ? {} : { importerBase: treeAt(base, claims.hold(path.join(work, `importer-${base.slice(0, 12)}`)), { clone: clone(name), paths: repo.candidate.paths }) };
    heads.push({ verdict, key: pr.url, pr, repo, dir, tools, ...(repo.candidate.slot === 'transformer' ? { transformer: path.join(dir, repo.candidate.paths[0]) } : { transformer: triage.transformer, importer: dir, ...importerBase }) });
  }
  // Mark each head as replaying only when it starts. Keep the release marker
  // so an interrupted run can be picked up on the next cadence.
  const replaying = (head) => post(head, 'pending', head.client ? 'client: capturing local corpus sites' : `${head.releaseRequest ? 'release: ' : ''}replaying the frozen capture corpus`);
  const finish = (head, sites, status = corpusStatus(head.verdict, sites, head.releaseRequest ? 'the last release' : 'trunk')) => {
    head.status = status;
    if (head.tools) head.status.description = `tools: ${head.status.description}`.slice(0, 140);
    log(head.key, head.status.state, head.status.description);
    post(head, head.status.state, head.status.description);
    if (head.dir) fs.rmSync(head.dir, { recursive: true, force: true });
  };
  let check, releaseSummary;
  const toolsBase = path.resolve(here, '../..');
  const deferred = await admitHeads(heads, {
    deadline, concurrency,
    measureClient: async (head) => {
      replaying(head);
      const { name, pr } = head;
      const key = head.key = pr.url;
      head.verdict = { failing: [], reasons: [] };
      try {
        const branch = tip(name), repo = clone(name);
        gitNetwork(['-C', repo, 'fetch', '-q', '--no-tags', '--no-write-fetch-head', 'origin', `pull/${pr.number}/head`]);
        // Compare the exact listed head to the branch it actually forked from,
        // not a synthetic merge with the branch's current unrelated changes.
        const baseCommit = localGit(repo, 'merge-base', branch, pr.headRefOid);
        const out = fs.mkdtempSync(path.join(replayOut, 'client-head-'));
        try {
          const paths = head.repo.candidate.paths;
          const outcome = await checkClient({ baseCommit, release, zip: triage.reimport.ssi_zip, cache: work, out: replayOut,
            base: () => treeAt(baseCommit, path.join(out, 'base'), { clone: repo, paths }),
            head: () => treeAt(pr.headRefOid, path.join(out, 'head'), { clone: repo, paths }),
            hold: claims.hold, log: (...line) => log(key, ...line) });
          if (outcome.kept_path) onKept(outcome.kept_path);
          finish(head, outcome.sites, clientStatus(outcome));
        } finally { fs.rmSync(out, { recursive: true, force: true }); }
      } catch (error) {
        finish(head, [], { state: 'error', description: `client: ${error.message}`.slice(0, 140) });
      }
    },
    toolsMs: Number.isFinite(deadline) && heads.some((h) => h.tools) ? toolsHeadEstimate(args) : undefined,
    measureProduct: async (group) => {
      group.forEach(replaying);
      const start = Date.now(), head = group[0];
      const options = { corpus: args.corpus, sites: args.sites, here, log, replayOut, onKept };
      let checked = summary, runCheck, baseline = triage;
      if (head.releaseRequest) {
        const beClone = clone('blocks-engine');
        gitNetwork(['-C', beClone, 'fetch', '-q', '--no-write-fetch-head', 'origin', 'refs/tags/php-transformer-v*:refs/tags/php-transformer-v*']);
        const atRelease = prepareReleaseHead(head, { clone: beClone, work, claims, triage, scratch: replayOut });
        if (!atRelease) {
          head.seconds = (Date.now() - start) / 1000;
          finish(head, [], head.verdict.reasons.length ? undefined : { state: 'success', description: 'changes no transformer path; nothing to replay' });
          return;
        }
        const reused = measurements.releaseStatus(head, atRelease);
        if (reused) {
          head.seconds = (Date.now() - start) / 1000;
          finish(head, [], reused);
          return;
        }
        baseline = atRelease;
        checked = releaseSummary = { status: 'checked', heads: [] };
        runCheck = prepareCorpusCheck({ ...options, triage: baseline, summary: checked });
      } else {
        check ??= prepareCorpusCheck({ ...options, triage, summary });
        runCheck = check;
      }
      const prior = checked.heads.length;
      await runCheck(group, concurrency);
      const outcomes = new Map(checked.heads.slice(prior).map((h) => [h.pr, h]));
      for (const measured of group) {
        const outcome = outcomes.get(measured.key), sites = checked.sites || [];
        const status = corpusStatus(measured.verdict, sites, measured.releaseRequest ? 'the last release' : 'trunk');
        measured.seconds = outcome?.seconds ?? (Date.now() - start) / 1000;
        if (!args['dry-run'] && outcome) measurements.recordReplay(measured, baseline, outcome, sites, status);
        finish(measured, sites, status);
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
    log(head.key, `deferred: the next measurement in queue order does not fit the remaining budget${head.releaseRequest ? '; release request stays pending' : ''}`);
    if (head.dir) fs.rmSync(head.dir, { recursive: true, force: true });
  }
  const output = {
    trunk, release, pending: pending.length,
    measured: heads.filter((h) => h.status).map((h) => ({ pr: h.key, ...h.status, seconds: h.seconds, structure: h.verdict.structure || [] })),
    deferred: deferred.map((h) => h.key),
    corpus: summary,
    ...(releaseSummary ? { release_corpus: releaseSummary } : {}),
    kept_paths: keptPaths,
  };
  // Only remove this run's zip, leaving retained replay evidence in place.
  fs.rmSync(triage.reimport.ssi_zip, { force: true });
  if (!fs.readdirSync(replayOut).length) fs.rmdirSync(replayOut);
  else output.replay_dir = replayOut;
  const notify = !args['dry-run'] && baselineDownNotice(summary);
  return notify ? { ...output, notify } : output;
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
if (isEntry(import.meta.url)) {
  const output = await runCorpusPr(process.argv.slice(2));
  const json = `${JSON.stringify(output)}\n`;
  if (process.env.HOMEBOY_STEP_OUTPUT) fs.writeFileSync(process.env.HOMEBOY_STEP_OUTPUT, json);
  else process.stdout.write(json);
}
