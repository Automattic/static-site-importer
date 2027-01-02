// How far an import is from an exact clone of its source: the front end as it
// loads (exactVisual), with its menus, sections and dialogs opened
// (openStateVisual), and the block editor against the front end (editorVisual).
// `accepted` does not read any of these. Each returns { remaining, unmeasured }:
// `remaining` lists { check, route, width, subject, evidence }, one entry per
// cause, and `unmeasured` { check, route, width, subject, reason }.
//
// What a page does not show the same way twice is found by loading it twice, and
// is unmeasured. What remains allowed is Chromium's own drawing: a pixel of
// rounding, one level of a color channel, an eighth of the local contrast where
// a picture is scaled, and a hundredth of the area of one and the same picture.
import fs from 'node:fs';
import path from 'node:path';
import { chromium } from 'playwright';
import { PNG } from 'pngjs';
import { templatePartsRendered, renderingModeSettled } from './canvas-parity.mjs';
import { readCaptureHtml } from './capture-includes.mjs';
import { CAPTURE_ORIGIN, serveCapture } from './capture-pages.mjs';
import { DEVICES } from './captured-popups.mjs';
import { capturedComponents, EVIDENCE, holdPage, scrollThrough } from './captured-tabs.mjs';
import { editorBreakage, seenPlaceholders } from './editor-breakage.mjs';
import { compareLooks, readLook, readPng, samePixel, settleLook, showsAsLive } from './exact-look.mjs';
import { routeDocument } from './lib.mjs';
import { liveSource } from './live-source.mjs';
import { NAVIGATION_TIMEOUT_MS } from './navigation.mjs';
import { wordpressRunner } from './wordpress.mjs';

const [PHONE, DESKTOP] = DEVICES;
// The device a visitor holds at each width: a page can choose its document by
// user agent and touch.
const contextAt = (width) => (width >= 1024 ? { ...DESKTOP.context, viewport: { ...DESKTOP.context.viewport, width } }
  : width >= 600 ? { viewport: { width, height: 1024 }, isMobile: true, hasTouch: true, userAgent: 'Mozilla/5.0 (iPad; CPU OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Mobile/15E148 Safari/604.1' }
    : { ...PHONE.context, viewport: { ...PHONE.context.viewport, width } });
const WIDTHS = [390, 768, 1440];
// How long a live page gets to show what its scripts add late, in ms: before
// each further look at it, before each further press of a control, and after a
// press whose result differs. Tests of pages that are ready at once pass less.
const WAITS = { look: [5_000, 10_000], press: [5_000, 15_000], linger: 5_000 };
// Chromium smooths text in color or in gray depending on how it layers a page,
// which no visitor's page decides.
const launch = () => chromium.launch({ args: ['--disable-lcd-text'] });
const reasonOf = (error) => error.message.split('\n')[0];

async function pool(items, size, work) {
  const queue = [...items];
  await Promise.all(Array.from({ length: Math.min(size, queue.length) }, async () => { while (queue.length) await work(queue.shift()); }));
}

async function open(page, url) {
  const response = await page.goto(url, { waitUntil: 'load', timeout: NAVIGATION_TIMEOUT_MS });
  if (!response?.ok()) throw new Error(`HTTP ${response?.status() ?? 'no response'}`);
  await page.waitForLoadState('networkidle', { timeout: 5_000 }).catch(() => {});
}

// A phone scales a page laid out at a fixed width to its window. Chromium then
// draws each layer at its own fraction of a pixel, and which layers there are
// depends on how the page is built: two pages that are the same pixel for pixel
// differ along round and slanted edges. In a window of its own width the page
// keeps its layout and is drawn unscaled.
async function showUnscaled(page) {
  const { width, height } = page.viewportSize(), own = await page.evaluate(() => document.documentElement.clientWidth);
  if (own !== width) await page.setViewportSize({ width: own, height: Math.round((height * own) / width) });
}

function captureDocuments(captureRoot, routes) {
  const website = path.resolve(captureRoot, 'website'), documents = new Map();
  for (const route of routes) {
    const file = routeDocument(website, route);
    if (file) documents.set(route, readCaptureHtml(website, file));
  }
  return { website, documents };
}

// One entry per difference for the caller, with the page's evidence.
const publish = (check, { id, rects, importedRects, subject, ...evidence }, where, prefix = '') => ({ check, ...where, subject: prefix + (subject || evidence.selector || evidence.imported_selector || evidence.kind), evidence });

// In the page: draw what lies at each of `places` on a layer of its own. The
// outermost of the smallest boxes around a place is the same box on two pages
// that look the same, however they are built.
function layerAt(places) {
  const boxes = [...document.querySelectorAll('body *')].map((el) => { const { x, y, width, height } = el.getBoundingClientRect(); return { el, x: x + scrollX, y: y + scrollY, width, height }; });
  for (const place of places) {
    const around = boxes.filter(({ x, y, width, height }) => x <= place.x && y <= place.y && x + width >= place.x + place.w && y + height >= place.y + place.h);
    const least = Math.min(...around.map(({ width, height }) => width * height));
    around.find(({ width, height }) => width * height <= least + 1)?.el.style.setProperty('will-change', 'transform', 'important');
  }
}

// What differs between a reference and a candidate, each loaded by a function
// that returns a fresh look. The reference is loaded twice: where it differs
// from itself nothing can be said. A difference has to be there in a second
// load of both. Chromium draws a round, masked edge at a fraction of a pixel
// differently on another layer, and chooses layers by how a page is built. So
// pixels that nothing on the page accounts for have to differ as well once both
// pages draw that place on a layer of its own: then the layer is the same.
// Returns { entries, unstable, looks }.
async function lastingDifferences(loadReference, loadCandidate) {
  const [first, again, candidate] = [await loadReference(), await loadReference(), await loadCandidate()];
  const noise = compareLooks(first, again);
  const overlaps = (p, q) => p.x < q.x + q.w && q.x < p.x + p.w && p.y < q.y + q.h && q.y < p.y + p.h;
  const restless = noise.flatMap((entry) => [...entry.rects, ...entry.importedRects]);
  const unstable = noise.map((entry) => ({ entry, reason: 'reference_differs_between_loads' }));
  const quiet = (entry) => !entry.rects.concat(entry.importedRects).some((rect) => restless.some((other) => overlaps(rect, other)));
  let entries = compareLooks(first, candidate).filter(quiet);
  if (entries.length) {
    const repeated = new Set(compareLooks(again, await loadCandidate()).map(({ id }) => id));
    unstable.push(...entries.filter(({ id }) => !repeated.has(id)).map((entry) => ({ entry, reason: 'difference_not_repeated' })));
    entries = entries.filter(({ id }) => repeated.has(id));
  }
  const placesOf = ({ rects, importedRects }) => rects.concat(importedRects), unexplained = entries.filter((entry) => entry.kind === 'pixels' && placesOf(entry).length > 0);
  if (unexplained.length) {
    const places = unexplained.flatMap(placesOf), layered = [await loadReference(places), await loadCandidate(places)];
    const still = compareLooks(...layered);
    entries = entries.filter((entry) => !unexplained.includes(entry) || still.some((other) => placesOf(other).some((rect) => placesOf(entry).some((own) => overlaps(rect, own)))));
  }
  return { entries, unstable, looks: [first, candidate] };
}

