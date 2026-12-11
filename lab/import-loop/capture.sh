#!/usr/bin/env bash
# The loop's capture: the latest released capture client of
# compare-client.json's repository, run with its `capture_args`. The import
# step's first pass and `corpus.mjs recapture` both capture through it.
#
# Usage:
#   capture.sh package
#     Prints the newest released client package URL (the asset uploaded).
#   capture.sh run <package> <url> <scratch prefix> <gate dir>
#     Captures <url> into <scratch prefix>-source (log: <scratch prefix>.log),
#     resuming while each resume captures more missing routes, and prints the
#     kept capture's directory. The client runs without GitHub credentials
#     (gate-env.mjs, its home under <gate dir>). Exits 1 when no capture is kept,
#     or 78 if the client's browser could not be prepared.
set -euo pipefail
here=$(cd "$(dirname "$0")" && pwd)
client="$here/compare-client.json"

case "${1:-}" in
package)
  # The newest release with its package uploaded: auto-release publishes the tag
  # a few minutes before its asset.
  repo=$(jq -r --arg r "$(jq -r .owner_repo "$client")" '.[$r].github' "$here/repos.json")
  package=$(node "$here/gh.mjs" api "repos/$repo/releases?per_page=10" --jq "[.[] | select((.draft or .prerelease) | not) | .assets[] | select(.state == \"uploaded\" and (.name | endswith(\"$(jq -r .asset "$client")\")))][0].browser_download_url")
  [ -n "$package" ] || { echo "no released capture client package in $repo" >&2; exit 1; }
  echo "$package"
  ;;
run)
  [ $# -eq 5 ] || { echo 'usage: capture.sh run <package> <url> <scratch prefix> <gate dir>' >&2; exit 2; }
  package=$2; url=$3; first=$4; gate=$5
  rm -rf "$first-source"; mkdir -p "$(dirname "$first")"
  capture_args=(--producer-package "$package"); while IFS= read -r arg; do capture_args+=("$arg"); done < <(jq -r '.capture_args[]' "$client")
  capture_source() { node "$here/gate-env.mjs" "$gate" npx --yes "--package=$package" -- node "$here/playwright.mjs" "$(jq -r .executable "$client")" "$url" --output "$first-source" "${capture_args[@]}" "$@"; }
  capture_source 2>&1 | tee "$first.log" >&2 || { status=${PIPESTATUS[0]}; [ "$status" -ne 78 ] || exit "$status"; }
  # The client names the capture after the site's host and path.
  receipts=("$first-source"/*/capture-receipt.json)
  kept=$(dirname "${receipts[0]}")
  # A route can fail transiently (a throttled source renders it empty), leaving
  # the capture incomplete. The client resumes a capture in place: retry the
  # missing routes while each resume captures more of them.
  # The receipt's routes list is the whole capture; a resume's summary counts
  # only the routes it captured itself.
  missing() { jq -r '(.summary.routesDiscovered // 0) - (.routes | length)' "$kept/capture-receipt.json" 2> /dev/null || echo 0; }
  for resume in 1 2 3; do
    before=$(missing)
    [ "$before" -gt 0 ] || break
    echo "capture missing $before route(s); resume $resume" | tee -a "$first.log" >&2
    capture_source --resume 2>&1 | tee -a "$first.log" >&2 || { status=${PIPESTATUS[0]}; [ "$status" -ne 78 ] || exit "$status"; }
    [ "$(missing)" -lt "$before" ] || break
  done
  [ -f "$kept/capture-receipt.json" ] || { echo "the capture client kept no capture for $url (see $first.log)" >&2; exit 1; }
  echo "$kept"
  ;;
*)
  echo 'usage: capture.sh package | run <package> <url> <scratch prefix> <gate dir>' >&2; exit 2
  ;;
esac
