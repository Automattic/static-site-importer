# Commerce scorecard

Issue: https://github.com/Automattic/static-site-importer/issues/3617. Source catalog: Automattic/data-liberation-agent#2472.

A commerce import's report carries `commerce_scorecard`. The scorecard grades whether the store came across faithfully and works. An import is a commerce import when a WooCommerce adapter ran (the import has a `commerce.storefront` receipt) or the source carried a catalog. Other imports omit the section. The measurement lives in the WooCommerce integration module (`includes/integrations/woocommerce/class-static-site-importer-commerce-scorecard.php`). Core reaches it only through the `commerce_scorecard`, `commerce_scorecard_findings` and `commerce_scorecard_report_card` provider operations; the last adds a signals-only commerce table to the owner handoff report card. The scorecard is read-only, and an absent or unusable input is explicitly `not_measured`, never a synthetic pass.

Checks follow the [block theme scorecard](block-theme-scorecard.md) contract: each carries `measured`, `pass_threshold` and `status` (`pass`, `fail` or `not_measured`, with a `reason` when not measured), and `gating` is `false`. Thresholds are provisional and get calibrated on a fixture baseline before any gating.

```json
{
  "commerce_scorecard": {
    "schema": "static-site-importer/commerce-scorecard/v1",
    "gating": false,
    "checks": {
      "catalog_parity": {
        "measured": {
          "catalog_complete": true,
          "source_count": 2,
          "woo_count": 2,
          "matched": 1,
          "missing_count": 1,
          "missing": ["pulsera-sol"],
          "price_mismatch_count": 1,
          "price_mismatches": [{ "product": "aretes", "source": "18.00", "woo": "15.00" }],
          "currencies": { "source": ["EUR"], "woo": "EUR" },
          "currency_mismatch": false
        },
        "pass_threshold": { "missing_count_max": 0, "price_mismatch_count_max": 0, "category_mismatch_count_max": 0, "currency_mismatch_count_max": 0 },
        "status": "fail"
      }
    }
  }
}
```

## Checks

