<?php
/**
 * Smoke coverage for the provider presentation seam.
 *
 * Verifies the shared presentation pipeline (admin/active/empty guards, handle
 * resolution, inline enqueue) and the registry-driven registration dispatcher.
 *
 * Run from the repository root:
 * php tests/smoke-provider-presentation.php
 *
 * @package StaticSiteImporter
 */

namespace {
	if ( ! defined( 'ABSPATH' ) ) {
		define( 'ABSPATH', dirname( __DIR__ ) . '/' );
	}

	// Mutable WordPress runtime state the pipeline reads/writes.
	$GLOBALS['ssi_test_is_admin']      = false;
	$GLOBALS['ssi_test_registered']    = array();
	$GLOBALS['ssi_test_enqueued']      = array();
	$GLOBALS['ssi_test_actions']       = array();
	$GLOBALS['ssi_test_inline_styles'] = array();

	if ( ! function_exists( 'is_admin' ) ) {
		function is_admin(): bool { return (bool) ( $GLOBALS['ssi_test_is_admin'] ?? false ); }
	}
	if ( ! function_exists( 'add_action' ) ) {
		function add_action( string $hook, $callback, int $priority = 10, int $args = 1 ): void {
			$GLOBALS['ssi_test_actions'][] = array( 'hook' => $hook, 'callback' => $callback, 'priority' => $priority );
		}
	}
	require_once __DIR__ . '/fixtures/integration-modules.php';
	if ( ! function_exists( 'shortcode_exists' ) ) {
		function shortcode_exists( string $tag ): bool { return 'add_to_cart' === $tag; }
	}
	if ( ! function_exists( 'wp_style_is' ) ) {
		function wp_style_is( string $handle, string $list = 'enqueued' ): bool {
			if ( 'registered' === $list ) {
				return isset( $GLOBALS['ssi_test_registered'][ $handle ] );
			}
			return isset( $GLOBALS['ssi_test_enqueued'][ $handle ] );
		}
	}
	if ( ! function_exists( 'wp_register_style' ) ) {
		function wp_register_style( string $handle, $src, array $deps = array(), $ver = false ): void {
			$GLOBALS['ssi_test_registered'][ $handle ] = array( 'src' => $src, 'deps' => $deps );
		}
	}
	if ( ! function_exists( 'wp_enqueue_style' ) ) {
		function wp_enqueue_style( string $handle ): void {
			$GLOBALS['ssi_test_enqueued'][ $handle ] = true;
		}
	}
	if ( ! function_exists( 'wp_add_inline_style' ) ) {
		function wp_add_inline_style( string $handle, string $css ): bool {
			$GLOBALS['ssi_test_inline_styles'][ $handle ] = ( $GLOBALS['ssi_test_inline_styles'][ $handle ] ?? '' ) . $css;
			return true;
		}
	}

	if ( ! function_exists( 'wp_dequeue_style' ) ) {
		function wp_dequeue_style( string $handle ): void {
			unset( $GLOBALS['ssi_test_enqueued'][ $handle ] );
		}
	}
	if ( ! function_exists( 'is_rtl' ) ) {
		function is_rtl(): bool { return false; }
	}
	if ( ! function_exists( 'add_query_arg' ) ) {
		function add_query_arg( string $key, $value, string $url ): string { return $url . ( str_contains( $url, '?' ) ? '&' : '?' ) . $key . '=' . $value; }
	}
	if ( ! function_exists( 'esc_url_raw' ) ) {
		function esc_url_raw( string $url ): string { return $url; }
	}
	if ( ! function_exists( 'is_account_page' ) ) {
		function is_account_page(): bool { return (bool) ( $GLOBALS['ssi_test_account_page'] ?? false ); }
	}
	if ( ! function_exists( 'wp_styles' ) ) {
		function wp_styles(): object {
			return $GLOBALS['ssi_test_styles'] ??= new class() {
				public array $registered = array();
				public array $queue      = array();
				public string $base_url  = 'https://example.test';
				public function get_data( string $handle, string $key ) { return 'after' === $key ? array( '.woo-after{color:blue}' ) : false; }
			};
		}
	}

