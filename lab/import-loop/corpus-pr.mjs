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
// waitingLandings), then other ready PRs.
// Transformer and importer PR heads replay --concurrency at a time, and
// capture client heads run alone, sharing base measurements.
// A head (or parallel group) starts only if its estimate fits --budget-minutes.
//
// Usage: node corpus-pr.mjs --corpus <dir> --runs <dir> [--sites a,b] [--max N] [--concurrency N] [--budget-minutes N] [--wp-version <version>] [--measure releases|pull-requests] [--pr owner/repo#number] [--dry-run]
import { execFileSync } from 'node:child_process';
import { setMaxListeners } from 'node:events';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { parseArgs } from 'node:util';
import { prepareCorpusCheck, corpusStatus } from './corpus-check.mjs';
import { corpusMeasurements } from './corpus-measurements.mjs';
import { clientCorpus, clientRepo, clientStatus, CLIENT_HEAD_ESTIMATE_MS, touchesClient } from './client-corpus.mjs';
import { CORPUS_CONTEXT, containsCommit, gh, headDir, mergedHead, PR_TRUST_FIELDS, repoClone, treeAt, trustedAccounts, trustedPullRequest, waitingLandings } from './lib.mjs';
import { isEntry } from './entry.mjs';
import { ghAsync } from './gh.mjs';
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
// (landings: [{repo, head}]), other eligible pull requests;
// each group longest waiting first.
// pending: [{repo: {github}, pr: {headRefOid, isDraft}, waitingSince}].
export function orderPending(pending, landings = []) {
  const waiting = new Set(landings.map((l) => `${l.repo}@${l.head}`));
  const rank = (h) => {
    if (h.releaseRequest) return -1;
    if (waiting.has(`${h.repo.github}@${h.pr.headRefOid}`)) return 0;
    return 1;
  };
  return [...pending].sort((a, b) => rank(a) - rank(b) || Date.parse(a.waitingSince) - Date.parse(b.waitingSince));
}

// Recent product replays took up to 28 minutes per head. Budget per parallel
// group, not per head, and raise the estimate if a group takes longer here.
const PRODUCT_GROUP_DEFAULT_MS = 30 * 60_000;

