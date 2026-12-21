// The editor's text probes click editable text the owner can see. A source
// can draw each text box twice (Canva): a transparent, unselectable copy and,
// on top of it at the same box, the visible copy. Playwright calls both
// visible, and a click on the transparent copy times out as the visible copy
// intercepts it. A blank spacer paragraph (only `&nbsp;`) paints nothing.
// The probe skips both, and takes text that receives a click at its own
// centre (centreHit), where Playwright clicks.
import test from 'node:test';
import assert from 'node:assert/strict';
import { seenText, centreHit } from '../editor.mjs';

const page = `<style>body{margin:0}.twin{position:relative;height:40px}.twin>div{position:absolute;inset:0}
.clear{color:rgba(0,0,0,0);-webkit-text-fill-color:rgba(0,0,0,0);user-select:none}</style>
<div class="is-root-container">
<div class="twin">
<div><p id="under" class="clear">Bratskeller LLC (2023- Present)</p></div>
<div><p id="over">Bratskeller LLC (2023- Present)</p></div>
</div>
<p id="spans"><span class="clear">Hidden run</span> <span>shown run</span></p>
<p id="spacer" class="clear">&nbsp;</p>
<p id="blank">&nbsp; </p>
<p id="fill" style="-webkit-text-fill-color:transparent">Transparent fill</p>
<div style="opacity:0"><p id="faded">Text in a transparent layer</p></div>
<p id="plain">Plain text</p>
</div>`;

test('the text probe takes painted text that receives its own click', async (t) => {
  let browser;
  try { browser = await (await import('playwright')).chromium.launch(); } catch (error) { t.skip(`chromium unavailable: ${error.message.split('\n')[0]}`); return; }
  try {
    const tab = await browser.newPage({ viewport: { width: 600, height: 400 } });
    await tab.setContent(page);
    assert.equal(await tab.locator('#under').isVisible(), true, 'Playwright calls the transparent copy visible');
    const seen = (id) => tab.locator(`#${id}`).evaluate(seenText);
    assert.equal(await seen('under'), false, 'a transparent copy paints no text');
    assert.equal(await seen('over'), true, 'the visible copy paints its text');
    assert.equal(await seen('spans'), true, 'one painted run makes the block seen');
    assert.equal(await seen('spacer'), false, 'a transparent spacer paints nothing');
    assert.equal(await seen('blank'), false, 'a blank block has no text to click');
    assert.equal(await seen('fill'), false, 'a transparent text fill paints no text');
    assert.equal(await seen('faded'), false, 'text in a fully transparent layer is unseen');
    assert.equal(await seen('plain'), true, 'plain text is seen');
    const hit = (id) => tab.locator(`#${id}`).evaluate(centreHit);
    assert.equal(await hit('under'), false, 'the visible copy covers the transparent one');
    assert.equal(await hit('over'), true, 'the visible copy receives its own click');
    assert.equal(await hit('plain'), true, 'uncovered text receives its own click');
  } finally { await browser.close(); }
});
