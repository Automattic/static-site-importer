// End-to-end smoke test for the editor checks themselves (editor.mjs): a
// disposable WordPress, provisioned and served as every gate site is
// (gates/bare-wp.sh, gates/serve.sh), with a block theme whose header and
// footer are shared template parts. A known-good page must pass every
// `editor_*` check; a deliberately broken page must fail the checks that
// cover its defects. A Gutenberg change that breaks a check (an accessible
// name, a dialog, load timing) then fails here instead of filing a false
// blocker against every imported site.
//
// Skips, with the reason, when PHP with SQLite, the WordPress download or
// Chromium is unavailable. IMPORT_LOOP_EDITOR_SMOKE=require turns a skip into
// a failure (CI). IMPORT_LOOP_BARE_WP reuses an existing bare-wp.sh install;
// otherwise one is provisioned once under the OS temp directory.
import test from 'node:test';
import assert from 'node:assert/strict';
import { execFileSync, spawnSync } from 'node:child_process';
import fs from 'node:fs';
import net from 'node:net';
import os from 'node:os';
import path from 'node:path';
import zlib from 'node:zlib';
import { chromium } from 'playwright';
import { editorPages } from '../editor.mjs';
import { wordpressRunner } from '../wordpress.mjs';

const loop = path.resolve(new URL('..', import.meta.url).pathname);
const REQUIRED = process.env.IMPORT_LOOP_EDITOR_SMOKE === 'require';

// What the environment lacks to run the smoke, or null when it can.
async function unavailable(bare) {
  const php = spawnSync('php', ['-r', 'exit(extension_loaded("pdo_sqlite") ? 0 : 1);']);
  if (php.error || php.status !== 0) return 'PHP CLI with pdo_sqlite is unavailable';
  try { await (await chromium.launch()).close(); } catch (error) {
    return `Chromium cannot launch (npx playwright install chromium): ${String(error.message || error).split('\n')[0]}`;
  }
  const provision = spawnSync('bash', [path.join(loop, 'gates', 'bare-wp.sh'), bare], { encoding: 'utf8' });
  if (provision.status !== 0) {
    // A half-made install would block the next attempt's download.
    if (!fs.existsSync(path.join(bare, 'bootstrap.php'))) fs.rmSync(bare, { recursive: true, force: true });
    return `bare-wp.sh could not provision WordPress: ${(provision.stderr || provision.error?.message || '').trim().split('\n').pop()}`;
  }
  return null;
}

const freePort = () => new Promise((resolve, reject) => {
  const server = net.createServer().once('error', reject).listen(0, '127.0.0.1', () => {
    const { port } = server.address();
    server.close(() => resolve(port));
  });
});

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

