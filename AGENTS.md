# AGENTS.md

Instructions for coding agents working in this repository. [CONTRIBUTING.md](CONTRIBUTING.md) is the human source of truth; if anything here seems to disagree with it, follow CONTRIBUTING.md and fix this file.

## Repo map

- `static-site-importer.php`: plugin bootstrap and version (Homeboy bumps it; do not edit the version).
- `includes/`: the plugin. `cli.php` (WP-CLI), `rest.php` (REST routes), `abilities.php` (abilities), `class-static-site-importer-*.php` (intake, content policy, plan materialization, media, providers, reports).
- `lib/`: Node and PHP libraries for plugin tests, release tooling and acceptance runners; the plugin does not load them.
- `tests/`: smokes and tests, all declared in `test-manifest.json`. `tests/fixtures/` holds real input files and registries (`error-classification.json`).
- `tools/`: test runner, build and release scripts, acceptance runners.
- `lab/`: everything for the import findings loop and its harness, never shipped (`/lab export-ignore`): `import-loop/` (the loop, tests in `import-loop/tests/`), `fixture-matrix/` (matrix library, runner, WP Codebox recipe), `bench/` and `rigs/` (the Homeboy fixture-matrix rig), `registry/` (Gutenberg incompatibility registry schema), `corpus/` (outcome corpus, URL-loop intake), `solved-site/` (solved-site promotion) and `reduce-finding.mjs`.
- `docs/`: `guides/`, `architecture/`, `contracts/` (versioned schemas; tests load them), `lab/`, `playground/`. Index: [docs/README.md](docs/README.md). Never edit `docs/CHANGELOG.md`.
- Also: `demos/playground-importer/` (separate Playground demo plugin), `runtime-package-manifest.json` (package profiles).

## Verify

Run before you finish:

```bash
npm run test:inventory          # manifest and homeboy.json projection agree
npm test                        # standalone-php + node lanes
php tests/<affected-smoke>.php  # the tests for what you changed
```

CI also runs the Homeboy lint and test gates on every PR. With [Homeboy](https://github.com/Extra-Chill/homeboy) installed you can run them locally (`homeboy review lint --extension wordpress`, `homeboy review test --extension wordpress`); without it, rely on the PR checks.

First-time setup: `composer install && npm ci && npx playwright install chromium`. `npm test` prepares the pinned WordPress core fixture itself.

## Owning layer

Fix a defect in the layer that owns it:

- **Data Liberation Agent**: what the capture contains.
- **Blocks Engine php-transformer**: HTML/CSS to blocks, theme projection, editability, the WordPress site plan.
- **SSI (this repo)**: WordPress intake, safety, materializing the plan, media, providers, receipts and the import report.

Do not re-derive in SSI what the plan supplies. Do not add source-host, platform or filename rules. Do not add post-resolution shims for a Blocks Engine contract gap; file it in Blocks Engine.

## Fidelity

Quality gates are report-only. Never make a quality finding reject a materialized import. A new limit degrades the smallest unit and records a classified finding (see the loss ledger in [docs/architecture/import-report.md](docs/architecture/import-report.md)).

## Tests

- Write the test first; it must fail on the bug and pass on the fix.
- Go through the public interface (ability, CLI, REST, public entry classes).
- Use real files and real parsers; mock only network or paid services.
- Declare every new test in `test-manifest.json` (a pattern entry such as `lab/import-loop/tests/*.test.mjs` already covers its directory); add `standalone-php` tests to `homeboy.json` `standalone_php_test_paths` too.
- Register every new `WP_Error`/`throw` in `includes/` in `tests/fixtures/error-classification.json`.

## From a loop finding to a fix

Full procedure: [docs/lab/import-loop.md](docs/lab/import-loop.md).

1. Read the finding in `findings.json`: `signature`, `severity` (fix blockers first), `check`, `owner_repo`, `occurrences`.
2. Confirm `owner_repo` against the owning-layer rules. Work only in the owning repository.
3. Search for an issue carrying `Loop signature: \`<signature>\``. If none, reduce the page with `node lab/reduce-finding.mjs` and `lab/import-loop/predicates/<check>.mjs` (exit 0 = still reproduces), then file one issue with the reduced page, the predicate command and the signature.
4. Turn the reduced page into a fixture and write a failing test through the public interface.
5. Make the smallest fix that turns it green.
6. Confirm on the full frozen capture: re-import, re-evaluate with `--before`, and check that the signature's count drops on every route and width with no new blockers and no collateral restyling.
7. Open the PR with a conventional title (a change confined to `lab/` is `chore(lab): …`), the issue link, the test, before/after counts and an AI disclosure in the PR body (model, tool, how AI contributed). Never put AI attribution in commits.
