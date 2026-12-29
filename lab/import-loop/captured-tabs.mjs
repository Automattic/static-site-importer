// tabs_do_not_switch: the source's tabs still switch on the imported front
// end. Labels and panel text come from the capture's interaction-states.json,
// or from the captured page's own ARIA tabs when that recorded fewer states
// than the page has panels, so the check does not depend on which block or
// markup the import used. One page load per route, one click per state.
import fs from 'node:fs';
import path from 'node:path';
import { chromium } from 'playwright';
import { readCaptureHtml } from './capture-includes.mjs';
import { CAPTURE_ORIGIN, serveCapture } from './capture-pages.mjs';
import { routeDocument } from './lib.mjs';
import { NAVIGATION_TIMEOUT_MS } from './navigation.mjs';

const CHECK = 'tabs_do_not_switch';
export const EVIDENCE = 'interaction-states.json';
const SETTLE_MS = 2_000;
// Stands for a visible image, video, frame or field in countVisible().
export const MEDIA = '\u0000media';

// Widths at which the captured page is searched for ARIA tab sets.
const WIDTHS = [1440, 390];

// Each captured page's components. A component several pages share is a `ref`
// into `sharedComponents`; one that does not resolve is listed in
// `unresolved`, because nothing says what it was.
export function capturedComponents(report) {
  if (!Array.isArray(report?.pages)) throw new Error(`${EVIDENCE} has no pages`);
  return report.pages.map(({ sourceUrl, components }) => {
    const unresolved = [];
    const recorded = (components || []).flatMap((component) => {
      if (component.ref == null) return [component];
      if (Object.hasOwn(report.sharedComponents || {}, component.ref)) return [report.sharedComponents[component.ref]];
      unresolved.push(component.ref);
      return [];
    });
    return { sourceUrl, recorded, unresolved };
  });
}

// In a blank page: each state's label and its panel's texts. A
// label is the one recorded with the state, else the text of the state's tab
// in the captured tablist (`tab-<index>`, or the trigger that led to it).
function readStates({ component, document: html }) {
  const parse = (markup) => new DOMParser().parseFromString(markup || '', 'text/html');
  const captured = parse(html);
  const query = (root, selector) => { try { return selector ? root.querySelector(selector) : null; } catch { return null; } };
  const nameOf = (el) => (el?.getAttribute('aria-label') || el?.textContent || '').replace(/\s+/g, ' ').trim();
  const norm = (text) => text.replace(/\s+/g, '').toLowerCase();
  const panels = component.states.map((state) => ({ state, id: String(state.id ?? state.name ?? ''), doc: parse(state.html) }));
  // A panel the source had not mounted is recorded as the tablist's container.
  const holdsTabs = ({ doc }) => !doc.body.firstElementChild?.matches('[role="tabpanel"]') && doc.querySelector('[role="tablist"]');
  const tablists = [query(captured, component.selector), ...panels.filter(holdsTabs).map(holdsTabs)].filter(Boolean);
  const states = panels.map((panel) => {
    const { state, id, doc } = panel;
    const index = id.match(/^tab-(\d+)$/)?.[1];
    const trigger = component.transitions?.find(({ to }) => to === id)?.trigger?.selector ?? state.evidence?.trigger?.selector;
    const tab = (index == null ? null : tablists.map((list) => list.querySelectorAll('[role="tab"]')[index]).find(Boolean)) ?? query(captured, trigger);
    const texts = [];
    if (!holdsTabs(panel)) {
      const walker = doc.createTreeWalker(doc.body, NodeFilter.SHOW_TEXT);
      while (walker.nextNode()) if (!walker.currentNode.parentElement.closest('script,style,template,noscript')) texts.push(norm(walker.currentNode.data));
    }
    return { id, label: nameOf(tab) || state.evidence?.trigger?.label || '', texts: [...new Set(texts)].filter((t) => t.length > 2) };
  });
  // A set's resting state has no trigger and no panel of its own.
  return states.filter(({ id, label, texts }) => label || texts.length || id !== 'initial');
}

