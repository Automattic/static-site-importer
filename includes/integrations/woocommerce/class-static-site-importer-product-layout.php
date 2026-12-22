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
	public static function with_terms( string $markup, array $product ): string {
		if ( ! str_contains( $markup, '"blocksEngineBreadcrumbTrail"' ) || ! str_contains( $markup, 'wp:woocommerce/product-image-gallery' ) ) {
			return $markup;
		}
		$categories = (array) ( $product['categories'] ?? $product['category_names'] ?? array() );
		foreach ( (array) ( $product['category_paths'] ?? array() ) as $path ) {
			$categories = array_merge( $categories, (array) $path );
		}
		preg_match_all( '~<a\b[^>]*>(.*?)</a>~is', $markup, $links );
		$labels = array_map( static fn( $label ) => trim( html_entity_decode( wp_strip_all_tags( $label ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ), $links[1] );
		$terms  = '';
		foreach ( array( 'product_cat' => $categories, 'product_tag' => (array) ( $product['tags'] ?? array() ) ) as $taxonomy => $values ) {
			$names = array_filter( array_map( static fn( $name ) => is_scalar( $name ) ? trim( (string) $name ) : '', $values ) );
			// An empty tag block can serve later edits. Woo assigns a default category even without a captured one.
			$needed = ( 'product_tag' === $taxonomy && ! $names ) || array_diff( $names, $labels );
			if ( $needed && ! preg_match( '~<!-- wp:post-terms [^>]*"term"\s*:\s*"' . $taxonomy . '"~', $markup ) ) {
				$terms .= get_comment_delimited_block_content( 'core/post-terms', array( 'term' => $taxonomy ), '' );
			}
		}
		if ( '' === $terms ) {
			return $markup;
		}
		$grid = self::grid_path( parse_blocks( $markup ) );
		if ( ! $grid ) {
			return $markup;
		}
		$original = serialize_block( end( $grid ) );
		return str_replace( $original, $original . $terms, $markup );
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
		$header = in_array( 'parts/header.html', $targets, true ) ? '<!-- wp:template-part {"slug":"header","area":"header"} /-->' : '';
		$footer = in_array( 'parts/footer.html', $targets, true ) ? '<!-- wp:template-part {"slug":"footer","area":"footer"} /-->' : '';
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
