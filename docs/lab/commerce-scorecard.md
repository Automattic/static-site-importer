# Commerce scorecard — phase 1

Issue: https://github.com/Automattic/static-site-importer/issues/3617. Source catalog: Automattic/data-liberation-agent#2472.

A commerce import's report carries `commerce_scorecard`. The scorecard grades whether the store came across faithfully and works. An import is a commerce import when a WooCommerce adapter ran (the import has a `commerce.storefront` receipt) or the source carried a catalog. Other imports omit the section. The measurement lives in the WooCommerce integration module (`includes/integrations/woocommerce/class-static-site-importer-commerce-scorecard.php`). Core reaches it only through the `commerce_scorecard` and `commerce_scorecard_findings` provider operations. The scorecard is read-only, and an absent or unusable input is explicitly `not_measured`, never a synthetic pass.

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

## Checks in phase 1

**`catalog_parity`** (measured at import). The capture producer writes `commerce-catalog.json` (schema `data-liberation/commerce-catalog/v1`; SSI accepts any producer's `<producer>/commerce-catalog/v1`) beside `capture-receipt.json` in the capture root and declares it in the receipt's `reports`. Intake takes it out of the artifact before compilation (`artifact_commerce_catalog` operation), so it never becomes a site file, and keeps the compared fields as the `commerce_catalog` import arg. The catalog is also the import's product evidence: see [Source commerce catalog](../guides/woocommerce.md#source-commerce-catalog). After materialization the scorecard compares it with the store's published WooCommerce products. Each source product matches by slug, then by normalized name (case, accents and punctuation ignored). Prices compare as two-place decimals.

- `measured`: `source_count`, `sampled_count`, `woo_count`, `matched`, plus `missing`, `price_mismatches` (current price), `sale_price_mismatches`, `image_missing`, `variant_mismatches` (source variants, where a single variant is a simple product, against Woo variations) and `category_mismatches`. Each list is capped at 20 entries and has a `<list>_count` beside it. It also records `extra` (store products the source does not sell), `currencies` and `currency_mismatch`.
- `pass_threshold`: `missing_count_max: 0`, `price_mismatch_count_max: 0`, `category_mismatch_count_max: 0`, `currency_mismatch_count_max: 0` (`currency_mismatch_count` is 1 when the store currency is not the source's single currency).
- An absent catalog is `not_measured` (`source_catalog_absent`). So is one with another schema (`source_catalog_schema`) or one that can't be read (`source_catalog_unreadable`), and so is a site without WooCommerce (`woocommerce_unavailable`).
- A catalog with `complete: false` was sampled from captured pages, not fully enumerated. Its sampled products must still exist at their prices, so a miss fails the check. Without a miss it is `not_measured` (`source_catalog_incomplete`), never a pass. `extra` is `null` and `count_comparison` is `skipped_incomplete_catalog`.

**`template_coverage`** (measured at import). Each store page type must resolve to a block template through the WordPress template hierarchy. The resolver uses `get_block_templates()`, which includes the theme's templates and plugin-registered ones such as WooCommerce's. The page types and their candidates are: single product (`single-product`), shop (`archive-product`), product category (`taxonomy-product_cat`, then `archive-product`), cart (`page-cart`, `cart`) and checkout (`page-checkout`, `checkout`). `measured.page_types` records each type's resolved template and source, and `uncovered` lists the types with none. `pass_threshold`: `uncovered_count_max: 0`.

**`purchase_flow`** (measured by the import loop). In the import report it is always `not_measured` (`measured_in_browser_by_import_loop`). `lab/import-loop/commerce.mjs` runs it with Playwright in a throwaway browser context. It opens the first published product and records `product_page`. For a variable product it chooses the first option of each variation (`choose_variant`). It clicks the add-to-cart control (the classic form or a Woo block) and confirms the item through the Store API cart (`add_to_cart`). On the cart page it checks that the line item is visible and that the rendered total equals the Store API total (`cart`). Last, it confirms that the checkout page renders the checkout block or form (`checkout`). Each step records `pass` and its evidence. Nothing is ordered. Run it on its own with `node lab/import-loop/commerce.mjs <wp-url> <site-path> [wp-cli]`.

## How the import loop uses it

The scorecard measures; the import loop decides. The import report carries one finding packet per failing check (type `commerce_scorecard_check`, owner `static-site-importer`). `lab/import-loop/checks.mjs` (`commerceScorecardFindings`) reports each one as stage `commerce`, check `commerce_scorecard_<check>`, with evidence `{ measured, pass_threshold, measure }`. `measure` works as it does for the theme scorecard: the total excess past each `<measure>_max`. The loop runs `purchase_flow` after authoring parity and reports a failure as `commerce_scorecard_purchase_flow`; `measure` is the number of failed steps. A site without WooCommerce or without published products records `coverage` `not_applicable`. Every commerce check is a blocker except `operator_readiness`, which is advisory (it reflects store setup, not import quality) and comes in a later phase.

## Later phases

Phase 1 covers `catalog_parity`, `template_coverage` and `purchase_flow`. Still to come from #3617:

- `bound_commerce_ui`, `url_continuity`, `structured_data`, `content_ownership` and `operator_readiness`.
- The shared header and footer requirement in `template_coverage`, and moving product and shop routes out of the theme scorecard's `template_hierarchy` so they are measured only once.
- Threshold calibration on a fixture baseline.
