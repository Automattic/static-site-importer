// Whether imports and passes make progress. The exports compare two imports'
// findings; run as a script, it reports where each site's passes spend time:
//
//   node progress.mjs --runs <dir> [--sites a,b] [--passes <n>] [--json]
import { spawnSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { isEntry } from './entry.mjs';
import { findingSignature, scoredParity } from './lib.mjs';
import { mostLeft } from './performance-replay.mjs';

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
// Which way a finding moved, by any amount: fewer occurrences, or as many and
// less excess past their limits, is negative. Any growth is a regression.
const change = (was, now, wasExcess, nowExcess) => (now !== was ? now - was : Math.sign(nowExcess - wasExcess));
// Whether a finding's counts ({ before, after, excess }) improved enough to
// prove a fix: cleared, at least a fifth fewer occurrences (IMPROVED_RATIO), or
// as many with at least a fifth less excess.
const improvedEnough = ({ before, after, excess: past = { before: 0, after: 0 } }) => change(before, after, past.before, past.after) < 0
  && (after === 0 || (after < before ? after <= mostLeft(before) : past.after <= mostLeft(past.before)));
// A finding's own counts in `cells` on both sides, and whether it improved.
export function ownChange(was, now, cells) {
  const past = { before: excess(was, cells), after: excess(now, cells) };
  const own = { before: occurrences(was, cells), after: occurrences(now, cells), ...(past.before || past.after ? { excess: past } : {}) };
  return { own, improved: improvedEnough(own) };
}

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
    [/^(?:captured )?embed missing/, 'embed_missing', 'blocks-engine'],
    [/^embed size/, 'embed_size', 'blocks-engine'],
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

// Pixel-level failures measure where the copy's pixels drift from the source,
// not which element is wrong: one upstream defect shifts everything below it
// and fails every region and text run it pushes. A cell's pixel-level classes
// are one finding, keyed by the first diverging region (the earliest y where
// source and copy differ), with each class's failures kept as evidence
// (a page whose early shift moves every later region, #3607).
// Element-identifying classes stay separate.
const PIXEL_LEVEL = /^(pixel_region(:|$)|text_position$|page_height$)/;
const PAGE_HEIGHT = /^page height (\d+)px !== source (\d+)px/;
const COORD = '-?\\d+(?:\\.\\d+)?';
const POSITION_PAIR = new RegExp(`source (?:${COORD}x${COORD} at )?\\(${COORD},(${COORD})\\), copy (?:${COORD}x${COORD} at )?\\(${COORD},(${COORD})\\)(?=; |$)`, 'g');

// Parity class reports keep compare's failure strings, not structured deltas.
// The text and image checks in DLA's rendered-contract-checks.ts emit pairs
// of source/copy coordinates for up to three matched elements per failure.
export const verticalShifts = (failures = []) => failures.flatMap((failure) => {
  const height = failure.match(PAGE_HEIGHT);
  if (height) return [Number(height[1]) - Number(height[2])];
  if (!/^(?:text position|image geometry) differs for /.test(failure)) return [];
  return [...failure.matchAll(POSITION_PAIR)].map(([, source, copy]) => Number(copy) - Number(source));
}).filter((shift) => Number.isFinite(shift) && shift !== 0);

const divergenceY = (failure) => {
  const text = String(failure);
  const region = text.match(/^pixel region \d+,(\d+)/);
  if (region) return Number(region[1]);
  const height = text.match(PAGE_HEIGHT);
  if (height) return Math.min(Number(height[1]), Number(height[2]));
  const runs = [...text.matchAll(/(?:source|copy) \(-?\d+(?:\.\d+)?,(-?\d+(?:\.\d+)?)\)/g)].map((m) => Number(m[1]));
  return runs.length ? Math.min(...runs) : Infinity;
};
// With no text-position or page-height failure pointing to a layout shift,
// a long clean strip separates bands of pixel differences. Use one screenshot
// width as the minimum separation. Only infer a clean strip within one view:
// coordinates from different profiles or states need not line up. Keep later
// bands as evidence, but do not charge them to the first band.
function firstPixelBand(failures, width, scores) {
  if (!(width > 0) || failures.length < 2) return failures;
  const known = new Set(failures);
  if (scores.filter((score) => score.failures?.some((failure) => known.has(failure))).length !== 1) return failures;
  const regions = failures.map((failure) => {
    const match = failure.match(/^pixel region \d+,(\d+) \d+x(\d+) \(/);
    return match && { failure, y: Number(match[1]), height: Number(match[2]) };
  });
  if (regions.some((region) => !region)) return failures;
  regions.sort((a, b) => a.y - b.y);
  let bottom = regions[0].y;
  for (const [index, region] of regions.entries()) {
    if (region.y - bottom >= width) return regions.slice(0, index).map(({ failure }) => failure);
    bottom = Math.max(bottom, region.y + region.height);
  }
  return failures;
}

const divergenceReport = (classes, width, scores) => {
  const failures = classes.flatMap((c) => c.failures);
  const first = classes.flatMap((c) => c.failures.map((failure) => ({ y: divergenceY(failure), subject: c.subject, failure })))
    .reduce((best, f) => (f.y < best.y ? f : best));
  const key = first.subject.startsWith('pixel_region:') ? first.subject.slice('pixel_region:'.length) : first.subject;
  return {
    owner_repo: classes[0].owner_repo, subject: `first_divergence:${key}`,
    evidence: { count: firstPixelBand(failures, width, scores).length, failures, first_divergence: { ...first, y: Number.isFinite(first.y) ? first.y : null }, regions: Object.fromEntries(classes.map((c) => [c.subject, c.failures])) },
  };
};

const captureOwner = JSON.parse(readFileSync(new URL('./compare-client.json', import.meta.url), 'utf8')).owner_repo;
const rectangle = (failure) => failure.match(/^pixel region (-?\d+),(-?\d+) (\d+)x(\d+)\b/)?.slice(1).map(Number);
const contains = ([x, y, w, h], [left, top, width, height]) => left >= x && top >= y && left + width <= x + w && top + height <= y + h;
const intersects = ([x, y, w, h], [left, top, width, height]) => x < left + width && left < x + w && y < top + height && top < y + h;
const textRunPair = new RegExp(`source \\((${COORD}),(${COORD})\\), copy \\((${COORD}),(${COORD})\\)(?=; |$)`, 'g');
const hasPoint = ([left, top, width, height], x, y) => x >= left && x < left + width && y >= top && y < top + height;

// One region against the frozen page can merge pixels moved by the import
// with a later export difference. If a measured text shift is inside the
// region and above any overlapping export region, the mixed rectangle is
// not independent evidence of a capture-owned first divergence. Keep the
// import's text-position finding and the raw pixels used for regression checks.
function mixedPixelRegion(rect, score) {
  const overlapping = score.capture_failures.map(rectangle).filter((outer) => outer && intersects(outer, rect));
  if (!overlapping.length || overlapping.some((outer) => contains(outer, rect))) return false;
  const firstExportY = Math.min(...overlapping.map((outer) => outer[1]));
  const precedesExport = (x, y) => Number(y) < firstExportY && hasPoint(rect, Number(x), Number(y));
  return score.failures.some((failure) => /^text position differs for /.test(failure)
    && [...failure.matchAll(textRunPair)].some(([, sourceX, sourceY, copyX, copyY]) =>
      precedesExport(sourceX, sourceY) && precedesExport(copyX, copyY)));
}
// Compare draws pixel regions against the frozen reference, so a region can
// repeat a difference the export already has. It measures everything else (text,
// images, page height, motion) against the export itself: the import made that
// difference, whatever the export's own failures name. The exception says so
// itself: a frame the live page shows and the export does not.
const fromCapture = (failure, exported) => {
  if (/^captured /.test(failure)) return true;
  const rect = rectangle(failure);
  return Boolean(rect) && exported.some((f) => {
    if (/^(text position|page height)\b/.test(f)) return true;
    const outer = rectangle(f);
    return outer && contains(outer, rect);
  });
};

// Keep the original scores for regression checks; only filter and partition findings.
const parityScores = (scores, capture) => scores.map((score) => ({ ...score,
  failures: (score.failures || []).filter((failure) => {
    const captured = fromCapture(failure, score.capture_failures || []);
    if (captured !== capture) return false;
    const rect = captured && rectangle(failure);
    return !rect || !mixedPixelRegion(rect, score);
  }),
}));

// A cell's scores as findings, deduplicated within each owner across views.
export function parityClassReports(scores, width) {
  const product = classReports(parityScores(scores, false), width);
  const capture = classReports(parityScores(scores, true), width).map((report) => ({ ...report,
    stage: 'capture', check: 'capture_visual_parity', measurement: 'visual_parity', owner_repo: captureOwner,
  }));
  return [...product, ...capture];
}

function classReports(scores, width) {
  const classes = new Map();
  for (const failure of scores.flatMap((score) => score.failures || [])) {
    const cls = parityFailureClass(failure);
    const entry = classes.get(cls.subject) || { ...cls, failures: [] };
    if (!entry.failures.includes(failure)) entry.failures.push(failure);
    classes.set(cls.subject, entry);
  }
  const pixel = [...classes.values()].filter((c) => PIXEL_LEVEL.test(c.subject));
  return [...classes.values()].flatMap((c) => {
    if (!PIXEL_LEVEL.test(c.subject)) return [{ owner_repo: c.owner_repo, subject: c.subject, evidence: { count: c.failures.length, failures: c.failures } }];
    return c === pixel[0] ? [divergenceReport(pixel, width, scores)] : [];
  });
}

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
// What got worse in one state/profile score: the non-pixel failure classes that
// appeared or grew, and the pixel regions when they cover more tiles.
function scoreChange(before, after) {
  const was = classCounts(before.failures);
  const tiles = { before: pixelTiles(before.failures), after: pixelTiles(after.failures) };
  const classes = [...classCounts(after.failures)].filter(([cls, n]) => !cls.startsWith('pixel_region') && n > (was.get(cls) || 0))
    .map(([cls, n]) => ({ class: cls, before: was.get(cls) || 0, after: n }));
  return { tiles, classes, worse: tiles.after > tiles.before || classes.length > 0 };
}
export const visualScoreRegressed = (before, after) => scoreChange(before, after).worse;
// The failures only the later score has, those of a class that got worse first.
function newFailures(before, after, { tiles, classes }) {
  const known = [...(before.failures || [])];
  const added = (after.failures || []).filter((failure) => {
    const at = known.indexOf(failure);
    if (at >= 0) known.splice(at, 1);
    return at < 0;
  });
  const worse = (failure) => {
    const { subject } = parityFailureClass(failure);
    return subject.startsWith('pixel_region') ? tiles.after > tiles.before : classes.some((c) => c.class === subject);
  };
  return [...added.filter(worse), ...added.filter((failure) => !worse(failure))];
}

// A check that could not run: its findings are missing, not fixed.
export const unmeasuredFindings = (findings) => findings.filter((f) => f.measured === false);

// A derived page: the capture built it from its template group's representative,
// so it has no browser reference. An evaluation lists those its import holds in
// `derived_routes`, apart from `routes`, each with the checks that measured it;
// one written before that field reads as holding none.
export const derivedPage = (state, route) => state.derived_routes?.find((page) => page.route === route);
export const holdsRoute = (state, route) => Boolean(state.routes?.includes(route) || derivedPage(state, route));
// Whether finding nothing on a route is evidence: a derived page counts only for
// the checks (`measurementOf`) that measured it.
export const readsRoute = (state, route, measurement) => Boolean(state.routes?.includes(route) || derivedPage(state, route)?.checks.includes(measurement));

// Blockers are compared only in the cells (route x width x measurement) both
// imports measured. A cell the other import did not measure is not a change:
// a route outside its scope (a capture client that keeps routes the release
// folded away), a derived page the finding's check did not open, a parity cell
// it never scored or skipped for capture reference drift, or a cell one of its
// unmeasured findings covers. A defect in a cell only the later import
// measured existed unseen: it is newly measured, not a regression. Site-wide occurrences (no route) count wherever their check ran.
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
    if (state.routes && route != null && !readsRoute(state, route, measurement)) return false;
    if (measurement === 'visual_parity' && o.width != null && !scored.has(`${route}@${o.width}`)) return false;
    // Earlier evaluations did not publish a probe, so a listing blocker is
    // newly measured, not a regression against those passes.
    if (measurement === 'listing_new_post' && !state.coverage?.some(({ check, status }) => check === measurement && status === 'measured')) return false;
    return !gaps.some((gap) => gap.measurement === measurement && covers(gap, o));
  };
}
const inMeasured = (finding, measured, keep = true) => finding && { ...finding, occurrences: finding.occurrences.filter((o) => measured(finding, o) === keep) };
// Signatures this pass measured only in cells the previous pass did not: a
// merged fix whose blocker remains only there still cleared what was measured.
export const newlyMeasuredOnly = (progress) => (progress?.newly_measured || []).map((f) => f.signature)
  .filter((signature) => ![...(progress.regressed || []), ...(progress.unchanged || []), ...(progress.removed || [])].some((f) => f.signature === signature && f.after > 0));
