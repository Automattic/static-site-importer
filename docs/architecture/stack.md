# Architecture stack

How the conversion stack is split, which layer owns what, and the plan boundary between Blocks Engine and SSI. The contributor-facing ownership rules are in [CONTRIBUTING.md](../../CONTRIBUTING.md#owning-layer-rules).

## Layers

Static Site Importer is the WordPress materialization layer for static website inputs. It accepts two related shapes:

- Static source imports: an HTML entry file, pasted HTML document, public HTML URL, bounded public static-site collection, direct HTML upload, or ZIP source tree.
- Generated website artifacts: a `blocks-engine/php-transformer/site-artifact/v1` bundle emitted by website generation or browser runtimes.

The conversion stack is split by responsibility:

- **Static Site Importer** owns WordPress intake, safety checks, page/theme creation, asset placement, import reports, quality gates, and intentional block or classic theme materialization.
- **Blocks Engine PHP transformer** owns the generic `ArtifactCompiler`, its diagnostics, and the `source_reports.wordpress_site_plan` v3 output. SSI materializes that plan into WordPress and returns the receipt and import report.

- **Data Liberation Agent** (or another capture producer) owns capture: which routes, documents, assets and evidence exist in a website artifact.

## Where Homeboy fits

[Homeboy](https://github.com/Extra-Chill/homeboy) is the project's automation tool. It is not part of the plugin or of the conversion stack: an import never calls it, and the plugin ships none of it.

| Area | Homeboy does | This repository or its tools decide |
|---|---|---|
| CI | Runs the lint and test gates on every pull request. | Which tests exist (`test-manifest.json`) and what they assert. |
| Releases | Versions, changelog, tags and the release ZIP, from `homeboy.json`. | When dependencies move, and the import gate a release must pass. |
| [Fixture matrix](../lab/fixture-matrix.md) | Installs the rig, places the run locally or on a Lab runner, and stores its results. | The fixtures' checks, thresholds and what counts as solved. |
| [Import loop](../lab/import-loop-reference.md#automating-the-loop-with-homeboy) | Can run the whole loop unattended, with coding agents making the fixes. | What is measured, which repository owns a finding, and whether a fix is accepted. |

WP Codebox, not Homeboy, creates the disposable WordPress sites for the matrix.

**You don't need Homeboy** to use the plugin, run `npm test`, work through the import loop by hand with released packages, or [run the matrix script directly](../lab/fixture-matrix.md#running-the-bench-script-directly). **You need it** to run the lint gate locally, build a development package, use the matrix wrapper, run the unattended loop, or release.

## Dependency direction

This plugin owns static-site and website-artifact import workflows plus generated WordPress artifacts. [Blocks Engine PHP transformer](https://github.com/Automattic/blocks-engine/tree/trunk/php-transformer) owns generic artifact compilation and emits `source_reports.wordpress_site_plan` using `blocks-engine/wordpress-site-plan/v3`; SSI materializes that plan and records its receipt.

The intended dependency direction is:

```text
Static Site Importer -> Blocks Engine PHP transformer
```

SSI import reports record `blocks_engine.transformer` provenance and `blocks_engine.wordpress_site_plan`; they do not project compiled-site or materialization-plan v1 payloads. Blocks Engine schemas are the active wire contract; SSI should not call lower-level converter packages directly or re-derive semantic page-route intent when the transformer supplies it.

SSI requires `automattic/blocks-engine-php-transformer` from Packagist, in any stable release below 1.0. The committed Composer lockfile records the exact version and immutable source reference used in SSI releases; the Figma transformer (`automattic/blocks-engine-figma-transformer`) uses an exact archive tag. At runtime SSI loads the transformer from `vendor/` and compiles with `new ArtifactCompiler()->compile()`. Theme export still calls `blocks_engine_php_transformer_convert_format()`.

## Canonical site plans

`static-site-importer/materialize-wordpress-site-plan` is the generic plan-only boundary for a `blocks-engine/wordpress-site-plan/v3` produced by Blocks Engine. SSI calls the package's canonical validator and resolver, then owns WordPress/filesystem preflight, materialization, reconciliation, and the `static-site-importer/materialization-receipt/v2` response. Plan, report, classic handoff, and receipt bindings use the producer's `blocks-engine/wordpress-site-plan-identity/v1`; the materializer keeps its `prepared_resolved_projection_hash` separate for prepare-to-write TOCTOU detection. It accepts no source HTML or transformer result envelope.

For an isolated runtime matrix, invoke the ability with `plan`, `slug`, and optional `overwrite`, or use:

```bash
wp static-site-importer materialize-wordpress-site-plan --plan=/path/to/plan.json --slug=generated-site
```

## Runtime package profiles

### Adapter runtimes

An entity adapter can declare `runtime.class` (a class with a static `register()` method) and, if it is not already loaded, `runtime.source`. The registry dispatches these in adapter order without checking whether the provider was selected for an import. Registration defaults to after the layout hooks; `before_layout` and `companion_only` preserve the earlier Jetpack bootstrap and the generated-package-only metric hooks respectively.

A `runtime.companion` declaration names its `feature` and maps destination-relative `files` to trusted local sources. The package selects it from payload or block `runtime_features`, or from a populated `payload_key` for data-driven runtimes. File declarations can rename classes for the destination and request registration in the generated entrypoint. The same declarations drive package generation and unused-file reporting. Internal links and source routes are document runtimes rather than entity-provider runtimes, so their declarations are built in.

### Importer distribution profiles

`runtime-package-manifest.json` is the canonical package-composition contract for constrained or embedded WordPress runtimes. Consumers locate the manifest inside the normal plugin release, select a named profile, copy only matching relative paths, and fail if any declared `required_files` entry is absent. The contract is deployment-neutral: storage, archive transport, scheduling, and runtime infrastructure remain consumer concerns.

`website-artifact-import` remains the default release profile and provides the full artifact import, validation, WordPress site-plan materialization, and manifest-inspection abilities with all production Composer dependencies, including the Blocks Engine PHP and Figma transformers. `html-site-import` provides those same abilities for HTML string, file, URL, ZIP, and HTML website-artifact inputs while excluding Figma, optional Markdown conversion dependencies, and SSI's root Composer runtime. Select it for a development package with `npm run build:dev-package -- --runtime-profile html-site-import`; package consumers select the same name from `runtime-package-manifest.json`. Markdown and MDX inputs return an explicit unsupported-capability diagnostic in that reduced runtime. The immutable contract is also available from `static-site-importer/get-runtime-package-manifest` for runtime discovery.

## Shared image and CSS background ownership

When one source image is used both in page markup and as a stylesheet background, Blocks Engine plans one theme asset write and rewrites both references to the same source token; `WordPressSitePlanResolver` resolves page tokens to the theme URI and CSS tokens relative to the stylesheet. SSI's Media Library materializer then copies page images into uploads and binds page markup to the attachment, leaving CSS and template chrome on the theme copy, so the image is stored twice. CSS backgrounds and template chrome are theme-owned assets by design.

The fix belongs to the plan/token/destination contract in Blocks Engine, not to a CSS search-and-replace or a post-resolution dedupe in SSI:

- Blocks Engine declares source identities and consumer roles (page/native media vs design-only); SSI chooses attachment ownership when it promotes a source to the Media Library, and CSS-only design assets stay theme-owned.
- SSI creates or reuses the attachment once, journals it, and supplies a per-token destination before final publication; Blocks Engine resolves every consumer (markup, block attributes, templates, stylesheet `url()`, editor styles, runtime declarations) through it and omits the relocated theme write.
- WordPress-generated responsive sizes are legitimate derivatives, not duplicates.

`tests/fixtures/shared-image-background/` (one 32 × 32 PNG used in an `<img>` and a stylesheet background) and `tools/probe-shared-image-ownership.php` characterize the current behaviour through the real installed compiler and resolver. The probe is not a failing-then-passing regression.
