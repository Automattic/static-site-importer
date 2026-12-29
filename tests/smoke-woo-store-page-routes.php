<?php
/**
 * Live coverage for store page and brand routes.
 *
 * A content index names the store's cart and account pages at their platform
 * routes (BigCommerce `/cart.php`, `/login.php`); links to them, and to the
 * conventional `/cart` and `/account`, reach WooCommerce's own pages. Brand
 * listing routes (`/brands/Dell.html`) reach the seeded `product_brand` archive,
 * and redirect there when visited.
 *
 * Run against an installed WordPress with WooCommerce active, either:
 * STATIC_SITE_IMPORTER_WP_ROOT=/path/to/site php tests/smoke-woo-store-page-routes.php
 * or: wp --path=/path/to/site eval-file tests/smoke-woo-store-page-routes.php
 *
 * @package StaticSiteImporter
 */

// phpcs:disable WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Standalone diagnostic serialization.

if ( ! function_exists( 'wc_get_page_id' ) ) {
	$ssi_wp_root = rtrim( (string) getenv( 'STATIC_SITE_IMPORTER_WP_ROOT' ), '/\\' );
	if ( ! is_readable( $ssi_wp_root . '/wp-load.php' ) || ! is_readable( $ssi_wp_root . '/wp-config.php' ) ) {
		fwrite( STDERR, "FAIL: Set STATIC_SITE_IMPORTER_WP_ROOT to an installed WordPress with WooCommerce active.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Standalone CLI failure report.
		exit( 1 );
	}
	$_SERVER['HTTP_HOST']   = $_SERVER['HTTP_HOST'] ?? 'localhost';
	$_SERVER['REQUEST_URI'] = $_SERVER['REQUEST_URI'] ?? '/';
	require $ssi_wp_root . '/wp-load.php';
}
if ( ! function_exists( 'wc_get_page_id' ) || wc_get_page_id( 'cart' ) <= 0 || wc_get_page_id( 'myaccount' ) <= 0 ) {
	fwrite( STDERR, "FAIL: WooCommerce with cart and account pages is not active.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Standalone CLI failure report.
	exit( 1 );
}
require_once dirname( __DIR__ ) . '/static-site-importer.php';

$index = Static_Site_Importer_Content_Index::extract(
	array(
		'files' => array(
			array(
				'path'    => 'content-index.json',
				'content' => wp_json_encode(
					array(
						'schema'         => 'data-liberation-agent/content-index/v1',
						'posts'          => array(),
						'terms'          => array(),
						'redirects'      => array(),
						'product_brands' => array(
							array(
								'name'         => 'SSI Smoke Brand',
								'source_route' => '/brands/SSI-Smoke.html',
							),
							array(
								'name'         => 'SSI Unseeded Brand',
								'source_route' => '/brands/SSI-Unseeded.html',
							),
						),
						'store_pages'    => array(
							array(
								'role'  => 'cart',
								'route' => '/cart.php',
							),
							array(
								'role'  => 'account',
								'route' => '/login.php',
							),
							array(
								'role'  => 'checkout',
								'route' => '/checkout.php',
							),
							array(
								'role'              => 'add_to_cart',
								'route'             => '/cart.php',
								'product_parameter' => 'product_id',
							),
						),
					)
				),
			),
		),
	)
);
if ( is_wp_error( $index ) ) {
	fwrite( STDERR, 'FAIL: content index rejected: ' . $index->get_error_code() . "\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Standalone CLI failure report.
	exit( 1 );
}

$brand = wp_insert_term( 'SSI Smoke Brand', 'product_brand' );
if ( is_wp_error( $brand ) ) {
	fwrite( STDERR, 'FAIL: brand term: ' . $brand->get_error_code() . "\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Standalone CLI failure report.
	exit( 1 );
}
$brand_unresolved = array();
$brand_links      = Static_Site_Importer_Route_Link_Rewriter::rewrite_route_references( '<a href="https://source.example/brands/SSI-Smoke.html">Smoke</a><a href="https://source.example/brands/SSI-Unseeded.html">Unseeded</a>', Static_Site_Importer_Woo_Routes::product_brand_routes( $index['product_brands'] ), $brand_unresolved, 'https://source.example/' );
$brand_archive    = wp_make_link_relative( (string) get_term_link( (int) $brand['term_id'], 'product_brand' ) );
$brand_redirects  = Static_Site_Importer_Redirection_Materializer::routes( array(), array( 'product_brands' => $index['product_brands'] ) );
wp_delete_term( (int) $brand['term_id'], 'product_brand' );
if ( array( '/brands/SSI-Smoke.html' => home_url( $brand_archive ) ) !== $brand_redirects ) {
	fwrite( STDERR, "FAIL: a seeded brand's old listing URL must redirect to its archive.\n" . wp_json_encode( $brand_redirects ) . "\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Standalone CLI failure report.
	exit( 1 );
}
if ( '<a href="' . $brand_archive . '">Smoke</a><a href="https://source.example/brands/SSI-Unseeded.html">Unseeded</a>' !== $brand_links ) {
	fwrite( STDERR, "FAIL: brand listing links must reach the seeded brand archive; unseeded brands stay as written.\n" . $brand_links . "\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Standalone CLI failure report.
	exit( 1 );
}

$cart       = wp_make_link_relative( (string) get_permalink( wc_get_page_id( 'cart' ) ) );
$account    = wp_make_link_relative( (string) get_permalink( wc_get_page_id( 'myaccount' ) ) );
$unresolved = array();
$linked     = Static_Site_Importer_Route_Link_Rewriter::rewrite_route_references(
	'<a href="https://source.example/cart.php">Cart</a><a href="https://source.example/login.php?from=header">Sign in</a><a href="/cart">Bag</a><a href="https://source.example/checkout.php">Checkout</a>',
	Static_Site_Importer_Woo_Routes::store_page_routes( $index['store_pages'] ),
	$unresolved,
	'https://source.example/'
);
$expected   = '<a href="' . $cart . '">Cart</a><a href="' . $account . '?from=header">Sign in</a><a href="' . $cart . '">Bag</a><a href="https://source.example/checkout.php">Checkout</a>';
if ( $expected !== $linked ) {
	fwrite( STDERR, "FAIL: store page links must reach the store's own pages; undeclared roles stay as written.\n" . $linked . "\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Standalone CLI failure report.
	exit( 1 );
}
// An add-to-cart link naming a seeded product by its source id adds that
// product; one naming an unseeded product still reaches the cart.
$seeded_product = array(
	'id'        => 4242,
	'source_id' => '77',
);
$add_routes     = Static_Site_Importer_Woo_Routes::add_to_cart_routes( $index['store_pages'], array( array( 'products' => array( $seeded_product ) ) ) );
$added          = Static_Site_Importer_Route_Link_Rewriter::rewrite_route_references(
	'<a href="https://source.example/cart.php?action=add&amp;product_id=77">Add</a><a href="/cart.php?action=add&amp;product_id=78">Add other</a>',
	$add_routes + Static_Site_Importer_Woo_Routes::store_page_routes( $index['store_pages'] ),
	$unresolved,
	'https://source.example/'
);
$expected   = '<a href="' . wp_make_link_relative( add_query_arg( 'add-to-cart', 4242, (string) get_permalink( wc_get_page_id( 'cart' ) ) ) ) . '">Add</a><a href="' . $cart . '?action=add&product_id=78">Add other</a>';
if ( $expected !== $added ) {
	fwrite( STDERR, "FAIL: add-to-cart links must add the seeded product named by its source id.\n" . $added . "\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Standalone CLI failure report.
	exit( 1 );
}

// WooCommerce names its pages before the import sets the site language: its own
// titles follow the language, an owner's title and every address stay, and a
// failed import puts the titles back.
$pages     = array_map( 'wc_get_page_id', array_combine( array( 'shop', 'cart', 'checkout', 'myaccount' ), array( 'shop', 'cart', 'checkout', 'myaccount' ) ) );
$read      = static fn( string $field ): array => array_map( static fn( int $id ): string => (string) get_post_field( $field, $id, 'raw' ), $pages );
$titles    = $read( 'post_title' );
$slugs     = $read( 'post_name' );
$pack      = WP_LANG_DIR . '/plugins/woocommerce-zz_ZZ.mo';
$mo        = new MO();
$from      = array(
	'shop'      => 'Shop',
	'cart'      => 'Cart',
	'checkout'  => 'Checkout',
	'myaccount' => 'Our members',
);
$expected  = array(
	'shop'      => 'Boutique',
	'cart'      => 'Panier',
	'checkout'  => 'Commande',
	'myaccount' => 'Our members',
);
foreach ( array_diff_key( $expected, array( 'myaccount' => '' ) ) + array( 'myaccount' => 'Mon compte' ) as $page => $translation ) {
	$mo->add_entry(
		array(
			'singular'     => 'myaccount' === $page ? 'My account' : $from[ $page ],
			'context'      => 'Page title',
			'translations' => array( $translation ),
		)
	);
}
wp_mkdir_p( dirname( $pack ) );
$mo->export_to_file( $pack );
$retitle = static function ( array $values ) use ( $pages ): void {
	foreach ( $values as $page => $title ) {
		wp_update_post(
			wp_slash(
				array(
					'ID'         => $pages[ $page ],
					'post_title' => $title,
				)
			)
		);
	}
};
$retitle( $from );
$state = array();
Static_Site_Importer_Woo_Routes::translate_page_titles( $state, 'zz_ZZ' );
$translated = $read( 'post_title' );
$addresses  = $read( 'post_name' );
Static_Site_Importer_Persistence_Journal::rollback( $state );
$restored = $read( 'post_title' );
wp_delete_file( $pack );
$retitle( $titles );
if ( $expected !== $translated || $slugs !== $addresses || $from !== $restored ) {
	fwrite( STDERR, "FAIL: WooCommerce's own page titles must follow the site language and roll back.\n" . wp_json_encode( array( $translated, $addresses, $restored ) ) . "\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Standalone CLI failure report.
	exit( 1 );
}
echo "PASS: store page and brand routes\n";
