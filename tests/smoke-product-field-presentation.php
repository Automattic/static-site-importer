<?php
/** Product presentation is consumed from the plan, not from rendered block HTML. */
// phpcs:ignoreFile -- Standalone provider and Core fixture.

define( 'ABSPATH', dirname( __DIR__ ) . '/' );
function apply_filters( $hook, $value, ...$args ) {
	foreach ( $GLOBALS['test_filters'][ $hook ] ?? array() as $callback ) {
		$value = $callback( $value, ...$args );
	}
	return $value;
}
function add_filter( $hook, $callback, ...$args ) { $GLOBALS['test_filters'][ $hook ][] = $callback; }
function add_action( ...$args ) {}
function wp_json_encode( $value ) { return json_encode( $value ); }
function esc_attr( $value ) { return htmlspecialchars( $value, ENT_QUOTES ); }
function esc_html( $value ) { return htmlspecialchars( $value, ENT_QUOTES ); }
class WC_Product {
	public string $price = '4.25';
	public function __construct( private array $affixes ) {}
	public function get_price() { return $this->price; }
	public function get_meta( $key ) { return $this->affixes; }
}
require_once __DIR__ . '/fixtures/core-block-parser.php';
ssi_test_require_core_block_parser( require __DIR__ . '/fixtures/wordpress-core-root.php' );
$wp_root = require __DIR__ . '/fixtures/wordpress-core-root.php';
foreach ( array( 'compat-utf8.php', 'utf8.php' ) as $file ) {
	if ( is_readable( $wp_root . '/wp-includes/' . $file ) ) {
		require_once $wp_root . '/wp-includes/' . $file;
	}
}
require_once $wp_root . '/wp-includes/kses.php';
require_once __DIR__ . '/fixtures/core-charset.php';
require_once __DIR__ . '/fixtures/core-html-api.php';
require_once ABSPATH . 'includes/class-static-site-importer-product-manifest-validator.php';
require_once ABSPATH . 'includes/integrations/woocommerce/class-static-site-importer-product-field-blocks.php';
require_once ABSPATH . 'includes/integrations/woocommerce/class-static-site-importer-product-grid-runtime.php';
require_once ABSPATH . 'includes/integrations/woocommerce/class-static-site-importer-woo-product-seeder.php';
Static_Site_Importer_Product_Grid_Runtime::register();

$assert = static function ( bool $ok, string $label ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $label );
	}
};
$validate = static fn( array $row ): array => Static_Site_Importer_Product_Manifest_Validator::validate( array( 'schema_version' => 1, 'products' => array( $row + array( 'name' => 'Name', 'slug' => 'name', 'regular_price' => '4.25' ) ) ) )['products'][0];
$row = $validate( array( 'price_presentation' => array( 'prefix' => 'From ', 'suffix' => ' & up' ) ) );
$product = new WC_Product( $row['price_presentation'] );
foreach ( array( '4.25', '6.50' ) as $price ) {
	$product->price = $price;
	$html = '<del>$10.00</del> <ins>$' . $price . '</ins>';
	$assert( 'From ' . $html . ' &amp; up' === apply_filters( 'woocommerce_get_price_html', $html, $product ), 'Affixes surround the live price without replacing sale markup' );
	$assert( $html === apply_filters( 'woocommerce_get_price_html', $html, new WC_Product( array() ) ), 'An unbound price is unchanged' );
}
// A source showing whole amounts without decimals keeps showing them so.
$whole = $validate( array( 'price_presentation' => array( 'prefix' => 'From ', 'suffix' => '', 'decimals' => 0 ) ) );
$assert( array( 'prefix' => 'From ', 'suffix' => '', 'decimals' => 0 ) === $whole['price_presentation'], 'The manifest keeps the whole-amount fact' );
$whole_product = new WC_Product( $whole['price_presentation'] );
$amount = static fn( string $figure ): string => '<span class="amount" data-price="' . $figure . '"><bdi><span>&#36;</span>' . $figure . '</bdi></span>';
$assert( 'From ' . str_replace( '1,150.00</bdi>', '1,150</bdi>', $amount( '1,150.00' ) ) === apply_filters( 'woocommerce_get_price_html', $amount( '1,150.00' ), $whole_product ), 'A whole live price drops its zero decimals, in text only' );
$assert( 'From ' . $amount( '12.50' ) === apply_filters( 'woocommerce_get_price_html', $amount( '12.50' ), $whole_product ), 'A fractional live price keeps its decimals' );
$assert( ! isset( $row['price_presentation']['decimals'] ), 'Decimals are only dropped on source evidence' );
$product->price = '';
$assert( 'Request a quote' === apply_filters( 'woocommerce_get_price_html', 'Request a quote', $product ), 'Affixes do not decorate an unpriced product' );

