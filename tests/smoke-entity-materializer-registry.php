<?php
/**
 * Smoke coverage for entity materializer registry Woo dependency behavior.
 *
 * Run from the repository root:
 * php tests/smoke-entity-materializer-registry.php
 *
 * @package StaticSiteImporter
 */

namespace {
	if ( ! defined( 'ABSPATH' ) ) {
		define( 'ABSPATH', dirname( __DIR__ ) . '/' );
	}

	if ( ! function_exists( 'post_type_exists' ) ) {
		function post_type_exists( string $post_type ): bool {
			unset( $post_type );
			return false;
		}
	}

	if ( ! function_exists( 'taxonomy_exists' ) ) {
		function taxonomy_exists( string $taxonomy ): bool {
			unset( $taxonomy );
			return false;
		}
	}

	if ( ! function_exists( 'wp_json_encode' ) ) {
		function wp_json_encode( $value ) {
			return json_encode( $value );
		}
	}

	if ( ! class_exists( 'WP_Error' ) ) {
		class WP_Error {
			public function __construct( private string $code, private string $message, private $data = null ) {}
			public function get_error_code(): string {
				return $this->code; }
			public function get_error_message(): string {
				return $this->message; }
			public function get_error_data() {
				return $this->data; }
		}
	}

	if ( ! function_exists( 'is_wp_error' ) ) {
		function is_wp_error( mixed $value ): bool {
			return $value instanceof WP_Error; }
	}

	require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-woo-product-seeder.php';
	require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-form-seeder.php';
	require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-plugin-materializer.php';
	require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-dependency-manager.php';
	require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-entity-materializer-registry.php';
	require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-product-finding-materializer.php';

	$failures   = array();
	$assertions = 0;
	$assert     = static function ( bool $condition, string $label, string $detail = '' ) use ( &$assertions, &$failures ): void {
		++$assertions;
		if ( ! $condition ) {
			$failures[] = 'FAIL [' . $label . ']' . ( '' !== $detail ? ': ' . $detail : '' );
		}
	};

	$adapter = Static_Site_Importer_Entity_Materializer_Registry::product_adapter();
	$intent  = array(
		'present'       => true,
		'sources'       => array( 'products_manifest' ),
		'product_count' => 1,
	);

	$dependencies = Static_Site_Importer_Dependency_Manager::dependency_rows( $adapter, $intent, false );
	$assert( isset( $dependencies['woocommerce'] ), 'woocommerce-dependency-row-key-preserved' );
	$assert( false === ( $dependencies['woocommerce']['active'] ?? true ), 'missing-woocommerce-reports-inactive' );
	$assert( false === ( $dependencies['woocommerce']['waived'] ?? true ), 'missing-woocommerce-not-waived-by-default' );
	$assert( array( 'WC_Product_Simple', 'product_post_type', 'product_cat_taxonomy' ) === ( $dependencies['woocommerce']['missing_apis'] ?? array() ), 'missing-woocommerce-api-list-preserved' );
	$assert( array( 'products_manifest' ) === ( $dependencies['woocommerce']['sources'] ?? array() ), 'dependency-sources-preserved' );
	$assert( 1 === ( $dependencies['woocommerce']['product_count'] ?? 0 ), 'dependency-product-count-preserved' );
	$assert( false === Static_Site_Importer_Dependency_Manager::dependencies_available( $adapter ), 'adapter-dependencies-not-available-without-woo' );

	$waived_dependencies = Static_Site_Importer_Dependency_Manager::dependency_rows( $adapter, $intent, true );
	$assert( true === ( $waived_dependencies['woocommerce']['waived'] ?? false ), 'waived-row-records-waiver' );
	$dependency_plan = Static_Site_Importer_Dependency_Manager::dependency_plan(
		array(
			'dependencies' => array(
				'products' => array(
					'adapter'  => $adapter,
					'required' => true,
				),
			),
		),
		str_repeat( 'a', 64 )
	);
	$assert( 'woocommerce' === ( $dependency_plan['entries'][0]['slug'] ?? '' ) && array( 'products' ) === ( $dependency_plan['entries'][0]['provenance']['declaration_ids'] ?? array() ), 'dependency-manager-projects-adapter-declarations-to-runtime-plan' );

	$seeding = Static_Site_Importer_Entity_Materializer_Registry::materialize(
		$adapter,
		array(
			'products' => array(
				array(
					'name'          => 'Rye Loaf',
					'slug'          => 'rye-loaf',
					'regular_price' => '12.00',
				),
			),
		)
	);
	$assert( 'skipped' === ( $seeding['status'] ?? '' ), 'missing-woocommerce-skips-seeding' );
	$assert( 'woocommerce_inactive' === ( $seeding['reason'] ?? '' ), 'missing-woocommerce-skip-reason-preserved' );
	$assert( 1 === ( $seeding['counts']['skipped'] ?? 0 ), 'missing-woocommerce-skipped-count-preserved' );
	$assert( 'woocommerce_inactive' === ( $seeding['products'][0]['reason'] ?? '' ), 'missing-woocommerce-product-row-reason-preserved' );

