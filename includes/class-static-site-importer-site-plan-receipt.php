<?php
/**
 * Composes materialization receipts from prepared and persisted plan state.
 *
 * @package StaticSiteImporter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Static_Site_Importer_Quality_Budget_Admission' ) ) {
	require_once __DIR__ . '/class-static-site-importer-quality-budget-admission.php';
}
if ( ! class_exists( 'Static_Site_Importer_Public_Error_Projection' ) ) {
	require_once __DIR__ . '/class-static-site-importer-public-error-projection.php';
}

/** Projects stable materialization receipts without performing writes. */
final class Static_Site_Importer_Site_Plan_Receipt {
	public const RECEIPT_SCHEMA           = 'static-site-importer/materialization-receipt/v2';
	public const ENTITY_ROLLBACK_CONTRACT = 'static-site-importer/entity-rollback/v1';
	private const BLOCK_PROVENANCE_LIMIT  = 50;

	/** Public source-resource to destination mapping, including reused attachments. */
	private static function image_assets( array $state ): array {
		$records = array();
		foreach ( $state['plan']['assets'] ?? array() as $asset ) {
			$record      = $state['args']['image_asset_records'][ $asset['source_path'] ] ?? null;
			$destination = $state['resolved']['resolution']['attachment_resolutions'][ $asset['token'] ] ?? null;
			if ( ! is_array( $record ) || ! is_array( $destination ) ) {
				continue;
			}
			$records[ $record['original']['source_url'] ] = array_merge(
				$record,
				array(
					'destination' => array(
						'attachment_id' => $destination['id'],
						'url'           => $destination['url'],
					),
				)
			);
		}
		return array_values( $records );
	}

	/** Preserve typed preflight diagnostics without claiming filesystem mutation. */
	public static function rejected_receipt_from_error( array $state, WP_Error $error ): array {
		unset( $state['preflight_error'] );
		$state = self::with_error_diagnostics( $state, $error );
		return self::receipt( 'rejected', $state );
	}

	/**
	 * Record a failure's reason and the typed diagnostics its error carries.
	 *
	 * @param array<string,mixed> $state
	 * @return array<string,mixed>
	 */
	public static function with_error_diagnostics( array $state, WP_Error $error ): array {
		$state['diagnostics'][]  = array( 'reason_code' => $error->get_error_code() );
		$state['failure_reason'] = $error->get_error_code();
		$public_message_codes    = array(
			'post_conflict',
			'theme_ownership_conflict',
			'static_site_importer_font_materialization_producer_contract_invalid',
			'static_site_importer_font_materialization_producer_stylesheet_digest_mismatch',
			'static_site_importer_font_materialization_producer_font_digest_mismatch',
		);
		if ( in_array( $error->get_error_code(), $public_message_codes, true ) ) {
			$state['failure_message'] = $error->get_error_message();
		}
		$data = $error->get_error_data();
		if ( is_array( $data ) ) {
			$diagnostics = is_array( $data['diagnostics'] ?? null ) ? $data['diagnostics'] : $data;
			$diagnostics = 'static_site_importer_entity_materialization_failed' === $error->get_error_code() ? Static_Site_Importer_Public_Error_Projection::project_public_diagnostics( $diagnostics ) : $diagnostics;
			foreach ( $diagnostics as $diagnostic ) {
				if ( ! is_array( $diagnostic ) ) {
					continue;
				}
				$reason = (string) ( $diagnostic['reason_code'] ?? $diagnostic['reason'] ?? $diagnostic['code'] ?? '' );
				if ( '' !== $reason ) {
					$state['diagnostics'][] = array_merge( $diagnostic, array( 'reason_code' => $reason ) );
				}
			}
		}
		return $state;
	}

