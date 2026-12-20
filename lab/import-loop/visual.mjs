// Shared frozen-capture compare contract for the loop and corpus.
import fs from 'node:fs';
import path from 'node:path';
import { clientCommand } from './playwright.mjs';
export const WIDTHS = [390, 768, 1440];
const client = JSON.parse(fs.readFileSync(new URL('./compare-client.json', import.meta.url), 'utf8'));
// Compare renders every frozen reference cell (route × device document ×
// width) twice, frozen source and candidate, in a browser: its wall time grows
// with the cells, so its budget does too. COMPARE_MS_PER_CELL is twice the
// measured rate (12.1 s per cell: 504 cells in 101.6 min, data-liberation
// 0.42.4 on www.eddlaplace.com); a small capture keeps the 30-minute floor,
// and the cap keeps compare inside loop.json's evaluate step timeout.
export const COMPARE_MIN_MS = 30 * 60_000;
export const COMPARE_MAX_MS = 3 * 3600_000;
export const COMPARE_MS_PER_CELL = 24_000;
export function compareCells(capture) {
  const file = path.join(capture, 'fidelity-reference.json');
  const reference = fs.existsSync(file) ? JSON.parse(fs.readFileSync(file, 'utf8')) : null;
  return reference?.scope?.cells?.length || reference?.entries?.length || 0;
}
export function compareInvocation(capture, candidate, packageName) {
  return {
    command: clientCommand(packageName, client.executable, 'compare', capture, '--candidate', candidate),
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
export function visualCells(capture, routes, parity, url) {
  // A capture without a frozen reference (deferred and never frozen) measured
  // no cell: each stays a blocker cell marked reference_missing.
  const file = path.join(capture, 'fidelity-reference.json');
  const reference = fs.existsSync(file) ? JSON.parse(fs.readFileSync(file, 'utf8')) : null;
  const sampled = reference?.scope?.referenceSample === undefined ? null : new Set((reference.entries || []).map(e => e.route));
  const frozen = frozenCells(reference, url);
  const cells = [], unsampled = [];
  for (const route of routes) for (const width of WIDTHS) {
    const sameRoute = item => new URL(item.route, url).pathname === route;
    const scores = (parity?.scores || []).filter(s => s.viewport === width && sameRoute(s));
    // Compare can group a pending diagnostic across widths for the same
    // route, profile and state. Its viewport is only the first affected width.
    const pending = (parity?.pending || []).filter(p =>
      (Array.isArray(p.affectedViewports) ? p.affectedViewports.includes(width) : p.viewport === width) && sameRoute(p));
    const cell = { route, width, scores, pending, verified: scores.length > 0 && pending.length === 0, ...(reference ? {} : { reference_missing: true }) };
    // A route the frozen reference holds no cell for at this width (the
    // capture held the page but froze no observation of it) gives compare
    // nothing to score: the cell records that structural reason.
    if (frozen && !scores.length && !pending.length && !frozen.has(`${frozenKey(route, url)}@${width}`)) cell.reference_unscoped = true;
    if (sampled && !sampled.has(route) && !scores.length && !pending.length) unsampled.push(cell);
    else cells.push(cell);
  }
  return { cells, unsampled, reference };
}