// Signatures this pass measured improved, in cells both passes measured, by the
// rule acceptance uses: `removed` also lists smaller reductions.
export const improvedSignatures = (progress) => (progress?.removed || []).filter(improvedEnough).map((f) => f.signature);
// One line per pass: occurrences removed, regressed and newly measured.
export const progressSummary = (progress) => {
  const sum = (list, value) => (list || []).reduce((n, f) => n + value(f), 0);
  return `-${sum(progress.removed, (f) => f.before - f.after)} removed, +${sum(progress.regressed, (f) => Math.max(0, f.delta))} regressed, +${sum(progress.newly_measured, (f) => f.count)} newly measured`;
};

export const sameView = (a, b) => a.profile === b.profile && a.state === b.state;
// The views (state/profile) of a cell both imports scored that the later
// import's reference no longer declares: dropped, not regressed. The cell must
// be verified and record what its reference declares (visual.mjs
// `declared_views`; an evaluation from before that record has none, so its
// missing scores stay regressions), and the reference must still declare the
// profile on the route at another width (`declared_elsewhere`), measured or not.
function droppedViews(was, now) {
  if (!was.verified || !now?.verified || !now.declared_views) return [];
  return was.scores.filter((score) => ![...now.scores, ...now.declared_views].some((view) => sameView(view, score))
    && now.declared_elsewhere?.includes(score.profile));
}
// The views of a cell both imports verified that got worse, each with what did:
// `lost` when the later import has no score for a view its reference did not
// drop, else the tiles, the classes that rose and the failures it added.
export function regressedViews(was, now) {
  const gone = droppedViews(was, now);
  return was.scores.filter((score) => !gone.includes(score)).flatMap((score) => {
    const view = { profile: score.profile, state: score.state };
    const next = now.scores.find((s) => sameView(s, score));
    if (!next) return [{ ...view, lost: true }];
    const { worse, ...change } = scoreChange(score, next);
    return worse ? [{ ...view, ...change, failures: newFailures(score, next, change) }] : [];
  });
}
const cellKey = (cell) => `${cell.source_route ?? cell.route}@${cell.width}`;

