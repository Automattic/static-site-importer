# WP-CLI

`wp static-site-importer import` is the canonical host command. Its request file is the exact input of the `static-site-importer/import` ability, so every source type and option has one contract across PHP, REST and WP-CLI.

## `import <path>`: the host contract

Hosts (Studio, WordPress.com's sandbox capture runner, the import loop) pass a source path and host facts; SSI classifies the source and applies its own import defaults, so every host imports the same source the same way. Hosts do not build import requests.

```bash
wp static-site-importer import /absolute/path/to/capture --name='Acme' --source-url=https://acme.example/ --overwrite --receipt=/tmp/import-receipt.json
```

| Source path | Imported as |
|---|---|
| A Data Liberation capture root (`capture-receipt.json` with schema `blocks-engine-capture/capture-receipt/v1`) | Only the receipt, its `websiteRoot` and the `reports` it declares are read ([Capture directories](#capture-directories)); evidence trees beside them, such as `resources/`, are ignored. |
| A directory with an `artifact.json` of schema `blocks-engine/php-transformer/site-artifact/v1`, or a bare `.json` site artifact | A `files` source from the artifact's `entrypoint` and `files`; its other fields travel as source metadata. The artifact's own `theme_materialization` is ignored. |
| A `.zip` archive | A `zip` source. |
| Any other single file | A one-file `files` source. |
| Any other non-empty directory | A `files` source of the directory tree. |

Remote URLs are not source paths (capture them first, or use `--url`), and `.fig` files are imported with a `figma` `--request` source.

Host facts are the only options:

| Option | Meaning |
|---|---|
| `--name=<name>` | Generated theme name; also the site title when `--site-title` is absent. |
| `--site-title=<title>` | Explicit site title. |
| `--slug=<slug>` | Generated theme slug. |
| `--conversion=original_html` | [Keep the design's own HTML](original-html.md) instead of rebuilding it from native blocks. |
| `--source-url=<url>` | The original source URL, recorded as `source_metadata.source_path` (otherwise the resolved local path). |
| `--deadline-seconds=<seconds>` | `import_deadline_seconds` (see [Continuation and receipts](#continuation-and-receipts)). |
| `--finish-seconds-per-page=<seconds>` | `import_finish_seconds_per_page`; requires a deadline. |
| `--overwrite` | Replace an existing generated theme with the same slug. |
| `--activate` / `--no-activate` | Activate the generated theme and assign the front page; on by default. |
| `--receipt=<file>` | Also write the terminal receipt to this file. |
| `--report=<file>` | Operator-owned destination for the import report. |
| `--state`, `--max-steps`, `--single-step`, `--import-id` | The continuation and resume flags below. |

Everything else is SSI's default policy from `Static_Site_Importer_Website_Artifact_Import_Input`: a block theme, WordPress default content removed, dependencies materialized, proven dynamic client assets required, the default client-script policy, and every declared provider entity materialized whether or not a captured page binds to it. There are no policy flags; a host that needs different policy uses `--request`.

The site title is resolved in this order: `--site-title`, then `--name`, then the artifact's `site_title`, `title`, `name` or `provenance.title`, then the capture receipt's `title`. A receipt title that only repeats the entry document's `<title>` is skipped, and one that shares exactly one separator segment with it is trimmed to that segment. Without any of them SSI derives it from the source documents ([Site identity](site-identity.md)).

A directory, capture root or `.zip` source is read in place, and the command writes its short-lived continuation request beside the source, so the source's parent directory must be writable.

The result is the terminal receipt described in [Continuation and receipts](#continuation-and-receipts): one JSON line on stdout (and in `--receipt=<file>`), exit 0 when `status` is `completed` and 1 otherwise.

## `import`

Supply exactly one source:

| Source | Meaning |
|---|---|
| `<path>` | A source path; see [`import <path>`](#import-path-the-host-contract). |
| `--request=<file>` | A JSON file holding the full ability input, for hosts that need full control. |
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

# Import without requiring WooCommerce.
wp static-site-importer import --request=/absolute/path/to/store-request.json --allow-missing-woocommerce
```

### Options

| Option | Meaning |
|---|---|
| `--operation=plan\|apply` | `apply` (default) writes; `plan` emits the canonical plan without writes. |
| `--slug`, `--name` | Generated theme slug and name. |
| `--site-title`, `--site-tagline` | Site identity overrides ([Site identity](site-identity.md)). |
| `--activate` | Activate the generated theme and assign the front page. |
| `--overwrite` | Replace an existing generated theme with the same slug. |
| `--conversion=blocks\|original_html` | `blocks` is the default and rebuilds the design from native blocks; `original_html` [keeps the design's own HTML](original-html.md). |
| `--theme-materialization=block\|classic` | `block` is the default; `classic` writes a [managed classic theme](generated-theme.md#managed-classic-themes). |
| `--asset-materialization-policy=copy_to_theme\|use_map` | How assets are placed. |
| `--keep-default-content` | Keep untouched WordPress seed content (see [Site identity](site-identity.md#default-content)). |
| `--no-disable-smilies` | Keep WordPress smiley conversion enabled. |
| `--allow-missing-woocommerce` | Waive the WooCommerce dependency ([WooCommerce](woocommerce.md)). |
| `--allow-missing-jetpack` | Waive the Jetpack dependency for adapters that declare it. |
| `--skip-dependency-materialization` | Do not install required plugins; for tests or hosts that forbid plugin installs. |
| `--allow-omitted-pages` | Accept a partial site when pages are omitted; omissions stay reported losses. |
| `--report=<file>` | Operator-owned destination for the import report. |

Provider waiver flags come from registered adapters: an adapter's boolean `waiver_arg` uses underscores in PHP or request JSON and hyphens on the CLI. A supplied CLI waiver takes precedence over the corresponding request JSON value.

Keep the complete plan response for apply. The response is signed for the site that produced it; signed plans must be applied unchanged. Only an explicit WP-CLI `--plan=<file>` accepts an unsigned plan, and the same write-target restrictions still apply.

A classic plan response includes a versioned, hashed normalized artifact, projection and complete normalized arguments bundle. Applying it verifies the signed envelope and every digest, and requires the immutable `theme_materialization=classic` strategy before running the full classic lifecycle.

### Continuation and receipts

The command owns bounded continuation: it relaunches the same import step in fresh WordPress runtimes, passes SSI's opaque `import_id`, and prints one terminal `static-site-importer/import-cli-receipt/v1` JSON object. By default it continues while every step advances the import and stops after 16 consecutive steps without progress; `--max-steps=<count>` caps the steps. `--import-id`, `--state` and `--single-step` are the internal fresh-runtime seam; host integrations invoke the command without them. When a run stops before completion, the printed receipt includes a resume command with `--import-id`.

The terminal receipt has this shape:

```json
{
  "schema": "static-site-importer/import-cli-receipt/v1",
  "status": "failed",
  "steps": 3,
  "response": {
    "success": false,
    "error": {
      "code": "static_site_importer_cli_continuation_bound_exceeded",
      "message": "The import exceeded its operator step bound.",
      "data": { "import_id": "…", "resumable": true }
    }
  },
  "resume_command": "wp static-site-importer import '/path/to/capture' --name='Acme' --import-id=…"
}
```

- `status` is `completed` (`response.success: true`) or `failed`.
- On failure, `response.error.code` and `response.error.message` name the cause.
- `resume_command` is present only when the failure left a durable run that the same import can continue; running it resumes from the last checkpoint.

An import that materialized is accepted: its receipt has `status: "completed"` and `response.success: true`. Quality findings never reject it; `quality.pass`, `failure_reasons`, counters, scorecards, diagnostics and finding packets still report follow-up work. Hosts can read `response.result.import_report_summary.quality_errors` for the error-severity subset of `failure_reasons` (see [compact summary](../architecture/import-report.md#compact-summary)). A failed receipt is reserved for genuine failures such as compilation or materialization errors; it prints the same machine-readable envelope and exits 1.

Direct artifact imports compile pages in parallel worker processes, one page each. The worker count follows the CPUs this process may use (affinity mask and cgroup CPU quota) and the free memory, whichever allows fewer; `response.artifact_run.work.compile_policy` records the count and both inputs. Where the CPU count cannot be read, 4 is assumed. All pending pages form one queue, so a free worker takes the next page while a slow page is still compiling.

Direct artifact imports bound each step by `max_invocation_seconds`; reaching it yields a resumable continuation. Workers that are compiling then finish their page, and a freed worker takes another page only while one started before the limit is still running. The next step continues with the pages that have no published receipt. Compose heartbeats use `phase: "compose"` and a `stage` name; `completed_units` and `total_units` count work in that stage, not across the whole import. A host that stops relaunching at a wall-clock limit can set `import_deadline_seconds` in its `--request` JSON (for example `"import_deadline_seconds": 1800`): a positive finite number of seconds from the run's recorded start, not from each continuation. Omitting it means no overall deadline. PHP hosts can also set it through the `static_site_importer_direct_artifact_run_policy` filter. With a deadline set, the importer compiles the entrypoint first, even if the deadline has already passed. The deadline does not stop the entrypoint worker; the host's process limit still applies, and an entrypoint compilation failure remains fatal. It then queues only as many optional pages as the observed compile rate leaves time to compile and compose, and refreshes that rate before queueing more. Pages skipped for budget are reported as `page_compile_omitted` warnings with reason `deadline`. They fail the quality gate unless the request sets `allow_omitted_pages: true`. Compose is atomic, so its budget is an estimate, not a hard timeout. Hosts should reserve separate time after the import deadline for materialization, export and archiving.

Set `--finish-seconds-per-page=<seconds>` (or `import_finish_seconds_per_page` in request JSON or the run-policy filter) to reserve time per compiled page for work the host needs to finish after the import deadline, such as materialization, export, and archiving. This is added to the importer's compose reserve based on the observed compile rate. The value must be positive and finite and requires an import deadline. A host can set the import deadline to its own time limit minus any fixed finishing overhead, then use this option to account for the part that grows with the page count.

A host that wants to replay composition later can set `retain_replay: true` in its `--request` JSON (PHP hosts: the same key in the `static_site_importer_direct_artifact_run_policy` filter). A clean, completed run then keeps the replay boundary a failed quality verdict keeps (`artifact.json`, `artifact-files`, `shared-plan.json`, `shared-files`, `page-plans`, `receipts`, `payloads`), so [`recompose`](#other-commands) works on it. It must be a boolean; omitting it keeps the default pruning. Workspace retention (`expires_at`) still governs cleanup.

Direct artifact run telemetry is retained in `run.json` under `payload` and exposed in the CLI receipt under `response.artifact_run`:

- `page_compile_ms` maps each compiled page ID to its wall-clock compile time in milliseconds. A retry records the latest compile that produced a receipt; pages omitted without a compile have no entry.
- `page_compile_cpu_ms` maps page IDs to PHP user plus system CPU milliseconds when the runtime provides them. Both in-process batches and worker shards measure each page separately.
- `compose_cpu_ms` is PHP CPU time for the compiler's compose call. `step_timings.compose_progress` gives wall and CPU milliseconds for each observed compose progress stage; these are separate from the compiler's internal wall-only `step_timings.compose` in `run.json`. CPU observations are optional when the runtime cannot measure them.
- `step_timings.materialize` (in `run.json` only) lists the materialize steps in first-entered order as `{ step, ms, calls }`: wall milliseconds and how often the step was entered, such as once per page for `materialize.pages`. Steps never overlap, so they add up to `timings.materialize_seconds`. A failed materialization keeps the steps it reached.
- `peak_memory_bytes` maps observed phases (`freeze`, `prepare_shared`, `prepare_pages`, `compile_pages`, `compose`, `materialize`) to the largest PHP process high-water mark sampled in that phase, including samples returned with compile worker receipts. `max` is the largest value across phases. These are PHP allocator peaks (`memory_get_peak_usage( true )`), not RSS or a sum across workers; a process that runs multiple phases can carry its earlier peak forward.

The observations survive resuming and terminal checkpoint pruning. They are not part of checkpoint payloads or digests, or the `run.json` payload checksum.

### Capture directories

A `files` request-bundle source may point at a raw Blocks Engine capture directory (its `capture-receipt.json` has the `blocks-engine-capture/capture-receipt/v1` schema). SSI imports the receipt's `websiteRoot` and, when the request has no `source.metadata.reports`, forwards the receipt's `reports` (capture-root-relative sidecar paths) as the declared reports, read from the capture root and validated with the same safe-relative rules. Declared reports the capture does not hold are skipped and symlinked ones are refused. An explicit `source.metadata.reports` always wins, and a receipt without `reports` forwards none. Captures with deferred media are covered in [Deferred media](deferred-media.md).

Import reports include a `source_documents` summary with counts by format, skipped MDX count, unresolved local links and Markdown parse-error diagnostics.

## Other commands

| Command | Purpose |
|---|---|
| `wp static-site-importer media <ref> [--batch=20]` | Import deferred capture media in batches ([Deferred media](deferred-media.md)). |
| `wp static-site-importer recompose --import-id=<id> [--output=<file>]` | Replay composition after a direct-artifact import fails at composition or later, or completes with `retain_replay: true`. |
| `wp static-site-importer materialize-wordpress-site-plan --plan=<file> --slug=<slug>` | Materialize a canonical Blocks Engine plan ([Stack](../architecture/stack.md#canonical-site-plans)). Also accepts `--activate`, `--overwrite`, `--site-title`, `--site-tagline`, `--no-disable-smilies`, `--keep-default-content`. |
| `wp static-site-importer validate-artifact --artifact=<file>` | Validate an artifact in the current runtime ([Product handoff](../architecture/product-handoff-contract.md#current-runtime-validation)). |

`recompose` uses retained compile receipts with the installed Blocks Engine, without recompiling pages or materializing the site. It writes the compact plan view (default: `recomposed-result.json` in the run workspace) and prints JSON diagnostic counts by code plus content-loss source paths. Successful runs prune replay inputs unless the request set `retain_replay: true`; expired or missing checkpoints cannot be replayed.

`project-layout`, `compile-artifact-pages`, `plan-artifact-dependencies`, `prepare-artifact-dependencies`, `coverage` and `figma-diagnostics` are lower-level operator and diagnostic commands; their arguments are defined in `includes/cli.php`.
