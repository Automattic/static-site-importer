<?php
/**
 * Front-end runtime for product loops that repeat an imported card.
 *
 * @package StaticSiteImporter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Renders the imported card of a WooCommerce product loop for each product,
 * and lays those cards out with the source grid CSS.
 *
 * The product grid materializer saves the card as the loop's product template,
 * marking each template slot with its role. This runtime fills each slot for
 * the product being rendered. The plan owns collection layout.
 *
 * The saved pages depend on it, so it travels with the imported site: this
 * file is self-contained and generated companions ship a renamed copy.
 */
final class Static_Site_Importer_Product_Grid_Runtime {
	/** Block metadata key that marks a template slot the render filter fills. */
	public const SLOT_KEY = 'staticSiteImporterItemSlot';

	/** Block metadata key on the archive template naming its source page's reconciliation identity. */
	public const ARCHIVE_DOCUMENT_KEY = 'staticSiteImporterArchiveDocument';

	/** Block metadata key naming the rich-text marker of the source text a live block replaces. */
	public const TEXT_MARKER_KEY = 'staticSiteImporterTextMarker';

	/** An engine rich-text marker, as a regular expression without delimiters. */
	public const TEXT_MARKER_PATTERN = 'blocks-engine-richtext-[a-f0-9]+-[0-9]+';

	/** Metadata on a native cart opener. */
	public const CART_LINK_KEY = 'staticSiteImporterCartLink';

	/** Stand-ins for the current product's address, title and main image in a share link's query. */
	public const SHARE_URL   = 'ssi-product-url';
	public const SHARE_TITLE = 'ssi-product-title';
	public const SHARE_IMAGE = 'ssi-product-image';

	/** Persistent source badge templates for AJAX requests. */
	public const CART_BADGES_OPTION = 'static_site_importer_cart_badges';

	/** The imported document that styles store views, per theme: its post ID, reconciliation identity and public route. */
	public const STORE_DOCUMENTS_OPTION = 'static_site_importer_store_documents';

	/** Product meta holding the captured label of a product published without a price (written by the product seeder). */
	public const PRICE_LABEL_META = '_static_site_importer_price_label';

	/** Product meta holding captured affixes, separate from the numeric price. */
	public const PRICE_PRESENTATION_META = '_static_site_importer_price_presentation';

	/** Class scoping the imported card image link. */
	public const CARD_CLASS = 'ssi-item-template-card';

	/** Class of a live description that takes the place of one captured text block. */
	public const DESCRIPTION_CLASS = 'ssi-live-description';

	/** Declared before any stylesheet, so a source that layers its own rules still wins over these layers. */
	public const LAYER_ORDER = '@layer woocommerce,ssi-live-description;';

	/** Block attributes an owner's design edit changes; none of them holds product data. */
	private const DESIGN_ATTRIBUTES = array( 'className', 'align', 'textAlign', 'textColor', 'backgroundColor', 'gradient', 'borderColor', 'fontSize', 'fontFamily', 'style', 'layout' );

	/** Attachment size that holds a file the source cut the photo to, named by both its sides. */
	public const CUT_PHOTO_SIZE = '/^ssi-source-\d+x\d+$/D';
	/** On an attachment size: the plan path of the source file it is. */
	public const PHOTO_SOURCE_KEY = 'ssi-source';

	/** Image block attributes that name the picture or its size. */
	private const PICTURE_ATTRIBUTES = array( 'id', 'sizeSlug', 'width', 'height', 'aspectRatio', 'scale' );

	/**
	 * The recorded store document, once its post is deleted and this request still serves it.
	 *
	 * @var array{id:int,identity:string,route:string}|null
	 */
	private static ?array $deleted_document = null;

	/** Register the shared runtime hooks once. */
	public static function register(): void {
		// Every copy (the importer's own, each generated companion's renamed one)
		// shares this constant, so only the first copy to register fills slots.
		if ( defined( 'STATIC_SITE_IMPORTER_PRODUCT_GRID_RUNTIME_REGISTERED' ) ) {
			return;
		}
		define( 'STATIC_SITE_IMPORTER_PRODUCT_GRID_RUNTIME_REGISTERED', true );
		add_filter( 'woocommerce_dropdown_variation_attribute_options_args', array( self::class, 'variation_placeholder' ) );
		add_filter( 'woocommerce_attribute_label', array( self::class, 'variation_label' ), 10, 3 );
		add_filter( 'woocommerce_product_single_add_to_cart_text', array( self::class, 'submit_text' ), 10, 2 );
		add_action( 'woocommerce_before_add_to_cart_quantity', array( self::class, 'quantity_caption' ) );
		add_action( 'woocommerce_after_add_to_cart_quantity', array( self::class, 'close_quantity_caption' ) );
		add_action( 'woocommerce_before_variations_form', array( self::class, 'open_variation_form' ) );
		add_action( 'woocommerce_after_variations_form', array( self::class, 'close_variation_form' ) );
		add_filter( 'blocks_engine_document_id', array( self::class, 'archive_document_id' ), 20 );
		add_filter( 'blocks_engine_document_id', array( self::class, 'store_document_id' ), 20 );
		add_action( 'before_delete_post', array( self::class, 'keep_store_document' ) );
		add_filter( 'blocks_engine_served_route', array( self::class, 'served_route' ), 10, 2 );
		add_filter( 'render_block', array( self::class, 'render_slot' ), 10, 2 );
		add_filter( 'woocommerce_add_to_cart_fragments', array( self::class, 'cart_fragments' ) );
		add_filter( 'woocommerce_empty_price_html', array( self::class, 'price_label' ), 10, 2 );
		add_filter( 'render_block_woocommerce/add-to-cart-form', array( self::class, 'render_bound_layout' ), 20, 2 );
		add_filter( 'render_block_woocommerce/product-image-gallery', array( self::class, 'photo_sizes' ), 20, 2 );
		add_filter( 'render_block_woocommerce/product-image', array( self::class, 'card_photo_files' ), 20, 2 );
		add_filter( 'render_block_woocommerce/cart', array( self::class, 'render_device_view' ), 20, 2 );
		add_filter( 'render_block_woocommerce/checkout', array( self::class, 'render_device_view' ), 20, 2 );
		add_filter( 'post_class', array( self::class, 'item_classes' ), 10, 2 );
		// WooCommerce's gallery block turns zoom on at the default priority.
		add_filter( 'woocommerce_single_product_zoom_enabled', array( self::class, 'photo_zoom' ), 20 );
		add_filter( 'render_block_woocommerce/product-image-gallery', array( self::class, 'rest_drawn_picture' ) );
		add_filter( 'woocommerce_get_price_html', array( self::class, 'price_affixes' ), 10, 2 );
		add_action( 'wp_enqueue_scripts', array( self::class, 'enqueue_layout' ), 20 );
		add_filter( 'page_template_hierarchy', array( self::class, 'imported_store_page_templates' ), 20 );
		add_action( 'enqueue_block_assets', array( self::class, 'enqueue_editor_layout' ) );
		add_action( 'enqueue_block_editor_assets', array( self::class, 'enqueue_editor_script' ) );
		add_action( 'rest_api_init', array( self::class, 'register_slot_route' ) );
	}

	/**
	 * Print a price-on-request product's captured label where its price goes.
	 *
	 * @param string $html    WooCommerce empty-price markup.
	 * @param mixed  $product Product being rendered.
	 */
	public static function price_label( $html, $product ): string {
		$label = is_object( $product ) && method_exists( $product, 'get_meta' ) ? (string) $product->get_meta( self::PRICE_LABEL_META ) : '';
		return '' === $label ? (string) $html : '<span class="ssi-price-label">' . esc_html( $label ) . '</span>';
	}

	/** Fill only the declared badge, preserving the surrounding source markup. */
	public static function cart_badge( string $html, string $selector, string $id ): string {
		if ( '' === $selector || ! preg_match( '/^[a-f0-9]{24}$/', $id ) ) {
			return '';
		}
		// The producer emits a local attribute, class or id selector, not its
		// structural source_selector. Never interpret a selector as HTML.
		$attribute = '';
		$value     = null;
		$class     = '';
		if ( preg_match( '/^\[([a-zA-Z_:][-a-zA-Z0-9_:.]*)\]$/', $selector, $match ) ) {
			$attribute = $match[1];
		} elseif ( preg_match( '/^([.#])([-a-zA-Z0-9_]+)$/', $selector, $match ) ) {
			$attribute = '#' === $match[1] ? 'id' : '';
			$value     = $match[2];
			$class     = '.' === $match[1] ? $value : '';
		} else {
			return '';
		}
		$tags = new WP_HTML_Tag_Processor( $html );
		while ( $tags->next_tag() ) {
			if ( '' !== $class ? ! $tags->has_class( $class ) : ( null === $tags->get_attribute( $attribute ) || ( null !== $value && $value !== $tags->get_attribute( $attribute ) ) ) ) {
				continue;
			}
			$tag = strtolower( $tags->get_tag() );
			$tags->set_attribute( 'data-ssi-cart-badge', $id );
			$marked = $tags->get_updated_html();
			if ( preg_match( '~<' . $tag . '\\b[^>]*data-ssi-cart-badge="' . $id . '"[^>]*>.*?</' . $tag . '>~s', $marked, $badge ) ) {
				return $badge[0];
			}
			return '';
		}
		return '';
	}

	/** Render a source badge with the current WooCommerce count. */
	private static function live_cart_badge( string $badge ): string {
		// Woo's frontend cart may not have initialized on an early render.
		/** @var mixed $cart */
		$cart  = function_exists( 'WC' ) ? WC()->cart : null;
		$count = is_object( $cart ) && method_exists( $cart, 'get_cart_contents_count' ) ? (int) $cart->get_cart_contents_count() : 0;
		$tags  = new WP_HTML_Tag_Processor( $badge );
		if ( ! $tags->next_tag() ) {
			return $badge;
		}
		if ( $count > 0 ) {
			$tags->remove_attribute( 'hidden' );
		} else {
			$tags->set_attribute( 'hidden', true );
		}
		$badge = $tags->get_updated_html();
		return (string) preg_replace( '~^(<[^>]+>).*?(</[^>]+>)$~s', '${1}' . $count . '${2}', $badge );
	}

