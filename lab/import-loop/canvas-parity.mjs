// editor_canvas_parity: the text an editor sees in the canvas must be the text
// a visitor sees on the front end, in the same color and font.
//
// Both sides are sampled whole. The check used to cut each list at 40
// elements, which compared lists cut at different blocks: when the footer
// template part had not rendered in the editor yet, the editor list stopped
// short of the footer and kept the inline chrome a template places after it
// (a floating WhatsApp link, issue #3140), while the front-end list, with its
// footer, lost that same chrome past the cut. A block present on both sides
// was then reported as missing from the front end.

// Runs in the page: every visible heading, paragraph, label, legend and
// figure image under `root`, in document order.
//
// A label's caption can span siblings. A Jetpack field's editor renders its
// required marker as a span beside the `<label>` (`<label>Email</label>
// <span class="required">*</span>`), and the front end renders it inside the
// label (`<label>Email<span>*</span></label>`). The visitor and the author
// both read "Email*". So when a label's parent holds nothing but that caption
// (no form control, no other label and no other sampled element), the label's
// text is its parent's text. Otherwise it is the label's own text. The page
// runs this function standalone, so the rule stays inline.
//
// An SVG image (`<svg role="img">`) is sampled with the figure images, and
// like them it has no text: its `<text>` is artwork. Blocks Engine keeps a
// named SVG whose text needs a page web font as a core/image: the editor
// shows the image file and the front end prints the source SVG in the page
// document, where the font loads (blocks-engine#8650). Alt text can't pair
// them: the editor replaces an empty alt with a notice naming the file.
//
// A decorative SVG (an icon without `role="img"`) is also a core/image in the
// editor and inline `<svg>` on the front end. Pages carry many icons that are
// not images in the editor, so one is sampled as `decorative`: it can account
// for an editor image that draws the same shapes, and is never itself required.
// `artwork` is a hash of those shapes, read from the image's SVG data URL or, for
// an icon imported to the media library, from its same-origin `.svg` file. An
// image whose file can't be read has no artwork, so it still has to match an image.
//
// A boxless element (`display: contents`) has no rectangle of its own, yet a
// visitor reads its content. The front end keeps a paragraph that only
// carries a link boxless, and the editor gives that paragraph a block box so
// it can take focus (blocks-engine#8185). So a boxless element is visible
// when its content renders, measured with a range over that content.
//
// Text is read as it is painted: spaces that collapse are one space, also where
// they meet across elements (`<span>one </span> <br>two`). The editor's RichText
// stores that one space and the front end prints the source's two, so raw text
// would differ where no reader sees a difference. Spaces that `white-space`
// preserves are painted, and every one of them counts (blocks-engine#8911).
// RichText sets `white-space: pre-wrap` inline on every field it makes editable.
// That is the editor's own setting, not the page's, so text is read without it.
//
// Text in an element that is not displayed is not painted either: a cart link's
// count badge stays `hidden` until the cart holds something, so a visitor reads
// "Cart", not "Cart0". Text that is only clipped or transparent still counts.
//
// A block with no visible output of its own is edited through a settings form
// drawn in the canvas: WordPress's Placeholder component holding its form
// controls (BaseControl). A Jetpack hidden field shows "Name" and "Value" inputs
// that way, always, not only when selected, and the front end prints only
// `<input type="hidden">`. The labels and help text of those controls are the
// editor's, not the page's, so they are not sampled. Both components must be
// there: a placeholder's own text (a block that failed to load, say) and a form
// control outside a placeholder are still sampled.
//
// Blocks Engine keeps a link's or button's bare text as a core paragraph with
// `metadata.blocksEngineControlLabel`, so an author can edit it, and publishes
// that text inside the `<a>` or `<button>` with no `<p>` around it. The editor
// paragraph is sampled as a `controlLabel`, and each text run in a control
// outside the sampled elements as `control`. Like a decorative icon, a run can
// account for a control label and is never itself required.
export async function sampleCanvas(root) {
  const blockSettings = (e) => !!e.closest('.components-placeholder .components-base-control');
  const visible = (e) => {
    if (e.getBoundingClientRect().width > 0) return true;
    if (getComputedStyle(e).display !== 'contents') return false;
    const range = document.createRange();
    range.selectNodeContents(e);
    return range.getBoundingClientRect().width > 0;
  };
  const isPreserved = (e) => {
    const field = e.closest('[contenteditable].rich-text');
    const editing = field?.style.whiteSpace;
    if (editing) field.style.whiteSpace = '';
    const { whiteSpace } = getComputedStyle(e);
    if (editing) field.style.whiteSpace = editing;
    return /^(pre|pre-wrap|break-spaces)$/.test(whiteSpace);
  };
  const displayed = (node, top) => {
    for (let e = node; e && e !== top; e = e.parentElement) if (getComputedStyle(e).display === 'none') return false;
    return true;
  };
  const paintedText = (e) => {
    const nodes = document.createTreeWalker(e, NodeFilter.SHOW_TEXT);
    let painted = '';
    let afterCollapsible = false;
    while (nodes.nextNode()) {
      const { data, parentElement } = nodes.currentNode;
      if (!data || !displayed(parentElement, e)) continue;
      if (isPreserved(parentElement)) {
        painted += data;
        afterCollapsible = false;
        continue;
      }
      const collapsed = data.replace(/[ \t\r\n\f]+/g, ' ');
      painted += afterCollapsible ? collapsed.replace(/^ /, '') : collapsed;
      afterCollapsible = collapsed.endsWith(' ');
    }
    return painted.trim();
  };
  const text = (e) => {
    if (e.tagName === 'svg') return '';
    const parent = e.tagName === 'LABEL' ? e.parentElement : null;
    const captionOnly = parent && parent !== root
      && !parent.querySelector('input,select,textarea,button,h1,h2,p,figure img')
      && parent.querySelectorAll('label').length === 1;
    return paintedText(captionOnly ? parent : e);
  };
  const isControlLabel = (e) => {
    const id = e.tagName === 'P' ? e.dataset.block : null;
    // The canvas is an iframe of the page that holds the editor's store.
    const select = id && (window.wp ?? window.parent.wp)?.data?.select('core/block-editor');
    return !!select && select.getBlockAttributes(id)?.metadata?.blocksEngineControlLabel === true;
  };
  const controlRuns = () => {
    const runs = [];
    const nodes = document.createTreeWalker(root, NodeFilter.SHOW_TEXT);
    while (nodes.nextNode()) {
      const { data, parentElement } = nodes.currentNode;
      if (!data.trim() || !parentElement.closest('a,button,[role="button"]') || parentElement.closest('h1,h2,p,label,legend,svg')) continue;
      const range = document.createRange();
      range.selectNodeContents(nodes.currentNode);
      if (!range.getBoundingClientRect().width) continue;
      const { color, fontFamily } = getComputedStyle(parentElement);
      runs.push({ text: (isPreserved(parentElement) ? data : data.replace(/[ \t\r\n\f]+/g, ' ')).trim(), tag: '#text', color, font: fontFamily, control: true });
    }
    return runs;
  };
  const geometry = ['d', 'points', 'transform', 'x', 'y', 'x1', 'y1', 'x2', 'y2', 'cx', 'cy', 'r', 'rx', 'ry', 'width', 'height'];
  const shapesHash = (svg) => {
    const shapes = [...svg.querySelectorAll('path,circle,ellipse,rect,line,polyline,polygon,text')]
      .map((s) => [s.tagName.toLowerCase(), ...geometry.map((a) => s.getAttribute(a) ?? ''), s.textContent.trim()].join(','));
    if (!shapes.length) return null;
    let hash = 5381;
    for (const c of shapes.join(';')) hash = ((hash * 33) ^ c.codePointAt(0)) >>> 0;
    return hash.toString(36);
  };
  const files = new Map();
  const readFile = (url) => {
    if (!files.has(url)) files.set(url, fetch(url).then((response) => (response.ok ? response.text() : null)).catch(() => null));
    return files.get(url);
  };
  const svgSource = async (e) => {
    const [, base64, data] = /^data:image\/svg\+xml[^,]*?(;base64)?,(.*)$/s.exec(e.getAttribute('src') ?? '') ?? [];
    if (data !== undefined) return base64 ? new TextDecoder().decode(Uint8Array.from(atob(data), (c) => c.charCodeAt(0))) : decodeURIComponent(data);
    if (!e.src) return null;
    const { origin, pathname, href } = new URL(e.src);
    return origin === window.origin && /\.svg$/i.test(pathname) ? readFile(href) : null;
  };
  const artwork = async (e) => {
    if (e.tagName === 'svg') return shapesHash(e);
    try {
      const source = await svgSource(e);
      return source && shapesHash(new DOMParser().parseFromString(source, 'text/html'));
    } catch {
      return null;
    }
  };
  const samples = (await Promise.all([...root.querySelectorAll('h1,h2,p,label,legend,figure img,svg')]
    .filter((e) => visible(e) && !blockSettings(e))
    .map(async (e) => {
      const sample = { text: text(e), tag: e.tagName.toUpperCase(), color: getComputedStyle(e).color, font: getComputedStyle(e).fontFamily };
      const drawn = ['IMG', 'SVG'].includes(sample.tag) ? await artwork(e) : null;
      if (drawn) sample.artwork = drawn;
      if (isControlLabel(e)) sample.controlLabel = true;
      if (sample.tag === 'SVG' && e.getAttribute('role') !== 'img') sample.decorative = true;
      return sample;
    })))
    .filter((sample) => !sample.decorative || sample.artwork);
  return [...samples, ...controlRuns()];
}

