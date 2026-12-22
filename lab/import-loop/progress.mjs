// Whether imports and passes make progress. The exports compare two imports'
// findings; run as a script, it reports where each site's passes spend time:
//
//   node progress.mjs --runs <dir> [--sites a,b] [--passes <n>] [--json]
import { spawnSync } from 'node:child_process';
import { isEntry } from './entry.mjs';

// Counts are actual block instances where evidence supplies a count, not
// merely the number of route/width cells carrying the finding.
const inCells = (finding, cells) => (finding?.occurrences || []).filter((o) => !cells || cells.some((c) => (c.source_route != null && o.source_route != null ? c.source_route === o.source_route : c.route === o.route) && (c.width == null || c.width === o.width)));
export function occurrences(finding, cells) {
  return inCells(finding, cells).reduce((sum, o) => sum + (Number.isInteger(o.evidence?.count) ? o.evidence.count : 1), 0);
}

// A threshold check records how far each occurrence is past its limit
// (`evidence.measure`: { value, limit }). Their total shows progress an
// occurrence count cannot: CSS from 125 KB to 100 KB is still one route over
// 90 KB.
export function excess(finding, cells) {
  const total = inCells(finding, cells).reduce((sum, o) => sum + (o.evidence?.measure ? Math.max(0, o.evidence.measure.value - o.evidence.measure.limit) : 0), 0);
  return Math.round(total * 1000) / 1000;
}
// Each measured blocker's first measure ({ value, limit }), keyed by signature:
// the scoreboard's `measures`.
export const blockerMeasures = (findings) => Object.fromEntries(findings
  .filter((f) => f.severity === 'blocker' && f.occurrences.some((o) => o.evidence?.measure))
  .map((f) => [f.signature, f.occurrences.map((o) => o.evidence?.measure).filter(Boolean).map((m) => ({ value: m.value, limit: m.limit }))[0]]));
// Fewer occurrences, or as many and less excess past their limits.
const change = (was, now, wasExcess, nowExcess) => (now !== was ? now - was : Math.sign(nowExcess - wasExcess));

// The scorer emits each defect as one failure string whose leading words name
// its class. One finding per class gives a fix to one class its own signature,
// owner and count, instead of an all-defects bundle that only clears when every
// failure is gone. Title is the imported site's identity, produced by SSI, not
// the materializer; every other class belongs to Blocks Engine until a class
// proves another owner.
export const parityFailureClass = (failure) => {
  const text = String(failure);
  const known = [
    [/^title /, 'title', 'static-site-importer'],
    [/^nav /, 'link', 'blocks-engine'],
    [/^viewport animation/, 'motion', 'blocks-engine'],
    [/^text position/, 'text_position', 'blocks-engine'],
    [/^text \d/, 'text_content', 'blocks-engine'],
    [/^image geometry/, 'image_geometry', 'blocks-engine'],
    [/^background geometry/, 'background_geometry', 'blocks-engine'],
    [/^page height/, 'page_height', 'blocks-engine'],
    [/^images /, 'image_decoding', 'blocks-engine'],
    [/^pixel region /, 'pixel_region', 'blocks-engine'],
  ].find(([pattern]) => pattern.test(text));
  // A pixel region names what the copy draws there (`... in core/cover`): one
  // class per block, so each gets its own finding, owner and Cook history.
  const drawn = known?.[1] === 'pixel_region' && text.match(/ in ([a-z0-9-]+(?:\/[a-z0-9-]+)?)$/)?.[1];
  if (known) return { subject: drawn ? `pixel_region:${drawn}` : known[1], owner_repo: known[2] };
  // A class this table has not seen: its leading words still give a stable
  // subject, so the scorer's new class is measured on its own, not bundled.
  const words = text.toLowerCase().match(/[a-z]+/g)?.slice(0, 3).join('_');
  return { subject: words || 'other', owner_repo: 'blocks-engine' };
};

