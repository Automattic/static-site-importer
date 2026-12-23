<?php
/**
 * Smoke coverage for listing category terms and membership.
 *
 * Uses WordPress Core parsing and formatting with in-memory catalog API stubs.
 * Verifies planned page identities, empty categories, appended membership,
 * slug reuse, and rollback without disturbing pre-import catalog data.
 *
 * Run: php tests/smoke-woo-product-listing-category.php
 * Uses STATIC_SITE_IMPORTER_WP_ROOT or HOMEBOY_WORDPRESS_CORE_ROOT when set;
 * otherwise provisions the pinned source-only Core fixture (curl and tar required).
 *
 * @package StaticSiteImporter
 */

// phpcs:disable Squiz.Commenting -- Minimal in-memory WordPress API stubs.
// phpcs:disable WordPress.Files.FileName -- Standalone smoke contains API stubs.
// phpcs:disable WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- WP_Post constructor promotes Core's ID property.
// phpcs:disable Generic.CodeAnalysis.UnusedFunctionParameter -- Stubs match WordPress API signatures.
// phpcs:disable WordPress.WP.GlobalVariablesOverride.Prohibited -- Standalone fixture, not a WordPress request.
// phpcs:disable Universal.NamingConventions.NoReservedKeywordParameterNames -- Stub object identifiers.
// phpcs:disable Universal.Files.SeparateFunctionsFromOO.Mixed, Generic.Files.OneObjectStructurePerFile.MultipleFound -- A standalone smoke test stubs the WordPress and WooCommerce APIs it exercises.

require dirname( __DIR__ ) . '/vendor/autoload.php';

// Use the same source-only Core fixture as the manifest runner, including when
// this harness is invoked directly without a configured WordPress installation.
$wp_root = require __DIR__ . '/fixtures/wordpress-core-root.php';
define( 'ABSPATH', rtrim( $wp_root, '/\\' ) . '/' );
define( 'WPINC', 'wp-includes' );
define( 'OBJECT', 'OBJECT' );

