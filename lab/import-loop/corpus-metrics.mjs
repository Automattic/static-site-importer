// Structure and weight of an imported corpus site, and the noise floor over
// repeated replays.
//
// Structure is WordPress's own count (structure.php: parse_blocks over
// published pages, templates and template parts). Weight is the theme CSS
// each captured route loads (quality.mjs themeSheets), its largest route and
// the sum over routes, and the heaviest route's page bytes and requests
// (performance.mjs routeWeight). Import time is the import receipt's wall time
// per page (performance.mjs importTime).
import { execFile } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { themeSheets } from './quality.mjs';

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
  for (const [, open, body] of html.matchAll(/<style\b([^>]*)>([\s\S]*?)<\/style>/gi)) sheets.push({ id: attr(open, 'id') || '', bytes: Buffer.byteLength(body) });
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
  // measured it. Import time varies between replays: their median.
  const measured = runs.find((r) => r.metrics);
  const times = runs.map((r) => r.metrics?.import).filter(Boolean).sort((a, b) => a.ms_per_page - b.ms_per_page);
  const wall = times[Math.floor((times.length - 1) / 2)];
  const cpuTimes = times.filter(hasImportCpu).sort((a, b) => a.cpu_ms_per_page - b.cpu_ms_per_page);
  const cpu = cpuTimes.length === runs.length ? cpuTimes[Math.floor((cpuTimes.length - 1) / 2)] : null;
  const importTime = wall && { ...wall, cpu_ms: cpu?.cpu_ms, cpu_ms_per_page: cpu?.cpu_ms_per_page };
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
export const METRIC_KEYS = [
  ['groups', (m) => m?.groups], ['single_child_groups', (m) => m?.single_child_groups], ['max_depth', (m) => m?.max_depth],
  ['css_max_route_bytes', (m) => m?.css?.max_route_bytes], ['css_total_bytes', (m) => m?.css?.total_bytes],
  ['page_bytes_max_route', (m) => m?.page?.max_route_bytes], ['page_requests_max_route', (m) => m?.page?.max_route_requests],
  ['import_ms_per_page', (m) => m?.import?.ms_per_page],
  ['import_cpu_ms_per_page', (m) => hasImportCpu(m?.import) ? m.import.cpu_ms_per_page : null],
];
// The performance metrics a head may not worsen, each with its noise floor:
// the share of growth replays of one import show without any change (page
// bytes vary with nonces; a request is a request; CPU time is less sensitive
// to shared-runner load than wall time, which is reported but not gated).
export const METRIC_NOISE = { page_bytes_max_route: 0.02, page_requests_max_route: 0, import_cpu_ms_per_page: 0.1 };
const hasImportCpu = (time) => Number.isFinite(time?.cpu_ms_per_page) && time.cpu_ms_per_page > 0;
export function metricUnmeasured(before, after) {
  const missing = [!hasImportCpu(before?.import) && 'baseline', !hasImportCpu(after?.import) && 'head'].filter(Boolean);
  return missing.length ? [`import_cpu_ms_per_page: missing ${missing.join(' and ')} measurement`] : [];
}
// The gated metrics a head worsened beyond their noise floor, as regression
// keys a replay lists beside its regressed cells (corpus-check.mjs rechecks both).
export function metricRegressions(before, after) {
  return METRIC_KEYS.filter(([key, get]) => key in METRIC_NOISE && get(before) != null && get(after) != null && get(after) > get(before) * (1 + METRIC_NOISE[key])).map(([key]) => key);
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
const SHORT = { groups: 'groups', single_child_groups: '1-child', max_depth: 'depth', css_max_route_bytes: 'css max', css_total_bytes: 'css', page_bytes_max_route: 'page max', page_requests_max_route: 'requests max', import_ms_per_page: 'ms/page', import_cpu_ms_per_page: 'CPU ms/page' };
export const metricSummary = (changes) => changes.map(({ site, changes: c }) => `${site} ${Object.entries(c).map(([k, [a, b]]) => `${SHORT[k]} ${a}→${b}`).join(' ')}`).join('; ');
