# Caller-owned existing-runtime acceptance

Issue #1925 composes the existing review runner, editor-presentation/oracle and
acceptance/owner-handoff contracts. It does not introduce a DLA comparator.

## Invocation

```sh
npm run review:existing-runtime -- --acceptance-config /absolute/path/review-config.mjs
```

The same caller config runs the real DLA/Gutenberg integration regression:

```sh
SSI_ACCEPTANCE_INTEGRATION_CONFIG=/absolute/path/review-config.mjs \
SSI_ACCEPTANCE_BROWSER_SMOKE=1 node --test tools/run-existing-runtime-review.test.mjs
```

This regression verifies editor text and image persistence, authenticated draft
preview, original post/media isolation, and draft cleanup against a supplied
disposable WordPress runtime. Missing render/presentation proof still prevents
acceptance even when the editor save succeeds.

Programmatic entry: `runExistingRuntimeAcceptance(config)` from
`lib/run-existing-runtime-acceptance.mjs`. The config module default-exports the
same object. Paths in the config are absolute or relative to the invocation's
working directory. The legacy single-route CLI remains available; it is not the
unified acceptance contract.

The command writes `OUTPUT/existing-runtime-acceptance.json`, schema
`static-site-importer/existing-runtime-acceptance/v2`, with retained artifacts,
SHA-256 references, identities, scope, stage-owned failures and pending reasons.
Exit status is zero only for `accepted`. `failed` takes precedence over `pending`.
Missing browser/auth/evidence is pending; measured HTTP/runtime fatals fail.

## Dependency contract — candidate capability, not a published dependency

DLA #493 is a **candidate API**. Supply exactly one of:

* `runtimeModule`: the absolute public ESM entry of the separately validated DLA
  checkout/package;
* `runtimePackage`: an explicitly installed package specifier resolved through
  its public exports.

SSI calls the public named export `checkFidelity`; no private package paths,
release selection, installation of a newest version, or fallback SSI scoring.
No DLA dependency version is declared by this change. An absent/incompatible or
unvalidated implementation leaves both fidelity gates pending.

The caller/orchestrator supplies `runtimeIdentity` and `runtimeValidation`, a
`{ path, sha256 }` reference relative to `evidenceRoot`. The validation artifact
must contain:

```json
{
  "schema": "static-site-importer/fidelity-runtime-validation/v1",
  "runtime_identity": "caller-verified-checkout-or-package-identity",
  "public_entry_sha256": "SHA256_OF_RESOLVED_PUBLIC_ENTRY_BYTES",
  "status": "passed",
  "frozen_capture": true,
  "materialization_no_origin_visits": true
}
```

These are prerequisite validation results produced by the caller, not a way to
assert that acceptance passed. The runner checks the supplied artifact hash,
runtime identity and resolved entry bytes. Validation of the full DLA runtime
and its transitive dependencies belongs to the prerequisite verifier.

Capture happens before this runner, in DLA's actual `captureWebsite` session.
That session must produce `DIRECTORY/fidelity-reference.json` with hash-bound
source observations, cleaned DOM and screenshots. `reference` is its exact
`{ path: 'fidelity-reference.json', sha256 }` relative to `directory`.

The runner calls, with the same explicit scope:

```js
await checkFidelity({ directory, stage: 'capture', routes, widths, states });
await checkFidelity({ directory, stage: 'materialization', candidateUrl, routes, widths, states });
```

No source URL is passed and no `drift` check is called. Live-source drift is a
separate invocation owned by the caller. Gate B must remain unchanged if the
live origin mutates after capture; validated DLA must compare the frozen capture
to WordPress without revisiting origin.

### Public report integration boundary

The runner consumes the actual public `FidelityReport` returned by DLA #493 and
checks it against the newly persisted `DIRECTORY/compare/STAGE/report.json`.
It does not require DLA to implement an SSI-specific wire format. DLA supplies
numeric `coverage.required` and `coverage.measured`, and individual `scores`
with `stage`, `route`, `viewport`, `state`, `pass` and failure details.

