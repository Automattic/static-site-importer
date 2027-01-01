<?php
/**
 * Prepares a canonical WordPress site plan without mutating the runtime.
 *
 * @package StaticSiteImporter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Static_Site_Importer_Json_Hash' ) ) {
	require_once __DIR__ . '/class-static-site-importer-json-hash.php';
}
if ( ! class_exists( 'Static_Site_Importer_Entity_Materializer_Registry' ) ) {
	require_once __DIR__ . '/class-static-site-importer-entity-materializer-registry.php';
}

use Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\DocumentRootContext;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlanResolver;
use Automattic\BlocksEngine\PhpTransformer\WordPress\Runtime as Blocks_Engine_WordPress_Runtime;

if ( ! class_exists( 'Static_Site_Importer_Stylesheet_Materializer' ) ) {
	require_once __DIR__ . '/class-static-site-importer-stylesheet-materializer.php';
}
if ( ! class_exists( 'Static_Site_Importer_Protected_Page_Policy' ) ) {
	require_once __DIR__ . '/class-static-site-importer-protected-page-policy.php';
}
if ( ! class_exists( 'Static_Site_Importer_Default_Content' ) ) {
	require_once __DIR__ . '/class-static-site-importer-default-content.php';
}
if ( ! class_exists( 'Static_Site_Importer_Theme_Materialization_Strategy' ) ) {
	require_once __DIR__ . '/class-static-site-importer-theme-materialization-strategy.php';
}
if ( ! class_exists( 'Static_Site_Importer_Import_Destination' ) ) {
	require_once __DIR__ . '/class-static-site-importer-import-destination.php';
}
if ( ! class_exists( 'Static_Site_Importer_Current_Site_Capabilities' ) ) {
	require_once __DIR__ . '/class-static-site-importer-current-site-capabilities.php';
}
if ( ! class_exists( 'Static_Site_Importer_Quality_Budget_Admission' ) ) {
	require_once __DIR__ . '/class-static-site-importer-quality-budget-admission.php';
}
if ( ! class_exists( 'Static_Site_Importer_Classic_Theme_Projection' ) ) {
	require_once __DIR__ . '/class-static-site-importer-classic-theme-projection.php';
}

require_once __DIR__ . '/class-static-site-importer-content-policy.php';
require_once __DIR__ . '/class-static-site-importer-theme-screenshot.php';
require_once __DIR__ . '/class-static-site-importer-footer-overlay-order.php';
require_once __DIR__ . '/class-static-site-importer-route-occupant.php';
require_once __DIR__ . '/class-static-site-importer-attachment-binding.php';
if ( ! class_exists( 'Static_Site_Importer_Site_Identity' ) ) {
	require_once __DIR__ . '/class-static-site-importer-site-identity.php';
}
if ( ! class_exists( 'Static_Site_Importer_Site_Language' ) ) {
	require_once __DIR__ . '/class-static-site-importer-site-language.php';
}

/** Validates, resolves, and admits a plan before persistence. */
final class Static_Site_Importer_Site_Plan_Preparation {
	private const BLOCK_PROVENANCE_LIMIT = 50;

	/**
	 * The producer's generic canonical style.css scaffold placeholder.
	 *
	 * The consumer replaces exactly this payload with the resolved site
	 * identity; any other scaffold payload is producer-owned and kept.
	 */
	private const PRODUCER_GENERIC_SCAFFOLD_STYLE_CSS = "/*\nTheme Name: Blocks Engine Site\nText Domain: blocks-engine-site\n*/\n";

	/**
	 * Resolve the consumer-owned theme identity once for one materialization.
	 *
	 * Priority follows the site-identity primitive: explicit name, site title,
	 * the plan's entrypoint document title, then the defaults. The destination
	 * slug stays authoritative for the slug so the text domain and theme
	 * directory agree by construction.
	 *
	 * @param array<string,mixed> $args Materialization args.
	 * @param array<string,mixed> $plan Canonical plan.
	 * @param string              $slug Destination theme slug.
	 * @return array{name:string,slug:string,title:string,block_namespace:string}
	 */
	private static function resolve_theme_identity( array $args, array $plan, string $slug ): array {
		return Static_Site_Importer_Site_Identity::resolve(
			array(
				'name'       => isset( $args['name'] ) && is_scalar( $args['name'] ) ? (string) $args['name'] : '',
				'site_title' => isset( $args['site_title'] ) && is_scalar( $args['site_title'] ) ? (string) $args['site_title'] : '',
				'slug'       => $slug,
				'plan'       => $plan,
			)
		);
	}

	/** Record provenance at the Blocks Engine write boundary, before importer overlays. */
	private static function with_engine_write_provenance( array $resolved ): array {
		$origins = array();
		foreach ( $resolved['assets'] as $asset ) {
			// Author CSS stays source, including the chrome rules Blocks Engine
			// projects into shared sheets; engine support and compat sheets are added.
			$generated                        = in_array( $asset['source'] ?? '', array( 'engine-support', 'editor-static-state', 'wordpress-compat' ), true );
			$origins[ $asset['target_path'] ] = $generated ? 'generated' : 'source';
		}
		foreach ( $resolved['assets'] as $asset ) {
			// A route delivery keeps the origin of the sheet it replaces.
			foreach ( $asset['stylesheet_deliveries'] ?? array() as $target ) {
				$origins[ $target ] = $origins[ $asset['target_path'] ];
			}
		}
		foreach ( $resolved['writes'] as &$write ) {
			$write['producer'] = 'blocks-engine';
			$write['origin']   = $origins[ $write['target_path'] ] ?? 'generated';
		}
		unset( $write );
		return $resolved;
	}

	/**
	 * Replace the producer's generic scaffold header with the resolved identity.
	 *
	 * Only the canonical style.css placeholder is rewritten, byte-for-byte
	 * recognizable, so a producer that already supplies a real header keeps its
	 * payload untouched. The composed header follows the stylesheet materializer
	 * header contract, and payload hashes are recomputed so preflight conflict
	 * detection, reconciliation, and rollback keep operating on the real bytes.
	 *
	 * @param array<string,mixed> $resolved Resolved plan projection.
	 * @param array<string,mixed> $identity Resolved consumer identity.
	 * @param array<string,mixed> $args     Materialization args.
	 * @return array<string,mixed>
	 */
	private static function with_consumer_theme_scaffold( array $resolved, array $identity, array $args ): array {
		if ( ! isset( $resolved['writes'] ) || ! is_array( $resolved['writes'] ) ) {
			return $resolved;
		}
		foreach ( $resolved['writes'] as &$write ) {
			if ( ! is_array( $write ) || 'theme_scaffold' !== ( $write['kind'] ?? '' ) || 'style.css' !== ( $write['target_path'] ?? '' ) ) {
				continue;
			}
			if ( 'utf8' !== ( $write['payload']['encoding'] ?? '' ) || self::PRODUCER_GENERIC_SCAFFOLD_STYLE_CSS !== (string) ( $write['payload']['data'] ?? '' ) ) {
				continue;
			}
			$composed              = Static_Site_Importer_Stylesheet_Materializer::scaffold_style_css(
				(string) $identity['name'],
				(string) $identity['slug'],
				isset( $args['artifact_provenance'] ) && is_array( $args['artifact_provenance'] ) ? $args['artifact_provenance'] : array()
			);
			$write['payload']      = array(
				'encoding' => 'utf8',
				'data'     => $composed,
			);
			$write['payload_hash'] = hash( 'sha256', $composed );
			$write['producer']     = 'static-site-importer';
			$write['origin']       = 'generated';
			break;
		}
		unset( $write );
		return $resolved;
	}

	/**
	 * Validate and resolve every destination without mutating WordPress or the filesystem.
	 *
	 * The resulting state may be passed to materialize_prepared(). That method prepares
	 * again before writing so changes after this check cannot bypass conflict protection.
	 *
	 * @param array<string,mixed> $plan Canonical v2 or v3 plan.
	 * @param array<string,mixed> $args Materialization options.
	 * @return array<string,mixed> Prepared state or a rejected receipt.
	 */
	public static function prepare( array $plan, array $args = array() ): array {
		// Payload readers hold transient workspace access and must never enter a
		// canonical plan hash, prepared-plan persistence, or receipt projection.
		$payload_reader = $args['_static_site_importer_payload_reader'] ?? null;
		unset( $args['_static_site_importer_payload_reader'] );
		$strategy = Static_Site_Importer_Theme_Materialization_Strategy::normalize( $args );
		if ( is_wp_error( $strategy ) ) {
			return self::failed_strategy_receipt( $plan, $args, $strategy );
		}
		$args['theme_materialization'] = $strategy['strategy'];
		if ( Static_Site_Importer_Theme_Materialization_Strategy::CLASSIC === $strategy['strategy'] && ! is_array( $args['classic_theme_projection'] ?? null ) ) {
			return self::failed_strategy_receipt( $plan, $args, new WP_Error( 'static_site_importer_classic_source_projection_missing', 'Classic materialization requires the SSI source-artifact projection prepared before this plan-only boundary.' ) );
		}
		$default_content = self::discover_default_content( $args );
		$state           = array(
			'plan'                         => $plan,
			'plan_identity'                => self::plan_identity( $plan ),
			'receipt_instance_id'          => Static_Site_Importer_Site_Plan_Receipt::receipt_instance_id(),
			'diagnostics'                  => array(),
			'applied'                      => array(
				'posts'                => array(),
				'files'                => array(),
				'operations'           => array(),
				'runtime_declarations' => array(
					'asset_publications' => array(),
					'entity_bindings'    => array(),
				),
			),
			'skipped'                      => array(),
			'existing_matches'             => array( 'pages' => array() ),
			'report_destinations'          => isset( $args['report_destinations'] ) && is_array( $args['report_destinations'] ) ? $args['report_destinations'] : array(),
			'external_report_destinations' => isset( $args['external_report_destinations'] ) && is_array( $args['external_report_destinations'] ) ? $args['external_report_destinations'] : array(),
			'args'                         => $args,
			'payload_reader'               => is_object( $payload_reader ) ? $payload_reader : null,
			'default_content'              => $default_content,
			'rollback'                     => array(
				'posts'   => array(),
				'files'   => array(),
				'options' => array(),
			),
		);

		// Blocks Engine owns the editability policy: honour its decision once.
		$state['editability_report'] = self::editability_decision( $plan );
		$state['design_system']      = self::design_system( $plan, is_array( $args['source_reports']['editability_report'] ?? null ) ? $args['source_reports']['editability_report'] : array() );
		if ( 'failed' === $state['editability_report']['status'] ) {
			$state['diagnostics'][]  = $state['editability_report']['diagnostic'];
			$state['failure_reason'] = 'editability_policy_failed';
			return array(
				'status'  => 'rejected',
				'receipt' => Static_Site_Importer_Site_Plan_Receipt::receipt( 'rejected', $state ),
			);
		}

		try {
			foreach ( $plan['writes'] ?? array() as $write ) {
				$target = $write['target_path'] ?? null;
				if ( ! self::valid_plan_write_target( $target ) || ( 'document-canvas.php' === $target && DocumentRootContext::canvas() !== ( $write['payload']['data'] ?? null ) ) ) {
					// ssi-error-class: integrity
					throw new InvalidArgumentException( 'static_site_importer_plan_write_target_invalid' );
				}
			}
			$destination = Static_Site_Importer_Import_Destination::normalize( $args );
			if ( is_wp_error( $destination ) ) {
				if ( 'theme_ownership_conflict' === $destination->get_error_code() ) {
					$state['preflight_error'] = $destination;
				}
				// ssi-error-class: propagated
				throw new InvalidArgumentException( (string) $destination->get_error_code() );
			}
			$slug = (string) $destination['slug'];
			// Writes resolve against the destination's asset surface: the theme
			// directory it owns, or the companion publication home it borrows.
			$theme_dir = (string) ( $destination['asset_dir'] ?? $destination['theme_dir'] );
			$theme_uri = (string) ( $destination['asset_uri'] ?? $destination['theme_uri'] );
			// One consumer-owned identity, resolved once: generated block and
			// classic scaffolds carry this name instead of the producer's
			// generic placeholder header.
			$identity = self::resolve_theme_identity( $args, $plan, $slug );
			// Trust boundary: this is where a plan enters SSI materialization,
			// whether Blocks Engine composed it in this request or it was read
			// back from a lifecycle checkpoint, a retained run workspace, or a
			// public materialize() caller. The Blocks Engine resolver is the one
			// validation of that plan: it asserts the canonical plan contract
			// (including the editability policy shape), rejects a stale or
			// forged plan_identity, and anchors head assets and entity bindings
			// while binding asset tokens to this destination. SSI does not
			// repeat those checks; a rejection propagates as its reason code.
			$resolved = ( new WordPressSitePlanResolver() )->resolve(
				$plan,
				array(
					'theme_uri'                            => $theme_uri,
					'require_proven_dynamic_client_assets' => $args['require_proven_dynamic_client_assets'] ?? true,
					'runtime_capabilities'                 => array( 'asset_materialization' ),
				)
			);
			$resolved = self::with_engine_write_provenance( $resolved );
			if ( Static_Site_Importer_Theme_Materialization_Strategy::CLASSIC === $strategy['strategy'] ) {
				$projection = Static_Site_Importer_Classic_Theme_Projection::prepare_for_materialization( $args['classic_theme_projection'], $resolved );
				if ( is_wp_error( $projection ) ) {
					// ssi-error-class: propagated
					throw new InvalidArgumentException( (string) $projection->get_error_code() );
				}
				$args['classic_theme_projection'] = $projection;
				$resolved['writes']               = Static_Site_Importer_Classic_Theme_Projection::resolved_writes( $resolved, Static_Site_Importer_Classic_Theme_Projection::writes( $args['classic_theme_projection'], $resolved, $theme_uri, $identity['name'], isset( $args['artifact_provenance'] ) && is_array( $args['artifact_provenance'] ) ? $args['artifact_provenance'] : array() ) );
				foreach ( $resolved['pages'] as &$page ) {
					$page['resolved_block_markup'] = '';
				}
				unset( $page );
			}
			$resolved = Static_Site_Importer_Theme_Screenshot::with_write( $resolved, $args );
			$resolved = self::with_consumer_theme_scaffold( $resolved, $identity, $args );
			// Before entity bindings: they pair each template's serializations block by block.
			$resolved = Static_Site_Importer_Footer_Overlay_Order::apply( $resolved );

			$consent_fact = $args['consent_banner'] ?? array();
			$consent_css  = Static_Site_Importer_Entity_Materializer_Registry::filter( 'consent_banner_stylesheet', '', $consent_fact );
			$consent_php  = Static_Site_Importer_Entity_Materializer_Registry::filter( 'consent_banner_bootstrap', '', $consent_fact );
			$resolved     = self::with_appended_payload( $resolved, array( 'style.css', 'assets/css/editor-style.css' ), $consent_css );
			$resolved     = self::with_appended_payload( $resolved, array( 'functions.php' ), $consent_php );

			$state['base_resolved']                     = $resolved;
			$state['prepared_resolved_projection_hash'] = self::prepared_resolved_projection_hash( $resolved );
			$state['resolved']                          = $resolved;
			self::apply_runtime_entity_bindings( $state['resolved'], isset( $args['runtime_entity_bindings'] ) && is_array( $args['runtime_entity_bindings'] ) ? $args['runtime_entity_bindings'] : array(), $state['applied']['runtime_declarations']['entity_bindings'], $state['diagnostics'] );
			$state['theme_dir']   = $theme_dir;
			$state['destination'] = $destination;
			$state['theme']       = array(
				'name'              => $identity['name'],
				'slug'              => $slug,
				'dir'               => $theme_dir,
				'uri'               => $theme_uri,
				'asset_publication' => Static_Site_Importer_Asset_Publication::asset_publication_receipt( $destination, $theme_dir, $theme_uri, '' ),
			);
			require_once __DIR__ . '/class-static-site-importer-existing-theme-styles.php';
			if ( is_array( $args['existing_theme_runtime_payload'] ?? null ) ) {
				$projection = Static_Site_Importer_Existing_Theme_Runtime::project( $args['existing_theme_runtime_payload'] );
				if ( is_wp_error( $projection ) ) {
					$state['preflight_error'] = $projection;
					// ssi-error-class: propagated
					throw new InvalidArgumentException( (string) $projection->get_error_code() );
				}
			}
			$state['args']                     = $args;
			$state['quality_budget_admission'] = Static_Site_Importer_Quality_Budget_Admission::evaluate( $plan, $resolved, $args );
			self::mark_native_archive_routes( $state );
			self::admit_block_documents( $state, self::pending_block_names( $state ) );
			Static_Site_Importer_Existing_Theme_Styles::diagnose( $state );
			self::preflight_state( $state, ! empty( $args['overwrite'] ), (string) ( $args['import_run_id'] ?? '' ) );
		} catch ( InvalidArgumentException $error ) {
			return self::rejected_preparation( $state, $error );
		}
		$state['status']      = 'prepared';
		$state['args']        = $args;
		$state['preparation'] = array(
			'canonical_validations'       => 1,
			'plan_resolutions'            => 1,
			'destination_preflights'      => 1,
			'immutable_projection_reused' => false,
		);
		return $state;
	}

