<?php
/**
 * Persists a prepared WordPress site plan into the destination runtime.
 *
 * @package StaticSiteImporter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Static_Site_Importer_Entity_Materializer_Registry' ) ) {
	require_once __DIR__ . '/class-static-site-importer-entity-materializer-registry.php';
}

if ( ! class_exists( 'Static_Site_Importer_Document_Type_Classifier' ) ) {
	require_once __DIR__ . '/class-static-site-importer-document-type-classifier.php';
}
if ( ! class_exists( 'Static_Site_Importer_Materialize_Timings' ) ) {
	require_once __DIR__ . '/class-static-site-importer-materialize-timings.php';
}
if ( ! class_exists( 'Static_Site_Importer_Persistence_Journal' ) ) {
	require_once __DIR__ . '/class-static-site-importer-persistence-journal.php';
}
if ( ! class_exists( 'Static_Site_Importer_Editorial_Entity_Materializer' ) ) {
	require_once __DIR__ . '/class-static-site-importer-editorial-entity-materializer.php';
}
if ( ! class_exists( 'Static_Site_Importer_Template_Writer' ) ) {
	require_once __DIR__ . '/class-static-site-importer-template-writer.php';
}
if ( ! class_exists( 'Static_Site_Importer_Theme_Bootstrap_Files' ) ) {
	require_once __DIR__ . '/class-static-site-importer-theme-bootstrap-files.php';
}
if ( ! class_exists( 'Static_Site_Importer_Asset_Publication' ) ) {
	require_once __DIR__ . '/class-static-site-importer-asset-publication.php';
}
if ( ! class_exists( 'Static_Site_Importer_Site_Plan_Receipt' ) ) {
	require_once __DIR__ . '/class-static-site-importer-site-plan-receipt.php';
}
if ( ! class_exists( 'Static_Site_Importer_Route_Document_Metadata' ) ) {
	require_once __DIR__ . '/class-static-site-importer-route-document-metadata.php';
}
if ( ! class_exists( 'Static_Site_Importer_Route_Head_Metadata' ) ) {
	require_once __DIR__ . '/class-static-site-importer-route-head-metadata.php';
}

if ( ! class_exists( 'Static_Site_Importer_Media_Library_Materializer' ) ) {
	require_once __DIR__ . '/class-static-site-importer-media-library-materializer.php';
}

require_once __DIR__ . '/class-static-site-importer-route-occupant.php';
require_once __DIR__ . '/class-static-site-importer-consent-banner.php';
require_once __DIR__ . '/class-static-site-importer-deferred-media-stage.php';
require_once __DIR__ . '/class-static-site-importer-published-file-mode.php';

if ( ! class_exists( 'Static_Site_Importer_Public_Error_Projection' ) ) {
	require_once __DIR__ . '/class-static-site-importer-public-error-projection.php';
}

if ( ! class_exists( 'Static_Site_Importer_Planned_Page_Templates' ) ) {
	require_once __DIR__ . '/class-static-site-importer-planned-page-templates.php';
}
if ( ! class_exists( 'Static_Site_Importer_Build_Provenance' ) ) {
	require_once __DIR__ . '/class-static-site-importer-build-provenance.php';
}
if ( ! class_exists( 'Static_Site_Importer_Rewrite_Base_Collision' ) ) {
	require_once __DIR__ . '/class-static-site-importer-rewrite-base-collision.php';
}
if ( ! class_exists( 'Static_Site_Importer_Capture_Evidence' ) ) {
	require_once __DIR__ . '/class-static-site-importer-capture-evidence.php';
}
if ( ! class_exists( 'Static_Site_Importer_Internal_Link_Runtime' ) ) {
	require_once __DIR__ . '/class-static-site-importer-internal-link-runtime.php';
}
if ( ! class_exists( 'Static_Site_Importer_Route_Link_Rewriter' ) ) {
	require_once __DIR__ . '/class-static-site-importer-route-link-rewriter.php';
}
if ( ! class_exists( 'Static_Site_Importer_Source_Route' ) ) {
	require_once __DIR__ . '/class-static-site-importer-source-route.php';
}
if ( ! class_exists( 'Static_Site_Importer_Redirects_Manifest' ) ) {
	require_once __DIR__ . '/class-static-site-importer-redirects-manifest.php';
}
if ( ! class_exists( 'Static_Site_Importer_Whole_Page_Handoff' ) ) {
	require_once __DIR__ . '/class-static-site-importer-whole-page-handoff.php';
}
if ( ! class_exists( 'Static_Site_Importer_Site_Language' ) ) {
	require_once __DIR__ . '/class-static-site-importer-site-language.php';
}

/** Writes posts, files, overlays, and journals for a prepared plan. */
final class Static_Site_Importer_Site_Plan_Persistence {
	public const RECONCILIATION_META_KEY          = '_static_site_importer_reconciliation_identity';
	public const PRODUCER_RECONCILIATION_META_KEY = '_blocks_engine_reconciliation_identity';

	/**
	 * Materialize a fully canonical v2 plan. Compilation and plan validation belong to Blocks Engine.
	 *
	 * @param array<string,mixed> $plan Canonical v2 plan.
	 * @param array<string,mixed> $args Materialization options.
	 * @return array<string,mixed> Receipt.
	 */
	public static function materialize( array $plan, array $args = array() ): array {
		if ( ! class_exists( 'Static_Site_Importer_Site_Plan_Preparation' ) ) {
			require_once __DIR__ . '/class-static-site-importer-site-plan-preparation.php';
		}
		$prepared = Static_Site_Importer_Site_Plan_Preparation::prepare_for_materialization( $plan, $args );
		if ( 'prepared' !== ( $prepared['status'] ?? '' ) ) {
			return $prepared['receipt'];
		}
		return self::materialize_prepared( $prepared );
	}

	/**
	 * @param array<string,mixed> $prepared          Prepared plan state.
	 * @param bool                $projects_manifest Whether the caller publishes the full manifest before commit.
	 * @return array<string,mixed>
	 */
	public static function materialize_prepared( array $prepared, bool $projects_manifest = false ): array {
		if ( ! class_exists( 'Static_Site_Importer_Site_Plan_Preparation' ) ) {
			require_once __DIR__ . '/class-static-site-importer-site-plan-preparation.php';
		}
		if ( ! defined( 'WP_IMPORTING' ) ) {
			define( 'WP_IMPORTING', true );
		}
		wp_defer_term_counting( true );
		wp_defer_comment_counting( true );
		try {
			do_action( 'import_start' );
			$template_plan = $prepared['plan'] ?? array();
			// Register templates for the classified types that will be written.
			$template_plan['pages'] = $prepared['ordered_pages'] ?? array();
			return Static_Site_Importer_Planned_Page_Templates::during(
				$template_plan,
				static fn(): array => self::materialize_prepared_state( $prepared, $projects_manifest )
			);
		} finally {
			wp_defer_term_counting( false );
			wp_defer_comment_counting( false );
			do_action( 'import_end' );
		}
	}

	/**
	 * @param array<string,mixed> $prepared          Prepared plan state.
	 * @param bool                $projects_manifest Whether the caller publishes the full manifest before commit.
	 * @return array<string,mixed>
	 */
	private static function materialize_prepared_state( array $prepared, bool $projects_manifest = false ): array {
		$state   = $prepared;
		$package = array();
		$receipt = self::bootstrap_materialization( $state, $package );
		if ( null !== $receipt ) {
			return $receipt;
		}
		$receipt = self::materialize_entities_and_pages( $state );
		if ( null !== $receipt ) {
			return $receipt;
		}
		$receipt = self::reconcile_materialized_routes( $state );
		if ( null !== $receipt ) {
			return $receipt;
		}
		$destination = array();
		$receipt     = self::write_files_and_overlays( $state, $package, $destination );
		if ( null !== $receipt ) {
			return $receipt;
		}
		$receipt = self::activate_materialized_theme( $state, $destination );
		if ( null !== $receipt ) {
			return $receipt;
		}
		return self::finalize_materialization( $state, $projects_manifest );
	}

	/**
	 * Admit and bind the plan, then install any runtime package needed for editor admission.
	 *
	 * @param array<array-key,mixed> $state Prepared state, updated in place for later phases.
	 * @param array<string,mixed>    $package Runtime package output for the theme file phase.
	 * @return array<string,mixed>|null Terminal receipt, or null to continue.
	 */
	private static function bootstrap_materialization( array &$state, array &$package ): ?array {
		if ( 'prepared' !== ( $state['status'] ?? '' ) || ! isset( $state['plan'] ) || ! is_array( $state['plan'] ) || ! Static_Site_Importer_Site_Plan_Receipt::valid_receipt_instance_id( $state['receipt_instance_id'] ?? null ) ) {
			return Static_Site_Importer_Site_Plan_Receipt::receipt(
				'rejected',
				array(
					'plan'             => array(),
					'plan_identity'    => array(),
					'diagnostics'      => array( array( 'reason_code' => 'invalid_prepared_state' ) ),
					'failure_reason'   => 'invalid_prepared_state',
					'applied'          => array(
						'posts'                => array(),
						'files'                => array(),
						'operations'           => array(),
						'runtime_declarations' => array(
							'asset_publications' => array(),
							'entity_bindings'    => array(),
						),
					),
					'skipped'          => array(),
					'existing_matches' => array( 'pages' => array() ),
				)
			);
		}
		Static_Site_Importer_Materialize_Timings::enter( 'materialize.destination_check' );
		$state = Static_Site_Importer_Site_Plan_Preparation::refresh_prepared_destination( $state );
		if ( 'prepared' !== ( $state['status'] ?? '' ) ) {
			return $state['receipt'];
		}
		$state = Static_Site_Importer_Site_Plan_Preparation::admit_prepared( $state );
		if ( 'prepared' !== ( $state['status'] ?? '' ) ) {
			return $state['receipt'];
		}
		$capabilities = Static_Site_Importer_Current_Site_Capabilities::check_plan( $state );
		if ( is_wp_error( $capabilities ) ) {
			return self::failed_receipt_from_error( $state, $capabilities );
		}
		// Preparation remains read-only. Only after admission may media uploads
		// bind to it; all new attachments join the rollback journal.
		Static_Site_Importer_Materialize_Timings::enter( 'materialize.media_staging' );
		$media_state = $state;
		$resolutions = Static_Site_Importer_Media_Library_Materializer::resolve_plan_assets( $media_state );
		if ( is_wp_error( $resolutions ) ) {
			return self::failed_receipt_from_error( $media_state, $resolutions );
		}
		Static_Site_Importer_Materialize_Timings::enter( 'materialize.media_rebind' );
		$fileless_resolutions = array();
		if ( 'existing_theme' === ( $state['destination']['mode'] ?? '' ) ) {
			$fileless_resolutions = $resolutions;
			$media_tokens         = array_column( array_filter( $state['plan']['assets'], static fn( array $asset ): bool => 'media_library' === ( $asset['destination'] ?? '' ) ), 'token' );
			$resolutions          = array_intersect_key( $resolutions, array_flip( $media_tokens ) );
		}
		if ( empty( $resolutions ) ) {
			$state = $media_state;
		} else {
			// The admitted state precedes staging, so staging evidence for bytes
			// that are now attachments never reaches the theme asset sweep.
			$state = Static_Site_Importer_Site_Plan_Preparation::bind_attachments( $state, $resolutions );
			if ( 'prepared' !== ( $state['status'] ?? '' ) ) {
				return self::rebind_failure( $media_state, $state['receipt'] );
			}
			$state['applied']['attachments']    = $media_state['applied']['attachments'] ?? array();
			$state['media_library_unavailable'] = $media_state['media_library_unavailable'] ?? array();
		}
		require_once __DIR__ . '/class-static-site-importer-existing-theme-styles.php';
		if ( Static_Site_Importer_Existing_Theme_Styles::enabled( $state ) ) {
			$state['existing_theme_asset_urls'] = array();
			foreach ( $state['plan']['assets'] as $asset ) {
				if ( isset( $fileless_resolutions[ $asset['token'] ] ) ) {
					$state['existing_theme_asset_urls'][ $state['theme']['uri'] . '/' . $asset['target_path'] ] = $fileless_resolutions[ $asset['token'] ]['url'];
				}
			}
			return Static_Site_Importer_Existing_Theme_Styles::apply( $state );
		}
		// The final plan is now loaded, including any media-library rebind.
		// Reuse bootstrap coverage across all writes and the final invariant.
		$state['runtime_asset_tokens'] = Static_Site_Importer_Template_Writer::template_asset_tokens( $state['plan'] );
		require_once __DIR__ . '/class-static-site-importer-media-library-materializer.php';
		// Theme-owned capture records (fonts) are verified against the exact
		// declared write bytes before any theme file materializes.
		$record_writes = Static_Site_Importer_Media_Library_Materializer::verify_record_theme_writes( $state );
		if ( is_wp_error( $record_writes ) ) {
			return self::failed_receipt_from_error( $state, $record_writes );
		}
		// Theme package writes participate in the normal journal and are installed
		// before editor admission, including page-ready imports before activation.
		Static_Site_Importer_Materialize_Timings::enter( 'materialize.theme_runtime' );
		$runtime_payload = $state['args']['theme_runtime_payload'] ?? null;
		if ( is_array( $runtime_payload ) ) {
			require_once __DIR__ . '/class-static-site-importer-generated-runtime-package.php';
			$package = Static_Site_Importer_Generated_Runtime_Package::theme( $runtime_payload, (string) $state['theme']['slug'] );
			if ( is_wp_error( $package ) ) {
				return self::failed_receipt_from_error( $state, $package );
			}
			$collision = Static_Site_Importer_Generated_Runtime_Package::preflight_blocks( $package, $state['theme_dir'] );
			if ( is_wp_error( $collision ) ) {
				return self::failed_receipt_from_error( $state, $collision );
			}
			$runtime_writes = array_column( $state['resolved']['writes'], null, 'target_path' );
			foreach ( $package['files'] as $target => $bytes ) {
				if ( ! isset( $runtime_writes[ $target ] ) || ! hash_equals( hash( 'sha256', $bytes ), self::payload_hash( $runtime_writes[ $target ] ) ) ) {
					return self::failed_receipt( $state, 'generated_runtime_projection_changed' );
				}
			}
			foreach ( $state['resolved']['writes'] as $write ) {
				if ( ! isset( $package['files'][ $write['target_path'] ] ) ) {
					continue;
				}
				Static_Site_Importer_Persistence_Journal::journal_file( $state, $state['theme_dir'] . '/' . $write['target_path'] );
				$result = self::write_file( $state['theme_dir'], $write, $state['payload_reader'], null, $state['runtime_asset_tokens'] );
				if ( is_wp_error( $result ) ) {
					return self::failed_receipt_from_error( $state, $result );
				}
			}
			$state['rollback']['theme_runtime_registration'] = Static_Site_Importer_Generated_Runtime_Package::registration_snapshot( $package, $state['theme_dir'] );
			$result = Static_Site_Importer_Generated_Runtime_Package::register( $package, $state['theme_dir'] );
			// The registry check below degrades blocks whose metadata failed to register.
			if ( is_wp_error( $result ) && 'static_site_importer_theme_runtime_registration_incomplete' !== $result->get_error_code() ) {
				return self::failed_receipt_from_error( $state, $result );
			}
		}
		Static_Site_Importer_Materialize_Timings::enter( 'materialize.block_validation' );
		try {
			Static_Site_Importer_Site_Plan_Preparation::admit_block_documents( $state );
			Static_Site_Importer_Site_Plan_Preparation::sync_admitted_pages( $state );
		} catch ( InvalidArgumentException $error ) {
			$state['failure_reason'] = $error->getMessage();
			return is_array( $runtime_payload ) || ! empty( $resolutions ) ? self::failed_receipt( $state, $error->getMessage() ) : Static_Site_Importer_Site_Plan_Receipt::receipt( 'rejected', $state );
		}
		return null;
	}

