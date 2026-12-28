// Runs in the page. A trial remains applied until the next call votes on it;
// all widths must accept the same group before any of them keeps it.
export function wrapperTrial({ state, saved, animated, index, keep }) {
  if (!state) {
    const elements = [...document.querySelectorAll('*')];
    const root = document.querySelector('.wp-block-post-content') ?? document.querySelector('.entry-content');
    if (!root) throw new Error('post content container not found');
    const buckets = new Map();
    for (const [i, group] of saved.entries()) {
      if (!group) continue;
      const key = JSON.stringify(group);
      if (!buckets.has(key)) buckets.set(key, { group, indices: [], matches: [] });
      buckets.get(key).indices.push(i);
    }
    const groups = saved.map(() => null);
    const candidates = [...buckets.values()];
    for (const el of root.querySelectorAll('.wp-block-group')) {
      const matching = candidates.filter(({ group }) => group.tag === el.localName && group.id === el.getAttribute('id') && group.classes.every((cls) => el.classList.contains(cls)));
      matching.sort((a, b) => b.group.classes.length - a.group.classes.length);
      if (!matching.length) continue;
      if (matching[0].group.classes.length === matching[1]?.group.classes.length) throw new Error('ambiguous rendered group');
      matching[0].matches.push(el);
    }
    for (const { indices, matches } of candidates) {
      if (!matches.length) continue;
      if (indices.length !== matches.length) throw new Error('saved and rendered groups could not be matched');
      indices.forEach((i, n) => { groups[i] = matches[n]; });
    }
    const matched = groups.filter(Boolean);
    if (matched.some((el, i) => i && !(matched[i - 1].compareDocumentPosition(el) & Node.DOCUMENT_POSITION_FOLLOWING))) {
      throw new Error('saved and rendered group order differs');
    }
    const box = (el) => Array.from(el.getClientRects(), ({ x, y, width, height }) => [x, y, width, height]).flat();
    const original = elements.map(box);
    const shown = groups.map((el) => el !== null && el.checkVisibility({ checkOpacity: true, checkVisibilityCSS: true, contentVisibilityAuto: true }));
    let changed = false;
    const observer = new MutationObserver(() => { changed = true; });
    observer.observe(document, { childList: true, subtree: true });
    return { elements, groups, original, shown, animated: new Set(animated), box, dissolved: new Set(), trial: null, changed: () => changed || observer.takeRecords().length > 0 };
  }
  if (state.changed()) throw new Error('page elements changed during measurement');
  if (state.trial) {
    const { el, style } = state.trial;
    if (keep) state.dissolved.add(el);
    else if (style === null) el.removeAttribute('style');
    else el.setAttribute('style', style);
    state.trial = null;
  }
  if (!state.shown[index]) return 'unrendered';
  const el = state.groups[index];
  if (!el.isConnected) throw new Error('rendered groups changed during measurement');
  const css = getComputedStyle(el);
  // Paint, clipping and semantics are not reliably detected by box deltas.
  if (el.localName !== 'div' || el.matches('[id], [role], [aria-label], [aria-labelledby], [title]') ||
      !el.checkVisibility({ checkOpacity: true, checkVisibilityCSS: true, contentVisibilityAuto: true }) ||
      css.backgroundColor !== 'rgba(0, 0, 0, 0)' || css.backgroundImage !== 'none' ||
      ['Top', 'Right', 'Bottom', 'Left'].some((side) => parseFloat(css[`border${side}Width`]) > 0) ||
      css.borderImageSource !== 'none' || css.boxShadow !== 'none' || css.outlineStyle !== 'none' ||
      css.filter !== 'none' || css.backdropFilter !== 'none' || css.opacity !== '1' || css.mixBlendMode !== 'normal' ||
      css.transform !== 'none' || css.translate !== 'none' || css.rotate !== 'none' || css.scale !== 'none' || css.perspective !== 'none' ||
      css.maskImage !== 'none' || css.clipPath !== 'none' || css.clip !== 'auto' ||
      css.overflowX !== 'visible' || css.overflowY !== 'visible' || css.contain !== 'none' || css.contentVisibility !== 'visible' ||
      ['sticky', 'fixed'].includes(css.position) || css.animationName !== 'none' || state.animated.has(el) || el.getAnimations().length ||
      ['::before', '::after', '::marker'].some((pseudo) => !['none', 'normal'].includes(getComputedStyle(el, pseudo).content)) ||
      css.display.includes('list-item') || [...el.childNodes].some((node) => node.nodeType === Node.TEXT_NODE && node.textContent.trim())) return 'kept';

  const { elements, original, box, dissolved } = state;
  const current = elements.map(box);
  const motion = new Set(document.getAnimations());
  state.trial = { el, style: el.getAttribute('style') };
  el.style.setProperty('display', 'contents', 'important');
  // Compare to the prior accepted state AND the original, so subpixel
  // deltas cannot add up to a visible shift across many accepted trials.
  const same = (a, b) => a.length === b.length && a.every((value, i) => Math.abs(value - b[i]) <= 0.6);
  const safe = getComputedStyle(el).display === 'contents' && elements.every((other, i) => {
    if (other === el || dissolved.has(other)) return true;
    const after = box(other);
    return same(after, current[i]) && same(after, original[i]);
  });
  return safe && document.getAnimations().every((animation) => motion.has(animation)) ? 'redundant' : 'kept';
}
