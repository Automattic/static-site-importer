// `solved`: whether the import is an exact, cleanly editable copy of its source
// with nothing known to be wrong. `verdict` answers a smaller question (is any
// finding a blocker) and stays the gate for landing fixes. What is measured
// only for `solved` is kept here and never in `findings`, so it changes neither
// the verdict nor a comparison between imports. Of content_stored_per_device,
// text is a finding, and pictures alone are kept here.
//
// The fixture matrix's `solved_candidate` (lab/solved-site/) is about a fixture
// of our own and has no source site to compare with. It is not this result.

// Measurements only `solved` needs. One that no caller names in `measured` is
// listed in `unmeasured`, so leaving a measurement out can never read as a pass.
export const SOLVED_CHECKS = ['exact_visual', 'open_state_visual', 'editor_visual', 'content_stored_per_device'];
// Work only the site's owner can do, such as connecting a payment provider.
const OWNER_SETUP = new Set(['commerce_scorecard_operator_readiness']);
// Lists in a check's coverage entry that name what the check left out.
const LEFT_OUT = ['not_judged', 'not_shown', 'not_pressed', 'over_limit'];

const entry = ({ check, route = null, width = null, subject = null, evidence = null, reason = null }) => ({ check, route, width, subject, evidence, ...(reason ? { reason } : {}) });
const occurrences = (finding) => finding.occurrences.map((o) => entry({ ...o, check: finding.check, subject: finding.subject, evidence: o.evidence ?? finding.evidence ?? null }));

// `findings` are the evaluation's findings, of any severity. `remaining` and
// `unmeasured` are further entries `{ check, route, width, subject, evidence }`;
// only `check` is required. `measured` names the SOLVED_CHECKS that ran, and
// `coverage` is the evaluation's coverage list.
export function solvedResult(findings, { remaining = [], unmeasured = [], measured = [], coverage = [] } = {}) {
  const of = (keep) => findings.filter(keep).flatMap(occurrences);
  const named = new Set([...measured, ...unmeasured.map(({ check }) => check)]);
  const result = {
    unmeasured: [
      ...of((f) => f.measured === false),
      ...coverage.flatMap(({ check, status, reason = null, ...rest }) => [
        ...(status === 'unmeasured' ? [entry({ check, evidence: reason })] : []),
        ...LEFT_OUT.flatMap((why) => (rest[why] || []).map(({ route, width, ...evidence }) => entry({ check, route, width, subject: why, evidence }))),
      ]),
      ...unmeasured.map(entry),
      ...SOLVED_CHECKS.filter((check) => !named.has(check)).map((check) => entry({ check, evidence: 'not measured yet' })),
    ],
    remaining: [...of((f) => f.measured !== false && !OWNER_SETUP.has(f.check)), ...remaining.map(entry)],
    owner_setup: of((f) => f.measured !== false && OWNER_SETUP.has(f.check)),
  };
  return { pass: !result.remaining.length && !result.unmeasured.length, ...result };
}

// `solved` for a result that took the routes it did not measure from `base`
// (changed-routes.mjs inheritRoutes). `merged` is that result; `measuredRoute`
// says whether this evaluation measured a check on a route itself.
export function inheritSolved(base, result, merged, routes, measuredRoute) {
  const remaining = [], unmeasured = [];
  for (const check of SOLVED_CHECKS) {
    const own = new Set(routes.filter((route) => measuredRoute(route, check)));
    const taken = (e) => e.check === check && (e.route == null ? own.size < routes.length : routes.includes(e.route) && !own.has(e.route));
    const kept = (e) => e.check === check && (e.route == null ? own.size > 0 : own.has(e.route));
    remaining.push(...result.solved.remaining.filter(kept), ...(base.solved?.remaining || []).filter(taken));
    const missing = [...result.solved.unmeasured.filter(kept), ...(base.solved ? base.solved.unmeasured.filter(taken)
      : own.size < routes.length ? [{ check, evidence: 'the inherited evaluation did not measure it' }] : [])];
    unmeasured.push(...new Map(missing.map((e) => [JSON.stringify(entry(e)), e])).values());
  }
  // A check of the whole site is not inherited: one this evaluation did not
  // run is unknown for the changed site, whatever it said before.
  const covered = new Set(merged.coverage.map(({ check }) => check)), reported = new Set(merged.findings.map(({ signature }) => signature));
  const before = [
    ...(base.coverage || []).map(({ check }) => check).filter((check) => !covered.has(check)),
    ...(base.findings || []).filter((f) => !reported.has(f.signature) && !covered.has(f.measurement ?? f.check)).map(({ check }) => check),
  ];
  for (const check of new Set(before)) unmeasured.push({ check, evidence: 'not measured in this evaluation' });
  return solvedResult(merged.findings, { remaining, unmeasured, measured: SOLVED_CHECKS, coverage: merged.coverage });
}

export const solvedSummary = ({ pass, remaining, unmeasured }) => `solved: ${pass ? 'yes' : 'no'}, ${remaining.length} remaining, ${unmeasured.length} unmeasured`;
