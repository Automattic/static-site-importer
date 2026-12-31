<?php
/**
 * A captured breadcrumb can use a shorter label than the catalog title.
 *
 * @package StaticSiteImporter
 */

define( 'ABSPATH', rtrim( require __DIR__ . '/fixtures/wordpress-core-root.php', '/' ) . '/' );
define( 'WPINC', 'wp-includes' );
require_once ABSPATH . WPINC . '/plugin.php';
require_once ABSPATH . WPINC . '/load.php';
require_once ABSPATH . WPINC . '/functions.php';
require_once ABSPATH . WPINC . '/formatting.php';
require_once __DIR__ . '/fixtures/core-block-parser.php';
ssi_test_require_core_block_parser( ABSPATH );
require_once __DIR__ . '/fixtures/core-html-api.php';
require_once dirname( __DIR__ ) . '/includes/integrations/woocommerce/class-static-site-importer-product-field-blocks.php';
require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-site-plan-persistence.php';
require_once dirname( __DIR__ ) . '/includes/integrations/woocommerce/class-static-site-importer-woo-plan.php';

$GLOBALS['ssi_assigned_templates'] = array();
if ( ! function_exists( 'update_post_meta' ) ) {
	function update_post_meta( $post, $key, $value ) {
		$GLOBALS['ssi_assigned_templates'][ $post ][ $key ] = $value;
		return true;
	}
}
if ( ! function_exists( 'get_post_meta' ) ) {
	function get_post_meta( $post, $key = '', $single = false ) {
		unset( $single );
		return $GLOBALS['ssi_assigned_templates'][ $post ][ $key ] ?? '';
	}
}
if ( ! function_exists( 'metadata_exists' ) ) {
	function metadata_exists( $type, $post, $key ) {
		unset( $type );
		return isset( $GLOBALS['ssi_assigned_templates'][ $post ][ $key ] );
	}
}

$products = array(
	'north' => array( 101, 'North', 'red', 'Wool', '20cm', '12' ),
	'south' => array( 102, 'South', 'blue', 'Linen', '30cm', '19' ),
);
$failures = array();
foreach ( array( $products, array_reverse( $products, true ) ) as $order ) {
	$original = array();
	$dir      = sys_get_temp_dir() . '/ssi-product-safety-' . bin2hex( random_bytes( 8 ) );
	$state    = array( 'theme_dir' => $dir );
	mkdir( $dir . '/templates', 0700, true );
	try {
		foreach ( $order as $slug => list( $id, $label, $color, $material, $size, $price ) ) {
			$file   = "templates/single-product-$slug.html";
			$markup = <<<HTML
<!-- wp:breadcrumbs {"metadata":{"blocksEngineBreadcrumbTrail":[{"label":"$label","route":null}],"blocksEngineCommerceBreadcrumb":true}} /-->
<!-- wp:post-title /-->
<!-- wp:paragraph {"style":{"color":{"text":"$color"}}} --><p style="color:$color"><mark>$material</mark> $size $$price <a href="/guide/$slug">Guide</a></p><!-- /wp:paragraph -->
<!-- wp:woocommerce/single-product --><div class="wp-block-woocommerce-single-product"><!-- wp:woocommerce/add-to-cart-form /--></div><!-- /wp:woocommerce/single-product -->
HTML;
			file_put_contents( "$dir/$file", $markup );
			$original[ $slug ]            = $markup;
			$state['source_ids'][ $slug ] = $id;
			$state['ordered_pages'][]     = array(
				'source_path'     => $slug,
				'post_type'       => 'product',
				'product_data'    => array( 'name' => "$label Scarf", 'description' => $material, 'regular_price' => $price ),
				'served_template' => $file,
			);
		}
		if ( true !== Static_Site_Importer_Woo_Plan::share_product_templates( $state ) ) {
			throw new RuntimeException( 'Product template sharing failed.' );
		}
		foreach ( get_template_hierarchy( 'single-product-catalog-only', false, 'single-product' ) as $template ) {
			if ( is_file( "$dir/templates/$template.html" ) ) {
				$failures[] = array_key_first( $order ) . " first: catalog-only product inherits $template.";
				break;
			}
		}
		foreach ( $state['ordered_pages'] as $page ) {
			$slug = $page['source_path'];
			if ( "templates/single-product-$slug.html" !== $page['served_template'] || $original[ $slug ] !== Static_Site_Importer_Site_Plan_Persistence::served_document( $state, $page ) ) {
				$failures[] = "$slug lost its own details or purchase form.";
			}
		}
	} finally {
		foreach ( glob( "$dir/templates/*.html" ) as $file ) {
			unlink( $file );
		}
		rmdir( "$dir/templates" );
		rmdir( $dir );
	}
}

