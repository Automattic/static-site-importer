<?php
/**
 * Standalone smoke: source routes work through the generated companion alone.
 *
 * @package StaticSiteImporter
 */

// Reuse the companion scaffolder's standalone WordPress doubles.
define( 'SSI_COMPANION_DOUBLES_ONLY', true );
require __DIR__ . '/smoke-companion-plugin.php';

class WP_Post {
	public function __construct( public int $ID, public string $post_type = 'post' ) {}
}
function home_url( string $path = '' ): string {
	return 'https://example.org' . $path;
}
function user_trailingslashit( string $path, string $type = '' ): string {
	return rtrim( $path, '/' ) . '/';
}
function wp_parse_url( string $url, int $component = -1 ): mixed {
	return parse_url( $url, $component );
}
function get_post( int $id ): ?WP_Post {
	return $id > 0 ? new WP_Post( $id, in_array( $id, array( 105, 106, 998 ), true ) ? 'page' : 'post' ) : null;
}
function get_post_type( int $id ): string|false {
	return get_post( $id )?->post_type ?? false;
}
function get_page_uri( int $id ): string {
	return 106 === $id ? 'contact' : 'about';
}
function is_singular( string|array $type ): bool {
	return ! empty( $GLOBALS['route_queried_id'] ) && in_array( get_post_type( $GLOBALS['route_queried_id'] ), (array) $type, true );
}
function get_queried_object_id(): int {
	return $GLOBALS['route_queried_id'] ?? 0;
}
function route_filter( string $hook, mixed $value, mixed ...$args ): mixed {
	foreach ( $GLOBALS['ssi_companion_registered_filters'][ $hook ] ?? array() as $entry ) {
		$value = ( $entry[0] )( $value, ...array_slice( $args, 0, $entry[2] - 1 ) );
	}
	return $value;
}
function get_permalink( int $id ): string {
	$post = get_post( $id );
	return 'page' === $post->post_type
		? route_filter( 'page_link', home_url( '/page-' . $id . '/' ), $id )
		: route_filter( 'post_link', home_url( '/2024/10/23/post-' . $id . '/' ), $post );
}
$check = static function ( bool $ok, string $message ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
};
foreach ( array( 'rewrite_rules_array', 'post_link', 'page_link', 'redirect_canonical' ) as $hook ) {
	$check( empty( $GLOBALS['ssi_companion_registered_filters'][ $hook ] ), 'SSI must not register route hooks: ' . $hook );
}
$check( ! class_exists( 'Static_Site_Importer_Site_Plan_Persistence', false ), 'SSI persistence must not be loaded' );
$payload = array(
	'schema'             => Static_Site_Importer_Companion_Plugin::PAYLOAD_SCHEMA,
	'runtime_features'   => array(),
	'site_slug'          => 'post-routes',
	'site_name'          => 'Post routes',
	'blocks'             => array(),
	'post_source_routes' => true,
);
$check( Static_Site_Importer_Companion_Plugin::has_materializable_content( $payload ), 'Routes alone must require a companion' );
$package = Static_Site_Importer_Companion_Plugin::scaffold( $payload );
$check( ! is_wp_error( $package ), 'Route-only companion must scaffold' );
$dir = sys_get_temp_dir() . '/ssi-post-routes-' . getmypid();
try {
	foreach ( $package['files'] as $path => $content ) {
		wp_mkdir_p( dirname( $dir . '/' . $path ) );
		file_put_contents( $dir . '/' . $path, $content );
	}
	$GLOBALS['ssi_companion_registered_filters'] = array();
	require $dir . '/ssi-post-routes/ssi-post-routes.php';
	// Re-inclusion of the embedded class is safe, and registration is idempotent.
	include $dir . '/ssi-post-routes/includes/post-source-route-runtime.php';
	SSI_POST_ROUTES_Post_Source_Route_Runtime::register();
	foreach ( array( 'rewrite_rules_array', 'post_link', 'page_link', 'redirect_canonical' ) as $hook ) {
		$callbacks = $GLOBALS['ssi_companion_registered_filters'][ $hook ] ?? array();
		$check( 1 === count( $callbacks ) && SSI_POST_ROUTES_Post_Source_Route_Runtime::class === $callbacks[0][0][0], 'Generated companion must own ' . $hook );
	}
	$GLOBALS['ssi_companion_image_meta'][106]['_static_site_importer_provenance'] = '{"compiled_route":"p/contact"}';
	$check( '/p/contact' === apply_filters( 'blocks_engine_served_route', '/contact', 106 ), 'Imported page should report its compiled route' );
	$GLOBALS['ssi_companion_image_meta'][105]['_static_site_importer_source_route'] = 'p/about.html';
	$check( '/about' === apply_filters( 'blocks_engine_served_route', '/about', 105 ), 'A page with only a source filename should be unchanged' );
	$routes = array( 101 => '/communities/a', 102 => '/communities/a-duplicate', 103 => '/news/c.html', 104 => '/post/caf%C3%A9-notes', 105 => '/111/about', 106 => '/pages/contact.html' );
	$GLOBALS['ssi_companion_options']['static_site_importer_post_routes'] = $routes;
	$rules = route_filter( 'rewrite_rules_array', array( '^unrelated/?$' => 'index.php?p=999' ) );
	foreach ( $routes as $id => $route ) {
		$url = home_url( str_ends_with( $route, '.html' ) ? $route : $route . '/' );
		$check( $url === get_permalink( $id ), 'Permalink must use source route' );
		// Mirror WP::parse_request(): PATH_INFO arrives decoded, REQUEST_URI encoded (any hex case); both are tried raw and urldecode()d.
		$stored = ltrim( $route, '/' );
		$lower  = preg_replace_callback( '/%[0-9A-F]{2}/', static fn( array $m ): string => strtolower( $m[0] ), $stored );
		foreach ( array( $stored, $lower, rawurldecode( $stored ) ) as $request ) {
			$target = null;
			foreach ( $rules as $regex => $query ) {
				if ( preg_match( "#^$regex#", $request ) || preg_match( "#^$regex#", urldecode( $request ) ) ) {
					$target = $query;
					break;
				}
			}
			$query = 'page' === get_post_type( $id ) ? 'page_id=' : 'p=';
			$check( 'index.php?' . $query . $id === $target, 'Source route must resolve exactly by post ID: ' . $request );
		}
		$GLOBALS['route_queried_id'] = $id;
		$check( false === route_filter( 'redirect_canonical', $url . '/', $url . '?ref=source' ), 'Source route must not redirect' );
		$check( 'core-redirect' === route_filter( 'redirect_canonical', 'core-redirect', home_url( '/wrong/' ) ), 'Other canonical redirects must remain intact' );
	}
	$check( home_url( '/2024/10/23/post-999/' ) === get_permalink( 999 ), 'Unimported post permalink must not change' );
	$check( home_url( '/page-998/' ) === get_permalink( 998 ), 'Unimported page permalink must not change' );
	$check( 'page-url' === route_filter( 'page_link', 'page-url', 0 ), 'Missing page permalink must not change' );
	$GLOBALS['route_queried_id'] = 998;
	$check( 'core-redirect' === route_filter( 'redirect_canonical', 'core-redirect', get_permalink( 998 ) ), 'Unimported page canonical redirects must remain intact' );
	$check( isset( $rules['^unrelated/?$'] ), 'Unrelated rewrite rules must remain intact' );
	$GLOBALS['ssi_companion_options']['static_site_importer_post_routes'] = array();
	$check( home_url( '/2024/10/23/post-101/' ) === get_permalink( 101 ), 'Runtime must reread options after rollback' );
	$check( home_url( '/page-105/' ) === get_permalink( 105 ), 'Page runtime must reread options after rollback' );
	$check( array() === route_filter( 'rewrite_rules_array', array() ), 'Removed ownership must remove exact rules' );
	$theme = Static_Site_Importer_Companion_Plugin::scaffold( $payload, 'theme', 'route-theme' );
	$check( ! is_wp_error( $theme ) && str_contains( $theme['files']['ssi-post-routes/includes/post-source-route-runtime.php'], 'SSI_THEME_ROUTE_THEME_Post_Source_Route_Runtime' ), 'Theme runtime must have its own class prefix' );
	echo "Post source routes smoke passed.\n";
} finally {
	$remove = static function ( string $path ) use ( &$remove ): void {
		foreach ( glob( $path . '/*' ) ?: array() as $child ) {
			is_dir( $child ) ? $remove( $child ) : unlink( $child );
		}
		rmdir( $path );
	};
	if ( is_dir( $dir ) ) {
		$remove( $dir );
	}
}
