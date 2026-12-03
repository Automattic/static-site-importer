# Product Handoff Contract

Static Site Importer's product handoff uses four machine-readable envelopes. The JSON fixture at `tests/fixtures/product-handoff-contract/v1.json` is the canonical contract sample, locked by `tests/smoke-product-handoff-contract.php`.

## Stages

1. Product caller provides an input artifact with schema `blocks-engine/php-transformer/site-artifact/v1`.
2. Blocks Engine compiles it and returns `blocks-engine/php-transformer/result/v1` with `source_reports.wordpress_site_plan` using `blocks-engine/wordpress-site-plan/v3`.
3. SSI validates its destination, reports, caller overrides, and typed runtime declarations before mutation; it prepares declared dependencies, applies the canonical WordPress site plan, seeds declared entities, then writes report projections. The materializer receipt (`static-site-importer/materialization-receipt/v2`) is the mutation boundary and records completed pages, files, operations, and runtime declarations for partial results.
4. Codebox may validate the WordPress result and return `wp-codebox/validation-artifact-envelope/v1` with artifact references for rendered output, visual comparison, WordPress state, import report, and diagnostics.

## Ownership

- Blocks Engine owns static artifact compilation and the WordPressSitePlan v2. SSI consumes that canonical plan directly without compiled-site or materialization-plan v1 compatibility paths.
- SSI owns WordPress writes, page provenance post meta, the generated theme `static-site-importer-manifest.json`, and the import report.
- Codebox owns optional WordPress validation and artifact references.
- Product callers consume these outputs directly; they should not depend on legacy SSI wrapper history.

## Owner readiness

Owner readiness after materialization uses `static-site-importer/owner-handoff-evidence/v1`. It binds the canonical plan identity and materialization receipt hashes, composes existing parity/editability/media/provider/metadata/runtime receipts, and renders the same envelope as a user-facing report card. Missing mandatory evidence is an `evidence_gap`; it is never treated as a pass. `accepted_built_allowed` is false when the report contains hard failures or evidence gaps. See [the owner handoff evidence contract](../contracts/owner-handoff-evidence-v1.md).

Blocks Engine does not know about Codebox. Products that need sandbox validation request it after SSI materializes WordPress.

## Approved plan apply

For `static-site-importer/import`, pass the complete, unchanged `operation=plan` response as the `plan` input to `operation=apply`. A signature binds the response to the WordPress site that produced it. Applying an import or calling `static-site-importer/materialize-wordpress-site-plan` through Abilities or REST requires `install_themes` in addition to the import permission.

## Current-runtime validation

`static-site-importer/validate-artifact` validates a Blocks Engine website artifact in the current WordPress runtime and returns `static-site-importer/import-validation-result/v1` importer diagnostics. The ability accepts `artifact` plus normal import options, requires `install_themes` in addition to the import permission, and writes diagnostic artifacts to importer-owned run storage. It does not accept an output directory over Abilities or REST; the CLI can set one with `--artifact-dir`.

The matching CLI command reads an artifact JSON object, imports it with activation, overwrite, and dependency materialization enabled by default, and writes the result to stdout or `--output`:

```bash
wp static-site-importer validate-artifact \
  --artifact=/path/to/website-artifact.json \
  --slug=example-import \
  --name="Example Import" \
  --output=/path/to/validation-result.json
```

## Content-index product catalog

A recognized `<producer>/content-index/v1` `content-index.json` may include an optional `products` list of `generic/products/v1` rows, including prices and variants. SSI validates it with the existing products manifest validator and appends the accepted rows as one `entity_collection` declaration of type `products` in `artifact.metadata.runtime_declarations`, with payload `{schema: "generic/products/v1", entities: [...]}` and source path `content-index.json`. Invalid rows or a malformed products list become quality findings, not import rejection; other accepted rows still materialize. Indexes without `products` are unchanged.

Product `image` and `images[].src` values are artifact-relative image paths, resolved through the existing seeder image path (no new downloader). Catalog products do not require captured HTML pages. Retaining detected page bindings for a catalog product follows once [Blocks Engine #7079](https://github.com/Automattic/blocks-engine/issues/7079) ships.

## Commerce Findings

When the canonical plan contains a Blocks Engine `html_product_grid_fallback`, SSI materializes only producer-declared product rows (slug and regular_price already present) through the existing WooCommerce simple-product adapter and seeder. SSI does not invent catalog slugs or prices from display text. The finding does not itself provide canonical replacement-block anchors, so SSI does not infer cart-control bindings from selectors; provider bindings require explicit source anchors in the entity declaration.

## Boundary

Blocks Engine stays out of Codebox details. If a caller wants Codebox validation, it asks Codebox after SSI materializes WordPress and passes SSI output or runtime references through the Codebox-owned envelope.

## Source Of Truth

Every SSI import run has an `import_run_id` in its import report and page provenance. The generated theme manifest publishes only its SHA-256 digest (`import_run_hash`) so batch imports can recognize their own writes without publishing the run storage identifier. When callers or compiler results provide artifact identity, SSI carries the artifact id/hash into the import report, page provenance meta, and generated theme manifest.

Run storage defaults to `WP_CONTENT_DIR/static-site-importer` and installs Apache and IIS access-denial rules. On servers that do not honor those files, such as Nginx, block HTTP access in the server configuration or use `static_site_importer_run_storage_root` to move run storage outside the served tree.

The source-of-truth manifest uses schema `static-site-importer/source-of-truth-manifest/v1` and records desired pages, files, and assets plus existing matched page targets when available. A receipt-only materialization records the schema as an ownership marker for a new generated theme, without claiming any targets for stale-file cleanup or replacing an existing manifest. On overwrite/re-import, SSI may remove prior SSI-generated theme files/assets that appeared in the previous manifest and are absent from the current desired manifest. Unknown user files survive, and WordPress page deletion remains disabled until a later reviewed page reconciliation policy is added.
