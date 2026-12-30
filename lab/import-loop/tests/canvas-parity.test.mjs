import test from 'node:test';
import assert from 'node:assert/strict';
import { sampleCanvas, canvasParityMismatches, canvasParityEvidence, templatePartsRendered, renderingModeSettled, showsEmptyCart, setCartViews, EMPTY_CART_VIEW } from '../canvas-parity.mjs';

const el = (text, tag = 'P', color = 'rgb(0, 0, 0)') => ({ text, tag, color, font: 'Inter' });

// Issue #3140: the page template places a floating WhatsApp link (an empty
// paragraph) after the footer template part. The front end renders 40
// elements before it; the editor, sampled before the footer part loaded,
// renders the 30 content elements and then the link.
const content = Array.from({ length: 30 }, (_, i) => el(`Content ${i}`));
const footer = Array.from({ length: 10 }, (_, i) => el(`Footer ${i}`, 'P', 'rgb(250, 248, 245)'));
const whatsapp = el('', 'P', 'rgb(255, 255, 255)');

test('chrome after a footer past the 40th element still matches the front end', () => {
  const frontend = [...content, ...footer, whatsapp];
  const editor = [...content, whatsapp];
  assert.deepEqual(canvasParityMismatches(editor, frontend), []);
  assert.deepEqual(canvasParityMismatches([...content, ...footer, whatsapp], frontend), []);
});

test('an editor element absent from the front end is still reported', () => {
  const frontend = [...content, ...footer];
  const missing = el('Only in the editor', 'H2');
  assert.deepEqual(canvasParityMismatches([...content, missing], frontend), [missing]);
  assert.deepEqual(canvasParityMismatches([el('Content 0', 'P', 'rgb(1, 2, 3)')], frontend), [el('Content 0', 'P', 'rgb(1, 2, 3)')]);
  // Only the missing element is quoted: a front-end sample beside it reads as missing.
  assert.deepEqual(canvasParityEvidence([...content, missing], frontend, [missing]), { missing: [missing], missing_count: 1, editor_count: 31, frontend_count: 40 });
});

test('an empty editor canvas is a mismatch', () => {
  assert.equal(canvasParityMismatches([], content).length, 1);
});

test('template parts count as rendered only once each has blocks', () => {
  // As core/block-editor answers: a part's blocks are controlled, so getBlock
  // never lists them.
  const order = { a: ['1'], b: [] };
  globalThis.window = { wp: { data: { select: () => ({ getBlocksByName: () => ['a', 'b'], getBlock: () => ({ innerBlocks: [] }), getBlockOrder: (id) => order[id] }) } } };
  try {
    assert.equal(templatePartsRendered(), false);
    order.b.push('2');
    assert.equal(templatePartsRendered(), true);
  } finally { delete globalThis.window; }
});

// Issue #3843: at editor-ready the editor is still in `post-only` mode and
// shows the post title field; a theme that declares `default-mode:
// template-locked` for pages switches it to the template a moment later.
const editorState = ({ mode, editor, preference, settings, forced }) => {
  const state = { mode, postType: { supports: { editor } }, resolved: true, template: 'theme//page' };
  globalThis.window = { wp: { data: { select: (store) => ({
    'core/editor': { getRenderingMode: () => state.mode, getCurrentPostType: () => 'page', getEditorSettings: () => ({ defaultRenderingMode: settings, renderingMode: forced }), getCurrentTemplateId: () => (state.mode === 'template-locked' ? state.template : null) },
    core: { getPostType: () => state.postType, getCurrentTheme: () => ({ stylesheet: 'theme' }), hasFinishedResolution: () => state.resolved },
    'core/preferences': { get: () => (preference ? { theme: { page: preference } } : undefined) },
  })[store] } } };
  return state;
};

test('the canvas waits for the rendering mode the post type declares', () => {
  try {
    const state = editorState({ mode: 'post-only', editor: [{ 'default-mode': 'template-locked' }] });
    assert.equal(renderingModeSettled(0), false);
    state.mode = 'template-locked';
    assert.equal(renderingModeSettled(0), true);
  } finally { delete globalThis.window; }
});

test('a post type with no declared mode settles in post-only mode', () => {
  try {
    editorState({ mode: 'post-only', editor: true });
    assert.equal(renderingModeSettled(0), true);
    editorState({ mode: 'post-only', editor: true, settings: 'template-locked' });
    assert.equal(renderingModeSettled(0), false);
    editorState({ mode: 'post-only', editor: [{ 'default-mode': 'template-locked' }], preference: 'post-only' });
    assert.equal(renderingModeSettled(0), true);
  } finally { delete globalThis.window; }
});

