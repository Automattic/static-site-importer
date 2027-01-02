<?php
/**
 * Prepares website artifacts for import materialization.
 *
 * @package StaticSiteImporter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

foreach ( array(
	'Static_Site_Importer_Theme_Materialization_Strategy' => 'class-static-site-importer-theme-materialization-strategy.php',
	'Static_Site_Importer_Theme_Screenshot'               => 'class-static-site-importer-theme-screenshot.php',
	'Static_Site_Importer_Consent_Banner'                 => 'class-static-site-importer-consent-banner.php',
	'Static_Site_Importer_Content_Policy'                 => 'class-static-site-importer-content-policy.php',
	'Static_Site_Importer_Redirects_Manifest'             => 'class-static-site-importer-redirects-manifest.php',
	'Static_Site_Importer_Content_Index'                  => 'class-static-site-importer-content-index.php',
	'Static_Site_Importer_Client_Script_Policy'           => 'class-static-site-importer-client-script-policy.php',
	'Static_Site_Importer_Client_Script_Policy_Report'    => 'class-static-site-importer-client-script-policy-report.php',
	'Static_Site_Importer_Site_Identity'                  => 'class-static-site-importer-site-identity.php',
	'Static_Site_Importer_Compiler_Diagnostic_Normalizer' => 'class-static-site-importer-compiler-diagnostic-normalizer.php',
	'Static_Site_Importer_Report_Diagnostics'             => 'class-static-site-importer-report-diagnostics.php',
	'Static_Site_Importer_Interaction_Inventory'          => 'class-static-site-importer-interaction-inventory.php',
	'Static_Site_Importer_Unrendered_Landmarks'           => 'class-static-site-importer-unrendered-landmarks.php',
	'Static_Site_Importer_Stylesheet_Diagnostics'         => 'class-static-site-importer-stylesheet-diagnostics.php',
	'Static_Site_Importer_Companion_Plugin'               => 'class-static-site-importer-companion-plugin.php',
	'Static_Site_Importer_Build_Provenance'               => 'class-static-site-importer-build-provenance.php',
	'Static_Site_Importer_Entity_Materializer_Registry'   => 'class-static-site-importer-entity-materializer-registry.php',
) as $class => $file ) {
	if ( ! class_exists( $class ) ) {
		require_once __DIR__ . '/' . $file;
	}
}

/** Coordinates SSI policy and adapter contracts around Blocks Engine compilation. */
final class Static_Site_Importer_Compilation_Preparation {

