<?php
/**
 * Preserve the shared frame of captured WooCommerce product pages.
 *
 * @package StaticSiteImporter
 */

defined( 'ABSPATH' ) || exit;

final class Static_Site_Importer_Product_Layout {
	private const TERMS = '<!-- wp:post-terms {"term":"product_cat"} /--><!-- wp:post-terms {"term":"product_tag"} /-->';

	/** Captured breadcrumb labels resolve by route. Only the remaining document is shared. */
	public static function without_trail( string $markup ): string {
		return preg_replace_callback(
			'/<!-- wp:breadcrumbs (\{.*?\}) \/-->/s',
			static function ( $match ) {
				$attrs = json_decode( $match[1], true );
				if ( empty( $attrs['metadata']['blocksEngineCommerceBreadcrumb'] ) ) {
					return $match[0];
				}
				unset( $attrs['metadata']['blocksEngineBreadcrumbTrail'] );
				return get_comment_delimited_block_content( 'core/breadcrumbs', $attrs, '' );
			},
			$markup
		);
	}

	/** Keep the captured navigation and expose the product's current taxonomy links below the grid. */
	public static function with_terms( string $markup ): string {
		if ( ! str_contains( $markup, '"blocksEngineBreadcrumbTrail"' ) || str_contains( $markup, 'wp:post-terms ' ) || ! str_contains( $markup, 'wp:woocommerce/product-image-gallery' ) ) {
			return $markup;
		}
		$grid = self::grid_path( parse_blocks( $markup ) );
		if ( ! $grid ) {
			return $markup;
		}
		$original = serialize_block( end( $grid ) );
		return str_replace( $original, $original . self::TERMS, $markup );
	}

	/** Use a common gallery and details column only when every captured frame agrees. */
	public static function shared_default( array $documents, string $theme_dir ): ?string {
		if ( count( $documents ) < 2 || is_file( $theme_dir . '/templates/single-product.html' ) ) {
			return null;
		}
		$common = null;
		foreach ( $documents as $markup ) {
			if ( ! str_contains( $markup, self::TERMS ) ) {
				return null;
			}
			$path = self::grid_path( parse_blocks( $markup ) );
			if ( ! $path ) {
				return null;
			}
			$grid    = array_pop( $path );
			$gallery = $grid['innerBlocks'][0];
			$details = $grid['innerBlocks'][1];
			if ( array_diff( array_keys( $gallery['attrs'] ), array( 'className' ) ) || '' !== $gallery['innerHTML'] ) {
				return null;
			}
			$fields = '<!-- wp:post-title {"level":1,"__woocommerceNamespace":"woocommerce/product-title"} /-->'
				. '<!-- wp:woocommerce/product-rating /--><!-- wp:woocommerce/product-price /-->'
				. '<!-- wp:post-excerpt {"__woocommerceNamespace":"woocommerce/product-summary"} /-->'
				. '<!-- wp:woocommerce/add-to-cart-form /--><!-- wp:woocommerce/product-sku /-->'
				. '<!-- wp:woocommerce/product-details /-->';
			$column = self::wrap( $details, $fields );
			if ( null === $column ) {
				return null;
			}
			$frame = self::wrap( $grid, serialize_block( $gallery ) . $column );
			if ( null === $frame ) {
				return null;
			}
			$frame = '<!-- wp:woocommerce/breadcrumbs /--><!-- wp:woocommerce/store-notices /-->' . $frame . self::TERMS;
			foreach ( array_reverse( $path ) as $group ) {
				$frame = self::wrap( $group, $frame );
				if ( null === $frame ) {
					return null;
				}
			}
			if ( null !== $common && $common !== $frame ) {
				return null;
			}
			$common = $frame;
		}
		$header = is_file( $theme_dir . '/parts/header.html' ) ? '<!-- wp:template-part {"slug":"header","area":"header"} /-->' : '';
		$footer = is_file( $theme_dir . '/parts/footer.html' ) ? '<!-- wp:template-part {"slug":"footer","area":"footer"} /-->' : '';
		return $header . $common . $footer;
	}

	/** Find the ancestors of a gallery beside the current product's title and purchase form. */
	private static function grid_path( array $blocks ): array {
		foreach ( $blocks as $block ) {
			if ( 'core/group' !== $block['blockName'] ) {
				continue;
			}
			$children = $block['innerBlocks'];
			if ( 2 === count( $children ) && 'woocommerce/product-image-gallery' === $children[0]['blockName'] && 'core/group' === $children[1]['blockName'] ) {
				$details = serialize_block( $children[1] );
				if ( str_contains( $details, 'wp:post-title ' ) && str_contains( $details, 'wp:woocommerce/add-to-cart-form ' ) ) {
					return array( $block );
				}
			}
			$path = self::grid_path( $children );
			if ( $path ) {
				array_unshift( $path, $block );
				return $path;
			}
		}
		return array();
	}

	/** Only carry plain layout wrappers. Discard every captured child. */
	private static function wrap( array $group, string $content ): ?string {
		$allowed = array( 'className', 'style', 'tagName', 'backgroundColor', 'templateLock', 'metadata', 'layout' );
		if ( array_diff( array_keys( $group['attrs'] ), $allowed ) || preg_match( '/url\s*\(|wordpress-site-plan|bindings/i', $group['innerHTML'] . wp_json_encode( $group['attrs'] ) ) ) {
			return null;
		}
		if ( ! preg_match( '~^<(div|main)(?: (?:class|style)="[^"]*")*>\s*</\\1>$~D', $group['innerHTML'] ) ) {
			return null;
		}
		$open = $group['innerContent'][0];
		$end  = end( $group['innerContent'] );
		return get_comment_delimited_block_content( 'core/group', $group['attrs'], $open . $content . $end );
	}
}
