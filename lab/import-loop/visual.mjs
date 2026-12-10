// Shared frozen-capture compare contract for the loop and corpus.
import fs from 'node:fs';
import path from 'node:path';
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
    command: ['--yes', `--package=${packageName}`, client.executable, 'compare', capture, '--candidate', candidate],
    reportPath: path.join(capture, 'compare', 'materialization', 'report.json'),
    timeoutMs: Math.min(COMPARE_MAX_MS, Math.max(COMPARE_MIN_MS, compareCells(capture) * COMPARE_MS_PER_CELL)),
  };
}
// A pending profile names why compare could not score it. These reasons are
// structural: the frozen source never observed the cell or did not reproduce
// it, or the import does not publish the route. Each is its own finding.
export const SOURCE_UNOBSERVED = /\bSource observation missing or ambiguous\b/;
export const SOURCE_UNREADY = /\bSource evidence unready\b/;
export const ROUTE_NOT_FOUND = /\bHTTP 404\b/;
const STRUCTURAL_PENDING = [SOURCE_UNOBSERVED, SOURCE_UNREADY, ROUTE_NOT_FOUND];
// Any other pending reason is this compare run failing to render the cell (a
// browser `evaluate timeout after 5000ms` on one profile while the route's
// other widths scored, SSI#3536): the run, not the cell, failed. Compare those
// cells again, scoped to them, before reporting the cell unmeasured.
export const COMPARE_RETRIES = 2;
export const COMPARE_RETRY_MIN_MS = 10 * 60_000;
const cellKey = (route, width, url) => `${new URL(route, url).pathname}@${width}`;
export function transientCells(parity, url) {
  const cells = new Map();
  for (const p of parity?.pending || []) {
    if (STRUCTURAL_PENDING.some((pattern) => pattern.test(String(p.reason || '')))) continue;
    const route = new URL(p.route, url).pathname;
    cells.set(cellKey(route, p.viewport, url), { route, width: p.viewport });
  }
  return [...cells.values()];
}
// The retry's scores and pending replace the first run's for the retried
// cells only; a cell the retry returned nothing for keeps the first run's.
export function mergeRetry(parity, retry, cells, url) {
  const keyOf = (s) => cellKey(s.route, s.viewport, url);
  const answered = new Set([...(retry?.scores || []), ...(retry?.pending || [])].map(keyOf)
    .filter((key) => cells.some((c) => cellKey(c.route, c.width, url) === key)));
  const pick = (list, fresh) => [...(list || []).filter((s) => !answered.has(keyOf(s))), ...(fresh || []).filter((s) => answered.has(keyOf(s)))];
  return { ...parity, scores: pick(parity.scores, retry?.scores), pending: pick(parity.pending, retry?.pending) };
}
// rerun(cells, attempt) compares just those cells and returns compareResult's
// { parity } or { failure }. Each attempt is recorded; a cell still pending
// after the last stays pending (and unmeasured), never dropped.
export function retryTransientCells(parity, url, rerun, attempts = COMPARE_RETRIES) {
  const retries = [];
  for (let attempt = 1; parity && attempt <= attempts; attempt += 1) {
    const cells = transientCells(parity, url);
    if (!cells.length) break;
    const result = rerun(cells, attempt);
    retries.push({ attempt, cells, ...(result.failure ? { failure: result.failure } : {}) });
    if (result.failure) break;
    parity = mergeRetry(parity, result.parity, cells, url);
  }
  return { parity, retries };
}
export function visualCells(capture, routes, parity, url) {
  // A capture without a frozen reference (deferred and never frozen) measured
  // no cell: each stays a blocker cell marked reference_missing.
  const file = path.join(capture, 'fidelity-reference.json');
  const reference = fs.existsSync(file) ? JSON.parse(fs.readFileSync(file, 'utf8')) : null;
  const sampled = reference?.scope?.referenceSample === undefined ? null : new Set((reference.entries || []).map(e => e.route));
  const cells = [], unsampled = [];
  for (const route of routes) for (const width of WIDTHS) {
    const matches = s => new URL(s.route, url).pathname === route && s.viewport === width;
    const scores = (parity?.scores || []).filter(matches);
    const pending = (parity?.pending || []).filter(matches);
    const cell = { route, width, scores, pending, verified: scores.length > 0 && pending.length === 0, ...(reference ? {} : { reference_missing: true }) };
    if (sampled && !sampled.has(route) && !scores.length && !pending.length) unsampled.push(cell);
    else cells.push(cell);
  }
  return { cells, unsampled, reference };
}
