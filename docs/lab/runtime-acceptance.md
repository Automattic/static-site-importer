# Runtime acceptance

Disposable-runtime acceptance runners that prove import behaviour end to end in a real WordPress. They are declared `operator-only` (or `browser-wp-codebox`) in `test-manifest.json`, so `npm test` lists them as skipped; run them on a Docker- or WP Codebox-capable host. Keep evidence directories outside the checkout.

## Full validation harness

```bash
npm ci
npm run test:validation
```

The harness requires the Studio CLI. By default it creates a disposable Studio site in a fresh temporary directory, imports `tests/fixtures/wordpress-is-dead/`, and runs the PHP smokes and JavaScript block-validation smoke in dependency order. WordPress commands use `studio wp --path <temporary-site>`. The harness deletes the site and directory afterwards, including on failure.

Use `--keep-site` to retain the disposable site for inspection, even on failure; its path is printed. Set `STATIC_SITE_IMPORTER_SITE_PATH` to use an existing site instead: the harness may change its content and active theme, but never deletes it.

The theme directory defaults to the target site's `wp-content/themes/wordpress-is-dead`. A positional directory overrides `STATIC_SITE_IMPORTER_THEME_DIR`, which overrides that default. `STATIC_SITE_IMPORTER_WP_CLI` overrides the WordPress command only, not disposable-site creation or cleanup; pair it with an explicit site path for an existing non-Studio runtime.

```bash
npm run test:validation -- --keep-site
STATIC_SITE_IMPORTER_SITE_PATH=/path/to/site npm run test:validation
STATIC_SITE_IMPORTER_SITE_PATH=/path/to/site STATIC_SITE_IMPORTER_WP_CLI="wp --path=/path/to/site" npm run test:validation
STATIC_SITE_IMPORTER_SITE_PATH=/path/to/site npm run test:validation -- --skip-import /path/to/wp-content/themes/wordpress-is-dead
STATIC_SITE_IMPORTER_THEME_DIR=/path/to/theme npm run test:validation
npm run test:validation -- --json
```

`--skip-import` skips fixture import only; use an existing site and generated theme when revalidating artifacts. `--json` emits structured results, including the target site path.

The `wordpress-is-dead` smoke verifies the multi-page fixture, generated block-theme artifacts, internal-link rewrites, persistent navigation entities, source CSS preservation, editor style support, plan-owned `theme.json` / `style.css`, and selector fidelity across stored/rendered paths. The `mixed-source-site` smoke verifies an Astro-like source tree with `index.html`, nested Markdown content documents, explicit skipped-MDX diagnostics, report source counts, and generated page block markup.

## JavaScript block validation

The generated-theme JavaScript smoke runs Gutenberg's parser and block validator against generated theme artifacts:

```bash
npm run test:js-block-validation -- /path/to/wp-content/themes/wordpress-is-dead
npm run test:js-block-validation -- --json /path/to/wp-content/themes/wordpress-is-dead
```

If no path is passed, the smoke uses `STATIC_SITE_IMPORTER_THEME_DIR`, then `WP_CONTENT_DIR/themes/wordpress-is-dead` when `WP_CONTENT_DIR` is set, then a local `wordpress-is-dead` directory under the repository root. It validates `parts/header.html`, `parts/footer.html`, `patterns/*.php`, and `templates/*.html`, and reports invalid blocks with the file, nested block path, block name, validation reason, and failure summaries grouped by block name and file.

## Shared chrome producer/consumer acceptance

The paired contract makes Blocks Engine the owner of navigation equivalence and
exact occurrences. SSI persists `wp_navigation` entities and binds explicit refs.
The producer declares `reference_semantics.navigation_entities: explicit_refs/v1`.
Plans with legacy implicit entity binding require recompilation with the paired
producer; the consumer does not infer ownership from labels or URLs.

Nested shared header/footer content is editable once through template parts while
references stay within each page's source layout. Native disclosures retain their
own panels. Genuine destination, hierarchy or item-presentation differences stay
distinct; JSON escape spelling and object key order are transport differences.

### Disposable runtime proof

The acceptance runner owns one throwaway Docker project and mounts the selected
producer and consumer checkouts read-only. It installs a supported WordPress
version (nightly by default), imports the neutral two-route fixture through the
canonical CLI, and records evidence outside the checkouts.

