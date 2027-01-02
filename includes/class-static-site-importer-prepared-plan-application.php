<?php
/**
 * Applies a prepared canonical plan with its source-import runtime declarations.
 *
 * @package StaticSiteImporter
 */

use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\AssetReferenceCanonicalizer;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlanResolver;

require_once __DIR__ . '/class-static-site-importer-entity-compensation.php';
require_once __DIR__ . '/class-static-site-importer-runtime-entity-binding-validation.php';
require_once __DIR__ . '/class-static-site-importer-receipt-projection.php';
require_once __DIR__ . '/class-static-site-importer-route-slug-reservation.php';
require_once __DIR__ . '/class-static-site-importer-materialize-timings.php';

final class Static_Site_Importer_Prepared_Plan_Application {
	/**
	 * Materialize runtime dependencies, entities, and the prepared plan as one transaction.
	 *
	 * Entity providers (product photos, event images) create attachments before
	 * pages materialize. The planned route slugs stay reserved for the whole
	 * transaction so no attachment takes a page's source route.
	 *
	 * @return array<string,mixed>|WP_Error
	 */
	public static function materialize( array $prepared, array $lifecycle, $companion_payload, array $gutenberg_gaps, array $theme_materialization ) {
		return Static_Site_Importer_Route_Slug_Reservation::during(
			is_array( $prepared['resolved']['pages'] ?? null ) ? $prepared['resolved']['pages'] : array(),
			static fn() => self::materialize_reserved( $prepared, $lifecycle, $companion_payload, $gutenberg_gaps, $theme_materialization )
		);
	}

