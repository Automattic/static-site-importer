import { createHash } from 'node:crypto';
import { launchChromium } from './playwright.mjs';
import { normalizeServed } from './changed-routes.mjs';

async function settledSnapshot() {
  await document.fonts.ready;
  const properties = Array.from(getComputedStyle(document.body)).filter((name) => !name.startsWith('--'));
  const values = (style) => properties.map((name) => style.getPropertyValue(name));
  const snapshot = () => JSON.stringify(Array.from(document.querySelectorAll('*'), (element) => {
    if (element.matches('head, head *, script, style, link, template')) return null;
    const { x, y, width, height } = element.getBoundingClientRect();
    const text = Array.from(element.childNodes).filter((node) => node.nodeType === Node.TEXT_NODE).map((node) => node.nodeValue).join('');
    const pseudos = ['::before', '::after'].map((pseudo) => {
      const style = getComputedStyle(element, pseudo);
      return style.content === 'none' ? null : values(style);
    });
    // Use authored src, not currentSrc: the browser can pick a different srcset candidate.
    const src = element.getAttribute('src');
    const target = (attr) => {
      if (attr == null) return null;
      try { return new URL(attr, document.baseURI).href; } catch { return attr; }
    };
    return [element.localName, x, y, width, height, text, target(element.getAttribute('href')), target(src), element.getAttribute('srcset'),
      element.matches('input:not([type=hidden]), textarea, select') ? [element.value, element.checked] : null,
      values(getComputedStyle(element)), pseudos];
  }).filter(Boolean));
  let previous;
  for (;;) {
    await Promise.all(document.getAnimations()
      .filter((animation) => Number.isFinite(animation.effect?.getComputedTiming().endTime))
      .map((animation) => animation.finished.catch(() => {})));
    const current = snapshot();
    if (current === previous) return current;
    previous = current;
    await new Promise((resolve) => setTimeout(resolve, 250));
  }
}

export async function renderedDigests(wpUrl, routes, widths, importedRoutes = new Map()) {
  const result = Object.fromEntries(routes.map((route) => [route, Object.fromEntries(widths.map((width) => [width, null]))]));
  const queue = routes.flatMap((route) => widths.map((width) => ({ route, width })));
  if (!queue.length) return result;
  const browser = await launchChromium().catch(() => null);
  if (!browser) return result;
  try {
    await Promise.all(Array.from({ length: Math.min(queue.length, 6) }, async () => {
      for (let cell; (cell = queue.shift());) {
        const { route, width } = cell;
        let context, timer;
        try {
          context = await browser.newContext({ viewport: { width, height: 900 }, reducedMotion: 'reduce' });
          const page = await context.newPage();
          const response = await page.goto(new URL(importedRoutes.get(route) ?? route, wpUrl).href, { timeout: 30_000 });
          if (!response?.ok()) continue;
          const rendered = await Promise.race([
            page.evaluate(settledSnapshot),
            new Promise((_, reject) => { timer = setTimeout(() => reject(new Error('render_timeout')), 30_000); }),
          ]);
          result[route][width] = createHash('sha256').update(normalizeServed(rendered, wpUrl, false)).digest('hex');
        } catch { /* A missing digest cannot rule out a change. */ }
        finally { clearTimeout(timer); await context?.close().catch(() => {}); }
      }
    }));
  } finally { await browser.close().catch(() => {}); }
  return result;
}
