import { routeOf } from './changed-routes.mjs';
import { didNoMoreWork } from './corpus-metrics.mjs';
import { TIME_CHECKS } from './performance.mjs';
import { alignParity, comparableFindings, compareImports, derivedPage, excess, holdsRoute, measurementOf, occurrences, overlaps, ownChange, readsRoute, regressedViews, unmeasuredFindings, viewLoss } from './progress.mjs';

export const clientProofRequired = 'clear the finding on the candidate re-export but not on the unchanged client, or add a regression test in the candidate diff that fails on the base client source and passes on the candidate source';

const inScope = (cells, occurrence) => routeOf(occurrence) == null || cells.some((cell) => routeOf(cell) === routeOf(occurrence)
  && (cell.width == null || occurrence.width == null || cell.width === occurrence.width));

// Whether a cell this finding fails in is one its own check could not measure
// (`gaps`: the pass's unmeasured findings). Its acceptance cannot prove a fix
// there until the tools can measure it. A gap in another check, or on another
// route, does not hold it: acceptance compares what both imports measured
// (baseGaps).
export const measurementPending = (finding, gaps) => finding.measured !== false && gaps.some((gap) => measurementOf(gap) === measurementOf(finding)
  && gap.occurrences.some((missing) => finding.occurrences.some((o) => overlaps(missing, o))));

const visualCellsOf = (scope) => scope.visual_cells ?? scope.cells;

function scopedEvaluation(evaluation, cells, visualCells = cells) {
  const findings = evaluation.findings.map((finding) => ({ ...finding, occurrences: finding.occurrences.filter((o) =>
    inScope(['visual_parity', 'capture_route_unexported'].includes(measurementOf(finding)) ? visualCells : cells, o)) }));
  return { ...evaluation, findings: findings.filter((finding) => finding.occurrences.length), visual: evaluation.visual.filter((cell) =>
    visualCells.some((selected) => routeOf(selected) === cell.route && selected.width === cell.width)) };
}

const keyOf = (cell) => `${routeOf(cell)}@${cell.width ?? '*'}`;
const asCell = (o) => ({ route: routeOf(o), width: o.width ?? null });
const uniqueCells = (cells) => [...new Map(cells.map((cell) => [keyOf(cell), cell])).values()];
const findingFor = (state, signature) => state.findings.find((finding) => finding.signature === signature);
const gapsIn = (state, cells, measurement) => unmeasuredFindings(state.findings).filter((finding) =>
  measurementOf(finding) === measurement && finding.occurrences.some((o) => inScope(cells, o)));
const missingRoutes = (state, cells, measurement) => cells.some((cell) => routeOf(cell) != null && !readsRoute(state, routeOf(cell), measurement));
// Whether a check that reports its coverage did not measure this state.
const unobserved = (state, check) => ['editor', 'editor_breakage', 'content_stored_per_device', 'theme_checks', 'authoring_parity', 'listing_new_post'].includes(check) && !state.coverage.some((entry) => entry.check === check && entry.status === 'measured');
const visualFor = (state, cell) => state.visual.find((v) => keyOf(v) === keyOf(cell)) ?? null;
const visualPair = (before, after, cell) => ({ before: visualFor(before, cell), after: visualFor(after, cell) });
const visualGap = (pair) => !pair.before?.verified || !pair.after?.verified;
const driftedIn = (state, cell) => state.findings.some((f) => f.check === 'capture_reference_drift' && f.occurrences.some((o) => routeOf(cell) != null && inScope([cell], o)));
// Cells the base could not measure either, outside the finding's own check and
// cells. They are the tools' to repair, not this candidate's doing: they do not
// fail it, and a paired retry would only re-import the base to miss them again.
// The verdict lists them (`unmeasured_on_base`), and the corpus check still
// replays the head on other sites. A gap only the candidate has still counts.
function baseGaps(before, signature, scope) {
  const own = findingFor(before, signature);
  const mine = (measurement, cell) => own && measurementOf(own) === measurement && (routeOf(cell) == null || inScope(scope.finding_cells, cell));
  return {
    visual: (cell) => !mine('visual_parity', cell) && holdsRoute(before, routeOf(cell)) && (!visualFor(before, cell)?.verified || driftedIn(before, cell)),
    measurement: (measurement, cell) => !mine(measurement, cell) && gapsIn(before, [cell], measurement).length > 0,
  };
}
// Whether a cell is one this finding reports as having no source evidence. The
// base cannot verify it from the same capture, however often it is measured
// again: the candidate verifying it is the fix, not a gap in the comparison.
const reportsGap = (finding, cell) => finding?.check === 'capture_source_unready' && finding.occurrences.some((o) => o.width != null && keyOf(asCell(o)) === keyOf(cell));
function findingDelta(before, after, signature, cells) {
  [before, after] = alignParity(before, after);
  const restrict = (state) => scopedEvaluation({ ...state, findings: state.findings.filter((f) => f.signature === signature || f.measured === false || ['capture_reference_drift', 'capture_source_unready'].includes(f.check)) }, cells);
  return compareImports(restrict(before), restrict(after)).blockers.regressed.find((f) => f.signature === signature);
}

// The regressed blockers that only the host's load explains: time budgets
// (TIME_CHECKS) of an import that did no more work than the one before it. The
// candidate's own finding (`own`) is never one: its time is what it has to improve.
const loadOnly = (before, after, regressed, own) => (didNoMoreWork(before.performance?.import, after.performance?.import)
  ? regressed.filter(({ signature }) => signature !== own && TIME_CHECKS.includes(findingFor(after, signature)?.check)) : []);
// compareImports as acceptance judges it: those are listed under `load`, not as
// regressions or warnings. A pass's own progress still counts them.
function compareCandidate(before, after, signature, cells) {
  const result = compareImports(before, after, signature, cells);
  const load = loadOnly(before, after, result.blockers.regressed, signature);
  const rest = (list) => list.filter((f) => !load.includes(f));
  return { ...result, load, warnings: rest(result.warnings), blockers: { ...result.blockers, regressed: rest(result.blockers.regressed) } };
}

