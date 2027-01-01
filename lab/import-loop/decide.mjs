// All routing policy lives here. The effects shell resolves the destination
// first so it can prepare acceptance cells and measure the right PRs.
export const toolsFinding = (finding) => finding.measured === false;
// What an unmeasured finding's check recorded instead of a measurement: the
// distinct errors of its occurrences, as one key. Findings with the same key
// share one Cook. Null for a measured finding, or when an occurrence's evidence
// names no error (a structural gap): that finding shares with no other.
export const recordedError = (finding) => {
  if (!toolsFinding(finding)) return null;
  const errors = (finding.occurrences || []).map(({ evidence }) => (typeof evidence === 'string' ? evidence : evidence?.error));
  return errors.length && errors.every((error) => typeof error === 'string' && error.trim()) ? JSON.stringify([...new Set(errors)].sort()) : null;
};
// The loop's own tools: a finding they cannot measure, or one a Cook
// or guidance rerouted to them (`Decision: reroute static-site-importer/lab/import-loop`),
// cooks in the tools lane.
export const TOOLS_LANE = Object.freeze({ repo: 'static-site-importer', path: 'lab/import-loop' });
// A record a tools reroute filed carries the lane in its reroute scope, so
// the site's later passes keep cooking it there.
const recordScope = (issue) => {
  try { return JSON.parse(String(issue?.body || '').match(/^<!-- import-loop:reroute-scope (\{.*?\}) -->/)?.[1] || '{}'); } catch { return {}; }
};
const toolsRecord = (issue) => issue?.lane === 'tools' || recordScope(issue).path === TOOLS_LANE.path;
// A reroute decision that names an issue is served when that issue was closed
// as completed after the decision was written: what blocked the finding is
// gone, so it stays with its owner. An issue closed as not planned, or already
// closed when the decision was written, serves nothing.
export const completedAfter = (issue, at) => Boolean(at && issue?.closedAt && String(issue.state).toLowerCase() === 'closed'
  && String(issue.stateReason).toLowerCase() === 'completed' && Date.parse(issue.closedAt) > Date.parse(at));
const servedReroute = (history) => history?.rerouted?.served ?? null;
// The merged fix this pass's inputs lack (lib.mjs `unreleasedFix`): the closed
// record's own, or that of the issue a served decision named.
export const pendingFix = (issue, { unreleased, history }) => unreleased?.[issue?.url] ?? servedReroute(history)?.unreleased ?? null;
// `Decision: check-right` on a tools record (lib.mjs `rerouteOf`): a tools-lane
// Cook found the check right on the current tools, so the finding goes back to
// the owner lane for this site. A named target wins; otherwise the original
// owner issue the tools record was rerouted from (its scope's `from`), also
// when the named issue has served its decision. Returns null when neither
// resolves to a loop-owned repository, or while that issue's fix is unreleased.
const ownerIssueRepo = (url) => { try { return new URL(url).pathname.split('/')[2] || null; } catch { return null; } };
export const checkRightTarget = (facts) => {
  const decided = facts.history?.rerouted;
  if (!decided?.checkRight || facts.issue?.state !== 'open' || !toolsRecord(facts.issue)) return null;
  const { note, served } = decided;
  if (served?.unreleased) return null;
  if (decided.repo && !served) return facts.repos.includes(decided.repo) ? { repo: decided.repo, note, ...(decided.issue ? { issue: decided.issue } : {}) } : null;
  const from = recordScope(facts.issue).from;
  const repo = from && ownerIssueRepo(from);
  return repo && facts.repos.includes(repo) ? { repo, note, issue: from } : null;
};
// An ordinary Cook's reroute (lib.mjs `cookHistory`) does not move a finding
// back to a repository it was already rerouted from on this site: a design
// round settles it. The site's own records and tracking notes name where it
// came from; the tools lane is no repository's product lane.
const returns = (facts) => {
  const { rerouted, reroutedFrom = [] } = facts.history ?? {};
  if (!rerouted?.ordinary || rerouted.served || rerouted.path || rerouted.repo === facts.issue?.repository.name) return false;
  const left = [...(facts.records ?? [facts.issue, ...Object.values(facts.byRepo ?? {})]).map((issue) => recordScope(issue).from), ...reroutedFrom];
  return left.some((url) => url && ownerIssueRepo(url) === rerouted.repo);
};
// An ordinary Cook's decision the route did not follow (a return, an unknown
// repository, a measured owner) needs a design round, not a repeat.
const unfollowed = (route, facts) => {
  const { rerouted } = facts.history ?? {};
  if (!rerouted?.ordinary || rerouted.served) return false;
  if (route.returned) return true;
  const moved = route.reroute || route.path || route.issue?.url !== (rerouted.source ?? facts.issue)?.url;
  return !(moved && rerouted.repo === route.repo && rerouted.path === route.path);
};
const toolsLane = (finding, facts) => toolsFinding(finding) || Boolean(facts.path);
// A measured capture-stage finding is computed from the capture alone (the
// receipt and the files it lists), before any product code runs, so only the
// capture client changes it: a client Cook re-exports the capture with the
// candidate (gates/client-candidate.sh). It cooks in its owner, or in the
// tools lane when the check is wrong, never in a product repository whose
// issue happens to carry its signature or that a design names.
// Those Cooks can only end without a change or with an unmoved gate.
export const captureOnly = (finding) => finding.measured !== false && finding.stage === 'capture';
const captureTarget = (finding, target) => !captureOnly(finding) || target.repo === finding.owner_repo || target.path === TOOLS_LANE.path;
const sameBases = (before, now) => Boolean(before && now && Object.keys(now).length)
  && Object.keys(now).length === Object.keys(before).length
  && Object.entries(now).every(([repo, sha]) => sha && before[repo] === sha);

