// A loop (a query or product template) draws one image block once per item:
// the active item holds the real block and every item has an inert preview,
// all with one block id. The saved-image probe must act on the real block, and
// still report a looped image an owner cannot select or whose edit is lost.
import test from 'node:test';
import assert from 'node:assert/strict';
import { probedImages, replaceImage } from '../editor.mjs';

const BASE = 'http://site.test';
const picture = (name) => `${BASE}/uploads/${name}.png`;

// The editor in miniature, with the markup the block editor gives a loop of
// three items: previews first where the active item is not the first one. Its
// Media Library lists the image's own picture first, unselected, as it does for
// an imported image without an attachment ID.
const editor = ({ live = '', cover = '', active = 1 } = {}) => {
  const figure = `<figure data-type="core/image" data-block="looped"><img alt="" src="${picture('own')}"></figure>`;
  const preview = (hidden) => `<li role="button" style="${hidden ? 'display:none' : ''}"><article inert>${figure}</article></li>`;
  const items = [0, 1, 2].map((at) => (at === active ? `<li id="active" style="${live}"><article>${figure}</article>${cover}</li>` : '') + preview(at === active)).join('');
  return `<style>ul{margin:0;padding:0;list-style:none}li{position:relative}figure{margin:0;width:200px;height:60px;background:#ccc}img{display:block;width:100%;height:100%}
.cover{position:absolute;inset:0;background:#fff}</style><ul>${items}</ul>
<figure data-type="core/image" data-block="single" style="height:40px"><img alt="" src="${picture('single')}"></figure>
<button id="replace" hidden>Replace</button><div role="menuitem" id="open" hidden>Media Library</div>
<div role="dialog" id="dialog" hidden><button role="tab">Media Library</button>
<div class="attachment" data-id="own">own</div><div class="attachment" data-id="other">other</div><button id="choose">Select</button></div>
<script>{
const show = (id, on) => { document.getElementById(id).hidden = !on; };
let selected = null, chosen = null;
window.saved = 0;
for (const block of document.querySelectorAll('[data-block]')) block.addEventListener('click', () => { selected = block.dataset.block; show('replace', true); });
document.getElementById('replace').addEventListener('click', () => show('open', true));
document.getElementById('open').addEventListener('click', () => { show('open', false); show('dialog', true); });
for (const item of document.querySelectorAll('.attachment')) item.addEventListener('click', () => { chosen = item.dataset.id; item.setAttribute('aria-checked', 'true'); });
document.getElementById('choose').addEventListener('click', () => {
  for (const image of document.querySelectorAll('[data-block="' + selected + '"] img')) image.src = '${BASE}/uploads/' + chosen + '.png';
  show('dialog', false);
});
window.wp = {
  media: { attachment: (id) => ({ get: () => '${BASE}/uploads/' + id + '.png' }) },
  data: {
    dispatch: () => ({ removeAllNotices: (type) => document.querySelector('.notice.' + type)?.remove(), clearSelectedBlock: () => { selected = null; show('replace', false); }, savePost: async () => { window.saved++; } }),
    select: () => ({ isSavingPost: () => false, didPostSaveRequestFail: () => false, isEditedPostDirty: () => false }),
  },
};
}</script>`;
};

async function withTab(t, run) {
  let browser;
  try { browser = await (await import('playwright')).chromium.launch(); } catch (error) { t.skip(`chromium unavailable: ${error.message.split('\n')[0]}`); return; }
  try {
    const tab = await browser.newPage();
    tab.setDefaultTimeout(1500);
    await run(tab);
  } finally { await browser.close(); }
}

// The front end of the loop: the saved picture once per item when it renders
// the saved template. Another image already shows the replacement.
const front = (tab, { ignoresTemplate = false } = {}) => async () => {
  const src = await tab.locator('#active img').getAttribute('src');
  const own = ignoresTemplate || !await tab.evaluate(() => window.saved) ? picture('own') : src;
  return ['other', ...Array(3).fill(own)].map((path) => new URL(path === 'other' ? picture('other') : path).pathname);
};

test('a looped image is probed once, on the copy its owner can select', async (t) => withTab(t, async (tab) => {
  for (const active of [0, 1, 2]) {
    await tab.setContent(editor({ active }));
    const probes = await probedImages(tab);
    assert.equal(probes.length, 2, 'one probe per block, not per copy');
    assert.equal(await probes[0].image.evaluate((figure) => figure.closest('li').id), 'active');
    await replaceImage(tab, probes[0], BASE, front(tab));
    assert.equal(await tab.locator('#active img').getAttribute('src'), picture('other'), 'the owner sees another picture than before');
  }
}));

test('a notice over the toolbar does not stop the image probe', async (t) => withTab(t, async (tab) => {
  await tab.setContent(editor() + '<div class="notice snackbar" style="position:fixed;inset:200px 0 0;background:#000">Post updated.</div>');
  const [probe] = await probedImages(tab);
  await replaceImage(tab, probe, BASE, front(tab));
  assert.equal(await tab.locator('#active img').getAttribute('src'), picture('other'));
}));

test('a looped image its owner cannot select is reported', async (t) => withTab(t, async (tab) => {
  for (const [why, blocked] of [
    ['content covers the active copy', { cover: '<div class="cover"></div>' }],
    ['only inert previews are visible', { live: 'display:none' }],
  ]) {
    await tab.setContent(editor(blocked));
    const [probe] = await probedImages(tab);
    await assert.rejects(replaceImage(tab, probe, BASE, front(tab)), /Timeout/, why);
    assert.equal(await tab.evaluate(() => window.saved), 0, why);
  }
}));

test('a looped image whose edit the front end ignores is reported', async (t) => withTab(t, async (tab) => {
  await tab.setContent(editor());
  const [probe] = await probedImages(tab);
  await assert.rejects(replaceImage(tab, probe, BASE, front(tab, { ignoresTemplate: true })), /Replacement image absent from frontend/);
}));