	/**
	 * Resolve handoffs and authors before persisting the pages they affect.
	 *
	 * @param array<array-key,mixed> $state Journaled materialization state.
	 * @return array<string,mixed>|null Terminal receipt, or null to continue.
	 */
	private static function materialize_entities_and_pages( array &$state ): ?array {
		Static_Site_Importer_Materialize_Timings::enter( 'materialize.source_routes' );
		$args                          = $state['args'];
		$state['source_route_aliases'] = Static_Site_Importer_Redirects_Manifest::aliases_for_source_paths(
			isset( $args['source_route_aliases'] ) && is_array( $args['source_route_aliases'] ) ? $args['source_route_aliases'] : array(),
			array_values(
				array_filter(
					array_map(
						static fn( array $page ): string => (string) ( $page['source_path'] ?? '' ),
						$state['ordered_pages']
					),
					static fn( string $path ): bool => '' !== $path
				)
			)
		);
		if ( ! self::serve_source_routes( $state ) ) {
			return self::failed_receipt( $state, 'permalink_structure_not_applied' );
		}
		// Resolve entity references before handoffs snapshot page markup into
		// route/product templates or provider posts.
		require_once __DIR__ . '/class-static-site-importer-navigation-entity-materializer.php';
		Static_Site_Importer_Materialize_Timings::enter( 'materialize.navigation' );
		$navigation_entities = Static_Site_Importer_Navigation_Entity_Materializer::materialize( $state );
		if ( is_wp_error( $navigation_entities ) ) {
			return self::failed_receipt_from_error( $state, $navigation_entities );
		}
		require_once __DIR__ . '/class-static-site-importer-synced-pattern-materializer.php';
		Static_Site_Importer_Materialize_Timings::enter( 'materialize.synced_patterns' );
		$synced_patterns = Static_Site_Importer_Synced_Pattern_Materializer::materialize( $state );
		if ( is_wp_error( $synced_patterns ) ) {
			return self::failed_receipt_from_error( $state, $synced_patterns );
		}
		Static_Site_Importer_Materialize_Timings::enter( 'materialize.page_handoffs' );
		$handoffs = self::apply_whole_page_handoffs( $state );
		if ( is_wp_error( $handoffs ) ) {
			return self::failed_receipt_from_error( $state, $handoffs );
		}
		Static_Site_Importer_Materialize_Timings::enter( 'materialize.editorial_entities' );
		$authors = Static_Site_Importer_Editorial_Entity_Materializer::materialize_author_entities( $state );
		if ( is_wp_error( $authors ) ) {
			return self::failed_receipt_from_error( $state, $authors );
		}
		Static_Site_Importer_Materialize_Timings::enter( 'materialize.source_routes' );
		$retired = self::retire_archive_pages( $state );
		if ( null !== $retired ) {
			return $retired;
		}
		self::remove_default_slug_occupants( $state );
		$front_identity = self::front_page_reconciliation_identity( $state['resolved']['operations'] );
		foreach ( $state['ordered_pages'] as $page ) {
			if ( '' !== $front_identity && ( $page['reconciliation_identity'] ?? '' ) === $front_identity ) {
				// Without a document title, the compiler can fall back to heading
				// text. Otherwise keep its segmented page name, not identity evidence.
				$document_title = $args['native_site_identity_evidence']['front_page_title'] ?? Static_Site_Importer_Route_Document_Metadata::title_from_page( $page );
				$title          = '' !== $document_title ? trim( (string) ( $page['title'] ?? '' ) ) : '';
				$page['title']  = '' !== $title ? $title : 'Home';
			}
			if ( isset( $authors[ $page['source_path'] ] ) ) {
				$page['materialized_post_author'] = $authors[ $page['source_path'] ];
			}
			if ( ! empty( $page['skip_materialization'] ) ) {
				continue;
			}
			Static_Site_Importer_Materialize_Timings::enter( 'materialize.pages' );
			Static_Site_Importer_Persistence_Journal::journal_post( $state, $page );
			$post = self::materialize_page( $page, $state['source_ids'], (string) ( $args['import_run_id'] ?? '' ), $state['diagnostics'] );
			if ( is_wp_error( $post ) ) {
				return self::failed_receipt( $state, $post->get_error_code() );
			}
			if ( empty( $page['planned_existing_id'] ) ) {
				$state['rollback']['posts'][ $post ] = array( 'existing' => false );
			}
			$state['applied']['posts'][]                           = array(
				'id'                      => $post,
				'source_path'             => $page['source_path'],
				'reconciliation_identity' => $page['reconciliation_identity'],
			);
			$state['page_ids'][ $page['reconciliation_identity'] ] = $post;
			$state['source_ids'][ $page['source_path'] ]           = $post;
			if ( 'draft' === ( $page['materialized_post_status'] ?? '' ) ) {
				$last = array_key_last( $state['applied']['posts'] );
				$state['applied']['posts'][ $last ]['post_status']     = get_post_status( $post );
				$state['applied']['posts'][ $last ]['route_ownership'] = isset( $page['alias_target_source_path'] ) ? 'alias_hierarchy_parent' : 'synthetic_hierarchy_parent';
				if ( isset( $page['alias_target_source_path'] ) ) {
					$state['applied']['posts'][ $last ]['alias_target_source_path'] = $page['alias_target_source_path'];
				}
			}
			if ( ! self::write_post_meta( $post, self::RECONCILIATION_META_KEY, (string) $page['reconciliation_identity'] ) || ! self::write_post_meta( $post, self::PRODUCER_RECONCILIATION_META_KEY, (string) $page['reconciliation_identity'] ) ) {
				return self::failed_receipt( $state, 'materialization_reconciliation_metadata_write_failed' );
			}
			$materialized_markup = (string) ( $page['materialized_block_markup'] ?? $page['resolved_block_markup'] );
			$provenance          = array(
				'schema'                  => 'static-site-importer/page-provenance/v1',
				'import_run_id'           => (string) ( $args['import_run_id'] ?? '' ),
				'source_path'             => $page['source_path'],
				'reconciliation_identity' => $page['reconciliation_identity'],
				'content_hash'            => hash( 'sha256', $materialized_markup ),
				// Blocks Engine matches navigation against the plan route, not the chosen WP URI.
				'compiled_route'          => $page['original_route'] ?? $page['route']['path'],
			);
			if ( ! empty( $page['synthetic'] ) && isset( $page['materialized_post_status'] ) ) {
				// Lets a reimport tell the importer's hierarchy status from the owner's.
				$provenance['synthetic_parent_status'] = (string) $page['materialized_post_status'];
			}
			$document_title = Static_Site_Importer_Route_Document_Metadata::title_from_page( $page );
			if ( '' !== $document_title ) {
				$provenance['document_title'] = $document_title;
			}
			// Retain route-scoped, materialized document script references for a
			// portable export. Store declarations, never executable source bytes.
			$document_scripts = array();
			$theme_uri_prefix = trailingslashit( (string) $state['theme']['uri'] );
			foreach ( $page['document_metadata']['scripts'] ?? array() as $script ) {
				$url = is_array( $script ) ? (string) ( $script['resolved_url'] ?? '' ) : '';
				if ( '' !== $url && str_starts_with( $url, $theme_uri_prefix ) ) {
					$document_scripts[] = array(
						'target_path' => substr( $url, strlen( $theme_uri_prefix ) ),
						'attributes'  => array_intersect_key( $script, array_flip( array( 'type', 'defer', 'async', 'crossorigin', 'integrity' ) ) ),
					);
				}
			}
			if ( array() !== $document_scripts ) {
				$provenance['document_scripts'] = $document_scripts;
			}
			if ( ! self::write_post_meta( $post, '_static_site_importer_provenance', (string) wp_json_encode( $provenance ) ) ) {
				return self::failed_receipt( $state, 'materialization_provenance_metadata_write_failed' );
			}
			$source_route = Static_Site_Importer_Source_Route::public_source_route( (string) $page['source_path'] );
			if ( '' !== $source_route && ! self::write_post_meta( $post, Static_Site_Importer_Source_Route::META_KEY, $source_route ) ) {
				return self::failed_receipt( $state, 'materialization_source_route_metadata_write_failed' );
			}
			foreach ( $state['source_route_aliases'][ $page['source_path'] ] ?? array() as $alias_route ) {
				if ( ! is_string( $alias_route ) || '' === $alias_route || $alias_route === $source_route ) {
					continue;
				}
				if ( ! self::add_post_meta_value( $post, Static_Site_Importer_Source_Route::META_KEY, $alias_route ) ) {
					return self::failed_receipt( $state, 'materialization_source_route_metadata_write_failed' );
				}
			}
			$persisted_content = function_exists( 'get_post_field' ) ? get_post_field( 'post_content', $post ) : null;
			self::complete_entity_bindings( $state, (string) $page['source_path'], is_string( $persisted_content ) ? $persisted_content : '', array( 'post_id' => $post ) );
		}
		$record_store = Static_Site_Importer_Entity_Materializer_Registry::operation( 'record_store_document' );
		if ( null !== $record_store && ! $record_store( $state ) ) {
			return self::failed_receipt( $state, 'store_document_record_failed' );
		}
		return null;
	}

	/** Run the existing default-content removal policy early for seed pages that block a planned slug. */
	private static function remove_default_slug_occupants( array &$state ): void {
		$discovery = $state['default_content'];
		if ( empty( $state['args']['remove_default_content'] ) || empty( $discovery['eligible'] ) || empty( $discovery['posts'] ) ) {
			return;
		}
		// Keep seeds that the plan will adopt or use as parents.
		$pages         = $state['ordered_pages'];
		$retained      = array_merge( array_column( $pages, 'planned_existing_id' ), array_column( $pages, 'chosen_parent_id' ) );
		$import_run_id = (string) ( $state['args']['import_run_id'] ?? '' );
		$early         = array(
			'eligible' => true,
			'posts'    => array(),
		);
		foreach ( $discovery['posts'] as $key => $candidate ) {
			$id   = (int) $candidate['id'];
			$seed = get_post( $id );
			if ( ! $seed instanceof WP_Post || 'page' !== $seed->post_type || in_array( $id, $retained, true ) ) {
				continue;
			}
			foreach ( $pages as $page ) {
				if ( false === ( $page['selected'] ?? true ) || ! empty( $page['skip_materialization'] ) || 'page' !== ( $page['post_type'] ?? 'page' ) || $seed->post_name !== $page['slug'] ) {
					continue;
				}
				// Core does not check slug uniqueness for these statuses.
				if ( in_array( $page['materialized_post_status'] ?? 'publish', array( 'draft', 'pending', 'auto-draft' ), true ) ) {
					continue;
				}
				// Match core's sibling scope. A parent that still needs inserting
				// cannot already share the seed's scope.
				$source = $page['parent_source_path'];
				$parent = $page['chosen_parent_id'] ?? 0;
				if ( ! isset( $page['chosen_parent_id'] ) && '' !== $source ) {
					$parent = $state['source_ids'][ $source ] ?? Static_Site_Importer_Site_Plan_Preparation::existing_source_page_id( $source, $import_run_id );
					if ( $parent <= 0 ) {
						continue;
					}
				}
				if ( (int) $seed->post_parent === (int) $parent ) {
					$early['posts'][ $key ] = $candidate;
					break;
				}
			}
		}
		if ( empty( $early['posts'] ) ) {
			return;
		}
		$state['applied']['runtime_policy']['remove_default_content'] = Static_Site_Importer_Default_Content::remove( $early );
		$state['default_content']['posts']                            = array_diff_key( $discovery['posts'], $early['posts'] );
	}

	/**
	 * Apply post-dependent entities and reconcile front-page settings and route links.
	 *
	 * @param array<array-key,mixed> $state Journaled materialization state.
	 * @return array<string,mixed>|null Terminal receipt, or null to continue.
	 */
	private static function reconcile_materialized_routes( array &$state ): ?array {
		Static_Site_Importer_Materialize_Timings::enter( 'materialize.editorial_entities' );
		$args     = $state['args'];
		$comments = Static_Site_Importer_Editorial_Entity_Materializer::materialize_comment_entities( $state );
		if ( is_wp_error( $comments ) ) {
			return self::failed_receipt_from_error( $state, $comments );
		}
		$state['applied']['comment_entities'] = $comments;
		$taxonomy_entities                    = Static_Site_Importer_Editorial_Entity_Materializer::materialize_taxonomy_entities( $state );
		if ( is_wp_error( $taxonomy_entities ) ) {
			return self::failed_receipt_from_error( $state, $taxonomy_entities );
		}
		$state['applied']['taxonomy_entities'] = $taxonomy_entities;
		$term_references                       = Static_Site_Importer_Editorial_Entity_Materializer::resolve_term_references( $state );
		if ( is_wp_error( $term_references ) ) {
			return self::failed_receipt_from_error( $state, $term_references );
		}
		Static_Site_Importer_Materialize_Timings::enter( 'materialize.source_routes' );
		// Reading settings determine the front-page permalink before links are stored.
		if ( ! empty( $args['activate'] ) ) {
			Static_Site_Importer_Persistence_Journal::journal_runtime( $state );
			foreach ( $state['resolved']['operations'] as $operation ) {
				if ( 'site_reading' !== $operation['kind'] ) {
					continue;
				}
				$result = self::apply_operation( $operation, $state['page_ids'], $args );
				if ( is_wp_error( $result ) ) {
					return self::failed_receipt( $state, $result->get_error_code() );
				}
				$state['applied']['operations'][] = $result;
			}
		}
		if ( ! self::serve_post_source_routes( $state ) ) {
			return self::failed_receipt( $state, 'post_source_routes_not_applied' );
		}
		if ( ! self::serve_date_archive_routes( $state ) ) {
			return self::failed_receipt( $state, 'date_archive_routes_not_applied' );
		}
		if ( ! self::serve_term_archive_routes( $state ) ) {
			return self::failed_receipt( $state, 'term_archive_routes_not_applied' );
		}
		if ( ! self::serve_route_document_titles( $state ) ) {
			return self::failed_receipt( $state, 'route_document_titles_not_applied' );
		}
		Static_Site_Importer_Materialize_Timings::enter( 'materialize.route_links' );
		$route_links = self::rewrite_materialized_route_links( $state );
		if ( is_wp_error( $route_links ) ) {
			return self::failed_receipt_from_error( $state, $route_links );
		}
		Static_Site_Importer_Materialize_Timings::enter( 'materialize.source_routes' );
		if ( ! self::keep_page_routes_reachable( $state ) ) {
			return self::failed_receipt( $state, 'rewrite_base_not_applied' );
		}
		return null;
	}

