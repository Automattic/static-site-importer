<?php
/**
 * Preserve the shared frame of captured WooCommerce product pages.
 *
 * @package StaticSiteImporter
 */

defined( 'ABSPATH' ) || exit;

final class Static_Site_Importer_Product_Layout {
	/** Wrappers a frame may carry. */
	private const FRAME_WRAPPERS = array( 'core/group', 'core/columns', 'core/column', 'core/buttons', 'woocommerce/single-product' );

	/** Blocks that read the current product or the site when they render. */
	private const LIVE_BLOCKS = array( 'core/template-part', 'core/navigation', 'core/breadcrumbs', 'core/post-title', 'core/post-content', 'core/post-excerpt', 'core/post-terms', 'woocommerce/breadcrumbs', 'woocommerce/store-notices', 'woocommerce/product-image-gallery', 'woocommerce/product-price', 'woocommerce/product-rating', 'woocommerce/product-sku', 'woocommerce/product-details', 'woocommerce/add-to-cart-form' );

	/** Fields each drawing of the page needs before other products can use it. */
	private const FRAME_FIELDS = array( 'core/post-title', 'woocommerce/product-price', 'woocommerce/product-image-gallery', 'woocommerce/add-to-cart-form' );

	/**
	 * Give a captured product page the place where WooCommerce answers a
	 * purchase: without it, "Add to cart" adds the product and says nothing.
	 * WooCommerce prints a message once, so one block above everything a screen
	 * size draws on its own serves them all: at the top of the page's main
	 * region, or else of the block that holds every purchase form.
	 */
	public static function with_store_notices( string $markup ): string {
		if ( ! str_contains( $markup, 'wp:woocommerce/add-to-cart-form' ) || str_contains( $markup, 'wp:woocommerce/store-notices' ) ) {
			return $markup;
		}
		return serialize_blocks( self::place_store_notices( parse_blocks( $markup ) ) );
	}

	private static function place_store_notices( array $blocks ): array {
		$notices = parse_blocks( '<!-- wp:woocommerce/store-notices /-->' )[0];
		$blocks  = array_values( $blocks );
		$forms   = array();
		foreach ( $blocks as $index => $block ) {
			if ( self::count_field( array( $block ), 'woocommerce/add-to-cart-form' ) ) {
				$forms[] = (int) $index;
			}
		}
		$block = $blocks[ $forms[0] ];
		// A bound form is recorded with the product block around it: keep both as they are.
		if ( 1 < count( $forms ) || in_array( $block['blockName'], array( 'woocommerce/single-product', 'woocommerce/add-to-cart-form' ), true ) ) {
			array_splice( $blocks, $forms[0], 0, array( $notices ) );
			return $blocks;
		}
		$placed = 'main' === ( $block['attrs']['tagName'] ?? '' ) ? array_merge( array( $notices ), $block['innerBlocks'] ) : self::place_store_notices( $block['innerBlocks'] );
		// One child more than before: its slot goes where the child did.
		$at    = 0;
		$count = count( $block['innerBlocks'] );
		while ( $at < $count && $placed[ $at ] === $block['innerBlocks'][ $at ] ) {
			++$at;
		}
		if ( count( $placed ) > $count ) {
			$slots = array_keys( $block['innerContent'], null, true );
			array_splice( $block['innerContent'], (int) $slots[ $at ], 0, array( null ) );
		}
		$block['innerBlocks'] = $placed;
		$blocks[ $forms[0] ]  = $block;
		return $blocks;
	}

