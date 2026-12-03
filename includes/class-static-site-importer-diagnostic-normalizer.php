<?php
/**
 * Canonical import diagnostic normalization.
 *
 * @package StaticSiteImporter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Static_Site_Importer_Diagnostic_Loss_Classes' ) ) {
	require_once __DIR__ . '/class-static-site-importer-diagnostic-loss-classes.php';
}
if ( ! class_exists( 'Static_Site_Importer_Visual_Parity_Oracle' ) ) {
	require_once __DIR__ . '/class-static-site-importer-visual-parity-oracle.php';
}

/** Normalizes import diagnostics for machine consumers. */
final class Static_Site_Importer_Diagnostic_Normalizer {
	/**
	 * Severity of SSI-owned quality reasons and their diagnostic aliases.
	 * Producer or extension codes not listed here default to warning.
	 */
	private const QUALITY_REASON_SEVERITIES = array(
		'content_loss_abort'                  => 'error',
		'empty_conversion'                    => 'error',
		'invalid_block_document'              => 'error',
		'invalid_block'                       => 'error',
		'commerce_dependency_failure'         => 'error',
		'woocommerce_missing'                 => 'error',
		'unsupported_html_fallback'           => 'error',
		'core_html_block'                     => 'error',
		'freeform_block'                      => 'error',
		'page_compile_omitted'                => 'error',
		'dropped_artifact_files'              => 'error',
		'empty_asset'                         => 'error',
		'unsafe_inline_svg'                   => 'error',
		'image_missing_source'                => 'error',
		'svg_materialization_failure'         => 'error',
		'svg_sprite_reference_failure'        => 'error',
		'form_submission_setup_required'      => 'error',
		'companion_plugin_missing'            => 'error',
		'runtime_dependency_parity'           => 'error',
		'semantic_parity_failure'             => 'error',
		'visual_parity_mismatch'              => 'error',
		'editability_policy_failed'           => 'error',
		'canonical_plan_quality_gate_failed'  => 'error',
		'unsafe_layout_constraint'            => 'error',
		'jetpack_missing'                     => 'warning',
		'redirection_missing'                 => 'warning',
		'the-events-calendar_missing'         => 'warning',
		'translatepress-multilingual_missing' => 'warning',
		'external_source_missing'             => 'warning',
		'non_public_theme_file'               => 'warning',
		'literal_preset_color'                => 'warning',
		'unreferenced_engine_class'           => 'warning',
		'unnamed_preset'                      => 'warning',
		'duplicate_preset_name'               => 'warning',
		'unused_runtime_file'                 => 'warning',
		'bootstrap_unit_without_feature'      => 'warning',
	);

	/**
	 * Return the first non-empty scalar from a row.
	 *
	 * @param array<string,mixed> $row  Source row.
	 * @param array<int,string>   $keys Candidate keys.
	 * @return string
	 */
	public static function first_scalar( array $row, array $keys ): string {
		foreach ( $keys as $key ) {
			if ( isset( $row[ $key ] ) && is_scalar( $row[ $key ] ) && '' !== trim( (string) $row[ $key ] ) ) {
				return (string) $row[ $key ];
			}
		}

		return '';
	}

