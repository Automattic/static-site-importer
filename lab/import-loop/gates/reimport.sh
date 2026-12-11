#!/usr/bin/env bash
# Re-materialize a captured source as a Studio site with the Static Site
# Importer release and a candidate checkout. Studio serves the site; prints
# its URL on the last stdout line. `studio.sh site stop --path <site>` stops it,
# `studio.sh site delete --path <site>` drops it (retain.mjs).
# A site left in maintenance mode (<site>/.maintenance, or a home URL answering
# 503 with Retry-After) is refused: exit 1 with the receipt tail and a final
# `site_not_serving: <reason>` line on stderr.
#
# Usage: reimport.sh <php-transformer dir> <capture root> <site dir>
# Env: SSI_ZIP (Static Site Importer release zip),
#      SSI_SOURCE (optional: a candidate importer's sources, laid over the release's),
#      IMPORT_LOOP_BASE_PLUGINS (optional: a base import's plugins.json, below),
#      IMPORT_LOOP_STUDIO, IMPORT_LOOP_STUDIO_HOME, IMPORT_LOOP_WP_VERSION (studio.sh)
# The plugins the import leaves on the site, with their versions, are recorded
# in <site>/.studio-import/plugins.json ([{name, version}]). Given a base
# import's record as IMPORT_LOOP_BASE_PLUGINS, those exact versions are
# installed before the import, so the importer materializes them instead of
# wordpress.org's newest (a Jetpack release between the base and this import
# changes the served pages, #3788). A version that cannot be installed (a
# generated companion plugin) is named on stderr as dependency_pin_skipped.
# The site runs the loop's pinned WordPress version (studio.sh passes it to
# `site create --wp`), recorded in <site>/.studio-import/wordpress-version.
set -euo pipefail
transformer=$(cd "$1" && pwd); capture=$(cd "$2" && pwd -P); site=$3
here=$(cd "$(dirname "$0")" && pwd)
# Run as `bash`: a gate input need not keep the executable bit.
studio() { bash "$here/../studio.sh" "$@"; }
mkdir -p "$(dirname "$site")"; site="$(cd "$(dirname "$site")" && pwd)/$(basename "$site")"
work=$(mktemp -d); trap 'chmod -R u+w "$work" 2>/dev/null; rm -rf "$work"' EXIT

