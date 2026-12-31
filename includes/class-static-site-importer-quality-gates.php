<?php
/**
 * Evaluates import quality gates from a finalized diagnostic report.
 *
 * @package StaticSiteImporter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Static_Site_Importer_Artifact_Diagnostics_Adapter' ) ) {
	require_once __DIR__ . '/class-static-site-importer-artifact-diagnostics-adapter.php';
}
if ( ! class_exists( 'Static_Site_Importer_Diagnostic_Loss_Classes' ) ) {
	require_once __DIR__ . '/class-static-site-importer-diagnostic-loss-classes.php';
}
if ( ! class_exists( 'Static_Site_Importer_Form_Fallback_Contract' ) ) {
	require_once __DIR__ . '/class-static-site-importer-form-fallback-contract.php';
}
if ( ! class_exists( 'Static_Site_Importer_Diagnostic_Normalizer' ) ) {
	require_once __DIR__ . '/class-static-site-importer-diagnostic-normalizer.php';
}
if ( ! class_exists( 'Static_Site_Importer_Visual_Parity_Oracle' ) ) {
	require_once __DIR__ . '/class-static-site-importer-visual-parity-oracle.php';
}
if ( ! class_exists( 'Static_Site_Importer_Product_Finding_Materializer' ) ) {
	require_once __DIR__ . '/class-static-site-importer-product-finding-materializer.php';
}
if ( ! class_exists( 'Static_Site_Importer_Entity_Materializer_Registry' ) ) {
	require_once __DIR__ . '/class-static-site-importer-entity-materializer-registry.php';
}
if ( ! class_exists( 'Static_Site_Importer_Dependency_Manager' ) ) {
	require_once __DIR__ . '/class-static-site-importer-dependency-manager.php';
}
if ( ! class_exists( 'Static_Site_Importer_Theme_Hygiene' ) ) {
	require_once __DIR__ . '/class-static-site-importer-theme-hygiene.php';
}

/** Computes quality-gate status from normalized import diagnostics. */
final class Static_Site_Importer_Quality_Gates {
	/**
	 * Severity of each quality gate reason, for the whole import: `error` means
	 * the delivered site is likely missing or misrepresenting content, `warning`
	 * means it is whole but degraded. This is a verdict on the site, not on one
	 * diagnostic row: a single fallback block stays a warning-severity
	 * diagnostic while `unsupported_html_fallback` is an error reason.
	 * Producer or extension codes not listed here default to warning.
	 */
	private const REASON_SEVERITIES = array(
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
		Static_Site_Importer_Diagnostic_Loss_Classes::OVERLAPPING_PROVIDER_BINDING => 'error',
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

	/** Failure reason for source pages omitted from the compiled plan. */
	public const OMITTED_PAGE_FAILURE_REASON = 'page_compile_omitted';

	/**
	 * Finalize quality summary and gate status.
	 *
	 * @param Static_Site_Importer_Import_Report $report Import report.
	 * @param array<string,mixed> $args   Import args.
	 * @return array<string, mixed>
	 */
	public static function finalize_quality_report( Static_Site_Importer_Import_Report $report, array $args ): array {
		self::normalize_quality_report( $report );
		// Restore producer binding evidence before receipt predicates inspect it.
		Static_Site_Importer_Diagnostic_Normalizer::normalize_import_diagnostics( $report );
		self::reconcile_provider_materialized_fallbacks( $report );
		self::mark_active_companion_script_fallbacks_materialized( $report );
		Static_Site_Importer_Diagnostic_Normalizer::normalize_import_diagnostics( $report );

		$quality            = $report['quality'];
		$fallbacks          = is_array( $report['quality']['fallbacks'] ?? null ) ? $report['quality']['fallbacks'] : array();
		$fallback_admission = self::fallback_admission_counts( $fallbacks, (int) $quality['fallback_count'] );
		$quality['accepted_preserved_runtime_island_count'] = $fallback_admission['accepted'];
		$quality['unsupported_fallback_count']              = $fallback_admission['unsupported'];
		$quality['unsafe_layout_constraint_count']          = count( array_filter( $report['diagnostics'] ?? array(), static fn( $diagnostic ): bool => is_array( $diagnostic ) && Static_Site_Importer_Report_Diagnostics::UNSAFE_LAYOUT_CONSTRAINT_TYPE === ( $diagnostic['type'] ?? '' ) ) );
		$quality['omitted_file_count']                      = self::omitted_file_count( $report['diagnostics'] ?? array() );
		$quality['omitted_page_count']                      = count( Static_Site_Importer_Diagnostic_Loss_Classes::omitted_page_paths( $report['diagnostics'] ?? array() ) );
		$quality['overlapping_provider_binding_count']      = count( array_filter( $report['diagnostics'] ?? array(), static fn( $diagnostic ): bool => Static_Site_Importer_Diagnostic_Loss_Classes::OVERLAPPING_PROVIDER_BINDING === ( $diagnostic['code'] ?? '' ) ) );
		$quality['visual_parity_failure_count']             = count(
			array_filter(
				$report['diagnostics'] ?? array(),
				static fn( $diagnostic ): bool => is_array( $diagnostic ) && Static_Site_Importer_Visual_Parity_Oracle::DIAGNOSTIC_TYPE === ( $diagnostic['type'] ?? '' )
			)
		);
		$quality['interaction_candidate_count']             = max(
			(int) ( $quality['interaction_candidate_count'] ?? 0 ),
			self::interaction_candidate_count( $report['diagnostics'] ?? array() )
		);
		$quality['choice_submission_form_count']            = self::choice_submission_form_count( $report['diagnostics'] ?? array() );
		// Reviewed exception: raw-HTML companions are reported, not gated, until structured editors ship.
		$reasons = array();
		if ( $quality['choice_submission_form_count'] > 0 ) {
			$reasons[] = 'form_submission_setup_required';
		}
		if ( $quality['unsupported_fallback_count'] > 0 ) {
			$reasons[] = 'unsupported_html_fallback';
		}
		if ( $quality['content_loss_count'] > 0 ) {
			$reasons[] = 'content_loss_abort';
		}
		if ( $quality['empty_conversion_count'] > 0 ) {
			$reasons[] = 'empty_conversion';
		}
		if ( $quality['core_html_block_count'] > 0 ) {
			$reasons[] = 'core_html_block';
		}
		if ( $quality['freeform_block_count'] > 0 ) {
			$reasons[] = 'freeform_block';
		}
		if ( $quality['invalid_block_count'] > 0 ) {
			$reasons[] = 'invalid_block';
		}
		if ( $quality['unsafe_svg_count'] > 0 ) {
			$reasons[] = 'unsafe_inline_svg';
		}
		if ( ( $quality['image_missing_source_count'] ?? 0 ) > 0 ) {
			$reasons[] = 'image_missing_source';
		}
		if ( $quality['svg_materialization_failure_count'] > 0 ) {
			$reasons[] = 'svg_materialization_failure';
		}
		if ( $quality['svg_sprite_reference_failure_count'] > 0 ) {
			$reasons[] = 'svg_sprite_reference_failure';
		}
		$reasons = array_merge( $reasons, self::provider_failure_reasons( $report, $quality, $args ) );
		// Generated companions are import-owned, not registered entity providers.
		if ( ( $quality['companion_plugin_dependency_failures'] ?? 0 ) > 0 ) {
			$reasons[] = 'companion_plugin_missing';
		}
		if ( ( $quality['runtime_dependency_parity_issue_count'] ?? 0 ) > 0 ) {
			$reasons[] = 'runtime_dependency_parity';
		}
		if ( ( $quality['semantic_parity_failure_count'] ?? 0 ) > 0 ) {
			$reasons[] = 'semantic_parity_failure';
		}
		if ( $quality['unsafe_layout_constraint_count'] > 0 ) {
			$reasons[] = Static_Site_Importer_Report_Diagnostics::UNSAFE_LAYOUT_CONSTRAINT_TYPE;
		}
		if ( ( $quality['omitted_file_count'] ?? 0 ) > 0 ) {
			$reasons[] = 'dropped_artifact_files';
		}
		// A source page Blocks Engine never compiled is absent from the import:
		// its route 404s. That is content loss, so it fails the gate unless the
		// caller explicitly accepts a partial site (allow_omitted_pages).
		if ( $quality['omitted_page_count'] > 0 && empty( $args['allow_omitted_pages'] ) ) {
			$reasons[] = self::OMITTED_PAGE_FAILURE_REASON;
		}
		if ( $quality['overlapping_provider_binding_count'] > 0 ) {
			$reasons[] = Static_Site_Importer_Diagnostic_Loss_Classes::OVERLAPPING_PROVIDER_BINDING;
		}
		if ( ( $quality['visual_parity_failure_count'] ?? 0 ) > 0 ) {
			$reasons[] = Static_Site_Importer_Visual_Parity_Oracle::FAILURE_REASON;
		}
		// Theme hygiene: gated counters fail above zero; unmeasured (null) ones pass.
		$reasons = array_merge( $reasons, Static_Site_Importer_Theme_Hygiene::failure_reasons( $quality ) );

		$quality['pass']            = empty( $reasons );
		$quality['failure_reasons'] = $reasons;
		$quality['quality_errors']  = self::error_reasons( $reasons );
		$quality['fail_import']     = false;

		$quality['diagnostic_refs'] = self::quality_diagnostic_refs( $report['diagnostics'] ?? array(), $fallbacks );
		$report['quality']          = $quality;
		self::normalize_source_document_diagnostic_refs( $report );
		$artifact_diagnostics = Static_Site_Importer_Artifact_Diagnostics_Adapter::build_for_import_report( $report );
		// The report's top-level diagnostics list is canonical. When the artifact
		// envelope would persist a byte-identical copy, reference it instead.
		if ( isset( $artifact_diagnostics['diagnostics'] ) && array_values( (array) ( $report['diagnostics'] ?? array() ) ) === $artifact_diagnostics['diagnostics'] ) {
			unset( $artifact_diagnostics['diagnostics'] );
			$artifact_diagnostics['diagnostics_ref'] = 'diagnostics';
		}
		$report['artifact_diagnostics'] = $artifact_diagnostics;

		return $quality;
	}

	/**
	 * Keep the error-severity subset of the reason list in gate order.
	 *
	 * @param array<mixed> $reasons Quality gate reason codes.
	 * @return list<string>
	 */
	public static function error_reasons( array $reasons ): array {
		return array_values(
			array_filter(
				$reasons,
				static fn( $reason ): bool => is_string( $reason ) && 'error' === ( self::REASON_SEVERITIES[ $reason ] ?? 'warning' )
			)
		);
	}

	/**
	 * Report unavailable providers for declared import intent, not every inactive plugin.
	 *
	 * @param Static_Site_Importer_Import_Report $report  Import report with its materialization receipt.
	 * @param array<string,mixed>                $quality Normalized quality counts, including legacy counters.
	 * @param array<string,mixed>                $args    Import arguments, including dependency waivers.
	 * @return list<string>
	 */
	private static function provider_failure_reasons( Static_Site_Importer_Import_Report $report, array $quality, array $args ): array {
		$receipt             = $report['materialization_receipt'] ?? array();
		$dependencies        = $receipt['runtime_lifecycle']['dependencies'] ?? array();
		$dependency_receipts = $receipt['completed']['runtime_declarations']['dependencies'] ?? array();
		$adapters            = Static_Site_Importer_Entity_Materializer_Registry::adapters();
		$missing             = array();
		// Preserve counters from reports that predate provider lifecycle receipts.
		foreach ( $adapters as $adapter ) {
			$counter  = $adapter['missing_quality_count'] ?? '';
			$provider = $adapter['provider'] ?? '';
			if ( '' !== $provider && '' !== $counter && ( $quality[ $counter ] ?? 0 ) > 0 ) {
				$missing[ $provider . '_missing' ] = true;
			}
		}
		// A page-ready checkpoint has not attempted provider hydration yet.
		if ( ! empty( $args['page_ready_checkpoint'] ) ) {
			return array_keys( $missing );
		}
		foreach ( $dependencies as $id => $dependency ) {
			$adapter  = $adapters[ $dependency['adapter']['id'] ?? '' ] ?? array();
			$provider = $adapter['provider'] ?? '';
			$waiver   = $adapter['waiver_arg'] ?? '';
			if ( '' === $provider || ( '' !== $waiver && ! empty( $args[ $waiver ] ) ) || 'waived' === ( $dependency_receipts[ $id ]['status'] ?? '' ) ) {
				continue;
			}
			if ( ! Static_Site_Importer_Dependency_Manager::dependencies_available( $adapter ) ) {
				$missing[ $provider . '_missing' ] = true;
			}
		}
		return array_keys( $missing );
	}

	/**
	 * Return the canonical quality shape consumed by report finalization.
	 *
	 * @return array<string,mixed>
	 */
	public static function quality_defaults(): array {
		return array(
			'pass'                                    => true,
			'fallback_count'                          => 0,
			'unsupported_fallback_count'              => 0,
			'accepted_preserved_runtime_island_count' => 0,
			'content_loss_count'                      => 0,
			'empty_conversion_count'                  => 0,
			'core_html_block_count'                   => 0,
			'raw_html_companion_block_count'          => 0,
			'freeform_block_count'                    => 0,
			'invalid_block_count'                     => 0,
			'invalid_block_document_count'            => 0,
			'unsafe_svg_count'                        => 0,
			'image_missing_source_count'              => 0,
			'svg_materialization_failure_count'       => 0,
			'svg_sprite_reference_failure_count'      => 0,
			'commerce_dependency_failures'            => 0,
			'companion_plugin_dependency_failures'    => 0,
			'interaction_candidate_count'             => 0,
			'choice_submission_form_count'            => 0,
			'runtime_dependency_parity_issue_count'   => 0,
			'semantic_parity_failure_count'           => 0,
			'unsafe_layout_constraint_count'          => 0,
			'omitted_file_count'                      => 0,
			'omitted_page_count'                      => 0,
			'overlapping_provider_binding_count'      => 0,
			'visual_parity_failure_count'             => 0,
			'failure_reasons'                         => array(),
			'quality_errors'                          => array(),
		) + Static_Site_Importer_Theme_Hygiene::defaults();
	}

	/**
	 * Normalize partial report quality and retain unresolved compiler fallbacks.
	 *
	 * Website-artifact composition supplies the compiler's nested metrics rather
	 * than the complete conversion-report quality shape. Preserve every supplied
	 * report value while making the quality gate consume its authoritative fallback
	 * count until a materialization receipt explicitly resolves it, and its count
	 * of pages whose compiled text the plan no longer carries.
	 *
	 * @param Static_Site_Importer_Import_Report $report Import report.
	 * @return void
	 */
	public static function normalize_quality_report( Static_Site_Importer_Import_Report $report ): void {
		$supplied = isset( $report['quality'] ) && is_array( $report['quality'] ) ? $report['quality'] : array();
		$metrics  = isset( $supplied['metrics'] ) && is_array( $supplied['metrics'] ) ? $supplied['metrics'] : array();
		$quality  = array_merge( self::quality_defaults(), $metrics, $supplied );

		$plan_quality = isset( $report['blocks_engine']['plan_summary']['quality'] ) && is_array( $report['blocks_engine']['plan_summary']['quality'] )
			? $report['blocks_engine']['plan_summary']['quality']
			: array();
		$plan_metrics = isset( $plan_quality['metrics'] ) && is_array( $plan_quality['metrics'] ) ? $plan_quality['metrics'] : $plan_quality;
		foreach ( array( 'fallback_count', 'content_loss_count' ) as $key ) {
			if ( isset( $plan_metrics[ $key ] ) && is_numeric( $plan_metrics[ $key ] ) ) {
				$quality[ $key ] = max( (int) $quality[ $key ], (int) $plan_metrics[ $key ] );
			}
		}

		$report['quality'] = $quality;
	}

	/**
	 * Count normalized diagnostics that report artifact files the compiler omitted.
	 *
	 * Rewritten rows count one file each, except the compiler's aggregate
	 * rejection row, which carries the dropped count per code.
	 *
	 * @param array<int,mixed> $diagnostics Normalized diagnostics.
	 * @return int
	 */
	private static function omitted_file_count( array $diagnostics ): int {
		$omitted = array_filter(
			$diagnostics,
			static fn( $diagnostic ): bool => is_array( $diagnostic ) && in_array( $diagnostic['type'] ?? '', array( Static_Site_Importer_Diagnostic_Loss_Classes::OMITTED_ARTIFACT_FILES_TYPE, Static_Site_Importer_Diagnostic_Loss_Classes::OMITTED_ARTIFACT_FILE_TYPE ), true )
		);

		return max( count( $omitted ), Static_Site_Importer_Diagnostic_Loss_Classes::omitted_artifact_file_count( $omitted ) );
	}

	/**
	 * Count omitted interaction members from importer-owned diagnostics.
	 *
	 * `interaction_candidate_count` is residual loss, not capture volume: members
	 * the imported representation dropped. Path-level rows carry that omitted
	 * count as `recorded_state_count`. Rows without the field count as one
	 * member so a later producer does not disappear. Capture-side `no-dialog` /
	 * `click-failed` and importer-side unmaterialized captured members both
	 * contribute; `quality_pass` does not fail on this count.
	 *
	 * @param array<int,mixed> $diagnostics Normalized diagnostics.
	 * @return int
	 */
	private static function interaction_candidate_count( array $diagnostics ): int {
		$sum = 0;
		foreach ( $diagnostics as $diagnostic ) {
			if ( ! is_array( $diagnostic ) || Static_Site_Importer_Report_Diagnostics::INTERACTION_CANDIDATE_TYPE !== ( $diagnostic['type'] ?? '' ) ) {
				continue;
			}
			$recorded = $diagnostic['recorded_state_count'] ?? $diagnostic['context']['recorded_state_count'] ?? null;
			if ( is_numeric( $recorded ) ) {
				$sum += max( 0, (int) $recorded );
				continue;
			}
			++$sum;
		}

		return $sum;
	}

	/**
	 * Split compiler fallbacks into fail-closed unsupported loss and explicitly
	 * accepted, bounded runtime preservation. A count without matching evidence
	 * remains unsupported so producers cannot weaken the admission gate by label.
	 *
	 * @param array<int,mixed> $fallbacks Site plan quality fallback rows.
	 * @param int              $fallback_count Compiler fallback count.
	 * @return array{accepted:int,unsupported:int}
	 */
	public static function fallback_admission_counts( array $fallbacks, int $fallback_count ): array {
		$accepted = 0;
		foreach ( $fallbacks as $diagnostic ) {
			if ( is_array( $diagnostic ) && self::is_accepted_preserved_runtime_island( $diagnostic ) ) {
				++$accepted;
			}
		}

		$accepted = min( max( 0, $fallback_count ), $accepted );
		return array(
			'accepted'    => $accepted,
			'unsupported' => max( 0, $fallback_count - $accepted ),
		);
	}

	/**
	 * Count imported forms of bounded choices whose submit control needs a handler
	 * the source site owned, such as a poll. They stay editable but save no answers.
	 *
	 * @param array<int,mixed> $diagnostics Normalized diagnostics.
	 */
	private static function choice_submission_form_count( array $diagnostics ): int {
		$preserved = array();
		$blocked   = array();
		foreach ( $diagnostics as $diagnostic ) {
			if ( ! is_array( $diagnostic ) || 'choice_submission' !== ( $diagnostic['form_intent'] ?? '' ) ) {
				continue;
			}
			$source   = $diagnostic['source_path'] ?? '';
			$selector = $diagnostic['selector'] ?? '';
			if ( ! is_string( $source ) || '' === $source || ! is_string( $selector ) || '' === $selector ) {
				continue;
			}
			$identity = wp_json_encode( array( $source, $selector ) );
			if ( 'html_form_fallback' === ( $diagnostic['code'] ?? '' ) ) {
				$blocked[ $identity ] = true;
			} elseif ( 'preserved_runtime_island' === ( $diagnostic['code'] ?? '' ) && 'form' === ( $diagnostic['kind'] ?? '' ) ) {
				$preserved[ $identity ] = true;
			}
		}
		return count( array_diff_key( $preserved, $blocked ) );
	}

	/**
	 * Require a complete generic runtime-preservation contract before admitting a
	 * fallback. Raw HTML and unsafe or unbounded payloads always remain gated.
	 *
	 * @param array<string,mixed> $diagnostic Normalized diagnostic.
	 */
	public static function is_accepted_preserved_runtime_island( array $diagnostic ): bool {
		if ( 'choice_submission' === ( $diagnostic['form_intent'] ?? '' ) ) {
			return false;
		}
		if ( 'unsupported_html_fallback' !== ( $diagnostic['type'] ?? '' ) ) {
			return false;
		}
		$loss_class = Static_Site_Importer_Diagnostic_Loss_Classes::canonicalize( (string) ( $diagnostic['loss_class'] ?? '' ) );
		if ( Static_Site_Importer_Diagnostic_Loss_Classes::PRESERVED_RUNTIME_ISLAND !== $loss_class || ! in_array( $diagnostic['acceptability'] ?? '', array( 'acceptable_conversion', 'acceptable_preservation' ), true ) ) {
			return false;
		}
		if ( ! in_array( $diagnostic['preservation_strategy'] ?? '', array( 'sanitized_embed_markup', 'fallback_metadata_with_readable_blocks' ), true ) || '' === trim( (string) ( $diagnostic['runtime_requirement'] ?? '' ) ) || '' === trim( (string) ( $diagnostic['materialization_path'] ?? '' ) ) ) {
			return false;
		}
		if ( '' === trim( (string) ( $diagnostic['id'] ?? '' ) ) || '' === trim( (string) ( $diagnostic['source_path'] ?? '' ) ) || '' === trim( (string) ( $diagnostic['selector'] ?? '' ) ) || '' === trim( (string) ( $diagnostic['reason_code'] ?? '' ) ) ) {
			return false;
		}

		$payload = (string) ( $diagnostic['source_html_preview'] ?? $diagnostic['html_excerpt'] ?? '' );
		if ( '' === trim( $payload ) || strlen( $payload ) > 8192 ) {
			return false;
		}

		return 1 !== preg_match( '/<\s*(?:script|style)\b|\bon[a-z]+\s*=|(?:javascript|data)\s*:|\bsrcdoc\s*=|<!--\s*wp:(?:html|freeform)\b/i', $payload )
			&& ! in_array( $diagnostic['block_name'] ?? '', array( 'core/html', 'core/freeform' ), true );
	}

	/** Identify form fallbacks to reconcile, independently of provider eligibility. */
	public static function is_form_fallback_diagnostic( array $diagnostic ): bool {
		if ( self::is_commerce_controls_fallback_diagnostic( $diagnostic ) && 'commerce_add_to_cart_form' === ( $diagnostic['binding']['role'] ?? '' ) ) {
			return true;
		}
		foreach ( array( 'diagnostic_code', 'code', 'reason_code' ) as $key ) {
			if ( 'html_form_fallback' === (string) ( $diagnostic[ $key ] ?? '' ) ) {
				return 'form' === Static_Site_Importer_Form_Fallback_Contract::route( $diagnostic ) || in_array( Static_Site_Importer_Form_Fallback_Contract::intent( $diagnostic ), array( 'unknown', 'commerce_add_to_cart' ), true );
			}
		}

		return false;
	}

	/** Identify the canonical product-grid fallback across raw and normalized diagnostics. */
	public static function is_product_grid_fallback_diagnostic( array $diagnostic ): bool {
		foreach ( array( 'diagnostic_code', 'code', 'reason_code' ) as $key ) {
			if ( 'html_product_grid_fallback' === (string) ( $diagnostic[ $key ] ?? '' ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The replaced-region kind of a script-owned commerce view finding (cart,
	 * checkout) that a shop provider's own block replaces whole, or '' for any
	 * other finding. The kinds match
	 * Static_Site_Importer_Commerce_Region_Identity::fallback_region().
	 */
	public static function commerce_view_fallback_region( array $diagnostic ): string {
		$regions = array(
			'html_cart_view_fallback'     => 'cart-view',
			'html_checkout_view_fallback' => 'checkout-view',
		);
		foreach ( array( 'diagnostic_code', 'code', 'reason_code' ) as $key ) {
			$region = $regions[ (string) ( $diagnostic[ $key ] ?? '' ) ] ?? '';
			if ( '' !== $region ) {
				return $region;
			}
		}

		return '';
	}

	/**
	 * Whether a runtime-routed form (a listing's sort form) is claimed by name
	 * in a completed product listing receipt. Such a form never takes a form
	 * provider decision; it resolves only through that listing's own proof.
	 *
	 * @param array<string,mixed>      $diagnostic           Fallback diagnostic.
	 * @param array<string,mixed|bool> $receipts_by_fallback Receipts by replaced fallback identity.
	 */
	private static function is_listing_owned_form( array $diagnostic, array $receipts_by_fallback ): bool {
		$receipt = $receipts_by_fallback[ Static_Site_Importer_Form_Fallback_Contract::reconciliation_identity( $diagnostic ) ] ?? null;
		return 'runtime' === Static_Site_Importer_Form_Fallback_Contract::route( $diagnostic )
			&& in_array( 'html_form_fallback', array( $diagnostic['diagnostic_code'] ?? '', $diagnostic['code'] ?? '', $diagnostic['reason_code'] ?? '' ), true )
			&& is_array( $receipt ) && ! empty( $receipt['absorbed_by_surface'] ) && 'commerce_listing' === ( $receipt['role'] ?? '' );
	}

	/** Identify a commerce add-to-cart/quantity controls fallback finding. */
	public static function is_commerce_controls_fallback_diagnostic( array $diagnostic ): bool {
		foreach ( array( 'diagnostic_code', 'code', 'reason_code' ) as $key ) {
			if ( 'html_commerce_controls_fallback' === (string) ( $diagnostic[ $key ] ?? '' ) || ( 'html_form_fallback' === (string) ( $diagnostic[ $key ] ?? '' ) && 'commerce' === Static_Site_Importer_Form_Fallback_Contract::route( $diagnostic ) ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Derive a product-grid fallback's deterministic identity/hash pair from the
	 * canonical source page plus the grid's own source selector — the same
	 * evidence the grid declaration, `entity_lifecycle.product_grids[]` and a
	 * completed `commerce_product_grid` binding receipt carry (see
	 * `Static_Site_Importer_Commerce_Region_Identity::page_region_fallback_identity()`).
	 * Since Automattic/blocks-engine#3088 a grid finding carries no
	 * `readable_blocks`, so the preserved region is not derivable from the
	 * finding; the page-scoped selector is the matching evidence instead. A
	 * finding with neither a source page nor a selector has no identity and can
	 * never claim a resolution proof, but it still reports as an unresolved
	 * resolution row like every other fallback.
	 *
	 * @param array<string,mixed> $diagnostic Product-grid fallback diagnostic.
	 * @return array{0:string,1:string} [identity, fallback_hash], both '' when undeliverable.
	 */
	private static function page_region_fallback_identity( array $diagnostic ): array {
		$region = self::commerce_view_fallback_region( $diagnostic );
		return Static_Site_Importer_Commerce_Region_Identity::page_region_fallback_identity(
			'' === $region ? 'product-grid' : $region,
			Static_Site_Importer_Diagnostic_Normalizer::first_scalar( $diagnostic, array( 'source_path', 'source' ) ),
			Static_Site_Importer_Diagnostic_Normalizer::first_scalar( $diagnostic, array( 'selector', 'container_selector' ) )
		);
	}

	/**
	 * Resolve script fallback diagnostics after the generated companion plugin is active.
	 *
	 * @param Static_Site_Importer_Import_Report            $report          Import report.
	 * @param array<int,array<string,mixed>> $runtime_scripts Materialized companion scripts.
	 * @param string                         $slug             Companion plugin slug.
	 * @return void
	 */
	public static function mark_companion_script_fallbacks_materialized( Static_Site_Importer_Import_Report $report, array $runtime_scripts, string $slug, string $owner = 'companion_plugin' ): void {
		$selectors = array();
		foreach ( $runtime_scripts as $script ) {
			$selector = Static_Site_Importer_Diagnostic_Normalizer::first_scalar( $script, array( 'selector' ) );
			if ( '' !== $selector ) {
				$selectors[ $selector ] = true;
			}
		}
		if ( empty( $selectors ) || empty( $report['diagnostics'] ) || ! is_array( $report['diagnostics'] ) ) {
			return;
		}

		$resolved    = array();
		$diagnostics = $report->diagnostics();
		foreach ( $diagnostics as &$diagnostic ) {
			if ( ! is_array( $diagnostic ) || ! self::is_script_runtime_fallback_diagnostic( $diagnostic ) ) {
				continue;
			}
			$selector = Static_Site_Importer_Diagnostic_Normalizer::first_scalar( $diagnostic, array( 'selector' ) );
			if ( '' === $selector || ! isset( $selectors[ $selector ] ) ) {
				continue;
			}

			$diagnostic['original_code']                 = Static_Site_Importer_Diagnostic_Normalizer::first_scalar( $diagnostic, array( 'code', 'diagnostic_code', 'kind', 'type' ) );
			$diagnostic['code']                          = 'runtime_script_materialized';
			$diagnostic['diagnostic_code']               = 'runtime_script_materialized';
			$diagnostic['kind']                          = 'runtime_script_materialized';
			$diagnostic['type']                          = 'runtime_script_materialized';
			$diagnostic['severity']                      = 'info';
			$diagnostic['loss_class']                    = Static_Site_Importer_Diagnostic_Loss_Classes::NATIVE_CONVERSION;
			$diagnostic['diagnostic_class']              = Static_Site_Importer_Diagnostic_Loss_Classes::NATIVE_CONVERSION;
			$diagnostic['repair_bucket']                 = Static_Site_Importer_Diagnostic_Loss_Classes::NATIVE_CONVERSION;
			$diagnostic['runtime_carried']               = true;
			$diagnostic['materialized_runtime_provider'] = $owner;
			$diagnostic[ 'generated_theme' === $owner ? 'theme' : 'companion_plugin' ] = $slug;
			$diagnostic['message'] = 'generated_theme' === $owner ? sprintf( 'Runtime script is materialized by generated theme %s.', $slug ) : sprintf( 'Runtime script is materialized by active companion plugin %s.', $slug );
			$resolved[ $selector ] = true;
		}
		unset( $diagnostic );
		$report->set_diagnostics( $diagnostics );

		if ( ! empty( $resolved ) ) {
			$quality                   = $report->quality();
			$quality['fallback_count'] = max( 0, (int) ( $quality['fallback_count'] ?? 0 ) - count( $resolved ) );
			$report->set_quality( $quality );
		}
	}

	/** Identify diagnostics that represent a source script awaiting runtime carriage. */
	public static function is_script_runtime_fallback_diagnostic( array $diagnostic ): bool {
		$code   = Static_Site_Importer_Diagnostic_Normalizer::first_scalar( $diagnostic, array( 'code', 'diagnostic_code', 'kind', 'type', 'reason' ) );
		$tag    = strtolower( Static_Site_Importer_Diagnostic_Normalizer::first_scalar( $diagnostic, array( 'tag' ) ) );
		$reason = strtolower( $code );
		return 'script' === $tag || str_contains( $reason, 'script' ) || str_contains( $reason, 'runtime' );
	}

	/**
	 * Reconcile late-added fallback rows against active companion dependencies.
	 *
	 * @param Static_Site_Importer_Import_Report $report Import report.
	 * @return void
	 */
	public static function mark_active_companion_script_fallbacks_materialized( Static_Site_Importer_Import_Report $report ): void {
		$dependencies = $report['companion_plugins']['dependencies'] ?? array();
		if ( ! is_array( $dependencies ) ) {
			return;
		}

		foreach ( $dependencies as $slug => $dependency ) {
			if ( ! is_array( $dependency ) || empty( $dependency['active'] ) ) {
				continue;
			}
			$runtime_scripts = isset( $dependency['runtime_scripts'] ) && is_array( $dependency['runtime_scripts'] ) ? $dependency['runtime_scripts'] : array();
			self::mark_companion_script_fallbacks_materialized( $report, $runtime_scripts, (string) $slug );
		}
	}

	/**
	 * Expand exact replacement identities from shared documents and absorbed
	 * source variants. Each receives its own receipt backed by the canonical
	 * surface's binding and persistence proof.
	 *
	 * @param array<int,mixed> $receipts Quality resolution receipts.
	 * @return array<int,mixed>
	 */
	private static function with_surface_absorbed_receipts( array $receipts ): array {
		$expanded = array();
		foreach ( $receipts as $receipt ) {
			$expanded[] = $receipt;
			if ( ! is_array( $receipt ) ) {
				continue;
			}
			foreach ( is_array( $receipt['replaced_fallback_identities'] ?? null ) ? $receipt['replaced_fallback_identities'] : array() as $replaced ) {
				if ( is_string( $replaced ) && ( $receipt['fallback_reconciliation_identity'] ?? null ) !== $replaced ) {
					$expanded[] = array(
						'fallback_reconciliation_identity' => $replaced,
						'absorbed_by_surface'              => true,
					) + $receipt;
				}
			}
		}
		return $expanded;
	}

	/**
	 * The file or shared document a binding receipt persisted into: its template
	 * or part file, or the synced pattern its source path names. Empty for a page.
	 *
	 * @param array<string,mixed>  $receipt       Binding receipt.
	 * @param array<string,string> $shared_hashes Persisted shared document hashes by key.
	 */
	private static function shared_document( array $receipt, array $shared_hashes ): string {
		$part = (string) ( $receipt['template_part'] ?? '' );
		if ( '' !== $part ) {
			return $part;
		}
		$source = (string) ( $receipt['source_path'] ?? '' );
		return isset( $shared_hashes[ $source ] ) ? $source : '';
	}

	/**
	 * Hash of the content a binding receipt's replacement was persisted in.
	 *
	 * @param array<string,mixed>                $receipt       Binding receipt.
	 * @param string                             $source_path   Source page of the fallback.
	 * @param Static_Site_Importer_Import_Report $report Import report.
	 * @param array<string,string>               $shared_hashes Persisted shared document hashes by key.
	 */
	private static function persisted_hash( array $receipt, string $source_path, Static_Site_Importer_Import_Report $report, array $shared_hashes ): string {
		$shared = self::shared_document( $receipt, $shared_hashes );
		if ( '' !== $shared ) {
			return $shared_hashes[ $shared ] ?? '';
		}
		$owner        = ! empty( $receipt['absorbed_by_surface'] ) ? (string) ( $receipt['source_path'] ?? '' ) : $source_path;
		$page_receipt = $report['materialization_receipt']['completed']['materialized_pages'][ $owner ] ?? array();
		return is_array( $page_receipt ) && is_string( $page_receipt['content_hash'] ?? null ) ? $page_receipt['content_hash'] : '';
	}

	/**
	 * Whether a completed receipt proves the provider replaced this exact source
	 * fallback. The replacement must be persisted where the binding put it: the
	 * canonical page's post content, the written template/part file, or the synced
	 * pattern post. Absorbed fallbacks match exact identities declared by the
	 * producer for shared documents or reconciled against source variants.
	 *
	 * @param array<string,mixed>  $receipt       Candidate receipt.
	 * @param array<string,string> $shared_hashes Persisted shared document hashes by key.
	 */
	private static function receipt_resolves_fallback( array $receipt, string $identity, string $fallback_hash, string $source_path, Static_Site_Importer_Import_Report $report, array $shared_hashes ): bool {
		$persisted_hash = self::persisted_hash( $receipt, $source_path, $report, $shared_hashes );
		return 'static-site-importer/quality-resolution-receipt/v1' === ( $receipt['schema'] ?? null )
			&& 'completed' === ( $receipt['status'] ?? null )
			&& ( $receipt['fallback_reconciliation_identity'] ?? null ) === $identity
			&& ( ! empty( $receipt['absorbed_by_surface'] ) || ( $receipt['fallback_hash'] ?? null ) === $fallback_hash )
			&& 1 === preg_match( '/^[a-f0-9]{64}$/', (string) ( $receipt['binding_reconciliation_identity'] ?? '' ) )
			&& 1 === preg_match( '/^[a-f0-9]{64}$/', (string) ( $receipt['materialized_block_hash'] ?? '' ) )
			&& ( $receipt['persisted_fragment_hash'] ?? null ) === ( $receipt['materialized_block_hash'] ?? null )
			&& 1 === preg_match( '/^[a-f0-9]{64}$/', (string) ( $receipt['materialized_content_hash'] ?? '' ) )
			&& '' !== trim( (string) ( $receipt['provider'] ?? '' ) )
			&& '' !== $persisted_hash
			&& ( $receipt['materialized_content_hash'] ?? null ) === $persisted_hash;
	}

	/**
	 * Whether a completed receipt proves the provider replaced this exact source
	 * product grid. Grids join on (source page, grid source selector): the one
	 * evidence both the finding and the binding receipt carry — a grid finding
	 * derives no preserved-region hash of its own (Automattic/blocks-engine#3088).
	 * The identity encodes that pair, and the same persistence proof forms need
	 * still applies: the replacement must be persisted where the binding put it.
	 *
	 * @param array<string,mixed>  $receipt       Candidate receipt.
	 * @param array<string,string> $shared_hashes Persisted shared document hashes by key.
	 */
	private static function receipt_resolves_product_grid( array $receipt, string $identity, string $source_path, Static_Site_Importer_Import_Report $report, array $shared_hashes ): bool {
		$persisted_hash = self::persisted_hash( $receipt, $source_path, $report, $shared_hashes );
		return 'static-site-importer/quality-resolution-receipt/v1' === ( $receipt['schema'] ?? null )
			&& 'completed' === ( $receipt['status'] ?? null )
			&& ( $receipt['fallback_reconciliation_identity'] ?? null ) === $identity
			&& '' !== trim( (string) ( $receipt['selector'] ?? '' ) )
			&& 1 === preg_match( '/^[a-f0-9]{64}$/', (string) ( $receipt['binding_reconciliation_identity'] ?? '' ) )
			&& 1 === preg_match( '/^[a-f0-9]{64}$/', (string) ( $receipt['materialized_block_hash'] ?? '' ) )
			&& ( $receipt['persisted_fragment_hash'] ?? null ) === ( $receipt['materialized_block_hash'] ?? null )
			&& 1 === preg_match( '/^[a-f0-9]{64}$/', (string) ( $receipt['materialized_content_hash'] ?? '' ) )
			&& '' !== trim( (string) ( $receipt['provider'] ?? '' ) )
			&& '' !== $persisted_hash
			&& ( $receipt['materialized_content_hash'] ?? null ) === $persisted_hash;
	}

	/**
	 * The import's native cart: the first completed shop-provider cart
	 * (`commerce_cart`) receipt whose replacement block is persisted where its
	 * binding wrote it, ordered by source page and selector. Empty when the
	 * import materialized no native cart.
	 *
	 * @param array<int,mixed>     $receipts      Quality resolution receipts.
	 * @param array<string,string> $shared_hashes Persisted shared document hashes by key.
	 * @return array<string,mixed>
	 */
	private static function native_cart_receipt( array $receipts, Static_Site_Importer_Import_Report $report, array $shared_hashes ): array {
		$carts = array();
		foreach ( $receipts as $receipt ) {
			if ( ! is_array( $receipt ) || 'commerce_cart' !== ( $receipt['role'] ?? null ) || ! empty( $receipt['absorbed_by_surface'] ) ) {
				continue;
			}
			$identity    = (string) ( $receipt['fallback_reconciliation_identity'] ?? '' );
			$source_path = (string) ( $receipt['source_path'] ?? '' );
			if ( '' !== $identity && self::receipt_resolves_product_grid( $receipt, $identity, $source_path, $report, $shared_hashes ) ) {
				$carts[ $source_path . "\n" . (string) ( $receipt['selector'] ?? '' ) ] = $receipt;
			}
		}
		ksort( $carts );
		return array() === $carts ? array() : reset( $carts );
	}

	/**
	 * Reconcile source form fallbacks against hash-bound provider receipts.
	 *
	 * The source finding remains in diagnostics for auditability. Only the final
	 * quality count excludes a form after a completed receipt proves that exact
	 * source fallback was replaced by the provider's persisted block markup.
	 * A provider decline does not resolve a form fallback. The fallback remains
	 * unresolved until a completed receipt proves provider replacement. Every
	 * unresolved row names a machine-readable `reason`, and a form finding's
	 * `fallback_resolution.gate_admission` records the gate verdict its report
	 * acceptability follows.
	 *
	 * @param Static_Site_Importer_Import_Report $report Import report.
	 * @return void
	 */
	public static function reconcile_provider_materialized_fallbacks( Static_Site_Importer_Import_Report $report, array $receipts = array() ): void {
		$quality                          = $report->quality();
		$source_total                     = max(
			(int) ( $quality['source_fallback_count'] ?? 0 ),
			(int) ( $quality['fallback_count'] ?? 0 )
		);
		$quality['source_fallback_count'] = $source_total;
		$report->set_quality( $quality );

		if ( empty( $receipts ) ) {
			$bindings = $report['materialization_receipt']['completed']['runtime_declarations']['entity_bindings'] ?? array();
			foreach ( $bindings as $binding ) {
				if ( ! is_array( $binding ) || 'completed' !== ( $binding['status'] ?? null ) || ! in_array( $binding['role'] ?? null, array( 'form', 'commerce_collection', 'commerce_product_grid', 'commerce_listing', 'commerce_cart', 'commerce_checkout', 'order_lookup', 'commerce_add_to_cart_form' ), true ) ) {
					continue;
				}
				if ( in_array( $binding['role'], array( 'commerce_product_grid', 'commerce_listing', 'commerce_cart', 'commerce_checkout' ), true ) || ( 'commerce_collection' === $binding['role'] && '' !== ( $binding['selector'] ?? '' ) ) ) {
					// A canonical grid receipt, the receipt of the store listing that
					// adopted the grid, or a cart or checkout receipt joins its finding
					// page-and-selector-scoped.
					list( $grid_identity, $grid_hash ) = Static_Site_Importer_Commerce_Region_Identity::page_region_fallback_identity( Static_Site_Importer_Commerce_Region_Identity::fallback_region( (string) $binding['role'] ), (string) ( $binding['source_path'] ?? '' ), (string) ( $binding['selector'] ?? '' ) );
					if ( '' === $grid_identity ) {
						continue;
					}
					$receipts[] = array(
						'schema'                           => 'static-site-importer/quality-resolution-receipt/v1',
						'status'                           => 'completed',
						'role'                             => $binding['role'],
						'fallback_reconciliation_identity' => $grid_identity,
						'source_path'                      => $binding['source_path'] ?? '',
						'selector'                         => $binding['selector'] ?? '',
						'fallback_hash'                    => $grid_hash,
						'binding_reconciliation_identity'  => $binding['reconciliation_identity'] ?? '',
						'materialized_block_hash'          => $binding['materialized_block_hash'] ?? '',
						'persisted_fragment_hash'          => $binding['persisted_fragment_hash'] ?? '',
						'materialized_content_hash'        => $binding['materialized_content_hash'] ?? '',
						'provider'                         => $binding['provider'] ?? '',
						'template_part'                    => $binding['template_part'] ?? '',
						'replaced_fallback_identities'     => $binding['replaced_fallback_identities'] ?? array(),
					);
					continue;
				}
				$receipts[] = array(
					'schema'                           => 'static-site-importer/quality-resolution-receipt/v1',
					'status'                           => 'completed',
					'role'                             => $binding['role'],
					'selector'                         => $binding['selector'] ?? '',
					'fallback_reconciliation_identity' => $binding['fallback_reconciliation_identity'] ?? '',
					'source_path'                      => $binding['source_path'] ?? '',
					'fallback_hash'                    => $binding['fallback_hash'] ?? '',
					'binding_reconciliation_identity'  => $binding['reconciliation_identity'] ?? '',
					'materialized_block_hash'          => $binding['materialized_block_hash'] ?? '',
					'persisted_fragment_hash'          => $binding['persisted_fragment_hash'] ?? '',
					'materialized_content_hash'        => $binding['materialized_content_hash'] ?? '',
					'provider'                         => $binding['provider'] ?? '',
					'template_part'                    => $binding['template_part'] ?? '',
					'replaced_fallback_identities'     => $binding['replaced_fallback_identities'] ?? array(),
				);
			}
		}
		$shared_hashes = array();
		foreach ( $report['materialization_receipt']['completed']['files'] ?? array() as $file ) {
			if ( is_array( $file ) && is_string( $file['target_path'] ?? null ) && is_string( $file['hash'] ?? null ) ) {
				$shared_hashes[ $file['target_path'] ] = $file['hash'];
			}
		}
		foreach ( $report['materialization_receipt']['completed']['synced_patterns'] ?? array() as $pattern ) {
			if ( is_array( $pattern ) && is_string( $pattern['source_path'] ?? null ) && is_string( $pattern['content_hash'] ?? null ) ) {
				$shared_hashes[ $pattern['source_path'] ] = $pattern['content_hash'];
			}
		}
		$receipts                = self::with_surface_absorbed_receipts( $receipts );
		$receipts_by_fallback    = array();
		$receipts_by_source_hash = array();
		foreach ( $receipts as $receipt ) {
			if ( ! is_array( $receipt ) || ! is_string( $receipt['fallback_reconciliation_identity'] ?? null ) ) {
				continue;
			}
			$identity = $receipt['fallback_reconciliation_identity'];
			if ( isset( $receipts_by_fallback[ $identity ] ) ) {
				// A source identity is consumed once. Ambiguous proof must leave it unresolved.
				$receipts_by_fallback[ $identity ] = false;
				continue;
			}
			$receipts_by_fallback[ $identity ] = $receipt;
			if ( ! empty( $receipt['absorbed_by_surface'] ) ) {
				continue;
			}

			$source_path   = Static_Site_Importer_Diagnostic_Normalizer::first_scalar( $receipt, array( 'source_path', 'source' ) );
			$fallback_hash = $receipt['fallback_hash'] ?? '';
			if ( '' === $source_path || ! is_string( $fallback_hash ) || 1 !== preg_match( '/^[a-f0-9]{64}$/', $fallback_hash ) ) {
				continue;
			}
			$source_hash_key = $source_path . "\n" . $fallback_hash;
			if ( isset( $receipts_by_source_hash[ $source_hash_key ] ) ) {
				$receipts_by_source_hash[ $source_hash_key ] = false;
				continue;
			}
			$receipts_by_source_hash[ $source_hash_key ] = $receipt;
		}
		$resolved        = 0;
		$resolutions     = array();
		$diagnostics     = $report->diagnostics();
		$decline_index   = self::form_decline_index( $diagnostics );
		$accepted_places = self::accepted_fallback_placements( is_array( $quality['fallbacks'] ?? null ) ? $quality['fallbacks'] : array() );
		foreach ( $diagnostics as $index => $diagnostic ) {
			$choice_submission = is_array( $diagnostic ) && 'choice_submission' === ( $diagnostic['form_intent'] ?? '' ) && 'form' === ( $diagnostic['kind'] ?? '' ) && 'preserved_runtime_island' === ( $diagnostic['code'] ?? '' );
			if ( is_array( $diagnostic ) && 'runtime' === Static_Site_Importer_Form_Fallback_Contract::route( $diagnostic ) && ( $choice_submission || in_array( 'html_form_fallback', array( $diagnostic['diagnostic_code'] ?? '', $diagnostic['code'] ?? '', $diagnostic['reason_code'] ?? '' ), true ) ) ) {
				// These handlers have no contact-form equivalent. Keep the source
				// and report the runtime requirement, not a form-provider decline.
				$diagnostic['recoverability']         = 'recoverable_with_runtime_mapping';
				$diagnostic['materialization_target'] = array();
				$diagnostic['actionability']          = 'map_form_runtime_or_preserve_handler';
				$diagnostic['suggested_repair_class'] = 'preserve_runtime_island';
				$diagnostic['materialization_hint']   = 'preserve_form_runtime_source_until_controls_can_be_mapped';
				if ( $choice_submission ) {
					$diagnostic['message'] = 'Form choices are editable, but a working submission handler must be configured before this import is ready.';
				}
				$diagnostics[ $index ] = $diagnostic;
			}
			if ( ! is_array( $diagnostic ) || ! ( self::is_form_fallback_diagnostic( $diagnostic ) || self::is_listing_owned_form( $diagnostic, $receipts_by_fallback ) ) ) {
				continue;
			}
			$fallback_hash = Static_Site_Importer_Form_Fallback_Contract::reconciliation_hash( $diagnostic );
			$source_path   = Static_Site_Importer_Diagnostic_Normalizer::first_scalar( $diagnostic, array( 'source_path', 'source' ) );
			$identity      = Static_Site_Importer_Form_Fallback_Contract::reconciliation_identity( $diagnostic );
			/*
			 * Unknown runtime forms remain accounted for, but contact-provider
			 * receipts cannot resolve them, even with an exact identity match.
			 * Formless commerce controls carry no form intent; product receipts own them.
			 */
			$unrouted_unknown  = ! self::is_commerce_controls_fallback_diagnostic( $diagnostic )
				&& 'unknown' === Static_Site_Importer_Form_Fallback_Contract::intent( $diagnostic )
				&& 'runtime' === Static_Site_Importer_Form_Fallback_Contract::route( $diagnostic );
			$candidate_receipt = $unrouted_unknown ? array() : ( $receipts_by_fallback[ $identity ] ?? array() );
			$receipt           = is_array( $candidate_receipt ) ? $candidate_receipt : array();
			if ( ! $unrouted_unknown && empty( $receipt ) && ! self::has_form_fallback_identity( $diagnostic ) ) {
				// Recover a missing producer identity only from one exact persisted form.
				$candidate_receipt = $receipts_by_source_hash[ $source_path . "\n" . $fallback_hash ] ?? array();
				if ( is_array( $candidate_receipt ) && 'commerce_add_to_cart_form' !== ( $candidate_receipt['role'] ?? '' ) ) {
					$producer_identity = $candidate_receipt['fallback_reconciliation_identity'] ?? '';
					if ( is_string( $producer_identity ) && 1 === preg_match( '/^[a-f0-9]{64}$/', $producer_identity ) ) {
						$diagnostic['source_fallback_identity'] = $producer_identity;
						$identity                               = $producer_identity;
						$receipt                                = $candidate_receipt;
					}
				}
			}
			// Identity/hash matching alone must not let a purchase receipt consume
			// an unrelated contact form with the same form metadata.
			if ( 'commerce_add_to_cart_form' === ( $receipt['role'] ?? '' ) && ! Static_Site_Importer_Form_Fallback_Contract::is_add_to_cart_fallback( $diagnostic ) && ( '' === ( $diagnostic['selector'] ?? '' ) || ( $receipt['selector'] ?? '' ) !== $diagnostic['selector'] ) ) {
				$receipt = array();
			}
			// A purchase replacement owns all fallback families at its exact
			// source placement, including unknown subscription forms. Rebind the
			// proof to this finding's real hash; persistence checks still apply.
			if ( empty( $receipt ) && ! empty( $diagnostic['selector'] ) ) {
				$placement_receipts = array_values( array_filter( $receipts, static fn( $candidate ): bool => is_array( $candidate ) && 'commerce_add_to_cart_form' === ( $candidate['role'] ?? '' ) && ( $candidate['source_path'] ?? '' ) === $source_path && ( $candidate['selector'] ?? '' ) === $diagnostic['selector'] ) );
				if ( 1 === count( $placement_receipts ) ) {
					$receipt                                     = $placement_receipts[0];
					$receipt['fallback_reconciliation_identity'] = $identity;
					$receipt['fallback_hash']                    = $fallback_hash;
				}
			}
			$resolved_by_provider = self::receipt_resolves_fallback( $receipt, $identity, $fallback_hash, $source_path, $report, $shared_hashes );
			$reason               = ! $resolved_by_provider && Static_Site_Importer_Form_Fallback_Contract::is_add_to_cart_fallback( $diagnostic ) ? ( empty( $receipt ) ? 'no_seeded_product_for_page' : 'provider_replacement_not_persisted' ) : '';
			$binding_reason       = $report['materialization_receipt']['completed']['runtime_declarations']['entities'][ $identity ]['product_form_binding_reason'] ?? '';
			if ( ! $resolved_by_provider && Static_Site_Importer_Form_Fallback_Contract::is_add_to_cart_fallback( $diagnostic ) && in_array( $binding_reason, array( 'ambiguous_page_product', 'anchor_not_in_page' ), true ) ) {
				$reason = $binding_reason;
			}
			$placement = $source_path . "\n" . (string) ( $diagnostic['selector'] ?? '' );
			$evidence  = array();
			if ( ! $resolved_by_provider && '' === $reason ) {
				list( $reason, $evidence ) = self::unresolved_form_reason( $placement, $receipt, $unrouted_unknown, $decline_index );
			}

			$diagnostic['fallback_reconciliation_identity'] = $identity;
			$diagnostic['fallback_hash']                    = $fallback_hash;
			$diagnostic['fallback_resolution']              = array(
				'source_state'   => 'detected',
				'state'          => $resolved_by_provider ? 'resolved_by_provider' : 'unresolved',
				'reason'         => $reason,
				'receipt'        => $receipt,
				// The gate verdict for this finding; report acceptability follows it.
				'gate_admission' => $resolved_by_provider ? 'resolved_by_provider' : ( isset( $accepted_places[ $placement ] ) ? 'accepted_preserved_runtime_island' : 'unsupported' ),
			);

			$resolution = array(
				'fallback_reconciliation_identity' => $identity,
				'fallback_hash'                    => $fallback_hash,
				'state'                            => $resolved_by_provider ? 'resolved_by_provider' : 'unresolved',
				'reason'                           => $reason,
				'receipt'                          => $receipt,
			);
			if ( array() !== $evidence ) {
				$diagnostic['fallback_resolution']['evidence'] = $evidence;
				$resolution['evidence']                        = $evidence;
			}
			if ( $resolved_by_provider && in_array( $receipt['role'] ?? '', array( 'form', 'order_lookup' ), true ) ) {
				// The row stays for audit; it now says what the import did. The block may
				// still need setup before visitors can use it, so it does not say it works.
				$diagnostic['severity']         = 'info';
				$diagnostic['loss_class']       = Static_Site_Importer_Diagnostic_Loss_Classes::NATIVE_CONVERSION;
				$diagnostic['diagnostic_class'] = Static_Site_Importer_Diagnostic_Loss_Classes::NATIVE_CONVERSION;
				$diagnostic['repair_bucket']    = Static_Site_Importer_Diagnostic_Loss_Classes::NATIVE_CONVERSION;
				$diagnostic['message']          = 'The provider replaced the source form with a WordPress block.';
			}
			$diagnostics[ $index ] = $diagnostic;
			if ( $resolved_by_provider ) {
				++$resolved;
			}
			$resolutions[] = $resolution;
		}

		$report->set_diagnostics( $diagnostics );

		// Product-grid fallbacks reconcile against the same completed-receipt
		// contract as forms above, joined on the canonical source page plus the
		// grid's own source selector — the evidence the grid declaration, the
		// `entity_lifecycle.product_grids[]` row and a completed
		// `commerce_product_grid` binding receipt all carry. Since
		// Automattic/blocks-engine#3088 a grid finding carries no
		// `readable_blocks`, so the finding derives no preserved-region hash; the
		// selector-scoped identity is the whole match. Every finding — resolved
		// or unresolved — reports a resolution row, exactly like forms.
		$resolved_grid_receipts = array();
		$region_findings        = array();
		foreach ( $report['diagnostics'] ?? array() as $index => $diagnostic ) {
			if ( ! is_array( $diagnostic ) || ! ( self::is_product_grid_fallback_diagnostic( $diagnostic ) || '' !== self::commerce_view_fallback_region( $diagnostic ) ) ) {
				continue;
			}
			list( $identity, $fallback_hash ) = self::page_region_fallback_identity( $diagnostic );
			$source_path                      = Static_Site_Importer_Diagnostic_Normalizer::first_scalar( $diagnostic, array( 'source_path', 'source' ) );
			$candidate_receipt                = '' === $identity ? array() : ( $receipts_by_fallback[ $identity ] ?? array() );
			$receipt                          = is_array( $candidate_receipt ) ? $candidate_receipt : array();
			$resolved_by_provider             = '' !== $identity && self::receipt_resolves_product_grid( $receipt, $identity, $source_path, $report, $shared_hashes );
			$region_findings[ $index ]        = array( $diagnostic, $identity, $fallback_hash, $source_path, $receipt, $resolved_by_provider );
			if ( $resolved_by_provider ) {
				$resolved_grid_receipts[ $source_path ][ (string) ( $receipt['selector'] ?? '' ) ] = $receipt;
			}
		}
		$native_cart    = self::native_cart_receipt( $receipts, $report, $shared_hashes );
		$resolved_views = array();
		foreach ( $region_findings as $index => list( $diagnostic, $identity, $fallback_hash, $source_path, $receipt, $resolved_by_provider ) ) {
			// A cart or checkout view inside a product card is replaced with the
			// whole region of a resolved grid around it (the registry drops its
			// own binding, see with_collection_subsumed_bindings()), so that
			// grid's receipt proves it.
			$view_selector = $resolved_by_provider || self::is_product_grid_fallback_diagnostic( $diagnostic ) ? '' : Static_Site_Importer_Diagnostic_Normalizer::first_scalar( $diagnostic, array( 'selector', 'container_selector' ) );
			foreach ( '' === $view_selector ? array() : ( $resolved_grid_receipts[ $source_path ] ?? array() ) as $grid_selector => $grid_receipt ) {
				if ( ! $resolved_by_provider && '' !== $grid_selector && str_starts_with( $view_selector, $grid_selector . ' > ' ) && ! in_array( $grid_receipt['role'] ?? '', array( 'commerce_cart', 'commerce_checkout' ), true ) ) {
					$receipt              = $grid_receipt;
					$resolved_by_provider = true;
				}
			}
			// Any other source cart view with no receipt of its own (a bag drawer
			// or cart dialog) imitates the shopping cart client-side. Once the
			// import persisted a native cart, that cart is the one the markup
			// stood in for, so the finding is subsumed by it and its row names
			// it. With no native cart it stays unresolved; a cart view whose own
			// replacement was not persisted keeps that reason. Checkout views
			// are not subsumed by a cart.
			$subsumed_by = array();
			if ( ! $resolved_by_provider && array() === $receipt && array() !== $native_cart && 'cart-view' === self::commerce_view_fallback_region( $diagnostic ) ) {
				$receipt              = $native_cart;
				$resolved_by_provider = true;
				$subsumed_by          = array(
					'kind'                            => 'native_cart',
					'role'                            => 'commerce_cart',
					'provider'                        => (string) ( $native_cart['provider'] ?? '' ),
					'source_path'                     => (string) ( $native_cart['source_path'] ?? '' ),
					'selector'                        => (string) ( $native_cart['selector'] ?? '' ),
					'binding_reconciliation_identity' => (string) ( $native_cart['binding_reconciliation_identity'] ?? '' ),
				);
			}

			$reason = $resolved_by_provider ? '' : ( array() === $receipt ? 'no_provider_entity' : 'provider_replacement_not_persisted' );

			$diagnostic['fallback_reconciliation_identity'] = $identity;
			$diagnostic['fallback_hash']                    = $fallback_hash;
			$diagnostic['fallback_resolution']              = array(
				'source_state' => 'detected',
				'state'        => $resolved_by_provider ? 'resolved_by_provider' : 'unresolved',
				'reason'       => $reason,
				'receipt'      => $receipt,
			);

			$resolution = array(
				'fallback_reconciliation_identity' => $identity,
				'fallback_hash'                    => $fallback_hash,
				'state'                            => $resolved_by_provider ? 'resolved_by_provider' : 'unresolved',
				'reason'                           => $reason,
				'receipt'                          => $receipt,
			);
			if ( array() !== $subsumed_by ) {
				$diagnostic['fallback_resolution']['subsumed_by'] = $subsumed_by;
				$resolution['subsumed_by']                        = $subsumed_by;
			}
			$report->replace_diagnostic( $index, $diagnostic );
			if ( $resolved_by_provider ) {
				++$resolved;
				$view_placement = Static_Site_Importer_Diagnostic_Normalizer::first_scalar( $diagnostic, array( 'selector', 'source_selector' ) );
				if ( '' !== self::commerce_view_fallback_region( $diagnostic ) && '' !== $view_placement ) {
					$resolved_views[ $source_path . "\n" . $view_placement ] = array( $diagnostic, $resolution );
				}
			}
			$resolutions[] = $resolution;
		}

		// The element-level finding Blocks Engine reports for the same source
		// node as a resolved cart or checkout view (the drawer's `<dialog>`,
		// which it drops to diagnostic metadata) is the same loss seen from the
		// element side. It resolves on that view's proof: the same receipt, and
		// the same `subsumed_by` native cart when the view was subsumed. An
		// element finding at an unresolved view, or at no view, stays as it is.
		foreach ( $report->diagnostics() as $index => $diagnostic ) {
			if ( ! is_array( $diagnostic ) || ! in_array( 'html_unsupported_element', array( $diagnostic['diagnostic_code'] ?? '', $diagnostic['code'] ?? '', $diagnostic['reason_code'] ?? '' ), true ) ) {
				continue;
			}
			$placement = Static_Site_Importer_Diagnostic_Normalizer::first_scalar( $diagnostic, array( 'source_path', 'source' ) ) . "\n" . Static_Site_Importer_Diagnostic_Normalizer::first_scalar( $diagnostic, array( 'selector', 'source_selector' ) );
			if ( ! isset( $resolved_views[ $placement ] ) ) {
				// Re-reconciling a report recomputes the verdict; a view that no
				// longer resolves takes its element finding's resolution with it.
				if ( isset( $diagnostic['fallback_resolution']['resolved_with'] ) ) {
					unset( $diagnostic['fallback_resolution'] );
					$report->replace_diagnostic( $index, $diagnostic );
				}
				continue;
			}
			list( $view, $resolution )         = $resolved_views[ $placement ];
			$resolution['resolved_with']       = array(
				'code'     => (string) ( $view['code'] ?? '' ),
				'selector' => (string) ( $view['selector'] ?? '' ),
			);
			$diagnostic['fallback_resolution'] = array_merge( $view['fallback_resolution'], array( 'resolved_with' => $resolution['resolved_with'] ) );
			$report->replace_diagnostic( $index, $diagnostic );
			++$resolved;
			$resolutions[] = $resolution;
		}

		// Commerce add-to-cart/quantity controls a provider-replaced grid
		// superseded reconcile through their grid: the finding resolves only when
		// every control it lists sits inside a grid a completed receipt replaced,
		// and the grid's own receipt then proves the whole finding. Controls on a
		// page with no materialized grid, or outside every resolved grid, stay
		// unresolved and still report a resolution row.
		foreach ( $report['diagnostics'] ?? array() as $index => $diagnostic ) {
			if ( ! is_array( $diagnostic ) || ! self::is_commerce_controls_fallback_diagnostic( $diagnostic ) || self::is_form_fallback_diagnostic( $diagnostic ) ) {
				continue;
			}
			$source_path = Static_Site_Importer_Diagnostic_Normalizer::first_scalar( $diagnostic, array( 'source_path', 'source' ) );
			$grids       = $resolved_grid_receipts[ $source_path ] ?? array();
			$receipt     = array();
			foreach ( is_array( $diagnostic['controls'] ?? null ) ? $diagnostic['controls'] : array() as $control ) {
				$control_selector = is_array( $control ) ? Static_Site_Importer_Diagnostic_Normalizer::first_scalar( $control, array( 'source_selector', 'selector' ) ) : '';
				$control_receipt  = array();
				foreach ( $grids as $grid_selector => $grid_receipt ) {
					if ( '' !== $grid_selector && ( $control_selector === $grid_selector || str_starts_with( $control_selector, $grid_selector . ' > ' ) ) ) {
						$control_receipt = $grid_receipt;
						break;
					}
				}
				if ( array() === $control_receipt ) {
					$receipt = array();
					break;
				}
				if ( array() === $receipt ) {
					$receipt = $control_receipt;
				}
			}
			$resolved_by_provider = array() !== $receipt;
			$identity             = $resolved_by_provider ? (string) ( $receipt['fallback_reconciliation_identity'] ?? '' ) : '';
			$fallback_hash        = $resolved_by_provider ? (string) ( $receipt['fallback_hash'] ?? '' ) : '';
			$reason               = $resolved_by_provider ? '' : 'controls_outside_resolved_product_grid';

			$diagnostic['fallback_reconciliation_identity'] = $identity;
			$diagnostic['fallback_hash']                    = $fallback_hash;
			$diagnostic['fallback_resolution']              = array(
				'source_state' => 'detected',
				'state'        => $resolved_by_provider ? 'resolved_by_provider' : 'unresolved',
				'reason'       => $reason,
				'receipt'      => $resolved_by_provider ? $receipt : array(),
			);
			$report->replace_diagnostic( $index, $diagnostic );
			if ( $resolved_by_provider ) {
				++$resolved;
			}
			$resolutions[] = array(
				'fallback_reconciliation_identity' => $identity,
				'fallback_hash'                    => $fallback_hash,
				'state'                            => $resolved_by_provider ? 'resolved_by_provider' : 'unresolved',
				'reason'                           => $reason,
				'receipt'                          => $resolved_by_provider ? $receipt : array(),
			);
		}

		$report->merge_quality( array( 'fallback_count' => max( 0, $source_total - $resolved ) ) );
		$report['quality_resolutions']     = array(
			'schema'                    => 'static-site-importer/quality-resolutions/v1',
			'source_fallback_count'     => $source_total,
			'resolved_by_provider'      => $resolved,
			'unresolved_fallback_count' => max( 0, $source_total - $resolved ),
			'resolutions'               => $resolutions,
		);
		$report['fallback_reconciliation'] = $report['quality_resolutions'];
	}

	/**
	 * Index producer and provider form declines by source placement.
	 *
	 * @param array<int,mixed> $diagnostics Report diagnostics.
	 * @return array<string,array<string,array<string,mixed>>> Decline rows keyed by `source_path\nselector`, then by family.
	 */
	private static function form_decline_index( array $diagnostics ): array {
		$index = array();
		foreach ( $diagnostics as $diagnostic ) {
			if ( ! is_array( $diagnostic ) ) {
				continue;
			}
			$codes  = array( $diagnostic['code'] ?? '', $diagnostic['diagnostic_code'] ?? '', $diagnostic['reason_code'] ?? '' );
			$family = '';
			if ( in_array( 'runtime_form_declaration_declined', $codes, true ) ) {
				$family = 'producer';
			} elseif ( 'provider_entity_declined' === ( $diagnostic['code'] ?? '' ) && in_array( $diagnostic['entity_type'] ?? 'form', array( '', 'form' ), true ) ) {
				$family = 'provider';
			}
			$key = Static_Site_Importer_Diagnostic_Normalizer::first_scalar( $diagnostic, array( 'source_path', 'source' ) ) . "\n" . (string) ( $diagnostic['selector'] ?? '' );
			if ( '' !== $family && ! isset( $index[ $key ][ $family ] ) ) {
				$index[ $key ][ $family ] = $diagnostic;
			}
		}
		return $index;
	}

	/**
	 * Placements of plan fallback rows the gate admits as preserved runtime islands.
	 *
	 * @param array<int,mixed> $fallbacks Site plan quality fallback rows.
	 * @return array<string,true> Keyed by `source_path\nselector`.
	 */
	private static function accepted_fallback_placements( array $fallbacks ): array {
		$placements = array();
		foreach ( $fallbacks as $fallback ) {
			if ( is_array( $fallback ) && self::is_accepted_preserved_runtime_island( $fallback ) ) {
				$placements[ Static_Site_Importer_Diagnostic_Normalizer::first_scalar( $fallback, array( 'source_path', 'source' ) ) . "\n" . (string) ( $fallback['selector'] ?? '' ) ] = true;
			}
		}
		return $placements;
	}

	/**
	 * Name why a form fallback stayed unresolved, with the evidence it rests on.
	 *
	 * A producer decline wins: the form never became an entity, so no provider
	 * saw it. Otherwise a receipt that failed persistence checks, a provider
	 * decline, or the absence of any provider entity explains the finding.
	 *
	 * @param string                                         $placement        `source_path\nselector` of the finding.
	 * @param array<string,mixed>                            $receipt          Candidate receipt that did not resolve it.
	 * @param bool                                           $unrouted_unknown Whether the finding has no provider route.
	 * @param array<string,array<string,array<string,mixed>>> $decline_index    Declines by placement.
	 * @return array{0:string,1:array<string,mixed>}
	 */
	private static function unresolved_form_reason( string $placement, array $receipt, bool $unrouted_unknown, array $decline_index ): array {
		$producer = $decline_index[ $placement ]['producer'] ?? array();
		if ( array() !== $producer ) {
			return array(
				'producer_declined_declaration',
				array_filter(
					array(
						'diagnostic_code' => 'runtime_form_declaration_declined',
						'failed_check'    => (string) ( $producer['failed_check'] ?? $producer['context']['failed_check'] ?? '' ),
						'diagnostic_id'   => (string) ( $producer['id'] ?? '' ),
					),
					static fn( string $value ): bool => '' !== $value
				),
			);
		}
		if ( array() !== $receipt ) {
			return array( 'provider_replacement_not_persisted', array() );
		}
		$provider = $decline_index[ $placement ]['provider'] ?? array();
		if ( array() !== $provider ) {
			$provider_reason = (string) ( $provider['reason_code'] ?? '' );
			$evidence        = array_filter(
				array(
					'provider'             => (string) ( $provider['provider'] ?? '' ),
					'provider_reason_code' => $provider_reason,
					'diagnostic_id'        => (string) ( $provider['id'] ?? '' ),
				),
				static fn( string $value ): bool => '' !== $value
			);
			if ( 'provider_unavailable' === $provider_reason ) {
				return array( 'provider_unavailable', $evidence );
			}
			$losses = array();
			foreach ( is_array( $provider['form_receipt_unaccepted_losses'] ?? null ) ? $provider['form_receipt_unaccepted_losses'] : array() as $loss ) {
				if ( is_array( $loss ) && is_string( $loss['reason_code'] ?? null ) && '' !== $loss['reason_code'] ) {
					$losses[ $loss['reason_code'] ] = true;
				}
			}
			if ( array() !== $losses ) {
				$evidence['loss_reason_codes'] = array_keys( $losses );
			}
			return array( 'provider_declined', $evidence );
		}

		return array( $unrouted_unknown ? 'no_provider_route' : 'no_provider_entity', array() );
	}

	/** @param array<string,mixed> $fallback */
	public static function has_form_fallback_identity( array $fallback ): bool {
		foreach ( array( 'source_fallback_identity', 'fallback_reconciliation_identity', 'fallback_identity' ) as $field ) {
			$identity = $fallback[ $field ] ?? null;
			if ( is_string( $identity ) && 1 === preg_match( '/^[a-f0-9]{64}$/', $identity ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Build quality counter references into normalized diagnostics.
	 *
	 * @param array<int,array<string,mixed>> $diagnostics Normalized diagnostics.
	 * @param array<int,array<string,mixed>> $fallbacks Site plan quality fallback rows.
	 * @return array<string,array<int,string>> Diagnostic IDs keyed by quality count.
	 */
	public static function quality_diagnostic_refs( array $diagnostics, array $fallbacks = array() ): array {
		$types_by_count = array(
			'fallback_count'                          => array(),
			'unsupported_fallback_count'              => array(),
			'accepted_preserved_runtime_island_count' => array(),
			'content_loss_count'                      => array( 'content_loss_abort' ),
			'empty_conversion_count'                  => array( 'empty_conversion' ),
			'core_html_block_count'                   => array( 'core_html_block' ),
			'freeform_block_count'                    => array( 'freeform_block' ),
			'invalid_block_count'                     => array( 'invalid_block_document' ),
			'unsafe_svg_count'                        => array( 'unsafe_inline_svg' ),
			'image_missing_source_count'              => array( 'image_missing_source' ),
			'svg_materialization_failure_count'       => array( 'svg_materialization_failure' ),
			'svg_sprite_reference_failure_count'      => array( 'svg_sprite_reference_failure' ),
			'commerce_dependency_failures'            => array( 'commerce_dependency_failure' ),
			'interaction_candidate_count'             => array( 'interaction_candidate' ),
			'runtime_dependency_parity_issue_count'   => array( 'runtime_dependency_missing_dom_target', 'runtime_dependency_unsupported_element_reference', 'runtime_dependency_parity_issue' ),
			'semantic_parity_failure_count'           => array( 'semantic_parity_navigation_missing', 'semantic_parity_navigation_mismatch', 'semantic_parity_landmark_missing', 'semantic_parity_failure' ),
			'unsafe_layout_constraint_count'          => array( Static_Site_Importer_Report_Diagnostics::UNSAFE_LAYOUT_CONSTRAINT_TYPE ),
			'omitted_file_count'                      => array( Static_Site_Importer_Diagnostic_Loss_Classes::OMITTED_ARTIFACT_FILES_TYPE, Static_Site_Importer_Diagnostic_Loss_Classes::OMITTED_ARTIFACT_FILE_TYPE ),
			'visual_parity_failure_count'             => array( Static_Site_Importer_Visual_Parity_Oracle::DIAGNOSTIC_TYPE ),
		);

		$refs = array();
		foreach ( $types_by_count as $count_key => $types ) {
			$refs[ $count_key ] = array_values(
				array_filter(
					array_map(
					static function ( array $diagnostic ) use ( $types ): string {
						if ( ! in_array( $diagnostic['type'] ?? '', $types, true ) || ! isset( $diagnostic['id'] ) ) {
							return '';
						}
							return (string) $diagnostic['id'];
					},
						$diagnostics
					)
				)
			);
		}

		// Omitted-page rows are compiler rows identified by code, not type.
		$refs['omitted_page_count'] = array_values(
			array_filter(
				array_map(
					static fn( array $diagnostic ): string => (string) ( $diagnostic['id'] ?? '' ),
					Static_Site_Importer_Diagnostic_Loss_Classes::omitted_pages( $diagnostics )
				)
			)
		);

		$refs['overlapping_provider_binding_count'] = array_column(
			array_filter( $diagnostics, static fn( array $diagnostic ): bool => Static_Site_Importer_Diagnostic_Loss_Classes::OVERLAPPING_PROVIDER_BINDING === ( $diagnostic['code'] ?? '' ) ),
			'id'
		);

		// Compiler diagnostics have codes, not fallback types. Join references to
		// the same plan rows used for admission; never admit a diagnostic echo.
		// A finding a provider resolved left the fallback counts during
		// reconciliation, so it is not cited as a remaining fallback either.
		foreach ( array( 'fallback_count', 'unsupported_fallback_count', 'accepted_preserved_runtime_island_count' ) as $key ) {
			$refs[ $key ] = array();
		}
		foreach ( $fallbacks as $fallback ) {
			$identity = $fallback['fallback_identity'] ?? $fallback['id'] ?? '';
			if ( '' === $identity ) {
				continue;
			}
			$split = self::is_accepted_preserved_runtime_island( $fallback ) ? 'accepted_preserved_runtime_island_count' : 'unsupported_fallback_count';
			foreach ( $diagnostics as $diagnostic ) {
				if ( 'resolved_by_provider' === ( $diagnostic['fallback_resolution']['state'] ?? '' ) ) {
					continue;
				}
				if ( ( $diagnostic['fallback_identity'] ?? $diagnostic['id'] ?? '' ) === $identity && ! empty( $diagnostic['id'] ) ) {
					$refs['fallback_count'][] = (string) $diagnostic['id'];
					$refs[ $split ][]         = (string) $diagnostic['id'];
				}
			}
		}

		return $refs;
	}

	/**
	 * Link source-document counts back to concrete diagnostics.
	 *
	 * @param Static_Site_Importer_Import_Report $report Import report.
	 * @return void
	 */
	public static function normalize_source_document_diagnostic_refs( Static_Site_Importer_Import_Report $report ): void {
		$diagnostics = isset( $report['diagnostics'] ) && is_array( $report['diagnostics'] ) ? $report['diagnostics'] : array();
		$refs        = array(
			'unresolved_link_count'      => array(),
			'skipped_mdx_count'          => array(),
			'markdown_parse_error_count' => array(),
		);

		foreach ( $diagnostics as $diagnostic ) {
			if ( ! is_array( $diagnostic ) || empty( $diagnostic['id'] ) ) {
				continue;
			}

			$type = (string) ( $diagnostic['type'] ?? '' );
			if ( 'unresolved_internal_link' === $type ) {
				$refs['unresolved_link_count'][] = (string) $diagnostic['id'];
			} elseif ( 'unsupported_source_document' === $type ) {
				$refs['skipped_mdx_count'][] = (string) $diagnostic['id'];
			} elseif ( 'markdown_parse_error' === $type ) {
				$refs['markdown_parse_error_count'][] = (string) $diagnostic['id'];
			}
		}

		$report->set_in_section( 'source_documents', 'diagnostic_refs', $refs );
	}
}
