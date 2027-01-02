// The editor's saved-image probe clicks a part of the image block that the
// block itself receives. A badge laid over the middle of a picture (as the
// source draws it) must not make the probe click the badge.
import test from 'node:test';
import assert from 'node:assert/strict';
import { probedImages, selectImage, uncoveredPoint, withoutHiddenImages } from '../editor.mjs';

const page = (overlay) => `<style>body{margin:0}.card{position:relative;width:400px;height:160px;display:flex;align-items:center;justify-content:center}
figure{margin:0;width:100%;height:100%}img{display:block;width:100%;height:100%}.badge{position:absolute;background:#222;color:#fff;padding:8px 16px}
.cover{position:absolute;inset:0;background:#fff}</style>
<div class="card"><figure><img alt="" src="data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 4 2'/%3E"></figure>${overlay}</div>`;

test('the probe point avoids a badge over the image centre', async (t) => {
  let browser;
  try { browser = await (await import('playwright')).chromium.launch(); } catch (error) { t.skip(`chromium unavailable: ${error.message.split('\n')[0]}`); return; }
  try {
    const tab = await browser.newPage({ viewport: { width: 600, height: 400 } });
    const hits = async (overlay) => {
      await tab.setContent(page(overlay));
      return tab.locator('figure').evaluate(uncoveredPoint);
    };
    assert.deepEqual(await hits(''), { x: 200, y: 80 }, 'an uncovered image is clicked at its centre');
    const point = await hits('<span class="badge">Label over the picture</span>');
    assert.ok(point && (point.x !== 200 || point.y !== 80), 'a covered centre moves the click');
    const target = await tab.evaluate(({ x, y }) => document.elementFromPoint(x, y)?.tagName, point);
    assert.equal(target, 'IMG', 'the chosen point reaches the image');
    assert.equal(await hits('<div class="cover"></div>'), null, 'a fully covered image has no point');
  } finally { await browser.close(); }
});

// A collage: five pictures laid over a sixth cover all nine usual spots and
// leave open strips between them, where an owner would click.
const collage = `<style>body{margin:0}figure{position:absolute;margin:0;left:0;top:0;width:400px;height:400px;background:#ccc}
i{position:absolute;background:#345}</style><figure></figure>
<i style="left:0;top:0;width:150px;height:150px"></i><i style="left:250px;top:0;width:150px;height:150px"></i>
<i style="left:0;top:250px;width:150px;height:150px"></i><i style="left:250px;top:250px;width:150px;height:150px"></i>
<i style="left:160px;top:160px;width:80px;height:80px"></i>`;

// The editor in miniature: selecting an image opens a toolbar above it that
// covers the image before it, until the selection is cleared.
const editor = `<style>body{margin:0}figure{margin:0;width:400px;height:60px;background:#ccc}#bar{position:absolute;left:0;top:0;width:400px;height:60px;background:#fff}</style>
<figure id="one"></figure><figure id="two"></figure><div id="bar" hidden></div><script>
let selected = null;
const bar = document.getElementById('bar');
const select = (id) => { selected = id; bar.hidden = id !== 'two'; };
for (const figure of document.querySelectorAll('figure')) figure.addEventListener('click', () => select(figure.id));
window.wp = { data: { dispatch: () => ({ clearSelectedBlock: () => select(null) }) } };
</script>`;

test('the probe reaches an image between overlapping pictures and under the last selection toolbar', async (t) => {
  let browser;
  try { browser = await (await import('playwright')).chromium.launch(); } catch (error) { t.skip(`chromium unavailable: ${error.message.split('\n')[0]}`); return; }
  try {
    const tab = await browser.newPage({ viewport: { width: 600, height: 500 } });
    tab.setDefaultTimeout(2000);
    await tab.setContent(collage);
    const point = await tab.locator('figure').evaluate(uncoveredPoint);
    assert.ok(point, 'a strip between the pictures is found');
    assert.equal(await tab.evaluate(({ x, y }) => document.elementFromPoint(x, y)?.tagName, point), 'FIGURE', 'the strip reaches the image');

    await tab.setContent(editor);
    await selectImage(tab, tab.locator('#two'));
    assert.equal(await tab.evaluate(() => document.getElementById('bar').hidden), false, 'the selected image shows its toolbar');
    await selectImage(tab, tab.locator('#one'));
    assert.equal(await tab.evaluate(() => selected), 'one', 'the toolbar of the last image does not take the click');

    await tab.setContent(`${editor}<div style="position:absolute;inset:0;background:#fff"></div>`);
    await assert.rejects(selectImage(tab, tab.locator('#one')), /Timeout/, 'a fully covered image still fails');
  } finally { await browser.close(); }
});

