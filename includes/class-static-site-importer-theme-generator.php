<?php
/**
 * Block theme generator.
 *
 * @package StaticSiteImporter
 */

// phpcs:disable Generic.Formatting.MultipleStatementAlignment -- The generator keeps localized assignment alignment; PHPCBF exhausts memory on this large file.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Static_Site_Importer_Receipt_Projection' ) ) {
	require_once __DIR__ . '/class-static-site-importer-receipt-projection.php';
}

if ( ! class_exists( 'Static_Site_Importer_Materialize_Timings' ) ) {
	require_once __DIR__ . '/class-static-site-importer-materialize-timings.php';
}
if ( ! class_exists( 'Static_Site_Importer_Journaled_Report_Writer' ) ) {
	require_once __DIR__ . '/class-static-site-importer-journaled-report-writer.php';
}

require_once __DIR__ . '/class-static-site-importer-entity-compensation.php';
require_once __DIR__ . '/class-static-site-importer-prepared-plan-application.php';

if ( ! class_exists( 'Static_Site_Importer_Generated_State_Reconciliation' ) ) {
	require_once __DIR__ . '/class-static-site-importer-generated-state-reconciliation.php';
}

if ( ! class_exists( 'Static_Site_Importer_Block_Document_Reporter' ) ) {
	require_once __DIR__ . '/class-static-site-importer-block-document-reporter.php';
}

if ( ! class_exists( 'Static_Site_Importer_Report_Diagnostics' ) ) {
	require_once __DIR__ . '/class-static-site-importer-report-diagnostics.php';
}
if ( ! class_exists( 'Static_Site_Importer_Compilation_Preparation' ) ) {
	require_once __DIR__ . '/class-static-site-importer-compilation-preparation.php';
}
if ( ! class_exists( 'Static_Site_Importer_Lifecycle_Compile_Checkpoint' ) ) {
	require_once __DIR__ . '/class-static-site-importer-lifecycle-compile-checkpoint.php';
}
if ( ! class_exists( 'Static_Site_Importer_Failed_Plan_Validation' ) ) {
	require_once __DIR__ . '/class-static-site-importer-failed-plan-validation.php';
}

/**
 * Generates a block theme from a static HTML document.
 */
class Static_Site_Importer_Theme_Generator {

