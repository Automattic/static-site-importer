<?php
/**
 * Projects import diagnostics into stable public report artifacts.
 *
 * @package StaticSiteImporter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Static_Site_Importer_Owner_Handoff_Evidence' ) ) {
	require_once __DIR__ . '/class-static-site-importer-owner-handoff-evidence.php';
}
if ( ! class_exists( 'Static_Site_Importer_Entity_Materializer_Registry' ) ) {
	require_once __DIR__ . '/class-static-site-importer-entity-materializer-registry.php';
}
if ( ! class_exists( 'Static_Site_Importer_Quality_Count_Keys' ) ) {
	require_once __DIR__ . '/class-static-site-importer-quality-count-keys.php';
}
if ( ! class_exists( 'Static_Site_Importer_Diagnostic_Loss_Classes' ) ) {
	require_once __DIR__ . '/class-static-site-importer-diagnostic-loss-classes.php';
}
if ( ! class_exists( 'Static_Site_Importer_Block_Theme_Scorecard' ) ) {
	require_once __DIR__ . '/class-static-site-importer-block-theme-scorecard.php';
}
if ( ! class_exists( 'Static_Site_Importer_Visual_Parity_Oracle' ) ) {
	require_once __DIR__ . '/class-static-site-importer-visual-parity-oracle.php';
}
if ( ! class_exists( 'Static_Site_Importer_Theme_Hygiene' ) ) {
	require_once __DIR__ . '/class-static-site-importer-theme-hygiene.php';
}

/** Builds public diagnostic projections without mutating provider state. */
final class Static_Site_Importer_Diagnostic_Projection {

	/**
	 * @param array<string,mixed>     $quality          Finalized quality report.
	 * @param array<int,mixed>        $diagnostics      Normalized diagnostics.
	 * @param array<string,mixed>     $source_documents Source document summary.
	 * @return array<string,int>
	 */
	private static function validation_counts( array $quality, array $diagnostics, array $source_documents ): array {
		$counts = array( 'source_documents' => (int) ( $source_documents['total_count'] ?? 0 ) );
		foreach ( Static_Site_Importer_Quality_Count_Keys::MAP as $name => $key ) {
			$counts[ $name ] = 'diagnostics' === $name ? count( $diagnostics ) : (int) ( $quality[ $key ] ?? 0 );
		}
		foreach ( array(
			'unresolved_internal_links' => 'unresolved_internal_link',
			'unresolved_fragment_links' => 'unresolved_fragment_link',
		) as $name => $type ) {
			$targets = array();
			foreach ( $diagnostics as $diagnostic ) {
				if ( is_array( $diagnostic ) && ( $diagnostic['reason_code'] ?? $diagnostic['type'] ?? '' ) === $type ) {
					$targets[ (string) ( $diagnostic['route'] ?? '' ) . '#' . (string) ( $diagnostic['fragment'] ?? '' ) ] = true;
				}
			}
			$counts[ $name ] = count( $targets );
		}
		$counts['omitted_artifact_files'] = (int) ( $quality['omitted_file_count'] ?? 0 );
		$counts['omitted_pages']          = (int) ( $quality['omitted_page_count'] ?? 0 );
		$counts['visual_parity_failures'] = (int) ( $quality['visual_parity_failure_count'] ?? 0 );
		return $counts;
	}

	public const GUTENBERG_SAVE_VALIDATION_REASON = 'Gutenberg validateBlock/save() was not executed. PHP parse_blocks/serialize_blocks is a structural round-trip only and cannot detect a registered save() mismatch.';

	public static function after_completed_entity_bindings( array $diagnostics, array $receipt ): array {
		$superseded_runtime_selectors = array();
		foreach ( $receipt['completed']['runtime_declarations']['entity_bindings'] ?? array() as $binding ) {
			if ( ! is_array( $binding ) || 'completed' !== ( $binding['status'] ?? null ) ) {
				continue;
			}
			foreach ( $binding['superseded_runtime_selectors'] ?? array() as $selector ) {
				if ( is_string( $selector ) ) {
					$superseded_runtime_selectors[ (string) ( $binding['source_path'] ?? '' ) . "\n" . $selector ] = true;
				}
			}
		}
		return array_values( array_filter( $diagnostics, static fn( mixed $diagnostic ): bool => ! is_array( $diagnostic ) || 'preserved_runtime_island' !== ( $diagnostic['code'] ?? null ) || ! isset( $superseded_runtime_selectors[ (string) ( $diagnostic['source_path'] ?? '' ) . "\n" . (string) ( $diagnostic['selector'] ?? '' ) ] ) ) );
	}

	/**
	 * Name every entity a provider declined to materialize.
	 *
	 * A provider declines one entity when it cannot represent it faithfully -- an
	 * unsupported control topology, or a layout it cannot carry without losing
	 * fidelity. The imported page keeps the converted source markup at that
	 * anchor, so the outcome is a bounded, reportable preservation rather than a
	 * failure. Without these rows the decline is only reachable by reading the
	 * entity lifecycle, which names the declaration by hash and nothing else.
	 *
	 * @param array<string,mixed> $entities Provider entity reports keyed by declaration id.
	 * @return array<int,array<string,mixed>>
	 */
	public static function provider_entity_decline_diagnostics( array $entities ): array {
		$diagnostics = array();
		foreach ( $entities as $declaration_id => $report ) {
			if ( ! is_array( $report ) ) {
				continue;
			}
			$provider = isset( $report['provider'] ) && is_scalar( $report['provider'] ) ? (string) $report['provider'] : '';
			foreach ( array(
				'forms'            => 'form',
				'products'         => 'product',
				'product_listings' => 'product_listing',
			) as $collection => $entity_type ) {
				foreach ( is_array( $report[ $collection ] ?? null ) ? $report[ $collection ] : array() as $row ) {
					if ( ! is_array( $row ) || ! Static_Site_Importer_Entity_Materializer_Registry::entity_result_declined( $row ) ) {
						continue;
					}
					$diagnostics[] = self::provider_entity_decline_diagnostic( (string) $declaration_id, $provider, $entity_type, $row );
				}
			}
		}

		return $diagnostics;
	}