	/**
	 * Normalize import diagnostics into a stable, machine-actionable shape.
	 *
	 * @param Static_Site_Importer_Import_Report $report Import report.
	 * @return void
	 */
	public static function normalize_import_diagnostics( Static_Site_Importer_Import_Report $report ): void {
		if ( empty( $report['diagnostics'] ) || ! is_array( $report['diagnostics'] ) ) {
			return;
		}

		// Plan diagnostics are a lossy projection of quality.fallbacks. Restore
		// producer evidence by exact page/code/selector, never by page alone.
		$fallbacks = array();
		foreach ( $report['quality']['fallbacks'] ?? array() as $fallback ) {
			if ( is_array( $fallback ) ) {
				$fallbacks[ self::producer_fallback_key( $fallback ) ][] = $fallback;
			}
		}
		$normalized = array();
		$seen       = array();
		foreach ( array_values( $report['diagnostics'] ) as $index => $diagnostic ) {
			if ( ! is_array( $diagnostic ) ) {
				continue;
			}
			if ( self::is_count_only_diagnostic( $diagnostic ) ) {
				continue;
			}

			$source      = isset( $diagnostic['source'] ) && is_scalar( $diagnostic['source'] ) ? (string) $diagnostic['source'] : '';
			$source_path = isset( $diagnostic['source_path'] ) && is_scalar( $diagnostic['source_path'] ) ? (string) $diagnostic['source_path'] : '';
			if ( '' === $source_path ) {
				// Blocks Engine's ArtifactCompiler::diagnostic() nests the page in context.
				$source_path = is_array( $diagnostic['context'] ?? null ) ? self::first_scalar( $diagnostic['context'], array( 'source_path' ) ) : '';
			}
			if ( '' === $source_path ) {
				$source_path = self::diagnostic_source_path( $source );
			}

			$matches = $fallbacks[ self::producer_fallback_key( array_merge( $diagnostic, array( 'source_path' => $source_path ) ) ) ] ?? array();
			if ( 1 === count( $matches ) ) {
				foreach ( array( 'binding', 'form', 'controls', 'source_html_preview', 'html_excerpt', 'excerpt' ) as $field ) {
					if ( isset( $matches[0][ $field ] ) ) {
						$diagnostic[ $field ] = $matches[0][ $field ];
					}
				}
			}

			// The compiler reports dropped files as warnings that classify as
			// acceptable conversion if left untouched. Re-owning gives the row an
			// importer-owned type and explicit loss class so the loss is counted
			// and gated instead of filed as a clean conversion.
			$diagnostic = Static_Site_Importer_Diagnostic_Loss_Classes::reown_compiler_file_drop( $diagnostic );
			// Degrade codes are accepted, reported losses with a named unit and layer.
			$diagnostic  = Static_Site_Importer_Diagnostic_Loss_Classes::reown_reported_loss( $diagnostic );
			$type        = isset( $diagnostic['type'] ) && is_scalar( $diagnostic['type'] ) ? (string) $diagnostic['type'] : 'import_diagnostic';
			$reason_code = self::diagnostic_reason_code( $type, $diagnostic );

			$machine                     = array(
				'id'                     => self::diagnostic_id( $index, $type, $source_path, $reason_code ),
				'severity'               => self::diagnostic_severity( $type ),
				'category'               => self::diagnostic_category( $type ),
				'reason_code'            => $reason_code,
				'suggested_repair_class' => self::diagnostic_repair_class( $type ),
				'repair_class'           => self::diagnostic_repair_class( $type ),
				'source_path'            => $source_path,
			);
			$machine['loss_class']       = Static_Site_Importer_Diagnostic_Loss_Classes::classify( array_merge( $diagnostic, $machine ) );
			$machine['diagnostic_class'] = $machine['loss_class'];
			$machine['acceptability']    = Static_Site_Importer_Diagnostic_Loss_Classes::acceptability( $machine['loss_class'] );
			$source_diagnostic           = self::source_diagnostic_identity( $diagnostic, $machine );
			if ( ! empty( $source_diagnostic ) ) {
				$machine['source_diagnostic'] = $source_diagnostic;
			}
			if ( Static_Site_Importer_Diagnostic_Loss_Classes::PRESERVED_RUNTIME_ISLAND === $machine['loss_class'] ) {
				$machine['repair_bucket'] = Static_Site_Importer_Diagnostic_Loss_Classes::PRESERVED_RUNTIME_ISLAND;
				$machine['group_key']     = Static_Site_Importer_Diagnostic_Loss_Classes::PRESERVED_RUNTIME_ISLAND;
			}

			$selector = isset( $diagnostic['selector'] ) && is_scalar( $diagnostic['selector'] ) ? trim( (string) $diagnostic['selector'] ) : '';
			if ( '' !== $selector ) {
				$machine['selector'] = $selector;
			}

			if ( isset( $diagnostic['line'] ) && is_numeric( $diagnostic['line'] ) ) {
				$machine['line'] = (int) $diagnostic['line'];
			}

			if ( isset( $diagnostic['line_range'] ) ) {
				$machine['line_range'] = $diagnostic['line_range'];
			}

			$context = self::diagnostic_context( $diagnostic );
			if ( ! empty( $context ) ) {
				$machine['context'] = $context;
			}

			// For SSI-owned types the gate and the normalized diagnostic share one severity.
			if ( isset( self::QUALITY_REASON_SEVERITIES[ $type ] ) ) {
				$diagnostic['severity'] = $machine['severity'];
			}
			$row = Static_Site_Importer_Diagnostic_Loss_Classes::apply( array_merge( $machine, $diagnostic ) );
			if ( Static_Site_Importer_Diagnostic_Loss_Classes::PRESERVED_RUNTIME_ISLAND === $row['loss_class'] ) {
				$repair_bucket = isset( $row['repair_bucket'] ) && is_scalar( $row['repair_bucket'] ) ? (string) $row['repair_bucket'] : '';
				if ( '' === $repair_bucket || in_array( $repair_bucket, array( 'static_site_import_quality', 'import_quality' ), true ) ) {
					$row['repair_bucket'] = Static_Site_Importer_Diagnostic_Loss_Classes::PRESERVED_RUNTIME_ISLAND;
					$row['group_key']     = Static_Site_Importer_Diagnostic_Loss_Classes::PRESERVED_RUNTIME_ISLAND;
				}
			}
			$row = self::with_canonical_finding_fields( $row );
			$key = self::diagnostic_dedupe_key( $row );
			if ( isset( $seen[ $key ] ) ) {
				$normalized[ $seen[ $key ] ] = self::merge_diagnostic_context( $normalized[ $seen[ $key ] ], $row );
				continue;
			}

			$seen[ $key ] = count( $normalized );
			$normalized[] = $row;
		}

		$report['diagnostics'] = $normalized;
	}