// A paragraph and a label are the same line of text to a visitor. Blocks
// Engine imports a `<label for>` as a core paragraph, which the editor shows
// as `<p>` and the theme publishes back as `<label for>` (blocks-engine#7976,
// issue #3649): only the tag differs. So is a legend: Jetpack's editor shows the
// caption of a checkbox or radio group as a `<label>`, and its front end prints
// it as the fieldset's `<legend>`. Likewise a figure image and an SVG
// image in the same color are one image. The font an image inherits is never
// painted, and the two sides can inherit different ones: when the page sets no
// body font, a plugin's editor stylesheet can still set one in the canvas. So
// fonts are compared for text only. Headings still need their own tag. Text in a
// control stands only for a control's label, so a link that repeats a lost
// paragraph's words cannot hide the loss.
const role = (tag) => ({ LABEL: 'P', LEGEND: 'P', SVG: 'IMG' })[tag] ?? tag;
const same = (a, b) => (b.control ? !!a.controlLabel : role(a.tag) === role(b.tag)) && a.text === b.text && a.color === b.color
  && (role(a.tag) === 'IMG' || a.font === b.font)
  && (!b.decorative || a.artwork === b.artwork);

// A heading, paragraph or label with no text shows the visitor no text, so
// it has nothing to compare. The editor renders such elements as editing
// affordances: core/post-excerpt wraps its "read more" RichText in an empty
// `<p class="wp-block-post-excerpt__more-text">` when the block has no
// moreText, and the front end renders nothing (issue #3801). Figure and SVG
// images are always textless and are still compared.
const textless = (e) => role(e.tag) !== 'IMG' && !String(e.text ?? '').trim();