function saveShots(directory, name, looks) {
  if (!directory) return;
  fs.mkdirSync(directory, { recursive: true });
  looks.forEach(({ png }, i) => { if (png) fs.writeFileSync(path.join(directory, `${name}-${['reference', 'candidate'][i]}.png`), PNG.sync.write(png)); });
}
const shotName = (...parts) => parts.join('-').replace(/%[0-9a-f]{2}/gi, '').replace(/[^\w-]+/g, '_').slice(0, 120);

// Each captured page against its imported one. `importedRoutes` maps a source
// route to the route that serves it. `shots` is a directory for the pictures of
// both sides of every page and width that differs. A capture holds no state a
// script gives the page, such as how far a row is scrolled. With `live` (live-source.mjs; or its address, `liveUrl`), what
// the import shows just as the live page does is therefore the capture's loss,
// not a difference, and is listed in `captureLosses` instead.
export async function exactVisual({ wpUrl, captureRoot, routes, importedRoutes = new Map(), widths = WIDTHS, liveUrl = null, live = liveUrl && liveSource(liveUrl), concurrency = 4, waits = WAITS, shots = null }) {
  const check = 'exact_visual', remaining = [], unmeasured = [], captureLosses = [];
  const { website, documents } = captureDocuments(captureRoot, routes);
  const browser = await launch();
  const lookAt = async (url, width, prepare, patience = 0, places = []) => {
    const context = await browser.newContext(contextAt(width));
    try {
      await prepare?.(context);
      const page = await context.newPage();
      await open(page, url);
      if (contextAt(width).isMobile) await showUnscaled(page);
      await page.waitForTimeout(patience);
      await page.evaluate(scrollThrough);
      const broken = await page.evaluate(settleLook);
      if (places.length) await page.evaluate(layerAt, places);
      const look = await page.evaluate(readLook, {});
      return { ...look, broken, png: readPng(await page.screenshot({ fullPage: true, animations: 'disabled' })) };
    } finally { await context.close(); }
  };
  // The entries the live page denies. Its scripts can take a while to start, so
  // what is left is looked at once more. A page that does not load denies none,
  // and neither does the absence of something the capture shows.
  const deniedByLive = async (entries, [reference, imported], sourceRoute, width) => {
    const denied = new Set();
    for (const patience of live ? waits.look : []) {
      const open = entries.filter((entry) => !denied.has(entry) && !entry.kind.endsWith('_missing'));
      if (!open.length) break;
      const shown = await live.visit((watch) => lookAt(live.href(sourceRoute), width, watch, patience)).catch(() => null);
      if (shown) for (const entry of open) if (showsAsLive(reference, imported, shown, entry)) denied.add(entry);
    }
    return denied;
  };
  try {
    await pool(routes.flatMap((route) => widths.map((width) => ({ sourceRoute: route, width }))), concurrency, async ({ sourceRoute, width }) => {
      const route = importedRoutes.get(sourceRoute) ?? sourceRoute, where = { route, width };
      if (!documents.has(sourceRoute)) { unmeasured.push({ check, ...where, subject: 'page', reason: 'no_captured_page' }); return; }
      try {
        const { entries: differences, unstable, looks } = await lastingDifferences(
          (places) => lookAt(CAPTURE_ORIGIN + sourceRoute, width, (context) => serveCapture(context, website, documents), 0, places),
          (places) => lookAt(new URL(route, wpUrl).href, width, null, 0, places),
        );
        const denied = await deniedByLive(differences, looks, sourceRoute, width), entries = differences.filter((entry) => !denied.has(entry));
        captureLosses.push(...[...denied].map((entry) => publish(check, entry, where)));
        if (looks[0].width !== looks[1].width) remaining.push({ check, ...where, subject: 'page width', evidence: { kind: 'page_width', source: looks[0].width, imported: looks[1].width } });
        // Whether the live page shows these too could not be asked.
        const unasked = live?.refused ? entries.filter(({ kind }) => !kind.endsWith('_missing')) : [];
        remaining.push(...entries.filter((entry) => !unasked.includes(entry)).map((entry) => publish(check, entry, where)));
        unmeasured.push(...unasked.map((entry) => ({ ...publish(check, entry, where), reason: 'live_source_refused' })));
        unmeasured.push(...unstable.map(({ entry, reason }) => ({ ...publish(check, entry, where), reason })));
        if (looks[0].broken.length) unmeasured.push({ check, ...where, subject: 'images', reason: 'captured_images_do_not_load', evidence: { images: looks[0].broken } });
        if (entries.length) saveShots(shots, shotName(sourceRoute, width), looks);
      } catch (error) { unmeasured.push({ check, ...where, subject: 'page', reason: reasonOf(error) }); }
    });
  } finally { await browser.close(); }
  return inOrder({ remaining, unmeasured, ...(live ? { captureLosses } : {}) }, routes.map((route) => importedRoutes.get(route) ?? route));
}

const inOrder = (result, routes) => Object.fromEntries(Object.entries(result).map(([key, list]) => [key, list.sort((a, b) => routes.indexOf(a.route) - routes.indexOf(b.route) || a.width - b.width)]));

// In the source page: the controls of the recorded components, marked with
// `data-loop-state="<index>"`, each with its names and whether it shows. The
// controls the capture itself marked as opening something count as recorded.
// `stateless` is what has nothing to open by its nature: a box around other
// controls, a form's own field or its submit button, and a plain link.
function markSourceControls({ components }) {
  const mark = 'data-loop-state', attribute = 'data-blocks-engine-capture-dialog-trigger', found = [];
  const query = (selector) => { try { return [...document.querySelectorAll(selector)]; } catch { return []; } };
  const squeeze = (text) => (text || '').replace(/\s+/g, ' ').trim();
  const controls = 'a[href],button,input,select,textarea,summary,label,[tabindex],[onclick],[aria-haspopup],[aria-expanded],[role="button"],[role="link"],[role="tab"],[role="checkbox"],[role="radio"],[role="switch"],[role="combobox"],[role="option"],[role^="menuitem"]';
  const boxed = (el) => !el.matches(controls) && !el.closest('a[href],button,summary,label,[role="button"]') && getComputedStyle(el).cursor !== 'pointer' && el.querySelector(controls) !== null;
  const field = (el) => Boolean(el.form) && el.matches('input:not([type="button"],[type="image"],[type="reset"]),textarea,button[type="submit"],button:not([type])');
  const take = (el, component) => {
    const known = found.find((entry) => entry.el === el);
    if (known) { if (component != null) known.components.push(component); return; }
    const { x, y, width, height } = el.getBoundingClientRect();
    const names = [el.getAttribute('aria-label'), el.textContent, el.getAttribute('title'), el.getAttribute('data-blocks-engine-capture-disclosure-label'), ...[...el.querySelectorAll('img[alt]')].map((img) => img.alt)].map(squeeze).filter(Boolean);
    // Something said to open is pressed whatever it is made of.
    const says = component == null || components[component].opens || el.matches('[aria-haspopup],[aria-expanded],[role="tab"],summary');
    el.setAttribute(mark, found.length);
    found.push({
      el, components: component == null ? [] : [component], names, hover: el.matches('a[href][aria-haspopup]'),
      // Only what opens something is pressed: never a control that sends or buys.
      opens: component == null || el.matches('[aria-haspopup],[aria-expanded],[role="tab"],summary') || components[component].opens,
      html: el.outerHTML.slice(0, 2_000), rect: { x, y: y + scrollY, width, height },
      stateless: !says && (boxed(el) || field(el) || (el.matches('a[href]') && /^https?:$/.test(el.protocol) && !el.hash)),
      submits: Boolean(el.form) && el.matches('[type="submit"],[type="image"],button:not([type])'),
      shown: el.checkVisibility({ checkOpacity: true, checkVisibilityCSS: true }) && width > 0 && height > 0 && x + width > 0 && x < innerWidth,
      // A small control on a picture, such as a magnifier.
      picture: [...document.images].some((img) => { const box = img.getBoundingClientRect(), [cx, cy] = [x + width / 2, y + height / 2]; return box.width * box.height > 4 * width * height && cx > box.x && cx < box.right && cy > box.y && cy < box.bottom; }),
    });
  };
  components.forEach(({ selectors }, i) => selectors.flatMap(query).forEach((el) => take(el, i)));
  query(`[${attribute}]`).forEach((el) => take(el, null));
  return found.map(({ el, ...entry }) => entry);
}

