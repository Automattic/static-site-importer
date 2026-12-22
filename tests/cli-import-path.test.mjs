import test from 'node:test';
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { cp, mkdtemp, readFile, rm, symlink } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { resolve, join } from 'node:path';
import { provisionWordPress } from '../lib/disposable-wordpress.mjs';

// `wp static-site-importer import <path>` is the host contract: the host passes
// a source path and host facts, and SSI classifies the source and applies its
// own defaults (block theme, default content removed).
const fixtures = resolve('tests/fixtures/cli-import-path');
const cases = [
  // A Data Liberation capture root: only the receipt, its websiteRoot and its
  // declared reports are read; the receipt's title names the site.
  { label: 'capture root', source: 'capture', slug: 'harbor-lantern', title: 'Harbor Lantern Co.', pages: ['About', 'Lanterns for every harbor'] },
  // A capture whose receipt title is a social title ("Brand · Place"): the
  // segment the entry document title repeats is the brand, and the rest of the
  // document title is the tagline.
  { label: 'capture social title', source: 'social-title-capture', slug: 'cafe-lumen', title: 'Café Lumen', tagline: 'Rooms by the lake', pages: ['Home'] },
  // A capture whose receipt title only repeats the entry document title: it is
  // no separate evidence, so the document names the brand and the tagline. The
  // zipped capture root resolves the same way.
  { label: 'capture document title', source: 'same-title-capture', slug: 'juniper-vale', title: 'Juniper & Vale', tagline: 'Garden design', pages: ['Home'] },
  { label: 'zipped capture document title', source: 'same-title-capture.zip', slug: 'juniper-vale', title: 'Juniper & Vale', tagline: 'Garden design', pages: ['Home'] },
  // A site-artifact directory: the artifact's site_title names the site and its
  // own theme_materialization (classic) is not honored.
  { label: 'artifact.json', source: 'artifact', slug: 'copperleaf', title: 'Copperleaf Bakery', pages: ['Fresh bread daily'] },
  // A zip archive: no host or artifact title, so SSI derives it from the document.
  { label: 'zip', source: 'site.zip', slug: 'northwind', title: 'Northwind Studio', pages: ['Home'] },
];

test('import <path> classifies each source and imports it with SSI defaults', async () => {
  const workDir = await mkdtemp(join(tmpdir(), 'ssi-import-path-'));
  let runtime;
  try {
    await cp(fixtures, join(workDir, 'sources'), { recursive: true });
    execFileSync('zip', ['-qr', '../same-title-capture.zip', '.'], { cwd: join(workDir, 'sources/same-title-capture') });
    for (const [index, row] of cases.entries()) {
      runtime = await provisionWordPress({ workDir: join(workDir, `runtime-${index}`) });
      await symlink(resolve('.'), join(runtime.wpDir, 'wp-content/plugins/static-site-importer'));
      runtime.wpRun(['plugin', 'activate', 'static-site-importer']);
      const receiptPath = join(workDir, `receipt-${index}.json`);
      const stdout = runtime.wpRun(['static-site-importer', 'import', join(workDir, 'sources', row.source), `--slug=${row.slug}`, `--receipt=${receiptPath}`]).stdout.trim();
      const receipt = JSON.parse(stdout.split('\n').at(-1));
      assert.equal(receipt.schema, 'static-site-importer/import-cli-receipt/v1', row.label);
      assert.equal(receipt.status, 'completed', `${row.label}: ${JSON.stringify(receipt).slice(0, 800)}`);
      assert.deepEqual(JSON.parse(await readFile(receiptPath, 'utf8')), receipt, `${row.label}: --receipt writes the stdout receipt`);
      const site = JSON.parse(runtime.wpRun(['eval', `
        $pages = get_posts( array( 'post_type' => 'page', 'post_status' => 'publish', 'numberposts' => -1, 'orderby' => 'title', 'order' => 'ASC' ) );
        echo wp_json_encode( array(
          'title'       => html_entity_decode( get_option( 'blogname' ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
          'tagline'     => html_entity_decode( get_option( 'blogdescription' ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
          'stylesheet'  => get_stylesheet(),
          'block_theme' => wp_is_block_theme(),
          'hello_world' => null !== get_page_by_path( 'hello-world', OBJECT, 'post' ),
          'sample_page' => null !== get_page_by_path( 'sample-page' ),
          'pages'       => wp_list_pluck( $pages, 'post_title' ),
        ) );
      `]).stdout.trim());
      assert.equal(site.title, row.title, `${row.label}: derived site title`);
      if (row.tagline) assert.equal(site.tagline, row.tagline, `${row.label}: derived tagline`);
      assert.equal(site.stylesheet, row.slug, `${row.label}: generated theme is activated by default`);
      assert.equal(site.block_theme, true, `${row.label}: block theme`);
      assert.equal(site.hello_world, false, `${row.label}: default post removed`);
      assert.equal(site.sample_page, false, `${row.label}: default page removed`);
      assert.deepEqual(site.pages, row.pages, `${row.label}: imported pages`);
      await runtime.close();
      runtime = null;
    }
  } finally {
    await runtime?.close();
    await rm(workDir, { recursive: true, force: true });
  }
});