// Samples that can account for an editor element and are never required.
const optional = (e) => !!(e.decorative || e.control);

// Editor elements with no front-end element of the same tag (a paragraph,
// a label and a legend count as one), text, color and, for text, font. An empty editor sample is itself a mismatch: the canvas shows nothing.
export function canvasParityMismatches(editor, frontend) {
  if (!editor.some((e) => !optional(e))) return [{ reason: 'empty_editor_canvas' }];
  return editor.filter((e) => !optional(e) && !textless(e) && !frontend.some((f) => same(e, f)));
}

// Only what is missing, and how much was compared. The evidence used to end
// with both sample lists, and shortening it to its head and tail joined the
// missing elements to the end of the front-end list: elements that matched read
// as missing.
export function canvasParityEvidence(editor, frontend, missing) {
  const count = (samples) => samples.filter((e) => !optional(e)).length;
  return { missing: missing.slice(0, 20), missing_count: missing.length, editor_count: count(editor), frontend_count: count(frontend) };
}

// A WooCommerce Cart block holds two views and shows one. The editor opens on
// the filled view, drawn with WooCommerce's own sample products; a visitor
// whose cart is empty, as every probe's is, reads the empty view. Comparing
// them reports the sample cart as missing and never reads the message the page
// really shows. So the canvas is sampled in the view the front end shows.
export const EMPTY_CART_VIEW = 'woocommerce/empty-cart-block';

