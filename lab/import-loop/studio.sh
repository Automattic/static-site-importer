#!/usr/bin/env bash
# The loop's Studio CLI: every import-loop site is a Studio site, and every
# loop step reaches it through this script (`studio.sh wp --path=<site> …`,
# `studio.sh site create …`), never through a global `studio`.
#
# The binary is the wp-studio release tools.sh installed into <checkout>/.studio-cli
# (by hand: `npm install --prefix .studio-cli wp-studio@latest`), or
# IMPORT_LOOP_STUDIO: an executable, or a Studio CLI entry (`…/main.mjs`) run with node.
#
# Studio keeps its config and site registry under $HOME/.studio. Loop steps and
# Cook gates run under private HOMEs, so Studio runs with HOME set to one
# directory every loop process of this account shares: IMPORT_LOOP_STUDIO_HOME,
# by default <the account's home>/.import-loop-studio (read from the password
# database, not $HOME). `studio wp --path=<site>` then finds every loop site.
#
# Every loop site runs one pinned WordPress version, never Studio's moving
# `latest`: `site create` gets `--wp <version>` unless the caller passes its own.
# The version is IMPORT_LOOP_WP_VERSION (the loop's `wp_version` input), or,
# when that is empty, loop.json's `wp_version` default: the one place the pin
# lives. `studio.sh wp-version` prints the version a site created now gets.
#
# Loop sites whose directory was removed without `site delete` stay registered,
# and their PHP servers keep running. Before every `site create` or `site start`,
# studio.sh reaps them: it reads `site list --format json` and unregisters every
# site whose `path` is no longer a directory with one `site delete --no-files`,
# which also stops its server. Sites whose directory exists are left alone. A
# failed reap is ignored; it never blocks the create or start that triggered it.
set -euo pipefail
here=$(cd "$(dirname "$0")" && pwd)
wp_version() {
  local version=${IMPORT_LOOP_WP_VERSION:-} loop
  if [ -z "$version" ]; then
    loop=$(< "$here/loop.json")
    [[ $loop =~ \"wp_version\"[^}]*\"default\":[[:space:]]*\"([^\"]*)\" ]] && version=${BASH_REMATCH[1]}
  fi
  [ -n "$version" ] || { echo "wp_version_missing: set IMPORT_LOOP_WP_VERSION or loop.json's wp_version default" >&2; return 2; }
  echo "$version"
}
if [ "${1:-}" = wp-version ]; then wp_version; exit; fi
if [ "${1:-}" = site ] && [ "${2:-}" = create ]; then
  pinned=1
  for arg in "$@"; do case $arg in --wp | --wp=*) pinned=0 ;; esac; done
  if [ "$pinned" = 1 ]; then version=$(wp_version); set -- "$@" --wp "$version"; fi
fi
bin=${IMPORT_LOOP_STUDIO:-$here/../../.studio-cli/node_modules/wp-studio/dist/cli/main.mjs}
[ -e "$bin" ] || { echo "studio_missing: no Studio CLI at $bin; run tools.sh, or npm install --prefix $(cd "$here/../.." && pwd)/.studio-cli wp-studio@latest, or set IMPORT_LOOP_STUDIO" >&2; exit 127; }
home=${IMPORT_LOOP_STUDIO_HOME:-$(node -p 'require("os").userInfo().homedir')/.import-loop-studio}
mkdir -p "$home"
# Studio (including its PHP server and WP-CLI) never needs GitHub auth.
while IFS= read -r key; do
  case "$key" in GH_* | GITHUB_TOKEN | GITHUB_ENTERPRISE_TOKEN | XDG_CONFIG_HOME) unset "$key" ;; esac
done < <(compgen -e)
export HOME=$home
studio() {
  case $bin in
    *.mjs | *.js) node "$bin" "$@" ;;
    *) "$bin" "$@" ;;
  esac
}
reap() {
  local listing gone=()
  listing=$(studio site list --format json 2> /dev/null) || return 0
  mapfile -t gone < <(node -e '
    const fs = require("fs");
    const text = fs.readFileSync(0, "utf8");
    const sites = JSON.parse(text.slice(text.indexOf("[")));
    for (const site of sites) {
      const path = site && site.path;
      if (typeof path !== "string" || path === "" || path.includes("\n")) continue;
      let dir = false;
      try { dir = fs.statSync(path).isDirectory(); } catch {}
      if (!dir) console.log(path);
    }' <<< "$listing" 2> /dev/null) || return 0
  [ "${#gone[@]}" -gt 0 ] || return 0
  studio site delete --no-files "${gone[@]}" > /dev/null 2>&1 < /dev/null || return 0
}
if [ "${1:-}" = site ] && { [ "${2:-}" = create ] || [ "${2:-}" = start ]; }; then reap || true; fi
case $bin in
  *.mjs | *.js) exec node "$bin" "$@" ;;
  *) exec "$bin" "$@" ;;
esac
