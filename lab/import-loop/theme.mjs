// Authenticated Playwright checks; REST requests run in the owner's browser
// with its nonce, not from unauthenticated external report counters.
import { styleTokens, themeCss, QUALITY } from './quality.mjs';
import { sourceCss, themeCssWeight } from './source-css.mjs';
// Each area's chrome is template-owned: every template references one of the
// area's parts, and every part of the area serves some template. A route
// that presents the site's header or footer its own way (a landing page's
// call to action) renders its own variant part from its own template, so an
// area may have several parts. No page carries a header or footer copy.
export function shellFindings(templates, parts, pages) {
  const findings = [];
  const references = (t) => [...t.content.raw.matchAll(/<!-- wp:template-part (\{[^]*?\}) \/?-->/g)].map((m) => { try { return JSON.parse(m[1]).slug; } catch { return null; } });
  for (const area of ['header', 'footer']) {
    const shared = parts.filter((p) => p.area === area || p.slug === area).map((p) => p.slug);
    const missing = templates.filter((t) => !references(t).some((slug) => shared.includes(slug))).map((t) => t.slug);
    const unreferenced = shared.filter((slug) => !templates.some((t) => references(t).includes(slug)));
    if (!shared.length || missing.length || unreferenced.length) findings.push(['theme_shared_shell', { area, parts: shared, templates_missing: missing, unreferenced }]);
    if (pages.some((p) => new RegExp(`<${area}[ >]`, 'i').test(p.content.raw))) findings.push(['theme_page_shell_copy', area]);
  }
  return findings;
}
// The source's page types, as the import's site plan materialized them: each
// plan page's post type, the taxonomy archives it bound to native terms, and
// the listing routes WordPress serves natively (posts index, shop). SSI's site
// plan decides which templates materialize, so these findings are SSI's.
export function sitePlan(importReport, receipt) {
  const pages = (importReport?.source_of_truth?.desired?.pages || [])
    .filter((p) => typeof p?.route === 'string')
    .map(({ route, post_type: postType, slug }) => ({ route, post_type: postType || 'page', slug: slug || '' }));
  const archives = [...(receipt?.applied?.taxonomy_entities || []), ...(importReport?.materialization_receipt?.applied?.taxonomy_entities || [])]
    .map((e) => ({ route: e?.archive_route || e?.archive?.source_route, taxonomy: e?.taxonomy, slug: e?.slug }))
    .filter((a) => a.route && a.taxonomy && a.slug);
  return { pages, archives };
}

const routeKey = (route) => route.replace(/(^|\/)index\.html$/, '/').replace(/(.)\/$/, '$1');
const routeSlug = (route) => routeKey(route).split('/').pop().replace(/\.html?$/, '') || 'home';

// One route's page type: the templates that serve that type from a template of
// its own (more specific `<slug>-*` matches count too) and the template lookups
// WordPress resolves for it, in order. A lookup marked `exact` counts only when
// it resolves to its own slug (a static front page falls through to its page).
// A route the plan does not name is a page: a static site's default.
function routeType(route, plan) {
  const key = routeKey(route);
  const front = key === '/';
  if (plan.posts_index && routeKey(plan.posts_index) === key) return { page_type: 'posts_index', expected: front ? ['front-page', 'home'] : ['home'], lookups: [{ slug: front ? 'front-page' : 'home' }] };
  if (plan.shop && routeKey(plan.shop) === key) return { page_type: 'shop', expected: ['archive-product'], lookups: [{ slug: 'archive-product' }] };
  const archive = (plan.archives || []).find((a) => routeKey(a.route) === key);
  if (archive) {
    const base = { category: 'category', post_tag: 'tag' }[archive.taxonomy] || `taxonomy-${archive.taxonomy}`;
    return { page_type: `taxonomy:${archive.taxonomy}`, expected: [base, ...(base.startsWith('taxonomy-') ? ['taxonomy'] : []), 'archive'], lookups: [{ slug: `${base}-${archive.slug}`, template_prefix: base }] };
  }
  const page = (plan.pages || []).find((p) => routeKey(p.route) === key) || { post_type: 'page', slug: '' };
  const slug = page.slug || routeSlug(route);
  if (page.post_type === 'page') return { page_type: 'page', expected: [...(front ? ['front-page'] : []), 'page', 'singular'], lookups: [...(front ? [{ slug: 'front-page', exact: true }] : []), { slug: `page-${slug}`, template_prefix: 'page' }] };
  const base = `single-${page.post_type}`;
  return { page_type: page.post_type, expected: [base, ...(page.post_type === 'post' ? ['single'] : [])], lookups: [{ slug: `${base}-${slug}`, template_prefix: base }] };
}

const servesType = (expected, slug) => !!slug && expected.some((e) => slug === e || slug.startsWith(`${e}-`));

