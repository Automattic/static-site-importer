// What an editor gets: every imported page opened in the block editor, as the
// editor parsed it. Each page lists its blocks with name, nesting depth,
// className and anchor (and an authored-input's control `inputType` and an
// authored-carousel's paging facts), and
// whether the editor validated it, plus the wrapper tags and attribute names a
// generated block keeps (see shape.mjs). An invalid
// block shows "This block contains unexpected or invalid content" and cannot
// be edited until recovered.
//
// The site is a disposable import: its first administrator gets a fresh
// password for the session. `wpCli` runs WP-CLI against `site` by path.
import { wordpressRunner } from './wordpress.mjs';
import { randomBytes } from 'node:crypto';
import { existsSync, readFileSync, unlinkSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import { chromium } from 'playwright';
import { listViewFailure } from './list-view.mjs';
import { NAVIGATION_TIMEOUT_MS } from './navigation.mjs';
import { themeChecks } from './theme.mjs';
import { imageSubject } from './image-subject.mjs';
import { frontendImagePaths } from './image-paths.mjs';
import { duplicatedContentOnPage } from './duplicated-content.mjs';
import { routeDocument } from './lib.mjs';
import { measureWrappers } from './wrapper-census.mjs';
import { sampleCanvas, canvasParityMismatches, canvasParityEvidence, templatePartsRendered, renderingModeSettled, showsEmptyCart, setCartViews, EMPTY_CART_VIEW } from './canvas-parity.mjs';

// Text the user can edit: Gutenberg marks template and template-part blocks
// shown around the post as inert, and a rich-text block is itself the
// contenteditable element. The probes use only visible blocks, as the site's
// owner would: an import faithfully keeps source content hidden at this width
// (a "top of page" anchor, a mobile-only button, an empty figure), and a click
// on it times out. Hidden and duplicated content is measured by its own checks
// (block_duplicated_content, source_device_documents); a page with no visible
// editable text still fails.
const EDITABLE_TEXT = ':is([data-type="core/paragraph"], [data-type="core/heading"])[contenteditable="true"]:not([inert])';
const visible = (locator) => locator.filter({ visible: true });

// Whether the owner can reach a block in the canvas: not inside an inert
// subtree, and not laid out wholly before the start of the canvas content.
// Scrolling never goes left of or above that origin, so a box there cannot be
// shown or clicked: a source's off-screen measuring copy of its navigation
// (`left:-9999px`, aria-hidden and inert, as the import keeps it) holds
// paragraphs Playwright calls visible, and a click on them times out with
// "element is outside of the viewport" while the page's real text is
// editable. Runs in the editor canvas.
export function reachable(element) {
  if (element.closest('[inert]')) return false;
  const box = element.getBoundingClientRect();
  if (!box.width || !box.height) return false;
  const document = element.ownerDocument;
  const origin = (document.querySelector('.is-root-container') ?? document.body).getBoundingClientRect();
  return box.right > origin.left && box.bottom > origin.top;
}

// Whether a text block paints text the owner can see: it holds non-blank text,
// no ancestor is fully transparent, and at least one of its text runs paints
// with a colour and text fill that are not fully transparent. A source can
// draw each text box twice, a transparent unselectable copy under the visible
// one at the same box (Canva); Playwright calls both visible, and a click on
// the transparent copy times out as the visible copy intercepts it. A blank
// block (only `&nbsp;`) paints nothing to click on. Runs in the editor canvas.
export function seenText(element) {
  const view = element.ownerDocument.defaultView;
  for (let node = element; node; node = node.parentElement) if (view.getComputedStyle(node).opacity === '0') return false;
  // Computed colours serialize as rgb(r, g, b), rgba(r, g, b, a) or color(space r g b / a).
  const clear = (color) => {
    if (color === 'transparent') return true;
    const parts = (color.match(/\(([^)]*)\)/)?.[1] ?? '').split(/[\s,/]+/).filter(Boolean);
    const alpha = parts[color.startsWith('color(') ? 4 : 3];
    return alpha !== undefined && parseFloat(alpha) === 0;
  };
  const walker = element.ownerDocument.createTreeWalker(element, view.NodeFilter.SHOW_TEXT);
  for (let text = walker.nextNode(); text; text = walker.nextNode()) {
    if (!/\S/.test(text.data.replace(/\u00a0/g, ' ')) || !text.parentElement) continue;
    const style = view.getComputedStyle(text.parentElement);
    if (!clear(style.color) && !clear(style.webkitTextFillColor || style.color)) return true;
  }
  return false;
}

// Whether a block receives a click at the centre of its box, where Playwright
// clicks: no other content lies over it there. Runs in the editor canvas; the
// block must be scrolled into view.
export function centreHit(element) {
  const box = element.getBoundingClientRect();
  const hit = element.ownerDocument.elementFromPoint(box.left + box.width / 2, box.top + box.height / 2);
  return Boolean(hit && element.contains(hit));
}

// The first editable text the owner can see and click: reachable, painted
// (seenText), and receiving a click at its centre (centreHit). Text that other
// content covers is skipped for the next candidate; a page where every
// candidate is covered fails, so an overlap defect stays reported, with a
// count of why each visible candidate was skipped.
async function reachableText(frame) {
  const candidates = visible(frame.locator(EDITABLE_TEXT));
  await candidates.first().waitFor();
  const count = await candidates.count();
  let unreachable = 0, unseen = 0, covered = 0, cover = null;
  for (let index = 0; index < count; index++) {
    const text = candidates.nth(index);
    if (!await text.evaluate(reachable)) { unreachable++; continue; }
    if (!await text.evaluate(seenText)) { unseen++; continue; }
    await text.scrollIntoViewIfNeeded();
    if (await text.evaluate(centreHit)) return text;
    covered++;
    cover ??= await text.evaluate((element) => {
      const box = element.getBoundingClientRect();
      const hit = element.ownerDocument.elementFromPoint(box.left + box.width / 2, box.top + box.height / 2);
      const name = hit ? `<${hit.tagName.toLowerCase()}${typeof hit.className === 'string' && hit.className.trim() ? ` class="${hit.className.trim().slice(0, 120)}"` : ''}>` : 'nothing';
      return `"${element.textContent.trim().slice(0, 60)}" is covered by ${name}`;
    });
  }
  throw new Error(`No editable text the owner can see and click: ${count} visible paragraph or heading block(s); ${unreachable} inert or laid out before the start of the canvas, ${unseen} blank or transparent, ${covered} covered at their centre by other content${cover ? ` (first: ${cover})` : ''}`);
}

// Opens List View (the Document Overview), runs `action`, and closes it again,
// even when `action` throws. Left open, the panel narrows the canvas from
// 1440 to about 810px, and every later probe edited and measured the page at
// that width: on a site with per-device documents or breakpoints, a
// different device copy than the 1440 the findings report (blocks-engine
// #8828). Closing waits for the tree to leave the page so the canvas is back
// at full width. A panel that will not close fails the check, unless the
// check already failed on its own.
export async function inListView(page, action) {
  const toggle = page.getByRole('button', { name: /document overview|list view/i }).first();
  const tree = page.locator('.block-editor-list-view-tree');
  await toggle.click();
  let failed = true;
  try {
    await tree.waitFor();
    const result = await action();
    failed = false;
    return result;
  } finally {
    await (async () => {
      if (!await tree.count()) return;
      await toggle.click();
      await tree.waitFor({ state: 'detached' });
    })().catch((error) => { if (!failed) throw error; });
  }
}

