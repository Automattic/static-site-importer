<?php
/**
 * Shared product field bindings for cards and single-product documents.
 *
 * @package StaticSiteImporter
 */
defined( 'ABSPATH' ) || exit;
require_once __DIR__ . '/class-static-site-importer-product-presentation.php';
require_once __DIR__ . '/class-static-site-importer-product-grid-runtime.php';
if ( ! class_exists( 'Static_Site_Importer_Product_Finding_Materializer' ) ) {
	require_once dirname( __DIR__, 2 ) . '/class-static-site-importer-product-finding-materializer.php';
}

final class Static_Site_Importer_Product_Field_Blocks {
	/** Carry only presentation supports to a replacement block. */
	public static function presentation_attrs( array $attrs, array $own ): array {
		return array_merge( array_intersect_key( $attrs, array_flip( array( 'className', 'textAlign', 'textColor', 'backgroundColor', 'fontSize', 'fontFamily', 'style', 'align' ) ) ), $own );
	}

	/** Build a dynamic block without frozen saved HTML. */
	public static function dynamic_block( string $name, array $attrs ): array {
		return array(
			'blockName'    => $name,
			'attrs'        => $attrs,
			'innerBlocks'  => array(),
			'innerHTML'    => '',
			'innerContent' => array(),
		);
	}

	/** Convert a known field slot, preserving its presentation. */
	public static function field( array $node, string $role, bool $loop = false ): ?array {
		$own = array();
		switch ( $role ) {
			case 'name':
				if ( 'core/heading' !== $node['blockName'] ) {
					return null;
				}
				$name = 'core/post-title';
				$own  = array( 'level' => (int) ( $node['attrs']['level'] ?? 2 ) );
				// A card's name that is a link opens the product. In a card that is
				// one big link, it is the only link the whole card has.
				if ( $loop && preg_match( '~^\s*<h[1-6]\b[^>]*>\s*<a\b[^>]*\shref=["\x27][^"\x27#][^>]*>.*</a>\s*</h[1-6]>\s*$~is', (string) ( $node['innerHTML'] ?? '' ) ) ) {
					$own['isLink'] = true;
				}
				break;
			case 'price':
				$name   = 'woocommerce/product-price';
				$marked = $loop ? null : self::marked_price( $node );
				if ( null !== $marked ) {
					return $marked;
				}
				// WooCommerce saves no markup in either context; without one it
				// expects an `is-loading` wrapper and rejects the dynamic block.
				$own = ( $loop ? array( 'isDescendentOfQueryLoop' => true ) : array( 'isDescendentOfSingleProductTemplate' => true ) ) + self::inline_price_class( $node );
				break;
			case 'description':
				if ( $loop ) {
					return null;
				}
				$name = 'core/post-content';
				// The wrapper takes the place of a text block's own box. A
				// container's space comes from the blocks inside it instead.
				if ( in_array( $node['blockName'], array( 'core/paragraph', 'core/preformatted' ), true ) ) {
					$own['className'] = trim( ( $node['attrs']['className'] ?? '' ) . ' ' . Static_Site_Importer_Product_Grid_Runtime::DESCRIPTION_CLASS );
				}
				break;
			case 'image':
				$name = $loop ? 'woocommerce/product-image' : 'woocommerce/product-image-gallery';
				$own  = $loop ? self::loop_image_attrs( $node ) : array();
				break;
			default:
				return null;
		}
		return self::dynamic_block( $name, self::presentation_attrs( $node['attrs'] ?? array(), $own ) );
	}

	/**
	 * Keep the typography of a price drawn by one styled inline element.
	 *
	 * A source price is often a styled `<span>` inside an unstyled carrier
	 * paragraph. The dynamic price renders no saved markup, so the element's
	 * classes move to the block wrapper, which the price text inherits.
	 *
	 * @param array $node Parsed price block.
	 * @return array{className?: string}
	 */
	private static function inline_price_class( array $node ): array {
		$html = trim( (string) ( $node['innerHTML'] ?? '' ) );
		if ( ! empty( $node['innerBlocks'] ) || ! preg_match( '/^<(p|div|h[1-6])\b[^>]*>\s*<(span|mark|strong|b|em|small)\b[^>]*>[^<]*<\/\2>\s*<\/\1>$/i', $html ) ) {
			return array();
		}
		$tags = new WP_HTML_Tag_Processor( $html );
		$tags->next_tag();
		$tags->next_tag();
		$inline = array();
		foreach ( $tags->class_list() as $class ) {
			$inline[] = $class;
		}
		if ( ! $inline ) {
			return array();
		}
		$own     = preg_split( '/\s+/', (string) ( $node['attrs']['className'] ?? '' ), -1, PREG_SPLIT_NO_EMPTY );
		$classes = array_values( array_unique( array_merge( false === $own ? array() : $own, $inline ) ) );
		return array( 'className' => implode( ' ', $classes ) );
	}

	/**
	 * Keep a price's own type when the source styles it inside a styled paragraph.
	 *
	 * The engine addresses such an inline element by its rich-text marker. On
	 * one shared wrapper the paragraph's type would compete with the price's,
	 * so the paragraph stays a box around the live price, and the price block
	 * carries the marker for the runtime to print. The engine writes `1` in
	 * place of a name no rule uses: the price then keeps its type through its
	 * classes alone, and there is no marker to print.
	 *
	 * @param array $node Parsed price block.
	 * @return array|null The paragraph's box holding the live price, or null when the price is not marked.
	 */
	private static function marked_price( array $node ): ?array {
		$attrs = $node['attrs'] ?? array();
		$price = self::inline_price_class( array( 'attrs' => array() ) + $node );
		// A group cannot save a paragraph's own text settings.
		if ( 'core/paragraph' !== $node['blockName'] || ! $price || isset( $attrs['align'] ) || isset( $attrs['dropCap'] ) || isset( $attrs['style']['typography']['textAlign'] ) ) {
			return null;
		}
		$tags = new WP_HTML_Tag_Processor( trim( (string) $node['innerHTML'] ) );
		$tags->next_tag();
		$style = $tags->get_attribute( 'style' );
		$box   = new WP_HTML_Tag_Processor( is_string( $style ) ? '<div class="wp-block-group" style=""></div>' : '<div class="wp-block-group"></div>' );
		$box->next_tag();
		foreach ( $tags->class_list() as $class ) {
			if ( 'wp-block-paragraph' !== $class ) {
				$box->add_class( $class );
			}
		}
		if ( is_string( $style ) ) {
			$box->set_attribute( 'style', $style );
		}
		$tags->next_tag();
		if ( ! preg_match( '/--blocks-engine-richtext-marker:\s*(' . Static_Site_Importer_Product_Grid_Runtime::TEXT_MARKER_PATTERN . '|1)\s*(?:;|$)/', (string) $tags->get_attribute( 'style' ), $marker ) ) {
			return null;
		}
		$open = substr( $box->get_updated_html(), 0, -strlen( '</div>' ) );
		return array(
			'blockName'    => 'core/group',
			'attrs'        => self::presentation_attrs( $attrs, array() ),
			'innerBlocks'  => array(
				self::dynamic_block(
					'woocommerce/product-price',
					array( 'isDescendentOfSingleProductTemplate' => true )
					+ ( '1' === $marker[1] ? array() : array( 'metadata' => array( Static_Site_Importer_Product_Grid_Runtime::TEXT_MARKER_KEY => $marker[1] ) ) )
					+ $price
				),
			),
			'innerHTML'    => $open . '</div>',
			'innerContent' => array( $open, null, '</div>' ),
		);
	}

