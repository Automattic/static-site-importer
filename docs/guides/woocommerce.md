# WooCommerce and commerce imports

How SSI detects commerce intent, materializes WooCommerce, seeds products and reports storefront readiness.

## Generated store contract

Static store generators can expose products directly in raw HTML. Product cards using `.product-card` with a visible heading and price are accepted as commerce context and do not require a separate manifest. Generators may also include an optional `products.json` file beside the selected entry HTML file. When present, Static Site Importer validates the manifest and records the contract result under `commerce.products_manifest` in `import-report.json`.

Minimal schema:

```json
{
  "schema_version": 1,
  "products": [
    {
      "name": "Signal Hoodie",
      "slug": "signal-hoodie",
      "regular_price": "64.00"
    }
  ]
}
```

Required fields:

- `schema_version`: integer `1`.
- `products`: array of product objects.
- `products[].name`: non-empty string.
- `products[].slug`: lowercase URL slug using letters, numbers, and hyphens.
- `products[].regular_price`: decimal string such as `19.00`.

Optional product fields:

- `sale_price`: decimal string.
- `description` and `short_description`: strings.
- `categories`: array of non-empty category-name strings.
- `image`: string path relative to the static site source.
- `status`: string product post status metadata.
- `stock_status`: string stock status metadata.
- `stock_quantity`: integer stock quantity.
- `source_selectors`: array of non-empty CSS selector strings for source-product cards.

Invalid manifests do not abort the import. The report marks the manifest invalid and records path-addressed errors such as `$.products[0].slug`. If raw HTML product cards supply product context, the optional manifest does not add a top-level `products_manifest_invalid` diagnostic.

## WooCommerce dependency

Commerce-bearing imports require WooCommerce. Commerce intent is detected when any of these signals are present:

- a valid `products.json` manifest with at least one product, or
- caller-supplied `commerce_context` with at least one product, or
- inferred commerce context from JSON-LD `Product` data or visible product cards.

When intent is present and WooCommerce is not active, Static Site Importer first tries to materialize the dependency deterministically by installing and activating WooCommerce from WordPress.org inside the active WordPress runtime. This keeps product support in the WordPress/PHP materializer rather than relying on the generating agent to install plugins by prompt convention.

The dependency materialization result is recorded under `plugin_materialization.plugins.woocommerce` with the plugin slug, plugin file, source, attempted flag, install/activate actions, status, and any error. If WooCommerce is already loaded, the status is `already_available`; if the runtime installs and activates it, the status is `installed_activated`; if installation or activation is unavailable, the status is `failed` and the dependency finding is retained for follow-up.

When WooCommerce remains unavailable after materialization, the import still succeeds. The missing dependency is reported three ways:

- `commerce.dependencies.woocommerce` block on the import report (`required`, `active`, `waived`, `sources`, `product_count`, `missing_apis`).
- A `woocommerce_missing` error diagnostic in the report `diagnostics[]` list.
- `quality.failure_reasons[]` contains `woocommerce_missing` and `quality.commerce_dependency_failures` is non-zero. The materialized import remains successful; install WooCommerce to enable commerce features.

Pass `--allow-missing-woocommerce` (CLI) or `'allow_missing_woocommerce' => true` (PHP API) to import the theme without seeding products. The waiver records a `woocommerce_waived` warning diagnostic and clears the dependency failure. Pass `--skip-dependency-materialization` (CLI) or `'materialize_dependencies' => false` (PHP API) only for tests or hosts that intentionally forbid plugin installation. Non-commerce imports (no manifest, no inferred context) are unaffected: no `commerce.dependencies` block is recorded and no dependency diagnostics are emitted.

This materializer is intentionally generic: WooCommerce is the first plugin-backed entity path, and the same pattern should be used for bbPress forums/topics, Jetpack-backed features, and other popular WordPress.org plugins. The source artifact declares or implies plugin-backed intent; SSI materializes the plugin in PHP; then a plugin-specific seeder creates native WordPress/plugin entities and records diagnostics.

