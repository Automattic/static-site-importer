<?php
/**
 * WordPress + WooCommerce regression: a product that took over a captured
 * page's source route is served in that page's document context, and so are
 * the store views that borrow a product's context.
 *
 * The importer seeds a product with the source route of a captured page and
 * redirects that route to the product's permalink. The captured page keeps the
 * document identity the theme scopes its design to, so the served product view
 * must name that page through `blocks_engine_document_id`.
 *
 * Run in a disposable WordPress site with WooCommerce active:
 * wp eval-file /path/to/static-site-importer/tests/smoke-woo-product-source-page-document-wp-eval.php
 *
 * @package StaticSiteImporter
 */

if ( ! class_exists( 'Static_Site_Importer_Product_Grid_Runtime' ) ) {
	require_once dirname( __DIR__ ) . '/includes/integrations/woocommerce/class-static-site-importer-product-grid-runtime.php';
}
Static_Site_Importer_Product_Grid_Runtime::register();

$created = array();
$page    = static function ( string $title, string $source_route = '', string $identity = '', string $status = 'publish' ) use ( &$created ): int {
	$id        = wp_insert_post(
		array(
			'post_type'   => 'page',
			'post_status' => $status,
			'post_title'  => $title,
		)
	);
	$created[] = $id;
	if ( '' !== $source_route ) {
		update_post_meta( $id, '_static_site_importer_source_route', $source_route );
	}
	if ( '' !== $identity ) {
		update_post_meta( $id, '_blocks_engine_reconciliation_identity', $identity );
	}
	return $id;
};
$product = static function ( string $name, string $source_route ) use ( &$created ): int {
	$item = new WC_Product_Simple();
	$item->set_name( $name );
	$item->set_status( 'publish' );
	$item->update_meta_data( '_static_site_importer_source_route', $source_route );
	$id        = $item->save();
	$created[] = $id;
	return $id;
};

// Captured pages keep the public source path the importer records.
$widget_page = $page( 'Widget', 'catalog/widget/index.html', str_repeat( 'a', 64 ) );
$gadget_page = $page( 'Gadget', 'catalog/gadget.html', str_repeat( 'b', 64 ) );
$draft_page  = $page( 'Retired', 'catalog/retired/index.html', str_repeat( 'c', 64 ), 'draft' );
$plain_page  = $page( 'Plain page' );
// Seeded products keep the source route the catalog named.
$uncaptured = $product( 'Uncaptured product', '/catalog/no-such-page' );
$widget     = $product( 'Widget', '/catalog/widget' );
$gadget     = $product( 'Gadget', '/catalog/gadget/' );
$retired    = $product( 'Retired', '/catalog/retired' );

$document = static function ( int $queried ): int {
	$GLOBALS['wp_query']     = new WP_Query( 'page' === get_post_type( $queried ) ? array( 'page_id' => $queried ) : array( 'p' => $queried, 'post_type' => get_post_type( $queried ) ) );
	$GLOBALS['wp_the_query'] = $GLOBALS['wp_query'];
	return (int) apply_filters( 'blocks_engine_document_id', is_singular() ? get_queried_object_id() : 0 );
};
$failures = array();
foreach ( array(
	'product-uses-its-source-page'                     => array( $widget, $widget_page ),
	'product-matches-an-html-source-page'              => array( $gadget, $gadget_page ),
	'uncaptured-product-uses-first-product-source-page' => array( $uncaptured, $widget_page ),
	'unpublished-source-page-is-not-a-document'        => array( $retired, $widget_page ),
	'cart-uses-first-product-source-page'              => array( wc_get_page_id( 'cart' ), $widget_page ),
	'source-page-keeps-its-own-document'               => array( $widget_page, $widget_page ),
	'page-keeps-its-own-document'                      => array( $plain_page, $plain_page ),
) as $label => list( $queried, $expected ) ) {
	$actual = $document( $queried );
	if ( $expected !== $actual ) {
		$failures[] = $label . " (expected {$expected}, got {$actual})";
	}
}
foreach ( $created as $id ) {
	wp_delete_post( $id, true );
}
unset( $draft_page );
if ( $failures ) {
	throw new RuntimeException( 'FAIL: ' . implode( ', ', $failures ) );
}
echo "PASS: product source page document context\n";