// The editor opens in `settings.renderingMode` when set, ahead of every
// default; expecting the default instead stalls the wait until its timeout.
test('a rendering mode the editor settings force is the expected mode', () => {
  try {
    editorState({ mode: 'post-only', editor: [{ 'default-mode': 'template-locked' }], preference: 'template-locked', forced: 'post-only' });
    assert.equal(renderingModeSettled(0), true);
  } finally { delete globalThis.window; }
});

// At editor-ready the post type can still be loading: with no entity, or one
// without its `supports`, the expected mode falls back to `post-only`, the
// mode the editor shows at that moment, and the title field was sampled.
test('the mode is not decided until the post type and theme resolve', () => {
  try {
    const state = editorState({ mode: 'post-only', editor: [{ 'default-mode': 'template-locked' }] });
    state.resolved = false;
    state.postType = undefined;
    assert.equal(renderingModeSettled(0), false);
    state.postType = { supports: {} };
    assert.equal(renderingModeSettled(0), false);
    state.resolved = true;
    state.postType = { supports: { editor: [{ 'default-mode': 'template-locked' }] } };
    assert.equal(renderingModeSettled(0), false);
    state.mode = 'template-locked';
    state.template = null;
    assert.equal(renderingModeSettled(0), false);
    state.template = 'theme//page';
    assert.equal(renderingModeSettled(0), true);
  } finally { delete globalThis.window; }
});

test('the mode must hold for a quiet period', () => {
  const now = Date.now;
  try {
    let t = 1000;
    Date.now = () => t;
    const state = editorState({ mode: 'template-locked', editor: [{ 'default-mode': 'template-locked' }] });
    assert.equal(renderingModeSettled(), false);
    t += 499;
    assert.equal(renderingModeSettled(), false);
    t += 1;
    assert.equal(renderingModeSettled(), true);
    state.mode = 'post-only';
    assert.equal(renderingModeSettled(), false);
    state.mode = 'template-locked';
    assert.equal(renderingModeSettled(), false);
  } finally { Date.now = now; delete globalThis.window; }
});

// Issue #3649: a `<label for>` the engine lowers to a core paragraph shows as
// `<p>` in the editor and is published back as `<label>` on the front end.
// Same text, color and font: the visitor sees the same label.
test('an editor paragraph published as a label matches the front-end label', () => {
  const editor = [el('Search a reference'), el('Format')];
  const frontend = [el('Search a reference', 'LABEL'), el('Format', 'LABEL')];
  assert.deepEqual(canvasParityMismatches(editor, frontend), []);
  assert.deepEqual(canvasParityMismatches([el('Format', 'P', 'rgb(1, 2, 3)')], frontend), [el('Format', 'P', 'rgb(1, 2, 3)')]);
  assert.deepEqual(canvasParityMismatches([el('Format', 'H2')], frontend), [el('Format', 'H2')]);
});

test('labels are sampled with headings, paragraphs and figure images', async (t) => {
  let browser;
  try { browser = await (await import('playwright')).chromium.launch(); } catch (error) { t.skip(`chromium unavailable: ${error.message.split('\n')[0]}`); return; }
  try {
    const page = await browser.newPage();
    await page.setContent('<main><h2>Search</h2><p>Pick one</p><label> Format </label><figure><img alt="" width="9" height="9"></figure></main>');
    const samples = await page.locator('main').evaluate(sampleCanvas);
    assert.deepEqual(samples.map(({ tag, text }) => [tag, text]), [['H2', 'Search'], ['P', 'Pick one'], ['LABEL', 'Format'], ['IMG', '']]);
  } finally {
    await browser.close();
  }
});

// Jetpack's editor shows the caption of a checkbox or radio group as a
// `<label>`; its front end prints it as the fieldset's `<legend>`. A caption the
// front end lost, or shows in another color, is still reported.
test('a choice group caption matches the legend its fieldset publishes', async (t) => {
  let browser;
  try { browser = await (await import('playwright')).chromium.launch(); } catch (error) { t.skip(`chromium unavailable: ${error.message.split('\n')[0]}`); return; }
  try {
    const page = await browser.newPage();
    const sample = async (html) => {
      await page.setContent(`<main>${html}</main>`);
      return page.locator('main').evaluate(sampleCanvas);
    };
    const editor = await sample('<div><div><label>Toppings</label></div><div><p>Olives</p></div></div>');
    const group = (caption) => `<fieldset>${caption}<label><input type="checkbox">Olives</label></fieldset>`;
    const missing = async (caption) => canvasParityMismatches(editor, await sample(group(caption))).map((e) => e.text);
    assert.deepEqual(await missing('<legend>Toppings</legend>'), []);
    assert.deepEqual(await missing('<legend style="color: rgb(1, 2, 3)">Toppings</legend>'), ['Toppings']);
    assert.deepEqual(await missing(''), ['Toppings']);
  } finally {
    await browser.close();
  }
});

