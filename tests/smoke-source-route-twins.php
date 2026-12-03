<?php
/** Served HTML twins share one page through the public import interface. */
require_once __DIR__ . '/fixtures/direct-import-harness.php';
require_once dirname( __DIR__ ) . '/includes/integrations/redirection/class-static-site-importer-redirection-materializer.php';
class WP {
	public string $matched_rule = '';
	public function parse_request() {}
	public function query_posts() {}
	public function handle_404() {}
}
class WP_Query {
	public function is_singular() { return false; }
	public function is_404() { return true; }
}
function get_permalink( $id ) { return 100 === $id ? 'https://native.test/' : 'https://native.test/' . ( $GLOBALS['ssi_test_page_slug'] ?? 'x' ) . '/'; }
function home_url( $path = '' ) { return 'https://native.test' . $path; }
function wp_parse_url( $url, $component ) { return parse_url( $url, $component ); }
function get_posts( $args ) {
	// Published page `video` (ID 101), as WordPress resolves slugs case-insensitively.
	return 'video' === ( $args['name'] ?? '' ) ? array( (object) array( 'ID' => 101, 'post_status' => 'publish' ) ) : array();
}
function get_page_uri( $post ) { return 101 === (int) $post->ID ? 'video' : ''; }
function sanitize_title_for_query( $value ) { return $value; }
function url_to_postid( $url ) { return 0; }
function redirect_canonical( $url, $redirect = true ) { return false; }
function redirect_guess_404_permalink() { return false; }
$assert = static function ( bool $ok, string $message ): void {
	if ( ! $ok ) { throw new RuntimeException( $message ); }
};
try {
	foreach ( array( false, true ) as $different ) {
		$files = array();
		foreach ( array( 'index.html', 'x.html', 'x/index.html' ) as $path ) {
			$content = file_get_contents( __DIR__ . '/fixtures/source-route-twins/' . $path );
			if ( $different && 'index.html' === $path ) {
				$content = str_replace( '</body>', '<a href="x.html">Catalog file</a><a href="x/">Catalog directory</a></body>', $content );
			}
			if ( $different && 'x/index.html' === $path ) {
				$content = str_replace( 'Catalog', 'Directory catalog', $content );
			}
			$files[] = array( 'path' => 'website/' . $path, 'content' => $content );
		}
		if ( $different ) {
			$files = array_reverse( $files );
		}
		$result = ssi_harness_drive( array( 'operation' => 'apply', 'slug' => 'route-twins', 'source' => array( 'type' => 'files', 'files' => $files ) ) );
		$assert( ! empty( $result['success'] ), 'Import must complete: ' . json_encode( $result ) );
		$import = end( $GLOBALS['ssi_harness_imports'] );
		$pages = $import['plan']['pages'];
		$assert( array( 'website/index.html', 'website/x/index.html' ) === array_column( $pages, 'source_path' ), 'Home and one directory-default page must survive.' );
		$assert( ! $different || 'Directory catalog' === $pages[1]['title'], 'Directory content must win even when different.' );
		$receipt = array( 'plan' => $import['plan'], 'completed' => array( 'pages' => array( 'website/index.html' => 100, 'website/x/index.html' => 101 ) ) );
		$routes = Static_Site_Importer_Redirection_Materializer::routes( $receipt, $import['args'] );
		$assert( array( '/x.html' => 'https://native.test/x/' ) === $routes, 'The flat source address must redirect without a competing /x rule.' );
	}
	// #3369: case-variant default documents name one route (/video/ and /Video/index.htm).
	$files = array();
	foreach ( array( 'index.html', 'video/index.html' ) as $path ) {
		$files[] = array( 'path' => 'website/' . $path, 'content' => file_get_contents( __DIR__ . '/fixtures/source-route-twins/' . $path ) );
	}
	// Built in memory so case-insensitive checkouts keep both documents.
	$files[] = array( 'path' => 'website/Video/index.htm', 'content' => str_replace( 'index.html', 'Index.html', $files[1]['content'] ) );
	$result = ssi_harness_drive( array( 'operation' => 'apply', 'slug' => 'route-case-twins', 'source' => array( 'type' => 'files', 'files' => $files ) ) );
	$assert( ! empty( $result['success'] ), 'Case-variant import must complete: ' . json_encode( $result ) );
	$import = end( $GLOBALS['ssi_harness_imports'] );
	$pages  = $import['plan']['pages'];
	$assert( array( 'website/index.html', 'website/video/index.html' ) === array_column( $pages, 'source_path' ), 'Case-variant default documents must materialize one page: ' . json_encode( array_column( $pages, 'source_path' ) ) );
	$GLOBALS['ssi_test_page_slug'] = 'video';
	$receipt = array( 'plan' => $import['plan'], 'completed' => array( 'pages' => array( 'website/index.html' => 100, 'website/video/index.html' => 101 ) ) );
	$routes  = Static_Site_Importer_Redirection_Materializer::routes( $receipt, $import['args'] );
	$assert( ! is_wp_error( $routes ), 'The case-variant alias must not hit redirect_route_occupied: ' . ( is_wp_error( $routes ) ? $routes->get_error_code() : '' ) );
	$assert( array( '/Video/index.htm' => 'https://native.test/video/' ) === $routes, 'The case-variant source address must redirect to the one page: ' . json_encode( $routes ) );
} finally {
	ssi_harness_cleanup();
}
echo "Source route twins public import passed.\n";