	/** Compile an artifact into its immutable canonical WordPress site plan. */
	public static function compile_website_artifact( array $artifact, array $args = array() ) {
		$precompiled = ! empty( $args['_static_site_importer_precompiled_source'] ) && is_array( $args['compiled_artifact_result'] ?? null );
		$strategy    = Static_Site_Importer_Theme_Materialization_Strategy::normalize( $args );
		if ( is_wp_error( $strategy ) ) {
			return $strategy;
		}
		$args['theme_materialization'] = $strategy['strategy'];
		if ( ! $precompiled ) {
			$admission = Static_Site_Importer_Content_Policy::admit_artifact(
				$artifact,
				is_object( $args['_static_site_importer_payload_reader'] ?? null ) ? $args['_static_site_importer_payload_reader'] : null
			);
			if ( is_wp_error( $admission ) ) {
				return $admission;
			}
			$artifact = $admission['artifact'];
			$args     = Static_Site_Importer_Content_Policy::with_intake_findings( $args, $admission['findings'] );
		}
		require_once __DIR__ . '/class-static-site-importer-image-assets.php';
		Static_Site_Importer_Consent_Banner::extract( $artifact, $args, is_object( $args['_static_site_importer_payload_reader'] ?? null ) ? $args['_static_site_importer_payload_reader'] : null );
		$images = Static_Site_Importer_Image_Assets::extract( $artifact, is_object( $args['_static_site_importer_payload_reader'] ?? null ) ? $args['_static_site_importer_payload_reader'] : null );
		if ( is_wp_error( $images ) ) {
			return $images;
		}
		$artifact = $images['artifact'];
		if ( ! empty( $images['records'] ) ) {
			$args['image_asset_records'] = $images['records'];
		}
		// Declared routes must be on the files before served HTML twins collapse.
		$content_index = Static_Site_Importer_Content_Index::extract( $artifact, is_object( $args['_static_site_importer_payload_reader'] ?? null ) ? $args['_static_site_importer_payload_reader'] : null );
		if ( is_wp_error( $content_index ) ) {
			return $content_index;
		}
		$args      = Static_Site_Importer_Content_Policy::with_intake_findings( $args, $content_index['findings'] );
		$artifact  = $content_index['artifact'];
		$redirects = Static_Site_Importer_Redirects_Manifest::extract( $artifact, is_object( $args['_static_site_importer_payload_reader'] ?? null ) ? $args['_static_site_importer_payload_reader'] : null );
		if ( is_wp_error( $redirects ) ) {
			return $redirects;
		}
		$artifact = $redirects['artifact'];

		// The source catalog is the commerce module's product evidence, not a site file.
		$intake_catalog = Static_Site_Importer_Entity_Materializer_Registry::operation( 'artifact_commerce_catalog' );
		$catalog        = null === $intake_catalog ? null : $intake_catalog(
			array(
				'artifact'            => $artifact,
				'catalog'             => null,
				'image_asset_records' => $args['image_asset_records'] ?? array(),
			),
			is_object( $args['_static_site_importer_payload_reader'] ?? null ) ? $args['_static_site_importer_payload_reader'] : null
		);
		if ( is_array( $catalog ) && is_array( $catalog['artifact'] ?? null ) ) {
			$artifact = $catalog['artifact'];
			if ( is_array( $catalog['catalog'] ?? null ) ) {
				$args['commerce_catalog'] = $catalog['catalog'];
			}
			$args = Static_Site_Importer_Content_Policy::with_intake_findings( $args, is_array( $catalog['findings'] ?? null ) ? $catalog['findings'] : array() );
		}
		// A second address of a product's page redirects to the product.
		$product_twins        = Static_Site_Importer_Redirects_Manifest::product_twins( $artifact, is_object( $args['_static_site_importer_payload_reader'] ?? null ) ? $args['_static_site_importer_payload_reader'] : null );
		$artifact             = $product_twins['artifact'];
		$redirects['aliases'] = array_merge( $redirects['aliases'], $product_twins['aliases'] );
		// site_title (blogname) intentionally stays restricted to an explicit arg
		// or a real extracted document title; it never falls back to the host or
		// generic constant the way the theme name/slug do.
		if ( empty( $args['site_title'] ) ) {
			$site_title = Static_Site_Importer_Site_Identity::site_title_from_website_artifact( $artifact, is_object( $args['_static_site_importer_payload_reader'] ?? null ) ? $args['_static_site_importer_payload_reader'] : null );
			if ( '' !== $site_title ) {
				$args['site_title'] = $site_title;
			}
		}
		// Preserve explicit producer evidence for the native Site Identity handoff.
		// The runtime materializer will use the source write mapping; no asset URL
		// is fetched or inferred from a theme directory convention.
		if ( ! $precompiled || ! is_array( $args['native_site_identity_evidence'] ?? null ) ) {
			$args['native_site_identity_evidence'] = Static_Site_Importer_Site_Identity::evidence_from_website_artifact(
				$artifact,
				is_object( $args['_static_site_importer_payload_reader'] ?? null ) ? $args['_static_site_importer_payload_reader'] : null,
				isset( $args['site_tagline'] ) && is_scalar( $args['site_tagline'] ) ? (string) $args['site_tagline'] : '',
				(string) ( $args['site_title'] ?? '' )
			);
		}
		$args['source_route_aliases'] = Static_Site_Importer_Content_Index::append_aliases(
			array_merge(
				is_array( $args['source_route_aliases'] ?? null ) ? $args['source_route_aliases'] : array(),
				$redirects['aliases']
			),
			$content_index['aliases']
		);
		$artifact                     = Static_Site_Importer_Redirects_Manifest::reserve_alias_routes( $artifact, $args['source_route_aliases'] );
		// A content index already consumed upstream keeps its declarations in args.
		foreach ( array( 'product_categories', 'store_pages', 'store_address', 'product_brands', 'product_tags' ) as $declaration ) {
			$args[ $declaration ] = array() !== $content_index[ $declaration ] ? $content_index[ $declaration ] : ( is_array( $args[ $declaration ] ?? null ) ? $args[ $declaration ] : array() );
		}
		$script_policy                       = $precompiled ? array(
			'artifact' => $artifact,
			'report'   => $args['source_metadata']['collection']['script_policy'] ?? array(),
		) : Static_Site_Importer_Client_Script_Policy::apply( $artifact, $args );
		$artifact                            = $script_policy['artifact'];
		$args['client_script_policy_report'] = Static_Site_Importer_Client_Script_Policy_Report::with_downgrade( $script_policy['report'], $args );
		$compiler_class                      = 'Automattic\\BlocksEngine\\PhpTransformer\\ArtifactCompiler\\ArtifactCompiler';
		if ( ! class_exists( $compiler_class ) ) {
			return new WP_Error( 'static_site_importer_missing_transformer', 'Blocks Engine php-transformer is required to import a website artifact.' );
		}
		$payload_reader                    = is_object( $args['_static_site_importer_payload_reader'] ?? null ) ? $args['_static_site_importer_payload_reader'] : null;
		$admission_preview                 = $precompiled ? ( $args['theme_screenshot_evidence'] ?? null ) : ( $admission['preview_evidence'] ?? null );
		$preview_evidence                  = $admission_preview ?? Static_Site_Importer_Theme_Screenshot::evidence_from_artifact( $artifact, $payload_reader );
		$args['theme_screenshot_evidence'] = Static_Site_Importer_Theme_Screenshot::bounded_evidence( $preview_evidence );
		if ( Static_Site_Importer_Theme_Screenshot::STATUS_UNAVAILABLE === $preview_evidence['status'] ) {
			$artifact['files'] = array_values(
				array_filter(
					is_array( $artifact['files'] ?? null ) ? $artifact['files'] : array(),
					static fn( mixed $file ): bool => ! is_array( $file ) || (string) ( $file['path'] ?? '' ) !== $preview_evidence['source_path']
				)
			);
		}
		$identity = Static_Site_Importer_Site_Identity::resolve(
			array(
				'site_title'  => isset( $args['site_title'] ) ? (string) $args['site_title'] : '',
				'name'        => isset( $args['name'] ) ? (string) $args['name'] : '',
				'slug'        => isset( $args['slug'] ) ? (string) $args['slug'] : '',
				'artifact'    => $artifact,
				'url'         => isset( $args['url'] ) ? (string) $args['url'] : '',
				'destination' => $args['destination'] ?? 'generated_theme',
			),
			true
		);
		if ( empty( $args['name'] ) ) {
			$args['name'] = $identity['name'];
		}
		$args['slug'] = $identity['slug'];
		if ( empty( $args['source_artifact_reference'] ) ) {
			$args['source_artifact_reference'] = self::source_artifact_reference_from_artifact( $artifact, $args );
		}

		// One consumer-owned block namespace, resolved once: the identity's
		// namespace is the artifact's block_namespace input, so the producer
		// emits generated-block names under exactly this namespace instead of
		// independently re-deriving ssi-<site_slug>.
		require_once __DIR__ . '/class-static-site-importer-existing-theme-runtime.php';
		$artifact['block_namespace'] = Static_Site_Importer_Existing_Theme_Runtime::namespace_for( $args, $identity['block_namespace'] );
		// The theme slug is the class namespace: Blocks Engine publishes every
		// class it authors as <theme-slug>-<semantic>.
		$artifact['class_namespace'] = (string) $args['slug'];

		// A URL batch run composes this canonical compiler result before the one
		// serialized WordPress mutation. Direct callers retain whole-artifact compilation.
		$supplied_compiled = isset( $args['compiled_artifact_result'] ) && is_array( $args['compiled_artifact_result'] );
		if ( $supplied_compiled ) {
			$compiled = $args['compiled_artifact_result'];
		} else {
			try {
				$compiled = ( new $compiler_class() )->compile( $artifact )->toWordPressSitePlanView();
			} catch ( InvalidArgumentException $error ) {
				return new WP_Error( 'static_site_importer_artifact_compile_failed', $error->getMessage() );
			}
			// An unproven dynamic client script becomes a typed, reported loss
			// instead of failing materialization: the offending scripts are
			// dropped from the artifact, the plan recompiles proven, and the
			// loss rows join the client-script policy report the receipt
			// already projects. Callers that explicitly require proven dynamic
			// client assets keep the reject-at-resolution contract.
			$script_loss = false === ( $args['require_proven_dynamic_client_assets'] ?? true )
				? Static_Site_Importer_Client_Script_Policy::drop_unproven_dynamic_scripts( $artifact, is_array( $compiled['wordpress_site_plan'] ?? null ) ? $compiled['wordpress_site_plan'] : array(), $payload_reader )
				: null;
			if ( null !== $script_loss && array() !== $script_loss['dropped'] ) {
				$artifact = $script_loss['artifact'];
				$compiled = ( new $compiler_class() )->compile( $artifact )->toWordPressSitePlanView();
				$report   = $args['client_script_policy_report'];
				foreach ( $script_loss['dropped'] as $row ) {
					$report['dropped'][] = $row;
				}
				$args['client_script_policy_report'] = $report;
			}
		}
		if ( $supplied_compiled ) {
			// A supplied result is the compact v2 view a URL batch or direct
			// artifact run composed in an earlier request and retained in its
			// workspace. Decoding it is the boundary step: Blocks Engine checks
			// the compact schema and every payload digest while restoring the
			// canonical plan, which the resolver then validates in preparation.
			// A view compiled above in this request is used as returned.
			try {
				$compiled = \Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlanView::materialize( $compiled );
			} catch ( Throwable $error ) {
				return new WP_Error( 'static_site_importer_invalid_transformer_result', $error->getMessage() );
			}
		}
		if ( null !== $preview_evidence['preview'] ) {
			$args['theme_screenshot'] = $preview_evidence['preview'];
		}
		$args['compiler_diagnostics'] = Static_Site_Importer_Compiler_Diagnostic_Normalizer::normalize( is_array( $compiled['diagnostics'] ?? null ) ? $compiled['diagnostics'] : array() );
		$source_reports               = is_array( $compiled['source_reports'] ?? null ) ? $compiled['source_reports'] : array();
		if ( isset( $source_reports['layout_baseline'] ) && is_array( $source_reports['layout_baseline'] ) ) {
			$existing                    = isset( $args['source_reports'] ) && is_array( $args['source_reports'] ) ? $args['source_reports'] : array();
			$existing['layout_baseline'] = $source_reports['layout_baseline'];
			$args['source_reports']      = $existing;
		}
		if ( is_array( $source_reports['editability_report']['design_system'] ?? null ) ) {
			// Only the design-system metrics travel; the plan's theme copy is preferred.
			$existing                       = isset( $args['source_reports'] ) && is_array( $args['source_reports'] ) ? $args['source_reports'] : array();
			$existing['editability_report'] = array( 'design_system' => $source_reports['editability_report']['design_system'] );
			$args['source_reports']         = $existing;
		}
		$plan = is_array( $compiled['wordpress_site_plan'] ?? null ) ? $compiled['wordpress_site_plan'] : array();
		if ( empty( $plan ) ) {
			$diagnostics = is_array( $compiled['diagnostics'] ?? null ) ? wp_json_encode( $compiled['diagnostics'] ) : '';
			return new WP_Error( 'static_site_importer_artifact_compile_failed', 'Website artifact compilation did not produce a WordPress site plan.' . ( false !== $diagnostics ? ' ' . $diagnostics : '' ), $compiled );
		}
		$args['missing_author_stylesheet_diagnostics'] = Static_Site_Importer_Stylesheet_Diagnostics::missing_author_stylesheet_diagnostics( $plan, $artifact );
		$args['unsafe_layout_constraint_diagnostics']  = Static_Site_Importer_Stylesheet_Diagnostics::unsafe_layout_constraint_diagnostics( $plan, $artifact );
		$inventory_plan                                = $plan;
		$inventory_plan['compiler_diagnostics']        = is_array( $compiled['diagnostics'] ?? null ) ? $compiled['diagnostics'] : array();
		$interaction_inventory                         = Static_Site_Importer_Interaction_Inventory::captured_interaction_inventory( $artifact, $inventory_plan, $payload_reader, is_array( $args['client_script_policy_report']['dropped'] ?? null ) ? $args['client_script_policy_report']['dropped'] : array() );
		$args['captured_interaction_diagnostics']      = $interaction_inventory['diagnostics'];
		$args['captured_interaction_state_count']      = $interaction_inventory['unrepresented_member_count'];
		$args['unrendered_landmarks']                  = Static_Site_Importer_Unrendered_Landmarks::from_artifact( $artifact, $payload_reader );
		$args['runtime_features']                      = self::declared_runtime_features( $plan );
		if ( 'walled' === ( $args['client_script_policy_report']['policy'] ?? '' ) && ! ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			foreach ( $artifact['files'] ?? array() as $file ) {
				if ( ! is_string( $file['script_hooks'] ?? null ) || ! isset( $file['walled_data'] ) ) {
					continue;
				}
				$path = $file['path'];
				$map  = $plan['script_hooks'][ $path ] ?? array();
				$args['_static_site_importer_walled_pages'][ $path ] = array(
					'code'    => $file['script_hooks'],
					'map'     => 'blocks-engine/script-hooks/v1' === ( $map['schema'] ?? '' ) ? $map : array(),
					'data'    => $file['walled_data']['blocks'],
					'lengths' => $file['walled_data']['lengths'],
				);
			}
			if ( ! empty( $args['_static_site_importer_walled_pages'] ) ) {
				$args['runtime_features'][] = 'walled_scripts';
			}
		}
		$companion_payload   = null;
		$gutenberg_gaps      = is_array( $compiled['gutenberg_gaps'] ?? null ) ? $compiled['gutenberg_gaps'] : array();
		$artifact_provenance = null;
		$external_metrics    = array();
		foreach ( $plan['runtime_declarations'] ?? array() as $runtime_declaration ) {
			if ( is_array( $runtime_declaration ) && 'entity_collection' === ( $runtime_declaration['kind'] ?? '' ) && 'external_metrics' === ( $runtime_declaration['type'] ?? '' ) && is_array( $runtime_declaration['payload']['entities'] ?? null ) ) {
				$external_metrics = array_merge( $external_metrics, $runtime_declaration['payload']['entities'] );
			}
		}
		if ( ! empty( $compiled['companion_plugin_payload'] ) || ! empty( $external_metrics ) || ! empty( $args['_static_site_importer_walled_pages'] ) ) {
			$companion_payload = ! empty( $compiled['companion_plugin_payload'] ) ? $compiled['companion_plugin_payload'] : array(
				'schema'    => Static_Site_Importer_Companion_Plugin::PAYLOAD_SCHEMA,
				'site_slug' => $args['slug'],
				'site_name' => $args['name'],
				'blocks'    => array(),
			);
			if ( ! is_array( $companion_payload ) ) {
				return new WP_Error( 'static_site_importer_companion_plugin_payload_invalid', 'Compiled companion_plugin_payload must be an object.' );
			}
			if ( ! empty( $external_metrics ) ) {
				$companion_payload['external_metrics'] = $external_metrics; }
			// The compile step owns the payload's runtime declaration; a producer
			// that already declared features keeps them.
			$producer_features                     = is_array( $companion_payload['runtime_features'] ?? null ) ? $companion_payload['runtime_features'] : array();
			$companion_payload['runtime_features'] = array_values( array_unique( array_merge( $producer_features, $args['runtime_features'] ), SORT_REGULAR ) );

			$artifact_provenance = array_key_exists( 'provenance', $companion_payload ) ? $companion_payload['provenance'] : null;
			if ( null !== $artifact_provenance && ! Static_Site_Importer_Build_Provenance::valid_artifact_provenance( $artifact_provenance ) ) {
				return new WP_Error( 'static_site_importer_companion_plugin_payload_invalid', 'Compiled companion_plugin_payload carries a malformed provenance record.' );
			}
			if ( ! Static_Site_Importer_Companion_Plugin::has_materializable_content( $companion_payload ) ) {
				$companion_payload = null;
			} else {
				$companion_payload['site_slug'] = '' !== (string) ( $companion_payload['site_slug'] ?? '' ) ? (string) $companion_payload['site_slug'] : $args['slug'];
				$companion_payload['site_name'] = '' !== (string) ( $companion_payload['site_name'] ?? '' ) ? (string) $companion_payload['site_name'] : $args['name'];
				$companion_validation           = Static_Site_Importer_Companion_Plugin::validate_payload( $companion_payload );
				if ( is_wp_error( $companion_validation ) ) {
					return $companion_validation;
				}
			}
		}
		if ( is_array( $companion_payload ) && 'existing_theme' === ( $args['destination'] ?? '' ) && Static_Site_Importer_Existing_Theme_Runtime::host() ) {
			$args['theme_runtime_payload']          = $companion_payload;
			$args['existing_theme_runtime_payload'] = $companion_payload;
		}
		if ( null !== $artifact_provenance && null !== $companion_payload ) {
			// The validated producer provenance travels with the import args so
			// every durable artifact and the site-option identity record are
			// stamped from one record resolved once.
			$args['artifact_provenance'] = $artifact_provenance;
		}
		if ( isset( $args['approved_classic_plan_identity'] ) && is_array( $args['approved_classic_plan_identity'] ) && ( $plan['plan_identity'] ?? null ) !== $args['approved_classic_plan_identity'] ) {
			return new WP_Error( 'static_site_importer_approved_classic_plan_changed', 'Recompilation did not reproduce the approved canonical classic plan.' );
		}
		if ( Static_Site_Importer_Theme_Materialization_Strategy::CLASSIC === $strategy['strategy'] ) {
			if ( ! class_exists( 'Static_Site_Importer_Classic_Theme_Projection' ) ) {
				require_once __DIR__ . '/class-static-site-importer-classic-theme-projection.php';
			}
			$projection = Static_Site_Importer_Classic_Theme_Projection::build( $artifact, $plan );
			if ( is_wp_error( $projection ) ) {
				return $projection;
			}
			$args['classic_theme_projection'] = $projection;
			if ( isset( $args['approved_classic_projection_hash'] ) && is_string( $args['approved_classic_projection_hash'] ) && ! hash_equals( $args['approved_classic_projection_hash'], hash( 'sha256', (string) wp_json_encode( $projection ) ) ) ) {
				return new WP_Error( 'static_site_importer_approved_classic_projection_changed', 'Recompilation did not reproduce the approved classic projection.' );
			}
			$strategy['evidence']['status']            = 'source_artifact_projection';
			$strategy['evidence']['projection_schema'] = $projection['schema'];
		}
		return array(
			'artifact'              => $artifact,
			'args'                  => $args,
			'compiled'              => $compiled,
			'plan'                  => $plan,
			'gutenberg_gaps'        => $gutenberg_gaps,
			'companion_payload'     => $companion_payload,
			'theme_materialization' => $strategy['evidence'],
		);
	}

