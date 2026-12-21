<?php
/**
 * Seeded product source routes redirect to their native permalinks.
 *
 * A store's product URL (`/products/<handle>`) differs from WooCommerce's
 * permalink (`/product/<slug>/`). Core's 404 slug guess happens to reach the
 * product, but it is a prefix fallback a filter can turn off, not a mapping:
 * SSI binds the source route through its own Redirection rule, so the commerce
 * scorecard's url_continuity resolves it as a redirect. A product whose source
 * route already equals its permalink gets no rule.
 *
 * Run: php tests/smoke-redirection-product-routes.php
 *
 * @package StaticSiteImporter
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals, Generic.Files.OneObjectStructurePerFile, Universal.Files.SeparateFunctionsFromOO -- Standalone WordPress stand-ins.

define( 'ABSPATH', '/' );
class WP_Error {
	public function __construct( public string $code, public string $message, public mixed $data = null ) {}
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
function __return_false() {
	return false;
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
function get_permalink( $id ) {
	return $GLOBALS['permalinks'][ $id ] ?? false;
}
function url_to_postid( $url ) {
	$id = array_search( $url, $GLOBALS['permalinks'], true );
	return false === $id ? 0 : (int) $id;
}
function get_post_status( $id ) {
	return 'publish';
}
function get_post_type( $id ) {
	return 'product';
}
function get_post_meta( $id, $key, $single ) {
	return '';
}
// Every request below is a core 404: no post, page or archive serves it.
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
function redirect_canonical( $url, $redirect = true ) {
	// Core calls its slug guess from redirect_canonical() on a 404.
	return redirect_guess_404_permalink();
}
/** Core's guess: the request's last segment as a prefix of any public post's slug. */
function redirect_guess_404_permalink() {
	if ( false === apply_filters( 'do_redirect_guess_404_permalink', true ) ) {
		return false;
	}
	$segments = explode( '/', trim( (string) $_SERVER['REQUEST_URI'], '/' ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Stand-in reading the simulated request.
	foreach ( $GLOBALS['permalinks'] as $permalink ) {
		if ( str_starts_with( basename( (string) parse_url( $permalink, PHP_URL_PATH ) ), end( $segments ) ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Stand-in.
			return $permalink;
		}
	}
	return false;
}

require dirname( __DIR__ ) . '/includes/class-static-site-importer-dependency-manager.php';
require dirname( __DIR__ ) . '/includes/class-static-site-importer-source-route.php';
require dirname( __DIR__ ) . '/includes/class-static-site-importer-redirects-manifest.php';
require dirname( __DIR__ ) . '/includes/integrations/redirection/class-static-site-importer-redirection-materializer.php';
require dirname( __DIR__ ) . '/includes/integrations/woocommerce/class-static-site-importer-commerce-scorecard.php';

$assert = static function ( bool $ok, string $message ): void {
	if ( ! $ok ) {
		fwrite( STDERR, "FAIL: $message\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Standalone CLI failure report.
		exit( 1 );
	}
};

$slug                  = 'aretes-colgantes-de-mariposa-dorados';
$GLOBALS['permalinks'] = array(
	41 => 'http://shop.test/product/' . $slug . '/',
	42 => 'http://shop.test/product/collar-plata/',
	43 => 'http://shop.test/product/anillo-oro/',
);
$products              = array(
	array(
		'id'           => 41,
		'slug'         => $slug,
		'status'       => 'created',
		'source_route' => '/products/' . $slug,
	),
	// Already served at its source route: no rule.
	array(
		'id'           => 42,
		'slug'         => 'collar-plata',
		'status'       => 'updated',
		'source_route' => '/product/collar-plata/',
	),
	// Skipped rows have no native destination.
	array(
		'slug'         => 'pulsera',
		'status'       => 'skipped',
		'source_route' => '/products/pulsera',
	),
	// A trailing-slash source route binds in Redirection's canonical stored form.
	array(
		'id'           => 43,
		'slug'         => 'anillo-oro',
		'status'       => 'created',
		'source_route' => '/products/anillo-oro/',
	),
);
$receipt               = array(
	'plan'      => array( 'pages' => array() ),
	'completed' => array(
		'pages'                => array(),
		'runtime_declarations' => array( 'entities' => array( 'shop' => array( 'products' => $products ) ) ),
	),
);

$plan = array(
	'pages'                => array(),
	'runtime_declarations' => array(
		array(
			'kind' => 'entity_collection',
			'type' => 'products',
		),
	),
);
$assert( Static_Site_Importer_Redirection_Materializer::has_intent( $plan, array() ), 'a declared product catalog retains route intent until commitment' );
$assert( Static_Site_Importer_Redirection_Materializer::has_intent( $plan, array( 'materialized_receipt' => $receipt ) ), 'committed products whose source routes differ keep Redirection intent' );

$diagnostics = array();
$routes      = Static_Site_Importer_Redirection_Materializer::routes( $receipt, array(), $diagnostics );
$assert(
	array(
		'/products/anillo-oro/' => 'http://shop.test/product/anillo-oro/',
		'/products/' . $slug    => 'http://shop.test/product/' . $slug . '/',
	) === $routes,
	'a product with a differing source route redirects to its permalink, even though core\'s 404 slug guess would reach it; one served at its source route gets none: ' . json_encode( array( $routes, $diagnostics ) ) // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Diagnostic output.
);
$assert( array() === ( $GLOBALS['filters']['do_redirect_guess_404_permalink'] ?? array() ), 'the slug-guess suppression does not outlive the route check' );

// The commerce scorecard reads SSI's rules site-relative and slash-normalized, as its redirects() does.
$redirects = array();
foreach ( $routes as $from => $target ) {
	$redirects[ '/' . strtolower( trim( $from, '/' ) ) ] = (string) parse_url( Static_Site_Importer_Redirection_Materializer::stored_target( $target ), PHP_URL_PATH ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Standalone.
}
$woo         = array(
	array(
		'id'        => 41,
		'slug'      => $slug,
		'name'      => 'Aretes colgantes de mariposa dorados',
		'permalink' => '/product/' . $slug . '/',
	),
	array(
		'id'        => 42,
		'slug'      => 'collar-plata',
		'name'      => 'Collar plata',
		'permalink' => '/product/collar-plata/',
	),
	array(
		'id'        => 43,
		'slug'      => 'anillo-oro',
		'name'      => 'Anillo oro',
		'permalink' => '/product/anillo-oro/',
	),
);
$source_rows = array();
foreach ( $products as $product ) {
	if ( isset( $product['id'] ) ) {
		$source_rows[] = array(
			'source'   => $product['source_route'],
			'kind'     => 'product',
			'label'    => $product['slug'],
			'expected' => (string) parse_url( $GLOBALS['permalinks'][ $product['id'] ], PHP_URL_PATH ), // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Standalone.
		);
	}
}
$catalog    = array(
	'schema'   => 'data-liberation/commerce-catalog/v1',
	'products' => array(
		array(
			'source_url' => 'https://ponte.example/products/' . $slug . '?variant=1',
			'slug'       => $slug,
			'name'       => 'Aretes colgantes de mariposa dorados',
		),
	),
);
$continuity = Static_Site_Importer_Commerce_Scorecard::url_continuity( $catalog, $woo, $source_rows, $redirects );
$assert( 'pass' === $continuity['status'] && 2 === $continuity['measured']['redirect_count'] && 1 === $continuity['measured']['permalink_count'], 'url_continuity resolves source product URLs through SSI\'s rules: ' . json_encode( $continuity ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Diagnostic output.

// A captured product page claimed for the same route does not make the rule ambiguous.
$receipt['plan']['pages']                     = array(
	array(
		'source_path' => 'website/products/' . $slug . '/index.html',
		'route'       => array( 'path' => '/products/' . $slug . '/' ),
	),
);
$receipt['completed']['pages']                = array( 'website/products/' . $slug . '/index.html' => 41 );
$routes                                       = Static_Site_Importer_Redirection_Materializer::routes( $receipt, array() );
$assert( is_array( $routes ) && 'http://shop.test/product/' . $slug . '/' === ( $routes[ '/products/' . $slug ] ?? null ), 'a claimed product page and its product agree on one rule: ' . json_encode( $routes ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Diagnostic output.

// A captured product detail page that stayed a page (no whole-page handoff
// carried its document onto the product) keeps its route: redirecting it to
// the bare product would make the captured design unreachable.
$GLOBALS['permalinks'][44] = 'http://shop.test/shop/bass/';
$GLOBALS['permalinks'][45] = 'http://shop.test/product/bass/';
$receipt['plan']['pages'][]                          = array(
	'source_path' => 'website/shop/bass/index.html',
	'route'       => array( 'path' => '/shop/bass/' ),
);
$receipt['completed']['pages']['website/shop/bass/index.html'] = 44;
$receipt['completed']['runtime_declarations']['entities']['shop']['products'][] = array(
	'id'           => 45,
	'slug'         => 'bass',
	'status'       => 'created',
	'source_route' => '/shop/bass',
);
$diagnostics = array();
$routes      = Static_Site_Importer_Redirection_Materializer::routes( $receipt, array(), $diagnostics );
$assert( is_array( $routes ) && ! isset( $routes['/shop/bass'] ) && ! isset( $routes['/shop/bass/'] ), 'a captured page that kept its own document keeps its route; its seeded product does not take it over: ' . json_encode( $routes ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Diagnostic output.
$assert( 'http://shop.test/product/' . $slug . '/' === ( $routes[ '/products/' . $slug ] ?? null ), 'a product whose page document was handed off still owns that route: ' . json_encode( $routes ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Diagnostic output.

echo "PASS: seeded product source routes redirect to their permalinks\n";