// In the imported page: mark the control that stands for the source's: the
// nearest one with one of its names, else one at the same place, else, for a
// control on a picture, the picture there that can itself be pressed. Returns
// how it answers a press: 'press', 'picture' or 'choices' (a native select,
// whose list the browser draws outside the page), or null.
export function markImportedControl({ names, rect, picture }) {
  const mark = 'data-loop-state', norm = (text) => (text || '').replace(/\s+/g, '').toLowerCase();
  const wanted = names.map(norm);
  const shows = (el, checkOpacity = true) => Boolean(el?.checkVisibility({ checkOpacity, checkVisibilityCSS: true }));
  // A select is named by the words around it, with the choice it shows.
  const beside = (select) => {
    const found = [];
    for (let node = select.parentElement, i = 0; node && i < 4; node = node.parentElement, i++) {
      const copy = node.cloneNode(true), selects = [...node.querySelectorAll('select')];
      copy.querySelectorAll('select').forEach((el, at) => el.replaceWith(selects[at].style.opacity === '0' ? '' : selects[at].selectedOptions[0]?.text ?? ''));
      found.push(copy.textContent);
    }
    return found;
  };
  const places = [...document.querySelectorAll('a,button,select,summary,label,[role="button"],[role="tab"],[aria-haspopup],[aria-expanded],[tabindex],[data-blocks-engine-capture-dialog-trigger]')].flatMap((el) => {
    const box = el.getBoundingClientRect(), select = el.matches('select');
    // An unseen select over a drawn button takes the press in its place.
    if (!(shows(el) || (select && shows(el, false) && shows(el.parentElement))) || !box.width || !box.height) return [];
    const own = [el.getAttribute('aria-label'), select ? null : el.textContent, el.getAttribute('title'), ...[...el.querySelectorAll('img[alt]')].map((img) => img.alt), ...(select ? beside(el) : [])].map(norm).filter(Boolean);
    return [{ el, box, named: own.some((name) => wanted.includes(name)), away: Math.hypot(box.x + box.width / 2 - rect.x - rect.width / 2, box.y + scrollY + box.height / 2 - rect.y - rect.height / 2) }];
  });
  const best = (list) => list.reduce((least, one) => (!least || one.away < least.away ? one : least), null);
  const [cx, cy] = [rect.x + rect.width / 2, rect.y + rect.height / 2 - scrollY];
  const holds = ({ el }) => [...el.querySelectorAll('img')].some((img) => { const box = img.getBoundingClientRect(); return shows(img) && cx > box.x && cx < box.right && cy > box.y && cy < box.bottom; });
  let chosen = best(places.filter(({ named }) => named)) ?? best(places.filter((place) => place.away < 40 && !(picture && holds(place)))), kind = 'press';
  if (!chosen && picture) { chosen = best(places.filter(holds)); kind = 'picture'; }
  if (!chosen) return null;
  chosen.el.setAttribute(mark, 'chosen');
  return chosen.el.matches('select') ? 'choices' : kind;
}

// The texts a page shows, one per element that holds text of its own, or only
// those of the choices it offers.
const shownTexts = (choices) => [...document.querySelectorAll(choices ? '[role="option"],[role^="menuitem"],[role="radio"]' : 'body *')].filter((el) => !el.matches('option,script,style') && (choices || [...el.childNodes].some((node) => node.nodeType === Node.TEXT_NODE && node.data.trim())) && el.checkVisibility({ checkOpacity: true, checkVisibilityCSS: true }) && el.getBoundingClientRect().width > 1).map((el) => el.textContent.replace(/\s+/g, ' ').trim());

// The largest picture in the window, as 8 by 8 mean colors with its shape. The
// whole picture is drawn over the page for it: one viewer fits a photo in the
// window and another fills the window with it.
async function largestPicture(page) {
  const shown = await page.evaluate(async () => {
    const seen = [...document.images].flatMap((img) => {
      const { x, y, right, bottom } = img.getBoundingClientRect(), [left, top] = [Math.max(x, 0), Math.max(y, 0)], width = Math.min(right, innerWidth) - left, height = Math.min(bottom, innerHeight) - top;
      const over = width > 0 && height > 0 && document.elementsFromPoint(left + width / 2, top + height / 2);
      return over && over.includes(img) && img.checkVisibility({ checkOpacity: true, checkVisibilityCSS: true }) ? [{ img, width, height }] : [];
    });
    const { img, width, height } = seen.sort((a, b) => b.width * b.height - a.width * a.height)[0] ?? {};
    if (!img || width < 16 || height < 16 || !img.naturalWidth || !img.naturalHeight) return null;
    const whole = new Image(), shape = img.naturalWidth / img.naturalHeight, [w, h] = shape > 1 ? [256, 256 / shape] : [256 * shape, 256];
    whole.src = img.currentSrc;
    if (!await whole.decode().then(() => true, () => false)) return null;
    whole.popover = 'manual';
    whole.style.cssText = `all:initial;position:fixed;left:0;top:0;width:${w}px;height:${h}px;background:#fff;z-index:2147483647`;
    whole.dataset.loopPicture = '';
    // Above an open dialog too.
    document.documentElement.append(whole);
    whole.showPopover();
    whole.style.setProperty('display', 'block');
    return { shape, box: { x: 0, y: 0, width: Math.max(8, Math.floor(w)), height: Math.max(8, Math.floor(h)) } };
  });
  if (!shown) return null;
  const { shape, box } = shown;
  const png = readPng(await page.screenshot({ clip: box, animations: 'disabled' })), cells = Array.from({ length: 64 }, () => [0, 0, 0, 0]);
  for (let y = 0; y < png.height; y++) for (let x = 0; x < png.width; x++) {
    const cell = cells[Math.floor((y * 8) / png.height) * 8 + Math.floor((x * 8) / png.width)], at = (y * png.width + x) * 4;
    for (let c = 0; c < 3; c++) cell[c] += png.data[at + c];
    cell[3]++;
  }
  await page.evaluate(() => document.querySelector('[data-loop-picture]').remove());
  return { shape, colors: cells.map(([r, g, b, n]) => [r / n, g / n, b / n]) };
}
const samePicture = (one, two) => Boolean(one && two) && Math.abs(Math.log(one.shape / two.shape)) < 0.1
  && one.colors.every((color, i) => color.every((value, c) => Math.abs(value - two.colors[i][c]) <= 24));

const boxOf = (page, selector) => page.evaluate((query) => { const { x, y, width, height } = document.querySelector(query).getBoundingClientRect(); return { x, y: y + scrollY, width, height }; }, selector);

// What a page that opened something shows: content that came, went or moved.
const showsOpening = ({ kind }) => /_(missing|extra|changed|size)$|^position$/.test(kind);

