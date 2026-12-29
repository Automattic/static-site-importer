import path from 'node:path';
import { parse } from 'parse5';
import { devices } from 'playwright';
import { readCaptureHtml } from './capture-includes.mjs';
import { receiptRoute } from './site-metadata.mjs';

export const LISTING_CHECK = 'listing_new_post';
const DECLINED = 'wordpress_site_plan_listing_query_declined';
const { defaultBrowserType: _browserType, ...phone } = devices['iPhone 13'];
const views = [{ viewport: { width: 1440, height: 900 } }, phone];
const attrs = (node) => Object.fromEntries((node.attrs || []).map(({ name, value }) => [name, value]));
const routeKey = ({ pathname, search }) => (pathname.replace(/\/index\.html$/, '/').replace(/\/$/, '') || '/') + search;
const laterPage = (url) => /\/page\/\d+\/?$/.test(url.pathname) || [...url.searchParams].some(([key, value]) => /^(page|paged|query-\d+-page)$/.test(key) && Number(value) > 1);
const urlOf = (value, base) => {
  try { return new URL(value, base); } catch { return null; }
};

// A document that describes a profile is not evidence of a site-wide feed:
// the profile's own posts can happen to be the newest on the site.
function isProfilePage(doc) {
  const head = doc.childNodes.find((node) => node.tagName === 'html')?.childNodes.find((node) => node.tagName === 'head');
  return (head?.childNodes || []).some((node) => {
    if (node.tagName !== 'script' || attrs(node).type?.trim().toLowerCase() !== 'application/ld+json') return false;
    let data;
    try { data = JSON.parse(node.childNodes.map((child) => child.value).join('')); } catch { return false; }
    const pending = [data];
    while (pending.length) {
      const item = pending.pop();
      if (!item || typeof item !== 'object') continue;
      if ([item['@type']].flat().includes('ProfilePage')) return true;
      // Only top-level entities (including graph entries), not embedded references.
      for (const entry of Array.isArray(item) ? item : [item['@graph']]) pending.push(entry);
    }
    return false;
  });
}

function listingLinks(doc, source, portable, postRoutes) {
  const posts = new Set();
  let paginated = false;
  const visit = (node, content = false) => {
    const a = attrs(node);
    if (['aside', 'template'].includes(node.tagName) || (!content && ['header', 'footer'].includes(node.tagName)) ||
      /(?:^|[\s_-])related[\s_-]?posts?(?:$|[\s_-])/i.test(a.class || '')) return;
    if (node.tagName === 'a' && a.href) {
      for (const base of [source, portable]) {
        const url = urlOf(a.href, base);
        if (!url || (url.origin !== source.origin && url.origin !== portable.origin)) continue;
        if (laterPage(url) || (a.rel || '').split(/\s+/).includes('next')) paginated = true;
        const key = routeKey(url);
        if (postRoutes.has(key)) posts.add(postRoutes.get(key));
      }
    }
    for (const child of node.childNodes || []) visit(child, content || ['main', 'article'].includes(node.tagName));
  };
  visit(doc);
  return { posts, paginated };
}

