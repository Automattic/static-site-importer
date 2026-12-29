<?php
/**
 * Source commerce catalog through real compilation, Woo seeding and the commerce scorecard.
 * Run: php tests/smoke-woo-commerce-catalog-products.php
 *
 * @package StaticSiteImporter
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals, Generic.Files.OneObjectStructurePerFile, WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Standalone Woo stand-ins.

require __DIR__ . '/smoke-woo-variable-product.php';
require_once dirname( __DIR__ ) . '/vendor/autoload.php';
require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-prepared-plan-application.php';
require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-site-plan-persistence.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlanResolver;

function get_woocommerce_currencies(): array {
	return array(
		'USD' => 'US dollar',
		'EUR' => 'Euro',
	);
}
function get_woocommerce_currency(): string {
	return get_option( 'woocommerce_currency', 'USD' );
}
function update_option( string $name, mixed $value ): bool {
	$GLOBALS['woo_test_options'][ $name ] = $value;
	return true;
}
function wp_get_post_terms( int $id, string $taxonomy, array $args = array() ): array {
	return array_map( static fn( int $term ): string => $GLOBALS['terms'][ $term ]['name'], wp_get_object_terms( $id, $taxonomy ) );
}
// The scorecard reads published products through wc_get_products(); expose the seeded ones.
function wc_get_products( array $args ): array {
	$products = array();
	foreach ( $GLOBALS['saved_products'] as $id => $product ) {
		if ( ! $product instanceof WC_Product_Variation ) {
			$products[] = new SSI_Catalog_Smoke_Product( $id, $product->data );
		}
	}
	return $products;
}

/** Read-only WC_Product surface over a seeded stand-in's recorded setters. */
class SSI_Catalog_Smoke_Product {
	public function __construct( private int $id, private array $data ) {}
	public function get_id(): int {
		return $this->id; }
	public function get_name(): string {
		return (string) ( $this->data['set_name'] ?? '' ); }
	public function get_slug(): string {
		return (string) ( $this->data['set_slug'] ?? '' ); }
	public function get_regular_price(): string {
		return (string) ( $this->data['set_regular_price'] ?? '' ); }
	public function get_sale_price(): string {
		return (string) ( $this->data['set_sale_price'] ?? '' ); }
	public function get_price(): string {
		return '' !== $this->get_sale_price() ? $this->get_sale_price() : $this->get_regular_price(); }
	public function get_sku(): string {
		return (string) ( $this->data['set_sku'] ?? '' ); }
	public function get_image_id(): int {
		return (int) ( $this->data['set_image_id'] ?? 0 ); }
	public function get_gallery_image_ids(): array {
		return (array) ( $this->data['set_gallery_image_ids'] ?? array() ); }
	public function get_type(): string {
		return 'simple'; }
	public function get_children(): array {
		return array(); }
}