	$failing = Static_Site_Importer_Entity_Materializer_Registry::materialize(
		array( 'materializer' => static fn( array $manifest ) => new WP_Error( 'adapter_failed', 'Adapter failed.' ) ),
		array()
	);
	$assert( is_wp_error( $failing ), 'failing-adapter-wp-error-is-preserved' );
	$assert( 'adapter_failed' === $failing->get_error_code(), 'failing-adapter-error-code-is-preserved' );

	// Product slugs share the producer's WordPress-compatible underscore grammar.
	foreach ( array(
		'underscores' => array( array( 'stand_up_model', 'tungsten-tunning_steels' ), true ),
		'uppercase'   => array( array( 'Stand_Up' ), false ),
		'double-dash' => array( array( 'a--b' ), false ),
		'leading-dash' => array( array( '-a' ), false ),
		'colon'       => array( array( 'a:b' ), false ),
	) as $case => list( $slugs, $valid ) ) {
		$products = array_map(
			static fn( string $slug ): array => array(
				'name'          => 'Product',
				'slug'          => $slug,
				'regular_price' => '12.00',
			),
			$slugs
		);
		$validated = Static_Site_Importer_Commerce_Manifest_Validator::validate_woo_products_manifest(
			array(
				'schema_version' => 1,
				'products'       => $products,
			)
		);
		$assert( $valid ? array() === $validated['errors'] && $slugs === array_column( $validated['products'], 'slug' ) : array( '$.products[0].slug' ) === array_column( $validated['errors'], 'path' ), 'product-slug-manifest:' . $case, wp_json_encode( $validated['errors'] ) );
		foreach ( $products as $product ) {
			$row = Static_Site_Importer_Product_Finding_Materializer::product_finding_manifest_row( $product, '' );
			$assert( $valid ? $product['slug'] === ( $row['slug'] ?? null ) : null === $row, 'product-slug-finding:' . $product['slug'] );
		}
	}

	$duplicate_products = Static_Site_Importer_Commerce_Manifest_Validator::validate_woo_products_manifest(
		array(
			'schema_version' => 1,
			'products'       => array(
				array(
					'name'          => 'One',
					'slug'          => 'same',
					'regular_price' => '10',
				),
				array(
					'name'          => 'Two',
					'slug'          => 'same',
					'regular_price' => '12',
				),
			),
		)
	);
	$assert( ! empty( $duplicate_products['errors'] ), 'duplicate-product-slugs-reject-provider-result-ambiguity' );
	// A price-on-request product declares its captured label instead of a price.
	$unpriced = Static_Site_Importer_Commerce_Manifest_Validator::validate_woo_products_manifest(
		array(
			'schema_version' => 1,
			'products'       => array(
				array(
					'name'        => 'Vase',
					'slug'        => 'vase',
					'price_label' => 'Price on request',
				),
				array(
					'name' => 'Bare',
					'slug' => 'bare',
				),
			),
		)
	);
	$assert( array( '$.products[1].regular_price' ) === array_column( $unpriced['errors'], 'path' ), 'only-a-product-without-price-or-label-is-rejected', wp_json_encode( $unpriced ) );
	$assert( '' === ( $unpriced['products'][0]['regular_price'] ?? null ) && 'Price on request' === ( $unpriced['products'][0]['price_label'] ?? null ), 'price-on-request-product-keeps-its-label-unpriced', wp_json_encode( $unpriced ) );
	$row = Static_Site_Importer_Product_Finding_Materializer::product_finding_manifest_row(
		array(
			'name'        => 'Vase',
			'slug'        => 'vase',
			'price_label' => 'Price on request',
		),
		''
	);
	$assert( is_array( $row ) && 'Price on request' === ( $row['price_label'] ?? null ) && ! isset( $row['regular_price'] ), 'price-on-request-finding-becomes-a-manifest-row', wp_json_encode( $row ) );
	// A producer's shopper-facing category and attribute values reach the seeder.
	$described = Static_Site_Importer_Commerce_Manifest_Validator::validate_woo_products_manifest(
		array(
			'schema_version' => 1,
			'products'       => array(
				array(
					'name'          => 'Fern',
					'slug'          => 'fern',
					'regular_price' => '12.00',
					'category'      => 'Indoor',
					'categories'    => array( 'Ferns' ),
					'attributes'    => array(
						array(
							'key'         => 'light_level',
							'label'       => 'Light level',
							'value'       => 'low',
							'value_label' => 'Shade',
						),
						array(
							'key'   => 'humidity',
							'label' => 'Humidity',
							'value' => 'high',
						),
					),
				),
			),
		)
	);
	$assert( empty( $described['errors'] ) && array( 'Ferns', 'Indoor' ) === ( $described['products'][0]['categories'] ?? null ), 'product-category-joins-categories', wp_json_encode( $described ) );
	$assert(
		array(
			array(
				'key'         => 'light_level',
				'label'       => 'Light level',
				'value'       => 'low',
				'value_label' => 'Shade',
			),
			array(
				'key'         => 'humidity',
				'label'       => 'Humidity',
				'value'       => 'high',
				'value_label' => 'high',
			),
		) === ( $described['products'][0]['attributes'] ?? null ),
		'product-attributes-survive-validation-with-a-value-label',
		wp_json_encode( $described )
	);
	$malformed = Static_Site_Importer_Commerce_Manifest_Validator::validate_woo_products_manifest(
		array(
			'schema_version' => 1,
			'products'       => array(
				array(
					'name'          => 'Fern',
					'slug'          => 'fern',
					'regular_price' => '12.00',
					'attributes'    => array( array( 'key' => 'light_level' ) ),
				),
			),
		)
	);
	$assert( array( '$.products[0].attributes' ) === array_column( $malformed['errors'], 'path' ), 'malformed-product-attributes-are-rejected', wp_json_encode( $malformed['errors'] ) );
	// A product URL names its route only when it has a path of its own; a
	// home-page section (`/#pricing`) keeps the slug route instead of failing.
	foreach ( array(
		'/#pricing'                    => '/products/plan',
		'https://example.com/#pricing' => '/products/plan',
		'https://example.com'          => '/products/plan',
		'/shop/plan/'                  => '/shop/plan',
	) as $url => $route ) {
		$routed = Static_Site_Importer_Commerce_Manifest_Validator::validate_woo_products_manifest(
			array(
				'schema_version' => 1,
				'products'       => array(
					array(
						'name'          => 'Plan',
						'slug'          => 'plan',
						'regular_price' => '10',
						'url'           => $url,
					),
				),
			)
		);
		$assert( empty( $routed['errors'] ) && $route === ( $routed['products'][0]['source_route'] ?? null ), 'product-url-route:' . $url, wp_json_encode( $routed ) );
	}
	$duplicate_forms = Static_Site_Importer_Form_Manifest_Validator::validate_forms_manifest(
		array(
			'forms' => array(
				array(
					'source_path' => 'index.html',
					'selector'    => 'form',
					'controls'    => array(
						array(
							'tag'  => 'input',
							'type' => 'email',
						),
					),
				),
				array(
					'source_path' => 'index.html',
					'selector'    => 'form',
					'controls'    => array(
						array(
							'tag'  => 'input',
							'type' => 'email',
						),
					),
				),
			),
		)
	);
	$assert( ! empty( $duplicate_forms['errors'] ), 'duplicate-form-identities-reject-provider-result-ambiguity' );

