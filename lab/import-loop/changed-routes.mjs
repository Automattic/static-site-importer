// Separate route-local changes from shared inputs so global styles and shared
// asset bytes trigger a template sample, not one comparison per linking route.
import { createHash } from 'node:crypto';
import { parse } from 'parse5';
import { scoredParity } from './lib.mjs';
import { holdsRoute } from './progress.mjs';
import { inheritSolved } from './solved.mjs';
export const SERVED_DIGESTS_SCHEMA = 'import-loop/served-digests/v3';
const sha = (text) => createHash('sha256').update(text).digest('hex');

// Tokens that differ between two serves of the same page: the site's own
// origin (the base and the candidate are served on different ports), nonces
// and cache-busting query values. Asset bytes are digested on their own, so a
// changed `?ver=` loses nothing.
export function normalizeServed(text, origin, cacheKeys = true) {
  const { origin: base, host } = new URL(origin);
  let out = String(text);
  for (const form of [base, base.replace(/\//g, '\\/'), encodeURIComponent(base), host]) out = out.split(form).join('__ORIGIN__');
  out = out
    .replace(/(nonce[\w-]*["']?\s*[:=]\s*["']?)[A-Za-z0-9+/=_-]{6,}/gi, '$1__NONCE__')
    .replace(/(\bname=["'][^"']*nonce[^"']*["'][^>]*?\bvalue=["'])[^"']+/gi, '$1__NONCE__');
  return cacheKeys ? out.replace(/([?&](?:amp;|#038;)?(?:ver|v|t|ts|time|timestamp|cb)=)[^"'&\s<>\\]+/gi, '$1__VOLATILE__') : out;
}

function resolveAsset(value, base, origin) {
  if (!value || value.startsWith('#')) return null;
  try {
    const url = new URL(value, base);
    if (url.origin !== origin || !/^https?:$/.test(url.protocol)) return null;
    url.hash = '';
    return url.href;
  } catch { return null; }
}

// A srcset URL runs to the first whitespace, not the first comma (notably
// for data URLs). Trailing commas or commas after descriptors end candidates.
export function* srcsetUrls(value = '') {
  while ((value = value.replace(/^[\t\n\f\r ,]+/, ''))) {
    const url = value.match(/^[^\t\n\f\r ]+/)[0];
    yield url.replace(/,+$/, '');
    value = value.slice(url.length);
    if (!url.endsWith(',')) value = value.replace(/^(?:[^,(]|\([^)]*(?:\)|$))*(?:,|$)/, '');
  }
}

function pageInputs(html, pageUrl, origin) {
  const references = [];
  const hidden = [];
  let base;
  const visit = (node) => {
    const { tagName } = node;
    const a = Object.fromEntries((node.attrs || []).map(({ name, value }) => [name, value]));
    if (tagName === 'base' && a.href != null && base == null) base = a.href;
    if (tagName === 'link' && a.rel?.toLowerCase().split(/\s+/).includes('stylesheet')) references.push([a.href, 'css']);
    if (tagName === 'script') references.push([a.src, 'js']);
    if (tagName === 'img') references.push([a.src, 'bytes']);
    if (tagName === 'img' || tagName === 'source') for (const url of srcsetUrls(a.srcset)) references.push([url, 'bytes']);
    if (tagName === 'video') references.push([a.poster, 'bytes']);
    if (tagName === 'input' && a.type?.toLowerCase() === 'hidden') {
      const value = node.sourceCodeLocation?.attrs?.value;
      if (value) hidden.push(value);
    }
    for (const child of node.childNodes || []) visit(child);
  };
  visit(parse(html, { sourceCodeLocationInfo: true }));
  let baseUrl = pageUrl;
  try { if (base != null) baseUrl = new URL(base, pageUrl); } catch { /* invalid base */ }
  // Replace the attribute at its source offset, retaining all other markup.
  for (const { startOffset, endOffset } of hidden.sort((a, b) => b.startOffset - a.startOffset)) {
    html = html.slice(0, startOffset) + 'value="__HIDDEN__"' + html.slice(endOffset);
  }
  const assets = references.map(([value, kind]) => [resolveAsset(value, baseUrl, origin), kind]).filter(([href]) => href);
  return { html: normalizeServed(html, origin), assets };
}

// The URLs a style sheet names in url(), as written.
export function cssUrls(css) {
  const found = [];
  // Skip comments and standalone strings; URL arguments may be quoted.
  const tokens = /\/\*[\s\S]*?\*\/|"(?:\\[\s\S]|[^"\\])*"|'(?:\\[\s\S]|[^'\\])*'|\burl\(\s*(?:"((?:\\[\s\S]|[^"\\])*)"|'((?:\\[\s\S]|[^'\\])*)'|((?:\\[\s\S]|[^)\\])*?))\s*\)/gi;
  for (const [, double, single, bare] of css.matchAll(tokens)) {
    const value = (double ?? single ?? bare)?.replace(/\\(?:([0-9a-f]{1,6})\s?|(\r\n|[\s\S]))/gi, (_, hex, escaped) => {
      if (!hex) return /[\n\r\f]/.test(escaped) ? '' : escaped;
      const code = parseInt(hex, 16);
      return code && code <= 0x10ffff ? String.fromCodePoint(code) : '\ufffd';
    });
    if (value) found.push(value);
  }
  return found;
}
const cssAssets = (css, base, origin) => cssUrls(css).map((value) => resolveAsset(value, base, origin)).filter(Boolean);

async function fetchServed(url) {
  const response = await fetch(url, { redirect: 'follow', headers: { 'cache-control': 'no-cache' }, signal: AbortSignal.timeout(30_000) });
  if (!response.ok) throw new Error(`HTTP ${response.status}`);
  return response;
}

// Include significant queries (for example, two image sizes at one pathname).
// Include the hash in the entry so normalized cache keys cannot overwrite it.
const assetEntry = (href, origin, hash) => [normalizeServed(href.slice(origin.length), origin), hash];
const GLOBAL_STYLES = /<style\b[^>]*\bid=["']global-styles-inline-css["'][^>]*>([\s\S]*?)<\/style>/i;

// What `wpUrl` serves for each capture route (fetched at its WordPress
// permalink, `importedRoutes`): `routes[route]` is the route's digest, null
// when it did not serve. `site` digests the site-wide inputs: the global
// styles and the assets every serving route links.
export async function servedDigests(wpUrl, routes, importedRoutes = new Map(), { concurrency = 4 } = {}) {
  const origin = new URL(wpUrl).origin;
  const assets = new Map();
  const asset = (href, kind) => {
    const key = `${kind}:${href}`;
    if (!assets.has(key)) assets.set(key, (async () => {
      const response = await fetchServed(href);
      if (kind === 'bytes') return { hash: sha(Buffer.from(await response.arrayBuffer())), dependencies: [] };
      const text = await response.text();
      const dependencies = kind === 'css' ? cssAssets(text, response.url || href, origin) : [];
      return { hash: sha(normalizeServed(text, origin)), dependencies };
    })());
    return assets.get(key);
  };
  const details = new Map();
  const queue = [...routes];
  const worker = async () => {
    for (let route = queue.shift(); route !== undefined; route = queue.shift()) {
      try {
        const page = await fetchServed(new URL(importedRoutes.get(route) ?? route, wpUrl));
        const { html, assets: linked } = pageInputs(await page.text(), page.url, origin);
        // Keep reference order: two distinct responses to cache-busting URL
        // variants must not hash the same when their places in the page swap.
        const files = (await Promise.all(linked.map(async ([href, kind]) => {
          const { hash, dependencies } = await asset(href, kind);
          const nested = await Promise.all(dependencies.map(async (url) => assetEntry(url, origin, (await asset(url, 'bytes')).hash)));
          return [assetEntry(href, origin, hash), ...nested];
        }))).flat();
        details.set(route, { html, global: sha(html.match(GLOBAL_STYLES)?.[1] ?? ''), files });
      } catch {
        details.set(route, null);
      }
    }
  };
  await Promise.all(Array.from({ length: Math.max(1, concurrency) }, worker));
  const served = [...details.values()].filter(Boolean);
  const fileSets = served.map(({ files }) => new Set(files.map((file) => JSON.stringify(file))));
  // With a single serving route there is no evidence that its assets are shared.
  const shared = new Set(fileSets.length > 1 ? [...fileSets[0]].filter((file) => fileSets.every((set) => set.has(file))).sort() : []);
  const site = served.length ? sha(JSON.stringify([[...new Set(served.map((d) => d.global))].sort(), [...shared]])) : null;
  const routeDigests = routes.map((route) => {
    const detail = details.get(route);
    if (!detail) return [route, null];
    // Keep the reference keys and their order, even for shared assets. A page
    // adding/removing/reordering a link is itself a route-local change.
    const files = detail.files.map(([key, hash]) => shared.has(JSON.stringify([key, hash])) ? [key] : [key, hash]);
    return [route, sha(JSON.stringify([detail.html.replace(GLOBAL_STYLES, ''), files]))];
  });
  return { schema: SERVED_DIGESTS_SCHEMA, site, routes: Object.fromEntries(routeDigests) };
}

export const routeOf = (cell) => cell.source_route ?? cell.route;

const expand = (routes, widths) => routes.flatMap((route) => widths.map((width) => ({ route, width })));
const unique = (cells) => [...new Map(cells.map((cell) => [`${routeOf(cell)}@${cell.width ?? '*'}`, cell])).values()];

export function compareScope(base, digests, routes, templateGroups, findingCells, widths, routeForUrl, clientChanged = false, derivedRoutes = [], rendered = null, captureChanged = false) {
  const recorded = base.served_digests;
  const comparable = recorded?.schema === SERVED_DIGESTS_SCHEMA && recorded.routes;
  const reason = clientChanged ? 'capture_client_changed' : captureChanged ? 'capture_changed' : !comparable ? 'base_digests_missing'
    : !recorded.site || recorded.site !== digests.site ? 'site_inputs_changed'
      : !findingCells.some((cell) => routeOf(cell) != null) ? 'site_wide_finding' : 'served_digests';
  const changedRoutes = routes.filter((route) => !base.routes?.includes(route) || !digests.routes[route]
    || (comparable && recorded.routes[route] !== digests.routes[route]));
  const sample = reason !== 'served_digests' ? (templateGroups?.groups || []).map(({ representative, members = [] }) =>
    [representative, ...members].filter(Boolean).map(routeForUrl).find((route) => routes.includes(route))) : [];
  // Older captures without a group report still get a bounded site sample.
  const legacySample = reason !== 'served_digests' && !sample.some(Boolean) ? routes.slice(0, 1) : [...new Set(sample.filter(Boolean))];
  // A width selects visual and editor cells, which a derived page never has.
  const selected = findingCells.map((cell) => (derivedRoutes.includes(routeOf(cell)) ? { ...cell, width: null } : cell));
  const wholeFinding = findingCells.filter((cell) => cell.width == null && routeOf(cell) != null && !derivedRoutes.includes(routeOf(cell))).map(routeOf);
  const full = captureChanged || (clientChanged && !!base.rendered_digests);
  const cells = unique([...selected, ...expand([...changedRoutes, ...legacySample, ...wholeFinding], widths)]);
  const inherited = (visualCells = []) => {
    const measured = new Set([...cells, ...visualCells].map(routeOf));
    return routes.filter((route) => !measured.has(route));
  };
  const scope = { finding_cells: findingCells, changed_routes: changedRoutes, sampled_routes: legacySample, inherited_routes: inherited(), reason, cells };
  if (full) return { ...scope, sampled_routes: [], inherited_routes: [], visual_cells: unique([...selected, ...expand(routes, widths)]).filter((cell) => cell.width != null) };
  if (!rendered || !base.rendered_digests || !comparable) return scope;

  const changed = new Set(changedRoutes);
  const renderedCells = expand(routes, widths).filter(({ route, width }) => {
    const before = base.rendered_digests[route]?.[width];
    const after = rendered[route]?.[width];
    // Unchanged served inputs need no browser read. An attempted but missing
    // digest, or a missing baseline, can never justify inheriting a cell.
    const checked = changed.has(route) || reason === 'site_inputs_changed' || Object.hasOwn(rendered, route);
    return !digests.routes[route] || !before || (checked && before !== after);
  });
  const renderedChanged = [...new Set(renderedCells.map(routeOf))];
  const sampledRoutes = reason === 'site_inputs_changed' ? legacySample.filter((route) => !renderedChanged.includes(route)).slice(0, 3) : legacySample;
  const visualCells = unique([...selected, ...expand(wholeFinding, widths), ...renderedCells, ...expand(sampledRoutes, widths)]).filter((cell) => cell.width != null);
  return { ...scope, sampled_routes: sampledRoutes, inherited_routes: inherited(visualCells), rendered_changed_routes: renderedChanged, visual_cells: visualCells };
}

// Restore base evidence outside the actual measurement, including unscored
// widths of a partly measured route. Site-wide checks never inherit.
export function inheritRoutes(base, result, routes, measuredCell, measuredVisual) {
  const findings = new Map(result.findings.map((f) => [f.signature, f]));
  const held = { routes, derived_routes: result.derived_routes };
  const scored = new Set(result.visual.filter((cell) => !cell.parity_signatures).map((cell) => `${cell.route}@${cell.width}`));
  for (const finding of base.findings || []) {
    // A full parity remeasurement replaces both owners' old attribution. An
    // own-signature probe still inherits the other findings in that cell.
    const occurrences = finding.occurrences.filter((o) => holdsRoute(held, routeOf(o))
      && !(scoredParity(finding) && scored.has(`${routeOf(o)}@${o.width}`))
      && !measuredCell(o.route, routeOf(o), o.width, finding));
    if (!occurrences.length) continue;
    const mine = findings.get(finding.signature);
    findings.set(finding.signature, mine ? { ...mine, occurrences: [...mine.occurrences, ...occurrences] } : { ...finding, occurrences });
  }
  const list = [...findings.values()].sort((a, b) => a.signature.localeCompare(b.signature));
  const visual = routes.flatMap((route) => [...result.visual.filter((cell) => cell.route === route), ...(base.visual || []).filter((cell) => cell.route === route && !measuredVisual(route, cell.width))]);
  const drifted = new Set(list.filter((f) => f.check === 'capture_reference_drift').flatMap((f) => f.occurrences.map((o) => `${o.route}@${o.width}`)));
  const coverage = (result.coverage || []).filter(({ check }) => check !== 'visual_parity');
  if (visual.length && visual.every((cell) => cell.verified && !drifted.has(`${cell.route}@${cell.width}`))) coverage.push({ check: 'visual_parity', status: 'measured' });
  const merged = { ...result, routes, findings: list, visual, coverage, verdict: list.some((f) => f.severity === 'blocker') ? 'findings' : 'accepted' };
  // `solved` measurements are read per route, whatever widths the scope names.
  return result.solved ? { ...merged, solved: inheritSolved(base, result, merged, routes, (route, check) => Boolean(measuredCell(route, route, null, { check }))) } : merged;
}
