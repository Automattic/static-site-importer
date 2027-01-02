#!/usr/bin/env bash
# The loop's capture: the latest released capture client of
# compare-client.json's repository, run with its `capture_args`. The capture
# step and `corpus.mjs recapture` both capture through it.
#
# Usage:
#   capture.sh package
#     Prints the newest released client package URL (the asset uploaded).
#   capture.sh run <package> <url> <scratch prefix> <gate dir> [upload snapshot]
#     Captures <url> into <scratch prefix>-source (log: <scratch prefix>.log),
#     resuming matching scratch work across calls and retrying missing routes
#     while each resume makes progress. Prints the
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
  [ "$#" -eq 5 ] || [ "$#" -eq 6 ] || exit 2
  package=$2; url=$3; first=$4; gate=$5; upload=${6:-}
  if [ -n "$upload" ]; then
    exec node "$here/upload.mjs" serve "$upload" bash "$here/capture.sh" export "$package" '{origin}' "$first" "$gate" "$upload"
  fi
  exec bash "$here/capture.sh" export "$package" "$url" "$first" "$gate"
  ;;
export)
  package=$2; url=$3; first=$4; gate=$5; upload=${6:-}
  mkdir -p "$(dirname "$first")"
  # A workflow retry must keep DLA's work, even before it has exported a
  # receipt. Never mix artifacts from different URLs, packages or options.
  identity=$(jq -nc --arg package "$package" --arg url "$url" --argjson args "$(jq -c '.capture_args' "$client")" '[$package, $url, $args]')
  date_args=()
  if [ -n "$upload" ]; then
    date=$(node "$here/upload.mjs" date)
    date_args=(--date "$date")
    identity=$(jq -c --arg upload "$upload" --arg date "$date" '. + [$upload, $date]' <<< "$identity")
  fi
  resume_args=()
  if [ -d "$first-source" ] && [ -f "$first-inputs.json" ] && [ "$(< "$first-inputs.json")" = "$identity" ]; then
    resume_args=(--resume)
    echo "resuming capture in $first-source" | tee -a "$first.log" >&2
  else
    rm -rf "$first-source"
    printf '%s\n' "$identity" > "$first-inputs.json"
    : > "$first.log"
  fi
  capture_args=(--producer-package "$package"); while IFS= read -r arg; do capture_args+=("$arg"); done < <(jq -r '.capture_args[]' "$client")
  if [ -n "$upload" ]; then
    [[ "$url" =~ ^http://127\.0\.0\.1:[0-9]+$ ]] || exit 2
    capture_args+=(--trusted-origin "$url")
  fi
  package_file=$(node "$here/client-cache.mjs" "$package" 2> >(tee -a "$first.log" >&2))
  capture_source() {
    node "$here/gate-env.mjs" "$gate" npx --yes "--package=$package_file" -- node "$here/playwright.mjs" \
      "$(jq -r .executable "$client")" "${date_args[@]}" "$url" --output "$first-source" "${capture_args[@]}" "$@" 2>&1 | tee -a "$first.log" >&2
  }
  status=0
  capture_source "${resume_args[@]}" || status=$?
  # Discover the client's host-and-path directory only once it has exported.
  receipts=("$first-source"/*/capture-receipt.json)
  [ "$status" -ne 78 ] || exit "$status"
  [ -f "${receipts[0]}" ] || { echo "the capture client kept no capture for $url (see $first.log)" >&2; exit 1; }
  [ "$status" -eq 0 ] || [ -n "$upload" ] || exit "$status"
  receipt=${receipts[0]}
  # Derived, omitted and absent routes aren't failed browser captures. Don't
  # subtract export cardinality from discovery: redirects and deduplication
  # can also make that difference positive even with nothing to retry.
  missing() { jq -r '[.discoveryDiagnostics[]? | select(.code | IN("route_capture_failed", "route_capture_pending", "route_capture_skipped_budget", "route_capture_timeout")) | .url] | unique | length' "$receipt"; }
  for resume in 1 2 3; do
    [ "$status" -eq 0 ] || break
    before=$(missing)
    [ "$before" -gt 0 ] || break
    echo "capture missing $before route(s); resume $resume" | tee -a "$first.log" >&2
    capture_source --resume || status=$?
    [ "$status" -ne 78 ] || exit "$status"
    if [ "$status" -ne 0 ]; then
      [ -n "$upload" ] || exit "$status"
      break
    fi
    [ "$(missing)" -lt "$before" ] || break
  done
  kept=$(dirname "$receipt")
  if [ -n "$upload" ]; then
    rm -rf "$kept/.loop-upload"
    cp -R "$upload" "$kept/.loop-upload"
    printf '%s\n' "$(basename "$upload")" > "$kept/.loop-upload-input"
    printf '%s\n' "$date" > "$kept/.loop-upload-date"
    if [ "$status" -ne 0 ]; then
      touch "$kept/.loop-upload-capture-failed"
    else
      rm -f "$kept/.loop-upload-capture-failed"
    fi
  fi
  echo "$kept"
  ;;
*)
  echo 'usage: capture.sh package | run <package> <url> <scratch prefix> <gate dir>' >&2; exit 2
  ;;
esac