A `content-index.json` product catalog and Blocks Engine product-grid findings are covered in the [product handoff contract](../architecture/product-handoff-contract.md#content-index-product-catalog).

## Source commerce catalog

A capture may carry the source's product catalog as `commerce-catalog.json` (schema `<producer>/commerce-catalog/v1`) beside `capture-receipt.json`. The WooCommerce module's `artifact_commerce_catalog` intake takes it out of the artifact and, unless another producer already declared a product catalog (a platform's `content-index.json` products stay authoritative), maps its products to `generic/products/v1` rows and appends them as the same runtime declaration `content-index.json` products use. Blocks Engine merges those rows with the product cards it detected, the catalog's commerce fields winning, and the product seeder writes them. So the store carries the source's:

- currency (one agreed currency becomes `woocommerce_currency` while the store is on WooCommerce's USD default);
- categories, as `product_cat` terms;
- prices: `regular_price` (or the current `price` when the catalog names no regular price) and a lower `sale_price`;
- SKU, description, and stock (`available: false` becomes `outofstock`);
- images the capture exported, matched through `image-assets.json` source URLs, as website-root-relative artifact paths.

### Collection and filter routes

A `content-index.json` that declares products may also list the store's collections and catalog filters as generated term archives (`kind: term-archive`, `generated: true`, a placeholder page such as `/terms/<hash>.html`). If no post declares one of these terms, it is a store listing, not an editorial label. SSI does not declare it as a `post_tag` archive, and the placeholder page never reaches the plan. Instead, the listing's source route is bound to:

1. the `product_tag` the catalog seeds under the listing's name (a filter such as `/collections/all/Flavor_Lemon`);
2. otherwise, the `product_cat` the catalog seeds under that name, or whose slug is the route's last segment (the collection handle: `/collections/cookies` binds to the `Cookies` category);
3. otherwise, the shop page, which lists the whole catalog (`/collections/all`).

A captured (not generated) term archive that no post declares is bound the same way when the catalog seeds a tag or category for it (rules 1 and 2). It never falls back to the shop: a captured archive the catalog names nothing for stays an editorial term archive.

These routes join the producer's own `product_categories`, `product_tags` and `store_pages` (`role: shop`) declarations. Redirection then writes them through the same listing-route path the category and brand routes use (`/collections/cookies` → `/product-category/cookies/`), and in-content links to them are rewritten the same way. No rule targets a generated `/terms/*.html` path. The commerce scorecard's `url_continuity` check measures each of these routes as a `collection` URL.

A record the capture inferred from a visible card (`evidence.extractor: cards`) is left out when its `source_url` is the page of a product that declares itself (JSON-LD, microdata or a platform catalog, under a URL that ends in its slug) and the card is not that URL's product: it is the page's purchase panel, named after a heading inside it. The scorecard compares the same reduced list, and the catalog's `omissions` records it as `product_page_card`.

Catalog variants carry no attribute axes, so they are not seeded as variations. Rows the products-manifest validator rejects (for example an unpriced product) become `commerce_catalog_product_skipped` intake findings, and the outcome is recorded on the `commerce_catalog` arg as `declaration` (`declared` or `skipped`, with counts).

## Commerce scorecard

Commerce imports also carry `commerce_scorecard` (schema `static-site-importer/commerce-scorecard/v1`, non-gating). It compares the store with the source catalog the capture writes as `commerce-catalog.json` (`catalog_parity`) and checks that store page types resolve to block templates (`template_coverage`). The import loop runs a browser `purchase_flow` against the imported store. See [Commerce scorecard](../lab/commerce-scorecard.md).

## Storefront readiness report

Imports with a WooCommerce adapter add `commerce.storefront` to the conversion
report persisted as `import-report.json`. Other imports retain an empty commerce
section. This is an inspect-only snapshot at final report composition, after
entity and page materialization; it does not configure gateways or create a cart,
session, order, or payment. No remote verification is performed by SSI.

Contract: `schema: static-site-importer/commerce-storefront/v1`.

- `product_count`: unique successful product IDs in the import's Woo reports,
  not the store-wide product inventory or variation count.
- `binding_count`: completed Woo binding receipts (block or classic), not the
  number of products inside a bound grid.
- `cart` and `checkout`: Woo page-option `page_id` and `exists`, true only for
  an existing published WordPress page. `checkout_available` mirrors checkout
  existence; it does not prove logged-out reachability or payment collection.
- `payment.api_available`: Woo API presence; `gateways` lists registered gateway
  IDs with `available`, `enabled`, `usable` and nullable boolean `test_mode`.
  `usable` requires enabled plus `is_available()` in the current import context.
  `payment_ready` mirrors `payment.ready`: at least one usable gateway, including
  a test gateway. Unknown test mode is null, never inferred as live. The standard
  `testmode` option/property is recognized; provider-specific modes are unknown.
- `shipping.zone_count` includes the implicit rest-of-world zone (0).
  `has_enabled_method` checks enabled methods in any zone; it does not claim an
  address-specific rate. `api_available` and `inspection_failed` distinguish
  unavailable APIs and inspection errors from an empty configuration.
- `missing_operator_configuration`: stable action keys `cart_page`,
  `checkout_page`, `usable_payment_gateway`, `shipping_method`, when absent.
  Shipping is informational: virtual-only catalogs may not need it. It does not
  gate payment readiness. Exceptions fail closed and their text is never emitted.

Only gateway identifiers and readiness booleans are serialized, never settings,
objects, credentials, titles, account connections or exception text. Availability
is a context-dependent provider API signal, not an independent audit of accounts,
credentials, taxes, delivery eligibility, or a successful payment.

### Before / after

Before: the conversion report has no `commerce.storefront` readiness result.
After, with published Woo pages but no gateway (excerpt):

```json
{"commerce":{"storefront":{"product_count":1,"binding_count":1,"checkout_available":true,"payment_ready":false,"payment":{"api_available":true,"gateways":[],"ready":false,"inspection_failed":false},"missing_operator_configuration":["usable_payment_gateway","shipping_method"]}}}
```

With an enabled usable test gateway and an enabled shipping method (excerpt):

```json
{"commerce":{"storefront":{"checkout_available":true,"payment_ready":true,"payment":{"api_available":true,"gateways":[{"id":"fixture","available":true,"enabled":true,"usable":true,"test_mode":true}],"ready":true,"inspection_failed":false},"missing_operator_configuration":[]}}}
```

### Validation performed

The readiness smoke uses minimal Woo API stand-ins, not a bootstrapped WooCommerce
installation. It exercises the real conversion-report composition and JSON
boundary for both readiness states, disabled/unusable gateways, provider errors,
missing pages, shipping zone 0 and credential exclusion. Against main's receipt
projection it fails with `conversion report exposes commerce.storefront`.

Commands run successfully:

```sh
export STATIC_SITE_IMPORTER_WP_ROOT=/tmp/ssi-outcome-wordpress
composer install --no-interaction --quiet && php tests/smoke-product-materializer.php
php tests/smoke-woo-storefront-readiness.php
node tools/run-test-manifest.mjs --check
node tools/run-test-manifest.mjs
homeboy --placement local review lint static-site-importer --path .
```

The product smoke's existing Woo mock needed the missing `update_meta_data()`
method to satisfy the seeder's existing source-route metadata call. Its assertions
are unchanged. An older local WordPress source fixture failed its existing
backslash-escaping assertion; the commands above use a fixture implementing that
Core serialization behavior. No unrelated tests were modified.

AI disclosure: implemented and reviewed by AI model `cook-heavy` through Homeboy
Cook, including the readiness projection, smoke fixture, and documentation.
