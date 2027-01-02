// Runs only on the disposable WP Codebox preview, after the visual and control scores.
import { renameSync, writeFileSync } from 'node:fs';
import { randomBytes } from 'node:crypto';
import { chromium } from 'playwright';
import { centreHit, loginEditor, openEditor, opensUnsaved, probedImages, reachable, replaceImage, saveEdit, seenText, typeIntoBlock, uncoveredPoint } from '../import-loop/editor.mjs';
import { editorChromeTargetUrl } from './steps/editor-chrome-target.mjs';
import { EDITING_TIMEOUT, notMeasured, unmeasuredEditing } from './editing-results.mjs';
import { checkPublishedEdit, publishedSnapshot } from './published-edit.mjs';

const none = { status: 'none' };
const short = (text) => String(text).split('\n')[0].trim().slice(0, 220).replace(/[.!?]+$/, '');
const reason = (error) => `${short(error.message || error)}.`;
const caseName = { heading: 'heading', paragraph: 'paragraph', link: 'link or button', unchanged_save: 'front page save without an edit' };
const unavailable = (error) => !error.saveRejected && (error.unmeasured || error.name === 'TimeoutError' || /target page.*closed|browser.*disconnected|page crashed|net::ERR_/i.test(error.message));
const save = (page) => saveEdit(page, 15_000, { requireSaveable: true });

async function visibleTargets(frame, selector, { text = true, limit = 1 } = {}) {
  const shown = [];
  const candidates = frame.locator(selector).filter({ visible: true });
  for (const target of await candidates.all()) {
    if (!await target.evaluate(reachable)) continue;
    if (!await target.evaluate(text ? seenText : (img) => img.checkVisibility({ opacityProperty: true, visibilityProperty: true }))) continue;
    await target.scrollIntoViewIfNeeded();
    if (!await target.evaluate(text ? centreHit : uncoveredPoint)) continue;
    shown.push(target);
    if (shown.length === limit) break;
  }
  return shown;
}

async function changeLink(page, target, marker, href, button) {
  if (button) await typeIntoBlock(page, target, ` ${marker}`, false);
  else await target.click();
  // Open the normal rich-text link popover from the selected label.
  await page.keyboard.press('ControlOrMeta+k');
  const edit = page.getByRole('button', { name: /^edit link$/i }).filter({ visible: true }).first();
  const popover = page.locator('.block-editor-link-control').filter({ visible: true }).first();
  if (!await popover.count() && button) {
    const toolbar = page.getByRole('button', { name: /^link$/i }).filter({ visible: true }).first();
    if (await toolbar.count()) await toolbar.click();
  }
  if (await edit.count()) await edit.click();
  const field = async (input, value) => {
    await input.click();
    await page.keyboard.press('ControlOrMeta+a');
    await page.keyboard.insertText(value);
  };
  const label = popover.getByRole('textbox', { name: /^text$/i });
  if (!button) {
    if (!await label.isVisible()) throw new Error('the editor did not offer a link label field');
    await field(label, `${await label.inputValue()} ${marker}`);
  }
  const address = popover.getByRole('combobox').or(popover.getByRole('textbox', { name: /url|address|search/i })).filter({ visible: true }).first();
  if (!await address.isVisible()) throw new Error('the editor did not offer an address field');
  await field(address, href);
  const apply = popover.getByRole('button', { name: /^(save|apply|submit)$/i }).filter({ visible: true }).first();
  if (await apply.isVisible()) await apply.click();
  else await page.keyboard.press('Enter');
}

