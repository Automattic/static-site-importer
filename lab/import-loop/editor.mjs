// What an editor gets: every imported page opened in the block editor, as the
// editor parsed it. Each page lists its blocks with name, nesting depth,
// className and anchor (and an authored-input's control `inputType`), and
// whether the editor validated it, plus the wrapper tags and attribute names a
// generated block keeps (see shape.mjs). An invalid
// block shows "This block contains unexpected or invalid content" and cannot
// be edited until recovered.
//
// The site is a disposable import: its first administrator gets a fresh
// password for the session. `wpCli` runs WP-CLI against `site` by path.
import { wordpressRunner } from './wordpress.mjs';
import { randomBytes } from 'node:crypto';
import { chromium } from 'playwright';
import { listViewFailure } from './list-view.mjs';
import { themeChecks } from './theme.mjs';
import { imageSubject } from './image-subject.mjs';
import { duplicatedContentOnPage } from './duplicated-content.mjs';
import { sampleCanvas, canvasParityMismatches, canvasParityEvidence, templatePartsRendered } from './canvas-parity.mjs';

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

// Each Replace probe saves the post and loads the frontend, so the probes are
// bounded: a page with dozens of images must not dominate the whole run.
const SAVED_IMAGE_PROBES = 5;

// A point of an image block that the block itself receives, relative to its
// box, or null when other blocks cover all of it. A source can lay a badge or
// caption over the middle of a picture; an owner clicks the uncovered part,
// so the probe does too instead of always clicking the centre. Runs in the
// editor canvas; the block must be scrolled into view.
export function uncoveredPoint(figure) {
  const box = figure.getBoundingClientRect();
  const spots = [[0.5, 0.5], [0.25, 0.25], [0.75, 0.25], [0.25, 0.75], [0.75, 0.75], [0.1, 0.1], [0.9, 0.1], [0.1, 0.9], [0.9, 0.9]];
  for (const [fx, fy] of spots) {
    const hit = figure.ownerDocument.elementFromPoint(box.left + box.width * fx, box.top + box.height * fy);
    if (hit && figure.contains(hit)) return { x: box.width * fx, y: box.height * fy };
  }
  return null;
}
// Blocks of each probed type (heading, paragraph, button, group) whose style controls are set.
const BLOCK_CONTROL_PROBES = 3;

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
    const record = await core.getEntityRecord('postType', kind, entityId);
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

