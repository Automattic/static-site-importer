// popup_does_not_open: each control that opened a popup or menu in the source
// still opens it on the imported front end, at phone and desktop width. The
// expected controls and what they open come from the captured page's dialog
// attributes, so a popup the import lost entirely is still expected.
import path from 'node:path';
import { chromium } from 'playwright';
import { readCaptureHtml } from './capture-includes.mjs';
import { CAPTURE_ORIGIN, serveCapture } from './capture-pages.mjs';
import { countVisible, MEDIA } from './captured-tabs.mjs';
import { routeDocument } from './lib.mjs';
import { NAVIGATION_TIMEOUT_MS } from './navigation.mjs';

const CHECK = 'popup_does_not_open';
const SETTLE_MS = 2_000;
// A menu in a shared header is the same control on every route, so a page is
// loaded only while it holds a control tried on fewer pages than this. Three
// still catches a menu that one template breaks.
export const PAGES_PER_CONTROL = 3;
// Clicks per page and width. Pages hold a menu and a few popups; a longer list
// is one component repeated per card, and its first copies show the defect. A
// dead control costs up to about 10 s, so one page stays within two minutes.
const CLICKS_PER_PAGE = 12;

// An imported page can choose its phone document by user agent and touch, so
// a narrow desktop window is not a phone.
export const DEVICES = [
  { width: 390, context: { viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true, userAgent: 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Mobile/15E148 Safari/604.1' } },
  { width: 1440, context: { viewport: { width: 1440, height: 900 } } },
];

// In a blank page: the captured page's controls in document order, each with
// its key, label, what its panel holds and which choices it offers. The attributes are those of the
// capture vocabulary (Blocks Engine's CaptureEvidence DIALOG_* and
// DISCLOSURE_LABEL). A panel that differs once open is recorded on its trigger.
function readControls({ html, media }) {
  const attribute = (name) => `data-blocks-engine-capture-${name}`;
  const parse = (markup) => new DOMParser().parseFromString(markup, 'text/html');
  const captured = parse(html);
  const contents = (root) => {
    const texts = [], walker = document.createTreeWalker(root, NodeFilter.SHOW_TEXT);
    while (walker.nextNode()) if (!walker.currentNode.parentElement?.closest('script,style,template,noscript')) texts.push(walker.currentNode.data.replace(/\s+/g, '').toLowerCase());
    const found = [...new Set(texts)].filter((text) => text.length > 2);
    return found.length || !root.querySelector('img,svg,video,iframe,canvas,input') ? found : [media];
  };
  return [...captured.querySelectorAll(`[${attribute('dialog-trigger')}]`)].map((trigger) => {
    const key = trigger.getAttribute(attribute('dialog-trigger'));
    let opened = null;
    try { opened = JSON.parse(trigger.getAttribute(attribute('dialog-panel-state')))?.html; } catch { /* the panel itself is the evidence */ }
    const panel = opened ? parse(opened).body : [...captured.querySelectorAll(`[${attribute('dialog-panel')}]`)].find((el) => el.getAttribute(attribute('dialog-panel')) === key);
    const label = trigger.getAttribute(attribute('disclosure-label')) || trigger.getAttribute('aria-label') || trigger.textContent;
    // What the panel lets a visitor choose from, apart from a title or an apply button around it.
    const choices = [...panel?.querySelectorAll('option,[role="option"],[role="menuitemradio"],[role="radio"],input[type="radio"]') ?? []].map((el) => (el.getAttribute('aria-label') || el.closest('label')?.textContent || el.textContent).replace(/\s+/g, '').toLowerCase()).filter(Boolean);
    return { key, label: label.replace(/\s+/g, ' ').trim(), texts: panel ? contents(panel).slice(0, 40) : [], choices };
  });
}

// In the captured page: for each key, which of the controls that carry it a
// visitor sees at this width: its names and place, or null. A source that
// repeats an id repeats the key.
function visibleControls() {
  const name = 'data-blocks-engine-capture-dialog-trigger', seen = {};
  for (const el of document.querySelectorAll(`[${name}]`)) {
    const { width, height, left, right, top } = el.getBoundingClientRect(), [cx, cy] = [left + width / 2, top + height / 2];
    const shown = el.checkVisibility({ checkOpacity: true, checkVisibilityCSS: true }) && width > 0 && height > 0 && right > 0 && left < innerWidth;
    (seen[el.getAttribute(name)] ??= []).push(!shown ? null : {
      names: [el.getAttribute('aria-label'), el.textContent, el.getAttribute('title')].filter((text) => text?.trim()),
      rect: { x: left, y: top + scrollY, width, height },
      // A small control on a picture, such as a magnifier.
      picture: [...document.images].some((img) => { const box = img.getBoundingClientRect(); return box.width * box.height > 4 * width * height && cx > box.x && cx < box.right && cy > box.y && cy < box.bottom; }),
    });
  }
  return seen;
}

// In the imported page: mark the control for each captured one with
// `data-loop-popup="<index>"`: the visible one at the same place among those
// that kept the captured key, else among those with the same label. A link to
// another page is a different control.
function markControls(controls) {
  const mark = 'data-loop-popup', name = 'data-blocks-engine-capture-dialog-trigger';
  const norm = (text) => (text || '').replace(/\s+/g, '').toLowerCase();
  const elsewhere = (el) => el.matches('a[href]') && (el.origin !== location.origin || el.pathname !== location.pathname || el.search !== location.search);
  const visible = [...document.body.querySelectorAll(`a,button,summary,label,[role="button"],[aria-haspopup],[tabindex],[${name}]`)]
    .filter((el) => el.checkVisibility({ checkOpacity: true, checkVisibilityCSS: true }) && el.getBoundingClientRect().width > 0 && !elsewhere(el));
  const blockOf = (el) => {
    for (let at = el; at; at = at.parentElement) {
      const block = [...at.classList].find((c) => /^wp-block-[a-z0-9-]+$/.test(c) && !/-is-layout-/.test(c));
      if (block) return `.${block}`;
    }
    return null;
  };
  return controls.map(({ key, label }, i) => {
    const wanted = norm(label);
    const named = visible.filter((el) => wanted && [el.getAttribute('aria-label'), el.textContent, el.getAttribute('title')].some((text) => norm(text) === wanted));
    const same = named.filter((el) => !named.some((other) => other !== el && el.contains(other)));
    const keyed = visible.filter((el) => el.getAttribute(name) === key);
    const place = (matches) => controls.slice(0, i).filter(matches).length;
    const el = keyed.length ? keyed[place((other) => other.key === key)] : same[place((other) => norm(other.label) === wanted)];
    el?.setAttribute(mark, i);
    return { found: Boolean(el), block: el ? blockOf(el) : null };
  });
}

// In the imported page: the panels that are open as far as the markup goes,
// whether or not they show, and whether the control says it is expanded.
function openState(index) {
  const control = document.querySelector(`[data-loop-popup="${index}"]`);
  const panels = [...document.querySelectorAll('dialog[open],:popover-open')].map((el) => {
    const { width, height } = el.getBoundingClientRect();
    return { tag: el.localName, width: Math.round(width), height: Math.round(height) };
  });
  return { panels, expanded: Boolean(control?.matches('[aria-expanded="true"]') || control?.querySelector('[aria-expanded="true"]')) };
}

// Click a control. Playwright never clicks one whose styles let the pointer
// through (`pointer-events: none`), but a visitor still clicks there: once it
// stays so past any entrance effect, do the same at its centre, so what opens
// is judged. Nor does it tap the right place where a phone shows only part of
// a page wider than its screen: a touch counts from what the screen shows.
// Returns what the finding says about how the control was clicked.
async function clickControl(page, control, touch) {
  const passedThrough = () => control.evaluate((el) => [el, ...el.querySelectorAll('*')].every((node) => getComputedStyle(node).pointerEvents === 'none'), null, { timeout: 5_000 });
  let through = await passedThrough();
  for (const deadline = Date.now() + SETTLE_MS; through && Date.now() < deadline;) {
    await page.waitForTimeout(100);
    through = await passedThrough();
  }
  const { centre, panned, covered } = await control.evaluate((el, touch) => {
    const { x, y, width, height } = el.getBoundingClientRect(), { offsetLeft, offsetTop } = visualViewport;
    const at = [x + width / 2, y + height / 2], shown = touch ? [offsetLeft, offsetTop] : [0, 0];
    return { centre: [at[0] - shown[0], at[1] - shown[1]], panned: shown.some((offset) => offset > 0), covered: !el.contains(document.elementFromPoint(...at)) };
  }, touch, { timeout: 5_000 });
  if (!through && !panned) {
    await (touch ? control.tap({ timeout: 5_000 }) : control.click({ timeout: 5_000 }));
    return {};
  }
  if (!through && covered) throw new Error('something else is on top of the control');
  await (touch ? page.touchscreen.tap(...centre) : page.mouse.click(...centre));
  return through ? { pointer_events: 'none' } : {};
}

// In the imported page: the messages a visitor sees that announce themselves.
function messages() {
  return [...document.querySelectorAll('[role="alert"],[role="status"]')].filter((el) => {
    const { width, height } = el.getBoundingClientRect();
    return width > 1 && height > 1 && el.checkVisibility({ checkOpacity: true, checkVisibilityCSS: true });
  }).map((el) => el.textContent.replace(/\s+/g, ' ').trim()).filter(Boolean);
}

// Click one control and wait for something its captured panel holds to appear.
// A button that submits a form, such as a store's "Add to cart", is answered
// by the page the form returns: that page is waited for, and a message it
// shows about the press stands in for the source's popup.
async function openPopup(page, index, { texts }, touch) {
  const count = async () => (await page.evaluate(countVisible, { states: [texts] }))[0];
  const address = page.url().split('#')[0];
  const control = page.locator(`[data-loop-popup="${index}"]`);
  // Scrolled to first: content that enters with the scroll is not the popup.
  await control.scrollIntoViewIfNeeded({ timeout: 5_000 });
  const [before, rest, said] = [await count(), await page.evaluate(openState, index), await page.evaluate(messages)];
  let submitted = false;
  const onRequest = (request) => { if (request.isNavigationRequest() && request.frame() === page.mainFrame() && request.method() === 'POST') submitted = true; };
  page.on('request', onRequest);
  let how, opens = false;
  try {
    const loaded = page.waitForEvent('load', { timeout: NAVIGATION_TIMEOUT_MS }).then(() => true, () => false);
    how = await clickControl(page, control, touch);
    for (const deadline = Date.now() + SETTLE_MS; !opens && !submitted && Date.now() < deadline;) {
      await page.waitForTimeout(100);
      if (submitted) break;
      if (page.url().split('#')[0] !== address) return { reason: 'opens_nothing', ...how, navigated_to: page.url() };
      // The form's answer can replace the page while it is read.
      const now = await count().catch((error) => { if (submitted) return []; throw error; });
      opens = now.some((n, t) => n > before[t]);
    }
    if (submitted) {
      if (!await loaded) throw new Error('the form it submits got no answer');
      if (page.url().split('#')[0] !== address) return { reason: 'opens_nothing', ...how, navigated_to: page.url() };
      for (const deadline = Date.now() + SETTLE_MS; Date.now() < deadline; await page.waitForTimeout(100)) {
        const answered = (await page.evaluate(messages)).some((message) => !said.includes(message)) || (await count()).some((n, t) => n > before[t]);
        // The page is a new one: load it afresh for the next control.
        if (answered) return { closed: false };
      }
      return { reason: 'opens_nothing', ...how, submitted: true };
    }
  } finally { page.off('request', onRequest); }
  const state = await page.evaluate(openState, index);
  if (opens) {
    // Closed again for the next control, or the page is loaded afresh.
    await page.keyboard.press('Escape');
    const deadline = Date.now() + SETTLE_MS;
    let closed = false;
    while (!closed && Date.now() < deadline) {
      await page.waitForTimeout(100);
      closed = (await count()).every((n, t) => n <= before[t]) && (await page.evaluate(openState, index)).panels.length <= rest.panels.length;
    }
    return { closed };
  }
  const opened = state.panels.length > rest.panels.length;
  return opened || (state.expanded && !rest.expanded) ? { reason: 'opens_invisibly', ...how, ...(opened ? { panel: state.panels.at(-1) } : {}) } : { reason: 'opens_nothing', ...how };
}

// A captured control the import shows under no name of its own may have a
// stand-in there: a native select for a drawn list of choices, or the picture
// itself for a magnifier on it. That one opens the popup when a press shows
// what the captured panel holds, or when the select offers every choice, whose
// list the browser draws. One that shows none of it may stand for something
// else, so it proves nothing. Returns whether it was closed again, or null.
async function openStandIn(page, mark, index, { place, texts, choices }, touch) {
  await page.evaluate(() => document.querySelectorAll('[data-loop-state]').forEach((el) => el.removeAttribute('data-loop-state')));
  // A shop fades its gallery in after the page has loaded.
  let kind = await page.evaluate(mark, place);
  for (const deadline = Date.now() + SETTLE_MS; kind === null && Date.now() < deadline; kind = await page.evaluate(mark, place)) await page.waitForTimeout(100);
  if (kind === null) return null;
  if (kind === 'choices') {
    return await page.evaluate((wanted) => {
      const select = document.querySelector('[data-loop-state="chosen"]');
      const offered = [...select.options].filter((option) => !option.disabled).map((option) => option.text.replace(/\s+/g, '').toLowerCase());
      return !select.disabled && getComputedStyle(select).pointerEvents !== 'none' && wanted.length > 1 && wanted.every((text) => offered.includes(text));
    }, choices.length ? choices : texts) ? { closed: true } : null;
  }
  await page.evaluate((at) => {
    document.querySelectorAll(`[data-loop-popup="${at}"]`).forEach((el) => el.removeAttribute('data-loop-popup'));
    document.querySelector('[data-loop-state="chosen"]').setAttribute('data-loop-popup', at);
  }, index);
  const result = await openPopup(page, index, { texts }, touch);
  return result.reason ? null : result;
}

// One finding per route, width and reason (a popup that opens nothing and one
// that opens unseen are different defects), and one unmeasured finding per
// route and width whose page or control could not be tried. `coverage` lists
// what was clicked and the captured controls that neither the import nor a
// stand-in for them opened (openStandIn): those are not judged, because an
// import may replace a control with its own.
export async function capturedPopupsFindings({ wpUrl, captureRoot, routes, importedRoutes = new Map(), inScope = () => true }) {
  const website = path.resolve(captureRoot, 'website');
  const findings = [], coverage = { clicked: 0, not_shown: [], over_limit: [] };
  const documents = new Map();
  for (const route of routes) {
    const file = routeDocument(website, route);
    const html = file ? readCaptureHtml(website, file) : '';
    if (html.includes('data-blocks-engine-capture-dialog-trigger=')) documents.set(route, html);
  }
  if (!documents.size) return { findings, coverage, measured: true };
  // Imported here: that module reads DEVICES of this one as it loads.
  const { markImportedControl } = await import('./exact-match.mjs');
  const browser = await chromium.launch();
  try {
    const blank = await browser.newPage();
    const pages = [];
    for (const [route, html] of documents) pages.push({ sourceRoute: route, controls: await blank.evaluate(readControls, { html, media: MEDIA }) });
    for (const { width, context: options } of DEVICES) {
      const source = await browser.newContext(options), imported = await browser.newContext(options);
      await serveCapture(source, website, documents);
      const tried = new Map();
      // The key is built from the label, so two popups can share it.
      const identity = ({ key, texts }) => JSON.stringify([key, texts]);
      for (const { sourceRoute, controls } of pages) {
        const route = importedRoutes.get(sourceRoute) ?? sourceRoute;
        if (!inScope(route, sourceRoute, width) || controls.every((control) => (tried.get(identity(control)) ?? 0) >= PAGES_PER_CONTROL)) continue;
        const finding = (subject, evidence, rest) => findings.push({ stage: 'materialization', check: CHECK, subject, route, source_route: sourceRoute, width, evidence, ...rest });
        const unjudged = [], failures = [];
        const sourcePage = await source.newPage(), page = await imported.newPage();
        const load = async () => {
          const response = await page.goto(new URL(route, wpUrl).href, { waitUntil: 'load', timeout: NAVIGATION_TIMEOUT_MS });
          if (!response?.ok()) throw new Error(`HTTP ${response?.status() ?? 'no response'}`);
        };
        try {
          await sourcePage.goto(CAPTURE_ORIGIN + sourceRoute, { waitUntil: 'load', timeout: NAVIGATION_TIMEOUT_MS });
          const seen = await sourcePage.evaluate(visibleControls);
          const shown = controls.flatMap((control) => { const place = seen[control.key]?.shift(); return place ? [{ ...control, place }] : []; });
          if (shown.length) await load();
          for (const control of new Set(controls.map(identity))) tried.set(control, (tried.get(control) ?? 0) + 1);
          for (const [index, control] of shown.entries()) {
            const { label } = control;
            if (index >= CLICKS_PER_PAGE) { coverage.over_limit.push({ route, width, count: shown.length - index }); break; }
            if (!control.texts.length) { unjudged.push({ label, reason: 'no_panel_content' }); continue; }
            let result = null, block;
            // A failure counts when it repeats on a fresh page: the first click
            // can come before the page's scripts are ready.
            for (let attempt = 0; attempt < 2; attempt++) {
              let found;
              ({ found, block } = (await page.evaluate(markControls, shown))[index]);
              if (!found) {
                result = null;
                const standIn = await openStandIn(page, markImportedControl, index, control, options.hasTouch).catch(() => null);
                if (!standIn?.closed) await load();
                if (standIn) { result = standIn; break; }
                continue;
              }
              try { result = await openPopup(page, index, control, options.hasTouch); } catch (error) { result = { reason: 'click_failed', error: error.message.split('\n')[0] }; }
              if (result.reason || !result.closed) await load();
              if (!result.reason) break;
            }
            if (!result) { coverage.not_shown.push({ route, width, label }); continue; }
            coverage.clicked++;
            if (result.reason === 'click_failed') unjudged.push({ label, block, ...result });
            else if (result.reason) failures.push({ label, block, ...result });
          }
        } catch (error) {
          unjudged.push({ reason: 'page_failed', error: error.message.split('\n')[0] });
        } finally { await sourcePage.close(); await page.close(); }
        for (const [reason, controls] of Map.groupBy(failures, (failure) => failure.reason)) finding(`popup_${reason}`, { count: controls.length, controls }, { owner_repo: 'blocks-engine' });
        if (unjudged.length) finding('captured_popups', { unjudged }, { measured: false });
      }
      await source.close(); await imported.close();
    }
  } finally { await browser.close(); }
  return { findings, coverage, measured: !findings.some((f) => f.measured === false) };
}