	/** Navigate at render time; the editor retains the original native block. */
	public static function render_cart_link( string $content, array $block ): string {
		$marker = $block['attrs']['metadata'][ self::CART_LINK_KEY ] ?? null;
		if ( ! is_array( $marker ) || ! function_exists( 'wc_get_cart_url' ) || ! function_exists( 'WC' ) ) {
			return $content;
		}
		$badge = self::cart_badge( $content, (string) ( $marker['badge_selector'] ?? '' ), (string) ( $marker['id'] ?? '' ) );
		if ( '' !== $badge ) {
			// Mark before replacing, so identical badges outside this control
			// are never touched by a page-wide search.
			// The source badge differs only by our stable marker attribute.
			$source  = preg_replace( '/ data-ssi-cart-badge="[a-f0-9]+"/', '', $badge );
			$content = str_replace( $source, self::live_cart_badge( $badge ), $content );
		}
		$tags = new WP_HTML_Tag_Processor( $content );
		while ( $tags->next_tag() ) {
			if ( ! in_array( $tags->get_tag(), array( 'BUTTON', 'A' ), true ) ) {
				continue;
			}
			$button = 'BUTTON' === $tags->get_tag();
			$tags->set_attribute( 'href', wc_get_cart_url() );
			$tags->remove_attribute( 'type' );
			$content = $tags->get_updated_html();
			if ( $button ) {
				$element = self::first_element_span( $content, 'BUTTON' );
				if ( null !== $element ) {
					[ $start, , $close, $end ] = $element;
					$content                   = substr_replace( $content, '</a>', $close, $end - $close );
					$content                   = substr_replace( $content, '<a', $start, strlen( '<button' ) );
				}
			}
			if ( function_exists( 'wp_enqueue_script' ) ) {
				wp_enqueue_script( 'wc-cart-fragments' );
			}
			break;
		}
		return $content;
	}

	/** AJAX requests use saved templates even when no page was rendered. */
	public static function cart_fragments( array $fragments ): array {
		foreach ( (array) get_option( self::CART_BADGES_OPTION, array() ) as $id => $badge ) {
			if ( is_string( $id ) && preg_match( '/^[a-f0-9]{24}$/', $id ) && is_string( $badge ) ) {
				$fragments[ '[data-ssi-cart-badge="' . $id . '"]' ] = self::live_cart_badge( $badge );
			}
		}
		return $fragments;
	}

	/** Supply source identity only for imported products without an existing route. */
	public static function served_route( mixed $route, mixed $document ): mixed {
		$deleted = null !== self::$deleted_document && in_array( $document, array( 0, self::$deleted_document['id'] ), true );
		if ( null !== $route || ( ! $deleted && ( ! is_int( $document ) || $document <= 0 || 'product' !== get_post_type( $document ) ) ) ) {
			return $route;
		}
		$source = $deleted ? self::$deleted_document['route'] : get_post_meta( $document, '_static_site_importer_source_route', true );
		if ( ! is_string( $source ) || '' === trim( $source, '/' ) || preg_match( '/%(?![a-f0-9]{2})/i', $source ) ) {
			return $route;
		}
		// Check decoded syntax too: escaped separators or traversal must not bypass validation.
		$path = rawurldecode( $source );
		if ( preg_match( '/[\x00-\x20\x7f\\\\:?#%]|\/\/|\.\./', $path ) ) {
			return $route;
		}
		return '/' . trim( $source, '/' );
	}

	/** Read only validated plain text, including in generated companion runtimes. */
	private static function variation_wording( mixed $product, string $attribute ): array {
		$key = sanitize_title( $attribute );
		// Woo prefixes global attribute taxonomies; source controls name the attribute.
		return self::stored_wording( $product, '_static_site_importer_variation_wording', array( $key, str_starts_with( $key, 'pa_' ) ? substr( $key, 3 ) : $key ) );
	}

	/** The source's wording for a purchase control (`quantity` or `submit`). */
	private static function purchase_wording( mixed $product, string $role ): array {
		return self::stored_wording( $product, '_static_site_importer_purchase_wording', array( $role ) );
	}

	/** Woo keeps rendering and escaping the native button; only its wording is the source's. */
	public static function submit_text( mixed $text, mixed $product = null ): mixed {
		return self::purchase_wording( $product, 'submit' )['label'] ?? $text;
	}

	/**
	 * Restore the source's visible quantity caption before the native quantity
	 * control, in one box the captured presentation can lay out as a row. Without
	 * a captured row the box draws nothing and the caption stays above. Woo
	 * already names the input for assistive technology, so the caption is
	 * presentational and hidden from it.
	 */
	public static function quantity_caption(): void {
		global $product;
		$label = self::purchase_wording( $product, 'quantity' )['label'] ?? '';
		if ( '' !== $label ) {
			self::$in_quantity_caption = true;
			echo '<div class="ssi-purchase-quantity"><span class="ssi-purchase-quantity-label" aria-hidden="true">' . esc_html( $label ) . '</span>';
		}
	}

	/** True while the box around the caption and the native quantity is open. */
	private static bool $in_quantity_caption = false;

	public static function close_quantity_caption(): void {
		if ( self::$in_quantity_caption ) {
			self::$in_quantity_caption = false;
			echo '</div>';
		}
	}

