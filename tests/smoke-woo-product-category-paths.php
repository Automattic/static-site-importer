<?php
/**
 * Live coverage for hierarchical product categories.
 *
 * Same-named categories under different parents ("SAS" under two drive
 * brands) stay distinct terms, and a category listing maps onto the one its
 * products were seeded into.
 *
 * Run against an installed WordPress with WooCommerce active, either:
 * STATIC_SITE_IMPORTER_WP_ROOT=/path/to/site php tests/smoke-woo-product-category-paths.php
 * or: wp --path=/path/to/site eval-file tests/smoke-woo-product-category-paths.php
 *
 * @package StaticSiteImporter
 */

// phpcs:disable WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Standalone diagnostic serialization.

if ( ! function_exists( 'wp_insert_term' ) ) {
	$ssi_wp_root = rtrim( (string) getenv( 'STATIC_SITE_IMPORTER_WP_ROOT' ), '/\\' );
	if ( ! is_readable( $ssi_wp_root . '/wp-load.php' ) || ! is_readable( $ssi_wp_root . '/wp-config.php' ) ) {
		fwrite( STDERR, "FAIL: Set STATIC_SITE_IMPORTER_WP_ROOT to an installed WordPress with WooCommerce active.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Standalone CLI failure report.
		exit( 1 );
	}
	$_SERVER['HTTP_HOST']   = $_SERVER['HTTP_HOST'] ?? 'localhost';
	$_SERVER['REQUEST_URI'] = $_SERVER['REQUEST_URI'] ?? '/';
	require $ssi_wp_root . '/wp-load.php';
}
if ( ! class_exists( 'WC_Product_Simple' ) ) {
	fwrite( STDERR, "FAIL: WooCommerce is not active.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Standalone CLI failure report.
	exit( 1 );
}
if ( ! class_exists( 'Static_Site_Importer_Woo_Product_Seeder' ) ) {
	require dirname( __DIR__ ) . '/static-site-importer.php';
}

$failures = array();
$assert   = static function ( bool $condition, string $label, string $detail = '' ) use ( &$failures ): void {
	if ( ! $condition ) {
		$failures[] = 'FAIL [' . $label . ']' . ( '' !== $detail ? ': ' . $detail : '' );
	}
};

$run   = substr( md5( (string) microtime( true ) ), 0, 8 );
$root  = 'Drives ' . $run;
$row   = static fn( string $slug, string $brand ): array => array(
	'name'           => $brand . ' SAS drive ' . $run,
	'slug'           => $slug . '-' . $run,
	'regular_price'  => '10.00',
	'category'       => 'SAS',
	'category_paths' => array( array( $root, $brand, 'SAS' ) ),
);
$report = Static_Site_Importer_Woo_Product_Seeder::seed( array( 'products' => array( $row( 'hp', 'HP' ), $row( 'dell', 'Dell' ) ) ) );
$ids    = array_column( $report['products'] ?? array(), 'id', 'slug' );
$sas    = static function ( int $product_id ): ?WP_Term {
	foreach ( wp_get_post_terms( $product_id, 'product_cat' ) as $term ) {
		if ( 'SAS' === $term->name ) {
			return $term;
		}
	}
	return null;
};
$hp     = $sas( (int) ( $ids[ 'hp-' . $run ] ?? 0 ) );
$dell   = $sas( (int) ( $ids[ 'dell-' . $run ] ?? 0 ) );
$assert( $hp instanceof WP_Term && $dell instanceof WP_Term && $hp->term_id !== $dell->term_id, 'same-named-categories-under-different-parents-stay-distinct', (string) json_encode( $report ) );
if ( $hp instanceof WP_Term && $dell instanceof WP_Term ) {
	$hp_brand   = get_term( $hp->parent, 'product_cat' );
	$dell_brand = get_term( $dell->parent, 'product_cat' );
	$assert( 'HP' === $hp_brand->name && 'Dell' === $dell_brand->name && $hp_brand->parent === $dell_brand->parent && $root === get_term( $hp_brand->parent, 'product_cat' )->name, 'each-path-nests-under-one-shared-root' );
	$assert( 1 === count( get_terms( array( 'taxonomy' => 'product_cat', 'name' => $root, 'hide_empty' => false ) ) ), 'the-shared-root-is-created-once' );
	$assert( has_term( $hp_brand->term_id, 'product_cat', (int) $ids[ 'hp-' . $run ] ), 'products-join-every-category-along-their-path' );

	// A category route without a captured page links to its seeded archive; an unseeded trail stays unresolved.
	$category_routes = Static_Site_Importer_Site_Plan_Persistence::product_category_routes(
		array(
			array(
				'path'         => array( $root, 'Dell', 'SAS' ),
				'source_route' => '/shop/drives/dell/sas/',
			),
			array(
				'path'         => array( $root, 'Lenovo', 'SAS' ),
				'source_route' => '/shop/drives/lenovo/sas/',
			),
		)
	);
	$unresolved      = array();
	$linked          = Static_Site_Importer_Site_Plan_Persistence::rewrite_route_references( '<a href="https://source.example/shop/drives/dell/sas/">Dell SAS</a><a href="https://source.example/shop/drives/lenovo/sas/">Lenovo SAS</a>', $category_routes, $unresolved, 'https://source.example/' );
	$dell_archive    = wp_make_link_relative( get_term_link( $dell->term_id, 'product_cat' ) );
	$assert( str_contains( $linked, 'href="' . $dell_archive . '"' ) && str_contains( $linked, 'https://source.example/shop/drives/lenovo/sas/' ), 'category-source-routes-link-to-their-seeded-archive', $linked );

	// The Dell SAS listing maps onto Dell's SAS, not the first "SAS" seeded.
	$listing = array(
		'source_path' => 'dell-sas.html',
		'selector'    => 'main',
		// Listings are named after their page title; the slug names the category.
		'category'    => array(
			'name' => 'Drives - Dell - SAS',
			'slug' => 'sas',
		),
		'grid'        => array( 'items' => array( array( 'product' => 'dell-' . $run ) ) ),
	);
	$listed  = Static_Site_Importer_Woo_Product_Listing_Materializer::materialize( array( 'product_listings' => array( $listing ) ) );
	$mapped  = $listed['product_listings'][0] ?? array();
	$assert( $dell->term_id === (int) ( $mapped['term_id'] ?? 0 ) && empty( $mapped['term_created'] ), 'listing-maps-onto-its-own-same-named-category', (string) json_encode( $mapped ) );

	// A de-duplicated source slug names no category; the listing still maps
	// onto the most specific category its products share.
	$listing['category']['slug'] = 'sas-1';
	$deduped                     = Static_Site_Importer_Woo_Product_Listing_Materializer::materialize( array( 'product_listings' => array( $listing ) ) );
	$mapped                      = $deduped['product_listings'][0] ?? array();
	$assert( $dell->term_id === (int) ( $mapped['term_id'] ?? 0 ) && empty( $mapped['term_created'] ), 'unnamed-listing-maps-onto-its-products-most-specific-category', (string) json_encode( $mapped ) );
	Static_Site_Importer_Woo_Product_Listing_Materializer::rollback( $deduped );
}

$rolled = Static_Site_Importer_Woo_Product_Seeder::rollback( $report );
$assert( array() === get_terms( array( 'taxonomy' => 'product_cat', 'name' => $root, 'hide_empty' => false ) ), 'rollback-removes-the-created-hierarchy', (string) json_encode( $rolled ) );

if ( array() !== $failures ) {
	fwrite( STDERR, implode( "\n", $failures ) . "\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Standalone CLI failure report.
	exit( 1 );
}
echo "Woo product category paths smoke passed.\n";