	$materializer_calls = 0;
	$stage_calls        = array();
	$staged             = array( 'entities' => array() );
	foreach ( array( 'before_pages', 'after_pages' ) as $stage ) {
		$staged['entities'][ $stage ] = array(
			'required' => true,
			'manifest' => array( 'entities' => array() ),
			'adapter'  => array(
				'provider'              => 'neutral-stage-fixture',
				'entity_collection'     => 'entities',
				'materialization_stage' => $stage,
				'materializer'          => static function ( array $manifest, array $args ) use ( $stage, &$stage_calls ): array {
					$stage_calls[] = $stage;
					return array(
						'status'   => 'completed',
						'counts'   => array(),
						'entities' => array(),
					);
				},
			),
		);
	}
	$before_stage = Static_Site_Importer_Entity_Materializer_Registry::materialize_lifecycle_entities( $staged, array() );
	$assert( array( 'before_pages' ) === $stage_calls && array( 'before_pages' ) === array_keys( $before_stage['reports'] ), 'Deferred providers cannot run before canonical page persistence.' );
	$after_stage = Static_Site_Importer_Entity_Materializer_Registry::materialize_lifecycle_entities( $staged, array( 'materialization_stage' => 'after_pages' ) );
	$assert( array( 'before_pages', 'after_pages' ) === $stage_calls && array( 'after_pages' ) === array_keys( $after_stage['reports'] ), 'The committed stage runs only deferred providers and never replays early providers.' );
	// A listing declared before the catalog still finds its products seeded.
	$order_calls = array();
	$ordered     = array( 'entities' => array() );
	foreach ( array( 'product_listings', 'products', 'forms' ) as $collection ) {
		$ordered['entities'][ $collection ] = array(
			'required' => true,
			'manifest' => array( $collection => array() ),
			'adapter'  => array(
				'provider'          => 'neutral-order-fixture',
				'entity_collection' => $collection,
				'materializer'      => static function () use ( $collection, &$order_calls ): array {
					$order_calls[] = $collection;
					return array(
						'status'   => 'completed',
						'counts'   => array(),
						'entities' => array(),
					);
				},
			),
		);
	}
	Static_Site_Importer_Entity_Materializer_Registry::materialize_lifecycle_entities( $ordered, array() );
	$assert( array( 'products', 'product_listings', 'forms' ) === $order_calls, 'The catalog seeds before the listings and grids that resolve its products.', implode( ',', $order_calls ) );
	$bound_adapter   = array(
		'provider'          => 'test-provider',
		'entity_collection' => 'forms',
		'waiver_arg'        => 'allow_missing_test_provider',
		'materializer'      => static function ( array $manifest ) use ( &$materializer_calls ): array {
			++$materializer_calls;
			return array(
				'status' => 'completed',
				'counts' => array( 'mapped' => count( $manifest['forms'] ?? array() ) ),
				'forms'  => $manifest['forms'] ?? array(),
			);
		},
	);
	$bound_forms     = array(
		'forms' => array(
			array(
				'source_path' => 'about.html',
				'selector'    => 'form.desktop',
				'bindings'    => array( array( 'role' => 'form' ) ),
			),
			array(
				'source_path' => 'contact.html',
				'selector'    => 'form.mobile',
				'bindings'    => array( array( 'role' => 'form' ) ),
			),
		),
	);
	$bound_lifecycle = array(
		'entities' => array(
			'forms' => array(
				'adapter'  => $bound_adapter,
				'manifest' => $bound_forms,
				'required' => false,
			),
		),
	);
	$bound_result    = Static_Site_Importer_Entity_Materializer_Registry::materialize_lifecycle_entities( $bound_lifecycle, array() );
	$assert( 1 === $materializer_calls && 2 === ( $bound_result['reports']['forms']['counts']['mapped'] ?? 0 ), 'bound-entities-materialize-without-opt-in-seeding' );

