#!/usr/bin/env bash
# Turn WordPress development mode off on an imported Studio site, before
# anything measures it (#4259). Studio defines WP_DEVELOPMENT_MODE as 'theme'
# in wp-config.php when the constant is undefined, and WordPress then merges
# theme.json again for nearly every block: twice the cost of a page a visitor
# gets. Studio keeps a defined constant, so '' survives a stop and start.
#
# Run it after the import, which writes theme files: cached theme file data
# (patterns, templates) is cleared first, and the constant is set last, so a
# switched site is always a cleared one and is left alone.
# A site that cannot be switched exits 1 with a `development_mode_not_switched:`
# line on stderr.
#
# Usage: development-mode-off.sh <site dir>
set -euo pipefail
site=${1:?usage: development-mode-off.sh <site dir>}
here=$(cd "$(dirname "$0")" && pwd)
wp() { bash "$here/studio.sh" wp --path="$site" "$@" < /dev/null; }
# The constant as JSON, after any progress Studio prints; an undefined one has none.
off() { [ "$(wp config get WP_DEVELOPMENT_MODE --type=constant --format=json 2> /dev/null | tail -n 1)" = '""' ]; }
if off; then exit 0; fi
if ! { wp eval 'wp_clean_themes_cache( false );' && wp config set WP_DEVELOPMENT_MODE '' --type=constant; } >&2 || ! off; then
  echo "development_mode_not_switched: $site does not run with WP_DEVELOPMENT_MODE '' {\"code\":\"development_mode_not_switched\"}" >&2
  exit 1
fi
