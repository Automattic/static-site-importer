<?php
/**
 * A share link on a product page (another site's URL that holds the product's
 * address) shares whichever product the shared template renders.
 *
 * Regression for a store import: the served `single-product.html` held the
 * share anchors without `href`, so they did nothing on every product.
 *
 * @package StaticSiteImporter
 */
require __DIR__ . '/support/site-plan-materializer-harness.inc';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

require_once __DIR__ . '/fixtures/core-html-api-attribute-stubs.php';
require_once __DIR__ . '/fixtures/core-block-parser.php';
ssi_test_require_core_block_parser( require __DIR__ . '/fixtures/wordpress-core-root.php' );
function esc_url_raw( $url ) {
	return $url; }
function wp_strip_all_tags( $text ) {
	return trim( strip_tags( $text ) ); }
function get_the_ID() {
	return $GLOBALS['share_current']; }
function wc_get_product( $id ) {
	return isset( $GLOBALS['share_catalog'][ $id ] ) ? new WC_Product( $id ) : false; }
function wp_get_attachment_image_url( $id, $size ) {
	return $id ? 'https://shop.example/uploads/' . $id . '.jpg' : false; }
class WC_Product {
	public function __construct( private int $id ) {}
	public function get_name(): string {
		return $GLOBALS['share_catalog'][ $this->id ]['name']; }
	public function get_permalink(): string {
		return 'https://shop.example/product/' . $GLOBALS['share_catalog'][ $this->id ]['slug'] . '/'; }
	public function get_image_id(): int {
		return $GLOBALS['share_catalog'][ $this->id ]['image']; }
}

$source   = 'https://source.example';
$products = array();
$files    = array( 'index.html' => '<main><h1>Home</h1></main>' );
foreach ( array(
	'soap'       => array( 'Soap & Salt', '3.50', 'Gentle bar with lavender from the garden.' ),
	'savon-dore' => array( 'Savon doré', '4.25', 'Rich golden bar with honey and oats.' ),
) as $slug => list( $name, $price, $description ) ) {
	$address = rawurlencode( $source . '/products/' . $slug );
	$title   = urlencode( $name );
	$links   = array(
		'network'   => 'http://share.example/sharer.php?u=' . $address . '&title=' . $title . '&lang=en',
		'pin'       => 'https://pins.example/create/?url=' . $address . '&media=' . rawurlencode( 'https://cdn.example/' . $slug . '.jpg/v1/fit/file.jpg' ) . '&description=' . $title,
		'message'   => 'https://chat.example/send?text=' . urlencode( 'Look at ' . $name . ': ' . $source . '/products/' . $slug ),
		'post'      => 'https://post.example/intent?url=' . $address . '&text=' . $title . '%0A',
		'mail'      => 'mailto:?subject=' . rawurlencode( $name ) . '&body=' . $address,
		// Facts with no live counterpart: the price is left out, the priced sentence reduced to the address.
		'priced'    => 'https://deals.example/add?u=' . $address . '&price=' . $price . '&quote=' . urlencode( $description ),
		'sentence'  => 'https://chat.example/send?text=' . urlencode( 'Only $' . $price . ' at ' . $source . '/products/' . $slug ),
		'itself'    => $source . '/products/' . $slug,
		'login'     => $source . '/login?return=' . $address,
		'unrelated' => 'https://other.example/page?ref=footer',
	);
	$anchors = '';
	foreach ( $links as $id => $href ) {
		$anchors .= '<p><a aria-label="' . $id . '" target="_blank" rel="noopener" href="' . htmlspecialchars( $href ) . '"><span>Go ' . $id . '</span></a></p>';
	}
	$path              = 'products/' . $slug . '/index.html';
	$files[ $path ]    = '<main><h1>' . htmlspecialchars( $name ) . '</h1><p>' . $description . '</p>' . $anchors . '</main>';
	$products[ $slug ] = array(
		'id'                   => 'product-' . $slug,
		'name'                 => $name,
		'slug'                 => $slug,
		'regular_price'        => $price,
		'description'          => $description,
		'url'                  => $source . '/products/' . $slug,
		'source_path'          => $path,
		'source_route'         => '/products/' . $slug,
		'whole_page_candidate' => 'blocks-engine/whole-page-candidate/v1',
	);
}
$plan                  = ( new ArtifactCompiler() )->compile(
	array(
		'entrypoint'           => 'index.html',
		'files'                => $files,
		'runtime_declarations' => array(
			array(
				'kind'        => 'entity_collection',
				'type'        => 'products',
				'source_path' => 'index.html',
				'payload'     => array(
					'schema'   => 'generic/products/v1',
					'entities' => array_values( $products ),
				),
			),
		),
	)
)->toArray()['source_reports']['wordpress_site_plan'];
$plan['plan_identity'] = WordPressSitePlan::planIdentity( $plan );

