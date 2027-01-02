// How a page looks, as data: every word, picture, field and painted box a
// visitor sees, with its position and style, and a comparison of two such
// looks that names what differs. Nothing in it depends on how either page is
// built. The pixels of both pages have the last word: a difference in the data
// that paints the same pixels is dropped, and pixels no difference accounts for
// are reported on their own.
import { PNG } from 'pngjs';

// Layout rounds to whole pixels, so equal places may be 1 px apart.
const PX = 1.01;
const near = (a, b) => Math.abs(a - b) <= PX;
// One and the same image, drawn twice, can be one level of a channel apart.
const LEVEL = 1;
const CELL = 8;

// Runs in the page. `viewport` measures from the top left of the viewport, and
// only what is in it; otherwise from the top left of the page. `skip` selects
// what is not part of the page, such as the editor's own controls.
export function readLook({ viewport = false, skip = null } = {}) {
  const originX = viewport ? 0 : scrollX, originY = viewport ? 0 : scrollY;
  const styles = new Map(), clips = new Map(), colors = new Map(), opacities = new Map(), blocks = new Map(), decorations = new Map(), cuts = new Map();
  const styleOf = (el) => styles.get(el) ?? styles.set(el, getComputedStyle(el)).get(el);
  const pen = Object.assign(document.createElement('canvas'), { width: 1, height: 1 }).getContext('2d', { willReadFrequently: true });
  // Colors in one notation: [r, g, b, alpha].
  const colorOf = (value) => {
    if (!colors.has(value)) {
      pen.clearRect(0, 0, 1, 1); pen.fillStyle = '#000'; pen.fillStyle = value; pen.fillRect(0, 0, 1, 1);
      colors.set(value, [...pen.getImageData(0, 0, 1, 1).data].join(','));
    }
    return colors.get(value);
  };
  const clear = (value) => colorOf(value).endsWith(',0');
  // A shadow or gradient with its colors in that notation; '' if it paints nothing.
  const paintOf = (value) => {
    const found = [];
    const text = value.replace(/(?:rgba?|hsla?|color|lab|lch|oklab|oklch)\([^()]*\)/g, (color) => { found.push(color); return `(${colorOf(color)})`; });
    // Without offset, blur and spread a shadow lies under its box.
    return value === 'none' || (found.length && found.every(clear)) || /^(\([^()]*\) 0px 0px 0px( 0px)?(, )?)+$/.test(text) ? '' : text;
  };
  // `clip-path: inset(100%)` leaves nothing of an element, such as a control
  // that shows only once the keyboard reaches it.
  const cutAway = (el) => {
    if (!el) return false;
    if (!cuts.has(el)) {
      const [top, right = top, bottom = top, left = right] = styleOf(el).clipPath.match(/^inset\(([^()]*?)(?: round .*)?\)$/)?.[1].split(' ') ?? ['0px'];
      const { width, height } = el.getBoundingClientRect(), reach = (value, size) => (value.endsWith('%') ? size / 100 : 1) * parseFloat(value);
      cuts.set(el, (reach(top, height) + reach(bottom, height) >= height && height > 0) || (reach(left, width) + reach(right, width) >= width && width > 0) || cutAway(el.parentElement));
    }
    return cuts.get(el);
  };
  const shown = (el) => el.checkVisibility({ checkOpacity: true, checkVisibilityCSS: true }) && !cutAway(el);
  const opacityOf = (el) => {
    if (!el) return 1;
    if (!opacities.has(el)) opacities.set(el, opacityOf(el.parentElement) * Number(styleOf(el).opacity));
    return opacities.get(el);
  };
  // The part of the page an element's content can show in. A positioned
  // element is clipped by its containing block, not by its parent.
  const clipOf = (el) => {
    if (!el || el === document.body || el === document.documentElement) return { left: 0, right: innerWidth, top: viewport ? 0 : -scrollY, bottom: viewport ? innerHeight : Infinity };
    if (clips.has(el)) return clips.get(el);
    const style = styleOf(el), rect = el.getBoundingClientRect();
    const outer = style.position === 'fixed' && !el.offsetParent ? { left: 0, right: innerWidth, top: 0, bottom: innerHeight } : clipOf(/^(fixed|absolute)$/.test(style.position) ? el.offsetParent : el.parentElement);
    const next = { ...outer };
    if (style.display !== 'inline' && style.display !== 'contents') {
      if (style.overflowX !== 'visible') { next.left = Math.max(outer.left, rect.left); next.right = Math.min(outer.right, rect.right); }
      if (style.overflowY !== 'visible') { next.top = Math.max(outer.top, rect.top); next.bottom = Math.min(outer.bottom, rect.bottom); }
    }
    clips.set(el, next);
    return next;
  };
  const place = (rect, clip, cut) => {
    const left = Math.max(rect.left, clip.left), right = Math.min(rect.right, clip.right), top = Math.max(rect.top, clip.top), bottom = Math.min(rect.bottom, clip.bottom);
    // Text cut to a pixel is there for screen readers only.
    if (right - left < (cut ? 1 : 2) || bottom - top < (cut ? 1 : 2)) return null;
    const round = (n) => Math.round(n * 100) / 100;
    return cut ? { x: round(left + originX), y: round(top + originY), w: round(right - left), h: round(bottom - top) }
      : { x: round(rect.left + originX), y: round(rect.top + originY), w: round(rect.width), h: round(rect.height) };
  };
  const nameOf = (el) => {
    // The editor gives each block another id every time, and its own classes.
    const own = (node) => `${node.localName}${node.id && !/^block-[\da-f]{8}-|[\da-f]{13}$/.test(node.id) ? `#${node.id}` : [...node.classList].filter((name) => !/^(block-editor|rich-text$|wp-block$|is-|has-)/.test(name)).slice(0, 2).map((name) => `.${name}`).join('')}`;
    const outer = el.parentElement?.closest('[id],[class]');
    return outer && outer !== document.body ? `${own(outer)} ${own(el)}` : own(el);
  };
  const labelOf = (el) => [el.getAttribute('aria-label'), el.getAttribute('alt'), el.querySelector('title')?.textContent, ...[el.closest('a,button,[role="button"]')].filter(Boolean).flatMap((control) => [control.getAttribute('aria-label'), control.textContent])]
    .map((text) => (text || '').replace(/\s+/g, ' ').trim()).find(Boolean) ?? '';
  const fontOf = (style) => ({
    font: style.fontFamily.split(',').map((name) => name.trim().replace(/^["']|["']$/g, '').toLowerCase()).join(', '), size: Math.round(parseFloat(style.fontSize) * 100) / 100,
    weight: style.fontWeight, italic: style.fontStyle !== 'normal', spacing: Math.round((parseFloat(style.letterSpacing) || 0) * 100) / 100,
  });
  // The element whose lines a text belongs to.
  const blockOf = (el) => {
    if (!blocks.has(el)) blocks.set(el, /^(inline|contents)$/.test(styleOf(el).display) && el.parentElement ? blockOf(el.parentElement) : el);
    return blocks.get(el);
  };
  const decorationOf = (el) => {
    if (!el) return '';
    if (!decorations.has(el)) {
      const own = styleOf(el).textDecorationLine;
      decorations.set(el, own !== 'none' ? own : /^(inline|contents|block|list-item|flex|grid)$/.test(styleOf(el).display) ? decorationOf(el.parentElement) : '');
    }
    return decorations.get(el);
  };
  const transform = { uppercase: (s) => s.toUpperCase(), lowercase: (s) => s.toLowerCase(), capitalize: (s) => s.replace(/^\p{L}/u, (c) => c.toUpperCase()) };
  const hash = (text) => { let n = 5381; for (const c of text) n = ((n * 33) ^ c.codePointAt(0)) >>> 0; return n.toString(36); };
  const file = (url) => { try { return decodeURIComponent(new URL(url, location).pathname.split('/').pop()); } catch { return ''; } };
  // In the window: whether something else, such as an open menu, lies over the
  // middle of a rectangle.
  const buried = (el, rect) => {
    if (!viewport) return false;
    const x = rect.x + rect.w / 2, y = rect.y + rect.h / 2;
    if (x < 0 || y < 0 || x >= innerWidth || y >= innerHeight || styleOf(el).pointerEvents === 'none') return false;
    const top = document.elementFromPoint(x, y);
    return Boolean(top) && !top.contains(el) && !el.contains(top) && top.closest('label')?.contains(el) !== true;
  };
  const words = [], hidden = [], media = [], boxes = [], ids = new Map();
  const range = document.createRange();
  const MEDIA = 'img,svg,video,canvas,iframe,input,select,textarea,progress,meter';
  const walker = document.createTreeWalker(document.body, NodeFilter.SHOW_ELEMENT | NodeFilter.SHOW_TEXT, (node) => (node.nodeType === 1
    && (/^(script|style|template|noscript)$/.test(node.localName) || (skip && node.matches(skip)) || styleOf(node).display === 'none' || node.parentElement?.matches(MEDIA)) ? NodeFilter.FILTER_REJECT : NodeFilter.FILTER_ACCEPT));
  for (let at = 0, node = walker.currentNode; node; node = walker.nextNode(), at++) {
    if (node.nodeType === 3) {
      const el = node.parentElement;
      if (!node.data.trim() || !shown(el)) continue;
      const style = styleOf(el), ink = style.webkitTextFillColor || style.color;
      if (clear(ink) && style.backgroundClip !== 'text') continue;
      const block = blockOf(el), clip = clipOf(el);
      if (!ids.has(block)) ids.set(block, ids.size);
      const look = {
        ...fontOf(style), color: colorOf(ink), opacity: Math.round(opacityOf(el) * 100) / 100, decoration: decorationOf(el), shadow: paintOf(style.textShadow),
      };
      for (const { 0: raw, index } of node.data.matchAll(/[^\s\u00a0\u200b\ufeff]+/g)) {
        range.setStart(node, index); range.setEnd(node, index + raw.length);
        const rect = place(range.getBoundingClientRect(), clip, false);
        const text = (transform[style.textTransform]?.(raw) ?? raw).replace(/\u00ad/g, '').normalize('NFC');
        if (rect && text && buried(el, rect)) continue;
        if (rect && text) words.push({ at, text, rect, look, block: ids.get(block), name: nameOf(block) });
        else if (text) hidden.push(text);
      }
      continue;
    }
    if (node === document.body || !shown(node)) continue;
    const style = styleOf(node), bounds = node.getBoundingClientRect();
    if (style.display === 'contents' || bounds.width < 1 || bounds.height < 1) continue;
    const rect = place(bounds, clipOf(node.parentElement && /^(fixed|absolute)$/.test(style.position) ? node.offsetParent : style.position === 'fixed' ? null : node.parentElement), true);
    if (!rect || (node.matches(MEDIA) && buried(node, rect))) continue;
    const image = /url\(/.test(style.backgroundImage) ? style.backgroundImage.match(/url\("?([^")]+)/)?.[1] : null;
    if (node.matches(MEDIA) || image) {
      const field = /^(input|select|textarea)$/.test(node.localName);
      const value = field ? (node.localName === 'select' ? node.selectedOptions[0]?.text ?? '' : /^(checkbox|radio)$/.test(node.type) ? String(node.checked) : node.value || node.placeholder) : null;
      media.push({
        at, rect, name: nameOf(node), label: (field && node.labels?.[0]?.textContent.replace(/\s+/g, ' ').trim()) || labelOf(node), kind: field ? 'field' : 'image', bytes: window.loopImageBytes?.[node.currentSrc] ?? '', fit: `${style.objectFit} ${style.objectPosition}`, natural: node.naturalWidth ? `${node.naturalWidth}x${node.naturalHeight}` : '',
        look: { opacity: Math.round(opacityOf(node) * 100) / 100, filter: style.filter, ...(field && value ? { ...fontOf(style), color: colorOf(style.color), align: style.textAlign } : {}) },
        source: field ? value : node.localName === 'svg' ? `svg:${hash([...node.querySelectorAll('*')].map((s) => ['d', 'points', 'x', 'y', 'x1', 'y1', 'x2', 'y2', 'cx', 'cy', 'r', 'width', 'height', 'transform', 'href'].map((a) => s.getAttribute(a) ?? '').join()).join(';'))}` : file(image ?? node.currentSrc ?? node.src ?? ''),
      });
    }
    const edges = ['Top', 'Right', 'Bottom', 'Left'].map((side) => {
      const width = parseFloat(style[`border${side}Width`]), color = style[`border${side}Color`];
      return width && style[`border${side}Style`] !== 'none' && !clear(color) ? `${width} ${colorOf(color)}` : '';
    });
    const paint = {
      background: clear(style.backgroundColor) ? '' : colorOf(style.backgroundColor), gradient: /gradient/.test(style.backgroundImage) ? paintOf(style.backgroundImage) : '',
      border: edges.some(Boolean) ? edges.join('/') : '', shadow: paintOf(style.boxShadow),
    };
    if (Object.values(paint).some(Boolean) && !node.matches('svg')) boxes.push({ at, rect, name: nameOf(node), paint: { ...paint, radius: style.borderTopLeftRadius, opacity: Math.round(opacityOf(node) * 100) / 100 } });
  }
  // A phone shows a page laid out at another width scaled to its own, and so
  // does a picture of its window.
  const { scale } = visualViewport;
  if (viewport && scale !== 1) for (const item of [...words, ...media, ...boxes]) item.rect = Object.fromEntries(Object.entries(item.rect).map(([key, value]) => [key, Math.round(value * scale * 100) / 100]));
  return { words, hidden, media, boxes, width: document.documentElement.clientWidth, height: viewport ? Math.round(innerHeight * scale) : Math.max(document.documentElement.scrollHeight, 0) };
}

// Runs in the page: everything loaded and at rest, so two loads look the same.
// Endless animations are shown at their start, finite ones at their end.
export async function settleLook() {
  const soon = (promise, ms) => Promise.race([Promise.resolve(promise).catch(() => {}), new Promise((resolve) => setTimeout(resolve, ms))]);
  const images = [...document.images];
  // A lazy image that is there already keeps the file it chose: `sizes="auto"`
  // means nothing to an eager one, which would fetch another.
  for (const image of images) if (!image.complete) image.loading = 'eager';
  await soon(Promise.all(images.map((image) => image.decode().catch(() => {}))), 10_000);
  await soon(document.fonts.ready, 10_000);
  // The bytes of each picture, so that one file under two names is known.
  const known = (window.loopImageBytes ??= {});
  await soon(Promise.all([...new Set(images.map((image) => image.currentSrc))].filter((url) => url && !known[url]).map(async (url) => {
    const bytes = new Uint8Array(await (await fetch(url)).arrayBuffer());
    let n = 5381;
    for (const byte of bytes) n = ((n * 33) ^ byte) >>> 0;
    known[url] = `${bytes.length}-${n.toString(36)}`;
  }).map((load) => load.catch(() => {}))), 10_000);
  for (const video of document.querySelectorAll('video')) { video.pause(); try { video.currentTime = 0; } catch { /* no media */ } }
  for (const animation of document.getAnimations()) {
    try { if (Number.isFinite(animation.effect?.getComputedTiming().endTime)) animation.finish(); else animation.cancel(); } catch { /* it has no end */ }
  }
  await new Promise((resolve) => requestAnimationFrame(() => requestAnimationFrame(resolve)));
  return images.filter((image) => image.checkVisibility() && image.currentSrc && !image.naturalWidth).map((image) => image.currentSrc);
}

export const readPng = (buffer) => PNG.sync.read(buffer);

// Pixels of `a` in a rectangle that `b`, moved by one of `offsets`, does not
// show within a pixel of the same place. Text and edges at a fraction of a
// pixel mix with their surroundings, so a value between the neighbours' counts
// as shown. `slack` is how much a channel may differ besides.
// With `ink`, a color, only the pixels painted in it count.
function unlike(a, b, { x, y, w, h }, offsets, slack, ink = null) {
  const left = Math.max(0, Math.floor(x)), top = Math.max(0, Math.floor(y)), right = Math.min(a.width, Math.ceil(x + w)), bottom = Math.min(a.height, Math.ceil(y + h));
  let best = Infinity;
  for (const [ox, oy] of offsets) {
    const dx = Math.round(ox), dy = Math.round(oy);
    let count = 0;
    for (let py = top; py < bottom && count < best; py++) for (let px = left; px < right; px++) {
      const i = (py * a.width + px) * 4, qx = px + dx, qy = py + dy;
      if (ink && [0, 1, 2].some((c) => Math.abs(a.data[i + c] - ink[c]) > LEVEL)) continue;
      if (qx < 0 || qy < 0 || qx >= b.width || qy >= b.height) { count++; continue; }
      const j = (qy * b.width + qx) * 4;
      if (a.data[i] === b.data[j] && a.data[i + 1] === b.data[j + 1] && a.data[i + 2] === b.data[j + 2]) continue;
      for (let c = 0; c < 3; c++) {
        let low = 255, high = 0;
        for (let ny = Math.max(0, qy - 1); ny <= Math.min(b.height - 1, qy + 1); ny++) for (let nx = Math.max(0, qx - 1); nx <= Math.min(b.width - 1, qx + 1); nx++) {
          const value = b.data[(ny * b.width + nx) * 4 + c];
          if (value < low) low = value;
          if (value > high) high = value;
        }
        // Scaling a picture overshoots its edges by a part of their contrast.
        const give = slack + (high - low) / 8;
        if (a.data[i + c] < low - give || a.data[i + c] > high + give) { count++; break; }
      }
    }
    if (count < best) best = count;
    if (!best) return 0;
  }
  return best;
}

// Whether two pictures show the same at one pixel, as compareLooks sees it.
export const samePixel = (a, b, x, y) => !unlike(a, b, { x, y, w: 1, h: 1 }, [[0, 0]], LEVEL) && !unlike(b, a, { x, y, w: 1, h: 1 }, [[0, 0]], LEVEL);

// Whether the import shows the live page's look where an entry of
// compareLooks(reference, imported) lies. An empty place looks the same on a
// page that has not finished loading, so it counts only when the words the
// reference has there stand at one other place on both.
export function showsAsLive(reference, imported, live, { rects, importedRects }) {
  const places = [...rects, ...importedRects], [a, b] = [imported.png, live.png];
  if (!places.length || places.some((rect) => unlike(a, b, rect, [[0, 0]], LEVEL) || unlike(b, a, rect, [[0, 0]], LEVEL))) return false;
  const painted = ({ x, y, w, h }) => {
    const left = Math.max(0, Math.floor(x)), top = Math.max(0, Math.floor(y)), right = Math.min(a.width, Math.ceil(x + w)), bottom = Math.min(a.height, Math.ceil(y + h));
    for (let py = top; py < bottom; py++) for (let px = left; px < right; px++) for (let c = 0; c < 3; c++) if (a.data[(py * a.width + px) * 4 + c] !== a.data[(top * a.width + left) * 4 + c]) return true;
    return false;
  };
  if (places.some(painted)) return true;
  const there = reference.words.filter((word) => rects.some((rect) => word.rect.x < rect.x + rect.w && rect.x < word.rect.x + word.rect.w && word.rect.y < rect.y + rect.h && rect.y < word.rect.y + word.rect.h));
  const at = (look, { text }) => look.words.filter((word) => word.text === text).map((word) => word.rect);
  return there.length > 0 && there.every((word) => at(imported, word).some((one) => at(live, word).some((two) => ['x', 'y', 'w', 'h'].every((key) => near(one[key], two[key])))));
}

// Pairs of indexes of the longest common sequence of two lists of strings.
export function commonSequence(a, b) {
  let start = 0, endA = a.length, endB = b.length;
  const pairs = [], tail = [];
  while (start < endA && start < endB && a[start] === b[start]) pairs.push([start, start++]);
  while (endA > start && endB > start && a[endA - 1] === b[endB - 1]) tail.push([--endA, --endB]);
  const rows = endA - start, columns = endB - start, table = new Uint16Array((rows + 1) * (columns + 1));
  for (let i = rows - 1; i >= 0; i--) for (let j = columns - 1; j >= 0; j--) {
    table[i * (columns + 1) + j] = a[start + i] === b[start + j] ? table[(i + 1) * (columns + 1) + j + 1] + 1 : Math.max(table[(i + 1) * (columns + 1) + j], table[i * (columns + 1) + j + 1]);
  }
  for (let i = 0, j = 0; i < rows && j < columns;) {
    if (a[start + i] === b[start + j]) pairs.push([start + i++, start + j++]);
    else if (table[(i + 1) * (columns + 1) + j] >= table[i * (columns + 1) + j + 1]) i++;
    else j++;
  }
  return [...pairs, ...tail.reverse()];
}

const distance = (a, b, [dx, dy] = [0, 0]) => Math.abs(b.x - a.x - dx) + Math.abs(b.y - a.y - dy) + Math.abs(b.w - a.w) + Math.abs(b.h - a.h);
const union = (rects) => {
  const x = Math.min(...rects.map((r) => r.x)), y = Math.min(...rects.map((r) => r.y));
  return { x, y, w: Math.max(...rects.map((r) => r.x + r.w)) - x, h: Math.max(...rects.map((r) => r.y + r.h)) - y };
};
const rim = (rect) => [{ ...rect, h: 3 }, { ...rect, y: rect.y + rect.h - 3, h: 3 }, { ...rect, w: 3 }, { ...rect, x: rect.x + rect.w - 3, w: 3 }];
const round = (n) => Math.round(n * 10) / 10;
const rounded = (rect) => rect && Object.fromEntries(Object.entries(rect).map(([key, value]) => [key, round(value)]));
const quote = (text) => (text.length > 60 ? `${text.slice(0, 57)}...` : text);
const differing = (a, b) => Object.keys(a).filter((key) => a[key] !== b[key]);
const only = (from, keys) => Object.fromEntries(keys.map((key) => [key, from[key]]));

// Pair the items of two lists that are closest to each other, best first.
function pairNearest(a, b, cost, limit) {
  const options = [];
  a.forEach((one, i) => b.forEach((two, j) => { const value = cost(one, two); if (value <= limit) options.push([value, i, j]); }));
  options.sort((p, q) => p[0] - q[0]);
  const usedA = new Set(), usedB = new Set(), pairs = [];
  for (const [, i, j] of options) if (!usedA.has(i) && !usedB.has(j)) { usedA.add(i); usedB.add(j); pairs.push([a[i], b[j]]); }
  return { pairs, restA: a.filter((_, i) => !usedA.has(i)), restB: b.filter((_, j) => !usedB.has(j)) };
}

// What differs between two looks, each { words, media, boxes, height, png }.
// Returns one entry per cause: { id, kind, subject, selector, source, imported,
// rect, ... }. `id` is the same for the same difference in another load. A move
// is reported where it starts: what follows it in the page moves along.
export function compareLooks(a, b, { slack = LEVEL } = {}) {
  const entries = [], covered = [], shifted = (rect, [x, y]) => ({ ...rect, x: rect.x + x, y: rect.y + y });
  const sample = (items) => quote(items.map((item) => item.text).join(' '));

  // Words: in reading order, then the ones another order left over.
  const wordPairs = commonSequence(a.words.map((w) => w.text), b.words.map((w) => w.text)).map(([i, j]) => [a.words[i], b.words[j]]);
  const pairedA = new Set(wordPairs.map(([one]) => one)), pairedB = new Set(wordPairs.map(([, two]) => two));
  const looseB = Map.groupBy(b.words.filter((w) => !pairedB.has(w)), (w) => w.text);
  const looseA = Map.groupBy(a.words.filter((w) => !pairedA.has(w)), (w) => w.text);
  for (const [text, list] of looseA) for (const [one, two] of pairNearest(list, looseB.get(text) ?? [], (p, q) => distance(p.rect, q.rect), Infinity).pairs) { wordPairs.push([one, two]); pairedA.add(one); pairedB.add(two); }
  wordPairs.sort((p, q) => p[0].at - q[0].at || p[0].rect.y - q[0].rect.y || p[0].rect.x - q[0].rect.x);

  // How far the page around a place moved, by the nearest word.
  const anchors = wordPairs.map(([one, two]) => ({ rect: one.rect, move: [two.rect.x - one.rect.x, two.rect.y - one.rect.y] }));
  const moveNear = (rect) => {
    let best = [0, 0], least = Infinity;
    for (const { rect: other, move } of anchors) {
      const gap = Math.abs(other.y - rect.y) + Math.abs(other.x - rect.x) / 4;
      if (gap < least) { least = gap; best = move; }
    }
    return best;
  };
  const byPlace = (limit, extra) => (one, two) => {
    const cost = Math.min(distance(one.rect, two.rect), distance(one.rect, two.rect, moveNear(one.rect)));
    return cost > limit ? Infinity : cost + extra(one, two);
  };
  // A picture or field whose label no other has on either page is that one
  // wherever it is; the others pair by place.
  const labels = (items) => new Map([...Map.groupBy(items.filter(({ label }) => label), ({ kind, label }) => `${kind} ${label}`)].filter(([, same]) => same.length === 1).map(([label, [item]]) => [label, item]));
  const labelsB = labels(b.media), labelled = [...labels(a.media)].flatMap(([label, one]) => (labelsB.has(label) ? [[one, labelsB.get(label)]] : []));
  const named = new Set(labelled.flat());
  const media = pairNearest(a.media.filter((one) => !named.has(one)), b.media.filter((two) => !named.has(two)), byPlace(400, (one, two) => (one.kind !== two.kind ? 1000 : one.source === two.source ? 0 : 60)), 900);
  media.pairs.push(...labelled);
  // The outermost of boxes that paint one rectangle alike is one box.
  const distinct = (boxes) => boxes.filter((box, i) => !boxes.slice(0, i).some((other) => distance(box.rect, other.rect) < 1 && !differing(box.paint, other.paint).length));
  const boxesA = distinct(a.boxes), boxesB = distinct(b.boxes);
  const sameSpot = pairNearest(boxesA, boxesB, byPlace(12, (one, two) => 5 * differing(one.paint, two.paint).length), 40);
  const samePaint = pairNearest(sameSpot.restA, sameSpot.restB, byPlace(200, (one, two) => (differing(one.paint, two.paint).length ? Infinity : 0)), 200);
  // Boxes around the same content are the same box, wherever they are.
  const contents = [...wordPairs, ...media.pairs], inside = ({ rect }, side) => contents.flatMap((pair, i) => { const { x, y, w, h } = pair[side].rect, cx = x + w / 2, cy = y + h / 2; return cx > rect.x && cx < rect.x + rect.w && cy > rect.y && cy < rect.y + rect.h ? [i] : []; }).join();
  const restB = Map.groupBy(samePaint.restB, (box) => inside(box, 1));
  for (const one of [...samePaint.restA]) {
    const around = inside(one, 0), two = around && restB.get(around)?.shift();
    if (two) { samePaint.pairs.push([one, two]); samePaint.restA.splice(samePaint.restA.indexOf(one), 1); samePaint.restB.splice(samePaint.restB.indexOf(two), 1); }
  }

  // Units in page order: a block's words, a picture or field.
  const units = [];
  for (const pairs of Map.groupBy(wordPairs, ([one]) => one.block).values()) {
    // A block whose words went to several blocks can move apart as those do.
    for (const part of Map.groupBy(pairs, ([, two]) => two.block).values()) units.push({ at: part[0][0].at, kind: 'text', pairs: part, name: part[0][0].name, label: sample(part.map(([one]) => one)) });
  }
  for (const pair of media.pairs) units.push({ at: pair[0].at, kind: pair[0].kind, pairs: [pair], name: pair[0].name, label: pair[0].label || pair[0].source });
  const lost = [...Map.groupBy(a.words.filter((w) => !pairedA.has(w)), (w) => w.block).values()].map((items) => ({ kind: 'text', side: 'a', items, label: sample(items) }));
  const added = [...Map.groupBy(b.words.filter((w) => !pairedB.has(w)), (w) => w.block).values()].map((items) => ({ kind: 'text', side: 'b', items, label: sample(items) }));
  lost.push(...media.restA.map((item) => ({ kind: item.kind, side: 'a', items: [item], label: item.label || item.source })));
  added.push(...media.restB.map((item) => ({ kind: item.kind, side: 'b', items: [item], label: item.label || item.source })));

  const offsetsOf = (unit) => { const moves = unit.pairs.map(([one, two]) => [two.rect.x - one.rect.x, two.rect.y - one.rect.y]); return [moves[0], moves.at(-1), ...moves]; };
  const seen = (rect, offsets, from = a, to = b) => {
    if (!from.png || !to.png) return true;
    // Outside the picture: nothing can deny it.
    if (rect.y >= from.png.height || rect.x >= from.png.width) return true;
    return unlike(from.png, to.png, rect, offsets, slack) > 0;
  };
  // Whether a box itself shows: an opaque one by the pixels in its color, as
  // what lies on it can differ for reasons of its own.
  const boxSeen = ({ rect, paint }, offsets, from, to) => {
    const ink = paint.background.split(',').map(Number);
    if (paint.gradient || paint.opacity < 1 || ink.length < 4 || ink[3] < 255 || !from.png || !to.png) return paint.background || paint.gradient ? seen(rect, offsets, from, to) : rim(rect).some((side) => seen(side, offsets, from, to));
    return unlike(from.png, to.png, rect, offsets, slack, ink) > 0 || (paint.border !== '' && rim(rect).some((side) => seen(side, offsets, from, to)));
  };
  const add = (entry, rects, importedRects = []) => {
    // Where the difference would lie on the page that does not show it.
    const ghosts = [...rects.map((rect) => shifted(rect, moveNear(rect))), ...importedRects.map((rect) => shifted(rect, moveNear(rect).map((n) => -n)))];
    const found = { ...entry, id: [entry.kind, entry.subject, JSON.stringify(entry.source ?? null), JSON.stringify(entry.imported ?? null)].join('|'), rect: rounded(rects.length ? union(rects) : null), rects, importedRects };
    covered.push(...rects, ...importedRects, ...ghosts);
    entries.push(found);
    return found;
  };

  const replaced = new Set(), content = [];
  // Text that the other page has too, but scrolled or cut out of view: one
  // entry per row of it.
  const away = (list, other) => list.filter(({ kind, items }) => kind === 'text' && items.every(({ text }) => other.hidden.includes(text)));
  const rows = [];
  for (const one of [...away(lost, b), ...away(added, a)]) {
    const rect = union(one.items.map((item) => item.rect)), row = rows.find((other) => other.rect.y < rect.y + rect.h && rect.y < other.rect.y + other.rect.h);
    if (row) row.list.push(one); else rows.push({ rect, list: [one] });
  }
  for (const { list } of rows) {
    const [gone, come] = ['a', 'b'].map((side) => list.filter((one) => one.side === side)), rects = (some) => some.flatMap(({ items }) => items.map((item) => item.rect));
    if (!gone.some(({ items }) => items.some((item) => seen(item.rect, [[0, 0], moveNear(item.rect)])))
      && !come.some(({ items }) => items.some((item) => seen(item.rect, [[0, 0], moveNear(item.rect).map((n) => -n)], b, a)))) continue;
    list.forEach((one) => replaced.add(one));
    content.push(add({ kind: 'text_out_of_view', subject: list[0].label, selector: gone[0]?.items[0].name ?? null, imported_selector: come[0]?.items[0].name ?? null, source: gone.map(({ label }) => label), imported: come.map(({ label }) => label) }, ...[0, 1].map(() => [union(rects(list))])));
  }

  // Text that is only on one page, paired with what stands in its place.
  for (const one of lost) {
    if (replaced.has(one)) continue;
    const rect = union(one.items.map((item) => item.rect)), move = moveNear(rect);
    // The same letters with a space more or less: `label *` for `label*`.
    const beside = lost.find((other) => other !== one && other.kind === 'text' && one.kind === 'text' && !replaced.has(other) && Math.abs(union(other.items.map((item) => item.rect)).y - rect.y) < rect.h
      && added.some((two) => two.kind === 'text' && !replaced.has(two) && two.label.replace(/\s/g, '') === (one.label + other.label).replace(/\s/g, '')));
    if (beside) { replaced.add(beside); one.label += ` ${beside.label}`; one.items.push(...beside.items); }
    const two = added.find((other) => !replaced.has(other) && other.kind === one.kind && distance(rect, union(other.items.map((item) => item.rect)), move) < 120 + rect.w / 2);
    if (!one.items.some((item) => seen(item.rect, [[0, 0], move]))) continue;
    if (two) replaced.add(two);
    const rects = one.items.map((item) => item.rect);
    content.push(add({ kind: two ? `${one.kind}_changed` : `${one.kind}_missing`, subject: one.label, selector: one.items[0].name, source: one.kind === 'text' ? one.label : one.items[0].source, imported: two ? (two.kind === 'text' ? two.label : two.items[0].source) : null, ...(two ? { imported_selector: two.items[0].name } : {}) }, rects, two?.items.map((item) => item.rect)));
  }
  for (const two of added) {
    if (replaced.has(two)) continue;
    const back = (rect) => { const [dx, dy] = moveNear(rect); return [[0, 0], [-dx, -dy]]; };
    if (!two.items.some((item) => seen(item.rect, back(item.rect), b, a))) continue;
    content.push(add({ kind: `${two.kind}_extra`, subject: two.label, selector: null, imported_selector: two.items[0].name, source: null, imported: two.kind === 'text' ? two.label : two.items[0].source }, [], two.items.map((item) => item.rect)));
  }

  // An icon of another shape. Other pictures get new names and formats when
  // they are imported, so only their pixels tell.
  for (const [one, two] of media.pairs) {
    if (one.source === two.source || ![one, two].every(({ source }) => source.startsWith('svg:'))) continue;
    const at = [[two.rect.x - one.rect.x, two.rect.y - one.rect.y]];
    if (!near(one.rect.w, two.rect.w) || !near(one.rect.h, two.rect.h) || (!seen(one.rect, at) && !seen(two.rect, at.map(([x, y]) => [-x, -y]), b, a))) continue;
    content.push(add({ kind: 'image_changed', subject: one.label || two.label || one.name, selector: one.name, imported_selector: two.name, source: one.source, imported: two.source }, [one.rect], [two.rect]));
  }

  // Style: one entry per set of changed properties and values.
  const styled = new Map();
  for (const unit of units) for (const [one, two] of unit.pairs) {
    const [from, to] = unit.kind === 'text' ? [one.look, two.look] : [one, two].map((item) => ({ ...item.look, ...(unit.kind === 'field' ? { value: item.source } : {}) }));
    const keys = differing({ ...to, ...from }, { ...from, ...to });
    if (!keys.length) continue;
    const at = [[two.rect.x - one.rect.x, two.rect.y - one.rect.y]];
    if (!seen(one.rect, at) && !seen(two.rect, at.map(([x, y]) => [-x, -y]), b, a)) continue;
    const source = only(from, keys), imported = only(to, keys), key = JSON.stringify([source, imported]);
    const group = styled.get(key) ?? styled.set(key, { source, imported, keys, units: new Set(), pairs: [] }).get(key);
    group.units.add(unit); group.pairs.push([one, two]);
    if (keys.some((name) => /font|size|weight|italic|spacing/.test(name))) unit.reshaped = true;
  }
  for (const { source, imported, units: affected, pairs } of styled.values()) {
    const [first] = affected;
    const entry = add({ kind: `${first.kind}_style`, subject: first.label, selector: first.name, imported_selector: pairs[0][1].name, source, imported, count: affected.size, examples: [...affected].slice(0, 5).map((unit) => unit.label) }, pairs.map(([one]) => one.rect), pairs.map(([, two]) => two.rect));
    for (const unit of affected) unit.entry ??= entry;
  }

  // Moves, from the top of the page down.
  const topOf = (unit) => Math.min(...unit.pairs.map(([one]) => one.rect.y));
  const flow = units.map((unit) => ({ unit, at: unit.at, rect: union(unit.pairs.map(([one]) => one.rect)) })).sort((p, q) => topOf(p.unit) - topOf(q.unit) || p.rect.x - q.rect.x);
  const passed = [];
  const agrees = (move, other) => near(move[0], other[0]) && near(move[1], other[1]);
  let last = null;
  for (const item of flow) {
    const { unit, rect } = item;
    const moves = offsetsOf(unit), first = moves[0];
    const uniform = moves.every((move) => near(move[0], first[0]) && near(move[1], first[1]));
    const sizes = unit.kind === 'text' ? null : unit.pairs.map(([one, two]) => [two.rect.w - one.rect.w, two.rect.h - one.rect.h])[0];
    const resized = sizes && !(near(sizes[0], 0) && near(sizes[1], 0));
    // What this can follow: the nearest things above it, beside it and before it.
    const above = passed.filter((other) => other.rect.y + other.rect.h <= rect.y + 2);
    const nearest = (list) => list.reduce((best, other) => (!best || other.rect.y + other.rect.h > best.rect.y + best.rect.h ? other : best), null);
    const before = [nearest(above.filter((other) => other.rect.x < rect.x + rect.w && other.rect.x + other.rect.w > rect.x)), nearest(above),
      passed.reduce((best, other) => (other.at < unit.at && (!best || other.at > best.at) ? other : best), null),
      ...passed.filter((other) => other.rect.y < rect.y + rect.h && other.rect.y + other.rect.h > rect.y)].filter(Boolean);
    const known = [[0, 0], ...before.flatMap((other) => other.moves)];
    const inherited = known.find((move) => agrees(first, move)) ?? (known.some((move) => near(first[0], move[0])) && known.some((move) => near(first[1], move[1])) ? [known.find((move) => near(first[0], move[0]))[0], known.find((move) => near(first[1], move[1]))[1]] : null);
    item.moves = [inherited ?? first, uniform ? inherited ?? first : moves[1]];
    if (resized) item.moves.push([first[0] + sizes[0], first[1] + sizes[1]], [first[0], first[1] + sizes[1]]);
    passed.push(item);
    if (inherited && uniform && !resized) continue;
    const visible = unit.pairs.some(([one, two]) => seen(one.rect, known) || seen(two.rect, known.map(([x, y]) => [-x, -y]), b, a));
    if (!visible) continue;
    if (unit.entry && unit.reshaped) { last = { entry: unit.entry, bottom: rect.y + rect.h }; continue; }
    // Different content above, or a block that itself changed, moves this.
    const by = [last, ...content.map((entry) => ({ entry, bottom: (entry.rect ?? union(entry.importedRects)).y + (entry.rect ?? union(entry.importedRects)).h }))]
      .filter((cause) => cause && uniform && !resized && cause.bottom <= rect.y + rect.h + 2 && !above.some((other) => other.rect.y >= cause.bottom && !other.follows)).at(-1);
    if (by) { by.entry.moves_what_follows ??= rounded({ x: first[0], y: first[1] }); item.follows = true; continue; }
    const base = inherited ?? known.reduce((best, move) => (Math.abs(first[0] - move[0]) + Math.abs(first[1] - move[1]) < Math.abs(first[0] - best[0]) + Math.abs(first[1] - best[1]) ? move : best));
    const kind = resized ? `${unit.kind}_size` : uniform ? 'position' : 'text_layout';
    const target = union(unit.pairs.map(([, two]) => two.rect));
    const lines = (side) => new Set(unit.pairs.map((pair) => Math.round(pair[side].rect.y / 4))).size;
    const previous = entries.at(-1);
    const moved = { x: round(first[0] - base[0]), y: round(first[1] - base[1]) };
    // Neighbours that make the same move are one difference.
    if (kind === 'position' && previous?.kind === 'position' && near(previous.moved.x, moved.x) && near(previous.moved.y, moved.y)) { previous.count++; covered.push(...unit.pairs.flatMap(([one, two]) => [one.rect, two.rect])); previous.rects.push(...unit.pairs.map(([one]) => one.rect)); previous.importedRects.push(...unit.pairs.map(([, two]) => two.rect)); continue; }
    // As are items on one row that move apart, such as a menu with other gaps.
    if (kind === 'position' && previous?.kind === 'position' && previous.selector === unit.name && rect.y < previous.rects.at(-1).y + previous.rects.at(-1).h && previous.rects.at(-1).y < rect.y + rect.h) { previous.count++; (previous.others ??= []).push({ subject: unit.label, moved: { x: round(first[0]), y: round(first[1]) } }); covered.push(rect, target); previous.rects.push(rect); previous.importedRects.push(target); continue; }
    // Things that changed size by the same amount are one difference.
    const alike = resized && entries.find((entry) => entry.kind === kind && near(entry.resized.w, sizes[0]) && near(entry.resized.h, sizes[1]));
    if (alike) { alike.count++; (alike.others ??= []).push({ subject: unit.label }); covered.push(rect, target); alike.rects.push(rect); alike.importedRects.push(target); unit.entry = alike; last = { entry: alike, bottom: rect.y + rect.h }; continue; }
    const entry = add({
      ...(resized ? { resized: { w: round(sizes[0]), h: round(sizes[1]) } } : {}),
      kind, subject: unit.label, selector: unit.name, imported_selector: unit.pairs[0][1].name, count: 1,
      source: { ...rounded(rect), ...(kind === 'text_layout' ? { lines: lines(0) } : {}) }, imported: { ...rounded(target), ...(kind === 'text_layout' ? { lines: lines(1) } : {}) }, moved,
    }, unit.pairs.map(([one]) => one.rect), unit.pairs.map(([, two]) => two.rect));
    unit.entry = entry;
    if (kind !== 'position') last = { entry, bottom: rect.y + rect.h };
  }

  // Painted boxes: their paint, and edges that no content moved along with.
  // A box that mostly lies in something reported, or closely surrounds it like a
  // button does its icon. One that only touches it is a difference of its own,
  // as is everything on a background the size of the page.
  const within = (rect, others) => others.some((other) => 2 * other.w * other.h < a.width * a.height && (other.x >= rect.x - 1 && other.y >= rect.y - 1 && other.x + other.w <= rect.x + rect.w + 1 && other.y + other.h <= rect.y + rect.h + 1 && rect.w - other.w < 80 && rect.h - other.h < 40 || 2 * Math.max(0, Math.min(rect.x + rect.w, other.x + other.w) - Math.max(rect.x, other.x)) * Math.max(0, Math.min(rect.y + rect.h, other.y + other.h) - Math.max(rect.y, other.y)) > rect.w * rect.h));
  for (const [side, rest] of [['source', samePaint.restA], ['imported', samePaint.restB]]) for (const box of rest) {
    const source = side === 'source', move = moveNear(box.rect), offsets = [[0, 0], source ? move : move.map((n) => -n)];
    if (!(source ? boxSeen(box, offsets, a, b) : boxSeen(box, offsets, b, a))) continue;
    // The box of something reported, such as an extra button's, is part of it.
    const owner = content.find((entry) => within(box.rect, source ? entry.rects : entry.importedRects));
    if (owner) { covered.push(box.rect, shifted(box.rect, offsets[1])); continue; }
    content.push(add({ kind: source ? 'box_missing' : 'box_extra', subject: box.name, selector: source ? box.name : null, imported_selector: source ? null : box.name, source: source ? { ...rounded(box.rect), ...box.paint } : null, imported: source ? null : { ...rounded(box.rect), ...box.paint } }, source ? [box.rect] : [], source ? [] : [box.rect]));
  }
  const edgeMoves = [[0, 0], ...passed.flatMap((item) => item.moves)];
  const painted = new Map();
  for (const [one, two] of [...sameSpot.pairs, ...samePaint.pairs]) {
    const move = [two.rect.x - one.rect.x, two.rect.y - one.rect.y], far = [move[0] + two.rect.w - one.rect.w, move[1] + two.rect.h - one.rect.h];
    const keys = differing(one.paint, two.paint);
    const shows = (offsets) => rim(one.rect).some((side) => seen(side, offsets)) || rim(two.rect).some((side) => seen(side, offsets.map(([x, y]) => [-x, -y]), b, a));
    if (keys.length && shows([move, far, [move[0], far[1]], [far[0], move[1]]])) {
      const source = only(one.paint, keys), imported = only(two.paint, keys), key = JSON.stringify([source, imported]);
      const group = painted.get(key) ?? painted.set(key, { source, imported, pairs: [] }).get(key);
      group.pairs.push([one, two]);
    }
    if ([[0, move], [1, move], [0, far], [1, far]].every(([axis, value]) => edgeMoves.some((other) => near(value[axis], other[axis])))) continue;
    if (!shows([[0, 0], move]) ) continue;
    if (content.some((entry) => within(one.rect, entry.rects) || within(two.rect, entry.importedRects))) { covered.push(one.rect, two.rect); continue; }
    const resized = { w: round(two.rect.w - one.rect.w), h: round(two.rect.h - one.rect.h) };
    const alike = entries.find((entry) => entry.kind === 'box_size' && (distance(entry.rects[0], one.rect) < 40 || (near(entry.resized.w, resized.w) && near(entry.resized.h, resized.h))));
    if (alike) { alike.count++; covered.push(...rim(one.rect), ...rim(two.rect)); continue; }
    add({ kind: 'box_size', resized, subject: one.name, selector: one.name, imported_selector: two.name, source: rounded(one.rect), imported: rounded(two.rect), count: 1 }, rim(one.rect), rim(two.rect));
  }
  for (const { source, imported, pairs } of painted.values()) add({ kind: 'box_style', subject: pairs[0][0].name, selector: pairs[0][0].name, imported_selector: pairs[0][1].name, source, imported, count: pairs.length }, pairs.map(([one]) => one.rect), pairs.map(([, two]) => two.rect));

  if (!near(a.height, b.height) && !passed.some((item) => item.moves.some((move) => near(move[1], b.height - a.height)))) {
    if (content.length && !entries.some((entry) => entry.kind === 'position')) content.at(-1).page_height = { source: a.height, imported: b.height };
    else add({ kind: 'page_height', subject: 'page', selector: null, source: a.height, imported: b.height }, []);
  }
  if (a.png && b.png) entries.push(...leftoverPixels(a, b, covered, passed, slack));
  return entries;
}

// Pixels that differ wherever the content around them went, and that no entry
// accounts for: one entry per connected patch, named after what it covers.
function leftoverPixels(a, b, covered, passed, slack) {
  const patches = [];
  for (const [side, from, to] of [['source', a, b], ['imported', b, a]]) {
    const sign = side === 'source' ? 1 : -1;
    const columns = Math.ceil(from.png.width / CELL), rows = Math.ceil(from.png.height / CELL);
    const taken = new Uint8Array(columns * rows), wrong = new Uint32Array(columns * rows);
    const mark = (rect) => {
      for (let y = Math.max(0, Math.floor((rect.y - 4) / CELL)); y <= Math.min(rows - 1, Math.floor((rect.y + rect.h + 4) / CELL)); y++) for (let x = Math.max(0, Math.floor((rect.x - 4) / CELL)); x <= Math.min(columns - 1, Math.floor((rect.x + rect.w + 4) / CELL)); x++) taken[y * columns + x] = 1;
    };
    // Where only one page goes on, its height is the difference.
    if (from.png.height > to.png.height) mark({ x: 0, y: to.png.height, w: from.png.width, h: from.png.height - to.png.height });
    for (const rect of covered) mark(rect);
    const placed = passed.map((item) => ({ rect: side === 'source' ? item.rect : union(item.unit.pairs.map(([, two]) => two.rect)), moves: item.moves.concat(offsetsOfPairs(item.unit)) }))
      .map(({ rect, moves }) => ({ rect, moves: moves.map(([x, y]) => [sign * Math.round(x), sign * Math.round(y)]) }));
    const offsetsAt = Array.from({ length: Math.ceil(rows / 16) }, (_, band) => {
      const top = band * 16 * CELL - 300, bottom = top + 16 * CELL + 600;
      const near = [...placed.filter(({ rect }) => rect.y < bottom && rect.y + rect.h > top), placed.filter(({ rect }) => rect.y + rect.h <= top + 300).at(-1)].filter(Boolean);
      return [...new Map([[0, 0], ...near.flatMap(({ moves }) => moves)].map((move) => [move.join(), move])).values()].slice(0, 24);
    });
    for (let y = 0; y < rows; y++) for (let x = 0; x < columns; x++) if (!taken[y * columns + x]) wrong[y * columns + x] = unlike(from.png, to.png, { x: x * CELL, y: y * CELL, w: CELL, h: CELL }, offsetsAt[Math.floor(y / 16)], slack);
    for (let start = 0; start < wrong.length; start++) {
      if (!wrong[start]) continue;
      const queue = [start];
      let left = columns, right = 0, top = rows, bottom = 0, pixels = 0;
      pixels += wrong[start]; wrong[start] = 0;
      while (queue.length) {
        const cell = queue.pop(), cx = cell % columns, cy = Math.floor(cell / columns);
        left = Math.min(left, cx); right = Math.max(right, cx); top = Math.min(top, cy); bottom = Math.max(bottom, cy);
        for (let ny = Math.max(0, cy - 2); ny <= Math.min(rows - 1, cy + 2); ny++) for (let nx = Math.max(0, cx - 2); nx <= Math.min(columns - 1, cx + 2); nx++) if (wrong[ny * columns + nx]) { pixels += wrong[ny * columns + nx]; wrong[ny * columns + nx] = 0; queue.push(ny * columns + nx); }
      }
      patches.push({ side, pixels, rect: { x: left * CELL, y: top * CELL, w: (right - left + 1) * CELL, h: (bottom - top + 1) * CELL } });
    }
  }
  const overlaps = (p, q) => p.x < q.x + q.w && q.x < p.x + p.w && p.y < q.y + q.h && q.y < p.y + p.h;
  const found = [];
  for (const patch of patches) {
    // The same place on the other page, as far as it moved, is the same patch.
    const twin = found.find((other) => other.side !== patch.side && overlaps(other.rect, { ...patch.rect, x: patch.rect.x - 16, y: patch.rect.y - 16, w: patch.rect.w + 32, h: patch.rect.h + 32 }));
    if (twin) { twin.pixels += patch.pixels; twin.importedRects.push(patch.rect); continue; }
    const look = patch.side === 'source' ? a : b;
    const share = ({ rect }) => { const w = Math.min(rect.x + rect.w, patch.rect.x + patch.rect.w) - Math.max(rect.x, patch.rect.x), h = Math.min(rect.y + rect.h, patch.rect.y + patch.rect.h) - Math.max(rect.y, patch.rect.y); return (w * h) / (rect.w * rect.h + patch.rect.w * patch.rect.h - w * h); };
    const on = [...look.media.map((item) => ({ ...item, label: item.label || item.source })), ...look.words.map((item) => ({ ...item, label: item.text })), ...look.boxes.map((item) => ({ ...item, label: item.name }))].filter((item) => overlaps(item.rect, patch.rect))
      .sort((p, q) => share(q) - share(p))[0];
    const twinOf = on?.source && !on.source.startsWith('svg:') ? passed.find(({ unit }) => unit.kind === 'image' && unit.pairs[0][patch.side === 'source' ? 0 : 1].rect === on.rect) : null;
    const pictures = twinOf ? Object.fromEntries(['source', 'imported'].map((key, i) => [key, { file: twinOf.unit.pairs[0][i].source, natural: twinOf.unit.pairs[0][i].natural }])) : {};
    found.push({ on, side: patch.side, pixels: patch.pixels, kind: 'pixels', ...pictures, subject: on?.label || on?.name || 'page background', selector: patch.side === 'source' ? on?.name ?? null : null, imported_selector: patch.side === 'imported' ? on?.name ?? null : null, rect: rounded(patch.rect), rects: patch.side === 'source' ? [patch.rect] : [], importedRects: patch.side === 'imported' ? [patch.rect] : [] });
  }
  // One element, one entry.
  // One file scaled in the same place with the same style is the same picture:
  // Chromium still draws it a few pixels apart when it layers the pages
  // differently. More than a hundredth of it is something else.
  const kept = [...Map.groupBy(found, (patch) => patch.on).entries()].flatMap(([on, group]) => {
    const pair = on && passed.find(({ unit }) => unit.kind === 'image' && unit.pairs[0].some(({ rect }) => rect === on.rect))?.unit.pairs[0];
    const same = pair && pair[0].bytes && pair[0].bytes === pair[1].bytes && pair[0].fit === pair[1].fit && near(pair[0].rect.w, pair[1].rect.w) && near(pair[0].rect.h, pair[1].rect.h);
    return same && group.reduce((sum, { pixels }) => sum + pixels, 0) < (on.rect.w * on.rect.h) / 100 ? [] : group;
  });
  return [...Map.groupBy(kept, (patch) => `${patch.subject} ${patch.selector ?? patch.imported_selector}`).values()].map((group) => {
    const { side, on, ...first } = group[0];
    return { ...first, id: `pixels|${first.subject}`, count: group.length, pixels: group.reduce((sum, patch) => sum + patch.pixels, 0), rects: group.flatMap((patch) => patch.rects), importedRects: group.flatMap((patch) => patch.importedRects) };
  });
}
const offsetsOfPairs = (unit) => unit.pairs.map(([one, two]) => [two.rect.x - one.rect.x, two.rect.y - one.rect.y]);
