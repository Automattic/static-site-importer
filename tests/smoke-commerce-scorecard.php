<?php
/**
 * Commerce scorecard smoke: minimal Woo API stand-ins, not a live Woo install.
 * Run: php tests/smoke-commerce-scorecard.php
 *
 * @package StaticSiteImporter
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals, Generic.Files.OneObjectStructurePerFile -- Standalone Woo stand-ins.

define( 'ABSPATH', dirname( __DIR__ ) . '/' );
spl_autoload_register(
	static function ( string $class ): void {
		if ( str_starts_with( $class, 'Static_Site_Importer_' ) ) {
			$path = dirname( __DIR__ ) . '/includes/class-' . str_replace( '_', '-', strtolower( $class ) ) . '.php';
			if ( is_file( $path ) ) {
				require_once $path;
			}
		}
	}
);

require_once __DIR__ . '/fixtures/integration-modules.php';
// Core's parser classes only: this smoke stubs block-template-utils.php itself.
$ssi_includes = ( require __DIR__ . '/fixtures/wordpress-core-root.php' ) . '/wp-includes/';
if ( is_readable( $ssi_includes . 'class-wp-block-processor.php' ) ) {
	require_once $ssi_includes . 'html-api/class-wp-html-span.php';
	require_once $ssi_includes . 'class-wp-block-processor.php';
}
foreach ( array( 'class-wp-block-parser-block.php', 'class-wp-block-parser-frame.php', 'class-wp-block-parser.php' ) as $ssi_file ) {
	require_once $ssi_includes . $ssi_file;
}
/** Core's parse_blocks() without the filter. */
function parse_blocks( $content ) {
	return ( new WP_Block_Parser() )->parse( $content );
}

function sanitize_key( $key ) { // phpcs:ignore Universal.NamingConventions.NoReservedKeywordParameterNames.keyFound
	return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
}
function is_wp_error( $value ): bool {
	return $value instanceof WP_Error;
}
function get_option( $name, $default = false ) {
	return $default;
}
function get_post( $id ) {
	return $GLOBALS['ssi_posts'][ $id ] ?? null;
}
function get_permalink( $id ) {
	return 'http://shop.test/product/' . ( $GLOBALS['ssi_slugs'][ $id ] ?? $id ) . '/';
}
function home_url( $path = '' ) {
	return 'http://shop.test' . $path;
}
function wp_parse_url( $url, $component = -1 ) {
	return parse_url( $url, $component ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Stand-in for the WordPress wrapper.
}
function get_woocommerce_currency(): string {
	return 'EUR';
}
function wc_get_products( array $args ): array {
	return array_map( static fn( array $row ) => new SSI_Scorecard_Product( $row ), $GLOBALS['ssi_products'] );
}
function wp_get_post_terms( $id, $taxonomy, $args ): array {
	return $GLOBALS['ssi_terms'][ $id ] ?? array();
}
// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Minimal query API presence for the template resolver.
class WP_Query {}
function get_block_templates( $query, $type ): array {
	return array_map( static fn( string $slug ) => (object) array( 'slug' => $slug, 'source' => 'plugin' ), $GLOBALS['ssi_templates'] );
}

/** WooCommerce's Product JSON-LD generator, reduced to the fields compared. */
class WC_Structured_Data {
	private $data = array();
	public function generate_product_data( $product ) {
		$this->data[] = array( '@type' => 'Product', 'name' => $product->get_name(), 'offers' => array( array( '@type' => 'Offer', 'price' => $product->get_price(), 'priceCurrency' => get_woocommerce_currency(), 'availability' => 'https://schema.org/InStock' ) ) );
	}
	public function get_data() { return $this->data; }
}

/** WooCommerce's product base class. */
class WC_Product {}

/** WordPress's post object. */
class WP_Post {
	public $post_content = '';
}

/** Minimal WC_Product reader surface. */
class SSI_Scorecard_Product extends WC_Product {
	public function __construct( private array $row ) {}
	public function get_id() { return $this->row['id']; }
	public function get_name() { return $this->row['name']; }
	public function get_slug() { return $this->row['slug']; }
	public function get_price() { return $this->row['price']; }
	public function get_regular_price() { return $this->row['price']; }
	public function get_sale_price() { return ''; }
	public function get_sku() { return ''; }
	public function get_image_id() { return $this->row['image'] ?? 0; }
	public function get_gallery_image_ids() { return array(); }
	public function get_type() { return 'simple'; }
	public function get_children() { return array(); }
}

$assert = static function ( bool $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "FAIL: $message\n" );
		exit( 1 );
	}
};
$product = static fn( string $slug, string $name, string $price ): array => array(
	'source_url'    => 'https://shop.example/products/' . $slug,
	'name'          => $name,
	'slug'          => $slug,
	'price'         => $price,
	'regular_price' => $price,
	'sale_price'    => null,
	'currency'      => 'EUR',
	'sku'           => null,
	'images'        => array( 'https://shop.example/' . $slug . '.webp' ),
	'categories'    => array( 'Aretes' ),
	'variants'      => array(),
	'description'   => '',
	'available'     => true,
	'evidence'      => array( 'extractor' => 'json-ld', 'locator' => 'script[type="application/ld+json"]' ),
);
$catalog_file = static fn( array $products, bool $complete = true ): array => array(
	'path'    => 'commerce-catalog.json',
	'content' => json_encode(
		array(
			'schema'          => 'data-liberation/commerce-catalog/v1',
			'platform'        => 'generic',
			'extractors_used' => array( 'json-ld' ),
			'complete'        => $complete,
			'product_count'   => count( $products ),
			'omissions'       => array(),
			'products'        => $products,
		)
	),
);
// The capture's catalog report rides in the artifact beside the site files;
// the commerce module takes it out before compilation.
$intake = static function ( array $files ) use ( $assert ): array {
	$taken = Static_Site_Importer_Entity_Materializer_Registry::filter(
		'artifact_commerce_catalog',
		array(
			'artifact' => array( 'files' => array_merge( array( array( 'path' => 'index.html', 'content' => '<p>Shop</p>' ) ), $files ) ),
			'catalog'  => null,
		),
		null
	);
	$assert( array( 'index.html' ) === array_column( $taken['artifact']['files'], 'path' ), 'the catalog report never reaches the compiler' );
	return null === $taken['catalog'] ? array() : array( 'commerce_catalog' => $taken['catalog'] );
};
$lifecycle = array( 'entities' => array( 'products' => array( 'adapter' => array( 'provider' => 'woocommerce' ) ) ) );
$receipt   = array(
	'status' => 'completed',
	'plan'   => array(
		'schema'         => 'blocks-engine/wordpress-site-plan/v2',
		'source'         => array( 'source_hash' => 'commerce-scorecard-smoke', 'provenance' => array() ),
		'pages'          => array(),
		'template_parts' => array(),
		'assets'         => array(),
		'writes'         => array(),
	),
	'theme'  => array( 'slug' => 'commerce-scorecard-smoke', 'dir' => '/tmp/commerce-scorecard-smoke' ),
);
$report = static function ( array $args, array $lifecycle ) use ( $receipt ): array {
	$projection = Static_Site_Importer_Receipt_Projection::compose( $receipt, $args, $lifecycle, array(), array(), 'commerce-scorecard-smoke', array(), array() );
	$data       = json_decode( json_encode( $projection['report']->to_array() ), true );
	$data['finding_packets'] = Static_Site_Importer_Finding_Packets::finding_packets( $data );
	return $data;
};

