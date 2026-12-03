# Import loop

The scripts in this directory implement the import loop: capture a site, re-import it, evaluate it at 390/768/1440 px and in the editor, triage blockers to their owning repository, reduce them with `predicates/<check>.mjs`, and confirm fixes on every route and width. `loop.json` is the Homeboy workflow that runs it unattended.

## Trust settings

`trust.json` controls which GitHub accounts the loop trusts. `"allowlist": null` uses the authenticated `gh` login on github.com. To use separate operator and bot accounts, set `"allowlist": ["operator-login", "bot-login"]` with their GitHub logins in the tools revision the workflow runs. An explicit list replaces the default; `[]` trusts nobody. Include the account that files loop issues and any account that opens PRs the loop should replay.

Only allowlisted issues are adopted by signature. Only allowlisted authors' same-repository PRs are fetched for candidate checks or receive a corpus replay status. Cook guidance is limited to comments from allowlisted accounts and repository organization members or owners; imported-site evidence is untrusted data.

A confirmed draft is marked ready for review. A repository organization member or owner must approve the exact confirmed head SHA before the loop hands it to Homeboy for landing. If Homeboy updates the base or a Cook repairs the PR during landing, the resulting head must pass its own checks. Use GitHub branch protection to enforce approval through merge, including after a head changes or a review is revoked. See the [landing contract](../../docs/lab/import-loop.md#the-confirm-step-confirmmjs).

Gate imports use the default inert script policy and do not inherit GitHub CLI credentials. Studio uses its own registry home; keep `IMPORT_LOOP_STUDIO_HOME`, if set, separate from your login home. Browser checks visit imported front-end routes without the editor session.

The full documentation is at [docs/lab/import-loop.md](../../docs/lab/import-loop.md). It covers the manual cycle, `findings.json`, predicates, `loop.json` inputs, `run.sh`, the supervisor, the frozen-capture corpus, regression attribution and the shared import checks.
