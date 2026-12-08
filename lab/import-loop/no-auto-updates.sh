#!/usr/bin/env bash
# Turn off WordPress background updates (core, plugins, themes, translations)
# for the lifetime of a Studio site the loop creates, before anything else runs
# on it. A background core update writes <site>/.maintenance and leaves it when
# the site's server stops mid-update, and every page then serves the
# Maintenance screen (#3748). The switch is WordPress's own:
# AUTOMATIC_UPDATER_DISABLED, defined by an mu-plugin the loop owns, so
# WP_Automatic_Updater::is_disabled() and wp_is_auto_update_enabled_for_type()
# report updates off for every type.
#
# Usage: no-auto-updates.sh <site dir>
set -euo pipefail
site=${1:?usage: no-auto-updates.sh <site dir>}
dir="$site/wp-content/mu-plugins"
mkdir -p "$dir"
cat > "$dir/import-loop-no-auto-updates.php" <<'PHP'
<?php
/**
 * Plugin Name: Import loop: no background updates
 * Description: The import loop measures the site it created; WordPress must not update itself mid-measurement.
 */
if ( ! defined( 'AUTOMATIC_UPDATER_DISABLED' ) ) {
	define( 'AUTOMATIC_UPDATER_DISABLED', true );
}
PHP
