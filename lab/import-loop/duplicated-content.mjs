// Content a builder or capture ships twice and hides by device or breakpoint.
// The saved post content says what was duplicated; each rendered device and
// width says which copy shows. Copies visible together (cards, testimonials)
// are repeated structure, not duplication.

import { devices } from 'playwright';
import { parse } from 'parse5';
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

const BLOCK = /<!--\s+(\/)?wp:([a-z0-9_-]+(?:\/[a-z0-9_-]+)?)(?:\s+(\{[^]*?\}))?\s*(\/)?-->/g;
const SKIP = /<(script|style|noscript|template)\b[\s\S]*?<\/\1>/gi;

// Blocks that print what they hold once per post or product.
export const LOOPS = new Set(['core/post-template', 'woocommerce/product-template']);

// The inline SVG a block prints in place of its <img>, by the image's key.
export function drawingOf(json, key) {
  if (!json?.includes('"blocksEngineInlineSvg"')) return null;
  try {
    const { svg, src } = JSON.parse(json).metadata.blocksEngineInlineSvg;
    return imageSource(src) === key ? svg : null;
  } catch { return null; }
}

// `places` are the blocks whose whole text, inner blocks included, is stored:
// `{ key, own, inner, ...occurrence }`, with the text the block holds itself
// and those of the blocks right inside it. A page shows the words of a repeated
// text run also where several blocks hold a part of them each, such as the
// entries of a list beside a select of the same choices. Those are listed as
// `spread` copies, so that every rendered copy has its stored one.
export function spreadCopies(occurrences, places) {
  const repeated = new Set(repeatedKeys(occurrences.filter(({ kind }) => kind === 'text')).map(({ key }) => key));
  return places.filter(({ key, own, inner }) => repeated.has(key) && own !== key && !inner.includes(key)).map(({ own: _own, inner: _inner, ...place }) => ({ ...place, spread: true }));
}

// Text runs and images in saved post content, in document order. A text run is
// the text a block holds itself (not its inner blocks'), one per block; an
// image is each <img> a block holds. Each records its block path, and the loop
// that repeats it.
export function contentOccurrences(markup) {
  const out = [];
  const stack = [];
  const places = [];
  const plain = (html) => normalizeText(html.replace(SKIP, ' ').replace(/<[^>]+>/g, ' '));
  const close = (frame) => {
    const path = [...stack.map((f) => f.name), frame.name].join(' > ');
    const loop = stack.findLast((f) => LOOPS.has(f.name));
    const at = { block_path: path, order: frame.order, ...(loop ? { loop: loop.order } : {}) };
    const html = frame.html.join('').replace(SKIP, ' ');
    const text = plain(html), whole = plain(frame.whole.join(''));
    if (text.length >= MIN_TEXT) out.push({ kind: 'text', key: compact(text), text, ...at });
    if (whole.length >= MIN_TEXT) places.push({ kind: 'text', key: compact(whole), text: whole, ...at, own: compact(text), inner: frame.inner });
    stack.at(-1)?.whole.push(frame.whole.join(''));
    stack.at(-1)?.inner.push(compact(whole));
    for (const [, src] of html.matchAll(/<img\b[^>]*?\ssrc\s*=\s*["']([^"']+)["']/gi)) {
      const key = imageSource(src);
      const drawing = drawingOf(frame.json, key);
      if (key) out.push({ kind: 'image', key, ...at, ...(drawing ? { drawing } : {}) });
    }
  };
  let at = 0, order = 0;
  const text = String(markup || '');
  const frame = (name, json) => ({ name, json, html: [], whole: [], inner: [], order: order++ });
  for (const m of text.matchAll(BLOCK)) {
    if (stack.length) for (const list of [stack.at(-1).html, stack.at(-1).whole]) list.push(text.slice(at, m.index));
    at = m.index + m[0].length;
    const [, closing, rawName, json, selfClosing] = m;
    const name = rawName.includes('/') ? rawName : `core/${rawName}`;
    if (closing) {
      // Unbalanced markup: close back to the matching opener.
      const index = stack.map((f) => f.name).lastIndexOf(name);
      if (index < 0) continue;
      while (stack.length > index) close(stack.pop());
    } else if (selfClosing) close(frame(name, json));
    else stack.push(frame(name, json));
  }
  while (stack.length) close(stack.pop());
  // Document order is the order blocks opened.
  return [...out, ...spreadCopies(out, places)].sort((a, b) => a.order - b.order).map(({ order: _, ...o }) => o);
}

