// Runs only on the disposable WP Codebox preview, after the visual and control scores.
import { renameSync, writeFileSync } from 'node:fs';
import { randomBytes } from 'node:crypto';
import { chromium } from 'playwright';
import { centreHit, loginEditor, openEditor, opensUnsaved, probedImages, reachable, replaceImage, saveEdit, seenText, typeIntoBlock, uncoveredPoint } from '../import-loop/editor.mjs';
import { editorChromeTargetUrl } from './steps/editor-chrome-target.mjs';
import { notMeasured, unmeasuredEditing } from './editing-results.mjs';
import { checkPublishedEdit, pictureFile, playgroundAutoLoginCookie, publishedSnapshot } from './published-edit.mjs';

const none = { status: 'none' };
const clean = (text) => text?.replace(/\s+/g, ' ').trim();
const short = (text) => String(text).split('\n')[0].trim().replace(/[.!?]+$/, '');
const reasonText = (error) => error.redirectLoop ? error.message : short(error.message || error);
const reason = (error) => `${reasonText(error)}.`;
const unavailable = (error) => !error.saveRejected && (error.unmeasured || error.name === 'TimeoutError' || /target page.*closed|browser.*disconnected|page crashed|net::ERR_/i.test(error.message));
const save = (page) => saveEdit(page, 15_000, { requireSaveable: true });

