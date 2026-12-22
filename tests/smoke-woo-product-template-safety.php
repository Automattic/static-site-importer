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

$trail   = '<!-- wp:breadcrumbs {"metadata":{"blocksEngineBreadcrumbTrail":[{"label":"North","route":null}],"blocksEngineCommerceBreadcrumb":true}} /-->';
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
$cases['different']    = $cases['grid'];
$cases['different'][1] = str_replace( 'columns', 'stacked', $cases['grid'][1] );
$cases['styled']       = array( $cases['bound'][0], str_replace( $title, '<!-- wp:post-title {"className":"special"} /-->', $cases['bound'][1] ) );
$cases['no-category'] = $cases['grid'];
$cases['linked']      = array_map( static fn( $html ) => str_replace( '<p>', '<p><a href="/shop/winter">Winter</a>', $html ), $cases['grid'] );
$cases['partial']     = $cases['linked'];
$cases['future-tags'] = array( $trail . $grid . $end, str_replace( 'North', 'South', $trail ) . $grid . $end );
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
if ( method_exists( Static_Site_Importer_Product_Presentation::class, 'gallery_width_reset' ) ) {
	$reset          = Static_Site_Importer_Product_Presentation::gallery_width_reset()['className'];
	$cases['reset'] = preg_replace( '/ssi-product-[a-f0-9]{12}/', $reset, $cases['wrapped'] );
}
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
		foreach ( $documents as $index => $document ) {
			$file = "templates/single-product-$index.html";
			$page = array(
				'source_path'     => "item-$index",
				'post_type'       => 'product',
				'product_data'    => array( 'name' => "Scarf $index", 'categories' => 'no-category' === $case ? array() : array( 'Winter' ) ),
				'served_template' => $file,
			);
			if ( in_array( $case, array( 'linked', 'no-category' ), true ) ) {
				$page['product_data']['tags'] = array( 'Woven' );
			}
			if ( 'partial' === $case ) {
				$page['product_data']['categories'][] = 'Sale';
			}
			$state['ordered_pages'][] = $page;
			file_put_contents( "$dir/$file", Static_Site_Importer_Woo_Plan::bind_document( $document, 'product', $state, $page ) );
		}
		if ( true !== Static_Site_Importer_Woo_Plan::share_product_templates( $state ) ) {
			throw new RuntimeException( 'Layout sharing failed.' );
		}
		$default = "$dir/templates/single-product.html";
		$markup  = is_file( $default ) ? file_get_contents( $default ) : '';
		$second  = Static_Site_Importer_Site_Plan_Persistence::served_document( $state, $state['ordered_pages'][1] );
		if ( 'wrapped' === $case && ( ! str_contains( $markup, '"columnSpan":2' ) || ! str_contains( $markup, 'wp-block-group photo' ) || ! str_contains( $markup, 'wp:woocommerce/product-image-gallery' ) || preg_match( '/aaaaaaaaaaaa|bbbbbbbbbbbb/', $markup ) || ! str_contains( $second, 'product_cat' ) || ! str_contains( $second, 'bbbbbbbbbbbb' ) ) ) {
			$failures[] = 'Keep gallery placement and live terms without sharing a product presentation.';
		}
		if ( 'reset' === $case && ! str_contains( $markup, $reset ) ) {
			$failures[] = 'A shared gallery needs the provider width reset.';
		}
		if ( in_array( $case, array( 'direct-style', 'wrapped-style' ), true ) && ( ! str_contains( $second, 'product_cat' ) || ! str_contains( $second, '"align":"wide"' ) || '' !== $markup ) ) {
			$failures[] = "$case should keep its terms and alignment on the product only.";
		}
		if ( 'pinned' === $case && '' !== $markup ) {
			$failures[] = 'A gallery with a fixed product must not supply the default.';
		}
		if ( 'future-tags' === $case && ( ! str_contains( $markup, 'product_tag' ) || $second !== $markup ) ) {
			$failures[] = 'A shared template must show tags added after import.';
		}
		if ( 'bound' === $case && ( ! str_contains( $markup, $cart ) || $second !== $markup ) ) {
			$failures[] = 'Fully bound products with different breadcrumb labels should share.';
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
		if ( in_array( $case, array( 'linked', 'no-category' ), true ) && ( str_contains( $second, 'product_cat' ) || ! str_contains( $second, 'product_tag' ) ) ) {
			$failures[] = "$case must keep tag links without adding a category.";
		}
		if ( 'partial' === $case && ! str_contains( $second, 'product_cat' ) ) {
			$failures[] = 'One existing category link must not suppress other categories.';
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
			if ( ! str_contains( $second, 'Linen' ) || ! str_contains( $second, 'product_cat' ) || ! str_contains( $markup, 'product_cat' ) ) {
				$failures[] = 'Both the captured and new product need live category links.';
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
if ( $failures ) {
	throw new RuntimeException( implode( "\n", $failures ) );
}