	// Every declared entity materializes, whether a page binds it, it is required, or neither.
	// A provider failure fails the import only for an entity a page binds or that is required.
	$declared_cases = array(
		'unbound-non-required-declared-entity-materializes' => array( false, array(), 'completed', false ),
		'bound-non-required-declared-entity-materializes'   => array( false, array( array( 'role' => 'form' ) ), 'completed', false ),
		'unbound-required-declared-entity-materializes'     => array( true, array(), 'completed', false ),
		'unbound-non-required-entity-error-is-reported-not-fatal' => array( false, array(), 'error', false ),
		'unbound-non-required-entity-wp-error-is-reported-not-fatal' => array( false, array(), 'wp_error', false ),
		'bound-entity-error-fails-the-import'               => array( false, array( array( 'role' => 'form' ) ), 'error', true ),
		'required-entity-wp-error-fails-the-import'         => array( true, array(), 'wp_error', true ),
	);
	foreach ( $declared_cases as $case_name => list( $case_required, $case_bindings, $case_outcome, $case_fails ) ) {
		$case_calls                   = 0;
		$case_adapter                 = $bound_adapter;
		$case_adapter['materializer'] = static function ( array $manifest ) use ( &$case_calls, $case_outcome ) {
			++$case_calls;
			if ( 'wp_error' === $case_outcome ) {
				return new WP_Error( 'provider_unavailable', 'Provider unavailable.' );
			}
			$count = count( $manifest['forms'] ?? array() );
			return array(
				'status' => $case_outcome,
				'counts' => 'completed' === $case_outcome ? array( 'created' => $count ) : array( 'error' => $count ),
				'forms'  => $manifest['forms'] ?? array(),
			);
		};
		$case_entity = array(
			'source_path' => 'catalog.html',
			'selector'    => 'form.declared',
		);
		if ( array() !== $case_bindings ) {
			$case_entity['bindings'] = $case_bindings;
		}
		$case_result = Static_Site_Importer_Entity_Materializer_Registry::materialize_lifecycle_entities(
			array(
				'entities' => array(
					'forms' => array(
						'adapter'  => $case_adapter,
						'manifest' => array( 'forms' => array( $case_entity ) ),
						'required' => $case_required,
					),
				),
			),
			array()
		);
		$case_status = (string) ( $case_result['reports']['forms']['status'] ?? '' );
		$assert( 1 === $case_calls && $case_fails === ( null !== $case_result['error'] ) && ( 'wp_error' === $case_outcome ? 'error' : $case_outcome ) === $case_status, $case_name );
	}