// Never jump the queue. A measurement may decline admission (release priority).
export async function admitHeads(heads, { deadline, productMs = PRODUCT_GROUP_DEFAULT_MS, concurrency = 1, measureClient, measureProduct, now = Date.now }) {
  let i = 0;
  while (i < heads.length) {
    const head = heads[i];
    if (now() + (head.client ? CLIENT_HEAD_ESTIMATE_MS : productMs) > deadline) break;
    const start = now();
    if (head.client) {
      if (await measureClient(head) === false) break;
      head.seconds = (now() - start) / 1000;
      i++;
    } else {
      const first = i++;
      while (!head.releaseRequest && i < heads.length && i - first < concurrency && !heads[i].client && !heads[i].releaseRequest) i++;
      if (await measureProduct(heads.slice(first, i)) === false) return heads.slice(first);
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
const releaseCommits = (clone, trunk) => localGit(clone, 'log', '--date-order', '-50', '--format=%H', trunk).split('\n');
export function selectReleaseRequest(clone, trunk, statuses, post) {
  const commits = releaseCommits(clone, trunk);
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

const prFields = `number,headRefOid,baseRefName,isDraft,url,files,${PR_TRUST_FIELDS}`;
const settled = (status) => ['success', 'failure'].includes(status?.state);
const REPLAYING = 'replaying the frozen capture corpus';
const CAPTURING = 'client: capturing local corpus sites';
const isReplay = (status) => status?.state === 'pending' && [REPLAYING, CAPTURING].includes(status.description);
const readHead = async (url, signal) => JSON.parse(await ghAsync(AbortSignal.any([signal, AbortSignal.timeout(10_000)]), 'pr', 'view', url, '--json', 'state,headRefOid'));

// One watcher per head, so stopping an obsolete replay doesn't stop its peers.
export async function watchReplay(pr, stopped, { read = readHead, interval = 30_000 } = {}) {
  const replay = new AbortController(), watch = new AbortController();
  setMaxListeners(0, replay.signal);
  let timer;
  const close = () => { clearInterval(timer); watch.abort(); };
  let reading = false;
  const poll = async () => {
    if (reading || watch.signal.aborted) return;
    reading = true;
    let current;
    try { current = await read(pr.url, watch.signal); }
    catch { return; } // A failed read is not evidence that the head changed.
    finally { reading = false; }
    if (watch.signal.aborted) return;
    const reason = ['MERGED', 'CLOSED'].includes(current.state) ? `pull request ${current.state.toLowerCase()}`
      : current.headRefOid && current.headRefOid !== pr.headRefOid ? 'pull request head changed' : '';
    if (reason) {
      replay.abort(new Error(reason));
      close();
      stopped(reason);
    }
  };
  await poll();
  if (!replay.signal.aborted) timer = setInterval(() => { void poll().catch((error) => log(pr.url, error.message)); }, interval);
  return { signal: replay.signal, close };
}

export async function runCorpusPr(argv, { setup = trunkSetup, github = gh, allowlist, checkClient = clientCorpus, watch = watchReplay, runCorpus } = {}) {
  const started = Date.now();
  const { values: args } = parseArgs({ args: argv, options: { corpus: { type: 'string' }, runs: { type: 'string' }, sites: { type: 'string' }, max: { type: 'string' }, concurrency: { type: 'string' }, 'budget-minutes': { type: 'string' }, 'wp-version': { type: 'string' }, measure: { type: 'string', default: '' }, pr: { type: 'string', multiple: true }, 'dry-run': { type: 'boolean' } } });
  if (!['', 'releases', 'pull-requests'].includes(args.measure)) throw new Error('--measure must be releases or pull-requests (empty measures both)');
  if (!args.corpus || !args.runs) throw new Error('usage: corpus-pr.mjs --corpus <dir> --runs <dir> [--sites a,b] [--max N] [--concurrency N] [--budget-minutes N] [--wp-version <version>] [--measure releases|pull-requests] [--pr owner/repo#number] [--dry-run]');
  const withPullRequests = args.measure !== 'releases';
  const named = new Set(args.pr || []);
  const explicit = named.size > 0;
  if (named.size && (!withPullRequests || [...named].some((pr) => !/^[\w.-]+\/[\w.-]+#[1-9]\d*$/.test(pr)))) throw new Error('--pr requires owner/repo#number and a pull-request run');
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
    const { repo, pr: { headRefOid: sha } } = head;
    // A release can request this SHA while the separate PR run is replaying it.
    if (!head.releaseRequest) {
      const latest = latestStatus(repo, sha);
      if ((repo === transformer && isReleaseStatus(latest)) || (!explicit && settled(latest))) return false;
    }
    if (args['dry-run']) return true;
    github('api', `repos/${repo.github}/statuses/${sha}`, '-f', `state=${state}`, '-f', `context=${CONTEXT}`, '-f', `description=${description}`);
    return true;
  };
  const releaseHead = (sha) => ({ repo: transformer, pr: { headRefOid: sha }, key: `https://github.com/${transformer.github}/commit/${sha}`, releaseRequest: true, verdict: { failing: [], reasons: [] } });
  const releaseRequests = new Set();
  const requested = args.measure === 'pull-requests' || explicit ? undefined : selectReleaseRequest(clone('blocks-engine'), trunk, (sha) => statuses(transformer, sha), (sha, state, description) => {
    releaseRequests.add(sha);
    const head = releaseHead(sha);
    log(head.key, description);
    post(head, state, description);
  });
  if (requested) releaseRequests.add(requested);
  const empty = { trunk, pending: 0, measured: [], deferred: [], corpus: summary, kept_paths: [] };
  const releaseWaiting = () => {
    if (args.measure !== 'pull-requests' || explicit || !transformer) return false;
    // Same trunk window as the release poll, but never supersede a request here.
    const current = tip('blocks-engine');
    return releaseCommits(clone('blocks-engine'), current).some((sha) => isReleaseRequest(latestStatus(transformer, sha)));
  };
  if (!withPullRequests && !requested) { log('no release request'); return empty; }
  // Collect unmeasured heads; measure at most --max in queue order.
  const pending = requested ? [releaseHead(requested)] : [];
  // No-op successes are not measurements and cannot cover a stacked PR.
  const covered = new Map();
  const included = ({ name, repo, pr }, others = covered.get(repo)) => !explicit && others?.some((sha) => sha !== pr.headRefOid && containsCommit(clone(name), sha, pr.headRefOid));
  if (withPullRequests) allowlist ??= trustedAccounts();
  for (const [name, repo] of withPullRequests ? Object.entries(repos) : []) {
    const client = name === clientRepo && repo.candidate.slot === 'client';
    if (!client && !['transformer', 'importer'].includes(repo.candidate.slot)) continue;
    const prs = explicit ? [...named].filter((id) => id.startsWith(`${repo.github}#`)).map((id) => {
      const pr = JSON.parse(github('pr', 'view', id.split('#')[1], '-R', repo.github, '--json', `${prFields},state`));
      if (pr.state !== 'OPEN' || pr.baseRefName !== repo.branch || !trustedPullRequest(pr, repo.github, allowlist)) throw new Error(`not an eligible open pull request: ${id}`);
      named.delete(id);
      return pr;
    }) : corpusPullRequests(JSON.parse(github('pr', 'list', '-R', repo.github, '--state', 'open', '--base', repo.branch, '--limit', '200', '--json', prFields)), repo.github, allowlist);
    const observed = new Map([...new Set(prs.map((pr) => pr.headRefOid))].map((sha) => [sha, latestStatus(repo, sha)]));
    covered.set(repo, [...observed].filter(([, status]) =>
      isReplay(status) || (settled(status) && !status.description?.includes('nothing to replay'))).map(([sha]) => sha));
    for (const pr of prs) {
      const sha = pr.headRefOid, prior = observed.get(sha);
      if (repo === transformer && (releaseRequests.has(sha) || isReleaseStatus(prior))) continue;
      if (!explicit && (pr.isDraft || settled(prior))) continue;
      // Only the paths that actually feed the import can change this replay.
      if (!(client ? touchesClient(pr.files) : touchesCandidate(pr.files, repo.candidate.paths))) {
        const description = `nothing to replay: changes no ${client ? 'capture-client package' : repo.candidate.slot} path`;
        log(pr.url, description);
        post({ repo, pr }, 'success', description);
        continue;
      }
      if (included({ name, repo, pr })) {
        log(pr.url, 'included in another open corpus head; skipped');
        continue;
      }
      // A head waits from its commit, or from its last unfinished attempt, so
      // one that keeps failing to measure does not hold the front of the queue.
      const committed = JSON.parse(github('api', `repos/${repo.github}/commits/${pr.headRefOid}`)).commit.committer.date;
      pending.push({ name, repo, pr, client, waitingSince: prior && Date.parse(prior.created_at) > Date.parse(committed) ? prior.created_at : committed });
    }
  }
  if (named.size) throw new Error(`unsupported pull request: ${[...named].join(', ')}`);
  if (!pending.length) return empty;
  fs.mkdirSync(work, { recursive: true });
  const replayOut = claims.hold(fs.mkdtempSync(path.join(work, 'replay-')));
  log(`replay work directory: ${replayOut}`);
  const keptPaths = [];
  const onKept = (dir) => { keptPaths.push(dir); log(`kept replay evidence: ${dir}`); };
  const { release, triage } = prepare(replayOut, { withTrunk: withPullRequests });
  const measurements = corpusMeasurements({ corpus: args.corpus, sites: args.sites, replayOut, log });

  const landings = withPullRequests ? waitingLandings(args.runs) : [];
  const ordered = orderPending(pending, landings);
  const max = Number(args.max || 4);
  const shipping = ordered.filter((h) => !h.releaseRequest && landings.some((l) => l.repo === h.repo.github && l.head === h.pr.headRefOid)).length;
  log(`${pending.length} unmeasured heads (${shipping} a confirm is shipping); measuring up to ${max}, ${concurrency} at a time, at trunk ${trunk.slice(0, 8)} and ${release}`);
  let importerTip;
  const heads = [];
  for (const head of ordered) {
    if (heads.length >= max) break;
    if (head.releaseRequest || head.client) { heads.push({ ...head, key: head.key || head.pr.url }); continue; }
    const { name, repo, pr } = head;
    const base = name === 'blocks-engine' ? trunk : (importerTip ??= tip('static-site-importer'));
    claims.hold(headDir({ repo: name }, pr, { base, work }));
    const dir = mergedHead({ repo: name }, pr, { clone: clone(name), candidate: repo.candidate, base, work });
    // A head that conflicts with its base cannot ship as is; GitHub reports that conflict itself.
    if (!fs.existsSync(dir)) { log(pr.url, 'conflicts with its base; skipped'); continue; }
    const verdict = { failing: [], reasons: [] };
    // The importer sources the head was merged onto: its recheck compares it with them (baseRecheck).
    const importerBase = repo.candidate.slot !== 'importer' ? {} : { importerBase: treeAt(base, claims.hold(path.join(work, `importer-${base.slice(0, 12)}`)), { clone: clone(name), paths: repo.candidate.paths }) };
    heads.push({ verdict, key: pr.url, name, pr, repo, dir, ...(repo.candidate.slot === 'transformer' ? { transformer: path.join(dir, repo.candidate.paths[0]) } : { transformer: triage.transformer, importer: dir, ...importerBase }) });
  }
  // Mark each head as replaying only when it starts. Keep the release marker
  // so an interrupted run can be picked up on the next cadence.
  const replaying = (head) => (head.replaying = post(head, 'pending', head.client ? CAPTURING : `${head.releaseRequest ? 'release: ' : ''}${REPLAYING}`));
  const finish = (head, sites, status = corpusStatus(head.verdict, sites, head.releaseRequest ? 'the last release' : 'trunk')) => {
    head.status = status;
    log(head.key, head.status.state, head.status.description);
    post(head, head.status.state, head.status.description);
    if (!head.releaseRequest && settled(status)) covered.get(head.repo).push(head.pr.headRefOid);
  };
  let check, releaseSummary;
  const watchHead = (head) => watch(head.pr, (reason) => {
    // Clear pending immediately, even if a peer still needs a shared baseline.
    const description = `replay stopped: ${reason}`;
    log(head.key, description);
    if (head.replaying || isReplay(latestStatus(head.repo, head.pr.headRefOid))) {
      head.status = { state: 'error', description };
      post(head, 'error', description);
    }
  });
  const deferred = await admitHeads(heads, {
    deadline, concurrency,
    measureClient: async (head) => {
      if (releaseWaiting()) return false;
      if (included(head)) { log(head.key, 'included in another open corpus head; skipped'); return; }
      const { name, pr, key } = head;
      head.verdict = { failing: [], reasons: [] };
      const { signal, close } = await watchHead(head);
      try {
        if (signal.aborted) return;
        const branch = tip(name), repo = clone(name);
        gitNetwork(['-C', repo, 'fetch', '-q', '--no-tags', '--no-write-fetch-head', 'origin', `pull/${pr.number}/head`]);
        // Compare the exact listed head to the branch it actually forked from,
        // not a synthetic merge with the branch's current unrelated changes.
        const baseCommit = localGit(repo, 'merge-base', branch, pr.headRefOid);
        const out = fs.mkdtempSync(path.join(replayOut, 'client-head-'));
        try {
          const paths = head.repo.candidate.paths;
          if (releaseWaiting()) return false;
          if (!replaying(head)) return;
          const outcome = await checkClient({ baseCommit, release, zip: triage.reimport.ssi_zip, cache: work, out: replayOut,
            base: () => treeAt(baseCommit, path.join(out, 'base'), { clone: repo, paths }),
            head: () => treeAt(pr.headRefOid, path.join(out, 'head'), { clone: repo, paths }),
            signal, hold: claims.hold, log: (...line) => log(key, ...line) });
          if (signal.aborted) return;
          if (outcome.kept_path) onKept(outcome.kept_path);
          finish(head, outcome.sites, clientStatus(outcome));
        } finally { fs.rmSync(out, { recursive: true, force: true }); }
      } catch (error) {
        if (!signal.aborted) finish(head, [], { state: 'error', description: `client: ${error.message}`.slice(0, 140) });
      } finally { close(); }
    },
    measureProduct: async (group) => {
      const start = Date.now(), head = group[0];
      const options = { corpus: args.corpus, sites: args.sites, here, log, replayOut, onKept };
      const finishReplay = (measured, baseline, outcome, sites) => {
        if (measured.signal?.aborted) return;
        const status = corpusStatus(measured.verdict, sites, measured.releaseRequest ? 'the last release' : 'trunk');
        measured.seconds = outcome?.seconds ?? (Date.now() - start) / 1000;
        if (!args['dry-run'] && outcome) measurements.recordReplay(measured, baseline, outcome, sites, status);
        finish(measured, sites, status);
      };
      if (head.releaseRequest) {
        // Release requests belong to a commit, not a PR; keep release reuse
        // and its fallback replay outside the PR lifecycle watcher.
        replaying(head);
        const beClone = clone('blocks-engine');
        gitNetwork(['-C', beClone, 'fetch', '-q', '--no-write-fetch-head', 'origin', 'refs/tags/php-transformer-v*:refs/tags/php-transformer-v*']);
        const atRelease = prepareReleaseHead(head, { clone: beClone, work, claims, triage, scratch: replayOut });
        try {
          const noChange = !atRelease && !head.verdict.reasons.length;
          const status = noChange ? { state: 'success', description: 'changes no transformer path; nothing to replay' }
            : atRelease && measurements.releaseStatus(head, atRelease);
          if (!atRelease || status) {
            head.seconds = (Date.now() - start) / 1000;
            finish(head, [], status || undefined);
            return;
          }
          releaseSummary = { status: 'checked', heads: [] };
          await prepareCorpusCheck({ ...options, triage: atRelease, summary: releaseSummary })(group, concurrency);
          finishReplay(head, atRelease, releaseSummary.heads[0], releaseSummary.sites || []);
        } finally { if (head.dir) fs.rmSync(head.dir, { recursive: true, force: true }); }
        return;
      }
      check ??= prepareCorpusCheck({ ...options, triage, summary, runCorpus });
      const watches = await Promise.all(group.map(watchHead));
      try {
        group.forEach((candidate, i) => { candidate.signal = watches[i].signal; });
        const ready = group.filter((candidate) => !candidate.signal.aborted);
        const eligible = ready.filter((candidate) => {
          if (included(candidate) || included(candidate, ready.filter((other) => other.repo === candidate.repo).map((other) => other.pr.headRefOid))) {
            log(candidate.key, 'included in another open corpus head; skipped');
            return false;
          }
          return true;
        });
        if (eligible.length && releaseWaiting()) return false;
        const live = eligible.filter(replaying);
        const prior = summary.heads.length;
        try { await check(live, concurrency); }
        catch (error) { for (const candidate of live) candidate.verdict.reasons.push(error.message); }
        const outcomes = new Map(summary.heads.slice(prior).map((outcome) => [outcome.pr, outcome]));
        for (const candidate of live) finishReplay(candidate, triage, outcomes.get(candidate.key), summary.sites || []);
      } finally {
        watches.forEach(({ close }) => close());
        for (const candidate of group) fs.rmSync(candidate.dir, { recursive: true, force: true });
      }
    },
  });
  for (const head of deferred) {
    log(head.key, `deferred: release priority or insufficient remaining budget${head.releaseRequest ? '; release request stays pending' : ''}`);
    if (head.dir) fs.rmSync(head.dir, { recursive: true, force: true });
  }
  const output = {
    trunk, release, pending: pending.length,
    measured: heads.filter((h) => h.status).map((h) => ({ pr: h.key, ...h.status, seconds: h.seconds, structure: h.verdict?.structure || [] })),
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