// Replace only the scored findings; pending and structural capture findings
// have independent evidence and must survive a rebuild.
function rebuildParity(findings, cells) {
  if (!cells.length) return findings;
  const keys = new Set(cells.map(cellKey));
  const routes = new Map(findings.filter(scoredParity).flatMap((f) => f.occurrences.map((o) => [cellKey(o), o.route])));
  const kept = new Map(findings.map((f) => [f.signature, scoredParity(f) ? { ...f, occurrences: f.occurrences.filter((o) => !keys.has(cellKey(o))) } : f]));
  for (const cell of cells) {
    for (const { evidence, stage = 'materialization', check = 'visual_parity', ...report } of parityClassReports(cell.scores, cell.width)) {
      const signature = findingSignature(stage, check, report.owner_repo, report.subject);
      if (cell.parity_signatures && !cell.parity_signatures.includes(signature)) continue;
      const finding = kept.get(signature) ?? { signature, severity: 'blocker', stage, check, ...report, evidence, occurrences: [] };
      kept.set(signature, { ...finding, occurrences: [...finding.occurrences, { route: routes.get(cellKey(cell)) ?? cell.route, source_route: cell.route, width: cell.width, evidence }] });
    }
  }
  return [...kept.values()];
}

// A dropped view can change the subject of a cell's first divergence. Rebuild
// both owners from the remaining views rather than counting a fix or regression.
const withoutViews = (findings, cells) => rebuildParity(findings, cells.map(({ cell, views }) => ({
  ...cell, scores: cell.scores.filter((score) => !views.includes(score)),
})));

