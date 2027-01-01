<?php
/**
 * Durable, bounded compilation and application for direct artifacts.
 *
 * @package StaticSiteImporter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Static_Site_Importer_Json_Hash' ) ) {
	require_once __DIR__ . '/class-static-site-importer-json-hash.php';
}
if ( ! class_exists( 'Static_Site_Importer_Artifact_Run_Workspace' ) ) {
	require_once __DIR__ . '/class-static-site-importer-artifact-run.php';
}
if ( ! class_exists( 'Static_Site_Importer_Run_Storage' ) ) {
	require_once __DIR__ . '/class-static-site-importer-run-storage.php';
}
if ( ! class_exists( 'Static_Site_Importer_Content_Policy' ) ) {
	require_once __DIR__ . '/class-static-site-importer-content-policy.php';
}
if ( ! class_exists( 'Static_Site_Importer_Entity_Materializer_Registry' ) ) {
	require_once __DIR__ . '/class-static-site-importer-entity-materializer-registry.php';
}
if ( ! class_exists( 'Static_Site_Importer_Client_Script_Policy' ) ) {
	require_once __DIR__ . '/class-static-site-importer-client-script-policy.php';
}
if ( ! class_exists( 'Static_Site_Importer_Public_Error_Projection' ) ) {
	require_once __DIR__ . '/class-static-site-importer-public-error-projection.php';
}
if ( ! class_exists( 'Static_Site_Importer_Materialize_Timings' ) ) {
	require_once __DIR__ . '/class-static-site-importer-materialize-timings.php';
}
if ( ! class_exists( 'Static_Site_Importer_Site_Identity' ) ) {
	require_once __DIR__ . '/class-static-site-importer-site-identity.php';
}

final class Static_Site_Importer_Direct_Artifact_Import {
	private const RUN_SCHEMA                    = 'static-site-importer/direct-artifact-run/v1';
	private const RECEIPT_OBSERVATIONS          = array(
		'page_compile_ms'     => true,
		'page_compile_cpu_ms' => true,
		'compose_cpu_ms'      => true,
		'peak_memory_bytes'   => true,
	);
	private const RUN_OBSERVATIONS              = self::RECEIPT_OBSERVATIONS + array( 'step_timings' => true );
	private const PEAK_MEMORY_PHASES            = array( 'freeze', 'prepare_shared', 'prepare_pages', 'compile_pages', 'compose', 'materialize' );
	private const CHECKPOINT_SCHEMA             = 'static-site-importer/direct-artifact-checkpoint/v1';
	private const EVIDENCE_SCHEMA               = 'static-site-importer/direct-artifact-run-evidence/v1';
	private const RECEIPT_SCHEMAS               = array( 'blocks-engine/php-transformer/compiled-page-receipt/v3' );
	private const TTL                           = 604800;
	private const CLEANUP_HOOK                  = 'static_site_importer_purge_direct_artifact_imports';
	private static array $checkpoint_read_cache = array();

	/** Start a server-owned run. Only the retained URL adapter supplies a server-verified composed view. */
	public static function start( array $artifact, array $args, string $source_type, string $operation, array $provenance, ?object $payload_reader = null, ?array $composed = null ) {
		if ( ! self::runtime_available() ) {
			return self::runtime_unavailable();
		}
		self::$checkpoint_read_cache = array();

		$freeze_started  = microtime( true );
		$source_identity = self::hash_json( $artifact, false );
		$import_id       = bin2hex( random_bytes( 32 ) );
		$workspace       = self::workspace( $import_id, true );
		if ( is_wp_error( $workspace ) ) {
			return $workspace;
		}
		$verified_text = array();
		$admission     = null !== $composed ? array(
			'artifact' => $artifact,
			'findings' => array(),
		) : Static_Site_Importer_Content_Policy::admit_artifact(
			$artifact,
			$payload_reader,
			static function ( array $file, string $bytes ) use ( $workspace, &$verified_text ) {
				$reference = Static_Site_Importer_Site_Plan_Persistence::payload_reference( $file );
				$published = $workspace->publish_raw_once( self::payload_file( $reference['id'] ), $bytes );
				if ( ! is_wp_error( $published ) ) {
					$verified_text[ $reference['id'] ] = array(
						'sha256' => $reference['sha256'],
						'bytes'  => $reference['bytes'],
					);
				}
				return $published;
			}
		);
		if ( is_wp_error( $admission ) ) {
			$workspace->purge();
			return $admission;
		}
		$artifact                          = $admission['artifact'];
		$args                              = Static_Site_Importer_Content_Policy::with_intake_findings( $args, $admission['findings'] );
		$args['theme_screenshot_evidence'] = $admission['preview_evidence'] ?? null;
		require_once __DIR__ . '/class-static-site-importer-consent-banner.php';
		Static_Site_Importer_Consent_Banner::extract( $artifact, $args, $payload_reader );
		require_once __DIR__ . '/class-static-site-importer-image-assets.php';
		$images = Static_Site_Importer_Image_Assets::extract( $artifact, $payload_reader );
		if ( is_wp_error( $images ) ) {
			$workspace->purge();
			return $images;
		}
		$artifact                    = $images['artifact'];
		$args['image_asset_records'] = $images['records'];
		if ( ! class_exists( 'Static_Site_Importer_Redirects_Manifest' ) ) {
			require_once __DIR__ . '/class-static-site-importer-redirects-manifest.php';
		}
		if ( ! class_exists( 'Static_Site_Importer_Content_Index' ) ) {
			require_once __DIR__ . '/class-static-site-importer-content-index.php';
		}
		// Declared routes must be on the files before served HTML twins collapse.
		$content_index = Static_Site_Importer_Content_Index::extract( $artifact, $payload_reader );
		if ( is_wp_error( $content_index ) ) {
			$workspace->purge();
			return $content_index;
		}
		$args      = Static_Site_Importer_Content_Policy::with_intake_findings( $args, $content_index['findings'] );
		$artifact  = $content_index['artifact'];
		$redirects = Static_Site_Importer_Redirects_Manifest::extract( $artifact, $payload_reader );
		if ( is_wp_error( $redirects ) ) {
			$workspace->purge();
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
			$payload_reader
		);
		if ( is_array( $catalog ) && is_array( $catalog['artifact'] ?? null ) ) {
			$artifact = $catalog['artifact'];
			if ( is_array( $catalog['catalog'] ?? null ) ) {
				$args['commerce_catalog'] = $catalog['catalog'];
			}
			$args = Static_Site_Importer_Content_Policy::with_intake_findings( $args, is_array( $catalog['findings'] ?? null ) ? $catalog['findings'] : array() );
		}
		// A second address of a product's page redirects to the product.
		$product_twins                = Static_Site_Importer_Redirects_Manifest::product_twins( $artifact, $payload_reader );
		$artifact                     = $product_twins['artifact'];
		$redirects['aliases']         = array_merge( $redirects['aliases'], $product_twins['aliases'] );
		$args['source_route_aliases'] = Static_Site_Importer_Content_Index::append_aliases( $redirects['aliases'], $content_index['aliases'] );
		$args['product_categories']   = $content_index['product_categories'];
		$args['store_pages']          = $content_index['store_pages'];
		$args['store_address']        = $content_index['store_address'];
		$args['product_brands']       = $content_index['product_brands'];
		$args['product_tags']         = $content_index['product_tags'];
		$artifact                     = Static_Site_Importer_Redirects_Manifest::reserve_alias_routes( $artifact, $args['source_route_aliases'] );

		$retained = self::retain_payloads( $artifact, $payload_reader, $workspace, $verified_text );
		if ( is_wp_error( $retained ) ) {
			$workspace->purge();
			return $retained;
		}
		$site_identity                         = Static_Site_Importer_Site_Identity::resolve(
			array_merge(
				$args,
				array(
					'artifact'       => $artifact,
					'payload_reader' => self::payload_reader( $workspace ),
				)
			),
			true
		);
		$args['native_site_identity_evidence'] = Static_Site_Importer_Site_Identity::evidence_from_website_artifact(
			$artifact,
			self::payload_reader( $workspace ),
			(string) ( $args['site_tagline'] ?? '' ),
			(string) ( ! empty( $args['site_title'] ) ? $args['site_title'] : Static_Site_Importer_Site_Identity::site_title_from_website_artifact( $artifact, self::payload_reader( $workspace ) ) )
		);
		require_once __DIR__ . '/class-static-site-importer-existing-theme-runtime.php';
		$artifact['block_namespace'] = Static_Site_Importer_Existing_Theme_Runtime::namespace_for( $args, $site_identity['block_namespace'] );
		$artifact['class_namespace'] = (string) $site_identity['slug'];
		unset( $args['_static_site_importer_payload_reader'] );
		$policy                                = null !== $composed ? array(
			'artifact' => $artifact,
			'report'   => $args['source_metadata']['collection']['script_policy'] ?? array(),
		) : Static_Site_Importer_Client_Script_Policy::apply( $artifact, $args, self::payload_reader( $workspace ) );
		$artifact                              = $policy['artifact'];
		$args['client_script_policy_report']   = $policy['report'];
		$args['source_metadata']['collection'] = is_array( $args['source_metadata']['collection'] ?? null ) ? $args['source_metadata']['collection'] : array();
		$args['source_metadata']['collection']['script_policy'] = $policy['report'];
		$identity = self::hash( $artifact );
		self::purge_prior_failed_runs( $identity, $import_id );

		$run = array(
			'import_id'  => $import_id,
			'binding'    => array(
				'source_type'       => $source_type,
				'operation'         => $operation,
				'args'              => self::binding_args( $args ),
				'owner'             => self::owner(),
				'source_identity'   => $source_identity,
				'artifact_identity' => $identity,
				'implementation'    => self::implementation_binding(),
			),
			'provenance' => $provenance,
			'state'      => 'running',
			'phase'      => 'freezing',
			'refs'       => array(),
			'page_ids'   => array(),
			'failures'   => array(),
			'timings'    => array( 'freeze_seconds' => microtime( true ) - $freeze_started ),
			// Anchors the host's import deadline across continuation steps.
			'started_at' => (float) call_user_func( self::run_policy()['clock'] ),
			'work'       => array(
				'content_policy_applications'       => null === $composed ? 1 : 0,
				'client_script_policy_applications' => null === $composed ? 1 : 0,
				'payloads_retained'                 => $retained,
				'shared_prepares'                   => 0,
				'page_prepare_passes'               => 0,
				'page_plans_prepared'               => 0,
				'compile_batches'                   => 0,
				'pages_compiled'                    => 0,
				'page_compile_counts'               => array(),
				'compositions'                      => 0,
				'materialization_claims'            => 0,
				'materialization_attempts'          => 0,
				'materializations'                  => 0,
				'lifecycle_preparation_claims'      => 0,
				'lifecycle_preparation_attempts'    => 0,
				'lifecycle_preparations'            => 0,
			),
			'progress'   => array(
				'phase'         => 'freezing',
				'page_count'    => 0,
				'receipt_count' => 0,
				'updated_at'    => gmdate( 'c' ),
			),
		);
		$artifact_ref = self::publish_checkpoint(
			$workspace,
			$run,
			'artifact',
			'artifact.json',
			array(
				'artifact'      => $artifact,
				'args'          => $args,
				'policy_report' => $policy['report'],
			)
		);
		if ( is_wp_error( $artifact_ref ) ) {
			$workspace->purge();
			return $artifact_ref;
		}
		$run['refs']['artifact'] = $artifact_ref;
		$run['phase']            = 'preparing_shared';
		if ( null !== $composed ) {
			$ref = self::publish_checkpoint(
				$workspace,
				$run,
				'composed',
				'composed-result.json',
				array(
					'result'        => $composed,
					'terminal_work' => array(
						'html_document_transform_count' => 0,
						'normalization_count'           => 0,
					),
				)
			);
			if ( is_wp_error( $ref ) ) {
				$workspace->purge();
				return $ref;
			}
			$run['refs']['composed'] = $ref;
			$run['phase']            = 'composed';
		}
		self::record_peak_memory( $run, 'freeze', memory_get_peak_usage( true ) );
		$run['progress']['phase'] = $run['phase'];
		$write                    = self::write_run( $workspace, $run );
		if ( is_wp_error( $write ) ) {
			return $write;
		}
		$artifact_bytes = 0;
		if ( self::exceeds_string_bytes( $artifact, self::run_policy()['freeze_continuation_bytes'], $artifact_bytes ) ) {
			return self::continuation( $run, 'artifact_frozen' );
		}

		return self::execute( $workspace, $run, $args );
	}

	private static function runtime_available(): bool {
		return function_exists( 'wp_json_encode' ) && function_exists( 'wp_mkdir_p' );
	}

	private static function runtime_unavailable(): WP_Error {
		return new WP_Error( 'static_site_importer_direct_artifact_runtime_unavailable', 'Artifact imports require a loaded WordPress runtime with filesystem and JSON support.' );
	}

	/** Resume an opaque run without reacquiring source bytes. */
	public static function resume( string $import_id, array $args, string $source_type, string $operation, array $source ) {
		if ( ! self::runtime_available() ) {
			return self::runtime_unavailable();
		}
		self::$checkpoint_read_cache = array();
		if ( ! preg_match( '/^[a-f0-9]{64}$/', $import_id ) ) {
			return new WP_Error( 'static_site_importer_invalid_direct_artifact_import_id', 'The direct artifact import_id is invalid.' );
		}
		foreach ( array( 'html', 'files', 'entrypoint', 'ref', 'zip', 'figma_file', 'figma', 'scenegraph', 'artifact_bundle', 'metadata' ) as $field ) {
			if ( array_key_exists( $field, $source ) ) {
				return new WP_Error( 'static_site_importer_direct_artifact_source_mismatch', 'A retained direct artifact run must be resumed without replacement source data.' );
			}
		}
		$workspace = self::workspace( $import_id, false );
		if ( is_wp_error( $workspace ) ) {
			return $workspace;
		}
		$run = self::read_run( $workspace, $import_id );
		if ( is_wp_error( $run ) ) {
			return $run;
		}
		$requested = array(
			'source_type' => $source_type,
			'operation'   => $operation,
			'args'        => self::binding_args( $args ),
			'owner'       => self::owner(),
		);
		foreach ( $requested as $key => $value ) {
			if ( self::canonical( $value ) !== self::canonical( $run['binding'][ $key ] ?? null ) ) {
				return new WP_Error( 'static_site_importer_direct_artifact_run_mismatch', 'The direct artifact import_id does not match this source type, operation, import options, or owner.' );
			}
		}
		if ( self::implementation_binding() !== ( $run['binding']['implementation'] ?? null ) ) {
			return new WP_Error( 'static_site_importer_direct_artifact_implementation_changed', 'The retained direct artifact run was created by a different compiler or policy implementation.' );
		}
		if ( 'completed' === ( $run['state'] ?? '' ) ) {
			$final = self::read_checkpoint( $workspace, $run, $run['refs']['final'] ?? array(), 'final' );
			return is_wp_error( $final ) ? $final : self::with_run_observations( $final['response'], $run );
		}

		return self::execute( $workspace, $run, $args );
	}

	/**
	 * Locate the newest retained, still-running run this request could resume.
	 *
	 * Matches the identity resume() re-validates — the normalized artifact
	 * content hash plus the stored binding (source type, operation, normalized
	 * args, owner) and the compiler/policy implementation binding — so a
	 * discovered import_id is safe to hand straight to resume(). Completed and
	 * failed runs are never matched: a completed run replays its terminal
	 * receipt only through an explicit import_id, and a failed run restarts
	 * deliberately.
	 *
	 * @param array<string,mixed> $artifact
	 * @param array<string,mixed> $args
	 * @return string The resumable import_id, or '' when none matches.
	 */
	public static function find_resumable( array $artifact, array $args, string $source_type, string $operation ): string {
		$root = self::root();
		if ( ! self::runtime_available() || ! is_dir( $root ) ) {
			return '';
		}
		$requested = array(
			'source_type'     => $source_type,
			'operation'       => $operation,
			'args'            => self::binding_args( $args ),
			'owner'           => self::owner(),
			'source_identity' => self::hash_json( $artifact, false ),
			'implementation'  => self::implementation_binding(),
		);
		$found     = '';
		$found_at  = 0;
		$entries   = scandir( $root );
		foreach ( false === $entries ? array() : $entries as $entry ) {
			if ( ! preg_match( '/^\.ssi-artifact-run-direct-([a-f0-9]{64})$/D', $entry, $matched ) ) {
				continue;
			}
			$workspace = self::workspace( $matched[1], false );
			if ( is_wp_error( $workspace ) || $workspace->is_expired() ) {
				continue;
			}
			$run = self::read_run( $workspace, $matched[1] );
			if ( is_wp_error( $run ) || 'running' !== ( $run['state'] ?? '' ) ) {
				continue;
			}
			foreach ( $requested as $key => $value ) {
				if ( self::canonical( $value ) !== self::canonical( $run['binding'][ $key ] ?? null ) ) {
					continue 2;
				}
			}
			$updated = (int) @filemtime( trailingslashit( $root ) . $entry . '/run.json' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A vanished run.json only demotes the candidate's recency.
			if ( '' === $found || $updated >= $found_at ) {
				$found    = $matched[1];
				$found_at = $updated;
			}
		}
		return $found;
	}

	/** Compile one isolated page shard and publish only immutable receipt checkpoints. */
	public static function compile_worker( string $import_id, array $page_ids ) {
		self::$checkpoint_read_cache = array();
		if ( ! preg_match( '/^[a-f0-9]{64}$/', $import_id ) || empty( $page_ids ) || array_values( array_unique( array_filter( $page_ids, 'is_string' ) ) ) !== array_values( $page_ids ) ) {
			return new WP_Error( 'static_site_importer_direct_artifact_worker_request_invalid', 'The direct artifact compile worker request is invalid.' );
		}
		$workspace = self::workspace( $import_id, false );
		if ( is_wp_error( $workspace ) ) {
			return $workspace;
		}
		$run = self::read_run( $workspace, $import_id );
		if ( is_wp_error( $run ) ) {
			return $run;
		}
		if ( self::owner() !== ( $run['binding']['owner'] ?? '' ) || self::implementation_binding() !== ( $run['binding']['implementation'] ?? null ) ) {
			return new WP_Error( 'static_site_importer_direct_artifact_worker_mismatch', 'The compile worker does not match the retained run owner or implementation.' );
		}
		if ( count( array_intersect( $run['page_ids'] ?? array(), $page_ids ) ) !== count( $page_ids ) || empty( $run['refs']['shared'] ) ) {
			return new WP_Error( 'static_site_importer_direct_artifact_worker_pages_invalid', 'The compile worker page shard is not part of the retained run.' );
		}

		$plan = null;
		try {
			$shared_state = self::read_checkpoint( $workspace, $run, $run['refs']['shared'], 'shared' );
			if ( is_wp_error( $shared_state ) ) {
				return $shared_state;
			}
			$shared       = $shared_state['plan'];
			$compiler     = self::compiler();
			$compile_page = is_wp_error( $compiler ) ? null : array( $compiler, 'compilePreparedPages' );
			if ( is_wp_error( $compiler ) || ! is_callable( $compile_page ) ) {
				return is_wp_error( $compiler ) ? $compiler : new WP_Error( 'static_site_importer_invalid_transformer', 'The direct artifact compiler does not implement the staged compilation contract.' );
			}
			$published = 0;
			foreach ( $page_ids as $page_id ) {
				$plan     = null;
				$existing = self::existing_checkpoint_ref( $workspace, $run, self::page_file( 'receipts', $page_id ), 'receipt' );
				if ( is_wp_error( $existing ) ) {
					return $existing;
				}
				$page_state = self::read_checkpoint( $workspace, $run, $run['refs']['pages'][ $page_id ] ?? array(), 'page_plan' );
				if ( is_wp_error( $page_state ) ) {
					return $page_state;
				}
				$plan = $page_state['plan'];
				if ( ! empty( $existing ) ) {
					$receipt_state = self::read_checkpoint( $workspace, $run, $existing, 'receipt' );
					$valid         = is_wp_error( $receipt_state ) ? $receipt_state : self::validate_receipt( $receipt_state['receipt'], $plan, $shared );
					if ( is_wp_error( $valid ) ) {
						return $valid;
					}
					continue;
				}
				$worker_reader = self::payload_reader( $workspace );
				$journals      = self::chrome_journals( $workspace );
				$cpu_start     = self::cpu_clock_us();
				$receipt       = call_user_func( $compile_page, $shared, array( $plan ), $worker_reader, $journals );
				$cpu_ms        = self::cpu_elapsed_ms( $cpu_start, self::cpu_clock_us() );
				if ( ! is_array( $receipt ) || array( $page_id ) !== array_keys( $receipt ) ) {
					return new WP_Error( 'static_site_importer_direct_artifact_receipt_set_mismatch', 'Blocks Engine did not return the exact requested compiled page receipt.' );
				}
				$valid = self::validate_receipt( $receipt[ $page_id ], $plan, $shared );
				if ( is_wp_error( $valid ) ) {
					return $valid;
				}
				$checkpoint = self::publish_checkpoint(
					$workspace,
					$run,
					'receipt',
					self::page_file( 'receipts', $page_id ),
					array(
						'page_id' => $page_id,
						'receipt' => $receipt[ $page_id ],
					),
					$cpu_ms
				);
				if ( is_wp_error( $checkpoint ) ) {
					return $checkpoint;
				}
				++$published;
			}
			return array(
				'success'           => true,
				'published'         => $published,
				'peak_memory_bytes' => memory_get_peak_usage( true ),
			);
		} catch ( Throwable $error ) {
			$diagnostics = Static_Site_Importer_Public_Error_Projection::project_public_diagnostics(
				array(
					array(
						'code'                => 'static_site_importer_direct_artifact_worker_failed',
						'phase'               => 'compile_pages',
						'source_path'         => self::compile_source_path( $plan ),
						'exception_class'     => get_class( $error ),
						'exception_locations' => self::exception_locations( $error, true ),
						'message'             => $error->getMessage(),
					),
				)
			);
			return new WP_Error( 'static_site_importer_direct_artifact_worker_failed', $diagnostics[0]['message'] );
		}
	}

	/** Use the document path, or the compilation scope ID when it owns multiple documents. */
	private static function compile_source_path( ?array $plan ): string {
		$paths = array();
		foreach ( $plan['artifact']['files'] ?? array() as $file ) {
			if ( in_array( $file['kind'] ?? '', array( 'html', 'markdown', 'mdx' ), true ) ) {
				$paths[] = $file['path'];
			}
		}
		return 1 === count( $paths ) ? $paths[0] : ( $plan['page_id'] ?? '' );
	}

	/** Continue the phase machine until its server-owned work boundary. */
	private static function execute( Static_Site_Importer_Artifact_Run_Workspace $workspace, array $run, array $request_args ) {
		$lock = $workspace->acquire_lock( 'execution.lock' );
		if ( is_wp_error( $lock ) ) {
			return self::continuation( $run, 'run_in_progress' );
		}
		try {
			return self::execute_locked( $workspace, $run, $request_args );
		} finally {
			$workspace->release_lock( $lock );
		}
	}

	private static function execute_locked( Static_Site_Importer_Artifact_Run_Workspace $workspace, array $run, array $request_args ) {
		if ( $workspace->is_expired() ) {
			$workspace->purge();
			return new WP_Error( 'static_site_importer_direct_artifact_run_expired', 'The retained direct artifact run expired and must be restarted.' );
		}
		// A terminal failure keeps only its evidence; its claim alone proves mutation may have happened.
		$claim = $workspace->path( 'materialization-claim' );
		if ( 'failed' === ( $run['state'] ?? '' ) && is_string( $claim ) && is_dir( $claim ) ) {
			return self::materialization_ambiguous();
		}
		$policy       = self::run_policy();
		$clock        = $policy['clock'];
		$run['state'] = 'running';
		$write        = self::write_run( $workspace, $run );
		if ( is_wp_error( $write ) ) {
			return self::fail( $workspace, $run, 'run_checkpoint', $write );
		}
		$final_ref = self::existing_checkpoint_ref( $workspace, $run, 'final-response.json', 'final' );
		if ( is_wp_error( $final_ref ) ) {
			return $final_ref;
		}
		if ( ! empty( $final_ref ) ) {
			$final = self::read_checkpoint( $workspace, $run, $final_ref, 'final' );
			if ( is_wp_error( $final ) ) {
				return $final;
			}
			$run['refs']['final']          = $final_ref;
			$run['state']                  = 'completed';
			$run['phase']                  = 'completed';
			$run['progress']['phase']      = 'completed';
			$run['progress']['updated_at'] = gmdate( 'c' );
			$write                         = self::write_run( $workspace, $run );
			return is_wp_error( $write ) ? self::fail( $workspace, $run, 'terminal_checkpoint', $write ) : self::with_run_observations( $final['response'], $run );
		}

		try {
			$compiler = self::compiler();
			if ( is_wp_error( $compiler ) ) {
				return self::fail( $workspace, $run, 'compiler', $compiler );
			}
			$prepare_shared  = array( $compiler, 'prepareShared' );
			$prepare_pages   = array( $compiler, 'preparePages' );
			$compile_pages   = array( $compiler, 'compilePreparedPages' );
			$compose         = array( $compiler, 'compose' );
			$payload_reader  = self::payload_reader( $workspace );
			$chrome_journals = self::chrome_journals( $workspace );
			if ( ! is_callable( $prepare_shared ) || ! is_callable( $prepare_pages ) || ! is_callable( $compile_pages ) || ! is_callable( $compose ) ) {
				return self::fail( $workspace, $run, 'compiler', new WP_Error( 'static_site_importer_invalid_transformer', 'The direct artifact compiler does not implement the staged compilation contract.' ) );
			}
			$artifact_state = null;
			$load_artifact  = static function () use ( &$artifact_state, $workspace, $run ) {
				if ( null === $artifact_state ) {
					$artifact_state = self::read_checkpoint( $workspace, $run, $run['refs']['artifact'], 'artifact' );
				}
				return $artifact_state;
			};

			// Once composition is durable it is the only input materialization reads. Retained
			// shared plans, page plans and receipts would only inflate this runtime's heap, so
			// a run that already holds its composed checkpoint skips every earlier phase.
			$shared   = array();
			$deadline = call_user_func( $clock ) + $policy['max_invocation_seconds'];
			if ( empty( $run['refs']['composed'] ) ) {
				if ( empty( $run['refs']['shared'] ) ) {
					$shared_ref = self::existing_checkpoint_ref( $workspace, $run, 'shared-plan.json', 'shared' );
					if ( is_wp_error( $shared_ref ) ) {
						return $shared_ref;
					}
					if ( ! empty( $shared_ref ) ) {
						$shared_state = self::read_checkpoint( $workspace, $run, $shared_ref, 'shared' );
						if ( is_wp_error( $shared_state ) ) {
							return $shared_state;
						}
						$run['refs']['shared'] = $shared_ref;
						$run['page_ids']       = array_values( $shared_state['plan']['analysis']['page_ids'] );
						sort( $run['page_ids'], SORT_STRING );
						$run['work']['shared_prepares'] = 1;
					}
				}
				if ( empty( $run['refs']['shared'] ) ) {
					$artifact_state = $load_artifact();
					if ( is_wp_error( $artifact_state ) ) {
						return $artifact_state;
					}
					$started = microtime( true );
					$entered = self::enter_phase( $workspace, $run, 'prepare_shared' );
					if ( is_wp_error( $entered ) ) {
						return $entered;
					}
					$run = $entered;
					self::before_phase( 'prepare_shared', $run );
					$shared = call_user_func( $prepare_shared, $artifact_state['artifact'], $payload_reader );
					if ( 'blocks-engine/php-transformer/staged-shared-plan/v1' !== ( $shared['schema'] ?? '' ) || empty( $shared['digest'] ) || ! is_array( $shared['analysis']['page_ids'] ?? null ) ) {
						// ssi-error-class: integrity
						throw new RuntimeException( 'Blocks Engine returned an invalid shared plan.' );
					}
					$ref = self::publish_checkpoint( $workspace, $run, 'shared', 'shared-plan.json', array( 'plan' => $shared ) );
					if ( is_wp_error( $ref ) ) {
						return self::fail( $workspace, $run, 'prepare_shared', $ref );
					}
					$run['refs']['shared'] = $ref;
					$run['page_ids']       = array_values( $shared['analysis']['page_ids'] );
					sort( $run['page_ids'], SORT_STRING );
					self::record_peak_memory( $run, 'prepare_shared', memory_get_peak_usage( true ) );
					$run['work']['shared_prepares']           = 1;
					$run['timings']['prepare_shared_seconds'] = microtime( true ) - $started;
					$run['phase']                             = 'preparing_pages';
					$run['progress']['phase']                 = 'preparing_pages';
					$run['progress']['page_count']            = count( $run['page_ids'] );
					$run['progress']['updated_at']            = gmdate( 'c' );
					$write                                    = self::write_run( $workspace, $run );
					if ( is_wp_error( $write ) ) {
						return self::fail( $workspace, $run, 'prepare_shared_checkpoint', $write );
					}
					// The shared checkpoint is durable and is what page preparation reads.
					// A host that runs each step in a fresh runtime yields here, so the
					// source artifact, the returned plan and the engine's preparation
					// garbage unwind before page preparation reads the checkpoint back.
					if ( $policy['yield_after_prepare_shared'] ) {
						self::$checkpoint_read_cache = array();
						return self::continuation( $run, 'shared_prepared' );
					}
				}

				$shared_state = self::read_checkpoint( $workspace, $run, $run['refs']['shared'], 'shared' );
				if ( is_wp_error( $shared_state ) ) {
					return $shared_state;
				}
				$shared  = $shared_state['plan'];
				$adopted = self::adopt_page_plans( $workspace, $run, $shared );
				if ( is_wp_error( $adopted ) ) {
					return $adopted;
				}
				if ( ( $run['refs']['pages'] ?? array() ) !== $adopted ) {
					$run['refs']['pages']                   = $adopted;
					$run['work']['page_plans_prepared']     = count( $adopted );
					$run['progress']['prepared_page_count'] = count( $adopted );
					$run['progress']['updated_at']          = gmdate( 'c' );
					$write                                  = self::write_run( $workspace, $run );
					if ( is_wp_error( $write ) ) {
						return self::fail( $workspace, $run, 'prepare_pages_checkpoint', $write );
					}
				}
				// Retained-state validation is prerequisite work; reserve the full
				// invocation budget for a new bounded prepare/compile unit.
				$deadline = call_user_func( $clock ) + $policy['max_invocation_seconds'];

				$pending_plans = array_values( array_diff( $run['page_ids'], array_keys( $run['refs']['pages'] ?? array() ) ) );
				$prepare_ids   = self::deadline_reached( $deadline, $clock ) ? array() : $pending_plans;
				if ( ! empty( $prepare_ids ) ) {
					if ( self::deadline_reached( $deadline, $clock ) ) {
						return self::continuation( $run, 'deadline_exhausted' );
					}
					$started = microtime( true );
					$entered = self::enter_phase( $workspace, $run, 'prepare_pages', $prepare_ids );
					if ( is_wp_error( $entered ) ) {
						return $entered;
					}
					$run            = $entered;
					$artifact_state = $load_artifact();
					if ( is_wp_error( $artifact_state ) ) {
						return $artifact_state;
					}
					self::before_phase( 'prepare_pages', $run, $prepare_ids );
					$run['work']['page_prepare_passes'] = (int) $run['work']['page_prepare_passes'] + 1;
					$page_plans                         = call_user_func( $prepare_pages, $artifact_state['artifact'], $shared, $payload_reader );
					foreach ( $prepare_ids as $page_id ) {
						$page_plan = $page_plans[ $page_id ] ?? null;
						$validated = self::validate_page_plan( $page_plan, $shared, $page_id );
						if ( is_wp_error( $validated ) ) {
							return self::fail( $workspace, $run, 'prepare_pages', $validated, array( $page_id ) );
						}
						$relative = self::page_file( 'page-plans', $page_id );
						$ref      = self::publish_checkpoint(
							$workspace,
							$run,
							'page_plan',
							$relative,
							array(
								'page_id' => $page_id,
								'plan'    => $page_plan,
							)
						);
						if ( is_wp_error( $ref ) ) {
							return self::fail( $workspace, $run, 'prepare_pages', $ref, array( $page_id ) );
						}
						self::record_peak_memory( $run, 'prepare_pages', memory_get_peak_usage( true ) );
						$run['refs']['pages'][ $page_id ] = $ref;
						// Payload size orders fanout dispatch; it is never part of a checkpoint identity.
						$run['page_bytes'][ $page_id ]          = (int) ( $page_plan['summary']['bytes'] ?? 0 );
						$run['work']['page_plans_prepared']     = count( $run['refs']['pages'] );
						$run['progress']['prepared_page_count'] = count( $run['refs']['pages'] );
						$run['progress']['updated_at']          = gmdate( 'c' );
						$write                                  = self::write_run( $workspace, $run );
						if ( is_wp_error( $write ) ) {
							return self::fail( $workspace, $run, 'prepare_pages_checkpoint', $write, array( $page_id ) );
						}
					}
					// Workers consume the durable page checkpoints. Release the complete
					// preparation projection before their allocations overlap this host.
					unset( $page_plans, $page_plan );
					$run['timings']['prepare_pages_seconds'] = (float) ( $run['timings']['prepare_pages_seconds'] ?? 0 ) + microtime( true ) - $started;
					$run['phase']                            = 'compiling_pages';
					$run['progress']['phase']                = 'compiling_pages';
					$run['progress']['updated_at']           = gmdate( 'c' );
					$write                                   = self::write_run( $workspace, $run );
					if ( is_wp_error( $write ) ) {
						return self::fail( $workspace, $run, 'prepare_pages_checkpoint', $write, $prepare_ids );
					}
				}
				$remaining_plans = count( $run['page_ids'] ) - count( $run['refs']['pages'] ?? array() );
				if ( 0 < $remaining_plans ) {
					$reason = self::deadline_reached( $deadline, $clock ) ? 'deadline_exhausted' : 'pages_remaining';
					return self::continuation( $run, $reason );
				}
				// Preparation is durable. Workers read their own checkpoints; the host
				// only needs shared analysis until composition and can reload the source
				// for materialization through $load_artifact.
				$artifact_state              = null;
				self::$checkpoint_read_cache = array();
				gc_mem_caches();

				$adopted = self::adopt_receipts( $workspace, $run, $shared );
				if ( is_wp_error( $adopted ) ) {
					return $adopted;
				}
				if ( ( $run['refs']['receipts'] ?? array() ) !== $adopted ) {
					$run['refs']['receipts'] = $adopted;
					foreach ( array_keys( $adopted ) as $page_id ) {
						$run['work']['page_compile_counts'][ $page_id ] = 1;
					}
					$run['work']['pages_compiled']    = count( $adopted );
					$run['work']['compile_batches']   = max( (int) ( $run['work']['compile_batches'] ?? 0 ), empty( $adopted ) ? 0 : 1 );
					$run['progress']['receipt_count'] = count( $adopted );
					$run['progress']['updated_at']    = gmdate( 'c' );
					$write                            = self::write_run( $workspace, $run );
					if ( is_wp_error( $write ) ) {
						return self::fail( $workspace, $run, 'compile_pages_checkpoint', $write, array_keys( $adopted ) );
					}
				}

				self::publish_compile_progress( $run );

				// Each batch is durable before the next starts, so a host whose runtime
				// is not bounded by a request deadline can compile several per step.
				// Batch-local checkpoint reads are released between batches.
				$run['work']['compile_policy'] = array(
					'compile_workers' => $policy['compile_workers'],
					'compile_cpus'    => $policy['compile_cpus'] ?? null,
					'compile_memory'  => $policy['compile_memory'] ?? null,
				);
				$batches                       = 0;
				$entry_id                      = (string) ( $shared['analysis']['entry_path'] ?? '' );
				$compile_deadline              = null !== $policy['import_deadline_seconds'] && isset( $run['started_at'] )
					? (float) $run['started_at'] + $policy['import_deadline_seconds']
					: null;

				$finish_cost              = $policy['import_finish_seconds_per_page'];
				$compile_budget_exhausted = false;
				do {
					self::release_page_checkpoints();
					$pending = array_values( array_diff( $run['page_ids'], array_keys( $run['refs']['receipts'] ?? array() ), $run['deadline_skipped_pages'] ?? array() ) );
					// Build the entrypoint first so a short budget still produces a usable site.
					if ( in_array( $entry_id, $pending, true ) ) {
						$pending = array_merge( array( $entry_id ), array_values( array_diff( $pending, array( $entry_id ) ) ) );
					}
					if ( 'fanout' === $policy['compile_mode'] ) {
						$pending = self::largest_pages_first( $pending, $run['page_bytes'] ?? array(), $entry_id );
					}
					// Workers draw from one queue of every pending page, so a slow page never
					// holds the others back; the fanout stops the queue at the deadlines.
					$batch_ids = 'fanout' === $policy['compile_mode'] ? $pending : array_slice( $pending, 0, $policy['compile_in_process_pages'] );
					if ( empty( $batch_ids ) ) {
						break;
					}
					$worker_deadline = $compile_deadline;
					$mandatory       = null !== $compile_deadline && $entry_id === $batch_ids[0];
					$start_page      = null;
					if ( $mandatory ) {
						// Compile the entrypoint before committing time to any optional pages.
						$batch_ids = array( $entry_id );
					} elseif ( null !== $compile_deadline && null !== $finish_cost ) {
						// The coordinator owns admission for both local and parallel pages.
						// Reserve before dispatch so every worker sees the same count, even
						// before another worker has published its receipt.
						$scheduled  = $run['refs']['receipts'] ?? array();
						$start_page = static function ( string $page_id ) use ( &$scheduled, $clock, $compile_deadline, $finish_cost ): bool {
							if ( isset( $scheduled[ $page_id ] ) ) {
								// A worker retry already owns this reservation.
								return true;
							}
							if ( self::deadline_reached( $compile_deadline - count( $scheduled ) * $finish_cost, $clock ) ) {
								return false;
							}
							$scheduled[ $page_id ] = true;
							return true;
						};
					} elseif ( null !== $compile_deadline ) {
						$compiled = count( $run['refs']['receipts'] ?? array() );
						$rate     = (float) ( $run['timings']['compile_pages_seconds'] ?? 0 ) / max( 1, $compiled );
						$now      = (float) call_user_func( $clock );
						$fit      = count( $batch_ids );
						$sample   = 1 === $compiled && 'fanout' === $policy['compile_mode'];
						if ( $sample ) {
							// Sample two waves before planning the rest: the entrypoint compiles
							// alone and its cost includes startup, unlike the full worker queue.
							$fit = min( $fit, 2 * $policy['compile_workers'] * $policy['compile_shard_pages'] );
						}
						// Shrink the batch to what still fits with the latest measured rate.
						while ( 0 < $fit && $now + $rate * $fit >= $compile_deadline - self::project_compose_seconds( $compiled + $fit, $rate ) ) {
							--$fit;
						}
						// Even if the entrypoint rate predicts no fit, let one optional worker
						// sample the available compile window without using the compose reserve.
						if ( 0 === $fit && $sample && $now < $compile_deadline - self::project_compose_seconds( $compiled + 1, $rate ) ) {
							$fit = 1;
						}
						if ( 0 === $fit ) {
							$compile_budget_exhausted = true;
							break;
						}
						$batch_ids        = array_slice( $batch_ids, 0, $fit );
						$worker_deadline -= self::project_compose_seconds( $compiled + $fit, $rate );
					}
					if ( ! $mandatory && self::deadline_reached( $deadline, $clock ) ) {
						break;
					}
					{
					$started = (float) call_user_func( $clock );
					$entered = self::enter_phase( $workspace, $run, 'compile_pages', $batch_ids );
					if ( is_wp_error( $entered ) ) {
						return $entered;
					}
					$run = $entered;
					self::before_phase( 'compile_pages', $run, $batch_ids );
					$plans = array();
					// Adopt published receipts as workers finish: the queue can hold the whole
					// site, so progress and the run checkpoint cannot wait for its end.
					$compile_seconds = (float) ( $run['timings']['compile_pages_seconds'] ?? 0 );
					$adopt           = static function () use ( &$run, $workspace, $shared, $clock, $started, $compile_seconds ) {
						$adopted = self::adopt_receipts( $workspace, $run, $shared );
						self::release_page_checkpoints();
						if ( is_wp_error( $adopted ) ) {
							return $adopted;
						}
						$run['refs']['receipts'] = $adopted;
						foreach ( array_keys( $adopted ) as $page_id ) {
							$run['work']['page_compile_counts'][ $page_id ] = 1;
						}
						$run['work']['pages_compiled']           = count( $adopted );
						$run['progress']['receipt_count']        = count( $adopted );
						$run['progress']['updated_at']           = gmdate( 'c' );
						$run['timings']['compile_pages_seconds'] = $compile_seconds + (float) call_user_func( $clock ) - $started;
						return $adopted;
					};
					// Explicit reservations are per page, so no worker can start an
					// unchecked second page within a shard.
					$shards = array_chunk( $batch_ids, null === $start_page ? $policy['compile_shard_pages'] : 1 );
					// Enforce the worker deadline even for a single shard.
					$fanout = 'fanout' === $policy['compile_mode'] && ( null !== $compile_deadline || 1 < count( $shards ) ) ? call_user_func(
						$policy['compile_fanout'],
						$run['import_id'],
						$shards,
						$policy['compile_workers'],
						array(
							'deadline'   => $worker_deadline,
							'entry_id'   => $entry_id,
							'yield_at'   => $deadline,
							'clock'      => $clock,
							'start_page' => $start_page,
							'on_finish'  => static function () use ( &$run, $workspace, $adopt ): void {
								$known = count( $run['refs']['receipts'] ?? array() );
								// A failure here surfaces from the same calls after the fanout returns.
								if ( ! is_wp_error( $adopt() ) && count( $run['refs']['receipts'] ) > $known && ! is_wp_error( self::write_run( $workspace, $run ) ) ) {
									self::publish_compile_progress( $run );
								}
							},
						)
					) : null;

					$worker_metrics = is_wp_error( $fanout ) ? $fanout->get_error_data() : $fanout;
					if ( ! empty( $worker_metrics['peak_memory_bytes'] ) ) {
						self::record_peak_memory( $run, 'compile_pages', (int) $worker_metrics['peak_memory_bytes'] );
					}
					if ( is_wp_error( $fanout ) ) {
						return self::fail( $workspace, $run, 'compile_pages', $fanout, $batch_ids );
					}
					if ( true === $fanout || is_array( $fanout ) ) {
						$adopted = $adopt();
						if ( is_wp_error( $adopted ) ) {
							return self::fail( $workspace, $run, 'compile_pages', $adopted, $batch_ids );
						}
						$stalled_ids   = array();
						$unstarted_ids = array();
						foreach ( is_array( $fanout ) ? ( $fanout['stalled_workers'] ?? array() ) : array() as $stalled ) {
							foreach ( array_diff( $stalled['page_ids'], array_keys( $adopted ) ) as $page_id ) {
								if ( ! empty( $stalled['not_started'] ) && $entry_id !== $page_id ) {
									$unstarted_ids[] = $page_id;
									continue;
								}
								$stalled_ids[]                    = $page_id;
								$run['stalled_pages'][ $page_id ] = $stalled;
							}
						}
						$run['deadline_skipped_pages'] = array_values( array_unique( array_merge( $run['deadline_skipped_pages'] ?? array(), $stalled_ids ) ) );
						if ( in_array( $entry_id, $stalled_ids, true ) ) {
							return self::fail( $workspace, $run, 'compile_pages', new WP_Error( 'static_site_importer_omitted_entrypoint', 'The entrypoint compile worker stalled.', $run['stalled_pages'] ) );
						}
						// Pages the invocation deadline left unstarted stay pending for the next step.
						$deferred_ids = array_diff( is_array( $fanout ) ? ( $fanout['deferred_pages'] ?? array() ) : array(), array_keys( $adopted ) );
						if ( count( array_intersect( array_merge( array_keys( $adopted ), $stalled_ids, $unstarted_ids, $deferred_ids ), $batch_ids ) ) !== count( $batch_ids ) ) {
							return self::fail( $workspace, $run, 'compile_pages', new WP_Error( 'static_site_importer_direct_artifact_receipt_set_mismatch', 'Compile workers did not publish the exact requested receipt shards.' ), $batch_ids );
						}
						// The observed-rate policy can replan after making progress. An
						// explicit reservation only grows as pages start, so it is final.
						$compile_budget_exhausted = ! empty( $unstarted_ids ) && ( null !== $start_page || ( empty( $stalled_ids ) && empty( array_intersect( $batch_ids, array_keys( $adopted ) ) ) ) );
						self::record_peak_memory( $run, 'compile_pages', memory_get_peak_usage( true ) );
						$unattempted_ids                = array_merge( $deferred_ids, $unstarted_ids );
						$run['work']['compile_batches'] = (int) $run['work']['compile_batches'] + count( array_filter( $shards, static fn ( array $ids ): bool => ! empty( array_diff( $ids, $unattempted_ids ) ) ) );
						$write                          = self::write_run( $workspace, $run );
						if ( is_wp_error( $write ) ) {
							return self::fail( $workspace, $run, 'compile_pages_checkpoint', $write, $batch_ids );
						}
						$batch = null;
					} else {
						// Without workers this process compiles one shard's worth of pages itself.
						$batch_ids = array_slice( $batch_ids, 0, max( $policy['compile_in_process_pages'], count( $shards[0] ) ) );
						if ( ! $mandatory && null !== $worker_deadline && self::deadline_reached( $worker_deadline, $clock ) ) {
							$compile_budget_exhausted = true;
							break;
						}
						foreach ( $batch_ids as $page_id ) {
							$page_state = self::read_checkpoint( $workspace, $run, $run['refs']['pages'][ $page_id ] ?? array(), 'page_plan' );
							if ( is_wp_error( $page_state ) ) {
								return $page_state;
							}
							$plans[ $page_id ] = $page_state['plan'];
						}
						// Like a worker shard, an in-process batch is scheduled together
						// but compiles one page per call so each receipt has its own CPU time.
						$batch    = array();
						$page_cpu = array();
						foreach ( $plans as $page_id => $plan ) {
							if ( null !== $start_page && ! $start_page( $page_id ) ) {
								$compile_budget_exhausted = true;
								break;
							}
							$cpu_start = self::cpu_clock_us();
							try {
								$compiled_page = call_user_func( $compile_pages, $shared, array( $plan ), $payload_reader, $chrome_journals );
							} catch ( Throwable $error ) {
								return self::fail( $workspace, $run, 'compile_pages', $error, array( $page_id ), self::compile_source_path( $plan ) );
							}
							$page_cpu[ $page_id ] = self::cpu_elapsed_ms( $cpu_start, self::cpu_clock_us() );
							if ( ! is_array( $compiled_page ) || array( $page_id ) !== array_keys( $compiled_page ) ) {
								return self::fail( $workspace, $run, 'compile_pages', new WP_Error( 'static_site_importer_direct_artifact_receipt_set_mismatch', 'Blocks Engine did not return the exact requested compiled page receipt.' ), $batch_ids );
							}
							$batch[ $page_id ] = $compiled_page[ $page_id ];
						}
					}
					if ( array() === $batch ) {
						break;
					}
					if ( null !== $batch ) {
						$batch_ids = array_keys( $batch );
						foreach ( $batch_ids as $page_id ) {
							$valid = self::validate_receipt( $batch[ $page_id ], $plans[ $page_id ], $shared );
							if ( is_wp_error( $valid ) ) {
								return self::fail( $workspace, $run, 'compile_pages', $valid, $batch_ids );
							}
						}
						$run['work']['compile_batches'] = (int) $run['work']['compile_batches'] + 1;
						foreach ( $batch_ids as $page_id ) {
							$receipt = $batch[ $page_id ];
							$ref     = self::publish_checkpoint(
								$workspace,
								$run,
								'receipt',
								self::page_file( 'receipts', $page_id ),
								array(
									'page_id' => $page_id,
									'receipt' => $receipt,
								),
								$page_cpu[ $page_id ]
							);
							if ( is_wp_error( $ref ) ) {
								return self::fail( $workspace, $run, 'compile_pages', $ref, $batch_ids );
							}
							self::record_peak_memory( $run, 'compile_pages', memory_get_peak_usage( true ) );
							$run['refs']['receipts'][ $page_id ]            = $ref;
							$run['work']['pages_compiled']                  = (int) $run['work']['pages_compiled'] + 1;
							$run['work']['page_compile_counts'][ $page_id ] = (int) ( $run['work']['page_compile_counts'][ $page_id ] ?? 0 ) + 1;
							$run['progress']['receipt_count']               = count( $run['refs']['receipts'] );
							$run['progress']['updated_at']                  = gmdate( 'c' );
							$write = self::write_run( $workspace, $run );
							if ( is_wp_error( $write ) ) {
								return self::fail( $workspace, $run, 'compile_pages_checkpoint', $write, array( $page_id ) );
							}
						}
						$run['timings']['compile_pages_seconds'] = (float) ( $run['timings']['compile_pages_seconds'] ?? 0 ) + (float) call_user_func( $clock ) - $started;
						$write                                   = self::write_run( $workspace, $run );
						if ( is_wp_error( $write ) ) {
							return self::fail( $workspace, $run, 'compile_pages_checkpoint', $write, $batch_ids );
						}
					}
					}
					self::publish_compile_progress( $run );
					++$batches;
				} while ( ! $compile_budget_exhausted && $policy['compile_batches_per_invocation'] > $batches );

				$remaining                = array_diff( $run['page_ids'], array_keys( $run['refs']['receipts'] ?? array() ), $run['deadline_skipped_pages'] ?? array() );
				$compile_budget_exhausted = $compile_budget_exhausted || ( null !== $compile_deadline && self::deadline_reached( $compile_deadline, $clock ) );
				if ( ! empty( $remaining ) && ( ! $compile_budget_exhausted || in_array( $entry_id, $remaining, true ) ) && empty( $run['deadline_finalized'] ) ) {
					return self::continuation( $run, self::deadline_reached( $deadline, $clock ) ? 'deadline_exhausted' : 'pages_remaining' );
				}
				if ( $compile_budget_exhausted && empty( $run['deadline_finalized'] ) ) {
					$run['deadline_skipped_pages'] = array_values( array_diff( $run['page_ids'], array_keys( $run['refs']['receipts'] ?? array() ) ) );
					$run['deadline_finalized']     = true;
					$write                         = self::write_run( $workspace, $run );
					if ( is_wp_error( $write ) ) {
						return $write;
					}
				}
			}

			if ( empty( $run['refs']['composed'] ) ) {
				$composed_ref = self::existing_checkpoint_ref( $workspace, $run, 'composed-result.json', 'composed' );
				if ( is_wp_error( $composed_ref ) ) {
					return $composed_ref;
				}
				if ( ! empty( $composed_ref ) ) {
					$run['refs']['composed']     = $composed_ref;
					$run['work']['compositions'] = 1;
				}
			}
			if ( empty( $run['refs']['composed'] ) ) {
				$receipts = self::complete_receipts( $workspace, $run, $shared );
				if ( is_wp_error( $receipts ) ) {
					return self::fail( $workspace, $run, 'compose', $receipts );
				}
				$started = microtime( true );
				$entered = self::enter_phase( $workspace, $run, 'compose', $run['page_ids'] );
				if ( is_wp_error( $entered ) ) {
					return $entered;
				}
				$run = $entered;
				self::before_phase( 'compose', $run, $run['page_ids'] );
				$last_published = 0.0;
				$on_progress    = static function ( string $stage, int $done, int $total ) use ( &$run, &$last_published ): void {
					$previous_stage                     = $run['progress']['stage'] ?? null;
					$run['progress']['stage']           = $stage;
					$run['progress']['completed_units'] = $done;
					$run['progress']['total_units']     = $total;
					$run['progress']['updated_at']      = gmdate( 'c' );

					// Stage boundaries bypass the throttle so even short stages are visible.
					$now = microtime( true );
					if ( $previous_stage !== $stage || $done >= $total || $now - $last_published >= 5.0 ) {
						$last_published = $now;
						try {
							self::publish_progress( $run, 'compose_in_progress' );
						} catch ( Throwable $e ) {
							// Like Blocks Engine's callback, compose progress is advisory.
							return;
						}
					}
				};
				// Time the compiler's progress stages independently of its internal
				// wall-clock timers. Counted progress can subdivide an engine step.
				$cpu_steps  = array();
				$stage      = 'compose';
				$step_start = null;
				$step_wall  = 0.0;
				$mark_step  = static function ( ?int $now ) use ( &$stage, &$cpu_steps, &$step_start, &$step_wall ): void {
					$cpu_ms = self::cpu_elapsed_ms( $step_start, $now );
					if ( null !== $cpu_ms ) {
						$cpu_steps[ $stage ] ??= array(
							'step'   => $stage,
							'ms'     => 0.0,
							'cpu_ms' => 0.0,
							'calls'  => 0,
						);

						$cpu_steps[ $stage ]['cpu_ms'] += $cpu_ms;
						$cpu_steps[ $stage ]['ms']     += ( microtime( true ) - $step_wall ) * 1000;
						++$cpu_steps[ $stage ]['calls'];
					}
				};
				$observe    = static function ( string $next, int $done, int $total ) use ( $on_progress, $mark_step, &$stage, &$step_start, &$step_wall ): void {
					if ( $stage !== $next ) {
						$now = self::cpu_clock_us();
						$mark_step( $now );
						$stage      = $next;
						$step_start = $now;
						$step_wall  = microtime( true );
					}
					$on_progress( $next, $done, $total );
				};
				try {
					$on_progress( 'compose', 0, 1 );
					$cpu_start  = self::cpu_clock_us();
					$step_start = $cpu_start;
					$step_wall  = microtime( true );
					$result     = call_user_func( $compose, $shared, array_values( $receipts ), $payload_reader, $observe );
					$cpu_end    = self::cpu_clock_us();
					$mark_step( $cpu_end );
					$cpu_ms = self::cpu_elapsed_ms( $cpu_start, $cpu_end );
					if ( null !== $cpu_ms ) {
						$run['compose_cpu_ms'] = $cpu_ms;
					}
					if ( ! empty( $cpu_steps ) ) {
						$run['step_timings']['compose_progress'] = array_values( $cpu_steps );
					}
				} finally {
					unset( $run['progress']['stage'], $run['progress']['completed_units'], $run['progress']['total_units'] );
				}
				if ( ! is_object( $result ) || ! is_callable( array( $result, 'toCompactWordPressSitePlanView' ) ) ) {
					// ssi-error-class: integrity
					throw new RuntimeException( 'Blocks Engine returned an invalid composed result.' );
				}
				if ( 'failed' === ( $result->status ?? null ) && empty( $result->sourceReports['wordpress_site_plan'] ?? null ) ) {
					// A failed result without a canonical plan cannot be compacted; fail with the compiler's own diagnostics.
					return self::fail( $workspace, $run, 'compose', self::composed_failure( $result ), $run['page_ids'] );
				}
				$composed = $result->toCompactWordPressSitePlanView();
				if ( 'blocks-engine/wordpress-site-plan-view/v2' !== ( $composed['schema'] ?? '' ) ) {
					// ssi-error-class: integrity
					throw new RuntimeException( 'Blocks Engine did not compact the composed WordPress site plan view.' );
				}
				$metrics = is_array( $result->metrics ?? null ) ? $result->metrics : array();
				if ( 0 !== (int) ( $metrics['html_document_transform_count'] ?? 0 ) || 0 !== (int) ( $metrics['normalization_count'] ?? 0 ) ) {
					// ssi-error-class: integrity
					throw new RuntimeException( sprintf( 'Terminal receipt composition performed %d HTML transforms and %d normalization passes.', (int) ( $metrics['html_document_transform_count'] ?? 0 ), (int) ( $metrics['normalization_count'] ?? 0 ) ) );
				}
				// Step timings are run-only observations, never part of a checkpoint identity.
				if ( ! empty( $metrics['step_timings'] ) && is_array( $metrics['step_timings'] ) ) {
					$run['step_timings']['compose'] = $metrics['step_timings'];
				}
				unset( $metrics['step_timings'] );
				// Publication encodes and hashes the whole composed payload; release the
				// uncompacted result, the receipts and the shared plan it was built from first.
				unset( $result, $receipts );
				$shared                      = array();
				self::$checkpoint_read_cache = array();
				gc_collect_cycles();
				gc_mem_caches();
				$ref = self::publish_checkpoint(
					$workspace,
					$run,
					'composed',
					'composed-result.json',
					array(
						'result'        => $composed,
						'terminal_work' => $metrics,
					)
				);
				if ( is_wp_error( $ref ) ) {
					return self::fail( $workspace, $run, 'compose', $ref, $run['page_ids'] );
				}
				self::record_peak_memory( $run, 'compose', memory_get_peak_usage( true ) );
				$run['refs']['composed']           = $ref;
				$run['work']['compositions']       = 1;
				$run['timings']['compose_seconds'] = microtime( true ) - $started;
				$run['phase']                      = 'composed';
				$run['progress']['phase']          = 'composed';
				$run['progress']['updated_at']     = gmdate( 'c' );
				$write                             = self::write_run( $workspace, $run );
				if ( is_wp_error( $write ) ) {
					return self::fail( $workspace, $run, 'compose_checkpoint', $write, $run['page_ids'] );
				}
				// The composed checkpoint is durable and is all that materialization
				// reads. A host that runs each step in a fresh runtime yields here,
				// so composition's working set (the full result, and the receipts and
				// page plans the read cache pins) unwinds before that checkpoint is
				// read back into a clean runtime instead of on top of compose's peak.
				if ( $policy['yield_after_compose'] && empty( $run['deadline_finalized'] ) ) {
					self::$checkpoint_read_cache = array();
					return self::continuation( $run, 'composed' );
				}
			}

			$composed_state = self::read_checkpoint( $workspace, $run, $run['refs']['composed'], 'composed' );
			if ( is_wp_error( $composed_state ) ) {
				return $composed_state;
			}
			// Retained-state validation is prerequisite work; reserve the full
			// invocation budget for lifecycle preparation/materialization.
			$deadline = call_user_func( $clock ) + $policy['max_invocation_seconds'];
			// Acceptance is decided here, once, before any WordPress mutation. A
			// non-entrypoint page Blocks Engine omitted is a page-level loss, and a
			// source file it dropped at a declared limit is a file-level loss: the
			// rest of the plan imports and each omission travels as a finding in
			// the plan diagnostics. Only a site without its entrypoint is refused.
			$plan_diagnostics = $composed_state['result']['wordpress_site_plan']['diagnostics'] ?? array();
			$entry_path       = (string) ( $composed_state['result']['wordpress_site_plan']['source']['entry_path'] ?? '' );
			if ( in_array( $entry_path, array_column( Static_Site_Importer_Diagnostic_Loss_Classes::omitted_pages( $plan_diagnostics ), 'source_path' ), true ) ) {
				return self::fail(
					$workspace,
					$run,
					'compose',
					new WP_Error(
						'static_site_importer_omitted_entrypoint',
						'The compiler omitted the entrypoint page; refusing to import a site without it.',
						array( 'source_path' => $entry_path )
					)
				);
			}
			if ( self::deadline_reached( $deadline, $clock ) && empty( $run['deadline_finalized'] ) ) {
				return self::continuation( $run, 'deadline_exhausted' );
			}
			$artifact_state = $load_artifact();
			if ( is_wp_error( $artifact_state ) ) {
				return $artifact_state;
			}
			$artifact = $artifact_state['artifact'];
			$args     = $artifact_state['args'];
			// Keep the destination pinned to the slug chosen before staged compilation.
			$args['slug']              = (string) $artifact['class_namespace'];
			$lifecycle_preparation_ref = self::existing_checkpoint_ref( $workspace, $run, 'lifecycle-preparation-response.json', 'lifecycle_preparation' );
			if ( is_wp_error( $lifecycle_preparation_ref ) ) {
				return $lifecycle_preparation_ref;
			}
			if ( ! empty( $lifecycle_preparation_ref ) ) {
				$run['refs']['lifecycle_preparation'] = $lifecycle_preparation_ref;
				$prepared                             = self::read_checkpoint( $workspace, $run, $lifecycle_preparation_ref, 'lifecycle_preparation' );
				if ( is_wp_error( $prepared ) ) {
					return $prepared;
				}
				if ( '' === trim( (string) ( $request_args['runtime_lifecycle_checkpoint'] ?? '' ) ) ) {
					return self::with_run_observations( $prepared['response'], $run );
				}
				$prepared_result     = $prepared['response']['result'];
				$prepared_request_id = (string) ( $prepared_result['fresh_runtime']['request_id'] ?? '' );
				if ( 'resume' !== ( $request_args['runtime_lifecycle_phase'] ?? '' )
					|| ! hash_equals( (string) $prepared_result['runtime_lifecycle_checkpoint'], (string) $request_args['runtime_lifecycle_checkpoint'] )
					|| ( '' !== $prepared_request_id && ! hash_equals( $prepared_request_id, (string) ( $request_args['runtime_lifecycle_request_id'] ?? '' ) ) ) ) {
					return new WP_Error( 'static_site_importer_direct_artifact_lifecycle_resume_mismatch', 'The runtime lifecycle resume transport does not match the durable dependency preparation response.' );
				}
				$args = self::with_lifecycle_transport( $args, $request_args );
			}

			$args['compiled_artifact_result']                         = $composed_state['result'];
			$args['_static_site_importer_precompiled_source']         = true;
			$args['_static_site_importer_payload_reader']             = $payload_reader;
			$args['_static_site_importer_lifecycle_reference_backed'] = true;
			if ( '' === trim( (string) ( $args['report'] ?? '' ) ) ) {
				$failed_plan_report = self::failed_plan_report_destination( $workspace );
				if ( is_wp_error( $failed_plan_report ) ) {
					return self::fail( $workspace, $run, 'failed_plan_report_destination', $failed_plan_report );
				}
				$args['failed_plan_report_destination'] = $failed_plan_report;
				$args['failed_plan_artifact_prefix']    = 'direct-' . $run['import_id'] . '/failed-plan';
			}

			if ( 'plan' === $run['binding']['operation'] ) {
				$entered = self::enter_phase( $workspace, $run, 'canonical_plan' );
				if ( is_wp_error( $entered ) ) {
					return $entered;
				}
				$run      = $entered;
				$response = Static_Site_Importer_Canonical_Import_Service::plan_artifact( $artifact, $args, $run['binding']['source_type'], $run['provenance'] );
				if ( empty( $response['success'] ) ) {
					return self::fail( $workspace, $run, 'canonical_plan', self::response_error( $response ) );
				}
				$response['source']['identity'] = (string) ( $run['binding']['source_identity'] ?? '' );
			} else {
				if ( empty( $lifecycle_preparation_ref ) && 'prepare' === ( $args['runtime_lifecycle_phase'] ?? '' ) ) {
					if ( ! $workspace->claim_directory( 'lifecycle-preparation-claim' ) ) {
						return self::fail( $workspace, $run, 'lifecycle_preparation_claim', new WP_Error( 'static_site_importer_direct_artifact_lifecycle_preparation_ambiguous', 'Runtime dependency preparation was already claimed without a durable result; the import will not repeat dependency mutation.' ) );
					}
					$run['work']['lifecycle_preparation_claims']   = 1;
					$run['work']['lifecycle_preparation_attempts'] = (int) $run['work']['lifecycle_preparation_attempts'] + 1;
					$args['import_run_id']                         = self::run_owner_id( $args, $run );

					$entered = self::enter_phase( $workspace, $run, 'prepare_lifecycle' );
					if ( is_wp_error( $entered ) ) {
						return $entered;
					}
					$run = $entered;
					self::before_phase( 'prepare_lifecycle', $run );
					$prepared = Static_Site_Importer_Theme_Generator::import_website_artifact( $artifact, $args );
					if ( is_wp_error( $prepared ) ) {
						return self::fail( $workspace, $run, 'prepare_lifecycle', $prepared );
					}
					if ( 'dependencies_prepared' !== ( $prepared['status'] ?? '' ) || '' === trim( (string) ( $prepared['runtime_lifecycle_checkpoint'] ?? '' ) ) ) {
						return self::fail( $workspace, $run, 'prepare_lifecycle', new WP_Error( 'static_site_importer_direct_artifact_lifecycle_preparation_invalid', 'Runtime dependency preparation did not return a resumable lifecycle checkpoint.' ) );
					}
					$response                              = Static_Site_Importer_Canonical_Import_Service::success(
						$prepared,
						array_merge(
							$args,
							array(
								'operation' => 'apply',
								'source'    => array(
									'type'      => $run['binding']['source_type'],
									'import_id' => $run['import_id'],
								),
							)
						)
					);
					$run['state']                          = 'running';
					$run['phase']                          = 'dependencies_prepared';
					$run['progress']['phase']              = 'dependencies_prepared';
					$run['progress']['updated_at']         = gmdate( 'c' );
					$run['work']['lifecycle_preparations'] = 1;
					$response                              = array_merge(
						$response,
						array(
							'import_id'           => $run['import_id'],
							'continuation'        => true,
							'continuation_reason' => 'dependencies_prepared',
							'artifact_run'        => self::evidence( $run ),
						)
					);
					$lifecycle_preparation_ref             = self::publish_checkpoint( $workspace, $run, 'lifecycle_preparation', 'lifecycle-preparation-response.json', array( 'response' => $response ) );
					if ( is_wp_error( $lifecycle_preparation_ref ) ) {
						return self::fail( $workspace, $run, 'lifecycle_preparation', $lifecycle_preparation_ref );
					}
					$run['refs']['lifecycle_preparation'] = $lifecycle_preparation_ref;
					$write                                = self::write_run( $workspace, $run );
					return is_wp_error( $write ) ? self::fail( $workspace, $run, 'lifecycle_preparation_checkpoint', $write ) : self::with_run_observations( $response, $run );
				}
				if ( empty( $run['refs']['materialization'] ) ) {
					$materialization_ref = self::existing_checkpoint_ref( $workspace, $run, 'materialization-result.json', 'materialization' );
					if ( is_wp_error( $materialization_ref ) ) {
						return $materialization_ref;
					}
					if ( ! empty( $materialization_ref ) ) {
						$run['refs']['materialization']  = $materialization_ref;
						$run['work']['materializations'] = 1;
					}
				}
				if ( empty( $run['refs']['materialization'] ) ) {
					$claim = self::claim_materialization( $workspace, $run );
					if ( is_wp_error( $claim ) ) {
						return self::fail( $workspace, $run, 'materialization_claim', $claim );
					}
					$run                                     = $claim;
					$args['import_run_id']                   = self::run_owner_id( $args, $run );
					$run['work']['materialization_attempts'] = (int) $run['work']['materialization_attempts'] + 1;
					$entered                                 = self::enter_phase( $workspace, $run, 'materialize' );
					if ( is_wp_error( $entered ) ) {
						return $entered;
					}
					$run     = $entered;
					$started = microtime( true );
					Static_Site_Importer_Materialize_Timings::start( 'materialize.source_handoff' );
					self::before_phase( 'materialize', $run );
					$materialized = Static_Site_Importer_Theme_Generator::import_website_artifact( $artifact, $args );
					if ( is_wp_error( $materialized ) ) {
						return self::fail( $workspace, $run, 'materialize', $materialized );
					}
					Static_Site_Importer_Materialize_Timings::enter( 'materialize.result_checkpoint' );
					$plan_path = $workspace->path( 'composed-result.json' );
					if ( is_wp_error( $plan_path ) ) {
						return self::fail( $workspace, $run, 'plan_evidence', $plan_path );
					}
					$plan_artifact = array(
						'path'          => $plan_path,
						'sha256'        => hash_file( 'sha256', $plan_path ),
						'bytes'         => filesize( $plan_path ),
						'json_pointer'  => '/payload/result/wordpress_site_plan',
						'plan_identity' => $materialized['materialization_receipt']['plan_identity'] ?? array(),
					);
					$materialized  = Static_Site_Importer_Canonical_Import_Service::bound_success_result( $materialized, array(), isset( $materialized['materialization_receipt']['plan'] ) ? $plan_artifact : array() );
					$ref           = self::publish_checkpoint( $workspace, $run, 'materialization', 'materialization-result.json', array( 'result' => $materialized ) );
					if ( is_wp_error( $ref ) ) {
						return self::fail( $workspace, $run, 'materialize', $ref );
					}
					self::record_peak_memory( $run, 'materialize', memory_get_peak_usage( true ) );
					$run['refs']['materialization']        = $ref;
					$run['work']['materializations']       = 1;
					$run['step_timings']['materialize']    = Static_Site_Importer_Materialize_Timings::stop();
					$run['timings']['materialize_seconds'] = microtime( true ) - $started;
					$write                                 = self::write_run( $workspace, $run );
					if ( is_wp_error( $write ) ) {
						return self::fail( $workspace, $run, 'materialization_checkpoint', $write );
					}
				}
				$materialization = self::read_checkpoint( $workspace, $run, $run['refs']['materialization'], 'materialization' );
				if ( is_wp_error( $materialization ) ) {
					return $materialization;
				}
				$response = Static_Site_Importer_Canonical_Import_Service::success(
					$materialization['result'],
					array_merge(
						$args,
						array(
							'operation' => 'apply',
							'source'    => array(
								'type'      => $run['binding']['source_type'],
								'import_id' => $run['import_id'],
							),
						)
					)
				);
			}

			$run['state']                  = 'completed';
			$run['phase']                  = 'completed';
			$run['progress']['phase']      = 'completed';
			$run['progress']['updated_at'] = gmdate( 'c' );
			$response                      = array_merge(
				$response,
				array(
					'import_id'           => $run['import_id'],
					'continuation'        => false,
					'continuation_reason' => '',
					'artifact_run'        => self::evidence( $run, $composed_state['terminal_work'] ?? array() ),
				)
			);
			$final_ref                     = self::publish_checkpoint( $workspace, $run, 'final', 'final-response.json', array( 'response' => $response ) );
			if ( is_wp_error( $final_ref ) ) {
				return self::fail( $workspace, $run, 'terminal_checkpoint', $final_ref );
			}
			$retain_composition = empty( $response['success'] ) || false === ( $response['fixture_diagnostics']['success'] ?? true ) || self::run_policy()['retain_replay'];
			$run['refs']        = $retain_composition ? array_merge( $run['refs'], array( 'final' => $final_ref ) ) : array( 'final' => $final_ref );
			$write              = self::write_run( $workspace, $run );
			if ( is_wp_error( $write ) ) {
				return self::fail( $workspace, $run, 'terminal_checkpoint', $write );
			}
			// A clean completed run replays only its terminal response. Failed
			// quality verdicts, and runs whose host requested retain_replay,
			// retain composition inputs for diagnostic replay.
			// A returned plan still references retained payloads by identity.
			$retained = self::terminal_retention( 'plan' === $run['binding']['operation'], $retain_composition );
			if ( isset( $response['result']['response_artifacts']['artifacts']['wordpress_site_plan']['json_pointer'] ) ) {
				$retained[] = 'composed-result.json';
			}
			$workspace->prune_except( $retained );
			return self::with_run_observations( $response, $run );
		} catch ( Throwable $error ) {
			return self::fail( $workspace, $run, (string) ( $run['progress']['phase'] ?? $run['phase'] ?? 'runtime' ), $error );
		}
	}

	private static function materialization_ambiguous(): WP_Error {
		return new WP_Error( 'static_site_importer_direct_artifact_materialization_ambiguous', 'Materialization was already claimed without a durable result; the import will not repeat WordPress mutation.' );
	}

	/** Atomically reserve the only materialization attempt before mutation. */
	private static function claim_materialization( Static_Site_Importer_Artifact_Run_Workspace $workspace, array $run ) {
		if ( ! $workspace->claim_directory( 'materialization-claim' ) ) {
			return self::materialization_ambiguous();
		}
		$run['work']['materialization_claims'] = 1;
		$run['phase']                          = 'materialization_claimed';
		$run['progress']['phase']              = 'materialization_claimed';
		$run['progress']['updated_at']         = gmdate( 'c' );
		$write                                 = self::write_run( $workspace, $run );
		return is_wp_error( $write ) ? $write : $run;
	}

	private static function with_lifecycle_transport( array $args, array $request_args ): array {
		foreach ( array( 'runtime_lifecycle_phase', 'runtime_lifecycle_request_id', 'runtime_lifecycle_invocation_id', 'runtime_lifecycle_checkpoint' ) as $key ) {
			$args[ $key ] = $request_args[ $key ] ?? '';
		}
		return $args;
	}

	/** @return array<string,mixed>|WP_Error */
	/** Represent unstarted work using the compiler's existing omitted-page receipt contract. */
	private static function deadline_receipt( array $plan, array $shared, ?array $stalled = null ): array {
		$omitted = array();
		foreach ( $plan['artifact']['files'] as $file ) {
			if ( 'html' === ( $file['kind'] ?? '' ) ) {
				$omitted[] = array(
					'source_path' => $file['path'],
					'reason_code' => null === $stalled ? 'deadline' : 'compile_worker_stalled',
					'message'     => null === $stalled ? 'Page skipped because the import did not have enough time to compile it and compose the site.' : sprintf(
						'Compile worker stalled: pages=%s; elapsed=%.3fs; peak_memory_bytes=%s; stderr: %s',
						implode( ', ', $stalled['page_ids'] ),
						$stalled['elapsed_seconds'],
						null === $stalled['peak_memory_bytes'] ? 'unavailable' : (string) $stalled['peak_memory_bytes'],
						$stalled['stderr']
					),
				);
			}
		}
		$plan['artifact']['files']       = array();
		$plan['receipt_schema']          = self::RECEIPT_SCHEMAS[0];
		$plan['compiled_documents']      = array();
		$plan['owned_document_paths']    = array();
		$plan['shared_reduction_digest'] = $shared['shared_reduction_digest'];
		$plan['terminal_reduction']      = array(
			'normalization'             => array(
				'diagnostics'    => array(),
				'rejected_count' => 0,
				'bytes'          => 0,
			),
			'source_documents'          => array(
				'documents'   => array(),
				'components'  => array(),
				'diagnostics' => array(),
			),
			'owned_transformable_paths' => array(),
			'component_facts'           => array(
				'components' => array(),
				'classes'    => array(),
			),
			'block_types'               => array(),
			'omitted_pages'             => $omitted,
		);
		// Match the public v3 receipt's digest input; never alter a compiled receipt.
		$input          = array_intersect_key( $plan, array_flip( array( 'shared_digest', 'page_id', 'artifact', 'layout_geometry_proof', 'receipt_schema', 'compiled_documents', 'owned_document_paths', 'shared_reduction_digest', 'terminal_reduction', 'compiler_options', 'output_schema' ) ) );
		$plan['digest'] = \Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\RuntimeDeclarations::hash( $input, 512 );
		return $plan;
	}

	/** Replay only composition with the currently installed compiler, never materialization. */
	public static function recompose( string $import_id, string $output = '' ) {
		if ( 1 !== preg_match( '/^[a-f0-9]{64}$/', $import_id ) ) {
			return new WP_Error( 'static_site_importer_recompose_import_id_invalid', 'Recompose requires a valid --import-id.' );
		}
		$workspace = self::workspace( $import_id, false );
		if ( is_wp_error( $workspace ) ) {
			return $workspace;
		}
		self::$checkpoint_read_cache = array();
		try {
			$run = self::read_run( $workspace, $import_id );
			if ( is_wp_error( $run ) ) {
				return $run;
			}
			$shared   = self::read_checkpoint( $workspace, $run, $run['refs']['shared'] ?? array(), 'shared' );
			$artifact = self::read_checkpoint( $workspace, $run, $run['refs']['artifact'] ?? array(), 'artifact' );
			if ( is_wp_error( $shared ) || is_wp_error( $artifact ) ) {
				return new WP_Error( 'static_site_importer_recompose_checkpoints_unavailable', 'Recompose requires retained shared-plan.json, artifact.json and their file shards. Successful or expired runs may have pruned them.' );
			}
			$receipts = self::complete_receipts( $workspace, $run, $shared['plan'] );
			if ( is_wp_error( $receipts ) ) {
				return new WP_Error( 'static_site_importer_recompose_checkpoints_unavailable', 'Recompose requires valid retained page-plans and one compiled receipt per frozen page. ' . $receipts->get_error_message() );
			}
			/** @var \Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\PayloadReader $reader */
			$reader = self::payload_reader( $workspace );
			foreach ( $artifact['artifact']['files'] as $file ) {
				$reference = $file['payload_reference'] ?? $file['payload']['reference'] ?? null;
				if ( is_array( $reference ) ) {
					/** @var array{schema: string, id: string, bytes: int, sha256: string} $reference */
					$reader->read( $reference );
				}
			}
			$compiler = self::compiler();
			if ( is_wp_error( $compiler ) ) {
				return $compiler;
			}
			$result  = $compiler->compose( $shared['plan'], array_values( $receipts ), $reader );
			$compact = $result->toCompactWordPressSitePlanView();
			if ( 'blocks-engine/wordpress-site-plan-view/v2' !== ( $compact['schema'] ?? '' ) ) {
				return new WP_Error( 'static_site_importer_recompose_result_invalid', 'The compiler did not return a compact WordPress site plan view.' );
			}
			$output = '' !== $output ? $output : $workspace->path( 'recomposed-result.json' );
			$json   = wp_json_encode( $compact, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- CLI writes an operator-selected local replay artifact.
			if ( false === $json || false === file_put_contents( $output, $json . "\n" ) ) {
				return new WP_Error( 'static_site_importer_recompose_output_failed', 'Could not write the recomposed result to ' . $output );
			}
			return self::composition_diagnostics_summary( $compact );
		} catch ( Throwable $error ) {
			return new WP_Error( 'static_site_importer_recompose_failed', 'Recompose failed: ' . $error->getMessage() );
		} finally {
			self::$checkpoint_read_cache = array();
		}
	}

	/** Counts are deterministic; content-loss rows retain the affected source path. */
	public static function composition_diagnostics_summary( array $compact ): array {
		$summary = array(
			'counts_by_code' => array(),
			'content_loss'   => array(),
		);
		foreach ( $compact['wordpress_site_plan']['diagnostics'] ?? array() as $diagnostic ) {
			$code                               = (string) ( $diagnostic['code'] ?? 'unknown' );
			$summary['counts_by_code'][ $code ] = ( $summary['counts_by_code'][ $code ] ?? 0 ) + 1;
			if ( str_contains( $code, 'content_lost' ) || str_contains( $code, 'content_loss' ) ) {
				$summary['content_loss'][] = array(
					'code'        => $code,
					'source_path' => (string) ( $diagnostic['source_path'] ?? '' ),
				);
			}
		}
		ksort( $summary['counts_by_code'] );
		return $summary;
	}

	private static function complete_receipts( Static_Site_Importer_Artifact_Run_Workspace $workspace, array $run, array $shared ) {
		$refs = $run['refs']['receipts'] ?? array();
		if ( array_keys( $refs ) !== $run['page_ids'] ) {
			$ordered = array();
			foreach ( $run['page_ids'] as $page_id ) {
				if ( ! isset( $refs[ $page_id ] ) && ! in_array( $page_id, $run['deadline_skipped_pages'] ?? array(), true ) ) {
					return new WP_Error( 'static_site_importer_direct_artifact_receipts_incomplete', 'Composition requires one receipt for every frozen page.' );
				}
				$ordered[ $page_id ] = $refs[ $page_id ] ?? null;
			}
			$refs = $ordered;
		}
		$receipts = array();
		foreach ( $run['page_ids'] as $page_id ) {
			$page = self::read_checkpoint( $workspace, $run, $run['refs']['pages'][ $page_id ] ?? array(), 'page_plan' );
			if ( ! is_wp_error( $page ) && in_array( $page_id, $run['deadline_skipped_pages'] ?? array(), true ) ) {
				$receipts[ $page_id ] = self::deadline_receipt( $page['plan'], $shared, $run['stalled_pages'][ $page_id ] ?? null );
				continue;
			}
			$row = self::read_checkpoint( $workspace, $run, $refs[ $page_id ], 'receipt' );
			if ( is_wp_error( $page ) || is_wp_error( $row ) ) {
				return is_wp_error( $page ) ? $page : $row;
			}
			$valid = self::validate_receipt( $row['receipt'], $page['plan'], $shared );
			if ( is_wp_error( $valid ) ) {
				return $valid;
			}
			$receipts[ $page_id ] = $row['receipt'];
		}
		return $receipts;
	}

	/** Drop page plans and receipts this runtime read; their checkpoints stay durable. */
	private static function release_page_checkpoints(): void {
		self::$checkpoint_read_cache = array_filter(
			self::$checkpoint_read_cache,
			static fn ( string $key ): bool => ! str_contains( $key, ':receipt:' ) && ! str_contains( $key, ':page_plan:' ),
			ARRAY_FILTER_USE_KEY
		);
	}

	private static function adopt_page_plans( Static_Site_Importer_Artifact_Run_Workspace $workspace, array $run, array $shared ) {
		$refs = is_array( $run['refs']['pages'] ?? null ) ? $run['refs']['pages'] : array();
		foreach ( $run['page_ids'] as $page_id ) {
			if ( isset( $refs[ $page_id ] ) ) {
				continue;
			}
			$ref = self::existing_checkpoint_ref( $workspace, $run, self::page_file( 'page-plans', $page_id ), 'page_plan' );
			if ( is_wp_error( $ref ) ) {
				return $ref;
			}
			if ( empty( $ref ) ) {
				continue;
			}
			$row = self::read_checkpoint( $workspace, $run, $ref, 'page_plan' );
			if ( is_wp_error( $row ) || ( $row['plan']['shared_digest'] ?? '' ) !== ( $shared['digest'] ?? '' ) || ( $row['plan']['page_id'] ?? '' ) !== $page_id ) {
				return is_wp_error( $row ) ? $row : new WP_Error( 'static_site_importer_direct_artifact_page_plan_mismatch', 'A retained page plan does not match the frozen shared plan.' );
			}
			$refs[ $page_id ] = $ref;
		}
		$ordered = array();
		foreach ( $run['page_ids'] as $page_id ) {
			if ( isset( $refs[ $page_id ] ) ) {
				$ordered[ $page_id ] = $refs[ $page_id ];
			}
		}
		return $ordered;
	}

	private static function adopt_receipts( Static_Site_Importer_Artifact_Run_Workspace $workspace, array $run, array $shared ) {
		$refs = is_array( $run['refs']['receipts'] ?? null ) ? $run['refs']['receipts'] : array();
		foreach ( $run['page_ids'] as $page_id ) {
			if ( isset( $refs[ $page_id ] ) ) {
				continue;
			}
			$ref = self::existing_checkpoint_ref( $workspace, $run, self::page_file( 'receipts', $page_id ), 'receipt' );
			if ( is_wp_error( $ref ) ) {
				return $ref;
			}
			if ( empty( $ref ) ) {
				continue;
			}
			$page = self::read_checkpoint( $workspace, $run, $run['refs']['pages'][ $page_id ] ?? array(), 'page_plan' );
			$row  = self::read_checkpoint( $workspace, $run, $ref, 'receipt' );
			if ( is_wp_error( $page ) || is_wp_error( $row ) ) {
				return is_wp_error( $page ) ? $page : $row;
			}
			$valid = self::validate_receipt( $row['receipt'], $page['plan'], $shared );
			if ( is_wp_error( $valid ) ) {
				return $valid;
			}
			$refs[ $page_id ] = $ref;
		}
		$ordered = array();
		foreach ( $run['page_ids'] as $page_id ) {
			if ( isset( $refs[ $page_id ] ) ) {
				$ordered[ $page_id ] = $refs[ $page_id ];
			}
		}
		return $ordered;
	}

	/**
	 * Order pending pages for fanout dispatch: the entrypoint stays first so a
	 * short budget still builds it, then the remaining pages largest payload
	 * first, so the longest compiles start early and short ones fill workers as
	 * they free up. Equal or unrecorded sizes keep their relative order.
	 *
	 * @param string[]          $pending    Pending page ids.
	 * @param array<string,int> $page_bytes Prepared page payload bytes by page id.
	 * @param string            $entry_id   Entrypoint page id.
	 * @return string[]
	 */
	private static function largest_pages_first( array $pending, array $page_bytes, string $entry_id ): array {
		$position = array_flip( $pending );
		$rest     = array_values( array_diff( $pending, array( $entry_id ) ) );
		usort(
			$rest,
			static fn ( string $a, string $b ): int => array( (int) ( $page_bytes[ $b ] ?? -1 ), $position[ $a ] ) <=> array( (int) ( $page_bytes[ $a ] ?? -1 ), $position[ $b ] )
		);
		return in_array( $entry_id, $pending, true ) ? array_merge( array( $entry_id ), $rest ) : $rest;
	}

	private static function validate_page_plan( $plan, array $shared, string $page_id ) {
		if ( ! is_array( $plan ) || 'blocks-engine/php-transformer/staged-page-plan/v1' !== ( $plan['schema'] ?? '' ) || ( $plan['page_id'] ?? '' ) !== $page_id || ( $shared['digest'] ?? '' ) !== ( $plan['shared_digest'] ?? '' ) || empty( $plan['digest'] ) ) {
			return new WP_Error( 'static_site_importer_direct_artifact_page_plan_invalid', 'A prepared page plan is not bound to the frozen shared plan.' );
		}
		return true;
	}

	private static function validate_receipt( $receipt, array $page_plan, array $shared ) {
		// Stylesheet instances are derived from each owned document by the compiler;
		// occurrence-file copies are no longer part of its terminal reduction.
		$receipt_schema     = $receipt['receipt_schema'] ?? '';
		$reduction          = is_array( $receipt['terminal_reduction'] ?? null ) ? $receipt['terminal_reduction'] : array();
		$required_reduction = array( 'normalization', 'source_documents', 'owned_transformable_paths', 'component_facts', 'block_types' );
		$reduction_complete = empty( array_diff( $required_reduction, array_keys( $reduction ) ) );
		if ( ! is_array( $receipt ) || ! in_array( $receipt_schema, self::RECEIPT_SCHEMAS, true ) || ( $page_plan['page_id'] ?? '' ) !== ( $receipt['page_id'] ?? '' ) || ( $shared['digest'] ?? '' ) !== ( $receipt['shared_digest'] ?? '' ) || ( $shared['shared_reduction_digest'] ?? '' ) !== ( $receipt['shared_reduction_digest'] ?? '' ) || ( $page_plan['compiler_options'] ?? null ) !== ( $receipt['compiler_options'] ?? null ) || ( $page_plan['output_schema'] ?? null ) !== ( $receipt['output_schema'] ?? null ) || ( $page_plan['digest'] ?? '' ) === ( $receipt['digest'] ?? '' ) || empty( $receipt['digest'] ) || ! is_array( $receipt['compiled_documents'] ?? null ) || ! is_array( $receipt['owned_document_paths'] ?? null ) || ! $reduction_complete ) {
			return new WP_Error( 'static_site_importer_direct_artifact_receipt_invalid', 'A compiled page receipt does not satisfy a published terminal receipt contract.' );
		}
		return true;
	}

	/** Persist the boundary before entering an uninterruptible owning call. */
	private static function enter_phase( Static_Site_Importer_Artifact_Run_Workspace $workspace, array $run, string $phase, array $page_ids = array() ) {
		$run['phase']                           = $phase;
		$run['progress']['phase']               = $phase;
		$run['progress']['attempted_page_ids']  = array_values( $page_ids );
		$run['progress']['phase_started_at']    = gmdate( 'c' );
		$run['progress']['phase_started_epoch'] = microtime( true );
		$run['progress']['updated_at']          = $run['progress']['phase_started_at'];
		$write                                  = self::write_run( $workspace, $run );
		return is_wp_error( $write ) ? $write : $run;
	}

	private static function publish_compile_progress( array $run ): void {
		$run['phase'] = 'compile_pages';
		self::publish_progress( $run, 'pages_remaining' );
	}

	/** Publish bounded coordinator progress through the ordinary continuation seam. */
	private static function publish_progress( array $run, string $reason ): void {
		if ( function_exists( 'do_action' ) ) {
			$event = self::continuation( $run, $reason );
			if ( 'compose' === $run['phase'] ) {
				$event['artifact_run']['progress'] += array_intersect_key( $run['progress'], array_flip( array( 'phase', 'stage', 'completed_units', 'total_units', 'updated_at' ) ) );
			}
			do_action( 'static_site_importer_direct_artifact_progress', $event );
		}
	}

	private static function continuation( array $run, string $reason ): array {
		$response = array(
			'success'               => true,
			'operation'             => $run['binding']['operation'],
			'import_id'             => $run['import_id'],
			'continuation'          => true,
			'continuation_reason'   => $reason,
			'import_report_summary' => array( 'status' => 'continuing' ),
			'artifact_run'          => self::evidence( $run ),
		);
		return self::with_run_observations( $response, $run );
	}

	/** Attach observations to the outward response, not the retained response checkpoint. */
	private static function with_run_observations( array $response, array $run ): array {
		$response['artifact_run'] += array_intersect_key( $run, self::RECEIPT_OBSERVATIONS );
		if ( isset( $run['step_timings']['compose_progress'] ) ) {
			$response['artifact_run']['step_timings']['compose_progress'] = $run['step_timings']['compose_progress'];
		}
		return $response;
	}

	private static function record_peak_memory( array &$run, string $phase, int $bytes ): void {
		$run['peak_memory_bytes'][ $phase ] = max( $run['peak_memory_bytes'][ $phase ] ?? 0, $bytes );
		$run['peak_memory_bytes']['max']    = max( $run['peak_memory_bytes']['max'] ?? 0, $bytes );
	}

	private static function evidence( array $run, array $terminal_work = array() ): array {
		$counts = array_values( is_array( $run['work']['page_compile_counts'] ?? null ) ? $run['work']['page_compile_counts'] : array() );
		sort( $counts, SORT_NUMERIC );
		$counts             = array_slice( $counts, 0, 50 );
		$receipt_identities = array();
		foreach ( is_array( $run['refs']['receipts'] ?? null ) ? $run['refs']['receipts'] : array() as $page_id => $ref ) {
			$receipt_identities[] = hash( 'sha256', $page_id . "\n" . (string) ( $ref['sha256'] ?? '' ) );
		}
		sort( $receipt_identities, SORT_STRING );
		$failures = array_map(
			static fn ( array $failure ): array => array(
				'phase'              => (string) ( $failure['phase'] ?? '' ),
				'exception_class'    => (string) ( $failure['exception_class'] ?? '' ),
				'artifact_identity'  => (string) ( $failure['artifact_identity'] ?? '' ),
				'attempted_page_ids' => array_map( static fn ( string $id ): string => hash( 'sha256', $id ), array_slice( is_array( $failure['attempted_page_ids'] ?? null ) ? $failure['attempted_page_ids'] : array(), 0, 20 ) ),
				'phase_started_at'   => (string) ( $failure['phase_started_at'] ?? '' ),
				'elapsed_seconds'    => (float) ( $failure['elapsed_seconds'] ?? 0 ),
				'error'              => self::scrub_failure( array( 'error' => $failure['error'] ?? array() ) )['error'],
				'diagnostics'        => Static_Site_Importer_Public_Error_Projection::project_public_diagnostics( array_slice( is_array( $failure['diagnostics'] ?? null ) ? $failure['diagnostics'] : array(), 0, Static_Site_Importer_Public_Error_Projection::FAILURE_EVIDENCE_MAX_DIAGNOSTICS ) ),
			),
			array_slice( is_array( $run['failures'] ?? null ) ? $run['failures'] : array(), -5 )
		);
		return array(
			'schema'               => self::EVIDENCE_SCHEMA,
			'state'                => (string) ( $run['state'] ?? '' ),
			'phase'                => (string) ( $run['phase'] ?? '' ),
			'artifact_identity'    => (string) ( $run['binding']['artifact_identity'] ?? '' ),
			'progress'             => array(
				'page_count'     => count( $run['page_ids'] ?? array() ),
				'prepared_count' => count( $run['refs']['pages'] ?? array() ),
				'receipt_count'  => count( $run['refs']['receipts'] ?? array() ),
				'remaining'      => max( 0, count( $run['page_ids'] ?? array() ) - count( $run['refs']['receipts'] ?? array() ) ),
			),
			'work'                 => array(
				'content_policy_applications'       => (int) ( $run['work']['content_policy_applications'] ?? 0 ),
				'client_script_policy_applications' => (int) ( $run['work']['client_script_policy_applications'] ?? 0 ),
				'payloads_retained'                 => (int) ( $run['work']['payloads_retained'] ?? 0 ),
				'shared_prepares'                   => (int) ( $run['work']['shared_prepares'] ?? 0 ),
				'page_prepare_passes'               => (int) ( $run['work']['page_prepare_passes'] ?? 0 ),
				'page_plans_prepared'               => (int) ( $run['work']['page_plans_prepared'] ?? 0 ),
				'compile_batches'                   => (int) ( $run['work']['compile_batches'] ?? 0 ),
				'compile_policy'                    => $run['work']['compile_policy'] ?? null,
				'pages_compiled'                    => (int) ( $run['work']['pages_compiled'] ?? 0 ),
				'page_compile_counts'               => $counts,
				'compositions'                      => (int) ( $run['work']['compositions'] ?? 0 ),
				'materialization_claims'            => (int) ( $run['work']['materialization_claims'] ?? 0 ),
				'materialization_attempts'          => (int) ( $run['work']['materialization_attempts'] ?? 0 ),
				'materializations'                  => (int) ( $run['work']['materializations'] ?? 0 ),
				'lifecycle_preparation_claims'      => (int) ( $run['work']['lifecycle_preparation_claims'] ?? 0 ),
				'lifecycle_preparation_attempts'    => (int) ( $run['work']['lifecycle_preparation_attempts'] ?? 0 ),
				'lifecycle_preparations'            => (int) ( $run['work']['lifecycle_preparations'] ?? 0 ),
			),
			'phase_timings'        => array_map(
				'floatval',
				array_intersect_key(
					is_array( $run['timings'] ?? null ) ? $run['timings'] : array(),
					array_flip( array( 'freeze_seconds', 'prepare_shared_seconds', 'prepare_pages_seconds', 'compile_pages_seconds', 'compose_seconds', 'materialize_seconds' ) )
				)
			),
			'receipt_identities'   => array_slice( $receipt_identities, 0, 50 ),
			'terminal_result_work' => array_intersect_key( $terminal_work, array_flip( array( 'html_document_transform_count', 'normalization_count', 'analysis_count', 'terminal_reduction_count' ) ) ),
			'failures'             => $failures,
		);
	}

	/** Project a failed Blocks Engine composition into a phase failure carrying its error diagnostics. */
	private static function composed_failure( object $result ): WP_Error {
		$diagnostics = array();
		if ( is_callable( array( $result, 'toWordPressSitePlanView' ) ) ) {
			try {
				$view        = $result->toWordPressSitePlanView();
				$diagnostics = is_array( $view['diagnostics'] ?? null ) ? $view['diagnostics'] : array();
			} catch ( Throwable $error ) {
				$diagnostics = array();
			}
		}
		$source_reports = get_object_vars( $result )['sourceReports'] ?? null;
		if ( empty( $diagnostics ) && is_array( $source_reports['wordpress_site_plan_diagnostics'] ?? null ) ) {
			$diagnostics = $source_reports['wordpress_site_plan_diagnostics'];
		}
		if ( empty( $diagnostics ) && is_array( $result->diagnostics ?? null ) ) {
			$diagnostics = $result->diagnostics;
		}
		$errors = array_values( array_filter( $diagnostics, static fn ( $diagnostic ): bool => is_array( $diagnostic ) && 'error' === ( $diagnostic['severity'] ?? null ) ) );
		return new WP_Error(
			'static_site_importer_direct_artifact_phase_failed',
			'Blocks Engine failed to compose the WordPress site plan.',
			array( 'diagnostics' => empty( $errors ) ? $diagnostics : $errors )
		);
	}

	/** Remove only earlier failed runs with this identity, using workspaces confined to the owned root. */
	private static function purge_prior_failed_runs( string $identity, string $current_import_id ): void {
		$root    = self::root();
		$entries = is_dir( $root ) ? scandir( $root ) : false;
		foreach ( is_array( $entries ) ? $entries : array() as $entry ) {
			if ( ! preg_match( '/^\\.ssi-artifact-run-direct-([a-f0-9]{64})$/D', $entry, $match ) || $match[1] === $current_import_id ) {
				continue;
			}
			$workspace = self::workspace( $match[1], false );
			if ( is_wp_error( $workspace ) ) {
				continue;
			}
			$run = self::read_run( $workspace, $match[1] );
			if ( ! is_wp_error( $run ) && 'failed' === ( $run['state'] ?? '' ) && hash_equals( $identity, (string) ( $run['binding']['artifact_identity'] ?? '' ) ) ) {
				$workspace->purge();
			}
		}
	}

	/** Shared terminal evidence set; resumable materialization failures retain their required workspace data. */
	private static function terminal_retention( bool $retain_payloads, bool $retain_composition = false ): array {
		$keep = array( 'workspace.json', 'run.json', 'final-response.json', 'execution.lock', 'materialization-claim', 'failed-plan' );
		// Failed composition or later, or a requested retain_replay, keeps the complete replay boundary; success prunes as before.
		if ( $retain_composition ) {
			$keep = array_merge( $keep, array( 'artifact.json', 'artifact-files', 'shared-plan.json', 'shared-files', 'page-plans', 'receipts' ) );
		}
		if ( $retain_payloads || $retain_composition ) {
			$keep[] = 'payloads';
		}
		return $keep;
	}

	/** Keep the throw site and first three owned call sites, without arguments or host paths. */
	private static function exception_locations( Throwable $error, bool $filenames_only = false ): array {
		$root      = str_replace( '\\', '/', dirname( __DIR__ ) ) . '/';
		$locations = array();
		// For PHP exceptions such as JsonException, the throw site is the PHP call site.
		$sites = array_merge( array(
			array(
				'file' => $error->getFile(),
				'line' => $error->getLine(),
			),
		), $error->getTrace() );
		foreach ( $sites as $index => $site ) {
			$file  = str_replace( '\\', '/', (string) ( $site['file'] ?? '' ) );
			$owned = str_starts_with( $file, $root );
			if ( empty( $site['line'] ) || ( ! $owned && ( 0 !== $index || ! $filenames_only ) ) ) {
				continue;
			}
			$path = $owned ? substr( $file, strlen( $root ) ) : $file;
			if ( 0 !== $index && ! preg_match( '#^(?:includes|lib|vendor)/#', $path ) ) {
				continue;
			}
			$locations[] = array(
				'path' => $filenames_only ? basename( $path ) : $path,
				'line' => (int) $site['line'],
			);
			if ( 4 <= count( $locations ) ) {
				break;
			}
		}
		return $locations;
	}

	private static function fail( Static_Site_Importer_Artifact_Run_Workspace $workspace, array $run, string $phase, Throwable|WP_Error $error, array $page_ids = array(), string $source_path = '' ) {
		if ( is_wp_error( $error ) ) {
			$code    = (string) $error->get_error_code();
			$message = $error->get_error_message();
			$data    = $error->get_error_data();
		} else {
			$code    = 'static_site_importer_direct_artifact_phase_failed';
			$message = $error->getMessage();
			$data    = null;
		}
		$diagnostics = is_array( $data ) && is_array( $data['diagnostics'] ?? null ) ? Static_Site_Importer_Public_Error_Projection::project_public_diagnostics( $data['diagnostics'] ) : array();
		if ( empty( $diagnostics ) ) {
			// Keep the underlying cause (redacted and bounded) instead of only the stable machine code.
			// An error that states its subject and findings without a diagnostics list keeps them here.
			$evidence    = is_array( $data ) ? array_intersect_key( $data, array_flip( array( 'declaration_id', 'entity_collection', 'entity_type', 'provider', 'source_path', 'errors', 'error_count', 'threshold_failures', 'threshold_failure_count' ) ) ) : array();
			$diagnostics = Static_Site_Importer_Public_Error_Projection::project_public_diagnostics(
				array(
					array_merge(
						array(
							'type'                => 'validation_error',
							'kind'                => 'validation_error',
							'severity'            => 'error',
							'code'                => $code,
							'reason_code'         => $code,
							'phase'               => $phase,
							'exception_class'     => $error instanceof Throwable ? get_class( $error ) : '',
							'exception_locations' => $error instanceof Throwable ? self::exception_locations( $error, 'compile_pages' === $phase ) : array(),
							'source_path'         => $source_path,
							'message'             => $message,
						),
						$evidence
					),
				)
			);
		}

		$message = Static_Site_Importer_Public_Error_Projection::project_public_error_message( $code, $diagnostics );

		$data = is_array( $data ) ? Static_Site_Importer_Public_Error_Projection::project_public_error_data( $data ) : $data;

		$failure = array(
			'phase'              => $phase,
			'exception_class'    => get_class( $error ),
			'artifact_identity'  => (string) ( $run['binding']['artifact_identity'] ?? '' ),
			'attempted_page_ids' => ! empty( $page_ids ) ? array_values( $page_ids ) : array_values( is_array( $run['progress']['attempted_page_ids'] ?? null ) ? $run['progress']['attempted_page_ids'] : array() ),
			'phase_started_at'   => (string) ( $run['progress']['phase_started_at'] ?? '' ),
			'elapsed_seconds'    => max( 0.0, microtime( true ) - (float) ( $run['progress']['phase_started_epoch'] ?? microtime( true ) ) ),
			'error'              => array(
				'code'    => $code,
				'message' => $message,
				'data'    => self::scrub_error( $data ),
			),
			'diagnostics'        => array_slice( $diagnostics, 0, Static_Site_Importer_Public_Error_Projection::FAILURE_EVIDENCE_MAX_DIAGNOSTICS ),
			'at'                 => gmdate( 'c' ),
		);
		// A failed materialization keeps the steps it reached.
		$materialize_steps = Static_Site_Importer_Materialize_Timings::stop();
		if ( ! empty( $materialize_steps ) ) {
			$run['step_timings']['materialize'] = $materialize_steps;
		}
		if ( in_array( $phase, self::PEAK_MEMORY_PHASES, true ) ) {
			self::record_peak_memory( $run, $phase, memory_get_peak_usage( true ) );
		}
		$run['failures'][]             = $failure;
		$run['failures']               = array_slice( $run['failures'], -20 );
		$run['state']                  = 'failed';
		$run['progress']['phase']      = $phase;
		$run['progress']['updated_at'] = gmdate( 'c' );
		$write                         = self::write_run( $workspace, $run );
		// Other failure phases are resumable; materialization failures are terminal (see resumable receipt below).
		if ( in_array( $phase, array( 'materialize', 'materialization_claim' ), true ) ) {
			$workspace->prune_except( self::terminal_retention( false, true ) );
		}
		$error_data = array(
			'import_id'    => (string) ( $run['import_id'] ?? '' ),
			'artifact_run' => self::evidence( $run ),
			'failure'      => self::scrub_failure( $failure ),
			'resumable'    => ! in_array( $phase, array( 'materialize', 'materialization_claim' ), true ),
		);
		// Only the bounded public projection may leave this failure boundary.
		if ( is_array( $data ) ) {
			foreach ( array( 'import_report_summary', 'import_validation_result', 'diagnostics' ) as $key ) {
				if ( array_key_exists( $key, $data ) ) {
					$error_data[ $key ] = $data[ $key ];
				}
			}
		}
		if ( empty( $error_data['diagnostics'] ) ) {
			$error_data['diagnostics'] = $diagnostics;
		}
		if ( is_wp_error( $write ) ) {
			$error_data['checkpoint_error'] = array(
				'code'    => $write->get_error_code(),
				'message' => $write->get_error_message(),
			);
		}
		// ssi-error-class: propagated
		return new WP_Error( $code, $message, $error_data );
	}

	private static function cpu_clock_us(): ?int {
		$usage = function_exists( 'getrusage' ) ? getrusage() : false;
		if ( ! isset( $usage['ru_utime.tv_sec'], $usage['ru_utime.tv_usec'], $usage['ru_stime.tv_sec'], $usage['ru_stime.tv_usec'] ) ) {
			return null;
		}
		return ( $usage['ru_utime.tv_sec'] + $usage['ru_stime.tv_sec'] ) * 1000000 + $usage['ru_utime.tv_usec'] + $usage['ru_stime.tv_usec'];
	}

	private static function cpu_elapsed_ms( ?int $start, ?int $end ): ?float {
		return null !== $start && null !== $end && $end >= $start ? ( $end - $start ) / 1000 : null;
	}

	private static function publish_checkpoint( Static_Site_Importer_Artifact_Run_Workspace $workspace, array $run, string $kind, string $relative, array $payload, ?float $page_cpu_ms = null ) {
		$allowed = function_exists( 'apply_filters' ) ? apply_filters( 'static_site_importer_direct_artifact_checkpoint_publish', true, $kind, $relative, self::evidence( $run ) ) : true;
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}
		if ( true !== $allowed ) {
			return new WP_Error( 'static_site_importer_direct_artifact_checkpoint_rejected', 'The direct artifact checkpoint publication was rejected.' );
		}
		$observations = array();
		if ( 'receipt' === $kind ) {
			// The engine already measures each page, even when a compiler call batches pages.
			$observations = array(
				'step_timings'        => $payload['receipt']['work']['step_timings'] ?? array(),
				'page_compile_ms'     => $payload['receipt']['work']['compile_duration_ms'] ?? null,
				'page_compile_cpu_ms' => $page_cpu_ms,
			);
			unset( $payload['receipt']['work']['step_timings'], $payload['receipt']['work']['compile_duration_ms'] );
		}
		$payload_hash = self::hash( $payload );
		if ( 'receipt' === $kind ) {
			// Shard observations travel beside the receipt, not in its identity. Replace
			// any orphaned sidecar left by an attempt that never published the receipt.
			$observations['peak_memory_bytes'] = memory_get_peak_usage( true );
			$write                             = $workspace->publish_json( $relative . '.timings', $observations );
			if ( is_wp_error( $write ) ) {
				return $write;
			}
		}
		$shards = array();
		if ( in_array( $kind, array( 'artifact', 'shared' ), true ) ) {
			$sharded = self::publish_file_shards( $workspace, $payload, $kind );
			if ( is_wp_error( $sharded ) ) {
				return $sharded;
			}
			$payload = $sharded['payload'];
			$shards  = $sharded['shards'];
		}
		$record = array(
			'schema'            => self::CHECKPOINT_SCHEMA,
			'kind'              => $kind,
			'import_id'         => $run['import_id'],
			'artifact_identity' => $run['binding']['artifact_identity'],
			'payload_sha256'    => $payload_hash,
			'payload'           => $payload,
			'shards'            => $shards,
		);
		$write  = $workspace->publish_json_once( $relative, $record );
		if ( is_wp_error( $write ) ) {
			return $write;
		}
		$raw_hash = is_string( $write ) ? hash_file( 'sha256', $write ) : false;
		if ( ! is_string( $raw_hash ) ) {
			return new WP_Error( 'static_site_importer_direct_artifact_checkpoint_missing', 'The published direct artifact checkpoint could not be verified.' );
		}
		return array(
			'file'    => $relative,
			'sha256'  => $raw_hash,
			'payload' => $payload_hash,
		);
	}

	private static function read_checkpoint( Static_Site_Importer_Artifact_Run_Workspace $workspace, array $run, array $ref, string $kind ) {
		$cache_key = spl_object_id( $workspace ) . ':' . $kind . ':' . (string) ( $ref['sha256'] ?? '' );
		if ( array_key_exists( $cache_key, self::$checkpoint_read_cache ) ) {
			return self::$checkpoint_read_cache[ $cache_key ];
		}
		$relative = is_string( $ref['file'] ?? null ) ? $ref['file'] : '';
		$raw      = '' !== $relative ? $workspace->read_raw( $relative ) : null;
		$record   = is_string( $raw ) ? json_decode( $raw, true ) : null;
		$raw_hash = is_string( $raw ) ? hash( 'sha256', $raw ) : '';
		unset( $raw );
		if ( is_array( $record ) && in_array( $kind, array( 'artifact', 'shared' ), true ) ) {
			$record = self::hydrate_file_shards( $workspace, $record, $kind );
			if ( is_wp_error( $record ) ) {
				return $record;
			}
		}
		if ( ! is_array( $record ) || ! hash_equals( (string) ( $ref['sha256'] ?? '' ), $raw_hash ) || self::CHECKPOINT_SCHEMA !== ( $record['schema'] ?? '' ) || ( $record['kind'] ?? '' ) !== $kind || ( $record['import_id'] ?? '' ) !== $run['import_id'] || ( $run['binding']['artifact_identity'] ?? '' ) !== ( $record['artifact_identity'] ?? '' ) || ! is_array( $record['payload'] ?? null ) || ! hash_equals( (string) ( $record['payload_sha256'] ?? '' ), self::hash( $record['payload'] ) ) || ! hash_equals( (string) ( $ref['payload'] ?? '' ), (string) $record['payload_sha256'] ) || ! self::checkpoint_contract_valid( $record['payload'], $kind, $run ) ) {
			return new WP_Error( 'static_site_importer_direct_artifact_checkpoint_invalid', 'A retained direct artifact checkpoint failed its identity, hash, or contract validation.' );
		}
		self::$checkpoint_read_cache[ $cache_key ] = $record['payload'];
		if ( function_exists( 'do_action' ) ) {
			do_action( 'static_site_importer_direct_artifact_checkpoint_read', $kind, self::evidence( $run ) );
		}
		return self::$checkpoint_read_cache[ $cache_key ];
	}

	private static function existing_checkpoint_ref( Static_Site_Importer_Artifact_Run_Workspace $workspace, array $run, string $relative, string $kind ) {
		$raw    = $workspace->read_raw( $relative );
		$record = is_string( $raw ) ? json_decode( $raw, true ) : null;
		if ( ! is_string( $raw ) ) {
			return array();
		}
		if ( is_array( $record ) && in_array( $kind, array( 'artifact', 'shared' ), true ) ) {
			$record = self::hydrate_file_shards( $workspace, $record, $kind );
			if ( is_wp_error( $record ) ) {
				return $record;
			}
		}
		if ( ! is_array( $record ) || self::CHECKPOINT_SCHEMA !== ( $record['schema'] ?? '' ) || ( $record['kind'] ?? '' ) !== $kind || ( $record['import_id'] ?? '' ) !== $run['import_id'] || ( $run['binding']['artifact_identity'] ?? '' ) !== ( $record['artifact_identity'] ?? '' ) || ! is_array( $record['payload'] ?? null ) || ! hash_equals( (string) ( $record['payload_sha256'] ?? '' ), self::hash( $record['payload'] ) ) || ! self::checkpoint_contract_valid( $record['payload'], $kind, $run ) ) {
			return new WP_Error( 'static_site_importer_direct_artifact_checkpoint_invalid', 'An unpublished retained checkpoint failed validation.' );
		}
		return array(
			'file'    => $relative,
			'sha256'  => hash( 'sha256', $raw ),
			'payload' => $record['payload_sha256'],
		);
	}

	private static function publish_file_shards( Static_Site_Importer_Artifact_Run_Workspace $workspace, array $payload, string $kind ) {
		$files  = 'artifact' === $kind ? ( $payload['artifact']['files'] ?? null ) : ( $payload['plan']['artifact']['files'] ?? null );
		$files  = is_array( $files ) ? $files : array();
		$shards = array();
		foreach ( array_values( $files ) as $index => $file ) {
			$relative = $kind . '-files/' . sprintf( '%05d.json', $index );
			$write    = $workspace->publish_json_once( $relative, array( 'file' => $file ) );
			$sha256   = is_string( $write ) ? hash_file( 'sha256', $write ) : false;
			if ( is_wp_error( $write ) ) {
				return $write;
			}
			if ( ! is_string( $sha256 ) ) {
				return new WP_Error( 'static_site_importer_direct_artifact_shard_missing', 'A published direct artifact file shard could not be verified.' );
			}
			$shards[] = array(
				'file'   => $relative,
				'sha256' => $sha256,
			);
		}
		if ( 'artifact' === $kind ) {
			$payload['artifact']['files'] = array();
		} else {
			$payload['plan']['artifact']['files'] = array();
		}
		return array(
			'payload' => $payload,
			'shards'  => $shards,
		);
	}

	private static function hydrate_file_shards( Static_Site_Importer_Artifact_Run_Workspace $workspace, array $record, string $kind ) {
		$stored_files = 'artifact' === $kind ? ( $record['payload']['artifact']['files'] ?? null ) : ( $record['payload']['plan']['artifact']['files'] ?? null );
		if ( ! is_array( $stored_files ) || ! empty( $stored_files ) || ! is_array( $record['shards'] ?? null ) ) {
			return new WP_Error( 'static_site_importer_direct_artifact_shards_invalid', 'The retained direct artifact file shard manifest is invalid.' );
		}
		// Shared preparation carries capture reports such as box-tree sidecars over
		// unchanged, so the artifact and shared plan checkpoints often hold the same
		// text. Reuse the string a checkpoint this runtime already read holds
		// instead of keeping a second copy of it.
		$held  = self::held_file_text( $workspace );
		$files = array();
		foreach ( $record['shards'] as $shard ) {
			$relative = is_array( $shard ) && is_string( $shard['file'] ?? null ) ? $shard['file'] : '';
			$raw      = '' !== $relative ? $workspace->read_raw( $relative ) : null;
			$sha256   = is_string( $raw ) ? hash( 'sha256', $raw ) : '';
			$decoded  = is_string( $raw ) ? json_decode( $raw, true ) : null;
			unset( $raw );
			if ( ! is_array( $decoded ) || ! array_key_exists( 'file', $decoded ) || ! hash_equals( (string) ( $shard['sha256'] ?? '' ), $sha256 ) ) {
				return new WP_Error( 'static_site_importer_direct_artifact_shard_invalid', 'A retained direct artifact file shard failed validation.' );
			}
			$file = $decoded['file'];
			if ( is_array( $file ) && is_string( $file['path'] ?? null ) && is_string( $file['content'] ?? null ) && ( $held[ $file['path'] ] ?? null ) === $file['content'] ) {
				$file['content'] = $held[ $file['path'] ];
			}
			$files[] = $file;
		}
		if ( 'artifact' === $kind ) {
			$record['payload']['artifact']['files'] = $files;
		} else {
			$record['payload']['plan']['artifact']['files'] = $files;
		}
		return $record;
	}

	/** File text, by path, of the artifact and shared plan checkpoints this runtime holds. */
	private static function held_file_text( Static_Site_Importer_Artifact_Run_Workspace $workspace ): array {
		$held = array();
		foreach ( self::$checkpoint_read_cache as $key => $payload ) {
			$parts = explode( ':', (string) $key, 3 );
			if ( (string) spl_object_id( $workspace ) !== $parts[0] || ! in_array( $parts[1] ?? '', array( 'artifact', 'shared' ), true ) ) {
				continue;
			}
			$files = 'artifact' === $parts[1] ? ( $payload['artifact']['files'] ?? null ) : ( $payload['plan']['artifact']['files'] ?? null );
			foreach ( is_array( $files ) ? $files : array() as $file ) {
				if ( is_array( $file ) && is_string( $file['path'] ?? null ) && is_string( $file['content'] ?? null ) && '' !== $file['content'] ) {
					$held[ $file['path'] ] = $file['content'];
				}
			}
		}
		return $held;
	}

	private static function write_run( Static_Site_Importer_Artifact_Run_Workspace $workspace, array &$run ) {
		if ( empty( $run['refs']['composed'] ) && ! empty( $run['refs']['receipts'] ) ) {
			// Rebuild from adopted pages, never from the previous invocation's totals.
			$steps = array();
			unset( $run['page_compile_cpu_ms'] );
			foreach ( $run['page_ids'] as $page_id ) {
				if ( ! isset( $run['refs']['receipts'][ $page_id ] ) ) {
					continue;
				}
				$raw          = $workspace->read_raw( self::page_file( 'receipts', $page_id ) . '.timings' );
				$observations = ( is_string( $raw ) ? json_decode( $raw, true ) : null ) ?? array();
				if ( isset( $observations['page_compile_ms'] ) ) {
					$run['page_compile_ms'][ $page_id ] = $observations['page_compile_ms'];
				}
				if ( isset( $observations['page_compile_cpu_ms'] ) ) {
					$run['page_compile_cpu_ms'][ $page_id ] = $observations['page_compile_cpu_ms'];
				}
				if ( isset( $observations['peak_memory_bytes'] ) ) {
					self::record_peak_memory( $run, 'compile_pages', (int) $observations['peak_memory_bytes'] );
				}
				foreach ( $observations['step_timings'] ?? $observations as $timing ) {
					$name = $timing['step'];
					if ( ! isset( $steps[ $name ] ) ) {
						$steps[ $name ] = array(
							'step'  => $name,
							'ms'    => 0,
							'calls' => 0,
						);
					}
					$steps[ $name ]['ms']    += $timing['ms'];
					$steps[ $name ]['calls'] += $timing['calls'];
				}
			}
			$run['step_timings']['compile'] = array_values( $steps );
		}
		$allowed = function_exists( 'apply_filters' ) ? apply_filters( 'static_site_importer_direct_artifact_checkpoint_publish', true, 'run', 'run.json', self::evidence( $run ) ) : true;
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}
		if ( true !== $allowed ) {
			return new WP_Error( 'static_site_importer_direct_artifact_checkpoint_rejected', 'The direct artifact run checkpoint publication was rejected.' );
		}
		// Observations are deliberately outside the run checksum too.
		$payload                    = $run;
		$payload['page_compile_ms'] = (object) ( $run['page_compile_ms'] ?? array() );
		return $workspace->publish_json(
			'run.json',
			array(
				'schema'         => self::RUN_SCHEMA,
				'payload_sha256' => self::hash( array_diff_key( $run, self::RUN_OBSERVATIONS ) ),
				'payload'        => $payload,
			)
		);
	}

	private static function read_run( Static_Site_Importer_Artifact_Run_Workspace $workspace, string $import_id ) {
		$raw    = $workspace->read_raw( 'run.json' );
		$record = is_string( $raw ) ? json_decode( $raw, true ) : null;
		if ( ! is_array( $record ) || self::RUN_SCHEMA !== ( $record['schema'] ?? '' ) || ! is_array( $record['payload'] ?? null ) || ! hash_equals( (string) ( $record['payload_sha256'] ?? '' ), self::hash( array_diff_key( $record['payload'], self::RUN_OBSERVATIONS ) ) ) || ( $record['payload']['import_id'] ?? '' ) !== $import_id || ! is_array( $record['payload']['binding'] ?? null ) ) {
			return new WP_Error( 'static_site_importer_direct_artifact_run_not_found', 'The direct artifact run was not found or failed validation.' );
		}
		return $record['payload'];
	}

	private static function workspace( string $import_id, bool $create ) {
		$root = self::root();
		if ( ! wp_mkdir_p( $root ) ) {
			return new WP_Error( 'static_site_importer_direct_artifact_workspace_unavailable', 'The direct artifact run workspace is unavailable.' );
		}
		$directory = trailingslashit( $root ) . '.ssi-artifact-run-direct-' . $import_id;
		if ( ! $create && ! is_dir( $directory ) ) {
			return new WP_Error( 'static_site_importer_direct_artifact_run_not_found', 'The direct artifact run was not found.' );
		}
		try {
			return new Static_Site_Importer_Artifact_Run_Workspace(
				$root,
				'direct-' . $import_id,
				array(
					'on_success' => 'retain',
					'on_failure' => 'retain',
					'expires_at' => gmdate( 'c', time() + self::TTL ),
				)
			);
		} catch ( RuntimeException $error ) {
			return new WP_Error( 'static_site_importer_direct_artifact_workspace_unavailable', $error->getMessage() );
		}
	}

	/** Reserve the retained run's private location for a possible gate-failure report. */
	private static function failed_plan_report_destination( Static_Site_Importer_Artifact_Run_Workspace $workspace ) {
		if ( ! $workspace->claim_directory( 'failed-plan' ) && ! is_dir( $workspace->directory() . '/failed-plan' ) ) {
			return new WP_Error( 'static_site_importer_direct_artifact_failed_plan_workspace_unavailable', 'The failed-plan artifact workspace is unavailable.' );
		}
		return $workspace->path( 'failed-plan/import-report.json' );
	}

	/** Register expiry cleanup without exposing retained workspace paths. */
	public static function register_cleanup(): void {
		if ( function_exists( 'add_action' ) ) {
			add_action( self::CLEANUP_HOOK, array( self::class, 'purge_expired' ) );
		}
		if ( function_exists( 'wp_next_scheduled' ) && function_exists( 'wp_schedule_event' ) && ! wp_next_scheduled( self::CLEANUP_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CLEANUP_HOOK );
		}
	}

	public static function unschedule_cleanup(): void {
		if ( function_exists( 'wp_clear_scheduled_hook' ) ) {
			wp_clear_scheduled_hook( self::CLEANUP_HOOK );
		}
	}

	public static function purge_expired(): void {
		$root = self::root();
		if ( wp_mkdir_p( $root ) ) {
			Static_Site_Importer_Artifact_Run_Workspace::purge_expired_in( $root );
		}
	}

	/** Resolve the importer-owned root that holds retained direct artifact runs. */
	public static function root(): string {
		$root = Static_Site_Importer_Run_Storage::path( 'direct-artifact-imports' );
		return function_exists( 'apply_filters' ) ? (string) apply_filters( 'static_site_importer_direct_artifact_root', $root ) : $root;
	}

	private static function compiler() {
		$class = 'Automattic\\BlocksEngine\\PhpTransformer\\ArtifactCompiler\\ArtifactCompiler';
		if ( ! class_exists( $class ) ) {
			return new WP_Error( 'static_site_importer_missing_transformer', 'Blocks Engine php-transformer is required for direct artifact imports.' );
		}
		$compiler = new $class();
		return function_exists( 'apply_filters' ) ? apply_filters( 'static_site_importer_direct_artifact_compiler', $compiler ) : $compiler;
	}

	/** Retain every reference-backed artifact payload before the source archive can disappear. */
	private static function retain_payloads( array $artifact, ?object $reader, Static_Site_Importer_Artifact_Run_Workspace $workspace, array $verified_text = array() ) {
		$references = array();
		foreach ( is_array( $artifact['files'] ?? null ) ? $artifact['files'] : array() as $file ) {
			if ( ! is_array( $file ) ) {
				continue;
			}
			$reference = $file['payload_reference'] ?? ( is_array( $file['payload']['reference'] ?? null ) ? $file['payload']['reference'] : null );
			if ( null === $reference ) {
				continue;
			}
			if ( ! is_array( $reference ) || 'blocks-engine/payload-reference/v1' !== ( $reference['schema'] ?? null ) || ! is_string( $reference['id'] ?? null ) || '' === $reference['id'] || ! is_string( $reference['sha256'] ?? null ) || 1 !== preg_match( '/^[a-f0-9]{64}$/', $reference['sha256'] ) || ! is_int( $reference['bytes'] ?? null ) || 0 > $reference['bytes'] ) {
				return new WP_Error( 'static_site_importer_direct_artifact_payload_reference_invalid', 'A direct artifact payload reference is invalid.' );
			}
			$id       = $reference['id'];
			$contract = array(
				'sha256' => $reference['sha256'],
				'bytes'  => $reference['bytes'],
			);
			if ( isset( $references[ $id ] ) && $references[ $id ] !== $contract ) {
				return new WP_Error( 'static_site_importer_direct_artifact_payload_reference_conflict', 'A direct artifact reuses one payload reference for different bytes.' );
			}
			$references[ $id ] = $contract;
		}
		if ( empty( $references ) ) {
			return 0;
		}
		if ( ! is_object( $reader ) || ! is_callable( array( $reader, 'read' ) ) ) {
			return new WP_Error( 'static_site_importer_direct_artifact_payload_reader_missing', 'Reference-backed direct artifacts require a payload reader.' );
		}
		foreach ( $references as $id => $contract ) {
			// Admitted references were verified, scanned, and frozen together. Do not
			// reread the source or hydrate the artifact just to retain them again.
			if ( ( $verified_text[ $id ] ?? null ) === $contract ) {
				continue;
			}
			$reference = array(
				'schema' => 'blocks-engine/payload-reference/v1',
				'id'     => $id,
				'sha256' => $contract['sha256'],
				'bytes'  => $contract['bytes'],
			);
			try {
				$bytes = $reader->read( $reference );
			} catch ( Throwable $error ) {
				return new WP_Error( 'static_site_importer_direct_artifact_payload_unavailable', 'A referenced direct artifact payload is unavailable.' );
			}
			if ( ! is_string( $bytes ) || strlen( $bytes ) !== $contract['bytes'] || ! hash_equals( $contract['sha256'], hash( 'sha256', $bytes ) ) ) {
				return new WP_Error( 'static_site_importer_direct_artifact_payload_mismatch', 'A referenced direct artifact payload does not match its declared digest and byte count.' );
			}
			$published = $workspace->publish_raw_once( self::payload_file( $id ), $bytes );
			if ( is_wp_error( $published ) ) {
				return $published;
			}
		}
		return count( $references );
	}

	/**
	 * Chrome journals the run's compile workers share, so a header or footer
	 * repeated across pages converts once. A run's compiler implementation is
	 * fixed, so its journals stay valid for every worker and resume.
	 */
	private static function chrome_journals( Static_Site_Importer_Artifact_Run_Workspace $workspace ): ?object {
		$directory = $workspace->path( 'chrome-journals/store' );
		return is_wp_error( $directory ) ? null : new \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\ChromeJournal\DirectoryChromeJournalStore( dirname( $directory ) );
	}

	private static function payload_reader( Static_Site_Importer_Artifact_Run_Workspace $workspace ): object {
		return new class( $workspace ) implements \Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\PayloadReader {
			public function __construct( private Static_Site_Importer_Artifact_Run_Workspace $workspace ) {}

			public function read( array $reference ): string {
				$bytes = $this->workspace->read_raw( 'payloads/' . hash( 'sha256', $reference['id'] ) . '.bin' );
				if ( null === $bytes || strlen( $bytes ) !== $reference['bytes'] || ! hash_equals( $reference['sha256'], hash( 'sha256', $bytes ) ) ) {
					// ssi-error-class: operational
					throw new RuntimeException( 'A retained direct artifact payload is unavailable or corrupt.' );
				}
				return $bytes;
			}
		};
	}

	private static function payload_file( string $id ): string {
		return 'payloads/' . hash( 'sha256', $id ) . '.bin';
	}

	private static function run_policy(): array {
		$policy = array(
			'compile_in_process_pages'       => 1,
			'compile_workers'                => 1,
			'compile_shard_pages'            => 2,
			'compile_fanout'                 => null,
			// Compile batches one invocation may run before yielding a continuation.
			'compile_batches_per_invocation' => 1,
			// One step's budget: reaching it yields a resumable continuation.
			'max_invocation_seconds'         => 20.0,
			// The whole import's budget, measured from the run's start. A host
			// that stops relaunching continuations at a wall-clock limit sets it;
			// past it, the import finishes with the entrypoint and any other pages
			// already compiled. Null means every page is compiled.
			'import_deadline_seconds'        => null,
			// Keep the compose replay boundary on a clean completed run so
			// `recompose` can replay it; workspace retention still expires it.
			'retain_replay'                  => false,
			// Keep browser-originated artifacts below the Playground worker deadline by
			// releasing the source request before compiler and materializer work begins.
			'freeze_continuation_bytes'      => 64 * 1024,
			// Yield once composition is durable, before reading it back. Only a
			// host whose next step is a fresh runtime gains a clean heap from it.
			'yield_after_compose'            => false,
			// Yield once the shared plan is durable, before preparing pages. Only a
			// host whose next step is a fresh runtime gains a clean heap from it.
			'yield_after_prepare_shared'     => false,
			'clock'                          => static fn (): float => microtime( true ),
			// Optional per-page finishing reserve instead of the observed-rate heuristic.
			'import_finish_seconds_per_page' => null,
		);
		if ( function_exists( 'apply_filters' ) ) {
			$filtered = apply_filters( 'static_site_importer_direct_artifact_run_policy', $policy );
			if ( is_array( $filtered ) ) {
				$policy = array_merge( $policy, $filtered );
			}
		}
		$policy['compile_in_process_pages']       = min( 4, max( 1, (int) $policy['compile_in_process_pages'] ) );
		$policy['compile_workers']                = max( 1, (int) $policy['compile_workers'] );
		$policy['compile_shard_pages']            = min( 4, max( 1, (int) $policy['compile_shard_pages'] ) );
		$policy['compile_batches_per_invocation'] = min( 1000, max( 1, (int) $policy['compile_batches_per_invocation'] ) );
		$policy['compile_fanout']                 = is_callable( $policy['compile_fanout'] ) ? $policy['compile_fanout'] : null;
		$policy['compile_mode']                   = null === $policy['compile_fanout'] ? 'in_process' : 'fanout';
		$policy['max_invocation_seconds']         = max( 0.001, (float) $policy['max_invocation_seconds'] );
		$policy['import_deadline_seconds']        = null === $policy['import_deadline_seconds'] ? null : max( 0.001, (float) $policy['import_deadline_seconds'] );
		$finish_cost                              = $policy['import_finish_seconds_per_page'];
		$policy['import_finish_seconds_per_page'] = is_numeric( $finish_cost ) && is_finite( (float) $finish_cost ) && 0 < (float) $finish_cost ? (float) $finish_cost : null;
		$policy['retain_replay']                  = ! empty( $policy['retain_replay'] );
		$policy['freeze_continuation_bytes']      = max( 1, (int) $policy['freeze_continuation_bytes'] );
		$policy['yield_after_compose']            = ! empty( $policy['yield_after_compose'] );
		$policy['yield_after_prepare_shared']     = ! empty( $policy['yield_after_prepare_shared'] );
		$policy['clock']                          = is_callable( $policy['clock'] ) ? $policy['clock'] : static fn (): float => microtime( true );
		return $policy;
	}

	private static function exceeds_string_bytes( $value, int $limit, int &$bytes ): bool {
		if ( is_string( $value ) ) {
			$bytes += strlen( $value );
			return $bytes > $limit;
		}
		if ( ! is_array( $value ) ) {
			return false;
		}
		foreach ( $value as $item ) {
			if ( self::exceeds_string_bytes( $item, $limit, $bytes ) ) {
				return true;
			}
		}
		return false;
	}

	private static function implementation_binding(): array {
		$classes = array(
			'Static_Site_Importer_Content_Policy',
			'Static_Site_Importer_Client_Script_Policy',
			'Static_Site_Importer_Canonical_Import_Service',
			'Static_Site_Importer_Theme_Generator',
			'Static_Site_Importer_Theme_Materialization_Strategy',
			'Static_Site_Importer_Site_Plan_Preparation',
			'Static_Site_Importer_Site_Plan_Persistence',
			'Static_Site_Importer_Persistence_Journal',
			'Static_Site_Importer_Prepared_Plan_Application',
			self::class,
			'Automattic\\BlocksEngine\\PhpTransformer\\ArtifactCompiler\\ArtifactCompiler',
		);
		$binding = array();
		foreach ( $classes as $class ) {
			$file              = class_exists( $class ) ? ( new ReflectionClass( $class ) )->getFileName() : false;
			$binding[ $class ] = is_string( $file ) && is_readable( $file ) ? hash_file( 'sha256', $file ) : '';
		}
		return $binding;
	}

	private static function binding_args( array $args ): array {
		unset( $args['native_site_identity_evidence'], $args['runtime_lifecycle_phase'], $args['runtime_lifecycle_request_id'], $args['runtime_lifecycle_invocation_id'], $args['runtime_lifecycle_checkpoint'], $args['_static_site_importer_lifecycle_checkpoint_root'], $args['client_script_policy_report'], $args['missing_author_stylesheet_diagnostics'], $args['unsafe_layout_constraint_diagnostics'], $args['captured_interaction_diagnostics'], $args['captured_interaction_state_count'], $args['compiled_artifact_result'], $args['_static_site_importer_precompiled_source'], $args['_static_site_importer_payload_reader'], $args['import_run_id'], $args['source_route_aliases'], $args['product_categories'], $args['store_pages'], $args['store_address'], $args['product_brands'], $args['product_tags'], $args['image_asset_records'], $args['consent_banner'], $args['commerce_catalog'] );
		if ( is_array( $args['source_metadata']['collection'] ?? null ) ) {
			unset( $args['source_metadata']['collection']['script_policy'] );
			if ( empty( $args['source_metadata']['collection'] ) ) {
				unset( $args['source_metadata']['collection'] );
			}
		}
		// Intake findings and preview evidence are derived from the source, which a resume does not resend.
		unset( $args['source_metadata']['intake_findings'], $args['theme_screenshot_evidence'] );
		if ( array() === ( $args['source_metadata'] ?? null ) ) {
			unset( $args['source_metadata'] );
		}
		return self::canonical( $args );
	}

	/**
	 * The run id that owns the pages and theme this materialization writes.
	 *
	 * A multi-batch URL import materializes each batch as its own direct run
	 * under one URL run id, so later batches adopt what earlier batches wrote.
	 * Client input cannot supply import_run_id; only internal callers do.
	 */
	private static function run_owner_id( array $args, array $run ): string {
		$owner = $args['import_run_id'] ?? '';
		return is_string( $owner ) && preg_match( '/^[a-f0-9]{64}$/', $owner ) ? $owner : (string) $run['import_id'];
	}

	private static function owner(): string {
		if ( class_exists( 'Static_Site_Importer_Lifecycle_Compile_Checkpoint' ) ) {
			return Static_Site_Importer_Lifecycle_Compile_Checkpoint::current_owner();
		}
		$site = function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 0;
		$user = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		return 'site:' . $site . ';user:' . $user;
	}

	private static function before_phase( string $phase, array $run, array $page_ids = array() ): void {
		if ( function_exists( 'do_action' ) ) {
			do_action( 'static_site_importer_direct_artifact_before_phase', $phase, self::evidence( $run ), array_map( 'strval', $page_ids ) );
		}
	}

	private static function response_error( array $response ): WP_Error {
		$error = is_array( $response['error'] ?? null ) ? $response['error'] : array();
		// ssi-error-class: propagated
		return new WP_Error( (string) ( $error['code'] ?? 'static_site_importer_direct_artifact_canonical_plan_failed' ), (string) ( $error['message'] ?? 'The composed artifact did not produce a canonical plan.' ), $error['data'] ?? null );
	}

	private static function checkpoint_contract_valid( array $payload, string $kind, array $run ): bool {
		if ( 'artifact' === $kind ) {
			return is_array( $payload['artifact'] ?? null )
				&& is_array( $payload['args'] ?? null )
				&& is_array( $payload['policy_report'] ?? null )
				&& hash_equals( (string) $run['binding']['artifact_identity'], self::hash( $payload['artifact'] ) )
				&& self::binding_args( $payload['args'] ) === ( $run['binding']['args'] ?? null );
		}
		if ( 'shared' === $kind ) {
			return 'blocks-engine/php-transformer/staged-shared-plan/v1' === ( $payload['plan']['schema'] ?? '' )
				&& is_string( $payload['plan']['digest'] ?? null )
				&& is_array( $payload['plan']['analysis']['page_ids'] ?? null );
		}
		if ( 'page_plan' === $kind ) {
			return is_string( $payload['page_id'] ?? null )
				&& 'blocks-engine/php-transformer/staged-page-plan/v1' === ( $payload['plan']['schema'] ?? '' )
				&& ( $payload['plan']['page_id'] ?? null ) === $payload['page_id']
				&& is_string( $payload['plan']['digest'] ?? null );
		}
		if ( 'receipt' === $kind ) {
			return is_string( $payload['page_id'] ?? null )
				&& in_array( $payload['receipt']['receipt_schema'] ?? '', self::RECEIPT_SCHEMAS, true )
				&& ( $payload['receipt']['page_id'] ?? null ) === $payload['page_id']
				&& is_array( $payload['receipt']['terminal_reduction'] ?? null );
		}
		if ( 'composed' === $kind ) {
			$work = is_array( $payload['terminal_work'] ?? null ) ? $payload['terminal_work'] : array();
			return 'blocks-engine/wordpress-site-plan-view/v2' === ( $payload['result']['schema'] ?? '' )
				&& 0 === (int) ( $work['html_document_transform_count'] ?? -1 )
				&& 0 === (int) ( $work['normalization_count'] ?? -1 );
		}
		if ( 'materialization' === $kind ) {
			return is_array( $payload['result'] ?? null );
		}
		if ( 'lifecycle_preparation' === $kind ) {
			return is_array( $payload['response'] ?? null )
				&& ! empty( $payload['response']['success'] )
				&& ! empty( $payload['response']['continuation'] )
				&& 'dependencies_prepared' === ( $payload['response']['continuation_reason'] ?? '' )
				&& '' !== trim( (string) ( $payload['response']['result']['runtime_lifecycle_checkpoint'] ?? '' ) )
				&& '' !== trim( (string) ( $payload['response']['result']['fresh_runtime']['request_id'] ?? '' ) );
		}
		if ( 'final' === $kind ) {
			return is_array( $payload['response'] ?? null ) && ! empty( $payload['response']['success'] ) && empty( $payload['response']['continuation'] );
		}
		return false;
	}

	private static function page_file( string $directory, string $page_id ): string {
		return $directory . '/' . hash( 'sha256', $page_id ) . '.json';
	}

	/**
	 * Reserve 12 s for shared work in atomic compose. The measurements in #4771
	 * ranged from 0.7 to 7.5 s/page for compile and 0.5 to 6.3 s/page for compose:
	 * compose took 0.7 to 1.4 times the same import's wall-clock compile rate.
	 * Allow 1.5 times that rate for headroom, with a 1 s/page floor so a tiny
	 * compile sample does not leave compose with effectively no per-page time.
	 *
	 * @param int   $pages                    Receipts already compiled plus the next batch.
	 * @param float $compile_seconds_per_page Observed wall-clock compile cost per receipt.
	 */
	private static function project_compose_seconds( int $pages, float $compile_seconds_per_page ): float {
		return 12.0 + $pages * max( 1.0, 1.5 * $compile_seconds_per_page );
	}

	private static function deadline_reached( float $deadline, callable $clock ): bool {
		return (float) call_user_func( $clock ) >= $deadline;
	}

	private static function hash( array $value ): string {
		return self::hash_json( $value, true );
	}

	private static function hash_json( array $value, bool $canonical ): string {
		return Static_Site_Importer_Json_Hash::sha256( $value, JSON_PRESERVE_ZERO_FRACTION, $canonical );
	}
	private static function canonical( $value ) {
		if ( ! is_array( $value ) ) {
			return $value;
		}
		foreach ( $value as &$item ) {
			$item = self::canonical( $item );
		}
		unset( $item );
		if ( ! array_is_list( $value ) ) {
			ksort( $value, SORT_STRING );
		}
		return $value;
	}

	private static function scrub_error( $value, int $depth = 0 ) {
		if ( $depth >= 6 ) {
			return '[truncated]';
		}
		if ( ! is_array( $value ) ) {
			if ( is_string( $value ) ) {
				return preg_match( '/(?:password|secret|token|authorization|api[_-]?key|cookie|bearer)\s*[:=]/i', $value ) ? '[redacted]' : substr( $value, 0, 1000 );
			}
			return is_scalar( $value ) || null === $value ? $value : get_debug_type( $value );
		}
		$clean = array();
		foreach ( $value as $key => $item ) {
			if ( count( $clean ) >= 20 ) {
				$clean['_truncated'] = true;
				break;
			}
			if ( is_string( $key ) ) {
				$normalized_key = strtolower( $key );
				if ( str_contains( $normalized_key, 'workspace' ) || str_contains( $normalized_key, 'manifest' ) || preg_match( '/(?:password|secret|token|authorization|api[_-]?key|cookie)/', $normalized_key ) ) {
					$clean[ $key ] = '[redacted]';
					continue;
				}
				if ( str_contains( $normalized_key, 'path' ) ) {
					$clean[ $key ] = self::safe_error_path( $item ) ? $item : '[redacted]';
					continue;
				}
			}
			$clean[ $key ] = self::scrub_error( $item, $depth + 1 );
		}
		return $clean;
	}

	/** Keep JSON pointers and source-relative paths while rejecting host filesystem paths. */
	private static function safe_error_path( $value ): bool {
		if ( ! is_string( $value ) || '' === $value || strlen( $value ) > 1000 || str_contains( $value, "\0" ) ) {
			return false;
		}
		if ( '$' === $value[0] ) {
			return 1 === preg_match( '/^\$[.\[\]A-Za-z0-9_-]*$/', $value );
		}
		return ! str_starts_with( $value, '/' ) && ! str_starts_with( $value, '\\' ) && ! preg_match( '/^[A-Za-z]:[\\\\\/]/', $value ) && ! str_contains( $value, '\\' ) && ! str_contains( $value, '..' ) && ! str_contains( $value, ':' ) && ! str_contains( $value, '?' ) && ! str_contains( $value, '#' );
	}

	private static function scrub_failure( array $failure ): array {
		$clean = self::scrub_error( $failure );
		if ( is_array( $failure['error'] ?? null ) && array_key_exists( 'data', $failure['error'] ) ) {
			// Error data is bounded when the failure is recorded; do not spend its depth budget again on the failure envelope.
			$clean['error']['data'] = $failure['error']['data'];
		}
		return $clean;
	}
}
