// Performance, measured the way quality is: what an imported page weighs
// against the captured source page it came from (page_weight, per route), and
// what the import cost per page (import_time, per site).
//
// Page weight counts the bytes and requests a page's document, stylesheets,
// scripts, images and fonts take, read the same static way on both sides: the
// served import over HTTP, the source from the frozen capture, never the live
// source site. Bytes are response bodies as served, before transfer encoding.
import fs from 'node:fs';
import path from 'node:path';
import { routeDocument } from './lib.mjs';
import { QUALITY } from './quality.mjs';
import { themeCssProvenance } from './source-css.mjs';

export const TYPES = ['document', 'css', 'js', 'image', 'font'];
const CAPTURE = 'https://capture.invalid';
const JS_TYPES = /^(|module|(text|application)\/(java|ecma)script)$/i;

const attr = (tag, name) => {
  const m = tag.match(new RegExp(`\\s${name}\\s*=\\s*(?:"([^"]*)"|'([^']*)'|([^\\s>]+))`, 'i'));
  return m ? (m[1] ?? m[2] ?? m[3]).replace(/&amp;/g, '&').replace(/&#0?38;/g, '&') : null;
};
const resolve = (href, base) => {
  if (!href || /^(data|blob|javascript):/i.test(href.trim())) return null;
  try { const url = new URL(href.trim(), base); url.hash = ''; return url.href; } catch { return null; }
};
// The first url() of each @font-face src: the face a browser fetches.
const cssFonts = (css, base) => [...css.matchAll(/@font-face\s*\{[^}]*?\bsrc\s*:[^;}]*?url\(\s*(['"]?)([^'")]+)\1\s*\)/gi)].map((m) => resolve(m[2], base)).filter(Boolean);

// The subresources a page loads at rest, as `{ type, url }`: linked
// stylesheets, executable scripts (an inert script a browser never runs is not
// a request), image sources, preloaded fonts and the fonts inline styles declare.
export function pageResources(html, base) {
  const found = [];
  const add = (type, url) => url && found.push({ type, url });
  for (const [tag] of html.matchAll(/<link\b[^>]*>/gi)) {
    const rel = (attr(tag, 'rel') || '').toLowerCase().split(/\s+/);
    if (rel.includes('stylesheet')) add('css', resolve(attr(tag, 'href'), base));
    else if (rel.includes('preload') && (attr(tag, 'as') || '').toLowerCase() === 'font') add('font', resolve(attr(tag, 'href'), base));
  }
  for (const [tag] of html.matchAll(/<script\b[^>]*>/gi)) if (JS_TYPES.test((attr(tag, 'type') || '').trim())) add('js', resolve(attr(tag, 'src'), base));
  for (const [tag] of html.matchAll(/<img\b[^>]*>/gi)) add('image', resolve(attr(tag, 'src'), base));
  for (const [, css] of html.matchAll(/<style\b[^>]*>([\s\S]*?)<\/style>/gi)) for (const url of cssFonts(css, base)) add('font', url);
  return found;
}

// One page's weight: bytes and requests by type. `get(url)` resolves to the
// response body (a Buffer) or null; the document itself is null when the page
// is not served, and the page is then unmeasured. Each URL counts once; one a
// page names but nobody serves is listed in `missing`, and weighs nothing.
export async function measurePage(url, get) {
  const document = await get(url);
  if (document == null) return null;
  const bytes = Object.fromEntries(TYPES.map((t) => [t, 0])), requests = { ...bytes };
  const resources = [], missing = [], seen = new Set([url]);
  const count = (type, url, body) => {
    requests[type]++;
    if (body == null) { missing.push(url); return; }
    bytes[type] += body.length;
    resources.push({ type, url, bytes: body.length });
  };
  count('document', url, document);
  const queue = pageResources(document.toString('utf8'), url);
  while (queue.length) {
    const { type, url: at } = queue.shift();
    if (seen.has(at)) continue;
    seen.add(at);
    const body = await get(at);
    count(type, at, body);
    if (type === 'css' && body) queue.push(...cssFonts(body.toString('utf8'), at).map((font) => ({ type: 'font', url: font })));
  }
  const sum = (o) => Object.values(o).reduce((n, v) => n + v, 0);
  return { bytes: sum(bytes), requests: sum(requests), by_type: Object.fromEntries(TYPES.map((t) => [t, { bytes: bytes[t], requests: requests[t] }])), resources, missing };
}

// A served site's responses, as `get` above.
export const fetchBody = async (url) => {
  try {
    const response = await fetch(url, { redirect: 'follow', signal: AbortSignal.timeout(60_000) });
    return response.ok ? Buffer.from(await response.arrayBuffer()) : null;
  } catch { return null; }
};

// The frozen capture's files, as `get` above, at `https://capture.invalid`:
// a captured route resolves to its document (server-side includes expanded,
// as sourceCss reads them); anything outside the capture was never captured.
export function captureBody(capture) {
  const root = path.resolve(capture, 'website');
  const file = (url) => {
    const at = new URL(url);
    if (at.origin !== CAPTURE) return null;
    const target = path.resolve(root, '.' + decodeURIComponent(at.pathname));
    if (target !== root && !target.startsWith(root + path.sep)) return null;
    if (fs.existsSync(target) && fs.statSync(target).isFile()) return target;
    const document = routeDocument(root, at.pathname);
    return fs.existsSync(document) ? document : null;
  };
  const include = (target, depth = 0) => fs.readFileSync(target, 'utf8').replace(/<!--#include\s+virtual=["']([^"']+)["']\s*-->/gi, (_, href) => {
    const included = depth < 8 && file(new URL(href, CAPTURE + '/' + path.relative(root, target)).href);
    return included ? include(included, depth + 1) : '';
  });
  return async (url) => {
    const target = file(url);
    if (!target) return null;
    return /\.html?$/i.test(target) ? Buffer.from(include(target)) : fs.readFileSync(target);
  };
}

// Who made each imported resource: a theme file by the producer the theme's
// manifest names (as theme_css_weight attributes CSS), a Media Library upload
// by the importer, which materializes media, and a plugin file by its slug.
// Core and the document are unattributed.
export function resourceProducer(site) {
  const themes = new Map();
  return (url) => {
    const at = new URL(url);
    if (/^\/wp-content\/uploads\//.test(at.pathname)) return 'static-site-importer';
    const plugin = at.pathname.match(/^\/wp-content\/plugins\/([^/]+)\//)?.[1];
    if (plugin) return `plugin:${plugin}`;
    const theme = at.pathname.match(/^\/wp-content\/themes\/[^/]+\//)?.[0];
    if (!theme || !site) return 'unknown';
    if (!themes.has(theme)) themes.set(theme, themeCssProvenance(site, at.origin + theme));
    return themes.get(theme)(url)?.producer ?? 'unknown';
  };
}

// Compare the imported page, excluding plugin runtime, to the full source page.
// Keep the full imported weight as evidence. The owner is measured as
// theme_css_weight's is: the importer when its resources outweigh the engine's,
// the engine when it produced any, otherwise none (defaulting to the engine).
export function pageWeight(imported, source, producer = resourceProducer()) {
  const limit = QUALITY.page_weight_ratio;
  const by_producer = {};
  let plugin_runtime_bytes = 0;
  for (const { url, bytes } of imported.resources) {
    const owner = producer(url);
    by_producer[owner] = (by_producer[owner] || 0) + bytes;
    if (owner.startsWith('plugin:')) plugin_runtime_bytes += bytes;
  }
  const value = +((imported.bytes - plugin_runtime_bytes) / Math.max(1, source.bytes)).toFixed(2);
  const engine = by_producer['blocks-engine'] || 0, importer = by_producer['static-site-importer'] || 0;
  const measured_owner = importer > engine ? 'static-site-importer' : engine > 0 ? 'blocks-engine' : null;
  const side = ({ bytes, requests, by_type, missing }) => ({ bytes, requests, by_type, missing: missing.slice(0, 10) });
  const largest = [...imported.resources].sort((a, b) => b.bytes - a.bytes).slice(0, 5).map(({ type, url, bytes }) => ({ type, path: new URL(url).pathname, bytes }));
  return { heavy: value > limit, imported: side(imported), source: side(source), largest, by_producer, plugin_runtime_bytes, measured_owner, measure: { value, limit } };
}

// page_weight per route, as findings checkImport reports. A route either side
// cannot serve is unmeasured, never passed.
export async function pageWeightFindings({ wpUrl, captureRoot, site, routes, get = fetchBody }) {
  const findings = [], measured = {};
  const source = captureBody(captureRoot), producer = resourceProducer(site);
  for (const route of routes) {
    const [imported, captured] = [await measurePage(new URL(route, wpUrl).href, get), await measurePage(new URL(route, CAPTURE).href, source)];
    if (!imported || !captured) {
      findings.push({ stage: 'performance', check: 'page_weight', measured: false, subject: 'page_weight', route, evidence: { route, imported: imported ? 'measured' : 'not served', source: captured ? 'measured' : 'not captured' } });
      continue;
    }
    measured[route] = { bytes: imported.bytes, requests: imported.requests };
    const { heavy, ...evidence } = pageWeight(imported, captured, producer);
    if (heavy) findings.push({ stage: 'performance', check: 'page_weight', owner_repo: evidence.measured_owner ?? 'blocks-engine', subject: 'page_weight', route, evidence });
  }
  return { findings, routes: measured };
}

// The imported page weight per route of a served site, for the corpus: the
// heaviest route by bytes and by requests.
export async function routeWeight(url, routes, get = fetchBody) {
  const pages = Object.fromEntries(await Promise.all(routes.map(async (route) => [route, await measurePage(new URL(route, url).href, get)])));
  const measured = Object.values(pages).filter(Boolean);
  if (!measured.length) return null;
  return { max_route_bytes: Math.max(...measured.map((p) => p.bytes)), max_route_requests: Math.max(...measured.map((p) => p.requests)), routes: Object.fromEntries(Object.entries(pages).map(([r, p]) => [r, p && { bytes: p.bytes, requests: p.requests }])) };
}

// Import time from the import's artifact run: each phase's wall time and the
// pages it imported; peak memory when it records it.
const artifactRunTime = (run, peakMemory) => {
  const pages = Number(run?.progress?.page_count) || 0;
  const phases = run?.phase_timings && Object.values(run.phase_timings).filter((s) => typeof s === 'number');
  if (!pages || !phases?.length) return null;
  const wall_ms = Math.round(phases.reduce((n, s) => n + s, 0) * 1000);
  const peak = Number(run.peak_memory_bytes?.max ?? run.peak_memory_bytes ?? peakMemory);
  return { pages, wall_ms, ms_per_page: Math.round(wall_ms / pages), ...(peak > 0 ? { peak_memory_bytes: peak } : {}), phase_ms: Object.fromEntries(Object.entries(run.phase_timings).map(([k, s]) => [k.replace(/_seconds$/, ''), Math.round(s * 1000)])) };
};

// The `wp static-site-importer import` receipt
// (static-site-importer/import-cli-receipt/v1) reimport.sh keeps as
// <site>/.studio-import/receipt.log.
export function importTime(log) {
  const receipt = String(log).split('\n').reverse().map((line) => { try { return JSON.parse(line); } catch { return null; } })
    .find((entry) => entry?.schema === 'static-site-importer/import-cli-receipt/v1');
  return artifactRunTime(receipt?.response?.artifact_run, receipt?.peak_memory_bytes);
}

export const importReceiptLog = (site) => path.join(site, '.studio-import', 'receipt.log');

// Every import, by reimport.sh or a by-hand `studio site create --from`, keeps
// its artifact run's final response (direct-artifact-checkpoint/v1, kind final)
// in the site. The sibling run.json holds observations excluded from the
// checkpoint. The newest completed run is the site's import.
const artifactRoot = (site) => path.join(site, 'wp-content', 'static-site-importer', 'direct-artifact-imports');
function finalResponseTime(site) {
  const root = artifactRoot(site);
  const runs = fs.existsSync(root) ? fs.readdirSync(root).filter((d) => d.startsWith('.ssi-artifact-run-direct-')).map((d) => path.join(root, d, 'final-response.json')).filter((f) => fs.existsSync(f)) : [];
  for (const file of runs.sort((a, b) => fs.statSync(b).mtimeMs - fs.statSync(a).mtimeMs)) {
    let checkpoint;
    try { checkpoint = JSON.parse(fs.readFileSync(file, 'utf8')); } catch { continue; }
    const run = checkpoint?.kind === 'final' ? checkpoint.payload?.response?.artifact_run : null;
    if (run?.state !== 'completed') continue;
    // Checkpoint identities exclude runtime observations; the sibling run holds them.
    let peak;
    try { peak = JSON.parse(fs.readFileSync(path.join(path.dirname(file), 'run.json'), 'utf8')).payload?.peak_memory_bytes?.max; } catch { /* Older runs may not have observations. */ }
    const time = artifactRunTime(run, peak);
    if (time) return time;
  }
  return null;
}

// A site's import time: reimport.sh's receipt, else the final response the
// import kept in the site.
export function siteImportTime(site) {
  const file = importReceiptLog(site);
  const time = fs.existsSync(file) ? importTime(fs.readFileSync(file, 'utf8')) : null;
  return time ?? finalResponseTime(site);
}

// Blocks Engine compiles pages and composes the site plan; the importer
// freezes the input, prepares it and materializes the plan.
const ENGINE_PHASES = new Set(['compile_pages', 'compose']);
export const importTimeOwner = (phaseMs) => {
  let engine = 0, importer = 0;
  for (const [phase, ms] of Object.entries(phaseMs)) if (ENGINE_PHASES.has(phase)) engine += ms; else importer += ms;
  return engine > importer ? 'blocks-engine' : 'static-site-importer';
};

// import_time for one imported site, as findings checkImport reports, owned by
// the layer whose phases took most of the time.
export function importTimeFindings(site) {
  const time = siteImportTime(site);
  if (!time) return { findings: [{ stage: 'performance', check: 'import_time', measured: false, subject: 'import_time', evidence: `No import receipt with phase timings at ${importReceiptLog(site)} or ${artifactRoot(site)}` }], time };
  const limit = QUALITY.import_ms_per_page;
  const evidence = { ...time, measure: { value: time.ms_per_page, limit } };
  return { findings: time.ms_per_page > limit ? [{ stage: 'performance', check: 'import_time', owner_repo: importTimeOwner(time.phase_ms), subject: 'import_time', evidence }] : [], time };
}