// Block parsing/serialization and the HTML API come from WordPress Core.
$wp_includes = ABSPATH . WPINC . '/';
if ( ! is_readable( $wp_includes . 'blocks.php' ) ) {
	fwrite( STDERR, "FAIL: WordPress Core is unavailable. Set STATIC_SITE_IMPORTER_WP_ROOT.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Standalone CLI failure report.
	exit( 1 );
}
foreach ( array( 'plugin.php', 'compat.php', 'functions.php', 'utf8.php', 'compat-utf8.php', 'l10n.php', 'formatting.php', 'kses.php', 'class-wp-token-map.php', 'html-api/html5-named-character-references.php', 'html-api/class-wp-html-attribute-token.php', 'html-api/class-wp-html-span.php', 'html-api/class-wp-html-text-replacement.php', 'html-api/class-wp-html-decoder.php', 'html-api/class-wp-html-tag-processor.php' ) as $wp_file ) {
	// Older Core trees have no separate UTF-8 helper files.
	if ( in_array( $wp_file, array( 'utf8.php', 'compat-utf8.php' ), true ) && ! is_readable( $wp_includes . $wp_file ) ) {
		continue;
	}
	require_once $wp_includes . $wp_file;
}
require_once __DIR__ . '/fixtures/core-block-parser.php';
ssi_test_require_core_block_parser( dirname( $wp_includes ) );

class WC_Product {}
class WP_Post {
	public function __construct( public int $ID, public int $menu_order = 0 ) {}
}
class WP_Term {
	public function __construct( public int $term_id, public string $name, public string $slug, public int $parent = 0 ) {}
}
function wc_attribute_taxonomy_id_by_name(): int {
	return 0;
}
function get_post_meta( int $id, string $key, bool $single ): string {
	return '_static_site_importer_seeded_product' === $key && $single && in_array( $id, array( 11, 12 ), true ) ? '1' : '';
}
function get_page_by_path( string $slug ): ?WP_Post {
	$id = array(
		'first-item'   => 11,
		'second-item'  => 12,
		'foreign-item' => 13,
	)[ $slug ] ?? 0;
	return $id ? new WP_Post( $id ) : null;
}
function get_post( int $id ): WP_Post {
	return new WP_Post( $id );
}
function wp_update_post( array $post ): int {
	return $post['ID'];
}
function is_wp_error( mixed $value ): bool {
	return false;
}
$GLOBALS['ssi_category_terms']       = array( 70 => new WP_Term( 70, 'Existing category', 'existing' ) );
$GLOBALS['ssi_category_memberships'] = array( 11 => array( 70, 99 ) );
function get_term_by( string $field, string $slug, string $taxonomy ): WP_Term|false {
	foreach ( $GLOBALS['ssi_category_terms'] as $term ) {
		if ( $slug === $term->slug ) {
			return $term;
		}
	}
	return false;
}
function get_terms( array $args ): array {
	return array_values( array_filter( $GLOBALS['ssi_category_terms'], static fn( WP_Term $term ): bool => (bool) array_filter( $args['object_ids'], static fn( int $id ): bool => has_term( $term->term_id, 'product_cat', $id ) ) ) );
}
function wp_insert_term( string $name, string $taxonomy, array $args ): array {
	$id                                   = max( array_keys( $GLOBALS['ssi_category_terms'] ) ) + 1;
	$GLOBALS['ssi_category_terms'][ $id ] = new WP_Term( $id, $name, $args['slug'] );
	return array( 'term_id' => $id );
}
function has_term( int $id, string $taxonomy, int $object ): bool {
	return in_array( $id, $GLOBALS['ssi_category_memberships'][ $object ] ?? array(), true );
}
function wp_set_object_terms( int $object, int $id, string $taxonomy, bool $append ): array {
	if ( 'product_cat' !== $taxonomy || ! $append ) {
		fwrite( STDERR, "FAIL: membership must append product categories.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- CLI diagnostic.
		exit( 1 );
	}
	if ( ! has_term( $id, $taxonomy, $object ) ) {
		$GLOBALS['ssi_category_memberships'][ $object ][] = $id;
	}
	return array( $id );
}
function wp_remove_object_terms( int $object, int $id, string $taxonomy ): bool {
	$GLOBALS['ssi_category_memberships'][ $object ] = array_values( array_diff( $GLOBALS['ssi_category_memberships'][ $object ], array( $id ) ) );
	return true;
}
function wp_delete_term( int $id, string $taxonomy ): bool {
	unset( $GLOBALS['ssi_category_terms'][ $id ] );
	return true;
}
add_filter( 'sanitize_title', 'sanitize_title_with_dashes', 10, 3 );
add_filter( 'pre_option_default_product_cat', static fn(): int => 80 );
require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-entity-materializer-registry.php';
require_once dirname( __DIR__ ) . '/includes/integrations/load.php';
require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-site-plan-preparation.php';
require_once dirname( __DIR__ ) . '/includes/integrations/woocommerce/class-static-site-importer-woo-product-grid-materializer.php';
require_once dirname( __DIR__ ) . '/includes/integrations/woocommerce/class-static-site-importer-woo-product-listing-materializer.php';

$assert   = static function ( bool $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, 'FAIL: ' . $message . "\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- CLI diagnostic.
		exit( 1 );
	}
};
$pages    = array();
$listings = array();
foreach ( array(
	'supplies' => 'Garden Supplies',
	'empty'    => 'Empty Collection',
	'existing' => 'Existing Page',
	'long'     => str_repeat( 'é', 300 ),
) as $slug => $title ) {
	$source     = '/collections/' . $slug . '.html';
	$pages[]    = array(
		'source_path' => $source,
		'title'       => $title,
		'slug'        => $slug,
	);
	$listings[] = array( 'source_path' => $source );
}
$prepared = Static_Site_Importer_Product_Fallback_Reconciler::with_adopted_product_regions(
	array(
		'entities' => array(
			array(
				'adapter'  => array( 'entity_collection' => 'product_listings' ),
				'manifest' => array( 'product_listings' => $listings ),
			),
		),
	),
	array( 'pages' => $pages ),
	array()
);
$listings = $prepared['entities'][0]['manifest']['product_listings'];
$assert(
	array(
		'name' => 'Garden Supplies',
		'slug' => 'supplies',
	) === $listings[0]['category'],
	'Category uses the planned page identity.'
);
$assert( 'Empty Collection' === $listings[1]['category']['name'], 'Empty listings receive a category.' );
$assert( 200 >= mb_strlen( $listings[3]['category']['name'] ), 'Long listing titles are bounded to the WordPress term name limit.' );
$grid                    = array(
	'bindings'      => array(
		array( 'search_block_markup' => '<!-- wp:group --><div class="wp-block-group"><!-- wp:paragraph --><p>Products</p><!-- /wp:paragraph --></div><!-- /wp:group -->' ),
	),
	'items'         => array( array( 'product' => 'first-item' ), array( 'product' => 'second-item' ), array( 'product' => 'foreign-item' ) ),
	'item_template' => array(
		'block_markup' => '<!-- wp:group {"tagName":"article"} --><article class="wp-block-group"><!-- wp:heading {"level":3} --><h3 class="wp-block-heading">First</h3><!-- /wp:heading --></article><!-- /wp:group -->',
		'slots'        => array(
			array(
				'id'   => 'slot-0',
				'role' => 'name',
				'path' => array( 0 ),
			),
		),
	),
);

// A narrower listing whose products all sit in a wider listing's category gets
// its own category; a further page of the wider listing keeps sharing it.
$initial    = array( $GLOBALS['ssi_category_terms'], $GLOBALS['ssi_category_memberships'] );
$listing_of = static fn( string $name, string $slug, array $products ): array => array(
	'source_path' => '/' . $slug . '.html',
	'category'    => array(
		'name' => $name,
		'slug' => $slug,
	),
	'grid'        => array( 'items' => array_map( static fn( string $product ): array => array( 'product' => $product ), $products ) ) + $grid,
	'bindings'    => array( array() ),
);
$terms_of   = static function ( array $listings ): array {
	$GLOBALS['ssi_category_terms']       = array( 60 => new WP_Term( 60, 'Supplies', 'supplies' ) );
	$GLOBALS['ssi_category_memberships'] = array(
		11 => array( 60 ),
		12 => array( 60 ),
	);
	return array_column( Static_Site_Importer_Woo_Product_Listing_Materializer::materialize( array( 'product_listings' => $listings ) )['product_listings'], 'term_id' );
};
$wide       = $listing_of( 'Supplies', 'supplies', array( 'first-item', 'second-item' ) );
$narrow     = $listing_of( 'Gloves', 'gloves', array( 'first-item' ) );
$assert( array( 60, 61 ) === $terms_of( array( $wide, $narrow ) ), 'A narrower listing does not adopt the wider listing\'s category.' );
$assert( has_term( 61, 'product_cat', 11 ) && ! has_term( 61, 'product_cat', 12 ), 'The narrower category holds only its own products.' );
$assert( array( 61, 60 ) === $terms_of( array( $narrow, $wide ) ), 'The narrower listing is recognized before the wider one is mapped.' );
$assert(
	array( 60, 60 ) === $terms_of( array( $listing_of( 'Supplies', 'supplies', array( 'first-item' ) ), $listing_of( 'Supplies page two', 'supplies-2', array( 'second-item' ) ) ) ),
	'A further page of a paginated listing shares its category.'
);
list( $GLOBALS['ssi_category_terms'], $GLOBALS['ssi_category_memberships'] ) = $initial;

$listings[0]['grid']     = $grid;
$listings[0]['bindings'] = array( array() );
// The existing category already contains this collection's only product.
$listings[2]['grid']          = $grid;
$listings[2]['grid']['items'] = array( array( 'product' => 'first-item' ) );
$listings[2]['bindings']      = array( array() );
$before                  = $GLOBALS['ssi_category_memberships'];
$report                  = Static_Site_Importer_Woo_Product_Listing_Materializer::materialize( array( 'product_listings' => $listings ) );
$rows                    = $report['product_listings'];
$assert( 4 === count( $GLOBALS['ssi_category_terms'] ), 'One term per listing, reusing the existing slug.' );
$assert( 'Garden Supplies' === $GLOBALS['ssi_category_terms'][ $rows[0]['term_id'] ]->name && $rows[0]['term_created'], 'Creates the page-named term.' );
$assert( array( 11, 12 ) === $rows[0]['assigned_product_ids'] && has_term( $rows[0]['term_id'], 'product_cat', 11 ) && has_term( $rows[0]['term_id'], 'product_cat', 12 ), 'Assigns both seeded products.' );
$assert( ! has_term( $rows[0]['term_id'], 'product_cat', 13 ), 'Leaves the foreign product out of the listing category.' );
$assert( $rows[1]['term_created'] && array() === $rows[1]['assigned_product_ids'], 'Empty listing ensures a term without products.' );
$assert( 70 === $rows[2]['term_id'] && ! $rows[2]['term_created'], 'Reuses existing slug.' );
$rolled = Static_Site_Importer_Woo_Product_Listing_Materializer::rollback( $report );
$assert( 'rolled_back' === $rolled['status'] && array( 70 ) === array_keys( $GLOBALS['ssi_category_terms'] ), 'Rollback deletes only created terms.' );
$assert( $before[11] === $GLOBALS['ssi_category_memberships'][11] && array() === $GLOBALS['ssi_category_memberships'][12], 'Rollback removes new assignments and preserves prior memberships.' );

// WooCommerce puts every product without a category in its default one. A
// listing of such products is not the listing of that whole category.
$GLOBALS['ssi_category_terms'][80]   = new WP_Term( 80, 'Uncategorized', 'uncategorized' );
$GLOBALS['ssi_category_memberships'] = array(
	11 => array( 80 ),
	12 => array( 80 ),
);
$listings[0]['grid']['items']        = array( array( 'product' => 'second-item' ) );
$report                              = Static_Site_Importer_Woo_Product_Listing_Materializer::materialize( array( 'product_listings' => array( $listings[0] ) ) );
$row                                 = $report['product_listings'][0];
$assert( 80 !== $row['term_id'] && $row['term_created'] && 'supplies' === $GLOBALS['ssi_category_terms'][ $row['term_id'] ]->slug, 'A listing of uncategorized products gets its own category, not the default one.' );
$assert( has_term( $row['term_id'], 'product_cat', 12 ) && ! has_term( $row['term_id'], 'product_cat', 11 ), 'Its category holds only the products it lists.' );
Static_Site_Importer_Woo_Product_Listing_Materializer::rollback( $report );
echo "Woo product listing category smoke passed.\n";