// What a page is still fetching, and when it last got something. A beacon or an
// open connection ends no picture of the page.
function watchRequests(page) {
  const open = new Set(), counts = (request) => !/^(ping|eventsource|websocket|other)$/.test(request.resourceType());
  const state = { last: Date.now(), busy: () => open.size > 0 };
  page.on('request', (request) => { if (counts(request)) open.add(request); });
  for (const event of ['requestfinished', 'requestfailed']) page.on(event, (request) => { if (open.delete(request)) state.last = Date.now(); });
  return state;
}
// A page can show something for a few seconds after it scrolled, such as a
// back-to-top button. A difference has to outlast that.
const QUIET_MS = 1_000, LOADING_MS = 20_000;

// Look until the page shows the same twice: what it still loads or moves by
// itself is not what a press does. A panel can arrive in parts, each fetched by
// the one before, and shows the same between them: a page still fetching, or
// that got something a moment ago, is not still yet.
async function untilStill(page, pause) {
  const fetching = requestsOf.get(page), limit = Date.now() + LOADING_MS;
  const loading = () => fetching && Date.now() < limit && (fetching.busy() || Date.now() - fetching.last < QUIET_MS);
  for (let last = null, tries = 0; tries < 20 || loading(); tries++) {
    await page.evaluate(settleLook);
    const now = JSON.stringify(await page.evaluate(readLook, { viewport: true }));
    if (now === last && !loading()) break;
    last = now;
    await page.waitForTimeout(pause);
  }
}
const requestsOf = new WeakMap();
// The pages a held page tried to leave for (holdPage).
const leavingsOf = new WeakMap();

// Show a control at a fixed height of the window, look, press it, wait until
// the page is still, and look again. Both looks are of the window. `idle` does
// all of it but the press, which tells what the page changes by itself.
async function pressAndLook(page, selector, options) {
  const state = { left: false };
  try { return await press(page, selector, options, state); } catch (error) { if (state.left) return { left: true, opens: false }; throw error; }
}
// The texts of `now` that `before` does not have, each as often as it came.
function newTexts(before, now) {
  const had = new Map();
  for (const text of before) had.set(text, (had.get(text) ?? 0) + 1);
  return now.filter((text) => { const left = had.get(text) ?? 0; had.set(text, left - 1); return left <= 0; });
}
async function press(page, selector, { hover, touch, idle = false, top = null, linger = 0 }, state) {
  const look = async () => ({ ...await page.evaluate(readLook, { viewport: true }), png: readPng(await page.screenshot({ animations: 'disabled' })) });
  // A control that stays in the window when the page scrolls needs none. One
  // that something covers there, such as a header that stays, goes lower, and
  // the import's goes where the source's went. What the control draws is what
  // is placed: its box can hold more space on one side than on the other.
  const show = (places) => page.evaluate(({ query, tops }) => {
    const el = document.querySelector(query);
    for (let node = el; node; node = node.parentElement) if (/^(fixed|sticky)$/.test(getComputedStyle(node).position)) return null;
    if (!el?.getClientRects().length) return null;
    // Text kept for screen readers sits in a box of a pixel.
    const boxed = (node) => { const { width, height } = node.getBoundingClientRect(); return width > 1 && height > 1; };
    const drawnTop = () => {
      const drawn = [...el.querySelectorAll('svg,img')].map((node) => node.getBoundingClientRect()), texts = document.createTreeWalker(el, NodeFilter.SHOW_TEXT);
      while (texts.nextNode()) if (texts.currentNode.data.trim() && boxed(texts.currentNode.parentElement)) { const range = document.createRange(); range.selectNode(texts.currentNode); drawn.push(range.getBoundingClientRect()); }
      const tops = drawn.filter(({ width, height }) => width > 1 && height > 1).map(({ y }) => y);
      return tops.length ? Math.min(...tops) : el.getBoundingClientRect().top;
    };
    for (const [i, to] of tops.entries()) {
      scrollBy({ top: drawnTop() - to, behavior: 'instant' });
      const { x, y, width, height } = el.getBoundingClientRect(), hit = document.elementFromPoint(x + width / 2, y + height / 2);
      if (i === tops.length - 1 || (hit && (el.contains(hit) || hit.contains(el)))) return to;
    }
  }, { query: selector, tops: places });
  const { height: windowHeight } = page.viewportSize();
  // A control that starts beside the window, in a row that scrolls sideways,
  // is brought in as a visitor does.
  await page.evaluate((query) => {
    const el = document.querySelector(query), box = el?.getBoundingClientRect(), center = box && box.x + box.width / 2;
    if (box && (center < 0 || center > innerWidth)) el.scrollIntoView({ block: 'nearest', inline: 'center', behavior: 'instant' });
  }, selector);
  const shownAt = await show(top === null ? [120, Math.round(windowHeight / 2), 120] : [top]) ?? 120;
  await untilStill(page, 500);
  await page.waitForTimeout(linger);
  const target = await page.evaluate((query) => {
    const el = document.querySelector(query), { x, y, width, height } = el.getBoundingClientRect();
    return { x: x + width / 2, y: y + height / 2, expanded: el.getAttribute('aria-expanded') };
  }, selector);
  const closed = await look(), texts = [await page.evaluate(shownTexts), await page.evaluate(shownTexts, true)], here = page.url();
  const leavings = leavingsOf.get(page) ?? [], stayed = leavings.length;
  page.on('framenavigated', (frame) => { if (frame === page.mainFrame() && new URL(frame.url()).pathname !== new URL(here).pathname) state.left = true; });
  if (idle) await page.waitForTimeout(100);
  else if (hover && !touch) await page.mouse.move(target.x, target.y);
  else if (touch) await page.touchscreen.tap(target.x, target.y);
  else { await page.mouse.click(target.x, target.y); await page.mouse.move(0, 0); }
  await page.waitForTimeout(600);
  // A link that is followed opens another page, not a state of this one.
  if (state.left || leavings.length > stayed) return { left: true, opens: false };
  const expandedNow = () => page.evaluate((query) => document.querySelector(query)?.getAttribute('aria-expanded') ?? null, selector);
  const shows = (now) => compareLooks({ ...closed, png: null }, now).some(showsOpening);
  // What a page fetches when it is pressed can take a while to show.
  const fetching = requestsOf.get(page), waited = Date.now();
  for (let tries = 0; (tries < 10 || (fetching?.busy() && Date.now() - waited < LOADING_MS)) && target.expanded === await expandedNow() && !shows(await page.evaluate(readLook, { viewport: true })); tries++) await page.waitForTimeout(500);
  await untilStill(page, 200);
  // What opened can have moved the page; show the control where it was.
  if (!hover) { await show([shownAt]); await page.waitForTimeout(linger); await page.evaluate(settleLook); }
  const opened = await look();
  if (state.left) return { left: true, opens: false };
  // A dialog the capture tool built around the recorded content, not the source's.
  const standIn = await page.evaluate(() => [...document.querySelectorAll('.data-blocks-engine-capture-generated-close')].some((el) => el.checkVisibility()));
  const expands = await expandedNow() === 'true' && target.expanded === 'false', changes = compareLooks(closed, opened).filter(showsOpening).map(({ id }) => id);
  return { closed, opened, standIn, expands, changes, opens: expands || changes.length > 0, top: shownAt, came: newTexts(texts[0], await page.evaluate(shownTexts)), offered: newTexts(texts[1], await page.evaluate(shownTexts, true)), picture: await largestPicture(page) };
}

// Reasons a control is not compared that hold on the live page too.
const STRUCTURAL = new Set(['not_known_to_open_anything']);