	/** Exact producer location shared by raw fallbacks and plan diagnostics. */
	private static function producer_fallback_key( array $finding ): string {
		return (string) ( $finding['source_path'] ?? $finding['source'] ?? '' ) . "\n"
			. (string) ( $finding['diagnostic_code'] ?? $finding['code'] ?? $finding['reason_code'] ?? '' ) . "\n"
			. (string) ( $finding['selector'] ?? '' );
	}

	/**
	 * Canonical finding fields every normalized import-report row carries.
	 *
	 * @var array<int,string>
	 */
	public const CANONICAL_FINDING_FIELDS = array( 'code', 'severity', 'unit', 'location', 'message', 'reason_code', 'metrics', 'owning_layer', 'loss_class', 'acceptability' );

	/**
	 * Project producer field variants onto the canonical finding fields.
	 *
	 * Additive: every producer field stays on the row under its own name, so
	 * no data is lost; the canonical fields are filled from them.
	 *
	 * - `code`: `code`, else `diagnostic_code`, else `type`.
	 * - `location`: `source_path`, else `path`, else `url`, else Blocks Engine's
	 *   `context.source_path`.
	 * - `message`: `message`, else `summary`, else `reason` (producer free text),
	 *   else `error_message`.
	 * - `metrics`: numeric `metrics` entries, Blocks Engine editability
	 *   `context.metric`/`actual`/`maximum` as `<metric>` and `<metric>_maximum`,
	 *   and `omitted_count`.
	 * - `unit` and `owning_layer`: the producer value, else the reported-loss
	 *   registry, else `owning_layer` from a `static_site_importer_` code or a
	 *   Blocks Engine `source` class; '' when no producer names it.
	 * - `acceptability`: always derived from the final `loss_class`.
	 *
	 * @param array<string,mixed> $row Normalized diagnostic row.
	 * @return array<string,mixed>
	 */
	public static function with_canonical_finding_fields( array $row ): array {
		$context = is_array( $row['context'] ?? null ) ? $row['context'] : array();

		$row['code']     = self::first_scalar( $row, array( 'code', 'diagnostic_code', 'type' ) );
		$row['severity'] = self::first_scalar( $row, array( 'severity' ) );
		$row['unit']     = self::first_scalar( $row, array( 'unit' ) );
		$row['location'] = self::first_scalar( $row, array( 'source_path', 'path', 'url' ) );
		if ( '' === $row['location'] ) {
			$row['location'] = self::first_scalar( $context, array( 'source_path' ) );
		}
		$row['message']       = self::first_scalar( $row, array( 'message', 'summary', 'reason', 'error_message' ) );
		$row['reason_code']   = self::first_scalar( $row, array( 'reason_code' ) );
		$row['metrics']       = self::diagnostic_metrics( $row );
		$row['owning_layer']  = self::diagnostic_owning_layer( $row );
		$row['loss_class']    = self::first_scalar( $row, array( 'loss_class' ) );
		$row['acceptability'] = Static_Site_Importer_Diagnostic_Loss_Classes::finding_acceptability( $row['loss_class'], $row );

		return $row;
	}

