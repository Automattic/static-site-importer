# Import report and loss ledger

What the import report and materialization receipt contain, how every finding is classified, and what evidence is retained. Quality gates in the report are report-only: they never reject a materialized import.

## Loss ledger

The import report records each finding once, with a loss class and an acceptability. Classes come from `Static_Site_Importer_Diagnostic_Loss_Classes`. Producers report their own losses through `website/source-findings.json` ([`contracts/website-artifact-evidence.md`](../contracts/website-artifact-evidence.md)).

| Acceptability | Loss classes | Meaning |
|---|---|---|
| `acceptable_conversion` | `native_conversion`, `editable_approximation` | Converted to editable blocks. |
| `acceptable_preservation` | `preserved_runtime_island` | Preserved as a bounded runtime island. |
| `accepted_reported_loss` | `page_compile_omitted`, `degraded_unit`, `omitted_unit` | A producer hit a representability limit confined to one unit. The import completes and the loss is reported. |
| `unacceptable_imported_output_defect` | `unsupported_loss`, `importer_materialization_bug`, `unrecognized_loss_class` | The imported output is defective. |

Degrade codes SSI and Blocks Engine own are classified by code, before any explicit `loss_class`, contract repair lane or heuristic. `unit` and `owning_layer` fill in only when the producer row names none. Other producers' rows carry their own `loss_class`, `unit` and `owning_layer` (see source findings below):

| Code | Loss class | Unit | Owning layer |
|---|---|---|---|
| `page_compile_omitted` | `page_compile_omitted` | `page` | `blocks-engine` |
| `editability_policy_degraded` | `degraded_unit` | `page` | `blocks-engine` |
| `html_include_budget_exceeded` | `degraded_unit` | `page` | `blocks-engine` |
| `html_include_directive_ignored` | `degraded_unit` | `page` | `blocks-engine` |
| `glyph_color_undecodable` | `degraded_unit` | `item` | `blocks-engine` |
| `wordpress_site_plan_unresolved_navigation_link` | `degraded_unit` | `item` | `blocks-engine` |
| `runtime_dependency_target_missing` | `degraded_unit` | `block` | `blocks-engine` |
| `wordpress_site_plan_colliding_asset_target` | `degraded_unit` | `asset` | `blocks-engine` |
| `wordpress_site_plan_omitted_link_declaration` | `omitted_unit` | `item` | `blocks-engine` |
| `runtime_entity_dropped` | `omitted_unit` | `item` | `blocks-engine` |
| `runtime_declaration_dropped` | `omitted_unit` | `declaration` | `blocks-engine` |
| `runtime_entity_binding_unanchored` | `omitted_unit` | `binding` | `blocks-engine` |
| `runtime_form_graph_rejected` | `omitted_unit` | `item` | `blocks-engine` |
| `runtime_declaration_rejected` | `degraded_unit` | `item` | `blocks-engine` |
| `document_head_attribute_dropped` | `omitted_unit` | `item` | `blocks-engine` |
| `document_head_element_dropped` | `omitted_unit` | `item` | `blocks-engine` |
| `static_site_importer_non_static_file_skipped` | `omitted_unit` | `file` | `static-site-importer` |
| `static_site_importer_non_static_page_dropped` | `omitted_unit` | `page` | `static-site-importer` |
| `static_site_importer_svg_active_content_removed` | `degraded_unit` | `file` | `static-site-importer` |
| `static_site_importer_script_content_dropped` | `degraded_unit` | `block` | `static-site-importer` |
| `static_site_importer_archive_entry_skipped` | `omitted_unit` | `file` | `static-site-importer` |
| `static_site_importer_capture_report_skipped` | `omitted_unit` | `report` | `static-site-importer` |
| `static_site_importer_url_route_omitted` | `omitted_unit` | `route` | `static-site-importer` |
| `font_face_unavailable` | `omitted_unit` | `asset` | `static-site-importer` |
| `font_producer_source_unavailable` | `omitted_unit` | `asset` | `static-site-importer` |
| `provider_purchase_action_omitted` | `omitted_unit` | `control` | `static-site-importer` |
| `overlapping_provider_binding` | `omitted_unit` | `control` | `static-site-importer` |
| `original_html_article_lists_fixed` | `degraded_unit` | `site` | `blocks-engine` |
| `original_html_article_unclear` | `degraded_unit` | `page` | `blocks-engine` |
| `original_html_articles_undated` | `degraded_unit` | `page` | `blocks-engine` |
| `original_html_base_address_ignored` | `degraded_unit` | `page` | `blocks-engine` |
| `original_html_fields_without_form` | `degraded_unit` | `item` | `blocks-engine` |
| `original_html_form_left_alone` | `degraded_unit` | `item` | `blocks-engine` |
| `original_html_form_notice_to_check` | `degraded_unit` | `item` | `blocks-engine` |
| `original_html_form_own_ending_left_out` | `degraded_unit` | `item` | `blocks-engine` |
| `original_html_form_server_missing` | `degraded_unit` | `item` | `blocks-engine` |
| `original_html_form_with_upload_not_sent` | `degraded_unit` | `item` | `blocks-engine` |
| `original_html_page_drawn_by_script` | `degraded_unit` | `page` | `blocks-engine` |
| `static_site_importer_original_html_article_kept_as_page` | `degraded_unit` | `page` | `static-site-importer` |
| `static_site_importer_original_html_forms_not_connected` | `degraded_unit` | `item` | `static-site-importer` |
| `static_site_importer_original_html_icon_only_in_theme` | `degraded_unit` | `asset` | `static-site-importer` |
| `static_site_importer_original_html_unavailable` | `degraded_unit` | `site` | `static-site-importer` |
| `omitted_artifact_files`, `omitted_artifact_file` | `omitted_unit` | `file` | `blocks-engine` |