SSI binds these to the exact invocation's reference hash and candidate URL,
retains hash-verified report/screenshot bytes, and expands the DLA scores into
the acceptance manifest's cells. Duplicate, missing or mismatched cells remain
pending. `public_coverage` preserves DLA's original coverage unchanged.
Descriptive unknowns outside the explicitly requested scope are retained as
limitations; required unproven cells in `pending` block acceptance.

Every required cell must be uniquely measured and proven. Missing tablet,
unsupported interaction, stale reference, artifact hash mismatch, missing or
ambiguous cells are pending. Valid measured failures retain their stage. SSI
does not compute fidelity scores or turn conversion quality into visual parity.

## Caller config

```js
export default {
  directory: '/captures/site',
  manifest: '/review-inputs/scope.json',
  outputDirectory: '/reviews/site',
  evidenceRoot: '/review-inputs',
  candidateOrigin: 'http://localhost:8886',
  portableOrigin: 'http://localhost:8887', // serves only the frozen capture directory
  candidateIdentity: { path: 'candidate.json', sha256: 'ACTUAL_FILE_SHA256' },
  reference: { path: 'fidelity-reference.json', sha256: 'ACTUAL_REFERENCE_SHA256' },
  importRunId: 'actual-import-run-id',
  importReport: { path: 'import-report.json', sha256: 'ACTUAL_FILE_SHA256' },
  runtimeModule: '/validated-dla/public-entry.mjs', // or runtimePackage
  runtimeIdentity: 'caller-verified-checkout-or-package-identity',
  runtimeValidation: { path: 'dla-validation.json', sha256: 'ACTUAL_FILE_SHA256' },
  editorId: 7,
  authProvider: 'studio-auto-login', // existing Studio adapter
  // Alternatively authenticate({page, candidateOrigin, postId}) supplied by caller,
  // or authEndpoint: URL / async ({candidateOrigin, postId}) => URL.
  // Credentials/cookies remain inside this hook, never inside an evidence file.
  candidateInventory: async ({ page, candidateOrigin }) => {
    // Caller enumerates ALL imported candidate routes from the real runtime.
    // Return [{route, postId, postType}], not a subset guessed from scope.
    await page.goto(new URL('/wp-admin/post.php?post=42&action=edit', candidateOrigin).href);
    await page.waitForFunction(() => Boolean(window.wp?.apiFetch));
    return page.evaluate(async () => {
      const posts = await window.wp.apiFetch({ path: '/wp/v2/pages?context=edit&per_page=100' });
      // For larger sites paginate; include other imported REST types as needed.
      return posts.map(post => ({ route: new URL(post.link).pathname, postId: post.id, postType: 'pages' }));
    });
  },
  routeToPost: [{
    route: '/', postId: 42, postType: 'pages',
    text: { blockName: 'core/paragraph', identityAttribute: 'className', attributeValue: 'review-text', attribute: 'content' },
    image: { blockName: 'core/image', identityAttribute: 'className', attributeValue: 'review-image', urlAttribute: 'url', idAttribute: 'id', attachmentId: 93, frontendSelector: 'main .review-image img' },
    presentationMap: '/review-inputs/home-presentation.json',
  }],
  // Optional existing workflow artifacts, consumed with their existing predicates:
  // acceptanceHandoff: {path: 'acceptance-handoff.json', sha256: '...'},
  // ownerHandoff: {path: 'owner-handoff-evidence.json', sha256: '...'},
};
```

`scope.json` declares every captured route, e.g.
`{"routes":["/","/about/"],"widths":[390,768,1440],"states":["baseline"]}`.
Omitting widths/states freezes those same defaults. Acceptance is scoped to this
explicit manifest; it does not certify omitted routes or states. Editor-presentation measurement supports
baseline; other desired editor states explicitly remain pending.

