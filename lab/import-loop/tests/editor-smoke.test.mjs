// End-to-end smoke test for the editor checks themselves (editor.mjs): a
// disposable Studio site, created and served as every loop site is
// (studio.sh), with a block theme whose header and
// footer are shared template parts. A known-good page must pass every
// `editor_*` check; a deliberately broken page must fail the checks that
// cover its defects. A Gutenberg change that breaks a check (an accessible
// name, a dialog, load timing) then fails here instead of filing a false
// blocker against every imported site.
//
// Skips only when the loop's Studio CLI (studio.sh: tools.sh's install or
// IMPORT_LOOP_STUDIO) is missing. A broken install or browser fails the test.
// IMPORT_LOOP_EDITOR_SMOKE=require turns a skip into a failure (CI).
import test from 'node:test';
import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import zlib from 'node:zlib';
import { chromium } from 'playwright';
import { editorPages } from '../editor.mjs';
import { templateInvalidBlockFindings } from '../checks.mjs';
import { wordpressRunner } from '../wordpress.mjs';

const studio = path.resolve(new URL('../studio.sh', import.meta.url).pathname);
const REQUIRED = process.env.IMPORT_LOOP_EDITOR_SMOKE === 'require';

const studioRun = (...argv) => spawnSync(studio, argv, { encoding: 'utf8', timeout: 10 * 60_000 });
const lastLine = (run) => (run.stderr || run.stdout || run.error?.message || '').trim().split('\n').pop();

// Return a skip reason only for a missing CLI; otherwise start the site.
async function unavailable(site) {
  const version = studioRun('--version');
  if (version.status === 127 && lastLine(version).startsWith('studio_missing:')) return lastLine(version);
  assert.equal(version.status, 0, `Studio CLI failed: ${lastLine(version)}`);
  await (await chromium.launch()).close();
  const create = studioRun('site', 'create', '--path', site, '--skip-browser', '--skip-log-details');
  assert.equal(create.status, 0, `Studio could not create a site: ${lastLine(create)}`);
  return null;
}

// A solid-color RGB PNG: two distinct Media Library attachments, so Replace
// has an unselected one to choose.
function png(file, [r, g, b], size = 64) {
  const chunk = (type, data) => {
    const body = Buffer.concat([Buffer.from(type, 'ascii'), data]);
    const out = Buffer.alloc(body.length + 8);
    out.writeUInt32BE(data.length, 0);
    body.copy(out, 4);
    out.writeUInt32BE(zlib.crc32(body), body.length + 4);
    return out;
  };
  const header = Buffer.alloc(13);
  header.writeUInt32BE(size, 0); header.writeUInt32BE(size, 4);
  header[8] = 8; header[9] = 2;
  const row = Buffer.concat([Buffer.from([0]), Buffer.from(Array.from({ length: size }, () => [r, g, b]).flat())]);
  fs.writeFileSync(file, Buffer.concat([
    Buffer.from([0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a]),
    chunk('IHDR', header), chunk('IDAT', zlib.deflateSync(Buffer.concat(Array(size).fill(row)))), chunk('IEND', Buffer.alloc(0)),
  ]));
}

