import test from 'node:test';
import assert from 'node:assert/strict';
import { createServer } from 'node:http';
import { commerceScorecardFindings, severityOf } from '../checks.mjs';
import { amount, pickProduct, purchaseFlow, purchaseFlowFinding, CART_LINE, CART_TOTAL } from '../commerce.mjs';

// A finding packet as the plugin's projection writes it for a failing
// catalog_parity check (tests/smoke-commerce-scorecard.php).
const packet = { type: 'commerce_scorecard_check', owner: 'static-site-importer', observed: { reason_code: 'commerce_scorecard_catalog_parity', measured: { missing_count: 2, price_mismatch_count: 1, missing: ['pulsera-sol', 'collar-luna'] } }, expected: { pass_threshold: { missing_count_max: 0, price_mismatch_count_max: 0 } } };

test('each failing commerce scorecard check in the import report is an SSI commerce finding', () => {
  const findings = commerceScorecardFindings({ finding_packets: { packets: [packet, { type: 'block_theme_scorecard_check', observed: { reason_code: 'block_theme_scorecard_navigation' } }] } });
  assert.deepEqual(findings, [{
    stage: 'commerce', check: 'commerce_scorecard_catalog_parity', owner_repo: 'static-site-importer', subject: 'catalog_parity',
    // The excess past each `<measure>_max` is the measure: 2 missing + 1 mispriced past 0.
    evidence: { measured: packet.observed.measured, pass_threshold: packet.expected.pass_threshold, measure: { value: 3, limit: 0 } },
  }]);
  assert.deepEqual(commerceScorecardFindings({}), []);
});

test('commerce scorecard findings are blockers except operator readiness', () => {
  assert.equal(severityOf('commerce_scorecard_catalog_parity'), 'blocker');
  assert.equal(severityOf('commerce_scorecard_purchase_flow'), 'blocker');
  assert.equal(severityOf('commerce_scorecard_operator_readiness'), 'advisory');
});

// SSI#3641: each not_applicable states its evidence as a structural reason
// object (flat booleans, numbers and strings), which the tools gate earns.
test('a store without WooCommerce or products has no purchase flow to measure', async () => {
  assert.deepEqual(await purchaseFlow({ inventory: { woocommerce: false } }), { status: 'not_applicable', reason: { woocommerce_active: false } });
  assert.deepEqual(await purchaseFlow({ inventory: { woocommerce: true, products: [] } }), { status: 'not_applicable', reason: { woocommerce_active: true, published_products: 0 } });
  assert.deepEqual(await purchaseFlow({ inventory: { woocommerce: true, products: [storeProduct(14, 'free', '0'), storeProduct(15, 'gone', '500', { inStock: false })] } }), {
    status: 'not_applicable',
    reason: { published_products: 2, purchasable_priced_products: 0, zero_price: 1, out_of_stock: 1, skipped: 'free#14:zero_price, gone#15:out_of_stock' },
  });
});

// A product as the Store API lists it (wc/store/v1/products).
const storeProduct = (id, slug, price, { purchasable = true, inStock = true, minor = 2 } = {}) => ({ id, slug, name: `${slug} &#8211; Tea &amp; Biscuits`, type: 'simple', permalink: `http://shop.test/product/${slug}/`, is_purchasable: purchasable, is_in_stock: inStock, prices: { price, currency_minor_unit: minor } });