// An older evaluation or a failed probe can lack export evidence the other
// side already has. Compare using that same evidence, without changing either
// saved evaluation. Never substitute observations between known different
// exports (a capture-client gate re-exports the source on both sides).
export function alignParity(before, after) {
  const align = (state, against) => {
    const drifted = driftedCells(state, against);
    const scored = new Set(state.findings.filter(scoredParity).flatMap((f) => f.occurrences.map(cellKey)));
    const other = new Map((against.visual || []).map((cell) => [cellKey(cell), cell]));
    const changed = [];
    const visual = (state.visual || []).map((cell) => {
      const key = cellKey(cell), peer = other.get(key);
      if (!peer || drifted.has(key) || (!scored.has(key) && !cell.parity_signatures)
        || (cell.capture_identity && peer.capture_identity && cell.capture_identity !== peer.capture_identity)) return cell;
      const scores = cell.scores.map((score) => {
        if (score.capture_failures || !score.failures?.length) return score;
        const match = peer.scores.find((s) => sameView(s, score));
        return match?.capture_failures?.length && score.failures.some((failure) => fromCapture(failure, match.capture_failures))
          ? { ...score, capture_failures: match.capture_failures } : score;
      });
      if (scores.every((score, i) => score === cell.scores[i])) return cell;
      const rebuilt = { ...cell, scores };
      changed.push(rebuilt);
      return rebuilt;
    });
    return changed.length ? { ...state, visual, findings: rebuildParity(state.findings, changed) } : state;
  };
  return [align(before, after), align(after, before)];
}
// Whether a finding can no longer be shown fixed at an occurrence, because the
// view it came from is gone: `was` and `now` are the cell before and after.
// 'lost': only views without a score now showed it. 'unknown': a view is gone
// and the evidence does not say which view the finding came from. Null when a
// view still scored showed it, so its absence there is proof.
export function viewLoss(finding, o, was, now) {
  if (measurementOf(finding) !== 'visual_parity' || !was || !now?.verified) return null;
  const scored = (view) => now.scores.some((score) => (view.state === undefined ? score.profile === view.profile : sameView(score, view)));
  if ([...was.scores, ...(was.pending || []).filter((p) => p.profile)].every(scored)) return null;
  const { first_divergence: first, failures, profiles } = o.evidence || {};
  // A divergence finding is named by its first region alone.
  const shown = first ? [first.failure] : failures;
  const scores = scoredParity(finding) ? parityScores(was.scores, finding.stage === 'capture') : was.scores;
  const from = shown ? scores.filter((score) => (score.failures || []).some((failure) => shown.includes(failure)))
    : (profiles || []).map((p) => ({ profile: p?.profile ?? p })).filter(({ profile }) => typeof profile === 'string');
  if (!from.length) return 'unknown';
  return from.some(scored) ? null : 'lost';
}