// A Jetpack required field: the editor renders the marker beside the label,
// the front end inside it. Both read "Email*", so they match. A label that
// shares its parent with its control keeps its own text, so a caption only
// the editor shows is still reported.
test('a label caption split across siblings in the editor matches the front-end label', async (t) => {
  let browser;
  try { browser = await (await import('playwright')).chromium.launch(); } catch (error) { t.skip(`chromium unavailable: ${error.message.split('\n')[0]}`); return; }
  try {
    const page = await browser.newPage();
    const sample = async (html) => {
      await page.setContent(`<main>${html}</main>`);
      return page.locator('main').evaluate(sampleCanvas);
    };
    const editor = await sample('<div class="field"><div class="wp-block-jetpack-label"><label>Email</label><span class="required">*</span></div><input type="email"></div>');
    const frontend = await sample('<div class="field"><label for="e">Email<span aria-hidden="true">*</span></label><input id="e" type="email"></div>');
    assert.deepEqual(editor.map((e) => e.text), ['Email*']);
    assert.deepEqual(frontend.map((e) => e.text), ['Email*']);
    assert.deepEqual(canvasParityMismatches(editor, frontend), []);

    const extra = await sample('<div class="field"><label>Email</label><span class="hint">only in the editor</span><input type="email"></div>');
    assert.deepEqual(extra.map((e) => e.text), ['Email']);
    const pair = await sample('<div><label>First</label><label>Last</label></div>');
    assert.deepEqual(pair.map((e) => e.text), ['First', 'Last']);
  } finally {
    await browser.close();
  }
});

// A Jetpack hidden field has nothing to show a visitor, so its editor always
// draws a settings form in the canvas: a Placeholder holding BaseControls. Their
// labels and help text are editor UI. A visible field's label, a control outside
// a placeholder and a placeholder's own message are still reported.
test('the settings form a block draws in a placeholder is editor UI, not page text', async (t) => {
  let browser;
  try { browser = await (await import('playwright')).chromium.launch(); } catch (error) { t.skip(`chromium unavailable: ${error.message.split('\n')[0]}`); return; }
  try {
    const page = await browser.newPage();
    const sample = async (html) => {
      await page.setContent(`<main>${html}</main>`);
      return page.locator('main').evaluate(sampleCanvas);
    };
    const control = (label, help) => `<div class="components-base-control"><div class="components-base-control__field"><label class="components-base-control__label" for="c">${label}</label><input id="c" type="text"></div><p class="components-base-control__help">${help}</p></div>`;
    const placeholder = (content) => `<div data-type="jetpack/field-hidden"><div class="components-placeholder"><div class="components-placeholder__label">Hidden field</div><div class="components-placeholder__fieldset">${content}</div></div></div>`;
    const field = '<div data-type="jetpack/field-email"><div class="wp-block-jetpack-label"><label>Email</label></div><input type="email"></div>';
    const editor = await sample(placeholder(control('Key', 'Shown to editors only.')) + field);
    const texts = (samples) => samples.map((e) => e.text);
    assert.deepEqual(texts(editor), ['Email']);
    assert.deepEqual(canvasParityMismatches(editor, await sample('<input type="hidden" name="source"><label for="e">Email</label><input id="e" type="email">')), []);

    const unlabelled = await sample('<input type="hidden" name="source"><p>Contact</p><input type="email">');
    assert.deepEqual(texts(canvasParityMismatches(editor, unlabelled)), ['Email']);
    assert.deepEqual(texts(canvasParityMismatches(await sample(control('Topic', 'Pick one.')), unlabelled)), ['Topic', 'Pick one.']);
    assert.deepEqual(texts(canvasParityMismatches(await sample(placeholder('<p>This block could not load.</p>')), unlabelled)), ['This block could not load.']);
  } finally {
    await browser.close();
  }
});

