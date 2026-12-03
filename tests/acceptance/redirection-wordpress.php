<?php
/** Actual Redirection install, native rule reconciliation, retirement and compensation. */
if ( '1' !== getenv( 'SSI_REDIRECTION_DISPOSABLE' ) || ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	throw new RuntimeException( 'Use an explicitly disposable WordPress CLI runtime.' );
}
$assert = static function ( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message ); } // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI-only assertion evidence.
};
// Studio and other hosts run the canonical CLI as the identity-less site operator.
$assert( 0 === get_current_user_id(), 'The acceptance process runs as the identity-less CLI operator.' );
$import = static function ( array $request, string $user = '' ): array {
	require_once ABSPATH . 'wp-admin/includes/file.php';
	$file = wp_tempnam( 'ssi-redirection-request.json' );
	file_put_contents( $file, wp_json_encode( $request ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Operator-owned temporary request fixture.
	try {
		$output = WP_CLI::runcommand(
			'static-site-importer import --request=' . escapeshellarg( $file ) . ( '' === $user ? '' : ' --user=' . escapeshellarg( $user ) ) . ' --keep-source',
			array(
				'return'     => true,
				'launch'     => true,
				'exit_error' => false,
			)
		);
		foreach ( array_reverse( explode( "\n", trim( $output ) ) ) as $line ) {
			$receipt = json_decode( $line, true );
			if ( is_array( $receipt ) && 'static-site-importer/import-cli-receipt/v1' === ( $receipt['schema'] ?? '' ) ) {
				wp_cache_flush();
				// Check every captured public source after each import scenario,
				// independently of the rule inventory or redirect provider.
				foreach ( $request['source']['files'] ?? array() as $source_file ) {
					$source_path = $source_file['path'] ?? '';
					if ( ! str_ends_with( $source_path, '.html' ) ) {
						continue;
					}
					$source_path = preg_replace( '#^website/#', '', $source_path );
					$source_path = preg_replace( '#(^|/)index\\.html$#', '$1', $source_path );
					$public_path = wp_parse_url( home_url( '/' . $source_path ), PHP_URL_PATH );
					$host_header = wp_parse_url( home_url(), PHP_URL_HOST ) . ':' . wp_parse_url( home_url(), PHP_URL_PORT );
					$probe       = wp_remote_get(
						getenv( 'SSI_REDIRECTION_HTTP_ORIGIN' ) . $public_path,
						array(
							'redirection' => 0,
							'headers'     => array( 'Host' => $host_header ),
						)
					);
					if ( is_wp_error( $probe ) ) {
						throw new RuntimeException( 'Source route HTTP probe failed: ' . $public_path );
					}
					$code          = wp_remote_retrieve_response_code( $probe );
					$location_path = wp_parse_url( wp_remote_retrieve_header( $probe, 'location' ), PHP_URL_PATH );
					if ( $code >= 300 && $code < 400 && trim( rawurldecode( (string) $location_path ), '/' ) === trim( rawurldecode( $public_path ), '/' ) ) {
						throw new RuntimeException( 'Source route redirects to itself: ' . $public_path );
					}
				}
				return $receipt['response'];
			}
		}
		throw new RuntimeException( 'Canonical CLI returned no receipt: ' . substr( $output, 0, 2000 ) );
	} finally {
		wp_delete_file( $file ); }
};
// phpcs:disable WordPress.WP.GlobalVariablesOverride.Prohibited -- Disposable CLI fixture owns these variables.
// Exercise committed post receipts before any scenario installs Redirection.
if ( in_array( 'post-slugs', $args ?? array(), true ) ) {
	update_option( 'permalink_structure', '/%year%/%monthnum%/%day%/%postname%/' );
	$GLOBALS['wp_rewrite']->init();
	flush_rewrite_rules();
	$receipt = array(
		'plan'      => array( 'pages' => array() ),
		'completed' => array( 'pages' => array() ),
	);
	foreach ( array( 'foo', 'foo-bar' ) as $slug ) {
		$id                                       = wp_insert_post(
			array(
				'post_title'  => $slug,
				'post_name'   => $slug,
				'post_type'   => 'post',
				'post_status' => 'publish',
			)
		);
		$source                                   = $slug . '/index.html';
		$receipt['plan']['pages'][]               = array(
			'source_path' => $source,
			'route'       => array( 'path' => '/' . $slug . '/' ),
		);
		$receipt['completed']['pages'][ $source ] = $id;
	}
	$before_wp     = $GLOBALS['wp'];
	$before_query  = $GLOBALS['wp_query'];
	$before_server = $_SERVER;
	$routes        = Static_Site_Importer_Redirection_Materializer::routes( $receipt, array() );
	$assert( array() === $routes, 'Post-slug sources are resolved by core without rules: ' . wp_json_encode( $routes ) );
	$assert( $before_wp === $GLOBALS['wp'] && $before_query === $GLOBALS['wp_query'] && $before_server === $_SERVER, 'Core probing restores request state.' );
	$materialize_args = array(
		'slug'                     => 'post-slugs',
		'materialized_receipt'     => $receipt,
		'materialize_dependencies' => true,
	);
	$assert( ! Static_Site_Importer_Redirection_Materializer::has_intent( $receipt['plan'], $materialize_args ), 'Computed empty inventory has no intent.' );
	$report = Static_Site_Importer_Redirection_Materializer::materialize( array(), $materialize_args );
	$assert( 'completed' === ( $report['status'] ?? '' ) && ! is_dir( WP_PLUGIN_DIR . '/redirection' ), 'Empty inventory never installs Redirection.' );
	$origin = getenv( 'SSI_REDIRECTION_HTTP_ORIGIN' );
	$host   = wp_parse_url( home_url(), PHP_URL_HOST ) . ':' . wp_parse_url( home_url(), PHP_URL_PORT );
	foreach ( array( '/foo/', '/foo-bar/' ) as $path ) {
		$response = wp_remote_get(
			$origin . $path,
			array(
				'redirection' => 0,
				'headers'     => array( 'Host' => $host ),
			)
		);
		$status   = wp_remote_retrieve_response_code( $response );
		$assert( in_array( $status, array( 200, 301 ), true ), 'Core serves post source ' . $path );
		if ( 301 === $status ) {
			$location = wp_remote_retrieve_header( $response, 'location' );
			$assert( trim( wp_parse_url( $location, PHP_URL_PATH ), '/' ) !== trim( $path, '/' ), 'No source redirects to itself.' );
			$final = wp_remote_get(
				$origin . wp_parse_url( $location, PHP_URL_PATH ),
				array(
					'redirection' => 0,
					'headers'     => array( 'Host' => $host ),
				)
			);
			$assert( 200 === wp_remote_retrieve_response_code( $final ), 'Core needs only one canonical redirect.' );
		}
	}
	$collision                                      = $receipt;
	$collision['plan']['pages'][1]['route']['path'] = '/foo-bar-old/';
	$collision['plan']['pages'][1]['source_path']   = 'foo-bar-old/index.html';
	$collision['completed']['pages']['foo-bar-old/index.html'] = $id;
	$routes = Static_Site_Importer_Redirection_Materializer::routes( $collision, array() );
	$assert( ! is_wp_error( $routes ) && isset( $routes['/foo-bar-old/'] ) && get_permalink( $id ) === $routes['/foo-bar-old/'], 'A renamed colliding slug retains its rule.' );
	// Core loosely guesses foo for this alias, but the imported destination is foo-bar.
	$collision['plan']['pages'][1]['route']['path']   = '/fo/';
	$collision['plan']['pages'][1]['source_path']     = 'fo/index.html';
	$collision['completed']['pages']['fo/index.html'] = $id;
	$routes = Static_Site_Importer_Redirection_Materializer::routes( $collision, array() );
	$assert( isset( $routes['/fo/'] ), 'A loose guess to another ID never suppresses a rule.' );
	$collision['plan']['pages'][1]['route']['path'] = '/foo-bar-old/';
	$collision_args                                 = array_merge( $materialize_args, array( 'materialized_receipt' => $collision ) );
	$collision_report                               = Static_Site_Importer_Redirection_Materializer::materialize( array(), $collision_args );
	$assert( 'completed' === ( $collision_report['status'] ?? '' ), 'Collision rules materialize through the native provider.' );
	foreach ( array( '/foo-bar-old/', '/fo/' ) as $collision_path ) {
		$probe = wp_remote_get(
			$origin . $collision_path,
			array(
				'redirection' => 0,
				'headers'     => array( 'Host' => $host ),
			)
		);
		$assert( 301 === wp_remote_retrieve_response_code( $probe ) && get_permalink( $id ) === Static_Site_Importer_Redirection_Materializer::resolved_target( (string) wp_remote_retrieve_header( $probe, 'location' ) ), 'Collision source reaches the committed object without a self-loop.' );
	}
	Static_Site_Importer_Redirection_Materializer::rollback( $collision_report );
	// Keep the following ordinary-import installation scenario independent.
	WP_CLI::runcommand( 'plugin deactivate redirection', array( 'return' => true ) );
	WP_CLI::runcommand( 'plugin delete redirection', array( 'return' => true ) );
	foreach ( array_values( $receipt['completed']['pages'] ) as $post_id ) {
		wp_delete_post( $post_id, true );
	}
	update_option( 'permalink_structure', '' );
	$GLOBALS['wp_rewrite']->init();
	flush_rewrite_rules();
	echo "Post-slug and collision acceptance: passed\n";
	return;
}
// phpcs:enable WordPress.WP.GlobalVariablesOverride.Prohibited
// One real import on a path-scoped home reproduces build-host route matching.
if ( in_array( 'home-path', $args ?? array(), true ) ) {
	$request = array(
		'operation' => 'apply',
		'slug'      => 'home-path-acceptance',
		'activate'  => true,
		'source'    => array(
			'type'       => 'files',
			'entrypoint' => 'website/index.html',
			'files'      => array(
				array(
					'path'    => 'website/index.html',
					'content' => '<html><head><title>Home</title></head><body><main><h1>Home</h1><a href="about.html">About</a></main></body></html>',
				),
				array(
					'path'    => 'website/about.html',
					'content' => '<html><head><title>About</title></head><body><main><h1>About</h1></main></body></html>',
				),
			),
		),
	);
	$result  = $import( $request );
	$assert( true === ( $result['success'] ?? false ), 'Path-scoped home import completes: ' . wp_json_encode( $result ) );
	$GLOBALS['wp_rewrite']->init();
	require_once WP_PLUGIN_DIR . '/redirection/redirection.php';
	red_start_rest();
	$inventory = Static_Site_Importer_Redirection_Materializer::api( 'GET', 'redirect', array( 'per_page' => 200 ) );
	$rules     = array();
	foreach ( $inventory['items'] ?? array() as $item ) {
		$rules[ $item['url'] ] = $item['action_data']['url'];
	}
	ksort( $rules );
	echo 'Path-scoped rule inventory: ' . wp_json_encode( $rules ) . "\n";
	$assert( array( '/scope:acceptance/about.html' => '/scope:acceptance/about/' ) === $rules, 'Only the HTML alias remains, expressed as a full request path for Redirection.' );
	$origin = getenv( 'SSI_REDIRECTION_HTTP_ORIGIN' );
	$host   = wp_parse_url( home_url(), PHP_URL_HOST ) . ':' . wp_parse_url( home_url(), PHP_URL_PORT );
	foreach ( array(
		'/'           => 200,
		'/about/'     => 200,
		'/about'      => 301,
		'/about.html' => 301,
	) as $source_route => $expected_status ) {
		$response = wp_remote_get(
			$origin . '/scope:acceptance' . $source_route,
			array(
				'redirection' => 0,
				'headers'     => array( 'Host' => $host ),
			)
		);
		$assert( ! is_wp_error( $response ) && wp_remote_retrieve_response_code( $response ) === $expected_status, 'Path-scoped HTTP status for ' . $source_route );
		if ( 301 === $expected_status ) {
			$assert( home_url( '/about/' ) === Static_Site_Importer_Redirection_Materializer::resolved_target( (string) wp_remote_retrieve_header( $response, 'location' ) ), 'Alias and slash canonicalization reach the native page.' );
		}
	}
	echo "Path-scoped home acceptance: passed\n";
	return;
}
$scope_name                   = 'redirection-acceptance-with-a-long-stable-source-identity';
$request                      = array(
	'operation' => 'apply',
	'slug'      => $scope_name,
	'activate'  => true,
	'overwrite' => true,
	'source'    => array(
		'type'       => 'files',
		'entrypoint' => 'website/index.html',
		'files'      => array(
			array(
				'path'    => 'website/index.html',
				'content' => '<html><head><title>Routes</title></head><body><main><h1>Source route migration</h1><a href="/destination">Destination</a></main></body></html>',
			),
			array(
				'path'    => 'website/destination.html',
				'content' => '<html><head><title>Destination</title></head><body><main><h1>Native destination</h1><p>Preserved native document.</p></main></body></html>',
			),
		),
	),
);
$request['source']['files'][] = array(
	'path'    => 'website/notes/deep/index.html',
	'content' => '<html><head><title>Nested document</title></head><body><main><h1>Nested native document</h1></main></body></html>',
);
$request['source']['files'][] = array(
	'path'    => 'website/tag/topic/page/1/index.html',
	'content' => '<html><head><title>Numeric nested route</title></head><body><main><h1>Native numeric document</h1></main></body></html>',
);
$plain                        = $import( $request );
$assert( true === ( $plain['success'] ?? false ), 'Ordinary import completes.' );
$assert( is_dir( WP_PLUGIN_DIR . '/redirection' ), 'Ordinary source documents install their sole continuity provider.' );
// The import ran in a child process; load its permalink structure here.
$GLOBALS['wp_rewrite']->init();
$request['source']['files'][] = array(
	'path'    => 'website/_redirects',
	// Redirection stores sources decoded; a percent-encoded UTF-8 alias must
	// own one decoded rule that the encoded request still reaches (#2384).
	'content' => "/old /destination.html 301\n/blogi/ik%C3%A4ihmisen /destination.html 301\n/legacy-labels/time+%26amp%3B+place /destination.html 301\n",
);
$result                       = $import( $request );
$assert( true === ( $result['success'] ?? false ), 'The identity-less CLI operator installs, prepares and configures native Redirection from typed captured aliases: ' . wp_json_encode( $result ) );
// The parent proof request began before installation. Use the provider's own bootstrap.
if ( ! defined( 'REDIRECTION_VERSION' ) ) {
	require_once WP_PLUGIN_DIR . '/redirection/redirection.php'; }
if ( function_exists( 'red_start_rest' ) ) {
	red_start_rest(); }
$owned   = get_option( Static_Site_Importer_Redirection_Materializer::OWNERSHIP_OPTION, array() );
$scope   = $owned[ $scope_name ] ?? array();
$rule_id = (int) ( $scope['rules']['/old']['id'] ?? 0 );
$assert( $rule_id > 0 && Static_Site_Importer_Redirection_Materializer::available(), 'A real native rule and ready provider database exist.' );
$groups       = Static_Site_Importer_Redirection_Materializer::api( 'GET', 'group', array( 'per_page' => 200 ) );
$native_group = array_values( array_filter( $groups['items'] ?? array(), static fn( array $group ): bool => (int) $group['id'] === (int) $scope['group_id'] ) );
$assert( 1 === count( $native_group ) && 50 === strlen( $native_group[0]['name'] ) && 'Imported source routes: ' . substr( hash( 'sha256', $scope_name ), 0, 26 ) === $native_group[0]['name'], 'Long scope identity is preserved within the native provider name bound.' );
$assert( array( '/blogi/ikäihmisen', '/destination.html', '/legacy-labels/time+&+place', '/old' ) === array_keys( $scope['rules'] ), 'Served HTML and explicit aliases, the percent-encoded one in the provider canonical decoded form, are the native Redirection rules: ' . wp_json_encode( array_keys( $scope['rules'] ) ) );
$nested = get_page_by_path( 'notes/deep', OBJECT, 'page' );
$assert( $nested instanceof WP_Post && '/notes/deep/' === wp_parse_url( get_permalink( $nested->ID ), PHP_URL_PATH ), 'Nested documents are committed at their own nested permalink and need no native rule.' );
$assert( ! isset( $scope['rules']['/index.html'] ) && ! isset( $scope['rules']['/notes/deep/index.html'] ) && ! isset( $scope['rules']['/tag/topic/page/1/index.html'] ), 'Capture index filenames do not create public aliases.' );
$assert( ! is_file( get_stylesheet_directory() . '/portable-source-routes.php' ) && ! is_file( get_stylesheet_directory() . '/ssi-runtime/includes/source-route-redirect.php' ), 'Generated themes contain no source-route runtime.' );
$again = $import( $request, 'admin' );
$assert( true === ( $again['success'] ?? false ) && get_option( Static_Site_Importer_Redirection_Materializer::OWNERSHIP_OPTION, array() ) === $owned, 'An authenticated administrator reimport retains exact native IDs and configuration.' );
// The operator grant is scoped to SSI's own provider dispatch: a direct anonymous call stays refused.
$assert( false === has_filter( 'redirection_capability_check', array( Static_Site_Importer_Redirection_Materializer::class, 'operator_access' ) ), 'No operator provider grant remains registered after SSI provider calls.' );
$anonymous = rest_do_request( new WP_REST_Request( 'GET', '/redirection/v1/redirect' ) );
$assert( $anonymous->is_error() && in_array( $anonymous->get_status(), array( 401, 403 ), true ), 'A direct provider REST call without a user is still refused: ' . $anonymous->get_status() );
$destination = get_page_by_path( 'destination', OBJECT, 'page' );
$assert( $destination instanceof WP_Post, 'Native destination page exists.' );
$entity_probe = wp_remote_get(
	getenv( 'SSI_REDIRECTION_HTTP_ORIGIN' ) . '/legacy-labels/time+%26+place',
	array(
		'redirection' => 0,
		'headers'     => array( 'Host' => wp_parse_url( home_url(), PHP_URL_HOST ) . ':' . wp_parse_url( home_url(), PHP_URL_PORT ) ),
	)
);
$assert( 301 === wp_remote_retrieve_response_code( $entity_probe ) && get_permalink( $destination->ID ) === Static_Site_Importer_Redirection_Materializer::resolved_target( (string) wp_remote_retrieve_header( $entity_probe, 'location' ) ), 'The entity source in Redirection canonical request form reaches the committed page permalink.' );
$receipt = array(
	'theme'     => array( 'slug' => $scope_name ),
	'plan'      => array(
		'pages' => array(
			array(
				'source_path' => 'website/destination.html',
				'route'       => array( 'path' => '/destination' ),
			),
		),
	),
	'completed' => array( 'pages' => array( 'website/destination.html' => (int) $destination->ID ) ),
);
// Keep the full committed document inventory during fault injection, so a
// retried failed deletion has not already replayed unrelated retirement rows.
foreach ( array( 'website/index.html', 'website/notes/deep/index.html' ) as $source_path ) {
	$source_posts = get_posts(
		array(
			'post_type'   => 'page',
			'meta_key'    => Static_Site_Importer_Source_Route::META_KEY,
			'meta_value'  => Static_Site_Importer_Source_Route::public_source_route( $source_path ),
			'numberposts' => 1,
		)
	);
	$assert( 1 === count( $source_posts ), 'Committed fixture document exists: ' . $source_path );
	$receipt['plan']['pages'][]                    = array( 'source_path' => $source_path );
	$receipt['completed']['pages'][ $source_path ] = $source_posts[0]->ID;
}
$temporary = Static_Site_Importer_Redirection_Materializer::materialize(
	array( 'redirects' => array() ),
	array(
		'materialized_receipt' => $receipt,
		'source_route_aliases' => array(
			array(
				'from' => 'old',
				'to'   => 'destination.html',
			),
			array(
				'from' => 'blogi/ik%C3%A4ihmisen',
				'to'   => 'destination.html',
			),
			array(
				'from' => 'legacy-labels/time+%26amp%3B+place',
				'to'   => 'destination.html',
			),
			array(
				'from' => 'temporary',
				'to'   => 'destination.html',
			),
		),
	)
);
$assert( ! is_wp_error( $temporary ) && 'completed' === $temporary['status'], 'Native rule updates return mutation journals.' );
$noop_delete = static function ( mixed $response, WP_REST_Server $server, WP_REST_Request $native_request ): mixed {
	return '/redirection/v1/bulk/redirect/delete' === $native_request->get_route() ? new WP_REST_Response( array() ) : $response;
};
add_filter( 'rest_pre_dispatch', $noop_delete, 10, 3 );
try {
	$unproven_restore = Static_Site_Importer_Redirection_Materializer::rollback( $temporary );
} finally {
	remove_filter( 'rest_pre_dispatch', $noop_delete, 10 );
}
$assert( 'failed' === $unproven_restore['status'] && 'native_redirect_restore_unproven' === $unproven_restore['reason'], 'A successful API response without a native deletion never claims rollback success.' );
$rolled_back = Static_Site_Importer_Redirection_Materializer::rollback( $temporary );
$assert( 'rolled_back' === $rolled_back['status'] && get_option( Static_Site_Importer_Redirection_Materializer::OWNERSHIP_OPTION, array() ) === $owned, 'Compensation removes temporary rules and restores ownership: ' . wp_json_encode( $rolled_back ) );
$retired = Static_Site_Importer_Redirection_Materializer::materialize(
	array( 'redirects' => array() ),
	array(
		'materialized_receipt' => $receipt,
		'source_route_aliases' => array(),
	)
);
$assert( ! is_wp_error( $retired ) && 'completed' === $retired['status'], 'Removed source aliases retire their owned native rules: ' . ( is_wp_error( $retired ) ? $retired->get_error_message() : wp_json_encode( $retired ) ) );
$retirement_rollback = Static_Site_Importer_Redirection_Materializer::rollback( $retired );
$assert( 'rolled_back' === $retirement_rollback['status'] && get_option( Static_Site_Importer_Redirection_Materializer::OWNERSHIP_OPTION, array() ) === $owned, 'Retirement compensation preserves original native rule IDs.' );
$fail_readback = static function ( mixed $response, WP_REST_Server $server, WP_REST_Request $native_request ): mixed {
	$filter = $native_request->get_param( 'filterBy' );
	return 'GET' === $native_request->get_method() && '/redirection/v1/redirect' === $native_request->get_route() && '/readback-failure' === ( $filter['url'] ?? '' ) ? new WP_Error( 'acceptance_readback_failure', 'Injected native readback failure.', array( 'status' => 503 ) ) : $response;
};
add_filter( 'rest_pre_dispatch', $fail_readback, 10, 3 );
try {
	$failed_readback = Static_Site_Importer_Redirection_Materializer::materialize(
		array( 'redirects' => array() ),
		array(
			'materialized_receipt' => $receipt,
			'source_route_aliases' => array(
				array(
					'from' => 'old',
					'to'   => 'destination.html',
				),
				array(
					'from' => 'readback-failure',
					'to'   => 'destination.html',
				),
			),
		)
	);
} finally {
	remove_filter( 'rest_pre_dispatch', $fail_readback, 10 );
}
$assert( ! is_wp_error( $failed_readback ) && 'failed' === $failed_readback['status'] && ! empty( $failed_readback['rollback']['rules'] ), 'A readback failure retains the already committed native rule journal.' );
$readback_rollback = Static_Site_Importer_Redirection_Materializer::rollback( $failed_readback );
$assert( 'rolled_back' === $readback_rollback['status'] && get_option( Static_Site_Importer_Redirection_Materializer::OWNERSHIP_OPTION, array() ) === $owned, 'Readback failure compensation restores native state and ownership.' );
$deny_ownership_write = static fn( mixed $next, mixed $old ): mixed => $old;
add_filter( 'pre_update_option_' . Static_Site_Importer_Redirection_Materializer::OWNERSHIP_OPTION, $deny_ownership_write, 10, 2 );
try {
	$failed_write = Static_Site_Importer_Redirection_Materializer::materialize(
		array( 'redirects' => array() ),
		array(
			'materialized_receipt' => $receipt,
			'source_route_aliases' => array(
				array(
					'from' => 'old',
					'to'   => 'destination.html',
				),
				array(
					'from' => 'write-failure',
					'to'   => 'destination.html',
				),
			),
		)
	);
} finally {
	remove_filter( 'pre_update_option_' . Static_Site_Importer_Redirection_Materializer::OWNERSHIP_OPTION, $deny_ownership_write, 10 );
}
$assert( ! is_wp_error( $failed_write ) && 'failed' === $failed_write['status'] && ! empty( $failed_write['mutations'] ), 'A denied ownership write retains its actual native mutation journal.' );
$failure_receipt = array( 'status' => 'partial' );
Static_Site_Importer_Entity_Compensation::append(
	$failure_receipt,
	array(
		'entities' => array(
			'native-rule-fault' => array(
				'adapter'  => Static_Site_Importer_Redirection_Materializer::adapter(),
				'manifest' => array( 'redirects' => array() ),
			),
		),
	),
	array( 'native-rule-fault' => $failed_write ),
	'after_pages',
	'ownership_write_failed'
);
$assert( 'rolled_back' === ( $failure_receipt['entity_compensation']['status'] ?? '' ) && get_option( Static_Site_Importer_Redirection_Materializer::OWNERSHIP_OPTION, array() ) === $owned, 'Generic failed-provider compensation restores native rules and exact ownership.' );
$owner_page = wp_insert_post(
	array(
		'post_type'    => 'page',
		'post_status'  => 'publish',
		'post_title'   => 'Owner destination',
		'post_name'    => 'owner-destination',
		'post_content' => '<!-- wp:paragraph --><p>Owner-managed route.</p><!-- /wp:paragraph -->',
	),
	true
);
$assert( ! is_wp_error( $owner_page ), 'Owner destination exists.' );
$edited = Static_Site_Importer_Redirection_Materializer::api( 'POST', 'redirect/' . $rule_id, array_replace( $scope['rules']['/old']['config'], array( 'action_data' => array( 'url' => get_permalink( $owner_page ) ) ) ) );
$assert( ! is_wp_error( $edited ), 'The owner can edit the native rule using the same provider API as its admin UI.' );
$before_content                                       = get_post_field( 'post_content', $destination->ID );
$conflicting_request                                  = $request;
$conflicting_request['source']['files'][1]['content'] = '<html><body><main><h1>Unaccepted late-stage content</h1></main></body></html>';
$conflict = $import( $conflicting_request );
$assert( false === ( $conflict['success'] ?? true ), 'Reimport protects an owner-edited native rule.' );
$assert( get_post_field( 'post_content', $destination->ID ) === $before_content, 'A late native provider failure restores preexisting page content.' );
if ( ! function_exists( 'blocks_engine_php_transformer_convert_format' ) ) {
	require_once dirname( __DIR__, 2 ) . '/vendor/automattic/blocks-engine-php-transformer/php-transformer.php';
}
require_once dirname( __DIR__, 2 ) . '/includes/class-static-site-importer-theme-exporter.php';
$unsupported_config                                       = $edited['item'];
$unsupported_config['match_data']['source']['flag_query'] = 'ignore';
$unsupported_edit = Static_Site_Importer_Redirection_Materializer::api( 'POST', 'redirect/' . $rule_id, $unsupported_config );
$assert( ! is_wp_error( $unsupported_edit ), 'Native owner query behavior can change.' );
$unsupported_export = Static_Site_Importer_Theme_Exporter::export_theme( array( 'theme_slug' => $scope_name ) );
$assert( is_wp_error( $unsupported_export ) && 'static_site_importer_redirect_export_unproven' === $unsupported_export->get_error_code(), 'Export explicitly rejects native matcher changes that exact-path aliases cannot preserve.' );
$restored_edit = Static_Site_Importer_Redirection_Materializer::api( 'POST', 'redirect/' . $rule_id, $edited['item'] );
$assert( ! is_wp_error( $restored_edit ), 'Owner query behavior is restored before portable export.' );
$exported = Static_Site_Importer_Theme_Exporter::export_theme( array( 'theme_slug' => $scope_name ) );
$assert( ! is_wp_error( $exported ), 'The full current site exports native rules and their actual target documents: ' . ( is_wp_error( $exported ) ? $exported->get_error_message() : '' ) );
$artifact = $exported['website_artifact'];
$assert( count( $scope['rules'] ) === ( $artifact['report']['redirect_count'] ?? 0 ) && 'redirects' === ( $artifact['metadata']['runtime_declarations'][0]['capability'] ?? '' ), 'Export retains native rule inventory and provider dependency intent.' );
$evidence = dirname( __DIR__, 2 ) . '/artifacts/redirection';
file_put_contents( $evidence . '/export.json', wp_json_encode( $artifact ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Disposable proof artifact.
$transport_files = array_map(
	static function ( array $file ): array {
		if ( 'base64' === ( $file['encoding'] ?? '' ) ) {
			$file['content_base64'] = $file['content'];
			unset( $file['content'] );
		}
		return $file;
	},
	$artifact['files']
);
// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Disposable second-site request artifact.
file_put_contents(
	$evidence . '/reimport-request.json',
	wp_json_encode(
		array(
			'operation' => 'apply',
			'slug'      => 'redirection-roundtrip',
			'activate'  => true,
			'source'    => array(
				'type'       => 'files',
				'entrypoint' => $artifact['entrypoint'],
				'files'      => $transport_files,
				'metadata'   => $artifact['metadata'],
			),
		)
	)
);
// Prove each committed old path over HTTP, independent of the generated theme.
$check_routes = static function () use ( $assert, $scope_name ): void {
	$ownership = get_option( Static_Site_Importer_Redirection_Materializer::OWNERSHIP_OPTION, array() );
	foreach ( $ownership[ $scope_name ]['rules'] as $from => $rule ) {
		$native = Static_Site_Importer_Redirection_Materializer::api( 'GET', 'redirect', array( 'filterBy' => array( 'id' => (string) $rule['id'] ) ) );
		$target = $native['items'][0]['action_data']['url'] ?? null;
		foreach ( array( 'GET', 'HEAD' ) as $method ) {
			// Request the path as a browser sends it: percent-encoded.
			$origin   = getenv( 'SSI_REDIRECTION_HTTP_ORIGIN' );
			$origin   = $origin ? $origin : home_url();
			$host     = wp_parse_url( home_url(), PHP_URL_HOST );
			$port     = wp_parse_url( home_url(), PHP_URL_PORT );
			$response = wp_remote_request(
				$origin . implode( '/', array_map( 'rawurlencode', explode( '/', $from ) ) ),
				array(
					'method'      => $method,
					'redirection' => 0,
					'headers'     => array( 'Host' => $host . ( $port ? ':' . $port : '' ) ),
				)
			);
			$assert( ! is_wp_error( $response ) && 301 === wp_remote_retrieve_response_code( $response ) && wp_remote_retrieve_header( $response, 'location' ) === $target && str_starts_with( (string) $target, '/' ), $method . ' reaches the native destination for ' . $from );
		}
	}
};
$check_routes();
$imported_theme = get_stylesheet();
$stock_themes   = array_filter( wp_get_themes(), static fn( WP_Theme $theme ): bool => str_starts_with( $theme->get_stylesheet(), 'twenty' ) );
$assert( array() !== $stock_themes, 'A stock theme is available for continuity proof.' );
switch_theme( reset( $stock_themes )->get_stylesheet() );
$check_routes();
switch_theme( $imported_theme );

$event_request = array(
	'operation' => 'apply',
	'slug'      => 'native-event-redirect',
	'activate'  => false,
	'overwrite' => true,
	'source'    => array(
		'type'       => 'files',
		'entrypoint' => 'website/event-home.html',
		'files'      => array(
			array(
				'path'    => 'website/event-home.html',
				'content' => '<html><head><title>Event home</title></head><body><main><h1>Event home</h1></main></body></html>',
			),
			array(
				'path'     => 'website/event-detail.html',
				'content'  => '<html><head><title>Native route gathering</title><script type="application/ld+json">{"@context":"https://schema.org","@type":"Event","name":"Native route gathering","startDate":"2027-04-03T18:00:00Z","endDate":"2027-04-03T20:00:00Z"}</script></head><body><main><h1>Native route gathering</h1><p>Committed provider-owned event content.</p></main></body></html>',
				'metadata' => array( 'route_path' => '/event-detail' ),
			),
		),
	),
);
$native_event  = $import( $event_request );
$assert( true === ( $native_event['success'] ?? false ), 'A genuine producer-declared event materializes and transfers its native route: ' . wp_json_encode( $native_event ) );
$event_owned = get_option( Static_Site_Importer_Redirection_Materializer::OWNERSHIP_OPTION, array() );
$assert( ! empty( $event_owned['native-event-redirect']['rules']['/event-detail']['id'] ), 'A provider-owned CPT source route has a real native redirect rule.' );
echo wp_json_encode(
	array(
		'status'             => 'passed',
		'wordpress'          => get_bloginfo( 'version' ),
		'provider_version'   => REDIRECTION_VERSION,
		'rule_id'            => $rule_id,
		'reimport'           => 'idempotent',
		'rollback'           => 'restored',
		'retirement'         => 'reversible',
		'owner_route'        => get_permalink( $owner_page ),
		'source_routes'      => array_keys( $scope['rules'] ),
		'http_methods'       => array( 'GET', 'HEAD' ),
		'stock_theme_switch' => 'passed',
	)
) . "\n";