// In the captured page, rendered with its styles: each ARIA tab set a visitor
// sees at this width whose panels are in the document and partly hidden, as the
// states switchTabs() takes. `recorded` is the index of the component that
// recorded the set. `link` is the panel of a tab that links to another page.
// Not tab sets: a carousel's dots (no words of their own), and tabs that share
// one panel or whose panel is empty, because the page fills it later.
function readTabSets({ components }) {
  const shown = (el) => { const { width, height } = el.getBoundingClientRect(); return el.checkVisibility({ checkVisibilityCSS: true }) && width > 0 && height > 0; };
  const nameOf = (el) => (el.getAttribute('aria-label') || el.textContent).replace(/\s+/g, ' ').trim();
  const named = (tab) => /\p{L}/u.test(tab.textContent) || (nameOf(tab) && tab.querySelector('img,svg'));
  const elsewhere = (el) => el.matches('a[href]') && (el.origin !== location.origin || el.pathname !== location.pathname || el.search !== location.search);
  const textsOf = (root) => {
    const texts = [], walker = document.createTreeWalker(root, NodeFilter.SHOW_TEXT);
    while (walker.nextNode()) if (!walker.currentNode.parentElement.closest('script,style,template,noscript')) texts.push(walker.currentNode.data.replace(/\s+/g, '').toLowerCase());
    return [...new Set(texts)].filter((text) => text.length > 2);
  };
  const roots = components.map(({ selector }) => { try { return document.querySelector(selector); } catch { return null; } });
  const sets = Map.groupBy(document.querySelectorAll('[role="tab"][aria-controls]'), (tab) => tab.closest('[role="tablist"]') ?? tab.parentElement);
  return [...sets].flatMap(([list, tabs]) => {
    if (list.closest('[aria-roledescription="carousel"]') || components.some(({ kind }, i) => kind === 'carousel' && roots[i]?.contains(list))) return [];
    const all = tabs.filter((tab) => shown(tab) && named(tab)).flatMap((tab) => {
      const id = tab.getAttribute('aria-controls');
      // Device copies of one panel share its id.
      const copies = [...document.querySelectorAll(`[id="${CSS.escape(id)}"]`)];
      const panel = copies.find(shown) ?? copies[0];
      const texts = panel ? textsOf(panel) : [];
      return texts.length ? [{ id, label: nameOf(tab), texts, open: shown(panel), selected: tab.getAttribute('aria-selected') === 'true', link: elsewhere(tab) }] : [];
    });
    const initial = all.find(({ open, selected }) => open && selected) ?? all.find(({ open }) => open);
    const states = all.filter((state) => state === initial || !state.open);
    if (states.length < 2 || new Set(all.map(({ id }) => id)).size < all.length) return [];
    const recorded = components.findIndex(({ kind, states: seen }, i) => kind === 'tabs' && (roots[i] === list || roots[i]?.querySelector('[role="tablist"]') === list
      || seen?.some(({ html }) => states.some(({ id }) => html?.includes(`id="${id}"`)))));
    return [{ states: states.map(({ id, label, texts }) => ({ id, label, texts })), initial: initial?.id ?? null, recorded, link: states.find((state) => state.link && state !== initial)?.id ?? null }];
  });
}

// Scroll the imported page through once: a control that enters with the scroll
// is transparent until then.
export async function scrollThrough() {
  const frame = () => new Promise((resolve) => requestAnimationFrame(() => setTimeout(resolve)));
  for (let y = 0; y < Math.min(document.documentElement.scrollHeight, 100 * innerHeight); y += innerHeight) {
    scrollTo({ top: y, behavior: 'instant' });
    await frame();
  }
  scrollTo({ top: 0, behavior: 'instant' });
  await frame();
}

// Answer every later attempt of the page to leave its address with "no
// content", which keeps the page as it is, and list where it wanted to go.
export async function holdPage(page) {
  const left = [];
  const leaves = (request) => {
    if (!request.isNavigationRequest()) return false;
    try { return !request.frame().parentFrame(); } catch { return true; } // A new tab has no frame yet.
  };
  await page.context().route('**/*', (route) => {
    if (!leaves(route.request())) return route.fallback();
    left.push(route.request().url());
    return route.fulfill({ status: 204 });
  });
  return left;
}