	$event_materializer_calls = 0;
	$event_adapter            = array(
		'provider'                 => 'test-events',
		'entity_collection'        => 'events',
		'waiver_arg'               => 'allow_missing_test_events',
		'materializer'             => static function ( array $manifest ) use ( &$event_materializer_calls ): array {
			++$event_materializer_calls;
			return array(
				'status' => 'completed',
				'counts' => array( 'mapped' => count( $manifest['events'] ?? array() ) ),
				'events' => $manifest['events'] ?? array(),
			);
		},
		'binding_callback'         => static fn( array $entity, array $result ): string => '<!-- wp:paragraph --><p>' . (string) ( $result['title'] ?? $entity['title'] ?? '' ) . '</p><!-- /wp:paragraph -->',
		'classic_binding_callback' => static fn(): array => array(
			'kind'    => 'shortcode',
			'content' => '[test-event]',
		),
	);
	$event_manifest           = array(
		'events' => array(
			array(
				'title'       => 'Launch',
				'source_path' => 'events.html',
				'selector'    => '.launch',
				'bindings'    => array(
					array(
						'source_path'         => 'events.html',
						'search_block_markup' => '<!-- wp:paragraph --><p>Launch</p><!-- /wp:paragraph -->',
						'occurrence'          => 1,
						'role'                => 'event',
					),
				),
			),
			array(
				'title'       => 'Closing',
				'source_path' => 'events.html',
				'selector'    => '.closing',
				'bindings'    => array(
					array(
						'source_path'         => 'events.html',
						'search_block_markup' => '<!-- wp:paragraph --><p>Closing</p><!-- /wp:paragraph -->',
						'occurrence'          => 1,
						'role'                => 'event',
					),
				),
			),
		),
	);
	$event_lifecycle          = array(
		'entities' => array(
			'events' => array(
				'adapter'  => $event_adapter,
				'manifest' => $event_manifest,
				'required' => false,
			),
		),
	);
	$event_result             = Static_Site_Importer_Entity_Materializer_Registry::materialize_lifecycle_entities( $event_lifecycle, array() );
	$assert( 1 === $event_materializer_calls && 2 === ( $event_result['reports']['events']['counts']['mapped'] ?? 0 ), 'adapter-declared-generic-collection-materializes-bound-entities' );
	$assert( Static_Site_Importer_Entity_Materializer_Registry::page_ready_requires_final_hydration( $event_lifecycle, array() ), 'adapter-declared-generic-collection-requires-final-hydration-for-bindings' );
	$event_block_bindings = Static_Site_Importer_Entity_Materializer_Registry::block_bindings( $event_lifecycle, $event_result['reports'] );
	$assert( ! is_wp_error( $event_block_bindings ) && 2 === count( $event_block_bindings ) && '<!-- wp:paragraph --><p>Launch</p><!-- /wp:paragraph -->' === ( $event_block_bindings[0]['replacement_block_markup'] ?? '' ), 'adapter-declared-generic-collection-resolves-block-binding-results' );
	$event_classic_bindings = Static_Site_Importer_Entity_Materializer_Registry::classic_bindings( $event_lifecycle, $event_result['reports'] );
	$assert( ! is_wp_error( $event_classic_bindings ) && 2 === count( $event_classic_bindings ) && '[test-event]' === ( $event_classic_bindings[0]['render']['content'] ?? '' ), 'adapter-declared-generic-collection-resolves-classic-binding-results' );

	$form_adapter               = Static_Site_Importer_Entity_Materializer_Registry::form_adapter();
	$missing_provider_lifecycle = array(
		'dependencies' => array(
			'forms' => array(
				'adapter'  => $form_adapter,
				'required' => false,
			),
		),
		'entities'     => array(
			'forms' => array(
				'adapter'  => $form_adapter,
				'manifest' => $bound_forms,
				'required' => false,
			),
		),
	);
	$missing_provider           = Static_Site_Importer_Dependency_Manager::materialize_lifecycle_dependencies( $missing_provider_lifecycle, array( 'materialize_dependencies' => false ) );
	$assert( is_wp_error( $missing_provider ) && 'static_site_importer_required_runtime_dependency_missing' === $missing_provider->get_error_code(), 'bound-entity-missing-provider-rejects-admission' );