$GLOBALS['ssi_products']  = array(
	array( 'id' => 11, 'name' => 'Aretes colgantes de mariposa dorados', 'slug' => 'aretes-colgantes-de-mariposa-dorados', 'price' => '15', 'image' => 10 ),
	array( 'id' => 12, 'name' => 'Collar Luna', 'slug' => 'collar-luna-2', 'price' => '22.50', 'image' => 13 ),
);
$GLOBALS['ssi_terms']     = array( 11 => array( 'Aretes' ), 12 => array( 'Aretes' ) );
$GLOBALS['ssi_slugs']     = array( 11 => 'aretes-colgantes-de-mariposa-dorados', 12 => 'collar-luna-2' );
$GLOBALS['ssi_templates'] = array( 'single-product', 'archive-product', 'page-cart', 'page-checkout' );

// Pass: every source product exists at its price, matched by slug or by name.
$pass = $report( $intake( array( $catalog_file( array( $product( 'aretes-colgantes-de-mariposa-dorados', 'Aretes colgantes de mariposa dorados', '15.00' ), $product( 'collar-luna', 'Collar  luna', '22.50' ) ) ) ) ), $lifecycle )['commerce_scorecard'];
$assert( 'static-site-importer/commerce-scorecard/v1' === $pass['schema'] && false === $pass['gating'], 'the section is the non-gating v1 scorecard' );
$parity = $pass['checks']['catalog_parity'];
$assert( 'pass' === $parity['status'], 'a matching catalog passes: ' . json_encode( $parity ) );
$assert( 2 === $parity['measured']['matched'] && 0 === $parity['measured']['extra_count'] && false === $parity['measured']['currency_mismatch'], 'both products matched (one by name), none extra, same currency' );
$assert( array( 'missing_count_max' => 0, 'price_mismatch_count_max' => 0, 'category_mismatch_count_max' => 0, 'currency_mismatch_count_max' => 0 ) === $parity['pass_threshold'], 'provisional thresholds are visible' );
$assert( 'pass' === $pass['checks']['template_coverage']['status'] && 'archive-product' === $pass['checks']['template_coverage']['measured']['page_types']['product_category']['resolved'], 'product categories resolve to the archive template through the hierarchy' );
$assert( 'not_measured' === $pass['checks']['purchase_flow']['status'] && 'browser' === $pass['checks']['purchase_flow']['measured_by'], 'the purchase flow is measured in the browser, not at import' );

