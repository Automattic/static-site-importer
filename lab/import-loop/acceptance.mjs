import { routeOf } from './changed-routes.mjs';
import { compareImports, excess, measurementOf, occurrences, overlaps, unmeasuredFindings, viewLoss } from './progress.mjs';

const inScope = (cells, occurrence) => routeOf(occurrence) == null || cells.some((cell) => routeOf(cell) === routeOf(occurrence)
  && (cell.width == null || occurrence.width == null || cell.width === occurrence.width));

// Whether a cell this finding fails in is one its own check could not measure
// (`gaps`: the pass's unmeasured findings). Its acceptance cannot prove a fix
// there until the tools can measure it. A gap in another check, or on another
// route, does not hold it: acceptance compares what both imports measured
// (baseGaps).
export const measurementPending = (finding, gaps) => finding.measured !== false && gaps.some((gap) => measurementOf(gap) === measurementOf(finding)
  && gap.occurrences.some((missing) => finding.occurrences.some((o) => overlaps(missing, o))));

function scopedEvaluation(evaluation, cells) {
  const findings = evaluation.findings.map((finding) => ({ ...finding, occurrences: finding.occurrences.filter((o) => inScope(cells, o)) }));
  return { ...evaluation, findings: findings.filter((finding) => finding.occurrences.length), visual: evaluation.visual.filter((cell) =>
    cells.some((selected) => routeOf(selected) === cell.route && selected.width === cell.width)) };
}

const keyOf = (cell) => `${routeOf(cell)}@${cell.width ?? '*'}`;
const asCell = (o) => ({ route: routeOf(o), width: o.width ?? null });
const uniqueCells = (cells) => [...new Map(cells.map((cell) => [keyOf(cell), cell])).values()];
const findingFor = (state, signature) => state.findings.find((finding) => finding.signature === signature);
const gapsIn = (state, cells, measurement) => unmeasuredFindings(state.findings).filter((finding) =>
  measurementOf(finding) === measurement && finding.occurrences.some((o) => inScope(cells, o)));
const missingRoutes = (state, cells) => cells.some((cell) => routeOf(cell) != null && !state.routes.includes(routeOf(cell)));
const visualFor = (state, cell) => state.visual.find((v) => keyOf(v) === keyOf(cell)) ?? null;
const visualPair = (before, after, cell) => ({ before: visualFor(before, cell), after: visualFor(after, cell) });
const visualGap = (pair) => !pair.before?.verified || !pair.after?.verified;
// Cells the base could not measure either, outside the finding's own check and
// cells. They are the tools' to repair, not this candidate's doing: they do not
// fail it, and a paired retry would only re-import the base to miss them again.
// The verdict lists them (`unmeasured_on_base`), and the corpus check still
// replays the head on other sites. A gap only the candidate has still counts.
function baseGaps(before, signature, scope) {
  const own = findingFor(before, signature);
  const mine = (measurement, cell) => own && measurementOf(own) === measurement && (routeOf(cell) == null || inScope(scope.finding_cells, cell));
  const drifted = (cell) => before.findings.some((f) => f.check === 'capture_reference_drift' && f.occurrences.some((o) => keyOf(asCell(o)) === keyOf(cell)));
  return {
    visual: (cell) => !mine('visual_parity', cell) && before.routes.includes(routeOf(cell)) && (!visualFor(before, cell)?.verified || drifted(cell)),
    measurement: (measurement, cell) => !mine(measurement, cell) && gapsIn(before, [cell], measurement).length > 0,
  };
}
function findingDelta(before, after, signature, cells) {
  const restrict = (state) => scopedEvaluation({ ...state, findings: state.findings.filter((f) => f.signature === signature || f.measured === false || f.check === 'capture_reference_drift') }, cells);
  return compareImports(restrict(before), restrict(after)).blockers.regressed.find((f) => f.signature === signature);
}

