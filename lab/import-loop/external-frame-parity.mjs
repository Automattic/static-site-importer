import { createHash } from 'node:crypto';
import fs from 'node:fs';
import path from 'node:path';
import { createRequire } from 'node:module';
import { pathToFileURL } from 'node:url';
import { parse } from 'parse5';

const FRAME_PIXELS = /^pixel region (\d+),(\d+) (\d+)x(\d+) \(\d+ tiles?\) in iframe$/;

function frozenFrameUrls(capture, entry, sourceOrigin) {
  const root = fs.realpathSync(capture);
  const file = fs.realpathSync(path.resolve(root, entry.document.path));
  if (!file.startsWith(root + path.sep) || !fs.statSync(file).isFile()) return [];
  const bytes = fs.readFileSync(file);
  if (createHash('sha256').update(bytes).digest('hex') !== entry.document.sha256) return [];
  const srcs = [];
  // Use explicit external URLs only; no base, srcdoc, or script-derived URL
  // is needed to interpret the frozen document's evidence.
  const visit = node => {
    if (node.tagName === 'iframe') {
      const attrs = new Map(node.attrs.map(({ name, value }) => [name, value]));
      const src = URL.parse(attrs.get('src') ?? '');
      if (src && !attrs.has('srcdoc') && src.origin !== sourceOrigin) srcs.push(src.href);
    }
    for (const child of node.childNodes || []) visit(child);
  };
  visit(parse(bytes.toString('utf8')));
  return srcs;
}

// Compare's iframe label describes where pixels changed, not who owns them.
// A frozen screenshot can catch a foreign application mid-startup. Score the
// embedding page, not that application's paint, but only after proving the
// same external URL, frame policy and geometry on both replayed pages.
async function frames(browser, target, entry, sourceOrigin) {
  const origin = new URL(target).origin;
  const page = await browser.newPage({
    viewport: { width: entry.viewport, height: entry.viewportHeight },
    deviceScaleFactor: entry.deviceScaleFactor ?? 1, userAgent: entry.userAgent ?? entry.context?.userAgent,
    locale: entry.context?.locale, colorScheme: entry.context?.colorScheme,
    isMobile: false, hasTouch: entry.browserProfile.hasTouch, serviceWorkers: 'block',
  });
  try {
    // Geometry and the authored URL are sufficient. Never visit the original
    // site or contact the frame host for this check.
    await page.routeWebSocket('**/*', socket => socket.close());
    let redirect;
    await page.route('**/*', async route => {
      const request = route.request();
      const to = new URL(request.url());
      if (to.origin !== origin || to.origin === sourceOrigin || request.method() !== 'GET') return route.abort();
      // Don't let Playwright automatically follow a redirect outside the replay.
      try {
        const response = await route.fetch({ maxRedirects: 0, timeout: 10_000 });
        try {
          if (response.status() >= 300 && response.status() < 400) {
            const location = response.headers().location;
            const next = location && URL.parse(location, to);
            if (next?.origin === origin && request.isNavigationRequest() && request.frame() === page.mainFrame()) redirect = next.href;
            return await route.abort();
          }
          return await route.fulfill({ response });
        } finally { await response.dispose(); }
      } catch { await route.abort(); }
    });
    let response;
    for (let hops = 0; hops < 5 && target; hops++) {
      redirect = null;
      response = await page.goto(target, { waitUntil: 'load', timeout: 15_000 }).catch(() => null);
      if (response?.ok()) break;
      target = redirect;
    }
    if (!response?.ok()) return [];
    return await page.locator('iframe[src]:not([srcdoc])').evaluateAll((elements, viewport) => elements.flatMap(frame => {
      const url = URL.parse(frame.src);
      if (!url || !['http:', 'https:'].includes(url.protocol) || url.origin === location.origin || url.username || url.password) return [];
      const rect = frame.getBoundingClientRect(), style = getComputedStyle(frame);
      if (!rect.width || !rect.height || style.visibility !== 'visible' || !frame.checkVisibility({ opacityProperty: true })
        || style.transform !== 'none' || style.clipPath !== 'none' || style.borderRadius !== '0px') return [];
      const scale = viewport / (visualViewport?.width ?? innerWidth);
      const policy = ['sandbox', 'allow', 'allowfullscreen', 'referrerpolicy', 'credentialless'].map(name => frame.getAttribute(name));
      const edges = [style.borderLeftWidth, style.borderTopWidth, style.borderRightWidth, style.borderBottomWidth,
        style.paddingLeft, style.paddingTop, style.paddingRight, style.paddingBottom].map(parseFloat);
      const box = [(rect.left + scrollX) * scale, (rect.top + scrollY) * scale, rect.width * scale, rect.height * scale];
      const interior = [(edges[0] + edges[4]) * scale, (edges[1] + edges[5]) * scale, (edges[2] + edges[6]) * scale, (edges[3] + edges[7]) * scale];
      const paint = [style.opacity, style.filter];
      return [{ url: url.href, origin: url.origin, host: url.host, box, interior, policy, paint }];
    }), entry.viewport);
  } finally {
    await page.context().close();
  }
}

