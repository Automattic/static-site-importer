<?php
/**
 * A new store prints prices the way the source's product pages write them.
 *
 * Run: php tests/smoke-woo-price-format.php
 *
 * @package StaticSiteImporter
 */
require __DIR__ . '/smoke-woo-product-attributes.php';
require_once __DIR__ . '/fixtures/core-html-api.php';
require_once __DIR__ . '/fixtures/core-block-parser.php';
ssi_test_require_core_block_parser( require __DIR__ . '/fixtures/wordpress-core-root.php' );
require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-entity-materializer-registry.php';
require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-whole-page-handoff.php';
require_once __DIR__ . '/fixtures/integration-modules.php';

function get_woocommerce_currencies(): array { return array( 'EUR' => 'Euro', 'USD' => 'US dollar' ); }
function get_woocommerce_currency_symbol( string $currency ): string { return 'EUR' === $currency ? '&euro;' : '&#36;'; }
function update_option( string $name, mixed $value ): bool { $GLOBALS['woo_test_options'][ $name ] = $value; return true; }
function wp_count_posts(): object { return (object) array( 'publish' => (string) ( count( $GLOBALS['products'] ) + $GLOBALS['other_products'] ), 'trash' => 0 ); }

$names = array( 'woocommerce_currency_pos', 'woocommerce_price_thousand_sep', 'woocommerce_price_decimal_sep', 'woocommerce_price_num_decimals' );
$left  = array( 'left', ',', '.', '2' );
// Import one product page per price text; report the store's settings afterwards.
$import = static function ( array $prices, array $options = array(), int $others = 0, string $currency = 'EUR' ) use ( $reset, $names, $left ): array {
	$reset();
	$GLOBALS['other_products']   = $others;
	$GLOBALS['woo_test_options'] = $options + array_combine( $names, $left );
	$rows                        = array();
	$documents                   = array();
	foreach ( $prices as $text => $price ) {
		$slug   = 'item-' . count( $rows );
		$source = array( 'source_path' => $slug . '.html', 'source_route' => '/' . $slug );
		$rows[] = $source + array( 'id' => $slug, 'name' => $slug, 'slug' => $slug, 'regular_price' => $price, 'currency' => $currency, 'whole_page_candidate' => 'blocks-engine/whole-page-candidate/v1' );
		$documents['catalog'][ $slug ] = $source + array( 'post_content' => '<!-- wp:paragraph --><p>' . $text . '</p><!-- /wp:paragraph --><!-- wp:paragraph --><p>Ships for €3.00</p><!-- /wp:paragraph -->' );
	}
	$report = Static_Site_Importer_Woo_Product_Seeder::seed( array( 'products' => $rows ), array( 'declaration_reconciliation_identity' => 'catalog', 'whole_page_documents' => $documents ) );
	$store  = array_map( static fn( string $name ): string => $GLOBALS['woo_test_options'][ $name ], $names );
	return array( $store, $report['price_format'], $report );
};

list( $store, $format, $report ) = $import( array( '7,50 €' => '7.50', "1\u{202f}234,00\u{a0}€" => '1234.00' ) );
$assert( array( 'right_space', ' ', ',', '2' ) === $store && 'set' === $format['status'], 'Prices written alike set the store format', array( $store, $format ) );
Static_Site_Importer_Woo_Product_Seeder::rollback( $report );
$assert( $left === array_map( static fn( string $name ): string => $GLOBALS['woo_test_options'][ $name ], $names ), 'Rollback restores the store format', $GLOBALS['woo_test_options'] );

foreach ( array(
	'separator the source never shows' => array( array( '7,50€' => '7.50' ), array( 'right', '.', ',', '2' ) ),
	'whole amounts keep two decimals'  => array( array( '€ 1.200' => '1200' ), array( 'left_space', '.', ',', '2' ) ),
	'amounts by currency code'         => array( array( 'EUR 7.50' => '7.50' ), array( 'left_space', ',', '.', '2' ) ),
) as $case => list( $prices, $expected ) ) {
	list( $store, $format ) = $import( $prices );
	$assert( $expected === $store && 'set' === $format['status'], $case, array( $store, $format ) );
}
foreach ( array(
	'conflicting_price_formats' => array( array( '7,50 €' => '7.50', '€8.00' => '8.00' ) ),
	'no_price_format'           => array( array( 'Our best offer' => '7.50' ) ),
	'existing_products'         => array( array( '7,50 €' => '7.50' ), array(), 1 ),
	'store_currency_kept'       => array( array( '7,50 €' => '7.50' ), array( 'woocommerce_currency' => 'GBP' ) ),
	'configured_price_format'   => array( array( '7,50 €' => '7.50' ), array( 'woocommerce_price_num_decimals' => '0' ) ),
) as $reason => $arguments ) {
	list( $store, $format ) = $import( ...$arguments );
	$assert( array( 'status' => 'kept', 'reason' => $reason ) === $format && array_slice( $left, 0, 3 ) === array_slice( $store, 0, 3 ), 'The store keeps its format: ' . $reason, array( $store, $format ) );
}
echo "PASS store price format\n";
