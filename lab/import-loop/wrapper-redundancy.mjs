// Runs in the page. A trial remains applied until the next call votes on it;
// all widths must accept the same group before any of them keeps it.
export function wrapperTrial({ state, saved, animated, index, keep }) {
  if (!state) {
    const elements = [...document.querySelectorAll('*')];
    const rendered = [...document.querySelectorAll('.wp-block-group')].map((el) => ({ el, tag: el.localName, id: el.getAttribute('id'), classes: new Set(el.classList) }));
    const groups = saved.map(() => null);
    // Longest common subsequence; among equally long alignments, prefer
    // consecutive rendered matches. This favors post content over identical
    // groups in the surrounding theme chrome without assuming a container.
    const stride = rendered.length + 1;
    const weight = saved.length + 1; // One match outweighs every adjacency bonus.
    const best = new Float64Array((saved.length + 1) * stride);
    const adjacent = new Float64Array(best.length); // Previous match was at j - 1.
    const matches = (group, { tag, id, classes }) => group && group.tag === tag && group.id === id && group.classes.every((cls) => classes.has(cls));
    for (let i = saved.length - 1; i >= 0; i--) {
      for (let j = rendered.length - 1; j >= 0; j--) {
        const at = i * stride + j;
        const match = matches(saved[i], rendered[j]) ? weight + adjacent[at + stride + 1] : 0;
        best[at] = Math.max(match, best[at + stride], best[at + 1]);
        adjacent[at] = Math.max(match ? match + 1 : 0, adjacent[at + stride], best[at + 1]);
      }
    }
    for (let i = 0, j = 0, consecutive = false; i < saved.length && j < rendered.length;) {
      const at = i * stride + j;
      const score = (consecutive ? adjacent : best)[at];
      if (!score) break;
      if (matches(saved[i], rendered[j]) && score === weight + adjacent[at + stride + 1] + Number(consecutive)) {
        groups[i++] = rendered[j++].el;
        consecutive = true;
      } else if (score === best[at + 1]) {
        j++;
        consecutive = false;
      } else i++;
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
  const el = state.groups[index];
  if (!el) return 'unmatched';
  if (!el.isConnected) throw new Error('rendered groups changed during measurement');
  const css = getComputedStyle(el);
  const semantic = el.localName !== 'div' || el.matches('[id], [role], [aria-label], [aria-labelledby], [title]');
  if (!state.shown[index]) {
    // A group's own display:none is a veto, even if an ancestor is hidden
    // too. An ancestor's display:none alone provides no evidence either way.
    if (!semantic && css.display !== 'none') {
      for (let parent = el.parentElement; parent; parent = parent.parentElement) {
        if (getComputedStyle(parent).display === 'none') return 'hidden-by-ancestor';
      }
    }
    return 'unrendered';
  }
  // Paint, clipping and semantics are not reliably detected by box deltas.
  if (semantic || !el.checkVisibility({ checkOpacity: true, checkVisibilityCSS: true, contentVisibilityAuto: true }) ||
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
