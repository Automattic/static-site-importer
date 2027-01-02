<?php
/**
 * WP-CLI import command phases.
 *
 * @package StaticSiteImporter
 */

/** Resolve, prepare, run and report a CLI import. */
final class Static_Site_Importer_Import_Command {
	/**
	 * Resolve the source selected by the host command arguments.
	 *
	 * @param array<int,string>   $args       Positional arguments.
	 * @param array<string,mixed> $assoc_args CLI flags.
	 * @return array<string,mixed>|WP_Error
	 */
	public static function resolve_input( array $args, array $assoc_args ): array|WP_Error {
		$path        = isset( $args[0] ) ? (string) $args[0] : '';
		$has_path    = '' !== $path;
		$has_request = isset( $assoc_args['request'] );
		$has_url     = isset( $assoc_args['url'] );
		$has_plan    = isset( $assoc_args['plan'] );
		if ( (int) $has_path + (int) $has_request + (int) $has_url + (int) $has_plan > 1 ) {
			return new WP_Error( 'static_site_importer_cli_request_conflict', 'Provide exactly one of <path>, --request, --url, or --plan.' );
		}
		if ( $has_path ) {
			$input = self::resolve_path_input( $path, $assoc_args );
			if ( is_wp_error( $input ) ) {
				return $input;
			}
		} elseif ( $has_request ) {
			$request_path = (string) $assoc_args['request'];
			$input        = self::read_request_json( $request_path );
			if ( is_wp_error( $input ) ) {
				return $input;
			}
			$input = Static_Site_Importer_Request_Bundle::prepare( self::apply_client_script_args( $input, $assoc_args ), $request_path );
			if ( is_wp_error( $input ) ) {
				return $input;
			}
			if ( isset( $assoc_args['report'] ) ) {
				$input['report'] = (string) $assoc_args['report'];
			}
		} elseif ( $has_plan ) {
			$plan = self::read_approved_plan( $assoc_args );
			if ( is_wp_error( $plan ) ) {
				return $plan;
			}
			$input         = self::import_options( $assoc_args );
			$input['plan'] = Static_Site_Importer_Canonical_Import_Service::bind_cli_plan( $plan );
		} elseif ( $has_url ) {
			$url = trim( (string) $assoc_args['url'] );
			if ( '' === $url ) {
				return new WP_Error( 'static_site_importer_cli_url_invalid', 'Provide a public source URL.' );
			}
			$input           = self::import_options( $assoc_args );
			$input['source'] = array(
				'type' => 'url',
				'url'  => $url,
			);
		} else {
			return new WP_Error( 'static_site_importer_cli_request_invalid', 'Import requires a source <path> or --request=<readable JSON request file>.' );
		}

		if ( isset( $assoc_args['finish-seconds-per-page'] ) ) {
			$input['import_finish_seconds_per_page'] = $assoc_args['finish-seconds-per-page'];
		}
		$input = self::provider_waiver_options( $assoc_args ) + $input;
		return isset( $input['_static_site_importer_forced_inert'] ) ? $input : self::apply_client_script_args( $input, $assoc_args );
	}

	/**
	 * Apply the client script policy flags shared by CLI import and lifecycle commands.
	 *
	 * @param array<string,mixed> $input      Import arguments.
	 * @param array<string,mixed> $assoc_args CLI flags.
	 * @return array<string,mixed>
	 */
	public static function apply_client_script_args( array $input, array $assoc_args ): array {
		if ( isset( $assoc_args['client-script-policy'] ) ) {
			$input['client_script_policy'] = (string) $assoc_args['client-script-policy'];
		}
		if ( isset( $assoc_args['client-script-provenance'] ) ) {
			$input['client_script_provenance'] = array( 'ref' => (string) $assoc_args['client-script-provenance'] );
		}
		if ( isset( $assoc_args['client-script-isolated'] ) ) {
			$input['client_script_isolated'] = true;
		}

		return $input;
	}

	/**
	 * Map supplied WP-CLI flags to registered import waiver args.
	 *
	 * @param array<string,mixed> $assoc_args CLI flags.
	 * @return array<string,bool>
	 */
	public static function provider_waiver_options( array $assoc_args ): array {
		if ( ! class_exists( 'Static_Site_Importer_Entity_Materializer_Registry' ) ) {
			require_once __DIR__ . '/class-static-site-importer-entity-materializer-registry.php';
		}
		$options = array();
		foreach ( Static_Site_Importer_Entity_Materializer_Registry::waiver_args() as $arg ) {
			if ( isset( $assoc_args[ str_replace( '_', '-', $arg ) ] ) ) {
				$options[ $arg ] = true;
			}
		}
		return $options;
	}