// Checks that open the selected routes: what they report without a route (an
// invalid template block) depends on which routes those were.
const ROUTE_PROBES = ['editor', 'editor_breakage', 'content_stored_per_device', 'theme_checks', 'authoring_parity', 'listing_new_post', 'page_weight'];
// Whether `after` opened a route that shows a route-less occurrence. One that
// names its imported routes in its evidence is missing, not fixed, when none
// of them was selected.
function openedIn(before, after, measurement) {
  const routes = new Set([...after.routes, ...[...before.findings, ...after.findings].flatMap((f) => f.occurrences)
    .filter((o) => o.route != null && readsRoute(after, routeOf(o), measurement)).map((o) => o.route)]);
  return (o) => {
    const shownOn = o.evidence?.routes ?? (o.evidence?.route ? [o.evidence.route] : []);
    return routeOf(o) != null || !shownOn.length || shownOn.some((route) => routes.has(route));
  };
}

// The candidate's own proof, from the first comparison and what a retry
// recovered: its finding improved (progress.mjs `ownChange`): cleared, at least
// a fifth fewer occurrences, or as many with at least a fifth less excess. While
// some are left, the base counts only what the candidate could still show: not a
// view its reference dropped, nor a route-less occurrence on routes it did not open.
// `gaps`: the measurement gaps a retry replaces; `pair`: its two imports. The
// retry only replaces counts in cells that had a gap, never using the absence
// of a finding in an incomplete retry. The trunk count is replaced only where
// trunk was measured again (`trunk: 'retry'`). So before it runs, with every
// gap it would retry, `provable` says whether it could still prove an
// improvement: occurrences left in any other own cell stay, a view the
// reference dropped stays gone, and a reduced page (`repro`) replaces the counts.
// `open`: the gaps the retry could not settle. Occurrences the first run saw
// there are `unsettled`, and `unfixed` leaves them out: whether the rest already
// shows too little improvement (or the reduced page still reproduces).
function ownProof(before, after, signature, scope, repro, gaps = [], pair = null, open = [], finding = findingFor(before, signature)) {
  const ownBefore = findingFor(before, signature);
  const measurement = finding && measurementOf(finding);
  const ownCells = (flags) => flags.flatMap((flag) => {
    if (flag.kind === 'visual_unmeasured') return measurement === 'visual_parity' ? [flag.cell] : [];
    return flag.kind === 'measurement' && flag.measurement === measurement ? flag.cells : [];
  });
  const within = (cells) => (o) => cells.some((cell) => routeOf(o) == null ? routeOf(cell) == null : routeOf(cell) != null && inScope([cell], o));
  const cells = ownCells(gaps);
  const retried = within(cells), retriedOnTrunk = within(ownCells(gaps.filter((flag) => flag.trunk === 'retry')));
  const found = (state) => (state && findingFor(state, signature)?.occurrences) || [];
  const retry = pair?.after && alignParity(pair.before ?? before, pair.after);
  const left = { occurrences: [...found(after).filter((o) => !retried(o)), ...found(retry?.[1]).filter(retried)] };
  const loss = (finding, state, o) => {
    const now = visualFor(after, o);
    return viewLoss(finding, o, visualFor(state, o), now?.verified || !pair ? now : visualFor(pair.after, o));
  };
  const countable = (state, against, selected) => {
    if (!state || !against) return [];
    [state, against] = alignParity(state, against);
    if (!occurrences(left, scope.finding_cells)) return found(state).filter(selected);
    const finding = findingFor({ findings: comparableFindings(state, against) }, signature);
    const opened = ROUTE_PROBES.includes(measurement) ? openedIn(before, against, measurement) : () => true;
    return (finding?.occurrences || []).filter((o) => selected(o) && opened(o) && !loss(finding, state, o));
  };
  const base = { occurrences: [
    ...countable(before, after, (o) => !retried(o)),
    ...countable(before, pair?.after ?? after, (o) => retried(o) && !retriedOnTrunk(o)),
    ...countable(pair?.before, pair?.after, retriedOnTrunk),
  ] };
  const { own, improved } = ownChange(base, left, scope.finding_cells);
  const inOpen = within(ownCells(open)), isUnsettled = (o) => !retried(o) && inOpen(o);
  const settled = ownChange(base, { occurrences: left.occurrences.filter((o) => !isUnsettled(o)) }, scope.finding_cells);
  const unsettled = occurrences({ occurrences: left.occurrences.filter(isUnsettled) }, scope.finding_cells);
  const unfixed = repro ? repro.after === 0 : settled.own.after > 0 && !settled.improved;
  // The finding is not fixed where the view it came from is gone: unmeasured,
  // unless another of its cells still shows it (viewLoss). A retry only
  // replaces cells the first comparison did not verify, so it cannot undo this.
  const losses = (ownBefore?.occurrences || []).filter((o) => routeOf(o) != null && inScope(scope.finding_cells, o)).map((o) => loss(ownBefore, before, o));
  const viewGone = losses.includes('unknown') || (losses.length > 0 && losses.every((loss) => loss === 'lost'));
  const proved = !viewGone && (repro ? repro.before === 0 && repro.after === 1 : improved);
  return { own, remaining: occurrences(left), proved, unsettled, unfixed, provable: proved || (!viewGone && !repro && own.after === 0 && cells.length > 0), viewGone, retried, measurement };
}

