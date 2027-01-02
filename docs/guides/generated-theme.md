# Generated theme shape

What an import writes: native WordPress pages, a generated block theme (or a managed classic theme), navigation entities, synced patterns and a theme screenshot.

## Pages and theme ownership

Imported pages remain WordPress pages for routing, titles, front-page assignment, editor visibility, and body content edits. Their imported body layouts live on the page posts as block markup in `post_content`. The generated block theme owns shared header/footer parts, optional background decoration, frontend/editor styles, scripts, and template wrappers that render page bodies through `core/post-content`; the generic `templates/page.html` stays the fallback for pages created after import.

- Local `.html` links are rewritten to the imported pages' native permalinks.
- `index.html` becomes the `home` page slug and, when the import activates the theme, the site's static front page. Without an `index.html`, pages are still imported but `page_on_front` is not assigned.
- Nested shared chrome references stay at their original positions inside page-owned layout containers. One template part owns the shared content while its occurrences preserve authored containment and order.
- The theme is named from the resolved imported site title unless the caller supplies `name`/`slug`; see [Site identity](site-identity.md).

## Block theme directory

An import writes a conventional block theme directory under `wp-content/themes/<slug>/`:

```text
<slug>/
  style.css
  functions.php
  theme.json
  screenshot.png          # only when the artifact carries site-preview.png
  assets/site.js          # only when the source has preserved inline JS
  parts/header.html
  parts/footer.html
  templates/front-page.html
  templates/index.html
  templates/page.html
  templates/page-<page>.html
  patterns/page-<page>.php
  ssi-runtime/            # only when generated blocks or runtimes are needed
```

- `style.css` and `theme.json` are plan-owned writes from Blocks Engine (`ThemeJsonProjection` and stylesheet assets). SSI materializes those files rather than re-deriving palettes from `:root`.
- `functions.php` enqueues frontend styles, editor styles, and optional generated `assets/site.js`, and loads `ssi-runtime/runtime.php` when present ([companion blocks and the generated runtime](../architecture/companion-blocks.md)).
- Shared chrome is stored in `parts/header.html` and, when present in the source, `parts/footer.html`.
- Generated templates are lightweight block-theme wrappers: header template part, imported background decoration, `core/post-content`, and optional footer template part.
- Page patterns are reusable/reference copies of each converted page body; they are not the primary storage for imported page content.

## Editing imported HTML sections

On WordPress 7.1 and later, click visible text to type directly in the canvas, including link and button labels. You can edit text on either side of an inline icon without removing it. The block toolbar’s **Select element in this section** icon gives keyboard access. Selecting a link exposes **Edit link** (also Ctrl/Cmd+K while typing in the link); selecting a picture exposes **Replace** and **Alternative text**. Enter or leaving the text commits it as one undo step; Escape cancels. Native inner blocks keep their own controls. In-place editing is offered only to users with `unfiltered_html`.

The generated theme ships this editor in `ssi-runtime/` only when a materialized document contains a Custom HTML block with visible raw HTML. It does not need the importer at runtime. For imports into a regular existing theme, the generated companion plugin carries the same editor without writing to that theme. Edits patch source ranges rather than rebuilding markup from the canvas. Use core’s **Edit code** for closed elements such as embeds, or branches whose source ranges cannot be matched without guessing. Replacing an image clears the old responsive source attributes but keeps the authored dimensions, classes, and crop styles.

The generated theme loads the imported editor styles and removes the extra Custom HTML selection-box spacing and width cap in flow layouts. Parity is measured within the content area, not against the editor chrome. The editor cannot reproduce arbitrary frontend JavaScript, runtime body classes, ancestor or direct-child selectors that depend on a different wrapper tree (including native block slots), or intentionally constrained template layouts. Source styles that depend on those conditions may need a separate editor rule.

## Navigation

- SSI creates deterministic `wp_navigation` posts for supported header/footer navigation and references them from generated template parts.
- It consumes producer-owned `explicit_refs/v1` navigation references, validates all declarations before writes, and binds IDs before page persistence. Full destinations, submenu structure and authored item presentation stay producer-owned; SSI performs no inline-menu signature matching.
- Navigation uses explicit post-type reconciliation, participates in rollback, and is reported in `materialization_receipt.completed.navigation_entities`.
- Navigation persistence is limited to shapes Blocks Engine can declare without guessing. See [Runtime acceptance](../lab/runtime-acceptance.md#shared-chrome-producerconsumer-acceptance) for the shared-chrome contract.

## Synced patterns

Each producer-declared `synced_patterns` entity (`explicit_refs/v1`) is persisted as one synced `wp_block`, reconciled by identity on reimport, and every `{{wordpress-site-plan:pattern:…}}` `core/block` ref is replaced with its post ID. Runtime entity bindings addressed to a pattern's `source_path` apply inside the pattern, an owner-edited pattern is not overwritten, and patterns are reported in `materialization_receipt.completed.synced_patterns`.

## Managed classic themes

`theme_materialization` is an explicit import option. Its default is `block`, preserving the existing editable block-theme projection.

`classic` is a managed classic-theme strategy. SSI derives render-neutral fragments from the already normalized artifact after the content and client-script policies run, then uses the compiler's canonical plan only for routes, asset destinations, WordPress entities, dependencies, and reconciliation. It does not reconstruct HTML from block markup.

Classic pages retain static runtime fallbacks while the established dependency/entity lifecycle still runs. Classic bindings resolve canonical artifact DOM selectors with exact occurrence/cardinality checks. The projection writes inert placeholder tokens to `classic-pages.json` and adapter-owned render records to `classic-bindings.json`; fixed scaffold PHP interprets only those records. Artifact-authored shortcode text is never executed.

The SSI-owned scaffold is deterministic: templates, `style.css`, `classic-pages.json`, `classic-chrome.json`, and `classic-bindings.json`. Its PHP is fixed reviewed SSI source. Page/chrome HTML is sanitized data, never interpolated into generated PHP and never passed to broad shortcode evaluation. Artifact URLs and CSS are canonicalized before scheme policy checks, and unsafe values fail closed.

## Theme screenshot

A website artifact can carry a PNG named `site-preview.png` adjacent to its
entrypoint. Data Liberation produces this preview by rendering its portable
homepage at 1200 × 900, independently of optional full-page capture evidence.

SSI discovers the preview during artifact compilation and materializes its
bytes as `screenshot.png` at the generated theme root. Block and classic themes
use the same transactional preflight, conflict protection, file receipt, and
rollback path. Existing-theme destinations retain their own thumbnail.

Missing or invalid optional previews leave legacy imports supported. SSI accepts
PNG previews up to 10 MiB and 4096 × 4096; the producer supplies the recommended
1200 × 900 dimensions. Theme export carries the thumbnail back into the portable
artifact as `site-preview.png`, preserving it through reimport.

The preview depicts the portable artifact homepage. It is not evidence of the
final WordPress render or of visual parity.

Verification:

```sh
php tests/smoke-site-plan-materializer-templates.php
php tests/smoke-export-theme-ability.php
npm run test:runtime-package
```
