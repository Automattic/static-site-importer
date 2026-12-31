// Performance, measured the way quality is: what an imported page weighs
// against the captured source page it came from (page_weight, per route), and
// what the import cost against the hosted importer's budgets (import_wall,
// page_compile, peak_memory, compose_step and materialize_step, per site).
//
// Page weight counts the bytes and requests a page's document, stylesheets,
// scripts, images and fonts take, read the same static way on both sides: the
// served import over HTTP, the source from the frozen capture, never the live
// source site. Bytes are response bodies as served, before transfer encoding.
// Fonts are the exception to reading markup: a stylesheet may declare many
// faces a page never uses (WordPress prints every face of the theme on every
// page), so headless Chromium lays out the same bodies, with scripts off, and
// the faces it asks for are the page's fonts.
import fs from 'node:fs';
import path from 'node:path';
import { routeDocument } from './lib.mjs';
import { readCaptureHtml } from './capture-includes.mjs';
import { QUALITY } from './quality.mjs';
import { themeCssProvenance } from './source-css.mjs';
import { receiptRoute } from './site-metadata.mjs';
import { launchChromium } from './playwright.mjs';
import { WIDTHS } from './visual.mjs';

export const TYPES = ['document', 'css', 'js', 'image', 'font'];
const CAPTURE = 'https://capture.invalid';
export const JS_TYPES = /^(|module|(text|application)\/(java|ecma)script)$/i;