// A state's failures as counts per class, the measure its finding reports:
// a class that appears or grows is a regression. The numbers inside a
// message are not compared: the source side of `text N chars !== source M`
// varies between captures of the same frozen route, and a fix that halves a
// mismatch still reads as a different string.
export const classCounts = (failures) => (failures || []).map((f) => parityFailureClass(f).subject).reduce((m, cls) => m.set(cls, (m.get(cls) || 0) + 1), new Map());
// A cell's pixel regions as one measure: their total tile area. Each region is
// labelled by the block drawn under it, and that label moves when a fix moves
// layout (the page grows to its source height and the bottom regions now fall
// below every block, `in page`), so per-label counts read a relabel as a new
// defect. The area does not move with the label.
const pixelTiles = (failures) => (failures || []).filter((f) => parityFailureClass(f).subject.startsWith('pixel_region')).reduce((sum, f) => sum + Number(String(f).match(/\((\d+) tiles?\)/)?.[1] || 1), 0);
// One state/profile score got worse: a non-pixel failure class appeared or
// grew, or the pixel regions cover more tiles.
export const visualScoreRegressed = (before, after) => pixelTiles(after.failures) > pixelTiles(before.failures)
  || [...classCounts(after.failures)].some(([cls, n]) => !cls.startsWith('pixel_region') && n > (classCounts(before.failures).get(cls) || 0));

// A check that could not run: its findings are missing, not fixed.
export const unmeasuredFindings = (findings) => findings.filter((f) => f.measured === false);

// Blockers are compared only in the cells (route x width x measurement) both
// imports measured. A cell the other import did not measure is not a change:
// a route outside its scope (a capture client that keeps routes the release
// folded away), a parity cell it never scored or skipped for capture reference
// drift, or a cell one of its unmeasured findings covers. A defect in a cell
// only the later import measured existed unseen: it is newly measured, not a
// regression. Site-wide occurrences (no route) count wherever their check ran.
// An unmeasured finding is itself the gap, compared as is.
const covers = (gap, o) => (gap.route == null || (gap.source_route ?? gap.route) === (o.source_route ?? o.route)) && (gap.width == null || gap.width === o.width);
// Whether two cells can be the same one: a missing route or width matches any.
export const overlaps = (a, b) => (a.route == null || b.route == null || (a.source_route ?? a.route) === (b.source_route ?? b.route))
  && (a.width == null || b.width == null || a.width === b.width);
export const measurementOf = (f) => (f.check === 'capture_reference_drift' ? 'visual_parity' : f.measurement ?? f.check);
function measuredIn(state) {
  const scored = new Set((state.visual || []).map((v) => `${v.route}@${v.width}`));
  const gaps = state.findings.filter((f) => f.measured === false || f.check === 'capture_reference_drift').flatMap((f) => f.occurrences.map((o) => ({ ...o, measurement: measurementOf(f) })));
  return (finding, o) => {
    if (finding.measured === false) return true;
    const measurement = measurementOf(finding);
    const route = o.source_route ?? o.route;
    if (state.routes && route != null && !state.routes.includes(route)) return false;
    if (measurement === 'visual_parity' && o.width != null && !scored.has(`${route}@${o.width}`)) return false;
    return !gaps.some((gap) => gap.measurement === measurement && covers(gap, o));
  };
}
const inMeasured = (finding, measured, keep = true) => finding && { ...finding, occurrences: finding.occurrences.filter((o) => measured(finding, o) === keep) };
// Signatures this pass measured only in cells the previous pass did not: a
// merged fix whose blocker remains only there still cleared what was measured.
export const newlyMeasuredOnly = (progress) => (progress?.newly_measured || []).map((f) => f.signature)
  .filter((signature) => ![...(progress.regressed || []), ...(progress.unchanged || []), ...(progress.removed || [])].some((f) => f.signature === signature && f.after > 0));
// One line per pass: occurrences removed, regressed and newly measured.
export const progressSummary = (progress) => {
  const sum = (list, value) => (list || []).reduce((n, f) => n + value(f), 0);
  return `-${sum(progress.removed, (f) => f.before - f.after)} removed, +${sum(progress.regressed, (f) => Math.max(0, f.delta))} regressed, +${sum(progress.newly_measured, (f) => f.count)} newly measured`;
};

