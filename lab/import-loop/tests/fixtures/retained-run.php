<?php
/**
 * Imports the multi-page fixture through the real import service and keeps its
 * replay checkpoints. The about page also holds a separator, which no other page has.
 * Usage: php retained-run.php <directory for the .ssi-artifact-run-* directory>
 */
declare(strict_types=1);

$ssi_repo = dirname( __DIR__, 4 );
require $ssi_repo . '/tests/fixtures/direct-import-harness.php';
$GLOBALS['test_root'] = $argv[1];
add_filter( 'static_site_importer_direct_artifact_run_policy', static fn ( array $policy ): array => array( 'retain_replay' => true ) + $policy );

$ssi_files = array();
foreach ( array( 'index.html', 'about.html', 'contact.html', 'styles.css' ) as $ssi_name ) {
	$ssi_files[] = array(
		'path'    => 'website/' . $ssi_name,
		'content' => str_replace( '<h1>About</h1>', '<h1>About</h1><hr>', (string) file_get_contents( $ssi_repo . '/tests/fixtures/direct-artifact-multi-page/' . $ssi_name ) ),
	);
}
$ssi_result = ssi_harness_drive(
	array(
		'operation' => 'apply',
		'slug'      => 'retained-run',
		'source'    => array(
			'type'  => 'files',
			'files' => $ssi_files,
		),
	)
);
if ( empty( $ssi_result['success'] ) ) {
	throw new RuntimeException( 'The fixture import failed: ' . json_encode( $ssi_result ) );
}
