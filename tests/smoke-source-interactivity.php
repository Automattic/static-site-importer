<?php
/**
 * Only diagnosed, imported pages need an interaction check.
 *
 * @package StaticSiteImporter
 */

define( 'ABSPATH', dirname( __DIR__ ) . '/' );
$core = require __DIR__ . '/fixtures/wordpress-core-root.php';
require_once $core . '/wp-includes/plugin.php';
require_once $core . '/wp-includes/formatting.php';
require_once ABSPATH . 'includes/class-static-site-importer-report-diagnostics.php';
require_once ABSPATH . 'includes/class-static-site-importer-content-policy.php';
require_once ABSPATH . 'includes/class-static-site-importer-interaction-inventory.php';

$schema  = 'blocks-engine-capture/source-interactivity/v1';
$receipt = array(
	'schema'              => 'blocks-engine-capture/capture-receipt/v1',
	'sourceInteractivity' => array(
		'schema' => $schema,
		'path'   => 'source-interactivity.json',
	),
);
$report  = array(
	'schema' => $schema,
	'pages'  => array(),
);
$plan    = array();
foreach ( array( 'estimate', 'about', 'gallery', 'excluded' ) as $slug ) {
	$url                 = "https://example.test/$slug/";
	$path                = "website/$slug/index.html";
	$receipt['routes'][] = compact( 'url', 'path' );
	$report['pages'][]   = array(
		'url'    => $url,
		'status' => 'about' === $slug ? 'not_detected' : 'unreproduced',
	);
	if ( 'excluded' !== $slug ) {
		$plan['pages'][] = array( 'source_path' => $path );
	}
}
$receipt['routes'][] = $receipt['routes'][0];
$dropped           = array(
	array(
		'path'            => 'website/gallery/index.html',
		'content_targets' => array( '#slides' ),
	),
);
$artifact          = array(
	'reports' => array( 'capture-receipt.json', 'source-interactivity.json' ),
	'files'   => array(
		array(
			'path'    => 'capture-receipt.json',
			'content' => json_encode( $receipt ),
		),
		array(
			'path'    => 'source-interactivity.json',
			'content' => json_encode( $report ),
		),
	),
);
$inventory = Static_Site_Importer_Interaction_Inventory::captured_interaction_inventory( $artifact, $plan, null, $dropped );
if ( array( 'website/estimate/index.html' ) !== array_column( $inventory['diagnostics'], 'source_path' )
	|| 'warning' !== $inventory['diagnostics'][0]['severity']
	|| 0 !== $inventory['unrepresented_member_count'] ) {
	throw new RuntimeException( 'Expected one page check without counting a confirmed omission.' );
}

$rows = array();
foreach ( range( 1, 12 ) as $number ) {
	$rows[] = array_merge( $inventory['diagnostics'][0], array( 'source_path' => "website/page-$number.html" ) );
}
$rows[]  = array(
	'type'        => 'unsupported_source_document',
	'severity'    => 'warning',
	'source_path' => 'website/bad.php',
	'loss_class'  => 'omitted_unit',
);
$summary = Static_Site_Importer_Diagnostic_Projection::import_report_summary( array( 'diagnostics' => $rows ), array() );
if ( 'website/bad.php' !== $summary['warning_summaries'][0]['source']
	|| 'website/bad.php' !== $summary['diagnostics'][0]['source_path']
	|| 2 !== count( $summary['warning_summaries'] )
	|| ! str_contains( $summary['warning_summaries'][1]['message'], '12' ) ) {
	throw new RuntimeException( 'Page checks must not crowd a dropped document out of the compact response.' );
}

$plan['diagnostics'][] = array(
	'type'        => 'interaction_candidate',
	'source_path' => 'website/estimate/index.html',
);
$artifact['files'][]   = array(
	'path'    => 'interaction-states.json',
	'content' => '{"pages":[{"source_path":"website/gallery/index.html","states":[{"status":"click-failed"}]}]}',
);
$existing = Static_Site_Importer_Interaction_Inventory::captured_interaction_inventory( $artifact, $plan );
if ( array( 'interaction_candidate' ) !== array_column( $existing['diagnostics'], 'type' ) ) {
	throw new RuntimeException( 'Prefer specific plan and capture findings over page checks.' );
}

array_pop( $artifact['files'] );
$artifact['reports'] = array( 'capture-receipt.json' );
if ( Static_Site_Importer_Interaction_Inventory::captured_interaction_inventory( $artifact, $plan )['diagnostics'] ) {
	throw new RuntimeException( 'Undeclared files must not trigger interaction warnings.' );
}
echo "Source interactivity smoke passed.\n";
