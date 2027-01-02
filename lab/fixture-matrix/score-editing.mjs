// Runs only on the disposable WP Codebox preview, after the visual and control scores.
import { renameSync, writeFileSync } from 'node:fs';
import { randomBytes } from 'node:crypto';
import { fileURLToPath } from 'node:url';
import { chromium } from 'playwright';
import { centreHit, loginEditor, openEditor, opensUnsaved, reachable, replaceImage, saveEdit, seenText, typeIntoBlock } from '../import-loop/editor.mjs';
import { editorChromeTargetUrl } from './steps/editor-chrome-target.mjs';
import { notMeasured, unmeasuredEditing } from './editing-results.mjs';
import { checkPublishedEdit, checkPublishedPicture, pictureFile, pictureOccurrence, playgroundAutoLoginCookie, publishedSnapshot } from './published-edit.mjs';

const none = { status: 'none' };
const clean = (text) => text?.replace(/\s+/g, ' ').trim();
const short = (text) => String(text).split('\n')[0].trim().replace(/[.!?]+$/, '');
const reasonText = (error) => error.redirectLoop ? error.message : short(error.message || error);
const reason = (error) => `${reasonText(error)}.`;
const unavailable = (error) => !error.saveRejected && (error.unmeasured || error.name === 'TimeoutError' || /target page.*closed|browser.*disconnected|page crashed|net::ERR_/i.test(error.message));
const save = (page) => saveEdit(page, 15_000, { requireSaveable: true });

async function visibleTargets(frame, selector, published, kind, contentIds) {
  const candidates = frame.locator(selector).filter({ visible: true });
  const matches = await candidates.evaluateAll((elements, { kind, published, contentIds }) => {
    const clean = (text) => text?.replace(/\s+/g, ' ').trim();
    const ids = new Set(contentIds);
    return elements.flatMap((el, index) => {
      const label = clean(el.innerText);
      const { localName: tag, isContentEditable: editable } = el;
      const block = el.closest('[data-block][data-type]');
      const type = block?.dataset.type ?? tag;
      const button = type === 'core/button';
      const blockId = block?.dataset.block;
      if (kind === 'link' && !ids.has(blockId)) return [];
      const matches = published.filter((item) => item.label?.toLowerCase() === label?.toLowerCase() &&
        (tag === item.tag || (kind === 'link' && button && item.button)));
      const doc = el.ownerDocument;
      const address = kind === 'link' && (el.getAttribute('href') || el.getAttribute('formaction') ||
        (button && (doc.defaultView.wp ?? doc.defaultView.parent.wp).data.select('core/block-editor').getBlockAttributes(blockId)?.url));
      const front = address ? matches.find((item) => item.href === new URL(address, doc.baseURI).href) ?? matches[0] : matches[0];
      const parentType = block?.parentElement.closest('[data-block][data-type]')?.dataset.type;
      return front ? [{ index, front, editable, type, parentType, button, blockId }] : [];
    });
  }, { kind, published, contentIds });
  return matches.map(({ index, ...match }) => ({ ...match, target: candidates.nth(index) }));
}

async function firstVisible(matches, prepare) {
  for (const match of matches) {
    const { target } = match;
    if (!await target.evaluate(reachable)) continue;
    if (!await target.evaluate(seenText)) continue;
    await target.scrollIntoViewIfNeeded();
    if (!await target.evaluate(centreHit)) continue;
    const prepared = await prepare(match);
    if (prepared) return { ...match, ...prepared };
  }
}

