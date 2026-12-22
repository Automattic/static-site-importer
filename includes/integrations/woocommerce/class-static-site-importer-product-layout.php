<?php
/**
 * Preserve the shared frame of captured WooCommerce product pages.
 *
 * @package StaticSiteImporter
 */

defined( 'ABSPATH' ) || exit;

final class Static_Site_Importer_Product_Layout {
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

	/** Use a common gallery and details column only when every captured frame agrees. */
	public static function shared_default( array $documents, array $state ): ?string {
		$targets = array_column( $state['resolved']['writes'] ?? array(), 'target_path' );
		if ( count( $documents ) < 2 || in_array( 'templates/single-product.html', $targets, true ) ) {
			return null;
		}
		$common = null;
		foreach ( $documents as $markup ) {
			if ( ! str_contains( $markup, '"blocksEngineBreadcrumbTrail"' ) ) {
				return null;
			}
			$path = self::grid_path( parse_blocks( $markup ) );
			if ( ! $path ) {
				return null;
			}
			$grid    = array_pop( $path );
			$gallery = self::gallery_markup( $grid['innerBlocks'][0] );
			$details = $grid['innerBlocks'][1];
			if ( null === $gallery ) {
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
			$frame = self::wrap( $grid, $gallery . $column );
			if ( null === $frame ) {
				return null;
			}
			$frame = '<!-- wp:woocommerce/breadcrumbs /--><!-- wp:woocommerce/store-notices /-->' . $frame;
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
		$header = in_array( 'parts/header.html', $targets, true ) ? '<!-- wp:template-part {"slug":"header","area":"header"} /-->' : '';
		$footer = in_array( 'parts/footer.html', $targets, true ) ? '<!-- wp:template-part {"slug":"footer","area":"footer"} /-->' : '';
		return $header . $common . $footer;
	}

	/** A single gallery can sit inside a Group that owns its responsive placement. */
	private static function gallery_markup( array $block ): ?string {
		$wrapped = 'core/group' === $block['blockName'];
		if ( $wrapped && 1 !== count( $block['innerBlocks'] ) ) {
			return null;
		}
		$gallery = $wrapped ? $block['innerBlocks'][0] : $block;
		if ( 'woocommerce/product-image-gallery' !== $gallery['blockName'] || $gallery['innerBlocks'] || '' !== $gallery['innerHTML'] || array_diff( array_keys( $gallery['attrs'] ), array( 'className' ) ) ) {
			return null;
		}
		if ( ! is_string( $gallery['attrs']['className'] ?? '' ) ) {
			return null;
		}
		if ( ! $wrapped ) {
			return serialize_block( $gallery );
		}
		// Only the provider's common width reset belongs on a new product.
		$class = $gallery['attrs']['className'] ?? '';
		if ( '' !== $class ) {
			if ( ! preg_match( '/^ssi-product-[a-f0-9]{12}$/D', $class ) ) {
				return null;
			}
			$reset = method_exists( Static_Site_Importer_Product_Presentation::class, 'gallery_width_reset' ) ? Static_Site_Importer_Product_Presentation::gallery_width_reset() : array();
			if ( $class !== ( $reset['className'] ?? '' ) ) {
				unset( $gallery['attrs']['className'] );
			}
		}
		return self::wrap( $block, serialize_block( $gallery ) );
	}

	/** Find the ancestors of a gallery beside the current product's title and purchase form. */
	private static function grid_path( array $blocks ): array {
		foreach ( $blocks as $block ) {
			if ( 'core/group' !== $block['blockName'] ) {
				continue;
			}
			$children = $block['innerBlocks'];
			$first = $children[0] ?? array();
			if ( 'core/group' === ( $first['blockName'] ?? '' ) && 1 === count( $first['innerBlocks'] ) ) {
				$first = $first['innerBlocks'][0];
			}
			if ( 2 === count( $children ) && 'core/group' === $children[1]['blockName'] && 'woocommerce/product-image-gallery' === $first['blockName'] ) {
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