// Fail: a source product the store lacks and a mispriced one each become an SSI finding.
$GLOBALS['ssi_templates'] = array( 'single-product', 'archive-product' );
$data   = $report( $intake( array( $catalog_file( array( $product( 'aretes-colgantes-de-mariposa-dorados', 'Aretes colgantes de mariposa dorados', '18.00' ), $product( 'pulsera-sol', 'Pulsera Sol', '9.99' ) ) ) ) ), $lifecycle );
$parity = $data['commerce_scorecard']['checks']['catalog_parity'];
$assert( 'fail' === $parity['status'], 'a missing and a mispriced product fail' );
$assert( array( 'pulsera-sol' ) === $parity['measured']['missing'] && 1 === $parity['measured']['missing_count'], 'the missing source product is named' );
$assert( array( array( 'product' => 'aretes-colgantes-de-mariposa-dorados', 'source' => '18.00', 'woo' => '15.00' ) ) === $parity['measured']['price_mismatches'], 'the price mismatch records both prices' );
$assert( array( 'collar-luna-2' ) === $parity['measured']['extra'], 'a store product the complete catalog lacks is extra' );
$assert( array( 'cart', 'checkout' ) === $data['commerce_scorecard']['checks']['template_coverage']['measured']['uncovered'], 'missing cart and checkout templates are uncovered' );
$packets = array_values( array_filter( $data['finding_packets']['packets'], static fn( array $packet ): bool => 'commerce_scorecard_check' === $packet['type'] ) );
$assert( array( 'commerce_scorecard_catalog_parity', 'commerce_scorecard_template_coverage', 'commerce_scorecard_url_continuity', 'commerce_scorecard_structured_data', 'commerce_scorecard_operator_readiness' ) === array_map( static fn( array $packet ): string => $packet['observed']['reason_code'], $packets ), 'each failing check is one finding packet' );
$assert( 'static-site-importer' === $packets[0]['owner'] && 1 === $packets[0]['observed']['measured']['missing_count'] && 0 === $packets[0]['expected']['pass_threshold']['missing_count_max'], 'packets route to SSI with measured values and thresholds' );

// A sampled catalog skips the count comparison and cannot pass.
$sampled = $report( $intake( array( $catalog_file( array( $product( 'aretes-colgantes-de-mariposa-dorados', 'Aretes colgantes de mariposa dorados', '15.00' ) ), false ) ) ), $lifecycle )['commerce_scorecard']['checks']['catalog_parity'];
$assert( 'not_measured' === $sampled['status'] && 'source_catalog_incomplete' === $sampled['reason'], 'a matching sampled catalog is not measured, never a pass' );
$assert( 'skipped_incomplete_catalog' === $sampled['measured']['count_comparison'] && null === $sampled['measured']['extra'], 'extra products are not counted against a sample' );

// Not measured: a store import without a catalog says so instead of passing.
$absent = $report( $intake( array() ), $lifecycle )['commerce_scorecard']['checks']['catalog_parity'];
$assert( 'not_measured' === $absent['status'] && 'source_catalog_absent' === $absent['reason'] && 2 === $absent['measured']['woo_count'], 'an absent catalog is not measured' );
$invalid = $report( $intake( array( array( 'path' => 'commerce-catalog.json', 'content' => '{"schema":"other"}' ) ) ), $lifecycle )['commerce_scorecard']['checks']['catalog_parity'];
$assert( 'not_measured' === $invalid['status'] && 'source_catalog_schema' === $invalid['reason'], 'a catalog with another schema is not measured' );

// A non-commerce import carries no commerce scorecard.
$assert( array() === ( $report( array(), array() )['commerce_scorecard'] ?? array() ), 'a non-commerce import omits the section' );

// Phase 2 checks through the import path: the materialized page is scanned,
// Woo's JSON-LD is generated from product data, and readiness projects the
// storefront receipt.
$GLOBALS['ssi_posts'][48]               = new WP_Post();
$GLOBALS['ssi_posts'][48]->post_content = '<!-- wp:paragraph --><p>Aretes colgantes de mariposa dorados: € 15,00</p><!-- /wp:paragraph -->';
$with_page                = $receipt;
$with_page['wordpress']   = array( array( 'id' => 48, 'source_path' => 'website/index.html' ) );
$projection               = Static_Site_Importer_Receipt_Projection::compose( $with_page, $intake( array( $catalog_file( array( $product( 'aretes-colgantes-de-mariposa-dorados', 'Aretes colgantes de mariposa dorados', '15.00' ) ), false ) ) ), $lifecycle, array(), array(), 'commerce-scorecard-smoke', array(), array() );
$checks                   = json_decode( json_encode( $projection['report']->to_array() ), true )['commerce_scorecard']['checks'];
$assert( array( 'catalog_parity', 'template_coverage', 'purchase_flow', 'bound_commerce_ui', 'url_continuity', 'structured_data', 'content_ownership', 'operator_readiness' ) === array_keys( $checks ), 'the scorecard carries all eight checks' );
$assert( 'fail' === $checks['bound_commerce_ui']['status'] && array( 'price_text' => 1 ) === $checks['bound_commerce_ui']['measured']['static_by_kind'], 'a literal price on the imported page is a static lookalike' );
$assert( array( 'name' => 1, 'price' => 1 ) === $checks['content_ownership']['measured']['by_field'], 'the page hardcodes the product name and price' );
$assert( 'pass' === $checks['structured_data']['status'] && 1 === $checks['structured_data']['measured']['compared_count'], 'Woo JSON-LD generated at import matches the sampled product' );
$assert( true === $checks['operator_readiness']['advisory'] && in_array( $checks['operator_readiness']['status'], array( 'pass', 'fail' ), true ), 'readiness projects the storefront receipt as an advisory check: ' . json_encode( $checks['operator_readiness'] ) );
$assert( 'fail' === $checks['url_continuity']['status'] && '/product/aretes-colgantes-de-mariposa-dorados' === $checks['url_continuity']['measured']['unresolved'][0]['expected'] && 'core_slug_guess_only' === $checks['url_continuity']['measured']['unresolved'][0]['reason'], 'a source /products/ URL that only core\'s 404 slug guess would reach is unresolved: ' . json_encode( $checks['url_continuity'] ) );

