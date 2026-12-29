# Website Artifact Evidence

A website artifact can carry evidence about how it was produced, next to its pages. Static Site Importer reads that evidence through producer-neutral contracts, so any producer (a capture tool, an exporter, a site generator) can supply it:

- **Source findings**: `website/source-findings.json`, schema `static-site-importer/source-findings/v1`. SSI owns this contract.
- **Capture evidence names**: attributes and classes in captured HTML, and capture sidecar schemas. Blocks Engine owns this vocabulary (Automattic/blocks-engine php-transformer `docs/contracts/capture-evidence.md`, `Contract\CaptureEvidence`).
- **Device selection scripts**: two generated scripts SSI's client-script policy keeps byte for byte.

## Source findings

`website/source-findings.json` lists the units the producer dropped or degraded, so they stay visible in the import report. The file is evidence, not site content: SSI removes it from the artifact before compiling.

```json
{
  "schema": "static-site-importer/source-findings/v1",
  "entrypoint": "index.html",
  "complete": false,
  "usable": true,
  "summary": { "routes_discovered": 9, "routes_captured": 7 },
  "findings": [
    {
      "code": "route_capture_degraded",
      "severity": "warning",
      "unit": "route",
      "loss_class": "degraded_unit",
      "location": { "url": "https://example.test/about/", "path": "about.html" },
      "message": "mobile screenshot timed out",
      "metrics": { "failedStages": 1 },
      "owning_layer": "example-capture"
    },
    {
      "code": "route_capture_failed",
      "severity": "warning",
      "unit": "route",
      "loss_class": "omitted_unit",
      "location": { "url": "https://example.test/slow/" },
      "message": "navigation timeout",
      "owning_layer": "example-capture"
    }
  ]
}
```

### Document

| Field | Required | Type |
|---|---|---|
| `schema` | yes | `static-site-importer/source-findings/v1` |
| `findings` | yes | list of finding rows, in report order |
| `entrypoint` | no | string |
| `complete` | no | boolean: the producer captured every unit it set out to |
| `usable` | no | boolean: the producer judges the artifact importable |
| `summary` | no | object of producer counts |

### Finding row

Each row describes itself; SSI keeps no registry of producer codes.

| Field | Required | Values |
|---|---|---|
| `code` | yes | Producer code. Lower-case letters, digits, `_` and `-`. |
| `severity` | yes | `warning`, `error` or `info` |
| `unit` | yes | `route`, `page`, `block`, `asset`, `stylesheet`, `profile`, `item` or `file` |
| `loss_class` | yes | `omitted_unit` (the unit is gone from the import) or `degraded_unit` (the unit stays with reduced fidelity) |
| `location` | yes | Object with at least one of `url` (source URL) and `path` (path relative to the website root). `profile` optionally names the capture profile, such as a device. |
| `message` | yes | Human-readable text; SSI keeps the first 512 bytes. |
| `owning_layer` | yes | Slug naming the producer layer that lost the unit, such as `example-capture`: lower-case letters and digits separated by `-`, `_` or `.`, at most 64 characters. |
| `metrics` | no | Object; numeric entries are kept. |

### How SSI reads it

- Each row becomes one import-report row with `stage: capture` and the row's own `code`, `severity`, `unit`, `loss_class` and `owning_layer`. Its `location` is `website/<path>` when `path` is present, else `url`; `url` also stays on the row, and `url` and `profile` go into its `context`.
- `omitted_unit` and `degraded_unit` rows are accepted, reported losses: they are counted in `loss_counts` and the compact summary and never fail the import.
- A row whose `loss_class` or `unit` is outside the vocabulary above is kept, visibly unrecognized: it is classified `unrecognized_loss_class` and counted, and an unknown loss class is recorded as vocabulary drift. It is never dropped.
- A row whose `code` SSI or Blocks Engine registers as a reported loss is classified by that owner's registry.
- Validation is all or nothing. A file that cannot be read, is not JSON, has another schema, or has a malformed row (a missing required field, an unknown `severity`, an `owning_layer` that is not a slug, a `location` without `url` or `path`) adds one `source_findings_unreadable` warning and no finding rows. The import continues.
- An artifact without the file imports unchanged.
- The file is read up to 1 MiB; that bound is the only row bound.

`Static_Site_Importer_Source_Findings` implements the reader. `tests/smoke-source-findings.php` covers it, and `tests/smoke-source-findings-equivalence.php` proves the contract imports a producer's findings exactly as the producer-specific reader it replaced did.

## Capture evidence names