`candidate.json` is caller-produced runtime identity evidence with
`candidate_origin`, `import_run_id`, `reference_sha256`, and `manifest_sha256`
(hash of the input manifest's exact bytes). These must match this invocation.
The route inventory must match scope and supplied route-to-post mapping exactly;
Gutenberg/REST subsequently verifies each mapped original's permalink and the
authenticated editor ID. `import-report.json` must be the real SSI
`static-site-importer/import-report/v1` for that import run. Only a hash-verified
numeric `quality.fallback_count === 0` can pass conversion quality. A caller
boolean cannot replace measurement.

## Outcome checks (Refs #2431)

V2 replaces the v1 acceptance predicate: missing outcome evidence now prevents
acceptance. One hash-bound `artifacts/outcomes.json` report uses
`static-site-importer/outcome-checks/v1`, with `pass`, `fail` or `unsupported`
and evidence for `link_graph`, `block_validity`, `head_singletons`,
`control_inventory`, `forms`, `readability`, and `full_document`. The previous
five-check predicate is replaced: retained reports without document outcomes
cannot pass.
Failures fail the aggregate; unsupported required checks leave it pending.
The portable consumer rechecks the retained report and import/origin/route binding.

Supply `outcomes` in the same caller config:

```js
outcomes: {
  sourceHosts: ['source.example', 'cdn.source.example'], // exhaustive source + CDN hosts
  // A site scoped below a shared host lists `host/prefix`; the host's other paths are not its own.
  aliases: ['/old-path/'], // exhaustive aliases; [] explicitly means none
  telemetryMarkers: ['source-analytics'], // source telemetry fingerprints; [] means none
  collectInventory: async ({page, candidateOrigin}) => {
    // Execute lib/outcome-inventory.php inside this imported WordPress runtime,
    // then return ssi_collect_outcome_inventory() as decoded JSON. The caller
    // owns transport (e.g. WP CLI eval-file), just as it owns authentication.
  },
},
```

### Interactive source evidence

Also supply `outcomes.capture` (`static-site-importer/interactive-capture/v1`).
Its exhaustive `pages` array has one row per declared route: `route`, `sourceUrl`,
`interactionStates` (the capture's `blocks-engine-capture/interaction-states/v1`
or `/v2` envelope, including every state), `navigation` (every route-navigation
item, with `id` and source `destination`), and `forms` (every source form, with
`id`). Explicit empty arrays mean none; missing route inventories are unsupported.
Preserve source identities when adapting capture artifacts; never derive this
inventory from the imported DOM, which would hide dropped controls/forms.

Supply `outcomes.controls[id]` with a unique candidate `trigger` selector. For
`dialog`, `listbox`, `disclosure`, and `tabs` also supply `target`, `expected`
(visibility boolean or attribute string), optional `attribute`, and keyboard
activation `key` (default Enter). Each source member/transition must have its own
identity and binding. Navigation destinations come from source evidence, **not**
the candidate binding; local source destinations map to the candidate origin.
Every control is probed in a fresh logged-out context by click and real Tab/keyboard
activation at every manifest width. Missing bindings/unknown kinds are listed as
unsupported with reasons; measured dead triggers/wrong destinations fail and are
also listed as unreproduced. `unsupportedReason` explicitly records an unsupported
binding, never a waiver that passes acceptance.

Supply `outcomes.forms[id]` with `selector`, `fields` (accessible textbox name to
safe test value), `successSelector`, and at least one nonempty `recipient`,
`provider`, or `ownerHandoff` item describing the owner's remaining delivery work.
Probes require named fields, an explicit local POST handler, a successful actual
POST response, and newly visible success UI at each width. Missing ownership or
submission paths fail. Source provider endpoints are never intentionally contacted;
external/GET/JS-only provider paths currently fail rather than being certified.
Run only against a disposable import: these probes submit test data. Recipient/
provider declarations describe recovered routing, not proof of email delivery.
See `tests/acceptance/outcome-interactive-config.mjs` for a complete neutral example.

### Readability and full-document evidence

Declare `outcomes.colourSchemes` as a nonempty array of `light` and/or `dark`.
At every declared width and scheme, a fresh logged-out page measures computed
foreground/background colours for each visible text node and control. Evidence
includes selector, text, effective colours, ratio and WCAG AA threshold (4.5:1,
or 3:1 for large text). Alpha colours are composited. Uniform, decoded repeating
background images are measurable, including transparent pixels; nonuniform images,
unsafe canvas reads, unsupported geometry, generated content, filters, blending,
opacity and unmeasurable foregrounds are explicitly unsupported, never assumed
white or passed. Hidden text is excluded. Unsupported nodes leave acceptance pending;
a measured failure still fails even when other nodes are unsupported.

Readability judges what the import changed. When `documents[route].sourceUrl` serves
the retained source page, the check renders it at the same width and colour scheme
(same-origin resources only, scrolled so viewport entrances settle) and measures the
same text. Text below the requirement passes as `source_contrast_preserved` when a
source occurrence of that text rendered it no better (within 10%); the row records
`source_ratio`. Each source occurrence justifies one candidate occurrence. Text the
import lowered or duplicated, text with no source counterpart, and routes without a
source keep the absolute requirement. The corpus runner serves each retained source file.

Supply `outcomes.documents[route]` with retained source `html` (the head check needs only this), `sourceOrigin`,
`sourceContent` and `candidateContent` unique selectors identifying the post-content
boundaries. The full-document check compares ordered chrome before and after those
boundaries: text, destinations, images and semantic/control elements. It includes
hidden chrome (including admin-bar remnants); it ignores script/style plumbing and
neutral wrappers, not banner text or widgets. Local source URLs normalize to route
paths. Head singletons remain owned by the existing head check.

Intentional differences require `documents[route].decisions` rows with a nonempty
`reason` and exact `expected` and `actual` chrome snapshots (the same objects retained
in evidence). A decision cannot wildcard or ignore subsequent additions. Missing
source evidence or ambiguous boundaries is unsupported. The real fixture records
the exact WordPress accessibility skip-link addition, not a blanket theme waiver.

The shipped PHP collector enumerates all five post types across statuses and
effective file-backed templates/parts. It calls real `parse_blocks()` and accounts
for balanced block comments separately because the core parser tolerates malformed
closing delimiters. Link scanning covers raw content, navigation, templates, parts
and logged-out head output. Alias probes disable automatic redirects and require
one destination-host redirect followed by a 200; chains and cycles fail.
Head probes require one charset, viewport, canonical, `og:title` and `og:url`, and
destination-origin URL values. They judge authored metadata against the retained
source head in `documents[route].html`: a source description must survive verbatim,
a source `og:image` must have a destination counterpart, and a source robots,
generator or pingback value must not be echoed. Destination-owned values, such as
core's robots and generator tags, pass. Any duplicate fails. A route without a
retained source document leaves the head check unsupported.
Robots/generator/pingback metadata is conservatively rejected regardless of
provenance; caller-declared telemetry fingerprints are rejected too.

`node tests/acceptance/outcome-runner.mjs` imports a neutral HTML artifact into a
**fresh disposable** WordPress 7.1+ runtime via the real compiler/materializer,
then calls the public acceptance runner and portable consumer. Supply
`STATIC_SITE_IMPORTER_WP_CLI`, `SSI_OUTCOME_ORIGIN` (the served HTTP origin), and
`SSI_OUTCOME_DISPOSABLE=1`. It demonstrates a passing outcome baseline and failing
link, malformed navigation delimiter, duplicate canonical, dead trigger, wrong
navigation destination, handlerless form, low-contrast text, white-on-white control,
and injected footer regressions. Its disclosure and form
are imported from source HTML; the fixture-owned local provider handles submissions.
It deliberately does not fabricate DLA/editor evidence: unrelated gates stay pending.

Remaining slices: fixed real-source corpus and release matrix; CSS links and
shared-chrome anchors; installed-editor validation for every document (the existing
Gate C still validates mapped route posts); theme-switch independence. These are outside this check set and
are not certified by its pass result. No legacy comparator or editor save gate is
retired: the new outcome set replaces only the former outcome-free aggregate
acceptance predicate.

## Gate C and reusable evidence

Gate C validates the original with Gutenberg `wp.blocks.validateBlock`, clones
content into an unpublished disposable draft, resolves unique caller-mapped
registered blocks in `core/block-editor` (including registered companion blocks),
updates existing text and image attributes and calls `core/editor.savePost()`.
It reloads the editor, checks the same block positions and persisted attributes,
and verifies the authenticated draft preview renders the changed text/image.
Images use an existing, different Media Library attachment; no media is created.
Missing/ambiguous editable surfaces remain pending. No-op/failed saves fail.

Existing editor-presentation measurement and pixel oracle are reused for every
width against `portableOrigin`, which the caller must serve from the **frozen
directory**, with its captured CSS/images. This does not contact live source.
Missing presentation evidence remains pending; measured presentation divergence
fails. Originals are never dispatched for editing. Full original REST post and
referenced image attachment snapshots are hash-checked afterward. Draft deletion
is verified, and cleanup failure stays in evidence even after earlier failures.

`consumeExistingRuntimeAcceptance(root, report)` from
`lib/existing-runtime-acceptance.mjs` verifies retained artifact hashes and
re-evaluates fidelity, editor and measured fallback requirements. The aggregate
does not promote built/solved status; optional acceptance and owner handoffs keep
their existing dispositions and broader requirements. Reports redact credential
keys and credential-bearing URLs; auth hooks/endpoints are never serialized.

## Bounded observations and remaining integration evidence

```sh
SSI_ACCEPTANCE_BROWSER_SMOKE=1 node --test tools/run-existing-runtime-review.test.mjs tools/visual-parity-oracle.test.mjs lab/fixture-matrix/tests/acceptance-handoff.test.mjs lab/fixture-matrix/tests/owner-handoff-evidence.test.mjs
```

This exercises aggregate/stage/scope/hash/persistence predicates, a neutral real
Chromium health/fatal fixture and an explicitly unproven public-API seam fixture.
The seam fixture has no comparison/scoring implementation. It cannot validate
DLA fidelity or real WordPress editing. A validated DLA runtime, real WordPress
endpoint and retained site capture were not supplied for this attempt. Capture/candidate
geometry, live-origin immutability and successful/failed real Gutenberg text/image
roundtrips must be observed with those supplied inputs; absence stays pending.

## Single-route review

`npm run review:existing-runtime -- ...` reviews one explicitly supplied running
WordPress candidate. It is a thin Playwright adapter over the matrix's shared PNG
comparison primitive; it does not create a fixture, invoke Homeboy or WP Codebox,
or modify the supplied candidate post. The required Studio authentication provider
and editor user ID are named rather than inferred; credential-bearing origins and
auto-login URLs are never written to artifacts.

```bash
npm run review:existing-runtime -- \
  --source-origin https://example.com \
  --candidate-origin http://localhost:8886 \
  --route / \
  --post-id 42 \
  --post-type pages \
  --editor-id 7 \
  --auth-provider studio-auto-login \
  --presentation-map /tmp/source-provider-presentation-map.json \
  --output-directory /tmp/ssi-existing-runtime-review
```

The result records the supplied origins, route, candidate post target, desktop and
mobile source/candidate/diff screenshots and pixel metrics, and real Gutenberg
`wp.blocks.validateBlock` results for REST-fetched persisted candidate content.
It identifies the browser provider as Playwright, not WP Codebox. It creates a
separate draft solely for edit/save/reload validation, verifies the reloaded REST
content contains its marker, force-deletes and verifies deletion in `finally`, and
then verifies the target content hash is unchanged. Any lifecycle cleanup failure,
nonzero pixel mismatch, or screenshot dimension mismatch fails the review.

### Semantic editor presentation

The existing-runtime review also requires a separate presentation result. Visible
block counts and valid save markup cannot satisfy it. An absent presentation map
produces a failed result, rather than falling back to the old visibility check.

Supply explicit source/frontend/editor selectors from the source and provider
mapping. Each target must resolve uniquely inside its corresponding container.
Containers establish comparable local coordinates and exclude WordPress chrome
and the editor's document-title field. Example:

```json
{
  "schema": "static-site-importer/editor-presentation-map/v1",
  "targets": [
    {
      "id": "contact-form",
      "role": "region",
      "selectors": {
        "source": "form#contact",
        "frontend": ".contact-section form",
        "editor": ".contact-section [data-type=\"jetpack/contact-form\"]"
      },
      "containers": {
        "source": ".contact-section",
        "frontend": ".contact-section",
        "editor": ".contact-section"
      }
    }
  ]
}
```

Declare the hero, paragraphs, form, individual labels/controls, submit button,
and other intended content as separate targets. Supported roles are `region`,
`heading`, `text`, `label`, `field`, `submit`, `image`, and `indicator`.
An optional indicator may be absent on the source; any unexpected visible match
on another surface fails. Hidden indicator nodes do not count as visible markers.
The map is capped at 128 targets and requires at least one content region for
pixel comparison. Only indicators can be optional. The report states
`coverage.scope: declared-targets`: passing a partial map is evidence only for
that map, not proof of whole-site coverage. No fuzzy text/ordinal matching or
implicit exclusions are used. Callers remain responsible for complete mapping.
For labels, target the provider's label wrapper including its visible adornments,
rather than only the nested editable text node. This is what exposes generated
required markers. Field values are never recorded; target text is bounded to 4096
characters, with overflow reported as missing evidence rather than truncated.

For desktop and mobile browser sizes, the collector measures the real editor
iframe's viewport and renders source/frontend at that width. It dismisses only
the known Gutenberg welcome preference, fails on remaining visible dialogs, and
waits for fonts, images, and stylesheet readiness. Background editor polling is
not a readiness requirement. Geometry is relative to the declared container;
text targets use rendered text bounds rather than unused inline/block width.
Region screenshots use the existing shared PNG comparison primitive. Before capture,
static/relative untransformed regions are temporarily positioned at integer raster
origins, with their original inline styles restored afterward. Original geometry,
aligned geometry, and offsets are retained. Geometry is compared before adjustment.
Transformed or fixed/sticky regions fail as unsupported capture evidence. Oversized
editor regions increase the bounded browser height before measurement; source and
frontend use the same resulting iframe viewport. Regions still exceeding it fail
as clipped evidence. This prevents subpixel raster noise and white iframe crop edges
from being misclassified as theme defects. Text bounds union non-whitespace text
ranges, preserving nested text and excluding invisible pre-wrap trailing spaces.
Any pixel mismatch or dimension mismatch still fails, even if DOM measurements match.
Map content regions rather than WordPress chrome. Idle selection is cleared before
capture; selection-state screenshots retain normal editing affordances and use
semantic measurements rather than requiring selection outlines to match the source.
Geometry differences over one CSS pixel fail. Computed typography, colors,
padding, borders, placeholder appearance, generated text, and whitespace-normalized
visible text are compared exactly. This includes pseudo-element required markers.

The collector also clicks mapped headings, labels, fields, and submit blocks,
confirms their identity in Gutenberg's selection store, and remeasures presentation
in each selected state. This establishes pointer selection and selected presentation;
it does not prove every provider-specific field-setting workflow.

Selecting a block is allowed to reveal authoring affordances, because that is what
a block editor does: Jetpack Forms renders an in-flow "Add help text…" row inside a
selected field, and a narrow viewport hands canvas height to the contextual block
toolbar. Neither is an import defect, and neither may be waved through as tolerance.
Before the first selection the resting canvas is marked, so any element that does not
exist at rest is an affordance that selection introduced. Each selected measurement
inventories those elements with their box sizes, takes them out of layout, measures,
and restores them. With affordances neutralized, every mapped target still owes the
source exact geometry, styles, and text, so a restyled label, a resized input, or a
dropped stylesheet fails exactly as it does at rest — neutralization never touches an
element that existed before selection. Canvas width must be unchanged; canvas height
is recorded as chrome on the check rather than compared. A selected-state difference
is reported in the top-level findings with its `selected_target`, so a failing check
can never be summarized as a passing one.
The existing isolated-draft save/reload check remains a separate result.
Per-target screenshots, region diff images, selected block screenshots, canvas screenshots, mapping,
browser version, actual viewport, raw measurements, matching coverage, and
structured differences are retained in `existing-runtime-review.json` and PNGs.
Missing, ambiguous, invisible, or incomplete evidence fails closed. Status strings
alone cannot satisfy the final acceptance predicate; raw measurements are checked.

The measurement regression runs against real Chromium documents and an iframe:

```sh
npx playwright install chromium
node --test tests/editor-presentation-browser.test.mjs tools/run-existing-runtime-review.test.mjs
```

It deliberately introduces form-width, label-gap, button-width, font-weight, and
required-marker defects while leaving the frontend correct. A dedicated browser
CI job runs these regressions. These checks cover the existing-runtime review only;
the WP Codebox fixture-matrix promotion provider retains its separate schema and
does not automatically consume this Playwright evidence.