	/** @return array<string,mixed>|WP_Error */
	private static function materialize_reserved( array $prepared, array $lifecycle, $companion_payload, array $gutenberg_gaps, array $theme_materialization ) {
		Static_Site_Importer_Materialize_Timings::enter( 'materialize.theme_runtime' );
		$args      = is_array( $prepared['args'] ?? null ) ? $prepared['args'] : array();
		$lifecycle = Static_Site_Importer_Entity_Materializer_Registry::with_resolved_binding_manifests( $lifecycle, is_array( $prepared['resolved'] ?? null ) ? $prepared['resolved'] : array() );
		if ( is_wp_error( $lifecycle ) ) {
			return $lifecycle;
		}
		$lifecycle = Static_Site_Importer_Entity_Materializer_Registry::filter( 'adopt_provider_regions', $lifecycle, is_array( $prepared['resolved'] ?? null ) ? $prepared['resolved'] : array(), $prepared['plan']['quality']['fallbacks'] ?? array() );
		$classic   = Static_Site_Importer_Theme_Materialization_Strategy::CLASSIC === ( $args['theme_materialization'] ?? null );
		$preflight = $classic ? Static_Site_Importer_Runtime_Entity_Binding_Validation::preflight_classic_runtime_entity_bindings( $prepared['args']['classic_theme_projection'], $lifecycle, $args ) : Static_Site_Importer_Runtime_Entity_Binding_Validation::preflight_runtime_entity_binding_anchors( $prepared['resolved'] ?? array(), $lifecycle, $args );
		if ( is_wp_error( $preflight ) ) {
			return $preflight;
		}
		if ( is_array( $preflight ) ) {
			$lifecycle                = $preflight['lifecycle'];
			$lifecycle['diagnostics'] = array_merge( $lifecycle['diagnostics'] ?? array(), $preflight['diagnostics'] );
		}
		$page_ready = ! empty( $args['page_ready_checkpoint'] );
		if ( $page_ready && Static_Site_Importer_Entity_Materializer_Registry::page_ready_requires_final_hydration( $lifecycle, $args ) ) {
			return new WP_Error(
				'static_site_importer_page_ready_runtime_bindings_deferred',
				'Page-ready materialization requires runtime entity bindings and must wait for complete-snapshot hydration.',
				array(
					'status'                => 'deferred',
					'materialization_scope' => 'page_ready',
				)
			);
		}
		// Keep the established companion/dependency transaction ordering. A companion
		// failure must occur before any runtime dependency can require compensation.
		$runtime_payload = self::with_runtime_companion_configuration( $companion_payload, $lifecycle, $args );
		// Routing, including each route's captured source document title, is a
		// runtime dependency even when the import declares no blocks.
		$serves_routes = ! empty( $prepared['plan']['date_archives'] ) || ! empty( $args['native_site_identity_evidence']['route_titles'] );
		foreach ( $prepared['plan']['taxonomy_entities'] ?? array() as $entity ) {
			$serves_routes = $serves_routes || ! empty( $entity['archive']['source_route'] );
		}
		foreach ( $prepared['resolved']['pages'] ?? array() as $page ) {
			$imported      = ! empty( $page['source_path'] ) && empty( $page['skip_materialization'] );
			$serves_routes = $serves_routes || ( $imported && ( 'post' === ( $page['post_type'] ?? '' ) || ! empty( $page['serve_source_route'] ) || '' !== Static_Site_Importer_Route_Document_Metadata::title_from_page( $page ) ) );
		}
		if ( $serves_routes ) {
			$runtime_payload                       = is_array( $runtime_payload ) ? $runtime_payload : self::runtime_payload( (string) $prepared['theme']['slug'], (string) $prepared['theme']['name'], $args );
			$runtime_payload['post_source_routes'] = true;
		}
		$theme_owned = Static_Site_Importer_Import_Destination::GENERATED_THEME === ( $prepared['destination']['mode'] ?? Static_Site_Importer_Import_Destination::GENERATED_THEME );
		require_once __DIR__ . '/class-static-site-importer-generated-runtime-package.php';
		if ( $theme_owned ) {
			$runtime_payload = is_array( $runtime_payload ) ? $runtime_payload : self::runtime_payload( (string) $prepared['theme']['slug'], (string) $prepared['theme']['name'], $args );
			if ( ! $classic ) {
				$runtime_payload = Static_Site_Importer_Generated_Runtime_Package::with_html_section_editor( $runtime_payload, $prepared['resolved'] ?? array() );
			}
			$runtime_payload = self::resolve_companion_asset_references( $runtime_payload, $prepared['plan'], $prepared['resolved'] );
			// Ship only the runtime features the payload and its providers declare,
			// and the generated blocks the site's documents reference. A prior
			// composition's own runtime files are not evidence of use.
			$site_documents           = is_array( $prepared['resolved'] ?? null ) ? $prepared['resolved'] : array();
			$site_documents['writes'] = array_values( array_filter( is_array( $site_documents['writes'] ?? null ) ? $site_documents['writes'] : array(), static fn( $write ): bool => ! is_array( $write ) || ! str_starts_with( (string) ( $write['target_path'] ?? '' ), Static_Site_Importer_Generated_Runtime_Package::DIRECTORY . '/' ) ) );
			$runtime_scope            = array( $site_documents, $prepared['args']['classic_theme_projection'] ?? array() );
			$unscoped_runtime_payload = $runtime_payload;
			$runtime_payload          = Static_Site_Importer_Generated_Runtime_Package::scoped_payload( $runtime_payload, $runtime_scope, $lifecycle );

			$package = Static_Site_Importer_Generated_Runtime_Package::theme( $runtime_payload, (string) $prepared['theme']['slug'] );
			if ( is_wp_error( $package ) ) {
				return $package;
			}
			$collision = Static_Site_Importer_Generated_Runtime_Package::preflight_blocks( $package, $prepared['theme_dir'] );
			if ( is_wp_error( $collision ) ) {
				return $collision;
			}
			try {
				$prepared['base_resolved'] = Static_Site_Importer_Generated_Runtime_Package::with_writes( $prepared['base_resolved'], $package );
			} catch ( InvalidArgumentException $error ) {
				// ssi-error-class: integrity
				return new WP_Error( $error->getMessage(), 'Source writes collide with the generated runtime package.' );
			}
			$prepared['prepared_resolved_projection_hash'] = Static_Site_Importer_Site_Plan_Preparation::prepared_resolved_projection_hash( $prepared['base_resolved'] );
			$prepared['args']['theme_runtime_payload']     = $runtime_payload;
			// Bootstrap overlays cached before owner composition must be rebuilt
			// from the new bootstrap, or a later overlay could drop its loader.
			foreach ( array( 'font_overlay', 'internal_link_overlay' ) as $overlay ) {
				unset( $prepared[ $overlay ] );
			}
			Static_Site_Importer_Materialize_Timings::enter( 'materialize.destination_check' );
			$prepared = Static_Site_Importer_Site_Plan_Preparation::refresh_prepared_destination( $prepared );
			if ( 'prepared' !== ( $prepared['status'] ?? '' ) ) {
				$rejection = $prepared['receipt'] ?? array();
				$error     = $rejection['errors'][0] ?? array();
				// ssi-error-class: propagated
				return new WP_Error( (string) ( $error['code'] ?? 'static_site_importer_theme_runtime_preflight_failed' ), (string) ( $error['message'] ?? 'Theme runtime destination preflight failed.' ), $rejection );
			}
			$companion = array(
				'status'           => 'theme_owned',
				'owner'            => 'theme',
				'owner_slug'       => $package['owner_slug'],
				'block_names'      => $package['block_names'],
				'runtime_scripts'  => $package['runtime_scripts'],
				'shipped_files'    => Static_Site_Importer_Generated_Runtime_Package::shipped_files( $package ),
				'runtime_features' => Static_Site_Importer_Generated_Runtime_Package::used_features( $runtime_payload ),
			);
		} else {
			require_once __DIR__ . '/class-static-site-importer-existing-theme-runtime.php';
			// Plugin-owned and host-theme runtimes follow the same declaration rule.
			$runtime_payload = is_array( $runtime_payload ) ? Static_Site_Importer_Generated_Runtime_Package::with_declared_features( $runtime_payload, $lifecycle ) : null;
			$host            = Static_Site_Importer_Existing_Theme_Runtime::host();
			if ( ! $classic && ! $host ) {
				$editor_payload = $runtime_payload ?? self::runtime_payload( (string) $prepared['theme']['slug'], (string) $prepared['theme']['name'], $args );
				$editor_payload = Static_Site_Importer_Generated_Runtime_Package::with_html_section_editor( $editor_payload, $prepared['resolved'] ?? array() );
				if ( in_array( 'html_section_editor', $editor_payload['runtime_features'] ?? array(), true ) ) {
					$runtime_payload = $editor_payload;
				}
			}
			if ( is_array( $runtime_payload ) && $host ) {
				$projection = Static_Site_Importer_Existing_Theme_Runtime::project( $runtime_payload );
				if ( is_wp_error( $projection ) ) {
					return $projection;
				}
				$prepared['args']['existing_theme_runtime_payload'] = $runtime_payload;
				$prepared['args']['theme_runtime_payload']          = $runtime_payload;
			}
			$companion = isset( $prepared['args']['existing_theme_runtime_payload'] ) ? array( 'status' => 'host_runtime' ) : self::materialize_companion_dependency( $runtime_payload, $prepared );
		}
		if ( is_wp_error( $companion ) ) {
			return $companion;
		}
		Static_Site_Importer_Materialize_Timings::enter( 'materialize.dependencies' );
		$dependencies = $page_ready ? array() : Static_Site_Importer_Dependency_Manager::materialize_lifecycle_dependencies( $lifecycle, $args );
		if ( is_wp_error( $dependencies ) ) {
			return $dependencies;
		}
		Static_Site_Importer_Materialize_Timings::enter( 'materialize.provider_entities' );
		$entity_args = $args;
		if ( ! $page_ready ) {
			$entity_args['whole_page_documents']    = Static_Site_Importer_Whole_Page_Handoff::documents( $prepared['resolved']['pages'] ?? array() );
			$entity_args['resolved_entity_images']  = self::resolve_product_image_references( $lifecycle, $prepared );
			$entity_args['resolved_product_images'] = $entity_args['resolved_entity_images'];
			$entity_args['theme_palette']           = self::planned_palette( $prepared['resolved']['writes'] ?? array() );
		}
		$entity_result                                   = $page_ready ? array(
			'reports' => array(),
			'error'   => null,
		) : Static_Site_Importer_Entity_Materializer_Registry::materialize_lifecycle_entities( $lifecycle, $entity_args );
		$entities                                        = $entity_result['reports'];
		$prepared['args']['materialized_entity_reports'] = $entities;
		if ( null !== $entity_result['error'] ) {
			return self::lifecycle_failure( $entity_result['error'], $lifecycle, $dependencies, $entities, 'entity_materialization' );
		}
		Static_Site_Importer_Materialize_Timings::enter( 'materialize.entity_bindings' );
		if ( ! $page_ready ) {
			$bind = Static_Site_Importer_Entity_Materializer_Registry::operation( 'bind_provider_fallbacks' );
			if ( null !== $bind ) {
				$classic_projection = $classic ? $args['classic_theme_projection'] : null;
				$bound              = $bind( $lifecycle, $entities, $prepared['plan']['quality']['fallbacks'] ?? array(), $prepared['resolved'], $classic_projection );
				// Catalog fallback recovery can add anchors after product IDs are known.
				// Check those too, before producing or applying any replacement markup.
				$recovered = null !== $classic_projection
					? Static_Site_Importer_Runtime_Entity_Binding_Validation::preflight_classic_runtime_entity_bindings( $classic_projection, $bound, $args, $lifecycle['entities'] )
					: Static_Site_Importer_Runtime_Entity_Binding_Validation::preflight_runtime_entity_binding_anchors( $prepared['resolved'], $bound, $args );
				if ( is_wp_error( $recovered ) ) {
					return self::lifecycle_failure(
						array(
							'code'    => $recovered->get_error_code(),
							'message' => $recovered->get_error_message(),
						),
						$lifecycle,
						$dependencies,
						$entities,
						'runtime_entity_bindings'
					);
				}
				$lifecycle = $bound;
				if ( is_array( $recovered ) ) {
					$lifecycle                = $recovered['lifecycle'];
					$lifecycle['diagnostics'] = array_merge( $lifecycle['diagnostics'] ?? array(), $recovered['diagnostics'] );
				}
			}
		}
		$bindings = $page_ready || $classic ? array() : Static_Site_Importer_Entity_Materializer_Registry::block_bindings( $lifecycle, $entities, Static_Site_Importer_Site_Plan_Preparation::runtime_binding_documents( $prepared['resolved'] ?? array() ) );
		if ( is_wp_error( $bindings ) ) {
			return self::lifecycle_failure(
				array(
					'code'    => $bindings->get_error_code(),
					'message' => $bindings->get_error_message(),
				),
				$lifecycle,
				$dependencies,
				$entities,
				'runtime_entity_bindings'
			);
		}
		$prepared['args']['runtime_entity_bindings'] = self::resolve_binding_asset_references( $bindings, $prepared['plan'] ?? array(), $prepared['resolved'] ?? array() );
		// Provider callbacks can emit a declared block that no earlier document or
		// manifest references. Scope again with the actual replacement fragments.
		if ( $theme_owned && $bindings ) {
			$runtime_scope[] = $bindings;
			$updated_payload = Static_Site_Importer_Generated_Runtime_Package::scoped_payload( $unscoped_runtime_payload, $runtime_scope, $lifecycle );
			if ( ( $updated_payload['blocks'] ?? array() ) !== ( $runtime_payload['blocks'] ?? array() ) ) {
				$updated_package = Static_Site_Importer_Generated_Runtime_Package::theme( $updated_payload, (string) $prepared['theme']['slug'] );
				$package_error   = is_wp_error( $updated_package ) ? $updated_package : Static_Site_Importer_Generated_Runtime_Package::preflight_blocks( $updated_package, $prepared['theme_dir'] );
				if ( is_wp_error( $package_error ) ) {
					return self::lifecycle_failure( array(
						'code'    => $package_error->get_error_code(),
						'message' => $package_error->get_error_message(),
					), $lifecycle, $dependencies, $entities, 'runtime_entity_bindings' );
				}
				$prepared['base_resolved']['writes'] = array_values( array_filter( $prepared['base_resolved']['writes'], static fn( array $write ): bool => ! isset( $package['files'][ $write['target_path'] ] ) ) );
				try {
					$prepared['base_resolved'] = Static_Site_Importer_Generated_Runtime_Package::with_writes( $prepared['base_resolved'], $updated_package );
				} catch ( InvalidArgumentException $error ) {
					// ssi-error-class: propagated
					return self::lifecycle_failure( array(
						'code'    => $error->getMessage(),
						'message' => 'Source writes collide with the generated runtime package.',
					), $lifecycle, $dependencies, $entities, 'runtime_entity_bindings' );
				}
				$package                                       = $updated_package;
				$runtime_payload                               = $updated_payload;
				$prepared['args']['theme_runtime_payload']     = $runtime_payload;
				$prepared['prepared_resolved_projection_hash'] = Static_Site_Importer_Site_Plan_Preparation::prepared_resolved_projection_hash( $prepared['base_resolved'] );
				$companion['block_names']                      = $package['block_names'];
				$companion['shipped_files']                    = Static_Site_Importer_Generated_Runtime_Package::shipped_files( $package );
			}
		}
		if ( $classic ) {
			$classic_bindings = Static_Site_Importer_Entity_Materializer_Registry::classic_bindings( $lifecycle, $entities );
			if ( is_wp_error( $classic_bindings ) ) {
				return self::lifecycle_failure(
					array(
						'code'    => $classic_bindings->get_error_code(),
						'message' => $classic_bindings->get_error_message(),
					),
					$lifecycle,
					$dependencies,
					$entities,
					'classic_runtime_entity_bindings'
				);
			}
			$projection = Static_Site_Importer_Classic_Theme_Projection::apply_runtime_bindings( $prepared['args']['classic_theme_projection'], $classic_bindings );
			if ( is_wp_error( $projection ) ) {
				return self::lifecycle_failure(
					array(
						'code'    => $projection->get_error_code(),
						'message' => $projection->get_error_message(),
					),
					$lifecycle,
					$dependencies,
					$entities,
					'classic_runtime_projection'
				);
			}
			$prepared['args']['classic_theme_projection'] = $projection;
			$prepared['base_resolved']                    = Static_Site_Importer_Classic_Theme_Projection::with_projection_writes( $prepared['base_resolved'], $projection, (string) $prepared['theme']['uri'], (string) ( ( $prepared['theme']['name'] ?? '' ) !== '' ? $prepared['theme']['name'] : ( $prepared['args']['name'] ?? $prepared['theme']['slug'] ) ), isset( $args['artifact_provenance'] ) && is_array( $args['artifact_provenance'] ) ? $args['artifact_provenance'] : array() );
			if ( isset( $package ) ) {
				// The earlier composition owns these writes. Classic projection
				// replaces the bootstrap; recompose its loader without duplicating files.
				$prepared['base_resolved']['writes'] = array_values( array_filter( $prepared['base_resolved']['writes'], static fn( array $write ): bool => ! isset( $package['files'][ $write['target_path'] ] ) ) );
				$prepared['base_resolved']           = Static_Site_Importer_Generated_Runtime_Package::with_writes( $prepared['base_resolved'], $package );
				foreach ( array( 'font_overlay', 'internal_link_overlay' ) as $overlay ) {
					unset( $prepared[ $overlay ] );
				}
			}
			$prepared['prepared_resolved_projection_hash'] = Static_Site_Importer_Site_Plan_Preparation::prepared_resolved_projection_hash( $prepared['base_resolved'] );
			$prepared['args']['classic_runtime_bindings']  = $classic_bindings;
		}
		$prepared['args']['provider_layout_overlays'] = $page_ready ? array() : Static_Site_Importer_Entity_Materializer_Registry::provider_layout_overlays( $entities );
		foreach ( $bindings as $binding ) {
			if ( ! empty( $binding['product_presentation'] ) ) {
				$prepared['args']['provider_layout_overlays'][] = $binding['product_presentation'];
			}
		}
		if ( ! empty( $prepared['args']['provider_layout_overlays'] ) ) {
			// The cached bootstraps predate these stylesheets and would replace the one that loads them.
			unset( $prepared['font_overlay'], $prepared['internal_link_overlay'] );
		}
		$prepared['args']['whole_page_provider_results']  = $page_ready ? array() : self::whole_page_provider_results( $entities );
		$prepared['args']['activate']                     = $page_ready ? false : ! empty( $prepared['args']['activate'] );
		$prepared['args']['defer_materialization_commit'] = true;
		$prepared['args']['panel_block_names']            = Static_Site_Importer_Companion_Plugin::generated_block_names( $runtime_payload, Static_Site_Importer_Route_Link_Rewriter::PANEL_BLOCK_TYPES );

		$receipt = Static_Site_Importer_Site_Plan_Persistence::materialize_prepared( $prepared, true );
		$receipt['completed'][ $theme_owned ? 'theme_runtime' : 'companion_plugin' ] = $companion;
		$receipt['extensions']['gutenberg_gaps']                                     = Static_Site_Importer_Receipt_Projection::project_gutenberg_gaps( $gutenberg_gaps, (string) ( $companion['status'] ?? 'not_materialized' ) );
		$receipt['completed']['runtime_declarations']['dependencies']                = $dependencies;
		$receipt['completed']['runtime_declarations']['entities']                    = $entities;
		$receipt['runtime_lifecycle'] = $lifecycle;
		if ( $classic ) {
			$receipt['completed']['runtime_declarations']['classic_html_bindings'] = $prepared['args']['classic_runtime_bindings'] ?? array();
		}
		$receipt['theme_materialization'] = $theme_materialization;
		if ( 'completed' !== $receipt['status'] ) {
			$error = $receipt['errors'][0] ?? array();
			Static_Site_Importer_Entity_Compensation::append( $receipt, $lifecycle, $entities, 'wordpress_site_plan_materialization', (string) ( $error['code'] ?? 'static_site_importer_materialization_failed' ) );
			// ssi-error-class: propagated
			return new WP_Error( (string) ( $error['code'] ?? 'static_site_importer_materialization_failed' ), (string) ( $error['message'] ?? 'WordPress site plan materialization failed.' ), $receipt );
		}
		if ( ! $page_ready ) {
			Static_Site_Importer_Materialize_Timings::enter( 'materialize.provider_entities' );
			$late_args                          = $entity_args;
			$late_args['materialization_stage'] = 'after_pages';
			$late_args['materialized_receipt']  = $receipt;
			$late                               = Static_Site_Importer_Entity_Materializer_Registry::materialize_lifecycle_entities( $lifecycle, $late_args );
			$entities                           = array_replace( $entities, $late['reports'] );
			$receipt['completed']['runtime_declarations']['entities'] = $entities;
			foreach ( $late['reports'] as $report ) {
				if ( ! empty( $report['diagnostics'] ) && is_array( $report['diagnostics'] ) ) {
					$receipt['diagnostics'] = array_merge( $receipt['diagnostics'] ?? array(), $report['diagnostics'] );
				}
			}
			if ( null !== $late['error'] ) {
				$receipt['diagnostics'] = array_merge( $receipt['diagnostics'] ?? array(), $late['error']['diagnostics'] ?? array() );
				$receipt                = Static_Site_Importer_Persistence_Journal::rollback_receipt( $receipt, (string) $late['error']['code'] );
				Static_Site_Importer_Entity_Compensation::append( $receipt, $lifecycle, $entities, 'after_pages', (string) $late['error']['code'] );
				// ssi-error-class: propagated
				return new WP_Error( (string) $late['error']['code'], (string) $late['error']['message'], $receipt );
			}
		}
		return array(
			'receipt'      => $receipt,
			'lifecycle'    => $lifecycle,
			'dependencies' => $dependencies,
			'entities'     => $entities,
		);
	}