// The keys saved more than once: only these need rendering.
export function repeatedKeys(occurrences) {
  const count = new Map();
  for (const o of occurrences) count.set(`${o.kind}\n${o.key}`, (count.get(`${o.kind}\n${o.key}`) || 0) + 1);
  return [...count].filter(([, n]) => n > 1).map(([k]) => { const [kind, key] = k.split('\n'); return { kind, key }; });
}

// Runs in the frontend page: for each key, whether each rendered copy inside
// the post content shows, in document order. Text matches the deepest element
// whose normalized text is the key; an image matches by upload source, or by
// the drawing the page prints in its place: `drawings` are the stored ones,
// `{ key, drawing }` in document order. What a closed <details> holds shows
// where its title does: a press opens it. `loops` tells which printed post or
// product each copy sits in, and `unclear` that the copies cannot be told from
// another image's. `wholePage` reads the template around the post content too,
// and counts a copy a scroll animation has yet to fade in as shown.
export function sampleVisibility({ keys, wholePage = false, drawings = [] }) {
  const root = wholePage ? document.body : document.querySelector('.wp-block-post-content, .entry-content') || document.querySelector('main') || document.body;
  const norm = (s) => String(s || '').replace(/\s+/g, '').toLowerCase();
  const source = (src) => { try { return new URL(src, location.href).pathname.replace(/-(?:\d+x\d+|scaled)(\.[a-z0-9]+)$/i, '$1'); } catch { return null; } };
  const drawn = (el) => {
    if (typeof el.checkVisibility === 'function' && !el.checkVisibility({ checkOpacity: !wholePage, checkVisibilityCSS: true })) return false;
    const rect = el.getBoundingClientRect();
    return rect.width > 0 && rect.height > 0;
  };
  const shows = (el) => {
    const closed = [];
    for (let at = el; at && at !== root; at = at.parentElement) if (at.matches('details:not([open])') && !at.querySelector(':scope > summary')?.contains(el)) closed.push([at, at.getAttribute('name')]);
    // Opening one of a named set would close another.
    for (const [details] of closed) { details.removeAttribute('name'); details.open = true; }
    const shown = drawn(el);
    for (const [details, name] of closed) { details.open = false; if (name !== null) details.setAttribute('name', name); }
    return shown;
  };
  const wanted = new Set(keys.filter((k) => k.kind === 'text').map((k) => k.key));
  const elements = [...root.querySelectorAll('*')];
  const texts = new Map(), images = new Map(), unclear = new Set();
  const add = (map, key, el) => { if (!map.has(key)) map.set(key, []); map.get(key).push(el); };
  for (const el of elements) {
    if (/^(SCRIPT|STYLE|NOSCRIPT|TEMPLATE)$/.test(el.tagName)) continue;
    const t = norm(el.textContent);
    if (!wanted.has(t)) continue;
    // Deepest: no child element carries the same text.
    if ([...el.children].some((c) => norm(c.textContent) === t)) continue;
    add(texts, t, el);
  }
  const shapeOf = (svg) => [svg.getAttribute('viewBox'), ...[...svg.querySelectorAll('*')].map((el) => [el.localName, ...['d', 'points', 'x', 'y', 'x1', 'y1', 'x2', 'y2', 'cx', 'cy', 'r', 'rx', 'ry', 'width', 'height', 'transform'].map((name) => el.getAttribute(name) ?? '')].join())].join(';');
  const stored = new Map(), printed = new Map();
  for (const { key, drawing } of drawings) {
    const svg = new DOMParser().parseFromString(drawing, 'text/html').querySelector('svg');
    if (svg) add(stored, shapeOf(svg), key);
  }
  for (const svg of stored.size ? root.querySelectorAll('svg') : []) add(printed, shapeOf(svg), svg);
  for (const [shape, holders] of stored) {
    const found = printed.get(shape) || [], one = holders.every((key) => key === holders[0]);
    // Images of one shape, such as an icon in two colors, are told apart by their order.
    if (one || found.length === holders.length) found.forEach((svg, i) => add(images, one ? holders[0] : holders[i], svg));
    else holders.forEach((key) => unclear.add(key));
  }
  for (const img of root.querySelectorAll('img')) {
    // What the saved markup names, unless the page shows another file of it.
    const named = source(img.src), key = keys.some((k) => k.kind === 'image' && k.key === named) ? named : source(img.currentSrc || img.src);
    if (key) add(images, key, img);
  }
  for (const list of images.values()) list.sort((a, b) => (a.compareDocumentPosition(b) & Node.DOCUMENT_POSITION_FOLLOWING ? -1 : 1));
  const marker = 'data-blocks-engine-capture-device-only', printedItems = [...root.querySelectorAll('.wp-block-post, .wc-block-product')];
  return keys.map(({ kind, key }) => {
    const matches = (kind === 'text' ? texts : images).get(key) || [];
    const deviceOnly = matches.map((el) => {
      const marked = el.closest(`[${marker}]`);
      return marked && marked !== root && root.contains(marked) ? marked.getAttribute(marker) : null;
    });
    const loops = matches.map((el) => printedItems.indexOf(el.closest('.wp-block-post, .wc-block-product')));
    return { kind, key, visible: matches.map(shows), deviceOnly, loops, ...(kind === 'image' && unclear.has(key) ? { unclear: true } : {}) };
  });
}