// Each Replace probe saves the post and loads the frontend, so the probes are
// bounded: a page with dozens of images must not dominate the whole run.
const SAVED_IMAGE_PROBES = 5;

// A point of an image block that the block itself receives, relative to its
// box, or null when other blocks cover all of it. A source can lay a badge or
// caption over the middle of a picture; an owner clicks the uncovered part,
// so the probe does too instead of always clicking the centre. Overlapping
// pictures (a collage) can cover every one of the usual spots and still leave
// a wide strip in the open, so a fine grid over the box follows them. Runs in
// the editor canvas; the block must be scrolled into view.
export function uncoveredPoint(figure) {
  const box = figure.getBoundingClientRect();
  const spots = [[0.5, 0.5], [0.25, 0.25], [0.75, 0.25], [0.25, 0.75], [0.75, 0.75], [0.1, 0.1], [0.9, 0.1], [0.1, 0.9], [0.9, 0.9]];
  const steps = 24;
  for (let row = 0; row < steps; row++) for (let column = 0; column < steps; column++) spots.push([(column + 0.5) / steps, (row + 0.5) / steps]);
  for (const [fx, fy] of spots) {
    const hit = figure.ownerDocument.elementFromPoint(box.left + box.width * fx, box.top + box.height * fy);
    if (hit && figure.contains(hit)) return { x: box.width * fx, y: box.height * fy };
  }
  return null;
}

// Selects an image block as an owner does, by clicking a part of it that is
// in the open. The previous probe leaves its own image selected, and that
// block's floating toolbar can lie over the next image and take the click, so
// the selection is cleared first. A picture that stays put while the page
// scrolls (a scroll effect) shows only inside the section that clips it, and
// moves in it with every scroll: the section is scrolled into view, and the
// click goes to the point as found, without the scroll `click()` starts with.
// An image other blocks cover completely is still clicked at its centre, and
// fails.
export async function selectImage(page, image) {
  await page.evaluate(() => window.wp.data.dispatch('core/block-editor').clearSelectedBlock());
  await image.scrollIntoViewIfNeeded();
  let point = await image.evaluate(uncoveredPoint);
  if (!point) {
    await image.evaluate((element) => {
      const clips = (node) => /hidden|clip/.test(getComputedStyle(node).overflowY) && node.getBoundingClientRect().height < element.getBoundingClientRect().height;
      let section = element.parentElement;
      while (section && !clips(section)) section = section.parentElement;
      section?.scrollIntoView({ block: 'center', behavior: 'instant' });
    });
    point = await image.evaluate(uncoveredPoint);
  }
  const box = point && await image.boundingBox();
  if (box) await page.mouse.click(box.x + point.x, box.y + point.y);
  else await image.click();
}

// The image blocks to probe: visible, not inert, and in no transparent layer.
// Playwright's visible ignores opacity: an image in a transparent layer (a
// stacked slideshow's inactive slide, as the source shows it) is unseen, and
// the opaque layer above it takes the click. An image in a closed panel, a box
// with no width or no height that hides its overflow, is unseen too: nothing
// of it is drawn, however large its own box is. Each block is held by its client
// ID, not its place in the list: a replacement can leave an earlier image with
// no width (a source margin wider than the new picture), and every later place
// in a list of visible images would then name another block, or none.
//
// A loop (core/post-template, woocommerce/product-template) draws its one
// template block once per item, all with the same client ID: the active item
// holds the real block, and every item has a preview whose content is inert.
// Such a block is probed once, on the copy outside every inert subtree, which
// is the one an owner can select. When no such copy is visible, a visible
// preview stands for the block, and the click it cannot take reports it.
export async function probedImages(frame, limit = SAVED_IMAGE_PROBES) {
  const probes = await visible(frame.locator('[data-type="core/image"]:not([inert])')).evaluateAll((list) => {
    const copies = new Map();
    list.forEach((figure, index) => {
      const id = figure.dataset.block;
      copies.set(id, [...(copies.get(id) ?? []), { figure, index, live: !figure.closest('[inert]') }]);
    });
    return [...copies].flatMap(([id, shown]) => {
      const { figure, index, live } = shown.find((copy) => copy.live) ?? shown[0];
      // The position of the box that the next ancestor may clip.
      let position = getComputedStyle(figure).position;
      for (let node = figure; node; node = node.parentElement) {
        const style = getComputedStyle(node);
        if (style.opacity === '0') return [];
        // An absolute box escapes an ancestor that is not positioned, and a
        // fixed box escapes them all.
        if (node === figure || position === 'fixed' || (position === 'absolute' && style.position === 'static')) continue;
        const clips = !['inline', 'contents'].includes(style.display);
        if (clips && ((style.overflowX !== 'visible' && !node.clientWidth) || (style.overflowY !== 'visible' && !node.clientHeight))) return [];
        position = style.position;
      }
      const looped = figure.ownerDocument.querySelectorAll(`[data-block="${CSS.escape(id)}"]`).length > 1;
      return [{ index, id, live, looped }];
    });
  });
  return probes.slice(0, limit).map(({ index, id, live, looped }) => {
    const block = frame.locator(`[data-block="${id}"]${live ? ':not([inert] *)' : ''}`);
    return { index, looped, image: live ? block : visible(block).first() };
  });
}

// An element's box on its whole page, wherever the page is scrolled.
const pageBox = (element) => {
  const { scrollX, scrollY } = element.ownerDocument.defaultView;
  const box = element.getBoundingClientRect();
  return [box.left + scrollX, box.top + scrollY, box.width, box.height];
};

// Whether other content hides an image completely: no part of it takes a
// click, and the page looks the same without it. A transparent layer passes
// the first test only, as the picture still shows through it.
async function hidden(image) {
  await image.scrollIntoViewIfNeeded();
  if (await image.evaluate(uncoveredPoint)) return false;
  const shot = () => image.screenshot({ animations: 'disabled' });
  const shown = await shot();
  const style = await image.evaluate((element) => {
    const before = element.getAttribute('style');
    element.style.setProperty('opacity', '0', 'important');
    return before;
  });
  try { return shown.equals(await shot()); } finally {
    await image.evaluate((element, before) => before === null ? element.removeAttribute('style') : element.setAttribute('style', before), style);
  }
}