	/** Move only the grid or flex child settings, leaving container styles in place. */
	private static function take_placement( array &$style ): array {
		$layout = $style['layout'] ?? null;
		if ( ! is_array( $layout ) || ! function_exists( 'wp_get_layout_child_values' ) || ! function_exists( 'wp_get_layout_container_values' ) ) {
			return array();
		}
		$placement = wp_get_layout_child_values( $layout );
		if ( ! $placement ) {
			return array();
		}
		$style['layout'] = wp_get_layout_container_values( $layout );
		if ( ! $style['layout'] ) {
			unset( $style['layout'] );
		}
		return array( 'layout' => $placement );
	}

	/** The frame takes the photo's place in the parent layout at every breakpoint. */
	private static function gallery_frame_attrs( string $class_name, array &$gallery_attrs ): array {
		$frame = array( 'className' => $class_name );
		if ( ! is_array( $gallery_attrs['style'] ?? null ) ) {
			return $frame;
		}
		$style     = &$gallery_attrs['style'];
		$placement = self::take_placement( $style );
		foreach ( $style as $key => $value ) {
			if ( is_array( $value ) && str_starts_with( (string) $key, '@' ) ) {
				$override = self::take_placement( $style[ $key ] );
				if ( $override ) {
					$placement[ $key ] = $override;
					if ( ! $style[ $key ] ) {
						unset( $style[ $key ] );
					}
				}
			}
		}
		if ( $placement ) {
			$frame['style'] = $placement;
			if ( ! $style ) {
				unset( $gallery_attrs['style'] );
			}
		}
		return $frame;
	}

	/**
	 * Save the plan's gallery classes on the provider's live gallery.
	 *
	 * Identity `data-*` attributes are not saved: no editor-valid block can carry
	 * them without a render-time rewrite.
	 */
	private static function gallery_block( array $node, array $gallery, ?array &$presentations ): array {
		$gallery += Static_Site_Importer_Product_Presentation::gallery_attrs( $node );
		if ( $gallery ) {
			// The source's own box sets the space around its photos.
			$gallery['reset_outer_margin'] = true;
		}
		$block = self::field( $node, 'image' );
		$attrs = $block['attrs'];
		$frame = trim( (string) ( $attrs['className'] ?? '' ) );
		if ( ! $gallery && '' !== $frame ) {
			// Keep authored max-width rules on the frame, outside the Woo reset.
			$reset                       = Static_Site_Importer_Product_Presentation::gallery_width_reset();
			$presentations[]             = $reset;
			$block['attrs']['className'] = $reset['className'];
			$open                        = '<div class="wp-block-group ' . htmlspecialchars( $frame, ENT_QUOTES, 'UTF-8' ) . '">';
			return array(
				'blockName'    => 'core/group',
				'attrs'        => self::gallery_frame_attrs( $frame, $block['attrs'] ),
				'innerBlocks'  => array( $block ),
				'innerHTML'    => $open . '</div>',
				'innerContent' => array( $open, null, '</div>' ),
			);
		}
		$capture = Static_Site_Importer_Product_Presentation::capture( array( 'gallery' => $gallery ) );
		if ( $capture ) {
			$presentations[] = $capture;
		}
		$classes = trim( ( $attrs['className'] ?? '' ) . ' ' . ( is_string( $gallery['class_name'] ?? null ) ? $gallery['class_name'] : '' ) . ' ' . ( $capture['className'] ?? '' ) );
		$tokens  = preg_split( '/\s+/', $classes, -1, PREG_SPLIT_NO_EMPTY );
		$classes = false === $tokens ? '' : implode( ' ', array_unique( $tokens ) );
		if ( '' !== $classes ) {
			$block['attrs']['className'] = $classes;
		}
		// Tells the browser how wide the photo is shown, for its choice of file.
		if ( preg_match( '/^(\d+(?:\.\d+)?)px$/D', (string) ( $gallery['main']['width'] ?? '' ), $width ) && (float) $width[1] > 0 ) {
			$block['attrs']['metadata']['staticSiteImporterFieldPresentation'] = array( 'photoWidth' => (int) ceil( (float) $width[1] ) );
		}
		return $block;
	}

	/** Keep the source card crop on WooCommerce's linked loop image. */
	private static function loop_image_attrs( array $node ): array {
		$source = $node['attrs'] ?? array();
		// A source card draws its own labels; Woo's default sale badge is not
		// in it, and the editor migrates an image without this opt-out into an
		// image holding a nested sale-badge block, one level deeper.
		$attrs = array_merge(
			array(
				'showSaleBadge'           => false,
				'isDescendentOfQueryLoop' => true,
				'isLink'                  => true,
			),
			array_intersect_key( $source, array_flip( array( 'aspectRatio', 'scale' ) ) )
		);
		// Woo's image takes the same native size the compiled image had; without
		// it Woo's `height:auto` lets the image overflow a sized source frame.
		foreach ( array( 'width', 'height' ) as $dimension ) {
			$value = $source[ $dimension ] ?? null;
			if ( is_int( $value ) || is_float( $value ) ) {
				$value = $value . 'px';
			}
			if ( is_string( $value ) && '' !== $value ) {
				$attrs[ $dimension ] = $value;
			}
		}
		// Native image attributes normally carry the compiled crop. Also admit
		// inline evidence from the image or linked wrapper before it is removed.
		$tags = new WP_HTML_Tag_Processor( $node['innerHTML'] ?? '' );
		while ( $tags->next_tag() ) {
			$style = (string) $tags->get_attribute( 'style' );
			if ( ! isset( $source['aspectRatio'] ) && preg_match( '/(?:^|;)\s*aspect-ratio\s*:\s*(\d+(?:\.\d+)?\s*\/\s*\d+(?:\.\d+)?)\s*(?:;|$)/i', $style, $match ) ) {
				$attrs['aspectRatio'] = $match[1];
			}
			if ( ! isset( $source['scale'] ) && preg_match( '/(?:^|;)\s*object-fit\s*:\s*(cover|contain)\s*(?:;|$)/i', $style, $match ) ) {
				$attrs['scale'] = strtolower( $match[1] );
			}
		}
		// The shape the source cut its photo to for this frame, for the choice
		// among the files its listings show of one photo.
		$size = $source['metadata']['blocksEngineIntrinsicSize'] ?? array();
		if ( 'cover' === ( $attrs['scale'] ?? '' ) && is_int( $size['width'] ?? null ) && is_int( $size['height'] ?? null ) && $size['width'] > 0 && $size['height'] > 0 ) {
			$attrs['metadata']['staticSiteImporterFieldPresentation'] = array( 'photoShape' => $size['width'] . '/' . $size['height'] );
		}
		return $attrs;
	}