// Each check measured directly: pass, fail and not measured.
$slug    = 'aretes-colgantes-de-mariposa-dorados';
$catalog = Static_Site_Importer_Commerce_Catalog::normalize( json_decode( $catalog_file( array( $product( $slug, 'Aretes colgantes de mariposa dorados', '15.00' ) ) )['content'], true ) );
$woo     = array(
	array( 'id' => 11, 'name' => 'Aretes colgantes de mariposa dorados', 'slug' => $slug, 'price' => '15', 'permalink' => '/product/' . $slug . '/', 'structured_data' => array( 'name' => 'Aretes colgantes de mariposa dorados', 'price' => '15.00', 'currency' => 'EUR', 'availability' => 'InStock' ) ),
);
$scan    = static fn( string $markup, array $context = array() ): array => Static_Site_Importer_Commerce_Scorecard::measure( $catalog, $woo, 'EUR', null, $context + array( 'documents' => array( 'templates/archive-product.html' => $markup ) ) )['checks'];
// A Woo product card whose add-to-cart button SSI binds to the product.
$bound_card = '<!-- wp:woocommerce/product-collection {"query":{"woocommerceHandPickedProducts":[11]}} --><div><!-- wp:woocommerce/product-template --><!-- wp:post-title /--><!-- wp:woocommerce/product-price /--><!-- wp:buttons {"metadata":{"staticSiteImporterItemSlot":{"role":"add_to_cart"}}} --><div class="wp-block-buttons"><!-- wp:button {"className":"add-to-cart-button"} --><div class="wp-block-button add-to-cart-button"><button>Añadir</button></div><!-- /wp:button --></div><!-- /wp:buttons --><!-- /wp:woocommerce/product-template --></div><!-- /wp:woocommerce/product-collection -->';
// The same card with the price as paragraph text and an unbound button.
$static = '<!-- wp:woocommerce/product-collection --><div><!-- wp:woocommerce/product-template --><!-- wp:paragraph --><p><span>€&nbsp;15,00</span></p><!-- /wp:paragraph --><!-- /wp:woocommerce/product-template --></div><!-- /wp:woocommerce/product-collection --><!-- wp:button --><div class="wp-block-button"><a class="wp-block-button__link">Add to cart</a></div><!-- /wp:button -->';

$ui = $scan( $bound_card )['bound_commerce_ui'];
$assert( 'pass' === $ui['status'] && array( 'ssi:item_slot:add_to_cart' => 1, 'woocommerce/product-collection' => 1, 'woocommerce/product-price' => 1, 'woocommerce/product-template' => 1 ) === $ui['measured']['bound_by_kind'], 'native and SSI-bound commerce blocks pass: ' . json_encode( $ui ) );
$ui = $scan( $static, array( 'regions' => array( array( 'document' => 'website/index.html', 'block' => 'product_grids', 'text' => 'skipped' ) ) ) )['bound_commerce_ui'];
$assert( 'fail' === $ui['status'] && array( 'add_to_cart' => 1, 'price_text' => 1, 'unbound_product_region' => 1 ) === $ui['measured']['static_by_kind'], 'a static price in a product template, an unbound add-to-cart button and an unbound grid are lookalikes: ' . json_encode( $ui['measured'] ) );
$ui = Static_Site_Importer_Commerce_Scorecard::measure( $catalog, $woo, 'EUR', null )['checks'];
$assert( 'block_documents_unavailable' === $ui['bound_commerce_ui']['reason'] && 'block_documents_unavailable' === $ui['content_ownership']['reason'], 'without block documents bound UI and content ownership are not measured' );

