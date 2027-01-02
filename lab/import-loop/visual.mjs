// Shared frozen-capture compare contract for the loop and corpus.
import fs from 'node:fs';
import path from 'node:path';
import { clientCommand, forCapture } from './playwright.mjs';
import { receiptRoute } from './site-metadata.mjs';
import { sourceObservationsFor } from './source-observations.mjs';
import { withoutBaselineFocusPixels } from './focus-pixel-evidence.mjs';
export const WIDTHS = [390, 768, 1440];
// Compare renders every frozen reference cell (route × device document ×
// width) twice, frozen source and candidate, in a browser: its wall time grows
// with the cells, so its budget does too. COMPARE_MS_PER_CELL is twice the
// measured rate (12.1 s per cell: 504 cells in 101.6 min, data-liberation
// 0.42.4 on one many-route site); a small capture keeps the 30-minute floor,
// and the cap keeps compare inside loop.json's evaluate step timeout.
export const COMPARE_MIN_MS = 30 * 60_000;
export const COMPARE_MAX_MS = 3 * 3600_000;
export const COMPARE_MS_PER_CELL = 24_000;
export function compareCells(capture) {
  const file = path.join(capture, 'fidelity-reference.json');
  const reference = fs.existsSync(file) ? JSON.parse(fs.readFileSync(file, 'utf8')) : null;
  return reference?.scope?.cells?.length || reference?.entries?.length || 0;
}
export function compareInvocation(capture, candidate, entry) {
  const observations = sourceObservationsFor(entry);
  return {
    command: forCapture(capture, clientCommand(entry, 'compare', capture, '--candidate', candidate, ...(observations ? ['--source-observations', observations] : []))),
    reportPath: path.join(capture, 'compare', 'materialization', 'report.json'),
    timeoutMs: Math.min(COMPARE_MAX_MS, Math.max(COMPARE_MIN_MS, compareCells(capture) * COMPARE_MS_PER_CELL)),
  };
}
// The route × width cells a frozen reference holds: its observation entries
// (`route`, `viewport`) and its declared scope cells (`sourceUrl`,
// `viewport`), keyed by path without a trailing slash. A reference that
// declares neither is not read as holding nothing.
const frozenKey = (route, url) => new URL(route, url).pathname.replace(/(.)\/$/, '$1');
export function frozenCells(reference, url) {
  const entries = (reference?.entries || []).filter(e => e?.route && e.viewport != null).map(e => [e.route, e.viewport]);
  const scoped = (reference?.scope?.cells || []).filter(c => c?.sourceUrl && c.viewport != null).map(c => [c.sourceUrl, c.viewport]);
  if (!entries.length && !scoped.length) return null;
  return new Set([...entries, ...scoped].map(([route, viewport]) => `${frozenKey(route, url)}@${viewport}`));
}
// Compare's reason for a source cell without exactly one frozen observation.
export const SOURCE_UNOBSERVED = /\bSource observation missing or ambiguous\b/;
// The profiles compare reports unobserved at one route and width that the
// reference holds no entry for: the capture lost that device document (its
// receipt's `route_profile_uncaptured` diagnostic says why). A profile with an
// entry, or a pending item naming no profile, stays unexplained.
function unfrozenProfiles(reference, diagnostics, pending, route, width, url) {
  const entries = reference?.entries || [];
  if (!entries.length) return [];
  const key = frozenKey(route, url);
  const held = entries.filter(e => e?.route && e.viewport === width && frozenKey(e.route, url) === key);
  const lost = pending.filter(p => p.profile && SOURCE_UNOBSERVED.test(String(p.reason || ''))
    && !held.some(e => (e.profile ?? p.profile) === p.profile && (e.state ?? p.state) === p.state));
  return [...new Set(lost.map(p => p.profile))].map(profile => {
    const why = diagnostics.find(d => d.code === 'route_profile_uncaptured' && d.profile === profile && d.url && frozenKey(d.url, url) === key);
    return { profile, capture_reason: why?.reason ?? null };
  });
}
// What the reference declares for a route: the views (profile and state) at one
// width, and the profiles at any other width, whether or not this evaluation
// measures it. Both read its scope cells and its entries. A scope cell names
// only a source URL, whose path is not the route when the source lives under a
// subdirectory, so its entries map it. Null when the reference does not say: a
// declaration at that width names no profile or state, or compare scored a view
// that is not declared.
function declaredViews(reference, scores, route, width, url) {
  const entries = (reference?.entries || []).filter(e => e?.route);
  const routes = new Map(entries.filter(e => e.sourceUrl).map(e => [e.sourceUrl, e.route]));
  const scoped = (reference?.scope?.cells || []).filter(c => c?.sourceUrl).map(c => ({ ...c, route: routes.get(c.sourceUrl) ?? c.sourceUrl }));
  const onRoute = [...entries, ...scoped].filter(c => frozenKey(c.route, url) === frozenKey(route, url));
  const views = onRoute.filter(c => c.viewport === width).map(({ profile, state }) => ({ profile, state }));
  if (!views.length || views.some(v => !v.profile || !v.state) || scores.some(s => !views.some(v => v.profile === s.profile && v.state === s.state))) return null;
  return {
    declared_views: [...new Map(views.map(v => [`${v.profile}/${v.state}`, v])).values()],
    declared_elsewhere: [...new Set(onRoute.filter(c => c.viewport != null && c.viewport !== width && c.profile).map(c => c.profile))],
  };
}
export function visualCells(capture, routes, parity, url) {
  // A capture without a frozen reference (deferred and never frozen) measured
  // no cell: each stays a blocker cell marked reference_missing.
  const file = path.join(capture, 'fidelity-reference.json');
  const reference = fs.existsSync(file) ? JSON.parse(fs.readFileSync(file, 'utf8')) : null;
  const sampled = reference?.scope?.referenceSample === undefined ? null : new Set((reference.entries || []).map(e => e.route));
  const frozen = frozenCells(reference, url);
  const receipt = path.join(capture, 'capture-receipt.json');
  const { discoveryDiagnostics: diagnostics = [], routes: held = [] } = fs.existsSync(receipt) ? JSON.parse(fs.readFileSync(receipt, 'utf8')) : {};
  // A members-only page is captured as the site's shell with an owner note
  // (DLA access-gate.ts). The source never shows that page, so its reference
  // is no evidence for the import and DLA's own live check skips it too.
  const gated = new Set(held.filter(r => r.accessGate && r.path).map(r => receiptRoute(r.path)));
  const cells = [], unsampled = [];
  for (const route of routes) if (!gated.has(route)) for (const width of WIDTHS) {
    const sameRoute = item => new URL(item.route, url).pathname === route;
    const scores = (parity?.scores || []).filter(s => s.viewport === width && sameRoute(s))
      .map(s => withoutBaselineFocusPixels(capture, s));
    // Compare can group a pending diagnostic across widths for the same
    // route, profile and state. Its viewport is only the first affected width.
    const pending = (parity?.pending || []).filter(p =>
      (Array.isArray(p.affectedViewports) ? p.affectedViewports.includes(width) : p.viewport === width) && sameRoute(p));
    const cell = { route, width, scores, pending, verified: scores.length > 0 && pending.length === 0, ...(reference ? {} : { reference_missing: true }) };
    // A route the frozen reference holds no cell for at this width (the
    // capture held the page but froze no observation of it) gives compare
    // nothing to score: the cell records that structural reason.
    if (frozen && !scores.length && !pending.length && !frozen.has(`${frozenKey(route, url)}@${width}`)) cell.reference_unscoped = true;
    Object.assign(cell, declaredViews(reference, scores, route, width, url));
    const unfrozen = unfrozenProfiles(reference, diagnostics, pending, route, width, url);
    if (unfrozen.length) cell.unfrozen_profiles = unfrozen;
    if (sampled && !sampled.has(route) && !scores.length && !pending.length) unsampled.push(cell);
    else cells.push(cell);
  }
  return { cells, unsampled, gated: routes.filter(r => gated.has(r)), reference };
}