// The candidate's own proof, from the first comparison and what a retry
// recovered. `gaps`: the measurement gaps a retry replaces; `pair`: its two
// imports. The retry only replaces counts in cells that had a gap, never
// using the absence of a finding in an incomplete retry. So before it runs,
// with every gap it would retry, `provable` says whether it could still prove
// the fix: occurrences left in any other own cell stay, a view the reference
// dropped stays gone, and a reduced page (`repro`) replaces the counts.
function ownProof(before, after, signature, scope, repro, gaps = [], pair = null) {
  const ownBefore = findingFor(before, signature);
  const measurement = ownBefore && measurementOf(ownBefore);
  const cells = gaps.flatMap((flag) => {
    if (flag.kind === 'visual_unmeasured') return measurement === 'visual_parity' ? [flag.cell] : [];
    return flag.kind === 'measurement' && flag.measurement === measurement ? flag.cells : [];
  });
  const retried = (o) => cells.some((cell) => routeOf(o) == null ? routeOf(cell) == null : routeOf(cell) != null && inScope([cell], o));
  const proofCount = (initial, retry) => occurrences({ occurrences: [
    ...(initial?.occurrences || []).filter((o) => !retried(o)), ...(retry?.occurrences || []).filter(retried),
  ] }, scope.finding_cells);
  const own = { before: proofCount(ownBefore, pair && findingFor(pair.before, signature)), after: proofCount(findingFor(after, signature), pair && findingFor(pair.after, signature)) };
  // The finding is not fixed where the view it came from is gone: unmeasured,
  // unless another of its cells still shows it (viewLoss). A retry only
  // replaces cells the first comparison did not verify, so it cannot undo this.
  const losses = (ownBefore?.occurrences || []).filter((o) => routeOf(o) != null && inScope(scope.finding_cells, o)).map((o) => {
    const now = visualFor(after, o);
    return viewLoss(ownBefore, o, visualFor(before, o), now?.verified || !pair ? now : visualFor(pair.after, o));
  });
  const viewGone = losses.includes('unknown') || (losses.length > 0 && losses.every((loss) => loss === 'lost'));
  const proved = !viewGone && (repro ? repro.before === 0 && repro.after === 1 : own.before > 0 && own.after === 0);
  return { own, proved, provable: proved || (!viewGone && !repro && own.after === 0 && cells.length > 0), viewGone, retried, measurement };
}

