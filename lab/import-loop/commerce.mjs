#!/usr/bin/env node
// The commerce scorecard's browser check (docs/lab/commerce-scorecard.md).
// The plugin measures catalog parity and template coverage at import; only a
// browser can prove a shopper can buy, so purchase_flow runs here: open the
// store's first published product, choose a variant, add it to the cart,
// check the cart line and total, and reach a rendered checkout. Each step
// records its result and evidence. The cart session lives in a throwaway
// browser context; nothing is ordered.
import { chromium } from 'playwright';
import { wordpressRunner } from './wordpress.mjs';
import { isEntry } from './entry.mjs';

// Classic templates and Woo blocks both, so the check measures the store, not
// one rendering of it.
const ADD_TO_CART = [
  'form.cart button.single_add_to_cart_button',
  'form.cart button[name="add-to-cart"]',
  '.wp-block-add-to-cart-form button[type="submit"]',
  '.wp-block-woocommerce-product-button button',
  '.wc-block-components-product-add-to-cart-button',
  'a.add_to_cart_button',
].join(', ');
const CART_LINE = '.wc-block-cart-items .wc-block-components-product-name, .wc-block-cart-item__product .wc-block-components-product-name, .woocommerce-cart-form .cart_item .product-name';
const CART_TOTAL = '.wc-block-components-totals-footer-item .wc-block-components-totals-item__value, .cart_totals .order-total .amount';
const CHECKOUT = '.wp-block-woocommerce-checkout, .wc-block-checkout, form.checkout.woocommerce-checkout';

// The store the import wrote: its first published product and Woo's pages.
export function storeInventory(site, wpCli) {
  return JSON.parse(wordpressRunner(site, wpCli)('eval', `
    if ( ! function_exists( 'wc_get_products' ) ) { echo wp_json_encode( array( 'woocommerce' => false ) ); return; }
    $products = wc_get_products( array( 'status' => 'publish', 'limit' => 1, 'orderby' => 'ID', 'order' => 'ASC' ) );
    $p = $products[0] ?? null;
    echo wp_json_encode( array(
      'woocommerce' => true,
      'product' => $p ? array( 'id' => $p->get_id(), 'name' => html_entity_decode( $p->get_name(), ENT_QUOTES ), 'type' => $p->get_type(), 'price' => $p->get_price(), 'url' => get_permalink( $p->get_id() ) ) : null,
      'cart_url' => wc_get_cart_url(),
      'checkout_url' => wc_get_checkout_url(),
    ) );
  `));
}

// A rendered amount ("€ 15,00", "$1,234.50") as a number.
export const amount = (text) => {
  const digits = String(text || '').replace(/[^\d.,]/g, '');
  if (!/\d/.test(digits)) return null;
  const decimal = digits.match(/[.,](\d{1,2})$/);
  const whole = (decimal ? digits.slice(0, decimal.index) : digits).replace(/[.,]/g, '');
  return Number(decimal ? `${whole}.${decimal[1]}` : whole);
};

