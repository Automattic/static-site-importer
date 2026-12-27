<?php
/**
 * Product fields render from the product: prefixed price, multi-node breadcrumb, gallery-owned lightbox.
 *
 * @package StaticSiteImporter
 */
define( 'ABSPATH', dirname( __DIR__ ) . '/' );
function apply_filters( $hook, $value, ...$args ) { return $value; }
function wp_json_encode( $value ) { return json_encode( $value ); }
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function wp_mkdir_p( $path ) { return mkdir( $path, 0777, true ); }
function wp_normalize_path( $path ) { return $path; }
require_once __DIR__ . '/fixtures/core-html-api.php';
require_once __DIR__ . '/fixtures/core-block-parser.php';
ssi_test_require_core_block_parser( require __DIR__ . '/fixtures/wordpress-core-root.php' );
require_once ABSPATH . 'includes/integrations/woocommerce/class-static-site-importer-product-field-blocks.php';
$assert = static function ( bool $ok, string $message ): void {
	if ( ! $ok ) { throw new RuntimeException( $message ); }
};
$paragraph = static fn( string $text ): string => '<!-- wp:paragraph --><p>' . $text . '</p><!-- /wp:paragraph -->';
$group = static fn( string $class, string $body ): string => '<!-- wp:group {"className":"' . $class . '"} --><div class="' . $class . '">' . $body . '</div><!-- /wp:group -->';
$images = '';
$product = array( 'name' => 'Sticker', 'price' => '3.50', 'categories' => array( 'Paper goods' ), 'images' => array() );
foreach ( array( 'front', 'back' ) as $view ) {
	$product['images'][] = array( 'src' => '/media/sticker-' . $view . '.jpg' );
	$images .= '<!-- wp:image --><figure><img src="/media/sticker-' . $view . '.jpg" /></figure><!-- /wp:image -->';
}
$breadcrumb = '<!-- wp:breadcrumbs {"className":"product-nav","separator":"›","metadata":{"blocksEngineBreadcrumbTrail":[{"label":"Paper goods","route":"/shop/paper-goods/"},{"label":"Sticker","route":null}]}} /-->';
$gallery = '<!-- wp:blocks-engine/authored-carousel {"className":"product-gallery"} --><div>' . $images . '</div><!-- /wp:blocks-engine/authored-carousel -->';
$markup = $group( 'product-detail', $breadcrumb . '<!-- wp:heading --><h2>Sticker</h2><!-- /wp:heading -->' . $paragraph( 'from $3.50' ) . $gallery . $group( 'gallery-lightbox-wrapper', $group( 'gallery-lightbox-list', $images ) ) );
$bound = Static_Site_Importer_Product_Field_Blocks::bind_document( $markup, $product );
$assert( $bound === Static_Site_Importer_Product_Field_Blocks::bind_document( $bound, $product ), 'Binding is idempotent' );
$assert( str_contains( $bound, 'wp:woocommerce/product-price' ) && ! str_contains( $bound, 'from $3.50' ), 'Prefixed price is dynamic' );
$assert( str_contains( $bound, serialize_block( parse_blocks( $breadcrumb )[0] ) ), 'Engine breadcrumb keeps its source trail and presentation' );
$assert( ! str_contains( $bound, '/media/' ) && ! str_contains( $bound, 'lightbox' ), 'Gallery owns images and lightbox' );
// A captured viewer that only enlarges the product's photo repeats the live gallery's own, so it and the icon that opens it go.
$viewer = static function ( string $content, string $control = '<p></p>' ) use ( $group, $gallery ): string {
	$dialog = '<!-- wp:group {"metadata":{"blocksEngineDialog":{"tagName":"dialog","attributes":{"id":"viewer","data-blocks-engine-triggers":"open-viewer"}}},"anchor":"viewer"} --><div id="viewer"><header><button type="button">Close</button></header>' . $content . '</div><!-- /wp:group -->';
	$icon   = '<!-- wp:group {"className":"enlarge","metadata":{"blocksEngineControlBox":{"role":"button","aria-label":"Enlarge","id":"open-viewer"}}} --><div class="enlarge">' . $control . '</div><!-- /wp:group -->';
	return $group( 'product-detail', $gallery . $icon ) . $dialog;
};
$enlarged = '<!-- wp:image --><figure><img src="/media/enlarged.jpg" alt="Image: Sticker" /></figure><!-- /wp:image -->';
$other    = '<!-- wp:image --><figure><img src="/media/size-chart.jpg" alt="Size chart" /></figure><!-- /wp:image -->';
$bound    = Static_Site_Importer_Product_Field_Blocks::bind_document( $viewer( $enlarged, '<img src="/media/zoom.svg" alt="" />' ), $product );
$assert( str_contains( $bound, 'woocommerce/product-image-gallery' ) && ! str_contains( $bound, 'viewer' ) && ! str_contains( $bound, 'enlarge' ), 'The live gallery replaces the captured photo viewer and its icon: ' . $bound );
foreach ( array(
	'a viewer with text'                => $viewer( $enlarged . $paragraph( 'Care instructions' ) ),
	'a viewer with another picture'     => $viewer( $enlarged . $other ),
	'a viewer opened by a text control' => $viewer( $enlarged, '<p>See it larger</p>' ),
	'a viewer opened by a photo'        => $viewer( $enlarged, '<img src="/media/enlarged.jpg" alt="Sticker" /><img src="/media/zoom.svg" alt="" />' ),
) as $case => $source ) {
	$bound = Static_Site_Importer_Product_Field_Blocks::bind_document( $source, $product );
	$assert( str_contains( $bound, '"blocksEngineDialog"' ) && str_contains( $bound, '"id":"open-viewer"' ), $case . ' stays with its control' );
}
foreach ( array( 'price', 'regular_price', 'sale_price' ) as $key ) {
	$assert( str_contains( Static_Site_Importer_Product_Field_Blocks::bind_document( $paragraph( '$27.99 USD' ), array( $key => '27.99' ) ), 'woocommerce/product-price' ), $key . ': suffixed price' );
}
$hidden_label = Static_Site_Importer_Product_Field_Blocks::bind_document( $paragraph( '<mark style="display:none;color:inherit">Now:</mark><mark class="price">$22.00</mark>' ), array( 'price' => '22.00' ) );
$assert( str_contains( $hidden_label, 'woocommerce/product-price' ) && ! str_contains( $hidden_label, 'Now:' ), 'Hidden price wording is not a visible prefix' );
$unmatched = $paragraph( 'Save 2 on $27.99' );
$assert( $unmatched === Static_Site_Importer_Product_Field_Blocks::bind_document( $unmatched, array( 'price' => '27.99' ) ), 'Multiple numeric values are not a price' );
foreach ( array( 'This laser engraved hat features fluttering butterflies and over 150 iridescent rhinestones.', 'Over 150 iridescent rhinestones', 'A $150 deposit holds your place until the hat is finished and ready to ship.' ) as $prose ) {
	$assert( $paragraph( $prose ) === Static_Site_Importer_Product_Field_Blocks::bind_document( $paragraph( $prose ), array( 'price' => '150.00' ) ), 'Prose holding the price figure is not a price: ' . $prose );
}
foreach ( array( '150', '$150', 'Fra 150 kr', 'Price: from $150 USD' ) as $figure ) {
	$assert( str_contains( Static_Site_Importer_Product_Field_Blocks::bind_document( $paragraph( $figure ), array( 'price' => '150.00' ) ), 'woocommerce/product-price' ), 'A price label stays a price: ' . $figure );
}
// Price texts by number format: the price each one shows, and prices it must not be read as.
foreach ( array(
	array( '5,00 €', '5.00', array( '500.00' ) ),
	array( '5.00 €', '5.00', array( '500.00' ) ),
	array( '7,5 €', '7.50', array( '75.00' ) ),
	array( '1.234,56 €', '1234.56', array( '123456.00', '1.23' ) ),
	array( '$1,234.56', '1234.56', array( '123456.00', '1.23' ) ),
	array( '1 234,56 €', '1234.56', array( '123456.00', '234.56' ) ),
	array( "1\u{a0}234,56\u{a0}€", '1234.56', array( '123456.00', '234.56' ) ),
	array( "1\u{202f}234,56\u{202f}€", '1234.56', array( '123456.00', '234.56' ) ),
	array( "1\u{2009}234 €", '1234.00', array( '1.23', '234.00' ) ),
	array( 'CHF 1’234.50', '1234.50', array( '234.50' ) ),
	array( '1.234 €', '1234.00', array( '1.23' ) ),
	array( '$1,234', '1234.00', array( '1.23' ) ),
	array( '5.000 €', '5000.00', array( '5.00' ) ),
	array( '1.234.567 €', '1234567.00', array( '1234.57' ) ),
	array( '₹1,23,456.00', '123456.00', array( '1234.56' ) ),
) as list( $figure, $price, $others ) ) {
	$assert( str_contains( Static_Site_Importer_Product_Field_Blocks::bind_document( $paragraph( $figure ), array( 'price' => $price ) ), 'woocommerce/product-price' ), $figure . ' shows the price ' . $price );
	foreach ( $others as $other ) {
		$assert( $paragraph( $figure ) === Static_Site_Importer_Product_Field_Blocks::bind_document( $paragraph( $figure ), array( 'price' => $other ) ), $figure . ' is not the price ' . $other );
	}
}
foreach ( array( '2 150 €', '1.2.34 €', '1,234.567 €', '1.50.00 €' ) as $figure ) {
	$assert( $paragraph( $figure ) === Static_Site_Importer_Product_Field_Blocks::bind_document( $paragraph( $figure ), array( 'price' => '150.00' ) ), $figure . ' is not the price 150.00' );
}
// The SKU line and the end of a breadcrumb trail follow the product with their own look.
$trail    = static fn( string $last ): string => '<!-- wp:group {"tagName":"nav"} --><nav class="wp-block-group">' . $paragraph( '<a href="/">Home</a>' ) . $group( 'item', $last ) . $group( 'end', '' ) . '</nav><!-- /wp:group -->';
$styled   = '<!-- wp:paragraph {"className":"current","textColor":"accent"} --><p class="current has-accent-color">Sticker</p><!-- /wp:paragraph -->';
$named    = array( 'name' => 'Sticker', 'sku' => 'ST-0012' );
$bind     = static fn( string $markup ): string => Static_Site_Importer_Product_Field_Blocks::bind_document( $markup, $named );
$assert( $trail( '<!-- wp:post-title {"className":"current","textColor":"accent","level":0} /-->' ) === $bind( $trail( $styled ) ), 'A trail ends in the live product name' );
$assert( '<!-- wp:woocommerce/product-sku {"className":"code","textColor":"accent","prefix":"Ref. :"} /-->' === $bind( '<!-- wp:paragraph {"className":"code","textColor":"accent"} --><p class="code has-accent-color">Ref. : ST-0012</p><!-- /wp:paragraph -->' ), 'A labelled SKU is the live SKU' );
foreach ( array( $styled, $trail( $paragraph( '<a href="/sticker">Sticker</a>' ) ), $trail( $styled . $paragraph( 'Next' ) ), $paragraph( 'ST-0012' ), $paragraph( 'SKU: XST-0012' ), $paragraph( 'Ask us about item number ST-0012' ), '<!-- wp:paragraph {"align":"right"} --><p class="has-text-align-right">SKU: ST-0012</p><!-- /wp:paragraph -->' ) as $kept ) {
	$assert( $kept === $bind( $kept ), 'Text that is no trail end or SKU line stays: ' . $kept );
}
$assert( $paragraph( 'Stock 12' ) === Static_Site_Importer_Product_Field_Blocks::bind_document( $paragraph( 'Stock 12' ), array( 'sku' => '12' ) ), 'A short number is not a SKU' );
$existing = '<!-- wp:woocommerce/product-image-gallery /-->' . $group( 'gallery-lightbox-wrapper', '<!-- wp:image --><figure><img src="/other.jpg" /></figure><!-- /wp:image -->' );
$assert( $existing === Static_Site_Importer_Product_Field_Blocks::bind_document( $existing, array( 'images' => array( array( 'src' => '/product.jpg' ) ) ) ), 'Unrelated lightbox photos survive' );
echo "PASS product field binding\n";