	/**
	 * Validate and finalize the resolved import ability request.
	 *
	 * @param array<string,mixed>|WP_Error $input      Resolved source or its error.
	 * @param array<string,mixed>          $assoc_args CLI flags.
	 * @return array<string,mixed>|WP_Error
	 */
	public static function prepare_request( array|WP_Error $input, array $assoc_args ): array|WP_Error {
		if ( is_wp_error( $input ) ) {
			return $input;
		}
		$operation = (string) ( $input['operation'] ?? 'apply' );
		if ( ! in_array( $operation, array( 'plan', 'apply' ), true ) ) {
			return new WP_Error( 'static_site_importer_invalid_import_operation', 'operation must be plan or apply.' );
		}
		if ( array_key_exists( 'import_deadline_seconds', $input ) && ( ! is_numeric( $input['import_deadline_seconds'] ) || ! is_finite( (float) $input['import_deadline_seconds'] ) || 0 >= (float) $input['import_deadline_seconds'] ) ) {
			return new WP_Error( 'static_site_importer_invalid_import_deadline', 'import_deadline_seconds must be a positive finite number of seconds from the run start.' );
		}
		if ( array_key_exists( 'import_finish_seconds_per_page', $input ) ) {
			if ( ! array_key_exists( 'import_deadline_seconds', $input ) ) {
				return new WP_Error( 'static_site_importer_invalid_import_deadline', 'import_finish_seconds_per_page (--finish-seconds-per-page) requires import_deadline_seconds (--deadline-seconds).' );
			}
			$seconds = $input['import_finish_seconds_per_page'];
			if ( ! is_numeric( $seconds ) || ! is_finite( (float) $seconds ) || 0 >= (float) $seconds ) {
				return new WP_Error( 'static_site_importer_invalid_import_deadline', 'import_finish_seconds_per_page must be a positive finite number of seconds per page.' );
			}
		}
		if ( array_key_exists( 'retain_replay', $input ) && ! is_bool( $input['retain_replay'] ) ) {
			return new WP_Error( 'static_site_importer_invalid_retain_replay', 'retain_replay must be a boolean.' );
		}
		$input['operation'] = $operation;
		if ( isset( $assoc_args['import-id'] ) ) {
			$input = static_site_importer_cli_apply_import_id( $input, (string) $assoc_args['import-id'] );
		}
		if ( isset( $input['plan'] ) && is_array( $input['plan'] ) ) {
			return $input;
		}
		$source = isset( $input['source'] ) && is_array( $input['source'] ) ? $input['source'] : array();
		if ( ! in_array( (string) ( $source['type'] ?? '' ), array( 'html', 'files', 'zip', 'url', 'figma' ), true ) ) {
			return new WP_Error( 'static_site_importer_invalid_import_source', 'source.type must be html, files, zip, url, or figma.' );
		}
		return $input;
	}

	/**
	 * Run and emit one step, keeping progress hooked until emission finishes.
	 *
	 * @param array<string,mixed> $input      Import ability request.
	 * @param array<string,mixed> $assoc_args CLI flags.
	 */
	public static function run_and_emit_step( array $input, array $assoc_args ): void {
		$started_at = microtime( true );
		$publish    = static function ( array $result ) use ( $started_at ): void {
			self::emit_progress( self::progress( $result, 1, $started_at, 'heartbeat' ) );
		};
		add_action( 'static_site_importer_direct_artifact_progress', $publish );
		try {
			$state_path = isset( $assoc_args['state'] ) ? (string) $assoc_args['state'] : '';
			if ( '' === $state_path ) {
				self::emit_step( static_site_importer_cli_import( $input ) );
				return;
			}
			self::emit_step(
				self::run_stateful_step( $input, $state_path )
			);
		} finally {
			remove_action( 'static_site_importer_direct_artifact_progress', $publish );
		}
	}

