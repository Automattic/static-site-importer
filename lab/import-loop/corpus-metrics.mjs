// Structure and weight of an imported corpus site, and the noise floor over
// repeated replays.
//
// Structure is WordPress's own count (structure.php: parse_blocks over
// stored pages, templates, template parts and patterns). Weight is the theme CSS
// each captured route loads (quality.mjs themeSheets), its largest route and
// the sum over routes, and the heaviest route's page bytes and requests
// (performance.mjs routeWeight). Import time is the import receipt's wall time
// per page (performance.mjs importTime); import speed is gated on the user-space
// instructions its PHP ran per page (studio.sh count), which load does not change.
import { execFile } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { inlinedSource, themeSheets } from './quality.mjs';

const here = path.dirname(fileURLToPath(import.meta.url));
export const STRUCTURE_PHP = path.join(here, 'structure.php');

// structure.php through wp eval-file on an imported site, with `wpCli` (the
// loop's `studio.sh wp`).
export function siteStructure(wpCli, site) {
  const [command, ...prefix] = wpCli.split(/\s+/);
  return new Promise((resolve, reject) => {
    execFile(command, [...prefix, `--path=${site}`, 'eval-file', STRUCTURE_PHP], { maxBuffer: 64 << 20, timeout: 10 * 60_000 }, (error, stdout, stderr) => {
      if (error) return reject(new Error(`structure.php: ${(stderr || error.message).trim().slice(-500)}`));
      try { resolve(JSON.parse(stdout.trim().split('\n').at(-1))); } catch { reject(new Error(`structure.php printed no JSON: ${stdout.trim().slice(-300)}`)); }
    });
  });
}