	/**
	 * The palette the planned theme.json defines, so a provider can save a
	 * colour as the preset with the same value before the theme is active.
	 *
	 * @param array<int,mixed> $writes Resolved theme writes.
	 * @return array<int,mixed>
	 */
	private static function planned_palette( array $writes ): array {
		foreach ( $writes as $write ) {
			if ( is_array( $write ) && 'theme.json' === ( $write['target_path'] ?? '' ) && 'utf8' === ( $write['payload']['encoding'] ?? '' ) ) {
				$theme = json_decode( (string) ( $write['payload']['data'] ?? '' ), true );
				return is_array( $theme['settings']['color']['palette'] ?? null ) ? $theme['settings']['color']['palette'] : array();
			}
		}
		return array();
	}

	/** Flatten opt-in provider receipts without interpreting provider HTML. */
	private static function whole_page_provider_results( array $entities ): array {
		$results = array();
		foreach ( $entities as $report ) {
			if ( ! is_array( $report ) ) {
				continue;
			}
			$rows = is_array( $report['whole_page_results'] ?? null ) ? $report['whole_page_results'] : array();
			foreach ( $rows as $row ) {
				if ( is_array( $row ) ) {
					$results[] = $row;
				}
			}
		}
		return $results;
	}

	/** Add generated runtime configuration before standalone companion packaging. */
	private static function with_runtime_companion_configuration( $payload, array $lifecycle, array $args ) {
		$metrics = array();
		foreach ( $lifecycle['entities'] ?? array() as $prepared_entity ) {
			$manifest = is_array( $prepared_entity['manifest'] ?? null ) ? $prepared_entity['manifest'] : array();
			if ( isset( $manifest['external_metrics'] ) ) {
				$metrics = array_merge( $metrics, array_values( $manifest['external_metrics'] ) ); }
		}
		if ( empty( $metrics ) ) {
			return $payload;
		}
		if ( ! is_array( $payload ) ) {
			$payload = self::runtime_payload( (string) ( $args['slug'] ?? '' ), (string) ( $args['name'] ?? '' ), $args );
		}
		$payload['external_metrics'] = $metrics;
		return $payload;
	}

