<?php
// User CPU milliseconds one transformer takes to compile a kept import artifact.
//
// Usage: php compile-cpu.php <php-transformer dir> <direct artifact run dir>
// Prints {"ms": N}. The run directory is the importer's
// `.ssi-artifact-run-direct-*`: artifact.json, its file shards, and every
// payload by content hash.
ini_set( 'memory_limit', '3G' );
[ , $transformer, $run ] = $argv;
$read = static fn( string $file ): array => json_decode( (string) file_get_contents( $file ), true, 512, JSON_THROW_ON_ERROR );
require is_file( "$transformer/vendor/autoload.php" ) ? "$transformer/vendor/autoload.php" : "$transformer/php-transformer.php";

$payloads = array();
foreach ( glob( "$run/payloads/*.bin" ) as $file ) {
	$payloads[ hash_file( 'sha256', $file ) ] = $file;
}
$artifact          = $read( "$run/artifact.json" )['payload']['artifact'];
$artifact['files'] = array();
foreach ( glob( "$run/artifact-files/*.json" ) as $shard ) {
	$file = $read( $shard )['file'];
	if ( isset( $file['payload_reference'] ) ) {
		$payload = $payloads[ $file['payload_reference']['sha256'] ] ?? null;
		if ( null === $payload ) {
			throw new RuntimeException( "no kept payload for {$file['path']}" );
		}
		$content = file_get_contents( $payload );
		unset( $file['payload_reference'] );
		$file[ preg_match( '//u', $content ) ? 'content' : 'content_base64' ] = preg_match( '//u', $content ) ? $content : base64_encode( $content );
	}
	$artifact['files'][] = $file;
}
$cpu   = static function (): float {
	$usage = getrusage();
	return $usage['ru_utime.tv_sec'] * 1000 + $usage['ru_utime.tv_usec'] / 1000;
};
$start  = $cpu();
$result = ( new Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler() )->compile( $artifact )->toArray();
$ms     = $cpu() - $start;
if ( empty( $result['source_reports']['wordpress_site_plan']['pages'] ) ) {
	throw new RuntimeException( 'the kept artifact compiled to no pages' );
}
echo json_encode( array( 'ms' => $ms ) ), "\n";