// Cells whose source some view of the earlier import could not show
// (capture_source_unready) and the later one verified, with no view scored in
// both getting worse. A parity defect first seen there comes from a view nobody
// could compare before: newly measured, not a regression.
function revealedCells(before, after) {
  const unready = new Set(before.findings.filter((f) => f.check === 'capture_source_unready').flatMap((f) => f.occurrences.map((o) => `${o.source_route ?? o.route}@${o.width}`)));
  const current = new Map((after.visual || []).map((v) => [`${v.route}@${v.width}`, v]));
  return new Set((before.visual || []).filter((v) => !v.verified).map((v) => [`${v.route}@${v.width}`, v]).filter(([key, v]) => {
    const next = current.get(key);
    return unready.has(key) && next?.verified && v.scores.every((score) => {
      const n = next.scores.find((s) => sameView(s, score));
      return n && !visualScoreRegressed(score, n);
    });
  }).map(([key]) => key));
}
// A cell whose capture reference and export disagree (checks.mjs
// referenceDrift) measures the copy against a page it was never given: its
// scores cannot show a regression. The drift stays a tracked blocker.
const driftedCells = (before, after) => new Set([...before.findings, ...after.findings].filter((f) => f.check === 'capture_reference_drift').flatMap((f) => f.occurrences.map((o) => `${o.route}@${o.width}`)));
function droppedCells(before, after) {
  const drifted = driftedCells(before, after);
  const current = new Map((after.visual || []).map((v) => [`${v.route}@${v.width}`, v]));
  return (before.visual || []).filter((v) => !drifted.has(`${v.route}@${v.width}`))
    .map((cell) => ({ cell, views: droppedViews(cell, current.get(`${cell.route}@${cell.width}`)) })).filter(({ views }) => views.length);
}
// The earlier findings without what only views the later import dropped showed.
export function comparableFindings(before, after) {
  const [base, candidate] = alignParity(before, after);
  return withoutViews(base.findings, droppedCells(base, candidate));
}

