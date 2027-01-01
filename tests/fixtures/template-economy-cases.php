<?php
/**
 * Copies of the current item's fields in a default template: one table for the
 * scorecard and for the import loop that recounts it.
 *
 * Included, it returns the cases, a function that measures one, and one that sizes
 * the markup it should count.
 * Run as `php template-economy-cases.php <dir>`, it writes each case's theme to
 * `<dir>/<case>/wp-content/themes/orchard`, measures it and prints
 * `{ case: { expected, check } }`.
 *
 * @package StaticSiteImporter
 */

// phpcs:ignoreFile -- Standalone CLI test helper.
$run = realpath( $_SERVER['SCRIPT_FILENAME'] ?? '' ) === __FILE__;
if ( $run ) {
	define( 'ABSPATH', __DIR__ . '/' );
	function apply_filters( $hook, $value, ...$args ) { return $value; }
	function wp_json_encode( $value, $flags = 0, $depth = 512 ) { return json_encode( $value, $flags, $depth ); }
}
$core = require __DIR__ . '/wordpress-core-root.php';
require_once __DIR__ . '/core-block-parser.php';
ssi_test_require_core_block_parser( $core );
require_once $core . '/wp-includes/class-wp-block-type.php';
require_once $core . '/wp-includes/class-wp-block-type-registry.php';
require_once __DIR__ . '/../../includes/class-static-site-importer-block-theme-scorecard.php';
if ( ! function_exists( 'wp_parse_args' ) ) {
	function wp_parse_args( $args, $defaults = array() ) { return array_merge( $defaults, $args ); }
}
if ( ! function_exists( 'get_post_types' ) ) {
	function get_post_types() { return array( 'post' => 'post', 'page' => 'page', 'product' => 'product', 'recipe' => 'recipe' ); }
}
if ( ! function_exists( 'get_taxonomies' ) ) {
	function get_taxonomies() { return array( 'category' => 'category', 'product_cat' => 'product_cat' ); }
}

// Context as WordPress and WooCommerce register it; `true` is server-rendered.
$registry = WP_Block_Type_Registry::get_instance();
foreach ( array(
	'core/group'                     => array( false ),
	'core/cover'                     => array( true, array( 'postId', 'postType' ) ),
	'core/post-title'                => array( true, array( 'postId', 'postType', 'queryId' ) ),
	'core/post-terms'                => array( true, array( 'postId', 'postType' ) ),
	'core/term-description'          => array( true, array( 'termId', 'taxonomy' ) ),
	'core/navigation'                => array( true ),
	'core/site-title'                => array( true ),
	'core/query'                     => array( true, array( 'templateSlug' ), array( 'query' => 'query', 'queryId' => 'queryId' ) ),
	'core/post-template'             => array( true, array( 'queryId', 'query', 'postId' ) ),
	'woocommerce/product-price'      => array( true, array( 'query', 'queryId', 'postId' ) ),
	'woocommerce/add-to-cart-form'   => array( true, array( 'postId' ), null, array( 'quantitySelectorStyle' => array( 'type' => 'string', 'enum' => array( 'input', 'stepper' ) ) ) ),
	'woocommerce/single-product'     => array( true, array( 'postId', 'postType', 'queryId' ) ),
	'acme/booking-form'              => array( true, array( 'postId' ) ),
) as $name => $type ) {
	if ( ! $registry->is_registered( $name ) ) {
		$registry->register( $name, array( 'render_callback' => $type[0] ? static fn() => '' : null, 'uses_context' => $type[1] ?? array(), 'provides_context' => $type[2] ?? null, 'attributes' => $type[3] ?? array() ) );
	}
}

// Long enough that the import loop finds a repeat worth sharing.
$design = '"className":"' . trim( str_repeat( 'summer-orchard-stand ', 20 ) ) . '"';
$block  = static fn( string $name, string $settings = '' ): string => '<!-- wp:' . $name . ' {' . $design . $settings . '} /-->';
$box    = static fn( string $inner, string $settings = '' ): string => '<!-- wp:group {' . $design . $settings . '} --><div class="wp-block-group">' . $inner . '</div><!-- /wp:group -->';
$fields = $block( 'post-title', ',"level":1' ) . $block( 'woocommerce/product-price', ',"textAlign":"left"' )
	. '<!-- wp:woocommerce/single-product --><div class="wp-block-woocommerce-single-product">' . $block( 'woocommerce/add-to-cart-form', ',"quantitySelectorStyle":"stepper"' ) . '</div><!-- /wp:woocommerce/single-product -->';
$title  = $block( 'post-title' );
$loop   = static fn( string $setting ): string => '<!-- wp:query {"query":{"postType":"' . $setting . '"}} --><div class="wp-block-query"><!-- wp:post-template -->' . $title . '<!-- /wp:post-template --></div><!-- /wp:query -->';
$pair   = static fn( string $markup ): array => array( 'single-product' => $markup, 'single-product-mug' => $markup );