	/**
	 * Import a website artifact bundle as a block theme.
	 *
	 * @param array<string,mixed> $artifact Website artifact bundle.
	 * @param array<string,mixed> $args     Import args.
	 * @return array<string,mixed>|WP_Error
	 */
	public static function import_website_artifact( array $artifact, array $args = array() ) {
		$request_artifact    = $artifact;
		$checkpoint_owner    = Static_Site_Importer_Lifecycle_Compile_Checkpoint::current_owner();
		$phase               = (string) ( $args['runtime_lifecycle_phase'] ?? '' );
		$prepared_invocation = (string) ( $args['runtime_lifecycle_request_id'] ?? '' );
		$current_invocation  = (string) ( $args['runtime_lifecycle_invocation_id'] ?? '' );
		$request_args = $args;
		$payload_reader = is_object( $args['_static_site_importer_payload_reader'] ?? null ) ? $args['_static_site_importer_payload_reader'] : null;
		$checkpoint  = null;
		$resume_args = array();
		$plan_checkpoint = 'prepare' === $phase && '' !== (string) ( $args['plan_checkpoint'] ?? '' );
		if ( $plan_checkpoint ) {
			$binding_args = $request_args;
			unset( $binding_args['plan_checkpoint'] );
			$checkpoint = Static_Site_Importer_Lifecycle_Compile_Checkpoint::load(
				(string) $args['plan_checkpoint'],
				$request_artifact,
				$binding_args,
				$checkpoint_owner,
				(string) ( $args['_static_site_importer_lifecycle_checkpoint_root'] ?? '' )
			);
			if ( is_wp_error( $checkpoint ) ) {
				return $checkpoint;
			}
			if ( ! empty( $checkpoint['reference_backed'] ) || ! isset( $checkpoint['payload'] ) ) {
				return new WP_Error( 'static_site_importer_plan_checkpoint_invalid', 'Dependency preparation requires a compiled plan checkpoint.' );
			}
			$claimed = Static_Site_Importer_Lifecycle_Compile_Checkpoint::claim( $checkpoint['workspace'] );
			if ( is_wp_error( $claimed ) ) {
				return $claimed;
			}
			$compiled_import = $checkpoint['payload'];
			$resume_args = array(
				'runtime_lifecycle_phase'         => 'prepare',
				'runtime_lifecycle_invocation_id' => $current_invocation,
				'materialize_dependencies'        => true,
			);
		} elseif ( 'resume' === $phase && '' !== (string) ( $args['runtime_lifecycle_checkpoint'] ?? '' ) ) {
			$checkpoint = Static_Site_Importer_Lifecycle_Compile_Checkpoint::load(
				(string) $args['runtime_lifecycle_checkpoint'],
				$request_artifact,
				$request_args,
				$checkpoint_owner,
				(string) ( $args['_static_site_importer_lifecycle_checkpoint_root'] ?? '' )
			);
			if ( is_wp_error( $checkpoint ) ) {
				return $checkpoint;
			}
			$compiled_import = ! empty( $checkpoint['reference_backed'] ) ? Static_Site_Importer_Compilation_Preparation::compile_website_artifact( $artifact, $args ) : $checkpoint['payload'];
			if ( is_wp_error( $compiled_import ) ) {
				return $compiled_import;
			}
			$resume_args = array(
				'runtime_lifecycle_phase'         => $phase,
				'runtime_lifecycle_request_id'    => $prepared_invocation,
				'runtime_lifecycle_invocation_id' => $current_invocation,
				'runtime_lifecycle_checkpoint'    => (string) $request_args['runtime_lifecycle_checkpoint'],
				'dependency_created_post_ids'     => is_array( $checkpoint['dependency_created_post_ids'] ?? null ) ? array_map( 'intval', $checkpoint['dependency_created_post_ids'] ) : array(),
			);
		} else {
			$compiled_import = Static_Site_Importer_Compilation_Preparation::compile_website_artifact( $artifact, $args );
			if ( is_wp_error( $compiled_import ) ) {
				return $compiled_import;
			}
		}
		$artifact              = $compiled_import['artifact'];
		$args                  = $compiled_import['args'];
		$args                  = array_merge( $args, $resume_args );
		if ( is_object( $payload_reader ) ) {
			$args['_static_site_importer_payload_reader'] = $payload_reader;
		}
		$plan                  = self::attach_product_grid_bindings_to_runtime_declarations( $compiled_import['plan'] );
		$gutenberg_gaps        = $compiled_import['gutenberg_gaps'];
		$companion_payload     = $compiled_import['companion_payload'];
		$theme_materialization = $compiled_import['theme_materialization'];
		Static_Site_Importer_Materialize_Timings::enter( 'materialize.plan_preparation' );
		$lifecycle = Static_Site_Importer_Entity_Materializer_Registry::plan_runtime_lifecycle( $plan, $args );
		if ( is_wp_error( $lifecycle ) ) {
			return $lifecycle;
		}
		// A host-theme runtime ships the features its selected providers declare.
		foreach ( array( 'theme_runtime_payload', 'existing_theme_runtime_payload' ) as $runtime_arg ) {
			if ( is_array( $args[ $runtime_arg ] ?? null ) ) {
				require_once __DIR__ . '/class-static-site-importer-generated-runtime-package.php';
				$args[ $runtime_arg ] = Static_Site_Importer_Generated_Runtime_Package::with_declared_features( $args[ $runtime_arg ], $lifecycle );
			}
		}
		if ( 'plan' === ( $args['runtime_lifecycle_phase'] ?? '' ) ) {
			$encoded_artifact = wp_json_encode( $artifact );
			$dependency_plan = Static_Site_Importer_Dependency_Manager::dependency_plan( $lifecycle, hash( 'sha256', false !== $encoded_artifact ? $encoded_artifact : '' ) );
			if ( ! empty( $args['retain_compile_checkpoint'] ) && empty( $lifecycle['dependencies'] ) && empty( $lifecycle['entities'] ) ) {
				// Only a dependency-free plan is valid before and after package setup.
				// The ordinary checkpoint binds the original artifact, caller, compiler,
				// and policy; a later prepare must run in a fresh PHP request.
				$binding_args = $request_args;
				unset( $binding_args['retain_compile_checkpoint'] );
				$binding_args['materialize_dependencies'] = true;
				$handle = Static_Site_Importer_Lifecycle_Compile_Checkpoint::create(
					$request_artifact,
					$binding_args,
					$compiled_import,
					$checkpoint_owner,
					(string) ( $args['_static_site_importer_lifecycle_checkpoint_root'] ?? '' )
				);
				if ( is_wp_error( $handle ) ) {
					return $handle;
				}
				$dependency_plan['compile_checkpoint'] = $handle;
			}
			return $dependency_plan;
		}
		if ( ! class_exists( 'Static_Site_Importer_Site_Plan_Preparation' ) ) {
			require_once __DIR__ . '/class-static-site-importer-site-plan-preparation.php';
		}
		// The first admission precedes companion installation and theme scoping.
		if ( is_array( $companion_payload ) ) {
			$args['declared_pending_block_names'] = Static_Site_Importer_Companion_Plugin::generated_block_names( $companion_payload, array_column( $companion_payload['blocks'] ?? array(), 'name' ) );
		}
		$prepared = Static_Site_Importer_Site_Plan_Preparation::prepare_for_materialization( $plan, $args );
		if ( 'prepared' !== ( $prepared['status'] ?? '' ) ) {
			$receipt = isset( $prepared['receipt'] ) && is_array( $prepared['receipt'] ) ? $prepared['receipt'] : array();
			$error   = $receipt['errors'][0] ?? array();
			if ( 'failed' === ( $receipt['editability_report']['status'] ?? '' ) ) {
				return self::failed_editability_admission( $plan, $args, $compiled_import, $receipt );
			}
			// ssi-error-class: propagated
			return new WP_Error( (string) ( $error['code'] ?? 'static_site_importer_materialization_failed' ), (string) ( $error['message'] ?? 'WordPress site plan destination preflight failed.' ), $receipt );
		}
		$args = $prepared['args'];
		if ( 'prepare' === ( $args['runtime_lifecycle_phase'] ?? '' ) ) {
			$handle = Static_Site_Importer_Lifecycle_Compile_Checkpoint::create(
				$request_artifact,
				$request_args,
				array_merge(
					$compiled_import,
					array(
						'artifact' => $artifact,
						'args'     => $args,
					)
				),
				$checkpoint_owner,
				(string) ( $args['_static_site_importer_lifecycle_checkpoint_root'] ?? '' )
			);
			if ( is_wp_error( $handle ) ) {
				return $handle;
			}
			$dependencies = 'existing_theme' === ( $args['destination'] ?? '' )
				? array()
				: Static_Site_Importer_Dependency_Manager::materialize_lifecycle_dependencies( $lifecycle, $args );
			if ( is_wp_error( $dependencies ) ) {
				Static_Site_Importer_Lifecycle_Compile_Checkpoint::discard( $handle, (string) ( $args['_static_site_importer_lifecycle_checkpoint_root'] ?? '' ) );
				return $dependencies;
			}
			// Dependency install or activation may have created native content at
			// one of the source's own routes. Persist the run-owned page record so
			// the resumed runtime's preflight adopts exactly those pages instead of
			// rejecting them as pre-existing conflicts.
			$recorded = Static_Site_Importer_Lifecycle_Compile_Checkpoint::record_dependency_created_posts( $handle, $dependencies, (string) ( $args['_static_site_importer_lifecycle_checkpoint_root'] ?? '' ) );
			if ( is_wp_error( $recorded ) ) {
				Static_Site_Importer_Lifecycle_Compile_Checkpoint::discard( $handle, (string) ( $args['_static_site_importer_lifecycle_checkpoint_root'] ?? '' ) );
				return $recorded;
			}
			if ( $plan_checkpoint ) {
				$checkpoint['workspace']->cleanup( 'success' );
			}
			return array(
				'status'                       => 'dependencies_prepared',
				'runtime_lifecycle'            => $lifecycle,
				'dependencies'                 => $dependencies,
				'fresh_runtime'                => array(
					'request_id'              => (string) ( $args['runtime_lifecycle_invocation_id'] ?? '' ),
					'lifecycle_checkpoint_id' => $handle,
				),
				'runtime_lifecycle_checkpoint' => $handle,
			);
		}

		if ( is_array( $checkpoint ) ) {
			$claimed = Static_Site_Importer_Lifecycle_Compile_Checkpoint::claim( $checkpoint['workspace'] );
			if ( is_wp_error( $claimed ) ) {
				return $claimed;
			}
		}
		if ( 'existing_theme' === ( $args['destination'] ?? '' ) ) {
			$receipt = Static_Site_Importer_Site_Plan_Persistence::materialize_prepared( $prepared );
			if ( 'completed' !== ( $receipt['status'] ?? '' ) ) {
				$error = $receipt['errors'][0] ?? array();
				// ssi-error-class: propagated
				return new WP_Error( (string) ( $error['code'] ?? 'static_site_importer_materialization_failed' ), (string) ( $error['message'] ?? 'Existing-theme materialization failed.' ), $receipt );
			}
			if ( is_array( $checkpoint ) ) {
				$checkpoint['workspace']->cleanup( 'success' );
			}
			return self::public_result_from_wordpress_site_plan_receipt( $receipt, $args );
		}
		$result = Static_Site_Importer_Prepared_Plan_Application::materialize( $prepared, $lifecycle, $companion_payload, $gutenberg_gaps, $theme_materialization );
		if ( is_array( $checkpoint ) ) {
			$checkpoint['workspace']->cleanup( 'success' );
		}
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return self::project_materialization_result( $result, $args );
	}