$png     = base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aX1sAAAAASUVORK5CYII=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Fixture image bytes.
$cdn     = 'https://cdn.shop.example/items/aretes.jpg?s=small&f=webp';
$catalog = array(
	'schema'          => 'data-liberation/commerce-catalog/v1',
	'platform'        => 'generic',
	'extractors_used' => array( 'cards' ),
	'complete'        => true,
	'product_count'   => 2,
	'omissions'       => array(),
	'products'        => array(
		array(
			'source_url'    => 'https://shop.example/products/aretes-mariposa',
			'name'          => 'Aretes mariposa',
			'slug'          => 'aretes-mariposa',
			'price'         => '15.00',
			'regular_price' => '18.00',
			'sale_price'    => '15.00',
			'currency'      => 'EUR',
			'sku'           => 'AR-1',
			'images'        => array( $cdn, 'https://cdn.shop.example/never-captured.jpg' ),
			'categories'    => array( 'Aretes' ),
			'variants'      => array(),
			'description'   => 'Gold-plated butterfly earrings.',
			'available'     => true,
		),
		array(
			'source_url'    => 'https://shop.example/shop/p/collar-luna?variant=3',
			'name'          => 'Collar Luna',
			'slug'          => 'collar-luna',
			'price'         => '22.50',
			'regular_price' => null,
			'sale_price'    => null,
			'currency'      => 'EUR',
			'sku'           => null,
			'images'        => array(),
			'categories'    => array( 'Collares' ),
			'variants'      => array(),
			'description'   => null,
			'available'     => false,
		),
	),
);
// The page shows the earrings as a USD JSON-LD product; the source catalog is authoritative.
$artifact = array(
	'entrypoint' => 'index.html',
	'files'      => array(
		array(
			'path'    => 'index.html',
			'content' => '<main><h1>Store</h1></main>',
		),
		array(
			'path'    => 'products/aretes-mariposa/index.html',
			'content' => '<main><h1>Aretes mariposa</h1><script type="application/ld+json">{"@context":"https://schema.org","@type":"Product","name":"Aretes mariposa","offers":{"@type":"Offer","price":"15.00","priceCurrency":"USD"}}</script></main>',
		),
		array(
			'path'      => 'media/aretes.png',
			'content'   => $png,
			'mime_type' => 'image/png',
		),
		array(
			'path'    => 'commerce-catalog.json',
			'content' => json_encode( $catalog ),
		),
	),
);
$records = array( 'media/aretes.png' => array( 'source_urls' => array( $cdn ) ) );
$intake  = static fn( array $artifact ): array => Static_Site_Importer_Entity_Materializer_Registry::filter(
	'artifact_commerce_catalog',
	array(
		'artifact'            => $artifact,
		'catalog'             => null,
		'image_asset_records' => $records,
	),
	null
);

$reset();
$GLOBALS['saved_products'] = array();
$taken                     = $intake( $artifact );
$assert( ! in_array( 'commerce-catalog.json', array_column( $taken['artifact']['files'], 'path' ), true ), 'The catalog report never reaches the compiler as a site file.' );
$declarations = $taken['artifact']['metadata']['runtime_declarations'] ?? array();
$assert( 1 === count( $declarations ) && 'generic/products/v1' === $declarations[0]['payload']['schema'] && 2 === count( $declarations[0]['payload']['entities'] ), 'The catalog becomes the one product catalog declaration.', $declarations );
$assert( array( 'status' => 'declared', 'reason' => '', 'products' => 2, 'rejected' => 0 ) === $taken['catalog']['declaration'], 'The catalog records its declaration.', $taken['catalog']['declaration'] ?? null );
$assert( array( array( 'src' => 'media/aretes.png', 'alt' => 'Aretes mariposa' ) ) === $declarations[0]['payload']['entities'][0]['images'], 'Only images the capture exported are declared, as website-root paths.', $declarations[0]['payload']['entities'][0] );

$plan      = ( new ArtifactCompiler() )->compile( $taken['artifact'] )->toArray()['source_reports']['wordpress_site_plan'];
$resolved  = ( new WordPressSitePlanResolver() )->resolve(
	$plan,
	array(
		'theme_uri'            => 'https://example.test/theme',
		'runtime_capabilities' => array( 'products' ),
	)
);
$lifecycle = Static_Site_Importer_Entity_Materializer_Registry::plan_runtime_lifecycle( $plan, array( 'runtime_lifecycle_phase' => 'prepare' ) );
$lifecycle = Static_Site_Importer_Entity_Materializer_Registry::with_resolved_binding_manifests( $lifecycle, $resolved );
$assert( is_array( $lifecycle ), 'Catalog lifecycle validates.', $lifecycle );
// Exercise the production artifact-relative image resolver, not a hand-made image map.
$resolver = new ReflectionMethod( Static_Site_Importer_Prepared_Plan_Application::class, 'resolve_product_image_references' );
$images   = $resolver->invoke(
	null,
	$lifecycle,
	array(
		'plan'     => $plan,
		'resolved' => $resolved,
	)
);
$result   = Static_Site_Importer_Entity_Materializer_Registry::materialize_lifecycle_entities( $lifecycle, array( 'resolved_product_images' => $images ) );
$assert( null === $result['error'], 'Catalog materializes.', $result['error'] );

