# Owner Handoff Evidence v1

`static-site-importer/owner-handoff-evidence/v1` is a source-neutral, hash-bound
report that answers whether a generated WordPress site is ready for ordinary
ownership. It composes existing owning-layer receipts instead of reimplementing
their checks. The contract is implemented by
`includes/class-static-site-importer-owner-handoff-evidence.php` and
`lab/fixture-matrix/owner-handoff-evidence.mjs`.

Bindings require `blocks-engine/wordpress-site-plan-identity/v1` and the SHA-256
of the terminal `static-site-importer/materialization-receipt/v2`. The
producer never fills absent facts from aggregate status.

## Imported routes

A completed materialization receipt carries `route_content_evidence` with a
route count, the selected targets, explicit exclusions and one observation per selected source-backed page. Targets and observations are reconciled against the completed destination IDs, including provider-owned destinations. The importer
records the intended destination, post ID, expected and saved statuses, and
the permalink path for published posts. Published routes must resolve to the
saved post. Intentional non-public posts must retain their stored route
identity. Synthetic hierarchy and unselected pages are outside this check.

A persisted mismatch fails the route dimension and names the source, route,
saved status and reason. A missing observation yields an evidence gap; this
also applies to historical receipts with only a terminal status. In either
case the import's mechanical completion status remains unchanged. The PHP
owner-handoff report and Node replay read the same route evidence. The matrix reads an observation-bearing import receipt behind a compact result only when both receipts carry the same receipt instance ID and plan.


### Disposable WordPress regression

From the repository root with the pinned WordPress CLI runtime dependencies
available, run each case in a fresh SQLite site. These cases use synthetic
compilation inputs and WordPress persistence hooks.

```sh
for mode in draft clean status route guard provider; do
  SSI_V159_DISPOSABLE=1 SSI_V159_MODE="$mode" node tools/run-wordpress-runtime-test.mjs tests/smoke-owner-handoff-wordpress.php
done
```

## Result statuses

- `pass` — required evidence is present and the owning layer already passed.
- `hard_failure` — required evidence is present and the owning layer failed.
- `required_owner_decision` — ownership can proceed only after an explicit owner action.
- `acceptable_conversion` — declared degradation that does not block ordinary ownership.
- `informational` — non-blocking inventory or note.
- `evidence_gap` — mandatory evidence is missing. Absence is never success.

`accepted_built_allowed` is true only when every mandatory dimension is `pass`,
`acceptable_conversion`, or `informational`. Hard failures and evidence gaps
block accepted/built handoff. Caller workflows decide whether a failed or
incomplete report also blocks publication.

Every non-pass finding includes affected route/component, evidence reference,
owning repository, and recommended next action.

When Blocks Engine derived a design system for the theme, the PHP producer
records its `schema` and `metrics` (`preset_share`, `restyle_coverage`, palette
size, unused font families, generated-to-source CSS ratio, ...) as an optional
`design_system` field. It is a reported quality signal for run-to-run
comparison, not a dimension, and never changes the disposition.