export function acceptanceConfirmation(before, after, signature, scope, repro = null, { clientTest = false } = {}) {
  [before, after] = alignParity(before, after);
  const base = scopedEvaluation(before, scope.cells, visualCellsOf(scope));
  const result = compareCandidate(base, after, signature, scope.finding_cells);
  const shared = baseGaps(before, clientTest ? null : signature, scope);
  const blockers = result.blockers.regressed.flatMap((flag) => {
    const finding = findingFor(after, flag.signature);
    if (finding.measured === false) return [];
    // Only retry the cells that contributed an increase, not every route
    // carrying a common finding such as editor_block_controls.
    const cells = uniqueCells(finding.occurrences.map(asCell)).filter((cell) => findingDelta(base, after, flag.signature, [cell]));
    return [{ ...flag, measurement: measurementOf(finding), cells }];
  });
  const visual = visualCellsOf(scope).filter((cell) => routeOf(cell) != null && cell.width != null).flatMap((selected) => {
    const cell = asCell(selected);
    const first = visualPair(base, after, cell);
    const key = keyOf(cell);
    if (shared.visual(cell)) return [];
    const ownGap = !first.before?.verified && reportsGap(findingFor(before, signature), cell);
    if (ownGap && first.after?.verified && !result.visual_unmeasured.includes(key)) return [];
    if ((!first.before?.verified && holdsRoute(before, cell.route)) || !first.after?.verified || result.visual_unmeasured.includes(key)) return [{ cell, first, kind: 'visual_unmeasured', ...(ownGap ? { own_gap: true } : {}) }];
    if (result.visual_regressions.includes(key)) return [{ cell, first, kind: 'visual_regression' }];
    return [];
  });
  const gaps = unmeasuredFindings([...base.findings, ...after.findings]).reduce((byMeasurement, f) => {
    const measurement = measurementOf(f);
    const cells = f.occurrences.map(asCell).filter((cell) => !shared.measurement(measurement, cell));
    if (!cells.length) return byMeasurement;
    byMeasurement.set(measurement, [...(byMeasurement.get(measurement) || []), ...cells]);
    return byMeasurement;
  }, new Map());
  // A route-less failure (e.g. login) has no finer attribution. Retry
  // route checks within the original scope, not across the whole import.
  const retryRoutes = (flag) => {
    if (!ROUTE_PROBES.includes(flag.measurement) || !flag.cells.some((cell) => routeOf(cell) == null)) return flag;
    const editor = ['editor', 'theme_checks'].includes(flag.measurement);
    // Of these checks, only authoring parity needs no reference, so only it opens derived pages.
    const reads = (route) => flag.measurement === 'authoring_parity' || !(derivedPage(before, route) || derivedPage(after, route));
    const routes = scope.cells.filter((c) => routeOf(c) != null && reads(routeOf(c)) && (!editor || c.width == null || c.width === 1440));
    return { ...flag, cells: uniqueCells([...flag.cells, ...routes.map((c) => ({ route: routeOf(c), width: null }))]) };
  };
  const unmeasured = [...gaps].map(([measurement, cells]) => retryRoutes({ kind: 'measurement', measurement, cells: uniqueCells(cells) }));
  const scopedBlockers = blockers.map(retryRoutes);
  const { provable, unfixed } = ownProof(before, after, signature, scope, clientTest ? null : repro, [...visual, ...unmeasured]);
  return { provable: clientTest || provable, unfixed: !clientTest && unfixed, blockers: scopedBlockers, visual, unmeasured, cells: uniqueCells([...scopedBlockers.flatMap((f) => f.cells), ...visual.map((f) => f.cell), ...unmeasured.flatMap((f) => f.cells)]) };
}

// What one state holds for a flag. A failed check is not a zero count: do not
// clear a flag using evidence from a route or measurement it did not observe.
function flagEvidence(state, flag) {
  const finding = findingFor(state, flag.signature);
  const scoped = finding && { ...finding, occurrences: finding.occurrences.filter((o) => inScope(flag.cells, o)) };
  return { gaps: gapsIn(state, flag.cells, flag.measurement), missing_route: missingRoutes(state, flag.cells, flag.measurement),
    ...(flag.signature ? { count: occurrences(scoped), excess: excess(scoped) } : {}),
    not_observed: unobserved(state, flag.measurement) };
}
const incomplete = (evidence) => evidence.gaps.length || evidence.missing_route || evidence.not_observed;
const parityUnverified = (state, flag) => flag.measurement === 'visual_parity' && flag.cells.some((cell) => !visualFor(state, cell)?.verified);
// Whether the candidate retry could not measure a flag's cells: it fails
// acceptance whatever trunk shows.
const candidateFailed = (candidate, flag) => (flag.cell ? !visualFor(candidate, flag.cell)?.verified || driftedIn(candidate, flag.cell)
  : incomplete(flagEvidence(candidate, flag)) || (flag.kind !== 'measurement' && parityUnverified(candidate, flag)));
// Whether a flag's count includes route-less occurrences, which compare only
// between measurements that opened the same routes: the two retries, not the
// first trunk measurement.
const countsBySelection = (states, flag) => Boolean(flag.signature) && ROUTE_PROBES.includes(flag.measurement)
  && states.some((state) => findingFor(state, flag.signature)?.occurrences.some((o) => routeOf(o) == null));

// Judges each flag of the candidate retry against one trunk measurement:
// 'noise' (complete on both, no regression), 'regressed' or 'unmeasured'.
// The first trunk measurement (`trunk: 'first'`) has to clear a flag on its
// own, so there drift counts as a gap, a recovered gap must show no regression
// in its measurement, and a count that depends on the selected routes stays open.
// The trunk retry can be another import, with its own instruction count: what only
// load explains there is `load`, except the candidate's own finding (`own`).
function judgeAgainst(trunk, state, candidate, own = null) {
  [state, candidate] = alignParity(state, candidate);
  const compared = compareImports(state, candidate);
  const first = trunk === 'first';
  return (flag) => {
    if (flag.cell) {
      const paired = visualPair(state, candidate, flag.cell), key = keyOf(flag.cell);
      const measuredGap = flag.own_gap && !paired.before?.verified && paired.after?.verified && !driftedIn(state, flag.cell) && !driftedIn(candidate, flag.cell);
      const outcome = measuredGap ? 'noise' : visualGap(paired) || compared.visual_unmeasured.includes(key) ? 'unmeasured' : compared.visual_regressions.includes(key) ? 'regressed' : 'noise';
      return { trunk, outcome, paired, observed: [], load: [] };
    }
    const paired = { before: flagEvidence(state, flag), after: flagEvidence(candidate, flag) };
    const signatures = flag.signature ? [flag.signature]
      : first ? candidate.findings.filter((f) => f.measured !== false && measurementOf(f) === flag.measurement).map((f) => f.signature) : [];
    const grown = signatures.flatMap((signature) => findingDelta(state, candidate, signature, flag.cells) ?? []);
    const load = first ? [] : loadOnly(state, candidate, grown, own);
    const observed = grown.filter((f) => !load.includes(f));
    if (first && !observed.length && countsBySelection([state, candidate], flag)) {
      const { cells, measurement, ...seen } = flag;
      observed.push(seen);
    }
    const unmeasured = incomplete(paired.before) || incomplete(paired.after)
      || ((flag.signature || first) && (parityUnverified(state, flag) || parityUnverified(candidate, flag)))
      || (first && flag.measurement === 'visual_parity' && flag.cells.some((cell) => driftedIn(state, cell) || driftedIn(candidate, cell)));
    return { trunk, outcome: unmeasured ? 'unmeasured' : observed.length ? 'regressed' : 'noise', paired, observed, load };
  };
}