// Issue #3801: core/post-excerpt's editor renders an empty
// `<p class="wp-block-post-excerpt__more-text">` for its "read more" RichText
// when the block has no moreText, and the front end renders nothing. The
// paragraph has no text, so a visitor cannot see it differently: it is not
// missing. Text-bearing elements and figure images are still compared.
test('a textless editor paragraph, such as the post-excerpt read-more slot, is not missing', () => {
  const excerpt = el('Spring has arrived in Fitzroy.', 'P', 'rgb(92, 103, 89)');
  const moreText = el('', 'P', 'rgb(92, 103, 89)');
  const frontend = [el('News', 'H1'), excerpt];
  assert.deepEqual(canvasParityMismatches([el('News', 'H1'), excerpt, moreText, moreText], frontend), []);
  assert.deepEqual(canvasParityMismatches([el('', 'H2')], frontend), []);
  assert.deepEqual(canvasParityMismatches([el('  ', 'LABEL')], frontend), []);
  const image = el('', 'IMG');
  assert.deepEqual(canvasParityMismatches([excerpt, image], frontend), [image]);
  const svg = el('', 'SVG');
  assert.deepEqual(canvasParityMismatches([excerpt, svg], frontend), [svg]);
  assert.deepEqual(canvasParityMismatches([moreText, el('Only in the editor')], frontend), [el('Only in the editor')]);
  assert.equal(canvasParityMismatches([], frontend).length, 1);
});

// A page that sets no body font shows the browser's default on the front end,
// while a plugin's editor stylesheet can give the canvas body another font. An
// image paints neither, so it is the same image. Text does paint its font.
test('an image matches whatever font it inherits, and text does not', async (t) => {
  let browser;
  try { browser = await (await import('playwright')).chromium.launch(); } catch (error) { t.skip(`chromium unavailable: ${error.message.split('\n')[0]}`); return; }
  try {
    const page = await browser.newPage();
    const sample = async (body, style = '') => {
      await page.setContent(`<style>${style}</style><main>${body}</main>`);
      return page.locator('main').evaluate(sampleCanvas);
    };
    const pluginStyle = ':where(body){font-family:Verdana,sans-serif}';
    const image = '<figure class="wp-block-image"><img alt="" width="120" height="40" src="data:image/gif;base64,R0lGODlhAQABAAAAACw="></figure>';
    assert.deepEqual(canvasParityMismatches(await sample(image, pluginStyle), await sample(image)), []);
    const text = '<p>Opening hours</p>';
    assert.deepEqual(canvasParityMismatches(await sample(image + text, pluginStyle), await sample(image + text)).map((e) => e.tag), ['P']);
    assert.deepEqual(canvasParityMismatches(await sample(image + text), await sample(text)).map((e) => e.tag), ['IMG'], 'an image the front end lacks is still missing');
  } finally {
    await browser.close();
  }
});

// Blocks Engine keeps a named SVG whose text needs a page web font as a
// core/image carrying `metadata.blocksEngineInlineSvg` (blocks-engine#8649,
// #8650). The editor shows the image file; on the front end the engine's
// render filter prints the source `<svg role="img" aria-label>` in the page
// document, where the font loads. A visitor sees the same image, so the
// front-end SVG image matches the editor image; its `<text>` is artwork, not
// a line of text. An image in another color context, or one the front end
// lacks, is still reported.
test('an image the front end renders as an inline SVG image matches the editor image', async (t) => {
  let browser;
  try { browser = await (await import('playwright')).chromium.launch(); } catch (error) { t.skip(`chromium unavailable: ${error.message.split('\n')[0]}`); return; }
  try {
    const page = await browser.newPage();
    const sample = async (html) => {
      await page.setContent(`<main style="color: rgb(255, 255, 255)">${html}</main>`);
      return page.locator('main').evaluate(sampleCanvas);
    };
    const svg = (color = 'inherit') => `<div class="badge" style="color: ${color}"><svg role="img" aria-label="Brand logo" viewBox="0 0 120 40" width="120" height="40"><text x="0" y="30" font-family="Display, sans-serif">Brand</text></svg></div>`;
    const editor = await sample('<div class="badge"><figure class="wp-block-image"><img alt="Brand logo" width="120" height="40" src="data:image/gif;base64,R0lGODlhAQABAAAAACw="></figure></div>');
    const frontend = await sample(`${svg()}<svg aria-hidden="true" width="24" height="24"><path d="M0 0h24v24H0z"/></svg>`);
    assert.deepEqual(frontend.filter((e) => !e.decorative).map(({ tag, text }) => ({ tag, text })), [{ tag: 'SVG', text: '' }]);
    assert.deepEqual(canvasParityMismatches(editor, frontend), []);
    assert.equal(canvasParityMismatches(editor, await sample(svg('rgb(0, 0, 0)'))).length, 1);
    assert.equal(canvasParityMismatches(editor, await sample('<p></p><svg aria-hidden="true" width="24" height="24"></svg>')).length, 1);
  } finally {
    await browser.close();
  }
});