$trail   = '<!-- wp:breadcrumbs {"metadata":{"blocksEngineBreadcrumbTrail":[{"label":"Shop","route":"/#catalog"},{"label":"North","route":null}],"blocksEngineCommerceBreadcrumb":true}} /-->';
$title   = '<!-- wp:post-title /-->';
$cart    = '<!-- wp:woocommerce/add-to-cart-form /-->';
$gallery = '<!-- wp:woocommerce/product-image-gallery /-->';
$grid    = '<!-- wp:group {"className":"columns"} --><div class="wp-block-group columns">' . $gallery . '<!-- wp:group --><div class="wp-block-group">' . $title;
$end     = $cart . '</div><!-- /wp:group --></div><!-- /wp:group -->';
$cases   = array(
	'bound'  => array( $trail . $title . $cart, str_replace( 'North', 'South', $trail ) . $title . $cart ),
	'subset' => array(
		$title . '<!-- wp:paragraph --><p><a href="/help">Guide</a></p><!-- /wp:paragraph -->',
		$trail . $title . '<!-- wp:paragraph --><p><a href="/south">Guide</a></p><!-- /wp:paragraph -->',
	),
	'grid'   => array(
		$trail . $grid . '<!-- wp:paragraph --><p>Wool</p><!-- /wp:paragraph -->' . $end,
		str_replace( 'North', 'South', $trail ) . $grid . '<!-- wp:paragraph --><p>Linen</p><!-- /wp:paragraph -->' . $end,
	),
);
// The same literal details on every page: one assigned template serves these
// products, but a new product must not inherit their stock or description.
$literal        = $title . '<!-- wp:paragraph --><p>Only 1 available. <a href="/faq">Sizing</a></p><!-- /wp:paragraph -->' . $cart;
$cases['alike'] = array( $trail . $literal, str_replace( 'North', 'South', $trail ) . $literal );
// The same details inside a common grid still leave new products a live layout.
$cases['alike-grid']   = array( $trail . $grid . '<!-- wp:paragraph --><p>Only 1 available</p><!-- /wp:paragraph -->' . $end, str_replace( 'North', 'South', $trail ) . $grid . '<!-- wp:paragraph --><p>Only 1 available</p><!-- /wp:paragraph -->' . $end );
$cases['different']    = $cases['grid'];
$cases['different'][1] = str_replace( 'columns', 'stacked', $cases['grid'][1] );
$cases['styled']       = array( $cases['bound'][0], str_replace( $title, '<!-- wp:post-title {"className":"special"} /-->', $cases['bound'][1] ) );
$cases['linked'] = array_map( static fn( $html ) => str_replace( '<p>', '<p><a href="/shop/winter">Winter</a>', $html ), $cases['grid'] );
$cases['plain']  = array( $trail . $grid . $end, str_replace( 'North', 'South', $trail ) . $grid . $end );
$terms           = '<!-- wp:post-terms {"term":"product_cat"} /--><!-- wp:post-terms {"term":"product_tag"} /-->';
$cases['terms']  = array_map( static fn( $html ) => $html . $terms, $cases['plain'] );
foreach ( $cases['grid'] as $index => $document ) {
	$marker  = 0 === $index ? 'aaaaaaaaaaaa' : 'bbbbbbbbbbbb';
	$wrapped = '<!-- wp:group {"className":"photo","style":{"@mobile":{"layout":{"columnSpan":2}}}} --><div class="wp-block-group photo">'
		. '<!-- wp:woocommerce/product-image-gallery {"className":"ssi-product-' . $marker . '"} /--></div><!-- /wp:group -->';
	$cases['wrapped'][] = str_replace( $gallery, $wrapped, $document );
	$cases['pinned'][]  = str_replace( $gallery, str_replace( '{"className":"ssi-product-', '{"productId":5,"className":"ssi-product-', $wrapped ), $document );
}
foreach ( array( 'direct-style' => 'grid', 'wrapped-style' => 'wrapped' ) as $case => $source ) {
	$cases[ $case ] = array_map(
		static fn( $document ) => preg_replace( '~wp:woocommerce/product-image-gallery(?: \{.*?\})? /-->~', 'wp:woocommerce/product-image-gallery {"align":"wide"} /-->', $document ),
		$cases[ $source ]
	);
}
$reset          = Static_Site_Importer_Product_Presentation::gallery_width_reset()['className'];
$cases['reset'] = preg_replace( '/ssi-product-[a-f0-9]{12}/', $reset, $cases['wrapped'] );
foreach ( $cases as $case => $documents ) {
	$dir   = sys_get_temp_dir() . '/ssi-layout-' . bin2hex( random_bytes( 8 ) );
	$state = array( 'theme_dir' => $dir );
	mkdir( $dir . '/templates', 0700, true );
	try {
		if ( 'grid' === $case ) {
			$state['resolved']['writes'] = array(
				array( 'target_path' => 'parts/header.html' ),
				array( 'target_path' => 'parts/footer.html' ),
			);
		}
		if ( str_starts_with( $case, 'alike' ) ) {
			$state['resolved']['writes'] = array(
				array(
					'target_path' => 'theme.json',
					'payload'     => array( 'encoding' => 'utf8', 'data' => '{"version":3}' ),
				),
			);
		}
		foreach ( $documents as $index => $document ) {
			$file = "templates/single-product-$index.html";
			$page = array(
				'source_path'     => "item-$index",
				'post_type'       => 'product',
				'product_data'    => array( 'name' => "Scarf $index", 'categories' => array( 'Winter', 'Sale' ), 'tags' => array( 'Woven' ) ),
				'served_template' => $file,
			);
			$state['ordered_pages'][]            = $page;
			$state['source_ids']["item-$index"] = 201 + $index;
			file_put_contents( "$dir/$file", Static_Site_Importer_Woo_Plan::bind_document( $document, 'product', $state, $page ) );
		}
		if ( true !== Static_Site_Importer_Woo_Plan::share_product_templates( $state ) ) {
			throw new RuntimeException( 'Layout sharing failed.' );
		}
		$default = "$dir/templates/single-product.html";
		$markup  = is_file( $default ) ? file_get_contents( $default ) : '';
		$second  = Static_Site_Importer_Site_Plan_Persistence::served_document( $state, $state['ordered_pages'][1] );
		// The page is the captured one, with a place for WooCommerce's messages.
		$own_page = str_replace( $cart, '<!-- wp:woocommerce/store-notices /-->' . $cart, $documents[1] );
		if ( 1 < substr_count( $markup, 'wp:woocommerce/store-notices' ) ) {
			$failures[] = "$case: the default needs one place for messages.";
		}
		if ( 'wrapped' === $case && ( ! str_contains( $markup, '"columnSpan":2' ) || ! str_contains( $markup, 'wp-block-group photo' ) || ! str_contains( $markup, 'wp:woocommerce/product-image-gallery' ) || preg_match( '/aaaaaaaaaaaa|bbbbbbbbbbbb/', $markup ) || ! str_contains( $second, 'bbbbbbbbbbbb' ) ) ) {
			$failures[] = 'Keep gallery placement without sharing a product presentation.';
		}
		if ( 'reset' === $case && ! str_contains( $markup, $reset ) ) {
			$failures[] = 'A shared gallery needs the provider width reset.';
		}
		if ( in_array( $case, array( 'direct-style', 'wrapped-style' ), true ) && ( ! str_contains( $second, '"align":"wide"' ) || '' !== $markup ) ) {
			$failures[] = "$case should keep its alignment on the product only.";
		}
		if ( 'pinned' === $case && '' !== $markup ) {
			$failures[] = 'A gallery with a fixed product must not supply the default.';
		}
		if ( 'terms' === $case ) {
			if ( ! str_ends_with( $markup, $terms ) || $second !== $markup ) {
				$failures[] = 'Existing live category and tag blocks must survive sharing.';
			}
		} elseif ( str_contains( $markup . $second, 'wp:post-terms' ) ) {
			$failures[] = "$case added public links for catalog data.";
		}
		if ( 'linked' === $case && ( $own_page !== $second || str_contains( $markup, '/shop/winter' ) ) ) {
			$failures[] = 'Keep the source archive link and breadcrumb only on the captured product.';
		}
		if ( in_array( $case, array( 'bound', 'plain' ), true ) && ( ! str_contains( $markup, $cart ) || $second !== $markup ) ) {
			$failures[] = 'Fully bound products with different breadcrumb labels should share.';
		}
		if ( 'alike-grid' === $case && ( ! str_contains( $markup, 'wp:woocommerce/product-price' ) || str_contains( $markup, 'Only 1' ) ) ) {
			$failures[] = 'A common grid should give new products live fields.';
		}
		if ( str_starts_with( $case, 'alike' ) ) {
			$served = array_unique( array_column( $state['ordered_pages'], 'served_template' ) );
			if ( 1 !== count( $served ) || ! str_starts_with( $served[0], 'templates/single-product-shared-' ) || basename( $served[0], '.html' ) !== get_post_meta( 202, '_wp_page_template', true ) || ! str_contains( $second, 'Only 1 available' ) ) {
				$failures[] = 'Products that differ only in their breadcrumb label should share one template.';
			}
			if ( 'alike' === $case && '' !== $markup ) {
				$failures[] = 'Literal details must not supply the default for new products.';
			}
		}
		if ( 'subset' === $case && ( ! str_contains( $markup, '/help' ) || ! str_contains( $second, '/south' ) ) ) {
			$failures[] = 'Matching words must not replace a product guide link.';
		}
		if ( 'styled' === $case && ! str_contains( $second, 'special' ) ) {
			$failures[] = 'Different title styling must survive sharing.';
		}
		if ( 'different' === $case && '' !== $markup ) {
			$failures[] = 'Conflicting gallery layouts must not supply a default.';
		}
		if ( 'grid' === $case ) {
			if ( ! str_contains( $markup, '"slug":"header"' ) || ! str_contains( $markup, '"slug":"footer"' ) ) {
				$failures[] = 'New products need the planned header and footer before parts are written.';
			}
			file_put_contents( $default, 'stale' );
			$state['applied']['files'] = array();
			if ( true !== Static_Site_Importer_Woo_Plan::share_product_templates( $state ) || $markup !== file_get_contents( $default ) ) {
				$failures[] = 'Reimport must refresh the generated default.';
			}
			if ( ! str_contains( $markup, 'wp-block-group columns' ) || ! str_contains( $markup, $gallery ) || ! str_contains( $markup, $cart ) || ! str_contains( $markup, 'woocommerce/product-price' ) || preg_match( '/North|South|Wool|Linen/', $markup ) ) {
				$failures[] = 'The default must keep the shared grid and use live fields only.';
			}
			if ( $own_page !== $second ) {
				$failures[] = 'Keep the original breadcrumb, destination and details.';
			}
		}
	} finally {
		foreach ( glob( "$dir/templates/*.html" ) as $file ) {
			unlink( $file );
		}
		rmdir( "$dir/templates" );
		rmdir( $dir );
	}
}
// One captured product still shows the frame its next product needs. Labels,
// icons, links and the photo drawn as a fixed picture in another viewport's
// copy stay with the captured product; its wrappers and live fields carry over.
$fields = static fn( string $photo, string $extra = '' ): string => '<!-- wp:group {"className":"page-frame"} --><div class="wp-block-group page-frame">'
	. '<!-- wp:group {"className":"tools"} --><div class="wp-block-group tools">' . $trail . '<!-- wp:image --><figure class="wp-block-image"><img src="/arrow.svg" alt=""/></figure><!-- /wp:image --></div><!-- /wp:group -->'
	. '<!-- wp:group {"className":"media"} --><div class="wp-block-group media">' . $photo . '<!-- wp:group {"className":"spacer"} --><div class="wp-block-group spacer"></div><!-- /wp:group --></div><!-- /wp:group -->'
	. $title . '<!-- wp:woocommerce/product-price /-->'
	. '<!-- wp:group {"className":"note"} --><div class="wp-block-group note"><!-- wp:paragraph --><p>Knitted by hand. <a href="/guide">Sizing</a></p><!-- /wp:paragraph --></div><!-- /wp:group -->'
	. '<!-- wp:woocommerce/single-product --><div class="wp-block-woocommerce-single-product">' . $cart . '</div><!-- /wp:woocommerce/single-product --><!-- wp:post-content /-->' . $extra
	. '</div><!-- /wp:group -->';