	/**
	 * Numeric metrics from the producer field variants.
	 *
	 * @param array<string,mixed> $row Diagnostic row.
	 * @return array<string,int|float>
	 */
	public static function diagnostic_metrics( array $row ): array {
		$metrics = array();
		foreach ( is_array( $row['metrics'] ?? null ) ? $row['metrics'] : array() as $name => $value ) {
			if ( is_string( $name ) && is_numeric( $value ) ) {
				$metrics[ $name ] = 0 + $value;
			}
		}
		$context = is_array( $row['context'] ?? null ) ? $row['context'] : array();
		$metric  = isset( $context['metric'] ) && is_string( $context['metric'] ) ? sanitize_key( $context['metric'] ) : '';
		if ( '' !== $metric && is_numeric( $context['actual'] ?? null ) && ! isset( $metrics[ $metric ] ) ) {
			$metrics[ $metric ] = 0 + $context['actual'];
			if ( is_numeric( $context['maximum'] ?? null ) ) {
				$metrics[ $metric . '_maximum' ] = 0 + $context['maximum'];
			}
		}
		if ( is_numeric( $row['omitted_count'] ?? null ) && ! isset( $metrics['omitted_count'] ) ) {
			$metrics['omitted_count'] = 0 + $row['omitted_count'];
		}

		return $metrics;
	}

	/**
	 * Layer that owns a finding, when a producer or the registry names it.
	 *
	 * @param array<string,mixed> $row Diagnostic row.
	 * @return string
	 */
	public static function diagnostic_owning_layer( array $row ): string {
		$layer = self::first_scalar( $row, array( 'owning_layer' ) );
		if ( '' !== $layer ) {
			return $layer;
		}
		$reported = Static_Site_Importer_Diagnostic_Loss_Classes::reported_loss( $row );
		if ( array() !== $reported ) {
			return $reported['owning_layer'];
		}
		if ( str_starts_with( self::first_scalar( $row, array( 'code' ) ), 'static_site_importer_' ) ) {
			return Static_Site_Importer_Diagnostic_Loss_Classes::OWNING_LAYER_STATIC_SITE_IMPORTER;
		}
		if ( str_starts_with( ltrim( self::first_scalar( $row, array( 'source' ) ), '\\' ), 'Automattic\\BlocksEngine\\' ) ) {
			return Static_Site_Importer_Diagnostic_Loss_Classes::OWNING_LAYER_BLOCKS_ENGINE;
		}

		return '';
	}

