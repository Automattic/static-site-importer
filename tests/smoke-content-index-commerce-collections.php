<?php
/**
 * A commerce source's collection routes reach the store's own listings.
 *
 * A capture producer that declares a product catalog in its content index
 * also lists the store's collection and filter listings as generated term
 * archives (`collection:cookies` at `/collections/cookies`, rendered as a
 * placeholder `/terms/<hash>.html` page). Those are store listings, not
 * editorial labels: each binds to the product category or product tag the
 * catalog seeds, and a listing the catalog names nothing for reaches the shop.
 * No placeholder page or `post_tag` is declared, so no redirect can target a
 * `/terms/*.html` capture path, and the commerce scorecard's url_continuity
 * measures the collection routes.
 *
 * Run: php tests/smoke-content-index-commerce-collections.php
 *
 * @package StaticSiteImporter
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals, Generic.Files.OneObjectStructurePerFile, Universal.Files.SeparateFunctionsFromOO, WordPress.WP.AlternativeFunctions -- Standalone WordPress stand-ins.

define( 'ABSPATH', '/' );
class WP_Error {
	public function __construct( public string $code = '', public string $message = '', public mixed $data = null ) {}
	public function get_error_code() {
		return $this->code;
	}
	public function get_error_message() {
		return $this->message;
	}
}
$GLOBALS['filters'] = array();
function add_filter( $hook, $callback, $priority = 10 ) {
	$GLOBALS['filters'][ $hook ][] = $callback;
	return true;
}
function remove_filter( $hook, $callback, $priority = 10 ) {
	$GLOBALS['filters'][ $hook ] = array_values( array_filter( $GLOBALS['filters'][ $hook ] ?? array(), static fn( $registered ) => $registered !== $callback ) );
	return true;
}
function apply_filters( $hook, $value ) {
	foreach ( $GLOBALS['filters'][ $hook ] ?? array() as $callback ) {
		$value = call_user_func( $callback, $value );
	}
	return $value;
}
function get_option( $key, $default = false ) {
	return $default;
}
function is_wp_error( $value ) {
	return $value instanceof WP_Error;
}
function home_url( $path = '' ) {
	return 'http://shop.test' . $path;
}
function wp_parse_url( $url, $component = -1 ) {
	return parse_url( $url, $component ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Stand-in for the WordPress wrapper.
}
function wp_make_link_relative( $link ) {
	return (string) preg_replace( '~^https?://[^/]+~', '', (string) $link );
}
function wp_json_encode( $value, $flags = 0 ) {
	return json_encode( $value, $flags );
}
function sanitize_title_for_query( $value ) {
	return strtolower( (string) $value );
}
function get_posts( $args ) {
	return array();
}
function get_permalink( $id ) {
	return 9 === $id ? 'http://shop.test/shop/' : false;
}
function url_to_postid( $url ) {
	return 0;
}
function redirect_canonical( $url, $redirect = true ) {
	return false;
}
function redirect_guess_404_permalink() {
	return false;
}
function wc_get_page_id( $page ) {
	return 'shop' === $page ? 9 : 0;
}
function taxonomy_exists( $taxonomy ) {
	return in_array( $taxonomy, array( 'product_cat', 'product_tag' ), true );
}
// The terms the catalog's products seeded, by taxonomy and name.
$GLOBALS['seeded_terms'] = array(
	'product_cat' => array(
		'Cookies'     => array( 11, 'cookies' ),
		'Full LineUp' => array( 12, 'full-lineup' ),
		'Bakery'      => array( 13, 'bakery' ),
		'Grahams'     => array( 14, 'bakery/grahams' ),
	),
	'product_tag' => array(
		'Flavor_Lemon' => array( 21, 'flavor_lemon' ),
		'no_purchase'  => array( 22, 'no_purchase' ),
	),
);
function term_exists( $name, $taxonomy = '', $parent = null ) {
	$term = $GLOBALS['seeded_terms'][ $taxonomy ][ $name ] ?? null;
	return null === $term ? null : array(
		'term_id'          => $term[0],
		'term_taxonomy_id' => $term[0],
	);
}
function get_term_link( $term_id, $taxonomy ) {
	foreach ( $GLOBALS['seeded_terms'][ $taxonomy ] ?? array() as $term ) {
		if ( (int) $term_id === $term[0] ) {
			return 'http://shop.test/' . ( 'product_cat' === $taxonomy ? 'product-category' : 'product-tag' ) . '/' . $term[1] . '/';
		}
	}
	return new WP_Error( 'invalid_term' );
}
class WP {
	public string $matched_rule = '';
	public function parse_request() {}
	public function query_posts() {}
	public function handle_404() {}
}
class WP_Query {
	public function is_singular() {
		return false;
	}
	public function is_404() {
		return true;
	}
}

require dirname( __DIR__ ) . '/includes/class-static-site-importer-dependency-manager.php';
require dirname( __DIR__ ) . '/includes/class-static-site-importer-content-index.php';
require dirname( __DIR__ ) . '/includes/integrations/redirection/class-static-site-importer-redirection-materializer.php';
require dirname( __DIR__ ) . '/includes/integrations/woocommerce/class-static-site-importer-woo-product-seeder.php';
require dirname( __DIR__ ) . '/includes/integrations/woocommerce/class-static-site-importer-woo-routes.php';
require dirname( __DIR__ ) . '/includes/integrations/woocommerce/class-static-site-importer-commerce-scorecard.php';
add_filter(
	'static_site_importer_provider_operations',
	static fn( array $operations ): array => $operations + array( 'provider_listing_routes' => array( Static_Site_Importer_Woo_Routes::class, 'listing_routes' ) )
);

$assert = static function ( bool $ok, string $message ): void {
	if ( ! $ok ) {
		fwrite( STDERR, "FAIL: $message\n" );
		exit( 1 );
	}
};

$placeholder = static fn( string $name ): string => '<!DOCTYPE html><html><head><meta charset="utf-8"><title>' . $name . '</title></head><body><main><h1>' . $name . '</h1><ul></ul></main></body></html>';
$generated   = array(
	// A collection whose handle is a seeded category's slug.
	'collection:cookies'     => array( 'https://store.example/collections/cookies', '/terms/aaa.html' ),
	// A collection whose handle spells a mixed-case category name.
	'collection:full-lineup' => array( 'https://store.example/collections/full-lineup', '/terms/bbb.html' ),
	// A collection whose handle names a nested category binds through its trail.
	'collection:grahams'     => array( 'https://store.example/collections/grahams', '/terms/fff.html' ),
	// A filter listing named after a seeded product tag.
	'Flavor_Lemon'           => array( 'https://store.example/collections/all/Flavor_Lemon', '/terms/ccc.html' ),
	// A collection the catalog names no category or tag for.
	'collection:all'         => array( 'https://store.example/collections/all', '/terms/ddd.html' ),
	// An editorial label a post declares stays a post term.
	'Travel'                 => array( 'https://store.example/blogs/news/tagged/travel', '/terms/eee.html' ),
);
$files       = array(
	array(
		'path'    => 'website/index.html',
		'content' => '<main><h1>Store</h1></main>',
	),
	array(
		'path'    => 'website/blogs/news/trip.html',
		'content' => '<main><h1>Trip</h1></main>',
	),
);
$terms       = array();
$redirects   = array();
foreach ( $generated as $name => list( $source, $path ) ) {
	$files[]     = array(
		'path'    => 'website' . $path,
		'content' => $placeholder( $name ),
	);
	$terms[]     = array(
		'name'      => $name,
		'kind'      => 'term-archive',
		'sourceUrl' => $source,
		'path'      => $path,
		'generated' => true,
	);
	$redirects[] = array(
		'from' => $source,
		'to'   => $path,
	);
}
// Captured (not generated) archives: a filter the catalog seeds a tag for
// binds to it, and one the catalog names nothing for keeps its capture.
foreach ( array(
	'no_purchase' => array( 'https://store.example/collections/all/no_purchase', '/collections/all/no_purchase/index.html' ),
	'Press'       => array( 'https://store.example/blogs/news/tagged/press', '/blogs/news/tagged/press/index.html' ),
) as $name => list( $source, $path ) ) {
	$files[] = array(
		'path'    => 'website' . $path,
		'content' => '<main><h1>' . $name . '</h1><p>Captured listing.</p></main>',
	);
	$terms[] = array(
		'name'      => $name,
		'kind'      => 'term-archive',
		'sourceUrl' => $source,
		'path'      => $path,
	);
}
$files[] = array(
	'path'    => 'website/content-index.json',
	'content' => json_encode(
		array(
			'schema'    => 'data-liberation-agent/content-index/v1',
			'products'  => array(
				array(
					'name'          => 'Lemon Cookie',
					'slug'          => 'lemon-cookie',
					'regular_price' => '5.00',
					'currency'      => 'USD',
					'category'      => 'Cookies',
					'categories'    => array( 'Full LineUp' ),
					'tags'          => array( 'Flavor_Lemon', 'no_purchase' ),
					'category_paths' => array( array( 'Bakery', 'Grahams' ) ),
				),
			),
			'posts'     => array(
				array(
					'kind'      => 'post',
					'path'      => '/blogs/news/trip.html',
					'permalink' => 'https://store.example/blogs/news/trip',
					'slug'      => 'trip',
					'terms'     => array( 'Travel' ),
				),
			),
			'terms'     => $terms,
			'redirects' => $redirects,
		)
	),
);

$index = Static_Site_Importer_Content_Index::extract( array( 'files' => $files ) );
$assert( is_array( $index ), 'the content index extracts' );
$paths = array_column( $index['artifact']['files'], 'path' );
$assert( ! array_intersect( array( 'website/terms/aaa.html', 'website/terms/bbb.html', 'website/terms/ccc.html', 'website/terms/ddd.html', 'website/terms/fff.html', 'website/collections/all/no_purchase/index.html' ), $paths ), 'store listings carry no placeholder page into the plan: ' . json_encode( $paths ) );
$by_path = array_column( $index['artifact']['files'], null, 'path' );
$assert( array( 'name' => 'Travel', 'generated' => true ) === ( $by_path['website/terms/eee.html']['metadata']['declared_content']['term_archive'] ?? null ), 'a label a post declares keeps its term archive' );
$assert( array( 'name' => 'Press' ) === ( $by_path['website/blogs/news/tagged/press/index.html']['metadata']['declared_content']['term_archive'] ?? null ), 'a captured archive the catalog names nothing for keeps its term archive: ' . json_encode( $by_path['website/blogs/news/tagged/press/index.html']['metadata'] ?? null ) );
foreach ( $index['aliases'] as $alias ) {
	$assert( ! in_array( $alias['to'], array( 'terms/aaa.html', 'terms/bbb.html', 'terms/ccc.html', 'terms/ddd.html', 'terms/fff.html' ), true ), 'no alias targets a store listing placeholder: ' . json_encode( $alias ) );
}
$assert(
	array(
		array(
			'path'         => array( 'Cookies' ),
			'source_route' => '/collections/cookies',
		),
		array(
			'path'         => array( 'Full LineUp' ),
			'source_route' => '/collections/full-lineup',
		),
		array(
			'path'         => array( 'Bakery', 'Grahams' ),
			'source_route' => '/collections/grahams',
		),
	) === $index['product_categories'],
	'collections bind to the categories the catalog seeds: ' . json_encode( $index['product_categories'] )
);
$assert(
	array(
		array(
			'name'         => 'Flavor_Lemon',
			'source_route' => '/collections/all/Flavor_Lemon',
		),
		array(
			'name'         => 'no_purchase',
			'source_route' => '/collections/all/no_purchase',
		),
	) === ( $index['product_tags'] ?? null ),
	'a filter listing binds to the product tag the catalog seeds: ' . json_encode( $index['product_tags'] ?? null )
);
$assert(
	array(
		array(
			'role'  => 'shop',
			'route' => '/collections/all',
		),
	) === $index['store_pages'],
	'a listing the catalog names nothing for reaches the shop: ' . json_encode( $index['store_pages'] )
);

$args = array(
	'product_categories' => $index['product_categories'],
	'product_tags'       => $index['product_tags'],
	'store_pages'        => $index['store_pages'],
);
$assert( Static_Site_Importer_Redirection_Materializer::has_intent( array(), $args ), 'declared store listings retain Redirection intent' );
$routes = Static_Site_Importer_Redirection_Materializer::routes( array(), $args );
$assert(
	array(
		'/collections/all'              => 'http://shop.test/shop/',
		'/collections/all/Flavor_Lemon' => 'http://shop.test/product-tag/flavor_lemon/',
		'/collections/all/no_purchase'  => 'http://shop.test/product-tag/no_purchase/',
		'/collections/cookies'          => 'http://shop.test/product-category/cookies/',
		'/collections/full-lineup'      => 'http://shop.test/product-category/full-lineup/',
		'/collections/grahams'          => 'http://shop.test/product-category/bakery/grahams/',
	) === $routes,
	'collection routes redirect to their product taxonomy archives and the shop: ' . json_encode( $routes )
);

// url_continuity measures the collection routes through the same listing routes.
$source_rows = array();
foreach ( Static_Site_Importer_Woo_Routes::listing_routes( array(), $args ) as $source => $target ) {
	$source_rows[] = array(
		'source'   => (string) $source,
		'kind'     => 'collection',
		'label'    => (string) $source,
		'expected' => (string) $target,
	);
}
$scored = array();
foreach ( $routes as $from => $target ) {
	$scored[ '/' . strtolower( trim( $from, '/' ) ) ] = (string) parse_url( $target, PHP_URL_PATH ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Standalone.
}
$continuity = Static_Site_Importer_Commerce_Scorecard::url_continuity( null, array(), $source_rows, $scored );
$assert( 'pass' === $continuity['status'] && array( 'collection' => 6 ) === $continuity['measured']['by_kind'] && 6 === $continuity['measured']['redirect_count'], 'url_continuity measures and resolves the collection routes: ' . json_encode( $continuity ) );

echo "PASS: commerce collection routes reach product categories, tags and the shop\n";
