# Block theme scorecard — phase 1

Issue: https://github.com/Automattic/static-site-importer/issues/2120 (including the measurements of two imported sites).

Every import report carries `block_theme_scorecard`. After materialization the diagnostic projection measures the generated theme and reads persisted route posts, using WordPress `parse_blocks`. The focused measurement class is read-only; callers supply source CSS, distinct-menu and existing editability/design-system evidence. A missing theme/parser is explicitly `not_measured`, never a synthetic pass.

Eleven check groups carry `measured`, `pass_threshold` and `status` (`pass`, `fail`, `not_measured`). The owner-handoff report card includes a table of the signals without changing its acceptance dimensions or quality gate. Thresholds are provisional, intentionally visible and not import admission policy. Gating comes in phase 2 after a fixture baseline.

Example section (one check shown):

```json
{
  "block_theme_scorecard": {
    "schema": "static-site-importer/block-theme-scorecard/v1",
    "gating": false,
    "checks": {
      "template_economy": {
        "measured": {
          "custom_template_count": 3,
          "distinct_template_structures": 2,
          "distinct_custom_template_structures": 1,
          "repeated_block_markup_bytes": 208
        },
        "pass_threshold": {
          "custom_templates_max": 1,
          "repeated_block_markup_bytes_max": 0
        },
        "status": "fail"
      }
    }
  }
}
```

Template fingerprints retain block names, hierarchy, layout type and tag name, ignoring text, IDs and other attributes. Repeated bytes count surplus copies of identical serialized subtrees across templates (largest repeated subtrees first), excluding whitespace and markup with no shorter shared form: references (template part, pattern, synced pattern, post content), blocks without settings, markup or inner blocks, and group or column containers that enclose the post content (the blocks beside the content still count). This avoids nested double counting. A copy in a default template is not counted either when a more specific template that falls back to it in the WordPress template hierarchy (`single-product` for `single-product-<slug>`) holds the same block and that block shows only the current item (see [below](#fields-of-the-current-item)). Navigation-shaped button rows are a heuristic (three or more children in `core/buttons`). Source CSS bytes reuse Blocks Engine's `unique_source_css_bytes`; unavailable source totals produce `not_measured` asset proportions rather than a zero denominator. Content totals sum metrics except nesting depth, which is the maximum across routes. In `content_quality.measured`, `routes`, `totals` and `worst_routes` expose both `inline_style_attributes` (the count used by `inline_style_attributes_per_route_max`) and `raw_inline_style_attributes` (all quoted style attributes, before exclusions). The gated count excludes inline `mark.has-inline-color` formats and styles on an `img` in a parsed `core/image` block only when every declaration matches that block's explicit `scale`, `width`, `height` or `aspectRatio` settings. Other inline styles, including group borders, still count. These exclusions do not change the raw count or the provisional threshold.

### Fields of the current item

A theme with a template for one product and the default for all others must show the title, photo, price and purchase form in both. `template_economy` leaves out the default's copy of such a block:

- The registered block type decides, not a list of block names: the block is rendered by the server, saves no markup, and asks for the current post, term or comment (`usesContext` holds `postId`, `termId` or `commentId`). A block that is not registered counts.
- Settings must hold no saved text, image or link. A text setting counts as saved text unless the block type limits it to fixed choices (`enum`) or it only chooses appearance (`PRESENTATION_SETTINGS`). A setting that names a fixed item (`productId`) also counts.
- A group or column around such blocks is left out with them when it shows nothing else. With a saved paragraph, image, link, button or background image inside, the whole group counts, as any repeated subtree does.
- Fields inside a Query Loop or product collection show listed items, so they count. So does a navigation block: its links are saved.
- Copies in two specific templates, or in two templates where neither falls back to the other, count.

`measured.current_item_copies` lists the copies left out, by default template and MD5 of the serialized block. It is present only when there are any, and the report card's table omits it. `lab/import-loop/template-economy.mjs`, which recounts from the theme's files without a block registry, uses this list instead of repeating the rule.

`template_hierarchy` maps each source route to a page type from the site plan: the plan page's post type, the taxonomy archives bound to native terms, and the posts index WordPress serves natively (a route the plan does not name is a page). A commerce provider removes its store page types (WooCommerce: product pages, product category, tag and brand archives, and the shop page), which the [commerce scorecard](commerce-scorecard.md)'s `template_coverage` grades, so each is measured once. It resolves each route through WordPress's template hierarchy against the theme's templates (and plugin-registered templates) and reports, per page type served only by a generic fallback (`index`, or `single`), `{ page_type, routes, expected, resolved }` in `uncovered_page_types`.

`templates_missing_shell` exempts a template from a shell area when the site plan excludes it from that area's part (`placement.excluded_template_slugs`), or when every imported route the template serves (its assigned page template, or its `page-{slug}` / `single-{type}-{slug}` template) is one the plan's shell extraction reports as `missing` that area: a page with no header or footer in its source must not gain one. Generic templates (`page`, `index`) stay required. `duplicated_parts_by_route` lists a header or footer part whose markup a route's content repeats. Any other part (markup several templates share) is listed only where the route's own template renders it too, so a visitor would see it twice. `shared_shell` also fails a page that carries its own header or footer landmark (`page_shell_landmarks`: a `tagName` header/footer block outside `article`, `section`, `aside`, `main` and `nav`; a header that holds the page title, a level-1 heading, and no navigation, page list, home link, site logo or site title introduces the page and is content). A page's content is measured where its template renders it: when the template that serves the route (the front page's `front-page`, then the assigned template, `page-{slug}` / `single-{type}-{slug}` and the generic fallbacks) places `post-content` inside `main` or sectioning content, the page's landmarks are that section's, not the site shell's. `retained_shell_areas` confirms a retention diagnostic only with header, footer or nav blocks that two or more routes carry under the same rule. A header built from plain boxes has no such block. When the theme has no header part, the same saved menu (a navigation block's `ref`) in the content of two or more routes the diagnostic lists as header sources also confirms it, outside `article`, `section`, `aside`, `main` and `footer`. One page alone has nothing to share. A landmark the capture saw unrendered at rest is page content, not a site shell landmark: the capture's box tree (`box-tree/*.json`, bound to the document's bytes) records `display: none` on the source `<header>` or `<footer>` or an ancestor in every captured viewport, as for an app view or panel a script reveals later. The import records each such landmark's text fingerprint (its text without whitespace; Blocks Engine drops capture node ids from blocks), and the scorecard skips a landmark block with the same area and fingerprint, reporting it in `unrendered_page_landmarks`. A landmark rendered in any viewport still counts, and so does a hidden one whose text matches a header or footer part, a hidden copy of the site shell. `theme_json` uses the same evidence for buttons: a page's `core/button` whose text matches a source link or button that never renders needs no button style and is reported in `unrendered_buttons`; a rendered one still does. A button in a template or template part is skipped, and reported under its file, only when every template that places it serves imported routes and all of those routes record the same button as unrendered. For a page without a box tree, the page's own stylesheets are the evidence: an unconditional `display: none !important` on the element or an ancestor that no other important `display` can undo. A label that a rendered link or button on the page shares is not evidence. `navigation` also fails a navigation block without a `ref` (`navigation_blocks_without_ref`) and a `ref` that names no saved `wp_navigation` menu (`unsaved_navigation_refs`, measured on import). `design_tokens` also limits literal block color, border color and font values to 10% of block style values (`literal_style_share`; preset slugs and `var:preset|` references are presets, CSS-wide keywords count as neither), the limit `lab/import-loop/calibrate.mjs` sets just past developer themes.

