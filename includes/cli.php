<?php
/**
 * WP-CLI transport adapters.
 *
 * @package StaticSiteImporter
 */

require_once __DIR__ . '/class-static-site-importer-compile-workers.php';
require_once __DIR__ . '/class-static-site-importer-deferred-media-stage.php';
require_once __DIR__ . '/class-static-site-importer-import-command.php';
require_once __DIR__ . '/class-static-site-importer-request-bundle.php';
require_once __DIR__ . '/class-static-site-importer-theme-hygiene.php';

if ( ! function_exists( 'static_site_importer_cli_write_validation_output' ) ) {
	/**
	 * Write validation output to a file when requested, otherwise stdout.
	 *
	 * @param string $json   Validation JSON.
	 * @param string $output Output path.
	 * @return void
	 */
	function static_site_importer_cli_write_validation_output( string $json, string $output ): void {
		if ( '' === $output ) {
			WP_CLI::line( $json );
			return;
		}

		$directory = dirname( $output );
		if ( ! is_dir( $directory ) ) {
			$created = function_exists( 'wp_mkdir_p' ) ? wp_mkdir_p( $directory ) : false;
			if ( ! $created ) {
				WP_CLI::error( 'Failed to create validation output directory.' );
			}
		}

		if ( false === file_put_contents( $output, $json . "\n" ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- CLI writes operator-requested validation artifact.
			WP_CLI::error( 'Failed to write validation output file.' );
		}

		WP_CLI::line(
			(string) wp_json_encode(
				array(
					'schema' => 'static-site-importer/validation-cli-output/v1',
					'output' => $output,
				),
				JSON_UNESCAPED_SLASHES
			)
		);
	}
}

if ( ! function_exists( 'static_site_importer_cli_constrained_runtime' ) ) {
	/**
	 * Whether this runtime was started after its predecessor was killed for memory.
	 *
	 * @param bool|null $set New value, or null to read it.
	 */
	function static_site_importer_cli_constrained_runtime( ?bool $set = null ): bool {
		static $constrained = false;
		if ( null !== $set ) {
			$constrained = $set;
		}
		return $constrained;
	}
}

if ( ! function_exists( 'static_site_importer_cli_cgroup_available_bytes' ) ) {
	/** Read the current cgroup v2's remaining memory under its actual mount. */
	function static_site_importer_cli_cgroup_available_bytes(): ?int {
		$mounts = @file_get_contents( '/proc/self/mountinfo' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Optional Linux runtime probe.
		$groups = @file_get_contents( '/proc/self/cgroup' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Optional Linux runtime probe.
		if ( ! is_string( $mounts ) || ! is_string( $groups ) || ! preg_match( '/^0::(.*)$/m', $groups, $group ) ) {
			return null;
		}
		foreach ( explode( "\n", $mounts ) as $mount ) {
			if ( ! str_contains( $mount, ' - cgroup2 ' ) ) {
				continue;
			}
			$fields     = explode( ' ', $mount );
			$root       = stripcslashes( $fields[3] );
			$path       = stripcslashes( $fields[4] );
			$group_path = trim( $group[1] );
			if ( '/' !== $root && str_starts_with( $group_path, $root . '/' ) ) {
				$group_path = substr( $group_path, strlen( $root ) );
			} elseif ( $group_path === $root ) {
				$group_path = '/';
			}
			$path .= '/' . ltrim( $group_path, '/' );
			$limit = @file_get_contents( $path . '/memory.max' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Optional cgroup runtime probe.
			$used  = @file_get_contents( $path . '/memory.current' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Optional cgroup runtime probe.
			if ( is_string( $limit ) && is_string( $used ) && ctype_digit( trim( $limit ) ) && ctype_digit( trim( $used ) ) ) {
				return max( 0, (int) trim( $limit ) - (int) trim( $used ) );
			}
		}
		return null;
	}
}

if ( ! function_exists( 'static_site_importer_cli_meminfo_available_bytes' ) ) {
	/** Read host MemAvailable independently of cgroup support. */
	function static_site_importer_cli_meminfo_available_bytes(): ?int {
		$meminfo = @file_get_contents( '/proc/meminfo' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Optional Linux runtime probe.
		return is_string( $meminfo ) && preg_match( '/^MemAvailable:\s+(\d+)\s+kB$/m', $meminfo, $match ) ? (int) $match[1] * 1024 : null;
	}
}

if ( ! function_exists( 'static_site_importer_cli_direct_artifact_run_policy' ) ) {
	/**
	 * Use fanout only when this CLI runtime can launch receipt workers.
	 *
	 * A runtime that replaces one the kernel killed for memory works in the
	 * smallest unit instead: no concurrent workers, one page per batch, and a
	 * fresh runtime after every batch so no heap outlives it.
	 */
	function static_site_importer_cli_direct_artifact_run_policy( array $policy ): array {
		// Each CLI host step is a fresh runtime, so yielding after shared
		// preparation and after composition reads each checkpoint into a clean heap.
		$policy['yield_after_prepare_shared'] = true;
		$policy['yield_after_compose']        = true;
		if ( static_site_importer_cli_constrained_runtime() ) {
			$policy['compile_fanout']                 = null;
			$policy['compile_in_process_pages']       = 1;
			$policy['compile_batches_per_invocation'] = 1;
			return $policy;
		}
		if ( function_exists( 'proc_open' ) && ! empty( $_SERVER['argv'][0] ) ) {
			$cgroup                    = static_site_importer_cli_cgroup_available_bytes();
			$meminfo                   = static_site_importer_cli_meminfo_available_bytes();
			$available                 = null === $cgroup ? $meminfo : ( null === $meminfo ? $cgroup : min( $cgroup, $meminfo ) );
			$limit                     = ini_parse_quantity( (string) ini_get( 'memory_limit' ) );
			$budget                    = 0 < $limit ? $limit : 768 * 1024 * 1024;
			$reserve                   = memory_get_usage( true ) + 64 * 1024 * 1024;
			$policy['compile_memory']  = array(
				'available_bytes' => $available,
				'budget_bytes'    => $budget,
				'reserve_bytes'   => $reserve,
			);
			$policy['compile_workers'] = Static_Site_Importer_Compile_Workers::count( $available, $budget, $reserve );
			// One page per shard: the fanout keeps compile_workers shards running and
			// starts the next (largest remaining) page whenever a worker finishes, so
			// the largest page never queues small pages behind it on one worker.
			$policy['compile_shard_pages']  = 1;
			$policy['compile_fanout_pages'] = $policy['compile_workers'] * 4;
			$policy['compile_fanout']       = array( 'Static_Site_Importer_Compile_Workers', 'fanout' );
			// Receipt workers are separate processes, so the host step stays small;
			// keep compiling until the invocation deadline instead of one batch per step.
			$policy['compile_batches_per_invocation'] = 1000;
		}
		return $policy;
	}
}

if ( ! function_exists( 'static_site_importer_cli_exit_code_is_sigkill' ) ) {
	/**
	 * Did a child process end from SIGKILL, the out-of-memory killer's signal?
	 *
	 * Through a shell the status is 128 + 9; WP-CLI reports a directly signalled
	 * child by the bare signal number.
	 *
	 * @param int $return_code Exit status reported for the child.
	 */
	function static_site_importer_cli_exit_code_is_sigkill( int $return_code ): bool {
		return 137 === $return_code || 9 === $return_code;
	}
}

if ( ! function_exists( 'static_site_importer_cli_import' ) ) {
	/** Run an import with the explicit, local WP-CLI report output seam. */
	function static_site_importer_cli_import( array $input ): array {
		$report = isset( $input['report'] ) ? (string) $input['report'] : '';
		if ( ! empty( $input['_cli_constrained_runtime'] ) ) {
			static_site_importer_cli_constrained_runtime( true );
		}
		unset( $input['report'], $input['_cli_request_bundle_dir'], $input['_cli_constrained_runtime'] );
		$run_policy   = static function ( array $policy ) use ( $input ): array {
			$policy = static_site_importer_cli_direct_artifact_run_policy( $policy );
			if ( array_key_exists( 'import_deadline_seconds', $input ) ) {
				$policy['import_deadline_seconds'] = (float) $input['import_deadline_seconds'];
			}
			if ( array_key_exists( 'retain_replay', $input ) ) {
				$policy['retain_replay'] = true === $input['retain_replay'];
			}
			return $policy;
		};
		$policy_added = function_exists( 'add_filter' );
		if ( $policy_added ) {
			add_filter( 'static_site_importer_direct_artifact_run_policy', $run_policy );
		}
		try {
			return Static_Site_Importer_Canonical_Import_Service::import_with_cli_report( $input, $report );
		} finally {
			if ( $policy_added && function_exists( 'remove_filter' ) ) {
				remove_filter( 'static_site_importer_direct_artifact_run_policy', $run_policy );
			}
		}
	}
}

if ( ! function_exists( 'static_site_importer_cli_import_error' ) ) {
	/** @return array<string,mixed> */
	function static_site_importer_cli_import_error( string $code, string $message ): array {
		return array(
			'success' => false,
			'error'   => array(
				'code'    => $code,
				'message' => $message,
			),
		);
	}
}

if ( ! function_exists( 'static_site_importer_cli_capture_receipt' ) ) {
	/**
	 * The capture receipt a Blocks Engine capture directory holds, or null.
	 *
	 * @return array<string,mixed>|null
	 */
	function static_site_importer_cli_capture_receipt( string $directory ): ?array {
		$receipt_path = $directory . DIRECTORY_SEPARATOR . 'capture-receipt.json';
		if ( '' === $directory || ! is_file( $receipt_path ) || is_link( $receipt_path ) || filesize( $receipt_path ) > 32 * 1024 * 1024 ) {
			return null;
		}
		return static_site_importer_cli_decode_capture_receipt( (string) file_get_contents( $receipt_path ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- CLI reads a bounded operator-staged capture receipt.
	}
}

if ( ! function_exists( 'static_site_importer_cli_decode_capture_receipt' ) ) {
	/**
	 * Decode capture receipt JSON, or null when it is not a capture receipt.
	 *
	 * One schema rule for a capture directory and a zip of one.
	 *
	 * @param string $json Receipt JSON.
	 * @return array<string,mixed>|null
	 */
	function static_site_importer_cli_decode_capture_receipt( string $json ): ?array {
		$receipt = json_decode( $json, true );
		return is_array( $receipt ) && 'blocks-engine-capture/capture-receipt/v1' === ( $receipt['schema'] ?? null ) ? $receipt : null;
	}
}

if ( ! function_exists( 'static_site_importer_cli_apply_import_id' ) ) {
	/**
	 * Project an opaque SSI-owned import_id onto the next ability request.
	 *
	 * @param array<string,mixed> $input
	 * @return array<string,mixed>
	 */
	function static_site_importer_cli_apply_import_id( array $input, string $import_id ): array {
		if ( '' === $import_id ) {
			return $input;
		}
		$original = $input['source'] ?? $input['plan']['source'] ?? array();
		$type     = (string) ( $original['type'] ?? '' );
		$source   = array(
			'type'      => $type,
			'import_id' => $import_id,
		);
		if ( 'url' === $type ) {
			$source['url'] = (string) ( $original['url'] ?? $original['provenance']['url'] ?? '' );
		}
		$input['source'] = $source;
		return $input;
	}
}

if ( ! function_exists( 'static_site_importer_cli_decode_import_step' ) ) {
	function static_site_importer_cli_decode_import_step( string $output ): ?array {
		$lines = preg_split( '/\R/', trim( $output ) );
		if ( ! is_array( $lines ) ) {
			return null;
		}
		for ( $index = count( $lines ) - 1; $index >= 0; --$index ) {
			$decoded = json_decode( $lines[ $index ], true );
			if ( is_array( $decoded ) && ! array_is_list( $decoded ) && 'static-site-importer/import-cli-progress/v1' !== ( $decoded['schema'] ?? '' ) ) {
				return $decoded;
			}
		}
		return null;
	}
}

if ( ! function_exists( 'static_site_importer_cli_import_fresh_runtime_spec' ) ) {
	/**
	 * Describe one fresh import runtime.
	 *
	 * `command` is the WP-CLI command line for hosts that only provide
	 * WP_CLI::runcommand(). `php_args` and `args` are the same invocation as an
	 * argument vector, which static_site_importer_cli_run_import_process()
	 * passes to proc_open() without a shell, so no quoting can alter it.
	 *
	 * @return array{command:string,php_args:array<int,string>,args:array<int,string>,options:array<string,mixed>}
	 */
	function static_site_importer_cli_import_fresh_runtime_spec( string $request_path, ?string $memory_limit = null ): array {
		return array(
			'command'  => static_site_importer_cli_fresh_runtime_bootstrap( $memory_limit ) . 'static-site-importer import --single-step --request=' . escapeshellarg( $request_path ),
			'php_args' => static_site_importer_cli_fresh_runtime_php_args( $memory_limit ),
			'args'     => array( 'static-site-importer', 'import', '--single-step', '--request=' . $request_path ),
			'options'  => array(
				'launch'     => true,
				'exit_error' => false,
				'return'     => 'all',
			),
		);
	}
}

if ( ! function_exists( 'static_site_importer_cli_write_step_request' ) ) {
	/**
	 * @param array<string,mixed> $input
	 * @return string|WP_Error
	 */
	function static_site_importer_cli_write_step_request( array $input ) {
		$json = function_exists( 'wp_json_encode' ) ? wp_json_encode( $input, JSON_UNESCAPED_SLASHES ) : false;
		if ( false === $json ) {
			return new WP_Error( 'static_site_importer_cli_step_request_encode_failed', 'The import continuation request could not be encoded.' );
		}
		$temp_dir = isset( $input['_cli_request_bundle_dir'] ) && is_dir( $input['_cli_request_bundle_dir'] ) ? (string) $input['_cli_request_bundle_dir'] : sys_get_temp_dir();
		$temp     = tempnam( $temp_dir, 'ssi-import-' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_tempnam -- Writes a bounded host-owned continuation request for a fresh WP-CLI runtime.
		if ( false === $temp || false === file_put_contents( $temp, $json ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Writes a bounded host-owned continuation request for a fresh WP-CLI runtime.
			return new WP_Error( 'static_site_importer_cli_step_request_write_failed', 'The import continuation request could not be written.' );
		}
		return $temp;
	}
}

/** Drain both child pipes while forwarding the existing typed progress records. */
function static_site_importer_cli_run_import_process( array $spec ) {
	// Lightweight CLI hosts may provide only the runcommand adapter.
	// @phpstan-ignore function.alreadyNarrowedType
	if ( ! method_exists( 'WP_CLI', 'get_runner' ) || ! function_exists( 'proc_open' ) || ! is_array( $spec['args'] ?? null ) ) {
		return WP_CLI::runcommand( $spec['command'], $spec['options'] );
	}
	// An argument vector, not a command string: proc_open() then starts PHP
	// without a shell, so no argument is ever shell-escaped. On Windows,
	// escapeshellarg() replaces " % and ! with spaces, which corrupted PHP code
	// and paths passed on the command line.
	$command = array_merge( array( PHP_BINARY ), array_map( 'strval', (array) ( $spec['php_args'] ?? array() ) ), array( (string) $_SERVER['argv'][0] ) );
	// Preserve the same runtime flags as runcommand(), including --require.
	if ( function_exists( 'WP_CLI\Utils\assoc_args_to_str' ) ) {
		// @phpstan-ignore class.notFound (WP-CLI's Configurator is provided by the CLI runtime.)
		list( , , $runtime_config ) = WP_CLI::get_configurator()->parse_args( array_slice( (array) $_SERVER['argv'], 1 ) );
		foreach ( $runtime_config as $key => $value ) {
			if ( preg_match( '|^--' . preg_quote( $key, '|' ) . '=?|', $spec['command'] ) ) {
				unset( $runtime_config[ $key ] );
			}
		}
		$command = array_merge( $command, static_site_importer_cli_assoc_args_to_argv( $runtime_config ) );
	}
	$command     = array_merge( $command, array_map( 'strval', $spec['args'] ) );
	$descriptors = array(
		0 => STDIN,
		1 => array( 'pipe', 'w' ),
		2 => array( 'pipe', 'w' ),
	);
	$process     = proc_open( array_values( $command ), $descriptors, $pipes ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- Isolated CLI step with live progress.
	if ( ! is_resource( $process ) ) {
		return (object) array(
			'stdout'      => '',
			'stderr'      => 'Could not start import runtime.',
			'return_code' => 1,
		);
	}
	$output      = array(
		1 => '',
		2 => '',
	);
	$line        = '';
	$exit_status = null;
	foreach ( $pipes as $pipe ) {
		stream_set_blocking( $pipe, false );
	}
	while ( ! empty( $pipes ) ) {
		$read   = array_values( $pipes );
		$write  = null;
		$except = null;
		if ( false === stream_select( $read, $write, $except, 1 ) ) {
			break;
		}
		$status = proc_get_status( $process );
		if ( ! $status['running'] ) {
			$exit_status = $status;
			// Drain available bytes once, even when descendants retain the pipes.
			$read = array_values( $pipes );
		}
		foreach ( $read as $pipe ) {
			$index             = array_search( $pipe, $pipes, true );
			$bytes             = (string) stream_get_contents( $pipe );
			$output[ $index ] .= $bytes;
			if ( 1 === $index ) {
				$line .= $bytes;
				$end   = strpos( $line, "\n" );
				while ( false !== $end ) {
					$record = json_decode( substr( $line, 0, $end ), true );
					$line   = substr( $line, $end + 1 );
					if ( is_array( $record ) && 'static-site-importer/import-cli-progress/v1' === ( $record['schema'] ?? '' ) ) {
						$progress = array(
							'page_count'    => $record['total_units'] ?? 0,
							'receipt_count' => $record['completed_units'] ?? 0,
						);
						if ( isset( $record['stage'] ) ) {
							$progress = array_intersect_key( $record, array_flip( array( 'stage', 'completed_units', 'total_units' ) ) );
						}
						do_action(
							'static_site_importer_direct_artifact_progress',
							array(
								'import_id'    => $record['import_id'] ?? '',
								'artifact_run' => array(
									'phase'    => $record['phase'] ?? '',
									'progress' => $progress,
								),
							)
						);
					}
					$end = strpos( $line, "\n" );
				}
			}
			if ( feof( $pipe ) ) {
				fclose( $pipe ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Child pipe cleanup.
				unset( $pipes[ $index ] );
			}
		}
		if ( null !== $exit_status ) {
			break;
		}
	}
	foreach ( $pipes as $pipe ) {
		fclose( $pipe ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Child pipe cleanup.
	}
	$closed_code = proc_close( $process );
	return (object) array(
		'stdout'      => $output[1],
		'stderr'      => $output[2],
		'return_code' => null === $exit_status ? $closed_code : ( ! empty( $exit_status['signaled'] ) ? 128 + (int) $exit_status['termsig'] : (int) $exit_status['exitcode'] ),
	);
}

if ( ! function_exists( 'static_site_importer_cli_import_run_fresh_runtime_once' ) ) {
	/**
	 * Run one fresh runtime and report whether the kernel killed it.
	 *
	 * @param array<string,mixed> $input Import step request.
	 * @return array{result:array<string,mixed>,killed:bool}
	 */
	function static_site_importer_cli_import_run_fresh_runtime_once( array $input ): array {
		$path = static_site_importer_cli_write_step_request( $input );
		if ( is_wp_error( $path ) ) {
			return array(
				'result' => static_site_importer_cli_import_error( (string) $path->get_error_code(), $path->get_error_message() ),
				'killed' => false,
			);
		}
		try {
			if ( ! class_exists( 'WP_CLI' ) ) {
				return array(
					'result' => static_site_importer_cli_import_error( 'static_site_importer_cli_runtime_unavailable', 'WP-CLI is unavailable for a fresh import runtime.' ),
					'killed' => false,
				);
			}
			$spec    = static_site_importer_cli_import_fresh_runtime_spec( $path );
			$raw     = static_site_importer_cli_run_import_process( $spec );
			$stdout  = is_object( $raw ) ? (string) ( $raw->stdout ?? '' ) : ( is_string( $raw ) ? $raw : '' );
			$stderr  = is_object( $raw ) ? trim( (string) ( $raw->stderr ?? '' ) ) : '';
			$decoded = static_site_importer_cli_decode_import_step( $stdout );
			if ( ! is_array( $decoded ) ) {
				return array(
					'result' => static_site_importer_cli_import_error( 'static_site_importer_cli_step_response_invalid', static_site_importer_cli_invalid_step_message( $raw ) ),
					'killed' => is_object( $raw ) && static_site_importer_cli_exit_code_is_sigkill( (int) ( $raw->return_code ?? 0 ) ),
				);
			}
			if ( empty( $decoded['success'] ) && '' !== $stderr ) {
				WP_CLI::warning( "Fresh import runtime diagnostics:\n" . substr( $stderr, 0, 5000 ) );
			}
			return array(
				'result' => $decoded,
				'killed' => false,
			);
		} finally {
			if ( is_file( $path ) ) {
				unlink( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Removes the host-owned continuation request after the fresh runtime returns.
			}
		}
	}
}

if ( ! function_exists( 'static_site_importer_cli_import_oom_error' ) ) {
	/**
	 * The terminal failure for a fresh runtime the kernel killed for memory.
	 *
	 * @param array<string,mixed> $input Import step request that was killed.
	 * @return array<string,mixed>
	 */
	function static_site_importer_cli_import_oom_error( array $input, bool $mutating = false ): array {
		$error     = static_site_importer_cli_import_error(
			'static_site_importer_cli_import_runtime_out_of_memory',
			$mutating
				? 'The import ran out of memory: a fresh import runtime was killed by signal 9 (out of memory) while it was changing WordPress. That step is never repeated automatically; rerun the import with more memory available to it.'
				: 'The import ran out of memory: a fresh import runtime was killed by signal 9 (out of memory) again after the import continued from its last durable checkpoint with smaller units. Rerun with more memory available to the import, or import fewer pages at a time.'
		);
		$import_id = (string) ( $input['source']['import_id'] ?? '' );
		if ( '' !== $import_id ) {
			$error['error']['data'] = array(
				'import_id' => $import_id,
				'resumable' => ! $mutating,
			);
		}
		return $error;
	}
}

if ( ! function_exists( 'static_site_importer_cli_import_run_fresh_runtime' ) ) {
	/**
	 * Run one import step in a fresh runtime, recovering once from a memory kill.
	 *
	 * SIGKILL of a fresh runtime is the kernel's out-of-memory killer. Everything
	 * the runtime finished is already a durable checkpoint, so the step is
	 * repeated once with the smallest units and every later step of this import
	 * keeps them. A kill after that is final and reported as out of memory.
	 *
	 * @param array<string,mixed> $input Import step request.
	 * @return array<string,mixed>
	 */
	function static_site_importer_cli_import_run_fresh_runtime( array $input ): array {
		$constrained = static_site_importer_cli_constrained_runtime();
		$attempt     = static_site_importer_cli_import_run_fresh_runtime_once( $constrained ? array_merge( $input, array( '_cli_constrained_runtime' => true ) ) : $input );
		if ( ! $attempt['killed'] ) {
			return $attempt['result'];
		}
		if ( $constrained ) {
			return static_site_importer_cli_import_oom_error( $input );
		}
		static_site_importer_cli_constrained_runtime( true );
		if ( class_exists( 'WP_CLI' ) ) {
			WP_CLI::warning( 'A fresh import runtime was killed by signal 9 (likely out of memory); continuing once from the last durable checkpoint with smaller units.' );
		}
		$retry = static_site_importer_cli_import_run_fresh_runtime_once( array_merge( $input, array( '_cli_constrained_runtime' => true ) ) );
		if ( $retry['killed'] ) {
			return static_site_importer_cli_import_oom_error( $input );
		}
		$code = (string) ( $retry['result']['error']['code'] ?? '' );
		// A materialization the killed runtime had already claimed is never repeated,
		// so its retry can only report that the claim exists; the cause is the kill.
		if ( in_array( $code, array( 'static_site_importer_direct_artifact_materialization_ambiguous', 'static_site_importer_direct_artifact_lifecycle_preparation_ambiguous' ), true ) ) {
			return static_site_importer_cli_import_oom_error( $input, true );
		}
		return $retry['result'];
	}
}

if ( ! function_exists( 'static_site_importer_cli_import_command' ) ) {
	/** Canonical host command for static-site-importer/import: `import <path>` with host facts, or `--request`, `--url` or `--plan`. */
	function static_site_importer_cli_import_command( array $args, array $assoc_args ): void {
		$receipt_path = isset( $assoc_args['receipt'] ) ? (string) $assoc_args['receipt'] : '';
		$input        = Static_Site_Importer_Import_Command::resolve_input( $args, $assoc_args );
		$input        = Static_Site_Importer_Import_Command::prepare_request( $input, $assoc_args );
		if ( is_wp_error( $input ) ) {
			Static_Site_Importer_Import_Command::emit_input_error( $input, $receipt_path );
			return;
		}
		if ( isset( $assoc_args['single-step'] ) ) {
			Static_Site_Importer_Import_Command::run_and_emit_step( $input, $assoc_args );
			return;
		}
		$max_steps      = isset( $assoc_args['max-steps'] ) ? (int) $assoc_args['max-steps'] : 0;
		$resume_command = Static_Site_Importer_Import_Command::resume_command( $assoc_args, '<import-id>', $args );
		$receipt        = Static_Site_Importer_Import_Command::run_host(
			$input,
			null,
			$max_steps,
			array( 'Static_Site_Importer_Import_Command', 'emit_progress' ),
			$resume_command
		);
		Static_Site_Importer_Import_Command::emit_receipt( $receipt, $receipt_path );
	}
}

if ( defined( 'WP_CLI' ) && class_exists( 'WP_CLI' ) ) {
	WP_CLI::add_command(
		'static-site-importer materialize-wordpress-site-plan',
		static function ( array $args, array $assoc_args ): void {
			unset( $args );
			$input = isset( $assoc_args['plan'] ) ? file_get_contents( (string) $assoc_args['plan'] ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- CLI reads an operator-supplied canonical plan.
			$plan  = is_string( $input ) ? json_decode( $input, true ) : null;
			if ( ! is_array( $plan ) || empty( $assoc_args['slug'] ) ) {
				WP_CLI::error( 'Provide --plan=<canonical-plan.json> and --slug=<theme-slug>.' );
			}
			$receipt = Static_Site_Importer_Canonical_Import_Service::materialize_wordpress_site_plan(
				array(
					'plan'                   => $plan,
					'slug'                   => (string) $assoc_args['slug'],
					'activate'               => isset( $assoc_args['activate'] ),
					'site_title'             => isset( $assoc_args['site-title'] ) ? (string) $assoc_args['site-title'] : '',
					'site_tagline'           => isset( $assoc_args['site-tagline'] ) ? (string) $assoc_args['site-tagline'] : '',
					'overwrite'              => isset( $assoc_args['overwrite'] ),
					'disable_smilies'        => ! isset( $assoc_args['no-disable-smilies'] ),
					'remove_default_content' => ! isset( $assoc_args['keep-default-content'] ),
				)
			);
			WP_CLI::line( (string) wp_json_encode( $receipt, JSON_UNESCAPED_SLASHES ) );
			if ( 'completed' !== $receipt['status'] ) {
				WP_CLI::halt( 1 );
			}
		}
	);

	WP_CLI::add_command( 'static-site-importer import', 'static_site_importer_cli_import_command' );
	WP_CLI::add_command(
		'static-site-importer media',
		static function ( array $args, array $assoc_args ): void {
			$result = Static_Site_Importer_Deferred_Media_Stage::run(
				array(
					'ref'   => $args[0] ?? '',
					'batch' => $assoc_args['batch'] ?? 20,
				)
			);
			if ( is_wp_error( $result ) ) {
				WP_CLI::error( $result->get_error_message() );
			}
			WP_CLI::line( (string) wp_json_encode( array( 'media' => $result ), JSON_UNESCAPED_SLASHES ) );
		}
	);

	WP_CLI::add_command(
		'static-site-importer recompose',
		static function ( array $args, array $assoc_args ): void {
			$result = Static_Site_Importer_Direct_Artifact_Import::recompose( (string) ( $assoc_args['import-id'] ?? '' ), (string) ( $assoc_args['output'] ?? '' ) );
			if ( is_wp_error( $result ) ) {
				WP_CLI::error( $result->get_error_code() . ': ' . $result->get_error_message() );
				return;
			}
			WP_CLI::line( (string) wp_json_encode( $result, JSON_UNESCAPED_SLASHES ) );
		}
	);

	WP_CLI::add_command(
		'static-site-importer project-layout',
		static function ( array $args, array $assoc_args ): void {
			unset( $args );
			$page_id    = isset( $assoc_args['page'] ) ? (int) $assoc_args['page'] : 0;
			$placement  = isset( $assoc_args['placement'] ) ? (string) $assoc_args['placement'] : '';
			$adapter_id = isset( $assoc_args['adapter'] ) ? (string) $assoc_args['adapter'] : '';
			$dry_run    = isset( $assoc_args['dry-run'] );

			$page = $page_id > 0 ? get_post( $page_id ) : null;
			if ( ! $page instanceof WP_Post ) {
				WP_CLI::error( 'Provide --page=<id> of an existing page to project.' );
			}
			// One placement model per section; several sections apply in order.
			$models = array();
			foreach ( array_filter( array_map( 'trim', explode( ',', $placement ) ) ) as $file ) {
				$raw        = is_file( $file ) && is_readable( $file ) && ! is_link( $file ) ? file_get_contents( $file ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- CLI reads operator-supplied placement models.
				$model_data = is_string( $raw ) ? json_decode( $raw, true ) : null;
				$model      = Static_Site_Importer_Layout_Placement_Model::validated( $model_data );
				if ( is_wp_error( $model ) ) {
					WP_CLI::error( 'Placement model ' . $file . ' failed validation: ' . (string) wp_json_encode( $model->get_error_data(), JSON_UNESCAPED_SLASHES ) );
					return;
				}
				$models[ $file ] = $model;
			}
			if ( array() === $models ) {
				WP_CLI::error( 'Provide --placement=<file>[,<file>...] with at least one placement model.' );
			}

			$adapters = Static_Site_Importer_Layout_Adapter_Registry::adapters();
			$adapter  = '' !== $adapter_id ? ( $adapters[ $adapter_id ] ?? null ) : Static_Site_Importer_Layout_Adapter_Registry::layout_adapter();
			if ( null === $adapter ) {
				WP_CLI::error( 'Provide --adapter=<none|core-grid|canvas> matching a registered layout adapter.' );
			}
			if ( 'none' !== $adapter->id() && ! Static_Site_Importer_Layout_Adapter_Registry::dependencies_available( $adapter ) ) {
				$missing = array_keys( array_filter( Static_Site_Importer_Layout_Adapter_Registry::dependency_rows( $adapter ), static fn( array $row ): bool => empty( $row['active'] ) ) );
				WP_CLI::error( 'The ' . $adapter->id() . ' layout adapter requires unregistered block types: ' . implode( ', ', $missing ) . '.' );
			}

			// Every projection starts from the original content, so switching
			// adapters (or back to none) never compounds earlier projections.
			$snapshot = (string) get_post_meta( $page_id, Static_Site_Importer_Layout_Projector::ORIGINAL_CONTENT_META_KEY, true );
			$current  = (string) $page->post_content;
			$original = '' !== $snapshot ? $snapshot : $current;

			$markup   = $original;
			$sections = array();
			$applied  = 0;
			foreach ( $models as $file => $model ) {
				$projection = Static_Site_Importer_Layout_Projector::project( $markup, $model, $adapter );
				$markup     = (string) $projection['markup'];
				$applied   += $projection['applied'] ? 1 : 0;
				$sections[] = array(
					'placement' => $file,
					'host'      => (string) ( $model['host']['path'] ?? '' ),
					'applied'   => (bool) $projection['applied'],
					'placed'    => (int) $projection['placed'],
					'reason'    => (string) $projection['reason'],
					'losses'    => $projection['losses'],
				);
			}
			$receipt = array(
				'schema'          => 'static-site-importer/layout-projection-receipt/v1',
				'page'            => $page_id,
				'adapter'         => $adapter->id(),
				'applied'         => $applied > 0,
				'dry_run'         => $dry_run,
				'sections'        => $sections,
				'restored'        => false,
				'snapshot_stored' => false,
				'content_sha'     => array(
					'before' => hash( 'sha256', $original ),
					'after'  => hash( 'sha256', $markup ),
				),
			);

			if ( 0 === $applied ) {
				WP_CLI::line( (string) wp_json_encode( $receipt, JSON_UNESCAPED_SLASHES ) );
				WP_CLI::halt( 1 );
			}

			if ( ! $dry_run ) {
				if ( 'none' === $adapter->id() ) {
					if ( '' !== $snapshot ) {
						$updated = wp_update_post( wp_slash( array(
							'ID'           => $page_id,
							'post_content' => $original,
						) ), true );
						if ( is_wp_error( $updated ) ) {
							WP_CLI::error( 'Layout restore failed: ' . $updated->get_error_message() );
						}
						delete_post_meta( $page_id, Static_Site_Importer_Layout_Projector::ORIGINAL_CONTENT_META_KEY );
						$receipt['restored'] = true;
					}
				} else {
					if ( '' === $snapshot ) {
						if ( false === update_post_meta( $page_id, Static_Site_Importer_Layout_Projector::ORIGINAL_CONTENT_META_KEY, wp_slash( $current ) ) ) {
							WP_CLI::error( 'Layout projection failed to store its original-content snapshot.' );
						}
						$receipt['snapshot_stored'] = true;
					}
					$updated = wp_update_post( wp_slash( array(
						'ID'           => $page_id,
						'post_content' => $markup,
					) ), true );
					if ( is_wp_error( $updated ) ) {
						WP_CLI::error( 'Layout projection failed to write the page: ' . $updated->get_error_message() );
					}
				}
			}

			WP_CLI::line( (string) wp_json_encode( $receipt, JSON_UNESCAPED_SLASHES ) );
		}
	);

	WP_CLI::add_command(
		'static-site-importer compile-artifact-pages',
		static function ( array $args, array $assoc_args ): void {
			unset( $args );
			$import_id = (string) ( $assoc_args['import-id'] ?? '' );
			$decoded   = rawurldecode( (string) ( $assoc_args['pages'] ?? '' ) );
			$page_ids  = json_decode( $decoded, true );
			if ( ! is_array( $page_ids ) || ! array_is_list( $page_ids ) ) {
				WP_CLI::error( 'Compile workers require a valid --import-id and encoded --pages shard.' );
			}
			$result = Static_Site_Importer_Direct_Artifact_Import::compile_worker( $import_id, $page_ids );
			if ( is_wp_error( $result ) ) {
				WP_CLI::line( (string) wp_json_encode( array( 'peak_memory_bytes' => memory_get_peak_usage( true ) ) ) );
				WP_CLI::error( $result->get_error_message() );
			}
			WP_CLI::line( (string) wp_json_encode( $result, JSON_UNESCAPED_SLASHES ) );
		}
	);

	WP_CLI::add_command(
		'static-site-importer plan-artifact-dependencies',
		static function ( array $args, array $assoc_args ): void {
			unset( $args );
			$input = static_site_importer_cli_artifact_input( $assoc_args );
			if ( is_wp_error( $input ) ) {
				WP_CLI::error( $input->get_error_message() );
			}
			if ( isset( $assoc_args['retain-compile-checkpoint'] ) ) {
				$input['retain_compile_checkpoint'] = true;
			}
			$result = Static_Site_Importer_Validation_Runtime::plan_artifact_dependencies( $input );
			if ( is_wp_error( $result ) ) {
				WP_CLI::error( $result->get_error_message() );
			}
			$json = wp_json_encode( $result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
			if ( false === $json ) {
				WP_CLI::error( 'Failed to encode dependency plan.' );
			}
			if ( ! empty( $assoc_args['output'] ) && false === file_put_contents( (string) $assoc_args['output'], $json . "\n" ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- CLI writes an explicit host handoff artifact.
				WP_CLI::error( 'Failed to write dependency plan output.' );
			}
			WP_CLI::line( (string) $json );
		}
	);

	WP_CLI::add_command(
		'static-site-importer prepare-artifact-dependencies',
		static function ( array $args, array $assoc_args ): void {
			unset( $args );
			$input = static_site_importer_cli_artifact_input( $assoc_args );
			if ( is_wp_error( $input ) ) {
				WP_CLI::error( $input->get_error_message() );
			}
			if ( ! empty( $assoc_args['dependency-plan'] ) ) {
				$plan_json = file_get_contents( (string) $assoc_args['dependency-plan'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- CLI reads a declared lifecycle handoff.
				$plan      = json_decode( false === $plan_json ? '' : $plan_json, true );
				if ( ! is_array( $plan ) || 'static-site-importer/runtime-dependency-plan/v1' !== ( $plan['schema'] ?? '' ) || ! is_array( $plan['entries'] ?? null ) ) {
					WP_CLI::error( 'Dependency preparation requires a valid dependency plan.' );
				}
				if ( isset( $plan['compile_checkpoint'] ) ) {
					if ( array() !== $plan['entries'] || ! is_string( $plan['compile_checkpoint'] ) || ! preg_match( '/^[a-f0-9]{32}$/', $plan['compile_checkpoint'] ) ) {
						WP_CLI::error( 'Dependency plan carries an invalid compile checkpoint.' );
					}
					$input['plan_checkpoint'] = $plan['compile_checkpoint'];
				}
			}
			$result = Static_Site_Importer_Validation_Runtime::prepare_artifact_dependencies( $input );
			if ( is_wp_error( $result ) ) {
				WP_CLI::error( $result->get_error_message() );
			}
			/** @var array<string,mixed> $result */
			$artifact_digest = Static_Site_Importer_Validation_Runtime::lifecycle_artifact_digest_from_file( (string) ( $assoc_args['artifact'] ?? '' ) );
			if ( is_wp_error( $artifact_digest ) ) {
				WP_CLI::error( $artifact_digest->get_error_message() );
			}
			$result['artifact_digest'] = $artifact_digest;
			$json                      = wp_json_encode( $result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
			if ( false === $json ) {
				WP_CLI::error( 'Failed to encode dependency preparation receipt.' );
			}
			if ( empty( $assoc_args['receipt'] ) || false === file_put_contents( (string) $assoc_args['receipt'], $json . "\n" ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- CLI writes its explicit lifecycle handoff receipt.
				WP_CLI::error( 'Dependency preparation requires a writable --receipt path.' );
			}
			WP_CLI::line( (string) $json );
		}
	);

	WP_CLI::add_command(
		'static-site-importer validate-artifact',
		static function ( array $args, array $assoc_args ): void {
			unset( $args );
			$halt_on_failure = ! isset( $assoc_args['allow-failure'] ) && false !== ( $assoc_args['error-on-fail'] ?? true ) && ! isset( $assoc_args['no-error-on-fail'] );
			$format          = isset( $assoc_args['format'] ) ? (string) $assoc_args['format'] : 'full';
			if ( ! in_array( $format, array( 'full', 'fixture-matrix' ), true ) ) {
				WP_CLI::error( 'The --format value must be full or fixture-matrix.' );
			}

			$input = array(
				'slug'                                 => isset( $assoc_args['slug'] ) ? (string) $assoc_args['slug'] : '',
				'name'                                 => isset( $assoc_args['name'] ) ? (string) $assoc_args['name'] : '',
				'activate'                             => ! isset( $assoc_args['no-activate'] ),
				'overwrite'                            => ! isset( $assoc_args['no-overwrite'] ),
				'allow_omitted_pages'                  => isset( $assoc_args['allow-omitted-pages'] ),
				'require_proven_dynamic_client_assets' => ! isset( $assoc_args['allow-unproven-dynamic-client-assets'] ),
			);
			$input = static_site_importer_cli_apply_client_script_args( $input + Static_Site_Importer_Import_Command::provider_waiver_options( $assoc_args ), $assoc_args );
			if ( isset( $assoc_args['host-staged-dependencies'] ) ) {
				$input['materialize_dependencies'] = false;
			}
			$output = isset( $assoc_args['output'] ) ? (string) $assoc_args['output'] : '';

			if ( isset( $assoc_args['artifact'] ) ) {
				$artifact_json = file_get_contents( (string) $assoc_args['artifact'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- CLI reads an operator-provided artifact file.
				$artifact      = json_decode( false === $artifact_json ? '' : $artifact_json, true );
				if ( ! is_array( $artifact ) ) {
					WP_CLI::error( 'The --artifact file must contain a JSON object.' );
				}

				$input['artifact'] = $artifact;
			}
			if ( isset( $assoc_args['lifecycle-receipt'] ) ) {
				$receipt_json  = file_get_contents( (string) $assoc_args['lifecycle-receipt'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- CLI reads its explicit lifecycle handoff receipt.
				$receipt       = json_decode( false === $receipt_json ? '' : $receipt_json, true );
				$artifact_path = isset( $assoc_args['artifact'] ) ? (string) $assoc_args['artifact'] : '';
				if ( ! is_array( $receipt ) || 'static-site-importer/runtime-lifecycle-receipt/v1' !== ( $receipt['schema'] ?? '' ) || 'dependencies_prepared' !== ( $receipt['status'] ?? '' ) || ! isset( $input['artifact'] ) || ! Static_Site_Importer_Validation_Runtime::lifecycle_receipt_matches_artifact( $receipt, $artifact_path, $input['artifact'] ) ) {
					WP_CLI::error( 'The --lifecycle-receipt must be a completed receipt for this exact artifact.' );
				}
				$input['runtime_lifecycle_phase']      = 'resume';
				$input['runtime_lifecycle_request_id'] = (string) ( $receipt['fresh_runtime']['request_id'] ?? '' );
				$input['runtime_lifecycle_checkpoint'] = (string) ( $receipt['fresh_runtime']['lifecycle_checkpoint_id'] ?? $receipt['runtime_lifecycle_checkpoint'] ?? '' );
			}

			if ( isset( $assoc_args['generated-theme-ref'] ) ) {
				$input['generated_theme_ref'] = array( 'artifact_ref' => (string) $assoc_args['generated-theme-ref'] );
			}

			if ( isset( $assoc_args['theme-archive-ref'] ) ) {
				$input['theme_archive_ref'] = array( 'artifact_ref' => (string) $assoc_args['theme-archive-ref'] );
			}
			$sidecar_contract = static_site_importer_cli_materialization_sidecar_contract( $assoc_args );
			if ( is_wp_error( $sidecar_contract ) ) {
				WP_CLI::error( $sidecar_contract->get_error_message(), 1 );
			}

			$result = Static_Site_Importer_Validation_Runtime::validate_artifact( $input, '', (string) ( $assoc_args['artifact-dir'] ?? '' ) );
			if ( is_wp_error( $result ) ) {
				$error_result = Static_Site_Importer_Validation_Runtime::error_result_from_wp_error( $result, $input );
				if ( 'fixture-matrix' === $format ) {
					$error_result = Static_Site_Importer_Validation_Runtime::fixture_matrix_result( $error_result );
				}
				if ( true === $sidecar_contract ) {
					$sidecar_result = static_site_importer_cli_write_materialization_sidecar( $error_result, $assoc_args );
					if ( is_wp_error( $sidecar_result ) ) {
						WP_CLI::error( $sidecar_result->get_error_message(), 1 );
					}
				}
				$json = wp_json_encode( $error_result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
				if ( false === $json ) {
					WP_CLI::error( $result->get_error_message() );
				}

				static_site_importer_cli_write_validation_output( (string) $json, $output );
				if ( $halt_on_failure ) {
					WP_CLI::halt( 1 );
				}

				return;
			}

			if ( true === $sidecar_contract ) {
				$sidecar_result = static_site_importer_cli_write_materialization_sidecar( $result, $assoc_args );
				if ( is_wp_error( $sidecar_result ) ) {
					WP_CLI::error( $sidecar_result->get_error_message(), 1 );
				}
			}
			if ( 'fixture-matrix' === $format ) {
				$result = Static_Site_Importer_Validation_Runtime::fixture_matrix_result( $result );
			}
			$json = wp_json_encode( $result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
			if ( false === $json ) {
				WP_CLI::error( 'Failed to encode validation result.' );
				return;
			}

			static_site_importer_cli_write_validation_output( $json, $output );
			if ( $halt_on_failure && empty( $result['success'] ) ) {
				WP_CLI::halt( 1 );
			}
		}
	);

	WP_CLI::add_command(
		'static-site-importer coverage',
		/**
		 * Print what this runtime can materialize natively, before an import.
		 *
		 * A caller deciding whether to spend an import on a source needs this
		 * ahead of the import. The declaration describes this runtime only.
		 */
		static function ( array $args, array $assoc_args ): void {
			unset( $args );
			$coverage = Static_Site_Importer_Materialization_Coverage::declare_coverage();
			$json     = wp_json_encode( $coverage, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
			if ( false === $json ) {
				WP_CLI::error( 'Failed to encode materialization coverage.' );
				return;
			}
			if ( ! empty( $assoc_args['output'] ) && false === file_put_contents( (string) $assoc_args['output'], $json . "\n" ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- CLI writes an explicit host handoff artifact.
				WP_CLI::error( 'Failed to write materialization coverage output.' );
				return;
			}
			WP_CLI::line( (string) $json );
		}
	);

	WP_CLI::add_command(
		'static-site-importer figma-diagnostics',
		static function ( array $args, array $assoc_args ): void {
			unset( $args );

			if ( empty( $assoc_args['input'] ) ) {
				WP_CLI::error( 'Provide a Figma request JSON file with --input=<path>.' );
				return;
			}

			$input_json = file_get_contents( (string) $assoc_args['input'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- CLI reads an operator-provided request file.
			$input      = json_decode( false === $input_json ? '' : $input_json, true );
			if ( ! is_array( $input ) ) {
				WP_CLI::error( 'The --input file must contain a JSON object.' );
				return;
			}

			$result = Static_Site_Importer_Figma_Import::diagnostics_report( $input );
			if ( is_wp_error( $result ) ) {
				WP_CLI::error( $result->get_error_message() );
				return;
			}

			$json = wp_json_encode( $result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
			if ( false === $json ) {
				WP_CLI::error( 'Failed to encode Figma diagnostics result.' );
				return;
			}

			WP_CLI::line( $json );
		}
	);
}

/** Build the common artifact input for lifecycle commands without provider setup. */
function static_site_importer_cli_artifact_input( array $assoc_args ) {
	if ( empty( $assoc_args['artifact'] ) ) {
		return new WP_Error( 'static_site_importer_cli_artifact_missing', 'Provide an artifact JSON file with --artifact.' );
	}
	$artifact_json = file_get_contents( (string) $assoc_args['artifact'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- CLI reads an operator-provided artifact file.
	$artifact      = json_decode( false === $artifact_json ? '' : $artifact_json, true );
	if ( ! is_array( $artifact ) ) {
		return new WP_Error( 'static_site_importer_cli_artifact_invalid', 'The --artifact file must contain a JSON object.' );
	}
	return static_site_importer_cli_apply_client_script_args(
		array(
			'artifact'  => $artifact,
			'slug'      => isset( $assoc_args['slug'] ) ? (string) $assoc_args['slug'] : '',
			'name'      => isset( $assoc_args['name'] ) ? (string) $assoc_args['name'] : '',
			'activate'  => ! isset( $assoc_args['no-activate'] ),
			'overwrite' => ! isset( $assoc_args['no-overwrite'] ),
		) + Static_Site_Importer_Import_Command::provider_waiver_options( $assoc_args ),
		$assoc_args
	);
}

/** Apply the explicit isolated-preview script policy shared by artifact lifecycle commands. */
function static_site_importer_cli_apply_client_script_args( array $input, array $assoc_args ): array {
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
 * A sidecar is an opt-in CLI contract. Legacy validate-artifact callers retain
 * their prior result and exit behavior; partial receipt identities fail early.
 *
 * @param array<string,mixed> $args CLI arguments.
 * @return bool|WP_Error True when required, false when absent.
 */
function static_site_importer_cli_materialization_sidecar_contract( array $args ) {
	$keys    = array( 'receipt-sidecar', 'receipt-run-id', 'receipt-step-id', 'receipt-attempt-id' );
	$present = array_filter( $keys, static fn( string $key ): bool => array_key_exists( $key, $args ) );
	if ( empty( $present ) ) {
		return false;
	}
	if ( count( $present ) !== count( $keys ) ) {
		return new WP_Error( 'static_site_importer_sidecar_contract_partial', 'Materialization sidecar requires --receipt-sidecar, --receipt-run-id, --receipt-step-id, and --receipt-attempt-id together.' );
	}
	return true;
}

/**
 * Persist compact matrix evidence before verbose WP-CLI output can be truncated.
 *
 * @param array<string,mixed> $result Validation result.
 * @param array<string,mixed> $args CLI arguments.
 */
function static_site_importer_cli_write_materialization_sidecar( array $result, array $args ) {
	$path       = isset( $args['receipt-sidecar'] ) ? (string) $args['receipt-sidecar'] : '';
	$fixture_id = isset( $result['fixture_id'] ) ? (string) $result['fixture_id'] : ( isset( $args['slug'] ) ? (string) $args['slug'] : '' );
	$run_id     = isset( $args['receipt-run-id'] ) ? (string) $args['receipt-run-id'] : '';
	$step_id    = isset( $args['receipt-step-id'] ) ? (string) $args['receipt-step-id'] : '';
	$attempt_id = isset( $args['receipt-attempt-id'] ) ? (string) $args['receipt-attempt-id'] : '';
	if ( '' === $path || ! static_site_importer_cli_sidecar_token( $fixture_id, 80 ) || ! static_site_importer_cli_sidecar_token( $run_id, 160 ) || 'import' !== $step_id || ! static_site_importer_cli_sidecar_token( $attempt_id, 80 ) ) {
		return new WP_Error( 'static_site_importer_sidecar_identity_invalid', 'Required materialization sidecar identity is missing or invalid.' );
	}
	$artifact_path = isset( $args['artifact'] ) ? (string) $args['artifact'] : '';
	$artifact_hash = is_readable( $artifact_path ) ? hash_file( 'sha256', $artifact_path ) : '';
	if ( ! is_string( $artifact_hash ) || ! preg_match( '/^[a-f0-9]{64}$/', $artifact_hash ) ) {
		return new WP_Error( 'static_site_importer_sidecar_artifact_hash_missing', 'Required materialization sidecar artifact hash could not be calculated.' );
	}
	$receipt                   = isset( $result['materialization_receipt'] ) && is_array( $result['materialization_receipt'] ) ? $result['materialization_receipt'] : array();
	$completed                 = isset( $receipt['completed'] ) && is_array( $receipt['completed'] ) ? $receipt['completed'] : array();
	$is_completed              = 'static-site-importer/materialization-receipt/v2' === ( $receipt['schema'] ?? '' ) && 'completed' === ( $receipt['status'] ?? '' ) && is_array( $receipt['plan_identity'] ?? null ) && is_string( $receipt['plan_identity']['schema'] ?? null ) && is_string( $receipt['plan_identity']['hash'] ?? null ) && preg_match( '/^[a-f0-9]{64}$/', $receipt['plan_identity']['hash'] ) && isset( $completed['pages'], $completed['files'] ) && is_array( $completed['pages'] ) && is_array( $completed['files'] );
	$summary                   = $is_completed ? static_site_importer_cli_materialization_summary( $receipt, $result ) : static_site_importer_cli_failed_materialization_summary( $result );
	$documents                 = $is_completed ? static_site_importer_cli_materialized_documents( $completed['pages'] ) : array(
		'rows'      => array(),
		'truncated' => false,
		'total'     => 0,
	);
	$sidecar                   = array(
		'schema'              => 'static-site-importer/materialization-runtime-sidecar/v2',
		'fixture_id'          => $fixture_id,
		'run_id'              => $run_id,
		'step_id'             => $step_id,
		'attempt_id'          => $attempt_id,
		'artifact_sha256'     => $artifact_hash,
		'provenance'          => array(
			'provider'        => (string) ( $result['runtime']['provider'] ?? 'static-site-importer/current-runtime' ),
			'provider_status' => $is_completed ? 'completed' : 'failed',
		),
		'durability'          => array(
			'file_fsync'      => function_exists( 'fsync' ) ? 'available' : 'unavailable',
			'directory_fsync' => function_exists( 'fsync' ) ? 'attempted' : 'unavailable',
		),
		'receipt'             => $summary,
		'command_result'      => array(
			'status'     => $is_completed ? 'completed' : 'failed',
			'success'    => $is_completed,
			'error_code' => $is_completed ? '' : static_site_importer_cli_sidecar_token_value( $result['error']['code'] ?? $result['code'] ?? 'import_failed', 80 ),
			'error_hash' => hash( 'sha256', (string) wp_json_encode( $result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) ),
		),
		'front_page_options'  => array(
			'show_on_front' => static_site_importer_cli_sidecar_token_value( get_option( 'show_on_front' ), 20 ),
			'page_on_front' => min( 10000000, max( 0, (int) get_option( 'page_on_front' ) ) ),
		),
		'documents'           => $documents['rows'],
		'documents_truncated' => $documents['truncated'],
		'documents_total'     => $documents['total'],
	);
	$sidecar['content_sha256'] = hash( 'sha256', (string) wp_json_encode( $sidecar, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
	$json                      = wp_json_encode( $sidecar, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
	if ( false === $json || strlen( $json ) > 32768 ) {
		return new WP_Error( 'static_site_importer_sidecar_too_large', 'Required materialization sidecar exceeds its 32 KiB bound.' );
	}
	$directory = dirname( $path );
	if ( ! wp_mkdir_p( $directory ) ) {
		return new WP_Error( 'static_site_importer_sidecar_directory_failed', 'Required materialization sidecar directory could not be created.' );
	}
	$temp = tempnam( $directory, '.ssi-sidecar-' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_tempnam -- same-directory temporary file is required for atomic rename.
	if ( false === $temp ) {
		return new WP_Error( 'static_site_importer_sidecar_temp_failed', 'Required materialization sidecar temporary file could not be created.' );
	}
	$handle = fopen( $temp, 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- explicit CLI artifact publication.
	try {
		$bytes = strlen( $json ) + 1;
		if ( false === $handle || fwrite( $handle, $json . "\n" ) !== $bytes || ! fflush( $handle ) || ( function_exists( 'fsync' ) && ! fsync( $handle ) ) || ! fclose( $handle ) || ! rename( $temp, $path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite,WordPress.WP.AlternativeFunctions.file_system_operations_fclose,WordPress.WP.AlternativeFunctions.rename_rename -- atomic same-directory publication.
			if ( is_resource( $handle ) ) {
				fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- cleanup after failed atomic publish.
			}
			return new WP_Error( 'static_site_importer_sidecar_persist_failed', 'Required materialization sidecar could not be atomically persisted.' );
		}
		static_site_importer_cli_fsync_directory( $directory );
	} finally {
		if ( file_exists( $temp ) ) {
			unlink( $temp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- removes only this bounded temporary sidecar.
		}
	}
	return true;
}

/**
 * Project materialized posts to bounded source, route, and content identities for matrix joins.
 *
 * @param array<string,mixed> $pages Materialization receipt source-path to post-id map.
 * @return array{rows:array<int,array<string,mixed>>,truncated:bool,total:int}
 */
function static_site_importer_cli_materialized_documents( array $pages ): array {
	$rows     = array();
	$max_rows = 25;
	$total    = 0;
	foreach ( $pages as $source_path => $post_id ) {
		$post = get_post( (int) $post_id );
		if ( ! $post instanceof WP_Post ) {
			continue;
		}
		$permalink   = get_permalink( $post );
		$source_path = static_site_importer_cli_sidecar_lineage_value( $source_path );
		$route       = static_site_importer_cli_sidecar_route_value( wp_parse_url( (string) $permalink, PHP_URL_PATH ) );
		if ( '' === $source_path || '' === $route ) {
			continue;
		}
		++$total;
		if ( count( $rows ) >= $max_rows ) {
			continue;
		}
		$rows[] = array(
			'source_path'               => $source_path,
			'route'                     => $route,
			'post_id'                   => (string) $post->ID,
			'post_type'                 => (string) $post->post_type,
			'post_slug'                 => (string) $post->post_name,
			'serialized_content_sha256' => hash( 'sha256', (string) $post->post_content ),
		);
	}

	return array(
		'rows'      => $rows,
		'truncated' => $total > count( $rows ),
		'total'     => $total,
	);
}

/** @return array<string,mixed> */
function static_site_importer_cli_failed_materialization_summary( array $result ): array {
	$error_code = static_site_importer_cli_sidecar_token_value( $result['error']['code'] ?? $result['code'] ?? 'import_failed', 80 );
	return array(
		'schema'          => 'static-site-importer/materialization-receipt/v2',
		'status'          => 'failed',
		'page_count'      => 0,
		'file_count'      => 0,
		'operation_count' => 0,
		'loss_count'      => 1,
		'failure_code'    => $error_code ? $error_code : 'import_failed',
	);
}

function static_site_importer_cli_fsync_directory( string $directory ): void {
	if ( ! function_exists( 'fsync' ) ) {
		return;
	}
	$handle = @fopen( $directory, 'r' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- best-effort directory durability on supported platforms.
	if ( false !== $handle ) {
		@fsync( $handle ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- unsupported directory fsync remains non-fatal.
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- closes the best-effort directory handle.
	}
}

/** @return array<string,mixed> */
function static_site_importer_cli_materialization_summary( array $receipt, array $result ): array {
	$completed      = isset( $receipt['completed'] ) && is_array( $receipt['completed'] ) ? $receipt['completed'] : array();
	$operations     = isset( $completed['operations'] ) && is_array( $completed['operations'] ) ? $completed['operations'] : array();
	$diagnostics    = isset( $result['diagnostics'] ) && is_array( $result['diagnostics'] ) ? $result['diagnostics'] : array();
	$operation_rows = array();
	$loss_rows      = array();
	foreach ( array_slice( $operations, 0, 25 ) as $operation ) {
		if ( is_array( $operation ) ) {
			$row = array_filter(
				array(
					'kind'        => static_site_importer_cli_sidecar_token_value( $operation['kind'] ?? $operation['type'] ?? $operation['operation'] ?? '', 80 ),
					'status'      => static_site_importer_cli_sidecar_token_value( $operation['status'] ?? '', 40 ),
					'reason_code' => static_site_importer_cli_sidecar_token_value( $operation['reason_code'] ?? '', 80 ),
					'hash'        => hash( 'sha256', (string) wp_json_encode( $operation ) ),
				)
			);
			if ( ! empty( $row['kind'] ) ) {
				$operation_rows[] = $row;
			}
		}
	}
	foreach ( array_slice( $diagnostics, 0, 25 ) as $diagnostic ) {
		if ( is_array( $diagnostic ) ) {
			$row = array_filter(
				array(
					'kind'        => static_site_importer_cli_sidecar_token_value( $diagnostic['kind'] ?? $diagnostic['code'] ?? $diagnostic['type'] ?? '', 80 ),
					'reason_code' => static_site_importer_cli_sidecar_token_value( $diagnostic['reason_code'] ?? '', 80 ),
					'hash'        => hash( 'sha256', (string) wp_json_encode( $diagnostic ) ),
				)
			);
			if ( ! empty( $row['kind'] ) ) {
				$loss_rows[] = $row;
			}
		}
	}
	$layout        = isset( $receipt['computed_layout'] ) && is_array( $receipt['computed_layout'] ) ? $receipt['computed_layout'] : array();
	$plan_identity = is_array( $receipt['plan_identity'] ?? null ) ? $receipt['plan_identity'] : array();
	$summary       = array(
		'schema'                 => 'static-site-importer/materialization-receipt/v2',
		'status'                 => 'completed',
		'plan_identity'          => $plan_identity,
		'page_count'             => min( 10000000, count( $completed['pages'] ?? array() ) ),
		'file_count'             => min( 10000000, count( $completed['files'] ?? array() ) ),
		'operation_count'        => min( 10000000, count( $operations ) ),
		'loss_count'             => min( 10000000, count( $diagnostics ) ),
		'provider_totals'        => array( 'completed' => ! empty( $result['runtime']['provider'] ) ? 1 : 0 ),
		'computed_layout_totals' => array_filter(
			array(
				'applied'    => isset( $layout['applied'] ) ? (int) $layout['applied'] : null,
				'losses'     => isset( $layout['losses'] ) ? (int) $layout['losses'] : null,
				'operations' => count( array_filter( $operations, static fn( $operation ): bool => is_array( $operation ) && false !== strpos( (string) wp_json_encode( $operation ), 'computed_layout' ) ) ),
			),
			static fn( $value ): bool => null !== $value
		),
		'operation_rows'         => $operation_rows,
		'loss_rows'              => $loss_rows,
		'truncated'              => array(
			'operation_rows' => count( $operations ) > 25,
			'loss_rows'      => count( $diagnostics ) > 25,
		),
	);
	// One line, next to the editability decision; absent without a design system.
	if ( is_string( $receipt['design_system_summary'] ?? null ) && '' !== $receipt['design_system_summary'] ) {
		$summary['design_system_summary'] = static_site_importer_cli_sidecar_lineage_value( substr( (string) preg_replace( '/[^\x20-\x7E]/', '?', $receipt['design_system_summary'] ), 0, 500 ) );
	}
	return $summary;
}

function static_site_importer_cli_sidecar_token( $value, int $maximum ): bool {
	return is_string( $value ) && 0 < strlen( $value ) && $maximum >= strlen( $value ) && 1 === preg_match( '/^[A-Za-z0-9][A-Za-z0-9._:\/-]*$/', $value );
}

function static_site_importer_cli_sidecar_token_value( $value, int $maximum ): string {
	$value = is_scalar( $value ) ? (string) $value : '';
	return static_site_importer_cli_sidecar_token( $value, $maximum ) ? $value : '';
}

/**
 * The matrix sidecar keeps source lineage printable and bounded so its compact
 * transport can retain it without accepting control characters.
 *
 * @param mixed $value Source path from the materialization receipt.
 */
function static_site_importer_cli_sidecar_lineage_value( $value ): string {
	$value = is_string( $value ) ? $value : '';
	return 0 < strlen( $value ) && 500 >= strlen( $value ) && 1 === preg_match( '/^[\x20-\x7E]+$/', $value ) ? $value : '';
}

/**
 * @param mixed $value URL path returned by wp_parse_url().
 */
function static_site_importer_cli_sidecar_route_value( $value ): string {
	$value = static_site_importer_cli_sidecar_lineage_value( $value );
	return '/' === substr( $value, 0, 1 ) ? $value : '';
}

/** The memory limit a fresh runtime starts with: the one given, or this runtime's. */
function static_site_importer_cli_fresh_runtime_memory_limit( ?string $memory_limit = null ): string {
	return trim( null === $memory_limit ? (string) ini_get( 'memory_limit' ) : $memory_limit );
}

/**
 * The --exec bootstrap for hosts that can only start a fresh runtime through
 * WP_CLI::runcommand(), which goes through the shell.
 *
 * The PHP code uses single quotes only: escapeshellarg() keeps them on every
 * platform, but on Windows it replaces double quotes with spaces, which turned
 * ini_set( "memory_limit", "512M" ) into a fatal error in the child.
 */
function static_site_importer_cli_fresh_runtime_bootstrap( ?string $memory_limit = null ): string {
	$memory_limit = static_site_importer_cli_fresh_runtime_memory_limit( $memory_limit );
	return '' === $memory_limit ? '' : '--exec=' . escapeshellarg( 'ini_set( \'memory_limit\', \'' . addcslashes( $memory_limit, "'\\" ) . '\' );' ) . ' ';
}

/**
 * PHP interpreter flags for a fresh runtime started without a shell.
 *
 * The memory limit is an ini flag on the PHP binary, so no PHP code is passed
 * on the command line and it applies before WP-CLI loads.
 *
 * @return array<int,string>
 */
function static_site_importer_cli_fresh_runtime_php_args( ?string $memory_limit = null ): array {
	$memory_limit = static_site_importer_cli_fresh_runtime_memory_limit( $memory_limit );
	return '' === $memory_limit ? array() : array( '-d', 'memory_limit=' . $memory_limit );
}

/**
 * WP-CLI associative arguments as argument vector items, mirroring
 * WP_CLI\Utils\assoc_args_to_str() without any shell quoting.
 *
 * @param array<string,mixed> $assoc_args Runtime flags such as path or require.
 * @return array<int,string>
 */
function static_site_importer_cli_assoc_args_to_argv( array $assoc_args ): array {
	$argv = array();
	foreach ( $assoc_args as $key => $value ) {
		if ( true === $value ) {
			$argv[] = '--' . $key;
		} elseif ( is_array( $value ) ) {
			foreach ( $value as $item ) {
				$argv = array_merge( $argv, static_site_importer_cli_assoc_args_to_argv( array( $key => $item ) ) );
			}
		} else {
			$argv[] = '--' . $key . '=' . ( is_scalar( $value ) ? (string) $value : '' );
		}
	}
	return $argv;
}

/**
 * Describe a malformed fresh-runtime response with bounded process evidence.
 *
 * PHP CLI prints fatal errors to stdout, so a runtime that died before it could
 * answer leaves its only evidence there; progress records are left out.
 */
function static_site_importer_cli_invalid_step_message( $result ): string {
	$return_code = is_object( $result ) ? (int) ( $result->return_code ?? 0 ) : 0;
	$stderr      = is_object( $result ) ? trim( (string) ( $result->stderr ?? '' ) ) : '';
	$stderr      = preg_replace( '/^(?:PHP\s+)?(?:Deprecated|Notice):.*$/mi', '', $stderr ) ?? '';
	$stderr      = substr( preg_replace( '/\s+/', ' ', trim( $stderr ) ) ?? '', 0, 1000 );
	$stdout      = is_object( $result ) ? (string) ( $result->stdout ?? '' ) : ( is_string( $result ) ? $result : '' );
	$stdout      = preg_replace( '/^.*import-cli-progress.*$/m', '', $stdout ) ?? '';
	$stdout      = substr( preg_replace( '/\s+/', ' ', trim( $stdout ) ) ?? '', 0, 1000 );
	$killed      = static_site_importer_cli_exit_code_is_sigkill( $return_code ) ? ' (killed by signal 9, likely out of memory)' : '';
	return sprintf( 'A fresh import runtime exited with code %d%s without a JSON response.', $return_code, $killed ) . ( '' === $stderr ? '' : ' ' . $stderr ) . ( '' === $stdout ? '' : ' Output: ' . $stdout );
}