// A refutation is reused while the head and the measured bases are unchanged.
// A tools-lane refutation is the tools gate's verdict, so it is also bound to
// the tools commit it was judged with: pass `tools` (the pass's tools base
// commit) for a tools-lane item and a refutation recorded with other tools, or
// with none, is judged again.
export function unchangedRefutation(pr, previous, bases, tools) {
  return Boolean(pr.headRefOid && previous?.pr === pr.url && previous.head === pr.headRefOid && sameBases(previous.bases, bases)
    && (tools === undefined || Boolean(tools && previous.tools === tools)));
}
// The tools commit a refutation must match for this finding: the pass's tools
// base in the tools lane, none in the product lane.
const refutationTools = (finding, facts) => (toolsLane(finding, facts) ? facts.toolsCommit ?? null : undefined);

function needsInformation({ stopped, guidanceAfterStop, measuredOwner, bases }) {
  if (!['no_change', 'agent_declined'].includes(stopped?.terminal) || guidanceAfterStop) return false;
  if ('measuredOwner' in stopped && (measuredOwner ?? null) !== stopped.measuredOwner) return false;
  return !stopped.bases || !bases || sameBases(stopped.bases, bases);
}

const wait = (reason, extra) => ({ type: 'wait', reason, ...extra });
const design = (reason, { history }) => ({ type: 'design', reason, round: (history.designs ?? 0) + 1 });
const except = (reason, { history }) => ({ type: 'except', reason, failed_cooks: history.failed, designs: history.designs });

// Ordered decision table. The destination rows choose the repository and
// record; the action rows choose the first applicable disposition there.
const productBlocked = (finding, facts) => !toolsLane(finding, facts) && facts.measurementPending;
const predicateGap = (_, facts) => facts.predicateGap;
const exhausted = (finding, f) => !toolsLane(finding, f) && !f.history.reopened && f.history.designs >= f.designRounds
  && (f.history.failed >= f.cookCap || f.needsInformation || f.unfollowed);
