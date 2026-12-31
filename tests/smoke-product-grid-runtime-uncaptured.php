<?php
/**
 * Uncaptured catalog products reuse source card layout, not source product data.
 *
 * @package StaticSiteImporter
 */

// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fwrite, WordPress.Files.FileName, Universal.Files.SeparateFunctionsFromOO, WordPress.NamingConventions.ValidFunctionName.FunctionNameInvalid, Squiz.Commenting.FunctionComment.MissingParamTag, Generic.CodeAnalysis.UnusedFunctionParameter -- Standalone CLI smoke with WordPress/WooCommerce API stubs.
define( 'ABSPATH', dirname( __DIR__ ) . '/' );
$wp_root     = require __DIR__ . '/fixtures/wordpress-core-root.php';
$wp_includes = $wp_root . '/wp-includes/';
if ( ! is_readable( $wp_includes . 'html-api/class-wp-html-tag-processor.php' ) ) {
	fwrite( STDERR, "FAIL: WordPress Core is unavailable. Set STATIC_SITE_IMPORTER_WP_ROOT.\n" );
	exit( 1 );
}
foreach ( array( 'plugin.php', 'compat.php', 'compat-utf8.php', 'utf8.php', 'l10n.php', 'formatting.php', 'kses.php', 'class-wp-token-map.php', 'html-api/html5-named-character-references.php', 'html-api/class-wp-html-attribute-token.php', 'html-api/class-wp-html-span.php', 'html-api/class-wp-html-text-replacement.php', 'html-api/class-wp-html-decoder.php', 'html-api/class-wp-html-tag-processor.php' ) as $wp_file ) {
	// Older Core trees have no separate UTF-8 helper files.
	if ( in_array( $wp_file, array( 'utf8.php', 'compat-utf8.php' ), true ) && ! is_readable( $wp_includes . $wp_file ) ) {
		continue;
	}
	require_once $wp_includes . $wp_file;
}
require_once __DIR__ . '/fixtures/core-block-parser.php';
ssi_test_require_core_block_parser( dirname( $wp_includes ) );
require_once __DIR__ . '/fixtures/core-charset.php';
/** Core diagnostic stub. */
function _doing_it_wrong(): void {}
/** Core filter callback. */
function __return_true(): bool {
	return true;
}
/** The shop's imported products. */
function get_posts( array $args ): array {
	return '_static_site_importer_source_route' === $args['meta_key'] ? $GLOBALS['ssi_test_imported_products'] : array();
}
/** Stored options. */
function get_option( string $name, mixed $fallback = false ): mixed {
	return $GLOBALS['ssi_test_options'][ $name ] ?? $fallback;
}
/** The active theme. */
function get_template(): string {
	return 'imported-theme';
}
/** Core charset stub. */
function is_utf8_charset(): bool {
	return true;
}
/** Minimal URL protocol allowlist. */
function wp_allowed_protocols(): array {
	return array( 'http', 'https' );
}
/** Core JSON wrapper stub. */
function wp_json_encode( mixed $value ): string|false {
	return json_encode( $value ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Core encoding wrapper fixture.
}
/** Minimal catalog product. */
class WC_Product {
	/** Product fixture id. */
	public function __construct( private int $id ) {}
	/** Catalog id. */
	public function get_id(): int {
		return $this->id;
	}
	/** Catalog name includes characters that must stay text. */
	public function get_name(): string {
		return 11 === $this->id ? 'Alpha & Item' : 'Beta <Item> & "New"';
	}
	/** Catalog price. */
	public function get_price(): string {
		return 11 === $this->id ? '1234.50' : '2345.75';
	}
	/** Product link. */
	public function get_permalink(): string {
		return 11 === $this->id ? '/products/alpha/' : '/products/beta/';
	}
	/** Featured image, or no image. */
	public function get_image_id(): int {
		return $GLOBALS['card_photo'] ?? ( in_array( $this->id, array( 13, 14 ), true ) ? 0 : $this->id * 10 );
	}
	/** Gallery ordered after the featured image. */
	public function get_gallery_image_ids(): array {
		return 13 === $this->id ? array() : array( $this->id * 10 + 1 );
	}
}
/** Current loop id. */
function get_the_ID(): int {
	return $GLOBALS['ssi_current_product'];
}
/** Catalog lookup. */
function wc_get_product( int $id ): WC_Product {
	return new WC_Product( $id );
}
/** Matching-size attachment fixture. */
function wp_get_attachment_image_src( int $id, mixed $size ): array {
	return array( '/images/beta-' . $id . '.jpg', 320, 240, true );
}
/** Responsive attachment fixture. */
function wp_get_attachment_image_srcset( int $id, mixed $size ): string|false {
	return 141 === $id ? false : '/images/beta-' . $id . '.jpg 320w';
}
/** Responsive sizes fixture. */
function wp_get_attachment_image_sizes( int $id, mixed $size ): string {
	return '(max-width: 320px) 100vw, 320px';
}
/** Attachment alt fixture. */
function get_post_meta( int $id, string $key, bool $single ): string {
	return '_static_site_importer_source_image' === $key ? ( $GLOBALS['ssi_test_source_images'][ $id ] ?? '' ) : 'Beta image ' . $id;
}
/** Woo placeholder fixture. */
function wc_placeholder_img_src(): string {
	return '/images/placeholder.png';
}
// phpcs:disable Generic.Files.OneObjectStructurePerFile -- Minimal Core post fixture alongside the catalog stub.
/** Seeded post fixture. */
class WP_Post {
	/** Post identity. */
	public function __construct( public int $ID, public string $post_type = 'product' ) {} // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Core property name.
}
/** Seeded product resolution. */
function get_page_by_path( string $slug, mixed $output, string $type ): ?WP_Post {
	return new WP_Post(
		array(
			'alpha' => 11,
			'beta'  => 12,
		)[ $slug ] ?? 13
	);
}
/** Render globally registered dynamic card fixtures and structural wrappers. */
function ssi_render_fixture( array $block ): string {
	if ( isset( $GLOBALS['ssi_dynamic_cards'][ $block['blockName'] ] ) ) {
		return $GLOBALS['ssi_dynamic_cards'][ $block['blockName'] ];
	}
	$output = '';
	$index  = 0;
	foreach ( $block['innerContent'] as $chunk ) {
		$output .= null === $chunk ? ssi_render_fixture( $block['innerBlocks'][ $index++ ] ) : $chunk;
	}
	return $output;
}
add_filter( 'pre_render_block', static fn( mixed $content, array $block ): string => ssi_render_fixture( $block ), 10, 2 );
if ( ! defined( 'OBJECT' ) ) {
	define( 'OBJECT', 'OBJECT' );
}
require_once dirname( __DIR__ ) . '/includes/integrations/woocommerce/class-static-site-importer-woo-product-grid-materializer.php';

$content = '<article class="card"><a href="/products/alpha/" title="Alpha &amp; Item"><span>Alpha &amp; Item</span></a><img src="/images/alpha.jpg" srcset="/images/alpha.jpg 320w" sizes="320px" alt="Alpha image" width="320" height="240"><img src="/images/alpha-gallery.jpg" alt="Alpha gallery"></article>';
$markup  = '<!-- wp:html -->' . $content . '<!-- /wp:html -->';
$node    = parse_blocks( $markup )[0];
$method  = new ReflectionMethod( Static_Site_Importer_Woo_Product_Grid_Materializer::class, 'fill_slot' );
$args    = array(
	&$node,
	array(),
	array(
		'id'   => 'card',
		'role' => 'field',
	),
	array( 11 => array( 'card' => array( 'markup' => $markup ) ) ),
);
$method->invokeArgs( null, $args );
$slot     = $node['attrs']['metadata'][ Static_Site_Importer_Product_Grid_Runtime::SLOT_KEY ];
$failures = array();
$assert   = static function ( bool $condition, string $label ) use ( &$failures ): void {
	if ( ! $condition ) {
		$failures[] = 'FAIL: ' . $label;
	}
};
$assert( 11 === $slot['template']['product_id'], 'materializer records actual template product' );
$assert( '/images/alpha.jpg' === $slot['template']['images'][0]['src'] && 'Alpha & Item' === $slot['template']['name'], 'marker stores source values' );
// The editor asks for the slot as the page prints it for each other product.
/** Post lookup: 40 is a page, 41 a product the user may not read. */
function get_post( int $id ): ?WP_Post {
	return 99 === $id ? null : new WP_Post( $id, 40 === $id ? 'page' : 'product' );
}
/** Capability stub. */
function current_user_can( string $capability, int $id = 0 ): bool {
	return 'read_post' === $capability && 41 !== $id;
}
/** Loop setup stub. */
function setup_postdata( WP_Post $item ): void {
	$GLOBALS['ssi_current_product'] = $item->ID;
}
/** Loop reset stub. */
function wp_reset_postdata(): void {
	$GLOBALS['ssi_current_product'] = 11;
}
/** Request stub. */
class WP_REST_Request extends ArrayObject {}
$asked   = static fn( int $product ): array => array( 'block' => serialize_block( $node ), 'product' => $product );
$fill    = array( Static_Site_Importer_Product_Grid_Runtime::class, 'render_slot' );
add_filter( 'pre_render_block', $fill, 20, 2 );
$printed = Static_Site_Importer_Product_Grid_Runtime::preview_slots( new WP_REST_Request( array( 'items' => array_map( $asked, array( 12, 40, 41, 99, 14 ) ) ) ) );
remove_filter( 'pre_render_block', $fill, 20 );
$assert( array( false, true, true, true, false ) === array_map( 'is_null', $printed ), 'only products the user may read are printed' );
$assert( str_contains( (string) $printed[0], '/products/beta/' ) && str_contains( (string) $printed[0], '/images/beta-120.jpg' ) && str_contains( (string) $printed[4], '/images/beta-141.jpg' ), 'each slot is printed for its own product' );
$assert( 11 === get_the_ID(), 'the loop is reset' );
// The template need not be the first captured product in the catalog.
$later_markup = str_replace( array( 'Alpha', 'alpha' ), array( 'Later', 'later' ), $markup );
$card_method  = new ReflectionMethod( Static_Site_Importer_Woo_Product_Grid_Materializer::class, 'card_markup' );
$later_card   = $card_method->invoke(
	null,
	array(
		'item_template' => array(
			'block_markup' => $later_markup,
			'slots'        => array(
				array(
					'id'   => 'card',
					'role' => 'field',
					'path' => array(),
				),
			),
		),
	),
	array(
		11 => array( 'card' => array( 'markup' => $markup ) ),
		12 => array( 'card' => array( 'markup' => $later_markup ) ),
	)
);
$later_node   = parse_blocks( $later_card )[0];
$assert( 12 === $later_node['attrs']['metadata'][ Static_Site_Importer_Product_Grid_Runtime::SLOT_KEY ]['template']['product_id'], 'template identity is not the first captured product' );
$GLOBALS['ssi_current_product'] = 12;
$output                         = Static_Site_Importer_Product_Grid_Runtime::render_slot( $content, $node );
$assert( ! str_contains( strtolower( $output ), 'alpha' ), 'no template product leakage' );
$assert( str_contains( $output, '/products/beta/' ) && str_contains( $output, '/images/beta-120.jpg' ) && str_contains( $output, '/images/beta-121.jpg' ), 'current permalink, featured image and ordered gallery' );
$assert( str_contains( $output, 'Beta &lt;Item&gt; &amp;' ) && ! str_contains( $output, '<Item>' ), 'current name stays text, not markup' );
$assert( str_contains( $output, 'class="card"' ) && str_contains( $output, 'Beta image 120' ), 'source layout retained and alt replaced' );
$GLOBALS['ssi_current_product'] = 13;
$output                         = Static_Site_Importer_Product_Grid_Runtime::render_slot( $content, $node );
$assert( 2 === substr_count( $output, '/images/placeholder.png' ) && ! str_contains( $output, 'srcset=' ) && ! str_contains( $output, 'sizes=' ), 'imageless product gets placeholder without stale responsive attributes' );
$assert( ! str_contains( strtolower( $output ), 'alpha' ), 'placeholder card has no template values' );
$GLOBALS['ssi_current_product'] = 14;
$output                         = Static_Site_Importer_Product_Grid_Runtime::render_slot( $content, $node );
$assert( str_contains( $output, '/images/beta-141.jpg' ) && str_contains( $output, '/images/placeholder.png' ) && ! str_contains( $output, 'srcset=' ), 'gallery-only product uses gallery first, single URL clears source srcset' );
$node['attrs']['metadata'][ Static_Site_Importer_Product_Grid_Runtime::SLOT_KEY ]['optional'] = true;
$assert( '' === Static_Site_Importer_Product_Grid_Runtime::render_slot( $content, $node ), 'uncaptured optional slot remains empty' );
// Two independently registered dynamic cards share layout, not data or names.
$dynamic_alpha                  = '<article class="blocks-engine-source-card"><a href="https://store.example/products/alpha/"><img src="/images/alpha.jpg"><span>Alpha &amp; Item</span><b>$1,234.50</b><small>12 payments of $102.88</small></a></article>';
$dynamic_beta                   = str_replace( array( 'alpha', 'Alpha &amp; Item', '$1,234.50', '$102.88' ), array( 'beta', 'Captured Beta', '$2,345.75', '$195.48' ), $dynamic_alpha );
$GLOBALS['ssi_dynamic_cards']   = array(
	'neutral/list-one' => $dynamic_alpha,
	'neutral/list-two' => $dynamic_beta,
);
$make_grid                      = static function ( string $name, string $slug, string $slot_id ): array {
	$card = '<!-- wp:neutral/' . $name . ' /-->';
	return array(
		'item_template' => array(
			'block_markup' => $card,
			'slots'        => array(
				array(
					'id'   => $slot_id,
					'role' => 'field',
					'path' => array(),
				),
			),
		),
		'items'         => array(
			array(
				'product' => $slug,
				'slots'   => array( $slot_id => array( 'markup' => $card ) ),
			),
		),
		'bindings'      => array( array( 'search_block_markup' => '<!-- wp:group --><div><!-- wp:neutral/' . $name . ' /--></div><!-- /wp:group -->' ) ),
	);
};
$own_grid                       = $make_grid( 'list-one', 'alpha', 'card' );
$other_grid                     = $make_grid( 'list-two', 'beta', 'other-card' );
$own_grid['captured_grids']     = array( $other_grid, $make_grid( 'list-two', 'alpha', 'other-card' ) );
$archive                        = Static_Site_Importer_Woo_Product_Grid_Materializer::inherited_grid_block_markup( $own_grid );
$archive_card                   = parse_blocks( $archive )[0]['innerBlocks'][0]['innerBlocks'][0];
$GLOBALS['ssi_current_product'] = 12;
$assert( Static_Site_Importer_Product_Grid_Runtime::render_slot( $dynamic_alpha, $archive_card ) === $dynamic_beta, 'other listing captured card renders exact source markup' );
$GLOBALS['ssi_current_product'] = 11;
$assert( Static_Site_Importer_Product_Grid_Runtime::render_slot( $dynamic_alpha, $archive_card ) === $dynamic_alpha, 'own captured card unchanged' );
$GLOBALS['ssi_current_product'] = 14;
$output                         = Static_Site_Importer_Product_Grid_Runtime::render_slot( $dynamic_alpha, $archive_card );
$assert( str_contains( $output, 'href="/products/beta/"' ) && ! str_contains( $output, 'store.example' ), 'dynamic uncaptured permalink comes from rendered template' );
$assert( str_contains( $output, '$2,345.75' ) && ! str_contains( $output, '$1,234.50' ), 'dynamic uncaptured price preserves source format' );
$assert( str_contains( $output, '12 payments of $102.88' ), 'derived instalment text remains untouched' );
// A card whose markup carries a class the archive's own cards never render
// would be unstyled on the archive, so it is not pooled.
$GLOBALS['ssi_dynamic_cards']['neutral/list-three'] = str_replace( 'blocks-engine-source-card', 'blocks-engine-source-card blocks-engine-source-badge', $dynamic_beta );
$unstyled                       = $own_grid;
$unstyled['captured_grids']     = array( $make_grid( 'list-three', 'beta', 'other-card' ) );
$unstyled_card                  = parse_blocks( Static_Site_Importer_Woo_Product_Grid_Materializer::inherited_grid_block_markup( $unstyled ) )[0]['innerBlocks'][0]['innerBlocks'][0];
$GLOBALS['ssi_current_product'] = 12;
$assert( ! str_contains( Static_Site_Importer_Product_Grid_Runtime::render_slot( $dynamic_alpha, $unstyled_card ), 'blocks-engine-source-badge' ), 'card with classes absent from the archive cards is not pooled' );
// The other listing's template card is on sale (an extra badge), but this
// product's own captured card renders only classes the archive already styles.
$sale_listing            = $make_grid( 'list-three', 'gamma', 'other-card' );
$sale_listing['items'][] = array(
	'product' => 'beta',
	'slots'   => array( 'other-card' => array( 'markup' => '<!-- wp:neutral/list-two /-->' ) ),
);
$mixed                   = $own_grid;
$mixed['captured_grids'] = array( $sale_listing );
$mixed_card              = parse_blocks( Static_Site_Importer_Woo_Product_Grid_Materializer::inherited_grid_block_markup( $mixed ) )[0]['innerBlocks'][0]['innerBlocks'][0];
$assert( Static_Site_Importer_Product_Grid_Runtime::render_slot( $dynamic_alpha, $mixed_card ) === $dynamic_beta, 'styled card pooled from a listing whose template card differs' );
$price_method = method_exists( Static_Site_Importer_Product_Grid_Runtime::class, 'replace_price_figure' ) ? new ReflectionMethod( Static_Site_Importer_Product_Grid_Runtime::class, 'replace_price_figure' ) : null;
$assert( null !== $price_method && '2.345,75 €' === $price_method->invoke( null, '1.234,50 €', '1234.50', '2345.75' ), 'decimal comma and trailing currency preserved' );
// An owner's design edit to a template slot shows for every product, on markup
// captured per product and on slots the live product fills by itself.
$plan_text  = static fn( string $text, string $own = '' ): string => '<!-- wp:paragraph {"className":"note' . $own . '"} --><p class="note' . $own . '" style="line-height:1">' . $text . '</p><!-- /wp:paragraph -->';
$edit_cases = array(
	'captured text' => array( $plan_text( 'First' ), $plan_text( 'Second', ' wide' ), 'Second', true ),
	'live price'    => array( $plan_text( '1234.50 each' ), $plan_text( '2345.75 each' ), '2345.75 each', false ),
);
foreach ( $edit_cases as $case => list( $first, $second, $expected_text, $keeps_copies ) ) {
	$edit_node = parse_blocks( $first )[0];
	$edit_args = array(
		&$edit_node,
		array(),
		array( 'id' => 'note', 'role' => 'field' ),
		array( 11 => array( 'note' => array( 'markup' => $first ) ), 12 => array( 'note' => array( 'markup' => $second ) ) ),
		'<div>Alpha &amp; Item 1234.50</div>',
		'Alpha & Item',
		11,
	);
	$method->invokeArgs( null, $edit_args );
	$edit_slot = $edit_node['attrs']['metadata'][ Static_Site_Importer_Product_Grid_Runtime::SLOT_KEY ];
	$GLOBALS['ssi_current_product'] = 12;
	$unedited = Static_Site_Importer_Product_Grid_Runtime::render_slot( $edit_node['innerHTML'], $edit_node );
	$assert( parse_blocks( $second )[0]['innerHTML'] === $unedited, $case . ': unedited slot prints the source markup: ' . $unedited );
	$edited                        = $edit_node;
	$edited['attrs']['className'] .= ' owner-class';
	$edited['attrs']['textColor']  = 'accent';
	$edited['innerContent']        = array( str_replace( array( 'class="note', 'line-height:1' ), array( 'class="has-accent-color owner-class note', 'line-height:1;font-size:31px;margin-top:13px' ), $edit_node['innerHTML'] ) );
	$edited['innerHTML']           = $edited['innerContent'][0];
	foreach ( array( 11 => wp_strip_all_tags( $first ), 12 => $expected_text ) as $product_id => $text ) {
		$GLOBALS['ssi_current_product'] = $product_id;
		$printed = Static_Site_Importer_Product_Grid_Runtime::render_slot( $edited['innerHTML'], $edited );
		$tags    = new WP_HTML_Tag_Processor( $printed );
		$tags->next_tag();
		$assert( $tags->has_class( 'owner-class' ) && $tags->has_class( 'has-accent-color' ) && $tags->has_class( 'note' ) && str_contains( (string) $tags->get_attribute( 'style' ), 'font-size:31px' ) && str_contains( (string) $tags->get_attribute( 'style' ), 'margin-top:13px' ), $case . ': owner edit shows for product ' . $product_id . ': ' . $printed );
		$assert( wp_strip_all_tags( $printed ) === $text, $case . ': product ' . $product_id . ' keeps its own text: ' . $printed );
		$assert( ! $keeps_copies || 11 === $product_id || $tags->has_class( 'wide' ), $case . ': captured block keeps its own class: ' . $printed );
	}
	$assert( $keeps_copies === ( array() !== $edit_slot['values'] ), $case . ': only text the live product cannot supply is stored' );
}
// A picture the owner replaces in a template slot shows for every product that
// showed the same one (a card's icon), and leaves a product's own picture alone.
$plan_photo = static fn( string $src, string $text ): string => '<!-- wp:group --><div class="wp-block-group"><!-- wp:image {"className":"icon"} --><figure class="wp-block-image icon"><img src="' . $src . '" alt=""/></figure><!-- /wp:image --><!-- wp:paragraph --><p>' . $text . '</p><!-- /wp:paragraph --></div><!-- /wp:group -->';
$photo_node = parse_blocks( $plan_photo( '/images/icon.svg', 'First' ) )[0];
$photo_args = array(
	&$photo_node,
	array(),
	array( 'id' => 'badge', 'role' => 'field' ),
	array(
		11 => array( 'badge' => array( 'markup' => $plan_photo( '/images/icon.svg', 'First' ) ) ),
		12 => array( 'badge' => array( 'markup' => $plan_photo( '/images/icon.svg', 'Second' ) ) ),
		13 => array( 'badge' => array( 'markup' => $plan_photo( '/images/own.jpg', 'Third' ) ) ),
	),
);
$method->invokeArgs( null, $photo_args );
$photo_edit = $photo_node;
$replaced   = parse_blocks( '<!-- wp:image {"id":77,"sizeSlug":"full","className":"icon"} --><figure class="wp-block-image size-full icon"><img src="/images/new.png" alt="New icon" class="wp-image-77"/></figure><!-- /wp:image -->' )[0];
$photo_edit['innerBlocks'][0] = $replaced;
foreach ( array( 11 => array( 'First', true ), 12 => array( 'Second', true ), 13 => array( 'Third', false ) ) as $product_id => list( $text, $follows ) ) {
	$GLOBALS['ssi_current_product'] = $product_id;
	$unedited                       = Static_Site_Importer_Product_Grid_Runtime::render_slot( '', $photo_node );
	$assert( str_contains( $unedited, $follows ? 'src="/images/icon.svg"' : 'src="/images/own.jpg"' ), 'unedited picture stays for product ' . $product_id . ': ' . $unedited );
	$printed = Static_Site_Importer_Product_Grid_Runtime::render_slot( '', $photo_edit );
	$assert( str_contains( $printed, '<p>' . $text . '</p>' ), 'product ' . $product_id . ' keeps its text beside a replaced picture: ' . $printed );
	$assert( $follows === ( str_contains( $printed, 'src="/images/new.png"' ) && str_contains( $printed, 'alt="New icon"' ) && ! str_contains( $printed, 'icon.svg' ) ), 'replaced picture for product ' . $product_id . ': ' . $printed );
	$assert( $follows || ( str_contains( $printed, 'src="/images/own.jpg" alt=""' ) && ! str_contains( $printed, 'wp-image-77' ) ), 'own picture stays for product ' . $product_id . ': ' . $printed );
}
// Exercise the public collection binding, not just the field mapper.
require_once dirname( __DIR__ ) . '/includes/integrations/woocommerce/class-static-site-importer-woo-product-seeder.php';
foreach ( array( 'wrapper', 'image', 'native' ) as $crop_source ) {
	$image_attrs = 'native' === $crop_source ? ' {"className":"card-photo","aspectRatio":"1.3/1","scale":"cover"}' : ' {"className":"card-photo"}';
	$ratio_style = 'image' === $crop_source ? 'aspect-ratio:1.3/1;' : '';
	$link_style  = 'wrapper' === $crop_source ? ' style="aspect-ratio:1.3/1;overflow:hidden"' : '';
	$image       = '<!-- wp:image' . $image_attrs . ' --><figure><a class="card-image-link"' . $link_style . '><img class="card-photo" src="/portrait.jpg" width="780" height="975" style="' . $ratio_style . 'width:100%;height:100%;object-fit:cover"></a></figure><!-- /wp:image -->';
	$card        = '<!-- wp:group --><article>' . $image . '<!-- wp:heading {"level":3} --><h3>Alpha</h3><!-- /wp:heading --><!-- wp:paragraph --><p>39 €</p><!-- /wp:paragraph --></article><!-- /wp:group -->';
	$grid        = array(
		'source_path'   => 'index.html',
		'selector'      => '.cards',
		'bindings'      => array( array( 'search_block_markup' => '<!-- wp:group --><div class="cards" style="display:grid">' . $card . '</div><!-- /wp:group -->' ) ),
		'items'         => array_map( static fn( string $slug ): array => array( 'product' => $slug ), array( 'alpha', 'beta', 'gamma', 'delta' ) ),
		'item_template' => array(
			'block_markup' => $card,
			'slots'        => array(
				array( 'id' => 'image', 'role' => 'image', 'path' => array( 0 ) ),
				array( 'id' => 'name', 'role' => 'name', 'path' => array( 1 ) ),
				array( 'id' => 'price', 'role' => 'price', 'path' => array( 2 ) ),
			),
		),
	);
	$output      = Static_Site_Importer_Woo_Product_Grid_Materializer::binding_block_markup( $grid, array( 'status' => 'mapped' ) );
	$loop_image  = parse_blocks( $output )[0]['innerBlocks'][0]['innerBlocks'][0]['innerBlocks'][0]['innerBlocks'][0] ?? array();
	$assert( 'woocommerce/product-image' === ( $loop_image['blockName'] ?? '' ), $crop_source . ': collection card uses loop image' );
	$attrs = $loop_image['attrs'] ?? array();
	$assert( '1.3/1' === ( $attrs['aspectRatio'] ?? '' ) && 'cover' === ( $attrs['scale'] ?? '' ), $crop_source . ': source crop survives portrait replacement' );
	$assert( true === ( $attrs['isLink'] ?? false ) && true === ( $attrs['isDescendentOfQueryLoop'] ?? false ) && 'card-photo ssi-item-template-card' === ( $attrs['className'] ?? '' ), $crop_source . ': linked image retains class and loop context' );
	$assert( ! str_contains( $output, 'product-image-gallery' ) && ! str_contains( $output, 'woocommerce-product-gallery__trigger' ), $crop_source . ': no single-product gallery or zoom trigger' );
	$single = Static_Site_Importer_Product_Field_Blocks::field( parse_blocks( $image )[0], 'image' );
	$assert( 'woocommerce/product-image-gallery' === $single['blockName'], 'single-product gallery mapping unchanged' );
}
// A card that fills its frame names the one shape the source cut its photos to.
/** Attachment sizes fixture. */
function wp_get_attachment_metadata( int $id ): array {
	return array( 'sizes' => $GLOBALS['card_photo_sizes'] ?? array() ); }
$GLOBALS['card_photo'] = 31;
foreach ( array(
	'one shape'    => array( array( 'ssi-source-275x275' => array( 275, 275 ), 'ssi-source-560x561' => array( 560, 561 ), 'medium' => array( 300, 200 ), 'ssi-source-498' => array( 498, 495 ) ), '275/275' ),
	'two shapes'   => array( array( 'ssi-source-275x275' => array( 275, 275 ), 'ssi-source-400x200' => array( 400, 200 ) ), null ),
	'no cut files' => array( array( 'medium' => array( 300, 200 ) ), null ),
) as $case => list( $photo_files, $expected_shape ) ) {
	$GLOBALS['card_photo_sizes'] = array_map( static fn( array $sides ): array => array( 'width' => $sides[0], 'height' => $sides[1] ), $photo_files );

	$cut_card = parse_blocks( Static_Site_Importer_Woo_Product_Grid_Materializer::binding_block_markup( $grid, array( 'status' => 'mapped' ) ) )[0]['innerBlocks'][0]['innerBlocks'][0]['innerBlocks'][0]['innerBlocks'][0]['attrs'] ?? array();
	$assert( 'cover' === ( $cut_card['scale'] ?? '' ) && ( $cut_card['metadata']['staticSiteImporterFieldPresentation']['photoShape'] ?? null ) === $expected_shape, 'cut card photo, ' . $case . ' ' . json_encode( $cut_card ) );
}
// The card repeats which file the source shows by device: its size, for every product.
$GLOBALS['card_photo_sizes'] = array();
foreach ( array(
	275 => 'card',
	560 => 'phone',
) as $side => $name ) {
	$GLOBALS['card_photo_sizes'][ "ssi-source-{$side}x{$side}" ] = array(
		'file'       => $name . '-1.jpg',
		'width'      => $side,
		'height'     => $side,
		'ssi-source' => 'assets/' . $name . '.jpg',
	);
}
$phone_choice = array(
	array(
		'media' => '(max-width:320px)',
		'size'  => '560x560',
	),
);
foreach ( array(
	'its phone file' => array( 'https://shop.test/theme/assets/phone.jpg', $phone_choice ),
	'another photo'  => array( 'https://shop.test/theme/assets/telephone.jpg', null ),
	'several files'  => array( 'https://shop.test/theme/assets/phone.jpg 1x, https://shop.test/theme/assets/card.jpg 2x', null ),
) as $case => list( $srcset, $expected ) ) {
	$selection   = '{"metadata":{"blocksEngineImageSelection":{"sources":[{"media":"(max-width:320px)","srcset":"' . $srcset . '"}]}}}';
	$device_grid = $grid;
	$device_grid['items'][1]['slots']['image']['markup'] = '<!-- wp:image ' . $selection . ' --><figure class="wp-block-image"><img src="/card.jpg"/></figure><!-- /wp:image -->';

	$device_card = parse_blocks( Static_Site_Importer_Woo_Product_Grid_Materializer::binding_block_markup( $device_grid, array( 'status' => 'mapped' ) ) )[0]['innerBlocks'][0]['innerBlocks'][0]['innerBlocks'][0]['innerBlocks'][0]['attrs']['metadata']['staticSiteImporterFieldPresentation'] ?? array();
	$assert( '275/275' === ( $device_card['photoShape'] ?? '' ) && ( $device_card['photoDevices'] ?? null ) === $expected, 'card photo by device, ' . $case . ' ' . json_encode( $device_card ) );
}
unset( $GLOBALS['card_photo'] );
// Card images padded to one canvas keep that shape when WooCommerce draws the
// product's own, differently shaped image. Images of different shapes, a single
// card, and an image with its own height state no shared shape.
foreach ( array(
	'one canvas'           => array( array( array( 500, 500 ), array( 500, 500 ), array( 300, 300 ) ), 'auto', '1/1' ),
	'one landscape canvas' => array( array( array( 800, 600 ), array( 400, 300 ), array( 301, 226 ) ), 'auto', '4/3' ),
	'mixed shapes'         => array( array( array( 500, 500 ), array( 600, 500 ) ), 'auto', null ),
	'single card'          => array( array( array( 500, 500 ) ), 'auto', null ),
	'authored height'      => array( array( array( 500, 500 ), array( 500, 500 ) ), '200px', null ),
) as $case => list( $sizes, $css_height, $expected_ratio ) ) {
	$captured = array();
	foreach ( $sizes as $position => list( $image_width, $image_height ) ) {
		$captured[] = '<!-- wp:image {"width":"100%","metadata":{"blocksEngineIntrinsicSize":{"width":' . $image_width . ',"height":' . $image_height . '}}} --><figure class="wp-block-image"><img src="/card-' . $position . '.jpg" style="width:100%;height:' . $css_height . '"></figure><!-- /wp:image -->';
	}
	$canvas_card = '<!-- wp:group --><article>' . $captured[0] . '<!-- wp:heading {"level":3} --><h3>Alpha</h3><!-- /wp:heading --></article><!-- /wp:group -->';
	$canvas_grid = array(
		'source_path'   => 'index.html',
		'selector'      => '.cards',
		'bindings'      => array( array( 'search_block_markup' => '<!-- wp:group --><div class="cards">' . $canvas_card . '</div><!-- /wp:group -->' ) ),
		'items'         => array_map(
			static fn( string $slug, string $markup ): array => array(
				'product' => $slug,
				'slots'   => array( 'image' => array( 'markup' => $markup ) ),
			),
			array_slice( array( 'alpha', 'beta', 'gamma' ), 0, count( $captured ) ),
			$captured
		),
		'item_template' => array(
			'block_markup' => $canvas_card,
			'slots'        => array(
				array( 'id' => 'image', 'role' => 'image', 'path' => array( 0 ) ),
				array( 'id' => 'name', 'role' => 'name', 'path' => array( 1 ) ),
			),
		),
	);
	$canvas_attrs = parse_blocks( Static_Site_Importer_Woo_Product_Grid_Materializer::binding_block_markup( $canvas_grid, array( 'status' => 'mapped' ) ) )[0]['innerBlocks'][0]['innerBlocks'][0]['innerBlocks'][0]['innerBlocks'][0]['attrs'] ?? array();
	$assert( true === ( $canvas_attrs['isDescendentOfQueryLoop'] ?? null ) && ( $canvas_attrs['aspectRatio'] ?? null ) === $expected_ratio && ( $canvas_attrs['scale'] ?? null ) === ( null === $expected_ratio ? null : 'contain' ), 'card image shape, ' . $case );
}
// A card whose root already links to the product keeps one anchor: its loop
// image must not render a second, nested link.
$linked_card = '<!-- wp:group {"tagName":"a"} --><a class="item" href="/products/alpha/"><!-- wp:group --><div class="img"><!-- wp:image --><figure><img src="/a.jpg"></figure><!-- /wp:image --></div><!-- /wp:group --><!-- wp:heading {"level":3} --><h3>Alpha</h3><!-- /wp:heading --></a><!-- /wp:group -->';
$linked_grid = array(
	'source_path'   => 'index.html',
	'selector'      => '.items',
	'bindings'      => array( array( 'search_block_markup' => '<!-- wp:group --><div class="items">' . $linked_card . '</div><!-- /wp:group -->' ) ),
	'items'         => array( array( 'product' => 'alpha' ), array( 'product' => 'beta' ) ),
	'item_template' => array(
		'block_markup' => $linked_card,
		'slots'        => array(
			array( 'id' => 'image', 'role' => 'image', 'path' => array( 0, 0 ) ),
			array( 'id' => 'name', 'role' => 'name', 'path' => array( 1 ) ),
		),
	),
);
$linked_item = parse_blocks( Static_Site_Importer_Woo_Product_Grid_Materializer::binding_block_markup( $linked_grid, array( 'status' => 'mapped' ) ) )[0]['innerBlocks'][0]['innerBlocks'][0]['innerBlocks'][0] ?? array();
$linked_img  = $linked_item['innerBlocks'][0]['innerBlocks'][0] ?? array();
$assert( str_starts_with( (string) ( $linked_item['innerContent'][0] ?? '' ), '<a class="item"' ), 'linked card keeps its source anchor' );
$assert( 'woocommerce/product-image' === ( $linked_img['blockName'] ?? '' ) && false === ( $linked_img['attrs']['isLink'] ?? null ), 'loop image inside a linked card does not link again' );
// A price styled inside a styled paragraph keeps its own type: the paragraph stays its box, and the live block prints the engine marker the stylesheet addresses.
$marker       = 'blocks-engine-richtext-0a1b2c3d4e5f-0';
$marked_price = '<!-- wp:paragraph {"className":"cost large-type","style":{"spacing":{"margin":{"top":"0"}}}} --><p class="cost large-type" style="margin-top:0"><mark class="now" style="font-weight:700;--blocks-engine-richtext-marker:' . $marker . '">$36.00</mark></p><!-- /wp:paragraph -->';
$marked_bound = Static_Site_Importer_Product_Field_Blocks::bind_document( $marked_price, array( 'price' => '36.00' ) );
$marked_block = parse_blocks( $marked_bound )[0];
$live_price   = $marked_block['innerBlocks'][0] ?? array();
$assert( 'core/group' === $marked_block['blockName'] && 'cost large-type' === $marked_block['attrs']['className'] && str_contains( $marked_block['innerHTML'], '<div class="wp-block-group cost large-type" style="margin-top:0"></div>' ), 'The paragraph stays the price box: ' . $marked_bound );
$assert( 'woocommerce/product-price' === ( $live_price['blockName'] ?? '' ) && 'now' === ( $live_price['attrs']['className'] ?? '' ) && true === ( $live_price['attrs']['isDescendentOfSingleProductTemplate'] ?? false ), 'The live price holds only the inline element classes: ' . $marked_bound );
$assert( $marked_bound === Static_Site_Importer_Product_Field_Blocks::bind_document( $marked_bound, array( 'price' => '36.00' ) ), 'A boxed price binding is idempotent' );
$printed = Static_Site_Importer_Product_Grid_Runtime::render_slot( '<div class="now wp-block-woocommerce-product-price">$36.00</div>', $live_price );
$assert( str_contains( $printed, 'data-blocks-engine-richtext-marker="' . $marker . '"' ), 'The live price prints the marker: ' . $printed );
$live_price['attrs']['metadata']['staticSiteImporterTextMarker'] = 'x" onclick="y';
$assert( ! str_contains( Static_Site_Importer_Product_Grid_Runtime::render_slot( '<div>$36.00</div>', $live_price ), 'data-' ), 'Only an engine marker is printed' );
// The engine writes `1` for a marker no rule names; the price's own classes then carry its type, so it must not share the paragraph's element.
$idle_bound = Static_Site_Importer_Product_Field_Blocks::bind_document( str_replace( $marker, '1', $marked_price ), array( 'price' => '36.00' ) );
$idle_block = parse_blocks( $idle_bound )[0];
$idle_price = $idle_block['innerBlocks'][0] ?? array();
$assert( 'core/group' === $idle_block['blockName'] && 'cost large-type' === $idle_block['attrs']['className'] && 'now' === ( $idle_price['attrs']['className'] ?? '' ), 'A price with an idle marker keeps its own element: ' . $idle_bound );
$assert( ! isset( $idle_price['attrs']['metadata'] ) && ! str_contains( Static_Site_Importer_Product_Grid_Runtime::render_slot( '<div class="now">$36.00</div>', $idle_price ), 'data-' ), 'An idle marker is not printed: ' . $idle_bound );
$assert( $idle_bound === Static_Site_Importer_Product_Field_Blocks::bind_document( $idle_bound, array( 'price' => '36.00' ) ), 'An idle boxed price binding is idempotent' );
$aligned = Static_Site_Importer_Product_Field_Blocks::bind_document( str_replace( '{"className"', '{"align":"center","className"', $marked_price ), array( 'price' => '36.00' ) );
$assert( 'woocommerce/product-price' === parse_blocks( $aligned )[0]['blockName'], 'Paragraph-only text settings stay on the price block' );

// A locale-formatted card price (euro sign first, decimal comma) lives in a styled
// inline element inside an unstyled carrier paragraph. The live price keeps
// that element's typography; a non-price number in the card stays literal.
$price_span   = '<span data-v-96b9e5e1="" class="text-lg font-bold leading-[27px] sm:text-[22px] text-pickled-bluewood">€ 15,00</span>';
$locale_card  = '<!-- wp:group --><div class="wp-block-group card"><!-- wp:heading {"level":3} --><h3 class="wp-block-heading">Aretes colgantes de mariposa dorados</h3><!-- /wp:heading --><!-- wp:paragraph {"className":"reviews"} --><p class="reviews">15 opiniones</p><!-- /wp:paragraph --><!-- wp:group {"className":"mt-auto flex flex-col"} --><div class="wp-block-group mt-auto flex flex-col"><!-- wp:paragraph {"className":"blocks-engine-inline-layout-carrier"} --><p class="blocks-engine-inline-layout-carrier">' . $price_span . '</p><!-- /wp:paragraph --></div><!-- /wp:group --></div><!-- /wp:group -->';
$locale_grid  = array(
	'source_path'   => 'website/index.html',
	'selector'      => '.grid',
	'bindings'      => array( array( 'search_block_markup' => '<!-- wp:group --><div class="grid">' . $locale_card . '</div><!-- /wp:group -->' ) ),
	'items'         => array( array( 'product' => 'aretes-colgantes-de-mariposa-dorados' ) ),
	'item_template' => array(
		'block_markup' => $locale_card,
		'slots'        => array(
			array(
				'id'   => 'name',
				'role' => 'name',
				'path' => array( 0 ),
			),
			array(
				'id'   => 'price',
				'role' => 'price',
				'path' => array( 2, 0 ),
			),
		),
	),
);
$locale_item  = parse_blocks( Static_Site_Importer_Woo_Product_Grid_Materializer::binding_block_markup( $locale_grid, array( 'status' => 'mapped' ) ) )[0]['innerBlocks'][0]['innerBlocks'][0]['innerBlocks'][0] ?? array();
$locale_price = $locale_item['innerBlocks'][2]['innerBlocks'][0] ?? array();
$assert( 'woocommerce/product-price' === ( $locale_price['blockName'] ?? '' ) && true === ( $locale_price['attrs']['isDescendentOfQueryLoop'] ?? null ), 'locale card price binds to the live product price' );
$assert( 'blocks-engine-inline-layout-carrier text-lg font-bold leading-[27px] sm:text-[22px] text-pickled-bluewood' === ( $locale_price['attrs']['className'] ?? '' ), 'live price keeps the source price element typography: ' . ( $locale_price['attrs']['className'] ?? '' ) );
$assert( 'core/paragraph' === ( $locale_item['innerBlocks'][1]['blockName'] ?? '' ) && str_contains( (string) ( $locale_item['innerBlocks'][1]['innerHTML'] ?? '' ), '15 opiniones' ), 'non-price numeric text stays a literal paragraph' );
if ( $failures ) {
	fwrite( STDERR, implode( "\n", $failures ) . "\n" );
	exit( 1 );
}

// Zoom would cover the product photo and take its click from the larger view.
// A shop with no imported product keeps WooCommerce's own setting.
Static_Site_Importer_Product_Grid_Runtime::register();
// WooCommerce's gallery block does this when it renders.
add_filter( 'woocommerce_single_product_zoom_enabled', '__return_true' );
// The setting outlives the imported products themselves.
$store_record = array( 'static_site_importer_store_documents' => array( 'imported-theme' => array( 'id' => 11, 'identity' => str_repeat( 'a', 64 ), 'route' => '/products/alpha' ) ) );
foreach ( array( array( array( 7 ), array(), false ), array( array(), $store_record, false ), array( array(), array(), true ) ) as list( $imported, $options, $zoom ) ) {
	$GLOBALS['ssi_test_imported_products'] = $imported;
	$GLOBALS['ssi_test_options']           = $options;
	if ( apply_filters( 'woocommerce_single_product_zoom_enabled', true ) !== $zoom ) {
		fwrite( STDERR, 'FAIL: hover zoom with imported products ' . wp_json_encode( $imported ) . ".\n" );
		exit( 1 );
	}
}

// A drawing that stands in for a missing photo has no larger view to open. One
// real photo, or a picture the owner chose, brings the gallery back.
$gallery = '<div class="wp-block-woocommerce-product-image-gallery"><a href="/images/beta-120.svg"><img src="/images/beta-120.svg"></a></div>';
$drawing = 'website/assets/materialized-svg/inline-svg-0a1b.svg';
foreach ( array(
	'only drawings'          => array( 12, array( 120 => $drawing, 121 => $drawing ), true ),
	'a drawing and a photo'  => array( 12, array( 120 => $drawing, 121 => 'website/media/mug.jpg' ), false ),
	'an owner\'s own picture' => array( 12, array( 121 => $drawing ), false ),
	'no picture'             => array( 13, array(), false ),
) as $case => list( $id, $sources, $rests ) ) {
	$GLOBALS['ssi_current_product']    = $id;
	$GLOBALS['ssi_test_source_images'] = $sources;
	$rendered                          = apply_filters( 'render_block_woocommerce/product-image-gallery', $gallery, array( 'attrs' => array() ) );
	if ( ( $rests ? str_replace( '<div ', '<div inert ', $gallery ) : $gallery ) !== $rendered ) {
		fwrite( STDERR, "FAIL: gallery of a product with {$case}: {$rendered}\n" );
		exit( 1 );
	}
}

echo "OK: product grid runtime uncaptured smoke passed.\n";