$owned = $scan( $bound_card )['content_ownership'];
$assert( 'pass' === $owned['status'] && 'source_catalog' === $owned['measured']['reference'], 'product data rendered by bound blocks passes' );
$owned = $scan( $static )['content_ownership'];
$assert( 'fail' === $owned['status'] && array( 'price' => 1 ) === $owned['measured']['by_field'] && 'templates/archive-product.html' === $owned['measured']['hardcoded'][0]['document'], 'a literal catalog price in a template is hardcoded' );

// Only a product-shaped text counts: the element's text is essentially the
// price or name, or it sits in a product template or card (image, name and
// price). A name or price mentioned in prose is editorial copy.
$paragraph = static fn( string $text ): string => '<!-- wp:paragraph --><p>' . $text . '</p><!-- /wp:paragraph -->';
$product_shaped = array(
	'prose: money in a blog sentence'                => array( $paragraph( 'I went to Whole Foods and bought $200 worth of ingredients and started experimenting.' ), array(), array() ),
	'prose: a policy threshold'                      => array( $paragraph( 'Orders ship via UPS. Shipping is free for orders over €15,00 within the country.' ), array(), array() ),
	'prose: a short banner with a price'             => array( $paragraph( 'Free shipping on orders over € 15,00' ), array(), array() ),
	'prose: product name in banner copy'             => array( $paragraph( 'Announcing Aretes colgantes de mariposa dorados™ - Available Jan 2027' ), array(), array() ),
	'prose: product name in a blog sentence'         => array( $paragraph( 'Our brand new Aretes colgantes de mariposa dorados have arrived, and we love them.' ), array(), array() ),
	'prose: price and name in a sentence'            => array( $paragraph( 'Last year the Aretes colgantes de mariposa dorados sold for € 15,00 at the spring market in town.' ), array(), array() ),
	'product: standalone price in product template'  => array( '<!-- wp:woocommerce/product-collection --><div><!-- wp:woocommerce/product-template -->' . $paragraph( '<span>€&nbsp;15,00</span>' ) . '<!-- /wp:woocommerce/product-template --></div><!-- /wp:woocommerce/product-collection -->', array( 'price_text' => 1 ), array( 'price' => 1 ) ),
	'product: standalone price on a page'            => array( $paragraph( 'Sale price € 15,00' ), array( 'price_text' => 1 ), array( 'price' => 1 ) ),
	'product: name next to its price'                => array( $paragraph( 'Aretes colgantes de mariposa dorados: € 15,00' ), array( 'price_text' => 1 ), array( 'name' => 1, 'price' => 1 ) ),
	'product: name alone as a heading'               => array( '<!-- wp:heading --><h2>Aretes colgantes de mariposa dorados</h2><!-- /wp:heading -->', array(), array( 'name' => 1 ) ),
	'navigation: name linking to a collection'       => array( $paragraph( '<a href="/tag/aretes/">Aretes colgantes de mariposa dorados</a>' ), array(), array() ),
	'navigation: image tile linking to a collection' => array( '<!-- wp:group --><div class="wp-block-group"><!-- wp:image --><figure class="wp-block-image"><a href="/product-category/aretes/"><img src="a.webp" alt=""/></a></figure><!-- /wp:image -->' . $paragraph( '<a href="/product-category/aretes/"><mark>Aretes colgantes de mariposa dorados</mark></a>' ) . '</div><!-- /wp:group -->', array(), array() ),
	'product: name linking to the product'           => array( '<!-- wp:heading --><h3><a href="/product/aretes-colgantes-de-mariposa-dorados/"> Aretes colgantes de mariposa dorados </a></h3><!-- /wp:heading -->', array(), array( 'name' => 1 ) ),
	'product: name linking to its source URL'        => array( $paragraph( '<a href="https://shop.example/products/aretes-colgantes-de-mariposa-dorados?variant=1">Aretes colgantes de mariposa dorados</a>' ), array(), array( 'name' => 1 ) ),
	'product: name beside a collection link'         => array( $paragraph( 'Aretes colgantes de mariposa dorados <a href="/tag/aretes/">Shop</a>' ), array(), array( 'name' => 1 ) ),
	'product: card with image, title and price'      => array( '<!-- wp:group --><div class="wp-block-group"><!-- wp:image --><figure class="wp-block-image"><img src="a.webp" alt=""/></figure><!-- /wp:image --><!-- wp:heading --><h3>Aretes colgantes de mariposa dorados – hechos a mano</h3><!-- /wp:heading -->' . $paragraph( '€ 15,00' ) . '</div><!-- /wp:group -->', array( 'price_text' => 1 ), array( 'name' => 1, 'price' => 1 ) ),
);
foreach ( $product_shaped as $case => [ $markup, $ui_kinds, $owned_fields ] ) {
	$checks = $scan( $markup );
	$kinds  = $checks['bound_commerce_ui']['measured']['static_by_kind'] ?? array();
	$assert( $ui_kinds === $kinds, $case . ': bound_commerce_ui ' . json_encode( $checks['bound_commerce_ui'] ) );
	$assert( $owned_fields === $checks['content_ownership']['measured']['by_field'], $case . ': content_ownership ' . json_encode( $checks['content_ownership']['measured'] ) );
}

