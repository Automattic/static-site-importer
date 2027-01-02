<?php
/**
 * Commerce declarations and provider block bindings.
 *
 * @package StaticSiteImporter
 */

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ThemeBootstrap;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

require __DIR__ . '/support/site-plan-materializer-harness.inc';
require __DIR__ . '/support/site-plan-materializer-fixtures.inc';

[ $artifact ] = $compile_basic_plan();

$product_grid_artifact = array(
	'entrypoint' => 'index.html',
	'files'      => array(
		'index.html' => '<main><ul class="products"><li><article class="product-card"><h3>Tour Tee</h3><p>Heavy cotton shirt.</p><div class="price">$30</div><button class="add-to-cart">Add to cart</button></article></li><li><article class="product-card"><h3>Signed CD</h3><p>Hand-signed disc.</p><div class="price">$15</div><button class="add-to-cart">Add to cart</button></article></li></ul></main>',
	),
	'runtime_declarations' => array(
		array( 'kind' => 'dependency', 'capability' => 'shop', 'source_path' => 'index.html', 'required_for' => array( 'entity_collection:products' ) ),
		array(
			'kind'        => 'entity_collection',
			'type'        => 'products',
			'source_path' => 'index.html',
			'payload'     => array(
				'schema'   => 'generic/products/v1',
				'entities' => array(
					array( 'name' => 'Tour Tee', 'slug' => 'tour-tee', 'regular_price' => '30', 'source_path' => 'index.html', 'selector' => 'ul.products li:nth-child(1)' ),
					array( 'name' => 'Signed CD', 'slug' => 'signed-cd', 'regular_price' => '15', 'source_path' => 'index.html', 'selector' => 'ul.products li:nth-child(2)' ),
				),
			),
		),
	),
);
$product_grid_plan     = ( new ArtifactCompiler() )->compile( $product_grid_artifact )->toArray()['source_reports']['wordpress_site_plan'];
// Newer transformers also declare the templated grid as an optional `product_grids` collection beside the explicit declarations.
$declared_grids        = array_values( array_filter( $product_grid_plan['runtime_declarations'] ?? array(), static fn ( $declaration ): bool => 'entity_collection' === ( $declaration['kind'] ?? '' ) && 'product_grids' === ( $declaration['type'] ?? '' ) ) );
$declared_products     = array_values( array_filter( $product_grid_plan['runtime_declarations'] ?? array(), static fn ( $declaration ): bool => ! ( 'entity_collection' === ( $declaration['kind'] ?? '' ) && 'product_grids' === ( $declaration['type'] ?? '' ) ) ) );
$assert( 2 === count( $declared_products ) && 'shop' === ( $declared_products[0]['capability'] ?? '' ) && 'products' === ( $declared_products[1]['type'] ?? '' ), 'canonical plans carry explicit typed product declarations without diagnostic mutation' );
$assert( count( $declared_grids ) <= 1, 'a canonical plan declares at most one optional product grid collection beside the explicit declarations' );
$assert( true === in_array( 'entity_collection:products', $declared_products[0]['required_for'] ?? array(), true ), 'declared product entities retain the required capability relationship' );
$assert( array( 'tour-tee', 'signed-cd' ) === array_column( $declared_products[1]['payload']['entities'] ?? array(), 'slug' ), 'canonical declarations retain product rows unchanged' );
$declared_entities  = $declared_products[1]['payload']['entities'] ?? array();
$declared_selectors = array_column( $declared_entities, 'selector' );
$assert( 2 === count( array_unique( $declared_selectors ) ) && 2 === count( array_filter( $declared_selectors, static fn( $selector ): bool => is_string( $selector ) && '' !== $selector ) ) && 2 === count( array_filter( array_column( $declared_entities, 'source_path' ), static fn( $source ): bool => is_string( $source ) && '' !== $source ) ), 'canonical declarations retain compiler-owned exact classic source identities' );
$declared_lifecycle = Static_Site_Importer_Entity_Materializer_Registry::plan_runtime_lifecycle( $product_grid_plan, array() );
$assert( 'runtime_declarations' === ( $declared_lifecycle['status'] ?? '' ) && true === ( reset( $declared_lifecycle['entities'] )['required'] ?? false ), 'declared product entities enter the generic runtime lifecycle' );

$entity_artifact                         = $artifact;
$entity_artifact['files']['index.html']  = '<main><h1>Home</h1><div class="wp-block-buttons"><button>Add</button></div></main>';
// Anchor on the block the compiler actually emits for this source, so the
// smoke follows compiler presentation changes instead of pinning them.
$entity_compiled                         = ( new ArtifactCompiler() )->compile( $entity_artifact )->toArray();
preg_match( '#<!-- wp:buttons -->.*?<!-- /wp:buttons -->#s', (string) ( $entity_compiled['serialized_blocks'] ?? '' ), $entity_match );
$entity_search                           = $entity_match[0] ?? '';
$assert( '' !== $entity_search && str_contains( $entity_search, '"tagName":"button"' ), 'the entity fixture anchors on the emitted native button block' );
$entity_artifact['runtime_declarations'] = array(
	array(
		'kind'         => 'dependency',
		'capability'   => 'shop',
		'source_path'  => 'index.html',
		'required_for' => array( 'entity_collection:products' ),
	),
	array(
		'kind'        => 'entity_collection',
		'type'        => 'products',
		'source_path' => 'index.html',
		'payload'     => array(
			'schema'   => 'generic/products/v1',
			'entities' => array(
				array(
					'name'             => 'Aero Mug',
					'slug'             => 'aero-mug',
					'regular_price'    => '24',
					'source_selectors' => array( '.product-card' ),
					'bindings'         => array(
						array(
							'schema'                       => 'generic/block-binding/v1',
							'source_path'                  => 'index.html',
							'search_block_markup'          => $entity_search,
							'occurrence'                   => 1,
							'role'                         => 'commerce_controls',
							'superseded_runtime_selectors' => array( '.add-to-cart' ),
						),
					),
				),
			),
		),
	),
);
$entity_plan                             = ( new ArtifactCompiler() )->compile( $entity_artifact )->toArray()['source_reports']['wordpress_site_plan'];
$prepare_lifecycle                       = new ReflectionMethod( Static_Site_Importer_Entity_Materializer_Registry::class, 'plan_runtime_lifecycle' );
$entity_lifecycle                        = $prepare_lifecycle->invoke( null, $entity_plan, array() );
$assert( 'runtime_declarations' === ( $entity_lifecycle['status'] ?? '' ), 'v2 entity declarations enter the active SSI runtime lifecycle' );
$assert( 'woocommerce_simple_product' === ( $entity_lifecycle['entities'][ $entity_plan['runtime_declarations'][1]['reconciliation_identity'] ]['adapter']['id'] ?? '' ) || 'woocommerce_simple_product' === ( reset( $entity_lifecycle['entities'] )['adapter']['id'] ?? '' ), 'product collections resolve through the configured WooCommerce adapter' );
$prepared_entity = reset( $entity_lifecycle['entities'] );
$assert( 'Aero Mug' === ( $prepared_entity['manifest']['products'][0]['name'] ?? '' ) && true === ( $prepared_entity['required'] ?? false ), 'v2 product rows validate and retain their required dependency relationship' );
$prepared_entity_lifecycle = $prepare_lifecycle->invoke( null, $entity_plan, array( 'runtime_lifecycle_phase' => 'prepare' ) );
$prepared_entity_manifest  = reset( $prepared_entity_lifecycle['entities'] );
$assert( 'Aero Mug' === ( $prepared_entity_manifest['manifest']['products'][0]['name'] ?? '' ), 'dependency preparation retains declared provider entities until resume validates them' );