	/** @param array<string,mixed> $state @return array<string,mixed> */
	public static function receipt( string $status, array $state ): array {
		unset( $state['font_overlay'], $state['viewport_metadata'], $state['internal_link_overlay'], $state['provider_layout_overlay_writes'], $state['composed_theme_writes'], $state['preflight_error'] );
		$plan                   = $state['plan'];
		$resolved_plan          = $state['resolved'] ?? $plan;
		$materialized_pages     = array();
		$block_provenance       = array();
		$block_provenance_count = 0;
		$written_sources        = array_fill_keys( array_filter( array_column( $state['applied']['posts'] ?? array(), 'source_path' ), 'is_string' ), true );
		$receipt_pages          = $resolved_plan['pages'] ?? array();
		foreach ( $receipt_pages as &$page ) {
			if ( isset( $written_sources[ $page['source_path'] ] ) ) {
				$materialized_markup = (string) ( $page['materialized_block_markup'] ?? $page['resolved_block_markup'] ?? '' );
				++$block_provenance_count;
				if ( count( $block_provenance ) < self::BLOCK_PROVENANCE_LIMIT ) {
					$block_provenance[] = self::block_provenance( $page, $materialized_markup );
				}
				if ( isset( $page['materialized_block_markup'] ) ) {
					$materialized_pages[ $page['source_path'] ] = array(
						'block_markup' => $page['materialized_block_markup'],
						'content_hash' => hash( 'sha256', $page['materialized_block_markup'] ),
					);
				}
			}
			if ( isset( $page['materialized_block_markup'] ) ) {
				unset( $page['materialized_block_markup'] );
			}
		}
		unset( $page );
		$resolved_plan['pages'] = $receipt_pages;
		$errors                 = array();
		$pages                  = isset( $state['source_ids'] ) && is_array( $state['source_ids'] ) ? $state['source_ids'] : array();
		if ( isset( $state['failure_reason'] ) && is_string( $state['failure_reason'] ) && '' !== $state['failure_reason'] ) {
			$errors[] = array(
				'code'    => $state['failure_reason'],
				'message' => $state['failure_message'] ?? ( class_exists( 'Static_Site_Importer_Public_Error_Projection' ) ? Static_Site_Importer_Public_Error_Projection::project_public_error_message( $state['failure_reason'] ) : 'Materialization failed.' ),
			);
		}
		$skipped = $state['skipped'];
		foreach ( $skipped as &$row ) {
			$path = $state['native_archive_routes'][ $row['reason'] ?? '' ][ $row['source_path'] ?? '' ] ?? null;
			if ( null !== $path ) {
				$row['wordpress_route'] = $path;
			}
		}
		unset( $row );
		$receipt = array(
			'media'                     => $state['deferred_media'] ?? array(),
			'schema'                    => self::RECEIPT_SCHEMA,
			'rollback_contract'         => self::ENTITY_ROLLBACK_CONTRACT,
			'status'                    => $status,
			'plan_identity'             => $state['plan_identity'],
			'receipt_instance_id'       => self::valid_receipt_instance_id( $state['receipt_instance_id'] ?? null ) ? $state['receipt_instance_id'] : self::receipt_instance_id(),
			'plan'                      => $resolved_plan,
			'pages'                     => class_exists( 'Static_Site_Importer_Page_Choices' ) ? Static_Site_Importer_Page_Choices::rows( $receipt_pages ) : array(),
			'page_choices'              => array_intersect_key( $state['args'] ?? array(), array_flip( array( 'pages', 'page_routes', 'post_status', 'navigation' ) ) ),
			'theme'                     => $state['theme'] ?? array(),
			'destination'               => $state['destination'] ?? array(),
			'applied'                   => array( 'comment_entities' => $state['applied']['comment_entities'] ?? array() ),
			'completed'                 => array(
				'pages'                      => $pages,
				'unresolved_link_targets'    => array_values( $state['applied']['unresolved_link_targets'] ?? array() ),
				'navigation_entities'        => $state['applied']['navigation_entities'] ?? array(),
				'synced_patterns'            => $state['applied']['synced_patterns'] ?? array(),
				'taxonomy_entities'          => $state['applied']['taxonomy_entities'] ?? array(),
				'author_entities'            => $state['applied']['author_entities'] ?? array(),
				'comment_entities'           => $state['applied']['comment_entities'] ?? array(),
				'files'                      => $state['applied']['files'],
				'operations'                 => $state['applied']['operations'],
				'site_identity'              => $state['applied']['site_identity'] ?? array( 'status' => 'not_applied' ),
				'consent_banner'             => $state['applied']['consent_banner'] ?? array(),
				'site_language'              => $state['applied']['site_language'] ?? array( 'status' => 'not_requested' ),
				'route_languages'            => $state['applied']['route_languages'] ?? array(
					'status' => 'not_requested',
					'routes' => array(),
				),
				'image_assets'               => self::image_assets( $state ),
				// Images the Media Library refused, kept at their theme destination.
				'media_library_findings'     => array_values( $state['media_library_unavailable'] ?? array() ),
				'runtime_declarations'       => $state['applied']['runtime_declarations'] ?? array( 'asset_publications' => array() ),
				'font_materialization'       => $state['applied']['font_materialization'] ?? array(
					'status'      => 'not_requested',
					'files'       => array(),
					'diagnostics' => array(),
				),
				'viewport_metadata'          => $state['applied']['viewport_metadata'] ?? array(
					'status'      => 'not_requested',
					'diagnostics' => array(),
				),
				'internal_links'             => $state['applied']['internal_links'] ?? array(
					'status' => 'not_requested',
					'files'  => array(),
				),
				'provider_layout_overlays'   => $state['applied']['provider_layout_overlays'] ?? array(
					'status' => 'not_requested',
					'files'  => array(),
				),
				'navigation'                 => $state['applied']['navigation'] ?? array(),
				'global_styles'              => $state['applied']['global_styles'] ?? array( 'status' => 'not_requested' ),
				'runtime_policy'             => array(
					'disable_smilies'            => array(
						'requested' => isset( $state['args']['disable_smilies'] ) ? (bool) $state['args']['disable_smilies'] : true,
						'applied'   => isset( $state['applied']['runtime_policy']['disable_smilies'] ) && true === $state['applied']['runtime_policy']['disable_smilies'],
					),
					'disable_engagement_buttons' => array(
						'requested' => isset( $state['args']['disable_engagement_buttons'] ) ? (bool) $state['args']['disable_engagement_buttons'] : true,
						'applied'   => ! empty( $state['applied']['runtime_policy']['disable_engagement_buttons'] ),
					),
					'remove_default_content'     => array(
						'requested' => isset( $state['args']['remove_default_content'] ) ? (bool) $state['args']['remove_default_content'] : true,
						'report'    => $state['applied']['runtime_policy']['remove_default_content'] ?? array( 'status' => 'not_applied' ),
					),
				),
				'materialized_pages'         => $materialized_pages,
				'block_provenance'           => $block_provenance,
				'block_provenance_count'     => $block_provenance_count,
				'block_provenance_truncated' => $block_provenance_count > count( $block_provenance ),
				'declaration_ids'            => array_keys( $state['applied']['runtime_declarations']['asset_publications'] ?? array() ),
			),
			'reconciliation_identities' => array_merge( array_column( $plan['pages'] ?? array(), 'reconciliation_identity' ), array_column( $plan['writes'] ?? array(), 'reconciliation_identity' ), array_column( $plan['runtime_declarations'] ?? array(), 'reconciliation_identity' ) ),
			'wordpress'                 => $state['applied']['posts'],
			'generated_files'           => $state['applied']['files'],
			'operations'                => $state['applied']['operations'],
			'skipped_targets'           => $skipped,
			'existing_matches'          => $state['existing_matches'],
			'rollback'                  => array(
				'status'   => ! empty( $state['rollback']['partial'] ) ? 'partial' : ( ! empty( $state['rollback']['done'] ) ? 'rolled_back' : 'not_requested' ),
				'failures' => array_slice( is_array( $state['rollback']['failures'] ?? null ) ? $state['rollback']['failures'] : array(), 0, 32 ),
			),
			'preparation'               => $state['preparation'] ?? array(),
			'editability_report'        => $state['editability_report'] ?? array(
				'schema' => 'static-site-importer/editability-report-admission/v1',
				'status' => 'not_checked',
			),
			'quality_budget_admission'  => $state['quality_budget_admission'] ?? Static_Site_Importer_Quality_Budget_Admission::evaluate( $plan, $resolved_plan, $state['args'] ?? array(), array(), Static_Site_Importer_Quality_Budget_Admission::applied_entity_bindings( $state ) ),
			'diagnostics'               => $state['diagnostics'],
			'errors'                    => $errors,
			'theme_materialization'     => $state['theme_materialization'] ?? self::strategy_evidence( $state['args'] ?? array() ),
		);
		if ( isset( $state['route_content_evidence'] ) ) {
			$receipt['route_content_evidence'] = $state['route_content_evidence'];
		}
		$receipt['quality_budget_admission']['mechanical_status'] = 'completed' === $status ? 'completed' : $status;
		// Reported next to the editability decision; absent when Blocks Engine derived none.
		if ( is_array( $state['design_system'] ?? null ) && array() !== $state['design_system'] ) {
			$receipt['design_system']         = $state['design_system'];
			$receipt['design_system_summary'] = self::design_system_summary( $state['design_system'] );
		}
		if ( ! empty( $state['args']['defer_materialization_commit'] ) && 'completed' === $status ) {
			$receipt['transaction'] = (object) array( 'state' => $state );
		}
		return $receipt;
	}