// Its grouped paragraph holds a link the site's global link colour paints, as
// an import's `a{color:…}` projects to theme.json: the blocks around it own
// that link through their native link colour control, not their text colour.
// The page opens as many imports do, with content its owner cannot see: a
// "top of page" anchor paragraph and a mobile-only image inside a group the
// site's CSS hides (display:none, as an import reproduces the source), and a
// stacked slideshow whose inactive slide is transparent (opacity:0) under the
// active one, and an off-screen measuring copy of the navigation
// (left:-9999px; the editor drops a source's inert) whose text Playwright
// calls visible, and a text box drawn twice as a source can draw it (Canva):
// a transparent, unselectable layer holding a blank spacer and a copy of the
// text, under the visible copy, which takes the click. Its text fill is
// transparent (its colour stays the group's, so the group's own text colour
// control still reaches every run).
// The checks probe what the owner sees, so these must not fail them.
// After the twin, its first paragraph holds only an inline logo image, as an import
// keeps an inline SVG logo: the site's CSS makes the paragraph inline and the
// image a block. The block editor (WordPress 7.2) then loses text typed by
// script into the heading after it; the saved-text probe edits as a person does.
// It ends with a template part placed in its content, as an import places a
// shared header or footer: the part's heading and button belong to the part,
// which saving the page does not save, so the style probe must not pick them.
const goodPage = (image, hidden) => `<!-- wp:group {"className":"smoke-hidden","layout":{"type":"constrained"}} -->
<div class="wp-block-group smoke-hidden"><!-- wp:paragraph -->
<p>Hidden top of page anchor text.</p>
<!-- /wp:paragraph -->

<!-- wp:image {"id":${hidden.id},"sizeSlug":"full","linkDestination":"none"} -->
<figure class="wp-block-image size-full"><img src="${hidden.url}" alt="Hidden image" class="wp-image-${hidden.id}"/></figure>
<!-- /wp:image --></div>
<!-- /wp:group -->

<!-- wp:group {"className":"smoke-twin","layout":{"type":"default"}} -->
<div class="wp-block-group smoke-twin"><!-- wp:group {"className":"smoke-twin-under","layout":{"type":"default"}} -->
<div class="wp-block-group smoke-twin-under"><!-- wp:paragraph -->
<p>&nbsp;</p>
<!-- /wp:paragraph -->

<!-- wp:paragraph -->
<p>Experience drawn twice by the source</p>
<!-- /wp:paragraph --></div>
<!-- /wp:group -->

<!-- wp:group {"className":"smoke-twin-over","layout":{"type":"default"}} -->
<div class="wp-block-group smoke-twin-over"><!-- wp:paragraph -->
<p>Experience drawn twice by the source</p>
<!-- /wp:paragraph --></div>
<!-- /wp:group --></div>
<!-- /wp:group -->

<!-- wp:paragraph {"className":"smoke-logo"} -->
<p class="smoke-logo"><img src="${image.url}" alt="" class="smoke-logo-image"/></p>
<!-- /wp:paragraph -->

<!-- wp:group {"className":"smoke-offscreen","layout":{"type":"default"}} -->
<div class="wp-block-group smoke-offscreen"><!-- wp:paragraph -->
<p>Off-screen measuring copy of a navigation item.</p>
<!-- /wp:paragraph --></div>
<!-- /wp:group -->

<!-- wp:heading -->
<h2 class="wp-block-heading">Editor smoke heading</h2>
<!-- /wp:heading -->

<!-- wp:paragraph -->
<p>Editor smoke paragraph that an editor can change.</p>
<!-- /wp:paragraph -->

<!-- wp:buttons -->
<div class="wp-block-buttons"><!-- wp:button -->
<div class="wp-block-button"><a class="wp-block-button__link wp-element-button" href="#smoke">Smoke button</a></div>
<!-- /wp:button --></div>
<!-- /wp:buttons -->

<!-- wp:group {"style":{"color":{"background":"#f4f1ea","text":"#1d1d1f"},"spacing":{"padding":{"top":"20px","bottom":"20px"}}},"layout":{"type":"constrained"}} -->
<div class="wp-block-group has-text-color has-background" style="color:#1d1d1f;background-color:#f4f1ea;padding-top:20px;padding-bottom:20px"><!-- wp:paragraph -->
<p>Grouped paragraph with set style controls and <a href="#smoke">a link</a>.</p>
<!-- /wp:paragraph --></div>
<!-- /wp:group -->

<!-- wp:image {"id":${image.id},"sizeSlug":"full","linkDestination":"none"} -->
<figure class="wp-block-image size-full"><img src="${image.url}" alt="Smoke image" class="wp-image-${image.id}"/></figure>
<!-- /wp:image -->

<!-- wp:group {"className":"smoke-stack","layout":{"type":"default"}} -->
<div class="wp-block-group smoke-stack"><!-- wp:group {"className":"smoke-slide smoke-slide-inactive","layout":{"type":"default"}} -->
<div class="wp-block-group smoke-slide smoke-slide-inactive"><!-- wp:image {"id":${hidden.id},"sizeSlug":"full","linkDestination":"none"} -->
<figure class="wp-block-image size-full"><img src="${hidden.url}" alt="Inactive slide image" class="wp-image-${hidden.id}"/></figure>
<!-- /wp:image --></div>
<!-- /wp:group -->

<!-- wp:group {"className":"smoke-slide","layout":{"type":"default"}} -->
<div class="wp-block-group smoke-slide"><!-- wp:image {"id":${image.id},"sizeSlug":"full","linkDestination":"none"} -->
<figure class="wp-block-image size-full"><img src="${image.url}" alt="Active slide image" class="wp-image-${image.id}"/></figure>
<!-- /wp:image --></div>
<!-- /wp:group --></div>
<!-- /wp:group -->

<!-- wp:template-part {"slug":"smoke-panel","tagName":"div"} /-->
`;