const attr = (tag, name) => {
  const m = tag.match(new RegExp(`\\s${name}\\s*=\\s*(?:"([^"]*)"|'([^']*)'|([^\\s>]+))`, 'i'));
  return m ? (m[1] ?? m[2] ?? m[3]).replace(/&amp;/g, '&').replace(/&#0?38;/g, '&') : null;
};
export const resolve = (href, base) => {
  if (!href || /^(data|blob|javascript):/i.test(href.trim())) return null;
  try { const url = new URL(href.trim(), base); url.hash = ''; return url.href; } catch { return null; }
};
// The images a stylesheet or style attribute names outside @font-face and
// @import: backgrounds, masks, list markers. A CSS background on one side is
// often an <img> on the other (a hero background becomes a cover block's
// image), so both sides count it once, as an image, whichever way it loads.
const URL_RE = /url\(\s*(['"]?)([^'")]+)\1\s*\)/gi;
const cssImages = (css, base) => [...css.replace(/\/\*[\s\S]*?\*\//g, '').replace(/@font-face\s*\{[^}]*\}/gi, '').replace(/@import\b[^;]*;/gi, '').matchAll(URL_RE)].map((m) => resolve(m[2], base)).filter(Boolean);

// The subresources a page loads at rest, as `{ type, url }`: linked
// stylesheets, executable scripts (an inert script a browser never runs is not
// a request), image sources, preloaded fonts (fetched whether used or not) and
// the images inline styles and style attributes name.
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
  for (const [, css] of html.matchAll(/<style\b[^>]*>([\s\S]*?)<\/style>/gi)) for (const url of cssImages(css, base)) add('image', url);
  for (const [tag] of html.matchAll(/<[a-z][^>]*\sstyle\s*=[^>]*>/gi)) for (const url of cssImages((attr(tag, 'style') || '').replace(/&quot;|&#0?34;/g, '"').replace(/&#0?39;/g, "'"), base)) add('image', url);
  return found;
}

// Runs `task` with a function that launches one shared Chromium when first
// called: a page that declares no font face needs none.
export async function withBrowser(task) {
  let launched;
  try { return await task(() => (launched ??= launchChromium())); }
  finally { await (await launched?.catch(() => null))?.close(); }
}

// The font files a page's text makes a browser fetch, at any width the loop
// compares. Every response comes from `get`, so nothing else is requested;
// images are a blank pixel, since a broken one would draw its alt text. The
// page stays hidden until all its CSS is in: a face declared late replaces an
// earlier one, which a half-loaded page may or may not have fetched already.
const HIDDEN = '<style>html{display:none!important}</style>';
const hidden = (html) => { const doctype = html.match(/^(?:\s|\uFEFF|<!--[\s\S]*?-->|<\?[^>]*>)*<!doctype[^>]*>/i)?.[0] ?? ''; return doctype + HIDDEN + html.slice(doctype.length); };
const PIXEL = Buffer.from('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7', 'base64');
async function usedFonts(browser, url, get) {
  const fonts = new Set();
  const context = await browser.newContext({ javaScriptEnabled: false, bypassCSP: true, viewport: { width: WIDTHS[0], height: 900 } });
  try {
    const page = await context.newPage();
    let opened = false;
    await page.route('**/*', async (route) => {
      const request = route.request(), type = request.resourceType();
      if (type === 'image') return route.fulfill({ contentType: 'image/gif', body: PIXEL });
      if (type === 'document' ? opened : !['stylesheet', 'font'].includes(type)) return route.abort();
      if (type === 'document') opened = true;
      const at = resolve(request.url(), url);
      if (!at) return route.continue();
      if (type === 'font') fonts.add(at);
      // measurePage reads the same body, and throws what reading it throws.
      const body = await get(at).catch(() => null);
      if (body == null) return route.abort();
      const contentType = { document: 'text/html; charset=utf-8', stylesheet: 'text/css; charset=utf-8', font: 'application/octet-stream' }[type];
      return route.fulfill({ contentType, headers: { 'access-control-allow-origin': '*' }, body: type === 'document' ? hidden(body.toString('utf8')) : body });
    });
    await page.goto(url, { waitUntil: 'load', timeout: 60_000 });
    await page.evaluate(() => document.querySelector('style').remove());
    for (const width of WIDTHS) {
      await page.setViewportSize({ width, height: 900 });
      // Layout is what asks for a face; `ready` then waits for its files.
      await page.evaluate(async () => { document.documentElement.getBoundingClientRect(); await document.fonts.ready; });
    }
  } finally { await context.close(); }
  return fonts;
}

// One page's weight: bytes and requests by type. `get(url)` resolves to the
// response body (a Buffer) or null; the document itself is null when the page
// is not served, and the page is then unmeasured. Each URL counts once; one a
// page names but nobody serves is listed in `missing`, and weighs nothing.
// `browser` is withBrowser's.
export async function measurePage(url, fetched, browser) {
  const bodies = new Map();
  const get = (at) => { if (!bodies.has(at)) bodies.set(at, fetched(at)); return bodies.get(at); };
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
  // An @import may bring faces the reader does not see.
  const declaresFaces = (css) => /@font-face|@import/i.test(css);
  const html = document.toString('utf8');
  const queue = pageResources(html, url);
  let faces = declaresFaces(html);
  const drain = async () => {
    while (queue.length) {
      const { type, url: at } = queue.shift();
      if (seen.has(at)) continue;
      seen.add(at);
      const body = await get(at);
      count(type, at, body);
      if (type === 'css' && body) {
        const css = body.toString('utf8');
        faces ||= declaresFaces(css);
        queue.push(...cssImages(css, at).map((image) => ({ type: 'image', url: image })));
      }
    }
  };
  await drain();
  if (faces) queue.push(...[...await usedFonts(await browser(), url, get)].map((font) => ({ type: 'font', url: font })));
  await drain();
  const sum = (o) => Object.values(o).reduce((n, v) => n + v, 0);
  return { bytes: sum(bytes), requests: sum(requests), by_type: Object.fromEntries(TYPES.map((t) => [t, { bytes: bytes[t], requests: requests[t] }])), resources, missing };
}

// A served site's responses, as `get` above. A failed connection or a server
// error is retried once, since a local server can drop a request while it is
// busy; why a URL was not served is kept in `failures` when given.
export const fetchBody = async (url, failures, { retryMs = 1000 } = {}) => {
  let reason;
  for (let attempt = 0; attempt < 2; attempt++) {
    if (attempt) await new Promise((resolve) => setTimeout(resolve, retryMs));
    try {
      const response = await fetch(url, { redirect: 'follow', signal: AbortSignal.timeout(60_000) });
      if (response.ok) return Buffer.from(await response.arrayBuffer());
      reason = `HTTP ${response.status}`;
      if (response.status < 500) break;
    } catch (error) { reason = error.cause?.code || error.cause?.message || error.message; }
  }
  failures?.set(url, reason);
  return null;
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
    return routeDocument(root, at.pathname);
  };
  return async (url) => {
    const target = file(url);
    if (!target) return null;
    return /\.html?$/i.test(target) ? Buffer.from(readCaptureHtml(root, target)) : fs.readFileSync(target);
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
export const pageWeightFindings = (options) => withBrowser((browser) => weighRoutes(options, browser));
async function weighRoutes({ wpUrl, captureRoot, site, routes, importedRoutes = new Map(), get = fetchBody }, browser) {
  const findings = [], measured = {};
  const source = captureBody(captureRoot), producer = resourceProducer(site), failures = new Map();
  const served = (url) => get(url, failures);
  for (const sourceRoute of routes) {
    const route = importedRoutes.get(sourceRoute) ?? sourceRoute;
    const cell = { route, ...(route === sourceRoute ? {} : { source_route: sourceRoute }) };
    const page = new URL(route, wpUrl).href;
    const [imported, captured] = [await measurePage(page, served, browser), await measurePage(new URL(sourceRoute, CAPTURE).href, source, browser)];
    if (!imported || !captured) {
      const why = !imported && failures.get(page);
      findings.push({ stage: 'performance', check: 'page_weight', measured: false, subject: 'page_weight', ...cell, evidence: { route, imported: imported ? 'measured' : 'not served', ...(why ? { imported_error: why } : {}), source: captured ? 'measured' : 'not captured' } });
      continue;
    }
    measured[sourceRoute] = { bytes: imported.bytes, requests: imported.requests };
    const { heavy, ...evidence } = pageWeight(imported, captured, producer);
    if (heavy) findings.push({ stage: 'performance', check: 'page_weight', owner_repo: evidence.measured_owner ?? 'blocks-engine', subject: 'page_weight', ...cell, evidence });
  }
  return { findings, routes: measured };
}

// The imported page weight per route of a served site, for the corpus: the
// heaviest route by bytes and by requests.
export async function routeWeight(url, routes, get = fetchBody) {
  const pages = {};
  await withBrowser(async (browser) => { for (const route of routes) pages[route] = await measurePage(new URL(route, url).href, get, browser); });
  const measured = Object.values(pages).filter(Boolean);
  if (!measured.length) return null;
  return { max_route_bytes: Math.max(...measured.map((p) => p.bytes)), max_route_requests: Math.max(...measured.map((p) => p.requests)), routes: Object.fromEntries(Object.entries(pages).map(([r, p]) => [r, p && { bytes: p.bytes, requests: p.requests }])) };
}

// Import time from the import's artifact run: each phase's wall time and the
// pages it imported.
const artifactRunTime = (run) => {
  const pages = Number(run?.progress?.page_count) || 0;
  const phases = run?.phase_timings && Object.values(run.phase_timings).filter((s) => typeof s === 'number');
  if (!pages || !phases?.length) return null;
  const wall_ms = Math.round(phases.reduce((n, s) => n + s, 0) * 1000);
  return { pages, wall_ms, ms_per_page: Math.round(wall_ms / pages), phase_ms: Object.fromEntries(Object.entries(run.phase_timings).map(([k, s]) => [k.replace(/_seconds$/, ''), Math.round(s * 1000)])) };
};

// The run's PHP peak memory: the overall `max` and the phase that reached it,
// from the phase map (an older run recorded one number, with no phase).
const peakMemory = (peak) => {
  if (Number(peak) > 0) return { max: Number(peak), phase: null, by_phase: {} };
  if (!peak || typeof peak !== 'object') return null;
  const by_phase = Object.fromEntries(Object.entries(peak).filter(([k, v]) => k !== 'max' && Number(v) > 0).map(([k, v]) => [k, Number(v)]));
  const max = Number(peak.max) || Math.max(0, ...Object.values(by_phase));
  if (!(max > 0)) return null;
  const phase = Object.entries(by_phase).sort((a, b) => b[1] - a[1])[0]?.[0] ?? null;
  return { max, phase, by_phase };
};
const pageCompileMs = (map) => (map && typeof map === 'object' && Object.keys(map).length ? map : null);
const isCpuMs = (ms) => Number.isFinite(ms) && ms >= 0;
const cpuPerPage = (pageCpu, composeCpu, pages) => {
  const samples = Object.values(pageCpu ?? {});
  if (samples.length !== pages || !samples.every(isCpuMs) || !isCpuMs(composeCpu)) return {};
  const cpu_ms = samples.reduce((n, ms) => n + ms, composeCpu);
  // A runtime with an always-zero CPU clock has not measured the import.
  return cpu_ms > 0 ? { cpu_ms, cpu_ms_per_page: cpu_ms / pages } : {};
};
// Each page's compile time on the clock page_compile compares: CPU time when the
// run measured it for every page, else wall time. One page compiles in single-
// threaded PHP, so its wall time beyond its CPU time is the host's load.
const pageCompileTimes = (pageMs, pageCpu) => {
  const pages = Object.entries(pageMs ?? {}).map(([page, ms]) => ({ page, ms: Math.round(Number(ms)) })).filter((p) => Number.isFinite(p.ms));
  // A runtime with an always-zero CPU clock has not measured its pages.
  const clock = pages.length && pages.every(({ page }) => isCpuMs(pageCpu?.[page])) && pages.some(({ page }) => pageCpu[page] > 0) ? 'cpu' : 'wall';
  return { clock, pages: pages.map((p) => (clock === 'cpu' ? { ...p, cpu_ms: Math.round(pageCpu[p.page]), value: Math.round(pageCpu[p.page]) } : { ...p, value: p.ms })).sort((a, b) => b.value - a.value) };
};
const steps = (list) => (Array.isArray(list) ? list.filter((s) => s && typeof s.step === 'string' && Number.isFinite(Number(s.ms))).map((s) => ({ step: s.step, ms: Math.round(Number(s.ms)), calls: Number(s.calls) || 0, ...(isCpuMs(s.cpu_ms) ? { cpu_ms: s.cpu_ms } : {}) })) : []);
const slowest = (list, n = 5) => [...list].sort((a, b) => b.ms - a.ms).slice(0, n);

export const receiptRun = (log) => String(log).split('\n').reverse().map((line) => { try { return JSON.parse(line); } catch { return null; } })
  .find((entry) => entry?.schema === 'static-site-importer/import-cli-receipt/v1');

// The `wp static-site-importer import` receipt
// (static-site-importer/import-cli-receipt/v1) reimport.sh keeps as
// <site>/.studio-import/receipt.log: the run's phase times and, from an
// importer with #3824, its peak memory and page compile times.
export function importTime(log) {
  const receipt = receiptRun(log);
  const run = receipt?.response?.artifact_run;
  const time = artifactRunTime(run);
  if (!time) return null;
  const peak = peakMemory(run.peak_memory_bytes ?? receipt.peak_memory_bytes);
  const pageCpu = pageCompileMs(run.page_compile_cpu_ms);
  return { ...time, ...cpuPerPage(pageCpu, run.compose_cpu_ms, time.pages), ...(peak ? { peak_memory_bytes: peak.max } : {}), observations: { peak, page_compile_ms: pageCompileMs(run.page_compile_ms), page_compile_cpu_ms: pageCpu, compose_progress: run.step_timings?.compose_progress } };
}

export const importReceiptLog = (site) => path.join(site, '.studio-import', 'receipt.log');

// Every import, by reimport.sh or a by-hand `studio site create --from`, keeps
// its artifact run's final response (direct-artifact-checkpoint/v1, kind final)
// in the site. The sibling run.json holds observations excluded from the
// checkpoint: per-page timings, peak memory and compiler step timings. The
// newest completed run is the site's import when no CLI receipt is available.
const artifactRoot = (site) => path.join(site, 'wp-content', 'static-site-importer', 'direct-artifact-imports');
const readJson = (file) => { try { return JSON.parse(fs.readFileSync(file, 'utf8')); } catch { return null; } };
export function completedRun(site) {
  const root = artifactRoot(site);
  const dirs = fs.existsSync(root) ? fs.readdirSync(root).filter((d) => d.startsWith('.ssi-artifact-run-direct-')).map((d) => path.join(root, d)).filter((d) => fs.existsSync(path.join(d, 'final-response.json'))) : [];
  const mtime = (dir) => fs.statSync(path.join(dir, 'final-response.json')).mtimeMs;
  for (const dir of dirs.sort((a, b) => mtime(b) - mtime(a))) {
    const checkpoint = readJson(path.join(dir, 'final-response.json'));
    const run = checkpoint?.kind === 'final' ? checkpoint.payload?.response?.artifact_run : null;
    if (run?.state !== 'completed') continue;
    const time = artifactRunTime(run);
    if (time) return { dir, time, run, payload: readJson(path.join(dir, 'run.json'))?.payload ?? {} };
  }
  return null;
}

// A site's import: reimport.sh's receipt, else the final response the import
// kept in the site, with the newest completed run's observations. The time
// carries the import's wall time, peak memory and heaviest page; the step
// timings and per-page times stay internal to the budgets.
export function siteImportTime(site) {
  const file = importReceiptLog(site);
  const fromReceipt = fs.existsSync(file) ? importTime(fs.readFileSync(file, 'utf8')) : null;
  const latest = completedRun(site);
  const base = fromReceipt ?? latest?.time;
  if (!base) return null;
  const { observations = {}, ...time } = base;
  const payload = latest?.payload ?? {};
  const peak = observations.peak ?? peakMemory(latest?.run?.peak_memory_bytes ?? payload.peak_memory_bytes);
  const pageMs = observations.page_compile_ms ?? pageCompileMs(latest?.run?.page_compile_ms ?? payload.page_compile_ms);
  const pageCpu = fromReceipt ? observations.page_compile_cpu_ms : pageCompileMs(payload.page_compile_cpu_ms);
  const cpu = fromReceipt ? {} : cpuPerPage(pageCpu, payload.compose_cpu_ms, time.pages);
  const compiles = pageCompileTimes(pageMs, pageCpu);
  const heaviest = compiles.pages[0];
  // Written by reimport.sh beside the receipt; a site imported by hand has none.
  const counted = readJson(path.join(path.dirname(file), 'instructions.json'));
  const skipped = [
    ...(pageMs ? [] : ['page_compile: the run records no page_compile_ms (an importer before #3824)']),
    ...(peak ? [] : ['peak_memory: the run records no peak_memory_bytes (an importer before #3824)']),
  ];
  return Object.defineProperty({
    ...time,
    ...cpu,
    ...(counted?.instructions > 0 ? { instructions: counted.instructions, instructions_per_page: Math.round(counted.instructions / time.pages), php: counted.php } : counted?.unmeasured ? { instructions_unmeasured: counted.unmeasured } : {}),
    ...(peak ? { peak_memory_bytes: peak.max, peak_memory_phase: peak.phase } : {}),
    ...(heaviest ? { page_compile: { pages: Object.keys(pageMs).length, clock: compiles.clock, heaviest: { ...heaviest, route: receiptRoute(heaviest.page) } } } : {}),
    ...(skipped.length ? { skipped } : {}),
  }, 'run', { value: { peak, page_compiles: compiles.pages, step_timings: { compose: steps(payload.step_timings?.compose), compile: steps(payload.step_timings?.compile), materialize: steps(payload.step_timings?.materialize), compose_progress: steps(observations.compose_progress ?? payload.step_timings?.compose_progress) } }, enumerable: false });
}

// Blocks Engine compiles pages and composes the site plan; the importer
// freezes the input, prepares it and materializes the plan.
const ENGINE_PHASES = new Set(['compile_pages', 'compose']);
export const importTimeOwner = (phaseMs) => {
  let engine = 0, importer = 0;
  for (const [phase, ms] of Object.entries(phaseMs)) if (ENGINE_PHASES.has(phase)) engine += ms; else importer += ms;
  return engine > importer ? 'blocks-engine' : 'static-site-importer';
};
const phaseOwner = (phase) => (ENGINE_PHASES.has(phase) ? 'blocks-engine' : 'static-site-importer');

// Compose steps nest by name (`compose.site_plan` holds
// `compose.site_plan.pages`). Each over-budget step is reported unless most of
// its time sits in over-budget steps nested inside it, which are reported instead.
export function overBudgetSteps(list, limit) {
  const over = list.filter((s) => s.ms > limit);
  const inside = (parent, child) => child.step.startsWith(parent.step + '.');
  return over.filter((parent) => {
    const nested = over.filter((child) => inside(parent, child));
    const outermost = nested.filter((child) => !nested.some((other) => other !== child && inside(other, child)));
    return outermost.reduce((n, s) => n + s.ms, 0) <= parent.ms / 2;
  });
}

// The checks below whose measure is time, which the host's load stretches
// (page_compile's CPU time too). Peak memory and page weight are not.
export const TIME_CHECKS = ['import_wall', 'page_compile', 'compose_step', 'materialize_step'];

// CPU times reimport.sh measured with no other pages compiling alongside,
// up to and including the first page still over budget (page-compile-alone.mjs).
export const aloneRecord = (site) => path.join(site, '.studio-import', 'page-compile-alone.json');

// An import compiles a page on every CPU at once, which costs each page more
// CPU time for the same work (#4468). Judge pages on their time alone when
// recorded, and rank proven failures ahead of untested pages. Within each
// group, report the heaviest first (including for older, complete records).
function pagesOverBudget(pages, clock, alone) {
  return pages.filter(({ value }) => value > QUALITY.page_compile_ms)
    .map((page) => (clock === 'cpu' && alone[page.page] > 0 ? { ...page, alone_cpu_ms: alone[page.page], value: alone[page.page] } : page))
    .filter(({ value }) => value > QUALITY.page_compile_ms)
    .sort((a, b) => Number(b.alone_cpu_ms !== undefined) - Number(a.alone_cpu_ms !== undefined) || b.value - a.value);
}

// The hosted importer's budgets for one imported site, as findings
// checkImport reports: the whole import's wall time (import_wall), the
// slowest proven page compile (page_compile, falling back to the heaviest
// recorded compile when none is proven over alone), the run's peak memory (peak_memory)
// and each compose and materialize step (compose_step, materialize_step). A
// run that records no page compile times or peak memory skips those budgets
// and says so in the time's `skipped`.
export function importTimeFindings(site) {
  const time = siteImportTime(site);
  if (!time) return { findings: [{ stage: 'performance', check: 'import_wall', measured: false, subject: 'import_wall', evidence: `No import receipt with phase timings at ${importReceiptLog(site)} or ${artifactRoot(site)}` }], time };
  const { peak, step_timings } = time.run;
  const findings = [];
  const finding = (check, owner_repo, subject, evidence, route) => findings.push({ stage: 'performance', check, owner_repo, subject, evidence, ...(route ? { route } : {}) });
  if (time.wall_ms > QUALITY.import_wall_ms) {
    finding('import_wall', importTimeOwner(time.phase_ms), 'import_wall', { wall_ms: time.wall_ms, pages: time.pages, phase_ms: time.phase_ms, slowest_steps: { compose: slowest(step_timings.compose), compile: slowest(step_timings.compile), ...(step_timings.materialize.length ? { materialize: slowest(step_timings.materialize) } : {}), ...(step_timings.compose_progress.length ? { compose_progress: slowest(step_timings.compose_progress) } : {}) }, measure: { value: time.wall_ms, limit: QUALITY.import_wall_ms } });
  }
  const alone = readJson(aloneRecord(site));
  if (alone && time.page_compile) time.page_compile.alone_cpu_ms = alone;
  const over = time.page_compile ? pagesOverBudget(time.run.page_compiles, time.page_compile.clock, alone ?? {}) : [];
  if (over.length) {
    const [{ page, ms, cpu_ms, alone_cpu_ms, value }] = over;
    const route = receiptRoute(page);
    finding('page_compile', 'blocks-engine', 'page_compile', { page, route, ms, ...(cpu_ms === undefined ? {} : { cpu_ms }), ...(alone_cpu_ms === undefined ? {} : { alone_cpu_ms }), clock: time.page_compile.clock, pages_over: over.length, pages: time.page_compile.pages, measure: { value, limit: QUALITY.page_compile_ms } }, route);
  }
  if (peak && peak.max > QUALITY.peak_memory_bytes) {
    finding('peak_memory', peak.phase ? phaseOwner(peak.phase) : 'static-site-importer', 'peak_memory', { phase: peak.phase, max_bytes: peak.max, by_phase: peak.by_phase, measure: { value: peak.max, limit: QUALITY.peak_memory_bytes } });
  }
  for (const { step, ms, calls } of overBudgetSteps(step_timings.compose, QUALITY.compose_step_ms)) {
    finding('compose_step', 'blocks-engine', `compose_step:${step}`, { step, ms, calls, measure: { value: ms, limit: QUALITY.compose_step_ms } });
  }
  for (const { step, ms, calls } of overBudgetSteps(step_timings.materialize, QUALITY.compose_step_ms)) {
    finding('materialize_step', 'static-site-importer', `materialize_step:${step}`, { step, ms, calls, measure: { value: ms, limit: QUALITY.compose_step_ms } });
  }
  return { findings, time };
}
