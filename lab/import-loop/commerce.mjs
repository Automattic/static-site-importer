#!/usr/bin/env node
// The commerce scorecard's browser check (docs/lab/commerce-scorecard.md).
// The plugin measures catalog parity and template coverage at import; only a
// browser can prove a shopper can buy, so purchase_flow runs here: open the
// store's first purchasable, in-stock product with a price above zero (from
// the Store API), choose a variant, add it to the cart, check the cart page's
// own line and total, and reach a rendered checkout. Each step
// records its result and evidence. The cart session lives in a throwaway
// browser context; nothing is ordered.
import { chromium } from 'playwright';
import { wordpressRunner } from './wordpress.mjs';
import { NAVIGATION_TIMEOUT_MS } from './navigation.mjs';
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
// The cart page's own cart, not a Cart block in a header, footer or other
// template part, nor the mini-cart drawer: those render the same session.
export const OUTSIDE_PAGE_CHROME = ':not(header *):not(footer *):not(.wp-block-template-part *):not(.wc-block-mini-cart *):not(.wc-block-mini-cart__drawer *)';
const inPage = (selectors) => selectors.map((selector) => `${selector}${OUTSIDE_PAGE_CHROME}`).join(', ');
export const CART_LINE = inPage(['.wc-block-cart-items .wc-block-components-product-name', '.wc-block-cart-item__product .wc-block-components-product-name', '.woocommerce-cart-form .cart_item .product-name']);
export const CART_TOTAL = inPage(['.wc-block-components-totals-footer-item .wc-block-components-totals-item__value', '.cart_totals .order-total .amount']);
const CHECKOUT = '.wp-block-woocommerce-checkout, .wc-block-checkout, form.checkout.woocommerce-checkout';

// The store the import wrote: whether Woo runs, and its cart and checkout.
export function storeInventory(site, wpCli) {
  return JSON.parse(wordpressRunner(site, wpCli)('eval', `
    if ( ! function_exists( 'wc_get_products' ) ) { echo wp_json_encode( array( 'woocommerce' => false ) ); return; }
    echo wp_json_encode( array(
      'woocommerce' => true,
      'cart_url' => wc_get_cart_url(),
      'checkout_url' => wc_get_checkout_url(),
    ) );
  `));
}

// Published products from the Store API, in ID order, a page at a time until
// one is purchasable (or the pages run out).
export async function storeProducts(wpUrl, { pages = 10, perPage = 100 } = {}) {
  const products = [];
  for (let page = 1; page <= pages; page++) {
    const url = new URL('/wp-json/wc/store/v1/products', wpUrl);
    Object.entries({ per_page: perPage, page, orderby: 'id', order: 'asc' }).forEach(([key, value]) => url.searchParams.set(key, value));
    const response = await fetch(url);
    if (!response.ok) throw new Error(`Store API products: HTTP ${response.status} at ${url}`);
    const batch = await response.json();
    products.push(...batch);
    if (batch.length < perPage || pickProduct(products).product) break;
  }
  return products;
}

