// The editor stage measures each page on its own (editor.mjs): a page whose
// checks throw is one unmeasured page, not a crash that closes the browser
// under the other tabs; a template part the theme does not ship is not a
// crash; and on a WooCommerce page the probes act only on the page's own
// blocks.
import test from 'node:test';
import assert from 'node:assert/strict';
import { checkPagesInTabs, EDIT_TEXT_PROBES, notApplicableProbes, templateDocumentBlocks, TEXT_PROBES } from '../editor.mjs';

const tick = () => new Promise((resolve) => setTimeout(resolve, 5));

test('editor load errors do not disrupt other tabs or change result order', async (t) => {
  const timeout = 'page.waitForFunction: Timeout 120000ms exceeded';
  const other = 'Navigation HTTP 500';
  for (const { name, errors, expectedReport } of [
    { name: 'load timeout then success', errors: [timeout, null], expectedReport: [] },
    { name: 'load timeout twice', errors: [timeout, timeout], expectedReport: [{ error: timeout, triedTwice: true }] },
    { name: 'another error', errors: [other], expectedReport: [{ error: other, triedTwice: false }] },
  ]) await t.test(name, async () => {
    const opened = [];
    const open = async () => {
      const tab = { closed: false, close: async () => { tab.closed = true; } };
      opened.push(tab);
      return tab;
    };
    const todo = ['/a/', '/cart/', '/b/', '/c/'].map((route) => ({ route }));
    const failed = [];
    const completed = [];
    let firstTab;
    let attempts = 0;
    const result = await checkPagesInTabs(todo, 2, open, async (tab, { route }) => {
      await tick();
      assert.equal(tab.closed, false, `${route} ran in a closed tab`);
      if (route === '/cart/') {
        if (attempts) {
          assert.deepEqual(completed.toSorted(), ['/a/', '/b/', '/c/']);
          assert.deepEqual(failed, [], 'nothing was reported on the first timeout');
          assert.equal(tab, opened.at(-1));
          assert.ok(opened.slice(0, -1).every((prior) => prior.closed), 'retry runs alone in a fresh tab');
        } else firstTab = tab;
        const message = errors[attempts++];
        if (message) throw Object.assign(new Error(message), { loadingEditor: true });
      }
      completed.push(route);
      return { route };
    }, (item, error, retry) => {
      if (!retry) assert.equal(firstTab.closed, false, 'a non-timeout is reported immediately');
      failed.push({ route: item.route, error: error.message, triedTwice: Boolean(retry?.wholePage) });
    });
    assert.equal(attempts, errors.length);
    assert.deepEqual(result.map((page) => page.route), expectedReport.length ? ['/a/', '/b/', '/c/'] : ['/a/', '/cart/', '/b/', '/c/']);
    assert.deepEqual(failed, expectedReport.map((report) => ({ route: '/cart/', ...report })));
    assert.equal(opened.length, 2 + attempts, 'the failing tab is replaced, and any retry uses a fresh tab');
    assert.ok(opened.every((tab) => tab.closed), 'every tab is closed');
  });
});

// Blocks as editor.mjs lists them: `parent` is the index of the parent block.
const blocks = (...list) => list.map(([name, parent = -1]) => ({ name, valid: true, parent }));

test('WooCommerce pages with only WooCommerce content skip the text probes, with their role', () => {
  const checkout = blocks(['woocommerce/checkout'], ['woocommerce/checkout-fields-block', 0], ['woocommerce/checkout-totals-block', 0]);
  assert.deepEqual(notApplicableProbes('checkout', checkout), { checks: TEXT_PROBES, reason: { woocommerce_page: 'checkout' } });
  assert.deepEqual(notApplicableProbes('myaccount', blocks(['core/shortcode'])), { checks: TEXT_PROBES, reason: { woocommerce_page: 'myaccount' } });
  assert.deepEqual(notApplicableProbes('shop', []), { checks: TEXT_PROBES, reason: { woocommerce_page: 'shop' } });
  // The empty-cart heading belongs to WooCommerce's cart block, which renders it only for an empty cart.
  const cart = blocks(['woocommerce/cart'], ['woocommerce/empty-cart-block', 0], ['core/heading', 1]);
  assert.deepEqual(notApplicableProbes('cart', cart), { checks: TEXT_PROBES, reason: { woocommerce_page: 'cart' } });
});