const attr = (tag, name) => {
  const m = tag.match(new RegExp(`\\s${name}\\s*=\\s*(?:"([^"]*)"|'([^']*)'|([^\\s>]+))`, 'i'));
  return m ? (m[1] ?? m[2] ?? m[3]).replace(/&amp;/g, '&').replace(/&#0?38;/g, '&') : null;
};

// The stylesheets a rendered page loads: linked (`{ href }`) and inline (`{ id, bytes }`).
export function pageSheets(html, base) {
  const sheets = [];
  for (const [tag] of html.matchAll(/<link\b[^>]*>/gi)) {
    const rel = (attr(tag, 'rel') || '').toLowerCase().split(/\s+/);
    const href = attr(tag, 'href');
    if (rel.includes('stylesheet') && href) sheets.push({ href: new URL(href, base).href });
  }
  for (const [, open, body] of html.matchAll(/<style\b([^>]*)>([\s\S]*?)<\/style>/gi)) sheets.push({ id: attr(open, 'id') || '', ...inlinedSource(body, base), bytes: Buffer.byteLength(body) });
  return sheets;
}

const fetchText = async (url) => {
  const response = await fetch(url, { redirect: 'follow', signal: AbortSignal.timeout(60_000) });
  return response.ok ? response.text() : null;
};

// Theme CSS bytes per route of the served site: the largest route and the total over routes.
// A route the site does not serve is null, and left out of both.
export async function routeCss(url, routes, get = fetchText) {
  const files = new Map();
  const bytesOf = async (href) => {
    const key = href.replace(/[?#].*$/, '');
    if (!files.has(key)) files.set(key, get(href).then((text) => (text == null ? 0 : Buffer.byteLength(text))));
    return files.get(key);
  };
  const perRoute = {};
  for (const route of routes) {
    const html = await get(new URL(route, url).href);
    if (html == null) { perRoute[route] = null; continue; }
    const sheets = await Promise.all(pageSheets(html, url).map(async (s) => (s.href ? { ...s, bytes: await bytesOf(s.href) } : s)));
    perRoute[route] = themeSheets(sheets).reduce((n, s) => n + s.bytes, 0);
  }
  const measured = Object.entries(perRoute).filter(([, b]) => b != null);
  const [maxRoute, maxBytes] = measured.reduce((best, entry) => (entry[1] > best[1] ? entry : best), [null, null]);
  return { max_route: maxRoute, max_route_bytes: maxBytes, total_bytes: measured.length ? measured.reduce((n, [, b]) => n + b, 0) : null, routes: perRoute };
}

const cellKey = (c) => `${c.route}@${c.width}`;

// The noise floor: replays of one site merged into one result. A cell passes
// only when every replay measured it and passed it; a measured cell the
// replays disagree on is flaky, counted rather than read as a change.
export function mergeRuns(runs) {
  if (runs.length === 1) return { ...runs[0], replays: 1, flaky_cells: 0 };
  const [first] = runs;
  const byKey = runs.map((r) => new Map(r.cells.map((c) => [cellKey(c), c])));
  let flaky = 0;
  const cells = first.cells.map((cell) => {
    const all = byKey.map((m) => m.get(cellKey(cell)));
    const verified = all.every((c) => c?.verified);
    const passes = all.map((c) => Boolean(c?.pass));
    const disagree = verified && passes.some((p) => p !== passes[0]);
    if (disagree) flaky++;
    return { ...cell, verified, pass: verified && passes.every(Boolean), ...(disagree ? { flaky: true } : {}) };
  });
  // Structure is read from the import, not the screenshots: any replay that
  // measured it. Import time and instructions vary between replays: the median
  // of each, and of CPU and instructions only when every replay has them.
  const measured = runs.find((r) => r.metrics);
  const times = runs.map((r) => r.metrics?.import).filter(Boolean).sort((a, b) => a.ms_per_page - b.ms_per_page);
  const wall = times[Math.floor((times.length - 1) / 2)];
  const medianOf = (perPage, ...fields) => {
    const all = times.filter((t) => t[perPage] > 0).sort((a, b) => a[perPage] - b[perPage]);
    const median = all.length === runs.length ? all[Math.floor((all.length - 1) / 2)] : null;
    return Object.fromEntries([perPage, ...fields].map((field) => [field, median?.[field]]));
  };
  const importTime = wall && { ...wall, ...medianOf('cpu_ms_per_page', 'cpu_ms'), ...medianOf('instructions_per_page', 'instructions', 'php'), instructions_unmeasured: times.find((t) => t.instructions_unmeasured)?.instructions_unmeasured };
  return {
    ...first,
    cells,
    metrics: measured ? { ...measured.metrics, ...(importTime ? { import: importTime } : {}) } : null,
    metrics_error: measured ? undefined : first.metrics_error,
    unmeasured: [...new Set(runs.flatMap((r) => r.unmeasured || []))],
    seconds: runs.reduce((n, r) => n + (r.seconds || 0), 0),
    replays: runs.length,
    flaky_cells: flaky,
  };
}

// A head's structure and weight against its baseline, per changed site:
// `{ site, changes: { single_child_groups: [576, 540], ... } }`.
const SETTINGS = ['textColor', 'backgroundColor', 'gradient', 'borderColor', 'fontSize', 'fontFamily'];
const SETTING_KEYS = ['palette', 'custom'].flatMap((kind) =>
  SETTINGS.map((name) => [`${kind}_${name}`, (m) => m?.[kind]?.[name]]));
const settingLoss = (a, b) => a != null && b != null && a - b >= 3 && (a - b) * 20 > a;
export function settingRegressions(before, after) {
  const losses = [];
  for (const name of SETTINGS) {
    const a = before?.palette?.[name], b = after?.palette?.[name];
    const c = before?.custom?.[name], d = after?.custom?.[name];
    if (settingLoss(a, b)) losses.push(`palette_${name}`);
    if ([a, b, c, d].every(Number.isFinite) && c > d && settingLoss(a + c, b + d)) losses.push(`custom_${name}`);
  }
  return losses;
}
export const METRIC_KEYS = [
  ['groups', (m) => m?.groups], ['single_child_groups', (m) => m?.single_child_groups], ['max_depth', (m) => m?.max_depth],
  ['css_max_route_bytes', (m) => m?.css?.max_route_bytes], ['css_total_bytes', (m) => m?.css?.total_bytes],
  ['page_bytes_max_route', (m) => m?.page?.max_route_bytes], ['page_requests_max_route', (m) => m?.page?.max_route_requests],
  ['import_ms_per_page', (m) => m?.import?.ms_per_page],
  ['import_cpu_ms_per_page', (m) => m?.import?.cpu_ms_per_page], ['import_instructions_per_page', (m) => m?.import?.instructions_per_page],
  ...SETTING_KEYS,
];
export const INSTRUCTIONS_CELL = 'import_instructions_per_page';
// The performance metrics a head may not worsen, each with its noise floor:
// the share of growth replays of one import show without any change (page
// bytes vary with nonces; a request is a request; identical imports of seven sites
// differed by at most 1.7% in instructions, a one-off cost some runs have).
// Wall and CPU time depend on the machine's load: reported, not gated.
export const METRIC_NOISE = { page_bytes_max_route: 0.02, page_requests_max_route: 0, [INSTRUCTIONS_CELL]: 0.02 };
const worsened = (key, before, after) => after > before * (1 + METRIC_NOISE[key]);
// Whether a baseline's instruction count was made by `php`, the build a replay
// just counted with: another build runs other instructions for the same code.
// A replay that counted nothing names no build and matches any baseline.
export const phpMatches = (expected, php) => !php || expected?.metrics?.import?.php === php;
// Whether two imports' instruction counts (performance.mjs siteImportTime) show
// that the later one did no more work: both counted, with one PHP build, and the
// later within the noise floor. Whatever time it took longer is the host's load.
export const didNoMoreWork = (before, after) => Boolean(before?.instructions > 0 && after?.instructions > 0 && after.php
  && phpMatches({ metrics: { import: before } }, after.php) && !worsened(INSTRUCTIONS_CELL, before.instructions, after.instructions));
// Why each given side ({ baseline?, head? }) has no import speed to compare.
export function metricUnmeasured(sides) {
  return Object.entries(sides).filter(([, metrics]) => !(metrics?.import?.instructions_per_page > 0))
    .map(([side, metrics]) => `${INSTRUCTIONS_CELL}: no ${side} measurement: ${metrics?.import?.instructions_unmeasured || 'the import recorded no instruction count'}`);
}
// The gated metrics a head worsened beyond their noise floor, as regression
// keys a replay lists beside its regressed cells (corpus-check.mjs rechecks both).
export function metricRegressions(before, after) {
  const losses = METRIC_KEYS.filter(([key, get]) => key in METRIC_NOISE && get(before) != null && get(after) != null && worsened(key, get(before), get(after))).map(([key]) => key);
  return [...losses, ...settingRegressions(before, after)];
}
export function metricChanges(sites) {
  const out = [];
  for (const { site, before, after } of sites) {
    if (!before || !after) continue;
    const changes = {};
    // A gated metric that moved within its noise floor did not change.
    for (const [key, get] of METRIC_KEYS) if (get(before) != null && get(after) != null && Math.abs(get(after) - get(before)) > get(before) * (METRIC_NOISE[key] ?? 0)) changes[key] = [get(before), get(after)];
    if (Object.keys(changes).length) out.push({ site, changes });
  }
  return out;
}
const SHORT = { groups: 'groups', single_child_groups: '1-child', max_depth: 'depth', css_max_route_bytes: 'css max', css_total_bytes: 'css', page_bytes_max_route: 'page max', page_requests_max_route: 'requests max', import_ms_per_page: 'ms/page', import_cpu_ms_per_page: 'CPU ms/page', import_instructions_per_page: 'instructions/page' };
export const metricSummary = (changes) => changes.map(({ site, changes: c }) => `${site} ${Object.entries(c).map(([k, [a, b]]) => `${SHORT[k] ?? k} ${a}→${b}`).join(' ')}`).join('; ');
