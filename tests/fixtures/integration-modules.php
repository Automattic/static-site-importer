<?php
/**
 * Load the bundled modules in standalone tests without WordPress Core.
 *
 * @package StaticSiteImporter
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- Standalone WordPress hook stubs.

/**
 * Register a test filter at its WordPress priority.
 *
 * @param string   $hook     Filter name.
 * @param callable $callback Filter callback.
 * @param int      $priority Filter priority.
 */
function add_filter( string $hook, callable $callback, int $priority = 10 ): void {
	$GLOBALS['ssi_integration_test_filters'][ $hook ][ $priority ][] = $callback;
}

/**
 * Apply test filters in priority order.
 *
 * @param string $hook    Filter name.
 * @param mixed  $value   Value being filtered.
 * @param mixed  ...$args Additional filter arguments.
 * @return mixed Filtered value.
 */
function apply_filters( string $hook, mixed $value, mixed ...$args ): mixed {
	$filters = $GLOBALS['ssi_integration_test_filters'][ $hook ] ?? array();
	ksort( $filters, SORT_NUMERIC );
	foreach ( $filters as $callbacks ) {
		foreach ( $callbacks as $callback ) {
			$value = $callback( $value, ...$args );
		}
	}
	return $value;
}

require_once dirname( __DIR__, 2 ) . '/includes/integrations/load.php';