// For each saved copy, the places of its rendered ones in a sample's match, or
// null when their numbers do not tell. A loop prints the copies stored in its
// template once per post, so each post it prints has to show all of them.
export function renderedCopies(saved, match) {
  if (!match || match.unclear) return null;
  if (match.visible.length === saved.length) return saved.map((_, i) => [i]);
  const items = [...Map.groupBy(match.visible.keys(), (i) => match.loops?.[i] ?? -1)];
  if (!items.length || saved[0].loop == null || saved.some(({ loop }) => loop !== saved[0].loop) || items.some(([item, copies]) => item < 0 || copies.length !== saved.length)) return null;
  return saved.map((_, i) => items.map(([, copies]) => copies[i]));
}

const CAPTURE_DEVICE_ONLY = 'data-blocks-engine-capture-device-only';
const CAPTURE_DEVICE_HIDE = 'data-blocks-engine-capture-device-hide';

// A native block may replace a capture marker with a class or drop it during
// compilation. Read the frozen source without executing its scripts. Count
// the same deepest text runs as the frontend probe, inheriting device gates.
function capturedTextCopies(html, keys, samples) {
  const copies = new Map();
  function walk(node, profiles) {
    if (node.nodeName === '#text') return compact(node.value.toLowerCase());
    if (['script', 'style', 'noscript', 'template'].includes(node.tagName)) return '';
    const only = node.attrs?.find(({ name }) => name === CAPTURE_DEVICE_ONLY)?.value.trim();
    const hide = node.attrs?.find(({ name }) => name === CAPTURE_DEVICE_HIDE)?.value.trim().split(/\s+/) ?? [];
    const shown = profiles.filter(({ device }) => (!only || device === only) && !hide.includes(device));
    const children = node.childNodes ?? [];
    const parts = children.map((child) => walk(child, shown));
    const key = parts.join('');
    if (node.tagName && keys.has(key) && !children.some((child, i) => child.tagName && parts[i] === key)) {
      if (!copies.has(key)) copies.set(key, []);
      copies.get(key).push(shown.map(({ index }) => index));
    }
    return key;
  }
  const body = parse(html).childNodes.find(({ tagName }) => tagName === 'html')?.childNodes.find(({ tagName }) => tagName === 'body');
  if (body) walk(body, samples.map(({ device }, index) => ({ device, index })));
  return copies;
}

