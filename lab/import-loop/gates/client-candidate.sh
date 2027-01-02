#!/usr/bin/env bash
# Re-export <base capture> of <url> into <capture> with a client package or a
# build from a merged client source tree, import it on <php-transformer dir>,
# and print the served site's URL. Both clients use the same --resume and
# capture_args. Resume starts from frozen evidence but repeats live discovery,
# template sampling and derivation, so acceptance pairs the two re-exports.
# Each receipt records the package used, either the release or the build kept
# as <capture>/.client.tgz. Skip prepack when building: the merged tree is not
# a Git checkout and cannot stamp release provenance.
#
# Usage: client-candidate.sh <client source or package> <url> <base capture> <capture> <php-transformer dir> <site dir>
# Env: SSI_ZIP, IMPORT_LOOP_STUDIO (as gates/reimport.sh)
set -euo pipefail
here=$(cd "$(dirname "$0")" && pwd)
build_package() {
  local source=$1 output=$2
  # Keep the exported merge intact: acceptance keys it by source contents.
  (cp -R "$source" "$output/client" && cd "$output/client" && npm ci --ignore-scripts --no-audit --no-fund && npm run build && npm pack --ignore-scripts --pack-destination "$output") >&2 \
    || { echo "import_failed: the candidate client does not build" >&2; return 1; }
  local packages=("$output"/*.tgz)
  printf '%s\n' "${packages[0]}"
}
# The fresh corpus builds once, then uses the package on every local site.
if [ "${1:-}" = build ]; then
  build_package "$2" "$3"
  exit
fi
package=$1; url=$2; base=$3; capture=$4; transformer=$5; site=$6
origin=${7:-}
upload=
if [ -f "$base/.loop-upload-input" ]; then
  upload="$base/.loop-upload"
  [ -d "$upload" ] || { echo 'client-candidate: upload snapshot missing' >&2; exit 1; }
  if [ -z "$origin" ]; then
    exec node "$here/../upload.mjs" serve "$upload" bash "$0" "$@" '{origin}'
  fi
  [[ "$origin" =~ ^http://127\.0\.0\.1:[0-9]+$ ]] || exit 2
  url="$origin/"
fi
client="$here/../compare-client.json"
work=$(mktemp -d); trap 'chmod -R u+w "$work" 2>/dev/null; rm -rf "$work"' EXIT
built=
if [ -d "$package" ]; then
  package=$(build_package "$package" "$work"); built=1
fi
date_args=()
capture_args=(); while IFS= read -r arg; do capture_args+=("$arg"); done < <(jq -r '.capture_args[]' "$client")
# The client resumes the site directory it names for <url> under --output.
kept="$work/source/$(node "$here/../capture-dir.mjs" "$url")"
mkdir -p "$work/source"
if [ -n "$upload" ]; then
  # Frozen discovery belongs to a different loopback port. Both clients
  # instead capture the same unchanged snapshot from scratch.
  capture_args+=(--trusted-origin "$origin")
  date=$(node "$here/../upload.mjs" date)
  date_args=(--date "$date")
else
  cp -RL "$base" "$kept"; chmod -R u+w "$kept"; rm -f "$kept/.client.tgz"
fi
resume_args=()
[ -n "$upload" ] || resume_args=(--resume)
mkdir -p "$(dirname "$capture")"
kept_package=$package
if [ -n "$built" ]; then kept_package="$(cd "$(dirname "$capture")" && pwd)/$(basename "$capture")/.client.tgz"; fi
package_file=$(node "$here/../client-cache.mjs" "$package")
status=0
npx --yes "--package=$package_file" -- node "$here/../playwright.mjs" "$(jq -r .executable "$client")" "${date_args[@]}" "$url" --output "$work/source" "${resume_args[@]}" --producer-package "$kept_package" "${capture_args[@]}" >&2 || status=$?
# A candidate can still be measured on a partial export, but never on the copied
# receipt from before it ran. A failed release export is not a usable baseline.
if [ "$status" -eq 78 ] || { [ "$status" -ne 0 ] && [ -z "$built" ] && [ -z "$upload" ]; }; then exit "$status"; fi
jq -e --arg package "$kept_package" '.producer.package == $package' "$kept/capture-receipt.json" >/dev/null \
  || { echo "import_failed: the client kept no receipt for its re-export" >&2; exit 1; }
if [ -n "$upload" ]; then
  cp -R "$upload" "$kept/.loop-upload"
  cp "$base/.loop-upload-input" "$kept/.loop-upload-input"
  printf '%s\n' "$date" > "$kept/.loop-upload-date"
  if [ "$status" -ne 0 ]; then touch "$kept/.loop-upload-capture-failed"; fi
fi
rm -rf "$capture"; mv "$kept" "$capture"
if [ -n "$built" ]; then cp "$package" "$kept_package"; fi
bash "$here/reimport.sh" "$transformer" "$capture" "$site"