const flagsOf = ({ blockers, visual, unmeasured }) => [...blockers, ...visual, ...unmeasured];

// What the candidate retry leaves for trunk. A flag is cleared (the first trunk
// measurement already shows no regression), failed (the candidate retry could
// not measure it) or open. `cells` are the open flags' cells, to measure on
// trunk (every retried cell for a count that depends on the selected routes);
// none when a failed flag already decides the verdict (`skipped`). A pass
// from another host cannot clear a client flag on its own.
export function trunkConfirmation(before, scope, flags, candidate, { sameHost = true } = {}) {
  const base = scopedEvaluation(before, scope.cells, visualCellsOf(scope));
  const judge = judgeAgainst('first', base, candidate);
  const all = flagsOf(flags);
  const failed = all.filter((flag) => candidateFailed(candidate, flag));
  const rest = all.filter((flag) => !failed.includes(flag));
  const open = rest.filter((flag) => !sameHost || judge(flag).outcome !== 'noise');
  return { cleared: rest.length - open.length, failed: failed.length, open: open.length,
    cells: failed.length ? [] : uniqueCells(open.flatMap((flag) => (countsBySelection([base, candidate], flag) ? flags.cells : flag.cells ?? [flag.cell]))),
    skipped: failed.length ? 'candidate_unmeasured' : open.length ? null : 'all_cleared' };
}

// Decides every flag from the candidate retry (`pair.after`) and the trunk
// measurement it needs: the first where that clears it, else the retry
// (`pair.before`). Without a trunk retry a remaining regression is unconfirmed.
function confirm(result, firstBase, firstAfter, pair, own) {
  const load = [...result.load], noise = [], unmeasured = [], regressed = [], warnings = [], visualRegressions = [], visualUnmeasured = [], unconfirmed = { blockers: [], visual: [] };
  const judgeFirst = judgeAgainst('first', firstBase, pair.after);
  const judgeRetry = pair.before && judgeAgainst('retry', pair.before, pair.after, own);
  for (const flag of flagsOf(pair)) {
    const initial = judgeFirst(flag);
    const { trunk, outcome, paired, observed, load: loaded } = (!pair.otherHost && initial.outcome === 'noise') || !judgeRetry ? initial : judgeRetry(flag);
    load.push(...loaded);
    const { signature, cells, measurement, ...seen } = flag;
    const entry = flag.cell ? { ...flag, trunk, paired }
      : signature ? { kind: 'blocker', signature, measurement, cells, first: seen, trunk, paired }
        : { ...flag, first: { before: flagEvidence(firstBase, flag), after: flagEvidence(firstAfter, flag) }, trunk, paired };
    if (outcome === 'noise') noise.push(entry);
    else if (outcome === 'unmeasured') {
      unmeasured.push(entry);
      if (flag.cell) visualUnmeasured.push(keyOf(flag.cell));
    } else if (flag.cell) (trunk === 'first' ? unconfirmed.visual : visualRegressions).push(keyOf(flag.cell));
    else if (trunk === 'first') unconfirmed.blockers.push(...observed.filter((f) => !unconfirmed.blockers.some((known) => known.signature === f.signature)));
    else {
      regressed.push(...observed);
      warnings.push(...observed.filter((f) => result.warnings.some((w) => w.signature === signature) && f.before > 0 && f.delta === 0 && f.excess));
    }
  }
  return { noise, unconfirmed, confirmation_unmeasured: unmeasured, confirmed: { ...result, load, blockers: { ...result.blockers, regressed }, warnings, visual_regressions: visualRegressions, visual_unmeasured: visualUnmeasured } };
}