foreach ( array( '', 'large' ) as $preset ) {
	$source = '<!-- wp:breadcrumbs ' . wp_json_encode( array( 'fontSize' => $preset, 'showHomeItem' => false, 'separator' => '›', 'metadata' => array( 'blocksEngineBreadcrumbTrail' => array( array( 'label' => 'Cat', 'route' => '/cat/' ), array( 'label' => 'Name', 'route' => null ) ) ) ) ) . ' /-->';
	$assert( $source === Static_Site_Importer_Product_Field_Blocks::bind_document( $source, $row ), 'Engine breadcrumb typography, separator and trail pass through unchanged' );
}

$source = '<!-- wp:group --><div><img src="one.jpg"/><img src="two.jpg"/></div><!-- /wp:group -->';
foreach ( array( '', '(max-width: 768px)', '(max-width: 767.98px)', '(max-width: 600px)', '(invalid;query)' ) as $query ) {
	$row = $validate( array( 'image' => 'catalog-only.jpg', 'gallery' => array(
		'images' => array( array( 'src' => 'two.jpg', 'alt' => 'Back' ), array( 'src' => 'one.jpg', 'alt' => 'Front' ) ),
		'class_name' => 'source-gallery',
		'identity_attributes' => array( 'data-gallery-design' => 'slideshow "wide"', 'data-wp-interactive' => 'not-admitted', 'onclick' => 'not-admitted' ),
		'reset_outer_margin' => true,
		'main_aspect_ratio' => '3/4',
		'thumbnail_hide_query' => $query,
	) ) );
	$overlays = array();
	$markup = Static_Site_Importer_Product_Field_Blocks::bind_document( $source, $row, $overlays );
	$root = parse_blocks( $markup )[0];
	$assert( 'woocommerce/product-image-gallery' === ( $root['blockName'] ?? null ), 'The plan gallery is bound independently of catalog images' );
	// Saved data-* would fail editor validation; the gallery carries plan classes.
	$assert( ! str_contains( $markup, 'data-gallery-design' ) && ! str_contains( $markup, 'not-admitted' ) && ! str_contains( $markup, 'wp:group {"className":"source-gallery' ), 'No editor-invalid identity wrapper is saved' );
	$overlay = $overlays[0];
	$assert( $overlay === Static_Site_Importer_Product_Presentation::validate_overlay( $overlay ), 'Gallery CSS survives overlay validation' );
	$css = $overlay['css'];
	$assert( str_contains( (string) ( $root['attrs']['className'] ?? '' ), 'source-gallery ' . $overlay['className'] ) && str_contains( $css, 'margin:0 !important;' ) && str_contains( $css, 'aspect-ratio:3/4 !important;' ), 'Saved gallery scope receives plan geometry' );
	$hide = str_starts_with( $query, '(max-width:' );
	$assert( $hide === str_contains( $css, '.flex-control-thumbs{display:none !important;}' ) && ( ! $hide || ( str_contains( $css, '@media ' . $query ) && str_contains( $css, 'flex:1 1 100% !important;' ) ) ), 'Only a valid plan breakpoint hides thumbnails' );
}

