// tabs_do_not_switch: the tabs the capture recorded still switch on the
// imported front end. Labels and panel text come from the capture's
// interaction-states.json, so the check does not depend on which block or
// markup the import used. One page load per route, one click per state.
import fs from 'node:fs';
import path from 'node:path';
import { chromium } from 'playwright';
import { readCaptureHtml } from './capture-includes.mjs';
import { routeDocument } from './lib.mjs';
import { NAVIGATION_TIMEOUT_MS } from './navigation.mjs';

const CHECK = 'tabs_do_not_switch';
const EVIDENCE = 'interaction-states.json';
const SETTLE_MS = 2_000;
// Stands for a visible image, video, frame or field in countVisible().
export const MEDIA = '\u0000media';

// Each captured page's tabs components with two or more states. A component
// several pages share is a `ref` into `sharedComponents`; one that does not
// resolve is listed in `unresolved`, because nothing says what it was.
export function capturedTabs(report) {
  if (!Array.isArray(report?.pages)) throw new Error(`${EVIDENCE} has no pages`);
  return report.pages.map(({ sourceUrl, components }) => {
    const unresolved = [];
    const tabs = (components || []).flatMap((component) => {
      if (component.ref == null) return [component];
      if (Object.hasOwn(report.sharedComponents || {}, component.ref)) return [report.sharedComponents[component.ref]];
      unresolved.push(component.ref);
      return [];
    }).filter(({ kind, states }) => kind === 'tabs' && states?.length > 1);
    return { sourceUrl, tabs, unresolved };
  }).filter(({ tabs, unresolved }) => tabs.length || unresolved.length);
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

// In the imported page: mark the control for each label with
// `data-loop-tab="<component>-<state>"` and name the block that holds it. The
// controls of one tab set are the ones that sit closest together. Controls
// already marked for another component are taken.
function markTriggers({ labels, component }) {
  const mark = 'data-loop-tab';
  for (const el of document.querySelectorAll(`[${mark}^="${component}-"]`)) el.removeAttribute(mark);
  const norm = (text) => (text || '').replace(/\s+/g, '').toLowerCase();
  const visible = (el) => el.checkVisibility({ checkOpacity: true, checkVisibilityCSS: true }) && el.getBoundingClientRect().width > 0;
  const elsewhere = (el) => el.matches('a[href]') && (el.origin !== location.origin || el.pathname !== location.pathname || el.search !== location.search);
  const tier = (el) => {
    if (el.matches('[role="tab"]')) return 0;
    if (el.matches('button,summary,label,[role="button"],[role="radio"],[role="option"]')) return 1;
    if (el.matches('a')) return elsewhere(el) ? null : 2;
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
  const best = found.map((list) => {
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
// panel has must go.
async function switchTabs(page, component, states, initial) {
  const labels = states.map(({ label }) => label);
  const failures = [], unjudged = [];
  let previous = Math.max(0, states.findIndex(({ id }) => id === initial));
  const order = states.map((_, i) => i).filter((i) => i !== previous);
  if (states[previous].id === initial) order.push(previous);
  for (const i of order) {
    const { label, texts } = states[i];
    if (!label) { unjudged.push({ state: states[i].id, reason: 'no_label' }); continue; }
    // Marked again before each click: a tab set may re-render its controls.
    const { found, block } = (await page.evaluate(markTriggers, { labels, component }))[i];
    if (!found) { failures.push({ label, reason: 'trigger_missing', block }); continue; }
    // Every other tab failed, so this one is still open.
    if (i === previous) continue;
    const arriving = onlyIn(texts, states[previous].texts), old = onlyIn(states[previous].texts, texts);
    const count = () => page.evaluate(countVisible, { states: [arriving, old] });
    const before = await count();
    const leaving = before[1].flatMap((n, t) => (n ? [t] : []));
    let error = null;
    try { await page.locator(`[data-loop-tab="${component}-${i}"]`).click({ timeout: 5_000 }); } catch (cause) { error = cause.message.split('\n')[0]; }
    let shows, hides;
    for (const deadline = Date.now() + SETTLE_MS; ;) {
      const after = await count();
      shows = !arriving.length || after[0].some((n, t) => n > before[0][t]);
      hides = leaving.filter((t) => after[1][t] < before[1][t]).length * 2 >= leaving.length;
      if (error || (shows && hides) || Date.now() > deadline) break;
      await page.waitForTimeout(100);
    }
    if (error || !shows || !hides) failures.push({ label, reason: error ? 'click_failed' : 'does_not_switch', block, panel_shown: shows, previous_panel_hidden: hides, ...(error ? { error } : {}) });
    else if (!arriving.length && !leaving.length) unjudged.push({ state: states[i].id, label, reason: 'no_panel_text' });
    if (!error && shows && hides) previous = i;
  }
  return { failures, unjudged };
}

// One finding per route whose captured tabs are missing or dead, and one
// unmeasured finding per route whose page or evidence could not be read.
// `routeForUrl` maps a captured page's URL to its route. A capture whose
// receipt lists no interaction evidence has no tabs to test.
export async function capturedTabsFindings({ wpUrl, captureRoot, receipt, routes, routeForUrl, importedRoutes = new Map() }) {
  const file = path.join(captureRoot, EVIDENCE);
  if (!fs.existsSync(file) && !receipt.reports?.includes(EVIDENCE)) return { findings: [], measured: false };
  const pages = capturedTabs(JSON.parse(fs.readFileSync(file, 'utf8')))
    .map((page) => ({ ...page, sourceRoute: routeForUrl(page.sourceUrl) }))
    .filter(({ sourceRoute }) => routes.includes(sourceRoute));
  const findings = [];
  if (!pages.length) return { findings, measured: true };
  const website = path.join(captureRoot, 'website');
  const browser = await chromium.launch();
  try {
    const blank = await browser.newPage();
    for (const { sourceRoute, tabs, unresolved } of pages) {
      const route = importedRoutes.get(sourceRoute) ?? sourceRoute;
      const finding = (evidence, rest) => findings.push({ stage: 'materialization', check: CHECK, subject: 'captured_tabs', route, source_route: sourceRoute, evidence, ...rest });
      const unmeasured = (evidence) => finding({ route, ...evidence }, { measured: false });
      const page = await browser.newPage();
      try {
        const failures = [], unjudged = unresolved.map((ref) => ({ reason: 'unresolved_component', ref }));
        if (tabs.length) {
          const source = routeDocument(website, sourceRoute);
          const document = source ? readCaptureHtml(website, source) : '';
          const width = (component) => component.viewport?.width ?? 1440;
          await page.setViewportSize({ width: width(tabs[0]), height: 900 });
          const response = await page.goto(new URL(route, wpUrl).href, { waitUntil: 'load', timeout: NAVIGATION_TIMEOUT_MS });
          if (!response?.ok()) { unmeasured({ error: `HTTP ${response?.status() ?? 'no response'}` }); continue; }
          for (const [index, component] of tabs.entries()) {
            if (page.viewportSize().width !== width(component)) await page.setViewportSize({ width: width(component), height: 900 });
            const states = await blank.evaluate(readStates, { component, document });
            const result = states.length ? await switchTabs(page, index, states, component.initial) : { failures: [], unjudged: [{ reason: 'no_label' }] };
            failures.push(...result.failures.map((failure) => ({ ...failure, width: width(component) })));
            // A dead set already has its finding.
            if (!result.failures.length) unjudged.push(...result.unjudged.map((state) => ({ tabs: component.selector, ...state })));
          }
        }
        if (failures.length) finding({ count: failures.length, tabs: failures }, { owner_repo: 'blocks-engine' });
        if (unjudged.length) unmeasured({ unjudged });
      } catch (error) {
        unmeasured({ error: error.message });
      } finally { await page.close(); }
    }
  } finally { await browser.close(); }
  return { findings, measured: !findings.some((f) => f.measured === false) };
}
