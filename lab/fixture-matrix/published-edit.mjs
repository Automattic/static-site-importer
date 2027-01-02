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

export async function publishedSnapshot(browser, url, edit, { pictureTargets = false } = {}) {
  // Every view starts as a visitor, without cookies or cache from a prior view.
  const context = await browser.newContext({ viewport: { width: 1280, height: 900 }, reducedMotion: 'reduce' });
  try {
    await context.addCookies([playgroundAutoLoginCookie(url)]);
    const page = await context.newPage();
    const response = await loadPublishedFront(page, url);
    if (await page.locator('#wpadminbar').count()) {
      throw Object.assign(new Error('The published page showed the WordPress admin bar instead of a visitor view'), { unmeasured: true });
    }
    return await readPublishedPage(page, await response.text(), edit, pictureTargets);
  } finally {
    await context.close();
  }
}

// Snapshot the whole published document, not just the viewport or post body.
// Direct text avoids counting a changed heading again in each of its wrappers.
function readPublishedPage(page, html, edit, pictureTargets) {
  return page.evaluate(async ({ html, edit, pictureTargets }) => {
    const settle = async () => {
      for (const img of document.images) if (img.loading === 'lazy') img.loading = 'eager';
      // Include offscreen images and acquire fonts for the new glyphs before measuring.
      document.body.getBoundingClientRect();
      await Promise.all([document.fonts.ready, ...Array.from(document.images, (img) => img.decode().catch(() => {}))]);
      await new Promise((resolve) => requestAnimationFrame(() => requestAnimationFrame(resolve)));
    };
    await settle();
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
    const decodeBackgrounds = () => Promise.all([...backgrounds.values()].map((img) => img.decode().catch(() => {})));
    await decodeBackgrounds();
    const path = (src) => src && new URL(src, location.href).pathname;
    const raster = (img) => img?.naturalWidth > 0 && !/\.svgz?(?:[?#]|$)|^data:image\/svg/i.test(img.currentSrc || img.src);
    // Keep image occurrences even in a hidden slide, for matching editor
    // blocks to their published copies. They are not layout comparison boxes.
    const servedImages = [...new DOMParser().parseFromString(html, 'text/html').images].map((img) => path(img.getAttribute('src')));
    const nodes = new Map();
    const visibleRuns = new Set();
    const markerRanges = new Map();
    const visibleMarkers = new Set();
    const pictureBoxes = new Map();
    const result = [];
    const images = [];
    // Some generated templates unwrap the Post Content block into their main.
    const content = document.querySelector('.wp-block-post-content') ? '.wp-block-post-content' : 'main, [role="main"]';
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
      const visible = !hidden && el.checkVisibility({ opacityProperty: true, visibilityProperty: true });
      const closed = el.matches('details:not([open])');
      const paintsText = !closed && (visible || (!hidden && style.display === 'contents' && style.visibility === 'visible'));
      const text = !paintsText ? '' : Array.from(el.childNodes).filter((node) => node.nodeType === Node.TEXT_NODE && /\S/.test(node.data)).map((node) => {
        const range = document.createRange();
        range.selectNodeContents(node);
        const bounds = range.getBoundingClientRect();
        if (!onPage(bounds)) return '';
        visibleRuns.add(node);
        const marker = markerRanges.get(node);
        if (marker && Array.from(marker.getClientRects()).some((box) => onPage(box))) visibleMarkers.add(node);
        // A display:contents wrapper can paint text despite having no box.
        if (!rect.width && style.visibility === 'visible') {
          result.push({ key: `${key}/text:${Array.prototype.indexOf.call(el.childNodes, node)}`, tag, text: node.data.trim(),
            box: [bounds.left + scrollX, bounds.top + scrollY, bounds.width, bounds.height] });
        }
        return node.data;
      }).join('').replace(/\s+/g, ' ').trim();
      if (visible && onPage(rect)) {
        nodes.set(key, el);
        const label = el.innerText?.replace(/\s+/g, ' ').trim();
        let paintedLabel = false;
        if (label && /^(h[1-6]|p|a|button)$/.test(tag)) {
          const range = document.createRange();
          range.selectNodeContents(el);
          paintedLabel = Array.from(range.getClientRects()).some((bounds) => onPage(bounds, 1));
        }
        const address = el.getAttribute('href') || (tag === 'button' && el.getAttribute('formaction'));
        const blockType = (node) => {
          const name = [...node.classList].find((name) => /^wp-block-[a-z0-9-]+$/.test(name));
          if (name === 'wp-block-navigation-item') return node.classList.contains('has-child') ? 'core/navigation-submenu' : 'core/navigation-link';
          return name && `core/${name.slice('wp-block-'.length)}`;
        };
        const groupLink = tag === 'a' && Boolean(el.querySelector('article,section,div,h1,h2,h3,h4,h5,h6,p,.wp-block-group'));
        const owners = [];
        if (address) {
          if (groupLink && !blockType(el)) {
            const child = el.querySelector(':scope > [class*="wp-block-"]');
            if (child && blockType(child)) owners.push(blockType(child));
          }
          for (let node = el; node && owners.length < 2; node = node.parentElement) {
            const type = blockType(node) ?? ({ p: 'core/paragraph', li: 'core/list-item', h1: 'core/heading', h2: 'core/heading', h3: 'core/heading', h4: 'core/heading', h5: 'core/heading', h6: 'core/heading' })[node.localName];
            if (type) owners.push(type);
          }
        }
        const urls = photoPaths(style);
        const box = [rect.left + scrollX, rect.top + scrollY, rect.width, rect.height];
        const templatePart = Boolean(el.closest('.wp-block-template-part'));
        result.push({ key, tag, text, label, box, paintedLabel,
          selectable: onPage(rect, 1) && Boolean(paintedLabel) && !el.closest('.screen-reader-text,.sr-only,[inert]'),
          postContent: Boolean(el.closest(content)) && !el.closest('.wp-block-navigation, .wp-block-template-part, nav'),
          button: tag === 'button' || el.getAttribute('role') === 'button' || el.classList.contains('wp-block-button__link'),
          href: address && !/^javascript:/i.test(address.trim()) ? new URL(address, location.href).href : undefined,
          groupLink, ownerType: owners[0] ?? (groupLink ? 'unidentified card/group' : `${tag} (unidentified)`), parentType: owners[1],
          src: tag === 'img' ? path(el.currentSrc || el.src) : undefined,
          loaded: tag === 'img' ? el.naturalWidth > 0 : undefined,
          dimensions: tag === 'img' ? [el.naturalWidth, el.naturalHeight] : undefined,
          photo: tag === 'img' && raster(el) && onPage(rect, 79.99), templatePart });
        if (pictureTargets && (tag === 'img' || urls.length)) {
          pictureBoxes.set(key, [Math.max(rect.left, clip.left) + scrollX, Math.max(rect.top, clip.top) + scrollY, ...visibleSize(rect)]);
        }
        urls.forEach((url, index) => {
          const image = backgrounds.get(url);
          result.push({ key: `${key}/background:${index}`, tag: 'background', text: '', box, src: path(url),
            dimensions: image && [image.naturalWidth, image.naturalHeight], loaded: image?.naturalWidth > 0,
            photo: raster(image) && onPage(rect, 79.99), templatePart });
        });
      }
      const counts = new Map();
      const summary = closed && el.querySelector(':scope > summary');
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
        }, hidden || (closed && child !== summary));
      }
    };
    const scan = () => walk(document.body, 'body', { left: 0, right: innerWidth, top: 0, bottom: document.documentElement.scrollHeight });
    scan();
    if (pictureTargets) {
      // Only another published picture can disqualify a candidate; an editor
      // overlay alone must not hide a click failure. Check paint order in the
      // visitor view, not DOM order or the editor's block wrappers.
      const photos = result.filter(({ photo }) => photo);
      const elementKey = ({ key }) => key.split('/background:')[0];
      const owner = (photo) => nodes.get(elementKey(photo));
      for (const photo of photos) {
        const [x, y, w, h] = pictureBoxes.get(elementKey(photo));
        const others = photos.filter((other) => {
          if (other === photo || owner(other) === owner(photo)) return false;
          const [a, b, c, d] = other.box;
          return x < a + c && a < x + w && y < b + d && b < y + h;
        });
        if (!others.length) continue;
        const element = owner(photo);
        // Sample the same grid used for canvas selection. If any point is
        // exposed or ambiguous, still try the picture rather than assume.
        const rows = Array.from({ length: 12 }, (_, i) => y + h * (i + 0.5) / 12);
        photo.covered = rows.every((py) => {
          if (py < scrollY || py >= scrollY + innerHeight) window.scrollTo({ top: py - innerHeight / 2, behavior: 'instant' });
          return Array.from({ length: 12 }, (_, i) => x + w * (i + 0.5) / 12).every((px) => {
            const stack = document.elementsFromPoint(px - scrollX, py - scrollY);
            const at = stack.indexOf(element);
            return at > 0 && others.some((other) => {
              const above = owner(other);
              const index = stack.indexOf(above);
              return index >= 0 && index < at && !above.contains(element) && above.checkVisibility({ opacityProperty: true, visibilityProperty: true });
            });
          });
        });
      }
    }
    let expectationError;
    let hiddenText = false;

    if (edit?.picture) {
      const [key, layer] = edit.key.split('/background:');
      const el = nodes.get(key);
      if (!el) expectationError = 'the original picture was not visible when preparing the expected page';
      else if (layer !== undefined) {
        const style = getComputedStyle(el).backgroundImage;
        let index = 0;
        el.style.backgroundImage = style.replace(/url\("[^"]+"\)/g, (url) => index++ === Number(layer) ? `url(${JSON.stringify(edit.url)})` : url);
        const img = new Image();
        img.src = edit.url;
        backgrounds.set(img.src, img);
        await decodeBackgrounds();
      } else {
        el.closest('picture')?.querySelectorAll('source').forEach((source) => source.remove());
        el.removeAttribute('srcset');
        el.src = edit.url;
      }
    } else if (edit) {
      const normalized = (text) => text?.replace(/\s+/g, ' ').trim().toLowerCase();
      const target = result.find((item) => item.key === edit.key);
      if (!target) expectationError = 'the original label was not visible when preparing the expected page';
      else {
        const copies = result.filter((item) => item.paintedLabel && item.tag === target.tag && item.href === target.href &&
          (!edit.postContentOnly || item.postContent) && normalized(item.label) === normalized(target.label));
        const targets = edit.duplicateLabelInEditor ? [target] : copies;
        for (const item of targets) {
          const el = nodes.get(item.key);
          const walker = document.createTreeWalker(el, NodeFilter.SHOW_TEXT);
          const runs = [];
          for (let node = walker.nextNode(); node; node = walker.nextNode()) {
            if (visibleRuns.has(node)) runs.push(node);
          }
          const { caret } = edit;
          const matching = runs.filter((node) => normalized(node.data) === normalized(caret.text));
          const run = matching.filter((node) => node.parentElement.localName === caret.tag)[caret.occurrence ?? 0] ?? matching[caret.occurrence ?? 0];
          if (!run) {
            hiddenText = true;
            break;
          }
          const offset = run.data === caret.text ? caret.offset : run.data.match(/\S+/).index + run.data.match(/\S+/)[0].length;
          run.insertData(offset, ` ${edit.marker}`);
          const marker = document.createRange();
          marker.setStart(run, offset + 1);
          marker.setEnd(run, offset + 1 + edit.marker.length);
          markerRanges.set(run, marker);
          if (edit.href) el.setAttribute(el.localName === 'button' ? 'formaction' : 'href', edit.href);
        }
      }
    }
    if (edit && !expectationError && !hiddenText) {
      await settle();
      result.length = 0;
      images.length = 0;
      visibleRuns.clear();
      scan();
      if (edit.marker) hiddenText = !markerRanges.size || visibleMarkers.size !== markerRanges.size;
    }
    return { elements: result, images, servedImages, expectationError, hiddenText };
  }, { html, edit, pictureTargets }).then(({ elements, images, servedImages, expectationError, hiddenText }) => {
    if (expectationError) throw Object.assign(new Error(expectationError), { unmeasured: true });
    return hiddenText ? null : Object.assign(elements, { images, servedImages });
  });
}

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
export function checkPublishedPicture(before, after, edit) {
  const was = before.find((el) => el.key === edit.key);
  const now = after.find((el) => el.key === edit.key);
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
}