const decode = (text) => String(text ?? '')
  .replace(/&#x([0-9a-f]+);/gi, (_, hex) => String.fromCodePoint(parseInt(hex, 16)))
  .replace(/&#(\d+);/g, (_, dec) => String.fromCodePoint(Number(dec)))
  .replace(/&(amp|quot|apos|lt|gt|nbsp);/g, (_, name) => ({ amp: '&', quot: '"', apos: "'", lt: '<', gt: '>', nbsp: '\u00a0' })[name]);

// A Store API product's current price as a number.
export const storePrice = (product) => {
  const prices = product?.prices || {};
  const raw = Number(prices.price);
  return Number.isFinite(raw) && prices.price !== '' && prices.price != null ? raw / 10 ** (prices.currency_minor_unit ?? 2) : null;
};

// The product a shopper can actually buy: the first (in ID order) that the
// Store API reports purchasable and in stock, at a price above zero. A free
// product would let the cart compare $0 with $0. The others are skipped,
// each with why.
const skipReason = (product, price) => !product.is_purchasable ? 'not_purchasable' : !product.is_in_stock ? 'out_of_stock' : !(price > 0) ? 'zero_price' : null;
export function pickProduct(products) {
  const skipped = [];
  for (const product of products || []) {
    const price = storePrice(product);
    const reason = skipReason(product, price);
    if (!reason) {
      return { product: { id: product.id, name: decode(product.name), type: product.type, price: String(price), url: product.permalink }, skipped };
    }
    if (skipped.length < 20) skipped.push({ id: product.id, slug: product.slug, reason });
  }
  return { product: null, skipped };
}

// A rendered amount ("€ 15,00", "$1,234.50") as a number.
export const amount = (text) => {
  const digits = String(text || '').replace(/[^\d.,]/g, '');
  if (!/\d/.test(digits)) return null;
  const decimal = digits.match(/[.,](\d{1,2})$/);
  const whole = (decimal ? digits.slice(0, decimal.index) : digits).replace(/[.,]/g, '');
  return Number(decimal ? `${whole}.${decimal[1]}` : whole);
};

// Why a store has no product to buy, as a structural reason (flat booleans,
// numbers and strings, which the tools gate accepts as earned): the published
// count, how many were skipped for each reason, and the skipped products
// (`slug#id:reason`, as pickProduct lists them).
export function noPricedProductReason(catalog, skipped) {
  const reason = { published_products: catalog.length, purchasable_priced_products: 0 };
  for (const product of catalog) {
    const why = skipReason(product, storePrice(product));
    if (why) reason[why] = (reason[why] || 0) + 1;
  }
  reason.skipped = skipped.map((s) => `${s.slug ?? ''}#${s.id}:${s.reason}`).join(', ');
  return reason;
}

// Run the purchase flow in a browser against the imported site. A store
// without a flow is not_applicable with a structural reason object.
export async function purchaseFlow({ wpUrl, site, wpCli, inventory = null, browser = null }) {
  const store = inventory || storeInventory(site, wpCli);
  if (!store.woocommerce) return { status: 'not_applicable', reason: { woocommerce_active: false } };
  const catalog = store.products || await storeProducts(wpUrl);
  if (!catalog.length) return { status: 'not_applicable', reason: { woocommerce_active: true, published_products: 0 } };
  const { product: picked, skipped } = pickProduct(catalog);
  if (!picked) return { status: 'not_applicable', reason: noPricedProductReason(catalog, skipped) };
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
    const product = picked;
    const response = await page.goto(product.url, { waitUntil: 'load', timeout: NAVIGATION_TIMEOUT_MS });
    if (!step('product_page', !!response && response.status() < 400, { url: product.url, status: response?.status() ?? null, product: product.name, skipped_products: skipped.length })) return { status: 'fail', product, skipped, steps };
    // Choose the first option of every variation select (classic form).
    // A page can carry one product form per device and show only its own.
    const selects = page.locator('form.variations_form select').filter({ visible: true });
    const chosen = [];
    for (let i = 0; i < await selects.count(); i++) {
      const select = selects.nth(i);
      const value = await select.evaluate((el) => [...el.options].find((o) => o.value)?.value || '');
      if (value) { await select.selectOption(value); chosen.push({ name: await select.getAttribute('name'), value }); }
    }
    // Woo's variation script resolves the choice to a variation and enables
    // the button asynchronously; clicking before then adds nothing.
    const variation = chosen.length ? await page.waitForFunction(() => {
      const id = document.querySelector('form.variations_form input[name="variation_id"]')?.value;
      return id && id !== '0' ? id : null;
    }, null, { timeout: 5_000 }).then((handle) => handle.jsonValue(), () => null) : null;
    if (product.type === 'variable') step('choose_variant', chosen.length > 0, { chosen, variation_id: variation });
    const button = page.locator(ADD_TO_CART).filter({ visible: true }).first();
    if (!await button.count()) { step('add_to_cart', false, { reason: 'no visible add-to-cart control', selectors: ADD_TO_CART }); return { status: 'fail', product, skipped, steps }; }
    const control = await button.evaluate((el) => `${el.tagName.toLowerCase()}.${[...el.classList].join('.')}`);
    await Promise.all([page.waitForLoadState('networkidle').catch(() => {}), button.click()]);
    let cart = await cartApi();
    for (let i = 0; i < 10 && !(cart.items_count > 0); i++) { await page.waitForTimeout(500); cart = await cartApi(); }
    step('add_to_cart', cart.items_count > 0, { control, items_count: cart.items_count ?? null, items: (cart.items || []).map((item) => ({ id: item.id, name: item.name, quantity: item.quantity })), error: cart.error });
    await page.goto(store.cart_url, { waitUntil: 'load', timeout: NAVIGATION_TIMEOUT_MS });
    const line = page.locator(CART_LINE).filter({ hasText: product.name }).first();
    const lineVisible = await line.waitFor({ state: 'visible', timeout: 15_000 }).then(() => true, () => false);
    const totalText = await page.locator(CART_TOTAL).first().textContent({ timeout: 5_000 }).catch(() => null);
    const minor = cart.totals?.currency_minor_unit ?? 2;
    const expected = cart.totals ? Number(cart.totals.total_price) / 10 ** minor : null;
    const rendered = amount(totalText);
    step('cart', lineVisible && rendered != null && expected != null && Math.abs(rendered - expected) < 0.005, { url: store.cart_url, line_item: lineVisible, rendered_total: totalText?.trim() ?? null, rendered_amount: rendered, store_api_total: expected, product_price: product.price });
    const checkout = await page.goto(store.checkout_url, { waitUntil: 'load', timeout: NAVIGATION_TIMEOUT_MS });
    const form = await page.locator(CHECKOUT).first().waitFor({ state: 'visible', timeout: 15_000 }).then(() => true, () => false);
    step('checkout', !!checkout && checkout.status() < 400 && form, { url: store.checkout_url, status: checkout?.status() ?? null, checkout_form: form });
    return { status: steps.every((s) => s.pass) ? 'pass' : 'fail', product, skipped, steps };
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
