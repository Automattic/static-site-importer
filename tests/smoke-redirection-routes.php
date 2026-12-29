<?php
/** Pure route binding contract; the real provider is exercised in acceptance. */
define( 'ABSPATH', '/' );
class WP_Error {
	public function __construct( public string $code, public string $message, public mixed $data = null ) {}
}
function get_option( $key, $default = false ) { return $default; }
function url_to_postid( $url ) { return 0; }
function redirect_canonical( $url, $redirect = true ) { return false; }
function redirect_guess_404_permalink() { return false; }
function is_wp_error( $value ) { return $value instanceof WP_Error; }
// This pure inventory test deliberately resolves nothing; real query behavior
// and restoration are covered by the disposable WordPress acceptance suite.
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
function get_post_status( $id ) { return 'publish'; }
function get_post_type( $id ) { return 'page'; }
function get_post_meta( $id, $key, $single ) { return 99 === $id ? '' : '{"source_path":"website/about/index.html"}'; }
function get_term_link( $id, $taxonomy ) { return $GLOBALS['archive_links'][ $id ]; }
function get_author_posts_url( $id ) { return $GLOBALS['archive_links'][ $id ]; }
function get_permalink( $id ) { return $GLOBALS['permalinks'][ $id ] ?? 'https://native.test/' . ( 1 === $id ? '' : 'native-' . $id . '/' ); }
function home_url( $path = '' ) { return ( $GLOBALS['home'] ?? 'https://native.test' ) . $path; }
function wp_parse_url( $url, $component ) { return parse_url( $url, $component ); }
// Core-like slug sanitizing: lowercase, encode UTF-8, drop other punctuation.
function sanitize_title_for_query( $value ) {
	$value = preg_replace_callback( '/[\x80-\xff]+/', static fn( $m ) => strtolower( rawurlencode( $m[0] ) ), mb_strtolower( $value ) );
	return trim( preg_replace( '/[\s-]+/', '-', preg_replace( '/[^%a-z0-9 _-]/', '', $value ) ), '-' );
}
function get_posts( $args ) { return $GLOBALS['route_owners'] ?? array(); }
function get_page_uri( $post ) { return $post->path; }
class Static_Site_Importer_Plugin_Materializer {
	public static function ensure_wp_org_plugin( ...$args ): array {
		return $GLOBALS['dependency_report'];
	}
}
require dirname( __DIR__ ) . '/includes/class-static-site-importer-dependency-manager.php';
require dirname( __DIR__ ) . '/includes/class-static-site-importer-source-route.php';
require dirname( __DIR__ ) . '/includes/class-static-site-importer-redirects-manifest.php';
require dirname( __DIR__ ) . '/includes/integrations/redirection/class-static-site-importer-redirection-materializer.php';
$assert = static function ( bool $ok, string $message ): void {
	if ( ! $ok ) { throw new RuntimeException( $message ); }
};
$pages = array(
	array( 'source_path' => 'website/index.html', 'route' => array( 'path' => '/' ) ),
	array( 'source_path' => 'website/about.html', 'route' => array( 'path' => '/about' ) ),
	array( 'source_path' => 'website/notes/deep/index.html', 'route' => array( 'path' => '/author/topic/page/1' ) ),
);
$receipt = array( 'plan' => array( 'pages' => $pages ), 'completed' => array( 'pages' => array( 'website/index.html' => 1, 'website/about.html' => 2, 'website/notes/deep/index.html' => 3 ) ) );
$assert( Static_Site_Importer_Redirection_Materializer::has_intent( $receipt['plan'], array() ), 'Differing source routes require Redirection.' );
$assert( ! Static_Site_Importer_Redirection_Materializer::has_intent( array( 'pages' => array() ), array() ), 'Empty imports have no route intent.' );
$routes = Static_Site_Importer_Redirection_Materializer::routes( $receipt, array() );
$assert( is_array( $routes ) && array_keys( $routes ) === array( '/about', '/about.html', '/notes/deep' ), 'Served file, directory and declared routes bind without capture index aliases.' );
$assert( ! isset( $routes['/author/topic/page/1'] ), 'Redirects do not override the reserved author base.' );
$document = 'website/index.html';
$home = 'https://example.test/';
$capture = array(
	'schema' => 'blocks-engine-capture/capture-receipt/v1',
	'source' => array( 'url' => $home ),
	'routes' => array( array( 'url' => $home, 'path' => $document ) ),
	'duplicateRoutes' => array( array( 'url' => $home . 'index.html', 'canonicalUrl' => $home, 'path' => $document ) ),
);
$input = array( 'files' => array(
	array( 'path' => $document, 'content' => '<h1>Home</h1>' ),
	array( 'path' => 'capture-receipt.json', 'content' => json_encode( $capture ) ),
) );
$manifest = Static_Site_Importer_Redirects_Manifest::extract( $input );
$bound = Static_Site_Importer_Redirection_Materializer::routes( $receipt, array( 'source_route_aliases' => $manifest['aliases'] ) );
$assert( 'https://native.test/' === ( $bound['/index.html'] ?? null ), 'A captured alternate document URL reaches its committed directory permalink.' );
$receipt['completed']['pages']['website/about.html'] = 0;
$routes = Static_Site_Importer_Redirection_Materializer::routes( $receipt, array() );
$assert( ! isset( $routes['/about.html'] ), 'Uncommitted documents cannot claim routes.' );
$receipt['completed']['pages']['website/about.html'] = 2;
$GLOBALS['route_owners'] = array( (object) array( 'ID' => 99, 'post_status' => 'publish', 'path' => 'about' ) );
$diagnostics = array();
$routes = Static_Site_Importer_Redirection_Materializer::routes( $receipt, array(), $diagnostics );
$assert( is_array( $routes ) && ! isset( $routes['/about'] ) && 'source_route_occupied' === ( $diagnostics['/about']['reason_code'] ?? null ), 'Published content cannot be shadowed.' );
// A route that only sanitizes to an unrelated page's URI is not owned by it (#3097).
$tilde_pages   = array(
	array( 'source_path' => 'website/about/index.html', 'route' => array( 'path' => '/about/' ) ),
	array( 'source_path' => 'website/~about/index.html', 'route' => array( 'path' => '/~about/' ) ),
);
$GLOBALS['permalinks'] = array( 2 => 'https://native.test/about/', 3 => 'https://native.test/about-2/' );
$GLOBALS['route_owners'] = array( (object) array( 'ID' => 2, 'post_status' => 'publish', 'path' => 'about' ) );
$tilde_routes  = Static_Site_Importer_Redirection_Materializer::routes( array( 'plan' => array( 'pages' => $tilde_pages ), 'completed' => array( 'pages' => array( 'website/about/index.html' => 2, 'website/~about/index.html' => 3 ) ) ), array() );
$assert( array( '/~about' => 'https://native.test/about-2/', '/~about/' => 'https://native.test/about-2/' ) === $tilde_routes, 'A tilde route redirects to its own page instead of colliding with the page it sanitizes to.' );
$GLOBALS['route_owners'] = array( (object) array( 'ID' => 4, 'post_status' => 'publish', 'path' => 'caf%c3%a9' ) );
$assert( 4 === ( Static_Site_Importer_Route_Occupant::published_route_owner( '/Caf%C3%A9/' )->ID ?? 0 ), 'Non-ASCII routes still match their encoded page URI.' );
$assert( null === Static_Site_Importer_Route_Occupant::published_route_owner( '/caf é' ), 'Paths changed beyond case and encoding are not owned.' );
$GLOBALS['permalinks'] = array();
$GLOBALS['route_owners'] = array();
$receipt['plan']['pages'][2]['route']['path'] = '/about';
$error = Static_Site_Importer_Redirection_Materializer::routes( $receipt, array() );
$assert( $error instanceof WP_Error && 'static_site_importer_redirect_ambiguous' === $error->code, 'Ambiguous source claims fail loudly.' );
$assert( '' === Static_Site_Importer_Source_Route::public_source_route( '../escape.html' ) && 'notes/index.html' === Static_Site_Importer_Source_Route::public_source_route( 'website/notes/index.html' ), 'Metadata helper preserves public identity without root escapes.' );
// Wix/Squarespace captures contain index documents even though the site serves clean URLs.
$clean_pages = array(
	array( 'source_path' => 'website/index.html', 'route' => array( 'path' => '/' ) ),
	array( 'source_path' => 'website/about/index.html', 'route' => array( 'path' => '/about/' ) ),
	array( 'source_path' => 'website/notes/deep/index.html', 'route' => array( 'path' => '/notes/deep/' ) ),
);
$GLOBALS['permalinks'] = array( 1 => 'https://native.test/', 2 => 'https://native.test/about/', 3 => 'https://native.test/notes/deep/' );
$clean_receipt = array( 'plan' => array( 'pages' => $clean_pages ), 'completed' => array( 'pages' => array_combine( array_column( $clean_pages, 'source_path' ), array( 1, 2, 3 ) ) ) );
$assert( ! Static_Site_Importer_Redirection_Materializer::has_intent( $clean_receipt['plan'], array() ), 'Clean directory routes need no Redirection dependency.' );
$assert( array() === Static_Site_Importer_Redirection_Materializer::routes( $clean_receipt, array() ), 'Clean directory routes produce no rules.' );
$flat_pages = array(
	array( 'source_path' => 'website/about.html', 'route' => array( 'path' => '/about/' ) ),
	array( 'source_path' => 'website/notes/post.html', 'route' => array( 'path' => '/notes/post/' ) ),
);
$GLOBALS['permalinks'][3] = 'https://native.test/notes/post/';
$flat_receipt = array( 'plan' => array( 'pages' => $flat_pages ), 'completed' => array( 'pages' => array( 'website/about.html' => 2, 'website/notes/post.html' => 3 ) ) );
$assert( Static_Site_Importer_Redirection_Materializer::has_intent( $flat_receipt['plan'], array() ), 'Flat HTML addresses require Redirection.' );
$assert( array( '/about.html' => 'https://native.test/about/', '/notes/post.html' => 'https://native.test/notes/post/' ) === Static_Site_Importer_Redirection_Materializer::routes( $flat_receipt, array() ), 'Flat documents produce exactly their served HTML rules.' );
$clean_receipt['plan']['pages'][2]['route']['path'] = '/native-3/';
$GLOBALS['permalinks'][3] = 'https://native.test/native-3/';
$assert( Static_Site_Importer_Redirection_Materializer::has_intent( $clean_receipt['plan'], array() ), 'A differing nested directory route requires Redirection.' );
$assert( array( '/notes/deep' => 'https://native.test/native-3/' ) === Static_Site_Importer_Redirection_Materializer::routes( $clean_receipt, array() ), 'Nested documents redirect only their directory route, not their capture path.' );
$clean_receipt['plan']['pages'][2]['route']['path'] = '/notes/deep/';
$clean_receipt['plan']['pages'][2]['whole_page_candidates'] = array( array( 'provider' => 'test' ) );
$assert( Static_Site_Importer_Redirection_Materializer::has_intent( $clean_receipt['plan'], array() ), 'Whole-page candidates retain provider route intent.' );
$assert( Static_Site_Importer_Redirection_Materializer::has_intent( array( 'pages' => $clean_pages ), array( 'source_route_aliases' => array( '/old' => 'website/about/index.html' ) ) ), 'Explicit aliases retain route intent.' );
// A whole blog projects one rule per served document, beyond any fixed count.
$saved_permalinks      = $GLOBALS['permalinks'];
$GLOBALS['permalinks'] = array();
$many_pages            = array();
for ( $i = 1; $i <= 2100; ++$i ) {
	$many_pages[]               = array( 'source_path' => "website/2019/08/post-$i.html", 'route' => array( 'path' => "/2019/08/post-$i/" ) );
	$GLOBALS['permalinks'][ $i ] = "https://native.test/2019/08/post-$i/";
}
$many_routes = Static_Site_Importer_Redirection_Materializer::routes( array( 'plan' => array( 'pages' => $many_pages ), 'completed' => array( 'pages' => array_combine( array_column( $many_pages, 'source_path' ), range( 1, 2100 ) ) ) ), array() );
$assert( is_array( $many_routes ) && 2100 === count( $many_routes ) && 'https://native.test/2019/08/post-7/' === $many_routes['/2019/08/post-7.html'], 'A 2,100-page site redirects every served document.' );
$GLOBALS['permalinks'] = $saved_permalinks;
// Redirection stores sources after rawurldecode; encoded routes are
// canonicalized once, where the rules are built, so one decoded rule owns the
// encoded request (#2384).
$GLOBALS['permalinks'][2] = 'https://native.test/ikaihmisen-ravitsemus/';
$encoded_flat = array(
	array( 'source_path' => 'website/blogi/categories/ik%C3%A4ihmisen-ravitsemus.html', 'route' => array( 'path' => '/blogi/categories/ik%C3%A4ihmisen-ravitsemus.html' ) ),
);
$encoded_receipt = array( 'plan' => array( 'pages' => $encoded_flat ), 'completed' => array( 'pages' => array( 'website/blogi/categories/ik%C3%A4ihmisen-ravitsemus.html' => 2 ) ) );
$assert( array( '/blogi/categories/ikäihmisen-ravitsemus.html' => 'https://native.test/ikaihmisen-ravitsemus/' ) === Static_Site_Importer_Redirection_Materializer::routes( $encoded_receipt, array() ), 'Encoded declared and served routes collapse into one decoded rule.' );
$alias_receipt = array( 'plan' => array( 'pages' => array( $pages[0] ) ), 'completed' => array( 'pages' => array( 'website/index.html' => 1 ) ) );
$encoded_alias_routes = Static_Site_Importer_Redirection_Materializer::routes( $alias_receipt, array( 'source_route_aliases' => array( array( 'from' => 'blogi/categories/ik%C3%A4ihmisen-ravitsemus', 'to' => 'index.html' ) ) ) );
$assert( array( '/blogi/categories/ikäihmisen-ravitsemus' => 'https://native.test/' ) === $encoded_alias_routes, 'A percent-encoded alias binds in the provider canonical decoded form.' );
// A home URL with a path (a subdirectory or scoped build host): routes the
// destination already serves get no rule, and the rest match the full request (#2485).
$GLOBALS['home']       = 'https://native.test/scope:build';
$GLOBALS['permalinks'] = array( 1 => 'https://native.test/scope:build/', 2 => 'https://native.test/scope:build/about/' );
$scoped_pages          = array(
	array( 'source_path' => 'website/index.html', 'route' => array( 'path' => '/' ) ),
	array( 'source_path' => 'website/about.html', 'route' => array( 'path' => '/about/' ) ),
);
$scoped_receipt        = array( 'plan' => array( 'pages' => $scoped_pages ), 'completed' => array( 'pages' => array( 'website/index.html' => 1, 'website/about.html' => 2 ) ) );
$assert( array( '/scope:build/about.html' => 'https://native.test/scope:build/about/' ) === Static_Site_Importer_Redirection_Materializer::routes( $scoped_receipt, array() ), 'A path-scoped home redirects only its served HTML address, never a route to itself.' );
// Archive destinations come from completed native entities, never guessed paths.
unset( $GLOBALS['home'] );
foreach ( array(
	array( 'taxonomy_entities', '/topics/news', '/category/news/', true ),
	array( 'taxonomy_entities', '/category/news/', '/category/news/', false ),
	array( 'author_entities', '/old-authors/news', '/writers/news/', true ),
	array( 'author_entities', '/author/news/', '/author/news/', false ),
) as [ $collection, $source, $native, $redirect ] ) {
	$entity = array( 'slug' => 'news', 'archive' => array( 'source_route' => $source ) );
	$applied = 'taxonomy_entities' === $collection
		? array( 'term_id' => 42, 'taxonomy' => 'category', 'archive_route' => $source )
		: array( 'user_id' => 42, 'slug' => 'news' );
	$GLOBALS['archive_links'][42] = 'https://native.test' . $native;
	$archive_receipt = array( 'plan' => array( $collection => array( $entity ) ), 'completed' => array( $collection => array( $applied ) ) );
	$expected = $redirect ? array( $source => 'https://native.test' . $native, '^' . preg_quote( rtrim( $source, '/' ), '~' ) . '/page/([1-9][0-9]*)/?$' => 'https://native.test' . rtrim( $native, '/' ) . '/page/$1/' ) : array();
	ksort( $expected, SORT_STRING );
	if ( $redirect ) {
		$pattern = array_key_last( $expected );
		$assert( 'https://native.test' . rtrim( $native, '/' ) . '/page/27/' === preg_replace( '~' . $pattern . '~', $expected[ $pattern ], rtrim( $source, '/' ) . '/page/27/' ), 'Paged source archives preserve the page number through Redirection.' );
	}
	$assert( $expected === Static_Site_Importer_Redirection_Materializer::routes( $archive_receipt, array() ), 'Archive routes redirect exactly when their native destinations differ.' );
	$assert( Static_Site_Importer_Redirection_Materializer::has_intent( $archive_receipt['plan'], array() ), 'Planned archives retain route intent until commitment.' );
	$assert( $redirect === Static_Site_Importer_Redirection_Materializer::has_intent( $archive_receipt['plan'], array( 'materialized_receipt' => $archive_receipt ) ), 'Committed archive intent reflects native redirects.' );
	if ( $redirect ) {
		foreach ( array( '0', '-2', '2/extra' ) as $invalid_page ) {
			$assert( 0 === preg_match( '~' . $pattern . '~', rtrim( $source, '/' ) . '/page/' . $invalid_page . '/' ), 'Archive pagination rejects non-positive or extra-segment requests.' );
		}
	}
	$archive_receipt['completed'] = array();
	$assert( array() === Static_Site_Importer_Redirection_Materializer::routes( $archive_receipt, array() ), 'Uncommitted archives cannot claim routes.' );
}
// A capture can store a document under another letter case than its links use.
// Its rule answers both spellings, unless that would shadow another address or loop.
$assert(
	array( '/Guide/index-2.html' => true, '/Notes' => false, '/a.html' => false, '/A.html' => false, '/Team/' => false, '/team' => false, '^/topics/News/page/([1-9][0-9]*)/?$' => false )
	=== Static_Site_Importer_Redirection_Materializer::case_insensitive_sources(
		array(
			'/Guide/index-2.html' => 'https://native.test/guide/index-2/',
			'/Notes'              => 'https://native.test/notes/',
			'/a.html'             => 'https://native.test/first/',
			'/A.html'             => 'https://native.test/second/',
			'/Team/'              => 'https://native.test/people/',
			'/team'               => 'https://native.test/crew/',
			'^/topics/News/page/([1-9][0-9]*)/?$' => 'https://native.test/category/news/page/$1/',
		)
	),
	'Only a source no other address shares apart from case ignores case.'
);
// An on-demand activation must expose its real report before native writes.
$GLOBALS['dependency_report'] = array(
	'slug' => 'redirection',
	'status' => 'activated_pending_fresh_runtime',
	'installed' => true,
	'active' => true,
	'error' => array( 'code' => 'rest_no_route', 'message' => 'Routes require a fresh boot.' ),
);
$pending = Static_Site_Importer_Redirection_Materializer::materialize( array(), array( 'slug' => 'deferred', 'materialized_receipt' => $scoped_receipt, 'materialize_dependencies' => true ) );
$assert( $pending instanceof WP_Error && 'static_site_importer_required_runtime_dependency_missing' === $pending->code, 'Deferred activation returns generic readiness, never redirection_unavailable.' );
$assert( 'pending_fresh_runtime' === ( $pending->data['readiness_stage'] ?? '' ), 'Deferred readiness stage survives materialization.' );
$assert( $GLOBALS['dependency_report'] === ( $pending->data['dependency_reports']['redirection_routes']['redirection'] ?? null ), 'Materializer preserves the complete dependency report.' );
$GLOBALS['dependency_report']['status'] = 'failed';
$failed = Static_Site_Importer_Redirection_Materializer::materialize( array(), array( 'slug' => 'deferred', 'materialized_receipt' => $scoped_receipt, 'materialize_dependencies' => true ) );
$assert( $failed instanceof WP_Error && $GLOBALS['dependency_report'] === ( $failed->data['dependency'] ?? null ), 'Terminal readiness failure also preserves the real report.' );
// Twin selection retains entrypoint priority and existing manifest aliases.
$twin_files = array(
	array( 'path' => 'website/index.html', 'content' => '<h1>Home</h1>' ),
	array( 'path' => 'website/x.html', 'content' => '<h1>Flat</h1>' ),
	array( 'path' => 'website/x/index.html', 'content' => '<h1>Directory</h1>' ),
	array( 'path' => 'website/_redirects', 'content' => '/old /x.html 301' ),
);
$extracted = Static_Site_Importer_Redirects_Manifest::extract( array( 'entry_path' => 'website/index.html', 'files' => $twin_files ) );
$aliases = Static_Site_Importer_Redirects_Manifest::aliases_for_source_paths( $extracted['aliases'], array_column( $extracted['artifact']['files'], 'path' ) );
$assert( array( 'old', 'x.html' ) === $aliases['website/x/index.html'], 'Manifest targets follow the collapsed source to the directory document.' );
$extracted = Static_Site_Importer_Redirects_Manifest::extract( array( 'entry_path' => 'website/x.html', 'files' => array_slice( $twin_files, 0, 3 ) ) );
$assert( array( 'website/index.html', 'website/x.html' ) === array_column( $extracted['artifact']['files'], 'path' ), 'An explicit entrypoint remains authoritative over the directory default.' );
$twin_files[1]['metadata']['route_path'] = '/different';
$extracted = Static_Site_Importer_Redirects_Manifest::extract( array( 'files' => array_slice( $twin_files, 0, 3 ) ) );
$assert( 3 === count( $extracted['artifact']['files'] ) && array() === $extracted['aliases'], 'Explicit producer routes are not collapsed as inferred twins.' );
// Rules store own-site targets without their origin, so they survive a domain
// change; other hosts stay absolute and older absolute rules still resolve.
$GLOBALS['home'] = 'https://native.test';
$stored          = array( Static_Site_Importer_Redirection_Materializer::class, 'stored_target' );
$resolved        = array( Static_Site_Importer_Redirection_Materializer::class, 'resolved_target' );
$assert( '/about/' === $stored( 'https://native.test/about/' ) && '/' === $stored( 'https://native.test/' ), 'Own-site targets are stored root-relative.' );
$assert( '/about/' === $stored( 'http://NATIVE.test/about/' ), 'Scheme and host case do not make a target foreign.' );
$assert( '/?cat=3&paged=$1' === $stored( 'https://native.test/?cat=3&paged=$1' ) && '/tag/a/page/$1/' === $stored( 'https://native.test/tag/a/page/$1/' ), 'Queries and pagination captures survive.' );
foreach ( array( 'https://other.test/about/', 'https://native.test:8080/about/', 'https://native.test', 'https://native.test//other.test/', 'mailto:a@native.test', '/about/' ) as $unchanged ) {
	$assert( $unchanged === $stored( $unchanged ), 'Stays as it is: ' . $unchanged );
}
$assert( 'https://native.test/about/' === $resolved( '/about/' ) && 'https://native.test/about/' === $resolved( 'https://native.test/about/' ) && '//other.test/' === $resolved( '//other.test/' ), 'Relative and older absolute targets resolve to the same URL.' );
$GLOBALS['home'] = 'https://live.test';
$assert( 'https://live.test/about/' === $resolved( '/about/' ), 'A stored target follows the site to its new domain.' );
$GLOBALS['home'] = 'http://localhost:8881/blog';
$assert( '/blog/about/' === $stored( 'http://localhost:8881/blog/about/' ) && 'http://localhost:8881/blog/about/' === $resolved( '/blog/about/' ), 'A subdirectory path and port round trip.' );
$GLOBALS['home'] = null;
echo "Redirection source route contract passed.\n";
