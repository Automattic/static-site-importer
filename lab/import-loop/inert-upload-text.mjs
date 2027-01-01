import fs from 'node:fs';
import path from 'node:path';
import { CAPTURE_ORIGIN, serveCapture } from './capture-pages.mjs';
import { launchChromium } from './playwright.mjs';
import { uploadId } from './public-text.mjs';
import { UPLOAD_FILES, UPLOAD_MARKER } from './upload.mjs';

const TEXT_COUNT = /^text (\d+) chars !== source (\d+)$/;

function visibleTextChars() {
  const walker = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT);
  const range = document.createRange();
  let count = 0;
  for (let text = walker.nextNode(); text; text = walker.nextNode()) {
    const length = text.data.replace(/\s+/g, '').length;
    if (!length || getComputedStyle(text.parentElement).visibility !== 'visible') continue;
    range.selectNodeContents(text);
    // Count the whole page, but not text parked outside the page (e.g. a
    // skip link before it is focused) or text with no laid-out glyphs.
    if ([...range.getClientRects()].some(r => r.width > 0 && r.height > 0 && r.right > 0 && r.left < document.documentElement.clientWidth && r.bottom > 0)) count += length;
  }
  return count;
}

// The loop imports the original upload files with an inert script policy.
// Compare's source is the scripted export, which can include script-built
// copy. Confirm an exact count match against the actual input before clearing
// a mismatch. Keep the original score if this extra observation is unavailable
// or does not prove parity; do not change capture attribution or layout scores.
export async function checkInertUploadText(cells, { capture, url, reference }) {
  if (!uploadId(url) || !fs.existsSync(path.join(capture, UPLOAD_MARKER))) return;
  const root = path.resolve(capture, UPLOAD_FILES);
  let browser;
  try {
    for (const cell of cells) {
      for (const [index, score] of cell.scores.entries()) {
        if (score.state !== 'baseline' || score.liberated?.drawnTextChars > 0 || score.source?.drawnTextChars > 0) continue;
        const failures = (score.failures ?? []).filter(failure => TEXT_COUNT.test(failure));
        if (failures.length !== 1) continue;
        const [, copy, source] = failures[0].match(TEXT_COUNT);
        if (+copy !== score.liberated?.textChars || +source !== score.source?.textChars || +copy === 0) continue;
        const entries = (reference?.entries || []).filter(e => e.route === cell.route && e.viewport === cell.width && e.profile === score.profile && e.state === score.state);
        if (entries.length !== 1) continue;
        const entry = entries[0];
        const pageUrl = new URL(cell.route, CAPTURE_ORIGIN);
        if (pageUrl.origin !== CAPTURE_ORIGIN) continue;
        const file = path.resolve(root, `.${decodeURIComponent(pageUrl.pathname)}`,
          ...(pageUrl.pathname.endsWith('/') ? ['index.html'] : []));
        if (!file.startsWith(root + path.sep) || !fs.statSync(file, { throwIfNoEntry: false })?.isFile()) continue;
        browser ??= await launchChromium();
        const context = await browser.newContext({ javaScriptEnabled: false, serviceWorkers: 'block',
          viewport: { width: cell.width, height: entry.viewportHeight ?? 900 },
          isMobile: entry.browserProfile?.isMobile, hasTouch: entry.browserProfile?.hasTouch,
          userAgent: entry.context?.userAgent, deviceScaleFactor: entry.context?.deviceScaleFactor,
        });
        try {
          await serveCapture(context, root, new Map([[pageUrl.pathname, fs.readFileSync(file, 'utf8')]]));
          const page = await context.newPage();
          let missingStyle = false;
          page.on('requestfailed', r => { if (r.resourceType() === 'stylesheet') missingStyle = true; });
          page.on('response', r => { if (r.request().resourceType() === 'stylesheet' && !r.ok()) missingStyle = true; });
          const response = await page.goto(pageUrl.href, { timeout: 10_000 });
          if (!response?.ok() || page.url() !== pageUrl.href || missingStyle) continue;
          const inertTextChars = await page.evaluate(visibleTextChars);
          if (inertTextChars !== +copy) continue;
          const remaining = score.failures.filter(failure => failure !== failures[0]);
          cell.scores[index] = { ...score, failures: remaining, pass: remaining.length === 0, inert_upload_text_chars: inertTextChars };
        } catch { /* Keep the compare result for an unreadable view. */ }
        finally { await context.close(); }
      }
    }
  } catch { /* An unavailable browser or upload is not proof of parity. */ }
  finally { await browser?.close(); }
}