// Provider declarations keep portable asset tokens, while resolver output carries
// destination-specific URLs. Binding preflight must use the latter without
// mutating the canonical declaration retained by the lifecycle.
$token_anchor                = '<!-- wp:buttons --><div><img src="{{wordpress-site-plan:asset:hero}}"></div><!-- /wp:buttons -->';
$resolved_anchor             = '<!-- wp:buttons --><div><img src="https://example.test/wp-content/themes/entity-plan/assets/hero.svg"></div><!-- /wp:buttons -->';
$token_entity_declaration_id = (string) array_key_first( $entity_lifecycle['entities'] );
$token_lifecycle             = $entity_lifecycle;
$token_lifecycle['entities'][ $token_entity_declaration_id ]['manifest']['products'][0]['bindings'][0]['search_block_markup'] = $token_anchor;
$resolved_declaration = $entity_plan['runtime_declarations'][1];
$resolved_declaration['payload']['entities'][0]['bindings'][0]['search_block_markup'] = $resolved_anchor;
$resolved_binding_plan     = array(
	'pages'                => array(
		array(
			'source_path'           => 'index.html',
			'resolved_block_markup' => '<main>' . $resolved_anchor . '</main>',
		),
	),
	'runtime_declarations' => array( $resolved_declaration ),
);
$resolve_binding_manifests = new ReflectionMethod( Static_Site_Importer_Entity_Materializer_Registry::class, 'with_resolved_binding_manifests' );
$preflight_bindings        = new ReflectionMethod( Static_Site_Importer_Runtime_Entity_Binding_Validation::class, 'preflight_runtime_entity_binding_anchors' );
$assert( is_wp_error( $preflight_bindings->invoke( null, $resolved_binding_plan, $token_lifecycle, array() ) ), 'canonical token anchors fail against destination-specific resolved page URLs before projection' );
$resolved_lifecycle = $resolve_binding_manifests->invoke( null, $token_lifecycle, $resolved_binding_plan );
$assert( $token_anchor === ( $token_lifecycle['entities'][ $token_entity_declaration_id ]['manifest']['products'][0]['bindings'][0]['search_block_markup'] ?? '' ) && $resolved_anchor === ( $resolved_lifecycle['entities'][ $token_entity_declaration_id ]['manifest']['products'][0]['bindings'][0]['search_block_markup'] ?? '' ), 'resolved binding projection changes only lifecycle binding anchors and preserves canonical declarations' );
$assert( true === $preflight_bindings->invoke( null, $resolved_binding_plan, $resolved_lifecycle, array() ), 'resolved provider binding anchors match the exact page markup consumed by materialization' );
$assert( $token_lifecycle === $resolve_binding_manifests->invoke( null, $token_lifecycle, array( 'pages' => $resolved_binding_plan['pages'] ) ), 'plans without resolved runtime declarations retain canonical lifecycle behavior' );

// A collection provider renders its item template card and per-item slot
// values in place of page content, so those take the resolver's destination
// URLs too. A canonical token left in them renders as a broken image.
$grid_id         = str_repeat( 'f', 64 );
$grid_card       = static fn( string $src ): string => '<!-- wp:image --><figure class="wp-block-image"><img src="' . $src . '"></figure><!-- /wp:image -->';
$grid_entity     = static fn( string $src ): array => array(
	'source_path'   => 'index.html',
	'selector'      => '.grid',
	'bindings'      => array(),
	'item_template' => array( 'block_markup' => $grid_card( $src ) ),
	'items'         => array( array( 'slots' => array( 'image' => array( 'markup' => $grid_card( $src ) ) ) ) ),
);
$grid_token      = '{{wordpress-site-plan:asset:card}}';
$grid_url        = 'https://example.test/wp-content/themes/entity-plan/assets/card.png';
$grid_lifecycle  = array(
	'entities' => array(
		$grid_id => array(
			'adapter'  => array( 'entity_collection' => 'product_grids' ),
			'manifest' => array( 'product_grids' => array( $grid_entity( $grid_token ) ) ),
		),
	),
);
$grid_resolved   = $resolve_binding_manifests->invoke(
	null,
	$grid_lifecycle,
	array(
		'runtime_declarations' => array(
			array(
				'kind'                    => 'entity_collection',
				'type'                    => 'product_grids',
				'reconciliation_identity' => $grid_id,
				'payload'                 => array(
					'schema'   => 'generic/product-grids/v1',
					'entities' => array( $grid_entity( $grid_url ) ),
				),
			),
		),
	)
);
$grid_projected  = is_array( $grid_resolved ) ? ( $grid_resolved['entities'][ $grid_id ]['manifest']['product_grids'][0] ?? array() ) : array();
$assert( $grid_card( $grid_url ) === ( $grid_projected['item_template']['block_markup'] ?? '' ) && $grid_card( $grid_url ) === ( $grid_projected['items'][0]['slots']['image']['markup'] ?? '' ), 'resolved collection item template and slot markup replace canonical asset tokens', (string) wp_json_encode( $grid_projected ) );

$binding_preflight_cases = array(
	'missing' => array(
		'code' => 'static_site_importer_runtime_binding_cardinality_mismatch',
		'lifecycle' => array( 'entities' => array( 'missing' => array( 'adapter' => array(), 'manifest' => array( 'products' => array( array( 'bindings' => array( array( 'source_path' => 'index.html', 'search_block_markup' => '<!-- wp:paragraph --><p>missing</p><!-- /wp:paragraph -->', 'occurrence' => 1 ) ) ) ) ) ) ) ),
	),
	'protected' => array(
		'code' => 'static_site_importer_runtime_binding_target_protected',
		'lifecycle' => array( 'entities' => array( 'protected' => array( 'adapter' => array(), 'manifest' => array( 'products' => array( array( 'bindings' => array( array( 'source_path' => 'index.html', 'search_block_markup' => $resolved_anchor, 'occurrence' => 1 ) ) ) ) ) ) ) ),
	),
);
foreach ( $binding_preflight_cases as $case_name => $binding_preflight_case ) {
	$binding_preflight_callbacks = 0;
	foreach ( $binding_preflight_case['lifecycle']['entities'] as &$binding_preflight_entity ) {
		$binding_preflight_entity['adapter']['materializer']      = static function () use ( &$binding_preflight_callbacks ): array { ++$binding_preflight_callbacks; return array(); };
		$binding_preflight_entity['adapter']['entity_collection'] = 'products';
	}
	unset( $binding_preflight_entity );
	$case_prepared = array(
		'args' => array(),
		'resolved' => $resolved_binding_plan,
	);
	if ( 'protected' === $case_name ) {
		$case_prepared['resolved']['pages'][0]['skip_materialization'] = true;
	}
	$inserts_before_binding_preflight = $GLOBALS['ssi_plan_insert_calls'];
	$binding_preflight                = Static_Site_Importer_Prepared_Plan_Application::materialize( $case_prepared, $binding_preflight_case['lifecycle'], null, array(), array() );
	$assert( is_wp_error( $binding_preflight ) && $binding_preflight_case['code'] === $binding_preflight->get_error_code() && 0 === $binding_preflight_callbacks && $inserts_before_binding_preflight === $GLOBALS['ssi_plan_insert_calls'], $case_name . ' runtime bindings reject before companion, dependency, provider, or WordPress mutation' );
}