// A decorative icon is a core/image in the editor and inline `<svg>` without
// `role="img"` on the front end. It accounts for the editor image only when it
// draws the same shapes in the same color, so another icon on the page cannot
// hide one that is missing or painted differently.
test('a decorative inline SVG matches the editor image that draws the same shapes', async (t) => {
  let browser;
  try { browser = await (await import('playwright')).chromium.launch(); } catch (error) { t.skip(`chromium unavailable: ${error.message.split('\n')[0]}`); return; }
  try {
    const page = await browser.newPage();
    const sample = async (html) => {
      await page.setContent(`<main style="color: rgb(12, 18, 26)">${html}</main>`);
      return page.locator('main').evaluate(sampleCanvas);
    };
    const icon = (d, attributes = '') => `<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" aria-hidden="true" ${attributes}><path d="${d}"></path></svg>`;
    const moon = 'M20.985 12.486a9 9 0 1 1-9.473-9.472';
    const sources = {
      base64: `data:image/svg+xml;base64,${Buffer.from(icon(moon)).toString('base64')}`,
      encoded: `data:image/svg+xml,${encodeURIComponent(icon(moon))}`,
    };
    for (const [name, src] of Object.entries(sources)) {
      const editor = await sample(`<p>Shop</p><figure><img alt="" width="24" height="24" src="${src}"></figure>`);
      const missing = async (html) => canvasParityMismatches(editor, await sample(`<p>Shop</p>${html}`)).length;
      assert.equal(await missing(icon(moon, 'class="moon"')), 0, `${name}: same shapes, same color`);
      assert.equal(await missing(icon('M4 12h16')), 1, `${name}: another icon`);
      assert.equal(await missing(icon(moon, 'style="color: rgb(242, 238, 230)"')), 1, `${name}: another color`);
      assert.equal(await missing(''), 1, `${name}: no icon`);
    }
    // Editor chrome and menu icons are not content the front end owes.
    assert.deepEqual(canvasParityMismatches(await sample(`<p>Shop</p>${icon('M4 12h16')}`), await sample('<p>Shop</p>')), []);
    // A canvas with nothing but icons is still an empty canvas.
    assert.deepEqual(canvasParityMismatches(await sample(icon(moon)), await sample('<p>Shop</p>')), [{ reason: 'empty_editor_canvas' }]);
  } finally {
    await browser.close();
  }
});

// An icon imported to the media library: the editor image points at the
// uploaded `.svg` file. The file's shapes decide, as a data URL's do, so an
// icon the front end lost, swapped or recolored is still reported, and so is
// one whose file can't be read.
test('a decorative inline SVG matches the editor image whose SVG file draws the same shapes', async (t) => {
  let browser;
  try { browser = await (await import('playwright')).chromium.launch(); } catch (error) { t.skip(`chromium unavailable: ${error.message.split('\n')[0]}`); return; }
  try {
    const page = await browser.newPage();
    const icon = (d, attributes = '') => `<svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" aria-hidden="true" ${attributes}><path d="${d}"></path><path d="m12 5 7 7-7 7"></path></svg>`;
    const arrow = 'M5 12h14';
    const requested = [];
    let html = '';
    await page.route('**/*', (route) => {
      const { hostname, pathname } = new URL(route.request().url());
      if (route.request().resourceType() === 'fetch') requested.push(hostname + pathname);
      if (pathname === '/') return route.fulfill({ contentType: 'text/html', body: `<main style="color: rgb(12, 18, 26)">${html}</main>` });
      if (pathname.endsWith('/arrow.svg')) return route.fulfill({ contentType: 'image/svg+xml', body: `<?xml version="1.0"?>${icon(arrow)}` });
      return route.fulfill({ status: 404, body: icon(arrow) });
    });
    const sample = async (content) => {
      html = content;
      await page.goto('http://site.test/');
      return page.locator('main').evaluate(sampleCanvas);
    };
    const image = (src) => `<p>Shop</p><figure><img alt="" width="16" height="16" src="${src}"></figure>`;
    const missing = async (src, content) => canvasParityMismatches(await sample(image(src)), await sample(`<p>Shop</p>${content}`)).length;
    assert.equal(await missing('/uploads/arrow.svg', icon(arrow, 'class="arrow"')), 0, 'same shapes, same color');
    assert.equal(await missing('/uploads/arrow.svg', icon('M4 12h16')), 1, 'another icon');
    assert.equal(await missing('/uploads/arrow.svg', icon(arrow, 'style="color: rgb(242, 238, 230)"')), 1, 'another color');
    assert.equal(await missing('/uploads/arrow.svg', ''), 1, 'no icon');
    assert.equal(await missing('/uploads/lost.svg', icon(arrow)), 1, 'a file that is not there');
    assert.equal(await missing('http://other.test/arrow.svg', icon(arrow)), 1, 'another origin');
    assert.equal(await missing('/uploads/photo.png', icon(arrow)), 1, 'a photo');
    assert.deepEqual([...new Set(requested)], ['site.test/uploads/arrow.svg', 'site.test/uploads/lost.svg'], 'only same-origin SVG files are read');
  } finally {
    await browser.close();
  }
});