	/**
	 * Optional runtime features the compiled plan's own documents need.
	 *
	 * The compile step is the producer of every runtime payload, so it declares
	 * the plan-level interaction runtime here: native core/tabs blocks (read from
	 * block delimiters, like generated-block scoping) and member sign-in controls
	 * the capture producer declares with the capture-evidence contract. Form and
	 * commerce runtimes are declared by their provider adapters instead.
	 *
	 * @param array<string,mixed> $plan Compiled WordPress site plan.
	 * @return array<int,string>
	 */
	private static function declared_runtime_features( array $plan ): array {
		if ( ! class_exists( 'Static_Site_Importer_Capture_Evidence' ) ) {
			require_once __DIR__ . '/class-static-site-importer-capture-evidence.php';
		}
		if ( ! class_exists( 'Static_Site_Importer_Generated_Runtime_Package' ) ) {
			require_once __DIR__ . '/class-static-site-importer-generated-runtime-package.php';
		}
		$documents = array_intersect_key( $plan, array_flip( array( 'pages', 'template_parts', 'templates', 'writes' ) ) );
		if ( in_array( 'core/tabs', Static_Site_Importer_Generated_Runtime_Package::referenced_block_names( $documents ), true ) ) {
			return array( 'interactions' );
		}
		$member_login = false;
		array_walk_recursive(
			$documents,
			static function ( $value ) use ( &$member_login ): void {
				$member_login = $member_login || ( is_string( $value ) && str_contains( $value, Static_Site_Importer_Capture_Evidence::MEMBER_LOGIN ) );
			}
		);
		return $member_login ? array( 'interactions' ) : array();
	}

