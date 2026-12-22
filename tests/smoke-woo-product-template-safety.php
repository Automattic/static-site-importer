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
require_once ABSPATH . WPINC . '/block-template-utils.php';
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
if ( $failures ) {
	throw new RuntimeException( implode( "\n", $failures ) );
}