	require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-provider-presentation.php';
	require_once dirname( __DIR__ ) . '/includes/integrations/woocommerce/class-static-site-importer-commerce-presentation.php';
	require_once dirname( __DIR__ ) . '/includes/integrations/woocommerce/class-static-site-importer-product-grid-runtime.php';
	if ( ! class_exists( 'WooCommerce' ) ) {
		class WooCommerce {} // phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Stands in for the active store plugin.
	}
	require_once dirname( __DIR__ ) . '/includes/integrations/woocommerce/class-static-site-importer-woo-product-seeder.php';
	require_once dirname( __DIR__ ) . '/includes/integrations/jetpack/class-static-site-importer-form-seeder.php';
	require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-entity-materializer-registry.php';

	$failures   = array();
	$assertions = 0;
	$assert     = static function ( bool $condition, string $label ) use ( &$assertions, &$failures ): void {
		++$assertions;
		if ( ! $condition ) {
			$failures[] = 'FAIL [' . $label . ']';
		}
	};

	$reset = static function (): void {
		$GLOBALS['ssi_test_is_admin']      = false;
		$GLOBALS['ssi_test_registered']    = array();
		$GLOBALS['ssi_test_enqueued']      = array();
		$GLOBALS['ssi_test_inline_styles'] = array();
	};

	// A test presentation with controllable active/CSS to exercise the base.
	if ( ! class_exists( 'SSI_Test_Presentation' ) ) {
		class SSI_Test_Presentation extends \Static_Site_Importer_Provider_Presentation {
			public static bool $active = true;
			public static string $out  = '.demo{color:red}';
			protected static function provider_slug(): string { return 'demo'; }
			protected static function is_active(): bool { return static::$active; }
			protected static function preferred_style_handles(): array { return array( 'demo-provider-style' ); }
			protected static function css(): string { return static::$out; }
		}
	}

	// Registry dispatcher registers the declared presentation exactly once on
	// wp_enqueue_scripts, and skips classes that are not presentation subclasses.
	\Static_Site_Importer_Entity_Materializer_Registry::register_presentations();
	$commerce_hooks = array_filter(
		$GLOBALS['ssi_test_actions'],
		static fn ( array $a ): bool => 'wp_enqueue_scripts' === $a['hook']
			&& is_array( $a['callback'] )
			&& 'Static_Site_Importer_Commerce_Presentation' === $a['callback'][0]
	);
	$assert( 1 === count( $commerce_hooks ), 'registry-registers-commerce-presentation-once' );
	$assert( 'enqueue' === ( reset( $commerce_hooks )['callback'][1] ?? '' ), 'registry-hooks-shared-enqueue-entrypoint' );

	// Own-handle fallback: no preferred handle present -> registers and enqueues a
	// slugged own handle, then attaches the CSS to it.
	$reset();
	SSI_Test_Presentation::$active = true;
	SSI_Test_Presentation::$out    = '.demo{color:red}';
	SSI_Test_Presentation::enqueue();
	$assert( isset( $GLOBALS['ssi_test_registered']['static-site-importer-demo'] ), 'own-handle-registered-when-no-provider-handle' );
	$assert( isset( $GLOBALS['ssi_test_enqueued']['static-site-importer-demo'] ), 'own-handle-enqueued' );
	$assert( '.demo{color:red}' === ( $GLOBALS['ssi_test_inline_styles']['static-site-importer-demo'] ?? '' ), 'css-attached-to-own-handle' );

	// Preferred handle present -> CSS attaches to it, no own handle registered.
	$reset();
	$GLOBALS['ssi_test_registered']['demo-provider-style'] = array();
	SSI_Test_Presentation::enqueue();
	$assert( '.demo{color:red}' === ( $GLOBALS['ssi_test_inline_styles']['demo-provider-style'] ?? '' ), 'css-attached-to-preferred-handle' );
	$assert( ! isset( $GLOBALS['ssi_test_registered']['static-site-importer-demo'] ), 'own-handle-not-registered-when-preferred-present' );

	// Admin context is a no-op.
	$reset();
	$GLOBALS['ssi_test_is_admin'] = true;
	SSI_Test_Presentation::enqueue();
	$assert( array() === $GLOBALS['ssi_test_inline_styles'], 'admin-context-emits-nothing' );

	// Inactive provider is a no-op.
	$reset();
	SSI_Test_Presentation::$active = false;
	SSI_Test_Presentation::enqueue();
	$assert( array() === $GLOBALS['ssi_test_inline_styles'], 'inactive-provider-emits-nothing' );
	SSI_Test_Presentation::$active = true;

