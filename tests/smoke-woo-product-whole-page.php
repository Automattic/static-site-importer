<?php
/** Product producer row -> Woo document -> transactional source-route handoff. */
define( 'ABSPATH', dirname( __DIR__ ) . '/' );
define( 'OBJECT', 'OBJECT' );
define( 'ARRAY_A', 'ARRAY_A' );
class WP_Post {
	public function __construct( public int $ID, public string $post_status, public string $post_content, public string $post_type, public string $post_name ) {}
}
class WP_Error {
	public function __construct( public string $code = '', public string $message = '' ) {}
}
class WC_Product_Simple {
	private array $data = array();
	public function __call( $name, $args ) {
		$this->data[ $name ] = $args[0];
	}
	public function save() {
		$id = count( $GLOBALS['posts'] ) + 100;
		$GLOBALS['posts'][ $id ] = new WP_Post( $id, 'publish', $this->data['set_description'], 'product', $this->data['set_slug'] );
		return $id;
	}
}
function post_type_exists( $type ) { return 'product' === $type; }
function taxonomy_exists( $type ) { return 'product_cat' === $type; }
function sanitize_title( $text ) { return strtolower( $text ); }
function sanitize_key( $text ) { return strtolower( $text ); }
function wp_kses_post( $text ) { return $text; }
function get_page_by_path( ...$args ) { return null; }
function get_option( $key, $default = false ) { return $default; }
function get_post( $id, $output = OBJECT ) { $post = $GLOBALS['posts'][ $id ] ?? null; return ARRAY_A === $output && $post ? (array) $post : $post; }
function get_post_field( $field, $id ) { return get_post( $id )->$field; }
function get_post_type( $id ) { return get_post( $id )->post_type; }
function wp_update_post( $fields, $error = false ) { foreach ( $fields as $key => $value ) { $GLOBALS['posts'][ $fields['ID'] ]->$key = $value; } return $fields['ID']; }
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function get_post_meta( $id, $key = '', $single = false ) { $values = $GLOBALS['meta'][ $id ][ $key ] ?? array(); return $single ? ( $values[0] ?? '' ) : $values; }
function attachment_url_to_postid( $url ) { return $GLOBALS['attachment_urls'][ $url ] ?? 0; }
function metadata_exists( $type, $id, $key ) { return isset( $GLOBALS['meta'][ $id ][ $key ] ); }
function delete_post_meta( $id, $key ) { unset( $GLOBALS['meta'][ $id ][ $key ] ); return true; }
function add_post_meta( $id, $key, $value, $unique = false ) { $GLOBALS['meta'][ $id ][ $key ][] = $value; return true; }
function update_post_meta( $id, $key, $value ) { $GLOBALS['meta'][ $id ][ $key ] = array( $value ); return true; }
function wp_json_encode( $value ) { return json_encode( $value ); }
function wp_slash( $value ) { return $value; }
function wp_mkdir_p( $path ) { return mkdir( $path, 0777, true ); }
function wp_normalize_path( $path ) { return $path; }

require_once __DIR__ . '/support/plain-text-sanitizer.inc';
require_once dirname( __DIR__ ) . '/vendor/autoload.php';
require_once __DIR__ . '/fixtures/core-block-parser.php';
ssi_test_require_core_block_parser( require __DIR__ . '/fixtures/wordpress-core-root.php' );
require_once __DIR__ . '/fixtures/core-html-api-attribute-stubs.php';
require_once __DIR__ . '/fixtures/integration-modules.php';
foreach ( array( 'entity-materializer-registry', 'whole-page-handoff', 'source-route', 'site-plan-persistence', 'form-fallback-contract', 'import-report', 'diagnostic-projection', 'report-diagnostics', 'quality-gates' ) as $file ) {
	require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-' . $file . '.php';
}
$assert = static function ( bool $ok, string $message ): void {
	if ( ! $ok ) { throw new RuntimeException( $message ); }
};
$row = array(
	'id' => 'product-mug', 'name' => 'Mug', 'slug' => 'mug', 'regular_price' => '24',
	'source_path' => 'website/products/mug.html', 'source_route' => '/products/mug',
	'whole_page_candidate' => 'blocks-engine/whole-page-candidate/v1', 'description' => 'A sturdy mug.',
);
// Exercise the real producer attachment code, not a fabricated page candidate.
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WholePageCandidates;
$markup   = '<!-- wp:group --><div class="wp-block-group original-layout"><!-- wp:paragraph --><p>Original mug layout</p><!-- /wp:paragraph --></div><!-- /wp:group -->';
$pages = WholePageCandidates::attach( array( array(
	'source_path' => $row['source_path'], 'route' => array( 'path' => $row['source_route'] ),
	'reconciliation_identity' => 'page-mug', 'post_type' => 'page', 'resolved_block_markup' => $markup,
	'planned_existing_id' => 10,
) ), array( array( 'kind' => 'entity_collection', 'reconciliation_identity' => 'declaration-products', 'payload' => array( 'entities' => array( $row ) ) ) ), array() );
$manifest = Static_Site_Importer_Product_Manifest_Validator::validate(
	array(
		'schema_version' => 1,
		'products'       => array( $row ),
	)
);
$assert( empty( $manifest['errors'] ), 'Producer product validates.' );
$GLOBALS['posts'] = array( 10 => new WP_Post( 10, 'publish', $markup, 'page', 'mug' ) );
$GLOBALS['meta'] = array( 10 => array( '_static_site_importer_reconciliation_identity' => array( 'page-mug' ) ) );
$report = Static_Site_Importer_Woo_Product_Seeder::seed( $manifest, array(
	'declaration_reconciliation_identity' => 'declaration-products',
	'whole_page_documents' => Static_Site_Importer_Whole_Page_Handoff::documents( $pages ),
) );
$assert( 1 === count( $report['whole_page_results'] ?? array() ), 'Product returns a whole-page claim.' );
$id = $report['products'][0]['id'];
$assert( 'A sturdy mug.' === get_post_field( 'post_content', $id ), 'Product keeps its own description, not the page document.' );
$binding = Static_Site_Importer_Woo_Product_Seeder::binding_block_markup( array( 'entity_kind' => 'add_to_cart_form' ), array( 'id' => $id ) );
// Media resolution rebinds image URLs after the provider saved its document.
$media_pages = $pages;
$media_pages[0]['resolved_block_markup'] = str_replace( 'original-layout', 'original-layout media-bound', $markup );
$bound_markup = $media_pages[0]['resolved_block_markup'] . $binding;
$media_pages[0]['materialized_block_markup'] = $bound_markup;
$route_template = '<!-- wp:template-part {"slug":"header","area":"header"} /-->' . "\n"
	. '<!-- wp:group --><div class="wp-block-group route-frame"><!-- wp:post-content /--></div><!-- /wp:group -->' . "\n"
	. '<!-- wp:template-part {"slug":"footer","area":"footer"} /-->';