A source form a provider replaced on the persisted page (`fallback_resolution.state` `resolved_by_provider`, receipt role `form` or `order_lookup`) keeps its `html_form_fallback` row for audit, but the row is reported as a conversion: severity `info`, loss class and repair bucket `native_conversion`, and a message that says the provider replaced the form with a WordPress block. The message does not say the form works yet: setup that is still needed, such as a payment account for donations, is in the form's `handoff_items`. It does not count as a warning.

A finalized import reports `<provider>_missing` once per registered provider when declared import intent has an unavailable, unwaived adapter dependency. Inactive plugins that the import does not use do not fail this gate. `commerce_dependency_failures` remains a legacy report field, and `companion_plugin_missing` remains separate because generated companions belong to the import, not to provider adapters.

`degraded_unit` keeps the unit with reduced fidelity; `omitted_unit` removes it from the import. Blocks Engine's file-drop codes (`file_limit_exceeded`, `artifact_file_too_large`, `artifact_total_too_large`, and the aggregate `artifact_inputs_rejected`) are re-owned as `omitted_artifact_files` / `omitted_artifact_file`; the rest of the site imports, and `dropped_artifact_files` stays a quality failure reason without rejecting the materialized import. A `page_compile_omitted` page (a representability throw, a stalled compile worker, or the import deadline) is absent from the imported site, so it fails the quality gate with failure reason `page_compile_omitted`, counted as `omitted_page_count` and by the `omitted_pages` validation gate; `source_documents.total_count` counts it as a source document and `source_documents.omitted_documents` names it. The rest of the site still imports. A caller that accepts a partial site sets `allow_omitted_pages: true` (CLI `--allow-omitted-pages`): the omission stays a reported loss and does not fail the gate. A `font_face_unavailable` row carries a `resolution` of `dropped` (the theme uses its fallback font) or `remote_import_retained` (the source's Google stylesheet is kept as an `@import`). A `provider_purchase_action_omitted` row names a control beside a formless purchase region's producer-marked cart action (`controls[].purchase_action`) that WooCommerce's add-to-cart form has no counterpart for, such as a direct-checkout button; it carries `control_index` and the source `label`, and comes from the completed binding receipt's `losses`. Blocks Engine repair lanes `restore_compiled_document_identity` and `restore_projected_selector_binding` map to `unsupported_loss` and `editable_approximation`.

### Web font failures

A producer diagnostic for an unsupported or unresolved font source is a `font_producer_source_unavailable` finding, not a browser-readiness requirement. It carries the engine's code and source location, plus any face descriptors the engine supplied. When the engine only identified the source, the report does not guess which faces it would have supplied. For a declared face that cannot be materialized, `font_face_unavailable` names its family, weight, style and failure reason. Available faces still publish, and a dropped face leaves the browser to use the next available font in the authored stack.

