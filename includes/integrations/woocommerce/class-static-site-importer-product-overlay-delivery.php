<?php
/**
 * Product overlay stylesheet delivery.
 *
 * @package StaticSiteImporter
 */

defined( 'ABSPATH' ) || exit;

/** Enqueues the captured product rules only where a block carries a product scope. */
final class Static_Site_Importer_Product_Overlay_Delivery {
	/**
	 * Generate theme code that watches rendered blocks for a product scope.
	 *
	 * @param string $delivery Portable delivery (none).
	 * @param string $target Theme-relative product stylesheet.
	 */
	public static function delivery( string $delivery, string $target ): string {
		$file = var_export( $target, true ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Encode the generated path as a PHP literal.
		return <<<PHP

/* Static Site Importer product styles. */
\$ssi_product_rendered = false;
add_filter( 'render_block', static function ( string \$html ) use ( &\$ssi_product_rendered ): string {
	\$ssi_product_rendered = \$ssi_product_rendered || 1 === preg_match( '/\\bssi-product-[a-f0-9]{12}\\b/', \$html );
	return \$html;
}, PHP_INT_MAX );
add_action( 'wp_enqueue_scripts', static function () use ( &\$ssi_product_rendered ): void {
	\$enqueue_products = static function () use ( &\$ssi_product_rendered ): void {
		if ( \$ssi_product_rendered ) {
			wp_enqueue_style( 'static-site-importer-product-overlays', get_theme_file_uri( {$file} ), array( 'static-site-importer-theme' ), wp_get_theme()->get( 'Version' ) );
		}
	};
	// Block templates render before wp_head; classic templates render their body later.
	if ( wp_is_block_theme() ) {
		\$enqueue_products();
	} else {
		add_action( 'wp_footer', \$enqueue_products, 19 );
	}
}, 21 );

PHP;
	}
}
