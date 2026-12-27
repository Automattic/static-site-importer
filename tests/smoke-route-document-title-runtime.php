<?php
/**
 * Standalone smoke: every imported route renders its captured source <title>.
 *
 * Post routes read their provenance; archive and search views read the title
 * persisted for their served path. Without one, core composes it.
 *
 * @package StaticSiteImporter
 */

// phpcs:disable WordPress.WP.GlobalVariablesOverride.Prohibited -- Standalone WordPress request doubles.

define( 'SSI_COMPANION_DOUBLES_ONLY', true );
require __DIR__ . '/smoke-companion-plugin.php';
require_once dirname( __DIR__ ) . '/vendor/autoload.php';
require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-site-identity.php';
require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-site-plan-persistence.php';

class WP_Post {
	public function __construct( public int $ID ) {}
}
function home_url( string $path = '' ): string {
	return 'https://example.org' . $path;
}
function wp_parse_url( string $url, int $component = -1 ): mixed {
	return parse_url( $url, $component );
}
function wp_strip_all_tags( string $text ): string {
	return trim( strip_tags( $text ) );
}
function sanitize_text_field( string $text ): string {
	return trim( strip_tags( $text ) );
}
function esc_html( string $text ): string {
	return htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' );
}
function get_term_link( int $term_id, string $taxonomy ): string {
	return home_url( '/category/news-' . $term_id . '/' );
}
function flush_rewrite_rules( bool $hard = true ): void {} // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Core signature.
function is_404(): bool {
	return $GLOBALS['title_is_404'] ?? false;
}
function is_archive(): bool {
	return 'archive' === ( $GLOBALS['title_view'] ?? '' );
}
function is_search(): bool {
	return 'search' === ( $GLOBALS['title_view'] ?? '' );
}
function get_queried_object(): ?object {
	return $GLOBALS['title_queried_object'] ?? null;
}

$check = static function ( bool $ok, string $message ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $message ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Standalone assertion.
	}
};

// The captured source titles: posts carry only the post title, archives only the brand.
$artifact = array(
	'entrypoint' => 'website/index.html',
	'files'      => array(
		array(
			'path'    => 'website/index.html',
			'content' => '<html><head><title>TrendKatha</title></head><body><h1>Home</h1></body></html>',
		),
		array(
			'path'    => 'website/2026/11/q-and-a.html',
			'content' => '<html><head><title>Q&amp;A: what&#39;s new</title></head><body><h1>Q&amp;A</h1></body></html>',
		),
		array(
			'path'    => 'website/search/label/news/index.html',
			'content' => '<html><head><title>TrendKatha</title></head><body><h1>News</h1></body></html>',
		),
		array(
			'path'    => 'website/2026/11/index.html',
			'content' => '<html><head><title>TrendKatha: November</title></head><body><h1>November</h1></body></html>',
		),
		array(
			'path'    => 'website/2026/12/index.html',
			'content' => '<html><head><title>TrendKatha: December</title></head><body><h1>December</h1></body></html>',
		),
		array(
			'path'    => 'website/search/news/index.html',
			'content' => '<html><head><title>News search | TrendKatha</title></head><body><h1>Search</h1></body></html>',
		),
	),
);
$evidence = Static_Site_Importer_Site_Identity::evidence_from_website_artifact( $artifact, null, '', 'TrendKatha' );
$check( "Q&A: what's new" === ( $evidence['route_titles']['website/2026/11/q-and-a.html'] ?? null ), 'Evidence must keep each route title verbatim.' );

// The compiler folds an accented archive path to a slug; the path the archive was captured from answers too.
$accented = array(
	'args'        => array(),
	'plan'        => array(
		'taxonomy_entities' => array(
			array(
				'taxonomy' => 'post_tag',
				'slug'     => 'cafe',
				'archive'  => array( 'source_path' => 'website/tags/caf%C3%A9/index.html' ),
			),
		),
	),
	'applied'     => array(
		'taxonomy_entities' => array(
			array(
				'term_id'       => 4,
				'taxonomy'      => 'post_tag',
				'slug'          => 'cafe',
				'archive_route' => '/tags/cafe',
			),
		),
	),
	'diagnostics' => array(),
);
$check( ( new ReflectionMethod( Static_Site_Importer_Site_Plan_Persistence::class, 'serve_term_archive_routes' ) )->invokeArgs( null, array( &$accented ) ), 'Term archive routes must persist.' );
$served = array_keys( get_option( 'static_site_importer_term_archive_routes' ) );
$check( array( '/tags/cafe', '/tags/caf%C3%A9' ) === $served, 'An accented term archive must answer its captured path: ' . wp_json_encode( array( $served, $accented['diagnostics'] ) ) );