export function compareImports(before, after, signature, cells) {
  const blockers = { removed: [], regressed: [], unchanged: [], newly_measured: [] };
  const a = new Map(before.findings.filter((f) => f.severity === 'blocker').map((f) => [f.signature, f]));
  const b = new Map(after.findings.filter((f) => f.severity === 'blocker').map((f) => [f.signature, f]));
  const wasMeasured = measuredIn(before), nowMeasured = measuredIn(after);
  for (const key of new Set([...a.keys(), ...b.keys()])) {
    const seenBefore = inMeasured(a.get(key), nowMeasured), seenAfter = inMeasured(b.get(key), wasMeasured);
    const was = occurrences(seenBefore), now = occurrences(seenAfter);
    const wasExcess = excess(seenBefore), nowExcess = excess(seenAfter);
    const moved = change(was, now, wasExcess, nowExcess);
    blockers[moved < 0 ? 'removed' : moved > 0 ? 'regressed' : 'unchanged'].push({ signature: key, before: was, after: now, delta: now - was, ...(wasExcess || nowExcess ? { excess: { before: wasExcess, after: nowExcess } } : {}) });
    const unseen = occurrences(inMeasured(b.get(key), wasMeasured, false));
    if (unseen) blockers.newly_measured.push({ signature: key, count: unseen });
  }
  const regressions = [], unmeasured = [], newlyMeasured = [];
  const current = new Map((after.visual || []).map((v) => [`${v.route}@${v.width}`, v]));
  // A cell whose capture reference and export disagree (checks.mjs
  // referenceDrift) measures the copy against a page it was never given: its
  // scores cannot show a regression. The drift stays a tracked blocker.
  const drifted = new Set([...before.findings, ...after.findings].filter((f) => f.check === 'capture_reference_drift').flatMap((f) => f.occurrences.map((o) => `${o.route}@${o.width}`)));
  for (const v of before.visual || []) {
    const key = `${v.route}@${v.width}`, next = current.get(key);
    // Compare each state/profile, not just route-wide pass/fail. A newly
    // unmeasured cell (verified before, not after) is a regression, never an
    // improvement. A newly measured cell (unverified before, verified after)
    // has no base score to regress from: it is reported as measured, not
    // failed, and the blockers it exposes are blockers.newly_measured. A
    // cell the compare could not measure on either side (e.g. no frozen
    // reference for that route) is reported as unmeasured, not failed.
    if ((!v.verified && !next?.verified) || drifted.has(key)) { unmeasured.push(key); continue; }
    if (!v.verified) { newlyMeasured.push(key); continue; }
    if (!next?.verified) { regressions.push(key); continue; }
    for (const score of v.scores) {
      const n = next.scores.find((s) => s.state === score.state && s.profile === score.profile);
      if (!n || visualScoreRegressed(score, n)) regressions.push(key);
    }
  }
  const own = { before: occurrences(a.get(signature), cells), after: occurrences(b.get(signature), cells) };
  const ownExcess = { before: excess(a.get(signature), cells), after: excess(b.get(signature), cells) };
  if (ownExcess.before || ownExcess.after) own.excess = ownExcess;
  const unchecked = unmeasuredFindings([...before.findings, ...after.findings]);
  const measured = (before.visual || []).length > unmeasured.length;
  // A fix lands as incremental progress when nothing it touches gets worse.
  // Another blocker failing in more places is a regression and refutes it. One
  // that fails in exactly the same places and only runs further past its limit
  // (theme CSS weight, already over budget, grows by a few rules) is a warning:
  // the fix lands, the warning is reported on its pull request, and the finding
  // stays tracked, so the next pass measures and cooks it.
  const others = blockers.regressed.filter((f) => f.signature !== signature);
  const warnings = others.filter((f) => f.before > 0 && f.after === f.before && f.excess);
  const worse = others.filter((f) => !warnings.includes(f));
  const pass = Boolean(signature && change(own.before, own.after, ownExcess.before, ownExcess.after) < 0 && !unchecked.length && !worse.length && !regressions.length && measured && after.visual?.length);
  return { pass, own, blockers, warnings, visual_regressions: [...new Set(regressions)], visual_unmeasured: unmeasured, visual_measured: newlyMeasured };
}