	// Empty CSS is a no-op (never registers a handle).
	$reset();
	SSI_Test_Presentation::$out = '   ';
	SSI_Test_Presentation::enqueue();
	$assert( array() === $GLOBALS['ssi_test_registered'], 'empty-css-registers-no-handle' );

	// Commerce CSS only matches the importer-owned marker emitted by its binding.
	$reset();
	SSI_Test_Presentation::$out = '.demo{color:red}';
	\Static_Site_Importer_Commerce_Presentation::enqueue();
	$commerce_css = $GLOBALS['ssi_test_inline_styles']['static-site-importer-commerce'] ?? '';
	$assert( isset( $GLOBALS['ssi_test_inline_styles']['static-site-importer-commerce'] ), 'commerce-attaches-to-own-handle-name' );
	preg_match_all( '/([^{}]+)\\{/', $commerce_css, $commerce_rules );
	$selectors                = array_filter( array_map( 'trim', explode( ',', implode( ',', $commerce_rules[1] ?? array() ) ) ) );
	$all_selectors_are_marked = ! empty( $selectors ) && count( $selectors ) === count( array_filter( $selectors, static fn( string $selector ): bool => str_contains( $selector, 'ssi-commerce-control' ) ) );
	$assert( $all_selectors_are_marked, 'commerce-css-is-scoped-to-importer-marker' );
	$ordinary_woo_inline_cart = '<p class="product woocommerce add_to_cart_inline"><span class="woocommerce-Price-amount">$24</span><a class="button add_to_cart_button">Add to cart</a></p>';
	$assert( ! str_contains( $ordinary_woo_inline_cart, 'ssi-commerce-control' ) && $all_selectors_are_marked, 'ordinary-woo-inline-cart-receives-no-ssi-styling' );
	$binding = \Static_Site_Importer_Woo_Product_Seeder::binding_block_markup( array(), array( 'id' => 42 ) );
	$assert( str_contains( $binding, '[add_to_cart id="42" class="ssi-commerce-control"]' ) && str_contains( $commerce_css, 'ssi-commerce-control' ), 'materialized-commerce-binding-receives-ssi-styling' );

	// The theme-shipped product runtime re-delivers WooCommerce's general
	// stylesheets, whose class-qualified bare-element rules
	// (`.woocommerce img{height:auto}`) outrank the source design, inside a
	// cascade layer on source-design pages, keeping their media, layered
	// dependencies and inline additions.
	$woo_styles = array(
		'woocommerce-layout'      => array( 'woocommerce-layout.css', array(), 'all', '' ),
		'woocommerce-smallscreen' => array( 'woocommerce-smallscreen.css', array( 'woocommerce-layout' ), 'only screen and (max-width: 768px)', ' only screen and (max-width: 768px)' ),
		'woocommerce-general'     => array( 'woocommerce.css', array(), 'all', '' ),
		'woocommerce-blocktheme'  => array( 'woocommerce-blocktheme.css', array(), 'all', '' ),
	);
	foreach ( array( 'source page' => array( false, '' ), 'account page' => array( true, '' ), 'woo template' => array( false, 'woocommerce/woocommerce//single-product' ) ) as $label => $case ) {
		$reset();
		$GLOBALS['ssi_test_account_page']   = $case[0];
		$GLOBALS['_wp_current_template_id'] = $case[1];
		foreach ( $woo_styles as $handle => $style ) {
			wp_styles()->registered[ $handle ]         = (object) array( 'src' => '/wp-content/plugins/woocommerce/assets/css/' . $style[0], 'ver' => '10.3.0', 'deps' => $style[1], 'args' => $style[2] );
			$GLOBALS['ssi_test_registered'][ $handle ] = array();
			$GLOBALS['ssi_test_enqueued'][ $handle ]   = true;
		}
		wp_styles()->queue = array( 'static-site-importer-theme', 'woocommerce-general' );
		\Static_Site_Importer_Product_Grid_Runtime::enqueue_layout();
		if ( 'source page' === $label ) {
			// Later layers win, so a source that layers its own rules needs WooCommerce's layer named first.
			$assert( Static_Site_Importer_Product_Grid_Runtime::LAYER_ORDER === ( $GLOBALS['ssi_test_inline_styles'][ wp_styles()->queue[0] ] ?? '' ), 'woocommerce-layer-is-declared-before-the-source-stylesheet' );
		}
		foreach ( $woo_styles as $handle => $style ) {
			$layered = $GLOBALS['ssi_test_inline_styles'][ 'static-site-importer-' . $handle ] ?? null;
			if ( 'source page' === $label ) {
				$deps = array_map( static fn( string $dep ): string => 'static-site-importer-' . $dep, $style[1] );
				$assert( '@import url("https://example.test/wp-content/plugins/woocommerce/assets/css/' . $style[0] . '?ver=10.3.0") layer(woocommerce)' . $style[3] . ';.woo-after{color:blue}' === $layered && ! isset( $GLOBALS['ssi_test_enqueued'][ $handle ] ) && $deps === $GLOBALS['ssi_test_registered'][ 'static-site-importer-' . $handle ]['deps'], $handle . '-layered-on-source-page' );
			} else {
				$assert( null === $layered && isset( $GLOBALS['ssi_test_enqueued'][ $handle ] ), $handle . '-kept-on-' . str_replace( ' ', '-', $label ) );
			}
		}
		$assert( ( 'source page' === $label ? array() : array( 'woocommerce-general' ) ) === $GLOBALS['ssi_test_registered']['static-site-importer-product-grid']['deps'], 'product-grid-follows-plain-woo-only-on-' . str_replace( ' ', '-', $label ) );
	}
	unset( $GLOBALS['ssi_test_account_page'], $GLOBALS['_wp_current_template_id'] );