	/**
	 * Attach a shared product-grid binding to compiler-declared product entities
	 * whose source finding proves a safe, canonical replacement anchor.
	 *
	 * Blocks Engine already declares seedable products for a detected
	 * `html_product_grid_fallback` (name, slug, regular_price, and a classic
	 * leaf selector) but no `bindings` anchor, because the finding alone
	 * carries no per-product canonical block-replacement location — SSI does
	 * not infer one from a selector (see docs/architecture/product-handoff-contract.md).
	 * The finding does carry the exact preserved fallback markup the whole
	 * grid region already compiles to (`readable_blocks`); every product
	 * detected inside that same grid safely shares that one exact,
	 * already-serialized region as a `commerce_collection` binding, so the
	 * generic entity/binding registry can resolve the whole grid to its
	 * seeded products through the same contract already proven for forms and
	 * single products, instead of the grid staying frozen source markup with
	 * no bindable anchor at all.
	 *
	 * A declaration the compiler already bound of its own accord is left
	 * untouched.
	 *
	 * @param array<string,mixed> $plan Compiled WordPress site plan.
	 * @return array<string,mixed>
	 */
	private static function attach_product_grid_bindings_to_runtime_declarations( array $plan ): array {
		$diagnostics  = isset( $plan['diagnostics'] ) && is_array( $plan['diagnostics'] ) ? $plan['diagnostics'] : array();
		$declarations = isset( $plan['runtime_declarations'] ) && is_array( $plan['runtime_declarations'] ) ? $plan['runtime_declarations'] : array();
		if ( empty( $diagnostics ) || empty( $declarations ) ) {
			return $plan;
		}

		$anchors_by_slug = Static_Site_Importer_Product_Finding_Materializer::product_grid_binding_anchors( $diagnostics );
		if ( empty( $anchors_by_slug ) ) {
			return $plan;
		}

		foreach ( $declarations as $index => $declaration ) {
			if ( ! is_array( $declaration ) || 'entity_collection' !== ( $declaration['kind'] ?? null ) || 'products' !== ( $declaration['type'] ?? null ) ) {
				continue;
			}
			$entities = isset( $declaration['payload']['entities'] ) && is_array( $declaration['payload']['entities'] ) ? $declaration['payload']['entities'] : array();
			foreach ( $entities as $entity_index => $entity ) {
				if ( ! is_array( $entity ) || ! empty( $entity['bindings'] ) ) {
					// A declaration the compiler already bound is left untouched.
					continue;
				}
				$slug   = isset( $entity['slug'] ) && is_scalar( $entity['slug'] ) ? (string) $entity['slug'] : '';
				$anchor = $anchors_by_slug[ $slug ] ?? null;
				if ( null === $anchor ) {
					continue;
				}
				$entities[ $entity_index ]['bindings'] = array(
					array(
						'schema'              => 'generic/block-binding/v1',
						'source_path'         => $anchor['source_path'],
						'search_block_markup' => $anchor['search_block_markup'],
						'occurrence'          => 1,
						'role'                => 'commerce_collection',
					),
				);
			}
			$declarations[ $index ]['payload']['entities'] = $entities;
		}
		$plan['runtime_declarations'] = $declarations;
		return $plan;
	}

