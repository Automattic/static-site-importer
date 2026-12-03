<?php
/**
 * Builds durable, bounded evidence for plans rejected before materialization.
 *
 * @package StaticSiteImporter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Static_Site_Importer_Import_Report' ) ) {
	require_once __DIR__ . '/class-static-site-importer-import-report.php';
}
if ( ! class_exists( 'Static_Site_Importer_Diagnostic_Loss_Classes' ) ) {
	require_once __DIR__ . '/class-static-site-importer-diagnostic-loss-classes.php';
}

final class Static_Site_Importer_Failed_Plan_Validation {

	private const MAX_DIAGNOSTICS    = 50;
	private const MAX_ARTIFACT_BYTES = 10485760;

	/** @return array<string,mixed> */
	public static function build( array $plan, array $args = array(), array $compiled = array() ): array {
		$diagnostics = isset( $plan['diagnostics'] ) && is_array( $plan['diagnostics'] ) ? $plan['diagnostics'] : array();
		$envelope    = array(
			'schema'           => Static_Site_Importer_Import_Report::SCHEMA,
			'version'          => 1,
			'status'           => 'failed',
			'theme_slug'       => (string) ( $args['slug'] ?? '' ),
			'quality'          => isset( $plan['quality'] ) && is_array( $plan['quality'] ) ? $plan['quality'] : array(),
			'diagnostics'      => array_slice( self::errors_first( $diagnostics ), 0, self::MAX_DIAGNOSTICS ),
			'blocks_engine'    => self::compiler_evidence( $plan, $compiled ),
			'source_documents' => self::source_documents( $plan ),
			'failure_context'  => array(
				'stage' => 'pre_materialization_quality_admission',
				'code'  => 'static_site_importer_quality_gate_failed',
			),
		);
		$report      = Static_Site_Importer_Import_Report::from_array( $envelope );
		if ( count( $diagnostics ) > self::MAX_DIAGNOSTICS ) {
			$report['diagnostics_truncated'] = true;
			$report['diagnostic_count']      = count( $diagnostics );
		}

		$quality                    = Static_Site_Importer_Report_Diagnostics::finalize_report( $report, $args );
		$quality['pass']            = false;
		$quality['fail_import']     = true;
		$quality['failure_reasons'] = self::failure_reasons( $plan, $quality );
		$quality['quality_errors']  = Static_Site_Importer_Quality_Gates::error_reasons( $quality['failure_reasons'] );
		$fixture_diagnostics        = Static_Site_Importer_Diagnostic_Projection::refresh_projections( $report, $quality );

		return array(
			'import_report'            => $report->to_array(),
			'import_report_summary'    => $report['compact_summary'],
			'import_validation_result' => $report['import_validation_result'],
			'finding_packets'          => $report['finding_packets'],
			'fixture_diagnostics'      => $fixture_diagnostics,
		);
	}

	/**
	 * Order diagnostics so the bound retains what rejected the plan.
	 *
	 * A plan can carry hundreds of warnings and only a handful of errors, and the
	 * errors are appended last; slicing the head alone would drop exactly the rows
	 * that name the failure.
	 *
	 * @param array<int,mixed> $diagnostics
	 * @return array<int,mixed>
	 */
	private static function errors_first( array $diagnostics ): array {
		$errors = array();
		$rest   = array();
		foreach ( $diagnostics as $diagnostic ) {
			if ( is_array( $diagnostic ) && 'error' === ( $diagnostic['severity'] ?? null ) ) {
				$errors[] = $diagnostic;
				continue;
			}
			$rest[] = $diagnostic;
		}
		return empty( $errors ) ? $diagnostics : array_merge( $errors, $rest );
	}

	/** @return array<string,mixed> */
	private static function compiler_evidence( array $plan, array $compiled ): array {
		$source     = isset( $plan['source'] ) && is_array( $plan['source'] ) ? $plan['source'] : array();
		$reporting  = isset( $plan['reporting'] ) && is_array( $plan['reporting'] ) ? $plan['reporting'] : array();
		$metrics    = isset( $reporting['metrics'] ) && is_array( $reporting['metrics'] ) ? $reporting['metrics'] : array();
		$provenance = isset( $compiled['provenance'] ) && is_array( $compiled['provenance'] ) ? $compiled['provenance'] : ( isset( $source['provenance'] ) && is_array( $source['provenance'] ) ? $source['provenance'] : array() );
		$summary    = array_filter(
			array(
				'schema'           => (string) ( $compiled['result_schema'] ?? $compiled['schema'] ?? '' ),
				'status'           => (string) ( $compiled['status'] ?? '' ),
				'source'           => (string) ( $source['schema'] ?? '' ),
				'page_count'       => (int) ( $metrics['source_document_count'] ?? count( $plan['pages'] ?? array() ) ),
				'block_count'      => (int) ( $plan['quality']['metrics']['block_count'] ?? 0 ),
				'diagnostic_count' => count( $plan['diagnostics'] ?? array() ),
			),
			static fn( $value ): bool => '' !== $value
		);

		$quality = isset( $plan['quality'] ) && is_array( $plan['quality'] ) ? $plan['quality'] : array();
		unset( $quality['fallbacks'] );

		return array(
			'available'        => ! empty( $compiled ),
			'website_artifact' => array(
				'summary'    => $summary,
				'provenance' => array_slice( $provenance, 0, self::MAX_DIAGNOSTICS ),
			),
			'plan_summary'     => array(
				'schema'  => (string) ( $plan['schema'] ?? 'blocks-engine/wordpress-site-plan/v3' ),
				'source'  => $source,
				'quality' => $quality,
			),
		);
	}

	/** @return array<string,mixed> */
	private static function source_documents( array $plan ): array {
		$pages   = isset( $plan['pages'] ) && is_array( $plan['pages'] ) ? $plan['pages'] : array();
		$omitted = Static_Site_Importer_Diagnostic_Loss_Classes::omitted_page_paths( isset( $plan['diagnostics'] ) && is_array( $plan['diagnostics'] ) ? $plan['diagnostics'] : array(), array_column( $pages, 'source_path' ) );
		return array(
			'source'                       => 'blocks_engine',
			'total_count'                  => count( $pages ) + count( $omitted ),
			'blocks_engine_document_count' => count( $pages ),
			'omitted_document_count'       => count( $omitted ),
			'omitted_documents'            => $omitted,
			'counts_by_format'             => array(
				'html'     => count( $pages ) + count( $omitted ),
				'markdown' => 0,
				'mdx'      => 0,
			),
		);
	}

	/** @return array<string,string> */
	public static function persist( array $artifacts, string $report_path ): array {
		if ( '' === trim( $report_path ) ) {
			return array();
		}
		$directory = dirname( $report_path );
		$paths     = array(
			'import_report'            => $report_path,
			'import_validation_result' => trailingslashit( $directory ) . 'import-validation-result.json',
			'finding_packets'          => trailingslashit( $directory ) . 'finding-packets.json',
		);
		foreach ( $paths as $path ) {
			if ( ! self::safe_destination( $path ) ) {
				// ssi-error-class: integrity
				throw new RuntimeException( 'Failed-plan report destination is not ready.' );
			}
		}
		self::write( $paths['import_report'], isset( $artifacts['import_report'] ) && is_array( $artifacts['import_report'] ) ? $artifacts['import_report'] : array() );
		self::write( $paths['import_validation_result'], isset( $artifacts['import_validation_result'] ) && is_array( $artifacts['import_validation_result'] ) ? $artifacts['import_validation_result'] : array() );
		self::write( $paths['finding_packets'], isset( $artifacts['finding_packets'] ) && is_array( $artifacts['finding_packets'] ) ? $artifacts['finding_packets'] : array() );
		return $paths;
	}

	/** @return array<string,array<string,string>> */
	public static function artifact_refs( string $prefix ): array {
		$prefix = trim( $prefix, '/' );
		if ( '' === $prefix ) {
			return array();
		}
		return array(
			'import_report'            => array(
				'artifact_id' => $prefix . '/import-report.json',
				'kind'        => 'blocks-engine/import-report',
			),
			'import_validation_result' => array(
				'artifact_id' => $prefix . '/import-validation-result.json',
				'kind'        => 'blocks-engine/import-validation-result',
			),
			'finding_packets'          => array(
				'artifact_id' => $prefix . '/finding-packets.json',
				'kind'        => 'blocks-engine/finding-packets',
			),
		);
	}

	/** @return array<int,string> */
	private static function failure_reasons( array $plan, array $quality ): array {
		$reasons = isset( $plan['quality']['failure_reasons'] ) && is_array( $plan['quality']['failure_reasons'] ) ? $plan['quality']['failure_reasons'] : ( $quality['failure_reasons'] ?? array() );
		// The gate that rejected the plan leads; the plan's own quality observations follow it.
		$policy = isset( $plan['quality']['editability_policy'] ) && is_array( $plan['quality']['editability_policy'] ) ? $plan['quality']['editability_policy'] : array();
		if ( 'failed' === ( $policy['status'] ?? null ) && is_array( $policy['failures'] ?? null ) ) {
			$reasons = array_merge( array( 'editability_policy_failed' ), $policy['failures'], $reasons );
		}
		$reasons = array_map(
			static function ( mixed $reason ): string {
				if ( is_string( $reason ) ) {
					return $reason;
				}
				if ( is_array( $reason ) && is_string( $reason['code'] ?? null ) ) {
					return $reason['code'];
				}
				if ( is_array( $reason ) && is_string( $reason['metric'] ?? null ) ) {
					return $reason['metric'];
				}
				return '';
			},
			$reasons
		);
		$reasons = array_values( array_unique( array_filter( $reasons, static fn( string $reason ): bool => '' !== $reason ) ) );
		return empty( $reasons ) ? array( 'canonical_plan_quality_gate_failed' ) : array_slice( $reasons, 0, self::MAX_DIAGNOSTICS );
	}

	private static function safe_destination( string $path ): bool {
		$normalized = str_replace( '\\', '/', $path );
		if ( '' === $path || str_contains( $normalized, '/../' ) || str_starts_with( $normalized, '../' ) || str_ends_with( $normalized, '/..' ) ) {
			return false;
		}
		$parent = dirname( $path );
		if ( ! is_dir( $parent ) || is_link( $parent ) || is_link( $path ) || ( file_exists( $path ) && ! is_writable( $path ) ) || ! is_writable( $parent ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- Explicit CLI report artifacts are atomically replaced to preserve retryability.
			return false;
		}
		return true;
	}

	private static function write( string $path, array $payload ): void {
		$json = function_exists( 'wp_json_encode' ) ? wp_json_encode( $payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) : json_encode( $payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Standalone smoke tests do not load WordPress encoding helpers.
		if ( is_string( $json ) && strlen( $json ) + 1 > self::MAX_ARTIFACT_BYTES ) {
			// ssi-error-class: operational
			throw new RuntimeException( 'Failed-plan report artifact exceeds its 10 MiB bound.' );
		}
		$temp = tempnam( dirname( $path ), '.ssi-failed-plan-' );
		if ( false === $temp || false === $json || false === file_put_contents( $temp, $json . "\n" ) || ! rename( $temp, $path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents,WordPress.WP.AlternativeFunctions.rename_rename -- Atomically writes bounded explicit report artifacts.
			if ( is_string( $temp ) && file_exists( $temp ) ) {
				unlink( $temp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Removes a failed atomic report temporary file.
			}
			// ssi-error-class: operational
			throw new RuntimeException( 'Failed to write failed-plan report artifact.' );
		}
	}
}