	function get_queried_object_id(): int { return $GLOBALS['ssi_test_page']; }
	function get_post_meta( int $id ): string { return $GLOBALS['ssi_test_route']; }
	function get_stylesheet(): string { return 'imported'; }
	function get_block_template( string $id ): ?object { return $GLOBALS['ssi_test_templates'][ $id ] ?? null; }
	$hierarchy = array( 'cart', 'page-cart', 'page-cart.php', 'page-6.php', 'page.php' );

	// Every imported page asks for its template, also on a site without WooCommerce.
	$GLOBALS['ssi_test_page']  = 6;
	$GLOBALS['ssi_test_route'] = 'cart/index.html';
	$assert( $hierarchy === \Static_Site_Importer_Product_Grid_Runtime::imported_store_page_templates( $hierarchy ), 'page-templates-without-woocommerce' );

	// WooCommerce puts its own cart template, which adds a page title, before the
	// theme's. An imported cart page already carries the source's title.
	if ( ! function_exists( 'wc_get_page_id' ) ) {
		function wc_get_page_id( string $page ): int { return 'cart' === $page ? 6 : 7; }
	}
	// WooCommerce answers for its own id and for the active theme's.
	$plugin    = array_fill_keys( array( 'woocommerce/woocommerce//page-cart', 'imported//page-cart' ), (object) array( 'source' => 'plugin' ) );
	foreach (
		array(
			'imported cart'         => array( 6, 'cart/index.html', $plugin, array( 'page-6.php', 'page.php' ) ),
			'store cart'            => array( 6, '', $plugin, $hierarchy ),
			'another page'          => array( 9, 'cart/index.html', $plugin, $hierarchy ),
			'theme cart template'   => array( 6, 'cart/index.html', array( 'imported//page-cart' => (object) array( 'source' => 'theme' ) ), array( 'page-cart', 'page-cart.php', 'page-6.php', 'page.php' ) ),
			'owner edited template' => array( 6, 'cart/index.html', array( 'woocommerce/woocommerce//page-cart' => (object) array( 'source' => 'custom' ) ), array( 'page-cart', 'page-cart.php', 'page-6.php', 'page.php' ) ),
		) as $label => $case
	) {
		list( $GLOBALS['ssi_test_page'], $GLOBALS['ssi_test_route'], $GLOBALS['ssi_test_templates'], $expected ) = $case;
		$assert( $expected === \Static_Site_Importer_Product_Grid_Runtime::imported_store_page_templates( $hierarchy ), 'page-templates-for-' . str_replace( ' ', '-', $label ) );
	}

	if ( $failures ) {
		fwrite( STDERR, implode( "\n", $failures ) . "\n" );
		exit( 1 );
	}

	echo 'OK: provider presentation smoke passed (' . $assertions . " assertions)\n";
}