	/**
	 * An SSI-built runtime payload for an import whose compiled output carried
	 * none. It declares the runtime features the compile step recorded.
	 */
	private static function runtime_payload( string $slug, string $name, array $args ): array {
		return array(
			'schema'           => Static_Site_Importer_Companion_Plugin::PAYLOAD_SCHEMA,
			'site_slug'        => $slug,
			'site_name'        => $name,
			'blocks'           => array(),
			'runtime_features' => is_array( $args['runtime_features'] ?? null ) ? $args['runtime_features'] : array(),
		);
	}

	/** Return a provider-compensated error before canonical plan mutation begins. */
	private static function lifecycle_failure( array $error, array $lifecycle, array $dependencies, array $entities, string $stage ): WP_Error {
		$diagnostics = is_array( $error['diagnostics'] ?? null ) ? $error['diagnostics'] : array();
		if ( ! empty( $diagnostics ) ) {
			$lifecycle['diagnostics'] = array_merge( is_array( $lifecycle['diagnostics'] ?? null ) ? $lifecycle['diagnostics'] : array(), $diagnostics );
		}
		$failure = array(
			'status'            => 'partial',
			'runtime_lifecycle' => $lifecycle,
			'dependencies'      => $dependencies,
			'entities'          => $entities,
			'diagnostics'       => $diagnostics,
		);
		Static_Site_Importer_Entity_Compensation::append( $failure, $lifecycle, $entities, $stage, (string) $error['code'] );
		// ssi-error-class: propagated
		return new WP_Error( (string) $error['code'], (string) $error['message'], $failure );
	}