	/**
	 * Build one declined-entity diagnostic.
	 *
	 * @param string              $declaration_id Runtime declaration reconciliation identity.
	 * @param string              $provider       Provider id that declined the entity.
	 * @param string              $entity_type    Entity type the provider declined.
	 * @param array<string,mixed> $row            Provider result row.
	 * @return array<string,mixed>
	 */
	public static function provider_entity_decline_diagnostic( string $declaration_id, string $provider, string $entity_type, array $row ): array {
		$reason      = isset( $row['reason'] ) && is_scalar( $row['reason'] ) && '' !== (string) $row['reason'] ? (string) $row['reason'] : 'provider_declined';
		$source_path = isset( $row['source_path'] ) && is_scalar( $row['source_path'] ) ? (string) $row['source_path'] : '';
		$selector    = isset( $row['selector'] ) && is_scalar( $row['selector'] ) ? (string) $row['selector'] : '';
		$slug        = isset( $row['slug'] ) && is_scalar( $row['slug'] ) ? (string) $row['slug'] : '';
		$located     = '' !== $source_path ? $source_path : ( '' !== $slug ? $slug : 'the imported site' );
		$loss_count  = isset( $row['unaccepted_receipt_loss_count'] ) ? (int) $row['unaccepted_receipt_loss_count'] : 0;
		$provider_id = '' !== $provider ? $provider : 'the configured provider';
		$diagnostic  = array(
			'id'              => 'provider-entity-declined-' . hash( 'sha256', $declaration_id . "\n" . $entity_type . "\n" . $source_path . "\n" . ( '' !== $selector ? $selector : $slug ) ),
			'code'            => 'provider_entity_declined',
			'type'            => 'static-site-importer',
			'severity'        => 'warning',
			'stage'           => 'entity_materialization',
			'loss_class'      => Static_Site_Importer_Diagnostic_Loss_Classes::PRESERVED_RUNTIME_ISLAND,
			'reason_code'     => $reason,
			'reason'          => $reason,
			'provider'        => $provider,
			'entity_type'     => $entity_type,
			'declaration_id'  => $declaration_id,
			'runtime_mapped'  => false,
			'provider_mapped' => ! empty( $row['provider_mapped'] ),
			'runtime_carried' => ! empty( $row['runtime_carried'] ),
			'message'         => $provider_id . ' did not materialize a ' . $entity_type . ' detected in ' . $located . ' (' . $reason . ')'
				. ( $loss_count > 0 ? ', which would have cost ' . $loss_count . ' unaccepted layout-fidelity ' . ( 1 === $loss_count ? 'loss' : 'losses' ) : '' )
				. '. The imported page keeps its converted source markup for that ' . $entity_type . '.',
		);
		foreach ( array( 'source_path', 'selector', 'slug' ) as $field ) {
			if ( isset( $row[ $field ] ) && is_scalar( $row[ $field ] ) && '' !== (string) $row[ $field ] ) {
				$diagnostic[ $field ] = (string) $row[ $field ];
			}
		}
		if ( $loss_count > 0 ) {
			$diagnostic['unaccepted_receipt_loss_count'] = $loss_count;
		}
		if ( isset( $row['form_receipt_unaccepted_losses'] ) && is_array( $row['form_receipt_unaccepted_losses'] ) ) {
			$diagnostic['form_receipt_unaccepted_losses'] = array_slice( array_values( array_filter( $row['form_receipt_unaccepted_losses'], 'is_array' ) ), 0, 16 );
		}

		return $diagnostic;
	}

	/**
	 * Refresh every public projection from one finalized report state.
	 *
	 * @param Static_Site_Importer_Import_Report $report  Finalized import report.
	 * @param array<string,mixed> $quality Finalized quality gate state.
	 * @param bool                $build_fixture Whether to build the fixture projection.
	 * @return array<string,mixed>
	 */
	public static function refresh_projections( Static_Site_Importer_Import_Report $report, array $quality, bool $build_fixture = true ): array {
		$report['quality']                  = $quality;
		$report['block_theme_scorecard']    = Static_Site_Importer_Block_Theme_Scorecard::from_import( $report->to_array() );
		$report['compact_summary']          = self::import_report_summary( $report, $quality );
		$report['finding_packets']          = self::finding_packets( $report );
		$report['import_validation_result'] = self::import_validation_result( $report, $quality );
		$report['owner_handoff_evidence']   = Static_Site_Importer_Owner_Handoff_Evidence::compose_from_import( $report, $quality );
		$handoff                            = $report['owner_handoff_evidence'];
		$handoff['report_card']            .= Static_Site_Importer_Block_Theme_Scorecard::report_card_rows( $report['block_theme_scorecard'] );
		$report['owner_handoff_evidence']   = $handoff;

		if ( $build_fixture && class_exists( 'Static_Site_Importer_Diagnostic_Contract' ) ) {
			return Static_Site_Importer_Diagnostic_Contract::build(
				array(
					'success'                  => empty( $quality['fail_import'] ),
					'status'                   => (string) ( $report['compact_summary']['status'] ?? '' ),
					'slug'                     => (string) ( $report['theme_slug'] ?? '' ),
					'import_validation_result' => $report['import_validation_result'],
					'import_report'            => $report->to_array(),
					'materialization_receipt'  => isset( $report['materialization_receipt'] ) && is_array( $report['materialization_receipt'] ) ? $report['materialization_receipt'] : array(),
				)
			);
		}

		return array();
	}