Prerequisites: Docker, Composer dependencies, Node dependencies and Playwright
Chromium. Run on a Docker-capable Lab runner:

```bash
SSI_SHARED_CHROME_BLOCKS_ENGINE_PATH=/path/to/blocks-engine-candidate \
SSI_SHARED_CHROME_EVIDENCE=/path/to/evidence \
bash tools/run-shared-chrome-acceptance.sh
```

`SSI_SHARED_CHROME_WORDPRESS_VERSION` selects an explicit Core version;
`SSI_SHARED_CHROME_PORT` selects the loopback HTTP port. The dependency overlay
is confined to the disposable runtime. Production Composer pins stay unchanged
until a coordinated upstream release is selected.

Acceptance requires:

- zero fallback blocks and exact viewport pixels at 390, 768 and 1440 pixels;
- header/footer rendered beneath their original layout parent;
- the actual native summary opens and closes its own descendant menu;
- real Gutenberg `validateBlock` checks, editor data-store menu/footer saves,
  a fresh editor reload, and shared edits rendered across both routes;
- a late-failing materialization updates the actual existing navigation entities
  and restores escaped owner-edited content exactly;
- a second canonical import completes and retains the same navigation IDs.

The runner retains source/imported/difference PNGs, rendered HTML, `browser.json`,
import reports, runtime inventory, rollback and reimport receipts, Core version
and Apache logs. Source snapshot identities and the Homeboy runner execution ID
bind the evidence to the exact dirty candidate trees. This neutral fixture proves
these contracts; real-site acceptance remains tied to each site's own corpus.

## Canonical shared HTML chrome

The source is one site tree. Route HTML references shared fragments with
`<!--#include virtual="/parts/header.html" -->`. Blocks Engine owns resolution
and the canonical WordPress site plan; SSI persists that plan through its
existing materializer. No expanded authoring bundle or SSI include resolver is
added.

Acceptance depends on the artifact contract and compiler capabilities, not the
identity of the source producer. SSI adds no producer-specific dependency or
detection.

### Disposable acceptance

`tests/acceptance/run-shared-html-chrome.mjs` runs six independent Codebox sites:
bare and `website/` roots, each through artifact, files and ZIP ingress. Each
site checks whole and retained reference-backed compilation, persisted page and
part records, effective native template/page references, rendered DOM order,
metadata and styles, a native template-part REST edit reaching both pages, and
invalid references causing zero page writes. The focused fixture requires zero
fallback blocks.

The sites bootstrap a callback-free test theme. Oracle renders reset native
request-scoped style state and re-evaluate core theme support after an in-request
theme switch. Separate ingress cases use separate runtimes so theme callbacks
cannot leak across cases. Every site is destroyed on completion.

For release integration, mount the SSI checkout read-only and overlay the complete
dependency tree installed from its current `composer.lock`. `--released` requires
the installed compiler version to equal SSI's exact dependency pin and Reflection
verifies compiler classes come from vendor. No owning-source mount or prepended
autoloader participates in this proof.

```sh
WP_CODEBOX_CLI=/path/to/wp-codebox/packages/cli/dist/index.js \
SSI_RELEASED_ROOT=/path/to/released/static-site-importer \
SSI_SHARED_CHROME_EVIDENCE_ROOT=/path/to/existing/evidence-directory \
node tests/acceptance/run-shared-html-chrome.mjs --released
```

Use Node 26.10.0. The fixture pins WordPress 7.1.2 and PHP 8.3.32. `--baseline`
checks only source ingestion and explicitly reports compact acceptance as
`not_run`; it cannot silently substitute released classes for candidate proof.

For unreleased compiler work, omit `--released` and additionally set
`SSI_SHARED_CHROME_COMPILER_ROOT=/path/to/blocks-engine/php-transformer`.
That mode prepends a test-only owning-source loader and Reflection verifies all
compiler classes came from that source. Caller-owned anonymous PayloadReader
implementations are not compiler classes. Source-override proof remains separate
from release integration.

### Evidence

The runtime result must contain `shared-chrome-acceptance-passed` and Codebox `success: true`. The runner retains each result, recipe and logs under the explicit evidence directory. The tests are operator-only in `test-manifest.json`.