	/** Build the normal failed-import evidence for a producer-required policy rejection. */
	private static function failed_editability_admission( array $plan, array $args, array $compiled_import, array $receipt ): WP_Error {
		$artifacts = Static_Site_Importer_Failed_Plan_Validation::build( $plan, $args, is_array( $compiled_import['compiled'] ?? null ) ? $compiled_import['compiled'] : array() );
		try {
			Static_Site_Importer_Failed_Plan_Validation::persist( $artifacts, (string) ( $args['failed_plan_report_destination'] ?? '' ) );
		} catch ( RuntimeException $error ) {
			return new WP_Error( 'static_site_importer_failed_plan_report_persistence_failed', $error->getMessage(), $receipt );
		}
		$prefix = (string) ( $args['failed_plan_artifact_prefix'] ?? '' );
		$data   = array_merge(
			$receipt,
			$artifacts,
			array(
				'import_report_summary' => $artifacts['import_report_summary'],
				'failed_plan_artifacts' => Static_Site_Importer_Failed_Plan_Validation::artifact_refs( $prefix ),
			)
		);
		return new WP_Error( 'static_site_importer_quality_gate_failed', 'Website artifact did not pass the producer-required editability policy.', $data );
	}

	/** Project one completed canonical lifecycle into the compatibility result envelope. */
	private static function project_materialization_result( array $result, array $args ) {
		Static_Site_Importer_Materialize_Timings::enter( 'materialize.report' );
		try {
			return self::public_result_from_wordpress_site_plan_receipt( $result['receipt'], $args, $result['lifecycle'], $result['dependencies'], $result['entities'] );
		} catch ( Throwable $error ) {
			$receipt = Static_Site_Importer_Persistence_Journal::rollback_receipt( $result['receipt'], 'static_site_importer_projection_write_failed' );
			$receipt['status'] = 'partial';
			$receipt['errors'][] = array(
				'code'    => 'static_site_importer_projection_write_failed',
				'message' => $error->getMessage(),
			);
			$stage = 'report_persistence' === (string) ( $args['inject_materialization_failure'] ?? '' ) ? 'report_persistence' : 'public_projection';
			Static_Site_Importer_Entity_Compensation::append( $receipt, $result['lifecycle'], $result['entities'], $stage, 'static_site_importer_projection_write_failed' );
			return new WP_Error( 'static_site_importer_projection_write_failed', 'Website materialization completed partially because a public projection could not be written.', $receipt );
		}
	}