// Compare device × width samples, not just widths: profiles can share a
// width. Only match copies by document order when every count agrees
// (renderedCopies).
export function duplicatedContent(occurrences, samples, captureHtml) {
  const duplicates = [], unmeasured = [], candidates = new Map();
  const ordered = [...samples].sort((a, b) => a.width - b.width);
  for (const { kind, key } of repeatedKeys(occurrences)) {
    const saved = occurrences.filter((o) => o.kind === kind && o.key === key);
    const per = ordered.map(({ matches }) => matches.find((s) => s.kind === kind && s.key === key));
    const places = per.map((match) => renderedCopies(saved, match));
    const mismatches = ordered.flatMap(({ width, device }, i) => (places[i] ? [] : [{ width, device, rendered_count: per[i]?.visible.length ?? 0 }]));
    if (!ordered.length || mismatches.length) {
      unmeasured.push({ kind, key, saved_count: saved.length, mismatches });
      continue;
    }
    const visible = saved.map((_, i) => ordered.filter((_, j) => places[j][i].some((at) => per[j].visible[at])));
    const paired = visible.map((a, i) => a.length > 0 && visible.some((b, j) => i !== j && b.length > 0 && !a.some((view) => b.includes(view))));
    if (!paired.some(Boolean)) continue;
    const copies = saved.map((o, i) => {
      const marker = paired[i] && per.flatMap((sample, j) => places[j][i].map((at) => sample.deviceOnly?.[at])).find(Boolean);
      return {
        block_path: o.block_path,
        visible_widths: [...new Set(visible[i].map(({ width }) => width))],
        visible_devices: [...new Set(visible[i].map(({ device }) => device))],
        ...(marker ? { capture_device_only: marker } : {}),
      };
    });
    const duplicate = { [kind === 'text' ? 'text' : 'src']: kind === 'text' ? saved[0].text : key, occurrences: saved.length, copies };
    duplicates.push(duplicate);
    if (kind === 'text' && !copies.some((copy) => copy.capture_device_only)) {
      candidates.set(key, { duplicate, views: visible.map((views) => views.map((view) => ordered.indexOf(view))) });
    }
  }
  // Keep explicit rendered attribution as before. For otherwise unattributed
  // text, exclude a group from the import finding only when the source proves
  // the same count and device partition. Source image URLs cannot be compared
  // this way with WordPress upload URLs.
  if (!candidates.size || !captureHtml || (!captureHtml.includes(CAPTURE_DEVICE_ONLY) && !captureHtml.includes(CAPTURE_DEVICE_HIDE))) return { duplicates, unmeasured };
  const captured = capturedTextCopies(captureHtml, candidates, ordered);
  const partition = (copies) => JSON.stringify(copies.map((views) => views.join(',')).sort());
  const inherited = new Set();
  for (const [key, { duplicate, views }] of candidates) {
    const source = captured.get(key);
    if (source?.length === views.length && source.every((indexes) => indexes.length) && partition(source) === partition(views)) inherited.add(duplicate);
  }
  return { duplicates: duplicates.filter((duplicate) => !inherited.has(duplicate)), unmeasured };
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

export async function duplicatedContentOnPage(browser, url, postContent, widths, referenceEntries = [], captureHtml) {
  const occurrences = contentOccurrences(postContent);
  const keys = repeatedKeys(occurrences);
  if (!keys.length) return { duplicates: [], unmeasured: [] };
  const samples = [], drawings = occurrences.filter(({ drawing }) => drawing).map(({ key, drawing }) => ({ key, drawing }));
  for (const width of widths) for (const { device, context } of deviceViews(width, referenceEntries)) {
    const page = await browser.newPage({ ...context, serviceWorkers: 'block' });
    try {
      await page.goto(url, { waitUntil: 'load', timeout: NAVIGATION_TIMEOUT_MS });
      samples.push({ width, device, matches: await page.evaluate(sampleVisibility, { keys, drawings }) });
    } finally { await page.close(); }
  }
  return duplicatedContent(occurrences, samples, captureHtml);
}