`theme_metadata` always measures the required `style.css` headers and fails if any are missing or empty; otherwise, when the artifact has no `site-preview.png`, it reports `not_measured` for the missing screenshot evidence.

`design_scale` measures the design system an owner picks from: at most 12 palette colors and 10 font sizes, none named by a CSS formula (`formula_name_count`). `design_tokens` measures whether blocks use the presets; this measures whether the presets are a usable set. These limits and `proportionate_assets`' 8 KB `functions.php` limit sit just past the maximum `lab/import-loop/calibrate.mjs` measures across Ipsum, Twenty Twenty-Five, Twenty Twenty-Four, Ollie and Frost (11 colors, 9 font sizes, 6.4 KB).

`class_naming` counts engine classes by origin, not spelling: internal `be-*` and `blocks-engine-*` classes, plus every class the site plan's `published_class_names` map says the compiler renamed into the theme's namespace (`renamed_engine_class_tokens`, included in `engine_class_tokens`). An authored class that happens to share the namespace is not counted. Like every check, it is report-only and never fails an import.

## How the import loop uses it

`content_quality` allows no custom blocks. Blocks of Jetpack and WooCommerce, which run an imported site's forms and shop, are not custom: they are counted as `provider_block_count`, without a limit. Blocks of any other namespace, including generated ones, count as custom.

The scorecard measures; the import loop decides. `lab/import-loop/checks.mjs` reads each failing check's finding packet from the import report and reports it as `theme_scorecard_<check>`. The loop treats every check as a blocker except `content_quality` (it restates the loop's editor checks) and `proportionate_assets` (its shipped-CSS ratio is provisional; the loop's `theme_css_weight` measures the CSS each route loads), `class_naming` and `design_scale` (engine-wide design choices, not per-site defects), which are advisory. The loop no longer measures these properties itself; see [import-loop.md](import-loop-reference.md#what-evaluation-measures).

`theme_json` requires `settings.appearanceTools`, which turns on the editor's margin, padding, border, line height, link color and position controls. It reports `settings.layout.contentSize` and `wideSize` without requiring them.
