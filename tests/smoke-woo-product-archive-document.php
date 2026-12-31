<?php
/**
 * Portable archive document identity, asset resolution, source selection and store view document smoke.
 *
 * @package StaticSiteImporter
 */

// Reuse the source-only Core bootstrap and real adopted-listing fixture.
require __DIR__ . '/smoke-woo-product-listing-archive.php';
require_once dirname( __DIR__ ) . '/includes/integrations/woocommerce/class-static-site-importer-product-grid-runtime.php';

/**
 * Imported page records, not the WooCommerce shop page setting. Store view
 * cases query their own posts through the arguments WordPress would read.
 *
 * @param array<string,mixed> $args Query arguments.
 * @return array<int,int> Matching imported post IDs.
 */
function get_posts( array $args ): array {
	if ( ! isset( $GLOBALS['ssi_document_posts'] ) ) {
		return str_repeat( 'b', 64 ) === ( $args['meta_value'] ?? '' ) ? array( 73 ) : array();
	}
	$clauses = $args['meta_query'] ?? array(
		array(
			'key'     => $args['meta_key'],
			'compare' => $args['meta_compare'],
		),
	);
	$ids     = array();
	foreach ( $GLOBALS['ssi_document_posts'] as $id => $post ) {
		$matches = $args['post_type'] === $post['type'] && in_array( $post['status'] ?? 'publish', (array) $args['post_status'], true );
		foreach ( $clauses as $clause ) {
			$matches = $matches && '' !== ( $post[ $clause['key'] ] ?? '' ) && ( 'EXISTS' === $clause['compare'] || in_array( $post[ $clause['key'] ], $clause['value'], true ) );
		}
		if ( $matches ) {
			$ids[] = $id;
		}
	}
	sort( $ids );
	return array_slice( $ids, 0, $args['posts_per_page'] );
}

/** The archive fixture has no singular queried object; store view cases do. */
function get_queried_object_id(): int {
	return $GLOBALS['ssi_queried_id'] ?? 0;
}

/** Whether the queried store view is a post of this type. */
function is_singular( string $type ): bool {
	return ( $GLOBALS['ssi_document_posts'][ get_queried_object_id() ]['type'] ?? '' ) === $type;
}

/** The active theme. */
function get_template(): string {
	return 'imported-theme';
}

/** The type of a fixture post. */
function get_post_type( int $id ): string {
	return $GLOBALS['ssi_document_posts'][ $id ]['type'] ?? '';
}

/** The public path of a fixture page. */
function get_page_uri( int $id ): string {
	return dirname( $GLOBALS['ssi_document_posts'][ $id ]['_static_site_importer_source_route'] );
}

/** Fixture metadata needs no cache. */
function update_meta_cache(): void {}

$failures   = array();
$assertions = 0;
$assert( 2 === ( $record['archive_product_count'] ?? null ), 'binding-record-counts-adopted-grid-products' );
$token                              = '{{wordpress-site-plan:asset:logo}}';
$url                                = 'https://example.test/theme/assets/logo-2.png';
$fixture                            = $plan;
$fixture['reference_tokens']        = array(
	array(
		'token'       => 'logo',
		'target_path' => 'assets/logo.png',
	),
);
// Exercise the existing resolver-enabled bootstrap contract; the real import
// regression separately covers archives created without a producer resolver.
$fixture['templates']               = array( array( 'canonical_block_markup' => '<!-- wp:image --><img src="' . $token . '"><!-- /wp:image -->' ) );
$fixture['resolution']              = array( 'theme_uri' => 'https://example.test/theme' );
$fixture['pages'][0]['source_path'] = 'large.html';
$fixture['pages'][0]['reconciliation_identity'] = str_repeat( 'b', 64 );
$fixture['pages'][0]['canonical_block_markup'] .= '<!-- wp:html --><img src="' . $token . '"><!-- /wp:html -->';
$fixture['pages'][0]['resolved_block_markup']  .= '<!-- wp:html --><img src="' . $url . '"><!-- /wp:html -->';
$fixture['pages'][1]                            = $fixture['pages'][0];
$fixture['pages'][1]['source_path']             = 'small.html';
$fixture['pages'][1]['reconciliation_identity'] = str_repeat( 'c', 64 );
$large                            = $record;
$large['source_path']             = 'large.html';
$large['archive_product_count']   = 8;
$small                            = $large;
$small['source_path']             = 'small.html';
$small['reconciliation_identity'] = str_repeat( 'd', 64 );
$small['archive_product_count']   = 2;

