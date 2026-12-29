#!/usr/bin/env bash
# Loop step: materialize the source at Blocks Engine trunk (or a pinned SHA)
# and report where the evidence lives.
#
# Re-import the capture step's frozen output through the latest Static Site
# Importer release with the selected Blocks Engine transformer, as a Studio site
# (gates/reimport.sh). In trunk mode, a merged engine fix is measured on the
# very next pass, without waiting for a release to carry it into Studio.
#
# Usage: import-step.sh <url> <pass dir> <capture dir> <blocks-engine clone> [engine SHA] [WordPress version]
# The site runs the WordPress version given (the loop's `wp_version` input;
# empty: loop.json's pinned default, studio.sh), recorded as `wordpress`.
# Prints evaluate.mjs's inputs as JSON (source, site, site_url, wp_cli, ...) to
# $HOMEBOY_STEP_OUTPUT when set, otherwise to stdout; progress goes to stderr.
# wp_cli is the loop's Studio (`<loop dir>/studio.sh wp`). A failed re-import
# exits 1 the first time; when it fails again with the same error on identical
# inputs, it prints {imported: false, failure, ...} and exits 0 instead
# (import-failure.mjs), and the import_failed step routes it.
set -euo pipefail
pass=$2; capture=$3; be=$4
here=$(cd "$(dirname "$0")" && pwd)
url=$(node --input-type=module -e '
  import { pathToFileURL } from "node:url";
  const { canonicalSiteUrl } = await import(pathToFileURL(process.argv[1]));
  const url = canonicalSiteUrl(process.argv[2]);
  if (!url) throw new Error("import: expected a source site URL");
  console.log(url);
' "$here/lib.mjs" "$1")
# shellcheck source=lab/import-loop/git-network.sh
. "$here/git-network.sh"
[ -z "${6:-}" ] || export IMPORT_LOOP_WP_VERSION=$6
wordpress=$(bash "$here/studio.sh" wp-version)
# The capture's name under a source directory: Data Liberation Agent's <host and path>.
name=$(node "$here/capture-dir.mjs" "$url")
mkdir -p "$(dirname "$pass")"

[ -f "$capture/capture-receipt.json" ] || { echo "import: no capture receipt in $capture" >&2; exit 1; }

# This slug's earlier passes left their Studio sites running; stop them. Other
# slugs share the runs directory and their loops still use their sites.
for old in "${pass%-p*}"-p[0-9]*/site; do [ -f "$old/wp-config.php" ] && { bash "$here/studio.sh" site stop --path "$old" > /dev/null 2>&1 || true; }; done

# Resolve the measurement commit independently of the SSI zip. Do not read
# FETCH_HEAD: other loops share this clone and may be fetching other refs.
# A retry imports what the failed attempt did (import-failure.mjs retryInputs);
# an engine the loop's input pins stays pinned.
engine=${5:-}; release=
if retry=$(node "$here/import-failure.mjs" retry-inputs --dir "$pass-import-failure" --capture "$capture") && [ -n "$retry" ]; then
  release=${retry%% *}; engine=${engine:-${retry##* }}
  echo "import: retrying on the failed attempt's importer $release and transformer $engine" >&2
fi
if [ -z "$engine" ]; then
  git_network -C "$be" fetch -q --no-write-fetch-head origin '+refs/heads/trunk:refs/remotes/origin/trunk'
  engine=$(git -C "$be" rev-parse 'refs/remotes/origin/trunk^{commit}')
else
  [[ "$engine" =~ ^[0-9a-f]{40}$ ]] || { echo 'import: expected a full Blocks Engine commit SHA' >&2; exit 2; }
  git -C "$be" cat-file -e "$engine^{commit}" 2>/dev/null || git_network -C "$be" fetch -q --no-write-fetch-head origin "$engine"
  [ "$(git -C "$be" cat-file -t "$engine")" = commit ] || { echo 'import: Blocks Engine SHA must identify a commit' >&2; exit 2; }
fi

# Archive the selected transformer without changing the shared clone's checkout.
# A retried step drops the site its earlier attempt left in Studio.
[ -f "$pass/site/wp-config.php" ] && { bash "$here/studio.sh" site delete --path "$pass/site" --no-files > /dev/null 2>&1 || true; }
rm -rf "$pass"; mkdir -p "$pass/source"
git -C "$be" archive "$engine" php-transformer | tar -x -C "$pass"
# The newest release whose zip is uploaded: auto-release publishes the tag a
# few minutes before its asset.
tag=$(SSI_RELEASE_TAG=$release bash "$here/ssi-release.sh" "$pass/static-site-importer.zip")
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
  --arg wp_cli "$here/studio.sh wp" --arg blocks_engine "$engine" --arg ssi_zip "$pass/static-site-importer.zip" --arg ssi_release "$tag" --arg wordpress "$wordpress" \
  '{imported:true, url:$url, site:$site, site_url:$site_url, log:$log, source:$source, wp_cli:$wp_cli, blocks_engine:$blocks_engine, ssi_zip:$ssi_zip, ssi_release:$ssi_release, wordpress:$wordpress}' | emit
