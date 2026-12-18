<?php
/**
 * A card image sized to fill its source frame keeps that size on the bound
 * WooCommerce product image.
 *
 * The compiler sizes the image through core/image's native width and height;
 * the loop image must carry them, or WooCommerce's `height:auto` lets the
 * image overflow its frame.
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

$dir   = __DIR__ . '/fixtures/product-card-image-fill';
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
	array( 'slug' => 'product-card-image-fill' )
);
$assert( ! is_wp_error( $result ), 'Import succeeds: ' . ( is_wp_error( $result ) ? $result->get_error_message() : '' ) );
$archive = get_theme_root() . '/product-card-image-fill/templates/archive-product.html';
$assert( is_file( $archive ), 'The real build creates the product archive.' );
$images = array();
$find   = static function ( array $blocks ) use ( &$find, &$images ): void {
	foreach ( $blocks as $block ) {
		if ( 'woocommerce/product-image' === ( $block['blockName'] ?? '' ) ) {
			$images[] = $block['attrs'];
		}
		$find( $block['innerBlocks'] ?? array() );
	}
};
$find( parse_blocks( (string) file_get_contents( $archive ) ) );
$assert( 1 === count( $images ), 'The card image slot becomes one WooCommerce product image: ' . json_encode( $images ) );
$image = $images[0] ?? array();
$assert( '100%' === ( $image['width'] ?? null ) && '100%' === ( $image['height'] ?? null ), 'The product image keeps the source image size inside its frame: ' . json_encode( $image ) );
$assert( 'contain' === ( $image['scale'] ?? null ), 'The product image keeps the source object-fit: ' . json_encode( $image ) );
echo "PASS: product card image fills its source frame\n";
