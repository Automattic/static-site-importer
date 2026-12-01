# Companion blocks and the generated runtime

When to use a generated companion block, where its runtime lives, and the contracts that protect saved content when companion blocks change.

## Strategy

Static Site Importer should use generated companion blocks only for generic
runtime/editor gaps that WordPress core blocks cannot model with stable,
editable Gutenberg markup. The Blocks Engine producer stays product-neutral: it
emits typed facts, diagnostics, and a `blocks-engine/wordpress-companion-plugin/v1`
payload under `source_reports.companion_plugin_payload`.
SSI owns WordPress runtime materialization: generated metadata blocks, provider
dependency checks, activation, and import diagnostics.

The generated theme and companion plugins are the terminal runtime artifact.
They contain their complete render, editor, style, and island implementations,
use WordPress core or explicitly materialized provider plugins only, and remain
functional after Static Site Importer and Blocks Engine are removed.

## Generated-theme runtime ownership

Generated-theme imports package generated blocks, metadata, audited renderers,
editor assets, preserved islands, form presentation, internal links, source-route
redirects and external metrics under `ssi-runtime/` in their generated theme.
`functions.php` loads `ssi-runtime/runtime.php` through WordPress's theme-file API.
The loader is also valid when the existing batch-bootstrap primitive includes it
from a subdirectory. Switching themes ends this runtime lifecycle.

Existing-theme imports keep their explicitly destination-owned plugin. They do
not write PHP into the destination site's existing theme. WooCommerce and Jetpack
remain independent provider dependencies; moving the SSI runtime does not replace
their entity storage or submission handling.

### Contract and security

The Blocks Engine producer contract is still
`blocks-engine/wordpress-companion-plugin/v1`. The producer name is not an
instruction to install a plugin. SSI selects the owner, independently of payload
fields such as `mu_plugin`. Both destinations reuse the content-only validator,
audited renderer dispatch, JSON-backed data wrappers and script dependency
manifests. No source-authored PHP is admitted.

### Optional runtime declarations

The form, interaction and commerce runtimes ship only when a producer declares
them. Every runtime payload, theme-owned or plugin-owned, must carry a
`runtime_features` list (`forms`, `interactions`, `commerce`); a payload without
it is rejected. The declarations come from the producers:

- The compile step declares the payload's own features: `interactions` when the
  plan's documents use core/tabs blocks or carry the capture-evidence
  member-login marker.
- A generated block may declare `runtime_features`; it counts only when that
  block ships.
- A provider adapter declares the runtime its documents need (`forms` for the
  Jetpack form adapter, `commerce` for WooCommerce adapters). The import path
  merges the selected adapters' declarations into the payload.

No content is searched for marker strings. The theme-owned package also keeps
only the generated blocks that a materialized document references. External
metrics and post-source routes ship when their payload data is present.

The theme package is composed into the resolved plan before mutable destination
preflight. Its writes use the existing conflict checks, hash verification,
reconciliation identities and rollback journal. Before editor admission, the
materializer rebuilds the package from validated data, verifies every projected
runtime file against the rebuilt bytes, journals and writes the package, then
registers the metadata blocks. Exact owner type and runtime path are required to
reuse a registered block name. This also applies to page-ready imports before
theme activation. The package remains independent of SSI and the compiler at
runtime. Receipts use `completed.theme_runtime`; exports identify the theme owner
under `provenance.materialized_from.runtime_owner`.

### Registration, refresh and export rules

- Preflight admits only pending block names from a validated destination runtime package. Persistence repeats admission against WordPress's actual block registry. Existing unknown-block, conflict and filesystem preflight checks still run.
- Runtime registration refreshes existing metadata/render declarations, removes stale registrations owned by the same destination, rejects foreign ownership and journals registration rollback.
- Generated callback configuration reads fresh declarations; repeated lifecycle registration does not overwrite existing registry entries. Classic projection recomposes the loader without duplicating previously composed runtime files.
- Export/reimport retains only local, materialized document-script references in page provenance and exports portable references to packaged script assets. Traversal, query, foreign and non-script targets are rejected.
- The exporter uses its theme-directory resolver, including the requested export theme's metric configuration, so standalone export stays deterministic without `get_stylesheet_directory`.

