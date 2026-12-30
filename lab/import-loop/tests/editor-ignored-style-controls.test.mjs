// editor_block_controls gives a block a text colour and reads the text inside
// it on the front end. Text only a screen reader gets (WordPress's
// `.screen-reader-text`: a 1px clipped box) shows no colour, so a stylesheet
// colour on it is no ignored control. Visible text that keeps a stylesheet
// colour still is.
import test from 'node:test';
import assert from 'node:assert/strict';
import { ignoredStyleControls } from '../editor.mjs';

const probe = { name: 'core/group', color: '#0b1c99', rgb: 'rgb(11, 28, 153)' };
const page = (inner) => `<style>
.sr{position:absolute!important;width:1px;height:1px;margin:-1px;padding:0;border:0;overflow:hidden;clip-path:inset(50%);color:#404040}
.small{position:absolute;width:1px;height:1px;color:#404040}
.painted{color:#404040}</style>
<div style="color:#0b1c99;font-size:37px;padding-top:23px"><p>Plain</p>${inner}</div>`;

test('a group text colour is judged on the text it can show', async (t) => {
  let browser;
  try { browser = await (await import('playwright')).chromium.launch(); } catch (error) { t.skip(`chromium unavailable: ${error.message.split('\n')[0]}`); return; }
  try {
    const tab = await browser.newPage({ viewport: { width: 600, height: 400 } });
    const missing = async (inner) => { await tab.setContent(page(inner)); return (await tab.evaluate(ignoredStyleControls, [probe])).flatMap((block) => block.missing); };
    assert.deepEqual(await missing(''), []);
    assert.deepEqual(await missing('<span class="sr">Opens a list</span>'), [], 'screen-reader-only text shows no colour');
    assert.deepEqual(await missing('<span class="sr"><b>Opens a list</b></span>'), [], 'nor does an element inside it');
    assert.match((await missing('<span class="sr">Opens a list</span><span class="painted">Small</span>'))[0], /^text color rgb\(64, 64, 64\) on <span class="painted">$/, 'visible text after it is still read');
    assert.equal((await missing('<span class="small">Overflowing text</span>')).length, 1, 'text that overflows a 1px box is visible');
    assert.deepEqual(await missing('<span style="color:#404040">Own colour</span>'), [], 'a colour setting of its own wins');
  } finally { await browser.close(); }
});