	/**
	 * Project canonical materialization facts into the established public result envelope.
	 *
	 * @param array<string,mixed> $receipt  Materialization receipt.
	 * @param array<string,mixed> $args     Import args.
	 * @return array<string,mixed>
	 */
	private static function public_result_from_wordpress_site_plan_receipt( array $receipt, array $args, array $lifecycle = array(), array $dependencies = array(), array $entities = array() ): array {
		$plan  = $receipt['plan'];
		$theme = $receipt['theme'];
		$projection = Static_Site_Importer_Receipt_Projection::compose(
			$receipt,
			$args,
			$lifecycle,
			$dependencies,
			$entities,
			self::import_run_id( $args ),
			self::transformer_provenance(),
			Static_Site_Importer_Build_Provenance::describe()
		);
		$report   = $projection['report'];
		$manifest = $projection['manifest'];
		if ( ! empty( $args['batch_import'] ) ) {
			$previous_manifest = self::read_source_of_truth_manifest( $theme['dir'] . '/static-site-importer-manifest.json' );
			$manifest          = Static_Site_Importer_Receipt_Projection::merge_previous_manifest( $manifest, $previous_manifest );
		}
		$quality = Static_Site_Importer_Report_Diagnostics::finalize_report( $report, $args );
		$manifest['existing_matches'] = $receipt['existing_matches'] ?? array( 'pages' => array() );
		$existing_theme = 'existing_theme' === ( $args['destination'] ?? '' );
		$cleanup = $existing_theme ? array() : Static_Site_Importer_Generated_State_Reconciliation::cleanup_stale_generated_theme_files( $theme['dir'], $manifest, $args, $receipt );
		if ( is_wp_error( $cleanup ) ) {
			// ssi-error-class: propagated
			throw new RuntimeException( $cleanup->get_error_message() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The internal cleanup error is propagated as an exception message.
		}
		$manifest['cleanup'] = $cleanup;
		$final = Static_Site_Importer_Receipt_Projection::finalize( $report, $manifest, $plan, $receipt, $args, $quality );
		$validation = $final['validation'];
		$findings = $final['findings'];
		$theme_dir     = $theme['dir'];
		$manifest_path = '';
		if ( ! $existing_theme ) {
			$manifest_path = $theme_dir . '/static-site-importer-manifest.json';
			Static_Site_Importer_Journaled_Report_Writer::write( $manifest_path, $manifest, $receipt );
		}
		$report_path     = '';
		$validation_path = '';
		$findings_path   = '';
		if ( ! $existing_theme && ! empty( $args['write_theme_report_artifacts'] ) ) {
			$report_path     = $theme_dir . '/import-report.json';
			$validation_path = $theme_dir . '/import-validation-result.json';
			$findings_path   = $theme_dir . '/finding-packets.json';
			Static_Site_Importer_Journaled_Report_Writer::write( $report_path, $report->to_array(), $receipt );
			Static_Site_Importer_Journaled_Report_Writer::write( $validation_path, $validation, $receipt );
			Static_Site_Importer_Journaled_Report_Writer::write( $findings_path, $findings, $receipt );
		}
		$external_report_path            = '';
		$external_validation_result_path = '';
		$external_finding_packets_path   = '';
		if ( ! $existing_theme && '' !== trim( (string) ( $args['report'] ?? '' ) ) ) {
			$external_report_path            = (string) $args['report'];
			$external_dir                    = dirname( $external_report_path );
			$external_validation_result_path = trailingslashit( $external_dir ) . 'import-validation-result.json';
			$external_finding_packets_path   = trailingslashit( $external_dir ) . 'finding-packets.json';
			foreach ( array( $external_report_path, $external_validation_result_path, $external_finding_packets_path ) as $path ) {
				if ( ! Static_Site_Importer_Site_Plan_Preparation::safe_external_report_destination( $path ) ) {
					// ssi-error-class: integrity
					throw new RuntimeException( 'External report destination changed after preflight.' );
				}
			}
			Static_Site_Importer_Journaled_Report_Writer::write( $external_report_path, $report->to_array(), $receipt );
			Static_Site_Importer_Journaled_Report_Writer::write( $external_validation_result_path, $validation, $receipt );
			Static_Site_Importer_Journaled_Report_Writer::write( $external_finding_packets_path, $findings, $receipt );
		}
		if ( 'report_persistence' === (string) ( $args['inject_materialization_failure'] ?? '' ) ) {
			// ssi-error-class: programmer
			throw new RuntimeException( 'Injected report persistence failure.' );
		}
		Static_Site_Importer_Persistence_Journal::commit_receipt( $receipt );
		return array(
			'theme_slug'                      => $theme['slug'],
			'theme_name'                      => isset( $args['name'] ) ? (string) $args['name'] : $theme['slug'],
			'theme_dir'                       => $theme['dir'],
			'report_path'                     => $report_path,
			'validation_result_path'          => $validation_path,
			'finding_packets_path'            => $findings_path,
			'external_report_path'            => $external_report_path,
			'external_validation_result_path' => $external_validation_result_path,
			'external_finding_packets_path'   => $external_finding_packets_path,
			'manifest_path'                   => $manifest_path,
			'pages'                           => $receipt['completed']['pages'],
			'import_report'                   => $report->to_array(),
			'import_report_summary'           => $report['compact_summary'],
			'import_validation_result'        => $validation,
			'finding_packets'                 => $findings,
			'fixture_diagnostics'             => $final['fixture_diagnostics'],
			'quality'                         => $quality,
			'source_of_truth'                 => $manifest,
			'progress_events'                 => array(
				array(
					'schema'   => 'wp-codebox/live-progress-event/v1',
					'phase'    => 'ssi.materialization.completed',
					'progress' => array( 'percent' => 100 ),
				),
				array(
					'schema'   => 'wp-codebox/live-progress-event/v1',
					'phase'    => 'ssi.reporting.completed',
					'progress' => array( 'percent' => 100 ),
				),
				array(
					'schema'   => 'wp-codebox/live-progress-event/v1',
					'phase'    => 'ssi.saved.completed',
					'progress' => array( 'percent' => 100 ),
				),
			),
			'materialization_receipt'         => $receipt,
		);
	}

	/** @return array<string,mixed> */
	private static function read_source_of_truth_manifest( string $path ): array {
		if ( ! is_file( $path ) ) {
			return array();
		}
		$manifest = json_decode( (string) file_get_contents( $path ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads the prior importer-owned source-of-truth manifest for a resumable batch.
		return is_array( $manifest ) && 'static-site-importer/source-of-truth-manifest/v1' === ( $manifest['schema'] ?? '' ) ? $manifest : array();
	}

	/**
	 * Report the installed Blocks Engine compiler identity without projecting its result.
	 *
	 * @return array{package:string,version:string,reference:string}
	 */
	private static function transformer_provenance(): array {
		$package   = 'automattic/blocks-engine-php-transformer';
		$version   = '';
		$reference = '';
		$class     = '\\Composer\\InstalledVersions';

		if ( class_exists( $class ) && $class::isInstalled( $package ) ) {
			try {
				$pretty_version = $class::getPrettyVersion( $package );
				$version        = (string) ( '' !== $pretty_version ? $pretty_version : $version );
				if ( method_exists( $class, 'getReference' ) ) {
					$reference_value = $class::getReference( $package );
					$reference       = (string) ( '' !== $reference_value ? $reference_value : $reference );
				}
			} catch ( Throwable ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- Missing Composer metadata stays absent so downstream evidence stays incomplete.
			}
		}

		return array(
			'package'   => $package,
			'version'   => $version,
			'reference' => $reference,
		);
	}

	/**
	 * Build a stable import run id for report and provenance joins.
	 *
	 * @param array<string,mixed> $args Import args.
	 * @return string
	 */
	private static function import_run_id( array $args ): string {
		if ( isset( $args['import_run_id'] ) && is_scalar( $args['import_run_id'] ) && '' !== trim( (string) $args['import_run_id'] ) ) {
			return sanitize_key( (string) $args['import_run_id'] );
		}

		if ( function_exists( 'wp_generate_uuid4' ) ) {
			return 'ssi-' . wp_generate_uuid4();
		}

		return 'ssi-' . gmdate( 'YmdHis' ) . '-' . bin2hex( random_bytes( 4 ) );
	}

	/**
	 * Whether to persist report/validation/finding JSON into the generated theme.
	 *
	 * @param array<string,mixed> $args Import args.
	 * @return bool
	 */
	private static function write_theme_report_artifacts_enabled( array $args ): bool {
		if ( ! array_key_exists( 'write_theme_report_artifacts', $args ) ) {
			return false;
		}

		return false !== filter_var( $args['write_theme_report_artifacts'], FILTER_VALIDATE_BOOLEAN );
	}

	/**
	 * Extract artifact identity fields from the compiled result and import args.
	 *
	 * @param array<string,mixed> $compiled Compiler result envelope.
	 * @param array<string,mixed> $args     Import args.
	 * @return array<string,mixed>
	 */
	private static function source_artifact_reference_from_compiled( array $compiled, array $args = array() ): array {
		$reference  = isset( $args['source_artifact_reference'] ) && is_array( $args['source_artifact_reference'] ) ? $args['source_artifact_reference'] : array();
		$provenance = isset( $compiled['provenance'] ) && is_array( $compiled['provenance'] ) ? $compiled['provenance'] : array();
		$input      = isset( $compiled['input'] ) && is_array( $compiled['input'] ) ? $compiled['input'] : array();

		foreach ( array(
			'id'        => array( 'artifact_id', 'id', 'run_id' ),
			'hash'      => array( 'artifact_hash', 'hash', 'sha256' ),
			'hash_algo' => array( 'artifact_hash_algo', 'hash_algo' ),
		) as $target => $keys ) {
			if ( isset( $reference[ $target ] ) && is_scalar( $reference[ $target ] ) && '' !== trim( (string) $reference[ $target ] ) ) {
				continue;
			}
			foreach ( $keys as $key ) {
				foreach ( array( $args, $provenance, $input ) as $source ) {
					if ( isset( $source[ $key ] ) && is_scalar( $source[ $key ] ) && '' !== trim( (string) $source[ $key ] ) ) {
						$reference[ $target ] = (string) $source[ $key ];
						break 2;
					}
				}
			}
		}

		if ( ! isset( $reference['entrypoint'] ) && isset( $input['entry_path'] ) && is_scalar( $input['entry_path'] ) ) {
			$reference['entrypoint'] = (string) $input['entry_path'];
		}

		return array_filter(
			$reference,
			static fn ( $value ): bool => is_scalar( $value ) ? '' !== trim( (string) $value ) : ! empty( $value )
		);
	}
}