	/** Capture wording before the source purchase subtree is replaced. */
	public static function variation_wording( string $markup ): array {
		if ( ! str_contains( $markup, '/authored-select' ) ) {
			return array();
		}
		$wording = array();
		$walk    = static function ( array $nodes, string $previous = '' ) use ( &$walk, &$wording ): void {
			foreach ( $nodes as $node ) {
				$attrs = $node['attrs'] ?? array();
				if ( str_ends_with( (string) $node['blockName'], '/authored-select' ) && preg_match( '/^(?:variant-option-(.+)-select|attribute_(.+))$/D', $attrs['name'] ?? '', $match ) ) {
					$key = sanitize_title( '' !== $match[1] ? $match[1] : $match[2] );
					$row = array();
					if ( '' !== $previous ) {
						$row['label'] = $previous;
					}
					foreach ( $attrs['options'] ?? array() as $option ) {
						if ( '' === ( $option['value'] ?? null ) && ! empty( $option['valueDeclared'] ) ) {
							$row['placeholder'] = self::text( (string) ( $option['label'] ?? '' ) );
							break;
						}
					}
					if ( $row ) {
						$wording[ $key ] = $row;
					}
				}
				// A text-free wrapper does not interrupt adjacency to its first child.
				// Controls and other non-text content do: their captions are not labels.
				$leading = self::label_text( (string) ( $node['innerContent'][0] ?? '' ) );
				$walk( $node['innerBlocks'] ?? array(), '' === $leading ? $previous : ( $leading ?? '' ) );
				$previous = empty( $node['innerBlocks'] ) ? ( self::label_text( $node['innerHTML'] ?? '' ) ?? '' ) : '';
			}
		};
		$walk( parse_blocks( $markup ) );
		return $wording;
	}

	/** Only textual markup can supply a label; controls/media break adjacency. */
	private static function label_text( string $html ): ?string {
		if ( preg_match( '/<(?!\/?(?:p|div|section|article|main|aside|header|footer|fieldset|legend|span|label|h[1-6]|strong|em|b|i|u|s|small|sup|sub|br)\b)[^>]*>/i', $html ) ) {
			return null;
		}
		return self::text( $html );
	}