const allRerouted = ({ history }) => history.designs > 0 && history.designs === history.reroutedDesigns;
const table = {
  destination: [
    [toolsFinding, () => ({ ...TOOLS_LANE })],
    [(_, f) => f.repos.includes(f.measuredOwner), (_, f) => ({ repo: f.measuredOwner, measured: true, note: `The route's stylesheet provenance assigns this finding to ${f.measuredOwner}.` })],
    // The existing issue owns the default. A site-scoped Cook decision can
    // redirect that issue only when there is no measured owner, and until the
    // issue it names is completed (completedAfter).
    // A tools-lane Cook's `Decision: check-right` returns a tools record to
    // the owner lane for this site (checkRightTarget).
    [(_, f) => checkRightTarget(f), (_, f) => checkRightTarget(f)],
    [(_, f) => f.issue?.state === 'open' && !f.history?.rerouted?.checkRight && !servedReroute(f.history) && !returns(f) && f.repos.includes(f.history?.rerouted?.repo), (_, f) => f.history.rerouted],
    [(_, f) => f.issue, (_, f) => ({ repo: f.issue.repository.name, ...(toolsRecord(f.issue) ? { path: TOOLS_LANE.path } : {}) })],
    [() => true, (finding) => ({ repo: finding.owner_repo })],
  ],
  action: [
    [(_, f) => f.history.held, (_, f) => ({ ...except('held by comment for this site', f), held: true })],
    [(_, f) => !f.repos.includes(f.repo), () => wait('no repository config')],
    // A closed issue whose merged fix the measured base does not contain yet:
    // keep tracking it, without reopening or cooking, until a pass measures it.
    // The same for the fix of an issue a served reroute named.
    [(_, f) => f.record === 'awaiting_release' || servedReroute(f.history)?.unreleased, (_, f) => wait('awaiting release', { awaiting_release: pendingFix(f.issue, f) })],
    [predicateGap, () => wait('predicate gap')],
    [productBlocked, () => wait('measurement repair pending', { deferred: true })],
    [(finding, f) => f.pr && unchangedRefutation(f.pr, f.previous, f.bases, refutationTools(finding, f)), () => wait('refuted at unchanged head and bases')],
    [(finding, f) => !toolsLane(finding, f) && f.history.accepted, (_, f) => except('accepted by design round', f)],
    [(finding, f) => exhausted(finding, f) && !allRerouted(f), (_, f) => except(`${f.history.designs} design rounds failed`, f)],
    [(_, f) => f.pr && !f.refuted, (_, f) => ({ type: 'confirm_existing', pr: f.pr.url })],
    [(finding, f) => exhausted(finding, f) && allRerouted(f), () => wait('design rounds exhausted after reroutes')],
    [(_, f) => f.alreadyScheduled, () => wait('issue already scheduled')],
    // A finding with the same error or shift already has a Cook this pass or
    // an open fix that confirm judges.
    [(_, f) => f.sharedRepair, (finding, f) => wait(`${toolsFinding(finding) ? 'same recorded error' : 'same vertical shift'} as ${f.sharedRepair}`, { shared_with: f.sharedRepair })],
    [(_, f) => f.budgetSpent, () => wait('pass Cook budget spent', { deferred: true })],
    // The tools gate measures a candidate against the frozen corpus and fails
    // without one: a pass launched without LOOP_CORPUS leaves the item uncooked.
    [(finding, f) => toolsLane(finding, f) && f.corpusMissing, () => wait('tools lane needs LOOP_CORPUS', { uncooked: true })],
    [toolsLane, () => ({ type: 'tools_cook', gate: 'tools' })],
    // A tools fix reopened a design decision: the next Cook is a design round.
    [(_, f) => f.history.reopened, (_, f) => design('a tools fix reopened the design decision', f)],
    [(_, f) => f.unfollowed, (_, f) => design(`an earlier Cook rerouted it to ${f.history.rerouted.path ?? f.history.rerouted.repo}, where it came from or cannot move`, f)],
    [(_, f) => f.needsInformation, (_, f) => design(`${f.stopped.terminal} without new information`, f)],
    [(_, f) => f.history.failed >= f.cookCap, (_, f) => design(`${f.history.failed} failed or unimproved merged Cooks since guidance`, f)],
    [() => true, () => ({ type: 'cook' })],
  ],
};
// Plan the fact-gathering work before the final action. For a linked head
// with no candidate adapter, still collect CI and mergeability facts.
export function headPlan(finding, facts, prs, past, checkable) {
  if (facts.history?.held ?? facts.recordHistory?.held) return { skipped: [] };
  const skipped = prs.flatMap((pr) => {
    const prior = past?.get(pr.url);
    return unchangedRefutation(pr, prior, facts.bases, refutationTools(finding, facts)) ? [prior] : [];
  });
  const pr = prs[0];
  if (!pr || predicateGap(finding, facts) || productBlocked(finding, facts) || skipped.some((prior) => prior.pr === pr.url)) return { skipped };
  return { skipped, measure: toolsLane(finding, facts) ? 'tools' : checkable ? 'product' : 'health' };
}

const select = (rows, finding, facts) => rows.find(([matches]) => matches(finding, facts))[1](finding, facts);
const selectDestination = (finding, facts) => {
  for (const [matches, target] of table.destination) {
    if (!matches(finding, facts)) continue;
    const chosen = target(finding, facts);
    if (captureTarget(finding, chosen)) return chosen;
  }
  return { repo: finding.owner_repo };
};

