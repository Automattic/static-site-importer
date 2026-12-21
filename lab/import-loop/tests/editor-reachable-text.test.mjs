// The editor's text probes click the first editable text the owner can reach.
// A source can keep an off-screen copy of its navigation for measuring (left
// of the page, aria-hidden and inert, its text visible inside a hidden box),
// and an import keeps it as the source has it. Playwright calls that text
// visible, but a click on it times out "outside of the viewport", so the
// probe must skip it for the page's real text.
import test from 'node:test';
import assert from 'node:assert/strict';
import { reachable } from '../editor.mjs';

const page = `<style>body{margin:0}.measure{visibility:hidden;position:absolute;top:0;left:-9999px}.measure p{visibility:visible}</style>
<div class="is-root-container">
<div class="measure" aria-hidden="true"><a><p id="measured">Title page</p></a></div>
<div inert><p id="inert">Inert text</p></div>
<p id="empty" style="width:0;height:0;overflow:hidden"></p>
<p id="real">Murals and past projects</p>
<p id="below" style="margin-top:2000px">Text further down the page</p>
</div>`;

test('the text probe skips an off-canvas measuring copy and inert text', async (t) => {
  let browser;
  try { browser = await (await import('playwright')).chromium.launch(); } catch (error) { t.skip(`chromium unavailable: ${error.message.split('\n')[0]}`); return; }
  try {
    const tab = await browser.newPage({ viewport: { width: 600, height: 400 } });
    await tab.setContent(page);
    assert.equal(await tab.locator('#measured').isVisible(), true, 'Playwright calls the off-canvas copy visible');
    const reach = (id) => tab.locator(`#${id}`).evaluate(reachable);
    assert.equal(await reach('measured'), false, 'text left of the canvas cannot be scrolled to');
    assert.equal(await reach('inert'), false, 'inert text cannot be edited');
    assert.equal(await reach('empty'), false, 'a boxless block has nothing to click');
    assert.equal(await reach('real'), true, 'the page text is reachable');
    assert.equal(await reach('below'), true, 'text below the viewport is reached by scrolling');
    await tab.mouse.wheel(0, 1500);
    assert.equal(await reach('real'), true, 'scrolling the canvas does not make text above unreachable');
  } finally { await browser.close(); }
});