An unregistered block does not stop the import. Before editor admission, SSI replaces a wrapper that has no content of its own with its inner blocks, preserves other saved markup in a Custom HTML block (including the inner blocks’ saved HTML), or removes a block with no saved markup. It changes only the affected block. Pending runtime blocks are checked again against WordPress’s registry before documents are written. The report includes up to 50 `unregistered_block_degraded` rows, one per block name and document, with `block_name`, `source_path`, and `degraded_unit` (`omitted_unit` when removed). If instances sharing a row have mixed outcomes, the row is `degraded_unit`. The block and document are named in `import_report_summary.error_summaries`; these findings are not transaction errors.

An unknown web font contract schema stops the import because the importer cannot interpret it safely. Downloaded font or stylesheet bytes that do not match their declared hash also stop the import: the bytes failed the integrity check. These failures include a reason. Validation of declared imports, faces, and receipt bindings is unchanged.

### Source findings

A website artifact may carry `website/source-findings.json` (schema `static-site-importer/source-findings/v1`): the routes, pages, blocks, assets, stylesheets or profiles its producer dropped or degraded. At intake, `Static_Site_Importer_Source_Findings` removes the file from the site and adds one report row per finding, with the row's own `code`, `severity`, `unit`, `loss_class` (`omitted_unit` or `degraded_unit`), `owning_layer`, `location`, `message` and numeric `metrics`. None of these rows fails the import. A row outside SSI's vocabulary stays visibly `unrecognized_loss_class`. An artifact without the file imports unchanged; a file that cannot be read or fails validation adds one `source_findings_unreadable` warning. The contract, including the capture evidence names SSI reads from Blocks Engine's vocabulary, is [`contracts/website-artifact-evidence.md`](../contracts/website-artifact-evidence.md).

### Canonical finding fields

`Static_Site_Importer_Diagnostic_Normalizer::normalize_import_diagnostics()` gives every report row the same canonical fields. The mapping is additive: each producer field also stays on the row under its own name.

| Canonical field | Filled from, first non-empty |
|---|---|
| `code` | `code`, `diagnostic_code`, `type` |
| `severity` | producer `severity`, else derived from `type` |
| `unit` | producer `unit`, then the degrade-code table, else `''` |
| `location` | `source_path`, `path`, `url`, then Blocks Engine `context.source_path`. A nested `context.source_path` also fills a missing top-level `source_path`. |
| `message` | `message`, `summary`, `reason` (producer free text), `error_message` |
| `reason_code` | `reason_code`, `reason`, `error_code`, else `type` |
| `metrics` | numeric `metrics` entries. Blocks Engine editability `context.metric`/`actual`/`maximum` becomes `<metric>` and `<metric>_maximum`, and `omitted_count` is copied in. Empty map when none. |
| `owning_layer` | producer `owning_layer`, then the degrade-code table, then `static-site-importer` for a `static_site_importer_*` code or `blocks-engine` for a Blocks Engine `source` class, else `''` |
| `loss_class` | classification above |
| `acceptability` | derived from the final `loss_class` |

When a capture marks interactions as unreproduced, `source_interactivity_unreproduced` asks the owner to test the controls against the original page. The warning identifies each imported page by `source_path` once and defers to specific interaction omissions or empty script targets. The compact warning summary groups these checks after more specific findings and points to the full report for the list of pages. They do not count as confirmed content loss or change script handling.

Single compiler diagnostics keep `unit`, `owning_layer`, `reason_code`, `source_path`, `path`, `url`, `selector`, numeric `metrics` and `omitted_count` through the compiler diagnostic bound.

### Compact summary

An `overlapping_provider_binding` error names the source path and both controls and selectors. It counts one lost runtime mapping, not a lost page. The import still completes; only the quality gate fails. Preflight keeps the larger declared range, or the first declaration when ranges are equal.

The host-facing `import_report_summary` keeps `quality_pass` and the ordered `failure_reasons` list unchanged. `quality_errors` is the ordered subset of `failure_reasons` that the quality gate classifies as errors (`Static_Site_Importer_Quality_Gates::REASON_SEVERITIES`), a verdict on the whole import rather than on one diagnostic row: a nonempty list indicates likely broken output, while `quality_pass: false` with `quality_errors: []` indicates warning-only quality findings. The finalized `quality` and `import_validation_result` also carry this subset. Severity does not change whether a materialized import succeeds.

`compact_summary` (`static-site-importer/import-metrics/v1`) carries `loss_class_summary` (every class), `loss_count` and `loss_counts` (classes whose acceptability is `accepted_reported_loss` or `unacceptable_imported_output_defect`), and `omitted_page_count`. Its `diagnostics` list keeps `code`, `location`, `url`, `path`, `value` and `metrics` along with the classification fields.