	/** Compare rendered text rather than source-platform selectors. */
	private static function text( string $value ): string {
		// Only rendered wording is field text; inline-hidden labels (e.g. a sale-only "Now:") are not.
		$value = preg_replace( '/<([a-z][a-z0-9-]*)\b[^>]*\bstyle=(["\x27])(?:(?!\2).)*\bdisplay\s*:\s*none\b(?:(?!\2).)*\2[^>]*>.*?<\/\1>/isu', '', $value );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- Compare text in standalone producer consumers too.
		return trim( preg_replace( '/\s+/u', ' ', html_entity_decode( strip_tags( $value ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
	}

	/**
	 * Whether a text is the product's price: the amount, its currency and at
	 * most a short label ("from $3.50"). A sentence that happens to hold the
	 * same number ("over 150 rhinestones" on a 150.00 product) is prose.
	 * Either separator may mark the decimals ("5,00", "5.00"); a lone group of
	 * three digits ("1.234") is thousands, as catalog prices have two decimals.
	 */
	private static function shows_price( string $text, string $price ): bool {
		return null !== self::price_parts( $text, $price );
	}

	/**
	 * The text before, the figure, its digit-group separator and the text after,
	 * when a text is the product's price.
	 *
	 * @return array<int|string,string>|null
	 */
	private static function price_parts( string $text, string $price ): ?array {
		if ( '' === $price || ! preg_match( '/^(?<before>[^\d]*?)(?<figure>' . Static_Site_Importer_Product_Finding_Materializer::PRICE_FIGURE . ')(?<after>[^\d]*)$/u', $text, $match ) || (float) Static_Site_Importer_Product_Finding_Materializer::normalize_product_price( $match['figure'] ) !== (float) $price ) {
			return null;
		}
		$currency = '(?:\p{Sc}|\b[A-Z]{3}\b)';
		$marked   = preg_match( '/' . $currency . '\s*$/u', $match['before'] ) || preg_match( '/^\s*' . $currency . '/u', $match['after'] );
		return preg_match_all( '/\p{L}+/u', $match['before'] . ' ' . $match['after'] ) <= ( $marked ? 6 : 2 ) ? $match : null;
	}

	/**
	 * How a page writes the product's price in the store's currency.
	 *
	 * `decimal` and `thousands` are '' where the figure shows none.
	 *
	 * @param string $markup   Source page markup.
	 * @param array  $product  Product row.
	 * @param string $currency Currency code.
	 * @param string $symbol   Currency symbol.
	 * @return array<int,array{position:string,decimal:string,thousands:string}>
	 */
	public static function price_formats( string $markup, array $product, string $currency, string $symbol ): array {
		$formats = array();
		$mark    = '(?:' . implode( '|', array_map( static fn( string $text ): string => preg_quote( $text, '/' ), array_filter( array( $symbol, $currency ) ) ) ) . ')';
		$walk    = static function ( array $nodes ) use ( &$walk, &$formats, $product, $mark ): void {
			foreach ( $nodes as $node ) {
				$walk( $node['innerBlocks'] ?? array() );
				if ( ! in_array( $node['blockName'], array( 'core/paragraph', 'core/heading' ), true ) ) {
					continue;
				}
				foreach ( array( 'regular_price', 'sale_price' ) as $key ) {
					$parts = self::price_parts( self::text( (string) $node['innerHTML'] ), (string) ( $product[ $key ] ?? '' ) );
					if ( null === $parts ) {
						continue;
					}
					if ( preg_match( '/' . $mark . '(\s*)$/u', $parts['before'], $space ) ) {
						$position = 'left';
					} elseif ( preg_match( '/^(\s*)' . $mark . '/u', $parts['after'], $space ) ) {
						$position = 'right';
					} else {
						continue;
					}
					$formats[] = array(
						'position'  => $position . ( '' === $space[1] ? '' : '_space' ),
						'decimal'   => preg_match( '/([.,])\d{1,2}$/', $parts['figure'], $tail ) ? $tail[1] : '',
						'thousands' => (string) preg_replace( '/\s/u', ' ', $parts['sep'] ),
					);
				}
			}
		};
		$walk( parse_blocks( $markup ) );
		return $formats;
	}

	/** The text of a paragraph that holds nothing but unformatted text, or ''. */
	private static function plain_paragraph( array $node ): string {
		if ( 'core/paragraph' !== $node['blockName'] || isset( $node['attrs']['dropCap'] ) || ! preg_match( '/^\s*<p\b[^>]*>([^<]+)<\/p>\s*$/i', (string) ( $node['innerHTML'] ?? '' ), $match ) ) {
			return '';
		}
		return self::text( $match[1] );
	}

	/**
	 * Path of the block with the last text in a tree, or ''.
	 *
	 * @param array  $nodes       Parsed blocks.
	 * @param string $parent_path Path of the blocks' parent.
	 */
	private static function last_text_path( array $nodes, string $parent_path ): string {
		foreach ( array_reverse( $nodes, true ) as $index => $node ) {
			$path = $parent_path . '/' . $index;
			$last = self::last_text_path( $node['innerBlocks'] ?? array(), $path );
			if ( '' !== $last || '' !== self::block_text( $node ) ) {
				return '' !== $last ? $last : $path;
			}
		}
		return '';
	}

	/**
	 * The live SKU for a line such as "SKU: 0012", keeping its label.
	 *
	 * The block prints the label, a space and the SKU. A line it would draw
	 * differently (no space, no label, text alignment) stays as it is. A short
	 * SKU is not proof enough: "Stock 12" may be another number.
	 *
	 * @param array  $node Parsed block.
	 * @param string $sku  Product SKU.
	 */
	private static function sku_line( array $node, string $sku ): ?array {
		$text  = self::plain_paragraph( $node );
		$attrs = $node['attrs'] ?? array();
		if ( strlen( $sku ) < 4 || ! str_ends_with( $text, ' ' . $sku ) || isset( $attrs['align'] ) || isset( $attrs['style']['typography']['textAlign'] ) || array_diff( array_keys( $attrs['style'] ?? array() ), array( 'color', 'typography', 'spacing' ) ) ) {
			return null;
		}
		$label = substr( $text, 0, -strlen( ' ' . $sku ) );
		if ( ! preg_match( '/^\D*\p{L}\D*$/u', $label ) || preg_match_all( '/\p{L}+/u', $label ) > 3 ) {
			return null;
		}
		return self::dynamic_block( 'woocommerce/product-sku', self::presentation_attrs( $attrs, array( 'prefix' => htmlspecialchars( $label, ENT_NOQUOTES, 'UTF-8' ) ) ) );
	}

	/** Exact resource aliases from the producer plan and its attachment projection. */
	public static function image_identities( array $state ): array {
		$aliases     = array();
		$attachments = array();
		/** @var array<string,string> $parents */
		$parents   = array();
		$canonical = static function ( string $identity ) use ( &$parents ): string {
			while ( isset( $parents[ $identity ] ) ) {
				$identity = $parents[ $identity ];
			}
			return $identity;
		};
		$root      = '';
		foreach ( $state['plan']['pages'] ?? array() as $page ) {
			if ( ! empty( $page['entrypoint'] ) ) {
				$directory = dirname( $page['source_path'] );
				$root      = '.' === $directory ? '' : trim( $directory, '/' ) . '/';
				break;
			}
		}
		foreach ( $state['plan']['assets'] ?? array() as $asset ) {
			$source   = (string) $asset['source_path'];
			$identity = '/' . ltrim( $source, '/' );
			$record   = $state['args']['image_asset_records'][ $source ] ?? array();
			$urls     = array_merge( $record['source_urls'] ?? array(), array( $source, $identity, '{{wordpress-site-plan:asset:' . $asset['token'] . '}}', rtrim( (string) ( $state['theme']['uri'] ?? '' ), '/' ) . '/' . $asset['target_path'] ) );
			// Browser-root paths are rooted at the declared entry document, not
			// the artifact wrapper. Never infer identity from a basename or suffix.
			if ( '' !== $root && str_starts_with( $source, $root ) ) {
				$urls[] = '/' . substr( $source, strlen( $root ) );
			}
			$attachment = $state['resolved']['resolution']['attachment_resolutions'][ $asset['token'] ] ?? array();
			$id         = (int) ( $attachment['id'] ?? 0 );
			if ( $id ) {
				if ( isset( $attachments[ $id ] ) ) {
					$parents[ $identity ] = $canonical( $attachments[ $id ] );
				}
				$attachments[ $id ] = $identity;
			}
			if ( ! empty( $attachment['url'] ) ) {
				$urls[] = $attachment['url'];
			}
			foreach ( $urls as $url ) {
				$url = html_entity_decode( $url, ENT_QUOTES, 'UTF-8' );
				// Exact aliases (notably shared attachment URLs) are equivalence
				// edges. Last-write-wins leaves earlier tokens and paths stranded.
				if ( isset( $aliases[ $url ] ) ) {
					$left  = $canonical( $identity );
					$right = $canonical( $aliases[ $url ] );
					if ( $left !== $right ) {
						$parents[ $left ] = $right;
					}
				}
				$aliases[ $url ] = $identity;
			}
		}
		// References retain the full candidate list and the source element's
		// selector. Only co-membership in an img srcset proves that distinct
		// captured resources are renditions of one photo.
		$elements = array();
		foreach ( $state['plan']['assets'] ?? array() as $asset ) {
			foreach ( $asset['references'] ?? array() as $reference ) {
				if ( 'img' !== ( $reference['element'] ?? '' ) || ! in_array( $reference['attribute'] ?? '', array( 'src', 'srcset' ), true ) ) {
					continue;
				}
				$key = ( $reference['source_path'] ?? '' ) . "\n" . ( $reference['selector'] ?? '' );
				// Without an element locator, candidate lists still prove their
				// own membership, but cannot be paired with another img's src.
				if ( empty( $reference['selector'] ) ) {
					$key .= "\n" . ( $reference['value'] ?? '' );
				}
				$elements[ $key ][ $reference['attribute'] ][] = $reference['value'] ?? '';
			}
		}
		foreach ( $elements as $attributes ) {
			if ( empty( $attributes['srcset'] ) ) {
				continue;
			}
			$urls = $attributes['src'] ?? array();
			foreach ( array_unique( $attributes['srcset'] ) as $srcset ) {
				foreach ( explode( ',', html_entity_decode( $srcset, ENT_QUOTES, 'UTF-8' ) ) as $candidate ) {
					$parts = preg_split( '/\s+/', trim( $candidate ) );
					if ( false !== $parts ) {
						$urls[] = $parts[0];
					}
				}
			}
			$identity = null;
			foreach ( $urls as $url ) {
				$url = html_entity_decode( $url, ENT_QUOTES, 'UTF-8' );
				if ( ! isset( $aliases[ $url ] ) ) {
					continue;
				}
				$right = $canonical( $aliases[ $url ] );
				if ( null !== $identity && $identity !== $right ) {
					$parents[ $right ] = $identity;
				}
				$identity = $identity ?? $right;
			}
		}
		return array_map( $canonical, $aliases );
	}

	/** Known resources without display evidence are not expected gallery slides. */
	public static function undisplayed_image_identities( array $state, array $aliases ): array {
		$known     = array();
		$displayed = array();
		foreach ( $state['plan']['assets'] ?? array() as $asset ) {
			$identity = $aliases[ $asset['source_path'] ] ?? null;
			if ( null === $identity ) {
				continue;
			}
			$known[] = $identity;
			foreach ( $asset['references'] ?? array() as $reference ) {
				if ( in_array( $reference['element'] ?? '', array( 'img', 'picture', 'source' ), true ) ) {
					$displayed[] = $identity;
					break;
				}
			}
		}
		// Evaluate after alias/rendition joining: any displayed member makes
		// the whole photo expected, even if another member is only a link.
		return array_values( array_diff( array_unique( $known ), $displayed ) );
	}

	/** Hidden source roots cannot host the live product gallery. */
	private static function hidden_root( array $node ): bool {
		$html = $node['innerHTML'] ?? '';
		if ( ! str_contains( strtolower( $html ), 'hidden' ) ) {
			return false;
		}
		$document = new DOMDocument();
		$previous = libxml_use_internal_errors( true );
		$document->loadHTML( '<?xml encoding="UTF-8"><body>' . $html . '</body>' );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );
		$root = $document->getElementsByTagName( 'body' )->item( 0 )?->firstElementChild;
		return $root && ( $root->hasAttribute( 'hidden' ) || 'true' === strtolower( $root->getAttribute( 'aria-hidden' ) ) );
	}

	/**
	 * A lightbox element (overlay, list, item) duplicates the gallery. A class
	 * that only flags a capability (`can-use-lightbox`, `has-lightbox`) marks
	 * the visible container that opens one, so it stays a gallery candidate.
	 */
	private static function lightbox_root( array $node ): bool {
		$tokens = preg_split( '/\s+/', (string) ( $node['attrs']['className'] ?? '' ), -1, PREG_SPLIT_NO_EMPTY );
		foreach ( false === $tokens ? array() : $tokens as $token ) {
			if ( false !== stripos( $token, 'lightbox' ) && ! preg_match( '/^(?:can|has|uses?|enabled?|with|allows?|no)(?:[-_]+[a-z0-9]+)*?[-_]+lightbox$/i', $token ) ) {
				return true;
			}
		}
		return false;
	}

	/** The id a block renders, as the captured dialog that it opens names it. */
	private static function block_id( array $node ): string {
		return (string) ( $node['attrs']['metadata']['blocksEngineControlBox']['id'] ?? $node['attrs']['anchor'] ?? '' );
	}

	/**
	 * Block paths of the captured image viewers that only enlarge the product's
	 * own photos, and of the icons that open them. The live gallery enlarges
	 * its images itself, so beside it they are a second, frozen copy. A viewer
	 * with other content, or opened by a control that shows text or a photo,
	 * is left as captured.
	 *
	 * @return array<string,true>
	 */
	private static function photo_viewer_paths( array $blocks, array $images, array $labels, callable $identity ): array {
		$viewers  = array();
		$controls = array();
		$walk     = static function ( array $nodes, string $parent_path = '' ) use ( &$walk, &$viewers, &$controls, $images, $labels, $identity ): void {
			foreach ( $nodes as $index => $node ) {
				$path   = $parent_path . '/' . $index;
				$dialog = $node['attrs']['metadata']['blocksEngineDialog']['attributes'] ?? null;
				if ( is_array( $dialog ) ) {
					if ( self::shows_only_photos( serialize_block( $node ), $images, $labels, $identity ) ) {
						$triggers         = preg_split( '/\s+/', (string) ( $dialog['data-blocks-engine-triggers'] ?? '' ), -1, PREG_SPLIT_NO_EMPTY );
						$viewers[ $path ] = false === $triggers ? array() : $triggers;
					}
					continue;
				}
				$id = self::block_id( $node );
				if ( '' !== $id ) {
					$html                     = serialize_block( $node );
					$controls[ $id ][ $path ] = '' === self::text( $html ) && ! str_contains( $html, 'wp:woocommerce/' ) && ! in_array( true, self::product_photos( $html, $images, $labels, $identity ), true );
				}
				$walk( $node['innerBlocks'] ?? array(), $path );
			}
		};
		$walk( $blocks );
		$paths = array();
		foreach ( $viewers as $path => $triggers ) {
			$icons = array();
			foreach ( $triggers as $id ) {
				$icons += $controls[ $id ] ?? array( '' => false );
			}
			if ( $icons && ! in_array( false, $icons, true ) ) {
				$paths += array( $path => true ) + $icons;
			}
		}
		return $paths;
	}

	/** Whether a viewer's only content, apart from its buttons, is photos of the product. */
	private static function shows_only_photos( string $html, array $images, array $labels, callable $identity ): bool {
		$html = (string) preg_replace( '/<button\b.*?<\/button>/is', '', $html );
		if ( preg_match( '/<(?:form|input|select|textarea|video|audio|iframe|canvas)\b/i', $html ) || ! in_array( self::text( $html ), array_merge( array( '' ), $labels ), true ) ) {
			return false;
		}
		$photos = self::product_photos( $html, $images, $labels, $identity );
		// More photos than the gallery holds are not a copy of it.
		return $photos && ! in_array( false, $photos, true ) && count( $photos ) <= max( 1, count( $images ) );
	}

	/**
	 * The images in markup, and whether each is the product's own photo: a
	 * catalog image, or one labelled with the product.
	 *
	 * @return array<string,bool>
	 */
	private static function product_photos( string $html, array $images, array $labels, callable $identity ): array {
		$tags   = new WP_HTML_Tag_Processor( $html );
		$photos = array();
		while ( $tags->next_tag( array( 'tag_name' => 'img' ) ) ) {
			$source            = $identity( (string) $tags->get_attribute( 'src' ) );
			$alt               = self::text( (string) $tags->get_attribute( 'alt' ) );
			$photos[ $source ] = in_array( $source, $images, true ) || (bool) array_filter( $labels, static fn( string $label ): bool => str_contains( $alt, $label ) );
		}
		return $photos;
	}

	/**
	 * Text of a block tree with block boundaries as word breaks, so copy split
	 * across sibling blocks reads as one passage.
	 */
	private static function block_text( array $node ): string {
		if ( empty( $node['innerBlocks'] ) ) {
			return self::text( (string) ( $node['innerHTML'] ?? '' ) );
		}
		$parts = array();
		$index = 0;
		foreach ( $node['innerContent'] ?? array() as $content ) {
			$parts[] = null === $content ? self::block_text( $node['innerBlocks'][ $index++ ] ?? array() ) : self::text( $content );
		}
		return trim( preg_replace( '/\s+/u', ' ', implode( ' ', $parts ) ) );
	}

	/** Compare passages without list-marker glyphs that rendered lists draw as bullets. */
	private static function passage( string $text ): string {
		return trim( preg_replace( '/\s+/u', ' ', preg_replace( '/[\x{2022}\x{2023}\x{2043}\x{25AA}\x{25CF}\x{25E6}\x{00B7}]/u', ' ', $text ) ) );
	}

	/** Markup that shows only the product's own photo: every image is labelled with the product and there is no text. */
	private static function labelled_photo( string $html, array $labels ): bool {
		if ( ! $labels || '' !== self::text( $html ) ) {
			return false;
		}
		$tags  = new WP_HTML_Tag_Processor( $html );
		$found = false;
		while ( $tags->next_tag( array( 'tag_name' => 'img' ) ) ) {
			if ( ! in_array( self::text( (string) $tags->get_attribute( 'alt' ) ), $labels, true ) ) {
				return false;
			}
			$found = true;
		}
		return $found;
	}

	/**
	 * A link that names the product's own source URL acts on that one product.
	 * A share link is kept in product-neutral form for the runtime to fill; any
	 * other keeps its content but no longer links.
	 */
	private static function bind_product_references( string $html, array $references, callable $share ): string {
		if ( ! $references || ! str_contains( $html, 'href' ) ) {
			return $html;
		}
		$tags = new WP_HTML_Tag_Processor( $html );
		while ( $tags->next_tag( array( 'tag_name' => 'a' ) ) ) {
			$href   = (string) $tags->get_attribute( 'href' );
			$shared = $share( $href );
			foreach ( $references as $reference ) {
				if ( str_contains( $shared ?? $href, $reference ) ) {
					foreach ( array( 'href', 'target', 'rel' ) as $attribute ) {
						$tags->remove_attribute( $attribute );
					}
					continue 2;
				}
			}
			if ( null !== $shared ) {
				$tags->set_attribute( 'href', $shared );
			}
		}
		return $tags->get_updated_html();
	}

	/**
	 * The product-neutral form of a share link: another site's URL (or a mail
	 * draft) whose query holds the product's address. The address, the product's
	 * name and its image become stand-ins the runtime fills. A parameter that
	 * states another fact of this one product (its price, description, SKU or id)
	 * has no stand-in: it is left out, or reduced to the address it holds.
	 *
	 * @return string|null Null when the link is not a share link.
	 */
	private static function share_link( string $href, array $product, array $images, callable $identity ): ?string {
		if ( ! preg_match( '~^(?:(?:https?:)?//(?<host>[^/?#]+)[^?#]*|mailto:[^?#]*)\?(?<query>[^#]*)(?<fragment>#.*)?$~is', $href, $link ) ) {
			return null;
		}
		$addresses = array();
		foreach ( array( (string) ( $product['url'] ?? '' ), (string) ( $product['source_route'] ?? '' ) ) as $reference ) {
			$path = trim( rawurldecode( (string) preg_replace( '~^(?:https?:)?//[^/?#]+|[?#].*$~is', '', $reference ) ), '/' );
			if ( '' !== $path ) {
				$addresses[] = preg_quote( $path, '~' );
			}
		}
		if ( ! $addresses ) {
			return null;
		}
		// The whole address, with any query of its own, up to the end of its word.
		$address = '~https?://([^\s/?#]+)/(?:' . implode( '|', array_unique( $addresses ) ) . ')/?(?:[?#]\S*)?(?=[.,;:!)\]"\x27]*(?:\s|$))~iu';
		$name    = self::text( (string) ( $product['name'] ?? '' ) );
		$title   = '/(?<![\p{L}\p{N}])' . str_replace( ' ', '\s+', preg_quote( $name, '/' ) ) . '(?![\p{L}\p{N}])/u';
		$site    = static fn( string $host ): string => (string) preg_replace( '/^www\./', '', strtolower( $host ) );
		$query   = array();
		$shares  = false;
		foreach ( explode( '&', $link['query'] ) as $parameter ) {
			list( $key, $value ) = array_pad( explode( '=', $parameter, 2 ), 2, '' );
			$text                = urldecode( $value );
			if ( 1 !== preg_match( '//u', $text ) ) {
				return null; // Undecodable text cannot be checked for product facts.
			}
			$holds_address = 1 === preg_match( $address, $text, $match );
			if ( $holds_address && $site( $match[1] ) === $site( $link['host'] ) ) {
				return null;
			}
			$shares = $shares || $holds_address;
			$bound  = (string) preg_replace( $address, Static_Site_Importer_Product_Grid_Runtime::SHARE_URL, $text );
			if ( ! $holds_address && preg_match( '~^(?:https?:)?//\S+$~i', $text ) ) {
				$pictured = in_array( $identity( $text ), $images, true ) || preg_match( '~\.(?:jpe?g|png|gif|webp|avif)(?:[/?#]|$)~i', $text );
				$bound    = $pictured ? Static_Site_Importer_Product_Grid_Runtime::SHARE_IMAGE : $text;
			} elseif ( '' !== $name ) {
				$bound = (string) preg_replace( $title, Static_Site_Importer_Product_Grid_Runtime::SHARE_TITLE, $bound );
			}
			if ( self::states_product_fact( $bound, $product ) ) {
				if ( ! $holds_address ) {
					continue;
				}
				$bound = Static_Site_Importer_Product_Grid_Runtime::SHARE_URL;
			}
			$query[] = $bound === $text ? $parameter : $key . '=' . rawurlencode( $bound );
		}
		return $shares ? substr( $href, 0, (int) strpos( $href, '?' ) + 1 ) . implode( '&', $query ) . ( $link['fragment'] ?? '' ) : null;
	}

	/** Whether text states the product's price, SKU or id, or quotes its description. */
	private static function states_product_fact( string $text, array $product ): bool {
		$text = self::text( $text );
		if ( '' !== $text && in_array( $text, array( (string) ( $product['id'] ?? '' ), (string) ( $product['sku'] ?? '' ) ), true ) ) {
			return true;
		}
		preg_match_all( '/' . Static_Site_Importer_Product_Finding_Materializer::PRICE_FIGURE . '/u', $text, $figures );
		foreach ( array( 'price', 'regular_price', 'sale_price' ) as $key ) {
			foreach ( '' === (string) ( $product[ $key ] ?? '' ) ? array() : $figures[0] as $figure ) {
				if ( (float) Static_Site_Importer_Product_Finding_Materializer::normalize_product_price( $figure ) === (float) $product[ $key ] ) {
					return true;
				}
			}
		}
		// Four words in a row are a quote; a shorter description is quoted whole.
		$words       = static fn( string $value ): array => (array) preg_split( '/[^\p{L}\p{N}]+/u', $value, -1, PREG_SPLIT_NO_EMPTY );
		$description = $words( self::text( (string) ( $product['description'] ?? '' ) ) );
		$quote       = min( 4, count( $description ) );
		$passage     = ' ' . implode( ' ', $description ) . ' ';
		$spoken      = $words( $text );
		$last        = count( $spoken ) - $quote;
		for ( $start = 0; 1 < $quote && $start <= $last; $start++ ) {
			if ( str_contains( $passage, ' ' . implode( ' ', array_slice( $spoken, $start, $quote ) ) . ' ' ) ) {
				return true;
			}
		}
		return false;
	}

	/** Bind only fields backed by the admitted producer row. */
	public static function bind_document( string $markup, array $product, ?array &$presentations = null, array $image_identities = array(), array $undisplayed_images = array() ): string {
		$identity = static function ( string $url ) use ( $image_identities ): string {
			$url = html_entity_decode( $url, ENT_QUOTES, 'UTF-8' );
			if ( isset( $image_identities[ $url ] ) ) {
				return $image_identities[ $url ];
			}
			$id = function_exists( 'attachment_url_to_postid' ) ? (int) attachment_url_to_postid( $url ) : 0;
			if ( $id && function_exists( 'get_post_meta' ) ) {
				$source = (string) get_post_meta( $id, '_static_site_importer_source_image', true );
				if ( '' !== $source ) {
					return $image_identities[ $source ] ?? $source;
				}
				// Page-media attachments carry capture aliases rather than the
				// product seeder's source-image meta (including duplicate uploads).
				$record = get_post_meta( $id, '_static_site_importer_asset_record', true );
				foreach ( is_array( $record ) ? ( $record['source_urls'] ?? array() ) : array() as $alias ) {
					if ( isset( $image_identities[ $alias ] ) ) {
						return $image_identities[ $alias ];
					}
				}
			}
			return $url;
		};
		$blocks   = parse_blocks( $markup );
		$images   = array_column( ! empty( $product['gallery']['images'] ) ? $product['gallery']['images'] : ( $product['images'] ?? array() ), 'src' );
		if ( empty( $product['gallery']['images'] ) ) {
			$images[] = $product['image'] ?? '';
		}
		// Rendered markup is also positive display evidence (older plans may
		// omit references). Check the whole document, not just the carousel.
		preg_match_all( '/<img\b[^>]*\bsrc=["\x27]([^"\x27]+)["\x27]/i', $markup, $displayed_sources );
		$undisplayed_images = array_diff( $undisplayed_images, array_map( $identity, $displayed_sources[1] ) );
		$images             = array_diff( array_unique( array_filter( array_map( $identity, $images ) ) ), $undisplayed_images );
		$gallery_path       = null;
		$gallery_size       = PHP_INT_MAX;
		$has_gallery        = false;
		$gallery_capture    = false;
		// Select before rewriting: a slide containing only one product image is
		// not a gallery. Prefer the smallest complete set, including custom groups.
		$select = static function ( array $nodes, string $parent_path = '' ) use ( &$select, $images, $identity, &$gallery_path, &$gallery_size, &$has_gallery, &$gallery_capture ): void {
			foreach ( $nodes as $index => $node ) {
				$path        = $parent_path . '/' . $index;
				$has_gallery = $has_gallery || 'woocommerce/product-image-gallery' === $node['blockName'];
				// Hidden roots and overlays are never the primary gallery candidate.
				if ( self::hidden_root( $node ) || self::lightbox_root( $node ) ) {
					continue;
				}
				$select( $node['innerBlocks'] ?? array(), $path );
				$html = serialize_block( $node );
				preg_match_all( '/<img\b[^>]*\bsrc=["\x27]([^"\x27]+)["\x27]/i', $html, $sources );
				$sources  = array_unique( array_map( $identity, $sources[1] ) );
				$captured = ! empty( $node['attrs']['thumbnails'] ) || ! empty( Static_Site_Importer_Product_Presentation::gallery_attrs( $node )['thumbnail'] );
				if ( null !== $node['blockName'] && $images && ! array_diff( $images, $sources ) && ! array_diff( $sources, $images ) && ( ( $captured && ! $gallery_capture ) || ( $captured === $gallery_capture && strlen( $html ) < $gallery_size ) ) ) {
					$gallery_path    = $path;
					$gallery_size    = strlen( $html );
					$gallery_capture = $captured;
				}
			}
		};
		$select( $blocks );
		// A product photo the page shows in another rendition than the catalog
		// image is the image labelled with the product itself. Each text-free
		// region showing only that photo hosts the live gallery.
		$labels      = array_values( array_unique( array_filter( array( self::text( (string) ( $product['image_alt'] ?? '' ) ), self::text( (string) ( $product['name'] ?? '' ) ) ) ) ) );
		$photo_paths = array();
		if ( ! $has_gallery && null === $gallery_path ) {
			$photos = static function ( array $nodes, string $parent_path = '' ) use ( &$photos, &$photo_paths, $labels ): void {
				foreach ( $nodes as $index => $node ) {
					$path = $parent_path . '/' . $index;
					if ( null === $node['blockName'] || self::hidden_root( $node ) || self::lightbox_root( $node ) ) {
						continue;
					}
					if ( self::labelled_photo( serialize_block( $node ), $labels ) ) {
						$photo_paths[ $path ] = true;
						continue;
					}
					$photos( $node['innerBlocks'] ?? array(), $path );
				}
			};
			$photos( $blocks );
		}
		$viewer_paths = $has_gallery || null !== $gallery_path || $photo_paths ? self::photo_viewer_paths( $blocks, $images, $labels, $identity ) : array();
		// A breadcrumb trail ends in the current page's own, unlinked name.
		$trail_ends = array();
		$trails     = static function ( array $nodes, string $parent_path = '' ) use ( &$trails, &$trail_ends ): void {
			foreach ( $nodes as $index => $node ) {
				$path = $parent_path . '/' . $index;
				if ( 'core/group' === $node['blockName'] && 'nav' === ( $node['attrs']['tagName'] ?? '' ) ) {
					$trail_ends[ self::last_text_path( $node['innerBlocks'] ?? array(), $path ) ] = true;
				}
				$trails( $node['innerBlocks'] ?? array(), $path );
			}
		};
		$trails( $blocks );
		$references = array();
		foreach ( array( (string) ( $product['url'] ?? '' ), (string) ( $product['source_route'] ?? '' ) ) as $reference ) {
			if ( 1 < strlen( trim( $reference, '/' ) ) ) {
				$references[] = rawurlencode( $reference );
				$references[] = str_contains( $reference, '://' ) ? $reference : '';
			}
		}
		$references = array_values( array_filter( array_unique( $references ) ) );
		$share      = static fn( string $href ): ?string => self::share_link( $href, $product, $images, $identity );
		$visit      = static function ( array $node, string $path ) use ( &$visit, $product, $gallery_path, $photo_paths, $viewer_paths, $trail_ends, $labels, $references, $share, $has_gallery, &$presentations, $images, $identity ): ?array {
			if ( isset( $viewer_paths[ $path ] ) ) {
				return null;
			}
			if ( ( $has_gallery || null !== $gallery_path || $photo_paths ) && ( self::hidden_root( $node ) || self::lightbox_root( $node ) ) ) {
				$html = serialize_block( $node );
				preg_match_all( '/<img\b[^>]*\bsrc=["\x27]([^"\x27]+)["\x27]/i', $html, $sources );
				if ( $sources[1] && ( ! array_diff( array_map( $identity, $sources[1] ), $images ) || ( $photo_paths && self::labelled_photo( $html, $labels ) ) ) ) {
					return null;
				}
			}
			if ( ! $has_gallery && ( $path === $gallery_path || isset( $photo_paths[ $path ] ) ) ) {
				return self::gallery_block( $node, $product['gallery'] ?? array(), $presentations );
			}
			$html = $node['innerHTML'] ?? '';
			$text = self::text( empty( $node['innerBlocks'] ) ? $html : serialize_block( $node ) );
			$role = '';
			$name = self::text( (string) ( $product['name'] ?? '' ) );
			if ( '' !== $name && $text === $name && 'core/heading' === $node['blockName'] ) {
				$role = 'name';
			}
			if ( '' !== $name && isset( $trail_ends[ $path ] ) && self::plain_paragraph( $node ) === $name ) {
				// Level 0 is the title as a paragraph.
				return self::dynamic_block( 'core/post-title', self::presentation_attrs( $node['attrs'] ?? array(), array( 'level' => 0 ) ) );
			}
			$sku_line = self::sku_line( $node, self::text( (string) ( $product['sku'] ?? '' ) ) );
			if ( null !== $sku_line ) {
				return $sku_line;
			}
			if ( in_array( $node['blockName'], array( 'core/paragraph', 'core/heading' ), true ) ) {
				foreach ( array( 'price', 'regular_price', 'sale_price' ) as $key ) {
					$price = (string) ( $product[ $key ] ?? '' );
					if ( self::shows_price( $text, $price ) ) {
						$role = 'price';
					}
				}
			}
			// The description may be one block or a list split across blocks;
			// the innermost block holding the whole passage takes it.
			$description = self::passage( self::text( (string) ( $product['description'] ?? '' ) ) );
			if ( '' !== $description && self::passage( self::block_text( $node ) ) === $description ) {
				$role = 'description';
				foreach ( $node['innerBlocks'] ?? array() as $child ) {
					if ( self::passage( self::block_text( $child ) ) === $description ) {
						$role = '';
					}
				}
			}
			$replacement = self::field( $node, $role );
			if ( null !== $replacement ) {
				return $replacement;
			}
			foreach ( $node['innerBlocks'] ?? array() as $index => $child ) {
				$node['innerBlocks'][ $index ] = $visit( $child, $path . '/' . $index );
			}
			$index = 0;
			foreach ( $node['innerContent'] ?? array() as $slot => $content ) {
				if ( null === $content && null === $node['innerBlocks'][ $index++ ] ) {
					$node['innerContent'][ $slot ] = '';
				}
			}
			$node['innerBlocks'] = array_values( array_filter( $node['innerBlocks'] ?? array() ) );
			foreach ( $node['innerContent'] ?? array() as $slot => $content ) {
				if ( is_string( $content ) ) {
					$node['innerContent'][ $slot ] = self::bind_product_references( $content, $references, $share );
				}
			}
			$node['innerHTML'] = self::bind_product_references( (string) ( $node['innerHTML'] ?? '' ), $references, $share );
			// A dynamic link block (a social icon) keeps its address as an attribute.
			$shared = is_string( $node['attrs']['url'] ?? null ) ? $share( $node['attrs']['url'] ) : null;
			if ( null !== $shared ) {
				$node['attrs']['url'] = $shared;
			}
			// An editor label naming the captured product is not layout.
			if ( in_array( self::text( (string) ( $node['attrs']['metadata']['name'] ?? '' ) ), $labels, true ) ) {
				unset( $node['attrs']['metadata']['name'] );
				if ( array() === $node['attrs']['metadata'] ) {
					unset( $node['attrs']['metadata'] );
				}
			}
			// The live gallery has links and controls of its own, which a button
			// around the captured photo cannot hold: keep that button's box only.
			if ( 'button' === ( $node['attrs']['metadata']['blocksEngineControlTagName'] ?? null ) && str_contains( serialize_blocks( $node['innerBlocks'] ), '<!-- wp:woocommerce/product-image-gallery ' ) ) {
				unset( $node['attrs']['metadata']['blocksEngineControlTagName'] );
				$node['attrs']['metadata']['blocksEngineControlBox'] = array_intersect_key( (array) ( $node['attrs']['metadata']['blocksEngineControlBox'] ?? array() ), array_flip( array( 'class', 'id', 'style' ) ) );
			}
			// Single-product context must inherit the current product, not the capture.
			if ( 'woocommerce/single-product' === $node['blockName'] ) {
				unset( $node['attrs']['productId'] );
			}
			return $node;
		};
		foreach ( $blocks as $index => $block ) {
			$blocks[ $index ] = $visit( $block, '/' . $index );
		}
		/** @var array<array{blockName: string|null, attrs: array, innerBlocks: array, innerHTML: string, innerContent: array}|null> $blocks */
		return serialize_blocks( array_values( array_filter( $blocks ) ) );
	}
}