	/**
	 * Write the final theme projection, apply overlays, and publish media and route metadata.
	 *
	 * @param array<array-key,mixed> $state Journaled materialization state.
	 * @param array<string,mixed>    $package Runtime package, if installed during bootstrap.
	 * @param array<array-key,mixed> $destination Effective destination output for activation.
	 * @return array<string,mixed>|null Terminal receipt, or null to continue.
	 */
	private static function write_files_and_overlays( array &$state, array $package, array &$destination ): ?array {
		Static_Site_Importer_Materialize_Timings::enter( 'materialize.theme_files' );
		$args                  = $state['args'];
		$font_overlay          = $state['font_overlay'];
		$internal_link_overlay = $state['internal_link_overlay'] ?? array();
		$prune                 = Static_Site_Importer_Entity_Materializer_Registry::operation( 'prune_replaced_assets' );
		if ( null !== $prune ) {
			$prune( $state );
		}
		Static_Site_Importer_Template_Writer::append_handoff_template_aliases( $state );
		$joined = self::join_theme_bootstrap( $state );
		if ( is_wp_error( $joined ) ) {
			return self::failed_receipt_from_error( $state, $joined );
		}
		$short_write_attempt = 0;
		// A prepared state from before this boundary existed described a
		// generated theme, which owns its directory and may activate.
		$destination = isset( $state['destination'] ) && is_array( $state['destination'] ) ? $state['destination'] : array(
			'mode'               => Static_Site_Importer_Import_Destination::GENERATED_THEME,
			'owns_theme'         => true,
			'permits_activation' => true,
		);
		foreach ( $state['resolved']['writes'] as $write ) {
			Static_Site_Importer_Materialize_Timings::enter( self::theme_write_step( $write ) );
			// A destination-owned theme keeps its own scaffold, bootstrap, and
			// templates. Withholding is recorded so the receipt never implies
			// this import replaced the host theme's design.
			if ( ! Static_Site_Importer_Import_Destination::permits_write( $destination, (string) ( $write['kind'] ?? '' ) ) ) {
				$state['diagnostics'][] = Static_Site_Importer_Import_Destination::withheld_write_diagnostic( $destination, (string) ( $write['kind'] ?? '' ), (string) ( $write['target_path'] ?? '' ) );
				$state['skipped'][]     = array(
					'kind'        => (string) ( $write['kind'] ?? '' ),
					'target_path' => (string) ( $write['target_path'] ?? '' ),
					'reason_code' => 'destination_withheld_host_theme_write',
				);
				continue;
			}
			$path        = $state['theme_dir'] . '/' . $write['target_path'];
			$publication = Static_Site_Importer_Asset_Publication::asset_publication_receipt( $destination, $state['theme_dir'], (string) ( $state['theme']['uri'] ?? '' ), (string) ( $write['kind'] ?? '' ) );
			Static_Site_Importer_Persistence_Journal::journal_file( $state, $path );
			if ( isset( $state['composed_theme_writes'][ $path ] ) && is_file( $path ) && self::file_hash( $path ) === hash( 'sha256', $state['composed_theme_writes'][ $path ] ) ) {
				$state['applied']['files'][] = self::canonical_file_receipt( $path, $write ) + array( 'publication' => $publication );
				continue;
			}
			if ( ! empty( $args['preserve_existing_theme_bootstrap'] ) && 'functions.php' === $write['target_path'] && 'theme_bootstrap' === ( $write['kind'] ?? '' ) && is_file( $state['theme_dir'] . '/' . $write['target_path'] ) ) {
				$result = self::merge_batch_bootstrap( $state['theme_dir'], $write, $state['runtime_asset_tokens'] );
				if ( is_wp_error( $result ) ) {
					return self::failed_receipt( $state, $result->get_error_code() );
				}
				$state['applied']['files'][] = $result + array( 'publication' => $publication );
				continue;
			}
			if ( ! empty( $args['preserve_existing_theme_bootstrap'] ) && ! isset( $package['files'][ $write['target_path'] ] ) && in_array( $write['kind'] ?? '', array( 'theme_scaffold', 'theme_bootstrap', 'theme_template' ), true ) && is_file( $state['theme_dir'] . '/' . $write['target_path'] ) ) {
				continue;
			}
			$chunk_writer = self::injected_failure( $args, 'theme_write_short' ) ? static function ( $stream, string $data ) use ( &$short_write_attempt ): int {
				if ( 0 < $short_write_attempt++ ) {
					return 0;
				}
				$length = max( 1, intdiv( strlen( $data ), 2 ) );
				return (int) fwrite( $stream, substr( $data, 0, $length ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Deterministic test-only short-write injection.
			} : null;
			$result       = self::write_file( $state['theme_dir'], $write, $state['payload_reader'], $chunk_writer, $state['runtime_asset_tokens'] );
			if ( is_wp_error( $result ) ) {
				return self::failed_receipt_from_error( $state, $result );
			}
			$state['applied']['files'][] = $result + array( 'publication' => $publication );
		}
		Static_Site_Importer_Materialize_Timings::enter( 'materialize.style_overlays' );
		Static_Site_Importer_Template_Writer::complete_template_part_entity_bindings( $state );
		$provider_layout_overlays = isset( $args['provider_layout_overlays'] ) && is_array( $args['provider_layout_overlays'] ) ? $args['provider_layout_overlays'] : array();
		if ( ! empty( $provider_layout_overlays ) ) {
			$provider_layout_materialization = self::apply_provider_layout_overlays( $state, $provider_layout_overlays );
			if ( is_wp_error( $provider_layout_materialization ) ) {
				return self::failed_receipt( $state, $provider_layout_materialization->get_error_code() );
			}
			$state['applied']['provider_layout_overlays'] = $provider_layout_materialization;
		}
		Static_Site_Importer_Materialize_Timings::enter( 'materialize.output_verification' );
		$publications = Static_Site_Importer_Asset_Publication::verify_asset_publications( $state );
		if ( is_wp_error( $publications ) ) {
			return self::failed_receipt( $state, $publications->get_error_code() );
		}
		Static_Site_Importer_Materialize_Timings::enter( 'materialize.media_binding' );
		$media_library = Static_Site_Importer_Media_Library_Materializer::materialize( $state );
		if ( is_wp_error( $media_library ) ) {
			return self::failed_receipt_from_error( $state, $media_library );
		}
		Static_Site_Importer_Materialize_Timings::enter( 'materialize.route_metadata' );
		$platform_metadata = Static_Site_Importer_Route_Head_Metadata::materialize_platform_fields( $state );
		if ( is_wp_error( $platform_metadata ) ) {
			return self::failed_receipt_from_error( $state, $platform_metadata );
		}
		// Route-owner metadata: source languages that differ from the site
		// language are recorded on the imported post, never rendered.
		$state['applied']['route_languages'] = Static_Site_Importer_Site_Language::materialize_route_languages( $state );
		$state['applied']['media_library']   = $media_library;
		Static_Site_Importer_Materialize_Timings::enter( 'materialize.fonts' );
		$font_materialization = Static_Site_Importer_Asset_Publication::apply_font_overlay( $state, $font_overlay );
		if ( is_wp_error( $font_materialization ) ) {
			return self::failed_receipt_from_error( $state, $font_materialization );
		}
		$state['applied']['font_materialization'] = $font_materialization;
		$state['applied']['viewport_metadata']    = $state['viewport_metadata'];
		Static_Site_Importer_Materialize_Timings::enter( 'materialize.route_links' );
		$internal_link_materialization = self::apply_internal_link_overlay( $state, $internal_link_overlay );
		if ( is_wp_error( $internal_link_materialization ) ) {
			return self::failed_receipt_from_error( $state, $internal_link_materialization );
		}
		$state['applied']['internal_links'] = $internal_link_materialization;
		Static_Site_Importer_Materialize_Timings::enter( 'materialize.output_verification' );
		$svg_receipts = Static_Site_Importer_Asset_Publication::verify_svg_font_materialization( $state );
		if ( is_wp_error( $svg_receipts ) ) {
			return self::failed_receipt( $state, $svg_receipts->get_error_code() );
		}
		if ( self::injected_failure( $args, 'font_verification' ) ) {
			return self::failed_receipt( $state, 'injected_font_verification_failure' );
		}
		if ( ! empty( $font_materialization['svg_receipts'] ) ) {
			$publications = Static_Site_Importer_Asset_Publication::verify_asset_publications( $state );
			if ( is_wp_error( $publications ) ) {
				return self::failed_receipt( $state, $publications->get_error_code() );
			}
		}
		$split = self::split_theme_bootstrap( $state );
		if ( is_wp_error( $split ) ) {
			return self::failed_receipt_from_error( $state, $split );
		}
		// Theme PHP loads on every request, so a file that does not parse takes
		// the whole site down. Checked last: overlays append to functions.php.
		require_once __DIR__ . '/class-static-site-importer-inert-asset-policy.php';
		foreach ( $state['applied']['files'] as $file ) {
			$target = (string) $file['target_path'];
			$parses = str_ends_with( $target, '.php' ) ? Static_Site_Importer_Inert_Asset_Policy::validate_php( (string) file_get_contents( $state['theme_dir'] . '/' . $target ), $target ) : null; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Verify the written theme PHP.
			if ( null !== $parses ) {
				return self::failed_receipt_from_error( $state, $parses );
			}
		}
		return null;
	}

	/**
	 * Put the parts of an earlier run's functions.php back together, when they
	 * are what this import composes. Each writer then finds the file it knows
	 * and reports an unchanged one as such; split_theme_bootstrap() ends the run.
	 *
	 * @param array<array-key,mixed> $state Journaled materialization state.
	 * @return true|WP_Error
	 */
	private static function join_theme_bootstrap( array &$state ) {
		$path     = $state['theme_dir'] . '/functions.php';
		$composed = $state['composed_theme_writes'][ $path ] ?? null;
		if ( ! is_string( $composed ) || ! Static_Site_Importer_Theme_Bootstrap_Files::holds_source( $state['theme_dir'], $composed ) ) {
			return true;
		}
		Static_Site_Importer_Persistence_Journal::journal_file( $state, $path );
		$result = self::write_file(
			$state['theme_dir'],
			array(
				'target_path' => 'functions.php',
				'source_path' => 'functions.php',
				'payload'     => array(
					'encoding' => 'utf8',
					'data'     => $composed,
				),
			),
			null,
			null,
			$state['runtime_asset_tokens'] ?? array()
		);
		return is_wp_error( $result ) ? $result : true;
	}

	/**
	 * Keep functions.php short once nothing appends to it anymore: its parts
	 * move to files of their own, journaled and reported like every theme file.
	 *
	 * @param array<array-key,mixed> $state Journaled materialization state.
	 * @return true|WP_Error
	 */
	private static function split_theme_bootstrap( array &$state ) {
		$applied = array_search( 'functions.php', array_column( $state['applied']['files'], 'target_path' ), true );
		// A later batch adds its own bootstrap beside the one already in the theme.
		if ( false === $applied || ! empty( $state['args']['preserve_existing_theme_bootstrap'] ) ) {
			return true;
		}
		$applied = array_keys( $state['applied']['files'] )[ $applied ];
		$source  = file_get_contents( $state['theme_dir'] . '/functions.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads the bootstrap this import just wrote.
		$written = array_fill_keys( array_column( $state['applied']['files'], 'target_path' ), true );
		$files   = Static_Site_Importer_Theme_Bootstrap_Files::split( (string) $source );
		foreach ( $files as $target => $content ) {
			$path = $state['theme_dir'] . '/' . $target;
			// A file of the same name that is not this import's stays, and so does functions.php.
			if ( 'functions.php' !== $target && ( isset( $written[ $target ] ) || ( file_exists( $path ) && empty( $state['args']['overwrite'] ) && self::file_hash( $path ) !== hash( 'sha256', $content ) ) ) ) {
				return true;
			}
		}
		// The parts come first: functions.php loads them.
		foreach ( array_reverse( $files, true ) as $target => $content ) {
			if ( ! self::safe_destination( $state['theme_dir'], $target ) ) {
				return new WP_Error( 'unsafe_destination_path' );
			}
			Static_Site_Importer_Persistence_Journal::journal_file( $state, $state['theme_dir'] . '/' . $target );
			$result = self::write_file(
				$state['theme_dir'],
				array(
					'target_path' => $target,
					'source_path' => 'static-site-importer/' . $target,
					'payload'     => array(
						'encoding' => 'utf8',
						'data'     => $content,
					),
				),
				null,
				null,
				$state['runtime_asset_tokens'] ?? array()
			);
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			if ( 'functions.php' === $target ) {
				$state['applied']['files'][ $applied ] = array_intersect_key( $result, array_flip( array( 'hash', 'payload_hash' ) ) ) + $state['applied']['files'][ $applied ];
				continue;
			}
			$state['applied']['files'][] = $result + array( 'producer' => 'static-site-importer' ) + array_intersect_key( $state['applied']['files'][ $applied ], array( 'publication' => true ) );
		}
		return true;
	}

	/** Name the materialize timing step one theme write belongs to. */
	private static function theme_write_step( array $write ): string {
		$target = (string) ( $write['target_path'] ?? '' );
		if ( 'theme.json' === $target || ( str_starts_with( $target, 'styles/' ) && str_ends_with( $target, '.json' ) ) ) {
			return 'materialize.global_styles';
		}
		if ( str_starts_with( $target, 'templates/' ) || str_starts_with( $target, 'parts/' ) ) {
			return 'materialize.templates';
		}
		return 'theme_asset' === ( $write['kind'] ?? '' ) ? 'materialize.theme_assets' : 'materialize.theme_files';
	}

	/**
	 * Apply activation and site-wide settings only for a destination that permits it.
	 *
	 * @param array<array-key,mixed> $state Journaled materialization state.
	 * @param array<array-key,mixed> $destination Effective destination used for theme writes.
	 * @return array<string,mixed>|null Terminal receipt, or null to continue.
	 */
	private static function activate_materialized_theme( array &$state, array $destination ): ?array {
		Static_Site_Importer_Materialize_Timings::enter( 'materialize.activation' );
		$args = $state['args'];
		// Activation is a destination right, not a caller preference: an import
		// into a theme the site already runs must never switch the active theme.
		if ( ! empty( $args['activate'] ) && ! Static_Site_Importer_Import_Destination::permits_activation( $destination ) ) {
			return self::failed_receipt( $state, 'destination_forbids_theme_activation' );
		}
		if ( ! empty( $args['activate'] ) ) {
			Static_Site_Importer_Persistence_Journal::journal_runtime( $state );
			foreach ( $state['resolved']['operations'] as $operation ) {
				if ( in_array( $operation['kind'], array( 'create_page', 'site_reading' ), true ) ) {
					continue;
				}
				$result = self::apply_operation( $operation, $state['page_ids'], $args );
				if ( is_wp_error( $result ) ) {
					return self::failed_receipt( $state, $result->get_error_code() );
				}
				$state['applied']['operations'][] = $result;
			}
			switch_theme( $state['theme']['slug'] );
			if ( ! self::active_theme_matches( $state['theme']['slug'] ) ) {
				return self::failed_receipt( $state, 'activate_theme_not_applied' );
			}
			$state['applied']['operations'][] = array(
				'kind'       => 'activate_theme',
				'theme_slug' => $state['theme']['slug'],
			);
			if ( self::injected_failure( $args, 'after_activation' ) ) {
				return self::failed_receipt( $state, 'injected_after_activation_failure' );
			}
			Static_Site_Importer_Materialize_Timings::enter( 'materialize.site_identity' );
			$identity = Static_Site_Importer_Media_Library_Materializer::materialize_identity( $state );
			if ( is_wp_error( $identity ) ) {
				return self::failed_receipt_from_error( $state, $identity );
			}
			$state['applied']['site_identity']  = $identity;
			$materialize_consent                = Static_Site_Importer_Entity_Materializer_Registry::operation( 'materialize_consent_banner' );
			$state['applied']['consent_banner'] = null !== $materialize_consent ? $materialize_consent( $state ) : array();
			// Site identity: the source document language becomes the WPLANG
			// owner through the core language-pack path. Never fails; a pack
			// that cannot be installed keeps the site default and records an
			// owner-handoff decision.
			$state['applied']['site_language'] = Static_Site_Importer_Site_Language::materialize_site_language( $state );
			// A provider created its pages before the language was known.
			$translate_pages = Static_Site_Importer_Entity_Materializer_Registry::operation( 'translate_provider_pages' );
			if ( null !== $translate_pages && 'applied' === $state['applied']['site_language']['status'] ) {
				$state['applied']['site_language']['page_titles'] = $translate_pages( $state, $state['applied']['site_language']['locale'] );
			}
			if ( ! isset( $args['disable_smilies'] ) || false !== (bool) $args['disable_smilies'] ) {
				if ( ! self::write_option( 'use_smilies', false ) ) {
					return self::failed_receipt( $state, 'disable_smilies_not_applied' );
				}
				$state['applied']['runtime_policy']['disable_smilies'] = true;
				if ( self::injected_failure( $args, 'after_use_smilies' ) ) {
					return self::failed_receipt( $state, 'injected_after_use_smilies_failure' );
				}
			}
			$disable_engagement = Static_Site_Importer_Entity_Materializer_Registry::operation( 'disable_engagement_buttons' );
			if ( null !== $disable_engagement && ( ! isset( $args['disable_engagement_buttons'] ) || false !== (bool) $args['disable_engagement_buttons'] ) ) {
				if ( ! $disable_engagement() ) {
					return self::failed_receipt( $state, 'disable_engagement_buttons_not_applied' );
				}
				$state['applied']['runtime_policy']['disable_engagement_buttons'] = true;
			}
			if ( '' !== trim( (string) ( $args['site_title'] ?? '' ) ) ) {
				$title = sanitize_text_field( (string) $args['site_title'] );
				if ( ! self::write_option( 'blogname', $title ) ) {
					return self::failed_receipt( $state, 'site_title_not_applied' );
				}
				$state['applied']['operations'][] = array( 'kind' => 'site_title' );
				if ( self::injected_failure( $args, 'after_blogname' ) ) {
					return self::failed_receipt( $state, 'injected_after_blogname_failure' );
				}
			}
		}
		return null;
	}

	/**
	 * Finish runtime policy and output checks before issuing the completed receipt.
	 *
	 * @param array<array-key,mixed> $state             Journaled materialization state.
	 * @param bool                   $projects_manifest Whether the caller publishes the full manifest before commit.
	 * @return array<string,mixed> Terminal receipt.
	 */
	private static function finalize_materialization( array &$state, bool $projects_manifest ): array {
		Static_Site_Importer_Materialize_Timings::enter( 'materialize.finalization' );
		$args   = $state['args'];
		$early  = $state['applied']['runtime_policy']['remove_default_content'] ?? null;
		$report = ! empty( $args['remove_default_content'] )
			? Static_Site_Importer_Default_Content::remove( $state['default_content'] )
			: array(
				'status'  => 'skipped',
				'reason'  => 'disabled',
				'removed' => array(
					'posts'    => array(),
					'comments' => array(),
				),
				'skipped' => array(),
			);

		if ( null !== $early ) {
			$report['removed']['posts'] = array_merge( $early['removed']['posts'], $report['removed']['posts'] );
			$report['skipped']          = array_merge( $early['skipped'], $report['skipped'] );
			if ( 'partial' === $early['status'] ) {
				$report['status'] = 'partial';
			}
		}
		$state['applied']['runtime_policy']['remove_default_content'] = $report;

		// The composed artifact identity is recorded in a site option so a
		// fleet can be queried without parsing generated file headers. The
		// same identity is stamped into the theme/plugin headers that survive
		// this import; both remain readable after SSI itself is removed.
		$artifact_provenance = isset( $args['artifact_provenance'] ) && is_array( $args['artifact_provenance'] ) ? $args['artifact_provenance'] : array();
		if ( array() !== $artifact_provenance && Static_Site_Importer_Build_Provenance::valid_artifact_provenance( $artifact_provenance ) ) {
			Static_Site_Importer_Build_Provenance::record_artifact_identity( Static_Site_Importer_Build_Provenance::describe_artifact( $artifact_provenance ) );
		}

		// Later content rewrites (route links, overlays) went through
		// wp_update_post(), which stamps post_modified; declared dates win last.
		foreach ( $state['ordered_pages'] as $page ) {
			$post_id = (int) ( $state['source_ids'][ (string) ( $page['source_path'] ?? '' ) ] ?? 0 );
			if ( $post_id > 0 && empty( $page['skip_materialization'] ) ) {
				$modified = self::write_declared_modified_date( $post_id, $page );
				if ( is_wp_error( $modified ) ) {
					return self::failed_receipt_from_error( $state, $modified );
				}
			}
		}

		Static_Site_Importer_Materialize_Timings::enter( 'materialize.output_verification' );
		$references = self::validate_output_references( $state );
		if ( is_wp_error( $references ) ) {
			return self::failed_receipt_from_error( $state, $references );
		}
		foreach ( self::build_host_theme_files( $state ) as $target ) {
			$state['diagnostics'][] = array(
				'reason_code' => 'theme_file_build_host_reference',
				'severity'    => 'error',
				'source_path' => $target,
				'detail'      => 'Theme file ' . $target . ' references this site\'s own URL. Export rewrites URLs only in the database, so the theme would point back at the build host.',
			);
		}
		// Receipt-only materialization has no public report projection. Record
		// ownership without replacing a previous source-of-truth manifest.
		if ( ! $projects_manifest && Static_Site_Importer_Import_Destination::GENERATED_THEME === ( $state['destination']['mode'] ?? '' ) && is_dir( $state['theme_dir'] ) ) {
			$target = Static_Site_Importer_Import_Destination::MANIFEST_FILE;
			$path   = $state['theme_dir'] . '/' . $target;
			if ( ! self::safe_destination( $state['theme_dir'], $target ) || is_dir( $path ) ) {
				return self::failed_receipt( $state, 'unsafe_destination_path' );
			}
			if ( ! file_exists( $path ) ) {
				Static_Site_Importer_Persistence_Journal::journal_file( $state, $path );
				$manifest = self::write_file(
					$state['theme_dir'],
					array(
						'target_path' => $target,
						'source_path' => $target,
						'payload'     => array(
							'encoding' => 'utf-8',
							'data'     => wp_json_encode( array( 'schema' => Static_Site_Importer_Import_Destination::MANIFEST_SCHEMA ) ) . "\n",
						),
					)
				);
				if ( is_wp_error( $manifest ) ) {
					return self::failed_receipt_from_error( $state, $manifest );
				}
			}
		}
		$state['deferred_media']         = Static_Site_Importer_Deferred_Media_Stage::register( $state );
		$state['route_content_evidence'] = self::observe_imported_routes( $state );
		return Static_Site_Importer_Site_Plan_Receipt::receipt( 'completed', $state );
	}

	/** Record what WordPress saved and serves after all route and theme writes. */
	private static function observe_imported_routes( array $state ): array {
		$rows     = array();
		$targets  = array();
		$excluded = array();
		$written  = array_column( $state['applied']['posts'], 'id', 'source_path' );
		foreach ( $state['ordered_pages'] as $page ) {
			$source = (string) ( $page['source_path'] ?? '' );
			if ( '' === $source ) {
				continue;
			}
			$source_path = Static_Site_Importer_Source_Route::public_source_route( $source );
			if ( ! empty( $page['synthetic'] ) || ( ! empty( $page['skip_materialization'] ) && empty( $page['provider_owned'] ) ) ) {
				$excluded[] = $source_path;
				continue;
			}
			$id    = (int) ( $written[ $source ] ?? 0 );
			$route = (string) ( $page['route']['path'] ?? '' );
			if ( ! isset( $state['args']['page_routes'][ $source ] ) &&
				( 'post' === ( $page['post_type'] ?? 'page' ) || ! empty( $page['serve_source_route'] ) ) ) {
				$route = Static_Site_Importer_Route_Link_Rewriter::normalized_route_path(
					'/' . Static_Site_Importer_Source_Route::public_source_route( $source )
				);
			}
			// A committed whole-page provider destination is admitted as published.
			$expected  = (string) ( $state['args']['post_status'] ??
				( ! empty( $page['provider_owned'] ) ? 'publish' : ( $page['materialized_post_status'] ?? 'publish' ) ) );
			$target    = array(
				'source_path' => $source_path,
				'route'       => $route,
				'post_id'     => $id,
			);
			$targets[] = $target;
			$saved     = $id > 0 ? get_post( $id ) : null;
			$row       = $target + array(
				'expected_status'         => $expected,
				'saved_status'            => $saved instanceof WP_Post ? $saved->post_status : null,
				'permalink_path'          => null,
				'expected_permalink_path' => null,
				'resolved_post_id'        => null,
				'status'                  => 'evidence_gap',
				'reason'                  => 'missing_saved_post',
			);
			if ( $saved instanceof WP_Post ) {
				$row = self::observe_saved_route( $row, $page, $saved, $state );
			}
			$rows[] = $row;
		}
		return array(
			'route_count'           => count( $targets ),
			'targets'               => $targets,
			'excluded_source_paths' => $excluded,
			'routes'                => $rows,
		);
	}

	/** An intentional non-public record has stored route identity, not a public URL. */
	private static function observe_saved_route( array $row, array $page, WP_Post $saved, array $state ): array {
		if ( '' === $saved->post_status || '' === $row['route'] ) {
			$row['reason'] = '' === $saved->post_status ? 'missing_saved_status' : 'missing_intended_route';
			return $row;
		}
		if ( $row['expected_status'] !== $saved->post_status ) {
			$row['status'] = 'hard_failure';
			$row['reason'] = 'status_mismatch';
			return $row;
		}
		if ( 'publish' !== $saved->post_status ) {
			$parent_source = $page['parent_source_path'] ?? '';
			$parent_id     = (int) ( $page['chosen_parent_id'] ?? $state['source_ids'][ $parent_source ] ?? 0 );
			$matches       = $saved->post_name === $page['slug'] && (int) $saved->post_parent === $parent_id;
			$row['status'] = $matches ? 'pass' : 'hard_failure';
			$row['reason'] = $matches ? '' : 'stored_route_mismatch';
			return $row;
		}

		if ( ! function_exists( 'url_to_postid' ) ) {
			$row['reason'] = 'missing_route_resolver';
			return $row;
		}
		$url       = home_url( $row['route'] );
		$expected  = wp_parse_url( $url );
		$permalink = wp_parse_url( (string) get_permalink( $saved ) );
		if ( empty( $permalink['host'] ) || ! is_array( $expected ) ) {
			$row['reason'] = 'missing_permalink';
			return $row;
		}
		$row['expected_permalink_path'] = Static_Site_Importer_Route_Link_Rewriter::normalized_route_path( rawurldecode( $expected['path'] ?? '/' ) );
		$row['permalink_path']          = Static_Site_Importer_Route_Link_Rewriter::normalized_route_path( rawurldecode( $permalink['path'] ?? '/' ) );
		$same_url                       = $row['expected_permalink_path'] === $row['permalink_path'] &&
			( $expected['host'] ?? '' ) === $permalink['host'] &&
			( $expected['port'] ?? null ) === ( $permalink['port'] ?? null );
		$row['resolved_post_id']        = $same_url ? (int) url_to_postid( $url ) : 0;
		$resolves_to_post               = (int) $saved->ID === $row['resolved_post_id'];
		$row['status']                  = $resolves_to_post ? 'pass' : 'hard_failure';
		$row['reason']                  = $resolves_to_post ? '' : ( $same_url ? 'route_target_mismatch' : 'permalink_mismatch' );
		return $row;
	}

	/** Apply only a complete provider proof; otherwise normal page writes proceed. */
	private static function apply_whole_page_handoffs( array &$state ) {
		// Admit identities and unique destinations before writing any provider post.
		$results              = isset( $state['args']['whole_page_provider_results'] ) && is_array( $state['args']['whole_page_provider_results'] ) ? $state['args']['whole_page_provider_results'] : array();
		$validated            = Static_Site_Importer_Whole_Page_Handoff::admit( $state['ordered_pages'], $results );
		$state['diagnostics'] = array_merge( $state['diagnostics'], $validated['diagnostics'] );
		if ( ! empty( $validated['diagnostics'] ) && ! empty( $results ) ) {
			return new WP_Error( 'whole_page_claim_unproven', 'The provider did not prove canonical source-page ownership.' );
		}
		foreach ( $validated['claims'] as $source => $claim ) {
			$page        = $claim['page'];
			$existing    = (int) ( $page['planned_existing_id'] ?? 0 );
			$destination = (int) $claim['post_id'];
			$occupied    = Static_Site_Importer_Route_Occupant::find( $claim['route'], array( 'page', 'post' ) );
			if ( $occupied && (int) $occupied->ID !== $destination && (int) $occupied->ID !== $existing && 'publish' === $occupied->post_status ) {
				return new WP_Error( 'whole_page_source_route_occupied', 'An unrelated published post occupies the source route.' );
			}
			if ( $existing > 0 && $existing !== $destination ) {
				$post = function_exists( 'get_post' ) ? get_post( $existing ) : null;
				if ( ! $post || (string) get_post_meta( $existing, self::RECONCILIATION_META_KEY, true ) !== $page['reconciliation_identity'] ) {
					return new WP_Error( 'whole_page_source_route_occupied', 'An unrelated post occupies the source route.' );
				}
				Static_Site_Importer_Persistence_Journal::journal_post( $state, $page );
				if ( is_wp_error(
					wp_update_post(
						array(
							'ID'          => $existing,
							'post_status' => 'draft',
						),
						true
					)
				) ) {
					return new WP_Error( 'whole_page_source_page_update_failed' );
				}
				$state['applied']['posts'][] = array(
					'id'                      => $existing,
					'source_path'             => $source,
					'reconciliation_identity' => $page['reconciliation_identity'],
				);
				delete_post_meta( $existing, self::RECONCILIATION_META_KEY );
				delete_post_meta( $existing, self::PRODUCER_RECONCILIATION_META_KEY );
			}
			Static_Site_Importer_Persistence_Journal::journal_post(
				$state,
				array(
					'planned_existing_id' => $destination,
					'source_path'         => $source,
				)
			);
			$route_key = Static_Site_Importer_Source_Route::META_KEY;
			delete_post_meta( $destination, $route_key );
			$aliases = array_merge( array( ltrim( $claim['route'], '/' ), Static_Site_Importer_Source_Route::public_source_route( $source ) ), $state['source_route_aliases'][ $source ] ?? array() );
			foreach ( array_unique( $aliases ) as $alias ) {
				if ( '' !== $alias && ! self::add_post_meta_value( $destination, $route_key, $alias ) ) {
					return new WP_Error( 'whole_page_destination_route_metadata_failed' );
				}
			}
			if ( 'template' !== ( $claim['result']['document_destination'] ?? '' ) ) {
				// The importer owns the final document after Media Library resolution.
				// Provider seeding establishes the destination, not a second snapshot.
				$saved = wp_update_post(
					array(
						'ID'           => $destination,
						'post_content' => wp_slash( (string) ( $page['materialized_block_markup'] ?? $page['resolved_block_markup'] ?? '' ) ),
					),
					true
				);
				if ( is_wp_error( $saved ) ) {
					return $saved;
				}
				$proof = Static_Site_Importer_Whole_Page_Handoff::validate( array( $page ), array( $claim['result'] ) );
				if ( ! empty( $proof['diagnostics'] ) ) {
					return new WP_Error( 'whole_page_claim_unproven', 'The final provider document did not persist unchanged.' );
				}
			}
			$page['product_data'] = $claim['result']['product_data'] ?? array();
			$persisted_markup     = 'template' === ( $claim['result']['document_destination'] ?? '' ) ? Static_Site_Importer_Template_Writer::write_whole_page_template( $state, $destination, $source, $page ) : get_post_field( 'post_content', $destination );
			if ( is_wp_error( $persisted_markup ) ) {
				return $persisted_markup;
			}
			if ( ! is_string( $persisted_markup ) ) {
				return new WP_Error( 'whole_page_destination_content_unavailable', 'The committed provider document could not be read.' );
			}
			$provenance     = array(
				'schema'                  => 'static-site-importer/page-provenance/v1',
				'import_run_id'           => $state['args']['import_run_id'] ?? '',
				'source_path'             => $source,
				'reconciliation_identity' => $page['reconciliation_identity'],
				'content_hash'            => hash( 'sha256', $persisted_markup ),
			);
			$document_title = Static_Site_Importer_Route_Document_Metadata::title_from_page( $page );
			if ( '' !== $document_title ) {
				$provenance['document_title'] = $document_title;
			}
			if ( ! self::write_post_meta( $destination, self::RECONCILIATION_META_KEY, $page['reconciliation_identity'] ) || ! self::write_post_meta( $destination, self::PRODUCER_RECONCILIATION_META_KEY, $page['reconciliation_identity'] ) || ! self::write_post_meta( $destination, '_static_site_importer_provenance', (string) wp_json_encode( $provenance ) ) ) {
				return new WP_Error( 'whole_page_destination_provenance_failed' );
			}
			$state['applied']['posts'][] = array(
				'id'                      => $destination,
				'source_path'             => $source,
				'reconciliation_identity' => $page['reconciliation_identity'],
			);
			self::complete_entity_bindings( $state, $source, $persisted_markup, array( 'post_id' => $destination ) );
			foreach ( $claim['result']['theme_template_aliases'] ?? array() as $target => $template ) {
				$state['handoff_template_aliases'][ $target ] = $template;
			}
			$page['skip_materialization']                          = true;
			$page['provider_owned']                                = true;
			$page['provider_featured_image_target_path']           = (string) ( $claim['result']['featured_image_target_path'] ?? '' );
			$page['planned_existing_id']                           = $destination;
			$page['post_type']                                     = get_post_type( $destination );
			$state['source_ids'][ $source ]                        = $destination;
			$state['page_ids'][ $page['reconciliation_identity'] ] = $destination;
			foreach ( $state['ordered_pages'] as &$ordered ) {
				if ( (string) ( $ordered['source_path'] ?? '' ) === $source ) {
					$ordered = $page;
					break; }
			}
			unset( $ordered );
		}
		self::skip_orphaned_synthetic_parents( $state );
		$share = Static_Site_Importer_Entity_Materializer_Registry::operation( 'share_page_templates' );
		return null === $share ? true : $share( $state );
	}

	/** Skip synthetic hierarchy pages that no longer have a live descendant. */
	private static function skip_orphaned_synthetic_parents( array &$state ): void {
		$live_descendants = array();
		foreach ( array_reverse( array_keys( $state['ordered_pages'] ) ) as $index ) {
			$page   = $state['ordered_pages'][ $index ];
			$source = (string) $page['source_path'];
			if ( ! empty( $page['synthetic'] ) && empty( $live_descendants[ $source ] ) ) {
				$state['ordered_pages'][ $index ]['skip_materialization'] = true;
				continue;
			}
			if ( empty( $page['skip_materialization'] ) || ! empty( $live_descendants[ $source ] ) ) {
				$parent = (string) ( $page['parent_source_path'] ?? '' );
				if ( '' !== $parent ) {
					$live_descendants[ $parent ] = true;
				}
			}
		}
	}

	/**
	 * The document that serves a materialized page: its template when a provider
	 * post keeps its own content, otherwise the page post's content.
	 *
	 * @param array<mixed>        $state Materialization state.
	 * @param array<string,mixed> $page  Ordered page.
	 */
	public static function served_document( array $state, array $page ): ?string {
		if ( isset( $page['served_template'] ) ) {
			$content = file_get_contents( $state['theme_dir'] . '/' . $page['served_template'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads the importer-written local template.
			return is_string( $content ) ? $content : null;
		}
		$post_id = (int) ( $state['source_ids'][ (string) ( $page['source_path'] ?? '' ) ] ?? 0 );
		$content = $post_id > 0 && function_exists( 'get_post_field' ) ? get_post_field( 'post_content', $post_id ) : null;
		return is_string( $content ) ? $content : null;
	}

	/**
	 * Persist a rewritten serving document and keep its provenance hash current.
	 *
	 * @param array<mixed>        $state        Materialization state.
	 * @param array<string,mixed> $page         Ordered page.
	 * @param string              $failure_code Caller's error code for a provenance write failure.
	 * @return true|WP_Error
	 */
	public static function write_served_document( array &$state, array $page, string $content, string $failure_code = 'served_document_provenance_failed' ) {
		$post_id = (int) ( $state['source_ids'][ (string) ( $page['source_path'] ?? '' ) ] ?? 0 );
		if ( isset( $page['served_template'] ) ) {
			$written = self::write_file(
				$state['theme_dir'],
				array(
					'target_path' => $page['served_template'],
					'source_path' => (string) $page['source_path'],
					'payload'     => array(
						'encoding' => 'utf8',
						'data'     => $content,
					),
				),
				null,
				null,
				$state['runtime_asset_tokens'] ?? array()
			);
			if ( is_wp_error( $written ) ) {
				return $written;
			}
		} else {
			$updated = wp_update_post(
				array(
					'ID'           => $post_id,
					'post_content' => wp_slash( $content ),
				),
				true
			);
			if ( is_wp_error( $updated ) ) {
				return $updated;
			}
		}
		$provenance = json_decode( (string) get_post_meta( $post_id, '_static_site_importer_provenance', true ), true );
		if ( is_array( $provenance ) ) {
			$provenance['content_hash'] = hash( 'sha256', $content );
			if ( ! self::write_post_meta( $post_id, '_static_site_importer_provenance', (string) wp_json_encode( $provenance ) ) ) {
				// ssi-error-class: operational
				return new WP_Error( $failure_code, 'Materialized page provenance could not be updated.', array( 'source_path' => $page['source_path'] ?? '' ) );
			}
		}
		return true;
	}

	/**
	 * Materialize a plan page or post.
	 *
	 * @param array<string,mixed>            $page          Resolved plan page.
	 * @param array<string,int>              $source_ids    Materialized IDs by source path.
	 * @param string                         $import_run_id Import run identifier.
	 * @param array<int,array<string,mixed>> $diagnostics   Materialization diagnostics.
	 */
	public static function materialize_page( array $page, array $source_ids, string $import_run_id = '', array &$diagnostics = array() ) {
		$post_type = sanitize_key( (string) ( $page['post_type'] ?? 'page' ) );
		if ( ! self::is_valid_post_type( $post_type ) ) {
			$diagnostics[] = Static_Site_Importer_Document_Type_Classifier::unsupported_type_diagnostic( $page, $post_type );
			$post_type     = 'page';
		}
		// Pages keep the plan's canonical route ancestry as post_parent, resolved
		// from this run's source ids or a previously materialized run (batch
		// re-imports). Posts must not carry the synthetic page ancestor: their
		// permalink comes from the site post permalink structure, so carrying it
		// would materialize them at a page-shaped path, not the plan route.
		if ( 'page' === $post_type ) {
			$parent = '' === $page['parent_source_path'] ? 0 : ( $source_ids[ $page['parent_source_path'] ] ?? Static_Site_Importer_Site_Plan_Preparation::existing_source_page_id( $page['parent_source_path'], $import_run_id ) );
			if ( $parent <= 0 && '' !== $page['parent_source_path'] ) {
				return new WP_Error(
					'missing_parent_page',
					'The parent route has not been materialized by this import run.',
					array(
						'source_path'        => $page['source_path'],
						'parent_source_path' => $page['parent_source_path'],
					)
				);
			}
		} else {
			$parent = 0;
		}
		$user_id     = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		$post        = array(
			'ID'           => (int) ( $page['planned_existing_id'] ?? 0 ),
			'post_author'  => $page['materialized_post_author'] ?? ( $user_id > 0 ? $user_id : 1 ),
			'post_type'    => $post_type,
			'post_status'  => (string) ( $page['materialized_post_status'] ?? 'publish' ),
			'post_title'   => (string) $page['title'],
			'post_name'    => (string) $page['slug'],
			'post_parent'  => $page['chosen_parent_id'] ?? $parent,
			'post_content' => wp_slash( (string) ( $page['materialized_block_markup'] ?? $page['resolved_block_markup'] ) ),
		);
		$description = Static_Site_Importer_Route_Head_Metadata::description_from_page( $page );
		if ( '' !== $description ) {
			$post['post_excerpt'] = wp_slash( $description );
		} elseif ( array_key_exists( 'excerpt', $page['metadata'] ?? array() ) ) {
			if ( ! is_string( $page['metadata']['excerpt'] ) ) {
				return new WP_Error( 'invalid_source_excerpt', 'The source-backed post excerpt must be a string.' );
			}
			$post['post_excerpt'] = wp_slash( $page['metadata']['excerpt'] );
		}
		if ( array_key_exists( 'post_meta', $page['metadata'] ?? array() ) ) {
			$fields = $page['metadata']['post_meta'];
			if ( ! is_array( $fields ) ) {
				return new WP_Error( 'invalid_source_post_meta', 'Source-backed post fields must be a string map.' );
			}
			foreach ( $fields as $key => $value ) {
				if ( ! is_string( $key ) || '' === $key || ! is_string( $value ) ) {
					return new WP_Error( 'invalid_source_post_meta', 'Source-backed post fields must be a string map.' );
				}
				// Core unslashes meta keys, but wp_slash() only slashes the values.
				if ( ! in_array( $key, array( '_wp_page_template', self::PRODUCER_RECONCILIATION_META_KEY ), true ) && ! str_starts_with( $key, '_static_site_importer_' ) && is_protected_meta( wp_unslash( $key ), 'post' ) ) {
					$diagnostics[] = array(
						'reason_code'   => 'protected_plan_post_meta_dropped',
						'source_path'   => (string) ( $page['source_path'] ?? '' ),
						'post_meta_key' => $key,
					);
					unset( $fields[ $key ] );
				}
			}
			$post['meta_input'] = wp_slash( $fields );
		}
		// The plan owns the template assignment, including the absence of one.
		// Explicitly pass page_template as well as meta_input so core cannot
		// carry a previous theme's assignment into this update. journal_post()
		// already snapshots this owned meta for receipt rollback.
		$post['meta_input']['_wp_page_template'] ??= 'default';
		$post['page_template']                     = $post['meta_input']['_wp_page_template'];
		// A captured document was already public, so a detected date after this
		// import is not its publication date (e.g. an event's date in its URL).
		// Persisting it would make WordPress schedule the post instead of
		// publishing it; leave such a post dated by WordPress.
		if ( ! empty( $page['metadata']['detected_date'] ) && (string) $page['metadata']['detected_date'] <= gmdate( 'Y-m-d H:i:s' ) ) {
			// The classifier emits UTC; post_date_gmt stores that absolute value.
			// When the source stated the same instant with its own offset, that
			// wall-clock time is the post_date its permalinks use. Otherwise
			// wp_insert_post derives post_date from the configured timezone.
			// Only dated documents set the date at all.
			$post['post_date_gmt'] = (string) $page['metadata']['detected_date'];
			$local_date            = Static_Site_Importer_Document_Type_Classifier::local_date( $page, $post['post_date_gmt'] );
			if ( null !== $local_date ) {
				$post['post_date'] = $local_date;
			}
		}
		$id = wp_insert_post( $post, true );
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		$modified = self::write_declared_modified_date( (int) $id, $page );
		if ( is_wp_error( $modified ) ) {
			return $modified;
		}
		return (int) $id;
	}

	/**
	 * Persist a producer-declared modification instant (`modified_timestamp`).
	 *
	 * Core stamps post_modified on every insert or update, so the declared
	 * value is written after the insert and again after the last content
	 * rewrite. The post was journaled before its insert, so rollback restores
	 * or deletes it with this write included.
	 *
	 * @param array<string,mixed> $page Plan page row.
	 * @return true|WP_Error
	 */
	private static function write_declared_modified_date( int $id, array $page ) {
		$declared = $page['modified_timestamp'] ?? null;
		if ( ! is_string( $declared ) || 1 !== preg_match( '/^(\d{4}-\d{2}-\d{2})T(\d{2}:\d{2}:\d{2})Z$/', $declared, $match ) ) {
			return true;
		}
		$gmt = $match[1] . ' ' . $match[2];
		// A captured document was already public: a future instant is not its edit.
		if ( $gmt > gmdate( 'Y-m-d H:i:s' ) ) {
			return true;
		}
		global $wpdb;
		$local = get_date_from_gmt( $gmt );
		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Core offers no API that keeps a declared post_modified; the cache is cleaned below.
			$wpdb->posts,
			array(
				'post_modified'     => $local,
				'post_modified_gmt' => $gmt,
			),
			array( 'ID' => $id )
		);
		clean_post_cache( $id );
		$stored = get_post( $id );
		if ( ! $stored || $stored->post_modified_gmt !== $gmt ) {
			// ssi-error-class: operational
			return new WP_Error( 'materialization_post_modified_write_failed', 'The declared modification date could not be persisted.', array( 'source_path' => $page['source_path'] ?? '' ) );
		}
		return true;
	}

	/** Persist and verify importer-owned post metadata. */
	public static function write_post_meta( int $id, string $key, string $value ): bool {
		update_post_meta( $id, $key, wp_slash( $value ) );
		return metadata_exists( 'post', $id, $key ) && (string) get_post_meta( $id, $key, true ) === $value;
	}

	/** Append and verify an additional importer-owned post metadata value. */
	public static function add_post_meta_value( int $id, string $key, string $value ): bool {
		if ( ! function_exists( 'add_post_meta' ) ) {
			return false;
		}
		add_post_meta( $id, $key, wp_slash( $value ) );
		$values = get_post_meta( $id, $key, false );

		return is_array( $values ) && in_array( $value, array_map( 'strval', $values ), true );
	}

	/**
	 * Resolve internal routes once, after WordPress has assigned every destination.
	 * Links are stored root-relative so they survive a change of host.
	 */
	public static function rewrite_materialized_route_links( array &$state ) {
		$routes       = array();
		$panel_blocks = is_array( $state['args']['panel_block_names'] ?? null ) ? array_values( array_filter( $state['args']['panel_block_names'], 'is_string' ) ) : array();
		foreach ( $state['ordered_pages'] as $page ) {
			$source_path  = (string) ( $page['source_path'] ?? '' );
			$source_route = Static_Site_Importer_Route_Link_Rewriter::normalized_route_path( '/' . Static_Site_Importer_Source_Route::public_source_route( $source_path ) );
			$route        = Static_Site_Importer_Route_Link_Rewriter::normalized_route_path( (string) ( $page['route']['path'] ?? '' ) );
			$post_id      = (int) ( $state['source_ids'][ $source_path ] ?? 0 );
			$post_type    = sanitize_key( (string) ( $page['post_type'] ?? 'page' ) );
			if ( ! self::is_valid_post_type( $post_type ) ) {
				$post_type = 'page';
			}
			if ( false === ( $page['selected'] ?? true ) ) {
				$occupant                = Static_Site_Importer_Route_Occupant::find( $route, $post_type );
				$reference               = $occupant ? wp_make_link_relative( get_permalink( $occupant ) ) : $page['route']['path'];
				$routes[ $route ]        = $reference;
				$routes[ $source_route ] = $reference;
				$routes[ Static_Site_Importer_Route_Link_Rewriter::normalized_route_path( '/' . $source_path ) ]                = $reference;
				$routes[ Static_Site_Importer_Route_Link_Rewriter::normalized_route_path( $page['original_route'] ?? $route ) ] = $reference;
				continue;
			}
			if ( '' !== $route && $post_id > 0 ) {
				$reference        = wp_make_link_relative( (string) get_permalink( $post_id ) );
				$routes[ $route ] = $reference;
				if ( isset( $page['original_route'] ) ) {
					$routes[ Static_Site_Importer_Route_Link_Rewriter::normalized_route_path( $page['original_route'] ) ] = $reference;
				}
				// Links name the source file (`about.html`) or its public route (`/about`).
				$routes[ $source_route ] = $reference;
				$routes[ Static_Site_Importer_Route_Link_Rewriter::normalized_route_path( '/' . $source_path ) ] = $reference;
				foreach ( $state['source_route_aliases'][ $source_path ] ?? array() as $alias ) {
					$routes[ Static_Site_Importer_Route_Link_Rewriter::normalized_route_path( '/' . ltrim( $alias, '/' ) ) ] = $reference;
				}
			}
		}
		foreach ( $state['applied']['taxonomy_entities'] ?? array() as $entity ) {
			$source_route = Static_Site_Importer_Route_Link_Rewriter::normalized_route_path( (string) ( $entity['archive_route'] ?? '' ) );
			$term_id      = (int) ( $entity['term_id'] ?? 0 );
			$taxonomy     = (string) ( $entity['taxonomy'] ?? '' );
			if ( '' !== $source_route && $term_id > 0 && in_array( $taxonomy, array( 'category', 'post_tag' ), true ) ) {
				$link = get_term_link( $term_id, $taxonomy );
				if ( ! is_wp_error( $link ) ) {
					$routes[ $source_route ] = wp_make_link_relative( $link );
				}
			}
		}
		// Only date archive routes accepted at write time are served by the runtime.
		foreach ( array_keys( (array) get_option( 'static_site_importer_date_archive_routes', array() ) ) as $source_route ) {
			$routes[ $source_route ] = user_trailingslashit( $source_route );
		}
		$product_routes = array();
		foreach ( $state['args']['materialized_entity_reports'] ?? array() as $report ) {
			foreach ( $report['products'] ?? array() as $product ) {
				$id    = (int) ( $product['id'] ?? 0 );
				$route = Static_Site_Importer_Route_Link_Rewriter::normalized_route_path( (string) ( $product['source_route'] ?? '' ) );
				if ( $id > 0 && '' !== $route ) {
					$product_routes[ $route ] = wp_make_link_relative( (string) get_permalink( $id ) );
				}
			}
		}
		$routes += Static_Site_Importer_Entity_Materializer_Registry::filter( 'provider_listing_routes', array(), $state['args'] );
		$routes += Static_Site_Importer_Entity_Materializer_Registry::filter( 'provider_action_routes', array(), $state['args'] );
		// Products own their canonical identity even when a captured page shares it.
		$routes                                      = array_replace( $routes, $product_routes );
		$source_url                                  = self::source_origin_url( $state );
		$state['applied']['unresolved_link_targets'] = array();
		$anchors                                     = array();
		foreach ( $state['ordered_pages'] as $page ) {
			$route = Static_Site_Importer_Route_Link_Rewriter::normalized_route_path( (string) ( $page['route']['path'] ?? '' ) );
			if ( ! isset( $routes[ $route ] ) ) {
				continue;
			}
			$content = self::served_document( $state, $page );
			preg_match_all( '/\b(?:id|name)\s*=\s*["\']([^"\']*)["\']/i', (string) $content, $matches );
			$anchors[ $routes[ $route ] ] = array(
				'route' => $route,
				'ids'   => array_fill_keys( array_map( static fn( string $id ): string => html_entity_decode( $id, ENT_QUOTES, 'UTF-8' ), $matches[1] ), true ),
			);
		}

		// The site-wide banner uses the same final route identities as page links.
		if ( is_array( $state['args']['consent_banner'] ?? null ) ) {
			$unresolved                                 = array();
			$state['resolved']['consent_banner_markup'] = Static_Site_Importer_Route_Link_Rewriter::rewrite_route_references( Static_Site_Importer_Entity_Materializer_Registry::filter( 'consent_banner_markup', '', $state['args']['consent_banner'] ), $routes, $unresolved, $source_url, $product_routes );
			$source_path                                = '';
			foreach ( $state['ordered_pages'] as $page ) {
				if ( ! empty( $page['entrypoint'] ) ) {
					$source_path = (string) ( $page['source_path'] ?? '' );
					break;
				}
			}
			self::record_unresolved_targets( $state, $unresolved, array(), $source_path );
		}

		foreach ( $state['ordered_pages'] as $page ) {
			if ( ! empty( $page['skip_materialization'] ) && empty( $page['provider_owned'] ) ) {
				continue;
			}
			$source_path = (string) ( $page['source_path'] ?? '' );
			$content     = self::served_document( $state, $page );
			if ( ! is_string( $content ) ) {
				return new WP_Error( 'route_link_rewrite_failed', 'Materialized page content could not be read for route-link resolution.', array( 'source_path' => $source_path ) );
			}
			$unresolved = array();
			$fragments  = array();
			$rewritten  = Static_Site_Importer_Route_Link_Rewriter::rewrite_route_references( $content, $routes, $unresolved, $source_url, $product_routes, '/' . $source_path, $anchors, $fragments, $panel_blocks );
			self::record_unresolved_targets( $state, $unresolved, $fragments, $source_path );
			if ( $rewritten !== $content ) {
				$updated = self::write_served_document( $state, $page, $rewritten, 'route_link_rewrite_failed' );
				if ( is_wp_error( $updated ) ) {
					return $updated;
				}
			}
			foreach ( $state['applied']['runtime_declarations']['entity_bindings'] as &$binding_report ) {
				if ( ( $binding_report['source_path'] ?? '' ) === $source_path && 'completed' === ( $binding_report['status'] ?? '' ) ) {
					$binding_report['materialized_content_hash'] = hash( 'sha256', $rewritten );
				}
			}
			unset( $binding_report );
			foreach ( $state['resolved']['pages'] as &$resolved_page ) {
				if ( ( $resolved_page['source_path'] ?? '' ) === $source_path ) {
					$resolved_page['materialized_block_markup'] = $rewritten;
					break;
				}
			}
			unset( $resolved_page );
		}
		// Navigation and shared shell links also live in declared template files.
		foreach ( $state['resolved']['writes'] ?? array() as $index => $write ) {
			if ( ! in_array( $write['kind'] ?? '', array( 'theme_template', 'theme_template_part' ), true ) || 'utf8' !== ( $write['payload']['encoding'] ?? '' ) || ! is_string( $write['payload']['data'] ?? null ) ) {
				continue;
			}
			// Composed theme files already carry their overlays and were written
			// at preparation; rewrite that text so the changed bytes are written.
			$path       = $state['theme_dir'] . '/' . $write['target_path'];
			$source     = is_string( $state['composed_theme_writes'][ $path ] ?? null ) ? $state['composed_theme_writes'][ $path ] : $write['payload']['data'];
			$unresolved = array();
			$fragments  = array();
			$rewritten  = Static_Site_Importer_Route_Link_Rewriter::rewrite_route_references( $source, $routes, $unresolved, $source_url, $product_routes, '/', $anchors, $fragments, $panel_blocks );
			self::record_unresolved_targets( $state, $unresolved, $fragments, (string) $write['target_path'] );
			if ( $rewritten === $source ) {
				continue;
			}
			$state['resolved']['writes'][ $index ]['payload']['data'] = $rewritten;
			unset( $state['resolved']['writes'][ $index ]['payload_hash'] );
			if ( isset( $state['composed_theme_writes'][ $path ] ) ) {
				$state['composed_theme_writes'][ $path ] = $rewritten;
			}
		}
		// Navigation posts own their links independently of the shell referencing them.
		foreach ( $state['applied']['navigation_entities'] ?? array() as $navigation ) {
			$id      = (int) $navigation['id'];
			$content = get_post_field( 'post_content', $id );
			if ( ! is_string( $content ) ) {
				return new WP_Error( 'route_link_rewrite_failed', 'Navigation content could not be read.' );
			}
			$unresolved = array();
			$fragments  = array();
			$rewritten  = Static_Site_Importer_Route_Link_Rewriter::rewrite_route_references( $content, $routes, $unresolved, $source_url, $product_routes, '/', $anchors, $fragments, $panel_blocks );
			self::record_unresolved_targets( $state, $unresolved, $fragments, (string) $navigation['source_path'] );
			if ( $content !== $rewritten ) {
				$updated = wp_update_post(
					array(
						'ID'           => $id,
						'post_content' => wp_slash( $rewritten ),
					),
					true
				);
				if ( is_wp_error( $updated ) ) {
					return $updated;
				}
			}
		}
		// Synced patterns are page content too; an owner-edited one is left alone.
		foreach ( $state['applied']['synced_patterns'] ?? array() as $index => $pattern ) {
			$content    = 'preserved_owner_edit' === $pattern['status'] ? null : get_post_field( 'post_content', (int) $pattern['id'] );
			$unresolved = array();
			$fragments  = array();
			$rewrite    = is_string( $content ) ? Static_Site_Importer_Route_Link_Rewriter::rewrite_route_references( $content, $routes, $unresolved, $source_url, $product_routes, '/' . (string) $pattern['source_path'], $anchors, $fragments, $panel_blocks ) : null;
			self::record_unresolved_targets( $state, $unresolved, $fragments, (string) $pattern['source_path'] );
			if ( null === $rewrite || $rewrite === $content ) {
				continue;
			}
			$updated = wp_update_post(
				array(
					'ID'           => (int) $pattern['id'],
					'post_content' => wp_slash( $rewrite ),
				),
				true
			);
			if ( is_wp_error( $updated ) ) {
				return $updated;
			}
			$provenance                 = json_decode( (string) get_post_meta( (int) $pattern['id'], '_static_site_importer_provenance', true ), true );
			$provenance                 = is_array( $provenance ) ? $provenance : array();
			$persisted                  = get_post( (int) $pattern['id'] );
			$provenance['content_hash'] = hash( 'sha256', $persisted instanceof WP_Post ? $persisted->post_content : '' );
			if ( ! self::write_post_meta( (int) $pattern['id'], '_static_site_importer_provenance', (string) wp_json_encode( $provenance ) ) ) {
				return new WP_Error( 'route_link_rewrite_failed', 'Synced pattern provenance could not be updated after route-link resolution.', array( 'source_path' => $pattern['source_path'] ) );
			}
			$state['applied']['synced_patterns'][ $index ]['content_hash'] = $provenance['content_hash'];
		}

		return true;
	}

	/** @param array<int,array<string,mixed>> $operations */
	public static function front_page_reconciliation_identity( array $operations ): string {
		foreach ( $operations as $operation ) {
			if ( 'site_reading' === ( $operation['kind'] ?? null ) && is_string( $operation['front_page_reconciliation_identity'] ?? null ) ) {
				return $operation['front_page_reconciliation_identity'];
			}
		}

		return '';
	}

	/**
	 * The source site's URL: producer provenance when carried, else the import
	 * request's own http(s) source path, which every URL import records.
	 *
	 * @param array<string,mixed> $state Import state.
	 */
	public static function source_origin_url( array $state ): string {
		foreach ( array( $state['args']['artifact_provenance']['source_url'] ?? null, $state['plan']['source']['provenance'][0]['source_url'] ?? null, $state['args']['source_metadata']['source_path'] ?? null ) as $candidate ) {
			if ( is_string( $candidate ) && preg_match( '~^https?://[^/]+~i', $candidate ) ) {
				return $candidate;
			}
		}
		return '';
	}

	/** Record one repair location per distinct unresolved target. */
	private static function record_unresolved_targets( array &$state, array $routes, array $fragments, string $source_path ): void {
		$targets = array_merge( array_map( static fn( string $route ): array => array( 'route' => $route ), $routes ), $fragments );
		foreach ( $targets as $target ) {
			$key = $target['route'] . ( isset( $target['fragment'] ) ? '#' . $target['fragment'] : '' );
			if ( isset( $state['applied']['unresolved_link_targets'][ $key ] ) ) {
				continue;
			}
			$type = isset( $target['fragment'] ) ? 'unresolved_fragment_link' : 'unresolved_internal_link';
			$state['applied']['unresolved_link_targets'][ $key ] = array_merge(
				$target,
				array(
					'type'        => $type,
					'reason_code' => $type,
					'source_path' => $source_path,
				)
			);
		}
	}

	/** @param array<string,mixed> $write */
	public static function write_file( string $theme_dir, array $write, ?object $payload_reader = null, ?Closure $chunk_writer = null, array $runtime_asset_tokens = array() ) {
		$path          = $theme_dir . '/' . $write['target_path'];
		$declared_hash = self::payload_hash( $write );
		$existing      = is_file( $path ) && '' !== $declared_hash && self::file_hash( $path ) === $declared_hash ? (string) file_get_contents( $path ) : null; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Validate the reconciled output without fetching payload bytes.
		// Reconciled bytes are reused only when they are already inert.
		if ( null !== $existing && self::inert_output_bytes( $existing, (string) $write['target_path'] ) === $existing ) {
			$error = self::validate_output_content( $existing, $write['target_path'], $runtime_asset_tokens );
			if ( $error ) {
				return $error;
			}
			Static_Site_Importer_Published_File_Mode::apply_file_mode( $path );
			return array(
				'target_path'             => $write['target_path'],
				'hash'                    => self::file_hash( $path ),
				'payload_hash'            => $write['payload_hash'] ?? $declared_hash,
				'reconciliation_identity' => $write['reconciliation_identity'] ?? hash( 'sha256', $write['source_path'] . "\n" . $write['target_path'] ),
			);
		}
		$data = self::write_payload_bytes( $write, $payload_reader );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		$data = is_string( $data ) ? self::inert_output_bytes( $data, (string) $write['target_path'] ) : $data;
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		$error = self::validate_output_content( (string) $data, $write['target_path'], $runtime_asset_tokens );
		if ( $error ) {
			return $error;
		}
		if ( ! is_dir( dirname( $path ) ) && ! wp_mkdir_p( dirname( $path ) ) ) {
			return new WP_Error( 'theme_directory_create_failed' );
		}
		$temp    = tempnam( dirname( $path ), '.ssi-plan-' );
		$stream  = false !== $temp ? fopen( $temp, 'wb' ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Streams the canonical theme write into an atomic temporary file.
		$written = is_resource( $stream ) && self::write_all( $stream, $data, $chunk_writer ) && fflush( $stream ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fflush -- Flushes complete canonical write bytes before publication.
		$closed  = ! is_resource( $stream ) || fclose( $stream ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closes canonical write before atomic publication.
		$moded   = $written && $closed && Static_Site_Importer_Published_File_Mode::apply_file_mode( (string) $temp );
		if ( false === $data || false === $temp || ! $moded || ! rename( $temp, $path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Atomically materializes only complete canonical declared theme writes.
			if ( is_string( $temp ) && file_exists( $temp ) ) {
				unlink( $temp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Removes a failed temporary materialization file.
			}
			return new WP_Error( 'theme_write_failed' );
		}
		return array(
			'target_path'             => $write['target_path'],
			'hash'                    => self::file_hash( $path ),
			'payload_hash'            => $write['payload_hash'] ?? hash( 'sha256', $data ),
			'reconciliation_identity' => $write['reconciliation_identity'] ?? hash( 'sha256', $write['source_path'] . "\n" . $write['target_path'] ),
		);
	}

	/**
	 * Bytes safe to publish on the site origin at a target path.
	 *
	 * @param string $data   Bytes about to be written.
	 * @param string $target Target path relative to the destination directory.
	 * @return string|WP_Error
	 */
	public static function inert_output_bytes( string $data, string $target ) {
		require_once __DIR__ . '/class-static-site-importer-inert-asset-policy.php';
		return Static_Site_Importer_Inert_Asset_Policy::published_bytes( $data, $target );
	}

	/** Reject references with no runtime resolver; posts never receive a covered set. */
	public static function validate_output_content( string $content, string $target, array $runtime_asset_tokens = array() ): ?WP_Error {
		preg_match_all( '/\{\{wordpress-site-plan:[^}]*(?:\}\})?/', $content, $matches );
		foreach ( $matches[0] as $token ) {
			if ( str_starts_with( $token, '{{wordpress-site-plan:asset:' ) && isset( $runtime_asset_tokens[ $token ] ) ) {
				continue;
			}
			return new WP_Error(
				'materialization_reference_unresolved',
				'Unresolved site-plan reference in ' . $target . ': ' . $token,
				array(
					'target'      => $target,
					'token'       => $token,
					'diagnostics' => array(
						array(
							'reason_code' => 'materialization_reference_unresolved',
							'severity'    => 'error',
							'source_path' => $target,
							'detail'      => 'Unresolved site-plan reference ' . $token,
						),
					),
				)
			);
		}
		return null;
	}

	/**
	 * Written theme files that reference this site's own origin. Theme files
	 * travel with an exported site unchanged, so every URL in them must be
	 * portable: a token the theme runtime resolves, a relative path, or a
	 * dynamic block. Only database content is search-replaced on export.
	 *
	 * @param array<mixed> $state Materialization state.
	 * @return array<int,string> Target paths, in write order.
	 */
	public static function build_host_theme_files( array $state ): array {
		$home = function_exists( 'home_url' ) ? wp_parse_url( home_url() ) : null;
		$host = is_array( $home ) ? (string) ( $home['host'] ?? '' ) : '';
		if ( '' === $host ) {
			return array();
		}
		$origin  = preg_quote( $host . ( isset( $home['port'] ) ? ':' . $home['port'] : '' ), '~' );
		$pattern = '~(?:\\\\?/){2}' . $origin . '(?![\w.-]|:\d)~i';
		$found   = array();
		foreach ( $state['applied']['files'] ?? array() as $file ) {
			$target = (string) ( $file['target_path'] ?? '' );
			if ( isset( $found[ $target ] ) || ! in_array( strtolower( pathinfo( $target, PATHINFO_EXTENSION ) ), array( 'html', 'json', 'css', 'php', 'js' ), true ) ) {
				continue;
			}
			$content = is_file( $state['theme_dir'] . '/' . $target ) ? file_get_contents( $state['theme_dir'] . '/' . $target ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Verify journaled materialization outputs.
			if ( is_string( $content ) && 1 === preg_match( $pattern, $content ) ) {
				$found[ $target ] = $target;
			}
		}
		return array_values( $found );
	}

	/** Final invariant over persisted files and posts, including late mutations. */
	public static function validate_output_references( array $state ): ?WP_Error {
		foreach ( $state['applied']['files'] ?? array() as $file ) {
			$target  = (string) $file['target_path'];
			$content = file_get_contents( $state['theme_dir'] . '/' . $target ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Verify journaled materialization outputs.
			$error   = self::validate_output_content( (string) $content, $target, $state['runtime_asset_tokens'] ?? array() );
			if ( $error ) {
				return $error;
			}
		}
		foreach ( $state['applied']['posts'] ?? array() as $post ) {
			$id      = (int) $post['id'];
			$content = get_post_field( 'post_content', $id );
			$error   = self::validate_output_content( is_string( $content ) ? $content : '', 'post:' . $id );
			if ( $error ) {
				return $error;
			}
		}
		return null;
	}

	/**
	 * A binding completes when the document that serves its page persists the
	 * provider fragment: the page's post content or the served template.
	 *
	 * @param array<mixed>        $state   Materialization state.
	 * @param array<string,mixed> $receipt Destination receipt fields.
	 */
	private static function complete_entity_bindings( array &$state, string $source_path, string $content, array $receipt ): void {
		foreach ( $state['applied']['runtime_declarations']['entity_bindings'] as &$binding_report ) {
			if ( ( $binding_report['source_path'] ?? '' ) !== $source_path ) {
				continue;
			}
			$fragment                                   = (string) ( $binding_report['replacement_block_markup'] ?? '' );
			$fragment                                   = Static_Site_Importer_Entity_Materializer_Registry::filter( 'persisted_binding_fragment', $fragment, $content );
			$binding_report['replacement_block_markup'] = $fragment;
			if ( '' === $content || '' === $fragment || ! str_contains( $content, $fragment ) ) {
				$binding_report['status'] = 'unresolved';
				continue;
			}
			$binding_report = array_merge( $binding_report, $receipt );

			$binding_report['status'] = 'completed';
			// The resolved fragment is the materialized block; its proof hash follows it.
			$binding_report['materialized_block_hash']   = hash( 'sha256', $fragment );
			$binding_report['persisted_fragment_hash']   = hash( 'sha256', $fragment );
			$binding_report['materialized_content_hash'] = hash( 'sha256', $content );
		}
		unset( $binding_report );
	}

	/** Write every canonical byte or fail before the temporary file can be published. */
	public static function write_all( $stream, string $data, ?Closure $chunk_writer = null ): bool {
		$offset = 0;
		$length = strlen( $data );
		while ( $offset < $length ) {
			$remaining = substr( $data, $offset );
			$written   = null === $chunk_writer ? fwrite( $stream, $remaining ) : $chunk_writer( $stream, $remaining ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Handles short writes while materializing canonical theme bytes.
			if ( ! is_int( $written ) || 0 >= $written || strlen( $remaining ) < $written ) {
				return false;
			}
			$offset += $written;
		}
		return true;
	}

	/** Report final bytes while retaining the canonical write's reconciliation identity. */
	public static function canonical_file_receipt( string $path, array $write ): array {
		return array(
			'target_path'             => $write['target_path'],
			'hash'                    => self::file_hash( $path ),
			'payload_hash'            => $write['payload_hash'] ?? self::payload_hash( $write ),
			'reconciliation_identity' => $write['reconciliation_identity'] ?? hash( 'sha256', $write['source_path'] . "\n" . $write['target_path'] ),
		);
	}

	/**
	 * Include generated stylesheet targets in canonical file receipt projections.
	 *
	 * @param array<int,array<string,mixed>> $files   File receipts.
	 * @param string                         $path    File path.
	 * @param string                         $target  Theme-relative path.
	 * @param string                         $content File contents.
	 */
	public static function record_overlay_stylesheet_file( array &$files, string $path, string $target, string $content ): void {
		foreach ( $files as $file ) {
			if ( ( $file['target_path'] ?? null ) === $target ) {
				return;
			}
		}
		$files[] = array(
			'target_path'             => $target,
			'producer'                => 'static-site-importer',
			'origin'                  => 'generated',
			'hash'                    => self::file_hash( $path ),
			'payload_hash'            => hash( 'sha256', $content ),
			'reconciliation_identity' => hash( 'sha256', $target . "\n" . $target ),
		);
	}

	/** Merge a validated later-batch bootstrap as an idempotent PHP include. */
	public static function merge_batch_bootstrap( string $theme_dir, array $write, array $runtime_asset_tokens = array() ) {
		$bootstrap = 'base64' === $write['payload']['encoding'] ? base64_decode( $write['payload']['data'], true ) : $write['payload']['data']; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Decodes a declared canonical bootstrap payload.
		if ( false === $bootstrap || ! is_string( $bootstrap ) || ! str_starts_with( ltrim( $bootstrap ), '<?php' ) ) {
			return new WP_Error( 'theme_bootstrap_merge_invalid' );
		}
		$hash      = hash( 'sha256', $bootstrap );
		$include   = 'static-site-importer-batch-bootstrap/' . $hash . '.php';
		$functions = $theme_dir . '/' . $write['target_path'];
		$current   = file_get_contents( $functions ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads the importer-owned generated bootstrap.
		if ( false === $current ) {
			return new WP_Error( 'theme_bootstrap_merge_read_failed' );
		}
		$require = "\nrequire_once __DIR__ . '/" . $include . "';\n";
		if ( ! str_contains( $current, $require ) ) {
			$include_write = self::write_file(
				$theme_dir,
				array(
					'target_path'  => $include,
					'source_path'  => $write['source_path'],
					'payload'      => array(
						'encoding' => 'utf8',
						'data'     => $bootstrap,
					),
					'payload_hash' => $hash,
				),
				null,
				null,
				$runtime_asset_tokens
			);
			if ( is_wp_error( $include_write ) ) {
				return $include_write;
			}
			$functions_write = self::write_file(
				$theme_dir,
				array(
					'target_path'  => $write['target_path'],
					'source_path'  => $write['source_path'],
					'payload'      => array(
						'encoding' => 'utf8',
						'data'     => $current . $require,
					),
					'payload_hash' => hash( 'sha256', $current . $require ),
				),
				null,
				null,
				$runtime_asset_tokens
			);
			if ( is_wp_error( $functions_write ) ) {
				return $functions_write;
			}
		}
		return array(
			'target_path'             => $write['target_path'],
			'hash'                    => self::file_hash( $functions ),
			'payload_hash'            => hash( 'sha256', (string) file_get_contents( $functions ) ), // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reports the merged importer-owned bootstrap payload.
			'reconciliation_identity' => $write['reconciliation_identity'] ?? hash( 'sha256', $write['source_path'] . "\n" . $write['target_path'] ),
		);
	}

	/**
	 * Persist admitted provider overlay CSS and its frontend stylesheet delivery.
	 *
	 * @param array<string,mixed>            $state Materialization state.
	 * @param array<int,array<string,mixed>> $overlays Provider overlays.
	 */
	public static function apply_provider_layout_overlays( array &$state, array $overlays ) {
		$admitted = array_filter( $overlays, static fn( $overlay ): bool => null !== Static_Site_Importer_Form_Presentation_Overlay::validate_overlay( $overlay ) );
		if ( empty( $admitted ) ) {
			return new WP_Error( 'provider_layout_overlay_rejected' );
		}
		$writes = self::provider_layout_stylesheet_writes( $state, $admitted );
		if ( is_wp_error( $writes ) ) {
			return $writes;
		}
		$reports = array();
		foreach ( $writes as $path => $content ) {
			Static_Site_Importer_Persistence_Journal::journal_file( $state, $path );
			$target   = ltrim( substr( $path, strlen( trailingslashit( $state['theme_dir'] ) ) ), '/' );
			$existing = file_exists( $path ) ? ( is_readable( $path ) ? file_get_contents( $path ) : false ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Verifies an existing generated stylesheet before reconciliation.
			if ( false === $existing ) {
				return new WP_Error( 'provider_layout_stylesheet_read_failed' );
			}
			$composed = $state['composed_theme_writes'][ $path ] ?? $content;
			if ( $composed === $existing ) {
				$reports[] = array(
					'target_path' => $target,
					'hash'        => hash( 'sha256', $existing ),
					'status'      => 'already_satisfied',
				);
				self::record_overlay_stylesheet_file( $state['applied']['files'], $path, $target, $existing );
				continue;
			}
			$result = self::write_file(
				$state['theme_dir'],
				array(
					'target_path' => $target,
					'source_path' => $target,
					'payload'     => array(
						'encoding' => 'utf8',
						'data'     => $content,
					),
				),
				null,
				null,
				$state['runtime_asset_tokens'] ?? array()
			);
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			$result['status'] = 'applied';
			$reports[]        = $result;
			foreach ( $state['applied']['files'] as $index => $file ) {
				if ( ( $file['target_path'] ?? null ) === $target ) {
					$state['applied']['files'][ $index ] = self::canonical_file_receipt( $path, $file ) + array( 'publication' => Static_Site_Importer_Asset_Publication::asset_publication_receipt( $state['destination'] ?? array(), $state['theme_dir'], (string) ( $state['theme']['uri'] ?? '' ), 'provider_layout_stylesheet' ) );
				}
			}
			self::record_overlay_stylesheet_file( $state['applied']['files'], $path, $target, $content );
		}
		return array(
			'status' => array_filter( $reports, static fn( array $report ): bool => 'applied' === ( $report['status'] ?? '' ) ) ? 'completed' : 'already_satisfied',
			'files'  => $reports,
		);
	}

	/**
	 * Derive expected overlay-composed stylesheets and their frontend delivery.
	 *
	 * @param array<string,mixed>            $state Materialization state.
	 * @param array<int,array<string,mixed>> $overlays Provider overlays.
	 */
	public static function provider_layout_stylesheet_writes( array $state, array $overlays ) {
		if ( empty( $overlays ) ) {
			return array();
		}
		foreach ( $overlays as $overlay ) {
			if ( null === Static_Site_Importer_Form_Presentation_Overlay::validate_overlay( $overlay ) ) {
				return new WP_Error( 'provider_layout_overlay_rejected' );
			}
		}
		$stylesheets = array();
		$asset_css   = array();
		$source_css  = '';
		$functions   = null;
		foreach ( $state['resolved']['writes'] as $write ) {
			$target = (string) ( $write['target_path'] ?? '' );
			$css    = self::payload_data( $write );
			if ( str_ends_with( $target, '.css' ) && '' === $source_css ) {
				$source_css = $css;
			}
			if ( in_array( $target, array( 'style.css', 'assets/css/editor-style.css' ), true ) ) {
				$stylesheets[ $state['theme_dir'] . '/' . $target ] = $css;
			} elseif ( str_ends_with( $target, '.css' ) ) {
				// Linked source assets (including editor twins) need the same
				// selector preservation, but not another copy of provider chrome.
				$preserved = Static_Site_Importer_Stylesheet_Materializer::preserve_form_placeholders( $css, $overlays );
				if ( $preserved !== $css ) {
					$asset_css[ $state['theme_dir'] . '/' . $target ] = $preserved;
				}
			}
			if ( 'functions.php' === $target ) {
				$functions = $css;
			}
		}
		if ( ! is_string( $functions ) || ! str_starts_with( ltrim( $functions ), '<?php' ) ) {
			return new WP_Error( 'provider_layout_stylesheet_missing' );
		}
		// Overlay paint names source files by site-root path; the theme ships them at their target path.
		$theme_assets = array();
		foreach ( $state['plan']['assets'] ?? array() as $asset ) {
			if ( is_string( $asset['source_path'] ?? null ) && is_string( $asset['target_path'] ?? null ) ) {
				$theme_assets[ $asset['source_path'] ] = array( 'theme_path' => $asset['target_path'] );
			}
		}
		if ( isset( $stylesheets[ $state['theme_dir'] . '/style.css' ], $stylesheets[ $state['theme_dir'] . '/assets/css/editor-style.css' ] ) ) {
			$writes = Static_Site_Importer_Stylesheet_Materializer::stylesheet_writes( $state['theme_dir'], '', '', $theme_assets, array(), $overlays, $stylesheets );
		} elseif ( '' !== $source_css ) {
			$overlay_theme_name = isset( $state['theme']['name'] ) && is_scalar( $state['theme']['name'] ) && '' !== trim( (string) $state['theme']['name'] ) ? (string) $state['theme']['name'] : (string) $state['theme']['slug'];
			$writes             = Static_Site_Importer_Stylesheet_Materializer::stylesheet_writes( $state['theme_dir'], $overlay_theme_name, $source_css, $theme_assets, array(), $overlays, null, isset( $state['args']['artifact_provenance'] ) && is_array( $state['args']['artifact_provenance'] ) ? $state['args']['artifact_provenance'] : array() );
		} else {
			return new WP_Error( 'provider_layout_stylesheet_missing' );
		}
		$writes = array_merge( $writes, $asset_css );

		$bootstrap = "\n/* Static Site Importer provider layout overlay delivery. */\nadd_action( 'wp_enqueue_scripts', static function (): void {\n\twp_enqueue_style( 'static-site-importer-theme', get_stylesheet_uri(), array(), wp_get_theme()->get( 'Version' ) );\n}, 20 );\n";

		$functions    = str_contains( $functions, $bootstrap ) ? $functions : $functions . $bootstrap;
		$form_targets = array();
		foreach ( array_keys( Static_Site_Importer_Stylesheet_Materializer::partition_overlays( $overlays )['forms'] ) as $scope ) {
			$target = Static_Site_Importer_Stylesheet_Materializer::form_overlay_stylesheet( $scope );
			if ( isset( $writes[ $state['theme_dir'] . '/' . $target ] ) ) {
				$form_targets[ $scope ] = $target;
			}
		}
		if ( ! empty( $form_targets ) ) {
			$generate_delivery = Static_Site_Importer_Entity_Materializer_Registry::operation( 'form_overlay_delivery' );
			$delivery          = null === $generate_delivery ? '' : $generate_delivery( '', $form_targets );
			if ( is_string( $delivery ) && ! str_contains( $functions, $delivery ) ) {
				$functions .= $delivery;
			}
		}
		if ( isset( $writes[ $state['theme_dir'] . '/' . Static_Site_Importer_Stylesheet_Materializer::PRODUCT_OVERLAY_STYLESHEET ] ) ) {
			$delivery = Static_Site_Importer_Entity_Materializer_Registry::filter( 'product_overlay_delivery', '', Static_Site_Importer_Stylesheet_Materializer::PRODUCT_OVERLAY_STYLESHEET );
			if ( ! str_contains( $functions, $delivery ) ) {
				$functions .= $delivery;
			}
		}
		$writes[ $state['theme_dir'] . '/functions.php' ] = $functions;
		return $writes;
	}

	/** @param array<string,mixed> $overlay */
	public static function apply_internal_link_overlay( array &$state, array $overlay ) {
		if ( 'materialized' !== ( $overlay['status'] ?? '' ) ) {
			return array(
				'status' => (string) ( $overlay['status'] ?? 'not_requested' ),
				'files'  => array(),
			);
		}
		$reports = array();
		foreach ( $overlay['writes'] ?? array() as $write ) {
			$target  = (string) ( $write['target_path'] ?? '' );
			$content = (string) ( $write['content'] ?? '' );
			if ( ! self::safe_destination( $state['theme_dir'], $target ) || ! str_starts_with( ltrim( $content ), '<?php' ) ) {
				return new WP_Error( 'static_site_importer_internal_link_materialization_invalid' );
			}
			$path = $state['theme_dir'] . '/' . $target;
			Static_Site_Importer_Persistence_Journal::journal_file( $state, $path );
			$result = self::write_file(
				$state['theme_dir'],
				array(
					'target_path'             => $target,
					'source_path'             => (string) ( $write['source_path'] ?? $target ),
					'payload'                 => array(
						'encoding' => 'utf8',
						'data'     => $content,
					),
					'payload_hash'            => hash( 'sha256', $content ),
					'reconciliation_identity' => hash( 'sha256', "internal-links\n" . $target ),
				),
				null,
				null,
				$state['runtime_asset_tokens'] ?? array()
			);
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			$reports[] = $result;
			foreach ( $state['applied']['files'] as $index => $file ) {
				if ( ( $file['target_path'] ?? null ) === $target ) {
					$state['applied']['files'][ $index ] = $result;
					continue 2;
				}
			}
			$state['applied']['files'][] = $result;
		}
		return array(
			'status' => 'completed',
			'files'  => $reports,
		);
	}

	/** @param array<string,mixed> $overlay @return array<string,string> */
	public static function overlay_writes( string $theme_dir, array $overlay ): array {
		$writes = array();
		foreach ( $overlay['writes'] ?? array() as $write ) {
			if ( is_array( $write ) && is_string( $write['target_path'] ?? null ) && is_string( $write['content'] ?? null ) ) {
				$writes[ $theme_dir . '/' . $write['target_path'] ] = $write['content'];
			}
		}
		return $writes;
	}

	public static function payload_data( array $write ): string {
		if ( null !== self::payload_reference( $write ) ) {
			return '';
		}
		$data = $write['payload']['data'] ?? '';
		return 'base64' === ( $write['payload']['encoding'] ?? null ) && is_string( $data ) ? (string) base64_decode( $data, true ) : (string) $data; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Decodes declared canonical payload bytes for receipt validation.
	}

	/** @param array<string,mixed> $operation @param array<string,int> $page_ids */
	public static function apply_operation( array $operation, array $page_ids, array $args = array() ) {
		$id = $page_ids[ $operation['front_page_reconciliation_identity'] ] ?? 0;
		if ( ! $id ) {
			return new WP_Error( 'operation_target_missing' );
		}
		if ( ! self::write_option( 'show_on_front', $operation['show_on_front'] ) ) {
			return new WP_Error( 'show_on_front_not_applied' );
		}
		if ( self::injected_failure( $args, 'after_show_on_front' ) ) {
			return new WP_Error( 'injected_after_show_on_front_failure' );
		}
		if ( ! self::write_option( 'page_on_front', $id ) ) {
			return new WP_Error( 'page_on_front_not_applied' );
		}
		if ( self::injected_failure( $args, 'after_page_on_front' ) ) {
			return new WP_Error( 'injected_after_page_on_front_failure' );
		}
		return array(
			'kind'                    => $operation['kind'],
			'order'                   => $operation['order'],
			'reconciliation_identity' => $operation['front_page_reconciliation_identity'],
		);
	}

	public static function reconciled_post( string $identity, string|array $post_types = 'any' ) {
		// WordPress 'any' excludes internal/search-excluded types. Entity owners
		// supply their declared types rather than losing reconciliation on reimport.
		$posts = get_posts(
			array(
				'post_type'   => $post_types,
				'post_status' => 'any',
				'meta_key'    => self::RECONCILIATION_META_KEY,
				'meta_value'  => $identity,
				'numberposts' => 1,
			)
		);
		return isset( $posts[0] ) ? $posts[0] : null;
	}

	/**
	 * Whether a post type is allowed for plan pages.
	 *
	 * @param string $post_type Post type name.
	 * @return bool
	 */
	public static function is_valid_post_type( string $post_type ): bool {
		return in_array( $post_type, Static_Site_Importer_Document_Type_Classifier::POST_TYPES, true );
	}

	public static function safe_destination( string $theme_dir, string $target ): bool {
		$current = rtrim( $theme_dir, '/' );
		foreach ( explode( '/', dirname( $target ) ) as $segment ) {
			if ( '.' === $segment ) {
				continue;
			}
			$current .= '/' . $segment;
			if ( is_link( $current ) || ( file_exists( $current ) && ! is_dir( $current ) ) || ( is_dir( $current ) && ! is_writable( $current ) ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- Rejects unsafe native path segments before atomic local writes.
				return false;
			}
		}
		return ! is_link( $theme_dir . '/' . $target );
	}

	/** @param array<string,mixed> $write */
	public static function payload_hash( array $write ): string {
		$reference = self::payload_reference( $write );
		if ( null !== $reference ) {
			return self::valid_payload_reference( $reference ) ? $reference['sha256'] : '';
		}
		$data = 'base64' === $write['payload']['encoding'] ? base64_decode( $write['payload']['data'], true ) : $write['payload']['data']; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Decodes declared canonical payload bytes before hashing.
		return is_string( $data ) ? hash( 'sha256', $data ) : '';
	}

	/** Return a declared binary reference without treating absent inline payloads as references. */
	public static function payload_reference( array $write ): ?array {
		$reference = $write['payload_reference'] ?? ( $write['payload']['reference'] ?? null );
		return is_array( $reference ) ? $reference : ( array_key_exists( 'payload_reference', $write ) || array_key_exists( 'reference', $write['payload'] ?? array() ) ? array() : null );
	}

	public static function valid_payload_reference( array $reference ): bool {
		return 'blocks-engine/payload-reference/v1' === ( $reference['schema'] ?? null )
			&& is_string( $reference['id'] ?? null ) && '' !== $reference['id']
			&& is_string( $reference['sha256'] ?? null ) && 1 === preg_match( '/^[a-f0-9]{64}$/', $reference['sha256'] )
			&& ( ! isset( $reference['bytes'] ) || ( is_int( $reference['bytes'] ) && $reference['bytes'] >= 0 ) );
	}

	/** Resolve a reference exactly once at the write boundary and verify declared raw bytes. */
	public static function write_payload_bytes( array $write, ?object $payload_reader ) {
		$reference = self::payload_reference( $write );
		if ( null === $reference ) {
			return 'base64' === $write['payload']['encoding'] ? base64_decode( $write['payload']['data'], true ) : $write['payload']['data']; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Decodes declared canonical artifact payload bytes.
		}
		if ( ! self::valid_payload_reference( $reference ) ) {
			return new WP_Error( 'static_site_importer_payload_reference_invalid' );
		}
		if ( ! is_object( $payload_reader ) || ! is_callable( array( $payload_reader, 'read' ) ) ) {
			return new WP_Error( 'static_site_importer_payload_reader_missing' );
		}
		try {
			$bytes = $payload_reader->read( $reference );
		} catch ( Throwable ) {
			return new WP_Error( 'static_site_importer_payload_reference_unavailable' );
		}
		if ( ! is_string( $bytes ) ) {
			return new WP_Error( 'static_site_importer_payload_reference_unavailable' );
		}
		if ( ( isset( $reference['bytes'] ) && strlen( $bytes ) !== $reference['bytes'] ) || ! hash_equals( $reference['sha256'], hash( 'sha256', $bytes ) ) ) {
			return new WP_Error( 'static_site_importer_payload_reference_hash_mismatch' );
		}
		return $bytes;
	}

	public static function file_hash( string $path ): string {
		$data = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Preflight hashes a declared destination file.
		return false === $data ? '' : hash( 'sha256', $data );
	}

	/**
	 * Preserve a rejected media rebind's reason through the public error projection.
	 *
	 * @param array<string,mixed> $state Materialization state, including the rollback journal.
	 * @param array<string,mixed> $rejected_receipt Rejected preparation receipt.
	 * @return array<string,mixed> Failed materialization receipt.
	 */
	private static function rebind_failure( array $state, array $rejected_receipt ): array {
		// A rejected receipt states its reason as the code of its rows, not as a failure_reason.
		$rejected = array_merge( $rejected_receipt['diagnostics'] ?? array(), $rejected_receipt['errors'] ?? array() );
		$reason   = (string) ( $rejected[0]['reason_code'] ?? $rejected[0]['code'] ?? '' );
		$cause    = array(
			'reason_code' => 'media_library_resolution_failed',
			'severity'    => 'error',
			'detail'      => $reason,
		);
		// Error responses phrase their message from the first diagnostic, so the cause leads.
		$state['diagnostics']     = array_merge( array( $cause ), $state['diagnostics'] ?? array(), $rejected );
		$state['failure_reason']  = 'media_library_resolution_failed';
		$state['failure_message'] = Static_Site_Importer_Public_Error_Projection::project_public_error_message( 'media_library_resolution_failed', Static_Site_Importer_Public_Error_Projection::project_public_diagnostics( array( $cause ) ) );
		Static_Site_Importer_Persistence_Journal::rollback( $state );
		return Static_Site_Importer_Site_Plan_Receipt::receipt( 'partial', $state );
	}

	/** @param array<string,mixed> $state */
	public static function failed_receipt( array $state, int|string $reason ): array {
		$state['diagnostics'][]  = array( 'reason_code' => (string) $reason );
		$state['failure_reason'] = (string) $reason;
		Static_Site_Importer_Persistence_Journal::rollback( $state );
		return Static_Site_Importer_Site_Plan_Receipt::receipt( 'partial', $state );
	}

	/** @param array<string,mixed> $state */
	public static function failed_receipt_from_error( array $state, WP_Error $error ): array {
		$state = Static_Site_Importer_Site_Plan_Receipt::with_error_diagnostics( $state, $error );
		Static_Site_Importer_Persistence_Journal::rollback( $state );
		return Static_Site_Importer_Site_Plan_Receipt::receipt( 'partial', $state );
	}

	/**
	 * Retire pages an earlier import created for native archive documents.
	 *
	 * Preparation queues them from plan taxonomy and author entities; each is
	 * journaled, drafted, and released from importer reconciliation ownership.
	 *
	 * @param array $state Materialization state.
	 * @return array<string,mixed>|null Failed receipt, or null when every retirement held.
	 */
	private static function retire_archive_pages( array &$state ): ?array {
		foreach ( $state['archive_page_retirements'] ?? array() as $retirement ) {
			$archive_id = (int) ( $retirement['planned_existing_id'] ?? 0 );
			Static_Site_Importer_Persistence_Journal::journal_post( $state, $retirement );
			$updated = wp_update_post(
				array(
					'ID'          => $archive_id,
					'post_status' => 'draft',
				),
				true
			);
			if ( is_wp_error( $updated ) || $archive_id !== (int) $updated || 'draft' !== get_post_status( $archive_id ) ) {
				$kind = (string) ( $retirement['kind'] ?? 'taxonomy' );
				return self::failed_receipt( $state, 'author' === $kind ? 'author_archive_page_retirement_failed' : 'taxonomy_archive_page_retirement_failed' );
			}
			$state['applied']['posts'][] = array(
				'id'                      => $archive_id,
				'source_path'             => $retirement['source_path'],
				'reconciliation_identity' => $retirement['reconciliation_identity'],
			);
			delete_post_meta( $archive_id, self::RECONCILIATION_META_KEY );
			delete_post_meta( $archive_id, self::PRODUCER_RECONCILIATION_META_KEY );
		}
		return null;
	}

	/**
	 * Source routes are pretty paths. Under plain permalinks every page, link
	 * and redirect target would resolve to ?page_id=N, which a pretty-permalink
	 * destination canonicalizes back into a redirect loop.
	 */
	public static function serve_source_routes( array &$state ): bool {
		if ( 'existing_theme' === ( $state['args']['destination'] ?? '' ) ) {
			return true;
		}
		global $wp_rewrite;
		if ( ! $wp_rewrite instanceof WP_Rewrite || $wp_rewrite->using_permalinks() ) {
			return true;
		}
		Static_Site_Importer_Persistence_Journal::journal_option( $state, 'permalink_structure' );
		$wp_rewrite->set_permalink_structure( '/%postname%/' );
		flush_rewrite_rules( false );
		$state['applied']['operations'][] = array(
			'kind'        => 'set_permalink_structure',
			'reason_code' => 'source_routes_require_pretty_permalinks',
			'to'          => '/%postname%/',
		);
		return $wp_rewrite->using_permalinks();
	}

	/**
	 * Own exact post routes without changing other posts' permalink structure.
	 * Store IDs, not slugs: core may suffix a duplicate slug across source folders.
	 * The option and core's generated rules survive fresh requests and reimports.
	 */
	public static function serve_post_source_routes( array &$state ): bool {
		$routes = get_option( 'static_site_importer_post_routes', array() );
		$routes = is_array( $routes ) ? $routes : array();
		$before = $routes;
		foreach ( $state['ordered_pages'] as $page ) {
			$id = (int) ( $state['source_ids'][ $page['source_path'] ] ?? 0 );
			if ( $id <= 0 || ! empty( $page['skip_materialization'] ) ) {
				continue;
			}
			unset( $routes[ $id ] );
			if ( 'post' !== get_post_type( $id ) && empty( $page['serve_source_route'] ) ) {
				continue;
			}
			// An owner-kept synthetic parent has no source document, only its route.
			$route = Static_Site_Importer_Route_Link_Rewriter::normalized_route_path( empty( $page['synthetic'] ) ? '/' . Static_Site_Importer_Source_Route::public_source_route( $page['source_path'] ) : (string) $page['route']['path'] );
			if ( '' !== $route ) {
				$claim = Static_Site_Importer_Route_Occupant::source_claim( $route );
				if ( isset( $claim['diagnostic'] ) ) {
					$state['diagnostics'][] = $claim['diagnostic'];
					continue;
				}
				$routes[ $id ] = $route;
			}
		}
		if ( $routes === $before ) {
			return true;
		}
		Static_Site_Importer_Persistence_Journal::journal_option( $state, 'static_site_importer_post_routes' );
		if ( ! self::write_option( 'static_site_importer_post_routes', $routes ) ) {
			return false;
		}
		flush_rewrite_rules( false );
		$state['applied']['operations'][] = array(
			'kind'        => 'set_post_source_routes',
			'reason_code' => 'imported_posts_keep_source_routes',
			'routes'      => $routes,
		);
		return true;
	}

	/**
	 * Serve each declared native date archive at its source route. The plan's
	 * list replaces the importer-owned option, so a reimport drops stale routes.
	 */
	public static function serve_date_archive_routes( array &$state ): bool {
		$routes = self::date_archive_routes( $state['plan'] );
		foreach ( $routes as $path => $query ) {
			$claim = Static_Site_Importer_Route_Occupant::source_claim( $path, 0, $query );
			if ( isset( $claim['diagnostic'] ) ) {
				$state['diagnostics'][] = $claim['diagnostic'];
				unset( $routes[ $path ] );
			}
		}
		$before = get_option( 'static_site_importer_date_archive_routes', array() );
		if ( $routes === $before ) {
			return true;
		}
		Static_Site_Importer_Persistence_Journal::journal_option( $state, 'static_site_importer_date_archive_routes' );
		if ( ! self::write_option( 'static_site_importer_date_archive_routes', $routes ) ) {
			return false;
		}
		flush_rewrite_rules( false );
		$state['applied']['operations'][] = array(
			'kind'        => 'set_date_archive_source_routes',
			'reason_code' => 'native_date_archives_keep_source_routes',
			'routes'      => $routes,
		);
		return true;
	}

	/** Serve declared term aliases without changing the native term links. */
	private static function serve_term_archive_routes( array &$state ): bool {
		$option  = 'static_site_importer_term_archive_routes';
		$sources = array();
		foreach ( $state['plan']['taxonomy_entities'] ?? array() as $entity ) {
			if ( ! empty( $entity['archive']['source_path'] ) ) {
				$sources[ $entity['taxonomy'] . ':' . $entity['slug'] ] = $entity['archive']['source_path'];
			}
		}
		// Content indexes can preserve the original spelling as an exact alias
		// to the archive document when the compiler requires a canonical path.
		$aliases = Static_Site_Importer_Redirects_Manifest::aliases_for_source_paths( $state['args']['source_route_aliases'] ?? array(), array_values( $sources ) );
		$routes  = array();
		foreach ( $state['applied']['taxonomy_entities'] ?? array() as $entity ) {
			$term_id  = (int) $entity['term_id'];
			$taxonomy = $entity['taxonomy'];
			$source   = $sources[ $taxonomy . ':' . $entity['slug'] ] ?? '';
			$link     = get_term_link( $term_id, $taxonomy );
			if ( '' === $entity['archive_route'] || is_wp_error( $link ) ) {
				continue;
			}
			$destination = array(
				'taxonomy' => $taxonomy,
				'term_id'  => $term_id,
				'slug'     => $entity['slug'],
			);
			// The compiler folds an accented or uppercase path to a slug, so the
			// directory the archive was captured from keeps its own spelling.
			$captured = str_ends_with( $source, '/index.html' ) ? array( Static_Site_Importer_Source_Route::public_source_route( $source ) ) : array();
			foreach ( array_merge( array( $entity['archive_route'] ), array_map( static fn( string $alias ): string => '/' . ltrim( $alias, '/' ), array_merge( $captured, $aliases[ $source ] ?? array() ) ) ) as $route ) {
				$path = Static_Site_Importer_Route_Link_Rewriter::normalized_route_path( $route );
				if ( '' === $path || '/' === $path || rtrim( rawurldecode( $link ), '/' ) === rtrim( rawurldecode( home_url( $path ) ), '/' ) ) {
					continue;
				}
				$claim = Static_Site_Importer_Route_Occupant::source_claim( $path, term_archive: $destination );
				if ( isset( $claim['diagnostic'] ) ) {
					$state['diagnostics'][] = $claim['diagnostic'];
					continue;
				}
				$routes[ $path ] = $destination;
			}
		}
		$before = get_option( $option, array() );
		if ( $routes === $before ) {
			return true;
		}
		Static_Site_Importer_Persistence_Journal::journal_option( $state, $option );
		if ( ! self::write_option( $option, $routes ) ) {
			return false;
		}
		flush_rewrite_rules( false );
		$state['applied']['operations'][] = array(
			'kind'        => 'set_term_archive_source_routes',
			'reason_code' => 'native_term_archives_keep_source_routes',
			'routes'      => $routes,
		);
		return true;
	}

	/**
	 * Persist captured titles by public path for archive and search requests.
	 * Native archive declarations also map titles to the paths they serve.
	 * Imported posts keep their own titles in provenance.
	 */
	public static function serve_route_document_titles( array &$state ): bool {
		$evidence = is_array( $state['args']['native_site_identity_evidence']['route_titles'] ?? null ) ? $state['args']['native_site_identity_evidence']['route_titles'] : array();
		$sources  = array();
		foreach ( array() !== $evidence ? array( 'taxonomy_entities', 'author_entities', 'date_archives' ) : array() as $kind ) {
			foreach ( is_array( $state['plan'][ $kind ] ?? null ) ? $state['plan'][ $kind ] : array() as $entity ) {
				$archive = is_array( $entity['archive'] ?? null ) ? $entity['archive'] : array();
				$route   = Static_Site_Importer_Route_Link_Rewriter::normalized_route_path( (string) ( $archive['source_route'] ?? '' ) );
				$title   = $evidence[ Static_Site_Importer_Site_Identity::normalize_route_path( (string) ( $archive['source_path'] ?? '' ) ) ] ?? '';
				// Title ownership does not require owning the rewrite: core can
				// already serve the declared path as an archive.
				if ( '' !== $route && is_string( $title ) && '' !== $title ) {
					$sources[ $route ] = $title;
				}
			}
		}
		// Term archives are served at their native term link and any source
		// route aliases persisted for the term.
		$served      = array();
		$term_titles = array();
		foreach ( $state['applied']['taxonomy_entities'] ?? array() as $entity ) {
			$route = Static_Site_Importer_Route_Link_Rewriter::normalized_route_path( (string) ( $entity['archive_route'] ?? '' ) );
			if ( ! isset( $sources[ $route ] ) || (int) ( $entity['term_id'] ?? 0 ) <= 0 ) {
				continue;
			}
			$link = get_term_link( (int) $entity['term_id'], (string) ( $entity['taxonomy'] ?? '' ) );
			$path = is_wp_error( $link ) ? '' : self::home_relative_path( (string) $link );
			if ( '' !== $path ) {
				$served[ $path ] = $sources[ $route ];
			}
			$term_titles[ (int) $entity['term_id'] ] = $sources[ $route ];
			unset( $sources[ $route ] );
		}
		// Source routes the term archive keeps answering carry the same title.
		foreach ( (array) get_option( 'static_site_importer_term_archive_routes', array() ) as $path => $term ) {
			$term_id = (int) ( $term['term_id'] ?? 0 );
			if ( isset( $term_titles[ $term_id ] ) ) {
				$served[ (string) $path ] = $term_titles[ $term_id ];
			}
		}
		$titles = $served + $sources;
		// WordPress can serve a captured path as a query without a plan-owned
		// rewrite. Keep its title, but prefer explicit archive mappings above.
		$mapped = array_fill_keys( array_map( 'rawurldecode', array_keys( $titles ) ), true );
		foreach ( $evidence as $source_path => $title ) {
			$path    = Static_Site_Importer_Route_Link_Rewriter::normalized_route_path( '/' . Static_Site_Importer_Source_Route::public_source_route( (string) $source_path ) );
			$decoded = rawurldecode( $path );
			// The entrypoint is not evidence for query-string searches at '/'.
			if ( '/' !== $decoded && ! isset( $mapped[ $decoded ] ) && is_string( $title ) && '' !== $title ) {
				$titles[ $path ]    = $title;
				$mapped[ $decoded ] = true;
			}
		}
		ksort( $titles );
		$before = get_option( 'static_site_importer_route_document_titles', array() );
		if ( $titles === $before ) {
			return true;
		}
		Static_Site_Importer_Persistence_Journal::journal_option( $state, 'static_site_importer_route_document_titles' );
		return self::write_option( 'static_site_importer_route_document_titles', $titles );
	}

	/** A URL's path relative to the site home, without a trailing slash. */
	private static function home_relative_path( string $url ): string {
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		$home = rtrim( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), '/' );
		if ( '' !== $home && str_starts_with( $path, $home . '/' ) ) {
			$path = substr( $path, strlen( $home ) );
		}
		return Static_Site_Importer_Route_Link_Rewriter::normalized_route_path( $path );
	}

	/**
	 * Declared date archive routes mapped to their native date query.
	 *
	 * @return array<string,array<string,int>>
	 */
	public static function date_archive_routes( array $plan ): array {
		$routes = array();
		foreach ( is_array( $plan['date_archives'] ?? null ) ? $plan['date_archives'] : array() as $entry ) {
			$archive = is_array( $entry['archive'] ?? null ) ? $entry['archive'] : array();
			$route   = Static_Site_Importer_Route_Link_Rewriter::normalized_route_path( (string) ( $archive['source_route'] ?? '' ) );
			$query   = is_array( $archive['query'] ?? null ) ? $archive['query'] : array();
			$year    = (int) ( $query['year'] ?? 0 );
			$month   = (int) ( $query['monthnum'] ?? 0 );
			$day     = (int) ( $query['day'] ?? 0 );
			if ( '' === $route || '/' === $route || $year < 1000 || $year > 9999 || $month < 0 || $month > 12 || $day < 0 || $day > 31 || ( $day > 0 && 0 === $month ) ) {
				continue;
			}
			$routes[ $route ] = array_filter(
				array(
					'year'     => $year,
					'monthnum' => $month,
					'day'      => $day,
				)
			);
		}
		return $routes;
	}

	/** Move core rewrite bases that would route an imported page path to an archive. */
	public static function keep_page_routes_reachable( array &$state ): bool {
		if ( 'existing_theme' === ( $state['args']['destination'] ?? '' ) ) {
			return true;
		}
		// Without a rewrite engine there are no pretty routes to shadow.
		if ( ! ( $GLOBALS['wp_rewrite'] ?? null ) instanceof WP_Rewrite ) {
			return true;
		}
		$paths = array();
		foreach ( $state['applied']['posts'] as $post ) {
			if ( 'page' === get_post_type( (int) $post['id'] ) ) {
				$paths[] = trim( (string) get_page_uri( (int) $post['id'] ), '/' );
			}
		}
		$moves = Static_Site_Importer_Rewrite_Base_Collision::planned_moves( $paths );
		foreach ( $moves as $move ) {
			Static_Site_Importer_Persistence_Journal::journal_option( $state, $move['option'] );
		}
		if ( ! Static_Site_Importer_Rewrite_Base_Collision::apply( $moves ) ) {
			return false;
		}
		foreach ( $moves as $taxonomy => $move ) {
			$state['applied']['operations'][] = array(
				'kind'        => 'move_rewrite_base',
				'reason_code' => 'imported_page_route_collision',
				'taxonomy'    => $taxonomy,
				'option'      => $move['option'],
				'from'        => $move['from'],
				'to'          => $move['to'],
			);
		}
		array_push( $state['diagnostics'], ...Static_Site_Importer_Rewrite_Base_Collision::shadowed_route_diagnostics( $paths ) );
		return true;
	}

	public static function write_option( string $option, mixed $value ): bool {
		// WordPress sanitizes on write ('blogname' runs through esc_html()), so a title containing
		// & < > " or ' is stored escaped. Verify against what core stores, not the raw value.
		$stored = function_exists( 'sanitize_option' ) ? sanitize_option( $option, $value ) : $value;
		// Database scalars are strings on a fresh request, while the write cache
		// retains PHP types. Verify their storage value, including no-op updates.
		$matches = static fn( $actual ): bool => is_scalar( $actual ) && is_scalar( $stored )
			? (string) $actual === (string) $stored
			: $actual === $stored;
		if ( $matches( get_option( $option, null ) ) ) {
			return true;
		}
		update_option( $option, $value );
		return $matches( get_option( $option, null ) );
	}

	public static function active_theme_matches( string $stylesheet, ?string $template = null ): bool {
		$template = $template ?? $stylesheet;
		return ( function_exists( 'get_stylesheet' ) ? get_stylesheet() : get_option( 'stylesheet', '' ) ) === $stylesheet
			&& ( function_exists( 'get_template' ) ? get_template() : get_option( 'template', '' ) ) === $template;
	}

	public static function injected_failure( array $args, string $stage ): bool {
		return (string) ( $args['inject_materialization_failure'] ?? '' ) === $stage;
	}
}
