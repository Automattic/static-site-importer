<?php
/**
 * Smoke coverage for binding a detected product grid to its seeded products.
 *
 * A `html_product_grid_fallback` finding's products are seeded as real
 * WooCommerce products through the standard shop adapter (proven by
 * tests/smoke-product-materializer.php). This file proves the *binding* half:
 * a detected grid resolves to the native `woocommerce/product-collection`
 * block instead of staying frozen source markup, while the pre-existing
 * single-product `[add_to_cart]` binding keeps working unchanged.
 *
 * Run from the repository root:
 * php tests/smoke-product-grid-binding.php
 *
 * @package StaticSiteImporter
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__ ) . '/' );
}
if ( ! defined( 'OBJECT' ) ) {
	define( 'OBJECT', 'OBJECT' );
}

if ( ! function_exists( 'sanitize_key' ) ) {
	function sanitize_key( $key ) { // phpcs:ignore Universal.NamingConventions.NoReservedKeywordParameterNames.keyFound
		$key = strtolower( (string) $key );
		return preg_replace( '/[^a-z0-9_\-]/', '', $key );
	}
}
if ( ! function_exists( 'wp_json_encode' ) ) {
	function wp_json_encode( $data ) {
		return json_encode( $data ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
	}
}
if ( ! function_exists( 'is_wp_error' ) ) {
	function is_wp_error( $value ) {
		return $value instanceof WP_Error;
	}
}
if ( ! function_exists( 'wp_strip_all_tags' ) ) {
	function wp_strip_all_tags( $text ) {
		return strip_tags( (string) $text ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags
	}
}
if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {
		public function __construct( private string $code, private string $message = '', private $data = null ) {}
		public function get_error_code(): string {
			return $this->code; }
		public function get_error_message(): string {
			return $this->message; }
		public function get_error_data() {
			return $this->data; }
	}
}

// The grid anchor and quality-gate reconciliation both serialize a readable
// fallback block tree through WordPress Core, exactly like the proven
// single-product-graft path already does.
$wp_root = require __DIR__ . '/fixtures/wordpress-core-root.php';
require_once __DIR__ . '/fixtures/core-block-parser.php';
ssi_test_require_core_block_parser( $wp_root );
if ( ! function_exists( 'serialize_blocks' ) ) {
	fwrite( STDERR, "FAIL: WordPress block serialization is unavailable. Set STATIC_SITE_IMPORTER_WP_ROOT.\n" );
	exit( 1 );
}

require_once dirname( __DIR__ ) . '/includes/integrations/woocommerce/class-static-site-importer-woo-product-seeder.php';
require_once dirname( __DIR__ ) . '/includes/integrations/jetpack/class-static-site-importer-form-seeder.php';
require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-entity-materializer-registry.php';
require_once __DIR__ . '/fixtures/integration-modules.php';
require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-site-plan-preparation.php';
require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-runtime-entity-binding-validation.php';
require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-diagnostic-loss-classes.php';
require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-product-handoff-contract.php';
require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-report-diagnostics.php';
require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-theme-generator.php';

$failures   = array();
$assertions = 0;
$assert     = static function ( bool $condition, string $label, string $detail = '' ) use ( &$assertions, &$failures ): void {
	++$assertions;
	if ( ! $condition ) {
		$failures[] = 'FAIL [' . $label . ']' . ( '' !== $detail ? ': ' . $detail : '' );
	}
};

// --- 1. Woo_Product_Seeder::binding_block_markup(): the grid case ----------

$grid_markup = Static_Site_Importer_Woo_Product_Seeder::binding_block_markup(
	array(
		'entity_kind' => 'product_grid',
		'product_ids' => array( 101, 205, 7 ),
	),
	array()
);
$assert( str_starts_with( $grid_markup, '<!-- wp:woocommerce/product-collection ' ), 'grid-binding-emits-product-collection-block' );
$assert( str_contains( $grid_markup, '"woocommerceHandPickedProducts":[101,205,7]' ), 'grid-binding-hand-picks-every-resolved-id-in-order' );
$assert( str_contains( $grid_markup, '"orderBy":"post__in"' ), 'grid-binding-orders-by-post-in-to-preserve-source-order' );
$assert( str_contains( $grid_markup, '"collection":"woocommerce\/product-collection\/hand-picked"' ), 'grid-binding-uses-hand-picked-collection' );
$assert( str_contains( $grid_markup, '"columns":4' ), 'grid-binding-defaults-to-four-columns-without-a-source-layout-signal' );
$assert( str_contains( $grid_markup, '<!-- wp:woocommerce/product-template -->' ), 'grid-binding-emits-a-product-template' );
$assert( str_contains( $grid_markup, 'wp:woocommerce/product-image' ) && str_contains( $grid_markup, 'wp:woocommerce/product-price' ) && str_contains( $grid_markup, 'wp:woocommerce/product-button' ), 'grid-binding-product-template-carries-image-price-and-cart-button' );
$assert( 1 === preg_match( '/<!--\s*\/wp:woocommerce\/product-collection\s*-->\s*$/', $grid_markup ), 'grid-binding-closes-its-own-block' );

$grid_columns = Static_Site_Importer_Woo_Product_Seeder::binding_block_markup(
	array(
		'entity_kind' => 'product_grid',
		'product_ids' => array( 9, 10, 11, 12, 13 ),
		'columns'     => 5,
	),
	array()
);
$assert( str_contains( $grid_columns, '"columns":5' ), 'grid-binding-honors-a-declared-column-count' );

$grid_no_ids = Static_Site_Importer_Woo_Product_Seeder::binding_block_markup( array( 'entity_kind' => 'product_grid', 'product_ids' => array() ), array() );
$assert( '' === $grid_no_ids, 'grid-binding-with-no-resolved-products-stays-unresolved' );

// --- 2. Negative: the single-product `[add_to_cart]` binding is unchanged --

$single_markup = Static_Site_Importer_Woo_Product_Seeder::binding_block_markup( array( 'slug' => 'aero-mug' ), array( 'id' => 42 ) );
$assert( '<!-- wp:shortcode -->[add_to_cart id="42" class="ssi-commerce-control"]<!-- /wp:shortcode -->' === $single_markup, 'single-product-binding-still-emits-the-add-to-cart-shortcode' );
$single_no_id = Static_Site_Importer_Woo_Product_Seeder::binding_block_markup( array( 'slug' => 'aero-mug' ), array() );
$assert( '' === $single_no_id, 'single-product-binding-without-a-seeded-id-stays-unresolved' );
$single_classic = Static_Site_Importer_Woo_Product_Seeder::binding_classic_render( array( 'slug' => 'aero-mug' ), array( 'id' => 42 ) );
$assert( array(
	'kind'    => 'shortcode',
	'content' => '[add_to_cart id="42" class="ssi-commerce-control"]',
) === $single_classic, 'single-product-classic-binding-still-emits-the-add-to-cart-shortcode' );

// --- 3. Product_Finding_Materializer::product_grid_binding_anchors() -------

$readable_blocks = array(
	array(
		'blockName'    => 'core/group',
		'attrs'        => array(),
		'innerBlocks'  => array(),
		'innerContent' => array( '<div class="wp-block-group products">grid markup</div>' ),
	),
);
$diagnostics     = array(
	array(
		'type'               => 'unsupported_html_fallback',
		'diagnostic_code'    => 'html_product_grid_fallback',
		'loss_class'         => Static_Site_Importer_Diagnostic_Loss_Classes::PRESERVED_RUNTIME_ISLAND,
		'source_path'        => 'website/browse.html',
		'container_selector' => 'ul.products',
		'selector'           => 'ul.products',
		'readable_blocks'    => $readable_blocks,
		'products'           => array(
			array( 'name' => 'Apex Dynamics', 'slug' => 'apex-dynamics', 'regular_price' => '49.99', 'has_cart_control' => false ),
			array( 'name' => 'Solaris Ring', 'slug' => 'solaris-ring', 'regular_price' => '64.99', 'has_cart_control' => false ),
			array( 'name' => 'Prism Wave', 'slug' => 'prism-wave', 'regular_price' => '54.99', 'has_cart_control' => false ),
		),
	),
	// A second grid with no readable_blocks proves the "no derivable anchor"
	// finding is skipped rather than guessed at.
	array(
		'type'               => 'unsupported_html_fallback',
		'diagnostic_code'    => 'html_product_grid_fallback',
		'source_path'        => 'website/home.html',
		'container_selector' => 'ul.featured',
		'products'           => array(
			array( 'name' => 'Lone Item', 'slug' => 'lone-item', 'regular_price' => '9.99', 'has_cart_control' => false ),
		),
	),
);

$expected_region = serialize_blocks( $readable_blocks );
$anchors         = Static_Site_Importer_Product_Finding_Materializer::product_grid_binding_anchors( $diagnostics );
$assert( 3 === count( $anchors ), 'grid-anchors-cover-every-product-in-the-anchored-grid' );
foreach ( array( 'apex-dynamics', 'solaris-ring', 'prism-wave' ) as $slug ) {
	$assert( isset( $anchors[ $slug ] ), 'grid-anchors-key-by-manifest-slug-' . $slug );
	$assert( 'website/browse.html' === ( $anchors[ $slug ]['source_path'] ?? '' ), 'grid-anchors-carry-the-finding-source-path-' . $slug );
	$assert( $expected_region === ( $anchors[ $slug ]['search_block_markup'] ?? '' ), 'grid-anchors-carry-the-serialized-readable-region-' . $slug );
}
$assert( ! isset( $anchors['lone-item'] ), 'grid-anchors-skip-a-finding-with-no-readable-blocks-rather-than-guessing' );

// --- 4. Theme_Generator::attach_product_grid_bindings_to_runtime_declarations

$attach = new ReflectionMethod( Static_Site_Importer_Theme_Generator::class, 'attach_product_grid_bindings_to_runtime_declarations' );
$plan   = array(
	'diagnostics'           => $diagnostics,
	'runtime_declarations'  => array(
		array( 'kind' => 'dependency', 'capability' => 'shop', 'source_path' => 'website/browse.html', 'required_for' => array( 'entity_collection:products' ) ),
		array(
			'kind'        => 'entity_collection',
			'type'        => 'products',
			'source_path' => 'website/browse.html',
			'payload'     => array(
				'schema'   => 'generic/products/v1',
				'entities' => array(
					array( 'name' => 'Apex Dynamics', 'slug' => 'apex-dynamics', 'regular_price' => '49.99', 'source_path' => 'website/browse.html', 'selector' => 'li:nth-child(1)' ),
					array( 'name' => 'Solaris Ring', 'slug' => 'solaris-ring', 'regular_price' => '64.99', 'source_path' => 'website/browse.html', 'selector' => 'li:nth-child(2)' ),
					array( 'name' => 'Prism Wave', 'slug' => 'prism-wave', 'regular_price' => '54.99', 'source_path' => 'website/browse.html', 'selector' => 'li:nth-child(3)' ),
					// Already bound by the compiler: must be left untouched.
					array( 'name' => 'Already Bound', 'slug' => 'already-bound', 'regular_price' => '1.00', 'bindings' => array( array( 'schema' => 'generic/block-binding/v1', 'source_path' => 'website/browse.html', 'search_block_markup' => 'x', 'occurrence' => 1, 'role' => 'commerce_controls' ) ) ),
					array( 'name' => 'Lone Item', 'slug' => 'lone-item', 'regular_price' => '9.99', 'source_path' => 'website/home.html', 'selector' => 'li:nth-child(1)' ),
				),
			),
		),
	),
);
$bridged_plan     = $attach->invoke( null, $plan );
$bridged_products = $bridged_plan['runtime_declarations'][1]['payload']['entities'];
$by_slug          = array();
foreach ( $bridged_products as $product ) {
	$by_slug[ $product['slug'] ] = $product;
}
foreach ( array( 'apex-dynamics', 'solaris-ring', 'prism-wave' ) as $slug ) {
	$binding = $by_slug[ $slug ]['bindings'][0] ?? null;
	$assert( is_array( $binding ) && 'commerce_collection' === ( $binding['role'] ?? '' ), 'bridge-attaches-a-commerce-collection-binding-' . $slug );
	$assert( is_array( $binding ) && $expected_region === ( $binding['search_block_markup'] ?? '' ), 'bridge-binding-anchor-matches-the-finding-region-' . $slug );
	$assert( is_array( $binding ) && 'website/browse.html' === ( $binding['source_path'] ?? '' ), 'bridge-binding-anchor-carries-the-finding-source-path-' . $slug );
	$assert( is_array( $binding ) && 1 === ( $binding['occurrence'] ?? 0 ), 'bridge-binding-anchor-occurrence-is-one-' . $slug );
}
$assert( array( array( 'schema' => 'generic/block-binding/v1', 'source_path' => 'website/browse.html', 'search_block_markup' => 'x', 'occurrence' => 1, 'role' => 'commerce_controls' ) ) === $by_slug['already-bound']['bindings'], 'bridge-leaves-a-compiler-bound-declaration-untouched' );
$assert( ! isset( $by_slug['lone-item']['bindings'] ), 'bridge-leaves-an-unanchorable-declaration-unbound' );

// --- 5. Portable validation accepts the new shared-anchor role

$validated = Static_Site_Importer_Product_Manifest_Validator::validate(
	array(
		'schema_version' => 1,
		'products'       => array(
			array(
				'name'          => 'Apex Dynamics',
				'slug'          => 'apex-dynamics',
				'regular_price' => '49.99',
				'bindings'      => array(
					array( 'schema' => 'generic/block-binding/v1', 'source_path' => 'website/browse.html', 'search_block_markup' => $expected_region, 'occurrence' => 1, 'role' => 'commerce_collection' ),
				),
			),
		),
	)
);
$assert( empty( $validated['errors'] ), 'manifest-validator-accepts-commerce-collection-role', (string) wp_json_encode( $validated['errors'] ?? array() ) );
$assert( 'commerce_collection' === ( $validated['products'][0]['bindings'][0]['role'] ?? '' ), 'manifest-validator-preserves-commerce-collection-role' );

// --- 6. Entity_Materializer_Registry::block_bindings(): shared-anchor coalescing

$adapter           = Static_Site_Importer_Entity_Materializer_Registry::product_adapter();
$grid_binding      = array( 'schema' => 'generic/block-binding/v1', 'source_path' => 'website/browse.html', 'search_block_markup' => $expected_region, 'occurrence' => 1, 'role' => 'commerce_collection' );
$manifest_entities = array(
	array( 'name' => 'Apex Dynamics', 'slug' => 'apex-dynamics', 'regular_price' => '49.99', 'bindings' => array( $grid_binding ) ),
	array( 'name' => 'Solaris Ring', 'slug' => 'solaris-ring', 'regular_price' => '64.99', 'bindings' => array( $grid_binding ) ),
	// Declined (not seeded): must be excluded from the resolved id list without failing the group.
	array( 'name' => 'Declined Item', 'slug' => 'declined-item', 'regular_price' => '19.99', 'bindings' => array( $grid_binding ) ),
	// A distinct single-product page binding on the same declaration must keep resolving on its own.
	array( 'name' => 'Solo Product', 'slug' => 'solo-product', 'regular_price' => '9.99', 'bindings' => array( array( 'schema' => 'generic/block-binding/v1', 'source_path' => 'website/solo.html', 'search_block_markup' => '<!-- wp:shortcode -->[[SSI_SOLO_PRODUCT]]<!-- /wp:shortcode -->', 'occurrence' => 1, 'role' => 'commerce_controls' ) ) ),
);
$lifecycle = array(
	'entities' => array(
		'products-declaration' => array(
			'adapter'  => $adapter,
			'manifest' => array( 'products' => $manifest_entities ),
		),
	),
);
$reports   = array(
	'products-declaration' => array(
		'products' => array(
			array( 'slug' => 'apex-dynamics', 'id' => 201, 'status' => 'created' ),
			array( 'slug' => 'solaris-ring', 'id' => 202, 'status' => 'created' ),
			array( 'slug' => 'declined-item', 'status' => 'skipped', 'reason' => 'woocommerce_inactive' ),
			array( 'slug' => 'solo-product', 'id' => 303, 'status' => 'created' ),
		),
	),
);
$bindings  = Static_Site_Importer_Entity_Materializer_Registry::block_bindings( $lifecycle, $reports );
$assert( ! is_wp_error( $bindings ), 'coalesced-block-bindings-do-not-error', is_wp_error( $bindings ) ? $bindings->get_error_message() : '' );
$assert( is_array( $bindings ) && 2 === count( $bindings ), 'coalesced-block-bindings-produce-one-grid-binding-and-one-single-binding' );
$grid_result = null;
$solo_result = null;
foreach ( $bindings as $binding ) {
	if ( 'website/browse.html' === ( $binding['source_path'] ?? '' ) ) {
		$grid_result = $binding;
	} elseif ( 'website/solo.html' === ( $binding['source_path'] ?? '' ) ) {
		$solo_result = $binding;
	}
}
$assert( null !== $grid_result, 'coalesced-block-bindings-include-the-shared-grid-anchor' );
$assert( is_array( $grid_result ) && str_contains( (string) ( $grid_result['replacement_block_markup'] ?? '' ), '"woocommerceHandPickedProducts":[201,202]' ), 'coalesced-block-bindings-hand-pick-every-seeded-member-and-skip-the-declined-one' );
$assert( is_array( $grid_result ) && 'commerce_collection' === ( $grid_result['role'] ?? '' ), 'coalesced-block-bindings-keep-the-commerce-collection-role' );
$assert( is_array( $grid_result ) && 1 === preg_match( '/^[a-f0-9]{64}$/', (string) ( $grid_result['fallback_reconciliation_identity'] ?? '' ) ), 'coalesced-block-bindings-derive-a-fallback-reconciliation-identity' );
$assert( is_array( $grid_result ) && hash( 'sha256', $expected_region ) === ( $grid_result['fallback_hash'] ?? '' ), 'coalesced-block-bindings-fallback-hash-matches-the-shared-anchor' );
$assert( null !== $solo_result && '<!-- wp:shortcode -->[add_to_cart id="303" class="ssi-commerce-control"]<!-- /wp:shortcode -->' === ( $solo_result['replacement_block_markup'] ?? '' ), 'coalesced-block-bindings-leave-an-unrelated-single-product-binding-unchanged' );

// Every member declined leaves nothing to bind for that shared anchor at all,
// exactly like one declined single-product entity already leaves its own
// anchor untouched today (a declined row is a deliberate provider decision,
// not a materialization failure).
$all_declined_reports  = array(
	'products-declaration' => array(
		'products' => array(
			array( 'slug' => 'apex-dynamics', 'status' => 'skipped', 'reason' => 'woocommerce_inactive' ),
			array( 'slug' => 'solaris-ring', 'status' => 'skipped', 'reason' => 'woocommerce_inactive' ),
			array( 'slug' => 'declined-item', 'status' => 'skipped', 'reason' => 'woocommerce_inactive' ),
			array( 'slug' => 'solo-product', 'id' => 303, 'status' => 'created' ),
		),
	),
);
$all_declined_bindings = Static_Site_Importer_Entity_Materializer_Registry::block_bindings( $lifecycle, $all_declined_reports );
$assert( ! is_wp_error( $all_declined_bindings ) && 1 === count( $all_declined_bindings ) && 'website/solo.html' === ( $all_declined_bindings[0]['source_path'] ?? '' ), 'coalesced-block-bindings-drop-a-shared-anchor-whose-every-member-is-declined' );

// --- 7. preflight_runtime_entity_binding_anchors(): shared-claim allowance -

$shared_page            = array(
	'source_path'            => 'website/browse.html',
	'resolved_block_markup'  => $expected_region,
	'skip_materialization'   => false,
);
$preflight_plan         = array( 'pages' => array( $shared_page ) );
$preflight_lifecycle_ok = array(
	'entities' => array(
		'products-declaration' => array(
			'adapter'  => array( 'waiver_arg' => '', 'entity_collection' => 'products' ),
			'manifest' => array( 'products' => array( $manifest_entities[0], $manifest_entities[1], $manifest_entities[2] ) ),
		),
	),
);
$preflight_ok           = Static_Site_Importer_Runtime_Entity_Binding_Validation::preflight_runtime_entity_binding_anchors( $preflight_plan, $preflight_lifecycle_ok, array() );
$assert( true === $preflight_ok, 'preflight-allows-multiple-products-to-share-one-commerce-collection-claim' );

$non_collection_binding       = array( 'schema' => 'generic/block-binding/v1', 'source_path' => 'website/browse.html', 'search_block_markup' => $expected_region, 'occurrence' => 1, 'role' => 'commerce_controls' );
$preflight_lifecycle_conflict = array(
	'entities' => array(
		'products-declaration' => array(
			'adapter'  => array( 'waiver_arg' => '', 'entity_collection' => 'products' ),
			'manifest' => array(
				'products' => array(
					array( 'name' => 'A', 'slug' => 'a', 'regular_price' => '1.00', 'bindings' => array( $non_collection_binding ) ),
					array( 'name' => 'B', 'slug' => 'b', 'regular_price' => '1.00', 'bindings' => array( $non_collection_binding ) ),
				),
			),
		),
	),
);
$preflight_conflict           = Static_Site_Importer_Runtime_Entity_Binding_Validation::preflight_runtime_entity_binding_anchors( $preflight_plan, $preflight_lifecycle_conflict, array() );
$assert( 1 === count( $preflight_conflict['diagnostics'] ?? array() ), 'preflight-omits-the-second-non-grid-claim' );
$kept_products = $preflight_conflict['lifecycle']['entities']['products-declaration']['manifest']['products'];
$assert( array( 'a', 'b' ) === array_column( $kept_products, 'slug' ) && array( $non_collection_binding ) === $kept_products[0]['bindings'] && array() === $kept_products[1]['bindings'], 'duplicate-product-controls-keep-both-catalog-rows-and-the-first-binding' );

// The same arbitration runs for template parts, without dropping the losing
// product's other placement or coalescing equal bytes at different occurrences.
$part_plan = array( 'template_parts' => array( array_merge( $shared_page, array( 'resolved_block_markup' => $expected_region . $expected_region ) ) ) );
$part_lifecycle = $preflight_lifecycle_conflict;
$other_binding = array_merge( $non_collection_binding, array( 'occurrence' => 2 ) );
$part_lifecycle['entities']['products-declaration']['manifest']['products'][1]['bindings'][] = $other_binding;
$part_preflight = Static_Site_Importer_Runtime_Entity_Binding_Validation::preflight_runtime_entity_binding_anchors( $part_plan, $part_lifecycle, array() );
$part_products = $part_preflight['lifecycle']['entities']['products-declaration']['manifest']['products'];
$assert( 1 === count( $part_preflight['diagnostics'] ?? array() ) && array( $other_binding ) === $part_products[1]['bindings'], 'template-part-conflict-preserves-the-losing-products-other-occurrence' );

// --- 8. Quality_Gates reconciliation: the finding joins its completed
//        `commerce_product_grid` receipt page-and-selector-scoped ----------

require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-quality-gates.php';
require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-import-report.php';

$grid_diagnostic                            = $diagnostics[0];
list( $grid_identity, $grid_fallback_hash ) = Static_Site_Importer_Commerce_Region_Identity::page_region_fallback_identity( 'product-grid', 'website/browse.html', 'ul.products' );
$grid_binding_row                           = array(
	'schema'                           => 'static-site-importer/runtime-entity-binding/v1',
	'status'                           => 'completed',
	'reconciliation_identity'          => hash( 'sha256', 'browse-grid-binding' ),
	'source_path'                      => 'website/browse.html',
	'selector'                         => 'ul.products',
	'role'                             => 'commerce_product_grid',
	'declaration_id'                   => 'grids-declaration',
	'fallback_reconciliation_identity' => $grid_identity,
	'fallback_hash'                    => $grid_fallback_hash,
	'materialized_block_hash'          => hash( 'sha256', 'provider-loop-replacing-the-grid-region' ),
	'persisted_fragment_hash'          => hash( 'sha256', 'provider-loop-replacing-the-grid-region' ),
	'materialized_content_hash'        => hash( 'sha256', 'materialized-page-content-with-the-grid-replacement' ),
	'provider'                         => 'woocommerce',
	'superseded_runtime_selectors'     => array( 'ul.products' ),
	'replaced_fallback_identities'     => array(),
);
$report                                     = Static_Site_Importer_Report_Diagnostics::new_conversion_report( 'website/browse.html' );
$report->append_diagnostic( $grid_diagnostic );
$report->merge_quality( array( 'fallback_count' => 1 ) );
$report['materialization_receipt'] = array(
	'completed' => array(
		'runtime_declarations' => array(
			'entity_bindings' => array( $grid_binding_row ),
		),
		'materialized_pages'    => array(
			'website/browse.html' => array( 'content_hash' => hash( 'sha256', 'materialized-page-content-with-the-grid-replacement' ) ),
		),
	),
);
Static_Site_Importer_Quality_Gates::reconcile_provider_materialized_fallbacks( $report );
$resolutions = $report['quality_resolutions'];
$assert( 1 === ( $resolutions['source_fallback_count'] ?? 0 ), 'quality-reconciliation-counts-the-one-detected-grid-fallback' );
$assert( 1 === ( $resolutions['resolved_by_provider'] ?? 0 ), 'quality-reconciliation-resolves-the-grid-fallback-with-a-completed-receipt' );
$assert( 0 === ( $resolutions['unresolved_fallback_count'] ?? -1 ), 'quality-reconciliation-unresolved-fallback-count-reaches-zero' );
$assert( 0 === ( $report->quality()['fallback_count'] ?? -1 ), 'quality-reconciliation-decrements-fallback-count-to-zero' );
$assert( 'ul.products' === ( $resolutions['resolutions'][0]['receipt']['selector'] ?? '' ) && $grid_identity === ( $resolutions['resolutions'][0]['fallback_reconciliation_identity'] ?? '' ), 'quality-reconciliation-grid-receipt-carries-the-grid-selector-and-identity' );

// Negative: no completed receipt at all leaves the grid fallback unresolved.
$unresolved_report = Static_Site_Importer_Report_Diagnostics::new_conversion_report( 'website/browse.html' );
$unresolved_report->append_diagnostic( $grid_diagnostic );
$unresolved_report->merge_quality( array( 'fallback_count' => 1 ) );
Static_Site_Importer_Quality_Gates::reconcile_provider_materialized_fallbacks( $unresolved_report );
$unresolved_resolutions = $unresolved_report['quality_resolutions'];
$assert( 0 === ( $unresolved_resolutions['resolved_by_provider'] ?? -1 ) && 1 === ( $unresolved_resolutions['unresolved_fallback_count'] ?? 0 ) && 'unresolved' === ( $unresolved_resolutions['resolutions'][0]['state'] ?? '' ), 'quality-reconciliation-leaves-an-unbound-grid-fallback-unresolved' );

// A completed binding that cannot name the grid's own source selector cannot
// prove the page-and-selector join, so the finding stays unresolved.
$selectorless_report = Static_Site_Importer_Report_Diagnostics::new_conversion_report( 'website/browse.html' );
$selectorless_report->append_diagnostic( $grid_diagnostic );
$selectorless_report->merge_quality( array( 'fallback_count' => 1 ) );
$selectorless_report['materialization_receipt'] = array(
	'completed' => array(
		'runtime_declarations' => array(
			'entity_bindings' => array( array_merge( $grid_binding_row, array( 'selector' => '' ) ) ),
		),
		'materialized_pages'    => array(
			'website/browse.html' => array( 'content_hash' => hash( 'sha256', 'materialized-page-content-with-the-grid-replacement' ) ),
		),
	),
);
Static_Site_Importer_Quality_Gates::reconcile_provider_materialized_fallbacks( $selectorless_report );
$selectorless_resolutions = $selectorless_report['quality_resolutions'];
$assert( 0 === ( $selectorless_resolutions['resolved_by_provider'] ?? -1 ) && 'unresolved' === ( $selectorless_resolutions['resolutions'][0]['state'] ?? '' ), 'quality-reconciliation-rejects-a-binding-without-the-grid-selector' );

// A finding whose page and selector join no completed binding still reports as
// an unresolved resolution row rather than vanishing: it stays a counted
// unresolved fallback.
$no_binding_report = Static_Site_Importer_Report_Diagnostics::new_conversion_report( 'website/home.html' );
$no_binding_report->append_diagnostic( $diagnostics[1] );
$no_binding_report->merge_quality( array( 'fallback_count' => 1 ) );
Static_Site_Importer_Quality_Gates::reconcile_provider_materialized_fallbacks( $no_binding_report );
$no_binding_resolutions = $no_binding_report['quality_resolutions'];
$assert( 0 === ( $no_binding_resolutions['resolved_by_provider'] ?? -1 ) && 1 === ( $no_binding_resolutions['unresolved_fallback_count'] ?? 0 ) && 1 === count( $no_binding_resolutions['resolutions'] ?? array() ) && 'unresolved' === ( $no_binding_resolutions['resolutions'][0]['state'] ?? '' ), 'quality-reconciliation-reports-an-unjoined-finding-as-unresolved' );
$assert( 1 === ( $no_binding_report->quality()['fallback_count'] ?? 0 ), 'quality-reconciliation-leaves-fallback-count-unchanged-without-a-binding' );

// --- 9. A product legitimately shared between two distinct grids ----------
//
// This is the real shape blocks-engine#2037 introduces: a page-owned grid
// anchor is now distinct per grid, and a product that is a genuine member of
// two grids at once (e.g. a homepage "Highest Rated" grid and a separate
// catalog-page grid) carries one `commerce_collection` binding per grid, each
// anchored to that grid's own distinct source-page region. Neither gate may
// treat the shared entity's second claim as a conflict with its first, and
// each grid must still resolve to its own correct, independent replacement.

$home_readable_blocks = array(
	array(
		'blockName'    => 'core/group',
		'attrs'        => array(),
		'innerBlocks'  => array(),
		'innerContent' => array( '<div class="wp-block-group featured-products">home grid markup</div>' ),
	),
);
$home_region          = serialize_blocks( $home_readable_blocks );

$home_binding    = array( 'schema' => 'generic/block-binding/v1', 'source_path' => 'website/home.html', 'search_block_markup' => $home_region, 'occurrence' => 1, 'role' => 'commerce_collection' );
$catalog_binding = array( 'schema' => 'generic/block-binding/v1', 'source_path' => 'website/browse.html', 'search_block_markup' => $expected_region, 'occurrence' => 1, 'role' => 'commerce_collection' );

$shared_manifest_entities = array(
	// Present only on the homepage grid.
	array( 'name' => 'Home Exclusive', 'slug' => 'home-exclusive', 'regular_price' => '19.99', 'bindings' => array( $home_binding ) ),
	// Present on both grids at once: real, legitimate content overlap, not a
	// producer defect — the same underlying entity carries two anchors.
	array( 'name' => 'Shared Product', 'slug' => 'shared-product', 'regular_price' => '29.99', 'bindings' => array( $home_binding, $catalog_binding ) ),
	// Present only on the catalog grid.
	array( 'name' => 'Catalog Exclusive', 'slug' => 'catalog-exclusive', 'regular_price' => '39.99', 'bindings' => array( $catalog_binding ) ),
);

$shared_pages               = array(
	array( 'source_path' => 'website/home.html', 'resolved_block_markup' => $home_region, 'skip_materialization' => false ),
	array( 'source_path' => 'website/browse.html', 'resolved_block_markup' => $expected_region, 'skip_materialization' => false ),
);
$shared_preflight_lifecycle = array(
	'entities' => array(
		'products-declaration' => array(
			'adapter'  => array( 'waiver_arg' => '', 'entity_collection' => 'products' ),
			'manifest' => array( 'products' => $shared_manifest_entities ),
		),
	),
);
$shared_preflight           = Static_Site_Importer_Runtime_Entity_Binding_Validation::preflight_runtime_entity_binding_anchors( array( 'pages' => $shared_pages ), $shared_preflight_lifecycle, array() );
$assert( true === $shared_preflight, 'preflight-allows-one-product-to-legitimately-claim-two-distinct-grid-anchors', is_wp_error( $shared_preflight ) ? $shared_preflight->get_error_message() : '' );

// Mixing a legitimate shared-collection claim into the same manifest must not
// mask a real single-entity conflict elsewhere: two non-collection claims on
// one occurrence still fail, even alongside otherwise-valid shared claims.
$duplicate_single_claim    = array( 'schema' => 'generic/block-binding/v1', 'source_path' => 'website/product-a.html', 'search_block_markup' => '<!-- wp:shortcode -->[add_to_cart id="1"]<!-- /wp:shortcode -->', 'occurrence' => 1, 'role' => 'commerce_controls' );
$mixed_manifest_entities   = array_merge(
	$shared_manifest_entities,
	array(
		array( 'name' => 'Solo A', 'slug' => 'solo-a', 'regular_price' => '1.00', 'bindings' => array( $duplicate_single_claim ) ),
		array( 'name' => 'Solo B', 'slug' => 'solo-b', 'regular_price' => '1.00', 'bindings' => array( $duplicate_single_claim ) ),
	)
);
$mixed_pages               = array_merge(
	$shared_pages,
	array( array( 'source_path' => 'website/product-a.html', 'resolved_block_markup' => $duplicate_single_claim['search_block_markup'], 'skip_materialization' => false ) )
);
$mixed_preflight_lifecycle = array(
	'entities' => array(
		'products-declaration' => array(
			'adapter'  => array( 'waiver_arg' => '', 'entity_collection' => 'products' ),
			'manifest' => array( 'products' => $mixed_manifest_entities ),
		),
	),
);
$mixed_preflight           = Static_Site_Importer_Runtime_Entity_Binding_Validation::preflight_runtime_entity_binding_anchors( array( 'pages' => $mixed_pages ), $mixed_preflight_lifecycle, array() );
$assert( 1 === count( $mixed_preflight['diagnostics'] ?? array() ), 'preflight-omits-one-single-claim-alongside-legitimate-shared-grid-claims' );

// block_bindings(): the shared entity's seeded id must appear in *both*
// grids' resolved hand-picked product lists, each anchored to its own page,
// instead of either grid losing the shared member or the two anchors racing.
$shared_lifecycle = array(
	'entities' => array(
		'products-declaration' => array(
			'adapter'  => $adapter,
			'manifest' => array( 'products' => $shared_manifest_entities ),
		),
	),
);
$shared_reports   = array(
	'products-declaration' => array(
		'products' => array(
			array( 'slug' => 'home-exclusive', 'id' => 401, 'status' => 'created' ),
			array( 'slug' => 'shared-product', 'id' => 402, 'status' => 'created' ),
			array( 'slug' => 'catalog-exclusive', 'id' => 403, 'status' => 'created' ),
		),
	),
);
$shared_bindings  = Static_Site_Importer_Entity_Materializer_Registry::block_bindings( $shared_lifecycle, $shared_reports );
$assert( ! is_wp_error( $shared_bindings ), 'shared-product-block-bindings-do-not-error', is_wp_error( $shared_bindings ) ? $shared_bindings->get_error_message() : '' );
$assert( is_array( $shared_bindings ) && 2 === count( $shared_bindings ), 'shared-product-block-bindings-produce-exactly-one-replacement-per-grid' );
$home_grid_result    = null;
$catalog_grid_result = null;
foreach ( $shared_bindings as $binding ) {
	if ( 'website/home.html' === ( $binding['source_path'] ?? '' ) ) {
		$home_grid_result = $binding;
	} elseif ( 'website/browse.html' === ( $binding['source_path'] ?? '' ) ) {
		$catalog_grid_result = $binding;
	}
}
$assert( is_array( $home_grid_result ) && str_contains( (string) ( $home_grid_result['replacement_block_markup'] ?? '' ), '"woocommerceHandPickedProducts":[401,402]' ), 'shared-product-appears-in-the-homepage-grid-replacement' );
$assert( is_array( $catalog_grid_result ) && str_contains( (string) ( $catalog_grid_result['replacement_block_markup'] ?? '' ), '"woocommerceHandPickedProducts":[402,403]' ), 'shared-product-appears-in-the-catalog-grid-replacement' );
$assert( is_array( $home_grid_result ) && 'commerce_collection' === ( $home_grid_result['role'] ?? '' ) && is_array( $catalog_grid_result ) && 'commerce_collection' === ( $catalog_grid_result['role'] ?? '' ), 'shared-product-both-grid-replacements-keep-the-commerce-collection-role' );

// --- 10. A mixed grid: one card's own controls nested in the collection ---
//
// A grid whose cards mix link-only cards with a card that has its own
// add-to-cart control: the producer anchors the link-only cards on one shared
// `commerce_collection` region and the other card on its own
// `commerce_controls` block, which lies inside that region. The collection's
// native block renders every member card with its own cart button, so the
// nested card joins the collection instead of claiming a range inside it.
// Its controls on another page, outside every collection, stay its own.

$mixed_controls    = '<!-- wp:buttons --><div class="wp-block-buttons"><!-- wp:button --><div class="wp-block-button"><button type="button" class="wp-block-button__link wp-element-button">Add to cart</button></div><!-- /wp:button --></div><!-- /wp:buttons -->';
$mixed_region      = '<!-- wp:group {"className":"grid"} --><div class="wp-block-group grid"><!-- wp:group {"tagName":"article"} --><article class="wp-block-group"><!-- wp:paragraph --><p>Card A</p><!-- /wp:paragraph --></article><!-- /wp:group --><!-- wp:group {"tagName":"article"} --><article class="wp-block-group"><!-- wp:paragraph --><p>Card B</p><!-- /wp:paragraph --></article><!-- /wp:group --><!-- wp:group {"tagName":"article"} --><article class="wp-block-group"><!-- wp:paragraph --><p>Card C</p><!-- /wp:paragraph -->' . $mixed_controls . '</article><!-- /wp:group --></div><!-- /wp:group -->';
$mixed_tail        = '<!-- wp:paragraph --><p>After the grid</p><!-- /wp:paragraph -->';
$mixed_grid        = 'main > section > div.grid';
$mixed_plan        = array(
	'pages' => array(
		array( 'source_path' => 'website/shop.html', 'resolved_block_markup' => '<!-- wp:heading --><h1>Shop</h1><!-- /wp:heading -->' . $mixed_region . $mixed_tail, 'skip_materialization' => false ),
		array( 'source_path' => 'website/office.html', 'resolved_block_markup' => $mixed_controls, 'skip_materialization' => false ),
	),
);
$mixed_collection  = array( 'schema' => 'generic/block-binding/v1', 'source_path' => 'website/shop.html', 'search_block_markup' => $mixed_region, 'occurrence' => 1, 'role' => 'commerce_collection' );
$mixed_nested      = array( 'schema' => 'generic/block-binding/v1', 'source_path' => 'website/shop.html', 'search_block_markup' => $mixed_controls, 'occurrence' => 1, 'role' => 'commerce_controls' );
$mixed_elsewhere   = array( 'schema' => 'generic/block-binding/v1', 'source_path' => 'website/office.html', 'search_block_markup' => $mixed_controls, 'occurrence' => 1, 'role' => 'commerce_controls' );
$mixed_products    = array(
	array( 'name' => 'Card A', 'slug' => 'card-a', 'regular_price' => '10.00', 'source_selectors' => array( $mixed_grid . ' > article:nth-of-type(1)', $mixed_grid ), 'bindings' => array( $mixed_collection ) ),
	array( 'name' => 'Card B', 'slug' => 'card-b', 'regular_price' => '20.00', 'source_selectors' => array( $mixed_grid . ' > article:nth-of-type(2)', $mixed_grid ), 'bindings' => array( $mixed_collection ) ),
	array( 'name' => 'Card C', 'slug' => 'card-c', 'regular_price' => '30.00', 'source_selectors' => array( $mixed_grid . ' > article:nth-of-type(3)', $mixed_grid ), 'bindings' => array( $mixed_nested, $mixed_elsewhere ) ),
);
$mixed_lifecycle   = array(
	'entities' => array(
		'products-declaration' => array(
			'adapter'  => $adapter,
			'manifest' => array( 'products' => $mixed_products ),
		),
	),
);
$mixed_unadopted   = Static_Site_Importer_Runtime_Entity_Binding_Validation::preflight_runtime_entity_binding_anchors( $mixed_plan, $mixed_lifecycle, array() );
$assert( ! empty( $mixed_unadopted['diagnostics'] ), 'mixed-grid-nested-controls-overlap-the-collection-before-adoption' );

$mixed_adopted = Static_Site_Importer_Product_Fallback_Reconciler::with_adopted_product_regions( $mixed_lifecycle, $mixed_plan, array() );
$card_c        = $mixed_adopted['entities']['products-declaration']['manifest']['products'][2]['bindings'] ?? array();
$assert( array( $mixed_collection, $mixed_elsewhere ) === $card_c, 'mixed-grid-nested-card-controls-join-the-enclosing-collection', (string) wp_json_encode( array_column( $card_c, 'role' ) ) );
$assert( array( $mixed_collection ) === ( $mixed_adopted['entities']['products-declaration']['manifest']['products'][0]['bindings'] ?? array() ), 'mixed-grid-collection-members-keep-their-shared-anchor' );
$mixed_preflight = Static_Site_Importer_Runtime_Entity_Binding_Validation::preflight_runtime_entity_binding_anchors( $mixed_plan, $mixed_adopted, array() );
$assert( true === $mixed_preflight, 'mixed-grid-preflight-accepts-the-adopted-collection', is_wp_error( $mixed_preflight ) ? $mixed_preflight->get_error_message() : '' );

// A controls anchor that only partly overlaps the collection is not a member
// card's controls, so it keeps its own claim and still conflicts.
$mixed_partial            = array_merge( $mixed_nested, array( 'search_block_markup' => '</div><!-- /wp:group -->' . $mixed_tail ) );
$mixed_partial_lifecycle  = $mixed_lifecycle;
$mixed_partial_lifecycle['entities']['products-declaration']['manifest']['products'][2]['bindings'] = array( $mixed_partial );
$mixed_partial_adopted    = Static_Site_Importer_Product_Fallback_Reconciler::with_adopted_product_regions( $mixed_partial_lifecycle, $mixed_plan, array() );
$assert( array( $mixed_partial ) === ( $mixed_partial_adopted['entities']['products-declaration']['manifest']['products'][2]['bindings'] ?? array() ), 'mixed-grid-partly-overlapping-controls-keep-their-own-claim' );
$mixed_partial_preflight  = Static_Site_Importer_Runtime_Entity_Binding_Validation::preflight_runtime_entity_binding_anchors( $mixed_plan, $mixed_partial_adopted, array() );
$assert( 1 === count( $mixed_partial_preflight['diagnostics'] ?? array() ), 'mixed-grid-preflight-omits-the-shorter-partial-overlap' );

// The grid's cards share no item template, so its finding carries no grid
// anchor; the collection joins it through the container every member was
// declared in, and resolves to one native grid holding all three products.
$mixed_fallbacks = array(
	array( 'diagnostic_code' => 'html_product_grid_fallback', 'source' => 'website/shop.html', 'selector' => $mixed_grid, 'container_selector' => $mixed_grid ),
	array( 'diagnostic_code' => 'html_product_grid_fallback', 'source' => 'website/shop.html', 'selector' => 'main > aside > div.grid', 'container_selector' => 'main > aside > div.grid' ),
);
$mixed_reports   = array(
	'products-declaration' => array(
		'products' => array(
			array( 'slug' => 'card-a', 'id' => 501, 'status' => 'created' ),
			array( 'slug' => 'card-b', 'id' => 502, 'status' => 'created' ),
			array( 'slug' => 'card-c', 'id' => 503, 'status' => 'created' ),
		),
	),
);
$mixed_bound     = Static_Site_Importer_Product_Fallback_Reconciler::with_product_form_bindings( $mixed_adopted, $mixed_reports, $mixed_fallbacks, $mixed_plan );
$mixed_bindings  = Static_Site_Importer_Entity_Materializer_Registry::block_bindings( $mixed_bound, $mixed_reports );
$assert( is_array( $mixed_bindings ) && 2 === count( $mixed_bindings ), 'mixed-grid-resolves-one-grid-and-the-off-grid-controls' );
$mixed_shop = array_values( array_filter( is_array( $mixed_bindings ) ? $mixed_bindings : array(), static fn( array $binding ): bool => 'website/shop.html' === $binding['source_path'] ) );
$assert( 1 === count( $mixed_shop ) && str_contains( (string) ( $mixed_shop[0]['replacement_block_markup'] ?? '' ), '"woocommerceHandPickedProducts":[501,502,503]' ), 'mixed-grid-collection-hand-picks-every-card-including-the-nested-one' );
$expected_grid_receipt = array( $mixed_grid, Static_Site_Importer_Commerce_Region_Identity::page_region_fallback_identity( 'product-grid', 'website/shop.html', $mixed_grid )[0] );
$assert( 1 === count( $mixed_shop ) && array( $mixed_shop[0]['selector'] ?? '', $mixed_shop[0]['fallback_reconciliation_identity'] ?? '' ) === $expected_grid_receipt, 'mixed-grid-collection-receipt-joins-its-anchorless-grid-finding' );

// The same link-only product also sits in a mixed grid on a later page, at
// another container. The product is declared once, with the selectors of its
// first sighting, so the later grid's container never appears among them. The
// later grid's own cards declare the shared anchor its member binds on, which
// is what joins it. A second grid on that page whose container selector only
// coincides with the first page's grid, and whose cards declare another
// anchor, does not claim the member. Reduced from a storefront whose home and
// shop grids all failed with `no_provider_entity`; neutral source pages are in
// tests/fixtures/product-grid-repeat-collection-member/.
$repeat_grid     = 'main > section:nth-of-type(2) > div.grid';
$repeat_region   = '<!-- wp:group {"className":"grid"} --><div class="wp-block-group grid"><!-- wp:group {"tagName":"article"} --><article class="wp-block-group"><!-- wp:paragraph --><p>Card A</p><!-- /wp:paragraph --></article><!-- /wp:group -->' . $mixed_controls . '</div><!-- /wp:group -->';
$repeat_other    = '<!-- wp:group {"className":"grid other"} --><div class="wp-block-group grid other"><!-- wp:paragraph --><p>Another grid</p><!-- /wp:paragraph --></div><!-- /wp:group -->';
$repeat_binding  = array( 'schema' => 'generic/block-binding/v1', 'source_path' => 'website/living.html', 'search_block_markup' => $repeat_region, 'occurrence' => 1, 'role' => 'commerce_collection' );
$repeat_card     = static fn( array $binding ): array => array( 'name' => 'Card', 'binding' => array_diff_key( $binding, array( 'source_path' => true ) ) );
$repeat_plan     = $mixed_plan;
$repeat_plan['pages'][] = array( 'source_path' => 'website/living.html', 'resolved_block_markup' => $repeat_region . $repeat_other, 'skip_materialization' => false );
$repeat_adopted  = $mixed_adopted;
$repeat_adopted['entities']['products-declaration']['manifest']['products'][0]['bindings'][] = $repeat_binding;
$repeat_fallback = array( 'diagnostic_code' => 'html_product_grid_fallback', 'source' => 'website/living.html', 'selector' => $repeat_grid, 'container_selector' => $repeat_grid, 'products' => array( $repeat_card( $repeat_binding ), array( 'name' => 'Card D' ) ) );
$repeat_decoy    = array( 'diagnostic_code' => 'html_product_grid_fallback', 'source' => 'website/living.html', 'selector' => $mixed_grid, 'container_selector' => $mixed_grid, 'products' => array( $repeat_card( array_merge( $repeat_binding, array( 'search_block_markup' => $repeat_other ) ) ) ) );
$repeat_bound    = Static_Site_Importer_Product_Fallback_Reconciler::with_product_form_bindings( $repeat_adopted, $mixed_reports, array_merge( $mixed_fallbacks, array( $repeat_fallback, $repeat_decoy ) ), $repeat_plan );
$repeat_joined   = $repeat_bound['entities']['products-declaration']['manifest']['products'][0]['bindings'][1]['product_grid_fallback']['container_selector'] ?? '';
$assert( $repeat_grid === $repeat_joined, 'repeat-collection-member-joins-the-later-pages-grid-by-its-card-anchor', $repeat_joined );
$repeat_bindings = Static_Site_Importer_Entity_Materializer_Registry::block_bindings( $repeat_bound, $mixed_reports );
$repeat_living   = array_values( array_filter( is_array( $repeat_bindings ) ? $repeat_bindings : array(), static fn( array $binding ): bool => 'website/living.html' === $binding['source_path'] ) );
$expected_grid_receipt = array( $repeat_grid, Static_Site_Importer_Commerce_Region_Identity::page_region_fallback_identity( 'product-grid', 'website/living.html', $repeat_grid )[0] );
$assert( 1 === count( $repeat_living ) && array( $repeat_living[0]['selector'] ?? '', $repeat_living[0]['fallback_reconciliation_identity'] ?? '' ) === $expected_grid_receipt, 'repeat-collection-member-receipt-joins-the-later-pages-grid-finding', (string) wp_json_encode( array_column( $repeat_living, 'selector' ) ) );
$repeat_shop = array_values( array_filter( is_array( $repeat_bindings ) ? $repeat_bindings : array(), static fn( array $binding ): bool => 'website/shop.html' === $binding['source_path'] ) );
$assert( 1 === count( $repeat_shop ) && $mixed_grid === ( $repeat_shop[0]['selector'] ?? '' ), 'repeat-collection-member-first-pages-grid-still-joins-by-container' );

// --- 11. A grid whose cards each carry their own cart dialog -------------
//
// Each card's "Add to bag" opens a per-card cart dialog, which the producer
// declares as a cart view of the separate `carts` declaration. The products
// anchor the whole grid as one `commerce_collection` region. That region
// becomes one native product block rendering every card, so each card's
// dialog lies inside a range the collection already replaces: the collection
// subsumes it, whatever declaration it came from. The page-level cart view
// outside the grid keeps its own `woocommerce/cart` binding, and a cart view
// that only partly overlaps the grid, or claims the grid's own range, still
// conflicts.

require_once dirname( __DIR__ ) . '/includes/integrations/woocommerce/class-static-site-importer-woo-cart-materializer.php';

$dialog_card   = static fn( string $name ): string => '<!-- wp:group {"tagName":"article"} --><article class="wp-block-group"><!-- wp:paragraph --><p>' . $name . '</p><!-- /wp:paragraph --><!-- wp:group {"tagName":"dialog"} --><dialog class="wp-block-group"><!-- wp:paragraph --><p>Your bag holds ' . $name . '</p><!-- /wp:paragraph --></dialog><!-- /wp:group --></article><!-- /wp:group -->';
$dialog_view   = static fn( string $name ): string => '<!-- wp:group {"tagName":"dialog"} --><dialog class="wp-block-group"><!-- wp:paragraph --><p>Your bag holds ' . $name . '</p><!-- /wp:paragraph --></dialog><!-- /wp:group -->';
$dialog_region = '<!-- wp:group {"className":"grid"} --><div class="wp-block-group grid">' . $dialog_card( 'Card A' ) . $dialog_card( 'Card B' ) . $dialog_card( 'Card C' ) . '</div><!-- /wp:group -->';
$dialog_tail   = '<!-- wp:paragraph --><p>After the grid</p><!-- /wp:paragraph -->';
$dialog_bag    = '<!-- wp:group {"tagName":"section"} --><section class="wp-block-group"><!-- wp:paragraph --><p>Your bag</p><!-- /wp:paragraph --></section><!-- /wp:group -->';
$dialog_grid   = 'main > section > div.grid';
$dialog_plan   = array(
	'pages' => array(
		array( 'source_path' => 'website/shop.html', 'resolved_block_markup' => '<!-- wp:heading --><h1>Shop</h1><!-- /wp:heading -->' . $dialog_region . $dialog_tail, 'skip_materialization' => false ),
		array( 'source_path' => 'website/cart.html', 'resolved_block_markup' => $dialog_bag, 'skip_materialization' => false ),
	),
);
$dialog_collection = array( 'schema' => 'generic/block-binding/v1', 'source_path' => 'website/shop.html', 'search_block_markup' => $dialog_region, 'occurrence' => 1, 'role' => 'commerce_collection' );
$dialog_cart       = static fn( string $source, string $markup ): array => array( 'schema' => 'generic/block-binding/v1', 'source_path' => $source, 'search_block_markup' => $markup, 'occurrence' => 1, 'role' => 'commerce_cart' );
$dialog_views      = array();
foreach ( array( 'Card A', 'Card B', 'Card C' ) as $card => $name ) {
	$dialog_views[] = array( 'source_path' => 'website/shop.html', 'selector' => $dialog_grid . ' > article:nth-of-type(' . ( $card + 1 ) . ') > dialog', 'bindings' => array( $dialog_cart( 'website/shop.html', $dialog_view( $name ) ) ) );
}
$dialog_views[]   = array( 'source_path' => 'website/cart.html', 'selector' => 'main > section', 'bindings' => array( $dialog_cart( 'website/cart.html', $dialog_bag ) ) );
$dialog_products  = array(
	array( 'name' => 'Card A', 'slug' => 'card-a', 'regular_price' => '10.00', 'bindings' => array( $dialog_collection ) ),
	array( 'name' => 'Card B', 'slug' => 'card-b', 'regular_price' => '20.00', 'bindings' => array( $dialog_collection ) ),
	array( 'name' => 'Card C', 'slug' => 'card-c', 'regular_price' => '30.00', 'bindings' => array( $dialog_collection ) ),
);
$dialog_lifecycle = array(
	'entities' => array(
		'products-declaration' => array(
			'adapter'  => $adapter,
			'manifest' => array( 'products' => $dialog_products ),
		),
		'carts-declaration'    => array(
			'adapter'  => Static_Site_Importer_Woo_Cart_Materializer::adapter(),
			'manifest' => array( 'carts' => $dialog_views ),
		),
	),
);
$dialog_unadopted = Static_Site_Importer_Runtime_Entity_Binding_Validation::preflight_runtime_entity_binding_anchors( $dialog_plan, $dialog_lifecycle, array() );
$assert( ! empty( $dialog_unadopted['diagnostics'] ), 'card-cart-dialogs-overlap-the-collection-before-adoption' );

$dialog_adopted = Static_Site_Importer_Product_Fallback_Reconciler::with_adopted_product_regions( $dialog_lifecycle, $dialog_plan, array() );
$dialog_carts   = $dialog_adopted['entities']['carts-declaration']['manifest']['carts'] ?? array();
$assert( 4 === count( $dialog_carts ) && array() === ( $dialog_carts[0]['bindings'] ?? null ) && array() === ( $dialog_carts[1]['bindings'] ?? null ) && array() === ( $dialog_carts[2]['bindings'] ?? null ), 'card-cart-dialogs-are-subsumed-by-the-enclosing-collection', (string) wp_json_encode( array_map( static fn( array $view ): int => count( $view['bindings'] ?? array() ), $dialog_carts ) ) );
$assert( $dialog_views[3]['bindings'] === ( $dialog_carts[3]['bindings'] ?? null ), 'cart-page-view-outside-the-grid-keeps-its-own-binding' );
$assert( $dialog_products === ( $dialog_adopted['entities']['products-declaration']['manifest']['products'] ?? null ), 'card-cart-dialogs-leave-the-collection-members-unchanged' );
$dialog_preflight = Static_Site_Importer_Runtime_Entity_Binding_Validation::preflight_runtime_entity_binding_anchors( $dialog_plan, $dialog_adopted, array() );
$assert( true === $dialog_preflight, 'card-cart-dialogs-preflight-accepts-the-subsumed-collection', is_wp_error( $dialog_preflight ) ? $dialog_preflight->get_error_message() : '' );

// The shop page resolves to one native grid, the cart page to the provider
// cart, and the subsumed dialogs to nothing of their own.
$dialog_reports  = array(
	'products-declaration' => array(
		'products' => array(
			array( 'slug' => 'card-a', 'id' => 601, 'status' => 'created' ),
			array( 'slug' => 'card-b', 'id' => 602, 'status' => 'created' ),
			array( 'slug' => 'card-c', 'id' => 603, 'status' => 'created' ),
		),
	),
	'carts-declaration'    => array(
		'status' => 'completed',
		'carts'  => array_map( static fn( array $view ): array => array( 'source_path' => $view['source_path'], 'selector' => $view['selector'], 'status' => 'mapped' ), $dialog_views ),
	),
);
$dialog_bindings = Static_Site_Importer_Entity_Materializer_Registry::block_bindings( $dialog_adopted, $dialog_reports );
$dialog_roles    = is_array( $dialog_bindings ) ? array_map( static fn( array $binding ): string => $binding['source_path'] . ':' . $binding['role'], $dialog_bindings ) : array();
$assert( array( 'website/shop.html:commerce_collection', 'website/cart.html:commerce_cart' ) === $dialog_roles, 'card-cart-dialogs-resolve-one-grid-and-the-page-cart', (string) wp_json_encode( $dialog_roles ) );
$assert( is_array( $dialog_bindings ) && str_contains( (string) ( $dialog_bindings[0]['replacement_block_markup'] ?? '' ), '"woocommerceHandPickedProducts":[601,602,603]' ), 'card-cart-dialogs-grid-hand-picks-every-card' );
$assert( is_array( $dialog_bindings ) && str_starts_with( (string) ( $dialog_bindings[1]['replacement_block_markup'] ?? '' ), '<!-- wp:woocommerce/cart -->' ), 'card-cart-dialogs-site-still-gets-the-woocommerce-cart' );

// A cart view that only partly overlaps the grid, or that claims the grid's
// exact range, is not nested in a member card, so it keeps its claim and
// preflight still rejects it.
foreach (
	array(
		'partial' => '</div><!-- /wp:group -->' . $dialog_tail,
		'same'    => $dialog_region,
	) as $label => $markup
) {
	$conflict_lifecycle = $dialog_lifecycle;
	$conflict_lifecycle['entities']['carts-declaration']['manifest']['carts'] = array( array( 'source_path' => 'website/shop.html', 'selector' => $dialog_grid, 'bindings' => array( $dialog_cart( 'website/shop.html', $markup ) ) ) );
	$conflict_adopted   = Static_Site_Importer_Product_Fallback_Reconciler::with_adopted_product_regions( $conflict_lifecycle, $dialog_plan, array() );
	$assert( 1 === count( $conflict_adopted['entities']['carts-declaration']['manifest']['carts'][0]['bindings'] ?? array() ), 'card-cart-dialogs-' . $label . '-cart-claim-is-kept' );
	$conflict_preflight = Static_Site_Importer_Runtime_Entity_Binding_Validation::preflight_runtime_entity_binding_anchors( $dialog_plan, $conflict_adopted, array() );
	$assert( ! empty( $conflict_preflight['diagnostics'] ), 'card-cart-dialogs-preflight-resolves-a-' . $label . '-cart-claim' );
}

// The grid's completed receipt proves each card's cart-view finding, which
// it replaced whole; a cart-view finding outside the grid stays unresolved.
list( $dialog_identity, $dialog_hash ) = Static_Site_Importer_Commerce_Region_Identity::page_region_fallback_identity( 'product-grid', 'website/shop.html', $dialog_grid );
$dialog_grid_row                       = array_merge(
	$grid_binding_row,
	array(
		'source_path'                      => 'website/shop.html',
		'selector'                         => $dialog_grid,
		'role'                             => 'commerce_collection',
		'declaration_id'                   => 'products-declaration',
		'fallback_reconciliation_identity' => $dialog_identity,
		'fallback_hash'                    => $dialog_hash,
	)
);
$dialog_report = Static_Site_Importer_Report_Diagnostics::new_conversion_report( 'website/shop.html' );
$dialog_report->append_diagnostic( array( 'type' => 'unsupported_html_fallback', 'diagnostic_code' => 'html_product_grid_fallback', 'source_path' => 'website/shop.html', 'selector' => $dialog_grid, 'container_selector' => $dialog_grid ) );
foreach ( array( $dialog_views[0]['selector'], $dialog_views[1]['selector'], 'main > aside > dialog' ) as $selector ) {
	$dialog_report->append_diagnostic( array( 'type' => 'unsupported_html_fallback', 'diagnostic_code' => 'html_cart_view_fallback', 'source_path' => 'website/shop.html', 'selector' => $selector ) );
}
$dialog_report->merge_quality( array( 'fallback_count' => 4 ) );
$dialog_report['materialization_receipt'] = array(
	'completed' => array(
		'runtime_declarations' => array( 'entity_bindings' => array( $dialog_grid_row ) ),
		'materialized_pages'   => array( 'website/shop.html' => array( 'content_hash' => hash( 'sha256', 'materialized-page-content-with-the-grid-replacement' ) ) ),
	),
);
Static_Site_Importer_Quality_Gates::reconcile_provider_materialized_fallbacks( $dialog_report );
$dialog_states = array();
foreach ( $dialog_report->diagnostics() as $diagnostic ) {
	$dialog_states[ (string) ( $diagnostic['selector'] ?? '' ) ] = $diagnostic['fallback_resolution']['state'] ?? '';
}
$assert( 'resolved_by_provider' === ( $dialog_states[ $dialog_grid ] ?? '' ) && 'resolved_by_provider' === ( $dialog_states[ $dialog_views[0]['selector'] ] ?? '' ) && 'resolved_by_provider' === ( $dialog_states[ $dialog_views[1]['selector'] ] ?? '' ), 'card-cart-dialog-findings-resolve-through-the-grid-receipt', (string) wp_json_encode( $dialog_states ) );
$assert( 'unresolved' === ( $dialog_states['main > aside > dialog'] ?? '' ) && 1 === ( $dialog_report['quality_resolutions']['unresolved_fallback_count'] ?? 0 ) && 4 === count( $dialog_report['quality_resolutions']['resolutions'] ?? array() ), 'cart-view-finding-outside-the-grid-stays-unresolved' );

if ( $failures ) {
	fwrite( STDERR, implode( "\n", $failures ) . "\n" );
	exit( 1 );
}

echo 'OK: product grid binding smoke passed (' . $assertions . " assertions)\n";