foreach ( array( array( $large, $small ), array( $small, $large ) ) as $ordered ) {
	$prepared    = $fixture;
	$reports     = array();
	$diagnostics = array();
	Static_Site_Importer_Site_Plan_Preparation::apply_runtime_entity_bindings( $prepared, $ordered, $reports, $diagnostics );
	$archives = array_values( array_filter( $prepared['writes'], static fn( array $write ): bool => 'templates/archive-product.html' === $write['target_path'] ) );
	$data     = $archives[0]['payload']['data'];
	$assert( 'large.html' === $archives[0]['source_path'], 'largest-listing-independent-of-order' );
	$assert( str_contains( $data, $token ) && ! str_contains( $data, 'https://example.test/' ), 'archive-assets-stay-portable-template-tokens' );
	$first = parse_blocks( $data )[0] ?? array();
	$assert( 1 === preg_match( '/^[a-f0-9]{64}$/', (string) ( $first['attrs']['metadata']['staticSiteImporterArchiveDocument'] ?? '' ) ) && ! str_contains( $data, '<!-- ssi-' ), 'archive-identity-is-first-block-metadata-not-freeform-markup' );
	$assert( $fixture['pages'][0]['resolved_block_markup'] === $prepared['pages'][0]['resolved_block_markup'] && $fixture['writes'][0] === $prepared['writes'][0], 'source-content-and-other-template-unchanged' );
}

// Equal grids choose the lexicographically first path in either order.
$small['archive_product_count'] = 8;
foreach ( array( array( $small, $large ), array( $large, $small ) ) as $ordered ) {
	$prepared    = $fixture;
	$reports     = array();
	$diagnostics = array();
	Static_Site_Importer_Site_Plan_Preparation::apply_runtime_entity_bindings( $prepared, $ordered, $reports, $diagnostics );
	$archives = array_values( array_filter( $prepared['writes'], static fn( array $write ): bool => 'templates/archive-product.html' === $write['target_path'] ) );
	$assert( 'large.html' === $archives[0]['source_path'], 'equal-grids-use-first-source-path' );
}