	/** Materialize the compiler-declared companion before provider dependencies. */
	private static function materialize_companion_dependency( $payload, array $prepared ) {
		$args = is_array( $prepared['args'] ?? null ) ? $prepared['args'] : array();
		if ( null === $payload ) {
			return array(
				'status' => 'skipped',
				'reason' => 'companion_plugin_payload_absent',
			);
		}
		if ( array_key_exists( 'materialize_dependencies', $args ) && false === (bool) $args['materialize_dependencies'] ) {
			return array(
				'status' => 'skipped',
				'reason' => 'dependency_materialization_disabled',
			);
		}
		$payload    = self::resolve_companion_asset_references( $payload, $prepared['plan'] ?? array(), $prepared['resolved'] ?? array() );
		$dependency = Static_Site_Importer_Dependency_Manager::companion_plugin_dependency( $payload );
		$result     = Static_Site_Importer_Dependency_Manager::materialize_companion_dependency( $dependency, ! empty( $args['overwrite'] ) );
		if ( 'failed' === ( $result['status'] ?? '' ) ) {
			$error = $result['error'] ?? array();
			// ssi-error-class: propagated
			return new WP_Error( (string) ( $error['code'] ?? 'static_site_importer_companion_plugin_materialization_failed' ), (string) ( $error['message'] ?? 'Companion-plugin materialization failed.' ), $result );
		}
		return $result;
	}

