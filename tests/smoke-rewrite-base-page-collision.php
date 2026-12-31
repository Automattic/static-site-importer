<?php
/**
 * Smoke test: imported pages under a core rewrite base stay reachable.
 *
 * Core's taxonomy rules also match a page at `category/<slug>` or `tag/<slug>`.
 * A visitor must get the imported page there, and an archive the site already
 * uses must keep its URL. Core keeps `author/`, so a page there is reported.
 *
 * Run with: node tools/run-wordpress-runtime-test.mjs tests/smoke-rewrite-base-page-collision.php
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
);

// Each case starts as a fresh request would: default bases, rules rebuilt.
$reset_rewrite = static function (): void {
	global $wp_rewrite;
	$wp_rewrite->set_permalink_structure( '/%postname%/' );
	$wp_rewrite->set_category_base( '' );
	$wp_rewrite->set_tag_base( '' );
	create_initial_taxonomies();
	$wp_rewrite->extra_rules_top = array();
	flush_rewrite_rules( false );
};

// What a visitor's request for a path loads: a page title, or an archive.
$loads = static function ( string $path ): string {
	$_SERVER['REQUEST_URI'] = '/' . $path . '/';
	$_SERVER['PHP_SELF']    = '/index.php';
	unset( $_SERVER['PATH_INFO'] );
	$request = new WP();
	$request->parse_request();
	$query = new WP_Query( $request->query_vars );
	return $query->is_page() ? (string) ( $query->posts[0]->post_title ?? '' ) : ( $query->is_archive() ? 'archive' : 'other' );
};

$document = static fn( string $title ): string => '<!doctype html><html><head><meta charset="utf-8"><title>' . $title . '</title></head><body><main><h1>' . $title . '</h1><p>' . $title . ' body.</p></main></body></html>';

$import = static function () use ( $document ) {
	$files = array( 'index.html' => 'Home', 'category/shop-all/index.html' => 'Shop All', 'category/shop-all/sub/index.html' => 'Shop Sub', 'tag/news/index.html' => 'News', 'author/jane/index.html' => 'Jane' );
	return Static_Site_Importer_Theme_Generator::import_website_artifact(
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
			'name'      => 'Rewrite Base Collision',
			'slug'      => 'rewrite-base-collision-smoke',
			'overwrite' => true,
			'activate'  => false,
		)
	);
};

$pages = array( 'category/shop-all' => 'Shop All', 'category/shop-all/sub' => 'Shop Sub', 'tag/news' => 'News' );

// A fresh site, then one whose category and tag archives are in use.
foreach ( array( 'fresh', 'in-use' ) as $case ) {
	$reset_rewrite();
	$post_id = 0;
	if ( 'in-use' === $case ) {
		$term    = wp_insert_term( 'Ceramics', 'category', array( 'slug' => 'ceramics' ) );
		$post_id = wp_insert_post( array( 'post_title' => 'Ceramics post', 'post_status' => 'publish', 'post_category' => array( (int) $term['term_id'] ), 'tags_input' => array( 'clay' ) ) );
	}
	$result = $import();
	$assert( ! is_wp_error( $result ), $case . '-import-succeeds', is_wp_error( $result ) ? $result->get_error_message() : '' );
	foreach ( $pages as $path => $title ) {
		$assert( $title === $loads( $path ), $case . '-visitor-gets-page-' . $path, $loads( $path ) );
	}
	$assert( str_contains( (string) wp_json_encode( $result, JSON_UNESCAPED_SLASHES ), 'source_route_reserved' ), $case . '-reserved-author-route-is-reported' );
	if ( $post_id ) {
		$assert( 'archive' === $loads( 'category/ceramics' ), 'category-in-use-keeps-its-archive-url', $loads( 'category/ceramics' ) );
		$assert( 'archive' === $loads( 'tag/clay' ), 'tag-in-use-keeps-its-archive-url', $loads( 'tag/clay' ) );
		wp_delete_post( $post_id, true );
		wp_delete_term( (int) $term['term_id'], 'category' );
	}
}

$wp_rewrite->set_permalink_structure( (string) $previous['permalink_structure'] );
$wp_rewrite->set_category_base( (string) $previous['category_base'] );
$wp_rewrite->set_tag_base( (string) $previous['tag_base'] );
// The next request rebuilds the rules from the restored options.
delete_option( 'rewrite_rules' );

if ( ! empty( $failures ) ) {
	fwrite( STDERR, implode( "\n", $failures ) . "\n" );
	exit( 1 );
}

echo 'OK: rewrite base page collision smoke passed (' . $assertions . " assertions)\n";