// Whether a tab that is a link follows it on the source: click it in the
// captured page that kept its scripts (`html/`). Without that page, or without
// the script that would stop the link, the answer is yes.
async function sourceFollows(browser, website, html, sourceRoute, id) {
  if (!html) return true;
  const context = await browser.newContext({ viewport: { width: WIDTHS[0], height: 900 } });
  try {
    await serveCapture(context, website, new Map([[sourceRoute, html]]));
    const page = await context.newPage();
    await page.goto(CAPTURE_ORIGIN + sourceRoute, { waitUntil: 'load', timeout: NAVIGATION_TIMEOUT_MS });
    const left = await holdPage(page);
    const clicked = await page.evaluate((panel) => {
      const tab = document.querySelector(`[role="tab"][aria-controls="${CSS.escape(panel)}"]`);
      tab?.click();
      return Boolean(tab);
    }, id);
    await page.waitForTimeout(500);
    return !clicked || left.length > 0;
  } finally { await context.close(); }
}

// In the imported page: mark the control for each label with
// `data-loop-tab="<component>-<state>"` and name the block that holds it. The
// controls of one tab set are the ones that sit closest together. Controls
// already marked for another component are taken. Links to other pages count
// only when no label has another control: then the import made links of the tabs.
function markTriggers({ labels, component }) {
  const mark = 'data-loop-tab';
  for (const el of document.querySelectorAll(`[${mark}^="${component}-"]`)) el.removeAttribute(mark);
  const norm = (text) => (text || '').replace(/\s+/g, '').toLowerCase();
  const visible = (el) => el.checkVisibility({ checkOpacity: true, checkVisibilityCSS: true }) && el.getBoundingClientRect().width > 0;
  const elsewhere = (el) => el.matches('a[href]') && (el.origin !== location.origin || el.pathname !== location.pathname || el.search !== location.search);
  const tier = (el) => {
    if (el.matches('[role="tab"]')) return 0;
    if (el.matches('button,summary,label,[role="button"],[role="radio"],[role="option"]')) return 1;
    if (el.matches('a')) return elsewhere(el) ? 4 : 2;
    return !el.closest('a') && getComputedStyle(el).cursor === 'pointer' ? 3 : null;
  };
  const wanted = labels.map(norm);
  const found = wanted.map(() => []);
  for (const el of document.body.querySelectorAll('*')) {
    if (el.hasAttribute(mark)) continue;
    const names = [el.getAttribute('aria-label'), el.textContent, el.getAttribute('title')].map(norm);
    // The capture keeps 40 characters of a label it recorded with a state.
    const hits = wanted.flatMap((label, i) => (label && names.some((name) => name === label || (labels[i].length >= 40 && name.startsWith(label))) ? [i] : []));
    if (!hits.length || !visible(el)) continue;
    const rank = tier(el);
    if (rank != null) for (const i of hits) found[i].push({ el, rank });
  }
  const onlyLinks = found.every((list) => list.every(({ el }) => elsewhere(el)));
  const best = found.map((all) => {
    const list = all.filter(({ rank }) => onlyLinks || rank < 4);
    const rank = Math.min(...list.map((c) => c.rank));
    const same = list.filter((c) => c.rank === rank).map((c) => c.el);
    return same.filter((el) => !same.some((other) => other !== el && el.contains(other)));
  });
  const present = best.filter((list) => list.length);
  let set = null, depth = -1;
  for (const start of present[0] || []) {
    let el = start, at = 0;
    while (el && !present.every((list) => list.some((c) => el.contains(c)))) el = el.parentElement;
    for (let up = el; up; up = up.parentElement) at++;
    if (el && at > depth) { set = el; depth = at; }
  }
  const blockOf = (el) => {
    for (let at = el; at; at = at.parentElement) {
      const name = [...at.classList].find((c) => /^wp-block-[a-z0-9-]+$/.test(c) && !/-is-layout-/.test(c));
      if (name) return `.${name}${at.id ? `#${at.id}` : ''}`;
    }
    return null;
  };
  return best.map((list, i) => {
    const el = list.find((c) => set?.contains(c) && !c.hasAttribute(mark));
    el?.setAttribute(mark, `${component}-${i}`);
    return { found: Boolean(el), block: blockOf(el ?? set) };
  });
}

