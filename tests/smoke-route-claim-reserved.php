<?php
/**
 * Standalone regression for route claims at the materialization boundary.
 *
 * @package StaticSiteImporter
 */

// phpcs:disable WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.Files.FileName.InvalidClassFileName -- Standalone WordPress and provider doubles.


define( 'SSI_COMPANION_DOUBLES_ONLY', true );
require __DIR__ . '/smoke-companion-plugin.php';
require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-site-plan-persistence.php';
require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-redirects-manifest.php';
require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-current-site-capabilities.php';
require_once dirname( __DIR__ ) . '/includes/integrations/redirection/class-static-site-importer-redirection-materializer.php';

function home_url( string $path = '' ): string {
	return 'https://native.test' . $path;
}
function wp_parse_url( string $url, int $component ): mixed {
	return parse_url( $url, $component );
}
function get_permalink( int $id ): string {
	$route = get_option( 'static_site_importer_post_routes', array() )[ $id ] ?? '/native-' . $id . '/';
	return home_url( $route );
}
function get_post_type( int $id ): string {
	return 20 === $id ? 'product' : 'post';
}
function get_posts( array $args ): array {
	return array();
}
function sanitize_title_for_query( string $slug ): string {
	return strtolower( $slug );
}
function url_to_postid( string $url ): int {
	return '/product/widget' === rtrim( (string) wp_parse_url( $url, PHP_URL_PATH ), '/' ) ? 20 : 0;
}
function redirect_canonical( string $url, bool $redirect ): bool {
	return false;
}
function redirect_guess_404_permalink(): bool {
	return false;
}
function flush_rewrite_rules( bool $hard ): void {}

class Route_Test_Redirection_Status {
	public function get_json(): array {
		return array( 'status' => 'ok' );
	}
	public function needs_installing(): bool {
		return false;
	}
	public function needs_updating(): bool {
		return false;
	}
	public function is_error(): bool {
		return false;
	}
}
class_alias( Route_Test_Redirection_Status::class, 'Redirection\\Database\\Status' );

class WP_REST_Request {
	public array $params = array();
	public function __construct( public string $method, public string $route ) {}
	public function set_query_params( array $params ): void {
		$this->params = $params;
	}
	public function set_body_params( array $params ): void {
		$this->params = $params;
	}
}

function rest_do_request( WP_REST_Request $request ): object {
	global $route_test_items;
	$params = $request->params;
	if ( str_ends_with( $request->route, '/group' ) ) {
		$items = 'POST' === $request->method ? array(
			array(
				'id'   => 1,
				'name' => $params['name'],
			),
		) : array();
	} else {
		if ( 'POST' === $request->method ) {
			$route_test_items[ $params['url'] ] = $params + array(
				'id'    => count( $route_test_items ) + 1,
				'regex' => $params['match_data']['source']['flag_regex'],
			);
		}
		$items = isset( $params['filterBy']['url'] ) ? array_values( array_intersect_key( $route_test_items, array( $params['filterBy']['url'] => true ) ) ) : array_values( $route_test_items );
	}
	return new class( $items ) {
		public function __construct( private array $items ) {}
		public function is_error(): bool {
			return false;
		}
		public function get_data(): array {
			return array(
				'items' => $this->items,
				'total' => count( $this->items ),
			);
		}
	};
}

class WP {
	public string $matched_rule = '';
	public function parse_request(): void {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- The simulated request URI is supplied by the code under test.
		$this->matched_rule = '/shop' === rtrim( $_SERVER['REQUEST_URI'] ?? '', '/' ) ? 'shop/?$' : '';
	}
	public function query_posts(): void {}
	public function handle_404(): void {}
}
class WP_Query {
	public function is_singular(): bool {
		return false;
	}
	public function is_404(): bool {
		return '' === $GLOBALS['wp']->matched_rule;
	}
}

