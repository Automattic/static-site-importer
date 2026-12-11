#!/usr/bin/env bash
# Blocks Engine contracts its CI runs beyond `composer test:unit`, with
# WordPress loaded from a disposable Studio site (studio.sh), dropped on exit.
# Runs from the repository root. The site runs the loop's pinned WordPress
# version (studio.sh passes it to `site create --wp`).
set -euo pipefail
here=$(cd "$(dirname "$0")" && pwd)
cd php-transformer
tmp=$(mktemp -d)
studio() { bash "$here/../studio.sh" "$@"; }
trap 'studio site delete --path "$tmp/wp" --no-files > /dev/null 2>&1; rm -rf "$tmp"' EXIT
studio site create --path "$tmp/wp" --start=false --skip-browser --skip-log-details > "$tmp/create.log" 2>&1 || { tail -c 2000 "$tmp/create.log" >&2; exit 1; }
bash "$here/../no-auto-updates.sh" "$tmp/wp"
export BODY_CONTEXT_WORDPRESS_BOOTSTRAP="$tmp/wp/wp-load.php" BODY_CONTEXT_ARTIFACT="$tmp/artifact.json" BODY_CONTEXT_EVIDENCE="$tmp/evidence.json"
[ -d tools/visual-parity/node_modules/playwright ] || npm ci --silent --prefix tools/visual-parity
php tests/contract/document-body-context.php
PLAYWRIGHT_SKIP_BROWSER_GC=1 node tools/visual-parity/node_modules/playwright/cli.js install chromium-headless-shell
PLAYWRIGHT_MODULE="$PWD/tools/visual-parity/node_modules/playwright/index.mjs" node tests/contract/document-body-context-browser.mjs
