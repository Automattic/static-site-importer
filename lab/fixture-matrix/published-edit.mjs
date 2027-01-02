import { loadFront } from '../import-loop/editor.mjs';

export const playgroundAutoLoginCookie = (url) => ({
  name: 'playground_auto_login_already_happened', value: '1', url: new URL('/', url).href,
});

function locationWithoutHosts(location, base) {
  try {
    const url = new URL(location, base);
    // Login redirects can embed another absolute URL in the query string.
    for (const name of new Set(url.searchParams.keys())) {
      const values = url.searchParams.getAll(name);
      if (!values.some((value) => /^(?:https?:)?\/\//i.test(value))) continue;
      url.searchParams.delete(name);
      for (const value of values) url.searchParams.append(name, /^(?:https?:)?\/\//i.test(value) ? locationWithoutHosts(value, base) : value);
    }
    return `${url.pathname}${url.search}${url.hash}`;
  } catch { return '(invalid Location)'; }
}

async function loadPublishedFront(page, url) {
  const hops = [];
  page.on('response', (response) => {
    const { location } = response.headers();
    if (hops.length >= 4 || response.status() < 300 || response.status() >= 400 || !location) return;
    const request = response.request();
    if (!request.isNavigationRequest() || request.frame() !== page.mainFrame()) return;
    // allHeaders includes Cookie, unlike headers(). Never retain its values.
    const names = request.allHeaders().then(({ cookie }) => cookie
      ? cookie.split(';').map((entry) => entry.split('=', 1)[0].trim()).filter(Boolean) : []
    ).catch(() => null);
    hops.push({ status: response.status(), location: locationWithoutHosts(location, response.url()), names });
  });
  try {
    return await loadFront(page, url);
  } catch (error) {
    if (!error.message.includes('net::ERR_TOO_MANY_REDIRECTS')) throw error;
    const trace = await Promise.all(hops.map(async ({ status, location, names }) => {
      const cookies = await names;
      return `${status} Location ${location} (Cookies sent: ${cookies?.join(', ') || (cookies ? 'none' : 'unknown')})`;
    }));
    throw Object.assign(new Error(`The published page hit net::ERR_TOO_MANY_REDIRECTS; first hops: ${trace.join('; ') || 'none observed'}`), { unmeasured: true, redirectLoop: true });
  }
}

export async function publishedSnapshot(browser, url) {
  // Every view starts as a visitor, without cookies or cache from a prior view.
  const context = await browser.newContext({ viewport: { width: 1280, height: 900 }, reducedMotion: 'reduce' });
  try {
    await context.addCookies([playgroundAutoLoginCookie(url)]);
    const page = await context.newPage();
    const response = await loadPublishedFront(page, url);
    if (await page.locator('#wpadminbar').count()) {
      throw Object.assign(new Error('The published page showed the WordPress admin bar instead of a visitor view'), { unmeasured: true });
    }
    return await readPublishedPage(page, await response.text());
  } finally {
    await context.close();
  }
}

// Snapshot the whole published document, not just the viewport or post body.
// Direct text avoids counting a changed heading again in each of its wrappers.
function readPublishedPage(page, html) {
  return page.evaluate(async (html) => {
    for (const img of document.images) if (img.loading === 'lazy') img.loading = 'eager';
    await Promise.all([document.fonts.ready, ...Array.from(document.images, (img) => img.decode().catch(() => {}))]);
    const result = [];
    const photoPaths = (style) => [...style.backgroundImage.matchAll(/url\("([^"]+)"\)/g)].map(([, url]) => url);
    const backgrounds = new Map();
    for (const el of document.body.querySelectorAll('*')) {
      for (const url of photoPaths(getComputedStyle(el))) {
        if (backgrounds.has(url)) continue;
        const img = new Image();
        img.src = url;
        backgrounds.set(url, img);
      }
    }
    await Promise.all([...backgrounds.values()].map((img) => img.decode().catch(() => {})));
    const path = (src) => src && new URL(src, location.href).pathname;
    const raster = (img) => img?.naturalWidth > 0 && !/\.svgz?(?:[?#]|$)|^data:image\/svg/i.test(img.currentSrc || img.src);
    // Keep image occurrences even in a hidden slide, for matching editor
    // blocks to their published copies. They are not layout comparison boxes.
    const servedImages = [...new DOMParser().parseFromString(html, 'text/html').images].map((img) => path(img.getAttribute('src')));
    const images = [];
    const walk = (el, key, clip, hidden = false) => {
      const tag = el.localName;
      if (['script', 'style', 'noscript', 'template'].includes(tag)) return;
      const style = getComputedStyle(el);
      hidden ||= style.display === 'none' || style.contentVisibility === 'hidden' || style.opacity === '0';
      if (tag === 'img') images.push({ key, src: path(el.src), alt: el.alt,
        templatePart: Boolean(el.closest('.wp-block-template-part')) });
      const rect = el.getBoundingClientRect();
      const visibleSize = (box) => [Math.min(box.right, clip.right) - Math.max(box.left, clip.left),
        Math.min(box.bottom, clip.bottom) - Math.max(box.top, clip.top)];
      const onPage = (box, min = 0) => visibleSize(box).every((side) => side > min);
      const clipped = style.clipPath === 'inset(50%)' || /^rect\(0px, 0px, 0px, 0px\)$/.test(style.clip);
      hidden ||= clipped;
      const text = hidden ? '' : Array.from(el.childNodes).filter((node) => node.nodeType === Node.TEXT_NODE && /\S/.test(node.data)).map((node) => {
        const range = document.createRange();
        range.selectNodeContents(node);
        const bounds = range.getBoundingClientRect();
        if (!onPage(bounds)) return '';
        // A display:contents wrapper can paint text despite having no box.
        if (!rect.width && style.visibility === 'visible') {
          result.push({ key: `${key}/text:${Array.prototype.indexOf.call(el.childNodes, node)}`, tag, text: node.data.trim(),
            box: [bounds.left + scrollX, bounds.top + scrollY, bounds.width, bounds.height] });
        }
        return node.data;
      }).join('').replace(/\s+/g, ' ').trim();
      if (!hidden && style.visibility === 'visible' && onPage(rect)) {
        const label = el.innerText?.replace(/\s+/g, ' ').trim();
        let paintedLabel = false;
        if (label && /^(h[1-6]|p|a|button)$/.test(tag)) {
          const range = document.createRange();
          range.selectNodeContents(el);
          paintedLabel = Array.from(range.getClientRects()).some((bounds) => onPage(bounds, 1));
        }
        const address = el.getAttribute('href') || (tag === 'button' && el.getAttribute('formaction'));
        const urls = photoPaths(style);
        const box = [rect.left + scrollX, rect.top + scrollY, rect.width, rect.height];
        const templatePart = Boolean(el.closest('.wp-block-template-part'));
        result.push({ key, tag, text, label, box,
          selectable: onPage(rect, 1) && Boolean(paintedLabel) && !el.closest('.screen-reader-text,.sr-only,[inert]'),
          lowPriority: Boolean(el.closest('[class*="skip" i]')) || /^skip\s+to\b/i.test(label) || !/\s/.test(label),
          button: tag === 'button' || el.getAttribute('role') === 'button' || el.classList.contains('wp-block-button__link'),
          href: address && !/^javascript:/i.test(address.trim()) ? new URL(address, location.href).href : undefined,
          src: tag === 'img' ? path(el.currentSrc || el.src) : undefined,
          loaded: tag === 'img' ? el.naturalWidth > 0 : undefined,
          dimensions: tag === 'img' ? [el.naturalWidth, el.naturalHeight] : undefined,
          photo: tag === 'img' && raster(el) && onPage(rect, 79.99), templatePart });
        urls.forEach((url, index) => {
          const image = backgrounds.get(url);
          result.push({ key: `${key}/background:${index}`, tag: 'background', text: '', box, src: path(url),
            dimensions: [image.naturalWidth, image.naturalHeight], loaded: image.naturalWidth > 0,
            photo: raster(image) && onPage(rect, 79.99), templatePart });
        });
      }
      const counts = new Map();
      for (const child of el.children) {
        const name = child.localName;
        const at = (counts.get(name) ?? 0) + 1;
        counts.set(name, at);
        // Positioned layers can escape an unpositioned overflow ancestor.
        const position = getComputedStyle(child).position;
        const clips = !['inline', 'contents'].includes(style.display) && position !== 'fixed' &&
          (position !== 'absolute' || style.position !== 'static');
        const limit = (axis) => clips && style[axis] !== 'visible';
        walk(child, `${key}/${name}:${at}`, {
          left: limit('overflowX') ? Math.max(clip.left, rect.left) : clip.left,
          right: limit('overflowX') ? Math.min(clip.right, rect.right) : clip.right,
          top: limit('overflowY') ? Math.max(clip.top, rect.top) : clip.top,
          bottom: limit('overflowY') ? Math.min(clip.bottom, rect.bottom) : clip.bottom,
        }, hidden);
      }
    };
    walk(document.body, 'body', { left: 0, right: innerWidth, top: 0, bottom: document.documentElement.scrollHeight });
    return { elements: result, images, servedImages };
  }, html).then(({ elements, images, servedImages }) => Object.assign(elements, { images, servedImages }));
}

const ancestor = (parent, child) => child.startsWith(`${parent}/`);
const close = (a, b) => Math.abs(a - b) <= 1;
const normalize = (text) => text?.replace(/\s+/g, ' ').trim();
export const pictureFile = (path) => path?.replace(/-\d+x\d+(?=\.\w+$)/, '');

// A filename can be shared by a hidden slide and a visible article image.
// Match the occurrence before filtering out any hidden or inert copies.
export function pictureOccurrence(picture, originals, candidates) {
  const sameFile = (image) => pictureFile(image.src) === pictureFile(picture.src);
  const old = originals.filter(sameFile);
  const next = candidates.filter(sameFile);
  const sameAlt = (image) => image.alt === picture.alt;
  const named = next.filter(sameAlt);
  if (named.length === 1 && old.filter(sameAlt).length === 1) return named[0];
  if (old.length === next.length) return next[old.indexOf(picture)];
}
const describe = ({ tag, text, src }) => `<${tag}>${text ? ` “${text.slice(0, 60)}”` : src ? ` (${src.split('/').pop()})` : ''}`;
const right = ([x, , width]) => x + width;
const bottom = ([, y, , height]) => y + height;
const overlap = (a, b) => [Math.min(right(a), right(b)) - Math.max(a[0], b[0]), Math.min(bottom(a), bottom(b)) - Math.max(a[1], b[1])];
const outside = ([x, , width]) => Math.max(0, -x, x + width - 1280);

export function checkPublishedEdit(before, after, edit) {
  const old = new Map(before.map((el) => [el.key, el]));
  const next = new Map(after.map((el) => [el.key, el]));
  let target;
  if (edit?.picture) {
    const was = old.get(edit.key);
    const now = next.get(edit.key);
    const matches = (src) => Boolean(edit.path) && pictureFile(src) === pictureFile(edit.path);
    if (!edit.path || pictureFile(edit.path) === pictureFile(edit.original)) throw new Error('the saved block did not acquire a new picture address');
    if (!was || pictureFile(was.src) !== pictureFile(edit.original) && pictureFile(before.images?.find((el) => el.key === edit.key)?.src) !== pictureFile(edit.original)) {
      throw new Error('the editor block did not match the original published picture');
    }
    if (!now?.loaded || !matches(now.src)) {
      const image = after.images?.find((el) => el.key === edit.key);
      if (matches(image?.src)) throw new Error(now?.loaded
        ? `the selected image element had the new address but the browser still drew ${now.src.split('/').pop()}`
        : 'the selected image element had the new address but the picture was no longer drawn in its original location');
      if (after.servedImages?.some(matches)) throw new Error('the published HTML contained the replacement address but it was not drawn at the selected picture');
      throw new Error('the published markup did not contain the saved replacement address at the selected picture');
    }
    target = now;
  } else if (edit) {
    const candidates = after.filter((el) => {
      const was = old.get(el.key);
      if (!was || (edit.key && edit.key !== el.key)) return false;
      const suffixLength = edit.marker.length + 1;
      return el.tag === edit.tag && el.label?.slice(0, -suffixLength) === was.label &&
        el.label?.slice(-suffixLength).toLowerCase() === ` ${edit.marker.toLowerCase()}` &&
        was.label === normalize(edit.label) &&
        (edit.href ? el.href === edit.href && was.href !== el.href : el.href === was.href);
    });
    if (candidates.length !== 1) throw new Error(`the published page did not show exactly one intended ${edit.href ? 'label and address change' : 'text edit'}`);
    [target] = candidates;
  }
  const original = target && old.get(target.key);
  const grew = target && !edit.path ? Math.max(0, target.box[3] - original.box[3]) : 0;
  const wraps = grew ? before.filter((el) => ancestor(el.key, original.key)) : [];
  // Read the alignment from the boxes: a bottom-aligned text run moves up
  // when it grows, a centered one moves half as far, and a top-aligned one
  // stays put. Only siblings inside that aligned container share its shift.
  const topShift = grew ? Math.min(0, Math.max(-grew, target.box[1] - original.box[1])) : 0;
  const section = wraps.findLast((el) => {
    const now = next.get(el.key);
    return now && now.box[1] < el.box[1] - 1;
  });
  const aligned = section && old.get(section.key.slice(0, section.key.lastIndexOf('/')));
  const container = aligned ?? wraps.at(-1);
  const sectionAfter = container && next.get(container.key);
  const sectionGrowth = sectionAfter ? sectionAfter.box[1] + sectionAfter.box[3] - container.box[1] - container.box[3] : grew;
  const boxText = (box) => `[${box.map((n) => Number(n.toFixed(2))).join(', ')}]`;
  if (edit?.path && !original.box.every((side, i) => close(side, target.box[i]))) {
    throw new Error(`the published picture moved or resized (${boxText(original.box)} → ${boxText(target.box)})`);
  }
  const wider = target && !edit.path ? Math.max(0, target.box[2] - original.box[2]) : 0;
  const parents = wider > 1 ? before.filter((el) => ancestor(el.key, target.key)) : [];
  const row = parents.findLast((el) => /^(section|article|header|footer|nav|aside|main)$/.test(el.tag)) ?? parents[0];
  const horizontal = wider > 1 ? [[original, target]] : [];
  for (const was of before) {
    if (was.key === target?.key) continue;
    const now = next.get(was.key);
    if (!now) throw new Error(`${describe(was)} was no longer visible`);
    const inside = target && ancestor(target.key, was.key);
    const wrapsTarget = target && ancestor(was.key, target.key);
    const local = container && ancestor(container.key, was.key);
    const shift = now.box[1] - was.box[1];
    const follows = grew && was.box[1] >= original.box[1] + original.box[3] - 1;
    const locallyAligned = local && (topShift < -1
      ? shift >= topShift - 1 && shift <= (follows ? grew + topShift : 0) + 1
      : follows && close(shift, grew));
    const downstream = !local && follows && sectionGrowth > 0 && sectionGrowth <= grew + 1 && close(shift, sectionGrowth) &&
      (!container || was.box[1] >= container.box[1] + container.box[3] - 1);
    // The edited inline text can be inside a span or strong; ignore only its
    // marker and allow its own geometry to change, not that of sibling runs.
    const editedRun = inside && edit.marker && now.text !== was.text && normalize(now.text) === normalize(`${was.text} ${edit.marker}`);
    if ((!editedRun && was.text !== now.text) || was.href !== now.href || was.src !== now.src || was.loaded !== now.loaded) throw new Error(`${describe(was)} changed on the published page`);
    const inRow = row && (was.key === row.key || ancestor(row.key, was.key));
    const dx = now.box[0] - was.box[0];
    const dw = now.box[2] - was.box[2];
    // A stretched child wrapper can share both edges of a growing parent
    // even when it is below the edit; its own content must still stay put.
    const stretched = inRow && !was.text && !was.src && !was.selectable && parents.some((parent) => {
      const expanded = next.get(parent.key);
      return expanded && ancestor(parent.key, was.key) && close(parent.box[0], was.box[0]) &&
        close(right(parent.box), right(was.box)) && close(expanded.box[0], now.box[0]) && close(right(expanded.box), right(now.box));
    });
    const widens = inRow && (wrapsTarget || stretched) && dw >= -1 && dw <= wider + 1;
    const pushesRight = inRow && !inside && !wrapsTarget && was.box[0] >= right(original.box) - 1 &&
      overlap(original.box, was.box)[1] > 1 && dx >= -1 && dx <= wider + 1;
    if (wider > 1 && (editedRun || (pushesRight && dx > 1) || (widens && dw > 1))) horizontal.push([was, now]);
    if (!editedRun && (!(close(dx, 0) || pushesRight) || !(close(dw, 0) || widens) ||
      !(close(shift, 0) || locallyAligned || downstream || (wrapsTarget && grew && shift >= topShift - 1 && shift <= 1)) ||
      !(close(now.box[3], was.box[3]) || (wrapsTarget && grew && close(now.box[3], was.box[3] + grew))))) {
      throw new Error(`${describe(was)} moved or resized on the published page (${boxText(was.box)} → ${boxText(now.box)}${target ? `; edited box ${boxText(original.box)} → ${boxText(target.box)}` : ''})`);
    }
  }
  for (const [was, now] of horizontal) {
    if (outside(now.box) > outside(was.box) + 1) throw new Error(`${describe(now)} extended outside the page`);
    // Ignore intentional layering, such as a label on top of a photo, but
    // never allow previously separate content to start intersecting.
    for (const other of before) {
      if (was.key === other.key || ancestor(was.key, other.key) || ancestor(other.key, was.key)) continue;
      const painted = other.text || other.src || other.selectable;
      if (!painted) continue;
      const prior = overlap(was.box, other.box);
      const later = overlap(now.box, next.get(other.key).box);
      if (later.every((side) => side > 1) && prior.some((side) => side <= 1)) {
        throw new Error(`${describe(now)} overlapped ${describe(other)} on the published page`);
      }
    }
  }
  for (const now of after) if (!old.has(now.key)) throw new Error(`${describe(now)} became visible on the published page`);
}
