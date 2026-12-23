<?php
/**
 * Imports the multi-page fixture through the real import service and keeps its
 * replay checkpoints. The about page also holds a separator, which no other page has.
 * The request is a capture directory, so its files are retained as payloads; the
 * two large media files are incompressible, and preparation reads the small image.
 * Usage: php retained-run.php <directory for the .ssi-artifact-run-* directory>
 */
declare(strict_types=1);

$ssi_repo = dirname( __DIR__, 4 );
require $ssi_repo . '/tests/fixtures/direct-import-harness.php';
$GLOBALS['test_root'] = $argv[1];
add_filter( 'static_site_importer_direct_artifact_run_policy', static fn ( array $policy ): array => array( 'retain_replay' => true ) + $policy );

$ssi_website = $argv[1] . '/capture/website';
mkdir( $ssi_website, 0777, true );
foreach ( array( 'index.html', 'about.html', 'contact.html', 'styles.css' ) as $ssi_name ) {
	file_put_contents( $ssi_website . '/' . $ssi_name, str_replace( '<h1>About</h1>', '<h1>About</h1><hr>', (string) file_get_contents( $ssi_repo . '/tests/fixtures/direct-artifact-multi-page/' . $ssi_name ) ) );
}
copy( $ssi_repo . '/tests/fixtures/product-card-image-fill/item-1.png', $ssi_website . '/small.png' );
file_put_contents( $ssi_website . '/photo.jpg', random_bytes( 200000 ) );
file_put_contents( $ssi_website . '/tour.mp4', random_bytes( 300000 ) );
$ssi_flags = array( 'request' => $argv[1] . '/request.json' );
file_put_contents(
	$ssi_flags['request'],
	json_encode(
		array(
			'operation' => 'apply',
			'slug'      => 'retained-run',
			'source'    => array(
				'type' => 'files',
				'ref'  => 'request-bundle:capture',
			),
		)
	)
);
$ssi_result = ssi_harness_drive( Static_Site_Importer_Import_Command::prepare_request( Static_Site_Importer_Import_Command::resolve_input( array(), $ssi_flags ), $ssi_flags ) );
if ( empty( $ssi_result['success'] ) ) {
	throw new RuntimeException( 'The fixture import failed: ' . json_encode( $ssi_result ) );
}
