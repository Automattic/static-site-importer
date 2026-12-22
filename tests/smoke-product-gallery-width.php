<?php
$core = require __DIR__ . '/fixtures/wordpress-core-root.php';
define( 'ABSPATH', $core . '/' );
define( 'WPINC', 'wp-includes' );
require ABSPATH . 'wp-includes/plugin.php';
require ABSPATH . 'wp-includes/functions.php';
require ABSPATH . 'wp-includes/class-wp-block-supports.php';
require ABSPATH . 'wp-includes/block-supports/layout.php';
require __DIR__ . '/fixtures/core-html-api.php';
require __DIR__ . '/fixtures/core-block-parser.php';
ssi_test_require_core_block_parser( $core );
require dirname( __DIR__ ) . '/includes/integrations/woocommerce/class-static-site-importer-product-field-blocks.php';

$placement = array(
	'layout'  => array( 'columnStart' => 2, 'columnSpan' => 3 ),
	'@tablet' => array( 'layout' => array( 'columnSpan' => 6 ) ),
	'@mobile' => array( 'layout' => array( 'columnSpan' => 12 ) ),
);
$style = $placement;
$style['@tablet']['color'] = array( 'text' => '#333333' );
$source = '<!-- wp:image {"className":"frame","style":' . wp_json_encode( $style ) . '} --><figure class="frame"><img src="photo.jpg"></figure><!-- /wp:image -->';
$overlays = array();
$bound = Static_Site_Importer_Product_Field_Blocks::bind_document( $source, array( 'image' => 'photo.jpg' ), $overlays );
$frame = parse_blocks( $bound )[0];
$gallery = $frame['innerBlocks'][0] ?? array();
$overlay = $overlays[0] ?? array();
$scope = $overlay['className'] ?? '';
if ( $placement !== ( $frame['attrs']['style'] ?? null ) ||
	array( '@tablet' => array( 'color' => $style['@tablet']['color'] ) ) !== ( $gallery['attrs']['style'] ?? null ) ) {
	throw new RuntimeException( 'Keep grid placement on the direct grid child and unrelated styles on the photo.' );
}
if ( 'core/group' !== $frame['blockName'] || 'frame' !== $frame['attrs']['className'] ||
	'<div class="wp-block-group frame">' !== $frame['innerContent'][0] ||
	'woocommerce/product-image-gallery' !== ( $gallery['blockName'] ?? null ) ||
	! $scope || $scope !== $gallery['attrs']['className'] ||
	'.' . $scope . '.' . $scope . '{width:100% !important;max-width:none !important;}' !== $overlay['css'] ||
	$overlay !== Static_Site_Importer_Product_Presentation::validate_overlay( $overlay ) ) {
	throw new RuntimeException( 'Keep the source classes on the saved frame and fill it with the inner WooCommerce gallery.' );
}
