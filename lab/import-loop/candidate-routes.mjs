// Compare visits the imported site at the capture's own route. WordPress can
// serve that page only at its permalink (a tag archive at /tag/<slug>/), so
// the capture route answers 404 while the page is there. The client has no
// option for this: `servedCandidates` finds those routes, and as a `--import`
// preload (playwright.mjs) this module sends the client's navigations to the
// permalink. The reported route stays the capture's.
//
// It also compares a fixed-width source like for like. A phone lays out a
// source that declares `width=1100` 1100px wide, but the import keeps core's
// `width=device-width` and its receipt names the loss (#2504), so on a phone
// every position would differ for that one reason. For those pages
// (`fixedViewports`) the client's phone pages get the source's viewport, and
// the layout visitors are really served is recorded for the advisory.
//
// On a route with a login form (`forms`), the imported page is compared as
// login-form.mjs says, and its decision is recorded.
import fs from 'node:fs';
import { createRequire } from 'node:module';
import { parse } from 'parse5';
import { readCaptureHtml } from './capture-includes.mjs';
import { routeDocument } from './lib.mjs';
import { acceptLoginForm } from './login-form.mjs';
import { receiptRoute } from './site-metadata.mjs';

// What core's _block_template_viewport_meta_tag() prints.
const CORE_VIEWPORT = '<meta name="viewport" content="width=device-width, initial-scale=1" />';

const viewportOf = (node) => {
  const attrs = Object.fromEntries((node.attrs || []).map(({ name, value }) => [name, value]));
  if (node.tagName === 'meta' && attrs.name?.trim().toLowerCase() === 'viewport') return attrs.content ?? '';
  // The last declaration wins, as in browsers.
  return (node.childNodes || []).reduce((found, child) => viewportOf(child) ?? found, null);
};

// Capture route → { content, width }, only where the source declares a numeric
// viewport width and the import receipt names that page's viewport as lost.
export function fixedViewports(receipt, website) {
  const lost = (receipt?.completed?.viewport_metadata?.diagnostics || [])
    .filter(({ reason_code }) => reason_code === 'viewport_metadata_not_core_default').flatMap(({ source_paths }) => source_paths || []);
  const found = new Map();
  for (const route of new Set(lost.filter(Boolean).map(receiptRoute))) {
    const file = routeDocument(website, route);
    const content = file && viewportOf(parse(readCaptureHtml(website, file)));
    const width = Number(content?.match(/(?:^|[,;\s])width\s*=\s*(\d+(?:\.\d+)?)\s*(?=$|[,;\s])/i)?.[1]);
    if (width > 0) found.set(route, { content, width });
  }
  return found;
}

const status = async (url) => {
  try {
    const response = await fetch(url, { redirect: 'follow', signal: AbortSignal.timeout(30_000) });
    await response.body?.cancel();
    return response.status;
  } catch { return null; }
};

// Capture-route URL → permalink URL, only where the first answers 404 and the
// second serves. Every other route is compared exactly where compare looks: a
// page that is missing at both stays a 404.
export async function servedCandidates(wpUrl, routes, importedRoutes) {
  const served = {};
  for (const route of routes) {
    const permalink = importedRoutes.get(route);
    if (permalink == null || permalink === route) continue;
    const from = new URL(route, wpUrl).href, to = new URL(permalink, wpUrl).href;
    if (await status(from) !== 404) continue;
    const answer = await status(to);
    if (answer >= 200 && answer < 300) served[from] = to;
  }
  return served;
}

// A client command (playwright.mjs clientCommand) that visits the pages `file`
// maps: `routes` (URL → permalink URL), `viewports` (URL → fixedViewports entry),
// the `source` URL no page may request, the `record` file for served layouts,
// and `forms` (URL → route) with the `website` they were captured in and their own record.
export const withCandidateRoutes = ([program, wrapper, entry, ...args], file) => [program, wrapper, entry, '--candidate-routes', file, ...args];

// Patch the Playwright the client itself resolves, before the client loads it.
const { IMPORT_LOOP_CANDIDATE_ROUTES: file, IMPORT_LOOP_CLIENT_ENTRY: entry } = process.env;
if (file && entry) {
  const { routes, viewports, source, record, forms = {}, website, formRecord } = JSON.parse(fs.readFileSync(file, 'utf8'));
  const served = new Map(Object.entries(routes)), fixed = new Map(Object.entries(viewports)), logins = new Map(Object.entries(forms)), decisions = new Map();
  const { chromium } = createRequire(entry)('playwright');
  const launch = chromium.launch.bind(chromium);
  const layouts = new Map();
  chromium.launch = async (...args) => {
    const browser = await launch(...args);
    const newPage = browser.newPage.bind(browser);
    // The layout the import serves this phone, or null when it can't be read or
    // doesn't carry core's viewport: the page is then compared as served.
    const servedLayout = async (url, options) => {
      const page = await newPage(options);
      try {
        await page.route((to) => to.origin === new URL(source).origin, (request) => request.abort());
        const response = await page.goto(url, { waitUntil: 'load', timeout: 60_000 });
        if (!response.ok() || !(await response.text()).includes(CORE_VIEWPORT)) return null;
        return { url: page.url(), ...await page.evaluate(() => ({ layout_width: document.documentElement.clientWidth, scroll_width: document.documentElement.scrollWidth })) };
      } catch { return null; } finally { await page.close(); }
    };
    browser.newPage = async (options, ...more) => {
      const page = await newPage(options, ...more);
      const navigate = page.goto.bind(page);
      let form = null;
      const goto = async (...to) => {
        const response = await navigate(...to);
        if (form && response?.ok()) {
          const width = page.viewportSize()?.width, profile = options?.isMobile ? 'mobile' : 'desktop';
          const decision = await acceptLoginForm(page, () => newPage(options), { website, route: form });
          decisions.set(`${form}@${width}@${profile}`, { route: form, width, profile, ...decision });
          fs.writeFileSync(formRecord, JSON.stringify([...decisions.values()]));
        }
        return response;
      };
      // Navigation URL → viewport content to compare it with.
      const applied = new Map();
      page.goto = async (url, ...rest) => {
        const asked = URL.parse(url)?.href, to = served.get(asked) ?? url;
        form = logins.get(asked) ?? null;
        const viewport = fixed.get(asked), width = page.viewportSize()?.width;
        // Only a phone browser reads the tag; a wider screen fits the source's width.
        if (!options?.isMobile || !viewport || !(width < viewport.width)) return goto(to, ...rest);
        const key = `${asked}@${width}`;
        if (!layouts.has(key)) {
          const layout = await servedLayout(to, { ...options, viewport: page.viewportSize() });
          layouts.set(key, layout && { asked, width, ...layout });
          fs.writeFileSync(record, JSON.stringify([...layouts.values()].filter(Boolean)));
        }
        const layout = layouts.get(key);
        if (!layout) return goto(to, ...rest);
        if (!applied.size) await page.route((request) => applied.has(request.href), async (route) => {
          const request = route.request();
          if (!request.isNavigationRequest() || request.frame() !== page.mainFrame()) return route.fallback();
          const response = await route.fetch();
          const content = applied.get(request.url()).replace(/&/g, '&amp;').replace(/"/g, '&quot;');
          await route.fulfill({ response, body: (await response.text()).replace(CORE_VIEWPORT, () => `<meta name="viewport" content="${content}" />`) });
        });
        applied.set(layout.url, viewport.content);
        return goto(layout.url, ...rest);
      };
      return page;
    };
    return browser;
  };
}
