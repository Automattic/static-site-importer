import { loadFront } from '../import-loop/editor.mjs';

// Snapshot the whole published document, not just the viewport or post body.
// Direct text avoids counting a changed heading again in each of its wrappers.
export async function publishedSnapshot(page, url) {
  await loadFront(page, url);
  return page.evaluate(async () => {
    for (const img of document.images) if (img.loading === 'lazy') img.loading = 'eager';
    await Promise.all([document.fonts.ready, ...Array.from(document.images, (img) => img.decode().catch(() => {}))]);
    const result = [];
    const walk = (el, key, transparent) => {
      const tag = el.localName;
      if (['script', 'style', 'noscript', 'template'].includes(tag)) return;
      const style = getComputedStyle(el);
      if (style.display === 'none' || style.contentVisibility === 'hidden') return;
      const hidden = transparent || style.opacity === '0';
      if (hidden) return;
      const rect = el.getBoundingClientRect();
      const onPage = (box) => box.width && box.height && box.right > 0 && box.left < innerWidth && box.bottom > 0;
      const text = Array.from(el.childNodes).filter((node) => node.nodeType === Node.TEXT_NODE && /\S/.test(node.data)).map((node) => {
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
      if (style.visibility === 'visible' && onPage(rect)) {
        result.push({ key, tag, text, label: el.innerText?.replace(/\s+/g, ' ').trim(),
          box: [rect.left + scrollX, rect.top + scrollY, rect.width, rect.height],
          href: tag === 'a' ? el.href : undefined,
          src: tag === 'img' ? new URL(el.currentSrc || el.src, location.href).pathname : undefined,
          loaded: tag === 'img' ? el.naturalWidth > 0 : undefined });
      }
      const counts = new Map();
      for (const child of el.children) {
        const name = child.localName;
        const at = (counts.get(name) ?? 0) + 1;
        counts.set(name, at);
        walk(child, `${key}/${name}:${at}`, hidden);
      }
    };
    walk(document.body, 'body', false);
    return result;
  });
}

const ancestor = (parent, child) => child.startsWith(`${parent}/`);
const close = (a, b) => Math.abs(a - b) <= 1;
const normalize = (text) => text?.replace(/\s+/g, ' ').trim();
const pictureFile = (path) => path?.replace(/-\d+x\d+(?=\.\w+$)/, '');
const describe = ({ tag, text, src }) => `<${tag}>${text ? ` “${text.slice(0, 60)}”` : src ? ` (${src.split('/').pop()})` : ''}`;

export function checkPublishedEdit(before, after, edit) {
  const old = new Map(before.map((el) => [el.key, el]));
  const next = new Map(after.map((el) => [el.key, el]));
  let target;
  if (edit) {
    const candidates = after.filter((el) => {
      const was = old.get(el.key);
      if (!was) return false;
      if (edit.path) return el.tag === 'img' && el.loaded && pictureFile(was.src) === pictureFile(edit.original) && pictureFile(el.src) === pictureFile(edit.path) && pictureFile(el.src) !== pictureFile(was.src);
      return el.tag === edit.tag && el.label?.includes(edit.marker) && !was.label?.includes(edit.marker) &&
        normalize(el.label.replace(edit.marker, '')) === was.label && was.label === normalize(edit.label) &&
        (!edit.href || (el.href === edit.href && was.href !== el.href));
    });
    if (candidates.length !== 1) throw new Error(`the published page did not show exactly one intended ${edit.path ? 'picture replacement' : edit.href ? 'label and address change' : 'text edit'}`);
    [target] = candidates;
  }
  const original = target && old.get(target.key);
  const grew = target && !edit.path ? Math.max(0, target.box[3] - original.box[3]) : 0;
  for (const was of before) {
    if (was.key === target?.key) continue;
    const now = next.get(was.key);
    if (!now) throw new Error(`${describe(was)} was no longer visible`);
    const inside = target && ancestor(target.key, was.key);
    const wraps = target && ancestor(was.key, target.key);
    const follows = grew && was.box[1] >= original.box[1] + original.box[3] - 1;
    // The edited inline text can be inside a span or strong; ignore only its
    // marker and allow its own geometry to change, not that of sibling runs.
    const editedRun = inside && edit.marker && now.text.includes(edit.marker) && now.text.replace(edit.marker, '').trim() === was.text;
    if ((!editedRun && was.text !== now.text) || was.href !== now.href || was.src !== now.src || was.loaded !== now.loaded) throw new Error(`${describe(was)} changed on the published page`);
    if (!editedRun && (!close(now.box[0], was.box[0]) || !close(now.box[2], was.box[2]) ||
      !(close(now.box[1], was.box[1]) || (follows && close(now.box[1], was.box[1] + grew))) ||
      !(close(now.box[3], was.box[3]) || (wraps && grew && close(now.box[3], was.box[3] + grew))))) {
      throw new Error(`${describe(was)} moved or resized on the published page`);
    }
  }
  for (const now of after) if (!old.has(now.key)) throw new Error(`${describe(now)} became visible on the published page`);
}
