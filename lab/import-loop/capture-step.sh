#!/usr/bin/env bash
# Workflow capture step. Keep the frozen capture untouched until its
# replacement is ready; import-failure.mjs may need the prior capture to bisect.
# Usage: capture-step.sh <url> <pass dir> <kept capture dir>
set -euo pipefail
here=$(cd "$(dirname "$0")" && pwd)
pass=$2; capture=$3
url=$(node --input-type=module -e '
  import { pathToFileURL } from "node:url";
  const { canonicalSiteUrl } = await import(pathToFileURL(process.argv[1]));
  const url = canonicalSiteUrl(process.argv[2]);
  if (!url) throw new Error("capture: expected a source site URL");
  console.log(url);
' "$here/lib.mjs" "$1")
package=$(bash "$here/capture.sh" package)
first="$pass-capture"
reused=true
if ! jq -e --arg package "$package" --argjson options "$(jq -c .capture_options "$here/compare-client.json")" \
  '.producer.package == $package and ((.captureOptions // {}) as $o | $options | to_entries | all(.value == $o[.key]))' \
  "$capture/capture-receipt.json" > /dev/null 2>&1; then
  kept=$(bash "$here/capture.sh" run "$package" "$url" "$first" "$first-gate")
  mkdir -p "$(dirname "$capture")"
  if [ -d "$capture" ]; then
    rm -rf "$capture-previous"
    mv "$capture" "$capture-previous"
  fi
  mv "$kept" "$capture"
  rm -rf "$first-source" "$first-gate" "$first-inputs.json"
  reused=false
fi
emit() { if [ -n "${HOMEBOY_STEP_OUTPUT:-}" ]; then cat > "$HOMEBOY_STEP_OUTPUT"; else cat; fi; }
jq -n --arg url "$url" --arg capture "$capture" --arg package "$package" --arg log "$first.log" --argjson reused "$reused" \
  '{captured:true, url:$url, capture:$capture, package:$package, reused:$reused, log:(if $reused then null else $log end)}' | emit