// A scroll effect: the picture is taller than its section, which clips it, and
// sticks to the top of the window, so each scroll moves it in the section. The
// next section covers the part that would show below.
const sticky = `<style>body{margin:0}.gap{height:1600px}section{position:relative;height:350px}.layer{position:absolute;inset:0;overflow:clip}
.track{height:2700px;margin-top:-1200px}figure{position:sticky;top:0;margin:0;width:600px;height:900px;background:#ccc}</style>
<div class="gap"></div><section><div class="layer"><div class="track"><figure></figure></div></div></section><div class="gap"></div><script>
let selected = false;
document.querySelector('figure').addEventListener('click', () => { selected = true; });
window.wp = { data: { dispatch: () => ({ clearSelectedBlock: () => { selected = false; } }) } };
</script>`;

test('the probe clicks the part of a scroll-effect picture that its section shows', async (t) => {
  let browser;
  try { browser = await (await import('playwright')).chromium.launch(); } catch (error) { t.skip(`chromium unavailable: ${error.message.split('\n')[0]}`); return; }
  try {
    const tab = await browser.newPage({ viewport: { width: 600, height: 900 } });
    tab.setDefaultTimeout(2000);
    // In a frame, as the editor's canvas is, away from the window's corner.
    await tab.setContent('<style>body{margin:0}iframe{position:absolute;left:0;top:100px;width:600px;height:800px;border:0}</style><iframe name="editor-canvas"></iframe>');
    await tab.evaluate((html) => { document.querySelector('iframe').srcdoc = html; }, sticky);
    await tab.evaluate(() => { window.wp = { data: { dispatch: () => ({ clearSelectedBlock() {} }) } }; });
    const canvas = tab.frameLocator('iframe');
    await canvas.locator('figure').waitFor();
    await selectImage(tab, canvas.locator('figure'));
    assert.equal(await canvas.locator('body').evaluate(() => selected), true);

    await canvas.locator('section').evaluate((section) => section.insertAdjacentHTML('beforeend', '<div style="position:absolute;inset:0;background:#fff"></div>'));
    await assert.rejects(selectImage(tab, canvas.locator('figure')), /Timeout/, 'one that its section covers still fails');
  } finally { await browser.close(); }
});

test('each probe keeps its own image when an earlier one stops being visible', async (t) => {
  let browser;
  try { browser = await (await import('playwright')).chromium.launch(); } catch (error) { t.skip(`chromium unavailable: ${error.message.split('\n')[0]}`); return; }
  try {
    const tab = await browser.newPage();
    tab.setDefaultTimeout(2000);
    const figure = (id, style = '') => `<figure data-type="core/image" data-block="${id}" style="width:50px;height:50px;${style}"></figure>`;
    await tab.setContent(figure('a') + figure('hidden', 'display:none') + figure('b') + `<div style="opacity:0">${figure('faded')}</div>` + figure('c'));
    const probes = await probedImages(tab);
    await tab.evaluate(() => { document.querySelector('[data-block="a"]').style.width = '0'; });
    const ids = [];
    for (const { image } of probes) ids.push(await image.getAttribute('data-block'));
    assert.deepEqual(ids, ['a', 'b', 'c']);
    assert.equal((await probedImages(tab, 1)).length, 1, 'the number of probes is bounded');
  } finally { await browser.close(); }
});