Compare `affected_page_count` (distinct source pages with a reported loss or output defect, including omitted pages) with `source_document_count`. `unattributed_loss_count` counts loss or defect findings that cannot be tied to a source document, such as shared asset failures. A source page WordPress serves from a shared template instead of its own document, such as a tag archive, is not in the source document inventory, so its qualifying findings are unattributed. Both counts use all report findings, not just the displayed rows. They exclude acceptable conversions and preservations and losses flagged in the registry as not affecting the imported page, such as dropped head elements. Those head-element losses still count in `loss_count` and `loss_counts`.

`removed_script_count` counts `<script>` elements removed by the client script policy, so two pages loading the same script count as two removals. It includes `unproven_dynamic` rows, even those typed as `asset`, but excludes removed script files, preload and modulepreload links, quarantined JSON data scripts, and unreadable documents. The value is `0` when a policy result records no script removals and `null` when there is no policy result.

The list holds at most 50 rows. When the report has more, rows are kept by tier: imported-output defects, then accepted reported losses, then acceptable conversions and preservations, in report order within each tier. Kept rows are emitted in report order.

`php tests/smoke-site-plan-materializer-admission.php` runs outside WordPress and verifies that Blocks Engine's direct `ArtifactCompiler` output is consumed through `source_reports.wordpress_site_plan` and materialized into the stable receipt contract.

## Entity rollback

The materialization receipt records `rollback_contract` once as
`static-site-importer/entity-rollback/v1`. Entity reports under
`completed.runtime_declarations.entities` identify the registered adapter with
`adapter_id`; adapters declare their rollback callback, not a separate schema.
The import report exposes the contract through its embedded materialization receipt.
Compensation can reuse an earlier result only when the receipt uses the current
contract and its receipt, lifecycle and provider report identities still match.

## Retained import evidence

Reports carry `blocks_engine.plan_summary` (identity, counts, asset metadata and
compiler metrics), never an embedded executable plan.

For direct artifact imports, the `wordpress_site_plan` response descriptor points
to the existing `composed-result.json` checkpoint. Its SHA-256 and byte count
identify the whole checkpoint; `json_pointer` selects
`/payload/result/wordpress_site_plan`. The checkpoint survives terminal pruning
and expires with its import workspace. Other import paths without a compose
checkpoint retain a standalone plan artifact. No second plan is written when a
checkpoint is available.

The checkpoint is the compiler plan. The materialization receipt's
`plan_resolution` retains execution-time runtime resolution and bindings, while
`plan_ref` identifies the compiler plan. Consumers must not interpret the
checkpoint as a resolved execution plan.

`import_report.quality.fallbacks` owns response fallback evidence when there is
no compiler checkpoint. When a checkpoint exists, matching fallback rows and
runtime entity bodies reference its evidence instead; report-only metadata stays
in reference overrides. Equal form fields in runtime entities reference the
canonical fallback using JSON Pointers. Result details and standalone retained
plans use `fallbacks_ref`.

`runtime_evidence.records` owns shared runtime entity bodies not already available
in the checkpoint, keyed by SHA-256.
Record wrappers are traversed before storage, not stored as expanded copies.
Source and resolved bindings live in each reference's `overrides`, outside the
shared body; resolving the reference restores the original entity view. This
keeps source declarations and execution bindings distinct without persisting two
large entity bodies. Live materialization inputs are not modified.

References contain `artifact` (a key in `response_artifacts.artifacts`) and a JSON
Pointer `path` inside the loaded artifact. An empty pointer selects the root.
`Static_Site_Importer_Canonical_Import_Service::load_response_artifact()` loads a
trusted importer-owned descriptor, verifies its digest and follows its optional
`json_pointer`. `resolve_response_evidence()` resolves already loaded artifacts
recursively, applies binding overrides and restores `_ref` fields to their
unsuffixed names; it performs no filesystem reads. Load descriptors only from a
trusted response, never from source content. Acceptance handoffs also verify the
descriptor and follow its pointer before consuming the plan.

Quality gates, diagnostic provenance, failed-plan evidence and compact metrics
read `plan_summary`. Compiler envelopes continue to use
`source_reports.wordpress_site_plan` unchanged.

Blocks Engine follow-up: reduce repeated diagnostics inside producer-owned form
`layout_graph` nodes. SSI does not rewrite those graphs or compiler checkpoints.