// The probed images without those the published page hides too. A source can
// lay an opaque panel over leftover icons; the import keeps both, so nobody
// sees the icons in the editor or on the site, and no owner would click one.
// `openFront` opens the published page at the canvas's size, where the image
// is the picture with the same box. An image hidden only in the editor, or
// with no such picture, is still probed: an editor layout that moves a layer
// over an image is the defect this check reports. So is one this cannot
// measure; its own probe says why. Stops at `limit` images.
export async function withoutHiddenImages(page, probes, openFront, limit = SAVED_IMAGE_PROBES) {
  await page.evaluate(() => window.wp.data.dispatch('core/block-editor').clearSelectedBlock());
  let front;
  const hiddenOnSite = async (image) => {
    front ??= await openFront(await image.evaluate(({ ownerDocument: { defaultView: view } }) => ({ width: view.innerWidth, height: view.innerHeight })));
    const pictures = visible(front.locator('img, svg'));
    const box = await image.evaluate(pageBox);
    for (let at = 0; at < await pictures.count(); at++) {
      const other = await pictures.nth(at).evaluate(pageBox);
      if (other.every((value, side) => Math.abs(value - box[side]) <= 1)) return hidden(pictures.nth(at));
    }
    return false;
  };
  const kept = [];
  try {
    for (const probe of probes) {
      if (kept.length === limit) break;
      if (!await hidden(probe.image).then((is) => is && hiddenOnSite(probe.image)).catch(() => false)) kept.push(probe);
    }
  } finally { await front?.close(); }
  return kept;
}

// Replaces an image from the Media Library as an owner does, saves, and
// requires the front end to show the replacement. `frontPaths` loads the front
// end and lists its images' site paths.
//
// The front end may already show the chosen picture: an earlier probe chose
// the same one. That would hide a loop whose rendering ignores the saved
// template (a value stored per item, say), so a looped image must add copies
// of the picture, which must then differ from the one it holds: an imported
// image can have no attachment ID, and the library does not mark its own
// picture as selected.
export async function replaceImage(page, { image, looped = false }, base, frontPaths, {
  requireDifferent = looped, save = saveEdit,
  readSrc = () => image.locator('img').first().getAttribute('src'),
  openPicker = () => page.getByRole('button', { name: /replace/i }).first().click(),
  choose = chooseLibraryImage, select = () => selectImage(page, image), verify,
} = {}) {
  const before = requireDifferent && !verify ? await frontPaths() : [];
  await select();
  const own = requireDifferent ? await readSrc() : null;
  // A notice of an earlier save can lie over the toolbar of a block near the
  // bottom of the canvas; an owner dismisses it or waits.
  await page.evaluate(() => window.wp.data.dispatch('core/notices').removeAllNotices('snackbar'));
  await openPicker();
  await page.getByRole('menuitem', { name: /media library/i }).click();
  const dialog = page.getByRole('dialog');
  await dialog.waitFor();
  await choose(dialog, own, base);
  await dialog.getByRole('button', { name: /select|replace/i }).last().click();
  await save(page);
  const replaced = await readSrc();
  const path = replaced && new URL(replaced, base).pathname;
  const copies = (paths) => paths.filter((shown) => shown === path).length;
  const edit = { path, original: own && new URL(own, base).pathname };
  if (verify) await verify(edit);
  else if (!path || copies(await frontPaths()) <= copies(before)) throw new Error('Replacement image absent from frontend');
  return edit;
}