	/** Prepare the canonical plan state that may safely precede provider provisioning. */
	public static function prepare_for_materialization( array $plan, array $args = array() ): array {
		$args     = self::with_report_destinations( $args );
		$prepared = self::prepare( $plan, $args );
		return 'prepared' === ( $prepared['status'] ?? '' ) ? self::admit_prepared( $prepared ) : $prepared;
	}

	/**
	 * Admit theme-relative writes; the resolver checks the canonical PHP scaffold.
	 *
	 * Dot-files are admitted only through the static-extension allowlist, so the
	 * importer's own source provenance JSON passes while server configuration
	 * such as .htaccess or .user.ini does not.
	 */
	private static function valid_plan_write_target( mixed $target ): bool {
		if ( ! is_string( $target ) || ! WordPressSitePlan::safePath( $target ) || str_contains( $target, '\\' ) || preg_match( '#[\x00-\x1f\x7f:]|[. ](?:/|$)#', $target ) ) {
			return false;
		}
		if ( in_array( $target, array( 'functions.php', 'document-canvas.php' ), true ) ) {
			return true;
		}
		return ( Static_Site_Importer_Content_Policy::is_static_path( $target ) || str_ends_with( $target, '.bin' ) ) && ! preg_match( '/\.(?:php\d*|phtml|phar)\./i', basename( $target ) );
	}