// The page opens as many imports do, with content its owner cannot see: a
// "top of page" anchor paragraph and a mobile-only image inside a group the
// site's CSS hides (display:none, as an import reproduces the source). The
// checks probe what the owner sees, so these must not fail them.
const goodPage = (image, hidden) => `<!-- wp:group {"className":"smoke-hidden","layout":{"type":"constrained"}} -->
<div class="wp-block-group smoke-hidden"><!-- wp:paragraph -->
<p>Hidden top of page anchor text.</p>
<!-- /wp:paragraph -->

<!-- wp:image {"id":${hidden.id},"sizeSlug":"full","linkDestination":"none"} -->
<figure class="wp-block-image size-full"><img src="${hidden.url}" alt="Hidden image" class="wp-image-${hidden.id}"/></figure>
<!-- /wp:image --></div>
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
<p>Grouped paragraph with set style controls.</p>
<!-- /wp:paragraph --></div>
<!-- /wp:group -->

<!-- wp:image {"id":${image.id},"sizeSlug":"full","linkDestination":"none"} -->
<figure class="wp-block-image size-full"><img src="${image.url}" alt="Smoke image" class="wp-image-${image.id}"/></figure>
<!-- /wp:image -->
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
  const bare = path.resolve(process.env.IMPORT_LOOP_BARE_WP || path.join(os.tmpdir(), 'ssi-editor-smoke-bare-wp'));
  const reason = await unavailable(bare);
  if (reason) {
    if (REQUIRED) assert.fail(`IMPORT_LOOP_EDITOR_SMOKE=require, but ${reason}`);
    t.skip(reason);
    return;
  }

  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'ssi-editor-smoke-'));
  const site = path.join(root, 'site');
  const wpCli = `php ${bare}/wp-cli.phar`;
  const port = await freePort();
  const url = `http://127.0.0.1:${port}`;
  // As gates/reimport.sh makes a gate site from the bare install.
  execFileSync('cp', ['-a', bare, site]);
  const wp = wordpressRunner(site, wpCli);
  wp('option', 'update', 'home', url);
  wp('option', 'update', 'siteurl', url);
  wp('rewrite', 'structure', '/%postname%/');
  wp('config', 'set', 'AUTOMATIC_UPDATER_DISABLED', 'true', '--raw');
  t.after(() => {
    const pid = path.join(site, '.server.pid');
    if (fs.existsSync(pid)) try { process.kill(-Number(fs.readFileSync(pid, 'utf8'))); } catch {}
    fs.rmSync(root, { recursive: true, force: true });
  });

  // The active block theme, or the first installed one, with shared header and footer parts.
  const theme = wp('eval', `$fit = fn ( $t ) => $t->is_block_theme() && is_file( $t->get_stylesheet_directory() . '/parts/header.html' ) && is_file( $t->get_stylesheet_directory() . '/parts/footer.html' );
$active = wp_get_theme();
if ( $fit( $active ) ) { echo $active->get_stylesheet(); return; }
foreach ( wp_get_themes() as $slug => $candidate ) { if ( $fit( $candidate ) ) { switch_theme( $slug ); echo $slug; return; } }`);
  assert.ok(theme, 'the bare WordPress ships a block theme with header and footer template parts');

  // Only this test's pages: editorPages checks every published page.
  const existing = wp('post', 'list', '--post_type=page,post', '--post_status=any', '--format=ids');
  if (existing) wp('post', 'delete', ...existing.split(/\s+/), '--force');
  const images = [[38, 92, 160], [196, 84, 52]].map((rgb, i) => {
    const file = path.join(root, `smoke-${i + 1}.png`);
    png(file, rgb);
    const id = Number(wp('media', 'import', file, '--porcelain'));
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
  // Site CSS that hides the good page's leading group, in the editor canvas
  // and on the front end. Saved as the administrator: global styles keep
  // custom CSS only for a user who can edit CSS.
  wp('eval', `$theme = wp_get_theme();
$post = WP_Theme_JSON_Resolver::get_user_data_from_wp_global_styles( $theme, true );
wp_update_post( array( 'ID' => $post['ID'], 'post_content' => wp_json_encode( array( 'version' => WP_Theme_JSON::LATEST_SCHEMA, 'isGlobalStylesUserThemeJSON' => true, 'styles' => array( 'css' => '.smoke-hidden{display:none}' ) ) ) ) );`, `--user=${admin}`);
  const good = create('editor-smoke-good', goodPage(images[0], images[1]));
  execFileSync('bash', [path.join(loop, 'gates', 'serve.sh'), site, String(port)], { stdio: ['ignore', 'ignore', 'inherit'] });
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
    assert.deepEqual(editor, [], 'no editor_* findings on a known-good page');
  });

  await t.test('a broken page reports the matching editor findings', async () => {
    const broken = create('editor-smoke-broken', brokenPage);
    const { pages, editor } = await run([{ route: broken }]);
    assert.deepEqual(pages.map((p) => p.route), [broken]);
    const checks = new Set(editor.filter((f) => f.route === broken).map((f) => f.check));
    for (const check of ['editor_real_controls', 'editor_saved_text', 'editor_block_controls']) assert.ok(checks.has(check), `${check} catches the broken page (got ${[...checks].join(', ') || 'none'})`);
  });
});
