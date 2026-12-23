import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import test from 'node:test';
import { chromium } from 'playwright';

// Render two provider blocks through the runtime's own filters and return the
// inline scripts it puts before each provider script.
const inline = (names) => JSON.parse(execFileSync('php', ['-r', `
  define('ABSPATH', getcwd() . '/');
  $GLOBALS['inline'] = array();
  $GLOBALS['filters'] = array();
  function add_filter($hook, $callback) { $GLOBALS['filters'][$hook][] = $callback; }
  function add_action($hook, $callback) {}
  function wp_json_encode($value) { return json_encode($value); }
  function wp_add_inline_script($handle, $script, $position) { $GLOBALS['inline'][] = array($handle, $script, $position); }
  require 'includes/integrations/woocommerce/class-static-site-importer-product-grid-runtime.php';
  Static_Site_Importer_Product_Grid_Runtime::register();
  foreach (json_decode($argv[1], true) as $name) {
    foreach ($GLOBALS['filters']['render_block_' . $name] ?? array() as $filter) $filter('<div></div>', array('blockName' => $name));
  }
  echo json_encode($GLOBALS['inline']);
`, JSON.stringify(names)], { encoding: 'utf8' }));

test('a page with one cart keeps the provider block untouched', () => {
  assert.deepEqual(inline(['woocommerce/cart', 'woocommerce/checkout']), []);
});

for (const view of ['cart', 'checkout']) {
  test(`the displayed device document holds the live ${view}`, async () => {
    const [[handle, script, position] = [], ...rest] = inline(Array(3).fill(`woocommerce/${view}`));
    assert.deepEqual([handle, position, rest.length], [`wc-${view}-block-frontend`, 'before', 0]);
    const block = (label) => `<div class="wp-block-woocommerce-${view} is-loading" style="min-height:700px">${label}</div>`;
    // WooCommerce mounts the first match on the page and no other.
    const provider = `const root = document.querySelector('.wp-block-woocommerce-${view}'); root.classList.remove('is-loading'); root.style.minHeight = ''; root.innerHTML = '<input>';`;
    const browser = await chromium.launch();
    try {
      for (const start of [390, 1440]) {
        const page = await browser.newPage({ viewport: { width: start, height: 800 } });
        await page.setContent(`<!doctype html><style>.phone{display:none}@media(max-width:767px){.wide{display:none}.phone{display:block}}</style>
          <div class="wide">${block('wide')}</div><div class="phone">${block('phone')}</div>
          <script>${script}</script><script>${provider}</script>`);
        const state = () => page.evaluate((selector) => {
          const views = [...document.querySelectorAll(selector)];
          return { views: views.length, loading: document.querySelectorAll('.is-loading').length, inside: views[0].closest('.wide,.phone').className, shown: views[0].getClientRects().length > 0, value: views[0].querySelector('input')?.value };
        }, `.wp-block-woocommerce-${view}`);
        const own = start < 768 ? 'phone' : 'wide';
        const other = start < 768 ? 'wide' : 'phone';
        assert.deepEqual(await state(), { views: 1, loading: 0, inside: own, shown: true, value: '' }, `at ${start}`);
        await page.fill('input', 'typed');
        for (const [width, inside] of [[start < 768 ? 1440 : 390, other], [start, own]]) {
          await page.setViewportSize({ width, height: 800 });
          await page.waitForFunction((name) => document.querySelector('input').closest(`.${name}`), inside);
          assert.deepEqual(await state(), { views: 1, loading: 0, inside, shown: true, value: 'typed' }, `from ${start} to ${width}`);
        }
        await page.close();
      }
    } finally {
      await browser.close();
    }
  });
}
