<?php
/**
 * Table-driven captured product presentation ownership regression.
 *
 * @package StaticSiteImporter
 */
define( 'ABSPATH', dirname( __DIR__ ) . '/' );
/** Standalone WordPress filter contract. */
function apply_filters( $hook, $value, ...$args ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed, Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Core API.
	foreach ( $GLOBALS['ssi_filters'][ $hook ] ?? array() as $callback ) {
		$value = $callback( $value, ...$args );
	}
	return $value;
}
function add_filter( $hook, $callback, $priority = 10, $accepted_args = 1 ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Core signature.
	$GLOBALS['ssi_filters'][ $hook ][] = $callback;
}
function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Core signature.
	$GLOBALS['ssi_filters'][ $hook ][] = $callback;
}
function esc_html( $text ) {
	return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
}
function get_post_type( $id ) {
	return $GLOBALS['ssi_post_types'][ $id ] ?? false;
}
/** Standalone URL sanitization contract: like core, a reference without a scheme gains http://. */
function esc_url_raw( $url ) {
	return preg_match( '#^(?:[a-z][a-z0-9+.-]*:|/|\#|\?)#i', (string) $url ) ? (string) $url : 'http://' . $url;
}
/** Standalone block serialization contract. */
function wp_json_encode( $value ) {
	return json_encode( $value ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Core stub.
}
require_once __DIR__ . '/fixtures/core-block-parser.php';
ssi_test_require_core_block_parser( require __DIR__ . '/fixtures/wordpress-core-root.php' );
require_once ABSPATH . 'includes/integrations/woocommerce/class-static-site-importer-woo-product-seeder.php';
require_once ABSPATH . 'includes/integrations/woocommerce/class-static-site-importer-product-field-blocks.php';
require_once ABSPATH . 'includes/class-static-site-importer-stylesheet-materializer.php';
require_once ABSPATH . 'includes/class-static-site-importer-site-plan-persistence.php';
$fixture = json_decode( file_get_contents( __DIR__ . '/fixtures/product-presentation/captured.json' ), true );
require_once ABSPATH . 'includes/class-static-site-importer-entity-materializer-registry.php';
require_once dirname( __DIR__ ) . '/includes/integrations/load.php';
$binding = array(
	'source_path'           => $fixture['source_path'],
	'search_block_markup'   => '<!-- wp:html --><form>Captured purchase controls</form><!-- /wp:html -->',
	'occurrence'            => 1,
	'role'                  => 'commerce_add_to_cart_form',
	'product_form_fallback' => $fixture,
);
$product = array(
	'slug'     => 'stickers',
	'bindings' => array( $binding ),
);
$records = Static_Site_Importer_Entity_Materializer_Registry::block_bindings(
	array(
		'entities' => array(
			'catalog' => array(
				'adapter'  => Static_Site_Importer_Woo_Product_Seeder::adapter(),
				'manifest' => array( 'products' => array( $product ) ),
			),
		),
	),
	array(
		'catalog' => array(
			'products' => array(
				array(
					'slug'   => 'stickers',
					'id'     => 42,
					'status' => 'created',
				),
			),
		),
	)
);
$markup  = $records[0]['replacement_block_markup'];
$capture = $records[0]['product_presentation'];
if ( $capture !== Static_Site_Importer_Product_Presentation::capture( $fixture ) ) {
	throw new RuntimeException( 'Binding receipt lost captured presentation.' );
}
$writes = Static_Site_Importer_Stylesheet_Materializer::stylesheet_writes( '/theme', 'Captured', '', array(), array(), array( $capture ) );
unset( $writes['/theme/style.css'] ); // The theme header; product rules are in their own stylesheet.
$cases  = array(
	'variation' => array( '.variations tr:nth-child(1) select', 'width:634px', 'height:55px', 'border-radius:23.84px', 'font-size:16px', 'border-color:rgb(48,54,54)' ),
	'quantity'  => array( 'input.qty', 'width:42px', 'height:27px', 'border:1px solid rgb(48,54,54)', 'border-radius:23.84px', 'font-size:16px' ),
	'submit'    => array( '.single_add_to_cart_button', 'width:479px', 'height:55px', 'border:1px solid rgb(212,150,125)', 'background:transparent', 'text-transform:uppercase' ),
);
foreach ( $cases as $role => $expected ) {
	foreach ( $writes as $path => $css ) {
		foreach ( $expected as $value ) {
			if ( ! str_contains( $css, $value ) ) {
				throw new RuntimeException( $path . ': missing ' . $role . ' ' . $value );
			}
		}
	}
}
// The real-import fixture has input paint, not quantity-wrapper or row geometry.
// Assert the supported layout without treating the 42px input as a 144px stepper.
$layout_cases = array(
	'table.variations'                     => 'display:block',
	'table.variations th'                  => 'display:block',
	'table.variations td'                  => 'display:block',
	'table.variations select'              => 'box-sizing:border-box',
	'.woocommerce-variation-add-to-cart'   => 'grid-template-columns:minmax(0,1fr) minmax(0,479px)',
	'form.cart:not(.variations_form)'      => 'grid-template-columns:minmax(0,1fr) minmax(0,479px)',
	'form.cart .quantity'                  => 'margin:0',
	'form.cart .single_add_to_cart_button' => 'margin:0',
);
foreach ( $writes as $path => $css ) {
	foreach ( $layout_cases as $selector => $declaration ) {
		$selector = '.' . $capture['className'] . '.' . $capture['className'] . ' ' . $selector;
		if ( ! preg_match( '/' . preg_quote( $selector, '/' ) . '\\{([^}]+)\\}/', $css, $match ) || ! str_contains( $match[1], 'width:100% !important;' ) || ! str_contains( $match[1], $declaration . ' !important;' ) ) {
			throw new RuntimeException( $path . ': missing scoped full-width layout for ' . $selector );
		}
	}
}
if ( $capture !== Static_Site_Importer_Product_Presentation::validate_overlay( $capture ) ) {
	throw new RuntimeException( 'Purchase layout receipt failed validation.' );
}
$changed = $fixture;
$changed['presentation_graph']['controls'][1]['control']['styles']['width'] = '321px';
$changed_capture = Static_Site_Importer_Product_Presentation::capture( $changed );
if ( ! str_contains( $changed_capture['css'], 'minmax(0,321px)' ) || str_contains( $changed_capture['css'], 'minmax(0,479px)' ) ) {
	throw new RuntimeException( 'Purchase track did not follow captured button geometry.' );
}
$simple = $fixture;
unset( $simple['controls'][0] );
$simple_capture = Static_Site_Importer_Product_Presentation::capture( $simple );
if ( str_contains( $simple_capture['css'], 'table.variations' ) || ! str_contains( $simple_capture['css'], 'form.cart:not(.variations_form){width:100%' ) ) {
	throw new RuntimeException( 'Simple product must fill its row without inventing variation fields.' );
}
$purchase_cases = array(
	'percentage submit' => array( '100%', '144px', '144px minmax(0,1fr)' ),
	'control row'       => array( '100%', '86px', '86px minmax(0,1fr)' ),
);
foreach ( $purchase_cases as $label => list( $submit_width, $quantity_width, $tracks ) ) {
	$entity = array(
		'controls' => array(
			array( 'tag' => 'input', 'type' => 'number', 'styles' => array( 'width' => $quantity_width ) ),
			array( 'tag' => 'button', 'type' => 'submit', 'styles' => array( 'width' => $submit_width, 'gap' => '10px' ) ),
		),
	);
	$gap = '10px';
	if ( 'control row' === $label ) {
		// Real Squarespace shape: an outer column stack also holds both controls;
		// the nearest purchase row splits 3:10 only on desktop and wraps below it.
		$gap      = '11px';
		$member   = static fn( int $index, array $styles ): array => array( 'index' => $index, 'source_selector' => '.m' . $index, 'provenance' => array(), 'styles' => $styles );
		$variant  = static fn( int $row, string $role, ?int $index, string $query, array $patch ): array => array_filter( array( 'index' => $row, 'role' => $role, 'member_index' => $index, 'condition' => array( 'kind' => 'media', 'query' => $query ), 'style_patch' => $patch, 'precedence' => array(), 'provenance' => array() ), static fn( $value ): bool => null !== $value );
		$desktop  = 'screen and (min-width:768px)';
		$narrow   = 'screen and (max-width:767px)';
		$entity['presentation_graph'] = array(
			'schema'       => 'generic/computed-form-presentation/v3',
			'control_rows' => array(
				array( 'index' => 0, 'source_selector' => '.stack', 'provenance' => array(), 'styles' => array( 'display' => 'flex', 'flex_direction' => 'column', 'gap' => $gap ), 'members' => array( $member( 0, array( 'width' => '100%' ) ), $member( 1, array( 'width' => '100%' ) ) ) ),
				array( 'index' => 1, 'source_selector' => '.purchase', 'provenance' => array(), 'styles' => array( 'display' => 'flex', 'gap' => $gap ), 'members' => array( $member( 0, array( 'flex_grow' => '3', 'flex_basis' => '0' ) ), $member( 1, array( 'min_width' => '0', 'width' => 'auto' ) ) ) ),
			),
			'variants'     => array(
				$variant( 1, 'control_row_item', 1, $desktop, array( 'flex_grow' => '10', 'flex_basis' => '0' ) ),
				$variant( 1, 'control_row', null, $narrow, array( 'flex_wrap' => 'wrap' ) ),
			),
		);
	}
	$overlay = Static_Site_Importer_Product_Presentation::capture( $entity );
	if ( 'control row' === $label ) {
		$desktop_rule = $overlay['rules']['layout:purchase-row@screen and (min-width:768px)'] ?? '';
		$narrow_rule  = $overlay['rules']['layout:purchase-row@screen and (max-width:767px)'] ?? '';
		if ( ! str_contains( $overlay['css'], '@media screen and (min-width:768px){' ) || ! str_contains( $desktop_rule, 'grid-template-columns:minmax(0,3fr) minmax(0,10fr) !important;' ) || ! str_contains( $desktop_rule, 'column-gap:11px !important;' ) || ! str_contains( $narrow_rule, 'grid-template-columns:86px minmax(0,1fr) !important;' ) ) {
			throw new RuntimeException( 'Control row must use the nearest row and its desktop media distribution.' );
		}
	}
	foreach ( array( 'layout:purchase-row', 'layout:simple-row' ) as $slot ) {
		if ( ! str_contains( $overlay['rules'][ $slot ], 'grid-template-columns:' . $tracks . ' !important;' ) || ! str_contains( $overlay['rules'][ $slot ], 'column-gap:' . $gap . ' !important;' ) ) {
			throw new RuntimeException( $label . ': purchase proportions or gap lost.' );
		}
	}
	if ( $overlay !== Static_Site_Importer_Product_Presentation::validate_overlay( $overlay ) ) {
		throw new RuntimeException( $label . ': purchase receipt rejected.' );
	}
	foreach ( array( '144% minmax(0,1fr)', '144px minmax(0,100%)', '144px minmax(0,1fr) junk', '144px minmax(0,1fr);position:fixed' ) as $invalid ) {
		$bad = $overlay;
		$bad['rules']['layout:purchase-row'] = str_replace( $tracks, $invalid, $bad['rules']['layout:purchase-row'] );
		if ( null !== Static_Site_Importer_Product_Presentation::validate_overlay( $bad ) ) {
			throw new RuntimeException( $label . ': invalid purchase tracks accepted.' );
		}
	}
}
// Block flow: quantity and button on separate lines, the button at its natural width.
$stacked = Static_Site_Importer_Product_Presentation::capture( array(
	'controls'           => array(
		array( 'tag' => 'input', 'type' => 'number', 'styles' => array( 'width' => '70px' ) ),
		array( 'tag' => 'a', 'role' => 'button', 'styles' => array( 'display' => 'inline-block', 'height' => '41px' ) ),
	),
	'presentation_graph' => array(
		'schema'       => 'generic/computed-form-presentation/v3',
		'control_rows' => array( array( 'index' => 0, 'source_selector' => '.product', 'provenance' => array(), 'styles' => array(), 'flow' => 'stacked', 'members' => array( array( 'index' => 0, 'styles' => array() ), array( 'index' => 1, 'styles' => array() ) ) ) ),
	),
) );
if ( ! str_contains( $stacked['rules']['layout:purchase-row'] ?? '', 'display:block !important;' ) || str_contains( $stacked['rules']['layout:purchase-row'], 'grid-template-columns' ) || 'display:flex !important;margin:0 !important;' !== ( $stacked['rules']['layout:quantity-box'] ?? '' ) || 'margin:0 !important;' !== ( $stacked['rules']['layout:purchase-button'] ?? '' ) || $stacked !== Static_Site_Importer_Product_Presentation::validate_overlay( $stacked ) ) {
	throw new RuntimeException( 'Stacked purchase controls must keep their own lines: ' . wp_json_encode( $stacked['rules'] ?? null ) );
}
// A phone bar's fixed copy of the purchase button names the action but does not style the in-flow button.
$submit         = static fn( string $text ): array => array( 'tag' => 'button', 'type' => 'submit', 'text' => $text );
$pinned_capture = static fn( array $positions ): array => Static_Site_Importer_Product_Presentation::capture( array(
	'controls'           => array( $submit( 'Buy' ), $submit( 'Buy now' ) ),
	'presentation_graph' => array(
		'controls' => array(
			array( 'index' => 0, 'control' => array( 'styles' => array( 'border' => '1px solid #123456', 'color' => '#ffffff' ) + $positions[0] ) ),
			array( 'index' => 1, 'control' => array( 'styles' => array( 'border' => '3px solid #abcdef', 'color' => '#000000' ) + $positions[1] ) ),
		),
	),
) );
foreach ( array(
	'fixed copy'  => array( array( array(), array( 'position' => 'fixed' ) ), '1px solid #123456' ),
	'only fixed'  => array( array( array( 'position' => 'fixed' ), array( 'position' => 'fixed' ) ), '3px solid #abcdef' ),
	'both inline' => array( array( array(), array() ), '3px solid #abcdef' ),
) as $case => list( $positions, $border ) ) {
	$pinned = $pinned_capture( $positions );
	if ( ! str_contains( $pinned['rules']['submit'] ?? '', 'border:' . $border ) || 'Buy now' !== ( $pinned['purchase_wording']['submit']['label'] ?? '' ) ) {
		throw new RuntimeException( 'Purchase button style source, ' . $case . ': ' . wp_json_encode( $pinned ) );
	}
}
$wp_root = require __DIR__ . '/fixtures/wordpress-core-root.php';
foreach ( array( 'compat-utf8.php', 'utf8.php' ) as $file ) {
	if ( is_readable( $wp_root . '/wp-includes/' . $file ) ) {
		require_once $wp_root . '/wp-includes/' . $file;
	}
}
require_once $wp_root . '/wp-includes/kses.php';
require_once __DIR__ . '/fixtures/core-charset.php';
require_once __DIR__ . '/fixtures/core-html-api.php';
/** Standalone inline script contract. */
function wp_get_inline_script_tag( $data ) {
	return '<script>' . $data . '</script>';
}
// WooCommerce states the width of its own image size; the browser must choose a
// file for the width the imported frame shows the photo at.
$photo_block = array( 'attrs' => array( 'metadata' => array( 'staticSiteImporterFieldPresentation' => array( 'photoWidth' => 498 ) ) ) );
$photo_html  = '<img src="a.jpg" data-large_image="a.jpg" sizes="(max-width: 600px) 100vw, 600px"><img src="b.jpg" data-large_image="b.jpg" sizes="auto, (max-width: 600px) 100vw, 600px"><img src="flag.png" sizes="20px">';
$photo_sizes = Static_Site_Importer_Product_Grid_Runtime::photo_sizes( $photo_html, $photo_block );
if ( ! str_contains( $photo_sizes, '"a.jpg" sizes="(max-width: 498px) 100vw, 498px"' ) || ! str_contains( $photo_sizes, '"b.jpg" sizes="auto, (max-width: 498px) 100vw, 498px"' ) || ! str_contains( $photo_sizes, 'sizes="20px"' ) ) {
	throw new RuntimeException( 'Product photos do not name their shown width: ' . $photo_sizes );
}
if ( $photo_html !== Static_Site_Importer_Product_Grid_Runtime::photo_sizes( $photo_html, array( 'attrs' => array() ) ) ) {
	throw new RuntimeException( 'A gallery without a captured width changed.' );
}
/** Standalone attachment stand-ins. */
function wp_get_attachment_metadata( $id ) {
	return $GLOBALS['photo_metadata'][ $id ] ?? false;
}
function wp_get_attachment_url( $id ) {
	return 'https://shop.test/u/p.jpg';
}
if ( ! function_exists( 'esc_attr' ) ) {
	require_once __DIR__ . '/fixtures/core-html-api-attribute-stubs.php';
}
// A card that fills a square frame gets the source's own square files of the
// photo beside WordPress's. A product without them, and a frame the owner gave
// another shape, keep what WooCommerce prints.
( static function (): void {
	$GLOBALS['photo_metadata'] = array(
		7 => array(
			'sizes' => array(
				'medium'             => array( 'file' => 'p-300x298.jpg', 'width' => 300, 'height' => 298 ),
				'ssi-source-498'     => array( 'file' => 'page.jpg', 'width' => 498, 'height' => 495 ),
				'ssi-source-275x275' => array( 'file' => 'card.jpg', 'width' => 275, 'height' => 275 ),
				'ssi-source-300x300' => array( 'file' => 'card-300.jpg', 'width' => 300, 'height' => 300 ),
				'ssi-source-400x200' => array( 'file' => 'banner.jpg', 'width' => 400, 'height' => 200 ),
			),
		),
		8 => array( 'sizes' => array( 'medium' => array( 'file' => 'q-300x298.jpg', 'width' => 300, 'height' => 298 ) ) ),
	);
	$html  = static fn( int $id ): string => '<div><a href="/p"><img width="937" height="931" src="https://shop.test/u/p.jpg" data-image-id="' . $id . '" loading="lazy" srcset="https://shop.test/u/p.jpg 937w, https://shop.test/u/p-300x298.jpg 300w" sizes="auto, (max-width: 937px) 100vw, 937px" /></a></div>';
	$files = static function ( int $id, array $attrs = array() ) use ( $html ): string {
		$printed = Static_Site_Importer_Product_Grid_Runtime::card_photo_files( $html( $id ), array( 'attrs' => $attrs + array( 'scale' => 'cover', 'width' => '100%', 'height' => '100%', 'metadata' => array( 'staticSiteImporterFieldPresentation' => array( 'photoShape' => '275/275' ) ) ) ) );
		return $printed === $html( $id ) ? 'as printed' : ( preg_match( '/ srcset="([^"]*)"/', $printed, $match ) ? str_replace( 'https://shop.test/u/', '', $match[1] ) : '' );
	};
	foreach ( array(
		'its square files'  => array( 'card.jpg 275w, card-300.jpg 300w, p.jpg 937w', $files( 7 ) ),
		'a square of 4 / 4' => array( 'card.jpg 275w, card-300.jpg 300w, p.jpg 937w', $files( 7, array( 'aspectRatio' => '4 / 4' ) ) ),
		'a later product'   => array( 'as printed', $files( 8 ) ),
		'an edited shape'   => array( 'as printed', $files( 7, array( 'aspectRatio' => '3/4' ) ) ),
		'edited sides'      => array( 'as printed', $files( 7, array( 'width' => '300px', 'height' => '200px' ) ) ),
		'a whole picture'   => array( 'as printed', $files( 7, array( 'scale' => 'contain' ) ) ),
		'no imported card'  => array( 'as printed', $files( 7, array( 'metadata' => array() ) ) ),
	) as $case => list( $expected, $actual ) ) {
		if ( $expected !== $actual ) {
			throw new RuntimeException( "Card photo files, $case: $actual" );
		}
	}
	// The file a phone's cards show is no choice of the browser's, whatever its
	// density. The picture around the image leaves the image itself as it was.
	$devices = static fn( int $id, array $attrs = array() ): string => Static_Site_Importer_Product_Grid_Runtime::card_photo_files(
		str_replace( '<img ', '<img alt="1 > 0" ', $html( $id ) ),
		array( 'attrs' => $attrs + json_decode( '{"scale":"cover","metadata":{"staticSiteImporterFieldPresentation":{"photoShape":"275/275","photoDevices":[{"media":"(max-width:320px)","size":"300x300"},{"media":"(max-width:600px)","size":"999x999"}]}}}', true ) )
	);
	$printed = $devices( 7 );
	if ( 1 !== preg_match( '~<a href="/p"><picture style="display:contents"><source media="\(max-width:320px\)" srcset="https://shop\.test/u/card-300\.jpg"><img alt="1 > 0" [^>]*srcset="[^"]*card\.jpg 275w[^>]*></picture></a>~', $printed ) || 1 !== substr_count( $printed, '<source' ) ) {
		throw new RuntimeException( 'Card photo by device: ' . $printed );
	}
	foreach ( array( $devices( 8 ), $devices( 7, array( 'aspectRatio' => '3/4' ) ) ) as $printed ) {
		if ( str_contains( $printed, '<picture' ) || str_contains( $printed, 'card' ) ) {
			throw new RuntimeException( 'A photo without device files, or in another frame, changed: ' . $printed );
		}
	}
} )();
// SSI #4323: a copy of the purchase button that the source pins to the screen
// on phones stays, as a second native button in the same WooCommerce form.
( static function (): void {
	$media      = static fn( string $query, array $patch ): array => array( 'index' => 2, 'role' => 'control', 'condition' => array( 'kind' => 'media', 'query' => $query ), 'style_patch' => $patch );
	$pinned_bar = static fn( array $placement, array $variants = array() ): array => array(
		'entity_kind'        => 'add_to_cart_form',
		'controls'           => array(
			array( 'tag' => 'input', 'type' => 'number', 'name' => 'quantity' ),
			array( 'tag' => 'button', 'type' => 'submit', 'text' => 'Add to cart' ),
			array( 'tag' => 'button', 'type' => 'submit', 'text' => 'Add to cart' ),
		),
		'presentation_graph' => array(
			'controls' => array(
				array( 'index' => 1, 'control' => array( 'styles' => array( 'border' => '1px solid #123456', 'color' => '#ffffff' ) ) ),
				array( 'index' => 2, 'control' => array( 'styles' => array( 'color' => '#000000', 'border' => '1px solid linear-gradient(#fff,#000)' ) + $placement ) ),
			),
			'variants' => $variants,
		),
	);
	$bar        = array( 'position' => 'fixed', 'right' => '0', 'bottom' => '0px', 'left' => '0', 'z_index' => '1030' );
	$hidden     = $media( '(min-width:768px)', array( 'display' => 'none' ) );
	$resting    = $media( '(max-width:767px)', array( 'bottom' => '-42px' ) );
	$native     = '<form class="cart"><div class="quantity"><button type="button" class="step">-</button><input name="quantity" value="1"></div><button type="submit" name="add-to-cart" value="42" id="buy" class="single_add_to_cart_button button">Add to cart</button></form>';
	$render     = static function ( array $entity ) use ( $native ): string {
		$block = parse_blocks( Static_Site_Importer_Woo_Product_Seeder::binding_block_markup( $entity, array( 'id' => 42 ) ) )[0]['innerBlocks'][0];
		return Static_Site_Importer_Product_Grid_Runtime::render_bound_layout( $native, $block );
	};
	foreach ( array(
		'always shown'       => array( $pinned_bar( $bar, array( $hidden ) ), true, false ),
		'shown after scroll' => array( $pinned_bar( $bar, array( $hidden, $resting ) ), true, true ),
		'in the flow'        => array( $pinned_bar( array(), array( $hidden ) ), false, false ),
		'fixed, not placed'  => array( $pinned_bar( array( 'position' => 'fixed' ) ), false, false ),
	) as $case => list( $entity, $is_pinned, $after_scroll ) ) {
		$html    = $render( $entity );
		$capture = Static_Site_Importer_Product_Presentation::capture( $entity );
		$rule    = $capture['rules']['pinned'] ?? '';
		if ( ( $is_pinned ? 2 : 1 ) !== substr_count( $html, 'name="add-to-cart" value="42"' ) || 1 !== substr_count( $html, '<form' ) || 1 !== substr_count( $html, 'id="buy"' ) || $after_scroll !== str_contains( $html, 'ssi-pinned-resting' ) || ( $is_pinned && strpos( $html, 'ssi-pinned-button' ) > strpos( $html, '</form>' ) ) ) {
			throw new RuntimeException( 'Pinned purchase button, ' . $case . ': ' . $html );
		}
		if ( $is_pinned !== str_contains( $rule, 'position:fixed !important;' ) || $capture !== Static_Site_Importer_Product_Presentation::validate_overlay( $capture ) ) {
			throw new RuntimeException( 'Pinned purchase button style, ' . $case . ': ' . wp_json_encode( $capture ) );
		}
		if ( $is_pinned && ( ! str_contains( $rule, 'border:0 !important;' ) || ! str_contains( $rule, 'bottom:0px !important;' ) || str_contains( $capture['css'], '-42px' ) || 'display:none !important;' !== ( $capture['rules']['pinned@(min-width:768px)'] ?? '' ) || ! str_contains( $capture['rules']['submit'], 'border:1px solid #123456' ) ) ) {
			throw new RuntimeException( 'Pinned purchase button placement, ' . $case . ': ' . wp_json_encode( $capture['rules'] ) );
		}
	}
	// Removing the class in the block's settings removes the copy.
	$plain_block = array( 'blockName' => 'woocommerce/add-to-cart-form', 'attrs' => array( 'metadata' => array( 'staticSiteImporterFieldPresentation' => array( 'bound' => true ) ) ) );
	if ( str_contains( Static_Site_Importer_Product_Grid_Runtime::render_bound_layout( $native, $plain_block ), 'ssi-pinned-button' ) ) {
		throw new RuntimeException( 'A form without the pinned class gained a second button.' );
	}
	$bad = Static_Site_Importer_Product_Presentation::capture( $pinned_bar( $bar ) );
	$bad['rules']['pinned'] .= 'transform:none !important;';
	if ( null !== Static_Site_Importer_Product_Presentation::validate_overlay( $bad ) ) {
		throw new RuntimeException( 'Pinned button slot accepted an unsupported declaration.' );
	}
} )();
// The space the source's wrappers put around stacked controls stays with the native controls.
$stacked_entity = static fn( array $quantity, array $button, array $variants = array() ): array => array(
	'controls'           => array(
		array( 'tag' => 'input', 'type' => 'text', 'name' => 'Quantity', 'styles' => array( 'width' => '44px' ) ),
		array( 'tag' => 'button', 'type' => 'submit', 'styles' => array( 'width' => '100%' ) ),
	),
	'presentation_graph' => array(
		'schema'       => 'generic/computed-form-presentation/v3',
		'control_rows' => array( array( 'index' => 0, 'source_selector' => 'form', 'provenance' => array(), 'styles' => array(), 'flow' => 'stacked', 'members' => array( array( 'index' => 0, 'styles' => $quantity ), array( 'index' => 1, 'styles' => $button ) ) ) ),
		'variants'     => array_map( static fn( array $variant ): array => array( 'index' => 0, 'role' => 'control_row_item', 'member_index' => $variant[0], 'condition' => array( 'kind' => 'media', 'query' => $variant[1] ), 'style_patch' => $variant[2] ), $variants ),
	),
);
$spaced = Static_Site_Importer_Product_Presentation::capture( $stacked_entity( array( 'margin_bottom' => '10px' ), array( 'margin_top' => '10px', 'margin_bottom' => '30px' ), array( array( 1, '(max-width:767.98px)', array( 'margin_bottom' => '20px' ) ), array( 1, '(min-width:768px)', array( 'flex_grow' => '1' ) ) ) ) );
$spaced_rules = array(
	'layout:quantity-box'                         => 'display:flex !important;margin:0 0 10px !important;',
	'layout:purchase-button'                      => 'margin:10px 0 30px !important;',
	'layout:purchase-button@(max-width:767.98px)' => 'margin-bottom:20px !important;',
);
if ( array_intersect_key( $spaced['rules'], $spaced_rules ) !== $spaced_rules || isset( $spaced['rules']['layout:purchase-button@(min-width:768px)'] ) || ! str_contains( $spaced['css'], '@media (max-width:767.98px){.' . $spaced['className'] ) || $spaced !== Static_Site_Importer_Product_Presentation::validate_overlay( $spaced ) ) {
	throw new RuntimeException( 'Stacked purchase controls must keep the space around them: ' . wp_json_encode( $spaced['rules'] ?? null ) );
}
// A form captured devices share keeps the space each of them gives it.
$shared_form = $stacked_entity( array( 'margin_bottom' => '32px' ), array() );
$shared_form['presentation_graph']['control_rows'][0]['members'][0]['devices'] = array( 'mobile' => array( 'margin_bottom' => '24px' ) );
$shared_form = Static_Site_Importer_Product_Presentation::capture( $shared_form );
if ( 'margin-bottom:24px !important;' !== ( $shared_form['rules']['layout:quantity-box@device:mobile'] ?? '' ) || ! str_contains( $shared_form['css'], 'html[data-blocks-engine-capture-selected-document="mobile"] .' . $shared_form['className'] ) || $shared_form !== Static_Site_Importer_Product_Presentation::validate_overlay( $shared_form ) ) {
	throw new RuntimeException( 'A shared purchase form lost the space of a device: ' . wp_json_encode( $shared_form['rules'] ?? null ) );
}
foreach ( array( '-4px', '5%', 'auto', '4px;color:red' ) as $unsafe ) {
	$unspaced = Static_Site_Importer_Product_Presentation::capture( $stacked_entity( array( 'margin_bottom' => $unsafe ), array() ) );
	if ( 'display:flex !important;margin:0 !important;' !== ( $unspaced['rules']['layout:quantity-box'] ?? '' ) ) {
		throw new RuntimeException( 'Only pixel space may reach a stacked control: ' . $unsafe );
	}
}
$forged = $spaced;
$forged['rules']['layout:purchase-button'] = 'margin:10px 0 30vh !important;';
if ( null !== Static_Site_Importer_Product_Presentation::validate_overlay( $forged ) ) {
	throw new RuntimeException( 'A receipt with an uncaptured margin was accepted.' );
}
// Acceptance: native stepper and portrait gallery frame, independent of source classes.
$frame_cases = array(
	'quantity stepper' => array(
		'entity_kind' => 'add_to_cart_form',
		'controls' => array(
			array( 'tag' => 'select' ),
			array( 'tag' => 'button', 'type' => 'button', 'aria-label' => 'Decrease quantity by 1' ),
			array( 'tag' => 'input', 'type' => 'number', 'styles' => array( 'width' => '42px', 'border' => '0' ) ),
			array( 'tag' => 'button', 'type' => 'button', 'aria-label' => 'Increase quantity by 1' ),
			array( 'tag' => 'button', 'type' => 'submit' ),
		),
		'presentation_graph' => array(
			'schema' => 'generic/computed-form-presentation/v3',
			'control_rows' => array( array(
				'index' => 0,
				'styles' => array( 'width' => '144px', 'border' => '1px solid rgb(48,54,54)', 'border_radius' => '24px' ),
				'members' => array( array( 'index' => 1 ), array( 'index' => 2 ), array( 'index' => 3 ) ),
			) ),
		),
	),
	'gallery frame' => array( 'gallery' => Static_Site_Importer_Product_Presentation::gallery_attrs( array(
		'blockName' => 'core/image',
		'innerHTML' => '<figure><img width="1000" height="1000" style="aspect-ratio:3/4;object-fit:cover" src="square.jpg"></figure>',
	) ) ),
	'square frame' => array( 'gallery' => Static_Site_Importer_Product_Presentation::gallery_attrs( array(
		'blockName' => 'core/image',
		'innerHTML' => '<figure><img style="aspect-ratio:1;object-fit:cover;width:100%;height:auto" src="wide.jpg"></figure>',
	) ) ),
);
foreach ( $frame_cases as $label => $entity ) {
	$overlay = Static_Site_Importer_Product_Presentation::capture( $entity );
	$expected = 'quantity stepper' === $label ? array( 'width:144px', 'border:1px solid rgb(48,54,54)', 'border-radius:24px' ) : array( 'square frame' === $label ? 'aspect-ratio:1/1' : 'aspect-ratio:3/4', 'object-fit:cover' );
	$rule = $overlay['rules'][ 'quantity stepper' === $label ? 'quantity-frame' : 'image' ] ?? '';
	foreach ( $expected as $declaration ) {
		if ( ! str_contains( $rule, $declaration . ' !important;' ) ) {
			throw new RuntimeException( $label . ': missing ' . $declaration );
		}
	}
	if ( $overlay !== Static_Site_Importer_Product_Presentation::validate_overlay( $overlay ) ) {
		throw new RuntimeException( $label . ': frame receipt rejected.' );
	}
	if ( 'quantity stepper' === $label ) {
		$stepper_markup = Static_Site_Importer_Woo_Product_Seeder::binding_block_markup( $entity, array( 'id' => 42 ) );
		if ( ! str_contains( $stepper_markup, '"quantitySelectorStyle":"stepper"' ) ) {
			throw new RuntimeException( 'Native Woo stepper attribute missing.' );
		}
		$without_frame = $entity;
		$without_frame['presentation_graph']['control_rows'][0]['styles'] = array();
		if ( ! Static_Site_Importer_Product_Presentation::quantity_stepper( $without_frame ) || str_contains( Static_Site_Importer_Product_Presentation::capture( $without_frame )['rules']['quantity-frame'], 'border' ) ) {
			throw new RuntimeException( 'Missing container paint must not be inferred from input paint.' );
		}
		// Inline controls share one line like a flex row; stacked controls do not.
		foreach ( array( 'inline' => true, 'stacked' => false ) as $flow => $is_stepper ) {
			$flowed = $entity;
			$flowed['presentation_graph']['control_rows'][0]['flow'] = $flow;
			if ( (bool) Static_Site_Importer_Product_Presentation::quantity_stepper( $flowed ) !== $is_stepper ) {
				throw new RuntimeException( $flow . ' control row stepper recognition changed.' );
			}
		}
		unset( $entity['presentation_graph']['control_rows'] );
		if ( Static_Site_Importer_Product_Presentation::quantity_stepper( $entity ) ) {
			throw new RuntimeException( 'Buttons without a dedicated row are not stepper evidence.' );
		}
	}
	$bad = $overlay;
	$bad['rules'][ 'quantity stepper' === $label ? 'quantity-frame' : 'image' ] .= 'position:fixed !important;';
	if ( null !== Static_Site_Importer_Product_Presentation::validate_overlay( $bad ) ) {
		throw new RuntimeException( $label . ': open frame grammar.' );
	}
}
// A frame that declares neither width nor background fits its three sized
// controls and shows the page, not Woo's white box and 100% track.
$fitted = $frame_cases['quantity stepper'];
$fitted['controls'][2]['styles'] = array( 'width' => 'calc(.25rem * 8)' );
$fitted['controls'][1]['styles'] = $fitted['controls'][3]['styles'] = array( 'width' => 'calc(.25rem * 9)', 'min_width' => 'calc(.25rem * 11)', 'min_height' => 'calc(.25rem * 11)' );
$fitted['presentation_graph']['control_rows'][0]['styles'] = array( 'border' => '1px solid #333' );
foreach ( array( 1 => 9, 2 => 8, 3 => 9 ) as $index => $steps ) {
	$fitted['presentation_graph']['control_rows'][0]['members'][ $index - 1 ]['styles'] = array( 'width' => 'calc(.25rem * ' . $steps . ')' );
}
$fitted_rules = Static_Site_Importer_Product_Presentation::capture( $fitted );
foreach ( array(
	'quantity-frame'  => array( 'width:fit-content', 'background-color:transparent' ),
	'quantity'        => array( 'width:calc(.25rem * 8)', 'min-width:0' ),
	'quantity-button' => array( 'min-height:calc(.25rem * 11)', 'min-width:2.75rem' ),
) as $slot => $declarations ) {
	foreach ( $declarations as $declaration ) {
		if ( ! str_contains( $fitted_rules['rules'][ $slot ] ?? '', $declaration . ' !important;' ) ) {
			throw new RuntimeException( 'Fitted stepper: ' . $slot . ' is missing ' . $declaration . ': ' . wp_json_encode( $fitted_rules['rules'] ) );
		}
	}
}
if ( $fitted_rules !== Static_Site_Importer_Product_Presentation::validate_overlay( $fitted_rules ) ) {
	throw new RuntimeException( 'Fitted stepper receipt rejected.' );
}
$fitted['presentation_graph']['control_rows'][0]['styles']['background'] = '#fafafa';
unset( $fitted['presentation_graph']['control_rows'][0]['members'][1]['styles'] );
$frame = Static_Site_Importer_Product_Presentation::capture( $fitted )['rules']['quantity-frame'];
if ( str_contains( $frame, 'fit-content' ) || str_contains( $frame, 'transparent' ) || ! str_contains( $frame, 'background:#fafafa' ) ) {
	throw new RuntimeException( 'A painted frame keeps its background, and one with an unsized control its track: ' . $frame );
}
// One photo shared by a desktop and a phone keeps each device's box.
$shared_photo = array(
	'blockName'    => 'core/image',
	'attrs'        => array( 'metadata' => array( 'blocksEngineImageSelection' => array( 'src' => 'cake.jpg', 'deviceInline' => '{"mobile":"object-fit:cover;width:240px;height:238px"}' ) ) ),
	'innerBlocks'  => array(),
	'innerHTML'    => '<figure class="wp-block-image"><img src="cake.jpg" alt="Cake" style="object-fit:cover;width:498px;height:495px"/></figure>',
	'innerContent' => array(),
);
$shared_gallery = Static_Site_Importer_Product_Presentation::capture( array( 'gallery' => Static_Site_Importer_Product_Presentation::gallery_attrs( $shared_photo ) ) );
$shared_scope   = '.' . $shared_gallery['className'] . '.' . $shared_gallery['className'];
foreach ( array( $shared_scope . ' .flex-viewport{width:498px !important;height:495px', 'html[data-blocks-engine-capture-selected-document="mobile"] ' . $shared_scope . ' .flex-viewport{width:240px !important;height:238px', 'html[data-blocks-engine-capture-selected-document="mobile"] ' . $shared_scope . ' .woocommerce-product-gallery__image img{height:238px' ) as $rule ) {
	if ( ! str_contains( $shared_gallery['css'], $rule ) ) {
		throw new RuntimeException( 'Shared product photo lost a device box: ' . $rule . ' in ' . $shared_gallery['css'] );
	}
}
if ( $shared_gallery !== Static_Site_Importer_Product_Presentation::validate_overlay( $shared_gallery ) ) {
	throw new RuntimeException( 'Shared product photo receipt rejected.' );
}

// SSI #3883: a stepper frame and a gallery wrapper in one capture must keep
// the capture's slot order through validation (the order feeds the class hash).
$stepper_gallery            = $frame_cases['quantity stepper'];
$stepper_gallery['gallery'] = array( 'main' => array( 'width' => '' ) );
$stepper_gallery_overlay    = Static_Site_Importer_Product_Presentation::capture( $stepper_gallery );
if ( ! isset( $stepper_gallery_overlay['rules']['quantity-frame'], $stepper_gallery_overlay['rules']['layout:product-row'] ) || $stepper_gallery_overlay !== Static_Site_Importer_Product_Presentation::validate_overlay( $stepper_gallery_overlay ) ) {
	throw new RuntimeException( 'Stepper plus gallery receipt rejected: ' . implode( ',', array_keys( $stepper_gallery_overlay['rules'] ?? array() ) ) );
}
$missing_slot = $stepper_gallery_overlay;
unset( $missing_slot['rules']['layout:gallery-block'] );
if ( null !== Static_Site_Importer_Product_Presentation::validate_overlay( $missing_slot ) ) {
	throw new RuntimeException( 'Stepper plus gallery receipt accepted a dropped slot.' );
}
// SSI #3211: row structure plus numeric semantics, not button labels or names.
$stepper_cases = array(
	'number with default buttons' => array( array( 'type' => 'number' ), '', '', 'submit', true ),
	'tel digits pattern'          => array( array( 'type' => 'tel', 'pattern' => '[0-9]*' ), 'submit', 'submit', 'submit', true ),
	'text digits pattern'         => array( array( 'type' => 'text', 'pattern' => '\\d+' ), '', '', 'submit', true ),
	'anchored digits pattern'     => array( array( 'type' => 'text', 'pattern' => '^[0-9]+$' ), '', '', 'submit', true ),
	'tel numeric mode'            => array( array( 'type' => 'tel', 'inputmode' => 'numeric' ), '', '', 'submit', true ),
	'text numeric mode'           => array( array( 'type' => 'text', 'inputmode' => 'numeric' ), '', '', 'submit', true ),
	'implicit text and submit'    => array( array( 'inputmode' => 'numeric' ), '', '', '', true ),
	'plain text'                  => array( array( 'type' => 'text' ), '', '', 'submit', false ),
	'plain tel'                   => array( array( 'type' => 'tel' ), '', '', 'submit', false ),
	'non-digit pattern'           => array( array( 'type' => 'text', 'pattern' => '.*' ), '', '', 'submit', false ),
	'non-numeric input type'      => array( array( 'type' => 'email', 'inputmode' => 'numeric' ), '', '', 'submit', false ),
	'left flank only submit'      => array( array( 'type' => 'number' ), 'submit', 'button', null, false ),
	'right flank only submit'     => array( array( 'type' => 'number' ), 'button', 'submit', null, false ),
	'default flank only submit'   => array( array( 'type' => 'number' ), '', 'button', null, false ),
	'non-submit outside row'      => array( array( 'type' => 'number' ), '', '', 'button', false ),
	'number readout'              => array( array( 'tag' => 'span', 'type' => 'number' ), 'button', 'button', 'submit', true ),
	'plain text readout'          => array( array( 'tag' => 'span' ), 'button', 'button', 'submit', false ),
	'explicit buttons unchanged'  => array( array( 'type' => 'number' ), 'button', 'button', null, true ),
);
foreach ( $stepper_cases as $label => list( $quantity, $before_type, $after_type, $submit_type, $expected ) ) {
	$entity = $frame_cases['quantity stepper'];
	$entity['controls'][1]['type'] = $before_type;
	$entity['controls'][2] = array_merge( array( 'tag' => 'input' ), $quantity );
	$entity['controls'][3]['type'] = $after_type;
	if ( null === $submit_type ) {
		unset( $entity['controls'][4] );
	} else {
		$entity['controls'][4]['type'] = $submit_type;
	}
	// An absent type must behave like the captured empty default type.
	foreach ( array( 1, 3, 4 ) as $index ) {
		if ( '' === ( $entity['controls'][ $index ]['type'] ?? null ) ) {
			unset( $entity['controls'][ $index ]['type'] );
		}
	}
	$stepper = Static_Site_Importer_Product_Presentation::quantity_stepper( $entity );
	$overlay = Static_Site_Importer_Product_Presentation::capture( $entity );
	$stepper_markup = Static_Site_Importer_Woo_Product_Seeder::binding_block_markup( $entity, array( 'id' => 42 ) );
	if ( (bool) $stepper !== $expected || isset( $overlay['rules']['quantity-frame'] ) !== $expected || str_contains( $stepper_markup, '"quantitySelectorStyle":"stepper"' ) !== $expected ) {
		throw new RuntimeException( $label . ': quantity stepper recognition or native binding changed.' );
	}
}
// SSI #3775: a formless purchase region (no <form> owner) whose producer marks
// its cart action. Its stepper buttons carry no type attribute, so they read as
// submit; the marker, not the type or wording, names the purchase action.
$formless = array(
	'selector'           => '.purchase',
	'controls'           => array(
		array( 'tag' => 'button', 'name' => 'decrement', 'type' => 'submit', 'text' => 'Decrement', 'disabled' => true ),
		array( 'tag' => 'input', 'type' => 'number', 'role' => 'spinbutton', 'label' => 'Quantity', 'label_visible' => false, 'min' => '1' ),
		array( 'tag' => 'button', 'name' => 'increment', 'type' => 'submit', 'text' => 'Increment' ),
		array( 'tag' => 'button', 'type' => 'button', 'text' => 'Add to Cart', 'purchase_action' => true ),
		array( 'tag' => 'button', 'type' => 'button', 'text' => 'Buy Now' ),
	),
	'presentation_graph' => array(
		'schema'       => 'generic/computed-form-presentation/v3',
		'controls'     => array(
			array( 'index' => 3, 'control' => array( 'styles' => array( 'background_color' => 'rgb(10,25,47)', 'color' => 'rgb(255,255,255)', 'height' => '40px' ) ) ),
		),
		'control_rows' => array(
			array( 'index' => 0, 'styles' => array( 'border' => '0', 'display' => 'inline-flex' ), 'members' => array_map( static fn( $index ) => array( 'index' => $index, 'styles' => array() ), range( 0, 2 ) ) ),
			array( 'index' => 1, 'styles' => array( 'border' => '0' ), 'flow' => 'stacked', 'members' => array_map( static fn( $index ) => array( 'index' => $index, 'styles' => array() ), range( 0, 4 ) ) ),
		),
	),
);
$formless_record = static function ( array $form ): array {
	$region = '<!-- wp:html --><div class="purchase">Formless purchase controls</div><!-- /wp:html -->';
	return Static_Site_Importer_Entity_Materializer_Registry::block_bindings(
		array(
			'entities' => array(
				'catalog' => array(
					'adapter'  => Static_Site_Importer_Woo_Product_Seeder::adapter(),
					'manifest' => array(
						'products' => array(
							array(
								'slug'     => 'bac-water',
								'bindings' => array(
									array(
										'source_path'           => 'product/bac-water.html',
										'search_block_markup'   => $region,
										'occurrence'            => 1,
										'role'                  => 'commerce_add_to_cart_form',
										'product_form_fallback' => $form,
									),
								),
							),
						),
					),
				),
			),
		),
		array( 'catalog' => array( 'products' => array( array( 'slug' => 'bac-water', 'id' => 42, 'status' => 'created' ) ) ) )
	)[0];
};
$record = $formless_record( $formless );
if ( ! str_contains( $record['replacement_block_markup'], '"quantitySelectorStyle":"stepper"' ) ) {
	throw new RuntimeException( 'Formless purchase: the marked cart action must leave the flanks to the native stepper.' );
}
if ( array( 'label' => 'Add to Cart' ) !== ( $record['product_presentation']['purchase_wording']['submit'] ?? null ) ) {
	throw new RuntimeException( 'Formless purchase: the native button must carry the marked cart action, got ' . wp_json_encode( $record['product_presentation']['purchase_wording'] ?? null ) );
}
if ( ! str_contains( $record['product_presentation']['rules']['submit'] ?? '', 'background-color:rgb(10,25,47) !important;' ) || ! isset( $record['product_presentation']['rules']['quantity-frame'] ) || ! str_contains( $record['product_presentation']['rules']['layout:simple-row'] ?? '', 'display:block !important;' ) ) {
	throw new RuntimeException( 'Formless purchase: cart action paint, stepper frame or stacked rows missing: ' . wp_json_encode( $record['product_presentation']['rules'] ?? null ) );
}
$expected_losses = array(
	array(
		'code'          => 'provider_purchase_action_omitted',
		'reason_code'   => 'provider_purchase_action_omitted',
		'unit'          => 'control',
		'control_index' => 4,
		'label'         => 'Buy Now',
	),
);
if ( $expected_losses !== ( $record['losses'] ?? null ) ) {
	throw new RuntimeException( 'Formless purchase: the uncarried action must be a reported loss, got ' . wp_json_encode( $record['losses'] ?? null ) );
}
// A marker inside the stepper row is not a stepper; an unmarked region keeps
// the existing submit-type contract and reports nothing.
$inside = $formless;
unset( $inside['controls'][3]['purchase_action'] );
$inside['controls'][2]['purchase_action'] = true;
if ( Static_Site_Importer_Product_Presentation::quantity_stepper( $inside ) ) {
	throw new RuntimeException( 'Formless purchase: a marked flank must not become a stepper button.' );
}
$unmarked = $formless;
unset( $unmarked['controls'][3]['purchase_action'] );
$unmarked_record = $formless_record( $unmarked );
if ( isset( $unmarked_record['losses'] ) || Static_Site_Importer_Product_Presentation::quantity_stepper( $unmarked ) ) {
	throw new RuntimeException( 'Formless purchase: an unmarked region must keep the existing contract.' );
}
$unknown_width = $fixture;
unset( $unknown_width['presentation_graph']['controls'][1]['control']['styles']['width'], $unknown_width['presentation_graph']['controls'][0]['control']['styles']['width'] );
if ( ! str_contains( Static_Site_Importer_Product_Presentation::capture( $unknown_width )['css'], 'grid-template-columns:auto minmax(0,1fr)' ) ) {
	throw new RuntimeException( 'Missing button geometry must use intrinsic quantity and a flexible button.' );
}
$bad_layout = $capture;
$bad_layout['rules']['layout:purchase-row'] .= 'position:fixed !important;';
if ( null !== Static_Site_Importer_Product_Presentation::validate_overlay( $bad_layout ) ) {
	throw new RuntimeException( 'Purchase layout accepted an unsupported declaration.' );
}
$bare = Static_Site_Importer_Product_Presentation::capture( array() );
if ( $bare || str_contains( $capture['css'], 'gap:10px' ) || str_contains( $capture['css'], 'minmax(0,42px)' ) ) {
	throw new RuntimeException( 'Purchase layout invented missing geometry.' );
}
$legacy          = $capture;
$legacy['rules'] = array_filter( $legacy['rules'], static fn( $slot ) => ! str_starts_with( $slot, 'layout:' ), ARRAY_FILTER_USE_KEY );
// Legacy receipts are still accepted by rebuilding their original artifact.
$hash                = substr( hash( 'sha256', json_encode( $legacy['rules'] ) ), 0, 12 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Deterministic receipt contract.
$legacy['className'] = 'ssi-product-' . $hash;
$legacy['css']       = '';
foreach ( explode( '}', $capture['css'] ) as $rule ) {
	if ( str_contains( $rule, '{' ) && ! preg_match( '/ (?:form\\.cart|table\\.variations|\\.single_variation_wrap|\\.woocommerce-variation-add-to-cart)/', $rule ) ) {
		$legacy['css'] .= str_replace( $capture['className'], $legacy['className'], $rule ) . '}';
	}
}
if ( $legacy !== Static_Site_Importer_Product_Presentation::validate_overlay( $legacy ) ) {
	throw new RuntimeException( 'Legacy paint-only receipt rejected.' );
}
if ( ! str_contains( $markup, $capture['className'] ) || str_contains( $markup, 'wp:html' ) ) {
	throw new RuntimeException( 'Native form must carry capture scope with zero fallback blocks.' );
}
$template = Static_Site_Importer_Product_Field_Blocks::bind_document( $markup, array() );
if ( str_contains( $template, 'productId' ) || ! str_contains( $template, $capture['className'] ) ) {
	throw new RuntimeException( 'Single-product template must keep presentation and inherit product context.' );
}
foreach ( array( 'name', 'price', 'description', 'image' ) as $role ) {
	$attrs = array(
		'className' => 'captured-source',
		'style'     => array( 'border' => array( 'radius' => '24px' ) ),
	);
	$block = Static_Site_Importer_Product_Field_Blocks::field(
		array(
			'blockName' => 'core/heading',
			'attrs'     => $attrs,
		),
		$role
	);
	if ( array_diff_key( $attrs, $block['attrs'] ) || $attrs['style'] !== $block['attrs']['style'] || $attrs['className'] !== $block['attrs']['className'] ) {
		throw new RuntimeException( 'Presentation lost on ' . $role );
	}
}
$other = $fixture;
$other['presentation_graph']['controls'][1]['control']['styles']['width'] = '320px';
$other_capture = Static_Site_Importer_Product_Presentation::capture( $other );
if ( $capture['className'] === $other_capture['className'] || str_contains( $capture['css'], $other_capture['className'] ) ) {
	throw new RuntimeException( 'Different source captures must not share presentation scopes.' );
}
$unsafe = $fixture;
$unsafe['presentation_graph']['controls'][1]['control']['styles']['color'] = 'red;}body{display:none';
if ( str_contains( Static_Site_Importer_Product_Presentation::capture( $unsafe )['css'], 'display:none' ) ) {
	throw new RuntimeException( 'Source value escaped its declaration.' );
}
$bad        = $capture;
$bad['css'] = 'body{display:none}';
if ( null !== Static_Site_Importer_Product_Presentation::validate_overlay( $bad ) ) {
	throw new RuntimeException( 'Unproved stylesheet accepted.' );
}
// Inline geometry deliberately uses no source-specific class names or selectors.
$main          = '<!-- wp:image --><figure><img src="main.jpg" width="600" height="800" /></figure><!-- /wp:image -->';
$thumbs        = '<!-- wp:group --><div style="display:flex;flex-direction:%s;gap:6px"><!-- wp:image --><figure><img src="main.jpg" width="50" height="67" /></figure><!-- /wp:image --><!-- wp:image --><figure><img src="second.jpg" width="50" height="67" /></figure><!-- /wp:image --></div><!-- /wp:group -->';
$gallery_cases = array(
	'left strip'     => array( 'row', true, true, 'left' ),
	'right strip'    => array( 'row', false, true, 'right' ),
	'reversed strip' => array( 'row-reverse', true, true, 'right' ),
	'below strip'    => array( 'column', false, true, 'below' ),
	'no thumbnails'  => array( 'column', false, false, 'below' ),
);
foreach ( $gallery_cases as $label => list( $direction, $first, $has_thumbs, $position ) ) {
	$strip    = $has_thumbs ? sprintf( $thumbs, 'column' === $direction ? 'row' : 'column' ) : '';
	$source   = '<!-- wp:group --><div style="display:flex;flex-direction:' . $direction . ';gap:12px">' . ( $first ? $strip . $main : $main . $strip ) . '</div><!-- /wp:group -->';
	$node     = parse_blocks( $source )[0];
	$facts    = Static_Site_Importer_Product_Presentation::gallery_attrs( $node );
	$overlays = array();
	$bound    = Static_Site_Importer_Product_Field_Blocks::bind_document( $source, array( 'images' => array( array( 'src' => 'main.jpg' ), array( 'src' => $has_thumbs ? 'second.jpg' : 'main.jpg' ) ) ), $overlays );
	$overlay  = $overlays[0] ?? array();
	if ( $position !== $facts['position'] || array(
		'width'  => '600px',
		'height' => '800px',
	) !== $facts['main'] || 1 !== count( $overlays ) || 1 !== substr_count( $bound, 'wp:woocommerce/product-image-gallery' ) || str_contains( $bound, '<img' ) || str_contains( $bound, 'wp:html' ) || ! str_contains( $bound, $overlay['className'] ) ) {
		throw new RuntimeException( $label . ': native gallery lost captured geometry or scope.' );
	}
	$combined = Static_Site_Importer_Product_Presentation::capture( array_merge( $fixture, array( 'gallery' => $facts ) ) );
	if ( $combined !== Static_Site_Importer_Product_Presentation::validate_overlay( $combined ) || ! str_contains( $combined['css'], '.single_add_to_cart_button' ) || ! str_contains( $combined['css'], '.flex-viewport' ) || $combined['className'] === $capture['className'] ) {
		throw new RuntimeException( $label . ': gallery and purchase controls must share one validated capture artifact.' );
	}
	if ( $bound !== Static_Site_Importer_Product_Field_Blocks::bind_document( $bound, array() ) ) {
		throw new RuntimeException( $label . ': native gallery binding is not idempotent.' );
	}
	if ( $overlay !== Static_Site_Importer_Product_Presentation::validate_overlay( $overlay ) ) {
		throw new RuntimeException( $label . ': gallery receipt failed validation.' );
	}
	$writes = Static_Site_Importer_Stylesheet_Materializer::stylesheet_writes( '/theme', 'Captured', '', array(), array(), $overlays );
	unset( $writes['/theme/style.css'] );
	foreach ( $writes as $css ) {
		foreach ( array( '.woocommerce-product-gallery', '.flex-viewport', 'width:600px', 'height:800px' ) as $expected ) {
			if ( ! str_contains( $css, $expected ) ) {
				throw new RuntimeException( $label . ': stylesheet missing ' . $expected );
			}
		}
		if ( $has_thumbs && ( '6px' !== $facts['thumbnailGap'] || ! str_contains( $css, '.flex-control-thumbs li{width:50px' ) || ! str_contains( $css, 'gap:12px' ) || ! str_contains( $css, 'gap:6px' ) || ! str_contains( $css, 'order:' . ( 'left' === $position ? '-1' : '0' ) ) ) ) {
			throw new RuntimeException( $label . ': thumbnail stylesheet lost arrangement.' );
		}
		if ( ! $has_thumbs && str_contains( $css, '.flex-control-thumbs' ) ) {
			throw new RuntimeException( $label . ': invented thumbnail presentation.' );
		}
	}
	$bad                  = $overlay;
	$bad['rules']['body'] = 'display:none !important;';
	if ( null !== Static_Site_Importer_Product_Presentation::validate_overlay( $bad ) ) {
		throw new RuntimeException( 'Gallery receipt accepted an arbitrary selector.' );
	}
}
// Cascade-resolved carousel geometry must survive percentage-sized images.
$carousel_cases = array(
	'left cascade strip' => array( 'left', 'left', 'row', 'column', '-1', '3/4' ),
	'right cascade strip' => array( 'right', 'right', 'row', 'column', '0', '3 / 4' ),
	'top cascade strip' => array( 'top', 'above', 'column', 'row', '-1', '3/4' ),
	'bottom cascade strip' => array( 'bottom', 'below', 'column', 'row', '0', '3/4' ),
);
foreach ( $carousel_cases as $label => list( $placement, $position, $direction, $strip_direction, $order, $ratio ) ) {
	$node = array(
		'blockName' => 'ssi-example-site/authored-carousel',
		'attrs'     => array(
			'thumbnails'        => array( array( 'src' => 'one.jpg' ), array( 'src' => 'two.jpg' ), array( 'src' => 'three.jpg' ) ),
			'thumbnailPosition' => $placement,
			'thumbnailWidth'    => '50px',
			'thumbnailGap'      => '10px',
			'stageGap'          => '10px',
			'stageAspectRatio'  => $ratio,
		),
		'innerHTML' => '<img src="one.jpg" style="width:100%;height:100%" />',
	);
	$facts = Static_Site_Importer_Product_Presentation::gallery_attrs( $node );
	if ( $position !== ( $facts['position'] ?? '' ) || '50px' !== ( $facts['thumbnail']['width'] ?? '' ) || '10px' !== ( $facts['thumbnailGap'] ?? '' ) || '10px' !== ( $facts['gap'] ?? '' ) || $ratio !== ( $facts['main']['aspectRatio'] ?? '' ) ) {
		throw new RuntimeException( $label . ': carousel attributes lost.' );
	}
	$overlay = Static_Site_Importer_Product_Presentation::capture( array( 'gallery' => $facts ) );
	$expected_rules = array(
		'gallery'  => array( 'display:flex', 'flex-direction:' . $direction, 'gap:10px' ),
		'viewport' => array( 'aspect-ratio:' . $ratio, 'min-width:0', 'flex:' . ( 'row' === $direction ? '1 1 0' : '0 0 auto' ) ),
		'image'    => array( 'width:100%', 'height:100%', 'object-fit:cover' ),
		'thumbs'   => array( 'flex-direction:' . $strip_direction, 'order:' . $order, 'gap:10px' ),
		'thumb'    => array( 'width:50px', 'aspect-ratio:' . $ratio ),
	);
	if ( 'row' === $direction ) {
		$expected_rules['thumbs'][] = 'width:50px';
	}
	foreach ( $expected_rules as $slot => $declarations ) {
		foreach ( $declarations as $expected ) {
			if ( ! str_contains( $overlay['rules'][ $slot ] ?? '', $expected . ' !important;' ) ) {
				throw new RuntimeException( $label . ': missing ' . $slot . ' ' . $expected );
			}
		}
	}
	if ( $overlay !== Static_Site_Importer_Product_Presentation::validate_overlay( $overlay ) ) {
		throw new RuntimeException( $label . ': carousel receipt failed validation.' );
	}
	foreach ( array( 'aspect-ratio' => array( '3/0', '0/4', 'auto', '3/4;display:none', '3/4 junk' ), 'flex' => array( '1', '1 1 auto', '1 1 0;display:none' ) ) as $property => $values ) {
		foreach ( $values as $value ) {
			$bad = $overlay;
			$bad['rules']['viewport'] .= $property . ':' . $value . ' !important;';
			if ( null !== Static_Site_Importer_Product_Presentation::validate_overlay( $bad ) ) {
				throw new RuntimeException( $label . ': unsafe carousel value accepted.' );
			}
		}
	}
}
// Source width belongs to the outer block; conflicting source layout does not.
$replacement_cases = array(
	'source carousel width cascade' => array( 'product-gallery be-inline-geometry-x', 'scope-example' ),
);
foreach ( $replacement_cases as $label => list( $classes, $scope ) ) {
	$node = array(
		'blockName' => 'example/authored-carousel',
		'attrs' => array(
			'className' => 'existing',
			'sourcePresentationClasses' => $classes,
			'sourceIdentityAttributes' => array( 'data-be-source-scope' => $scope, 'onclick' => 'unsafe()' ),
			'stageAspectRatio' => '3/4',
			'thumbnailPosition' => 'left',
			'thumbnailWidth' => '50px',
			'thumbnails' => array( array( 'src' => 'one.jpg' ) ),
		),
	);
	$node['innerBlocks'] = array();
	$node['innerHTML'] = '<div><img src="one.jpg" style="width:100%;height:100%" /></div>';
	$node['innerContent'] = array( $node['innerHTML'] );
	$overlays = array();
	$bound = Static_Site_Importer_Product_Field_Blocks::bind_document( serialize_block( $node ), array( 'image' => 'one.jpg', 'gallery' => array( 'class_name' => $classes, 'identity_attributes' => array( 'data-be-source-scope' => $scope, 'onclick' => 'unsafe()' ) ) ), $overlays );
	$block = parse_blocks( $bound )[0];
	if ( 'woocommerce/product-image-gallery' !== $block['blockName'] || str_contains( $bound, '<img' ) || 1 !== count( $overlays ) ) {
		throw new RuntimeException( $label . ': public replacement path lost the native gallery.' );
	}
	$overlay = Static_Site_Importer_Product_Presentation::capture( array( 'gallery' => Static_Site_Importer_Product_Presentation::gallery_attrs( $node ) + array( 'reset_outer_margin' => true ) ) );
	if ( ! str_contains( $overlay['rules']['gallery'] ?? '', 'margin:0' ) ) {
		throw new RuntimeException( $label . ': WooCommerce space remains below the source photos.' );
	}
	foreach ( array_merge( array( 'existing', $overlay['className'] ), explode( ' ', $classes ) ) as $class ) {
		if ( ! in_array( $class, explode( ' ', $block['attrs']['className'] ), true ) ) {
			throw new RuntimeException( $label . ': missing replacement class ' . $class );
		}
	}
	// Saved data-* attributes would fail editor validation, so none are persisted.
	if ( str_contains( $bound, 'data-be-source-scope' ) || str_contains( $bound, 'onclick' ) ) {
		throw new RuntimeException( $label . ': saved editor-invalid gallery identity.' );
	}
	$rules = array(
		'layout:gallery-block' => array( 'display:block', 'overflow:visible', 'min-width:0', 'max-width:none' ),
		'gallery' => array( 'width:100%', 'display:flex' ),
	);
	foreach ( $rules as $slot => $values ) {
		foreach ( $values as $value ) {
			if ( ! str_contains( $overlay['rules'][ $slot ] ?? '', $value . ' !important;' ) ) {
				throw new RuntimeException( $label . ': missing wrapper isolation or inner fill ' . $value );
			}
		}
	}
	if ( $overlay !== Static_Site_Importer_Product_Presentation::validate_overlay( $overlay ) || str_contains( $overlay['rules']['layout:gallery-block'], 'width:' . '100%' ) ) {
		throw new RuntimeException( $label . ': receipt invalid or source width overridden.' );
	}
	$inner_selector = '.' . $overlay['className'] . '.' . $overlay['className'] . ' .woocommerce-product-gallery{width:100% !important;';
	if ( ! str_contains( $overlay['css'], $inner_selector ) || $overlays[0] !== $overlay ) {
		throw new RuntimeException( $label . ': fill rule must target the inner gallery, not the source-width wrapper.' );
	}
	foreach ( array( 'overflow' => array( 'hidden' ), 'max-width' => array( '512px', '100%', '0', 'auto', 'initial', 'unset', 'none;display:none' ) ) as $property => $values ) {
		foreach ( $values as $value ) {
			$bad = $overlay;
			$original = 'max-width' === $property ? 'none' : 'visible';
			$bad['rules']['layout:gallery-block'] = str_replace( $property . ':' . $original . ' !important;', $property . ':' . $value . ' !important;', $bad['rules']['layout:gallery-block'] );
			// Rebuild the receipt so rejection tests the vocabulary, not a stale hash or CSS.
			$class = 'ssi-product-' . substr( hash( 'sha256', (string) json_encode( $bad['rules'] ) ), 0, 12 );
			$bad['css'] = str_replace( $overlay['className'], $class, $bad['css'] );
			$bad['css'] = str_replace( $overlay['rules']['layout:gallery-block'], $bad['rules']['layout:gallery-block'], $bad['css'] );
			$bad['className'] = $class;
			if ( null !== Static_Site_Importer_Product_Presentation::validate_overlay( $bad ) ) {
				throw new RuntimeException( $label . ': unsupported wrapper receipt accepted: ' . $property . ':' . $value );
			}
		}
	}
}
/** Minimal product meta persistence for the native Woo filter contract. */
function update_post_meta( $id, $key, $value ) {
	$GLOBALS['ssi_wording_meta'][ $id ][ $key ] = $value;
}
function get_post_meta( $id, $key, $single = true ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Core signature.
	return $GLOBALS['ssi_wording_meta'][ $id ][ $key ] ?? '';
}
function sanitize_title( $text ) {
	return strtolower( str_replace( ' ', '-', $text ) );
}
require_once ABSPATH . 'includes/integrations/woocommerce/class-static-site-importer-product-grid-runtime.php';
Static_Site_Importer_Product_Grid_Runtime::register();
// One table-driven served-route regression through the registered runtime hook.
foreach ( array(
	array( 'product', 'accessories/p/x', null, '/accessories/p/x' ),
	array( 'page', 'accessories/p/x', '/about', '/about' ),
	array( 'product', 'https://example.com/../x', null, null ),
) as list( $post_type, $source_route, $incoming, $expected_route ) ) {
	$GLOBALS['ssi_post_types'][42] = $post_type;
	update_post_meta( 42, '_static_site_importer_source_route', $source_route );
	if ( $expected_route !== apply_filters( 'blocks_engine_served_route', $incoming, 42 ) ) {
		throw new RuntimeException( 'Imported product served-route contract failed: ' . $post_type . ' / ' . $source_route );
	}
}
/** Exercise the same action scope as Woo's native variable form. */
function render_variations_form( $rows ) {
	$result = array();
	Static_Site_Importer_Product_Grid_Runtime::open_variation_form();
	foreach ( $rows as $attribute => $expected ) {
		$label = Static_Site_Importer_Product_Grid_Runtime::variation_label( $attribute, $attribute, false );
		$args = Static_Site_Importer_Product_Grid_Runtime::variation_placeholder( array( 'product' => $GLOBALS['product'], 'attribute' => $attribute, 'show_option_none' => 'Choose an option' ) );
		$result[ $attribute ] = array( $label, $args['show_option_none'] );
	}
	Static_Site_Importer_Product_Grid_Runtime::close_variation_form();
	return $result;
}
// Captured wording must survive both direct siblings and text-free wrappers.
$select = '<!-- wp:ssi/authored-select {"name":"variant-option-Size-select","options":[{"label":"\\n Select Size \\n","value":"","valueDeclared":true}]} /-->';
$wording_cases = array(
	'direct sibling' => $select,
	'wrapped select' => '<!-- wp:group {"className":"variant-select-wrapper"} --><div class="variant-select-wrapper">' . $select . '</div><!-- /wp:group -->',
);
foreach ( $wording_cases as $case => $control ) {
	$binding['search_block_markup'] = '<!-- wp:group --><div><!-- wp:paragraph --><p class="variant-option-title">Size:</p><!-- /wp:paragraph -->' . $control . '</div><!-- /wp:group -->';
	$product_row = array( 'slug' => 'stickers', 'bindings' => array( $binding ) );
	$records = Static_Site_Importer_Entity_Materializer_Registry::block_bindings(
		array( 'entities' => array( 'catalog' => array( 'adapter' => Static_Site_Importer_Woo_Product_Seeder::adapter(), 'manifest' => array( 'products' => array( $product_row ) ) ) ) ),
		array( 'catalog' => array( 'products' => array( array( 'slug' => 'stickers', 'id' => 42, 'status' => 'created' ) ) ) )
	);
	$entity = array_merge( $fixture, array( 'variation_wording' => $records[0]['product_presentation']['variation_wording'] ?? array() ) );
	if ( array( 'size' => array( 'label' => 'Size:', 'placeholder' => 'Select Size' ) ) !== $entity['variation_wording'] ) {
		throw new RuntimeException( $case . ': source wording was not captured exactly.' );
	}
	$GLOBALS['product'] = new class {
		public function get_id() { return 42; }
	};
	$rows = array( 'Size' => array( 'Size:', 'Select Size' ), 'Color' => array( 'Color', 'Choose an option' ) );
	if ( render_variations_form( $rows ) !== $rows || 'Size' !== Static_Site_Importer_Product_Grid_Runtime::variation_label( 'Size', 'Size', false ) ) {
		throw new RuntimeException( $case . ': native variation form lost source wording or leaked labels outside the form.' );
	}
	$overlay = Static_Site_Importer_Product_Presentation::capture( $entity );
	if ( $overlay !== Static_Site_Importer_Product_Presentation::validate_overlay( $overlay ) ) {
		throw new RuntimeException( 'Wording receipt did not round trip.' );
	}
	foreach ( array( '<b>Size:</b>', 'Size:&#10;', "Size:\n" ) as $unsafe_text ) {
		$bad = $overlay;
		$bad['variation_wording']['size']['label'] = $unsafe_text;
		if ( null !== Static_Site_Importer_Product_Presentation::validate_overlay( $bad ) ) {
			throw new RuntimeException( 'Non-plain wording accepted.' );
		}
	}
}
// The source's quantity caption and button wording reach the native Woo form
// through product meta; Woo still renders and names the controls.
$purchase = array(
	'entity_kind' => 'add_to_cart_form',
	'controls'    => array(
		array( 'tag' => 'input', 'type' => 'number', 'label' => 'Quantity' ),
		array( 'tag' => 'a', 'type' => 'a', 'role' => 'button', 'text' => "Add to\n Cart" ),
	),
);
Static_Site_Importer_Woo_Product_Seeder::binding_block_markup( $purchase, array( 'id' => 43 ) );
$GLOBALS['product'] = new class {
	public function get_id() { return 43; }
};
ob_start();
foreach ( array( 'before', 'after' ) as $side ) {
	foreach ( $GLOBALS['ssi_filters'][ 'woocommerce_' . $side . '_add_to_cart_quantity' ] ?? array() as $callback ) {
		$callback();
	}
	echo 'before' === $side ? '[native quantity]' : '';
}
$caption = ob_get_clean();
if ( 'Add to Cart' !== apply_filters( 'woocommerce_product_single_add_to_cart_text', 'Add to cart', $GLOBALS['product'] ) || '<div class="ssi-purchase-quantity"><span class="ssi-purchase-quantity-label" aria-hidden="true">Quantity</span>[native quantity]</div>' !== $caption ) {
	throw new RuntimeException( 'Native purchase form lost the source quantity caption or button wording: ' . $caption );
}
$overlay = Static_Site_Importer_Product_Presentation::capture( $purchase );
$bad     = $overlay;

$bad['purchase_wording']['submit']['label'] = '<b>Buy</b>';
if ( $overlay !== Static_Site_Importer_Product_Presentation::validate_overlay( $overlay ) || null !== Static_Site_Importer_Product_Presentation::validate_overlay( $bad ) ) {
	throw new RuntimeException( 'Purchase wording receipt did not round trip exactly.' );
}
// The source's button icon is drawn beside Woo's plain-text caption: a mask that
// follows the text color for a currentColor icon, an image for any other paint.
$icon_entity = static fn( string $markup, string $side = 'before', int $parts = 1 ): array => array(
	'controls'           => array( array( 'tag' => 'button', 'type' => 'submit', 'text' => 'Add to Cart' ) ),
	'presentation_graph' => array(
		'controls'     => array( array( 'index' => 0, 'control' => array( 'styles' => array( 'color' => '#222', 'display' => 'inline-flex', 'gap' => 'calc(.25rem * 2)', 'justify_content' => 'center' ) ) ) ),
		'visual_parts' => array_fill( 0, $parts, array( 'index' => 0, 'kind' => 'inline_svg', 'label_side' => $side, 'markup' => $markup, 'intrinsic_size' => array( 'width' => 24, 'height' => 24 ), 'source_css' => array( 'state' => 'known', 'styles' => array( 'width' => 'calc(.25rem * 4)' ) ) ) ),
	),
);
$bag     = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor"><path d="M3 6h18"></path></svg>';
$overlay = Static_Site_Importer_Product_Presentation::capture( $icon_entity( $bag ) );
$icon    = $overlay['rules']['submit-before'] ?? '';
if ( $overlay !== Static_Site_Importer_Product_Presentation::validate_overlay( $overlay ) || ! str_contains( $icon, 'width:1rem !important;height:24px !important;background:currentColor !important;' ) || ! str_contains( $icon, 'mask:url(data:image/svg+xml,' . rawurlencode( '<svg xmlns="http://www.w3.org/2000/svg" viewBox' ) ) || ! str_contains( $overlay['rules']['submit-row'] ?? '', 'justify-content:center !important;gap:0.5rem !important;' ) ) {
	throw new RuntimeException( 'Purchase button icon was not drawn: ' . wp_json_encode( $overlay ) );
}
$painted = Static_Site_Importer_Product_Presentation::capture( $icon_entity( str_replace( 'currentColor', '#c00', $bag ), 'after' ) );
if ( $painted !== Static_Site_Importer_Product_Presentation::validate_overlay( $painted ) || str_contains( $painted['rules']['submit-after'] ?? 'mask', 'mask' ) || isset( $painted['rules']['submit-before'] ) ) {
	throw new RuntimeException( 'A painted purchase icon must keep its own colors after the caption.' );
}
if ( isset( Static_Site_Importer_Product_Presentation::capture( $icon_entity( $bag, 'before', 2 ) )['rules']['submit-row'] ) || isset( Static_Site_Importer_Product_Presentation::capture( $icon_entity( '<b>x</b>' ) )['rules']['submit-row'] ) ) {
	throw new RuntimeException( 'Only one inline SVG can be drawn as the purchase icon.' );
}
foreach ( array( str_replace( '%3Csvg', 'https://x.test/a.svg', $icon ), $icon . 'color:red !important;', str_replace( 'flex:none', 'position:fixed', $icon ) ) as $forged ) {
	$bad                           = $overlay;
	$bad['rules']['submit-before'] = $forged;
	if ( null !== Static_Site_Importer_Product_Presentation::validate_overlay( $bad ) ) {
		throw new RuntimeException( 'A forged purchase icon rule was accepted.' );
	}
}
// A sliding-door link button paints its cap on the control and its body on the
// caption carrier. One native Woo button draws both: the carrier as a ::before
// layer inset by the control's padding, sprite paths resolved against the
// declaring stylesheet and published as theme asset URLs. A breakpoint that
// repaints the button and clears the carrier restates both paints there.
$sheet   = array( 'source_path' => 'website/files/main.css', 'source_sha256' => str_repeat( 'a', 64 ), 'selector' => '.x', 'condition' => null );
$sliding = array(
	'controls'           => array( array( 'tag' => 'a', 'type' => 'a', 'role' => 'button' ) ),
	'presentation_graph' => array(
		'controls' => array(
			array(
				'index'   => 0,
				'control' => array(
					'styles'     => array( 'background' => 'url(../media/large.png) no-repeat 100% -126px', 'background_image' => 'url(/media/hl.png)', 'color' => '#fff', 'height' => '41px', 'padding' => '0 10px 0 0' ),
					'provenance' => array( $sheet + array( 'properties' => array( 'background', 'background-image', 'color', 'height', 'padding' ) ) ),
				),
				'caption' => array(
					'styles'     => array( 'background' => 'url(../media/large.png) no-repeat 0 0', 'background_image' => 'url(javascript:alert(1))', 'height' => '41px', 'padding' => '0 10px 0 20px' ),
					'provenance' => array( $sheet + array( 'properties' => array( 'background', 'background-image', 'height', 'padding' ) ) ),
				),
			),
		),
		'variants' => array(
			array( 'index' => 0, 'role' => 'control', 'condition' => array( 'kind' => 'media', 'query' => '(max-width:750px)' ), 'style_patch' => array( 'background' => 'linear-gradient(to bottom, #45A2E4 0%,#338FD1 100%)', 'border_radius' => '4px' ) ),
			array( 'index' => 0, 'role' => 'caption', 'condition' => array( 'kind' => 'media', 'query' => '(max-width:750px)' ), 'style_patch' => array( 'background' => 'none' ) ),
		),
	),
);
$overlay = Static_Site_Importer_Product_Presentation::capture( $sliding );
if ( ! $overlay || $overlay !== Static_Site_Importer_Product_Presentation::validate_overlay( $overlay ) ) {
	throw new RuntimeException( 'Sliding-door receipt did not round trip.' );
}
// Production composes overlays into the theme's written stylesheets; sprites resolve to the theme copies.
$writes = Static_Site_Importer_Site_Plan_Persistence::provider_layout_stylesheet_writes(
	array(
		'theme_dir' => '/theme',
		'plan'      => array(
			'assets' => array(
				array( 'source_path' => 'website/media/large.png', 'target_path' => 'assets/website/media/large.png' ),
				array( 'source_path' => 'website/media/hl.png', 'target_path' => 'assets/website/media/hl.png' ),
			),
		),
		'resolved'  => array(
			'writes' => array(
				array( 'target_path' => 'style.css', 'payload' => array( 'data' => '' ) ),
				array( 'target_path' => 'assets/css/editor-style.css', 'payload' => array( 'data' => '' ) ),
				array( 'target_path' => 'functions.php', 'payload' => array( 'data' => '<?php' ) ),
			),
		),
	),
	array( $overlay )
);
// The product rules have their own stylesheet, which only pages showing a product load.
if ( str_contains( $writes['/theme/style.css'], 'ssi-product-' ) || ! str_contains( $writes['/theme/functions.php'], 'assets/css/product-overlays.css' ) ) {
	throw new RuntimeException( 'Product rules must stay out of the stylesheet every page loads.' );
}
$css   = $writes['/theme/assets/css/product-overlays.css'];
$scope = '.' . $overlay['className'] . '.' . $overlay['className'] . ' .single_add_to_cart_button';
if ( ! str_contains( $writes['/theme/assets/css/editor-style.css'], 'url(../../assets/website/media/hl.png)' ) ) {
	throw new RuntimeException( 'Editor stylesheet must resolve sprites from its own directory.' );
}
foreach ( array(
	$scope . '{'         => array( 'background:url(../../assets/website/media/large.png) no-repeat 100% -126px', 'background-image:url(../../assets/website/media/hl.png)', 'color:#fff', 'padding:0px 20px 0px 20px' ),
	$scope . '::before{' => array( 'content:""', 'inset:0px 10px 0px 0px', 'z-index:-1', 'background:url(../../assets/website/media/large.png) no-repeat 0 0' ),
	'@media (max-width:750px){' . $scope . '{' => array( 'background:linear-gradient(to bottom, #45A2E4 0%,#338FD1 100%)', 'border-radius:4px' ),
	'@media (max-width:750px){' . $scope . '::before{' => array( 'background:none' ),
) as $selector => $expected ) {
	$rule = preg_match( '/' . preg_quote( $selector, '/' ) . '([^}]+)\}/', $css, $match ) ? $match[1] : '';
	foreach ( $expected as $declaration ) {
		if ( ! str_contains( $rule, $declaration . ' !important;' ) ) {
			throw new RuntimeException( 'Sliding-door button missing ' . $selector . ' ' . $declaration . ': ' . $rule );
		}
	}
}
if ( str_contains( $css, 'javascript' ) ) {
	throw new RuntimeException( 'Unsafe caption image reached the stylesheet.' );
}
// Icon buttons show the source's icons on Woo's stepper. Woo's glyph gives up its
// room and paint, not its place in the markup. One icon alone is not drawn.
$icon_part  = static fn( int $index, string $path ): array => array(
	'index'      => $index,
	'kind'       => 'inline_svg',
	'markup'     => '<svg viewBox="0 0 24 24" fill="currentColor"><path d="' . $path . '"/></svg>',
	'source_css' => array( 'styles' => array( 'width' => 'calc((24/16)*1em)', 'height' => 'calc((24/16)*1em)' ) ),
);
$icon_steps = $frame_cases['quantity stepper'];
$icon_steps['presentation_graph']['visual_parts'] = array( $icon_part( 1, 'M5 12h15' ), $icon_part( 3, 'M12 5v15' ) );
$icon_capture = Static_Site_Importer_Product_Presentation::capture( $icon_steps );
foreach ( array(
	'quantity-icons' => array( '__button{', 'flex:none !important;grid-template-columns:auto 0 !important;' ),
	'minus-icon'     => array( '__button--minus::before{', 'M5%2012h15' ),
	'plus-icon'      => array( '__button--plus::before{', 'M12%205v15' ),
) as $slot => list( $selector, $declaration ) ) {
	$rule = $icon_capture['rules'][ $slot ] ?? '';
	if ( ! str_contains( $rule, $declaration ) || ! str_contains( $icon_capture['css'], $selector . $rule . '}' ) || ( 'quantity-icons' !== $slot && ! str_contains( $rule, 'width:1.5em !important;height:1.5em !important;background:currentColor !important;-webkit-mask:' ) ) ) {
		throw new RuntimeException( 'Stepper icon not drawn: ' . $slot . ': ' . $rule );
	}
}
if ( $icon_capture !== Static_Site_Importer_Product_Presentation::validate_overlay( $icon_capture ) ) {
	throw new RuntimeException( 'Stepper icon receipt rejected.' );
}
$bad = $icon_capture;
$bad['rules']['quantity-icons'] .= 'position:fixed !important;';
if ( null !== Static_Site_Importer_Product_Presentation::validate_overlay( $bad ) ) {
	throw new RuntimeException( 'Stepper icon slot accepted an unsupported declaration.' );
}
array_pop( $icon_steps['presentation_graph']['visual_parts'] );
if ( array_intersect_key( Static_Site_Importer_Product_Presentation::capture( $icon_steps )['rules'], array_flip( array( 'quantity-icons', 'minus-icon', 'plus-icon' ) ) ) ) {
	throw new RuntimeException( 'One icon alone replaced a glyph.' );
}
// SSI #3239: Cornerstone-shaped stepper (tel qty[] between two default buttons)
// renders a padded pill with source-sized buttons and a bold number.
$cornerstone = array(
	'entity_kind'        => 'add_to_cart_form',
	'controls'           => array(
		array( 'tag' => 'button', 'type' => 'button', 'text' => '-' ),
		array( 'tag' => 'input', 'type' => 'tel', 'name' => 'qty[]', 'inputmode' => 'numeric', 'pattern' => '[0-9]*' ),
		array( 'tag' => 'button', 'type' => 'button', 'text' => '+' ),
		array( 'tag' => 'button', 'type' => 'submit', 'text' => 'Add to cart' ),
	),
	'presentation_graph' => array(
		'schema'       => 'generic/computed-form-presentation/v3',
		'controls'     => array(
			array( 'index' => 0, 'control' => array( 'styles' => array( 'width' => '24px', 'height' => '24px', 'padding' => '0px', 'color' => 'rgb(242,101,34)', 'font_size' => '18px', 'font_family' => 'Inter, sans-serif', 'background_color' => 'rgba(0,0,0,0)', 'border' => '0px none rgb(242,101,34)' ) ) ),
			array( 'index' => 1, 'control' => array( 'styles' => array( 'width' => '37px', 'height' => '24px', 'padding' => '0px', 'border' => '0px none rgb(0,0,0)', 'font_weight' => '700', 'font_size' => '16px', 'text_align' => 'center' ) ) ),
			array( 'index' => 2, 'control' => array( 'styles' => array( 'width' => '24px', 'height' => '24px', 'padding' => '0px', 'color' => 'rgb(242,101,34)', 'font_size' => '18px', 'font_family' => 'Inter, sans-serif', 'background_color' => 'rgba(0,0,0,0)', 'border' => '0px none rgb(242,101,34)' ) ) ),
		),
		'control_rows' => array(
			array(
				'index'   => 0,
				'flow'    => 'inline',
				'styles'  => array( 'display' => 'flex', 'width' => '109px', 'height' => '43px', 'box_sizing' => 'border-box', 'padding_inline' => '12px', 'padding_top' => '9px', 'padding_bottom' => '9px', 'border' => '1px solid rgb(221,221,221)', 'border_radius' => '999px' ),
				'members' => array( array( 'index' => 0 ), array( 'index' => 1 ), array( 'index' => 2 ) ),
			),
		),
		'variants'     => array(
			array( 'index' => 0, 'role' => 'control_row', 'condition' => array( 'kind' => 'media', 'query' => '(max-width:767px)' ), 'style_patch' => array( 'padding' => '6px 10px' ) ),
		),
	),
);
$stepper_capture = Static_Site_Importer_Product_Presentation::capture( $cornerstone );
$stepper_scope   = '.' . ( $stepper_capture['className'] ?? '' ) . '.' . ( $stepper_capture['className'] ?? '' );
foreach ( array(
	'quantity'                         => array( ' input.qty{', array( 'width:37px', 'padding:0px', 'font-weight:700', 'text-align:center', 'min-width:0' ) ),
	'quantity-frame'                   => array( ' form.cart .quantity{', array( 'width:109px', 'height:43px', 'box-sizing:border-box', 'padding-inline:12px', 'padding-top:9px', 'padding-bottom:9px', 'border-radius:999px', 'min-width:0' ) ),
	'quantity-frame@(max-width:767px)' => array( ' form.cart .quantity{', array( 'padding:6px 10px' ) ),
	'quantity-button'                  => array( ' form.cart .quantity .wc-block-components-quantity-selector__button{', array( 'font-size:18px', 'padding:0px', 'width:24px', 'background-color:rgba(0,0,0,0)', 'border:0px none rgb(242,101,34)', 'min-width:0' ) ),
) as $slot => list( $selector, $expected ) ) {
	$rule = $stepper_capture['rules'][ $slot ] ?? '';
	$css  = $stepper_scope . $selector . $rule . '}';
	if ( ! str_contains( $stepper_capture['css'] ?? '', str_contains( $slot, '@' ) ? '@media (max-width:767px){' . $css : $css ) ) {
		throw new RuntimeException( 'Cornerstone stepper rule not published: ' . $slot );
	}
	foreach ( $expected as $declaration ) {
		if ( ! str_contains( $rule, $declaration . ' !important;' ) ) {
			throw new RuntimeException( 'Cornerstone stepper missing ' . $slot . ' ' . $declaration . ': ' . $rule );
		}
	}
}
if ( ! str_contains( $stepper_capture['rules']['layout:simple-row'] ?? '', 'grid-template-columns:109px minmax(0,1fr) !important;' ) ) {
	throw new RuntimeException( 'Stepper quantity track must hold the whole frame.' );
}
if ( $stepper_capture !== Static_Site_Importer_Product_Presentation::validate_overlay( $stepper_capture ) ) {
	throw new RuntimeException( 'Cornerstone stepper receipt rejected.' );
}
$bad = $stepper_capture;
$bad['rules']['quantity-button'] .= 'position:fixed !important;';
if ( null !== Static_Site_Importer_Product_Presentation::validate_overlay( $bad ) ) {
	throw new RuntimeException( 'Stepper button slot accepted an unsupported declaration.' );
}
// SSI #4324: minus and plus written as links without an address, joined to a
// plain text quantity field, become the native stepper. Each button keeps only
// its own borders, so the three cells share their inner lines.
$cell       = array( 'width' => '2.75rem', 'min_width' => '2.75rem', 'height' => '2.75rem', 'border' => '1px solid #e1e1e1' );
$link_steps = array(
	'entity_kind'        => 'add_to_cart_form',
	'controls'           => array(
		array( 'tag' => 'a', 'type' => 'button' ),
		array( 'tag' => 'input', 'type' => 'text', 'name' => 'Quantity' ),
		array( 'tag' => 'a', 'type' => 'button' ),
		array( 'tag' => 'button', 'type' => 'submit', 'text' => 'Add to cart' ),
	),
	'presentation_graph' => array(
		'schema'       => 'generic/computed-form-presentation/v3',
		'controls'     => array(
			array( 'index' => 0, 'control' => array( 'styles' => $cell + array( 'border_right_width' => '0', 'border_right_style' => 'none' ) ) ),
			array( 'index' => 1, 'control' => array( 'styles' => $cell ) ),
			array( 'index' => 2, 'control' => array( 'styles' => $cell + array( 'border_left_width' => '0', 'border_left_style' => 'none' ) ) ),
		),
		'control_rows' => array( array(
			'index'   => 0,
			'styles'  => array( 'display' => 'flex' ),
			'members' => array_map( static fn( int $index ): array => array( 'index' => $index, 'styles' => array( 'width' => '2.75rem' ) ), array( 0, 1, 2 ) ),
		) ),
	),
);
if ( ! str_contains( Static_Site_Importer_Woo_Product_Seeder::binding_block_markup( $link_steps, array( 'id' => 42 ) ), '"quantitySelectorStyle":"stepper"' ) ) {
	throw new RuntimeException( 'Step links beside the quantity did not become the native stepper.' );
}
$link_capture = Static_Site_Importer_Product_Presentation::capture( $link_steps );
$minus        = $link_capture['rules']['quantity-minus'] ?? '';
$plus         = $link_capture['rules']['quantity-plus'] ?? '';
if ( ! str_contains( $minus, 'border-right-style:none' ) || str_contains( $minus, 'border-left' ) || ! str_contains( $plus, 'border-left-style:none' ) || str_contains( $plus, 'border-right' ) || str_contains( $link_capture['rules']['quantity-button'] ?? 'border', 'border' ) ) {
	throw new RuntimeException( 'Joined step buttons must keep their own borders: ' . wp_json_encode( $link_capture['rules'] ) );
}
if ( ! str_contains( $link_capture['rules']['quantity-frame'] ?? '', 'border:0 !important;' ) ) {
	throw new RuntimeException( 'Joined step buttons draw the outline, so the native frame must not.' );
}
if ( ! str_contains( $link_capture['css'], ' .wc-block-components-quantity-selector__button--minus{' . $minus . '}' ) || $link_capture !== Static_Site_Importer_Product_Presentation::validate_overlay( $link_capture ) ) {
	throw new RuntimeException( 'Joined step button receipt rejected.' );
}
$bad = $link_capture;
$bad['rules']['quantity-minus'] .= 'position:fixed !important;';
if ( null !== Static_Site_Importer_Product_Presentation::validate_overlay( $bad ) ) {
	throw new RuntimeException( 'Step button border slot accepted an unsupported declaration.' );
}
foreach ( array(
	'a link that is not typed as a button' => array( 0, array( 'tag' => 'a' ) ),
	'a text field with another name'       => array( 1, array( 'tag' => 'input', 'type' => 'text', 'name' => 'engraving' ) ),
) as $case => list( $index, $control ) ) {
	$other                       = $link_steps;
	$other['controls'][ $index ] = $control;
	if ( Static_Site_Importer_Product_Presentation::quantity_stepper( $other ) ) {
		throw new RuntimeException( 'Not a stepper: ' . $case );
	}
}
// The caption keeps its required marker and its padding, and an icon flank that
// inherits its font gives Woo's glyph the icon's height at the caption's size.
$marked = $cornerstone;
$marked['controls'][1] += array( 'label' => 'Quantity', 'required_text' => '*' );
foreach ( array( 0, 2 ) as $flank ) {
	$marked['presentation_graph']['controls'][ $flank ]['control']['styles'] = array( 'font' => 'inherit', 'padding' => '7px 0' );
	$marked['presentation_graph']['visual_parts'][]                          = array( 'index' => $flank, 'kind' => 'inline_svg', 'intrinsic_size' => array( 'width' => 24, 'height' => 24 ), 'source_css' => array( 'state' => 'known', 'styles' => array( 'height' => 'calc((24/16)*1em)' ) ) );
}
$marked['presentation_graph']['controls'][1]['label'] = array( 'styles' => array( 'font_size' => '14px', 'padding' => '0', 'padding_bottom' => '8px' ) );
$capture = Static_Site_Importer_Product_Presentation::capture( $marked );
if ( 'Quantity *' !== ( $capture['purchase_wording']['quantity']['label'] ?? '' ) ) {
	throw new RuntimeException( 'Quantity caption lost its required marker: ' . wp_json_encode( $capture['purchase_wording'] ?? null ) );
}
if ( ! str_contains( $capture['rules']['quantity-caption'] ?? '', 'padding-bottom:8px !important;' ) ) {
	throw new RuntimeException( 'Quantity caption lost its padding: ' . ( $capture['rules']['quantity-caption'] ?? '' ) );
}
if ( ! str_contains( $capture['rules']['quantity-button'] ?? '', 'font-size:14px !important;line-height:1.5em !important;' ) ) {
	throw new RuntimeException( 'Stepper glyph lost the source icon height: ' . ( $capture['rules']['quantity-button'] ?? '' ) );
}
if ( $capture !== Static_Site_Importer_Product_Presentation::validate_overlay( $capture ) ) {
	throw new RuntimeException( 'Marked stepper receipt rejected.' );
}
// Each icon stands off its outer edge only, in its own button's color. The
// capture shows the start value, where the source disables "fewer": that color
// is the limit's, and the number shows the font around it.
$sided = $marked;
foreach ( array( 0 => array( 'padding_inline_start', '#c7c7c7' ), 2 => array( 'padding_inline_end', '#40362f' ) ) as $flank => list( $side, $color ) ) {
	$sided['presentation_graph']['controls'][ $flank ]['control']['styles'] += array( $side => '4px', 'color' => $color );
	foreach ( $sided['presentation_graph']['visual_parts'] as &$part ) {
		$part['markup'] = '<svg viewBox="0 0 24 24" fill="currentColor"><path d="M5 12h15"/></svg>';
	}
	unset( $part );
}
$sided['controls'][0]['disabled'] = true;
$sided['presentation_graph']['controls'][1]['control']['styles']['font']     = 'inherit';
$sided['presentation_graph']['controls'][1]['label']['styles']['font_family'] = 'Lato,sans-serif';
$capture = Static_Site_Importer_Product_Presentation::capture( $sided );
$paint   = static fn( string $padding, string $color ): string => 'padding:7px 0 !important;' . $padding . ':4px !important;color:' . $color . ' !important;opacity:1 !important;';
foreach ( array(
	'quantity-minus' => $paint( 'padding-inline-start', '#40362f' ),
	'quantity-plus'  => $paint( 'padding-inline-end', '#40362f' ),
	'quantity-limit' => 'color:#c7c7c7 !important;opacity:1 !important;',
	'quantity-stop'  => '--ssi-stop-at-limit:1 !important;',
) as $slot => $expected ) {
	if ( ( $capture['rules'][ $slot ] ?? '' ) !== $expected ) {
		throw new RuntimeException( 'Stepper button lost its own look: ' . $slot . ': ' . ( $capture['rules'][ $slot ] ?? '' ) );
	}
}
if ( str_contains( $capture['rules']['quantity-button'], 'padding' ) || ! str_contains( $capture['css'], '__button--minus:disabled{color:#c7c7c7' ) ) {
	throw new RuntimeException( 'One stepper button gave its padding or limit to the other: ' . $capture['css'] );
}
if ( ! str_contains( $capture['rules']['quantity'], 'font-family:Lato,sans-serif !important;' ) ) {
	throw new RuntimeException( 'The number lost the font it inherits: ' . $capture['rules']['quantity'] );
}
if ( $capture !== Static_Site_Importer_Product_Presentation::validate_overlay( $capture ) ) {
	throw new RuntimeException( 'Sided stepper receipt rejected.' );
}
$bad = $capture;
$bad['rules']['quantity-limit'] .= 'position:fixed !important;';
if ( null !== Static_Site_Importer_Product_Presentation::validate_overlay( $bad ) ) {
	throw new RuntimeException( 'Stepper limit accepted an unsupported declaration.' );
}
// A label may wrap a lone input: its padding surrounds both, not the caption.
unset( $marked['controls'][0], $marked['controls'][2], $marked['presentation_graph']['control_rows'] );
$marked['controls'][1]['type'] = 'number';
if ( str_contains( Static_Site_Importer_Product_Presentation::capture( $marked )['rules']['quantity-caption'] ?? 'padding', 'padding' ) ) {
	throw new RuntimeException( 'A label around a lone input gave its padding to the caption.' );
}
echo "Product presentation passed.\n";
