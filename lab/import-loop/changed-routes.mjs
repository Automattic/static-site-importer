// Acceptance recompares only the routes whose served output changed (#3942).
// Every evaluation records, per route, a digest of what the imported site
// serves: its HTML with volatile tokens normalized, plus the bytes of each
// same-origin stylesheet and script it links. Acceptance computes the same
// digest on the candidate: a route whose digest matches the base's inherits the
// base's compare cells and their findings verbatim; only changed routes go
// through the frozen compare. Every route compares when the base recorded no
// digests, the site-wide inputs (global styles, assets every route links)
// changed, or an unchanged route does not reproduce its recorded digest when
// fetched again.
import { createHash } from 'node:crypto';
import { measurementOf } from './progress.mjs';

export const SERVED_DIGESTS_SCHEMA = 'import-loop/served-digests/v1';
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

const attribute = (tag, name) => {
  const match = tag.match(new RegExp(`\\s${name}\\s*=\\s*(?:"([^"]*)"|'([^']*)'|([^\\s>]+))`, 'i'));
  return match ? (match[1] ?? match[2] ?? match[3]).replace(/&amp;|&#038;/g, '&') : null;
};
// Same-origin stylesheets and scripts a page links, by URL.
export function linkedAssets(html, pageUrl) {
  const found = new Set();
  for (const [tag, name] of String(html).matchAll(/<(link|script)\b[^>]*>/gi)) {
    const value = name.toLowerCase() === 'link'
      ? (/\bstylesheet\b/i.test(attribute(tag, 'rel') || '') ? attribute(tag, 'href') : null)
      : attribute(tag, 'src');
    if (!value) continue;
    try {
      const url = new URL(value, pageUrl);
      if (url.origin === new URL(pageUrl).origin) found.add(url.href);
    } catch { /* not a URL */ }
  }
  return [...found];
}

async function fetchText(url) {
  const response = await fetch(url, { redirect: 'follow', headers: { 'cache-control': 'no-cache' }, signal: AbortSignal.timeout(30_000) });
  if (!response.ok) throw new Error(`HTTP ${response.status}`);
  return { url: response.url || String(url), text: await response.text() };
}

const assetKey = (href) => { const url = new URL(href); return url.pathname; };
const GLOBAL_STYLES = /<style\b[^>]*\bid=["']global-styles-inline-css["'][^>]*>([\s\S]*?)<\/style>/i;

// What `wpUrl` serves for each capture route (fetched at its WordPress
// permalink, `importedRoutes`): `routes[route]` is the route's digest, null
// when it did not serve. `site` digests the site-wide inputs: the global
// styles and the assets every serving route links.
export async function servedDigests(wpUrl, routes, importedRoutes = new Map(), { concurrency = 4 } = {}) {
  const origin = new URL(wpUrl).origin;
  const assets = new Map();
  const asset = (href) => {
    if (!assets.has(href)) assets.set(href, fetchText(href).then(({ text }) => sha(normalizeServed(text, origin))).catch(() => null));
    return assets.get(href);
  };
  const details = new Map();
  const queue = [...routes];
  const worker = async () => {
    for (let route = queue.shift(); route !== undefined; route = queue.shift()) {
      try {
        const page = await fetchText(new URL(importedRoutes.get(route) ?? route, wpUrl));
        const linked = linkedAssets(page.text, page.url);
        const hashes = await Promise.all(linked.map(asset));
        if (hashes.includes(null)) throw new Error('asset_unavailable');
        const files = Object.fromEntries(linked.map((href, i) => [assetKey(href), hashes[i]]).sort(([a], [b]) => a.localeCompare(b)));
        const html = normalizeServed(page.text, origin);
        details.set(route, { digest: sha(JSON.stringify([html, files])), global: sha(html.match(GLOBAL_STYLES)?.[1] ?? ''), files });
      } catch {
        details.set(route, null);
      }
    }
  };
  await Promise.all(Array.from({ length: Math.max(1, concurrency) }, worker));
  const served = [...details.values()].filter(Boolean);
  let site = null;
  if (served.length) {
    const shared = Object.entries(served[0].files).filter(([file, hash]) => served.every((d) => d.files[file] === hash)).sort(([a], [b]) => a.localeCompare(b));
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
  if (!recorded.site || recorded.site !== digests.site) return full('site_inputs_changed');
  const unchanged = routes.filter((route) => recorded.routes[route] && recorded.routes[route] === digests.routes[route]);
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
