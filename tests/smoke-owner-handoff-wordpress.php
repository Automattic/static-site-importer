<?php
/**
 * Regression target for #3083 through the public artifact import entry point.
 *
 * Run each mode on a fresh disposable SQLite WordPress through wp eval-file.
 * The default is the published-import guard. SSI_V159_MODE=draft checks
 * the explicit-draft control in a separate site.
 *
 * @package StaticSiteImporter
 */

if (
	'1' !== getenv( 'SSI_V159_DISPOSABLE' ) ||
	! defined( 'WP_CLI' ) || ! WP_CLI ||
	! defined( 'SQLITE_DB_DROPIN_VERSION' ) ||
	'http://localhost:8090' !== untrailingslashit( home_url() ) ||
	'SSI Release Import Gate' !== get_option( 'blogname' )
) {
	throw new RuntimeException( 'Use a fresh, disposable SQLite WordPress CLI fixture with SSI_V159_DISPOSABLE=1.' );
}

$assert = static function ( bool $ok, string $message ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $message ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI assertion.
	}
};
$mode   = getenv( 'SSI_V159_MODE' ) ?: 'guard';
$assert( in_array( $mode, array( 'guard', 'draft', 'clean', 'status', 'route', 'provider' ), true ), 'Unknown fixture mode.' );
$assert( class_exists( 'Static_Site_Importer_Theme_Generator' ), 'Activate the fixture importer and install its locked dependencies.' );

$admin = get_user_by( 'login', 'admin' );
$assert( $admin instanceof WP_User, 'Expected fixture administrator is missing.' );
$assert( empty( get_page_by_path( 'ssi-check-hours' ) ), 'Use a fresh fixture; the expected test route already exists.' );
wp_set_current_user( $admin->ID );
update_option( 'permalink_structure', '/%postname%/' );
flush_rewrite_rules( false );
if ( 'provider' === $mode ) {
	$provider_source = 'products/provider.html';
	$provider_route  = '/products/provider';
	$artifact        = array(
		'entrypoint'           => 'index.html',
		'files'                => array( 'index.html' => '<main><h1>Home</h1></main>', $provider_source => '<main><h1>Provider item</h1></main>' ),
		'runtime_declarations' => array(
			array(
				'kind' => 'entity_collection', 'type' => 'products', 'source_path' => 'index.html',
				'payload' => array( 'schema' => 'generic/products/v1', 'entities' => array(
					array(
						'id' => 'provider-item', 'name' => 'Provider item', 'slug' => 'provider-item', 'regular_price' => '20',
						'source_path' => $provider_source, 'source_route' => $provider_route,
						'whole_page_candidate' => 'blocks-engine/whole-page-candidate/v1',
					),
				) ),
			),
		),
	);
	$compiler = new \Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler();
	$plan     = $compiler->compile( $artifact )->toArray()['source_reports']['wordpress_site_plan'];
	$page     = array_column( $plan['pages'], null, 'source_path' )[ $provider_source ];
	$claim    = $page['whole_page_candidates'][0];
	$destination = wp_insert_post(
		array( 'post_type' => 'page', 'post_name' => 'provider-drift', 'post_title' => 'Provider item', 'post_status' => 'publish' ),
		true
	);
	$assert( is_int( $destination ) && $destination > 0, 'The fixture must save a real provider destination.' );
	$claim['schema']              = Static_Site_Importer_Whole_Page_Handoff::SCHEMA;
	$claim['status']              = 'committed';
	$claim['destination_post_id'] = $destination;
	$claim['post_type']           = 'page';
	$receipt = Static_Site_Importer_Site_Plan_Persistence::materialize(
		$plan,
		array( 'slug' => 'ssi-v159-provider', 'activate' => true, 'whole_page_provider_results' => array( $claim ) )
	);
	$assert( 'completed' === ( $receipt['status'] ?? null ), 'Provider route materialization must complete.' );
	$assert( $destination === ( $receipt['completed']['pages'][ $provider_source ] ?? null ), 'The provider destination must own the stored source record.' );
	$assert( 'publish' === get_post_status( $destination ) && home_url( '/provider-drift/' ) === get_permalink( $destination ), 'The provider fixture must persist the wrong permalink.' );
	$document = Static_Site_Importer_Owner_Handoff_Evidence::compose_from_import( array( 'materialization_receipt' => $receipt ) );
	$findings = array_filter(
		$document['findings'],
		static fn ( array $row ): bool => 'route_content_completeness' === $row['dimension'] && $provider_source === $row['component']
	);
	echo "Provider destination and drift were physically verified.\n";
	$assert( 1 === count( $findings ), 'The handoff must include the provider-owned mismatch.' );
	$finding = reset( $findings );
	$assert( 'hard_failure' === $finding['status'] && str_contains( $finding['recommended_next_action'], 'permalink_mismatch' ), 'Provider route drift must fail handoff.' );
	echo "Provider route drift correctly blocked handoff.\n";
	return;
}

