# WP-CLI

`wp static-site-importer import` is the canonical host command. Its request file is the exact input of the `static-site-importer/import` ability, so every source type and option has one contract across PHP, REST and WP-CLI.

## `import`

Supply exactly one source:

| Source | Meaning |
|---|---|
| `--request=<file>` | A JSON file holding the full ability input. |
| `--url=<url>` | A public site URL; a minimal ergonomic source argument. |
| `--plan=<file>` | A saved plan response to apply (from `--operation=plan`). |

```bash
wp static-site-importer import --request=/absolute/path/to/import-request.json
```

```json
{
  "operation": "apply",
  "source": {
    "type": "files",
    "entrypoint": "index.html",
    "files": [
      { "path": "index.html", "content": "<main><h1>Portable site</h1></main>" }
    ]
  },
  "slug": "portable-site",
  "name": "Portable Site",
  "activate": true,
  "overwrite": true
}
```

Plan first, then apply the saved plan:

```bash
wp static-site-importer import --url=https://example.com/ --operation=plan --slug=example-site > url-plan-receipt.json
jq '.response' url-plan-receipt.json > url-plan.json
wp static-site-importer import --plan=/absolute/path/to/url-plan.json

# Commerce-bearing import: put allow_missing_woocommerce in the request JSON.
wp static-site-importer import --request=/absolute/path/to/store-request.json
```

### Options

| Option | Meaning |
|---|---|
| `--operation=plan\|apply` | `apply` (default) writes; `plan` emits the canonical plan without writes. |
| `--slug`, `--name` | Generated theme slug and name. |
| `--site-title`, `--site-tagline` | Site identity overrides ([Site identity](site-identity.md)). |
| `--activate` | Activate the generated theme and assign the front page. |
| `--overwrite` | Replace an existing generated theme with the same slug. |
| `--theme-materialization=block\|classic` | `block` is the default; `classic` writes a [managed classic theme](generated-theme.md#managed-classic-themes). |
| `--asset-materialization-policy=copy_to_theme\|use_map` | How assets are placed. |
| `--keep-default-content` | Keep untouched WordPress seed content (see [Site identity](site-identity.md#default-content)). |
| `--no-disable-smilies` | Keep WordPress smiley conversion enabled. |
| `--allow-missing-woocommerce` | Import a commerce site without seeding products ([WooCommerce](woocommerce.md)). |
| `--skip-dependency-materialization` | Do not install required plugins; for tests or hosts that forbid plugin installs. |
| `--allow-omitted-pages` | Accept a partial site when pages are omitted; omissions stay reported losses. |
| `--report=<file>` | Operator-owned destination for the import report. |

A classic plan response includes a versioned, hashed normalized artifact, projection and complete normalized arguments bundle. Applying it verifies every digest and requires the immutable `theme_materialization=classic` strategy before running the full classic lifecycle.

### Continuation and receipts

The command owns bounded continuation: it relaunches the same import step in fresh WordPress runtimes, passes SSI's opaque `import_id`, and prints one terminal `static-site-importer/import-cli-receipt/v1` JSON object. By default it continues while every step advances the import and stops after 16 consecutive steps without progress; `--max-steps=<count>` caps the steps. `--import-id`, `--state` and `--single-step` are the internal fresh-runtime seam; host integrations invoke the command without them. When a run stops before completion, the printed receipt includes a resume command with `--import-id`.

An import that materialized is accepted: its receipt has `status: "completed"` and `response.success: true`. Quality findings never reject it; `quality.pass`, `failure_reasons`, counters, scorecards, diagnostics and finding packets still report follow-up work. A failed receipt is reserved for genuine failures such as compilation or materialization errors; it prints the same machine-readable envelope and exits 1.

Direct artifact imports bound each step by `max_invocation_seconds`; reaching it yields a resumable continuation. A host that stops relaunching at a wall-clock limit can set `import_deadline_seconds` in its `--request` JSON (for example `"import_deadline_seconds": 1800`): a positive finite number of seconds from the run's recorded start, not from each continuation. Omitting it means no overall deadline. PHP hosts can also set it through the `static_site_importer_direct_artifact_run_policy` filter. When the deadline passes, the import finishes with the pages already compiled: the entrypoint is compiled first, and each unstarted page is reported as a `page_compile_omitted` warning with reason `deadline`. Those pages fail the quality gate unless the request sets `allow_omitted_pages: true`. A missing entrypoint remains fatal.

### Capture directories

A `files` request-bundle source may point at a raw Blocks Engine capture directory (its `capture-receipt.json` has the `blocks-engine-capture/capture-receipt/v1` schema). SSI imports the receipt's `websiteRoot` and, when the request has no `source.metadata.reports`, forwards the receipt's `reports` (capture-root-relative sidecar paths) as the declared reports, read from the capture root and validated with the same safe-relative rules. Declared reports the capture does not hold are skipped and symlinked ones are refused. An explicit `source.metadata.reports` always wins, and a receipt without `reports` forwards none. Captures with deferred media are covered in [Deferred media](deferred-media.md).

Import reports include a `source_documents` summary with counts by format, skipped MDX count, unresolved local links and Markdown parse-error diagnostics.

## Other commands

| Command | Purpose |
|---|---|
| `wp static-site-importer media <ref> [--batch=20]` | Import deferred capture media in batches ([Deferred media](deferred-media.md)). |
| `wp static-site-importer recompose --import-id=<id> [--output=<file>]` | Replay composition after a direct-artifact import fails at composition or later. |
| `wp static-site-importer materialize-wordpress-site-plan --plan=<file> --slug=<slug>` | Materialize a canonical Blocks Engine plan ([Stack](../architecture/stack.md#canonical-site-plans)). Also accepts `--activate`, `--overwrite`, `--site-title`, `--site-tagline`, `--no-disable-smilies`, `--keep-default-content`. |
| `wp static-site-importer validate-artifact --artifact=<file>` | Validate an artifact in the current runtime ([Product handoff](../architecture/product-handoff-contract.md#current-runtime-validation)). |

`recompose` uses retained compile receipts with the installed Blocks Engine, without recompiling pages or materializing the site. It writes the compact plan view (default: `recomposed-result.json` in the run workspace) and prints JSON diagnostic counts by code plus content-loss source paths. Successful runs still prune replay inputs; expired or missing checkpoints cannot be replayed.

`project-layout`, `compile-artifact-pages`, `plan-artifact-dependencies`, `prepare-artifact-dependencies`, `coverage` and `figma-diagnostics` are lower-level operator and diagnostic commands; their arguments are defined in `includes/cli.php`.
