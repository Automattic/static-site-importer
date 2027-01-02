# The import loop

The import loop is how the importer gets better: take a real site, import it, measure what is wrong, find the repository that owns each defect, reduce it to a small reproducible case, fix it with a failing test, and confirm the fix on the whole site. This guide is the manual procedure: every step runs by hand on [WordPress Studio](https://developer.wordpress.com/studio/) with ordinary tools (PHP, Node, Playwright, `jq` and `gh`); steps 1–3 take you from a URL to a `findings.json`. The [import loop reference](import-loop-reference.md) explains how each check measures, how the acceptance gate decides, and the [Homeboy workflow](import-loop-reference.md#automating-the-loop-with-homeboy) that runs the same scripts unattended. You don't need it to follow the steps.

The loop measures; the importer never fails an import on these findings. Import quality gates are report-only (see [CONTRIBUTING.md](../../CONTRIBUTING.md#fidelity-scope)), so the loop's blockers are its own acceptance policy, not import failures.

## Acceptance bar

A source is accepted when the homepage and the captured routes that represent its templates, at 390, 768 and 1440 px and in the block editor, have:

- **no fallback or raw-HTML blocks**: no `core/html` blocks (`core_html_block_count`) and no raw-HTML companion blocks (`raw_html_companion_block_count`) standing in for content;
- **visual parity** with the capture at each width, except for the fixed parts of [WordPress's own login form](import-loop-reference.md#wordpresss-own-login-form);
- **live post listings**: a newly published probe appears on page one at 1440 px and on a 390 px touch-enabled iPhone profile (`listing_new_post`; a list that omits the newest posts is a selection and is not probed);
- **native, editable blocks with no validation errors**: no block Gutenberg reports invalid (`editor_invalid_block`, in post content and in the template and template parts around each page), no unexpected generated block (`non_core_block`; generated blocks core has no equivalent for are the advisory `non_core_block_no_core_equivalent`, [listed here](import-loop-reference.md#generated-blocks-with-no-core-equivalent)), and selection, List View, saved text and Media Library image replacement work in the editor.

`evaluate.mjs` reports `verdict: "accepted"` only when no finding has severity `blocker`. Advisory findings, including some failed theme scorecard checks, never block acceptance. A failed render, a route the capture lost or a template group with no captured representative does; pages the source itself lacks or gates don't ([source and capture limits](import-loop-reference.md#source-and-capture-limits)).

## Prerequisites

Once Node and npm are available (see [CONTRIBUTING.md](../../CONTRIBUTING.md#setup)), run `npm run loop:doctor` first from the repository root. Follow the printed fix commands and rerun it until the required checks pass. The command checks the tools, checkout dependencies and Chromium needed to measure the homepage and captured template routes and file findings. It uses Homebrew commands for some system tools; use your platform's package manager if you don't use Homebrew.

Capture, import, evaluate and confirming a released fix need no Homeboy. Confirming a fix before it merges, the default in [step 8](#8-confirm-the-fix-in-scope), does: `npm run build:dev-package` runs `homeboy review --placement local build`, so it needs Homeboy, its WordPress extension, Composer and the `../blocks-engine` checkout. `npm run loop:doctor` reports Homeboy, its WordPress extension and the Blocks Engine checkout as optional tools; missing optional items don't affect the exit status, and without them you confirm fixes after release instead. The automated loop never calls the global `studio` CLI: each pass uses the Studio nightly CLI installed with its pinned tools (see [the `import` step](import-loop-reference.md#the-import-step-import-stepsh)). `npm run loop:doctor` checks the Studio CLI `lab/import-loop/studio.sh` runs (`IMPORT_LOOP_STUDIO`, else `.studio-cli`), not a global `studio`, and prints `studio.sh`'s remedy when it is absent.

Every capture records the Data Liberation Agent (DLA) release that made it, whoever ran it: DLA v0.42.0 and later write `producer` (`name`, `version`, and `package` when the caller passed `--producer-package`) and `captureOptions` (the resolved `acquisition`, `referenceSample`, `deferReference`, `routeLimit`, `routeSelection`, …) into `capture-receipt.json`. Evaluation, triage, the corpus and every gate compare with that release (`lab/import-loop/provenance.mjs`): `producer.package` when it is set, otherwise the release asset `v<version>/<name>-<version>.tgz` of the repository `compare-client.json` names (`repos.json`). A receipt without `producer`, from a capture made before DLA v0.42.0, stops evaluation with `capture_producer_missing`: capture the site again with a current release.

## 1. Import

To measure a pass by hand, capture the source with the Data Liberation Agent (DLA) CLI, import the capture with `studio site create --from`, and [evaluate](#3-evaluate) the site. [Clean up old sites](#10-clean-up-studio-sites) as you go.

### Capture

Capture with the newest DLA release (v0.47.0 or later). `--route-limit templates` renders the homepage, entry navigation targets, and each discovered template group's representative and verification member in the browser without a global time window ([DLA #2419](https://github.com/Automattic/data-liberation-agent/issues/2419)). DLA can derive the other group members or record them as `route_omitted_by_template_sampling`. `--reference-sample all` freezes evidence for every browser-captured route. `--producer-package` records the release in the receipt (`producer.package`):

```sh
dla=$(gh release view -R Automattic/data-liberation-agent --json assets --jq '[.assets[] | select(.name | endswith(".tgz"))][0].url')
npx --yes --package="$dla" data-liberation https://example.com/ --output /tmp/loop/example-source \
  --producer-package "$dla" --reference-sample all --route-limit templates \
  --route-selection template-coverage --template-clusters
```

The capture lands at `/tmp/loop/example-source/<host and path>/`, the name DLA gives it: the URL's host and path, lowercased, with `/` and other characters outside `a-z0-9.-` turned into `-` (`lab/import-loop/capture-dir.mjs`, `node lab/import-loop/capture-dir.mjs <url>` prints it). For example `https://example.com/` lands at `/tmp/loop/example-source/example.com/`, and a free Wix site such as `https://user.wixsite.com/my-site/` at `/tmp/loop/example-source/user.wixsite.com-my-site/`. Keep it: it is frozen, and every later import of it is comparable. These are `lab/import-loop/compare-client.json`'s `capture_args`, so the capture matches what the automated loop measures. The capture and visual parity run in the DLA release's own Playwright; if the capture reports `browser-unavailable`, install that release's Chromium and capture again:

```sh
npx --yes --package="$dla" -c 'playwright install chromium'
```

### Import with Studio

Import the capture with the newest Static Site Importer release, as customers do:

```sh
studio site create --from /tmp/loop/example-source/example.com --path /tmp/loop/example --skip-browser
```

Studio prints the site's URL (for example `http://localhost:8881`). Feed [step 3](#3-evaluate) the Studio values:

| `evaluate.mjs` argument | Studio value |
|---|---|
| `--site` | the site path, `/tmp/loop/example` |
| `--wp-url` | the site's URL, `http://localhost:8881` (`studio site status --path /tmp/loop/example`) |
| `--source` | the capture's parent directory, `/tmp/loop/example-source` (it holds the capture as `example.com/`, or `<host>-<path>/` for a path-scoped URL) |
| `--wp-cli` | `studio wp`: the checks run it as `studio wp --path=<site> <command>` |

## 2. Re-import a candidate

To measure an unreleased importer or Blocks Engine change, build a development package and pass it to Studio with `--static-site-importer-path`, importing the same frozen capture into a new site. Building the package needs Homeboy (see [Prerequisites](#prerequisites)); once the change is released, pass the release zip instead and skip the build:

```sh
npm run build:dev-package -- --blocks-engine-path ../blocks-engine
studio site create --from /tmp/loop/example-source/example.com --path /tmp/loop/example-p2 --skip-browser \
  --static-site-importer-path build/static-site-importer-dev-<…>.zip
```

The package is this checkout's importer with the Blocks Engine checkout's committed `HEAD` (or `--blocks-engine-ref <ref>`) as its transformer; see [development packages](../../CONTRIBUTING.md#development-packages). Evaluate the new site with `--before` the previous pass's `findings.json`.

## 3. Evaluate

`evaluate.mjs` renders every source and imported route at 390, 768 and 1440 px (`WIDTHS` in `lab/import-loop/visual.mjs`), opens each imported route in the block editor, runs the theme and quality checks, and writes `findings.json` into `--out`. Pass the Studio values from step 1:

```sh
node lab/import-loop/evaluate.mjs --url https://example.com/ \
  --source /tmp/loop/example-source --site /tmp/loop/example \
  --wp-url http://localhost:8881 --wp-cli 'studio wp' \
  --out /tmp/loop/example-studio-eval
```

```sh
jq '{verdict, blockers: [.findings[] | select(.severity == "blocker") | .check]}' /tmp/loop/example-studio-eval/findings.json
```

`--source` is the directory holding the capture under the name DLA gives it for `--url` (the capture's `--output`; see [step 1](#capture)). A source an earlier pass laid out as `<hostname>/` is still read. `--wp-cli` is split on whitespace and run as `<command> --path=<site> <wp arguments>`, so a prefix such as `env HOME=/path studio wp` works too. Evaluation starts the site before measuring it and stops it when it exits through the Studio `--wp-cli` names (`studio wp` starts it with `studio site start`, keeping any prefix); without `--wp-cli`, through the loop's `lab/import-loop/studio.sh`. A start that fails is reported on stderr as `studio_start_failed`. Evaluation reads the capture's client from `<source>/<capture name>/capture-receipt.json` and stops with `capture_producer_missing` when the receipt names none. Pass `--before <previous findings.json>` to compare with a previous pass; an `--out` named `<slug>-p<N>-eval` picks up `<slug>-p<N-1>-eval/findings.json` automatically. Parity uses the capture's pinned DLA release and its Chromium; the editor checks use this repository's Playwright Chromium (prerequisites); parity requires evidence for every captured route and width. Missing cells stay blockers; they are never inferred. When a check cannot measure, `evaluate.mjs` records a blocker with `measured: false` and sends it to the tools lane, not the product lane.

The scorecards, the post-listing check and the performance budgets are described in [what evaluation measures](import-loop-reference.md#what-evaluation-measures).

Also walk through the site as its owner would, on the front end and in the block editor, in a headless browser. A problem you find that way with no matching finding is still a defect: take it through steps 4 to 9 like any other, without a signature.

Finish the evaluation before fixing anything. Then look for blockers no code change can clear, such as a block WordPress hasn't released yet or an acceptance rule that doesn't fit the source, and raise them right away: they need a decision from whoever owns the loop, and the source can't be accepted without one.

`findings.json` has `schema: "import-loop/findings/v2"`, `verdict` (`findings` or `accepted`), the routes and widths measured, and `findings[]`. `derived_routes` lists, apart from `routes`, the derived pages the import holds: pages the capture built from their template group's representative, which have no browser reference. Each entry is `{ route, checks }`, where `checks` names the checks that measured the page. Each finding has:

- `signature`: the first 12 hex characters of a SHA-1 over `[stage, check, owner_repo, subject]`. It is stable across passes, so a defect keeps its id and an issue carrying `Loop signature: \`<signature>\`` tracks it.
- `severity`: `blocker` or `advisory`. `restyle_coverage_low`, `quality_status`, `block_repeated_structure`, `capture_routes_uncompared`, `capture_routes_absent`, `capture_interactions_incomplete`, `non_core_block_no_core_equivalent`, `source_fixed_viewport`, `block_nesting_deep`, `block_wrapper_heavy`, `editor_list_view`, `theme_scorecard_content_quality`, `theme_scorecard_proportionate_assets`, `theme_scorecard_design_scale`, `theme_scorecard_class_naming` and `commerce_scorecard_operator_readiness` are advisory (`lab/import-loop/checks.mjs`); every other check is a blocker.
- `wordpress_login_forms` is an intended difference, not a finding: a captured login form imports as WordPress's own form. An entry with `accepted: false` lists the `differences`, and its page is compared as served ([how it is judged](import-loop-reference.md#wordpresss-own-login-form)).
- `source_fixed_viewport` covers a source that declares a fixed-width viewport (`width=1100`), which a phone lays out at that width and scales down. The import keeps core's `width=device-width` viewport and its receipt names the loss (`viewport_metadata_not_core_default`). On those routes, phone cells narrower than the declared width are compared with the source's viewport applied to the import, so `visual_parity` still reports every other difference. The advisory records `served_layout_width` and `served_scroll_width`, measured with the viewport visitors really get: a scroll width above the layout width means the page scrolls sideways on a phone. A page whose loss the receipt does not name, or that does not serve core's viewport, is compared as served.
- `stage`, `check`, `owner_repo`, `subject`, `evidence` and `occurrences[]` (route, width and evidence for each cell where it was seen). Route-bearing cells include `source_route`, the capture route, even when `route` is a different WordPress permalink. Triage uses `source_route` to find capture documents (falling back to `route` for older results). If a document is missing, triage marks that finding untracked with an unresolved-route reason and continues.

### Accepted and solved

`findings.json` answers two questions.

- **Accepted** (`verdict: "accepted"`): no finding is a blocker. This only decides whether a fix may land. An accepted site can still have advisories, small visual differences and faults no check looks for, so it is not ready for a customer.
- **Solved** (`solved.pass: true`): the import is an exact, cleanly editable copy of the source, and no fault is known. Only a solved site is ready for a customer.

State both in every message that hands a site over, with the number of entries left, for example "accepted, not solved: 425 remaining, 320 unmeasured".

A page that is published right but breaks in the block editor is a blocker (`lab/import-loop/editor-breakage.mjs`, compared at 1440 px):

- `editor_unreadable_text`: text with a contrast of at least 3:1 on the page has less than 2:1 in the editor, such as a white headline whose dark banner moved away.
- `editor_placeholder`: the editor shows a placeholder, such as an empty group's layout picker, where the page shows none. One that an owner cannot see, such as in an empty background layer, does not count.
- `editor_height`: the editor is more than 1% taller or shorter than the page, or text in it stands that much higher or lower. The generated sites' editor is judged by the same limit (`EDITOR_HEIGHT_LIMIT`).
- `content_stored_per_device`: text is stored once for each device, so an owner who edits the copy they see leaves the others unchanged. It is read at 390, 768 and 1440 px, in the template parts too.

`solved` lists what stands between the two:

- `remaining`: every known fault, with one entry per place it was seen. Every finding counts, advisories included.
- `unmeasured`: what was not measured, or could not be. This includes failed checks and controls a check skipped. `solved` passes only when both this list and `remaining` are empty.
- `owner_setup`: work only the site's owner can do, such as connecting a payment provider or setting up shipping. It does not count.

An entry is `{ check, route, width, subject, evidence }`. `route` and `width` are null when the entry is not about one page or width.

Only `evaluate.mjs` takes the measurements that count for `solved` alone, and only when no finding is a blocker, because `solved` cannot pass before that. `--measure-solved always` takes them anyway. Acceptance and tools gates never do. A measurement that was not taken is listed in `unmeasured` with the reason.

[What `solved` measures](import-loop-reference.md#what-solved-measures) covers its extra checks and how the live source is used.

The `solved_candidate` status of a [test fixture](fixture-matrix.md#solved-fixtures-and-promotion) is a separate result: a fixture has no source site to compare with. The `solved` field in the loop's own pass records (`score.mjs`) is older and only means that a pass has no blockers, which is what `accepted` says here.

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
WORDPRESS_PATH=/tmp/loop/example WP_CLI='studio wp' \
node lab/reduce-finding.mjs --input /tmp/loop/example-source/example.com/website/index.html --output /tmp/reduced \
  --predicate 'node lab/import-loop/predicates/core_html_block_count.mjs /path/to/blocks-engine/php-transformer {candidate}' \
  --stage materialization --name <signature>
```

`lab/reduce-finding.mjs` parses HTML with parse5 and CSS with a block-aware parser. It runs hierarchical delta debugging: ddmin over each level of the element tree, then unwrapping elements, dropping attributes and shortening text, then ddmin over CSS rules (including whole at-rule blocks and rules nested in `@media`/`@layer`) and declarations. It repeats until a round changes nothing or `--max-calls`/`--timeout-ms` runs out. Instead of `--predicate`, `--report-command '<cmd {candidate}>' --check '<path> <op> <value>'` checks a JSON report the command prints for each candidate, for example `--check 'metrics.raw_html_block_count > 0' --stage editability`.

The output directory holds `source.html` (the reduced page), `reduction.json` (counts, budget use and a failure signature) and `fixture.json`, a `blocks-engine/php-transformer/visual-parity-fixture/v1` fixture with 390 px and 1440 px viewports. Pass `--target-command '<cmd {source}>'` to write the transformer's WordPress render to `target.html`; without it the target is a placeholder (`metadata.target_status: "placeholder"`). The signature digests stage, check, blocks and structural features (tags, CSS property names, at-rules, selector features, value functions) and ignores names, text and literal values. Predicates can also be functions: `reportPredicate`, `editabilityPredicate` (Blocks Engine editability metrics such as `raw_html_block_count` or `max_nesting_depth`) and `visualParityPredicate` (visual parity report `reason_code`).

A check with no predicate yet cannot be reduced automatically. Write the predicate first, or reduce by hand: remove markup and CSS a piece at a time, keeping each removal only while the defect still shows.

## 6. File the issue

File one issue in the owning repository. Include the reduced page, the exact predicate command that reproduces it (and the commit it was checked against), the finding's routes and widths, and the line `Loop signature: \`<signature>\`` so later passes find the issue instead of filing a duplicate. Before filing, search for an open or closed issue that already carries the signature; reopen a closed one only when it is the same bug, and otherwise link it as related. If an open pull request already fixes it, finish that one.

A problem from the walkthrough has no signature. File it in the same repository, search for duplicates by symptom, and describe the steps, the expected result and what happened. If a check could have caught it, file that separately in Static Site Importer.

That is the issue for a public demo (`sites.json`). For any other site, post only what you computed: stage, check, cell counts, widths, sizes, measured numbers against their limits, the loop signature and the site id. Keep the page, routes, asset URLs and quoted failures out of it. The loop does this itself and keeps the rest in the [finding's record](import-loop-reference.md#the-findings-record).

## 7. Fix with a failing test

In the owning repository, add a test that fails on the bug and passes on the fix through the public interface, using a fixture with the reduced page's structure and invented content (see [test philosophy](../../CONTRIBUTING.md#test-philosophy)). Never copy text or images from the page. In SSI, declare the test in `test-manifest.json` unless a pattern entry already covers its directory (as `lab/import-loop/tests/*.test.mjs` does). Then make the smallest fix that turns it green.

Run the new test and the tests for the code you touched. Leave the full suites to CI: they can take over an hour locally, and nothing merges before CI is green.

## 8. Confirm the fix in scope

Confirm before merging: build a development package that carries the fix, re-import the frozen capture with it ([step 2](#2-re-import-a-candidate)) and evaluate with `--before` the baseline's `findings.json`. A fix can clear its own finding and still break another page, and this is the cheapest place to see it. One package can carry several fixes to the same repository when they are ready together; if something regresses, test them one at a time. Without Homeboy, confirm with the released zip after the merge.

A development package can't carry a Data Liberation Agent fix, because the frozen capture was made without it. Merge that fix on its regression test and green checks. Once it is released, [capture the site again](#capture) with that release, import and evaluate the new capture, and check that the finding is gone. The new capture replaces the frozen one, and that evaluation is the new baseline.

Acceptance requires the reduced repro to go from red to green, or, without a reduced repro, the finding to improve in its own cells: cleared, at least a fifth fewer occurrences, or as many with at least a fifth less excess past their limits (`ownChange` in `progress.mjs`). So 641 occurrences must fall to 512 or fewer. A smaller change can be the difference between two runs and is refused; the ratio, 0.80, is the one [performance replays](import-loop-reference.md#bounded-performance-replays) use (`IMPROVED_RATIO`). Occurrences may remain; the next pass still measures them. The changed routes, the template sample and the finding's cells must not regress, and unmeasured candidate cells do not count as a fix. The site-wide count is evidence, not a condition of acceptance.

`progress.mjs` compares block instance counts (not boolean predicate results) and reports `blockers.removed`, `regressed` and `unchanged` with before/after counts. These lists take any change, however small: any growth is a regression. It compares only cells (route × width × check) both passes measured: an occurrence in a cell the previous pass never measured (a route outside its scope, a parity cell it skipped for capture reference drift or left unsampled or unscored, a derived page the check did not open, a cell one of its `measured: false` findings covers) is listed under `blockers.newly_measured` with its count. Newly measured blockers are not regressions: they do not fail acceptance, and a merged Cook whose blocker remains only there is not an unimproved merge. Evaluation's `progress_summary` reports them separately, for example `-11 removed, +0 regressed, +94 newly measured`. `gates/accept.mjs` runs the same checks for one signature on chosen cells ([the acceptance gate](import-loop-reference.md#the-acceptance-gate)), and `gates/compile-routes.sh` [compiles a finding's routes](import-loop-reference.md#compile-a-findings-routes) without importing the site again.

## 9. Open a pull request

Open the PR in the owning repository, linking the issue. Include the failing-then-passing test, the before/after finding counts on the full site and the AI disclosure required by [CONTRIBUTING.md](../../CONTRIBUTING.md#pull-requests). After it merges, the next import of the frozen capture should no longer report the signature.

## 10. Clean up Studio sites

`evaluate.mjs` stops the measured site when it exits, even if a check fails. After each evaluated pass, clean the directory that holds your by-hand sites, captures and evaluations:

```sh
node lab/import-loop/ops/clean.mjs /tmp/loop --keep example --keep example-p2          # dry run: list what would go, and what stays and why
node lab/import-loop/ops/clean.mjs /tmp/loop --keep example --keep example-p2 --apply  # delete it
```

The command treats a site as superseded when it is stopped, has not changed for `--age-days` (default 2; `0` for no minimum) and is not named by `--keep`. It can't tell which site is your baseline or latest pass, so name both with `--keep` until you are done with the source, and read the dry run before you add `--apply`. `--keep` takes a path relative to the root and can be repeated.

- **Superseded sites** are unregistered from your own Studio with `studio site delete --no-files`, then their directories are removed. If Studio can't unregister a site, its directory stays. `--studio <executable>` names a Studio CLI other than the `studio` on your `PATH`.
- **Evaluations** of the same age lose their `parity-capture` and check `source` copies. Findings, reports and logs stay.
- **Always kept**, with the reason listed: running or recently changed sites, sites your Studio does not list (all of them when Studio can't be listed), anything holding a Git checkout or worktree, frozen captures (`*-source`), symlinks and anything the command does not recognize.

It refuses a root that is a symlink, `/` or another top-level directory, your home directory, `~/Studio`, a temporary directory such as `/tmp` itself, or a path inside a site, capture or Git checkout. It exits 1 if a removal failed and 2 if it refused to run.

Do not use plain `studio site delete --path <site>` for this: by default it moves the site's files to the OS Trash, which frees no disk space until you empty it. The automated loop has its own [retention](import-loop-reference.md#automating-the-loop-with-homeboy) and does not use this command.
