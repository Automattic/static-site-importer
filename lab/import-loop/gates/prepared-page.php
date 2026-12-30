<?php
/** The one reader of a retained import's checkpoints, for replays without WordPress. */
declare(strict_types=1);

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\PayloadReader;

/** Decode one checkpoint; a missing or corrupt one fails with its file name. */
function import_loop_checkpoint( string $dir, ?array $ref, string $relative ): array {
	$file = $dir . '/' . $relative;
	$raw  = is_file( $file ) ? file_get_contents( $file ) : false;
	if ( false === $raw || ( null !== $ref && ( ( $ref['file'] ?? null ) !== $relative || ( $ref['sha256'] ?? null ) !== hash( 'sha256', $raw ) ) ) ) {
		throw new RuntimeException( 'Missing or corrupt replay checkpoint: ' . $relative );
	}
	try {
		return json_decode( $raw, true, 512, JSON_THROW_ON_ERROR );
	} catch ( JsonException $error ) {
		throw new RuntimeException( 'Missing or corrupt replay checkpoint: ' . $relative, 0, $error );
	}
}

function import_loop_run( string $dir ): array {
	return import_loop_checkpoint( $dir, null, 'run.json' )['payload'];
}

/** A page's `page-plans` or `receipts` payload. */
function import_loop_page_checkpoint( string $dir, string $kind, string $page ): array {
	$refs = import_loop_run( $dir )['refs'][ 'page-plans' === $kind ? 'pages' : $kind ] ?? array();
	return import_loop_checkpoint( $dir, $refs[ $page ] ?? array(), $kind . '/' . hash( 'sha256', $page ) . '.json' )['payload'];
}

/** The frozen `artifact`, or the `shared` plan, with its file shards. */
function import_loop_sharded( string $dir, string $kind ): array {
	$name   = 'shared' === $kind ? 'shared-plan.json' : 'artifact.json';
	$record = import_loop_checkpoint( $dir, import_loop_run( $dir )['refs'][ $kind ] ?? array(), $name );
	$files  = array();
	foreach ( $record['shards'] as $index => $shard ) {
		$files[] = import_loop_checkpoint( $dir, $shard, sprintf( '%s-files/%05d.json', $kind, $index ) )['file'];
	}
	if ( 'artifact' === $kind ) {
		$artifact          = $record['payload']['artifact'];
		$artifact['files'] = $files; // In place: key order is part of the plan's digest.
		return $artifact;
	}
	$shared                      = $record['payload']['plan'];
	$shared['artifact']['files'] = $files;
	return $shared;
}

function import_loop_payloads( string $dir ): PayloadReader {
	return new class( $dir ) implements PayloadReader {
		public function __construct( private string $directory ) {}

		public function read( array $reference ): string {
			$relative = 'payloads/' . hash( 'sha256', $reference['id'] ) . '.bin';
			$file     = $this->directory . '/' . $relative;
			$bytes    = is_file( $file ) ? file_get_contents( $file ) : false;
			if ( false === $bytes && isset( $this->left_out()[ $relative ] ) ) {
				// Not an exception: the engine reads an image it cannot open as one
				// without colours, and the page would compile to another result.
				fwrite( STDERR, sprintf( "Retained payload left out of the evidence because of its size: %s (%s)\n", $relative, $this->left_out()[ $relative ] ) );
				exit( 1 );
			}
			if ( false === $bytes || strlen( $bytes ) !== $reference['bytes'] || hash( 'sha256', $bytes ) !== $reference['sha256'] ) {
				throw new RuntimeException( 'Missing or corrupt retained payload: ' . $relative );
			}
			return $bytes;
		}

		/** Source path by payload file, for the media triage left out (leaveOutMedia). */
		private function left_out(): array {
			$list = $this->directory . '/payloads/left-out.json';
			return is_file( $list ) ? json_decode( (string) file_get_contents( $list ), true, 512, JSON_THROW_ON_ERROR ) : array();
		}
	};
}

function import_loop_prepared_page( string $dir, string $page ): array {
	$shared = import_loop_sharded( $dir, 'shared' );
	$plan   = import_loop_page_checkpoint( $dir, 'page-plans', $page )['plan'];
	if ( $page !== $plan['page_id'] || $shared['digest'] !== $plan['shared_digest'] ) {
		throw new RuntimeException( 'Retained page does not match the shared plan.' );
	}
	return array( $shared, array( $plan ), import_loop_payloads( $dir ) );
}