	$manifest_id          = str_repeat( 'a', 64 );
	$manifest_entity      = array(
		'source_path'        => 'contact.html',
		'selector'           => 'form.contact',
		'controls'           => array(
			array(
				'tag'  => 'input',
				'type' => 'email',
				'name' => 'email',
			),
		),
		'bindings'           => array(
			array(
				'schema'              => 'generic/block-binding/v1',
				'source_path'         => 'contact.html',
				'search_block_markup' => '<!-- wp:paragraph --><p>Contact</p><!-- /wp:paragraph -->',
				'occurrence'          => 1,
				'role'                => 'form',
			),
		),
		'layout_graph'       => array( 'hash' => 'layout-graph-sha256' ),
		'presentation_graph' => array( 'hash' => 'presentation-graph-sha256' ),
	);
	$manifest_lifecycle   = array(
		'entities' => array(
			$manifest_id => array(
				'adapter'     => array(
					'capability'        => 'test',
					'entity_collection' => 'forms',
					'validator'         => static function ( array $manifest ): array {
						$forms = $manifest['forms'] ?? array();
						$valid = is_array( $forms ) && 2 === count( $forms );
						foreach ( $forms as $form ) {
							$valid = $valid && is_array( $form ) && 'contact.html' === ( $form['source_path'] ?? '' ) && ! empty( $form['selector'] ) && ! empty( $form['bindings'] ) && ! empty( $form['controls'] ) && isset( $form['layout_graph']['hash'], $form['presentation_graph']['hash'] );
						}
						return array(
							'forms'  => $forms,
							'errors' => $valid ? array() : array( array( 'message' => 'expanded forms are incomplete' ) ),
						);
					},
				),
				'manifest'    => array( 'forms' => array() ),
				'declaration' => array(),
			),
		),
	);
	$manifest_declaration = array(
		'reconciliation_identity' => $manifest_id,
		'kind'                    => 'entity_collection',
		'type'                    => 'forms',
		'payload'                 => array(
			'schema'        => 'blocks-engine/runtime-entity-manifest/v1',
			'entity_schema' => 'generic/forms/v1',
			'entities'      => array( array( 'content_hash' => str_repeat( 'b', 64 ) ) ),
		),
	);
	$manifest_lifecycle['entities'][ $manifest_id ]['declaration'] = $manifest_declaration;
	$manifest_resolved  = array(
		'runtime_declarations'      => array( $manifest_declaration ),
		'runtime_entity_resolution' => array(
			array(
				'reconciliation_identity' => $manifest_id,
				'kind'                    => 'entity_collection',
				'type'                    => 'forms',
				'entity_schema'           => 'generic/forms/v1',
				'entities'                => array( $manifest_entity, array_merge( $manifest_entity, array( 'selector' => 'form.newsletter' ) ) ),
			),
		),
	);
	$expanded_lifecycle = Static_Site_Importer_Entity_Materializer_Registry::with_resolved_binding_manifests( $manifest_lifecycle, $manifest_resolved );
	$expanded_forms     = $expanded_lifecycle['entities'][ $manifest_id ]['manifest']['forms'] ?? array();
	$assert( ! is_wp_error( $expanded_lifecycle ) && 2 === count( $expanded_forms ) && 'contact.html' === ( $expanded_forms[0]['source_path'] ?? '' ) && 1 === count( $expanded_forms[0]['bindings'] ?? array() ) && 'email' === ( $expanded_forms[0]['controls'][0]['name'] ?? '' ) && 'layout-graph-sha256' === ( $expanded_forms[0]['layout_graph']['hash'] ?? '' ) && 'presentation-graph-sha256' === ( $expanded_forms[0]['presentation_graph']['hash'] ?? '' ), 'resolver-expanded-manifest-retains-all-entity-source-binding-control-and-graph-data' );
	$missing_resolution                              = $manifest_resolved;
	$missing_resolution['runtime_entity_resolution'] = array();
	$assert( is_wp_error( Static_Site_Importer_Entity_Materializer_Registry::with_resolved_binding_manifests( $manifest_lifecycle, $missing_resolution ) ), 'resolver-expanded-manifest-rejects-missing-entity-resolution' );
	$duplicate_resolution                                = $manifest_resolved;
	$duplicate_resolution['runtime_entity_resolution'][] = $duplicate_resolution['runtime_entity_resolution'][0];
	$assert( is_wp_error( Static_Site_Importer_Entity_Materializer_Registry::with_resolved_binding_manifests( $manifest_lifecycle, $duplicate_resolution ) ), 'resolver-expanded-manifest-rejects-duplicate-entity-resolution' );
	$mismatched_resolution = $manifest_resolved;
	$mismatched_resolution['runtime_entity_resolution'][0]['entity_schema'] = 'generic/products/v1';
	$assert( is_wp_error( Static_Site_Importer_Entity_Materializer_Registry::with_resolved_binding_manifests( $manifest_lifecycle, $mismatched_resolution ) ), 'resolver-expanded-manifest-rejects-mismatched-entity-schema' );
	$incomplete_entity_resolution = $manifest_resolved;
	$incomplete_entity_resolution['runtime_entity_resolution'][0]['entities'][1]['controls'] = array();
	$assert( is_wp_error( Static_Site_Importer_Entity_Materializer_Registry::with_resolved_binding_manifests( $manifest_lifecycle, $incomplete_entity_resolution ) ), 'resolver-expanded-manifest-rejects-incomplete-expanded-entity-data' );
	// Equal inline entities (a header's desktop and mobile cart links) keep their own resolved bindings.
	$cart_id      = str_repeat( 'c', 64 );
	$cart_binding = static fn( int $occurrence, string $href ): array => array(
		'schema'              => 'generic/block-binding/v1',
		'role'                => 'commerce_cart_link',
		'source_path'         => 'wordpress-site-plan/shared/header#header',
		'search_block_markup' => '<!-- wp:paragraph --><p><a href="' . $href . '">Cart</a></p><!-- /wp:paragraph -->',
		'occurrence'          => $occurrence,
	);
	$cart_entity  = static fn( int $occurrence, string $href ): array => array(
		'source_path' => 'wordpress-site-plan/shared/header#header',
		'selector'    => 'header li.cart > a',
		'bindings'    => array( $cart_binding( $occurrence, $href ) ),
	);
	$cart_lifecycle = array(
		'entities' => array(
			$cart_id => array(
				'adapter'     => array( 'entity_collection' => 'cart_links' ),
				'manifest'    => array( 'cart_links' => array( $cart_entity( 1, '{{token}}' ), $cart_entity( 2, '{{token}}' ) ) ),
				'declaration' => array(),
			),
		),
	);
	$cart_resolved  = array(
		'runtime_declarations' => array(
			array(
				'reconciliation_identity' => $cart_id,
				'kind'                    => 'entity_collection',
				'type'                    => 'cart_links',
				'payload'                 => array( 'entities' => array( $cart_entity( 1, '/cart/' ), $cart_entity( 2, '/cart/' ) ) ),
			),
		),
	);
	$cart_expanded  = Static_Site_Importer_Entity_Materializer_Registry::with_resolved_binding_manifests( $cart_lifecycle, $cart_resolved );
	$cart_rows      = is_wp_error( $cart_expanded ) ? array() : $cart_expanded['entities'][ $cart_id ]['manifest']['cart_links'];
	$assert( array( 1, 2 ) === array_map( static fn( array $row ): int => $row['bindings'][0]['occurrence'], $cart_rows ) && str_contains( $cart_rows[0]['bindings'][0]['search_block_markup'], '/cart/' ), 'resolved-equal-inline-entities-keep-their-own-bindings' );
	// --- Entity validators report per row, so the lifecycle keeps the valid rows -
	$mixed_id         = str_repeat( 'c', 64 );
	$mappable_control = array(
		'tag'   => 'input',
		'type'  => 'email',
		'name'  => 'email',
		'label' => 'Email',
	);
	$submit_control   = array(
		'tag'   => 'button',
		'type'  => 'submit',
		'label' => 'Send',
	);
	// Explicit contact intent keeps these malformed controls on the validation path;
	// unknown forms without contact evidence belong to the preserved runtime route.
	$mixed_entity     = static fn( string $selector, array $controls ): array => array(
		'form_intent' => 'contact',
		'source_path' => 'contact.html',
		'selector'    => $selector,
		'controls'    => $controls,
	);
	$mixed_plan       = array(
		'runtime_declarations' => array(
			array(
				'kind'                    => 'entity_collection',
				'type'                    => 'forms',
				'source_path'             => 'contact.html',
				'reconciliation_identity' => $mixed_id,
				'payload'                 => array(
					'schema'   => 'generic/forms/v1',
					'entities' => array(
						$mixed_entity( 'form.contact', array( $mappable_control, $submit_control ) ),
						$mixed_entity( 'form.search', array( $submit_control ) ),
						$mixed_entity( 'form.newsletter', array( $mappable_control, $submit_control ) ),
					),
				),
			),
		),
	);
	$mixed_lifecycle  = Static_Site_Importer_Entity_Materializer_Registry::plan_runtime_lifecycle( $mixed_plan, array() );
	$mixed_forms      = is_wp_error( $mixed_lifecycle ) ? array() : ( $mixed_lifecycle['entities'][ $mixed_id ]['manifest']['forms'] ?? array() );
	$mixed_diagnostic = is_wp_error( $mixed_lifecycle ) ? array() : ( array_values( array_filter( $mixed_lifecycle['diagnostics'] ?? array(), static fn( $diagnostic ): bool => is_array( $diagnostic ) && 'runtime_entity_rows_rejected' === ( $diagnostic['code'] ?? '' ) ) )[0] ?? array() );
	$assert( ! is_wp_error( $mixed_lifecycle ) && 2 === count( $mixed_forms ) && array( 'form.contact', 'form.newsletter' ) === array_column( $mixed_forms, 'selector' ), 'partially-valid-entity-declaration-materializes-every-valid-row', (string) wp_json_encode( is_wp_error( $mixed_lifecycle ) ? $mixed_lifecycle->get_error_data() : $mixed_forms ) );
	$assert( 'warning' === ( $mixed_diagnostic['severity'] ?? '' ) && $mixed_id === ( $mixed_diagnostic['declaration_id'] ?? '' ) && 3 === ( $mixed_diagnostic['declared_count'] ?? 0 ) && 2 === ( $mixed_diagnostic['accepted_count'] ?? 0 ) && 1 === ( $mixed_diagnostic['rejected_count'] ?? 0 ) && '$.forms[1].controls' === ( $mixed_diagnostic['errors'][0]['path'] ?? '' ), 'partially-valid-entity-declaration-reports-every-rejected-row', (string) wp_json_encode( $mixed_diagnostic ) );
	$unmappable_plan = $mixed_plan;
	foreach ( $unmappable_plan['runtime_declarations'][0]['payload']['entities'] as $unmappable_index => $unused_entity ) {
		$unmappable_plan['runtime_declarations'][0]['payload']['entities'][ $unmappable_index ]['controls'] = array( $submit_control );
	}
	unset( $unused_entity );
	$unmappable_lifecycle = Static_Site_Importer_Entity_Materializer_Registry::plan_runtime_lifecycle( $unmappable_plan, array() );
	$unmappable_codes     = is_wp_error( $unmappable_lifecycle ) ? array() : array_column( $unmappable_lifecycle['diagnostics'] ?? array(), 'code' );
	$assert( ! is_wp_error( $unmappable_lifecycle ) && ! isset( $unmappable_lifecycle['entities'][ $mixed_id ] ) && array( 'runtime_declaration_rejected' ) === $unmappable_codes, 'forms-declaration-without-one-valid-row-is-skipped-with-a-finding' );

