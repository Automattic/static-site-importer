<?php
/** Standalone checkpoint adapter for Blocks Engine's compile-page-steps benchmark. */
declare(strict_types=1);

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\PayloadReader;

function import_loop_prepared_page( string $dir, string $page ): array {
	$read = static function ( array $ref, string $relative ) use ( $dir ): array {
		$raw = file_get_contents( $dir . '/' . $relative );
		if ( false === $raw || ( $ref['file'] ?? null ) !== $relative || ( $ref['sha256'] ?? null ) !== hash( 'sha256', $raw ) ) {
			throw new RuntimeException( 'Missing or corrupt replay checkpoint: ' . $relative );
		}
		return json_decode( $raw, true, 512, JSON_THROW_ON_ERROR );
	};
	$run    = json_decode( (string) file_get_contents( $dir . '/run.json' ), true, 512, JSON_THROW_ON_ERROR )['payload'];
	$shared = $read( $run['refs']['shared'], 'shared-plan.json' );
	$plan   = $read( $run['refs']['pages'][ $page ], 'page-plans/' . hash( 'sha256', $page ) . '.json' )['payload']['plan'];
	$files  = array();
	foreach ( $shared['shards'] as $index => $shard ) {
		$files[] = $read( $shard, sprintf( 'shared-files/%05d.json', $index ) )['file'];
	}
	$shared = $shared['payload']['plan'];
	$shared['artifact']['files'] = $files;
	if ( $page !== $plan['page_id'] || $shared['digest'] !== $plan['shared_digest'] ) {
		throw new RuntimeException( 'Retained page does not match the shared plan.' );
	}
	return array( $shared, array( $plan ), new class( $dir ) implements PayloadReader {
		public function __construct( private string $directory ) {}

		public function read( array $reference ): string {
			$bytes = file_get_contents( $this->directory . '/payloads/' . hash( 'sha256', $reference['id'] ) . '.bin' );
			if ( false === $bytes || strlen( $bytes ) !== $reference['bytes'] || hash( 'sha256', $bytes ) !== $reference['sha256'] ) {
				throw new RuntimeException( 'Missing or corrupt retained payload.' );
			}
			return $bytes;
		}
	} );
}