	/**
	 * Drive ability steps until a terminal result.
	 *
	 * The host continues while each step advances the durable run, so import
	 * size never exhausts a fixed step budget. It stops when the run stalls:
	 * {@see self::stall_limit()} consecutive continuations that report no
	 * progress. An operator `$max_steps` adds an explicit hard cap.
	 *
	 * @param array<string,mixed> $input          Import ability request.
	 * @param callable|null       $invoke         Step runner, or null for a fresh runtime.
	 * @param int                 $max_steps      Operator step bound, or zero for no bound.
	 * @param callable|null       $emit_progress  Optional progress emitter.
	 * @param string              $resume_command Command template for resuming the run.
	 * @return array<string,mixed> Terminal receipt.
	 */
	public static function run_host( array $input, ?callable $invoke = null, int $max_steps = 0, ?callable $emit_progress = null, string $resume_command = '' ): array {
		static_site_importer_cli_constrained_runtime( false );
		$invoke      = $invoke ?? 'static_site_importer_cli_import_run_fresh_runtime';
		$steps       = 0;
		$stalled     = 0;
		$fingerprint = '';
		$started_at  = microtime( true );
		$previous    = null;
		while ( $max_steps <= 0 || $steps < $max_steps ) {
			++$steps;
			if ( is_array( $previous ) && null !== $emit_progress ) {
				$emit_progress( self::progress( $previous, $steps, $started_at, 'heartbeat', $resume_command ) );
			}
			$publish = static function ( array $progress ) use ( $emit_progress, $steps, $started_at, $resume_command ): void {
				if ( null !== $emit_progress ) {
					$emit_progress( self::progress( $progress, $steps, $started_at, 'heartbeat', $resume_command ) );
				}
			};
			if ( function_exists( 'add_action' ) ) {
				add_action( 'static_site_importer_direct_artifact_progress', $publish );
			}
			try {
				$result = $invoke( $input );
			} finally {
				if ( function_exists( 'remove_action' ) ) {
					remove_action( 'static_site_importer_direct_artifact_progress', $publish );
				}
			}
			if ( empty( $result['continuation'] ) ) {
				return self::receipt( $result, $steps, $resume_command );
			}
			$import_id = (string) ( $result['import_id'] ?? '' );
			if ( '' === $import_id ) {
				return self::receipt(
					static_site_importer_cli_import_error( 'static_site_importer_cli_import_id_missing', 'A continuation did not include an opaque import_id.' ),
					$steps
				);
			}
			if ( null !== $emit_progress ) {
				$emit_progress( self::progress( $result, $steps, $started_at, 'continuation', $resume_command ) );
			}
			$next        = self::progress_fingerprint( $result );
			$stalled     = $next === $fingerprint ? $stalled + 1 : 0;
			$fingerprint = $next;
			if ( $stalled >= self::stall_limit() ) {
				return self::receipt(
					self::resumable_error( 'static_site_importer_cli_continuation_stalled', 'The import stopped advancing across consecutive continuation steps.', $import_id ),
					$steps,
					$resume_command
				);
			}
			$input    = self::next_input( $input, $result );
			$previous = $result;
		}
		return self::receipt(
			self::resumable_error( 'static_site_importer_cli_continuation_bound_exceeded', 'The import exceeded its operator step bound.', (string) ( $previous['import_id'] ?? '' ) ),
			$max_steps,
			$resume_command
		);
	}

	/**
	 * Run one import step, resuming from and persisting to a state file.
	 *
	 * Hosts that supply fresh runtimes externally cannot use the in-process
	 * host loop, because that loop advances by forking a child WP-CLI process
	 * and some runtimes — WordPress Playground's PHP.wasm among them — have no
	 * subprocesses at all. Without this, every such host reimplements the
	 * continuation state transition itself.
	 *
	 * With a state file, repeated identical invocations converge: the first
	 * starts the run, each later one resumes it, and any call after the run
	 * reaches a terminal result replays that result rather than starting a
	 * second import. Callers never handle an `import_id` or a lifecycle
	 * checkpoint.
	 *
	 * The state file is host-owned. A caller that wants a fresh run removes it.
	 *
	 * @param array<string,mixed> $input      Import request for the first step.
	 * @param string              $state_path Absolute path to the state file.
	 * @return array<string,mixed> Step result.
	 */
	public static function run_stateful_step( array $input, string $state_path ): array {
		$state = self::read_state( $state_path );
		if ( is_wp_error( $state ) ) {
			return static_site_importer_cli_import_error( (string) $state->get_error_code(), $state->get_error_message() );
		}

		/*
		 * A completed run replays its receipt. Repeating the command must not
		 * start a second import over a site the first one already produced.
		 */
		if ( isset( $state['terminal'] ) && is_array( $state['terminal'] ) ) {
			return $state['terminal'];
		}

		if ( isset( $state['input'] ) && is_array( $state['input'] ) ) {
			$input = $state['input'];
		}

		/*
		 * static_site_importer_cli_import() is declared `: array`, so the shape
		 * guard the host loop needs around its injectable `$invoke` would be
		 * dead code here.
		 */
		$result = static_site_importer_cli_import( $input );

		if ( empty( $result['continuation'] ) ) {
			$persisted = self::write_state( $state_path, array( 'terminal' => $result ) );

			return is_wp_error( $persisted )
				? static_site_importer_cli_import_error( (string) $persisted->get_error_code(), $persisted->get_error_message() )
				: $result;
		}

		if ( '' === (string) ( $result['import_id'] ?? '' ) ) {
			return static_site_importer_cli_import_error( 'static_site_importer_cli_import_id_missing', 'A continuation did not include an opaque import_id.' );
		}

		$persisted = self::write_state(
			$state_path,
			array( 'input' => self::next_input( $input, $result ) )
		);

		return is_wp_error( $persisted )
			? static_site_importer_cli_import_error( (string) $persisted->get_error_code(), $persisted->get_error_message() )
			: $result;
	}

