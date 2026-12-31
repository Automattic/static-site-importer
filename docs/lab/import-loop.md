# The import loop

The import loop is how the importer gets better: take a real site, import it, measure what is wrong, find the repository that owns each defect, reduce it to a small reproducible case, fix it with a failing test, and confirm the fix on the whole site. Every step below runs by hand on [WordPress Studio](https://developer.wordpress.com/studio/) with ordinary tools (PHP, Node, Playwright, `jq` and `gh`); steps 1–3 take you from a URL to a `findings.json`. [Automating the loop with Homeboy](#automating-the-loop-with-homeboy) describes the workflow that runs the same scripts unattended.

The loop measures; the importer never fails an import on these findings. Import quality gates are report-only (see [CONTRIBUTING.md](../../CONTRIBUTING.md#fidelity-scope)), so the loop's blockers are its own acceptance policy, not import failures.

## Acceptance bar

A source is accepted when the homepage and the captured routes that represent its templates, at 390, 768 and 1440 px and in the block editor, have:

- **no fallback or raw-HTML blocks**: no `core/html` blocks (`core_html_block_count`) and no raw-HTML companion blocks (`raw_html_companion_block_count`) standing in for content;
- **visual parity** with the capture at each width, except for the fixed parts of WordPress's own login form (`wordpress_login_forms`);
- **live post listings**: a newly published probe appears on page one at 1440 px and on a 390 px touch-enabled iPhone profile (`listing_new_post`; a list that omits the newest posts is a selection and is not probed);
- **native, editable blocks with no validation errors**: no block Gutenberg reports invalid (`editor_invalid_block`, in post content and in the template and template parts around each page), no unexpected generated block (`non_core_block`; a Blocks Engine `authored-input` for a control no core block holds, a checkbox, radio, date, time, datetime-local, month, week, color, range or file input, is kept by the engine's policy (blocks-engine#6168) and reported as the advisory `non_core_block_no_core_equivalent` with its type counts, while a text-like field (text, email, search, tel, url, number, password or no type) left as `authored-input` still blocks; an in-page `collection-filter` and the parts inside it are the same advisory, because core has no block that filters items already on the page; an `authored-carousel` with more slides than it shows and a way to page them is the same advisory, while one that shows every slide or that nothing moves still blocks; an `authored-select` the importer wired to a product listing's sort or filter parameter is the same advisory, because WooCommerce unregisters its catalog sorting block in the page editor, while a select wired to nothing still blocks; a valid icon-only `copy-to-clipboard` button that copies the page address, prints or plays media is the same advisory, because `core/button` holds only text, while a labelled one still blocks; a generated `description-list` is the same advisory until a WordPress release ships the core block, which is still experimental (blocks-engine#8432)), and selection, List View, saved text and Media Library image replacement work in the editor.

`evaluate.mjs` reports `verdict: "accepted"` only when no finding has severity `blocker`. Derived, budget-omitted or template-sampling-omitted (`route_omitted_by_template_sampling`) members of a represented template cluster produce one `capture_routes_uncompared` advisory, with counts, URLs and group IDs from the capture's template-group report. They are not treated as independently measured. A route the source itself answers with HTTP 404 (`route_not_found`, a dead sitemap or link entry) is a source limit: it produces one `capture_routes_absent` advisory listing those URLs and is not counted as an unexported route. A popup or choice group the capture could not record whole (`interaction_unreplayable`) produces one `capture_interactions_incomplete` advisory naming each control. A members-only page, which the capture holds as the site's shell with an owner note (`accessGate` in the receipt), has no source to compare with: its visual cells are left out and one `capture_route_gated` advisory names it. A failed render, a route the capture lost, an otherwise unexplained omission or a template group with no successfully captured representative still blocks acceptance.

## Prerequisites

Once Node and npm are available (see [CONTRIBUTING.md](../../CONTRIBUTING.md#setup)), run `npm run loop:doctor` first from the repository root. Follow the printed fix commands and rerun it until the required checks pass. The command checks the tools, checkout dependencies and Chromium needed to measure the homepage and captured template routes and file findings. It uses Homebrew commands for some system tools; use your platform's package manager if you don't use Homebrew.

Steps that use a released package need no Homeboy: capture, import, evaluate, and confirming a fix after it is released ([step 2](#2-re-import-a-candidate) and [step 8](#8-confirm-the-fix-in-scope) with the released zip). Building a pre-release candidate package is optional: `npm run build:dev-package` runs `homeboy review --placement local build`, so it needs Homeboy, its WordPress extension, Composer and the `../blocks-engine` checkout. `npm run loop:doctor` reports Homeboy, its WordPress extension and the Blocks Engine checkout as optional tools; missing optional items don't affect the exit status. The automated loop never calls the global `studio` CLI: each pass uses the Studio nightly CLI installed with its pinned tools (see [the `import` step](#the-import-step-import-stepsh)). `npm run loop:doctor` checks the Studio CLI `lab/import-loop/studio.sh` runs (`IMPORT_LOOP_STUDIO`, else `.studio-cli`), not a global `studio`, and prints `studio.sh`'s remedy when it is absent.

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

Theme quality has one measurement per property. The plugin's block theme scorecard ([block-theme-scorecard.md](block-theme-scorecard.md)) measures the theme's static properties on every import: template coverage per source page type, shared shell, saved navigation, presets and literal block style values, palette and font size counts, element styles, theme metadata, template economy, class naming, content quality and shipped assets. The import report carries one finding packet per failing check (`finding_packets.packets[]`, type `block_theme_scorecard_check`), and `checks.mjs` (`scorecardFindings`) reports each as a finding with stage `theme`, check `theme_scorecard_<check>`, subject the check name, evidence `{ measured, pass_threshold, measure }`, and `owner_repo` from the scorecard's routing (`static-site-importer` for `theme_metadata`, `blocks-engine` for the rest). Every scorecard finding is a blocker except `theme_scorecard_content_quality` (it counts provider form blocks as custom blocks, #3123, and restates the editor checks) `theme_scorecard_proportionate_assets` (a provisional shipped-CSS ratio; `theme_css_weight` measures the CSS each route loads) and `theme_scorecard_class_naming` (the engine's class vocabulary is one architectural change, blocks-engine#7613, that every corpus site but bizcasual fails, not a per-site fix), which are advisory. `measure` is `{ value, limit: 0 }`, where value is the total excess of each numeric `<measure>` past its paired `<measure>_max` or `<measure>_min` threshold. A fix that only shrinks that excess, for example 76 opaque classes down to 44 with the check still failing, is incremental progress, as for any measured finding. `lab/import-loop/theme.mjs` keeps only what needs a rendered page or a Global Styles round trip: `theme_css_weight`, `theme_live_restyle` and `theme_style_ownership`. `theme_css_weight` allows a route the CSS its source page loads, and at least 90 KB. A page the import adds has no source page: a shop is held to the lightest source page that lists products, and any other added page (cart, checkout, account) to the lightest source page. Evidence names that page as `source_page`. `theme_live_restyle` changes Global Styles' root colours and font and its heading, link and button elements, then requires each route's body to show the restyled root values and the route to change. A route whose body painted differently before the restyle from the body more than half the routes share is a page with its own design: the engine keeps a standalone page's own body rule above Global Styles (blocks-engine#7961). That route only has to change, and visual parity measures whether its design is faithful.

Store quality follows the same pattern. On a commerce import, the commerce scorecard ([commerce-scorecard.md](commerce-scorecard.md)) measures catalog parity against the source's `commerce-catalog.json` and store template coverage, and the import report carries one finding packet per failing check (type `commerce_scorecard_check`). `checks.mjs` (`commerceScorecardFindings`) reports each as stage `commerce`, check `commerce_scorecard_<check>`, owner `static-site-importer`. `lab/import-loop/commerce.mjs` measures `purchase_flow` in the browser (product page, variant, add to cart, cart line and total, checkout) and reports a failure as `commerce_scorecard_purchase_flow`; a site without WooCommerce, products or a purchasable priced product records it as `not_applicable` in `coverage`, with a structural reason (`{ woocommerce_active: false }`, `{ woocommerce_active: true, published_products: 0 }`, or the published and skipped product counts). Every commerce scorecard finding is a blocker except `commerce_scorecard_operator_readiness`, which is advisory.

The post-listing check reuses the authoring probe and always removes it after the check. It checks captured pages that link to at least two distinct imported posts, plus one captured archive per available category, tag and author kind, giving the probe those memberships. It skips later pages, archives of past dates, related posts on individual posts and unpaginated homepage teasers that link to fewer posts than the import holds. A missing title, or one with another post's text drawn over it, is one Blocks Engine blocker per route, with the failed widths and the listing-query decline reason when the import report records one for that source path. An unreachable frontend or failed publish is unmeasured, not a product defect. Its `coverage` entry counts the `listings` it probed; a capture without one is measured with 0.

Performance is measured the same way, by `lab/import-loop/performance.mjs`, with stage `performance`. `page_weight` (per route) reads each served imported page and the captured source page with one static reader: the document, linked stylesheets, executable scripts, image sources, fonts (preloaded or declared by `@font-face`) and the images stylesheets and `style` attributes name outside `@font-face` and `@import` (a source's CSS background often becomes an imported `<img>`, such as a cover block's, so each side counts it once as an image), in bytes and requests by type. A served page the server drops (a failed connection or a 5xx) is fetched once more before it counts as not served. It fires when the imported page, excluding resources under `/wp-content/plugins/<slug>/`, weighs more than `QUALITY.page_weight_ratio` times the full source page. Plugin resources are attributed to `plugin:<slug>` in `by_producer` and summed in `plugin_runtime_bytes`; the reported totals and largest resources still include them. Core and theme bytes still count toward the budget. Evidence is `{ imported, source, largest, by_producer, plugin_runtime_bytes, measured_owner, measure: { value, limit } }`, and the owner is measured as `theme_css_weight`'s is (theme files by the theme manifest's producer, Media Library uploads by the importer). A route either side cannot serve is `measured: false`, with the imported page's HTTP status or connection error as `imported_error`. The import itself is budgeted the way the hosted importer limits it, per site, from the import's receipt (`<site>/.studio-import/receipt.log`, the `import-cli-receipt/v1` line) or, for an import that wrote none such as a by-hand `studio site create --from`, the final response the import keeps in the site (`<site>/wp-content/static-site-importer/direct-artifact-imports/.ssi-artifact-run-direct-*/final-response.json`, the newest completed run). The sibling `run.json` of that run holds the [run telemetry](../guides/cli.md#continuation-and-receipts) the receipt does not: the compiler's wall-only `step_timings.compose` and `step_timings.compile`, the importer's `step_timings.materialize` (and per-page timings and peak memory when the receipt lacks them). CPU and wall timings for compose progress stages are reported separately under `step_timings.compose_progress`. Each budget is its own finding with its own subject: `import_wall` fires when the phase wall times sum past `QUALITY.import_wall_ms` (50 minutes; the hosted deadline is one hour), with the phase ms and the five slowest compose, compile and materialize steps as evidence, owned by the layer whose phases took most of the time (Blocks Engine for `compile_pages` and `compose`, the importer for the rest). `page_compile` fires when at least one page compiles past `QUALITY.page_compile_ms` (10 s, the product target; the hosted per-request budget is 60 s) and is not cleared by re-timing, with the reported page's route as the occurrence, owned by Blocks Engine. It compares the page's CPU time (`page_compile_cpu_ms`) when the run recorded it for every page, else its wall time: one page compiles in single-threaded PHP, and on a loaded host its wall time mostly measures the other processes. Load stretches CPU time too, so a page that re-timing finds over the limit on a busy host (a one-minute load above half its CPUs) is timed again once the host is quiet, and the lower time counts. All pages share a wait of at most 10 minutes (`IMPORT_LOOP_QUIET_WAIT_MS`); after that the time already measured stands. An import compiles a page on every CPU at once, which costs each page more CPU time for the same work. So `reimport.sh` re-times pages over the limit by CPU time on their own, heaviest first by import CPU time, with the site's importer and PHP. It records the times in `<site>/.studio-import/page-compile-alone.json` and stops once a page is still over, or after clearing every candidate. The finding prefers the slowest page proven over the limit on its own (`alone_cpu_ms` in the evidence, #4468); if none is proven over, it uses the heaviest remaining page by its recorded import time. `pages_over` counts all pages over the limit that were not cleared, including those not re-timed. `clock` in the evidence names which one `measure` holds, `ms` stays the wall time, and time spent waiting still counts toward `import_wall`. `peak_memory` fires when `peak_memory_bytes.max` passes `QUALITY.peak_memory_bytes` (1 GiB), with the phase that peaked in the evidence and owned by that phase's layer. `compose_step` fires once per step in `step_timings.compose` past `QUALITY.compose_step_ms` (300 s), subject `compose_step:<step>`, owned by Blocks Engine, with the step's ms and calls; steps nest by name (`compose.site_plan` holds `compose.site_plan.pages`), so a step whose time is mostly in over-budget nested steps is reported through them. `materialize_step` does the same for `step_timings.materialize`, with the same limit, subject `materialize_step:<step>` and the importer as owner; a run that recorded no materialize steps leaves it unmeasured. A run from an importer before #3824 records no `page_compile_ms` or `peak_memory_bytes`: those two budgets are skipped and listed in `performance.import.skipped`, never reported as `measured: false`. A site with no import record at all is an unmeasured `import_wall`. `page_weight_ratio` is calibrated on the corpus with `node lab/import-loop/calibrate.mjs --corpus <capture> <imported site> <served URL>`, never per site, which also prints the corpus's import wall times, heaviest page compiles and peaks. `findings.json` carries the measures in `performance` (`routes`, `import`).

`findings.json` has `schema: "import-loop/findings/v2"`, `verdict` (`findings` or `accepted`), the routes and widths measured, and `findings[]`. `derived_routes` lists, apart from `routes`, the derived pages the import holds: pages the capture built from their template group's representative, which have no browser reference. Each entry is `{ route, checks }`, where `checks` names the checks that measured the page. Each finding has:

- `signature`: the first 12 hex characters of a SHA-1 over `[stage, check, owner_repo, subject]`. It is stable across passes, so a defect keeps its id and an issue carrying `Loop signature: \`<signature>\`` tracks it.
- `severity`: `blocker` or `advisory`. `restyle_coverage_low`, `quality_status`, `block_repeated_structure`, `capture_routes_uncompared`, `capture_routes_absent`, `capture_interactions_incomplete`, `non_core_block_no_core_equivalent`, `source_fixed_viewport`, `block_nesting_deep`, `block_wrapper_heavy`, `editor_list_view`, `theme_scorecard_content_quality`, `theme_scorecard_proportionate_assets`, `theme_scorecard_design_scale`, `theme_scorecard_class_naming` and `commerce_scorecard_operator_readiness` are advisory (`lab/import-loop/checks.mjs`); every other check is a blocker.
- `wordpress_login_forms` is an intended difference, not a finding. A captured login form (one visible form with a name or email field, a password field and a submit) imports as WordPress's own form, whose wording, "Remember Me", missing log in/sign up tabs and registration link position no conversion can change. When the import renders that form (a `form` posting to `wp-login.php` in a login/out block, in a group of its own) and it has the source's look, `visual_parity` measures the page with the source form's content put back in the group (`lab/import-loop/login-form.mjs`). The browser lays the page out again, so everything outside the form is compared as strictly as on any page. `liberated.png` then shows the source's form too. The look is the card's width, padding, background, border, radius and shadow; the fields' and submit's place in the card, size, colours, border, radius and font; and the labels' and registration link's text style. Each entry has the `route`, `width`, `profile`, `accepted`, `reason` and both form heights; space added between the parts of WordPress's form shows only in those heights. An entry with `accepted: false` lists the `differences`, and its page is compared as served, so an unstyled form still blocks. A source form with other content, such as a heading, an image or another button, is not accepted.
- `source_fixed_viewport` covers a source that declares a fixed-width viewport (`width=1100`), which a phone lays out at that width and scales down. The import keeps core's `width=device-width` viewport and its receipt names the loss (`viewport_metadata_not_core_default`). On those routes, phone cells narrower than the declared width are compared with the source's viewport applied to the import, so `visual_parity` still reports every other difference. The advisory records `served_layout_width` and `served_scroll_width`, measured with the viewport visitors really get: a scroll width above the layout width means the page scrolls sideways on a phone. A page whose loss the receipt does not name, or that does not serve core's viewport, is compared as served.
- `stage`, `check`, `owner_repo`, `subject`, `evidence` and `occurrences[]` (route, width and evidence for each cell where it was seen). Route-bearing cells include `source_route`, the capture route, even when `route` is a different WordPress permalink. Triage uses `source_route` to find capture documents (falling back to `route` for older results). If a document is missing, triage marks that finding untracked with an unresolved-route reason and continues.

### Accepted and solved

`findings.json` answers two questions.

- **Accepted** (`verdict: "accepted"`): no finding is a blocker. This decides whether a fix may land. An accepted site can still have advisories, small visual differences and faults no check looks for.
- **Solved** (`solved.pass: true`): the import is an exact, cleanly editable copy of the source, and no fault is known.

`solved` lists what stands between the two:

- `remaining`: every known fault, with one entry per place it was seen. Every finding counts, advisories included.
- `unmeasured`: what was not measured, or could not be. This includes failed checks and controls a check skipped. `solved` passes only when both this list and `remaining` are empty.
- `owner_setup`: work only the site's owner can do, such as connecting a payment provider or setting up shipping. It does not count.

An entry is `{ check, route, width, subject, evidence }`. `route` and `width` are null when the entry is not about one page or width.

Only `evaluate.mjs` takes the measurements that count for `solved` alone, and only when no finding is a blocker, because `solved` cannot pass before that. `--measure-solved always` takes them anyway. Acceptance and tools gates never do. A measurement that was not taken is listed in `unmeasured` with the reason.

The live source is asked only about what differs from the capture, one page at a time (`lab/import-loop/live-source.mjs`). After a 429 from any host, or a 503 from the source itself, it is left alone for the rest of the evaluation, and what it could not settle is unmeasured (`live_source_refused`). What the capture and the import both lost is therefore not found.

Some measurements count for `solved` only. They never appear in `findings`, so they change neither the verdict nor a comparison between imports. `SOLVED_CHECKS` in `lab/import-loop/solved.mjs` names them. `exact_visual`, `open_state_visual` and `editor_visual` come from [`exact-match.mjs`](#exact-match-exact-matchmjs).

`content_stored_per_device` (`lab/import-loop/per-device-content.mjs`) finds text and images a page stores more than once where each device shows only one of the copies. Someone who edits the copy they see leaves the others as they were. It reads the post, its template and the template's parts, and opens the page as a phone (390 px), a tablet (768 px) and a desktop (1440 px). Each duplicated region is one entry, with every copy's block path, the widths that show it and a sample of its text. Repetition shown together at one width is not reported. A copy that shows at no width, such as one in a closed menu, is not reported either.

When only changed routes are evaluated, the other routes keep their `solved` entries from the earlier evaluation. A check of the whole site that was not run again is listed as unmeasured.

The `solved_candidate` status of a [test fixture](fixture-matrix.md#solved-fixture-corpus-and-promotion) is a separate result: a fixture has no source site to compare with. The `solved` field in the loop's own pass records (`score.mjs`) is older and only means that a pass has no blockers, which is what `accepted` says here.

## 4. Find the owning repository

`owner_repo` names the repository that must change. `lab/import-loop/repos.json` maps it to GitHub, branch and stage:

| `owner_repo` | Owns |
|---|---|
| `data-liberation-agent` | Capture: which routes, documents, assets, interaction states and evidence exist. |
| `blocks-engine` | Conversion: the php-transformer's blocks, theme projection, editability and the WordPress site plan. |
| `static-site-importer` | WordPress materialization: intake, pages, theme files, navigation, media, providers and the import report. |

A repository's `verify` entry lists the ordinary gates of its product Cooks.
Without one, Homeboy infers the repository's whole test suite. Data Liberation's
starts a browser in many tests, and on a loaded runner some of them fail on trunk
too, so its Cooks type-check the build and run the test files the change touches.
Its CI runs the whole suite on the pull request, and nothing merges before that
is green.

A repository's `contracts` entry names a script under `lab/import-loop/` for
the checks its CI runs that the repository's verify does not. Every Cook gate on
that repository runs it from the candidate's root before acceptance, and a
failure fails the gate before publication. Blocks Engine's
(`gates/blocks-engine-contracts.sh`) runs its document body-context contracts;
Static Site Importer's (`gates/static-site-importer-contracts.sh`) runs Test
Inventory (`npm run -s test:inventory`), so a Cook that adds a test file
without declaring it in `test-manifest.json` fails its gate. Lab tests under
`lab/import-loop/tests/` are declared by the single pattern entry
`lab/import-loop/tests/*.test.mjs`, so a new loop test needs no manifest line. Static Site
Importer's contracts run in both of its lanes: the importer lane's acceptance
gate (`triage-gate.mjs`) and the tools lane's gate (`toolsGateCommand` in
`gates/tools.mjs`), which runs them from the trusted tools before the
comparator.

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

Triage reduces new findings in a bounded pool and applies issue actions in finding order, regardless of which reduction finishes first. The default uses the smaller of the available CPU count (`os.availableParallelism()`) and one slot per 4 GiB of free memory (`os.freemem()`), with a minimum of one slot. By default triage reserves two candidate slots per reduction on hosts with at least four slots, otherwise one. If fewer findings are queued than there are reduction workers, triage can use the spare capacity for a second candidate. Standalone reducer runs use up to four slots.

| Environment variable | Override |
| --- | --- |
| `IMPORT_LOOP_REDUCTION_CONCURRENCY` | Maximum findings reduced at a time. |
| `REDUCE_FINDING_CANDIDATE_CONCURRENCY` | Maximum parallel ddmin candidates per reduction; also applies to standalone reducer runs. |

Set either override to a positive integer (`1` makes that pool serial). When overriding pool sizes, keep their product within the host's capacity. Candidate results are considered in serial order, so with a repeatable predicate and enough budget to finish, concurrent ddmin keeps the same page as serial. Speculative tests count toward `--max-calls`, and `--timeout-ms` stops new calls from starting rather than interrupting in-flight calls, so budget- or deadline-limited runs may stop at different pages. Triage supplies the finding's check as `--finding-check`; this labels the fixture signature without changing the loop signature used for issue dedupe.

A check with no predicate yet cannot be reduced automatically; write the predicate first.

## 6. File the issue

File one issue in the owning repository. Include the reduced page, the exact predicate command that reproduces it (and the commit it was checked against), the finding's routes and widths, and the line `Loop signature: \`<signature>\`` so later passes find the issue instead of filing a duplicate. Before filing, search for an open or closed issue that already carries the signature; reopen a closed one only when it is the same bug, and otherwise link it as related.

That is the issue for a public demo (`sites.json`). For any other site, post only what you computed: stage, check, cell counts, widths, sizes, measured numbers against their limits, the loop signature and the site id. Keep the page, routes, asset URLs and quoted failures out of it. The loop does this itself and keeps the rest in the [finding's record](#the-findings-record).

## 7. Fix with a failing test

In the owning repository, add a test that fails on the bug and passes on the fix through the public interface, using a fixture with the reduced page's structure and invented content (see [test philosophy](../../CONTRIBUTING.md#test-philosophy)). Never copy text or images from the page. In SSI, declare the test in `test-manifest.json` unless a pattern entry already covers its directory (as `lab/import-loop/tests/*.test.mjs` does). Then make the smallest fix that turns it green.

## 8. Confirm the fix in scope

Re-import the frozen capture with the fix ([step 2](#2-re-import-a-candidate)). Acceptance requires the reduced repro to go from red to green, or, without a reduced repro, the finding to improve in its own cells: cleared, at least a fifth fewer occurrences, or as many with at least a fifth less excess past their limits (`ownChange` in `progress.mjs`). So 641 occurrences must fall to 512 or fewer. A smaller change can be the difference between two runs and is refused; the ratio, 0.80, is the one [performance replays](#bounded-performance-replays) use (`IMPROVED_RATIO`). Occurrences may remain; the next pass still measures them. The changed routes, the template sample and the finding's cells must not regress, and unmeasured candidate cells do not count as a fix. The site-wide count is evidence, not a condition of acceptance.

`progress.mjs` compares block instance counts (not boolean predicate results) and reports `blockers.removed`, `regressed` and `unchanged` with before/after counts. These lists take any change, however small: any growth is a regression. It compares only cells (route × width × check) both passes measured: an occurrence in a cell the previous pass never measured (a route outside its scope, a parity cell it skipped for capture reference drift or left unsampled or unscored, a derived page the check did not open, a cell one of its `measured: false` findings covers) is listed under `blockers.newly_measured` with its count. Newly measured blockers are not regressions: they do not fail acceptance, and a merged Cook whose blocker remains only there is not an unimproved merge. Evaluation's `progress_summary` reports them separately, for example `-11 removed, +0 regressed, +94 newly measured`. `gates/accept.mjs` runs the same checks for one signature on chosen cells:

```sh
node lab/import-loop/gates/accept.mjs --url https://example.com/ --capture /tmp/loop/example-source/example.com \
  --base-findings /tmp/loop/base/findings.json --base-site <disposable base wordpress> \
  --base-url <base wp url> --candidate-url <candidate wp url> --candidate-site <candidate wordpress> \
  --signature <signature> --cells '<route/width cells JSON>' \
  --wp-cli 'studio wp' --out /tmp/accept
```

Evaluation and acceptance fetch each route at its imported WordPress permalink, including native archives. `served_digests` hashes normalized HTML and referenced same-origin assets; shared asset bytes and inline global styles contribute to the site digest instead. The pass also records `rendered_digests` (SHA-256 or `null`, keyed by route and width) and the capture receipt's `capture_digest`. The rendered digest covers tags, boxes, own text, link and image targets, standard computed styles and generated pseudo-elements after finite animations and transitions finish and two snapshots taken at least 250 ms apart match. It ignores the serve's origin, nonces and which `srcset` candidate loaded. No page text is stored by the digest probe.

Acceptance renders served-changed routes at the evaluation widths, or all held routes when shared inputs change. Visual checks measure only changed or missing cells, the finding's own cells and a template sample. When shared inputs change, at most three template representatives are sampled in visual checks to guard states a computed style digest does not see, such as hover and scripted interactions. A failed or timed-out digest is missing, not a match. A changed capture receipt or capture client bypasses rendered narrowing. Older passes without rendered digests retain their previous scope, including one route per template group when shared inputs change.

The gate uses the same `check-scope` path as the tools gate. Each entry names `cells` and, optionally, a `check` (a finding's `measurement`, or its `check`) and a `signature`; a probe runs only when an entry selects a check it measures. Acceptance names the check only while it decides the finding itself (below); its later scope measurement runs every check, with a `visualCells` override for visual comparison. The tools gate names the check. The import report's route mapping is read for every scope, because the other probes need it. Exact finding cells keep their widths; whole-route findings take all widths. A finding cell on a derived page selects no width, so it never adds visual or editor cells. Editor, page weight, authoring and other checks keep the served-input scope, including its original template sample. Visual evidence for cells not compared and other unmeasured route evidence inherit from the pass. On a different host, `--base-site` and `--base-url` re-measure the same scope on the base. The `acceptance_scope` phase reports counts of served-changed, rendered-changed and sampled routes; `acceptance.json` records the selection, proof and counts including inherited evidence.

Acceptance decides the candidate's own finding first:

- **With a reduced page** (`--repro`), its predicate alone decides, before any site check. A predicate that cannot run does not prove a fix either. Triage passes a page saved in an existing issue only when the predicate still reproduces on it with the pass's transformer; otherwise it logs the signature and the reason, and the finding has no reduced page.
- **For capture-client findings**, the candidate can prove the fix by clearing the finding on its resumed re-export while the unchanged client still shows it. Otherwise the gate can use the candidate's own regression test, including for capture and reference faults in evidence `--resume` keeps. It selects added or modified Vitest `*.test.ts` files from the candidate's diff and runs the same cases against the pinned base client source and the merged candidate in parallel. Each side has a private `HOME`; both use the gate's `npm_config_cache` or a single temporary npm download cache. At least one case must fail on base and all must pass on the candidate. An absent test, a suite that cannot load (for example, because it imports a module added by the candidate), or a different set of cases is not proof. Use synthetic inputs; do not change what `--resume` keeps just to pass acceptance.
- **Otherwise**, the finding's own check runs alone on the finding's cells, saved under `own`. A finding with a route-less occurrence takes every selected route, because that count depends on which routes were opened, and so does `authoring_parity`, which compares pages with each other. A finding the base does not hold, or holds as unmeasured, has no check to run alone: the whole scope is measured at once, and an `acceptance_own_finding skipped=` line says why.

The gate runs a capture-client candidate's own check on its own cells first. If it does not show a clearance, the gate tries the regression test before measuring the whole candidate. Without either proof it stops with `own_reason`, without a release re-export. For non-client candidates, when the own check or reduced page does not show enough improvement, by the same rule that skips confirmation (below), the gate stops and fails. The verdict has its usual fields plus `skipped`: the `reason` (`own_finding_not_proved`), the `checks` that were not compared, and `cells`, how many selected cells the finding's own check did not run on (`null` after a reduced page, which selects no scope). An `import-loop-gate phase=acceptance_stopped` line says the same. The verdict's lists of regressions and unmeasured cells are then empty because nothing was measured, not because nothing changed. After a failed reduced page `own.after` is `null`: the finding was not counted on the import, so the head is not a near miss, and an exception leaves it open rather than closing it. For transformer and importer candidates on another host, the base's own check (`own-before`) is measured before a candidate is refused.

For a non-client candidate, a finding whose own check had a measurement gap is not refused there, unless the cells it did measure already leave too many occurrences: the gate continues, as it does for an improved one, with the whole scope. That measurement decides the verdict and includes the own cells again, so a candidate that gets past the first step without a reduced page pays for its own check twice.

A finding on a derived page (`derived_routes`) is judged there by its own check. `authoring_parity` compares the import's pages with each other and needs no reference, so it also opens the derived pages in its scope, on the candidate and on trunk; so does `content_on_source_platform`. `authoring_parity` always reads every page of the import, because the layouts pages share decide which clusters a new page must match; the scope narrows only what is reported. Finding nothing on such a page counts as fixed only when that measurement lists the finding's check for it. Otherwise the finding is `own_unmeasured`, and an `unmeasured` line gives the reason: `The check did not open this derived page`, or `The import does not hold this route` when the page is lost. An evaluation written before `derived_routes` existed reads as holding no derived pages.

Both sides' sites must answer before each measurement. After one that lost pages, acceptance looks again: a site that stopped is started and that measurement is repeated once. If the site still does not answer, or stops again, the gate ends with `import-loop-gate phase=acceptance_stopped reason=site_not_serving side=candidate` (or `trunk`) and no verdict, so triage leaves the head unconfirmed. Its last line, `Error: gate transport failed: site_not_serving: …`, is what Homeboy classifies as an environment failure rather than a candidate failure; `reimport.sh` prints the same marker when Studio reports no URL for a site. A candidate that answers with a server error (5xx) is measured and refused as its own failure; trunk answering 5xx is `site_not_serving`.

The client regression proof keeps a 300 s limit per `npm ci` and Vitest invocation. A failed install, a process that cannot start, a timeout or a signal on either side ends acceptance with `Error: gate transport failed: client_regression_test: …` and no verdict. Homeboy can retry it rather than refusing the candidate.

First-pass regressions and measurement gaps (flags) trigger a second `check-scope` run of the candidate on just the affected routes and widths. For a capture-client candidate, that retry also includes the finding's own check and cells. Each flag then falls in one of three groups:

- **Cleared**: the first trunk measurement and the candidate retry are both complete in the flag's cells and show no regression. It is noise and needs no trunk run.
- **Failed**: the candidate retry could not measure the flag's cells. The gate fails whatever trunk shows, so trunk is not run for any flag, and regressions the retry still shows are listed under `unconfirmed`.
- **Open**: everything else. The regression is still there, or the first trunk measurement was incomplete in the flag's cells. A blocker whose count includes route-less occurrences from the editor, theme, authoring or page weight checks (an invalid template block) also stays open: that count depends on which routes were opened, so trunk is then measured on every retried cell.

Trunk is measured again only on the open flags' cells. An `import-loop-gate phase=confirmation_candidate` line gives the cells confirmed on the candidate, the cells trunk still needs, the flags in each group and, when trunk is not run, why (`trunk_skipped=all_cleared` or `candidate_unmeasured`).

For transformer and importer candidates, the trunk retry is measured on the site the pass already imported and evaluated (`site` in the base findings), under the lock the [tools gate](#tools-self-repair) holds for the same site: a stopped site is started and stopped again, and it is never deleted and gets no plugin. Trunk is imported again, to `--prepare-base-site`, only when that site belongs to another host (`other_host`), is gone (`site_missing`) or does not serve (`site_not_serving`), or the machine has no `flock` (`flock_missing`). An `import-loop-gate phase=confirmation_trunk` line says which trunk was measured (`trunk=pass_site`, or `trunk=import` with its `reason`) and its seconds, including the wait for the lock. A regression has to show in the candidate retry against the trunk retry to count. Confirmation runs only while the finding itself can still be proved: when the reduced repro fails, the finding did not improve enough even if a retry cleared every own cell with a gap, or the view that showed the finding was dropped (below), the gate refuses the candidate without it. Differences the first comparison saw are then listed under `unconfirmed` (`blockers`, `visual`), not as regressions. The verdict records disappearing flags under `noise` with both observations and the trunk measurement they were compared with (`trunk`: `first` or `retry`); unresolved gaps remain unmeasured, not proof of a fix. The raw confirmation findings are saved under `confirm-after` (candidate) and, when trunk was measured again, `confirm-before`. The next pass still evaluates the entire site and attributes regressions to the merged fix.

For a capture-client candidate, trunk is never the pass's site, even on another host. `--resume` starts from the frozen capture, keeping stored documents and ready reference views but repeating live discovery, template sampling and derivation. The gate re-exports the same `--base-capture` with the released client recorded in `producer.package` and imports it with the same trunk transformer after the candidate's re-export finishes. Each side uses its own package and re-exported capture. For re-export proof, the release check covers only open flags and the finding's own cells. If the unchanged client also clears the finding, the gate tries the candidate's regression test then. Only a test proof needs a full release comparison: when a scoped check has already run, the gate keeps its visual scores and measures the remaining visual cells on the same release import. The gate exports and imports the release side at most once. For URL sites it does not take a fresh live capture; for uploads both clients take a fresh reference from the same staged files, since the old loopback origin is gone. Both upload imports use those original files. A test proof still refuses regressions, lost pages and new unmeasured cells. The log names `trunk=base_client_reexport`. Failure to prepare or serve that side leaves the comparison unmeasured, with no verdict against the candidate.

The verdict records `own_proof` as `client_reexport` or `client_regression_test`. If neither proof holds, `own_reason` says what is missing. A test proof is not a site clearance: `own_site` keeps the finding's count unchanged. After the fix merges, triage waits while the capture's client lacks the fix. Once a release contains the fix, the capture step takes a new capture (`client_fix_released`). If the new capture still shows the finding, triage can reopen it and Cook it again.

Load on the host is not a regression. When another finding of a time budget (`import_wall`, `page_compile`, `compose_step`, `materialize_step`: `TIME_CHECKS` in `performance.mjs`) appears or grows on the candidate, acceptance compares the instructions both imports ran (`performance.import` in each evaluation). If both were counted with the same PHP build and the candidate's count is not above the base's by more than the corpus check's noise floor (`didNoMoreWork` in `corpus-metrics.mjs`), the growth is listed under `load`, not as a regression or a warning, and needs no retry. With more instructions, a missing count or another PHP build it is judged like any other blocker. The candidate's own finding always is, and `peak_memory` and `page_weight` are not time. The finding itself, its budget and a pass's progress counts do not change.

A candidate's capture client can freeze fewer reference views (device document × width) than the base capture holds. Acceptance compares the views both hold and lists the others as `visual_dropped`; they are neither regressions nor a reason to retry. A view is dropped only when the candidate's cell is verified, its reference does not declare that profile and state there (`declared_views` in the evaluation's `visual` cells), and that reference still declares the profile on that route at another width (`declared_elsewhere`), whether or not acceptance measured that width. A profile the reference declares at no other width, and a declared view without a score, stay regressions. The finding under repair is `own_unmeasured` (with `own_view_gone`), never fixed, when only a dropped view showed it or its evidence does not say which view did. Evaluations retained from before `declared_views` still work as a base, where only the scores are read; as the later import, their missing scores stay regressions.

The Cook gate command prints each `import-loop-gate phase=` line as the phase completes, so a gate killed at its budget still shows its completed phases and their seconds.

Before the verdict, `import-loop-gate unmeasured` lines name what acceptance could not measure, including gaps a retry recovered or trunk has too:

```
import-loop-gate unmeasured side=candidate_retry measurement=editor cells=/about/@1440,/contact/@1440 reason="block_editor: Timeout 10000ms exceeded"
import-loop-gate unmeasured left_out=3
```

`side` is `candidate` (first run), `candidate_retry`, `trunk` (the first trunk measurement) or `trunk_retry`; `*` in a cell stands for no particular route or width. Gaps with the same side, measurement and reason share a line; a page's URL in a reason is cut to its origin, so one error on many pages is one reason. The list is capped, and `left_out` counts the gaps no line names. After a failed reduced page nothing was measured, so there are no such lines.

Then `import-loop-gate worse` lines say what got worse: one per blocker, then one per view (profile and state) of each cell the verdict lists as regressed or `unconfirmed`:

```
import-loop-gate worse kind=blocker status=regressed compared=trunk_retry,candidate_retry signature=a1b2c3d4e5f6 check=editor_block_controls subject="core/group" count=2->4 cells=/about/@1440
import-loop-gate worse kind=visual status=regressed compared=trunk_retry,candidate_retry cell=/about/@768 profile=desktop state=baseline tiles=4->12 classes=text_content:0->1 new_failures=2 first=["text 90 chars !== source 120","pixel region 0,100 1440x200 (12 tiles) in core/group"]
import-loop-gate worse kind=visual status=regressed compared=trunk_retry,candidate_retry cell=/about/@390 profile=mobile state=baseline view=lost
import-loop-gate worse kind=visual left_out=3
```

- `status` is `regressed`, `unconfirmed`, or `warning` for a blocker that fails in as many places and only runs further past its limit. `load` is a time budget let through because the candidate did no more work (above); its line adds both imports' `instructions`. Neither refuses the candidate, so an accepted one can print them too.
- `compared` names the two measurements that decided it, by the sides above.
- `count` is the blocker's occurrences before and after, `excess` how far they run past their limit when only that moved, and `cells` the routes and widths that contributed.
- `tiles` is the area of the view's pixel regions, `classes` the failure classes whose count rose, and `first` the first of the `new_failures` trunk does not have, those of a class that got worse first. `view=lost` means the candidate has no score for the view, `view=unmeasured` that its whole cell was not verified.

Each kind has at most 12 lines, and its `left_out` counts the rest. Lists and long texts within a line are cut too. The lines come from the comparison that made the verdict and do not change it.

When a refusal rests on something measured (the finding did not improve enough, by the rule above, or trunk's retry confirmed a regression), the gate also prints the line `homeboy-gate-verdict final`, and Homeboy records the failure without running the gate again. A refusal only for what could not be measured (including one where the finding did improve enough, or where only occurrences the retry could not measure leave too many), or an end without a verdict, does not print it and keeps Homeboy's second run.

A Cook runner that can write beside the original pass evaluation saves passing and final refusal reports in `acceptance-gate/`, using the [tools gate's cache helpers](#tools-self-repair). Triage and confirm reuse the report before importing or measuring when the pinned base, exported candidate tree, staged tools, findings, frozen capture receipt, importer zip, trunk transformer, plugin and WordPress pins, URL, signature, cells and optional reduced repro match. For client candidates this keys the merged client source, not the generated package or re-export. The Cook gate also reads this cache before re-exporting and reuses a final refusal when both clients cleared the finding. Missing, inaccessible or changed inputs fall back to measurement; crashes and non-final refusals are not saved. Confirm logs reuse, preserves warnings and refusal feedback, and still requires the usual corpus check for a passing head.

The Cook gate deletes its working files when it ends, so this log is what remains of its measurements. A head that triage or confirm checks keeps `acceptance.json` and each measurement's `findings.json` in its `<head>-checks-<signature>` directory, under the [retention](#automating-the-loop-with-homeboy) rules.

### Bounded performance replays

Triage gives performance Cooks a frozen target and a checkpoint bundle from the measured import (`retain_replay: true`). `page_compile` compiles only the heaviest page's prepared plan against retained shared state, using the measured Blocks Engine revision's `compile-page-steps.php` driver. `compose_step` runs `wp static-site-importer recompose` in two disposable Studio sites and compares the named step, not the whole command. Compose-dominant `import_wall` compares composition time with the rest of the recorded import time held fixed. Compose peak memory uses the same replay. Other phase peaks still use the existing acceptance path: a compile-worker or batch peak is not evidence of a single page's peak.

The gate starts base and candidate together. It requires matching output hashes and a candidate that crosses the budget or meets the frozen relative target (candidate/base at most 0.80 by default). A finding may specify `replay_ratio` or an exact hash-pair exception in `replay_output_change` (`reason`, `base`, `candidate`). Missing retained inputs block dispatch for a replayable finding rather than starting a full-site re-import in Cook. Confirm still re-imports the whole capture to check the fix in context.

### Compile a finding's routes

`gates/compile-routes.sh` shows what a Blocks Engine change does to captured pages without importing the site again:

```sh
SSI_ZIP=static-site-importer.zip bash lab/import-loop/gates/compile-routes.sh \
  <site>/wp-content/static-site-importer/direct-artifact-imports/.ssi-artifact-run-direct-<id> \
  /src/blocks-engine/php-transformer /tmp/compiled /about/ /contact/
```

It compiles each route's retained page plan in its own PHP process (`COMPILE_ROUTES_JOBS` at once, by default up to 4) and compares the result with the receipt the import kept, so trunk is not compiled again. Per page it writes `trunk/` and `candidate/` (`blocks.html`, `styles/`, `diagnostics.json`, and `facts.json` for what else the page hands to composition) and `changes.diff`. An unchanged transformer gives an empty diff. The run needs `retain_replay: true` and is only read; a missing or corrupt checkpoint fails with its name.

The first output line says whether the shared plan was reused. A reused plan does not show a change to the shared preparation, and the command cannot tell that a candidate makes one: pass `--prepare` to redo that stage and learn whether its result changed. Site-wide composition and materialization are not covered: composition needs every page of the site, so its result for a few routes would differ from the import's.

Triage gives each Blocks Engine Cook with recorded routes the retained import as provider evidence `retained-replay`, and the prompt gives the command with the finding's pages. When the archive passes Homeboy's evidence limit, triage leaves out the largest media payloads (images, video, audio, fonts, PDF; never text), only as many as needed. Compiling a page does not normally read them; one that does fails and names the payload that was left out because of its size. When the import kept no replay, or the archive is still too large, the prompt leaves the command out.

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

Do not use plain `studio site delete --path <site>` for this: by default it moves the site's files to the OS Trash, which frees no disk space until you empty it. The automated loop has its own [retention](#automating-the-loop-with-homeboy) and does not use this command.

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

`lab/import-loop/loop.json` is a [Homeboy](https://github.com/Extra-Chill/homeboy) workflow (`homeboy/workflow/v1`) that runs the cycle above unattended for one source URL. One pass is one workflow instance. Homeboy runs the steps, Cook fan-out and the chain of passes; the scripts in `lab/import-loop/` hold the import-specific logic. See the [loop trust settings](../../lab/import-loop/README.md#trust-settings) for the GitHub allowlist and merge approval requirement.

Each pass:

1. **captures**: reuses the site's kept capture, or captures the site again with the
   latest released capture client (`compare-client.json`) for a
   [recorded reason](#the-capture-step-capture-stepsh). Template-cluster capture freezes reference evidence
   for every browser-captured route. The separate **import** step re-imports that capture
   through the latest Static Site Importer release with the Blocks Engine transformer at
   trunk (or a pinned SHA), replacing the copy shipped in the release zip;
2. **evaluates** the import (the checks below) into `findings.json`;
3. **triages** each blocker into a GitHub issue on its owning repository;
4. **cooks** a fix for each issue, accepted only if the change proves itself without
   regressions in the measured scope;
5. **confirms** each fix PR by re-measuring the own change of its exact head on
   what the pass measured ([own change](#the-candidates-own-change)): a Blocks Engine head as the transformer, a Static Site
   Importer head as the importer, and a Data Liberation Agent head as the
   capture client, whose re-export is confirmed against a release-client
   re-export of the same frozen capture (`gates/client-candidate.sh`), and
6. **marks confirmed drafts ready** and hands confirmed heads to Homeboy
   for landing. Each Cook's fix
   is confirmed when that Cook settles (a `per_item` step), and open fixes no
   Cook works this pass are confirmed alongside the Cooks;
7. **scores** the pass into `<runs>/<slug>-scoreboard.jsonl`, with its
   `cost` (`cost.mjs`): per-step `wall_ms` and `cpu_seconds` and the pass's
   `cpu_seconds` from `homeboy runs show <instance>`, and `cook_hours` and
   `cook_count` from its Cook runs. A value Homeboy does not report is null,
   never estimated. The line also says [what the pass waited
   on](#where-a-pass-spends-its-time). Scoring then applies
   retention (`retain.mjs`): it stops the slug's Studio sites, drops every
   one except the scored pass's own from Studio and the disk, and prunes each
   check's `source` and every `parity-capture` (keeping
   `compare/materialization/report.json`, which triage reads). Verdicts,
   findings, compare logs, prompts and logs stay. Any top-level entry of
   `<runs>` untouched for `runs_max_age_days` (default 7, or
   `LOOP_RUNS_MAX_AGE_DAYS`) is removed, except `loops/`, `corpus/`,
   `clones/`, `captures/` (each site's captures expire by their last use), `findings/` (each [record](#the-findings-record) expires once its issues are closed), `corpus-pr/` (below), scoreboards, status pages, import ledgers (`<site>-imports.jsonl`) and entries holding a site Studio
   reports running (`studio site list`); every Studio site registered under a
   removed entry is deleted from Studio first. When Studio cannot be listed,
   entries holding a site are kept. Pruning does not count as use: it leaves
   modification times as they were, and writes nothing where it already ran.
   The shared [source observations](#shared-source-observations) no compare used
   for `runs_max_age_days` are removed too.

   `<runs>/corpus-pr/` changes on every [corpus check](#corpus-no-regression-checks), so its
   children expire one at a time:

   | Child | Removed when unused for |
   |---|---|
   | `replay-*` (kept failure evidence; one run can keep 18 GB) | 2 days, or `runs_max_age_days` if shorter |
   | `trunk-*`, `importer-*`, each of `heads/*` | `runs_max_age_days`; the newest trunk and importer trees stay |
   | anything else | never |

   A running `corpus-pr.mjs` records what it uses in `corpus-pr/.claims/`
   before using it, and scoring never removes a claimed child, one holding a
   site Studio reports running, or, when Studio cannot be listed, one holding
   any site. Copy replay evidence elsewhere to keep it longer.

### The `triage` step: `triage.mjs`

Triage gathers issue records, trusted comments, linked PR heads and verdicts,
Cook outcomes from the scoreboards, and the measured base SHAs. The ordered
rules in `decide.mjs` choose one action per blocker; the shell carries out that
choice and writes the existing `triage.json` contract.

`triage.json` records `tools_base`, the git checkout of the pinned tools that
triage runs from. Triage stages a copy of those tools for the Cook gates and
confirm (`gate-tools`), and that copy is not a git checkout, so confirm reads
the pinned tools commit from `tools_base` (`git -C <tools_base> rev-parse
HEAD`) and puts each tools head's own change on it. The staged copy stays the code
confirm runs.

A Cook on a structural editability finding (`block_nesting_deep`,
`editor_list_view`, `block_wrapper_heavy`) gets a target instead of every
comment on its issue (`wrapper-census.mjs`). While the import is served, the
editor check aligns saved `core/group` blocks with frontend `.wp-block-group`
elements in document order, without requiring a post-content container. The
longest matching subsequence uses tag, id and saved classes (allowing extra
frontend classes) and prefers consecutive matches to skip matching template
chrome. Unmatched groups are counted, not targeted; if no saved group aligns,
the page is unmeasured.

The check tests `display: contents` at 390, 768 and 1440 px in disposable tabs
with reduced motion and settled animations, never saving the changes. Only
plain rendered groups without identity, semantics, paint, clipping, sticky or
fixed position, animation or generated content are eligible. A trial must leave
all other element boxes within 0.6 px at every tested width; accepted groups
stay dissolved for later trials. An ancestor with `display: none` makes that
width inconclusive, but a group's own `display: none` vetoes removal. At least
one width must prove redundancy. The page has a 45-second measurement budget;
a timeout discards partial results.

Triage uses the finding's worst route and names up to three proven targets,
with counts of redundant and total instances for each group/child class-family
and attribute-kind key (builder hashes become `*`). Groups without a sole
child use the group part of the key alone. The prompt distinguishes a measured
zero, with counts, from an unmeasured page, with a reason. The wrapper-weight
finding records redundant, unrendered and unmatched group counts; neither the
1.1 limit, the groups-per-leaf ratio nor the finding's verdict depends on this
measurement.

Each earlier Cook on the issue (from the scoreboards) gets one line: the key
it targeted, its outcome and the next pass's measure. Each loop record also
gets one line, and guidance a person wrote stays whole. Proven targets that
failed before are listed last. The Cook item carries the first key as `target`
(and `target_route`), and `score.mjs` copies both onto the scoreboard.

The tools lane always uses Static Site Importer. For a measured finding, a
measured owner wins. Otherwise the
existing issue owns the default route; with no issue, the finding's declared
owner is the fallback. Triage uses the newest surviving reroute decision
across the finding's open records for this site, regardless of which issue or
linked pull request carries it. A closed record's decisions, earlier reroutes
and design rounds count only when triage continues on that same issue by
reopening it or waiting for its fix to be released. They don't set the lane or
mode of a Cook on another issue, even if it shares the signature, but the Cook
can still read its reports as background. Guidance and tools fixes still reset
the history of the issue they apply to. A
trusted guidance comment can redirect a site by naming its URL and including
`Decision: reroute <repo>`. The design prompt asks for that exact line;
`Decision: reroute static-site-importer/lab/import-loop` (or `lab/import-loop`)
reroutes the finding to the loop's own tools: triage files or tracks it in
Static Site Importer with `path: lab/import-loop` in its reroute scope, and it
cooks as `tools_cook` on that site's later passes. Plain `static-site-importer`
reroutes to the importer's product lane.

An ordinary product Cook is offered `reroute` and `check-wrong` in the same
words as a design round (`cookChoices` and `designChoices` in
`triage-issues.mjs`); only a design round may `narrow`, `approach` or
`accept`. Its decision is read from its Cook note and counts for the site that
note names, under the same tools-fix and guidance rules, and it isn't a failed
Cook. It does not move a finding back to a repository the finding was already
rerouted from on that site: that, like a decision the record cannot follow,
opens a design round on the issue that reported the return. The design Cook
sees the filtered reports from both records, and can still send the finding
back. The round replaces the ordinary decision; if it does not reroute, triage
keeps cooking on the issue that ran the round rather than reviving an older
reroute from the other record.

A product Cook that finds the import's output correct and the check wrong
reports `Decision: check-wrong`, followed by why the output is correct, what
the check should accept instead, and the measured evidence. It is a tools-lane
reroute (`rerouteOf` reads it as `static-site-importer/lab/import-loop`):
triage's `reroute` effect files or tracks a Static Site Importer issue with
`path: lab/import-loop` and `from: <original issue>` in its reroute scope,
quoting the decision, posts the reroute notice on the original, and the
site's later passes Cook the check fix there in the tools gate's
measured-target mode. A merged tools fix that closes that issue links the
original through the scope's `from`, so the tools-fix rule below clears the decision on
the original and the next pass re-measures the finding with the fixed check;
the corpus replay guards every other site. `Decision: accept` keeps its
meaning: the output is imperfect and no sound fix exists, and the finding
stays an exception until guidance arrives.

`Decision: check-right` is the mirror of `check-wrong`. The tools-lane Cook
prompt for a measured finding (`toolsChoices` in `triage-issues.mjs`) offers
it when the check measures the finding correctly on the current tools, so the
occurrences are real import output and nothing is left to change in the loop
tools. `rerouteOf` reads it as `{ checkRight: true }`, and `cookHistory` takes
it from a tools-lane Cook note even without a design round. When the issue is
an open tools record (`path: lab/import-loop` in its reroute scope), triage
routes the finding back to the owner lane for that site (`checkRightTarget` in
`decide.mjs`). By default it goes to the original owner issue named by the
scope's `from`. `Decision: check-right reroute <owner/repo#N>` (or the issue's
URL, or a repository name) names a different target. The finding is tracked
on that issue like a named reroute: triage posts the scoped note there and the
reroute notice on the tools issue, then Cooks it in the owner lane. If the
target is the owner repository's own record, triage tracks that record
directly. A named target that is the loop tools themselves falls back to the
original owner issue. A target outside the loop-owned repositories is ignored,
and the finding keeps cooking in the tools lane. Guidance on the tools issue, or a merged tools fix
closing it, clears the decision like any other.

A reroute decision can name an existing issue instead of a repository:
`Decision: reroute Automattic/static-site-importer#3680` or the issue's URL
(`rerouteOf` in `lib.mjs`). Triage's `reroute` effect (`triage-issues.mjs`)
tracks the finding on that issue when it is open, written by a trusted
account (the same allowlist as other decisions) and in a loop-owned
repository (`repos.json`): it posts a site- and finding-scoped
`import-loop:rerouted` note there and the reroute notice on the original
issue, once each, files nothing new, and the Cook works that issue. Otherwise
it files as for a repository-only reroute, unless the decision is served
(below). The design prompt asks the Cook to
search the target repository's open issues for the same cause, including
issues other reroutes filed in the pass, and to name the match in its decision.
Repository-only decision reroutes in one pass with the same target repository,
lane, evidence stage and cause (the decision's first sentence after the
target, normalized; `rerouteCause`) file one issue; the other findings track
it the same way. Measured reroutes keep one issue per finding.

A decision that names an issue is served when that issue was closed as
completed after the decision was written (`completedAfter` in `decide.mjs`):
what blocked the finding is gone, so triage files nothing and cooks it at its
owner issue again. Triage reads the named issue once per pass (`servedBy` in
`triage-issues.mjs`) and `cookHistory` carries the answer as `rerouted.served`:

- While the fix is merged but not in the inputs this pass measured
  (`unreleasedFix`), the finding waits as `awaiting_release` on its owner issue.
- Neither the Cook nor the design round that reported the decision counts
  toward the Cook cap or the design rounds.
- The next Cook's filtered comments show the decision, followed by a note that
  the named issue is fixed and by which pull request. The fix is a new fact, so
  a Cook that stopped with `no_change` is followed by a Cook, not a design round.
- A served `Decision: check-right reroute <owner/repo#N>` returns the finding
  to the owner issue in the tools record's scope.

An issue closed as not planned, already closed when the decision was written,
written by an untrusted account, or that cannot be read serves nothing, and
neither does a decision naming only a repository: those file as above.

The destination's issue record decides what triage does to the issue itself:

| Destination issue | Record |
| --- | --- |
| Rerouted to another repository or a named issue, and not served | `reroute`: files it there for this site, or tracks the named issue or the issue this pass filed for the same cause |
| None, or only closed hand-written issues whose merged fix the measured base contains (or that have none) | `file`: the new body links those closed issues as related |
| Open, whoever wrote it | `track` |
| Closed, a merged closing PR whose merge commit the pass's measured base for that PR's repository doesn't contain; or a served reroute whose fix the bases don't contain | `awaiting_release`: tracked, not reopened and not cooked; named in `triage.json` `awaiting_release`, the scoreboard line and the status page |
| Closed otherwise, and filed by the loop | `reopen` |

A signature names a kind of finding, not one bug, so only the loop's own
closed record is reopened: an issue whose body has the `LOOP_DISCLOSURE` line
or a reroute-scope marker (`ownIssue` in `lib.mjs`). Measured first-divergence
findings additionally require [shared failure evidence](#shared-import-checks).

The measured base is `bases[repo]`: the commit of the importer release the
pass imported through, the commit of the capture client release it captured
with, and Blocks Engine's pass `trunk`. Containment is git ancestry of the
merge commit against that base (`containsCommit` and `unreleasedFix` in
`lib.mjs`). When a later pass measures a base that contains the merge, the
finding takes the `reopen` path, or `file` when the closed issue is
hand-written.

Triage reads each measured PR's state after preparing its head and about once
per minute during the check, stopping the check and its sites without a verdict
when the PR merges or closes and continuing when the read fails. A merge absent
from the measured base uses `awaiting_release` even if the issue still reads as
open; a PR closed without merging is dropped and triage plans from the remaining
linked PRs.

| First applicable condition | Action |
| --- | --- |
| No configured owner or no faithful acceptance cells | `wait` |
| Record is `awaiting_release` | `wait` (`awaiting release`) |
| The finding's own check could not measure one of its cells | `wait` |
| Linked PR already refuted at the same head and measured bases (and, in the tools lane, the same tools commit) | `wait`; neither triage nor confirm remeasures it |
| Product finding accepted by design, or design rounds exhausted without a reroute in every round | `except`; keep near misses, close refuted fixes not shared by active findings |
| Another design round is needed after all allotted rounds ended in reroutes | `wait`; the finding still counts as a blocker |
| Linked PR not refuted | `confirm_existing` |
| Issue already scheduled | `wait` |
| Another finding with the same recorded error or route and vertical shift has a Cook this pass or an open fix | `wait` (`shared_with` names its issue; no Cook attempt is counted) |
| Pass Cook budget spent | `wait` |
| Unmeasured blocker | `tools_cook` with the same-import tools gate |
| A tools fix reopened the site's design decision, an ordinary Cook's reroute would return the finding or cannot be followed, latest Cook stopped with `no_change` or `agent_declined` and no new fact, or the product Cook cap is reached | `design` |
| Otherwise | `cook`; a refuted PR is reworked on its own branch |

Unmeasured findings that recorded the same error share one Cook
(`recordedError` in `decide.mjs`: the evidence text, or its `error`, of every
occurrence, compared exactly). The Cook works the first finding's issue. Its
prompt lists every affected check with its issue and cells, its `cook_items`
entry lists the others under `shared`, and its tools gate gets one `--signature`
per finding: one evaluation and one corpus replay, which pass only when every
check is measured or structurally inapplicable. Findings with different errors,
or whose evidence names no error, keep their own Cooks.

Measured `visual_parity` findings use the same rule when their cells have the
same nonzero, signed vertical shift (copy minus source) on the same source
route, even at different widths. Page height, text position and image geometry
failures can supply the shift. The first eligible finding in triage order gets
the Cook unless a matching finding already has an open fix. The Cook's prompt
lists the matching signatures and cells. The other findings keep their own
issues and are measured again on the next pass; waiting does not spend a Cook
attempt.

Tools repairs and product Cooks run in the same pass; tools repairs take the
pass's Cooks first. A product finding waits (`measurement_pending`) only when
its own check could not measure one of the cells it fails in
(`measurementPending` in `acceptance.mjs`), because no gate could prove an improvement.
Acceptance does not fail a candidate for a cell the base could not measure
either, unless it is the finding's own. It lists those cells as
`unmeasured_on_base`; a gap only the candidate has still fails it.

Product Cooks use acceptance as a `repro` gate: it fails on the Cook base and
must pass on the candidate. This includes reworks, because Homeboy checks the
PR's base, not its refuted head, before dispatch. A finding that did not
reproduce on a fresh base capture and has no refuted head instead uses
acceptance as an ordinary `verify` gate. Since Homeboy 0.561 (#20917), every
ordinary gate must pass on the candidate and does not run on the base. The tools lane and the
import-failure lane keep their own repro gates.

Ordinary suite checks (`verify`) run only on the candidate. Homeboy 0.561
(#20917) removed base gates, together with `baseline-policy`. A failing
candidate gate fails the Cook, and trunk CI is what says whether the base is
green. GitHub CI still decides whether a PR can merge.

A refutation carries forward to later passes (`previousRefutations` in
`triage-history.mjs`, and the heads triage skipped in `skipped-heads.json`,
which confirm reads) as `{ pr, head, bases }`. A tools-lane refutation is the
tools gate's verdict, so it also records the tools commit it was judged with
(`tools`, the pass's `triage.json` `tools_commit`). It is reused only while
that commit is still the pass's tools base: once a tools change lands, the
next pass judges the open pull request again with the new tools. A tools-lane
refutation recorded without a tools commit is judged again too.

A pass with nothing to Cook, judge or land is idle (`idlePass` in
`decide.mjs`): no Cook items, every decision is `wait` or `except` with none
deferred, every linked head of every tracked finding was skipped as an
unchanged refutation, and no confirm is shipping a landing
(`<runs>/landings/`). Its successor would re-import an unchanged site for the
same decisions, so triage records `idle: { heads: [{ pr, head }] }` in
`triage.json`, reports `continue: false`, and the chain stops after that
pass's `score` (its scoreboard line carries `idle: true`). The supervisor
resumes it (see below).

A new fact is trusted guidance posted after the stop, the
completion of the issue its reroute named, a changed
measured owner, or a changed base SHA. A design round must narrow
the problem, change the approach, reroute it, find the check wrong, or accept
it; it isn't another
blind retry. Rework still counts toward the issue's Cook cap, and so does a
merged Cook whose blocker the next pass still measures, unless that blocker
improved in the cells both passes measured (`improved`, by the rule acceptance
uses: at least a fifth) or its measured value (`measures`) moved at least a
fifth closer to its limit. When the merge closed the issue, the pass
that measures it reopens it, or files a new one. Guidance resets the count.

An `except` posts the loop's `import-loop:cook-cap` notice on the issue,
naming the site it excepts. That notice is the durable record of the
exception (`cookHistory` in `lib.mjs`): a design decision a Cook reported on a
pull request survives after triage closes that pull request, and a notice of
either kind (accepted by design round, or design rounds exhausted) keeps that
site's finding excepted on later passes. It excepts no other site. The
exception lasts until guidance posted after the notice. A merged loop tools
change counts as guidance for the issues it links: a trusted, same-repository Static Site
Importer pull request that changed a loop tools path (see
[Tools self-repair](#tools-self-repair)) and links the excepted
issue: it closes the issue (`closingIssuesReferences`), or closes a tools issue
a trusted account wrote whose reroute scope (`import-loop:reroute-scope`) names
the excepted issue as `from`. A mention in prose, in the pull request's body or
in a closed issue's body, links nothing, so a tools change that only cites an
issue as evidence leaves its decisions in place. It counts only for a pass whose tools base
contains its merge commit (git ancestry of the tools checkout HEAD, recorded as
`triage.json` `tools_base`; the supervisor checks `origin/main`, the tools its
relaunch runs), so a pass measured with tools from before the fix keeps the
exception (`toolsPulls` in `lib.mjs` decides it once for every consumer). At
its merge time the lift reopens the design
decision: the issue's failed-Cook count resets and any accept or reroute is
cleared, but the site's design rounds and their scopes stay
(`toolsFixNotes` and `cookHistory` in `lib.mjs`). The next pass opens a design
round on that site (`a tools fix reopened the design decision`) instead of a
plain Cook, so a Cook that re-checks against the fixed check and still reports
`Decision: accept` re-establishes the exception at the next triage, and a real
fix lands as usual. A design round, Cook decision or cap notice counts against
the fix only when the deciding pass's tools base contains the fix's merge
commit: triage resolves the pass from its workflow instance (the design scope's
`instance`, which its Cook note keys start with, or the cap notice's
`pass-instance`) through that pass's scoreboard line to its `triage.json`
`tools_commit` (or the HEAD of its `tools_base`), and checks ancestry as above
(`passToolsCommit` in `triage-history.mjs`, `cookHistory` in `lib.mjs`). A
decision made with older tools, or whose pass cannot be resolved, leaves the
issue reopened until a pass with the fix decides. Only guidance resets the design-round count. A tools change
that links no excepted issue leaves every exception in place, so a fixed check
re-arms only the findings whose evidence it touched.

Add `--dry-run` to print decisions and planned Cook items without GitHub
writes. Use a scratch `--work` directory. To inspect a retained Lab pass
without repeating its imports, add `--replay-triage <triage.json>` and supply
that pass's findings, iteration and scoreboard. This uses
saved issue/head measurements and reads surviving trusted comments as of the
pass; it does not recreate missing historical GitHub state or build gates.

It starts the next pass until no blocker is left with an issue to work on,
the blockers are unchanged for 3 passes, or 60 passes have run.

#### The candidate's own change

A pass measures trunk at one commit, and its Cooks and open pull requests often
contain newer trunk commits. Every gate and head check therefore puts only the
candidate's own change on the measured commit (`gates/merge-onto.sh`), so nobody
is charged with regressions trunk gained in between. The own change is the
difference from the newest trunk commit the candidate contains, also when it
merged trunk in. A candidate with no trunk commit newer than the measured one is
merged as it is.

- When the own change does not apply to the measured commit alone, the whole
  candidate is merged, newer trunk commits included. So is a commit that is
  already on trunk. The log says so in one `merge-onto:` line with the number of
  newer trunk commits: read regressions from such a run with those in mind.
- A conflict in that whole merge fails the candidate and names the files.
- The trunk branch is `branch` in `repos.json`. Its tip is read from `origin`
  each time, because a stale `origin/<branch>` would count newer trunk commits
  as the candidate's own. If `origin` cannot be read, the local ref is used and
  the log says so; without either, the check stops with an error and gives no
  verdict on the head.

### The `cook_note` step: `cook-note.mjs`

The loop keeps its own decision record. Homeboy no longer posts a note when a
Cook ends, so after the `cook` step (every Cook item: plain, design, tools-lane
and rework Cooks) `cook_note` posts one note per Cook that ended without a pull
request, on the Cook's task (the issue, or the pull request a rework worked):

```text
<!-- import-loop:cook-note <cook_id> {"site":"<site id, or a public demo's URL>","instance":"<workflow instance>"} -->
<the Cook's review summary>
```

The summary is `.data.review_form.summary` from `homeboy agent-task review
<cook_id>` (its `incomplete_reason` when it has none), so a Cook's
`Decision: accept`, `reroute`, `check-wrong` and `check-right` lines land on
the issue. For a public demo the whole summary is posted; for any other site
only the decision and its target, and the full summary stays in the
[finding's record](#the-findings-record). The step reads the Cook ids from `homeboy runs show
<instance>` and their tasks from `triage.json` `cook_items`, and skips a Cook
that published a pull request or was superseded by an active Cook. Before
posting it looks for a trusted note already keyed by that Cook id, the loop's
or Homeboy's, so a rerun posts nothing new.

Import-failure Cooks get the same note. `cook-note.mjs --step <cook step id>`
selects which Cook step's items it reads (default `cook`), paired with the
triage file whose `cook_items` that step ran: `cook_note` passes the pass's
`triage.json`, and `cook_note_import_failed` (after `cook_import_failed`,
gated on `import_failed`'s `/cook_count`) passes `--step cook_import_failed`
with `import_failed`'s `triage_path`.
Their notes name no site or pass, because their ordinary Cooks are not offered
a decision.

This note is the record `cookHistory` (decisions, failed counts, design
scopes), `triage-history.mjs` (`stoppedCook` and `guidanceAfterStop`) and the
supervisor's guidance check read. They take it exactly like the
`<!-- homeboy:key=agent-task-note:<cook_id> -->` notes Homeboy posted before,
keyed by the same Cook id (`isCookNote` and `cookKey` in `lib.mjs`), and keep
reading those older notes as history. A note without a site decides only
through a design round's scope, or as a tools-lane `check-right`.

### The `capture` step: `capture-step.sh`

The source rarely changes between passes, so every chain of a site shares one kept capture, `<runs>/captures/<site key>/capture`, keyed by the canonical source URL (below). `site-capture.mjs` decides whether the pass reuses it. The step captures again only for one of these reasons, reported as `reused: false` with `recapture_reason` and `recapture_detail` in its output, in `<pass>-capture.json` and in the scoreboard line's `capture`:

| `recapture_reason` | When |
| --- | --- |
| `no_kept_capture` | The site has no kept capture, or its receipt names no usable client. |
| `capture_options_changed` | The receipt's options differ from `compare-client.json`'s `capture_options`. |
| `capture_routes_missing` | The receipt records routes whose browser capture failed. |
| `capture_findings_recorded` | The last evaluate of this capture, in any chain of the site, recorded blockers the capture client owns. |
| `capture_too_old` | A URL site's capture is older than `capture_max_age_days`. |
| `client_fix_released` | A merged change in the client's repository links an issue tracked for this site, and the newest release has it while the client that made the capture does not. |

A missing route or finding that a recapture did not clear is not a reason to capture again (`<capture>-record.json` holds what the capture was taken to fill); a client fix or age still is. A client release alone is no reason either: evaluate and the gates compare with the client named in `capture-receipt.json`. When a site has no shared capture yet, the newest one an earlier chain kept as `<runs>/<slug>-capture` is taken over. Run one chain per site at a time: a recapture replaces the capture its other chains read.

To capture, the step resolves the newest uploaded DLA package and runs the same `capture.sh` as corpus recapture, using `compare-client.json`'s `capture_args` (`--reference-sample all --route-limit templates --route-selection template-coverage --template-clusters`). It captures into `<pass>-capture-source`, logs to `<pass>-capture.log`, and replaces the kept capture only after DLA exports a usable receipt. It keeps the replaced capture as `<capture>-previous` for import-failure bisection.

Capture, evaluation, acceptance and corpus replay share downloaded client tarballs in `clients/` under the shared Studio home (`IMPORT_LOOP_STUDIO_HOME`, defaulting to `~/.import-loop-studio` for the account running the loop). This cache is separate from npm's and stays shared across gates with private homes. A release URL has one cache entry: concurrent callers share the `curl` download, an interrupted transfer resumes on retry, and the loop checks the archive with `gzip` and `tar` before publishing it to the cache. A damaged entry is downloaded again, and an unwritable cache falls back to installing the URL. Local packages are unchanged; receipts and measurements still name the release URL, not the cache path. Retention removes archives and unfinished downloads unused for `runs_max_age_days` (seven days by default). Cached releases do not need the release host, but npm dependencies and Chromium may still need their own downloads.

A failed attempt can leave work in `<pass>-capture-source` without a receipt. The retry passes `--resume` with that same directory when its URL, package and arguments still match. Within an attempt, transient capture failures are resumed while the count of missing routes decreases, up to three times. Template-derived and source-absent routes do not trigger this loop. DLA may rediscover and report progress on all routes; with a complete stored artifact it reuses that route rather than taking another browser capture.

The capture step canonicalizes the source URL before capture and passes that URL to import and evaluation. The loop uses it for per-site decisions: scheme and host are lowercase, default ports and fragments are removed, and an empty path becomes `/`. The path and query still distinguish sites. Existing design and reroute scopes and cap notices are matched using the same rules; they do not need to be rewritten.

### The `import` step: `import-step.sh`

`lab/import-loop/import-step.sh` takes the frozen capture from the `capture` step and creates a Studio site. For a URL it imports the capture; for a folder it imports only the original snapshot carried alongside it. It never resolves or runs the capture client. It needs `curl`, `unzip`, `jq` and a Blocks Engine clone (`git clone https://github.com/Automattic/blocks-engine /tmp/loop/blocks-engine`).

Every loop step reaches Studio through `lab/import-loop/studio.sh`, never a global `studio`. It runs the Studio nightly CLI `tools.sh` installed beside the pinned tools (`<pinned checkout>/.studio-cli`, a link to `loops/studio-nightly-<build>` under the runs directory), or `IMPORT_LOOP_STUDIO` (an executable, or a Studio CLI `main.mjs`). Studio keeps its config and site registry under `$HOME/.studio`, and loop steps and Cook gates run under private HOMEs, so `studio.sh` runs Studio with `HOME` set to one directory every loop process shares: `IMPORT_LOOP_STUDIO_HOME`, by default `~/.import-loop-studio` of the account. WP-CLI for every loop site is `studio.sh wp --path=<site>`.

`tools.sh` resolves the current nightly once per pin and installs each build once, with `lab/import-loop/studio-install.sh <dir> [<archive URL>]`; run that yourself to install one by hand. If the nightly cannot be resolved, downloaded or extracted, the pin fails; it never falls back to a release. An install that no pin links to and no pass has used for the age at which stale pins are removed is deleted.

#### Shared source observations

Compare renders every frozen reference cell twice: the capture's own page (the source) and the import (the candidate). The source is the same in every comparison of one capture, so the loop passes the client `--source-observations <dir>` and it renders each source once. All comparisons of loop captures share one directory on the machine: pass evaluation, candidate gates, trunk confirmation (`gates/accept.mjs`), the tools gate and the corpus, for a whole capture or selected cells (`scoped-compare.mjs`).

- The directory is `source-observations/` in the shared home above (`IMPORT_LOOP_STUDIO_HOME`), so gates under a private HOME find it. Deleting it is safe: the next compare renders and stores again.
- Only the source is shared. The candidate is rendered in every comparison.
- The client decides what may be reused: its key covers its own code, the browser, the host, the website's bytes and the cell, a damaged entry is rendered again, and entries are renamed into place, so parallel gates can share the directory. The key does not cover the loop: if you change how `candidate-routes.mjs` or `scoped-compare.mjs` makes the client render the *source*, delete the directory.
- The loop asks each installed client once per process (`compare --help`) and leaves the option out when the help does not name it. The version does not tell: v0.57.0 lacks the option.
- The client's line `[compare] source observations: N reused, N rendered, N stored` is in `compare.log` and in the step's log.
- Scoring removes entries unused for `runs_max_age_days`. Last use is the later of the file's access and modification times. On a filesystem mounted `noatime`, an entry expires that long after it was stored.

#### The pinned WordPress version

Every loop site runs one pinned WordPress version, never Studio's `latest`, which moves when WordPress ships a release ([#3778](https://github.com/Automattic/static-site-importer/issues/3778): Studio's `latest` moved from 7.1.5 to 7.2 mid-run and every later import changed). `studio.sh` adds `--wp <version>` to every `studio site create` that does not pass its own: `gates/reimport.sh`, the corpus `measure`, `record`, `replay` and `recapture` runs, `gates/blocks-engine-contracts.sh`, and the tools gate. The version is `IMPORT_LOOP_WP_VERSION`, or, when that is empty, the `wp_version` default in `lab/import-loop/loop.json`, the one place the pin lives (`studio.sh wp-version` prints it; `studio.mjs` exports it as `wordpressVersion()`). The workflows thread one `wp_version` input:

- `loop.json` `wp_version` (default the pin) is passed to the `import` step and as `--wp-version` to the steps that re-import (`import_failed`, `triage`, `confirm`, `confirm_uncooked`, `confirm_import_failed`). Triage records it as `triage.json` `reimport.wordpress`, and every Cook gate it writes exports it.
- `supervise.json` `wp_version` (empty: the chain's default) becomes each relaunched chain's `wp_version` (`run.sh` `LOOP_WP_VERSION`).
- `corpus-pr.json` `wp_version` (empty: the pin) applies to every replay and baseline it records; `corpus.mjs` takes `--wp-version`.

The resolved version is run evidence: the `import` step's output records it as `wordpress`, each re-imported site keeps it in `<site>/.studio-import/wordpress-version`, and corpus results, baselines and `.recorded.json` name it (below). Moving to a new WordPress release is an explicit, reviewable change: bump the `wp_version` default in `loop.json`, then rebaseline.

`gates/reimport.sh <php-transformer> <capture> <site>` makes each site. It builds a candidate Static Site Importer zip from the release (`SSI_ZIP`), lays a candidate importer's sources over it (`SSI_SOURCE`), swaps the chosen Blocks Engine transformer into its vendor slot and removes classmap entries for the bundled copy, then creates a blank Studio site, installs that zip, and imports the capture through WP-CLI with inert scripts. The site is created stopped (`--start=false`), and before it serves a request or runs the importer, `lab/import-loop/no-auto-updates.sh` writes the mu-plugin `wp-content/mu-plugins/import-loop-no-auto-updates.php`, which defines `AUTOMATIC_UPDATER_DISABLED`. WordPress background updates (core, plugins, themes and translations) stay off for the site's lifetime, so the site measured is the site created: a background core update would otherwise write `<site>/.maintenance` mid-import ([#3748](https://github.com/Automattic/static-site-importer/issues/3748)). `gates/blocks-engine-contracts.sh` sets the same switch on its disposable site. The setup and import log is kept as `<site>/.studio-import/receipt.log`. It refuses, on stderr, an import Studio failed (with the importer's reason codes), a site left in maintenance mode (`site_in_maintenance_mode`) and a site that does not answer (`site_not_serving`), and prints the site's URL on the last stdout line. To run the step by hand:

```sh
bash lab/import-loop/capture-step.sh https://example.com/ /tmp/loop/example-p1 /tmp/loop/example-capture
bash lab/import-loop/import-step.sh https://example.com/ /tmp/loop/example-p1 /tmp/loop/example-capture /tmp/loop/blocks-engine \
  > /tmp/loop/example-p1.json
```

After the import, and before the site is served, `gates/reimport.sh` runs `lab/import-loop/development-mode-off.sh`, so every site the loop checks (pass sites, gate re-imports, base sites and corpus sites) serves pages as a visitor's site does ([#4259](https://github.com/Automattic/static-site-importer/issues/4259)). Studio defines `WP_DEVELOPMENT_MODE` as `'theme'` when it is undefined, which turns off WordPress's theme.json cache and about doubles the cost of a page. The import itself still runs in Studio's mode, because it writes theme files. The script then clears the cached theme file data and sets the constant to `''` in `wp-config.php`, where it survives a stop and start. It leaves an already switched site alone. A site that cannot be switched is refused with `development_mode_not_switched`, never measured in the old mode. A site made without `gates/reimport.sh` keeps Studio's mode until you run `bash lab/import-loop/development-mode-off.sh <site>` on it.

An acceptance re-import must differ from the pass's import only by the candidate ([#3788](https://github.com/Automattic/static-site-importer/issues/3788)). `gates/reimport.sh` records the plugins the import leaves on the site, with their versions, in `<site>/.studio-import/plugins.json`. Triage hands the pass site's record to every Cook gate and head check as `IMPORT_LOOP_BASE_PLUGINS`, and the re-import installs those exact versions before it imports, so the importer does not fetch a newer wordpress.org release (Jetpack 16.5 changed the served `<title>` relative to the pass's 16.4). Pixel scores from two hosts do not compare either: the findings record the evaluating `host`, and a Cook gate on another host re-imports trunk for transformer and importer candidates and passes it to `gates/accept.mjs` as `--base-site`/`--base-url`. For a capture-client candidate, `gates/accept.mjs` prepares the release re-export on the gate's host instead.

Arguments: the URL, a pass directory (`<slug>-p<N>`; replaced on import), the existing capture directory and the Blocks Engine clone, then optionally a full Blocks Engine commit SHA (default: the tip of `origin/trunk`) and the WordPress version. The step downloads the newest Static Site Importer release zip and re-imports the capture into `<pass>/site`. It prints the JSON inputs for `evaluate.mjs` to stdout or to `HOMEBOY_STEP_OUTPUT` when set:

```json
{ "url": "https://example.com/", "site": "/tmp/loop/example-p1/site", "site_url": "http://localhost:<port>",
  "source": "/tmp/loop/example-p1/source", "wp_cli": "<checkout>/lab/import-loop/studio.sh wp",
  "log": "…", "blocks_engine": "<sha>", "ssi_zip": "…", "ssi_release": "v…" }
```

#### A deterministic import failure (`import-failure.mjs`)

An import that fails is recorded under `<pass>-import-failure/attempts.jsonl`
with its error signature and its inputs: the capture (the SHA-256 of its
`capture-receipt.json` and the client release that made it), the Static Site
Importer release and the Blocks Engine commit. The error signature is the
error line (a PHP fatal or uncaught error, else the importer's reason codes,
else the log's last line) without what varies between identical runs:
timestamps, sizes, line numbers and temporary directories. The step prints the
signature and the inputs on stderr.

The first failure exits 1 and Homeboy retries the step. A retry on the same
capture imports with the failed attempt's importer release and transformer
commit, not the newest ones: both release while a pass runs, and moving inputs
would keep a deterministic failure from ever repeating. When a later attempt
fails with the same error signature on identical inputs, the failure is
deterministic. The step writes `failure.json`, prints
`{ "imported": false, "failure": "<pass>-import-failure/failure.json", ... }`
and exits 0, so Homeboy stops retrying. `evaluate` runs only on
`imported: true`, so it and the steps after it are skipped. The
`import_failed` step routes and Cooks the failure, and `score` records it.

Every import that succeeds appends its inputs to `<runs>/<site>-imports.jsonl`
(`<site>` is the slug without its `-s<N>` chain suffix). When a pass
captures the site again, the capture it replaces is kept as
`<capture>-previous`. The `import_failed` step (`import-failure.mjs route`)
then:

1. Bisects against the last import on the site whose inputs differ. Starting
   from those inputs, it swaps in one changed input at a time, in this order:
   capture, importer release, transformer commit. Each swap is re-imported with
   `gates/reimport.sh`. The first input whose swap fails with the same error
   signature is the culprit. An earlier input that is no longer on disk is
   reported `unavailable`; a missing release zip is downloaded again. If no
   earlier import exists or no input changed, the bisect is `skipped`. If no
   single swap reproduces the failure, it is `inconclusive`.
2. Picks the owner: the repository whose code the error names
   (`blocks-engine-php-transformer/` is Blocks Engine, `static-site-importer/`
   is the importer). If the error names neither, a transformer culprit routes
   to Blocks Engine and anything else to Static Site Importer.
3. Files or tracks an issue titled `import failed: <error>` with the error, the
   inputs on both sides, the bisect table, a repro command and
   `Loop signature: <findingSignature('import', 'import_failed', owner, error)>`.
   It uses triage's machinery: the same signature search (`signatureHits`,
   `ownIssue`), filing (`fileIssue` in `triage-issues.mjs`) and closed-issue
   rule. An open issue is tracked. A closed issue whose merged fix the failing
   inputs don't contain yet is tracked as `awaiting_release` (`unreleasedFix`).
   Any other closed issue the loop filed is reopened with an
   `import-loop:import-failed` note; hand-written ones are linked from a new issue.
4. Cooks the failure in the issue's repository, the way triage Cooks findings
   (`import-failed-cook.mjs`):
   - It freezes the failing inputs under
     `<runs>/<site>-import-failed/<signature>/`: the capture (`capture/`), the
     Static Site Importer release zip (`static-site-importer.zip`) and the
     Blocks Engine transformer the import ran (`engine/php-transformer`), with
     `inputs.json` naming them and the issue. A later pass with the same
     signature on the same open issue reuses them, even when it failed on a
     newer capture or release. A reopened or newly filed issue freezes again.
   - It reads the issue's Cook history (filtered issue comments and the Cook
     notes on its linked pull requests, `cookHistory`) and decides through
     `decide.mjs` with the same Cook cap (`--cook-cap`, default 2) and design
     rounds (`--design-rounds`, default 2) as findings. A design round posts
     the design notice and its Cook gets the design choices. An exception posts
     the cap notice and Cooks nothing. An open linked fix that still fails the
     frozen import is refuted: a rework note is posted and its Cook continues
     on that branch with the same repro gate as a fresh Cook. An open fix
     that is not refuted Cooks nothing; confirm judges it. A closed issue
     awaiting release Cooks nothing.
   - It queues one Cook item in the issue's repository with a repro gate
     (`<pass>-import-failure/<signature>.repro.sh`). From Cook's worktree root
     the gate puts the worktree's [own change](#the-candidates-own-change) on
     the commit the failing import ran for
     that repository (the transformer commit for Blocks Engine, the release's
     commit for the importer, `measuredBases`) with `gates/merge-onto.sh`, lays
     the candidate over the frozen inputs as confirm does (the candidate
     `php-transformer` in the release's vendor slot, or the importer's
     `candidate.paths` as `SSI_SOURCE` on the frozen transformer), and
     re-imports the frozen capture with `gates/reimport.sh`. It passes only
     when the import succeeds and the site serves, so it fails on the Cook's
     base. Its gate inputs (and the agent's provider evidence, under the same
     ids) are `import-failed-gate`, `import-loop-tools`, `studio-cli`,
     `capture`, `ssi-zip` and `transformer`. A repository the frozen re-import
     cannot run (the capture client) or one without a measured commit waits.
5. Writes `<pass>-import-failure/import-failed.json` (with the decision and the
   frozen directory under `cook`) and `<pass>-import-failure/triage.json`, a
   triage-shaped record of the tracked failure (`check: import_failed`, no
   cells, the frozen inputs as `reimport` and `transformer`). The step output
   carries `cook_items`, `cook_count`, `tracked` and `triage_path`.
   `score.mjs` copies the record onto the scoreboard line as `import_failed`
   (`signature`, `owner_repo`, `issue_url`, `subject`, `culprit`, `inputs`), and
   the status page names the issue.

The `cook_import_failed` step Cooks each item like the `cook` step. Then
`confirm_import_failed` runs `confirm.mjs` on that `triage.json`: each linked
fix's own change is put on the same commit and re-imported on the frozen inputs
(`importAtHead` in `lib.mjs`), confirmed when it imports and serves, and landed
through the normal path (the corpus status and `homeboy agent-task ship`). The
supervisor keeps waiting on the issue until the landed fix closes it.

Add `--dry-run` to `route` to bisect and print the decision without GitHub
writes or head re-imports.

Capture and visual parity install Chromium using the capture client's own Playwright. The local browser checks install the headless shell from the loop tools' Playwright. Cached revisions are reused without removing other tools' revisions. A missing browser is a gate error, not an unscored visual cell.

`evaluate.mjs` starts the pass's Studio site before measuring it and stops it on exit, including on failure, SIGTERM, or SIGINT. Starting a pass also stops any still-running sites from the same slug's earlier passes. Retention (`retain.mjs`) drops every other site of a scored slug from Studio and the disk, keeping the scored pass's site stopped. The capture is frozen: the next run with the same capture directory re-imports it without capturing again, so results are comparable. It captures again only when the kept receipt's `producer.package` is not the latest DLA release, or its `captureOptions` differ from `compare-client.json`'s `capture_options` (the options `capture_args` resolve to). To re-import a candidate, run it again with a new pass directory and the same capture directory: pass a Blocks Engine fix's full commit SHA as the fifth argument (it is fetched from `origin` when the clone lacks it), or set `SSI_SOURCE` to a candidate importer checkout, whose files are laid over the release's.

### `loop.json` workflow

Steps, in order: `tools`, `import`, `import_failed`, `cook_import_failed`, `cook_note_import_failed`, `confirm_import_failed`, `evaluate`, `triage`, `cook`, `cook_note`, `confirm_uncooked`, `confirm`, `score`. `import_failed` runs only when the import step reports `imported: false` (a deterministic import failure, see above), `cook_import_failed` (and `cook_note_import_failed`) when it queued a Cook and `confirm_import_failed` when it tracks the failure; `evaluate` and everything that depends on it run only on `imported: true`, and `score` always runs. Homeboy's `next_pass` starts the next pass while triage reports work to continue (a tracked finding that is not excepted, and a pass that was not idle), for at most 60 passes (`max_iterations`), and stops when the `score` progress key is unchanged for 3 passes (`stop_unchanged`). Each pass has a 400-step-run budget and a 36-hour deadline. Cook items and per-item confirm (which merges) may fail without ending the chain (`"join": {"min_succeeded": 0}`): the next pass sees the same findings and tries again.

Inputs:

| Input | Default | Meaning |
|---|---|---|
| `url` | required | Source URL. |
| `slug` | required | Run name; reusing a slug continues that run's passes. Captures are kept per site, not per slug. |
| `loop_dir` | required | `lab/import-loop` directory of the checkout. |
| `tools_repo` | required | Checkout whose `tools_ref` each pass pins (`tools.sh`). |
| `tools_ref` | `origin/main` | Commit-ish the loop's scripts are pinned to each pass. |
| `definition` | `""` | The chain's own definition file, which `run.sh` launches it on and a pass replaces when `loop.json` changes on `tools_ref`. Empty: the pass always takes the ref's tools. |
| `runs_dir` | required | Where passes, clones and scoreboards are kept. |
| `runs_max_age_days` | `7` | Age after which an untouched run entry is removed at scoring. |
| `capture_max_age_days` | `7` | Age after which a pass captures the site again instead of reusing its kept capture. |
| `capture_budget`, `import_budget` | `60m` each | Minimum time budget per attempt for each phase (duration with unit, e.g. `90m` or `7h`). |
| `capture_seconds_per_route`, `import_seconds_per_route` | `0` each | Operator-selected sizing rates: each budget is the greater of its minimum and the route count times its rate. Zero uses the minimum. |
| `capture_route_hint` | `0` | Estimated discovery count for a new or growing site; capture sizing uses the greater of this hint and the last frozen receipt's discovery count. Import sizing uses the new receipt's exported route count. |
| `blocks_engine` | required | A Blocks Engine clone the loop owns; it is fetched and reset each pass. |
| `blocks_engine_sha` | `""` (trunk) | Full commit SHA to pin the transformer. |
| `cook_model` | required | Model route Cook uses (see `homeboy agent-task providers`). |
| `cook_placement` | `auto` | As `homeboy agent-task cook --placement`. |
| `cook_priority` | `high` | Cook priority. |
| `gate_timeout_seconds` | `10800` | Wall-clock limit for each Cook gate (`--gate-timeout-seconds`). The acceptance gate re-imports the whole site with the candidate and re-imports the base too when a flag still needs trunk and the pass's site cannot be measured, so it needs about twice the site's import time plus measurement. At 5400, a site with a 57-minute re-import under Cook load timed out as `gate_environment_unavailable`. |
| `corpus`, `corpus_sites` | `""` | Frozen-capture corpus that confirm uses to refute fixes that regress other sites. |

When the target branch moves onto files a finished candidate touches, Cook publishes a clean replay without running its gates again.
Acceptance measures the candidate's own change on the pass's pinned base either way, and the pull request's CI and the frozen corpus judge the merged result before it lands.
Support for `moved-target` starts with the first Homeboy release after 0.569.2.

Each Cook step may run for 16 hours. The step's limit covers every Cook of the pass, and a busy machine measures their gates mostly one after another: at 8 hours, a 21-route site's pass cancelled three Cooks whose candidates were finished and still being measured.

Capture and import retry failures, not budget overruns. On an overrun, the step ends its process group and writes `step_budget_exceeded` with the phase, elapsed time and budget. The pass skips downstream measurement and does not start another pass; the supervisor reports the stop instead of relaunching it. The scoreboard's `phase_timing` records the last completed attempt's elapsed seconds and exported route count for each phase, with `seconds_per_route` for a fresh capture or successful import. Reusing the frozen capture is not a capture speed sample. Those observations also size the next pass. Each phase's budget is the greatest of three values: its minimum, the route count times its rate, and 1.5 times the slowest of the site's last three observations per route, multiplied by this pass's route count. The site's earlier chains (`<site>-s<N>`) count as history, and an overrun counts as at least its elapsed time. So a site that grows or slows down raises its own budget on the next pass instead of waiting for an operator. The step log and the timing or overrun record name the basis (`minimum`, `rate` or `history`). The chain's overall deadline still applies.

`run.sh` (below) fills required inputs except the model and forwards overrides such as `--input import_budget=7h`. To call Homeboy directly, from the repository root (the host needs an authenticated `gh`, `npm`, PHP, Node and this repository's `npm ci` with Playwright Chromium; `tools.sh` installs Studio):

```sh
homeboy workflow run "$PWD/lab/import-loop/loop.json" \
  --input url=https://example.com/ --input slug=example \
  --input loop_dir="$PWD/lab/import-loop" --input tools_repo="$PWD" --input runs_dir=/path/to/runs \
  --input blocks_engine=/path/to/blocks-engine-clone --input cook_model=<model> \
  [--input cook_placement=auto] \
  [--notification-transport <transport> --notification-route <route>]
homeboy runs show <instance>
```

### Naming the site in public

The sites in `sites.json` are public demos and keep their URL. Any other site
appears on GitHub only as an opaque id, `site-<12 hex>`: an HMAC of its
canonical URL, keyed with `<runs>/site-id-secret`. That file is created once
(mode 0600), and retention never removes it. Losing it, or moving a site to
another runs directory, gives the site a new id, and the loop no longer finds
the history posted under the old one.

`redact` in `lab/import-loop/public-text.mjs` is the one function that replaces
names. Each step that writes declares its site (`declareSite`), and `gh.mjs`
passes the text and text files of every GitHub write through it: titles,
bodies, comments and status descriptions. A write from a step that declared no
site fails with `gh_site_undeclared`. The function replaces:

- the site's URL and host, in any casing, with or without `www.`,
  percent-encoded or not, and a URL cut short inside the host;
- the site's names: the host's label (`example-bakery` in
  `example-bakery.test`), the site title, the theme name and the theme slug.

`redact` does not see the output of a Cook's gates, which can hold page text and
paths of the site. Homeboy withholds that output from the pull request.
`homeboy agent-task status` and `homeboy agent-task diagnose` still show it.

`imported-names.mjs` reads the title from the capture (its documents and
`capture-receipt.json`) and the theme's name and slug from the import receipt
(`<site>/.studio-import/receipt.log`). Triage records them as `triage.json`
`site_names` for the later steps. Without them only the host's label is known.

A name is compared without case, accents or separators, so `.example-bakery-x1`,
`Example%20Bakery` and `examplebakery` are one name:

- A distinctive name of eight letters or more also matches inside a longer word,
  and the whole word is replaced (`examplebakerycommunity99747`).
- A shorter name, or a title made of ordinary words only ("Green Valley"), is
  replaced as a whole token, where no letter or digit touches it.
- A name under four letters or a single ordinary word (`art`, `menu`) is
  replaced only as a whole segment of a rooted path (`/menu/`).
- One word of a several-word title is replaced on its own when it has four
  letters or more and is not in `ordinary-words.txt`: "Quillmere" of "Quillmere
  Bakery", never "Bakery".

Scope markers, notices and Cook notes match the site by its id, and by its URL
in text posted earlier. Files in the runs directory keep the real URL, except
that the texts in a [finding's record](#the-findings-record) carry the id;
`<file>.public` beside an issue body is the text that was sent.

Cook prompts give the id and say not to name the site in code, tests, comments,
commits or the pull request, nor to keep generated class names, which carry the
theme slug, in tests. Before landing, `confirm.mjs` rewrites the pull
request's title and body through the same function. It refuses a head whose
added lines or new file paths name the site in any of these forms (a name made
only of ordinary words is no ground to refuse), and lists each `file:line` in a
comment that the next pass's triage reads to rework the head. A diff it cannot
read leaves the head unconfirmed.

### The finding's record

`<runs>/findings/<site id>/<signature>.json` (`import-loop/finding-record/v1`)
is what the loop knows about one tracked finding. Every site has the same
record, and `finding-record.mjs` is its only writer and reader:

| Field | Holds |
|---|---|
| `finding` | the finding as last measured: every route, width and its evidence |
| `issues` | every issue the finding was filed, tracked or rerouted on |
| `tracked`, `issue_text` | the issue it is on now, and the id of that issue's full text |
| `texts` | full texts by id: issue bodies with the reduced page and repro, reroutes, Cook summaries |

What is posted comes from it. A public demo's text is posted whole. For any
other site the loop posts only facts it computed (`findingFacts`: stage, check,
cells per width, measured numbers and limits), the signature and the site id,
and of a Cook's summary the decision and its target. The warnings on a confirmed
pull request name each blocker by its check, without its subject. A target the loop does not
know is left out. Such a text ends with
`<!-- import-loop:kept <site id>/<signature> <text id> -->`.

Whatever reads an issue or comment back (the saved reduced page and its repro,
the Cook history, the comments in prompts) first replaces a marked text with
the kept one (`keptText`). A text without a marker, or whose record is gone, is
read as posted, so issues filed before records existed work as before. A public
demo's pass always reads texts as posted.

Each Cook gets its finding's record as the provider evidence `finding`, and one
`finding-<signature>` for each further finding it repairs. Prompts say that
tests use invented content with the page's structure, never its text or images,
and for a site that is no public demo that nothing the Cook publishes may quote
the page. The loop does not check a Cook's pull request for page content.

Scoring removes a record when it was not written for `runs_max_age_days` and
every issue in `issues` is closed. An issue it cannot read counts as open.

### The `confirm` step: `confirm.mjs`

Confirm runs from triage's staged `gate-tools` copy. A tools-lane head that
triage did not already check at that head has its own change put on the commit of
`triage.json` `tools_base`; a `triage.json` without `tools_base` leaves the head
unconfirmed instead of refuting it. `confirm.json` `progress` is triage's
`progress`, copied from the pass's evaluation (`--before`, the previous
`-pN-eval`): on a pass with no previous evaluation every blocker is listed as
regressed from `before: 0`.

With `--merge 1`, confirm batches confirmed PRs still at the checked head
through `homeboy agent-task ship`. Each `--child`
binds the PR URL to its publishing Cook ID from Homeboy's Cook history. A PR
without a recorded publication is not handed off. Refuted or unconfirmed PRs
never enter the batch. The command receives the workflow's notification
transport and route when configured.

Homeboy handles bounded base updates, retries for proven flakes, and repair
requests to the original Cook for conflicts or non-flaky failures. It merges
only the exact head whose GitHub status rollup is green, including the
required `import-loop/corpus` status. After a base update or Cook repair,
landing requires green CI on the new SHA (including the full import-loop
suite in CI for loop changes) and that SHA's own corpus status. Confirm posts
its frozen replay verdict as `import-loop/corpus` for transformer and importer
heads. It leaves capture-client statuses to the `corpus-pr` cadence, which
also covers new SHAs after a base update or repair. Ship waits if the required
status is missing. Its wait is bounded at 50 minutes, or 105 minutes for a batch
with a capture-client head to allow for the cadence and queued measurements.
While `homeboy agent-task ship` runs, confirm records each landing it waits on
(repository, PR URL, head SHA) as a file under `<runs>/landings/` and removes
it when ship returns; `corpus-pr.mjs` gives those heads priority over other
pull requests. A record whose confirm has exited, or older than two hours,
is ignored. No human approval is part of the contract: the loop runs
unsupervised. The next pass re-measures the finding as usual.

`confirm.json` records `landing` outcomes for confirmed PRs when landing is
enabled: `merged`, `waiting` (with a reason), `repair_requested`, or `blocked`.
For submitted children it retains Homeboy's events and terminal operator
reason when returned, even when only some children merge. `merged` still
contains only merged `owner/repo#number` entries for scoring and supervision.

### Run the loop

Give it a URL or a folder of uploaded HTML, CSS and JavaScript:

```sh
LOOP_COOK_MODEL=<model route> lab/import-loop/run.sh https://example.com/
LOOP_COOK_MODEL=<model route> lab/import-loop/run.sh ./uploaded-demo
```

The folder should have an `index.html` at its root and contain regular files and directories (no symlinks). At launch, the loop takes a byte-for-byte snapshot under `<runs>/uploads/`; the caller can then move or remove the folder. To measure edits, launch again from the edited folder. With no slug, the initial contents determine the public `site-…` id, and the runs directory remembers that id for subsequent launches from the same folder. Pass the same private slug as the second argument on each launch to link revisions across different machines or folder paths. For uploads this is an identity key, not a published run name: the run uses the public id instead.

On capture, the loop serves only that snapshot on an ephemeral `127.0.0.1` port and passes only that origin to DLA as `--trusted-origin`. The loopback URL is capture evidence, not the site's identity. The kept capture is keyed by site and file-content revision; unchanged bytes reuse it regardless of capture age, and changed bytes get a new reference. The original files travel alongside the reference, not inside its captured website tree. The normal import, acceptance, confirmation and corpus replay all feed those original files to SSI. Client candidates and the released client can take a fresh reference from the same saved files without reaching the caller's folder. Uploads can join the private corpus with the same `corpus.mjs add --corpus … --pass …` command as private URL sites.

For URLs, `run.sh` derives the default slug from the host and path. It keeps runs in
`$LOOP_RUNS_DIR` (default `~/loop-runs`), and keeps its own Blocks Engine
clone at `<runs>/clones/blocks-engine`, fetching `trunk` into it each pass.
This measures merged engine fixes without waiting for a Blocks Engine or SSI
release. To reproduce against a fixed engine revision, set
`LOOP_BLOCKS_ENGINE_SHA` to its full commit SHA (`blocks_engine_sha` in the
workflow). The pass records the selected SHA and uses that same transformer for
triage and candidate comparisons. SSI and capture-client code still come from
published releases; the loop does not poll for releases containing particular fixes.
For URL sites, reusing a slug continues that site's captures and issues; pass a second
argument for a fresh run. `LOOP_COOK_PLACEMENT` overrides the workflow
default (`auto`), and any further arguments,
such as `--notification-transport` and `--notification-route`, go to
`homeboy workflow run`.

Each pass first pins the tools at the current commit of `$LOOP_TOOLS_REF`
(default `origin/main`) in the checkout it was started from (`tools.sh`), so a
merged change to the loop's scripts reaches every running chain on its next
pass. Set `LOOP_TOOLS_REF` to a commit to hold a run on fixed tools.

A pass runs one version of `loop.json` and its tools. `run.sh` starts each chain
on its own copy, `<runs>/<slug>-loop.json` (a launch with the same slug replaces
it; retention keeps it), and Homeboy reads that file again for every next pass.
When `loop.json` on the ref no longer has the content the pass runs, the `tools`
step pins the newest commit on the ref that still has it, and replaces the copy
with the ref's, so the next pass runs the new definition with matching tools.
Homeboy ends a chain whose next definition declares another environment, a
program or a required input the chain lacks, or its first Homeboy step. Such a
change, or an unreadable `loop.json`, keeps both the copy and the matching tools
until a new launch. The step's output reports either case as `definition`
(`commit`, `next_pass`, `reason`). To resume a chain, use
`run.sh <site> <slug> --resume-from <instance>`: running the copy directly can
reuse the resumed pass's older tools with a newer definition.

The capture client is the
latest release of `compare-client.json`'s repository, resolved each pass; when
a newer one is released or its arguments change, the next pass captures the
site again, and evaluate, triage and every gate compare with the client the
capture was taken with.

The loop retries Git clones, fetches and remote ref lookups on transport
errors, with up to three attempts and waits of one and two seconds by default.
Missing refs and authentication errors fail immediately. If retries are
exhausted, Git's last error is reported. For local tests,
`IMPORT_LOOP_GIT_RETRY_DELAY=0` disables the waits.

A pass runs one Cook and one confirm per tracked blocker, each with retries, so
its step budget (`max_step_runs`, 400) only guards against a runaway pass; the
36-hour deadline bounds a stuck one.

`homeboy runs show <instance>` reports progress. Pass output lands in
`<runs>/<slug>-p<N>-{eval,triage,confirm}/`.

#### Keep chains going (supervisor)

A chain stops when triage has nothing left to cook, when a pass is idle
(nothing to Cook, judge or land), after `stop_unchanged` passes without
progress, or when a pass fails. `supervise.json` is a Homeboy
cadence that restarts it when that is worth doing. Every 15 minutes, while no
import-loop chain runs, `supervise.mjs` takes each listed site's latest chain
(`<site>-s<N>`), in order, and does one thing:

- relaunches it as `<site>-s<N+1>` when something its last pass depended on
  changed since that pass scored: one of its triage issues closed or got
  guidance (a trusted comment that is not one of the loop's own notes, or a
  trusted merged loop tools pull request, merged after the pass, that links it
  by the tools-fix rule (it closes the issue, or closes a tools issue rerouted
  from it): change `tools fix <PR> links <issue>`), the loop's
  tools changed on `origin/main`, or the capture client was released. Two
  triggers follow the stop's own evidence. A Homeboy upgrade (its binary is
  newer than the pass) counts only when the last pass ended in Homeboy
  mechanics failures: a Cook the scoreboard classed `mechanics`, or a failed
  step. The trunk or release of a repository that owns one of its blockers
  (the triage item's `repo`) moving past the pass's base (Blocks Engine's
  trunk past `trunk`, a new importer release at another commit than the
  importer base) counts only when the chain stopped on `stop_unchanged` or
  idle (`triage.json` `continue` or `idle`). An idle chain also resumes when a
  pull request head it skipped moved or closed (`stopChanges` in
  `supervise.mjs`);
- relaunches it, halted or not, when its last pass is unmeasured (blocker
  count unknown) and one of that pass's unmeasured (tools-lane) findings has
  an open loop-published fix that no pass refuted at its current head. Nothing
  else would merge that fix while the chain is stopped, so the new pass's
  triage confirms it and lands it through `confirm.mjs` and
  `homeboy agent-task ship`, the same landing path as every fix. This happens
  once per fix head; without such a fix the chain stays stopped;
- waits on the issue a deterministic import failure was routed to, whose fix the pass Cooks (the last
  scoreboard line's `import_failed`). It relaunches only when that issue closes
  or gets guidance, a merged loop tools fix links it, the capture client is
  released, or the importer is released. An unrelated loop tools change or a
  Homeboy upgrade can't fix the crash, so neither relaunches the site or lifts
  its halt;
- holds a chain when the failed step's attempts all report the same error at
  the same stack location inside that pass's tools snapshot (`loops/<sha>/lab/`).
  The supervisor uses Homeboy's `runs show` record and, if needed, the attempts'
  recorded stderr. It reports the crash once and relaunches with a new slug
  only when the loop tools on `origin/main` differ from the failed pass's pin;
  guidance, releases, and Homeboy upgrades do not release this hold;
- retries once for other failed or budget-exhausted passes, including a
  relaunch that stopped before its first score. The retry is keyed by the
  chain's slug, so a chain whose retried relaunch also fails (a new instance
  of the same slug) is reported, not relaunched again. A pass that ended `cancelled`
  was stopped on purpose and is never retried, scored or not: the chain is
  held as stopped and reported once. A chain cancelled before its first score
  still relaunches the site, with a new slug, once something it depends on
  changes after the cancelled instance finished: the same tracked issues,
  guidance, loop tools, capture client and Homeboy changes as a scored chain,
  measured from that instance's finish time (the issues come from the site's
  latest scored chain). The launch message names the cancelled chain and the
  changes. A halt still holds unless the change is guidance or a loop tools
  change;
- drops a relaunch it is still waiting on (pending: launched, not yet scored)
  once a newer chain for the site exists: a scored chain with a higher
  `-s<N>`, or a newer launch in `<runs>/interventions.jsonl`, by a human or
  by the supervisor. It clears that pending memory, reports nothing about the
  superseded chain and follows the newer one: a running newer launch is waited
  on, an unscored one that stopped becomes the pending chain (subject to the
  same hold and retry rules), and a scored one is handled as the site's latest
  chain. A superseded relaunch settles no strike;
- otherwise reports once why the chain stopped, and once when a site is solved.

A site whose last two relaunches did not reduce its blockers or occurrences is
halted and reported; guidance on one of its issues lifts the halt, measured or
not. A merged loop tools fix that links one of its triage issues counts as
guidance, by the same match triage uses to lift that issue's exception
(`toolsPulls` and `toolsFixNotes` in `lib.mjs`), once `origin/main` contains
its merge commit, so the next pass measures with the fix and can lift it.
An unrelated loop tools change or an open fix as above lifts the halt only while its last pass is unmeasured. State lives
in `<runs>/.supervisor.json`. Every report ends with the scoreboards' cost,
for the site and for all listed sites: cumulative CPU and Cook hours, blockers
removed, cost per removed blocker and Cook hours per merged fix. Each ratio
counts outcomes only in passes that report its cost. The note gives both the
number of covered passes and the number of outcomes in those passes; a ratio
with no covered outcomes is shown as `unknown`. Reports go through
`report.json`, whose step output carries a `notify` message that Homeboy
delivers once to the given notification route, one message per decision:

```sh
homeboy workflow run lab/import-loop/supervise.json \
  --input sites=base44-imb,lovable-apex --input runs_dir=<runs> \
  --input tools_repo=<checkout> \
  --input notification_transport=discord.run-completion --input notification_route=<route> \
  --notification-transport discord.run-completion --notification-route <route>
```

The two inputs route the supervisor's own decisions. The two flags route
Homeboy's message when the cadence starts failing and when it recovers; without
them a failing cadence is silent. Running the command again updates the
registered cadence.

The `sites` input accepts names from `sites.json` and slug bases of chains
started from a URL. For a chain started with `ops/launch.sh <url> <base>-s1`,
list `<base>`; if it is not in `sites.json`, the supervisor uses the `url`
input recorded by that chain's latest workflow instance.

The supervisor relaunches through `ops/launch.sh --by supervisor <name-or-url> <slug>`
(a `launcher` input replaces the program), which records every relaunch in
`<runs>/interventions.jsonl` as the supervisor's own. `homeboy workflow cancel import-loop-supervisor`
stops the supervisor.

### Frozen-capture corpus

Keep `<corpus>/<site>/capture/` (its `capture-receipt.json` names the client
that made it, and frozen reference evidence) for names in `sites.json`. Other
sites join under their public id ([below](#sites-the-loop-has-worked-on)). A
capture made before DLA v0.42.0 names no client: replay reports it
`unmeasured` with `capture_producer_missing` until it is captured again (its
receipt is part of the frozen reference's digest, so it cannot be amended).
While no corpus site can be measured, no baseline records and each eligible
pull request's `import-loop/corpus` status is `error`: `corpus-pr.mjs` announces
that once per baseline through its step's `notify` output. From the worktree
root:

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
If the candidate's `composer.json` or `composer.lock` differs from the release's,
replay replaces `vendor/` with the candidate's locked runtime dependencies
(`composer install --no-dev`); otherwise it keeps the release's `vendor/`.
In both cases, the chosen Blocks Engine transformer replaces the bundled copy after that step.
The release zip comes from `--ssi-zip <zip>` or `SSI_ZIP` when given, so a gate
needs no `gh` auth; otherwise `ssi-release.sh` downloads the newest uploaded
release, as the import step does. Every loop call to GitHub, including that
release download, goes through `lab/import-loop/gh.mjs` (`lib.mjs`'s `gh`, or
`node gh.mjs <gh args>` from a shell step): HTTP 5xx, 429 or a secondary rate
limit, a connection reset, a TLS handshake timeout or an `i/o timeout` retries
up to five attempts with exponential backoff and then fails with the last error;
any other error (a 404, an authentication failure) fails at once. The recorded release tag is read from the zip's
plugin header. Each site is a Studio site (`gates/reimport.sh`, through
`studio.sh`), dropped after it is measured unless `--out` keeps it. Before
starting workers, replay installs the exact package spec from the capture
receipt into a run-local prefix. Sites and repeats share that install; a
mixed-version corpus gets one prefix per distinct spec. Replay may also fetch
WordPress on Studio's first site and locked Composer packages when rebuilding
`vendor/`. A standalone evaluate run similarly shares one client install
between deferred reference freezing and compare.
Record writes each site's `expected.json` (or `<site>.json` under `--baseline`),
including the transformer SHA, SSI release, the WordPress version it was
measured on (`wordpress`), client package, the capture's identity (`capture`:
the SHA-256 of its `capture-receipt.json`) and per-state scores; a `--baseline`
directory also records that version in its `VERSION` file
(`wordpress=<version>`). Replay refuses a baseline recorded from another capture of the site
(`stale_baseline`, unmeasured); a baseline without `capture` is matched by its
client package. A baseline measured on another WordPress version than the run's
is a rebaseline, not a regression or an improvement: replay compares nothing
with it, records the site under `rebaseline` (`{baseline, measured}`) and lists
it as unmeasured (`rebaseline: … record it again`); the result names the
sites under `rebaseline`. A baseline recorded before baselines named their
WordPress version is not compared on it. Replay uses the capture's own client
package and the loop's compare/report contract, in parallel (default half the
available CPUs). Each worker stops its own server in `finally`. Original captures
are never modified; `no-box-tree` imports a working copy with every directory
named `box-tree` removed, and compares against the full capture, so the frozen
reference is still proven. Logs and artifacts remain under `--out`; without
it, each site's scratch import is removed once measured. Add `--keep-failures`
to keep only unmeasured or regressed site directories, along with the run's
client install logs. The result reports the retained directory as `kept_path`.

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
`css.total_bytes` over routes; theme stylesheet files and inline styles,
except those that a plugin or WordPress core supplies, as `theme_css_weight`
counts them). Record stores them in each baseline beside
`cells`; replay reports the baseline's as `baseline_metrics`. A failure to
measure them is `metrics_error`, never a lost cell verdict. Performance
metrics sit beside them: `page.max_route_bytes` and `page.max_route_requests`
(the heaviest route, as `page_weight` measures it) and `import.ms_per_page`
(the import's phase wall time over its pages, reported but not gated).
`import.cpu_ms_per_page` sums the PHP CPU time of all page compiles and
composition and divides it by the page count; it is reported but not gated
either, since both times depend on the machine's load.
`import.instructions_per_page` is the speed the corpus gates: the user-space
instructions of the import command's PHP and every PHP process it starts, over
its pages. `reimport.sh` runs the import through `studio.sh count`, which starts
PHP as Studio does under `perf stat -e instructions:u` and writes the count and
the PHP build to `<site>/.studio-import/instructions.json`; site creation, Node
and serving are not counted. `--repeat N` takes separate medians for each.
Replay lists `page_bytes_max_route`, `page_requests_max_route` and
`import_instructions_per_page` among a site's `regressions` when the head
worsens them past their noise floor (`METRIC_NOISE` in `corpus-metrics.mjs`; 2%
for instructions). A regressed instruction count is rechecked once per side, the
head against its own base, as described under Corpus no-regression checks.

Counting needs Linux `perf` and `kernel.perf_event_paranoid` at 2 or lower
(`sysctl kernel.perf_event_paranoid=2`). Where it is unavailable (macOS, or a
kernel that refuses) the import still runs, and the speed comparison is
unmeasured with that reason, never passed and never judged on CPU time. A
baseline counted with another PHP build, or without a count, is a rebaseline as
one from another WordPress version is.
The `measure` mode
replays without recording or comparing. `--repeat N` (record and measure)
replays each site N times: a cell passes only when every replay passes it, and
measured cells the replays disagree on count as `flaky_cells`.

#### Sites the loop has worked on

Any site the loop has evaluated can join the corpus from its frozen capture:

```sh
node lab/import-loop/corpus.mjs add --corpus /data/corpus --pass /data/loop-runs/example-p3
# To choose the pages explicitly, append: --routes /,/about/
```

The site keeps its public id ([Naming the site in public](#naming-the-site-in-public)).
`add` copies the capture the pass measured to `<corpus>/<id>/capture/` and
writes `<corpus>/<id>/site.json` with the site's URL, the names its import uses
and the routes to compare. Keep this directory outside the repository, on the
corpus machine. Use a pass in the runs directory that holds the `site-id-secret`.

Visual comparison, page weight and route CSS use only the listed routes. The
tools gate scopes its per-page checks to the same routes. When the selection
includes the URL capture's entry page, replay imports only the compared pages,
keeping the assets and shared parts. Links to omitted pages point back to their
original URLs. Comparison still reads the full, unchanged frozen capture.
A selection without the entry page still imports the full site so its routes do
not move. Folder uploads still import the original upload snapshot. By default
`add` selects at most six pages to keep pull request checks
fast. It starts with the front page if measured, then picks one
measured page per remaining layout from the capture's `template-groups.json`,
largest layouts first and ties in the capture's order. Without layout
information it picks just one measured page. A selected route must have been
measured by the pass at every width. `layouts_uncovered` in the default output
counts layouts left out because none of their pages was measured at every width
or because the six-page limit was reached. Explicit `--routes` has no page
limit. Adding a site again replaces its capture and
routes, and its baselines are then recorded again. `add` refuses a pass whose
capture has been replaced since, and a site in `sites.json`.

A solved site joins by itself: when a pass ends without blockers, `score.mjs`
adds it to the pass's corpus (`LOOP_CORPUS`), unless it is there already. A
failure to join is logged and never fails the pass. An unsolved site can be added
by hand: a head is compared with trunk, so its existing defects are no
regressions.

`record`, `replay`, `recapture`, confirm, `corpus-pr.mjs` and the tools gate
take these sites wherever they take one from `sites.json`: all of them by
default, or by id in `--sites` and `LOOP_CORPUS_SITES`. Each adds an import and
three cells per route to every head's check, so set the list when the corpus
outgrows the time budget. The next check of a trunk that is already recorded
records only the site that joined.

Reports name the site by its id and its routes by their place in `site.json`
(`page-2@390` is the second route at 390 pixels). Statuses, comments and
summaries do not include the site's URL, host or name.
Look the page up in `site.json` on the corpus machine. Baselines and kept replay
directories stay on that machine and hold the real routes.

#### Recapture

When a capture client release adds evidence the transformer consumes, the
frozen captures must be refreshed, or the corpus keeps measuring the old path:

```sh
node lab/import-loop/corpus.mjs recapture --corpus /data/corpus --sites agency,bolt-lumen --blocks-engine /src/blocks-engine --ssi-zip /tmp/static-site-importer.zip
```

Recapture captures each site again with the latest released capture client and
the same arguments as the import step's first pass: both go through
`capture.sh` (`compare-client.json` `capture_args`, resuming missing routes).
Sites are captured one at a time. A site whose capture receipt already names
that client package and `capture_options` is reported `current` and left alone.
Otherwise the site's previous directory is kept beside it as
`<site>.pre-<old client version>`, and `record` records its baseline with the
given `--blocks-engine` (use a trunk checkout), SSI release (`--ssi-zip`, or
the newest release), `--importer-source` and `--repeat` when given. The
baseline goes under `--baseline` when given, otherwise under that trunk and
release's corpus baseline, `<corpus>/.baselines/<trunk sha>-<release>/<site>.json`,
the one the corpus check replays against; `before` is that baseline's score
when it exists. Baselines of other trunks still name the previous capture:
the next corpus check that uses one records the site again (see Corpus
no-regression checks). A replaced capture also stops counting toward any
pull request refusal that names its old identity. If the new capture fails or
`record` cannot measure all of it, the site keeps its previous capture and
baseline and is reported `failed` with the reason. Stdout is one JSON document:
the `client_package` used and, per site, `status` (`recaptured`, `current` or `failed`),
`old_client` and `new_client` versions, and the baseline scores `before` and
`after` (`cells`, `measured`, `passed`). Any failed site exits 1. `--out`
keeps each site's capture log and record artifacts. A later `replay` measures
the new capture with its own client, the one its receipt names. Each run
reports its `baseline` directory per site.

#### Tools self-repair

A check that cannot measure records its reason as a finding with `measured: false`,
`owner_repo: static-site-importer` and `owner_path: lab/import-loop`. Triage
routes these findings to local tools Cooks scoped to `lab/import-loop/`, with
no product design rounds or accepted exceptions. Product Cooks run beside them,
except for a finding whose own check could not measure its cells. The loop still
stops after unchanged passes, but confirmed tools heads, merges and newly
measured findings count as progress. A check that does not apply emits no finding; it records
`{ check, status: "not_applicable", reason: { pages: 1 } }` (or another
structural fact with its value). An empty authoring-parity result earns that
record only when WordPress confirms the sole published page is its static front
page. A result whose rows are all WooCommerce-assigned pages (`status:
"not_applicable"`) records `{ woocommerce_pages: <count> }`. Failing clusters report
one finding per content kind (`page`, `post`, `taxonomy:post_tag`), with one
occurrence per cluster and the cluster's template in the evidence. An imported
entry without content has no content column, so a new entry is compared with the
siblings that have one. When none does, the other landmarks are still compared,
the row lists `not_measured`, and the check's coverage lists the cluster under
`not_judged` with the reason. The new entry's own text is then judged alone: text
that reaches both page edges is `textEdgeToEdge`. When every imported page has a
text column of its own, no column is expected of a new page either; it only has
to be [usable](../contracts/acceptance-handoff-v1.md#authoring-parity). Content the source shows and
the import lost is `visual_parity`'s `text_content`. The editor's text
probes (`editor_canvas_parity`, `editor_real_controls`, `editor_saved_text`)
do not apply to a WooCommerce-assigned page with no paragraph or heading of its
own outside `woocommerce/*` blocks. The probes that edit text
(`editor_real_controls`, `editor_saved_text`) also do not apply to a page whose
saved content holds no text at all once block comments and tags are removed,
such as an image gallery under a header template part; text kept in any block
keeps them measuring. `findings.json` lists such pages in
`editor_not_applicable` (`route`, `checks`, and `reason: { woocommerce_page: <role> }`
or `reason: { content_text_characters: 0 }`), not in `coverage`, because the checks are still measured on the other pages. A
page whose editor checks throw is one `measured: false` `editor` finding on its
route; the other pages keep their measurements. A reason must be
a non-empty object of booleans, finite numbers or strings; a string reason is
never earned. An applicable check with no findings can record `status: "measured"`.

A page that lists posts as static cards is measured without the text it quotes
from the posts it links to, so a card's column is never expected of a new page.
Text of its own that wraps still counts.

A check that throws while measuring gets one isolated retry after the other checks finish.
Only the final attempt determines the findings and coverage. Retried findings carry both
`attempts`, and `check_attempts` in `findings.json` and the scoreboard keeps the history
by check even when the retry leaves no finding. Browser installation failures still stop
measurement. The authoring probe buffers PHP output so a warning can be reported as
JSON evidence without invalidating the response.

A Playwright timeout opening the editor or waiting for it to be ready repeats the whole
page check once, after all other pages have finished, alone in a fresh tab over the
original saved content. The 120-second timeout is unchanged. A successful repeat supplies
the page result without a finding for the load timeout; a failed repeat reports one
`measured: false` editor finding marked as tried twice. Other load errors are reported
at once. A probe that times out on the initial page check also gets one isolated repeat
over the original content. Only the second probe result counts, and any finding says it
was tried twice; a repeat that cannot reach the probe is `measured: false`. A probe that
reads a wrong result is reported at once.

Cook's repro gate and the confirm step run `gates/tools.mjs` on the pass's
existing served import. The repro gate must fail on the unchanged base, where
the target is still unmeasured or its measurement is unchanged, and pass on
the candidate. Cook's gate first runs Static Site Importer's
`contracts` (Test Inventory; see [Find the owning repository](#4-find-the-owning-repository))
on the candidate. Target measurement uses the same isolated retry as evaluation.
They do not re-import the site under repair.

No gate measures again what another gate already measured
(`lab/import-loop/evaluation-cache.mjs`). Everything is keyed by content (tools
files, transformer, importer release, captures, WordPress version), so a Cook's
candidate and its published head match although their commits differ:

- For a measured target, an unchanged Cook base whose tools match the pass's
  pinned tools fails from the pass's findings alone: `measured target is unchanged`.
  An unchanged base with different tools still evaluates, as does an unmeasured
  target. Repro runs share those evaluations when they need the same work and
  always skip the corpus.
- A passing verdict is kept in the pass's evaluation directory (`tools-gate/`).
  Confirm returns it for a head with the same tools files and inputs, and
  measures any other head.
- The base tools' first evaluation of a corpus site is kept in
  `<corpus>/.tools-base/`, shared by Cook gates, confirm and `corpus-pr.mjs`,
  and removed after a week. If the first comparison finds a difference, both
  sides run again on the current gate's import so differences between imports
  can be classified as flaky. The second base evaluation is not cached.

The site evaluation of an unmeasured target runs only what its verdict reads:
the target's check, on the cells where the pass could not measure that check
(`toolsSiteScope`, passed to `checkImport` as `check-scope`). A finding with no
route is site-wide, so its check runs on the whole site. When a measured target
needs re-evaluation, every check runs because all other findings must stay the
same. The corpus replay also runs every check. The scope is part of the cache
keys, so a scoped result never stands in for a full one or for another target's
scope.

Fresh evaluations of one pass, including acceptance confirmations on its site,
take turns on its lock. Their one-hour limit starts when an evaluation gets
the lock, not while it waits. Saved evaluations are read without the lock;
a gate that had to queue checks again before measuring.

The gates also
replay each selected frozen capture once through the pinned transformer and
importer, then evaluate the same served corpus import with base and candidate
tools. An unmeasured target must become measured or structurally inapplicable.
A measured target (a Cook rerouted it to the tools because the check
measures it wrongly) must change or disappear on the re-evaluation of the pass:
fewer occurrences, less excess, or gone. Every other finding and coverage entry
on the pass must stay as the corpus comparison below reads it, so only the
target's signature can change among existing measured findings. The corpus
replay applies the same rule on every corpus site (`measuredTargetDifferences`, shared by both): when
the site check ran a measured target, a finding with its signature that is
removed, or has fewer occurrences or less excess than the base evaluation's, is
not a difference (a corpus-only gate given a target applies it the same way, below). The target growing, or turning unmeasured, still is. Gates
without a measured target compare the corpus as below. The tools Cook prompt for a measured
target states that contract: show the check is wrong and fix the measurement,
not the import. Existing measured corpus findings must stay identical apart
from the target exception. A new finding is allowed where the base had a
measurement gap, or when its measurement (`measurement` or, if absent,
`check`) appears in neither base findings nor base coverage of any status.
The tools gate lists measured findings from previously unknown measurements as
`newly_measured` in its verdict. New gap findings still fail, including for
previously unknown measurements, and measured coverage cannot be lost.
A candidate cannot replace a base measurement with not-applicable coverage; it may replace a base not-applicable entry whose
reason is not structural (a legacy string) with a structural one for the same
check. If the first comparison finds a difference, each side is evaluated again
(`classifyToolsDifferences`): a difference counts only when it holds for both
candidate runs against both base runs. One
that every self-comparison on both sides reports (each side against its own
second run) is pre-existing on trunk; one that flips between runs is flaky.
Neither fails a head, and corpus-pr lists both in the status. The site check
for a measured target takes the same second sample: when the target changed
alongside other differences, the gate compares the pass's original findings and
one shared pinned-base evaluation against two fresh candidate evaluations
(`recheckToolsSite`). The first gate that needs the pinned-base sample measures
and saves it beside the repro evaluations in `tools-gate/`; later gates on the
same pass reuse it when the pinned tools match.
A non-target difference that flips between base runs, or that the candidate's
rerun drops, is reported as `flaky` on the site verdict and does not fail it;
one the candidate repeats while the base stays steady still fails. Both halves of the tools gate and the
corpus no-regression check below apply one flake rule (`splitFlaky` in
`lab/import-loop/flake.mjs`): a difference that flips between runs, or that
trunk or the base shows too, is not a regression. Tools Cooks require a configured corpus and run
on the machine that holds the pass and serves it.

The loop's tools are every file its measurement runs, declared once as the
importer's `tools.paths` in `lab/import-loop/repos.json`: `lab/import-loop` and
`lib` (`authoring-parity.mjs` loads `lib/authoring-parity-runtime.php` into the
measured site). They stay disjoint from the importer's `candidate.paths`. Every
consumer reads that one list (`lab/import-loop/tools-paths.mjs`):

- tools-head classification (`toolsHeadRefusal` in `gates/tools.mjs`, used by
  `corpus-pr.mjs` and the confirm step): a head is a tools head when it changes
  (or renames from) a tools path and no importer candidate path; other files,
  such as docs and tests, ride along;
- the tools gate overlay: the candidate's tools paths replace the trusted
  tree's, so a `lib/`-only head is measured with its `lib/` applied;
- triage's merged tools pull requests (`toolsPulls`), which lift exceptions;
- the supervisor's "loop tools changed" trigger.

Tools Cooks still land in `lab/import-loop` (`TOOLS_LANE.path`), and their
worktree gate accepts changes under any tools path. The gate's scope check
(`verifyToolsScope`) reads only the candidate's own changes: the files that
differ from the commit the Cook worktree started from (the newest of its
merge-bases with the pinned tools and the upstream branch), plus untracked
files. Upstream commits that landed after the pass pinned its tools are in the
Cook base and never count. The measurement still compares against the pinned
tools.

Tools-only importer PRs use the corpus half of this gate for
`import-loop/corpus`, even though they change no importer paths. A tools head
that repairs a measured target passes that target to the corpus half:
`corpus-pr.mjs` reads the `Loop signature` lines of the issues the pull request
closes or, when those name none, links in its body (an issue URL on its
repository, or `#N`), only from issues a trusted account wrote
(`toolsTargetSignatures` in `lib.mjs`, the same trust rule as `toolsPulls`).
`toolsGate` gets every signature the issue names as a corpus target without
`findings`, and the replay applies `measuredTargetDifferences` for each on
every corpus site: the target
removed, or with fewer occurrences or less excess, is not a difference; the
target growing or turning unmeasured, and any other difference, still are. A
tools head with no target, or whose issues name different ones, compares the
corpus as below.

#### Corpus no-regression checks

For product changes both consumers use `corpus-check.mjs`. Each records
one baseline per Blocks Engine trunk and importer release under
`<corpus>/.baselines/`, and replays a candidate head against it. Before
replaying, it records again any site whose baseline names another capture
than the corpus holds (a recapture since it was recorded), other routes, or another
WordPress version than the pass's (a rebaseline). A site that cannot
be recorded again loses its stale baseline and is listed in `.recorded.json`
`unmeasured` with the reason; re-recorded sites are listed under `rerecorded`,
and rebaselined ones also under `rebaselined` beside the `wordpress` version.
A site listed there because the recording's own setup failed (the capture client
or its browser could not be installed, or the run died before reporting the site)
is recorded again on the next run, and so is a site added to the corpus since;
one listed for any other reason is not.
Sites without a baseline are not replayed, and a `success` or `failure` status names them:
`no regression on 1 of 4 corpus sites; not measured: bizcasual, bolt-lumen, sdnunca`
(`+N more` when the names do not fit GitHub's 140 characters).
A head replay that still meets a baseline on another version gets an `error`
status naming the rebaseline, never a regression. A head
replay that finds baselines counted with another PHP build, or with no
instruction count, has them recorded again the same way and replays those sites
once more. A regressed site is replayed a second time, and so is the head's own
base (`recheckRegressions`): trunk's transformer, with the importer sources an
importer head's own change was put on. A cell counts only when both head replays
fail it and the base's replay does not; a regressed instruction count only when
the head's second count is worse than the base's by more than the noise floor. A cell both head replays and the base's
replay report is pre-existing on trunk; one the head's second replay drops is
flaky (the same `splitFlaky` rule as the tools gate). Neither fails a head; the status counts them, for example
`no regression on 4 corpus sites (1 flaky: agency; 2 pre-existing on trunk: sdnunca)`.

- **The loop's confirm step** (`LOOP_CORPUS`, `LOOP_CORPUS_SITES` in `run.sh`)
  refutes its own fix when it regresses another site. It records the regressed
  cells and each regressed site's measured capture identity on the pull request.
  Triage drops sites whose capture identity has changed and lists only the
  remaining sites for rework. If none remain, the same head can go back to
  confirm. Sites with no recorded identity or no readable capture still count,
  as do all sites when triage has no corpus directory. The tools gate needs
  the corpus too: a pass without `LOOP_CORPUS` queues no tools-lane
  Cook and records the item as uncooked (`tools lane needs LOOP_CORPUS`).
- **Open same-repository pull requests from allowlisted authors** in Blocks
  Engine, the importer and the capture client get the commit status
  `import-loop/corpus` from `corpus-pr.mjs`. Forks and other authors are not
  replayed or given a status. Run it on the corpus machine on the
  `corpus-pr.json` cadence:

```sh
IMPORT_LOOP_STUDIO= IMPORT_LOOP_STUDIO_HOME= homeboy workflow run lab/import-loop/corpus-pr.json \
  --input tools=<checkout> --input corpus=<corpus> --input runs_dir=<runs> \
  --input sites=agency,bizcasual,bolt-lumen,sdnunca \
  --notification-transport discord.run-completion --notification-route <route>
```

The notification flags route Homeboy's message when the cadence starts failing
and when it recovers. Like the loop, each run first pins the tools at `origin/main` of the `tools`
checkout (`tools.sh`), so merged tool changes apply on the next run without
updating the checkout. The cadence keeps the workflow definition it was
registered with: re-register it after the definition itself changes.
Homeboy refuses a declared environment name that is unset where the workflow
is admitted; empty selects the default Studio CLI and home (`studio.sh`).

Capture-client heads run alone in that queue. They build the exact PR head
and its merge base, capture the synthetic folders in `lab/import-loop/client-sites/`
from loopback without resuming, and import both exports with the same released
importer. They compare visual cells at 390, 768 and 1440 px and check that no
page is lost. A new visual difference must repeat on the head; a difference
already measured on the base is not a regression. Baseline captures and import
results are shared across heads at the same base, importer release, WordPress
version and fixture contents. The frozen corpus's `sites` selector does not
apply to these local fixtures. Changes outside the client package pass without
capturing.

A Blocks Engine release can request a check by posting a `pending`
`import-loop/corpus` status whose description starts with `release:`. The cadence
checks the latest 50 commits reachable from Blocks Engine trunk and takes the
newest open request, marking older ones `error` as superseded. It measures the
requested commit alone before pull requests, against the newest ancestral
`php-transformer-v*` tag, with the same importer release and WordPress version
as the PR checks. A commit with no transformer changes since that tag passes
without a replay. The request stays pending if interrupted or deferred for lack
of time; `--dry-run` does not post statuses.

By default the cadence measures both. To let releases run without waiting for a
PR batch, register the workflow twice: once as it is with
`--input measure=pull-requests`, and once from a copy of `corpus-pr.json` with
its own `id` (for example `import-corpus-releases`) and `--input measure=releases`.
The daemon keeps one registration per `id`. Each registration
needs its own `IMPORT_LOOP_STUDIO_HOME` so its Studio registry is independent;
both can use the same `runs_dir` and corpus and should use the same `wp_version`.
A release-only poll with no request exits before preparing the importer or a
baseline. For manual runs, use
`corpus-pr.mjs --measure releases` or `--measure pull-requests` with the usual args.

Each head is measured once, up to `max` per run. Heads a confirm is shipping
(`<runs>/landings/`) go first, even if they are drafts, then ready pull requests,
then drafts. Within each group, the longest-waiting head goes first. A head
waits from its commit date, or from its last unfinished attempt when that is
later. A draft marked ready moves into the ready group on the next run without
resetting its waiting time. This order does not change the required corpus status.
Transformer and importer heads replay `concurrency` at a time (default 2); each
replays its own merged tree in a separate run directory under
`<runs_dir>/corpus-pr/replay-*/`. Passed site directories are pruned. Look in
`kept_paths` in the replay step output for retained run directories containing
failed sites' `reimport.log`, `compare.log` and any npm debug logs. The shared
install's `install.log` and `npm-logs/` are under its `capture-client-*` prefix.
Replay directories are removed 2 days after their last change (see `score` above).
Tools heads run one at a time in that same queue order. Consecutive transformer
and importer heads run in parallel groups and share one corpus check, including
its baseline and base rechecks. Before each tools head or parallel group starts,
`budget_minutes` is checked against its estimated wall time. A tools head uses
recent matching Homeboy replay timings with headroom, or 20 minutes without
usable history. When the next measurement does not fit, it and the remaining
batch are reported as deferred, without posting statuses or resetting their wait.
A head whose last status is `error` (the replay could not measure it) is measured again.
A head that conflicts with its base is skipped.
Each head's structure and weight that moved against the trunk baseline follow
its cell verdict in the status (`squarespace-bedford 1-child 576→540`), and the
step output lists every site's `metrics` before and after.

### Shared import checks

`evaluate.mjs` and `gates/accept.mjs` call `checks.mjs`. Parity invokes the
installed entry point of the pinned Data Liberation release, records the
command and log, and requires evidence for every captured route at 390/768/1440.
Missing cells remain blockers; they are never inferred from a sampled pass.
The launcher prepares that release's own Playwright Chromium. Compare writes
to a working copy, not to the kept capture.

Editor checks open imported pages, inspect parsed blocks, exercise selection,
List View, saved text, and bounded Media Library replacement of every non-inert
image, and restore post content. `editor_invalid_block` covers the page's
blocks and, parsed in the same editor with `wp.blocks.parse`, the blocks of
its template and every template part it includes (`templateDocumentBlocks`),
which the owner sees in the template preview and edits in the Site Editor.
A template or part is one document however many routes show it: its
occurrence has no route and names it in `evidence.document`
(`parts/header.html`, `templates/front-page.html`) with the `routes` that
show it. Each image probe reports its own finding,
named by the image's src path or anchor, so a Replace failure names its image.
A loop (a query or product template) draws one image block once per item. The
probe acts once, on the active item's copy: the others are inert previews. The
replacement must then add copies of the picture on the front end, so a loop
that ignores the saved template is reported even when another image already
shows that picture.
`editor_opens_unsaved` fails a page that has unsaved changes as soon as it opens,
before any probe touches it. Its evidence counts the blocks that differ from the
saved content, per `block.attribute`. When only provider blocks (`jetpack/*`,
`woocommerce/*`) differ, the finding belongs to Static Site Importer.
A List View failure reports the group count, total block count, max depth, and
the deepest root-to-leaf chain with each level's className/anchor
(`list-view.mjs`), so the finding names the DOM chain to inspect in the capture.
`block_nesting_deep`, `editor_list_view` and `block_wrapper_heavy` are advisory:
folding the source's own boxes further is engine-wide work, not a per-site
defect. They become blockers again once the engine reaches their limits. They
are measured checks: each occurrence records `evidence.measure` (`{ value, limit }`), so a
fix that only lowers depth or folds some wrappers reduces `excess()` and counts
as progress before the route passes. `block_nesting_deep` measures max depth
against 10, leaving out levels a block type requires (a tab panel inside Tabs, a
product template inside its collection; a column still counts), with the plain
depth as `block_depth`, and `block_wrapper_heavy` groups per leaf against 1.1.
`editor_list_view` fails only past both depth 8 and a group share of half, so
its measure is `{ value, limit: 0 }` with value the sum of both normalized
excesses, `(depth - 8) / 8 + (share - 0.5) / 0.5`; its evidence and message
also carry `depth` and `group_share`.
Theme checks run authenticated browser REST requests and render a reversible
Global Styles restyle; static theme properties come from the scorecard. These are disposable test imports: authentication resets
the first administrator's password, as the previous editor checker did.

The editor checks have their own end-to-end smoke test,
`lab/import-loop/tests/editor-smoke.test.mjs`. It creates a Studio site with
`studio.sh`, as every loop site is made and served, and uses the bundled block
theme's shared header and footer template
parts. A known-good page (heading, paragraph, button, styled group and a Media
Library image) must produce zero `editor_*` findings. A broken page (raw HTML
text and CSS that outranks a group's padding control) must produce
`editor_real_controls`, `editor_saved_text` and `editor_block_controls`, and an
invalid heading saved into the header part must be an `editor_invalid_block`
naming `parts/header.html`. When
Gutenberg renames a control or changes a dialog, this test fails, instead of the
loop filing a false blocker against every site. It skips with the reason when
the loop's Studio CLI (`.studio-cli` or `IMPORT_LOOP_STUDIO`), its site or
Playwright Chromium is unavailable. `IMPORT_LOOP_EDITOR_SMOKE=require` turns a
skip into a failure. CI runs it when
`lab/import-loop/` changes and every day.

```sh
npx playwright install chromium
bash lab/import-loop/studio-install.sh .studio-cli
node --test lab/import-loop/tests/editor-smoke.test.mjs
```

Quality checks hold the import to what developer-built block themes do
(`quality.mjs`). A page of 25 or more blocks may have at most 1.1 groups per
content block and a nesting depth of 10, and at most 10% of the site's block
style values may be literal rather than theme presets (CSS-wide keywords such
as `inherit` count as neither, and a `settings.custom.color` tint counts as a
preset only when theme.json computes it from a palette color; the scorecard's
`design_tokens` check measures an import's share). Each threshold sits just past the maximum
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

`block_duplicated_content` catches content saved twice and hidden by device
or CSS breakpoint. It collects text runs (12 or more characters) and images
(by upload source) from each page's saved post content. At each evaluated
width it uses the comparison's frozen baseline browser identities, falling
back to a phone, tablet, or desktop browser context when none is available.
It reports a duplicate when two copies each show somewhere but never in the
same device-and-width sample. Copies that always show together are repeated
structure, not duplication.

Evidence lists each duplicate's text or source, saved count, and each copy's
block path, visible widths, and visible devices. A copy marked `device-only`
by capture (including through an ancestor) routes its duplicate to
`data-liberation-agent`; otherwise the owner is `blocks-engine`. A route with
a `source_device_documents` finding carries its signature as a cross-reference.
Keys whose saved and rendered counts disagree cannot be matched copy to copy.
The check's coverage lists them as `not_judged`, with the counts for the
affected widths and devices.

`tabs_do_not_switch` (`captured-tabs.mjs`, a blocker) clicks the source's tabs
on the imported page, because every other front-end comparison sees a page only
at rest. The expected tabs come from two places:

- each `tabs` component in `interaction-states.json` with two or more states,
  at the width it was captured at (owner `blocks-engine`);
- each ARIA tab set in the captured page (`role="tab"` with `aria-controls`
  naming panels in the document, some hidden) for which the capture recorded
  fewer states than there are panels, at 1440 pixels, or at 390 when only a
  phone shows it. The owner is `data-liberation-agent` when the capture recorded
  the set incompletely (for example `status: "unsupported"` with one state), and
  `blocks-engine` when it recorded nothing for it.

The check opens the imported page once and clicks each state's control once, the
resting state's last. The control is found by its captured label, not by class
name or block. Controls that enter with the scroll get up to two seconds to
become visible before one is called missing. Links to other pages count as the
controls only when no label has another control. A tab passes when text its panel has and the previous one lacks
appears, and most of the text only the previous panel has is hidden. Evidence
lists each failing tab's `label`, `width`, the nearest `wp-block-*` element that
holds it (`block`; for a missing control, the one that holds the tab set's other
controls), `navigates_to` when the click tried to leave the page (it is not
followed), and a `reason`: `trigger_missing`, `does_not_switch` or
`click_failed`. A page that is not served, unreadable evidence, a tab with no
label, or panels with no text to tell them apart is `measured: false`.

The check's coverage lists under `not_judged` the tabs it had nothing to compare
for, which are not findings: a component with one state and no matching visible
tab set in the captured page, and tabs that are links the source follows
(`source_tabs_are_links`, tried in the captured page that kept its scripts,
`html/`). Carousel dots, tabs that share one panel and tabs whose panel is empty
in the capture are not tab sets.

`popup_does_not_open` (`captured-popups.mjs`, a blocker owned by
`blocks-engine`) clicks each control that opened a popup or menu in the
source, at 390 pixels as an emulated phone (user agent, touch) and at 1440 as
a desktop. The expected controls and their panels come from the dialog
attributes in the captured HTML, so a popup the import lost is still expected.
The captured page, rendered at the same width, decides which controls count.
A popup opens when text (or, for a panel without text, media) its captured
panel holds becomes visible; it is then closed with Escape, or the page is
reloaded. A button that submits a form, as a store's "Add to cart" does, is
judged once the form's answer has loaded: a new visible message
(`role="alert"` or `role="status"`) there counts as the popup, and an answer that
says nothing is `popup_opens_nothing` with `submitted: true`. A failure is retried once on a fresh page. The two subjects are
`popup_opens_nothing` and `popup_opens_invisibly` (a dialog opened, or the
control says it is expanded, but none of the panel shows). Evidence lists each
control's `label`, `block` and `reason`. A control repeated across pages, such
as a header menu, is tried on three pages per width, so the routes listed are
a sample; a page gets at most 12 clicks per width. Controls the import does
not show (`not_shown`) or past the limit (`over_limit`) are listed in the
check's coverage and are not findings. A page that is not served, a click that
fails, or a panel with nothing to recognize is `measured: false`. How an open
popup looks is not judged.

`control_does_nothing` (`dead-controls.mjs`, a blocker) presses the buttons
those two checks leave: every visible, enabled `button`, `[role=button]`,
`summary` and link without a destination on the imported page, on the same two
devices. It reports a control when the press changes nothing: no navigation, new
window, dialog, download, request, clipboard write, share or print, and no
change to the document, focus or scroll position. These are not pressed or not
reported:

- a control the popups check judges, a tab, and a tab the capture recorded;
- a form's submit or reset button, which belongs to the form checks;
- a choice already made (`aria-selected`, `aria-current`, a checked radio);
- a control whose captured counterpart carries
  `data-blocks-engine-capture-inert-control`: it did nothing in the source either.

The counterpart is the captured control at the same place among those with the
same name, read from the captured page at the same width.

After scrolling the control into view, the check waits for 250 ms without
changes, with a 1.2 s limit for pages that keep moving. A running finite
viewport entrance keeps the page from settling. At the limit the check still
presses the control: it ignores learned background changes and completion of
entrance poses already in view. An entrance revealed by the press still counts.
Timers the page set before a press wait while it is judged, so a slideshow or a
poll cannot count as its effect. A script that polls with a timer for what a press
left behind therefore looks dead. During a press, the browser holds navigation
requests and answers methods other than `GET` and `HEAD` with no content. The
attempt itself counts as an effect. The page is loaded afresh after a press that
did something. Nothing happening counts when it repeats on a fresh page, also
after a control beside it did its work, because "previous" does nothing on the
first slide. A button in a small box with one number input is also pressed after
the check has moved the value one step within `min` and `max`, because "fewer"
does nothing at the minimum; without room to move, it is listed in `not_pressed`
as `at_limit` and not reported.

The subject is the control's selector: its nearest `wp-block-*`, tag, role and
whether it has `aria-expanded`. Evidence lists each control's `label` (page text,
so never in the subject), `selector`, `role`, `count` of copies on the page and
how many were `pressed` (at most two), the captured control's `aria-expanded` and
`aria-controls` (`source`), and `captured`, what the capture says it does. When
what it controls is hidden, shortened or missing on the imported page, `text` is
`out_of_reach` and `target` says which. The owner is `data-liberation-agent` when
the capture has no record of the control's behaviour (`no_record`), and
`blocks-engine` when it has one (a capture attribute, a component with several
states in `interaction-states.json`, a link, or `<details>`).

The two devices run concurrently, with separate page samples. A control repeated
across pages is pressed on three pages per width, so the routes are a sample, and
a page gets at most 20 presses per width. Coverage
counts the `pages` and presses (`pressed`), and lists controls that could not be
tried, such as those something covers (`not_pressed`), and those past the limit
(`over_limit`), which are not findings.
A page that is not served or a press that fails is `measured: false`. The time
is `timings_ms.dead_controls`.

`content_on_source_platform` (`source-platform.mjs`, owned by
`data-liberation-agent`, which decides what is copied into the portable site)
reports what an imported page still loads from the source site or from the
platform that hosts it. That content disappears when the owner closes the old
account. It reads each served page and the stylesheets the import serves:
frames, images (`srcset` and posters too), video, audio, stylesheets, scripts,
fonts and CSS `url()`. Links, connection hints and other third parties, such as
a map, a video service or a font service, are not reported. It is a blocker,
except for fonts, which are advisory because the text still shows without them.

The hosts it looks for, with their subdomains, come from:

- the source's own host;
- the platform in the capture receipt (`source.platform`): the hosts in
  `PLATFORM_HOSTS`, the one table, plus every host in the capture's
  `source-request-attribution.json` whose domain starts with the platform's id.
  The attribution lists third parties too, so it cannot name the others.

When the capture detected no platform, the table entry that holds the source's
host is used; without one, only the source's own host is checked. The check's
coverage lists the `platform` and `hosts` it used.

There is one finding per kind and domain (`frame on filesusr.com`). Each route's
occurrence has the `count` of resources (an image with several candidates counts
once) and up to ten `urls`. It needs no reference, so it also reads the derived
pages the import holds. CSS counts when a stylesheet the page links names the
file, whether or not a rule uses it. What a script loads later is not seen. A
page that is not served, or a stylesheet of the import that cannot be read, is
`measured: false`.

Owner metadata checks (`site-metadata.mjs`, stage `owner_metadata`) measure
what an owner sees first in wp-admin. One WP-CLI evaluation reads the Site
Title, Tagline, each imported page's title, slug and content, and every
attachment's upload files; there is no browser pass. Each check is a blocker
and a whole-site finding (it has no page predicate), with its expected and
actual values in the evidence:

| Check | Expected value | Subjects and owner |
|---|---|---|
| `site_title` | SSI's site title evidence order: the capture receipt's `title` ([CLI order](../guides/cli.md#import-path-the-host-contract)), then the capture's documents ([site identity](../guides/site-identity.md#site-title)). | `blogname` (`static-site-importer`); `capture_site_title` (`data-liberation-agent`) when the capture's entrypoint names no site. |
| `site_tagline` | SSI's tagline evidence order from the capture's entrypoint ([site identity](../guides/site-identity.md#branding-evidence)): a JSON-LD `slogan`, the front page title's `site <separator> tagline`, the one tagline-classed statement outside `<article>`, then the meta description. A tagline the receipt records as `preserved_owner_value` is not checked. | `blogdescription` (`static-site-importer`). |
| `page_title`, `page_slug` | For each captured route's page, the site plan's `title` and the report's planned `slug` (SSI writes both verbatim). The front page keeps the plan title only when its document has a `<title>`, else `Home`. The plan is read from the run's kept `composed-result.json` matched by plan identity; without it only an empty title is reported. | `post_title`, `post_name`, `post_missing` (`static-site-importer`); `plan_title`, `plan_slug` (`blocks-engine`) when the plan names no title or slug. |
| `media_library_image` | Every raster image (`jpg`, `jpeg`, `png`, `gif`, `webp`, `avif`) a materialized page's content renders from the site's own host is an upload file of an attachment (original, scaled or registered size). Template parts, SVG icons and CSS backgrounds stay theme-owned by SSI's contract; images on other hosts are not the site's. | `not_attachment` (`static-site-importer`), counted by image. |

When the WordPress snapshot fails, the `owner_metadata` finding sets
`measured: false` so unseen blockers cannot read as fixed.

`progress.mjs` compares block instance counts (not boolean predicate results).
Output contains `blockers.removed`, `regressed`, and `unchanged`, each with
before/after counts, and `newly_measured` for cells the previous pass never
measured. See [scoped acceptance](#8-confirm-the-fix-in-scope) for the per-Cook
proof and regression rules.
Parity findings are split by the scorer's failure class (title, link, motion,
text content, image geometry, and any others it emits), each class its own
finding, signature, and owner — title is the imported site's identity, so it is
owned by `static-site-importer` while the other import failures stay with
`blocks-engine`. A fix to one class moves its own count; a cell without measured
scores stays one unverified finding. The pixel-level classes (`pixel_region:<tag>`,
`text_position`, `page_height`) measure drift, not a named element: one upstream
defect shifts everything below it. Each route × width reports them as one
blocker, subject `first_divergence:<key>`, keyed by the earliest y where source
and copy diverge (the region's tag, or `text_position` / `page_height`).
Evidence keeps every failure (`count`, `failures`), the `first_divergence`
(`y`, `subject`, `failure`) and each class's failures under `regions`.

For measured first-divergence findings, the signature alone does not identify
an issue. Triage matches only loop-filed issues for the same site and signature
that share a failure on the same source route and width. It prefers an open
record, then the most shared failures, then the newest issue. Reuse keeps the
issue's Cook history and replaces its recorded failures with the current set,
so a finding can shrink or move over successive passes. The issue body stores
only truncated keyed digests, not the routes, widths, or failure strings in
that set. Older single-digest markers still require an exact match and are not
rewritten. Triage closes matching open duplicates with a link to the surviving
issue, except when a duplicate has an open pull request or an open reroute.
Hand-written issues are never selected or closed by this matching rule.

After compare, the installed client checks the exported page against the
frozen reference at `stage: 'capture'`, only for route × width cells with
scored visual failures. Gates and later evaluations reuse observations in the
[shared source observations directory](#shared-source-observations), keyed by
capture, installed client build, route and width. No live source is needed.

Compare scores the import's pixels against the frozen reference, and its text,
images, page height and animation against the exported page. So, within the same
profile and state, only pixel regions can repeat an export failure: a region
wholly inside an export region belongs to capture, as do all regions when the
export already fails text position or page height. Every other failure is a
difference between the export and the import, and stays with the product even
when the export fails on the same element.
Capture-owned failures are `capture_visual_parity` blockers, measured by
`visual_parity` and routed to the compare client's repository. Other failures
keep their existing signatures, so one cell can report both owners. The full
import scores still drive per-view regression checks. An unavailable capture
check is recorded as `capture_attribution_error`; without export evidence the
import failures retain their usual attribution and remain measured.

Run:

```sh
node --test lab/import-loop/tests/progress.test.mjs
node lab/import-loop/evaluate.mjs --url <source> --wp-url <import> \
  --site <wordpress> --source <kept-source-parent> --out <pass-p1-eval> \
  --wp-cli 'lab/import-loop/studio.sh wp'
node lab/import-loop/gates/accept.mjs --url <source> --capture <capture> \
  --base-findings <base-findings.json> --base-url <base> --candidate-url <candidate> \
  --base-site <wordpress> --candidate-site <wordpress> \
  --signature <finding-signature> --cells '<route/width cells JSON>' \
  --wp-cli 'lab/import-loop/studio.sh wp' --out <artifacts>
node lab/import-loop/confirm.mjs --triage <triage.json> \
  --blocks-engine <clone> --work <output>
```

`evaluate` accepts `--before <previous findings>` and automatically finds the
previous `-pN-eval` directory in the workflow's naming convention. Counts are
included in the workflow's stop-unchanged progress key.

A merged fix is confirmed live by the next pass: `evaluate` compares against
the previous pass (blockers removed, regressed, unchanged, newly measured), and triage reopens a
closed issue the loop filed whose finding still reproduces once the measured inputs contain
its merged fix (until then it is `awaiting_release`).

### Exact match: `exact-match.mjs`

The checks above accept an import that a visitor can use. `exact-match.mjs`
measures how far it still is from a 1:1 clone, for `solved`. It changes neither
`findings` nor `accepted`. Each function returns `{ remaining, unmeasured }`, with entries
`{ check, route, width, subject, evidence }` and a `reason` on the unmeasured:

- `exactVisual({ wpUrl, captureRoot, routes, importedRoutes, widths, liveUrl })`
  (`exact_visual`): the served capture against the import at 390, 768 and 1440.
  With `liveUrl`, a difference is checked on the live page before it counts.
- `openStateVisual({ …, routeForUrl, liveUrl })` (`open_state_visual`): each
  recorded control pressed on both sides, and the opened looks compared. With
  `liveUrl` the live page decides what differs from the capture. It never
  presses a submit button, or a control not known to open something.
  A look waits until the page stops fetching, since a popup can arrive in parts.
  A native `<select>` stands for a sort menu, and a photo that can be pressed for
  the magnifier on it. The browser and the shop software draw what those open,
  so only the choices, or the photo shown, are compared, not the looks.
- `editorVisual({ …, site, wpCli, width })` (`editor_visual`): the editor canvas
  against the imported front end at one width. It saves no content, but sets the
  first administrator's editor preferences.

`exact-look.mjs` reads words, media, fields and painted boxes with position and
style, and compares them. Pixels are the cross-check: a difference that paints
the same is dropped, and pixels no entry accounts for are reported. A move is
reported where it starts.

The source is loaded twice, and so is every comparison that finds something.
What does not repeat is unmeasured. Some differences of Chromium's own drawing
are allowed: one pixel of position, one level of a color channel, an eighth of
the local contrast (picture scaling), and a hundredth of the area of a picture
with the same bytes, size and fit.

A capture holds no state that a script gives the page: how far a row is scrolled,
or a control that shows only while there is more to scroll. So `exactVisual`
loads the live page wherever the import differs from the capture. A difference
whose place paints the same on the import and the live page is the capture's loss.
It is listed in `captureLosses` (`capture_losses` in `findings.json`), not in
`remaining` or `unmeasured`. The difference stays when the live page does not
load or when the import lacks something the capture shows: a page that is still
loading looks like that too. For the same reason an empty place counts only when
the words the capture has there stand elsewhere, at one place on both.

Limits: Chromium only; animations are compared at rest; an icon or picture that
is hidden behind something else in an open state is not compared; a large box of
another color hides pixel differences on top of it, but not differences in text,
media and position.

### Open limits

- Canvas parity compares the text, color and font an editor sees with the
  front end, not a screenshot (editor chrome would dominate one). It samples
  headings, paragraphs, labels, legends and figure images, and treats a
  paragraph, a label and a legend as the same element: Blocks Engine imports a
  `<label for>` as a paragraph that the editor shows as `<p>` and the front end
  publishes as `<label>`, and Jetpack shows a choice group's caption as a
  `<label>` in the editor and a `<legend>` on the front end, with the same text
  the visitor reads. An image's inherited font is not compared, because an
  image never paints it. It skips form controls inside
  a WordPress `Placeholder`, the settings form a block without visible output
  (a Jetpack hidden field) draws in the canvas.
- The editor smoke test covers each check once, on one known-good and one
  broken page, not every block control.

## Where a pass spends its time

Steps overlap, so the `cost.steps` sums do not show what a pass waited on. Each
scoreboard line records it from `homeboy runs show <instance>`:

- `pass_wall_ms`: from the pass start until it finished, or until it was scored.
- `step_times`: each step's `start_ms` and `end_ms` from the pass start. A
  fan-out step spans its items. A step that did not run has nulls.
- `critical_path`: the steps from the pass start to `score`, each launched when
  the one before it settled. `ms` runs until the next step launched, so it
  includes queueing and retries, and `share` is its part of `pass_wall_ms`. A
  fan-out step names the `item` the pass waited for.

Homeboy reports a step's finish, and a retried step's first launch, only while it
keeps the step's job
([homeboy#20970](https://github.com/Extra-Chill/homeboy/issues/20970)). Without
them `end_ms` or `start_ms` is null. The path uses the reported launches; to pick
which of several needs settled last it compares finishes, or launch plus reported
run time where a finish is missing. If that cannot decide, `critical_path` is null.

`lab/import-loop/progress.mjs --runs <runs dir> [--sites a,b] [--passes <n>] [--json]`
reports the trend per site over its last passes (default 5): wall time, capture
and import seconds per route, and the three longest critical-path steps. For a
pass scored before these fields existed, it reads Homeboy's run record.

## Loop health

`lab/import-loop/loop-health.mjs --runs <runs dir> [--since <ISO date>] [--json]`
reports what Cook effort turns into merged fixes, read from the scoreboards and
confirm records the loop already writes:

- `cook_hours_per_merged_fix` and `cooks_per_merged_fix`: cost per unique merged
  fix, counting only fixes in passes with known Cook hours or a recorded Cook
  list, respectively. Older rows without a Cook-hours total can supply one
  from complete Cook timings. `cost_coverage` reports the covered passes and
  fixes for each ratio. With no covered fixes, the ratio is `null` in JSON and
  `unknown` in text.
- `cooks_without_pr_by_cause`: no-change, declined and infrastructure Cooks.
- `repeated_no_change`: issues Cooked again after an attempt that changed nothing.
- `reworked_prs` and `refuted_remeasures`: churn on pull requests that already exist.
- `merged_by_repo`: where fixes land.
- Medians for Cook duration, Cook queue wait (Homeboy's `schedule` phase minus its nested `provider` and `stage.dependency_hydration` spans), dependency hydration and pass duration.

Changes to the loop are judged by these numbers.

#### Reliability: zero human interventions per solved site

The loop is reliable when solving a site needs no human hand outside it: every
launch and cancellation goes through the ops scripts, every fix lands through
Cook and the loop's own confirm-and-ship, and every pull request head is one
the loop published. `loop-health.mjs` reports this as `interventions_per_solved_site`
(and `human_interventions` overall); the target is 0. Each intervention is
counted once with its evidence:

- `human_merges`: a pull request the loop Cooked that merged without appearing
  in any confirm record's `merged` list and without a ship landing — a merge
  done by hand.
- `human_pushes`: a pull request whose head is neither a Cook publication nor
  a loop landing (a Homeboy `landing` entry with state `merged`) — commits
  pushed by hand. Heads the boundary records nothing about are listed under
  `unverified_heads` instead of counted.
- `human_launches` and `human_cancels`: entries in `<runs>/interventions.jsonl`
  with `by: "human"`. A site's first launch is setup, not an intervention; the
  supervisor's own relaunches record `by: "supervisor"` and never count.

`interventions_per_solved_site` divides `human_interventions` by the sites
with a solved pass in the window (null when none); `interventions_by_chain`
and `interventions_by_site` break the counts down, and each `interventions`
entry carries the evidence line (pull request, head, instance, or ledger
record) behind it.

### Ops scripts

`lab/import-loop/ops/launch.sh` and `lab/import-loop/ops/cancel.sh` are the
only hands that start and stop chains, so every intervention leaves a record
in `<runs>/interventions.jsonl` (`{at, action, slug, instance, by}`):

```sh
lab/import-loop/ops/launch.sh <site-url-or-slug>           # by: "human"
lab/import-loop/ops/launch.sh --by supervisor <site> <slug> # the supervisor's own relaunches
lab/import-loop/ops/cancel.sh <site-url-or-slug> [reason]   # cancels the chain's newest instance
lab/import-loop/ops/cancel.sh <wf-import-findings-loop-…>   # or resolve the chain from an instance
```

`launch.sh` refuses while another import-findings-loop instance is running,
checks out `LOOP_TOOLS_REF` (default `origin/main`) before launching, and
records the instance `run.sh` started. `cancel.sh` resolves the chain from a
scoreboard, walks the parent links to the newest instance, refuses to cancel
one that already ended, and cancels it with `homeboy runs cancel`. Both
resolve the runs directory from `LOOP_RUNS_DIR` (default `~/loop-runs`); the
supervisor is wired to launch through `ops/launch.sh --by supervisor`, so a
relaunch needs no human at the keyboard.
