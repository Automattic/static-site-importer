#!/usr/bin/env node
// Loop step, before merge: re-check every open fix on its head.
//
// A tracked finding lists acceptance cells, one per route/width it was seen
// in, each on the full captured page. Each head re-imports the capture as
// triage did. A fix is confirmed only when its reduced page passes or, without
// one, the shared check comparison shows its finding cleared, at least a fifth
// fewer of its own occurrences, or as many with at least a fifth less excess
// past their limits (IMPROVED_RATIO, 0.8); and no other growing blocker and no
// visual regression. Each head's own change goes on the commit the pass measured for
// its repository (triage's `bases`, gates/merge-onto.sh) and enters the re-import as repos.json's
// `candidate` says: the transformer, the importer, or the capture client
// (which re-exports the pass's capture). Fixes in a repository with no
// `candidate` are unconfirmed.
//
// Usage: node confirm.mjs --triage <triage.json> --blocks-engine <clone> --work <dir>
//          [--issue <url> | --uncooked 1] [--merge 1] [--corpus <dir> [--corpus-sites a,b]]
// Output: {confirmed:[{pr, head}], refuted:[{pr, head, cells}], unconfirmed:[{pr, head, reason}],
//          merge:[{github, number, sha}], merge_count, landing:[{pr, head, state, reason, ...}],
//          merged:[github#number], confirm_path}
// --issue confirms one tracked issue's pull requests: the loop runs it per Cook,
// as soon as that Cook settles, so a fix merges without waiting for the pass's
// slowest Cook. --uncooked 1 confirms the tracked issues no Cook works this
// pass, alongside the Cooks. Confirmed drafts are marked ready for review.
// A pull request on a private site is refused when its added lines name the site,
// and its title and body are rewritten to the site's id before it lands
// (public-text.mjs).
// `merge` is the confirmed PRs still at the checked head; with --merge 1
// Homeboy lands those with a recorded Cook publication. No human approves:
// confirmation, green CI and the corpus status are the merge contract.

import { spawnSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';
import { args, cellsAtHead, checkHeads, clearLandings, collateralAtHead, containsCommit, cookHistory, CORPUS_CONTEXT, gh, importAtHead, linkedPullRequests, mergedHead, printedVerdict, pullRequestHeld, recordLandings, repoClone, treeAt, trustedAccounts, withPullRequestNotes } from './lib.mjs';
import { triageNames } from './imported-names.mjs';
import { declareSite, publicDiffNames, publicId, publicText } from './public-text.mjs';
import { corpusCheck, corpusNote, corpusStatus, namesNote, warningsNote } from './corpus-check.mjs';
import { toolsHead } from './gates/tools.mjs';
import { useStudio, useWordPress } from './studio.mjs';
import { unchangedRefutation } from './decide.mjs';
import { readJson } from './triage-history.mjs';
import { trustedComments } from './finding-record.mjs';

// accept.mjs's verdict line lists warnings: blockers the fix ran past their limit without failing anywhere new.
const collateralWarnings = (report) => printedVerdict(report[0])?.warnings || [];

const here = path.dirname(new URL(import.meta.url).pathname);
for (const required of ['triage', 'blocks-engine', 'work']) if (!args[required]) throw new Error(`confirm_argument_missing: --${required}`);
const repos = JSON.parse(fs.readFileSync(path.join(here, 'repos.json'), 'utf8'));
const triage = JSON.parse(fs.readFileSync(args.triage, 'utf8'));
// Re-imports run the WordPress version the pass's triage recorded (or --wp-version).
useWordPress(args['wp-version'] || triage.reimport?.wordpress);
const runsRoot = path.dirname(path.dirname(path.resolve(args['blocks-engine'])));
declareSite({ site: triage.url, runs: triage.runs ?? runsRoot, names: triageNames(triage) });
const clones = Object.fromEntries(Object.entries(repos).map(([name, repo]) => [
  name, name === 'blocks-engine' ? args['blocks-engine'] : repoClone(repo.github, runsRoot),
]));
const log = (...parts) => console.error('[confirm]', ...parts);

// One pull request can fix several tracked findings: it is confirmed only
// when the shared acceptance comparison passes for each finding.
process.env.PREDICATE_CAPTURE = triage.reimport.capture;
const verdicts = new Map();
// A shared Cook works every issue it lists; its own confirm judges its pull request on all of them.
const cooked = new Set((triage.cook_items || []).flatMap((cook) => [cook.issue_url, ...(cook.shared || []).map((other) => other.issue_url)]));
const allowlist = trustedAccounts();
const skippedHeads = readJson(path.join(path.dirname(args.triage), 'skipped-heads.json')) || {};
const linked = new Map(triage.tracked.map((item) => [item, linkedPullRequests(item.issue_url, allowlist)]));
// A skipped finding must also veto measuring/merging that head through
// another linked finding. A Cook that advances the head invalidates the skip,
// and a tools-lane skip holds only for the tools commit it was judged with.
const skipped = new Set(triage.tracked.flatMap((item) => linked.get(item)
  .filter((pr) => skippedHeads[item.signature]?.some((prior) => unchangedRefutation(pr, prior, triage.bases, item.lane === 'tools' ? triage.tools_commit ?? null : undefined)))
  .map((pr) => pr.url)));
for (const [item, prs] of linked) linked.set(item, prs.filter((pr) => !skipped.has(pr.url)));
// Held findings and findings waiting for measurement or release are not judged this pass.
const eligible = triage.tracked.filter((item) => !item.held_on?.length && !item.measurement_pending && !item.awaiting_release);
const chosen = eligible.filter((item) => args.issue ? item.issue_url === args.issue : args.uncooked ? !cooked.has(item.issue_url) : true);
// A pull request linked to several findings is judged on all of them.
const prs = new Set(chosen.flatMap((item) => linked.get(item).map((pr) => pr.url)));
const scope = eligible.filter((item) => chosen.includes(item) || linked.get(item).some((pr) => prs.has(pr.url)));
const headAt = (item) => ({ clone: clones[item.repo], candidate: repos[item.repo]?.candidate, base: triage.bases?.[item.repo], transformer: triage.transformer, work: args.work, reimport: triage.reimport, site: triage.site, url: triage.url, routes: triage.routes, trunk: triage.trunk, base_findings: triage.findings_path });
// Every head a Cook moved since triage, checked at once.
const stopped = await checkHeads(scope.flatMap((item) => item.lane !== 'tools' && repos[item.repo]?.candidate && clones[item.repo] && triage.bases?.[item.repo] && item.cells?.length
  ? linked.get(item).filter((pr) => !(item.head_check?.pr === pr.url && item.head_check.head === pr.headRefOid)).map((pr) => ({ item, pr, at: headAt(item) }))
  : []));
for (const item of scope) {
  for (const pr of linked.get(item)) {
    if (stopped.has(pr.url)) continue;
    const verdict = verdicts.get(pr.url) || { head: pr.headRefOid, github: pr.github, number: pr.number, failing: [], reasons: [], warnings: [] };
    verdicts.set(pr.url, verdict);
    if (item.lane === 'tools') {
      const prior = item.tools_check?.head === pr.headRefOid ? item.tools_check.verdict : null;
      // Confirm runs from the staged gate-tools copy, which is not a git
      // checkout: the pinned tools commit comes from triage's checkout.
      if (!prior && !triage.tools_base) { verdict.reasons.push(`triage.json records no tools_base to check ${item.signature} against`); continue; }
      useStudio(triage.reimport.studio);
      const outcome = prior || await toolsHead(item, pr, {
        base: triage.tools_base, clone: clones[item.repo], work: path.resolve(args.work), corpus: args.corpus, sites: args['corpus-sites'], transformer: triage.transformer, zip: triage.reimport.ssi_zip, findings: triage.findings_path, capture: triage.reimport.capture, wpCli: triage.wp_cli,
      });
      if (outcome.reused) log(pr.url, item.signature, 'reuses the Cook gate verdict on the same tools files');
      if (!outcome.pass) verdict.failing.push({ signature: item.signature, tools: outcome });
      continue;
    }
    const candidate = repos[item.repo]?.candidate;
    if (candidate && clones[item.repo] && triage.bases?.[item.repo]) verdict.at = { item, pr, at: headAt(item) };
    if (!candidate || !clones[item.repo] || !triage.bases?.[item.repo]) { verdict.reasons.push(`the re-import does not run ${item.repo} code`); continue; }
    // A deterministic import failure (import-failed-cook.mjs): the head is
    // confirmed when the frozen failing inputs import and serve with it.
    if (item.check === 'import_failed') {
      const outcome = importAtHead(item, pr, headAt(item));
      log(pr.url, item.signature, `frozen import=${outcome.exit}`);
      if (outcome.exit !== 'imported') verdict.failing.push({ signature: item.signature, route: 'site', exit: outcome.exit, reason: outcome.reason });
      continue;
    }
    if (!item.cells?.length) { verdict.reasons.push(`no acceptance cells for ${item.signature}`); continue; }
    const at = headAt(item);
    // A head no Cook moved since triage was checked there, on this capture and release.
    const prior = item.head_check?.pr === pr.url && item.head_check.head === pr.headRefOid ? item.head_check : null;
    const cells = (prior?.cells || cellsAtHead(item, pr, at)).map((cell) => ({ signature: item.signature, ...cell }));
    log(pr.url, item.signature, prior ? '(checked by triage)' : '', cells.map((c) => `${c.route}@${c.width}=${c.exit}`).join(' '));
    verdict.failing.push(...cells.filter((c) => c.exit === 'import_failed'));
    if (cells.some((c) => c.exit === 'import_failed')) continue;
    const collateral = prior?.collateral || collateralAtHead(item, pr, at);
    if (collateral.reused) log(pr.url, item.signature, 'reuses the Cook gate acceptance verdict');
    log(pr.url, item.signature, `collateral=${collateral.exit}`);
    if (collateral.exit === 1) verdict.failing.push({ signature: item.signature, collateral: collateral.report });
    else if (collateral.exit === 0) verdict.warnings.push(...collateralWarnings(collateral.report));
    else if (collateral.exit) verdict.reasons.push(`collateral comparison failed for ${item.signature}: ${collateral.report.at(-1)}`);
  }
}
// Cross-site no-regression: a transformer or importer head that passes here
// must also leave every frozen corpus site no worse than this pass's trunk
// and release (corpus-check.mjs). Without --corpus the check is reported as
// not configured; a head it cannot measure stays unconfirmed.
const corpus = await corpusCheck({ corpus: args.corpus, sites: args['corpus-sites'], triage, here, log,
  // Client heads need fresh captures, not frozen replays. Leave their status to corpus-pr.mjs.
  heads: [...verdicts.values()].filter((v) => !v.failing.length && !v.reasons.length && v.at && v.at.at.candidate.slot !== 'client').map((v) => {
    const { item, pr, at } = v.at;
    const dir = mergedHead(item, pr, at);
    return { verdict: v, key: `${pr.github}#${pr.number}`, ...(at.candidate.slot === 'transformer' ? { transformer: path.join(dir, at.candidate.paths[0]) } : at.candidate.slot === 'importer' ? { transformer: triage.transformer, importer: dir, importerBase: treeAt(at.base, path.join(path.resolve(args.work), `importer-${at.base.slice(0, 12)}`), { clone: at.clone, paths: at.candidate.paths }) } : { skip: `the frozen corpus does not exercise ${at.candidate.slot} candidates` }) };
  }) });
const entries = [...verdicts];
// A head this pass replayed carries its corpus verdict as the required status
// `import-loop/corpus`, so landing reads it now instead of waiting for the
// corpus-pr cadence to reach the head. A head whose collateral or own finding
// already failed was not replayed and keeps whatever status it has.
for (const [pr, v] of entries) {
  if (!corpus.summary.heads?.some((h) => h.pr === `${v.at?.pr.github}#${v.at?.pr.number}`)) continue;
  const status = corpusStatus(v, corpus.summary.sites || []);
  gh('api', `repos/${v.at.pr.github}/statuses/${v.head}`, '-f', `state=${status.state}`, '-f', `context=${CORPUS_CONTEXT}`, '-f', `description=${status.description}`);
  log(pr, 'corpus status', status.state, status.description);
}
// A head whose added lines name a private site is refused, whatever it measures.
if (publicId()) for (const [pr, v] of entries.filter(([, v]) => !v.failing.length && !v.reasons.length)) {
  let names;
  try { names = publicDiffNames(gh('pr', 'diff', pr)); } catch (error) { v.reasons.push(`could not read the diff to check it for the site's name: ${String(error.stderr || error.message).trim().split('\n').pop()}`); continue; }
  if (!names.length) continue;
  const lines = names.map(({ file, line }) => (line === null ? file : `${file}:${line}`));
  log(pr, `names the site at ${lines.join(', ')}`);
  v.failing.push({ names: lines, reason: `added lines name the imported site: ${lines.join(', ')}` });
  gh('pr', 'comment', pr, '--body', `${namesNote(v.head, lines.slice(0, 50))}\n\nAI disclosure: posted by the import loop (Franklin, Claude Opus via Pi).`);
}
const refuted = entries.filter(([, v]) => v.failing.length).map(([pr, v]) => ({ pr, head: v.head, cells: v.failing }));
const unconfirmed = entries.filter(([, v]) => !v.failing.length && v.reasons.length).map(([pr, v]) => ({ pr, head: v.head, reason: [...new Set(v.reasons)].join("; ") }));
const confirmed = entries.filter(([, v]) => !v.failing.length && !v.reasons.length).map(([pr, v]) => ({ pr, head: v.head, warnings: v.warnings }));
// A confirmed fix that ran another over-budget blocker further past its limit
// says so on its pull request before it lands: the warning is recorded, and the
// blocker stays tracked for the next pass.
// Record the regressed cells and their measured captures so triage can
// disregard refusals once those captures are replaced.
for (const [pr, v] of entries) for (const { corpus: regressed, baseline } of v.failing) {
  if (regressed) gh('pr', 'comment', pr, '--body', `${corpusNote(v.head, regressed, baseline)}\n\nAI disclosure: posted by the import loop (Franklin, Claude Opus via Pi).`);
}
for (const c of confirmed.filter((c) => c.warnings.length)) gh('pr', 'comment', c.pr, '--body', `${warningsNote(c.head, triage.url, c.warnings, readJson(triage.findings)?.findings)}\n\nAI disclosure: posted by the import loop (Franklin, Claude Opus via Pi).`);
// `homeboy agent-task ship` returns structured outcomes even when some children
// did not merge (nonzero exit). Read stdout before treating a command failure as a blocker.
function homeboy(argv, timeout, retryOnTimeout = false) {
  const spawn = () => spawnSync('homeboy', argv, { encoding: 'utf8', stdio: ['ignore', 'pipe', 'inherit'], maxBuffer: 64 << 20, timeout });
  let run = spawn();
  if (retryOnTimeout && run.error?.code === 'ETIMEDOUT') {
    run = spawn();
    if (run.error?.code === 'ETIMEDOUT') return { reason: run.error.message };
  }
  try {
    const result = JSON.parse(run.stdout);
    return { data: result.data, reason: result.diagnostics?.message ?? result.data?.failure?.summary ?? result.summary };
  } catch {
    return { reason: run.error?.message ?? `unexpected Homeboy output (exit ${run.status ?? run.signal})` };
  }
}

// Homeboy reports each child's final state: merged, waiting, repair_requested
// or blocked (an unfinished child keeps its last observed state on timeout).
const landingOutcome = (child) => ({ state: child.state, reason: child.operator_reason, timed_out: child.timed_out === true });

// Tests can shorten the per-attempt Cook history limit with a positive millisecond override.
const historyTimeoutOverride = Number(process.env.IMPORT_LOOP_HISTORY_TIMEOUT_MS);
const HISTORY_TIMEOUT_MS = Number.isSafeInteger(historyTimeoutOverride) && historyTimeoutOverride > 0 ? historyTimeoutOverride : 300_000;
const SHIP_SECONDS = 50 * 60;
// Allow for an in-flight replay (~30 minutes), the next 15-minute tick,
// another replay ahead of the client (~30 minutes), and up to 20 minutes
// for the client itself. Keep the wait within the two-hour landing record age.
const CLIENT_SHIP_SECONDS = 105 * 60;
const merge = [];
const landing = [];
const children = [];
const batchNotice = '<!-- import-loop:release-batch -->';
const batches = new Map();
function releaseBatches(github) {
  if (!batches.has(github)) {
    try {
      // Read all open PRs directly: search can lag and miss a newly opened batch.
      const open = JSON.parse(gh('api', '--paginate', '--slurp', `repos/${github}/pulls?state=open&per_page=100`))
        .flat().find(({ head }) => head.ref.startsWith('release/'));
      const merged = JSON.parse(gh('pr', 'list', '-R', github, '--state', 'merged', '--search', 'head:release/',
        '--json', 'url,headRefName,mergeCommit', '-L', '1000'));
      if (merged.length >= 1000) throw new Error('merged batch search reached its limit');
      batches.set(github, { open, merged: merged.filter(({ headRefName }) => headRefName.startsWith('release/')) });
    } catch {
      batches.set(github, null);
    }
  }
  return batches.get(github);
}
for (const { pr, head } of confirmed) {
  const { github, number } = verdicts.get(pr);
  const outcome = { pr, head };
  if (args.merge) landing.push(outcome);
  // Check the live head before changing review state or handing it to Homeboy.
  const review = JSON.parse(gh('pr', 'view', pr, '--json', publicId() ? 'headRefOid,isDraft,title,body' : 'headRefOid,isDraft'));
  if (review.headRefOid !== head) {
    Object.assign(outcome, { state: 'waiting', reason: 'head changed since confirmation' });
    if (!args.merge) log(pr, outcome.reason);
    continue;
  }
  // A hold may have arrived after triage, on the PR or any tracked issue it fixes.
  const issues = new Set([...linked].filter(([, pulls]) => pulls.some(({ url }) => url === pr)).map(([item]) => item.issue_url));
  let notified = false;
  for (const [kind, url] of [['pr', pr], ...[...issues].map((issue) => ['issue', issue])]) {
    try {
      const comments = trustedComments(JSON.parse(gh(kind, 'view', url, '--json', 'comments')), allowlist);
      if (kind === 'pr') notified = comments.some(({ body }) => body.startsWith(batchNotice));
      const held = kind === 'pr' ? pullRequestHeld(comments, triage.url) : cookHistory(withPullRequestNotes(comments, []), triage.url).held;
      if (held) Object.assign(outcome, { state: 'blocked', reason: `hold on ${url}` });
    } catch {
      Object.assign(outcome, { state: 'blocked', reason: `could not read comments on ${url} to check for a hold` });
    }
    if (outcome.state === 'blocked') break;
  }
  if (outcome.state === 'blocked') {
    if (!args.merge) log(pr, outcome.reason);
    continue;
  }
  // Its title and body become the merge commit's message: gh.mjs sends them with the site's id.
  if ([review.title, review.body].some((text) => text && publicText(text) !== text)) {
    gh('api', '-X', 'PATCH', `repos/${github}/pulls/${number}`, '-f', `title=${review.title}`, '-f', `body=${review.body ?? ''}`);
  }
  if (review.isDraft) gh('pr', 'ready', pr);
  if (args.merge) {
    const batch = releaseBatches(github);
    const repo = Object.keys(repos).find((name) => repos[name].github.toLowerCase() === github.toLowerCase());
    let unreadable = !batch;
    const containing = batch?.merged.find(({ mergeCommit }) => {
      const contains = clones[repo] && mergeCommit?.oid ? containsCommit(clones[repo], mergeCommit.oid, head) : null;
      if (contains === null) unreadable = true;
      return contains === true;
    });
    if (containing) {
      Object.assign(outcome, { state: 'merged', reason: `head contained in release batch ${containing.url}` });
      continue;
    }
    if (unreadable) {
      Object.assign(outcome, { state: 'blocked', reason: `could not read release batch state for ${github}` });
      continue;
    }
    if (batch.open) {
      const reason = `Confirmed and ready for the next batch; release batch ${batch.open.html_url} is open.`;
      Object.assign(outcome, { state: 'waiting', reason });
      if (!notified) gh('pr', 'comment', pr, '--body', `${batchNotice}\n${reason}\n\nAI disclosure: posted by the import loop (Franklin, Claude Opus via Pi).`);
      continue;
    }
  }
  merge.push({ github, number, sha: head });
  if (!args.merge) continue;
  // PR history covers both this pass's Cook and an earlier Cook on an uncooked
  // finding, including rework whose task URL was the PR instead of the issue.
  const history = homeboy(['agent-task', 'history', '--task-url', pr], HISTORY_TIMEOUT_MS, true);
  const cook = history.data?.entries?.find((entry) => entry.pr_url === pr && entry.outcome === 'published' && entry.cook_id);
  if (!cook) {
    Object.assign(outcome, { state: 'blocked', reason: history.reason ?? 'no recorded Cook publication for this PR' });
    continue;
  }
  outcome.cook_id = cook.cook_id;
  children.push(outcome);
}

if (children.length) {
  const transport = args['notification-transport'] ?? process.env.HOMEBOY_NOTIFICATION_TRANSPORT;
  const route = args['notification-route'] ?? process.env.HOMEBOY_NOTIFICATION_ROUTE;
  // Ship reports every child within its own bound; the process limit leaves it
  // room to write that report (on the Lab, ship ran past its default hour and
  // the kill lost every child's outcome).
  // corpus-pr.mjs replays the heads ship waits on first, from these records.
  const shipSeconds = children.some(({ pr }) => verdicts.get(pr).at?.at.candidate.slot === 'client') ? CLIENT_SHIP_SECONDS : SHIP_SECONDS;
  const records = recordLandings(runsRoot, children.map(({ pr, head }) => ({ repo: verdicts.get(pr).github, pr, head })));
  let shipped;
  try {
    shipped = homeboy(['agent-task', 'ship', '--required-check', CORPUS_CONTEXT, '--timeout-seconds', String(shipSeconds),
      ...children.flatMap(({ pr, cook_id }) => ['--child', `${cook_id}=${pr}`]),
      ...(transport && route ? ['--notification-transport', transport, '--notification-route', route] : []),
    ], (shipSeconds + 15 * 60) * 1000);
  } finally { clearLandings(records); }
  for (const outcome of children) {
    const child = shipped.data?.children?.find((c) => c.pr === outcome.pr && c.cook_id === outcome.cook_id);
    Object.assign(outcome, child ? landingOutcome(child)
      : { state: 'blocked', reason: shipped.reason ?? 'Homeboy did not report an outcome for this child' });
  }
}
const merged = landing.filter((outcome) => outcome.state === 'merged').map(({ pr }) => {
  const { github, number } = verdicts.get(pr);
  return `${github}#${number}`;
});
for (const { pr, state, reason } of landing) log(pr, state, reason ?? '');

fs.mkdirSync(args.work, { recursive: true });
const confirm_path = path.join(args.work, 'confirm.json');
const output = { confirmed, refuted, unconfirmed, corpus: corpus.summary, progress: triage.progress, confirmed_count: confirmed.length, refuted_count: refuted.length, merge, merge_count: merge.length, landing, merged, confirm_path };
fs.writeFileSync(confirm_path, JSON.stringify(output, null, 2));
fs.writeFileSync(process.env.HOMEBOY_STEP_OUTPUT || '/dev/stdout', JSON.stringify(output));