// A services page that prices its own offers is editorial, even where an offer
// shares a product's name. A price the store holds, a price in a template or
// beside bound commerce, and a price in a product card stay reported.
$offer       = static fn( string $price, string $heading = 'Aretes colgantes de mariposa dorados' ): string => '<!-- wp:group --><div class="wp-block-group">' . $paragraph( $heading ) . $paragraph( 'Workshop, 2 hours' ) . $paragraph( $price ) . '</div><!-- /wp:group -->';
$services    = $offer( 'fee € 48' ) . $offer( 'fee 30 to € 50', 'Garden workshop' );
$both        = array( array( 'price_text' => 1 ), array( 'name' => 1, 'price' => 1 ) );
$unsold      = array( array( 'price_text' => 1 ), array( 'name' => 1 ) );
$offer_cases = array(
	'offers the store does not sell'      => array( 'pages/services.html', $services, array(), array() ),
	'the hardcoded product price'         => array( 'pages/services.html', $offer( '€ 15,00' ), ...$both ),
	'a product name with another price'   => array( 'pages/services.html', $paragraph( 'Aretes colgantes de mariposa dorados: € 48' ), ...$unsold ),
	'a product name without a price'      => array( 'pages/services.html', $paragraph( 'Aretes colgantes de mariposa dorados' ), array(), array( 'name' => 1 ) ),
	'a name among several prices'         => array( 'pages/services.html', '<!-- wp:group --><div class="wp-block-group">' . $paragraph( 'Aretes colgantes de mariposa dorados' ) . $paragraph( '€ 48' ) . $paragraph( '€ 50' ) . '</div><!-- /wp:group -->', array(), array( 'name' => 1 ) ),
	'an unknown price in a template'      => array( 'templates/page.html', $offer( '€ 48' ), ...$unsold ),
	'an unknown price beside a bound buy' => array( 'pages/product.html', $offer( '€ 48' ) . '<!-- wp:woocommerce/single-product {"productId":11} --><div></div><!-- /wp:woocommerce/single-product -->', ...$unsold ),
	'an unknown price in a product card'  => array( 'pages/services.html', '<!-- wp:group --><div class="wp-block-group"><!-- wp:image --><figure class="wp-block-image"><img src="a.webp" alt=""/></figure><!-- /wp:image -->' . $offer( '€ 48' ) . '</div><!-- /wp:group -->', ...$unsold ),
);
foreach ( $offer_cases as $case => [ $document, $markup, $ui_kinds, $owned_fields ] ) {
	$checks = $scan( '', array( 'documents' => array( $document => $markup ) ) );
	$assert( $ui_kinds === ( $checks['bound_commerce_ui']['measured']['static_by_kind'] ?? array() ), $case . ': bound_commerce_ui ' . json_encode( $checks['bound_commerce_ui'] ) );
	$assert( $owned_fields === $checks['content_ownership']['measured']['by_field'], $case . ': content_ownership ' . json_encode( $checks['content_ownership']['measured'] ) );
}

// A page can share its name with a product it sells: its heading is the page's
// own title. The product's own captured page, a page with another address, a
// product card and any other text stay reported.
$heading     = '<!-- wp:heading --><h2 class="wp-block-heading">Aretes colgantes de mariposa dorados</h2><!-- /wp:heading -->';
$card        = '<!-- wp:group --><div class="wp-block-group"><!-- wp:image --><figure class="wp-block-image"><img src="a.webp" alt=""/></figure><!-- /wp:image -->' . $heading . $paragraph( '€ 15,00' ) . '</div><!-- /wp:group -->';
$named       = array( 'name' => 1 );
$title_cases = array(
	'the heading of a page with that name'     => array( 'pages/website/' . $slug . '/index.html', $heading, array() ),
	'the heading of a page file with that name' => array( 'pages/' . $slug . '.html', $heading, array() ),
	'the heading of the product\'s own page'   => array( 'pages/website/products/' . $slug . '/index.html', $heading, $named ),
	'the heading of a page with another name'  => array( 'pages/website/services/index.html', $heading, $named ),
	'the heading of a template with that name' => array( 'templates/' . $slug . '.html', $heading, $named ),
	'a paragraph on a page with that name'     => array( 'pages/website/' . $slug . '/index.html', $paragraph( 'Aretes colgantes de mariposa dorados' ), $named ),
	'a product card on a page with that name'  => array( 'pages/website/' . $slug . '/index.html', $card, array( 'name' => 1, 'price' => 1 ) ),
);
foreach ( $title_cases as $case => [ $document, $markup, $owned_fields ] ) {
	$owned = $scan( '', array( 'documents' => array( $document => $markup ) ) )['content_ownership'];
	$assert( $owned_fields === $owned['measured']['by_field'], $case . ': content_ownership ' . json_encode( $owned['measured'] ) );
}