// A grid-only binding has no archive-specific producer markup or product count.
$grid_binding = $large;
$grid_binding['role'] = 'commerce_product_grid';
$grid_binding['search_block_markup'] = $grid_raw;
$grid_binding['replacement_block_markup'] = Static_Site_Importer_Woo_Product_Grid_Materializer::grid_block_markup( $grid );
unset( $grid_binding['archive_replacement_block_markup'], $grid_binding['archive_product_count'] );
$listing_binding = $small;
$listing_binding['archive_product_count'] = 0;
foreach ( array(
	'grid-only'            => array( array( $grid_binding ), 'large.html', str_repeat( 'b', 64 ) ),
	'listing-before-grid'  => array( array( $listing_binding, $grid_binding ), 'small.html', str_repeat( 'c', 64 ) ),
	'grid-before-listing'  => array( array( $grid_binding, $listing_binding ), 'small.html', str_repeat( 'c', 64 ) ),
) as $case => $expected ) {
	$prepared    = $fixture;
	$reports     = array();
	$diagnostics = array();
	Static_Site_Importer_Site_Plan_Preparation::apply_runtime_entity_bindings( $prepared, $expected[0], $reports, $diagnostics );
	$archives = array_values( array_filter( $prepared['writes'], static fn( array $write ): bool => 'templates/archive-product.html' === $write['target_path'] ) );
	$archive_markup = (string) ( $archives[0]['payload']['data'] ?? '' );
	$first = parse_blocks( $archive_markup )[0] ?? array();
	$assert( 1 === count( $archives ) && $expected[1] === $archives[0]['source_path'], $case . '-archive-source' );
	$assert( $expected[2] === ( $first['attrs']['metadata']['staticSiteImporterArchiveDocument'] ?? '' ), $case . '-archive-page-identity' );
	$assert( str_contains( $archive_markup, $token ) && ! str_contains( $archive_markup, 'https://example.test/' ), $case . '-archive-assets-portable' );
	if ( 'grid-only' === $case ) {
		$temp = tempnam( sys_get_temp_dir(), 'ssi-grid-archive-' );
		// Block attribute JSON permits whitespace, including in saved templates.
		$styled_archive = str_replace( '"staticSiteImporterArchiveDocument":"', '"staticSiteImporterArchiveDocument" : "', $archive_markup );
		file_put_contents( $temp, $styled_archive ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Temporary theme fixture.
		$GLOBALS['ssi_listing_theme_file'] = $temp;
		$GLOBALS['ssi_archive_shop'] = true;
		$GLOBALS['ssi_archive_taxonomy'] = false;
		Static_Site_Importer_Product_Grid_Runtime::register();
		$assert( 73 === apply_filters( 'blocks_engine_document_id', 0 ), 'grid-archive-resolves-source-page-for-page-scoped-styles' );
		unlink( $temp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Temporary fixture cleanup.
		preg_match( '/<!-- wp:woocommerce\/product-collection (\{.*?\}) -->/s', $archive_markup, $collection );
		$attrs = json_decode( $collection[1] ?? '{}', true );
		$assert( true === ( $attrs['query']['inherit'] ?? false ) && ! isset( $attrs['query']['woocommerceHandPickedProducts'] ) && 'woocommerce/product-collection/product-catalog' === ( $attrs['collection'] ?? '' ), 'grid-archive-inherits-main-query' );
		$assert( str_contains( $prepared['pages'][0]['materialized_block_markup'], $grid_binding['replacement_block_markup'] ), 'grid-source-keeps-hand-picked-page-query' );
	}
}

// Theme files never carry build-host URLs: the export search-replace rewrites
// only the database. A Media Library image keeps its token and attachment ID,
// exactly as the plan's portable template projection publishes it (#2769).
$media_url = 'https://example.test/wp-content/uploads/logo.png';
$resolver  = \Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlanResolver::class;
$image     = '<!-- wp:image --><figure class="wp-block-image"><img src="' . $token . '" alt=""/></figure><!-- /wp:image -->';
$media     = array( 'logo' => array( 'id' => 91, 'url' => $media_url ) );
$resolved  = static fn( string $markup ): string => $resolver::resolveMarkup( $markup, $resolver::references( $fixture['reference_tokens'], $fixture['resolution']['theme_uri'], $media ), $media );
// The image sits beside the grid, or inside the region a provider replaces:
// providers build replacements from the page's resolved markup.
foreach ( array( 'beside-grid', 'inside-binding' ) as $placement ) {
	$prepared = $fixture;
	$binding  = $grid_binding;
	$prepared['resolution']['attachment_resolutions'] = $media;
	if ( 'beside-grid' === $placement ) {
		$prepared['pages'][0]['canonical_block_markup'] .= $image;
	} else {
		$binding['replacement_block_markup'] .= $resolved( $image );
	}
	$prepared['pages'][0]['resolved_block_markup'] = $resolved( $prepared['pages'][0]['canonical_block_markup'] );
	$reports     = array();
	$diagnostics = array();
	Static_Site_Importer_Site_Plan_Preparation::apply_runtime_entity_bindings( $prepared, array( $binding ), $reports, $diagnostics );
	$archives       = array_values( array_filter( $prepared['writes'], static fn( array $write ): bool => 'templates/archive-product.html' === $write['target_path'] ) );
	$archive_markup = $archives[0]['payload']['data'];
	$assert( str_contains( $prepared['pages'][0]['materialized_block_markup'], $media_url ), $placement . '-page-content-holds-build-host-media-url' );
	$assert( ! str_contains( $archive_markup, 'https://example.test/' ) && str_contains( $archive_markup, 'wp-image-91' ) && str_contains( $archive_markup, $token ), $placement . '-archive-media-keeps-token-and-attachment-id', $archive_markup );
	$assert( is_string( $archives[0]['canonical_payload'] ?? null ) && $resolver::resolveWritePayload( $archives[0]['canonical_payload'], $prepared['reference_tokens'], $prepared['resolution']['theme_uri'], 'templates/archive-product.html', $media ) === $archive_markup, $placement . '-archive-write-is-its-canonical-portable-projection' );
}

$temp = tempnam( sys_get_temp_dir(), 'ssi-archive-' );
file_put_contents( $temp, $data ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Temporary theme fixture.
$GLOBALS['ssi_listing_theme_file'] = $temp;
Static_Site_Importer_Product_Grid_Runtime::register();
foreach ( array( array( true, false ), array( false, true ), array( false, false ) ) as $view ) {
	$GLOBALS['ssi_archive_shop']     = $view[0];
	$GLOBALS['ssi_archive_taxonomy'] = $view[1];
	$assert( ( $view[0] || $view[1] ? 73 : 19 ) === apply_filters( 'blocks_engine_document_id', 19 ), 'archive-identity-only-on-product-archives' );
	$assert( ( $view[0] || $view[1] ? 73 : 0 ) === apply_filters( 'blocks_engine_document_id', 0 ), 'archive-resolves-nonsingular-default' );
}
unlink( $temp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Temporary fixture cleanup.

// A store view without a captured document borrows an imported one (#3753).
// Post IDs are unique per case: a view resolves once per request.
$GLOBALS['ssi_archive_shop']     = false;
$GLOBALS['ssi_archive_taxonomy'] = false;
$post = static fn( string $type, string $route = '', bool $captured = false, string $status = 'publish' ): array => array_filter(
	array(
		'type'                                   => $type,
		'status'                                 => $status,
		'_static_site_importer_source_route'     => $route,
		'_blocks_engine_reconciliation_identity' => $captured ? str_repeat( 'a', 64 ) : '',
	)
);
// Each captured post has its own identity.
$identified      = static function ( array $posts ): array {
	foreach ( $posts as $id => &$fields ) {
		$fields['_blocks_engine_reconciliation_identity'] = isset( $fields['_blocks_engine_reconciliation_identity'] ) ? hash( 'sha256', (string) $id ) : '';
	}
	return $posts;
};
// The generated theme picks a view's styles by this identity.
$served_identity = static function ( int $queried, bool $is_cart ): string {
	$GLOBALS['ssi_queried_id']  = $queried;
	$GLOBALS['ssi_store_pages'] = array( 'cart' => $is_cart ? $queried : 0 );
	return (string) get_post_meta( apply_filters( 'blocks_engine_document_id', $queried ), '_blocks_engine_reconciliation_identity', true );
};
foreach ( array(
	// label => posts, queried ID, post whose document is served.
	'product-uses-its-source-page'                  => array( array( 101 => $post( 'page', 'catalog/widget/index.html', true ), 102 => $post( 'product', '/catalog/widget' ) ), 102, 101 ),
	'source-page-may-be-a-flat-file'                => array( array( 111 => $post( 'page', 'catalog/widget.html', true ), 112 => $post( 'product', '/catalog/widget' ) ), 112, 111 ),
	'encoded-route-names-a-decoded-source-file'     => array( array( 116 => $post( 'page', 'catalog/café/index.html', true ), 117 => $post( 'product', '/catalog/caf%C3%A9' ) ), 117, 116 ),
	'own-source-page-precedes-a-captured-product'   => array( array( 121 => $post( 'product', '', true ), 122 => $post( 'page', 'catalog/widget/index.html', true ), 123 => $post( 'product', '/catalog/widget' ) ), 123, 122 ),
	'cart-falls-back-to-a-products-source-page'     => array( array( 131 => $post( 'page', 'about/index.html', true ), 132 => $post( 'page', 'catalog/widget/index.html', true ), 133 => $post( 'product', '/catalog/widget' ), 134 => $post( 'page' ) ), 134, 132 ),
	'uncaptured-product-falls-back-to-source-page'  => array( array( 141 => $post( 'page', 'catalog/widget/index.html', true ), 142 => $post( 'product', '/catalog/widget' ), 143 => $post( 'product' ) ), 143, 141 ),
	// Unchanged behavior.
	'captured-product-keeps-its-document'           => array( array( 151 => $post( 'page', 'catalog/widget/index.html', true ), 152 => $post( 'product', '/catalog/widget', true ) ), 152, 152 ),
	'uncaptured-product-uses-first-captured'        => array( array( 161 => $post( 'product', '', true ), 162 => $post( 'product', '', true ), 163 => $post( 'product', '/products/new' ) ), 163, 161 ),
	'cart-prefers-a-captured-product'               => array( array( 171 => $post( 'page', 'catalog/widget/index.html', true ), 172 => $post( 'product', '/catalog/widget' ), 173 => $post( 'product', '', true ), 174 => $post( 'page' ) ), 174, 173 ),
	'unpublished-source-page-is-not-served'         => array( array( 181 => $post( 'page', 'catalog/widget/index.html', true, 'draft' ), 182 => $post( 'product', '/catalog/widget' ) ), 182, 182 ),
	'page-without-captured-identity-is-not-served'  => array( array( 191 => $post( 'page', 'catalog/widget/index.html' ), 192 => $post( 'product', '/catalog/widget' ) ), 192, 192 ),
	'route-prefix-names-no-page'                    => array( array( 201 => $post( 'page', 'catalog/widget-two/index.html', true ), 202 => $post( 'product', '/catalog/widget' ) ), 202, 202 ),
	'ordinary-page-keeps-its-document'              => array( array( 211 => $post( 'page', 'catalog/widget/index.html', true ), 212 => $post( 'product', '/catalog/widget' ), 213 => $post( 'page' ) ), 213, 213 ),
) as $case => list( $posts, $queried, $expected ) ) {
	$GLOBALS['ssi_document_posts'] = $identified( $posts );
	$assert( $GLOBALS['ssi_document_posts'][ $expected ]['_blocks_engine_reconciliation_identity'] === $served_identity( $queried, str_starts_with( $case, 'cart-' ) ), $case, 'expected the document of post ' . $expected );
}

// Deleting or unpublishing the captured product leaves the design with the
// other products and store pages (#4809).
$GLOBALS['ssi_store_option'] = array();
add_filter( 'pre_option', static fn( mixed $value, string $name ): mixed => 'static_site_importer_store_documents' === $name ? $GLOBALS['ssi_store_option'] : $value, 20, 2 );
add_filter(
	'pre_update_option_static_site_importer_store_documents',
	static function ( mixed $value, mixed $previous ): mixed {
		$GLOBALS['ssi_store_option'] = $value;
		return $previous; // Nothing left for Core to write to the database.
	},
	10,
	2
);
$delete   = static function ( int $id ): void {
	do_action( 'before_delete_post', $id, null );
	unset( $GLOBALS['ssi_document_posts'][ $id ] );
};
$status   = static fn( string $to ): callable => static function ( int $id ) use ( $to ): void {
	$GLOBALS['ssi_document_posts'][ $id ]['status'] = $to;
};
$sequence = 300;
foreach ( array(
	'drafted'                => array( array( $status( 'draft' ) ), 1 ),
	'private'                => array( array( $status( 'private' ) ), 1 ),
	'trashed'                => array( array( $status( 'trash' ) ), 1 ),
	'deleted'                => array( array( $delete ), 1 ),
	'trashed, then deleted'  => array( array( $status( 'trash' ), $delete ), 1 ),
	'one of several drafted' => array( array( $status( 'draft' ) ), 2 ),
	'one of several deleted' => array( array( $delete ), 2 ),
) as $case => list( $steps, $products ) ) {
	foreach ( array( 'recorded at import', 'imported before the record' ) as $import ) {
		$first    = $sequence + 1;
		$new      = $sequence + 8;
		$cart     = $sequence + 9;
		$posts    = array( $first => $post( 'product', '/shop/widget', true ) ) + ( 2 === $products ? array( $first + 1 => $post( 'product', '/shop/other', true ) ) : array() );
		$sequence += 10;

		$GLOBALS['ssi_document_posts'] = $identified( $posts + array( $new => $post( 'product' ), $cart => $post( 'page' ) ) );
		$identity                      = $GLOBALS['ssi_document_posts'][ $first ]['_blocks_engine_reconciliation_identity'];
		$GLOBALS['ssi_store_option']   = 'recorded at import' === $import ? array( get_template() => array( 'id' => $first, 'identity' => $identity, 'route' => '/shop/widget' ) ) : array();
		foreach ( $steps as $step ) {
			$step( $first );
		}
		foreach ( array( 'product' => $new, 'cart' => $cart ) as $view => $queried ) {
			$label = "captured product $case ($import): $view";
			$assert( $identity === $served_identity( $queried, 'cart' === $view ), $label . ' keeps the design' );
			$assert( '/shop/widget' === apply_filters( 'blocks_engine_served_route', null, apply_filters( 'blocks_engine_document_id', $queried ) ), $label . ' keeps the current menu section' );
		}
		$assert( '' === get_post_meta( $new, '_blocks_engine_reconciliation_identity', true ), "captured product $case ($import): the added product is not taken for a captured document" );
		// The theme marks a link current when its address is the document's; a deleted post has none.
		$linked = null;
		$ask    = static function ( string $content ) use ( &$linked, $new ): string {
			$GLOBALS['ssi_queried_id'] = $new;
			$linked                    = apply_filters( 'blocks_engine_document_id', $new );
			return $content;
		};
		add_filter( 'render_block_core/navigation-link', $ask );
		apply_filters( 'render_block_core/navigation-link', '' );
		remove_filter( 'render_block_core/navigation-link', $ask );
		$assert( isset( $GLOBALS['ssi_document_posts'][ $first ] ) ? $first === $linked : 0 === $linked, "captured product $case ($import): menu links never compare with a missing post" );
		$assert( '/shop/widget' === apply_filters( 'blocks_engine_served_route', null, $linked ), "captured product $case ($import): menu links keep the current section" );
	}
}
// The design may come from a page that a product's route names.
$GLOBALS['ssi_store_option']   = array();
$GLOBALS['ssi_document_posts'] = $identified( array( 501 => $post( 'page', 'shop/widget/index.html', true ), 502 => $post( 'product', '/shop/widget' ), 503 => $post( 'page' ) ) );
$identity                      = $GLOBALS['ssi_document_posts'][501]['_blocks_engine_reconciliation_identity'];
$delete( 502 );
$assert( $identity === $served_identity( 503, true ), 'the page a deleted product names still styles the cart' );
// A shop that was not imported records nothing.
$GLOBALS['ssi_store_option']   = array();
$GLOBALS['ssi_document_posts'] = array( 511 => $post( 'product' ) );
$delete( 511 );
$assert( array() === $GLOBALS['ssi_store_option'], 'an ordinary product leaves no record' );
unset( $GLOBALS['ssi_document_posts'], $GLOBALS['ssi_queried_id'], $GLOBALS['ssi_store_pages'] );
if ( $failures ) {
	fwrite( STDERR, implode( "\n", $failures ) . "\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- CLI diagnostic.
	exit( 1 );
}
echo "PASS: product archive document\n";
