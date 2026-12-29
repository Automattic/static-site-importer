<?php
/**
 * Wall-clock timings of one import's materialize steps.
 *
 * @package StaticSiteImporter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Attributes every moment between start() and stop() to exactly one step.
 *
 * Entering a step ends the previous one, so step totals never overlap and add
 * up to the measured span, and an early return needs no cleanup. Entering a
 * step while nothing is being measured does nothing: the materializers also
 * run outside a direct artifact import. Timings are observations only and must
 * never influence materialization or a checkpoint identity.
 */
final class Static_Site_Importer_Materialize_Timings {
	/** @var array<string,array{step:string,ms:float,calls:int}> */
	private static array $steps   = array();
	private static ?string $step  = null;
	private static float $entered = 0.0;

	/** Begin a new measurement in its first step. */
	public static function start( string $step ): void {
		self::$steps   = array();
		self::$step    = $step;
		self::$entered = microtime( true );
		self::count( $step );
	}

	/** End the current step and enter another, counting one call of it. */
	public static function enter( string $step ): void {
		if ( null === self::$step ) {
			return;
		}
		self::close();
		self::$step = $step;
		self::count( $step );
	}

	/**
	 * End the measurement.
	 *
	 * @return list<array{step:string,ms:float,calls:int}> Steps in first-entered order; empty when nothing was measured.
	 */
	public static function stop(): array {
		if ( null === self::$step ) {
			return array();
		}
		self::close();
		$steps       = array_values( self::$steps );
		self::$steps = array();
		self::$step  = null;
		return $steps;
	}

	private static function count( string $step ): void {
		self::$steps[ $step ] ??= array(
			'step'  => $step,
			'ms'    => 0.0,
			'calls' => 0,
		);
		++self::$steps[ $step ]['calls'];
	}

	private static function close(): void {
		$now                               = microtime( true );
		self::$steps[ self::$step ]['ms'] += max( 0.0, $now - self::$entered ) * 1000;
		self::$entered                     = $now;
	}
}