$collision_artifact = array(
	'entrypoint' => 'index.html',
	'files'      => array( 'index.html' => '<main><form id="contact" action="/contact" method="post"><label>Email<input type="email" name="email"></label><p><a id="basket" href="/basket">See basket</a></p><button type="submit">Send</button></form></main>' ),
);
$collision_plan = ( new ArtifactCompiler() )->compile( $collision_artifact )->toArray()['source_reports']['wordpress_site_plan'];
$register_plan_blocks( $collision_plan );
$cart_link = '<a id="basket" href="/basket">See basket</a>';

/** WordPress helpers used by the real form mapper in this harness. */
function wp_strip_all_tags( string $text ): string {
	return strip_tags( $text );
}
/** Serialize a single block using the harness's block runtime. */
function serialize_block( array $block ): string {
	global $block_runtime;
	return $block_runtime->serializeBlocks( array( $block ) );
}
require_once __DIR__ . '/fixtures/core-html-api.php';
$core = require __DIR__ . '/fixtures/wordpress-core-root.php';
// Load the parser classes without Core's blocks.php, which defines serialize_block().
foreach ( array( 'class-wp-block-processor.php', 'class-wp-block-parser-block.php', 'class-wp-block-parser-frame.php', 'class-wp-block-parser.php', 'block-template-utils.php' ) as $file ) {
	if ( is_file( $core . '/wp-includes/' . $file ) ) {
		require_once $core . '/wp-includes/' . $file;
	}
}
// Register after the standalone compiler has selected its own block runtime.
if ( ! function_exists( 'parse_blocks' ) ) {
	function parse_blocks( $markup ) {
		return ( new WP_Block_Parser() )->parse( $markup );
	}
}