$by_slug = array();
foreach ( $GLOBALS['saved_products'] as $id => $product ) {
	$by_slug[ $product->data['set_slug'] ] = array( $id, $product->data );
}
$assert( array( 'aretes-mariposa', 'collar-luna' ) === array_keys( $by_slug ), 'Every catalog product seeds once, captured on a page or not.', array_keys( $by_slug ) );
$seeded_routes = array();
foreach ( $result['reports'] as $report ) {
	foreach ( $report['products'] ?? array() as $row ) {
		$seeded_routes[ $row['slug'] ?? '' ] = $row['source_route'] ?? null;
	}
}
$assert( array( 'aretes-mariposa' => '/products/aretes-mariposa', 'collar-luna' => '/shop/p/collar-luna' ) === $seeded_routes, 'Each seeded product keeps its catalog source URL path as its source route.', $seeded_routes );
$assert( 'EUR' === get_woocommerce_currency(), 'The catalog currency becomes the store currency over the page\'s JSON-LD USD.' );
$categories = static fn( string $slug ): array => wp_get_post_terms( $by_slug[ $slug ][0], 'product_cat' );
$assert( array( 'Aretes' ) === $categories( 'aretes-mariposa' ) && array( 'Collares' ) === $categories( 'collar-luna' ), 'Catalog categories become product_cat terms.' );
$earrings = $by_slug['aretes-mariposa'][1];
$assert( '18.00' === $earrings['set_regular_price'] && '15.00' === $earrings['set_sale_price'], 'Regular and sale prices come from the catalog.', $earrings );
$assert( 'AR-1' === $earrings['set_sku'] && 'Gold-plated butterfly earrings.' === $earrings['set_description'] && 'instock' === $earrings['set_stock_status'], 'SKU, description and stock come from the catalog.', $earrings );
$assert( ( $earrings['set_image_id'] ?? 0 ) > 0, 'The captured catalog image seeds the featured image.', $earrings );
$necklace = $by_slug['collar-luna'][1];
$assert( '22.50' === $necklace['set_regular_price'] && '' === $necklace['set_sale_price'] && 'outofstock' === $necklace['set_stock_status'], 'A product\'s current price is its regular price and an unavailable product is out of stock.', $necklace );

// The store now satisfies catalog_parity, including currency and categories.
$parity = static fn(): array => Static_Site_Importer_Commerce_Scorecard::from_import( array(), array( 'status' => 'completed' ), array( 'commerce_catalog' => $taken['catalog'] ) )['checks']['catalog_parity'];
$pass   = $parity();
$assert( 'pass' === $pass['status'] && false === $pass['measured']['currency_mismatch'] && 0 === $pass['measured']['category_mismatch_count'], 'The seeded store passes catalog_parity.', $pass );
$assert( 0 === $pass['pass_threshold']['currency_mismatch_count_max'] && 0 === $pass['pass_threshold']['category_mismatch_count_max'], 'Currency and category thresholds are visible.', $pass['pass_threshold'] );
update_option( 'woocommerce_currency', 'USD' );
$currency = $parity();
$assert( 'fail' === $currency['status'] && 1 === $currency['measured']['currency_mismatch_count'], 'A store currency other than the source\'s fails catalog_parity.', $currency );
update_option( 'woocommerce_currency', 'EUR' );
wp_set_object_terms( $by_slug['collar-luna'][0], array(), 'product_cat' );
$category = $parity();
$assert( 'fail' === $category['status'] && array( array( 'product' => 'collar-luna', 'categories' => array( 'Collares' ) ) ) === $category['measured']['category_mismatches'], 'A product missing its source category fails catalog_parity.', $category );