// `pair`: the confirmation's flags with the candidate retry (`after`) and the
// trunk retry (`before`, null when trunkConfirmation needed none). `clientBase`
// measures the release's own finding; `clientRelease` and `clientChecked` hold
// the full comparison for a source test, including any retried candidate cells.
export function acceptanceVerdict(before, measured, inherited, signature, scope, repro = null, siteBase = before, pair = null,
  { client = false, clientBase = null, clientRelease = null, clientChecked = measured } = {}) {
  [before, measured] = alignParity(before, measured);
  const base = scopedEvaluation(before, scope.cells, visualCellsOf(scope));
  const first = compareCandidate(base, measured, signature, scope.finding_cells);
  const confirmation = pair && confirm(first, base, measured, pair, signature);
  const clientTest = client && repro?.before === 0 && repro?.after === 1;
  const shared = baseGaps(before, clientTest ? null : signature, scope);
  const onBase = (gap, o) => shared.measurement(measurementOf(gap), asCell(o));
  const allGaps = unmeasuredFindings(measured.findings);
  const sharedGaps = allGaps.flatMap((gap) => gap.occurrences.filter((o) => onBase(gap, o)).map((o) => `${measurementOf(gap)}:${keyOf(asCell(o))}`));
  const gaps = allGaps.map((gap) => ({ ...gap, occurrences: gap.occurrences.filter((o) => !onBase(gap, o)) })).filter((gap) => gap.occurrences.length);
  const unmeasured = visualCellsOf(scope).filter((cell) => routeOf(cell) != null && cell.width != null && !visualFor(measured, cell)?.verified && !shared.visual(asCell(cell)));
  const openGaps = pair ? [...pair.visual, ...pair.unmeasured] : [];
  const finding = findingFor(before, signature);
  const pageRepro = client ? null : repro;
  const firstProof = ownProof(before, measured, signature, scope, pageRepro, confirmation?.noise, pair, openGaps);
  // A re-export proof must clear the finding against the release too. Keep the original
  // measurement identity even if that re-export no longer has the finding.
  const { own, remaining, proved: proof, unsettled, unfixed, viewGone, retried, measurement: ownMeasurement } = clientBase
    ? ownProof(...alignParity(clientBase, measured), signature, scope, pageRepro, confirmation?.noise, pair, openGaps, finding) : firstProof;
  const ownViewGone = viewGone || firstProof.viewGone;
  const trunkOwn = clientBase && flagEvidence(clientBase, { measurement: ownMeasurement, cells: scope.finding_cells });
  const missingTrunkView = clientBase && ownMeasurement === 'visual_parity' && (finding?.occurrences ?? []).some((cell) =>
    inScope(scope.finding_cells, cell) && viewLoss(finding, cell, visualFor(before, cell), visualFor(clientBase, cell)));
  const trunkUnmeasured = trunkOwn && (incomplete(trunkOwn) || missingTrunkView || (ownMeasurement === 'visual_parity' && scope.finding_cells.some((cell) =>
    cell.width != null && (!visualFor(clientBase, cell)?.verified || (finding?.check !== 'capture_reference_drift' && driftedIn(clientBase, cell))) && !reportsGap(finding, cell))));
  const sharedClear = !trunkUnmeasured && clientBase && firstProof.proved && !proof && own.before === 0 && own.after === 0;
  const recoveredVisual = confirmation?.noise.filter((flag) => flag.kind === 'visual_unmeasured').map((flag) => flag.cell) ?? [];
  // A retry can open a derived page the first run held but did not open.
  const ownRead = (cell) => readsRoute(measured, routeOf(cell), ownMeasurement) || (holdsRoute(measured, routeOf(cell)) && retried(cell));
  const ownUnmeasured = Boolean(trunkUnmeasured) || ownViewGone || scope.finding_cells.some((cell) => (routeOf(cell) != null && !ownRead(cell))
    || unmeasured.some((missing) => inScope([cell], missing) && !recoveredVisual.some((recovered) => keyOf(recovered) === keyOf(missing)))
    || gaps.some((gap) => measurementOf(gap) === ownMeasurement && gap.occurrences.some((o) => inScope([cell], o) && !retried(o))))
    || (unobserved(measured, ownMeasurement)
      && !confirmation?.noise.some((flag) => flag.kind === 'measurement' && flag.measurement === ownMeasurement && flag.cells.some((cell) => routeOf(cell) == null)));
  const exportProof = client && proof && firstProof.proved && remaining === 0 && !ownUnmeasured;
  const testProof = !exportProof && clientTest;
  const reexportReason = trunkUnmeasured ? 'the unchanged client’s re-export did not measure the finding’s cells'
    : sharedClear ? 'the unchanged client also clears the finding when it re-exports the same capture' : null;
  const ownReason = client && !exportProof && !testProof ? [reexportReason, clientProofRequired].filter(Boolean).join('; ') : undefined;
  const result = confirmation?.confirmed ?? first;
  const regressed = result.blockers.regressed.some((finding) => !result.warnings.includes(finding));
  const [siteBefore, siteAfter] = alignParity(siteBase, inherited);
  const siteCount = occurrences(findingFor(siteBefore, signature));
  const siteOwn = { before: siteCount, after: testProof ? siteCount : occurrences(findingFor(siteAfter, signature)) };
  const sharedVisual = new Set(visualCellsOf(scope).map(asCell).filter((cell) => routeOf(cell) != null && cell.width != null && shared.visual(cell)).map(keyOf));
  const visualUnmeasured = pair ? result.visual_unmeasured : [...new Set([...result.visual_unmeasured.filter((key) => !sharedVisual.has(key)), ...unmeasured.map(keyOf)])];
  const confirmationUnmeasured = confirmation?.confirmation_unmeasured ?? [];
  // Without a proof still possible, or with a flag the candidate retry could
  // not measure, trunk is not measured again: the differences seen are listed
  // apart from confirmed regressions.
  const unretried = pair || testProof ? null : acceptanceConfirmation(before, measured, signature, scope, pageRepro);
  const skipped = Boolean(unretried) && !unretried.provable;
  const unconfirmed = confirmation?.unconfirmed ?? { blockers: skipped ? result.blockers.regressed : [], visual: skipped ? result.visual_regressions : [] };
  const reported = skipped ? { ...result, blockers: { ...result.blockers, regressed: [] }, warnings: [], visual_regressions: [] } : result;
  const lostRoutes = client && [before, clientRelease ?? clientBase].filter(Boolean).some((state) =>
    [...state.routes, ...(state.derived_routes || []).map(({ route }) => route)].some((route) => !holdsRoute(inherited, route)));
  // The full release re-export can expose regressions the frozen pass did not
  // flag (for example, when discovery changes which pages the release holds).
  const release = testProof && clientRelease && compareCandidate(clientRelease, clientChecked, signature, scope.finding_cells);
  // A gap the pass itself had is not the candidate's, as in the scoped checks.
  const uncheckedOnBase = new Set((before.coverage ?? []).filter(({ status }) => status === 'unmeasured').map(({ check }) => check));
  const hasGap = (state) => unmeasuredFindings(state.findings).some((gap) => gap.occurrences.some((o) => !onBase(gap, o)))
    || (state.coverage ?? []).some(({ check, status }) => status === 'unmeasured' && !uncheckedOnBase.has(check))
    || visualCellsOf(scope).some((cell) => state.routes.includes(routeOf(cell)) && !visualFor(state, cell)?.verified && !shared.visual(asCell(cell)));
  const clientGap = testProof && (hasGap(clientChecked) || (release && (release.visual_unmeasured.some((key) => !sharedVisual.has(key)) || hasGap(clientRelease))));
  const ownGap = testProof ? ownViewGone || Boolean(clientGap) : ownUnmeasured;
  const releaseRegression = release && (release.visual_regressions.length || release.visual_dropped.length
    || release.blockers.regressed.some((f) => !release.warnings.includes(f)));
  const ownProved = client ? exportProof || testProof : proof && firstProof.proved;
  return { ...reported, unconfirmed, own_proved: ownProved, own_reason: ownReason, own_shared_clear: Boolean(sharedClear),
    own_proof: ownProved ? (testProof ? 'client_regression_test' : client ? 'client_reexport' : repro ? 'reduced_page' : 'site_measurement') : undefined,
    ...(client ? { client_regression: releaseRegression ? 'release_reexport' : undefined, client_lost_pages: Boolean(lostRoutes) } : {}),
    pass: ownProved && !lostRoutes && !releaseRegression && !(testProof && result.visual_dropped.length) && !ownGap && !(pair ? confirmationUnmeasured.length : gaps.length) && !regressed
      && !result.visual_regressions.length && !visualUnmeasured.length && !unconfirmed.blockers.length && !unconfirmed.visual.length,
    own, own_site: { ...siteOwn, delta: siteOwn.after - siteOwn.before }, own_repro: repro,
    own_unmeasured: ownGap || lostRoutes, own_unsettled: unsettled,
    own_unfixed: client ? !ownProved && (Boolean(sharedClear) || (!ownUnmeasured && remaining > 0)) : unretried ? unretried.unfixed : unfixed,
    own_view_gone: ownViewGone, visual_unmeasured: visualUnmeasured, unmeasured_on_base: [...new Set([...[...sharedVisual].map((key) => `visual_parity:${key}`), ...sharedGaps])], noise: confirmation?.noise ?? [], confirmation_unmeasured: confirmationUnmeasured,
    acceptance_scope: { ...scope, measured_cells: measured.visual.filter((cell) => cell.verified).length } };
}

