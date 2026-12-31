// Content a builder or capture ships twice and hides by device or breakpoint.
// The saved post content says what was duplicated; each rendered device and
// width says which copy shows. Copies visible together (cards, testimonials)
// are repeated structure, not duplication.

import { devices } from 'playwright';
import { NAVIGATION_TIMEOUT_MS } from './navigation.mjs';

export const MIN_TEXT = 12;

const ENTITIES = { amp: '&', lt: '<', gt: '>', quot: '"', apos: "'", nbsp: ' ', '#39': "'" };
const decode = (s) => s.replace(/&(#x[0-9a-f]+|#\d+|[a-z]+\d*);/gi, (m, e) => {
  if (e[0] === '#') { const code = e[1] === 'x' || e[1] === 'X' ? parseInt(e.slice(2), 16) : Number(e.slice(1)); return Number.isFinite(code) ? String.fromCodePoint(code) : m; }
  return ENTITIES[e.toLowerCase()] ?? m;
});
export const normalizeText = (s) => decode(String(s || '')).replace(/\s+/g, ' ').trim().toLowerCase();
// Matching ignores whitespace: saved markup and rendered textContent space
// inline tags differently (`<strong>a</strong>b`).
const compact = (s) => s.replace(/\s+/g, '');

// An upload by its source: WordPress serves one upload as size variants
// (`-300x200`, `-scaled`) and may make the URL absolute or relative.
export const imageSource = (src) => {
  let pathname;
  try { pathname = new URL(decode(String(src || '')), 'http://x/').pathname; } catch { return null; }
  if (!pathname || pathname === '/') return null;
  return pathname.replace(/-(?:\d+x\d+|scaled)(\.[a-z0-9]+)$/i, '$1');
};

const BLOCK = /<!--\s+(\/)?wp:([a-z0-9_-]+(?:\/[a-z0-9_-]+)?)(?:\s+\{[^]*?\})?\s*(\/)?-->/g;
const SKIP = /<(script|style|noscript|template)\b[\s\S]*?<\/\1>/gi;

// Text runs and images in saved post content, in document order. A text run is
// the text a block holds itself (not its inner blocks'), one per block; an
// image is each <img> a block holds. Each records its block path.
export function contentOccurrences(markup) {
  const out = [];
  const stack = [];
  const own = (frame) => frame.html.join('');
  const close = (frame) => {
    const path = [...stack.map((f) => f.name), frame.name].join(' > ');
    const html = own(frame).replace(SKIP, ' ');
    const text = normalizeText(html.replace(/<[^>]+>/g, ' '));
    if (text.length >= MIN_TEXT) out.push({ kind: 'text', key: compact(text), text, block_path: path, order: frame.order });
    for (const [, src] of html.matchAll(/<img\b[^>]*?\ssrc\s*=\s*["']([^"']+)["']/gi)) {
      const key = imageSource(src);
      if (key) out.push({ kind: 'image', key, block_path: path, order: frame.order });
    }
  };
  let at = 0, order = 0;
  const text = String(markup || '');
  for (const m of text.matchAll(BLOCK)) {
    if (stack.length) stack[stack.length - 1].html.push(text.slice(at, m.index));
    at = m.index + m[0].length;
    const [, closing, rawName, selfClosing] = m;
    const name = rawName.includes('/') ? rawName : `core/${rawName}`;
    if (closing) {
      // Unbalanced markup: close back to the matching opener.
      const index = stack.map((f) => f.name).lastIndexOf(name);
      if (index < 0) continue;
      while (stack.length > index) close(stack.pop());
    } else if (selfClosing) close({ name, html: [], order: order++ });
    else stack.push({ name, html: [], order: order++ });
  }
  while (stack.length) close(stack.pop());
  // Document order is the order blocks opened.
  return out.sort((a, b) => a.order - b.order).map(({ order: _, ...o }) => o);
}

// The keys saved more than once: only these need rendering.
export function repeatedKeys(occurrences) {
  const count = new Map();
  for (const o of occurrences) count.set(`${o.kind}\n${o.key}`, (count.get(`${o.kind}\n${o.key}`) || 0) + 1);
  return [...count].filter(([, n]) => n > 1).map(([k]) => { const [kind, key] = k.split('\n'); return { kind, key }; });
}