// In the imported page: whether the marked control puts a product in the shop's
// cart. What it stands for buys, and opens nothing that could be looked at.
const buys = (selector) => Boolean(document.querySelector(selector)?.closest('.single_add_to_cart_button,.add_to_cart_button,[name="add-to-cart"],.wc-block-components-product-button__button'));

// In the source page: a control that shows at no width. `reached` tells whether
// the keyboard still gets there, as it does to a menu's own hidden toggle.
function hiddenControl(selector) {
  let el = null;
  try { el = document.querySelector(selector); } catch { /* No selector of this page. */ }
  el?.focus({ preventScroll: true });
  return { found: el !== null, reached: el !== null && document.activeElement === el };
}

// In the imported page: whether going through its controls with the keyboard
// shows every one of `texts` that the page at rest does not. What says it is
// closed is opened too.
async function reachedByKeyboard({ texts, shown }) {
  const norm = (text) => text.replace(/\s+/g, '').toLowerCase(), pause = (time) => new Promise((resolve) => setTimeout(resolve, time));
  // eslint-disable-next-line no-new-func
  const now = () => new Function(`return (${shown})(false)`)().map(norm), before = now();
  const came = () => { const left = now(); for (const text of before) { const at = left.indexOf(text); if (at >= 0) left.splice(at, 1); } return texts.map(norm).every((text) => { const at = left.indexOf(text); if (at < 0) return false; left.splice(at, 1); return true; }); };
  for (const el of document.querySelectorAll('a[href],button,summary,[tabindex]:not([tabindex="-1"])')) {
    el.focus({ preventScroll: true });
    if (document.activeElement !== el) continue;
    await pause(60);
    if (came()) return true;
    if (!el.matches('button[aria-expanded="false"],summary,[role="button"][aria-expanded="false"]')) continue;
    el.click();
    await pause(400);
    if (came()) return true;
    el.click();
  }
  return false;
}

