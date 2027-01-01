import fs from 'node:fs';
import path from 'node:path';
import { CAPTURE_ORIGIN, serveCapture } from './capture-pages.mjs';
import { launchChromium } from './playwright.mjs';
import { UPLOAD_FILES, UPLOAD_MARKER } from './upload.mjs';

const typographyFailure = /^(?:text )?typography differs for (\d+) matched text run\(s\):/;
const style = ({ fontFamily, fontWeight, fontSize, lineHeight, letterSpacing }) => JSON.stringify([fontFamily, fontWeight, fontSize, lineHeight, letterSpacing]);
const sameRun = (a, b) => style(a) === style(b) && Number.isFinite(a.advance) && a.advance === b.advance;
const hasUnloadedFont = (run) => run.loaded === false || run.primaryLoaded === false;

// The compare client matches repeated text without its DOM role. Identify
// surplus source variants without relying on the message's truncated samples.
// If any shared copy run has a new style, or otherwise matching repeats have
// changed order, leave the finding alone: the correction is not proven.
function ambiguousRuns(score, count) {
  if (!Array.isArray(score.source?.typography) || !Array.isArray(score.liberated?.typography)) return null;
  const source = Map.groupBy(score.source.typography, run => run.key);
  const copy = Map.groupBy(score.liberated.typography, run => run.key);
  const ambiguous = new Map();
  for (const [key, runs] of copy) {
    const originals = source.get(key);
    if (!originals) continue; // Unmatched text is measured separately.
    if ([...originals, ...runs].some(hasUnloadedFont) || !runs.every(run => originals.some(original => sameRun(original, run)))) return null;
    const surplus = originals.filter(original => !runs.some(run => sameRun(original, run)));
    if (surplus.length) {
      if (!runs.every(run => sameRun(run, runs[0]))) return null;
      const pairedSurplus = originals.slice(0, runs.length).filter(run => !sameRun(run, runs[0]));
      if (pairedSurplus.length !== surplus.length) return null;
      ambiguous.set(key, { surplus, visible: runs[0] });
    } else if (!runs.slice(0, originals.length).every((run, index) => sameRun(run, originals[index]))) return null;
  }
  const surplusCount = [...ambiguous.values()].reduce((n, entry) => n + entry.surplus.length, 0);
  return surplusCount > 0 && surplusCount === count ? ambiguous : null;
}

// Re-observe only the ambiguous text in the original upload, with author
// scripts disabled and no network access. A hidden control must explain each
// surplus variant, and all visible occurrences must match the imported style.
async function observe(page, keys) {
  return page.evaluate(async (keys) => {
    if (!await Promise.race([document.fonts.ready.then(() => true), new Promise(resolve => setTimeout(resolve, 3000, false))])) return [];
    const wanted = new Set(keys), observations = [];
    const walker = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT);
    const range = document.createRange();
    while (walker.nextNode()) {
      const node = walker.currentNode;
      const key = node.data.trim().replace(/\s+/g, ' ');
      if (!wanted.has(key)) continue;
      const element = node.parentElement;
      const css = getComputedStyle(element);
      range.selectNode(node);
      const { width, height } = range.getBoundingClientRect();
      const visible = width > 0 && height > 0 && css.visibility === 'visible';
      const hiddenControl = !visible && !!element.closest('button, label, [role="button"]') && !!element.closest('[hidden]');
      observations.push({ key, visible, hiddenControl, fontFamily: css.fontFamily, fontWeight: css.fontWeight,
        fontSize: parseFloat(css.fontSize), lineHeight: parseFloat(css.lineHeight), letterSpacing: css.letterSpacing === 'normal' ? 0 : parseFloat(css.letterSpacing), advance: Math.round(width) });
    }
    return observations;
  }, keys);
}

function explainsMismatch(ambiguous, observations) {
  const byText = Map.groupBy(observations, run => run.key);
  for (const [key, { surplus, visible }] of ambiguous) {
    const runs = byText.get(key) || [];
    const drawn = runs.filter(run => run.visible);
    if (!drawn.length || !drawn.every(run => sameRun(run, visible))) return false;
    const controls = runs.filter(run => run.hiddenControl).map(style);
    for (const run of surplus) {
      const index = controls.indexOf(style(run));
      if (index === -1) return false;
      controls.splice(index, 1);
    }
  }
  return true;
}

// Keep every non-typography result from the original compare. This replay
// corrects only a disproven pairing, not differences in text or layout.
export async function remeasureInertTypography(cells, { capture, reference, scriptPolicy }) {
  if (scriptPolicy !== 'inert' || !fs.existsSync(path.join(capture, UPLOAD_MARKER))) return;
  const upload = path.resolve(capture, UPLOAD_FILES);
  let browser;
  try {
    for (const cell of cells) for (const [index, score] of cell.scores.entries()) {
      if (score.profile !== 'desktop' || score.state !== 'baseline') continue;
      const failures = score.failures?.filter(failure => typographyFailure.test(failure)) ?? [];
      if (failures.length !== 1) continue;
      const ambiguous = ambiguousRuns(score, Number(failures[0].match(typographyFailure)[1]));
      if (!ambiguous) continue;
      const entry = reference?.entries?.find(e => e.route === cell.route && e.viewport === cell.width && e.profile === score.profile && e.state === score.state);
      if (!entry || !Number.isInteger(entry.viewportHeight)) continue;
      const url = new URL(cell.route, CAPTURE_ORIGIN);
      if (url.origin !== CAPTURE_ORIGIN) continue;
      const file = path.join(upload, url.pathname.endsWith('/') ? `${url.pathname}index.html` : url.pathname);
      if (!file.startsWith(upload + path.sep) || !fs.statSync(file, { throwIfNoEntry: false })?.isFile()) continue;
      browser ??= await launchChromium();
      const context = await browser.newContext({ javaScriptEnabled: false, viewport: { width: cell.width, height: entry.viewportHeight }, serviceWorkers: 'block' });
      try {
        await serveCapture(context, upload, new Map([[url.pathname, fs.readFileSync(file, 'utf8')]]));
        const page = await context.newPage();
        const response = await page.goto(url.href, { waitUntil: 'load', timeout: 10_000 });
        if (!response?.ok() || !explainsMismatch(ambiguous, await observe(page, [...ambiguous.keys()]))) continue;
        const remaining = score.failures.filter(failure => failure !== failures[0]);
        cell.scores[index] = { ...score, pass: remaining.length === 0, failures: remaining };
      } catch {
        // A replay that cannot be observed is not evidence against the score.
      } finally { await context.close(); }
    }
  } catch {
    console.error('Could not remeasure inert typography; retaining uncorrected scores.');
  } finally { await browser?.close(); }
}