	/**
	 * Check whether a diagnostic is only a count/index placeholder.
	 *
	 * @param array<string,mixed> $diagnostic Candidate diagnostic.
	 * @return bool
	 */
	public static function is_count_only_diagnostic( array $diagnostic ): bool {
		$type   = sanitize_key( self::first_scalar( $diagnostic, array( 'type', 'kind', 'code' ) ) );
		$reason = self::first_scalar( $diagnostic, array( 'reason_code', 'reason', 'error_code', 'message' ) );

		if ( ! self::is_placeholder_scalar( $type ) && ! in_array( $type, array( 'diagnostic', 'import_diagnostic', 'static_site_fixture_diagnostic', 'static_site_importer_diagnostic' ), true ) ) {
			return false;
		}
		if ( '' !== $reason && ! self::is_placeholder_scalar( $reason ) ) {
			return false;
		}

		foreach ( array( 'selector', 'source_snippet', 'source_html_preview', 'emitted_block_preview', 'observed_output', 'html_excerpt', 'excerpt', 'script_path', 'src', 'href', 'expected', 'observed' ) as $field ) {
			if ( isset( $diagnostic[ $field ] ) && is_scalar( $diagnostic[ $field ] ) && ! self::is_placeholder_scalar( (string) $diagnostic[ $field ] ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Check whether a scalar is a placeholder rather than source evidence.
	 *
	 * @param string $value Value.
	 * @return bool
	 */
	public static function is_placeholder_scalar( string $value ): bool {
		$value = trim( strtolower( $value ) );

		return '' === $value || '(none)' === $value || 'none' === $value || 1 === preg_match( '/^\d+$/', $value );
	}

	/**
	 * Build a dedupe key that can collapse SSI and Blocks Engine echoes of the same finding.
	 *
	 * @param array<string,mixed> $diagnostic Diagnostic row.
	 * @return string
	 */
	public static function diagnostic_dedupe_key( array $diagnostic ): string {
		$source_path = isset( $diagnostic['source_path'] ) && is_scalar( $diagnostic['source_path'] ) ? (string) $diagnostic['source_path'] : '';
		$selector    = isset( $diagnostic['selector'] ) && is_scalar( $diagnostic['selector'] ) ? (string) $diagnostic['selector'] : '';
		$reason      = self::first_scalar( $diagnostic, array( 'reason_code', 'reason', 'error_code' ) );
		$loss_class  = isset( $diagnostic['loss_class'] ) && is_scalar( $diagnostic['loss_class'] ) ? (string) $diagnostic['loss_class'] : '';

		if ( '' !== $source_path && '' !== $selector && '' !== $reason ) {
			return implode( '|', array( 'context', $source_path, $selector, sanitize_key( $reason ), $loss_class ) );
		}

		return implode( '|', array_map( 'strval', array( 'identity', $diagnostic['id'] ?? '', $diagnostic['type'] ?? '', $source_path, $selector, $diagnostic['reason_code'] ?? '' ) ) );
	}

	/**
	 * Merge duplicate diagnostics without discarding source evidence from either producer.
	 *
	 * @param array<string,mixed> $primary   First diagnostic row.
	 * @param array<string,mixed> $duplicate Duplicate diagnostic row.
	 * @return array<string,mixed>
	 */
	public static function merge_diagnostic_context( array $primary, array $duplicate ): array {
		foreach ( $duplicate as $field => $value ) {
			if ( ! array_key_exists( $field, $primary ) || '' === $primary[ $field ] || null === $primary[ $field ] || array() === $primary[ $field ] ) {
				$primary[ $field ] = $value;
			}
		}

		return $primary;
	}

	/**
	 * Build a stable diagnostic ID.
	 *
	 * @param int    $index       Zero-based diagnostic position.
	 * @param string $type        Diagnostic type.
	 * @param string $source_path Source-relative path.
	 * @param string $reason_code Reason code.
	 * @return string Diagnostic ID.
	 */
	public static function diagnostic_id( int $index, string $type, string $source_path, string $reason_code ): string {
		$slug = sanitize_key( $type . '-' . $reason_code . '-' . $source_path );
		if ( '' === $slug ) {
			$slug = 'import-diagnostic';
		}

		return sprintf( 'diag-%03d-%s', $index + 1, substr( $slug, 0, 80 ) );
	}

	/**
	 * Infer a source-relative path from a diagnostic source label.
	 *
	 * @param string $source Diagnostic source label.
	 * @return string Source-relative path or generated artifact path.
	 */
	public static function diagnostic_source_path( string $source ): string {
		if ( str_contains( $source, ':' ) ) {
			return (string) substr( $source, strpos( $source, ':' ) + 1 );
		}

		return $source;
	}

	/**
	 * Normalize a diagnostic reason code.
	 *
	 * @param string              $type       Diagnostic type.
	 * @param array<string,mixed> $diagnostic Diagnostic record.
	 * @return string Reason code.
	 */
	public static function diagnostic_reason_code( string $type, array $diagnostic ): string {
		foreach ( array( 'reason_code', 'reason', 'error_code' ) as $key ) {
			if ( ! isset( $diagnostic[ $key ] ) || ! is_scalar( $diagnostic[ $key ] ) ) {
				continue;
			}

			$value = trim( (string) $diagnostic[ $key ] );
			if ( '' !== $value && ! preg_match( '/^\d+$/', $value ) ) {
				return sanitize_key( $value );
			}
		}

		return sanitize_key( $type );
	}

	/**
	 * Classify diagnostic severity for repair prioritization.
	 *
	 * @param string $type Diagnostic type.
	 * @return string Severity.
	 */
	public static function diagnostic_severity( string $type ): string {
		return self::QUALITY_REASON_SEVERITIES[ $type ] ?? 'warning';
	}

	/**
	 * Classify diagnostics by generic repair category.
	 *
	 * @param string $type Diagnostic type.
	 * @return string Category.
	 */
	public static function diagnostic_category( string $type ): string {
		$categories = array(
			'local_asset_not_materialized'               => 'unresolved_asset',
			'unresolved_internal_link'                   => 'broken_internal_link',
			'unsafe_inline_svg'                          => 'unsafe_svg',
			'svg_materialization_failure'                => 'unresolved_asset',
			'svg_sprite_reference_failure'               => 'unresolved_asset',
			Static_Site_Importer_Report_Diagnostics::PAGE_WITHOUT_AUTHOR_STYLES_TYPE => 'stylesheet_coverage',
			'unsupported_source_document'                => 'unsupported_source',
			'unsupported_html_fallback'                  => 'unsupported_element',
			'core_html_block'                            => 'fallback_block',
			'freeform_block'                             => 'fallback_block',
			'invalid_block_document'                     => 'conversion_quality',
			'content_loss_abort'                         => 'conversion_quality',
			'empty_conversion'                           => 'conversion_quality',
			'source_region_unassigned'                   => 'source_region',
			'commerce_dependency_failure'                => 'conversion_quality',
			'commerce_product_inference_unmatched'       => 'conversion_quality',
			'interaction_candidate'                      => 'source_interaction',
			'runtime_dependency_missing_dom_target'      => 'runtime_dependency_parity',
			'runtime_dependency_unsupported_element_reference' => 'runtime_dependency_parity',
			'runtime_dependency_vendor_telemetry_script' => 'runtime_dependency_parity',
			'runtime_dependency_parity_issue'            => 'runtime_dependency_parity',
			'semantic_parity_navigation_missing'         => 'semantic_parity',
			'semantic_parity_navigation_mismatch'        => 'semantic_parity',
			'semantic_parity_landmark_missing'           => 'semantic_parity',
			'semantic_parity_failure'                    => 'semantic_parity',
			Static_Site_Importer_Diagnostic_Loss_Classes::OMITTED_ARTIFACT_FILES_TYPE => 'unresolved_asset',
			Static_Site_Importer_Diagnostic_Loss_Classes::OMITTED_ARTIFACT_FILE_TYPE => 'unresolved_asset',
			Static_Site_Importer_Visual_Parity_Oracle::DIAGNOSTIC_TYPE => 'visual_parity',
		);

		return $categories[ $type ] ?? 'import_quality';
	}

	/**
	 * Suggest a generic repair class for a diagnostic type.
	 *
	 * @param string $type Diagnostic type.
	 * @return string Suggested repair class.
	 */
	public static function diagnostic_repair_class( string $type ): string {
		$classes = array(
			'local_asset_not_materialized'               => 'materialize_or_rewrite_asset',
			'unresolved_internal_link'                   => 'rewrite_or_create_internal_target',
			'unsafe_inline_svg'                          => 'sanitize_or_externalize_svg',
			'svg_materialization_failure'                => 'materialize_or_rewrite_asset',
			'svg_sprite_reference_failure'               => 'materialize_or_rewrite_asset',
			Static_Site_Importer_Report_Diagnostics::PAGE_WITHOUT_AUTHOR_STYLES_TYPE => 'restore_author_stylesheet_extraction',
			'unsupported_source_document'                => 'convert_source_document',
			'unsupported_html_fallback'                  => 'replace_unsupported_html',
			'core_html_block'                            => 'replace_fallback_block',
			'freeform_block'                             => 'replace_fallback_block',
			'invalid_block_document'                     => 'repair_generated_block_markup',
			'content_loss_abort'                         => 'repair_source_conversion',
			'empty_conversion'                           => 'repair_source_conversion',
			'source_region_unassigned'                   => 'assign_or_ignore_source_region',
			'commerce_dependency_failure'                => 'install_or_configure_dependency',
			'commerce_product_inference_unmatched'       => 'provide_structured_product_data',
			'interaction_candidate'                      => 'inspect_interactive_behavior',
			'runtime_dependency_missing_dom_target'      => 'restore_or_remove_runtime_dom_dependency',
			'runtime_dependency_unsupported_element_reference' => 'replace_unsupported_runtime_element',
			'runtime_dependency_vendor_telemetry_script' => 'review_vendor_telemetry_script',
			'runtime_dependency_parity_issue'            => 'inspect_runtime_dependency_parity',
			'semantic_parity_navigation_missing'         => 'generate_core_navigation_parity',
			'semantic_parity_navigation_mismatch'        => 'repair_core_navigation_items',
			'semantic_parity_landmark_missing'           => 'generate_semantic_landmark_parity',
			'semantic_parity_failure'                    => 'repair_semantic_structure',
			Static_Site_Importer_Diagnostic_Loss_Classes::OMITTED_ARTIFACT_FILES_TYPE => 'raise_compiler_file_limit',
			Static_Site_Importer_Diagnostic_Loss_Classes::OMITTED_ARTIFACT_FILE_TYPE => 'raise_compiler_file_limit',
			Static_Site_Importer_Visual_Parity_Oracle::DIAGNOSTIC_TYPE => 'repair_visual_section_geometry',
		);

		return $classes[ $type ] ?? 'inspect_import_diagnostic';
	}

	/**
	 * Preserve source diagnostic identity fields alongside the normalized row.
	 *
	 * @param array<string,mixed> $diagnostic Raw diagnostic row.
	 * @param array<string,mixed> $machine    Normalized diagnostic row.
	 * @return array<string,string>
	 */
	public static function source_diagnostic_identity( array $diagnostic, array $machine ): array {
		$identity = array();
		foreach ( array( 'id', 'type', 'kind', 'code', 'reason_code', 'reason', 'message', 'source_path', 'selector', 'stage', 'engine' ) as $field ) {
			$value = self::first_scalar( $diagnostic, array( $field ) );
			if ( '' === $value ) {
				$value = self::first_scalar( $machine, array( $field ) );
			}
			if ( '' !== $value ) {
				$identity[ $field ] = $value;
			}
		}

		return $identity;
	}

	/**
	 * Extract concise diagnostic context for repair prompts.
	 *
	 * @param array<string,mixed> $diagnostic Diagnostic record.
	 * @return array<string,mixed> Context fields.
	 */
	public static function diagnostic_context( array $diagnostic ): array {
		$context = array();
		foreach ( array( 'href', 'tag', 'tag_name', 'block_name', 'block_path', 'excerpt', 'html_excerpt', 'source_html_preview', 'error_message', 'kind', 'script_path', 'element', 'handle', 'src', 'expected', 'observed', 'label', 'source_label', 'generated_label', 'url', 'source_url', 'generated_url', 'landmark', 'role', 'captured_state_count', 'recorded_state_count' ) as $key ) {
			if ( array_key_exists( $key, $diagnostic ) && null !== $diagnostic[ $key ] && '' !== $diagnostic[ $key ] ) {
				$context[ $key ] = $diagnostic[ $key ];
			}
		}

		return $context;
	}
}
