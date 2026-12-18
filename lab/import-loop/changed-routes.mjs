// Acceptance recompares only the routes whose served output changed (#3942).
// Every evaluation records, per route, a digest of what the imported site
// serves: its HTML with volatile tokens normalized, plus the bytes of each
// same-origin stylesheet, script, image and stylesheet asset it references.
// Acceptance computes the same digest: a route that matches inherits the
// base's compare cells and their findings verbatim; only changed routes go
// through the frozen compare. Every route compares when a digest is missing,
// the site-wide inputs (global styles, assets every route links)
// changed, or an unchanged route does not reproduce its recorded digest when
// fetched again.
import { createHash } from 'node:crypto';
import { parse } from 'parse5';
import { measurementOf } from './progress.mjs';

export const SERVED_DIGESTS_SCHEMA = 'import-loop/served-digests/v2';
const sha = (text) => createHash('sha256').update(text).digest('hex');

// Tokens that differ between two serves of the same page: the site's own
// origin (the base and the candidate are served on different ports), nonces
// and cache-busting query values. Asset bytes are digested on their own, so a
// changed `?ver=` loses nothing.
export function normalizeServed(text, origin) {
  const { origin: base, host } = new URL(origin);
  let out = String(text);
  for (const form of [base, base.replace(/\//g, '\\/'), encodeURIComponent(base), host]) out = out.split(form).join('__ORIGIN__');
  return out
    .replace(/(nonce[\w-]*["']?\s*[:=]\s*["']?)[A-Za-z0-9+/=_-]{6,}/gi, '$1__NONCE__')
    .replace(/(\bname=["'][^"']*nonce[^"']*["'][^>]*?\bvalue=["'])[^"']+/gi, '$1__NONCE__')
    .replace(/([?&](?:amp;|#038;)?(?:ver|v|t|ts|time|timestamp|cb)=)[^"'&\s<>\\]+/gi, '$1__VOLATILE__');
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
function* srcsetUrls(value = '') {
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

function cssAssets(css, base, origin) {
  const found = [];
  // Skip comments and standalone strings; URL arguments may be quoted.
  const tokens = /\/\*[\s\S]*?\*\/|"(?:\\[\s\S]|[^"\\])*"|'(?:\\[\s\S]|[^'\\])*'|\burl\(\s*(?:"((?:\\[\s\S]|[^"\\])*)"|'((?:\\[\s\S]|[^'\\])*)'|((?:\\[\s\S]|[^)\\])*?))\s*\)/gi;
  for (const [, double, single, bare] of css.matchAll(tokens)) {
    const value = (double ?? single ?? bare)?.replace(/\\(?:([0-9a-f]{1,6})\s?|(\r\n|[\s\S]))/gi, (_, hex, escaped) => {
      if (!hex) return /[\n\r\f]/.test(escaped) ? '' : escaped;
      const code = parseInt(hex, 16);
      return code && code <= 0x10ffff ? String.fromCodePoint(code) : '\ufffd';
    });
    const href = resolveAsset(value, base, origin);
    if (href) found.push(href);
  }
  return found;
}

async function fetchServed(url) {
  const response = await fetch(url, { redirect: 'follow', headers: { 'cache-control': 'no-cache' }, signal: AbortSignal.timeout(30_000) });
  if (!response.ok) throw new Error(`HTTP ${response.status}`);
  return response;
}

// Include significant queries (for example, two image sizes at one pathname).
// Include the hash in the entry so normalized cache keys cannot overwrite it.
const assetEntry = (href, origin, hash) => JSON.stringify([normalizeServed(href.slice(origin.length), origin), hash]);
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
        details.set(route, { digest: sha(JSON.stringify([html, files])), global: sha(html.match(GLOBAL_STYLES)?.[1] ?? ''), files: new Set(files) });
      } catch {
        details.set(route, null);
      }
    }
  };
  await Promise.all(Array.from({ length: Math.max(1, concurrency) }, worker));
  const served = [...details.values()].filter(Boolean);
  let site = null;
  if (served.length) {
    const shared = [...served[0].files].filter((file) => served.every((d) => d.files.has(file))).sort();
    site = sha(JSON.stringify([[...new Set(served.map((d) => d.global))].sort(), shared]));
  }
  return { schema: SERVED_DIGESTS_SCHEMA, site, routes: Object.fromEntries(routes.map((route) => [route, details.get(route)?.digest ?? null])) };
}

const sameRoutes = (a, b) => Array.isArray(a) && a.length === b.length && a.every((route, i) => route === b[i]);

// Which routes acceptance compares on the candidate served at `wpUrl`, given
// the base evaluation. `mode: 'full'` compares every route (`reason` says
// why); `mode: 'changed'` compares `compare` and inherits `inherit`.
export async function compareScope(base, wpUrl, routes, importedRoutes = new Map()) {
  const digests = await servedDigests(wpUrl, routes, importedRoutes);
  const full = (reason, extra = {}) => ({ mode: 'full', reason, compare: [...routes], inherit: [], digests, ...extra });
  const recorded = base?.served_digests;
  if (recorded?.schema !== SERVED_DIGESTS_SCHEMA || !recorded.routes) return full('base_digests_missing');
  if (!sameRoutes(base.routes, routes) || !Array.isArray(base.visual)) return full('base_routes_differ');
  if (routes.some((route) => !recorded.routes[route] || !digests.routes[route])) return full('route_digest_missing');
  if (!recorded.site || recorded.site !== digests.site) return full('site_inputs_changed');
  if (base.findings?.some((f) => fromCompare(f) && f.measured === false && f.occurrences.some((o) => routeOf(o) == null))) return full('base_compare_unmeasured');
  const unchanged = routes.filter((route) => recorded.routes[route] === digests.routes[route]);
  if (!unchanged.length) return full('every_route_changed');
  // A digest is trusted only if serving it again reproduces it: a volatile
  // token the normalization misses would otherwise decide what is compared.
  const again = await servedDigests(wpUrl, unchanged, importedRoutes);
  const unstable = unchanged.filter((route) => again.routes[route] !== recorded.routes[route]);
  if (unstable.length) return full('refetch_mismatch', { unstable });
  return { mode: 'changed', reason: 'served_digests', compare: routes.filter((route) => !unchanged.includes(route)), inherit: unchanged, digests };
}

// Visual-parity findings come from compare cells; a capture reference drift is
// computed from the capture itself and is re-measured on every evaluation.
const fromCompare = (finding) => finding.check !== 'capture_reference_drift' && measurementOf(finding) === 'visual_parity';
const routeOf = (o) => o.source_route ?? o.route;

// Completes a candidate evaluation that compared only the changed routes: the
// inherited routes' compare cells, their visual-parity occurrences and the
// compare's route coverage (capture_route_unexported) come from the base
// verbatim, so compareImports reads the same verdict as after a full compare.
export function inheritRoutes(base, result, inherit) {
  const held = new Set(inherit);
  const findings = new Map(result.findings.map((f) => [f.signature, f]));
  for (const finding of base.findings || []) {
    if (finding.check === 'capture_route_unexported') { findings.set(finding.signature, finding); continue; }
    if (!fromCompare(finding)) continue;
    const occurrences = finding.occurrences.filter((o) => routeOf(o) != null && held.has(routeOf(o)));
    if (!occurrences.length) continue;
    const mine = findings.get(finding.signature);
    findings.set(finding.signature, mine ? { ...mine, occurrences: [...mine.occurrences, ...occurrences] } : { ...finding, occurrences });
  }
  const list = [...findings.values()].sort((a, b) => a.signature.localeCompare(b.signature));
  const visual = result.routes.flatMap((route) => (held.has(route) ? base.visual : result.visual).filter((cell) => cell.route === route));
  const drifted = new Set(list.filter((f) => f.check === 'capture_reference_drift').flatMap((f) => f.occurrences.map((o) => `${o.route}@${o.width}`)));
  const coverage = (result.coverage || []).filter(({ check }) => check !== 'visual_parity' && check !== 'capture_route_unexported');
  coverage.push(...(base.coverage || []).filter(({ check }) => check === 'capture_route_unexported'));
  if (visual.length && visual.every((cell) => cell.verified && !drifted.has(`${cell.route}@${cell.width}`))) coverage.push({ check: 'visual_parity', status: 'measured' });
  return { ...result, findings: list, visual, coverage, verdict: list.some((f) => f.severity === 'blocker') ? 'findings' : 'accepted' };
}