// Runs in the front-end page: whether its cart shows the empty view.
export function showsEmptyCart(root) {
  const shown = (selector) => [...root.querySelectorAll(selector)].some((e) => e.getBoundingClientRect().height > 0);
  return shown('.wp-block-woocommerce-empty-cart-block') && !shown('.wp-block-woocommerce-filled-cart-block');
}

// Runs in the editor page: shows `view` in every Cart block that holds it, and
// returns the views to pass back to restore them. The change is marked as not
// persistent, so it adds no undo step.
export function setCartViews({ view, restore }) {
  const select = window.wp?.data?.select?.('core/block-editor');
  if (!select?.getBlocksByName) return [];
  const { updateBlockAttributes, __unstableMarkNextChangeAsNotPersistent: transient } = window.wp.data.dispatch('core/block-editor');
  const targets = restore ?? select.getBlocksByName('woocommerce/cart')
    .filter((id) => select.getBlockOrder(id).some((child) => select.getBlockName(child) === view))
    .map((id) => ({ id, view }));
  return targets.map(({ id, view: next }) => {
    const previous = select.getBlockAttributes(id).currentView;
    transient?.();
    updateBlockAttributes(id, { currentView: next });
    return { id, view: previous };
  });
}

// Runs in the page: true once every template part in the editor has its
// blocks. The post editor shows the page's template around the post, and the
// template's own blocks render at editor-ready while each template part loads
// its entity afterwards; sampling before then misses the header or footer.
// A part's blocks are controlled inner blocks, which `getBlock(id).innerBlocks`
// always reports as empty: only the block order lists them.
export function templatePartsRendered() {
  const select = window.wp?.data?.select?.('core/block-editor');
  if (!select?.getBlocksByName) return true;
  return select.getBlocksByName('core/template-part').every((id) => select.getBlockOrder(id).length > 0);
}

// Runs in the page: true once the editor shows the post in the rendering mode
// it opens in for an author. At editor-ready the editor is still in
// `post-only` mode, which shows the post title field (an `<h1>`); a theme that
// declares `default-mode: template-locked` for the post type switches the
// editor to its template a moment later, and the title field goes away. Sampled
// before then, the title field counts as an element missing from the front end
// (issue #3843). The expected mode follows the editor's own order: a
// `renderingMode` the editor settings force, else the user's saved preference,
// then the post type's `default-mode`, then the editor settings' default. The editor picks its mode only once the post type and the theme
// have resolved, and shows a `template-locked` template only once it has the
// template; before then the expected mode reads as `post-only` and the canvas
// shows the post alone, title field included. The mode must then hold for
// `quietMs`, so a switch that lands just after the inputs resolve is not missed.
// `quietMs` is null when Playwright passes no argument.
export function renderingModeSettled(quietMs) {
  const editor = window.wp?.data?.select?.('core/editor');
  const core = window.wp?.data?.select?.('core');
  if (!editor?.getRenderingMode || !core?.getPostType) return true;
  const type = editor.getCurrentPostType();
  // Each selector call starts its own resolution, so call both before asking.
  const entity = core.getPostType(type);
  const theme = core.getCurrentTheme?.();
  const resolved = core.hasFinishedResolution
    ? core.hasFinishedResolution('getPostType', [type]) && core.hasFinishedResolution('getCurrentTheme')
    : !!entity;
  if (!resolved) return false;
  const modes = ['post-only', 'template-locked'];
  const preference = window.wp.data.select('core/preferences')?.get?.('core', 'renderingModes')?.[theme?.stylesheet]?.[type];
  const supports = Array.isArray(entity?.supports?.editor) ? entity.supports.editor.find((f) => f && 'default-mode' in f)?.['default-mode'] : undefined;
  const settings = editor.getEditorSettings?.() ?? {};
  const expected = [settings.renderingMode, preference, supports, settings.defaultRenderingMode].find((m) => modes.includes(m)) ?? 'post-only';
  const mode = editor.getRenderingMode();
  const template = editor.getCurrentTemplateId?.() ?? null;
  if (mode !== expected || (mode === 'template-locked' && editor.getCurrentTemplateId && !template)) {
    delete window.renderingModeSince;
    return false;
  }
  const state = `${mode} ${template}`;
  const now = Date.now();
  if (window.renderingModeSince?.state !== state) window.renderingModeSince = { state, at: now };
  return now - window.renderingModeSince.at >= (quietMs ?? 500);
}