async function visibleTargets(frame, selector, published, kind) {
  const photo = kind === 'pictures';
  const candidates = frame.locator(selector).filter({ visible: true });
  const matches = await candidates.evaluateAll((elements, { photo, kind, published }) => {
    const clean = (text) => text?.replace(/\s+/g, ' ').trim();
    const file = (url) => url && new URL(url, document.baseURI).pathname.replace(/-\d+x\d+(?=\.\w+$)/, '');
    return elements.flatMap((el, index) => {
      const label = clean(el.innerText);
      const { localName: tag, isContentEditable: editable } = el;
      const block = el.closest('[data-block][data-type]');
      const type = block?.dataset.type ?? tag;
      const button = type === 'core/button';
      const blockId = block?.dataset.block;
      const urls = photo ? [el.currentSrc || el.src, ...[...getComputedStyle(el).backgroundImage.matchAll(/url\("([^"]+)"\)/g)].map(([, url]) => url)].filter(Boolean) : [];
      const front = published.find((item) => photo ? file(item.src) && urls.some((url) => file(url) === file(item.src)) :
        item.label?.toLowerCase() === label?.toLowerCase() && (kind !== 'link' ? tag === item.tag :
          (item.tag === tag || (button && item.tag === 'a')) && (item.button || item.href)));
      return front ? [{ index, front, label: photo ? el.alt || file(front.src).split('/').pop() : label, editable, type, button, blockId }] : [];
    });
  }, { photo, kind, published });
  const priority = ({ front }) => (kind === 'link' && !front.href ? 2 : 0) + (front.lowPriority ? 1 : 0);
  return matches.sort((a, b) => priority(a) - priority(b)).map(({ index, ...match }) => ({ ...match, target: candidates.nth(index) }));
}

async function firstVisible(matches, photo = false) {
  for (const match of matches) {
    const { target } = match;
    if (!await target.evaluate(reachable)) continue;
    if (!await target.evaluate(photo ? (el) => el.checkVisibility({ opacityProperty: true, visibilityProperty: true }) : seenText)) continue;
    await target.scrollIntoViewIfNeeded();
    if (await target.evaluate(photo ? uncoveredPoint : centreHit)) return match;
  }
}

async function groupPicker(page) {
  const picker = page.locator('.block-editor-global-styles-background-panel__image-tools-panel-item button').filter({ visible: true }).first();
  const options = page.getByRole('button', { name: /background size, position and repeat options/i });
  const styles = page.getByRole('tab', { name: /^styles$/i });
  if (!await styles.isVisible() && !await options.isVisible() && !await picker.isVisible()) {
    const settings = page.getByRole('button', { name: /^settings$/i }).first();
    if (await settings.isVisible() && await settings.getAttribute('aria-pressed') !== 'true') await settings.click();
  }
  if (await styles.isVisible()) await styles.click();
  if (await options.isVisible()) await options.click();
  if (!await picker.isVisible()) throw new Error('WordPress did not offer a background replacement control');
  await picker.click();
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
    const admin = await browser.newContext({ viewport: { width: 1280, height: 900 } });
    // Use the normal login form even if Playground has not yet auto-logged in.
    await admin.addCookies([playgroundAutoLoginCookie(url)]);
    const editor = await admin.newPage();
    editor.setDefaultTimeout(7_000);
    const snapshot = () => publishedSnapshot(browser, url);
    const baseline = await snapshot();
    // The default absolute admin redirect makes Codebox learn the proxy's own
    // authority as the upstream WordPress host, causing a canonical loop on /.
    // Use WordPress's normal, site-relative login return path instead.
    await loginEditor(editor, url, 'admin', 'password', { redirectTo: '/wp-admin/index.php' });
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
    const marker = 'edit';
    const href = `https://example.com/edit-${randomBytes(4).toString('hex')}`;
    const frame = async () => {
      const iframe = editor.locator('iframe[name="editor-canvas"]');
      const canvas = await iframe.count() ? editor.frameLocator('iframe[name="editor-canvas"]') : editor;
      await canvas.locator('.is-root-container').first().waitFor({ state: 'attached' });
      return canvas;
    };
    let needsRestore = false;
    const run = async (kind, action, index) => {
      if (needsRestore) {
        try {
          await restore();
          checkPublishedEdit(baseline, await snapshot());
        } catch (error) {
          throw Object.assign(new Error(`Could not restore the published page after the preceding case: ${reasonText(error)}`), { redirectLoop: error.redirectLoop });
        }
        await openEditor(editor, editorUrl, 30_000);
        needsRestore = false;
      }
      const canvas = await frame();
      let name = 'front page (page block)';
      let measured = false;
      let details;
      let result;
      try {
        result = await action(canvas, (type, label, reported) => {
          if (type) name = `${type} block${label ? ` “${clean(label).slice(0, 40)}”` : ''}`;
          details = reported;
          needsRestore = measured = true;
        });
      } catch (error) {
        result = !measured || unavailable(error) ? notMeasured(reason(error)) : { status: 'failed', reason: `The ${name} failed because ${reason(error)}` };
      }
      if (index === undefined) results[kind] = { ...result, ...details };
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
      const match = await firstVisible(await visibleTargets(canvas, `.is-root-container :is(${tags}):not(.block-editor-default-block-appender *)`, baseline.filter((el) => el.selectable && (kind === 'heading' ? /^h[1-6]$/.test(el.tag) : el.tag === 'p')), kind));
      if (!match) return none;
      const { target, front: { tag, key, label }, editable, type } = match;
      start(type, label);
      if (!editable) throw new Error('the visible text was not directly editable');
      await typeIntoBlock(editor, target, ` ${marker}`, false);
      await save(editor);
      checkPublishedEdit(baseline, await snapshot(), { tag, key, marker, label });
      return { status: 'passed' };
    });
    await run('link', async (canvas, start) => {
      const controls = baseline.filter((el) => el.selectable && (el.button || (el.tag === 'a' && el.href)));
      const addressed = controls.filter((el) => el.href);
      const match = await firstVisible(await visibleTargets(canvas, '.is-root-container :is(a, button, [data-type="core/button"] [contenteditable="true"]):not(.components-button, :has([contenteditable="true"]))', addressed.length ? addressed : controls, 'link'));
      if (!match) {
        if (!addressed.length) return none;
        const front = addressed.find((el) => !el.lowPriority) ?? addressed[0];
        start(front.tag === 'a' ? 'link' : 'button', front.label);
        throw new Error('the published address had no visible editor control');
      }
      const { target, front, button, editable, type } = match;
      const { label } = front;
      start(type, label, front.href ? undefined : { address: 'none' });
      if (!editable) throw new Error('the visible label was not directly editable');
      if (front.href) await changeLink(editor, target, marker, href, button || front.tag === 'button');
      else await typeIntoBlock(editor, target, ` ${marker}`, false);
      await save(editor);
      checkPublishedEdit(baseline, await snapshot(), { tag: front.tag, key: front.key, marker, href: front.href ? href : undefined, label });
      return { status: 'passed' };
    });
    const photos = baseline.filter((el) => el.photo);
    const triedPictures = new Set();
    for (let index = 0; index < 2; index++) await run('pictures', async (canvas, start) => {
      const remaining = photos.filter((el) => !triedPictures.has(el.key));
      const match = await firstVisible(await visibleTargets(canvas, '.is-root-container :is(img, [data-block][data-type])', remaining, 'pictures'), true);
      if (!match) {
        const photo = remaining[0];
        if (!photo) return none;
        triedPictures.add(photo.key);
        const type = photo.tag === 'background' ? 'background' : 'image';
        start(type, photo.src.split('/').pop());
        throw new Error(`WordPress did not expose this published ${type} for replacement in the editor`);
      }
      const { type, label, blockId, front } = match;
      triedPictures.add(front.key);
      start(type, label);
      const block = blockId && canvas.locator(`[data-block="${blockId}"]:not([inert] *)`).first();
      const probe = type === 'core/image' ? (await probedImages(canvas, Infinity)).find(({ id }) => id === blockId) : block && { image: block };
      if (!probe || !['core/image', 'core/cover', 'core/group'].includes(type)) throw new Error('WordPress did not offer a replacement control for the picture');
      const background = front.tag === 'background';
      const readSrc = background ? () => block.evaluate((el) => {
        const wp = el.ownerDocument.defaultView.parent.wp;
        const attrs = wp.data.select('core/block-editor').getBlockAttributes(el.dataset.block);
        return attrs?.style?.background?.backgroundImage?.url || attrs?.url;
      }) : undefined;
      if (background && pictureFile(new URL(await readSrc() || '/', url).pathname) !== pictureFile(front.src)) {
        throw new Error('WordPress did not expose this published background for replacement in the block');
      }
      let after;
      let first = true;
      const openPicker = type === 'core/group' ? () => groupPicker(editor) : type === 'core/cover' ? async () => {
        const replace = editor.getByRole('button', { name: /^replace$/i }).filter({ visible: true }).first();
        if (!await replace.isVisible()) throw new Error('WordPress did not offer a Cover replacement control');
        await replace.click();
      } : undefined;
      const edit = await replaceImage(editor, probe, url, async () => {
        const elements = first ? baseline : (after = await snapshot());
        first = false;
        return elements.filter((el) => el.loaded).map((el) => el.src);
      }, { requireDifferent: true, save, readSrc, openPicker });
      checkPublishedEdit(baseline, after, { ...edit, key: front.key });
      return { status: 'passed' };
    }, index);
  } finally { await browser.close().catch(() => {}); }
}

const [, , url, out] = process.argv;
const results = unmeasuredEditing();
const record = () => {
  writeFileSync(`${out}.tmp`, JSON.stringify(results));
  renameSync(`${out}.tmp`, out);
};
record();
try {
  await score(url, results, record);
} catch (error) {
  results.reason = reason(error);
  record();
}
