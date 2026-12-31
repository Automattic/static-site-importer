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

	/** CPUs assumed where the host's count cannot be read, and the most workers started where its free memory cannot. */
	private const ASSUMED_CPUS = 4;

	/** Existing worker estimate when PHP has no memory limit. */
	private const UNLIMITED_WORKER_BYTES = 768 * 1024 * 1024;

	/** Round up the native overhead from #4769: 1047 MiB RSS at a 1024 MiB PHP limit. */
	private const WORKER_MARGIN_BYTES = 32 * 1024 * 1024;

	/** Leave room for the OS and other host activity beyond the importer's observed RSS. */
	private const SYSTEM_MARGIN_BYTES = 256 * 1024 * 1024;

	/** Emergency headroom to shed a worker before the host runs out of memory. */
	private const LOW_MEMORY_BYTES = 64 * 1024 * 1024;

	/** Check for pressure twice a second, independent of the pipe poll. */
	private const MEMORY_POLL_SECONDS = 0.5;

	/**
	 * Size compile concurrency for this host. This is the only owner of the
	 * worker count; run policy carries the result without another bound.
	 *
	 * @return array{compile_workers:int,compile_cpus:int|null,compile_memory:array{available_bytes:int|null,budget_bytes:int,reserve_bytes:int}}
	 */
	public static function size(): array {
		$memory = array(
			'available_bytes' => self::available_bytes(),
			'budget_bytes'    => self::worker_budget(),
			'reserve_bytes'   => self::reserve_bytes(),
		);
		$cpus   = self::available_cpus();
		return array(
			'compile_workers' => self::count( $memory['available_bytes'], $memory['budget_bytes'], $memory['reserve_bytes'], $cpus ),
			'compile_cpus'    => $cpus,
			'compile_memory'  => $memory,
		);
	}

	/**
	 * Workers that both the CPUs and the free memory allow, without reading runtime state.
	 *
	 * @param int|null $available Free memory in bytes; null when unreadable.
	 * @param int      $budget    Memory budget of one worker in bytes.
	 * @param int      $reserve   Memory the coordinator keeps in bytes.
	 * @param int|null $cpus      CPUs this process may use; null when unreadable.
	 */
	public static function count( ?int $available, int $budget, int $reserve, ?int $cpus ): int {
		$cpus = max( 1, $cpus ?? self::ASSUMED_CPUS );
		if ( null === $available ) {
			// Without a memory bound, more CPUs are no reason to start more workers.
			return min( self::ASSUMED_CPUS, $cpus );
		}
		return min( $cpus, max( 1, (int) floor( ( $available - $reserve ) / max( 1, $budget ) ) ) );
	}

	/**
	 * CPUs this process may use: its affinity mask, bounded by any cgroup CPU
	 * quota on its group or a parent. Null when the CPU count is unreadable.
	 *
	 * @param string $root Filesystem root holding /proc and the cgroup mounts.
	 */
	public static function available_cpus( string $root = '' ): ?int {
		$cpus = null;
		if ( preg_match( '/^Cpus_allowed_list:\s*([\d,-]+)\s*$/m', self::probe( $root . '/proc/self/status' ), $match ) ) {
			$cpus = 0;
			foreach ( explode( ',', $match[1] ) as $range ) {
				$ends  = array_map( 'intval', explode( '-', $range ) );
				$cpus += max( 0, end( $ends ) - $ends[0] + 1 );
			}
		} elseif ( '' === $root && 'Darwin' === PHP_OS_FAMILY ) {
			$cpus = (int) self::darwin_probe( array( '/usr/sbin/sysctl', '-n', 'hw.logicalcpu' ) );
		}
		if ( null === $cpus || $cpus < 1 ) {
			return null;
		}
		$quotas = array();
		foreach ( self::cgroups( $root ) as $cgroup ) {
			// A parent's quota binds its children, which do not repeat it.
			for ( $group = $cgroup['group']; true; $group = dirname( $group ) ) {
				$directory = $root . rtrim( $cgroup['mount'] . $group, '/' );
				if ( $cgroup['v2'] ) {
					$quotas[] = explode( ' ', trim( self::probe( $directory . '/cpu.max' ) ) );
				} else {
					$quotas[] = array( trim( self::probe( $directory . '/cpu.cfs_quota_us' ) ), trim( self::probe( $directory . '/cpu.cfs_period_us' ) ) );
				}
				if ( '/' === $group ) {
					break;
				}
			}
		}
		foreach ( $quotas as $quota ) {
			// "max" (v2) and -1 (v1) mean unlimited.
			if ( ctype_digit( $quota[0] ) && 0 < (int) ( $quota[1] ?? 0 ) ) {
				$cpus = min( $cpus, max( 1, (int) ceil( (int) $quota[0] / (int) $quota[1] ) ) );
			}
		}
		return $cpus;
	}

	/** PHP's allocation limit does not include native allocations. */
	private static function worker_budget(): int {
		$limit = ini_parse_quantity( (string) ini_get( 'memory_limit' ) );
		return ( 0 < $limit ? $limit : self::UNLIMITED_WORKER_BYTES ) + self::WORKER_MARGIN_BYTES;
	}

	/** Protect the coordinator and its waiting PHP launcher, not just the PHP heap. */
	private static function reserve_bytes(): int {
		$status = self::probe( '/proc/self/status' );
		$held   = self::status_bytes( $status, 'VmRSS' ) ?? memory_get_usage( true );
		if ( preg_match( '/^PPid:\s+(\d+)$/m', $status, $match ) ) {
			$parent = '/proc/' . $match[1];
			$php    = realpath( '/proc/self/exe' );
			if ( false !== $php && realpath( $parent . '/exe' ) === $php ) {
				$held += self::status_bytes( self::probe( $parent . '/status' ), 'VmRSS' ) ?? 0;
			}
		}
		return $held + self::SYSTEM_MARGIN_BYTES;
	}

	/**
	 * Memory the running workers can still consume before reaching their budgets.
	 *
	 * @param array $processes   Running workers, with PIDs from the process poll.
	 * @param int   $budget      Memory budget per worker in bytes.
	 */
	private static function remaining_worker_bytes( array $processes, int $budget ): int {
		$remaining = 0;
		foreach ( $processes as $worker ) {
			// Credit anonymous RSS only, not shared libraries or reclaimable cache.
			// A new worker not yet polled (or unreadable RSS) gets the full budget.
			$held       = isset( $worker['pid'] ) ? self::status_bytes( self::probe( '/proc/' . $worker['pid'] . '/status' ), 'RssAnon' ) : null;
			$remaining += max( 0, $budget - ( $held ?? 0 ) );
		}
		return $remaining;
	}

	/**
	 * Read a resident-memory counter from Linux process status, in bytes.
	 *
	 * @param string $status Contents of the process status file.
	 * @param string $field  Counter name.
	 */
	private static function status_bytes( string $status, string $field ): ?int {
		return preg_match( '/^' . $field . ':\s+(\d+)\s+kB$/m', $status, $match ) ? (int) $match[1] * 1024 : null;
	}

	/** Free memory of this host or its cgroup v2 limit, whichever is tighter; null when unreadable. */
	private static function available_bytes(): ?int {
		$available = array();
		if ( preg_match( '/^MemAvailable:\s+(\d+)\s+kB$/m', self::probe( '/proc/meminfo' ), $match ) ) {
			$available[] = (int) $match[1] * 1024;
		} elseif ( 'Darwin' === PHP_OS_FAMILY ) {
			$statistics = self::darwin_probe( array( '/usr/bin/vm_stat' ) );
			if ( preg_match( '/page size of (\d+) bytes/', $statistics, $page ) && preg_match_all( '/^Pages (?:free|inactive|speculative):\s+(\d+)\./m', $statistics, $pages ) ) {
				$available[] = (int) $page[1] * (int) array_sum( $pages[1] );
			}
		}
		foreach ( self::cgroups( '' ) as $cgroup ) {
			if ( ! $cgroup['v2'] ) {
				continue;
			}
			$directory = rtrim( $cgroup['mount'] . $cgroup['group'], '/' );
			$limit     = trim( self::probe( $directory . '/memory.max' ) );
			$used      = trim( self::probe( $directory . '/memory.current' ) );
			if ( ctype_digit( $limit ) && ctype_digit( $used ) ) {
				// Inactive file cache can be reclaimed; don't count it as committed memory.
				$stats       = self::probe( $directory . '/memory.stat' );
				$cache       = preg_match( '/^inactive_file (\d+)$/m', $stats, $match ) ? (int) $match[1] : 0;
				$available[] = max( 0, (int) $limit - max( 0, (int) $used - $cache ) );
				break;
			}
		}
		return empty( $available ) ? null : min( $available );
	}

	/**
	 * This process's cgroup v2 group and v1 cpu group under their actual mounts.
	 *
	 * @param string $root Filesystem root holding /proc.
	 * @return array<int,array{v2:bool,mount:string,group:string}>
	 */
	private static function cgroups( string $root ): array {
		$cgroups = array();
		$groups  = self::probe( $root . '/proc/self/cgroup' );
		foreach ( explode( "\n", self::probe( $root . '/proc/self/mountinfo' ) ) as $mount ) {
			$v2 = str_contains( $mount, ' - cgroup2 ' );
			if ( ! $v2 && ! preg_match( '/ - cgroup \S+ (?:\S+,)?cpu(?:,|$)/', $mount ) ) {
				continue;
			}
			if ( ! preg_match( $v2 ? '/^0::(.*)$/m' : '/^\d+:(?:[^:]+,)?cpu(?:,[^:]+)?:(.*)$/m', $groups, $match ) ) {
				continue;
			}
			$fields = explode( ' ', $mount );
			$inside = stripcslashes( $fields[3] );
			$group  = trim( $match[1] );
			if ( '/' !== $inside && str_starts_with( $group, $inside . '/' ) ) {
				$group = substr( $group, strlen( $inside ) );
			} elseif ( $group === $inside ) {
				$group = '/';
			}
			$cgroups[] = array(
				'v2'    => $v2,
				'mount' => rtrim( stripcslashes( $fields[4] ), '/' ),
				'group' => '/' . ltrim( $group, '/' ),
			);
		}
		return $cgroups;
	}

	/** Read an optional runtime file; '' when it is missing or unreadable. */
	private static function probe( string $path ): string {
		return (string) @file_get_contents( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Optional local runtime probe, not an HTTP request.
	}

	/**
	 * Output of a macOS system tool, started without a shell; '' when it cannot run.
	 *
	 * @param list<string> $command Absolute program path and arguments.
	 */
	private static function darwin_probe( array $command ): string {
		if ( ! function_exists( 'proc_open' ) || ! is_executable( $command[0] ) ) {
			return '';
		}
		$process = proc_open( $command, array( 1 => array( 'pipe', 'w' ) ), $pipes ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- Fixed system tool, argument vector, no shell.
		if ( ! is_resource( $process ) ) {
			return '';
		}
		$output = (string) stream_get_contents( $pipes[1] );
		fclose( $pipes[1] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Child pipe cleanup.
		proc_close( $process );
		return $output;
	}

	/**
	 * Run bounded receipt workers concurrently; return null when process spawning is unavailable.
	 *
	 * Success is true, or an array with the worker memory peak, any stalled_workers
	 * whose unpublished pages must be omitted after adopting receipts, and any
	 * deferred_pages left for the next invocation. Bounds carry the absolute run
	 * deadline and the entrypoint page id; the deadline applies only to shards
	 * that do not contain the entrypoint. They may also carry yield_at, the
	 * absolute invocation deadline, and on_finish, called as workers finish.
	 *
	 * At most $workers shards run at once, dispatched in the given order as
	 * workers and memory free up; null does not cap the number of workers.
	 *
	 * SIGKILL from the memory guard or the kernel triggers a serial shard retry.
	 * Workers skip receipts they already published. Guarded shards are retried
	 * up to the run deadline; other retries can be deferred past yield_at.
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
		$deferred_pages  = $run['deferred_pages'];
		if ( 1 < count( $results ) ) {
			$retried = false;
			foreach ( array_keys( $results ) as $index ) {
				if ( 9 !== $results[ $index ]['signal'] ) {
					continue;
				}
				$guarded = $results[ $index ]['memory_guard'];
				if ( ! $guarded && $retried && microtime( true ) >= ( $bounds['yield_at'] ?? INF ) ) {
					$deferred_pages = array_merge( $deferred_pages, $shards[ $index ] );
					unset( $results[ $index ] );
					continue;
				}
				$retried = true;
				WP_CLI::warning( sprintf( 'Compile worker %d was killed by signal 9 (%s); retrying its shard on its own.', (int) $index + 1, $guarded ? 'low available memory' : 'likely out of memory' ) );
				$retry           = self::run( $import_id, array( $index => $shards[ $index ] ), null, $bounds );
				$stalled_workers = array_merge( $stalled_workers, $retry['stalled_workers'] );
				if ( isset( $retry['results'][ $index ] ) ) {
					$results[ $index ] = $retry['results'][ $index ];
				} elseif ( ! empty( $retry['stalled_workers'] ) ) {
					// The run deadline passed before the retry could start.
					unset( $results[ $index ] );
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
		if ( empty( $stalled_workers ) && empty( $deferred_pages ) && 0 === $peak ) {
			return true;
		}
		return array(
			'stalled_workers'   => $stalled_workers,
			'deferred_pages'    => $deferred_pages,
			'peak_memory_bytes' => $peak,
		);
	}

	/**
	 * Run one receipt worker per shard and collect how each ended.
	 *
	 * Shards start in order, at most $concurrency at a time, when memory permits.
	 * Shed the newest worker if available memory drops critically low.
	 *
	 * Past yield_at a freed slot takes another shard only while a worker started
	 * before it is still running: the invocation waits for that worker anyway.
	 * Shards not started by then are deferred. The first shard always starts, so
	 * every invocation advances.
	 *
	 * @param string                 $import_id   Retained run id.
	 * @param array<int|string,array> $shards      Page id shards keyed by worker index, in dispatch order.
	 * @param int|null               $concurrency Maximum concurrent workers; null runs every shard at once.
	 * @param array                  $bounds      Optional absolute run deadline, exempt entry_id, absolute yield_at and on_finish callback. Internal tests may supply a memory_probe callback.
	 * @return array{spawn_error:bool,results:array<int|string,array{signal:int,exitcode:int,error:string,output:string,memory_guard:bool}>,stalled_workers:array,deferred_pages:string[]}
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
		$deferred_pages  = array();
		$yield_at        = $bounds['yield_at'] ?? INF;
		$started         = false;
		$finished        = false;
		$memory_probe    = $bounds['memory_probe'] ?? self::available_bytes( ... );
		$budget          = self::worker_budget();
		$next_guard      = 0.0;
		$retry_admission = 0.0;
		while ( ! empty( $processes ) || ( ! $spawn_error && ! empty( $queue ) ) ) {
			while ( ! $spawn_error && ! empty( $queue ) ) {
				if ( count( $processes ) >= $concurrency ) {
					break;
				}
				if ( $started && microtime( true ) >= $yield_at && ( empty( $processes ) || min( array_column( $processes, 'started_at' ) ) >= $yield_at ) ) {
					$deferred_pages = array_merge( ...array_values( $queue ) );
					$queue          = array();
					break;
				}
				$index           = array_key_first( $queue );
				$page_ids        = $queue[ $index ];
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
					unset( $queue[ $index ] );
					continue;
				}
				if ( ! empty( $processes ) ) {
					if ( microtime( true ) < $retry_admission || ! empty( $processes[ array_key_last( $processes ) ]['memory_guard'] ) ) {
						break;
					}
					$needed    = $budget + self::remaining_worker_bytes( $processes, $budget );
					$available = $memory_probe();
					if ( null !== $available && $available < $needed + self::reserve_bytes() ) {
						$retry_admission = microtime( true ) + self::MEMORY_POLL_SECONDS;
						break;
					}
				}
				unset( $queue[ $index ] );
				$spawned = self::spawn( $base_command, $import_id, $page_ids );
				if ( null === $spawned ) {
					$spawn_error = true;
					break;
				}
				$spawned['page_ids']   = $page_ids;
				$spawned['started_at'] = microtime( true );
				$spawned['deadline']   = $worker_deadline;
				$processes[ $index ]   = $spawned;
				$started               = true;
			}
			// Report after refilling, so publishing progress never holds a free slot.
			if ( $finished && isset( $bounds['on_finish'] ) ) {
				call_user_func( $bounds['on_finish'] );
			}
			$finished = false;
			foreach ( $processes as $index => &$worker ) {
				$stdout           = (string) stream_get_contents( $worker['pipes'][1] );
				$stderr           = (string) stream_get_contents( $worker['pipes'][2] );
				$worker['output'] = substr( $worker['output'] . $stdout, -16000 );
				$worker['error']  = substr( $worker['error'] . $stderr, -16000 );
				$now              = microtime( true );
				// Only the first status read after exit carries the real exit code
				// and signal, so this one read is the worker's outcome.
				$status        = proc_get_status( $worker['process'] );
				$worker['pid'] = (int) $status['pid'];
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
					if ( ! empty( $worker['memory_guard'] ) || null === $worker['deadline'] || $now < $worker['deadline'] ) {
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
					'signal'       => $signaled ? max( 1, (int) $status['termsig'] ) : 0,
					'exitcode'     => $signaled ? 0 : (int) $status['exitcode'],
					'error'        => $worker['error'],
					'output'       => $worker['output'],
					'memory_guard' => ! empty( $worker['memory_guard'] ),
				);
				unset( $processes[ $index ] );
				$finished        = true;
				$retry_admission = 0.0;
			}
			unset( $worker );
			if ( count( $processes ) >= 2 && microtime( true ) >= $next_guard ) {
				$next_guard = microtime( true ) + self::MEMORY_POLL_SECONDS;
				$newest     = array_key_last( $processes );
				$available  = $memory_probe();
				if ( null !== $available && $available < self::LOW_MEMORY_BYTES && empty( $processes[ $newest ]['memory_guard'] ) ) {
					$processes[ $newest ]['memory_guard'] = proc_terminate( $processes[ $newest ]['process'], 9 );
				}
			}
			if ( ! empty( $processes ) ) {
				usleep( 10000 );
			}
		}
		ksort( $results );
		return array(
			'spawn_error'     => $spawn_error,
			'results'         => $results,
			'stalled_workers' => $stalled_workers,
			'deferred_pages'  => $deferred_pages,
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
