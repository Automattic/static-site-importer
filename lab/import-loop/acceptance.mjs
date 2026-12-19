import { routeOf } from './changed-routes.mjs';
import { compareImports, measurementOf, occurrences, unmeasuredFindings } from './progress.mjs';

const inScope = (cells, occurrence) => routeOf(occurrence) == null || cells.some((cell) => routeOf(cell) === routeOf(occurrence)
  && (cell.width == null || occurrence.width == null || cell.width === occurrence.width));

function scopedEvaluation(evaluation, cells) {
  const findings = evaluation.findings.map((finding) => ({ ...finding, occurrences: finding.occurrences.filter((o) => inScope(cells, o)) }));
  return { ...evaluation, findings: findings.filter((finding) => finding.occurrences.length), visual: evaluation.visual.filter((cell) =>
    cells.some((selected) => routeOf(selected) === cell.route && selected.width === cell.width)) };
}

export function acceptanceVerdict(before, measured, inherited, signature, scope, repro = null, siteBase = before) {
  const base = scopedEvaluation(before, scope.cells);
  const result = compareImports(base, measured, signature, scope.finding_cells);
  const ownBefore = before.findings.find((finding) => finding.signature === signature);
  const ownAfter = measured.findings.find((finding) => finding.signature === signature);
  const own = { before: occurrences(ownBefore, scope.finding_cells), after: occurrences(ownAfter, scope.finding_cells) };
  const gaps = unmeasuredFindings(measured.findings);
  const visual = new Map(measured.visual.map((cell) => [`${cell.route}@${cell.width}`, cell]));
  const unmeasured = scope.cells.filter((cell) => routeOf(cell) != null && cell.width != null
    && !visual.get(`${routeOf(cell)}@${cell.width}`)?.verified);
  const ownMeasurement = ownBefore && measurementOf(ownBefore);
  const ownUnmeasured = scope.finding_cells.some((cell) => (routeOf(cell) != null && !measured.routes.includes(routeOf(cell)))
    || unmeasured.some((missing) => inScope([cell], missing))
    || gaps.some((gap) => measurementOf(gap) === ownMeasurement && gap.occurrences.some((o) => inScope([cell], o))))
    || (['editor', 'theme_checks', 'authoring_parity'].includes(ownMeasurement)
      && !measured.coverage.some(({ check, status }) => check === ownMeasurement && status === 'measured'));
  const proof = repro ? repro.before === 0 && repro.after === 1 : own.before > 0 && own.after === 0;
  const regressed = result.blockers.regressed.some((finding) => !result.warnings.includes(finding));
  const siteOwn = { before: occurrences(siteBase.findings.find((finding) => finding.signature === signature)), after: occurrences(inherited.findings.find((finding) => finding.signature === signature)) };
  return { ...result, own_proved: proof, pass: proof && !ownUnmeasured && !gaps.length && !regressed && !unmeasured.length
      && !result.visual_regressions.length && !result.visual_unmeasured.length,
    own, own_site: { ...siteOwn, delta: siteOwn.after - siteOwn.before }, own_repro: repro,
    own_unmeasured: ownUnmeasured, visual_unmeasured: [...new Set([...result.visual_unmeasured, ...unmeasured.map((cell) => `${routeOf(cell)}@${cell.width}`)])],
    acceptance_scope: { ...scope, measured_cells: measured.visual.filter((cell) => cell.verified).length } };
}
