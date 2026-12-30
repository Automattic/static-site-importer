import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import test from 'node:test';
import { chromium } from 'playwright';

// Bind a captured description, then print the live block as WordPress does:
// the plain catalog text becomes paragraphs inside the post-content wrapper.
const live = (source, description) => JSON.parse(execFileSync('php', ['-r', `
  $core = require 'tests/fixtures/wordpress-core-root.php';
  define('ABSPATH', $core . '/');
  define('WPINC', 'wp-includes');
  require ABSPATH . 'wp-includes/plugin.php';
  require ABSPATH . 'wp-includes/functions.php';
  require ABSPATH . 'wp-includes/formatting.php';
  require 'tests/fixtures/core-html-api.php';
  require 'tests/fixtures/core-block-parser.php';
  ssi_test_require_core_block_parser($core);
  require 'includes/integrations/woocommerce/class-static-site-importer-product-field-blocks.php';
  list( , $source, $description ) = $argv;
  $block = parse_blocks(Static_Site_Importer_Product_Field_Blocks::bind_document($source, array('description' => $description)))[0];
  echo json_encode(array(
    'name' => $block['blockName'],
    'html' => '<div class="entry-content ' . ($block['attrs']['className'] ?? '') . ' wp-block-post-content">' . wpautop($description) . '</div>',
    'order' => Static_Site_Importer_Product_Grid_Runtime::LAYER_ORDER,
    'css'  => Static_Site_Importer_Product_Grid_Runtime::layout_css(),
  ));
`, '--', source, description], { encoding: 'utf8' }));

test('a live product description takes the space of the captured text', async () => {
  const text = 'One lamp per order.';
  const cases = {
    preformatted: [`<!-- wp:preformatted {"className":"details"} --><pre class="wp-block-preformatted details">${text}</pre><!-- /wp:preformatted -->`, `<pre class="details">${text}</pre>`],
    paragraph: [`<!-- wp:paragraph {"className":"details"} --><p class="details">${text}</p><!-- /wp:paragraph -->`, `<p class="details">${text}</p>`],
  };
  const styles = {
    'no margin': '.details{margin:0}',
    'no margin, line breaks kept': '.details{margin:0;white-space:pre-wrap}',
    'one line': '.details{margin:0;white-space:nowrap;width:40px}',
    'own margin': '.details{margin:10px 0 30px}',
    'own margin in a layer': '@layer utilities{.details{margin:10px 0 30px}}',
    'browser margin': '',
  };
  const browser = await chromium.launch();
  try {
    const page = await browser.newPage();
    for (const [kind, [block, source]] of Object.entries(cases)) {
      const copy = live(block, text);
      assert.equal(copy.name, 'core/post-content');
      for (const [style, css] of Object.entries(styles)) {
        const measure = async (html) => {
          // WordPress prints the layer order first and the runtime's rules after the theme's.
          await page.setContent(`<!doctype html><style>${copy.order}</style><style>body{font:16px/24px sans-serif}pre{font:inherit}.box{display:flow-root}${css}</style><style>${copy.css}</style><div class="box">${html}</div>`);
          return page.evaluate(() => {
            const box = document.querySelector('.box');
            const range = document.createRange();
            const walker = document.createTreeWalker(box, NodeFilter.SHOW_TEXT);
            while (walker.nextNode() && !walker.currentNode.data.trim());
            range.selectNodeContents(walker.currentNode);
            const top = box.getBoundingClientRect().top;
            return { height: box.offsetHeight, text: range.getBoundingClientRect().top - top };
          });
        };
        assert.deepEqual(await measure(copy.html), await measure(source), `${kind}, ${style}`);
      }
    }
    // Later paragraphs of a longer description stay apart.
    const longer = live(cases.paragraph[0], text);
    await page.setContent(`<!doctype html><style>${longer.css}.details{margin:0}</style>${longer.html.replace('</p>', '</p>\n<p>Second.</p>')}`);
    assert.equal(await page.evaluate(() => {
      const [first, second] = document.querySelectorAll('p');
      return second.getBoundingClientRect().top - first.getBoundingClientRect().bottom;
    }), 16);
  } finally {
    await browser.close();
  }
});