	/** Extract artifact identity fields supplied with a source artifact. */
	private static function source_artifact_reference_from_artifact( array $artifact, array $args = array() ): array {
		$reference = array(
			'schema'     => isset( $artifact['schema'] ) && is_scalar( $artifact['schema'] ) ? (string) $artifact['schema'] : '',
			'id'         => '',
			'hash'       => '',
			'hash_algo'  => '',
			'entrypoint' => isset( $artifact['entrypoint'] ) && is_scalar( $artifact['entrypoint'] ) ? (string) $artifact['entrypoint'] : '',
		);
		foreach ( array( 'artifact_id', 'id', 'run_id' ) as $key ) {
			if ( isset( $args[ $key ] ) && is_scalar( $args[ $key ] ) && '' !== trim( (string) $args[ $key ] ) ) {
				$reference['id'] = (string) $args[ $key ];
				break;
			}
			if ( isset( $artifact[ $key ] ) && is_scalar( $artifact[ $key ] ) && '' !== trim( (string) $artifact[ $key ] ) ) {
				$reference['id'] = (string) $artifact[ $key ];
				break;
			}
		}
		foreach ( array( 'artifact_hash', 'hash', 'sha256' ) as $key ) {
			if ( isset( $args[ $key ] ) && is_scalar( $args[ $key ] ) && '' !== trim( (string) $args[ $key ] ) ) {
				$reference['hash'] = (string) $args[ $key ];
				break;
			}
			if ( isset( $artifact[ $key ] ) && is_scalar( $artifact[ $key ] ) && '' !== trim( (string) $artifact[ $key ] ) ) {
				$reference['hash'] = (string) $artifact[ $key ];
				break;
			}
		}
		if ( isset( $args['artifact_hash_algo'] ) && is_scalar( $args['artifact_hash_algo'] ) ) {
			$reference['hash_algo'] = (string) $args['artifact_hash_algo'];
		} elseif ( isset( $artifact['hash_algo'] ) && is_scalar( $artifact['hash_algo'] ) ) {
			$reference['hash_algo'] = (string) $artifact['hash_algo'];
		} elseif ( isset( $artifact['sha256'] ) || isset( $args['sha256'] ) ) {
			$reference['hash_algo'] = 'sha256';
		}
		return array_filter( $reference, static fn ( $value ): bool => '' !== $value );
	}
}