$live    = '<!-- wp:group {"className":"photo"} --><div class="wp-block-group photo">' . $gallery . '</div><!-- /wp:group -->';
$fixed   = '<!-- wp:image --><figure class="wp-block-image"><img src="/scarf.jpg" alt=""/></figure><!-- /wp:image -->';
$shell   = static fn( string $copies ): string => '<!-- wp:template-part {"slug":"header"} /--><!-- wp:group {"tagName":"main"} --><main class="wp-block-group"><!-- wp:paragraph --><p>Top of page</p><!-- /wp:paragraph -->' . $copies . '</main><!-- /wp:group --><!-- wp:template-part {"slug":"footer"} /-->';
// Wrappers folded into one generated block still frame the page.
$folded  = static fn( string $markup ): string => '<!-- wp:ssi-shop/layout-shell {"wrappers":[{"tagName":"div","attributes":{"class":"wp-block-group outer"}},{"tagName":"div","attributes":{"class":"wp-block-group inner"}}]} --><div class="wp-block-group outer"><div class="wp-block-group inner">' . $markup . '</div></div><!-- /wp:ssi-shop/layout-shell -->';
$cover   = '<!-- wp:cover --><div class="wp-block-cover"><div class="wp-block-cover__inner-container">' . $live . '</div></div><!-- /wp:cover -->';
$singles = array(
	'one copy'             => array( $shell( $fields( $live ) ), 1 ),
	'one copy per screen'  => array( $shell( $fields( $live ) . $fields( $fixed ) ), 2 ),
	'folded wrappers'      => array( $shell( $folded( $fields( $folded( $live ) ) ) . $fields( $folded( $fixed ) ) ), 2 ),
	'an unknown wrapper'   => array( $shell( $fields( $cover ) ), 0 ),
	'no purchase form'     => array( $shell( str_replace( $cart, '', $fields( $live ) ) ), 0 ),
	'no photo'             => array( $shell( $fields( $fixed ) ), 0 ),
	'a pinned product'     => array( $shell( $fields( $live, '<!-- wp:woocommerce/product-price {"productId":5} /-->' ) ), 0 ),
	'a product background' => array( str_replace( '<div class="wp-block-group page-frame">', '<div class="wp-block-group page-frame" style="background-image:url(/scarf.jpg)">', $shell( $fields( $live ) ) ), 0 ),
);
foreach ( $singles as $case => list( $document, $copies ) ) {
	$dir  = sys_get_temp_dir() . '/ssi-single-' . bin2hex( random_bytes( 8 ) );
	$file = 'templates/single-product-north.html';
	mkdir( $dir . '/templates', 0700, true );
	$state = array(
		'theme_dir'     => $dir,
		'source_ids'    => array( 'north' => 301 ),
		'ordered_pages' => array(
			array(
				'source_path'     => 'north',
				'post_type'       => 'product',
				'product_data'    => array( 'name' => 'North Scarf' ),
				'served_template' => $file,
			),
		),
	);
	try {
		file_put_contents( "$dir/$file", $document );
		if ( true !== Static_Site_Importer_Woo_Plan::share_product_templates( $state ) ) {
			throw new RuntimeException( 'Default layout failed.' );
		}
		$markup = is_file( "$dir/templates/single-product.html" ) ? file_get_contents( "$dir/templates/single-product.html" ) : '';
		if ( file_get_contents( "$dir/$file" ) !== $document || $file !== $state['ordered_pages'][0]['served_template'] ) {
			$failures[] = "$case: the captured product must keep its own page.";
		}
		if ( 0 === $copies ) {
			if ( '' !== $markup ) {
				$failures[] = "$case must not supply the default.";
			}
			continue;
		}
		foreach ( array( 'wp-block-group page-frame', 'wp-block-group media', 'wp-block-group spacer', $gallery, $title, $cart, 'wp:woocommerce/product-price', 'wp:post-content', 'wp:breadcrumbs' ) as $needle ) {
			if ( $copies !== substr_count( $markup, $needle ) ) {
				$failures[] = "$case: every copy of the default needs $needle.";
			}
		}
		if ( ! str_contains( $markup, '"slug":"header"' ) || ! str_contains( $markup, '"slug":"footer"' ) ) {
			$failures[] = "$case: the default needs the header and footer.";
		}
		if ( preg_match( '/North|Top of page|Knitted|href=|src=|class="wp-block-group note"/', $markup ) || serialize_blocks( parse_blocks( $markup ) ) !== $markup ) {
			$failures[] = "$case: the default holds a fixed detail of the captured product.";
		}
	} finally {
		foreach ( glob( "$dir/templates/*.html" ) as $written ) {
			unlink( $written );
		}
		rmdir( "$dir/templates" );
		rmdir( $dir );
	}
}
if ( $failures ) {
	throw new RuntimeException( implode( "\n", $failures ) );
}
