# Contributing to Static Site Importer

This is the human source of truth for how to work on Static Site Importer (SSI). [AGENTS.md](AGENTS.md) is a condensed version for coding agents and must not contradict this file. Product documentation is indexed in [docs/README.md](docs/README.md).

## Setup

Once Node and npm are available, run `npm run loop:doctor` first from the repository root. It reports what's missing and how to install it. Its required checks are for the [manual import loop](docs/lab/import-loop.md#prerequisites); you don't need Studio or GitHub CLI authentication just to run the unit tests.

You need:

- PHP 8.3 or later (CI runs 8.3, 8.4 and 8.5) and [Composer](https://getcomposer.org/);
- Node 24 (CI's version) and npm;
- Playwright Chromium for browser tests;
- optionally the [Studio CLI](https://developer.wordpress.com/studio/) for the validation harness and the [import loop](docs/lab/import-loop.md), Docker for disposable acceptance runners, and [Homeboy](docs/architecture/stack.md#where-homeboy-fits) for the lint gate, development packages and the fixture-matrix wrapper.

```bash
composer install
npm ci
npx playwright install chromium
```

The plugin itself requires WordPress 7.1 or later. Runtime dependencies (the [Blocks Engine](https://github.com/Automattic/blocks-engine) PHP and Figma transformers) are installed by Composer; see [Stack](docs/architecture/stack.md#dependency-direction).

### WordPress core fixture

Standalone PHP tests use WordPress core's PHP files without bootstrapping a site or database. `bash tools/prepare-wordpress-core-fixture.sh` uses Git to fetch the pinned WordPress **7.2-beta3** commit and check out only PHP files under `wp-includes` and `wp-admin/includes` into `vendor/wordpress-core`. The transfer was about 5 MB in a local measurement, rather than the roughly 65 MiB source archive. The fixture contains no Git metadata and is not a WordPress installation.

`npm test` runs the script before the standalone PHP lane and sets `STATIC_SITE_IMPORTER_WP_ROOT` to the fixture, so isolated `HOME` directories do not change resolution. The script honors an explicit `STATIC_SITE_IMPORTER_WP_ROOT` and fails if it is unavailable. When it is unset, the core HTML API fixture next uses `HOMEBOY_WORDPRESS_CORE_ROOT` before the vendored locations. An incomplete existing fixture directory is rejected rather than overwritten.

### Development packages

Build a production-shaped development ZIP using immutable Blocks Engine source without changing this checkout's Composer files:

```bash
npm run build:dev-package -- --blocks-engine-path ../blocks-engine --blocks-engine-ref origin/trunk
```

To test an unreleased Blocks Engine change, point `--blocks-engine-path` at that checkout and omit `--blocks-engine-ref`: the package then uses the checkout's `HEAD`, and the build refuses to run while `php-transformer/` or `figma-transformer/` have uncommitted changes, because only committed bytes are packaged. With neither option, `../blocks-engine` at `origin/trunk` is used.

The command resolves the requested ref once, archives `php-transformer/` and `figma-transformer/` from that commit into an isolated temporary snapshot, installs production dependencies there, and delegates ZIP assembly to `homeboy review build`. The ZIP and adjacent provenance JSON are written to `build/`. Use `--output-dir <path>` to select another destination. The receipt records SSI `HEAD`, a dirty worktree identity when present, the Blocks Engine ref and SHA, Composer lock digest, ZIP digest, and schema version.

## Tests

`test-manifest.json` is the canonical repository-wide test inventory. It classifies every executable test (`tests/**/*.php|cjs|mjs|js`, `tools/**/*.test.mjs` and `lab/**/*.test.mjs`) into one environment:

| Environment | Runs in |
|---|---|
| `standalone-php` | `php <test>` against the core fixture; no WordPress site. |
| `node` | `node --test <test>`. |
| `wordpress-runtime` | `node tools/run-wordpress-runtime-test.mjs <test>` in a disposable WordPress of its own. |
| `browser-wp-codebox` | A browser against an imported theme (`STATIC_SITE_IMPORTER_THEME_DIR`). |
| `operator-only` | A disposable runtime; listed with its command but never run by `npm test`. |

| Command | What it does |
|---|---|
| `npm test` | Runs the fast `standalone-php` and `node` lanes; reports the others as skipped. |
| `npm run test:all` | Runs every configured lane; `browser-wp-codebox` runs only when its environment variable is set, and `operator-only` commands are listed. |
| `npm run test:wordpress-runtime` | Runs the `wordpress-runtime` lane, as CI does. A test with a `known_failure` (the issue that tracks it) is skipped. |
| `npm run test:inventory` | Verifies every executable test is declared exactly once (or excluded with a reason) and that `standalone_php_test_paths` in `homeboy.json` is exactly the `standalone-php` projection of the manifest. |
| `node tools/run-wordpress-runtime-test.mjs <test>` | Runs one `wordpress-runtime` test. |
| `php tests/<smoke>.php` | Runs one PHP smoke directly. |

Focused scripts in `package.json` cover subsystems, for example `test:runtime-package`, `test:companion-plugin`, `test:fixture-matrix`, `test:editor-presentation-browser`, `test:playground-launch` and `test:validation`. Run a focused site-plan materializer smoke directly with `php tests/smoke-site-plan-materializer-<area>.php`. Disposable-runtime acceptance runners are listed in [Runtime acceptance](docs/lab/runtime-acceptance.md).

Disposable WordPress runtimes share SHA-256-verified downloads across test processes. Set `SSI_DOWNLOAD_CACHE_DIR` to override the cache location; otherwise it is `$XDG_CACHE_HOME/static-site-importer/downloads`, or `~/.cache/static-site-importer/downloads` when `XDG_CACHE_HOME` is unset. Closing a runtime leaves those downloads in place.

### Adding a test

1. Put it under `tests/` (or `tools/<name>.test.mjs` for tool tests, or beside the lab code under `lab/` for lab tests).
2. Declare it in `test-manifest.json` with its `environment`, unless a pattern entry already covers it: an entry whose `path` has a single `*` in its file name (for example `lab/import-loop/tests/*.test.mjs`) declares every match in that one directory, runs each with the entry's environment, and fails `npm run test:inventory` when it matches nothing. New import-loop lab tests need no manifest line. Add `command` (an array of non-empty strings) only when the default runner does not fit (pattern entries cannot), and `reason` for `operator-only` tests.
3. If it is `standalone-php`, add the same path to `standalone_php_test_paths` in `homeboy.json`; Homeboy's test gate reads that list, so drift silently drops tests.
4. Helpers and fixtures that are not tests go under `exclusions` with a reason (`tests/fixtures/**` is already excluded).
5. Run `npm run test:inventory`.

### PHP smokes

PHP smokes are plain scripts that exit non-zero on failure. Most are `standalone-php`; the ones that need a site are `wordpress-runtime`.

### Form tests

`tests/smoke-choice-submission-form.php` covers submitted choice forms that stay editable while still needing a way to save answers (see [Forms](docs/architecture/forms.md#form-provider-mapping)). The normal tests and automatic engine-upgrade checks run it with the installed engine. Older engines must retain the unsupported form fallback. Engines that preserve editable choice forms must disable their controls, show the visitor message, and keep the import marked as needing repair. To require the editable-form checks against a specific engine checkout, run:

```bash
STATIC_SITE_IMPORTER_BLOCKS_ENGINE_PATH=/path/to/blocks-engine/php-transformer php tests/smoke-choice-submission-form.php
```

Running every `tests/form-*.php` and `tests/smoke-form-*.php` also includes the real-provider rendering test, `smoke-form-repeated-instance-ids.php`. Its WordPress runtime must have Jetpack installed, active, and its Forms module enabled (installing the plugin alone is insufficient):

```bash
wp --path="$STATIC_SITE_IMPORTER_WP_ROOT" plugin install jetpack --activate
wp --path="$STATIC_SITE_IMPORTER_WP_ROOT" jetpack module activate contact-form
for t in tests/form-*.php tests/smoke-form-*.php; do php "$t" || exit 1; done
```

Use a disposable test WordPress installation; these setup commands change its installed plugins and active modules.

### Error classification

Every `new WP_Error(` and `throw new` in `includes/*.php` and `includes/integrations/*/*.php` is classified in `tests/fixtures/error-classification.json`, and `php tests/smoke-error-classification.php` fails on any site that is not. Classes are `integrity` (paths, containment, permissions, digests, identity, producer contracts), `operational` (size, time, memory, runtime availability), `representability` (source content this layer cannot express, with a `unit` of `item`, `block`, `page`, `route` or `asset`), `propagated` (an error from another layer passed through) and `programmer`.

- A `WP_Error` with a literal code is registered by its code.
- A computed code, or any `throw new`, is registered as `<file>#<normalized expression>` and needs a comment on its line or the line above:

  ```php
  // ssi-error-class: integrity
  throw new RuntimeException( 'Artifact workspace directory cannot be a symlink.' );
  ```

  Use `representability:<unit>` for representability, for example `// ssi-error-class: representability:page`.
- Registry entries whose site no longer exists fail, so remove them with the code.
- `representability_pending` can only shrink. A new limit should degrade the smallest unit and record a finding instead of failing the import. When a pending site is converted, move its key to `representability_converted` with `finding_code`, `unit`, `owning_layer` and `proof_smoke`, a registered smoke that shows the finding reaching `Static_Site_Importer_Receipt_Projection::compose()`.

`php tests/smoke-error-classification.php --list` prints every site with its key as JSON lines.

### Loss ledger

Every finding in the import report carries a loss class and an acceptability. A new limit should degrade the smallest unit and record a finding, not fail the import. The classes, the degrade-code table, source findings and canonical fields are documented in [Import report and loss ledger](docs/architecture/import-report.md#loss-ledger). When you add a degrade code that SSI or Blocks Engine owns, add it to that table and to `Static_Site_Importer_Diagnostic_Loss_Classes`.

## Test philosophy

- A test must **fail on the bug and pass on the fix**. Run it against the unfixed code before you fix it.
- Test through the **public interface**: the `static-site-importer/import` ability, the CLI, REST, or the public class entry points the product uses. Do not test private helpers in place of behaviour.
- Use **real files and real parsers**: real HTML, CSS, ZIP archives and capture directories under `tests/fixtures/`, the real Blocks Engine compiler, and the WordPress core HTML API. Reduced pages from the [import loop](docs/lab/import-loop.md) make good fixtures.
- **Mock only network or paid services.** Do not stub the source normalizer, the compiler, WordPress parsing or the filesystem.
- Keep fixtures neutral: no site-specific or platform-specific rules hidden behind a fixture's name.

## Owning-layer rules

Every defect has one owning layer. Fix it there, not where it shows up.

| Layer | Owns | Not its job |
|---|---|---|
| **Data Liberation Agent** (capture) | Which routes, documents, assets, interaction states and evidence a capture contains, and the capture receipt. | Converting markup to blocks. |
| **Blocks Engine php-transformer** | Converting HTML/CSS to blocks, theme projection (`theme.json`, `style.css`), editability, navigation equivalence, synced patterns, and the `blocks-engine/wordpress-site-plan`. | WordPress writes. |
| **Static Site Importer** | WordPress intake and safety, materializing the plan (pages, theme files, navigation and pattern entities, media, providers, plugins), receipts and the import report. | Re-deriving page intent, palettes, chrome or menus the transformer supplies. |

Rules:

- SSI consumes the canonical plan; it must not call lower-level converter packages directly, re-derive semantic route intent, or match menus by signature.
- A `core/html` block in imported content is a conversion/materialization defect to fix in this stack, not something to hide in a product layer.
- No source-host, platform or filename rules. Fix the general shape.
- No post-resolution shims in SSI for a Blocks Engine contract gap; propose the contract change in Blocks Engine instead (see [shared image ownership](docs/architecture/stack.md#shared-image-and-css-background-ownership) for an example).
- If a fix needs two layers, land the producer first and keep the consumer compatible.

## Fidelity scope

Import quality gates are **report-only**. An import that materialized is accepted (`status: "completed"`, `response.success: true`); `quality.pass`, `failure_reasons`, scorecards, diagnostics and finding packets report follow-up work but never reject it. Failures are reserved for genuine import failures such as compilation or materialization errors. Do not add a quality check that fails a materialized import. The [import loop's](docs/lab/import-loop.md#acceptance-bar) blockers are its own acceptance policy, not import failures.

## Pull requests

- Use conventional commit messages and PR titles (`fix:`, `feat:`, `docs:`, `test:`, `refactor:`, `chore:`); release notes and the changelog are generated from them. Title a change confined to the lab (`lab/`: the import loop and its harness) `chore(lab): …`.
- Link the issue (`Closes #N` or `Part of #N`) and include the failing-then-passing test and how you verified it.
- **AI disclosure goes in the PR body, never in commits.** If AI contributed, state the model, the tool, and how it contributed (for example: wrote the fix, wrote tests, drafted docs, ran verification). Commit messages carry no AI attribution or co-author trailers.
- Keep PRs to one concern. Documentation moves must update every path reference in code, tests, workflows and packaging.
- CI runs the test inventory, the editor-presentation browser tests, the Homeboy lint gate (`homeboy review lint --extension wordpress`) and the Homeboy test gate (`homeboy review test --extension wordpress`) on PHP 8.3, 8.4 and 8.5.

## Releases

Releases are automated. Every merge to `main` runs `.github/workflows/release.yml`, which releases SSI with the committed Composer lockfile through Homeboy:

- `homeboy.json` declares the component, the version target in `static-site-importer.php`, and the changelog target `docs/CHANGELOG.md`.
- Do not hand-bump versions or edit `docs/CHANGELOG.md`; Homeboy writes both at release time from commits.
- Every release run (each merge, hourly on a schedule, and on manual dispatch) first resolves and tests the newest published Blocks Engine release, so engine fixes reach WordPress.com without waiting for an SSI change. New minor versions of the PHP transformer come in the same way: `composer.json` accepts every stable release below 1.0. If a new release fails the tests of this run, the pins stay as they are and the run opens a pull request with the failure. The Figma transformer uses an exact archive tag.
- PRs can keep merging during a release run. The run releases exactly the commit it tested and merges the release into `main`; commits that landed meanwhile ship in the next release.

## Contributing through the import loop

The most useful contributions come from real sites. Pick a public site, run the [import loop](docs/lab/import-loop.md) by hand: capture it, re-import it, evaluate it, find the owning repository, reduce the finding with a predicate, and file the issue with the reduced page and its `Loop signature`. Then fix it in the owning repository with a failing test and confirm the fix on every route and width. Issues filed this way are reproducible by anyone, and the same steps are what the Homeboy-automated loop runs.