// A surviving lower band can become the first divergence when an earlier
// one clears. Credit its count to the comparison baseline only if that band
// was already visible at the same coordinates in each matching scored view.
// The finding still describes the current page and per-view regressions are
// checked independently over the full score, not just the first band.
function previouslyLowerBand(was, now, evidence, capture) {
  if (!was?.verified || !now?.verified) return false;
  const before = parityScores(was.scores, capture), after = parityScores(now.scores, capture);
  const prior = classReports(before, was.width).find((report) => report.evidence.first_divergence)?.evidence;
  if (!prior || prior.count === prior.failures.length || prior.first_divergence.subject === evidence.first_divergence.subject) return false;
  const previousBand = new Set(firstPixelBand(prior.failures, was.width, before));
  const previousTail = new Set(prior.failures.filter((failure) => !previousBand.has(failure)));
  const band = firstPixelBand(evidence.failures, now.width, after);
  return band.every((failure) => previousTail.has(failure) && after.every((score) => !score.failures.includes(failure)
    || before.some((old) => sameView(old, score) && old.failures.includes(failure))));
}

export function compareImports(before, after, signature, cells) {
  [before, after] = alignParity(before, after);
  const blockers = { removed: [], regressed: [], unchanged: [], newly_measured: [] };
  const previous = new Map((before.visual || []).map((v) => [`${v.route}@${v.width}`, v]));
  const current = new Map((after.visual || []).map((v) => [`${v.route}@${v.width}`, v]));
  const drifted = driftedCells(before, after), dropped = droppedCells(before, after);
  const a = new Map(withoutViews(before.findings, dropped).filter((f) => f.severity === 'blocker').map((f) => [f.signature, f]));
  const b = new Map(after.findings.filter((f) => f.severity === 'blocker').map((f) => [f.signature, f]));
  const revealed = revealedCells(before, after);
  const measuredBefore = measuredIn(before), nowMeasured = measuredIn(after);
  const wasMeasured = (finding, o) => measuredBefore(finding, o) && !(scoredParity(finding)
    && revealed.has(`${o.source_route ?? o.route}@${o.width}`) && !a.get(finding.signature)?.occurrences.some((was) => was.width === o.width && (was.source_route ?? was.route) === (o.source_route ?? o.route)));
  for (const key of new Set([...a.keys(), ...b.keys()])) {
    const seenBefore = inMeasured(a.get(key), nowMeasured), seenAfter = inMeasured(b.get(key), wasMeasured);
    const carried = seenAfter && scoredParity(seenAfter) ? seenAfter.occurrences.filter((o) => {
      const cellKey = `${o.source_route ?? o.route}@${o.width}`;
      return o.evidence?.first_divergence && !drifted.has(cellKey) && !seenBefore?.occurrences.some((old) => overlaps(old, o))
        && previouslyLowerBand(previous.get(cellKey), current.get(cellKey), o.evidence, seenAfter.stage === 'capture');
    }) : [];
    const was = occurrences(seenBefore) + occurrences({ occurrences: carried }), now = occurrences(seenAfter);
    const wasExcess = excess(seenBefore), nowExcess = excess(seenAfter);
    const moved = change(was, now, wasExcess, nowExcess);
    blockers[moved < 0 ? 'removed' : moved > 0 ? 'regressed' : 'unchanged'].push({ signature: key, before: was, after: now, delta: now - was, ...(wasExcess || nowExcess ? { excess: { before: wasExcess, after: nowExcess } } : {}) });
    const unseen = occurrences(inMeasured(b.get(key), wasMeasured, false));
    if (unseen) blockers.newly_measured.push({ signature: key, count: unseen });
  }
  const regressions = [], unmeasured = [], newlyMeasured = [];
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
    if (regressedViews(v, next).length) regressions.push(key);
  }
  const { own, improved } = ownChange(a.get(signature), b.get(signature), cells);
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
  const pass = Boolean(signature && improved && !unchecked.length && !worse.length && !regressions.length && measured && after.visual?.length);
  return { pass, own, blockers, warnings, visual_regressions: [...new Set(regressions)], visual_unmeasured: unmeasured, visual_measured: newlyMeasured,
    visual_dropped: dropped.flatMap(({ cell, views }) => views.map(({ profile, state }) => ({ route: cell.route, width: cell.width, profile, state }))) };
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