// Per site, its last passes in order: wall time, capture and import seconds
// per route, and the critical-path steps that took longest. `rows` are
// scoreboard lines with their `site` and `chain`.
export function passTrend(rows, passes = 5, top = 3) {
  const sites = {};
  for (const row of [...rows].sort((a, b) => String(a.at).localeCompare(String(b.at)))) (sites[row.site] ??= []).push(row);
  return Object.fromEntries(Object.entries(sites).sort(([a], [b]) => a.localeCompare(b)).map(([site, lines]) => [site, lines.slice(-passes).map((l) => ({
    chain: l.chain,
    iteration: l.iteration,
    instance: l.instance ?? null,
    at: l.at,
    pass_wall_ms: l.pass_wall_ms ?? null,
    capture_seconds_per_route: l.phase_timing?.capture?.seconds_per_route ?? null,
    import_seconds_per_route: l.phase_timing?.import?.seconds_per_route ?? null,
    critical_path: l.critical_path ? [...l.critical_path].sort((a, b) => b.ms - a.ms).slice(0, top) : null,
  }))]));
}

const known = (value, format) => (value == null ? '?' : format(value));
const minutes = (ms) => `${Math.round(ms / 60_000)} min`;
export const formatTrend = (trend) => Object.entries(trend).map(([site, passes]) => [
  `## ${site}`,
  '',
  '| Pass | Wall | Capture s/route | Import s/route | Waited on |',
  '|---|---|---|---|---|',
  ...passes.map((p) => `| ${p.chain} p${p.iteration} | ${known(p.pass_wall_ms, minutes)} | ${known(p.capture_seconds_per_route, (s) => s.toFixed(1))} | ${known(p.import_seconds_per_route, (s) => s.toFixed(1))} | ${known(p.critical_path, (path) => path.map((s) => `${s.step} ${minutes(s.ms)} (${known(s.share, (v) => `${Math.round(v * 100)}%`)})`).join(', '))} |`),
].join('\n')).join('\n\n');

if (isEntry(import.meta.url)) {
  const flag = (name) => { const i = process.argv.indexOf(`--${name}`); return i > 0 ? process.argv[i + 1] : null; };
  const runs = flag('runs');
  if (!runs) throw new Error('progress_argument_missing: --runs');
  const passes = Number(flag('passes') ?? 5);
  if (!Number.isSafeInteger(passes) || passes < 1) throw new Error('progress_argument_invalid: --passes');
  const only = flag('sites')?.split(',').filter(Boolean);
  const { readBoards, siteOf } = await import('./loop-health.mjs');
  const { passTiming } = await import('./cost.mjs');
  const rows = readBoards(runs).map((row) => ({ ...row, site: siteOf(row.chain) })).filter((row) => !only || only.includes(row.site));
  const shown = new Set(Object.values(passTrend(rows, passes)).flat().map((p) => p.instance));
  // A pass scored before its critical path was recorded: read it from Homeboy's
  // run record, unknown once Homeboy has expired it.
  const timed = rows.map((row) => {
    if (!row.instance || !shown.has(row.instance) || Object.hasOwn(row, 'critical_path')) return row;
    // `runs show` exits nonzero for a failed pass and still prints its record.
    const { stdout } = spawnSync('homeboy', ['runs', 'show', row.instance, '--format', 'json'], { encoding: 'utf8', maxBuffer: 256 << 20, timeout: 90_000 });
    try { return { ...row, ...passTiming(JSON.parse(stdout).data) }; } catch { return row; }
  });
  const trend = passTrend(timed, passes);
  console.log(process.argv.includes('--json') ? JSON.stringify(trend, null, 2) : formatTrend(trend));
}
