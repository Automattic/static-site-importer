<?php
/**
 * Computes public receipt projections without touching materialized state.
 *
 * Theme_Generator owns the transaction boundaries around these projections.
 *
 * @package StaticSiteImporter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Static_Site_Importer_Entity_Materializer_Registry' ) ) {
	require_once __DIR__ . '/class-static-site-importer-entity-materializer-registry.php';
}

if ( ! class_exists( 'Static_Site_Importer_Compiler_Diagnostic_Normalizer' ) ) {
	require_once __DIR__ . '/class-static-site-importer-compiler-diagnostic-normalizer.php';
}
if ( ! class_exists( 'Static_Site_Importer_Client_Script_Policy_Report' ) ) {
	require_once __DIR__ . '/class-static-site-importer-client-script-policy-report.php';
}
if ( ! class_exists( 'Static_Site_Importer_Route_Head_Metadata' ) ) {
	require_once __DIR__ . '/class-static-site-importer-route-head-metadata.php';
}
if ( ! class_exists( 'Static_Site_Importer_Theme_Hygiene' ) ) {
	require_once __DIR__ . '/class-static-site-importer-theme-hygiene.php';
}

class Static_Site_Importer_Receipt_Projection {
	/** Project compiler gap rows into stable materialization diagnostics. */
	public static function project_gutenberg_gaps( array $gaps, string $materialization_status = 'not_materialized' ): array {
		$projected = array();
		foreach ( $gaps as $index => $gap ) {
			if ( ! is_array( $gap ) ) {
				continue;
			}
			$row = array(
				'id'                     => isset( $gap['id'] ) && is_scalar( $gap['id'] ) ? (string) $gap['id'] : 'gutenberg-gap-' . ( $index + 1 ),
				'type'                   => 'gutenberg_gap',
				'code'                   => 'gutenberg_gap',
				'materialization_status' => $materialization_status,
			);
			foreach ( array( 'block_name', 'source_path', 'path', 'message', 'reason_code' ) as $field ) {
				if ( isset( $gap[ $field ] ) && is_scalar( $gap[ $field ] ) ) {
					$row[ $field ] = (string) $gap[ $field ];
				}
			}
			if ( isset( $gap['references'] ) && is_array( $gap['references'] ) ) {
				$row['references'] = $gap['references'];
			}
			$projected[] = $row;
		}

		return $projected;
	}

	/** Compose the report and source-of-truth manifest before reconciliation. */
	public static function compose( array $receipt, array $args, array $lifecycle, array $dependencies, array $entities, string $import_run_id, array $transformer_provenance, array $build ): array {
		$plan        = $receipt['plan'];
		$theme       = $receipt['theme'];
		$diagnostics = Static_Site_Importer_Route_Head_Metadata::reword_handled_diagnostics(
			Static_Site_Importer_Diagnostic_Projection::after_completed_entity_bindings(
				array_merge(
					array_map(
						static fn( $diagnostic ) => is_array( $diagnostic ) ? Static_Site_Importer_Diagnostic_Loss_Classes::reown_reported_loss( $diagnostic ) : $diagnostic,
						is_array( $plan['diagnostics'] ?? null ) ? $plan['diagnostics'] : array()
					),
					Static_Site_Importer_Compiler_Diagnostic_Normalizer::normalize( is_array( $args['compiler_diagnostics'] ?? null ) ? $args['compiler_diagnostics'] : array() )
				),
				$receipt
			),
			$receipt
		);
		if ( ! empty( $args['compiler_options'] ) && is_array( $args['compiler_options'] ) ) {
			$diagnostics[] = array(
				'code'    => 'static_site_importer_compiler_options_ignored',
				'type'    => 'static-site-importer',
				'message' => 'The compiler_options import argument is accepted for backward compatibility but is no longer honored because the Blocks Engine compiler ignores it at the artifact compile boundary.',
			);
		}
		$diagnostics    = array_merge(
			$diagnostics,
			$lifecycle['diagnostics'] ?? array(),
			Static_Site_Importer_Diagnostic_Projection::provider_entity_decline_diagnostics( $entities ),
			Static_Site_Importer_Diagnostic_Projection::completed_entity_binding_losses( $receipt )
		);
		$block_losses   = array_filter( $receipt['diagnostics'] ?? array(), static fn( array $row ): bool => 'unregistered_block_degraded' === ( $row['reason_code'] ?? '' ) );
		$diagnostics    = array_merge( $diagnostics, $block_losses, $receipt['completed']['consent_banner']['findings'] ?? array(), $receipt['completed']['unresolved_link_targets'] ?? array() );
		$gutenberg_gaps = is_array( $receipt['extensions']['gutenberg_gaps'] ?? null ) ? $receipt['extensions']['gutenberg_gaps'] : array();
		$diagnostics    = array_merge( $diagnostics, $gutenberg_gaps );
		if ( is_array( $args['missing_author_stylesheet_diagnostics'] ?? null ) ) {
			$diagnostics = array_merge(
				$diagnostics,
				array_values( array_filter( $args['missing_author_stylesheet_diagnostics'], 'is_array' ) )
			);
		}
		if ( is_array( $args['unsafe_layout_constraint_diagnostics'] ?? null ) ) {
			$diagnostics = array_merge(
				$diagnostics,
				array_values( array_filter( $args['unsafe_layout_constraint_diagnostics'], 'is_array' ) )
			);
		}
		if ( is_array( $args['captured_interaction_diagnostics'] ?? null ) ) {
			$diagnostics = array_merge(
				$diagnostics,
				array_values( array_filter( $args['captured_interaction_diagnostics'], 'is_array' ) )
			);
		}
		// Derived from the stored report, so precompiled and composed runs that reuse it report the same findings.
		if ( is_array( $args['client_script_policy_report'] ?? null ) ) {
			$diagnostics = array_merge( $diagnostics, Static_Site_Importer_Client_Script_Policy_Report::content_loss_findings( $args['client_script_policy_report'] ) );
		}
		if ( is_array( $args['source_metadata']['intake_findings'] ?? null ) ) {
			$diagnostics = array_merge(
				$diagnostics,
				array_values( array_filter( $args['source_metadata']['intake_findings'], 'is_array' ) )
			);
		}
		// Font and media materialization report an asset they could not localize
		// as a finding.
		foreach ( array_merge( is_array( $receipt['completed']['font_materialization']['diagnostics'] ?? null ) ? $receipt['completed']['font_materialization']['diagnostics'] : array(), is_array( $receipt['completed']['media_library_findings'] ?? null ) ? $receipt['completed']['media_library_findings'] : array() ) as $asset_diagnostic ) {
			if ( is_array( $asset_diagnostic ) && array() !== Static_Site_Importer_Diagnostic_Loss_Classes::reported_loss( $asset_diagnostic ) ) {
				$diagnostics[] = $asset_diagnostic;
			}
		}
		if ( is_array( $args['theme_screenshot_evidence'] ?? null ) ) {
			$preview_status = (string) ( $args['theme_screenshot_evidence']['status'] ?? '' );
			if ( in_array( $preview_status, array( Static_Site_Importer_Theme_Screenshot::STATUS_INVALID, Static_Site_Importer_Theme_Screenshot::STATUS_UNAVAILABLE ), true ) ) {
				$diagnostics[] = array(
					'code'    => 'static_site_importer_theme_preview_' . $preview_status,
					'type'    => 'static-site-importer',
					'message' => 'invalid' === $preview_status
						? sprintf( 'The artifact preview at %s is present but not a usable PNG thumbnail.', (string) ( $args['theme_screenshot_evidence']['source_path'] ?? 'site-preview.png' ) )
						: sprintf( 'The declared artifact preview at %s could not be read through the source payload transport.', (string) ( $args['theme_screenshot_evidence']['source_path'] ?? 'site-preview.png' ) ),
				);
			}
		}
		$quality = is_array( $plan['quality'] ?? null ) ? $plan['quality'] : array();
		// Theme hygiene counters, measured after materialization.
		$quality = array_merge( $quality, Static_Site_Importer_Theme_Hygiene::measure( $receipt ) );
		if ( isset( $args['captured_interaction_state_count'] ) && is_numeric( $args['captured_interaction_state_count'] ) ) {
			$quality['interaction_candidate_count'] = max(
				(int) ( $quality['interaction_candidate_count'] ?? 0 ),
				max( 0, (int) $args['captured_interaction_state_count'] )
			);
		}
		$omitted_paths             = Static_Site_Importer_Diagnostic_Loss_Classes::omitted_page_paths( $diagnostics, array_column( $plan['pages'], 'source_path' ) );
		$project_storefront        = Static_Site_Importer_Entity_Materializer_Registry::operation( 'storefront_receipt' );
		$storefront                = null === $project_storefront ? array() : $project_storefront( array(), $lifecycle, $entities, $receipt );
		$commerce_scorecard        = Static_Site_Importer_Entity_Materializer_Registry::filter( 'commerce_scorecard', array(), $storefront, $args, $receipt, $entities );
		$report                    = Static_Site_Importer_Import_Report::from_array(
			array(
				'schema'                           => Static_Site_Importer_Import_Report::SCHEMA,
				'import_run_id'                    => $import_run_id,
				'plan_identity'                    => $receipt['plan_identity'] ?? array(),
				'blocks_engine'                    => array(
					'transformer'    => $transformer_provenance,
					'plan_summary'   => self::report_plan( $plan ),
					'gutenberg_gaps' => $gutenberg_gaps,
				),
				'quality'                          => $quality,
				'client_script_policy'             => $args['client_script_policy_report'] ?? array(),
				'theme_materialization'            => $receipt['theme_materialization'] ?? array(),
				'diagnostics'                      => $diagnostics,
				'commerce'                         => empty( $storefront ) ? array() : array( 'storefront' => $storefront ),
				'commerce_scorecard'               => $commerce_scorecard,
				'entity_lifecycle'                 => array(
					'status'       => $lifecycle['status'] ?? 'not_requested',
					'entities'     => $entities,
					'dependencies' => $dependencies,
				),
				'companion_plugin_materialization' => $receipt['completed']['companion_plugin'] ?? array(
					'status' => 'skipped',
					'reason' => isset( $receipt['completed']['theme_runtime'] ) ? 'runtime_owned_by_generated_theme' : 'companion_plugin_payload_absent',
				),
				'generated_theme'                  => array(
					'document_metadata' => self::document_metadata( $plan ),
					'template_parts'    => array_map(
						static fn( array $part ): array => array(
							'path'    => 'parts/' . $part['slug'] . '.html',
							'content' => $part['materialized_block_markup'] ?? $part['resolved_block_markup'] ?? $part['canonical_block_markup'] ?? '',
						),
						$plan['template_parts']
					),
					'block_documents'   => array_map(
						static function ( array $page ) use ( $receipt ): array {
							$document = array(
								'path'    => 'posts/page-' . ( ! empty( $page['entrypoint'] ) ? 'home' : $page['slug'] ) . '.post_content',
								'content' => $receipt['completed']['materialized_pages'][ $page['source_path'] ]['block_markup'] ?? $page['resolved_block_markup'] ?? '',
							);
							foreach ( array( 'core_html_block_count', 'raw_html_companion_block_count' ) as $count_key ) {
								if ( isset( $page[ $count_key ] ) ) {
									$document[ $count_key ] = $page[ $count_key ];
								}
							}
							return $document;
						},
						$plan['pages']
					),
				),
				'source_documents'                 => array(
					'source'                       => 'blocks_engine',
					// Omitted pages are source documents too: count what the
					// artifact held, not only what Blocks Engine compiled.
					'total_count'                  => count( $plan['pages'] ) + count( $omitted_paths ),
					'blocks_engine_document_count' => count( $plan['pages'] ),
					'omitted_document_count'       => count( $omitted_paths ),
					'omitted_documents'            => $omitted_paths,
					'blocks_engine_documents'      => array_map(
						static fn( array $page ): array => array(
							'source_path' => $page['source_path'],
							'slug'        => ! empty( $page['entrypoint'] ) ? 'home' : $page['slug'],
							'permalink'   => ! empty( $page['entrypoint'] ) ? '/' : '/' . $page['slug'] . '/',
						),
						$plan['pages']
					),
					'counts_by_format'             => array(
						'html'     => count( $plan['pages'] ) + count( $omitted_paths ),
						'markdown' => 0,
						'mdx'      => 0,
					),
				),
			)
		);
		$report['source_artifact'] = array( 'hash' => (string) ( $args['artifact_hash'] ?? $plan['source']['source_hash'] ) );
		if ( is_array( $args['theme_screenshot_evidence'] ?? null ) ) {
			$report->set_section( 'theme_preview', Static_Site_Importer_Theme_Screenshot::bounded_evidence( $args['theme_screenshot_evidence'] ) );
		}
		$shell_exclusions = array();
		foreach ( $plan['template_parts'] as $part ) {
			if ( 'shared_shell' !== ( $part['placement']['kind'] ?? '' ) ) {
				continue;
			}
			$area = $part['area'] ?? '';
			if ( ! $area && preg_match( '/^(header|footer)(?:-|$)/', $part['slug'], $match ) ) {
				$area = $match[1];
			}
			if ( ! in_array( $area, array( 'header', 'footer' ), true ) ) {
				continue;
			}
			$shell_exclusions[ $area ] = array_values( array_unique( array_merge( $shell_exclusions[ $area ] ?? array(), $part['placement']['excluded_template_slugs'] ?? array() ) ) );
		}
		$receipt['scorecard_context'] = array(
			'source_css_bytes'         => $receipt['design_system']['metrics']['unique_source_css_bytes'] ?? null,
			// Engine classes the plan renamed into the theme's namespace.
			'published_engine_classes' => array_values( array_unique( array_filter( (array) ( $plan['published_class_names'] ?? array() ), 'is_string' ) ) ),
			// Menus the plan declares as navigation entities (a `token` the
			// materializer saves as wp_navigation). A link inventory row
			// without one is never saved, so no block can reference it.
			'distinct_menus'           => count( array_filter( $plan['menus'] ?? array(), static fn( $menu ): bool => is_array( $menu ) && is_string( $menu['token'] ?? null ) ) ),
			'shell_exclusions'         => $shell_exclusions,
			'editability_report'       => $args['source_reports']['editability_report'] ?? array(),
			// Capture evidence of landmarks unrendered at rest, by source path.
			'unrendered_landmarks'     => is_array( $args['unrendered_landmarks'] ?? null ) ? $args['unrendered_landmarks'] : array(),
		);
		$report['materialization_receipt'] = self::report_receipt( $receipt );
		if ( is_array( $receipt['design_system'] ?? null ) && array() !== $receipt['design_system'] ) {
			// Blocks Engine's design system, unchanged: a reported quality signal, not a gate.
			$report->set_section( 'design_system', $receipt['design_system'] );
		}
		if ( 'completed' === ( $receipt['status'] ?? '' ) && isset( $receipt['completed']['theme_runtime'] ) ) {
			$runtime = $receipt['completed']['theme_runtime'];
			$report->set_section( 'theme_runtime', $runtime );
			Static_Site_Importer_Quality_Gates::mark_companion_script_fallbacks_materialized( $report, $runtime['runtime_scripts'] ?? array(), (string) $runtime['owner_slug'], 'generated_theme' );
		}
		// Both runtime owners feed the same block-definition analysis. Theme-owned
		// definitions live in the resolved writes rather than a companion payload.
		$runtime_blocks = $plan['source_reports']['companion_plugin_payload']['blocks'] ?? array();
		foreach ( $plan['writes'] ?? array() as $write ) {
			if ( 1 !== preg_match( '#^ssi-runtime/blocks/[^/]+/block\.json$#', $write['target_path'] ?? '' ) ) {
				continue;
			}
			$metadata = json_decode( $write['payload']['data'] ?? '', true );
			if ( is_array( $metadata ) ) {
				$runtime_blocks[] = array( 'block_json' => $metadata );
			}
		}
		// Every block document the import writes — the persisted page content,
		// the generated templates/*.html and the shared parts/*.html — is counted
		// by the same analysis, so a raw block in the site shell fails the
		// core_html_block gate exactly like one in page content and each finding
		// carries its document path.
		Static_Site_Importer_Block_Document_Reporter::analyze_materialized_block_documents(
			array_merge(
				$report['generated_theme']['block_documents'],
				$report['generated_theme']['template_parts'],
				array_map(
					static fn( array $template ): array => array(
						'path'    => 'templates/' . $template['slug'] . '.html',
						'content' => $template['materialized_block_markup'] ?? $template['resolved_block_markup'] ?? $template['canonical_block_markup'] ?? '',
					),
					array_values( array_filter( is_array( $plan['templates'] ?? null ) ? $plan['templates'] : array(), static fn( $template ): bool => is_array( $template ) && is_string( $template['slug'] ?? null ) && '' !== $template['slug'] ) )
				)
			),
			$report,
			$runtime_blocks
		);
		// Page markup is persisted in WordPress and analyzed above; the report
		// keeps each document's identity, not a second copy of its content.
		$report->set_in_section(
			'generated_theme',
			'block_documents',
			array_map(
				static function ( array $document ): array {
					unset( $document['content'] );
					return $document;
				},
				$report['generated_theme']['block_documents']
			)
		);
		$artifact         = array_merge(
			is_array( $args['source_artifact_reference'] ?? null ) ? $args['source_artifact_reference'] : array(),
			array_filter(
				array(
					'schema'      => $plan['source']['schema'] ?? null,
					'source_hash' => $plan['source']['source_hash'] ?? null,
					'entry_path'  => $plan['source']['entry_path'] ?? null,
				)
			)
		);
		$artifact['hash'] = (string) ( $args['artifact_hash'] ?? $artifact['hash'] ?? $plan['source']['source_hash'] );
		// The resolved write plan is authoritative, including files retained from a
		// previous batch. Applied receipts omit intentionally preserved bootstrap
		// and scaffold writes, which must remain owned rather than becoming stale.
		$desired_files = array_map(
			static fn( array $write ): array => array(
				'path'     => $write['target_path'],
				'kind'     => $write['kind'],
				'producer' => $write['producer'] ?? 'static-site-importer',
				'origin'   => $write['origin'] ?? 'generated',
			),
			array_values( array_filter( $plan['writes'] ?? array(), static fn( $write ): bool => is_array( $write ) && is_scalar( $write['target_path'] ?? null ) && is_scalar( $write['kind'] ?? null ) ) )
		);
		$desired_paths = array_fill_keys( array_column( $desired_files, 'path' ), true );
		foreach ( $receipt['completed']['files'] ?? array() as $file ) {
			$path = is_array( $file ) && is_scalar( $file['target_path'] ?? null ) ? (string) $file['target_path'] : '';
			if ( '' !== $path && ! isset( $desired_paths[ $path ] ) ) {
				$desired_paths[ $path ] = true;
				$desired_files[]        = array(
					'path'     => $path,
					'kind'     => is_scalar( $file['kind'] ?? null ) ? (string) $file['kind'] : 'materialized_theme_file',
					'producer' => $file['producer'] ?? 'static-site-importer',
					'origin'   => $file['origin'] ?? 'generated',
				);
			}
		}
		// Compact receipt assets can omit tokens; only token-bearing engine assets
		// can be replaced by a Media Library resolution. Keep the others theme-owned.
		$desired_assets = array_map(
			static fn( array $asset ): array => array(
				'source_path' => $asset['source_path'],
				'theme_path'  => $asset['target_path'],
			),
			array_values( array_filter( $plan['assets'], static fn( array $asset ): bool => ! isset( $asset['token'] ) || ! isset( $plan['resolution']['attachment_resolutions'][ $asset['token'] ] ) ) )
		);
		foreach ( $receipt['completed']['font_materialization']['files'] ?? array() as $file ) {
			$path = is_array( $file ) && is_scalar( $file['target_path'] ?? null ) ? (string) $file['target_path'] : '';
			if ( '' !== $path && ! isset( $desired_paths[ $path ] ) ) {
				$desired_paths[ $path ] = true;
				$desired_files[]        = array(
					'path'     => $path,
					'kind'     => 'font_materialization',
					'producer' => $file['producer'] ?? 'static-site-importer',
					'origin'   => $file['origin'] ?? 'generated',
				);
				$desired_assets[]       = array(
					'source_path' => (string) ( $file['source_path'] ?? 'theme.font_materialization' ),
					'theme_path'  => $path,
				);
			}
		}
		$manifest = array(
			'schema'          => 'static-site-importer/source-of-truth-manifest/v1',
			'version'         => 1,
			'import_run_hash' => hash( 'sha256', $import_run_id ),
			'build'           => $build,
			'artifact'        => array_merge( $artifact, array( 'provenance' => $plan['source']['provenance'] ) ),
			'manifest_path'   => 'static-site-importer-manifest.json',
			'generated_theme' => array(
				'slug' => $theme['slug'],
				'dir'  => $theme['dir'],
			),
			'desired'         => array(
				'pages'  => array(),
				'files'  => array_merge(
					$desired_files,
					array(
						array(
							'path'     => 'static-site-importer-manifest.json',
							'kind'     => 'ssi_manifest',
							'producer' => 'static-site-importer',
							'origin'   => 'generated',
						),
					)
				),
				'assets' => $desired_assets,
			),
		);
		foreach ( $plan['pages'] as $page ) {
			$source_path = $page['source_path'];
			$match       = null;
			foreach ( $receipt['existing_matches']['pages'] ?? array() as $candidate ) {
				if ( ( $candidate['source_path'] ?? '' ) === $source_path ) {
					$match = $candidate;
					break;
				}
			}
			$manifest['desired']['pages'][] = array(
				'source_path'             => $source_path,
				'materialized_post_id'    => (int) ( $receipt['completed']['pages'][ $source_path ] ?? 0 ),
				'reconciliation_identity' => $page['reconciliation_identity'],
				'content_hash'            => $receipt['completed']['materialized_pages'][ $source_path ]['content_hash'] ?? $page['content_hash'],
				'route'                   => $page['route']['path'],
				'permalink'               => $match['permalink'] ?? $page['route']['path'],
				'slug'                    => $page['slug'],
				'post_type'               => $page['post_type'],
				'protected'               => ! empty( $match['protected'] ),
				'provenance_meta_key'     => ! empty( $match['protected'] ) ? '' : '_static_site_importer_provenance',
			);
		}

		return array(
			'report'   => $report,
			'manifest' => $manifest,
		);
	}

	/** Preserve prior batch declarations that this partial run does not replace. */
	public static function merge_previous_manifest( array $manifest, array $previous ): array {
		if ( ! is_array( $previous['desired'] ?? null ) ) {
			return $manifest;
		}
		foreach ( array( 'pages', 'files', 'assets' ) as $kind ) {
			$keys = array();
			foreach ( $manifest['desired'][ $kind ] as $item ) {
				$keys[ (string) ( $item['source_path'] ?? $item['path'] ?? $item['theme_path'] ?? '' ) ] = true;
			}
			foreach ( $previous['desired'][ $kind ] ?? array() as $item ) {
				$key = (string) ( $item['source_path'] ?? $item['path'] ?? $item['theme_path'] ?? '' );
				if ( '' !== $key && ! isset( $keys[ $key ] ) ) {
					$manifest['desired'][ $kind ][] = $item;
				}
			}
		}

		return $manifest;
	}

	/** Compact compiler evidence; the executable plan is a separate artifact. */
	private static function report_plan( array $plan ): array {
		$quality = is_array( $plan['quality'] ?? null ) ? $plan['quality'] : array();
		unset( $quality['fallbacks'] );
		$assets = array_map(
			static function ( array $asset ): array {
				unset( $asset['content'], $asset['content_base64'], $asset['payload'] );
				return $asset;
			},
			$plan['assets'] ?? array()
		);
		return array(
			'schema'        => $plan['schema'] ?? '',
			'plan_identity' => $plan['plan_identity'] ?? array(),
			'page_count'    => count( $plan['pages'] ?? array() ),
			'asset_count'   => count( $assets ),
			'assets'        => $assets,
			'quality'       => $quality,
		);
	}

	/**
	 * Receipt copy for the persisted report.
	 *
	 * A deferred receipt carries its live rollback journal under `transaction`.
	 * That handle only works in memory (consumers require an object), and its
	 * state repeats the whole site plan several times, so it stays out of reports.
	 * The response artifacts carry the canonical plan; the report keeps its
	 * identity and compact compiler summary. Each materialized page is identified
	 * by content hash rather than embedding another markup copy.
	 *
	 * @param array<array-key,mixed> $receipt Materialization receipt.
	 * @return array<array-key,mixed>
	 */
	private static function report_receipt( array $receipt ): array {
		// Keep rollback_contract on the receipt, not on individual entity reports.
		unset( $receipt['transaction'], $receipt['plan'] );
		foreach ( $receipt['completed']['materialized_pages'] ?? array() as $source_path => $page ) {
			unset( $receipt['completed']['materialized_pages'][ $source_path ]['block_markup'] );
		}
		return $receipt;
	}

	/** Refresh report-derived projections after cleanup has updated the receipt. */
	public static function finalize( Static_Site_Importer_Import_Report $report, array $manifest, array $plan, array &$receipt, array $args, array $quality ): array {
		$report['source_of_truth']                                = $manifest;
		$receipt['quality_budget_admission']                      = Static_Site_Importer_Quality_Budget_Admission::evaluate( $plan, $receipt['plan'] ?? array(), $args, $report );
		$receipt['quality_budget_admission']['mechanical_status'] = $receipt['status'] ?? 'completed';
		$report['quality_budget_admission']                       = $receipt['quality_budget_admission'];
		$receipt['scorecard_context']                             = $report['materialization_receipt']['scorecard_context'] ?? array();
		$report['materialization_receipt']                        = self::report_receipt( $receipt );

		return array(
			'fixture_diagnostics' => Static_Site_Importer_Diagnostic_Projection::refresh_projections( $report, $quality ),
			'validation'          => $report['import_validation_result'],
			'findings'            => $report['finding_packets'],
		);
	}

	private static function document_metadata( array $plan ): array {
		foreach ( $plan['pages'] as $page ) {
			if ( empty( $page['entrypoint'] ) || ! is_array( $page['document_metadata'] ?? null ) ) {
				continue;
			}
			$metadata = array_merge(
				array( 'schema' => 'static-site-importer/document-metadata/v1' ),
				$page['document_metadata']
			);
			foreach (
				array(
					'links'   => 'href',
					'scripts' => 'src',
				) as $kind => $field
			) {
				if ( ! isset( $metadata[ $kind ] ) || ! is_array( $metadata[ $kind ] ) ) {
					continue;
				}
				foreach ( $metadata[ $kind ] as &$declaration ) {
					if ( is_array( $declaration ) && isset( $declaration['resolved_url'] ) ) {
						$declaration[ $field ] = $declaration['resolved_url'];
					}
				}
				unset( $declaration );
			}

			return $metadata;
		}

		return array( 'schema' => 'static-site-importer/document-metadata/v1' );
	}
}