test('the purchase flow buys the first purchasable, in-stock product priced above zero', () => {
  const cases = [
    { name: 'a $0 product is skipped', products: [storeProduct(14, 'sparkables', '0'), storeProduct(15, 'cookies', '599')], id: 15, price: '5.99', skipped: ['zero_price'] },
    { name: 'an out-of-stock product is skipped', products: [storeProduct(14, 'gone', '1500', { inStock: false }), storeProduct(15, 'cookies', '599')], id: 15, price: '5.99', skipped: ['out_of_stock'] },
    { name: 'an unpurchasable product is skipped', products: [storeProduct(14, 'priceless', '1500', { purchasable: false }), storeProduct(15, 'cookies', '1500')], id: 15, price: '15', skipped: ['not_purchasable'] },
    { name: 'the currency minor unit scales the price', products: [storeProduct(16, 'yen', '1200', { minor: 0 })], id: 16, price: '1200', skipped: [] },
    { name: 'no priced product picks none', products: [storeProduct(14, 'free', '0'), storeProduct(15, 'empty', '')], id: null, skipped: ['zero_price', 'zero_price'] },
  ];
  for (const { name, products, id, price, skipped } of cases) {
    const picked = pickProduct(products);
    assert.equal(picked.product?.id ?? null, id, name);
    if (id) assert.equal(picked.product.price, price, name);
    assert.deepEqual(picked.skipped.map((s) => s.reason), skipped, name);
  }
  assert.equal(pickProduct([storeProduct(15, 'cookies', '599')]).product.name, 'cookies – Tea & Biscuits', 'the Store API name is decoded');
});

test('the cart step reads the cart page, not a Cart block in the header or mini-cart drawer', () => {
  for (const selector of [...CART_LINE.split(', '), ...CART_TOTAL.split(', ')]) {
    for (const chrome of ['header', 'footer', '.wp-block-template-part', '.wc-block-mini-cart__drawer']) assert.ok(selector.includes(`:not(${chrome} *)`), `${selector} excludes ${chrome}`);
  }
});

test('a failed purchase step is one finding naming the failed steps', () => {
  const steps = [{ step: 'product_page', pass: true }, { step: 'add_to_cart', pass: false }];
  const finding = purchaseFlowFinding({ status: 'fail', product: { id: 11 }, steps });
  assert.equal(finding.check, 'commerce_scorecard_purchase_flow');
  assert.deepEqual(finding.evidence.failed_steps, ['add_to_cart']);
  assert.deepEqual(finding.evidence.measure, { value: 1, limit: 0 });
  assert.equal(purchaseFlowFinding({ status: 'pass', steps: [] }), null);
});

test('rendered totals parse in either decimal convention', () => {
  assert.deepEqual(['€ 15,00', '$1,234.50', '1.234,5', '15', 'gratis'].map(amount), [15, 1234.5, 1234.5, 15, null]);
});

test('the shopper uses the product form the page shows, not a copy hidden for another device', async (t) => {
  let items = [];
  const form = '<form class="cart" method="post"><button class="single_add_to_cart_button">Add</button></form>';
  const pages = {
    '/product/tea/': `<div style="display:none">${form}</div><div>${form}</div>`,
    '/wp-json/wc/store/v1/cart': () => JSON.stringify({ items_count: items.length, items, totals: { total_price: '500', currency_minor_unit: 2 } }),
    '/cart/': '<div class="woocommerce-cart-form"><div class="cart_item"><b class="product-name">Tea</b></div></div><div class="cart_totals"><p class="order-total"><b class="amount">$5.00</b></p></div>',
    '/checkout/': '<form class="checkout woocommerce-checkout">Pay</form>',
  };
  const server = createServer((request, response) => {
    if (request.method === 'POST') items = [{ id: 7, name: 'Tea', quantity: 1 }];
    const page = pages[request.url] ?? '';
    response.setHeader('content-type', request.url.startsWith('/wp-json') ? 'application/json' : 'text/html');
    response.end(typeof page === 'function' ? page() : page);
  });
  await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
  t.after(() => server.close());
  const wpUrl = `http://127.0.0.1:${server.address().port}`;
  const product = { ...storeProduct(7, 'tea', '500'), name: 'Tea', permalink: `${wpUrl}/product/tea/` };
  const flow = await purchaseFlow({ wpUrl, inventory: { woocommerce: true, products: [product], cart_url: `${wpUrl}/cart/`, checkout_url: `${wpUrl}/checkout/` } });
  assert.equal(flow.status, 'pass', JSON.stringify(flow.steps));
});
