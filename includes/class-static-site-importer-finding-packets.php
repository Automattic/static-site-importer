<?php
/**
 * Finding packet artifacts for repair-loop routing.
 *
 * @package StaticSiteImporter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Static_Site_Importer_Diagnostic_Normalizer' ) ) {
	require_once __DIR__ . '/class-static-site-importer-diagnostic-normalizer.php';
}
if ( ! class_exists( 'Static_Site_Importer_Diagnostic_Projection' ) ) {
	require_once __DIR__ . '/class-static-site-importer-diagnostic-projection.php';
}

/** Builds finding packets from import diagnostics and scorecard failures. */
final class Static_Site_Importer_Finding_Packets {
	/**
	 * Build the finding packet artifact set for repair-loop routing.
	 *
	 * @param array<string,mixed>|Static_Site_Importer_Import_Report $report Full import report.
	 * @return array<string,mixed>
	 */
	public static function finding_packets( array|Static_Site_Importer_Import_Report $report ): array {
		$diagnostics = isset( $report['diagnostics'] ) && is_array( $report['diagnostics'] ) ? $report['diagnostics'] : array();
		$packets     = array();

		foreach ( $diagnostics as $diagnostic ) {
			if ( ! is_array( $diagnostic ) || ! self::diagnostic_is_finding_packet_candidate( $diagnostic ) ) {
				continue;
			}

			$packets[] = self::finding_packet_from_diagnostic( $diagnostic, $report );
		}
		// Scorecard failures are quality signals, not import diagnostics: they
		// become findings without entering the gate's diagnostic counts.
		$scorecard = isset( $report['block_theme_scorecard'] ) && is_array( $report['block_theme_scorecard'] ) ? $report['block_theme_scorecard'] : array();
		foreach ( Static_Site_Importer_Block_Theme_Scorecard::findings( $scorecard ) as $finding ) {
			$packet                               = self::finding_packet_from_diagnostic( $finding, $report );
			$packet['observed']['measured']       = $finding['measured'];
			$packet['expected']['pass_threshold'] = $finding['pass_threshold'];
			$packets[]                            = $packet;
		}
		$commerce          = isset( $report['commerce_scorecard'] ) && is_array( $report['commerce_scorecard'] ) ? $report['commerce_scorecard'] : array();
		$commerce_findings = empty( $commerce ) ? null : Static_Site_Importer_Entity_Materializer_Registry::operation( 'commerce_scorecard_findings' );
		$commerce_findings = null === $commerce_findings ? array() : $commerce_findings( array(), $commerce );
		foreach ( is_array( $commerce_findings ) ? $commerce_findings : array() as $finding ) {
			if ( ! is_array( $finding ) ) {
				continue;
			}
			$packet                               = self::finding_packet_from_diagnostic( $finding, $report );
			$packet['observed']['measured']       = $finding['measured'];
			$packet['expected']['pass_threshold'] = $finding['pass_threshold'];
			$packets[]                            = $packet;
		}

		return array(
			'schema'        => 'blocks-engine/finding-packets/v1',
			'artifact_type' => 'FindingPacketSet',
			'version'       => 1,
			'status'        => empty( $packets ) ? 'clean' : 'reported',
			'count'         => count( $packets ),
			'packets'       => $packets,
		);
	}