// A container whose class only enables a lightbox is the visible gallery; a hidden overlay is still dropped.
$row   = $validate( array( 'images' => array( array( 'src' => '/media/photo.jpg', 'alt' => 'Photo' ) ) ) );
$photo = '<!-- wp:image {"id":22} --><figure class="wp-block-image"><img src="/media/photo.jpg" class="wp-image-22"/></figure><!-- /wp:image -->';
$slide = '<!-- wp:group {"className":"carousel__slide"} --><div class="wp-block-group carousel__slide">' . $photo . '</div><!-- /wp:group -->';
$carousel = '<!-- wp:group {"className":"carousel__container can-use-lightbox"} --><div class="wp-block-group carousel__container can-use-lightbox">' . $slide . '</div><!-- /wp:group -->';
$overlay  = '<!-- wp:group {"className":"lightbox-overlay"} --><div class="wp-block-group lightbox-overlay" hidden>' . $photo . '</div><!-- /wp:group -->';
$sized = str_replace( array( '{"id":22}', 'class="wp-image-22"' ), array( '{"id":22,"width":"497.5px","height":"400px"}', 'class="wp-image-22" style="width:497.5px;height:400px"' ), $slide );
$assert( str_contains( Static_Site_Importer_Product_Field_Blocks::bind_document( $sized, $row ), '"photoWidth":498' ), 'The bound gallery knows how wide the source shows its photo' );
foreach ( array( $carousel, $carousel . $overlay ) as $source ) {
	$markup = Static_Site_Importer_Product_Field_Blocks::bind_document( $source, $row );
	$assert( str_contains( $markup, 'wp:woocommerce/product-image-gallery' ) && str_contains( $markup, 'can-use-lightbox' ), 'A lightbox-enabled carousel hosts the bound gallery' );
	$assert( ! str_contains( $markup, 'wp-image-22' ) && ! str_contains( $markup, 'lightbox-overlay' ), 'The product photo and its hidden lightbox overlay are not left literal' );
}

$cart = parse_blocks( Static_Site_Importer_Woo_Product_Seeder::binding_block_markup( array( 'entity_kind' => 'add_to_cart_form' ), array( 'id' => 7 ) ) )[0]['innerBlocks'][0];
$html = '<div><form class="variations_form cart" style="margin-bottom:2em"><table class="variations" style="margin-bottom:1em"></table></form></div>';
$hook = 'render_block_woocommerce/add-to-cart-form';
$assert( 2 === substr_count( apply_filters( $hook, $html, $cart ), ';margin:0' ), 'Bound cart form and variation table still reset margins' );

// A source form without a quantity control adds one item: its box is hidden and its input still submits.
$form   = '<form class="cart"><div class="quantity"><label for="q">Hat quantity</label><input type="number" id="q" class="qty" name="quantity" value="1"></div><button type="submit" name="add-to-cart" value="7">Add</button></form>';
$action = array( 'tag' => 'button', 'type' => 'submit', 'text' => 'Add to Cart', 'purchase_action' => true );
foreach ( array(
	'button only'              => array( array( $action ), true ),
	'options and button'       => array( array( array( 'tag' => 'select', 'name' => 'size' ), array( 'tag' => 'input', 'type' => 'radio', 'name' => 'color' ), $action ), true ),
	'option buttons'           => array( array( array( 'tag' => 'button', 'type' => 'submit', 'text' => '19"' ), array( 'tag' => 'button', 'type' => 'submit', 'text' => 'Gloss Black' ), $action ), true ),
	'worded stepper'           => array( array( array( 'tag' => 'button', 'type' => 'button', 'text' => 'Increase quantity' ), $action ), false ),
	'number field'             => array( array( array( 'tag' => 'input', 'type' => 'number', 'name' => 'count' ), $action ), false ),
	'quantity select'          => array( array( array( 'tag' => 'select', 'name' => 'quantity' ), $action ), false ),
	'button-only stepper'      => array( array( array( 'tag' => 'button', 'type' => 'button', 'text' => '-' ), array( 'tag' => 'button', 'type' => 'button', 'text' => '+' ), $action ), false ),
	'no marked cart action'    => array( array( array( 'tag' => 'button', 'type' => 'submit', 'text' => 'Add to Cart' ) ), false ),
	'no captured controls'     => array( array(), false ),
) as $case => list( $controls, $hidden ) ) {
	$bound = parse_blocks( Static_Site_Importer_Woo_Product_Seeder::binding_block_markup( array( 'entity_kind' => 'add_to_cart_form', 'controls' => $controls ), array( 'id' => 7 ) ) )[0]['innerBlocks'][0];
	$out   = apply_filters( $hook, $form, $bound );
	$assert( $hidden === str_contains( $out, 'type="hidden"' ) && $hidden === str_contains( $out, 'display:none' ), $case . ': the quantity box follows the source' );
	$assert( $hidden === str_contains( $out, 'display:block' ), $case . ': the button takes the row only without a quantity box' );
	$assert( str_contains( $out, 'name="quantity" value="1"' ) && str_contains( $out, 'name="add-to-cart"' ), $case . ': the form still submits a quantity' );
}
unset( $cart['attrs']['metadata'] );
$assert( $html === apply_filters( $hook, $html, $cart ), 'Unbound cart remains untouched' );

echo "PASS bound product field presentation\n";