$files = array(
	array(
		'path'    => 'website/index.html',
		'content' => '<!doctype html><html><head><title>Fixture shop</title></head><body><main><h1>Fixture shop</h1><p><a href="/fixture-hours/">See opening hours</a>.</p></main></body></html>',
	),
	array(
		'path'    => 'website/fixture-hours/index.html',
		'content' => '<!doctype html><html><head><title>Fixture hours</title></head><body><main><h1>Fixture hours</h1><p>Open at ten.</p></main></body></html>',
	),
);
$args  = array(
	'slug'        => 'ssi-v159-fixture',
	'name'        => 'Owner handoff fixture',
	'activate'    => true,
	'page_routes' => array( 'website/fixture-hours/index.html' => array( 'slug' => 'ssi-check-hours' ) ),
);

if ( 'draft' !== $mode ) {
	$files[] = array(
		'path'    => 'website/privacy-policy/index.html',
		'content' => '<!doctype html><html><head><title>Privacy policy</title></head><body><main><h1>Privacy policy</h1><p>Fictional policy text.</p></main></body></html>',
	);
	$files[] = array(
		'path'    => 'website/fixture-pickup/index.html',
		'content' => '<!doctype html><html><head><title>Pickup</title></head><body><main><h1>Pickup</h1><p>Use the side door.</p></main></body></html>',
	);
} else {
	$args['post_status'] = 'draft';
}

// Inject faults at the actual persistence seam, after SSI chooses what to
// write. WordPress stores and resolves the resulting real records.
$force_drift = static function ( array $post ) use ( $mode ): array {
	if ( 'page' !== ( $post['post_type'] ?? '' ) ) {
		return $post;
	}
	if ( in_array( $mode, array( 'guard', 'status' ), true ) && 'privacy-policy' === $post['post_name'] ) {
		$post['post_status'] = 'draft';
	}
	if ( in_array( $mode, array( 'guard', 'route' ), true ) && 'fixture-pickup' === $post['post_name'] ) {
		$post['post_name'] = 'fixture-pickup-drift';
	}
	return $post;
};
$block_http = static fn() => new WP_Error( 'ssi_fixture_offline', 'The isolated fixture allows no outbound HTTP.' );
add_filter( 'pre_http_request', $block_http );
if ( 'draft' !== $mode ) {
	add_filter( 'wp_insert_post_data', $force_drift );
}
try {
	$result = Static_Site_Importer_Theme_Generator::import_website_artifact(
		array( 'entrypoint' => 'website/index.html', 'files' => $files ),
		$args
	);
} finally {
	remove_filter( 'wp_insert_post_data', $force_drift );
	remove_filter( 'pre_http_request', $block_http );
}
$assert( ! is_wp_error( $result ), 'Import must complete: ' . ( is_wp_error( $result ) ? $result->get_error_code() : '' ) );
$receipt = $result['materialization_receipt'] ?? array();
$assert( 'completed' === ( $receipt['status'] ?? null ), 'Route mismatches must leave the completed write receipt intact.' );
$pages   = $receipt['completed']['pages'];
$hours   = (int) ( $pages['website/fixture-hours/index.html'] ?? 0 );
$home    = (int) ( $pages['website/index.html'] ?? 0 );
$assert( $hours > 0 && $home > 0 && $hours !== $home, 'Expected separate physical records with wrapped source keys.' );
clean_post_cache( $hours );
$assert( 'ssi-check-hours' === get_page_uri( $hours ), 'Expected the selected destination slug.' );