	/** Resolve browser-visible asset references carried by generated block renders. */
	private static function resolve_companion_asset_references( array $payload, array $plan, array $resolved ): array {
		$tokens    = isset( $plan['reference_tokens'] ) && is_array( $plan['reference_tokens'] ) ? $plan['reference_tokens'] : array();
		$theme_uri = isset( $resolved['resolution']['theme_uri'] ) && is_string( $resolved['resolution']['theme_uri'] ) ? $resolved['resolution']['theme_uri'] : '';
		if ( empty( $tokens ) || '' === $theme_uri ) {
			return $payload;
		}

		$origin        = self::plan_entrypoint_source_path( $plan );
		$root          = self::plan_entrypoint_root( $origin );
		$canonicalizer = new AssetReferenceCanonicalizer( $tokens, $root );
		$references    = WordPressSitePlanResolver::references( $tokens, $theme_uri );

		foreach ( $payload['blocks'] ?? array() as $index => $block ) {
			if ( ! is_array( $block ) || ! is_string( $block['render'] ?? null ) ) {
				continue;
			}
			$canonical                             = $canonicalizer->content( $block['render'], $origin );
			$payload['blocks'][ $index ]['render'] = WordPressSitePlanResolver::resolvePayload( $canonical, $references );
		}

		return $payload;
	}

	/**
	 * Resolve plan asset tokens in provider fragments to the theme URLs the
	 * resolved documents they patch already carry.
	 *
	 * A form provider builds its fragment from the form's readable blocks,
	 * which are canonical plan markup: an inline icon kept as an image asset
	 * stays a token. Bindings patch resolved markup, so without this the
	 * page's post content kept that token whenever no Media Library rebind
	 * resolved the fragments later.
	 *
	 * @param array<int,array<string,mixed>> $bindings Runtime entity bindings.
	 * @return array<int,array<string,mixed>>
	 */
	private static function resolve_binding_asset_references( array $bindings, array $plan, array $resolved ): array {
		$tokens    = isset( $plan['reference_tokens'] ) && is_array( $plan['reference_tokens'] ) ? $plan['reference_tokens'] : array();
		$theme_uri = isset( $resolved['resolution']['theme_uri'] ) && is_string( $resolved['resolution']['theme_uri'] ) ? $resolved['resolution']['theme_uri'] : '';
		if ( empty( $tokens ) || '' === $theme_uri ) {
			return $bindings;
		}
		$references = WordPressSitePlanResolver::references( $tokens, $theme_uri );
		foreach ( $bindings as $index => $binding ) {
			$changed = false;
			foreach ( array( 'search_block_markup', 'replacement_block_markup', 'archive_replacement_block_markup' ) as $key ) {
				if ( is_string( $binding[ $key ] ?? null ) && str_contains( $binding[ $key ], WordPressSitePlan::TOKEN_PREFIX ) ) {
					$bindings[ $index ][ $key ] = WordPressSitePlanResolver::resolveMarkup( $binding[ $key ], $references );
					$changed                    = true;
				}
			}
			// The resolved fragment is the materialized block; its proof hash follows it.
			if ( $changed && '' !== (string) ( $binding['materialized_block_hash'] ?? '' ) && is_string( $bindings[ $index ]['replacement_block_markup'] ?? null ) ) {
				$bindings[ $index ]['materialized_block_hash'] = hash( 'sha256', $bindings[ $index ]['replacement_block_markup'] );
			}
		}
		return $bindings;
	}

	/** Resolve the compiled plan's entrypoint page source path, used to root artifact-relative asset references. */
	private static function plan_entrypoint_source_path( array $plan ): string {
		$entries = array_values( array_filter( $plan['pages'] ?? array(), static fn( mixed $page ): bool => is_array( $page ) && ! empty( $page['entrypoint'] ) ) );
		$entry   = $entries[0] ?? null;
		return is_array( $entry ) && is_string( $entry['source_path'] ?? null ) ? $entry['source_path'] : '';
	}

	/** Resolve the artifact directory a root-relative asset reference (e.g. `/media/x.jpg`) is rooted under. */
	private static function plan_entrypoint_root( string $origin ): string {
		return '' === $origin || '.' === dirname( $origin ) ? '' : trim( dirname( $origin ), '/' );
	}