$claims = array();
foreach ( $products as $slug => $product ) {
	$index = array_search( $product['source_path'], array_column( $plan['pages'], 'source_path' ), true );
	$assert( false !== $index && ! empty( $plan['pages'][ $index ]['whole_page_candidates'][0] ), 'Product page ' . $slug . ' is a whole-page candidate.' );
	$claims[] = array_diff_key( $plan['pages'][ $index ]['whole_page_candidates'][0], array( 'schema' => true ) ) + array(
		'schema'               => Static_Site_Importer_Whole_Page_Handoff::SCHEMA,
		'status'               => 'committed',
		'destination_post_id'  => wp_insert_post(
			array(
				'post_type'    => 'product',
				'post_name'    => $slug,
				'post_status'  => 'publish',
				'post_content' => $product['description'],
			),
			true
		),
		'post_type'            => 'product',
		'document_destination' => 'template',
		'product_data'         => $product,
	);
}
$runtime  = new Automattic\BlocksEngine\PhpTransformer\WordPress\Runtime();
$register = static function ( array $blocks ) use ( &$register ): void {
	foreach ( $blocks as $block ) {
		if ( ! empty( $block['blockName'] ) && ! WP_Block_Type_Registry::get_instance()->is_registered( $block['blockName'] ) ) {
			WP_Block_Type_Registry::get_instance()->register( $block['blockName'], array() );
		}
		$register( $block['innerBlocks'] ?? array() );
	}
};
foreach ( array_merge( $plan['pages'], $plan['templates'], $plan['template_parts'] ) as $document ) {
	$register( $runtime->parseBlocks( $document['canonical_block_markup'] ?? '' ) );
}
$prepared = Static_Site_Importer_Site_Plan_Preparation::prepare(
	$plan,
	array(
		'slug'                        => 'share-store',
		'whole_page_provider_results' => $claims,
	)
);
$assert( 'prepared' === $prepared['status'], 'Preparation: ' . json_encode( $prepared['errors'] ?? $prepared['status'] ) );
$receipt = Static_Site_Importer_Site_Plan_Persistence::materialize_prepared( Static_Site_Importer_Site_Plan_Preparation::admit_prepared( $prepared ) );
$assert( 'completed' === $receipt['status'], 'Materialization completes: ' . json_encode( $receipt['errors'] ?? $receipt['status'] ) );

$templates = glob( $GLOBALS['ssi_plan_root'] . '/share-store/templates/single-product*.html' );
$assert( 1 === count( $templates ), 'Both products share one template: ' . implode( ', ', array_map( 'basename', $templates ) ) );
$template = (string) file_get_contents( $templates[0] );