$handoff    = $result['import_report']['owner_handoff_evidence'];
$dimensions = array_column( $handoff['dimensions'], 'status', 'id' );
$route_state = $dimensions['route_content_completeness'] ?? '';
$route_findings = array_values( array_filter( $handoff['findings'], static fn( array $row ): bool => 'route_content_completeness' === $row['dimension'] ) );
if ( 'draft' === $mode ) {
	$assert( 'draft' === get_post_status( $hours ), 'The explicit draft must be physically saved as draft.' );
	$assert( 'pass' === $route_state && array() === $route_findings, 'An explicitly requested draft with retained route intent should pass this dimension.' );
	echo "Explicit draft control passed.\n";
	return;
}

$policy = (int) ( $pages['website/privacy-policy/index.html'] ?? 0 );
$pickup = (int) ( $pages['website/fixture-pickup/index.html'] ?? 0 );
$assert( 4 === count( array_unique( array( $home, $hours, $policy, $pickup ) ) ) && $policy > 0 && $pickup > 0, 'All four imported rows must have distinct physical identities.' );
clean_post_cache( $policy );
clean_post_cache( $pickup );
$assert( 'publish' === get_post_status( $hours ) && home_url( '/ssi-check-hours/' ) === get_permalink( $hours ) && $hours === url_to_postid( home_url( '/ssi-check-hours/' ) ), 'Rewritten control route must resolve to the imported record.' );
$assert( str_contains( get_post_field( 'post_content', $home ), '/ssi-check-hours/' ), 'The imported source link must follow the selected destination.' );
$bad_status = in_array( $mode, array( 'guard', 'status' ), true );
$bad_route  = in_array( $mode, array( 'guard', 'route' ), true );
$policy_status = $bad_status ? 'draft' : 'publish';
$pickup_path   = $bad_route ? '/fixture-pickup-drift/' : '/fixture-pickup/';
$assert( $policy_status === get_post_status( $policy ), 'The physical policy status must match this case.' );
$assert( 'publish' === get_post_status( $pickup ) && home_url( $pickup_path ) === get_permalink( $pickup ), 'The pickup must have the expected saved status and permalink.' );
$assert( $bad_route !== ( $pickup === url_to_postid( home_url( '/fixture-pickup/' ) ) ), 'WordPress must resolve the intended pickup route only in the non-drift cases.' );

$expected_state = $bad_status || $bad_route ? 'hard_failure' : 'pass';
echo 'V159 physical checks passed; route dimension was ' . $route_state . ".\n";
$assert( $expected_state === $route_state, 'Unexpected handoff route dimension after the physical checks.' );
if ( 'pass' === $expected_state ) {
	$assert( array() === $route_findings, 'The clean import must have no route findings.' );
	return;
}
$consumed = Static_Site_Importer_Owner_Handoff_Evidence::consume( $handoff );
$assert( false === $consumed['accepted_built_allowed'], 'The real owner-handoff consumer must block acceptance.' );
$findings_by_route = array();
foreach ( $route_findings as $row ) {
	$findings_by_route[ rtrim( $row['route'], '/' ) ] = $row;
}
$assert( count( $route_findings ) === (int) $bad_status + (int) $bad_route, 'Each mismatch must yield exactly one route finding.' );
if ( $bad_status ) {
	$finding = $findings_by_route['/privacy-policy'] ?? array();
	$detail  = $finding['recommended_next_action'] ?? '';
	$assert( 'privacy-policy/index.html' === ( $finding['component'] ?? null ) && str_contains( $detail, 'status_mismatch' ) &&
		str_contains( $detail, 'draft' ) && str_contains( $detail, 'publish' ), 'The policy finding must name the source and both statuses.' );
}
if ( $bad_route ) {
	$finding = $findings_by_route['/fixture-pickup'] ?? array();
	$detail  = $finding['recommended_next_action'] ?? '';
	$assert( 'fixture-pickup/index.html' === ( $finding['component'] ?? null ) && str_contains( $detail, 'permalink_mismatch' ) &&
		str_contains( $detail, 'publish' ) && str_contains( $detail, 'fixture-pickup-drift' ), 'The pickup finding must name the source, saved status and wrong destination.' );
}
echo "Owner handoff route guard fixture passed.\n";