// What makes a page unusable in the block editor although it is published
// right, from one look (exact-look.mjs readLook) at each side at one width:
// text that cannot be read, a placeholder where the page shows none, and a
// canvas of another height. Smaller differences are editor_visual's, which
// counts for `solved` only; these are findings, so they block.
import { commonSequence } from './exact-look.mjs';

// The editor's height may differ from the page's by this share of the taller
// one. WP Codebox judges the generated sites' editor by the same limit
// (presentation-dimension-drift-threshold, "other height" in their score).
export const EDITOR_HEIGHT_LIMIT = 0.01;
// WCAG asks for 3:1 of large text. Under 2:1 the text is close to gone; what
// lies between is a difference of degree, left to editor_visual.
const READABLE = 3, UNREADABLE = 2;

const luminance = (rgb) => {
  const [r, g, b] = rgb.map((value) => { const c = value / 255; return c <= 0.04045 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4; });
  return 0.2126 * r + 0.7152 * g + 0.0722 * b;
};
const ratio = (a, b) => (Math.max(a, b) + 0.05) / (Math.min(a, b) + 0.05);
const median = (values) => [...values].sort((a, b) => a - b)[Math.floor(values.length / 2)];

// The contrast of a word with what is painted around it: the middle value of
// the pixels on the rim of its box, so letters that touch the rim do not count
// and a photo behind it gives its usual brightness. Null outside the picture.
export function contrastOf({ rect, look }, png) {
  const left = Math.floor(rect.x) - 1, top = Math.floor(rect.y) - 1, right = Math.ceil(rect.x + rect.w), bottom = Math.ceil(rect.y + rect.h), rim = [];
  const add = (x, y) => { if (x >= 0 && y >= 0 && x < png.width && y < png.height) { const i = (y * png.width + x) * 4; rim.push([png.data[i], png.data[i + 1], png.data[i + 2]]); } };
  for (let x = left; x <= right; x++) { add(x, top); add(x, bottom); }
  for (let y = top + 1; y < bottom; y++) { add(left, y); add(right, y); }
  if (!rim.length) return null;
  const behind = [0, 1, 2].map((c) => median(rim.map((pixel) => pixel[c])));
  const [r, g, b, alpha] = look.color.split(',').map(Number), cover = (alpha / 255) * look.opacity;
  return ratio(luminance([r, g, b].map((value, c) => value * cover + behind[c] * (1 - cover))), luminance(behind));
}

// `front` and `canvas` are looks with their pictures; the canvas also lists its
// `placeholders` ({ text, block, rect }). Returns [{ check, subject, evidence }].
export function editorBreakage(front, canvas) {
  const found = [], round = (n) => Math.round(n * 100) / 100;
  const words = commonSequence(front.words.map(({ text }) => text), canvas.words.map(({ text }) => text)).map(([i, j]) => [front.words[i], canvas.words[j]]);
  const lost = new Map();
  for (const [page, edited] of words) {
    const before = contrastOf(page, front.png), after = contrastOf(edited, canvas.png);
    if (before === null || after === null || before < READABLE || after >= UNREADABLE) continue;
    const entry = lost.get(page.block) ?? { text: [], frontend: before, editor: after, rect: edited.rect, selector: edited.name };
    entry.text.push(page.text);
    lost.set(page.block, entry);
  }
  if (lost.size) found.push({ check: 'editor_unreadable_text', subject: 'editor_unreadable_text', evidence: { count: lost.size, texts: [...lost.values()].slice(0, 10).map(({ text, frontend, editor, ...rest }) => ({ text: text.join(' ').slice(0, 120), contrast: { frontend: round(frontend), editor: round(editor) }, ...rest })) } });
  if (canvas.placeholders.length) found.push({ check: 'editor_placeholder', subject: 'editor_placeholder', evidence: { count: canvas.placeholders.length, placeholders: canvas.placeholders.slice(0, 10) } });
  const share = Math.abs(canvas.height - front.height) / Math.max(canvas.height, front.height);
  // A section that grew can hide behind one that shrank: text in between is
  // then out of place by more than the page's own height is.
  const moved = words.map(([page, edited]) => ({ by: edited.rect.y - page.rect.y, word: page })).find(({ by }) => Math.abs(by) > EDITOR_HEIGHT_LIMIT * Math.max(canvas.height, front.height));
  if (share > EDITOR_HEIGHT_LIMIT || moved) {
    found.push({ check: 'editor_height', subject: 'editor_height', evidence: { frontend: front.height, editor: canvas.height, measure: { value: Math.round(Math.max(share, moved ? Math.abs(moved.by) / Math.max(canvas.height, front.height) : 0) * 1e4) / 1e4, limit: EDITOR_HEIGHT_LIMIT },
      ...(moved ? { starts_at: { text: front.words.filter(({ block }) => block === moved.word.block).map(({ text }) => text).join(' ').slice(0, 120), y: Math.round(moved.word.rect.y), moved: Math.round(moved.by) } } : {}) } });
  }
  return found;
}

// Every placeholder an owner sees in the canvas (`frame`), such as an empty
// group's layout picker: the picture changes without it. One that paints
// nothing, or that lies wholly behind other content as an empty background
// layer can, is unseen; space it takes up shows in the editor's height. One
// that holds a block's own settings form stands for a block without output,
// such as a form's hidden field (canvas-parity.mjs). Stops at `limit` seen ones.
export async function seenPlaceholders(frame, limit = 40) {
  const found = [];
  for (const placeholder of await frame.$$('.components-placeholder')) {
    if (found.length === limit) break;
    const fact = await placeholder.evaluate((el) => {
      const { x, y, width, height } = el.getBoundingClientRect();
      if (width <= 1 || height <= 1 || el.querySelector('.components-base-control') || !el.checkVisibility({ checkOpacity: true, checkVisibilityCSS: true })) return null;
      return { text: el.innerText.replace(/\s+/g, ' ').trim().slice(0, 80), block: el.closest('[data-type]')?.dataset.type ?? null, rect: { x: Math.round(x), y: Math.round(y + scrollY), w: Math.round(width), h: Math.round(height) } };
    });
    if (!fact) continue;
    // Other things in the same place can still change, such as a picture that
    // is loading: the difference counts only if it goes when the placeholder
    // is back.
    const shot = () => placeholder.screenshot({ animations: 'disabled', timeout: 10_000 });
    for (let tries = 0; tries < 4; tries++) {
      const shown = await shot(), style = await placeholder.evaluate((el) => { const before = el.style.cssText; el.style.setProperty('opacity', '0', 'important'); return before; });
      const without = await shot();
      await placeholder.evaluate((el, before) => { el.style.cssText = before; }, style);
      if (shown.equals(without)) break;
      if (shown.equals(await shot())) { found.push(fact); break; }
    }
  }
  await frame.evaluate(() => scrollTo({ top: 0, behavior: 'instant' }));
  return found;
}
