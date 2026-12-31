// Authenticated Playwright checks; REST requests run in the owner's browser
// with its nonce, not from unauthenticated external report counters.
//
// Only what needs a rendered page or a Global Styles round trip lives here:
// the CSS each route loads, the live restyle and style ownership. Static
// theme properties (template coverage, shared shell, saved navigation,
// presets, element styles, literal style values) are measured once, by the
// plugin's block theme scorecard; checks.mjs reads its findings from the
// import report.
import { NAVIGATION_TIMEOUT_MS } from './navigation.mjs';
import { inlinedSource, themeCss, QUALITY } from './quality.mjs';
import { captureRoutes } from './checks.mjs';
import { sourceCssOrLightest, themeCssProvenance, themeCssWeight } from './source-css.mjs';

export async function themeChecks(page, wpUrl, routes, report, captureRoot, site, sourceRoutes = new Map(), tabs = Number(process.env.IMPORT_LOOP_EDITOR_TABS) || 4) {
  // The Site Editor boots in the editor pages' budget, not the tab's 10 s
  // default: it timed out on a loaded host whose editor pages all loaded.
  await page.goto(new URL('/wp-admin/site-editor.php', wpUrl).href, { waitUntil: 'load', timeout: NAVIGATION_TIMEOUT_MS });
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
  const themes = await api('/wp/v2/themes?status=active');
  if (!themes[0]?.stylesheet) throw new Error('Active theme unavailable');
  const provenance = themes[0].stylesheet_uri ? themeCssProvenance(site, themes[0].stylesheet_uri) : () => undefined;
  // Core exposes the user's Global Styles post only as a link on the active
  // theme; /wp/v2/global-styles has no collection route.
  const href = themes[0]?._links?.['wp:user-global-styles']?.[0]?.href;
  const entity = { id: href && decodeURIComponent(href).match(/global-styles\/(\d+)/)?.[1] };
  if (!entity.id) { fail('theme_live_restyle', 'No editable Global Styles entity'); return; }
  const original = await api(`/wp/v2/global-styles/${entity.id}?context=edit`);
  // Imported routes share the editor's origin, not its authenticated session.
  const frontContext = await page.context().browser().newContext();
  // Measures every route on its own load, a few at once, in route order. The
  // site serves several requests in parallel, as for the editor pages.
  const onRoutes = async (measure) => {
    const results = new Array(routes.length);
    let next = 0;
    await Promise.all(Array.from({ length: Math.min(routes.length, tabs) }, async () => {
      const front = await frontContext.newPage();
      while (next < routes.length) {
        const at = next++;
        await front.goto(new URL(routes[at], wpUrl).href, { timeout: NAVIGATION_TIMEOUT_MS });
        results[at] = await measure(front);
      }
      await front.close();
    }));
    return results;
  };
  const snapshot = (front) => front.evaluate(() => {
    const nodes = [document.body, ...document.querySelectorAll('main p, main h1, main a, main button, .wp-block-button__link')];
    return nodes.slice(0, 60).map((n) => { const s = getComputedStyle(n); return [s.backgroundColor, s.color, s.fontFamily]; });
  });
  try {
    // The CSS each route loads and its styles, before the restyle below
    // changes Global Styles.
    const before = await onRoutes(async (front) => ({
      styles: await snapshot(front),
      shop: await front.evaluate(() => document.body.classList.contains('post-type-archive-product')),
      css: await front.evaluate(async () => {
        // A loaded site server can drop a connection; that says nothing about
        // the file, so ask again before giving up.
        const size = async (href, retries = 2) => {
          try { return (await (await fetch(href)).arrayBuffer()).byteLength; } catch (error) {
            if (!retries) throw error;
            await new Promise((resolve) => setTimeout(resolve, 500));
            return size(href, retries - 1);
          }
        };
        return [
          ...await Promise.all([...document.querySelectorAll('link[rel=stylesheet]')].map(async (l) => ({ href: l.href, bytes: await size(l.href) }))),
          ...[...document.querySelectorAll('style')].map((s) => ({ id: s.id, runtime: s.hasAttribute('data-wp-hash'), css: s.textContent })),
        ];
      }),
    }));
    // The source pages that list products, which a generated shop page stands for.
    const listings = async () => {
      const pages = [];
      for (let number = 1, batch = { length: 100 }; batch.length === 100; number++) {
        batch = await api(`/wp/v2/pages?context=edit&per_page=100&page=${number}&_fields=link,content`).catch((error) => { if (number === 1) throw error; return []; });
        pages.push(...batch);
      }
      return pages.filter((p) => p.content.raw.includes('<!-- wp:woocommerce/product-collection ')).map((p) => new URL(p.link).pathname).map((route) => sourceRoutes.get(route) ?? route);
    };
    const productPages = before.some(({ shop }) => shop) ? await listings() : [];
    const sourcePages = captureRoutes(captureRoot);
    routes.forEach((route, at) => {
      const evidence = themeCssWeight(themeCss(before[at].css.map(({ css, ...sheet }) => (css === undefined ? sheet : { ...sheet, ...inlinedSource(css, wpUrl), bytes: Buffer.byteLength(css) })), provenance), sourceCssOrLightest(captureRoot, sourceRoutes.get(route) ?? route, sourcePages, before[at].shop ? productPages : []));
      if (evidence.kb > evidence.limit_kb) report({ stage: 'theme', check: 'theme_css_weight', owner_repo: evidence.measured_owner ?? 'blocks-engine', subject: 'theme_css_weight', route, evidence });
    });
    const styles = restyledStyles(original.styles);
    await api(`/wp/v2/global-styles/${entity.id}`, 'POST', { styles });
    // Style ownership: after the restyle, each visible text element's color
    // and font must come from WordPress, either following Global Styles
    // (text, heading, link and button elements) or set by a block's own
    // settings (a has-*-color / has-*-font-family class or inline style on it
    // or a block around it). What is left is styled by imported CSS that
    // Global Styles cannot reach. The unowned share is measured against a
    // limit, so a fix that moves part of the design into WordPress shows as
    // progress.
    const after = await onRoutes(async (front) => ({ styles: await snapshot(front), owned: await front.evaluate(styleOwnership) }));
    routes.forEach((route, at) => {
      const { owned } = after[at];
      if (owned.total && owned.unowned / owned.total > QUALITY.unowned_style_share) report({ stage: 'theme', check: 'theme_style_ownership', owner_repo: 'blocks-engine', subject: 'theme_style_ownership', route, evidence: { ...owned, measure: { value: Math.round((owned.unowned / owned.total) * 1000) / 1000, limit: QUALITY.unowned_style_share } } });
    });
    for (const evidence of liveRestyleFailures(routes, before.map((b) => b.styles), after.map((a) => a.styles))) fail('theme_live_restyle', evidence);
  } finally {
    await api(`/wp/v2/global-styles/${entity.id}`, 'POST', { styles: original.styles, settings: original.settings });
    await frontContext.close();
  }
}

