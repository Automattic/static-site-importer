<?php
/**
 * Parallel compile-worker orchestration for WP-CLI direct-artifact imports.
 *
 * @package StaticSiteImporter
 */

/**
 * Sizes, spawns and collects isolated WP-CLI receipt workers that compile
 * retained artifact pages concurrently.
 */
final class Static_Site_Importer_Compile_Workers {

	/** Size compile concurrency from byte budgets, without reading runtime state. */
	public static function count( ?int $available, int $budget, int $reserve ): int {
		return null === $available ? 4 : min( 4, max( 1, (int) floor( ( $available - $reserve ) / max( 1, $budget ) ) ) );
	}

	/**
	 * Run bounded receipt workers concurrently; return null when process spawning is unavailable.
	 *
	 * Success is true, or an array with the worker memory peak and any stalled_workers
	 * whose unpublished pages must be omitted after adopting receipts. Bounds carry the absolute run
	 * deadline and the entrypoint page id. The deadline applies only to shards
	 * that do not contain the entrypoint.
	 *
	 * At most $workers shards run at once, dispatched in the given order as
	 * workers free up; null runs every shard at once.
	 *
	 * A worker killed by SIGKILL most likely met the out-of-memory killer while
	 * its siblings held memory too, so its shard is retried on its own, one shard
	 * at a time. Workers skip receipts they already published, so a retry only
	 * compiles the pages the killed worker did not finish.
	 */
	public static function fanout( string $import_id, array $shards, ?int $workers = null, array $bounds = array() ) {
		if ( ! function_exists( 'proc_open' ) || empty( $_SERVER['argv'][0] ) ) {
			return null;
		}
		$run = self::run( $import_id, $shards, $workers, $bounds );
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
				$retry           = self::run( $import_id, array( $index => $shards[ $index ] ), null, $bounds );
				$stalled_workers = array_merge( $stalled_workers, $retry['stalled_workers'] );
				if ( isset( $retry['results'][ $index ] ) ) {
					$results[ $index ] = $retry['results'][ $index ];
				}
			}
		}

		$failures      = array();
		$first_failure = '';
		$peak          = 0;
		foreach ( $results as $index => $result ) {
			// The worker's final JSON line is already in the bounded subprocess output.
			if ( preg_match( '/^\{(?:"success":true,"published":\d+,)?"peak_memory_bytes":(\d+)\}\r?$/m', $result['output'], $match ) ) {
				$peak = max( $peak, (int) $match[1] );
			}
			if ( 0 === $result['signal'] && 0 === $result['exitcode'] ) {
				continue;
			}
			$outcome = 0 !== $result['signal']
				? sprintf( 'was killed by signal %d%s', $result['signal'], self::signal_hint( $result['signal'] ) )
				: sprintf( 'exited with status %d', $result['exitcode'] );
			if ( empty( $failures ) ) {
				$first_failure = sprintf( 'Compile worker %d of %d %s', (int) $index + 1, count( $shards ), $outcome );
				// A signal is the cause; whatever the worker printed before it died is not.
				$cause = 0 === $result['signal'] ? self::failure_cause( $result['error'], $result['output'] ) : '';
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
				array(
					'worker_errors'     => array_slice( $failures, 0, 4 ),
					'peak_memory_bytes' => $peak,
				)
			);
		}
		if ( empty( $stalled_workers ) && 0 === $peak ) {
			return true;
		}
		return array(
			'stalled_workers'   => $stalled_workers,
			'peak_memory_bytes' => $peak,
		);
	}

	/**
	 * Run one receipt worker per shard and collect how each ended.
	 *
	 * Shards start in order, at most $concurrency at a time; each finished worker
	 * frees its slot for the next pending shard.
	 *
	 * @param string                 $import_id   Retained run id.
	 * @param array<int|string,array> $shards      Page id shards keyed by worker index, in dispatch order.
	 * @param int|null               $concurrency Maximum concurrent workers; null runs every shard at once.
	 * @param array                  $bounds      Optional absolute run deadline and exempt entry_id.
	 * @return array{spawn_error:bool,results:array<int|string,array{signal:int,exitcode:int,error:string,output:string}>,stalled_workers:array}
	 */
	public static function run( string $import_id, array $shards, ?int $concurrency = null, array $bounds = array() ): array {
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
				$worker_deadline = in_array( $bounds['entry_id'] ?? null, $page_ids, true ) ? null : ( $bounds['deadline'] ?? null );
				if ( null !== $worker_deadline && microtime( true ) >= $worker_deadline ) {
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
				$spawned = self::spawn( $base_command, $import_id, $page_ids );
				if ( null === $spawned ) {
					$spawn_error = true;
					break;
				}
				$spawned['page_ids']   = $page_ids;
				$spawned['started_at'] = microtime( true );
				$spawned['deadline']   = $worker_deadline;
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
					// can take minutes on slow runtimes. The run deadline only
					// stops optional work; the host bounds the entrypoint worker.
					if ( null === $worker['deadline'] || $now < $worker['deadline'] ) {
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

	/**
	 * Start one receipt worker for a page shard.
	 *
	 * @param string[] $base_command WP-CLI command prefix.
	 * @param string   $import_id    Retained run id.
	 * @param array    $page_ids     Page ids the worker compiles.
	 * @return array{process:resource,pipes:array,output:string,error:string}|null Null when the process could not start.
	 */
	public static function spawn( array $base_command, string $import_id, array $page_ids ): ?array {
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

	/**
	 * Suffix naming the likely reason a process died from a signal. SIGKILL (9)
	 * is the out-of-memory killer's signature.
	 *
	 * @param int $signal Terminating signal.
	 * @return string Suffix, or '' when the signal has no known likely cause.
	 */
	private static function signal_hint( int $signal ): string {
		return 9 === $signal ? ' (likely out of memory)' : '';
	}

	/**
	 * The line that says why a compile worker died: the last PHP fatal, uncaught
	 * exception or WP-CLI error it printed, else its last line of stderr, else of
	 * stdout. One line; the public projection redacts and bounds it further.
	 *
	 * @param string $stderr Worker stderr tail.
	 * @param string $stdout Worker stdout tail.
	 * @return string Cause, or '' when the worker printed nothing.
	 */
	public static function failure_cause( string $stderr, string $stdout ): string {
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
