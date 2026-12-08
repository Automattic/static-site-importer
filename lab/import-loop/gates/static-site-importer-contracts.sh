#!/usr/bin/env bash
# Static Site Importer contracts its CI runs beyond the repository's verify:
# Test Inventory (every executable test is declared in test-manifest.json and
# homeboy.json projects its standalone PHP tests). Runs from the candidate's
# repository root.
set -euo pipefail
npm run -s test:inventory