// Per page type: its routes, the templates expected to serve it (template
// hierarchy, generic fallbacks such as `index` excluded) and whether the theme
// provides one. `templates` are the theme's template slugs.
export function pageTypes(routes, plan = {}, templates = []) {
  const types = new Map();
  for (const route of routes) {
    const { page_type: pageType, expected, lookups } = routeType(route, plan);
    const type = types.get(pageType) || { page_type: pageType, routes: [], expected: [], lookups: {}, provided: false };
    type.routes.push(route);
    for (const slug of expected) if (!type.expected.includes(slug)) type.expected.push(slug);
    type.lookups[route] = lookups;
    types.set(pageType, type);
  }
  for (const type of types.values()) type.provided = templates.some((slug) => servesType(type.expected, slug));
  return [...types.values()];
}

// WordPress's template hierarchy for a lookup slug (get_template_hierarchy),
// for the slugs pageTypes asks about.
export function templateHierarchy(slug, prefix = '') {
  if (slug === 'front-page') return ['front-page', 'home', 'index'];
  const hierarchy = [slug];
  if (prefix) {
    const [type] = prefix.split('-');
    if (![slug, type].includes(prefix)) hierarchy.push(prefix);
    if (slug !== type) hierarchy.push(type);
  } else {
    const match = slug.match(/^(author|category|archive|tag|page)-.+$/);
    if (match) hierarchy.push(match[1]);
  }
  if (/^(author|taxonomy|category|tag)/.test(slug)) hierarchy.push('archive');
  if (/^(single|page)/.test(slug)) hierarchy.push('singular');
  return [...hierarchy, 'index'];
}

// The template the theme's own templates resolve for a lookup, as
// /wp/v2/templates/lookup does: the first hierarchy slug the theme provides.
export const templateFallback = (templates) => ({ slug, template_prefix: prefix }) => templateHierarchy(slug, prefix).find((s) => templates.includes(s)) || null;

// The template each route resolves to: its first lookup that applies.
export async function resolveRoutes(types, resolve) {
  const resolved = {};
  for (const type of types) {
    for (const route of type.routes) {
      resolved[route] = null;
      for (const lookup of type.lookups[route]) {
        const slug = await resolve(lookup);
        if (lookup.exact && slug !== lookup.slug) continue;
        resolved[route] = slug || null;
        break;
      }
    }
  }
  return resolved;
}

// A page type whose routes WordPress serves from a generic fallback (or from no
// template) cannot be edited in one place: one finding per page type.
export function coverageFindings(types, resolved) {
  return types.flatMap(({ page_type: pageType, routes, expected }) => {
    const failing = routes.filter((route) => !servesType(expected, resolved[route]));
    return failing.length ? [['theme_template_coverage', { page_type: pageType, routes: failing, expected, resolved: Object.fromEntries(failing.map((route) => [route, resolved[route] ?? null])) }]] : [];
  });
}

// The listing routes WordPress serves natively for the plan's posts and
// products: the posts index (Reading settings) and WooCommerce's shop page.
async function listingRoutes(api, plan) {
  const listing = {};
  const pagePath = async (id) => (Number(id) > 0 ? new URL((await api(`/wp/v2/pages/${Number(id)}`)).link).pathname : null);
  if (plan.pages.some((p) => p.post_type === 'post')) {
    const settings = await api('/wp/v2/settings');
    listing.posts_index = settings.show_on_front === 'posts' ? '/' : await pagePath(settings.page_for_posts);
  }
  if (plan.pages.some((p) => p.post_type === 'product')) {
    // WooCommerce's settings API holds the shop page; without it the shop is
    // left unclassified rather than guessed from a route.
    try { listing.shop = await pagePath((await api('/wc/v3/settings/products/woocommerce_shop_page_id')).value); } catch { /* WooCommerce settings API unavailable */ }
  }
  return listing;
}