test('a WooCommerce page with its own text, and every other page, keep the text probes', () => {
  assert.equal(notApplicableProbes('cart', blocks(['core/paragraph'], ['woocommerce/cart'])), null);
  assert.equal(notApplicableProbes('shop', blocks(['core/group'], ['core/heading', 0])), null);
  // A page with no editable text that WooCommerce does not serve still fails the probes.
  assert.equal(notApplicableProbes(undefined, []), null);
  assert.equal(notApplicableProbes(undefined, blocks(['core/shortcode'])), null);
});

// An image gallery under a header template part: the saved content holds
// three images and no text, so there is nothing to select or save.
const gallery = '<!-- wp:template-part {"slug":"header","area":"header"} /--><!-- wp:group --><div class="wp-block-group"><!-- wp:image {"id":4} --><figure class="wp-block-image"><img src="/a.webp" alt=""/></figure><!-- /wp:image --><!-- wp:image {"id":5} --><figure class="wp-block-image"><img src="/b.webp" alt=""/></figure><!-- /wp:image --></div><!-- /wp:group -->';
const galleryBlocks = blocks(['core/template-part'], ['core/group'], ['core/image', 1], ['core/image', 1]);

test('a page whose saved content holds no text skips only the probes that edit text', () => {
  assert.deepEqual(notApplicableProbes(undefined, galleryBlocks, gallery), { checks: EDIT_TEXT_PROBES, reason: { content_text_characters: 0 } });
  assert.deepEqual(notApplicableProbes(undefined, [], '<!-- wp:spacer --><div style="height:40px" aria-hidden="true" class="wp-block-spacer">&nbsp;</div><!-- /wp:spacer -->').checks, EDIT_TEXT_PROBES);
  assert.ok(!EDIT_TEXT_PROBES.includes('editor_canvas_parity'), 'the canvas still has blocks to compare');
});

test('text anywhere in the saved content keeps the text probes, even outside a paragraph or heading', () => {
  // Text the engine left in a non-text block is a defect the probes must report.
  assert.equal(notApplicableProbes(undefined, blocks(['core/html']), '<!-- wp:html --><div class="caption">Our work</div><!-- /wp:html -->'), null);
  assert.equal(notApplicableProbes(undefined, blocks(['core/shortcode']), '<!-- wp:shortcode -->[gallery]<!-- /wp:shortcode -->'), null);
  assert.equal(notApplicableProbes(undefined, blocks(['core/paragraph']), '<!-- wp:paragraph --><p></p><!-- /wp:paragraph -->'), null);
});

// templateDocumentBlocks runs in the editor; stub the parts of wp.data it reads.
async function withEditor(records, run) {
  const parse = (content) => JSON.parse(content || '[]');
  globalThis.window = {
    wp: {
      blocks: { parse },
      data: {
        select: () => ({ getCurrentTemplateId: () => 'theme//page-cart' }),
        resolveSelect: () => ({
          getCurrentTheme: async () => ({ stylesheet: 'theme' }),
          getEntityRecord: async (kind, type, id) => {
            const record = records[id];
            if (record instanceof Error || (record && 'status' in record && !('content' in record))) throw record;
            return record ?? null;
          },
        }),
      },
    },
  };
  try { return await run(); } finally { delete globalThis.window; }
}
const part = (slug) => ({ name: 'core/template-part', isValid: true, attributes: { slug }, innerBlocks: [] });

test('a template part the theme does not ship (404) is skipped; the template is still walked', async () => {
  // WooCommerce's page-cart.html names the theme's header and footer.
  const template = { slug: 'page-cart', content: { raw: JSON.stringify([part('header'), { name: 'core/post-content', isValid: true, innerBlocks: [] }, part('footer')]) } };
  const found = await withEditor({
    'theme//page-cart': template,
    // core-data rejects with the fetch Response.
    'theme//header': { status: 404, url: '/wp-json/wp/v2/template-parts/theme//header' },
    'theme//footer': { slug: 'footer', content: { raw: JSON.stringify([{ name: 'core/paragraph', isValid: false, innerBlocks: [] }]) } },
  }, templateDocumentBlocks);
  assert.deepEqual(found, [
    { document: 'templates/page-cart.html', name: 'core/template-part', valid: true },
    { document: 'templates/page-cart.html', name: 'core/post-content', valid: true },
    { document: 'templates/page-cart.html', name: 'core/template-part', valid: true },
    { document: 'parts/footer.html', name: 'core/paragraph', valid: false },
  ]);
});

test('any other failure to load a template document names the document and status', async () => {
  const template = { slug: 'page', content: { raw: JSON.stringify([part('header')]) } };
  await assert.rejects(
    withEditor({ 'theme//page-cart': template, 'theme//header': { status: 500 } }, templateDocumentBlocks),
    { message: 'wp_template_part theme//header: HTTP 500' },
  );
});
