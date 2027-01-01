#!/usr/bin/env node
// Keeps import-loop chains going without an operator. A chain stops when its
// triage has nothing left to cook, when a pass is idle (nothing to Cook, judge
// or land; triage.json `idle`), when it makes no progress for
// `stop_unchanged` passes, or when a pass fails. Each tick (supervise.json,
// a Homeboy cadence) looks at the latest chain of every site it is given, in
// order, and does at most one thing:
//
// - while any import-loop chain runs, nothing (one site at a time);
// - relaunch a stopped site when something its stop depended on changed
//   since its last pass scored. Every stopped chain watches its issues (one it
//   tracked or excepted closed or got a comment that is not one of the loop's
//   own notes: guidance), the loop's tools and the capture client release.
//   A PR merged into a blocker's owning branch that links its excepted issue
//   also counts as guidance, without treating unrelated trunk moves as fixes.
//   Two triggers follow the stop's own evidence: a Homeboy upgrade counts
//   only when the last pass ended in Homeboy mechanics failures (a Cook the
//   scoreboard classed `mechanics`, or a failed step), and the trunk or
//   release of a repository that owns one of its blockers (`repo` on the
//   triage item: Blocks Engine trunk, the importer release) moving counts
//   only for a chain that stopped on `stop_unchanged` or idle (triage.json
//   `continue` or `idle`). An idle chain also resumes when a pull request
//   head it skipped moved or closed (stopChanges);
// - hold a deterministic tools crash until the loop tools change;
// - retry once a chain whose last pass failed for any other reason;
//   a chain cancelled before its first score is not retried, but relaunches
//   with a new slug once one of the changes above lands after it finished
//   (after it was created, `created_at_ms`, when the run listing has no finish time);
// - wait on the issue a deterministic import failure was routed to
//   (`import_failed` on the scoreboard line, import-failure.mjs): relaunch only
//   when that issue closes or gets guidance, a tools fix links it, or a capture
//   client or importer release changes an input; an unrelated tools change or
//   a Homeboy upgrade cannot fix the crash;
// - otherwise report, once per stopped chain, why it stopped.
//
// Every report ends with what the scoreboards say the site, and all sites
// together, cost against the blockers removed and fixes merged (cost.mjs).
//
// A site whose last two relaunches did not reduce its blockers is halted and
// reported: more passes on unchanged evidence are not progress. Only measured
// passes count; a pass with measurement gaps adds no strike. New guidance on one
// of its issues lifts the halt (including the linked fixes above), and so does
// a loop tools change while its last pass is unmeasured. A solved site is
// reported once and left.
//
// A chain whose last pass is unmeasured may still have its own fix open: a
// loop-published pull request, tracked for one of its unmeasured findings,
// that no pass has refuted at its current head. Nothing merges it while the
// chain is stopped, and only a merged tools change would lift the stop. So the
// supervisor relaunches the chain (halted or not) once per such head: the new
// pass's triage confirms the open fix and lands it through confirm.mjs and
// `homeboy agent-task ship`, the one landing path. Without such a fix the
// chain stays stopped.
//
// Usage: supervise.mjs --sites <a,b> --runs <dir> --repo <tools checkout>
//          [--launcher <program>] [--transport <id> --route <route>] [--wp-version <version>]
// The launcher starts a chain: `<launcher> --by supervisor <name-or-url> <slug>`
// (default ops/launch.sh, which records the relaunch in the interventions
// ledger as the supervisor's own, not a human intervention). Reports go to the transport and route through
// report.json; without them they are printed only.
import { execFileSync, spawnSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';
import { args, CAP_NOTICE, COOK_NOTE, DESIGN_NOTICE, LOOP_COOK_NOTE, gh, isHold, isRelease, NEAR_MISS, owningPulls, REROUTE_NOTICE, REWORK_NOTE, toolsFixesSince, toolsPulls, trustedAccounts, trustedComment } from './lib.mjs';
import { TOOLS_LANE } from './decide.mjs';
import { isEntry } from './entry.mjs';
import { gitNetwork } from './git-network.mjs';
import { TOOLS_PATHS } from './tools-paths.mjs';
import { costSummary, formatCost } from './cost.mjs';

const TERMINAL = new Set(['succeeded', 'failed', 'cancelled', 'budget_exhausted']);
const FAILED = new Set(['failed', 'budget_exhausted']);
// A cancelled pass was stopped on purpose; a failed or exhausted one by
// mechanics. Only the latter can be retried, scored or not.
export const stoppedOnPurpose = (tail) => tail?.status === 'cancelled';
const LOOP_NOTES = [COOK_NOTE, LOOP_COOK_NOTE, CAP_NOTICE, DESIGN_NOTICE, NEAR_MISS, REROUTE_NOTICE, REWORK_NOTE];
export const isGuidance = (body = '') => !isHold(body) && !LOOP_NOTES.some((marker) => body.startsWith(marker)) && !body.includes('<!-- import-loop:');
export const STRIKES = 2;
export const TOOLS_CHANGED = 'loop tools changed';
export const HOMEBOY_UPGRADED = 'Homeboy upgraded';
// Changes that cannot touch a deterministic import failure: only its issue and
// the import's own inputs can.
const IMPORT_UNRELATED = [TOOLS_CHANGED, HOMEBOY_UPGRADED];
// Homeboy runs every step and Cook, so its upgrade can only change a pass its
// mechanics failed: a Cook the scoreboard classed `mechanics` (stopped before a
// candidate for a Homeboy-classified reason) or a failed step.
export const homeboyFailed = (last, tail) => Boolean(last?.cook_failures?.mechanics) || Boolean(tail && !stoppedOnPurpose(tail) && FAILED.has(tail.status));
const withoutUpgrade = (changes) => changes.filter((change) => !change.startsWith(HOMEBOY_UPGRADED));

const chainNumber = (slug) => Number(slug?.match(/-s(\d+)$/)?.[1] ?? -1);

// A ledger launch reserves its slug even if it never scored or has no instance.
function nextSlug(site, chain, launches, pending) {
  const lastUsed = launches.reduce((n, entry) => Math.max(n, chainNumber(entry.slug)), Math.max(chain?.n ?? -1, chainNumber(pending?.slug)));
  return `${site}-s${lastUsed + 1}`;
}

// Resolve the chain this supervisor launched that has not scored yet. A newer
// chain for the site supersedes it: a scored chain with a higher slug number,
// or a newer launch from the interventions ledger (`newer`: {slug, tail}, a
// human's or the supervisor's own). The pending memory is cleared and the
// newer chain followed; nothing is reported about the superseded one. A newer
// launch that has not scored either becomes the pending chain, and while it
// runs (`wait`) there is nothing to do. Pure and idempotent.
export function resolvePending({ chain, pending, newer, memory = {} }) {
  if (!pending) return { pending, memory };
  const n = chainNumber(pending.slug);
  const launch = newer && chainNumber(newer.slug) > n && !(chain && chain.n >= chainNumber(newer.slug)) ? newer : null;
  if (!(chain && chain.n > n) && !launch) return { pending, memory };
  const { launched: _l, instance: _i, before: _b, ...rest } = memory;
  if (!launch?.tail) return { pending: null, memory: rest };
  if (!TERMINAL.has(launch.tail.status)) return { pending: null, memory: rest, wait: true };
  return { pending: { slug: launch.slug, tail: launch.tail }, memory: { ...rest, launched: launch.slug, instance: launch.tail.instance } };
}

// What to do with one site. `chain` is its latest scored chain: {slug, n, last
// (final scoreboard line), tail (its newest workflow instance)}. `pending` is a
// chain this supervisor launched that has not scored yet: {slug, tail};
// `newer` the site's newest ledger launch, which may supersede it
// (resolvePending). `launches` is the site's full ledger launch history.
// `changes` lists what changed since `last.at`; `guided` is whether any of that
// is guidance and `tooled` whether the loop's tools changed. `fixes` lists the
// confirmable open fix pull requests for the last pass's unmeasured findings:
// [{pr, head}]. `crash` identifies a deterministic tools failure in the active
// tail; for it, `tooled` compares against that pass's tools pin. `memory` is
// this site's supervisor state. Pure, so the policy is testable.
export function decide({ site, chain, pending: launchedChain, newer, launches = [], changes: observed = [], guided = false, tooled = false, fixes = [], crash, memory: remembered = {} }) {
  const { pending, memory, wait } = resolvePending({ chain, pending: launchedChain, newer, memory: remembered });
  if (wait) return { action: 'none', state: memory };
  const next = nextSlug(site, chain, launches, pending);
  if (crash) {
    const { slug, tail } = pending ?? chain;
    const what = `${slug} (${tail.instance}): deterministic tools crash in ${crash.step}: ${crash.error}`;
    if (tooled) return relaunchAfterStop({ site, chain, next, state: { ...memory, strikes: 0 }, what, changes: observed });
    return { action: 'report', key: `${slug}:${tail.instance}:tools-crash`, message: `${site}: ${what}. Waiting for the loop tools to change.`, state: memory };
  }
  if (pending) {
    // Nothing runs, so the launched chain stopped before its first score.
    // Cancelled on purpose, it had no mechanics failure a Homeboy upgrade could fix.
    if (stoppedOnPurpose(pending.tail)) return cancelledUnscored({ site, chain, pending, next, changes: withoutUpgrade(observed), guided, tooled, memory });
    const failure = `${pending.slug} stopped before its first score (${pending.tail ? `${pending.tail.instance} ${pending.tail.status}` : 'no workflow instance'})`;
    // Keyed by slug: the retry launches a new instance of the same chain.
    if (memory.retried === pending.slug) return { action: 'report', key: `${pending.slug}:unscored`, message: `${site}: ${failure} again after a retry. Mechanics failure; not retrying.`, state: memory };
    return { action: 'launch', slug: pending.slug, message: `${site}: ${failure}. Mechanics failure; retrying once.`, state: { ...memory, retried: pending.slug } };
  }
  if (!chain) return { action: 'none' };
  const { slug, last, tail } = chain;
  const changes = homeboyFailed(last, tail) ? observed : withoutUpgrade(observed);
  const { launched, before, ...state } = memory;
  // Settle the previous relaunch once its chain has scored: did it reduce the
  // blockers? Only two measured passes can tell; a measurement gap is no strike.
  if (launched === slug && before && measured(before) && measured(last)) state.strikes = reduced(before, last) ? 0 : (state.strikes ?? 0) + 1;
  // Unmeasured passes are fixed in the loop's tools, so a tools change lifts the halt too.
  if (guided || (tooled && !measured(last) && !last.import_failed)) state.strikes = 0;
  const strikes = state.strikes ?? 0;
  if (last.solved) return { action: 'report', key: `${slug}:solved`, message: `${site}: solved by ${slug} (pass ${last.iteration}).`, state };
  if (last.step_budget_exceeded) {
    const { phase, elapsed_seconds } = last.step_budget_exceeded;
    return { action: 'report', key: `${slug}:${last.instance}:step_budget_exceeded`, message: `${site}: ${phase} exceeded its budget after ${elapsed_seconds.toFixed(1)}s. Adjust the workflow inputs before relaunching.`, state };
  }
  if (last.import_failed) {
    const failure = last.import_failed;
    const relevant = changes.filter((change) => !IMPORT_UNRELATED.some((prefix) => change.startsWith(prefix)));
    const what = `${slug} pass ${last.iteration}: the import failed deterministically (${failure.subject}), tracked at ${failure.issue_url ?? 'no issue'}`;
    if (relevant.length) {
      return { action: 'launch', slug: next, message: `${site}: relaunching as ${next}. ${what}; since then: ${relevant.join('; ')}.`, state: { ...state, launched: next, before: pick(last) } };
    }
    return { action: 'report', key: `${slug}:${last.instance}:import_failed`, message: `${site}: ${what}. Waiting on that issue (a fix closing it, guidance, or a tools fix linking it) or a capture client or importer release.`, state };
  }
  // An unmeasured chain's own open fix: relaunch once per head so the next pass confirms and lands it.
  const landing = measured(last) ? [] : fixes.filter((fix) => !(state.landing ?? []).includes(`${fix.pr}@${fix.head}`));
  if (landing.length) {
    return { action: 'launch', slug: next, land: landing.map((fix) => fix.pr), message: `${site}: relaunching as ${next} to confirm and land its open fix ${landing.map((fix) => fix.pr).join(' ')}. ${slug} stopped at ${summary(last)}.`,
      state: { ...state, strikes: 0, landing: [...(state.landing ?? []), ...landing.map((fix) => `${fix.pr}@${fix.head}`)].slice(-50), launched: next, before: pick(last) } };
  }
  if (strikes >= STRIKES) return { action: 'report', key: `${slug}:halted`, message: `${site}: halted. The last ${strikes} relaunches did not reduce its blockers (${summary(last)}). Guidance on one of its issues (including a linked tools fix or an owning-repo fix for an excepted issue)${measured(last) ? '' : ' or any loop tools change'} lifts the halt.`, state };
  const failed = tail && !stoppedOnPurpose(tail) && FAILED.has(tail.status) && slug !== state.retried;
  if (changes.length || failed) {
    const why = [...changes, ...(failed ? [`pass ${tail.instance} ended ${tail.status} (mechanics failure)`] : [])];
    return { action: 'launch', slug: next, message: `${site}: relaunching as ${next}. ${slug} stopped at ${summary(last)}; since then: ${why.join('; ')}.`, state: { ...state, launched: next, before: pick(last), ...(failed ? { retried: slug } : {}) } };
  }
  return { action: 'report', key: `${slug}:${tail?.instance ?? last.instance}:stopped`, message: `${site}: ${slug} stopped at ${summary(last)}; nothing it depends on has changed since ${last.at}. Waiting for a fix, a release or guidance.`, state };
}

// A chain cancelled before its first score is not retried as is. Once an input
// the site depends on changed since the cancelled instance finished (`changes`,
// `guided`, `tooled`, measured from then), the site relaunches with a new slug;
// until then the cancellation is reported once. A halt still holds unless the
// change is guidance or a tools change (the cancelled chain is unmeasured).
function cancelledUnscored({ site, chain, pending, next, changes, guided, tooled, memory }) {
  const stopped = `${pending.slug} was cancelled before its first score (${pending.tail.instance})`;
  const state = guided || tooled ? { ...memory, strikes: 0 } : memory;
  if (changes.length && (state.strikes ?? 0) < STRIKES) return relaunchAfterStop({ site, chain, next, state, what: stopped, changes });
  if (changes.length) return { action: 'report', key: `${pending.slug}:halted`, message: `${site}: halted. The last ${state.strikes} relaunches did not reduce its blockers; ${stopped}. Guidance on one of its issues or a loop tools change lifts the halt.`, state: memory };
  return { action: 'report', key: `${pending.slug}:${pending.tail.instance}:stopped`, message: `${site}: ${stopped}. Stopped on purpose; not retrying. A change to its inputs (a tracked issue, guidance, the loop's tools, a release) relaunches it.`, state: memory };
}

// Resume a stopped pass on changed inputs, not as a retry of the old slug.
function relaunchAfterStop({ site, chain, next, state, what, changes }) {
  const { instance: _i, before: _b, ...rest } = state;
  return { action: 'launch', slug: next, message: `${site}: relaunching as ${next}. ${what}; since then: ${changes.join('; ')}.`, state: { ...rest, launched: next, ...(chain ? { before: pick(chain.last) } : {}) } };
}

// When a cancelled instance finished: what its inputs are measured since. The
// `homeboy runs list --kind workflow` entities carry no finish time, only
// `created_at_ms`; the instance's creation then bounds its inputs.
export const cancelledAt = (tail) => {
  const finished = Date.parse(tail?.finished_at ?? tail?.updated_at ?? '');
  return Number.isFinite(finished) ? finished : Number(tail?.created_at_ms ?? NaN);
};

// The loop tools change, if the latest tools commit (`git log -1 --format='%ct %h'`)
// landed after `since` (ms). Pure.
export const toolsChangeSince = (log, since) => {
  const [seconds, sha] = String(log).trim().split(' ');
  return Number(seconds) * 1000 > since ? `${TOOLS_CHANGED} (${sha})` : null;
};

// What changed since a pass, beyond the changes every stopped chain watches.
// A chain that stopped on `stop_unchanged` or idle (triage.json `continue` or
// `idle`) resumes when the trunk or release of a repository that owns one of
// its blockers (the triage item's `repo`) moved; an idle chain also when a
// head it skipped moved or closed. `triage` is the pass's triage.json; `live`
// is { heads: { [pr]: { state, head } }, bases: { [repo]: sha } } as GitHub
// reports them now. A repository absent from `live.bases` is not compared.
// Pure.
export function stopChanges(triage, live = {}) {
  if (!triage?.idle && triage?.continue !== true) return [];
  const changes = [];
  for (const { pr, head } of triage.idle?.heads || []) {
    const now = live.heads?.[pr];
    if (!now) continue;
    if (now.state && now.state !== 'OPEN') changes.push(`${pr} ${now.state.toLowerCase()}`);
    else if (now.head && now.head !== head) changes.push(`${pr} head moved (${String(head).slice(0, 8)} -> ${now.head.slice(0, 8)})`);
  }
  const owners = blockerOwners(triage);
  for (const [repo, sha] of Object.entries(live.bases || {})) {
    const measured = triage.bases?.[repo];
    if (owners.has(repo) && sha && measured && sha !== measured) changes.push(`${repo} moved (${measured.slice(0, 8)} -> ${sha.slice(0, 8)})`);
  }
  return changes;
}

const blockerOwners = (triage) => new Set([...(triage?.tracked || []), ...(triage?.untracked || [])].map((item) => item.repo).filter(Boolean));

const pick = (line) => ({ blocker_count: line.blocker_count, occurrences: line.occurrences });
export const reduced = (before, after) => Boolean(after.solved) || (after.blocker_count ?? Infinity) < (before.blocker_count ?? Infinity) || (after.occurrences ?? Infinity) < (before.occurrences ?? Infinity);
const measured = (line) => line.blocker_count != null;
const summary = (line) => `pass ${line.iteration}, ${measured(line) ? `${line.blocker_count} blocker(s), ${line.occurrences ?? '?'} occurrence(s)` : 'blocker count unknown (measurement gaps)'}${line.idle ? ', idle (nothing to Cook, judge or land)' : ''}${line.excepted?.length ? `, excepted: ${line.excepted.join(' ')}` : ''}`;

const readLines = (file) => fs.readFileSync(file, 'utf8').trim().split('\n').filter(Boolean).map((line) => JSON.parse(line));
const homeboy = (...argv) => JSON.parse(execFileSync('homeboy', argv, { encoding: 'utf8', maxBuffer: 64 << 20, stdio: ['ignore', 'pipe', 'ignore'] }));

const tailOf = (instance, instances) => {
  let tail = instances.find((i) => i.instance === instance);
  for (let child; tail && (child = instances.find((i) => i.parent === tail.instance)); tail = child);
  return tail ?? null;
};

// `runs show` returns the record even when it exits nonzero for a failed or
// cancelled workflow. The listing has neither the tools pin nor step attempts.
function workflowRecord(instance) {
  if (!instance) return null;
  const { stdout } = spawnSync('homeboy', ['runs', 'show', instance, '--format', 'json'], { encoding: 'utf8', maxBuffer: 64 << 20 });
  try { return JSON.parse(stdout)?.data ?? null; } catch { return null; }
}

function toolsCrash(record) {
  if (record?.status !== 'failed' || !Array.isArray(record.steps)) return null;
  const stepId = (step) => step.key?.split('/')[1];
  const pin = record.steps.find((step) => stepId(step) === 'tools' && step.status === 'succeeded')?.output;
  if (!/^[a-f0-9]{40}$/.test(pin?.commit) || typeof pin.dir !== 'string') return null;
  const marker = `/loops/${pin.commit}/lab/`;
  const offset = pin.dir.lastIndexOf(marker);
  if (offset < 0) return null;
  const snapshot = pin.dir.slice(0, offset + marker.length);
  const failed = record.steps.filter((step) => step.status === 'failed');
  const step = failed.find((step) => record.reason?.startsWith(`step \`${stepId(step)}\` did not succeed:`)) ?? (failed.length === 1 ? failed[0] : null);
  const attempts = step?.attempts;
  if (!step || !stepId(step) || !Array.isArray(attempts) || attempts.length < 2 || step.attempt !== attempts.length) return null;
  const signature = (text) => {
    if (typeof text !== 'string') return null;
    // Ignore attempt-specific log lines and use the thrown error and its
    // top frame, not a tools frame further down an external error's stack.
    const match = [...text.matchAll(/^(\S*(?:Error|Exception)(?::[^\r\n]*)?)\r?\n[ \t]+at (.+)$/gm)].at(-1);
    if (!match) return null;
    const frame = match[2].replace(/^(?:.* \(|async )/, '').replace(/^file:\/\//, '').replace(/\)$/, '');
    return { error: match[1].trimEnd(), frame };
  };
  let first;
  for (const [i, attempt] of attempts.entries()) {
    if (attempt.status !== 'failed' || attempt.attempt !== i + 1) return null;
    // The record identifies every attempt. Some Homeboy versions only expose
    // the final step's error summary; read each attempt's recorded stderr in
    // place through Homeboy rather than inferring that the errors all match.
    let current = signature(attempt.error);
    if (!current && attempt.job_id) {
      const { stdout, status } = spawnSync('homeboy', ['runs', 'artifact', 'show', record.instance, `workflow-exec-${attempt.job_id}-stderr`, '--tail', '40'], { encoding: 'utf8' });
      if (status === 0) current = signature(stdout);
    }
    if (!current?.frame.startsWith(snapshot) || (first && (current.error !== first.error || current.frame !== first.frame))) return null;
    first = current;
  }
  return { step: stepId(step), error: first.error, commit: pin.commit };
}

const latestTools = (repo, format, ref = 'origin/main') => execFileSync('git', ['-C', repo, 'log', '-1', `--format=${format}`, ref, '--', ...TOOLS_PATHS], { encoding: 'utf8', stdio: ['ignore', 'pipe', 'ignore'] }).trim();

// Compare tools history, not the pass's finish time: a fix may land while a
// pass is still running, and an unrelated commit does not change the tools.
function toolsSinceCrash(repo, crash) {
  gitNetwork(['-C', repo, 'fetch', '-q', 'origin']);
  const [latest, short] = latestTools(repo, '%H %h').split(' ');
  let pinned;
  try { pinned = latestTools(repo, '%H', crash.commit); } catch { /* The pin is no longer available in this checkout. */ }
  const tooled = Boolean(pinned && latest && latest !== pinned);
  return { crash, tooled, changes: tooled ? [`${TOOLS_CHANGED} (${short})`] : [] };
}

// The site's latest chain: the highest <site>-s<N> with a scoreboard, and the
// newest instance descended from its last scored pass.
function latestChain(site, runs, instances) {
  const own = new RegExp(`^(${site.replace(/[^\w-]/g, '')}-s\\d+)-scoreboard\\.jsonl$`);
  const slug = fs.readdirSync(runs).reduce((best, name) => {
    const candidate = name.match(own)?.[1];
    return chainNumber(candidate) > chainNumber(best) ? candidate : best;
  }, null);
  if (!slug) return null;
  const last = readLines(path.join(runs, `${slug}-scoreboard.jsonl`)).at(-1);
  return { slug, n: chainNumber(slug), last, tail: tailOf(last.instance, instances) };
}

function ledgerLaunches(runs) {
  const file = path.join(runs, 'interventions.jsonl');
  if (!fs.existsSync(file)) return [];
  return fs.readFileSync(file, 'utf8').split('\n').filter(Boolean).flatMap((line) => { try { return [JSON.parse(line)]; } catch { return []; } })
    .filter((entry) => entry?.action === 'launch');
}

// For tracking pending chains, follow the newest launch that started an
// instance (ops/launch.sh: {action, slug, instance, by}) and its descendants.
function newestLaunch(launches, instances) {
  const latest = launches.reduce((best, entry) => (entry.instance && chainNumber(entry.slug) >= chainNumber(best?.slug) ? entry : best), null);
  const tail = latest && tailOf(latest.instance, instances);
  return tail ? { slug: latest.slug, tail } : null;
}

// Every chain's scoreboard lines for each site. A line another chain is still
// appending is skipped.
export function siteBoards(sites, runs) {
  const names = fs.readdirSync(runs);
  return Object.fromEntries(sites.map((site) => [site, names.filter((name) => new RegExp(`^${site.replace(/[^\w-]/g, '')}-s\\d+-scoreboard\\.jsonl$`).test(name))
    .flatMap((name) => fs.readFileSync(path.join(runs, name), 'utf8').trim().split('\n').filter(Boolean).flatMap((line) => { try { return [JSON.parse(line)]; } catch { return []; } }))]));
}
// The cost note every report ends with: this site's, then all listed sites'.
export const costNote = (summary, site) => `Cost, ${site}: ${formatCost(summary.sites[site])}.\nCost, all sites: ${formatCost(summary.total)}.`;

const issuesOf = (value) => [...new Set(JSON.stringify(value).match(/https:\/\/github\.com\/[\w.-]+\/[\w.-]+\/issues\/\d+/g) || [])];

// What changed since the chain's last pass scored. `cancelled` (a ms
// timestamp) measures instead from when a chain cancelled before its first
// score finished; the site's latest scored chain (if any) still supplies the
// issues it tracks, and idle-pass heads and open fixes do not apply.
function changesSince(chain, runs, repo, cancelled = null) {
  const since = cancelled ?? Date.parse(chain.last.at);
  const changes = [];
  let guided = false;
  let tooled = false;
  const last = chain?.last ?? {};
  const triage = chain ? path.join(runs, `${chain.slug}-p${last.iteration}-triage`, 'triage.json') : '';
  const record = triage && fs.existsSync(triage) ? JSON.parse(fs.readFileSync(triage, 'utf8')) : null;
  // A routed import failure has no triage: its one issue is on the scoreboard line.
  const issues = [...new Set([...(record ? issuesOf(record) : []), ...(last.import_failed?.issue_url?.startsWith('https://') ? [last.import_failed.issue_url] : [])])];
  for (const url of issues) {
    const issue = JSON.parse(gh('issue', 'view', url, '--json', 'state,closedAt,comments'));
    if (issue.state === 'CLOSED' && Date.parse(issue.closedAt) > since) changes.push(`${url} closed`);
    if (issue.comments.some((c) => Date.parse(c.createdAt) > since && isGuidance(c.body))) { changes.push(`guidance on ${url}`); guided = true; }
  }
  // A chain can stop with every finding held. A release on a held PR is
  // new guidance just as a release on the issue is.
  const heldPulls = new Set((record?.tracked ?? []).flatMap(({ held_on }) => (held_on ?? [])
    .filter((url) => /^https:\/\/github\.com\/[\w.-]+\/[\w.-]+\/pull\/\d+$/.test(url))));
  const allowlist = issues.length || heldPulls.size ? trustedAccounts() : [];
  for (const pr of heldPulls) {
    const { comments } = JSON.parse(gh('pr', 'view', pr, '--json', 'comments'));
    if (comments.some((c) => Date.parse(c.createdAt) > since && trustedComment(c, allowlist) && isRelease(c.body))) {
      changes.push(`release on ${pr}`);
      guided = true;
    }
  }
  const repos = JSON.parse(fs.readFileSync(new URL('./repos.json', import.meta.url), 'utf8'));
  // Merged fixes that link a stopped chain's issues are guidance. Tools fixes
  // must be in origin/main; owning-branch fixes count only for exceptions.
  const noteFixes = (label, urls, pulls) => {
    for (const { pr, issue } of toolsFixesSince(urls, pulls, since)) { changes.push(`${label} ${pr} links ${issue}`); guided = true; }
  };
  gitNetwork(['-C', repo, 'fetch', '-q', 'origin']);
  if (issues.length) noteFixes('tools fix', issues, toolsPulls(repos[TOOLS_LANE.repo].github, allowlist, { clone: repo, base: 'origin/main' }));
  const exceptions = (record?.tracked || []).filter((item) => item.excepted && item.issue_url);
  for (const owner of new Set(exceptions.map((item) => item.repo))) {
    const target = repos[owner];
    if (!target?.branch) continue;
    const urls = [...new Set(exceptions.filter((item) => item.repo === owner).map((item) => item.issue_url))];
    noteFixes('owning-repo fix', urls, owningPulls(target.github, target.branch));
  }
  const tools = toolsChangeSince(latestTools(repo, '%ct %h'), since);
  if (tools) { changes.push(tools); tooled = true; }
  const client = JSON.parse(fs.readFileSync(new URL('./compare-client.json', import.meta.url), 'utf8')).owner_repo;
  const github = Object.values(repos).find((r) => r.github.endsWith(`/${client}`))?.github;
  const release = github && JSON.parse(gh('release', 'view', '-R', github, '--json', 'tagName,publishedAt'));
  if (release && Date.parse(release.publishedAt) > since) changes.push(`capture client ${release.tagName} released`);
  // The importer release is an input of the failed import too.
  if (last.import_failed) {
    const importer = JSON.parse(gh('release', 'view', '-R', repos['static-site-importer'].github, '--json', 'tagName,publishedAt'));
    if (Date.parse(importer.publishedAt) > since && importer.tagName !== last.import_failed.inputs?.importer) changes.push(`importer ${importer.tagName} released`);
  }
  // A chain stopped idle or on stop_unchanged resumes when a head it skipped
  // or the trunk of a repository owning one of its blockers moves.
  if (cancelled == null && (record?.idle || record?.continue === true)) changes.push(...stopChanges(record, liveInputs(record)));
  // Recorded always; decide() counts it only for a pass Homeboy's mechanics failed.
  const homeboyBin = execFileSync('bash', ['-c', 'command -v homeboy'], { encoding: 'utf8' }).trim();
  if (fs.statSync(fs.realpathSync(homeboyBin)).mtimeMs > since) changes.push(`${HOMEBOY_UPGRADED} (${execFileSync(homeboyBin, ['--version'], { encoding: 'utf8' }).trim()})`);
  return { changes, guided, tooled, fixes: cancelled == null ? openFixes(chain, runs) : [] };
}

// What a stopped pass's inputs are now: each skipped head's state and commit,
// Blocks Engine's trunk head and the commit of the latest importer release.
function liveInputs(triage) {
  const repos = JSON.parse(fs.readFileSync(new URL('./repos.json', import.meta.url), 'utf8'));
  const heads = Object.fromEntries((triage.idle?.heads || []).map(({ pr }) => {
    const view = JSON.parse(gh('pr', 'view', pr, '--json', 'state,headRefOid'));
    return [pr, { state: view.state, head: view.headRefOid }];
  }));
  const engine = repos['blocks-engine'];
  const trunk = gitNetwork(['ls-remote', `https://github.com/${engine.github}.git`, `refs/heads/${engine.branch}`]).split(/\s/)[0] || null;
  const importer = repos['static-site-importer'].github;
  const tag = JSON.parse(gh('release', 'view', '-R', importer, '--json', 'tagName')).tagName;
  const release = gh('api', `repos/${importer}/commits/${tag}`, '--jq', '.sha').trim() || null;
  return { heads, bases: { 'blocks-engine': trunk, 'static-site-importer': release } };
}

// The last pass's open fixes for its unmeasured findings (the tools lane):
// triage recorded each from the loop's trusted publications. One a pass
// refuted at its current head is not confirmable.
function openFixes(chain, runs) {
  const triage = path.join(runs, `${chain.slug}-p${chain.last.iteration}-triage`, 'triage.json');
  if (measured(chain.last) || !fs.existsSync(triage)) return [];
  const items = (JSON.parse(fs.readFileSync(triage, 'utf8')).tracked || []).filter((item) => item.lane === 'tools' && item.open_pr && !item.excepted);
  return items.flatMap((item) => {
    const pr = JSON.parse(gh('pr', 'view', item.open_pr, '--json', 'state,headRefOid'));
    if (pr.state !== 'OPEN' || (item.refuted?.pr === item.open_pr && item.refuted.head === pr.headRefOid)) return [];
    return [{ pr: item.open_pr, head: pr.headRefOid }];
  });
}

function send(message) {
  console.log(message);
  if (!args.transport || !args.route) return;
  execFileSync('homeboy', ['workflow', 'run', new URL('./report.json', import.meta.url).pathname, '--input', `message=${message}`, '--notification-transport', args.transport, '--notification-route', args.route], { stdio: 'ignore' });
}

if (isEntry(import.meta.url)) {
  const runs = args.runs;
  const stateFile = path.join(runs, '.supervisor.json');
  const state = fs.existsSync(stateFile) ? JSON.parse(fs.readFileSync(stateFile, 'utf8')) : { sites: {}, reported: [] };
  const instances = homeboy('runs', 'list', '--kind', 'workflow').data.entities.filter((i) => i.workflow === 'import-findings-loop');
  const running = instances.filter((i) => !TERMINAL.has(i.status)).map((i) => i.instance);
  const done = [];
  let cost = null;
  if (running.length) done.push({ action: 'wait', running });
  else {
    const launcher = args.launcher || new URL('./ops/launch.sh', import.meta.url).pathname;
    const sites = args.sites.split(',').filter(Boolean);
    const namedSites = JSON.parse(fs.readFileSync(new URL('./sites.json', import.meta.url), 'utf8'));
    cost = costSummary(siteBoards(sites, runs));
    const report = (message, site) => send(`${message}\n${costNote(cost, site)}`);
    const ledger = ledgerLaunches(runs);
    for (const site of sites) {
      const memory = state.sites[site] ?? {};
      const chain = latestChain(site, runs, instances);
      const own = new RegExp(`^${site.replace(/[^\w-]/g, '')}-s\\d+$`);
      const launches = ledger.filter((entry) => own.test(entry.slug ?? ''));
      const launched = memory.launched && memory.launched !== chain?.slug ? { slug: memory.launched, tail: tailOf(memory.instance, instances) } : null;
      const newer = launched && newestLaunch(launches, instances);
      const { pending, memory: resolved, wait } = resolvePending({ chain, pending: launched, newer, memory });
      // A chain cancelled before its first score: its inputs are measured since it finished.
      const cancelled = pending && stoppedOnPurpose(pending.tail) && !chain?.last.solved ? cancelledAt(pending.tail) : NaN;
      const tail = (pending ?? chain)?.tail;
      const record = !wait && tail?.status === 'failed' && (pending || !chain.last.solved) ? workflowRecord(tail.instance) : null;
      const crash = toolsCrash(record);
      const inputs = crash ? toolsSinceCrash(args.repo, crash)
        : !pending && !wait && chain && !chain.last.solved ? changesSince(chain, runs, args.repo)
        : Number.isFinite(cancelled) ? changesSince(chain, runs, args.repo, cancelled) : {};
      const decision = decide({ site, chain, pending, ...inputs, memory: resolved, newer, launches });
      if (decision.state) state.sites[site] = decision.state;
      if (decision.action === 'report' && !state.reported.includes(decision.key)) { report(decision.message, site); state.reported.push(decision.key); }
      if (decision.action === 'launch') {
        // studio.mjs exports this process's Studio CLI (the supervisor's pin) on
        // load. A chain runs the one its own tools pin, so it is not passed on.
        // --wp-version (the supervisor's `wp_version` input) becomes the chain's
        // `wp_version` input (run.sh LOOP_WP_VERSION); empty keeps the loop's pin.
        const { IMPORT_LOOP_STUDIO: _, ...env } = process.env;
        if (args['wp-version']) env.LOOP_WP_VERSION = args['wp-version'];
        const source = namedSites[site]?.url ? site : (record ?? workflowRecord(tail?.instance))?.inputs?.url || site;
        const run = spawnSync(launcher, ['--by', 'supervisor', source, decision.slug], { encoding: 'utf8', maxBuffer: 64 << 20, timeout: 20 * 60_000, env });
        const instance = run.status === 0 ? run.stdout.match(/wf-import-findings-loop-[0-9a-f]{12}/)?.[0] ?? null : null;
        if (instance) state.sites[site] = { ...state.sites[site], launched: decision.slug, instance };
        else state.sites[site] = memory; // nothing launched: the same decision comes due next tick
        const failure = !instance && `${site}: launching ${decision.slug} failed (exit ${run.status ?? run.signal}).\n${`${run.stdout}\n${run.stderr}`.trim().slice(-1500)}`;
        if (failure && !state.reported.includes(`${decision.slug}:launch-failed`)) { report(failure, site); state.reported.push(`${decision.slug}:launch-failed`); }
        if (instance) report(`${decision.message} Instance: ${instance}.`, site);
      }
      done.push({ site, ...decision, state: undefined });
      if (decision.action === 'launch') break;
    }
  }
  state.reported = state.reported.slice(-200);
  fs.writeFileSync(stateFile, `${JSON.stringify(state, null, 2)}\n`);
  fs.writeFileSync(process.env.HOMEBOY_STEP_OUTPUT || '/dev/stdout', `${JSON.stringify({ decisions: done, ...(cost ? { cost } : {}) })}\n`);
}