// Two defects an import can carry: the page's only text is raw HTML (a
// core/html block), so no heading or paragraph is editable and no edit can be
// saved; and page CSS outranks a group's own padding control.
const brokenPage = `<!-- wp:html -->
<style>.smoke-pinned{padding-top:0 !important}</style>
<div class="smoke-raw"><p>Raw HTML text an editor cannot edit as a block.</p></div>
<!-- /wp:html -->

<!-- wp:group {"className":"smoke-pinned","layout":{"type":"constrained"}} -->
<div class="wp-block-group smoke-pinned"><!-- wp:separator -->
<hr class="wp-block-separator has-alpha-channel-opacity"/>
<!-- /wp:separator --></div>
<!-- /wp:group -->
`;

test('editor checks pass a known-good page and catch a broken one', { timeout: 15 * 60_000 }, async (t) => {
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'ssi-editor-smoke-'));
  const site = path.join(root, 'site');
  t.after(() => {
    studioRun('site', 'delete', '--path', site, '--no-files');
    fs.rmSync(root, { recursive: true, force: true });
  });
  const reason = await unavailable(site);
  if (reason) {
    if (REQUIRED) assert.fail(`IMPORT_LOOP_EDITOR_SMOKE=require, but ${reason}`);
    t.skip(reason);
    return;
  }

  const wpCli = `${studio} wp`;
  const wp = wordpressRunner(site, wpCli);
  const url = JSON.parse(studioRun('site', 'status', '--path', site, '--format', 'json').stdout.replace(/^[^{]*/, '')).siteUrl.replace(/\/$/, '');
  // As gates/reimport.sh leaves a loop site.
  wp('rewrite', 'structure', '/%postname%/');
  wp('config', 'set', 'AUTOMATIC_UPDATER_DISABLED', 'true', '--raw');

  // The active block theme, or the first installed one, with shared header and footer parts.
  const theme = wp('eval', `$fit = fn ( $t ) => $t->is_block_theme() && is_file( $t->get_stylesheet_directory() . '/parts/header.html' ) && is_file( $t->get_stylesheet_directory() . '/parts/footer.html' );
$active = wp_get_theme();
if ( $fit( $active ) ) { echo $active->get_stylesheet(); return; }
foreach ( wp_get_themes() as $slug => $candidate ) { if ( $fit( $candidate ) ) { switch_theme( $slug ); echo $slug; return; } }`);
  assert.ok(theme, 'the Studio site ships a block theme with header and footer template parts');

  // Only this test's pages: editorPages checks every published page.
  const existing = wp('post', 'list', '--post_type=page,post', '--post_status=any', '--format=ids');
  if (existing) wp('post', 'delete', ...existing.split(/\s+/), '--force');
  const images = [[38, 92, 160], [196, 84, 52]].map((rgb, i) => {
    const file = path.join(root, `smoke-${i + 1}.png`);
    png(file, rgb);
    const imported = wp('media', 'import', file, '--porcelain');
    const id = Number(imported);
    assert.ok(Number.isInteger(id) && id > 0, `media import printed an attachment id: ${JSON.stringify(imported)}`);
    return { id, url: wp('eval', `echo wp_get_attachment_url( ${id} );`) };
  });
  // Created as the administrator, as an import is: the broken page's <style> needs unfiltered_html.
  const admin = wp('user', 'list', '--role=administrator', '--field=user_login').split('\n')[0];
  const create = (slug, content) => {
    const file = path.join(root, `${slug}.html`);
    fs.writeFileSync(file, content);
    wp('post', 'create', file, '--post_type=page', '--post_status=publish', `--post_title=${slug}`, `--post_name=${slug}`, `--user=${admin}`, '--porcelain');
    return `/${slug}/`;
  };
  // Site CSS that hides the good page's leading group, stacks its slides and
  // its text twins, and lays out its logo paragraph, in the editor canvas and on the front end,
  // and a global link colour. Saved
  // as the administrator: global styles keep custom CSS only for a user who can edit CSS.
  wp('eval', `$theme = wp_get_theme();
$post = WP_Theme_JSON_Resolver::get_user_data_from_wp_global_styles( $theme, true );
wp_update_post( array( 'ID' => $post['ID'], 'post_content' => wp_json_encode( array( 'version' => WP_Theme_JSON::LATEST_SCHEMA, 'isGlobalStylesUserThemeJSON' => true, 'styles' => array( 'css' => '.smoke-hidden{display:none}.smoke-offscreen{position:absolute;top:0;left:-9999px}.smoke-stack{position:relative;height:200px}.smoke-stack>.wp-block-group.smoke-slide{position:absolute;inset:0;margin:0}.smoke-slide img{width:100%;height:200px}.smoke-slide-inactive{opacity:0}.smoke-twin{position:relative;height:120px}.smoke-twin>.wp-block-group{position:absolute;inset:0;margin:0}.smoke-twin-under p{-webkit-text-fill-color:rgba(0,0,0,0);user-select:none}.smoke-logo{display:inline;line-height:0}.smoke-logo img{display:block;width:44px;height:48px}', 'elements' => array( 'link' => array( 'color' => array( 'text' => '#165525' ) ) ) ) ) ) ) );`, `--user=${admin}`);
  // The template part the good page places in its content (wp_template_part, as an import saves one).
  wp('eval', `$id = wp_insert_post( array( 'post_type' => 'wp_template_part', 'post_status' => 'publish', 'post_name' => 'smoke-panel', 'post_title' => 'Smoke panel', 'post_content' => '<!-- wp:group {"layout":{"type":"constrained"}} --><div class="wp-block-group"><!-- wp:heading --><h2 class="wp-block-heading">Part heading</h2><!-- /wp:heading --><!-- wp:paragraph --><p>Part paragraph.</p><!-- /wp:paragraph --><!-- wp:buttons --><div class="wp-block-buttons"><!-- wp:button --><div class="wp-block-button"><a class="wp-block-button__link wp-element-button" href="#part">Part button</a></div><!-- /wp:button --></div><!-- /wp:buttons --></div><!-- /wp:group -->' ) );
wp_set_object_terms( $id, get_stylesheet(), 'wp_theme' );
wp_set_object_terms( $id, 'uncategorized', 'wp_template_part_area' );`, `--user=${admin}`);
  const good = create('editor-smoke-good', goodPage(images[0], images[1]));
  t.diagnostic(`WordPress ${wp('core', 'version')} at ${url}, theme ${theme}`);

  const run = async (cells) => {
    const findings = [];
    const pages = await editorPages(url, site, wpCli, (finding) => findings.push(finding), cells);
    const editor = findings.filter((f) => f.check.startsWith('editor_'));
    for (const f of findings) t.diagnostic(`finding ${f.check} ${f.route ?? ''} ${JSON.stringify(f.evidence).slice(0, 600)}`);
    return { pages, editor };
  };

  await t.test('a known-good page has zero editor findings', async () => {
    const { pages, editor } = await run();
    assert.deepEqual(pages.map((p) => p.route), [good]);
    const names = new Set(pages[0].blocks.map((b) => b.name));
    for (const name of ['core/heading', 'core/paragraph', 'core/button', 'core/group', 'core/image']) assert.ok(names.has(name), `the page has ${name}`);
    // checks.mjs reports each invalid block as editor_invalid_block.
    assert.deepEqual(pages[0].blocks.filter((b) => !b.valid), [], 'every block is valid');
    // The template and its parts around the page are walked too, and valid.
    assert.ok(pages[0].templateBlocks.some((b) => b.document === 'parts/header.html'), 'the header part is walked');
    assert.deepEqual(templateInvalidBlockFindings(pages), [], 'every template and template part block is valid');
    assert.deepEqual(editor, [], 'no editor_* findings on a known-good page');
    // No settings sidebar or List View left open narrows the canvas the
    // editing probes act on below the 1440 their findings report (blocks-engine #8828).
    assert.equal(pages[0].canvas_width, 1440, 'the editing probes act on the full 1440px canvas');
  });

  // The editor autosaves a post left dirty for `autosaveInterval` seconds, and
  // savePost does nothing while a save is in flight. Start the editor's own
  // autosave at each first unsaved edit, so every probe's save meets one.
  await t.test('a probe edit is saved when the editor is autosaving it', async () => {
    const plugin = path.join(site, 'wp-content/mu-plugins/smoke-autosave.php');
    fs.mkdirSync(path.dirname(plugin), { recursive: true });
    fs.writeFileSync(plugin, `<?php
add_action( 'enqueue_block_editor_assets', function () {
	wp_add_inline_script( 'wp-editor', "( () => { let was = false; wp.data.subscribe( () => { const editor = wp.data.select( 'core/editor' ); const dirty = Boolean( editor.getCurrentPostId() ) && editor.isEditedPostDirty(); const start = dirty && ! was && ! editor.isSavingPost(); was = dirty; if ( start ) wp.data.dispatch( 'core/editor' ).autosave(); } ); } )();" );
} );
`);
    try {
      const { pages, editor } = await run([{ route: good }]);
      assert.deepEqual(pages.map((p) => p.route), [good]);
      const autosaves = wp('eval', `global $wpdb; echo (int) $wpdb->get_var( "SELECT COUNT(*) FROM $wpdb->posts WHERE post_type = 'revision' AND post_name LIKE '%-autosave-v1'" );`);
      assert.ok(Number(autosaves) > 0, 'the editor autosaved a probe edit');
      assert.deepEqual(editor, [], 'every probe edit is saved');
    } finally { fs.rmSync(plugin); }
  });

  await t.test('a broken page reports the matching editor findings', async () => {
    const broken = create('editor-smoke-broken', brokenPage);
    // The owner's header part, saved as an import saves one, with a level 3
    // heading saved as an <h2>: the template preview shows it as
    // invalid ("Attempt recovery"), though the page's own blocks are valid.
    wp('eval', `$part = get_block_template( get_stylesheet() . '//header', 'wp_template_part' );
$id = wp_insert_post( array( 'post_type' => 'wp_template_part', 'post_status' => 'publish', 'post_name' => 'header', 'post_title' => 'Header', 'post_content' => $part->content . '<!-- wp:heading {"level":3} --><h2 class="wp-block-heading">Header text</h2><!-- /wp:heading -->' ) );
wp_set_object_terms( $id, get_stylesheet(), 'wp_theme' );
wp_set_object_terms( $id, 'header', 'wp_template_part_area' );`, `--user=${admin}`);
    const { pages, editor } = await run([{ route: broken }]);
    assert.deepEqual(pages.map((p) => p.route), [broken]);
    const checks = new Set(editor.filter((f) => f.route === broken).map((f) => f.check));
    for (const check of ['editor_real_controls', 'editor_saved_text', 'editor_block_controls']) assert.ok(checks.has(check), `${check} catches the broken page (got ${[...checks].join(', ') || 'none'})`);
    assert.deepEqual(templateInvalidBlockFindings(pages).map((f) => [f.check, f.subject, f.evidence]), [['editor_invalid_block', 'core/heading', { count: 1, document: 'parts/header.html', routes: [broken] }]]);
  });
});