// Each recorded control pressed on the source and on the import, and what each
// then shows compared. The source is the captured page, whose recorded states
// still open. With `live` (or `liveUrl`), what differs from it or does not open
// there is pressed on the live page, which then decides. What already differed before the press belongs to
// exactVisual and is left out.
export async function openStateVisual({ wpUrl, captureRoot, routes, routeForUrl, importedRoutes = new Map(), widths = WIDTHS, liveUrl = null, live = liveUrl && liveSource(liveUrl), concurrency = 4, waits = WAITS, shots = null }) {
  const check = 'open_state_visual', remaining = [], unmeasured = [];
  const { website, documents } = captureDocuments(captureRoot, routes);
  const file = path.join(captureRoot, EVIDENCE);
  const recorded = new Map((fs.existsSync(file) ? capturedComponents(JSON.parse(fs.readFileSync(file, 'utf8'))) : []).map((page) => [routeForUrl(page.sourceUrl), page]));
  const browser = await launch();
  const jobs = [];
  for (const route of routes) {
    const { recorded: all = [], unresolved = [] } = recorded.get(route) ?? {};
    unmeasured.push(...unresolved.map((ref) => ({ check, route: importedRoutes.get(route) ?? route, width: null, subject: ref, reason: 'unresolved_component' })));
    const components = all.map((component) => ({
      kind: component.kind, status: component.status, selector: component.selector, like: JSON.stringify([component.selector, component.states]), opens: component.kind !== 'unsupported' && component.kind !== 'filter',
      selectors: [...new Set([...(component.transitions ?? []).map(({ trigger }) => trigger?.selector), ...(component.states ?? []).map(({ evidence }) => evidence?.trigger?.selector), component.kind === 'tabs' || component.kind === 'carousel' ? null : component.selector].filter(Boolean))],
    }));
    jobs.push({ route, components, seen: new Set() });
  }
  const sources = [
    { name: 'capture', url: (route) => CAPTURE_ORIGIN + route, visit: (work) => work((context) => serveCapture(context, website, documents)), has: (route) => documents.has(route) },
    ...(live ? [{ name: 'live', url: live.href, visit: live.visit, has: () => true }] : []),
  ];
  const visit = async (width, url, prepare, work) => {
    const options = contextAt(width), context = await browser.newContext(options);
    try {
      await prepare?.(context);
      const page = await context.newPage();
      requestsOf.set(page, watchRequests(page));
      await open(page, url);
      if (options.isMobile) await showUnscaled(page);
      leavingsOf.set(page, await holdPage(page));
      await page.evaluate(scrollThrough);
      await page.evaluate(settleLook);
      return await work(page, options);
    } finally { await context.close(); }
  };
  const pressSource = (source, job, width, index, patience = 0, idle = false, linger = 0) => source.visit((prepare) => visit(width, source.url(job.route), prepare, async (page, options) => {
    await page.waitForTimeout(patience);
    const control = (await page.evaluate(markSourceControls, { components: job.components }))[index], selector = `[data-loop-state="${index}"]`;
    if (!control?.shown) throw new Error('control_gone_on_second_load');
    return { control, rect: await boxOf(page, selector), ...await pressAndLook(page, selector, { hover: control.hover, touch: options.hasTouch, idle, linger }) };
  }));
  // The source with the control open. A page still starting up does not answer a
  // press yet, and one that changes by itself then looks opened: a change it
  // also makes when nothing is pressed opens nothing, and it is given longer.
  const openSource = async (source, job, width, index, linger = 0) => {
    let pressed;
    for (const patience of [0, ...waits.press]) {
      pressed = await pressSource(source, job, width, index, patience, false, linger);
      if (pressed.left || pressed.expands) return pressed;
      if (!pressed.opens) continue;
      const { changes } = await pressSource(source, job, width, index, patience, true);
      if (pressed.changes.some((id) => !changes.includes(id))) return pressed;
    }
    return { ...pressed, opens: false };
  };
  const pressImport = (route, width, { control, rect, top }, linger = 0) => visit(width, new URL(route, wpUrl).href, null, async (page, options) => {
    const kind = await page.evaluate(markImportedControl, { names: control.names, rect, picture: control.picture }), selector = '[data-loop-state="chosen"]';
    if (!kind) return null;
    if (kind === 'choices') return { kind, opens: true, choices: await page.evaluate((query) => [...document.querySelector(query).options].filter((option) => !option.hidden).map((option) => option.text.replace(/\s+/g, ' ').trim()), selector) };
    return { kind, ...await pressAndLook(page, selector, { hover: control.hover, touch: options.hasTouch, top, linger }) };
  });
  const buysOnImport = (route, width, { names, picture, rect }) => visit(width, new URL(route, wpUrl).href, null, async (page) => await page.evaluate(markImportedControl, { names, rect, picture }) === 'press' && page.evaluate(buys, '[data-loop-state="chosen"]'));
  // A control that led to another page on the live site does so on each page
  // that has the same one, such as a menu they share. By width and markup.
  const ledAway = new Set(), sharedKey = (width, control) => `${width} ${control.html}`;
  // What stands for the source's own menu or picture viewer is drawn by the
  // browser or by the shop software. What it offers has to be the same: the
  // choices in their order, or the picture.
  const equivalent = (original, imported) => {
    if (imported.kind === 'choices') {
      // A menu that does not mark its choices shows them one after another.
      const at = original.came.indexOf(imported.choices[0]), offered = original.offered.length ? original.offered : at < 0 ? original.came : original.came.slice(at, at + imported.choices.length);
      return JSON.stringify(offered) === JSON.stringify(imported.choices) ? null : { kind: 'choices_differ', source: offered.slice(0, 20), imported: imported.choices.slice(0, 20) };
    }
    return samePicture(original.picture, imported.picture) ? null : { kind: 'picture_differs' };
  };
  // What the open states differ in and the closed ones do not.
  const cause = ({ id, kind, subject, moved }) => (moved ? `${kind}|${subject}|${JSON.stringify(moved)}` : id);
  // A difference that shows through what opened over it, such as another file of
  // a picture under a translucent layer, has lost its cause but was there before:
  // no pixel that is unlike the source's differs more than it did.
  const apart = (one, two, x, y) => (x < Math.min(one.width, two.width) && y < Math.min(one.height, two.height) ? Math.max(...[0, 1, 2].map((c) => Math.abs(one.data[(y * one.width + x) * 4 + c] - two.data[(y * two.width + x) * 4 + c]))) : 0);
  const showsThrough = (source, imported, { kind, rects, importedRects }) => kind === 'pixels' && rects.concat(importedRects).length > 0 && rects.concat(importedRects).every(({ x, y, w, h }) => {
    for (let py = Math.floor(y); py < y + h; py++) for (let px = Math.floor(x); px < x + w; px++) if (apart(source.opened.png, imported.opened.png, px, py) > apart(source.closed.png, imported.closed.png, px, py) + 1 && !samePixel(source.opened.png, imported.opened.png, px, py)) return false;
    return true;
  });
  const onlyOpen = (source, imported) => {
    const before = new Set(compareLooks(source.closed, imported.closed).map(cause));
    return compareLooks(source.opened, imported.opened).filter((entry) => !before.has(cause(entry)) && !showsThrough(source, imported, entry));
  };
  try {
    // By control: why it was not compared, and what differs from the captured
    // page. The live page is asked about those two, and about recorded controls
    // the captured page shows at no width.
    const cells = jobs.flatMap((job) => widths.map((width) => ({ job, width, missed: new Map(), differing: new Map(), settled: new Set(), leading: new Map() })));
    for (const source of sources) {
      const last = source === sources.at(-1);
      const absent = new Map(jobs.map((job) => [job, new Set(job.components.flatMap(({ opens }, i) => (opens && !job.seen.has(i) ? [i] : [])))]));
      await pool(cells, concurrency, async ({ job, width, missed, differing, settled, leading }) => {
        const route = importedRoutes.get(job.route) ?? job.route, where = { route, width };
        const asks = (key, control) => !settled.has(key) && (source.name === 'capture' || differing.has(key) || (missed.has(key) && !STRUCTURAL.has(missed.get(key).reason)) || Boolean(control?.components.some((i) => absent.get(job).has(i))));
        // Neither a control that leads to another page nor one that does nothing
        // has an open state. The import's has to do the same.
        const opensNothing = async (key, subject, control, left) => {
          const press = () => pressImport(route, width, { control, rect: control.rect, top: null });
          const wrongIn = (imported) => (!imported ? 'control_missing' : left && !imported.left ? 'does_not_lead_away' : imported.opens ? 'opens_on_the_import_only' : null);
          const wrong = wrongIn(await press()), again = wrong && wrongIn(await press());
          missed.delete(key); differing.delete(key); settled.add(key);
          if (wrong) (again ? remaining : unmeasured).push({ check, ...where, subject, ...(again ? {} : { reason: 'difference_not_repeated' }), evidence: { kind: again || wrong, control: subject, state_source: source.name } });
        };
        try {
          if (!source.has(job.route)) return;
          if (source.name === 'live') for (const [key, { subject, control }] of leading) if (missed.has(key) && ledAway.has(sharedKey(width, control))) await opensNothing(key, subject, control, true);
          if (source.name === 'live' && !absent.get(job).size && ![...missed.keys(), ...differing.keys()].some((key) => asks(key))) return;
          const controls = await source.visit((prepare) => visit(width, source.url(job.route), prepare, (page) => page.evaluate(markSourceControls, { components: job.components })));
          const named = {};
          for (const [index, control] of controls.entries()) {
            // The same control on either source: the nth shown one of its name.
            const name = (control.names[0] ?? '').toLowerCase(), nth = control.shown ? named[name] = (named[name] ?? 0) + 1 : 0, key = `${name} ${nth}`;
            for (const component of control.components) if (control.shown) job.seen.add(component);
            if (!control.shown || !asks(key, control)) continue;
            const subject = control.names[0] || job.components[control.components[0]]?.selector || 'control';
            const skip = (reason) => differing.has(key) || missed.set(key, { check, ...where, subject, reason, evidence: { source: source.name, kind: job.components[control.components[0]]?.kind ?? 'dialog', selector: job.components[control.components[0]]?.selector ?? null } });
            const nothing = () => { missed.delete(key); settled.add(key); };
            if (control.stateless) { nothing(); continue; }
            try {
              if (!control.opens || control.submits) {
                if (await buysOnImport(route, width, control)) nothing(); else skip('not_known_to_open_anything');
                continue;
              }
              const original = source.name === 'live' && ledAway.has(sharedKey(width, control)) ? { left: true } : await openSource(source, job, width, index);
              if (original.left || !original.opens) {
                // The capture kept no script that could answer the press, and a
                // recorded state that does not open again is no proof of none.
                if (source.name !== 'live' || (!original.left && control.components.some((i) => job.components[i].opens))) {
                  skip(original.left ? 'leads_to_another_page' : 'opens_nothing_on_the_source');
                  if (original.left) leading.set(key, { subject, control });
                  continue;
                }
                if (original.left) ledAway.add(sharedKey(width, control));
                await opensNothing(key, subject, control, Boolean(original.left));
                continue;
              }
              if (original.standIn) { skip('the_capture_opens_a_stand_in'); continue; }
              missed.delete(key); differing.delete(key);
              const found = [], trigger = { control: subject, state_source: source.name };
              // The last source to open the control decides.
              const settle = () => (found.length && !last ? differing.set(key, found) : (settled.add(key), remaining.push(...found)));
              const fail = (kind) => found.push({ check, ...where, subject, evidence: { kind, ...trigger } });
              const imported = await pressImport(route, width, original);
              if (!imported) { fail('control_missing'); settle(); continue; }
              if (!imported.opens) {
                if ((await pressImport(route, width, original))?.opens) unmeasured.push({ check, ...where, subject, reason: 'difference_not_repeated' });
                else { fail('does_not_open'); saveShots(shots, shotName('open', job.route, width, subject, index), [original.opened, imported.opened].map((side) => side ?? {})); }
                settle();
                continue;
              }
              if (imported.kind !== 'press') {
                const difference = equivalent(original, imported);
                if (difference) { found.push({ check, ...where, subject, evidence: { ...difference, ...trigger } }); saveShots(shots, shotName('open', job.route, width, subject, index), [original.opened, imported.opened ?? {}]); }
                settle();
                continue;
              }
              let entries = onlyOpen(original, imported);
              if (!entries.length) { settle(); continue; }
              const lookAgain = async () => { const again = await openSource(source, job, width, index, waits.linger), pressed = again.opens ? await pressImport(route, width, again, waits.linger) : null; return pressed?.opens ? onlyOpen(again, pressed) : null; };
              const second = await lookAgain(), repeated = new Set((second ?? []).map(({ id }) => id));
              // A page can load differently once. Two more loads that both show no
              // difference at all outweigh the one that did.
              if (second?.length === 0 && (await lookAgain())?.length === 0) { settle(); continue; }
              const unrepeated = entries.filter(({ id }) => !repeated.has(id)).map((entry) => ({ ...publish(check, entry, where, `${subject}: `), reason: 'difference_not_repeated' }));
              // The live page is asked about these as well.
              if (unrepeated.length && !last) found.push(...unrepeated); else unmeasured.push(...unrepeated);
              entries = entries.filter(({ id }) => repeated.has(id));
              found.push(...entries.map((entry) => publish(check, { ...entry, ...trigger }, where, `${subject}: `)));
              settle();
              if (entries.length) saveShots(shots, shotName('open', job.route, width, subject, index), [original.opened, imported.opened]);
            } catch (error) { skip(reasonOf(error)); }
          }
        } catch (error) { unmeasured.push({ check, ...where, subject: 'page', reason: reasonOf(error), evidence: { source: source.name } }); }
      });
    }
    for (const { missed, differing } of cells) {
      // What the live page did not open keeps the comparison with the capture;
      // where it could not be asked, that comparison is not the last word.
      for (const entry of [...differing.values()].flat()) (entry.reason || live?.refused ? unmeasured : remaining).push(live?.refused ? { ...entry, reason: 'live_source_refused' } : entry);
      unmeasured.push(...missed.values());
    }
    // A recorded control that shows at no width: nobody can press one that the
    // keyboard does not reach either. What the keyboard opens on the live page
    // has to open with it on the import.
    const opened = new Map(), widest = [...widths].sort((a, b) => b - a);
    const hidden = jobs.flatMap(({ route, components, seen }) => components.flatMap((component, i) => (seen.has(i) ? [] : [{ route, component }])));
    const source = sources.at(-1);
    await pool(hidden, concurrency, async ({ route, component: { kind, status, selector, opens, like } }) => {
      const where = { route: importedRoutes.get(route) ?? route, width: null }, evidence = { kind, status };
      const skip = (reason) => unmeasured.push({ check, ...where, subject: selector, reason, evidence });
      if (opens || !documents.has(route)) { skip('control_not_shown_on_the_source'); return; }
      try {
        // A menu that pages share is recorded alike on each of them.
        if (!opened.has(like)) {
          const reach = (width) => source.visit((prepare) => visit(width, source.url(route), prepare, async (page) => {
            let state;
            for (const patience of live ? waits.look : [0]) {
              await page.waitForTimeout(patience);
              state = await page.evaluate(hiddenControl, selector);
              if (!state.reached) continue;
              if (!live) return 'control_only_for_the_keyboard';
              await page.waitForTimeout(500);
              const before = await page.evaluate(shownTexts);
              await page.keyboard.press('Enter');
              await page.waitForTimeout(1_000);
              const came = newTexts(before, await page.evaluate(shownTexts));
              if (came.length) return { width, texts: came };
            }
            return !state.found ? null : state.reached ? 'opens_nothing_on_the_source' : { texts: [] };
          }));
          // Each device can have a document of its own, and one of them has it.
          opened.set(like, (async () => { for (const width of widest) { const answer = await reach(width); if (answer) return answer; } return 'control_not_shown_on_the_source'; })());
        }
        const answer = await opened.get(like);
        if (typeof answer === 'string') { skip(answer); return; }
        const { width, texts } = answer;
        if (!texts.length) return;
        const reaches = () => visit(width, new URL(where.route, wpUrl).href, null, (page) => page.evaluate(reachedByKeyboard, { texts, shown: String(shownTexts) }));
        if (!await reaches() && !await reaches()) remaining.push({ check, ...where, subject: selector, evidence: { kind: 'keyboard_does_not_open', texts: texts.slice(0, 20), state_source: 'live' } });
      } catch (error) { skip(reasonOf(error)); }
    });
  } finally { await browser.close(); }
  return inOrder({ remaining, unmeasured }, routes.map((route) => importedRoutes.get(route) ?? route));
}