async function pageBlocks(page) {
  return page.evaluate(() => {
    const blocks = window.wp.data.select('core/block-editor');
    const ids = blocks.getClientIdsWithDescendants();
    const name = (id) => blocks.getBlockName(id);
    const wrapped = ids.some((id) => name(id) === 'core/post-content');
    const chrome = new Set(['core/template-part', 'core/navigation']);
    return ids.flatMap((id) => {
      const type = name(id);
      const parents = blocks.getBlockParents(id).map(name);
      if ((wrapped && !parents.includes('core/post-content')) || chrome.has(type) || parents.some((parent) => chrome.has(parent))) return [];
      const attrs = blocks.getBlockAttributes(id);
      const url = attrs?.style?.background?.backgroundImage?.url || attrs?.url;
      return [{ id, type, src: url && new URL(url, location.href).pathname, alt: attrs?.alt ?? '' }];
    });
  });
}

async function selectPicture(page, target, id) {
  const selection = () => page.evaluate(() => {
    const block = window.wp.data.select('core/block-editor').getSelectedBlock();
    return block && { id: block.clientId, type: block.name };
  });
  const clear = () => page.evaluate(() => window.wp.data.dispatch('core/block-editor').clearSelectedBlock());
  if (!await target.isVisible()) throw new Error('the picture had no visible canvas box to click');
  await target.scrollIntoViewIfNeeded();
  await clear();
  const { points, obstruction } = await target.evaluate((el, id) => {
    const box = el.getBoundingClientRect();
    const { innerWidth, innerHeight } = el.ownerDocument.defaultView;
    const left = Math.max(0, box.left), right = Math.min(innerWidth, box.right);
    const top = Math.max(0, box.top), bottom = Math.min(innerHeight, box.bottom);
    const spots = [[0.5, 0.5]];
    for (let row = 0; row < 12; row++) for (let col = 0; col < 12; col++) spots.push([(col + 0.5) / 12, (row + 0.5) / 12]);
    const points = [];
    let obstruction;
    for (const [fx, fy] of spots) {
      const x = left + (right - left) * fx, y = top + (bottom - top) * fy;
      const hit = el.ownerDocument.elementFromPoint(x, y);
      const block = hit?.closest('[data-block]');
      if (block?.dataset.block === id && !hit.closest('[inert]')) points.push([x - box.left, y - box.top]);
      else obstruction ??= block?.dataset.type ?? hit?.localName;
    }
    return { points, obstruction };
  }, id);
  let intercepted;
  for (const [x, y] of points) {
    const box = await target.boundingBox();
    if (!box) break;
    await page.mouse.click(box.x + x, box.y + y);
    const selected = await selection();
    if (selected?.id === id) return;
    intercepted ??= selected?.type;
    await clear();
  }
  throw new Error(intercepted || obstruction ? `a ${intercepted ?? obstruction} took the click instead of the picture` : 'no point on the canvas selected the picture');
}