	/** Append generated text to the theme files the plan already writes. */
	private static function with_appended_payload( array $resolved, array $targets, string $append ): array {
		if ( '' === $append ) {
			return $resolved;
		}
		foreach ( $resolved['writes'] as &$write ) {
			if ( ! in_array( $write['target_path'] ?? '', $targets, true ) ) {
				continue;
			}
			$data = (string) ( $write['payload']['data'] ?? '' );
			if ( 'base64' === ( $write['payload']['encoding'] ?? '' ) ) {
				$data = (string) base64_decode( $data, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Declared theme file payload.
			}
			$write['payload']      = array(
				'encoding' => 'utf8',
				'data'     => $data . $append,
			);
			$write['payload_hash'] = hash( 'sha256', $data . $append );
		}
		unset( $write );
		return $resolved;
	}

	/** Add the importer-owned report targets before canonical destination preflight. */
	public static function with_report_destinations( array $args ): array {
		$theme_dir = trailingslashit( get_theme_root() ) . Static_Site_Importer_Site_Identity::sanitize_slug( (string) ( $args['slug'] ?? '' ) );
		if ( Static_Site_Importer_Import_Destination::EXISTING_THEME === ( $args['destination'] ?? '' ) ) {
			$args['report_destinations']          = array();
			$args['external_report_destinations'] = array();
			return $args;
		}
		$reports = array( $theme_dir . '/' . Static_Site_Importer_Import_Destination::MANIFEST_FILE );
		if ( ! empty( $args['write_theme_report_artifacts'] ) ) {
			$reports = array_merge( $reports, array( $theme_dir . '/import-report.json', $theme_dir . '/import-validation-result.json', $theme_dir . '/finding-packets.json' ) );
		}
		$external = array();
		if ( ! empty( $args['report'] ) ) {
			$external = array( (string) $args['report'], trailingslashit( dirname( (string) $args['report'] ) ) . 'import-validation-result.json', trailingslashit( dirname( (string) $args['report'] ) ) . 'finding-packets.json' );
			$reports  = array_merge( $reports, $external );
		}
		$args['report_destinations']          = $reports;
		$args['external_report_destinations'] = $external;
		return $args;
	}

	/**
	 * Verify all reference-backed payloads before related runtime work begins.
	 *
	 * The success marker is intentionally ephemeral: it is neither part of the
	 * canonical plan hash nor projected into materialization receipts. Individual
	 * writes still reread and verify their payload immediately before mutation.
	 *
	 * @param array<string,mixed> $prepared Prepared materialization state.
	 * @return array<string,mixed> Prepared state or a rejected receipt.
	 */
	public static function admit_prepared( array $prepared ): array {
		if ( 'prepared' !== ( $prepared['status'] ?? '' ) || ! isset( $prepared['resolved']['writes'] ) || ! is_array( $prepared['resolved']['writes'] ) ) {
			return array(
				'status'  => 'rejected',
				'receipt' => Static_Site_Importer_Site_Plan_Receipt::receipt(
					'rejected',
					array(
						'plan'             => isset( $prepared['plan'] ) && is_array( $prepared['plan'] ) ? $prepared['plan'] : array(),
						'plan_identity'    => is_array( $prepared['plan_identity'] ?? null ) ? $prepared['plan_identity'] : array(),
						'diagnostics'      => array( array( 'reason_code' => 'invalid_prepared_state' ) ),
						'failure_reason'   => 'invalid_prepared_state',
						'applied'          => array(
							'posts'                => array(),
							'files'                => array(),
							'operations'           => array(),
							'runtime_declarations' => array(
								'asset_publications' => array(),
								'entity_bindings'    => array(),
							),
						),
						'skipped'          => array(),
						'existing_matches' => array( 'pages' => array() ),
					)
				),
			);
		}
		if ( ! empty( $prepared['payload_references_admitted'] ) ) {
			return $prepared;
		}
		$references = self::verify_payload_references( $prepared['resolved']['writes'], is_object( $prepared['payload_reader'] ?? null ) ? $prepared['payload_reader'] : null );
		if ( is_wp_error( $references ) ) {
			$prepared['diagnostics'][]  = array( 'reason_code' => $references->get_error_code() );
			$prepared['failure_reason'] = $references->get_error_code();
			return array(
				'status'  => 'rejected',
				'receipt' => Static_Site_Importer_Site_Plan_Receipt::receipt( 'rejected', $prepared ),
			);
		}
		$prepared['payload_references_admitted'] = true;
		return $prepared;
	}

	/** Return a non-mutating receipt for a rejected strategy before destination preflight. */
	public static function failed_strategy_receipt( array $plan, array $args, WP_Error $error ): array {
		$state = array(
			'plan'                  => $plan,
			'plan_identity'         => self::plan_identity( $plan ),
			'receipt_instance_id'   => Static_Site_Importer_Site_Plan_Receipt::receipt_instance_id(),
			'diagnostics'           => array( array( 'reason_code' => $error->get_error_code() ) ),
			'failure_reason'        => $error->get_error_code(),
			'applied'               => array(
				'posts'                => array(),
				'files'                => array(),
				'operations'           => array(),
				'runtime_declarations' => array(
					'asset_publications' => array(),
					'entity_bindings'    => array(),
				),
			),
			'skipped'               => array(),
			'existing_matches'      => array( 'pages' => array() ),
			'args'                  => $args,
			'theme_materialization' => is_array( $error->get_error_data() ) && isset( $error->get_error_data()['theme_materialization'] ) && is_array( $error->get_error_data()['theme_materialization'] ) ? $error->get_error_data()['theme_materialization'] : Static_Site_Importer_Site_Plan_Receipt::strategy_evidence( $args ),
		);
		return array(
			'status'  => 'rejected',
			'receipt' => Static_Site_Importer_Site_Plan_Receipt::receipt( 'rejected', $state ),
		);
	}

	/**
	 * Recheck mutable destinations without repeating canonical validation and resolution.
	 *
	 * @param array<string,mixed> $prepared Previously validated immutable projection.
	 * @return array<string,mixed>
	 */
	public static function refresh_prepared_destination( array $prepared ): array {
		$plan           = $prepared['plan'] ?? null;
		$base_resolved  = $prepared['base_resolved'] ?? null;
		$args           = isset( $prepared['args'] ) && is_array( $prepared['args'] ) ? $prepared['args'] : array();
		$payload_reader = is_object( $prepared['payload_reader'] ?? null ) ? $prepared['payload_reader'] : null;
		if ( ! is_array( $plan ) || ! is_array( $base_resolved ) || ! Static_Site_Importer_Site_Plan_Receipt::valid_receipt_instance_id( $prepared['receipt_instance_id'] ?? null ) || self::plan_identity( $plan ) !== ( $prepared['plan_identity'] ?? null ) || self::prepared_resolved_projection_hash( $base_resolved ) !== ( $prepared['prepared_resolved_projection_hash'] ?? '' ) ) {
			return array(
				'status'  => 'rejected',
				'receipt' => Static_Site_Importer_Site_Plan_Receipt::receipt(
					'rejected',
					array(
						'plan'             => is_array( $plan ) ? $plan : array(),
						'plan_identity'    => array(),
						'diagnostics'      => array( array( 'reason_code' => 'prepared_projection_changed' ) ),
						'failure_reason'   => 'prepared_projection_changed',
						'applied'          => array(
							'posts'                => array(),
							'files'                => array(),
							'operations'           => array(),
							'runtime_declarations' => array(
								'asset_publications' => array(),
								'entity_bindings'    => array(),
							),
						),
						'skipped'          => array(),
						'existing_matches' => array( 'pages' => array() ),
					)
				),
			);
		}

		$destination   = isset( $prepared['destination'] ) && is_array( $prepared['destination'] ) ? $prepared['destination'] : null;
		$recheck_error = '';
		if ( null !== $destination && Static_Site_Importer_Import_Destination::EXISTING_THEME === ( $destination['mode'] ?? '' ) ) {
			// Mutable existing destinations are rechecked against the site's own
			// active theme and companion publication root before writing.
			$rechecked = Static_Site_Importer_Import_Destination::normalize( $args );
			if ( is_wp_error( $rechecked ) ) {
				$recheck_error = (string) $rechecked->get_error_code();
			} elseif ( $rechecked !== $destination ) {
				$recheck_error = 'prepared_destination_changed';
			}
		} else {
			$destination = null;
		}
		if ( null === $destination ) {
			$slug        = Static_Site_Importer_Site_Identity::sanitize_slug( (string) ( $args['slug'] ?? '' ) );
			$theme_uri   = trailingslashit( get_theme_root_uri() ) . $slug;
			$theme_dir   = trailingslashit( get_theme_root() ) . $slug;
			$destination = array(
				'mode'               => Static_Site_Importer_Import_Destination::GENERATED_THEME,
				'slug'               => $slug,
				'theme_dir'          => $theme_dir,
				'theme_uri'          => $theme_uri,
				'owns_theme'         => true,
				'permits_activation' => true,
			);
		} else {
			$slug      = (string) $destination['slug'];
			$theme_dir = (string) ( $destination['asset_dir'] ?? $destination['theme_dir'] );
			$theme_uri = (string) ( $destination['asset_uri'] ?? $destination['theme_uri'] );
		}
		$state = array(
			'plan'                              => $plan,
			'plan_identity'                     => $prepared['plan_identity'],
			'receipt_instance_id'               => $prepared['receipt_instance_id'],
			'editability_report'                => $prepared['editability_report'] ?? array(),
			'design_system'                     => $prepared['design_system'] ?? array(),
			'base_resolved'                     => $base_resolved,
			'prepared_resolved_projection_hash' => $prepared['prepared_resolved_projection_hash'],
			'resolved'                          => $base_resolved,
			'diagnostics'                       => array(),
			'applied'                           => array(
				'posts'                => array(),
				'files'                => array(),
				'operations'           => array(),
				'runtime_declarations' => array(
					'asset_publications' => array(),
					'entity_bindings'    => array(),
				),
			),
			'skipped'                           => array(),
			'existing_matches'                  => array( 'pages' => array() ),
			'report_destinations'               => isset( $args['report_destinations'] ) && is_array( $args['report_destinations'] ) ? $args['report_destinations'] : array(),
			'external_report_destinations'      => isset( $args['external_report_destinations'] ) && is_array( $args['external_report_destinations'] ) ? $args['external_report_destinations'] : array(),
			'theme_dir'                         => $theme_dir,
			'destination'                       => $destination,
			'theme'                             => array(
				'name'              => (string) ( $prepared['theme']['name'] ?? '' ) !== '' ? (string) $prepared['theme']['name'] : (string) ( $args['name'] ?? '' ),
				'slug'              => $slug,
				'dir'               => $theme_dir,
				'uri'               => $theme_uri,
				'asset_publication' => Static_Site_Importer_Asset_Publication::asset_publication_receipt( $destination, $theme_dir, $theme_uri, '' ),
			),
			'args'                              => $args,
			'payload_reader'                    => $payload_reader,
			'font_overlay'                      => isset( $prepared['font_overlay'] ) && is_array( $prepared['font_overlay'] ) ? $prepared['font_overlay'] : null,
			'internal_link_overlay'             => isset( $prepared['internal_link_overlay'] ) && is_array( $prepared['internal_link_overlay'] ) ? $prepared['internal_link_overlay'] : null,
			'default_content'                   => isset( $prepared['default_content'] ) && is_array( $prepared['default_content'] ) ? $prepared['default_content'] : array(),
			'rollback'                          => array(
				'posts'   => array(),
				'files'   => array(),
				'options' => array(),
			),
			'preparation'                       => array(
				'canonical_validations'       => 1,
				'plan_resolutions'            => 1,
				'destination_preflights'      => 2,
				'immutable_projection_reused' => true,
			),
		);

		try {
			if ( '' !== $recheck_error ) {
				// ssi-error-class: propagated
				throw new InvalidArgumentException( $recheck_error );
			}
			if ( '' === $slug ) {
				// ssi-error-class: integrity
				throw new InvalidArgumentException( 'invalid_theme_slug' );
			}
			if ( Static_Site_Importer_Import_Destination::EXISTING_THEME === ( $destination['mode'] ?? '' ) ) {
				// Revalidate the host theme instead of the generated theme root
				// the destination does not own.
				if ( ! is_dir( (string) $destination['theme_dir'] ) ) {
					// ssi-error-class: operational
					throw new InvalidArgumentException( 'theme_destination_not_ready' );
				}
			} else {
				$rechecked = Static_Site_Importer_Import_Destination::normalize(
					array(
						'destination' => Static_Site_Importer_Import_Destination::GENERATED_THEME,
						'slug'        => $slug,
					)
				);
				if ( is_wp_error( $rechecked ) ) {
					$state['preflight_error'] = $rechecked;
					// ssi-error-class: propagated
					throw new InvalidArgumentException( (string) $rechecked->get_error_code() );
				}
			}
			if ( is_link( $theme_dir ) || ( file_exists( $theme_dir ) && ! is_dir( $theme_dir ) ) ) {
				// ssi-error-class: integrity
				throw new InvalidArgumentException( 'unsafe_theme_destination' );
			}
			if ( ( $prepared['theme']['dir'] ?? null ) !== $theme_dir || ( $prepared['theme']['uri'] ?? null ) !== $theme_uri ) {
				// ssi-error-class: integrity
				throw new InvalidArgumentException( 'prepared_destination_changed' );
			}
			self::apply_runtime_entity_bindings( $state['resolved'], isset( $args['runtime_entity_bindings'] ) && is_array( $args['runtime_entity_bindings'] ) ? $args['runtime_entity_bindings'] : array(), $state['applied']['runtime_declarations']['entity_bindings'], $state['diagnostics'] );
			self::admit_quality_budget( $state );
			self::mark_native_archive_routes( $state );
			// Only validated destination declarations may await installation. Persistence
			// repeats admission against the real registry before writing any documents.
			$state['block_admission_cache'] = $prepared['block_admission_cache'] ?? array();
			self::admit_block_documents( $state, self::pending_block_names( $state ) );
			self::preflight_state( $state, ! empty( $args['overwrite'] ), (string) ( $args['import_run_id'] ?? '' ) );
		} catch ( InvalidArgumentException $error ) {
			return self::rejected_preparation( $state, $error );
		}

		$state['status'] = 'prepared';
		return $state;
	}

	/**
	 * Report a rejected preparation with its public reason.
	 *
	 * @param array<string,mixed>      $state Preparation state.
	 * @param InvalidArgumentException $error Rejection.
	 * @return array{status:string,receipt:array<string,mixed>}
	 */
	private static function rejected_preparation( array $state, InvalidArgumentException $error ): array {
		if ( isset( $state['preflight_error'] ) && is_wp_error( $state['preflight_error'] ) ) {
			return array(
				'status'  => 'rejected',
				'receipt' => Static_Site_Importer_Site_Plan_Receipt::rejected_receipt_from_error( $state, $state['preflight_error'] ),
			);
		}
		$diagnostic = array( 'reason_code' => $error->getMessage() );
		if ( 'quality_budget_failed' === $error->getMessage() ) {
			$diagnostic['quality_budget'] = $state['quality_budget_admission'];
		}
		$state['diagnostics'][]  = $diagnostic;
		$state['failure_reason'] = $error->getMessage();
		return array(
			'status'  => 'rejected',
			'receipt' => Static_Site_Importer_Site_Plan_Receipt::receipt( 'rejected', $state ),
		);
	}

	/**
	 * Bind uploaded attachments to an admitted preparation.
	 *
	 * The plan is not prepared again: only values that reference an uploaded
	 * asset change. Pages keep their planned destinations, which media cannot
	 * alter. Provider fragments and the composed theme writes derive from bound
	 * values, so those are reapplied.
	 *
	 * @param array<string,mixed>                    $prepared    Admitted preparation.
	 * @param array<string,array{id:int,url:string}> $resolutions Uploaded attachments by asset token.
	 * @return array<string,mixed> Prepared state or a rejected receipt.
	 */
	public static function bind_attachments( array $prepared, array $resolutions ): array {
		$state                = $prepared;
		$args                 = $state['args'];
		$known                = $state['diagnostics'];
		$state['diagnostics'] = array();
		try {
			$binding                                  = new Static_Site_Importer_Attachment_Binding( $state['plan'], (string) $state['theme']['uri'], $resolutions );
			$bindings                                 = $binding->entity_bindings( is_array( $args['runtime_entity_bindings'] ?? null ) ? $args['runtime_entity_bindings'] : array() );
			$state['args']['runtime_entity_bindings'] = $bindings;

			$resolved = $binding->resolved( $state['base_resolved'] );
			if ( is_array( $args['theme_runtime_payload'] ?? null ) ) {
				// The theme preview is listed after the runtime package files.
				$preview            = static fn( array $write ): bool => 'static-site-importer' === ( $write['producer'] ?? '' ) && 'screenshot.png' === $write['target_path'];
				$resolved['writes'] = array_merge( array_filter( $resolved['writes'], static fn( array $write ): bool => ! $preview( $write ) ), array_filter( $resolved['writes'], $preview ) );
			}
			if ( Static_Site_Importer_Theme_Materialization_Strategy::CLASSIC === $args['theme_materialization'] ) {
				$resolved = Static_Site_Importer_Classic_Theme_Projection::with_attachment_writes( $resolved, $state['base_resolved'], $args['classic_theme_projection'], (string) $state['theme']['uri'], (string) $state['theme']['name'], is_array( $args['artifact_provenance'] ?? null ) ? $args['artifact_provenance'] : array() );
			}
			$state['base_resolved']                     = $resolved;
			$state['prepared_resolved_projection_hash'] = self::prepared_resolved_projection_hash( $resolved );

			$state['applied']['runtime_declarations']['entity_bindings'] = array();
			self::apply_runtime_entity_bindings( $resolved, $bindings, $state['applied']['runtime_declarations']['entity_bindings'], $state['diagnostics'] );
			// Page planning describes the destination; media changes only page content.
			foreach ( $resolved['pages'] as $index => $page ) {
				$planned = $state['resolved']['pages'][ $index ];
				foreach ( array( 'resolved_block_markup', 'materialized_block_markup', 'document_metadata' ) as $field ) {
					if ( array_key_exists( $field, $page ) ) {
						$planned[ $field ] = $page[ $field ];
					} elseif ( 'materialized_block_markup' === $field ) {
						// Replay the admitted fallback against the newly bound source.
						unset( $planned[ $field ] );
					}
				}
				if ( isset( $page['metadata']['post_meta'] ) ) {
					$planned['metadata']['post_meta'] = $page['metadata']['post_meta'];
				}
				$resolved['pages'][ $index ] = $planned;
			}
			$resolved['operations'] = $state['resolved']['operations'];
			$state['resolved']      = $resolved;
			self::admit_quality_budget( $state );
			self::admit_block_documents( $state, self::pending_block_names( $state ), $binding );
			self::sync_admitted_pages( $state );
			// Overlays composed from the unbound writes are stale. Provider layout
			// reads only stylesheets and the bootstrap, which media often leaves alone.
			unset( $state['font_overlay'], $state['internal_link_overlay'] );
			if ( self::stylesheet_and_bootstrap_hashes( $prepared['base_resolved']['writes'] ) !== self::stylesheet_and_bootstrap_hashes( $state['base_resolved']['writes'] ) ) {
				unset( $state['provider_layout_overlay_writes'] );
			}
			self::preflight_writes( $state, ! empty( $args['overwrite'] ), (string) ( $args['import_run_id'] ?? '' ) );
		} catch ( InvalidArgumentException $error ) {
			return self::rejected_preparation( $state, $error );
		}
		$known = array_values( array_filter( $known, static fn( array $row ): bool => 'unregistered_block_degraded' !== ( $row['reason_code'] ?? '' ) ) );
		foreach ( $state['diagnostics'] as $diagnostic ) {
			if ( ! in_array( $diagnostic, $known, true ) ) {
				$known[] = $diagnostic;
			}
		}
		$state['diagnostics'] = $known;
		return $state;
	}

	/**
	 * Payload hashes of the writes provider layout overlays compose from.
	 *
	 * @param array<int,array<string,mixed>> $writes Resolved writes.
	 * @return array<string,string>
	 */
	private static function stylesheet_and_bootstrap_hashes( array $writes ): array {
		return array_filter( array_column( $writes, 'payload_hash', 'target_path' ), static fn( string $target ): bool => 'functions.php' === $target || str_ends_with( $target, '.css' ), ARRAY_FILTER_USE_KEY );
	}

	/**
	 * Evaluate the quality budget against the bound projection.
	 *
	 * @param array<string,mixed> $state Preparation state with entity bindings applied.
	 * @throws InvalidArgumentException When a production budget rejects the import.
	 */
	private static function admit_quality_budget( array &$state ): void {
		$state['quality_budget_admission'] = Static_Site_Importer_Quality_Budget_Admission::evaluate( $state['plan'], $state['resolved'], $state['args'], array(), Static_Site_Importer_Quality_Budget_Admission::applied_entity_bindings( $state ) );
		if ( Static_Site_Importer_Quality_Budget_Admission::rejects_materialization( $state['quality_budget_admission'] ) ) {
			// ssi-error-class: propagated
			throw new InvalidArgumentException( 'quality_budget_failed' );
		}
	}

	/**
	 * Blocks the generated theme runtime will register once installed.
	 *
	 * @param array<string,mixed> $state Preparation state.
	 * @return array<int,string>
	 * @throws InvalidArgumentException When the runtime package is rejected.
	 */
	private static function pending_block_names( array &$state ): array {
		$declared = $state['args']['declared_pending_block_names'] ?? array();
		if ( ! is_array( $state['args']['theme_runtime_payload'] ?? null ) ) {
			return $declared;
		}
		require_once __DIR__ . '/class-static-site-importer-generated-runtime-package.php';
		$package = Static_Site_Importer_Generated_Runtime_Package::theme( $state['args']['theme_runtime_payload'], (string) $state['theme']['slug'] );
		if ( is_wp_error( $package ) ) {
			$state['preflight_error'] = $package;
			// ssi-error-class: propagated
			throw new InvalidArgumentException( (string) $package->get_error_code() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal reason code, never rendered here.
		}
		return array_values( array_unique( array_merge( $declared, $package['block_names'] ) ) );
	}

	/** @param array $state */
	public static function preflight_state( array &$state, bool $overwrite, string $import_run_id = '' ): void {
		if ( Static_Site_Importer_Theme_Materialization_Strategy::CLASSIC !== ( $state['args']['theme_materialization'] ?? null ) ) {
			require_once __DIR__ . '/class-static-site-importer-navigation-entity-materializer.php';
			require_once __DIR__ . '/class-static-site-importer-synced-pattern-materializer.php';
			$entity_error = Static_Site_Importer_Navigation_Entity_Materializer::preflight( $state['resolved'] ) ?? Static_Site_Importer_Synced_Pattern_Materializer::preflight( $state['resolved'] );
			if ( $entity_error ) {
				// ssi-error-class: propagated
				throw new InvalidArgumentException( esc_html( (string) $entity_error->get_error_code() ) );
			}
		}
		require_once __DIR__ . '/class-static-site-importer-page-choices.php';
		Static_Site_Importer_Page_Choices::prepare( $state );
		$pages_by_route      = array();
		$state['page_ids']   = array();
		$state['source_ids'] = array();
		self::mark_native_archive_routes( $state );
		self::plan_synthetic_hierarchy_parents( $state );
		self::serve_core_suffixed_page_slugs( $state['resolved']['pages'] );
		foreach ( $state['resolved']['pages'] as &$page ) {
			// Blocks Engine proves a source body that renders nothing with
			// empty_source_body; that page keeps its empty content.
			if ( Static_Site_Importer_Theme_Materialization_Strategy::CLASSIC !== ( $state['args']['theme_materialization'] ?? null ) && ( ! isset( $page['resolved_block_markup'] ) || ! is_string( $page['resolved_block_markup'] ) || ( '' === trim( $page['resolved_block_markup'] ) && true !== ( $page['empty_source_body'] ?? null ) ) ) ) {
				// ssi-error-class: representability:page
				throw new InvalidArgumentException( 'page_missing_final_block_markup' );
			}
			$route = (string) ( $page['route']['path'] ?? '' );
			if ( false === ( $page['selected'] ?? true ) ) {
				continue;
			}
			if ( isset( $pages_by_route[ $route ] ) ) {
				// ssi-error-class: integrity
				throw new InvalidArgumentException( 'duplicate_page_route' );
			}
			$pages_by_route[ $route ] = true;
			// Native archive routes were claimed (and conflict-checked) from plan
			// entities by mark_native_archive_routes().
			if ( ! empty( $page['skip_materialization'] ) ) {
				continue;
			}

			// Supported producer declarations take precedence over date inference.
			// Classification runs once here so the existing-match, conflict, and
			// materialize paths read one value.
			$classification                            = Static_Site_Importer_Document_Type_Classifier::classify( $page, $state['diagnostics'] );
			$page['post_type']                         = $classification['post_type'];
			$page['metadata']['detected_date']         = $classification['date'];
			$page['metadata']['classification_signal'] = $classification['signal'];
			$existing                                  = Static_Site_Importer_Site_Plan_Persistence::reconciled_post( $page['reconciliation_identity'], Static_Site_Importer_Document_Type_Classifier::POST_TYPES );
			$route_occupant                            = '' === trim( $route, '/' ) ? null : Static_Site_Importer_Route_Occupant::find( $route, $page['post_type'] );
			if ( $existing && ( ! $route_occupant || (int) $route_occupant->ID === (int) $existing->ID ) ) {
				$page = self::plan_existing_page( $state, $page, $existing, 'reconciliation_identity_match' );
				continue;
			}
			$conflict             = '' === trim( $route, '/' ) ? null : Static_Site_Importer_Route_Occupant::find( $route, $page['post_type'] );
			$default_content_seed = $conflict && 'existing_theme' !== ( $state['args']['destination'] ?? '' ) && Static_Site_Importer_Default_Content::is_untouched_seed( $state['default_content'], $conflict );
			// A required dependency's install or activation may have created this
			// page earlier in the same run (a commerce dependency seeds its own
			// checkout page). The run owns that content, so admit it without an
			// overwrite decision; anything that predates the run still conflicts.
			$dependency_created = $conflict && ! $default_content_seed && self::post_created_by_dependency_materialization( $conflict, $state['args'] );
			if ( $conflict && ! $overwrite && ! self::post_belongs_to_run( $conflict, $import_run_id ) && ! $default_content_seed && ! $dependency_created ) {
				$message    = sprintf( 'Route %s is occupied.', $route );
				$diagnostic = array(
					'reason_code' => 'post_conflict',
					'route'       => $route,
				);
				if ( function_exists( 'current_user_can' ) && current_user_can( 'read_post', (int) $conflict->ID ) ) {
					$reason                 = Static_Site_Importer_Default_Content::declined_adoption_reason( $state['default_content'], $conflict );
					$message                = sprintf( 'Route %s is occupied by post %d (type %s, status %s); seed adoption declined: %s.', $route, $conflict->ID, $conflict->post_type, $conflict->post_status, $reason );
					$diagnostic            += array(
						'post_id'                  => (int) $conflict->ID,
						'post_type'                => $conflict->post_type,
						'post_status'              => $conflict->post_status,
						'declined_adoption_reason' => $reason,
					);
					$page['occupying_post'] = array(
						'ID'     => (int) $conflict->ID,
						'type'   => $conflict->post_type,
						'status' => $conflict->post_status,
						'title'  => $conflict->post_title,
					);
				}
				// ssi-error-class: integrity
				$state['conflict_messages'][] = $message;
				$state['diagnostics'][]       = $diagnostic;
				$page['action']               = 'conflict';
				$suffix                       = 2;
				$base                         = trailingslashit( dirname( rtrim( $route, '/' ) ) );
				do {
					$suggestion = $page['slug'] . '-' . ( $suffix++ );
				} while ( Static_Site_Importer_Route_Occupant::find( $base . $suggestion . '/', $page['post_type'] ) );
				$page['suggested_slug'] = $suggestion;
				continue;
			}
			if ( $conflict ) {
				$page = self::plan_existing_page( $state, $page, $conflict, $default_content_seed ? 'default_content_seed_match' : ( $dependency_created ? 'dependency_created_match' : 'canonical_route_match' ) );
			}
		}
		unset( $page );
		if ( in_array( 'conflict', array_column( $state['resolved']['pages'], 'action' ), true ) ) {
			$state['preflight_error'] = new WP_Error( 'post_conflict', implode( ' ', $state['conflict_messages'] ), array( 'diagnostics' => array_values( array_filter( $state['diagnostics'], static fn( array $row ): bool => 'post_conflict' === ( $row['reason_code'] ?? '' ) ) ) ) );
			// ssi-error-class: integrity
			throw new InvalidArgumentException( 'post_conflict' );
		}
		require_once __DIR__ . '/class-static-site-importer-existing-theme-navigation.php';
		Static_Site_Importer_Existing_Theme_Navigation::prepare( $state );
		$state['ordered_pages'] = self::parent_ordered_pages( $state['resolved']['pages'], $import_run_id );
		if ( null === $state['ordered_pages'] ) {
			// ssi-error-class: representability:page
			throw new InvalidArgumentException( 'invalid_page_parent_identity' );
		}
		foreach ( $state['resolved']['operations'] as $operation ) {
			if ( 'create_page' === $operation['kind'] ) {
				continue;
			}
			if ( 'site_reading' !== $operation['kind'] || ( ! isset( $state['page_ids'][ $operation['front_page_reconciliation_identity'] ] ) && ! self::page_exists_in_plan( $state['resolved']['pages'], $operation['front_page_reconciliation_identity'] ) ) ) {
				// ssi-error-class: programmer
				throw new InvalidArgumentException( 'unsupported_operation' );
			}
		}
		self::preflight_writes( $state, $overwrite, $import_run_id );
	}

	/**
	 * Compose the theme writes and their overlays, then check every destination.
	 *
	 * @param array<string,mixed> $state         Preparation state with planned pages.
	 * @param bool                $overwrite     Whether existing files may be replaced.
	 * @param string              $import_run_id Import run that may own existing files.
	 * @throws InvalidArgumentException When composition or a destination is rejected.
	 */
	private static function preflight_writes( array &$state, bool $overwrite, string $import_run_id ): void {
		// Capture before native gallery replacement, while stylesheet composition is
		// still pending. Keep the same validated artifacts as product binding receipts.
		$capture = Static_Site_Importer_Entity_Materializer_Registry::operation( 'capture_page_presentations' );
		if ( null !== $capture ) {
			$composed_overlays = $state['args']['provider_layout_overlays'] ?? array();
			$capture( $state );
			if ( ( $state['args']['provider_layout_overlays'] ?? array() ) !== $composed_overlays ) {
				unset( $state['provider_layout_overlay_writes'] );
			}
		}
		$overlay_writes = $state['provider_layout_overlay_writes'] ?? Static_Site_Importer_Site_Plan_Persistence::provider_layout_stylesheet_writes( $state, $state['args']['provider_layout_overlays'] ?? array() );
		if ( is_wp_error( $overlay_writes ) ) {
			// ssi-error-class: integrity
			throw new InvalidArgumentException( 'provider_layout_overlay_rejected' );
		}
		$state['provider_layout_overlay_writes'] = $overlay_writes;
		$font_resolved                           = $state['resolved'];
		foreach ( $font_resolved['writes'] as &$write ) {
			$path = $state['theme_dir'] . '/' . (string) ( $write['target_path'] ?? '' );
			if ( isset( $overlay_writes[ $path ] ) ) {
				$write['payload']      = array(
					'encoding' => 'utf8',
					'data'     => $overlay_writes[ $path ],
				);
				$write['payload_hash'] = hash( 'sha256', $overlay_writes[ $path ] );
			}
		}
		unset( $write );
		$font_overlay = isset( $state['font_overlay'] ) && is_array( $state['font_overlay'] )
			? $state['font_overlay']
			: Static_Site_Importer_Font_Materializer::prepare_overlay(
				! empty( $state['args']['page_ready_checkpoint'] ) ? array() : ( is_array( $state['plan']['theme']['font_materialization'] ?? null ) ? $state['plan']['theme']['font_materialization'] : array() ),
				$font_resolved
			);
		if ( is_wp_error( $font_overlay ) ) {
			$state['preflight_error'] = $font_overlay;
			// ssi-error-class: propagated
			throw new InvalidArgumentException( sanitize_key( (string) $font_overlay->get_error_code() ) );
		}
		$internal_link_overlay          = isset( $state['internal_link_overlay'] ) && is_array( $state['internal_link_overlay'] )
			? $state['internal_link_overlay']
			: ( is_array( $state['args']['theme_runtime_payload'] ?? null )
				? array(
					'status' => 'skipped',
					'reason' => 'theme_runtime_package_owns_internal_links',
					'writes' => array(),
				)
				: Static_Site_Importer_Internal_Link_Runtime::prepare_interaction_overlay( $font_resolved, $font_overlay, (string) ( $state['args']['slug'] ?? '' ) ) );
		$state['font_overlay']          = $font_overlay;
		$state['viewport_metadata']     = Static_Site_Importer_Viewport_Metadata::report( $font_resolved );
		$state['internal_link_overlay'] = $internal_link_overlay;
		$state['composed_theme_writes'] = array_merge( $overlay_writes, Static_Site_Importer_Asset_Publication::font_overlay_writes( $state['theme_dir'], $font_overlay ), Static_Site_Importer_Site_Plan_Persistence::overlay_writes( $state['theme_dir'], $internal_link_overlay ) );
		// Language ownership: core emits <html lang> from the site language; only
		// pages in another language replay their source lang.
		Static_Site_Importer_Site_Language::compose_runtime_ownership( $state );
		Static_Site_Importer_Site_Identity::compose_title_separator( $state );
		foreach ( $state['resolved']['writes'] as $write ) {
			if ( null !== Static_Site_Importer_Site_Plan_Persistence::payload_reference( $write ) && ! Static_Site_Importer_Site_Plan_Persistence::valid_payload_reference( Static_Site_Importer_Site_Plan_Persistence::payload_reference( $write ) ) ) {
				// ssi-error-class: integrity
				throw new InvalidArgumentException( 'payload_reference_invalid' );
			}
			if ( ! Static_Site_Importer_Import_Destination::permits_write( $state['destination'], (string) ( $write['kind'] ?? '' ) ) ) {
				continue;
			}
			$path = $state['theme_dir'] . '/' . $write['target_path'];
			if ( 0 === strcasecmp( $write['target_path'], Static_Site_Importer_Import_Destination::MANIFEST_FILE ) || ! Static_Site_Importer_Site_Plan_Persistence::safe_destination( $state['theme_dir'], $write['target_path'] ) ) {
				// ssi-error-class: integrity
				throw new InvalidArgumentException( 'unsafe_destination_path' );
			}
			if ( is_dir( $path ) || ( file_exists( $path ) && ! $overwrite && ! self::theme_belongs_to_run( $state['theme_dir'], $import_run_id ) && Static_Site_Importer_Site_Plan_Persistence::file_hash( $path ) !== Static_Site_Importer_Site_Plan_Persistence::payload_hash( $write ) && ( ! isset( $state['composed_theme_writes'][ $path ] ) || Static_Site_Importer_Site_Plan_Persistence::file_hash( $path ) !== hash( 'sha256', $state['composed_theme_writes'][ $path ] ) ) && ( 'functions.php' !== $write['target_path'] || ! Static_Site_Importer_Theme_Bootstrap_Files::holds_source( $state['theme_dir'], $state['composed_theme_writes'][ $path ] ?? Static_Site_Importer_Site_Plan_Persistence::payload_data( $write ) ) ) ) ) {
				if ( isset( $overlay_writes[ $path ] ) ) {
					// ssi-error-class: integrity
					throw new InvalidArgumentException( 'provider_layout_overlay_rejected' );
				}
				// ssi-error-class: integrity
				throw new InvalidArgumentException( 'file_conflict' );
			}
		}
		// Overlay-only targets have no canonical plan write to guard them.
		$planned_paths = array_map( static fn( array $write ): string => $state['theme_dir'] . '/' . (string) ( $write['target_path'] ?? '' ), $state['resolved']['writes'] );
		foreach ( array_diff( array_map( 'strval', array_keys( $overlay_writes ) ), $planned_paths ) as $path ) {
			$composed = $state['composed_theme_writes'][ $path ] ?? $overlay_writes[ $path ];
			if ( is_dir( $path ) || ( file_exists( $path ) && ! $overwrite && ! self::theme_belongs_to_run( $state['theme_dir'], $import_run_id ) && Static_Site_Importer_Site_Plan_Persistence::file_hash( $path ) !== hash( 'sha256', $composed ) ) ) {
				// ssi-error-class: integrity
				throw new InvalidArgumentException( 'provider_layout_overlay_rejected' );
			}
		}
		foreach ( $state['report_destinations'] ?? array() as $path ) {
			$parent = is_string( $path ) ? dirname( $path ) : '';
			while ( '' !== $parent && ! file_exists( $parent ) ) {
				$parent = dirname( $parent );
			}
			if ( ! is_string( $path ) || '' === $path || is_link( $path ) || ( file_exists( $path ) && ! is_writable( $path ) ) || '' === $parent || is_link( $parent ) || ! is_dir( $parent ) || ! is_writable( $parent ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- Preflights native report destinations used by atomic local writes.
				// ssi-error-class: operational
				throw new InvalidArgumentException( 'report_destination_not_ready' );
			}
		}
		foreach ( $state['external_report_destinations'] ?? array() as $path ) {
			if ( ! self::safe_external_report_destination( $path ) ) {
				// ssi-error-class: operational
				throw new InvalidArgumentException( 'report_destination_not_ready' );
			}
		}
	}

	/**
	 * Claim every native archive route the plan declares through its taxonomy
	 * and author entities, before any post writes.
	 *
	 * WordPress serves taxonomy and author archives natively, so no page may
	 * own those routes. Ownership is read from the entities, not plan pages:
	 * current plans carry no page for an archive document, while older plans
	 * still do and have that page excluded from writes here. A page left by an
	 * earlier import (matched by the archive document's page reconciliation
	 * identity) is queued for retirement to draft; any other page at the route
	 * rejects the import unless it is an untouched default-content seed.
	 *
	 * @param array<string,mixed> $state Preparation state.
	 * @throws InvalidArgumentException When an archive route is owned elsewhere or a plan page disagrees with its entity route.
	 */
	private static function mark_native_archive_routes( array &$state ): void {
		$reasons = array(
			'taxonomy' => 'native_taxonomy_archive',
			'author'   => 'native_author_archive',
		);

		$state['skipped'] = array_values(
			array_filter(
				$state['skipped'] ?? array(),
				static fn( $row ): bool => ! is_array( $row ) || ! in_array( $row['reason'] ?? null, $reasons, true )
			)
		);

		$state['archive_page_retirements'] = array();

		$archives = array();
		$sources  = array(
			'taxonomy' => $state['resolved']['taxonomy_entities'] ?? $state['plan']['taxonomy_entities'] ?? array(),
			'author'   => $state['resolved']['author_entities'] ?? $state['plan']['author_entities'] ?? array(),
		);
		foreach ( $sources as $kind => $entities ) {
			foreach ( is_array( $entities ) ? $entities : array() as $entity ) {
				if ( ! is_array( $entity ) || ! is_array( $entity['archive'] ?? null ) || ! is_string( $entity['archive']['source_path'] ?? null ) || '' === $entity['archive']['source_path'] || ! is_string( $entity['archive']['source_route'] ?? null ) ) {
					continue;
				}
				$archives[ $entity['archive']['source_path'] ] = array(
					'kind'  => $kind,
					'route' => $entity['archive']['source_route'],
				);
			}
		}
		$plan_pages = array();
		foreach ( $state['resolved']['pages'] as &$page ) {
			$source_path = (string) ( $page['source_path'] ?? '' );
			if ( ! isset( $archives[ $source_path ] ) ) {
				continue;
			}
			if ( ( $page['route']['path'] ?? null ) !== $archives[ $source_path ]['route'] ) {
				// ssi-error-class: integrity
				throw new InvalidArgumentException( 'taxonomy_archive_route_mismatch' );
			}
			$page['skip_materialization'] = true;
			$plan_pages[ $source_path ]   = (string) ( $page['reconciliation_identity'] ?? '' );
		}
		unset( $page );
		foreach ( $archives as $source_path => $archive ) {
			$route    = (string) $archive['route'];
			$identity = $plan_pages[ $source_path ] ?? WordPressSitePlan::identity( 'page', (string) $source_path, $route );
			$match    = Static_Site_Importer_Site_Plan_Persistence::reconciled_post( $identity, Static_Site_Importer_Document_Type_Classifier::POST_TYPES );
			$conflict = '' === trim( $route, '/' ) ? null : Static_Site_Importer_Route_Occupant::find( $route, 'page' );
			if ( $conflict && ( ! $match || (int) $match->ID !== (int) $conflict->ID ) && ! Static_Site_Importer_Default_Content::is_untouched_seed( $state['default_content'], $conflict ) ) {
				if ( 'author' === $archive['kind'] ) {
					// ssi-error-class: integrity
					throw new InvalidArgumentException( 'author_archive_route_conflict' );
				}
				// ssi-error-class: integrity
				throw new InvalidArgumentException( 'taxonomy_archive_route_conflict' );
			}
			if ( $match ) {
				$state['archive_page_retirements'][] = array(
					'kind'                    => $archive['kind'],
					'planned_existing_id'     => (int) $match->ID,
					'source_path'             => (string) $source_path,
					'reconciliation_identity' => $identity,
				);
			}
			$state['skipped'][] = array(
				'source_path' => (string) $source_path,
				'route'       => $route,
				'reason'      => $reasons[ $archive['kind'] ],
			);
		}
	}

	/**
	 * External report output is a CLI-only operator seam. Every artifact must be
	 * a new file directly beneath one existing, physical directory.
	 */
	public static function safe_external_report_destination( $path ): bool {
		if ( ! is_string( $path ) || '' === $path || str_contains( str_replace( '\\', '/', $path ), '/../' ) || str_starts_with( str_replace( '\\', '/', $path ), '../' ) || str_ends_with( str_replace( '\\', '/', $path ), '/..' ) || str_contains( str_replace( '\\', '/', $path ), '/./' ) ) {
			return false;
		}
		$parent = dirname( $path );
		if ( ! is_dir( $parent ) || is_link( $path ) || file_exists( $path ) || is_link( $parent ) || ! is_writable( $parent ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- Preflights explicit CLI report destinations before atomic local writes.
			return false;
		}
		while ( DIRECTORY_SEPARATOR !== $parent && '.' !== $parent ) {
			if ( is_link( $parent ) ) {
				return false;
			}
			$parent = dirname( $parent );
		}

		return true;
	}

	/**
	 * Index every persisted block document a runtime entity binding may target:
	 * page/post entities, generated templates, shared parts, and synced patterns.
	 *
	 * @param array<string,mixed> $plan Resolved plan.
	 * @return array<string,array{group:string,index:int|string}>
	 */
	public static function runtime_binding_documents( array $plan ): array {
		$documents = array();
		foreach ( array( 'pages', 'templates', 'template_parts', 'synced_patterns' ) as $group ) {
			foreach ( is_array( $plan[ $group ] ?? null ) ? $plan[ $group ] : array() as $index => $document ) {
				if ( is_array( $document ) && is_string( $document['source_path'] ?? null ) && ! isset( $documents[ $document['source_path'] ] ) ) {
					$documents[ $document['source_path'] ] = array(
						'group' => $group,
						'index' => $index,
					);
				}
			}
		}
		return $documents;
	}

	/** Apply exact provider bindings to the resolved projection while retaining canonical plan markup. */
	public static function apply_runtime_entity_bindings( array &$plan, array $bindings, array &$reports, array &$diagnostics ): void {
		$documents = self::runtime_binding_documents( $plan );
		foreach ( $bindings as $binding ) {
			if ( ! is_array( $binding ) ) {
				// ssi-error-class: representability:block
				throw new InvalidArgumentException( 'runtime_entity_binding_invalid' );
			}
		}
		// Locate replacements in the pristine document. Replacing a larger region
		// can remove an earlier occurrence of another binding's search markup.
		$offsets = array();
		foreach ( $bindings as $index => $binding ) {
			$source            = $binding['source_path'] ?? null;
			$document          = is_string( $source ) ? ( $documents[ $source ] ?? null ) : null;
			$search            = $binding['search_block_markup'] ?? null;
			$occurrence        = $binding['occurrence'] ?? null;
			$offsets[ $index ] = null === $document || ! is_string( $search ) || '' === trim( $search ) || ! is_int( $occurrence ) || $occurrence < 1
				? null
				: self::binding_occurrence_offset( (string) ( $plan[ $document['group'] ][ $document['index'] ]['resolved_block_markup'] ?? '' ), $search, $occurrence );
		}
		uksort( $bindings, static fn( $a, $b ): int => $offsets[ $b ] <=> $offsets[ $a ] );
		$seen         = array();
		$part_patches = array();
		$projection   = array();
		foreach ( $bindings as $binding_index => $binding ) {
			$selectors = $binding['superseded_runtime_selectors'] ?? array();
			if ( ! is_array( $binding ) || 'static-site-importer/runtime-entity-binding/v1' !== ( $binding['schema'] ?? null ) || ! is_int( $binding['occurrence'] ?? null ) || $binding['occurrence'] < 1 || ! is_string( $binding['source_path'] ?? null ) || ! isset( $documents[ $binding['source_path'] ] ) || ! is_string( $binding['search_block_markup'] ?? null ) || '' === trim( $binding['search_block_markup'] ) || ! is_string( $binding['replacement_block_markup'] ?? null ) || '' === trim( $binding['replacement_block_markup'] ) || ! is_string( $binding['reconciliation_identity'] ?? null ) || ! preg_match( '/^[a-f0-9]{64}$/', $binding['reconciliation_identity'] ) || isset( $seen[ $binding['reconciliation_identity'] ] ) || ! is_array( $selectors ) ) {
				// ssi-error-class: representability:block
				throw new InvalidArgumentException( 'runtime_entity_binding_invalid' );
			}
			if ( array_key_exists( 'archive_replacement_block_markup', $binding ) && ( ! is_string( $binding['archive_replacement_block_markup'] ) || '' === trim( $binding['archive_replacement_block_markup'] ) ) ) {
				// phpcs:ignore Squiz.Commenting.InlineComment.InvalidEndChar -- Machine-readable error classification.
				// ssi-error-class: representability:block
				throw new InvalidArgumentException( 'runtime_entity_binding_invalid' );
			}
			$selectors = array_values( array_unique( $selectors ) );
			foreach ( $selectors as $selector ) {
				if ( ! is_string( $selector ) || '' === trim( $selector ) || strlen( $selector ) > 1024 ) {
					// ssi-error-class: representability:block
					throw new InvalidArgumentException( 'runtime_entity_binding_invalid' );
				}
			}
			$seen[ $binding['reconciliation_identity'] ] = true;
			self::validate_runtime_entity_binding_fragment( $binding, $diagnostics );
			$group    = $documents[ $binding['source_path'] ]['group'];
			$index    = $documents[ $binding['source_path'] ]['index'];
			$pristine = (string) ( $plan[ $group ][ $index ]['resolved_block_markup'] ?? '' );
			$content  = (string) ( $plan[ $group ][ $index ]['materialized_block_markup'] ?? $pristine );
			$position = $offsets[ $binding_index ];
			if ( null === $position || substr( $content, $position, strlen( $binding['search_block_markup'] ) ) !== $binding['search_block_markup'] ) {
				// ssi-error-class: representability:block
				throw new InvalidArgumentException( 'runtime_entity_binding_cardinality_mismatch' );
			}
			$patch = array(
				'offset'      => $position,
				'search'      => $binding['search_block_markup'],
				'replacement' => $binding['replacement_block_markup'],
			);
			if ( in_array( $group, array( 'templates', 'template_parts' ), true ) ) {
				$part_patches[ $binding['source_path'] ][] = $patch;
			}
			$projection[] = array( $binding, $group, $patch );
			$plan[ $group ][ $index ]['materialized_block_markup'] = substr( $content, 0, $position ) . $binding['replacement_block_markup'] . substr( $content, $position + strlen( $binding['search_block_markup'] ) );
			$reports[ $binding['reconciliation_identity'] ]        = array(
				'status'                           => 'prepared',
				'reconciliation_identity'          => $binding['reconciliation_identity'],
				'source_path'                      => $binding['source_path'],
				'selector'                         => (string) ( $binding['selector'] ?? '' ),
				'role'                             => $binding['role'] ?? '',
				'declaration_id'                   => $binding['declaration_id'] ?? '',
				'fallback_reconciliation_identity' => $binding['fallback_reconciliation_identity'] ?? '',
				'fallback_hash'                    => $binding['fallback_hash'] ?? '',
				'materialized_block_hash'          => $binding['materialized_block_hash'] ?? '',
				'replacement_block_markup'         => $binding['replacement_block_markup'],
				'provider'                         => $binding['provider'] ?? '',
				'superseded_runtime_selectors'     => $selectors,
				'replaced_fallback_identities'     => array_values( array_filter( is_array( $binding['replaced_fallback_identities'] ?? null ) ? $binding['replaced_fallback_identities'] : array(), static fn( $identity ): bool => is_string( $identity ) && 1 === preg_match( '/^[a-f0-9]{64}$/', $identity ) ) ),
				'losses'                           => array_values( array_filter( is_array( $binding['losses'] ?? null ) ? $binding['losses'] : array(), static fn( $loss ): bool => is_array( $loss ) && is_string( $loss['code'] ?? null ) && '' !== $loss['code'] ) ),
			);
		}
		foreach ( $part_patches as $source_path => $patches ) {
			self::apply_template_part_binding_patches( $plan, $documents[ $source_path ]['index'], $patches, $documents[ $source_path ]['group'] );
		}
		$plan = Static_Site_Importer_Entity_Materializer_Registry::filter( 'bound_document_projection', $plan, $documents, $projection );
		foreach ( $reports as &$report ) {
			$document                            = $documents[ $report['source_path'] ];
			$report['materialized_content_hash'] = hash( 'sha256', (string) ( $plan[ $document['group'] ][ $document['index'] ]['materialized_block_markup'] ?? $plan[ $document['group'] ][ $document['index'] ]['resolved_block_markup'] ) );
		}
		unset( $report );
		self::reconcile_variant_form_bindings( $plan, $documents, $reports );
	}

	/**
	 * Reconcile only equivalent forms on routes absorbed by this canonical surface.
	 * Keep exact source identities on the binding so completion still requires its
	 * persisted fragment; neither an unrelated route nor a different form qualifies.
	 *
	 * @param array<string,mixed> $plan      Resolved plan.
	 * @param array<string,array> $documents Binding document index.
	 * @param array<string,array> $reports   Prepared binding reports.
	 */
	private static function reconcile_variant_form_bindings( array $plan, array $documents, array &$reports ): void {
		$fallbacks = $plan['quality']['fallbacks'] ?? array();
		foreach ( $reports as &$report ) {
			if ( 'form' !== ( $report['role'] ?? '' ) ) {
				continue;
			}
			$location = $documents[ $report['source_path'] ];
			$surface  = $plan[ $location['group'] ][ $location['index'] ];
			$variants = $surface['template_surface']['source_variants'] ?? $surface['source_variants'] ?? $surface['metadata']['source_variants'] ?? array();
			$paths    = array_column( $variants, 'source_path' );
			$matches  = array_values( array_filter( $fallbacks, static fn( $fallback ): bool => is_array( $fallback ) && ( $fallback['source_path'] ?? '' ) === $report['source_path'] && Static_Site_Importer_Form_Fallback_Contract::reconciliation_identity( $fallback ) === $report['fallback_reconciliation_identity'] ) );
			if ( 1 !== count( $matches ) ) {
				continue;
			}
			$canonical = $matches[0];
			if ( '' === (string) ( $canonical['selector'] ?? '' ) || Static_Site_Importer_Form_Fallback_Contract::reconciliation_hash( $canonical ) !== $report['fallback_hash'] ) {
				continue;
			}
			foreach ( $fallbacks as $fallback ) {
				if ( ! is_array( $fallback ) || ! in_array( $fallback['source_path'] ?? '', $paths, true ) || ( $fallback['source_path'] ?? '' ) === $report['source_path'] || ( $fallback['selector'] ?? null ) !== $canonical['selector'] || Static_Site_Importer_Form_Fallback_Contract::reconciliation_hash( $fallback ) !== $report['fallback_hash'] ) {
					continue;
				}
				$report['replaced_fallback_identities'][] = Static_Site_Importer_Form_Fallback_Contract::reconciliation_identity( $fallback );
			}
			$report['replaced_fallback_identities'] = array_values( array_unique( $report['replaced_fallback_identities'] ) );
		}
		unset( $report );
	}

	/** Resolve native hierarchy status for synthetic parents from typed route and alias intent. */
	private static function plan_synthetic_hierarchy_parents( array &$state ): void {
		$synthetic = array();
		foreach ( $state['plan']['routes'] ?? array() as $route ) {
			if ( 'synthetic_parent' === ( $route['source_relation'] ?? '' ) ) {
				$synthetic[ $route['source_path'] ] = true;
			}
		}
		if ( array() === $synthetic ) {
			return;
		}
		$rules   = $state['args']['source_route_aliases'] ?? array();
		$targets = array();
		if ( ! empty( $rules ) ) {
			require_once __DIR__ . '/class-static-site-importer-redirects-manifest.php';
			$aliases = Static_Site_Importer_Redirects_Manifest::aliases_for_source_paths( $rules, array_column( $state['resolved']['pages'], 'source_path' ) );
			foreach ( $aliases as $source => $paths ) {
				foreach ( $paths as $path ) {
					$targets[ '/' . ltrim( $path, '/' ) ] = $source;
				}
			}
		}
		foreach ( $state['resolved']['pages'] as &$page ) {
			$path = (string) ( $page['route']['path'] ?? '' );
			if ( empty( $page['synthetic'] ) || ! isset( $synthetic[ $page['source_path'] ] ) ) {
				continue;
			}
			if ( ! isset( $targets[ $path ] ) || $targets[ $path ] === $page['source_path'] ) {
				// No source document backs this parent: the source serves nothing at
				// its URL, so it stays an editable draft unless the owner took it over.
				$page['materialized_post_status'] = self::synthetic_parent_status( $page, $path );
				// A draft would only be a placeholder: serve descendants by source route.
				if ( 'draft' === $page['materialized_post_status'] ) {
					$page['skip_materialization'] = true;
				}
				continue;
			}
			$occupied = Static_Site_Importer_Route_Occupant::published_route_owner( $path );
			$owned    = Static_Site_Importer_Site_Plan_Persistence::reconciled_post( $page['reconciliation_identity'] );
			if ( $occupied && ( ! $owned || (int) $occupied->ID !== (int) $owned->ID ) ) {
				// ssi-error-class: integrity
				throw new InvalidArgumentException( 'static_site_importer_redirect_route_occupied' );
			}
			// A draft is still an editable native parent and contributes its slug to
			// published descendants, but the exact parent URL belongs to the alias.
			$page['materialized_post_status'] = 'draft';
			$page['alias_target_source_path'] = $targets[ $path ];
		}
		unset( $page );
		self::flatten_skipped_synthetic_descendants( $state['resolved']['pages'] );
	}

	/**
	 * Core's wp_unique_post_slug() suffixes a page slug that pagination rewrites
	 * would capture (`1031`, `page2`), so `/1031/` would persist as `/1031-2/`.
	 * Keep core's slug and serve the page at its exact source route instead.
	 *
	 * @param array<int,array<string,mixed>> $pages Resolved plan pages.
	 */
	private static function serve_core_suffixed_page_slugs( array &$pages ): void {
		global $wp_rewrite;
		$pagination_base = (string) ( $wp_rewrite->pagination_base ?? 'page' );
		foreach ( $pages as &$page ) {
			if ( 'page' === ( $page['post_type'] ?? 'page' ) && empty( $page['synthetic'] ) && empty( $page['entrypoint'] ) && 1 === preg_match( '@^(' . preg_quote( $pagination_base, '@' ) . ')?\d+$@', (string) ( $page['slug'] ?? '' ) ) ) {
				$page['serve_source_route'] = true;
			}
		}
		unset( $page );
	}

	/** Detach captured descendants from skipped parents; their exact source routes serve them. */
	private static function flatten_skipped_synthetic_descendants( array &$pages ): void {
		$parents = array_column( $pages, 'parent_source_path', 'source_path' );
		$skipped = array();
		foreach ( $pages as $page ) {
			if ( ! empty( $page['synthetic'] ) && ! empty( $page['skip_materialization'] ) ) {
				$skipped[ $page['source_path'] ] = true;
			}
		}
		foreach ( $pages as &$page ) {
			for ( $parent = $page['parent_source_path']; '' !== $parent; $parent = $parents[ $parent ] ?? '' ) {
				if ( isset( $skipped[ $parent ] ) ) {
					$page['parent_source_path'] = '';
					$page['serve_source_route'] = true;
					break;
				}
			}
		}
		unset( $page );
	}

	/** Draft, unless the owner has since published or edited the parent, or owns its route. */
	private static function synthetic_parent_status( array $page, string $path ): string {
		$owned = Static_Site_Importer_Site_Plan_Persistence::reconciled_post( (string) $page['reconciliation_identity'] );
		if ( ! $owned ) {
			$conflict = '' === trim( $path, '/' ) ? null : Static_Site_Importer_Route_Occupant::find( $path, 'page' );
			return $conflict && 'trash' !== $conflict->post_status ? (string) $conflict->post_status : 'draft';
		}
		if ( 'draft' === $owned->post_status ) {
			return 'draft';
		}
		$provenance = json_decode( (string) get_post_meta( $owned->ID, '_static_site_importer_provenance', true ), true );
		$provenance = is_array( $provenance ) ? $provenance : array();
		if ( isset( $provenance['synthetic_parent_status'] ) ) {
			// The importer recorded its own status, so any other one is the owner's.
			return (string) $owned->post_status;
		}
		// An earlier import published it; keep that only once the owner edited it.
		return hash( 'sha256', $owned->post_content ) === ( $provenance['content_hash'] ?? null ) ? 'draft' : (string) $owned->post_status;
	}

	/** Byte offset of the nth occurrence of a search string, or null when it has fewer. */
	private static function binding_occurrence_offset( string $content, string $search, int $occurrence ): ?int {
		$position = 0;
		for ( $found = 0; $found < $occurrence; ++$found ) {
			$position = strpos( $content, $search, $position );
			if ( false === $position ) {
				return null;
			}
			if ( $found + 1 < $occurrence ) {
				$position += strlen( $search );
			}
		}
		return $position;
	}

	/**
	 * A template or part is written from its canonical payload, which keeps asset
	 * tokens that the resolved markup has already expanded. Tokens live inside
	 * attribute values, so both serializations have the same blocks in the same
	 * order: each binding's resolved block maps to the canonical block at the same
	 * index, and the provider replacement is spliced there, last offset first.
	 *
	 * @param array<string,mixed>                                                $plan    Resolved plan.
	 * @param int|string                                                         $index   Surface index.
	 * @param array<int,array{offset:int|null,search:string,replacement:string}> $patches Bindings applied to this surface.
	 * @param string                                                             $group   Template or template-part collection.
	 * @throws InvalidArgumentException When the canonical surface write is missing or mismatched.
	 */
	private static function apply_template_part_binding_patches( array &$plan, int|string $index, array $patches, string $group ): void {
		$part   = $plan[ $group ][ $index ];
		$target = ( 'templates' === $group ? 'templates/' : 'parts/' ) . (string) ( $part['slug'] ?? '' ) . '.html';
		$write  = null;
		foreach ( $plan['writes'] ?? array() as $write_index => $candidate ) {
			if ( is_array( $candidate ) && ( $candidate['target_path'] ?? null ) === $target && 'utf8' === ( $candidate['payload']['encoding'] ?? null ) && is_string( $candidate['payload']['data'] ?? null ) ) {
				$write = $write_index;
				break;
			}
		}
		if ( null === $write ) {
			// ssi-error-class: representability:block
			throw new InvalidArgumentException( 'runtime_entity_binding_template_part_write_missing' );
		}
		$canonical = self::splice_canonical_markup( $plan, (string) ( $part['resolved_block_markup'] ?? '' ), (string) $plan['writes'][ $write ]['payload']['data'], $patches );

		$plan['writes'][ $write ]['payload']['data'] = $canonical;
		$plan['writes'][ $write ]['payload_hash']    = hash( 'sha256', $canonical );
	}

	/**
	 * Apply resolved-markup binding patches to the canonical serialization of
	 * the same document. Asset tokens live inside attribute values, so both
	 * serializations have the same blocks in the same order: each binding's
	 * resolved block maps to the canonical block at the same index, and the
	 * provider replacement is spliced there, last offset first. Providers build
	 * replacements from the resolved markup, so each asset URL the plan resolved
	 * returns to its token: theme files never carry build-host URLs.
	 *
	 * @param array<string,mixed>                                                $plan    Resolved site plan.
	 * @param array<int,array{offset:int|null,search:string,replacement:string}> $patches Bindings applied to the document.
	 */
	public static function splice_canonical_markup( array $plan, string $resolved, string $canonical, array $patches ): string {
		$tokens           = array_flip( \Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlanResolver::references( $plan['reference_tokens'] ?? array(), (string) ( $plan['resolution']['theme_uri'] ?? '' ), $plan['resolution']['attachment_resolutions'] ?? array() ) );
		$resolved_ranges  = ( new BlockMarkupIndex( $resolved ) )->ranges();
		$canonical_ranges = ( new BlockMarkupIndex( $canonical ) )->ranges();
		if ( count( $resolved_ranges ) !== count( $canonical_ranges ) ) {
			// ssi-error-class: representability:block
			throw new InvalidArgumentException( 'runtime_entity_binding_template_part_write_mismatch' );
		}
		$splices = array();
		foreach ( $patches as $patch ) {
			$block = null;
			foreach ( $resolved_ranges as $block_index => $range ) {
				if ( $range['offset'] === $patch['offset'] && strlen( $patch['search'] ) === $range['length'] ) {
					$block = $block_index;
					break;
				}
			}
			if ( null === $block ) {
				// ssi-error-class: representability:block
				throw new InvalidArgumentException( 'runtime_entity_binding_template_part_write_mismatch' );
			}
			$splices[] = $canonical_ranges[ $block ] + array( 'replacement' => strtr( $patch['replacement'], $tokens ) );
		}
		usort( $splices, static fn( array $left, array $right ): int => $right['offset'] <=> $left['offset'] );
		foreach ( $splices as $splice ) {
			$canonical = substr( $canonical, 0, $splice['offset'] ) . $splice['replacement'] . substr( $canonical, $splice['offset'] + $splice['length'] );
		}
		return $canonical;
	}

	/**
	 * Reject a provider fragment unless Core can round-trip it as a complete block document.
	 *
	 * @param array<string,mixed> $binding     Runtime entity binding.
	 * @param array<int,mixed>    $diagnostics Admission diagnostics.
	 * @return void
	 */
	public static function validate_runtime_entity_binding_fragment( array $binding, array &$diagnostics ): void {
		if ( ! self::is_complete_block_document( (string) $binding['replacement_block_markup'] ) || ( array_key_exists( 'archive_replacement_block_markup', $binding ) && ( ! is_string( $binding['archive_replacement_block_markup'] ) || ! self::is_complete_block_document( $binding['archive_replacement_block_markup'] ) ) ) ) {
			$diagnostics[] = array(
				'reason_code'             => 'runtime_entity_binding_replacement_invalid',
				'source_path'             => $binding['source_path'],
				'reconciliation_identity' => $binding['reconciliation_identity'],
				'declaration_id'          => $binding['declaration_id'] ?? '',
				'provider'                => $binding['provider'] ?? '',
			);
			// ssi-error-class: representability:block
			throw new InvalidArgumentException( 'runtime_entity_binding_replacement_invalid' );
		}
	}

	/**
	 * Admit the final documents, without mutating the pristine binding anchors.
	 * Reuse byte splices when refresh or attachment binding rebuilds that projection.
	 * Persistence checks the resulting projection again, without pending names.
	 *
	 * @param array<string,mixed>                         $state          Prepared state.
	 * @param string[]                                    $pending_blocks Validated names awaiting registration.
	 * @param Static_Site_Importer_Attachment_Binding|null $media          Attachment projection, if rebuilding with media.
	 */
	public static function admit_block_documents( array &$state, array $pending_blocks = array(), ?Static_Site_Importer_Attachment_Binding $media = null ): void {
		$plan                             = &$state['resolved'];
		$state['block_admission_cache'] ??= array();
		$cache                            = &$state['block_admission_cache'];
		$losses                           = array();
		$writes                           = array_flip( array_column( $plan['writes'], 'target_path' ) );
		if ( ! class_exists( 'WP_Block_Type_Registry' ) ) {
			// ssi-error-class: operational
			throw new InvalidArgumentException( 'block_editor_admission_unavailable' );
		}
		foreach ( array( 'pages', 'templates', 'template_parts', 'synced_patterns' ) as $group ) {
			foreach ( $plan[ $group ] ?? array() as $index => $document ) {
				if ( ! empty( $document['skip_materialization'] ) ) {
					continue;
				}
				$markup = (string) ( $document['materialized_block_markup'] ?? $document['resolved_block_markup'] ?? '' );
				if ( 'pages' === $group && true === ( $document['empty_source_body'] ?? null ) && '' === trim( $markup ) ) {
					// A proven empty source body has no block document to admit.
					continue;
				}
				$template = in_array( $group, array( 'templates', 'template_parts' ), true );
				$target   = $document['target_path'] ?? ( 'templates' === $group ? 'templates/' : 'parts/' ) . ( $document['slug'] ?? '' ) . '.html';
				$source   = (string) ( $document['source_path'] ?? ( $template ? 'wordpress-site-plan/' . $target : '' ) );
				$validate = ! $template || isset( $document['materialized_block_markup'] );
				if ( $validate && ! self::is_complete_block_document( $markup ) ) {
					$bindings = array_filter( $state['applied']['runtime_declarations']['entity_bindings'], static fn( array $binding ): bool => $source === $binding['source_path'] );
					$row      = array(
						'reason_code' => 'runtime_entity_bound_block_document_invalid',
						'source_path' => $source,
					);
					if ( $bindings ) {
						$row['binding_reconciliation_identities'] = array_column( $bindings, 'reconciliation_identity' );
					}
					$state['diagnostics'][]   = $row;
					$state['failure_message'] = sprintf( 'Invalid block document on %s.', $source );
					// ssi-error-class: integrity
					throw new InvalidArgumentException( 'runtime_entity_bound_block_document_invalid' );
				}
				$snapshot = $cache[ $group ][ $index ] ?? null;
				$write    = $template ? ( $writes[ $target ] ?? null ) : null;
				$payload  = null === $write ? null : ( $plan['writes'][ $write ]['payload']['data'] ?? null );
				$known    = array();
				if ( $snapshot && $markup === $snapshot['input'] && $payload === $snapshot['payload'] ) {
					$known    = $snapshot['losses'];
					$admitted = $snapshot['output'];
					$portable = $snapshot['portable'];
				} elseif ( $snapshot && $media && $markup === $media->bind_admitted_markup( $snapshot['input'] ) ) {
					$known    = $snapshot['losses'];
					$admitted = $media->bind_admitted_markup( $snapshot['output'] );
					$portable = is_string( $snapshot['portable'] ) ? $media->bind_admitted_markup( $snapshot['portable'], true ) : null;
				} else {
					if ( ( $snapshot['output'] ?? null ) === $markup ) {
						$known = $snapshot['losses'];
					} else {
						unset( $cache[ $group ][ $index ] );
					}
					$edits    = self::unknown_block_edits( $markup, $pending_blocks, $known );
					$admitted = self::apply_block_edits( $markup, $edits );
					$portable = $edits && is_string( $payload ) ? self::splice_canonical_markup( $plan, $markup, $payload, $edits ) : $payload;
				}
				if ( $markup !== $admitted ) {
					$cache[ $group ][ $index ]                             = array(
						'input'    => $markup,
						'output'   => $admitted,
						'payload'  => $payload,
						'portable' => $portable,
						'losses'   => $known,
					);
					$plan[ $group ][ $index ]['materialized_block_markup'] = $admitted;
					if ( 'synced_patterns' === $group && '' === trim( $admitted ) ) {
						$plan[ $group ][ $index ]['block_fallback_emptied_pattern'] = true;
					}
					if ( null !== $write && is_string( $portable ) && $payload !== $portable ) {
						$plan['writes'][ $write ]['payload']['data'] = $portable;
						$plan['writes'][ $write ]['payload_hash']    = hash( 'sha256', $portable );
					}
				}
				foreach ( $known as $name => $class ) {
					if ( count( $losses ) >= self::BLOCK_PROVENANCE_LIMIT ) {
						break;
					}
					$losses[ $source . '|' . $name ] = array(
						'code'         => 'unregistered_block_degraded',
						'reason_code'  => 'unregistered_block_degraded',
						'severity'     => 'error',
						'loss_class'   => $class,
						'unit'         => 'block',
						'owning_layer' => 'static-site-importer',
						'source_path'  => $source,
						'block_name'   => $name,
						'message'      => sprintf( 'Unregistered block %1$s on %2$s was %3$s.', $name, $source, 'omitted_unit' === $class ? 'omitted' : 'degraded' ),
					);
				}
				// Preserve hierarchy checks against the original parent/child relationships.
				if ( $validate ) {
					$original             = ( $snapshot['output'] ?? null ) === $markup ? $snapshot['input'] : $markup;
					$state['diagnostics'] = array_merge( $state['diagnostics'], self::block_document_editor_admission( $original, $source ) );
				}
			}
		}
		$diagnostics          = array_filter( $state['diagnostics'], static fn( array $row ): bool => 'unregistered_block_degraded' !== ( $row['reason_code'] ?? '' ) );
		$state['diagnostics'] = array_values( array_unique( array_merge( $diagnostics, $losses ), SORT_REGULAR ) );
	}

	/** Update the ordered page projection without replanning routes or parentage. */
	public static function sync_admitted_pages( array &$state ): void {
		$pages                  = array_column( $state['resolved']['pages'], null, 'reconciliation_identity' );
		$state['ordered_pages'] = array_map( static fn( array $page ): array => $pages[ $page['reconciliation_identity'] ] ?? $page, $state['ordered_pages'] );
	}

	/** Find non-overlapping edits; unchanged blocks keep their original delimiters and attributes. */
	private static function unknown_block_edits( string $markup, array $pending_blocks, array &$losses ): array {
		$registry = WP_Block_Type_Registry::get_instance();
		$index    = new BlockMarkupIndex( $markup );
		$tokens   = array_column( $index->tokens(), null, 'offset' );
		$closers  = array();
		foreach ( $tokens as $token ) {
			if ( $token['closing'] ) {
				$closers[ $token['offset'] + strlen( $token['token'] ) ] = $token['offset'];
			}
		}
		$visit = static function ( array $range, bool $need_html = false ) use ( &$visit, $index, $tokens, $closers, $markup, $registry, $pending_blocks, &$losses ): array {
			/** @var array{offset: int, length: int} $range */
			$offset     = $range['offset'];
			$token      = $tokens[ $offset ];
			$name       = str_contains( $token['name'], '/' ) ? $token['name'] : 'core/' . $token['name'];
			$unknown    = ! $registry->is_registered( $name ) && ! in_array( $name, $pending_blocks, true );
			$children   = $index->children( $range );
			$cursor     = $offset + strlen( $token['token'] );
			$end        = $offset + $range['length'];
			$edits      = array();
			$own_html   = '';
			$html       = '';
			$inner      = '';
			$inner_html = '';
			foreach ( $children as $child ) {
				$result = $visit( $child, $unknown || $need_html );
				array_push( $edits, ...$result['edits'] );
				if ( $unknown || $need_html ) {
					$gap       = substr( $markup, $cursor, $child['offset'] - $cursor );
					$own_html .= $gap;
					$html     .= $gap . $result['html'];
				}
				if ( $unknown ) {
					$inner_html .= $result['html'];
					$inner      .= self::apply_block_edits( substr( $markup, $child['offset'], $child['length'] ), $result['edits'], $child['offset'] );
				}
				$cursor = $child['offset'] + $child['length'];
			}
			if ( $unknown || $need_html ) {
				$close     = $closers[ $end ] ?? $end;
				$tail      = substr( $markup, $cursor, $close - $cursor );
				$own_html .= $tail;
				$html     .= $tail;
			}
			if ( $unknown ) {
				// Strip only structural tags: images, embeds, controls, etc. are content even without text.
				$wrapper     = $children && '' === trim( html_entity_decode( (string) preg_replace( '~</?(?:div|span|section|article|main|aside|header|footer|nav|figure|ul|ol|li|p)(?:\s+(?:"[^"]*"|\x27[^\x27]*\x27|[^"\x27>])*)?>~i', '', $own_html ), ENT_QUOTES | ENT_HTML5 ), " \t\n\r\xc2\xa0" );
				$replacement = $wrapper ? $inner : ( '' === trim( $html ) ? '' : '<!-- wp:html -->' . $html . '<!-- /wp:html -->' );
				if ( ( isset( $losses[ $name ] ) || count( $losses ) < self::BLOCK_PROVENANCE_LIMIT ) && 'degraded_unit' !== ( $losses[ $name ] ?? null ) ) {
					$losses[ $name ] = '' === $replacement ? 'omitted_unit' : 'degraded_unit';
				}
				$edits = array(
					array(
						'offset'      => $offset,
						'search'      => substr( $markup, $offset, $range['length'] ),
						'replacement' => $replacement,
					),
				);
				if ( $wrapper ) {
					// A wrapping fallback higher up needs the saved HTML without this wrapper, too.
					$html = $inner_html;
				}
			}
			return array(
				'edits' => $edits,
				'html'  => $html,
			);
		};
		$edits = array();
		foreach ( $index->topLevel() as $range ) {
			array_push( $edits, ...$visit( $range )['edits'] );
		}
		return $edits;
	}

	/** Apply byte edits from right to left, including to a substring of the indexed document. */
	private static function apply_block_edits( string $markup, array $edits, int $base = 0 ): string {
		foreach ( array_reverse( $edits ) as $edit ) {
			$markup = substr_replace( $markup, $edit['replacement'], $edit['offset'] - $base, strlen( $edit['search'] ) );
		}
		return $markup;
	}

	/**
	 * Use WordPress's parser and serializer as the transport boundary.
	 *
	 * @param string $markup Block document markup.
	 * @return bool
	 */
	public static function is_complete_block_document( string $markup ): bool {
		$runtime = new Blocks_Engine_WordPress_Runtime();
		$blocks  = $runtime->parseBlocks( $markup );
		if ( ! self::block_document_has_only_blocks( $blocks ) ) {
			return false;
		}
		$serialized    = $runtime->serializeBlocks( $blocks );
		$round_tripped = $runtime->parseBlocks( $serialized );
		return self::block_document_has_only_blocks( $round_tripped ) && self::block_document_topology( $blocks ) === self::block_document_topology( $round_tripped );
	}

	/**
	 * Report hierarchy mismatches for registered blocks.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private static function block_document_editor_admission( string $markup, string $source_path ): array {
		$registry    = WP_Block_Type_Registry::get_instance();
		$diagnostics = array();
		$inspect     = static function ( array $blocks, ?string $parent_name = null ) use ( &$inspect, $registry, $source_path, &$diagnostics ): void {
			foreach ( $blocks as $block ) {
				if ( ! is_array( $block ) || ! is_string( $block['blockName'] ?? null ) || '' === $block['blockName'] ) {
					continue;
				}
				$name       = $block['blockName'];
				$block_type = $registry->get_registered( $name );
				if ( $block_type ) {
					$classification = str_starts_with( $name, 'core/' ) ? 'registered_core' : 'registered_provider';
					$owners         = $GLOBALS['static_site_importer_companion_block_owners'] ?? array();
					if ( 'registered_provider' === $classification && is_array( $owners ) && isset( $owners[ $name ] ) && is_array( $owners[ $name ] ) ) {
						$classification = 'declared_companion_dependency';
					}
					if ( 'registered_provider' === $classification && 'theme' === ( $GLOBALS['static_site_importer_runtime_block_owners'][ $name ]['owner'] ?? '' ) ) {
						$classification = 'generated_theme_runtime';
					}
					if ( is_array( $block_type->parent ) && ! in_array( $parent_name, $block_type->parent, true ) && self::BLOCK_PROVENANCE_LIMIT > count( $diagnostics ) ) {
						$diagnostics[] = array(
							'reason_code'          => 'block_parent_requirement_not_met',
							'source_path'          => $source_path,
							'block_name'           => $name,
							'parent_block_name'    => $parent_name,
							'block_classification' => $classification,
						);
					}
					$parent_type = null === $parent_name ? null : $registry->get_registered( $parent_name );
					if ( $parent_type && is_array( $parent_type->allowed_blocks ) && ! in_array( $name, $parent_type->allowed_blocks, true ) && self::BLOCK_PROVENANCE_LIMIT > count( $diagnostics ) ) {
						$diagnostics[] = array(
							'reason_code'          => 'block_child_not_allowed',
							'source_path'          => $source_path,
							'block_name'           => $name,
							'parent_block_name'    => $parent_name,
							'block_classification' => $classification,
						);
					}
				}
				$inner_blocks = isset( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ? $block['innerBlocks'] : array();
				$inspect( $inner_blocks, $name );
			}
		};
		$inspect( ( new Blocks_Engine_WordPress_Runtime() )->parseBlocks( $markup ) );
		return $diagnostics;
	}

	/** @param array<array-key,mixed> $blocks @return bool */
	public static function block_document_has_only_blocks( array $blocks ): bool {
		foreach ( $blocks as $block ) {
			if ( ! is_array( $block ) ) {
				return false;
			}
			$name = $block['blockName'] ?? null;
			if ( ! is_string( $name ) || '' === $name ) {
				if ( '' !== trim( (string) ( $block['innerHTML'] ?? '' ) ) ) {
					return false;
				}
				continue;
			}
			if ( ! isset( $block['innerBlocks'] ) || ! is_array( $block['innerBlocks'] ) || ! self::block_document_has_only_blocks( $block['innerBlocks'] ) ) {
				return false;
			}
		}
		return true;
	}

	/** @param array<array-key,mixed> $blocks @return array<int,mixed> */
	public static function block_document_topology( array $blocks ): array {
		$topology = array();
		foreach ( $blocks as $block ) {
			if ( ! is_array( $block ) || ! is_string( $block['blockName'] ?? null ) || '' === $block['blockName'] ) {
				continue;
			}
			$inner_blocks = $block['innerBlocks'] ?? array();
			if ( ! is_array( $inner_blocks ) ) {
				$inner_blocks = array();
			}
			$topology[] = array(
				'name'  => $block['blockName'],
				'inner' => self::block_document_topology( $inner_blocks ),
			);
		}
		return $topology;
	}

	/** Drop scheme, credentials, host and port, keeping path, query and fragment. */
	private static function host_free_url( string $url ): string {
		$parts = parse_url( $url ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Plain URL split; runs without WordPress loaded.
		if ( ! is_array( $parts ) ) {
			return '';
		}
		return ( $parts['path'] ?? '/' )
			. ( isset( $parts['query'] ) ? '?' . $parts['query'] : '' )
			. ( isset( $parts['fragment'] ) ? '#' . $parts['fragment'] : '' );
	}

	/** @param array<string,mixed> $state @param array<string,mixed> $page */
	public static function plan_existing_page( array &$state, array $page, WP_Post $existing, string $reason ): array {
		// An untouched core seed is a placeholder, not an owner's status choice.
		// Adopt the planned import status; only real existing pages retain their status.
		$id                               = (int) $existing->ID;
		$protected                        = Static_Site_Importer_Protected_Page_Policy::is_protected_page( $existing );
		$page['planned_existing_id']      = $id;
		$page['action']                   = 'update';
		$page['materialized_post_status'] = $state['args']['post_status'] ?? ( ! empty( $page['synthetic'] ) || 'default_content_seed_match' === $reason ? $page['materialized_post_status'] : $existing->post_status );
		$page['post_status']              = $page['materialized_post_status'];
		$state['page_ids'][ $page['reconciliation_identity'] ] = $id;
		$state['source_ids'][ $page['source_path'] ]           = $id;
		$row                                  = array(
			'post_id'     => $id,
			'source_path' => $page['source_path'],
			'route'       => $page['route']['path'],
			// Host-free: the manifest ships inside the theme and must not name the
			// host that built it.
			'permalink'   => function_exists( 'get_permalink' ) ? self::host_free_url( (string) get_permalink( $existing ) ) : $page['route']['path'],
			'slug'        => $page['slug'],
			'post_type'   => $page['post_type'],
			'protected'   => $protected,
			'reason'      => $reason,
		);
		$state['existing_matches']['pages'][] = $row;
		if ( $protected ) {
			$page['action']               = 'skip';
			$page['skip_materialization'] = true;
			$state['skipped'][]           = $row;
		}
		return $page;
	}

	public static function existing_source_page_id( string $source_path, string $import_run_id ): int {
		if ( '' === $import_run_id ) {
			return 0; }
		$posts = get_posts(
			array(
				'post_type'   => 'page',
				'post_status' => 'any',
				'meta_key'    => '_static_site_importer_provenance',
				'numberposts' => -1,
			)
		);
		foreach ( $posts as $post ) {
			$provenance = json_decode( (string) get_post_meta( $post->ID, '_static_site_importer_provenance', true ), true );
			if ( is_array( $provenance ) && ( $provenance['source_path'] ?? '' ) === $source_path && ( $provenance['import_run_id'] ?? '' ) === $import_run_id ) {
				return (int) $post->ID;
			}
		}
		return 0;
	}

	public static function post_belongs_to_run( WP_Post $post, string $import_run_id ): bool {
		if ( '' === $import_run_id ) {
			return false; }
		$provenance = json_decode( (string) get_post_meta( $post->ID, '_static_site_importer_provenance', true ), true );
		return is_array( $provenance ) && ( $provenance['import_run_id'] ?? '' ) === $import_run_id;
	}

	/** Whether this run's dependency materialization created the post. */
	private static function post_created_by_dependency_materialization( WP_Post $post, array $args ): bool {
		$created = is_array( $args['dependency_created_post_ids'] ?? null ) ? $args['dependency_created_post_ids'] : array();
		return in_array( (int) $post->ID, array_map( 'intval', $created ), true );
	}

	/** @param array<int,array<string,mixed>> $pages */
	public static function page_exists_in_plan( array $pages, string $identity ): bool {
		foreach ( $pages as $page ) {
			if ( $page['reconciliation_identity'] === $identity ) {
				return true;
			}
		}
		return false;
	}

	/** @param array<int,array<string,mixed>> $pages @return array<int,array<string,mixed>>|null */
	public static function parent_ordered_pages( array $pages, string $import_run_id = '' ): ?array {
		$remaining = array();
		foreach ( $pages as $page ) {
			$remaining[ $page['source_path'] ] = $page;
		}
		$ordered          = array();
		$external_parents = array();
		while ( ! empty( $remaining ) ) {
			$progress = false;
			foreach ( $remaining as $source => $page ) {
				$parent = $page['parent_source_path'];
				if ( '' !== $parent && ! isset( $ordered[ $parent ] ) && ! isset( $external_parents[ $parent ] ) ) {
					if ( ! isset( $remaining[ $parent ] ) ) {
						if ( self::existing_source_page_id( $parent, $import_run_id ) <= 0 ) {
							return null; }
						$external_parents[ $parent ] = true;
						$progress                    = true;
						continue;
					}
					continue;
				}
				$ordered[ $source ] = $page;
				unset( $remaining[ $source ] );
				$progress = true;
			}
			if ( ! $progress ) {
				return null;
			}
		}
		return array_values( $ordered );
	}

	public static function theme_belongs_to_run( string $theme_dir, string $import_run_id ): bool {
		if ( '' === $import_run_id ) {
			return false; }
		$manifest = $theme_dir . '/static-site-importer-manifest.json';
		$data     = is_file( $manifest ) ? json_decode( (string) file_get_contents( $manifest ), true ) : null; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads importer-owned run manifest for batch reconciliation.
		return is_array( $data ) && ( $data['import_run_hash'] ?? '' ) === hash( 'sha256', $import_run_id );
	}

	/**
	 * Admit every reference-backed write before materialization starts.
	 *
	 * Each payload is read and discarded independently so an unavailable or
	 * corrupted later resource cannot leave earlier pages or files behind.
	 * write_payload_bytes() repeats the verification immediately before a write
	 * to keep the write boundary safe if workspace contents change meanwhile.
	 *
	 * @param array<int,array<string,mixed>> $writes
	 */
	public static function verify_payload_references( array $writes, ?object $payload_reader ) {
		foreach ( $writes as $write ) {
			if ( null === Static_Site_Importer_Site_Plan_Persistence::payload_reference( $write ) ) {
				continue;
			}
			$bytes = Static_Site_Importer_Site_Plan_Persistence::write_payload_bytes( $write, $payload_reader );
			if ( is_wp_error( $bytes ) ) {
				return $bytes;
			}
		}
		return true;
	}

	/** @param array<string,mixed> $args @return array<string,mixed> */
	public static function discover_default_content( array &$args ): array {
		$requested                      = isset( $args['remove_default_content'] ) ? (bool) $args['remove_default_content'] : true;
		$args['remove_default_content'] = (bool) apply_filters( 'static_site_importer_remove_default_content', $requested, $args );
		return $args['remove_default_content'] ? Static_Site_Importer_Default_Content::discover( 'existing_theme' !== ( $args['destination'] ?? '' ) ) : array(
			'eligible' => false,
			'posts'    => array(),
			'comments' => array(),
		);
	}

	/**
	 * Read the Blocks Engine editability decision; SSI keeps no policy of its own.
	 *
	 * The producer measures every page and blocks only on the entrypoint wrapper
	 * ratio. A `failed` status still fails the import; per-page `findings` are
	 * carried as reported losses (the producer also emits them as
	 * `editability_policy_degraded` warnings that the loss ledger classifies).
	 * The policy shape is part of the canonical plan contract the resolver
	 * asserts, so it is not re-validated here.
	 *
	 * @param array<string,mixed> $plan Canonical plan.
	 * @return array<string,mixed>
	 */
	public static function editability_decision( array $plan ): array {
		$policy   = is_array( $plan['quality']['editability_policy'] ?? null ) ? $plan['quality']['editability_policy'] : array();
		$findings = is_array( $policy['findings'] ?? null ) ? array_values( array_filter( $policy['findings'], 'is_array' ) ) : array();
		$decision = array(
			'schema'        => 'static-site-importer/editability-report-admission/v1',
			'owning_layer'  => 'blocks-engine',
			'policy_schema' => (string) ( $policy['schema'] ?? '' ),
			'status'        => 'failed' === ( $policy['status'] ?? null ) ? 'failed' : 'passed',
			'finding_count' => (int) ( $policy['finding_totals']['observed'] ?? count( $findings ) ),
			'findings'      => array_slice( $findings, 0, 10 ),
		);
		if ( 'failed' !== $decision['status'] ) {
			return $decision;
		}
		$failures               = is_array( $policy['failures'] ?? null ) ? array_values( array_filter( $policy['failures'], 'is_array' ) ) : array();
		$decision['diagnostic'] = array(
			// The producer already measured and phrased every breach; state it as a
			// failing diagnostic so the public projection can carry it to the reader.
			'code'                    => 'editability_policy_failed',
			'severity'                => 'error',
			'reason_code'             => 'editability_policy_failed',
			'owning_layer'            => 'blocks-engine',
			'source_path'             => (string) ( $failures[0]['source_path'] ?? '' ),
			'detail'                  => (string) ( $failures[0]['message'] ?? '' ),
			'threshold_failure_count' => count( $failures ),
			'threshold_failures'      => array_slice( $failures, 0, 10 ),
		);
		return $decision;
	}

	/**
	 * Read the Blocks Engine design system the plan's theme was derived from.
	 *
	 * A reported quality signal, never a gate: the plan's `theme.design_system`
	 * (token report plus `metrics`) is carried unchanged; when only the
	 * editability report carries it (`design_system` with `metrics`), that is
	 * used. An older Blocks Engine produces neither and the section is absent.
	 *
	 * @param array<string,mixed> $plan               Canonical plan.
	 * @param array<string,mixed> $editability_report Blocks Engine editability report, when available.
	 * @return array<string,mixed>
	 */
	public static function design_system( array $plan, array $editability_report = array() ): array {
		foreach ( array( $plan['theme']['design_system'] ?? null, $editability_report['design_system'] ?? null ) as $design_system ) {
			if ( is_array( $design_system ) && is_array( $design_system['metrics'] ?? null ) ) {
				return $design_system;
			}
		}
		return array();
	}

	/** @param array<string,mixed> $plan */
	public static function hash( array $plan ): string {
		return Static_Site_Importer_Json_Hash::sha256( $plan, JSON_UNESCAPED_SLASHES );
	}

	/** @return array{schema:string,hash:string}|array{} */
	public static function plan_identity( array $plan ): array {
		$identity = $plan['plan_identity'] ?? null;
		if ( ! is_array( $identity ) || 'blocks-engine/wordpress-site-plan-identity/v1' !== ( $identity['schema'] ?? null ) || ! is_string( $identity['hash'] ?? null ) || ! preg_match( '/^[a-f0-9]{64}$/', $identity['hash'] ) ) {
			return array();
		}
		return array(
			'schema' => $identity['schema'],
			'hash'   => $identity['hash'],
		);
	}

	/** Hash the resolved projection only for prepare-to-write change detection. */
	public static function prepared_resolved_projection_hash( array $projection ): string {
		return self::hash( $projection );
	}
}