export async function themeChecks(page, wpUrl, routes, report, captureRoot, coverage) {
  await page.goto(new URL('/wp-admin/site-editor.php', wpUrl).href, { waitUntil: 'load' });
  await page.waitForFunction(() => window.wp?.apiFetch, null, { timeout: 120_000 });
  // apiFetch rejects with a plain REST error object, which Playwright reduces
  // to "Object": surface its path, code and message instead.
  const api = async (pathname, method = 'GET', data) => {
    const result = await page.evaluate(async ({ pathname, method, data }) => {
      try { return { ok: await window.wp.apiFetch({ path: pathname, method, data }) }; } catch (error) { return { error: { path: pathname, method, code: error?.code, status: error?.data?.status, message: error?.message } }; }
    }, { pathname, method, data });
    if (result.error) throw new Error(`apiFetch ${JSON.stringify(result.error)}`);
    return result.ok;
  };
  const fail = (check, evidence) => report({ stage: 'theme', check, owner_repo: 'blocks-engine', subject: check, evidence });
  const templates = await api('/wp/v2/templates?context=edit&per_page=100');
  const parts = await api('/wp/v2/template-parts?context=edit&per_page=100');
  const pages = await api('/wp/v2/pages?context=edit&per_page=100');
  const navigation = await api('/wp/v2/navigation?context=edit&per_page=100');
  // Template coverage: every source page type is served by a template of its
  // own, as WordPress resolves it. Without an import report every route is a page.
  const plan = coverage?.plan || { pages: [], archives: [] };
  const types = pageTypes(coverage?.routes || routes, { ...plan, ...await listingRoutes(api, plan) }, templates.map((t) => t.slug));
  const resolved = await resolveRoutes(types, async ({ slug, template_prefix: prefix }) => (await api(`/wp/v2/templates/lookup?${new URLSearchParams({ slug, ...(prefix ? { template_prefix: prefix } : {}) })}`))?.slug || null);
  for (const [check, evidence] of coverageFindings(types, resolved)) report({ stage: 'theme', check, owner_repo: 'static-site-importer', subject: evidence.page_type, evidence });
  for (const [check, evidence] of shellFindings(templates, parts, pages)) fail(check, evidence);
  const menus = [...templates, ...parts, ...pages].flatMap((p) => [...p.content.raw.matchAll(/<!-- wp:navigation\b([^]*?)-->/g)].map((m) => m[1]));
  if (!menus.length || menus.some((m) => !navigation.some((n) => m.includes(`"ref":${n.id}`)))) fail('theme_saved_navigation', { menus, saved: navigation.map((n) => n.id) });
  const tokens = styleTokens([...templates, ...parts, ...pages].map((p) => p.content.raw).join('\n'));
  if (tokens.share > QUALITY.literal_share) fail('theme_literal_style', { ...tokens, threshold: QUALITY.literal_share, measure: { value: tokens.share, limit: QUALITY.literal_share } });
  const themes = await api('/wp/v2/themes?status=active');
  const theme = themes[0]?.stylesheet;
  if (!theme) throw new Error('Active theme unavailable');
  const current = await api(`/wp/v2/global-styles/themes/${encodeURIComponent(theme)}`);
  const settings = current.settings || {};
  const presets = [settings.color?.palette, settings.typography?.fontFamilies, settings.typography?.fontSizes, settings.spacing?.spacingSizes];
  if (presets.some((p) => !p || !Object.keys(p).length)) fail('theme_presets', settings);
  if (['link', 'button', 'heading'].some((name) => !current.styles?.elements?.[name])) fail('theme_element_styles', current.styles?.elements);
  // Core exposes the user's Global Styles post only as a link on the active
  // theme; /wp/v2/global-styles has no collection route.
  const href = themes[0]?._links?.['wp:user-global-styles']?.[0]?.href;
  const entity = { id: href && decodeURIComponent(href).match(/global-styles\/(\d+)/)?.[1] };
  if (!entity.id) { fail('theme_live_restyle', 'No editable Global Styles entity'); return; }
  const original = await api(`/wp/v2/global-styles/${entity.id}?context=edit`);
  // The editor page owns a browser.newPage() context, which cannot open more
  // pages: observe the front end in a sibling context with the same session.
  const frontContext = await page.context().browser().newContext({ storageState: await page.context().storageState() });
  const front = await frontContext.newPage();
  const observe = async () => {
    const snapshots = [];
    for (const route of routes) {
      await front.goto(new URL(route, wpUrl).href);
      snapshots.push(await front.evaluate(() => {
        const nodes = [document.body, ...document.querySelectorAll('main p, main h1, main a, main button, .wp-block-button__link')];
        return nodes.slice(0, 60).map((n) => { const s = getComputedStyle(n); return [s.backgroundColor, s.color, s.fontFamily]; });
      }));
    }
    return snapshots;
  };
  try {
    // The CSS each route loads, before the restyle below changes Global Styles.
    for (const route of routes) {
      await front.goto(new URL(route, wpUrl).href);
      const css = themeCss(await front.evaluate(async () => [
        ...await Promise.all([...document.querySelectorAll('link[rel=stylesheet]')].map(async (l) => ({ href: l.href, bytes: (await (await fetch(l.href)).text()).length }))),
        ...[...document.querySelectorAll('style')].map((s) => ({ id: s.id, bytes: s.textContent.length })),
      ]));
      const evidence = themeCssWeight(css, sourceCss(captureRoot, route));
      if (evidence.kb > evidence.limit_kb) report({ stage: 'theme', check: 'theme_css_weight', owner_repo: 'blocks-engine', subject: 'theme_css_weight', route, evidence });
    }
    const before = await observe();
    const styles = structuredClone(original.styles || {});
    styles.color = { ...styles.color, background: '#132435', text: '#e1d2c3' };
    styles.typography = { ...styles.typography, fontFamily: 'monospace' };
    styles.elements = { ...styles.elements, link: { color: { text: '#bada55' } }, button: { color: { background: '#bada55', text: '#132435' } }, heading: { ...styles.elements?.heading, color: { text: '#f0c419' }, typography: { ...styles.elements?.heading?.typography, fontFamily: 'monospace' } } };
    await api(`/wp/v2/global-styles/${entity.id}`, 'POST', { styles });
    const after = await observe();
    // Style ownership: after the restyle, each visible text element's color
    // and font must come from WordPress, either following Global Styles
    // (text, heading, link and button elements) or set by a block's own
    // settings (a has-*-color / has-*-font-family class or inline style on it
    // or a block around it). What is left is styled by imported CSS that
    // Global Styles cannot reach. The unowned share is measured against a
    // limit, so a fix that moves part of the design into WordPress shows as
    // progress.
    for (const route of routes) {
      await front.goto(new URL(route, wpUrl).href);
      const owned = await front.evaluate(styleOwnership);
      if (owned.total && owned.unowned / owned.total > QUALITY.unowned_style_share) report({ stage: 'theme', check: 'theme_style_ownership', owner_repo: 'blocks-engine', subject: 'theme_style_ownership', route, evidence: { ...owned, measure: { value: Math.round((owned.unowned / owned.total) * 1000) / 1000, limit: QUALITY.unowned_style_share } } });
    }
    for (let i = 0; i < after.length; i++) {
      if (after[i][0]?.[0] !== 'rgb(19, 36, 53)' || after[i][0]?.[1] !== 'rgb(225, 210, 195)' || !after[i][0]?.[2].includes('monospace') || JSON.stringify(before[i]) === JSON.stringify(after[i])) fail('theme_live_restyle', { route: routes[i], before: before[i], after: after[i] });
    }
  } finally {
    await api(`/wp/v2/global-styles/${entity.id}`, 'POST', { styles: original.styles, settings: original.settings });
    await frontContext.close();
  }
}

