#!/usr/bin/env bash
# Loop step: materialize the source at Blocks Engine trunk (or a pinned SHA)
# and report where the evidence lives.
#
# The capture client is the latest release of compare-client.json's repository,
# resolved at runtime as Studio resolves its importer. The first pass captures
# the source with it and the arguments in compare-client.json, passing the
# release asset as `--producer-package`: the capture's receipt records the
# client that made it (`producer`) and the options it resolved
# (`captureOptions`), and evaluate, triage and every gate compare with that
# client. Template-cluster capture with no time window freezes reference
# evidence for every browser-captured template representative; derived members
# are reported as uncompared scope. A pass re-captures when the kept
# receipt's `producer.package` is not the latest release, or its
# `captureOptions` differ from compare-client.json's `capture_options`. Every pass, including the first,
# re-imports the frozen capture through the latest Static Site Importer release
# with the transformer from the selected Blocks Engine commit, as a Studio site
# (gates/reimport.sh). In trunk mode, a merged engine fix is measured on the
# very next pass, without waiting for a release to carry it into Studio.
#
# Usage: import-step.sh <url> <pass dir> <capture dir> <blocks-engine clone> [engine SHA]
# Prints evaluate.mjs's inputs as JSON (source, site, site_url, wp_cli, ...) to
# $HOMEBOY_STEP_OUTPUT when set, otherwise to stdout; progress goes to stderr.
# wp_cli is the loop's Studio (`<loop dir>/studio.sh wp`). A failed re-import
# exits 1 the first time; when it fails again with the same error on identical
# inputs, it prints {imported: false, failure, ...} and exits 0 instead
# (import-failure.mjs), and the import_failed step routes it.
set -euo pipefail
url=$1; pass=$2; capture=$3; be=$4
here=$(cd "$(dirname "$0")" && pwd)
# The capture's name under a source directory: Data Liberation Agent's <host and path>.
name=$(node "$here/capture-dir.mjs" "$url")
mkdir -p "$(dirname "$pass")"

# This slug's earlier passes left their Studio sites running; stop them. Other
# slugs share the runs directory and their loops still use their sites.
for old in "${pass%-p*}"-p[0-9]*/site; do [ -f "$old/wp-config.php" ] && { bash "$here/studio.sh" site stop --path "$old" > /dev/null 2>&1 || true; }; done

# Resolve the measurement commit independently of the SSI zip. Do not read
# FETCH_HEAD: other loops share this clone and may be fetching other refs.
engine=${5:-}
if [ -z "$engine" ]; then
  git -C "$be" fetch -q --no-write-fetch-head origin '+refs/heads/trunk:refs/remotes/origin/trunk'
  engine=$(git -C "$be" rev-parse 'refs/remotes/origin/trunk^{commit}')
else
  [[ "$engine" =~ ^[0-9a-f]{40}$ ]] || { echo 'import: expected a full Blocks Engine commit SHA' >&2; exit 2; }
  git -C "$be" cat-file -e "$engine^{commit}" 2>/dev/null || git -C "$be" fetch -q --no-write-fetch-head origin "$engine"
  [ "$(git -C "$be" cat-file -t "$engine")" = commit ] || { echo 'import: Blocks Engine SHA must identify a commit' >&2; exit 2; }
fi

