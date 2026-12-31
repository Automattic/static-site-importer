// control_does_nothing: each button on the imported front end does something
// when a visitor presses it, at phone and desktop width. The tabs and popups
// checks press what the capture recorded; this one presses the rest and asks
// only whether anything happened. The captured page says which controls did
// nothing in the source either, and which layer lost the others.
import fs from 'node:fs';
import path from 'node:path';
import { chromium } from 'playwright';
import { readCaptureHtml } from './capture-includes.mjs';
import { CAPTURE_ORIGIN, serveCapture } from './capture-pages.mjs';
import { DEVICES, PAGES_PER_CONTROL } from './captured-popups.mjs';
import { capturedComponents, EVIDENCE, holdPage, scrollThrough } from './captured-tabs.mjs';
import { routeDocument } from './lib.mjs';
import { NAVIGATION_TIMEOUT_MS } from './navigation.mjs';

const CHECK = 'control_does_nothing';
const LOAD_SETTLE_MS = 500;
// Let scroll and hover reactions settle, but bound the learning period on
// pages that keep moving.
const QUIET_MS = 250;
const SETTLE_LIMIT_MS = 1_200;
// How long a press may take to show an effect, first and on the fresh page.
export const PATIENCE_MS = [1_000, 2_000];
// Copies of one control pressed on a page. The second tells a dead component
// from one dead copy; the finding counts them all.
export const COPIES_PER_CONTROL = 2;
// Presses per page and width. A dead control costs about 6 s with its retry,
// so one page stays within about two minutes.
const PRESSES_PER_PAGE = 20;