// The `check-scope` entry that decides a finding alone: its own check on its
// own cells. A route-less count depends on which routes were opened, and
// authoring parity compares a new post with the other pages of the scope, so
// both take every selected route.
export function ownFindingScope(finding, scope) {
  const check = measurementOf(finding);
  const routed = scope.cells.filter((cell) => routeOf(cell) != null);
  const every = check === 'authoring_parity' || scope.finding_cells.some((cell) => routeOf(cell) == null);
  return { cells: every ? routed : routed.filter((cell) => inScope(scope.finding_cells, cell)), check, signature: finding.signature };
}

// The verdict of a candidate whose own finding can no longer be proved improved,
// or null while it can. `measured` holds only the finding's own check, or is
// null when the reduced page failed before any. The rest was not measured: its
// lists are empty and `skipped` names what they leave out. `selection` is the
// whole scope, `scope` the part of it that was measured.
export function stoppedVerdict(before, measured, inherited, signature, scope, repro = null, siteBase = before, selection = null, { client = false } = {}) {
  let state = measured ?? { routes: [], visual: [], findings: [], coverage: [] };
  [before, state] = alignParity(before, state);
  const clientVerdict = client && acceptanceVerdict(before, state, inherited, signature, scope, repro, siteBase, null, { client });
  const { provable, unfixed } = client ? { provable: clientVerdict.own_proved, unfixed: clientVerdict.own_unfixed }
    : acceptanceConfirmation(before, state, signature, scope, repro);
  if (provable) return null;
  const { own, viewGone, measurement } = ownProof(before, state, signature, scope, client ? null : repro);
  const siteCount = (evaluation) => occurrences(findingFor(evaluation, signature));
  const siteOwn = { before: siteCount(siteBase), after: measured ? siteCount(inherited) : null };
  const compared = compareImports(scopedEvaluation({ ...before, findings: [] }, scope.cells), { ...state, findings: [] });
  const checks = [...new Set([...(siteBase.coverage || []).filter(({ status }) => status === 'measured').map(({ check }) => check), ...siteBase.findings.map(measurementOf)])];
  const ran = measured && (measurement ?? measurementOf(findingFor(siteBase, signature)));
  return { pass: false, skipped: { reason: 'own_finding_not_proved', checks: checks.filter((check) => check !== ran).sort(),
    cells: selection && selection.cells.filter((cell) => routeOf(cell) != null).length - scope.cells.length },
    own: measured ? own : { ...own, after: null }, own_proved: false, own_unfixed: unfixed,
    own_reason: clientVerdict?.own_reason, own_repro: repro, own_view_gone: viewGone,
    own_unmeasured: !measured || viewGone || gapsIn(state, scope.finding_cells, measurement).length > 0
      || scope.finding_cells.some((cell) => derivedPage(before, routeOf(cell)) && !readsRoute(state, routeOf(cell), measurement)),
    own_site: { ...siteOwn, delta: measured ? siteOwn.after - siteOwn.before : null },
    blockers: { removed: [], regressed: [], unchanged: [], newly_measured: [] }, load: [], warnings: [], visual_regressions: [], visual_unmeasured: [], visual_measured: [], visual_dropped: compared.visual_dropped,
    unconfirmed: { blockers: [], visual: [] }, unmeasured_on_base: [], noise: [], confirmation_unmeasured: [],
    acceptance_scope: { ...scope, measured_cells: state.visual.filter((cell) => cell.verified).length } };
}

