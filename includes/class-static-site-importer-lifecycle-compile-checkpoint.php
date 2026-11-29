<?php
/** Short-lived compile checkpoints for validation lifecycle handoffs. @package StaticSiteImporter */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
if ( ! class_exists( 'Static_Site_Importer_Artifact_Run_Workspace' ) ) {
	require_once __DIR__ . '/class-static-site-importer-artifact-run.php';
}
if ( ! class_exists( 'Static_Site_Importer_Run_Storage' ) ) {
	require_once __DIR__ . '/class-static-site-importer-run-storage.php';
}

final class Static_Site_Importer_Lifecycle_Compile_Checkpoint {
	private const SCHEMA                          = 'static-site-importer/lifecycle-compile-checkpoint/v1';
	private const DIRECT_ARTIFACT_REFERENCE       = 'static-site-importer/direct-artifact-lifecycle-reference/v1';
	private const DEPENDENCY_CREATED_POSTS        = 'dependency-created-posts.json';
	private const DEPENDENCY_CREATED_POSTS_SCHEMA = 'static-site-importer/dependency-created-posts/v1';
	private const TTL                             = 21600;
	private const CLEANUP_HOOK                    = 'static_site_importer_purge_lifecycle_compile_checkpoints';
	private static ?string $runtime_generation    = null;

	public static function create( array $artifact, array $request_args, array $materialization, string $owner, string $root = '' ) {
		$root = self::root( $root );
		if ( wp_mkdir_p( $root ) ) {
			Static_Site_Importer_Artifact_Run_Workspace::purge_expired_in( $root );
		}
		self::schedule_cleanup();
		$token     = bin2hex( random_bytes( 16 ) );
		$workspace = self::workspace( $token, $root );
		if ( is_wp_error( $workspace ) ) {
			return $workspace;
		}
		$binding   = self::binding( $artifact, $request_args, $owner );
		$reference = self::direct_artifact_reference( $request_args, $materialization );
		if ( is_array( $reference ) ) {
			$record = array(
				'schema'             => self::SCHEMA,
				'binding'            => $binding,
				'runtime_generation' => self::runtime_generation(),
				'reference'          => $reference,
			);
			$stored = $workspace->publish_json_once( 'checkpoint.json', $record );
			if ( is_wp_error( $stored ) ) {
				$workspace->purge();
				return $stored;
			}
			return $token;
		}
		$payload = array(
			'artifact'              => $materialization['artifact'],
			'args'                  => $materialization['args'],
			'plan'                  => $materialization['plan'],
			'gutenberg_gaps'        => $materialization['gutenberg_gaps'],
			'companion_payload'     => $materialization['companion_payload'],
			'theme_materialization' => $materialization['theme_materialization'],
		);
		unset( $payload['args']['_static_site_importer_payload_reader'] );
		$json = wp_json_encode( $payload );
		if ( ! is_string( $json ) ) {
			return new WP_Error( 'static_site_importer_lifecycle_checkpoint_encode_failed', 'The lifecycle compile checkpoint could not be encoded.' );
		}
		$record = array(
			'schema'             => self::SCHEMA,
			'binding'            => $binding,
			'runtime_generation' => self::runtime_generation(),
			'payload_sha256'     => hash( 'sha256', $json ),
			'payload'            => $payload,
		);
		$stored = $workspace->publish_json( 'checkpoint.json', $record );
		if ( is_wp_error( $stored ) ) {
			$workspace->purge();
			return $stored;
		}
		return $token;
	}

