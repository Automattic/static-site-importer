# The import loop

The import loop is how the importer gets better: take a real site, import it, measure what is wrong, find the repository that owns each defect, reduce it to a small reproducible case, fix it with a failing test, and confirm the fix on the whole site. Every step below runs by hand with ordinary tools (PHP, Node, Playwright, `jq` and `gh`); steps 1–3 take you from a URL to a `findings.json`. [Automating the loop with Homeboy](#automating-the-loop-with-homeboy) describes the workflow that runs the same scripts unattended.

The loop measures; the importer never fails an import on these findings. Import quality gates are report-only (see [CONTRIBUTING.md](../../CONTRIBUTING.md#fidelity-scope)), so the loop's blockers are its own acceptance policy, not import failures.

## Acceptance bar

A source is accepted when every captured route, at 390, 768 and 1440 px and in the block editor, has:

- **no fallback or raw-HTML blocks**: no `core/html` blocks (`core_html_block_count`) and no raw-HTML companion blocks (`raw_html_companion_block_count`) standing in for content;
- **visual parity** with the capture at each width;
- **native, editable blocks with no validation errors**: no block Gutenberg reports invalid (`editor_invalid_block`), no unexpected generated block (`non_core_block`), and selection, List View, saved text and Media Library image replacement work in the editor.

`evaluate.mjs` reports `verdict: "accepted"` only when no finding has severity `blocker`.

## Prerequisites

From the repository root: PHP 8.3+, Node 24, `npm ci` and `npx playwright install chromium` (see [CONTRIBUTING.md](../../CONTRIBUTING.md#setup)), plus `git`, `jq`, `curl`, `unzip` and an authenticated `gh` (`gh auth login`). To start from what customers get, you need [WordPress Studio](https://developer.wordpress.com/studio/)'s `studio` CLI. To re-import a candidate, you need a local clone of [Blocks Engine](https://github.com/Automattic/blocks-engine): `import.sh` imports with its php-transformer at `trunk` or at a commit you choose, into a SQLite WordPress that `lab/import-loop/gates/bare-wp.sh` provisions. Homeboy is not needed. The loop runs on Linux and macOS: `gates/serve.sh` serves each site in its own process group with `setsid` where it exists and Perl's `POSIX::setsid` otherwise (macOS), and bounds the server's lifetime with `timeout` (or Homebrew's `gtimeout`) when either is installed. The loop's WP-CLI, `php <bare-wp>/wp-cli.phar`, prints a PHP deprecation notice on PHP 8.5; the checks that parse its output run it with `display_errors=stderr`, so the notice never reaches the JSON they read.

```sh
git clone https://github.com/Automattic/blocks-engine /tmp/loop/blocks-engine
```

Every capture records the Data Liberation Agent (DLA) release that made it, whoever ran it: DLA v0.42.0 and later write `producer` (`name`, `version`, and `package` when the caller passed `--producer-package`) and `captureOptions` (the resolved `acquisition`, `referenceSample`, `deferReference`, `routeLimit`, `routeSelection`, …) into `capture-receipt.json`. Evaluation, triage, the corpus and every gate compare with that release (`lab/import-loop/provenance.mjs`): `producer.package` when it is set, otherwise the release asset `v<version>/<name>-<version>.tgz` of the repository `compare-client.json` names (`repos.json`). A receipt without `producer`, from a capture made before DLA v0.42.0, stops evaluation with `capture_producer_missing`: capture the site again with a current release.

## 1. Import

### First measurement: a Studio import

Measure first what customers get: `studio create --from` captures the source with the newest DLA release and imports it with the newest Static Site Importer release. `--keep-source` keeps the capture at `<site>-source/<hostname>/`:

```sh
studio create --from https://example.com/ --keep-source --path /tmp/loop/example --skip-browser
```

Studio prints the site's URL (for example `http://localhost:8881`). Feed [step 3](#3-evaluate) the Studio values:

| `evaluate.mjs` argument | Studio value |
|---|---|
| `--site` | the site path, `/tmp/loop/example` |
| `--wp-url` | the site's URL, `http://localhost:8881` (`studio site status --path /tmp/loop/example`) |
| `--source` | the kept source directory, `/tmp/loop/example-source` (it holds the capture as `example.com/`) |
| `--wp-cli` | `studio wp`: the checks run it as `studio wp --path=<site> <command>` |

What a Studio capture measures: the released capture client and importer exactly as a customer runs them, on the routes Studio captured. What it can't:

- **Routes past the time budget.** Studio captures with DLA's default route budget (`captureOptions.routeLimit: "time-budget"`, about 17 minutes of capture). Routes it left out (`summary.routesOmitted`) were never imported nor measured; evaluation reports them as one `capture_routes_omitted` blocker, so the verdict is never `accepted` on partial coverage.
- **Parity on unsampled routes.** Studio freezes reference evidence for DLA's default sample, the homepage only (`captureOptions.referenceSample: 1`), and defers even that (`deferReference: true`): the capture declares its reference cells in `reference-stage.json` but observes none. `evaluate.mjs` freezes them once, into the kept capture, with the capture's own release (`data-liberation reference <capture>`, which Studio's own `compare` runs in place too), so every later pass compares with the same frozen evidence; when that fails, compare retries it in its working copy. A deferred reference is observed after export, so it cannot feed image renditions or entrance poses back into the exported site. Every other route has no reference: each of its cells is a `visual_parity_unsampled` blocker, and a cell whose reference could not be frozen is a `visual_parity` blocker with subject `reference_missing`. Missing cells are never inferred from the sampled ones.
- **Candidates.** Studio imports released versions only. To measure a Blocks Engine commit or an importer change, re-import with `import.sh` (below and [step 2](#2-re-import-a-candidate)); it captures every route with full reference evidence.

### Re-import with `import.sh`

`lab/import-loop/import.sh` captures and re-imports in one command, exactly as the automated loop does:

```sh
bash lab/import-loop/import.sh https://example.com/ /tmp/loop/example-p1 /tmp/loop/example-capture /tmp/loop/blocks-engine \
  > /tmp/loop/example-p1.json
```

Arguments: the URL, a pass directory (`<slug>-p<N>`; it is replaced each run), the capture directory and the Blocks Engine clone, then optionally a full Blocks Engine commit SHA (default: the tip of `origin/trunk`). It:

1. resolves the latest DLA release, as `lab/import-loop/compare-client.json` names it;
2. captures the source into the capture directory with that release, `--producer-package <release asset URL>` and `compare-client.json`'s `capture_args` (`--reference-sample all --route-limit all`), so reference evidence is frozen for every route, resuming routes that failed transiently. The receipt records the release (`producer.package`) and the options (`captureOptions`);
3. downloads the newest Static Site Importer release zip and re-imports the capture into a SQLite WordPress (`<pass>/site`, from the template at `<pass dir's parent>/bare-wp`) with the transformer from the chosen Blocks Engine commit (`gates/reimport.sh`), and serves the site on `127.0.0.1`;
4. prints the inputs `evaluate.mjs` takes as JSON on stdout (progress and the capture log go to stderr), or to the file `HOMEBOY_STEP_OUTPUT` names when that is set:

```json
{ "url": "https://example.com/", "site": "/tmp/loop/example-p1/site", "site_url": "http://127.0.0.1:<port>",
  "source": "/tmp/loop/example-p1/source", "wp_cli": "php /tmp/loop/bare-wp/wp-cli.phar",
  "log": "…", "blocks_engine": "<sha>", "ssi_zip": "…", "ssi_release": "v…" }
```

The capture and visual parity run in the DLA release's own Playwright. If the capture log (`<pass>-capture.log`) reports `browser-unavailable`, install that release's Chromium and run `import.sh` again:

```sh
npx --yes --package="$(jq -r .producer.package /tmp/loop/example-capture/capture-receipt.json)" -c 'playwright install chromium'
```

Starting a pass stops the servers of the same slug's earlier passes; `evaluate.mjs` serves a pass's site again before measuring it. The capture is frozen: the next run with the same capture directory re-imports it without capturing again, so results are comparable. It captures again only when the kept receipt's `producer.package` is not the latest DLA release, or its `captureOptions` differ from `compare-client.json`'s `capture_options` (the options `capture_args` resolve to). WP-CLI for the imported site is `<wp_cli> --path=<site>`.

## 2. Re-import a candidate

To measure a change, run `import.sh` again with a new pass directory and the same capture directory:

- a Blocks Engine fix: pass its full commit SHA as the fifth argument (it is fetched from `origin` when the clone lacks it);
- an importer fix: set `SSI_SOURCE` to a candidate importer checkout; its files are laid over the release's.

```sh
bash lab/import-loop/import.sh https://example.com/ /tmp/loop/example-p2 /tmp/loop/example-capture /tmp/loop/blocks-engine <engine sha> \
  > /tmp/loop/example-p2.json
```

`import.sh` keeps its own capture: to compare a candidate with a Studio import, evaluate both and pass the Studio import's `findings.json` as `--before`. For a bounded single-URL handoff into the fixture matrix, see [URL loop intake](#url-loop-intake).

## 3. Evaluate

`evaluate.mjs` renders every source and imported route at 390, 768 and 1440 px (`WIDTHS` in `lab/import-loop/visual.mjs`), opens each imported route in the block editor, runs the theme and quality checks, and writes `findings.json` into `--out`. For a Studio import, pass the Studio values from step 1:

```sh
node lab/import-loop/evaluate.mjs --url https://example.com/ \
  --source /tmp/loop/example-source --site /tmp/loop/example \
  --wp-url http://localhost:8881 --wp-cli 'studio wp' \
  --out /tmp/loop/example-studio-eval
```

For an `import.sh` pass, feed it `import.sh`'s output:

```sh
pass=/tmp/loop/example-p1.json
node lab/import-loop/evaluate.mjs --url "$(jq -r .url $pass)" \
  --source "$(jq -r .source $pass)" --site "$(jq -r .site $pass)" \
  --wp-url "$(jq -r .site_url $pass)" --wp-cli "$(jq -r .wp_cli $pass)" \
  --out /tmp/loop/example-p1-eval
jq '{verdict, blockers: [.findings[] | select(.severity == "blocker") | .check]}' /tmp/loop/example-p1-eval/findings.json
```

`--source` is the directory holding the capture as `<hostname of --url>/` (`import.sh` links it there; Studio keeps it there). `--wp-cli` is split on whitespace and run as `<command> --path=<site> <wp arguments>`, so a prefix such as `env HOME=/path studio wp` works too. Evaluation reads the capture's client from `<source>/<hostname>/capture-receipt.json` and stops with `capture_producer_missing` when the receipt names none. Pass `--before <previous findings.json>` to compare with a previous pass; an `--out` named `<slug>-p<N>-eval` picks up `<slug>-p<N-1>-eval/findings.json` automatically. Parity runs the capture's DLA release through `npx` (its Chromium: install it as in step 1 with the package `lab/import-loop/provenance.mjs` resolves) and the editor checks use this repository's Playwright Chromium (prerequisites); parity requires evidence for every captured route and width. Missing cells stay blockers; they are never inferred. `evaluate.mjs` exits 1 (after writing `findings.json`) when a check could not run.

Theme quality has one measurement per property. The plugin's block theme scorecard ([block-theme-scorecard.md](block-theme-scorecard.md)) measures the theme's static properties on every import: template coverage per source page type, shared shell, saved navigation, presets and literal block style values, element styles, theme metadata, template economy, class naming, content quality and shipped assets. The import report carries one finding packet per failing check (`finding_packets.packets[]`, type `block_theme_scorecard_check`), and `checks.mjs` (`scorecardFindings`) reports each as a finding with stage `theme`, check `theme_scorecard_<check>`, subject the check name, evidence `{ measured, pass_threshold }`, and `owner_repo` from the scorecard's routing (`static-site-importer` for `theme_metadata`, `blocks-engine` for the rest). Every scorecard finding is a blocker except `theme_scorecard_content_quality` (it counts provider form blocks as custom blocks, #3123, and restates the editor checks) and `theme_scorecard_proportionate_assets` (a provisional shipped-CSS ratio; `theme_css_weight` measures the CSS each route loads), which are advisory. `lab/import-loop/theme.mjs` keeps only what needs a rendered page or a Global Styles round trip: `theme_css_weight`, `theme_live_restyle` and `theme_style_ownership`.

`findings.json` has `schema: "import-loop/findings/v1"`, `verdict` (`findings` or `accepted`), the routes and widths measured, and `findings[]`. Each finding has:

- `signature`: the first 12 hex characters of a SHA-1 over `[stage, check, owner_repo, subject]`. It is stable across passes, so a defect keeps its id and an issue carrying `Loop signature: \`<signature>\`` tracks it.
- `severity`: `blocker` or `advisory`. `restyle_coverage_low`, `quality_status`, `block_repeated_structure`, `block_duplicated_content_unverified`, `theme_scorecard_content_quality` and `theme_scorecard_proportionate_assets` are advisory (`lab/import-loop/checks.mjs`); every other check is a blocker.
- `stage`, `check`, `owner_repo`, `subject`, `evidence` and `occurrences[]` (route, width and evidence for each cell where it was seen).

## 4. Find the owning repository

`owner_repo` names the repository that must change. `lab/import-loop/repos.json` maps it to GitHub, branch and stage:

| `owner_repo` | Owns |
|---|---|
| `data-liberation-agent` | Capture: which routes, documents, assets, interaction states and evidence exist. |
| `blocks-engine` | Conversion: the php-transformer's blocks, theme projection, editability and the WordPress site plan. |
| `static-site-importer` | WordPress materialization: intake, pages, theme files, navigation, media, providers and the import report. |

Confirm ownership before filing: apply the [owning-layer rules](../../CONTRIBUTING.md#owning-layer-rules). A defect visible after import is not automatically an importer defect.

## 5. Reduce

Reduce the page to the smallest version that still shows the defect. A predicate is a command that exits **0 while the defect is still present**, 1 once it is gone and 2 on infrastructure failure. The loop's predicates live in `lab/import-loop/predicates/<check>.mjs` (`core_html_block_count`, `covering_element`, `emits`, `image_distorted`, `image_missing`, `non_core_block`, `raw_html_companion_block_count`, `render`) and take `<php-transformer dir> <candidate page>`. They read:

- `PREDICATE_TARGET`: JSON `{ subject, route, width, evidence }` from the finding occurrence;
- `WORDPRESS_PATH`: a WordPress with SSI active;
- `WP_CLI`: the WP-CLI command (default `studio wp`).

```sh
PREDICATE_TARGET='{"subject":"…","route":"/","width":1440,"evidence":{}}' \
WORDPRESS_PATH=/tmp/loop/example-p1/site WP_CLI='php /tmp/loop/bare-wp/wp-cli.phar' \
node lab/reduce-finding.mjs --input /tmp/loop/example-capture/website/index.html --output /tmp/reduced \
  --predicate 'node lab/import-loop/predicates/core_html_block_count.mjs /path/to/blocks-engine/php-transformer {candidate}' \
  --stage materialization --name <signature>
```

`lab/reduce-finding.mjs` parses HTML with parse5 and CSS with a block-aware parser. It runs hierarchical delta debugging: ddmin over each level of the element tree, then unwrapping elements, dropping attributes and shortening text, then ddmin over CSS rules (including whole at-rule blocks and rules nested in `@media`/`@layer`) and declarations. It repeats until a round changes nothing or `--max-calls`/`--timeout-ms` runs out. Instead of `--predicate`, `--report-command '<cmd {candidate}>' --check '<path> <op> <value>'` checks a JSON report the command prints for each candidate, for example `--check 'metrics.raw_html_block_count > 0' --stage editability`.

The output directory holds `source.html` (the reduced page), `reduction.json` (counts, budget use and a failure signature) and `fixture.json`, a `blocks-engine/php-transformer/visual-parity-fixture/v1` fixture with 390 px and 1440 px viewports. Pass `--target-command '<cmd {source}>'` to write the transformer's WordPress render to `target.html`; without it the target is a placeholder (`metadata.target_status: "placeholder"`). The signature digests stage, check, blocks and structural features (tags, CSS property names, at-rules, selector features, value functions) and ignores names, text and literal values. Predicates can also be functions: `reportPredicate`, `editabilityPredicate` (Blocks Engine editability metrics such as `raw_html_block_count` or `max_nesting_depth`) and `visualParityPredicate` (visual parity report `reason_code`).

A check with no predicate yet cannot be reduced automatically; write the predicate first.

## 6. File the issue

File one issue in the owning repository. Include the reduced page, the exact predicate command that reproduces it (and the commit it was checked against), the finding's routes and widths, and the line `Loop signature: \`<signature>\`` so later passes find the issue instead of filing a duplicate. Before filing, search for an open or closed issue that already carries the signature; reopen a closed one whose finding still reproduces.

## 7. Fix with a failing test

In the owning repository, add a test that fails on the bug and passes on the fix through the public interface, using the reduced page as a real fixture (see [test philosophy](../../CONTRIBUTING.md#test-philosophy)). In SSI, declare the test in `test-manifest.json`. Then make the smallest fix that turns it green.

## 8. Confirm on every route and width

A fix is confirmed only on the whole site, not on the reduced page. Re-import the same frozen capture with the fix ([step 2](#2-re-import-a-candidate): a Blocks Engine commit, or `SSI_SOURCE` for an importer change), re-run `evaluate.mjs` with `--before` the previous findings, and check:

- the finding's occurrence count drops in every route/width cell where it was seen;
- no unrelated blocker appears or grows, and no parity failure or missing evidence is new;
- no collateral restyling: elements outside the finding render as before;
- the import still completes.

`progress.mjs` compares block instance counts (not boolean predicate results) and reports `blockers.removed`, `added` and `unchanged` with before/after counts. `gates/accept.mjs` runs the same checks for one signature on chosen cells:

```sh
node lab/import-loop/gates/accept.mjs --url https://example.com/ --capture /tmp/loop/example-capture \
  --base-url <base wp url> --candidate-url <candidate wp url> \
  --base-site <base wordpress> --candidate-site <candidate wordpress> \
  --signature <signature> --cells '<route/width cells JSON>' \
  --wp-cli 'php /tmp/loop/bare-wp/wp-cli.phar' --out /tmp/accept
```

## 9. Open a pull request

Open the PR in the owning repository, linking the issue. Include the failing-then-passing test, the before/after finding counts on the full site and the AI disclosure required by [CONTRIBUTING.md](../../CONTRIBUTING.md#pull-requests). After it merges, the next import of the frozen capture should no longer report the signature.

## URL loop intake

`lab/corpus/url-loop-intake.mjs` retains one fresh capture from a caller-configured capture command, then passes that exact generated-artifact tree through SSI's existing fixture intake. It never interprets fallback counts as solved-site acceptance and does not run a matrix unless explicitly requested:

```bash
node lab/corpus/url-loop-intake.mjs https://example.com/ \
  --capture-command '["npx","--yes","--package=<package spec>","<bin>","{url}","--output","{output}"]' \
  --output-root /path/to/retained/capture \
  --run-matrix --static-site-importer /path/to/static-site-importer \
  --blocks-engine /path/to/blocks-engine
```

### Capture configuration

The harness names no capture producer. The caller supplies it:

| Setting | Flag | Environment | Default |
|---|---|---|---|
| Capture command: a JSON argv array. `{url}` (the normalized source URL) and `{output}` (the retained capture directory) are substituted in every element and must each appear at least once. | `--capture-command` | `SSI_URL_LOOP_CAPTURE_COMMAND` | none: the run is refused with `capture_command_missing` |
| Expected receipt schema | `--capture-receipt-schema` | `SSI_URL_LOOP_CAPTURE_RECEIPT_SCHEMA` | `blocks-engine-capture/capture-receipt/v1` |

A flag wins over the environment. A bare `argv[0]` resolves against the bounded child `PATH` (the configured Node directory plus the standard system directories), and the recorded command is the absolute program that ran. The command must write exactly one directory under `{output}` holding `capture-receipt.json` and a `website/` tree.

To run with Data Liberation Agent, use **v0.27.0 or later**; earlier releases write the retired `data-liberation/capture-receipt/v1` receipt and are blocked with `capture_receipt_schema_unknown`. For v0.27.0 (commit `2986ca1e386e994696d41a47e94edb8dd3665c43`, asset SHA256 `2611d686a804f0db20c1306fbfc807d8785a62040e462a555c2f02fb53cfedc3`):

```bash
export SSI_URL_LOOP_CAPTURE_COMMAND='["npx","--yes","--package=https://github.com/Automattic/data-liberation-agent/releases/download/v0.27.0/data-liberation-0.27.0.tgz","data-liberation","{url}","--output","{output}"]'
```

Pin an immutable release asset rather than a moving npm tag so repeated runs use the same producer bytes. The operator then supplies only the URL on later runs.

The resulting `url-loop-handoff.json` records derived SHA256 provenance for the normalized URL, receipt bytes and retained capture content, plus the capture receipt, observed component identities (the capture identity is the configured argv, its SHA256 and the expected receipt schema), normalized fixture, canonical matrix summary and artifact references when requested, stage failures, and replay commands. A capture receipt must declare the expected receipt schema, with `source.url` bound to the normalized URL and a complete route summary (`routesCaptured === routesDiscovered`, with no failed or skipped routes). Ambiguous artifact directories, partial captures, missing files and a missing capture command are blocked before SSI intake. A complete capture without a requested matrix is `needs_evaluation`; matrix evidence is accepted only when the selected fixture is explicitly `verified` in the canonical runtime evidence summary. WordPress/editor evidence remains owned by the existing [fixture matrix](fixture-matrix.md) and is required by solved-site promotion; this entrypoint never claims solved status.

## Automating the loop with Homeboy

`lab/import-loop/loop.json` is a [Homeboy](https://github.com/Extra-Chill/homeboy) workflow (`homeboy/workflow/v1`) that runs the cycle above unattended for one source URL. One pass is one workflow instance. Homeboy runs the steps, Cook fan-out, approval and the chain of passes; the scripts in `lab/import-loop/` hold the import-specific logic. `lab/import-loop/README.md` points here.

Each pass:

1. **imports** the site: the first pass captures every route with the latest released
   capture client (`compare-client.json`), freezing reference evidence for each
   one so every route is compared, and every pass re-imports that frozen capture through the latest Static Site
   Importer release with the Blocks Engine transformer at trunk (or a pinned SHA),
   replacing the copy shipped in the release zip;
2. **evaluates** the import (the checks below) into `findings.json`;
3. **triages** each blocker into a GitHub issue on its owning repository;
4. **cooks** a fix for each issue, accepted only if the whole-site gate measures
   its finding reduced with nothing else regressed;
5. **confirms** each fix PR by re-measuring its exact head merged onto what
   the pass measured: a Blocks Engine head as the transformer, a Static Site
   Importer head as the importer, and a Data Liberation Agent head as the
   capture client, which re-exports the pass's frozen capture and compares with
   itself (`gates/client-candidate.sh`), and
6. **merges** it once it is green, at that head. Each Cook's fix is confirmed
   and merged as soon as that Cook settles (a `per_item` step), and open fixes
   no Cook works this pass are confirmed alongside the Cooks;
7. **scores** the pass into `<runs>/<slug>-scoreboard.jsonl`.

A refuted fix goes back to a Cook on its own branch. Each rework is recorded
on the issue and counts toward its Cook cap like a failed Cook, so a fix that
keeps failing reaches a design round and then an exception; an excepted
finding's refuted PR is closed.

It starts the next pass until no blocker is left with an issue to work on,
the blockers are unchanged for 3 passes, or 60 passes have run.

### `loop.json` workflow

Steps, in order: `tools`, `import`, `evaluate`, `bisect`, `triage`, `cook`, `confirm_uncooked`, `confirm`, `score`. Homeboy's `next_pass` starts the next pass while triage reports work to continue, for at most 60 passes (`max_iterations`), and stops when the `score` progress key is unchanged for 3 passes (`stop_unchanged`). Each pass has a 400-step-run budget and a 36-hour deadline. Cook items and per-item confirm (which merges) may fail without ending the chain (`"join": {"min_succeeded": 0}`): the next pass sees the same findings and tries again.

Inputs:

| Input | Default | Meaning |
|---|---|---|
| `url` | required | Source URL. |
| `slug` | required | Run name; reusing a slug continues that site's captures and issues. |
| `loop_dir` | required | `lab/import-loop` directory of the checkout. |
| `tools_repo` | required | Checkout whose `tools_ref` each pass pins (`tools.sh`). |
| `tools_ref` | `origin/main` | Commit-ish the loop's scripts are pinned to each pass. |
| `runs_dir` | required | Where passes, clones and scoreboards are kept. |
| `blocks_engine` | required | A Blocks Engine clone the loop owns; it is fetched and reset each pass. |
| `blocks_engine_sha` | `""` (trunk) | Full commit SHA to pin the transformer. |
| `cook_model` | required | Model route Cook uses (see `homeboy agent-task providers`). |
| `cook_placement` | `auto` | As `homeboy agent-task cook --placement`. |
| `cook_priority` | `high` | Cook priority. |
| `wp_cli` | `studio wp` | WP-CLI command for the imported site. |
| `corpus`, `corpus_sites` | `""` | Frozen-capture corpus that confirm uses to refute fixes that regress other sites. |

`run.sh` (below) fills every input except the model. To call Homeboy directly, from the repository root (the host needs `studio`, an authenticated `gh`, PHP, Node and this repository's `npm ci` with Playwright Chromium):

```sh
homeboy workflow run "$PWD/lab/import-loop/loop.json" \
  --input url=https://example.com/ --input slug=example \
  --input loop_dir="$PWD/lab/import-loop" --input tools_repo="$PWD" --input runs_dir=/path/to/runs \
  --input blocks_engine=/path/to/blocks-engine-clone --input cook_model=<model> \
  [--input cook_placement=auto] [--input wp_cli='studio wp'] \
  [--notification-transport <transport> --notification-route <route>]
homeboy runs show <instance>
```

`confirm.mjs` merges with [`homeboy git pr merge-when-green`](https://github.com/Extra-Chill/homeboy/blob/main/docs/commands/git.md#exact-head-green-merge): each PR confirm did not refute merges at the head confirm checked, once its checks are green.

### Run the loop

Give it a URL:

```sh
LOOP_COOK_MODEL=<model route> lab/import-loop/run.sh https://example.com/
```

`run.sh` derives the slug from the URL's host and path, keeps runs in
`$LOOP_RUNS_DIR` (default `~/loop-runs`), and keeps its own Blocks Engine
clone at `<runs>/clones/blocks-engine`, fetching `trunk` into it each pass.
This measures merged engine fixes without waiting for a Blocks Engine or SSI
release. To reproduce against a fixed engine revision, set
`LOOP_BLOCKS_ENGINE_SHA` to its full commit SHA (`blocks_engine_sha` in the
workflow). The pass records the selected SHA and uses that same transformer for
triage and candidate comparisons. SSI and capture-client code still come from
published releases; the loop does not poll for releases containing particular fixes.
Reusing a slug continues that site's captures and issues; pass a second
argument for a fresh run. `LOOP_COOK_PLACEMENT` and `LOOP_WP_CLI` override
the workflow defaults (`auto` and `studio wp`), and any further arguments,
such as `--notification-transport` and `--notification-route`, go to
`homeboy workflow run`.

Each pass first pins the tools at the current commit of `$LOOP_TOOLS_REF`
(default `origin/main`) in the checkout it was started from (`tools.sh`), so a
merged change to the loop's scripts reaches every running chain on its next
pass. Set `LOOP_TOOLS_REF` to a commit to hold a run on fixed tools. A change to
`loop.json` itself takes effect on the next launch. The capture client is the
latest release of `compare-client.json`'s repository, resolved each pass; when
a newer one is released or its arguments change, the next pass captures the
site again, and evaluate, triage and every gate compare with the client the
capture was taken with.

A pass runs one Cook and one confirm per tracked blocker, each with retries, so
its step budget (`max_step_runs`, 400) only guards against a runaway pass; the
36-hour deadline bounds a stuck one.

`homeboy runs show <instance>` reports progress. Pass output lands in
`<runs>/<slug>-p<N>-{eval,triage,confirm}/`.

#### Keep chains going (supervisor)

A chain stops when triage has nothing left to cook, after `stop_unchanged`
passes without progress, or when a pass fails. `supervise.json` is a Homeboy
cadence that restarts it when that is worth doing. Every 15 minutes, while no
import-loop chain runs, `supervise.mjs` takes each listed site's latest chain
(`<site>-s<N>`), in order, and does one thing:

- relaunches it as `<site>-s<N+1>` when something its last pass depended on
  changed since that pass scored: one of its triage issues closed or got
  guidance (any comment that is not one of the loop's own notes), the loop's
  tools changed on `origin/main`, or the capture client was released;
- retries once a chain whose pass failed or ran out of budget;
- otherwise reports once why the chain stopped, and once when a site is solved.

A site whose last two relaunches did not reduce its blockers or occurrences is
halted and reported; guidance on one of its issues lifts the halt. State lives
in `<runs>/.supervisor.json`. Reports go through `report.json`, whose step
output carries a `notify` message that Homeboy delivers once to the given
notification route, one message per decision:

```sh
homeboy workflow run lab/import-loop/supervise.json \
  --input sites=base44-imb,lovable-apex --input runs_dir=<runs> \
  --input tools_repo=<checkout> --input launcher=<program> \
  --input notification_transport=discord.run-completion --input notification_route=<route>
```

The launcher is called as `<launcher> <site> <slug>`: `run.sh`, or a wrapper
that sets its environment. `homeboy workflow cancel import-loop-supervisor`
stops the supervisor.

### Frozen-capture corpus

Keep `<corpus>/<site>/capture/` (its `capture-receipt.json` names the client
that made it, and frozen reference evidence) for names in `sites.json`. A
capture made before DLA v0.42.0 names no client in its receipt: replay reports
it `unmeasured` with `capture_producer_missing`. The loop recorded the client
of its own captures beside the receipt in `.capture-client.json`, and
`node lab/import-loop/adopt-capture-producer.mjs <corpus>/*/capture` copies it
into the receipt as `producer`; a capture without that file must be captured
again. While no corpus site can be measured, no baseline records and every
pull request's `import-loop/corpus` status is `error`: `corpus-pr.mjs`
announces that once per baseline through its step's `notify` output. From the
worktree root:

```sh
node lab/import-loop/corpus.mjs record --corpus /data/corpus --blocks-engine /src/blocks-engine --sites agency,bolt-lumen --ssi-zip /tmp/static-site-importer.zip
node lab/import-loop/corpus.mjs replay --corpus /data/corpus --blocks-engine /src/blocks-engine --sites agency,bolt-lumen --jobs 2 --out /tmp/corpus-results
node lab/import-loop/corpus.mjs replay --corpus /data/corpus --blocks-engine /src/blocks-engine --sites bolt-lumen --variant no-box-tree
node --test lab/import-loop/tests/corpus.test.mjs
node tools/run-test-manifest.mjs --check
# Acceptance repro (when the frozen fixtures and gate are installed):
SSI_ZIP=/tmp/static-site-importer.zip SSI3249_CORPUS=/data/corpus SSI3249_BE=/src/blocks-engine bash /path/to/ssi3249-gate.sh
```

`--blocks-engine` also accepts its `php-transformer` directory;
`--importer-source` overlays candidate importer sources on the latest SSI release.
The release zip comes from `--ssi-zip <zip>` or `SSI_ZIP` when given, so a gate
needs no `gh` auth; otherwise `ssi-release.sh` downloads the newest uploaded
release, as `import.sh` does. The recorded release tag is read from the zip's
plugin header. `BARE_WP` reuses an existing `gates/bare-wp.sh` install. The only
network access a replay needs is `npx` fetching the capture's client package
(and WordPress itself when no `BARE_WP` install is given).
Record writes each site's `expected.json`, including the transformer SHA, SSI
release, client package and per-state scores. Replay uses the capture's own client
package and the loop's compare/report contract, in parallel (default half the
available CPUs). Each worker stops its own server in `finally`. Original captures
are never modified; `no-box-tree` imports a working copy with every directory
named `box-tree` removed, and compares against the full capture, so the frozen
reference is still proven. Logs and artifacts remain under `--out`; without
it, each site's scratch import is removed once measured.

Stdout is one JSON document with `sites` and `regressed`. A class appearing or
growing within a state/profile, or a passing cell failing, is a regression;
reductions are also reported as improvements. Missing evidence is `unmeasured`,
not an improvement. Regressions and unmeasured sites exit 1. The only exception
is a source cell already marked `readiness.ready: false` in the frozen reference:
record preserves it as `frozen_unmeasured` with its readiness evidence. Replay
reports that same unavailable source cell explicitly without failing the site;
it never counts as passing, and candidate-side failures are not exempt. Do not overwrite
baselines to hide a flapping class: investigate identical-transformer disagreements
and retain the evidence before adopting any explicit instability exception.

Each site result also carries `metrics`, measured from the import by WordPress
itself (`structure.php` through `wp eval-file`: `parse_blocks` over published
pages, templates and template parts): `groups`, `single_child_groups`
(`core/group` with exactly one non-null inner block), `max_depth`, and theme CSS
bytes per captured route (`css.max_route`, `css.max_route_bytes`,
`css.total_bytes` over routes; theme stylesheet files and non-core inline styles,
as `theme_css_weight` counts them). Record stores them in each baseline beside
`cells`; replay reports the baseline's as `baseline_metrics`. A failure to
measure them is `metrics_error`, never a lost cell verdict. The `measure` mode
replays without recording or comparing. `--repeat N` (record and measure)
replays each site N times: a cell passes only when every replay passes it, and
measured cells the replays disagree on count as `flaky_cells`.

#### Corpus no-regression checks

Two consumers hold every change to the corpus (`corpus-check.mjs`). Each records
one baseline per Blocks Engine trunk and importer release under
`<corpus>/.baselines/`, and replays a candidate head against it. A regressed
site is replayed a second time, and only cells that fail both replays count.

- **The loop's confirm step** (`LOOP_CORPUS`, `LOOP_CORPUS_SITES` in `run.sh`)
  refutes its own fix when it regresses another site. It records the regressed
  cells on the pull request, and the next triage reworks the head.
- **Every other open pull request** in Blocks Engine and the importer gets the
  commit status `import-loop/corpus` from `corpus-pr.mjs`. Run it on the corpus
  machine on the `corpus-pr.json` cadence:

```sh
BARE_WP=<bare-wp> homeboy workflow run lab/import-loop/corpus-pr.json \
  --input tools=<checkout> --input corpus=<corpus> --input runs_dir=<runs> \
  --input sites=agency,bizcasual,bolt-lumen,replit-zach,sdnunca
```

Like the loop, each run first pins the tools at `origin/main` of the `tools`
checkout (`tools.sh`), so merged tool changes apply on the next run without
updating the checkout. The cadence keeps the workflow definition it was
registered with: re-register it after the definition itself changes.
Each head is measured once, most recently updated first, up to `max` per run.
A head whose last status is `error` (the replay could not measure it) is measured again.
A head that conflicts with its base is skipped.
Each head's structure and weight that moved against the trunk baseline follow
its cell verdict in the status (`squarespace-bedford 1-child 576→540`), and the
step output lists every site's `metrics` before and after.

#### Daily trunk scoreboard

`corpus-trunk.mjs` replays all 8 sites (`sites.json`) at Blocks Engine trunk tip
with the latest importer release, twice (`--repeat 2`, the noise floor), and
appends one row per site to the append-only `<corpus>/.trend.jsonl`: `date`,
`trunk`, `release`, `passing`, `verified`, `flaky_cells`, `groups`,
`single_child_groups`, `max_depth`, `css_max_route(_bytes)`, `css_total_bytes`,
and anything `unmeasured`. It prints today against each site's previous row,
with changed values as `was→now*`; that table is the step output the
notification carries. Run it daily on the corpus machine:

```sh
BARE_WP=<bare-wp> homeboy workflow run lab/import-loop/corpus-trunk.json \
  --input tools=<checkout> --input corpus=<corpus> --input runs_dir=<runs> \
  --notification-transport discord.run-completion
```

### Regression attribution

After evaluation, `bisect.mjs` runs alongside triage when `progress.added` is
non-empty and the preceding pass's `triage.json` records a different Blocks
Engine base. It searches non-release first-parent commits using the same
capture and importer zip, comparing only added signatures on their recorded
cells. It first probes both ends of the range on this capture and keeps only
signatures that grow between them: a count that moved between passes but not
between the ends is measurement noise, and the step ends `not_reproduced`
after that one round. The fresh probe of the previous base is the baseline.

Triage never waits for the bisect. It reports this pass's attribution if it is
already complete, else the previous pass's, on the regressed issues and the
culprit PR, and adds the culprit to those issues' Cook prompts.

`<slug>-p<N>-bisect/bisect.json` records probes, signatures, the boundary and
culprit PR (including its diff stat), or an inconclusive narrowed range.
Build, import and unmeasured-check failures never name a culprit. The search
uses at most `ceil(log2(N)) + 1` probes, at most two simultaneous workers within
`checkHeads`' CPU-derived width, and a step deadline. A runs-directory cache
keyed by site and both bases avoids repeating a range, including inconclusive
ranges. Trunk history is assumed monotone for the added signatures.

Triage joins attribution before producing Cook prompts, posts retry-safe
`import-loop:regressed-by` comments on tracked findings and the culprit PR,
and adds the cause and diff stat to affected Cook guidance. Standalone
replays may override `--prev`, `--cur`, `--previous` and `--previous-findings`;
they also require `--findings`, `--source`, `--ssi-zip`, `--blocks-engine` and
`--work`. Normal workflow runs derive preceding artifact paths from `--slug`
and `--iteration`.

### Shared import checks

`evaluate.mjs` and `gates/accept.mjs` call `checks.mjs`. Parity runs the pinned
Data Liberation release through `npx --yes --package=<release tgz>` (as Studio
does), records the exact command and log, and requires evidence for every
captured route at 390/768/1440. Missing cells remain blockers; they are never
inferred from a sampled pass. Install that release's Playwright Chromium before
running. Capture evidence is copied into the output directory and never edited
in place.

Editor checks open imported pages, inspect parsed blocks, exercise selection,
List View, saved text, and bounded Media Library replacement of every non-inert
image, and restore post content. Each image probe reports its own finding,
named by the image's src path or anchor, so a Replace failure names its image.
A List View failure reports the group count, total block count, max depth, and
the deepest root-to-leaf chain with each level's className/anchor
(`list-view.mjs`), so the finding names the DOM chain to inspect in the capture.
Theme checks run authenticated browser REST requests and render a reversible
Global Styles restyle; static theme properties come from the scorecard. These are disposable test imports: authentication resets
the first administrator's password, as the previous editor checker did.

The editor checks have their own end-to-end smoke test,
`lab/import-loop/tests/editor-smoke.test.mjs`. It provisions a bare WordPress
with `gates/bare-wp.sh`, serves it with `gates/serve.sh` as every gate site is
served, and uses the bundled block theme's shared header and footer template
parts. A known-good page (heading, paragraph, button, styled group and a Media
Library image) must produce zero `editor_*` findings. A broken page (raw HTML
text and CSS that outranks a group's padding control) must produce
`editor_real_controls`, `editor_saved_text` and `editor_block_controls`. When
Gutenberg renames a control or changes a dialog, this test fails, instead of the
loop filing a false blocker against every site. It skips with the reason when
PHP with SQLite, the WordPress download or Playwright Chromium is unavailable.
`IMPORT_LOOP_EDITOR_SMOKE=require` turns a skip into a failure, and
`IMPORT_LOOP_BARE_WP` reuses an existing bare install. CI runs it when
`lab/import-loop/` changes and every day.

```sh
npx playwright install chromium
node --test lab/import-loop/tests/editor-smoke.test.mjs
```

Quality checks hold the import to what developer-built block themes do
(`quality.mjs`). A page of 25 or more blocks may have at most 1.1 groups per
content block and a nesting depth of 10, and at most 10% of the site's block
style values may be literal rather than theme presets (CSS-wide keywords such
as `inherit` count as neither; the scorecard's `design_tokens` check measures
an import's share). Each threshold sits just past the maximum
`calibrate.mjs` measures across Twenty Twenty-Five, Twenty Twenty-Four, Ollie
and Frost; rerun it with more themes or `--site <imported WordPress>` to see an
import against them. Each route may load up to the larger of 90 KB or its
captured source CSS weight in theme CSS beyond Global Styles and core block
styles. Source weight includes inline `<style>` text and the route's captured
linked stylesheets, using the same decoded-text accounting as imported CSS.
Missing source CSS falls back to 90 KB and is marked unmeasured in evidence.
Developer block themes load 1.5-36 KB, and Extendable, the heaviest measured,
85 KB; larger builder imports are held to no heavier than their source. A structure repeated three or more times on a page stays
an advisory, because developer pages repeat cards from one pattern too.

`block_duplicated_content` (`duplicated-content.mjs`, a blocker owned by
`blocks-engine`) catches content a builder put in one document twice and hid
per breakpoint with CSS. It collects text runs (12 or more characters) and
images (by upload source) from each page's saved post content, renders the
frontend at each evaluated width, and reports content saved more than once
whose copies show at disjoint widths. Evidence lists each duplicate's text or
src, occurrence count, and each copy's visible widths and block path. Copies
visible at the same widths are repeated structure, not duplication. A route
that also has a `source_device_documents` finding carries its signature.

Owner metadata checks (`site-metadata.mjs`, stage `owner_metadata`) measure
what an owner sees first in wp-admin. One WP-CLI evaluation reads the Site
Title, Tagline, each imported page's title, slug and content, and every
attachment's upload files; there is no browser pass. Each check is a blocker
and a whole-site finding (it has no page predicate), with its expected and
actual values in the evidence:

| Check | Expected value | Subjects and owner |
|---|---|---|
| `site_title` | The capture receipt's `title`, the `site_title` the import is given. | `blogname` (`static-site-importer`); `capture_site_title` (`data-liberation-agent`) when the receipt has no title. |
| `site_tagline` | SSI's tagline evidence order from the capture's entrypoint ([site identity](../guides/site-identity.md#branding-evidence)): a JSON-LD `slogan`, the front page title's `site <separator> tagline`, the one tagline-classed statement outside `<article>`, then the meta description. A tagline the receipt records as `preserved_owner_value` is not checked. | `blogdescription` (`static-site-importer`). |
| `page_title`, `page_slug` | For each captured route's page, the site plan's `title` and the report's planned `slug` (SSI writes both verbatim). The front page keeps the plan title only when its document has a `<title>`, else `Home`. The plan is read from the run's kept `composed-result.json` matched by plan identity; without it only an empty title is reported. | `post_title`, `post_name`, `post_missing` (`static-site-importer`); `plan_title`, `plan_slug` (`blocks-engine`) when the plan names no title or slug. |
| `media_library_image` | Every raster image (`jpg`, `jpeg`, `png`, `gif`, `webp`, `avif`) a materialized page's content renders from the site's own host is an upload file of an attachment (original, scaled or registered size). Template parts, SVG icons and CSS backgrounds stay theme-owned by SSI's contract; images on other hosts are not the site's. | `not_attachment` (`static-site-importer`), counted by image. |

When the WordPress snapshot fails, `owner_metadata_unverified` marks the
evaluation incomplete (`UNCHECKED` in `progress.mjs`): `evaluate` exits
nonzero rather than let unseen blockers read as fixed.

`progress.mjs` compares block instance counts (not boolean predicate results).
Acceptance requires fewer own occurrences in the recorded cells, no growing or
new unrelated blocker, and no new parity failure or missing evidence. Output
contains `blockers.removed`, `added`, and `unchanged`, each with before/after
counts. Reduction predicates are diagnostics, not acceptance gates. The old
computed-style collateral and report-only editability gates were removed.
Parity findings are split by the scorer's failure class (title, link, motion,
text position, and any others it emits), each class its own finding, signature,
and owner — title is the imported site's identity, so it is owned by
`static-site-importer` while the rest stay with `blocks-engine`. A fix to one
class moves its own count; a cell without measured scores stays one unverified
finding.

Run:

```sh
node --test lab/import-loop/tests/progress.test.mjs
node lab/import-loop/evaluate.mjs --url <source> --wp-url <import> \
  --site <wordpress> --source <kept-source-parent> --out <pass-p1-eval> \
  --wp-cli 'php <wp-cli.phar>'
node lab/import-loop/gates/accept.mjs --url <source> --capture <capture> \
  --base-url <base> --candidate-url <candidate> \
  --base-site <wordpress> --candidate-site <wordpress> \
  --signature <finding-signature> --cells '<route/width cells JSON>' \
  --wp-cli 'php <wp-cli.phar>' --out <artifacts>
node lab/import-loop/confirm.mjs --triage <triage.json> \
  --blocks-engine <clone> --work <output>
```

`evaluate` accepts `--before <previous findings>` and automatically finds the
previous `-pN-eval` directory in the workflow's naming convention. Counts are
included in the workflow's stop-unchanged progress key.

A merged fix is confirmed live by the next pass: `evaluate` compares against
the previous pass (blockers removed, added, unchanged), and triage reopens a
closed issue whose finding still reproduces.

### Open limits

- Canvas parity compares the text, color and font an editor sees with the
  front end, not a screenshot (editor chrome would dominate one).
- The editor smoke test covers each check once, on one known-good and one
  broken page, not every block control.