// A closed panel is drawn as a box with no width or no height that hides its
// overflow. Its images keep their own size, but no visitor or owner sees them.
test('an image in a closed panel is not probed', async (t) => {
  let browser;
  try { browser = await (await import('playwright')).chromium.launch(); } catch (error) { t.skip(`chromium unavailable: ${error.message.split('\n')[0]}`); return; }
  try {
    const tab = await browser.newPage({ viewport: { width: 600, height: 400 } });
    const figure = (id, style = '') => `<figure data-type="core/image" data-block="${id}" style="margin:0;width:80px;height:80px;${style}"></figure>`;
    const box = (style, inner) => `<div style="position:relative;${style}">${inner}</div>`;
    await tab.setContent([
      box('width:0;height:210px;overflow:hidden', figure('no-width')),
      box('height:0;overflow:hidden', box('', figure('no-height'))),
      box('width:0;height:90px', figure('spills-out')),
      box('width:0;height:90px;overflow-y:clip', figure('clipped-other-axis')),
      box('width:100px;height:90px;overflow:hidden', box('width:300px;display:flex', figure('slide', 'flex:none;margin-left:150px'))),
      `<div style="position:relative"><div style="height:0;overflow:hidden">${figure('escapes', 'position:absolute;top:0;left:300px')}</div></div>`,
      box('width:200px;height:90px', `${figure('covered')}<div style="position:absolute;inset:0;background:#fff"></div>`),
    ].join(''));
    const ids = [];
    for (const { image } of await probedImages(tab, 10)) ids.push(await image.getAttribute('data-block'));
    assert.deepEqual(ids, ['spills-out', 'clipped-other-axis', 'slide', 'escapes', 'covered']);
  } finally { await browser.close(); }
});

// A source can lay an opaque panel over leftover icons, and the import keeps
// both. Nobody sees such an icon, but one that only the editor covers, or that
// shows through what covers it, is a defect.
test('an image the published page hides too is not probed', async (t) => {
  let browser;
  try { browser = await (await import('playwright')).chromium.launch(); } catch (error) { t.skip(`chromium unavailable: ${error.message.split('\n')[0]}`); return; }
  try {
    const box = (inner, cover) => `<div style="position:relative;width:200px;height:90px">${inner}${cover ? `<div style="position:absolute;inset:0;background:${cover}"></div>` : ''}</div>`;
    const icon = '<svg style="display:block;width:80px;height:80px" viewBox="0 0 8 8"><circle cx="4" cy="4" r="4" fill="#080"/></svg>';
    const cards = [
      { id: 'open' },
      { id: 'panel', editor: '#123', site: '#123' },
      { id: 'editor-only', editor: '#123' },
      { id: 'see-through', editor: 'transparent', site: 'transparent' },
      { id: 'site-see-through', editor: '#123', site: '#1238' },
    ];
    const tab = await browser.newPage({ viewport: { width: 600, height: 300 } });
    await tab.setContent('<style>body{margin:0}</style>' + cards.map(({ id, editor }) => box(`<figure data-type="core/image" data-block="${id}" style="margin:0;width:80px;height:80px">${icon}</figure>`, editor)).join(''));
    await tab.evaluate(() => { window.wp = { data: { dispatch: () => ({ clearSelectedBlock: () => {} }) } }; });
    const openFront = async (viewport) => {
      const front = await browser.newPage({ viewport });
      await front.setContent('<style>body{margin:0}</style>' + cards.map(({ site }) => box(icon, site)).join(''));
      return front;
    };
    const ids = async (limit) => {
      const found = [];
      for (const { image } of await withoutHiddenImages(tab, await probedImages(tab, 10), openFront, limit)) found.push(await image.getAttribute('data-block'));
      return found;
    };
    assert.deepEqual(await ids(10), ['open', 'editor-only', 'see-through', 'site-see-through']);
    assert.deepEqual(await ids(2), ['open', 'editor-only'], 'a hidden image takes no place among the bounded probes');
    assert.equal(await tab.locator('figure[style*="opacity"]').count(), 0, 'the images are left as they were');
  } finally { await browser.close(); }
});