	public static function load( string $handle, array $artifact, array $request_args, string $owner, string $root = '' ) {
		$workspace = self::workspace( $handle, $root );
		if ( is_wp_error( $workspace ) ) {
			return $workspace;
		}
		if ( $workspace->is_expired() ) {
			$workspace->purge();
			return new WP_Error( 'static_site_importer_lifecycle_checkpoint_expired', 'The lifecycle compile checkpoint expired and the import must be restarted.' );
		}
		$raw    = $workspace->read_raw( 'checkpoint.json' );
		$record = is_string( $raw ) ? json_decode( $raw, true ) : null;
		if ( ! is_array( $record ) || self::SCHEMA !== ( $record['schema'] ?? '' ) || ! is_array( $record['binding'] ?? null ) || ! is_string( $record['runtime_generation'] ?? null ) ) {
			return new WP_Error( 'static_site_importer_lifecycle_checkpoint_invalid', 'The lifecycle compile checkpoint is invalid.' );
		}
		if ( hash_equals( $record['runtime_generation'], self::runtime_generation() ) ) {
			return new WP_Error( 'static_site_importer_fresh_runtime_required', 'Provider validation must resume in a fresh WordPress runtime after dependency preparation.' );
		}
		if ( self::binding( $artifact, $request_args, $owner ) !== $record['binding'] ) {
			return new WP_Error( 'static_site_importer_lifecycle_checkpoint_mismatch', 'The lifecycle compile checkpoint does not match this import request.' );
		}
		if ( self::valid_direct_artifact_reference( $record['reference'] ?? null, $request_args ) ) {
			return array(
				'workspace'                   => $workspace,
				'reference_backed'            => true,
				'dependency_created_post_ids' => self::dependency_created_post_ids( $workspace ),
			);
		}
		$json = wp_json_encode( $record['payload'] ?? null );
		if ( ! self::valid_payload( $record['payload'] ?? null ) || ! is_string( $json ) || ! is_string( $record['payload_sha256'] ?? null ) || ! hash_equals( $record['payload_sha256'], hash( 'sha256', $json ) ) ) {
			return new WP_Error( 'static_site_importer_lifecycle_checkpoint_invalid', 'The lifecycle compile checkpoint is invalid.' );
		}
		return array(
			'workspace'                   => $workspace,
			'payload'                     => $record['payload'],
			'dependency_created_post_ids' => self::dependency_created_post_ids( $workspace ),
		);
	}

	/** @return array<int,int> Post IDs dependency materialization created for this run, when recorded. */
	private static function dependency_created_post_ids( Static_Site_Importer_Artifact_Run_Workspace $workspace ): array {
		$raw    = $workspace->read_raw( self::DEPENDENCY_CREATED_POSTS );
		$record = is_string( $raw ) ? json_decode( $raw, true ) : null;
		if ( ! is_array( $record ) || self::DEPENDENCY_CREATED_POSTS_SCHEMA !== ( $record['schema'] ?? '' ) || ! is_array( $record['post_ids'] ?? null ) ) {
			return array();
		}
		return array_values( array_filter( array_map( 'intval', $record['post_ids'] ), static fn ( int $id ): bool => $id > 0 ) );
	}

	/**
	 * Record the posts this run's dependency materialization created.
	 *
	 * Dependency install or activation may create native content at one of the
	 * source's own routes (a commerce dependency seeds its own checkout page).
	 * The record crosses the fresh-runtime boundary inside the run-owned
	 * checkpoint workspace so the resumed preflight can adopt exactly those
	 * pages while every pre-existing page still conflicts.
	 *
	 * @param string              $handle  Checkpoint handle from create().
	 * @param array<string,mixed> $reports Dependency materialization reports keyed by declaration id.
	 * @param string              $root    Optional checkpoint root override.
	 * @return true|WP_Error
	 */
	public static function record_dependency_created_posts( string $handle, array $reports, string $root = '' ) {
		$post_ids = array();
		foreach ( $reports as $report ) {
			foreach ( is_array( $report ) ? $report : array() as $plugin_report ) {
				foreach ( (array) ( is_array( $plugin_report ) ? ( $plugin_report['dependency_created_post_ids'] ?? array() ) : array() ) as $id ) {
					if ( (int) $id > 0 ) {
						$post_ids[ (int) $id ] = (int) $id;
					}
				}
			}
		}
		if ( array() === $post_ids ) {
			return true;
		}
		$workspace = self::workspace( $handle, $root );
		if ( is_wp_error( $workspace ) ) {
			return $workspace;
		}
		$stored = $workspace->publish_json(
			self::DEPENDENCY_CREATED_POSTS,
			array(
				'schema'   => self::DEPENDENCY_CREATED_POSTS_SCHEMA,
				'post_ids' => array_values( $post_ids ),
			)
		);
		return is_wp_error( $stored ) ? $stored : true;
	}

