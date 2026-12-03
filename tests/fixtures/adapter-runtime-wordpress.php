<?php
/**
 * Record bootstrap hook registrations without running WordPress.
 *
 * @package StaticSiteImporter
 */

define( 'ABSPATH', __DIR__ . '/' );

$GLOBALS['ssi_runtime_hooks'] = array();

function plugin_dir_path( string $file ): string {
	return dirname( $file ) . '/';
}

function plugin_dir_url( string $file ): string {
	return 'https://example.test/plugins/' . basename( dirname( $file ) ) . '/';
}

function register_deactivation_hook( string $file, callable $callback ): void {}

function add_action( string $hook, $callback, int $priority = 10, int $accepted_args = 1 ): void {
	add_filter( $hook, $callback, $priority, $accepted_args );
}

function add_filter( string $hook, $callback, int $priority = 10, int $accepted_args = 1 ): void {
	$GLOBALS['ssi_runtime_hooks'][]                         = array( $hook, $callback instanceof Closure ? 'closure' : $callback, $priority, $accepted_args );
	$GLOBALS['ssi_runtime_filters'][ $hook ][ $priority ][] = $callback;
}

function apply_filters( string $hook, mixed $value ): mixed {
	$filters = $GLOBALS['ssi_runtime_filters'][ $hook ] ?? array();
	ksort( $filters );
	foreach ( $filters as $callbacks ) {
		foreach ( $callbacks as $callback ) {
			$value = $callback( $value );
		}
	}
	return $value;
}

function wp_json_encode( $value, int $flags = 0 ): string|false {
	return json_encode( $value, $flags ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- WordPress API stub.
}

function sanitize_title( string $value ): string {
	return trim( (string) preg_replace( '/[^a-z0-9]+/', '-', strtolower( $value ) ), '-' );
}

function is_wp_error( $value ): bool {
	return $value instanceof WP_Error;
}

function doing_action( string $hook ): bool {
	unset( $hook );
	return false;
}

function did_action( string $hook ): int {
	unset( $hook );
	return 0;
}
