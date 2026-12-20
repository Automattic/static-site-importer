<?php
/** Lab-only MU plugin for observing the existing recompose command. */

add_filter(
	'static_site_importer_direct_artifact_compiler',
	static function ( object $compiler ): object {
		return new class( $compiler ) {
			public function __construct( private object $compiler ) {}

			public function compose( array $shared, array $receipts, object $reader ): object {
				if ( function_exists( 'memory_reset_peak_usage' ) ) {
					memory_reset_peak_usage();
				}
				$start  = hrtime( true );
				$result = $this->compiler->compose( $shared, $receipts, $reader );
				$report = array(
					'compose_ms'        => ( hrtime( true ) - $start ) / 1e6,
					'peak_memory_bytes' => memory_get_peak_usage( true ),
					'step_timings'      => $result->metrics['step_timings'] ?? array(),
				);
				file_put_contents( __DIR__ . '/compose-measure.json', wp_json_encode( $report ) );
				return $result;
			}
		};
	}
);