Captured HTML can mark what the producer observed. Blocks Engine publishes the names under one prefix: every attribute, class and id suffix starts with `data-blocks-engine-capture-` (`--data-blocks-engine-capture-` for id suffixes), and sidecar schemas are `blocks-engine-capture/<name>/v<n>`. Classes share the attribute prefix because `blocks-engine-*` classes are the engine's own generated classes. `Static_Site_Importer_Capture_Evidence` is the one place SSI names the ones it reads:

| Name | Read by | Meaning |
|---|---|---|
| `data-blocks-engine-capture-device-selection` | client-script policy | Marker on the device selection script |
| `data-blocks-engine-capture-device-body` | client-script policy | Marker on the device body script |
| `data-blocks-engine-capture-device-document` | device body script | Device document key of a reconciled document wrapper |
| `data-blocks-engine-capture-device-inline` | device body script | JSON map of a node's inline style per device document |
| `data-blocks-engine-capture-selected-document` | device selection scripts | Selected device document key on `<html>` |
| `data-blocks-engine-capture-document-unavailable` | device selection scripts | Device document key without a viewport |
| `data-blocks-engine-capture-device-style` | device selection scripts | Space-separated device document keys an inert stylesheet serves |
| `data-blocks-engine-capture-source-media` | device selection scripts | Original `media` of an inert stylesheet |
| `data-blocks-engine-capture-member-login` | internal-link runtime | Provider of a member sign-in control |
| `data-blocks-engine-capture-member-login-<provider>` | internal-link runtime | Class form of the member sign-in marker, which block conversion keeps |

A marked member sign-in control links to `wp_login_url()`. Generated themes and companion plugins carry their own copy of the internal-link runtime with these names inlined as literals.

`tests/smoke-capture-vocabulary-lockstep.php` fails when the locked Blocks Engine has no `Contract\CaptureEvidence`, or when a name above is not one it publishes, so SSI and Blocks Engine always ship the same names.

## Device selection scripts

A producer that captures one document per device keeps each device stylesheet inert (`media="not all"`, marked with `data-blocks-engine-capture-device-style` and `data-blocks-engine-capture-source-media`) and emits two scripts:

- `<script data-blocks-engine-capture-device-selection="">` picks the document for the visitor's user agent, stamps it on `<html>`, applies its viewport to the page's standard `<meta name="viewport">` (the one any host renders), applies its `<html>` attributes, and activates its stylesheets: each inert stylesheet serving the selected key is replaced by an activated copy (`node.parentNode.replaceChild(copy,node)`).
- `<script data-blocks-engine-capture-device-body="">` applies the selected document's `<body>` attributes, then, once the document is parsed, overlays them on the selected `data-blocks-engine-capture-device-document` wrapper (or the default document's) applies each `data-blocks-engine-capture-device-inline` node's style for the selected document, and swaps each `data-blocks-engine-capture-device-class` node's per-device class tokens to the selected document's.

The client-script policy keeps exactly these two scripts when their bodies match an accepted producer template in `Static_Site_Importer_Client_Script_Policy` byte for byte (a stylesheet's `data-blocks-engine-capture-device-style` marker is the space-separated list of device keys it serves) and the embedded data passes its allowlist (the body script's default document key must be one of its roots); every other script, including any other body under these markers, is dropped like any imported code.

It also keeps `website/embedded-documents/<sha256>.html` untouched when the name is the hash of the bytes and the installed Blocks Engine stores these documents as plain text, serving them only under a `Content-Security-Policy: sandbox` header. Their scripts then never run on the site's origin. Any other file is filtered as usual.

Two template forms are accepted:

| Form | Producer | Selection script activation | Body script |
| --- | --- | --- | --- |
| Current | data-liberation-agent v0.49.4 and later | `node.parentNode.replaceChild(copy,node)` | inline-style step, then the `data-blocks-engine-capture-device-class` step |
| Previous | data-liberation-agent before v0.49.4 | `node.after(copy)` | inline-style step only |

The previous form stays accepted while frozen corpus captures still contain it; drop it once those are re-captured.

`tests/fixtures/device-selection/index.html` is the reference page for the current form, `tests/fixtures/device-selection-previous/index.html` for the previous form, and `tests/fixtures/device-selection-capture/index.html` carries both scripts byte for byte from a real v0.49.4 capture. `tools/regenerate-device-selection-fixture.mjs <module> --producer <name@revision>` regenerates the reference page from a producer module that exports `assembleDeviceDocuments()` and `installDeviceSelection()` (pass `--runner <checkout>/node_modules/.bin/tsx` for the TypeScript module), and `tests/smoke-client-script-policy.php` proves each fixture's scripts are kept and that altered scripts are refused. When the producer changes its template, regenerate the reference page and update the policy's template pieces in the same change; the smoke fails until both agree.
