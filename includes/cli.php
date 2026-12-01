<?php
/**
 * WP-CLI transport adapters.
 *
 * @package StaticSiteImporter
 */

use Automattic\BlocksEngine\PhpTransformer\Support\HtmlTagScanner;
use Automattic\BlocksEngine\PhpTransformer\Support\StyleTagScanner;

require_once __DIR__ . '/class-static-site-importer-deferred-media-stage.php';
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

if ( ! function_exists( 'static_site_importer_cli_approved_plan' ) ) {
	/** Read an explicit JSON plan response from a local regular file. */
	function static_site_importer_cli_approved_plan( array $assoc_args ) {
		$path = isset( $assoc_args['plan'] ) ? (string) $assoc_args['plan'] : '';
		if ( '' === $path || ! is_file( $path ) || ! is_readable( $path ) || is_link( $path ) ) {
			return new WP_Error( 'static_site_importer_cli_plan_invalid', 'Apply requires --plan=<readable JSON plan response file>.' );
		}
		$raw  = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- CLI reads an explicit operator-owned plan response.
		$plan = is_string( $raw ) ? json_decode( $raw, true ) : null;
		return is_array( $plan ) ? $plan : new WP_Error( 'static_site_importer_cli_plan_invalid', 'Apply plan must be a JSON object.' );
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

if ( ! function_exists( 'static_site_importer_cli_compile_worker_count' ) ) {
	/** Size compile concurrency from byte budgets, without reading runtime state. */
	function static_site_importer_cli_compile_worker_count( ?int $available, int $budget, int $reserve ): int {
		return null === $available ? 4 : min( 4, max( 1, (int) floor( ( $available - $reserve ) / max( 1, $budget ) ) ) );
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
		// Each CLI host step is a fresh runtime, so yielding after composition
		// reads the composed checkpoint into a clean heap.
		$policy['yield_after_compose'] = true;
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
			$policy['compile_workers'] = static_site_importer_cli_compile_worker_count( $available, $budget, $reserve );
			// One page per shard: the fanout keeps compile_workers shards running and
			// starts the next (largest remaining) page whenever a worker finishes, so
			// the largest page never queues small pages behind it on one worker.
			$policy['compile_shard_pages']  = 1;
			$policy['compile_fanout_pages'] = $policy['compile_workers'] * 4;
			$policy['compile_fanout']       = 'static_site_importer_cli_compile_artifact_pages_fanout';
			// Receipt workers are separate processes, so the host step stays small;
			// keep compiling until the invocation deadline instead of one batch per step.
			$policy['compile_batches_per_invocation'] = 1000;
		}
		return $policy;
	}
}

if ( ! function_exists( 'static_site_importer_cli_compile_artifact_pages_fanout' ) ) {
	/**
	 * Run bounded receipt workers concurrently; return null when process spawning is unavailable.
	 *
	 * Success is true, or an array of stalled_workers whose unpublished pages
	 * must be omitted after adopting receipts. Bounds carry the absolute run
	 * deadline, the only limit on a running worker; shard sizing and dispatch
	 * stay unchanged.
	 *
	 * At most $workers shards run at once, dispatched in the given order as
	 * workers free up; null runs every shard at once.
	 *
	 * A worker killed by SIGKILL most likely met the out-of-memory killer while
	 * its siblings held memory too, so its shard is retried on its own, one shard
	 * at a time. Workers skip receipts they already published, so a retry only
	 * compiles the pages the killed worker did not finish.
	 */
	function static_site_importer_cli_compile_artifact_pages_fanout( string $import_id, array $shards, ?int $workers = null, array $bounds = array() ) {
		if ( ! function_exists( 'proc_open' ) || empty( $_SERVER['argv'][0] ) ) {
			return null;
		}
		$run = static_site_importer_cli_run_compile_workers( $import_id, $shards, $workers, $bounds );
		if ( $run['spawn_error'] && empty( $run['results'] ) ) {
			return null;
		}
		$results         = $run['results'];
		$stalled_workers = $run['stalled_workers'];
		if ( 1 < count( $results ) ) {
			foreach ( array_keys( $results ) as $index ) {
				if ( 9 !== $results[ $index ]['signal'] ) {
					continue;
				}
				WP_CLI::warning( sprintf( 'Compile worker %d was killed by signal 9 (likely out of memory); retrying its shard on its own.', (int) $index + 1 ) );
				$retry           = static_site_importer_cli_run_compile_workers( $import_id, array( $index => $shards[ $index ] ), null, $bounds );
				$stalled_workers = array_merge( $stalled_workers, $retry['stalled_workers'] );
				if ( isset( $retry['results'][ $index ] ) ) {
					$results[ $index ] = $retry['results'][ $index ];
				}
			}
		}

		$failures      = array();
		$first_failure = '';
		foreach ( $results as $index => $result ) {
			if ( 0 === $result['signal'] && 0 === $result['exitcode'] ) {
				continue;
			}
			$outcome = 0 !== $result['signal']
				? sprintf( 'was killed by signal %d%s', $result['signal'], static_site_importer_cli_signal_hint( $result['signal'] ) )
				: sprintf( 'exited with status %d', $result['exitcode'] );
			if ( empty( $failures ) ) {
				$first_failure = sprintf( 'Compile worker %d of %d %s', (int) $index + 1, count( $shards ), $outcome );
				// A signal is the cause; whatever the worker printed before it died is not.
				$cause = 0 === $result['signal'] ? static_site_importer_cli_worker_failure_cause( $result['error'], $result['output'] ) : '';
				if ( '' !== $cause ) {
					$first_failure .= ': ' . $cause;
				}
			}
			$failures[] = substr( trim( $result['error'] . "\n" . $result['output'] ), 0, 1000 );
			$diagnostic = sprintf( 'Compile worker %d %s.', (int) $index + 1, $outcome );
			if ( '' !== trim( $result['error'] ) ) {
				$diagnostic .= "\nStderr:\n" . substr( trim( $result['error'] ), 0, 500 );
			}
			if ( '' !== trim( $result['output'] ) ) {
				$diagnostic .= "\nStdout:\n" . substr( trim( $result['output'] ), 0, 500 );
			}
			WP_CLI::warning( $diagnostic );
		}
		if ( $run['spawn_error'] || ! empty( $failures ) ) {
			// The message is the only part of this error that reaches the import's
			// public failure (redacted and bounded there), so it names the first
			// failing worker and why, not just that some worker failed.
			return new WP_Error(
				'static_site_importer_direct_artifact_worker_process_failed',
				'' === $first_failure ? 'A compile worker could not be started.' : $first_failure . '.',
				array( 'worker_errors' => array_slice( $failures, 0, 4 ) )
			);
		}
		return empty( $stalled_workers ) ? true : array( 'stalled_workers' => $stalled_workers );
	}
}

if ( ! function_exists( 'static_site_importer_cli_run_compile_workers' ) ) {
	/**
	 * Run one receipt worker per shard and collect how each ended.
	 *
	 * Shards start in order, at most $concurrency at a time; each finished worker
	 * frees its slot for the next pending shard.
	 *
	 * @param string                 $import_id   Retained run id.
	 * @param array<int|string,array> $shards      Page id shards keyed by worker index, in dispatch order.
	 * @param int|null               $concurrency Maximum concurrent workers; null runs every shard at once.
	 * @param array                  $bounds      Absolute run deadline that stops running workers.
	 * @return array{spawn_error:bool,results:array<int|string,array{signal:int,exitcode:int,error:string,output:string}>,stalled_workers:array}
	 */
	function static_site_importer_cli_run_compile_workers( string $import_id, array $shards, ?int $concurrency = null, array $bounds = array() ): array {
		// Bundled WP-CLI PHARs are readable PHP entrypoints, not necessarily executables.
		$base_command = array( PHP_BINARY, '-d', 'memory_limit=' . ini_get( 'memory_limit' ), (string) $_SERVER['argv'][0], '--path=' . ABSPATH );
		$config       = WP_CLI::get_runner()->config ?? array();
		foreach ( array( 'url', 'user' ) as $key ) {
			if ( '' !== (string) ( $config[ $key ] ?? '' ) ) {
				$base_command[] = '--' . $key . '=' . (string) $config[ $key ];
			}
		}
		$concurrency     = null === $concurrency ? max( 1, count( $shards ) ) : max( 1, $concurrency );
		$queue           = $shards;
		$processes       = array();
		$results         = array();
		$spawn_error     = false;
		$stalled_workers = array();
		while ( ! empty( $processes ) || ( ! $spawn_error && ! empty( $queue ) ) ) {
			while ( ! $spawn_error && ! empty( $queue ) ) {
				if ( count( $processes ) >= $concurrency ) {
					break;
				}
				$index    = array_key_first( $queue );
				$page_ids = $queue[ $index ];
				unset( $queue[ $index ] );
				if ( null !== ( $bounds['deadline'] ?? null ) && microtime( true ) >= $bounds['deadline'] ) {
					// Never started: the deadline was exhausted before dispatch, which is
					// not a worker that hung.
					$stalled_workers[] = array(
						'page_ids'          => $page_ids,
						'elapsed_seconds'   => 0.0,
						'stderr'            => '',
						'peak_memory_bytes' => null,
						'not_started'       => true,
					);
					continue;
				}
				$spawned = static_site_importer_cli_spawn_compile_worker( $base_command, $import_id, $page_ids );
				if ( null === $spawned ) {
					$spawn_error = true;
					break;
				}
				$spawned['page_ids']   = $page_ids;
				$spawned['started_at'] = microtime( true );
				$processes[ $index ]   = $spawned;
			}
			foreach ( $processes as $index => &$worker ) {
				$stdout           = (string) stream_get_contents( $worker['pipes'][1] );
				$stderr           = (string) stream_get_contents( $worker['pipes'][2] );
				$worker['output'] = substr( $worker['output'] . $stdout, -16000 );
				$worker['error']  = substr( $worker['error'] . $stderr, -16000 );
				$now              = microtime( true );
				// Only the first status read after exit carries the real exit code
				// and signal, so this one read is the worker's outcome.
				$status = proc_get_status( $worker['process'] );
				// Linux exposes the child's high-water RSS without requiring the
				// worker to cooperate. Other hosts report memory as unavailable.
				$memory_path = '/proc/' . (int) $status['pid'] . '/status';
				if ( is_readable( $memory_path ) ) {
					$memory_status = (string) file_get_contents( $memory_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local procfs worker memory observation, not an HTTP request.
					if ( preg_match( '/^VmHWM:\s+(\d+)\s+kB/m', $memory_status, $memory_match ) ) {
						$worker['peak_memory_bytes'] = max( $worker['peak_memory_bytes'] ?? 0, (int) $memory_match[1] * 1024 );
					}
				}
				if ( $status['running'] ) {
					// A worker is silent while it compiles a page, and a healthy page
					// can take minutes on slow runtimes, so only the run deadline
					// stops a running worker.
					if ( null === ( $bounds['deadline'] ?? null ) || $now < $bounds['deadline'] ) {
						continue;
					}
					$stalled_workers[] = array(
						'page_ids'          => $worker['page_ids'],
						'elapsed_seconds'   => $now - $worker['started_at'],
						'peak_memory_bytes' => $worker['peak_memory_bytes'] ?? null,
						'stderr'            => substr( $worker['error'], -4000 ),
					);
					// SIGKILL is deliberate here, not an OOM eligible for retry. Never
					// wait indefinitely for a worker that ignores graceful termination.
					proc_terminate( $worker['process'], 9 );
					$status = array(
						'signaled' => false,
						'exitcode' => 0,
						'termsig'  => 0,
					);
				}
				$worker['output'] = substr( $worker['output'] . (string) stream_get_contents( $worker['pipes'][1] ), -16000 );
				$worker['error']  = substr( $worker['error'] . (string) stream_get_contents( $worker['pipes'][2] ), -16000 );
				fclose( $worker['pipes'][1] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closes the worker stdout pipe before process collection.
				fclose( $worker['pipes'][2] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closes the worker stderr pipe before process collection.
				proc_close( $worker['process'] );
				$signaled          = ! empty( $status['signaled'] );
				$results[ $index ] = array(
					'signal'   => $signaled ? max( 1, (int) $status['termsig'] ) : 0,
					'exitcode' => $signaled ? 0 : (int) $status['exitcode'],
					'error'    => $worker['error'],
					'output'   => $worker['output'],
				);
				unset( $processes[ $index ] );
			}
			unset( $worker );
			if ( ! empty( $processes ) ) {
				usleep( 10000 );
			}
		}
		ksort( $results );
		return array(
			'spawn_error'     => $spawn_error,
			'results'         => $results,
			'stalled_workers' => $stalled_workers,
		);
	}
}

if ( ! function_exists( 'static_site_importer_cli_spawn_compile_worker' ) ) {
	/**
	 * Start one receipt worker for a page shard.
	 *
	 * @param string[] $base_command WP-CLI command prefix.
	 * @param string   $import_id    Retained run id.
	 * @param array    $page_ids     Page ids the worker compiles.
	 * @return array{process:resource,pipes:array,output:string,error:string}|null Null when the process could not start.
	 */
	function static_site_importer_cli_spawn_compile_worker( array $base_command, string $import_id, array $page_ids ): ?array {
		$encoded = rawurlencode( (string) wp_json_encode( array_values( $page_ids ) ) );
		$command = array_values( array_merge( $base_command, array( 'static-site-importer', 'compile-artifact-pages', '--import-id=' . $import_id, '--pages=' . $encoded ) ) );
		$command = apply_filters( 'static_site_importer_cli_compile_worker_command', $command, $import_id, $page_ids );
		$pipes   = array();
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- WP-CLI uses isolated local workers for bounded page compilation.
		$process = proc_open(
			$command,
			array(
				1 => array( 'pipe', 'w' ),
				2 => array( 'pipe', 'w' ),
			),
			$pipes,
			null,
			null,
			array( 'bypass_shell' => true )
		);
		if ( ! is_resource( $process ) ) {
			return null;
		}
		stream_set_blocking( $pipes[1], false );
		stream_set_blocking( $pipes[2], false );
		return array(
			'process' => $process,
			'pipes'   => $pipes,
			'output'  => '',
			'error'   => '',
		);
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

if ( ! function_exists( 'static_site_importer_cli_signal_hint' ) ) {
	/**
	 * Suffix naming the likely reason a process died from a signal. SIGKILL (9)
	 * is the out-of-memory killer's signature.
	 *
	 * @param int $signal Terminating signal.
	 * @return string Suffix, or '' when the signal has no known likely cause.
	 */
	function static_site_importer_cli_signal_hint( int $signal ): string {
		return 9 === $signal ? ' (likely out of memory)' : '';
	}
}

if ( ! function_exists( 'static_site_importer_cli_worker_failure_cause' ) ) {
	/**
	 * The line that says why a compile worker died: the last PHP fatal, uncaught
	 * exception or WP-CLI error it printed, else its last line of stderr, else of
	 * stdout. One line; the public projection redacts and bounds it further.
	 *
	 * @param string $stderr Worker stderr tail.
	 * @param string $stdout Worker stdout tail.
	 * @return string Cause, or '' when the worker printed nothing.
	 */
	function static_site_importer_cli_worker_failure_cause( string $stderr, string $stdout ): string {
		foreach ( array( $stderr, $stdout ) as $stream ) {
			$split = preg_split( '/\R/', $stream );
			$lines = array_values( array_filter( array_map( 'trim', false === $split ? array() : $split ) ) );
			// PHP deprecation and notice lines (e.g. from the bundled WP-CLI phar) are noise, never the cause.
			$lines = array_values( array_filter( $lines, static fn( string $line ): bool => 1 !== preg_match( '/^(?:PHP\s+)?(?:Deprecated|Notice):/i', $line ) ) );
			if ( empty( $lines ) ) {
				continue;
			}
			$cause = end( $lines );
			foreach ( array_reverse( $lines ) as $line ) {
				if ( preg_match( '/(?:Fatal error|Uncaught|Exception|^Error:|exhausted|Killed)/i', $line ) ) {
					$cause = $line;
					break;
				}
			}
			return substr( (string) preg_replace( '/^(?:PHP\s+)?(?:Error:\s+)?/i', '', $cause ), 0, 300 );
		}
		return '';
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

if ( ! function_exists( 'static_site_importer_cli_import_stall_limit' ) ) {
	/** Consecutive continuations without any observable progress before the host stops. */
	function static_site_importer_cli_import_stall_limit(): int {
		return 16;
	}
}

if ( ! function_exists( 'static_site_importer_cli_import_progress_fingerprint' ) ) {
	/**
	 * Identify the observable state a continuation reached.
	 *
	 * Durable runs report their phase, page progress and work counters; any
	 * change means the step advanced the import.
	 */
	function static_site_importer_cli_import_progress_fingerprint( array $result ): string {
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

if ( ! function_exists( 'static_site_importer_cli_import_resumable_error' ) ) {
	/** An import error for a durable run the same import can continue. */
	function static_site_importer_cli_import_resumable_error( string $code, string $message, string $import_id ): array {
		$error = static_site_importer_cli_import_error( $code, $message );
		if ( '' !== $import_id ) {
			$error['error']['data'] = array(
				'import_id' => $import_id,
				'resumable' => true,
			);
		}
		return $error;
	}
}

if ( ! function_exists( 'static_site_importer_cli_read_request_json' ) ) {
	/** Read a canonical import ability request from a local regular file. */
	function static_site_importer_cli_read_request_json( string $path ) {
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
}

if ( ! function_exists( 'static_site_importer_cli_request_bundle_path' ) ) {
	/** Resolve a request-bundled path without trusting a caller-supplied filesystem path. */
	function static_site_importer_cli_request_bundle_path( string $request_path, string $reference ) {
		$prefix = 'request-bundle:';
		if ( ! str_starts_with( $reference, $prefix ) ) {
			return null;
		}
		$relative = substr( $reference, strlen( $prefix ) );
		$base     = realpath( dirname( $request_path ) );
		if ( false === $base || '' === $relative || str_starts_with( $relative, '/' ) || str_starts_with( $relative, '\\' ) ) {
			return new WP_Error( 'static_site_importer_cli_request_bundle_invalid', 'The request-bundle reference must name a source beneath the request directory.' );
		}

		$cursor   = $base;
		$segments = preg_split( '#[\\\\/]#', $relative );
		foreach ( is_array( $segments ) ? $segments : array() as $segment ) {
			if ( '' === $segment || '.' === $segment || '..' === $segment ) {
				return new WP_Error( 'static_site_importer_cli_request_bundle_invalid', 'The request-bundle reference must not contain empty or traversal segments.' );
			}
			$cursor .= DIRECTORY_SEPARATOR . $segment;
			if ( is_link( $cursor ) ) {
				return new WP_Error( 'static_site_importer_cli_request_bundle_invalid', 'The request-bundle source and its parent directories must not be symlinks.' );
			}
		}

		$resolved = realpath( $cursor );
		if ( false === $resolved || ! str_starts_with( $resolved, $base . DIRECTORY_SEPARATOR ) || ! is_readable( $resolved ) ) {
			return new WP_Error( 'static_site_importer_cli_request_bundle_invalid', 'The request-bundle source must be readable and beneath the request directory.' );
		}
		return $resolved;
	}
}

if ( ! function_exists( 'static_site_importer_cli_request_bundle_files' ) ) {
	/**
	 * Return the bounded compiler contract for verified request-bundle files.
	 *
	 * The byte budgets come in pairs, because the compiler treats the two kinds
	 * of source differently. `max_file_bytes` and `max_total_bytes` bound what
	 * it reads and rewrites. `max_media_file_bytes` and `max_media_total_bytes`
	 * bound the opaque binaries it only copies: Blocks Engine keeps those closed
	 * behind their payload reference and never opens them, so their bytes cannot
	 * cause the parse cost the first pair exists to bound.
	 *
	 * `max_report_file_bytes` and `max_report_total_bytes` bound the capture
	 * reports the source manifest declares: Blocks Engine hydrates those, so
	 * they stay bounded, but it converts none of them, so the budget sized for
	 * page source does not describe what they cost.
	 *
	 * Reports receive 4 MiB per captured HTML route document, with a 64 MiB
	 * baseline and a 128 MiB hard ceiling (also the compiler's hard ceiling).
	 * Their aggregate is checked separately from the fixed 32 MiB file ceiling;
	 * media retains a per-file ceiling that shrinks to its remaining budget.
	 */
	function static_site_importer_cli_request_bundle_limits( int $route_documents = 0 ): array {
		$limits = array(
			'max_files'                => 5000,
			'max_media_files'          => 20000,
			'max_file_bytes'           => 10485760,
			'max_media_file_bytes'     => 104857600,
			'max_report_file_bytes'    => 33554432,
			'max_total_bytes'          => 268435456,
			'max_media_total_bytes'    => 1073741824,
			'max_report_total_bytes'   => max( 67108864, min( 32, max( 0, $route_documents ) ) * 4194304 ),
			'generated_bytes_headroom' => 67108864,
			'compiler_max_total_bytes' => 335544320,
		);
		return function_exists( 'apply_filters' ) ? apply_filters( 'static_site_importer_cli_request_bundle_limits', $limits ) : $limits;
	}

	/**
	 * Does the compiler read and rewrite this request-bundle source?
	 *
	 * This is the same boundary Blocks Engine draws in
	 * `ArtifactNormalizer::isReferenceBackedBinary()`, reusing the textual-path
	 * rule the zip intake already applies in `rest.php`. Every extension Blocks
	 * Engine parses is textual here too, so the two cannot disagree about which
	 * budget a file belongs to; `tests/smoke-cli-import-continuation.php`
	 * asserts that containment against the Blocks Engine constant.
	 */
	function static_site_importer_cli_request_bundle_is_read_source( string $relative ): bool {
		return ! class_exists( 'Static_Site_Importer_Content_Policy' ) || Static_Site_Importer_Content_Policy::is_textual_path( $relative );
	}

	/**
	 * Normalize the capture reports a source manifest declares into a lookup set.
	 *
	 * `source.metadata.reports` is the declaration this plugin already honours
	 * in `static_site_importer_rest_source_file_path()`, where it keeps a report
	 * addressable at the artifact root instead of rehoming it under the website
	 * tree. Reusing it here means one declaration decides both where a report
	 * lives and which budget bounds it.
	 *
	 * @param array<mixed> $reports Declared report paths.
	 * @return array<string,true>
	 */
	function static_site_importer_cli_request_bundle_declared_reports( array $reports ): array {
		$declared = array();
		foreach ( $reports as $report ) {
			if ( ! is_string( $report ) || '' === $report || str_starts_with( str_replace( '\\', '/', $report ), '/' ) ) {
				continue;
			}
			$segments = array();
			foreach ( explode( '/', str_replace( '\\', '/', $report ) ) as $segment ) {
				if ( '' === $segment || '.' === $segment ) {
					continue;
				}
				if ( '..' === $segment ) {
					// Matches the safe-relative-path rule Blocks Engine applies to
					// the same declaration, so both sides classify a report alike.
					$segments = array();
					break;
				}
				$segments[] = $segment;
			}
			if ( ! empty( $segments ) ) {
				$declared[ implode( '/', $segments ) ] = true;
			}
		}
		return $declared;
	}

	/**
	 * Is this request-bundle source a capture report the manifest declares?
	 *
	 * The declaration, not the extension or the directory, decides: a JSON file
	 * of the same shape that no manifest declares stays page source.
	 *
	 * @param array<string,true> $reports Declared report lookup set.
	 */
	function static_site_importer_cli_request_bundle_is_declared_report( string $relative, array $reports ): bool {
		return isset( $reports[ $relative ] );
	}

	/**
	 * The per-file byte ceiling for one request-bundle source file.
	 *
	 * `max_file_bytes` protects parse/expansion cost: the compiler reads and
	 * rewrites textual sources (HTML it converts to blocks, CSS/SVG it may
	 * inline, JS/JSON/etc. it inspects for server-side code), so that cost
	 * scales with bytes and stays tightly bounded. An opaque binary the
	 * compiler only copies — an image, font, or a photo/video site's video or
	 * audio clip — carries none of that cost, so it gets a much wider ceiling.
	 * That wider ceiling is still bounded on two sides: a flat cap
	 * (`max_media_file_bytes`) and whatever remains of the media budget
	 * (`max_media_total_bytes`) at this point in the walk, so one large file can
	 * spend a large share of the run's budget but never exceed it.
	 *
	 * A declared capture report is read, so it is not media, but it is evidence
	 * about the capture rather than page source: Blocks Engine hydrates it and
	 * only ever decodes the few reports a projector names, converting none of
	 * them. Its fixed per-file ceiling is independent of the route-scaled
	 * aggregate, checked after counting the captured documents.
	 *
	 * @param array<string,true> $reports Declared report lookup set.
	 */
	function static_site_importer_cli_request_bundle_file_byte_limit( string $relative, array $limits, int $media_bytes_used, int $report_bytes_used = 0, array $reports = array() ): int {
		if ( ! static_site_importer_cli_request_bundle_is_read_source( $relative ) ) {
			return min( $limits['max_media_file_bytes'], max( 0, $limits['max_media_total_bytes'] - $media_bytes_used ) );
		}
		if ( static_site_importer_cli_request_bundle_is_declared_report( $relative, $reports ) ) {
			return $limits['max_report_file_bytes'];
		}
		return $limits['max_file_bytes'];
	}

	/** Report aggregate refusals with the full declared total, never a file remainder. */
	function static_site_importer_cli_request_bundle_report_total_error( int $bytes, int $maximum ): WP_Error {
		return new WP_Error(
			'static_site_importer_cli_request_bundle_report_total_too_large',
			sprintf( 'Declared capture reports total %1$s (%2$d bytes), exceeding the %3$s aggregate report budget (%4$d bytes).', static_site_importer_cli_request_bundle_mib( $bytes ), $bytes, static_site_importer_cli_request_bundle_mib( $maximum ), $maximum )
		);
	}

	/** Format a byte count as whole or one-decimal MiB for an error message. */
	function static_site_importer_cli_request_bundle_mib( int $bytes ): string {
		$decimals = 0 === $bytes % 1048576 ? 0 : 1;
		return number_format( $bytes / 1048576, $decimals ) . ' MiB';
	}

	/**
	 * Address the bounded HTML assets Blocks Engine will expand into generated files.
	 *
	 * This reserves budget against what Blocks Engine actually emits, so it
	 * mirrors ArtifactNormalizer: an inline style needs CSS content and a CSS
	 * `type`, an inline script needs an executable `type` and its own body
	 * rather than a `src`, and expansions are content-addressed, so a body
	 * repeated across pages is one generated file. Each key names one file; the
	 * caller reserves a slot per distinct key.
	 *
	 * @return list<string>
	 */
	function static_site_importer_cli_inline_expansion_keys( string $path ): array {
		$content = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads a verified, bounded CLI request-bundle file.
		if ( false === $content ) {
			// ssi-error-class: operational
			throw new RuntimeException( 'The request-bundle HTML payload is unavailable.' );
		}
		return array_merge(
			static_site_importer_cli_inline_style_expansion_keys( $content, $path ),
			static_site_importer_cli_inline_script_expansion_keys( $content )
		);
	}

	/** Content address of one generated file, as Blocks Engine addresses it. */
	function static_site_importer_cli_inline_expansion_key( string $intent, string $type, string $body ): string {
		return hash( 'sha256', $intent . "\0" . $type . "\0" . str_replace( array( "\r\n", "\r" ), "\n", $body ) );
	}

	/**
	 * Address the inline stylesheets Blocks Engine will expand out of an HTML payload.
	 *
	 * @return list<string>
	 */
	function static_site_importer_cli_inline_style_expansion_keys( string $content, string $path ): array {
		$keys = array();
		foreach ( StyleTagScanner::scan( $content ) as $style ) {
			$css  = trim( (string) $style['content'] );
			$type = StyleTagScanner::attribute( (string) $style['attributes'], 'type' );
			if ( '' === $css || ! StyleTagScanner::isCssType( $type ) ) {
				continue;
			}
			$keys[] = static_site_importer_cli_inline_expansion_key( 'style', $type, $css );
		}

		// Spacing authored inline on <body> is carried as generated CSS: its own
		// file when the document has no inline stylesheet, otherwise merged into
		// the last one. Either way that file is specific to this page.
		if ( static_site_importer_cli_inline_body_spacing_present( $content ) ) {
			$keys[ max( 0, count( $keys ) - 1 ) ] = 'page-body-style:' . $path;
		}
		return array_values( $keys );
	}

	/** Does inline `<body>` spacing exist that Blocks Engine carries as generated CSS? */
	function static_site_importer_cli_inline_body_spacing_present( string $content ): bool {
		if ( 1 !== preg_match( '/<body\b[^>]*\sstyle\s*=\s*(?:"([^"]*)"|\'([^\']*)\')/i', $content, $matches ) ) {
			return false;
		}
		$style = html_entity_decode( '' !== $matches[1] ? $matches[1] : ( $matches[2] ?? '' ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		if ( '' === trim( $style ) || preg_match( '/[{}<>]/', $style ) ) {
			return false;
		}
		foreach ( explode( ';', $style ) as $declaration ) {
			$parts = explode( ':', $declaration, 2 );
			if ( 2 !== count( $parts ) ) {
				continue;
			}
			if ( '' !== trim( $parts[1] ) && 1 === preg_match( '/^(?:margin|padding)(?:-(?:top|right|bottom|left))?$/', strtolower( trim( $parts[0] ) ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Address the inline scripts Blocks Engine will expand out of an HTML payload.
	 *
	 * @return list<string>
	 */
	function static_site_importer_cli_inline_script_expansion_keys( string $content ): array {
		$keys = array();
		foreach ( HtmlTagScanner::scan( $content, 'script' ) as $script ) {
			$attributes = $script['attributes'];
			$body       = trim( $script['content'] );
			$type       = StyleTagScanner::attribute( $attributes, 'type' );
			if ( '' === $body
				|| '' !== StyleTagScanner::attribute( $attributes, 'src' )
				|| ! static_site_importer_cli_is_executable_script_type( $type ) ) {
				continue;
			}
			$keys[] = static_site_importer_cli_inline_expansion_key( 'behavior', $type, $body );
		}
		return $keys;
	}

	/** Does a `<script>`'s `type` mark a body Blocks Engine expands into a file? */
	function static_site_importer_cli_is_executable_script_type( string $type ): bool {
		$type = strtolower( trim( $type ) );
		return '' === $type || in_array( $type, array( 'module', 'text/javascript', 'application/javascript', 'text/ecmascript', 'application/ecmascript' ), true );
	}

	/**
	 * Project a local source tree as metadata-only payload references.
	 *
	 * When `$report_root` is given (a capture directory whose website tree is
	 * `$directory`), declared reports are read from that root at their
	 * root-relative paths instead of from the website tree.
	 *
	 * @param array<mixed> $declared_reports Capture reports the source manifest declares.
	 */
	function static_site_importer_cli_request_bundle_files( string $directory, array $declared_reports = array(), string $report_root = '' ) {
		if ( ! is_dir( $directory ) ) {
			return new WP_Error( 'static_site_importer_cli_request_bundle_invalid', 'A files request-bundle reference must resolve to a directory.' );
		}
		$queue_root     = is_file( $directory . '/media-queue.json' ) ? $directory : dirname( $directory );
		$deferred       = Static_Site_Importer_Deferred_Media_Stage::queue( $queue_root );
		$limits         = static_site_importer_cli_request_bundle_limits();
		$reports        = static_site_importer_cli_request_bundle_declared_reports( $declared_reports );
		$walk           = array( array( $directory, false ) );
		$website_prefix = '';
		if ( '' !== $report_root && $report_root !== $directory ) {
			$walk           = array( array( $directory, true ) );
			$website_root   = (string) realpath( $directory );
			$website_prefix = str_starts_with( $website_root, $report_root . DIRECTORY_SEPARATOR ) ? str_replace( DIRECTORY_SEPARATOR, '/', substr( $website_root, strlen( $report_root ) + 1 ) ) . '/' : '';
			foreach ( array_keys( $reports ) as $report_path ) {
				$candidate = $report_root . DIRECTORY_SEPARATOR . str_replace( '/', DIRECTORY_SEPARATOR, $report_path );
				if ( ! file_exists( $candidate ) && ! is_link( $candidate ) ) {
					continue;
				}
				$real = realpath( $candidate );
				if ( is_link( $candidate ) || false === $real || ! is_file( $real ) || ! str_starts_with( $real, $report_root . DIRECTORY_SEPARATOR ) ) {
					return new WP_Error( 'static_site_importer_cli_request_bundle_invalid', sprintf( 'The capture report %s must be a regular file inside the capture.', $report_path ) );
				}
				$walk[] = array( $report_root, $report_path );
			}
		}
		$files           = array();
		$paths           = array();
		$total_bytes     = 0;
		$media_bytes     = 0;
		$report_bytes    = 0;
		$route_documents = 0;
		$generated_files = array();
		$media_files     = 0;
		try {
			$items = static function () use ( $walk ): Generator {
				foreach ( $walk as list( $root, $selection ) ) {
					if ( is_string( $selection ) ) {
						// One capture report, read from the capture root.
						yield array( new SplFileInfo( $root . DIRECTORY_SEPARATOR . str_replace( '/', DIRECTORY_SEPARATOR, $selection ) ), $root, false );
						continue;
					}
					$iterator = new RecursiveIteratorIterator(
						new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ),
						RecursiveIteratorIterator::LEAVES_ONLY
					);
					foreach ( $iterator as $item ) {
						yield array( $item, $root, $selection );
					}
				}
			};
			foreach ( $items() as list( $item, $root, $reports_elsewhere ) ) {
				if ( $item->isLink() ) {
					return new WP_Error( 'static_site_importer_cli_request_bundle_invalid', 'Request-bundle source trees must not contain symlinks.' );
				}
				if ( ! $item->isFile() || ! $item->isReadable() ) {
					continue;
				}
				$absolute = $item->getRealPath();
				$relative = false !== $absolute ? str_replace( DIRECTORY_SEPARATOR, '/', substr( $absolute, strlen( $root ) + 1 ) ) : '';
				if ( isset( $deferred[ $relative ] ) || 'media-queue.json' === $relative ) {
					continue;
				}
				// Declared reports come from the capture root, never the website tree,
				// including a report that lives inside the website tree.
				if ( $reports_elsewhere && ( static_site_importer_cli_request_bundle_is_declared_report( $relative, $reports ) || static_site_importer_cli_request_bundle_is_declared_report( $website_prefix . $relative, $reports ) ) ) {
					continue;
				}
				if ( '' === $relative || ( function_exists( 'static_site_importer_rest_artifact_path' ) && '' === static_site_importer_rest_artifact_path( $relative ) ) ) {
					continue;
				}
				if ( function_exists( 'static_site_importer_rest_should_include_artifact_file' ) && ! static_site_importer_rest_should_include_artifact_file( $relative ) ) {
					continue;
				}
				// Static-content admission is decided once, where the artifact is
				// frozen (Static_Site_Importer_Content_Policy::admit_artifact()).
				$bytes           = $item->getSize();
				$read_source     = static_site_importer_cli_request_bundle_is_read_source( $relative );
				$report          = $read_source && static_site_importer_cli_request_bundle_is_declared_report( $relative, $reports );
				$file_byte_limit = static_site_importer_cli_request_bundle_file_byte_limit( $relative, $limits, $media_bytes, $report_bytes, $reports );
				if ( ! $read_source && $bytes > max( 0, $limits['max_media_total_bytes'] - $media_bytes ) ) {
					return new WP_Error(
						'static_site_importer_cli_request_bundle_media_total_too_large',
						sprintf( 'The request bundle\'s media passes the %s media budget at %s. Capture large media sets with a media queue and import them with `wp static-site-importer media`.', static_site_importer_cli_request_bundle_mib( $limits['max_media_total_bytes'] ), $relative )
					);
				}
				if ( $bytes > $file_byte_limit ) {
					if ( $report ) {
						return new WP_Error(
							'static_site_importer_cli_request_bundle_report_file_too_large',
							sprintf( 'The declared capture report %1$s exceeds the %2$s report limit.', $relative, static_site_importer_cli_request_bundle_mib( $file_byte_limit ) )
						);
					}
					// ssi-error-class: operational
					return new WP_Error(
						$read_source ? 'static_site_importer_cli_request_bundle_file_too_large' : 'static_site_importer_cli_request_bundle_media_file_too_large',
						sprintf(
							$read_source ? 'A request-bundle source file exceeds the %s compiler limit.' : 'A request-bundle media file exceeds the %s media limit.',
							static_site_importer_cli_request_bundle_mib( $file_byte_limit )
						)
					);
				}
				if ( $read_source && ! $report && $total_bytes + $bytes > $limits['max_total_bytes'] ) {
					return new WP_Error( 'static_site_importer_cli_request_bundle_total_too_large', 'Request-bundle source files exceed the 256 MiB aggregate compiler limit.' );
				}
				$is_html           = ! $report && (bool) preg_match( '/\.html?$/i', $relative );
				$inline_expansions = $is_html ? array_diff_key( array_flip( static_site_importer_cli_inline_expansion_keys( $absolute ) ), $generated_files ) : array();

				$route_documents += $is_html ? 1 : 0;
				// Media the compiler never opens has its own file budget; the
				// file budget bounds what it parses.
				$media = ! $read_source && ! $report;
				if ( $media && $media_files + 1 > $limits['max_media_files'] ) {
					return new WP_Error( 'static_site_importer_cli_request_bundle_media_file_limit_exceeded', 'Request-bundle media files exceed the 20,000-file compiler media limit.' );
				}
				if ( ! $media && count( $files ) - $media_files + 1 + count( $generated_files ) + count( $inline_expansions ) > $limits['max_files'] ) {
					return new WP_Error( 'static_site_importer_cli_request_bundle_file_limit_exceeded', 'Request-bundle source files and reserved inline expansion files exceed the 5,000-file compiler limit.' );
				}
				$digest = hash_file( 'sha256', $absolute );
				if ( false === $digest ) {
					return new WP_Error( 'static_site_importer_cli_request_bundle_invalid', 'A request-bundle source file could not be verified.' );
				}
				$id           = 'request-bundle-file:' . rawurlencode( $relative );
				$paths[ $id ] = $absolute;
				$files[]      = array(
					'path'              => $relative,
					'payload_reference' => array(
						'schema' => 'blocks-engine/payload-reference/v1',
						'id'     => $id,
						'bytes'  => $bytes,
						'sha256' => $digest,
					),
				);
				if ( $deferred && preg_match( '/\.html?$/i', $relative ) ) {
					$files[ array_key_last( $files ) ] = array(
						'path'    => $relative,
						'content' => Static_Site_Importer_Deferred_Media_Stage::source_references( (string) file_get_contents( $absolute ), $deferred ), // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Bounded document only; never media bytes.
					);
				}
				if ( $report ) {
					$report_bytes += $bytes;
				} elseif ( $read_source ) {
					$total_bytes += $bytes;
				} else {
					$media_bytes += $bytes;
					++$media_files;
				}
				$generated_files += $inline_expansions;
			}
		} catch ( UnexpectedValueException | RuntimeException $error ) {
			return new WP_Error( 'static_site_importer_cli_request_bundle_invalid', $error->getMessage() );
		}
		if ( empty( $files ) ) {
			return new WP_Error( 'static_site_importer_cli_request_bundle_invalid', 'The request-bundle source tree contains no static files.' );
		}
		$limits = static_site_importer_cli_request_bundle_limits( $route_documents );
		if ( $report_bytes > $limits['max_report_total_bytes'] ) {
			return static_site_importer_cli_request_bundle_report_total_error( $report_bytes, $limits['max_report_total_bytes'] );
		}
		usort( $files, static fn( array $left, array $right ): int => strcmp( $left['path'], $right['path'] ) );
		return array(
			'files'           => $files,
			'compiler_limits' => array(
				'max_files'              => count( $files ) - $media_files + count( $generated_files ),
				'max_media_files'        => max( 1, $media_files ),
				'max_file_bytes'         => $limits['max_file_bytes'],
				'max_total_bytes'        => min( $limits['compiler_max_total_bytes'], $limits['max_total_bytes'] + min( $limits['generated_bytes_headroom'], $limits['max_total_bytes'] ) ),
				'max_media_file_bytes'   => $limits['max_media_file_bytes'],
				'max_media_total_bytes'  => $limits['max_media_total_bytes'],
				'max_report_file_bytes'  => $limits['max_report_file_bytes'],
				'max_report_total_bytes' => $limits['max_report_total_bytes'],
			),
			'payload_reader'  => new class( $paths ) implements \Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\PayloadReader {
				/** @param array<string,string> $paths */
				public function __construct( private array $paths ) {}
				public function read( array $reference ): string {
					$id   = (string) $reference['id'];
					$path = $this->paths[ $id ] ?? '';
					$real = '' !== $path && ! is_link( $path ) ? realpath( $path ) : false;
					$data = $path === $real ? file_get_contents( $path ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads a verified CLI request-bundle payload on demand.
					if ( false === $data ) {
						// ssi-error-class: operational
						throw new RuntimeException( 'The request-bundle payload is unavailable.' );
					}
					return $data;
				}
			},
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
		$receipt = json_decode( (string) file_get_contents( $receipt_path ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- CLI reads a bounded operator-staged capture receipt.
		return is_array( $receipt ) && 'blocks-engine-capture/capture-receipt/v1' === ( $receipt['schema'] ?? null ) ? $receipt : null;
	}
}

if ( ! function_exists( 'static_site_importer_cli_capture_website_root' ) ) {
	/**
	 * Resolve a Blocks Engine capture directory to the website tree its receipt declares.
	 *
	 * A capture directory holds the raw capture bundle beside its portable
	 * `websiteRoot` export; only the export is an importable site. Any other
	 * directory is returned unchanged.
	 *
	 * @return string|WP_Error
	 */
	function static_site_importer_cli_capture_website_root( string $directory ) {
		$receipt = static_site_importer_cli_capture_receipt( $directory );
		if ( null === $receipt ) {
			return $directory;
		}
		$root     = $receipt['websiteRoot'] ?? 'website';
		$segments = is_string( $root ) ? explode( '/', $root ) : array( '' );
		$resolved = realpath( $directory . DIRECTORY_SEPARATOR . ( is_string( $root ) ? $root : '' ) );
		if ( array_intersect( $segments, array( '', '.', '..' ) ) || false === $resolved || ! str_starts_with( $resolved, $directory . DIRECTORY_SEPARATOR ) || ! is_dir( $resolved ) || is_link( $directory . DIRECTORY_SEPARATOR . $root ) ) {
			return new WP_Error( 'static_site_importer_cli_capture_website_root_invalid', 'The capture receipt must declare websiteRoot as a website directory inside the capture.' );
		}
		return $resolved;
	}
}

if ( ! function_exists( 'static_site_importer_cli_capture_receipt_reports' ) ) {
	/**
	 * The capture-root-relative report paths a capture receipt declares.
	 *
	 * Returns null when the directory is not a capture or its receipt declares
	 * no `reports`; otherwise the safe-relative paths, normalized by the same
	 * rules as a caller's `metadata.reports`.
	 *
	 * @return array<int,string>|null
	 */
	function static_site_importer_cli_capture_receipt_reports( string $directory ): ?array {
		$receipt = static_site_importer_cli_capture_receipt( $directory );
		if ( ! is_array( $receipt['reports'] ?? null ) ) {
			return null;
		}
		return array_keys( static_site_importer_cli_request_bundle_declared_reports( $receipt['reports'] ) );
	}
}

if ( ! function_exists( 'static_site_importer_cli_capture_receipt_source_url' ) ) {
	/**
	 * The http(s) URL a capture receipt records as its source, or ''.
	 *
	 * Captured pages keep links to their own site as absolute URLs; the
	 * compiler resolves those against this origin only when it knows it.
	 */
	function static_site_importer_cli_capture_receipt_source_url( string $directory ): string {
		$url   = static_site_importer_cli_capture_receipt( $directory )['source']['url'] ?? null;
		$parts = is_string( $url ) ? parse_url( $url ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- CLI helpers run without WordPress URL helpers.
		return is_array( $parts ) && in_array( strtolower( (string) ( $parts['scheme'] ?? '' ) ), array( 'http', 'https' ), true ) && '' !== (string) ( $parts['host'] ?? '' ) && ! isset( $parts['user'] ) ? $url : '';
	}
}

if ( ! function_exists( 'static_site_importer_cli_prepare_request_bundle' ) ) {
	/** Register the server-owned resolver for a source staged beside the explicit request. */
	function static_site_importer_cli_prepare_request_bundle( array $input, string $request_path ) {
		$source    = isset( $input['source'] ) && is_array( $input['source'] ) ? $input['source'] : array();
		$reference = (string) ( $source['ref'] ?? '' );
		if ( ! str_starts_with( $reference, 'request-bundle:' ) ) {
			return $input;
		}
		$type = (string) ( $source['type'] ?? '' );
		if ( ! in_array( $type, array( 'files', 'zip', 'figma' ), true ) ) {
			return new WP_Error( 'static_site_importer_cli_request_bundle_type_invalid', 'Request-bundle references support files, zip, and figma sources.' );
		}
		$resolved_path = static_site_importer_cli_request_bundle_path( $request_path, $reference );
		if ( is_wp_error( $resolved_path ) ) {
			return $resolved_path;
		}
		$metadata = isset( $source['metadata'] ) && is_array( $source['metadata'] ) ? $source['metadata'] : array();
		// A source that declares its capture receipt as a report is already the
		// staged artifact: the receipt sits beside the website tree, so its
		// `websiteRoot` describes the original capture, not this directory.
		$receipt_declared = isset( static_site_importer_cli_request_bundle_declared_reports( isset( $metadata['reports'] ) && is_array( $metadata['reports'] ) ? $metadata['reports'] : array() )['capture-receipt.json'] );
		$report_root      = '';
		if ( 'files' === $type && is_dir( $resolved_path ) && ! $receipt_declared ) {
			$capture_root  = (string) realpath( $resolved_path );
			$resolved_path = static_site_importer_cli_capture_website_root( $resolved_path );
			if ( is_wp_error( $resolved_path ) ) {
				return $resolved_path;
			}
			// A raw capture directory names its evidence sidecars in the receipt;
			// a caller-declared `metadata.reports` always wins over it.
			$capture_reports = ! isset( $metadata['reports'] ) ? static_site_importer_cli_capture_receipt_reports( $capture_root ) : null;
			if ( null !== $capture_reports ) {
				$metadata['reports'] = $capture_reports;
				$report_root         = $capture_root;
			}
			// The capture's source origin travels as artifact provenance; a
			// caller-declared one always wins over it.
			$capture_source_url = static_site_importer_cli_capture_receipt_source_url( $capture_root );
			if ( '' !== $capture_source_url && ! isset( $metadata['provenance']['source_url'] ) ) {
				$metadata['provenance'] = array( 'source_url' => $capture_source_url ) + ( isset( $metadata['provenance'] ) && is_array( $metadata['provenance'] ) ? $metadata['provenance'] : array() );
			}
		}
		$queue_root = isset( $capture_root ) ? $capture_root : dirname( $resolved_path );
		if ( 'files' === $type && Static_Site_Importer_Deferred_Media_Stage::queue( $queue_root ) ) {
			$input['source_metadata']['deferred_media'] = array( 'root' => $queue_root );
		}
		$bundle = 'files' === $type ? static_site_importer_cli_request_bundle_files( $resolved_path, isset( $metadata['reports'] ) && is_array( $metadata['reports'] ) ? $metadata['reports'] : array(), $report_root ) : null;
		if ( '' !== $report_root && is_array( $bundle ) ) {
			// Declare only the reports the capture actually holds.
			$metadata['reports'] = array_values( array_intersect( $metadata['reports'], array_column( $bundle['files'], 'path' ) ) );
		}
		if ( is_wp_error( $bundle ) ) {
			return $bundle;
		}
		if ( in_array( $type, array( 'zip', 'figma' ), true ) && ! is_file( $resolved_path ) ) {
			return new WP_Error( 'static_site_importer_cli_request_bundle_invalid', 'A zip or figma request-bundle reference must resolve to a regular file.' );
		}
		if ( function_exists( 'add_filter' ) ) {
			add_filter(
				'static_site_importer_resolve_source_reference',
				static function ( $resolved, string $candidate, string $candidate_type ) use ( $reference, $resolved_path, $type, $bundle, $metadata ) {
					if ( null !== $resolved || $reference !== $candidate || $type !== $candidate_type ) {
						return $resolved;
					}
					if ( 'files' === $type ) {
						$metadata['compiler_limits'] = $bundle['compiler_limits'];
						return array(
							'source'         => array(
								'type'     => 'files',
								'files'    => $bundle['files'],
								'metadata' => $metadata,
							),
							'payload_reader' => $bundle['payload_reader'],
							'provenance'     => array( 'transport' => 'cli-request-bundle' ),
						);
					}
					if ( 'figma' === $type ) {
						return array(
							'source'     => array(
								'type'       => 'figma',
								'figma_file' => array(
									'name'        => basename( $resolved_path ),
									'staged_path' => $resolved_path,
								),
							),
							'provenance' => array( 'transport' => 'cli-request-bundle' ),
						);
					}
					return array(
						'source'     => array(
							'type' => 'zip',
							'zip'  => array(
								'name'        => basename( $resolved_path ),
								'staged_path' => $resolved_path,
							),
						),
						'provenance' => array( 'transport' => 'cli-request-bundle' ),
					);
				},
				10,
				3
			);
		}
		$input['_cli_request_bundle_dir'] = realpath( dirname( $request_path ) );
		return $input;
	}
}

if ( ! function_exists( 'static_site_importer_cli_import_options' ) ) {
	/** @param array<string,mixed> $assoc_args @return array<string,mixed> */
	function static_site_importer_cli_import_options( array $assoc_args ): array {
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
			'allow_missing_woocommerce'    => isset( $assoc_args['allow-missing-woocommerce'] ),
			'allow_omitted_pages'          => isset( $assoc_args['allow-omitted-pages'] ),
			'materialize_dependencies'     => ! isset( $assoc_args['skip-dependency-materialization'] ),
			'report'                       => isset( $assoc_args['report'] ) ? (string) $assoc_args['report'] : '',
			'asset_materialization_policy' => isset( $assoc_args['asset-materialization-policy'] ) ? (string) $assoc_args['asset-materialization-policy'] : '',
			'theme_materialization'        => isset( $assoc_args['theme-materialization'] ) ? (string) $assoc_args['theme-materialization'] : 'block',
		);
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

if ( ! function_exists( 'static_site_importer_cli_read_site_artifact' ) ) {
	/**
	 * Read a site artifact JSON object from an operator-supplied file.
	 *
	 * @return array<string,mixed>|WP_Error
	 */
	function static_site_importer_cli_read_site_artifact( string $path ) {
		$raw      = is_file( $path ) && is_readable( $path ) ? file_get_contents( $path ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- CLI reads an operator-supplied site artifact.
		$artifact = is_string( $raw ) ? json_decode( $raw, true ) : null;
		if ( ! is_array( $artifact ) || ( array() !== $artifact && array_is_list( $artifact ) ) ) {
			return new WP_Error( 'static_site_importer_cli_artifact_invalid', sprintf( 'The site artifact must be a readable JSON object: %s', $path ) );
		}
		return $artifact;
	}
}

if ( ! function_exists( 'static_site_importer_cli_site_artifact_title' ) ) {
	/**
	 * The site title a site artifact declares: `site_title`, `title`, `name`, then `provenance.title`.
	 *
	 * @param array<string,mixed> $artifact
	 */
	function static_site_importer_cli_site_artifact_title( array $artifact ): string {
		$provenance = isset( $artifact['provenance'] ) && is_array( $artifact['provenance'] ) ? $artifact['provenance'] : array();
		foreach ( array( $artifact['site_title'] ?? null, $artifact['title'] ?? null, $artifact['name'] ?? null, $provenance['title'] ?? null ) as $candidate ) {
			if ( is_string( $candidate ) && '' !== trim( $candidate ) ) {
				return trim( $candidate );
			}
		}
		return '';
	}
}

if ( ! function_exists( 'static_site_importer_cli_path_import_input' ) ) {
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
	 * - a `.zip` archive, a single file, or a plain directory.
	 *
	 * @param array<string,mixed> $assoc_args
	 * @return array<string,mixed>|WP_Error
	 */
	function static_site_importer_cli_path_import_input( string $path, array $assoc_args ) {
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
				$candidate = static_site_importer_cli_read_site_artifact( $artifact_path );
				if ( is_wp_error( $candidate ) ) {
					return $candidate;
				}
				if ( 'blocks-engine/php-transformer/site-artifact/v1' === ( $candidate['schema'] ?? null ) ) {
					$artifact = $candidate;
				}
			}
			if ( null === $artifact ) {
				$receipt = static_site_importer_cli_capture_receipt( $real );
				if ( null !== $receipt && is_string( $receipt['title'] ?? null ) ) {
					$title = trim( $receipt['title'] );
				}
				if ( null === $receipt && array() === array_diff( (array) scandir( $real ), array( '.', '..' ) ) ) {
					return new WP_Error( 'static_site_importer_cli_source_empty', sprintf( 'Import source directory is empty: %s', $path ) );
				}
				// A capture root resolves to its receipt's websiteRoot and declared
				// reports when the request bundle is prepared; evidence trees beside
				// them are never read.
				$bundle = 'files';
			}
		} elseif ( is_file( $real ) ) {
			$extension = strtolower( pathinfo( $real, PATHINFO_EXTENSION ) );
			if ( 'json' === $extension ) {
				$artifact = static_site_importer_cli_read_site_artifact( $real );
				if ( is_wp_error( $artifact ) ) {
					return $artifact;
				}
			} elseif ( 'zip' === $extension ) {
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
			$title    = static_site_importer_cli_site_artifact_title( $artifact );
			$metadata = $artifact;
			// The artifact's own theme_materialization is not honored: SSI's
			// default theme materialization applies to every host.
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
		if ( isset( $assoc_args['deadline-seconds'] ) ) {
			$input['import_deadline_seconds'] = $assoc_args['deadline-seconds'];
		}

		if ( null !== $bundle ) {
			// The request bundle resolves beside the source; nothing is written
			// at this path, only its directory is used.
			return static_site_importer_cli_prepare_request_bundle( $input, dirname( $real ) . DIRECTORY_SEPARATOR . 'import-request.json' );
		}
		return $input;
	}
}

if ( ! function_exists( 'static_site_importer_cli_import_input' ) ) {
	/**
	 * Normalize host command arguments into a canonical import ability request.
	 *
	 * @param array<int,string>   $args
	 * @param array<string,mixed> $assoc_args
	 * @return array<string,mixed>|WP_Error
	 */
	function static_site_importer_cli_import_input( array $args, array $assoc_args ) {
		$path        = isset( $args[0] ) ? (string) $args[0] : '';
		$has_path    = '' !== $path;
		$has_request = isset( $assoc_args['request'] );
		$has_url     = isset( $assoc_args['url'] );
		$has_plan    = isset( $assoc_args['plan'] );
		if ( (int) $has_path + (int) $has_request + (int) $has_url + (int) $has_plan > 1 ) {
			return new WP_Error( 'static_site_importer_cli_request_conflict', 'Provide exactly one of <path>, --request, --url, or --plan.' );
		}
		if ( $has_path ) {
			$input = static_site_importer_cli_path_import_input( $path, $assoc_args );
			if ( is_wp_error( $input ) ) {
				return $input;
			}
		} elseif ( $has_request ) {
			$request_path = (string) $assoc_args['request'];
			$input        = static_site_importer_cli_read_request_json( $request_path );
			if ( is_wp_error( $input ) ) {
				return $input;
			}
			$input = static_site_importer_cli_prepare_request_bundle( $input, $request_path );
			if ( is_wp_error( $input ) ) {
				return $input;
			}
			if ( isset( $assoc_args['report'] ) ) {
				$input['report'] = (string) $assoc_args['report'];
			}
		} elseif ( $has_plan ) {
			$plan = static_site_importer_cli_approved_plan( $assoc_args );
			if ( is_wp_error( $plan ) ) {
				return $plan;
			}
			$input         = static_site_importer_cli_import_options( $assoc_args );
			$input['plan'] = $plan;
		} elseif ( $has_url ) {
			$url = trim( (string) $assoc_args['url'] );
			if ( '' === $url ) {
				return new WP_Error( 'static_site_importer_cli_url_invalid', 'Provide a public source URL.' );
			}
			$input           = static_site_importer_cli_import_options( $assoc_args );
			$input['source'] = array(
				'type' => 'url',
				'url'  => $url,
			);
		} else {
			return new WP_Error( 'static_site_importer_cli_request_invalid', 'Import requires a source <path> or --request=<readable JSON request file>.' );
		}
		$operation = (string) ( $input['operation'] ?? 'apply' );
		if ( ! in_array( $operation, array( 'plan', 'apply' ), true ) ) {
			return new WP_Error( 'static_site_importer_invalid_import_operation', 'operation must be plan or apply.' );
		}
		if ( array_key_exists( 'import_deadline_seconds', $input ) && ( ! is_numeric( $input['import_deadline_seconds'] ) || ! is_finite( (float) $input['import_deadline_seconds'] ) || 0 >= (float) $input['import_deadline_seconds'] ) ) {
			return new WP_Error( 'static_site_importer_invalid_import_deadline', 'import_deadline_seconds must be a positive finite number of seconds from the run start.' );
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
}

if ( ! function_exists( 'static_site_importer_cli_import_receipt' ) ) {
	/**
	 * @param array<string,mixed> $result
	 * @return array<string,mixed>
	 */
	function static_site_importer_cli_import_receipt( array $result, int $steps, string $resume_command = '' ): array {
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
		// A failure that left a durable, resumable run names the exact command
		// that continues it.
		$data      = is_array( $result['error']['data'] ?? null ) ? $result['error']['data'] : array();
		$import_id = (string) ( $data['import_id'] ?? '' );
		if ( ! $success && '' !== $resume_command && '' !== $import_id && true === ( $data['resumable'] ?? false ) ) {
			$receipt['resume_command'] = str_replace( '<import-id>', $import_id, $resume_command );
		}
		return $receipt;
	}
}

if ( ! function_exists( 'static_site_importer_cli_import_progress' ) ) {
	/** Project bounded operator progress from the durable artifact-run evidence. */
	function static_site_importer_cli_import_progress( array $result, int $step, float $started_at, string $event, string $resume_command = '' ): array {
		$evidence       = is_array( $result['artifact_run'] ?? null ) ? $result['artifact_run'] : array();
		$progress       = is_array( $evidence['progress'] ?? null ) ? $evidence['progress'] : array();
		$total          = max( 0, (int) ( $progress['page_count'] ?? 0 ) );
		$complete       = min( $total, max( 0, (int) ( $progress['receipt_count'] ?? 0 ) ) );
		$event          = 'heartbeat' === $event ? 'heartbeat' : 'continuation';
		$resume_command = str_replace( '<import-id>', (string) ( $result['import_id'] ?? '' ), $resume_command );
		return array_filter(
			array(
				'schema'              => 'static-site-importer/import-cli-progress/v1',
				'event'               => $event,
				'import_id'           => (string) ( $result['import_id'] ?? '' ),
				'phase'               => (string) ( $evidence['phase'] ?? 'unknown' ),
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
	 * @return array{command:string,options:array<string,mixed>}
	 */
	function static_site_importer_cli_import_fresh_runtime_spec( string $request_path, ?string $memory_limit = null ): array {
		return array(
			'command' => static_site_importer_cli_fresh_runtime_bootstrap( $memory_limit ) . 'static-site-importer import --single-step --request=' . escapeshellarg( $request_path ),
			'options' => array(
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
	if ( ! method_exists( 'WP_CLI', 'get_runner' ) || ! function_exists( 'proc_open' ) ) {
		return WP_CLI::runcommand( $spec['command'], $spec['options'] );
	}
	$command = escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( (string) $_SERVER['argv'][0] );
	// Preserve the same runtime flags as runcommand(), including --require.
	if ( function_exists( 'WP_CLI\Utils\assoc_args_to_str' ) ) {
		// @phpstan-ignore class.notFound (WP-CLI's Configurator is provided by the CLI runtime.)
		list( , , $runtime_config ) = WP_CLI::get_configurator()->parse_args( array_slice( (array) $_SERVER['argv'], 1 ) );
		foreach ( $runtime_config as $key => $value ) {
			if ( preg_match( '|^--' . preg_quote( $key, '|' ) . '=?|', $spec['command'] ) ) {
				unset( $runtime_config[ $key ] );
			}
		}
		$command .= ' ' . \WP_CLI\Utils\assoc_args_to_str( $runtime_config );
	}
	$descriptors = array(
		0 => STDIN,
		1 => array( 'pipe', 'w' ),
		2 => array( 'pipe', 'w' ),
	);
	$process     = proc_open( $command . ' ' . $spec['command'], $descriptors, $pipes ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- Isolated CLI step with live progress.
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

if ( ! function_exists( 'static_site_importer_cli_run_stateful_import_step' ) ) {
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
	function static_site_importer_cli_run_stateful_import_step( array $input, string $state_path ): array {
		$state = static_site_importer_cli_read_import_state( $state_path );
		if ( is_wp_error( $state ) ) {
			return static_site_importer_cli_import_error( (string) $state->get_error_code(), $state->get_error_message() );
		}

		// A completed run replays its receipt. Repeating the command must not
		// start a second import over a site the first one already produced.
		if ( isset( $state['terminal'] ) && is_array( $state['terminal'] ) ) {
			return $state['terminal'];
		}

		if ( isset( $state['input'] ) && is_array( $state['input'] ) ) {
			$input = $state['input'];
		}

		// static_site_importer_cli_import() is declared `: array`, so the shape
		// guard the host loop needs around its injectable `$invoke` would be
		// dead code here.
		$result = static_site_importer_cli_import( $input );

		if ( empty( $result['continuation'] ) ) {
			$persisted = static_site_importer_cli_write_import_state( $state_path, array( 'terminal' => $result ) );

			return is_wp_error( $persisted )
				? static_site_importer_cli_import_error( (string) $persisted->get_error_code(), $persisted->get_error_message() )
				: $result;
		}

		if ( '' === (string) ( $result['import_id'] ?? '' ) ) {
			return static_site_importer_cli_import_error( 'static_site_importer_cli_import_id_missing', 'A continuation did not include an opaque import_id.' );
		}

		$persisted = static_site_importer_cli_write_import_state(
			$state_path,
			array( 'input' => static_site_importer_cli_next_import_input( $input, $result ) )
		);

		return is_wp_error( $persisted )
			? static_site_importer_cli_import_error( (string) $persisted->get_error_code(), $persisted->get_error_message() )
			: $result;
	}
}

if ( ! function_exists( 'static_site_importer_cli_read_import_state' ) ) {
	/**
	 * Read host-owned continuation state.
	 *
	 * An absent file is a first invocation, not an error.
	 *
	 * @param string $state_path Absolute path to the state file.
	 * @return array<string,mixed>|WP_Error
	 */
	function static_site_importer_cli_read_import_state( string $state_path ) {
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
}

if ( ! function_exists( 'static_site_importer_cli_write_import_state' ) ) {
	/**
	 * Persist host-owned continuation state.
	 *
	 * @param string              $state_path Absolute path to the state file.
	 * @param array<string,mixed> $state      State to persist.
	 * @return true|WP_Error
	 */
	function static_site_importer_cli_write_import_state( string $state_path, array $state ) {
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
}

if ( ! function_exists( 'static_site_importer_cli_next_import_input' ) ) {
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
	function static_site_importer_cli_next_import_input( array $input, array $result ): array {
		$input = static_site_importer_cli_apply_import_id( $input, (string) ( $result['import_id'] ?? '' ) );
		if ( 'dependencies_prepared' === ( $result['continuation_reason'] ?? '' ) ) {
			$prepared                              = is_array( $result['result'] ?? null ) ? $result['result'] : array();
			$input['runtime_lifecycle_phase']      = 'resume';
			$input['runtime_lifecycle_request_id'] = (string) ( $prepared['fresh_runtime']['request_id'] ?? '' );
			$input['runtime_lifecycle_checkpoint'] = (string) ( $prepared['fresh_runtime']['lifecycle_checkpoint_id'] ?? $prepared['runtime_lifecycle_checkpoint'] ?? '' );
		}

		return $input;
	}
}

if ( ! function_exists( 'static_site_importer_cli_run_import_host' ) ) {
	/**
	 * Drive ability steps until a terminal result.
	 *
	 * The host continues while each step advances the durable run, so import
	 * size never exhausts a fixed step budget. It stops when the run stalls:
	 * {@see static_site_importer_cli_import_stall_limit()} consecutive
	 * continuations that report no progress. An operator `$max_steps` adds an
	 * explicit hard cap.
	 *
	 * @param array<string,mixed> $input
	 * @return array<string,mixed>
	 */
	function static_site_importer_cli_run_import_host( array $input, ?callable $invoke = null, int $max_steps = 0, ?callable $emit_progress = null, string $resume_command = '' ): array {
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
				$emit_progress( static_site_importer_cli_import_progress( $previous, $steps, $started_at, 'heartbeat', $resume_command ) );
			}
			$publish = static function ( array $progress ) use ( $emit_progress, $steps, $started_at, $resume_command ): void {
				if ( null !== $emit_progress ) {
					$emit_progress( static_site_importer_cli_import_progress( $progress, $steps, $started_at, 'heartbeat', $resume_command ) );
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
				return static_site_importer_cli_import_receipt( $result, $steps, $resume_command );
			}
			$import_id = (string) ( $result['import_id'] ?? '' );
			if ( '' === $import_id ) {
				return static_site_importer_cli_import_receipt(
					static_site_importer_cli_import_error( 'static_site_importer_cli_import_id_missing', 'A continuation did not include an opaque import_id.' ),
					$steps
				);
			}
			if ( null !== $emit_progress ) {
				$emit_progress( static_site_importer_cli_import_progress( $result, $steps, $started_at, 'continuation', $resume_command ) );
			}
			$next        = static_site_importer_cli_import_progress_fingerprint( $result );
			$stalled     = $next === $fingerprint ? $stalled + 1 : 0;
			$fingerprint = $next;
			if ( $stalled >= static_site_importer_cli_import_stall_limit() ) {
				return static_site_importer_cli_import_receipt(
					static_site_importer_cli_import_resumable_error( 'static_site_importer_cli_continuation_stalled', 'The import stopped advancing across consecutive continuation steps.', $import_id ),
					$steps,
					$resume_command
				);
			}
			$input    = static_site_importer_cli_next_import_input( $input, $result );
			$previous = $result;
		}
		return static_site_importer_cli_import_receipt(
			static_site_importer_cli_import_resumable_error( 'static_site_importer_cli_continuation_bound_exceeded', 'The import exceeded its operator step bound.', (string) ( $previous['import_id'] ?? '' ) ),
			$max_steps,
			$resume_command
		);
	}
}

if ( ! function_exists( 'static_site_importer_cli_import_resume_command' ) ) {
	/** Build the exact command that resumes a durable CLI import. */
	function static_site_importer_cli_import_resume_command( array $assoc_args, string $import_id, array $args = array() ): string {
		$parts = array( 'wp', 'static-site-importer', 'import' );
		foreach ( array_slice( $args, 0, 1 ) as $path ) {
			$real    = realpath( (string) $path );
			$parts[] = escapeshellarg( false === $real ? (string) $path : $real );
		}
		foreach ( $assoc_args as $key => $value ) {
			// `state` is the externally driven mode's own bookkeeping; a durable
			// resume command carries the import id instead.
			if ( in_array( $key, array( 'import-id', 'max-steps', 'single-step', 'state' ), true ) ) {
				continue;
			}
			$parts[] = is_bool( $value ) ? ( $value ? '--' : '--no-' ) . $key : '--' . $key . '=' . escapeshellarg( (string) $value );
		}
		$parts[] = '--import-id=' . $import_id;
		return implode( ' ', $parts );
	}
}

if ( ! function_exists( 'static_site_importer_cli_emit_import_receipt' ) ) {
	/** @param array<string,mixed> $receipt */
	function static_site_importer_cli_emit_import_receipt( array $receipt, string $receipt_path = '' ): void {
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
}

if ( ! function_exists( 'static_site_importer_cli_emit_import_progress' ) ) {
	/** @param array<string,mixed> $progress */
	function static_site_importer_cli_emit_import_progress( array $progress ): void {
		$json = wp_json_encode( $progress, JSON_UNESCAPED_SLASHES );
		if ( false === $json ) {
			WP_CLI::error( 'Failed to encode import progress.' );
		}
		WP_CLI::line( (string) $json );
	}
}

if ( ! function_exists( 'static_site_importer_cli_emit_import_step' ) ) {
	/** @param array<string,mixed> $result */
	function static_site_importer_cli_emit_import_step( array $result ): void {
		$json = wp_json_encode( $result, JSON_UNESCAPED_SLASHES );
		if ( false === $json ) {
			WP_CLI::error( 'Failed to encode import step result.' );
		}
		WP_CLI::line( (string) $json );
		if ( empty( $result['success'] ) ) {
			WP_CLI::halt( 1 );
		}
	}
}

if ( ! function_exists( 'static_site_importer_cli_import_command' ) ) {
	/** Canonical host command for static-site-importer/import: `import <path>` with host facts, or `--request`, `--url` or `--plan`. */
	function static_site_importer_cli_import_command( array $args, array $assoc_args ): void {
		$receipt_path = isset( $assoc_args['receipt'] ) ? (string) $assoc_args['receipt'] : '';
		$input        = static_site_importer_cli_import_input( $args, $assoc_args );
		if ( is_wp_error( $input ) ) {
			static_site_importer_cli_emit_import_receipt(
				static_site_importer_cli_import_receipt(
					static_site_importer_cli_import_error( (string) $input->get_error_code(), $input->get_error_message() ),
					0
				),
				$receipt_path
			);
			return;
		}
		if ( isset( $assoc_args['single-step'] ) ) {
			$started_at = microtime( true );
			$publish    = static function ( array $result ) use ( $started_at ): void {
				static_site_importer_cli_emit_import_progress( static_site_importer_cli_import_progress( $result, 1, $started_at, 'heartbeat' ) );
			};
			add_action( 'static_site_importer_direct_artifact_progress', $publish );
			try {
				$state_path = isset( $assoc_args['state'] ) ? (string) $assoc_args['state'] : '';
				if ( '' === $state_path ) {
					static_site_importer_cli_emit_import_step( static_site_importer_cli_import( $input ) );
					return;
				}
				static_site_importer_cli_emit_import_step(
					static_site_importer_cli_run_stateful_import_step( $input, $state_path )
				);
			} finally {
				remove_action( 'static_site_importer_direct_artifact_progress', $publish );
			}
			return;
		}
		$max_steps      = isset( $assoc_args['max-steps'] ) ? (int) $assoc_args['max-steps'] : 0;
		$resume_command = static_site_importer_cli_import_resume_command( $assoc_args, '<import-id>', $args );
		static_site_importer_cli_emit_import_receipt(
			static_site_importer_cli_run_import_host(
				$input,
				null,
				$max_steps,
				'static_site_importer_cli_emit_import_progress',
				$resume_command
			),
			$receipt_path
		);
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
				'allow_missing_woocommerce'            => isset( $assoc_args['allow-missing-woocommerce'] ),
				'allow_omitted_pages'                  => isset( $assoc_args['allow-omitted-pages'] ),
				'require_proven_dynamic_client_assets' => ! isset( $assoc_args['allow-unproven-dynamic-client-assets'] ),
			);
			$input = static_site_importer_cli_apply_client_script_args( $input, $assoc_args );
			if ( isset( $assoc_args['host-staged-dependencies'] ) ) {
				$input['materialize_dependencies'] = false;
			}
			$output = isset( $assoc_args['output'] ) ? (string) $assoc_args['output'] : '';
			if ( isset( $assoc_args['artifact-dir'] ) ) {
				$input['artifact_dir'] = (string) $assoc_args['artifact-dir'];
			}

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

			$result = Static_Site_Importer_Validation_Runtime::validate_artifact( $input );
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
		),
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

function static_site_importer_cli_fresh_runtime_bootstrap( ?string $memory_limit = null ): string {
	$memory_limit = trim( null === $memory_limit ? (string) ini_get( 'memory_limit' ) : $memory_limit );
	return '' === $memory_limit ? '' : '--exec=' . escapeshellarg( 'ini_set( "memory_limit", ' . wp_json_encode( $memory_limit ) . ' );' ) . ' ';
}

/** Describe a malformed fresh-runtime response with bounded process evidence. */
function static_site_importer_cli_invalid_step_message( $result ): string {
	$return_code = is_object( $result ) ? (int) ( $result->return_code ?? 0 ) : 0;
	$stderr      = is_object( $result ) ? trim( (string) ( $result->stderr ?? '' ) ) : '';
	$stderr      = preg_replace( '/^(?:PHP\s+)?(?:Deprecated|Notice):.*$/mi', '', $stderr ) ?? '';
	$stderr      = substr( preg_replace( '/\s+/', ' ', trim( $stderr ) ) ?? '', 0, 1000 );
	$killed      = static_site_importer_cli_exit_code_is_sigkill( $return_code ) ? ' (killed by signal 9, likely out of memory)' : '';
	return sprintf( 'A fresh import runtime exited with code %d%s without a JSON response.', $return_code, $killed ) . ( '' === $stderr ? '' : ' ' . $stderr );
}
