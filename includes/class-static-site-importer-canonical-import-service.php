<?php
/**
 * Canonical application service for source imports and approved plans.
 *
 * @package StaticSiteImporter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Static_Site_Importer_Quality_Count_Keys' ) ) {
	require_once __DIR__ . '/class-static-site-importer-quality-count-keys.php';
}
if ( ! class_exists( 'Static_Site_Importer_Compiler_Limits' ) ) {
	require_once __DIR__ . '/class-static-site-importer-compiler-limits.php';
}
if ( ! class_exists( 'Static_Site_Importer_Direct_Artifact_Import' ) ) {
	require_once __DIR__ . '/class-static-site-importer-direct-artifact-import.php';
}
if ( ! class_exists( 'Static_Site_Importer_Original_Html_Import' ) ) {
	require_once __DIR__ . '/class-static-site-importer-original-html-import.php';
}
if ( ! class_exists( 'Static_Site_Importer_Portable_Source_Manifest' ) ) {
	require_once __DIR__ . '/class-static-site-importer-portable-source-manifest.php';
}
if ( ! class_exists( 'Static_Site_Importer_Figma_Import' ) ) {
	require_once __DIR__ . '/class-static-site-importer-figma-import.php';
}
if ( ! class_exists( 'Static_Site_Importer_Compiler_Diagnostic_Normalizer' ) ) {
	require_once __DIR__ . '/class-static-site-importer-compiler-diagnostic-normalizer.php';
}
if ( ! class_exists( 'Static_Site_Importer_Public_Error_Projection' ) ) {
	require_once __DIR__ . '/class-static-site-importer-public-error-projection.php';
}
if ( ! class_exists( 'Static_Site_Importer_Client_Script_Policy' ) ) {
	require_once __DIR__ . '/class-static-site-importer-client-script-policy.php';
}
if ( ! class_exists( 'Static_Site_Importer_Compilation_Preparation' ) ) {
	require_once __DIR__ . '/class-static-site-importer-compilation-preparation.php';
}

class Static_Site_Importer_Canonical_Import_Service {
	private const PAGE_CHOICE_KEYS = array( 'pages', 'page_routes', 'post_status', 'slug', 'navigation' );

	private static string $cli_report_destination = '';

	/**
	 * Run an import with an operator-owned CLI report destination.
	 *
	 * @param array<string,mixed> $input
	 * @return array<string,mixed>
	 */
	public static function import_with_cli_report( array $input, string $report ): array {
		$previous                     = self::$cli_report_destination;
		self::$cli_report_destination = $report;
		try {
			return self::import( $input );
		} finally {
			self::$cli_report_destination = $previous;
		}
	}

	/** @param array<string,mixed> $input @return array<string,mixed> */
	public static function import( array $input ): array {
		if ( 'walled' === ( $input['client_script_policy'] ?? '' ) ) {
			if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
				$input = Static_Site_Importer_Client_Script_Policy::force_inert( $input );
			} else {
				// The original-HTML renderer publishes scripts, not the block runtime.
				$input['conversion'] = 'blocks';
			}
		}
		$response = self::run_import( $input );
		if ( 'plan' === ( $input['operation'] ?? '' ) && Static_Site_Importer_Original_Html_Import::is_requested( $input ) ) {
			// A plan has no report to carry the finding.
			$unavailable               = Static_Site_Importer_Original_Html_Import::unavailable_reason( $input, (string) ( $input['source']['type'] ?? '' ), 'plan' );
			$response['diagnostics']   = is_array( $response['diagnostics'] ?? null ) ? $response['diagnostics'] : array();
			$response['diagnostics'][] = Static_Site_Importer_Original_Html_Import::unavailable_finding( $unavailable );
		}
		if ( 'plan' === ( $input['operation'] ?? '' ) && ! empty( $response['success'] ) && isset( $response['plan'] ) && empty( $response['continuation'] ) ) {
			$signature = self::plan_signature( $response );
			if ( null === $signature ) {
				return self::error( 'static_site_importer_plan_signature_invalid', 'The plan response could not be signed.' );
			}
			$response['signature'] = $signature;
		}
		return $response;
	}

	/** @param array<string,mixed> $input @return array<string,mixed> */
	private static function run_import( array $input ): array {
		if ( array_key_exists( 'report', $input ) ) {
			return self::error( 'static_site_importer_report_destination_forbidden', 'Report destinations are owned by the importer and are not accepted through Abilities.' );
		}
		$source    = isset( $input['source'] ) && is_array( $input['source'] ) ? $input['source'] : array();
		$type      = (string) ( $source['type'] ?? '' );
		$operation = (string) ( $input['operation'] ?? 'apply' );
		if ( ! in_array( $operation, array( 'plan', 'apply' ), true ) ) {
			return self::error( 'static_site_importer_invalid_import_operation', 'operation must be plan or apply.' );
		}
		if ( 'apply' === $operation && isset( $input['plan'] ) && is_array( $input['plan'] ) ) {
			return self::apply_approved_plan( $input );
		}
		if ( ! in_array( $type, array( 'html', 'files', 'zip', 'url', 'figma' ), true ) ) {
			return self::error( 'static_site_importer_invalid_import_source', 'source.type must be html, files, zip, url, or figma.' );
		}
		if ( ! in_array( $input['conversion'] ?? 'blocks', array( 'blocks', 'original_html' ), true ) ) {
			return self::error( 'static_site_importer_invalid_conversion', 'conversion must be blocks or original_html.' );
		}
		$original_html = false;
		if ( Static_Site_Importer_Original_Html_Import::is_requested( $input ) ) {
			$unavailable   = Static_Site_Importer_Original_Html_Import::unavailable_reason( $input, $type, $operation );
			$original_html = '' === $unavailable;
			if ( ! $original_html ) {
				$input = Static_Site_Importer_Content_Policy::with_intake_findings( $input, array( Static_Site_Importer_Original_Html_Import::unavailable_finding( $unavailable ) ) );
			}
		}
		if ( 'url' !== $type && '' !== (string) ( $source['import_id'] ?? '' ) ) {
			$args   = self::direct_artifact_args( $input );
			$result = Static_Site_Importer_Direct_Artifact_Import::resume( (string) $source['import_id'], $args, $type, $operation, $source );
			return is_wp_error( $result ) ? self::error( (string) $result->get_error_code(), $result->get_error_message(), $result->get_error_data() ) : $result;
		}

		$provenance = array( 'type' => $type );
		$reference  = (string) ( $source['ref'] ?? '' );
		if ( 'zip' === $type && ! empty( $source['zip']['staged_path'] ) ) {
			return self::error( 'static_site_importer_staged_archive_forbidden', 'Staged archive paths must come from a server-owned opaque reference resolver.' );
		}
		if ( 'figma' === $type && ! empty( $source['figma_file']['staged_path'] ) && '' === $reference ) {
			return self::error( 'static_site_importer_staged_figma_forbidden', 'Staged Figma paths must come from a server-owned opaque reference resolver.' );
		}
		if ( '' !== $reference ) {
			$resolved = apply_filters( 'static_site_importer_resolve_source_reference', null, $reference, $type, $input );
			if ( ! is_array( $resolved ) ) {
				return self::error( 'static_site_importer_source_reference_unresolved', 'The opaque source reference was not resolved by a server-owned resolver.' );
			}
			$resolved_source = isset( $resolved['source'] ) && is_array( $resolved['source'] ) ? $resolved['source'] : $resolved;
			if ( isset( $resolved_source['type'] ) && $type !== (string) $resolved_source['type'] ) {
				return self::error( 'static_site_importer_source_reference_type_mismatch', 'The resolved source type does not match the requested source type.' );
			}
			$source     = array_merge( $source, $resolved_source, array( 'type' => $type ) );
			$provenance = array_merge( $provenance, array( 'ref' => $reference ), isset( $resolved['provenance'] ) && is_array( $resolved['provenance'] ) ? $resolved['provenance'] : array() );
			if ( isset( $resolved['payload_reader'] ) && is_object( $resolved['payload_reader'] ) ) {
				$payload_reader = $resolved['payload_reader'];
			}
		}
		if ( 'url' === $type ) {
			if ( 'apply' === $operation ) {
				return self::error( 'static_site_importer_url_apply_requires_plan', 'Apply a completed URL import by supplying its approved canonical plan.' );
			}
			return self::import_url_operation( $input, $source );
		}

		if ( 'figma' === $type ) {
			$input['source'] = $source;
			$prepared        = Static_Site_Importer_Figma_Import::prepare_import( $input );
			if ( is_wp_error( $prepared ) ) {
				return self::error( (string) $prepared->get_error_code(), $prepared->get_error_message(), $prepared->get_error_data() );
			}
			$artifact   = $prepared['artifact'];
			$input      = array_merge( $input, $prepared['input'] );
			$provenance = array_merge( $provenance, isset( $artifact['provenance'] ) && is_array( $artifact['provenance'] ) ? $artifact['provenance'] : array() );
		} else {
			$intake_findings = is_array( $resolved['intake_findings'] ?? null ) ? $resolved['intake_findings'] : array();
			$runtime_source  = array(
				'entrypoint' => (string) ( $source['entrypoint'] ?? '' ),
				'metadata'   => isset( $source['metadata'] ) && is_array( $source['metadata'] ) ? $source['metadata'] : array(),
			);
			if ( 'html' === $type ) {
				$runtime_source['html'] = (string) ( $source['html'] ?? '' );
			} elseif ( 'files' === $type ) {
				$runtime_source['files'] = isset( $source['files'] ) && is_array( $source['files'] ) ? $source['files'] : array();
			} elseif ( ! empty( $source['zip']['staged_path'] ) ) {
				$archive_reports         = isset( $runtime_source['metadata']['reports'] ) ? (array) $runtime_source['metadata']['reports'] : null;
				$runtime_source['files'] = static_site_importer_staged_archive_files( $source['zip'], true, $intake_findings, $archive_reports );
				if ( is_wp_error( $runtime_source['files'] ) ) {
					return self::error( (string) $runtime_source['files']->get_error_code(), $runtime_source['files']->get_error_message(), $runtime_source['files']->get_error_data() );
				}
				if ( null !== $archive_reports && ! isset( $runtime_source['metadata']['reports'] ) ) {
					$runtime_source['metadata']['reports'] = $archive_reports;
				}
				$payload_reader = static_site_importer_staged_archive_payload_reader( $source['zip'] );
				if ( is_wp_error( $payload_reader ) ) {
					return self::error( (string) $payload_reader->get_error_code(), $payload_reader->get_error_message(), $payload_reader->get_error_data() );
				}
				// Staged archives carry the bounded contract their payload
				// references were verified against.
				if ( ! isset( $runtime_source['metadata']['compiler_limits'] ) ) {
					$runtime_source['metadata']['compiler_limits'] = static_site_importer_staged_archive_compiler_limits();
				}
			} else {
				$runtime_source['archive'] = isset( $source['zip'] ) && is_array( $source['zip'] ) ? $source['zip'] : array();
			}
			// Every source declares a compiler contract; an undeclared one falls
			// back to the compiler's 500-file default and truncates large sites.
			if ( ! isset( $runtime_source['metadata']['compiler_limits'] ) ) {
				$runtime_source['metadata']['compiler_limits'] = Static_Site_Importer_Compiler_Limits::resolve();
			}
			if ( ! function_exists( 'static_site_importer_source_runtime' ) ) {
				return self::error( 'static_site_importer_source_normalizer_unavailable', 'The canonical source normalizer is unavailable.' );
			}
			$runtime = static_site_importer_source_runtime( $runtime_source, $payload_reader ?? null );
			if ( is_wp_error( $runtime ) ) {
				return self::error( (string) $runtime->get_error_code(), $runtime->get_error_message(), $runtime->get_error_data() );
			}
			$runtime_artifact = $runtime['artifact'];
			$intake_findings  = array_merge( $intake_findings, is_array( $runtime['source_metadata']['intake_findings'] ?? null ) ? $runtime['source_metadata']['intake_findings'] : array() );
			if ( array() !== $intake_findings ) {
				// Intake warnings surface as report diagnostics through the import args.
				$input['source_metadata']                    = is_array( $input['source_metadata'] ?? null ) ? $input['source_metadata'] : array();
				$input['source_metadata']['intake_findings'] = array_merge( is_array( $input['source_metadata']['intake_findings'] ?? null ) ? $input['source_metadata']['intake_findings'] : array(), $intake_findings );
			}
			$source_path  = is_string( $input['source_metadata']['source_path'] ?? null ) ? trim( $input['source_metadata']['source_path'] ) : '';
			$source_parts = '' !== $source_path ? ( function_exists( 'wp_parse_url' ) ? wp_parse_url( $source_path ) : parse_url( $source_path ) ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Standalone import smoke tests run without WordPress URL helpers.
			if (
				! isset( $runtime_artifact['provenance']['source_url'] ) &&
				is_array( $source_parts ) &&
				in_array( strtolower( (string) ( $source_parts['scheme'] ?? '' ) ), array( 'http', 'https' ), true ) &&
				'' !== (string) ( $source_parts['host'] ?? '' ) &&
				! isset( $source_parts['user'], $source_parts['pass'] )
			) {
				$runtime_artifact['provenance'] = array_merge(
					is_array( $runtime_artifact['provenance'] ?? null ) ? $runtime_artifact['provenance'] : array(),
					array( 'source_url' => $source_path )
				);
			}
			$artifact = Static_Site_Importer_Portable_Source_Manifest::project( $runtime_artifact, $payload_reader ?? null );
			if ( is_wp_error( $artifact ) ) {
				return self::error( (string) $artifact->get_error_code(), $artifact->get_error_message(), $artifact->get_error_data() );
			}
			$provenance = array_merge(
				$provenance,
				array(
					'provider'        => $runtime['provider'],
					'source_metadata' => $runtime['source_metadata'],
				)
			);
		}
		if ( empty( $artifact ) ) {
			return self::error( 'static_site_importer_missing_website_artifact', 'The source did not normalize to a website artifact.' );
		}
		$args = self::direct_artifact_args( $input );
		if ( $original_html ) {
			$result = Static_Site_Importer_Original_Html_Import::run( $artifact, $args, $payload_reader ?? null );
			return is_wp_error( $result ) ? self::error( (string) $result->get_error_code(), $result->get_error_message(), $result->get_error_data() ) : array( 'operation' => $operation ) + self::success( $result, $input );
		}
		if ( 'resume' === $args['runtime_lifecycle_phase'] ) {
			return self::error( 'static_site_importer_direct_artifact_import_id_required', 'Resume a direct artifact import with its import_id and without replacement source data.' );
		}
		if ( 'apply' === $operation && '' === $args['runtime_lifecycle_phase'] ) {
			$args['runtime_lifecycle_phase']         = 'prepare';
			$args['runtime_lifecycle_invocation_id'] = self::lifecycle_invocation_id();
		}
		$resumable = Static_Site_Importer_Direct_Artifact_Import::find_resumable( $artifact, $args, $type, $operation );
		if ( '' !== $resumable ) {
			$result = Static_Site_Importer_Direct_Artifact_Import::resume(
				$resumable,
				$args,
				$type,
				$operation,
				array(
					'type'      => $type,
					'import_id' => $resumable,
				)
			);
			if ( ! is_wp_error( $result ) ) {
				return $result;
			}
			if ( ! self::discovered_resume_may_restart( $result ) ) {
				return self::error( (string) $result->get_error_code(), $result->get_error_message(), $result->get_error_data() );
			}
		}
		$result = Static_Site_Importer_Direct_Artifact_Import::start( $artifact, $args, $type, $operation, $provenance, $payload_reader ?? null );
		return is_wp_error( $result ) ? self::error( (string) $result->get_error_code(), $result->get_error_message(), $result->get_error_data() ) : $result;
	}

	/** @param array<string,mixed> $input @return array<string,mixed> */
	private static function direct_artifact_args( array $input ): array {
		$args = Static_Site_Importer_Website_Artifact_Import_Input::normalize( $input );
		if ( '' !== $args['runtime_lifecycle_phase'] ) {
			$args['runtime_lifecycle_invocation_id'] = self::lifecycle_invocation_id();
		}
		if ( '' !== self::$cli_report_destination ) {
			$args['report'] = self::$cli_report_destination;
		}
		return $args;
	}

	private static function lifecycle_invocation_id(): string {
		return function_exists( 'wp_generate_uuid4' ) ? wp_generate_uuid4() : '';
	}

	/**
	 * Whether a discovered-run resume refusal may safely fall back to a fresh start.
	 *
	 * Identity refusals mean the retained run simply is not this request's run,
	 * so starting fresh matches the pre-discovery behavior. Anything else — the
	 * materialization-ambiguity fence included — is the run's real outcome and
	 * must surface instead of being masked by a silent second run.
	 */
	private static function discovered_resume_may_restart( WP_Error $error ): bool {
		return in_array(
			(string) $error->get_error_code(),
			array(
				'static_site_importer_invalid_direct_artifact_import_id',
				'static_site_importer_direct_artifact_run_not_found',
				'static_site_importer_direct_artifact_run_mismatch',
				'static_site_importer_direct_artifact_implementation_changed',
				'static_site_importer_direct_artifact_run_expired',
			),
			true
		);
	}

	/** @param array<string,mixed> $input @return array<string,mixed> */
	public static function apply_approved_plan( array $input ): array {
		$approved  = $input['plan'] ?? null;
		$signature = $approved['signature'] ?? null;
		if ( ! is_string( $signature ) || ! is_array( $approved['plan'] ?? null ) ) {
			return self::error( 'static_site_importer_plan_signature_invalid', 'Apply requires an intact plan response from this site.' );
		}
		unset( $approved['signature'] );
		$expected = self::plan_signature( $approved );
		if ( null === $expected || ! hash_equals( $expected, $signature ) ) {
			return self::error( 'static_site_importer_plan_signature_invalid', 'Apply requires an intact plan response from this site.' );
		}
		$plan   = $approved['plan'];
		$source = isset( $input['source'] ) && is_array( $input['source'] ) ? $input['source'] : ( $approved['source'] ?? array() );
		if ( 'url' === ( $source['type'] ?? '' ) ) {
			$runtime = Static_Site_Importer_URL_Import_Runtime::approved_plan_runtime( $source, $plan );
			if ( is_wp_error( $runtime ) ) {
				return self::error( (string) $runtime->get_error_code(), $runtime->get_error_message(), $runtime->get_error_data() );
			}
			$workspace = $runtime['workspace'];
			$lock      = $workspace->acquire_lock( 'application.lock' );
			if ( is_wp_error( $lock ) ) {
				return self::error( (string) $lock->get_error_code(), $lock->get_error_message() );
			}
			try {
				// Refresh only mutable application state, not the site-sized plan.
				$application = Static_Site_Importer_URL_Import_Runtime::plan_application_state( $workspace );
				if ( is_wp_error( $application ) ) {
					return self::error( (string) $application->get_error_code(), $application->get_error_message() );
				}
				$runtime['application'] = $application;
				return self::apply_retained_url_plan( $input, $runtime );
			} finally {
				$workspace->release_lock( $lock );
			}
		}
		$payload_reader = self::approved_plan_payload_reader( $input, $approved );
		if ( is_wp_error( $payload_reader ) ) {
			return self::error( (string) $payload_reader->get_error_code(), $payload_reader->get_error_message(), $payload_reader->get_error_data() );
		}
		$classic = isset( $approved['classic_materialization'] ) && is_array( $approved['classic_materialization'] ) ? $approved['classic_materialization'] : null;
		if ( is_array( $classic ) ) {
			$artifact   = $classic['artifact'] ?? null;
			$projection = $classic['projection'] ?? null;
			$args       = $classic['normalized_args'] ?? null;
			if ( 'static-site-importer/classic-plan-input/v2' !== ( $classic['schema'] ?? '' ) || ! is_array( $args ) || 'classic' !== ( $args['theme_materialization'] ?? '' ) || ! is_array( $artifact ) || ! is_array( $projection ) || ! is_array( $classic['plan_identity'] ?? null ) || ( $plan['plan_identity'] ?? null ) !== $classic['plan_identity'] || hash( 'sha256', (string) wp_json_encode( $artifact ) ) !== ( $classic['artifact_hash'] ?? '' ) || hash( 'sha256', (string) wp_json_encode( $projection ) ) !== ( $classic['projection_hash'] ?? '' ) ) {
				return self::error( 'static_site_importer_classic_plan_input_changed', 'The approved classic artifact or projection does not match its immutable plan input.' );
			}
			$projection_hash = $classic['projection_hash'];
			$rebuilt         = Static_Site_Importer_Classic_Theme_Projection::build( $artifact, $plan );
			if ( is_wp_error( $rebuilt ) || hash( 'sha256', (string) wp_json_encode( $rebuilt ) ) !== $projection_hash ) {
				return self::error( 'static_site_importer_classic_projection_changed', 'The approved classic projection could not be reproduced from its immutable artifact.' );
			}
			unset( $args['report'], $args['failed_plan_report_destination'], $args['failed_plan_artifact_prefix'] );
			if ( '' !== self::$cli_report_destination ) {
				$args['report'] = self::$cli_report_destination;
			}
			$args['approved_classic_plan_identity']   = $classic['plan_identity'];
			$args['approved_classic_projection_hash'] = (string) $projection_hash;
			$import_id                                = (string) ( $source['import_id'] ?? '' );
			$source_type                              = (string) ( $approved['source']['type'] ?? $source['type'] ?? 'files' );
			$transport                                = self::direct_artifact_args( $input );
			foreach ( array( 'runtime_lifecycle_phase', 'runtime_lifecycle_request_id', 'runtime_lifecycle_invocation_id', 'runtime_lifecycle_checkpoint' ) as $key ) {
				unset( $args[ $key ] );
				if ( isset( $transport[ $key ] ) ) {
					$args[ $key ] = $transport[ $key ];
				}
			}
			if ( '' === $import_id && empty( $args['runtime_lifecycle_phase'] ) ) {
				$args['runtime_lifecycle_phase']         = 'prepare';
				$args['runtime_lifecycle_invocation_id'] = self::lifecycle_invocation_id();
			}
			$result = '' !== $import_id
				? Static_Site_Importer_Direct_Artifact_Import::resume( $import_id, $args, $source_type, 'apply', array(
					'type'      => $source_type,
					'import_id' => $import_id,
				) )
				: Static_Site_Importer_Direct_Artifact_Import::start( $artifact, $args, $source_type, 'apply', array(), $payload_reader );
			if ( is_wp_error( $result ) ) {
				return self::error( (string) $result->get_error_code(), $result->get_error_message(), $result->get_error_data() );
			}
			return empty( $result['continuation'] ) && ! empty( $result['success'] ) ? array_merge(
				$result,
				array(
					'plan'                  => $plan,
					'applied_plan'          => $plan,
					'applied_plan_identity' => $classic['plan_identity'],
				)
			) : $result;
		}
		$input = array_merge(
			self::page_choices( is_array( $approved['page_choices'] ?? null ) ? $approved['page_choices'] : array() ),
			array_intersect_key( $input, Static_Site_Importer_Website_Artifact_Import_Input::SCHEMA_PROPERTIES )
		);
		if ( is_object( $payload_reader ) ) {
			$input['_static_site_importer_payload_reader'] = $payload_reader;
		}
		$input['destination'] = $approved['destination'] ?? ( $input['destination'] ?? 'generated_theme' );
		$input['plan']        = $plan;
		$receipt              = self::materialize_wordpress_site_plan( $input );
		$success              = 'completed' === ( $receipt['status'] ?? '' );
		if ( $success ) {
			require_once __DIR__ . '/class-static-site-importer-receipt-projection.php';
			require_once __DIR__ . '/class-static-site-importer-block-document-reporter.php';
			require_once __DIR__ . '/class-static-site-importer-report-diagnostics.php';
			$projection                          = Static_Site_Importer_Receipt_Projection::compose( $receipt, $input, array(), array(), array(), '', array(), array() );
			$report                              = $projection['report'];
			$receipt['quality']                  = Static_Site_Importer_Report_Diagnostics::finalize_report( $report, $input );
			$receipt['import_report_summary']    = $report['compact_summary'];
			$receipt['import_validation_result'] = $report['import_validation_result'];
			return array_merge(
				array(
					'operation' => 'apply',
					'plan'      => $plan,
					'error'     => null,
				),
				self::success( $receipt, $input, false )
			);
		}
		return array(
			'success'   => $success,
			'operation' => 'apply',
			'plan'      => $plan,
			'result'    => $receipt,
			'error'     => $receipt['errors'][0] ?? array(
				'code'    => 'static_site_importer_materialization_failed',
				'message' => 'The approved plan could not be materialized.',
			),
		);
	}

	/** Apply one admitted phase using the normal companion/provider lifecycle. */
	private static function apply_retained_url_plan( array $input, array $runtime ): array {
		// The server owns lifecycle transport for an approved URL application.
		unset( $input['runtime_lifecycle_phase'], $input['runtime_lifecycle_checkpoint'], $input['runtime_lifecycle_request_id'] );
		$args_hash   = self::handoff_hash( self::direct_artifact_args( $input ) );
		$application = $runtime['application'];
		if ( ! empty( $application ) && ( $application['args_hash'] ?? '' ) !== $args_hash ) {
			return self::error( 'static_site_importer_url_apply_options_changed', 'The approved URL application options changed during continuation.' );
		}
		if ( isset( $application['response'] ) ) {
			return $application['response'];
		}
		if ( ! empty( $application['checkpoint'] ) ) {
			if ( empty( $application['import_id'] ) ) {
				return self::error( 'static_site_importer_url_application_restart_required', 'This URL application was prepared by an older importer. Create and approve a new URL plan to restart it.' );
			}
			$input['runtime_lifecycle_phase']      = 'resume';
			$input['runtime_lifecycle_checkpoint'] = $application['checkpoint'];
			$input['runtime_lifecycle_request_id'] = $application['request_id'];
		} else {
			$input['runtime_lifecycle_phase'] = 'prepare';
		}
		$args = self::direct_artifact_args( $input );

		// The URL run admitted its collection once; its findings join this import's report.
		$args = Static_Site_Importer_Content_Policy::with_intake_findings( $args, is_array( $runtime['terminal']['intake_findings'] ?? null ) ? $runtime['terminal']['intake_findings'] : array() );

		$import_id = (string) ( $application['import_id'] ?? '' );
		$result    = '' !== $import_id
			? Static_Site_Importer_Direct_Artifact_Import::resume( $import_id, $args, 'url', 'apply', array(
				'type'      => 'url',
				'import_id' => $import_id,
			) )
			: Static_Site_Importer_Direct_Artifact_Import::start( $runtime['terminal']['artifact'], $args, 'url', 'apply', array(), $runtime['payload_reader'], $runtime['terminal']['compiled_artifact_result'] );
		if ( is_wp_error( $result ) ) {
			return self::error( (string) $result->get_error_code(), $result->get_error_message(), $result->get_error_data() );
		}
		$state = array( 'args_hash' => $args_hash );
		if ( ! empty( $result['continuation'] ) ) {
			$state['import_id']  = $result['import_id'];
			$state['checkpoint'] = $result['result']['runtime_lifecycle_checkpoint'] ?? '';
			$state['request_id'] = $result['result']['fresh_runtime']['request_id'] ?? '';
			// The URL acquisition ID and direct application ID are different handles.
			$result['import_id'] = $runtime['record']['identity'];
		} else {
			unset( $result['import_id'] );
			$state['response'] = $result;
		}
		$saved = Static_Site_Importer_URL_Import_Runtime::checkpoint_plan_application( $runtime, $state );
		return is_wp_error( $saved ) ? self::error( (string) $saved->get_error_code(), $saved->get_error_message() ) : $result;
	}

	/** @param array<string,mixed> $input @return array<string,mixed> */
	public static function materialize_wordpress_site_plan( array $input ): array {
		return Static_Site_Importer_Site_Plan_Persistence::materialize( isset( $input['plan'] ) && is_array( $input['plan'] ) ? $input['plan'] : array(), $input );
	}

	/** Bind an unsigned plan read from an explicit WP-CLI file before transporting it to an import worker. */
	public static function bind_cli_plan( array $plan ): array {
		if ( ! defined( 'WP_CLI' ) || ! WP_CLI || array_key_exists( 'signature', $plan ) ) {
			return $plan;
		}
		if ( ! isset( $plan['plan'] ) ) {
			$plan = array( 'plan' => $plan );
		}
		if ( is_array( $plan['classic_materialization']['normalized_args'] ?? null ) ) {
			$plan['classic_materialization']['normalized_args'] = array_intersect_key(
				$plan['classic_materialization']['normalized_args'],
				Static_Site_Importer_Website_Artifact_Import_Input::SCHEMA_PROPERTIES
			);
		}
		$plan['signature'] = self::plan_signature( $plan );
		return $plan;
	}

	/** @param array<string,mixed> $envelope Complete plan response without its signature. */
	private static function plan_signature( array $envelope ): ?string {
		$json = wp_json_encode( self::canonical_plan_value( $envelope ) );
		if ( false === $json ) {
			return null;
		}
		$key = hash_hmac( 'sha256', 'static-site-importer/plan-envelope/v1:' . get_current_blog_id(), wp_salt( 'auth' ), true );
		return hash_hmac( 'sha256', $json, $key );
	}

	/** Sort object keys without changing list order or conflating numeric maps with lists. */
	private static function canonical_plan_value( mixed $value ): mixed {
		if ( ! is_array( $value ) ) {
			return $value;
		}
		if ( array_is_list( $value ) ) {
			return array_map( array( self::class, __FUNCTION__ ), $value );
		}
		ksort( $value, SORT_STRING );
		return (object) array_map( array( self::class, __FUNCTION__ ), $value );
	}

	/** @param array<string,mixed> $args @return array<string,mixed> */
	private static function page_choices( array $args ): array {
		return array_intersect_key( $args, array_flip( self::PAGE_CHOICE_KEYS ) );
	}

	/** @param array<array-key,mixed> $value */
	public static function handoff_hash( array $value ): string {
		return hash( 'sha256', (string) wp_json_encode( self::handoff_hashable( $value ) ) );
	}

	/** @param array<array-key,mixed> $value @return array<array-key,mixed> */
	private static function handoff_hashable( array $value ): array {
		foreach ( $value as &$item ) {
			if ( is_array( $item ) ) {
				$item = self::handoff_hashable( $item );
			}
		}
		unset( $item );
		if ( ! array_is_list( $value ) ) {
			ksort( $value, SORT_STRING );
		}
		return $value;
	}

	/** @param array<string,mixed> $artifact @param array<string,mixed> $args @param array<string,mixed> $provenance @return array<string,mixed> */
	public static function plan_artifact( array $artifact, array $args, string $type, array $provenance ): array {
		$compiled = Static_Site_Importer_Compilation_Preparation::compile_website_artifact( $artifact, $args );
		if ( is_wp_error( $compiled ) ) {
			return self::error( (string) $compiled->get_error_code(), $compiled->get_error_message(), $compiled->get_error_data() );
		}
		$destination_diagnostics = array();
		if ( class_exists( 'Static_Site_Importer_Site_Plan_Preparation' ) ) {
			$prepared                = Static_Site_Importer_Site_Plan_Preparation::prepare( $compiled['plan'], $compiled['args'] );
			$destination_diagnostics = $prepared['diagnostics'] ?? $prepared['receipt']['diagnostics'] ?? array();
			if ( 'rejected' === ( $prepared['status'] ?? '' ) && 'post_conflict' !== ( $prepared['receipt']['errors'][0]['code'] ?? '' ) ) {
				$error = $prepared['receipt']['errors'][0] ?? array();
				return self::error( (string) ( $error['code'] ?? 'invalid_page_choices' ), (string) ( $error['code'] ?? 'Invalid page choices.' ), $prepared['receipt'] );
			}
		}
		$script_report = $compiled['args']['client_script_policy_report'] ?? array();
		$response      = array(
			'success'      => true,
			'operation'    => 'plan',
			'pages'        => class_exists( 'Static_Site_Importer_Page_Choices' ) ? Static_Site_Importer_Page_Choices::rows( $prepared['resolved']['pages'] ?? $prepared['receipt']['plan']['pages'] ?? $compiled['plan']['pages'] ) : array(),
			'navigation'   => $prepared['navigation'] ?? array(),
			'page_choices' => self::page_choices( $args ),
			'destination'  => $args['destination'] ?? 'generated_theme',
			'plan'         => $compiled['plan'],
			'diagnostics'  => array_merge(
				$destination_diagnostics,
				is_array( $compiled['plan']['diagnostics'] ?? null ) ? $compiled['plan']['diagnostics'] : array(),
				Static_Site_Importer_Compiler_Diagnostic_Normalizer::normalize( is_array( $compiled['args']['compiler_diagnostics'] ?? null ) ? $compiled['args']['compiler_diagnostics'] : array() )
			),
			'quality'      => $compiled['plan']['quality'] ?? array(),
			'source'       => array(
				'type'       => $type,
				'identity'   => hash( 'sha256', (string) wp_json_encode( $artifact ) ),
				'provenance' => $provenance,
			),
		);
		if ( 'walled' === ( $script_report['requested_policy'] ?? $script_report['policy'] ?? '' ) ) {
			$response['client_script_policy'] = $script_report;
		}
		if ( 'classic' === ( $compiled['args']['theme_materialization'] ?? '' ) ) {
			$classic_args = $compiled['args'];
			unset( $classic_args['_static_site_importer_payload_reader'], $classic_args['compiled_artifact_result'], $classic_args['_static_site_importer_precompiled_source'], $classic_args['_static_site_importer_lifecycle_reference_backed'], $classic_args['failed_plan_report_destination'], $classic_args['failed_plan_artifact_prefix'], $classic_args['report'] );
			$encoded_artifact                    = wp_json_encode( $compiled['artifact'] );
			$encoded_projection                  = wp_json_encode( $compiled['args']['classic_theme_projection'] ?? array() );
			$response['classic_materialization'] = array(
				'schema'          => 'static-site-importer/classic-plan-input/v2',
				'plan_identity'   => $compiled['plan']['plan_identity'] ?? array(),
				'artifact_hash'   => hash( 'sha256', false !== $encoded_artifact ? $encoded_artifact : '' ),
				'projection_hash' => hash( 'sha256', false !== $encoded_projection ? $encoded_projection : '' ),
				'artifact'        => $compiled['artifact'],
				'projection'      => $compiled['args']['classic_theme_projection'],
				'normalized_args' => $classic_args,
			);
		}
		$figma_transform_report = isset( $args['source_metadata']['figma_transform_report'] ) && is_array( $args['source_metadata']['figma_transform_report'] ) ? $args['source_metadata']['figma_transform_report'] : array();
		if ( ! empty( $figma_transform_report ) ) {
			$bounded                            = self::bound_success_result( array(), array( 'figma_transform_report' => $figma_transform_report ) );
			$response['figma_transform_report'] = self::figma_transform_report_response( $figma_transform_report, $bounded['response_artifacts']['artifacts']['figma_transform_report'] ?? array() );
			$response['response_artifacts']     = $bounded['response_artifacts'] ?? array();
		}
		return $response;
	}

	/** @param array<string,mixed> $input @param array<string,mixed> $source @return array<string,mixed> */
	public static function import_url_operation( array $input, array $source ): array {
		$url_input = array_merge(
			$input,
			array(
				'url'       => (string) ( $source['url'] ?? '' ),
				'import_id' => (string) ( $source['import_id'] ?? '' ),
			)
		);
		if ( '' !== self::$cli_report_destination ) {
			$url_input['report'] = self::$cli_report_destination;
		}
		$result = Static_Site_Importer_URL_Import_Runtime::run_operation( $url_input );
		if ( is_wp_error( $result ) ) {
			return self::error( (string) $result->get_error_code(), $result->get_error_message(), $result->get_error_data() );
		}
		$continuation = array(
			'success'               => true,
			'operation'             => (string) ( $input['operation'] ?? 'apply' ),
			'import_id'             => (string) ( $result['import_id'] ?? '' ),
			'continuation'          => ! empty( $result['continuation'] ),
			'continuation_reason'   => (string) ( $result['continuation_reason'] ?? '' ),
			'import_report_summary' => is_array( $result['import_report_summary'] ?? null ) ? $result['import_report_summary'] : array(),
			'url_batch_run'         => is_array( $result['url_batch_run'] ?? null ) ? $result['url_batch_run'] : array(),
		);
		if ( ! empty( $result['continuation'] ) ) {
			return $continuation;
		}
		$terminal = is_array( $result['terminal_batch_result'] ?? null ) ? $result['terminal_batch_result'] : array();
		if ( 'plan' !== ( $input['operation'] ?? 'apply' ) ) {
			return array_merge( $continuation, self::success( $result, $input ) );
		}
		if ( ! is_array( $terminal['plan'] ?? null ) ) {
			return self::error( 'static_site_importer_url_plan_missing', 'The completed URL acquisition did not produce a canonical plan.' );
		}
		$response = array_merge(
			$continuation,
			array(
				'plan'        => $terminal['plan'],
				'diagnostics' => array_merge( is_array( $continuation['url_batch_run']['diagnostics'] ?? null ) ? $continuation['url_batch_run']['diagnostics'] : array(), is_array( $terminal['diagnostics'] ?? null ) ? $terminal['diagnostics'] : array(), is_array( $terminal['intake_findings'] ?? null ) ? $terminal['intake_findings'] : array() ),
				'quality'     => is_array( $terminal['quality'] ?? null ) ? $terminal['quality'] : array(),
				'source'      => array(
					'type'       => 'url',
					'identity'   => hash( 'sha256', (string) wp_json_encode( $terminal['plan'] ) ),
					'provenance' => array(
						'url'           => (string) ( $source['url'] ?? '' ),
						'import_id'     => (string) ( $result['import_id'] ?? '' ),
						'url_batch_run' => $continuation['url_batch_run'],
					),
				),
			)
		);
		if ( isset( $terminal['client_script_policy'] ) ) {
			$response['client_script_policy'] = $terminal['client_script_policy'];
		}
		$args = Static_Site_Importer_Website_Artifact_Import_Input::normalize( $input );
		if ( 'classic' === $args['theme_materialization'] && is_array( $terminal['artifact'] ?? null ) ) {
			$projection = Static_Site_Importer_Classic_Theme_Projection::build( $terminal['artifact'], $terminal['plan'] );
			if ( is_wp_error( $projection ) ) {
				return self::error( (string) $projection->get_error_code(), $projection->get_error_message(), $projection->get_error_data() );
			}
			$response['classic_materialization'] = array(
				'schema'          => 'static-site-importer/classic-plan-input/v2',
				'plan_identity'   => $terminal['plan']['plan_identity'] ?? array(),
				'artifact_hash'   => hash( 'sha256', (string) wp_json_encode( $terminal['artifact'] ) ),
				'projection_hash' => hash( 'sha256', (string) wp_json_encode( $projection ) ),
				'artifact'        => $terminal['artifact'],
				'projection'      => $projection,
				'normalized_args' => $args,
			);
		}
		return $response;
	}

	/** Reacquire a resolver-owned ZIP reader only while applying its approved plan. */
	public static function approved_plan_payload_reader( array $input, array $approved ) {
		$source = isset( $input['source'] ) && is_array( $input['source'] ) ? $input['source'] : ( isset( $approved['source'] ) && is_array( $approved['source'] ) ? $approved['source'] : array() );
		if ( 'zip' !== (string) ( $source['type'] ?? '' ) ) {
			return null;
		}
		$reference = (string) ( $source['ref'] ?? ( $source['provenance']['ref'] ?? '' ) );
		if ( '' === $reference ) {
			return null;
		}
		$resolved = apply_filters( 'static_site_importer_resolve_source_reference', null, $reference, 'zip', $input );
		if ( ! is_array( $resolved ) ) {
			return new WP_Error( 'static_site_importer_source_reference_unresolved', 'The opaque source reference was not resolved by a server-owned resolver.' );
		}
		$resolved_source = isset( $resolved['source'] ) && is_array( $resolved['source'] ) ? $resolved['source'] : $resolved;
		$archive         = isset( $resolved_source['zip'] ) && is_array( $resolved_source['zip'] ) ? $resolved_source['zip'] : array();
		if ( empty( $archive['staged_path'] ) ) {
			return new WP_Error( 'static_site_importer_staged_archive_invalid', 'The approved plan requires a resolver-owned staged ZIP archive.' );
		}
		return static_site_importer_staged_archive_payload_reader( $archive );
	}

	/** Load a trusted response descriptor, checking content identity before following its pointer. */
	public static function load_response_artifact( array $descriptor ): array {
		$path = $descriptor['path'] ?? null;
		if ( ! is_string( $path ) || ! is_file( $path ) || hash_file( 'sha256', $path ) !== ( $descriptor['sha256'] ?? null ) ) {
			return array();
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Verified local importer-owned artifact, not a remote URL.
		$value   = json_decode( (string) file_get_contents( $path ), true );
		$pointer = $descriptor['json_pointer'] ?? '';
		if ( is_string( $pointer ) && '' !== $pointer ) {
			foreach ( explode( '/', ltrim( $pointer, '/' ) ) as $segment ) {
				$key = str_replace( array( '~1', '~0' ), array( '/', '~' ), $segment );
				if ( ! is_array( $value ) || ! array_key_exists( $key, $value ) ) {
					return array();
				}
				$value = $value[ $key ];
			}
		}
		return is_array( $value ) ? $value : array();
	}

	/** Resolve retained evidence using already loaded response artifacts (no arbitrary file reads). */
	public static function resolve_response_evidence( array $value, array $artifacts ): array {
		if ( isset( $value['artifact'], $value['path'] ) && is_string( $value['artifact'] ) && is_string( $value['path'] ) && isset( $artifacts[ $value['artifact'] ] ) ) {
			$resolved = $artifacts[ $value['artifact'] ];
			foreach ( '' === $value['path'] ? array() : explode( '/', ltrim( $value['path'], '/' ) ) as $segment ) {
				$key = str_replace( array( '~1', '~0' ), array( '/', '~' ), $segment );
				if ( ! is_array( $resolved ) || ! array_key_exists( $key, $resolved ) ) {
					return $value;
				}
				$resolved = $resolved[ $key ];
			}
			return is_array( $resolved ) ? self::resolve_response_evidence( array_replace( $resolved, is_array( $value['overrides'] ?? null ) ? $value['overrides'] : array() ), $artifacts ) : $value;
		}
		foreach ( $value as $key => $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$resolved = self::resolve_response_evidence( $item, $artifacts );
			if ( is_string( $key ) && str_ends_with( $key, '_ref' ) && isset( $item['artifact'] ) && $resolved !== $item ) {
				$value[ substr( $key, 0, -4 ) ] = $resolved;
				unset( $value[ $key ] );
			} else {
				$value[ $key ] = $resolved;
			}
		}
		return $value;
	}

	/** Replace runtime manifest content with identities in retained evidence only. */
	private static function reference_runtime_evidence( array &$value, array &$records, bool $runtime = false ): void {
		foreach ( $value as $key => &$item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$is_runtime = $runtime || in_array( $key, array( 'runtime_entity_records', 'runtime_entity_resolution', 'runtime_declarations', 'manifest' ), true );
			if ( $is_runtime && 'entity' === $key ) {
				self::reference_runtime_entity( $item, $records );
			} elseif ( $is_runtime && in_array( $key, array( 'entities', 'forms', 'products', 'comments' ), true ) && array() !== $item ) {
				// Store individual entities so equal manifests in different envelopes
				// share bytes while distinct resolution results remain distinct.
				foreach ( $item as &$entity ) {
					if ( ! is_array( $entity ) ) {
						continue;
					}
					// A manifest can wrap records in entities. Factor those children
					// before storing the envelope, never capture an expanded copy.
					self::reference_runtime_entity( $entity, $records );
				}
				unset( $entity );
			} else {
				self::reference_runtime_evidence( $item, $records, $is_runtime );
			}
		}
		unset( $item );
	}

	/** Keep binding resolution outside the shared entity body. */
	private static function reference_runtime_entity( array &$entity, array &$records ): void {
		if ( isset( $entity['artifact'] ) || array( 'content_hash' ) === array_keys( $entity ) ) {
			return;
		}
		if ( isset( $entity['entity'] ) ) {
			self::reference_runtime_evidence( $entity, $records, true );
			return;
		}
		self::reference_runtime_evidence( $entity, $records, true );
		$overrides = array();
		if ( isset( $entity['bindings'] ) ) {
			$overrides['bindings'] = $entity['bindings'];
			unset( $entity['bindings'] );
		}
		// Compiler records are sorted; resolved views need not preserve key order.
		ksort( $entity );
		$hash = hash( 'sha256', (string) wp_json_encode( $entity ) );
		if ( ! isset( $records[ $hash ] ) ) {
			$records[ $hash ] = $entity;
		}
		$entity = isset( $records[ $hash ]['artifact'] ) ? $records[ $hash ] : array(
			'artifact' => 'runtime_evidence',
			'path'     => '/records/' . $hash,
			'sha256'   => $hash,
		);
		if ( array() !== $overrides ) {
			$entity['overrides'] = $overrides;
		}
	}

	/** Index compiler-owned entity content so response evidence can reuse it too. */
	private static function index_checkpoint_entities( array $value, string $pointer, array &$records, array $fields, bool $runtime = false ): void {
		foreach ( $value as $key => $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$path       = $pointer . '/' . str_replace( array( '~', '/' ), array( '~0', '~1' ), (string) $key );
			$is_runtime = $runtime || in_array( $key, array( 'runtime_entity_records', 'runtime_entity_resolution', 'runtime_declarations' ), true );
			if ( $is_runtime && 'entity' === $key ) {
				$body = $item;
				unset( $body['bindings'] );
				self::reference_shared_fallback_fields( $body, $fields );
				ksort( $body );
				$hash             = hash( 'sha256', (string) wp_json_encode( $body ) );
				$records[ $hash ] = array(
					'artifact' => 'wordpress_site_plan',
					'path'     => $path,
				);
			} elseif ( $is_runtime && 'entities' === $key ) {
				foreach ( $item as $index => $entity ) {
					if ( ! is_array( $entity ) || ! isset( $entity['bindings'] ) ) {
						continue;
					}
					unset( $entity['bindings'] );
					self::reference_shared_fallback_fields( $entity, $fields );
					ksort( $entity );
					$hash             = hash( 'sha256', (string) wp_json_encode( $entity ) );
					$records[ $hash ] = array(
						'artifact' => 'wordpress_site_plan',
						'path'     => $path . '/' . $index,
					);
				}
			} else {
				self::index_checkpoint_entities( $item, $path, $records, $fields, $is_runtime );
			}
		}
	}

	/** Reference equal form evidence fields without conflating reporting metadata. */
	/**
	 * Replace subtrees equal to a shared fallback field with its reference.
	 *
	 * Equal JSON implies equal keys and equal encoded length, so a subtree is
	 * encoded and hashed only when both match some field. Its length is
	 * measured with an early exit past the longest field of that key shape;
	 * encoding every subtree at every depth is quadratic in nesting.
	 *
	 * @param array<string,array{lengths:array<int,true>,max:int,refs:array<string,array<string,string>>}> $fields Fields by key shape.
	 */
	private static function reference_shared_fallback_fields( array &$value, array $fields ): void {
		foreach ( $value as &$item ) {
			if ( ! is_array( $item ) || isset( $item['artifact'] ) ) {
				continue;
			}
			$hash  = null;
			$shape = self::fallback_field_shape( $item );
			if ( isset( $fields[ $shape ] ) ) {
				$length = self::bounded_json_length( $item, $fields[ $shape ]['max'] );
				if ( false === $length || ( null !== $length && isset( $fields[ $shape ]['lengths'][ $length ] ) ) ) {
					$hash = hash( 'sha256', (string) wp_json_encode( $item ) );
				}
			}
			if ( null !== $hash && isset( $fields[ $shape ]['refs'][ $hash ] ) ) {
				$item = $fields[ $shape ]['refs'][ $hash ];
			} else {
				self::reference_shared_fallback_fields( $item, $fields );
			}
		}
		unset( $item );
	}

	/** Index a shared fallback field by the key shape and length its equals share. */
	private static function index_shared_fallback_field( array &$fields, array $field, array $reference ): void {
		$json  = (string) wp_json_encode( $field );
		$shape = self::fallback_field_shape( $field );
		$fields[ $shape ]['lengths'][ strlen( $json ) ]      = true;
		$fields[ $shape ]['max']                             = max( $fields[ $shape ]['max'] ?? 0, strlen( $json ) );
		$fields[ $shape ]['refs'][ hash( 'sha256', $json ) ] = $reference;
	}

	/** The key sequence that any array JSON-equal to this one shares. */
	private static function fallback_field_shape( array $value ): string {
		return (string) wp_json_encode( array_keys( $value ) );
	}

	/**
	 * Encoded JSON length of a value, or null once it exceeds the limit.
	 *
	 * Returns false when a scalar cannot be measured on its own, so callers
	 * fall back to encoding the whole value.
	 *
	 * @param mixed $value Value to measure.
	 * @return int|false|null
	 */
	private static function bounded_json_length( $value, int $limit ) {
		if ( ! is_array( $value ) ) {
			// Invalid UTF-8 is re-encoded by wp_json_encode(); measure it there.
			if ( is_object( $value ) || ( is_string( $value ) && ! mb_check_encoding( $value, 'UTF-8' ) ) ) {
				return false;
			}
			if ( is_string( $value ) && strlen( $value ) + 2 > $limit ) {
				return null;
			}
			$json = json_encode( $value ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Measures the exact bytes wp_json_encode() emits for valid scalars.
			if ( false === $json ) {
				return false;
			}
			return strlen( $json ) > $limit ? null : strlen( $json );
		}
		$is_list = array_is_list( $value );
		$length  = 2 + max( 0, count( $value ) - 1 );
		foreach ( $value as $key => $child ) {
			if ( ! $is_list ) {
				$key_json = json_encode( (string) $key ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- See above.
				if ( false === $key_json ) {
					return false;
				}
				$length += strlen( $key_json ) + 1;
			}
			if ( $length > $limit ) {
				return null;
			}
			$child_length = self::bounded_json_length( $child, $limit - $length );
			if ( null === $child_length || false === $child_length ) {
				return $child_length;
			}
			$length += $child_length;
		}
		return $length > $limit ? null : $length;
	}

	/** @param array<string,mixed> $result @param array<string,mixed> $input @return array<string,mixed> */
	public static function success( array $result, array $input, bool $notify_completion = true ): array {
		$contract               = self::success_diagnostics_contract( $result );
		$figma_transform_report = isset( $input['source_metadata']['figma_transform_report'] ) && is_array( $input['source_metadata']['figma_transform_report'] ) ? $input['source_metadata']['figma_transform_report'] : array();
		$result                 = self::bound_success_result( $result, empty( $figma_transform_report ) ? array() : array( 'figma_transform_report' => $figma_transform_report ) );
		$contract_diagnostics   = isset( $contract['diagnostics'] ) && is_array( $contract['diagnostics'] ) ? $contract['diagnostics'] : array();
		unset( $contract['diagnostics'] );
		if ( 25 < count( $contract_diagnostics ) ) {
			$contract_diagnostics = array_merge( array_slice( $contract_diagnostics, 0, 24 ), array_slice( $contract_diagnostics, -1 ) );
		}
		$remaining_items                 = 400;
		$bounded_contract                = self::bounded_inline_value( $contract, $remaining_items );
		$bounded_contract                = is_array( $bounded_contract ) ? $bounded_contract : array();
		$remaining_items                 = 1000;
		$diagnostics                     = self::bounded_inline_value( $contract_diagnostics, $remaining_items );
		$bounded_contract['diagnostics'] = is_array( $diagnostics ) ? $diagnostics : array();
		$is_terminal                     = empty( $result['continuation'] ) && 'dependencies_prepared' !== ( $result['status'] ?? '' );
		if ( $notify_completion && $is_terminal && function_exists( 'do_action' ) ) {
			do_action( 'static_site_importer_import_completed', $bounded_contract, $result, $input );
		}
		$response = array(
			'success'             => true,
			'result'              => $result,
			'diagnostics'         => $bounded_contract['diagnostics'],
			'fixture_diagnostics' => $bounded_contract,
		);
		if ( ! empty( $figma_transform_report ) ) {
			$response['figma_transform_report'] = self::figma_transform_report_response( $figma_transform_report, $result['response_artifacts']['artifacts']['figma_transform_report'] ?? array() );
		}
		return $response;
	}

	/** Persist unbounded success payloads and replace them with durable references. */
	public static function bound_success_result( array $result, array $additional_payloads = array(), array $plan_artifact = array() ): array {
		if ( isset( $result['fixture_diagnostics'] ) ) {
			$result['fixture_diagnostics'] = self::success_diagnostics_contract( $result );
		}
		$details  = $result;
		$payloads = array_filter(
			array(
				'import_report'           => isset( $result['import_report'] ) && is_array( $result['import_report'] ) ? $result['import_report'] : null,
				'materialization_receipt' => isset( $result['materialization_receipt'] ) && is_array( $result['materialization_receipt'] ) ? $result['materialization_receipt'] : null,
			),
			'is_array'
		);
		foreach ( $additional_payloads as $name => $payload ) {
			if ( is_string( $name ) && is_array( $payload ) && ! isset( $payloads[ $name ] ) ) {
				$payloads[ $name ] = $payload;
			}
		}
		if ( empty( $payloads ) ) {
			return $result;
		}

		$receipt                                   = $payloads['materialization_receipt'] ?? array();
		$receipt_summary                           = array_filter(
			array(
				'schema'                 => $receipt['schema'] ?? null,
				'status'                 => $receipt['status'] ?? null,
				'receipt_instance_id'    => $receipt['receipt_instance_id'] ?? null,
				'navigation'             => $receipt['completed']['navigation'] ?? null,
				'navigation_diagnostics' => array_values( array_filter( $receipt['diagnostics'] ?? array(), static fn( array $row ): bool => str_starts_with( $row['reason_code'] ?? '', 'existing_theme_navigation_' ) ) ),
				'plan_identity'          => $receipt['plan_identity'] ?? null,
			),
			static fn ( $value ): bool => null !== $value && array() !== $value
		);
		$result['materialization_receipt_summary'] = $receipt_summary;
		if ( isset( $payloads['materialization_receipt']['plan'] ) ) {
			$plan = $payloads['materialization_receipt']['plan'];
			if ( isset( $plan['quality']['fallbacks'] ) ) {
				unset( $plan['quality']['fallbacks'] );
				$plan['quality']['fallbacks_ref'] = array(
					'artifact'      => 'import_report',
					'path'          => '/quality/fallbacks',
					'plan_identity' => $receipt['plan_identity'] ?? array(),
				);
			}
			// Resolved and source records may be identical; never discard a
			// genuinely different (pre-resolution) manifest.
			if ( isset( $plan['runtime_entity_records'], $plan['runtime_entity_resolution'] ) && $plan['runtime_entity_records'] === $plan['runtime_entity_resolution'] ) {
				unset( $plan['runtime_entity_records'] );
				$plan['runtime_entity_records_ref'] = array(
					'artifact'      => 'wordpress_site_plan',
					'path'          => '/runtime_entity_resolution',
					'plan_identity' => $receipt['plan_identity'] ?? array(),
				);
			}
			if ( empty( $plan_artifact ) ) {
				$payloads['wordpress_site_plan'] = $plan;
			} else {
				// The checkpoint is the compiler plan, not the resolved execution
				// view. Preserve runtime bindings and resolution metadata separately.
				$payloads['materialization_receipt']['plan_resolution'] = array_intersect_key( $plan, array_flip( array( 'runtime_entity_resolution', 'resolution' ) ) );
				$payloads['materialization_receipt']['plan_ref']        = array(
					'artifact'      => 'wordpress_site_plan',
					'path'          => '',
					'plan_identity' => $receipt['plan_identity'] ?? array(),
				);
			}
			unset( $payloads['materialization_receipt']['plan'] );
		}
		if ( isset( $payloads['import_report']['materialization_receipt'] ) ) {
			$payloads['import_report']['materialization_receipt'] = $receipt_summary;
		}
		unset( $details['import_report'], $details['materialization_receipt'] );
		if ( isset( $details['quality']['fallbacks'] ) && isset( $payloads['import_report']['quality']['fallbacks'] ) ) {
			unset( $details['quality']['fallbacks'] );
			$details['quality']['fallbacks_ref'] = array(
				'artifact'      => 'import_report',
				'path'          => '/quality/fallbacks',
				'plan_identity' => $receipt['plan_identity'] ?? array(),
			);
		}
		$payloads['result_details'] = $details;
		// Runtime evidence is shared by the source plan, its resolved view and
		// lifecycle receipts. Address each entity by content, retaining different
		// resolved bindings rather than conflating them with source declarations.
		$runtime_evidence = array();
		$checkpoint_plan  = empty( $plan_artifact ) ? array() : self::load_response_artifact( $plan_artifact );
		// Producer fallback rows contain the same form evidence as runtime
		// entities, with reporting-only fields added. Keep those fields here and
		// reference equal evidence fields from the entity rather than copy them.
		$fallback_fields     = array();
		$canonical_fallbacks = $checkpoint_plan['quality']['fallbacks'] ?? ( $payloads['import_report']['quality']['fallbacks'] ?? array() );
		foreach ( $canonical_fallbacks as $index => $fallback ) {
			foreach ( $fallback as $key => $field ) {
				if ( is_array( $field ) && array() !== $field ) {
					self::index_shared_fallback_field(
						$fallback_fields,
						$field,
						array(
							'artifact' => empty( $checkpoint_plan ) ? 'import_report' : 'wordpress_site_plan',
							'path'     => '/quality/fallbacks/' . $index . '/' . str_replace( array( '~', '/' ), array( '~0', '~1' ), (string) $key ),
						)
					);
				}
			}
		}
		if ( ! empty( $checkpoint_plan ) ) {
			self::index_checkpoint_entities( $checkpoint_plan, '', $runtime_evidence, $fallback_fields );
			foreach ( $payloads['import_report']['quality']['fallbacks'] ?? array() as $index => $fallback ) {
				$identity = $fallback['fallback_identity'] ?? null;
				foreach ( $canonical_fallbacks as $canonical_index => $canonical ) {
					if ( $fallback !== $canonical && ( ! is_string( $identity ) || ( $canonical['fallback_identity'] ?? null ) !== $identity ) ) {
						continue;
					}
					$overrides = array();
					foreach ( $fallback as $key => $field ) {
						if ( ! array_key_exists( $key, $canonical ) || $canonical[ $key ] !== $field ) {
							$overrides[ $key ] = $field;
						}
					}
					$payloads['import_report']['quality']['fallbacks'][ $index ] = array(
						'artifact'  => 'wordpress_site_plan',
						'path'      => '/quality/fallbacks/' . $canonical_index,
						'overrides' => $overrides,
					);
					break;
				}
			}
		}
		foreach ( $payloads as $name => &$payload ) {
			if ( 'import_report' === $name ) {
				$fallbacks = $payload['quality']['fallbacks'] ?? null;
				unset( $payload['quality']['fallbacks'] );
				self::reference_shared_fallback_fields( $payload, $fallback_fields );
				if ( null !== $fallbacks ) {
					$payload['quality']['fallbacks'] = $fallbacks;
				}
			} else {
				self::reference_shared_fallback_fields( $payload, $fallback_fields );
			}
		}
		unset( $payload );
		foreach ( $payloads as &$payload ) {
			self::reference_runtime_evidence( $payload, $runtime_evidence );
		}
		unset( $payload );
		$runtime_evidence = array_filter( $runtime_evidence, static fn ( array $record ): bool => ! isset( $record['artifact'] ) );
		if ( array() !== $runtime_evidence ) {
			$payloads['runtime_evidence'] = array(
				'schema'  => 'static-site-importer/runtime-evidence/v1',
				'records' => $runtime_evidence,
			);
		}

		$inline_keys = array(
			'theme_slug',
			'theme_name',
			'theme_dir',
			'report_path',
			'validation_result_path',
			'finding_packets_path',
			'external_report_path',
			'external_validation_result_path',
			'external_finding_packets_path',
			'manifest_path',
			'import_id',
			'import_run_id',
			'status',
			'import_report_summary',
			'import_validation_result',
			'fixture_diagnostics',
			'quality',
			'progress_events',
		);
		$remaining   = 200;
		$bounded     = array(
			'materialization_receipt_summary' => self::bounded_inline_value( $receipt_summary, $remaining ),
		);
		if ( isset( $result['pages'] ) && is_array( $result['pages'] ) ) {
			$page_items                 = 100;
			$bounded['page_count']      = count( $result['pages'] );
			$bounded['pages']           = self::bounded_inline_value( $result['pages'], $page_items );
			$bounded['pages_truncated'] = count( $result['pages'] ) > count( $bounded['pages'] );
		}
		foreach ( $inline_keys as $key ) {
			if ( array_key_exists( $key, $result ) ) {
				$value           = $result[ $key ];
				$verdict         = array();
				$quality_verdict = array();
				if ( 'import_validation_result' === $key && is_array( $value ) ) {
					// Verdict fields are fixed-size evidence, not site-sized detail lists.
					foreach ( $value as $field => $item ) {
						if ( is_scalar( $item ) || null === $item || in_array( $field, array( 'failure_reasons', 'quality_errors', 'counts', 'diagnostic_summary' ), true ) ) {
							$verdict[ $field ] = $item;
							unset( $value[ $field ] );
						}
					}
				}
				if ( is_array( $value ) && in_array( $key, array( 'import_report_summary', 'quality' ), true ) ) {
					// Keep the quality verdict together even when other detail exhausts the shared budget.
					$quality_verdict = array_intersect_key( $value, array_flip( array( 'quality_pass', 'pass', 'fail_import', 'failure_reasons', 'quality_errors' ) ) );
					unset( $value['quality_errors'] );
					if ( 'import_report_summary' === $key ) {
						// Scalar counters and scorecard summaries are fixed-size verdicts hosts read by key.
						foreach ( $value as $field => $item ) {
							if ( is_scalar( $item ) || null === $item || ( is_array( $item ) && str_ends_with( (string) $field, '_scorecard' ) ) ) {
								$verdict[ $field ] = $item;
								unset( $value[ $field ] );
							}
						}
					}
				}
				// Paths are executable handles for CLI callers, not display snippets.
				$bounded[ $key ] = self::bounded_inline_value( $value, $remaining );
				if ( is_string( $value ) && ( str_ends_with( $key, '_path' ) || 'theme_dir' === $key ) ) {
					$bounded[ $key ] = $value;
				}
				if ( array() !== $verdict ) {
					$bounded[ $key ] = array_merge( $verdict, is_array( $bounded[ $key ] ) ? $bounded[ $key ] : array() );
				}
				if ( array() !== $quality_verdict ) {
					$bounded[ $key ] = array_replace( is_array( $bounded[ $key ] ) ? $bounded[ $key ] : array(), $quality_verdict );
				}
			}
		}
		if ( isset( $result['fixture_diagnostics']['quality_counts']['block_count'] ) ) {
			$bounded['fixture_diagnostics']['quality_counts']['block_count'] = $result['fixture_diagnostics']['quality_counts']['block_count'];
		}
		$result = $bounded;

		/**
		 * Whether the host retains full response reports after a successful import.
		 *
		 * Compact results, diagnostics and receipt identity remain available when
		 * disabled. This policy does not affect execution checkpoints or site files.
		 *
		 * @param bool                $retain  Retain detailed response artifacts.
		 * @param array<string,mixed> $summary Bounded import result.
		 */
		$retain = ! function_exists( 'apply_filters' ) || (bool) apply_filters( 'static_site_importer_retain_response_artifacts', true, $bounded );
		if ( ! $retain ) {
			$result['response_artifacts'] = array(
				'schema'    => 'static-site-importer/import-response-artifacts/v1',
				'status'    => 'not_retained',
				'reason'    => 'host_policy',
				'artifacts' => array(),
				'errors'    => array(),
			);
			return $result;
		}

		$artifacts = array(
			'schema'    => 'static-site-importer/import-response-artifacts/v1',
			'status'    => 'failed',
			'artifacts' => empty( $plan_artifact ) ? array() : array( 'wordpress_site_plan' => $plan_artifact ),
			'errors'    => array(),
		);
		// Share the retained-run root so the existing daily expiry sweep owns these
		// artifacts and a host that relocates run state relocates these too.
		$root = Static_Site_Importer_Direct_Artifact_Import::root();
		if ( '' === $root || ! function_exists( 'wp_mkdir_p' ) || ( ! is_dir( $root ) && ! wp_mkdir_p( $root ) ) ) {
			$artifacts['errors'][]        = array(
				'code'    => 'static_site_importer_import_response_workspace_unavailable',
				'message' => 'The importer-owned response artifact workspace is unavailable.',
			);
			$result['response_artifacts'] = $artifacts;
			return $result;
		}

		$report        = $payloads['import_report'] ?? array();
		$identity      = (string) ( $report['import_run_id'] ?? $receipt['receipt_instance_id'] ?? '' );
		$plan_identity = is_array( $receipt['plan_identity'] ?? null ) ? $receipt['plan_identity'] : array();
		if ( '' === $identity ) {
			$identity = hash( 'sha256', (string) ( $result['theme_slug'] ?? '' ) . "\n" . (string) ( $plan_identity['hash'] ?? '' ) . "\n" . (string) wp_json_encode( $payloads ) );
		}
		$identity = trim( (string) preg_replace( '/[^A-Za-z0-9_-]/', '-', $identity ), '-' );
		try {
			$workspace = new Static_Site_Importer_Artifact_Run_Workspace(
				$root,
				'import-response-' . ( '' !== $identity ? $identity : hash( 'sha256', microtime( true ) . wp_rand() ) ),
				array(
					'on_success' => 'retain',
					'expires_at' => gmdate( 'c', time() + WEEK_IN_SECONDS ),
				)
			);
			foreach ( $payloads as $name => $payload ) {
				$path = $workspace->publish_json_once( str_replace( '_', '-', $name ) . '.json', $payload );
				if ( is_wp_error( $path ) ) {
					$artifacts['errors'][] = array(
						'code'    => $path->get_error_code(),
						'message' => $path->get_error_message(),
					);
					continue;
				}
				$digest = hash_file( 'sha256', $path );
				$bytes  = filesize( $path );
				if ( ! is_string( $digest ) || false === $bytes ) {
					$artifacts['errors'][] = array(
						'code'    => 'static_site_importer_import_response_artifact_unverifiable',
						'message' => 'A persisted response artifact could not be verified.',
					);
					continue;
				}
				$artifacts['artifacts'][ $name ] = array(
					'path'   => $path,
					'sha256' => $digest,
					'bytes'  => $bytes,
					'schema' => is_string( $payload['schema'] ?? null ) ? $payload['schema'] : '',
				);
			}
		} catch ( Throwable $error ) {
			$artifacts['errors'][] = array(
				'code'    => 'static_site_importer_import_response_artifact_persistence_failed',
				'message' => $error->getMessage(),
			);
		}
		$artifacts['status']          = empty( $artifacts['errors'] ) ? 'completed' : 'failed';
		$result['response_artifacts'] = $artifacts;
		return $result;
	}

	/** Project a Figma report without placing its full transform diagnostics on the transport. */
	private static function figma_transform_report_response( array $report, array $artifact ): array {
		$remaining = 400;
		$summary   = self::bounded_inline_value( is_array( $report['summary'] ?? null ) ? $report['summary'] : array(), $remaining );
		$response  = array_filter(
			array(
				'schema'   => is_string( $report['schema'] ?? null ) ? $report['schema'] : '',
				'source'   => is_string( $report['source'] ?? null ) ? $report['source'] : '',
				'status'   => is_string( $report['status'] ?? null ) ? $report['status'] : '',
				'summary'  => is_array( $summary ) ? $summary : array(),
				'artifact' => $artifact,
			),
			static fn ( $value ): bool => '' !== $value && array() !== $value
		);
		return $response;
	}

	/** Return a globally bounded transport projection while preserving array shape. */
	private static function bounded_inline_value( $value, int &$remaining_items, int $depth = 0 ) {
		if ( 0 >= $remaining_items || 8 <= $depth ) {
			return null;
		}
		--$remaining_items;
		if ( is_string( $value ) ) {
			return strlen( $value ) > 256 ? substr( $value, 0, 256 ) : $value;
		}
		if ( ! is_array( $value ) ) {
			return is_scalar( $value ) || null === $value ? $value : null;
		}

		$bounded = array();
		foreach ( $value as $key => $item ) {
			if ( 0 >= $remaining_items ) {
				break;
			}
			$bounded[ $key ] = self::bounded_inline_value( $item, $remaining_items, $depth + 1 );
		}
		return $bounded;
	}

	/** @param array<string,mixed> $result @return array<string,mixed> */
	public static function success_diagnostics_contract( array $result ): array {
		if ( empty( $result['continuation'] ) && is_array( $result['terminal_batch_result'] ?? null ) ) {
			unset( $result['fixture_diagnostics'] );
			$result = array_merge( $result, $result['terminal_batch_result'] );
		}
		if ( isset( $result['fixture_diagnostics'] ) && is_array( $result['fixture_diagnostics'] ) ) {
			$validation = isset( $result['import_validation_result'] ) && is_array( $result['import_validation_result'] ) ? $result['import_validation_result'] : array();
			if ( self::fixture_diagnostics_match_validation_counts( $result['fixture_diagnostics'], $validation ) ) {
				$fixture = $result['fixture_diagnostics'];
				// Cached compiler diagnostics predate materialization. Validation counts
				// do not include blocks, so matching them cannot validate this count.
				if ( isset( $result['quality']['block_count'] ) ) {
					$fixture['quality_counts']['block_count']               = $result['quality']['block_count'];
					$fixture['import_report_quality_counts']['block_count'] = $result['quality']['block_count'];
				}
				return $fixture;
			}
		}
		$validation  = isset( $result['import_validation_result'] ) && is_array( $result['import_validation_result'] ) ? $result['import_validation_result'] : array();
		$quality     = isset( $result['quality'] ) && is_array( $result['quality'] ) ? $result['quality'] : array();
		$diagnostics = isset( $validation['diagnostics'] ) && is_array( $validation['diagnostics'] ) ? $validation['diagnostics'] : array();
		$report      = isset( $result['import_report'] ) && is_array( $result['import_report'] ) ? $result['import_report'] : array();
		if ( empty( $report ) ) {
			$report = array(
				'quality'     => $quality,
				'diagnostics' => $diagnostics,
			);
		}
		$input   = array(
			'success'                  => empty( $validation['fail_import'] ),
			'status'                   => isset( $result['import_report_summary']['status'] ) && is_scalar( $result['import_report_summary']['status'] ) ? (string) $result['import_report_summary']['status'] : 'completed',
			'slug'                     => isset( $result['theme_slug'] ) ? (string) $result['theme_slug'] : '',
			'name'                     => isset( $result['theme_name'] ) ? (string) $result['theme_name'] : '',
			'import_validation_result' => $validation,
			'import_report'            => $report,
			'materialization_receipt'  => isset( $result['materialization_receipt'] ) && is_array( $result['materialization_receipt'] ) ? $result['materialization_receipt'] : array(),
		);
		$fixture = class_exists( 'Static_Site_Importer_Diagnostic_Contract' ) ? Static_Site_Importer_Diagnostic_Contract::build( $input ) : array( 'diagnostics' => $diagnostics );
		if ( isset( $quality['block_count'] ) ) {
			$fixture['quality_counts']['block_count']               = $quality['block_count'];
			$fixture['import_report_quality_counts']['block_count'] = $quality['block_count'];
		} elseif ( isset( $result['fixture_diagnostics']['quality_counts']['block_count'] ) ) {
			$fixture['quality_counts']['block_count'] = $result['fixture_diagnostics']['quality_counts']['block_count'];
		}
		return $fixture;
	}

	/** Keep cached fixture projections only when they agree with final validation counts. */
	private static function fixture_diagnostics_match_validation_counts( array $fixture, array $validation ): bool {
		$validation_counts = isset( $validation['counts'] ) && is_array( $validation['counts'] ) ? $validation['counts'] : array();
		$quality_counts    = isset( $fixture['quality_counts'] ) && is_array( $fixture['quality_counts'] ) ? $fixture['quality_counts'] : array();
		$map               = Static_Site_Importer_Quality_Count_Keys::MAP;

		foreach ( $map as $validation_key => $quality_key ) {
			if ( isset( $validation_counts[ $validation_key ] ) && is_numeric( $validation_counts[ $validation_key ] ) && ( ! isset( $quality_counts[ $quality_key ] ) || (int) $validation_counts[ $validation_key ] !== (int) $quality_counts[ $quality_key ] ) ) {
				return false;
			}
		}

		return true;
	}

	/** @param mixed $data @return array<string,mixed> */
	public static function error( string $code, string $message, $data = null ): array {
		$data = is_array( $data ) ? Static_Site_Importer_Public_Error_Projection::project_public_error_data( $data, $code ) : $data;

		$summary = is_array( $data ) && isset( $data['import_report_summary'] ) && is_array( $data['import_report_summary'] ) ? $data['import_report_summary'] : self::failure_report_summary( $code, $message );

		$diagnostics = self::error_diagnostics( $code, $message, $data, $summary );

		$message = Static_Site_Importer_Public_Error_Projection::project_public_error_message( $code, $diagnostics );
		if ( is_array( $summary['error'] ?? null ) ) {
			$summary['error']['message'] = $message;
		}
		$fixture = class_exists( 'Static_Site_Importer_Diagnostic_Contract' ) ? Static_Site_Importer_Diagnostic_Contract::build(
			array(
				'success'                  => false,
				'status'                   => 'failed',
				'diagnostics'              => $diagnostics,
				'import_validation_result' => is_array( $data ) && is_array( $data['import_validation_result'] ?? null ) ? $data['import_validation_result'] : array(),
				'import_report'            => is_array( $data ) && is_array( $data['import_report'] ?? null ) ? $data['import_report'] : array(),
			)
		) : array( 'diagnostics' => $diagnostics );
		$payload = array(
			'success'               => false,
			'error'                 => array(
				'code'    => $code,
				'message' => $message,
				'data'    => $data,
			),
			'import_report_summary' => $summary,
			'diagnostics'           => $diagnostics,
			'errors'                => $diagnostics,
			'fixture_diagnostics'   => $fixture,
		);
		if ( is_array( $data ) && is_array( $data['import_validation_result'] ?? null ) ) {
			$payload['import_validation_result'] = $data['import_validation_result'];
		}
		if ( is_array( $data ) && is_array( $data['finding_packets'] ?? null ) ) {
			$payload['finding_packets'] = $data['finding_packets'];
		}
		return $payload;
	}

	/** @param mixed $data @param array<string,mixed> $summary @return array<int,array<string,mixed>> */
	public static function error_diagnostics( string $code, string $message, $data, array $summary ): array {
		$candidates = array( is_array( $data ) && is_array( $data['diagnostics'] ?? null ) ? $data['diagnostics'] : array(), is_array( $data ) && is_array( $data['import_validation_result']['diagnostics'] ?? null ) ? $data['import_validation_result']['diagnostics'] : array(), is_array( $summary['diagnostics'] ?? null ) ? $summary['diagnostics'] : array() );
		foreach ( $candidates as $candidate ) {
			$diagnostics = array_values( array_filter( Static_Site_Importer_Public_Error_Projection::project_public_diagnostics( $candidate ), array( self::class, 'is_actionable_error_diagnostic' ) ) );
			if ( ! empty( $diagnostics ) ) {
				return $diagnostics;
			}
		}
		return Static_Site_Importer_Public_Error_Projection::project_public_diagnostics(
			array(
				array(
					'type'        => 'validation_error',
					'kind'        => 'validation_error',
					'severity'    => 'error',
					'code'        => $code,
					'reason_code' => $code,
					'reason'      => $code,
					'message'     => $message,
					'stage'       => 'validation',
					'owner'       => 'static-site-importer',
					'data'        => is_array( $data ) ? array_intersect_key( $data, array_flip( array( 'path', 'bytes', 'max_bytes' ) ) ) : null,
				),
			)
		);
	}

	public static function is_actionable_error_diagnostic( $diagnostic ): bool {
		if ( ! is_array( $diagnostic ) ) {
			return false; }
		foreach ( array( 'type', 'kind', 'code', 'reason_code', 'reason', 'error_code', 'source_path', 'path', 'source', 'selector' ) as $field ) {
			if ( isset( $diagnostic[ $field ] ) && is_scalar( $diagnostic[ $field ] ) && '' !== trim( (string) $diagnostic[ $field ] ) && ! preg_match( '/^\d+$/', trim( (string) $diagnostic[ $field ] ) ) ) {
				return true; }
		}
		return false;
	}

	/** @return array<string,mixed> */
	public static function failure_report_summary( string $code, string $message ): array {
		return array(
			'status'                => 'failed',
			'quality_pass'          => false,
			'fail_import'           => true,
			'failure_reasons'       => array( $code ),
			'core_html_block_count' => 0,
			'freeform_block_count'  => 0,
			'invalid_block_count'   => 0,
			'diagnostic_count'      => 1,
			'error'                 => array(
				'code'    => $code,
				'message' => $message,
			),
		);
	}
}