// A session for the first administrator, ended by `end`. The editor's welcome
// guide and settings sidebar would cover or narrow the canvas (editor.mjs). A
// blog post is opened with its template shown, as its page shows it; the editor
// does so by itself only for types whose theme support asks for it.
function editorSession(wp) {
  const { user, theme, token, cookies } = JSON.parse(wp('eval', `$user = get_users( array( 'role' => 'administrator', 'number' => 1 ) )[0]; $until = time() + 6 * HOUR_IN_SECONDS; $token = WP_Session_Tokens::get_instance( $user->ID )->create( $until ); $cookies = array(); foreach ( array( 'auth' => AUTH_COOKIE, 'secure_auth' => SECURE_AUTH_COOKIE, 'logged_in' => LOGGED_IN_COOKIE ) as $scheme => $name ) $cookies[] = array( 'name' => $name, 'value' => wp_generate_auth_cookie( $user->ID, $until, $scheme, $token ) ); echo wp_json_encode( array( 'user' => $user->ID, 'theme' => get_stylesheet(), 'token' => $token, 'cookies' => $cookies ) );`));
  const preferences = JSON.stringify({ 'core/edit-post': { welcomeGuide: false }, core: { isComplementaryAreaVisible: false, renderingModes: { [theme]: { post: 'template-locked' } } } });
  wp('user', 'meta', 'update', String(user), 'wp_persisted_preferences', preferences, '--format=json');
  return { cookies, end: () => wp('eval', `WP_Session_Tokens::get_instance( ${Number(user)} )->destroy( '${token}' );`) };
}

// The whole of a scrolled document as one picture, window by window, with the
// look of it at rest at the top. A sticky element would show in each window,
// and a fixed one belongs to the first only. `clip` is where the document's
// window lies in the page; `frame` runs code in the document.
async function lookInWindows(page, frame, clip, places = []) {
  await frame.evaluate(scrollThrough);
  await frame.evaluate(() => { for (const el of document.querySelectorAll('body *')) if (getComputedStyle(el).position === 'sticky') { el.style.setProperty('position', 'relative', 'important'); el.style.setProperty('inset', 'auto', 'important'); } });
  await frame.evaluate(settleLook);
  if (places.length) await frame.evaluate(layerAt, places);
  const look = await frame.evaluate(readLook, { skip: '.block-list-appender,.block-editor-block-list__insertion-point,.components-popover,[data-rich-text-placeholder]' });
  const png = new PNG({ width: clip.width, height: Math.max(look.height, clip.height) });
  for (let y = 0; y < look.height; y += clip.height) {
    const top = await frame.evaluate((to) => { scrollTo({ top: to, behavior: 'instant' }); return new Promise((resolve) => requestAnimationFrame(() => requestAnimationFrame(() => resolve(Math.round(scrollY))))); }, y);
    const part = readPng(await page.screenshot({ clip, animations: 'disabled' }));
    PNG.bitblt(part, png, 0, 0, clip.width, Math.min(clip.height, png.height - top), 0, top);
    if (!y) await frame.evaluate(() => { for (const el of document.querySelectorAll('body *')) if (getComputedStyle(el).position === 'fixed') el.style.setProperty('visibility', 'hidden', 'important'); });
    if (top < y) break;
  }
  return { ...look, png };
}