export function checkPublishedEdit(expected, after, edit) {
  const boxText = (box) => `[${box.map((n) => Number(n.toFixed(2))).join(', ')}]`;
  if (edit?.marker) {
    // The marker was absent from the baseline; adjacent direct text can
    // concatenate across a <br> or an inline wrapper in the snapshot.
    const word = new RegExp(edit.marker, 'gi');
    const locations = (page) => page.flatMap((el, index) => [...(el.text ?? '').matchAll(word)].map(() => ({ index, key: el.key })));
    const wanted = locations(expected);
    const found = locations(after);
    if (!wanted.length || wanted.length !== found.length || wanted.some((item, index) => item.index !== found[index].index)) {
      const where = (items) => items.length ? ` at ${items.map(({ key }) => key).join(', ')}` : ' in no visible element';
      throw new Error(`the published page showed “${edit.marker}” ${found.length === 1 ? '1 time' : `${found.length} times`}${where(found)}; expected ${wanted.length}${where(wanted)}`);
    }
  }
  // The visible sequence excludes hidden nodes, as well as IDs and classes.
  // Raw DOM paths are retained for targeting and diagnostics, not equality.
  for (const [index, was] of expected.entries()) {
    const now = after[index];
    if (!now || now.tag !== was.tag) throw new Error(`${describe(was)} was not visible in its expected order on the published page`);
    const src = (el) => edit?.picture && el.key === edit.key ? pictureFile(el.src) : el.src;
    if (was.href !== now.href) throw new Error(`${describe(was)} had a different address from the expected page`);
    if (was.text !== now.text || src(was) !== src(now) || was.loaded !== now.loaded) {
      throw new Error(`${describe(was)} changed on the published page compared with the expected page`);
    }
    if (was.box.some((side, i) => Math.abs(side - now.box[i]) > 1)) {
      throw new Error(`${describe(was)} moved or resized on the published page (expected ${boxText(was.box)}, found ${boxText(now.box)})`);
    }
  }
  if (after.length > expected.length) throw new Error(`${describe(after[expected.length])} unexpectedly became visible on the published page`);
}