// Issue #3958: the front end keeps a paragraph that only carries a link
// boxless (`display: contents`) and the editor canvas gives the same paragraph
// a block box so it can take focus (blocks-engine#8185). The visitor still
// reads the link's text in the paragraph's color and font, so the boxless
// front-end paragraph is sampled and matches the editor's. A boxless
// paragraph whose content renders nothing, or a hidden one, is not sampled.
test('a boxless front-end paragraph around a link matches the boxed editor paragraph', async (t) => {
  let browser;
  try { browser = await (await import('playwright')).chromium.launch(); } catch (error) { t.skip(`chromium unavailable: ${error.message.split('\n')[0]}`); return; }
  try {
    const page = await browser.newPage();
    const sample = async (html) => {
      await page.setContent(`<main style="color: rgb(3, 11, 166)">${html}</main>`);
      return page.locator('main').evaluate(sampleCanvas);
    };
    const link = '<a href="/">Back to start <b>↗</b></a>';
    const editor = await sample(`<header><p style="display: block">${link}</p></header>`);
    const frontend = await sample(`<header style="display: flex"><p style="display: contents">${link}</p></header>`);
    assert.deepEqual(frontend.map(({ tag, text }) => ({ tag, text })), [{ tag: 'P', text: 'Back to start ↗' }]);
    assert.deepEqual(canvasParityMismatches(editor, frontend), []);
    assert.deepEqual(await sample('<p style="display: contents"><a href="/" style="display: none">Gone</a></p><p style="display: none">Hidden</p>'), []);
  } finally {
    await browser.close();
  }
});

// RichText stores one space where two collapsible spaces meet across elements,
// and the front end paints one. Spaces that `white-space` preserves are painted,
// so an editor that lost one still differs.
test('text is compared as painted, so only painted spaces count', async (t) => {
  let browser;
  try { browser = await (await import('playwright')).chromium.launch(); } catch (error) { t.skip(`chromium unavailable: ${error.message.split('\n')[0]}`); return; }
  try {
    const page = await browser.newPage();
    const missing = async (editor, frontend) => {
      const sample = async (html) => { await page.setContent(`<main>${html}</main>`); return page.locator('main').evaluate(sampleCanvas); };
      return canvasParityMismatches(await sample(editor), await sample(frontend)).length;
    };
    const gap = '<span style="white-space: pre-wrap"> </span>';
    assert.equal(await missing('<p><span>Street 7</span> <br>Madrid</p>', '<p><span>Street 7 </span> <br>Madrid</p>'), 0);
    assert.equal(await missing('<p>One two</p>', '<p>One\n   <b> two</b></p>'), 0);
    // RichText's own inline pre-wrap does not make the editor's spaces painted.
    const field = (style, text) => `<p class="rich-text" contenteditable="true" style="${style}">${text}</p>`;
    assert.equal(await missing(field('white-space: pre-wrap', 'One  two\n three'), '<p>One  two\n three</p>'), 0);
    assert.equal(await missing(`<style>p { white-space: pre }</style>${field('white-space: pre-wrap', 'One two')}`, '<style>p { white-space: pre }</style><p>One  two</p>'), 1);
    assert.equal(await missing(`<p>One${gap}two</p>`, `<p>One${gap}${gap}two</p>`), 1);
    assert.equal(await missing('<p>Onetwo</p>', '<p>One <b>two</b></p>'), 1);
  } finally {
    await browser.close();
  }
});

