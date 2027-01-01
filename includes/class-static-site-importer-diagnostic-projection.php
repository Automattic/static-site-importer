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
if ( ! class_exists( 'Static_Site_Importer_Quality_Gates' ) ) {
	require_once __DIR__ . '/class-static-site-importer-quality-gates.php';
}
if ( ! class_exists( 'Static_Site_Importer_Diagnostic_Normalizer' ) ) {
	require_once __DIR__ . '/class-static-site-importer-diagnostic-normalizer.php';
}
if ( ! class_exists( 'Static_Site_Importer_Finding_Packets' ) ) {
	require_once __DIR__ . '/class-static-site-importer-finding-packets.php';
}
if ( ! class_exists( 'Static_Site_Importer_Client_Script_Policy_Report' ) ) {
	require_once __DIR__ . '/class-static-site-importer-client-script-policy-report.php';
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
	 * Report what a completed provider binding could not carry.
	 *
	 * A provider that replaced a source region with its native block records
	 * each source unit the native block has no counterpart for (for example a
	 * direct-checkout button beside the cart action). Only a persisted binding
	 * reports: a binding that did not complete left the source markup in place.
	 *
	 * @param array<string,mixed> $receipt Materialization receipt.
	 * @return array<int,array<string,mixed>>
	 */
	public static function completed_entity_binding_losses( array $receipt ): array {
		$diagnostics = array();
		foreach ( $receipt['completed']['runtime_declarations']['entity_bindings'] ?? array() as $binding ) {
			if ( ! is_array( $binding ) || 'completed' !== ( $binding['status'] ?? null ) ) {
				continue;
			}
			foreach ( is_array( $binding['losses'] ?? null ) ? $binding['losses'] : array() as $loss ) {
				if ( ! is_array( $loss ) || ! is_string( $loss['code'] ?? null ) || '' === $loss['code'] ) {
					continue;
				}
				$source_path   = (string) ( $binding['source_path'] ?? '' );
				$provider      = (string) ( $binding['provider'] ?? '' );
				$label         = is_scalar( $loss['label'] ?? null ) ? (string) $loss['label'] : '';
				$diagnostics[] = Static_Site_Importer_Diagnostic_Loss_Classes::reown_reported_loss(
					array_merge(
						$loss,
						array(
							'id'          => 'provider-binding-loss-' . hash( 'sha256', (string) ( $binding['reconciliation_identity'] ?? '' ) . "\n" . $loss['code'] . "\n" . (string) ( $loss['control_index'] ?? '' ) ),
							'type'        => 'static-site-importer',
							'severity'    => 'warning',
							'stage'       => 'entity_materialization',
							'provider'    => $provider,
							'role'        => (string) ( $binding['role'] ?? '' ),
							'source_path' => $source_path,
							'selector'    => (string) ( $binding['selector'] ?? '' ),
							'message'     => ( '' !== $provider ? $provider : 'The provider' ) . ' replaced a source region in ' . $source_path . ' without ' . ( '' !== $label ? 'the "' . $label . '" control' : 'one source control' ) . ', which its native block has no counterpart for (' . $loss['code'] . ').',
						)
					)
				);
			}
		}
		return $diagnostics;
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
		$report['finding_packets']          = Static_Site_Importer_Finding_Packets::finding_packets( $report );
		$report['import_validation_result'] = self::import_validation_result( $report, $quality );
		$report['owner_handoff_evidence']   = Static_Site_Importer_Owner_Handoff_Evidence::compose_from_import( $report, $quality );
		$handoff                            = $report['owner_handoff_evidence'];
		$handoff['report_card']            .= Static_Site_Importer_Block_Theme_Scorecard::report_card_rows( $report['block_theme_scorecard'] );
		$handoff['report_card']             = isset( $report['commerce_scorecard'] ) && is_array( $report['commerce_scorecard'] ) && array() !== $report['commerce_scorecard'] ? Static_Site_Importer_Entity_Materializer_Registry::filter( 'commerce_scorecard_report_card', $handoff['report_card'], $report['commerce_scorecard'] ) : $handoff['report_card'];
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
			'failure_reasons'          => $summary['failure_reasons'],
			'quality_errors'           => $summary['quality_errors'],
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

		// Keep specific findings first in the bounded response. Repeating the same
		// advice for every page consumes the shared budget before diagnostics.
		$page_checks = array();
		foreach ( $diagnostics as $index => $row ) {
			if ( 'source_interactivity_unreproduced' === ( $row['type'] ?? null ) ) {
				$page_checks[] = $row;
				unset( $diagnostics[ $index ] );
			}
		}
		$warnings = $diagnostics;
		if ( $page_checks ) {
			$diagnostics = array_merge( $diagnostics, $page_checks );
			$check       = $page_checks[0];
			if ( count( $page_checks ) > 1 ) {
				$check['message'] = sprintf( 'Check interactions on %d pages before publishing. See the full import report for all affected pages.', count( $page_checks ) );
			}
			$warnings[] = $check;
		}

		$reasons     = is_array( $quality['failure_reasons'] ?? null ) ? array_values( $quality['failure_reasons'] ) : array();
		$page_impact = Static_Site_Importer_Diagnostic_Loss_Classes::page_impact_counts( $diagnostics, $source_documents );
		$summary     = array(
			'schema'                                  => 'static-site-importer/import-metrics/v1',
			'version'                                 => 1,
			'report_version'                          => (int) ( $report['version'] ?? 0 ),
			'status'                                  => ! empty( $quality['fail_import'] ) ? 'failed' : 'completed',
			'theme_slug'                              => isset( $report['theme_slug'] ) ? (string) $report['theme_slug'] : '',
			'entry_file'                              => isset( $report['entry_file'] ) ? (string) $report['entry_file'] : '',
			'compiler'                                => self::compact_import_report_compiler_summary( $report ),
			'quality_pass'                            => ! empty( $quality['pass'] ),
			'fail_import'                             => ! empty( $quality['fail_import'] ),
			'failure_reasons'                         => $reasons,
			'quality_errors'                          => Static_Site_Importer_Quality_Gates::error_reasons( $reasons ),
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
			'removed_script_count'                    => Static_Site_Importer_Client_Script_Policy_Report::removed_script_count( $report['client_script_policy'] ?? null ),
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
			'affected_page_count'                     => $page_impact['affected_page_count'],
			'unattributed_loss_count'                 => $page_impact['unattributed_loss_count'],
			'warning_summaries'                       => self::compact_import_report_diagnostic_summaries_by_severity( $warnings, 'warning' ),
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
		// A commerce import's scorecard, summarized by the integration that measures it.
		$summarize          = isset( $report['commerce_scorecard'] ) && is_array( $report['commerce_scorecard'] ) && array() !== $report['commerce_scorecard']
			? Static_Site_Importer_Entity_Materializer_Registry::operation( 'commerce_scorecard_summary' )
			: null;
		$commerce_scorecard = null === $summarize ? null : $summarize( array(), $report['commerce_scorecard'] );
		if ( is_array( $commerce_scorecard ) && array() !== $commerce_scorecard ) {
			$summary['commerce_scorecard'] = $commerce_scorecard;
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
			'advice',
			'source_paths',
			'texts',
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
