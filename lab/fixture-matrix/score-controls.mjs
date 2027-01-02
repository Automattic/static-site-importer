// Does the import still do what the original does? Presses each control of the
// original front page at phone and desktop width, and the same control of the
// import when the original reacted. Numbers only, no gate.
//
//   node score-controls.mjs --source <url> --import <url> --out <file.json>
//
// The pressing itself is the import loop's (lab/import-loop/dead-controls.mjs).
import { writeFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { chromium } from 'playwright';
import { UPLOAD_DATE } from '../import-loop/upload.mjs';
import { DEVICES } from '../import-loop/captured-popups.mjs';
import { controlPage, pairControls, PATIENCE_MS, watchPage } from '../import-loop/dead-controls.mjs';

const WIDTHS = [{ width: 390, context: DEVICES[0].context }, { width: 1280, context: { viewport: { width: 1280, height: 900 } } }];
// Different controls pressed per width; copies of one count once.
const CONTROLS_PER_WIDTH = 40;
// What a press opened may still be moving.
const OPENED_MS = 700;
// Rows of an opened menu whose distance differs by more look different.
const ROW_TOLERANCE_PX = 4;

// WordPress writes the sign of an accordion as text into its button.
const norm = (name) => name.replace(/\s+/g, '').toLowerCase().replace(/(.)[+−–×▾▼›→↓]+$/u, '$1');

// In the page: let the clock run from the given date. Playwright's own clock
// also hides the page's navigation timing, which WordPress reads before its
// menus and slideshows start.
function startAt(from) {
  const Native = Date, shift = from - Native.now();
  window.Date = class extends Native {
    constructor(...args) { super(...(args.length ? args : [Native.now() + shift])); }
    static now() { return Native.now() + shift; }
  };
}

// In the page: the texts a visitor sees, with the height they stand at.
function visibleTexts() {
  const texts = [], walker = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT);
  while (walker.nextNode()) {
    const el = walker.currentNode.parentElement, text = walker.currentNode.data.replace(/\s+/g, '').toLowerCase();
    if (!text || el.closest('script,style,noscript,template') || !el.checkVisibility({ checkOpacity: true, checkVisibilityCSS: true })) continue;
    const range = document.createRange();
    range.selectNodeContents(walker.currentNode);
    const { left, right, top, width, height } = range.getBoundingClientRect();
    if (width > 1 && height > 1 && right > 0 && left < innerWidth) texts.push({ text, link: Boolean(el.closest('a,button')), y: Math.round(top + scrollY) });
  }
  return texts;
}

/** The control of the import that stands for `control`: same name and place among those, or the menu button WordPress names itself. */
export function counterpart(control, imported) {
  const usable = imported.filter(({ shown }) => shown);
  const named = usable.filter((other) => other.names.some((name) => control.names.some((own) => norm(own) === norm(name))));
  if (named.length) return named.find(({ press }) => press) ?? named[0];
  return control.menu ? usable.find(({ selector }) => /^\.wp-block-navigation.* button/.test(selector) && selector.includes('wp-block-navigation')) : undefined;
}

/** How the import's reaction to one press compares with the original's. */
export function judge(original, reaction) {
  if (!reaction || reaction.skipped) return { state: 'missing' };
  if (!reaction.effect) return { state: 'dead' };
  const wanted = [...new Set(original.opened.map(({ text }) => text))];
  const shown = new Set(reaction.opened.map(({ text }) => text));
  if (wanted.length && wanted.filter((text) => shown.has(text)).length < wanted.length / 2) return { state: 'opens_something_else' };
  // Two neighbouring links of an opened menu, as far apart as in the original?
  const at = (opened, text) => opened.find((row) => row.link && row.text === text)?.y;
  const [first, second] = original.menu ? original.opened.filter(({ link, text }) => link && at(reaction.opened, text) !== undefined).map(({ text }) => text) : [];
  if (!second) return { state: 'works' };
  const rows = [original.opened, reaction.opened].map((opened) => at(opened, second) - at(opened, first));
  return { state: 'works', ...(Math.abs(rows[0] - rows[1]) > ROW_TOLERANCE_PX ? { rows } : {}) };
}