	/**
	 * Resolve every distinct source image a `products` entity collection declares
	 * to its real materialized bytes, the same canonicalizer + declared-write
	 * lookup already used to resolve source media referenced by page content
	 * (see resolve_companion_asset_references() above), so a seeded product can
	 * carry its source image without a new downloader or sideloader.
	 *
	 * @param array<string,mixed> $lifecycle Runtime entity lifecycle.
	 * @param array<string,mixed> $prepared  Prepared plan state (`plan`, `resolved`, `payload_reader`).
	 * @return array<string,array{bytes:string,mime_type:string,target_path:string,theme_dir:string,record:array|null,renditions?:array<string,string>}> Resolved images keyed by their manifest `image` value.
	 */
	private static function resolve_product_image_references( array $lifecycle, array $prepared ): array {
		$plan     = isset( $prepared['plan'] ) && is_array( $prepared['plan'] ) ? $prepared['plan'] : array();
		$resolved = isset( $prepared['resolved'] ) && is_array( $prepared['resolved'] ) ? $prepared['resolved'] : array();
		$tokens   = isset( $plan['reference_tokens'] ) && is_array( $plan['reference_tokens'] ) ? $plan['reference_tokens'] : array();
		$writes   = isset( $resolved['writes'] ) && is_array( $resolved['writes'] ) ? $resolved['writes'] : array();
		if ( empty( $tokens ) || empty( $writes ) ) {
			return array();
		}

		$sources    = array();
		$photo_sets = array();
		$listings   = array();
		foreach ( $lifecycle['entities'] ?? array() as $prepared_entity ) {
			if ( ! is_array( $prepared_entity ) ) {
				continue;
			}
			$collection = (string) ( $prepared_entity['adapter']['entity_collection'] ?? '' );
			foreach ( is_array( $prepared_entity['manifest']['product_grids'] ?? null ) ? $prepared_entity['manifest']['product_grids'] : array() as $grid ) {
				foreach ( is_array( $grid['items'] ?? null ) ? $grid['items'] : array() as $item ) {
					$listings[ sanitize_title( (string) ( $item['product'] ?? '' ) ) ][ (string) ( $grid['source_path'] ?? '' ) ] = true;
				}
			}
			$products = is_array( $prepared_entity['manifest'][ $collection ] ?? null ) ? $prepared_entity['manifest'][ $collection ] : array();
			foreach ( $products as $product ) {
				if ( ! is_array( $product ) ) {
					continue;
				}
				$image_sources = array_merge(
					array( $product['image'] ?? '' ),
					array_column( $product['images'] ?? array(), 'src' ),
					array_column( $product['gallery']['images'] ?? array(), 'src' ),
					array_column( $product['variants'] ?? array(), 'image' )
				);
				$image_sources = array_values( array_unique( array_filter( $image_sources, static fn( mixed $source ): bool => is_string( $source ) && '' !== $source ) ) );
				$sources      += array_fill_keys( $image_sources, true );
				$photo_sets[]  = array(
					'sources' => $image_sources,
					'route'   => (string) ( $product['source_route'] ?? '' ),
					'product' => sanitize_title( (string) ( $product['slug'] ?? '' ) ),
				);
			}
		}
		if ( empty( $sources ) ) {
			return array();
		}

		$origin         = self::plan_entrypoint_source_path( $plan );
		$root           = self::plan_entrypoint_root( $origin );
		$payload_reader = is_object( $prepared['payload_reader'] ?? null ) ? $prepared['payload_reader'] : null;
		try {
			$canonicalizer = new AssetReferenceCanonicalizer( $tokens, $root );
		} catch ( \Throwable ) {
			return array();
		}

		$writes_by_target_path = array();
		foreach ( $writes as $write ) {
			if ( is_array( $write ) && 'theme_asset' === ( $write['kind'] ?? null ) && is_string( $write['target_path'] ?? null ) ) {
				$writes_by_target_path[ $write['target_path'] ] = $write;
			}
		}
		$target_path_by_token = array();
		foreach ( $tokens as $token ) {
			if ( is_array( $token ) && is_string( $token['token'] ?? null ) && is_string( $token['target_path'] ?? null ) ) {
				$target_path_by_token[ WordPressSitePlan::TOKEN_PREFIX . $token['token'] . '}}' ] = $token['target_path'];
			}
		}
		$mime_type_by_target_path = array();
		$record_by_target_path    = array();
		$records                  = isset( $prepared['args']['image_asset_records'] ) && is_array( $prepared['args']['image_asset_records'] ) ? $prepared['args']['image_asset_records'] : array();
		foreach ( isset( $plan['assets'] ) && is_array( $plan['assets'] ) ? $plan['assets'] : array() as $asset ) {
			if ( is_array( $asset ) && is_string( $asset['target_path'] ?? null ) && is_string( $asset['mime_type'] ?? null ) ) {
				$mime_type_by_target_path[ $asset['target_path'] ] = $asset['mime_type'];
			}
			if ( is_array( $asset ) && is_string( $asset['target_path'] ?? null ) && is_array( $records[ $asset['source_path'] ?? '' ] ?? null ) ) {
				$record_by_target_path[ $asset['target_path'] ] = $records[ $asset['source_path'] ];
			}
		}
		$theme_dir = is_string( $prepared['theme_dir'] ?? null ) ? $prepared['theme_dir'] : '';

		$resolve         = static function ( string $target_path ) use ( $writes_by_target_path, $payload_reader, $mime_type_by_target_path, $theme_dir, $record_by_target_path ): ?array {
			$write = $writes_by_target_path[ $target_path ] ?? null;
			$bytes = null === $write ? null : Static_Site_Importer_Site_Plan_Persistence::write_payload_bytes( $write, $payload_reader );
			return ! is_string( $bytes ) || '' === $bytes ? null : array(
				'bytes'       => $bytes,
				'mime_type'   => (string) ( $mime_type_by_target_path[ $target_path ] ?? '' ),
				'target_path' => $target_path,
				// Products and page content share one attachment per source image.
				'theme_dir'   => $theme_dir,
				'record'      => $record_by_target_path[ $target_path ] ?? null,
			);
		};
		$resolved_images = array();
		foreach ( array_keys( $sources ) as $source ) {
			$token = $canonicalizer->reference( $source, $origin );
			if ( ! is_string( $token ) || '' === $token ) {
				continue;
			}
			$target_path = $target_path_by_token[ $token ] ?? '';
			$image       = $resolve( $target_path );
			if ( null !== $image ) {
				$resolved_images[ $source ] = $image;
			}
		}
		return self::with_photo_renditions( $resolved_images, $photo_sets, $listings, $plan['assets'] ?? array(), $root, $resolve );
	}

