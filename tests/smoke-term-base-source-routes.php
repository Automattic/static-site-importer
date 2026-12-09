<?php
/**
 * Smoke test: source pages under the category or tag base keep their URLs.
 *
 * A static site can serve pages at `category/<slug>/` or `tag/<slug>/` with no
 * page at the base itself. The import flattens those pages and serves each one
 * at its exact source route. The base is not reserved: a term archive answers
 * only for an existing term, so a source route stays the imported page's unless
 * a term already owns it, which is reported instead.
 *
 * Run inside a disposable WordPress site with Static Site Importer available:
 * wp eval-file tests/smoke-term-base-source-routes.php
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
if ( ! class_exists( 'Static_Site_Importer_Theme_Generator', false ) ) {
	require_once $plugin_root . '/includes/class-static-site-importer-theme-generator.php';
}

$assertions = 0;
$failures   = array();

$assert = static function ( bool $condition, string $label, string $detail = '' ) use ( &$assertions, &$failures ): void {
	++$assertions;
	if ( ! $condition ) {
		$failures[] = 'FAIL [' . $label . ']' . ( '' !== $detail ? ': ' . $detail : '' );
	}
};

global $wp_rewrite;
$previous = array(
	'permalink_structure' => get_option( 'permalink_structure' ),
	'category_base'       => get_option( 'category_base' ),
	'tag_base'            => get_option( 'tag_base' ),
	'post_routes'         => get_option( 'static_site_importer_post_routes', null ),
);
$wp_rewrite->set_permalink_structure( '/%postname%/' );
$wp_rewrite->set_category_base( '' );
$wp_rewrite->set_tag_base( '' );
create_initial_taxonomies();
$wp_rewrite->extra_rules_top = array();
delete_option( 'static_site_importer_post_routes' );
flush_rewrite_rules( false );

// The query of the first rewrite rule WP::parse_request() would match.
$routed_query = static function ( string $path ): string {
	global $wp_rewrite;
	foreach ( (array) $wp_rewrite->wp_rewrite_rules() as $match => $query ) {
		if ( preg_match( '#^' . $match . '#', $path ) ) {
			return (string) $query;
		}
	}
	return '';
};

// A category that already has a published post owns its archive URL.
$term    = wp_insert_term( 'Ceramics', 'category', array( 'slug' => 'ceramics' ) );
$term_id = is_wp_error( $term ) ? (int) ( get_term_by( 'slug', 'ceramics', 'category' )->term_id ?? 0 ) : (int) $term['term_id'];
$post_id = wp_insert_post(
	array(
		'post_title'    => 'Ceramics post',
		'post_status'   => 'publish',
		'post_category' => array( $term_id ),
	)
);

$document = static fn( string $title ): string => '<!doctype html><html><head><meta charset="utf-8"><title>' . $title . '</title></head><body><main><h1>' . $title . '</h1><p>' . $title . ' body.</p></main></body></html>';
$files    = array(
	'index.html'                   => 'Home',
	'category/all-items/index.html' => 'All Items',
	'category/ceramics/index.html'  => 'Ceramics Listing',
	'tag/notes/index.html'          => 'Notes',
);
$result   = Static_Site_Importer_Theme_Generator::import_website_artifact(
	array(
		'schema' => 'blocks-engine/php-transformer/site-artifact/v1',
		'files'  => array_map(
			static fn( string $path, string $title ): array => array(
				'path'    => $path,
				'content' => $document( $title ),
			),
			array_keys( $files ),
			array_values( $files )
		),
	),
	array(
		'name'      => 'Term Base Source Routes',
		'slug'      => 'term-base-source-routes-smoke',
		'overwrite' => true,
		'activate'  => false,
	)
);

$assert( ! is_wp_error( $result ), 'import-succeeds', is_wp_error( $result ) ? $result->get_error_message() : '' );
if ( ! is_wp_error( $result ) ) {
	$routes      = (array) get_option( 'static_site_importer_post_routes', array() );
	$diagnostics = array();
	foreach ( $result['materialization_receipt']['diagnostics'] ?? array() as $diagnostic ) {
		if ( isset( $diagnostic['target_path'] ) && str_starts_with( (string) ( $diagnostic['reason_code'] ?? '' ), 'source_route_' ) ) {
			$diagnostics[ $diagnostic['target_path'] ] = $diagnostic['reason_code'];
		}
	}

	foreach ( array( '/category/all-items', '/tag/notes' ) as $route ) {
		$id = (int) array_search( $route, $routes, true );
		$assert( $id > 0 && 'page' === get_post_type( $id ), 'source-route-is-claimed-' . $route, (string) wp_json_encode( $routes ) );
		$assert( $id > 0 && 'index.php?page_id=' . $id === $routed_query( ltrim( $route, '/' ) . '/' ), 'source-route-serves-imported-page-' . $route, $routed_query( ltrim( $route, '/' ) . '/' ) );
		$assert( $id > 0 && $id === url_to_postid( home_url( $route . '/' ) ), 'source-url-resolves-to-page-' . $route );
		$assert( $id > 0 && home_url( $route . '/' ) === get_permalink( $id ), 'imported-page-keeps-source-permalink-' . $route, $id > 0 ? (string) get_permalink( $id ) : '' );
		$assert( ! isset( $diagnostics[ $route ] ), 'source-route-not-rejected-' . $route, (string) wp_json_encode( $diagnostics ) );
	}

	$assert( ! in_array( '/category/ceramics', $routes, true ), 'existing-term-route-is-not-claimed', (string) wp_json_encode( $routes ) );
	$assert( str_contains( $routed_query( 'category/ceramics/' ), 'category_name=' ), 'existing-term-archive-still-resolves', $routed_query( 'category/ceramics/' ) );
	$assert( 'source_route_occupied' === ( $diagnostics['/category/ceramics'] ?? null ), 'existing-term-route-is-reported', (string) wp_json_encode( $diagnostics ) );
}

wp_delete_post( (int) $post_id, true );
wp_delete_term( $term_id, 'category' );
$wp_rewrite->set_permalink_structure( (string) $previous['permalink_structure'] );
$wp_rewrite->set_category_base( (string) $previous['category_base'] );
$wp_rewrite->set_tag_base( (string) $previous['tag_base'] );
if ( null === $previous['post_routes'] ) {
	delete_option( 'static_site_importer_post_routes' );
} else {
	update_option( 'static_site_importer_post_routes', $previous['post_routes'] );
}
// The next request rebuilds the rules from the restored options.
delete_option( 'rewrite_rules' );

if ( ! empty( $failures ) ) {
	fwrite( STDERR, implode( "\n", $failures ) . "\n" );
	exit( 1 );
}

echo 'OK: term base source routes smoke passed (' . $assertions . " assertions)\n";