	/**
	 * One line naming the palette, heading and body fonts, preset share, restyle
	 * coverage and generated-to-source CSS ratio of a Blocks Engine design system.
	 *
	 * @param array<string,mixed> $design_system Blocks Engine `theme.design_system`.
	 */
	public static function design_system_summary( array $design_system ): string {
		$metrics = is_array( $design_system['metrics'] ?? null ) ? $design_system['metrics'] : array();
		$palette = array();
		foreach ( is_array( $design_system['palette'] ?? null ) ? $design_system['palette'] : array() as $color ) {
			if ( is_array( $color ) && is_scalar( $color['slug'] ?? null ) && is_scalar( $color['color'] ?? null ) ) {
				$palette[] = $color['slug'] . ' ' . $color['color'];
			}
		}
		$fonts = array();
		foreach ( is_array( $design_system['font_families'] ?? null ) ? $design_system['font_families'] : array() as $family ) {
			$role = is_array( $family ) ? (string) ( $family['role'] ?? $family['slug'] ?? '' ) : '';
			if ( in_array( $role, array( 'heading', 'body' ), true ) && ! isset( $fonts[ $role ] ) ) {
				$fonts[ $role ] = (string) ( $family['name'] ?? $family['font_family'] ?? '' );
			}
		}
		$value = static fn( mixed $metric ): string => is_numeric( $metric ) ? (string) $metric : 'n/a';
		$parts = array();
		if ( array() !== $palette ) {
			$parts[] = 'palette ' . implode( ', ', array_slice( $palette, 0, 8 ) ) . ( count( $palette ) > 8 ? ' (+' . ( count( $palette ) - 8 ) . ')' : '' );
		}
		if ( array() !== $fonts ) {
			// One family serving both roles is reported as `body` only by Blocks Engine.
			$parts[] = 'heading ' . ( $fonts['heading'] ?? $fonts['body'] ) . ', body ' . ( $fonts['body'] ?? $fonts['heading'] );
		}
		$parts[] = 'preset_share ' . $value( $metrics['preset_share'] ?? null );
		$parts[] = 'restyle_coverage ' . $value( $metrics['restyle_coverage'] ?? null );
		$parts[] = 'css ratio ' . $value( $metrics['generated_to_source_css_ratio'] ?? null );
		return 'Design system: ' . implode( '; ', $parts );
	}

