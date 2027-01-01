# Client script policy

What happens to source JavaScript during import, and the only opt-in that preserves it.

## Policies

Every artifact is passed through `client_script_policy` before Blocks Engine compilation and WordPress materialization. The default is `inert`: SSI removes executable inline, local, remote, module, telemetry, and `data:` script markup, removes bundled JavaScript assets, and records each disposition in `import_report.client_script_policy`. JSON data scripts are quarantined in the report and are not emitted into the generated site.

When a dropped inline script selects the `id` of a body element that is empty in the source HTML, its `dropped` row lists that selector in `content_targets`. Selects means a `getElementById()` argument or a `#id` in a `querySelector()`, `querySelectorAll()`, `$()` or `jQuery()` selector, outside block comments, whole-line `//` comments and quoted attribute values (`a[href="#top"]` selects the link). A `//` comment after code on the same line is still read, because telling it from a URL takes a JavaScript parser. Empty means no child element, no text and no media source (`src`, `srcset`, `srcdoc`, `poster`, `data`); `input`, `textarea`, links and breaks are skipped (an empty `select` a script fills is reported). The import report then adds one `static_site_importer_script_content_dropped` warning per element and page, as a `degraded_unit` loss: the element imports without whatever the script put there. The rule does not read what the script does with the element, so a script that only toggles or listens on an empty element (a modal backdrop, a preloader) is reported too. The finding is report-only; the policy is unchanged.

`isolated_preview` is the sole preservation opt-in. It requires an explicit `client_script_provenance` object with a non-empty `ref` and a runtime isolation assertion. It is intended only for an isolated disposable preview runtime. Preserved scripts remain `untrusted_imported_code`; artifact carriage, local paths, and source type never establish trust. Current-site REST imports forcibly use `inert`. Existing `include_scripts` URL collection callers no longer preserve scripts; callers must request `script_policy: isolated_preview`, supply provenance, and run only in an isolated preview environment.

`conversion: "original_html"` does not apply this policy. It [keeps the design's scripts](../guides/original-html.md#scripts) on every entry point, REST included, and requires a user with `unfiltered_html`.

Reference-backed HTML (a file carrying a `payload_reference` instead of inline content) is read through the run's payload reader and filtered like inline HTML; the filtered text replaces the reference. Under `inert`, a reference-backed document that cannot be read and verified is dropped with an `unreadable_document` row instead of reaching compilation unfiltered.

A capture box-tree sidecar (`box-tree/**.json`) binds its geometry to one document by `source_path` and the SHA-256 of the captured bytes, and Blocks Engine loads it only when that digest matches the document it compiles. When the policy (or the unproven-script drop below, capture image intake, or [deferred media intake](../guides/deferred-media.md)) rewrites a document, the sidecar whose `source_hash` names the exact bytes SSI read is rebound to the rewritten bytes (`Static_Site_Importer_Box_Tree_Binding`). Capture node ids are attributes the rewrite keeps, so the evidence still names the same elements and the evidence-guarded wrapper folds receive it. A sidecar that never matched the captured bytes is left stale.

## Active documents other than HTML

Theme assets, companion assets and Media Library uploads are static files the web server serves from the site's origin, so a browser opening one runs whatever active document it is. Content admission (`Static_Site_Importer_Content_Policy::admit_artifact()`) therefore publishes no active document, for inline, base64, reference-backed and URL-collected files alike:

- SVG is sanitized with [enshrined/svg-sanitize](https://github.com/darylldoyle/svg-sanitizer), not dropped: shapes, paints, gradients, masks, `currentColor` and internal `#id` references stay; `script`, `foreignObject` and other non-SVG elements, `on*` attributes, script-scheme and remote references, DTDs and processing instructions go. An SVG the sanitizer leaves unchanged keeps its exact bytes. A changed SVG replaces the source inline and is reported as `static_site_importer_svg_active_content_removed` (`degraded_unit`); capture records that named the source bytes follow the sanitized file. An SVG that cannot be parsed is skipped with `static_site_importer_non_static_file_skipped` and reason `svg_unsanitizable` (or `svg_sanitizer_unavailable` when the library is missing).
- XML documents (`.xml`, and `.xsl`, `.xslt`, `.xhtml`, `.xht`, which are not admitted at all) are skipped with reason `active_markup_document`. Nothing in an import consumes them.

Every write onto the site origin checks again (`Static_Site_Importer_Inert_Asset_Policy::published_bytes()`): theme and companion writes publish an SVG only as its inert sanitization and refuse an XML document, and Media Library uploads carry only sanitized SVG. Captured inline SVG icons on form buttons pass the portable inline-SVG admission and the same sanitizer; markup with comments or CDATA is emitted as its sanitized serialization, and a sanitized or dropped icon is recorded as a form control loss (`inline_svg_icon_sanitized`, `inline_svg_icon_dropped`).

These files are served by the web server, not by PHP, so SSI has no response on which to add a `Content-Security-Policy: sandbox` header; the protection is in the bytes it publishes.

## Unproven dynamic client asset references

Blocks Engine marks a plan `reference_semantics.dynamic_client_assets.status = not_proven` when a preserved local script builds asset URLs at runtime (dynamic imports, script injection, runtime URL construction), because those references cannot be proven against the theme's asset surface. By default SSI fails closed: destination preparation rejects the unproven plan with the canonical reason code.

Callers can opt into treating unproven references as a reported loss with `require_proven_dynamic_client_assets => false` (CLI: `--allow-unproven-dynamic-client-assets`). SSI then drops exactly the unprovable scripts from the artifact, strips their `<script>` tags and script preloads, recompiles a proven plan, and records one typed `unproven_dynamic` row per unproven reference (script path, referencing document, `src`, and `sha256`) in the `client_script_policy.dropped` report section the materialization receipt projects. Proven scripts and all non-script files are untouched.

On WP-CLI that flag belongs to `validate-artifact`; `import` callers set `require_proven_dynamic_client_assets: false` in the `--request` JSON. Theme-owned runtime scripts in generated themes follow the [generated runtime rules](companion-blocks.md#generated-theme-runtime-ownership).