The disposable acceptance run that proves this lifecycle is described in [Runtime acceptance](../lab/runtime-acceptance.md#generated-theme-runtime-and-editor-companion-acceptance).

## Existing companion block contracts

Companion refresh accepts new blocks, additive attributes, authoring defaults, styles and implementation updates. Removing a registration or changing/removing an existing attribute schema triggers a saved-usage lookup before files are written. It parses candidate WordPress posts (including revisions, reusable blocks and template posts), then active theme templates and parts. Text mentions and block name prefixes are not treated as actual instances.

If an instance still uses that contract, refresh returns `static_site_importer_companion_saved_contract_changed` with the block name, changed attributes and a post/template reference. An unused schema may change. An unavailable or capped lookup returns `static_site_importer_companion_usage_unverified`. `overwrite` is not a migration of every saved instance, including revisions.

This check targets schema-driven data loss. JavaScript/save-function compatibility, default-value behavior and switching to another companion plugin remain separate concerns. Run `tests/companion-persistence.php` in a disposable WordPress site for the real multi-request regression and legitimate-refresh proof.

## Portable external metric bindings

Producer-declared WordPress.org metrics bind directly to native Paragraph and Heading text leaves. The generated companion carries fixed provider endpoints, validated configuration and source provenance, one-hour caching, per-request request deduplication, last-known-good fallback, editor refresh/detach controls, and runtime freshness receipts. Materialization receipts report the configured binding; after a frontend request, `static_site_importer_external_metric_receipts` records `fresh`, `stale`, `captured_fallback`, or `unresolved` with the fetch timestamp. Failed or partial aggregates never become zero. GitHub stars/forks remain unresolved until their separate bounded provider is implemented. See [the external metric runtime contract](../contracts/external-metric-runtime-v1.md).

## Companion payload seam

The existing seam is enough for first implementations:

- Blocks Engine emits `blocks-engine/wordpress-companion-plugin/v1` payloads under `source_reports.companion_plugin_payload`.
- SSI materializes that payload as a generated plugin dependency under `companion_plugins.dependencies`.
- Typed payload blocks write `block.json`, render files, and declared assets; WordPress registers them from their block directories so `editorScript`, `style`, `editorStyle`, and `viewScript` file references resolve normally.
- Typed payload blocks select producer-owned renderer capabilities by versioned identifier. SSI maps trusted capabilities to WordPress render templates through `static_site_importer_companion_renderers`; producer-authored PHP, unknown capabilities, and malformed registry entries remain invalid.
- Provider-backed features should continue to use SSI entity materializer adapters before falling back to a companion block.

## Candidate Blocks

### `blocks-engine/description-list`

Purpose: preserve editable paired term/definition semantics when authored `dt`/`dd` structure has no core block path.

Blocks Engine owns the canonical block name, direct `dl > (dt+ dd+)+` detection, grouped attributes, static `dl`/`dt`/`dd` serialization, editor behavior, and the typed payload. SSI preserves the declared canonical name and materializes its `block.json` plus declared assets only when Blocks Engine emits the payload.

Registry ownership: this is a `real_gutenberg_gap` with `no_core_block_path` in the incompatibility registry. Registry classification remains evidence only and never creates a companion plugin. The compiled typed payload is the sole materialization trigger.

### `ssi/<site>/svg-artwork`

Purpose: editable arbitrary SVG artwork whose DOM graph cannot be represented by `core/image` because it depends on inline `defs`, gradients, filters, masks, symbols, clip paths, ID references, or document-context styling.

Schema:

- `svg`: sanitized inline SVG string.
- `viewBox`: optional string copied from source or inferred from width/height.
- `title`: optional accessible title.
- `description`: optional accessible description.
- `preserveAspectRatio`: optional string.
- `sourceSelector`: diagnostic-only source selector.

Runtime ownership: the companion plugin server-renders sanitized SVG with `get_block_wrapper_attributes()`. Blocks Engine owns detection, sanitization facts, and the decision that `core/image` cannot preserve the source. SSI owns the final WordPress render and dependency diagnostic.

Provider integration: none. This is a true Gutenberg/runtime gap, not a provider-backed entity.

Acceptance criteria:

- Complex SVG DOM survives without `core/html` or data URI fallback.
- Unsafe elements, event handlers, and `javascript:` URLs are stripped before render.
- Editor loads the block without invalid-content warnings.
- Frontend and editor previews preserve dimensions, ID-reference paint, masks, gradients, and filters within fixture tolerance.
- Matrix registry maps `inline-svg-filter-gradient` to this block when recurrence and no-core-path gates are met.

### `ssi/<site>/commerce-control`

Purpose: purchase UI controls that require WooCommerce product/cart runtime rather than static button markup: add-to-cart buttons, quantity steppers, variation/option selectors, price/cart state, and cart counters.

Schema:

- `productRef`: object with `sourceSelector`, optional `sku`, optional `slug`, optional `productId` after SSI materialization.
- `controlType`: `add_to_cart`, `quantity`, `variation_selector`, `cart_counter`, or `checkout_link`.
- `label`: optional visible label.
- `quantity`: optional integer default.
- `options`: optional array of variation/choice descriptors.
- `fallbackMarkup`: optional sanitized static markup for missing-provider diagnostics only.

Runtime ownership: WooCommerce owns product/cart mutation. Blocks Engine detects commerce controls and product-grid facts. SSI maps products through the shop adapter, resolves product IDs, and renders WooCommerce-backed controls from the companion block only when Woo runtime is available.

Provider integration: required `shop` capability, default provider `woocommerce`. Missing WooCommerce remains a dependency failure unless explicitly waived. The block should not emulate cart mutation in custom JS.

Acceptance criteria:

- Detected product controls bind to materialized Woo products rather than inert static buttons.
- Missing WooCommerce produces existing commerce dependency diagnostics, not a silent static fallback.
- Quantity/add-to-cart actions update Woo cart state through Woo APIs.
- Product cards remain editable as layout/content while controls are provider-backed runtime islands.

### `ssi/<site>/runtime-island`

Purpose: bounded application JS interactions that cannot be rebuilt as native blocks or provider entities, while preserving source DOM targets and scoped first-party scripts.

Schema:

- `islandId`: stable hash from source selector/markup.
- `kind`: `control`, `canvas`, `template`, `widget`, or `script_target`.
- `markup`: sanitized bounded source markup.
- `scripts`: array of carried script handles or relative asset paths.
- `runtimeRequirement`: `client_script_execution`, `canvas_api`, or a future generic requirement.
- `sourceSelector`: source selector used by runtime parity diagnostics.

Runtime ownership: the companion plugin renders the markup and enqueues only the scoped script assets when the block renders. Blocks Engine owns runtime-island detection and the `runtime-island-package/v1` facts. SSI owns mapping those facts into the companion payload and reporting carried runtime as theme-independent.

Provider integration: none by default. Provider-owned behavior should use a provider block instead.

Acceptance criteria:

- First-party scripts with required DOM targets are materialized or enqueued by the companion plugin.
- Telemetry/analytics scripts remain droppable and do not create blocks.
- Runtime dependency parity no longer reports missing script targets for carried islands.
- Scripts enqueue only on pages where the block renders.
- The block remains bounded: no full-page app shells unless the whole source page is explicitly classified as an application fixture.

### `ssi/<site>/provider-form`

Purpose: form shell for source forms that Jetpack mapping cannot fully represent but that still have mappable provider semantics.

Schema:

- `formRef`: object with `sourceSelector` and optional provider form ID after SSI materialization.
- `provider`: `jetpack` by default, filterable through SSI form capability adapters.
- `fields`: normalized source controls with `name`, `type`, `label`, `required`, and `options`.
- `submitLabel`: optional string.
- `successMessage`: optional string.
- `fallbackMarkup`: optional sanitized static markup for missing-provider diagnostics only.

Runtime ownership: the selected form provider owns submission, validation, spam handling, and storage. SSI owns adapter selection and post-content grafting. A companion form block is only for provider shell cases that cannot be expressed by the provider's native block output.

Provider integration: required `form` capability, default provider `jetpack`, filterable via existing SSI materializer adapters.

Acceptance criteria:

- Jetpack-mappable forms continue to materialize as Jetpack blocks/markup without companion blocks.
- Unmappable controls produce actionable form diagnostics instead of pretending feature parity.
- Provider availability is reported through existing dependency rows.
- The block never implements a custom submission backend when a provider is selected.

## Build Order

`blocks-engine/description-list` is the first typed core-gap implementation. Build `svg-artwork` next.

Reasons:

- Description List proves demand-driven typed payload materialization with a bounded semantic structure and no provider dependency.
- SVG artwork is the next clean true Gutenberg gap: no provider dependency and no cart/submission semantics.
- The registry already identifies `inline-svg-filter-gradient` as a strong candidate.
- Blocks Engine already distinguishes native-image-compatible SVGs from SVGs requiring inline document context, so the first implementation can be narrow.
- It reduces current fixture blockers caused by complex SVG artwork falling back to `core/html` or data URI preservation while keeping the result editable and dynamic.

After `svg-artwork`, build `commerce-control`, because Woo product materialization already exists and the remaining gap is binding detected controls to product/cart runtime. `runtime-island` should follow once scoped script packaging into companion payload is proven. `provider-form` should be last unless Jetpack evidence shows repeated unmappable-but-provider-capable shells, because existing Jetpack form materialization should remain preferred.

## Diagnostic Policy

- `custom-block-candidate`: use when the pattern has no core block path, no provider owns the runtime, and recurrence clears the registry threshold.
- `runtime-island`: use when preserving bounded DOM plus scoped script execution is the honest result.
- `transformer_gap`: use when Blocks Engine can emit better native/core markup and no companion block should exist.

Companion blocks are not a catch-all. Each one needs a typed schema, source diagnostics, runtime owner, provider decision, and acceptance evidence from the fixture matrix before promotion.
