<?php
$core = require __DIR__ . '/fixtures/wordpress-core-root.php';
define( 'ABSPATH', $core . '/' );
define( 'WPINC', 'wp-includes' );
require ABSPATH . 'wp-includes/plugin.php';
require ABSPATH . 'wp-includes/functions.php';
require __DIR__ . '/fixtures/core-html-api.php';
require __DIR__ . '/fixtures/core-block-parser.php';
ssi_test_require_core_block_parser( $core );
require dirname( __DIR__ ) . '/includes/integrations/woocommerce/class-static-site-importer-product-field-blocks.php';

$source = '<!-- wp:image {"className":"frame"} --><figure class="frame"><img src="photo.jpg"></figure><!-- /wp:image -->';
$overlays = array();
$bound = Static_Site_Importer_Product_Field_Blocks::bind_document( $source, array( 'image' => 'photo.jpg' ), $overlays );
$gallery = parse_blocks( $bound )[0];
$overlay = $overlays[0] ?? array();
$scope = $overlay['className'] ?? '';
if ( ! $scope || 'frame ' . $scope !== $gallery['attrs']['className'] ||
	'.' . $scope . '.' . $scope . '{max-width:none !important;}' !== $overlay['css'] ||
	$overlay !== Static_Site_Importer_Product_Presentation::validate_overlay( $overlay ) ) {
	throw new RuntimeException( 'The CSS-sized image needs only a scoped reset of the WooCommerce gallery width limit.' );
}
