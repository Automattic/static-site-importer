<?php
/**
 * Regression coverage for listing page and archive collection queries.
 *
 * Run: php tests/smoke-woo-product-listing-page-collection.php
 * For end-to-end pagination, set STATIC_SITE_IMPORTER_WP_ROOT to an installed
 * WordPress with WooCommerce active and a block theme. The live test checks
 * both result pages, native pagination links, catalog sorting, and rollback.
 *
 * @package StaticSiteImporter
 */

// phpcs:disable WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Standalone diagnostic serialization.
// phpcs:disable WordPress.Security.NonceVerification.Recommended -- The test sets the request's query parameters.

$ssi_wp_root = rtrim( (string) getenv( 'STATIC_SITE_IMPORTER_WP_ROOT' ), '/\\' );
if ( ! is_readable( $ssi_wp_root . '/wp-load.php' ) || ! is_readable( $ssi_wp_root . '/wp-config.php' ) ) {
	// Reuse the listing lifecycle, bindings and prepared plan from the archive harness.
	require __DIR__ . '/smoke-woo-product-listing-archive.php';

	$page_markup = (string) ( $prepared['pages'][0]['materialized_block_markup'] ?? '' );
	$assert( str_contains( $page_markup, '"inherit":false' ), 'page-does-not-inherit-the-page-query' );
	$assert( str_contains( $page_markup, '"woocommerceHandPickedProducts":[21,22]' ) && str_contains( $page_markup, '"orderBy":"post__in"' ), 'page-products-follow-source-order' );
	$page_blocks = parse_blocks( $page_markup );
	$collection  = $page_blocks[1]['innerBlocks'][0]['attrs'] ?? array();
	$assert( 'woocommerce/product-collection/hand-picked' === ( $collection['collection'] ?? null ) && 2 === ( $collection['query']['perPage'] ?? null ) && 1 === ( $collection['query']['pages'] ?? null ), 'page-uses-one-hand-picked-collection' );
	$assert( str_contains( $page_markup, $category ) && str_contains( $page_markup, 'data-sort' ) && str_contains( $page_markup, 'staticSiteImporterListingControl' ) && str_contains( $page_markup, $count ), 'page-keeps-source-controls' );
	$assert( str_contains( $data, '"inherit":true' ) && ! str_contains( $data, 'woocommerceHandPickedProducts' ), 'archive-keeps-inheriting-query' );

	// Older bindings have no dedicated archive markup. Convert the page grid
	// without changing the page or the saved card template.
	$legacy_bindings            = $bindings;
	$legacy_bindings[0]['role'] = 'commerce_product_grid';
	unset( $legacy_bindings[0]['archive_replacement_block_markup'] );
	$legacy_plan        = $plan;
	$legacy_reports     = array();
	$legacy_diagnostics = array();
	Static_Site_Importer_Site_Plan_Preparation::apply_runtime_entity_bindings( $legacy_plan, $legacy_bindings, $legacy_reports, $legacy_diagnostics );
	$legacy_archive = current( array_filter( $legacy_plan['writes'], static fn ( array $write ): bool => 'templates/archive-product.html' === $write['target_path'] ) );
	$legacy_markup  = $legacy_archive['payload']['data'] ?? '';
	$assert( str_contains( $legacy_markup, '"inherit":true' ) && str_contains( $legacy_markup, '"pages":0' ) && ! str_contains( $legacy_markup, 'woocommerceHandPickedProducts' ), 'legacy-archive-grid-switches-to-the-main-query' );
	$assert( ( $legacy_plan['pages'][0]['materialized_block_markup'] ?? '' ) === $page_markup, 'legacy-archive-conversion-does-not-edit-page-grid' );

	// Empty seeded ids preserve the previous archive-style page fallback.
	$missing_grid                  = $owned;
	$missing_grid['grid']          = $grid;
	$missing_grid['grid']['items'] = array( array( 'product' => 'not-seeded' ) );
	$fallback                      = Static_Site_Importer_Woo_Product_Listing_Materializer::binding_block_markup( $missing_grid, array( 'status' => 'mapped' ) );
	$assert( Static_Site_Importer_Woo_Product_Listing_Materializer::archive_block_markup( $missing_grid ) === $fallback, 'empty-ids-keep-archive-behavior' );

	// Both replacement fragments must be valid block documents.
	foreach ( array( null, '', '<p>not a block</p>' ) as $invalid ) {
		$bad_bindings                                        = $bindings;
		$bad_bindings[0]['archive_replacement_block_markup'] = $invalid;
		$bad_plan        = $plan;
		$bad_reports     = array();
		$bad_diagnostics = array();
		$rejected        = false;
		try {
			Static_Site_Importer_Site_Plan_Preparation::apply_runtime_entity_bindings( $bad_plan, $bad_bindings, $bad_reports, $bad_diagnostics );
		} catch ( InvalidArgumentException $error ) {
			$rejected = in_array( $error->getMessage(), array( 'runtime_entity_binding_invalid', 'runtime_entity_binding_replacement_invalid' ), true );
		}
		$assert( $rejected, 'invalid-archive-fragment-is-rejected' );
	}

	if ( array() !== $failures ) {
		fwrite( STDERR, implode( "\n", $failures ) . "\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Standalone CLI failure report.
		exit( 1 );
	}
	echo "Woo product listing page collection smoke passed.\n";
	return;
}

$_SERVER['HTTP_HOST']   = $_SERVER['HTTP_HOST'] ?? 'localhost';
$_SERVER['REQUEST_URI'] = $_SERVER['REQUEST_URI'] ?? '/';
require $ssi_wp_root . '/wp-load.php';
if ( ! class_exists( 'WC_Product_Simple' ) ) {
	fwrite( STDERR, "FAIL: WooCommerce is not active in STATIC_SITE_IMPORTER_WP_ROOT.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Standalone CLI failure report.
	exit( 1 );
}
if ( ! class_exists( 'Static_Site_Importer_Woo_Product_Listing_Materializer' ) ) {
	require dirname( __DIR__ ) . '/static-site-importer.php';
}

$failures   = array();
$assertions = 0;
$assert     = static function ( bool $condition, string $label, string $detail = '' ) use ( &$assertions, &$failures ): void {
	++$assertions;
	if ( ! $condition ) {
		$failures[] = 'FAIL [' . $label . ']' . ( '' !== $detail ? ': ' . $detail : '' );
	}
};

// --- Fixture: five published products, three of them on the source page.
$run      = substr( md5( (string) microtime( true ) ), 0, 8 );
$names    = array(
	'a' => 'Pager Alpha ' . $run,
	'b' => 'Pager Bravo ' . $run,
	'c' => 'Pager Charlie ' . $run,
	'd' => 'Pager Delta ' . $run,
	'e' => 'Pager Echo ' . $run,
);
$slugs    = array();
$ids      = array();
$category = array(
	'name' => 'Pager Listing ' . $run,
	'slug' => 'pager-listing-' . $run,
);
$term     = wp_insert_term( $category['name'], 'product_cat', array( 'slug' => $category['slug'] ) );
if ( is_wp_error( $term ) ) {
	fwrite( STDERR, 'FAIL: Cannot create the listing category: ' . $term->get_error_message() . "\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Standalone CLI failure report.
	exit( 1 );
}
foreach ( $names as $key => $name ) {
	$product = new WC_Product_Simple();
	$product->set_name( $name );
	$product->set_slug( sanitize_title( $name ) );
	$product->set_status( 'publish' );
	$product->set_regular_price( '10' );
	// Alpha carries a prior menu order the import must restore on rollback.
	$product->set_menu_order( 'a' === $key ? 3 : 0 );
	$product->set_category_ids( array( (int) $term['term_id'] ) );
	$product->update_meta_data( Static_Site_Importer_Woo_Product_Seeder::OWNERSHIP_META_KEY, '1' );
	$ids[ $key ]   = (int) $product->save();
	$slugs[ $key ] = get_post_field( 'post_name', $ids[ $key ] );
}

$cleanup = static function () use ( &$ids, $term, &$page_id ): void {
	foreach ( $ids as $id ) {
		wp_delete_post( $id, true );
	}
	if ( ! empty( $page_id ) ) {
		wp_delete_post( (int) $page_id, true );
	}
	wp_delete_term( (int) $term['term_id'], 'product_cat' );
};

// --- The source page: a sort select above a grid listing Charlie, Alpha, Echo.
$card     = static fn( string $name ): string => '<!-- wp:group {"className":"card","tagName":"article"} --><article class="wp-block-group card"><!-- wp:heading {"level":3} --><h3 class="wp-block-heading">' . $name . '</h3><!-- /wp:heading --></article><!-- /wp:group -->';
$sort     = '<!-- wp:html --><select data-sort><option value="featured">Featured</option><option value="az">Name: A to Z</option></select><!-- /wp:html -->';
$grid_raw = '<!-- wp:group {"className":"grid","metadata":{"attributes":{"data-grid":""}}} --><div class="wp-block-group grid" data-grid>' . $card( $names['c'] ) . $card( $names['a'] ) . $card( $names['e'] ) . '</div><!-- /wp:group -->';
$region   = '<!-- wp:group {"className":"results"} --><div class="wp-block-group results">' . $sort . $grid_raw . '</div><!-- /wp:group -->';
$anchor   = static fn( string $search, string $role, string $control = '' ): array => array_filter(
	array(
		'schema'              => 'generic/block-binding/v1',
		'source_path'         => 'servers.html',
		'search_block_markup' => $search,
		'occurrence'          => 1,
		'role'                => $role,
		'control'             => $control,
	)
);
$listing  = array(
	'source_path'      => 'servers.html',
	'selector'         => 'main > div',
	'category'         => $category,
	'grid'             => array(
		'source_path'   => 'servers.html',
		'selector'      => 'main > div > div',
		'item_template' => array(
			'schema'       => 'generic/collection-item-template/v1',
			'block_markup' => $card( $names['c'] ),
			'slots'        => array(
				array(
					'id'   => 'slot-0',
					'role' => 'name',
					'path' => array( 0 ),
				),
			),
		),
		'items'         => array(
			array( 'product' => $slugs['c'] ),
			array( 'product' => $slugs['a'] ),
			array( 'product' => $slugs['e'] ),
		),
		'bindings'      => array( $anchor( $grid_raw, 'commerce_product_grid' ) ),
	),
	'controls'         => array(
		array(
			'id'      => 'sort',
			'kind'    => 'sort',
			'options' => array(
				array(
					'value' => 'featured',
					'order' => 'default',
				),
				array(
					'value' => 'az',
					'order' => 'name_asc',
				),
			),
		),
	),
	'bindings'         => array( $anchor( $region, 'commerce_listing' ) ),
	'control_bindings' => array( $anchor( $sort, 'commerce_listing_control', 'sort' ) ),
);

// --- Materialize the listing and bind its page region.
$report = Static_Site_Importer_Woo_Product_Listing_Materializer::materialize( array( 'product_listings' => array( $listing ) ) );
$row    = $report['product_listings'][0] ?? array();
$assert( 'mapped' === ( $row['status'] ?? '' ) && (int) $term['term_id'] === (int) ( $row['term_id'] ?? 0 ), 'listing-maps-onto-its-category', (string) json_encode( $report ) );
$markup = Static_Site_Importer_Woo_Product_Listing_Materializer::binding_block_markup( $listing, $row );
$collection_attrs = static function ( string $markup ): array {
	for ( $blocks = parse_blocks( $markup ); array() !== $blocks; ) {
		$block = array_shift( $blocks );
		if ( 'woocommerce/product-collection' === $block['blockName'] ) {
			return $block['attrs'];
		}
		array_push( $blocks, ...$block['innerBlocks'] );
	}
	return array();
};
$collection       = $collection_attrs( $markup );
$query            = $collection['query'] ?? array();
$assert(
	array( 'product_cat' => array( (int) $term['term_id'] ) ) === ( $query['taxQuery'] ?? null ) && false === ( $query['inherit'] ?? null ) && 3 === ( $query['perPage'] ?? null ) && 0 === ( $query['pages'] ?? null ) && ! empty( $query['staticSiteImporterListingQuery'] ) && empty( $query['woocommerceHandPickedProducts'] ),
	'listing-becomes-a-paginated-term-collection',
	(string) json_encode( $query )
);
$assert( str_contains( $markup, '<!-- wp:query-pagination ' ) && str_contains( $markup, '<!-- wp:query-pagination-numbers /-->' ), 'collection-carries-native-pagination', $markup );

$page_id = wp_insert_post(
	array(
		'post_type'    => 'page',
		'post_status'  => 'publish',
		'post_title'   => 'Pager page ' . $run,
		'post_content' => $markup,
	),
	true
);
$assert( ! is_wp_error( $page_id ), 'listing-page-saves', is_wp_error( $page_id ) ? $page_id->get_error_message() : '' );

/** The fixture product names a rendered page lists, in order. */
$listed = static function ( array $get ) use ( $page_id, $names ): array {
	$_GET = $get; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Simulated request.
	$post = get_post( (int) $page_id );
	setup_postdata( $post );
	$html = do_blocks( (string) $post->post_content );
	wp_reset_postdata();
	$found = array();
	foreach ( $names as $name ) {
		$at = strpos( $html, $name );
		if ( false !== $at ) {
			$found[ $at ] = $name;
		}
	}
	ksort( $found );
	return array(
		'names' => array_values( $found ),
		'html'  => $html,
	);
};
$page_key = 'query-' . (int) ( $collection['queryId'] ?? 0 ) . '-page';
$first    = $listed( array() );
$second   = $listed( array( $page_key => '2' ) );
$sorted   = $listed( array( 'orderby' => 'title-asc' ) );
$_GET     = array();

$assert( array( $names['c'], $names['a'], $names['e'] ) === $first['names'], 'page-one-is-exactly-the-source-products-in-source-order', (string) json_encode( $first['names'] ) );
$assert( array( $names['b'], $names['d'] ) === $second['names'], 'page-two-renders-the-rest-of-the-term-in-catalog-order', (string) json_encode( $second['names'] ) );
$assert( str_contains( $first['html'], 'wp-block-query-pagination' ) && str_contains( $first['html'], $page_key . '=2' ), 'rendered-page-links-to-page-two', $first['html'] );
$assert( array( $names['a'], $names['b'], $names['c'] ) === $sorted['names'], 'sort-select-reorders-the-full-term', (string) json_encode( $sorted['names'] ) );

// --- Rollback restores the previous menu orders.
$rolled = Static_Site_Importer_Woo_Product_Listing_Materializer::rollback( $report );
clean_post_cache( $ids['a'] );
$orders = array_map( static fn( int $id ): int => (int) get_post_field( 'menu_order', $id ), $ids );
$assert( 'rolled_back' === ( $rolled['status'] ?? '' ) && array( 3, 0, 0, 0, 0 ) === array_values( $orders ), 'rollback-restores-previous-menu-orders', (string) json_encode( $orders ) );

// --- A page showing its whole category keeps listing products added to it later.
$publish = static function ( string $key, string $status ) use ( $ids ): void {
	wp_update_post(
		array(
			'ID'          => $ids[ $key ],
			'post_status' => $status,
		)
	);
};
$publish( 'b', 'draft' );
$publish( 'd', 'draft' );
$report = Static_Site_Importer_Woo_Product_Listing_Materializer::materialize( array( 'product_listings' => array( $listing ) ) );
$row    = $report['product_listings'][0] ?? array();
$markup = Static_Site_Importer_Woo_Product_Listing_Materializer::binding_block_markup( $listing, $row );
$query  = $collection_attrs( $markup )['query'] ?? array();
wp_update_post(
	array(
		'ID'           => $page_id,
		'post_content' => $markup,
	)
);
$whole = $listed( array() );
$assert( array( $names['c'], $names['a'], $names['e'] ) === $whole['names'] && ! str_contains( $whole['html'], 'wp-block-query-pagination' ), 'whole-category-shows-the-source-products-without-paging', (string) json_encode( $whole['names'] ) );
$publish( 'b', 'publish' );
$grown = $listed( array() );
$assert( 12 === ( $query['perPage'] ?? null ) && array( $names['c'], $names['a'], $names['e'], $names['b'] ) === $grown['names'], 'a-product-added-later-follows-the-source-products', (string) json_encode( array( $query, $grown['names'] ) ) );

// --- An order the category cannot reproduce stays hand-picked.
$publish( 'b', 'draft' );
wp_update_post(
	array(
		'ID'         => $ids['e'],
		'menu_order' => -99,
	)
);
$markup = Static_Site_Importer_Woo_Product_Listing_Materializer::binding_block_markup( $listing, $row );
$assert( str_contains( $markup, '"orderBy":"post__in"' ), 'another-listings-order-keeps-the-page-hand-picked', $markup );
Static_Site_Importer_Woo_Product_Listing_Materializer::rollback( $report );

$cleanup();
if ( array() !== $failures ) {
	fwrite( STDERR, implode( "\n", $failures ) . "\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Standalone CLI failure report.
	exit( 1 );
}
echo 'Woo product listing page pagination smoke passed (' . $assertions . " assertions).\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Standalone CLI summary.