**`catalog_parity`** (measured at import). The capture producer writes `commerce-catalog.json` (schema `data-liberation/commerce-catalog/v1`; SSI accepts any producer's `<producer>/commerce-catalog/v1`) beside `capture-receipt.json` in the capture root and declares it in the receipt's `reports`. Intake takes it out of the artifact before compilation (`artifact_commerce_catalog` operation), so it never becomes a site file, and keeps the compared fields as the `commerce_catalog` import arg. The catalog is also the import's product evidence: see [Source commerce catalog](../guides/woocommerce.md#source-commerce-catalog). After materialization the scorecard compares it with the store's published WooCommerce products. Each source product matches by slug, then by normalized name (case, accents and punctuation ignored). Prices compare as two-place decimals.

- `measured`: `source_count`, `sampled_count`, `woo_count`, `matched`, plus `missing`, `price_mismatches` (current price), `sale_price_mismatches`, `image_missing`, `variant_mismatches` (source variants, where a single variant is a simple product, against Woo variations) and `category_mismatches`. Each list is capped at 20 entries and has a `<list>_count` beside it. It also records `extra` (store products the source does not sell), `currencies` and `currency_mismatch`.
- `pass_threshold`: `missing_count_max: 0`, `price_mismatch_count_max: 0`, `category_mismatch_count_max: 0`, `currency_mismatch_count_max: 0` (`currency_mismatch_count` is 1 when the store currency is not the source's single currency).
- An absent catalog is `not_measured` (`source_catalog_absent`). So is one with another schema (`source_catalog_schema`) or one that can't be read (`source_catalog_unreadable`), and so is a site without WooCommerce (`woocommerce_unavailable`).
- A catalog with `complete: false` was sampled from captured pages, not fully enumerated. Its sampled products must still exist at their prices, so a miss fails the check. Without a miss it is `not_measured` (`source_catalog_incomplete`), never a pass. `extra` is `null` and `count_comparison` is `skipped_incomplete_catalog`.

**`template_coverage`** (measured at import). Each store page type must resolve to a block template through the WordPress template hierarchy. The resolver uses `get_block_templates()`, which includes the theme's templates and plugin-registered ones such as WooCommerce's. The page types and their candidates are: single product (`single-product`), shop (`archive-product`), product category (`taxonomy-product_cat`, then `archive-product`), cart (`page-cart`, `cart`) and checkout (`page-checkout`, `checkout`). `measured.page_types` records each type's resolved template and source, and `uncovered` lists the types with none. `pass_threshold`: `uncovered_count_max: 0`.

**`purchase_flow`** (measured by the import loop). In the import report it is always `not_measured` (`measured_in_browser_by_import_loop`) and carries `measured_by: "browser"`, so the import summary lists it in `deferred` (see [Import summary](#import-summary)). `lab/import-loop/commerce.mjs` runs it with Playwright in a throwaway browser context. It lists the published products through the Store API (`wc/store/v1/products`, in ID order) and opens the first one that is purchasable, in stock and priced above zero, recording `product_page`; the products skipped before it are listed with their reason (`not_purchasable`, `out_of_stock`, `zero_price`). A free product would let the cart compare $0 with $0. A store without such a product records `not_applicable` with the reason `{ published_products, purchasable_priced_products: 0, <skip reason>: <count>…, skipped: "slug#id:reason, …" }`. For a variable product it chooses the first option of each variation (`choose_variant`). It clicks the add-to-cart control (the classic form or a Woo block) and confirms the item through the Store API cart (`add_to_cart`). On the cart page it checks that the line item is visible and that the rendered total equals the Store API total (`cart`). Both are read from the page's own cart: a Cart block in the header, footer or another template part, or the mini-cart drawer, renders the same session and is ignored. Last, it confirms that the checkout page renders the checkout block or form (`checkout`). Each step records `pass` and its evidence. Nothing is ordered. Run it on its own with `node lab/import-loop/commerce.mjs <wp-url> <site-path> [wp-cli]`.

**`bound_commerce_ui`** (measured at import). Commerce controls in the generated block documents (the theme's templates and parts, and each materialized page's content) are either bound to the store or static lookalikes. Bound: every `woocommerce/*` block, and every core block carrying the metadata SSI's runtime binds at render (`staticSiteImporterItemSlot`, `staticSiteImporterCartLink`, `staticSiteImporterListingControl`, `staticSiteImporterListingQuery`). A bound block's descendants belong to it, except inside a product collection or product template, whose inner blocks are checked. Static lookalikes:

- product regions SSI declared but did not bind: a product grid or listing row the entity report did not map, and a WooCommerce runtime entity binding that did not complete;
- heuristic: a block outside bound blocks whose own text holds a price figure beside a currency marker (symbol or ISO code, either decimal convention) and is product-shaped (see below);
- heuristic: a `core/button` outside bound blocks worded as add to cart (English, Spanish, French, German, Italian, Portuguese, Dutch; at most 40 characters) or classed `add-to-cart`.

A text is product-shaped when it stands in for a product field rather than mentioning one in prose. That is the case when, once its price figures, a reference product name and price labels ("Sale price", "From", "Desde") are removed, at most 2 words remain: "€ 15,00", "Sale price $12.00", "Collar Luna: € 22,50". It is also the case for a text of at most 12 words inside a Woo product collection or template, or inside a product card: an unbound container whose subtree holds an image, a standalone price and at most 6 texts. A sentence, banner copy or policy clause that mentions a price or a product ("closed a $1M seed round", "Announcing Collar Luna - Available Jan 2027") is editorial text.

An offer the store does not sell, such as a workshop on a services page, is editorial text too, even when it shares a product's name. This applies only on a page (not a template or part) without any bound commerce block, outside a product card, when the price is one neither the catalog (variants included) nor the store holds. For a name, the price is the only one in the nearest container that shows a price; for a price, the text must not name a product.

`measured`: `bound_count`, `bound_by_kind`, `static_lookalike_count`, `static_by_kind`, `static_lookalikes` (capped), `bound_share` and the storefront `binding_count`. `pass_threshold`: `static_lookalike_count_max: 0`. No documents is `not_measured` (`block_documents_unavailable`), and no commerce control at all is `not_measured` (`no_commerce_controls`).

**`url_continuity`** (measured at import, from data, not HTTP). Each source product and collection URL must reach its Woo destination on the imported site, at the same permalink or through a Redirection rule SSI owns (`static_site_importer_redirect_ownership`). Routes come from SSI evidence: each seeded product's source route (with its permalink as destination) and each declared category, tag, brand or shop listing (`Static_Site_Importer_Woo_Routes::listing_routes`), including the collection and filter routes a commerce content index lists as generated term archives (see [Collection and filter routes](../guides/woocommerce.md#collection-and-filter-routes)). A catalog product's `source_url` counts too when its last path segment is the product's slug; otherwise it names the page the product was read from (a listing) and is counted in `skipped_catalog_listing_urls`. Core's 404 slug guess is not counted: it is a fallback (a prefix match on any public post type, which a filter can turn off), not a mapping. `measured`: `source_url_count`, `by_kind`, `permalink_count`, `redirect_count`, `unresolved` (`source`, `expected`, `redirect`, `reason`: `destination_missing`, `no_redirect`, `redirect_mismatch`, or `core_slug_guess_only` when only that guess would reach the destination). `pass_threshold`: `unresolved_count_max: 0`.

**`structured_data`** (measured at import). For each catalog product matched in the store, the scorecard generates the Product JSON-LD WooCommerce's single-product page outputs (`WC_Structured_Data::generate_product_data`, without its frontend hooks) and compares `name`, `price` (offer price as a two-place decimal), `priceCurrency` (when the catalog states one) and `availability` (`InStock`, with `BackOrder` counted as in stock, against the catalog's `available`). `measured`: `compared_count`, `mismatch_count`, `by_field`, `mismatches`. `pass_threshold`: `mismatch_count_max: 0`. Without a catalog, WooCommerce or its structured data generator, it is `not_measured`.

**`content_ownership`** (measured at import). Product data must come from the store, not literal text. In the text of blocks outside bound blocks it looks for each catalog product (Woo products when there is no catalog): its normalized name as whole words (four characters or more) and a price figure beside a currency marker equal to its price, each only in a product-shaped text (see `bound_commerce_ui`), and the first 80 characters of a catalog description of at least 24. A heading that repeats the name of the page it stands on (the page's own address carries it, and the product's source URL is another) is that page's title, not product data. `measured`: `reference`, `products_checked`, `hardcoded_count`, `by_field`, `hardcoded` (product, field, document, block, text). `pass_threshold`: `hardcoded_count_max: 0`.

**`operator_readiness`** (advisory, measured at import). Projects the `commerce.storefront` receipt: `checkout_available`, `payment_ready`, `shipping_method` and `missing_operator_configuration`. It fails while the owner still has store setup to do (`missing_operator_configuration_count_max: 0`), carries `advisory: true`, and its finding packet is `info` severity. Without a storefront receipt it is `not_measured`.

## Import summary

The compact import summary (`import_report_summary`, also the CLI result's `result.import_report_summary`) carries `commerce_scorecard`, parallel to the [block theme scorecard's](block-theme-scorecard.md) `block_theme_scorecard` summary, for hosts that forward a verdict without reading the full report. The WooCommerce module builds it through the `commerce_scorecard_summary` provider operation, so core stays integration-agnostic. A non-commerce import omits it.

```json
{
  "commerce_scorecard": {
    "gating": false,
    "status": "fail",
    "check_count": 8,
    "failing_checks": ["bound_commerce_ui"],
    "advisory_failing": ["operator_readiness"],
    "not_measured": ["catalog_parity", "structured_data"],
    "deferred": ["purchase_flow"]
  }
}
```

- `status`: `fail` when any non-advisory import check fails, `pass` when every non-advisory import check passes, `not_measured` otherwise (a non-advisory import check was not measured). Neither an advisory check nor a deferred check decides it, so an import whose import-measured checks all pass is `pass` even though `purchase_flow` has no result yet.
- `failing_checks`: the non-advisory checks with status `fail`. `advisory_failing`: the advisory checks (`operator_readiness`) with status `fail`. `not_measured`: every other import-measured check that neither passed nor failed.
- `deferred`: the checks measured outside the import, which cannot have a result in the import report. A check is deferred when its definition carries `measured_by` other than `import`; `purchase_flow` carries `measured_by: "browser"` because the import loop measures it later in a browser (`lab/import-loop/commerce.mjs`). The summary reads that field instead of naming checks, so a future browser-measured check is deferred without changing it.
- `check_count`: every check the scorecard carries.

## How the import loop uses it

The scorecard measures; the import loop decides. The import report carries one finding packet per failing check (type `commerce_scorecard_check`, owner `static-site-importer`). `lab/import-loop/checks.mjs` (`commerceScorecardFindings`) reports each one as stage `commerce`, check `commerce_scorecard_<check>`, with evidence `{ measured, pass_threshold, measure }`. `measure` works as it does for the theme scorecard: the total excess past each `<measure>_max`. The loop runs `purchase_flow` after authoring parity and reports a failure as `commerce_scorecard_purchase_flow`; `measure` is the number of failed steps. A site without WooCommerce or without published products records `coverage` `not_applicable` with the reason `{ woocommerce_active: false }` or `{ woocommerce_active: true, published_products: 0 }`. Every `not_applicable` reason is a structural object (flat booleans, numbers and strings) so the tools gate earns it; a string reason is never earned. Every commerce check is a blocker except `operator_readiness`, which is advisory (it reflects store setup, not import quality).

## Later phases

Still to come from #3617:

- The shared header and footer requirement in `template_coverage`.
- Threshold calibration on a fixture baseline, including the bound-UI heuristics' false-positive rate.