// Runs in every page before its scripts and defines `loopWatch`. While a press
// is judged, timers the page set before it wait, so a slideshow or a poll
// cannot pass for the press's effect. Animation frames, videos and events are
// not held: learn what they change and discount pending viewport entrances.
export function watchPage() {
  let holding = false, learning = false, activity = 0, press = 0, log = [], calls = [], restless = new Map(), moving = [], resting = null, active = null, amount;
  const entrance = '[data-blocks-engine-capture-viewport-entrance]';
  let pendingEntrances = new Map();
  const later = window.setTimeout.bind(window);
  for (const name of ['setTimeout', 'setInterval']) {
    const native = window[name].bind(window);
    window[name] = (callback, ...rest) => {
      if (typeof callback !== 'function') return native(callback, ...rest);
      const born = press;
      return native(function tick(...args) {
        if (!holding || born === press) {
          if (!learning) return callback.apply(this, args);
          drain();
          try { return callback.apply(this, args); } finally {
            // These callbacks will be held during the press. Their mutations
            // delay settling but must not mask an effect on e.g. a slideshow.
            if (observer.takeRecords().length) activity = performance.now();
          }
        }
        if (name === 'setTimeout') later(tick, 50, ...args);
      }, ...rest);
    };
  }
  const records = (method, call) => function recorded(...args) { calls.push(call); return method?.apply(this, args); };
  if (window.Clipboard) for (const name of ['writeText', 'write']) Clipboard.prototype[name] = records(Clipboard.prototype[name], 'clipboard');
  window.print = records(null, 'print');
  // Headless Chromium has no share sheet; phones and most desktops do.
  Navigator.prototype.share = records(async () => {}, 'share');
  const recordChanges = (list) => { if (list.length) { activity = performance.now(); log.push(...list); } };
  const observer = new MutationObserver(recordChanges);
  const drain = () => recordChanges(observer.takeRecords());
  for (const type of ['toggle', 'play', 'pause', 'volumechange', 'fullscreenchange', 'input', 'change', 'copy', 'scroll'])
    window.addEventListener(type, ({ target }) => { if (learning || holding) recordChanges([{ type, target }]); }, true);

  const inView = (el) => {
    const { top, bottom, left, right, width, height } = el.getBoundingClientRect();
    return width > 0 && height > 0 && bottom > 0 && top < innerHeight && right > 0 && left < innerWidth && getComputedStyle(el).visibility === 'visible';
  };
  const runningEntrances = () => new Set(document.getAnimations().flatMap(({ playState, pending, effect }) => {
    if (!(pending || playState === 'running') || !Number.isFinite(effect?.getComputedTiming().endTime)) return [];
    const host = effect?.target?.closest?.(entrance);
    return host ? [host] : [];
  }));
  const entrancePose = (el) => {
    try { return JSON.parse(el.getAttribute('data-blocks-engine-capture-viewport-entrance'))?.attributes; } catch { return null; }
  };
  const entranceChange = ({ target, type, attributeName, oldValue }) => {
    if (type !== 'attributes' || !pendingEntrances.has(target)) return false;
    const pose = pendingEntrances.get(target)?.[attributeName];
    const value = target.getAttribute(attributeName);
    if (pose) return value === pose.after || value === pose.before;
    // Older/unstructured entrance markers can still finish by stamping this
    // attribute. Do not ignore arbitrary changes on the entrance host.
    return attributeName === 'data-motion-enter' && value === 'done' && oldValue !== value;
  };

  const find = (index) => document.querySelector(`[data-loop-control="${index}"]`);
  const keyOf = ({ type, attributeName }) => (type === 'attributes' ? `@${attributeName}` : type);
  const visible = (el) => el.checkVisibility({ checkOpacity: true, checkVisibilityCSS: true });
  const compact = (el) => el.textContent.replace(/\s+/g, '').toLowerCase();
  // What a control that says it opens something shows: a menu can open by CSS
  // alone, or on hover, before the press.
  const targets = (el) => (el.getAttribute('aria-controls') ?? '').split(/\s+/).filter(Boolean).map((id) => document.getElementById(id)).filter(Boolean);
  // A menu item's label can leave its state to the toggle button beside it.
  const toggleOf = (el) => (el.hasAttribute('aria-expanded') ? el : el.closest('li')?.querySelector(':scope > button[aria-expanded]') ?? el);
  const openState = (el) => [toggleOf(el).getAttribute('aria-expanded'), new Map(targets(el).map((target) => [target, visible(target)]))];
  // The number input a control may step: the only one in a small box that holds
  // no more than a stepper's two buttons.
  const stepped = (el) => {
    for (let box = el.parentElement, up = 0; box && box !== document.body && up < 3; box = box.parentElement, up++) {
      const inputs = box.querySelectorAll('input[type="number"],input[role="spinbutton"]');
      if (inputs.length) return inputs.length === 1 && box.querySelectorAll('button,[role="button"],a').length <= 2 ? inputs[0] : null;
    }
    return null;
  };
  // Whether a visitor can read all of an element's text.
  const reach = (el) => {
    const { width, height, bottom } = el.getBoundingClientRect();
    if (!visible(el) || width < 1 || height < 1) return 'hidden';
    const cuts = (node) => /hidden|clip/.test(getComputedStyle(node).overflowY);
    if ([el, ...el.querySelectorAll('*')].some((node) => cuts(node) && node.clientHeight > 0 && (node.scrollHeight > node.clientHeight + 2 || node.scrollWidth > node.clientWidth + 2))) return 'shortened';
    for (let at = el.parentElement; at && at !== document.body; at = at.parentElement) if (cuts(at) && bottom > at.getBoundingClientRect().bottom + 2) return 'shortened';
    return 'shown';
  };

  window.loopWatch = {
    // The text a control says it controls, and whether it can be read.
    target(el) {
      const target = targets(el).find((node) => compact(node));
      return target ? { text: compact(target), reach: reach(target) } : null;
    },
    // Whether this page lets a visitor read `text`.
    reachOf(text) {
      const holds = (el) => compact(el).includes(text);
      if (!holds(document.body)) return 'missing';
      for (let el = document.body; ;) {
        const inside = [...el.children].filter(holds);
        if (!inside.length) return reach(el);
        el = inside.find(visible) ?? inside[0];
      }
    },
    // Where to press a control, or why it cannot be pressed.
    async point(index, scroll) {
      const el = find(index);
      if (!el) return { skipped: 'not_shown' };
      if (scroll) {
        el.scrollIntoView({ block: 'center', inline: 'nearest', behavior: 'instant' });
        await new Promise((resolve) => requestAnimationFrame(() => requestAnimationFrame(resolve)));
        // Do not learn the scroll we just initiated as background motion.
        log = log.filter(({ type }) => type !== 'scroll');
        resting = openState(el);
      }
      const box = [...el.getClientRects()].find(({ width, height }) => width > 0 && height > 0) ?? el.getBoundingClientRect();
      const x = box.left + box.width / 2, y = box.top + box.height / 2, hit = document.elementFromPoint(x, y);
      // A control that lets the pointer through is pressed on what holds it.
      if (!hit || !(el.contains(hit) || hit.contains(el) || toggleOf(el).contains(hit))) return { skipped: 'covered' };
      return { x, y };
    },
    // Move the number a control steps one step, up if there is room, so that it
    // is off its limit. False when it has no room, null when there is no number.
    offLimit(index) {
      const el = find(index), input = el && stepped(el);
      if (!input) return null;
      const limit = (name, none) => { const n = parseFloat(input.getAttribute(name) || input.getAttribute(`aria-value${name}`)); return Number.isNaN(n) ? none : n; };
      const min = limit('min', -Infinity), max = limit('max', Infinity), step = parseFloat(input.step) || 1;
      const value = Math.min(max, Math.max(min, parseFloat(input.value) || 0));
      const next = [value + step, value - step].map((n) => Number(n.toFixed(10))).find((n) => n >= min && n <= max);
      if (next === undefined) return false;
      // The prototype's setter: frameworks such as React shadow it on the input.
      Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value').set.call(input, next);
      for (const type of ['input', 'change']) input.dispatchEvent(new Event(type, { bubbles: true }));
      return true;
    },
    learn() {
      log = []; learning = true; activity = performance.now();
      observer.observe(document, { subtree: true, childList: true, attributes: true, characterData: true, attributeOldValue: true, characterDataOldValue: true });
    },
    async settle(quietMs, limitMs) {
      const until = performance.now() + limitMs;
      while (performance.now() < until) {
        drain();
        if (runningEntrances().size) activity = performance.now();
        if (performance.now() - activity >= quietMs) break;
        await new Promise((resolve) => later(resolve, 50));
      }
    },
    start(index) {
      drain();
      learning = false; holding = true; press++;
      // Even at the settle cap, a marked host in view can be waiting for an
      // observer callback, timer or animation completion from the scroll.
      // A host revealed by the press is not pending. Include entrances still
      // running after a host has already scrolled out of view.
      const running = runningEntrances();
      pendingEntrances = new Map([...document.querySelectorAll(entrance)].filter((el) => running.has(el) || inView(el)).map((el) => [el, entrancePose(el)]));
      restless = new Map(); moving = [];
      for (const record of log) {
        restless.set(record.target, (restless.get(record.target) ?? new Set()).add(keyOf(record)));
        if (record.type === 'childList' && !record.target.contains(find(index))) moving.push(record.target);
      }
      log = []; calls = []; active = document.activeElement; amount = stepped(find(index))?.value;
    },
    release() { holding = false; learning = false; observer.disconnect(); },
    // What the press changed so far, or null. A change that was undone is none.
    changed(index) {
      drain();
      if (calls.length) return calls[0];
      const el = find(index), first = new Map();
      if (!el) return 'document';
      // A script that sets a value changes no attribute and sends no event.
      if (stepped(el)?.value !== amount) return 'input';
      const now = document.activeElement;
      if (now && now !== active && now !== document.body && !now.contains(el) && !el.contains(now)) return 'focus';
      const [expanded, visibility] = openState(el);
      if (resting[0] !== expanded || [...visibility].some(([target, shown]) => !pendingEntrances.has(target) && resting[1].get(target) !== shown)) return 'document';
      for (const record of log) {
        const { target, type, attributeName, oldValue } = record, key = keyOf(record);
        if (entranceChange(record) || restless.get(target)?.has(key) || moving.some((box) => box !== target && box.contains(target))) continue;
        if (type === 'childList') {
          const content = (node) => !/^(script|style|link)$/i.test(node.nodeName);
          if ([...record.addedNodes].some((node) => content(node) && node.isConnected) || [...record.removedNodes].some((node) => content(node) && !node.isConnected)) return 'document';
        } else if (type === 'attributes' || type === 'characterData') {
          // The first record of an attribute holds its value before the press.
          const keys = first.get(target) ?? new Set();
          if (keys.has(key)) continue;
          first.set(target, keys.add(key));
          const value = type === 'attributes' ? target.getAttribute(attributeName) : target.data;
          const empty = /^(class|style)$/.test(attributeName) && !value && !oldValue;
          if (value !== oldValue && !empty) return 'document';
        } else return type;
      }
      return null;
    },
  };
}

