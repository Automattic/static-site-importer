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
	return null;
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

/** Minimal WC_Product reader surface. */
class SSI_Scorecard_Product {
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
$GLOBALS['ssi_templates'] = array( 'single-product', 'archive-product', 'page-cart', 'page-checkout' );

// Pass: every source product exists at its price, matched by slug or by name.
$pass = $report( $intake( array( $catalog_file( array( $product( 'aretes-colgantes-de-mariposa-dorados', 'Aretes colgantes de mariposa dorados', '15.00' ), $product( 'collar-luna', 'Collar  luna', '22.50' ) ) ) ) ), $lifecycle )['commerce_scorecard'];
$assert( 'static-site-importer/commerce-scorecard/v1' === $pass['schema'] && false === $pass['gating'], 'the section is the non-gating v1 scorecard' );
$parity = $pass['checks']['catalog_parity'];
$assert( 'pass' === $parity['status'], 'a matching catalog passes: ' . json_encode( $parity ) );
$assert( 2 === $parity['measured']['matched'] && 0 === $parity['measured']['extra_count'] && false === $parity['measured']['currency_mismatch'], 'both products matched (one by name), none extra, same currency' );
$assert( array( 'missing_count_max' => 0, 'price_mismatch_count_max' => 0, 'category_mismatch_count_max' => 0, 'currency_mismatch_count_max' => 0 ) === $parity['pass_threshold'], 'provisional thresholds are visible' );
$assert( 'pass' === $pass['checks']['template_coverage']['status'] && 'archive-product' === $pass['checks']['template_coverage']['measured']['page_types']['product_category']['resolved'], 'product categories resolve to the archive template through the hierarchy' );
$assert( 'not_measured' === $pass['checks']['purchase_flow']['status'], 'the purchase flow is measured in the browser, not at import' );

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
$assert( array( 'commerce_scorecard_catalog_parity', 'commerce_scorecard_template_coverage' ) === array_map( static fn( array $packet ): string => $packet['observed']['reason_code'], $packets ), 'each failing check is one finding packet' );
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

echo "PASS: commerce scorecard (minimal Woo API stand-ins; no live Woo runtime).\n";
