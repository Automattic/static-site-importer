<?php
/**
 * One runtime holds the artifact's and the shared plan's file text once.
 *
 * Shared preparation carries capture reports and other non-page text over
 * unchanged, so the artifact and shared plan checkpoints hold the same bytes.
 * Page preparation reads both checkpoints into one runtime; reading the second
 * must reuse the text the first already holds instead of keeping two copies.
 *
 * Run from the repository root:
 * php tests/smoke-direct-artifact-held-text.php
 *
 * @package StaticSiteImporter
 */

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.DevelopmentFunctions -- Standalone smoke measures a real import process.

require_once __DIR__ . '/fixtures/direct-import-harness.php';

$failures = array();
$assert   = static function ( bool $condition, string $label ) use ( &$failures ): void {
	if ( ! $condition ) {
		$failures[] = $label;
	}
};

// A page plus a large text file that is not a page, as capture reports are.
$report = wp_json_encode( array( 'rows' => array_map( static fn ( int $i ): string => str_repeat( substr( md5( (string) $i ), 0, 16 ), 64 ), range( 1, 4096 ) ) ) );
$files  = array(
	array( 'path' => 'website/index.html', 'content' => '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>Home</title></head><body><main><h1>Home</h1><p>Text.</p></main></body></html>' ),
	array( 'path' => 'website/data/report.json', 'content' => $report ),
);

$GLOBALS['ssi_harness_filters']['static_site_importer_direct_artifact_run_policy'][] = static function ( array $policy ): array {
	$policy['yield_after_prepare_shared'] = true;
	$policy['max_invocation_seconds']     = 3600.0;
	return $policy;
};
$request = array(
	'operation' => 'apply',
	'slug'      => 'held-text',
	'source'    => array(
		'type'       => 'files',
		'entrypoint' => 'website/index.html',
		'files'      => $files,
	),
);
unset( $files );
$result = array();
for ( $attempt = 0; $attempt < 4 && 'shared_prepared' !== ( $result['continuation_reason'] ?? '' ); ++$attempt ) {
	$result  = Static_Site_Importer_Canonical_Import_Service::import( $request );
	$request = static_site_importer_cli_apply_import_id( $request, (string) ( $result['import_id'] ?? '' ) );
}
$assert( 'shared_prepared' === ( $result['continuation_reason'] ?? '' ), 'the fixture must yield once its shared plan is durable: ' . wp_json_encode( $result['error'] ?? $result['continuation_reason'] ?? null ) );

$import = Static_Site_Importer_Direct_Artifact_Import::class;
$cache  = new ReflectionProperty( $import, 'checkpoint_read_cache' );
$read   = new ReflectionMethod( $import, 'read_checkpoint' );
$ws     = ( new ReflectionMethod( $import, 'workspace' ) )->invoke( null, (string) $result['import_id'], false );
$run    = ( new ReflectionMethod( $import, 'read_run' ) )->invoke( null, $ws, (string) $result['import_id'] );
$shared = $read->invoke( null, $ws, $run, $run['refs']['shared'], 'shared' );
$held   = array_filter( $shared['plan']['artifact']['files'], static fn ( $file ): bool => 'website/data/report.json' === ( $file['path'] ?? '' ) && $report === ( $file['content'] ?? null ) );
$assert( 1 === count( $held ), 'the shared plan must carry the report text unchanged' );

// Cost of reading the artifact into a runtime that holds nothing else, then into
// one that already holds the shared plan.
$cache->setValue( null, array() );
gc_collect_cycles();
$start    = memory_get_usage();
$artifact = $read->invoke( null, $ws, $run, $run['refs']['artifact'], 'artifact' );
$alone    = memory_get_usage() - $start;
unset( $artifact );
$cache->setValue( null, array() );
$shared = $read->invoke( null, $ws, $run, $run['refs']['shared'], 'shared' );
gc_collect_cycles();
$start    = memory_get_usage();
$artifact = $read->invoke( null, $ws, $run, $run['refs']['artifact'], 'artifact' );
$beside   = memory_get_usage() - $start;
$assert( $alone - $beside >= strlen( $report ), sprintf( 'reading the artifact beside the shared plan must reuse the %d report bytes it already holds (alone %d, beside %d)', strlen( $report ), $alone, $beside ) );
$files = array_column( $artifact['artifact']['files'], null, 'path' );
$assert( $report === ( $files['website/data/report.json']['content'] ?? null ), 'the artifact must still read the exact report bytes' );

ssi_harness_cleanup();

if ( $failures ) {
	fwrite( STDERR, "Direct artifact held text smoke failed:\n- " . implode( "\n- ", $failures ) . "\n" );
	exit( 1 );
}
echo "Direct artifact held text smoke passed.\n";