	/** Atomically reserve a loaded checkpoint for one terminal materialization attempt. */
	public static function claim( Static_Site_Importer_Artifact_Run_Workspace $workspace ) {
		$path = $workspace->path( 'claim' );
		if ( ! is_string( $path ) || ! mkdir( $path, 0700 ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- mkdir is the atomic ownership primitive for an importer-owned workspace.
			return new WP_Error( 'static_site_importer_lifecycle_checkpoint_claimed', 'The lifecycle compile checkpoint is already being consumed.' );
		}
		return true;
	}

	/** Discard a checkpoint that was never handed to a caller. */
	public static function discard( string $handle, string $root = '' ): void {
		$workspace = self::workspace( $handle, $root );
		if ( ! is_wp_error( $workspace ) ) {
			$workspace->purge();
		}
	}

	/** Return the token allocated once by this PHP runtime, never from request input. */
	public static function runtime_generation(): string {
		if ( null === self::$runtime_generation ) {
			self::$runtime_generation = bin2hex( random_bytes( 16 ) );
		}
		return self::$runtime_generation;
	}

	/** Register the bounded cleanup job when the host provides WP-Cron. */
	public static function register_cleanup(): void {
		if ( function_exists( 'add_action' ) ) {
			add_action( self::CLEANUP_HOOK, array( self::class, 'purge_expired' ) );
		}
		self::schedule_cleanup();
	}

	/** Remove the recurring cleanup job when the plugin is deactivated. */
	public static function unschedule_cleanup(): void {
		if ( function_exists( 'wp_clear_scheduled_hook' ) ) {
			wp_clear_scheduled_hook( self::CLEANUP_HOOK );
		}
	}

	/** Purge expired checkpoints from the default importer-owned root. */
	public static function purge_expired(): void {
		$root = self::root();
		if ( wp_mkdir_p( $root ) ) {
			Static_Site_Importer_Artifact_Run_Workspace::purge_expired_in( $root );
		}
		// Sites upgraded from a release that stored checkpoints in the media
		// library keep their expiry sweep until that tree drains.
		$legacy = Static_Site_Importer_Run_Storage::legacy_uploads_root() . '/lifecycle-checkpoints';
		if ( $legacy !== $root && is_dir( $legacy ) ) {
			Static_Site_Importer_Artifact_Run_Workspace::purge_expired_in( $legacy );
		}
	}

	public static function current_owner(): string {
		$blog_id = function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 0;
		$user_id = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		return 'site:' . $blog_id . ';user:' . $user_id;
	}

	public static function root( string $root = '' ): string {
		return '' !== $root ? $root : Static_Site_Importer_Run_Storage::path( 'lifecycle-checkpoints' );
	}

	private static function workspace( string $handle, string $root ) {
		if ( ! preg_match( '/^[a-f0-9]{32}$/', $handle ) ) {
			return new WP_Error( 'static_site_importer_lifecycle_checkpoint_invalid', 'The lifecycle compile checkpoint handle is invalid.' );
		}
		$root = self::root( $root );
		if ( ! wp_mkdir_p( $root ) ) {
			return new WP_Error( 'static_site_importer_lifecycle_checkpoint_unavailable', 'The lifecycle compile checkpoint workspace is unavailable.' );
		}
		try {
			return new Static_Site_Importer_Artifact_Run_Workspace(
				$root,
				'lifecycle-' . $handle,
				array(
					'on_success' => 'purge_on_success',
					'expires_at' => gmdate( 'c', time() + self::ttl() ),
				)
			);
		} catch ( RuntimeException $error ) {
			return new WP_Error( 'static_site_importer_lifecycle_checkpoint_unavailable', $error->getMessage() );
		}
	}

	private static function binding( array $artifact, array $args, string $owner ): array {
		unset( $args['runtime_lifecycle_phase'], $args['runtime_lifecycle_request_id'], $args['runtime_lifecycle_invocation_id'], $args['runtime_lifecycle_checkpoint'], $args['plan_checkpoint'], $args['retain_compile_checkpoint'], $args['_static_site_importer_lifecycle_checkpoint_root'], $args['report'], $args['failed_plan_report_destination'], $args['failed_plan_artifact_prefix'], $args['client_script_policy_report'], $args['missing_author_stylesheet_diagnostics'], $args['unsafe_layout_constraint_diagnostics'], $args['captured_interaction_diagnostics'], $args['captured_interaction_state_count'], $args['compiled_artifact_result'], $args['_static_site_importer_precompiled_source'], $args['_static_site_importer_payload_reader'], $args['_static_site_importer_lifecycle_reference_backed'], $args['import_run_id'], $args['source_route_aliases'], $args['product_categories'] );
		if ( is_array( $args['source_metadata']['collection'] ?? null ) ) {
			unset( $args['source_metadata']['collection']['script_policy'] );
			if ( empty( $args['source_metadata']['collection'] ) ) {
				unset( $args['source_metadata']['collection'] );
			}
		}
		return array(
			'artifact_sha256' => self::hash_json( $artifact ),
			'args'            => $args,
			'owner'           => $owner,
			'implementation'  => self::implementation_binding(),
		);
	}

	/** Direct runs already retain immutable source and composed-result checkpoints. */
	private static function direct_artifact_reference( array $args, array $materialization ): ?array {
		$import_id = (string) ( $args['import_run_id'] ?? '' );
		if ( ! preg_match( '/^[a-f0-9]{64}$/', $import_id ) || empty( $args['_static_site_importer_lifecycle_reference_backed'] ) || empty( $args['_static_site_importer_precompiled_source'] ) || ! is_array( $args['compiled_artifact_result'] ?? null ) || ! is_array( $materialization['plan'] ?? null ) ) {
			return null;
		}
		return array(
			'schema'    => self::DIRECT_ARTIFACT_REFERENCE,
			'import_id' => $import_id,
		);
	}

	private static function valid_direct_artifact_reference( $reference, array $args ): bool {
		return is_array( $reference )
			&& self::DIRECT_ARTIFACT_REFERENCE === ( $reference['schema'] ?? '' )
			&& is_string( $reference['import_id'] ?? null )
			&& hash_equals( $reference['import_id'], (string) ( $args['import_run_id'] ?? '' ) )
			&& ! empty( $args['_static_site_importer_lifecycle_reference_backed'] )
			&& ! empty( $args['_static_site_importer_precompiled_source'] )
			&& is_array( $args['compiled_artifact_result'] ?? null );
	}

	/** Stream the request artifact binding without assembling a second artifact-sized JSON string. */
	private static function hash_json( array $value ): string {
		$context = hash_init( 'sha256' );
		self::hash_json_value( $context, $value );
		return hash_final( $context );
	}

	private static function hash_json_value( $context, $value ): void {
		if ( ! is_array( $value ) ) {
			$encoded = wp_json_encode( $value );
			hash_update( $context, is_string( $encoded ) ? $encoded : '' );
			return;
		}
		if ( array_is_list( $value ) ) {
			hash_update( $context, '[' );
			foreach ( $value as $index => $item ) {
				if ( 0 !== $index ) {
					hash_update( $context, ',' );
				}
				self::hash_json_value( $context, $item );
			}
			hash_update( $context, ']' );
			return;
		}
		hash_update( $context, '{' );
		$first = true;
		foreach ( $value as $key => $item ) {
			if ( ! $first ) {
				hash_update( $context, ',' );
			}
			$first = false;
			self::hash_json_value( $context, (string) $key );
			hash_update( $context, ':' );
			self::hash_json_value( $context, $item );
		}
		hash_update( $context, '}' );
	}

	private static function implementation_binding(): array {
		$binding = array(
			'content_policy'       => self::class_binding( 'Static_Site_Importer_Content_Policy' ),
			'client_script_policy' => self::class_binding( 'Static_Site_Importer_Client_Script_Policy' ),
			'compile_pipeline'     => self::files_binding(
				array(
					'class-static-site-importer-theme-generator.php',
					'class-static-site-importer-compilation-preparation.php',
					'class-static-site-importer-theme-materialization-strategy.php',
					'class-static-site-importer-site-identity.php',
					'class-static-site-importer-classic-theme-projection.php',
					'class-static-site-importer-companion-plugin.php',
					'class-static-site-importer-generated-runtime-package.php',
				)
			),
			'compiler'             => self::class_binding( 'Automattic\\BlocksEngine\\PhpTransformer\\ArtifactCompiler\\ArtifactCompiler', true ),
		);
		return function_exists( 'apply_filters' ) ? apply_filters( 'static_site_importer_lifecycle_checkpoint_implementation_binding', $binding ) : $binding;
	}

	private static function class_binding( string $class_name, bool $with_dependencies = false ): array {
		$file = class_exists( $class_name ) ? ( new ReflectionClass( $class_name ) )->getFileName() : false;
		$data = array(
			'class'       => $class_name,
			'file_sha256' => is_string( $file ) && is_readable( $file ) ? hash_file( 'sha256', $file ) : '',
		);
		if ( $with_dependencies ) {
			$data['dependencies_sha256'] = is_string( $file ) ? self::compiler_dependencies_fingerprint( $file ) : '';
		}
		return $data;
	}

	/** Hash every SSI implementation file that derives the persisted compile payload. */
	private static function files_binding( array $files ): string {
		$hashes = array();
		foreach ( $files as $file ) {
			$path            = __DIR__ . '/' . $file;
			$hashes[ $file ] = is_readable( $path ) ? hash_file( 'sha256', $path ) : '';
		}
		ksort( $hashes, SORT_STRING );
		$json = wp_json_encode( $hashes );
		return is_string( $json ) ? hash( 'sha256', $json ) : '';
	}

	/** Hash the installed compiler package plus Composer's resolved dependency metadata. */
	private static function compiler_dependencies_fingerprint( string $file ): string {
		$marker = '/vendor/';
		$offset = strpos( $file, $marker );
		if ( false === $offset ) {
			return '';
		}
		$project = substr( $file, 0, $offset );
		$parts   = explode( '/', substr( $file, $offset + strlen( $marker ) ) );
		if ( count( $parts ) < 2 ) {
			return '';
		}
		$package = $project . $marker . $parts[0] . '/' . $parts[1];
		$files   = array();
		if ( is_dir( $package ) ) {
			$iterator = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $package, FilesystemIterator::SKIP_DOTS ) );
			foreach ( $iterator as $item ) {
				if ( ! $item->isFile() || $item->isLink() ) {
					continue;
				}
				$path = $item->getPathname();
				$files[ substr( $path, strlen( $package ) + 1 ) ] = hash_file( 'sha256', $path );
			}
		}
		foreach ( array( $project . '/composer.lock', $project . '/vendor/composer/installed.php', $project . '/vendor/composer/installed.json' ) as $metadata ) {
			if ( is_readable( $metadata ) ) {
				$files[ substr( $metadata, strlen( $project ) + 1 ) ] = hash_file( 'sha256', $metadata );
			}
		}
		ksort( $files, SORT_STRING );
		$json = wp_json_encode( $files );
		return is_string( $json ) ? hash( 'sha256', $json ) : '';
	}

	private static function schedule_cleanup(): void {
		if ( ! function_exists( 'wp_next_scheduled' ) || ! function_exists( 'wp_schedule_event' ) || wp_next_scheduled( self::CLEANUP_HOOK ) ) {
			return;
		}
		wp_schedule_event( time() + ( defined( 'HOUR_IN_SECONDS' ) ? HOUR_IN_SECONDS : 3600 ), 'hourly', self::CLEANUP_HOOK );
	}

	private static function ttl(): int {
		$ttl = function_exists( 'apply_filters' ) ? apply_filters( 'static_site_importer_lifecycle_checkpoint_ttl', self::TTL ) : self::TTL;
		return min( 604800, max( self::TTL, (int) $ttl ) );
	}

	private static function valid_payload( $payload ): bool {
		if ( ! is_array( $payload ) || ! is_array( $payload['artifact'] ?? null ) || ! is_array( $payload['args'] ?? null ) || ! is_array( $payload['plan'] ?? null ) || ! is_array( $payload['gutenberg_gaps'] ?? null ) || ! is_array( $payload['theme_materialization'] ?? null ) || ! is_string( $payload['plan']['schema'] ?? null ) || '' === $payload['plan']['schema'] ) {
			return false;
		}
		if ( ! array_key_exists( 'companion_payload', $payload ) || ( null !== $payload['companion_payload'] && ! is_array( $payload['companion_payload'] ) ) ) {
			return false;
		}
		return ! isset( $payload['plan']['pages'] ) || is_array( $payload['plan']['pages'] );
	}
}