	/**
	 * Give each product photo the largest file its pages show of it, and the
	 * other sizes. Product data often names a small file made for sharing. A
	 * listing can show the photo cut to the shape of its cards, in files that
	 * its product page does not show.
	 *
	 * @param array<string,array{bytes:string,mime_type:string,target_path:string,theme_dir:string,record:array|null,renditions?:array<string,string>}> $images Resolved images by manifest source.
	 * @param list<array{sources:list<string>,route:string,product:string}> $sets Manifest sources, page and slug of each product.
	 * @param array<string,array<string,true>>  $listings Pages whose product grids show a product, by product slug.
	 * @param array<mixed>                      $assets Plan assets.
	 * @param string                            $root   Artifact directory of the site root.
	 * @param callable                          $resolve Target path => resolved image or null.
	 * @return array<string,array{bytes:string,mime_type:string,target_path:string,theme_dir:string,record:array|null,renditions?:array<string,string>}>
	 */
	private static function with_photo_renditions( array $images, array $sets, array $listings, array $assets, string $root, callable $resolve ): array {
		$pages = array();
		$shown = array();
		foreach ( $assets as $asset ) {
			foreach ( is_array( $asset ) && is_array( $asset['references'] ?? null ) ? $asset['references'] : array() as $reference ) {
				$page = (string) ( $reference['source_path'] ?? '' );
				// A picture's `source` names the file another device shows.
				if ( in_array( $reference['element'] ?? '', array( 'img', 'source' ), true ) && '' !== $page && preg_match( '/\.(?:png|jpe?g|webp|avif)$/i', (string) $asset['target_path'] ) ) {
					$pages[ $asset['target_path'] ][ $page ] = true;
					$shown[ $page ][ $asset['target_path'] ] = true;
				}
			}
		}
		require_once __DIR__ . '/class-static-site-importer-photo-renditions.php';
		require_once __DIR__ . '/class-static-site-importer-source-route.php';
		$photos  = $images;
		$by_file = array();
		$looks   = array();
		$routes  = array();
		foreach ( array_keys( $shown ) as $page ) {
			$path = '' !== $root && str_starts_with( $page, $root . '/' ) ? substr( $page, strlen( $root ) ) : $page;

			$routes[ self::page_key( $path ) ] = $page;
		}
		foreach ( $sets as $set ) {
			$sources = array_values( array_intersect( $set['sources'], array_keys( $images ) ) );
			// The product's own page counts even when it shows none of the named files.
			$own     = $routes[ self::page_key( $set['route'] ) ] ?? '';
			$targets = '' === $set['route'] || '' === $own ? array() : $shown[ $own ];
			foreach ( $sources as $source ) {
				foreach ( array_keys( $pages[ $images[ $source ]['target_path'] ] ?? array() ) as $page ) {
					$targets += $shown[ $page ];
				}
			}
			$candidates = array_values( array_filter( array_map( $resolve, array_keys( $targets ) ) ) );
			foreach ( $sources as $source ) {
				$photo = Static_Site_Importer_Photo_Renditions::largest( $images[ $source ], $candidates );
				// Another product may name the same file without a page that shows it.
				if ( $photo !== $images[ $source ] ) {
					$photos[ $source ]                            = $photo;
					$by_file[ $images[ $source ]['target_path'] ] = $photo;
				}
			}
		}
		// Product data and page markup spell one file differently
		// (`media/a.jpg`, `/media/a.jpg`), and only one of them may name a
		// known page. One file is one photo.
		foreach ( $images as $source => $image ) {
			if ( $photos[ $source ] === $image && isset( $by_file[ $image['target_path'] ] ) ) {
				$photos[ $source ] = $by_file[ $image['target_path'] ];
			}
		}
		foreach ( $sets as $set ) {
			$listed = array();
			foreach ( array_keys( $listings[ $set['product'] ] ?? array() ) as $page ) {
				foreach ( array_keys( $shown[ $page ] ?? array() ) as $target_path ) {
					if ( ! array_key_exists( $target_path, $looks ) ) {
						$looks[ $target_path ] = Static_Site_Importer_Photo_Renditions::look( $resolve( $target_path )['bytes'] ?? '' );
					}
					$listed[ $target_path ] = $looks[ $target_path ];
				}
			}
			$listed = array_filter( $listed );
			foreach ( $listed ? $set['sources'] : array() as $source ) {
				$photo = $photos[ $source ] ?? null;
				if ( null === $photo ) {
					continue;
				}
				foreach ( Static_Site_Importer_Photo_Renditions::crops( $photo['bytes'], $listed ) as $target_path ) {
					$photo['renditions'][ $target_path ] = (string) ( $resolve( $target_path )['bytes'] ?? '' );
				}
				$photos[ $source ] = $photo;
			}
		}
		return $photos;
	}

	/** One key for a route and for the document that serves it. */
	private static function page_key( string $path ): string {
		$route = Static_Site_Importer_Source_Route::public_source_route( rawurldecode( $path ) );
		return (string) preg_replace( '~(?:(?:^|/)index)?\.html?$~i', '', $route );
	}
}