async function uploadMatchingPicture(page, dialog, [width, height]) {
  // Use intrinsic dimensions, not the clipped or CSS-scaled picture box.
  const png = await page.evaluate(([width, height]) => {
    const canvas = document.createElement('canvas');
    canvas.width = width;
    canvas.height = height;
    const paint = canvas.getContext('2d');
    paint.fillStyle = '#364258';
    paint.fillRect(0, 0, width, height);
    paint.fillStyle = '#e6a950';
    paint.fillRect(0, 0, width / 2, height / 2);
    return canvas.toDataURL('image/png').split(',')[1];
  }, [width, height]);
  if (!png) throw Object.assign(new Error('The browser could not make a replacement with the original dimensions'), { unmeasured: true });
  await dialog.getByRole('tab', { name: /upload files/i }).click();
  const [file] = await Promise.all([
    page.waitForEvent('filechooser', { timeout: 7000 }),
    dialog.getByRole('button', { name: /select files/i }).click(),
  ]);
  const title = `score-edit-${randomBytes(4).toString('hex')}`;
  await file.setFiles({ name: `${title}.png`, mimeType: 'image/png', buffer: Buffer.from(png, 'base64') });
  const uploaded = await page.waitForFunction(({ title }) => {
    for (const item of document.querySelectorAll('.media-modal .attachment:not(.uploading)')) {
      const media = window.wp.media.attachment(item.dataset.id);
      if (media.get('title') === title) return { id: item.dataset.id, width: media.get('width'), height: media.get('height'), url: media.get('url') };
    }
  }, { title }, { timeout: 15_000 }).then((handle) => handle.jsonValue());
  if (uploaded.width !== width || uploaded.height !== height) {
    throw Object.assign(new Error('The Media Library did not keep the replacement at the original dimensions'), { unmeasured: true });
  }
  const attachment = dialog.locator(`.attachment[data-id="${uploaded.id}"]`);
  if (await attachment.getAttribute('aria-checked') !== 'true') await attachment.click();
  return uploaded.url;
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

async function firstWordCaret(target) {
  return target.evaluate((el) => {
    const doc = el.ownerDocument;
    const walker = doc.createTreeWalker(el, NodeFilter.SHOW_TEXT);
    const runs = [];
    for (let node = walker.nextNode(); node; node = walker.nextNode()) {
      if (/\S/.test(node.data) && node.parentElement.checkVisibility({ opacityProperty: true, visibilityProperty: true, contentVisibilityAuto: true })) runs.push(node);
    }
    const node = runs.reduce((longest, run) => !longest || run.data.trim().length > longest.data.trim().length ? run : longest, null);
    if (!node) return;
    const word = node.data.match(/\S+/u);
    const offset = word.index + word[0].length;
    const range = doc.createRange();
    range.setStart(node, offset - 1);
    range.setEnd(node, offset);
    const char = range.getBoundingClientRect();
    const box = el.getBoundingClientRect();
    const tag = node.parentElement.localName;
    const normalize = (text) => text.replace(/\s+/g, ' ').trim().toLowerCase();
    const occurrence = runs.slice(0, runs.indexOf(node)).filter((run) => normalize(run.data) === normalize(node.data) && run.parentElement.localName === tag).length;
    const y = char.top + char.height / 2;
    for (const fraction of [0.85, 0.15, 0.98, 0.02]) {
      const x = char.left + char.width * fraction;
      if (!el.contains(doc.elementFromPoint(x, y))) continue;
      const hit = doc.caretRangeFromPoint(x, y);
      if (hit?.startContainer === node && hit.startOffset === offset) return { x: x - box.left, y: y - box.top, text: node.data, tag, offset, occurrence };
    }
  });
}

async function clickCaret(page, target, caret) {
  const box = await target.boundingBox();
  if (!box) throw new Error('the text was no longer visible to click');
  await page.mouse.click(box.x + caret.x, box.y + caret.y);
  const placed = await target.evaluate((el, { text, tag, offset }) => {
    const selection = el.ownerDocument.getSelection();
    const node = selection?.focusNode;
    return selection?.isCollapsed && el.contains(node) && node.data === text && node.parentElement.localName === tag && selection.focusOffset === offset;
  }, caret);
  if (!placed) throw new Error('the click did not put the caret after the first word');
}

async function setAdministratorLocale(page, url) {
  const nonce = await page.request.get(new URL('/wp-admin/admin-ajax.php?action=rest-nonce', url).href, { timeout: 7_000 });
  if (!nonce.ok()) throw new Error('Could not get a WordPress REST nonce for the administrator');
  const response = await page.request.post(new URL('/?rest_route=/wp/v2/users/me', url).href, {
    headers: { 'X-WP-Nonce': await nonce.text() }, data: { locale: 'en_US' }, timeout: 7_000,
  });
  if (!response.ok() || (await response.json()).locale !== 'en_US') {
    throw new Error(`Could not set the administrator locale to en_US (HTTP ${response.status()})`);
  }
}

function linkContext(front, type = front.ownerType, parent = front.parentType) {
  return `block: ${type}, parent block: ${parent ?? 'page root'}, whole group or card: ${front.groupLink ? 'yes' : 'no'}`;
}

async function changeAddress(page, href, button, context) {
  const popover = page.locator('.block-editor-link-control').filter({ visible: true }).first();
  if (button && !await popover.isVisible()) {
    // A linked Button already opens its popover on selection; the toolbar's
    // active control is Unlink, not the control for editing its address.
    const toolbar = page.getByRole('button', { name: /^link$/i }).filter({ visible: true }).first();
    if (await toolbar.isVisible()) await toolbar.click();
  } else if (!button && !await popover.isVisible()) {
    // At the end of a one-word link the insertion ends at its boundary.
    // Move one character back into the label before opening its link control.
    await page.keyboard.press('ArrowLeft');
    await page.keyboard.press('ControlOrMeta+k');
  }
  const edit = popover.getByRole('button', { name: /^edit link$/i });
  if (await edit.isVisible()) await edit.click();
  const field = async (input, value) => {
    await input.click();
    await page.keyboard.press('ControlOrMeta+a');
    await page.keyboard.insertText(value);
  };
  const address = popover.getByRole('combobox').or(popover.getByRole('textbox', { name: /url|address|search/i })).filter({ visible: true }).first();
  if (!await address.isVisible()) throw new Error(`the editor did not offer an address field (${context})`);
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
    const snapshot = (edit, options) => publishedSnapshot(browser, url, edit, options);
    const baseline = await snapshot(undefined, { pictureTargets: true });
    // The default absolute admin redirect makes Codebox learn the proxy's own
    // authority as the upstream WordPress host, causing a canonical loop on /.
    // Use WordPress's normal, site-relative login return path instead.
    await loginEditor(editor, url, 'admin', 'password', { redirectTo: '/wp-admin/index.php' });
    await setAdministratorLocale(editor, url);
    await openEditor(editor, new URL(editorChromeTargetUrl(), url).href, 30_000);
    const language = await editor.evaluate(() => ({
      html: document.documentElement.lang,
      // Check the strings the probe actually uses, not the imported canvas language.
      replace: window.wp.i18n.__('Replace'),
      editLink: window.wp.i18n.__('Edit link'),
    }));
    if (language.replace !== 'Replace' || language.editLink !== 'Edit link') {
      throw new Error(`The editor controls did not open in English (document language: ${language.html || 'unset'})`);
    }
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
    // Use the same word (and width) on repeated scores unless it is already on the page.
    let marker = 'scoreedit';
    while (baseline.some(({ text }) => text?.toLowerCase().includes(marker))) marker += 'x';
    const href = `https://example.com/edit-${randomBytes(4).toString('hex')}`;
    const prepareText = (matches, address = false) => async (match) => {
      if (!match.editable) return {};
      const caret = await firstWordCaret(match.target);
      if (!caret) return { inputError: 'the first word of the longest text run had no clickable caret position' };
      const expected = await snapshot({
        key: match.front.key, marker, href: address && match.front.href ? href : undefined, caret, postContentOnly: address,
        // Repeated previews of one block are not independent labels.
        duplicateLabelInEditor: matches.some((candidate) => candidate.front.key === match.front.key && candidate.blockId && candidate.blockId !== match.blockId),
      });
      return expected ? { caret, expected } : null;
    };
    const insertWord = ({ target, caret, inputError }) => {
      if (inputError) throw new Error(inputError);
      return typeIntoBlock(editor, target, ` ${marker}`, () => clickCaret(editor, target, caret));
    };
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
      const matches = await visibleTargets(canvas, `.is-root-container :is(${tags}):not(.block-editor-default-block-appender *)`, baseline.filter((el) => el.selectable && (kind === 'heading' ? /^h[1-6]$/.test(el.tag) : el.tag === 'p')), kind);
      const match = await firstVisible(matches, prepareText(matches));
      if (!match) return none;
      const { front: { label }, editable, type, expected } = match;
      start(type, label);
      if (!editable) throw new Error('the visible text was not directly editable');
      await insertWord(match);
      await save(editor);
      checkPublishedEdit(expected, await snapshot(), { marker });
      return { status: 'passed' };
    });
    await run('link', async (canvas, start) => {
      const controls = baseline.filter((el) => el.postContent && el.selectable && (el.button || (el.tag === 'a' && el.href)));
      const ids = (await pageBlocks(editor)).map(({ id }) => id);
      const matches = await visibleTargets(canvas, '.is-root-container :is(a, button, [data-type="core/button"] [contenteditable="true"]):not(.components-button, :has([contenteditable="true"]))', controls, 'link', ids);
      const match = await firstVisible(matches, prepareText(matches, true));
      if (!match) return none;
      const { front, button, editable, type, parentType, expected } = match;
      const { label } = front;
      start(type, label, front.href ? undefined : { address: 'none' });
      const context = linkContext(front, type, parentType);
      if (!editable) throw new Error(front.href ? `the published address had no visible editor control (${context})` : 'the visible label was not directly editable');
      await insertWord(match);
      if (front.href) await changeAddress(editor, href, button, context);
      await save(editor);
      checkPublishedEdit(expected, await snapshot(), { marker });
      return { status: 'passed' };
    });
    const photos = baseline.filter((el) => el.photo && !el.templatePart && !el.covered);
    const images = baseline.images.filter((el) => !el.templatePart);
    const triedPictures = new Set();
    for (let index = 0; index < 2; index++) await run('pictures', async (canvas, start) => {
      const blocks = (await pageBlocks(editor)).filter(({ type, src }) => src && ['core/image', 'core/cover', 'core/group'].includes(type));
      const native = blocks.filter(({ type }) => type === 'core/image');
      let match;
      for (const { id, type, src } of blocks) {
        const front = photos.find((photo) => !triedPictures.has(photo.key) && (type === 'core/image'
          ? photo.tag === 'img' && pictureOccurrence(images.find(({ key }) => key === photo.key), images, native)?.id === id
          : pictureFile(photo.src) === pictureFile(src)));
        if (!front) continue;
        const copies = canvas.locator(`[data-block="${id}"]`).filter({ visible: true });
        const live = copies.and(canvas.locator(':not([inert], [inert] *)')).first();
        const block = await live.count() ? live : copies.first();
        const target = type === 'core/image' ? block.locator('img').first() : block;
        if (!await target.isVisible() || !await target.evaluate((el) => el.checkVisibility({ opacityProperty: true, visibilityProperty: true }))) continue;
        match = { id, type, front, target };
        break;
      }
      if (!match) return none;
      const { id, type, front, target } = match;
      triedPictures.add(front.key);
      start(type, front.src.split('/').pop());
      const readSrc = () => editor.evaluate((id) => {
        const attrs = window.wp.data.select('core/block-editor').getBlockAttributes(id);
        return attrs?.style?.background?.backgroundImage?.url || attrs?.url;
      }, id);
      const openPicker = type === 'core/group' ? () => groupPicker(editor) : async () => {
        const replace = editor.getByRole('button', { name: /^replace$/i }).filter({ visible: true }).first();
        if (!await replace.isVisible()) throw new Error('the selected picture did not offer a Replace control');
        await replace.click();
      };
      const picture = { key: front.key, picture: true };
      let expected;
      await replaceImage(editor, { image: target }, url, undefined, { requireDifferent: true, save, readSrc, openPicker,
        select: () => selectPicture(editor, target, id),
        choose: async (dialog) => {
          const replacement = await uploadMatchingPicture(editor, dialog, front.dimensions);
          if (!replacement) throw Object.assign(new Error('The Media Library did not report the replacement address'), { unmeasured: true });
          expected = await snapshot({ ...picture, url: new URL(replacement, url).href });
        },
        verify: async (edit) => {
          const after = await snapshot();
          checkPublishedPicture(baseline, after, { ...edit, ...picture });
          checkPublishedEdit(expected, after, picture);
        },
      });
      return { status: 'passed' };
    }, index);
  } finally { await browser.close().catch(() => {}); }
}

if (process.argv[1] === fileURLToPath(import.meta.url)) {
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
}