async function score(url, results, record) {
  const browser = await chromium.launch();
  try {
    const viewport = { width: 1280, height: 900 };
    const editor = await browser.newPage({ viewport });
    const front = await browser.newPage({ viewport, reducedMotion: 'reduce' });
    // Routing disables the browser's HTTP cache, including cached redirects.
    await front.route('**/*', (route) => route.continue());
    editor.setDefaultTimeout(7_000);
    front.setDefaultTimeout(7_000);
    const snapshot = () => publishedSnapshot(front, url);
    const baseline = await snapshot();
    // Codebox's disposable Playground WordPress uses its default admin account.
    await loginEditor(editor, url, 'admin', 'password');
    await openEditor(editor, new URL(editorChromeTargetUrl(), url).href, 30_000);
    const editorUrl = editor.url();
    // Use the real post's raw bytes when resetting, not Gutenberg's serialization.
    const original = await editor.evaluate(() => {
      const { id, type, content } = window.wp.data.select('core/editor').getCurrentPost();
      return { id, type, content: content?.raw ?? content };
    });
    if (typeof original.content !== 'string') throw new Error('Could not read the original front page content');
    const restore = () => editor.evaluate(async ({ id, type, content }) => {
      const path = window.wp.data.select('core').getEntityConfig('postType', type).baseURL;
      await window.wp.apiFetch({ path: `${path}/${id}`, method: 'POST', data: { content } });
    }, original);
    const marker = `Edit${randomBytes(4).toString('hex')}`;
    const href = `https://example.com/${marker}`;
    const frame = async () => {
      const iframe = editor.locator('iframe[name="editor-canvas"]');
      const canvas = await iframe.count() ? editor.frameLocator('iframe[name="editor-canvas"]') : editor;
      await canvas.locator('.is-root-container').first().waitFor({ state: 'attached' });
      return canvas;
    };
    let needsRestore = false;
    const run = async (kind, action, index) => {
      let name = index === undefined ? caseName[kind] : `picture ${index + 1}`;
      let measured = false;
      let result;
      try {
        if (needsRestore) {
          await restore();
          try { checkPublishedEdit(baseline, await snapshot()); }
          catch (error) { throw new Error(`Could not restore the published page after the preceding case: ${reason(error)}`); }
          await openEditor(editor, editorUrl, 30_000);
          needsRestore = false;
        }
        result = await action(await frame(), (label) => {
          name += label ? ` “${short(label)}”` : '';
          needsRestore = measured = true;
        });
      } catch (error) {
        result = !measured || unavailable(error) ? notMeasured(reason(error)) : { status: 'failed', reason: `The ${name}: ${reason(error)}` };
      }
      if (index === undefined) results[kind] = result;
      else results.pictures[index] = result;
      record();
    };
    await run('unchanged_save', async (_frame, start) => {
      // Record opening-induced changes only if they actually affect the saved page.
      await opensUnsaved(editor).catch((error) => { if (!error.evidence?.changed) throw error; });
      start();
      await save(editor);
      checkPublishedEdit(baseline, await snapshot());
      return { status: 'passed' };
    });
    for (const kind of ['heading', 'paragraph']) await run(kind, async (canvas, start) => {
      const tags = kind === 'heading' ? 'h1,h2,h3,h4,h5,h6' : 'p';
      const [target] = await visibleTargets(canvas, `.is-root-container :is(${tags}):not(.block-editor-default-block-appender *)`);
      if (!target) return none;
      const { tag, editable } = await target.evaluate((el) => ({ tag: el.localName, editable: el.isContentEditable }));
      const label = await target.innerText();
      start(label);
      if (!editable) throw new Error('the visible text was not directly editable');
      await typeIntoBlock(editor, target, ` ${marker}`, false);
      await save(editor);
      checkPublishedEdit(baseline, await snapshot(), { tag, marker, label });
      return { status: 'passed' };
    });
    await run('link', async (canvas, start) => {
      const [target] = await visibleTargets(canvas, '.is-root-container :is(a[href], button, [data-type="core/button"] [contenteditable="true"]):not(.components-button, :has([contenteditable="true"]))');
      if (!target) return none;
      const { button, editable } = await target.evaluate((el) => ({ button: Boolean(el.closest('[data-type="core/button"]')), editable: el.isContentEditable }));
      const label = await target.innerText();
      start(label);
      if (!editable) throw new Error('the visible label was not directly editable');
      await changeLink(editor, target, marker, href, button);
      await save(editor);
      checkPublishedEdit(baseline, await snapshot(), { tag: 'a', marker, href, label });
      return { status: 'passed' };
    });
    for (let index = 0; index < 2; index++) await run('pictures', async (canvas, start) => {
      const shown = await visibleTargets(canvas, '.is-root-container img', { text: false, limit: index + 1 });
      const img = shown[index];
      if (!img) return none;
      start(await img.getAttribute('alt') || (await img.getAttribute('src'))?.split('/').pop());
      const id = await img.evaluate((el) => el.closest('[data-type="core/image"]')?.dataset.block);
      const probes = id ? await probedImages(canvas, Infinity) : [];
      const probe = probes.find((candidate) => candidate.id === id);
      if (!probe) throw new Error('the visible picture had no replaceable Image block');
      let after;
      let first = true;
      const edit = await replaceImage(editor, probe, url, async () => {
        const elements = first ? baseline : (after = await snapshot());
        first = false;
        return elements.filter((el) => el.loaded).map((el) => el.src);
      }, { requireDifferent: true, save });
      checkPublishedEdit(baseline, after, edit);
      return { status: 'passed' };
    });
  } finally { await browser.close().catch(() => {}); }
}

const [, , url, out] = process.argv;
const results = unmeasuredEditing(EDITING_TIMEOUT);
const record = () => {
  writeFileSync(`${out}.tmp`, JSON.stringify(results));
  renameSync(`${out}.tmp`, out);
};
record();
try {
  await score(url, results, record);
} catch (error) {
  const fallback = unmeasuredEditing(reason(error));
  for (const key of ['heading', 'paragraph', 'link', 'unchanged_save']) {
    if (results[key].reason === EDITING_TIMEOUT) results[key] = fallback[key];
  }
  results.pictures = results.pictures.map((value, index) => value.reason === EDITING_TIMEOUT ? fallback.pictures[index] : value);
  record();
}