$fallback = array(
	'type' => 'unsupported_html_fallback',
	'diagnostic_code' => 'html_commerce_controls_fallback',
	'source_path' => $row['source_path'],
	'selector' => '.purchase',
	'binding' => array( 'role' => 'commerce_add_to_cart_form' ),
	'html_excerpt' => '<button>Add to cart</button>',
);
$fallback['fallback_reconciliation_identity'] = Static_Site_Importer_Form_Fallback_Contract::reconciliation_identity( $fallback );
$fallback['fallback_hash'] = Static_Site_Importer_Form_Fallback_Contract::reconciliation_hash( $fallback );
$binding_receipt = array(
	'source_path' => $row['source_path'], 'status' => 'prepared', 'replacement_block_markup' => $binding,
	'role' => 'commerce_add_to_cart_form', 'provider' => 'woocommerce',
	'reconciliation_identity' => hash( 'sha256', 'mug-cart-binding' ),
	'fallback_reconciliation_identity' => Static_Site_Importer_Form_Fallback_Contract::reconciliation_identity( $fallback ),
	'fallback_hash' => Static_Site_Importer_Form_Fallback_Contract::reconciliation_hash( $fallback ),
	'materialized_block_hash' => hash( 'sha256', $binding ),
);
$state = array(
	'resolved' => array( 'writes' => array( array( 'kind' => 'theme_template', 'target_path' => 'templates/page-mug.html', 'payload' => array( 'encoding' => 'utf8', 'data' => $route_template ) ) ) ),
	'args' => array( 'whole_page_provider_results' => $report['whole_page_results'] ),
	'ordered_pages' => $media_pages, 'diagnostics' => array(), 'source_route_aliases' => array(),
	'applied' => array( 'runtime_declarations' => array( 'entity_bindings' => array( $binding_receipt ) ) ),
	'theme_dir' => sys_get_temp_dir() . '/ssi-product-handoff-' . uniqid(),
);
// Simulate an earlier import's route file: cleanup must be journaled too.
wp_mkdir_p( $state['theme_dir'] . '/templates' );
file_put_contents( $state['theme_dir'] . '/templates/page-mug.html', $route_template );
$apply = new ReflectionMethod( Static_Site_Importer_Site_Plan_Persistence::class, 'apply_whole_page_handoffs' );
$arguments = array( &$state );
$assert( true === $apply->invokeArgs( null, $arguments ), 'Product handoff commits.' );
$hierarchy = array(
	array( 'source_path' => 'item/index.html', 'parent_source_path' => '', 'synthetic' => true ),
	array( 'source_path' => 'item/mug/index.html', 'parent_source_path' => 'item/index.html', 'synthetic' => true ),
	array( 'source_path' => 'item/mug/abc123/index.html', 'parent_source_path' => 'item/mug/index.html', 'skip_materialization' => true, 'provider_owned' => true ),
);
$hierarchy_state = array( 'ordered_pages' => $hierarchy );
$prune = new ReflectionMethod( Static_Site_Importer_Site_Plan_Persistence::class, 'skip_orphaned_synthetic_parents' );
$prune_args = array( &$hierarchy_state );
$prune->invokeArgs( null, $prune_args );
$assert( ! empty( $hierarchy_state['ordered_pages'][0]['skip_materialization'] ) && ! empty( $hierarchy_state['ordered_pages'][1]['skip_materialization'] ), 'Handoff retires synthetic ancestors with no live descendant.' );
$hierarchy_state = array( 'ordered_pages' => array(
	array( 'source_path' => 'item/index.html', 'parent_source_path' => '', 'synthetic' => true ),
	array( 'source_path' => 'item/mug/index.html', 'parent_source_path' => 'item/index.html', 'synthetic' => true ),
	array( 'source_path' => 'item/mug/catalog/index.html', 'parent_source_path' => 'item/mug/index.html' ),
) );
$prune_args = array( &$hierarchy_state );
$prune->invokeArgs( null, $prune_args );
$assert( empty( $hierarchy_state['ordered_pages'][0]['skip_materialization'] ) && empty( $hierarchy_state['ordered_pages'][1]['skip_materialization'] ), 'Synthetic ancestors remain when a live descendant exists.' );
$assert( 'A sturdy mug.' === get_post_field( 'post_content', $id ), 'Handoff leaves the product description intact.' );
$assert( 'completed' === $state['applied']['runtime_declarations']['entity_bindings'][0]['status'], 'Add-to-cart binding completes on the product that serves the page.' );
$assert( 'draft' === get_post( 10 )->post_status, 'Captured page is no longer published.' );
$assert( $id === $state['source_ids'][ $row['source_path'] ], 'Product is the page owner.' );
$assert( in_array( 'products/mug', get_post_meta( $id, Static_Site_Importer_Source_Route::META_KEY ), true ), 'Source route becomes a redirect alias.' );
$template = $state['theme_dir'] . '/templates/single-product.html';
$bound_markup = Static_Site_Importer_Product_Field_Blocks::bind_document( $bound_markup, $row );
// WooCommerce answers "Add to cart" beside the purchase form.
$assert( 1 === substr_count( file_get_contents( $template ), '<!-- wp:woocommerce/store-notices /-->' ), 'The product page has one place for WooCommerce messages.' );
$bound_markup = str_replace( '<!-- wp:woocommerce/single-product', '<!-- wp:woocommerce/store-notices /--><!-- wp:woocommerce/single-product', $bound_markup );
$expected_template = str_replace( '<!-- wp:post-content /-->', $bound_markup, $route_template );
$assert( $expected_template === file_get_contents( $template ), 'Product single template keeps header/footer parts and frame around the final page document, replacing post-content.' );
$assert( $expected_template === Static_Site_Importer_Site_Plan_Persistence::served_document( $state, $state['ordered_pages'][0] ), 'Served-document proof reads the composed template.' );
$assert( empty( $state['resolved']['writes'] ) && ! is_file( $state['theme_dir'] . '/templates/page-mug.html' ), 'Unused page-specific route template is not left in the theme or pending writes.' );
$assert( $route_template === $state['rollback']['files'][ $state['theme_dir'] . '/templates/page-mug.html' ]['content'], 'Removed route template participates in rollback.' );
// A plan can assign the page a template named after its whole route. Another
// page with the product's slug must not keep that template alive.
$assigned_case = static function ( array $others ) use ( $media_pages, $report, $route_template ): array {
	$write = static fn( string $kind, string $target, string $data ): array => array( 'kind' => $kind, 'target_path' => $target, 'payload' => array( 'encoding' => 'utf8', 'data' => $data ) );
	$page  = $media_pages[0];
	$page['slug'] = 'mug';
	$page['metadata']['post_meta']['_wp_page_template'] = 'page-products-mug';
	$assigned = array(
		'resolved' => array( 'writes' => array(
			$write( 'theme_template', 'templates/page-products-mug.html', $route_template ),
			$write( 'theme_json', 'theme.json', '{"settings":{},"customTemplates":[{"name":"page-products-mug","title":"Mug","postTypes":["page"]},{"name":"page-other","title":"Other","postTypes":["page"]}]}' ),
		) ),
		'args' => array( 'whole_page_provider_results' => $report['whole_page_results'] ),
		'ordered_pages' => array_merge( array( $page ), $others ), 'diagnostics' => array(), 'source_route_aliases' => array(),
		'applied' => array( 'runtime_declarations' => array( 'entity_bindings' => array() ) ),
		'theme_dir' => sys_get_temp_dir() . '/ssi-product-assigned-' . uniqid(),
	);
	wp_mkdir_p( $assigned['theme_dir'] . '/templates' );
	$written = Static_Site_Importer_Template_Writer::write_whole_page_template( $assigned, (int) $report['products'][0]['id'], $page['source_path'], $assigned['ordered_pages'][0] );
	return array( $written, array_column( $assigned['resolved']['writes'], 'payload', 'target_path' ) );
};
$namesake = array( 'source_path' => 'website/mug/index.html', 'slug' => 'mug', 'metadata' => array( 'post_meta' => array( '_wp_page_template' => 'default' ) ) );
list( $written, $writes ) = $assigned_case( array( $namesake ) );
$assert( is_string( $written ) && str_contains( $written, 'route-frame' ), 'The product template keeps the frame of the page\'s assigned template.' );
$assert( ! isset( $writes['templates/page-products-mug.html'] ), 'The assigned page template is dropped once its page is a product.' );
$assert( array( 'page-other' ) === array_column( json_decode( $writes['theme.json']['data'], true )['customTemplates'], 'name' ) && str_contains( $writes['theme.json']['data'], '"settings":{}' ), 'The editor no longer offers the dropped page template.' );
$sharing = array( 'source_path' => 'website/story/index.html', 'slug' => 'story', 'metadata' => array( 'post_meta' => array( '_wp_page_template' => 'page-products-mug' ) ) );
list( , $writes ) = $assigned_case( array( $sharing ) );
$assert( isset( $writes['templates/page-products-mug.html'] ) && 2 === count( json_decode( $writes['theme.json']['data'], true )['customTemplates'] ), 'A template another page uses stays.' );
$completed_binding = $state['applied']['runtime_declarations']['entity_bindings'][0];
$quality_report = Static_Site_Importer_Import_Report::from_array( array(
	'quality' => array( 'fallback_count' => 1 ),
	'diagnostics' => array( $fallback ),
	'materialization_receipt' => array( 'completed' => array(
		'runtime_declarations' => $state['applied']['runtime_declarations'],
		'files' => $state['applied']['files'],
		'materialized_pages' => array( $row['source_path'] => array( 'content_hash' => hash( 'sha256', Static_Site_Importer_Site_Plan_Persistence::served_document( $state, $state['ordered_pages'][0] ) ) ) ),
	) ),
) );
$quality = Static_Site_Importer_Quality_Gates::finalize_quality_report( $quality_report, array() );
foreach ( array(
	'completed receipt' => 'completed' === $completed_binding['status'],
	'resolved fallback' => 0 === $quality['unsupported_fallback_count'],
	'rebound fragment proof' => hash( 'sha256', $completed_binding['replacement_block_markup'] ) === $completed_binding['materialized_block_hash'],
	'persisted proof' => $completed_binding['materialized_block_hash'] === $completed_binding['persisted_fragment_hash'],
) as $case => $ok ) {
	$assert( $ok, 'Materialized whole-page product: ' . $case );
}
$assert( ! str_contains( $completed_binding['replacement_block_markup'], 'productId' ) && ! is_file( $state['theme_dir'] . '/templates/single-product-mug.html' ), 'Proof survives removal of captured product context and route-specific template.' );
foreach ( array( null, '<!-- wp:paragraph --><p>No slot</p><!-- /wp:paragraph -->', $route_template ) as $shell ) {
	$probe = $state;
	$probe['resolved']['writes'] = null === $shell ? array() : array( array( 'kind' => 'theme_template', 'target_path' => 'templates/page.html', 'payload' => array( 'encoding' => 'utf8', 'data' => $shell ) ) );
	$probe_page = $media_pages[0];
	$probe_page['product_data'] = $row;
	$expected = $route_template === $shell ? $expected_template : $bound_markup;
	$assert( $expected === Static_Site_Importer_Template_Writer::write_whole_page_template( $probe, $id, $row['source_path'], $probe_page ), 'Generic route composes its slot; missing route or slot preserves body-only fallback.' );
	$assert( null === $shell || 1 === count( $probe['resolved']['writes'] ), 'Shared generic route remains planned.' );
}
$assert( false === $state['rollback']['files'][ $template ]['exists'], 'Template participates in transactional rollback.' );
$assert( 'publish' === $state['rollback']['posts'][10]['post']['post_status'], 'Rollback retains the captured page publication state.' );
$binding = Static_Site_Importer_Woo_Product_Seeder::binding_block_markup( array( 'entity_kind' => 'add_to_cart_form' ), array( 'id' => $id ) );
$assert( str_contains( $binding, '"productId":' . $id ) && str_contains( $binding, 'woocommerce/add-to-cart-form' ), 'Bound form explicitly retains Woo product context.' );
// A page drawn once per screen size prints a message above every drawing, inside
// its main region when it has one. Nothing else in the document changes.
$notices  = '<!-- wp:woocommerce/store-notices /-->';
$purchase = '<!-- wp:woocommerce/single-product --><div class="wp-block-woocommerce-single-product"><!-- wp:woocommerce/add-to-cart-form /--></div><!-- /wp:woocommerce/single-product -->';
$box      = static fn( string $name, string $body, string $tag = 'div' ) => '<!-- wp:group {"tagName":"' . $tag . '","className":"' . $name . '"} --><' . $tag . ' class="wp-block-group ' . $name . '">' . $body . '</' . $tag . '><!-- /wp:group -->';
$drawings = $box( 'phone', $purchase ) . "\n" . $box( 'desk', $purchase );
foreach ( array(
	'main region'       => array( $box( 'shell', $box( 'top', '' ) . $box( 'body', '%s' . $box( 'frame', $drawings ), 'main' ) ) ),
	'no main region'    => array( $box( 'shell', $box( 'top', '' ) . $box( 'frame', '%s' . $drawings ) ) ),
	'top-level drawing' => array( $box( 'top', '' ) . '%s' . $drawings ),
	'one form'          => array( $box( 'details', $box( 'copy', '' ) . '%s' . $purchase ) ),
	'its own messages'  => array( $box( 'details', $notices . $purchase ) ),
	'nothing to buy'    => array( $box( 'details', '', 'main' ) ),
) as $case => $fixture ) {
	$served = Static_Site_Importer_Product_Layout::with_store_notices( str_replace( '%s', '', $fixture[0] ) );
	$assert( str_replace( '%s', $notices, $fixture[0] ) === $served, 'Store messages, ' . $case . ': ' . $served );
	$assert( $served === Static_Site_Importer_Product_Layout::with_store_notices( $served ), 'Store messages, ' . $case . ': placed once' );
}
// Data matching is independent of source platform hooks; unsupported fields survive.
foreach ( array(
	'description' => array( '<!-- wp:paragraph {"className":"copy","style":{"color":{"text":"#123456"}}} --><p>A sturdy mug.</p><!-- /wp:paragraph -->', 'wp:post-content' ),
	'gallery' => array( '<!-- wp:gallery --><figure><!-- wp:image --><figure><img src="https://example.org/mug.jpg" /></figure><!-- /wp:image --></figure><!-- /wp:gallery -->', 'woocommerce/product-image-gallery' ),
	'breadcrumb' => array( '<!-- wp:breadcrumbs {"separator":"›"} /-->', 'wp:breadcrumbs' ),
) as $case => $fixture ) {
	$data = $row + array( 'images' => array( array( 'src' => 'https://example.org/mug.jpg' ) ), 'categories' => array( 'Drinkware' ) );
	$converted = Static_Site_Importer_Product_Field_Blocks::bind_document( $fixture[0], $data );
	$assert( str_contains( $converted, $fixture[1] ), $case . ': data-backed field converts' );
	if ( 'description' === $case ) { $assert( str_contains( $converted, 'copy' ) && str_contains( $converted, '#123456' ), 'Presentation survives conversion' ); }
}
// A button around the product's photo cannot hold the live gallery's own links.
// Its box stays; a button around another picture stays a button.
$button = static fn( string $src ) => '<!-- wp:group {"className":"frame","metadata":{"blocksEngineControlBox":{"type":"button","tabindex":"-1","class":"frame","style":"width:100%"},"blocksEngineControlTagName":"button"}} --><div class="wp-block-group frame"><!-- wp:image --><figure><img src="' . $src . '" /></figure><!-- /wp:image --></div><!-- /wp:group -->';
$converted = parse_blocks( Static_Site_Importer_Product_Field_Blocks::bind_document( $button( 'https://example.org/mug.jpg' ) . $button( 'https://example.org/logo.jpg' ), $row + array( 'image' => 'https://example.org/mug.jpg' ) ) );
$assert( array( 'blocksEngineControlBox' => array( 'class' => 'frame', 'style' => 'width:100%' ) ) === $converted[0]['attrs']['metadata'] && str_contains( serialize_block( $converted[0] ), 'wp:woocommerce/product-image-gallery' ), 'The live gallery stands in the button\'s box, not in a button: ' . serialize_blocks( $converted ) );
$assert( 'button' === $converted[1]['attrs']['metadata']['blocksEngineControlTagName'], 'A button around another picture stays a button.' );
// Slides and thumbnails may repeat the complete image set, but only one
// smallest complete block becomes the live gallery; partial sets stay source.
$image = static fn( string $src ) => '<!-- wp:image --><figure><img src="' . $src . '" /></figure><!-- /wp:image -->';
$group = static fn( string $body ) => '<!-- wp:group --><div>' . $body . '</div><!-- /wp:group -->';
$front = $image( 'https://example.org/front.jpg' );
$back = $image( 'https://example.org/back.jpg' );
$slides = $group( $front . $back );
$identity_state = array(
	'plan' => array( 'assets' => array(
		array( 'source_path' => 'media/front.webp', 'target_path' => 'assets/website/media/front.webp', 'token' => 'front' ),
		array( 'source_path' => 'media/back.webp', 'target_path' => 'assets/website/media/back.webp', 'token' => 'back' ),
	) ),
	'args' => array( 'image_asset_records' => array(
		'media/front.webp' => array( 'source_urls' => array( 'https://example.org/front.jpg' ) ),
		'media/back.webp' => array( 'source_urls' => array( 'https://example.org/back.jpg' ) ),
	) ),
	'resolved' => array( 'resolution' => array( 'attachment_resolutions' => array( 'front' => array( 'id' => 42, 'url' => 'https://import.test/wp-content/uploads/2026/11/front.webp' ) ) ) ),
);
$identities = Static_Site_Importer_Product_Field_Blocks::image_identities( $identity_state );
// Real v1.33.380 capture from gist 8ad039acdce7ace3e53a0bbd710cb841.
$real = json_decode( file_get_contents( __DIR__ . '/fixtures/product-gallery-real/fixture.json' ), true );
$real_markup = file_get_contents( __DIR__ . '/fixtures/product-gallery-real/carousel.html' );
$real_state = array( 'plan' => array( 'assets' => $real['plan_assets'], 'pages' => array( array( 'entrypoint' => true, 'source_path' => 'website/index.html' ) ) ) );
foreach ( $real['attachment_sources'] as $url => $source ) {
	$attachment_id = 5000 + count( $GLOBALS['attachment_urls'] ?? array() );
	$GLOBALS['attachment_urls'][ $url ] = $attachment_id;
	update_post_meta( $attachment_id, '_static_site_importer_source_image', $source );
}
$real_identities = Static_Site_Importer_Product_Field_Blocks::image_identities( $real_state );
$real_tokens = $real_markup;
foreach ( $real['attachment_sources'] as $url => $source ) {
	foreach ( $real['plan_assets'] as $asset ) {
		if ( $real_identities[ $source ] === '/' . $asset['source_path'] ) {
			$real_tokens = str_replace( $url, '{{wordpress-site-plan:asset:' . $asset['token'] . '}}', $real_tokens );
		}
	}
}
// Model duplicate page-media attachments with their recorded source aliases,
// distinct from product-seeder attachments. Their filenames are not evidence.
foreach ( $real['attachment_sources'] as $url => $source ) {
	if ( str_contains( $url, '-bc73450fb5f2-1' ) ) {
		$attachment_id = $GLOBALS['attachment_urls'][ $url ];
		delete_post_meta( $attachment_id, '_static_site_importer_source_image' );
		update_post_meta( $attachment_id, '_static_site_importer_asset_record', array( 'source_urls' => array( $source ) ) );
	}
}
$gallery_data = $row + array( 'images' => array( array( 'src' => 'https://example.org/front.jpg' ), array( 'src' => 'https://example.org/back.jpg' ) ) );
foreach ( array(
	'slides and thumbnails' => array( $group( $slides . $slides ), 1, 2 ),
	'partial image set' => array( $front, 0, 1 ),
	'unrelated image' => array( $group( $front . $back . $image( 'https://example.org/logo.jpg' ) ), 0, 3 ),
	'nested complete set' => array( $group( $slides . $image( 'https://example.org/logo.jpg' ) ), 1, 1 ),
	'mixed rewritten resource identities' => array( $group( $image( 'https://import.test/wp-content/uploads/2026/11/front.webp' ) . $image( '{{wordpress-site-plan:asset:back}}' ) . $back ), 1, 0, $row + array( 'images' => array( array( 'src' => '/media/front.webp' ), array( 'src' => 'https://example.org/back.jpg' ) ) ) ),
	'real token-stage carousel' => array( $real_tokens, 1, 0, $real['product'], $real_identities ),
	'real imported carousel' => array( $real_markup, 1, 0, $real['product'], $real_identities ),
	'existing live gallery' => array( '<!-- wp:woocommerce/product-image-gallery /-->' . $slides, 1, 2 ),
) as $case => $fixture ) {
	$presentations = array();
	$data = $fixture[3] ?? $gallery_data;
	$converted = Static_Site_Importer_Product_Field_Blocks::bind_document( $fixture[0], $data, $presentations, $fixture[4] ?? $identities );
	$assert( $fixture[1] === substr_count( $converted, 'wp:woocommerce/product-image-gallery' ), $case . ': at most one complete gallery' );
	$assert( $fixture[2] === substr_count( $converted, '<img ' ), $case . ': only the smallest complete block is replaced' );
	$assert( $converted === Static_Site_Importer_Product_Field_Blocks::bind_document( $converted, $gallery_data ), $case . ': binding is idempotent' );
}
// Exercise preflight with token-stage markup too. The capture has no fixed
// pixel geometry, so no overlay is appropriate; a sized variant proves capture.
require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-site-plan-preparation.php';
$capture_presentations                  = new ReflectionMethod( Static_Site_Importer_Woo_Plan::class, 'capture_product_presentations' );
$real_preflight                         = $real_state;
$real_page                              = $pages[0];
$real_page['resolved_block_markup']     = $real_markup;
$real_page['materialized_block_markup'] = str_replace( 'width:100%;height:100%', 'width:600px;height:400px', $real_markup );
$real_claim = $report['whole_page_results'][0];
$real_claim['product_data'] = $real['product'];
$real_preflight['ordered_pages'] = array( $real_page );
$real_preflight['args']['whole_page_provider_results'] = array( $real_claim );
$preflight_args = array( &$real_preflight );
$capture_presentations->invokeArgs( null, $preflight_args );
$assert( ! empty( $real_preflight['args']['provider_layout_overlays'] ), 'Real carousel preflight captures supported geometry before replacement.' );