// Issue #3843, the front page of a fresh import: the first editor load creates
// the user's global styles post, and saving a post flushes WordPress 7.2's
// rewrite rules under the site locale. For the probe user, whose locale
// differs, that switch re-registers the core post types and drops the
// `default-mode: template-locked` a theme added on `init`, so the page whose
// editor request created the post opened in `post-only` with its title field.
// The editor checks create the post before any editor opens.
test('the editor checks create the user global styles before any editor opens', async (t) => {
  const { mkdtempSync, writeFileSync, readFileSync, rmSync } = await import('node:fs');
  const { tmpdir } = await import('node:os');
  const { join } = await import('node:path');
  const { editorPages } = await import('../editor.mjs');
  const root = mkdtempSync(join(tmpdir(), 'editor-warm-'));
  t.after(() => rmSync(root, { recursive: true, force: true }));
  const log = join(root, 'wp.log');
  const cli = join(root, 'wp.mjs');
  // A WP-CLI that records each command and answers the ones editorPages parses.
  writeFileSync(cli, `import { appendFileSync } from 'node:fs';
const args = process.argv.slice(3);
appendFileSync(${JSON.stringify(log)}, JSON.stringify(args) + '\\n');
if (args[0] === 'user' && args[1] === 'list') process.stdout.write('admin');
if (args[0] === 'post' && args[1] === 'list') process.stdout.write('[]');
`);
  // No site answers: the login fails once the browser opens.
  await editorPages('http://127.0.0.1:9', '/srv/site', `node ${cli}`).catch(() => {});
  const commands = readFileSync(log, 'utf8').trim().split('\n').map((line) => JSON.parse(line));
  const warm = commands.findIndex(([command, code]) => command === 'eval' && /WP_Theme_JSON_Resolver::get_user_global_styles_post_id\(\)/.test(code));
  assert.notEqual(warm, -1, `no global styles warm-up in ${JSON.stringify(commands)}`);
  assert.ok(commands[warm].includes('--user=admin'), 'the post is created as the probe user, who may assign its theme term');
});

// A cart link's count badge stays `hidden` until the cart holds something. A
// visitor reads "Cart" in both places, so the badge's "0" is not its text. Text
// that is displayed on one side only is still reported.
test('text in an element that is not displayed is not part of the line', async (t) => {
  let browser;
  try { browser = await (await import('playwright')).chromium.launch(); } catch (error) { t.skip(`chromium unavailable: ${error.message.split('\n')[0]}`); return; }
  try {
    const page = await browser.newPage();
    const sample = async (html) => { await page.setContent(`<main>${html}</main>`); return page.locator('main').evaluate(sampleCanvas); };
    const cart = (badge) => `<p><a href="/cart/"><mark>Cart</mark>${badge}</a></p>`;
    const editor = await sample(cart(''));
    for (const badge of ['<mark hidden>0</mark>', '<span style="display: none"><b>0</b></span>']) {
      const frontend = await sample(cart(badge));
      assert.deepEqual(frontend.map((e) => e.text), ['Cart']);
      assert.deepEqual(canvasParityMismatches(editor, frontend), []);
    }
    assert.equal(canvasParityMismatches(editor, await sample(cart('<mark>0</mark>'))).length, 1);
    // A boxless paragraph's displayed content still counts.
    assert.deepEqual((await sample('<p style="display: contents"><a href="/">Back <i hidden>x</i></a></p>')).map((e) => e.text), ['Back']);
  } finally {
    await browser.close();
  }
});

// A WooCommerce Cart block opens in the editor on its filled view, drawn with
// WooCommerce's sample products, while a visitor with an empty cart reads the
// empty view. The canvas is compared in the view the visitor sees, so sample
// products are not missing text, and an empty view that differs, or a filled
// view on both sides, is still reported.
test('a cart is compared in the view the front end shows', async (t) => {
  let browser;
  try { browser = await (await import('playwright')).chromium.launch(); } catch (error) { t.skip(`chromium unavailable: ${error.message.split('\n')[0]}`); return; }
  try {
    const page = await browser.newPage();
    const filled = (shown, text = 'Sample hat') => `<div class="wp-block-woocommerce-filled-cart-block" data-view="woocommerce/filled-cart-block" ${shown ? '' : 'style="display: none"'}><h2>Products in cart</h2><p>${text}</p></div>`;
    const empty = (shown, text = 'Nothing here yet.') => `<div class="wp-block-woocommerce-empty-cart-block" data-view="woocommerce/empty-cart-block" ${shown ? '' : 'style="display: none"'}><p>${text}</p></div>`;
    const load = (html) => page.setContent(`<main><h1>My cart</h1>${html}</main>`);
    const front = async (html) => { await load(html); const main = page.locator('main'); return { samples: await main.evaluate(sampleCanvas), isEmpty: await main.evaluate(showsEmptyCart) }; };
    // An editor whose Cart block shows the view its `currentView` names.
    const editor = async (html, frontend, views = ['woocommerce/filled-cart-block', EMPTY_CART_VIEW]) => {
      await load(html);
      await page.evaluate((held) => {
        const attributes = { cart: { currentView: 'woocommerce/filled-cart-block' } };
        window.changes = [];
        const store = {
          getBlocksByName: (name) => (name === 'woocommerce/cart' ? ['cart'] : []), getBlockOrder: () => held, getBlockName: (id) => id, getBlockAttributes: (id) => attributes[id],
          updateBlockAttributes: (id, next) => { window.changes.push(next.currentView); attributes[id] = next; document.querySelectorAll('[data-view]').forEach((e) => { e.style.display = e.dataset.view === next.currentView ? '' : 'none'; }); },
        };
        window.wp = { data: { select: () => store, dispatch: () => store } };
      }, views);
      const restore = frontend.isEmpty ? await page.evaluate(setCartViews, { view: EMPTY_CART_VIEW }) : [];
      const samples = await page.locator('main').evaluate(sampleCanvas);
      await page.evaluate(setCartViews, { restore });
      return { samples, changes: await page.evaluate(() => window.changes) };
    };
    const missing = (a, b) => canvasParityMismatches(a.samples, b.samples).map((e) => e.text);

    const visitor = await front(empty(true));
    assert.equal(visitor.isEmpty, true);
    const same = await editor(filled(true) + empty(false), visitor);
    assert.deepEqual(missing(same, visitor), []);
    assert.deepEqual(same.changes, [EMPTY_CART_VIEW, 'woocommerce/filled-cart-block'], 'the filled view is restored');

    // The message the visitor should read is lost or changed.
    assert.deepEqual(missing(same, await front(empty(true, 'Another message.'))), ['Nothing here yet.']);
    // Text beside the cart is still owed.
    assert.deepEqual(missing(await editor(`<p>Free delivery</p>${filled(true)}${empty(false)}`, visitor), visitor), ['Free delivery']);
    // A filled cart on the front end is compared with the filled view.
    const shopper = await front(filled(true, 'Real hat') + empty(false));
    assert.equal(shopper.isEmpty, false);
    assert.deepEqual(missing(await editor(filled(true) + empty(false), shopper), shopper), ['Sample hat']);
    // A front end with no cart at all hides nothing.
    const none = await front('<p>Nothing here yet.</p>');
    assert.equal(none.isEmpty, false);
    assert.deepEqual(missing(await editor(filled(true) + empty(false), none), none), ['Products in cart', 'Sample hat']);
    // A Cart block that holds no empty view keeps the one it has.
    assert.deepEqual((await editor(filled(true), visitor, ['woocommerce/filled-cart-block'])).changes, []);
  } finally {
    await browser.close();
  }
});