// Whether a refusal rests on something measured, so running the gate again would
// only repeat it: the finding did not improve enough (`own_unfixed`, by the rule
// that accepts it), or trunk's retry in `pair` confirmed a regression. Gaps beside
// such a reason do not matter; a refusal for gaps alone is not final.
export function refusalIsFinal(result, pair = null) {
  if (result.pass) return false;
  const regressed = result.visual_regressions.length > 0 || result.blockers.regressed.some((finding) => !result.warnings.includes(finding));
  return result.own_unfixed || (Boolean(pair?.before) && regressed);
}

// The reason a gap recorded, whatever shape its evidence has.
function gapReason(evidence) {
  if (evidence == null || typeof evidence !== 'object') return String(evidence ?? '');
  if (Array.isArray(evidence)) return [...new Set(evidence.map(gapReason).filter(Boolean))].join('; ');
  const { error, imported_error: imported, reasons, reason, pending, unjudged } = evidence;
  const recorded = [error, imported, reasons, reason, pending, unjudged].map(gapReason).find(Boolean);
  if (recorded) return evidence.cause && !recorded.startsWith(evidence.cause) ? `${evidence.cause}: ${recorded}` : recorded;
  return Object.entries(evidence).filter(([key, value]) => !['route', 'width', 'verified'].includes(key) && ['string', 'number', 'boolean'].includes(typeof value)).map(([key, value]) => `${key}=${value}`).join(' ');
}
const withSubject = (subject, evidence) => [subject, gapReason(evidence)].filter(Boolean).join(': ');

// What one measurement could not measure in scope: { measurement, cell, reason }.
// `checks`: the checks whose missing coverage counted against the candidate;
// `ownCheck`: the finding's own, which has to open its derived pages.
function gapEntries({ state, cells, visual_cells, checks = [], ownCheck }) {
  const visualCells = visualCellsOf({ cells, visual_cells });
  const entries = [];
  const add = (measurement, cell, reason) => entries.push({ measurement, cell: `${routeOf(cell) ?? '*'}@${cell.width ?? '*'}`, reason });
  for (const finding of state.findings) {
    const drift = finding.check === 'capture_reference_drift';
    if (finding.measured !== false && !drift) continue;
    const measurement = measurementOf(finding);
    for (const o of finding.occurrences) if (inScope(measurement === 'visual_parity' ? visualCells : cells, o)) add(measurement, o, withSubject(drift ? `${finding.check} ${finding.subject}` : finding.subject, o.evidence));
  }
  const routed = uniqueCells(cells.filter((cell) => routeOf(cell) != null).map(asCell));
  const absent = new Set(routed.map(routeOf).filter((route) => !holdsRoute(state, route)));
  for (const route of absent) add('route', { route }, 'The import does not hold this route');
  if (ownCheck) for (const { route } of routed) if (!absent.has(route) && !readsRoute(state, route, ownCheck)) add(ownCheck, { route }, 'The check did not open this derived page');
  // A cell a capture finding explains (an unready source) has no unmeasured finding.
  // An explicit visual scope also tells us to expect results if none were recorded.
  for (const cell of uniqueCells(visualCells.map(asCell))) {
    if (cell.route == null || cell.width == null || !holdsRoute(state, cell.route) || (!visual_cells && !state.visual.length)) continue;
    const seen = visualFor(state, cell);
    if (seen?.verified || entries.some((entry) => entry.measurement === 'visual_parity' && entry.cell === keyOf(cell))) continue;
    add('visual_parity', cell, !seen ? 'No visual cell recorded' : gapReason(seen.pending)
      || (seen.reference_missing ? 'reference_missing' : seen.reference_unscoped ? 'reference_unscoped' : 'no_score'));
  }
  for (const check of new Set(checks)) {
    if (!unobserved(state, check) || entries.some((entry) => entry.measurement === check)) continue;
    const recorded = state.coverage.find((entry) => entry.check === check);
    add(check, {}, recorded ? withSubject(recorded.status, recorded.reason) : 'The check recorded no coverage');
  }
  return entries;
}