// The Global Styles `styles` the restyle saves: new root, heading, link and
// button values over the given ones, which are left unchanged. WordPress prints
// each h1-h6 rule after the shared heading rule at the same specificity, so a
// level with its own colour or font only follows when it is restyled too.
export function restyledStyles(original) {
  const { color, typography, elements, ...rest } = structuredClone(original || {});
  const heading = (element) => ({ ...element, color: { ...element?.color, text: '#f0c419' }, typography: { ...element?.typography, fontFamily: 'monospace' } });
  return {
    ...rest,
    color: { ...color, background: '#132435', text: '#e1d2c3' },
    typography: { ...typography, fontFamily: 'monospace' },
    elements: {
      ...elements,
      link: { color: { text: '#bada55' } },
      button: { color: { background: '#bada55', text: '#132435' } },
      ...Object.fromEntries(['heading', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6'].map((name) => [name, heading(elements?.[name])])),
    },
  };
}

// Each route's observed [background, color, font] lists, body first, before
// and after the restyle: a route fails when its body does not take the
// restyled root values or nothing on it changed.
//
// Global Styles states the root design most routes share. A route whose body
// painted differently before the restyle is a page with its own design, such
// as a standalone page with its own body rule, which the engine keeps above
// Global Styles (blocks-engine#7961, issue #3650); visual parity measures
// whether that design is faithful. Such a route only has to change. Without a
// body more than half the routes share, every route has to follow.
export function liveRestyleFailures(routes, before, after) {
  const counts = new Map();
  for (const snapshot of before) counts.set(JSON.stringify(snapshot[0]), (counts.get(JSON.stringify(snapshot[0])) ?? 0) + 1);
  const [shared, count] = [...counts].sort((a, b) => b[1] - a[1])[0] ?? [];
  const ownDesign = (i) => count > before.length / 2 && JSON.stringify(before[i][0]) !== shared;
  const failures = [];
  for (let i = 0; i < after.length; i++) {
    const followed = after[i][0]?.[0] === 'rgb(19, 36, 53)' && after[i][0]?.[1] === 'rgb(225, 210, 195)' && after[i][0]?.[2].includes('monospace');
    if ((!followed && !ownDesign(i)) || JSON.stringify(before[i]) === JSON.stringify(after[i])) failures.push({ route: routes[i], before: before[i], after: after[i] });
  }
  return failures;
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
      // Core's Highlight format colours a text run. The editor changes it
      // there, and a link inside follows when it shows that colour.
      if (prop === 'color' && at.matches('mark.has-inline-color') && getComputedStyle(at).color === getComputedStyle(n).color) return true;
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
