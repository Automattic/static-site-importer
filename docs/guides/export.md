# Website artifact export

Export an imported or active block theme back into a portable Blocks Engine website artifact, for reimport elsewhere or for repair loops.

`static-site-importer/export-theme` exports an imported or active block theme as a Blocks Engine website artifact. SSI owns the WordPress import/export/materialization path; Blocks Engine PHP transformer owns generic website artifact compilation. Product callers should consume the exported `website_artifact` object instead of SSI-specific static-site wrappers.

The export envelope includes:

- `schema: "blocks-engine/php-transformer/site-artifact/v1"`, `artifact_type: "website"`, `version`, `id`, `generated_at`, `root`, and `entrypoint`.
- `files[]` entries with safe artifact-relative paths, `role`, `kind`, `mime_type`, `encoding`, `bytes`, `sha256`, and inline `content`.
- UTF-8 text content by default; binary content is transported as Base64 with `encoding: "base64"`.
- source/materialization provenance under `provenance`.
- import/validation summaries and `reports[]` references for repair loops.
- `import-report.json` and `source-documents.json` metadata files when the exported theme has SSI import provenance.

The default root is `website` with `entrypoint: "website/index.html"`. Callers can pass any safe single-segment root with a matching entrypoint, such as `root: "artifact"` and `entrypoint: "artifact/index.html"`. The import ability accepts the same canonical website artifact through `artifact`.

Provider exports add their portable state: Redirection exports active owned rules to `_redirects` ([Redirection](redirection.md#lifecycle-and-export)), and a theme screenshot is carried back as `site-preview.png` ([Generated theme](generated-theme.md#theme-screenshot)). Packaged script assets in generated runtimes are exported as portable references ([Companion blocks](../architecture/companion-blocks.md#registration-refresh-and-export-rules)).

Verification: `php tests/smoke-export-theme-ability.php`.