$routes = array(
	array( 'source' => '/products/' . $slug, 'kind' => 'product', 'label' => $slug, 'expected' => '/product/' . $slug . '/' ),
	array( 'source' => '/collections/aretes', 'kind' => 'collection', 'label' => '/collections/aretes', 'expected' => '/product-category/aretes/' ),
);
$urls = Static_Site_Importer_Commerce_Scorecard::url_continuity( $catalog, $woo, $routes, array( '/products/' . $slug => '/product/' . $slug . '/', '/collections/aretes' => '/product-category/aretes/' ) );
$assert( 'pass' === $urls['status'] && 2 === $urls['measured']['redirect_count'] && array( 'routes' ) === $urls['measured']['sources'], 'source product and collection URLs redirect to their Woo destinations; the catalog URL is the same route: ' . json_encode( $urls ) );
$routes[1]['source'] = '/collections/earrings';
$urls               = Static_Site_Importer_Commerce_Scorecard::url_continuity( null, $woo, $routes, array() );
$assert( 'fail' === $urls['status'] && array( 'core_slug_guess_only', 'no_redirect' ) === array_column( $urls['measured']['unresolved'], 'reason' ), 'without redirects the source URLs do not resolve: ' . json_encode( $urls['measured']['unresolved'] ) );
$assert( 'source_catalog_absent_and_no_routes' === Static_Site_Importer_Commerce_Scorecard::url_continuity( null, $woo, array(), array() )['reason'], 'no catalog and no routes is not measured' );
$listing                              = $catalog;
$listing['products'][0]['source_url'] = 'https://shop.example/products';
$assert( 'no_source_commerce_urls' === Static_Site_Importer_Commerce_Scorecard::url_continuity( $listing, $woo, array(), array() )['reason'], 'a catalog URL naming the listing a product was read from is not a product URL' );
$split                                = $catalog;
$split['products']                    = array( array_merge( $catalog['products'][0], array( 'name' => 'Ribbon 5000/Roll', 'slug' => 'ribbon-5000-roll', 'source_url' => 'https://shop.example/ribbons/ribbon-5000/roll' ) ) );
$split_urls                           = Static_Site_Importer_Commerce_Scorecard::url_continuity( $split, $woo, array(), array() );
$assert( '/ribbons/ribbon-5000/roll' === ( $split_urls['measured']['unresolved'][0]['source'] ?? '' ) && 0 === $split_urls['measured']['skipped_catalog_listing_urls'], 'a product URL split by a slash in the name is measured, not skipped as a listing: ' . json_encode( $split_urls ) );

$assert( 'pass' === Static_Site_Importer_Commerce_Scorecard::structured_data( $catalog, $woo )['status'], 'JSON-LD matching the catalog passes' );
$off                                       = $woo;
$off[0]['structured_data']['currency']     = 'USD';
$off[0]['structured_data']['availability'] = 'OutOfStock';
$json                                      = Static_Site_Importer_Commerce_Scorecard::structured_data( $catalog, $off );
$assert( 'fail' === $json['status'] && array( 'currency' => 1, 'availability' => 1 ) === $json['measured']['by_field'], 'a store currency and stock status unlike the source fail: ' . json_encode( $json ) );
$bare = $woo;
unset( $bare[0]['structured_data'] );
$assert( 'woocommerce_structured_data_unavailable' === Static_Site_Importer_Commerce_Scorecard::structured_data( $catalog, $bare )['reason'] && 'source_catalog_absent' === Static_Site_Importer_Commerce_Scorecard::structured_data( null, $woo )['reason'], 'without Woo structured data or a catalog it is not measured' );

$ready = Static_Site_Importer_Commerce_Scorecard::operator_readiness( array( 'checkout_available' => true, 'payment_ready' => false, 'shipping' => array( 'has_enabled_method' => false ), 'missing_operator_configuration' => array( 'usable_payment_gateway', 'shipping_method' ) ) );
$assert( 'fail' === $ready['status'] && true === $ready['advisory'] && 2 === $ready['measured']['missing_operator_configuration_count'], 'missing payment and shipping fail the advisory readiness check' );
$assert( 'info' === Static_Site_Importer_Commerce_Scorecard::findings( array(), array( 'checks' => array( 'operator_readiness' => $ready ) ) )[0]['severity'], 'the readiness finding is informational' );
$assert( 'pass' === Static_Site_Importer_Commerce_Scorecard::operator_readiness( array( 'checkout_available' => true, 'missing_operator_configuration' => array() ) )['status'], 'a configured store is ready' );
$card = Static_Site_Importer_Commerce_Scorecard::report_card_rows( '# Report card', array( 'checks' => array( 'operator_readiness' => $ready ) ) );
$assert( str_contains( $card, '## Commerce scorecard (signals only)' ) && str_contains( $card, '| operator_readiness | fail, advisory |' ), 'the owner report card lists commerce rows' );