	/** Generate a server-side receipt identity that cannot be inferred from the plan. */
	public static function receipt_instance_id(): string {
		return bin2hex( random_bytes( 32 ) );
	}

	/** Validate the persistent receipt identity across deferred materialization phases. */
	public static function valid_receipt_instance_id( mixed $id ): bool {
		return is_string( $id ) && 1 === preg_match( '/^[a-f0-9]{64}$/', $id );
	}

	/** @return array<string,mixed> */
	public static function strategy_evidence( array $args ): array {
		$strategy = Static_Site_Importer_Theme_Materialization_Strategy::normalize( $args );
		if ( is_wp_error( $strategy ) ) {
			return array(
				'schema'      => 'static-site-importer/theme-materialization-evidence/v1',
				'status'      => 'invalid',
				'reason_code' => $strategy->get_error_code(),
			);
		}
		if ( Static_Site_Importer_Theme_Materialization_Strategy::CLASSIC === $strategy['strategy'] && is_array( $args['classic_theme_projection'] ?? null ) ) {
			$strategy['evidence']['status']            = 'source_artifact_projection';
			$strategy['evidence']['projection_schema'] = $args['classic_theme_projection']['schema'] ?? '';
		}
		return $strategy['evidence'];
	}

	/**
	 * Record bounded stage evidence for one WordPress page without retaining markup.
	 *
	 * @param array<string,mixed> $page              Resolved compiler page.
	 * @param string              $materialized_markup WordPress post-content markup.
	 * @return array<string,mixed>
	 */
	public static function block_provenance( array $page, string $materialized_markup ): array {
		$resolved_markup   = (string) ( $page['resolved_block_markup'] ?? '' );
		$resolved_evidence = self::bounded_block_markup_evidence( $resolved_markup );
		$stages            = array(
			array(
				'stage'  => 'blocks-engine/wordpress-site-plan-resolver',
				'output' => $resolved_evidence,
			),
		);
		if ( $resolved_markup !== $materialized_markup ) {
			$stages[] = array(
				'stage'        => 'static-site-importer/runtime-entity-bindings',
				'input_sha256' => $resolved_evidence['sha256'],
				'output'       => self::bounded_block_markup_evidence( $materialized_markup ),
			);
		}

		return array(
			// This mirrors the page meta provenance written during materialization.
			'source' => array(
				'schema'                  => 'static-site-importer/page-provenance/v1',
				'source_path'             => (string) ( $page['source_path'] ?? '' ),
				'reconciliation_identity' => (string) ( $page['reconciliation_identity'] ?? '' ),
			),
			'stages' => $stages,
		);
	}

	/** @return array{sha256:string,bytes:int} */
	public static function bounded_block_markup_evidence( string $markup ): array {
		return array(
			'sha256' => hash( 'sha256', $markup ),
			'bytes'  => strlen( $markup ),
		);
	}
}