// In the imported page: how often each text is visible. Text counts as hidden
// when it is not rendered, transparent, clipped away or beside the viewport.
// A positioned element is clipped by its containing block, not its parent, and
// a fixed one that starts outside the viewport cannot be scrolled to.
export function countVisible({ states }) {
  const shown = new Map();
  const box = (el) => {
    if (!el) return { left: 0, right: innerWidth, top: -Infinity, bottom: Infinity };
    if (shown.has(el)) return shown.get(el);
    const style = getComputedStyle(el), rect = el.getBoundingClientRect();
    const clip = style.position === 'fixed' && !el.offsetParent ? { left: 0, right: innerWidth, top: 0, bottom: innerHeight }
      : box(style.position === 'fixed' || style.position === 'absolute' ? el.offsetParent : el.parentElement);
    const cuts = (value) => value === 'hidden' || value === 'clip';
    const next = { ...clip };
    if (cuts(style.overflowX)) { next.left = Math.max(clip.left, rect.left); next.right = Math.min(clip.right, rect.right); }
    if (cuts(style.overflowY) && el !== document.body && el !== document.documentElement) { next.top = Math.max(clip.top, rect.top); next.bottom = Math.min(clip.bottom, rect.bottom); }
    shown.set(el, next);
    return next;
  };
  const shows = (rect, clip) => Math.min(rect.right, clip.right) - Math.max(rect.left, clip.left) >= 1 && Math.min(rect.bottom, clip.bottom) - Math.max(rect.top, clip.top) >= 1;
  const rendered = (el) => el.checkVisibility({ checkOpacity: true, checkVisibilityCSS: true });
  let text = '';
  const walker = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT);
  const range = document.createRange();
  while (walker.nextNode()) {
    const node = walker.currentNode, el = node.parentElement;
    if (!node.data.trim() || !rendered(el)) continue;
    range.selectNodeContents(node);
    if (!shows(range.getBoundingClientRect(), box(el))) continue;
    text += node.data.replace(/\s+/g, '').toLowerCase();
  }
  for (const el of document.querySelectorAll('img,svg,video,iframe,canvas,input')) if (rendered(el) && shows(el.getBoundingClientRect(), box(el))) text += '\u0000media';
  return states.map((texts) => texts.map((t) => text.split(t).length - 1));
}

// The texts one panel has and another does not. Panels are compared in pairs,
// because an "all" tab repeats the text of every other one.
function onlyIn(texts, others) {
  const own = texts.filter((t) => !others.some((other) => other.includes(t)));
  // Short words turn up inside other text by chance.
  const long = own.filter((t) => t.length > 7);
  return (long.length ? long : own).slice(0, 40);
}