// Isolate the full WordPress persistence harness from this file's small stubs.
// Assert on disk after all canonical writes, not write_whole_page_template's return.
$real_output = array();
$real_status = 0;
exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __DIR__ . '/smoke-woo-product-real-materialization.php' ) . ' 2>&1', $real_output, $real_status );
$assert( 0 === $real_status, 'Real fixture end-to-end materialization: ' . implode( "\n", $real_output ) );

// Replaced photos are attachment-owned, not unused theme payloads. A shared
// design reference still keeps its theme copy.
foreach ( array( 'gallery only' => false, 'shared design reference' => true ) as $case => $shared ) {
	$photo_state = $identity_state;
	$photo_state['replaced_product_photo_targets'] = array( 'assets/website/media/front.webp' => true );
	$photo_state['resolved']['writes'] = array(
		array( 'kind' => 'theme_asset', 'target_path' => 'assets/website/media/front.webp', 'payload' => array( 'encoding' => 'base64', 'data' => 'photo bytes' ) ),
	);
	if ( $shared ) {
		$photo_state['resolved']['writes'][] = array( 'kind' => 'theme_template', 'target_path' => 'parts/header.html', 'payload' => array( 'encoding' => 'utf8', 'data' => '{{wordpress-site-plan:asset:front}}' ) );
	}
	Static_Site_Importer_Woo_Plan::prune_replaced_product_photos( $photo_state );
	$assert( $shared === isset( $photo_state['resolved']['writes'][0] ), $case . ': theme photo packaging follows remaining consumers' );
}
$unknown = '<!-- wp:paragraph --><p>Unbacked promotion</p><!-- /wp:paragraph -->';
$assert( $unknown === Static_Site_Importer_Product_Field_Blocks::bind_document( $unknown, $row ), 'Unbacked source stays editable source markup' );
// Table: one shared layout, a one-off outlier, only one-off layouts, and a repeated second layout.
foreach ( array( 'single-image-duplicates' => array( 'cup', 'plate' ), 'same-layout' => array( 'cup', 'plate' ), 'structural-outlier' => array( 'cup', 'plate', 'bowl' ), 'one-off-layouts' => array( 'cup', 'plate' ), 'repeated-layout' => array( 'cup', 'plate', 'bowl', 'saucer' ) ) as $case => $slugs ) {
	$outlier = 2 < count( $slugs ) || 'one-off-layouts' === $case;
	$rows = array();
	$documents = array();
	$assets = array();
	foreach ( $slugs as $index => $slug ) {
		$product = $row;
		$product['id'] = $slug;
		$product['slug'] = $slug;
		$product['name'] = ucfirst( $slug );
		$product['regular_price'] = (string) ( 27.99 + $index );
		$product['source_path'] = 'website/products/' . $slug . '.html';
		$product['source_route'] = '/products/' . $slug;
		$body = '<!-- wp:heading {"level":3,"className":"source-title"} --><h3 class="source-title">' . $product['name'] . '</h3><!-- /wp:heading -->'
			. '<!-- wp:paragraph --><p>$' . $product['regular_price'] . '</p><!-- /wp:paragraph -->';
		if ( 'single-image-duplicates' === $case ) {
			$source = 'website/media/' . $slug . '.jpg';
			$assets[] = array( 'source_path' => $source, 'token' => $slug, 'target_path' => 'assets/' . $slug . '.jpg' );
			$image = '<!-- wp:image --><figure><img src="{{wordpress-site-plan:asset:' . $slug . '}}" /></figure><!-- /wp:image -->';
			$body .= '<!-- wp:group {"className":"product-gallery-slides-item"} --><div class="product-gallery-slides-item">' . $image . '</div><!-- /wp:group -->'
				. '<!-- wp:group {"className":"product-image-zoom-duplicate"} --><div aria-hidden="true">' . $image . '</div><!-- /wp:group -->'
				. '<!-- wp:group {"className":"gallery-lightbox"} --><div>' . $image . '</div><!-- /wp:group -->';
		}
		if ( 2 <= $index || ( 'one-off-layouts' === $case && 1 === $index ) ) { $body .= '<!-- wp:paragraph --><p>Special layout</p><!-- /wp:paragraph -->'; }
		$documents[] = array( 'source_path' => $product['source_path'], 'route' => array( 'path' => $product['source_route'] ), 'reconciliation_identity' => $slug, 'post_type' => 'page', 'resolved_block_markup' => $body );
		$rows[] = $product;
	}
	$documents = WholePageCandidates::attach( $documents, array( array( 'kind' => 'entity_collection', 'reconciliation_identity' => 'declaration-products', 'payload' => array( 'entities' => $rows ) ) ), array() );
	$seeded = Static_Site_Importer_Woo_Product_Seeder::seed( array( 'products' => $rows ), array( 'declaration_reconciliation_identity' => 'declaration-products', 'whole_page_documents' => Static_Site_Importer_Whole_Page_Handoff::documents( $documents ) ) );
	if ( 'single-image-duplicates' === $case ) {
		foreach ( $seeded['whole_page_results'] as $index => &$result ) {
			$result['product_data']['images'] = array( array( 'src' => '/' . $assets[ $index ]['source_path'] ) );
		}
		unset( $result );
	}
	foreach ( $documents as $index => &$document ) {
		$document['materialized_block_markup'] = $document['resolved_block_markup'] . Static_Site_Importer_Woo_Product_Seeder::binding_block_markup( array( 'entity_kind' => 'add_to_cart_form' ), array( 'id' => $seeded['products'][ $index ]['id'] ) );
	}
	unset( $document );
	$probe = array( 'resolved' => array( 'writes' => array() ), 'args' => array( 'whole_page_provider_results' => $seeded['whole_page_results'] ), 'ordered_pages' => $documents, 'diagnostics' => array(), 'source_route_aliases' => array(), 'applied' => array( 'runtime_declarations' => array( 'entity_bindings' => array() ) ), 'theme_dir' => sys_get_temp_dir() . '/ssi-bound-' . uniqid() );
	$probe['plan']['assets'] = $assets;
	foreach ( $assets as $asset ) {
		$probe['runtime_asset_tokens'][ '{{wordpress-site-plan:asset:' . $asset['token'] . '}}' ] = 'https://example.org/' . $asset['target_path'];
	}
	$probe['resolved']['writes'][] = array( 'kind' => 'theme_scaffold', 'target_path' => 'theme.json', 'payload' => array( 'encoding' => 'utf8', 'data' => '{"version":3,"styles":{"elements":{}}}' . "\n" ) );
	$args = array( &$probe );
	$applied = $apply->invokeArgs( null, $args );
	$assert( true === $applied, $case . ': commits: ' . json_encode( $applied ) );
	$files = glob( $probe['theme_dir'] . '/templates/*.html' );
	if ( 'single-image-duplicates' === $case ) {
		$emitted = implode( '', array_map( 'file_get_contents', $files ) );
		echo 'Single-image fixture: ' . count( $files ) . ' templates, ' . substr_count( $emitted, '<img ' ) . " frozen images\n";
	}
	$assert( count( $files ) === ( $outlier ? 2 : 1 ), $case . ': template count' );
	$shared = file_get_contents( $probe['theme_dir'] . '/templates/single-product.html' );
	$assert( str_contains( $shared, 'wp:post-title' ) && str_contains( $shared, 'wp:woocommerce/product-price' ) && str_contains( $shared, 'wp:woocommerce/add-to-cart-form' ), $case . ': bound fields' );
	// WooCommerce's product-price save() is empty only with a declared product context.
	$assert( 1 === preg_match( '~<!-- wp:woocommerce/product-price \{[^}]*"isDescendentOfSingleProductTemplate":true[^}]*\} /-->~', $shared ), $case . ': price block valid in the editor' );
	$assert( ! str_contains( $shared, '$27.99' ) && ! str_contains( $shared, 'Cup' ), $case . ': no frozen fields' );
	if ( 'single-image-duplicates' === $case ) {
		$assert( (bool) preg_match( '~<div class="product-gallery-slides-item">\s*<!-- wp:woocommerce/product-image-gallery\b~', $shared ), 'Visible slide owns the bound gallery' );
		$assert( ! str_contains( $shared, '<img ' ) && ! str_contains( $shared, 'lightbox' ) && ! str_contains( $shared, 'zoom-duplicate' ), 'Product duplicates are removed by asset identity' );
	}
	$theme_json = end( $probe['resolved']['writes'] )['payload']['data'];
	if ( 4 === count( $slugs ) ) {
		$alternate = basename( (string) current( preg_grep( '~/single-product-shared-[0-9a-f]{12}\.html$~', $files ) ), '.html' );
		$assigned  = array_map( static fn( array $product ): string => (string) get_post_meta( $product['id'], '_wp_page_template', true ), $seeded['products'] );
		$assert( '' !== $alternate && array( '', '', $alternate, $alternate ) === $assigned, $case . ': repeated layout is one assigned template' );
		$assert( str_contains( $theme_json, '{"name":"' . $alternate . '","title":"Product layout 2","postTypes":["product"]}' ) && str_contains( $theme_json, '"elements":{}' ), $case . ': layout registered in theme.json' );
	} else {
		$assert( ! $outlier || is_file( $probe['theme_dir'] . '/templates/single-product-' . end( $slugs ) . '.html' ), $case . ': outlier retains its template' );
		$assert( ! str_contains( $theme_json, 'customTemplates' ), $case . ': no custom template registered' );
	}
	foreach ( $files as $file ) { unlink( $file ); }
	rmdir( $probe['theme_dir'] . '/templates' );
	rmdir( $probe['theme_dir'] );
}
// The default single-product template serves every other product, including
// catalog-only products with no captured page. A one-off layout that still
// names its own product (an unbound photo alt or share link) must not become
// it, or another product renders that product's photo and description.
foreach ( array( 'leaking layout first' => array( true, false ), 'every layout leaks' => array( true, true ) ) as $case => $leaks ) {
	$rows      = array();
	$documents = array();
	foreach ( array( 'field-boots' => 'Field Boots', 'work-gloves' => 'Work Gloves' ) as $slug => $name ) {
		$leak    = $leaks[ count( $rows ) ];
		$product = array_merge( $row, array( 'id' => $slug, 'slug' => $slug, 'name' => $name, 'description' => 'Catalog copy for ' . $slug . '.', 'source_path' => 'website/product-page/' . $slug . '/index.html', 'source_route' => '/product-page/' . $slug ) );
		$body    = '<!-- wp:heading {"level":1} --><h1 class="wp-block-heading">' . $name . '</h1><!-- /wp:heading -->'
			. '<!-- wp:paragraph --><p>' . $slug . ' layout</p><!-- /wp:paragraph -->';
		if ( $leak ) {
			// Running copy that names the product has no product field to bind.
			$body .= '<!-- wp:paragraph --><p>Why crews choose ' . $name . ' (' . $slug . ')</p><!-- /wp:paragraph -->';
		}
		$documents[] = array( 'source_path' => $product['source_path'], 'route' => array( 'path' => $product['source_route'] ), 'reconciliation_identity' => $slug, 'post_type' => 'page', 'resolved_block_markup' => $body );
		$rows[]      = $product;
	}
	// A catalog-only product has no captured page; it renders through single-product.
	$rows[]    = array_merge( $row, array( 'id' => 'clear-goggles', 'slug' => 'clear-goggles', 'name' => 'Clear Goggles', 'source_path' => 'website/shop/index.html', 'source_route' => '/products/clear-goggles' ) );
	unset( $rows[2]['whole_page_candidate'] );
	$documents = WholePageCandidates::attach( $documents, array( array( 'kind' => 'entity_collection', 'reconciliation_identity' => 'declaration-products', 'payload' => array( 'entities' => $rows ) ) ), array() );
	$seeded    = Static_Site_Importer_Woo_Product_Seeder::seed( array( 'products' => $rows ), array( 'declaration_reconciliation_identity' => 'declaration-products', 'whole_page_documents' => Static_Site_Importer_Whole_Page_Handoff::documents( $documents ) ) );
	$assert( 2 === count( $seeded['whole_page_results'] ), $case . ': only captured product pages hand off' );
	$probe = array( 'resolved' => array( 'writes' => array() ), 'args' => array( 'whole_page_provider_results' => $seeded['whole_page_results'] ), 'ordered_pages' => $documents, 'diagnostics' => array(), 'source_route_aliases' => array(), 'applied' => array( 'runtime_declarations' => array( 'entity_bindings' => array() ) ), 'theme_dir' => sys_get_temp_dir() . '/ssi-neutral-' . uniqid() );
	$args  = array( &$probe );
	$assert( true === $apply->invokeArgs( null, $args ), $case . ': commits' );
	$default = $probe['theme_dir'] . '/templates/single-product.html';
	$assert( is_file( $probe['theme_dir'] . '/templates/single-product-field-boots.html' ), $case . ': layout naming its product keeps its own template' );
	if ( $leaks[1] ) {
		$assert( ! is_file( $default ), $case . ': no product-specific layout becomes the default template' );
		$assert( is_file( $probe['theme_dir'] . '/templates/single-product-work-gloves.html' ), $case . ': every leaking layout keeps its own template' );
	} else {
		$shared = (string) file_get_contents( $default );
		$assert( str_contains( $shared, 'work-gloves layout' ) && str_contains( $shared, 'wp:post-title' ), $case . ': product-neutral layout becomes the default template' );
		$assert( ! str_contains( $shared, 'Field Boots' ) && ! str_contains( $shared, 'field-boots' ), $case . ': default template carries no other product content' );
	}
	foreach ( glob( $probe['theme_dir'] . '/templates/*.html' ) as $file ) { unlink( $file ); }
	rmdir( $probe['theme_dir'] . '/templates' );
	rmdir( $probe['theme_dir'] );
}
// Captured product pages that share one design bind every product field, so
// the layout itself becomes the product-neutral default template. The photo is
// a different rendition of the catalog image, recognized by the product name
// as its alt text; the description is split across list items with bullets;
// a section is labelled with the product name; share links embed the product's
// own URL and name. A catalog-only product renders through the same default.
// A third page renders the same design in another capture geometry without the
// share control; the default serves it too. A fourth page adds a section of
// its own, so it keeps its per-product override.
$neutral_rows      = array();
$neutral_documents = array();
foreach ( array(
	'field-boots' => array( 'Field Boots', '12.50', array( 'Leather upper', 'Steel toe cap', 'Padded collar' ), '' ),
	'work-gloves' => array( 'Work Gloves', '4.20', array( 'Nitrile palm', 'Knitted cuff' ), '' ),
	'hard-hat'    => array( 'Hard Hat', '9.00', array( 'Vented shell' ), 'variant' ),
	'hi-vis-vest' => array( 'Hi Vis Vest', '6.75', array( 'Reflective tape' ), 'own-section' ),
) as $slug => list( $name, $price, $features, $kind ) ) {
	$url   = 'https://shop.example/product-page/' . $slug;
	$items = '';
	foreach ( $features as $feature ) {
		$items .= '<!-- wp:group {"tagName":"li","className":"feature"} --><li class="wp-block-group feature"><!-- wp:paragraph --><p><mark class="copy">' . $feature . '</mark></p><!-- /wp:paragraph --></li><!-- /wp:group -->';
	}
	$body = '<!-- wp:group {"tagName":"section","className":"product-detail","metadata":{"name":"' . $name . '"}} --><section class="wp-block-group product-detail">'
		. ( 'variant' === $kind ? '<!-- wp:group {"className":"media-frame media-frame-geometry-2"} --><div class="wp-block-group media-frame media-frame-geometry-2">' : '<!-- wp:group {"className":"media-frame"} --><div class="wp-block-group media-frame">' )
		. '<!-- wp:group {"className":"photo-crop"} --><div class="wp-block-group photo-crop"><!-- wp:image {"className":"photo"} --><figure class="wp-block-image photo"><img src="https://example.org/media/' . $slug . '-crop-545.avif" alt="' . $name . '" style="object-fit:cover;width:545px;height:385px"/></figure><!-- /wp:image --></div><!-- /wp:group -->'
		. '<!-- wp:group {"className":"zoom-button"} --><div class="wp-block-group zoom-button"><!-- wp:image --><figure class="wp-block-image"><img src="https://example.org/media/zoom.svg" alt=""/></figure><!-- /wp:image --></div><!-- /wp:group -->'
		. '</div><!-- /wp:group -->'
		. '<!-- wp:heading {"level":1} --><h1 class="wp-block-heading">' . $name . '</h1><!-- /wp:heading -->'
		. '<!-- wp:paragraph --><p>&pound;' . $price . '</p><!-- /wp:paragraph -->'
		. '<!-- wp:group {"className":"details"} --><div class="wp-block-group details"><!-- wp:group {"className":"spacer"} --><div class="wp-block-group spacer"></div><!-- /wp:group -->'
		. '<!-- wp:group {"tagName":"ul","className":"feature-list"} --><ul class="wp-block-group feature-list">' . $items . '</ul><!-- /wp:group --></div><!-- /wp:group -->'
		. ( 'variant' === $kind ? '' : '<!-- wp:paragraph {"className":"share"} --><p class="share"><a href="https://share.example/sharer?u=' . rawurlencode( $url ) . '&amp;title=' . urlencode( $name ) . '" target="_blank"><img src="https://example.org/media/share.svg" alt=""/></a></p><!-- /wp:paragraph -->' )
		. ( 'own-section' === $kind ? '<!-- wp:heading --><h2 class="wp-block-heading">Sizing guide</h2><!-- /wp:heading -->' : '' )
		. '</section><!-- /wp:group -->';
	$neutral_rows[]      = array_merge( $row, array( 'id' => $slug, 'slug' => $slug, 'name' => $name, 'regular_price' => $price, 'url' => $url, 'description' => '• ' . implode( ' • ', $features ), 'source_path' => 'website/product-page/' . $slug . '/index.html', 'source_route' => '/product-page/' . $slug ) );
	$neutral_documents[] = array( 'source_path' => 'website/product-page/' . $slug . '/index.html', 'route' => array( 'path' => '/product-page/' . $slug ), 'reconciliation_identity' => $slug, 'post_type' => 'page', 'resolved_block_markup' => $body );
}
$neutral_rows[] = array_merge( $row, array( 'id' => 'clear-goggles', 'slug' => 'clear-goggles', 'name' => 'Clear Goggles', 'source_path' => 'website/shop/index.html', 'source_route' => '/products/clear-goggles' ) );
unset( $neutral_rows[4]['whole_page_candidate'] );
$neutral_documents = WholePageCandidates::attach( $neutral_documents, array( array( 'kind' => 'entity_collection', 'reconciliation_identity' => 'declaration-products', 'payload' => array( 'entities' => $neutral_rows ) ) ), array() );
$neutral_seeded    = Static_Site_Importer_Woo_Product_Seeder::seed( array( 'products' => $neutral_rows ), array( 'declaration_reconciliation_identity' => 'declaration-products', 'whole_page_documents' => Static_Site_Importer_Whole_Page_Handoff::documents( $neutral_documents ) ) );
$assert( 4 === count( $neutral_seeded['whole_page_results'] ), 'shared design: captured product pages hand off' );
// The catalog photo is the seeded attachment, not the page's cropped rendition.
foreach ( $neutral_seeded['whole_page_results'] as &$result ) {
	$photo                  = 'https://example.org/media/' . $result['product_data']['slug'] . '.webp';
	$result['product_data'] += array( 'image' => $photo, 'image_alt' => $result['product_data']['name'], 'images' => array( array( 'src' => $photo, 'alt' => $result['product_data']['name'] ) ) );
}
unset( $result );
$probe = array( 'resolved' => array( 'writes' => array() ), 'args' => array( 'whole_page_provider_results' => $neutral_seeded['whole_page_results'] ), 'ordered_pages' => $neutral_documents, 'diagnostics' => array(), 'source_route_aliases' => array(), 'applied' => array( 'runtime_declarations' => array( 'entity_bindings' => array() ) ), 'theme_dir' => sys_get_temp_dir() . '/ssi-shared-design-' . uniqid() );
$args  = array( &$probe );
$assert( true === $apply->invokeArgs( null, $args ), 'shared design: commits' );
$default = $probe['theme_dir'] . '/templates/single-product.html';
$assert( is_file( $default ), 'shared design: the captured product layout becomes the default single-product template' );
$shared = (string) file_get_contents( $default );
foreach ( array( 'wp:post-title', 'wp:woocommerce/product-price', 'wp:woocommerce/product-image-gallery', 'wp:post-content', 'media-frame', 'zoom.svg', 'share.svg', 'feature-list' ) as $needle ) {
	$assert( str_contains( $shared, $needle ), 'shared design: default template keeps the source layout with bound fields: ' . $needle );
}
foreach ( array( 'Field Boots', 'Field+Boots', 'field-boots', 'Leather upper', 'crop-545', 'Work Gloves', 'work-gloves', 'Nitrile palm' ) as $needle ) {
	$assert( ! str_contains( $shared, $needle ), 'shared design: default template carries no product content: ' . $needle );
}
$written = array_map( 'basename', glob( $probe['theme_dir'] . '/templates/*.html' ) );
sort( $written );
$assert( array( 'single-product-hi-vis-vest.html', 'single-product.html' ) === $written, 'shared design: only the page with a section of its own keeps an override: ' . implode( ', ', $written ) );
foreach ( glob( $probe['theme_dir'] . '/templates/*.html' ) as $file ) { unlink( $file ); }
rmdir( $probe['theme_dir'] . '/templates' );
rmdir( $probe['theme_dir'] );
unset( $row['whole_page_candidate'] );
$row['slug'] = 'translated-mug';
$row['description'] = 'Normal description';
$normal = Static_Site_Importer_Woo_Product_Seeder::seed( array( 'products' => array( $row ) ) );
$assert( empty( $normal['whole_page_results'] ), 'No candidate: no handoff.' );
$assert( 'Normal description' === get_post_field( 'post_content', $normal['products'][0]['id'] ), 'No candidate: existing description behavior unchanged.' );
unlink( $state['theme_dir'] . '/templates/single-product-mug.html' );
unlink( $template );
rmdir( dirname( $template ) );
rmdir( $state['theme_dir'] );
echo "PASS Woo product producer whole-page handoff\n";