// Both sides of each imported page at one canvas width: `frontLook(route)` and
// `canvasLook(id)`, the editor of a post. `idOf` names a route's post, and
// `noEditor` the routes of types that have no block editor. Nothing is saved.
async function openEditorLooks({ wpUrl, site, wpCli, routes, importedRoutes, width, height }) {
  const wp = wordpressRunner(site, wpCli), key = (route) => decodeURIComponent(route).replace(/(.)\/$/, '$1');
  const pages = new Map(JSON.parse(wp('post', 'list', '--post_type=page,post', '--post_status=publish', '--fields=ID,url', '--format=json')).map(({ ID, url }) => [key(new URL(url).pathname), ID]));
  // Other types are looked up by their address: one with a block editor is
  // compared too, and one without, such as a shop's product, has none.
  const others = routes.map((route) => importedRoutes.get(route) ?? route).filter((route) => !pages.has(key(route))), noEditor = new Set();
  for (const [route, id, editable] of others.length ? JSON.parse(wp('eval', `require_once ABSPATH . 'wp-admin/includes/post.php'; $found = array(); foreach ( json_decode( '${JSON.stringify(others).replace(/['\\]/g, '\\$&')}' ) as $route ) { $id = url_to_postid( home_url( $route ) ); if ( $id > 0 ) $found[] = array( $route, $id, use_block_editor_for_post( $id ) ); } echo wp_json_encode( $found );`)) : []) {
    if (editable) pages.set(key(route), id);
    else noEditor.add(route);
  }
  const session = editorSession(wp);
  const browser = await launch();
  const frontLook = async (route, places) => {
    const context = await browser.newContext({ viewport: { width, height } });
    try {
      const page = await context.newPage();
      await open(page, new URL(route, wpUrl).href);
      return await lookInWindows(page, page, { x: 0, y: 0, width, height }, places);
    } finally { await context.close(); }
  };
  const canvasLook = async (id, places, findPlaceholders = false) => {
    const context = await browser.newContext({ viewport: { width, height: height + 100 } });
    try {
      await context.addCookies(session.cookies.map((cookie) => ({ ...cookie, url: wpUrl })));
      const page = await context.newPage();
      await open(page, new URL(`/wp-admin/post.php?post=${id}&action=edit`, wpUrl).href);
      await page.waitForFunction(() => window.wp?.data?.select('core/editor')?.__unstableIsEditorReady?.(), null, { timeout: NAVIGATION_TIMEOUT_MS });
      await page.waitForFunction(renderingModeSettled, null, { timeout: 30_000 });
      await page.waitForFunction(templatePartsRendered, null, { timeout: 30_000 });
      const canvas = page.locator('iframe[name="editor-canvas"]');
      await canvas.waitFor({ timeout: 30_000 }).catch(() => { throw new Error('canvas_is_not_a_frame'); });
      const frame = await (await canvas.elementHandle()).contentFrame();
      await frame.waitForFunction(() => !document.querySelector('.components-spinner'), null, { timeout: 60_000 }).catch(() => {});
      // Give the canvas the front end's window: the same width for the same
      // layout, and the same height for lengths that follow it.
      for (let tries = 0; tries < 3; tries++) {
        const inner = await frame.evaluate(() => ({ width: innerWidth, height: innerHeight })), outer = page.viewportSize();
        if (inner.width === width && inner.height === height) break;
        await page.setViewportSize({ width: outer.width + width - inner.width, height: outer.height + height - inner.height });
        await page.waitForTimeout(500);
      }
      const inner = await frame.evaluate(() => ({ width: innerWidth, height: innerHeight }));
      if (inner.width !== width || inner.height !== height) throw new Error(`canvas_width_differs: ${inner.width}x${inner.height}`);
      await page.waitForLoadState('networkidle', { timeout: 5_000 }).catch(() => {});
      // The editor's header drops a shadow on the first row of the canvas, which
      // every window of a scrolled page would show. It is outside the document.
      await page.addStyleTag({ content: '* { box-shadow: none !important; }' });
      const box = await canvas.boundingBox();
      const placeholders = findPlaceholders ? await seenPlaceholders(frame) : [];
      return { ...await lookInWindows(page, frame, { x: Math.round(box.x), y: Math.round(box.y), width, height }, places), placeholders };
    } finally { await context.close(); }
  };
  return { frontLook, canvasLook, idOf: (route) => pages.get(key(route)), noEditor, close: async () => { await browser.close(); session.end(); } };
}

// What breaks a page's editor (editor-breakage.mjs), as findings with their
// route and width. What a second look at both sides does not show again is
// left out. A page that cannot be opened is a finding that says so. Routes that
// were not checked, with the reason, are in `notJudged`, and those of a type
// without a block editor, where there is nothing to check, in `withoutEditor`.
export async function editorBreakageFindings({ wpUrl, site, wpCli, routes, importedRoutes = new Map(), width = 1440, height = 900, concurrency = 3 }) {
  const findings = [], notJudged = [], withoutEditor = [], order = routes.map((route) => importedRoutes.get(route) ?? route);
  const { frontLook, canvasLook, idOf, noEditor, close } = await openEditorLooks({ wpUrl, site, wpCli, routes, importedRoutes, width, height });
  try {
    await pool(order, concurrency, async (route) => {
      const id = idOf(route);
      if (!id) {
        if (noEditor.has(route)) withoutEditor.push({ route, width, reason: 'post_type_without_a_block_editor' });
        else notJudged.push({ route, width, reason: 'not_a_page_with_a_block_editor' });
        return;
      }
      const look = async () => { const [front, canvas] = [await frontLook(route), await canvasLook(id, [], true)]; return editorBreakage(front, canvas); };
      const twice = (error) => look().catch(() => { throw error; });
      try {
        const first = await look().catch(twice);
        const again = first.length ? new Set((await look()).map(({ check }) => check)) : null;
        findings.push(...first.filter(({ check }) => again.has(check)).map((finding) => ({ ...finding, route, width })));
      } catch (error) { findings.push({ check: 'editor_breakage', subject: 'editor_breakage', measured: false, evidence: reasonOf(error), route, width }); }
    });
  } finally { await close(); }
  const inRouteOrder = (list) => list.sort((a, b) => order.indexOf(a.route) - order.indexOf(b.route));
  return { findings: inRouteOrder(findings), notJudged: inRouteOrder(notJudged), withoutEditor: inRouteOrder(withoutEditor) };
}

// Each imported page in the block editor against its front end, at one canvas
// width. `routes` are source routes, as for exactVisual. Nothing is saved.
export async function editorVisual({ wpUrl, site, wpCli, routes, importedRoutes = new Map(), width = 1440, height = 900, concurrency = 3, shots = null }) {
  const check = 'editor_visual', remaining = [], unmeasured = [];
  const { frontLook, canvasLook, idOf, noEditor, close } = await openEditorLooks({ wpUrl, site, wpCli, routes, importedRoutes, width, height });
  try {
    await pool(routes, concurrency, async (sourceRoute) => {
      const route = importedRoutes.get(sourceRoute) ?? sourceRoute, where = { route, width }, id = idOf(route);
      if (!id && noEditor.has(route)) return;
      if (!id) { unmeasured.push({ check, ...where, subject: 'page', reason: 'not_a_page_with_a_block_editor' }); return; }
      try {
        const { entries, unstable, looks } = await lastingDifferences((places) => frontLook(route, places), (places) => canvasLook(id, places));
        const named = (entry) => { const { source, imported, imported_selector: editor, ...rest } = entry; return { ...rest, frontend: source, editor: imported, ...(editor === undefined ? {} : { editor_selector: editor }) }; };
        remaining.push(...entries.map((entry) => publish(check, named(entry), where)));
        unmeasured.push(...unstable.map(({ entry, reason }) => ({ ...publish(check, named(entry), where), reason })));
        if (entries.length) saveShots(shots, shotName('editor', route, width), looks);
      } catch (error) { unmeasured.push({ check, ...where, subject: 'page', reason: reasonOf(error) }); }
    });
  } finally { await close(); }
  return inOrder({ remaining, unmeasured }, routes.map((route) => importedRoutes.get(route) ?? route));
}
