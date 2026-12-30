#!/usr/bin/env bash
# Workflow capture step: reuse the site's kept capture, or capture the site
# again when site-capture.mjs gives a reason. Keep the frozen capture untouched
# until its replacement is ready; import-failure.mjs may need the prior capture
# to bisect.
# Usage: capture-step.sh <url> <pass dir> [kept capture dir] [max age days] [upload snapshot]
# An empty or omitted kept capture dir is the site's, shared by its chains.
set -euo pipefail
here=$(cd "$(dirname "$0")" && pwd)
pass=$2
url=$(node --input-type=module -e '
  import { pathToFileURL } from "node:url";
  const { canonicalSiteUrl } = await import(pathToFileURL(process.argv[1]));
  const url = canonicalSiteUrl(process.argv[2]);
  if (!url) throw new Error("capture: expected a source site URL");
  console.log(url);
' "$here/lib.mjs" "$1")
upload=${5:-}
decision_args=()
[ -z "$upload" ] || decision_args+=(--upload "$upload")
decision=$(node "$here/site-capture.mjs" decide --url "$url" --pass "$pass" --capture "${3:-}" --max-age-days "${4:-}" "${decision_args[@]}")
capture=$(jq -r .capture <<< "$decision")
first="$pass-capture"
if [ "$(jq -r .reused <<< "$decision")" = true ]; then
  echo "[capture] reusing $capture, taken $(jq -r .captured_at <<< "$decision")" >&2
else
  echo "[capture] capturing $url: $(jq -c '[.recapture_reason, .recapture_detail]' <<< "$decision")" >&2
  package=$(bash "$here/capture.sh" package)
  # capture.sh resolves the shared archive; the step records the release URL.
  kept=$(bash "$here/capture.sh" run "$package" "$url" "$first" "$first-gate" ${upload:+"$upload"})
  mkdir -p "$(dirname "$capture")"
  if [ -d "$capture" ]; then
    rm -rf "$capture-previous"
    mv "$capture" "$capture-previous"
  fi
  # What this capture was taken to fill: found again, it is no reason to repeat.
  jq '{recaptured_for: .incomplete, recapture_reason}' <<< "$decision" > "$capture-record.json"
  mv "$kept" "$capture"
  rm -rf "$first-source" "$first-gate" "$first-inputs.json"
  decision=$(jq --arg package "$package" '.package = $package' <<< "$decision")
fi
emit() { if [ -n "${HOMEBOY_STEP_OUTPUT:-}" ]; then cat > "$HOMEBOY_STEP_OUTPUT"; else cat; fi; }
jq --arg log "$first.log" \
  '{captured:true, url, capture, package, reused, recapture_reason, recapture_detail, log:(if .reused then null else $log end)}' <<< "$decision" | emit