	/** Captured breadcrumb labels resolve by route. Only the remaining document is shared. */
	public static function without_trail( string $markup ): string {
		return preg_replace_callback(
			'/<!-- wp:breadcrumbs (\{.*?\}) \/-->/s',
			static function ( $matches ) {
				$attrs = json_decode( $matches[1], true );
				if ( empty( $attrs['metadata']['blocksEngineCommerceBreadcrumb'] ) ) {
					return $matches[0];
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

	/**
	 * Keep a captured page's wrappers and live fields, without its fixed text,
	 * images and links, for products the capture never visited. A page can be
	 * drawn once per screen size; each drawing needs the title, price, photo
	 * and purchase form. Several captured pages must leave the same frame.
	 *
	 * @param string[] $documents Served product documents.
	 * @param callable $neutral   Whether text names none of the captured products.
	 */
	public static function live_frame( array $documents, callable $neutral ): ?string {
		$frames = array();
		foreach ( $documents as $markup ) {
			$markup = self::without_trail( $markup );
			if ( str_contains( $markup, '"productId"' ) ) {
				return null;
			}
			$blocks  = parse_blocks( $markup );
			$gallery = self::gallery_wrappers( $blocks );
			$blocks  = self::frame_blocks( $blocks, $gallery, $neutral );
			if ( null === $blocks ) {
				return null;
			}
			$frame = serialize_blocks( $blocks );
			if ( ! self::count_field( $blocks, 'woocommerce/add-to-cart-form' ) || ! $neutral( $frame ) ) {
				return null;
			}
			$frames[ $frame ] = true;
		}
		return 1 === count( $frames ) ? (string) array_key_first( $frames ) : null;
	}

	/** Reduce every drawing of the page; null when one cannot serve another product. */
	private static function frame_blocks( array $blocks, array $gallery, callable $neutral, bool $drawing = false ): ?array {
		$kept = array();
		foreach ( $blocks as $block ) {
			$inside = $drawing;
			if ( ! $drawing && 1 === self::count_field( array( $block ), 'woocommerce/add-to-cart-form' ) ) {
				// The outermost block with one purchase form is one drawing.
				if ( ! self::count_field( array( $block ), 'woocommerce/product-image-gallery' ) ) {
					$block = self::place_gallery( $block, $gallery );
				}
				if ( ! self::has_frame_fields( $block ) ) {
					return null;
				}
				$inside = true;
			}
			$name = $block['blockName'];
			if ( null === $name && '' === trim( $block['innerHTML'] ) ) {
				$kept[] = $block;
				continue;
			}
			if ( in_array( $name, self::LIVE_BLOCKS, true ) ) {
				if ( '' === trim( $block['innerHTML'] ) && ! $block['innerBlocks'] && ( 'core/navigation' !== $name || self::is_shared_menu( $block, $neutral ) ) ) {
					$kept[] = $block;
				}
				continue;
			}
			$dialog = isset( $block['attrs']['metadata']['blocksEngineDialog'] );
			if ( $dialog || ! self::is_frame_wrapper( $name ) ) {
				// Without the block around its purchase form, a drawing would go missing.
				if ( ! $dialog && ! $drawing && self::count_field( array( $block ), 'woocommerce/add-to-cart-form' ) ) {
					return null;
				}
				continue;
			}
			$children = self::frame_blocks( $block['innerBlocks'], $gallery, $neutral, $inside );
			if ( null === $children ) {
				return null;
			}
			// An empty wrapper is spacing; one emptied here only held fixed content.
			if ( $block['innerBlocks'] && ! $children ) {
				continue;
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- Standalone producer consumers have no wp_strip_all_tags().
			if ( '' !== trim( strip_tags( $block['innerHTML'] ) ) || preg_match( '/url\s*\(|wordpress-site-plan|"bindings"|\s(?:href|src|srcset)=/i', $block['innerHTML'] . wp_json_encode( $block['attrs'] ) ) ) {
				return null;
			}
			$block['innerContent'] = array_merge( array( $block['innerContent'][0] ?? '' ), array_fill( 0, count( $children ), null ), $block['innerBlocks'] ? array( end( $block['innerContent'] ) ) : array() );
			$block['innerBlocks']  = $children;
			if ( $inside && ! $drawing && ! self::has_frame_fields( $block ) ) {
				return null;
			}
			$kept[] = $block;
		}
		return $kept;
	}

	/** Blocks Engine folds a run of plain wrappers into one `layout-shell` block, named per site. */
	private static function is_frame_wrapper( ?string $name ): bool {
		return in_array( $name, self::FRAME_WRAPPERS, true ) || str_ends_with( (string) $name, '/layout-shell' );
	}

	private static function has_frame_fields( array $block ): bool {
		foreach ( self::FRAME_FIELDS as $field ) {
			if ( ! self::count_field( array( $block ), $field ) ) {
				return false;
			}
		}
		return true;
	}

	/** A saved menu is shared unless it names a captured product, as a product trail does. */
	private static function is_shared_menu( array $block, callable $neutral ): bool {
		$menu = function_exists( 'get_post_field' ) ? get_post_field( 'post_content', (int) ( $block['attrs']['ref'] ?? 0 ) ) : '';
		return is_string( $menu ) && '' !== $menu && $neutral( $menu );
	}

	/**
	 * The largest box around saved menus that a frame repeats from its captured
	 * page. Everything else a frame keeps shows the current product or already
	 * references a template part.
	 *
	 * @param string[] $documents Served product documents.
	 */
	public static function repeated_menu_box( string $frame, array $documents ): ?string {
		$largest = null;
		foreach ( self::menu_boxes( parse_blocks( $frame ) ) as $block ) {
			$box = serialize_block( $block );
			if ( strlen( $box ) > strlen( (string) $largest ) && array_filter( $documents, static fn( string $document ): bool => str_contains( $document, $box ) ) ) {
				$largest = $box;
			}
		}
		return $largest;
	}

	/** Outermost blocks that show saved menus and nothing else. */
	private static function menu_boxes( array $blocks ): array {
		$boxes = array();
		foreach ( $blocks as $block ) {
			if ( ! self::count_field( array( $block ), 'core/navigation' ) ) {
				continue;
			}
			$others = 0;
			foreach ( array_diff( self::LIVE_BLOCKS, array( 'core/navigation' ) ) as $field ) {
				$others += self::count_field( array( $block ), $field );
			}
			$boxes = array_merge( $boxes, $others ? self::menu_boxes( $block['innerBlocks'] ) : array( $block ) );
		}
		return $boxes;
	}

	/**
	 * Reference a template part the way the page references its other parts, with
	 * the class that keeps the part's own element out of the layout. Null when
	 * the page has no such reference: a plain wrapper could move the box.
	 */
	public static function part_reference( string $slug, string $document ): ?string {
		preg_match_all( '/<!-- wp:template-part (\{.*?\}) \/-->/s', $document, $references );
		foreach ( $references[1] as $json ) {
			$attrs = json_decode( $json, true );
			if ( 'div' === ( $attrs['tagName'] ?? '' ) && ! empty( $attrs['className'] ) ) {
				return get_comment_delimited_block_content(
					'core/template-part',
					array(
						'slug'      => $slug,
						'tagName'   => 'div',
						'className' => $attrs['className'],
					),
					''
				);
			}
		}
		return null;
	}

	private static function count_field( array $blocks, string $name ): int {
		$count = 0;
		foreach ( $blocks as $block ) {
			$count += (int) ( $name === $block['blockName'] ) + self::count_field( $block['innerBlocks'], $name );
		}
		return $count;
	}

	/** Wrappers around the live gallery that hold no other field, innermost first. */
	private static function gallery_wrappers( array $blocks ): array {
		foreach ( $blocks as $block ) {
			if ( ! self::count_field( array( $block ), 'woocommerce/product-image-gallery' ) ) {
				continue;
			}
			$wrappers = self::gallery_wrappers( $block['innerBlocks'] );
			if ( self::is_gallery_wrapper( $block ) ) {
				$wrappers[] = $block;
			}
			return $wrappers;
		}
		return array();
	}

	private static function is_gallery_wrapper( array $block ): bool {
		if ( ! in_array( $block['blockName'], self::FRAME_WRAPPERS, true ) || '' === (string) ( $block['attrs']['className'] ?? '' ) ) {
			return false;
		}
		foreach ( array_diff( self::LIVE_BLOCKS, array( 'woocommerce/product-image-gallery' ) ) as $field ) {
			if ( self::count_field( array( $block ), $field ) ) {
				return false;
			}
		}
		return true;
	}

	/** A drawing with a fixed picture takes the live gallery at the wrapper both drawings share. */
	private static function place_gallery( array $drawing, array $wrappers ): array {
		foreach ( $wrappers as $wrapper ) {
			$places = 0;
			$placed = self::swap_wrapper( $drawing, $wrapper, $places );
			if ( 1 === $places ) {
				return $placed;
			}
		}
		return $drawing;
	}

	private static function swap_wrapper( array $block, array $wrapper, int &$places ): array {
		if ( $block['blockName'] === $wrapper['blockName'] && ( $block['attrs']['className'] ?? '' ) === $wrapper['attrs']['className'] && self::is_gallery_wrapper( $block ) ) {
			++$places;
			return $wrapper;
		}
		foreach ( $block['innerBlocks'] as $index => $child ) {
			$block['innerBlocks'][ $index ] = self::swap_wrapper( $child, $wrapper, $places );
		}
		return $block;
	}

	/** A single gallery can sit inside a Group that owns its responsive placement. */
	private static function gallery_markup( array $block ): ?string {
		$wrapped = 'core/group' === $block['blockName'];
		if ( $wrapped && 1 !== count( $block['innerBlocks'] ) ) {
			return null;
		}
		$gallery = $wrapped ? $block['innerBlocks'][0] : $block;
		// The photo width of one captured frame is no part of the shared one.
		unset( $gallery['attrs']['metadata'] );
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
			$reset = Static_Site_Importer_Product_Presentation::gallery_width_reset();
			if ( $reset['className'] !== $class ) {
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
			$first    = $children[0] ?? array();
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