export function destination(finding, facts) {
  const decision = facts.history?.rerouted;
  const source = decision?.source;
  const from = source?.state === 'open' && (!decision.served || decision.checkRight) ? { ...facts, issue: source } : facts;
  const { repo, path, note, measured, issue: named } = selectDestination(finding, from);
  const returned = !path && repo === from.issue?.repository.name && !facts.repos.includes(facts.measuredOwner) && returns(from);
  // A capture-only finding tracked on another repository's issue files its
  // own record in its owner instead of moving that issue, unless a decision
  // named the owner issue to move it to.
  const elsewhere = from.issue?.repository.name !== repo;
  const foreign = elsewhere && (toolsFinding(finding) || (captureOnly(finding) && !named));
  const records = [from.issue, facts.byRepo?.[repo], ...(facts.records ?? [])];
  const namedRecord = named && records.find((issue) => issue?.url === named && issue.state === 'open');
  const local = elsewhere ? facts.byRepo?.[repo] : from.issue;
  const issue = namedRecord || local || (foreign ? null : from.issue);
  // A reroute naming an existing issue moves the record there, even within
  // the same repository, unless the record already is that issue.
  const moves = issue && (repo !== issue.repository.name || (named && named !== issue.url));
  const reroute = moves ? { repo, note, measured, ...(path ? { path } : {}), ...(named ? { issue: named } : {}) } : null;
  return { repo, issue, ...(returned ? { returned } : {}), ...(path ? { path } : {}), reroute, record: reroute ? 'reroute' : !issue ? 'file' : pendingFix(issue, facts) ? 'awaiting_release' : issue.state === 'open' ? 'track' : 'reopen' };
}

export function decide(finding, facts, route = destination(finding, facts)) {
  const { issue, returned, ...record } = route;
  const history = { ...facts.history, ...facts.recordHistory,
    held: facts.history?.held ?? facts.recordHistory?.held,
    designs: facts.history?.designs ?? facts.recordHistory?.designs,
    reroutedDesigns: facts.history?.reroutedDesigns ?? facts.recordHistory?.reroutedDesigns,
    rerouted: facts.history?.rerouted,
  };
  const action = select(table.action, finding, { ...facts, ...route, history, needsInformation: needsInformation(facts), unfollowed: unfollowed(route, facts) });
  if (!['cook', 'design', 'tools_cook'].includes(action.type)) return { ...record, ...action };
  const intermittent = !toolsLane(finding, route) && !facts.refuted && Boolean(facts.unreproduced);
  return { ...record, gate: intermittent ? 'verify-require-pass' : 'repro', intermittent,
    task: facts.refuted ? facts.pr.url : route.reroute ? undefined : issue?.url, ...action };
}

// A pass with nothing to Cook, judge or land: every decision waits or is an
// exception (none deferred for budget or a tools repair), every linked head of
// every tracked finding was skipped as refuted at an unchanged head, bases and
// tools, and no confirm is shipping a landing. The next pass would re-import
// the same site for the same decisions, so the chain stops here and the
// supervisor relaunches it when a tracked head, the tools, a trunk the import
// depends on or an exception changes (supervise.mjs stopChanges).
// `heads`: [{ pr, head, skipped }]. Pure.
export function idlePass({ cooks = 0, decisions = [], heads = [], landings = 0 }) {
  if (cooks || landings) return false;
  if (decisions.some((d) => !['wait', 'except'].includes(d.type) || d.deferred)) return false;
  return heads.every((head) => head.skipped);
}

// Cross-finding housekeeping is separate from the one action per finding.
export function draftClosures(contexts, drafts, now, hours) {
  const tracked = contexts.filter(({ item }) => item.status === 'tracked');
  const working = new Set(tracked.map(({ pr }) => pr?.url));
  const issues = new Set(tracked.flatMap(({ item }) => [item.issue_url, ...(item.held_on ?? [])]));
  const closes = new Map();
  for (const { prs, pr, item } of tracked) {
    if (item.held_on?.length) continue;
    for (const other of prs.slice(1)) {
      if (other.isDraft && !working.has(other.url)) closes.set(other.url, { pr: other.url, reason: `${pr.url} is the open fix this pass works for ${item.issue_url}` });
    }
  }
  for (const pr of drafts) {
    const number = pr.headRefName.match(/^fix\/issue-(\d+)-/)?.[1];
    if (!number || working.has(pr.url) || closes.has(pr.url) || now - Date.parse(pr.updatedAt) < hours * 3600e3) continue;
    const issue = `https://github.com/${pr.github}/issues/${number}`;
    if (!issues.has(issue)) closes.set(pr.url, { pr: pr.url, issue, reason: `no Cook has worked it for ${hours}h and this pass does not track ${issue}` });
  }
  return [...closes.values()];
}

// A near miss stays open with a note. A head whose finding was never counted on
// the import (`not_counted`) may be one, so it is not closed either.
export function exceptionDisposition(tracked) {
  const active = new Set(tracked.filter((item) => !item.excepted).map((item) => item.open_pr));
  return tracked.filter((item) => item.excepted && item.refuted && !active.has(item.refuted.pr))
    .map((item) => ({ item, keep: Boolean(item.near), close: !item.near && !item.not_counted }));
}