	/**
	 * Determine whether a diagnostic should route as a repair finding.
	 *
	 * @param array<string,mixed> $diagnostic Normalized diagnostic.
	 * @return bool
	 */
	public static function diagnostic_is_finding_packet_candidate( array $diagnostic ): bool {
		$type = isset( $diagnostic['type'] ) && is_scalar( $diagnostic['type'] ) ? (string) $diagnostic['type'] : '';

		return in_array(
			$type,
			array(
				'unsupported_html_fallback',
				'core_html_block',
				'freeform_block',
				'invalid_block_document',
				'content_loss_abort',
				'empty_conversion',
				'local_asset_not_materialized',
				Static_Site_Importer_Report_Diagnostics::PAGE_WITHOUT_AUTHOR_STYLES_TYPE,
				'svg_materialization_failure',
				'svg_sprite_reference_failure',
				'commerce_dependency_failure',
				'commerce_product_inference_unmatched',
				'interaction_candidate',
				'runtime_dependency_missing_dom_target',
				'runtime_dependency_unsupported_element_reference',
				'runtime_dependency_parity_issue',
				'semantic_parity_navigation_missing',
				'semantic_parity_navigation_mismatch',
				'semantic_parity_landmark_missing',
				'semantic_parity_failure',
				Static_Site_Importer_Report_Diagnostics::UNSAFE_LAYOUT_CONSTRAINT_TYPE,
				Static_Site_Importer_Diagnostic_Loss_Classes::OMITTED_ARTIFACT_FILES_TYPE,
				Static_Site_Importer_Diagnostic_Loss_Classes::OMITTED_ARTIFACT_FILE_TYPE,
				Static_Site_Importer_Visual_Parity_Oracle::DIAGNOSTIC_TYPE,
			),
			true
		);
	}