	/**
	 * The first stored row among `$keys`, accepted only as canonical plain text.
	 *
	 * @param array<int,string> $keys
	 */
	private static function stored_wording( mixed $product, string $meta_key, array $keys ): array {
		if ( ! is_object( $product ) || ! method_exists( $product, 'get_id' ) ) {
			return array();
		}
		$wording = get_post_meta( $product->get_id(), $meta_key, true );
		$row     = array();
		foreach ( $keys as $key ) {
			if ( is_array( $wording ) && isset( $wording[ $key ] ) ) {
				$row = $wording[ $key ];
				break;
			}
		}
		if ( ! is_array( $row ) ) {
			return array();
		}
		foreach ( $row as $key => $text ) {
			if ( ! in_array( $key, array( 'label', 'placeholder' ), true ) || ! is_string( $text ) || '' === $text || trim( $text ) !== $text || preg_match( '/[<>\x00-\x1f\x7f]|\s{2,}/u', $text ) || html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) !== $text ) {
				return array();
			}
		}
		return $row;
	}

	/** Woo owns option escaping and selection behavior. */
	public static function variation_placeholder( array $args ): array {
		$row = self::variation_wording( $args['product'] ?? null, (string) ( $args['attribute'] ?? '' ) );
		if ( isset( $row['placeholder'] ) ) {
			$args['show_option_none'] = $row['placeholder'];
		}
		return $args;
	}

	/** True only while Woo renders the native variations form. */
	private static bool $in_variation_form = false;

	public static function open_variation_form(): void {
		self::$in_variation_form = true;
	}

	public static function close_variation_form(): void {
		self::$in_variation_form = false;
	}

	/** Only the product's own native variations form may rename labels. */
	public static function variation_label( string $label, string $attribute, mixed $label_product ): string {
		global $product;
		if ( ! self::$in_variation_form || ( $label_product && ( ! is_object( $product ) || ! method_exists( $product, 'get_id' ) || $label_product->get_id() !== $product->get_id() ) ) ) {
			return $label;
		}
		return self::variation_wording( $product, $attribute )['label'] ?? $label;
	}

	/**
	 * Locate an opening tag and its matching closer in the original bytes.
	 *
	 * @param string      $html Rendered block.
	 * @param string|null $tag  Opening tag to locate, or null for the first tag.
	 * @return array{int,int,int,int}|null Start and end of each tag.
	 */
	private static function first_element_span( string $html, ?string $tag ): ?array {
		$tags = new class( $html ) extends WP_HTML_Tag_Processor {
			/**
			 * Current tag's original byte span.
			 *
			 * @return array{int,int} Byte offset and length.
			 */
			public function span(): array {
				$this->set_bookmark( 'ssi-current' );
				$span = $this->bookmarks['ssi-current'];
				return array( $span->start, $span->length );
			}
		};
		if ( ! $tags->next_tag( array( 'tag_name' => $tag ) ) ) {
			return null;
		}
		$tag                = $tags->get_tag();
		[ $start, $length ] = $tags->span();
		$depth              = 1;
		while ( $tags->next_tag(
			array(
				'tag_name'    => $tag,
				'tag_closers' => 'visit',
			)
		) ) {
			$depth += $tags->is_tag_closer() ? -1 : 1;
			if ( 0 === $depth ) {
				[ $close, $close_length ] = $tags->span();
				return array( $start, $start + $length, $close, $close + $close_length );
			}
		}
		return null;
	}

	/**
	 * Remove classic Woo outer spacing only inside importer-bound blocks. A form
	 * whose source shows no quantity control submits Woo's default quantity from
	 * a hidden input, as Woo does for a product with a fixed quantity.
	 */
	public static function render_bound_layout( string $content, array $block ): string {
		if ( 'woocommerce/add-to-cart-form' !== ( $block['blockName'] ?? '' ) || true !== ( $block['attrs']['metadata']['staticSiteImporterFieldPresentation']['bound'] ?? false ) ) {
			return $content;
		}
		$fixed = false === ( $block['attrs']['metadata']['staticSiteImporterFieldPresentation']['quantity'] ?? null );
		$tags  = new WP_HTML_Tag_Processor( $content );
		while ( $tags->next_tag() ) {
			if ( $fixed && 'DIV' === $tags->get_tag() && $tags->has_class( 'quantity' ) ) {
				$tags->set_attribute( 'style', 'display:none' );
			} elseif ( $fixed && 'INPUT' === $tags->get_tag() && 'quantity' === $tags->get_attribute( 'name' ) ) {
				$tags->set_attribute( 'type', 'hidden' );
			}
			// Woo lays the row out as columns for the quantity box and the button.
			$row = $fixed && ( ( 'FORM' === $tags->get_tag() && $tags->has_class( 'cart' ) && ! $tags->has_class( 'variations_form' ) ) || $tags->has_class( 'woocommerce-variation-add-to-cart' ) );
			if ( ( 'FORM' === $tags->get_tag() && $tags->has_class( 'cart' ) ) || ( 'TABLE' === $tags->get_tag() && $tags->has_class( 'variations' ) ) ) {
				$tags->set_attribute( 'style', rtrim( (string) $tags->get_attribute( 'style' ), ';' ) . ';margin:0' );
			}
			if ( $row ) {
				$tags->set_attribute( 'style', rtrim( (string) $tags->get_attribute( 'style' ), ';' ) . ';display:block' );
			}
		}
		return self::pin_purchase_button( $tags->get_updated_html(), (string) ( $block['attrs']['className'] ?? '' ) );
	}

	/**
	 * Name the width the imported frame shows a photo at. WooCommerce names the
	 * width of its own image size, and the browser then picks a file for that.
	 */
	public static function photo_sizes( string $content, array $block ): string {
		$width = $block['attrs']['metadata']['staticSiteImporterFieldPresentation']['photoWidth'] ?? 0;
		if ( ! is_int( $width ) || $width <= 0 ) {
			return $content;
		}
		$tags = new WP_HTML_Tag_Processor( $content );
		while ( $tags->next_tag( array( 'tag_name' => 'IMG' ) ) ) {
			$sizes = $tags->get_attribute( 'sizes' );
			if ( is_string( $sizes ) && null !== $tags->get_attribute( 'data-large_image' ) ) {
				$tags->set_attribute( 'sizes', ( str_starts_with( $sizes, 'auto' ) ? 'auto, ' : '' ) . sprintf( '(max-width: %1$dpx) 100vw, %1$dpx', $width ) );
			}
		}
		return $tags->get_updated_html();
	}

	/**
	 * Offer the browser the files the source cut a photo to for its cards.
	 *
	 * WordPress lists only files of the photo's own shape. A card that fills a
	 * frame of another shape cuts the photo itself, so the source's cut files
	 * show the same picture there. Where the source chose the file by device, a
	 * `<picture>` repeats that choice at any density. A photo without such files,
	 * or a frame the owner gave another shape, stays as WooCommerce prints it.
	 *
	 * @param string $content Rendered block.
	 * @param array  $block   Parsed block.
	 */
	public static function card_photo_files( string $content, array $block ): string {
		$attrs = $block['attrs'] ?? array();
		$shape = $attrs['metadata']['staticSiteImporterFieldPresentation']['photoShape'] ?? '';
		$frame = $attrs['style']['dimensions']['aspectRatio'] ?? $attrs['aspectRatio'] ?? $shape;
		$sized = array( (string) ( $attrs['width'] ?? '' ), (string) ( $attrs['height'] ?? '' ) );
		if ( preg_match( '/^[\d.]+px$/D', $sized[0] ) && preg_match( '/^[\d.]+px$/D', $sized[1] ) ) {
			$frame = (float) $sized[0] . '/' . (float) $sized[1];
		}
		$tags = new WP_HTML_Tag_Processor( $content );
		if ( '' === $shape || 'cover' !== ( $attrs['scale'] ?? 'cover' ) || ! is_string( $frame ) || ! preg_match( '~^\s*([\d.]+)\s*(?:/\s*([\d.]+)\s*)?$~D', $frame, $sides )
			|| (float) $sides[1] <= 0 || (float) ( $sides[2] ?? 1 ) <= 0 || ! $tags->next_tag( array( 'tag_name' => 'IMG' ) ) ) {
			return $content;
		}
		$ratio    = (float) $sides[1] / (float) ( $sides[2] ?? 1 );
		$id       = (int) $tags->get_attribute( 'data-image-id' );
		$metadata = $id > 0 ? wp_get_attachment_metadata( $id ) : false;
		$url      = $id > 0 ? wp_get_attachment_url( $id ) : false;
		$folder   = is_string( $url ) ? dirname( $url ) . '/' : '';
		$files    = array();
		$cut      = array();
		foreach ( ! empty( $metadata['sizes'] ) && '' !== $folder ? $metadata['sizes'] : array() as $name => $size ) {
			// A pixel of rounding is no other shape.
			if ( preg_match( self::CUT_PHOTO_SIZE, (string) $name ) && abs( $size['width'] / $ratio - $size['height'] ) <= 1 ) {
				$files[ (int) $size['width'] ] = $folder . $size['file'] . ' ' . (int) $size['width'] . 'w';
				$cut[ (string) $name ]         = $folder . $size['file'];
			}
		}
		if ( ! $files ) {
			return $content;
		}
		$width  = (int) $tags->get_attribute( 'width' );
		$listed = $tags->get_attribute( 'srcset' );
		$listed = is_string( $listed ) && '' !== $listed ? $listed : $tags->get_attribute( 'src' ) . ' ' . $width . 'w';
		foreach ( explode( ', ', $listed ) as $candidate ) {
			$files += array( (int) substr( (string) strrchr( $candidate, ' ' ), 1 ) => $candidate );
		}
		$tags->set_attribute( 'srcset', implode( ', ', $files ) );
		if ( ! is_string( $tags->get_attribute( 'sizes' ) ) ) {
			$tags->set_attribute( 'sizes', ( 'lazy' === $tags->get_attribute( 'loading' ) ? 'auto, ' : '' ) . sprintf( '(max-width: %1$dpx) 100vw, %1$dpx', $width ) );
		}
		$sources = '';
		foreach ( $attrs['metadata']['staticSiteImporterFieldPresentation']['photoDevices'] ?? array() as $device ) {
			$file = $cut[ 'ssi-source-' . ( $device['size'] ?? '' ) ] ?? '';
			if ( '' !== $file && ! empty( $device['media'] ) ) {
				$sources .= '<source media="' . esc_attr( $device['media'] ) . '" srcset="' . esc_url( $file ) . '">';
			}
		}
		$html = $tags->get_updated_html();
		return '' === $sources ? $html : (string) preg_replace_callback(
			'/<img\b(?:[^>"\']|"[^"]*"|\'[^\']*\')*>/i',
			static fn( array $image ): string => '<picture style="display:contents">' . $sources . $image[0] . '</picture>',
			$html,
			1
		);
	}

	/**
	 * Repeat the native purchase button for a source that pins a copy of it to
	 * the screen. The copy sits in the same form, so it buys the same product
	 * with the chosen quantity, and WooCommerce enables or disables both.
	 */
	private static function pin_purchase_button( string $html, string $class_name ): string {
		$classes = preg_split( '/\s+/', $class_name, -1, PREG_SPLIT_NO_EMPTY );
		if ( ! is_array( $classes ) || ! in_array( 'ssi-pinned-purchase', $classes, true )
			|| 1 !== preg_match_all( '~<button\b[^>]*\bsingle_add_to_cart_button\b[^>]*>.*?</button>~s', $html, $buttons, PREG_OFFSET_CAPTURE ) ) {
			return $html;
		}
		list( $button, $offset ) = $buttons[0][0];

		$after_scroll = in_array( 'ssi-pinned-after-scroll', $classes, true );
		$copy         = new WP_HTML_Tag_Processor( $button );
		$copy->next_tag();
		$copy->remove_attribute( 'id' );
		$copy->add_class( 'ssi-pinned-button' );
		if ( $after_scroll ) {
			$copy->add_class( 'ssi-pinned-resting' );
		}
		return substr_replace( $html, $copy->get_updated_html() . ( $after_scroll ? wp_get_inline_script_tag( self::pinned_button_script() ) : '' ), $offset + strlen( $button ), 0 );
	}

	/**
	 * Show the pinned copy only while the button before it is above the screen.
	 * Scrolling is captured, so a page that scrolls inside its own container counts.
	 */
	private static function pinned_button_script(): string {
		return '(function(){var copy=document.currentScript.previousElementSibling,button=copy.previousElementSibling;'
			. 'function update(){var box=button.getBoundingClientRect();copy.classList.toggle("ssi-pinned-resting",!box.height||box.bottom>0);}'
			. 'document.addEventListener("scroll",update,{capture:true,passive:true});window.addEventListener("resize",update);update();})();';
	}

	/**
	 * Serve a store view without its own captured document (a product, the
	 * cart, checkout or account page) in an imported document's context: its
	 * root classes, stylesheets and scripts. The theme scopes the source
	 * design, chrome included, to captured documents; store views share the
	 * product design. A product uses the imported page its source route names.
	 * Any other view uses the store document the import recorded, whether or
	 * not the owner has since unpublished or deleted its product.
	 *
	 * @param mixed $id Default document ID.
	 */
	public static function store_document_id( mixed $id ): mixed {
		if ( ! is_int( $id ) || $id <= 0 || get_queried_object_id() !== $id || '' !== (string) get_post_meta( $id, '_blocks_engine_reconciliation_identity', true ) ) {
			return $id;
		}
		$is_product  = is_singular( 'product' );
		$store_pages = function_exists( 'wc_get_page_id' ) ? array( wc_get_page_id( 'cart' ), wc_get_page_id( 'checkout' ), wc_get_page_id( 'myaccount' ) ) : array();
		if ( ! $is_product && ! in_array( $id, $store_pages, true ) ) {
			return $id;
		}
		// The theme asks once per document-scoped hook; resolve each view once per request.
		static $resolved = array();
		if ( ! isset( $resolved[ $id ] ) ) {
			$document = $is_product ? self::source_page_id( array( $id ) ) : 0;
			if ( 0 === $document ) {
				$record   = self::recorded_store_document();
				$document = $record['id'] ?? self::first_store_document_id();
				if ( null !== $record && get_post_meta( $document, '_blocks_engine_reconciliation_identity', true ) !== $record['identity'] ) {
					self::$deleted_document = $record;
					add_filter( 'get_post_metadata', array( self::class, 'deleted_document_identity' ), 10, 3 );
				}
			}
			$resolved[ $id ] = 0 === $document ? $id : $document;
		}
		// A menu link compares its address with the document's. A deleted post has
		// no address, which reads as the homepage's; no document matches no link.
		if ( null !== self::$deleted_document && self::$deleted_document['id'] === $resolved[ $id ] && ( doing_filter( 'render_block_core/navigation-link' ) || doing_filter( 'render_block_core/navigation-submenu' ) ) ) {
			return 0;
		}
		return $resolved[ $id ];
	}

	/**
	 * Answer for the deleted store document with its identity, by which the
	 * theme picks the document's styles.
	 *
	 * @param mixed $value Value another filter supplies, or null.
	 * @param mixed $id    Post ID.
	 * @param mixed $key   Metadata key.
	 */
	public static function deleted_document_identity( mixed $value, mixed $id, mixed $key ): mixed {
		return '_blocks_engine_reconciliation_identity' === $key && null !== self::$deleted_document && self::$deleted_document['id'] === (int) $id ? array( self::$deleted_document['identity'] ) : $value;
	}

	/**
	 * Record the store document of a site imported without a record before the
	 * product that carries it is deleted for good.
	 */
	public static function keep_store_document( mixed $id ): void {
		// An import records its own document, and its rollback deletes products.
		if ( defined( 'WP_IMPORTING' ) || 'product' !== get_post_type( (int) $id ) || null !== self::recorded_store_document() ) {
			return;
		}
		$document = self::describe_document( self::first_store_document_id() );
		if ( null !== $document ) {
			update_option( self::STORE_DOCUMENTS_OPTION, array( get_template() => $document ) + (array) get_option( self::STORE_DOCUMENTS_OPTION, array() ), false );
		}
	}

	/** @return array{id:int,identity:string,route:string}|null The active theme's recorded store document. */
	private static function recorded_store_document(): ?array {
		$document = ( (array) get_option( self::STORE_DOCUMENTS_OPTION, array() ) )[ get_template() ] ?? null;
		return is_array( $document ) && is_int( $document['id'] ?? null ) && is_string( $document['identity'] ?? null ) && is_string( $document['route'] ?? null ) ? $document : null;
	}

	/**
	 * What styling a store view needs of an imported document, with or without its post.
	 *
	 * @return array{id:int,identity:string,route:string}|null
	 */
	public static function describe_document( int $id ): ?array {
		$identity = $id > 0 ? (string) get_post_meta( $id, '_blocks_engine_reconciliation_identity', true ) : '';
		if ( '' === $identity ) {
			return null;
		}
		$route = 'page' === get_post_type( $id ) ? get_page_uri( $id ) : get_post_meta( $id, '_static_site_importer_source_route', true );
		return array(
			'id'       => $id,
			'identity' => $identity,
			'route'    => '/' . trim( (string) $route, '/' ),
		);
	}

	/**
	 * The lowest-ID captured product or, when no product carries a captured
	 * document, a page some product's source route names; 0 without either.
	 */
	public static function first_store_document_id(): int {
		$product = self::product_ids_with( '_blocks_engine_reconciliation_identity', 1 )[0] ?? 0;
		// Bounded: this can run while serving a view, whatever the catalog size.
		return 0 !== $product ? $product : self::source_page_id( self::product_ids_with( '_static_site_importer_source_route', 100 ) );
	}

	/**
	 * Products carrying a meta key, lowest ID first. The owner may have
	 * unpublished them: the imported design does not depend on that.
	 *
	 * @return array<int,int>
	 */
	private static function product_ids_with( string $meta_key, int $limit ): array {
		return array_map(
			'intval',
			get_posts(
				array(
					'post_type'      => 'product',
					'post_status'    => array( 'publish', 'future', 'draft', 'pending', 'private', 'trash' ),
					'posts_per_page' => $limit,
					'orderby'        => 'ID',
					'order'          => 'ASC',
					'fields'         => 'ids',
					'meta_key'       => $meta_key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Imported document identity lookup.
					'meta_compare'   => 'EXISTS',
				)
			)
		);
	}

	/**
	 * The first published imported page that these products' source routes name,
	 * or 0. A product records the public route (`/catalog/widget`); a page
	 * records its source file (`catalog/widget/index.html`, `catalog/widget.html`).
	 *
	 * @param array<int,int> $product_ids Product IDs.
	 */
	private static function source_page_id( array $product_ids ): int {
		update_meta_cache( 'post', $product_ids );
		$sources = array();
		foreach ( $product_ids as $product_id ) {
			$route = trim( (string) get_post_meta( $product_id, '_static_site_importer_source_route', true ), '/' );
			if ( '' === $route ) {
				continue;
			}
			foreach ( array_unique( array( $route, rawurldecode( $route ) ) ) as $path ) {
				array_push( $sources, $path, $path . '/index.html', $path . '/index.htm', $path . '.html', $path . '.htm' );
			}
		}
		if ( array() === $sources ) {
			return 0;
		}
		$pages = get_posts(
			array(
				'post_type'      => 'page',
				'post_status'    => 'publish',
				'posts_per_page' => 1,
				'orderby'        => 'ID',
				'order'          => 'ASC',
				'fields'         => 'ids',
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Imported document identity lookup.
					array(
						'key'     => '_static_site_importer_source_route',
						'value'   => $sources,
						'compare' => 'IN',
					),
					array(
						'key'     => '_blocks_engine_reconciliation_identity',
						'compare' => 'EXISTS',
					),
				),
			)
		);
		return (int) ( $pages[0] ?? 0 );
	}

	/**
	 * Resolve the archive's portable source identity against the imported page records.
	 *
	 * @param mixed $id Default document ID.
	 */
	public static function archive_document_id( mixed $id ): mixed {
		if ( ! function_exists( 'is_shop' ) || ! function_exists( 'is_product_taxonomy' ) || ! ( is_shop() || is_product_taxonomy() ) ) {
			return $id;
		}
		// The theme asks once per page-scoped stylesheet; resolve once per request.
		static $resolved = array();
		$path            = function_exists( 'get_theme_file_path' ) ? get_theme_file_path( 'templates/archive-product.html' ) : '';
		if ( ! array_key_exists( $path, $resolved ) ) {
			$resolved[ $path ] = 0;
			$markup            = '' !== $path && is_readable( $path ) ? file_get_contents( $path ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read the active theme's archive identity.
			// Block attribute JSON may contain whitespace around the identity separator.
			if ( is_string( $markup ) && preg_match( '/"' . self::ARCHIVE_DOCUMENT_KEY . '"\s*:\s*"([a-f0-9]{64})"/', $markup, $match ) ) {
				$pages             = get_posts(
					array(
						'post_type'      => 'page',
						'post_status'    => 'publish',
						'posts_per_page' => 1,
						'fields'         => 'ids',
						'meta_key'       => '_blocks_engine_reconciliation_identity', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Imported document identity lookup.
						'meta_value'     => $match[1], // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Imported document identity lookup.
					)
				);
				$resolved[ $path ] = empty( $pages ) ? 0 : (int) $pages[0];
			}
		}
		return 0 === $resolved[ $path ] ? $id : $resolved[ $path ];
	}

	/**
	 * Fill one template slot for the product the loop is rendering.
	 *
	 * @param string              $content Rendered slot.
	 * @param array<string,mixed> $block Parsed block.
	 */
	public static function render_slot( string $content, array $block ): string {
		$content = self::render_share_links( self::render_text_marker( self::render_cart_link( $content, $block ), $block ) );
		$slot    = $block['attrs']['metadata'][ self::SLOT_KEY ] ?? null;
		if ( ! is_array( $slot ) ) {
			return $content;
		}
		$product = function_exists( 'wc_get_product' ) ? wc_get_product( get_the_ID() ) : null;
		if ( ! $product instanceof WC_Product ) {
			return $content;
		}
		$role = (string) ( $slot['role'] ?? '' );
		if ( 'field' === $role ) {
			$markup = $slot['values'][ (string) $product->get_id() ] ?? null;
			if ( ! is_string( $markup ) ) {
				return empty( $slot['optional'] ) ? self::render_live( $content, $slot['template'] ?? array(), $product ) : '';
			}
			$captured = self::single_block( $markup );
			if ( null === $captured ) {
				return '';
			}
			// The template product's own value is the slot as imported.
			$source = self::single_block( (string) ( $slot['values'][ (string) ( $slot['template']['product_id'] ?? '' ) ] ?? '' ) );
			return render_block( null === $source ? $captured : self::with_design_edits( $captured, $source, $block ) );
		}
		if ( 'description' === $role ) {
			$text = trim( wp_strip_all_tags( '' !== $product->get_short_description() ? $product->get_short_description() : $product->get_description() ) );
			return (string) preg_replace( '/^(\s*<[a-zA-Z][^>]*>).*(<\/[a-zA-Z0-9]+>\s*)$/s', '${1}' . str_replace( array( '\\', '$' ), array( '\\\\', '\\$' ), esc_html( $text ) ) . '${2}', $content );
		}
		if ( 'add_to_cart' === $role ) {
			$content = self::name_product( $content, is_array( $slot['template'] ?? null ) ? $slot['template'] : array(), $product );
		}
		if ( 'add_to_cart' === $role && $product->is_purchasable() && $product->is_in_stock() && $product->supports( 'ajax_add_to_cart' ) ) {
			$tags = new WP_HTML_Tag_Processor( $content );
			while ( $tags->next_tag() ) {
				if ( ! in_array( $tags->get_tag(), array( 'BUTTON', 'A' ), true ) ) {
					continue;
				}
				// Source data-* hooks drive the source script's own cart.
				foreach ( (array) $tags->get_attribute_names_with_prefix( 'data-' ) as $name ) {
					$tags->remove_attribute( $name );
				}
				$tags->add_class( 'add_to_cart_button' );
				$tags->add_class( 'ajax_add_to_cart' );
				$tags->set_attribute( 'data-product_id', (string) $product->get_id() );
				$tags->set_attribute( 'data-quantity', '1' );
				if ( 'A' === $tags->get_tag() ) {
					$tags->set_attribute( 'href', $product->add_to_cart_url() );
				}
				return $tags->get_updated_html();
			}
		}
		return $content;
	}

	/**
	 * Fill a share link's stand-ins with the current product. Without a product
	 * there is nothing to share, so the link keeps its content but does not link.
	 */
	private static function render_share_links( string $content ): string {
		if ( ! str_contains( $content, self::SHARE_URL ) ) {
			return $content;
		}
		$product = function_exists( 'wc_get_product' ) ? wc_get_product( get_the_ID() ) : null;
		$values  = array();
		if ( $product instanceof WC_Product ) {
			$values = array(
				self::SHARE_URL   => rawurlencode( $product->get_permalink() ),
				self::SHARE_TITLE => rawurlencode( html_entity_decode( wp_strip_all_tags( $product->get_name() ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ),
				self::SHARE_IMAGE => rawurlencode( (string) wp_get_attachment_image_url( (int) $product->get_image_id(), 'full' ) ),
			);
		}
		$tags = new WP_HTML_Tag_Processor( $content );
		while ( $tags->next_tag( array( 'tag_name' => 'a' ) ) ) {
			$href = $tags->get_attribute( 'href' );
			if ( ! is_string( $href ) || ! str_contains( $href, self::SHARE_URL ) ) {
				continue;
			}
			if ( ! $values ) {
				foreach ( array( 'href', 'target', 'rel' ) as $attribute ) {
					$tags->remove_attribute( $attribute );
				}
				continue;
			}
			if ( '' === $values[ self::SHARE_IMAGE ] ) {
				// A product without an image shares none, rather than an empty address.
				$href = (string) preg_replace( '/&[^&#]*' . self::SHARE_IMAGE . '[^&#]*|(?<=\?)[^&#]*' . self::SHARE_IMAGE . '[^&#]*&/', '', $href );
			}
			// The tag processor escapes the attribute, so the URL is only sanitized here.
			$tags->set_attribute( 'href', esc_url_raw( strtr( $href, $values ) ) );
		}
		return $tags->get_updated_html();
	}

	/**
	 * Name the current product where a card's control names the template product,
	 * in its text or its accessible name. Its icon and markup stay as captured.
	 *
	 * @param string              $content Rendered control.
	 * @param array<string,mixed> $source  Recorded template name and price.
	 * @param WC_Product          $product Current product.
	 */
	private static function name_product( string $content, array $source, WC_Product $product ): string {
		$name = (string) ( $source['name'] ?? '' );
		if ( '' === $name ) {
			return $content;
		}
		$tags = new WP_HTML_Tag_Processor( $content );
		while ( $tags->next_token() ) {
			if ( '#text' === $tags->get_token_type() ) {
				$text = self::replace_price_figure( $tags->get_modifiable_text(), (string) ( $source['price'] ?? '' ), $product->get_price() );
				$tags->set_modifiable_text( str_replace( $name, $product->get_name(), $text ) );
				continue;
			}
			foreach ( array( 'aria-label', 'title', 'alt' ) as $attribute ) {
				$value = $tags->get_attribute( $attribute );
				if ( is_string( $value ) && str_contains( $value, $name ) ) {
					$tags->set_attribute( $attribute, str_replace( $name, $product->get_name(), $value ) );
				}
			}
		}
		return $tags->get_updated_html();
	}

	/**
	 * Parse exactly one block.
	 *
	 * @param string $markup Serialized block.
	 * @return array<string,mixed>|null Parsed block.
	 */
	private static function single_block( string $markup ): ?array {
		$blocks = array_values( array_filter( parse_blocks( $markup ), static fn( array $item ): bool => is_string( $item['blockName'] ?? null ) ) );
		return 1 === count( $blocks ) ? $blocks[0] : null;
	}

	/**
	 * Repeat on one product's captured block what the owner changed in the
	 * template's design since import. The captured block keeps its content and
	 * its own classes and styles; without an edit it is returned as captured.
	 * A replaced picture shows for every product that showed the same picture
	 * (a card's icon); a product's own picture stays.
	 *
	 * @param array<string,mixed> $captured Product's captured block.
	 * @param array<string,mixed> $source   Template block as imported.
	 * @param array<string,mixed> $edited   Template block as saved now.
	 * @return array<string,mixed> Block to render.
	 */
	private static function with_design_edits( array $captured, array $source, array $edited ): array {
		if ( ( $edited['blockName'] ?? null ) !== $source['blockName'] || $captured['blockName'] !== $source['blockName'] ) {
			return $captured;
		}
		$design  = array_flip( self::DESIGN_ATTRIBUTES );
		$picture = self::picture( $source );
		if ( 'core/image' === $source['blockName'] && null !== $picture && self::picture( $captured ) === $picture ) {
			$design += array_flip( self::PICTURE_ATTRIBUTES );
		}
		$captured['attrs'] = self::with_changes( $captured['attrs'], array_intersect_key( $source['attrs'], $design ), array_intersect_key( $edited['attrs'] ?? array(), $design ) );
		// The first chunk holds the block's own elements, before any inner block.
		if ( is_string( $captured['innerContent'][0] ?? null ) && is_string( $source['innerContent'][0] ?? null ) && is_string( $edited['innerContent'][0] ?? null ) ) {
			$tags   = new WP_HTML_Tag_Processor( $captured['innerContent'][0] );
			$before = new WP_HTML_Tag_Processor( $source['innerContent'][0] );
			$after  = new WP_HTML_Tag_Processor( $edited['innerContent'][0] );
			while ( $tags->next_tag() && $before->next_tag() && $after->next_tag() && $tags->get_tag() === $before->get_tag() && $after->get_tag() === $before->get_tag() ) {
				$own_picture = 'IMG' === $tags->get_tag() && $tags->get_attribute( 'src' ) !== $before->get_attribute( 'src' );
				if ( 'IMG' === $tags->get_tag() && ! $own_picture ) {
					foreach ( array( 'src', 'alt', 'width', 'height' ) as $name ) {
						$value = $after->get_attribute( $name );
						if ( $value === $before->get_attribute( $name ) ) {
							continue;
						}
						if ( null === $value ) {
							$tags->remove_attribute( $name );
						} else {
							$tags->set_attribute( $name, $value );
						}
					}
				}
				foreach ( array( 'class', 'style' ) as $name ) {
					if ( $own_picture && 'class' === $name ) {
						// The class naming the replacement's attachment describes another picture.
						$after->set_attribute( 'class', (string) preg_replace( '/\bwp-image-\d+\b/', '', (string) $after->get_attribute( 'class' ) ) );
						$before->set_attribute( 'class', (string) preg_replace( '/\bwp-image-\d+\b/', '', (string) $before->get_attribute( 'class' ) ) );
					}
					$own     = self::attribute_parts( $name, $tags->get_attribute( $name ) );
					$changed = self::with_changes( $own, self::attribute_parts( $name, $before->get_attribute( $name ) ), self::attribute_parts( $name, $after->get_attribute( $name ) ) );
					if ( $changed === $own ) {
						continue;
					}
					if ( array() === $changed ) {
						$tags->remove_attribute( $name );
					} else {
						$tags->set_attribute( $name, implode( 'class' === $name ? ' ' : ';', $changed ) );
					}
				}
			}
			$captured['innerContent'][0] = $tags->get_updated_html();
			$captured['innerHTML']       = implode( '', array_filter( $captured['innerContent'], 'is_string' ) );
		}
		$count = count( $source['innerBlocks'] );
		if ( count( $captured['innerBlocks'] ) === $count && count( $edited['innerBlocks'] ?? array() ) === $count ) {
			foreach ( $source['innerBlocks'] as $index => $inner ) {
				$captured['innerBlocks'][ $index ] = self::with_design_edits( $captured['innerBlocks'][ $index ], $inner, $edited['innerBlocks'][ $index ] );
			}
		}
		return $captured;
	}

	/**
	 * The address of the picture a block's own markup shows.
	 *
	 * @param array<string,mixed> $block Parsed block.
	 */
	private static function picture( array $block ): ?string {
		$tags = new WP_HTML_Tag_Processor( (string) ( $block['innerContent'][0] ?? '' ) );
		$src  = $tags->next_tag( array( 'tag_name' => 'IMG' ) ) ? $tags->get_attribute( 'src' ) : null;
		return is_string( $src ) ? $src : null;
	}

	/**
	 * Apply to `$own` the keys that differ between `$before` and `$after`.
	 *
	 * @param array<array-key,mixed> $own    Values to change.
	 * @param array<array-key,mixed> $before Values as imported.
	 * @param array<array-key,mixed> $after  Values as saved now.
	 * @return array<array-key,mixed> Changed values.
	 */
	private static function with_changes( array $own, array $before, array $after ): array {
		foreach ( array_keys( $before + $after ) as $key ) {
			$old = $before[ $key ] ?? null;
			$new = $after[ $key ] ?? null;
			if ( $old === $new ) {
				continue;
			}
			if ( 'className' === $key ) {
				$new = implode( ' ', self::with_changes( self::attribute_parts( 'class', $own[ $key ] ?? null ), self::attribute_parts( 'class', $old ), self::attribute_parts( 'class', $new ) ) );
			} elseif ( is_array( $old ) || is_array( $new ) ) {
				$new = self::with_changes( is_array( $own[ $key ] ?? null ) ? $own[ $key ] : array(), is_array( $old ) ? $old : array(), is_array( $new ) ? $new : array() );
			}
			if ( in_array( $new, array( null, '', array() ), true ) ) {
				unset( $own[ $key ] );
			} else {
				$own[ $key ] = $new;
			}
		}
		return $own;
	}

	/**
	 * Split a class list by class, or an inline style by property.
	 *
	 * @param string $name  `class` or `style`.
	 * @param mixed  $value Attribute value.
	 * @return array<array-key,string> Class => class, or property => declaration.
	 */
	private static function attribute_parts( string $name, mixed $value ): array {
		if ( ! is_string( $value ) ) {
			return array();
		}
		if ( 'class' === $name ) {
			preg_match_all( '/\S+/', $value, $classes );
			return array_combine( $classes[0], $classes[0] );
		}
		// A semicolon inside quotes or parentheses belongs to the value.
		preg_match_all( '/([-\w]+)\s*:\s*((?:"[^"]*"|\'[^\']*\'|\([^()"\']*\)|[^;"\'])+)/', $value, $rows, PREG_SET_ORDER );
		$parts = array();
		foreach ( $rows as $row ) {
			$parts[ $row[1] ] = $row[1] . ':' . trim( $row[2] );
		}
		return $parts;
	}

	/** Print the source text's marker on the live block, where the imported stylesheet addresses it. */
	private static function render_text_marker( string $content, array $block ): string {
		$marker = $block['attrs']['metadata'][ self::TEXT_MARKER_KEY ] ?? null;
		if ( ! is_string( $marker ) || ! preg_match( '/^' . self::TEXT_MARKER_PATTERN . '$/D', $marker ) ) {
			return $content;
		}
		$tags = new WP_HTML_Tag_Processor( $content );
		if ( ! $tags->next_tag() ) {
			return $content;
		}
		$tags->set_attribute( 'data-blocks-engine-richtext-marker', $marker );
		return $tags->get_updated_html();
	}

	/**
	 * Capture source values, rather than relying on mutable catalog data later.
	 *
	 * @param int    $product_id Template product id.
	 * @param string $markup Source slot markup.
	 * @param string $role Slot role.
	 * @return array<string,mixed> Portable source values for the companion runtime.
	 */
	public static function template_values( int $product_id, string $markup, string $role ): array {
		$product = function_exists( 'wc_get_product' ) ? wc_get_product( $product_id ) : null;
		$source  = array(
			'product_id' => $product_id,
			'name'       => $product instanceof WC_Product ? $product->get_name() : '',
			'price'      => $product instanceof WC_Product ? $product->get_price() : '',
			'permalink'  => '',
			'images'     => array(),
		);
		$tags    = new WP_HTML_Tag_Processor( $markup );
		while ( $tags->next_tag() ) {
			if ( 'A' === $tags->get_tag() && '' === $source['permalink'] ) {
				$source['permalink'] = (string) $tags->get_attribute( 'href' );
			}
			if ( 'IMG' === $tags->get_tag() ) {
				$image = array();
				foreach ( array( 'src', 'srcset', 'sizes', 'alt', 'width', 'height' ) as $attribute ) {
					$image[ $attribute ] = (string) $tags->get_attribute( $attribute );
				}
				$source['images'][] = $image;
			}
		}
		if ( 'name' === $role ) {
			$source['name'] = trim( html_entity_decode( wp_strip_all_tags( $markup ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		}
		return $source;
	}

	/**
	 * Fill a slot from the live product without replacing bytes inside HTML syntax.
	 *
	 * @param string              $content Template slot markup.
	 * @param array<string,mixed> $source Recorded template values.
	 * @param WC_Product          $product Current product.
	 */
	public static function render_live( string $content, array $source, WC_Product $product ): string {
		if ( empty( $source ) ) {
			// Legacy markers have no source identity to map safely.
			return $content;
		}
		$rendered = self::template_values( (int) ( $source['product_id'] ?? 0 ), $content, 'field' );
		foreach ( array( 'permalink', 'images', 'price' ) as $key ) {
			if ( empty( $source[ $key ] ) ) {
				$source[ $key ] = $rendered[ $key ];
			}
		}
		$ids   = array_values( array_filter( array_merge( array( $product->get_image_id() ), $product->get_gallery_image_ids() ) ) );
		$index = 0;
		$tags  = new WP_HTML_Tag_Processor( $content );
		while ( $tags->next_token() ) {
			if ( '#text' === $tags->get_token_type() && ! in_array( $tags->get_tag(), array( 'SCRIPT', 'STYLE' ), true ) && ! empty( $source['name'] ) ) {
				$text = $tags->get_modifiable_text();
				$text = self::replace_price_figure( $text, (string) ( $source['price'] ?? '' ), $product->get_price() );
				$tags->set_modifiable_text( str_replace( $source['name'], $product->get_name(), $text ) );
				continue;
			}
			foreach ( array( 'href', 'title', 'aria-label' ) as $attribute ) {
				$value = $tags->get_attribute( $attribute );
				if ( ! is_string( $value ) ) {
					continue;
				}
				$replacements = array();
				if ( ! empty( $source['permalink'] ) ) {
					$replacements[ $source['permalink'] ] = $product->get_permalink();
				}
				if ( ! empty( $source['name'] ) ) {
					$replacements[ $source['name'] ] = $product->get_name();
				}
				$tags->set_attribute( $attribute, strtr( $value, $replacements ) );
			}
			if ( 'IMG' !== $tags->get_tag() ) {
				continue;
			}
			$image_index = $index;
			foreach ( $source['images'] ?? array() as $source_index => $source_image ) {
				if ( $tags->get_attribute( 'src' ) === $source_image['src'] ) {
					$image_index = $source_index;
					break;
				}
			}
			$image_id = $ids[ $image_index ] ?? 0;
			$original = $source['images'][ $image_index ] ?? array();
			++$index;
			// Ask for the source dimensions when available; Core selects the matching size.
			$size   = ! empty( $original['width'] ) && ! empty( $original['height'] ) ? array( (int) $original['width'], (int) $original['height'] ) : 'full';
			$image  = $image_id ? wp_get_attachment_image_src( $image_id, $size ) : false;
			$srcset = $image ? wp_get_attachment_image_srcset( $image_id, $size ) : false;
			$sizes  = $srcset ? wp_get_attachment_image_sizes( $image_id, $size ) : false;
			$tags->set_attribute( 'src', $image ? $image[0] : wc_placeholder_img_src() );
			$tags->set_attribute( 'alt', $image ? (string) get_post_meta( $image_id, '_wp_attachment_image_alt', true ) : $product->get_name() );
			foreach ( array(
				'srcset' => $srcset,
				'sizes'  => $sizes,
			) as $attribute => $value ) {
				if ( $value ) {
					$tags->set_attribute( $attribute, $value );
				} else {
					$tags->remove_attribute( $attribute );
				}
			}
		}
		return $tags->get_updated_html();
	}

	/**
	 * Replace only a complete price figure, preserving source currency placement.
	 * Derived amounts such as instalments are not recomputed.
	 *
	 * @param string $text Source text token.
	 * @param string $source Template product price.
	 * @param string $price Current product price.
	 */
	private static function replace_price_figure( string $text, string $source, string $price ): string {
		if ( ! is_numeric( $source ) ) {
			return $text;
		}
		return (string) preg_replace_callback(
			'/[0-9]+(?:[.,\x{00a0}\x{202f}\x{0020}\x{0027}][0-9]+)*/u',
			static function ( array $figure ) use ( $source, $price ): string {
				foreach ( array( '.', ',' ) as $decimal ) {
					foreach ( array( '', '.', ',', ' ', "\u{00a0}", "\u{202f}", "'" ) as $thousands ) {
						if ( $decimal === $thousands ) {
							continue;
						}
						for ( $places = 0; $places <= 4; ++$places ) {
							if ( number_format( (float) $source, $places, $decimal, $thousands ) === $figure[0] ) {
								if ( ! is_numeric( $price ) ) {
									return '';
								}
								// A whole template price does not round another product's cents away.
								if ( 0 === $places && floor( (float) $price ) !== (float) $price ) {
									$places  = 2;
									$decimal = function_exists( 'wc_get_price_decimal_separator' ) ? (string) wc_get_price_decimal_separator() : $decimal;
								}
								return number_format( (float) $price, $places, $decimal, $thousands );
							}
						}
					}
				}
				return $figure[0];
			},
			$text
		);
	}

	/** Serve the editor what the page prints in a template slot for one product. */
	public static function register_slot_route(): void {
		register_rest_route(
			'static-site-importer/v1',
			'/item-slots',
			array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'preview_slots' ),
				'permission_callback' => static fn(): bool => current_user_can( 'edit_posts' ),
				'args'                => array(
					'items' => array(
						'type'     => 'array',
						'required' => true,
						'items'    => array(
							'type'       => 'object',
							'properties' => array(
								'block'   => array(
									'type'     => 'string',
									'required' => true,
								),
								'product' => array(
									'type'     => 'integer',
									'required' => true,
								),
							),
						),
					),
				),
			)
		);
	}

	/**
	 * Render each requested slot as the loop does for its product.
	 *
	 * @param WP_REST_Request $request Request with `items`, each a serialized block and a product id.
	 * @return array<int,string|null> Markup per item, null for a product the user cannot read.
	 */
	public static function preview_slots( WP_REST_Request $request ): array {
		$printed = array();
		foreach ( $request['items'] as $item ) {
			$product = get_post( (int) $item['product'] );
			if ( ! $product instanceof WP_Post || 'product' !== $product->post_type || ! current_user_can( 'read_post', $product->ID ) ) {
				$printed[] = null;
				continue;
			}
			$GLOBALS['post'] = $product; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Reset below; the slot fills from the loop's current product.
			setup_postdata( $product );
			$printed[] = do_blocks( $item['block'] );
		}
		wp_reset_postdata();
		return $printed;
	}

	/** Load the script that shows imported product loops in the editor as the page prints them. */
	public static function enqueue_editor_script(): void {
		$handle = 'static-site-importer-product-grid-editor';
		wp_register_script( $handle, false, array( 'wp-api-fetch', 'wp-block-editor', 'wp-blocks', 'wp-data', 'wp-element', 'wp-hooks' ), '1', array( 'in_footer' => true ) );
		wp_enqueue_script( $handle );
		wp_add_inline_script( $handle, self::editor_script() );
	}

	/**
	 * The editor repeats a product loop's saved blocks for every product, so a
	 * slot would show the template product's value on each card. Ask the server
	 * for the other products' values. A selected slot shows its own blocks, so
	 * the template stays editable from any card.
	 *
	 * WooCommerce prints a product picture's size on the page and leaves it out
	 * in the editor, where the source's framing rules (`attr(width)`) then do
	 * not apply. Nor does the editor know the source's own files of a card's
	 * photo: its picture takes the size and files the page prints for it.
	 *
	 * The page prints no pagination for a list that fits on one page, where the
	 * editor draws an example of seven. A page of fewer products than it can hold
	 * is the only one. The block shows once it is selected, in the list view.
	 */
	public static function editor_script(): string {
		$slot_key   = (string) wp_json_encode( self::SLOT_KEY );
		$card_class = (string) wp_json_encode( self::CARD_CLASS );
		return <<<JS
( function ( wp ) {
	var el = wp.element.createElement, name = 'static-site-importer/product-grid', known = {}, waiting = [];
	function send() {
		var batch = waiting;
		waiting = [];
		wp.apiFetch( { path: '/static-site-importer/v1/item-slots', method: 'POST', data: { items: batch.map( function ( one ) {
			return { block: one.block, product: one.product };
		} ) } } ).then( function ( printed ) {
			batch.forEach( function ( one, i ) { one.resolve( printed[ i ] ); } );
		}, function () {
			batch.forEach( function ( one ) { delete known[ one.key ]; one.resolve( null ); } );
		} );
	}
	function printedSlot( block, product ) {
		var key = product + ' ' + block;
		return known[ key ] = known[ key ] || new Promise( function ( resolve ) {
			if ( ! waiting.length ) {
				setTimeout( send, 50 );
			}
			waiting.push( { key: key, block: block, product: product, resolve: resolve } );
		} );
	}
	function Printed( props ) {
		var holder = document.createElement( 'template' );
		holder.innerHTML = props.html;
		var root = holder.content.firstElementChild;
		var ref = wp.element.useCallback( function ( node ) {
			if ( node && root ) {
				Array.from( root.attributes ).forEach( function ( one ) {
					if ( 'style' === one.name || ! node.hasAttribute( one.name ) ) {
						node.setAttribute( one.name, one.value );
					}
				} );
			}
		}, [ props.html ] );
		var block = wp.blockEditor.useBlockProps( { ref: ref, className: root ? root.className : '', onClickCapture: function ( event ) {
			if ( event.target.closest( 'a' ) ) {
				event.preventDefault();
			}
		} } );
		return root ? el( root.localName, Object.assign( block, { dangerouslySetInnerHTML: { __html: root.innerHTML } } ) ) : null;
	}
	function OtherProduct( props ) {
		var id = props.edit.clientId, product = props.edit.context.postId;
		var state = wp.data.useSelect( function ( select ) {
			var store = select( 'core/block-editor' );
			return { block: store.getBlock( id ), selected: props.edit.isSelected || store.hasSelectedInnerBlock( id, true ) };
		}, [ id, props.edit.isSelected ] );
		var saved = state.block ? wp.blocks.serialize( state.block ) : '';
		var answer = wp.element.useState( null );
		wp.element.useEffect( function () {
			var current = true;
			if ( saved ) {
				printedSlot( saved, product ).then( function ( html ) {
					if ( current ) {
						answer[ 1 ]( html );
					}
				} );
			}
			return function () { current = false; };
		}, [ saved, product ] );
		return state.selected || 'string' !== typeof answer[ 0 ] ? el( props.BlockEdit, props.edit ) : el( Printed, { html: answer[ 0 ] } );
	}
	function Pagination( props ) {
		var id = props.edit.clientId, frame = document.querySelector( 'iframe[name="editor-canvas"]' );
		var list = wp.data.useSelect( function ( select ) {
			return select( 'core/block-editor' ).getBlockParentsByBlockName( id, 'woocommerce/product-collection', true )[ 0 ];
		}, [ id ] );
		// The card being edited stands beside its own hidden preview.
		var rule = '[data-block="' + list + '"]:not(:has(li.wc-block-product:nth-child(' + Number( props.edit.context.query.perPage ) + ' of :not([style*="display: none"])))) [data-block="' + id + '"]:not(.is-selected,.has-child-selected){display:none}';
		return el( wp.element.Fragment, null, el( props.BlockEdit, props.edit ), list ? wp.element.createPortal( el( 'style', null, rule ), ( frame && frame.contentDocument || document ).head ) : null );
	}
	var pictures = {}, printedOn = [ 'width', 'height', 'loading', 'sizes', 'srcset' ];
	// Page and editor can name two sizes of one photo.
	function photo( url ) {
		return url.replace( /(-\d+x\d+)+(?=\.\w+$)/, '' );
	}
	// WooCommerce has loaded the whole photo by now, and a browser prefers a
	// larger file it already holds: offer none larger than the page would use.
	function filesUpTo( width, srcset ) {
		var density = window.devicePixelRatio || 1, files = srcset.split( ', ' ).map( function ( one ) {
			return { text: one, width: parseInt( one.slice( one.lastIndexOf( ' ' ) + 1 ), 10 ) };
		} ).sort( function ( a, b ) { return a.width - b.width; } );
		var at = files.findIndex( function ( one ) { return one.width >= width * density; } );
		if ( ! width || at < 0 ) {
			return srcset;
		}
		if ( density > 1 && at > 0 && width * density < Math.sqrt( files[ at - 1 ].width * files[ at ].width ) ) {
			at--;
		}
		return files.slice( 0, at + 1 ).map( function ( one ) { return one.text; } ).join( ', ' );
	}
	var watched = new WeakSet();
	function asPrinted( image, id ) {
		var printed = pictures[ id + ' ' + photo( image.src ) ];
		if ( ! printed ) {
			return false;
		}
		if ( ! watched.has( image ) ) {
			watched.add( image );
			new ResizeObserver( function () { asPrinted( image, id ); } ).observe( image );
		}
		printedOn.forEach( function ( one ) {
			var value = 'srcset' === one && printed[ one ] ? filesUpTo( image.clientWidth, printed[ one ] ) : printed[ one ];
			if ( null !== value && value !== image.getAttribute( one ) ) {
				image.setAttribute( one, value );
			}
		} );
		return true;
	}
	function CardPhoto( props ) {
		var id = props.edit.clientId, product = props.edit.context.postId;
		var saved = wp.data.useSelect( function ( select ) {
			var block = select( 'core/block-editor' ).getBlock( id );
			return block ? wp.blocks.serialize( block ) : '';
		}, [ id ] );
		wp.element.useEffect( function () {
			var current = true;
			if ( saved ) {
				printedSlot( saved, product ).then( function ( html ) {
					var holder = document.createElement( 'template' ), frame = document.querySelector( 'iframe[name="editor-canvas"]' );
					holder.innerHTML = html || '';
					var image = holder.content.querySelector( 'img' );
					if ( ! current || ! image ) {
						return;
					}
					pictures[ id + ' ' + photo( image.src ) ] = Object.fromEntries( printedOn.map( function ( one ) { return [ one, image.getAttribute( one ) ]; } ) );
					( frame && frame.contentDocument || document ).querySelectorAll( '[data-block="' + id + '"] img' ).forEach( function ( shown ) { asPrinted( shown, id ); } );
				} );
			}
			return function () { current = false; };
		}, [ saved, product ] );
		return el( props.BlockEdit, props.edit );
	}
	wp.hooks.addFilter( 'blocks.registerBlockType', name, function ( settings, type ) {
		var uses = settings.usesContext || [];
		return 0 !== type.indexOf( 'core/' ) || uses.includes( 'postId' ) ? settings : Object.assign( {}, settings, { usesContext: uses.concat( 'postId' ) } );
	} );
	var sized = new WeakSet();
	function printSize( event, id ) {
		var image = event.target;
		if ( 'img' === image.localName && asPrinted( image, id ) ) {
			return;
		}
		if ( 'img' === image.localName && image.naturalWidth && ( sized.has( image ) || ! image.hasAttribute( 'width' ) ) ) {
			sized.add( image );
			image.setAttribute( 'width', image.naturalWidth );
			image.setAttribute( 'height', image.naturalHeight );
		}
	}
	wp.hooks.addFilter( 'editor.BlockListBlock', name, function ( BlockListBlock ) {
		return function ( props ) {
			var card = 'woocommerce/product-image' === props.name && ( props.attributes.className || '' ).split( ' ' ).includes( {$card_class} );
			return el( BlockListBlock, card ? Object.assign( {}, props, { wrapperProps: Object.assign( {}, props.wrapperProps, { onLoadCapture: function ( event ) { printSize( event, props.clientId ); } } ) } ) : props );
		};
	} );
	wp.hooks.addFilter( 'editor.BlockEdit', name, function ( BlockEdit ) {
		return function ( props ) {
			var slot = ( props.attributes.metadata || {} )[ {$slot_key} ], product = ( props.context || {} ).postId;
			if ( 'core/query-pagination' === props.name && ( props.context.query || {} ).perPage && ! props.context.query.inherit ) {
				return el( Pagination, { BlockEdit: BlockEdit, edit: props } );
			}
			if ( 'woocommerce/product-image' === props.name && product && ( ( props.attributes.metadata || {} ).staticSiteImporterFieldPresentation || {} ).photoShape ) {
				return el( CardPhoto, { BlockEdit: BlockEdit, edit: props } );
			}
			return slot && product && slot.template && slot.template.product_id !== product ? el( OtherProduct, { BlockEdit: BlockEdit, edit: props } ) : el( BlockEdit, props );
		};
	} );
} )( window.wp );
JS;
	}

	/** Attach a plan item class when Woo constructs its native product box. */
	public static function item_classes( array $classes, array $requested ): array {
		$block = class_exists( 'WP_Block_Supports' ) ? WP_Block_Supports::$block_to_render : null;
		$item  = $block['attrs']['metadata']['staticSiteImporterCollectionItemClass'] ?? null;
		if ( 'woocommerce/product-template' === ( $block['blockName'] ?? '' ) && in_array( 'wc-block-product', $requested, true ) && is_string( $item ) && preg_match( '/^[-_a-zA-Z][-_a-zA-Z0-9]*$/D', $item ) ) {
			$classes[] = $item;
		}
		return $classes;
	}

	/**
	 * Keep hover zoom off in an imported shop. It covers the photo, so a click no
	 * longer opens the larger view, and adds its own button on top. A captured
	 * photo has neither.
	 */
	public static function photo_zoom( mixed $enabled ): mixed {
		return $enabled && ( null !== self::recorded_store_document() || array() !== self::product_ids_with( '_static_site_importer_source_route', 1 ) ) ? false : $enabled;
	}

	/**
	 * A shop draws a stand-in, an inline SVG, for a product without a photo. The
	 * import keeps it as the product's picture, but there is no larger photo to
	 * open: it takes no press until the owner adds one.
	 */
	public static function rest_drawn_picture( mixed $content ): mixed {
		$product = function_exists( 'wc_get_product' ) ? wc_get_product( get_the_ID() ) : null;
		if ( ! is_string( $content ) || ! is_object( $product ) ) {
			return $content;
		}
		$pictures = array_filter( array_merge( array( (int) $product->get_image_id() ), array_map( 'intval', $product->get_gallery_image_ids() ) ) );
		foreach ( $pictures as $id ) {
			if ( ! preg_match( '~(?:^|/)materialized-svg/~', (string) get_post_meta( $id, '_static_site_importer_source_image', true ) ) ) {
				return $content;
			}
		}
		$tags = new WP_HTML_Tag_Processor( $content );
		if ( ! $pictures || ! $tags->next_tag() ) {
			return $content;
		}
		$tags->set_attribute( 'inert', true );
		return $tags->get_updated_html();
	}

	/**
	 * Boxless editor-only scaffolding; the plan styles the native wrappers. A
	 * list layout that is itself a block is the source's own container, whose
	 * grid lays the cards out. WooCommerce renders the selected card twice and
	 * hides the copy inline; the copy stays hidden.
	 */
	public static function editor_layout_css(): string {
		return '.block-editor-block-list__layout:not(.block-editor-block-list__block):has(>.blocks-engine-collection-items-transport),'
			. '.blocks-engine-collection-items-transport>li.wc-block-product:not([style*="display: none"]){display:contents!important;}';
	}

	/** Apply the editor-only rules inside the canvas. */
	public static function enqueue_editor_layout(): void {
		if ( is_admin() ) {
			$handle = 'static-site-importer-product-grid-editor';
			wp_register_style( $handle, false, array(), '1' );
			wp_enqueue_style( $handle );
			wp_add_inline_style( $handle, self::editor_layout_css() );
		}
	}

	/** Decorate the provider's live price, leaving numeric and sale data unchanged. */
	public static function price_affixes( mixed $html, mixed $product ): mixed {
		if ( ! is_string( $html ) || ! is_object( $product ) || ! method_exists( $product, 'get_meta' ) || ! method_exists( $product, 'get_price' ) ) {
			return $html;
		}
		$affixes = $product->get_meta( self::PRICE_PRESENTATION_META );
		if ( '' === (string) $product->get_price() || ! is_array( $affixes ) || ! is_string( $affixes['prefix'] ?? null ) || ! is_string( $affixes['suffix'] ?? null ) ) {
			return $html;
		}
		if ( 0 === ( $affixes['decimals'] ?? null ) ) {
			$html = self::trim_zero_decimals( $html );
		}
		return esc_html( $affixes['prefix'] ) . $html . esc_html( $affixes['suffix'] );
	}

	/** Drop the store's zero decimals from whole amounts ("$150.00"), as the source shows them; "$12.50" keeps its own. */
	private static function trim_zero_decimals( string $html ): string {
		$decimals  = function_exists( 'wc_get_price_decimals' ) ? (int) wc_get_price_decimals() : 2;
		$separator = function_exists( 'wc_get_price_decimal_separator' ) ? (string) wc_get_price_decimal_separator() : '.';
		if ( $decimals < 1 || '' === $separator ) {
			return $html;
		}
		return (string) preg_replace( '/(?<=\d)' . preg_quote( $separator, '/' ) . '0{' . $decimals . '}(?!\d)(?![^<>]*>)/', '', $html );
	}

	/** Layer provider styles and size image links in imported cards. */
	public static function enqueue_layout(): void {
		if ( ! class_exists( 'WooCommerce' ) || is_admin() ) {
			return;
		}
		self::layer_store_styles();
		$handle = 'static-site-importer-product-grid';
		if ( ! wp_style_is( $handle, 'registered' ) ) {
			$after = array_values( array_filter( array( 'wc-blocks-style', 'woocommerce-general' ), static fn( string $style ): bool => wp_style_is( $style, 'enqueued' ) ) );
			wp_register_style( $handle, false, $after, '1' );
		}
		wp_enqueue_style( $handle );
		wp_add_inline_style( $handle, self::layout_css() );
		if ( function_exists( 'is_product' ) && is_product() ) {
			wp_register_script( $handle, false, array(), '1', array( 'in_footer' => true ) );
			wp_add_inline_script( $handle, self::gallery_height_script() );
			wp_add_inline_script( $handle, self::quantity_limit_script() );
			wp_enqueue_script( $handle );
		}
	}

	/**
	 * Keep one live cart or checkout on a page that saves one per captured
	 * device document. WooCommerce declares both blocks single-use and mounts
	 * only the first on the page, so where the stylesheet hides that document
	 * the visitor sees the other copy's loading skeleton for good.
	 *
	 * @param mixed $content Rendered block.
	 * @param mixed $block   Parsed block.
	 */
	public static function render_device_view( mixed $content, mixed $block ): mixed {
		static $rendered = array();
		$name            = is_array( $block ) ? (string) ( $block['blockName'] ?? '' ) : '';
		if ( ! is_string( $content ) || ! in_array( $name, array( 'woocommerce/cart', 'woocommerce/checkout' ), true ) ) {
			return $content;
		}
		$rendered[ $name ] = ( $rendered[ $name ] ?? 0 ) + 1;
		if ( 2 === $rendered[ $name ] ) {
			// Runs before the provider script picks the element it mounts.
			$view = substr( $name, strlen( 'woocommerce/' ) );
			wp_add_inline_script( 'wc-' . $view . '-block-frontend', self::device_view_script( '.wp-block-woocommerce-' . $view ), 'before' );
		}
		return $content;
	}

	/** Leave one live view, and move it to whichever document is displayed. */
	public static function device_view_script( string $selector ): string {
		return '(' . <<<'JS'
function (selector) {
	const views = Array.from(document.querySelectorAll(selector));
	if (views.length < 2) return;
	const displayed = element => element.getClientRects().length > 0;
	const live = views.find(displayed) || views[0];
	const slots = views.map(view => {
		const slot = document.createElement('div');
		slot.setAttribute('data-ssi-device-view', '');
		view.replaceWith(slot);
		return slot;
	});
	slots[views.indexOf(live)].append(live);

	// The provider keeps its state on this element, so a move loses nothing.
	function place() {
		if (displayed(live.parentElement)) return;
		const slot = slots.find(displayed);
		if (slot) slot.append(live);
	}
	window.addEventListener('resize', place);
}
JS
			. ')(' . wp_json_encode( $selector ) . ');';
	}

	/** Disable "fewer" at the minimum where the source does; WooCommerce leaves it enabled. */
	public static function quantity_limit_script(): string {
		return <<<'JS'
(function () {
	document.querySelectorAll('form.cart .quantity').forEach(stepper => {
		const amount = stepper.querySelector('input.qty');
		const fewer = stepper.querySelector('.wc-block-components-quantity-selector__button--minus');
		if (!amount || !fewer || getComputedStyle(stepper).getPropertyValue('--ssi-stop-at-limit').trim() !== '1') return;

		const update = () => { fewer.disabled = amount.min !== '' && Number(amount.value) <= Number(amount.min); };
		update();
		amount.addEventListener('input', update);
		amount.addEventListener('change', update);
		// WooCommerce changes the value after the press, and the limits with the variation.
		stepper.addEventListener('click', () => setTimeout(update));
		new MutationObserver(update).observe(amount, { attributes: true, attributeFilter: ['min', 'value'] });
	});
})();
JS;
	}

	/** Only pass frame height to an in-flow photo authored to fill it. */
	public static function gallery_height_script(): string {
		return <<<'JS'
(function () {
	const photos = document.querySelectorAll('.wp-block-woocommerce-product-image-gallery[class*="ssi-product-"] > .woocommerce-product-gallery > .woocommerce-product-gallery__wrapper > .woocommerce-product-gallery__image:only-child > a > img.wp-post-image');
	if (!photos.length) return;

	function fillsFrame(photo) {
		const position = getComputedStyle(photo).position;
		if (position === 'absolute' || position === 'fixed') return false;
		if (photo.computedStyleMap) return String(photo.computedStyleMap().get('height')) === '100%';

		// Without Typed OM, a hidden element exposes the computed percentage instead of used pixels.
		const style = photo.getAttribute('style');
		try {
			photo.style.setProperty('display', 'none', 'important');
			return getComputedStyle(photo).height === '100%';
		} finally {
			if (style === null) photo.removeAttribute('style');
			else photo.setAttribute('style', style);
		}
	}

	function update() {
		photos.forEach(photo => photo.classList.toggle('ssi-frame-height', fillsFrame(photo)));
	}
	update();
	window.addEventListener('load', update, { once: true });
	window.addEventListener('resize', update);
})();
JS;
	}

	/**
	 * WooCommerce's general stylesheets style bare elements on every store page
	 * (`.woocommerce img`, `.woocommerce-page select`, `.woocommerce-page label`),
	 * and their class-qualified selectors outrank the source design's own
	 * element rules. On a page rendered from the source design, deliver each of
	 * them inside a cascade layer instead: the unlayered source rules then win
	 * wherever they set a property, and every WooCommerce rule still applies
	 * where the source says nothing (store notice, select2, cart tables).
	 * A source that layers its own rules must still win, and later layers beat
	 * earlier ones, so the layers here are declared before any stylesheet.
	 * Surfaces WooCommerce renders itself keep the plain stylesheets.
	 */
	public static function layer_store_styles(): void {
		if ( self::is_store_rendered_surface() ) {
			return;
		}
		$handles = array( 'woocommerce-layout', 'woocommerce-smallscreen', 'woocommerce-general', 'woocommerce-blocktheme' );
		$styles  = wp_styles();
		$order   = 'static-site-importer-woocommerce-order';
		wp_register_style( $order, false, array(), '1' );
		wp_enqueue_style( $order );
		wp_add_inline_style( $order, self::LAYER_ORDER );
		$styles->queue = array_values( array_unique( array_merge( array( $order ), $styles->queue ) ) );
		foreach ( $handles as $handle ) {
			$style = $styles->registered[ $handle ] ?? null;
			if ( ! wp_style_is( $handle, 'enqueued' ) || ! is_object( $style ) || ! is_string( $style->src ) || '' === $style->src ) {
				continue;
			}
			$src = $style->src;
			if ( is_rtl() && 'replace' === $styles->get_data( $handle, 'rtl' ) ) {
				$src = str_replace( '.css', '-rtl.css', $src );
			}
			if ( ! preg_match( '#^(https?:)?//#', $src ) ) {
				$src = $styles->base_url . $src;
			}
			if ( $style->ver ) {
				$src = add_query_arg( 'ver', $style->ver, $src );
			}
			$src   = (string) apply_filters( 'style_loader_src', $src, $handle );
			$media = is_string( $style->args ?? null ) && '' !== $style->args && 'all' !== $style->args ? ' ' . $style->args : '';
			// A layered sibling stays layered instead of pulling the plain stylesheet back in.
			$deps  = array_map( static fn( string $dep ): string => in_array( $dep, $handles, true ) ? 'static-site-importer-' . $dep : $dep, (array) $style->deps );
			$layer = 'static-site-importer-' . $handle;
			wp_dequeue_style( $handle );
			wp_register_style( $layer, false, $deps, $style->ver );
			wp_enqueue_style( $layer );
			wp_add_inline_style( $layer, '@import url("' . esc_url_raw( $src ) . '") layer(woocommerce)' . $media . ';' );
			foreach ( (array) $styles->get_data( $handle, 'after' ) as $after ) {
				if ( is_string( $after ) && '' !== $after ) {
					wp_add_inline_style( $layer, $after );
				}
			}
		}
	}

	/**
	 * Whether WooCommerce, not the imported design, renders this request: My
	 * Account, an endpoint such as order-received, or a template WooCommerce
	 * supplies because the imported theme has none.
	 */
	private static function is_store_rendered_surface(): bool {
		if ( ( function_exists( 'is_account_page' ) && is_account_page() ) || ( function_exists( 'is_wc_endpoint_url' ) && is_wc_endpoint_url() ) ) {
			return true;
		}
		$template = isset( $GLOBALS['_wp_current_template_id'] ) ? (string) $GLOBALS['_wp_current_template_id'] : '';
		return str_starts_with( $template, 'woocommerce/woocommerce//' );
	}

	/**
	 * Render an imported cart or checkout page with the theme's page template.
	 *
	 * WooCommerce puts its own template first for both pages, and that adds a
	 * page title above a page that already carries the source's. A template the
	 * theme or the site owner supplies for the page still applies.
	 *
	 * @param mixed $templates Template hierarchy, most specific first.
	 * @return mixed
	 */
	public static function imported_store_page_templates( mixed $templates ): mixed {
		if ( ! function_exists( 'wc_get_page_id' ) ) {
			return $templates;
		}
		$id = get_queried_object_id();
		if ( ! is_array( $templates ) || $id <= 0 || '' === (string) get_post_meta( $id, '_static_site_importer_source_route', true ) ) {
			return $templates;
		}
		foreach ( array( 'cart', 'checkout' ) as $page ) {
			if ( (int) wc_get_page_id( $page ) !== $id ) {
				continue;
			}
			// WooCommerce answers for the theme's id too, with its own template.
			$supplied  = static function ( string $slug ): bool {
				foreach ( array( get_stylesheet(), 'woocommerce/woocommerce' ) as $owner ) {
					$template = get_block_template( $owner . '//' . $slug );
					if ( null !== $template && 'plugin' !== $template->source ) {
						return true;
					}
				}
				return false;
			};
			$templates = array_values( array_filter( $templates, static fn( $template ): bool => ! in_array( preg_replace( '/\.php$/', '', (string) $template ), array( $page, 'page-' . $page ), true ) || $supplied( (string) preg_replace( '/\.php$/', '', (string) $template ) ) ) );
		}
		return $templates;
	}

	/**
	 * Size native product links relative to the imported image box, and let
	 * WooCommerce's controls use the page's font width as the source's do:
	 * a browser resets it on form controls, which can select another font face.
	 */
	public static function layout_css(): string {
		// WordPress prints the description as paragraphs inside a wrapper that
		// carries the captured text's classes. The wrapper keeps that text's
		// outer space (the browser's own unless the source sets one), and the
		// line breaks between the paragraphs are markup, not text to draw.
		$description = str_repeat( '.' . self::DESCRIPTION_CLASS, 3 );
		return '@layer ssi-live-description{.' . self::DESCRIPTION_CLASS . '{margin-block:1em;}}'
			. $description . '{white-space-collapse:collapse;}'
			. $description . '>:first-child{margin-block-start:0;}' . $description . '>:last-child{margin-block-end:0;}'
			. ':where(button,input,select,textarea){font-stretch:inherit;}.ssi-purchase-quantity{display:contents;}.ssi-purchase-quantity-label{display:block;}.ssi-pinned-resting{visibility:hidden;}'
			. '.' . self::CARD_CLASS . '.' . self::CARD_CLASS . '.wc-block-components-product-image > a{display:block;width:100%;height:100%;}';
	}
}