// Blocks Engine holds a control's bare text as a core paragraph marked
// `blocksEngineControlLabel` and publishes it inside the `<a>` or `<button>`
// with no `<p>`. The visitor reads the same label. A label the front end lost,
// hid or painted differently is still reported, and so is an ordinary paragraph
// whose words only a link repeats.
test('an editor control label matches the text its control publishes', async (t) => {
  let browser;
  try { browser = await (await import('playwright')).chromium.launch(); } catch (error) { t.skip(`chromium unavailable: ${error.message.split('\n')[0]}`); return; }
  try {
    const page = await browser.newPage();
    // The editor's store lives in the page around the canvas iframe.
    await page.setContent('<iframe></iframe>');
    await page.evaluate(() => {
      const attributes = { label: { metadata: { blocksEngineControlLabel: true } }, text: {} };
      window.wp = { data: { select: () => ({ getBlockAttributes: (id) => attributes[id] }) } };
    });
    const canvas = page.frames()[1];
    const sample = async (html) => {
      await canvas.setContent(`<main style="color: rgb(20, 30, 40)">${html}</main>`);
      return canvas.locator('main').evaluate(sampleCanvas);
    };
    const editor = await sample('<p data-block="text">Workshops</p><div><div><p data-block="label">Join us</p></div></div>');
    const missing = async (html) => canvasParityMismatches(editor, await sample(`<p>Workshops</p>${html}`)).map((e) => e.text);
    assert.deepEqual(await missing('<a role="button"><span><span>Join us</span>\n<span aria-hidden="true"></span></span></a>'), []);
    assert.deepEqual(await missing('<button style="color: inherit; font-family: inherit">\n Join us </button>'), []);

    assert.deepEqual(await missing(''), ['Join us'], 'lost');
    assert.deepEqual(await missing('<a role="button"><span>Join</span></a>'), ['Join us'], 'other text');
    assert.deepEqual(await missing('<button style="color: inherit; font-family: inherit; display: none">Join us</button>'), ['Join us'], 'hidden');
    assert.deepEqual(await missing('<a style="color: rgb(200, 0, 0)">Join us</a>'), ['Join us'], 'another color');
    assert.deepEqual(await missing('<a style="font-family: monospace">Join us</a>'), ['Join us'], 'another font');
    assert.deepEqual(await missing('<div>Join us</div>'), ['Join us'], 'outside a control');
    const lost = await sample('<a>Workshops</a><a>Join us</a>');
    assert.deepEqual(canvasParityMismatches(editor, lost).map((e) => e.text), ['Workshops'], 'a link is not the paragraph');
  } finally {
    await browser.close();
  }
});