# The release, with the candidate transformer in its vendor slot. PSR-4 then
# resolves every transformer class from the candidate: drop the classmap
# entries that pin the bundled copy's files.
unzip -q "${SSI_ZIP:?}" -d "$work/zip"
ssi="$work/zip/static-site-importer"
# Overlay the candidate sources (repos.json `candidate.paths`). Keep the
# release vendor unless the candidate supplies different Composer inputs.
if [ -n "${SSI_SOURCE:-}" ]; then
  rebuild_vendor=0
  for entry in "$SSI_SOURCE"/*; do
    name=$(basename "$entry")
    case "$name" in
      composer.json|composer.lock)
        if cmp -s "$entry" "$ssi/$name"; then continue; fi
        rebuild_vendor=1 ;;
    esac
    rm -rf "${ssi:?}/$name"; cp -a "$entry" "$ssi/"
  done
  if [ "$rebuild_vendor" = 1 ]; then
    if [ ! -f "$SSI_SOURCE/composer.json" ] || [ ! -f "$SSI_SOURCE/composer.lock" ]; then
      echo 'Candidate dependency changes require both composer.json and composer.lock' >&2
      exit 1
    fi
    rm -rf "$ssi/vendor"
    # The replay needs the packages, not candidate-supplied Composer hooks.
    (cd "$ssi" && composer install --no-dev --no-interaction --no-progress --no-plugins --no-scripts) >&2
  fi
fi
slot="$ssi/vendor/automattic/blocks-engine-php-transformer"
rm -rf "$slot"; mkdir -p "$slot"
cp -a "$transformer/php-transformer.php" "$transformer/src" "$transformer/resources" "$transformer/VERSION" "$transformer/composer.json" "$slot/"
# `-i.bak` is the in-place form both GNU and BSD (macOS) sed accept.
sed -i.bak '/blocks-engine-php-transformer\/src\//d' "$ssi/vendor/composer/autoload_classmap.php" "$ssi/vendor/composer/autoload_static.php"
rm -f "$ssi/vendor/composer/autoload_classmap.php.bak" "$ssi/vendor/composer/autoload_static.php.bak"
(cd "$work/zip" && zip -qr "$work/static-site-importer.zip" static-site-importer)

# A gate input is a read-only snapshot: Studio imports a writable copy.
cp -R "$capture" "$work/capture"; chmod -R u+w "$work/capture"

# Keep the request beside its capture, outside the web root.
name=$(jq -r 'if (.title | type) == "string" and .title != "" then .title else "Imported Site" end' "$work/capture/capture-receipt.json")
jq -n --arg name "$name" '{operation:"apply", name:$name, activate:true, overwrite:true, materialize_dependencies:true, client_script_policy:"inert", retain_replay:true, source:{type:"files", ref:"request-bundle:capture"}}' > "$work/request.json"

# A site registered at this path before (an earlier run) is dropped first:
# Studio creates a site only in a new directory.
studio site delete --path "$site" --no-files > /dev/null 2>&1 || true
rm -rf "$site"

# Studio's --from enables isolated-preview scripts. Create a blank site and
# invoke the importer directly with its default inert policy instead.
# The site is created stopped and has WordPress background updates turned off
# (no-auto-updates.sh) before it first serves a request or runs the importer:
# a background core update would write <site>/.maintenance mid-import (#3748).
log="$work/receipt.log"
stop() { studio site stop --path "$site" > /dev/null 2>&1 || true; }
setup() {
  studio site create --path "$site" --start=false --skip-browser --skip-log-details &&
    bash "$here/../no-auto-updates.sh" "$site" &&
    studio wp --path="$site" plugin install "$work/static-site-importer.zip" --activate
}
if ! setup > "$log" 2>&1; then tail -c 2000 "$log" >&2; stop; exit 1; fi
if [ -n "${IMPORT_LOOP_BASE_PLUGINS:-}" ]; then
  while read -r plugin version; do
    studio wp --path="$site" plugin install "$plugin" --version="$version" --force < /dev/null >> "$log" 2>&1 ||
      echo "dependency_pin_skipped: $plugin $version" >&2
  done < <(jq -r '.[] | "\(.name) \(.version)"' "$IMPORT_LOOP_BASE_PLUGINS")
fi

# Only quality refusals can still be measured; other failures refuse the head.
imported=0
studio wp --path="$site" static-site-importer import --request="$work/request.json" >> "$log" 2>&1 || imported=$?
mkdir -p "$site/.studio-import"
cp "$log" "$site/.studio-import/receipt.log"
studio wp-version > "$site/.studio-import/wordpress-version"
studio wp --path="$site" plugin list --format=json --fields=name,version,status 2> /dev/null | sed -n '/^\[/,$p' |
  jq -c '[.[] | select((.status == "active" or .status == "inactive") and .name != "static-site-importer") | {name, version}]' \
  > "$site/.studio-import/plugins.json" || rm -f "$site/.studio-import/plugins.json"
log="$site/.studio-import/receipt.log"
if [ "$imported" != 0 ] && ! grep -q '"code":"static_site_importer_quality_failed"' "$log"; then
  tail -c 2000 "$log" >&2; stop; exit 1
fi

# A site left in maintenance mode imports "successfully" but serves only the
# Maintenance screen: refuse it, so nothing measures that screen as the import.
# `wp_maintenance()` answers 503 with Retry-After while <site>/.maintenance exists.
refuse() {
  tail -c 2000 "$log" >&2 || true
  stop
  echo "site_not_serving: $1 {\"code\":\"site_in_maintenance_mode\"}" >&2
  exit 1
}
[ -e "$site/.maintenance" ] && refuse "$site/.maintenance exists after import; every page would serve the Maintenance screen"
if [ "$imported" = 0 ]; then
  if ! { studio wp --path="$site" plugin deactivate static-site-importer --quiet &&
    studio wp --path="$site" plugin delete static-site-importer --quiet; } >&2; then stop; exit 1; fi
fi
studio site start --path "$site" --skip-browser --skip-log-details > /dev/null 2>&1 || true
url=$(studio site status --path "$site" --format json 2> /dev/null | sed -n '/^{/,$p' | jq -r '.siteUrl // empty' || true)
url=${url%/}
[ -n "$url" ] || { tail -c 2000 "$log" >&2; stop; echo "site_not_serving: Studio reports no URL for $site {\"code\":\"site_unreachable\"}" >&2; exit 1; }
[ -e "$site/.maintenance" ] && refuse "$site/.maintenance appeared once the site was served"
headers=$(curl -s -m 60 -o /dev/null -D - "$url/" 2>/dev/null | tr -d '\r' || true)
if [[ ${headers%%$'\n'*} =~ ^HTTP/[0-9.]+\ 503 ]] && grep -qi '^retry-after:' <<< "$headers"; then
  refuse "$url/ answers 503 with Retry-After (the WordPress Maintenance screen)"
fi
echo "$url"
