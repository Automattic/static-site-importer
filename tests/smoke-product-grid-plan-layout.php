<?php
/** Woo's native collection transport keeps its boxes and interactivity. */
// phpcs:ignoreFile -- Standalone Core and Woo fixture.

use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ListingQueryPresentation;

define( 'ABSPATH', dirname( __DIR__ ) . '/' );
require_once ABSPATH . 'vendor/autoload.php';
$wp_root = require __DIR__ . '/fixtures/wordpress-core-root.php';
require_once $wp_root . '/wp-includes/plugin.php';
if ( ! class_exists( 'WP_Block_Supports' ) ) {
	require_once $wp_root . '/wp-includes/class-wp-block-supports.php';
}
require_once __DIR__ . '/fixtures/core-block-parser.php';
ssi_test_require_core_block_parser( $wp_root );
function wp_json_encode( $value ) { return json_encode( $value ); }
require_once ABSPATH . 'includes/integrations/woocommerce/class-static-site-importer-woo-product-seeder.php';
require_once ABSPATH . 'includes/integrations/woocommerce/class-static-site-importer-product-grid-runtime.php';
Static_Site_Importer_Product_Grid_Runtime::register();

$assert = static function ( bool $ok, string $message ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
};
$classes = ListingQueryPresentation::COLLECTION_WRAPPERS;
$card = '<!-- wp:group {"tagName":"article","className":"cell"} --><article class="wp-block-group cell" data-source="a > b"><ul class="features"><li>Feature</li></ul><button>Add</button></article><!-- /wp:group -->';
foreach ( array( false, true ) as $inherit ) {
	if ( $inherit ) {
		$template = parse_blocks( Static_Site_Importer_Woo_Product_Seeder::product_template_markup( $card, $classes ) )[0];
	} else {
		$loop = parse_blocks( Static_Site_Importer_Woo_Product_Seeder::product_collection_block_markup( array( 101, 202 ), 2, 7, $card, $classes ) )[0];
		$assert( $classes['collection'] === $loop['attrs']['className'] && str_contains( $loop['innerContent'][0], $classes['collection'] ), 'Selected collection applies the root transport class' );
		$template = $loop['innerBlocks'][0];
	}
	$assert( $classes['items'] === $template['attrs']['className'], 'Both transports apply the list class' );
	$assert( $card === serialize_blocks( $template['innerBlocks'] ), 'The source card (including nested lists) is retained' );
	WP_Block_Supports::$block_to_render = $template;
	foreach ( array( 101, 202 ) as $id ) {
		$native = array( 'wc-block-product', 'post-' . $id, 'product', 'instock' );
		$item = apply_filters( 'post_class', $native, array( 'wc-block-product' ), $id );
		$assert( array_merge( $native, array( $classes['item'] ) ) === $item, 'Woo item box keeps its product classes' );
		$input = '<li class="' . implode( ' ', $item ) . '" data-wp-interactive="woocommerce/product-collection" data-wp-key="product-item-' . $id . '" data-wp-context=\'{"productId":' . $id . '}\'>' . $template['innerBlocks'][0]['innerHTML'] . '</li>';
		$assert( $input === apply_filters( 'render_block_woocommerce/product-collection', $input, $loop ?? array() ), 'Native wrapper HTML and interactivity are not rewritten' );
	}
	unset( $template['attrs']['metadata'] );
	WP_Block_Supports::$block_to_render = $template;
	$assert( $native === apply_filters( 'post_class', $native, array( 'wc-block-product' ), 202 ), 'An unrelated collection is unchanged' );
}
$css = ListingQueryPresentation::collectionCss( array( array( 'type' => 'product_grids', 'payload' => array( 'entities' => array( array( 'collection_layout' => array( 'wrapper_display' => 'contents', 'wrapper_classes' => $classes ) ) ) ) ) ), array() );
$assert( str_contains( $css, '.' . implode( ',.', $classes ) . '{display:contents!important;' ), 'The plan styles all three wrapper roles' );

echo "PASS product grid plan layout\n";