export async function editorPages(wpUrl, site, wpCli, report = () => {}, cells, widths = [1440], captureRoot, derivedRoutes = [], sourceRoutes = new Map()) {
  const wp = wordpressRunner(site, wpCli);
  const user = wp('user', 'list', '--role=administrator', '--field=user_login').split('\n')[0];
  const pass = randomBytes(12).toString('hex');
  wp('user', 'update', user, `--user_pass=${pass}`, '--skip-email');
  // The Welcome Guide is a modal over the whole editor: until dismissed, no
  // toolbar button is reachable and no canvas block is clickable. Closing it
  // after load raced its render, and a guide that opened late failed every
  // editor check on every page as a site defect. Store it dismissed instead.
  wp('user', 'meta', 'update', user, 'wp_persisted_preferences', JSON.stringify({ 'core/edit-post': { welcomeGuide: false } }), '--format=json');
  // The editor checks use English accessible names: a translated admin UI
  // times out on those selectors and reports site defects. Set only the probe
  // user's locale so the site language and imported content stay unchanged.
  wp('user', 'meta', 'update', user, 'locale', 'en_US');
  const pages = JSON.parse(wp('post', 'list', '--post_type=page', '--post_status=publish', '--fields=ID,url', '--format=json'));

  const browser = await chromium.launch();
  try {
    // One context: every tab shares the login cookie.
    const context = await browser.newContext({ viewport: { width: 1440, height: 900 } });
    const page = await context.newPage();
    page.setDefaultTimeout(10_000);
    await page.goto(new URL('/wp-login.php', wpUrl).href);
    await page.fill('#user_login', user);
    await page.fill('#user_pass', pass);
    // Logging in lands on the first wp-admin load of a fresh import, which runs
    // one-time admin work that can outlast even an editor-boot budget on a
    // loaded host. Wait only for the redirect to wp-admin to commit, not for
    // that page's load event: the editor checks navigate on their own.
    try {
      await Promise.all([
        page.waitForURL((url) => url.pathname.includes('/wp-admin'), { waitUntil: 'commit', timeout: 120_000 }),
        page.click('#wp-submit'),
      ]);
    } catch (error) {
      if (new URL(page.url()).pathname.includes('wp-login.php')) {
        const message = await page.locator('#login_error').textContent({ timeout: 1_000 }).catch(() => null);
        throw new Error(`Login as ${user} failed: still on wp-login.php${message ? ` (${message.trim()})` : ''}`);
      }
      throw error;
    }
    // Each page's checks run in their own tab, a few pages at once: an editor
    // boot dominates and the site serves several requests in parallel
    // (PHP_CLI_SERVER_WORKERS). Results keep the site's page order.
    const routeKey = (route) => route.replace(/\/$/, '') || '/';
    const derived = new Set(derivedRoutes.map(routeKey));
    const todo = pages.filter(({ url }) => {
      const route = new URL(url).pathname;
      const sourceRoute = sourceRoutes.get(route) ?? route;
      return !derived.has(routeKey(sourceRoute)) && (!cells || cells.some((c) => c.route == null || ((c.source_route ?? c.route) === sourceRoute && (c.width == null || c.width === 1440))));
    });
    const result = new Array(todo.length);
    const checkPage = async (page, { ID, url }) => {
      await page.goto(new URL(`/wp-admin/post.php?post=${ID}&action=edit`, wpUrl).href, { waitUntil: 'load', timeout: 120_000 });
      // Ready, not non-empty: a page with no content (WooCommerce's Shop page)
      // opens with zero blocks, and that is what an editor gets. The wait
      // shares the navigation's budget: on a loaded runner an editor takes
      // over 30s to boot, and a shorter wait reports a working editor as
      // an unmeasured editor finding and refutes the fix under test.
      await page.waitForFunction(() => window.wp?.data?.select('core/editor')?.__unstableIsEditorReady?.(), null, { timeout: 120_000 });
      const blocks = await page.evaluate(() => {
        const all = [];
        const walk = (list, depth, parent) => list.forEach((b) => {
          const { className, anchor, type } = b.attributes || {};
          // An authored-input's control type decides whether core could hold it (checks.mjs).
          const inputType = /\/authored-input(-[0-9a-f]{64})?$/.test(b.name) && typeof type === 'string' ? { inputType: type } : {};
          const at = all.push({ name: b.name, valid: b.isValid, depth, parent, ...(className ? { className } : {}), ...(anchor ? { anchor } : {}), ...inputType, wrappers: Array.isArray(b.attributes?.wrappers) ? b.attributes.wrappers.map((w) => ({ tagName: w?.tagName, attributes: Object.fromEntries(Object.keys(w?.attributes || {}).map((n) => [n, ''])) })) : undefined }) - 1;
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
      const original = wp('post', 'get', String(ID), '--field=post_content');
      let duplicates;
      try { duplicates = await duplicatedContentOnPage(browser, url, original, widths); }
      catch (error) { duplicates = { error: String(error.message || error) }; }
      // The subject is the check, so a finding's signature stays stable across
      // imports; `image` names the failing image in the evidence, so a Replace
      // failure is never anonymous. Upload paths carry the month and
      // WordPress's -1/-2 duplicate suffixes, so they cannot be a signature.
      const check = async (name, action, image) => {
        try { await action(); } catch (error) {
          // A Playwright call log ends with why an action failed (the element
          // that intercepts pointer events, say): keep its head and its tail.
          const text = String(error.message || error);
          const evidence = error.evidence ?? (text.length > 1000 ? `${text.slice(0, 400)} … ${text.slice(-600)}` : text);
          report({ stage: 'editability', check: name, owner_repo: 'blocks-engine', subject: name, route, width: 1440, evidence: image ? { image, error: evidence } : evidence });
        }
      };

      const canvas = page.locator('iframe[name="editor-canvas"]');
      const frame = await canvas.count() ? page.frameLocator('iframe[name="editor-canvas"]') : page;
      await check('editor_canvas_parity', async () => {
        // Editor-ready precedes the template parts around the post: wait for
        // each to have its blocks and drop its loading spinner, so the canvas
        // is sampled as an editor sees it. A part that never loads is sampled
        // as it stands and reports its own mismatch.
        await page.waitForFunction(templatePartsRendered, null, { timeout: 30_000 }).catch(() => {});
        await frame.locator('[data-type="core/template-part"] .components-spinner').first().waitFor({ state: 'detached', timeout: 15_000 }).catch(() => {});
        const front = await browser.newPage({ viewport: { width: 1440, height: 900 } });
        try {
          // The front page shares the editor's budget: on a loaded runner the
          // default 30s locator wait timed out on a page that renders, and
          // reported a working canvas as a blocker (replit-zach-s21 p8).
          await front.goto(url, { waitUntil: 'load', timeout: 120_000 });
          const a = await frame.locator('.editor-styles-wrapper, .is-root-container').first().evaluate(sampleCanvas, null, { timeout: 120_000 });
          const b = await front.locator('main, .wp-site-blocks').first().evaluate(sampleCanvas, null, { timeout: 120_000 });
          const missing = canvasParityMismatches(a, b);
          if (missing.length) throw new Error(canvasParityEvidence(a, b, missing));
        } finally { await front.close(); }
      });
      await check('editor_real_controls', async () => {
        await visible(frame.locator(EDITABLE_TEXT)).first().click();
        if (!await page.locator('.block-editor-block-toolbar, .block-editor-block-inspector').count()) throw new Error('No block toolbar or inspector for selected text');
      });
      await check('editor_list_view', async () => {
        await page.getByRole('button', { name: /document overview|list view/i }).first().click();
        const tree = page.locator('.block-editor-list-view-tree');
        await tree.waitFor();
        // The fixed evidence string gave an agent no path, counts, or target,
        // so its attempts were blind (issue #2956): report the counts and the
        // deepest chain, whose classNames and anchors map to the capture's DOM.
        // The evidence's `measure` lets a partial simplification count as
        // progress before the route stops failing (#3689).
        const failure = listViewFailure(blocks);
        if (failure) throw Object.assign(new Error(failure.message), { evidence: failure.evidence });
      });
      // Save real edits, then restore the exact original post even on failure.
      const marker = `Import loop edit ${randomBytes(5).toString('hex')}`;
      try {
        await check('editor_saved_text', async () => {
          const text = visible(frame.locator(EDITABLE_TEXT)).first();
          await text.fill(marker);
          await page.evaluate(async () => { await window.wp.data.dispatch('core/editor').savePost(); });
          const front = await browser.newPage();
          try {
            await front.goto(url);
            // textContent is the saved text as written; innerText applies CSS such as text-transform.
            if (!(await front.locator('body').textContent()).includes(marker)) throw new Error('Saved text absent from frontend');
          } finally { await front.close(); }
        });
        // Probe every visible, non-inert image up to a small bound: a fix that moves a
        // header (with its logo) into a template part used to shift this probe
        // onto an unrelated image, and its Replace timeout was scored against
        // the fix without naming any image at all. Each probe reports its own
        // image by src or anchor, so a failure points at the defect.
        // Playwright's visible ignores opacity: an image in a transparent
        // layer (a stacked slideshow's inactive slide, as the source shows
        // it) is unseen, and the opaque layer above it takes the click.
        if (blocks.some((b) => b.name === 'core/image')) {
          const images = visible(frame.locator('[data-type="core/image"]:not([inert])'));
          const seen = await images.evaluateAll((list) => list.flatMap((figure, index) => {
            for (let node = figure; node; node = node.parentElement) if (getComputedStyle(node).opacity === '0') return [];
            return [index];
          }));
          for (const index of seen.slice(0, SAVED_IMAGE_PROBES)) {
            const image = images.nth(index);
            const identity = await image.evaluate((figure) => ({ src: figure.querySelector('img')?.getAttribute('src') ?? null, anchor: figure.querySelector('a[href]')?.getAttribute('href') ?? null })).catch(() => ({}));
            await check('editor_saved_image', async () => {
              await image.scrollIntoViewIfNeeded();
              const point = await image.evaluate(uncoveredPoint);
              await image.click(point ? { position: point } : {});
              await page.getByRole('button', { name: /replace/i }).first().click();
              await page.getByRole('menuitem', { name: /media library/i }).click();
              const dialog = page.getByRole('dialog');
              await dialog.waitFor();
              // The modal can open on "Upload files"; choosing from the library is a tab away.
              await dialog.getByRole('tab', { name: /media library/i }).click();
              // Replace opens with the image's current attachment selected, and
              // clicking a selected attachment deselects it, leaving Select
              // disabled: choose one that is not selected, and wait for it to
              // be checked before selecting.
              const choice = dialog.locator('.attachment:not(.selected)').first();
              await choice.waitFor();
              await choice.click();
              await dialog.locator('.attachment[aria-checked="true"]').first().waitFor();
              await dialog.getByRole('button', { name: /select|replace/i }).last().click();
              await page.evaluate(async () => { await window.wp.data.dispatch('core/editor').savePost(); });
              const replaced = await image.locator('img').first().getAttribute('src');
              const front = await browser.newPage();
              try {
                await front.goto(url);
                const paths = await front.locator('img').evaluateAll((list) => list.map((i) => new URL(i.src).pathname));
                if (!replaced || !paths.includes(new URL(replaced, wpUrl).pathname)) throw new Error('Replacement image absent from frontend');
              } finally { await front.close(); }
            }, imageSubject(wpUrl, identity, index));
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
        // keeps that setting. A block with a link color control gets the
        // color there too, as an owner recoloring its text would: core's
        // text color never reaches links, which the global link element
        // (theme.json `elements.link`) paints. Each block that fails counts once.
        await check('editor_block_controls', async () => {
          const picked = await page.evaluate(({ per }) => {
            const { select, dispatch } = window.wp.data;
            const links = (name) => select('core/blocks').hasBlockSupport(name, ['color', 'link']);
            // The block editor's own tree: in template mode the post's blocks
            // sit under core/post-content, beside the template's inert blocks.
            const be = select('core/block-editor');
            const ids = be.getClientIdsWithDescendants();
            const content = ids.find((id) => be.getBlockName(id) === 'core/post-content');
            const all = ids.filter((id) => !content || be.getBlockParents(id).includes(content)).map((id) => be.getBlock(id));
            const chosen = ['core/heading', 'core/paragraph', 'core/button', 'core/group'].flatMap((name) => all.filter((b) => b.name === name).slice(0, per));
            return chosen.map((b, i) => {
              const color = `#0b1c${(16 + i).toString(16)}`;
              const style = b.attributes.style || {};
              // As the inspector does: a custom value replaces the block's preset.
              const elements = links(b.name) ? { elements: { ...style.elements, link: { ...style.elements?.link, color: { ...style.elements?.link?.color, text: color } } } } : {};
              dispatch('core/block-editor').updateBlockAttributes(b.clientId, { textColor: undefined, fontSize: undefined, style: { ...style, ...elements, color: { ...style.color, text: color }, typography: { ...style.typography, fontSize: '37px' }, spacing: { ...style.spacing, padding: { ...style.spacing?.padding, top: '23px' } } } });
              return { name: b.name, className: b.attributes.className || '', color, rgb: `rgb(11, 28, ${16 + i})` };
            });
          }, { per: BLOCK_CONTROL_PROBES });
          if (!picked.length) return;
          await page.evaluate(async () => { await window.wp.data.dispatch('core/editor').savePost(); });
          const front = await browser.newPage({ viewport: { width: 1440, height: 900 } });
          try {
            await front.goto(url);
            const failing = await front.evaluate((picked) => picked.map((p) => {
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
                if (!t.textContent.trim() || !host.getClientRects().length) continue;
                let own = false;
                for (let n = host; n && n !== el; n = n.parentElement) if (owned(n)) { own = true; break; }
                if (!own && rgb(getComputedStyle(host).color) !== p.rgb) { missing.push(`text color ${getComputedStyle(host).color} on <${host.tagName.toLowerCase()} class="${host.className}">`); break; }
              }
              return missing.length ? { ...p, missing } : null;
            }).filter(Boolean), picked);
            if (failing.length) throw Object.assign(new Error(`${failing.length} of ${picked.length} blocks ignore their own style controls`), { evidence: { count: failing.length, probed: picked.length, failing: failing.map(({ name, className, missing }) => ({ name, className, missing })) } });
          } finally { await front.close(); }
        });
      } finally {
        const file = `${site}/.import-loop-restore-${ID}.html`;
        const { writeFileSync, unlinkSync } = await import('node:fs');
        writeFileSync(file, original);
        try { wp('post', 'update', String(ID), file); } finally { unlinkSync(file); }
      }
      return { id: ID, route, blocks, duplicates, templateBlocks };
    };
    let next = 0;
    const tab = async () => {
      const own = await context.newPage();
      own.setDefaultTimeout(10_000);
      try { while (next < todo.length) { const at = next++; result[at] = await checkPage(own, todo[at]); } } finally { await own.close(); }
    };
    await Promise.all(Array.from({ length: Math.min(todo.length, Number(process.env.IMPORT_LOOP_EDITOR_TABS) || 4) }, tab));
    try { await themeChecks(page, wpUrl, result.map((p) => p.route), report, captureRoot, site, sourceRoutes); }
    catch (error) { report({ stage: 'theme', check: 'theme_checks', measured: false, subject: 'site_editor', evidence: String(error.message || error) }); }
    return result;
  } finally {
    await browser.close();
  }
}