$check      = static function ( bool $ok, string $message ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $message ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Standalone assertion.
	}
};
$wp_rewrite = (object) array( 'feed_base' => 'streams' );
$cases      = array(
	'/feed/'           => 'source_route_reserved',
	'/wp-json/'        => 'source_route_reserved',
	'/streams/'        => 'source_route_reserved',
	'/product/widget/' => 'source_route_occupied',
	'/shop/'           => 'source_route_occupied',
	'/old-url/'        => null,
);
$manifest   = '';
foreach ( $cases as $path => $reason ) {
	$manifest .= "$path /destination/index.html 301\n";
}
$extracted        = Static_Site_Importer_Redirects_Manifest::extract(
	array(
		'files' => array(
			array(
				'path'    => 'website/destination/index.html',
				'content' => '<h1>Destination</h1>',
			),
			array(
				'path'    => 'website/_redirects',
				'content' => $manifest,
			),
		),
	)
);
$receipt          = array(
	'plan'      => array(
		'pages' => array(
			array(
				'source_path' => 'website/destination/index.html',
				'route'       => array( 'path' => '/native-1/' ),
			),
		),
	),
	'completed' => array( 'pages' => array( 'website/destination/index.html' => 1 ) ),
);
$route_test_items = array();
$report           = Static_Site_Importer_Redirection_Materializer::materialize(
	array(),
	array(
		'slug'                 => 'route-claims',
		'materialized_receipt' => $receipt,
		'source_route_aliases' => $extracted['aliases'],
	)
);
$check( 'completed' === ( $report['status'] ?? '' ), 'One rejected source must not prevent the remaining redirects: ' . ( $report['error'] ?? '' ) );
$rejections = array_column( $report['diagnostics'] ?? array(), 'reason_code', 'target_path' );
foreach ( $cases as $path => $reason ) {
	$path = rtrim( $path, '/' ); // Manifest paths are slash-normalized during extraction.
	$item = $route_test_items[ $path ] ?? null;
	$check( null === $reason ? 301 === ( $item['action_code'] ?? null ) && '/native-1/' === ( $item['action_data']['url'] ?? null ) : null === $item, 'Unexpected Redirection item for ' . $path );
	$check( ( $rejections[ $path ] ?? null ) === $reason, 'Unexpected redirect diagnostic for ' . $path );
}

$state = array(
	'ordered_pages' => array(),
	'source_ids'    => array(),
	'diagnostics'   => array(),
);
// Term archive bases are not reserved: core answers them only for an existing term.
foreach ( array( 'feed/index.html', 'wp-json/index.html', 'product/widget/index.html', '2024/01/hello.html', 'category/all-items/index.html', 'tag/notes/index.html' ) as $offset => $source ) {
	$state['ordered_pages'][]       = array( 'source_path' => $source );
	$state['source_ids'][ $source ] = $offset + 1;
}
$check( Static_Site_Importer_Site_Plan_Persistence::serve_post_source_routes( $state ), 'Post route persistence must complete.' );
$check(
	array(
		4 => '/2024/01/hello.html',
		5 => '/category/all-items',
		6 => '/tag/notes',
	) === get_option( 'static_site_importer_post_routes' ),
	'Only the unoccupied post routes are stored.'
);
$check( home_url( '/native-1/' ) === get_permalink( 1 ) && home_url( '/native-2/' ) === get_permalink( 2 ), 'Rejected posts keep their normal permalinks.' );
$check( array( 'source_route_reserved', 'source_route_reserved', 'source_route_occupied' ) === array_column( $state['diagnostics'], 'reason_code' ), 'Rejected post routes are reported.' );

$state['plan']['date_archives'] = array_map(
	static fn( string $path ): array => array(
		'archive' => array(
			'source_route' => $path,
			'query'        => array( 'year' => 2024 ),
		),
	),
	array( '/feed/', '/shop/', '/old-archive/' )
);
$check( Static_Site_Importer_Site_Plan_Persistence::serve_date_archive_routes( $state ), 'Date route persistence must complete.' );
$check( array( '/old-archive' => array( 'year' => 2024 ) ) === get_option( 'static_site_importer_date_archive_routes' ), 'Only the unoccupied date route is stored.' );
echo "Route claim smoke passed.\n";