// The texts that came with a press. A menu's links often stand in the footer
// too, so a text also counts when it shows more often than before.
function appeared(before, after) {
  const left = Map.groupBy(before, ({ text }) => text);
  return after.filter(({ text, y }) => {
    const same = left.get(text);
    if (!same?.length) return true;
    if (after.filter((other) => other.text === text).length <= before.filter((other) => other.text === text).length) return false;
    const at = same.findIndex((other) => other.y === y);
    if (at < 0) return true;
    same.splice(at, 1);
    return false;
  });
}

async function react(tab, page, control) {
  let result = { skipped: 'not_shown' };
  for (const patience of PATIENCE_MS) {
    if (!tab.clean) {
      // A cart or a chosen theme must not reach the next press.
      await page.evaluate(() => { localStorage.clear(); sessionStorage.clear(); }).catch(() => {});
      await page.context().clearCookies();
      await tab.load();
    }
    const before = await page.evaluate(visibleTexts);
    result = await tab.press(control, patience);
    if (result.effect) {
      // A press that left the page has nothing to compare here.
      const opened = result.effect === 'navigation' ? [] : await page.waitForTimeout(OPENED_MS).then(() => page.evaluate(visibleTexts)).catch(() => []);
      return { ...result, opened: appeared(before, opened) };
    }
    tab.spoil();
  }
  return result;
}

/** One row per width: what reacts in the original, and which of it works in the import. */
export async function scoreControls({ sourceUrl, importUrl, now = UPLOAD_DATE }) {
  const browser = await chromium.launch();
  try {
    return await Promise.all(WIDTHS.map(async ({ width, context: options }) => {
      const open = async (url) => {
        const context = await browser.newContext(options);
        await context.addInitScript(watchPage);
        await context.addInitScript(startAt, Date.parse(now));
        const page = await context.newPage(), errors = new Set();
        const report = (text) => errors.add(text.split('\n')[0].slice(0, 200));
        page.on('pageerror', (error) => report(String(error)));
        // A file that does not load is no error of a script.
        page.on('console', (message) => { if (message.type() === 'error' && !/^Failed to load resource/.test(message.text())) report(message.text()); });
        const tab = controlPage(context, page, { url, touch: Boolean(options.hasTouch) });
        await tab.load();
        return { page, tab, errors };
      };
      const [source, imported] = await Promise.all([open(sourceUrl), open(importUrl)]);
      const all = pairControls(await source.tab.read(), []).filter(({ copy }) => copy === 0);
      const row = { width, reacts: 0, works: 0, broken: [], rows: [], ...(all.length > CONTROLS_PER_WIDTH ? { not_pressed: all.length - CONTROLS_PER_WIDTH } : {}) };
      for (const control of all.slice(0, CONTROLS_PER_WIDTH)) {
        const original = await react(source.tab, source.page, control);
        if (!original.effect) continue;
        row.reacts++;
        // WordPress names its menu button itself.
        const menu = original.opened.filter(({ link }) => link).length > 1;
        original.menu = menu;
        const { state, rows } = judge(original, await react(imported.tab, imported.page, (controls) => counterpart({ ...control, menu }, controls)));
        if (state === 'works') row.works++; else row.broken.push({ label: control.label.slice(0, 60), state, did: original.effect });
        if (rows) row.rows.push({ label: control.label.slice(0, 60), original: rows[0], imported: rows[1] });
      }
      const known = source.errors;
      return { ...row, script_errors: [...imported.errors].filter((text) => !known.has(text)), original_script_errors: known.size };
    }));
  } finally { await browser.close(); }
}

if (process.argv[1] === fileURLToPath(import.meta.url)) {
  const args = Object.fromEntries(process.argv.slice(2).reduce((pairs, value, index, all) => (value.startsWith('--') ? [...pairs, [value.slice(2), all[index + 1]]] : pairs), []));
  const result = await scoreControls({ sourceUrl: args.source, importUrl: args.import }).catch((error) => ({ error: error.message.split('\n')[0] }));
  writeFileSync(args.out, JSON.stringify(result));
  if (result.error) { console.error(result.error); process.exitCode = 1; }
}