export function acceptanceConfirmation(before, after, signature, scope, repro = null) {
  const base = scopedEvaluation(before, scope.cells);
  const result = compareImports(base, after, signature, scope.finding_cells);
  const shared = baseGaps(before, signature, scope);
  const blockers = result.blockers.regressed.flatMap((flag) => {
    const finding = findingFor(after, flag.signature);
    if (finding.measured === false) return [];
    // Only retry the cells that contributed an increase, not every route
    // carrying a common finding such as editor_block_controls.
    const cells = uniqueCells(finding.occurrences.map(asCell)).filter((cell) => findingDelta(base, after, flag.signature, [cell]));
    return [{ ...flag, measurement: measurementOf(finding), cells }];
  });
  const visual = scope.cells.filter((cell) => routeOf(cell) != null && cell.width != null).flatMap((selected) => {
    const cell = asCell(selected);
    const first = visualPair(base, after, cell);
    const key = keyOf(cell);
    if (shared.visual(cell)) return [];
    if ((!first.before?.verified && before.routes.includes(cell.route)) || !first.after?.verified || result.visual_unmeasured.includes(key)) return [{ cell, first, kind: 'visual_unmeasured' }];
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
    if (!['editor', 'theme_checks', 'authoring_parity', 'page_weight'].includes(flag.measurement) || !flag.cells.some((cell) => routeOf(cell) == null)) return flag;
    const editor = ['editor', 'theme_checks'].includes(flag.measurement);
    const routes = scope.cells.filter((c) => routeOf(c) != null && (!editor || c.width == null || c.width === 1440));
    return { ...flag, cells: uniqueCells([...flag.cells, ...routes.map((c) => ({ route: routeOf(c), width: null }))]) };
  };
  const unmeasured = [...gaps].map(([measurement, cells]) => retryRoutes({ kind: 'measurement', measurement, cells: uniqueCells(cells) }));
  const scopedBlockers = blockers.map(retryRoutes);
  const { provable } = ownProof(before, after, signature, scope, repro, [...visual, ...unmeasured]);
  return { provable, blockers: scopedBlockers, visual, unmeasured, cells: uniqueCells([...scopedBlockers.flatMap((f) => f.cells), ...visual.map((f) => f.cell), ...unmeasured.flatMap((f) => f.cells)]) };
}

function confirm(result, firstBase, firstAfter, pair) {
  const noise = [], unmeasured = [], regressed = [], warnings = [], visualRegressions = [], visualUnmeasured = [];
  const { before, after } = pair;
  // A failed check is not a zero count. Do not clear a flag using evidence
  // from a route or measurement that the retry could not observe.
  const findingEvidence = (state, flag) => {
    const finding = findingFor(state, flag.signature);
    const scoped = finding && { ...finding, occurrences: finding.occurrences.filter((o) => inScope(flag.cells, o)) };
    return { gaps: gapsIn(state, flag.cells, flag.measurement), missing_route: missingRoutes(state, flag.cells),
      ...(flag.signature ? { count: occurrences(scoped), excess: excess(scoped) } : {}),
      not_observed: ['editor', 'theme_checks', 'authoring_parity'].includes(flag.measurement) && !state.coverage.some(({ check, status }) => check === flag.measurement && status === 'measured') };
  };
  const incomplete = (evidence) => evidence.gaps.length || evidence.missing_route || evidence.not_observed;
  for (const flag of pair.blockers) {
    const { signature, cells, measurement, ...first } = flag;
    const paired = { before: findingEvidence(before, flag), after: findingEvidence(after, flag) };
    const observed = findingDelta(before, after, signature, cells);
    if (incomplete(paired.before) || incomplete(paired.after) || (measurement === 'visual_parity' && cells.some((cell) => visualGap(visualPair(before, after, cell))))) {
      unmeasured.push({ kind: 'blocker', signature, cells, first, paired });
    } else if (observed) {
      regressed.push(observed);
      if (result.warnings.some((f) => f.signature === signature) && observed.before > 0 && observed.delta === 0 && observed.excess) warnings.push(observed);
    } else {
      noise.push({ kind: 'blocker', signature, cells, first, paired });
    }
  }
  const compared = compareImports(before, after);
  for (const flag of pair.visual) {
    const paired = visualPair(before, after, flag.cell);
    const key = keyOf(flag.cell);
    if (visualGap(paired) || compared.visual_unmeasured.includes(key)) {
      visualUnmeasured.push(key);
      unmeasured.push({ ...flag, paired });
    }
    else if (compared.visual_regressions.includes(key)) visualRegressions.push(key);
    else noise.push({ ...flag, paired });
  }
  for (const flag of pair.unmeasured) {
    const first = { before: findingEvidence(firstBase, flag), after: findingEvidence(firstAfter, flag) };
    const paired = { before: findingEvidence(before, flag), after: findingEvidence(after, flag) };
    const entry = { ...flag, first, paired };
    if (incomplete(paired.before) || incomplete(paired.after)) unmeasured.push(entry);
    else noise.push(entry);
  }
  return { noise, confirmation_unmeasured: unmeasured, confirmed: { ...result, blockers: { ...result.blockers, regressed }, warnings, visual_regressions: visualRegressions, visual_unmeasured: visualUnmeasured } };
}

export function acceptanceVerdict(before, measured, inherited, signature, scope, repro = null, siteBase = before, pair = null) {
  const base = scopedEvaluation(before, scope.cells);
  const first = compareImports(base, measured, signature, scope.finding_cells);
  const confirmation = pair && confirm(first, base, measured, pair);
  const shared = baseGaps(before, signature, scope);
  const onBase = (gap, o) => shared.measurement(measurementOf(gap), asCell(o));
  const allGaps = unmeasuredFindings(measured.findings);
  const sharedGaps = allGaps.flatMap((gap) => gap.occurrences.filter((o) => onBase(gap, o)).map((o) => `${measurementOf(gap)}:${keyOf(asCell(o))}`));
  const gaps = allGaps.map((gap) => ({ ...gap, occurrences: gap.occurrences.filter((o) => !onBase(gap, o)) })).filter((gap) => gap.occurrences.length);
  const unmeasured = scope.cells.filter((cell) => routeOf(cell) != null && cell.width != null && !visualFor(measured, cell)?.verified && !shared.visual(asCell(cell)));
  const { own, proved: proof, viewGone: ownViewGone, retried, measurement: ownMeasurement } = ownProof(before, measured, signature, scope, repro, confirmation?.noise, pair);
  const recoveredVisual = confirmation?.noise.filter((flag) => flag.kind === 'visual_unmeasured').map((flag) => flag.cell) ?? [];
  const ownUnmeasured = ownViewGone || scope.finding_cells.some((cell) => (routeOf(cell) != null && !measured.routes.includes(routeOf(cell)))
    || unmeasured.some((missing) => inScope([cell], missing) && !recoveredVisual.some((recovered) => keyOf(recovered) === keyOf(missing)))
    || gaps.some((gap) => measurementOf(gap) === ownMeasurement && gap.occurrences.some((o) => inScope([cell], o) && !retried(o))))
    || (['editor', 'theme_checks', 'authoring_parity'].includes(ownMeasurement)
      && !measured.coverage.some(({ check, status }) => check === ownMeasurement && status === 'measured')
      && !confirmation?.noise.some((flag) => flag.kind === 'measurement' && flag.measurement === ownMeasurement && flag.cells.some((cell) => routeOf(cell) == null)));
  const result = confirmation?.confirmed ?? first;
  const regressed = result.blockers.regressed.some((finding) => !result.warnings.includes(finding));
  const siteOwn = { before: occurrences(siteBase.findings.find((finding) => finding.signature === signature)), after: occurrences(inherited.findings.find((finding) => finding.signature === signature)) };
  const sharedVisual = new Set(scope.cells.map(asCell).filter((cell) => routeOf(cell) != null && cell.width != null && shared.visual(cell)).map(keyOf));
  const visualUnmeasured = pair ? result.visual_unmeasured : [...new Set([...result.visual_unmeasured.filter((key) => !sharedVisual.has(key)), ...unmeasured.map(keyOf)])];
  const confirmationUnmeasured = confirmation?.confirmation_unmeasured ?? [];
  // Without a proof still possible nothing was confirmed: what the first
  // comparison saw elsewhere is listed apart from confirmed regressions.
  const skipped = !pair && !acceptanceConfirmation(before, measured, signature, scope, repro).provable;
  const unconfirmed = { blockers: skipped ? result.blockers.regressed : [], visual: skipped ? result.visual_regressions : [] };
  const reported = skipped ? { ...result, blockers: { ...result.blockers, regressed: [] }, warnings: [], visual_regressions: [] } : result;
  return { ...reported, unconfirmed, own_proved: proof, pass: proof && !ownUnmeasured && !(pair ? confirmationUnmeasured.length : gaps.length) && !regressed
      && !result.visual_regressions.length && !visualUnmeasured.length,
    own, own_site: { ...siteOwn, delta: siteOwn.after - siteOwn.before }, own_repro: repro,
    own_unmeasured: ownUnmeasured, own_view_gone: ownViewGone, visual_unmeasured: visualUnmeasured, unmeasured_on_base: [...new Set([...[...sharedVisual].map((key) => `visual_parity:${key}`), ...sharedGaps])], noise: confirmation?.noise ?? [], confirmation_unmeasured: confirmationUnmeasured,
    acceptance_scope: { ...scope, measured_cells: measured.visual.filter((cell) => cell.verified).length } };
}