// Click every state's control once, the resting state's last, and compare the
// visible text before and after with the last state that did open: text only
// the new panel has must appear, and most of the visible text only the old
// panel has must go. `initial` is null when no panel is open at rest. `left`
// lists the pages a click tried to leave for (holdPage).
async function switchTabs(page, component, states, initial, left) {
  const labels = states.map(({ label }) => label);
  const failures = [], unjudged = [];
  const mark = () => page.evaluate(markTriggers, { labels, component });
  // A control that enters with the scroll can still be transparent here.
  for (const deadline = Date.now() + SETTLE_MS; (await mark()).some(({ found }, i) => labels[i] && !found) && Date.now() < deadline;) await page.waitForTimeout(100);
  let previous = initial === null ? -1 : Math.max(0, states.findIndex(({ id }) => id === initial));
  const order = states.map((_, i) => i).filter((i) => i !== previous);
  if (states[previous]?.id === initial) order.push(previous);
  for (const i of order) {
    const { label, texts } = states[i];
    if (!label) { unjudged.push({ state: states[i].id, reason: 'no_label' }); continue; }
    // Marked again before each click: a tab set may re-render its controls.
    const { found, block } = (await mark())[i];
    if (!found) { failures.push({ label, reason: 'trigger_missing', block }); continue; }
    // Every other tab failed, so this one is still open.
    if (i === previous) continue;
    const open = states[previous]?.texts ?? [];
    const arriving = onlyIn(texts, open), old = onlyIn(open, texts);
    const count = () => page.evaluate(countVisible, { states: [arriving, old] });
    const before = await count();
    const leaving = before[1].flatMap((n, t) => (n ? [t] : []));
    let error = null;
    left.length = 0;
    try { await page.locator(`[data-loop-tab="${component}-${i}"]`).click({ timeout: 5_000 }); } catch (cause) { error = cause.message.split('\n')[0]; }
    let shows, hides;
    for (const deadline = Date.now() + SETTLE_MS; ;) {
      const after = await count();
      shows = !arriving.length || after[0].some((n, t) => n > before[0][t]);
      hides = leaving.filter((t) => after[1][t] < before[1][t]).length * 2 >= leaving.length;
      if (error || (shows && hides) || Date.now() > deadline) break;
      await page.waitForTimeout(100);
    }
    for (const other of page.context().pages()) if (other !== page) await other.close();
    if (error || !shows || !hides) failures.push({ label, reason: error ? 'click_failed' : 'does_not_switch', block, panel_shown: shows, previous_panel_hidden: hides, ...(left.length ? { navigates_to: left[0] } : {}), ...(error ? { error } : {}) });
    else if (!arriving.length && !leaving.length) unjudged.push({ state: states[i].id, label, reason: 'no_panel_text' });
    if (!error && shows && hides) previous = i;
  }
  return { failures, unjudged };
}

// The captured page that kept its scripts, named by the client after its URL.
function scriptedDocument(captureRoot, url) {
  const file = path.join(captureRoot, 'html', `${new URL(url).pathname.replace(/^\//, '').replaceAll('/', '--') || 'homepage'}.html`);
  return fs.existsSync(file) ? fs.readFileSync(file, 'utf8') : null;
}

