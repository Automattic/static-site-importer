# Static Site Importer documentation

Start with the [root README](../README.md) for what SSI does and how to run an import. Contributors should read [CONTRIBUTING.md](../CONTRIBUTING.md); coding agents should read [AGENTS.md](../AGENTS.md).

## Guides

How to use the importer.

- [WP-CLI](guides/cli.md): `wp static-site-importer import <path>`, the host contract; `import` sources, options, continuation and receipts, plus the other commands.
- [REST API and abilities](guides/rest.md): the `static-site-importer/import` ability, the REST routes, and URL, ZIP and local intake rules.
- [WooCommerce and commerce imports](guides/woocommerce.md): the generated store contract, WooCommerce dependency materialization and storefront readiness.
- [Existing-theme imports](guides/existing-theme-imports.md): importing pages into the active theme instead of generating one.
- [Multilingual imports](guides/multilingual-imports.md): declared translations through a TranslatePress provider.
- [Redirection and source URL continuity](guides/redirection.md): keeping old source URLs working with native Redirection rules.
- [Events Calendar](guides/events-calendar.md): migrating captured events into The Events Calendar.
- [Deferred media](guides/deferred-media.md): importing captures whose media is downloaded later, with `wp static-site-importer media`.
- [Site identity and default content](guides/site-identity.md): title, tagline, logo, icon, theme naming and seed-content cleanup.
- [Generated theme shape](guides/generated-theme.md): the pages, block or managed classic theme, navigation, synced patterns and screenshot an import writes.
- [Keeping a design's own HTML](guides/original-html.md): the `original_html` conversion, its theme, forms and scripts.
- [Website artifact export](guides/export.md): exporting a theme back to a portable website artifact.
- [Browser Playground demo](guides/playground-demo.md): the separate demo plugin and the Playground blueprint.

## Architecture

How the importer is built and who owns what.

- [Stack](architecture/stack.md): the capture, Blocks Engine and SSI layers, where Homeboy fits, canonical site plans, runtime package profiles and shared image ownership.
- [Product handoff contract](architecture/product-handoff-contract.md): the four envelopes from artifact to validated WordPress, owner readiness and current-runtime validation.
- [Route and metadata ownership](architecture/route-ownership.md): titles, descriptions, social images, language, and provider-owned source-page routes.
- [Companion blocks and the generated runtime](architecture/companion-blocks.md): when to generate a companion block, theme-owned runtimes, saved-contract protection and external metrics.
- [Forms and provider presentation](architecture/forms.md): form provider mapping, form style ownership and provider presentation destinations.
- [Client script policy](architecture/client-script-policy.md): the `inert` default, the `isolated_preview` opt-in and unproven dynamic client assets.
- [Content-only security boundary](architecture/content-only-security.md): what SSI admits, drops or rejects, and how server code is detected.
- [Import report and loss ledger](architecture/import-report.md): finding classification, acceptability, canonical fields and retained evidence.

## Contracts

Versioned machine-readable contracts. Schemas here are loaded by tests; do not move them.

- [Acceptance handoff v1](contracts/acceptance-handoff-v1.md) ([schema](contracts/acceptance-handoff-v1.schema.json)): the portable root for corpus quality admission.
- [Consent banner v1](contracts/consent-banner-v1.md): optional site-level consent banner evidence and intent.
- [External metric runtime v1](contracts/external-metric-runtime-v1.md): live WordPress.org metric bindings.
- [Image assets](contracts/image-assets.md): capture resource records mapped to attachments and verified theme files.
- [Outcome corpus v1 schema](contracts/outcome-corpus-v1.schema.json): the private outcome corpus manifest.
- [Owner handoff evidence v1](contracts/owner-handoff-evidence-v1.md) ([schema](contracts/owner-handoff-evidence-v1.schema.json)): post-materialization owner readiness.
- [Portable source v1](contracts/portable-source-v1.md) ([schema](contracts/portable-source-v1.schema.json)): the exact deployable payload transported to SSI.
- [Provider submission evidence v1](contracts/provider-submission-evidence-v1.md) ([schema](contracts/provider-submission-evidence-v1.schema.json)): evidence that a provider form submits.
- [Purchase device placement](contracts/purchase-device-placement.md): who emits add-to-cart bindings per purchase-box placement.
- [Solved-site promotion receipt v1](contracts/solved-site-promotion-receipt-v1.md) ([schema](contracts/solved-site-promotion-receipt-v1.schema.json)): the fail-closed decision that a candidate pair preserves every solved fixture.
- [Taxonomy archive materialization v1](contracts/taxonomy-archive-materialization-v1.md): materializing producer-declared taxonomy terms and archive routes.
- [Website artifact evidence](contracts/website-artifact-evidence.md): capture evidence names and `source-findings.json`.

## Lab

Measuring and improving import quality.

- [The import loop](lab/import-loop.md): capture, re-import, evaluate, reduce, file, fix and confirm, by hand.
- [Import loop reference](lab/import-loop-reference.md): how the checks measure, how the acceptance gate decides, and the Homeboy automation.
- [Fixture matrix](lab/fixture-matrix.md): runs the Blocks Engine corpus through the importer, and decides which fixtures are solved.
- [Outcome corpus](lab/outcome-corpus.md): the private outcome corpus and its runtime integration.
- [Runtime acceptance](lab/runtime-acceptance.md): the validation harness, JS block validation and every disposable-runtime acceptance runner.
- [Existing-runtime acceptance](lab/existing-runtime-acceptance.md): caller-owned acceptance against an existing WordPress runtime.
- [Host acceptance runtime](lab/host-acceptance-runtime.md): the published host acceptance API.
- [Figma acceptance provider](lab/fig-acceptance-provider.md): the Blocks Engine provider for the three-Fig fixture run.
- [Block theme scorecard](lab/block-theme-scorecard.md): the `block_theme_scorecard` report measuring the generated theme.
- [Commerce scorecard](lab/commerce-scorecard.md): the `commerce_scorecard` report grading a store import's catalog, templates and purchase flow.
- [Gutenberg incompatibility registry](lab/gutenberg-incompatibility-registry.md): recurring patterns core blocks cannot preserve, and when they earn a companion block.

## Other

- [Playground publication contract](playground/publication-contract.md): how the Playground blueprint and demo are published.
- [Playground agent prompt](playground/agent-prompt.md): a prompt that has a coding agent spawn a WordPress site from generated HTML.
- [Changelog](CHANGELOG.md): generated by Homeboy at release; do not edit by hand.