// Native archives are served by templates, so their titles persist by served path.
$GLOBALS['ssi_companion_options']['static_site_importer_date_archive_routes'] = array( '/2026/11' => array( 'year' => 2026, 'monthnum' => 11 ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- Compact date query.
// Term archives keep answering their source route spellings.
$GLOBALS['ssi_companion_options']['static_site_importer_term_archive_routes'] = array(
	'/search/label/Local%20News' => array(
		'taxonomy' => 'category',
		'term_id'  => 3,
		'slug'     => 'news',
	),
);
$archive = static fn( string $source_path, string $route ): array => array(
	'archive' => array(
		'source_path'  => $source_path,
		'source_route' => $route,
	),
);
$state   = array(
	'args'        => array( 'native_site_identity_evidence' => $evidence ),
	'plan'        => array(
		'taxonomy_entities' => array( $archive( 'website/search/label/news/index.html', '/search/label/news' ) ),
		'author_entities'   => array(),
		'date_archives'     => array( $archive( 'website/2026/11/index.html', '/2026/11' ), $archive( 'website/2026/12/index.html', '/2026/12' ) ),
	),
	'applied'     => array(
		'taxonomy_entities' => array(
			array(
				'term_id'       => 3,
				'taxonomy'      => 'category',
				'archive_route' => '/search/label/news',
			),
		),
	),
	'diagnostics' => array(),
);
$check( Static_Site_Importer_Site_Plan_Persistence::serve_route_document_titles( $state ), 'Route title persistence must complete.' );
$titles = get_option( 'static_site_importer_route_document_titles' );
$check(
	'TrendKatha: November' === ( $titles['/2026/11'] ?? null ) && 'TrendKatha' === ( $titles['/category/news-3'] ?? null ) && 'TrendKatha' === ( $titles['/search/label/Local%20News'] ?? null ),
	'Native archive titles must persist by the path WordPress serves them at: ' . wp_json_encode( $titles )
);
$check( array_key_exists( 'static_site_importer_route_document_titles', $state['rollback']['options'] ?? array() ), 'The title option write must be journaled for rollback.' );

// The generated runtime renders the captured title through core's own filter.
$payload = array(
	'schema'             => Static_Site_Importer_Companion_Plugin::PAYLOAD_SCHEMA,
	'runtime_features'   => array(),
	'site_slug'          => 'route-titles',
	'site_name'          => 'Route titles',
	'blocks'             => array(),
	'post_source_routes' => true,
);
$package = Static_Site_Importer_Companion_Plugin::scaffold( $payload );
$check( ! is_wp_error( $package ), 'Route companion must scaffold.' );
$dir = sys_get_temp_dir() . '/ssi-route-titles-' . getmypid();
try {
	foreach ( $package['files'] as $path => $content ) {
		wp_mkdir_p( dirname( $dir . '/' . $path ) );
		file_put_contents( $dir . '/' . $path, $content );
	}
	$GLOBALS['ssi_companion_registered_filters'] = array();
	require $dir . '/ssi-route-titles/ssi-route-titles.php';
	// Mirror core's _wp_render_title_tag(): a non-empty pre_get_document_title wins.
	$render = static function (): string {
		$title = '';
		foreach ( $GLOBALS['ssi_companion_registered_filters']['pre_get_document_title'] ?? array() as $entry ) {
			$title = ( $entry[0] )( $title );
		}
		return '<title>' . ( '' !== $title ? $title : 'Core default &#8211; Blog' ) . '</title>';
	};
	$GLOBALS['ssi_companion_image_meta'][101] = array( '_static_site_importer_provenance' => wp_json_encode( array( 'document_title' => "Q&A: what's new" ) ) );
	$GLOBALS['title_queried_object']          = new WP_Post( 101 );
	$check( '<title>Q&amp;A: what&#039;s new</title>' === $render(), 'An imported post route must render exactly its captured source title: ' . $render() );
	$GLOBALS['title_queried_object'] = new WP_Post( 102 );
	$check( '<title>Core default &#8211; Blog</title>' === $render(), 'A post without a captured title keeps the core title.' );
	$GLOBALS['title_queried_object'] = null;
	$GLOBALS['title_view']           = 'archive';
	$GLOBALS['wp']                   = (object) array( 'request' => 'category/news-3' );
	$check( '<title>TrendKatha</title>' === $render(), 'A native term archive must render its captured source title.' );
	// Core parses the request decoded; the source route persists encoded.
	$GLOBALS['wp']->request = 'search/label/Local News';
	$check( '<title>TrendKatha</title>' === $render(), 'A term archive served at its encoded source route must render its captured source title.' );
	$GLOBALS['wp']->request = '2026/11';
	$check( '<title>TrendKatha: November</title>' === $render(), 'A native date archive must render its captured source title.' );
	// WordPress already serves this month, so SSI did not claim its rewrite.
	$GLOBALS['wp']->request = '2026/12';
	$check( '<title>TrendKatha: December</title>' === $render(), 'A captured date archive without a registered source rewrite must render its source title: ' . $render() );
	$GLOBALS['title_view']  = 'search';
	$GLOBALS['wp']->request = 'search/news';
	$check( '<title>News search | TrendKatha</title>' === $render(), 'A captured search path must render its source title.' );
	$GLOBALS['wp']->request = '';
	$check( '<title>Core default &#8211; Blog</title>' === $render(), 'A query-string search at the home path does not inherit the home title.' );
	$GLOBALS['title_view']  = 'archive';
	$GLOBALS['wp']->request = '2026/11/page/2';
	$check( '<title>Core default &#8211; Blog</title>' === $render(), 'An uncaptured route keeps the core title.' );
	$GLOBALS['wp']->request = '2026/11';
	$GLOBALS['title_is_404'] = true;
	$check( '<title>Core default &#8211; Blog</title>' === $render(), 'A 404 keeps the core title.' );
	echo "Route document title runtime smoke passed.\n";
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