function inside(failure, { box: [left, top, width, height], interior: [l, t, r, b] }) {
  const [, x, y, w, h] = failure.match(FRAME_PIXELS).map(Number);
  return x >= left + l && y >= top + t && x + w <= left + width - r && y + h <= top + height - b;
}

export async function measureExternalFrameParity(parity, { capture, candidate, source, clientEntry, compareRoutes }) {
  const scores = (parity?.scores || []).filter(score => score.state === 'baseline' && score.failures?.some(f => FRAME_PIXELS.test(f))
    && Array.isArray(score.source?.embeddedFrames) && score.source.embeddedFrames.length
    && Array.isArray(score.liberated?.embeddedFrames) && score.liberated.embeddedFrames.length);
  if (!scores.length) return parity;
  let replay, browser;
  try {
    const reference = JSON.parse(fs.readFileSync(path.join(capture, 'fidelity-reference.json'), 'utf8'));
    const entryPath = fs.realpathSync(clientEntry);
    const { serveCapture } = await import(pathToFileURL(path.join(path.dirname(entryPath), 'capture-engine.bundle.mjs')));
    if (typeof serveCapture !== 'function') return parity;
    const { chromium } = createRequire(entryPath)('playwright');
    const sourceOrigin = new URL(source).origin;
    replay = await serveCapture(capture);
    browser = await chromium.launch();
    const corrections = new Map();
    for (const score of scores) {
      const entries = reference.entries.filter(e => e.route === score.route && e.viewport === score.viewport
        && (e.profile ?? e.device) === score.profile && e.state === score.state);
      const [entry] = entries;
      // Only compare coordinates at a known, unreduced desktop raster scale.
      if (entries.length !== 1 || entry.fullPageReduction !== 1 || entry.browserProfile?.isMobile !== false) continue;
      const from = new URL(score.route, replay.url), asked = new URL(score.route, candidate);
      const to = new URL(compareRoutes[asked.href] ?? asked);
      if (from.origin !== new URL(replay.url).origin || to.origin !== new URL(candidate).origin) continue;
      try {
        const frozen = frozenFrameUrls(capture, entry, sourceOrigin);
        if (!frozen.length) continue;
        const before = await frames(browser, from.href, entry, sourceOrigin);
        const after = await frames(browser, to.href, entry, sourceOrigin);
        const matched = before.filter(frame => frame.origin !== to.origin && frozen.filter(url => url === frame.url).length === 1
          && score.source.embeddedFrames.includes(frame.host) && score.liberated.embeddedFrames.includes(frame.host)
          && before.filter(other => other.url === frame.url).length === 1
          && after.filter(other => other.url === frame.url).length === 1
          && after.some(other => JSON.stringify(other) === JSON.stringify(frame)));
        const excluded = score.failures.filter(f => FRAME_PIXELS.test(f) && matched.some(frame => inside(f, frame)));
        if (!excluded.length) continue;
        const failures = score.failures.filter(f => !excluded.includes(f));
        corrections.set(score, { ...score, failures, pass: failures.length === 0,
          notes: [...(score.notes || []), `Excluded ${excluded.length} pixel region(s) inside a matching external iframe`] });
      } catch { /* Without a paired observation, retain the original score. */ }
    }
    return { ...parity, scores: parity.scores.map(score => corrections.get(score) ?? score) };
  } catch { return parity; }
  finally {
    await Promise.allSettled([browser?.close(), replay?.close()]);
  }
}