// Runs in the page after the restyle above. Counts each visible text
// element's color and font as owned when it shows the restyled value or a
// block setting explains it, and samples the unowned ones by tag and class so
// a Cook can find the CSS that holds them.
export function styleOwnership() {
  const expected = { text: 'rgb(225, 210, 195)', heading: 'rgb(240, 196, 25)', link: 'rgb(186, 218, 85)', button: 'rgb(19, 36, 53)' };
  const root = document.querySelector('.wp-site-blocks') || document.body;
  const set = (n, prop) => {
    for (let at = n; at && at !== root.parentElement; at = at.parentElement) {
      const cls = typeof at.className === 'string' ? at.className : '';
      const style = at.getAttribute?.('style') || '';
      if (prop === 'color' && (/\bhas-[\w-]*(text|link)-color\b|\bhas-text-color\b/.test(cls) || /(^|;)\s*color\s*:/i.test(style))) return true;
      if (prop === 'font' && (/\bhas-[\w-]*font-family\b/.test(cls) || /font-family\s*:/i.test(style))) return true;
    }
    return false;
  };
  const rgb = (c) => { const m = c.match(/color\(srgb ([\d.]+) ([\d.]+) ([\d.]+)/); return m ? `rgb(${m.slice(1, 4).map((v) => Math.round(v * 255)).join(', ')})` : c.replace(/rgba\((\d+), (\d+), (\d+), 1\)/, 'rgb($1, $2, $3)'); };
  const kind = (n) => (n.matches('.wp-block-button__link, .wp-element-button') ? 'button' : n.matches('a') ? 'link' : n.matches('h1,h2,h3,h4,h5,h6') ? 'heading' : 'text');
  const nodes = [...root.querySelectorAll('h1,h2,h3,h4,h5,h6,p,li,a,blockquote,figcaption,.wp-block-button__link')]
    .filter((n) => n.getClientRects().length && [...n.childNodes].some((c) => c.nodeType === 3 && c.textContent.trim()))
    .slice(0, 400);
  let total = 0, unowned = 0;
  const byKind = {}, sample = [];
  for (const n of nodes) {
    const k = kind(n), cs = getComputedStyle(n);
    for (const [prop, ok] of [['color', rgb(cs.color) === expected[k]], ['font', /monospace/i.test(cs.fontFamily)]]) {
      total++;
      if (ok || set(n, prop)) continue;
      unowned++;
      byKind[`${k}.${prop}`] = (byKind[`${k}.${prop}`] || 0) + 1;
      if (sample.length < 12) sample.push({ tag: n.tagName.toLowerCase(), class: String(n.className).slice(0, 160), prop, value: prop === 'color' ? cs.color : cs.fontFamily.slice(0, 60) });
    }
  }
  return { total, unowned, by_kind: byKind, sample };
}
