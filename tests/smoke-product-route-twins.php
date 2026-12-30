<?php
/** A second address of a product's page redirects to the product through the public import interface. */
require_once __DIR__ . '/fixtures/direct-import-harness.php';
require_once dirname( __DIR__ ) . '/includes/integrations/load.php';
require_once dirname( __DIR__ ) . '/includes/integrations/redirection/class-static-site-importer-redirection-materializer.php';
class WP {
	public string $matched_rule = '';
	public function parse_request() {}
	public function query_posts() {}
	public function handle_404() {}
}
class WP_Query {
	public function is_singular() { return false; }
	public function is_404() { return true; }
}
function get_permalink( $id ) { return 'https://native.test/' . ( $GLOBALS['ssi_test_links'][ $id ] ?? '' ); }
function home_url( $path = '' ) { return 'https://native.test' . $path; }
function wp_parse_url( $url, $component ) { return parse_url( $url, $component ); }
function get_posts( $args ) { return array(); }
function get_page_uri( $post ) { return ''; }
function sanitize_title_for_query( $value ) { return $value; }
function url_to_postid( $url ) { return 0; }
function redirect_canonical( $url, $redirect = true ) { return false; }
function redirect_guess_404_permalink() { return false; }
$assert = static function ( bool $ok, string $message ): void {
	if ( ! $ok ) { throw new RuntimeException( $message ); }
};
$token = static fn( string $seed ): string => '<form action="/cart" method="post"><input type="hidden" name="request-token" value="' . hash( 'sha256', $seed ) . '"><button>Add</button></form>';
$page  = static fn( string $canonical, string $body ): string => '<!doctype html><html><head><title>Shop</title><link rel="canonical" href="' . $canonical . '"></head><body><main>' . $body . '</main></body></html>';
$mug   = '<h1>Mug</h1><p>$8.00</p><p>Stoneware, 300 ml.</p><img src="/mug.png" alt="Mug">';
$bowl  = '<h1>Bowl 10/Box</h1><p>$20.00</p>';
$top   = '<div class="top">Top</div>';
$files = array(
	'index.html'                    => $page( '/index.html', '<h1>Store</h1><a href="/shop/kitchen/mug">Mug</a>' ),
	'shop/mug/index.html'           => $page( '/shop/mug/index.html', $mug . $token( 'a' ) . $top ),
	// Same page: another request token and another scroll state.
	'shop/kitchen/mug/index.html'   => $page( '/shop/mug/index.html', $mug . $token( 'b' ) . '<div class="top visible" data-blocks-engine-capture-viewport-entrance="1">Top</div>' ),
	'shop/bowl-10/box/index.html'   => $page( '/shop/bowl-10/box/index.html', $bowl ),
	// An absolute canonical on the captured site.
	'shop/table/bowl-10/box/index.html' => $page( 'https://shop.example/shop/bowl-10/box', $bowl ),
	// Kept: other text, another image, another choice, another site, and a canonical that is not a product.
	'shop/sale/mug/index.html'      => $page( '/shop/mug/index.html', str_replace( '300 ml', '300 ml, slightly chipped', $mug ) . $token( 'c' ) . $top ),
	'shop/photo/mug/index.html'     => $page( '/shop/mug/index.html', str_replace( 'mug.png', 'mug-blue.png', $mug ) . $token( 'd' ) . $top ),
	'shop/gift/mug/index.html'      => $page( '/shop/mug/index.html', $mug . str_replace( '<button>', '<input type="hidden" name="wrap" value="gift"><button>', $token( 'e' ) ) . $top ),
	'shop/partner/mug/index.html'   => $page( 'https://other.example/shop/mug', $mug . $token( 'f' ) . $top ),
	'about/index.html'              => $page( '/about/index.html', '<h1>About</h1>' ),
	'info/about/index.html'         => $page( '/about/index.html', '<h1>About</h1>' ),
);
$catalog = array(
	'schema'        => 'data-liberation/commerce-catalog/v1',
	'platform'      => 'generic',
	'complete'      => true,
	'product_count' => 2,
	'products'      => array(
		array( 'source_url' => 'https://shop.example/shop/mug', 'name' => 'Mug', 'slug' => 'mug', 'price' => '8.00', 'regular_price' => '8.00', 'currency' => 'USD', 'images' => array(), 'variants' => array(), 'available' => true ),
		array( 'source_url' => 'https://shop.example/shop/bowl-10/box', 'name' => 'Bowl 10/Box', 'slug' => 'bowl-10-box', 'price' => '20.00', 'regular_price' => '20.00', 'currency' => 'USD', 'images' => array(), 'variants' => array(), 'available' => true ),
	),
);
$import = static function ( bool $with_catalog ) use ( $files, $catalog, $assert ): array {
	$input = array();
	foreach ( $files as $path => $content ) {
		$input[] = array( 'path' => 'website/' . $path, 'content' => $content );
	}
	if ( $with_catalog ) {
		$input[] = array( 'path' => 'commerce-catalog.json', 'content' => json_encode( $catalog ) );
	}
	$result = ssi_harness_drive( array( 'operation' => 'apply', 'slug' => 'product-twins', 'source' => array( 'type' => 'files', 'files' => $input, 'metadata' => array( 'reports' => $with_catalog ? array( 'commerce-catalog.json' ) : array(), 'provenance' => array( 'source_url' => 'https://shop.example/' ) ) ) ) );
	$assert( ! empty( $result['success'] ), 'Import must complete: ' . json_encode( $result ) );
	return end( $GLOBALS['ssi_harness_imports'] );
};
try {
	$run     = $import( true );
	$sources = array_column( $run['plan']['pages'], 'source_path' );
	$copies  = array( 'website/shop/kitchen/mug/index.html', 'website/shop/table/bowl-10/box/index.html' );
	$kept    = array_values( array_diff( array_map( static fn( string $path ): string => 'website/' . $path, array_keys( $files ) ), $copies ) );
	$assert( array() === array_intersect( $copies, $sources ), 'A second address of a product must not become a page: ' . json_encode( $sources ) );
	$assert( array() === array_diff( $kept, $sources ), 'Every document with its own content must stay a page: ' . json_encode( array_values( array_diff( $kept, $sources ) ) ) );

	// WordPress gave the two product documents to products.
	$ids = array();
	foreach ( $sources as $index => $source ) {
		$ids[ $source ]                             = 100 + $index;
		$GLOBALS['ssi_test_links'][ 100 + $index ] = array( 'website/shop/mug/index.html' => 'product/mug/', 'website/shop/bowl-10/box/index.html' => 'product/bowl-10-box/' )[ $source ] ?? Static_Site_Importer_Source_Route::public_source_route( $source );
	}
	$routes = Static_Site_Importer_Redirection_Materializer::routes( array( 'plan' => $run['plan'], 'completed' => array( 'pages' => $ids ) ), $run['args'] );
	$assert( ! is_wp_error( $routes ), 'Redirect planning must succeed: ' . ( is_wp_error( $routes ) ? $routes->get_error_code() : '' ) );
	$to = static fn( string $from ): ?string => $routes[ $from ] ?? $routes[ $from . '/' ] ?? null;
	$assert( 'https://native.test/product/mug/' === $to( '/shop/kitchen/mug' ), 'The second address must redirect to the product: ' . json_encode( $routes ) );
	$assert( 'https://native.test/product/bowl-10-box/' === $to( '/shop/table/bowl-10/box' ), 'A split product route must redirect to the product: ' . json_encode( $routes ) );
	$assert( null === $to( '/shop/sale/mug' ) || ! str_contains( $to( '/shop/sale/mug' ), '/product/' ), 'A page with its own content must not redirect to the product.' );

	// A canonical link alone, without product evidence, changes nothing.
	$assert( array() === array_diff( $copies, array_column( $import( false )['plan']['pages'], 'source_path' ) ), 'Without a catalog every document stays a page.' );
} finally {
	ssi_harness_cleanup();
}
echo "Product route twins public import passed.\n";