	/**
	 * Emit a failed receipt when no import step could start.
	 *
	 * @param WP_Error $input        Input resolution or validation error.
	 * @param string   $receipt_path Optional receipt output path.
	 */
	public static function emit_input_error( WP_Error $input, string $receipt_path ): void {
		self::emit_receipt(
			self::receipt(
				static_site_importer_cli_import_error( (string) $input->get_error_code(), $input->get_error_message() ),
				0
			),
			$receipt_path
		);
	}

	/**
	 * Emit a terminal receipt to stdout and optionally to a file.
	 *
	 * @param array<string,mixed> $receipt      Terminal import receipt.
	 * @param string              $receipt_path Optional receipt output path.
	 */
	public static function emit_receipt( array $receipt, string $receipt_path = '' ): void {
		$json = wp_json_encode( $receipt, JSON_UNESCAPED_SLASHES );
		if ( false === $json ) {
			WP_CLI::error( 'Failed to encode import receipt.' );
		}
		WP_CLI::line( (string) $json );
		// --receipt=<file> hands the same receipt to the host without output scraping.
		if ( '' !== $receipt_path && false === file_put_contents( $receipt_path, $json . "\n" ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Writes the operator-requested CLI receipt file.
			WP_CLI::error( sprintf( 'Failed to write the import receipt to %s.', $receipt_path ) );
		}
		if ( 'completed' !== ( $receipt['status'] ?? '' ) ) {
			WP_CLI::halt( 1 );
		}
	}

	/**
	 * Emit a single-step result to stdout.
	 *
	 * @param array<string,mixed> $result Import step result.
	 */
	public static function emit_step( array $result ): void {
		$json = wp_json_encode( $result, JSON_UNESCAPED_SLASHES );
		if ( false === $json ) {
			WP_CLI::error( 'Failed to encode import step result.' );
		}
		WP_CLI::line( (string) $json );
		if ( empty( $result['success'] ) ) {
			WP_CLI::halt( 1 );
		}
	}

	/**
	 * Emit a progress event to stdout.
	 *
	 * @param array<string,mixed> $progress Import progress event.
	 */
	public static function emit_progress( array $progress ): void {
		$json = wp_json_encode( $progress, JSON_UNESCAPED_SLASHES );
		if ( false === $json ) {
			WP_CLI::error( 'Failed to encode import progress.' );
		}
		WP_CLI::line( (string) $json );
	}

	/**
	 * Build the import request for `wp static-site-importer import <path>`.
	 *
	 * SSI classifies the source and applies its own import defaults, so every
	 * host that passes a path imports the same way. The caller supplies host
	 * facts only: name, site title, slug, source URL, deadline, overwrite and
	 * activation. Sources:
	 * - a Data Liberation capture root (its `capture-receipt.json` carries the
	 *   capture receipt schema): only the receipt, its `websiteRoot` and the
	 *   reports it declares are read;
	 * - a directory holding a `blocks-engine/php-transformer/site-artifact/v1`
	 *   `artifact.json`, or a bare `.json` site artifact;
	 * - a `.zip` of a capture root (`capture-receipt.json` at the zip root):
	 *   resolved exactly like the capture directory;
	 * - a `.zip` archive, a single file, or a plain directory.
	 *
	 * @param string              $path       Operator-supplied source path.
	 * @param array<string,mixed> $assoc_args CLI flags.
	 * @return array<string,mixed>|WP_Error
	 */
	private static function resolve_path_input( string $path, array $assoc_args ): array|WP_Error {
		if ( preg_match( '#^https?://#i', $path ) ) {
			return new WP_Error( 'static_site_importer_cli_source_unsupported', 'A remote URL is not a source path. Capture it with Data Liberation and import the capture directory, or use --url=<url>.' );
		}
		$real = realpath( $path );
		if ( false === $real ) {
			return new WP_Error( 'static_site_importer_cli_source_not_found', sprintf( 'Import source not found: %s', $path ) );
		}

		$title    = '';
		$artifact = null;
		$bundle   = null;
		$files    = null;
		if ( is_dir( $real ) ) {
			$artifact_path = $real . DIRECTORY_SEPARATOR . 'artifact.json';
			if ( is_file( $artifact_path ) ) {
				$candidate = self::read_site_artifact( $artifact_path );
				if ( is_wp_error( $candidate ) ) {
					return $candidate;
				}
				if ( 'blocks-engine/php-transformer/site-artifact/v1' === ( $candidate['schema'] ?? null ) ) {
					$artifact = $candidate;
				}
			}
			if ( null === $artifact ) {
				if ( null === static_site_importer_cli_capture_receipt( $real ) && array() === array_diff( (array) scandir( $real ), array( '.', '..' ) ) ) {
					return new WP_Error( 'static_site_importer_cli_source_empty', sprintf( 'Import source directory is empty: %s', $path ) );
				}

				/*
				 * A capture root resolves to its receipt's websiteRoot, title and
				 * declared reports when the request bundle is prepared; evidence trees beside
				 * them are never read.
				 */
				$bundle = 'files';
			}
		} elseif ( is_file( $real ) ) {
			$extension = strtolower( pathinfo( $real, PATHINFO_EXTENSION ) );
			if ( 'json' === $extension ) {
				$artifact = self::read_site_artifact( $real );
				if ( is_wp_error( $artifact ) ) {
					return $artifact;
				}
			} elseif ( 'zip' === $extension ) {
				// A zipped capture root resolves like the capture directory when
				// the request bundle is prepared.
				$bundle = 'zip';
			} elseif ( 'fig' === $extension ) {
				return new WP_Error( 'static_site_importer_cli_source_unsupported', 'Figma files are imported with --request; see the Figma guide.' );
			} else {
				$files = array(
					array(
						'path'           => basename( $real ),
						'content_base64' => base64_encode( (string) file_get_contents( $real ) ), // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- CLI reads one operator-supplied source file into the files source contract.
					),
				);
			}
		} else {
			return new WP_Error( 'static_site_importer_cli_source_unsupported', sprintf( 'Import source must be a file or directory: %s', $path ) );
		}

		$input = array( 'operation' => 'apply' );
		if ( is_array( $artifact ) ) {
			$title    = self::site_artifact_title( $artifact );
			$metadata = $artifact;

			/*
			 * The artifact's own theme_materialization is not honored: SSI's
			 * default theme materialization applies to every host.
			 */
			unset( $metadata['schema'], $metadata['entrypoint'], $metadata['files'], $metadata['theme_materialization'] );
			$input['source'] = array(
				'type'       => 'files',
				'entrypoint' => is_string( $artifact['entrypoint'] ?? null ) ? $artifact['entrypoint'] : '',
				'files'      => is_array( $artifact['files'] ?? null ) ? $artifact['files'] : array(),
				'metadata'   => $metadata,
			);
		} elseif ( null !== $files ) {
			$input['source'] = array(
				'type'  => 'files',
				'files' => $files,
			);
		} else {
			$input['source'] = array(
				'type' => $bundle,
				'ref'  => 'request-bundle:' . basename( $real ),
			);
		}

		$name       = isset( $assoc_args['name'] ) ? trim( (string) $assoc_args['name'] ) : '';
		$site_title = isset( $assoc_args['site-title'] ) ? trim( (string) $assoc_args['site-title'] ) : '';
		$site_title = '' !== $site_title ? $site_title : ( '' !== $name ? $name : $title );
		$source_url = isset( $assoc_args['source-url'] ) ? trim( (string) $assoc_args['source-url'] ) : '';
		$input     += array_filter(
			array(
				'name'       => $name,
				'site_title' => $site_title,
				'slug'       => isset( $assoc_args['slug'] ) ? (string) $assoc_args['slug'] : '',
				'report'     => isset( $assoc_args['report'] ) ? (string) $assoc_args['report'] : '',
			),
			static fn ( string $value ): bool => '' !== $value
		);

		$input['activate']        = ! isset( $assoc_args['activate'] ) || false !== $assoc_args['activate'];
		$input['overwrite']       = isset( $assoc_args['overwrite'] ) && false !== $assoc_args['overwrite'];
		$input['source_metadata'] = array(
			'source'      => 'static-site-importer-cli-path',
			'source_path' => '' !== $source_url ? $source_url : $real,
		);
		if ( isset( $assoc_args['conversion'] ) ) {
			$input['conversion'] = (string) $assoc_args['conversion'];
		}
		if ( isset( $assoc_args['deadline-seconds'] ) ) {
			$input['import_deadline_seconds'] = $assoc_args['deadline-seconds'];
		}

		if ( null !== $bundle ) {
			/*
			 * The request bundle resolves beside the source; nothing is written
			 * at this path, only its directory is used.
			 */
			return Static_Site_Importer_Request_Bundle::prepare( self::apply_client_script_args( $input, $assoc_args ), dirname( $real ) . DIRECTORY_SEPARATOR . 'import-request.json' );
		}
		return $input;
	}

	/**
	 * Read an explicit JSON plan response from a local regular file.
	 *
	 * @param array<string,mixed> $assoc_args CLI flags.
	 */
	private static function read_approved_plan( array $assoc_args ): array|WP_Error {
		$path = isset( $assoc_args['plan'] ) ? (string) $assoc_args['plan'] : '';
		if ( '' === $path || ! is_file( $path ) || ! is_readable( $path ) || is_link( $path ) ) {
			return new WP_Error( 'static_site_importer_cli_plan_invalid', 'Apply requires --plan=<readable JSON plan response file>.' );
		}
		$raw  = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- CLI reads an explicit operator-owned plan response.
		$plan = is_string( $raw ) ? json_decode( $raw, true ) : null;
		return is_array( $plan ) ? $plan : new WP_Error( 'static_site_importer_cli_plan_invalid', 'Apply plan must be a JSON object.' );
	}

	/**
	 * Read a canonical import ability request from a local regular file.
	 *
	 * @param string $path Request JSON path.
	 */
	public static function read_request_json( string $path ): array|WP_Error {
		if ( '' === $path || ! is_file( $path ) || ! is_readable( $path ) || is_link( $path ) ) {
			return new WP_Error( 'static_site_importer_cli_request_invalid', 'Import requires --request=<readable JSON request file>.' );
		}
		$raw  = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- CLI reads an explicit operator-owned import request.
		$data = is_string( $raw ) ? json_decode( $raw, true ) : null;
		if ( ! is_array( $data ) || array_is_list( $data ) ) {
			return new WP_Error( 'static_site_importer_cli_request_invalid', 'Import request must be a JSON object.' );
		}
		return $data;
	}

	/**
	 * Read a site artifact JSON object from an operator-supplied file.
	 *
	 * @param string $path Site artifact path.
	 * @return array<string,mixed>|WP_Error
	 */
	private static function read_site_artifact( string $path ): array|WP_Error {
		$raw      = is_file( $path ) && is_readable( $path ) ? file_get_contents( $path ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- CLI reads an operator-supplied site artifact.
		$artifact = is_string( $raw ) ? json_decode( $raw, true ) : null;
		if ( ! is_array( $artifact ) || ( array() !== $artifact && array_is_list( $artifact ) ) ) {
			return new WP_Error( 'static_site_importer_cli_artifact_invalid', sprintf( 'The site artifact must be a readable JSON object: %s', $path ) );
		}
		return $artifact;
	}

	/**
	 * The site title a site artifact declares: `site_title`, `title`, `name`, then `provenance.title`.
	 *
	 * @param array<string,mixed> $artifact Site artifact.
	 */
	private static function site_artifact_title( array $artifact ): string {
		$provenance = isset( $artifact['provenance'] ) && is_array( $artifact['provenance'] ) ? $artifact['provenance'] : array();
		foreach ( array( $artifact['site_title'] ?? null, $artifact['title'] ?? null, $artifact['name'] ?? null, $provenance['title'] ?? null ) as $candidate ) {
			if ( is_string( $candidate ) && '' !== trim( $candidate ) ) {
				return trim( $candidate );
			}
		}
		return '';
	}

	/**
	 * Build the command options shared by URL and approved-plan imports.
	 *
	 * @param array<string,mixed> $assoc_args CLI flags.
	 * @return array<string,mixed>
	 */
	private static function import_options( array $assoc_args ): array {
		return array(
			'operation'                    => isset( $assoc_args['operation'] ) ? (string) $assoc_args['operation'] : 'apply',
			'slug'                         => isset( $assoc_args['slug'] ) ? (string) $assoc_args['slug'] : '',
			'name'                         => isset( $assoc_args['name'] ) ? (string) $assoc_args['name'] : '',
			'site_title'                   => isset( $assoc_args['site-title'] ) ? (string) $assoc_args['site-title'] : '',
			'site_tagline'                 => isset( $assoc_args['site-tagline'] ) ? (string) $assoc_args['site-tagline'] : '',
			'activate'                     => isset( $assoc_args['activate'] ),
			'overwrite'                    => isset( $assoc_args['overwrite'] ),
			'disable_smilies'              => ! isset( $assoc_args['no-disable-smilies'] ),
			'remove_default_content'       => ! isset( $assoc_args['keep-default-content'] ),
			'allow_omitted_pages'          => isset( $assoc_args['allow-omitted-pages'] ),
			'materialize_dependencies'     => ! isset( $assoc_args['skip-dependency-materialization'] ),
			'report'                       => isset( $assoc_args['report'] ) ? (string) $assoc_args['report'] : '',
			'asset_materialization_policy' => isset( $assoc_args['asset-materialization-policy'] ) ? (string) $assoc_args['asset-materialization-policy'] : '',
			'conversion'                   => isset( $assoc_args['conversion'] ) ? (string) $assoc_args['conversion'] : 'blocks',
			'theme_materialization'        => isset( $assoc_args['theme-materialization'] ) ? (string) $assoc_args['theme-materialization'] : 'block',
		);
	}

	/**
	 * Read host-owned continuation state.
	 *
	 * An absent file is a first invocation, not an error.
	 *
	 * @param string $state_path Absolute path to the state file.
	 * @return array<string,mixed>|WP_Error
	 */
	private static function read_state( string $state_path ): array|WP_Error {
		if ( ! is_file( $state_path ) ) {
			return array();
		}
		$raw = file_get_contents( $state_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads host-owned continuation state.
		if ( false === $raw || '' === trim( (string) $raw ) ) {
			return array();
		}
		$decoded = json_decode( (string) $raw, true );
		if ( ! is_array( $decoded ) || 'static-site-importer/cli-import-state/v1' !== ( $decoded['schema'] ?? null ) ) {
			return new WP_Error( 'static_site_importer_cli_import_state_invalid', 'The import state file is not a Static Site Importer continuation state.' );
		}

		return $decoded;
	}

	/**
	 * Persist host-owned continuation state.
	 *
	 * @param string              $state_path Absolute path to the state file.
	 * @param array<string,mixed> $state      State to persist.
	 * @return true|WP_Error
	 */
	private static function write_state( string $state_path, array $state ): true|WP_Error {
		$json = function_exists( 'wp_json_encode' )
			? wp_json_encode( array_merge( array( 'schema' => 'static-site-importer/cli-import-state/v1' ), $state ), JSON_UNESCAPED_SLASHES )
			: false;
		if ( false === $json ) {
			return new WP_Error( 'static_site_importer_cli_import_state_encode_failed', 'The import continuation state could not be encoded.' );
		}
		$directory = dirname( $state_path );
		if ( ! is_dir( $directory ) ) {
			return new WP_Error( 'static_site_importer_cli_import_state_directory_missing', 'The import state directory does not exist.' );
		}
		if ( false === file_put_contents( $state_path, $json ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Writes host-owned continuation state.
			return new WP_Error( 'static_site_importer_cli_import_state_write_failed', 'The import continuation state could not be written.' );
		}

		return true;
	}

	/**
	 * Advance a bounded import request to the input its next step expects.
	 *
	 * This is the continuation state transition, and it is the only place that
	 * knows it. The in-process host loop and the externally driven
	 * `--single-step --state` mode both advance through here, so a host that
	 * owns process lifetime never has to reimplement it. Callers that receive a
	 * terminal result must not call this.
	 *
	 * @param array<string,mixed> $input  Input that produced `$result`.
	 * @param array<string,mixed> $result Non-terminal step result.
	 * @return array<string,mixed> Input for the next step.
	 */
	public static function next_input( array $input, array $result ): array {
		$input = static_site_importer_cli_apply_import_id( $input, (string) ( $result['import_id'] ?? '' ) );
		if ( 'dependencies_prepared' === ( $result['continuation_reason'] ?? '' ) ) {
			$prepared                              = is_array( $result['result'] ?? null ) ? $result['result'] : array();
			$input['runtime_lifecycle_phase']      = 'resume';
			$input['runtime_lifecycle_request_id'] = (string) ( $prepared['fresh_runtime']['request_id'] ?? '' );
			$input['runtime_lifecycle_checkpoint'] = (string) ( $prepared['fresh_runtime']['lifecycle_checkpoint_id'] ?? $prepared['runtime_lifecycle_checkpoint'] ?? '' );
		}

		return $input;
	}

	/**
	 * Build the exact command that resumes a durable CLI import.
	 *
	 * @param array<string,mixed> $assoc_args CLI flags.
	 * @param string              $import_id  Opaque run ID or its placeholder.
	 * @param array<int,string>   $args       Positional arguments.
	 */
	public static function resume_command( array $assoc_args, string $import_id, array $args = array() ): string {
		$parts = array( 'wp', 'static-site-importer', 'import' );
		foreach ( array_slice( $args, 0, 1 ) as $path ) {
			$real    = realpath( (string) $path );
			$parts[] = escapeshellarg( false === $real ? (string) $path : $real );
		}
		foreach ( $assoc_args as $key => $value ) {
			/*
			 * `state` is the externally driven mode's own bookkeeping; a durable
			 * resume command carries the import id instead.
			 */
			if ( in_array( $key, array( 'import-id', 'max-steps', 'single-step', 'state' ), true ) ) {
				continue;
			}
			$parts[] = is_bool( $value ) ? ( $value ? '--' : '--no-' ) . $key : '--' . $key . '=' . escapeshellarg( (string) $value );
		}
		$parts[] = '--import-id=' . $import_id;
		return implode( ' ', $parts );
	}

	/** Consecutive continuations without any observable progress before the host stops. */
	public static function stall_limit(): int {
		return 16;
	}

	/**
	 * Identify the observable state a continuation reached.
	 *
	 * Durable runs report their phase, page progress and work counters; any
	 * change means the step advanced the import.
	 *
	 * @param array<string,mixed> $result Import step result.
	 */
	private static function progress_fingerprint( array $result ): string {
		$evidence = is_array( $result['artifact_run'] ?? null ) ? $result['artifact_run'] : array();

		return hash(
			'sha256',
			(string) wp_json_encode(
				array(
					$result['continuation_reason'] ?? null,
					$evidence['phase'] ?? null,
					$evidence['progress'] ?? null,
					$evidence['work'] ?? null,
				)
			)
		);
	}

	/**
	 * An import error for a durable run the same import can continue.
	 *
	 * @param string $code      Error code.
	 * @param string $message   Error message.
	 * @param string $import_id Opaque run ID.
	 */
	private static function resumable_error( string $code, string $message, string $import_id ): array {
		$error = static_site_importer_cli_import_error( $code, $message );
		if ( '' !== $import_id ) {
			$error['error']['data'] = array(
				'import_id' => $import_id,
				'resumable' => true,
			);
		}
		return $error;
	}

	/**
	 * Project a terminal result into the CLI receipt contract.
	 *
	 * @param array<string,mixed> $result         Terminal import result.
	 * @param int                 $steps          Number of steps run.
	 * @param string              $resume_command Command template for resuming the run.
	 * @return array<string,mixed>
	 */
	public static function receipt( array $result, int $steps, string $resume_command = '' ): array {
		if ( ! empty( $result['continuation'] ) ) {
			$result = static_site_importer_cli_import_error( 'static_site_importer_cli_nonterminal_receipt', 'A continuation is not a terminal import receipt.' );
		}
		$success = ! empty( $result['success'] ) && empty( $result['continuation'] );
		$receipt = array(
			'schema'   => 'static-site-importer/import-cli-receipt/v1',
			'status'   => $success ? 'completed' : 'failed',
			'steps'    => $steps,
			'response' => $result,
		);

		/*
		 * A failure that left a durable, resumable run names the exact command
		 * that continues it.
		 */
		$data      = is_array( $result['error']['data'] ?? null ) ? $result['error']['data'] : array();
		$import_id = (string) ( $data['import_id'] ?? '' );
		if ( ! $success && '' !== $resume_command && '' !== $import_id && true === ( $data['resumable'] ?? false ) ) {
			$receipt['resume_command'] = str_replace( '<import-id>', $import_id, $resume_command );
		}
		return $receipt;
	}

	/**
	 * Project bounded operator progress from artifact-run evidence.
	 *
	 * @param array<string,mixed> $result         Import step result.
	 * @param int                 $step           Current step number.
	 * @param float               $started_at     Run start time in seconds.
	 * @param string              $event          Progress event type.
	 * @param string              $resume_command Command template for resuming the run.
	 * @return array<string,mixed>
	 */
	public static function progress( array $result, int $step, float $started_at, string $event, string $resume_command = '' ): array {
		$evidence       = is_array( $result['artifact_run'] ?? null ) ? $result['artifact_run'] : array();
		$progress       = is_array( $evidence['progress'] ?? null ) ? $evidence['progress'] : array();
		$total          = max( 0, (int) ( $progress['total_units'] ?? $progress['page_count'] ?? 0 ) );
		$complete       = min( $total, max( 0, (int) ( $progress['completed_units'] ?? $progress['receipt_count'] ?? 0 ) ) );
		$event          = 'heartbeat' === $event ? 'heartbeat' : 'continuation';
		$resume_command = str_replace( '<import-id>', (string) ( $result['import_id'] ?? '' ), $resume_command );
		return array_filter(
			array(
				'schema'              => 'static-site-importer/import-cli-progress/v1',
				'event'               => $event,
				'import_id'           => (string) ( $result['import_id'] ?? '' ),
				'phase'               => (string) ( $evidence['phase'] ?? 'unknown' ),
				'stage'               => (string) ( $progress['stage'] ?? '' ),
				'completed_units'     => $complete,
				'total_units'         => $total,
				'elapsed_seconds'     => max( 0.0, microtime( true ) - $started_at ),
				'continuation_reason' => (string) ( $result['continuation_reason'] ?? '' ),
				'step'                => $step,
				'resume_command'      => $resume_command,
			),
			static fn ( $value ): bool => '' !== $value
		);
	}
}