// A catalog another producer already declared stays authoritative; invalid rows degrade to findings.
$declared                                          = $artifact;
$declared['metadata']['runtime_declarations'][]    = array(
	'kind'        => 'entity_collection',
	'type'        => 'products',
	'source_path' => 'content-index.json',
	'payload'     => array(
		'schema'   => 'generic/products/v1',
		'entities' => array(),
	),
);
$kept = $intake( $declared );
$assert( 1 === count( $kept['artifact']['metadata']['runtime_declarations'] ) && 'product_catalog_already_declared' === $kept['catalog']['declaration']['reason'], 'An existing product catalog declaration is kept.', $kept['catalog']['declaration'] );
$catalog['products'][1]['price'] = null;
$invalid                         = $artifact;
$invalid['files'][3]['content']  = json_encode( $catalog );
$partial                         = $intake( $invalid );
$assert( 1 === count( $partial['artifact']['metadata']['runtime_declarations'][0]['payload']['entities'] ) && 1 === $partial['catalog']['declaration']['rejected'], 'An unpriced catalog row is rejected without dropping the others.', $partial['catalog']['declaration'] );
$assert( 'commerce_catalog_product_skipped' === ( $partial['findings'][0]['code'] ?? '' ) && '$.products[1].regular_price' === $partial['findings'][0]['path'], 'The rejected row is an intake finding.', $partial['findings'] );

// A product page's purchase panel read as a card is not a second product; a card on a listing or with its own page is.
$record = static fn( string $extractor, string $name, string $url ): array => array(
	'source_url' => 'https://shop.example' . $url,
	'name'       => $name,
	'slug'       => str_replace( ' ', '-', strtolower( $name ) ),
	'price'      => '5.00',
	'evidence'   => array( 'extractor' => $extractor ),
);
$panels = $artifact;

$panels['files'][3]['content'] = json_encode(
	array(
		'schema'        => 'data-liberation/commerce-catalog/v1',
		'product_count' => 6,
		'products'      => array(
			$record( 'cards', 'Delivery details', '/product/cr%C3%A8me/' ),
			$record( 'json-ld', 'crème', '/product/crème' ),
			$record( 'cards', 'Linked Soap', '/product/linked-soap' ),
			$record( 'json-ld', 'Listed Balm', '/shop' ),
			$record( 'cards', 'Listed Candle', '/shop' ),
			$record( 'cards', 'Lone Towel', '/product/undeclared' ),
		),
	)
);

$owned          = $intake( $panels );
$expected_names = array( 'crème', 'Linked Soap', 'Listed Balm', 'Listed Candle', 'Lone Towel' );
$assert( $expected_names === array_column( $owned['artifact']['metadata']['runtime_declarations'][0]['payload']['entities'], 'name' ), 'A card read from a declared product\'s own page is not seeded.', $owned['artifact']['metadata']['runtime_declarations'] );
$assert( $expected_names === array_column( $owned['catalog']['products'], 'name' ) && 5 === $owned['catalog']['product_count'] && 'product_page_card' === ( $owned['catalog']['omissions'][0]['reason'] ?? '' ), 'The scorecard compares the same products and the omission is recorded.', $owned['catalog'] );

// A slash in a name splits the product's URL; a listing URL is still never a product route.
$route = static fn( string $name, string $slug, string $path ): ?string => Static_Site_Importer_Commerce_Catalog::product_rows( array( array( 'name' => $name, 'slug' => $slug, 'source_url' => 'https://shop.example' . $path ) ) )[0]['source_route'] ?? null;
$assert( '/ribbons/ribbon-5000/roll' === $route( 'Ribbon 5000/Roll', 'ribbon-5000-roll', '/ribbons/ribbon-5000/roll' ), 'A URL split by a slash in the name is the product route.' );
$assert( '/ribbon-5000/roll' === $route( 'Ribbon 5000/Roll', 'roll', '/ribbon-5000/roll' ), 'A last-segment slug keeps its route.' );
$assert( null === $route( 'Oak Lamp', 'oak-lamp', '/oak/lamp' ) && null === $route( 'Ribbon 5000/Roll', 'ribbon-5000-roll', '/ribbons' ), 'A listing URL is not a product route.' );

echo "PASS: source commerce catalog seeds faithful WooCommerce products.\n";