// Store page types leave the theme scorecard's template hierarchy.
$plan = Static_Site_Importer_Woo_Routes::scorecard(
	array(
		'pages'    => array( array( 'route' => '/', 'post_type' => 'page' ), array( 'route' => '/products/aretes/', 'post_type' => 'product' ) ),
		'archives' => array( array( 'route' => '/collections/aretes', 'taxonomy' => 'product_cat', 'slug' => 'aretes' ), array( 'route' => '/blog/news', 'taxonomy' => 'category', 'slug' => 'news' ) ),
	),
	array( 'page', 'product' ),
	static fn( $id ): ?string => null
);
$assert( array( '/' ) === array_column( $plan['pages'], 'route' ) && array( 'category' ) === array_column( $plan['archives'], 'taxonomy' ) && ! isset( $plan['shop'] ), 'product pages, product archives and the shop are graded by the commerce scorecard only' );

// The import summary carries a compact commerce verdict, parallel to the theme scorecard's.
$summary_of    = static fn( array $statuses ): array => Static_Site_Importer_Commerce_Scorecard::summary(
	array(),
	array(
		'checks' => array_map(
			static fn( $status ): array => is_array( $status ) ? $status : array( 'status' => $status ),
			$statuses
		),
	)
);
$advisory_fail = array(
	'status'   => 'fail',
	'advisory' => true,
);
$deferred      = array(
	'status'      => 'not_measured',
	'measured_by' => 'browser',
);
$compact       = $summary_of(
	array(
		'catalog_parity'     => 'fail',
		'template_coverage'  => 'pass',
		'purchase_flow'      => $deferred,
		'structured_data'    => 'not_measured',
		'operator_readiness' => $advisory_fail,
	)
);
$assert(
	array(
		'gating'           => false,
		'status'           => 'fail',
		'check_count'      => 5,
		'failing_checks'   => array( 'catalog_parity' ),
		'advisory_failing' => array( 'operator_readiness' ),
		'not_measured'     => array( 'structured_data' ),
		'deferred'         => array( 'purchase_flow' ),
	) === $compact,
	'a failing non-advisory check fails the summary; a browser-measured check is deferred: ' . json_encode( $compact )
);
// Status table: checks measured outside the import never decide its status.
$status_table = array(
	'all import checks pass, purchase_flow deferred'     => array(
		array(
			'catalog_parity'    => 'pass',
			'template_coverage' => 'pass',
			'purchase_flow'     => $deferred,
		),
		'pass',
	),
	'advisory failure beside passing import checks'      => array(
		array(
			'catalog_parity'     => 'pass',
			'template_coverage'  => 'pass',
			'purchase_flow'      => $deferred,
			'operator_readiness' => $advisory_fail,
		),
		'pass',
	),
	'an unmeasured import check is not a pass'           => array(
		array(
			'catalog_parity'  => 'pass',
			'structured_data' => 'not_measured',
			'purchase_flow'   => $deferred,
		),
		'not_measured',
	),
	'an unmeasured check without measured_by is not deferred' => array(
		array(
			'catalog_parity' => 'pass',
			'purchase_flow'  => 'not_measured',
		),
		'not_measured',
	),
	'a failing import check fails beside a deferred one' => array(
		array(
			'catalog_parity' => 'fail',
			'purchase_flow'  => $deferred,
		),
		'fail',
	),
	'deferred checks alone measure nothing'              => array( array( 'purchase_flow' => $deferred ), 'not_measured' ),
	'advisory checks alone measure nothing'              => array( array( 'operator_readiness' => $advisory_fail ), 'not_measured' ),
);
foreach ( $status_table as $case => list( $statuses, $expected ) ) {
	$got = $summary_of( $statuses );
	$assert( $expected === $got['status'], $case . ': expected ' . $expected . ', got ' . json_encode( $got ) );
}
$assert( array() === Static_Site_Importer_Commerce_Scorecard::summary( array(), array() ), 'no checks, no summary' );
$measured_summary = Static_Site_Importer_Commerce_Scorecard::summary( array(), array( 'checks' => $checks ) );
$assert( count( $checks ) === $measured_summary['check_count'] && array( 'purchase_flow' ) === $measured_summary['deferred'] && ! in_array( 'purchase_flow', $measured_summary['not_measured'], true ), 'the summary counts every measured check and defers the browser-measured one: ' . json_encode( $measured_summary ) );

$projected = Static_Site_Importer_Diagnostic_Projection::import_report_summary(
	array( 'commerce_scorecard' => array( 'checks' => array( 'catalog_parity' => array( 'status' => 'fail' ) ) ) ),
	array()
);
$assert( 'fail' === ( $projected['commerce_scorecard']['status'] ?? null ) && array( 'catalog_parity' ) === $projected['commerce_scorecard']['failing_checks'], 'import_report_summary carries the module\'s commerce summary: ' . json_encode( $projected['commerce_scorecard'] ?? null ) );
$assert( ! array_key_exists( 'commerce_scorecard', Static_Site_Importer_Diagnostic_Projection::import_report_summary( array(), array() ) ), 'a non-commerce import summary omits commerce_scorecard' );

echo "PASS: commerce scorecard (minimal Woo API stand-ins; no live Woo runtime).\n";
