<?php
/**
 * Owner-handoff evidence contract smoke.
 *
 * php tests/smoke-owner-handoff-evidence.php
 *
 * @package StaticSiteImporter
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__ ) . '/' );
}

require dirname( __DIR__ ) . '/includes/class-static-site-importer-owner-handoff-evidence.php';

$assert = static function ( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
};

$hash = str_repeat( 'a', 64 );
$plan = array(
	'schema' => Static_Site_Importer_Owner_Handoff_Evidence::PLAN_IDENTITY_SCHEMA,
	'hash'   => $hash,
);
$route_fixture = json_decode( file_get_contents( __DIR__ . '/fixtures/owner-handoff-route-observations.json' ), true, 512, JSON_THROW_ON_ERROR )['routes'];
$with_routes = static function ( array $receipt, array $routes ): array {
	$targets = array();
	$pages   = array();
	foreach ( $routes as $route ) {
		$target    = array_intersect_key( $route, array_flip( array( 'source_path', 'route', 'post_id' ) ) );
		$targets[] = $target;
		if ( $route['post_id'] > 0 ) {
			$pages[ 'website/' . $route['source_path'] ] = $route['post_id'];
		}
	}
	$receipt['completed']['pages'] = $pages;
	$receipt['route_content_evidence'] = array( 'route_count' => count( $routes ), 'targets' => $targets, 'excluded_source_paths' => array(), 'routes' => $routes );
	return $receipt;
};

$receipt = array(
	'schema'        => 'static-site-importer/materialization-receipt/v2',
	'status'        => 'completed',
	'plan_identity' => $plan,
	'rollback'      => array( 'status' => 'not_requested' ),
);
$receipt = $with_routes( $receipt, array( $route_fixture['published'], $route_fixture['draft'] ) );

$complete_tasks = array();
foreach ( Static_Site_Importer_Owner_Handoff_Evidence::OWNER_TASK_IDS as $id ) {
	$complete_tasks[ $id ] = array(
		'persisted' => true,
		'reloaded'  => true,
	);
}

$complete = array(
	'plan_identity'           => $plan,
	'materialization_receipt' => $receipt,
	'dimensions'              => array(
		'visual_acceptance'               => array(
			'desktop' => array( 'status' => 'passed' ),
			'mobile'  => array( 'status' => 'passed' ),
		),
		'editability_shared_regions'      => array(
			'schema' => 'static-site-importer/editability-report-admission/v1',
			'status' => 'passed',
		),
		'editor_presentation_persistence' => array(
			'schema'            => 'static-site-importer/editor-presentation-evidence/v3',
			'coverage_complete' => true,
			'persistence'       => array(
				'persisted' => true,
				'reloaded'  => true,
			),
		),
		'media_library_ownership'         => array(
			'attachment_count'        => 3,
			'replaceable_media_count' => 3,
		),
		'link_portability'                => array(
			'unresolved_internal_count' => 0,
			'external_inventory'        => array( 'https://example.com' ),
		),
		'provider_functionality'          => array(
			'receipts' => array(
				array( 'status' => 'passed' ),
			),
		),
		'site_identity_metadata'          => array(
			'title'        => 'Nimbus Commute',
			'placeholders' => array(),
		),
		'accessibility'                   => array(
			'schema' => 'static-site-importer/accessibility-evidence/v1',
			'status' => 'passed',
		),
		'frontend_performance'            => array(
			'schema' => 'static-site-importer/frontend-performance-evidence/v1',
			'status' => 'passed',
		),
		'deployment_rollback'             => array( 'status' => 'not_requested' ),
		'owner_tasks'                     => $complete_tasks,
	),
);

$passed = Static_Site_Importer_Owner_Handoff_Evidence::compose( $complete );
$assert( 'passed' === $passed['disposition'], 'complete evidence passes' );
$assert( true === $passed['accepted_built_allowed'], 'complete evidence allows accepted/built' );
$assert( true === Static_Site_Importer_Owner_Handoff_Evidence::accepted_built_allowed( $passed ), 'consume helper allows accepted/built' );
$assert( $hash === $passed['plan_identity']['hash'], 'plan identity hash is bound' );
$assert( 64 === strlen( (string) $passed['materialization_receipt_sha256'] ), 'receipt hash is bound' );
$assert( str_contains( $passed['report_card'], 'Accepted/built allowed: yes' ), 'report card renders pass' );
$assert( array() === $passed['findings'], 'passing report has no findings' );

$cases = array(
	'wrong_status'   => 'hard_failure',
	'wrong_route'    => 'hard_failure',
	'missing'        => 'evidence_gap',
	'missing_status' => 'evidence_gap',
);
foreach ( $cases as $label => $expect ) {
	$input = $complete;
	$row   = $route_fixture[ $label ];
	$input['materialization_receipt'] = $with_routes( $receipt, array( $route_fixture['published'], $row ) );
	$document = Static_Site_Importer_Owner_Handoff_Evidence::compose( $input );
	$assert( false === $document['accepted_built_allowed'], "$label must block handoff" );
	$finding = $document['findings'][0];
	$assert( 'route_content_completeness' === $finding['dimension'] && $expect === $finding['status'], "$label must have the expected disposition" );
	$assert( $row['route'] === $finding['route'] && $row['source_path'] === $finding['component'], "$label must name its intended route and source" );
	$assert( str_contains( $finding['recommended_next_action'], $row['reason'] ), "$label must name its cause" );
}
$legacy = $complete;
unset( $legacy['materialization_receipt']['route_content_evidence'] );
$assert( 'not_proven' === Static_Site_Importer_Owner_Handoff_Evidence::compose( $legacy )['disposition'], 'Historical completed receipts do not prove routes.' );
$legacy['materialization_receipt']['route_content_evidence'] = array( 'route_count' => 2, 'routes' => array( $route_fixture['published'] ) );
$assert( 'not_proven' === Static_Site_Importer_Owner_Handoff_Evidence::compose( $legacy )['disposition'], 'A missing observation prevents acceptance.' );

$unbacked = $complete;
$unbacked['materialization_receipt']['route_content_evidence']['routes'][0]['permalink_path'] = null;
$assert( 'not_proven' === Static_Site_Importer_Owner_Handoff_Evidence::compose( $unbacked )['disposition'], 'A published route must have a saved permalink.' );
$unbacked = $complete;
$unbacked['materialization_receipt']['completed']['pages'] = array( 'website/shop/index.html' => 11 );
$unbacked['materialization_receipt']['route_content_evidence'] = array( 'route_count' => 0, 'targets' => array(), 'excluded_source_paths' => array(), 'routes' => array() );
$assert( 'not_proven' === Static_Site_Importer_Owner_Handoff_Evidence::compose( $unbacked )['disposition'], 'Completed selected writes cannot pass with empty route evidence.' );

$unbacked['materialization_receipt'] = $with_routes( $receipt, array() );
$unbacked['materialization_receipt']['completed']['pages'] = array( 'website/hierarchy/index.html' => 22 );
$unbacked['materialization_receipt']['route_content_evidence']['excluded_source_paths'] = array( 'hierarchy/index.html' );
$assert( 'passed' === Static_Site_Importer_Owner_Handoff_Evidence::compose( $unbacked )['disposition'], 'Only explicitly excluded hierarchy writes can leave an empty route set.' );

$missing = Static_Site_Importer_Owner_Handoff_Evidence::compose(
	array(
		'plan_identity'           => $plan,
		'materialization_receipt' => $receipt,
	)
);
$assert( 'not_proven' === $missing['disposition'], 'missing dimensions are not proven' );
$assert( false === $missing['accepted_built_allowed'], 'missing dimensions cannot be accepted/built' );
$ids = array_column( $missing['dimensions'], 'id' );
$assert( Static_Site_Importer_Owner_Handoff_Evidence::DIMENSION_IDS === $ids, 'all mandatory dimensions are projected' );
foreach ( $missing['dimensions'] as $dimension ) {
	if ( 'route_content_completeness' === $dimension['id'] || 'deployment_rollback' === $dimension['id'] ) {
		$assert( 'pass' === $dimension['status'], $dimension['id'] . ' consumes receipt evidence' );
		continue;
	}
	$assert( 'evidence_gap' === $dimension['status'], $dimension['id'] . ' stays an evidence gap' );
}
foreach ( $missing['findings'] as $finding ) {
	$assert( isset( $finding['route'], $finding['component'], $finding['owning_repository'], $finding['recommended_next_action'] ), 'non-pass findings are complete' );
	$assert( 'evidence_gap' === $finding['status'], 'absence is not fabricated into a pass' );
}

$text_only = $complete;
$text_only['dimensions']['owner_tasks'] = array(
	'text_edit' => array(
		'persisted' => true,
		'reloaded'  => true,
	),
);
$text_only_document = Static_Site_Importer_Owner_Handoff_Evidence::compose( $text_only );
$assert( 'not_proven' === $text_only_document['disposition'], 'text persistence does not fabricate remaining owner tasks' );
$task_ids = array_column( $text_only_document['owner_tasks']['tasks'], 'id' );
$assert( Static_Site_Importer_Owner_Handoff_Evidence::OWNER_TASK_IDS === $task_ids, 'owner-task check covers the five required edits' );
foreach ( $text_only_document['owner_tasks']['tasks'] as $task ) {
	if ( 'text_edit' === $task['id'] ) {
		$assert( 'pass' === $task['status'], 'supplied text edit remains a pass' );
		continue;
	}
	$assert( 'evidence_gap' === $task['status'], $task['id'] . ' remains an evidence gap' );
}

$failed_editability = $complete;
$failed_editability['dimensions']['editability_shared_regions'] = array(
	'schema' => 'static-site-importer/editability-report-admission/v1',
	'status' => 'failed',
);
$failed_editability_document = Static_Site_Importer_Owner_Handoff_Evidence::compose( $failed_editability );
$assert( 'failed' === $failed_editability_document['disposition'], 'a failed producer editability decision is a hard failure' );

$desktop_only = $complete;
$desktop_only['dimensions']['visual_acceptance'] = array(
	'desktop' => array( 'status' => 'passed' ),
);
$desktop_document = Static_Site_Importer_Owner_Handoff_Evidence::compose( $desktop_only );
$assert( 'not_proven' === $desktop_document['disposition'], 'desktop-only visual evidence is a gap' );

$failed = $complete;
$failed['materialization_receipt']['status'] = 'failed';
$failed_document = Static_Site_Importer_Owner_Handoff_Evidence::compose( $failed );
$assert( 'failed' === $failed_document['disposition'], 'failed receipt is a hard failure' );
$assert( false === $failed_document['accepted_built_allowed'], 'hard failures block accepted/built' );

$decision = $complete;
$decision['dimensions']['site_identity_metadata']['placeholders'] = array( '{{PHONE}}' );
$decision_document = Static_Site_Importer_Owner_Handoff_Evidence::compose( $decision );
$assert( 'owner_decisions_required' === $decision_document['disposition'], 'placeholders are owner decisions' );
$assert( true === $decision_document['accepted_built_allowed'], 'owner decisions do not by themselves hard-fail' );

$unbound = Static_Site_Importer_Owner_Handoff_Evidence::compose(
	array(
		'dimensions' => $complete['dimensions'],
	)
);
$assert( 'not_proven' === $unbound['disposition'], 'missing hashes fail closed' );
$assert( false === $unbound['accepted_built_allowed'], 'unbound reports cannot be accepted/built' );

$import = Static_Site_Importer_Owner_Handoff_Evidence::compose_from_import(
	array(
		'plan_identity'           => $plan,
		'materialization_receipt' => $receipt,
		'visual_fidelity'         => array(
			'status' => 'requires_runtime_visual_parity_check',
		),
		'assets'                  => array(
			'policy' => 'theme',
		),
	)
);
$assert( 'not_proven' === $import['disposition'], 'import-time visual placeholder is a gap' );
$assert( str_contains( $import['report_card'], 'Accepted/built allowed: no' ), 'import report card stays fail-closed' );
$assert( false === Static_Site_Importer_Owner_Handoff_Evidence::consume( $import )['accepted_built_allowed'], 'consume blocks accepted/built on gaps' );

echo "owner-handoff evidence smoke passed\n";
