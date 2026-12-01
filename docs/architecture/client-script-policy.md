# Client script policy

What happens to source JavaScript during import, and the only opt-in that preserves it.

## Policies

Every artifact is passed through `client_script_policy` before Blocks Engine compilation and WordPress materialization. The default is `inert`: SSI removes executable inline, local, remote, module, telemetry, and `data:` script markup, removes bundled JavaScript assets, and records each disposition in `import_report.client_script_policy`. JSON data scripts are quarantined in the report and are not emitted into the generated site.

`isolated_preview` is the sole preservation opt-in. It requires an explicit `client_script_provenance` object with a non-empty `ref` and a runtime isolation assertion. It is intended only for an isolated disposable preview runtime. Preserved scripts remain `untrusted_imported_code`; artifact carriage, local paths, and source type never establish trust. Current-site REST imports forcibly use `inert`. Existing `include_scripts` URL collection callers no longer preserve scripts; callers must request `script_policy: isolated_preview`, supply provenance, and run only in an isolated preview environment.

## Unproven dynamic client asset references

Blocks Engine marks a plan `reference_semantics.dynamic_client_assets.status = not_proven` when a preserved local script builds asset URLs at runtime (dynamic imports, script injection, runtime URL construction), because those references cannot be proven against the theme's asset surface. By default SSI fails closed: destination preparation rejects the unproven plan with the canonical reason code.

Callers can opt into treating unproven references as a reported loss with `require_proven_dynamic_client_assets => false` (CLI: `--allow-unproven-dynamic-client-assets`). SSI then drops exactly the unprovable scripts from the artifact, strips their `<script>` tags and script preloads, recompiles a proven plan, and records one typed `unproven_dynamic` row per unproven reference (script path, referencing document, `src`, and `sha256`) in the `client_script_policy.dropped` report section the materialization receipt projects. Proven scripts and all non-script files are untouched.

On WP-CLI that flag belongs to `validate-artifact`; `import` callers set `require_proven_dynamic_client_assets: false` in the `--request` JSON. Theme-owned runtime scripts in generated themes follow the [generated runtime rules](companion-blocks.md#generated-theme-runtime-ownership).