	// --- Manifest-schema declarations carry content-hash refs, not entity bodies.
	// Their rows are validated once resolved, not as empty ref rows here.
	$ref_id        = str_repeat( 'd', 64 );
	$ref_plan      = array(
		'runtime_declarations' => array(
			array(
				'kind'                    => 'entity_collection',
				'type'                    => 'forms',
				'reconciliation_identity' => $ref_id,
				'payload'                 => array(
					'schema'        => 'blocks-engine/runtime-entity-manifest/v1',
					'entity_schema' => 'generic/forms/v1',
					'entities'      => array( array( 'content_hash' => str_repeat( 'e', 64 ) ) ),
				),
			),
		),
	);
	$ref_lifecycle = Static_Site_Importer_Entity_Materializer_Registry::plan_runtime_lifecycle( $ref_plan, array() );
	$assert( ! is_wp_error( $ref_lifecycle ) && isset( $ref_lifecycle['entities'][ $ref_id ] ), 'manifest-ref-declaration-defers-validation-to-resolution', (string) wp_json_encode( is_wp_error( $ref_lifecycle ) ? $ref_lifecycle->get_error_data() : $ref_lifecycle ) );
	$ref_resolved = array(
		'runtime_declarations'      => $ref_plan['runtime_declarations'],
		'runtime_entity_resolution' => array(
			array(
				'reconciliation_identity' => $ref_id,
				'kind'                    => 'entity_collection',
				'type'                    => 'forms',
				'entity_schema'           => 'generic/forms/v1',
				'entities'                => array( $mixed_entity( 'form.subscribe', array( $mappable_control, $submit_control ) ) ),
			),
		),
	);
	$ref_expanded = is_wp_error( $ref_lifecycle ) ? $ref_lifecycle : Static_Site_Importer_Entity_Materializer_Registry::with_resolved_binding_manifests( $ref_lifecycle, $ref_resolved );
	$assert( ! is_wp_error( $ref_expanded ) && array( 'form.subscribe' ) === array_column( $ref_expanded['entities'][ $ref_id ]['manifest']['forms'] ?? array(), 'selector' ), 'manifest-ref-declaration-validates-resolved-entities' );
	$ref_unmappable = $ref_resolved;
	$ref_unmappable['runtime_entity_resolution'][0]['entities'][0]['controls'] = array( $submit_control );
	$ref_degraded = is_wp_error( $ref_lifecycle ) ? $ref_lifecycle : Static_Site_Importer_Entity_Materializer_Registry::with_resolved_binding_manifests( $ref_lifecycle, $ref_unmappable );
	$assert( ! is_wp_error( $ref_degraded ) && ! isset( $ref_degraded['entities'][ $ref_id ] ) && ! isset( $ref_degraded['dependencies'][ $ref_id ] ), 'manifest-ref-declaration-drops-a-declaration-with-no-valid-resolved-form', (string) wp_json_encode( is_wp_error( $ref_degraded ) ? $ref_degraded->get_error_data() : null ) );
	$ref_degraded_codes = is_wp_error( $ref_degraded ) ? array() : array_column( $ref_degraded['diagnostics'] ?? array(), 'code' );
	$assert( array( 'runtime_declaration_rejected' ) === $ref_degraded_codes, 'manifest-ref-declaration-reports-the-dropped-declaration-once', (string) wp_json_encode( $ref_degraded_codes ) );
	$ref_partial                                                   = $ref_resolved;
	$ref_partial['runtime_entity_resolution'][0]['entities']       = array( $mixed_entity( 'form.subscribe', array( $mappable_control, $submit_control ) ), $mixed_entity( 'form.search', array( $submit_control ) ) );
	$ref_partial_expanded                                          = is_wp_error( $ref_lifecycle ) ? $ref_lifecycle : Static_Site_Importer_Entity_Materializer_Registry::with_resolved_binding_manifests( $ref_lifecycle, $ref_partial );
	$assert( ! is_wp_error( $ref_partial_expanded ) && array( 'form.subscribe' ) === array_column( $ref_partial_expanded['entities'][ $ref_id ]['manifest']['forms'] ?? array(), 'selector' ) && array( 'runtime_entity_rows_rejected' ) === array_column( $ref_partial_expanded['diagnostics'] ?? array(), 'code' ), 'manifest-ref-declaration-keeps-the-valid-resolved-forms' );
	$ref_manifest_level = $ref_resolved;
	$ref_manifest_level['runtime_entity_resolution'][0]['entities'] = 'not-a-list';
	$assert( ! is_wp_error( $ref_lifecycle ) && is_wp_error( Static_Site_Importer_Entity_Materializer_Registry::with_resolved_binding_manifests( $ref_lifecycle, $ref_manifest_level ) ), 'manifest-ref-declaration-still-rejects-a-malformed-resolution' );

	$legacy_lifecycle = array( 'entities' => array( 'legacy' => array( 'manifest' => array( 'forms' => array( $manifest_entity ) ) ) ) );
	$assert( $legacy_lifecycle === Static_Site_Importer_Entity_Materializer_Registry::with_resolved_binding_manifests( $legacy_lifecycle, array( 'runtime_declarations' => array() ) ), 'direct-payload-entity-lifecycle-remains-unchanged-without-manifests' );

	$redirect_failure = Static_Site_Importer_Entity_Materializer_Registry::failure_diagnostics(
		'redirects',
		array( 'provider' => 'redirection' ),
		array(),
		array( 'status' => 'failed', 'code' => 'static_site_importer_redirect_materialization_failed', 'error' => 'The native write response did not identify its committed rule.' )
	);
	$assert( str_contains( $redirect_failure[0]['message'] ?? '', 'The native write response did not identify its committed rule.' ), 'redirect-exception-reaches-failure-diagnostics' );

	if ( $failures ) {
		fwrite( STDERR, implode( "\n", $failures ) . "\n" );
		exit( 1 );
	}

	echo 'OK: entity materializer registry smoke passed (' . $assertions . " assertions)\n";
}