	/**
	 * Build the first-class import validation artifact for automation consumers.
	 *
	 * @param array<string,mixed>|Static_Site_Importer_Import_Report $report  Full import report.
	 * @param array<string,mixed> $quality Finalized quality gate state.
	 * @return array<string,mixed>
	 */
	public static function import_validation_result( array|Static_Site_Importer_Import_Report $report, array $quality ): array {
		$summary          = self::import_report_summary( $report, $quality );
		$diagnostics      = isset( $report['diagnostics'] ) && is_array( $report['diagnostics'] ) ? $report['diagnostics'] : array();
		$source_documents = isset( $report['source_documents'] ) && is_array( $report['source_documents'] ) ? $report['source_documents'] : array();

		return array(
			'schema'                   => 'blocks-engine/import-validation-result/v1',
			'artifact_type'            => 'ImportValidationResult',
			'version'                  => 1,
			'status'                   => ! empty( $quality['fail_import'] ) ? 'failed' : ( ! empty( $quality['pass'] ) ? 'passed' : 'reported' ),
			'quality_pass'             => ! empty( $quality['pass'] ),
			'fail_import'              => ! empty( $quality['fail_import'] ),
			'failure_reasons'          => isset( $quality['failure_reasons'] ) && is_array( $quality['failure_reasons'] ) ? array_values( $quality['failure_reasons'] ) : array(),
			'counts'                   => self::validation_counts( $quality, $diagnostics, $source_documents ),
			'quality_gates'            => array(
				'fallback_blocks'                    => self::validation_gate( 'fallback_blocks', (int) ( $quality['unsupported_fallback_count'] ?? 0 ), $quality ),
				'accepted_preserved_runtime_islands' => self::validation_gate( 'accepted_preserved_runtime_islands', (int) ( $quality['accepted_preserved_runtime_island_count'] ?? 0 ), $quality ),
				'conversion_failures'                => self::validation_gate( 'conversion_failures', (int) ( $quality['content_loss_count'] ?? 0 ) + (int) ( $quality['empty_conversion_count'] ?? 0 ) + (int) ( $quality['invalid_block_count'] ?? 0 ), $quality ),
				'generated_fallback_blocks'          => self::validation_gate( 'generated_fallback_blocks', (int) ( $quality['core_html_block_count'] ?? 0 ) + (int) ( $quality['freeform_block_count'] ?? 0 ), $quality ),
				'asset_materialization'              => self::validation_gate( 'asset_materialization', (int) ( $quality['svg_materialization_failure_count'] ?? 0 ) + (int) ( $quality['svg_sprite_reference_failure_count'] ?? 0 ), $quality ),
				'commerce_dependencies'              => self::validation_gate( 'commerce_dependencies', (int) ( $quality['commerce_dependency_failures'] ?? 0 ), $quality ),
				'interaction_candidates'             => self::validation_gate( 'interaction_candidates', (int) ( $quality['interaction_candidate_count'] ?? 0 ), $quality ),
				'runtime_dependency_parity'          => self::validation_gate( 'runtime_dependency_parity', (int) ( $quality['runtime_dependency_parity_issue_count'] ?? 0 ), $quality ),
				'semantic_parity'                    => self::validation_gate( 'semantic_parity', (int) ( $quality['semantic_parity_failure_count'] ?? 0 ), $quality ),
				'unsafe_layout_constraints'          => self::validation_gate( 'unsafe_layout_constraints', (int) ( $quality['unsafe_layout_constraint_count'] ?? 0 ), $quality ),
				'omitted_artifact_files'             => self::validation_gate( 'omitted_artifact_files', (int) ( $quality['omitted_file_count'] ?? 0 ), $quality ),
				'omitted_pages'                      => self::validation_gate( 'omitted_pages', (int) ( $quality['omitted_page_count'] ?? 0 ), $quality ),
				'visual_parity'                      => array(
					'status'          => (string) ( $report['visual_fidelity']['status'] ?? 'requires_runtime_visual_parity_check' ),
					'owner'           => (string) ( $report['visual_fidelity']['gate_owner'] ?? 'codebox_runtime' ),
					'count'           => (int) ( $quality['visual_parity_failure_count'] ?? 0 ),
					'diagnostic_refs' => isset( $quality['diagnostic_refs']['visual_parity_failure_count'] ) && is_array( $quality['diagnostic_refs']['visual_parity_failure_count'] ) ? $quality['diagnostic_refs']['visual_parity_failure_count'] : array(),
				),
				'visual_fidelity'                    => array(
					'status' => (string) ( $report['visual_fidelity']['status'] ?? 'requires_external_render_check' ),
					'owner'  => (string) ( $report['visual_fidelity']['gate_owner'] ?? 'benchmark_harness' ),
				),
				'semantic_fidelity'                  => array(
					'status' => (string) ( $report['semantic_fidelity']['status'] ?? 'requires_external_render_check' ),
					'owner'  => (string) ( $report['semantic_fidelity']['gate_owner'] ?? 'benchmark_harness' ),
				),
				'gutenberg_block_validation'         => self::gutenberg_block_validation_gate( $report['gutenberg_editor_validation'] ?? null ),
			),
			'quality_budget_admission' => isset( $report['quality_budget_admission'] ) && is_array( $report['quality_budget_admission'] ) ? $report['quality_budget_admission'] : array(),
			'diagnostic_summary'       => $summary['diagnostic_summary'] ?? array(),
			'diagnostics'              => self::compact_import_report_diagnostics( $diagnostics ),
			'diagnostic_refs'          => isset( $quality['diagnostic_refs'] ) && is_array( $quality['diagnostic_refs'] ) ? $quality['diagnostic_refs'] : array(),
			'artifacts'                => self::validation_artifact_refs(),
			'visual_parity_artifacts'  => isset( $report['visual_parity_artifacts'] ) && is_array( $report['visual_parity_artifacts'] ) ? $report['visual_parity_artifacts'] : self::visual_parity_artifact_contract(),
			'provenance'               => self::validation_provenance( $report ),
			'reproduction_context'     => self::validation_reproduction_context( $report ),
		);
	}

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
	 * Index artifact file contents by path for source-evidence checks.
	 *
	 * Supports both canonical list-form files ({path, content|content_base64})
	 * and compiler map-form files (path => content). Files whose payload is not
	 * inline (e.g. payload references) contribute no evidence.
	 *
	 * @param array<string,mixed> $artifact Source website artifact.
	 * @return array<string,string> Contents keyed by artifact path.
	 */
	public static function artifact_file_contents( array $artifact ): array {
		$files    = isset( $artifact['files'] ) && is_array( $artifact['files'] ) ? $artifact['files'] : array();
		$contents = array();
		foreach ( $files as $key => $file ) {
			if ( is_string( $key ) && is_string( $file ) ) {
				$contents[ $key ] = $file;
				continue;
			}
			if ( ! is_array( $file ) || ! is_scalar( $file['path'] ?? null ) ) {
				continue;
			}
			$path = (string) $file['path'];
			if ( isset( $file['content'] ) && is_string( $file['content'] ) ) {
				if ( 'base64' === ( $file['encoding'] ?? '' ) ) {
					$decoded = base64_decode( $file['content'], true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Honors declared binary artifact transport encoding.
					if ( false !== $decoded ) {
						$contents[ $path ] = $decoded;
					}
				} else {
					$contents[ $path ] = $file['content'];
				}
				continue;
			}
			if ( isset( $file['content_base64'] ) && is_string( $file['content_base64'] ) ) {
				$decoded = base64_decode( $file['content_base64'], true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Decodes declared artifact transport encoding.
				if ( false !== $decoded ) {
					$contents[ $path ] = $decoded;
				}
			}
		}

		return $contents;
	}

	/**
	 * Build the compact report summary consumed by validation harnesses.
	 *
	 * @param array<string,mixed>|Static_Site_Importer_Import_Report $report  Full conversion report.
	 * @param array<string, mixed> $quality Finalized quality summary.
	 * @return array<string, mixed>
	 */
	public static function import_report_summary( array|Static_Site_Importer_Import_Report $report, array $quality ): array {
		$diagnostics            = isset( $report['diagnostics'] ) && is_array( $report['diagnostics'] ) ? $report['diagnostics'] : array();
		$source_documents       = isset( $report['source_documents'] ) && is_array( $report['source_documents'] ) ? $report['source_documents'] : array();
		$commerce               = isset( $report['commerce'] ) && is_array( $report['commerce'] ) ? $report['commerce'] : array();
		$commerce_context       = isset( $report['commerce_context'] ) && is_array( $report['commerce_context'] ) ? $report['commerce_context'] : array();
		$plugin_materialization = isset( $report['plugin_materialization'] ) && is_array( $report['plugin_materialization'] ) ? $report['plugin_materialization'] : array();
		$product_seeding        = isset( $report['product_seeding'] ) && is_array( $report['product_seeding'] ) ? $report['product_seeding'] : array();
		$editor_validation      = self::gutenberg_block_validation_gate( $report['gutenberg_editor_validation'] ?? null );
		$editor_invalid_count   = is_int( $editor_validation['invalid_block_count'] ?? null ) ? $editor_validation['invalid_block_count'] : 0;
		$design_system_summary  = isset( $report['materialization_receipt']['design_system_summary'] ) && is_string( $report['materialization_receipt']['design_system_summary'] ) ? $report['materialization_receipt']['design_system_summary'] : '';

		$summary = array(
			'schema'                                  => 'static-site-importer/import-metrics/v1',
			'version'                                 => 1,
			'report_version'                          => (int) ( $report['version'] ?? 0 ),
			'status'                                  => ! empty( $quality['fail_import'] ) ? 'failed' : 'completed',
			'theme_slug'                              => isset( $report['theme_slug'] ) ? (string) $report['theme_slug'] : '',
			'entry_file'                              => isset( $report['entry_file'] ) ? (string) $report['entry_file'] : '',
			'compiler'                                => self::compact_import_report_compiler_summary( $report ),
			'quality_pass'                            => ! empty( $quality['pass'] ),
			'fail_import'                             => ! empty( $quality['fail_import'] ),
			'failure_reasons'                         => isset( $quality['failure_reasons'] ) && is_array( $quality['failure_reasons'] ) ? array_values( $quality['failure_reasons'] ) : array(),
			'fallback_count'                          => (int) ( $quality['fallback_count'] ?? 0 ),
			'unsupported_fallback_count'              => (int) ( $quality['unsupported_fallback_count'] ?? 0 ),
			'accepted_preserved_runtime_island_count' => (int) ( $quality['accepted_preserved_runtime_island_count'] ?? 0 ),
			'content_loss_count'                      => (int) ( $quality['content_loss_count'] ?? 0 ),
			'empty_conversion_count'                  => (int) ( $quality['empty_conversion_count'] ?? 0 ),
			'core_html_block_count'                   => (int) ( $quality['core_html_block_count'] ?? 0 ),
			'raw_html_companion_block_count'          => (int) ( $quality['raw_html_companion_block_count'] ?? 0 ),
			'freeform_block_count'                    => (int) ( $quality['freeform_block_count'] ?? 0 ),
			'invalid_block_count'                     => null === ( $editor_validation['invalid_block_count'] ?? null ) ? null : ( (int) ( $quality['invalid_block_count'] ?? 0 ) + $editor_invalid_count ),
			'parser_invalid_block_count'              => (int) ( $quality['invalid_block_count'] ?? 0 ),
			'invalid_block_document_count'            => (int) ( $quality['invalid_block_document_count'] ?? 0 ),
			'gutenberg_save_validation'               => (string) ( $quality['gutenberg_save_validation'] ?? 'unverified' ),
			'image_missing_source_count'              => (int) ( $quality['image_missing_source_count'] ?? 0 ),
			'interaction_candidate_count'             => (int) ( $quality['interaction_candidate_count'] ?? 0 ),
			'choice_submission_form_count'            => (int) ( $quality['choice_submission_form_count'] ?? 0 ),
			'runtime_dependency_parity_issue_count'   => (int) ( $quality['runtime_dependency_parity_issue_count'] ?? 0 ),
			'semantic_parity_failure_count'           => (int) ( $quality['semantic_parity_failure_count'] ?? 0 ),
			'unsafe_layout_constraint_count'          => (int) ( $quality['unsafe_layout_constraint_count'] ?? 0 ),
			'omitted_file_count'                      => (int) ( $quality['omitted_file_count'] ?? 0 ),
			'visual_parity_failure_count'             => (int) ( $quality['visual_parity_failure_count'] ?? 0 ),
			'source_document_count'                   => (int) ( $source_documents['total_count'] ?? 0 ),
			'unresolved_link_count'                   => array_sum( array_intersect_key( self::validation_counts( $quality, $diagnostics, $source_documents ), array_flip( array( 'unresolved_internal_links', 'unresolved_fragment_links' ) ) ) ),
			'commerce'                                => $commerce,
			'commerce_context'                        => $commerce_context,
			'plugin_materialization'                  => $plugin_materialization,
			'product_seeding'                         => $product_seeding,
			'visual_parity_artifacts'                 => isset( $report['visual_parity_artifacts'] ) && is_array( $report['visual_parity_artifacts'] ) ? $report['visual_parity_artifacts'] : self::visual_parity_artifact_contract(),
			'semantic_parity'                         => self::compact_semantic_parity_summary( $report ),
			'diagnostic_count'                        => count( $diagnostics ),
			'diagnostic_summary'                      => self::compact_import_report_diagnostic_summary( $diagnostics ),
			'loss_class_summary'                      => Static_Site_Importer_Diagnostic_Loss_Classes::counts( $diagnostics ),
			'loss_count'                              => array_sum( Static_Site_Importer_Diagnostic_Loss_Classes::loss_counts( $diagnostics ) ),
			'loss_counts'                             => Static_Site_Importer_Diagnostic_Loss_Classes::loss_counts( $diagnostics ),
			'omitted_page_count'                      => count( Static_Site_Importer_Diagnostic_Loss_Classes::omitted_page_paths( $diagnostics ) ),
			'warning_summaries'                       => self::compact_import_report_diagnostic_summaries_by_severity( $diagnostics, 'warning' ),
			'error_summaries'                         => self::compact_import_report_diagnostic_summaries_by_severity( $diagnostics, 'error' ),
			'diagnostics'                             => self::compact_import_report_diagnostics( $diagnostics ),
		);
		// Theme hygiene counters; null means the producer did not measure it.
		foreach ( array_keys( Static_Site_Importer_Theme_Hygiene::defaults() ) as $counter ) {
			$summary[ $counter ] = $quality[ $counter ] ?? null;
		}
		if ( '' !== $design_system_summary ) {
			$summary['design_system_summary'] = $design_system_summary;
		}
		if ( isset( $report['block_theme_scorecard'] ) && is_array( $report['block_theme_scorecard'] ) ) {
			$summary['block_theme_scorecard'] = Static_Site_Importer_Block_Theme_Scorecard::summary( $report['block_theme_scorecard'] );
		}
		return $summary;
	}

	/**
	 * Gutenberg save-contract validation is not executed in PHP import.
	 *
	 * @return array<string,mixed>
	 */
	public static function gutenberg_block_validation_gate( mixed $evidence = null ): array {
		$complete_results = is_array( $evidence['results'] ?? null ) && array_reduce(
			$evidence['results'],
			static fn( bool $complete, mixed $row ): bool => $complete && is_array( $row ) && is_string( $row['name'] ?? null ) && is_string( $row['block_path'] ?? null ) && is_bool( $row['is_valid'] ?? null ) && is_array( $row['issues'] ?? null ),
			true
		);
		if ( is_array( $evidence ) && 'static-site-importer/runtime-editor-validation/v1' === ( $evidence['schema'] ?? '' ) && 'wp.blocks.validateBlock' === ( $evidence['validation_method'] ?? '' ) && $complete_results && is_numeric( $evidence['total_blocks'] ?? null ) && 0 < (int) $evidence['total_blocks'] && count( $evidence['results'] ) === (int) $evidence['total_blocks'] ) {
			$invalid = array_values( array_filter( $evidence['results'], static fn( $row ): bool => is_array( $row ) && empty( $row['is_valid'] ) ) );
			if ( ! is_numeric( $evidence['invalid_blocks'] ?? null ) || count( $invalid ) !== (int) $evidence['invalid_blocks'] ) {
				return array(
					'status'              => 'unverified',
					'owner'               => 'js_runtime',
					'method'              => 'wp.blocks.validateBlock',
					'invalid_block_count' => null,
					'reason'              => 'Gutenberg block validation evidence is incomplete or inconsistent.',
				);
			}
			$findings = array();
			foreach ( $invalid as $row ) {
				$findings[] = array(
					'block_name' => (string) ( $row['name'] ?? 'unknown' ),
					'path'       => (string) ( $row['route'] ?? $evidence['route'] ?? '' ),
					'block_path' => (string) ( $row['block_path'] ?? '' ),
					'issue'      => implode( '; ', array_map( 'strval', is_array( $row['issues'] ?? null ) ? $row['issues'] : array() ) ),
				);
			}
			return array(
				'status'              => empty( $findings ) ? 'passed' : 'failed',
				'owner'               => 'js_runtime',
				'method'              => 'wp.blocks.validateBlock',
				'invalid_block_count' => count( $findings ),
				'findings'            => $findings,
			);
		}

		return array(
			'status'              => 'unverified',
			'owner'               => 'js_runtime',
			'method'              => 'wp.blocks.validateBlock',
			'invalid_block_count' => null,
			'reason'              => self::GUTENBERG_SAVE_VALIDATION_REASON,
		);
	}

	/**
	 * Build a machine quality gate row.
	 *
	 * @param string              $name    Gate name.
	 * @param int                 $count   Finding count.
	 * @param array<string,mixed> $quality Finalized quality report.
	 * @return array<string,mixed>
	 */
	public static function validation_gate( string $name, int $count, array $quality ): array {
		$ref_keys = array(
			'fallback_blocks'                    => 'unsupported_fallback_count',
			'accepted_preserved_runtime_islands' => 'accepted_preserved_runtime_island_count',
			'conversion_failures'                => 'content_loss_count',
			'generated_fallback_blocks'          => 'core_html_block_count',
			'asset_materialization'              => 'svg_materialization_failure_count',
			'commerce_dependencies'              => 'commerce_dependency_failures',
			'interaction_candidates'             => 'interaction_candidate_count',
			'runtime_dependency_parity'          => 'runtime_dependency_parity_issue_count',
			'semantic_parity'                    => 'semantic_parity_failure_count',
			'unsafe_layout_constraints'          => 'unsafe_layout_constraint_count',
			'omitted_artifact_files'             => 'omitted_file_count',
			'omitted_pages'                      => 'omitted_page_count',
			'visual_parity'                      => 'visual_parity_failure_count',
		);
		$ref_key  = $ref_keys[ $name ] ?? $name;

		return array(
			'name'            => $name,
			'status'          => 0 === $count ? 'passed' : 'reported',
			'count'           => $count,
			'diagnostic_refs' => isset( $quality['diagnostic_refs'][ $ref_key ] ) && is_array( $quality['diagnostic_refs'][ $ref_key ] ) ? $quality['diagnostic_refs'][ $ref_key ] : array(),
		);
	}

	/**
	 * Stable artifact paths emitted by SSI import.
	 *
	 * @return array<string,array<string,string>>
	 */
	public static function validation_artifact_refs(): array {
		return array(
			'import_report'            => array(
				'path' => 'import-report.json',
				'kind' => 'blocks-engine/import-report',
			),
			'import_validation_result' => array(
				'path' => 'import-validation-result.json',
				'kind' => 'blocks-engine/import-validation-result',
			),
			'finding_packets'          => array(
				'path' => 'finding-packets.json',
				'kind' => 'blocks-engine/finding-packets',
			),
		);
	}

	/**
	 * Build the stable Codebox/runtime visual parity artifact contract.
	 *
	 * @param array<string,mixed> $provided Runtime-provided durable artifact refs.
	 * @return array<string,mixed>
	 */
	public static function visual_parity_artifact_contract( array $provided = array() ): array {
		$slots = array(
			'browser_render'           => array(
				'kind'    => 'browser_render_evidence',
				'aliases' => array( 'browser-html', 'browser-artifact', 'artifact-bundle' ),
				'reason'  => 'Codebox/runtime browser render evidence was not provided.',
			),
			'source_screenshot'        => array(
				'kind'   => 'source_screenshot',
				'reason' => 'Source screenshot was not captured by the runtime.',
			),
			'imported_screenshot'      => array(
				'kind'   => 'imported_screenshot',
				'reason' => 'Imported WordPress screenshot was not captured by the runtime.',
			),
			'visual_diff'              => array(
				'kind'    => 'visual_diff',
				'aliases' => array( 'visual_parity_artifact' ),
				'reason'  => 'Visual diff output was not captured by the runtime.',
			),
			'import_report'            => array(
				'kind'          => 'static-site-importer/import-report',
				'artifact_name' => 'import-report.json',
			),
			'import_validation_result' => array(
				'kind'          => 'static-site-importer/import-validation-result',
				'artifact_name' => 'import-validation-result.json',
			),
			'finding_packets'          => array(
				'kind'          => 'static-site-importer/finding-packets',
				'artifact_name' => 'finding-packets.json',
			),
			'block_validation'         => array(
				'kind'   => 'gutenberg_block_validation',
				'reason' => self::GUTENBERG_SAVE_VALIDATION_REASON,
			),
		);

		$artifacts = array();
		foreach ( $slots as $name => $slot ) {
			$aliases = isset( $slot['aliases'] ) ? $slot['aliases'] : array();
			$ref     = self::durable_artifact_ref( self::provided_visual_parity_artifact_ref( $provided, $name, (string) $slot['kind'], $aliases ) );
			if ( empty( $ref ) && isset( $slot['artifact_name'] ) ) {
				$ref = array(
					'kind'          => (string) $slot['kind'],
					'artifact_name' => (string) $slot['artifact_name'],
				);
			}

			$artifacts[ $name ] = array_merge(
				array(
					'status' => empty( $ref ) ? 'pending' : 'captured',
					'kind'   => (string) $slot['kind'],
				),
				empty( $ref )
					? array(
						'capture_state' => 'not_captured',
						'reason'        => (string) $slot['reason'],
					)
					: array( 'ref' => $ref )
			);
		}

		if ( empty( $artifacts['block_validation']['ref'] ) ) {
			$artifacts['block_validation']['status']                    = 'unverified';
			$artifacts['block_validation']['gutenberg_save_validation'] = 'unverified';
			$artifacts['block_validation']['validation_method']         = 'not_run';
		}

		$missing = array_keys(
			array_filter(
				$artifacts,
				static fn ( array $artifact ): bool => 'captured' !== $artifact['status']
			)
		);

		$metrics = self::visual_parity_metrics( $provided );

		return array_filter(
			array(
				'schema'      => 'static-site-importer/visual-parity-artifacts/v1',
				'status'      => empty( $missing ) ? 'complete' : 'pending',
				'owner'       => 'codebox_runtime',
				'contract'    => 'durable_artifact_refs_only',
				'missing'     => $missing,
				'metrics'     => $metrics,
				'artifacts'   => $artifacts,
				'local_paths' => 'omitted',
				'notes'       => array(
					'Screenshot and diff slots stay pending until Codebox/runtime validation supplies durable artifact refs.',
					'The block_validation slot stays unverified until a JS runtime runs wp.blocks.validateBlock; PHP parse_blocks/serialize_blocks cannot detect a registered save() mismatch.',
					'Reviewer-facing refs use artifact IDs, URLs, or artifact names; local filesystem paths are intentionally omitted.',
				),
			),
			static fn ( mixed $value ): bool => array() !== $value
		);
	}

	/**
	 * Extract visual parity metrics from runtime validation output.
	 *
	 * @param array<string,mixed> $provided Runtime-provided validation artifacts.
	 * @return array<string,mixed>
	 */
	public static function visual_parity_metrics( array $provided ): array {
		$summaries = array();
		if ( isset( $provided['summary'] ) && is_array( $provided['summary'] ) ) {
			$summaries[] = $provided['summary'];
		}
		if ( isset( $provided['codebox_validation']['summary'] ) && is_array( $provided['codebox_validation']['summary'] ) ) {
			$summaries[] = $provided['codebox_validation']['summary'];
		}

		$metrics = array();
		foreach ( $summaries as $summary ) {
			foreach ( array( 'pixel_delta_percent', 'average_delta', 'compared_width', 'compared_height', 'screenshot_artifacts', 'visual_diff_artifacts', 'section_disagreement_count', 'omitted_count', 'compared_page_count' ) as $key ) {
				if ( isset( $summary[ $key ] ) && is_numeric( $summary[ $key ] ) ) {
					$metrics[ $key ] = 0 + $summary[ $key ];
				}
			}
		}

		return $metrics;
	}

	/**
	 * Read a named runtime artifact ref from direct keys or artifact_refs arrays.
	 *
	 * @param array<string,mixed> $provided Runtime-provided artifacts.
	 * @param string              $name     Artifact slot name.
	 * @param string              $kind     Expected artifact kind.
	 * @param array<int,string>   $aliases  Accepted artifact kind aliases.
	 * @return mixed
	 */
	public static function provided_visual_parity_artifact_ref( array $provided, string $name, string $kind, array $aliases = array() ): mixed {
		if ( isset( $provided[ $name ] ) ) {
			return $provided[ $name ];
		}

		$refs = array();
		foreach ( array( 'artifact_refs', 'artifacts' ) as $key ) {
			if ( isset( $provided[ $key ] ) && is_array( $provided[ $key ] ) ) {
				$refs = array_merge( $refs, array_values( $provided[ $key ] ) );
			}
		}

		foreach ( $refs as $ref ) {
			if ( ! is_array( $ref ) ) {
				continue;
			}

			$ref_kind = isset( $ref['kind'] ) && is_scalar( $ref['kind'] ) ? (string) $ref['kind'] : '';
			$ref_role = isset( $ref['role'] ) && is_scalar( $ref['role'] ) ? (string) $ref['role'] : '';
			if ( $name === $ref_role || $kind === $ref_kind || in_array( $ref_kind, $aliases, true ) ) {
				return $ref;
			}
		}

		return null;
	}

	/**
	 * Normalize a runtime artifact reference to durable fields only.
	 *
	 * @param mixed $ref Runtime-provided artifact reference.
	 * @return array<string,string>
	 */
	public static function durable_artifact_ref( mixed $ref ): array {
		if ( is_string( $ref ) && '' !== trim( $ref ) ) {
			$ref = array( filter_var( $ref, FILTER_VALIDATE_URL ) ? 'url' : 'artifact_id' => $ref );
		}
		if ( ! is_array( $ref ) ) {
			return array();
		}

		$durable = array();
		foreach ( array( 'artifact_id', 'id', 'url', 'artifact_name', 'name', 'sha256' ) as $key ) {
			if ( ! isset( $ref[ $key ] ) || ! is_scalar( $ref[ $key ] ) ) {
				continue;
			}

			$value = trim( (string) $ref[ $key ] );
			if ( '' === $value || self::is_local_path_ref( $value ) ) {
				continue;
			}

			$normalized_key             = 'id' === $key ? 'artifact_id' : ( 'name' === $key ? 'artifact_name' : $key );
			$durable[ $normalized_key ] = $value;
		}

		if ( ! isset( $durable['artifact_name'] ) && isset( $ref['path'] ) && is_scalar( $ref['path'] ) ) {
			$path = trim( (string) $ref['path'] );
			if ( '' !== $path && ! self::is_local_path_ref( $path ) ) {
				$durable['artifact_name'] = basename( $path );
			}
		}

		if ( ! empty( $durable ) ) {
			foreach ( array( 'kind', 'role' ) as $key ) {
				if ( ! isset( $ref[ $key ] ) || ! is_scalar( $ref[ $key ] ) ) {
					continue;
				}

				$value = trim( (string) $ref[ $key ] );
				if ( '' !== $value ) {
					$durable[ $key ] = $value;
				}
			}
		}

		return $durable;
	}

	/**
	 * Determine whether a value is a local filesystem path that should not be shared.
	 *
	 * @param string $value Candidate artifact field value.
	 * @return bool
	 */
	public static function is_local_path_ref( string $value ): bool {
		return (bool) preg_match( '#^(?:/|[A-Za-z]:\\\\|file://|~[/\\\\]|(?:\.\.?[/\\\\]))#', $value );
	}

	/**
	 * Build provenance for machine artifacts.
	 *
	 * @param array<string,mixed>|Static_Site_Importer_Import_Report $report Full import report.
	 * @return array<string,mixed>
	 */
	public static function validation_provenance( array|Static_Site_Importer_Import_Report $report ): array {
		$source   = isset( $report['source'] ) && is_array( $report['source'] ) ? $report['source'] : array();
		$compiler = isset( $report['blocks_engine']['website_artifact'] ) && is_array( $report['blocks_engine']['website_artifact'] ) ? $report['blocks_engine']['website_artifact'] : array();

		return array(
			'producer'            => 'static-site-importer',
			'producer_version'    => defined( 'STATIC_SITE_IMPORTER_VERSION' ) ? STATIC_SITE_IMPORTER_VERSION : 'unknown',
			'source'              => $source,
			'compiler_summary'    => isset( $compiler['summary'] ) && is_array( $compiler['summary'] ) ? $compiler['summary'] : array(),
			'compiler_input'      => isset( $compiler['input'] ) && is_array( $compiler['input'] ) ? $compiler['input'] : array(),
			'compiler_provenance' => isset( $compiler['provenance'] ) && is_array( $compiler['provenance'] ) ? $compiler['provenance'] : array(),
		);
	}

	/**
	 * Build import-level reproduction context for machine artifacts.
	 *
	 * @param array<string,mixed>|Static_Site_Importer_Import_Report $report Full import report.
	 * @return array<string,mixed>
	 */
	public static function validation_reproduction_context( array|Static_Site_Importer_Import_Report $report ): array {
		return array(
			'entry_file'       => isset( $report['entry_file'] ) ? (string) $report['entry_file'] : '',
			'theme_slug'       => isset( $report['theme_slug'] ) ? (string) $report['theme_slug'] : '',
			'source_documents' => isset( $report['source_documents'] ) && is_array( $report['source_documents'] ) ? $report['source_documents'] : array(),
			'artifacts'        => self::validation_artifact_refs(),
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
		$severity = isset( $diagnostic['severity'] ) && is_scalar( $diagnostic['severity'] ) ? (string) $diagnostic['severity'] : self::diagnostic_severity( $type );

		return array(
			'schema'               => 'blocks-engine/finding-packet/v1',
			'artifact_type'        => 'FindingPacket',
			'version'              => 1,
			'id'                   => 'finding-' . preg_replace( '/^diag-/', '', $id ),
			'diagnostic_id'        => $id,
			'type'                 => $type,
			'severity'             => $severity,
			'category'             => isset( $diagnostic['category'] ) && is_scalar( $diagnostic['category'] ) ? (string) $diagnostic['category'] : self::diagnostic_category( $type ),
			'loss_class'           => isset( $diagnostic['loss_class'] ) && is_scalar( $diagnostic['loss_class'] ) ? (string) $diagnostic['loss_class'] : Static_Site_Importer_Diagnostic_Loss_Classes::classify( $diagnostic ),
			'diagnostic_class'     => isset( $diagnostic['diagnostic_class'] ) && is_scalar( $diagnostic['diagnostic_class'] ) ? (string) $diagnostic['diagnostic_class'] : Static_Site_Importer_Diagnostic_Loss_Classes::classify( $diagnostic ),
			'repair_class'         => isset( $diagnostic['repair_class'] ) && is_scalar( $diagnostic['repair_class'] ) ? (string) $diagnostic['repair_class'] : self::diagnostic_repair_class( $type ),
			'acceptability'        => isset( $diagnostic['acceptability'] ) && is_scalar( $diagnostic['acceptability'] ) ? (string) $diagnostic['acceptability'] : Static_Site_Importer_Diagnostic_Loss_Classes::acceptability( Static_Site_Importer_Diagnostic_Loss_Classes::classify( $diagnostic ) ),
			'source_diagnostic'    => isset( $diagnostic['source_diagnostic'] ) && is_array( $diagnostic['source_diagnostic'] ) ? $diagnostic['source_diagnostic'] : self::source_diagnostic_identity( $diagnostic, $diagnostic ),
			'owner'                => self::finding_owner( $diagnostic ),
			'routing'              => array(
				'component'              => self::finding_owner( $diagnostic ),
				'stage'                  => isset( $diagnostic['stage'] ) && is_scalar( $diagnostic['stage'] ) ? (string) $diagnostic['stage'] : 'import',
				'suggested_repair_class' => isset( $diagnostic['suggested_repair_class'] ) && is_scalar( $diagnostic['suggested_repair_class'] ) ? (string) $diagnostic['suggested_repair_class'] : self::diagnostic_repair_class( $type ),
				'repair_class'           => isset( $diagnostic['repair_class'] ) && is_scalar( $diagnostic['repair_class'] ) ? (string) $diagnostic['repair_class'] : self::diagnostic_repair_class( $type ),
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
			'provenance'           => self::validation_provenance( $report ),
			'reproduction_context' => array_merge(
				self::validation_reproduction_context( $report ),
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
				'reason_code' => isset( $diagnostic['reason_code'] ) && is_scalar( $diagnostic['reason_code'] ) ? (string) $diagnostic['reason_code'] : self::diagnostic_reason_code( $type, $diagnostic ),
			),
			'expected'             => array(
				'outcome' => self::finding_expected_outcome( $diagnostic ),
			),
			'refs'                 => array_values( self::validation_artifact_refs() ),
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

	/**
	 * Compact semantic parity metrics for import-report summaries.
	 *
	 * @param array<string,mixed>|Static_Site_Importer_Import_Report $report Full import report.
	 * @return array<string,mixed>
	 */
	public static function compact_semantic_parity_summary( array|Static_Site_Importer_Import_Report $report ): array {
		$semantic_parity = isset( $report['blocks_engine']['semantic_parity'] ) && is_array( $report['blocks_engine']['semantic_parity'] ) ? $report['blocks_engine']['semantic_parity'] : array();
		if ( empty( $semantic_parity ) ) {
			return array(
				'status' => (string) ( $report['semantic_fidelity']['status'] ?? 'requires_external_render_check' ),
				'owner'  => (string) ( $report['semantic_fidelity']['gate_owner'] ?? 'benchmark_harness' ),
			);
		}

		return array(
			'status'        => (string) ( $semantic_parity['status'] ?? 'reported' ),
			'owner'         => 'blocks-engine/php-transformer',
			'finding_count' => (int) ( $semantic_parity['finding_count'] ?? 0 ),
			'summary'       => isset( $report['semantic_fidelity']['summary'] ) && is_array( $report['semantic_fidelity']['summary'] ) ? $report['semantic_fidelity']['summary'] : array(),
		);
	}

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
		if ( in_array( $type, array( 'content_loss_abort', 'empty_conversion', 'invalid_block_document', 'commerce_dependency_failure' ), true ) ) {
			return 'error';
		}

		return 'warning';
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

	/**
	 * Summarize compiler evidence for compact import metrics.
	 *
	 * @param array<string,mixed>|Static_Site_Importer_Import_Report $report Full conversion report.
	 * @return array<string,mixed>
	 */
	public static function compact_import_report_compiler_summary( array|Static_Site_Importer_Import_Report $report ): array {
		$compiler = isset( $report['blocks_engine'] ) && is_array( $report['blocks_engine'] ) ? $report['blocks_engine'] : array();
		$plan     = $compiler['plan_summary'] ?? array();
		$summary  = array(
			'available'      => ! empty( $compiler['available'] ) || ! empty( $plan ),
			'fragment_count' => (int) ( $compiler['fragment_count'] ?? 0 ),
		);
		if ( ! empty( $plan ) ) {
			$metrics                   = isset( $plan['quality']['metrics'] ) && is_array( $plan['quality']['metrics'] ) ? $plan['quality']['metrics'] : ( is_array( $plan['quality'] ?? null ) ? $plan['quality'] : array() );
			$summary['plan_available'] = true;
			$summary['page_count']     = (int) ( $plan['page_count'] ?? count( $plan['pages'] ?? array() ) );
			foreach ( array( 'block_count', 'diagnostic_count' ) as $field ) {
				if ( isset( $metrics[ $field ] ) && is_numeric( $metrics[ $field ] ) ) {
					$summary[ $field ] = (int) $metrics[ $field ];
				}
			}
		}

		$website_artifact = isset( $compiler['website_artifact'] ) && is_array( $compiler['website_artifact'] ) ? $compiler['website_artifact'] : array();
		$compiler_summary = isset( $website_artifact['summary'] ) && is_array( $website_artifact['summary'] ) ? $website_artifact['summary'] : array();
		if ( empty( $compiler_summary ) && ! empty( $compiler['fragments'][0]['summary'] ) && is_array( $compiler['fragments'][0]['summary'] ) ) {
			$compiler_summary = $compiler['fragments'][0]['summary'];
		}

		foreach ( array( 'schema', 'status', 'source' ) as $field ) {
			if ( isset( $compiler_summary[ $field ] ) && is_scalar( $compiler_summary[ $field ] ) ) {
				$summary[ $field ] = (string) $compiler_summary[ $field ];
			}
		}

		foreach ( array( 'page_count', 'block_count', 'diagnostic_count' ) as $field ) {
			if ( isset( $compiler_summary[ $field ] ) ) {
				$summary[ $field ] = (int) $compiler_summary[ $field ];
			}
		}

		return $summary;
	}

	/**
	 * Summarize compact diagnostics by severity.
	 *
	 * @param array<int,array<string,mixed>> $diagnostics Normalized diagnostics.
	 * @return array<string,int>
	 */
	public static function compact_import_report_diagnostic_summary( array $diagnostics ): array {
		$summary = array(
			'total'      => 0,
			'error'      => 0,
			'warning'    => 0,
			'notice'     => 0,
			'info'       => 0,
			'loss_class' => Static_Site_Importer_Diagnostic_Loss_Classes::counts( $diagnostics ),
		);

		foreach ( $diagnostics as $diagnostic ) {
			++$summary['total'];
			$severity = isset( $diagnostic['severity'] ) && is_scalar( $diagnostic['severity'] ) ? (string) $diagnostic['severity'] : 'warning';
			if ( ! array_key_exists( $severity, $summary ) ) {
				$severity = 'warning';
			}

			++$summary[ $severity ];
		}

		return $summary;
	}

	/**
	 * Build concise diagnostic summaries for a severity bucket.
	 *
	 * @param array<int,array<string,mixed>> $diagnostics Normalized diagnostics.
	 * @param string                         $severity    Severity to include.
	 * @return array<int,array<string,string>>
	 */
	public static function compact_import_report_diagnostic_summaries_by_severity( array $diagnostics, string $severity ): array {
		$summaries = array();
		foreach ( $diagnostics as $diagnostic ) {
			$diagnostic_severity = isset( $diagnostic['severity'] ) && is_scalar( $diagnostic['severity'] ) ? (string) $diagnostic['severity'] : 'warning';
			if ( $severity !== $diagnostic_severity ) {
				continue;
			}

			$summaries[] = array(
				'id'         => isset( $diagnostic['id'] ) && is_scalar( $diagnostic['id'] ) ? (string) $diagnostic['id'] : '',
				'type'       => isset( $diagnostic['type'] ) && is_scalar( $diagnostic['type'] ) ? (string) $diagnostic['type'] : 'static_site_importer_diagnostic',
				'loss_class' => isset( $diagnostic['loss_class'] ) && is_scalar( $diagnostic['loss_class'] ) ? (string) $diagnostic['loss_class'] : Static_Site_Importer_Diagnostic_Loss_Classes::classify( $diagnostic ),
				'source'     => self::diagnostic_summary_source( $diagnostic ),
				'message'    => self::diagnostic_summary_message( $diagnostic ),
			);

			if ( count( $summaries ) >= 10 ) {
				break;
			}
		}

		return $summaries;
	}

	/**
	 * Resolve a concise diagnostic source label.
	 *
	 * @param array<string,mixed> $diagnostic Normalized diagnostic.
	 * @return string
	 */
	public static function diagnostic_summary_source( array $diagnostic ): string {
		foreach ( array( 'source_path', 'source' ) as $field ) {
			if ( isset( $diagnostic[ $field ] ) && is_scalar( $diagnostic[ $field ] ) ) {
				return (string) $diagnostic[ $field ];
			}
		}

		return '';
	}

	/**
	 * Resolve a concise diagnostic message.
	 *
	 * @param array<string,mixed> $diagnostic Normalized diagnostic.
	 * @return string
	 */
	public static function diagnostic_summary_message( array $diagnostic ): string {
		foreach ( array( 'message', 'reason', 'excerpt', 'error_message', 'html_excerpt' ) as $field ) {
			if ( isset( $diagnostic[ $field ] ) && is_scalar( $diagnostic[ $field ] ) && '' !== trim( (string) $diagnostic[ $field ] ) ) {
				return Static_Site_Importer_Report_Diagnostics::diagnostic_excerpt( (string) $diagnostic[ $field ] );
			}
		}

		return isset( $diagnostic['type'] ) && is_scalar( $diagnostic['type'] ) ? (string) $diagnostic['type'] : 'static_site_importer_diagnostic';
	}

	/** Rows kept in the compact summary's `diagnostics` list. */
	public const COMPACT_DIAGNOSTIC_LIMIT = 50;

	/**
	 * Keep summary diagnostics compact while preserving repair-agent evidence.
	 *
	 * At most {@see COMPACT_DIAGNOSTIC_LIMIT} rows are kept. When there are
	 * more, rows are retained by acceptability tier so losses are never crowded
	 * out by informational rows: imported-output defects first, then accepted
	 * reported losses, then acceptable conversions and preservations, in report
	 * order within each tier. Retained rows are emitted in report order.
	 *
	 * @param array<int,array<string,mixed>> $diagnostics Normalized diagnostics.
	 * @return array<int,array<string,mixed>> Compact diagnostics for validation harnesses.
	 */
	public static function compact_import_report_diagnostics( array $diagnostics ): array {
		$fields = array(
			'id',
			'code',
			'type',
			'severity',
			'category',
			'loss_class',
			'diagnostic_class',
			'unit',
			'owning_layer',
			'acceptability',
			'reason_code',
			'location',
			'url',
			'path',
			'value',
			'metrics',
			'suggested_repair_class',
			'repair_class',
			'repair_bucket',
			'group_key',
			// Context is already bounded by the compiler diagnostic contract. Keep it
			// ahead of optional evidence so terminal receipt projection retains it.
			'context',
			'source_diagnostic',
			'source_path',
			'source',
			'selector',
			'script_path',
			'excerpt',
			'source_snippet',
			'source_html_preview',
			'observed_output',
			'emitted_block_preview',
			'observed_block_name',
			'block_name',
			'block_path',
			'engine',
			'stage',
			'reason',
			'message',
			'removed_header_blocks',
			'removed_footer_blocks',
			'matched_header_template_part',
			'matched_footer_template_part',
			'preserved_local_header_count',
			'preserved_local_footer_count',
			'tag_name',
			'element',
			'html_excerpt',
			'diagnostic_code',
			'runtime_mapped',
			'provider_mapped',
			'runtime_carried',
			'mapped_provider',
			'form_receipt_losses',
			'form_receipt_unaccepted_losses',
		);

		$compact = array();
		foreach ( self::compact_diagnostic_selection( $diagnostics ) as $diagnostic ) {
			$diagnostic = self::with_matrix_diagnostic_aliases( $diagnostic );
			$row        = array();
			foreach ( $fields as $field ) {
				if ( ! array_key_exists( $field, $diagnostic ) || null === $diagnostic[ $field ] || '' === $diagnostic[ $field ] || array() === $diagnostic[ $field ] ) {
					continue;
				}

				$row[ $field ] = $diagnostic[ $field ];
			}

			if ( ! empty( $row ) ) {
				$compact[] = $row;
			}
		}

		return $compact;
	}

	/**
	 * Select the rows the compact summary keeps, in report order.
	 *
	 * @param array<int,array<string,mixed>> $diagnostics Normalized diagnostics.
	 * @return array<int,array<string,mixed>>
	 */
	private static function compact_diagnostic_selection( array $diagnostics ): array {
		$diagnostics = array_values( array_filter( $diagnostics, 'is_array' ) );
		if ( count( $diagnostics ) <= self::COMPACT_DIAGNOSTIC_LIMIT ) {
			return $diagnostics;
		}

		$tiers = array(
			Static_Site_Importer_Diagnostic_Loss_Classes::UNACCEPTABLE_IMPORTED_OUTPUT_DEFECT => 0,
			Static_Site_Importer_Diagnostic_Loss_Classes::ACCEPTED_REPORTED_LOSS => 1,
		);

		$ranked = array();
		foreach ( $diagnostics as $index => $diagnostic ) {
			$class    = isset( $diagnostic['loss_class'] ) && is_scalar( $diagnostic['loss_class'] ) ? (string) $diagnostic['loss_class'] : Static_Site_Importer_Diagnostic_Loss_Classes::classify( $diagnostic );
			$ranked[] = array( $tiers[ Static_Site_Importer_Diagnostic_Loss_Classes::acceptability( $class ) ] ?? 2, $index );
		}
		sort( $ranked );
		$kept = array_column( array_slice( $ranked, 0, self::COMPACT_DIAGNOSTIC_LIMIT ), 1 );
		sort( $kept );

		return array_map( static fn( int $index ): array => $diagnostics[ $index ], $kept );
	}

	/**
	 * Add generic aliases consumed by fixture-matrix grouping without changing source ownership.
	 *
	 * @param array<string,mixed> $diagnostic Normalized diagnostic.
	 * @return array<string,mixed>
	 */
	public static function with_matrix_diagnostic_aliases( array $diagnostic ): array {
		if ( empty( $diagnostic['source_snippet'] ) ) {
			foreach ( array( 'source_html_preview', 'html_excerpt', 'excerpt' ) as $field ) {
				if ( isset( $diagnostic[ $field ] ) && is_scalar( $diagnostic[ $field ] ) && '' !== trim( (string) $diagnostic[ $field ] ) ) {
					$diagnostic['source_snippet'] = (string) $diagnostic[ $field ];
					break;
				}
			}
		}
		if ( empty( $diagnostic['observed_output'] ) && isset( $diagnostic['emitted_block_preview'] ) && is_scalar( $diagnostic['emitted_block_preview'] ) ) {
			$diagnostic['observed_output'] = (string) $diagnostic['emitted_block_preview'];
		}
		if ( empty( $diagnostic['observed_block_name'] ) && isset( $diagnostic['block_name'] ) && is_scalar( $diagnostic['block_name'] ) ) {
			$diagnostic['observed_block_name'] = (string) $diagnostic['block_name'];
		}

		return $diagnostic;
	}
}
