<?php
/**
 * Smoke test: private/loopback URLs are rejected through the unified import
 * ability with the same SSRF error codes the URL fetcher uses directly.
 *
 * Run inside a WordPress site:
 * wp eval-file tests/smoke-rest-url-import-private-ip.php
 *
 * @package StaticSiteImporter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit( 1 );
}

$plugin_root = dirname( __DIR__ );
if ( ! defined( 'STATIC_SITE_IMPORTER_PATH' ) && is_readable( $plugin_root . '/static-site-importer.php' ) ) {
	require_once $plugin_root . '/static-site-importer.php';
}

$assertions = 0;
$failures   = array();
$assert     = static function ( bool $condition, string $label, string $detail = '' ) use ( &$assertions, &$failures ): void {
	++$assertions;
	if ( ! $condition ) {
		$failures[] = 'FAIL [' . $label . ']' . ( '' !== $detail ? ': ' . $detail : '' );
	}
};

add_filter( 'static_site_importer_can_manage_imports', '__return_true' );

do_action( 'rest_api_init' );

foreach ( array(
	'https://127.0.0.1/' => 'static_site_importer_url_private_ip',
	'https://localhost/' => 'static_site_importer_url_host',
) as $url => $code ) {
	$request = new WP_REST_Request( 'POST', '/static-site-importer/v1/imports' );
	$request->set_header( 'content-type', 'application/json' );
	$request->set_body( wp_json_encode( array( 'source' => array( 'url' => $url ) ) ) );
	$body = rest_get_server()->dispatch( $request )->get_data();
	$assert( false === ( $body['success'] ?? null ) && $code === ( $body['error']['code'] ?? '' ), 'refuses-' . $url, wp_json_encode( $body ) );
}

if ( ! empty( $failures ) ) {
	fwrite( STDERR, implode( "\n", $failures ) . "\n" );
	exit( 1 );
}

echo sprintf( "REST URL import private-IP smoke passed (%d assertions).\n", $assertions );