const GAP_LINES = 12, GAP_CELLS = 6, GAP_REASON = 240;
// The cells name the page, so a page's URL is cut to its origin: one error on
// many pages is one reason. An asset's URL says what failed, and stays.
const withoutPages = (text) => text.replace(/(https?:\/\/[^\s"'<>/]+\/)([^\s"'<>]*)/g, (url, origin, page) =>
  (/\.(?!html?$|php$)[a-z]\w*$/i.test(page.split(/[?#]/)[0]) ? url : `${origin}…`));
const plain = (text) => String(text ?? '').replace(/\u001b\[[0-9;]*m/g, '');
const clip = (text, limit) => {
  const line = plain(text).replace(/\s+/g, ' ').trim();
  return line.length > limit ? `${line.slice(0, limit)}…` : line;
};
const oneLine = (text) => clip(withoutPages(plain(text)), GAP_REASON);
// The gate log's account of what acceptance could not measure. `sides`: each
// measurement as { side, state, cells, visual_cells? }, the deciding ones first. Equal reasons
// share a line; `left_out` counts the gaps no line names.
export function unmeasuredLines(sides, result, ownCheck = null) {
  const unseen = (when, trunk) => result.confirmation_unmeasured.filter((flag) => flag.paired[when]?.not_observed && (!trunk || flag.trunk === trunk)).map((flag) => flag.measurement);
  const checks = { candidate: [ownCheck], candidate_retry: unseen('after'), trunk: unseen('before', 'first'), trunk_retry: unseen('before', 'retry') };
  const groups = new Map();
  for (const { side, ...scope } of sides) for (const { measurement, cell, reason } of gapEntries({ ...scope, checks: checks[side], ownCheck })) {
    const key = JSON.stringify([side, measurement, oneLine(reason)]);
    groups.set(key, (groups.get(key) ?? new Set()).add(cell));
  }
  let leftOut = 0;
  const lines = [...groups].flatMap(([key, found], index) => {
    const [side, measurement, reason] = JSON.parse(key), cells = [...found];
    const named = index < GAP_LINES ? cells.slice(0, GAP_CELLS) : [];
    leftOut += cells.length - named.length;
    return named.length ? [`import-loop-gate unmeasured side=${side} measurement=${measurement} cells=${named.join(',')} reason=${JSON.stringify(reason)}`] : [];
  });
  return leftOut ? [...lines, `import-loop-gate unmeasured left_out=${leftOut}`] : lines;
}

const WORSE_LINES = 12, WORSE_ITEMS = 6, WORSE_ITEM = 100, WORSE_FAILURES = 3, WORSE_TEXT = 200, WORSE_LINE = 1200;
// The first items as one field, and how many it leaves out.
const listed = (name, items) => (items.length ? ` ${name}=${items.slice(0, WORSE_ITEMS).map((item) => clip(item, WORSE_ITEM)).join(',')}${items.length > WORSE_ITEMS ? ` ${name}_left_out=${items.length - WORSE_ITEMS}` : ''}` : '');
// The cells in which a regressed blocker rose. A route-less occurrence is in
// scope of every cell (inScope), so it counts only for the route-less one.
function risenCells({ before, after }, signature, cells) {
  const routed = (state) => ({ ...state, findings: state.findings.map((f) => (f.signature === signature ? { ...f, occurrences: f.occurrences.filter((o) => routeOf(o) != null) } : f)) });
  return cells.filter((cell) => (routeOf(cell) == null ? findingDelta(before, after, signature, [cell]) : findingDelta(routed(before), routed(after), signature, [cell])));
}
// The gate log's account of what got worse: one line per regressed blocker and
// per regressed view that the verdict (`result`) lists, read from the two states
// that decided it: the retries of the confirmation (`pair`, its flags) where
// they ran, else the first measurements. `sides` is as in unmeasuredLines. A time
// budget let through as load is named too, with both instruction counts.
export function regressionLines(sides, result, pair = null) {
  const sideOf = (...names) => names.map((name) => sides.find(({ side }) => side === name)).find(Boolean);
  const compared = (trunk, candidate) => {
    if (!trunk || !candidate) return null;
    const [before, after] = alignParity(trunk.side === 'trunk' ? scopedEvaluation(trunk.state, trunk.cells) : trunk.state, candidate.state);
    return { before, after, names: `${trunk.side},${candidate.side}` };
  };
  const first = compared(sideOf('trunk'), sideOf('candidate'));
  const last = compared(sideOf('trunk_retry', 'trunk'), sideOf('candidate_retry', 'candidate'));
  if (!first) return [];
  // The comparison an entry's counts come from. A count that depends on the
  // opened routes keeps its first one when the retry cannot settle it.
  const decidedBy = ({ signature, before, after }) => {
    const finding = findingFor(last.after, signature);
    const flag = pair && finding && flagsOf(pair).filter((f) => (f.signature ? f.signature === signature : f.kind === 'measurement' && f.measurement === measurementOf(finding)))
      .find(({ cells }) => { const delta = findingDelta(last.before, last.after, signature, cells); return delta?.before === before && delta.after === after; });
    return flag ? { states: last, finding, cells: flag.cells } : { states: first, finding: findingFor(first.after, signature) ?? finding };
  };
  const blockerLine = (entry, status) => {
    const { states, finding, cells } = decidedBy(entry);
    const found = uniqueCells((finding?.occurrences ?? []).filter((o) => !cells || inScope(cells, o)).map(asCell));
    const { signature, before, after, excess: past } = entry;
    return `status=${status} compared=${states.names} signature=${signature} check=${finding?.check} subject=${JSON.stringify(clip(finding?.subject, WORSE_TEXT))} count=${before}->${after}${before === after && past ? ` excess=${past.before}->${past.after}` : ''}${
      status === 'load' ? ` instructions=${[states.before, states.after].map((state) => state.performance.import.instructions).join('->')}` : ''}${
      listed('cells', risenCells(states, signature, found).map((cell) => `${routeOf(cell) ?? '*'}@${cell.width ?? '*'}`))}`;
  };
  const viewLines = (key, status) => {
    const [was, now] = [last.before, last.after].map((state) => state.visual.find((cell) => keyOf(cell) === key));
    const line = (view, change) => `status=${status} compared=${last.names} cell=${key} profile=${view.profile} state=${view.state} ${change}`;
    if (!now?.verified) return [line({ profile: '*', state: '*' }, 'view=unmeasured')];
    return regressedViews(was, now).map((view) => (view.lost ? line(view, 'view=lost')
      : line(view, `tiles=${view.tiles.before}->${view.tiles.after}${listed('classes', view.classes.map((c) => `${clip(c.class, WORSE_ITEM - 20)}:${c.before}->${c.after}`))} new_failures=${view.failures.length}${
        view.failures.length ? ` first=${JSON.stringify(view.failures.slice(0, WORSE_FAILURES).map((failure) => clip(failure, WORSE_TEXT)))}` : ''}`)));
  };
  const warned = (entry) => result.warnings.some(({ signature }) => signature === entry.signature);
  const bounded = (kind, lines) => [...lines.slice(0, WORSE_LINES).map((line) => clip(`import-loop-gate worse kind=${kind} ${line}`, WORSE_LINE)),
    ...(lines.length > WORSE_LINES ? [`import-loop-gate worse kind=${kind} left_out=${lines.length - WORSE_LINES}`] : [])];
  const { regressed } = result.blockers;
  return [
    ...bounded('blocker', [...regressed.filter((entry) => !warned(entry)).map((entry) => blockerLine(entry, 'regressed')),
      ...result.unconfirmed.blockers.map((entry) => blockerLine(entry, 'unconfirmed')), ...regressed.filter(warned).map((entry) => blockerLine(entry, 'warning')), ...result.load.map((entry) => blockerLine(entry, 'load'))]),
    ...bounded('visual', [...result.visual_regressions.flatMap((key) => viewLines(key, 'regressed')), ...result.unconfirmed.visual.flatMap((key) => viewLines(key, 'unconfirmed'))]),
  ];
}