// Runs in the frontend page: for each key, whether each rendered copy inside
// the post content shows, in document order. Text matches the deepest element
// whose normalized text is the key; an image matches by upload source.
// `wholePage` reads the template around the post content too, and counts a copy
// a scroll animation has yet to fade in as shown.
export function sampleVisibility({ keys, wholePage = false }) {
  const root = wholePage ? document.body : document.querySelector('.wp-block-post-content, .entry-content') || document.querySelector('main') || document.body;
  const norm = (s) => String(s || '').replace(/\s+/g, '').toLowerCase();
  const source = (src) => { try { return new URL(src, location.href).pathname.replace(/-(?:\d+x\d+|scaled)(\.[a-z0-9]+)$/i, '$1'); } catch { return null; } };
  const shows = (el) => {
    if (typeof el.checkVisibility === 'function' && !el.checkVisibility({ checkOpacity: !wholePage, checkVisibilityCSS: true })) return false;
    const rect = el.getBoundingClientRect();
    return rect.width > 0 && rect.height > 0;
  };
  const wanted = new Set(keys.filter((k) => k.kind === 'text').map((k) => k.key));
  const elements = [...root.querySelectorAll('*')];
  const texts = new Map();
  for (const el of elements) {
    if (/^(SCRIPT|STYLE|NOSCRIPT|TEMPLATE)$/.test(el.tagName)) continue;
    const t = norm(el.textContent);
    if (!wanted.has(t)) continue;
    // Deepest: no child element carries the same text.
    if ([...el.children].some((c) => norm(c.textContent) === t)) continue;
    if (!texts.has(t)) texts.set(t, []);
    texts.get(t).push(el);
  }
  const images = new Map();
  for (const img of root.querySelectorAll('img')) {
    const key = source(img.getAttribute('src'));
    if (!key) continue;
    if (!images.has(key)) images.set(key, []);
    images.get(key).push(img);
  }
  const marker = 'data-blocks-engine-capture-device-only';
  return keys.map(({ kind, key }) => {
    const matches = (kind === 'text' ? texts : images).get(key) || [];
    const deviceOnly = matches.map((el) => {
      const marked = el.closest(`[${marker}]`);
      return marked && marked !== root && root.contains(marked) ? marked.getAttribute(marker) : null;
    });
    return { kind, key, visible: matches.map(shows), deviceOnly };
  });
}

// Compare device × width samples, not just widths: profiles can share a
// width. Only match copies by document order when every count agrees.
export function duplicatedContent(occurrences, samples) {
  const duplicates = [], unmeasured = [];
  const ordered = [...samples].sort((a, b) => a.width - b.width);
  for (const { kind, key } of repeatedKeys(occurrences)) {
    const saved = occurrences.filter((o) => o.kind === kind && o.key === key);
    const per = ordered.map(({ matches }) => matches.find((s) => s.kind === kind && s.key === key));
    const mismatches = ordered.flatMap(({ width, device }, i) => {
      const rendered_count = per[i]?.visible.length ?? 0;
      return rendered_count === saved.length ? [] : [{ width, device, rendered_count }];
    });
    if (!ordered.length || mismatches.length) {
      unmeasured.push({ kind, key, saved_count: saved.length, mismatches });
      continue;
    }
    const visible = saved.map((_, i) => ordered.filter((_, j) => per[j].visible[i]));
    const paired = visible.map((a, i) => a.length > 0 && visible.some((b, j) => i !== j && b.length > 0 && !a.some((view) => b.includes(view))));
    if (!paired.some(Boolean)) continue;
    const copies = saved.map((o, i) => {
      const marker = paired[i] && per.find((sample) => sample.deviceOnly?.[i])?.deviceOnly[i];
      return {
        block_path: o.block_path,
        visible_widths: [...new Set(visible[i].map(({ width }) => width))],
        visible_devices: [...new Set(visible[i].map(({ device }) => device))],
        ...(marker ? { capture_device_only: marker } : {}),
      };
    });
    duplicates.push({ [kind === 'text' ? 'text' : 'src']: kind === 'text' ? saved[0].text : key, occurrences: saved.length, copies });
  }
  return { duplicates, unmeasured };
}

// Match compare's frozen browser identity when available. Unscoped widths
// and pages without a frozen reference still get a device-appropriate probe.
function deviceViews(width, entries) {
  const frozen = entries.filter((entry) => entry.viewport === width && typeof entry.browserProfile?.isMobile === 'boolean' && typeof entry.browserProfile?.hasTouch === 'boolean');
  if (frozen.length) return frozen.map((entry) => ({
    device: entry.profile ?? entry.device ?? (entry.browserProfile.isMobile ? 'mobile' : 'desktop'),
    context: {
      ...Object.fromEntries(['userAgent', 'isMobile', 'hasTouch', 'deviceScaleFactor', 'locale', 'timezoneId', 'colorScheme', 'reducedMotion', 'screen']
        .filter((key) => entry.context?.[key] !== undefined).map((key) => [key, entry.context[key]])),
      viewport: { width, height: entry.viewportHeight ?? 900 },
      deviceScaleFactor: entry.deviceScaleFactor ?? 1,
      ...(entry.userAgent ? { userAgent: entry.userAgent } : {}),
      isMobile: entry.browserProfile.isMobile,
      hasTouch: entry.browserProfile.hasTouch,
    },
  }));
  const device = width < 768 ? 'mobile' : width < 1024 ? 'tablet' : 'desktop';
  const { defaultBrowserType: _browser, ...context } = (device === 'mobile' ? devices['iPhone 17'] : device === 'tablet' ? devices['iPad Mini'] : null) ?? {};
  return [{ device, context: { ...context, viewport: { width, height: context.viewport?.height ?? 900 } } }];
}

export async function duplicatedContentOnPage(browser, url, postContent, widths, referenceEntries = []) {
  const occurrences = contentOccurrences(postContent);
  const keys = repeatedKeys(occurrences);
  if (!keys.length) return { duplicates: [], unmeasured: [] };
  const samples = [];
  for (const width of widths) for (const { device, context } of deviceViews(width, referenceEntries)) {
    const page = await browser.newPage({ ...context, serviceWorkers: 'block' });
    try {
      await page.goto(url, { waitUntil: 'load', timeout: NAVIGATION_TIMEOUT_MS });
      samples.push({ width, device, matches: await page.evaluate(sampleVisibility, { keys }) });
    } finally { await page.close(); }
  }
  return duplicatedContent(occurrences, samples);
}