	/**
	 * Convert one normalized diagnostic into a FindingPacket.
	 *
	 * @param array<string,mixed> $diagnostic Normalized diagnostic.
	 * @param array<string,mixed>|Static_Site_Importer_Import_Report $report     Full import report.
	 * @return array<string,mixed>
	 */
	public static function finding_packet_from_diagnostic( array $diagnostic, array|Static_Site_Importer_Import_Report $report ): array {
		$id       = isset( $diagnostic['id'] ) && is_scalar( $diagnostic['id'] ) ? (string) $diagnostic['id'] : 'finding';
		$type     = isset( $diagnostic['type'] ) && is_scalar( $diagnostic['type'] ) ? (string) $diagnostic['type'] : 'import_diagnostic';
		$severity = isset( $diagnostic['severity'] ) && is_scalar( $diagnostic['severity'] ) ? (string) $diagnostic['severity'] : Static_Site_Importer_Diagnostic_Normalizer::diagnostic_severity( $type );

		return array(
			'schema'               => 'blocks-engine/finding-packet/v1',
			'artifact_type'        => 'FindingPacket',
			'version'              => 1,
			'id'                   => 'finding-' . preg_replace( '/^diag-/', '', $id ),
			'diagnostic_id'        => $id,
			'type'                 => $type,
			'severity'             => $severity,
			'category'             => isset( $diagnostic['category'] ) && is_scalar( $diagnostic['category'] ) ? (string) $diagnostic['category'] : Static_Site_Importer_Diagnostic_Normalizer::diagnostic_category( $type ),
			'loss_class'           => isset( $diagnostic['loss_class'] ) && is_scalar( $diagnostic['loss_class'] ) ? (string) $diagnostic['loss_class'] : Static_Site_Importer_Diagnostic_Loss_Classes::classify( $diagnostic ),
			'diagnostic_class'     => isset( $diagnostic['diagnostic_class'] ) && is_scalar( $diagnostic['diagnostic_class'] ) ? (string) $diagnostic['diagnostic_class'] : Static_Site_Importer_Diagnostic_Loss_Classes::classify( $diagnostic ),
			'repair_class'         => isset( $diagnostic['repair_class'] ) && is_scalar( $diagnostic['repair_class'] ) ? (string) $diagnostic['repair_class'] : Static_Site_Importer_Diagnostic_Normalizer::diagnostic_repair_class( $type ),
			'acceptability'        => isset( $diagnostic['acceptability'] ) && is_scalar( $diagnostic['acceptability'] ) ? (string) $diagnostic['acceptability'] : Static_Site_Importer_Diagnostic_Loss_Classes::acceptability( Static_Site_Importer_Diagnostic_Loss_Classes::classify( $diagnostic ) ),
			'source_diagnostic'    => isset( $diagnostic['source_diagnostic'] ) && is_array( $diagnostic['source_diagnostic'] ) ? $diagnostic['source_diagnostic'] : Static_Site_Importer_Diagnostic_Normalizer::source_diagnostic_identity( $diagnostic, $diagnostic ),
			'owner'                => self::finding_owner( $diagnostic ),
			'routing'              => array(
				'component'              => self::finding_owner( $diagnostic ),
				'stage'                  => isset( $diagnostic['stage'] ) && is_scalar( $diagnostic['stage'] ) ? (string) $diagnostic['stage'] : 'import',
				'suggested_repair_class' => isset( $diagnostic['suggested_repair_class'] ) && is_scalar( $diagnostic['suggested_repair_class'] ) ? (string) $diagnostic['suggested_repair_class'] : Static_Site_Importer_Diagnostic_Normalizer::diagnostic_repair_class( $type ),
				'repair_class'           => isset( $diagnostic['repair_class'] ) && is_scalar( $diagnostic['repair_class'] ) ? (string) $diagnostic['repair_class'] : Static_Site_Importer_Diagnostic_Normalizer::diagnostic_repair_class( $type ),
				'repair_bucket'          => isset( $diagnostic['repair_bucket'] ) && is_scalar( $diagnostic['repair_bucket'] ) ? (string) $diagnostic['repair_bucket'] : '',
				'loss_class'             => isset( $diagnostic['loss_class'] ) && is_scalar( $diagnostic['loss_class'] ) ? (string) $diagnostic['loss_class'] : Static_Site_Importer_Diagnostic_Loss_Classes::classify( $diagnostic ),
				'acceptability'          => isset( $diagnostic['acceptability'] ) && is_scalar( $diagnostic['acceptability'] ) ? (string) $diagnostic['acceptability'] : Static_Site_Importer_Diagnostic_Loss_Classes::acceptability( Static_Site_Importer_Diagnostic_Loss_Classes::classify( $diagnostic ) ),
			),
			'preservation'         => array_filter(
				array(
					'strategy'             => isset( $diagnostic['preservation_strategy'] ) && is_scalar( $diagnostic['preservation_strategy'] ) ? (string) $diagnostic['preservation_strategy'] : '',
					'runtime_requirement'  => isset( $diagnostic['runtime_requirement'] ) && is_scalar( $diagnostic['runtime_requirement'] ) ? (string) $diagnostic['runtime_requirement'] : '',
					'materialization_path' => isset( $diagnostic['materialization_path'] ) && is_scalar( $diagnostic['materialization_path'] ) ? (string) $diagnostic['materialization_path'] : '',
				)
			),
			'provenance'           => Static_Site_Importer_Diagnostic_Projection::validation_provenance( $report ),
			'reproduction_context' => array_merge(
				Static_Site_Importer_Diagnostic_Projection::validation_reproduction_context( $report ),
				array(
					'source_path' => isset( $diagnostic['source_path'] ) && is_scalar( $diagnostic['source_path'] ) ? (string) $diagnostic['source_path'] : '',
					'selector'    => isset( $diagnostic['selector'] ) && is_scalar( $diagnostic['selector'] ) ? (string) $diagnostic['selector'] : '',
					'block_path'  => isset( $diagnostic['block_path'] ) && is_scalar( $diagnostic['block_path'] ) ? (string) $diagnostic['block_path'] : '',
				)
			),
			'source'               => array(
				'path'     => isset( $diagnostic['source_path'] ) && is_scalar( $diagnostic['source_path'] ) ? (string) $diagnostic['source_path'] : '',
				'selector' => isset( $diagnostic['selector'] ) && is_scalar( $diagnostic['selector'] ) ? (string) $diagnostic['selector'] : '',
				'snippet'  => isset( $diagnostic['source_html_preview'] ) && is_scalar( $diagnostic['source_html_preview'] ) ? (string) $diagnostic['source_html_preview'] : ( isset( $diagnostic['html_excerpt'] ) && is_scalar( $diagnostic['html_excerpt'] ) ? (string) $diagnostic['html_excerpt'] : '' ),
			),
			'observed'             => array(
				'output'      => isset( $diagnostic['emitted_block_preview'] ) && is_scalar( $diagnostic['emitted_block_preview'] ) ? (string) $diagnostic['emitted_block_preview'] : '',
				'block_name'  => isset( $diagnostic['block_name'] ) && is_scalar( $diagnostic['block_name'] ) ? (string) $diagnostic['block_name'] : '',
				'reason_code' => isset( $diagnostic['reason_code'] ) && is_scalar( $diagnostic['reason_code'] ) ? (string) $diagnostic['reason_code'] : Static_Site_Importer_Diagnostic_Normalizer::diagnostic_reason_code( $type, $diagnostic ),
			),
			'expected'             => array(
				'outcome' => self::finding_expected_outcome( $diagnostic ),
			),
			'refs'                 => array_values( Static_Site_Importer_Diagnostic_Projection::validation_artifact_refs() ),
		);
	}

