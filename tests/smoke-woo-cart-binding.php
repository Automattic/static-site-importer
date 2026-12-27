<?php
/**
 * Smoke coverage for binding a producer cart view to WooCommerce's cart.
 *
 * A `generic/carts/v1` declaration resolves to the WooCommerce cart adapter
 * under the shop capability, beside (not instead of) the products adapter.
 * Each cart view's `commerce_cart` anchor is replaced with the native
 * `woocommerce/cart` block, so the imported cart page shows the provider cart
 * and the source script loses the region it rendered into. Without
 * WooCommerce the anchor keeps its source markup, and a shop provider with no
 * cart adapter leaves the optional declaration as a warning.
 *
 * Run: php tests/smoke-woo-cart-binding.php
 *
 * @package StaticSiteImporter
 */

define( 'ABSPATH', dirname( __DIR__ ) . '/' );

class WP_Error {
	public function __construct( private string $code, private string $message = '', private mixed $data = null ) {}
	public function get_error_code(): string {
		return $this->code; }
	public function get_error_message(): string {
		return $this->message; }
	public function get_error_data(): mixed {
		return $this->data; }
}
function is_wp_error( mixed $value ): bool {
	return $value instanceof WP_Error; }
function wp_json_encode( mixed $value ): string|false {
	return json_encode( $value ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
}
require_once __DIR__ . '/fixtures/integration-modules.php';

require_once dirname( __DIR__ ) . '/includes/integrations/woocommerce/class-static-site-importer-woo-product-seeder.php';
require_once dirname( __DIR__ ) . '/includes/integrations/jetpack/class-static-site-importer-form-seeder.php';
require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-entity-materializer-registry.php';

$failures   = array();
$assertions = 0;
$assert     = static function ( bool $condition, string $label, string $detail = '' ) use ( &$assertions, &$failures ): void {
	++$assertions;
	if ( ! $condition ) {
		$failures[] = 'FAIL [' . $label . ']' . ( '' !== $detail ? ': ' . $detail : '' );
	}
};

$anchor  = '<!-- wp:custom/layout-shell {"wrappers":[{"tagName":"section","attributes":{"data-cart-root":""}}]} --><section data-cart-root><!-- wp:paragraph --><p>Your cart is empty</p><!-- /wp:paragraph --></section><!-- /wp:custom/layout-shell -->';
$binding = array(
	'schema'                       => 'generic/block-binding/v1',
	'source_path'                  => 'cart.html',
	'search_block_markup'          => $anchor,
	'occurrence'                   => 1,
	'role'                         => 'commerce_cart',
	'superseded_runtime_selectors' => array( '[data-cart-root]' ),
);
$cart    = array(
	'source_path' => 'cart.html',
	'selector'    => 'main > section:nth-of-type(2)',
	'bindings'    => array( $binding ),
);
$cart_id = str_repeat( 'c', 64 );
$plan    = array(
	'runtime_declarations' => array(
		array(
			'kind'                    => 'dependency',
			'capability'              => 'shop',
			'reconciliation_identity' => str_repeat( 'a', 64 ),
			'required_for'            => array( 'entity_collection:products' ),
		),
		array(
			'kind'                    => 'entity_collection',
			'type'                    => 'products',
			'reconciliation_identity' => str_repeat( 'b', 64 ),
			'payload'                 => array(
				'schema'   => 'generic/products/v1',
				'entities' => array(
					array(
						'name'          => 'Alpha Item',
						'slug'          => 'alpha-item',
						'regular_price' => '10.00',
					),
				),
			),
		),
		array(
			'kind'                    => 'entity_collection',
			'type'                    => 'carts',
			'reconciliation_identity' => $cart_id,
			'payload'                 => array(
				'schema'   => 'generic/carts/v1',
				'entities' => array( $cart ),
			),
		),
	),
);

// --- 1. Adapter resolution: the cart is a shop collection, not the shop default.
$default = Static_Site_Importer_Entity_Materializer_Registry::adapter_for_capability( 'shop' );
$carts   = Static_Site_Importer_Entity_Materializer_Registry::adapter_for_capability( 'shop', 'carts' );
$assert( 'woocommerce_simple_product' === ( $default['id'] ?? '' ), 'shop-default-adapter-stays-the-product-adapter', (string) ( $default['id'] ?? '' ) );
$assert( 'woocommerce_cart' === ( $carts['id'] ?? '' ), 'carts-collection-resolves-to-the-woo-cart-adapter', (string) ( $carts['id'] ?? '' ) );
$assert( 'woocommerce_cart' === ( Static_Site_Importer_Entity_Materializer_Registry::adapter_for_capability( 'shop', 'cart' )['id'] ?? '' ), 'cart-alias-resolves-to-the-woo-cart-adapter' );
$assert( 'woocommerce_simple_product' === ( Static_Site_Importer_Entity_Materializer_Registry::adapter_for_capability( 'shop', 'products' )['id'] ?? '' ), 'products-collection-still-resolves-to-the-product-adapter' );

$lifecycle = Static_Site_Importer_Entity_Materializer_Registry::plan_runtime_lifecycle( $plan, array() );
$assert( ! is_wp_error( $lifecycle ), 'store-with-a-cart-view-plans-cleanly', is_wp_error( $lifecycle ) ? $lifecycle->get_error_message() . ' ' . wp_json_encode( $lifecycle->get_error_data() ) : '' );
$prepared = is_wp_error( $lifecycle ) ? array() : ( $lifecycle['entities'][ $cart_id ] ?? array() );
$assert( 'woocommerce_cart' === ( $prepared['adapter']['id'] ?? '' ), 'cart-declaration-plans-through-the-woo-cart-adapter' );
$assert( 1 === count( $prepared['manifest']['carts'] ?? array() ) && 'commerce_cart' === ( $prepared['manifest']['carts'][0]['bindings'][0]['role'] ?? '' ), 'cart-manifest-keeps-its-validated-commerce-cart-anchor' );

// --- 2. Without WooCommerce the cart declines and the source markup stays.
$declined = Static_Site_Importer_Entity_Materializer_Registry::materialize( $carts, $prepared['manifest'] ?? array() );
$assert( 'skipped' === ( $declined['status'] ?? '' ) && 1 === ( $declined['counts']['skipped'] ?? 0 ), 'cart-declines-when-woocommerce-is-absent', (string) wp_json_encode( $declined ) );
$declined_bindings = Static_Site_Importer_Entity_Materializer_Registry::block_bindings( array( 'entities' => array( $cart_id => $prepared ) ), array( $cart_id => $declined ) );
$assert( array() === $declined_bindings, 'declined-cart-leaves-the-source-anchor-unreplaced', (string) wp_json_encode( $declined_bindings ) );

// --- 3. With WooCommerce the anchor becomes the native cart block.
if ( ! class_exists( 'WC_Cart' ) ) {
	class WC_Cart {} // phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound
}
function wc_get_page_id( string $page ): int {
	return 'cart' === $page ? 7 : 0; }
$mapped = Static_Site_Importer_Entity_Materializer_Registry::materialize( $carts, $prepared['manifest'] ?? array() );
$assert( 'completed' === ( $mapped['status'] ?? '' ) && 1 === ( $mapped['counts']['mapped'] ?? 0 ), 'cart-maps-when-woocommerce-is-active', (string) wp_json_encode( $mapped ) );
$bindings = Static_Site_Importer_Entity_Materializer_Registry::block_bindings( array( 'entities' => array( $cart_id => $prepared ) ), array( $cart_id => $mapped ) );
$assert( is_array( $bindings ) && 1 === count( $bindings ), 'mapped-cart-produces-one-binding', (string) wp_json_encode( $bindings ) );
$record = is_array( $bindings ) ? ( $bindings[0] ?? array() ) : array();
$assert( str_starts_with( (string) ( $record['replacement_block_markup'] ?? '' ), '<!-- wp:woocommerce/cart -->' ) && str_ends_with( (string) ( $record['replacement_block_markup'] ?? '' ), '<!-- /wp:woocommerce/cart -->' ), 'cart-anchor-is-replaced-by-the-woocommerce-cart-block', (string) ( $record['replacement_block_markup'] ?? '' ) );
$assert( $anchor === ( $record['search_block_markup'] ?? '' ) && 'commerce_cart' === ( $record['role'] ?? '' ) && 'woocommerce' === ( $record['provider'] ?? '' ), 'cart-binding-targets-the-whole-script-region' );
$assert( array( '[data-cart-root]' ) === ( $record['superseded_runtime_selectors'] ?? array() ), 'cart-binding-retires-the-source-cart-script-lookup' );
$assert(
	array(
		'kind'    => 'shortcode',
		'content' => '[woocommerce_cart]',
	) === Static_Site_Importer_Woo_Cart_Materializer::binding_classic_render( $cart, $mapped['carts'][0] ?? array() ),
	'classic-themes-render-the-woocommerce-cart-shortcode'
);
$assert( 'rolled_back' === ( Static_Site_Importer_Woo_Cart_Materializer::rollback( $mapped )['status'] ?? '' ), 'cart-rollback-has-nothing-to-restore' );

// --- 3a. A cart page captured empty keeps the source's message in the Empty Cart block.
// WooCommerce expands a bare cart block with an Empty Cart block that holds
// nothing, so without this the page loses the sentence the source showed.
$message         = '<!-- wp:paragraph {"className":"lead"} --><p class="lead">Your cart is empty.</p><!-- /wp:paragraph -->';
$markup_for      = static function ( string $anchor_markup ) use ( $cart, $mapped ): string {
	$view = $cart;
	$view['bindings'][0]['search_block_markup'] = $anchor_markup;
	return Static_Site_Importer_Woo_Cart_Materializer::binding_block_markup( $view, $mapped['carts'][0] ?? array() );
};
$empty_markup    = $markup_for( $message );
$empty_block     = '<!-- wp:woocommerce/empty-cart-block --><div class="wp-block-woocommerce-empty-cart-block">' . $message . '</div><!-- /wp:woocommerce/empty-cart-block -->';
$assert( str_starts_with( $empty_markup, '<!-- wp:woocommerce/cart -->' ) && str_contains( $empty_markup, $empty_block ), 'captured-empty-message-fills-the-empty-cart-block', $empty_markup );
foreach ( array( 'filled-cart-block', 'cart-items-block', 'cart-line-items-block', 'cart-totals-block', 'cart-order-summary-block', 'cart-order-summary-subtotal-block', 'cart-order-summary-shipping-block', 'proceed-to-checkout-block' ) as $inner_block ) {
	$assert( 1 === substr_count( $empty_markup, '<!-- wp:woocommerce/' . $inner_block . ' -->' ) && 1 === substr_count( $empty_markup, '<!-- /wp:woocommerce/' . $inner_block . ' -->' ), 'captured-empty-cart-stays-a-working-cart-' . $inner_block );
}
$grouped = '<!-- wp:group --><div class="wp-block-group"><!-- wp:heading --><h2 class="wp-block-heading">Your basket is empty</h2><!-- /wp:heading -->' . $message . '</div><!-- /wp:group -->';
$assert( str_contains( $markup_for( $grouped ), $grouped ), 'captured-empty-message-keeps-its-heading-and-group' );
$linked = '<!-- wp:group --><div class="wp-block-group"><!-- wp:paragraph --><p>Your cart is empty. <a href="/shop/">Start shopping</a></p><!-- /wp:paragraph --></div><!-- /wp:group -->';
$assert( str_contains( $markup_for( $linked ), $linked ), 'captured-empty-message-keeps-its-shop-link' );
$bare_cart = '<!-- wp:woocommerce/cart --><div class="wp-block-woocommerce-cart alignwide is-loading"></div><!-- /wp:woocommerce/cart -->';
foreach (
	array(
		'line-items-and-totals' => '<!-- wp:group --><div class="wp-block-group"><!-- wp:paragraph --><p>Total $24.00</p><!-- /wp:paragraph --><!-- wp:buttons --><div class="wp-block-buttons"><!-- wp:button --><div class="wp-block-button"><a class="wp-block-button__link wp-element-button" href="/checkout">Checkout</a></div><!-- /wp:button --></div><!-- /wp:buttons --></div><!-- /wp:group -->',
		'amount'                => '<!-- wp:paragraph --><p>Total $24.00</p><!-- /wp:paragraph -->',
		'link'                  => '<!-- wp:paragraph --><p><a href="/checkout">Checkout</a></p><!-- /wp:paragraph -->',
		'script-owned-shell'    => $anchor,
		'no-text'               => '<!-- wp:group --><div class="wp-block-group"></div><!-- /wp:group -->',
	) as $case => $anchor_markup
) {
	$assert( $bare_cart === $markup_for( $anchor_markup ), 'only-a-text-message-is-kept-' . $case, $markup_for( $anchor_markup ) );
}
$assert( '' === Static_Site_Importer_Woo_Cart_Materializer::binding_block_markup( $cart, array( 'status' => 'skipped' ) ), 'declined-cart-emits-nothing' );

// --- 3a-2. The message's margins collapse with the page around it, as in the source.
// WooCommerce makes the cart a size container, which keeps them inside.
$inline_styles = array();
function wp_style_is( string $handle, string $status = 'enqueued' ): bool {
	return isset( $GLOBALS['inline_styles'][ $handle ] ) && 'enqueued' === $status;
}
function wp_register_style( string $handle ): bool {
	return '' !== $handle;
}
function wp_enqueue_style( string $handle ): void {
	$GLOBALS['inline_styles'][ $handle ] = '';
}
function wp_add_inline_style( string $handle, string $css ): bool {
	$GLOBALS['inline_styles'][ $handle ] .= $css;
	return true;
}
$block           = static fn( string $name, array $inner = array() ): array => array(
	'blockName'   => $name,
	'innerBlocks' => $inner,
);
$styles_for_cart = static function ( array $empty ) use ( $block, $assert ): string {
	$GLOBALS['inline_styles'] = array();
	$parsed                   = $block( 'woocommerce/cart', array( $block( 'woocommerce/filled-cart-block' ), $block( 'woocommerce/empty-cart-block', $empty ) ) );
	foreach ( array( 1, 2 ) as $render ) {
		$assert( '<div></div>' === Static_Site_Importer_Woo_Cart_Materializer::release_empty_message_margins( '<div></div>', $parsed ), 'cart-markup-is-unchanged-' . $render );
	}
	return implode( '', $GLOBALS['inline_styles'] );
};
$released        = $styles_for_cart( array( $block( 'core/group', array( $block( 'core/heading' ), $block( 'core/paragraph' ) ) ) ) );
$assert( 1 === substr_count( $released, 'container-type:normal' ), 'empty-message-releases-the-size-container-once', $released );
$assert( str_contains( $released, ':not(.is-loading)' ) && str_contains( $released, ':not(:has(>.wp-block-woocommerce-filled-cart-block))' ), 'filled-and-loading-carts-keep-the-size-container', $released );
$assert( '' === $styles_for_cart( array() ), 'cart-without-a-message-keeps-provider-styles' );
$assert( '' === $styles_for_cart( array( $block( 'core/heading' ), $block( 'woocommerce/product-new' ) ) ), 'woocommerce-own-empty-cart-keeps-provider-styles' );

// --- 3b. A cart drawer in shared site chrome becomes the mini-cart, not a second cart page.
// Reduced from a Shopify header: the hidden `<cart-drawer>` holds an item list, an
// estimated total and a checkout button, and the producer moved it into the shared
// header part. The full Cart block belongs only on the cart page; every route that
// renders the header would otherwise render a cart, twice on the cart page itself.
$drawer_anchor  = '<!-- wp:group {"className":"drawer__inner"} --><div class="wp-block-group drawer__inner"><!-- wp:heading --><h2 class="wp-block-heading">Your cart</h2><!-- /wp:heading --><!-- wp:paragraph --><p class="totals__total">Estimated total</p><!-- /wp:paragraph --><!-- wp:buttons --><div class="wp-block-buttons"><!-- wp:button --><div class="wp-block-button"><a class="wp-block-button__link wp-element-button" href="/checkout">Check out</a></div><!-- /wp:button --></div><!-- /wp:buttons --></div><!-- /wp:group -->';
$header_path    = 'wordpress-site-plan/shared/header#header';
$drawer_binding = array_merge(
	$binding,
	array(
		'source_path'                  => $header_path,
		'search_block_markup'          => $drawer_anchor,
		'superseded_runtime_selectors' => array( 'cart-drawer' ),
	)
);
$drawer_cart    = array(
	'source_path' => 'index.html',
	'selector'    => 'sticky-header > header > div:nth-of-type(2) > cart-drawer > div > div:nth-of-type(2)',
	'bindings'    => array( $drawer_binding ),
);
$chrome_plan    = $plan;
$chrome_plan['runtime_declarations'][2]['payload']['entities'] = array( $cart, $drawer_cart );
$chrome_lifecycle = Static_Site_Importer_Entity_Materializer_Registry::plan_runtime_lifecycle( $chrome_plan, array() );
$chrome_prepared  = is_wp_error( $chrome_lifecycle ) ? array() : ( $chrome_lifecycle['entities'][ $cart_id ] ?? array() );
$chrome_mapped    = Static_Site_Importer_Entity_Materializer_Registry::materialize( $carts, $chrome_prepared['manifest'] ?? array() );
$documents        = array(
	'cart.html'  => array(
		'group' => 'pages',
		'index' => 0,
	),
	$header_path => array(
		'group' => 'template_parts',
		'index' => 0,
	),
);
$chrome_bindings = Static_Site_Importer_Entity_Materializer_Registry::block_bindings( array( 'entities' => array( $cart_id => $chrome_prepared ) ), array( $cart_id => $chrome_mapped ), $documents );
$by_path         = is_array( $chrome_bindings ) ? array_column( $chrome_bindings, 'replacement_block_markup', 'source_path' ) : array();
$assert( 2 === count( $by_path ), 'page-cart-and-chrome-drawer-each-bind', (string) wp_json_encode( $chrome_bindings ) );
$assert( str_starts_with( (string) ( $by_path['cart.html'] ?? '' ), '<!-- wp:woocommerce/cart -->' ), 'cart-page-view-keeps-the-full-cart-block', (string) ( $by_path['cart.html'] ?? '' ) );
$assert( '<!-- wp:woocommerce/mini-cart /-->' === ( $by_path[ $header_path ] ?? '' ), 'chrome-cart-drawer-becomes-the-mini-cart', (string) ( $by_path[ $header_path ] ?? '' ) );
$assert( ! str_contains( (string) ( $by_path[ $header_path ] ?? '' ), 'wp:woocommerce/cart ' ) && ! str_contains( (string) ( $by_path[ $header_path ] ?? '' ), 'wp:woocommerce/cart -->' ), 'template-part-never-carries-a-full-cart-block' );
$chrome_record = array_values( array_filter( is_array( $chrome_bindings ) ? $chrome_bindings : array(), static fn( array $row ): bool => $header_path === $row['source_path'] ) )[0] ?? array();
$assert( 'commerce_cart' === ( $chrome_record['role'] ?? '' ) && array( 'cart-drawer' ) === ( $chrome_record['superseded_runtime_selectors'] ?? array() ) && hash( 'sha256', '<!-- wp:woocommerce/mini-cart /-->' ) === ( $chrome_record['materialized_block_hash'] ?? '' ), 'chrome-drawer-receipt-retires-the-source-drawer-and-proves-the-mini-cart', (string) wp_json_encode( $chrome_record ) );
$synced_documents = array( $header_path => array( 'group' => 'synced_patterns', 'index' => 0 ) ) + $documents;
$synced_bindings  = Static_Site_Importer_Entity_Materializer_Registry::block_bindings( array( 'entities' => array( $cart_id => $chrome_prepared ) ), array( $cart_id => $chrome_mapped ), $synced_documents );
$assert( '<!-- wp:woocommerce/mini-cart /-->' === ( array_column( is_array( $synced_bindings ) ? $synced_bindings : array(), 'replacement_block_markup', 'source_path' )[ $header_path ] ?? '' ), 'synced-pattern-cart-drawer-becomes-the-mini-cart' );

// --- 3c. A drawer the producer marks `placement: site_chrome` is the mini-cart in any document.
// Some routes compile the Shopify drawer inline in their own page or route template
// rather than in the shared header (Automattic/blocks-engine#8011). The producer's
// placement, not the binding's document, then tells the drawer from the cart page.
$inline_drawer              = $drawer_cart;
$inline_drawer['source_path'] = 'pages/press/index.html';
$inline_drawer['placement']   = 'site_chrome';
$inline_drawer['bindings'][0]['source_path'] = 'pages/press/index.html';
$templated_drawer              = $inline_drawer;
$templated_drawer['source_path'] = 'collections/all/no_purchase/index.html';
$templated_drawer['selector']    = 'cart-drawer > div > div:nth-of-type(2)';
$templated_drawer['bindings'][0]['source_path'] = 'collections/all/no_purchase/index.html';
$placement_plan = $plan;
$placement_plan['runtime_declarations'][2]['payload']['entities'] = array( $cart, $inline_drawer, $templated_drawer );
$placement_lifecycle = Static_Site_Importer_Entity_Materializer_Registry::plan_runtime_lifecycle( $placement_plan, array() );
$placement_prepared  = is_wp_error( $placement_lifecycle ) ? array() : ( $placement_lifecycle['entities'][ $cart_id ] ?? array() );
$assert( array( '', 'site_chrome', 'site_chrome' ) === array_map( static fn( array $view ): string => (string) ( $view['placement'] ?? '' ), $placement_prepared['manifest']['carts'] ?? array() ), 'validated-cart-manifest-keeps-the-site-chrome-placement', (string) wp_json_encode( $placement_prepared['manifest']['carts'] ?? array() ) );
$placement_mapped    = Static_Site_Importer_Entity_Materializer_Registry::materialize( $carts, $placement_prepared['manifest'] ?? array() );
$placement_documents = array(
	'cart.html'                              => array(
		'group' => 'pages',
		'index' => 0,
	),
	'pages/press/index.html'                 => array(
		'group' => 'pages',
		'index' => 1,
	),
	'collections/all/no_purchase/index.html' => array(
		'group' => 'templates',
		'index' => 0,
	),
);
$placement_bindings = Static_Site_Importer_Entity_Materializer_Registry::block_bindings( array( 'entities' => array( $cart_id => $placement_prepared ) ), array( $cart_id => $placement_mapped ), $placement_documents );
$placed_by_path     = is_array( $placement_bindings ) ? array_column( $placement_bindings, 'replacement_block_markup', 'source_path' ) : array();
$assert( 3 === count( $placed_by_path ), 'page-cart-and-both-inline-drawers-bind', (string) wp_json_encode( $placement_bindings ) );
$assert( str_starts_with( (string) ( $placed_by_path['cart.html'] ?? '' ), '<!-- wp:woocommerce/cart -->' ), 'unplaced-cart-page-view-keeps-the-full-cart-block', (string) ( $placed_by_path['cart.html'] ?? '' ) );
$assert( '<!-- wp:woocommerce/mini-cart /-->' === ( $placed_by_path['pages/press/index.html'] ?? '' ), 'site-chrome-drawer-in-page-content-becomes-the-mini-cart', (string) ( $placed_by_path['pages/press/index.html'] ?? '' ) );
$assert( '<!-- wp:woocommerce/mini-cart /-->' === ( $placed_by_path['collections/all/no_purchase/index.html'] ?? '' ), 'site-chrome-drawer-in-a-route-template-becomes-the-mini-cart', (string) ( $placed_by_path['collections/all/no_purchase/index.html'] ?? '' ) );
$checkouts = Static_Site_Importer_Entity_Materializer_Registry::adapter_for_capability( 'shop', 'checkouts' );
$assert( ! isset( $checkouts['shared_surface_binding_callback'] ), 'checkout-view-has-no-chrome-variant' );

// --- 4. The validator accepts only canonical commerce_cart anchors.
$wrong_role = $cart;
$wrong_role['bindings'][0]['role'] = 'commerce_collection';
$rejected = Static_Site_Importer_Commerce_Manifest_Validator::validate_carts_manifest( array( 'carts' => array( $wrong_role, $cart ) ) );
$assert( 1 === count( $rejected['carts'] ) && '$.carts[0]' === ( $rejected['errors'][0]['path'] ?? '' ), 'validator-rejects-a-non-cart-anchor-row', (string) wp_json_encode( $rejected ) );
$unanchored = $cart;
unset( $unanchored['bindings'] );
$assert( array() === Static_Site_Importer_Commerce_Manifest_Validator::validate_carts_manifest( array( 'carts' => array( $unanchored ) ) )['carts'], 'validator-rejects-a-cart-without-an-anchor' );

// --- 5. A shop provider with no cart adapter leaves the optional cart as a warning.
add_filter( 'static_site_importer_entity_materializers', static function ( array $adapters ): array {
	$alternate                         = $adapters['woocommerce_simple_product'];
	$alternate['id']                   = 'alternate_shop_products';
	$alternate['provider']             = 'alternate-shop';
	$adapters[ $alternate['id'] ]      = $alternate;
	return $adapters;
} );
add_filter( 'ssi_shop_plugin', static fn(): string => 'alternate-shop' );
$alternate_lifecycle = Static_Site_Importer_Entity_Materializer_Registry::plan_runtime_lifecycle( $plan, array() );
$assert( 'alternate_shop_products' === ( Static_Site_Importer_Entity_Materializer_Registry::adapter_for_capability( 'shop' )['id'] ?? '' ), 'alternate-provider-serves-the-shop-capability' );
$assert( ! is_wp_error( $alternate_lifecycle ) && ! isset( $alternate_lifecycle['entities'][ $cart_id ] ), 'alternate-provider-does-not-plan-the-cart', is_wp_error( $alternate_lifecycle ) ? $alternate_lifecycle->get_error_message() : '' );
$codes = is_wp_error( $alternate_lifecycle ) ? array() : array_column( $alternate_lifecycle['diagnostics'] ?? array(), 'code', 'reconciliation_identity' );
$assert( 'unsupported_optional_runtime_declaration' === ( $codes[ $cart_id ] ?? '' ), 'alternate-provider-reports-the-cart-as-an-unsupported-optional-declaration', (string) wp_json_encode( $codes ) );

if ( ! empty( $failures ) ) {
	fwrite( STDERR, implode( "\n", $failures ) . "\n" );
	exit( 1 );
}
echo 'Woo cart binding smoke passed (' . $assertions . " assertions).\n";