// In either page: its controls in document order, marked with
// `data-loop-control="<index>"`. `press` marks the ones this check is about,
// `judged` those of the tabs and popups checks. `record` is what the capture
// says the control does, null when it says nothing. `components` are the
// captured ones with more than one state.
export function readControls({ components }) {
  const mark = 'data-loop-control', capture = (name) => `[data-blocks-engine-capture-${name}]`;
  const query = (selector) => { try { return [...document.querySelectorAll(selector)]; } catch { return []; } };
  const squeeze = (text) => (text || '').replace(/\s+/g, ' ').trim();
  const shown = (el) => {
    const { width, height, left, right, bottom } = el.getBoundingClientRect();
    // A control shrunk to a pixel is there for the keyboard: no one can press it.
    return el.checkVisibility({ checkOpacity: true, checkVisibilityCSS: true }) && width > 1 && height > 1 && right > 0 && left < innerWidth && bottom + scrollY > 0;
  };
  const destination = (el) => el.matches('a[href]') && !/^\s*(#?\s*$|javascript:)/i.test(el.getAttribute('href'));
  const triggers = components.map(({ kind, selectors }) => ({ kind, els: new Set(selectors.flatMap(query)) }));
  const BEHAVIOUR = ['dialog-trigger', 'dialog-close', 'listbox-trigger', 'component-disclosure', 'gallery', 'gallery-direction', 'scroll-direction', 'collection-category-control', 'choice-group', 'transform-toggle-trigger', 'tabs'];
  // A tab in a carousel is one of its dots, which the tabs check leaves out.
  const judged = (el) => el.matches(capture('dialog-trigger')) || (el.matches('[role="tab"]') && !el.closest('[aria-roledescription="carousel"]')) || triggers.some(({ kind, els }) => kind === 'tabs' && els.has(el));
  const recordOf = (el) => BEHAVIOUR.find((name) => el.closest(capture(name))) ?? triggers.find(({ els }) => els.has(el))?.kind
    ?? (document.getElementById(el.getAttribute('aria-controls') || '')?.matches(capture('local-disclosure')) ? 'local-disclosure' : null)
    ?? (el.matches('details > summary') ? 'details' : el.matches('[popovertarget],[commandfor]') ? 'popover' : destination(el) ? 'link' : null);
  // Not able to act now: disabled, or the choice already made.
  const idle = ':disabled,[aria-disabled="true"],[aria-selected="true"],[aria-current]:not([aria-current="false"]),[role="radio"][aria-checked="true"]';
  const PRESSED = 'button,[role="button"],summary,a';
  const pressable = (el) => el.matches(PRESSED) && (!destination(el) || el.matches('[role="button"]')) && !el.matches(idle)
    && !el.closest('[inert],[aria-disabled="true"]') && !(el.form && /^(submit|reset|image)$/.test(el.type));
  const blockOf = (el) => {
    for (let at = el; at; at = at.parentElement) {
      const block = [...at.classList].find((c) => /^wp-block-[a-z0-9-]+$/.test(c) && !/-is-layout-/.test(c));
      if (block) return `.${block} `;
    }
    return '';
  };
  const places = [];
  return query(`${PRESSED},label,[aria-haspopup],[tabindex],${capture('inert-control')},${capture('dialog-trigger')}`).map((el, index) => {
    el.setAttribute(mark, index);
    const labelledBy = (el.getAttribute('aria-labelledby') ?? '').split(/\s+/).filter(Boolean).map((id) => document.getElementById(id)?.textContent).join(' ');
    const names = [labelledBy, el.getAttribute('aria-label'), el.innerText ?? el.textContent, el.getAttribute('title'), el.getAttribute('data-blocks-engine-capture-disclosure-label'), ...[...el.querySelectorAll('img[alt],svg title')].map((node) => node.getAttribute('alt') ?? node.textContent)].map(squeeze).filter(Boolean);
    const place = el.parentElement?.parentElement;
    if (!places.includes(place)) places.push(place);
    return {
      index, names, label: names[0] ?? '', role: el.getAttribute('role') ?? (el.localName === 'a' ? 'link' : el.localName === 'summary' ? 'summary' : 'button'),
      selector: `${blockOf(el)}${el.localName}${['role', 'aria-expanded'].filter((name) => el.hasAttribute(name)).map((name) => (name === 'role' ? `[role="${el.getAttribute(name)}"]` : `[${name}]`)).join('')}`,
      shown: shown(el), press: pressable(el) && ![...el.querySelectorAll(PRESSED)].some(pressable), judged: judged(el), record: recordOf(el),
      inert: el.matches('[data-blocks-engine-capture-inert-control="true"]'),
      aria: Object.fromEntries(['aria-expanded', 'aria-controls'].filter((name) => el.hasAttribute(name)).map((name) => [name, el.getAttribute(name)])),
      target: loopWatch.target(el),
      // Controls that share this act on one thing: a carousel's two arrows.
      place: places.indexOf(place),
    };
  });
}

// The controls to press, each with the captured one it came from: the one at
// the same place among those with the same name. `key` is the same for copies.
export function pairControls(imported, captured) {
  const norm = (name) => name.replace(/\s+/g, '').toLowerCase();
  const same = (a, b) => (a.names.length ? a.names.some((name) => b.names.some((other) => norm(name) === norm(other))) : !b.names.length);
  const copies = new Map(), wanted = imported.filter(({ shown, press }) => shown && press);
  return wanted.map((control, i) => {
    const named = captured.filter((other) => same(control, other));
    const among = [named.filter(({ shown, press }) => shown && press), named.filter(({ press }) => press), named].find((list) => list.length) ?? [];
    // A number in a name is a count of likes or comments.
    const key = JSON.stringify([control.selector, norm(control.label).replace(/\d+/g, '')]), copy = copies.get(key) ?? 0;
    copies.set(key, copy + 1);
    return { ...control, key, copy, source: among[wanted.slice(0, i).filter((other) => same(control, other)).length] ?? among.at(-1) };
  });
}

// Press one control and wait for anything to happen. `events` collects what
// the browser reports outside the document. Returns what happened first, null
// for nothing, or why the control could not be pressed.
async function pressControl(page, index, touch, events, patience) {
  events.length = 0;
  await page.evaluate(() => loopWatch.learn());
  const initial = await page.evaluate((i) => loopWatch.point(i, true), index);
  if (!touch && !initial.skipped) await page.mouse.move(initial.x, initial.y);
  await page.evaluate(([quiet, limit]) => loopWatch.settle(quiet, limit), [QUIET_MS, SETTLE_LIMIT_MS]);
  const at = await page.evaluate((i) => loopWatch.point(i, false), index);
  if (at.skipped) { await page.evaluate(() => loopWatch.release()); return at; }
  const background = new Set(events);
  await page.evaluate((i) => loopWatch.start(i), index);
  events.length = 0;
  await (touch ? page.touchscreen.tap(at.x, at.y) : page.mouse.click(at.x, at.y));
  const outside = () => events.find((event) => !background.has(event))?.split(' ')[0];
  let effect = null;
  for (const deadline = Date.now() + patience; !effect && Date.now() < deadline;) {
    await page.waitForTimeout(100);
    try { effect = outside() ?? await page.evaluate((i) => loopWatch.changed(i), index); } catch (error) {
      // The press left the page, as a "back" button does.
      await page.waitForTimeout(100);
      if (!(effect = outside())) throw error;
    }
  }
  if (effect !== 'navigation') await page.evaluate(() => loopWatch.release());
  for (const other of page.context().pages()) if (other !== page) await other.close();
  return { effect };
}

// A page whose controls can be pressed one by one. `load` opens it afresh,
// `read` lists its controls, `press` presses one that `pairControls` returned,
// or that a function picks from the list, and says what happened. The context must run `watchPage` in every page.
export function controlPage(context, page, { url, touch }) {
  const events = [];
  const address = () => page.url().replace(/#$/, '');
  let at = null, clean = false;
  const onRequest = (request) => {
    if (request.isNavigationRequest()) events.push(`navigation ${request.url()}`);
    else events.push(`request ${request.method()} ${request.url().split(/[?#]/)[0]}`);
  };
  const onPage = () => events.push('window');
  context.on('request', onRequest); context.on('page', onPage);
  page.on('download', () => events.push('download'));
  page.on('dialog', (dialog) => { events.push('dialog'); dialog.dismiss().catch(() => {}); });
  page.on('framenavigated', (frame) => { if (frame === page.mainFrame() && at !== null && address() !== at) { at = address(); events.push(`navigation ${at}`); } });
  const load = async () => {
    at = null;
    await context.unrouteAll({ behavior: 'ignoreErrors' });
    await page.mouse.move(0, 0);
    const response = await page.goto(url, { waitUntil: 'load', timeout: NAVIGATION_TIMEOUT_MS });
    if (!response?.ok()) throw new Error(`HTTP ${response?.status() ?? 'no response'}`);
    await page.evaluate(scrollThrough);
    await holdPage(page);
    // Count attempted writes without sending them to the imported site.
    await context.route('**/*', (held) => {
      const request = held.request();
      return request.isNavigationRequest() || ['GET', 'HEAD'].includes(request.method()) ? held.fallback() : held.fulfill({ status: 204 });
    });
    // Scripts that answer a press anywhere, such as one that marks a
    // mouse user on the body, answer this one.
    await page.evaluate(() => { for (const type of ['pointerdown', 'mousedown', 'pointerup', 'mouseup', 'click']) document.body.dispatchEvent(new MouseEvent(type, { bubbles: true })); });
    await page.waitForTimeout(LOAD_SETTLE_MS);
    at = address(); clean = true;
  };
  const read = () => page.evaluate(readControls, { components: [] });
  const locate = async (control) => typeof control === 'function' ? control(await read())?.index
    : pairControls(await read(), []).find((other) => other.key === control.key && other.copy === control.copy)?.index;
  const press = async (control, patience, offLimit = false) => {
    let index = await locate(control);
    if (offLimit && index !== undefined) {
      const moved = await page.evaluate((i) => loopWatch.offLimit(i), index);
      if (moved === null) return { effect: null };
      if (!moved) return { skipped: 'at_limit' };
      // Let the page answer the new value before the press is judged.
      await page.waitForTimeout(LOAD_SETTLE_MS);
      index = await locate(control);
    }
    if (index === undefined) return { skipped: 'not_shown' };
    const result = await pressControl(page, index, touch, events, patience);
    if (result.effect) clean = false;
    return result;
  };
  return {
    load, read, press,
    get clean() { return clean; },
    spoil() { clean = false; },
    close() { context.off('request', onRequest); context.off('page', onPage); },
  };
}

// One finding per route, width, owner and selector, and one unmeasured finding
// per route and width whose page or control could not be tried. `coverage`
// counts the presses and lists the controls something covers, steppers without
// room to step and those past the limit: they are not judged.
export async function deadControlsFindings({ wpUrl, captureRoot, routes, routeForUrl, importedRoutes = new Map(), inScope = () => true }) {
  const website = path.resolve(captureRoot, 'website');
  const findings = [], coverage = { pages: 0, pressed: 0, not_pressed: [], over_limit: [] };
  const states = path.join(captureRoot, EVIDENCE), documents = new Map();
  for (const route of routes) {
    const file = routeDocument(website, route);
    if (file) documents.set(route, readCaptureHtml(website, file));
  }
  const recorded = new Map((fs.existsSync(states) ? capturedComponents(JSON.parse(fs.readFileSync(states, 'utf8'))) : []).map(({ sourceUrl, recorded: components }) => [routeForUrl(sourceUrl),
    components.filter((component) => component.kind !== 'unsupported' && component.states?.length > 1)
      .map(({ kind, states: seen, transitions = [] }) => ({ kind, selectors: [...transitions.map(({ trigger }) => trigger?.selector), ...seen.map(({ evidence }) => evidence?.trigger?.selector)].filter(Boolean) }))]));
  const browser = await chromium.launch();
  try {
    const devices = await Promise.all(DEVICES.map(async ({ width, context: options }) => {
      const findings = [], coverage = { pages: 0, pressed: 0, not_pressed: [], over_limit: [] };
      const source = await browser.newContext(options), context = await browser.newContext(options);
      await serveCapture(source, website, documents);
      for (const each of [source, context]) await each.addInitScript(watchPage);
      const tried = new Map();
      for (const sourceRoute of routes) {
        const route = importedRoutes.get(sourceRoute) ?? sourceRoute;
        if (!inScope(route, sourceRoute, width)) continue;
        const finding = (subject, evidence, rest) => findings.push({ stage: 'materialization', check: CHECK, subject, route, source_route: sourceRoute, width, evidence, ...rest });
        const page = await context.newPage(), sourcePage = await source.newPage();
        const unjudged = [], dead = [];
        const tab = controlPage(context, page, { url: new URL(route, wpUrl).href, touch: options.hasTouch }), { load, read, press } = tab;
        try {
          await load();
          coverage.pages++;
          const imported = await read(), untried = ({ key }) => (tried.get(key) ?? 0) < PAGES_PER_CONTROL;
          let captured = [];
          if (documents.has(sourceRoute) && pairControls(imported, []).some(untried)) {
            await sourcePage.goto(CAPTURE_ORIGIN + sourceRoute, { waitUntil: 'load', timeout: NAVIGATION_TIMEOUT_MS });
            captured = await sourcePage.evaluate(readControls, { components: recorded.get(sourceRoute) ?? [] });
          }
          const controls = pairControls(imported, captured).filter((control) => untried(control) && !control.judged && !control.source?.judged && !control.source?.inert);
          // Every control once before any copy. Exempt copies do not use up
          // the sample of their group.
          const queue = [...Map.groupBy(controls, ({ key }) => key).values()]
            .flatMap((group) => group.slice(0, COPIES_PER_CONTROL).map((control, order) => ({ ...control, order })))
            .sort((a, b) => a.order - b.order);
          if (queue.length > PRESSES_PER_PAGE) coverage.over_limit.push({ route, width, count: queue.length - PRESSES_PER_PAGE });
          const pressed = queue.slice(0, PRESSES_PER_PAGE), results = new Map();
          const attempt = async (control, patience, offLimit) => {
            try { results.set(control, await press(control, patience, offLimit)); } catch (error) { tab.spoil(); results.set(control, { error: error.message.split('\n')[0] }); }
          };
          for (const control of pressed) {
            if (!tab.clean) await load();
            await attempt(control, PATIENCE_MS[0]);
          }
          // Nothing happened counts when it repeats on a fresh page, also after
          // a control beside it has done its work: "previous" does nothing on
          // the first slide.
          for (const control of pressed) {
            if (results.get(control).effect) continue;
            await load();
            const target = control.source?.target;
            const reach = !target || control.target?.text === target.text
              ? control.target?.reach : await page.evaluate((wanted) => loopWatch.reachOf(wanted), target.text);
            await attempt(control, PATIENCE_MS[1]);
            const beside = pressed.find((other) => other !== control && other.place === control.place && ['document', 'scroll'].includes(results.get(other).effect));
            if (results.get(control).effect === null && beside) {
              try { await press(beside, PATIENCE_MS[1]); if ((await press(control, PATIENCE_MS[1])).effect) results.set(control, { effect: 'document' }); } catch { tab.spoil(); }
            }
            // "Fewer" does nothing at the minimum.
            if (results.get(control).effect === null) {
              if (!tab.clean) await load();
              await attempt(control, PATIENCE_MS[1], true);
            }
            const { effect, skipped, error } = results.get(control);
            if (skipped) coverage.not_pressed.push({ route, width, label: control.label, reason: skipped });
            else if (error) unjudged.push({ label: control.label, reason: 'press_failed', error });
            else if (effect === null) dead.push({ control, reach });
          }
          const reached = pressed.filter((control) => !results.get(control).skipped);
          coverage.pressed += reached.length;
          for (const key of new Set(reached.map((control) => control.key))) tried.set(key, (tried.get(key) ?? 0) + 1);
          const evidence = [...Map.groupBy(dead, ({ control }) => control.key)].map(([key, copies]) => {
            const { control, reach } = copies[0], { source } = control;
            const tries = reached.filter((other) => other.key === key).length;
            return {
              owner: source?.record ? 'blocks-engine' : 'data-liberation-agent',
              label: control.label, selector: control.selector, role: control.role,
              // One copy that works says nothing about the copies not pressed.
              count: copies.length === tries ? controls.filter((other) => other.key === key).length : copies.length, pressed: tries,
              captured: source?.record ?? 'no_record', ...(source && Object.keys(source.aria).length ? { source: source.aria } : {}),
              ...(reach && reach !== 'shown' ? { text: 'out_of_reach', target: reach } : {}),
            };
          });
          for (const group of Map.groupBy(evidence, ({ owner, selector }) => `${owner} ${selector}`).values()) {
            finding(group[0].selector, { count: group.reduce((sum, { count }) => sum + count, 0), controls: group.map(({ owner, ...control }) => control) }, { owner_repo: group[0].owner });
          }
        } catch (error) {
          unjudged.push({ reason: 'page_failed', error: error.message.split('\n')[0] });
        } finally { tab.close(); await sourcePage.close(); await page.close(); }
        if (unjudged.length) finding('imported_controls', { unjudged }, { measured: false });
      }
      await source.close(); await context.close();
      return { findings, coverage };
    }));
    // Merge in device order, not completion order.
    for (const device of devices) {
      findings.push(...device.findings);
      coverage.pages += device.coverage.pages;
      coverage.pressed += device.coverage.pressed;
      coverage.not_pressed.push(...device.coverage.not_pressed);
      coverage.over_limit.push(...device.coverage.over_limit);
    }
  } finally { await browser.close(); }
  return { findings, coverage, measured: !findings.some((f) => f.measured === false) };
}