// Render the served template for a product as WordPress does: innermost block first, through the registered filters.
Static_Site_Importer_Product_Grid_Runtime::register();
$render = static function ( array $block ) use ( &$render ): string {
	$html  = '';
	$index = 0;
	foreach ( $block['innerContent'] as $chunk ) {
		$html .= null === $chunk ? $render( $block['innerBlocks'][ $index++ ] ) : $chunk;
	}
	foreach ( $GLOBALS['ssi_plan_filters']['render_block'] as $entries ) {
		foreach ( $entries as $entry ) {
			$html = call_user_func( $entry['callback'], $html, $block );
		}
	}
	return $html;
};
$links_for = static function ( int $id ) use ( $render, $template ): array {
	$GLOBALS['share_current'] = $id;
	$tags                     = new WP_HTML_Tag_Processor( implode( '', array_map( $render, parse_blocks( $template ) ) ) );
	$links                    = array();
	while ( $tags->next_tag( 'a' ) ) {
		$links[ (string) $tags->get_attribute( 'aria-label' ) ] = $tags->get_attribute( 'href' );
	}
	return $links;
};
$GLOBALS['share_catalog'] = array(
	1 => array( 'name' => 'Soap &amp; Salt', 'slug' => 'soap', 'image' => 11 ),
	2 => array( 'name' => 'Savon doré', 'slug' => 'savon-dor%C3%A9', 'image' => 12 ),
	// Created in the shop after the import, without a picture.
	3 => array( 'name' => 'Tea? 100% $1 #new', 'slug' => 'tea', 'image' => 0 ),
);
foreach ( $GLOBALS['share_catalog'] as $id => $row ) {
	$address  = rawurlencode( 'https://shop.example/product/' . $row['slug'] . '/' );
	$title    = rawurlencode( html_entity_decode( $row['name'] ) );
	$media    = $row['image'] ? '&media=' . rawurlencode( 'https://shop.example/uploads/' . $row['image'] . '.jpg' ) : '';
	$links    = $links_for( $id );
	$expected = array(
		'network'   => 'http://share.example/sharer.php?u=' . $address . '&title=' . $title . '&lang=en',
		'pin'       => 'https://pins.example/create/?url=' . $address . $media . '&description=' . $title,
		'message'   => 'https://chat.example/send?text=Look%20at%20' . $title . '%3A%20' . $address,
		'post'      => 'https://post.example/intent?url=' . $address . '&text=' . $title . '%0A',
		'mail'      => 'mailto:?subject=' . $title . '&body=' . $address,
		'priced'    => 'https://deals.example/add?u=' . $address,
		'sentence'  => 'https://chat.example/send?text=' . $address,
		'itself'    => null,
		'login'     => null,
		'unrelated' => 'https://other.example/page?ref=footer',
	);
	foreach ( $expected as $label => $href ) {
		$assert( array_key_exists( $label, $links ) && $href === $links[ $label ], 'Product ' . $id . ', ' . $label . ' link: expected ' . var_export( $href, true ) . ', got ' . var_export( $links[ $label ] ?? null, true ) );
	}
}
$assert( null === $links_for( 404 )['network'], 'Without a product a share link does not link.' );
foreach ( array( 'source.example', 'cdn.example', 'Soap', 'Savon', 'lavender', 'honey' ) as $captured ) {
	$assert( ! str_contains( $template, $captured ), 'The template names no captured product: ' . $captured );
}

// A dynamic link block holds the same address as an attribute instead of markup.
$icon = parse_blocks( Static_Site_Importer_Product_Field_Blocks::bind_document( '<!-- wp:social-link {"url":"https://share.example/?u=' . rawurlencode( $source . '/products/soap' ) . '","service":"chain"} /-->', $products['soap'] ) )[0];
$GLOBALS['share_current'] = 2;
$icon['innerContent']     = array( '<li><a href="' . $icon['attrs']['url'] . '">Share</a></li>' );
$assert( str_contains( $render( $icon ), 'href="https://share.example/?u=' . rawurlencode( 'https://shop.example/product/savon-dor%C3%A9/' ) . '"' ), 'A social icon block shares the current product: ' . $render( $icon ) );

echo "PASS product share links follow the current product\n";
