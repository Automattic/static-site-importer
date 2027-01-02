// The faults that make a published page unusable in the editor, and the small
// differences that must not count as one.
import test from 'node:test';
import assert from 'node:assert/strict';
import { PNG } from 'pngjs';
import { editorBreakage, EDITOR_HEIGHT_LIMIT, seenPlaceholders } from '../editor-breakage.mjs';

const WIDTH = 400;
// A page with a headline on a dark banner and a paragraph on white.
function look({ height = 2000, banner = 0, headline = 40, text = 1000, ink = '255,255,255,255', placeholders = [] } = {}) {
  const png = new PNG({ width: WIDTH, height });
  for (let y = 0; y < height; y++) png.data.fill(y >= banner && y < banner + 120 ? 20 : 255, y * WIDTH * 4, (y + 1) * WIDTH * 4);
  const word = (value, y, color, block) => ({ text: value, rect: { x: 20, y, w: 90, h: 24 }, look: { color, opacity: 1 }, block, name: 'p' });
  return { png, height, placeholders, words: [word('Welcome', headline, ink, 1), word('Opening', text, '0,0,0,255', 2)] };
}
const names = (canvas) => editorBreakage(look(), look(canvas)).map(({ check }) => check);

test('an editor that shows the page as published has no breakage, and neither has a small difference', () => {
  assert.deepEqual(names({}), []);
  assert.deepEqual(names({ height: 2000 * (1 + EDITOR_HEIGHT_LIMIT), text: 1010 }), [], 'a height within the limit');
  assert.deepEqual(names({ ink: '150,150,150,255' }), [], 'text that is duller and still readable');
});

test('each fault that breaks the editor is found', () => {
  const [lost] = editorBreakage(look(), look({ banner: 300 }));
  assert.equal(lost.check, 'editor_unreadable_text', 'a headline whose banner moved away');
  assert.deepEqual(lost.evidence.texts.map(({ text, contrast }) => [text, contrast.editor]), [['Welcome', 1]]);
  const picker = { text: 'Select a layout:', block: 'core/group', rect: { x: 0, y: 500, w: 400, h: 120 } };
  assert.deepEqual(names({ placeholders: [picker] }), ['editor_placeholder']);
  const [taller] = editorBreakage(look(), look({ height: 3000, text: 2000 }));
  assert.equal(taller.check, 'editor_height');
  assert.deepEqual([taller.evidence.frontend, taller.evidence.editor, taller.evidence.starts_at], [2000, 3000, { text: 'Opening', y: 1000, moved: 1000 }]);
  assert.deepEqual(names({ height: 1900, text: 900 }), ['editor_height'], 'a section that collapsed');
  assert.deepEqual(names({ text: 1100 }), ['editor_height'], 'a section that grew above one that shrank');
});

test('only a placeholder that an owner sees counts', async (t) => {
  let browser;
  try { browser = await (await import('playwright')).chromium.launch(); } catch (error) { t.skip(`chromium unavailable: ${error.message.split('\n')[0]}`); return; }
  try {
    const page = await browser.newPage();
    await page.setContent(`<div data-type="core/group"><div class="components-placeholder" style="pointer-events:none">Select a layout:</div></div>
<div data-type="core/group"><div class="components-placeholder" style="display:none">Hidden</div></div>
<div data-type="core/image"><div class="components-placeholder" style="height:40px;border:1px solid #888"></div></div>
<div data-type="core/group"><div class="components-placeholder" style="width:32px;height:216px"><div style="display:none">Too narrow</div></div></div>
<div data-type="core/group" style="position:relative"><div class="components-placeholder">Under a photo</div><div style="position:absolute;inset:0;background:#ccc"></div></div>
<div data-type="jetpack/field-hidden"><div class="components-placeholder">Name <div class="components-base-control"><input></div></div></div>`);
    // Behind a picture that changes for a while, as one that loads does.
    await page.evaluate(() => {
      document.body.insertAdjacentHTML('beforeend', '<div data-type="core/cover" style="position:relative"><div class="components-placeholder">Behind</div><div id="loading" style="position:absolute;inset:0;background:#000"></div></div>');
      let shade = 0;
      const timer = setInterval(() => { document.getElementById('loading').style.background = `rgb(${shade += 5},0,0)`; if (shade >= 250) clearInterval(timer); }, 20);
    });
    assert.deepEqual((await seenPlaceholders(page.mainFrame())).map(({ text, block }) => [text, block]), [['Select a layout:', 'core/group'], ['', 'core/image']]);
  } finally { await browser.close(); }
});