async function chooseLibraryImage(dialog, own, base) {
  // The modal can open on "Upload files"; choosing from the library is a tab away.
  await dialog.getByRole('tab', { name: /media library/i }).click();
  // Replace opens with the image's current attachment selected, and
  // clicking a selected attachment deselects it, leaving Select
  // disabled: choose one that is not selected, and wait for it to
  // be checked before selecting.
  const choices = dialog.locator('.attachment:not(.selected)');
  await choices.first().waitFor();
  const at = own === null ? 0 : await choices.evaluateAll((list, { own, base }) => {
    // A registered size of a picture is the same picture.
    const file = (url) => new URL(url, base).pathname.replace(/-\d+x\d+(?=\.\w+$)/, '');
    return list.findIndex((item) => file(window.wp.media.attachment(item.dataset.id).get('url')) !== file(own));
  }, { own, base });
  if (at < 0) throw unobserved('The Media Library has no other picture to replace the looped image with');
  await choices.nth(at).click();
  await dialog.locator('.attachment[aria-checked="true"]').first().waitFor();
}
// Runs on the front end: the probed blocks that do not show the text colour,
// font size and top padding they were given. Text inside the block that has a
// colour setting of its own keeps it. Text only a screen reader gets (a 1px
// clipped box, such as WordPress's `.screen-reader-text`) shows no colour.
export function ignoredStyleControls(picked) {
  const unseen = (node, root) => {
    for (let n = node; n && n !== root; n = n.parentElement) {
      const { position, overflowX, overflowY } = getComputedStyle(n);
      if (['absolute', 'fixed'].includes(position) && overflowX !== 'visible' && overflowY !== 'visible' && n.offsetWidth <= 1 && n.offsetHeight <= 1) return true;
    }
    return false;
  };
  return picked.map((p) => {
    const rgb = (c) => { const m = c.match(/color\(srgb ([\d.]+) ([\d.]+) ([\d.]+)/); return m ? `rgb(${m.slice(1, 4).map((v) => Math.round(v * 255)).join(', ')})` : c.replace(/rgba\((\d+), (\d+), (\d+), 1\)/, 'rgb($1, $2, $3)'); };
    // Find the block by the color it was given, as written or as a
    // script reserializes it (el.style rewrites hex as rgb()).
    const el = [...document.querySelectorAll('[style]')].find((n) => { const style = n.getAttribute('style').toLowerCase(); return style.includes(p.color) || style.includes(p.rgb); });
    if (!el) return { ...p, missing: ['rendered'] };
    const cs = getComputedStyle(el);
    const missing = [];
    if (rgb(cs.color) !== p.rgb) missing.push(`color ${cs.color}`);
    if (cs.fontSize !== '37px') missing.push(`font-size ${cs.fontSize}`);
    if (cs.paddingTop !== '23px') missing.push(`padding-top ${cs.paddingTop}`);
    const owned = (n) => /\bhas-[\w-]*color\b/.test(n.className || '') || /(^|;)\s*color\s*:/i.test(n.getAttribute('style') || '');
    const walker = document.createTreeWalker(el, NodeFilter.SHOW_TEXT);
    for (let t = walker.nextNode(); t; t = walker.nextNode()) {
      const host = t.parentElement;
      if (!t.textContent.trim() || !host.getClientRects().length || unseen(host, el)) continue;
      let own = false;
      for (let n = host; n && n !== el; n = n.parentElement) if (owned(n)) { own = true; break; }
      if (!own && rgb(getComputedStyle(host).color) !== p.rgb) { missing.push(`text color ${getComputedStyle(host).color} on <${host.tagName.toLowerCase()} class="${host.className}">`); break; }
    }
    return missing.length ? { ...p, missing } : null;
  }).filter(Boolean);
}

// Blocks of each probed type (heading, paragraph, button, group) whose style controls are set.
const BLOCK_CONTROL_PROBES = 3;
// Blocks whose inner blocks are another entity's (a template part, a synced
// pattern, a navigation menu): placed in a post, the editor shows them, but
// savePost saves only the post, so a style probe edit on them never reaches
// the front end and reads as a block that does not render.
const ENTITY_BLOCK = /^core\/(template-part|block|navigation)$/;

// A Playwright timeout, also one loadFront rethrew: a busy machine causes it as
// well as a defect. A probe that ran and read a wrong result is not one.
const timedOut = (error) => /Timeout \d+ms exceeded/.test(error?.message);
const TRIED_TWICE = 'Tried twice, the second time alone on a freshly loaded editor page; the first attempt timed out.';
const triedTwice = (evidence) => typeof evidence === 'string' ? `${TRIED_TWICE} ${evidence}` : { ...evidence, tried_twice: TRIED_TWICE };

const unobserved = (message) => Object.assign(new Error(message), { unmeasured: true });
export async function loadFront(page, url) {
  const response = await page.goto(url, { waitUntil: 'load', timeout: NAVIGATION_TIMEOUT_MS }).catch((error) => { throw unobserved(error.message); });
  if (!response?.ok()) throw unobserved(`Navigation ${response ? `HTTP ${response.status()}` : 'did not respond'}: ${url}`);
  return response;
}

// Fills and submits the login form in one task. wp-login.php focuses and
// selects the username 200 ms after it loads (wp_attempt_focus). Typed fields
// race it: on a loaded host the password went into the username field, the
// empty required password blocked the submit, and the login never left the page.
export const submitLogin = (page, user, pass) => page.evaluate(([user, pass]) => {
  document.querySelector('#user_login').value = user;
  document.querySelector('#user_pass').value = pass;
  document.querySelector('#wp-submit').click();
}, [user, pass]);

export async function loginEditor(page, wpUrl, user, pass, { redirectTo } = {}) {
  const loginUrl = new URL('/wp-login.php', wpUrl);
  if (redirectTo) loginUrl.searchParams.set('redirect_to', redirectTo);
  await page.goto(loginUrl.href, { timeout: NAVIGATION_TIMEOUT_MS });
  // WordPress can redirect an already authenticated browser straight to wp-admin.
  if (new URL(page.url()).pathname.includes('/wp-admin/')) return;
  // Commit the redirect without waiting for wp-admin's one-time setup work.
  try {
    await Promise.all([
      page.waitForURL((url) => url.pathname.includes('/wp-admin'), { waitUntil: 'commit', timeout: NAVIGATION_TIMEOUT_MS }),
      submitLogin(page, user, pass),
    ]);
  } catch (error) {
    if (new URL(page.url()).pathname.includes('wp-login.php')) {
      const message = await page.locator('#login_error').textContent({ timeout: 1_000 }).catch(() => null);
      throw new Error(`Login as ${user} failed: still on wp-login.php${message ? ` (${message.trim()})` : ''}`);
    }
    throw error;
  }
}

export async function openEditor(page, url, timeout = 120_000) {
  await loadFront(page, url);
  // Ready, not non-empty: the page's post may have zero blocks.
  await page.waitForFunction(() => window.wp?.data?.select('core/editor')?.__unstableIsEditorReady?.(), null, { timeout });
}

export async function typeIntoBlock(page, text, marker, placeCaret) {
  if (placeCaret) await placeCaret(text);
  else {
    await text.click();
    await page.keyboard.press('ControlOrMeta+a');
  }
  await page.keyboard.insertText(marker);
}

// Saves the post as its owner's Save button does. Gutenberg's savePost returns
// without a request or an error while another save is in flight, and the editor
// autosaves a changed post every 60 seconds, which a slow page's probes
// outlast: wait for that save, then start this one in the same task, so no
// autosave can start in between. savePost also resolves when the REST write
// fails. Never score the old frontend as ignoring the edit after an
// unsuccessful save, and say why it did not save.
export async function saveEdit(page, timeout = 120_000, { requireSaveable = false } = {}) {
  const failure = await page.evaluate(async ({ timeout, requireSaveable }) => {
    const { select, dispatch } = window.wp.data;
    const editor = select('core/editor');
    const deadline = Date.now() + timeout;
    while (editor.isSavingPost()) {
      if (Date.now() >= deadline) return `another save was still in flight after ${timeout} ms`;
      await new Promise((resolve) => setTimeout(resolve, 50));
    }
    if (requireSaveable && !editor.isEditedPostSaveable()) return 'the editor did not allow the post to be saved';
    await dispatch('core/editor').savePost();
    if (editor.didPostSaveRequestFail()) {
      const error = select('core').getLastEntitySaveError('postType', editor.getCurrentPostType(), editor.getCurrentPostId());
      return `the save request failed: ${error?.message || error?.code || 'no error message'}`;
    }
    return editor.isEditedPostDirty() ? 'the post still has unsaved changes after the save' : null;
  }, { timeout, requireSaveable });
  if (failure) throw Object.assign(unobserved(`Editor did not save the probe edit: ${failure}`), { saveRejected: !failure.startsWith('another save') });
}

// Runs in the editor: how many blocks of the open post differ from its saved
// content, per `block.attribute`. A block that is new, gone or replaced counts
// once as `block`, and its inner blocks are not compared.
export function openedBlockChanges() {
  const { select } = window.wp.data;
  const editor = select('core/editor');
  const { content } = editor.getCurrentPost();
  const changes = {};
  const count = (name) => { changes[name] = (changes[name] ?? 0) + 1; };
  const compare = (saved, open) => {
    for (let at = 0; at < Math.max(saved.length, open.length); at++) {
      const [was, is] = [saved[at], open[at]];
      if (was?.name !== is?.name) { count(`${(is ?? was).name}.block`); continue; }
      for (const name of new Set([...Object.keys(was.attributes), ...Object.keys(is.attributes)])) {
        if (JSON.stringify(was.attributes[name]) !== JSON.stringify(is.attributes[name])) count(`${is.name}.${name}`);
      }
      compare(was.innerBlocks, is.innerBlocks);
    }
  };
  compare(window.wp.blocks.parse(content?.raw ?? content ?? ''), editor.getEditorBlocks());
  return changes;
}

// Fails a page the editor changes just by opening it: its owner is asked to
// save, or warned on leaving, without having edited anything. A block does this
// when it corrects its saved attributes on mount, so blocks get `settle` ms to
// mount. The evidence also counts defaults a block fills in without marking
// the page as changed.
export async function opensUnsaved(page, settle = 3_000) {
  const dirty = await page.waitForFunction(() => window.wp.data.select('core/editor').isEditedPostDirty(), null, { timeout: settle })
    .then(() => true, (error) => { if (timedOut(error)) return false; throw error; });
  if (!dirty) return;
  const changed = await page.evaluate(openedBlockChanges);
  const names = Object.keys(changed);
  // Provider blocks (forms, products) are written by the importer, the rest by the engine.
  const owner = names.length && names.every((name) => /^(jetpack|woocommerce)\//.test(name)) ? { owner_repo: 'static-site-importer' } : {};
  throw Object.assign(new Error('The page opens with unsaved changes'), { evidence: { message: 'The page opens with unsaved changes', changed }, ...owner });
}

// Runs in the editor: the blocks of the page's template and of every template
// part it includes (nested parts too), each with the theme document it comes
// from and whether the editor validated it. wp.blocks.parse validates each
// block against its registered save(), as the editor does when it shows the
// template preview or opens the part in the Site Editor; the post's own
// blocks (inside core/post-content) are walked from the post, not here.
export async function templateDocumentBlocks() {
  const { select, resolveSelect } = window.wp.data;
  const id = select('core/editor').getCurrentTemplateId?.();
  if (!id) return [];
  const core = resolveSelect('core');
  const theme = (await core.getCurrentTheme())?.stylesheet;
  const all = [];
  const seen = new Set();
  const visit = async (kind, entityId, documentOf) => {
    if (seen.has(entityId)) return;
    seen.add(entityId);
    let record;
    try { record = await core.getEntityRecord('postType', kind, entityId); } catch (error) {
      // A template can name a part the theme does not ship: WooCommerce's
      // page-cart.html names the theme's `header` and `footer`, and a theme
      // without them answers 404. The editor shows that part as unavailable;
      // it has no blocks to validate. core-data rejects with the fetch
      // Response, which Playwright reports only as "Response".
      if (error?.status === 404) return;
      throw new Error(`${kind} ${entityId}: ${error?.status ? `HTTP ${error.status}` : String(error?.message || error)}`);
    }
    if (!record) return;
    const parts = [];
    const walk = (list) => list.forEach((b) => {
      all.push({ document: documentOf(record), name: b.name, valid: b.isValid });
      if (b.name === 'core/template-part' && b.attributes?.slug) parts.push(b.attributes);
      walk(b.innerBlocks);
    });
    walk(window.wp.blocks.parse(typeof record.content === 'string' ? record.content : record.content?.raw ?? ''));
    for (const part of parts) await visit('wp_template_part', `${part.theme || theme}//${part.slug}`, (r) => `parts/${r.slug}.html`);
  };
  await visit('wp_template', id, (r) => `templates/${r.slug}.html`);
  return all;
}

// WooCommerce serves its shop, cart, checkout and account pages by page ID
// and renders their WooCommerce blocks and shortcodes itself, per store
// state: an empty cart renders the empty-cart blocks and not the filled-cart
// ones, the account shortcode renders a login form. On such a page the
// probes act on the page's own blocks, not on blocks inside a
// `woocommerce/*` block. With no paragraph or heading of its own there is no
// text to select or save, and the frontend shows text the editor never
// holds, so the text probes are not applicable there, as authoring parity
// is not (lib/authoring-parity.mjs). A WooCommerce page that holds its own
// text is probed like any page.
export const TEXT_PROBES = ['editor_canvas_parity', 'editor_real_controls', 'editor_saved_text'];
export const PROVIDER_BLOCK = /^woocommerce\//;
const insideProvider = (blocks, at) => {
  for (let p = blocks[at].parent; p >= 0; p = blocks[p].parent) if (PROVIDER_BLOCK.test(blocks[p].name)) return true;
  return false;
};
// A page whose saved content holds no text at all (a gallery of images, say,
// under a header that is a template part) has no paragraph or heading to
// select or save either. Its canvas still has blocks to compare, so only the
// probes that edit text skip it. Text kept anywhere in the content, even in a
// block that is not a paragraph or heading, keeps the probes measuring it.
export const EDIT_TEXT_PROBES = ['editor_real_controls', 'editor_saved_text'];
export const contentText = (content) => String(content ?? '')
  .replace(/<!--[\s\S]*?-->/g, ' ')
  .replace(/<(script|style)\b[\s\S]*?<\/\1>/gi, ' ')
  .replace(/<[^>]*>/g, ' ')
  .replace(/&(?:nbsp|#160|#x0*a0);/gi, ' ')
  .trim();
export function notApplicableProbes(role, blocks, content) {
  const ownText = blocks.some((b, at) => (b.name === 'core/paragraph' || b.name === 'core/heading') && !insideProvider(blocks, at));
  if (role) return ownText ? null : { checks: TEXT_PROBES, reason: { woocommerce_page: role } };
  if (ownText || content === undefined || contentText(content)) return null;
  return { checks: EDIT_TEXT_PROBES, reason: { content_text_characters: 0 } };
}

// Runs `checkPage` over `todo` in `tabs` parallel tabs, keeping `todo`'s
// order. When a page throws, its tab moves on in a fresh page instead of
// rejecting the whole run and closing the browser under the other tabs.
//
// Editor load timeouts and probes that `checkPage` defers through its third
// argument share one retry list. They run alone in fresh pages after every
// tab has closed. A whole-page retry fills the original result slot; a probe
// retry sets `retry.ran` when it starts. Other page errors are reported at once.
export async function checkPagesInTabs(todo, tabs, open, checkPage, failed) {
  const result = new Array(todo.length);
  const retries = [];
  let next = 0;
  const tab = async () => {
    let own = await open();
    try {
      while (next < todo.length) {
        const at = next++;
        try { result[at] = await checkPage(own, todo[at], (retry) => retries.push({ ...retry, item: todo[at] })); } catch (error) {
          if (error?.loadingEditor && timedOut(error)) retries.push({ wholePage: true, at, item: todo[at] });
          else failed(todo[at], error);
          await own.close().catch(() => {});
          own = await open();
        }
      }
    } finally { await own.close().catch(() => {}); }
  };
  await Promise.all(Array.from({ length: Math.min(todo.length, tabs) }, tab));
  for (const retry of retries) {
    let own;
    try {
      own = await open();
      const checked = await checkPage(own, retry.item, null, retry.wholePage ? null : retry);
      if (retry.wholePage) result[retry.at] = checked;
      else if (!retry.ran) throw new Error('the repeated page did not offer this probe');
    } catch (error) { failed(retry.item, error, retry); } finally { await own?.close().catch(() => {}); }
  }
  return result.filter(Boolean);
}

export async function editorPages(wpUrl, site, wpCli, report = () => {}, cells, widths = [1440], captureRoot, derivedRoutes = [], sourceRoutes = new Map(), { themeOnlyRoutes, onThemeError, inspect = true, theme = true, needsWrapperMeasurement = () => false } = {}) {
  const wp = wordpressRunner(site, wpCli);
  const user = wp('user', 'list', '--role=administrator', '--field=user_login').split('\n')[0];
  const pass = randomBytes(12).toString('hex');
  wp('user', 'update', user, `--user_pass=${pass}`, '--skip-email');
  // The Welcome Guide is a modal over the whole editor: until dismissed, no
  // toolbar button is reachable and no canvas block is clickable. Closing it
  // after load raced its render, and a guide that opened late failed every
  // editor check on every page as a site defect. Store it dismissed instead.
  // The settings sidebar is stored closed too: the editor opens it by default
  // and it narrows the canvas from 1440 to 1160px, so every probe edited and
  // measured the page below the 1440 its findings report (blocks-engine
  // #8828). editor_real_controls accepts the block toolbar.
  wp('user', 'meta', 'update', user, 'wp_persisted_preferences', JSON.stringify({ 'core/edit-post': { welcomeGuide: false }, core: { isComplementaryAreaVisible: false } }), '--format=json');
  // The editor checks use English accessible names: a translated admin UI
  // times out on those selectors and reports site defects. Set only the probe
  // user's locale so the site language and imported content stay unchanged.
  wp('user', 'meta', 'update', user, 'locale', 'en_US');
  // The first editor load on a fresh import creates the user's global styles
  // post. Saving a post makes WordPress (7.2+) flush its rewrite rules under
  // the site locale (WP_Rewrite::get_random_base); for this user, whose locale
  // differs, the switch re-registers the core post types and drops editor
  // support a theme added on `init`, such as `default-mode: template-locked`
  // for pages. The page whose editor request created the post then opened in
  // `post-only`, title field shown, and only on that one load (#3843). Create
  // the post before any editor opens.
  wp('eval', 'WP_Theme_JSON_Resolver::get_user_global_styles_post_id();', `--user=${user}`);
  const pages = JSON.parse(wp('post', 'list', '--post_type=page', '--post_status=publish', '--fields=ID,url', '--format=json'));
  const wooRoles = new Map(Object.entries(JSON.parse(wp('eval', `echo wp_json_encode( function_exists( 'wc_get_page_id' ) ? (object) array_filter( array_map( 'wc_get_page_id', array( 'shop' => 'shop', 'cart' => 'cart', 'checkout' => 'checkout', 'myaccount' => 'myaccount' ) ), fn( $id ) => $id > 0 ) : new stdClass() );`) || '{}')).map(([role, id]) => [Number(id), role]));

  const browser = await chromium.launch();
  try {
    // One context: every tab shares the login cookie.
    const context = await browser.newContext({ viewport: { width: 1440, height: 900 } });
    const page = await context.newPage();
    page.setDefaultTimeout(10_000);
    await loginEditor(page, wpUrl, user, pass);
    if (themeOnlyRoutes) return await themeChecks(page, wpUrl, themeOnlyRoutes, report, captureRoot, site, sourceRoutes);
    // Each page's checks run in their own tab, a few pages at once: an editor
    // boot dominates and the site serves several requests in parallel
    // (PHP_CLI_SERVER_WORKERS). Results keep the site's page order.
    const routeKey = (route) => route.replace(/\/$/, '') || '/';
    const derived = new Set(derivedRoutes.map(routeKey));
    const referenceFile = captureRoot && join(captureRoot, 'fidelity-reference.json');
    const referenceByRoute = new Map();
    if (inspect && referenceFile && existsSync(referenceFile)) {
      for (const entry of JSON.parse(readFileSync(referenceFile, 'utf8')).entries ?? []) {
        if (!entry.route || entry.state !== 'baseline') continue;
        const key = routeKey(new URL(entry.route, wpUrl).pathname);
        const entries = referenceByRoute.get(key) ?? [];
        entries.push(entry);
        referenceByRoute.set(key, entries);
      }
    }
    const todo = pages.filter(({ url }) => {
      const route = new URL(url).pathname;
      const sourceRoute = sourceRoutes.get(route) ?? route;
      return !derived.has(routeKey(sourceRoute)) && (!cells || cells.some((c) => c.route == null || ((c.source_route ?? c.route) === sourceRoute && (c.width == null || c.width === 1440))));
    });
    // An empty page_template keeps the page's template as it is.
    // WooCommerce reports its Shop page's template as `archive-product`,
    // which is no page template, and wp_update_post refuses to save a
    // post given one ("Invalid page template").
    const restore = (ID, content) => {
      const file = `${site}/.import-loop-restore-${ID}.html`;
      writeFileSync(file, content);
      try { wp('post', 'update', String(ID), file, '--page_template='); } finally { unlinkSync(file); }
    };
    const checkPage = async (page, { ID, url }, retryLater, retry) => {
      // A load timeout happens before any edits. A probe's first attempt
      // restored the post, but a save still in flight could have landed since.
      if (retry) restore(ID, retry.original);
      try {
        await openEditor(page, new URL(`/wp-admin/post.php?post=${ID}&action=edit`, wpUrl).href);
      } catch (error) { throw Object.assign(error, { loadingEditor: true }); }
      const blocks = await page.evaluate(() => {
        const all = [];
        const walk = (list, depth, parent) => list.forEach((b) => {
          // A block type that names its container in `parent` or `ancestor` cannot sit any higher (checks.mjs).
          const { parent: parents, ancestor } = window.wp.blocks.getBlockType(b.name) || {};
          const required = parent >= 0 && [...(parents || []), ...(ancestor || [])].includes(all[parent].name) ? { required: true } : {};
          const { className, anchor, type } = b.attributes || {};
          // An authored-input's control type decides whether core could hold it (checks.mjs).
          const inputType = /\/authored-input(-[0-9a-f]{64})?$/.test(b.name) && typeof type === 'string' ? { inputType: type } : {};
          // Whether a carousel pages decides whether core blocks could hold its slides (checks.mjs).
          const { slideCount, itemsPerView, presentation, showArrows, showDots, swipe, autoplayInterval, thumbnails } = b.attributes || {};
          const carousel = /\/authored-carousel(-[0-9a-f]{64})?$/.test(b.name) ? { carousel: { slides: slideCount, visible: presentation === 'slideshow' ? 1 : itemsPerView, operable: showArrows === true || showDots === true || swipe === true || autoplayInterval > 0 || thumbnails?.length > 0 } } : {};
          // Whether a select is wired to a product listing decides whether any block could sort or filter it (checks.mjs).
          const control = /\/authored-select(-[0-9a-f]{64})?$/.test(b.name) ? b.attributes?.metadata?.staticSiteImporterListingControl : null;
          const listing = typeof control?.param === 'string' && control.param ? { listingParam: control.param } : {};
          // An icon-only button with an action: core/button's label holds text only (checks.mjs).
          const { buttonAction, iconHtml, label } = b.attributes || {};
          const iconAction = /\/copy-to-clipboard(-[0-9a-f]{64})?$/.test(b.name) && buttonAction && iconHtml && !label ? { iconAction: buttonAction } : {};
          const at = all.push({ name: b.name, valid: b.isValid, depth, parent, ...(className ? { className } : {}), ...(anchor ? { anchor } : {}), ...required, ...inputType, ...carousel, ...listing, ...iconAction, wrappers: Array.isArray(b.attributes?.wrappers) ? b.attributes.wrappers.map((w) => ({ tagName: w?.tagName, attributes: Object.fromEntries(Object.keys(w?.attributes || {}).map((n) => [n, ''])) })) : undefined }) - 1;
          walk(b.innerBlocks, depth + 1, at);
        });
        walk(window.wp.data.select('core/editor').getEditorBlocks(), 1, -1);
        return all;
      });
      // The template and template parts around the post, parsed as the editor
      // parses them (templateDocumentBlocks). The template id is set once the
      // editor resolves it; a classic theme has none.
      await page.waitForFunction(() => window.wp.data.select('core/editor').getCurrentTemplateId?.(), null, { timeout: 30_000 }).catch(() => {});
      const templateBlocks = await page.evaluate(templateDocumentBlocks);
      const route = new URL(url).pathname;
      // The saved content before any probe edits it, rendered at each width:
      // content saved twice and shown at disjoint widths (duplicated-content.mjs).
      const original = retry?.original ?? wp('post', 'get', String(ID), '--field=post_content');
      const listFailure = listViewFailure(blocks);
      const wrapperRedundancy = !retry && (listFailure || needsWrapperMeasurement(blocks))
        ? await measureWrappers(browser, new URL(`${route}${new URL(url).search}`, wpUrl).href, original) : undefined;
      let duplicates;
      if (!retry) try {
        const sourceRoute = sourceRoutes.get(route) ?? route;
        const reference = referenceByRoute.get(routeKey(sourceRoute));
        const source = captureRoot && routeDocument(join(captureRoot, 'website'), sourceRoute);
        duplicates = await duplicatedContentOnPage(browser, url, original, widths, reference, source ? readFileSync(source, 'utf8') : undefined);
      }
      catch (error) { duplicates = { error: String(error.message || error) }; }
      // The subject is the check, so a finding's signature stays stable across
      // imports; `image` names the failing image in the evidence, so a Replace
      // failure is never anonymous. Upload paths carry the month and
      // WordPress's -1/-2 duplicate suffixes, so they cannot be a signature.
      const probes = new Map();
      const check = async (name, action, image) => {
        // Block client IDs change on every load: a retry finds its probe by
        // name, image and place among the probes that share both.
        const probe = JSON.stringify([name, image]);
        probes.set(probe, (probes.get(probe) ?? 0) + 1);
        const key = `${probe}#${probes.get(probe)}`;
        if (retry && retry.key !== key) return;
        if (retry) retry.ran = true;
        try { await action(); } catch (error) {
          // A Playwright call log ends with why an action failed (the element
          // that intercepts pointer events, say): keep its head and its tail.
          const text = String(error.message || error);
          const found = error.evidence ?? (text.length > 1000 ? `${text.slice(0, 400)} … ${text.slice(-600)}` : text);
          const evidence = retry ? triedTwice(found) : found;
          // The style probe can count failures only after it sampled the
          // saved blocks. An interrupted probe is not one failing block.
          const measured = !error.unmeasured && (name !== 'editor_block_controls' || Number.isInteger(error.evidence?.count));
          const finding = { stage: 'editability', check: name, measured, owner_repo: error.owner_repo ?? 'blocks-engine', subject: name, route, width: 1440, evidence: image ? { image, error: evidence } : evidence };
          if (retryLater && timedOut(error)) retryLater({ key, original, image, finding });
          else report(finding);
        }
      };

      const skipped = notApplicableProbes(wooRoles.get(Number(ID)), blocks, original);
      const applicable = (name) => !skipped?.checks.includes(name);
      const canvas = page.locator('iframe[name="editor-canvas"]');
      const frame = await canvas.count() ? page.frameLocator('iframe[name="editor-canvas"]') : page;
      if (applicable('editor_canvas_parity')) await check('editor_canvas_parity', async () => {
        // Editor-ready precedes the rendering mode the editor opens in and
        // the template parts around the post: wait for the mode (the post
        // title field shows only in `post-only` mode, #3843), then for each
        // part to have its blocks and drop its loading spinner, so the canvas
        // is sampled as an editor sees it. A mode or part that never settles
        // is sampled as it stands and reports its own mismatch.
        await page.waitForFunction(renderingModeSettled, null, { timeout: 30_000 }).catch(() => {});
        await page.waitForFunction(templatePartsRendered, null, { timeout: 30_000 }).catch(() => {});
        await frame.locator('[data-type="core/template-part"] .components-spinner').first().waitFor({ state: 'detached', timeout: 15_000 }).catch(() => {});
        const front = await browser.newPage({ viewport: { width: 1440, height: 900 } });
        try {
          // The front page shares the editor's budget: on a loaded runner the
          // default 30s locator wait timed out on a page that renders, and
          // reported a working canvas as a blocker (pass 8 of one site's chain).
          await loadFront(front, url);
          const shown = front.locator('main, .wp-site-blocks').first();
          const b = await shown.evaluate(sampleCanvas, null, { timeout: 120_000 });
          const cartViews = await shown.evaluate(showsEmptyCart) ? await page.evaluate(setCartViews, { view: EMPTY_CART_VIEW }) : [];
          let a;
          try {
            if (cartViews.length) await frame.locator(`[data-type="${EMPTY_CART_VIEW}"]`).first().waitFor({ state: 'visible', timeout: 15_000 }).catch(() => {});
            a = await frame.locator('.editor-styles-wrapper, .is-root-container').first().evaluate(sampleCanvas, null, { timeout: 120_000 });
          } finally {
            if (cartViews.length) await page.evaluate(setCartViews, { restore: cartViews });
          }
          const missing = canvasParityMismatches(a, b);
          if (missing.length) throw Object.assign(new Error('Canvas text differs from the front end'), { evidence: canvasParityEvidence(a, b, missing) });
        } finally { await front.close(); }
      });
      // Before any probe clicks or edits.
      await check('editor_opens_unsaved', () => opensUnsaved(page));
      if (applicable('editor_real_controls')) await check('editor_real_controls', async () => {
        await (await reachableText(frame)).click();
        if (!await page.locator('.block-editor-block-toolbar, .block-editor-block-inspector').count()) throw new Error('No block toolbar or inspector for selected text');
      });
      await check('editor_list_view', () => inListView(page, async () => {
        // The fixed evidence string gave an agent no path, counts, or target,
        // so its attempts were blind (issue #2956): report the counts and the
        // deepest chain, whose classNames and anchors map to the capture's DOM.
        // The evidence's `measure` lets a partial simplification count as
        // progress before the route stops failing (#3689).
        if (listFailure) throw Object.assign(new Error(listFailure.message), {
          evidence: { ...listFailure.evidence, wrapper_redundancy: wrapperRedundancy ?? { error: 'no browser result recorded' } },
        });
      }));
      // The canvas width the editing probes below act at: 1440, the width
      // their findings report, unless a panel was left open.
      const canvasWidth = await canvas.count() ? await canvas.evaluate((f) => Math.round(f.getBoundingClientRect().width)).catch(() => null) : null;
      // Save real edits, then restore the exact original post even on failure.
      const marker = `Import loop edit ${randomBytes(5).toString('hex')}`;
      try {
        if (applicable('editor_saved_text')) await check('editor_saved_text', async () => {
          // WordPress 7.2 can move script-driven focus to the canvas body
          // on pages that start with an image-only paragraph. Skip blocks
          // with no text to replace and edit through the focused canvas.
          const text = await reachableText(frame);
          await typeIntoBlock(page, text, marker);
          await saveEdit(page);
          const front = await browser.newPage();
          try {
            await loadFront(front, url);
            // textContent is the saved text as written; innerText applies CSS such as text-transform.
            if (!(await front.locator('body').textContent()).includes(marker)) throw new Error('Saved text absent from frontend');
          } finally { await front.close(); }
        });
        // Probe every visible, non-inert image up to a small bound: a fix that moves a
        // header (with its logo) into a template part used to shift this probe
        // onto an unrelated image, and its Replace timeout was scored against
        // the fix without naming any image at all. Each probe reports its own
        // image by src or anchor, so a failure points at the defect.
        if (blocks.some((b) => b.name === 'core/image')) {
          const frontPaths = async () => {
            const front = await browser.newPage();
            try {
              await loadFront(front, url);
              return frontendImagePaths(await front.locator('img').evaluateAll((list) => list.map((i) => i.src)), front.url());
            } finally { await front.close(); }
          };
          const probes = await withoutHiddenImages(page, await probedImages(frame, Infinity), async (viewport) => {
            const front = await browser.newPage({ viewport });
            await loadFront(front, url);
            return front;
          });
          for (const { index, image, looped } of probes) {
            const identity = await image.evaluate((figure) => ({ src: figure.querySelector('img')?.getAttribute('src') ?? null, anchor: figure.querySelector('a[href]')?.getAttribute('href') ?? null })).catch(() => ({}));
            await check('editor_saved_image', () => replaceImage(page, { image, looped }, wpUrl, frontPaths), imageSubject(wpUrl, identity, index));
            // A failed probe can leave the media modal open: dismiss it so the
            // next probe fails on its own image, not on a leftover overlay.
            if (await page.getByRole('dialog').count()) {
              await page.keyboard.press('Escape');
              await page.getByRole('dialog').waitFor({ state: 'hidden', timeout: 2500 }).catch(() => {});
            }
          }
        }
        // A block's own style controls must style it: set text color, font
        // size and top padding on a few headings, paragraphs, buttons and
        // groups through the editor, save, and require the front end to show
        // all three on that block, with its visible text in that color. Import
        // CSS that outranks block settings (a class rule on the block or on a
        // span inside it) fails here, so the design is not editable even when
        // the editor opens. Text inside a block with its own color setting
        // keeps that setting. A block with a link or heading color control
        // gets the color there too, as an owner recoloring its text would:
        // core's text color never reaches the links and headings the global
        // elements (theme.json `elements.link`, `elements.h3`) paint. Each
        // block that fails counts once.
        await check('editor_block_controls', async () => {
          // In template mode, never fall back to the template's blocks while
          // its post-content controller is still mounting.
          try {
            await page.waitForFunction(() => {
              const { select } = window.wp.data;
              const editor = select('core/editor');
              if (!editor.getEditorBlocks().length) return true;
              const be = select('core/block-editor');
              if (editor.getRenderingMode() === 'post-only') return be.getBlockOrder().length > 0;
              const [content] = be.getBlocksByName('core/post-content');
              return content && be.getBlockOrder(content).length > 0;
            }, null, { timeout: 120_000 });
          } catch (error) { throw unobserved(error.message); }
          const picked = await page.evaluate(({ per, provider, providerBlock, entityBlock }) => {
            const { select, dispatch } = window.wp.data;
            const owns = (name, element) => select('core/blocks').hasBlockSupport(name, ['color', element]);
            const editor = select('core/editor');
            if (!editor.getEditorBlocks().length) return [];
            const be = select('core/block-editor');
            const [content] = be.getBlocksByName('core/post-content');
            const all = [];
            const walk = (root) => be.getBlockOrder(root).forEach((id) => { all.push(be.getBlock(id)); walk(id); });
            walk(editor.getRenderingMode() === 'post-only' ? undefined : content);
            // Only blocks the post saves: not a template part's, synced
            // pattern's or navigation menu's blocks placed in the content,
            // which savePost leaves unsaved (their own entities), and on a
            // WooCommerce page, only the page's own blocks (notApplicableProbes).
            const own = (b) => !be.getBlockParents(b.clientId).some((id) => new RegExp(entityBlock).test(be.getBlockName(id)) || (provider && new RegExp(providerBlock).test(be.getBlockName(id))));
            const chosen = ['core/heading', 'core/paragraph', 'core/button', 'core/group'].flatMap((name) => all.filter((b) => b.name === name && own(b)).slice(0, per));
            return chosen.map((b, i) => {
              const color = `#0b1c${(16 + i).toString(16)}`;
              const style = b.attributes.style || {};
              // As the inspector does: a custom value replaces the block's preset.
              const elements = { ...style.elements };
              for (const element of ['link', 'heading']) if (owns(b.name, element)) elements[element] = { ...elements[element], color: { ...elements[element]?.color, text: color } };
              dispatch('core/block-editor').updateBlockAttributes(b.clientId, { textColor: undefined, fontSize: undefined, style: { ...style, ...(Object.keys(elements).length ? { elements } : {}), color: { ...style.color, text: color }, typography: { ...style.typography, fontSize: '37px' }, spacing: { ...style.spacing, padding: { ...style.spacing?.padding, top: '23px' } } } });
              return { name: b.name, className: b.attributes.className || '', color, rgb: `rgb(11, 28, ${16 + i})` };
            });
          }, { per: BLOCK_CONTROL_PROBES, provider: wooRoles.has(Number(ID)), providerBlock: PROVIDER_BLOCK.source, entityBlock: ENTITY_BLOCK.source });
          if (!picked.length) return;
          await saveEdit(page);
          const front = await browser.newPage({ viewport: { width: 1440, height: 900 } });
          try {
            await loadFront(front, url);
            const failing = await front.evaluate(ignoredStyleControls, picked);
            if (failing.length) throw Object.assign(new Error(`${failing.length} of ${picked.length} blocks ignore their own style controls`), { evidence: { count: failing.length, probed: picked.length, failing: failing.map(({ name, className, missing }) => ({ name, className, missing })) } });
          } finally { await front.close(); }
        });
      } finally {
        restore(ID, original);
      }
      return { id: ID, route, blocks, duplicates, wrapperRedundancy, templateBlocks, canvas_width: canvasWidth, ...(skipped ? { not_applicable: skipped } : {}) };
    };
    const open = async () => { const own = await context.newPage(); own.setDefaultTimeout(10_000); return own; };
    // Without `inspect`, the pages are only listed, for the theme checks.
    const result = !inspect ? todo.map(({ url }) => ({ route: new URL(url).pathname })) : await checkPagesInTabs(todo, Number(process.env.IMPORT_LOOP_EDITOR_TABS) || 4, open, checkPage, ({ url }, error, retry) => {
      // The probe never ran again, so nothing measured it: neither a pass nor a defect.
      if (retry && !retry.wholePage && !retry.ran) {
        const evidence = triedTwice(`The second attempt did not reach the probe: ${error.message || error}`);
        report({ ...retry.finding, measured: false, evidence: retry.image ? { image: retry.image, error: evidence } : evidence });
        return;
      }
      const evidence = String(error.message || error);
      report({ stage: 'editability', check: 'editor', measured: false, subject: 'block_editor', route: new URL(url).pathname, width: 1440, evidence: retry?.wholePage ? triedTwice(evidence) : evidence });
    });
    if (!theme) return result;
    const themeRoutes = result.map((p) => p.route);
    const themeFindings = [];
    try {
      await themeChecks(page, wpUrl, themeRoutes, (finding) => themeFindings.push(finding), captureRoot, site, sourceRoutes);
      for (const finding of themeFindings) report(finding);
    } catch (error) {
      if (onThemeError) onThemeError(error, themeRoutes);
      else report({ stage: 'theme', check: 'theme_checks', measured: false, subject: 'site_editor', evidence: String(error.message || error) });
    }
    return result;
  } finally {
    await browser.close();
  }
}