// One finding per route and owner whose tabs are missing or dead, and one
// unmeasured finding per route whose page or evidence could not be read. Tabs
// the capture recorded with fewer states than the page has panels belong to the
// capture client: the importer was not told what they do. `routeForUrl` maps a
// captured page's URL to its route. `notJudged` lists the tabs with nothing to
// compare. A capture whose receipt lists no interaction evidence is checked by
// its pages alone.
export async function capturedTabsFindings({ wpUrl, captureRoot, receipt, routes, routeForUrl, importedRoutes = new Map() }) {
  const file = path.join(captureRoot, EVIDENCE);
  const hasEvidence = fs.existsSync(file) || Boolean(receipt.reports?.includes(EVIDENCE));
  const evidence = new Map((hasEvidence ? capturedComponents(JSON.parse(fs.readFileSync(file, 'utf8'))) : [])
    .map((page) => [routeForUrl(page.sourceUrl), { ...page, recorded: page.recorded.filter(({ kind }) => kind === 'tabs' || kind === 'carousel') }]));
  const website = path.resolve(captureRoot, 'website');
  const pages = routes.map((sourceRoute) => {
    const source = routeDocument(website, sourceRoute);
    return { sourceRoute, recorded: [], unresolved: [], ...evidence.get(sourceRoute), document: source ? readCaptureHtml(website, source) : '' };
  }).map((page) => ({ ...page, aria: /role=["']?tab["'\s>]/i.test(page.document) && page.document.includes('aria-controls') }))
    .filter(({ recorded, unresolved, aria }) => aria || unresolved.length || recorded.some(({ kind }) => kind === 'tabs'));
  const findings = [], notJudged = [];
  if (!pages.length) return { findings, notJudged, measured: hasEvidence };
  const browser = await chromium.launch();
  try {
    const blank = await browser.newPage();
    const captured = await browser.newContext();
    await serveCapture(captured, website, new Map(pages.map(({ sourceRoute, document }) => [sourceRoute, document])));
    for (const { sourceRoute, recorded, unresolved, document, aria } of pages) {
      const route = importedRoutes.get(sourceRoute) ?? sourceRoute;
      const finding = (evidence, rest) => findings.push({ stage: 'materialization', check: CHECK, subject: 'captured_tabs', route, source_route: sourceRoute, evidence, ...rest });
      const unmeasured = (evidence) => finding({ route, ...evidence }, { measured: false });
      const page = await browser.newPage();
      const sourcePage = await captured.newPage();
      try {
        // Each set once, at the widest width that shows it.
        const sets = new Map();
        for (const width of aria ? WIDTHS : []) {
          await sourcePage.setViewportSize({ width, height: 900 });
          await sourcePage.goto(CAPTURE_ORIGIN + sourceRoute, { waitUntil: 'load', timeout: NAVIGATION_TIMEOUT_MS });
          for (const set of await sourcePage.evaluate(readTabSets, { components: recorded })) {
            const key = set.states.map(({ id }) => id).sort().join(' ');
            if (!sets.has(key)) sets.set(key, { ...set, width });
          }
        }
        const tabs = [], accounted = new Set();
        for (const { recorded: index, link, ...set } of sets.values()) {
          const component = recorded[index];
          if (component?.states?.length >= set.states.length) continue;
          accounted.add(component);
          const labels = set.states.map(({ label }) => label);
          const url = receipt.routes?.find((entry) => routeForUrl(entry.url) === sourceRoute)?.url;
          if (link && await sourceFollows(browser, website, url && scriptedDocument(captureRoot, url), sourceRoute, link)) notJudged.push({ route, tabs: labels, reason: 'source_tabs_are_links' });
          else tabs.push({ ...set, name: component?.selector ?? labels.join(', '), owner: component ? 'data-liberation-agent' : 'blocks-engine' });
        }
        for (const component of recorded.filter((entry) => entry.kind === 'tabs' && !accounted.has(entry))) {
          if (!(component.states?.length > 1)) { notJudged.push({ route, tabs: component.selector, reason: component.reason ?? 'one_state' }); continue; }
          tabs.push({ states: await blank.evaluate(readStates, { component, document }), initial: component.initial, width: component.viewport?.width ?? 1440, name: component.selector, owner: 'blocks-engine' });
        }
        const failures = [], unjudged = unresolved.map((ref) => ({ reason: 'unresolved_component', ref }));
        if (tabs.length) {
          await page.setViewportSize({ width: tabs[0].width, height: 900 });
          const response = await page.goto(new URL(route, wpUrl).href, { waitUntil: 'load', timeout: NAVIGATION_TIMEOUT_MS });
          if (!response?.ok()) { unmeasured({ error: `HTTP ${response?.status() ?? 'no response'}` }); continue; }
          await page.evaluate(scrollThrough);
          const left = await holdPage(page);
          for (const [index, { states, initial, width, name, owner }] of tabs.entries()) {
            if (page.viewportSize().width !== width) await page.setViewportSize({ width, height: 900 });
            const result = states.length ? await switchTabs(page, index, states, initial, left) : { failures: [], unjudged: [{ reason: 'no_label' }] };
            failures.push(...result.failures.map((failure) => ({ owner, evidence: { ...failure, width } })));
            // A dead set already has its finding.
            if (!result.failures.length) unjudged.push(...result.unjudged.map((state) => ({ tabs: name, ...state })));
          }
        }
        for (const [owner, dead] of Map.groupBy(failures, (failure) => failure.owner)) finding({ count: dead.length, tabs: dead.map((failure) => failure.evidence) }, { owner_repo: owner });
        if (unjudged.length) unmeasured({ unjudged });
      } catch (error) {
        unmeasured({ error: error.message });
      } finally { await page.close(); await sourcePage.close(); }
    }
  } finally { await browser.close(); }
  return { findings, notJudged, measured: !findings.some((f) => f.measured === false) };
}