// Run the purchase flow in a browser against the imported site.
export async function purchaseFlow({ wpUrl, site, wpCli, inventory = null, browser = null }) {
  const store = inventory || storeInventory(site, wpCli);
  if (!store.woocommerce) return { status: 'not_applicable', reason: 'woocommerce_inactive' };
  if (!store.product) return { status: 'not_applicable', reason: 'no_published_products' };
  const steps = [];
  const step = (name, pass, evidence) => { steps.push({ step: name, pass, evidence }); return pass; };
  const owned = !browser;
  browser = browser || await chromium.launch();
  const context = await browser.newContext();
  const page = await context.newPage();
  const cartApi = () => page.evaluate(async (origin) => {
    const response = await fetch(new URL('/wp-json/wc/store/v1/cart', origin), { credentials: 'include' });
    return response.ok ? response.json() : { error: response.status };
  }, wpUrl);
  try {
    const product = store.product;
    const response = await page.goto(product.url, { waitUntil: 'load' });
    if (!step('product_page', !!response && response.status() < 400, { url: product.url, status: response?.status() ?? null, product: product.name })) return { status: 'fail', product, steps };
    // Choose the first option of every variation select (classic form).
    const selects = page.locator('form.variations_form select');
    const chosen = [];
    for (let i = 0; i < await selects.count(); i++) {
      const select = selects.nth(i);
      const value = await select.evaluate((el) => [...el.options].find((o) => o.value)?.value || '');
      if (value) { await select.selectOption(value); chosen.push({ name: await select.getAttribute('name'), value }); }
    }
    if (product.type === 'variable') step('choose_variant', chosen.length > 0, { chosen });
    const button = page.locator(ADD_TO_CART).first();
    if (!await button.count()) { step('add_to_cart', false, { reason: 'no add-to-cart control', selectors: ADD_TO_CART }); return { status: 'fail', product, steps }; }
    const control = await button.evaluate((el) => `${el.tagName.toLowerCase()}.${[...el.classList].join('.')}`);
    await Promise.all([page.waitForLoadState('networkidle').catch(() => {}), button.click()]);
    let cart = await cartApi();
    for (let i = 0; i < 10 && !(cart.items_count > 0); i++) { await page.waitForTimeout(500); cart = await cartApi(); }
    step('add_to_cart', cart.items_count > 0, { control, items_count: cart.items_count ?? null, items: (cart.items || []).map((item) => ({ id: item.id, name: item.name, quantity: item.quantity })), error: cart.error });
    await page.goto(store.cart_url, { waitUntil: 'load' });
    const line = page.locator(CART_LINE).filter({ hasText: product.name }).first();
    const lineVisible = await line.waitFor({ state: 'visible', timeout: 15_000 }).then(() => true, () => false);
    const totalText = await page.locator(CART_TOTAL).first().textContent({ timeout: 5_000 }).catch(() => null);
    const minor = cart.totals?.currency_minor_unit ?? 2;
    const expected = cart.totals ? Number(cart.totals.total_price) / 10 ** minor : null;
    const rendered = amount(totalText);
    step('cart', lineVisible && rendered != null && expected != null && Math.abs(rendered - expected) < 0.005, { url: store.cart_url, line_item: lineVisible, rendered_total: totalText?.trim() ?? null, rendered_amount: rendered, store_api_total: expected, product_price: product.price });
    const checkout = await page.goto(store.checkout_url, { waitUntil: 'load' });
    const form = await page.locator(CHECKOUT).first().waitFor({ state: 'visible', timeout: 15_000 }).then(() => true, () => false);
    step('checkout', !!checkout && checkout.status() < 400 && form, { url: store.checkout_url, status: checkout?.status() ?? null, checkout_form: form });
    return { status: steps.every((s) => s.pass) ? 'pass' : 'fail', product, steps };
  } finally {
    await context.close();
    if (owned) await browser.close();
  }
}

// The loop's finding for a measured flow: one per site, subject the check,
// measured by the number of failed steps.
export function purchaseFlowFinding(result) {
  if (result?.status !== 'fail') return null;
  const failed = result.steps.filter((s) => !s.pass);
  return { stage: 'commerce', check: 'commerce_scorecard_purchase_flow', owner_repo: 'static-site-importer', subject: 'purchase_flow', evidence: { product: result.product, steps: result.steps, failed_steps: failed.map((s) => s.step), measure: { value: Math.max(1, failed.length), limit: 0 } } };
}

if (isEntry(import.meta.url)) {
  const [wpUrl, site, wpCli = 'wp'] = process.argv.slice(2);
  if (!wpUrl || !site) throw new Error('Usage: node lab/import-loop/commerce.mjs <wp-url> <site-path> [wp-cli]');
  const result = await purchaseFlow({ wpUrl, site, wpCli });
  console.log(JSON.stringify(result, null, 2));
  process.exitCode = result.status === 'fail' ? 1 : 0;
}