### Rollout

Blocks Engine's include support is released (since 0.36.1; SSI now locks a later release).
Run `composer install` against the lockfile, then run the six-case `--released`
proof before shipping. Ship the consumer changes before the producer starts
emitting compact references. The
test-only source override is verification machinery, not production integration.

## Generated-theme runtime and editor companion acceptance

Proves the [generated-theme runtime](../architecture/companion-blocks.md#generated-theme-runtime-ownership) lifecycle. Run on a host with Docker, PHP, Node, Composer dependencies, npm dependencies and Playwright Chromium available. Never run against a host WordPress installation. The runner owns two disposable WordPress/MySQL volumes and cleans them on exit. It copies this page into its evidence directory as the acceptance record.

The first command uses Git and GNU `timeout` to fetch a PHP-only WordPress fixture (about 5 MB transferred) for standalone tests. It does not install the WordPress runtime used by the editor gate.

Exact commands:

```sh
bash tools/prepare-wordpress-core-fixture.sh
npm test
npm run test:runtime-package
SSI_EDITOR_EVIDENCE_DIR=/path/outside/the/checkout npm run test:editor-companion-acceptance
```

The editor gate retains the robust canonical export/digest verification, second
site import, saved content, provenance, owner inventory and HTTP redirect checks
from the upstream companion acceptance. It adds assertions that no generated
plugin/MU-loader or active companion option exists; theme-owned block metadata
and assets survive importer deactivation; provider presentation hooks execute;
Gutenberg validates, edits, saves and reloads the blocks (with a genuinely invalid
negative control); and source/import canvas pixels match with zero changed
pixels. The real browser checks the authored canvas script's paint, successful
theme script URLs and native internal-link target before export and after SSI
deactivation on both sites. Visual evidence is bounded to the named canvas
runtime region, not a claim of whole-site visual parity. Provider evidence covers
the audited presentation hook, not a Jetpack submission or WooCommerce mutation.
Both import receipts must retain zero fallback.

Evidence includes `runner.log`, `acceptance-command.txt`, source commit/change,
retained source request, runtime image digests and versions, import reports,
Gutenberg screenshots/save responses, canonical export envelope and digests,
second-site receipts, runtime inventories, HTTP headers, paired runtime screenshots,
pixel diffs and browser script/link observations. Keep the evidence outside the
repository. Controller-owned gates remain the authority for PR eligibility.

Docker fixtures use the existing provenance-bound isolated-preview script policy. Shared hosts can exhaust kernel native-AIO slots (`io_setup EAGAIN`), so the disposable databases use MySQL's supported non-native-AIO backend.

## Other disposable acceptance runners

| Runner | Proves | Documented in |
|---|---|---|
| `bash tools/run-redirection-acceptance.sh /absolute/checkout` | Redirection provider install, rules, rollback, export and second-site reimport | [Redirection](../guides/redirection.md#disposable-acceptance) |
| `bash tools/run-multilingual-acceptance.sh` | TranslatePress provisioning, settings, reimport and rollback | [Multilingual imports](../guides/multilingual-imports.md) |
| `bash tools/run-route-ownership-acceptance.sh` | Route metadata, language and theme-switch ownership | [Route and metadata ownership](../architecture/route-ownership.md#theme-switch-proof) |
| `node tests/acceptance/run-native-site-identity.mjs` | Native logo, icon and tagline handoff | [Site identity](../guides/site-identity.md#disposable-wordpress-acceptance) |
| `tests/acceptance/tec-wordpress.php`, `tests/acceptance/tec-browser.mjs` | The Events Calendar migration | [Events Calendar](../guides/events-calendar.md#verification) |
| `bash tools/run-external-metric-acceptance.sh` | External metric binding fetch, render, editor refresh/detach and export | [External metric runtime contract](../contracts/external-metric-runtime-v1.md) |
| `bash tools/run-theme-metadata-acceptance.sh` | Generated theme metadata, reimport, rollback and export round trip | [Generated theme](../guides/generated-theme.md) |
| `npm run review:existing-runtime` | Caller-owned existing-runtime acceptance | [Existing-runtime acceptance](existing-runtime-acceptance.md) |