foreach ( array( 'overlap', 'duplicate', 'classic-overlap', 'classic-duplicate' ) as $case_name ) {
	$case_args     = array( 'slug' => 'binding-collision-' . $case_name );
	$classic       = str_starts_with( $case_name, 'classic-' );
	$duplicate     = str_ends_with( $case_name, 'duplicate' );
	$cart_selector = 'classic-duplicate' === $case_name ? '#contact' : 'a#basket';
	if ( $classic ) {
		$case_args['theme_materialization']    = 'classic';
		$case_args['classic_theme_projection'] = Static_Site_Importer_Classic_Theme_Projection::build( $collision_artifact, $collision_plan );
	}
	$case_prepared  = Static_Site_Importer_Site_Plan_Preparation::prepare_for_materialization( $collision_plan, $case_args );
	$case_lifecycle = Static_Site_Importer_Entity_Materializer_Registry::plan_runtime_lifecycle( $collision_plan, array() );
	$form_id        = array_key_first( $case_lifecycle['entities'] );
	if ( $classic ) {
		$case_lifecycle['entities'][ $form_id ]['manifest']['forms'][0]['selector'] = 'form#contact';
	}
	$form                                                           = $case_lifecycle['entities'][ $form_id ]['manifest']['forms'][0];
	$case_lifecycle['dependencies']                                 = array();
	$case_lifecycle['entities'][ $form_id ]['adapter']['materializer'] = static function ( array $manifest ) use ( $register_document_blocks, $block_runtime ): array {
		$map                      = new ReflectionMethod( Static_Site_Importer_Form_Seeder::class, 'seed_form' );
		$row                      = $map->invoke( null, $manifest['forms'][0], true, Static_Site_Importer_Form_Seeder::scope_allocator(), array() );
		$row['fallback_identity'] = $manifest['forms'][0]['fallback_identity'];
		$register_document_blocks( $block_runtime->parseBlocks( $row['block_markup'] ) );
		return array( 'status' => 'completed', 'counts' => array( $row['status'] => 1 ), 'forms' => array( $row ) );
	};
	$loser_calls   = 0;
	$loser_binding = $form['bindings'][0];
	if ( ! $duplicate ) {
		$loser_binding['search_block_markup'] = $cart_link;
	}
	$loser_binding['role'] = 'commerce_cart_link';
	$case_lifecycle['entities']['cart'] = array(
		'adapter' => array(
			'entity_collection' => 'cart_links',
			'entity_type'       => 'cart_link',
			'materializer'      => static function () use ( &$loser_calls ): array {
				++$loser_calls;
				return array();
			},
		),
		'manifest' => array( 'cart_links' => array( array( 'source_path' => 'index.html', 'selector' => $cart_selector, 'bindings' => array( $loser_binding ) ) ) ),
	);
	if ( ! $duplicate ) {
		$case_lifecycle['entities'] = array_reverse( $case_lifecycle['entities'], true );
	}
	$result = Static_Site_Importer_Prepared_Plan_Application::materialize( $case_prepared, $case_lifecycle, null, array(), array() );
	$assert( ! is_wp_error( $result ) && 'completed' === $result['receipt']['status'] && 0 === $loser_calls, $case_name . ' imports without dispatching the losing provider: ' . ( is_wp_error( $result ) ? $result->get_error_message() : $loser_calls ) );
	$post_id = $result['receipt']['completed']['pages']['index.html'];
	$stored  = get_post( $post_id )->post_content;
	if ( $classic ) {
		$classic_binding = $result['receipt']['completed']['runtime_declarations']['classic_html_bindings'][0];
		$stored_pages    = json_decode( (string) file_get_contents( $GLOBALS['ssi_plan_root'] . '/' . $case_args['slug'] . '/classic-pages.json' ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Inspect the generated fixture.
		$assert( str_contains( $stored_pages['pages']['index.html']['html'] ?? '', $classic_binding['reconciliation_identity'] ), 'classic page stores the winning form render token' );
		$stored = $classic_binding['render']['content'];
	}
	$assert( str_contains( $stored, 'wp:jetpack/contact-form' ) && str_contains( $stored, 'wp:jetpack/field-email' ) && str_contains( $stored, $cart_link ), $case_name . ' persists a mapped form and the original cart link markup' );
	$project = new ReflectionMethod( Static_Site_Importer_Theme_Generator::class, 'project_materialization_result' );
	$public  = $project->invoke( null, $result, $case_args );
	$code    = Static_Site_Importer_Diagnostic_Loss_Classes::OVERLAPPING_PROVIDER_BINDING;
	$summary = $public['import_report_summary'] ?? array();
	$assert( false === ( $summary['quality_pass'] ?? null ) && in_array( $code, $summary['quality_errors'] ?? array(), true ) && 1 === ( $summary['affected_page_count'] ?? null ), $case_name . ' fails the quality gate and attributes the loss to the imported page' );
	$losses = array_values( array_filter( $public['import_report']['diagnostics'] ?? array(), static fn( array $row ): bool => $code === ( $row['code'] ?? '' ) ) );
	$loss   = $losses[0] ?? array();
	$assert( 1 === count( $losses ) && 'omitted_unit' === $loss['loss_class'] && 'error' === $loss['severity'] && 'index.html' === $loss['source_path'] && 'cart_link' === $loss['entity_type'] && $cart_selector === $loss['selector'] && 'form' === $loss['kept_entity_type'] && $form['selector'] === $loss['kept_selector'], $case_name . ' names both controls and selectors in one error' );
}

$purchase_source   = 'index.html';
$purchase_selector = 'form#purchase';
$purchase_artifact = array(
	'entrypoint' => $purchase_source,
	'files'      => array( $purchase_source => '<main><form id="purchase" action="/cart/add" method="post"><input type="hidden" name="id" value="kite-variant"><a id="basket" href="/basket">See basket</a><button type="submit">Add to cart</button></form></main>' ),
);
$purchase_plan     = ( new ArtifactCompiler() )->compile( $purchase_artifact )->toArray()['source_reports']['wordpress_site_plan'];
$purchase_fallback = array(
	'diagnostic_code'  => 'html_form_fallback',
	'form_intent'      => 'commerce_add_to_cart',
	'source_path'      => $purchase_source,
	'selector'         => $purchase_selector,
	'controls'         => array( array( 'type' => 'hidden', 'name' => 'id', 'value' => 'kite-variant' ) ),
	'bindings'         => array(
		array(
			'source_path'         => $purchase_source,
			'search_block_markup' => $purchase_plan['pages'][0]['canonical_block_markup'],
			'occurrence'          => 1,
		),
	),
);
$register_plan_blocks( $purchase_plan );
$product_adapter                 = Static_Site_Importer_Woo_Product_Seeder::adapter();
$product_adapter['materializer'] = static fn(): array => array(
	'status'   => 'completed',
	'counts'   => array( 'created' => 1 ),
	'products' => array( array( 'id' => 42, 'slug' => 'paper-kite', 'status' => 'created' ) ),
);
foreach ( array( 'catalog-only', 'kept-cart-link', 'omitted-product' ) as $case_name ) {
	$case_args = array(
		'slug'                     => 'classic-purchase-' . $case_name,
		'theme_materialization'    => 'classic',
		'classic_theme_projection' => Static_Site_Importer_Classic_Theme_Projection::build( $purchase_artifact, $purchase_plan ),
	);
	$product = array( 'name' => 'Paper Kite', 'slug' => 'paper-kite', 'source_page' => $purchase_source );
	if ( 'omitted-product' === $case_name ) {
		$product['source_path'] = $purchase_source;
		$product['selector']    = 'a#basket';
		$product['variants']    = array( array( 'source_id' => 'kite-variant' ) );
	}
	$case_lifecycle = array(
		'entities'     => array( 'catalog' => array( 'adapter' => $product_adapter, 'manifest' => array( 'products' => array( $product ) ) ) ),
		'dependencies' => array(),
	);
	$kept_selector = 'omitted-product' === $case_name ? $purchase_selector : 'a#basket';
	if ( 'catalog-only' !== $case_name ) {
		$cart                              = array( 'source_path' => $purchase_source, 'selector' => $kept_selector );
		$case_lifecycle['entities']['cart'] = array(
			'adapter'  => array(
				'entity_collection'        => 'cart_links',
				'entity_type'              => 'cart_link',
				'materializer'             => static fn(): array => array( 'status' => 'completed', 'counts' => array( 'mapped' => 1 ), 'cart_links' => array( $cart + array( 'status' => 'mapped' ) ) ),
				'classic_binding_callback' => static fn(): array => array( 'kind' => 'shortcode', 'content' => '[test_cart_link]' ),
			),
			'manifest' => array( 'cart_links' => array( $cart ) ),
		);
	}
	$case_prepared = Static_Site_Importer_Site_Plan_Preparation::prepare_for_materialization( $purchase_plan, $case_args );
	$assert( 'prepared' === $case_prepared['status'], 'classic purchase fixture prepares' );
	// Inject producer fallback evidence after canonical plan validation.
	$case_prepared['plan']['quality']['fallbacks'][] = $purchase_fallback;
	$result                                        = Static_Site_Importer_Prepared_Plan_Application::materialize( $case_prepared, $case_lifecycle, null, array(), array() );
	$assert( ! is_wp_error( $result ) && 'completed' === $result['receipt']['status'], $case_name . ' classic purchase import completes: ' . ( is_wp_error( $result ) ? $result->get_error_message() : '' ) );
	$classic_bindings = $result['receipt']['completed']['runtime_declarations']['classic_html_bindings'];
	$theme_dir        = $GLOBALS['ssi_plan_root'] . '/' . $case_args['slug'];
	$stored_pages     = json_decode( (string) file_get_contents( $theme_dir . '/classic-pages.json' ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Inspect the generated fixture.
	$stored_bindings  = json_decode( (string) file_get_contents( $theme_dir . '/classic-bindings.json' ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Inspect the generated fixture.
	$stored_html      = $stored_pages['pages'][ $purchase_source ]['html'] ?? '';
	$binding_id       = $classic_bindings[0]['reconciliation_identity'] ?? '';
	$assert( 1 === count( $classic_bindings ) && 1 === count( $stored_bindings ) && str_contains( $stored_html, '<!--static-site-importer-binding:' . $binding_id . '-->' ), $case_name . ' stores exactly one provider render token and record' );
	$stored_render = $stored_bindings[ $binding_id ]['content'] ?? '';
	$assert( 42 === ( $result['entities']['catalog']['products'][0]['id'] ?? null ), $case_name . ' retains the seeded catalog row' );
	$public = $project->invoke( null, $result, $case_args );
	$losses = array_values( array_filter( $public['import_report']['diagnostics'] ?? array(), static fn( array $row ): bool => $code === ( $row['code'] ?? '' ) ) );
	if ( 'catalog-only' === $case_name ) {
		$assert( empty( $losses ) && ! str_contains( $stored_html, '<form' ) && '[add_to_cart id="42" show_price="false"]' === $stored_render, 'classic catalog-only fallback replaces the source form with WooCommerce output' );
	} else {
		$assert( '[test_cart_link]' === $stored_render, $case_name . ' retains the control kept in preflight' );
		$assert( 'kept-cart-link' !== $case_name || str_contains( $stored_html, '<form' ), 'the omitted recovered purchase form remains in the classic source markup' );
		$summary = $public['import_report_summary'];
		$assert( false === $summary['quality_pass'] && in_array( $code, $summary['quality_errors'], true ) && 1 === $summary['affected_page_count'], $case_name . ' fails the quality gate for one affected page' );
		$omitted_selector = 'kept-cart-link' === $case_name ? $purchase_selector : 'a#basket';
		$assert( 1 === count( $losses ) && $purchase_source === $losses[0]['source_path'] && 'error' === $losses[0]['severity'] && 'product' === $losses[0]['entity_type'] && $omitted_selector === $losses[0]['selector'] && 'cart_link' === $losses[0]['kept_entity_type'] && $kept_selector === $losses[0]['kept_selector'], $case_name . ' reports one omission and identifies both controls' );
	}
}

$binding_method        = new ReflectionMethod( Static_Site_Importer_Entity_Materializer_Registry::class, 'block_bindings' );
$entity_declaration_id = (string) array_key_first( $entity_lifecycle['entities'] );
$entity_bindings       = $binding_method->invoke(
	null,
	$entity_lifecycle,
	array(
		$entity_declaration_id => array(
			'products' => array(
				array(
					'id'     => 42,
					'slug'   => 'aero-mug',
					'status' => 'created',
				),
			),
		),
	)
);
$assert( ! is_wp_error( $entity_bindings ) && '[add_to_cart id="42" class="ssi-commerce-control"]' === trim( strip_tags( $entity_bindings[0]['replacement_block_markup'] ?? '' ) ), 'provider result resolves into a canonical runtime entity binding' );
$assert( array( '.add-to-cart' ) === ( $entity_bindings[0]['superseded_runtime_selectors'] ?? null ), 'provider binding retains its explicit runtime-selector coverage' );
$waived_bindings = $binding_method->invoke(
	null,
	$entity_lifecycle,
	array(
		$entity_declaration_id => array(
			'status'   => 'waived',
			'provider' => 'woocommerce',
		),
	)
);
$assert( array() === $waived_bindings, 'explicit provider waiver retains static fallback without requiring provider markup' );

$binding_artifact = array(
	'entrypoint' => 'index.html',
	'files'      => array( 'index.html' => '<main><h1>Binding</h1><p>Replace me</p><a href="/">Home</a></main>' ),
);
$binding_plan     = ( new ArtifactCompiler() )->compile( $binding_artifact )->toArray()['source_reports']['wordpress_site_plan'];
foreach ( $binding_plan['pages'] as $page ) {
	$register_document_blocks( $block_runtime->parseBlocks( (string) ( $page['canonical_block_markup'] ?? '' ) ) );
}
WP_Block_Type_Registry::get_instance()->register( 'core/shortcode', array() );
$binding_search      = '<!-- wp:paragraph --><p>Replace me</p><!-- /wp:paragraph -->';
$binding_replacement = '<!-- wp:shortcode -->[add_to_cart id="42"]<!-- /wp:shortcode -->';
$binding_receipt     = Static_Site_Importer_Site_Plan_Persistence::materialize(
	$binding_plan,
	array(
		'slug'                    => 'binding-plan',
		'runtime_entity_bindings' => array(
			array(
				'schema'                       => 'static-site-importer/runtime-entity-binding/v1',
				'source_path'                  => 'index.html',
				'search_block_markup'          => $binding_search,
				'replacement_block_markup'     => $binding_replacement,
				'occurrence'                   => 1,
				'role'                         => 'commerce_controls',
				'declaration_id'               => $entity_declaration_id,
				'reconciliation_identity'      => hash( 'sha256', 'binding-test' ),
				'superseded_runtime_selectors' => array( '.add-to-cart' ),
			),
		),
	)
);
$assert( str_contains( $binding_receipt['completed']['materialized_pages']['index.html']['block_markup'] ?? '', '[add_to_cart id="42"]' ) && ! isset( $binding_receipt['plan']['pages'][0]['materialized_block_markup'] ), 'runtime binding is receipt-owned without mutating the canonical resolved plan' );
$assert( hash( 'sha256', $binding_receipt['completed']['materialized_pages']['index.html']['block_markup'] ) === ( $binding_receipt['completed']['materialized_pages']['index.html']['content_hash'] ?? '' ), 'materialized page receipt owns the final provider-bound content hash' );
$binding_provenance = $binding_receipt['completed']['block_provenance'][0] ?? array();
$assert( 'static-site-importer/page-provenance/v1' === ( $binding_provenance['source']['schema'] ?? '' ) && 'index.html' === ( $binding_provenance['source']['source_path'] ?? '' ) && ! isset( $binding_provenance['source']['compiler_node_id'] ), 'receipt uses existing sanitized page provenance without fabricating compiler identities' );
$assert( 'blocks-engine/wordpress-site-plan-resolver' === ( $binding_provenance['stages'][0]['stage'] ?? '' ) && hash( 'sha256', $binding_receipt['plan']['pages'][0]['resolved_block_markup'] ) === ( $binding_provenance['stages'][0]['output']['sha256'] ?? '' ), 'receipt records the resolver output before runtime binding' );
$assert( 'static-site-importer/runtime-entity-bindings' === ( $binding_provenance['stages'][1]['stage'] ?? '' ) && ( $binding_provenance['stages'][0]['output']['sha256'] ?? '' ) === ( $binding_provenance['stages'][1]['input_sha256'] ?? '' ) && hash( 'sha256', $binding_receipt['completed']['materialized_pages']['index.html']['block_markup'] ) === ( $binding_provenance['stages'][1]['output']['sha256'] ?? '' ), 'receipt distinguishes the runtime-binding output from resolver output' );
$assert( ! str_contains( (string) wp_json_encode( $binding_provenance ), '[add_to_cart id="42"]' ), 'runtime-bound provenance does not leak provider markup' );
$binding_post_id = (int) ( $binding_receipt['completed']['pages']['index.html'] ?? 0 );
$assert( str_contains( $GLOBALS['ssi_plan_posts'][ $binding_post_id ]['post_content'] ?? '', '[add_to_cart id=\"42\"]' ), 'page write uses provider-bound markup rather than the static fallback' );
$assert( 'completed' === ( reset( $binding_receipt['completed']['runtime_declarations']['entity_bindings'] )['status'] ?? '' ), 'receipt proves canonical runtime entity binding completion' );
$assert( array( '.add-to-cart' ) === ( reset( $binding_receipt['completed']['runtime_declarations']['entity_bindings'] )['superseded_runtime_selectors'] ?? null ), 'completed receipt retains provider runtime-selector coverage' );
$reconcile_diagnostics = new ReflectionMethod( Static_Site_Importer_Diagnostic_Projection::class, 'after_completed_entity_bindings' );
$runtime_diagnostics   = array(
	array(
		'code'        => 'preserved_runtime_island',
		'source_path' => 'index.html',
		'selector'    => '.add-to-cart',
	),
	array(
		'code'        => 'preserved_runtime_island',
		'source_path' => 'index.html',
		'selector'    => '.qty-btn',
	),
	array(
		'code'        => 'preserved_runtime_island',
		'source_path' => 'other.html',
		'selector'    => '.add-to-cart',
	),
);
$assert( array( '.qty-btn', '.add-to-cart' ) === array_column( $reconcile_diagnostics->invoke( null, $runtime_diagnostics, $binding_receipt ), 'selector' ), 'completed provider coverage removes only the matching page runtime finding and preserves same-selector findings on other pages' );
$prepared_binding_receipt = $binding_receipt;
foreach ( $prepared_binding_receipt['completed']['runtime_declarations']['entity_bindings'] as &$prepared_binding_report ) {
	$prepared_binding_report['status'] = 'prepared';
}
unset( $prepared_binding_report );
$assert( 3 === count( $reconcile_diagnostics->invoke( null, $runtime_diagnostics, $prepared_binding_receipt ) ), 'unpersisted provider bindings never suppress runtime findings' );
$invalid_coverage_binding = array(
	'schema'                       => 'static-site-importer/runtime-entity-binding/v1',
	'source_path'                  => 'index.html',
	'search_block_markup'          => $binding_search,
	'replacement_block_markup'     => $binding_replacement,
	'occurrence'                   => 1,
	'role'                         => 'commerce_controls',
	'declaration_id'               => $entity_declaration_id,
	'reconciliation_identity'      => hash( 'sha256', 'invalid-coverage-binding' ),
	'superseded_runtime_selectors' => '.add-to-cart',
);
$invalid_coverage_receipt = Static_Site_Importer_Site_Plan_Persistence::materialize(
	$binding_plan,
	array(
		'slug'                    => 'invalid-coverage-plan',
		'runtime_entity_bindings' => array( $invalid_coverage_binding ),
	)
);
$assert( 'rejected' === $invalid_coverage_receipt['status'] && 'runtime_entity_binding_invalid' === ( $invalid_coverage_receipt['errors'][0]['code'] ?? '' ), 'direct materializer callers cannot forge malformed runtime-selector coverage' );
$duplicate_binding_plan    = ( new ArtifactCompiler() )->compile(
	array(
		'entrypoint' => 'index.html',
		'files'      => array( 'index.html' => '<main><p>Same</p><p>Same</p></main>' ),
	)
)->toArray()['source_reports']['wordpress_site_plan'];
$duplicate_search          = '<!-- wp:paragraph --><p>Same</p><!-- /wp:paragraph -->';
$duplicate_binding_receipt = Static_Site_Importer_Site_Plan_Persistence::materialize(
	$duplicate_binding_plan,
	array(
		'slug'                    => 'duplicate-binding-plan',
		'runtime_entity_bindings' => array(
			array(
				'schema'                   => 'static-site-importer/runtime-entity-binding/v1',
				'source_path'              => 'index.html',
				'search_block_markup'      => $duplicate_search,
				'replacement_block_markup' => '<!-- wp:shortcode -->[add_to_cart id="42"]<!-- /wp:shortcode -->',
				'occurrence'               => 1,
				'role'                     => 'commerce_controls',
				'declaration_id'           => 'products',
				'reconciliation_identity'  => hash( 'sha256', 'duplicate-binding-1' ),
			),
			array(
				'schema'                   => 'static-site-importer/runtime-entity-binding/v1',
				'source_path'              => 'index.html',
				'search_block_markup'      => $duplicate_search,
				'replacement_block_markup' => '<!-- wp:shortcode -->[add_to_cart id="43"]<!-- /wp:shortcode -->',
				'occurrence'               => 2,
				'role'                     => 'commerce_controls',
				'declaration_id'           => 'products',
				'reconciliation_identity'  => hash( 'sha256', 'duplicate-binding-2' ),
			),
		),
	)
);
$duplicate_markup          = $duplicate_binding_receipt['completed']['materialized_pages']['index.html']['block_markup'] ?? '';
$assert( str_contains( $duplicate_markup, '[add_to_cart id="42"]' ) && str_contains( $duplicate_markup, '[add_to_cart id="43"]' ), 'duplicate markup anchors resolve by descending deterministic occurrence' );
$duplicate_blocks = $block_runtime->parseBlocks( $duplicate_markup );
$assert( 'core/group' === ( $duplicate_blocks[0]['blockName'] ?? '' ) && array( 'core/shortcode', 'core/shortcode' ) === array_column( $duplicate_blocks[0]['innerBlocks'] ?? array(), 'blockName' ), 'multiple nested replacements preserve the surrounding parsed block topology' );
$malformed_fragment_binding                                 = $invalid_coverage_binding;
$malformed_fragment_binding['reconciliation_identity']      = hash( 'sha256', 'malformed-fragment-binding' );
$malformed_fragment_binding['replacement_block_markup']     = '<div>Provider control without a block wrapper</div>';
$malformed_fragment_binding['superseded_runtime_selectors'] = array( '.add-to-cart' );
$inserts_before_malformed_fragment                          = $GLOBALS['ssi_plan_insert_calls'];
$malformed_fragment_receipt                                 = Static_Site_Importer_Site_Plan_Persistence::materialize(
	$binding_plan,
	array(
		'slug'                    => 'malformed-fragment-binding-plan',
		'runtime_entity_bindings' => array( $malformed_fragment_binding ),
	)
);
$malformed_fragment_diagnostic                              = $malformed_fragment_receipt['diagnostics'][0] ?? array();
$assert( 'rejected' === $malformed_fragment_receipt['status'] && 'runtime_entity_binding_replacement_invalid' === ( $malformed_fragment_receipt['errors'][0]['code'] ?? '' ) && $inserts_before_malformed_fragment === $GLOBALS['ssi_plan_insert_calls'] && 'index.html' === ( $malformed_fragment_diagnostic['source_path'] ?? '' ) && $malformed_fragment_binding['reconciliation_identity'] === ( $malformed_fragment_diagnostic['reconciliation_identity'] ?? '' ), 'malformed replacement fragments are rejected with binding attribution before page mutation' );
$topology_breaking_binding                                 = $invalid_coverage_binding;
$topology_breaking_binding['reconciliation_identity']      = hash( 'sha256', 'topology-breaking-binding' );
$topology_breaking_binding['search_block_markup']          = '<!-- wp:paragraph -->';
$topology_breaking_binding['replacement_block_markup']     = '<!-- wp:shortcode /-->';
$topology_breaking_binding['superseded_runtime_selectors'] = array( '.add-to-cart' );
$inserts_before_topology_break                             = $GLOBALS['ssi_plan_insert_calls'];
$topology_breaking_receipt                                 = Static_Site_Importer_Site_Plan_Persistence::materialize(
	$binding_plan,
	array(
		'slug'                    => 'topology-breaking-binding-plan',
		'runtime_entity_bindings' => array( $topology_breaking_binding ),
	)
);
$topology_breaking_diagnostic                              = $topology_breaking_receipt['diagnostics'][0] ?? array();
$assert( 'rejected' === $topology_breaking_receipt['status'] && 'runtime_entity_bound_block_document_invalid' === ( $topology_breaking_receipt['errors'][0]['code'] ?? '' ) && str_contains( $topology_breaking_receipt['errors'][0]['message'], 'index.html' ) && $inserts_before_topology_break === $GLOBALS['ssi_plan_insert_calls'] && 'index.html' === ( $topology_breaking_diagnostic['source_path'] ?? '' ) && array( $topology_breaking_binding['reconciliation_identity'] ) === ( $topology_breaking_diagnostic['binding_reconciliation_identities'] ?? array() ), 'final complete documents are rejected when a valid fragment breaks surrounding topology' );
$provider_block_name = 'static-site-importer/runtime-provider-test';
WP_Block_Type_Registry::get_instance()->register( $provider_block_name, array() );
$provider_binding                                 = $invalid_coverage_binding;
$provider_binding['reconciliation_identity']      = hash( 'sha256', 'registered-provider-binding' );
$provider_binding['replacement_block_markup']     = '<!-- wp:static-site-importer/runtime-provider-test --><div>Provider control</div><!-- /wp:static-site-importer/runtime-provider-test -->';
$provider_binding['superseded_runtime_selectors'] = array( '.add-to-cart' );
$provider_binding_receipt                         = Static_Site_Importer_Site_Plan_Persistence::materialize(
	$binding_plan,
	array(
		'slug'                    => 'registered-provider-binding-plan',
		'runtime_entity_bindings' => array( $provider_binding ),
	)
);
$provider_markup                                  = $provider_binding_receipt['completed']['materialized_pages']['index.html']['block_markup'] ?? '';
$contains_block                                   = static function ( array $blocks, string $block_name ) use ( &$contains_block ): bool {
	foreach ( $blocks as $block ) {
		if ( $block_name === ( $block['blockName'] ?? '' ) || ( ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) && $contains_block( $block['innerBlocks'], $block_name ) ) ) {
			return true;
		}
	}
	return false;
};
$assert( null !== WP_Block_Type_Registry::get_instance()->get_registered( $provider_block_name ), 'registered provider block is available to the materialization runtime' );
$assert( 'completed' === $provider_binding_receipt['status'], 'registered provider blocks pass editor admission without an importer allowlist' );
$assert( $contains_block( $block_runtime->parseBlocks( $provider_markup ), $provider_block_name ), 'registered provider block survives the persisted document round-trip' );
[ , , $loss_plan ] = $compile_basic_plan();
$registry          = WP_Block_Type_Registry::get_instance();
foreach ( array( 'core/paragraph', 'core/html', 'core/block' ) as $core_name ) {
	if ( ! $registry->is_registered( $core_name ) ) {
		$registry->register( $core_name, array() );
	}
}
$saved_paragraph     = '<!-- wp:paragraph --><p>Saved child</p><!-- /wp:paragraph -->';
$dynamic             = '<!-- wp:future-provider/control /-->';
$static_block        = '<!-- wp:future-provider/control --><aside>Saved content</aside><!-- /wp:future-provider/control -->';
$html_fallback       = '<!-- wp:html --><aside>Saved content</aside><!-- /wp:html -->';
$set_document_markup = static function ( array &$document, string $markup ): void {
	$document['canonical_block_markup'] = $markup;
	$document['content_hash']           = WordPressSitePlan::contentHash( $markup );
};
foreach ( array(
	'wrapper' => array( '<!-- wp:future-provider/control --><div>' . $saved_paragraph . '</div><!-- /wp:future-provider/control -->', $saved_paragraph, 'degraded_unit' ),
	'html'    => array( '<!-- wp:future-provider/control --><div>Saved text' . $saved_paragraph . '</div><!-- /wp:future-provider/control -->', '<!-- wp:html --><div>Saved text<p>Saved child</p></div><!-- /wp:html -->', 'degraded_unit' ),
	'dynamic' => array( $dynamic, '', 'omitted_unit' ),
	'part'    => array( $static_block, $html_fallback, 'degraded_unit' ),
	'pattern' => array( $static_block, $html_fallback, 'degraded_unit' ),
	'pending' => array( $static_block, $html_fallback, 'degraded_unit' ),
) as $label => list( $unknown, $expected, $loss_class ) ) {
	$case_plan        = $loss_plan;
	$case_args        = array(
		'slug'      => 'unknown-provider-' . $label,
		'overwrite' => true,
	);
	$page_index       = array_search( 'index.html', array_column( $case_plan['pages'], 'source_path' ), true );
	$source           = 'index.html';
	$target           = '';
	$pattern_identity = '';
	$before           = $saved_paragraph . "\n" . $unknown . $unknown . $saved_paragraph;
	$after            = $saved_paragraph . "\n" . $expected . $expected . $saved_paragraph;
	if ( 'part' === $label ) {
		$part   = &$case_plan['template_parts'][0];
		$source = $part['source_path'];
		$target = 'parts/' . $part['slug'] . '.html';
		$set_document_markup( $part, $before );
		unset( $part );
		foreach ( $case_plan['writes'] as &$write ) {
			if ( $target === $write['target_path'] ) {
				$write['payload']['data'] = $before;
				$write['payload_hash']    = hash( 'sha256', $before );
			}
		}
		unset( $write );
	} elseif ( 'pattern' === $label ) {
		$pattern_identity = hash( 'sha256', 'unknown-block-pattern' );
		$token            = 'pattern-' . substr( $pattern_identity, 0, 16 );
		$source           = 'wordpress-site-plan/synced-patterns/' . $token;
		$case_plan['reference_semantics']['synced_patterns'] = 'explicit_refs/v1';
		$case_plan['synced_patterns']                        = array(
			array(
				'identity'               => $pattern_identity,
				'title'                  => 'Unknown block pattern',
				'canonical_block_markup' => $before,
				'source_path'            => $source,
				'provenance'             => array( 'source_relation' => 'tab_panels_invariant_content' ),
			),
		);
		$set_document_markup( $case_plan['pages'][ $page_index ], '<!-- wp:block {"ref":"{{wordpress-site-plan:pattern:' . $token . '}}"} /-->' );
	} else {
		// Noncanonical surrounding delimiters prove this is a byte splice, not serialization.
		$opening = '<!-- wp:group { "className" : "untouched" } --><div>';
		$closing = '</div><!-- /wp:group -->';
		$set_document_markup( $case_plan['pages'][ $page_index ], $opening . $before . $closing );
		$after = $opening . $after . $closing;
	}
	if ( 'pending' === $label ) {
		$case_args['theme_runtime_payload'] = array(
			'schema'           => Static_Site_Importer_Companion_Plugin::PAYLOAD_SCHEMA,
			'site_slug'        => $case_args['slug'],
			'site_name'        => 'Pending block fixture',
			'runtime_features' => array(),
			'blocks'           => array(
				array(
					'name'       => 'control',
					'block_json' => array(
						'apiVersion' => 3,
						'name'       => 'future-provider/control',
						'title'      => 'Pending control',
					),
					'render'     => '<aside>Saved content</aside>',
				),
			),
		);
	}
	$bootstrap = ThemeBootstrap::functionsPhp( $case_plan['assets'], array(), $case_plan['template_parts'], $case_plan['reference_tokens'], $case_plan['templates'], $case_plan['pages'], $case_plan['menus'], ( $case_plan['theme']['runtime_emoji'] ?? null ) === 'wordpress' // phpcs:ignore WordPress.WP.CapitalPDangit.MisspelledInText -- Plan enum.
	);
	foreach ( $case_plan['writes'] as &$write ) {
		if ( 'functions.php' === $write['target_path'] ) {
			$write['payload']['data'] = $bootstrap;
			$write['payload_hash']    = hash( 'sha256', $bootstrap );
		}
	}
	unset( $write );
	$case_plan['plan_identity'] = WordPressSitePlan::planIdentity( $case_plan );
	if ( 'pending' === $label ) {
		$prepared = Static_Site_Importer_Site_Plan_Preparation::prepare_for_materialization( $case_plan, $case_args );
		$assert( 'prepared' === $prepared['status'] && ! isset( $prepared['resolved']['pages'][ $page_index ]['materialized_block_markup'] ), 'the generated block is pending at first admission: ' . wp_json_encode( $prepared['receipt']['errors'] ?? array() ) );
		$package                                       = Static_Site_Importer_Generated_Runtime_Package::theme( $case_args['theme_runtime_payload'], $case_args['slug'] );
		$prepared['base_resolved']                     = Static_Site_Importer_Generated_Runtime_Package::with_writes( $prepared['base_resolved'], $package );
		$prepared['prepared_resolved_projection_hash'] = Static_Site_Importer_Site_Plan_Preparation::prepared_resolved_projection_hash( $prepared['base_resolved'] );
		$case_receipt                                  = Static_Site_Importer_Site_Plan_Persistence::materialize_prepared( $prepared );
	} else {
		$case_receipt = Static_Site_Importer_Site_Plan_Persistence::materialize( $case_plan, $case_args );
	}
	$rows = array_values( array_filter( $case_receipt['diagnostics'], static fn( array $row ): bool => 'unregistered_block_degraded' === ( $row['reason_code'] ?? '' ) && 'future-provider/control' === ( $row['block_name'] ?? '' ) ) );
	$assert( 'completed' === $case_receipt['status'] && 1 === count( $rows ) && $source === $rows[0]['source_path'] && $loss_class === $rows[0]['loss_class'], 'unknown block reports one loss on its document: ' . $label . ' ' . wp_json_encode( array( $case_receipt['errors'], $rows ) ) );
	$persisted_pages = $case_receipt['completed']['materialized_pages'];
	$about           = array_column( $loss_plan['pages'], 'canonical_block_markup', 'source_path' )['about.html'];
	$assert( $about === $persisted_pages['about.html']['block_markup'], 'the other page is byte-identical: ' . $label );
	if ( '' !== $target ) {
		$persisted = file_get_contents( $GLOBALS['ssi_plan_root'] . '/' . $case_args['slug'] . '/' . $target ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read the persisted local test fixture.
	} elseif ( '' !== $pattern_identity ) {
		$persisted = Static_Site_Importer_Site_Plan_Persistence::reconciled_post( $pattern_identity, 'wp_block' )->post_content;
	} else {
		$persisted = $persisted_pages['index.html']['block_markup'];
	}
	$assert( $after === $persisted, 'unknown blocks are degraded in place: ' . $label );
	// The public materialization result goes through Receipt_Projection::compose().
	$public    = $project->invoke( null, array(
		'receipt'      => $case_receipt,
		'lifecycle'    => array(),
		'dependencies' => array(),
		'entities'     => array(),
	), $case_args );
	$summaries = $public['import_report_summary']['error_summaries'] ?? array();
	$assert( (bool) array_filter( $summaries, static fn( array $row ): bool => str_contains( $row['message'], 'future-provider/control' ) && str_contains( $row['message'], $source ) ), 'the public summary names the block and document: ' . $label );
}
WP_Block_Type_Registry::get_instance()->register( 'example/companion-control', array() );
$GLOBALS['static_site_importer_companion_block_owners']['example/companion-control'] = array( 'plugin_file' => 'ssi-example/ssi-example.php' );
$companion_binding                             = $provider_binding;
$companion_binding['reconciliation_identity']  = hash( 'sha256', 'declared-companion-binding' );
$companion_binding['replacement_block_markup'] = '<!-- wp:example/companion-control --><div>Companion control</div><!-- /wp:example/companion-control -->';
$companion_receipt                             = Static_Site_Importer_Site_Plan_Persistence::materialize( $binding_plan, array( 'slug' => 'declared-companion-binding-plan', 'runtime_entity_bindings' => array( $companion_binding ) ) );
$assert( 'completed' === $companion_receipt['status'], 'declared companion blocks pass after registration' );
WP_Block_Type_Registry::get_instance()->register( 'example/restricted-parent', array( 'allowed_blocks' => array( 'core/paragraph' ) ) );
WP_Block_Type_Registry::get_instance()->register( 'example/restricted-child', array( 'parent' => array( 'example/other-parent' ) ) );
$hierarchy_binding                             = $provider_binding;
$hierarchy_binding['reconciliation_identity']  = hash( 'sha256', 'hierarchy-diagnostic-binding' );
$hierarchy_binding['replacement_block_markup'] = '<!-- wp:example/restricted-parent --><!-- wp:example/restricted-child --><div>Restricted child</div><!-- /wp:example/restricted-child --><!-- /wp:example/restricted-parent -->';
$hierarchy_receipt                             = Static_Site_Importer_Site_Plan_Persistence::materialize( $binding_plan, array( 'slug' => 'hierarchy-diagnostic-binding-plan', 'runtime_entity_bindings' => array( $hierarchy_binding ) ) );
$hierarchy_reasons                             = array_column( $hierarchy_receipt['diagnostics'] ?? array(), 'reason_code' );
$assert( 'completed' === $hierarchy_receipt['status'] && array() === ( $hierarchy_receipt['errors'] ?? null ) && in_array( 'block_child_not_allowed', $hierarchy_reasons, true ) && in_array( 'block_parent_requirement_not_met', $hierarchy_reasons, true ), 'registered blocks retain parent and allowedBlocks editor-quality diagnostics without reporting transaction errors' );
$hierarchy_failure_receipt = Static_Site_Importer_Site_Plan_Persistence::materialize(
	$binding_plan,
	array(
		'slug'                           => 'hierarchy-diagnostic-failure-plan',
		'runtime_entity_bindings'        => array( $hierarchy_binding ),
		'inject_materialization_failure' => 'theme_write_short',
	)
);
$hierarchy_failure_reasons = array_column( $hierarchy_failure_receipt['diagnostics'] ?? array(), 'reason_code' );
$assert( 'partial' === $hierarchy_failure_receipt['status'] && 'theme_write_failed' === ( $hierarchy_failure_receipt['errors'][0]['code'] ?? '' ) && in_array( 'block_child_not_allowed', $hierarchy_failure_reasons, true ) && in_array( 'block_parent_requirement_not_met', $hierarchy_failure_reasons, true ), 'failed receipts retain nonfatal editor diagnostics while exposing the transaction-breaking cause first' );
$invalid_binding         = array(
	'schema'                   => 'static-site-importer/runtime-entity-binding/v1',
	'source_path'              => 'index.html',
	'search_block_markup'      => '<!-- wp:paragraph --><p>Missing</p><!-- /wp:paragraph -->',
	'replacement_block_markup' => $binding_replacement,
	'occurrence'               => 1,
	'role'                     => 'commerce_controls',
	'declaration_id'           => $entity_declaration_id,
	'reconciliation_identity'  => hash( 'sha256', 'invalid-binding-test' ),
);
$invalid_binding_receipt = Static_Site_Importer_Site_Plan_Persistence::materialize(
	$binding_plan,
	array(
		'slug'                    => 'invalid-binding-plan',
		'runtime_entity_bindings' => array( $invalid_binding ),
	)
);
$assert( 'rejected' === $invalid_binding_receipt['status'] && 'runtime_entity_binding_cardinality_mismatch' === ( $invalid_binding_receipt['errors'][0]['code'] ?? '' ), 'missing or ambiguous provider anchors fail before page writes' );

echo "Site plan materializer commerce smoke passed.\n";
