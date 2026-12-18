<?php
/**
 * A bound card image draws no WooCommerce sale badge the source card lacks.
 *
 * `woocommerce/product-image` defaults `showSaleBadge` to true, and the block
 * editor migrates any image without `showSaleBadge: false` into an image with
 * a nested `woocommerce/product-sale-badge` block. That inserts a child the
 * source never had, one block level below the image, and pushes a card that
 * mirrors a deep source tree past the editor's nesting budget. The source
 * card's own labels stay ordinary blocks, so the bound image opts out.
 */
require __DIR__ . '/support/site-plan-materializer-harness.inc';


require_once __DIR__ . '/fixtures/core-html-api.php';
$core = require __DIR__ . '/fixtures/wordpress-core-root.php';
foreach ( array( 'class-wp-block-processor.php', 'class-wp-block-parser-block.php', 'class-wp-block-parser-frame.php', 'class-wp-block-parser.php', 'block-template-utils.php' ) as $file ) {
	if ( is_file( $core . '/wp-includes/' . $file ) ) {
		require_once $core . '/wp-includes/' . $file;
	}
}
function parse_blocks( $markup ) { return ( new WP_Block_Parser() )->parse( $markup ); }
function serialize_block_attributes( $attrs ) { return json_encode( $attrs ); }
function serialize_block( $block ) {
	$content = '';
	$index = 0;
	foreach ( $block['innerContent'] as $piece ) {
		$content .= is_string( $piece ) ? $piece : serialize_block( $block['innerBlocks'][ $index++ ] );
	}
	if ( ! $block['blockName'] ) { return $content; }
	$name = preg_replace( '~^core/~', '', $block['blockName'] );
	$attrs = empty( $block['attrs'] ) ? '' : ' ' . serialize_block_attributes( $block['attrs'] );
	return '' === $content ? '<!-- wp:' . $name . $attrs . ' /-->' : '<!-- wp:' . $name . $attrs . ' -->' . $content . '<!-- /wp:' . $name . ' -->';
}
function serialize_blocks( $blocks ) { return implode( '', array_map( 'serialize_block', $blocks ) ); }
function register_block_type( $path ) {
	$metadata = json_decode( file_get_contents( $path . '/block.json' ), true );
	return WP_Block_Type_Registry::get_instance()->register( $metadata['name'], $metadata );
}

function wp_strip_all_tags( $text ) { return strip_tags( $text ); }
class WC_Product {}
function wc_attribute_taxonomy_id_by_name( $name ) { return 0; }
function wc_get_product( $id ) { return null; }

$dir   = __DIR__ . '/fixtures/product-card-image-no-sale-badge';
$files = array( array( 'path' => 'index.html', 'content' => file_get_contents( $dir . '/index.html' ) ) );
foreach ( array( 1, 2, 3 ) as $index ) {
	$files[] = array( 'path' => 'item-' . $index . '.png', 'content' => file_get_contents( $dir . '/item-' . $index . '.png' ) );
}
foreach ( array( 'add-to-cart-form', 'product-button', 'product-collection', 'product-image', 'product-price', 'product-template' ) as $name ) {
	WP_Block_Type_Registry::get_instance()->register( 'woocommerce/' . $name, array() );
}
foreach ( array( 'group', 'image', 'heading', 'paragraph', 'buttons', 'button', 'post-title' ) as $name ) {
	if ( ! WP_Block_Type_Registry::get_instance()->is_registered( 'core/' . $name ) ) {
		WP_Block_Type_Registry::get_instance()->register( 'core/' . $name, array() );
	}
}
$result = Static_Site_Importer_Theme_Generator::import_website_artifact(
	array(
		'entrypoint' => 'index.html',
		'files'      => $files,
	),
	array( 'slug' => 'product-card-image-no-sale-badge' )
);
$assert( ! is_wp_error( $result ), 'Import succeeds: ' . ( is_wp_error( $result ) ? $result->get_error_message() : '' ) );
$archive = get_theme_root() . '/product-card-image-no-sale-badge/templates/archive-product.html';
$assert( is_file( $archive ), 'The real build creates the product archive.' );
$images = array();
$find   = static function ( array $blocks, int $depth ) use ( &$find, &$images ): void {
	foreach ( $blocks as $block ) {
		if ( 'woocommerce/product-image' === ( $block['blockName'] ?? '' ) ) {
			$images[] = array( 'attrs' => $block['attrs'], 'depth' => $depth, 'children' => count( $block['innerBlocks'] ?? array() ) );
		}
		$find( $block['innerBlocks'] ?? array(), $depth + 1 );
	}
};
$find( parse_blocks( (string) file_get_contents( $archive ) ), 1 );
$assert( 1 === count( $images ), 'The card image slot becomes one WooCommerce product image: ' . json_encode( $images ) );
$image = $images[0] ?? array( 'attrs' => array(), 'depth' => 0, 'children' => 0 );
$assert( false === ( $image['attrs']['showSaleBadge'] ?? null ), 'The bound card image opts out of the WooCommerce sale badge: ' . json_encode( $image['attrs'] ) );
// The editor's migration adds the sale badge as a child block of any image
// without the opt-out; with it, the image stays the deepest block it was.
$editor_depth = $image['depth'] + max( $image['children'], false === ( $image['attrs']['showSaleBadge'] ?? null ) ? 0 : 1 );
$assert( $image['depth'] === $editor_depth, 'The editor adds no sale-badge level below the card image: depth ' . $image['depth'] . ' becomes ' . $editor_depth );
echo "PASS: product card image adds no sale badge level\n";