// Case => templates, and the markup that counts once per surplus copy.
$cases = array(
	'product fields in the default and one product'     => array( $pair( $fields ), array() ),
	'a box that holds only product fields'              => array( $pair( $box( $box( $fields ) . '<!-- wp:group {"className":"gap"} --><div class="wp-block-group gap"></div><!-- /wp:group -->' ) ), array() ),
	'any plugin block that renders the current item'    => array( $pair( $block( 'acme/booking-form' ) ), array() ),
	'single and a post type'                            => array( array( 'single' => $title, 'single-recipe' => $title ), array() ),
	'every level of the hierarchy'                      => array( array( 'index' => $title, 'singular' => $title, 'single' => $title, 'single-recipe' => $title, 'single-recipe-pie' => $title ), array() ),
	'archive and a category'                            => array( array( 'archive' => $block( 'term-description' ), 'category-news' => $block( 'term-description' ) ), array() ),
	'two specific templates'                            => array( array( 'single-product-mug' => $title, 'single-product-cup' => $title ), array( $title ) ),
	'two specific templates and their default'          => array( array( 'single-product' => $title, 'single-product-mug' => $title, 'single-product-cup' => $title ), array( $title ) ),
	'unrelated templates'                               => array( array( 'page' => $title, 'single-product' => $title ), array( $title ) ),
	'saved text beside the field'                       => array( $pair( $box( $title . '<!-- wp:paragraph --><p>Free shipping</p><!-- /wp:paragraph -->' ) ), array( $box( $title . '<!-- wp:paragraph --><p>Free shipping</p><!-- /wp:paragraph -->' ) ) ),
	'saved image beside the field'                      => array( $pair( $box( $title . '<!-- wp:image --><figure class="wp-block-image"><img src="/seal.png" alt=""/></figure><!-- /wp:image -->' ) ), array( $box( $title . '<!-- wp:image --><figure class="wp-block-image"><img src="/seal.png" alt=""/></figure><!-- /wp:image -->' ) ) ),
	'saved link beside the field'                       => array( $pair( $box( $title . '<!-- wp:paragraph --><p><a href="/care">Care</a></p><!-- /wp:paragraph -->' ) ), array( $box( $title . '<!-- wp:paragraph --><p><a href="/care">Care</a></p><!-- /wp:paragraph -->' ) ) ),
	'saved button beside the field'                     => array( $pair( $box( $title . '<!-- wp:button {"tagName":"button"} --><div class="wp-block-button"><button type="button"></button></div><!-- /wp:button -->' ) ), array( $box( $title . '<!-- wp:button {"tagName":"button"} --><div class="wp-block-button"><button type="button"></button></div><!-- /wp:button -->' ) ) ),
	'background image on the box'                       => array( $pair( $box( $title, ',"style":{"background":{"backgroundImage":{"url":"/paper.png"}}}' ) ), array( $box( $title, ',"style":{"background":{"backgroundImage":{"url":"/paper.png"}}}' ) ) ),
	'saved text in a field setting'                     => array( $pair( $block( 'post-terms', ',"term":"category","prefix":"Filed under "' ) ), array( $block( 'post-terms', ',"term":"category","prefix":"Filed under "' ) ) ),
	'a saved menu'                                      => array( $pair( $box( $block( 'navigation', ',"ref":7' ) ) ), array( $box( $block( 'navigation', ',"ref":7' ) ) ) ),
	'a site-wide block'                                 => array( $pair( $block( 'site-title' ) ), array( $block( 'site-title' ) ) ),
	'a field of a chosen product'                       => array( $pair( $block( 'woocommerce/product-price', ',"productId":12' ) ), array( $block( 'woocommerce/product-price', ',"productId":12' ) ) ),
	'fields inside a chosen product'                    => array( array( 'single-product' => '<!-- wp:woocommerce/single-product {"productId":1} -->' . $title . '<!-- /wp:woocommerce/single-product -->', 'single-product-mug' => '<!-- wp:woocommerce/single-product {"productId":2} -->' . $title . '<!-- /wp:woocommerce/single-product -->' ), array( $title ) ),
	'a block nothing registers'                         => array( $pair( $block( 'gone/field' ) ), array( $block( 'gone/field' ) ) ),
);
// The loop leaves the inside of a Query Loop to its query, so only the scorecard counts this one.
$scorecard_only = array(
	'fields of listed posts' => array( array( 'single-product' => $loop( 'post' ), 'single-product-mug' => $loop( 'page' ) ), array( '<!-- wp:post-template -->' . $title . '<!-- /wp:post-template -->' ) ),
);
$measure = static function ( string $dir, array $templates ): array {
	mkdir( $dir . '/templates', 0777, true );
	foreach ( $templates as $slug => $markup ) {
		file_put_contents( $dir . '/templates/' . $slug . '.html', $markup );
	}
	return Static_Site_Importer_Block_Theme_Scorecard::measure( $dir, array(), array() )['checks']['template_economy'];
};
$bytes = static fn( array $counted ): int => array_sum( array_map( 'strlen', $counted ) );
if ( $run ) {
	$results = array();
	foreach ( $cases as $name => list( $templates, $counted ) ) {
		$results[ $name ] = array( 'expected' => $bytes( $counted ), 'check' => $measure( $argv[1] . '/' . $name . '/wp-content/themes/orchard', $templates ) );
	}
	echo json_encode( $results );
}
return array( 'cases' => $cases + $scorecard_only, 'measure' => $measure, 'bytes' => $bytes );
