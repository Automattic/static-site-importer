import fs from 'node:fs';
import path from 'node:path';
import { launchChromium } from './playwright.mjs';
import { UPLOAD_FILES, UPLOAD_MARKER, withStaticServer } from './upload.mjs';

const geometry = /^(?:page height \d+px !== source \d+px|text position differs for )/;

// The scorer records rounded text coordinates. Range bounds can differ by
// a few pixels after compilation (e.g. when whitespace moves to a wrapper).
// Match a distinct fallback occurrence for every scored copy run.
function matchesFallback(runs, copy) {
  const byText = new Map();
  for (const run of runs) {
    if (!byText.has(run.key)) byText.set(run.key, []);
    byText.get(run.key).push(run);
  }
  return copy.every(({ key, left, top }) => {
    const candidates = byText.get(key);
    const index = candidates?.findIndex((run) => Math.abs(run.left - left) <= 4 && Math.abs(run.top - top) <= 4);
    if (!(index >= 0)) return false;
    candidates.splice(index, 1);
    return true;
  });
}

async function observeFallback() {
  const controls = '[hidden] :is(button, select, input:not([type="hidden"]), [role="button"])';
  const hasScript = [...document.scripts].some(({ type }) => !type || /^(?:module|(?:text|application)\/(?:java|ecma)script)$/i.test(type.trim()));
  if (!hasScript || !document.querySelector(controls)) return null;
  // Force layout before waiting so fonts used by the visible fallback are requested.
  document.body.getBoundingClientRect();
  const fontsReady = await Promise.race([document.fonts.ready.then(() => true), new Promise((resolve) => setTimeout(() => resolve(false), 3000))]);
  if (!fontsReady) return null;
  const walker = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT);
  const range = document.createRange();
  const runs = [], hiddenLabels = new Set();
  for (let node = walker.nextNode(); node; node = walker.nextNode()) {
    const key = node.data.replace(/\s+/g, ' ').trim();
    if (!key) continue;
    range.selectNodeContents(node);
    const { width, height, left, top } = range.getBoundingClientRect();
    if (width && height && getComputedStyle(node.parentElement).visibility === 'visible') {
      runs.push({ key, left: Math.round(left), top: Math.round(top) });
    } else if (node.parentElement.closest(controls)) hiddenLabels.add(key);
  }
  return { height: document.documentElement.scrollHeight, width: document.documentElement.scrollWidth, runs, hiddenLabels: [...hiddenLabels] };
}

// A frozen startup view can show controls that the inert import was never
// meant to run. For a retained folder upload, verify its original script-off
// geometry rather than treating a script tag or a failure string as proof.
// Keep the other measurements (including pixels and behavior evidence) intact.
export async function measureInertUploadGeometry(capture, cells, reference) {
  if (!reference?.entries?.length || !fs.existsSync(path.join(capture, UPLOAD_MARKER))) return;
  const views = cells.flatMap((cell) => cell.scores.flatMap((score, index) => {
    if (score.state !== 'baseline' || !score.failures?.some((f) => geometry.test(f))
      || !score.source?.typography?.length || !score.liberated?.typography?.length) return [];
    const entries = reference.entries.filter((e) => e.route === cell.route && e.viewport === cell.width
      && e.state === score.state && e.profile === score.profile);
    return entries.length === 1 && entries[0].viewportHeight > 0 ? [{ cell, index, score, entry: entries[0] }] : [];
  }));
  if (!views.length) return;
  try {
    await withStaticServer(path.join(capture, UPLOAD_FILES), async (origin) => {
      const browser = await launchChromium();
      try {
        for (const { cell, index, score, entry } of views) {
          const url = new URL(cell.route, origin);
          if (url.origin !== origin) continue;
          const page = await browser.newPage({ javaScriptEnabled: false, serviceWorkers: 'block',
            viewport: { width: cell.width, height: entry.viewportHeight },
            isMobile: entry.browserProfile?.isMobile === true, hasTouch: entry.browserProfile?.hasTouch === true,
            deviceScaleFactor: entry.deviceScaleFactor ?? 1, userAgent: entry.context?.userAgent, locale: entry.context?.locale,
          });
          try {
            await page.route('**/*', (route) => new URL(route.request().url()).origin === origin ? route.continue() : route.abort());
            const response = await page.goto(url.href, { timeout: 10_000 });
            if (!response?.ok()) continue;
            const fallback = await page.evaluate(observeFallback);
            const { source, liberated } = score;
            if (!fallback || fallback.height !== liberated.docHeight || fallback.width !== liberated.docWidth
              || !matchesFallback(fallback.runs, liberated.typography)) continue;
            // Require positive evidence that the scripted view has a control
            // label invisible in the authored fallback and absent in the copy.
            const visible = new Set([...fallback.runs, ...liberated.typography].map(({ key }) => key));
            if (!source.typography.some(({ key }) => fallback.hiddenLabels.includes(key) && !visible.has(key))) continue;
            const failures = score.failures.filter((f) => !geometry.test(f));
            cell.scores[index] = { ...score, failures, pass: failures.length === 0,
              inert_upload_geometry: { height: fallback.height, scripted_height: source.docHeight, matched_text_runs: liberated.typography.length, scripted_controls: 'unavailable' },
            };
          } catch {
            // No proof of equivalent geometry: keep the client's score.
          } finally { await page.close(); }
        }
      } finally { await browser.close(); }
    });
  } catch {
    // Missing upload or browser: keep the frozen comparison.
  }
}