	/**
	 * Route a finding to the most likely upstream owner.
	 *
	 * @param array<string,mixed> $diagnostic Normalized diagnostic.
	 * @return string
	 */
	public static function finding_owner( array $diagnostic ): string {
		$engine = isset( $diagnostic['engine'] ) && is_scalar( $diagnostic['engine'] ) ? (string) $diagnostic['engine'] : '';
		if ( '' === $engine ) {
			$engine = isset( $diagnostic['converter'] ) && is_scalar( $diagnostic['converter'] ) ? (string) $diagnostic['converter'] : '';
		}
		if ( '' !== $engine ) {
			return $engine;
		}

		$type = isset( $diagnostic['type'] ) && is_scalar( $diagnostic['type'] ) ? (string) $diagnostic['type'] : '';
		if ( Static_Site_Importer_Visual_Parity_Oracle::DIAGNOSTIC_TYPE === $type || str_contains( $type, 'svg' ) || str_contains( $type, 'asset' ) ) {
			return 'static-site-importer';
		}

		return 'blocks-engine/php-transformer';
	}

	/**
	 * Explain the target repair state for a finding.
	 *
	 * @param array<string,mixed> $diagnostic Normalized diagnostic.
	 * @return string
	 */
	public static function finding_expected_outcome( array $diagnostic ): string {
		if ( isset( $diagnostic['expected_outcome'] ) && is_string( $diagnostic['expected_outcome'] ) && '' !== $diagnostic['expected_outcome'] ) {
			return $diagnostic['expected_outcome'];
		}
		$type = isset( $diagnostic['type'] ) && is_scalar( $diagnostic['type'] ) ? (string) $diagnostic['type'] : '';
		if ( in_array( $type, array( 'unsupported_html_fallback', 'core_html_block', 'freeform_block' ), true ) ) {
			return 'Generate first-class WordPress block markup without fallback core/html or core/freeform output.';
		}
		if ( Static_Site_Importer_Report_Diagnostics::PAGE_WITHOUT_AUTHOR_STYLES_TYPE === $type ) {
			return 'Materialize the source document\'s author styles as stylesheet assets scoped to the page route so the imported page renders with its source styling.';
		}
		if ( Static_Site_Importer_Report_Diagnostics::UNSAFE_LAYOUT_CONSTRAINT_TYPE === $type ) {
			return 'Do not apply generated fixed geometry to a CSS-owned container whose child topology changed; preserve its layout contract before materialization.';
		}
		if ( in_array( $type, array( 'content_loss_abort', 'empty_conversion', 'invalid_block_document' ), true ) ) {
			return 'Convert the source content into valid non-empty WordPress block markup without losing source content.';
		}
		if ( in_array( $type, array( 'runtime_dependency_missing_dom_target', 'runtime_dependency_unsupported_element_reference', 'runtime_dependency_parity_issue' ), true ) ) {
			return 'Runtime scripts should be preserved only with DOM targets and browser elements that exist in the imported WordPress page.';
		}
		if ( str_starts_with( $type, 'semantic_parity_' ) ) {
			return 'Generate core WordPress blocks whose navigation, landmark, label, and URL semantics match the source structure.';
		}
		if ( Static_Site_Importer_Visual_Parity_Oracle::DIAGNOSTIC_TYPE === $type ) {
			return 'Imported WordPress section geometry and typography should match the capture within documented tolerances.';
		}
		if ( Static_Site_Importer_Block_Theme_Scorecard::FINDING_TYPE === $type ) {
			return 'The materialized theme should meet the block theme scorecard pass threshold for the ' . (string) ( $diagnostic['check'] ?? '' ) . ' check.';
		}

		return 'Import should complete without this diagnostic being reported.';
	}
}
