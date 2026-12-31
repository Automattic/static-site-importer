<?php
/**
 * WordPress + WooCommerce regression: a store view (product, cart, checkout,
 * account) without its own captured document is served in a captured product's
 * document context.
 *
 * Run in a disposable WordPress site with WooCommerce active:
 * wp eval-file /path/to/static-site-importer/tests/smoke-woo-store-document-wp-eval.php
 *
 * @package StaticSiteImporter
 */

if ( ! class_exists( 'Static_Site_Importer_Product_Grid_Runtime' ) ) {
	require_once dirname( __DIR__ ) . '/includes/integrations/woocommerce/class-static-site-importer-product-grid-runtime.php';
}
Static_Site_Importer_Product_Grid_Runtime::register();

$created = array();
$product = static function ( string $name, string $identity = '' ) use ( &$created ): int {
	$item = new WC_Product_Simple();
	$item->set_name( $name );
	$item->set_status( 'publish' );
	$id        = $item->save();
	$created[] = $id;
	if ( '' !== $identity ) {
		update_post_meta( $id, '_blocks_engine_reconciliation_identity', $identity );
	}
	return $id;
};
$plain    = $product( 'Uncaptured product' );
$captured = $product( 'Captured product', str_repeat( 'a', 64 ) );
$later    = $product( 'Later captured product', str_repeat( 'b', 64 ) );
$page     = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Plain page' ) );

$document = static function ( int $queried ): int {
	$GLOBALS['wp_query']     = new WP_Query( 'page' === get_post_type( $queried ) ? array( 'page_id' => $queried ) : array( 'p' => $queried, 'post_type' => get_post_type( $queried ) ) );
	$GLOBALS['wp_the_query'] = $GLOBALS['wp_query'];
	return (int) apply_filters( 'blocks_engine_document_id', is_singular() ? get_queried_object_id() : 0 );
};
$failures = array();
foreach ( array(
	'uncaptured-product-uses-first-captured-product' => array( $plain, $captured ),
	'captured-product-keeps-its-own-document'        => array( $later, $later ),
	'cart-uses-first-captured-product'               => array( wc_get_page_id( 'cart' ), $captured ),
	'page-keeps-its-own-document'                    => array( $page, $page ),
) as $label => list( $queried, $expected ) ) {
	if ( $expected !== $document( $queried ) ) {
		$failures[] = $label;
	}
}
foreach ( $created as $id ) {
	wp_delete_post( $id, true );
}
wp_delete_post( $page, true );
delete_option( Static_Site_Importer_Product_Grid_Runtime::STORE_DOCUMENTS_OPTION ); // Deleting a captured product records it.
if ( $failures ) {
	throw new RuntimeException( 'FAIL: ' . implode( ', ', $failures ) );
}
echo "PASS: store document context\n";