# The newest release with its package uploaded: auto-release publishes the tag
# a few minutes before its asset.
repo=$(jq -r --arg r "$(jq -r .owner_repo "$here/compare-client.json")" '.[$r].github' "$here/repos.json")
package=$(node "$here/gh.mjs" api "repos/$repo/releases?per_page=10" --jq "[.[] | select((.draft or .prerelease) | not) | .assets[] | select(.state == \"uploaded\" and (.name | endswith(\"$(jq -r .asset "$here/compare-client.json")\")))][0].browser_download_url")
[ -n "$package" ] || { echo "no released capture client package in $repo" >&2; exit 1; }
client="$here/compare-client.json"
# The kept capture is current when its receipt names this release and the
# options these arguments resolve to.
current() {
  jq -e --arg package "$package" --argjson options "$(jq -c .capture_options "$client")" \
    '.producer.package == $package and ((.captureOptions // {}) as $o | $options | to_entries | all(.value == $o[.key]))' \
    "$capture/capture-receipt.json" > /dev/null 2>&1
}
if [ ! -f "$capture/capture-receipt.json" ] || ! current; then
  first="$pass-capture"
  rm -rf "$first-source"
  capture_args=(--producer-package "$package"); while IFS= read -r arg; do capture_args+=("$arg"); done < <(jq -r '.capture_args[]' "$client")
  capture_source() { node "$here/gate-env.mjs" "$pass" npx --yes "--package=$package" "$(jq -r .executable "$client")" "$url" --output "$first-source" "${capture_args[@]}" "$@"; }
  capture_source 2>&1 | tee "$first.log" >&2 || true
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
    capture_source --resume 2>&1 | tee -a "$first.log" >&2 || true
    [ "$(missing)" -lt "$before" ] || break
  done
  [ -f "$kept/capture-receipt.json" ] || { echo "the capture client kept no capture for $url (see $first.log)" >&2; exit 1; }
  # Keep the capture this one replaces: a later import failure bisects
  # against the last capture that imported (import-failure.mjs).
  rm -rf "$capture-previous"; [ -d "$capture" ] && mv "$capture" "$capture-previous"
  mkdir -p "$(dirname "$capture")"; mv "$kept" "$capture"
  rm -rf "$first-source"
fi

# Archive the selected transformer without changing the shared clone's checkout.
# A retried step drops the site its earlier attempt left in Studio.
[ -f "$pass/site/wp-config.php" ] && { bash "$here/studio.sh" site delete --path "$pass/site" --no-files > /dev/null 2>&1 || true; }
rm -rf "$pass"; mkdir -p "$pass/source"
git -C "$be" archive "$engine" php-transformer | tar -x -C "$pass"
# The newest release whose zip is uploaded: auto-release publishes the tag a
# few minutes before its asset.
tag=$(bash "$here/ssi-release.sh" "$pass/static-site-importer.zip")
ln -s "$capture" "$pass/source/$name"

# Not `> /dev/stdout`: that cannot be opened when stdout is a socket.
emit() { if [ -n "${HOMEBOY_STEP_OUTPUT:-}" ]; then cat > "$HOMEBOY_STEP_OUTPUT"; else cat; fi; }
inputs=(--capture "$capture" --importer "$tag" --ssi-zip "$pass/static-site-importer.zip" --transformer "$engine")
# A failed import records its error signature and inputs. The first failure
# exits 1 and Homeboy retries; the same error on identical inputs again is
# deterministic: the step succeeds with `imported: false`, so the retries stop
# and the import_failed step routes it (import-failure.mjs).
reimported=0
site_url=$(SSI_ZIP="$pass/static-site-importer.zip" node "$here/gate-env.mjs" "$pass" bash "$here/gates/reimport.sh" "$pass/php-transformer" "$capture" "$pass/site" 2> "$pass/reimport.log" | tail -1) || reimported=$?
[ "$reimported" != 0 ] || [ -n "$site_url" ] || { reimported=1; echo "re-import produced no site URL" >> "$pass/reimport.log"; }
if [ "$reimported" != 0 ]; then
  tail -c 2000 "$pass/reimport.log" >&2
  routed=$(node "$here/import-failure.mjs" attempt --dir "$pass-import-failure" --log "$pass/reimport.log" --url "$url" "${inputs[@]}") || exit 1
  printf '%s\n' "$routed" | emit
  exit 0
fi
# The last pass on this site that imported is what a later failure bisects against.
node "$here/import-failure.mjs" imported --ledger "$(dirname "$pass")/$(basename "${pass%-p*}" | sed 's/-s[0-9][0-9]*$//')-imports.jsonl" --pass "$pass" "${inputs[@]}"
jq -n --arg url "$url" --arg site "$pass/site" --arg site_url "$site_url" --arg log "$pass/reimport.log" --arg source "$pass/source" \
  --arg wp_cli "$here/studio.sh wp" --arg blocks_engine "$engine" --arg ssi_zip "$pass/static-site-importer.zip" --arg ssi_release "$tag" \
  '{imported:true, url:$url, site:$site, site_url:$site_url, log:$log, source:$source, wp_cli:$wp_cli, blocks_engine:$blocks_engine, ssi_zip:$ssi_zip, ssi_release:$ssi_release}' | emit