// Discover from the frozen documents, not from the WordPress listing that
// might already have lost its links. Archive candidates come from WP's
// inventory and the capture-to-permalink mapping, not from a path convention.
function listingTargets({ captureRoot, receipt, sourceUrl, wpUrl, importedRoutes, importReport, captureRoutes }, inventory) {
  const candidates = new Map();
  const postRoutes = new Map(inventory.posts.map(({ url, id }) => [routeKey(new URL(url)), id]));
  const capturedUrls = new Map((receipt.routes || []).filter(({ path: file }) => file).map(({ path: file, url }) => [receiptRoute(file), url]));
  for (const [source, served] of importedRoutes) {
    const id = postRoutes.get(routeKey(new URL(served, wpUrl)));
    if (id == null) continue;
    postRoutes.set(routeKey(new URL(source, sourceUrl)), id);
    const url = capturedUrls.get(source);
    if (url) postRoutes.set(routeKey(new URL(url)), id);
  }
  const covered = new Set();
  const listing = {};
  const archiveRoutes = new Map(Object.entries(inventory.archives).flatMap(([kind, archives]) => archives.map(({ id, url }) => [routeKey(new URL(url)), { kind, id }])));
  const pastDates = new Set(inventory.past_dates.map((url) => routeKey(new URL(url))));
  const entry = receipt.entrypoint || 'website/index.html';
  for (const row of receipt.routes || []) {
    if (!row.path || row.accessGate) continue;
    const sourceRoute = receiptRoute(row.path);
    if (captureRoutes && !captureRoutes.has(sourceRoute)) continue;
    const source = new URL(row.url || sourceRoute, sourceUrl);
    if (laterPage(source)) continue;
    const served = new URL(importedRoutes.get(sourceRoute) ?? sourceRoute, wpUrl);
    const key = routeKey(served);
    if (pastDates.has(key)) continue;
    const archive = archiveRoutes.get(key) ?? archiveRoutes.get(routeKey(source));
    if (archive) {
      if (covered.has(archive.kind)) continue;
      covered.add(archive.kind);
      listing[archive.kind] = archive.id;
    } else {
      if (postRoutes.has(key) || postRoutes.has(routeKey(source))) continue;
      const website = path.join(captureRoot, 'website');
      const doc = parse(readCaptureHtml(website, path.join(captureRoot, row.path)));
      if (isProfilePage(doc)) continue;
      const { posts, paginated } = listingLinks(doc, source, new URL(sourceRoute, source.origin), postRoutes);
      // The inventory is newest first. A list without the newest posts shows
      // one author's, one subject's or picked posts: a new post may not belong.
      if (!inventory.posts.slice(0, 2).every(({ id }) => posts.has(id))) continue;
      if (posts.size < 2 || (!paginated && row.path === entry && posts.size < inventory.posts.length)) continue;
    }
    const declined = importReport?.diagnostics?.find((d) => (d.type === DECLINED || d.code === DECLINED) &&
      [row.path, row.path.replace(/^website\//, '')].includes(d.source_path || d.context?.source_path));
    const reason_code = declined?.context?.reason_code ?? declined?.reason_code;
    candidates.set(sourceRoute, { route: served.pathname + served.search, source_route: sourceRoute, url: served.href, reason_code });
  }
  // Use a captured archive in preference to a term/author without a capture.
  for (const [kind, archives] of Object.entries(inventory.archives)) {
    if (archives.length) listing[kind] ??= archives[0].id;
  }
  return { candidates, listing };
}

async function rpc(page, endpoint, data) {
  const response = await page.request.post(endpoint, { data, timeout: 30_000 });
  if (!response.ok()) throw new Error(`Authoring probe ${data.operation} failed: HTTP ${response.status()}`);
  return response.json();
}

async function observe(page, url, title) {
  const response = await page.goto(url, { waitUntil: 'load', timeout: 30_000 });
  if (!response?.ok()) throw new Error(`Listing unavailable: HTTP ${response?.status() ?? 'unknown'}`);
  if (new URL(page.url()).origin !== new URL(url).origin) throw new Error('Listing redirected outside the imported site');
  return page.getByText(title, { exact: true }).filter({ visible: true }).evaluateAll((matches) => matches.some((element) => {
    // Playwright's visible selector handles responsive display/visibility;
    // it also considers opacity:0 visible, though no reader can see it.
    for (let node = element; node; node = node.parentElement) {
      if (getComputedStyle(node).opacity === '0') return false;
    }
    // Cards that keep one captured position pile up: the title is there, with
    // another post's text drawn over it.
    const box = element.getBoundingClientRect();
    const own = element.textContent.trim();
    const texts = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT);
    const range = document.createRange();
    // The part of a text box its scrolling or clipping ancestors paint: links
    // in a collapsed menu keep their boxes below it, where nothing is drawn.
    // An ancestor clips only what it contains, so a positioned box escapes
    // the ones below its containing block.
    const painted = (rect, node) => {
      let { left, top, right, bottom } = rect;
      let position = 'static';
      for (; node && node !== document.body && position !== 'fixed'; node = node.parentElement) {
        const style = getComputedStyle(node);
        if (position === 'absolute' && style.position === 'static' && style.transform === 'none') continue;
        if (!['inline', 'contents'].includes(style.display)) {
          const clip = node.getBoundingClientRect();
          if (style.overflowX !== 'visible') [left, right] = [Math.max(left, clip.left), Math.min(right, clip.right)];
          if (style.overflowY !== 'visible') [top, bottom] = [Math.max(top, clip.top), Math.min(bottom, clip.bottom)];
        }
        position = style.position;
      }
      return { left, top, right, bottom, width: right - left, height: bottom - top };
    };
    for (let text = texts.nextNode(); text; text = texts.nextNode()) {
      const parent = text.parentElement;
      if (!text.data.trim() || text.data.trim() === own || element.contains(text) ||
        !parent.checkVisibility({ opacityProperty: true, visibilityProperty: true })) continue;
      range.selectNodeContents(text);
      const covers = [...range.getClientRects()].map((rect) => painted(rect, parent)).some((rect) => rect.width > 1 && rect.height > 1 &&
        Math.min(rect.right, box.right) - Math.max(rect.left, box.left) > 1 &&
        Math.min(rect.bottom, box.bottom) - Math.max(rect.top, box.top) > Math.min(rect.height, box.height) / 2);
      if (!covers) continue;
      let floating = false;
      for (let node = parent; node; node = node.parentElement) floating ||= ['fixed', 'sticky'].includes(getComputedStyle(node).position);
      if (!floating) return false;
    }
    return true;
  }));
}

// Called inside the existing authoring runtime. A publication failure is
// retried/reported by runCheck, and the shared session cleans up either way.
export async function listingNewPost({ browser, page, endpoint, inScope, ...inputs }) {
  const inventory = await rpc(page, endpoint, { operation: 'listing_inventory' });
  const { candidates, listing } = listingTargets(inputs, inventory);
  const targets = [...candidates.values()].filter(({ route, source_route }) => inScope(route, source_route));
  // Finding no listing is a measurement too: the captured pages were read.
  if (!targets.length) return { findings: [], measured: true, listings: 0 };
  const probe = await rpc(page, endpoint, { operation: 'create', listing });
  if (!probe.id || !probe.title) throw new Error('No published listing probe');
  const findings = [];
  const finding = { stage: 'editability', check: LISTING_CHECK, owner_repo: 'blocks-engine' };
  let measured = false;
  const pages = [];
  try {
    for (const view of views) pages.push(await browser.newPage(view));
    for (const { route, source_route, url, reason_code } of targets) {
      const failed = [], errors = [];
      for (const [index, view] of views.entries()) {
        const { width } = view.viewport;
        try {
          if (!await observe(pages[index], url, probe.title)) failed.push(width);
        } catch (error) {
          errors.push({ width, error: error.message });
        }
      }
      const cell = { ...finding, route, source_route };
      if (errors.length) {
        findings.push({ ...cell, measured: false, subject: 'listing_unavailable', evidence: { reasons: errors.map(({ width, error }) => `${width}px: ${error}`) } });
      } else {
        measured = true;
        if (failed.length) findings.push({ ...cell, subject: source_route, evidence: { widths: failed, ...(reason_code ? { reason_code } : {}), measure: { value: failed.length, limit: 0 } } });
      }
    }
  } finally {
    await Promise.all(pages.map((view) => view.close()));
  }
  return { findings, measured };
}
