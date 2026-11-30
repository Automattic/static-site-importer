# Import loop

The scripts in this directory implement the import loop: capture a site, re-import it, evaluate it at 390/768/1440 px and in the editor, triage blockers to their owning repository, reduce them with `predicates/<check>.mjs`, and confirm fixes on every route and width. `loop.json` is the Homeboy workflow that runs it unattended.

The documentation lives in one place: [docs/lab/import-loop.md](../../docs/lab/import-loop.md). It covers the manual cycle, `findings.json`, predicates, `loop.json` inputs, `run.sh`, the supervisor, the frozen-capture corpus, regression attribution and the shared import checks.
