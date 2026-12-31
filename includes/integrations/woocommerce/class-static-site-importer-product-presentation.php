<?php
/**
 * Captured product presentation at the WooCommerce ownership boundary.
 *
 * @package StaticSiteImporter
 */
defined( 'ABSPATH' ) || exit;

final class Static_Site_Importer_Product_Presentation {
	private const SELECTORS = array(
		'variation'        => 'select',
		'quantity'         => 'input.qty',
		'quantity-frame'   => 'form.cart .quantity',
		'quantity-button'  => 'form.cart .quantity .wc-block-components-quantity-selector__button',
		'quantity-minus'   => 'form.cart .quantity .wc-block-components-quantity-selector__button--minus',
		'quantity-plus'    => 'form.cart .quantity .wc-block-components-quantity-selector__button--plus',
		'quantity-limit'   => 'form.cart .quantity .wc-block-components-quantity-selector__button--minus:disabled',
		'quantity-stop'    => 'form.cart .quantity',
		'quantity-icons'   => 'form.cart .quantity .wc-block-components-quantity-selector__button',
		'minus-icon'       => 'form.cart .quantity .wc-block-components-quantity-selector__button--minus::before',
		'plus-icon'        => 'form.cart .quantity .wc-block-components-quantity-selector__button--plus::before',
		'quantity-caption' => 'form.cart .ssi-purchase-quantity-label',
		'submit'           => '.single_add_to_cart_button',
		'submit-host'      => '.single_add_to_cart_button',
		'submit-layer'     => '.single_add_to_cart_button::before',
		'submit-row'       => '.single_add_to_cart_button',
		'submit-before'    => '.single_add_to_cart_button::before',
		'submit-after'     => '.single_add_to_cart_button::after',
		// Outranks the in-flow button's own rules, which the copy also matches.
		'pinned'           => 'form.cart .single_add_to_cart_button.ssi-pinned-button',
		'gallery'          => '.woocommerce-product-gallery',
		'viewport'         => '.flex-viewport',
		'image'            => '.woocommerce-product-gallery__image img',
		'thumbs'           => '.flex-control-thumbs',
		'thumb'            => '.flex-control-thumbs li',
		'thumbimg'         => '.flex-control-thumbs img',
	);

	private const LAYOUT_SELECTORS = array(
		'gallery-block'    => '',
		'product-row'      => '',
		'product-summary'  => '',
		'form'             => 'form.cart',
		'variation-table'  => 'table.variations',
		'variation-body'   => 'table.variations tbody',
		'variation-row'    => 'table.variations tr',
		'variation-label'  => 'table.variations th',
		'variation-value'  => 'table.variations td',
		'variation-select' => 'table.variations select',
		'variation-wrap'   => '.single_variation_wrap',
		'purchase-row'     => '.woocommerce-variation-add-to-cart',
		'simple-row'       => 'form.cart:not(.variations_form)',
		'quantity-row'     => 'form.cart .ssi-purchase-quantity',
		'quantity-caption' => 'form.cart .ssi-purchase-quantity-label',
		'quantity-box'     => 'form.cart .quantity',
		'purchase-button'  => 'form.cart .single_add_to_cart_button',
	);

	/** Fill the source frame even when flex or grid alignment disables stretching. */
	public static function gallery_width_reset(): array {
		$overlay = self::artifact( array(
			'layout:gallery-block' => self::layout_declarations( array(
				'width'     => '100%',
				'max-width' => 'none',
			) ),
		) );

		// Pass the frame height through Woo's wrappers for percentage-sized
		// photos. Leave the image's own sizing and cropping to the theme.
		$path  = ' > .woocommerce-product-gallery > .woocommerce-product-gallery__wrapper > .woocommerce-product-gallery__image:only-child > a';
		$scope = '.' . $overlay['className'] . ':has(' . $path . ' > img.wp-post-image.ssi-frame-height)';
		$chain = ':is(.woocommerce-product-gallery,.woocommerce-product-gallery__wrapper,.woocommerce-product-gallery__image,.woocommerce-product-gallery__image > a)';

		// The source frame held the photo alone, so Woo's space below its own
		// gallery would make every imported frame taller than the source.
		$overlay['context_css'] = ':where(' . $scope . ',' . $scope . ' ' . $chain . '){height:100%}'
			. str_repeat( '.' . $overlay['className'], 3 ) . '>.woocommerce-product-gallery{margin-bottom:0}';
		return $overlay;
	}

	/** Project only presentation, never source selectors or purchase behavior. */
	public static function capture( array $entity ): array {
		$rules       = array();
		$layers      = array();
		$conditional = array();
		$purchase    = array();
		$indexes     = array();
		$stepper     = self::quantity_stepper( $entity );
		$buttons     = $stepper ? array_column( $stepper['members'], 'index' ) : array();
		$action      = self::purchase_action( $entity );
		$pinned      = null === $action ? self::pinned_submits( $entity ) : array();

		$purchase_wording = array();
		foreach ( $entity['controls'] ?? array() as $index => $control ) {
			if ( $buttons && in_array( $index, array( $buttons[0], $buttons[2] ), true ) ) {
				continue;
			}
			$tag  = strtolower( (string) ( $control['tag'] ?? '' ) );
			$type = strtolower( (string) ( $control['type'] ?? '' ) );
			$name = strtolower( (string) ( $control['name'] ?? '' ) );
			$role = 'select' === $tag ? 'variation' : ( 'input' === $tag && ( 'number' === $type || 'quantity' === $name ) ? 'quantity' : ( 'submit' === $type || ( 'button' === $tag && '' === $type ) || 'button' === strtolower( (string) ( $control['role'] ?? '' ) ) ? 'submit' : '' ) );
			// A recognised stepper's middle member is the quantity, whatever its type or name.
			if ( $buttons && $index === $buttons[1] ) {
				$role = 'quantity';
			}
			// A producer-marked cart action is the only submit, whatever its type;
			// other actions in the region have no native counterpart (see
			// omitted_purchase_actions()).
			if ( $index === $action ) {
				$role = 'submit';
			}
			if ( '' === $role || ( 'submit' === $role && null !== $action && $index !== $action ) ) {
				continue;
			}
			$styles  = $control['styles'] ?? self::block_styles( $control['presentation']['style'] ?? array() );
			$caption = array();
			$label   = array();
			// The source's own wording for the quantity caption and the button. A
			// pinned copy still names the action.
			$text = 'submit' === $role ? ( $control['text'] ?? '' ) : ( 'quantity' === $role && false !== ( $control['label_visible'] ?? true ) ? ( $control['label'] ?? '' ) : '' );
			$text = is_string( $text ) ? trim( (string) preg_replace( '/\s+/u', ' ', $text ) ) : '';
			foreach ( 'quantity' === $role ? array( self::marked_caption( $text, $control['required_text'] ?? '' ), $text ) : array( $text ) as $wording ) {
				if ( '' !== $wording && self::validate_wording( array( $role => array( 'label' => $wording ) ) ) ) {
					$purchase_wording[ $role ] = array( 'label' => $wording );
					break;
				}
			}
			if ( 'submit' === $role && in_array( $index, $pinned, true ) ) {
				continue;
			}
			foreach ( $entity['presentation_graph']['controls'] ?? array() as $row ) {
				if ( ( $row['index'] ?? null ) === $index ) {
					$styles  = isset( $row['control']['styles'] ) ? self::resolve_urls( $row['control']['styles'], $row['control']['provenance'] ?? array() ) : $styles;
					$label   = is_array( $row['label']['styles'] ?? null ) ? $row['label']['styles'] : array();
					$caption = 'submit' === $role && isset( $row['caption']['styles'] ) ? self::resolve_urls( $row['caption']['styles'], $row['caption']['provenance'] ?? array() ) : array();
					break;
				}
			}
			if ( $caption ) {
				$layer = self::caption_layer( $styles, $caption );
				$paint = isset( $layer['layer'], $layer['button'] ) ? self::layer_declarations( $layer['layer'] ) : '';
				if ( '' !== $paint && isset( $layer['button'] ) ) {
					$styles = $layer['button'];
					$layers = array(
						'submit-host'  => self::host_declarations(),
						'submit-layer' => $paint,
					);
				}
			}
			if ( 'submit' === $role && ! $layers ) {
				$layers = self::icon_rules( $entity['presentation_graph']['visual_parts'] ?? array(), $index, $styles );
			}
			// Woo's floor for the number gives way to the source's width.
			if ( 'quantity' === $role && ( isset( $stepper['styles']['width'] ) || self::stepper_fits_members( $stepper ) ) ) {
				$styles['min_width'] ??= '0';
			}
			// Woo names its own font for the number. A field that inherits shows
			// the font around it, which its caption reports.
			if ( 'quantity' === $role && 'inherit' === ( $styles['font'] ?? '' ) ) {
				$styles['font_family'] ??= $label['font_family'] ?? 'inherit';
			}
			$purchase[ $role ] = $styles;
			$indexes[ $role ]  = $index;
			$declarations      = self::declarations( $styles );
			// The runtime prints the quantity caption; it keeps the source's text style.
			if ( 'quantity' === $role && '' !== $text && isset( $purchase_wording['quantity'] ) ) {
				$rules['quantity-caption'] = self::caption_declarations( $label, (bool) $stepper );
				$conditional               = array_merge( $conditional, self::conditional_rules( $entity['presentation_graph']['variants'] ?? array(), $index, 'quantity-caption', false, (bool) $stepper ) );
			}
			// Each variation may have its own captured design; do not flatten
			// several source selects onto the last control's presentation.
			$slot = 'variation' === $role ? $role . ':' . count( array_filter( array_keys( $rules ), static fn( $key ) => str_starts_with( $key, 'variation:' ) ) ) : $role;
			if ( $declarations ) {
				$rules[ $slot ] = $declarations;
				$conditional    = array_merge( $conditional, self::conditional_rules( $entity['presentation_graph']['variants'] ?? array(), $index, $slot, isset( $layers['submit-layer'] ) && 'submit' === $role ) );
			}
		}
		// The stepper's quantity track is the whole frame, not its inner input.
		$frame_width = $stepper && isset( $purchase['quantity'] ) ? self::absolute_length( $stepper['styles']['width'] ?? '' ) : '';
		if ( '' !== $frame_width ) {
			$purchase['quantity']['width'] = $frame_width;
		} elseif ( isset( $purchase['quantity'] ) && self::stepper_fits_members( $stepper ) ) {
			unset( $purchase['quantity']['width'] );
		}
		$caption_row = isset( $purchase_wording['quantity'] ) ? self::caption_row( $entity['presentation_graph'] ?? array(), $indexes['quantity'] ) : null;

		$rules   = array_filter( $rules, static fn( string $declarations ): bool => '' !== $declarations );
		$layout  = self::purchase_layout( $purchase, $entity['presentation_graph'] ?? array(), $indexes, $caption_row );
		$frames  = $stepper ? self::stepper_rules( $entity, $stepper ) : array();
		$overlay = self::artifact( array_merge( $rules, $layout, $frames, $layers, $conditional, self::pinned_rules( $entity ), self::gallery_rules( $entity['gallery'] ?? array() ) ) );
		$wording = self::validate_wording( $entity['variation_wording'] ?? array() );
		if ( $wording ) {
			$overlay                      = $overlay ? $overlay : self::artifact( array(), true );
			$overlay['variation_wording'] = $wording;
		}
		if ( $purchase_wording ) {
			$overlay                     = $overlay ? $overlay : self::artifact( array(), true );
			$overlay['purchase_wording'] = $purchase_wording;
		}
		return $overlay;
	}

	/** The caption followed by the source's required marker, unless it already ends with it. */
	private static function marked_caption( string $caption, mixed $marker ): string {
		$marker = is_string( $marker ) && strlen( $marker ) <= 32 ? trim( $marker ) : '';
		return '' === $caption || '' === $marker || str_ends_with( $caption, $marker ) ? $caption : $caption . ' ' . $marker;
	}

	/** Recognise a dedicated three-control row by position, never source classes or wording. */
	public static function quantity_stepper( array $entity ): array {
		$controls = $entity['controls'] ?? array();
		foreach ( $entity['presentation_graph']['control_rows'] ?? array() as $row ) {
			if ( 'generic/computed-form-presentation/v3' !== ( $entity['presentation_graph']['schema'] ?? '' ) || ! is_array( $row['styles'] ?? null ) || 'stacked' === ( $row['flow'] ?? null ) || str_starts_with( (string) ( $row['styles']['flex_direction'] ?? '' ), 'column' ) ) {
				continue;
			}
			$members = $row['members'] ?? array();
			if ( 3 !== count( $members ) ) {
				continue;
			}
			$indices = array_column( $members, 'index' );
			if ( 3 !== count( $indices ) || ! is_int( $indices[1] ) || array( $indices[1] - 1, $indices[1], $indices[1] + 1 ) !== $indices ) {
				continue;
			}
			list( $before, $quantity, $after ) = array_map( static fn( $index ) => $controls[ $index ] ?? array(), $indices );

			$type    = $quantity['type'] ?? 'text';
			$pattern = trim( (string) ( $quantity['pattern'] ?? '' ), '^$' );
			$numeric = 'number' === $type || ( in_array( $type, array( 'tel', 'text' ), true ) && ( 'numeric' === ( $quantity['inputmode'] ?? '' ) || in_array( $pattern, array( '[0-9]*', '[0-9]+', '\\d*', '\\d+' ), true ) ) );
			// A plain text field that submits the quantity holds a number too.
			$numeric = $numeric || ( in_array( $type, array( 'tel', 'text' ), true ) && in_array( strtolower( (string) ( $quantity['name'] ?? '' ) ), array( 'quantity', 'qty' ), true ) );
			// The quantity is an input, or a readout the producer typed as a number:
			// text between the buttons that the source's script updates.
			if ( ( 'input' !== ( $quantity['tag'] ?? '' ) && 'number' !== $type ) || ! $numeric || ! self::is_step_button( $before ) || ! self::is_step_button( $after ) ) {
				continue;
			}
			// A producer-marked cart action settles which control purchases:
			// without a form owner, the flanks' default type submits nothing.
			$action = self::purchase_action( $entity );
			if ( null !== $action ) {
				if ( in_array( $action, $indices, true ) ) {
					continue;
				}
				return $row;
			}
			// Default-type buttons submit too. Do not consume the form's only
			// purchase action as a stepper flank, even if the row looks numeric.
			$separate_submit = false;
			foreach ( $controls as $index => $control ) {
				if ( in_array( $index, $indices, true ) ) {
					continue;
				}
				$tag          = $control['tag'] ?? '';
				$control_type = $control['type'] ?? '';
				if ( ( 'button' === $tag && in_array( $control_type, array( '', 'submit' ), true ) ) || ( 'input' === $tag && in_array( $control_type, array( 'submit', 'image' ), true ) ) ) {
					$separate_submit = true;
					break;
				}
			}
			if ( $separate_submit || ( 'button' === ( $before['type'] ?? '' ) && 'button' === ( $after['type'] ?? '' ) ) ) {
				return $row;
			}
		}
		return array();
	}

	/** A button element, or a link the producer typed as a button because it leads nowhere. */
	private static function is_step_button( array $control ): bool {
		$tag = $control['tag'] ?? '';
		return 'button' === $tag || ( 'a' === $tag && 'button' === ( $control['type'] ?? '' ) );
	}

	/**
	 * The control the producer marked as the region's cart action, when exactly
	 * one is marked. A formless purchase region has no submit semantics, so the
	 * marker, not the type attribute, names the purchase action.
	 */
	private static function purchase_action( array $entity ): ?int {
		$marked = array_keys( array_filter( is_array( $entity['controls'] ?? null ) ? $entity['controls'] : array(), static fn( $control ): bool => is_array( $control ) && true === ( $control['purchase_action'] ?? null ) ) );
		return 1 === count( $marked ) && is_int( $marked[0] ) ? $marked[0] : null;
	}

	/**
	 * Submits pinned to the viewport beside one that stays in the form's flow.
	 *
	 * A phone layout often repeats the purchase button in a fixed bar. The
	 * native form has one button, in the flow, so the copy must not style it.
	 *
	 * @return list<int> Control indexes.
	 */
	private static function pinned_submits( array $entity ): array {
		$pinned = array();
		$flow   = false;
		$styles = array_column( $entity['presentation_graph']['controls'] ?? array(), 'control', 'index' );
		foreach ( $entity['controls'] ?? array() as $index => $control ) {
			$type = strtolower( (string) ( $control['type'] ?? '' ) );
			if ( 'submit' !== $type && ! ( 'button' === strtolower( (string) ( $control['tag'] ?? '' ) ) && '' === $type ) && 'button' !== strtolower( (string) ( $control['role'] ?? '' ) ) ) {
				continue;
			}
			if ( 'fixed' === ( $styles[ $index ]['styles']['position'] ?? $control['styles']['position'] ?? '' ) ) {
				$pinned[] = $index;
			} else {
				$flow = true;
			}
		}
		return $flow ? $pinned : array();
	}

	/**
	 * How the source shows one pinned copy of its in-flow purchase button.
	 *
	 * A copy that rests outside the viewport edge it is pinned to comes into
	 * view by script, once the in-flow button has scrolled away.
	 *
	 * @return string `always`, `after-scroll`, or empty without one placed copy.
	 */
	public static function pinned_purchase( array $entity ): string {
		$pinned = null === self::purchase_action( $entity ) ? self::pinned_submits( $entity ) : array();
		if ( 1 !== count( $pinned ) ) {
			return '';
		}
		$states = array_column( self::pinned_states( $entity, $pinned[0] ), 'styles' );
		$placed = array_filter( $states, static fn( array $styles ): bool => isset( $styles['top'] ) || isset( $styles['bottom'] ) );
		if ( ! $placed ) {
			return '';
		}
		foreach ( $states as $styles ) {
			foreach ( array( 'top', 'bottom' ) as $edge ) {
				if ( str_starts_with( (string) ( $styles[ $edge ] ?? '' ), '-' ) ) {
					return 'after-scroll';
				}
			}
		}
		return 'always';
	}

	/**
	 * The pinned copy's styles at rest, then per media query.
	 *
	 * @return list<array{query:string,styles:array<string,string>}>
	 */
	private static function pinned_states( array $entity, int $index ): array {
		$graph  = $entity['presentation_graph'] ?? array();
		$styles = $entity['controls'][ $index ]['styles'] ?? array();
		foreach ( $graph['controls'] ?? array() as $row ) {
			if ( ( $row['index'] ?? null ) === $index && isset( $row['control']['styles'] ) ) {
				$styles = self::resolve_urls( $row['control']['styles'], $row['control']['provenance'] ?? array() );
				break;
			}
		}
		$states = array(
			array(
				'query'  => '',
				'styles' => is_array( $styles ) ? $styles : array(),
			),
		);
		foreach ( $graph['variants'] ?? array() as $variant ) {
			$query = self::media_query( $variant['condition'] ?? null );
			if ( '' !== $query && 'control' === ( $variant['role'] ?? '' ) && ( $variant['index'] ?? null ) === $index && is_array( $variant['style_patch'] ?? null ) ) {
				$states[] = array(
					'query'  => $query,
					'styles' => self::resolve_urls( $variant['style_patch'], is_array( $variant['provenance'] ?? null ) ? array_values( array_filter( $variant['provenance'], 'is_array' ) ) : array() ),
				);
			}
		}
		return $states;
	}

	/** @return array<string,string> Slot => declarations. */
	private static function pinned_rules( array $entity ): array {
		if ( '' === self::pinned_purchase( $entity ) ) {
			return array();
		}
		$rules = array();
		foreach ( self::pinned_states( $entity, self::pinned_submits( $entity )[0] ) as $state ) {
			$styles = $state['styles'];
			if ( '' === $state['query'] ) {
				// The copy starts from the in-flow button's rules; undo what the source copy does not have.
				$styles += array(
					'border'  => '0',
					'display' => 'block',
				);
			}
			$slot           = 'pinned' . ( '' === $state['query'] ? '' : '@' . $state['query'] );
			$rules[ $slot ] = ( $rules[ $slot ] ?? '' ) . self::pinned_declarations( $styles, '' === $state['query'] );
		}
		return array_filter( $rules );
	}

	/** The pinned copy's paint, and only the placement a pinned button can have. */
	private static function pinned_declarations( array $styles, bool $base ): string {
		$styles = array_combine( array_map( static fn( $key ) => str_replace( '-', '_', $key ), array_keys( $styles ) ), $styles );
		// A gradient is no border: browsers drop the whole declaration.
		if ( str_contains( (string) ( $styles['border'] ?? '' ), 'gradient(' ) ) {
			$styles['border'] = '0';
		}
		$css = self::declarations( $styles ) . ( $base ? 'position:fixed !important;margin:0 !important;' : '' );
		foreach ( array( 'top', 'right', 'bottom', 'left' ) as $edge ) {
			$value = $styles[ $edge ] ?? '';
			// A negative edge is the resting place of a copy the runtime brings into view.
			if ( 'auto' === $value || '' !== self::length( $value ) ) {
				$css .= $edge . ':' . $value . ' !important;';
			}
		}
		if ( is_string( $styles['z_index'] ?? null ) && preg_match( '/^\d{1,10}$/D', $styles['z_index'] ) ) {
			$css .= 'z-index:' . $styles['z_index'] . ' !important;';
		}
		if ( isset( $styles['display'] ) ) {
			$css .= 'display:' . ( 'none' === $styles['display'] ? 'none' : 'block' ) . ' !important;';
		}
		return $css;
	}

	/**
	 * Whether the captured purchase form shows no quantity control: beside its
	 * marked cart action it holds only product options. A button naming a choice
	 * (`19"`, `Gloss Black`) is an option too; any other control may be a
	 * quantity or one of its steppers.
	 */
	public static function lacks_quantity( array $entity ): bool {
		$action = self::purchase_action( $entity );
		if ( null === $action ) {
			return false;
		}
		foreach ( $entity['controls'] as $index => $control ) {
			$tag  = strtolower( (string) ( $control['tag'] ?? '' ) );
			$type = strtolower( (string) ( $control['type'] ?? '' ) );
			$name = strtolower( (string) ( $control['name'] ?? '' ) );
			$text = (string) ( $control['text'] ?? '' );
			if ( 'button' === $tag && preg_match( '/[\\p{L}\\p{N}]/u', $text ) && ! preg_match( '/quantity|qty|^\\s*\\d+\\s*$|increase|decrease|^\\s*(?:plus|minus)\\s*$/iu', $text . ' ' . ( $control['label'] ?? '' ) ) ) {
				continue;
			}
			if ( $index !== $action && ( 'quantity' === $name || ! ( 'select' === $tag || ( 'input' === $tag && in_array( $type, array( 'radio', 'checkbox' ), true ) ) ) ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Actions beside the marked cart action that the native add-to-cart form
	 * cannot carry, such as a direct-checkout button. Each is a reported loss of
	 * one control; quantity stepper flanks are carried by the native stepper.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function omitted_purchase_actions( array $entity ): array {
		$action = self::purchase_action( $entity );
		if ( null === $action ) {
			return array();
		}
		$stepper = self::quantity_stepper( $entity );
		$flanks  = $stepper ? array( $stepper['members'][0]['index'], $stepper['members'][2]['index'] ) : array();
		$losses  = array();
		foreach ( $entity['controls'] as $index => $control ) {
			$tag  = strtolower( (string) ( $control['tag'] ?? '' ) );
			$type = strtolower( (string) ( $control['type'] ?? '' ) );
			if ( $index === $action || in_array( $index, $flanks, true ) || ! ( 'button' === $tag || ( 'input' === $tag && in_array( $type, array( 'submit', 'button', 'image' ), true ) ) || 'button' === strtolower( (string) ( $control['role'] ?? '' ) ) ) ) {
				continue;
			}
			$label    = trim( (string) preg_replace( '/\s+/u', ' ', (string) ( $control['text'] ?? $control['label'] ?? '' ) ) );
			$losses[] = array(
				'code'          => 'provider_purchase_action_omitted',
				'reason_code'   => 'provider_purchase_action_omitted',
				'unit'          => 'control',
				'control_index' => $index,
				'label'         => mb_substr( $label, 0, 120 ),
			);
		}
		return $losses;
	}

	/**
	 * A sliding-door button paints its cap on the control and its body on the
	 * caption carrier inside the control's padding. One native button draws the
	 * carrier as a `::before` layer inset by the control's padding, and lays its
	 * caption out inside both paddings. Declines when a padding is not in pixels.
	 *
	 * @return array{button: array<string,string>, layer: array<string,string>}|array{}
	 */
	private static function caption_layer( array $control, array $caption ): array {
		$outer = self::pixel_sides( (string) ( $control['padding'] ?? '0' ) );
		$inner = self::pixel_sides( (string) ( $caption['padding'] ?? '0' ) );
		if ( null === $outer || null === $inner ) {
			return array();
		}
		$layer = array( 'inset' => implode( ' ', array_map( static fn( $side ) => $side . 'px', $outer ) ) );
		foreach ( array( 'background', 'background_color', 'background_image', 'background_position', 'background_repeat', 'background_size', 'border_radius' ) as $property ) {
			if ( isset( $caption[ $property ] ) ) {
				$layer[ $property ] = $caption[ $property ];
			}
		}
		$control['padding'] = implode( ' ', array_map( static fn( $a, $b ) => ( $a + $b ) . 'px', $outer, $inner ) );
		foreach ( array( 'top', 'right', 'bottom', 'left' ) as $side ) {
			unset( $control[ 'padding_' . $side ] );
		}
		return array(
			'button' => $control,
			'layer'  => $layer,
		);
	}

	/** @return list<float>|null Top, right, bottom, left in pixels. */
	private static function pixel_sides( string $value ): ?array {
		$parts = preg_split( '/\s+/', trim( $value ) );
		if ( ! $parts || count( $parts ) > 4 ) {
			return null;
		}
		$sides = array();
		foreach ( $parts as $part ) {
			if ( ! preg_match( '/^(\d+(?:\.\d+)?)(?:px)?$/D', $part, $match ) || ( '0' !== $match[1] && ! str_ends_with( $part, 'px' ) ) ) {
				return null;
			}
			$sides[] = (float) $match[1] + 0;
		}
		list( $top, $right, $bottom, $left ) = array( $sides[0], $sides[1] ?? $sides[0], $sides[2] ?? $sides[0], $sides[3] ?? $sides[1] ?? $sides[0] );
		return array( $top, $right, $bottom, $left );
	}

	/**
	 * A breakpoint that repaints a control, or the caption layer it draws,
	 * restates that paint inside the same media query after the base rules.
	 *
	 * @param array<mixed> $variants Presentation graph variants.
	 * @return array<string,string> Slot@query => declarations.
	 */
	private static function conditional_rules( array $variants, int $index, string $slot, bool $layer, bool $caption_box = true ): array {
		$rules = array();
		$roles = 'quantity-caption' === $slot ? array( 'label' ) : ( $layer ? array( 'control', 'caption' ) : array( 'control' ) );
		foreach ( $variants as $variant ) {
			$role  = $variant['role'] ?? '';
			$query = self::media_query( $variant['condition'] ?? null );
			if ( ( $variant['index'] ?? null ) !== $index || '' === $query || ! is_array( $variant['style_patch'] ?? null ) || ! in_array( $role, $roles, true ) ) {
				continue;
			}
			$styles       = self::resolve_urls( $variant['style_patch'], is_array( $variant['provenance'] ?? null ) ? array_values( array_filter( $variant['provenance'], 'is_array' ) ) : array() );
			$declarations = 'caption' === $role ? self::layer_paint( $styles ) : ( 'label' === $role ? self::caption_declarations( $styles, $caption_box ) : self::declarations( $styles ) );
			if ( '' !== $declarations ) {
				$rules[ ( 'caption' === $role ? 'submit-layer' : $slot ) . '@' . $query ] = $declarations;
			}
		}
		return $rules;
	}

	/**
	 * The quantity caption's text style and, above or beside a stepper, its
	 * padding. A label may wrap a lone input, and its padding then surrounds
	 * both; it cannot wrap a stepper's three controls.
	 */
	private static function caption_declarations( array $styles, bool $box = true ): string {
		$styles  = array_combine( array_map( static fn( $key ) => str_replace( '-', '_', $key ), array_keys( $styles ) ), $styles );
		$css     = self::declarations( array_intersect_key( $styles, array_flip( array( 'color', 'font_family', 'font_size', 'font_weight', 'font_style', 'line_height', 'letter_spacing', 'text_transform' ) ) ) );
		$css    .= $box ? self::declarations( array_filter( $styles, static fn( $key ): bool => str_starts_with( $key, 'padding' ), ARRAY_FILTER_USE_KEY ) ) : '';
		$opacity = $styles['opacity'] ?? '';
		return $css . ( is_string( $opacity ) && preg_match( '/^(?:0|1|0?\.\d+|1\.0+)$/D', $opacity ) ? 'opacity:' . $opacity . ' !important;' : '' );
	}

	/**
	 * The row the source's quantity caption shares with its stepper, at rest
	 * (key '') and per media query. Empty when the caption sits above it.
	 *
	 * @return array<string,array<string,string>> Query => layout styles.
	 */
	private static function caption_row( array $graph, int $index ): array {
		$rows = array_values( array_filter( $graph['label_rows'] ?? array(), static fn( $row ): bool => is_array( $row ) && ( $row['index'] ?? null ) === $index && is_array( $row['styles'] ?? null ) ) );
		if ( ! $rows ) {
			return array();
		}
		$styles = $rows[0]['styles'];
		$inline = 'inline' === ( $rows[0]['flow'] ?? null );
		// A shared text line sets its members a word space apart on one baseline.
		$rules = array(
			'' => self::caption_row_styles(
				$inline ? array(
					'display'     => 'flex',
					'align_items' => 'baseline',
					'gap'         => '0.25em',
				) : array_merge( array( 'display' => 'block' ), $styles )
			),
		);
		foreach ( $graph['variants'] ?? array() as $variant ) {
			$query = self::media_query( $variant['condition'] ?? null );
			$patch = $variant['style_patch'] ?? null;
			if ( '' === $query || 'label_row' !== ( $variant['role'] ?? '' ) || ( $variant['index'] ?? null ) !== $index || ! is_array( $patch ) ) {
				continue;
			}
			if ( $inline ) {
				// Row properties do nothing on a text line until the row gets a layout.
				if ( ! isset( $patch['display'] ) ) {
					continue;
				}
				$patch = array_merge(
					array(
						'align_items' => 'normal',
						'gap'         => '0',
					),
					$styles,
					$patch
				);
			}
			$rules[ $query ] = array_merge( $rules[ $query ] ?? array(), self::caption_row_styles( $patch ) );
		}
		return array_filter( $rules );
	}

	/** Captured row styles as layout styles for the box around the caption and the native quantity. */
	private static function caption_row_styles( array $styles ): array {
		$row     = array();
		$display = $styles['display'] ?? '';
		if ( '' !== $display && 'none' !== $display ) {
			$inner          = str_replace( 'inline-', '', $display );
			$row['display'] = in_array( $inner, array( 'flex', 'grid' ), true ) ? $inner : 'block';
			$row['width']   = str_starts_with( $display, 'inline-' ) ? 'fit-content' : '100%';
		}
		foreach ( array( 'flex_direction', 'flex_wrap', 'grid_template_columns', 'align_items', 'justify_content' ) as $property ) {
			if ( isset( $styles[ $property ] ) ) {
				$row[ str_replace( '_', '-', $property ) ] = $styles[ $property ];
			}
		}
		foreach ( array( 'gap', 'column_gap' ) as $property ) {
			$gap = self::row_gap( $styles[ $property ] ?? '' );
			if ( '' !== $gap ) {
				$row[ str_replace( '_', '-', $property ) ] = $gap;
			}
		}
		return $row;
	}

	/** One captured gap, or a row and column pair, as plain lengths. */
	private static function row_gap( mixed $value ): string {
		$gap = self::scaled_length( $value );
		if ( '' === $gap && is_string( $value ) ) {
			$parts = explode( ' ', $value );
			$gap   = count( $parts ) <= 2 && ! array_filter( $parts, static fn( string $part ): bool => '' === self::length( $part ) ) ? $value : '';
		}
		return $gap;
	}

	/** Only track sizes and their functions, with balanced parentheses. */
	private static function is_track_list( mixed $value ): bool {
		return is_string( $value ) && substr_count( $value, '(' ) === substr_count( $value, ')' )
			&& 1 === preg_match( '/^(?:(?:repeat|minmax|fit-content)\(|auto-fit|auto-fill|auto|min-content|max-content|\d*\.?\d+(?:px|rem|em|fr|%|vw|vh)?|[),\s])++$/D', $value );
	}

	/** Only paint changes under a condition; the base rule owns the layer box. */
	private static function layer_paint( array $styles ): string {
		return self::declarations( array_intersect_key( $styles, array_flip( array( 'background', 'background_color', 'background_image', 'background_position', 'background_repeat', 'background_size', 'border_radius' ) ) ) );
	}

	/**
	 * Draw the one icon the source shows beside the button's caption. Woo prints
	 * the caption as text, so the icon is a generated box in a flex row.
	 *
	 * @param array<mixed>         $parts  Presentation graph visual parts.
	 * @param array<string,string> $button Captured button styles.
	 * @return array<string,string> Slot => declarations.
	 */
	private static function icon_rules( array $parts, int $index, array $button ): array {
		$part = self::control_icon( $parts, $index );
		$icon = self::icon_paint( $part );
		$gap  = self::scaled_length( $button['column_gap'] ?? $button['gap'] ?? '' );
		$flex = in_array( $button['display'] ?? '', array( 'flex', 'inline-flex' ), true );
		$row  = self::icon_row_declarations( $flex ? ( '' !== $gap ? $gap : '0' ) : '.25em', $flex ? (string) ( $button['justify_content'] ?? 'flex-start' ) : 'center' );
		return '' === $icon ? array() : array(
			'submit-row' => $row,
			( 'after' === ( $part['label_side'] ?? '' ) ? 'submit-after' : 'submit-before' ) => $icon,
		);
	}

	/**
	 * The only visual a control shows, when it is an inline icon.
	 *
	 * @param array<mixed> $parts Presentation graph visual parts.
	 * @return array<string,mixed>
	 */
	private static function control_icon( array $parts, int $index ): array {
		$parts = array_values( array_filter( $parts, static fn( $part ): bool => is_array( $part ) && ( $part['index'] ?? null ) === $index ) );
		return 1 === count( $parts ) && 'inline_svg' === ( $parts[0]['kind'] ?? '' ) ? $parts[0] : array();
	}

	/**
	 * An inline icon as a generated box, or '' when its markup or size is not
	 * known. An icon painted only in `currentColor` is a mask, which keeps
	 * following the button's text color; any other icon is an image with its
	 * own colors.
	 *
	 * @param array<string,mixed> $part Presentation graph visual part.
	 */
	private static function icon_paint( array $part ): string {
		$markup = is_string( $part['markup'] ?? null ) ? trim( $part['markup'] ) : '';
		if ( ! preg_match( '/^<svg\b[^>]*>/i', $markup, $root ) ) {
			return '';
		}
		$box = array();
		foreach ( array( 'width', 'height' ) as $side ) {
			$box[ $side ] = self::icon_length( $part, $side );
			if ( '' === $box[ $side ] ) {
				return '';
			}
		}
		if ( ! preg_match( '/\sxmlns\s*=/i', $root[0] ) ) {
			$markup = '<svg xmlns="http://www.w3.org/2000/svg"' . substr( $markup, 4 );
		}
		preg_match_all( '/\b(?:fill|stroke|stop-color|flood-color)\s*[=:]\s*["\']?\s*([^"\';>]+)/i', $markup, $paints );
		$paints = array_diff( array_unique( array_map( static fn( string $paint ): string => strtolower( trim( $paint ) ), $paints[1] ) ), array( 'none', 'transparent' ) );
		return self::icon_declarations( array( 'currentcolor' ) === array_values( $paints ), $box['width'], $box['height'], rawurlencode( $markup ) );
	}

	/**
	 * Draw the source's minus and plus icons on Woo's stepper buttons. Both or
	 * neither: one drawn icon beside one of Woo's glyphs matches no source.
	 *
	 * @param array<mixed>        $parts   Presentation graph visual parts.
	 * @param array<string,mixed> $stepper Recognised stepper row.
	 * @return array<string,string> Slot => declarations.
	 */
	private static function stepper_icon_rules( array $parts, array $stepper ): array {
		$minus = self::icon_paint( self::control_icon( $parts, $stepper['members'][0]['index'] ) );
		$plus  = self::icon_paint( self::control_icon( $parts, $stepper['members'][2]['index'] ) );
		return '' === $minus || '' === $plus ? array() : array(
			'quantity-icons' => self::stepper_icon_declarations(),
			'minus-icon'     => $minus,
			'plus-icon'      => $plus,
		);
	}

	/**
	 * The button holds its icon, and Woo's glyph takes no room and no paint. The
	 * glyph stays in the markup, and the button's `aria-label` still names it.
	 */
	private static function stepper_icon_declarations(): string {
		return 'display:inline-grid !important;flex:none !important;grid-template-columns:auto 0 !important;align-items:center !important;justify-content:center !important;-webkit-text-fill-color:transparent !important;';
	}

	/**
	 * A captured length, with a framework's scale step worked out:
	 * `calc(<length> * <number>)` or `calc((<number>/<number>) * <length>)`.
	 */
	private static function scaled_length( mixed $value ): string {
		if ( is_string( $value ) && preg_match( '#^calc\(\s*\(\s*(\d*\.?\d+)\s*/\s*(\d*\.?\d+)\s*\)\s*\*\s*(\d*\.?\d+)(px|rem|em)\s*\)$#D', trim( $value ), $ratio ) && (float) $ratio[2] > 0 ) {
			return round( (float) $ratio[1] / (float) $ratio[2] * (float) $ratio[3], 4 ) . $ratio[4];
		}
		if ( ! is_string( $value ) || ! preg_match( '/^(?:(\d*\.?\d+)(px|rem|em)|calc\(\s*(\d*\.?\d+)(px|rem|em)\s*\*\s*(\d*\.?\d+)\s*\)|0)$/D', trim( $value ), $match ) ) {
			return '';
		}
		return isset( $match[3] ) ? round( (float) $match[3] * (float) $match[5], 4 ) . $match[4] : ( isset( $match[1] ) ? (float) $match[1] . $match[2] : '0' );
	}

	/** The icon's box and paint, as one canonical declaration list. */
	private static function icon_declarations( bool $mask, string $width, string $height, string $image ): string {
		if ( strlen( $image ) > 32768 || ! preg_match( '/^%3Csvg[A-Za-z0-9._~%-]+$/D', $image ) ) {
			return '';
		}
		$paint = 'url(data:image/svg+xml,' . $image . ') center/contain no-repeat !important;';
		return 'content:"" !important;display:block !important;flex:none !important;width:' . $width . ' !important;height:' . $height . ' !important;'
			. ( $mask ? 'background:currentColor !important;-webkit-mask:' . $paint . 'mask:' . $paint : 'background:' . $paint );
	}

	/** The button lays its icon and caption out in a row. */
	private static function icon_row_declarations( string $gap, string $justify ): string {
		$justify = in_array( $justify, array( 'flex-start', 'start', 'center', 'flex-end', 'end', 'space-between', 'space-around', 'space-evenly' ), true ) ? $justify : 'center';
		return 'display:inline-flex !important;align-items:center !important;justify-content:' . $justify . ' !important;gap:' . $gap . ' !important;';
	}

	/** Rebuild an icon slot from its own values; null when it is not one this class wrote. */
	private static function validated_icon( string $slot, string $css ): ?string {
		if ( 'quantity-icons' === $slot ) {
			$valid = self::stepper_icon_declarations();
		} elseif ( 'submit-row' === $slot ) {
			$valid = preg_match( '/justify-content:([a-z-]+) !important;gap:(0|\d*\.?\d+(?:px|rem|em)) !important;$/D', $css, $row ) ? self::icon_row_declarations( $row[2], $row[1] ) : '';
		} else {
			$valid = preg_match( '/;width:(0|\d*\.?\d+(?:px|rem|em)) !important;height:(0|\d*\.?\d+(?:px|rem|em)) !important;background:(currentColor)?.*?url\(data:image\/svg\+xml,([^)]+)\)/', $css, $icon ) ? self::icon_declarations( '' !== $icon[3], $icon[1], $icon[2], $icon[4] ) : '';
		}
		return '' !== $valid && $valid === $css ? $css : null;
	}

	/** The button stacks its caption layer behind its own text. */
	private static function host_declarations(): string {
		return 'position:relative !important;isolation:isolate !important;';
	}

	/** The caption layer's box and paint; nothing else reaches the pseudo-element. */
	private static function layer_declarations( array $styles ): string {
		$paint = array_intersect_key( $styles, array_flip( array( 'background', 'background_color', 'background_image', 'background_position', 'background_repeat', 'background_size', 'border_radius' ) ) );
		$inset = (string) ( $styles['inset'] ?? '' );
		if ( ! $paint || ! preg_match( '/^(?:\d+(?:\.\d+)?px ){3}\d+(?:\.\d+)?px$/D', $inset ) ) {
			return '';
		}
		$paint = self::declarations( $paint );
		return '' === $paint ? '' : 'content:"" !important;position:absolute !important;inset:' . $inset . ' !important;z-index:-1 !important;' . $paint;
	}

	/**
	 * Resolve each `url()` in a captured value against the stylesheet that
	 * declared it, as a site-root path the theme asset map rewrites.
	 *
	 * @param array<string,string> $styles
	 * @param list<array<string,mixed>> $provenance
	 * @return array<string,string>
	 */
	private static function resolve_urls( array $styles, array $provenance ): array {
		$sources = array();
		foreach ( $provenance as $fact ) {
			foreach ( (array) ( $fact['properties'] ?? array() ) as $property ) {
				$sources[ str_replace( '-', '_', (string) $property ) ] = (string) ( $fact['source_path'] ?? '' );
			}
		}
		foreach ( $styles as $property => $value ) {
			if ( ! str_contains( $value, 'url(' ) ) {
				continue;
			}
			$base                = dirname( $sources[ $property ] ?? '' );
			$styles[ $property ] = (string) preg_replace_callback(
				'/url\(\s*([\'"]?)([^\'")]*)\1\s*\)/i',
				static function ( array $url ) use ( $base ): string {
					$ref = trim( $url[2] );
					if ( '' === $ref || str_starts_with( $ref, '/' ) || preg_match( '#^[a-z][a-z0-9+.-]*:#i', $ref ) ) {
						return 'url(' . $ref . ')';
					}
					$parts = array();
					foreach ( explode( '/', ( '.' === $base || '' === $base ? '' : $base . '/' ) . $ref ) as $segment ) {
						if ( '..' === $segment ) {
							array_pop( $parts );
						} elseif ( '' !== $segment && '.' !== $segment ) {
							$parts[] = $segment;
						}
					}
					return 'url(/' . implode( '/', $parts ) . ')';
				},
				$value
			);
		}
		return $styles;
	}

	/**
	 * The stepper row's own frame (base and media variants) and the paint and
	 * icons its flanking buttons project onto Woo's native stepper buttons.
	 *
	 * @return array<string,string> Slot => declarations.
	 */
	private static function stepper_rules( array $entity, array $stepper ): array {
		$frame = $stepper['styles'];
		// Woo paints its own frame white; a source frame without a background shows the page.
		if ( ! array_filter( array_keys( $frame ), static fn( $property ): bool => str_starts_with( (string) $property, 'background' ) ) ) {
			$frame['background_color'] = 'transparent';
		}
		if ( self::stepper_fits_members( $stepper ) ) {
			$frame['width'] = 'fit-content';
		}
		$rules = array( 'quantity-frame' => self::frame_declarations( $frame ) );
		foreach ( $entity['presentation_graph']['variants'] ?? array() as $variant ) {
			$query = self::media_query( $variant['condition'] ?? null );
			if ( 'control_row' !== ( $variant['role'] ?? '' ) || ( $variant['index'] ?? null ) !== ( $stepper['index'] ?? null ) || '' === $query || ! is_array( $variant['style_patch'] ?? null ) ) {
				continue;
			}
			$declarations = self::frame_declarations( $variant['style_patch'] );
			if ( '' !== $declarations ) {
				$rules[ 'quantity-frame@' . $query ] = $declarations;
			}
		}
		$flanks  = array();
		$borders = array();
		$padding = array();
		$colors  = array();
		foreach ( array(
			'quantity-minus' => 0,
			'quantity-plus'  => 2,
		) as $slot => $position ) {
			$index  = $stepper['members'][ $position ]['index'];
			$styles = $entity['controls'][ $index ]['styles'] ?? self::block_styles( $entity['controls'][ $index ]['presentation']['style'] ?? array() );
			foreach ( $entity['presentation_graph']['controls'] ?? array() as $row ) {
				if ( ( $row['index'] ?? null ) === $index && isset( $row['control']['styles'] ) ) {
					$styles = self::resolve_urls( $row['control']['styles'], $row['control']['provenance'] ?? array() );
					break;
				}
			}
			$styles           = is_array( $styles ) ? $styles : array();
			$borders[ $slot ] = self::border_declarations( $styles );
			$padding[ $slot ] = array_filter( $styles, static fn( $property ): bool => str_starts_with( (string) $property, 'padding' ), ARRAY_FILTER_USE_KEY );
			$colors[ $slot ]  = array_filter( array( 'color' => $styles['color'] ?? '' ) );
			$flanks          += $styles;
		}
		// Joined buttons each drop the border the field already draws, so one
		// button's sides must not reach the other.
		$own_borders = $borders['quantity-minus'] !== $borders['quantity-plus'];
		// Such cells draw the whole outline: Woo's frame must not add a second one.
		if ( $own_borders && ! array_filter( array_keys( $frame ), static fn( $property ): bool => str_starts_with( (string) $property, 'border' ) ) ) {
			$frame['border']         = '0';
			$rules['quantity-frame'] = self::frame_declarations( $frame );
		}
		// Icons can stand off the outer edge only, so each button keeps its own side.
		$own_padding = $padding['quantity-minus'] !== $padding['quantity-plus'];
		if ( $own_padding ) {
			$flanks = array_diff_key( $flanks, $padding['quantity-minus'], $padding['quantity-plus'] );
		}
		$flanks  = self::glyph_metrics( $entity, $stepper, $flanks );
		$buttons = self::button_declarations( $own_borders ? array_filter( $flanks, static fn( $property ): bool => ! str_starts_with( (string) $property, 'border' ), ARRAY_FILTER_USE_KEY ) : $flanks );
		if ( '' !== $buttons ) {
			$rules['quantity-button'] = $buttons;
		}
		$icons = self::stepper_icon_rules( $entity['presentation_graph']['visual_parts'] ?? array(), $stepper );
		// An icon drawn in the text color takes the button's color.
		$tinted = $icons && str_contains( $icons['minus-icon'], 'background:currentColor' ) && str_contains( $icons['plus-icon'], 'background:currentColor' );
		if ( $tinted && true === ( $entity['controls'][ $stepper['members'][0]['index'] ]['disabled'] ?? null ) ) {
			// The capture shows the start value, where the source disables "fewer".
			// That color belongs to the limit; above it both buttons look alike.
			$limit = self::flank_declarations( $colors['quantity-minus'] );
			if ( '' !== $limit ) {
				$rules['quantity-limit']  = $limit;
				$rules['quantity-stop']   = self::STOP_AT_LIMIT;
				$colors['quantity-minus'] = $colors['quantity-plus'];
			}
		}
		foreach ( $borders as $slot => $border ) {
			$own = ( $own_borders ? $border : '' ) . self::flank_declarations( ( $own_padding ? $padding[ $slot ] : array() ) + ( $tinted ? $colors[ $slot ] : array() ) );
			if ( '' !== $own ) {
				$rules[ $slot ] = $own;
			}
		}
		return array_merge( $rules, $icons );
	}

	/** Tells the page script that "fewer" is disabled at the minimum. */
	private const STOP_AT_LIMIT = '--ssi-stop-at-limit:1 !important;';

	/** What one stepper button does not share with the other. Woo dims its buttons; a source color is final. */
	private static function flank_declarations( array $styles ): string {
		$styles = array_combine( array_map( static fn( $key ) => str_replace( '-', '_', (string) $key ), array_keys( $styles ) ), $styles );
		$css    = self::border_declarations( $styles ) . self::declarations( array_filter( $styles, static fn( $property ): bool => str_starts_with( $property, 'padding' ), ARRAY_FILTER_USE_KEY ) );
		$color  = self::declarations( array_intersect_key( $styles, array( 'color' => true ) ) );
		return $css . ( '' === $color ? '' : $color . 'opacity:1 !important;' );
	}

	/** Only the border of one button. */
	private static function border_declarations( array $styles ): string {
		return self::declarations( array_filter( $styles, static fn( $property ): bool => str_starts_with( (string) $property, 'border' ), ARRAY_FILTER_USE_KEY ) );
	}

	/**
	 * The text metrics that give Woo's glyph the source glyph's line. A flank
	 * that inherits its font does so from an element the capture does not
	 * report; the stepper's caption is the nearest reported size. An icon-only
	 * flank is as tall as its icon.
	 */
	private static function glyph_metrics( array $entity, array $stepper, array $flanks ): array {
		if ( 'inherit' === ( $flanks['font'] ?? '' ) && ! isset( $flanks['font_size'] ) ) {
			$labels              = array_column( $entity['presentation_graph']['controls'] ?? array(), 'label', 'index' );
			$size                = self::scaled_length( $labels[ $stepper['members'][1]['index'] ]['styles']['font_size'] ?? '' );
			$flanks['font_size'] = '' === $size ? 'inherit' : $size;
		}
		$icons = array_values( array_filter( $entity['presentation_graph']['visual_parts'] ?? array(), static fn( $part ): bool => is_array( $part ) && ( $part['index'] ?? null ) === $stepper['members'][0]['index'] ) );
		if ( 1 === count( $icons ) && 'inline_svg' === ( $icons[0]['kind'] ?? '' ) && ! isset( $flanks['height'] ) ) {
			$height = self::icon_length( $icons[0], 'height' );
			if ( '' !== $height ) {
				$flanks['line_height'] = $height;
			}
		}
		return $flanks;
	}

	/** One side of an inline icon: its captured length, else its intrinsic size. */
	private static function icon_length( array $part, string $side ): string {
		$size      = self::scaled_length( $part['source_css']['styles'][ $side ] ?? '' );
		$intrinsic = $part['intrinsic_size'][ $side ] ?? null;
		return '' !== $size ? $size : ( is_numeric( $intrinsic ) && $intrinsic > 0 ? (float) $intrinsic . 'px' : '' );
	}

	/** A frame that declares no width, around three controls that each declare theirs, is as wide as they are. */
	private static function stepper_fits_members( array $stepper ): bool {
		if ( ! $stepper || isset( $stepper['styles']['width'] ) ) {
			return false;
		}
		foreach ( $stepper['members'] as $member ) {
			if ( '' === self::scaled_length( $member['styles']['width'] ?? '' ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Flank box on Woo's stepper buttons. The source buttons replace Woo's, so
	 * Woo's sizing floor gives way to the source's min-width (else none). Glyph
	 * paint stays Woo's: an icon button's visible paint is its icon's fill, not
	 * the button's text color, and the capture does not report icon fill.
	 */
	private static function button_declarations( array $styles ): string {
		$button = array();
		foreach ( $styles as $property => $value ) {
			$property = str_replace( '-', '_', (string) $property );
			if ( in_array( $property, array( 'width', 'height', 'min_height', 'line_height', 'letter_spacing', 'text_transform', 'box_sizing' ), true ) || str_starts_with( $property, 'font_' ) || str_starts_with( $property, 'padding' ) || str_starts_with( $property, 'background' ) || str_starts_with( $property, 'border' ) ) {
				$button[ $property ] = $value;
			}
		}
		$css = self::declarations( $button );
		if ( '' === $css ) {
			return '';
		}
		$min  = $styles['min_width'] ?? $styles['min-width'] ?? '0';
		$min  = '' !== self::length( $min ) ? $min : self::scaled_length( $min );
		$css .= 'min-width:' . ( '' === $min ? '0' : $min ) . ' !important;';
		return $css;
	}

	/** Container paint and padding are distinct from input paint; do not guess absent chrome. */
	private static function frame_declarations( array $styles ): string {
		$frame = array();
		foreach ( $styles as $property => $value ) {
			$property = str_replace( '-', '_', $property );
			if ( in_array( $property, array( 'width', 'height', 'box_sizing', 'background', 'background_color' ), true ) || str_starts_with( $property, 'border' ) || str_starts_with( $property, 'padding' ) ) {
				$frame[ $property ] = $value;
			}
		}
		// Woo floors its stepper at 107px; the captured width replaces that floor.
		if ( isset( $frame['width'] ) ) {
			$frame['min_width'] = $styles['min_width'] ?? $styles['min-width'] ?? '0';
		}
		return self::declarations( $frame );
	}

	/** One deterministic scope and stylesheet artifact for all captured product rules. */
	private static function artifact( array $rules, bool $allow_empty = false ): array {
		if ( ! $rules && ! $allow_empty ) {
			return array();
		}
		$hash  = substr( hash( 'sha256', (string) json_encode( $rules ) ), 0, 12 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Deterministic standalone contract.
		$class = 'ssi-product-' . $hash;
		$css   = '';
		foreach ( $rules as $slot => $declarations ) {
			list( $slot, $media ) = array_pad( explode( '@', $slot, 2 ), 2, '' );
			$parts                = explode( ':', $slot );
			$selector             = 'layout' === $parts[0] ? self::LAYOUT_SELECTORS[ $parts[1] ] : self::SELECTORS[ $parts[0] ];
			if ( 'variation' === $parts[0] ) {
				$selector = '.variations tr:nth-child(' . ( (int) $parts[1] + 1 ) . ') select';
			}
			$scope = '.' . $class . '.' . $class;
			// Rebuild legacy auto-width receipts exactly; new galleries fill only the inner element.
			$rule = ( 'gallery' === $slot && str_contains( $declarations, 'width:auto !important;' ) ? $scope . $selector . ',' : '' ) . $scope . ( '' === $selector ? '' : ' ' . $selector ) . '{' . $declarations . '}';
			// The gallery scope identifies its source row and adjacent summary,
			// without depending on source-platform classes or viewport breakpoints.
			if ( 'layout:product-row' === $slot ) {
				$rule = ':has(> ' . $scope . ' + *){' . $declarations . '}';
			} elseif ( 'layout:product-summary' === $slot ) {
				$rule = $scope . ' + *{' . $declarations . '}';
			}
			if ( self::is_device( $media ) ) {
				// The device the visitor was given, as the theme's own device rules name it.
				$css .= 'html[data-blocks-engine-capture-selected-document="' . substr( $media, 7 ) . '"] ' . $rule;
				continue;
			}
			$css .= '' === $media ? $rule : '@media ' . $media . '{' . $rule . '}';
		}
		return array(
			'schema'    => 'static-site-importer/product-presentation/v1',
			'className' => $class,
			'rules'     => $rules,
			'css'       => $css,
		);
	}

	/**
	 * Remove native table/intrinsic track constraints before applying control paint.
	 *
	 * Without a shared row fact, the entity carries only control CSS.
	 * In particular, input width is NOT quantity-wrapper width. Keep the painted
	 * input inside a flexible quantity track when the button has an absolute width.
	 * Container-relative button widths cannot size a row track: use the captured
	 * absolute quantity width (or auto) and give the button the remaining space.
	 * Never invent a source gap from the remaining column space.
	 * A caption beside the quantity shares its track and takes its outer space;
	 * one above it (an empty caption row) gets its own line over the tracks.
	 */
	private static function purchase_layout( array $controls, array $graph = array(), array $indexes = array(), ?array $caption_row = null ): array {
		$styles = array();
		foreach ( $caption_row ?? array() as $query => $row ) {
			$styles[ 'layout:quantity-row' . ( '' === $query ? '' : '@' . $query ) ] = $row;
		}
		$full = array(
			'width'      => '100%',
			'min-width'  => '0',
			'box-sizing' => 'border-box',
		);
		if ( isset( $controls['variation'] ) ) {
			foreach ( array( 'form', 'variation-table', 'variation-body', 'variation-row', 'variation-label', 'variation-value', 'variation-wrap' ) as $slot ) {
				$styles[ 'layout:' . $slot ] = array_merge( $full, array( 'display' => 'block' ) );
			}
			foreach ( array( 'variation-label', 'variation-value' ) as $slot ) {
				$styles[ 'layout:' . $slot ]['padding'] = '0';
			}
			$styles['layout:variation-select'] = $full;
		}
		if ( isset( $controls['submit'], $controls['quantity'] ) ) {
			$width    = self::absolute_length( $controls['submit']['width'] ?? '' );
			$quantity = $caption_row ? '' : self::absolute_length( $controls['quantity']['width'] ?? '' );
			$row      = array_merge(
				$full,
				array(
					'display'               => 'grid',
					'grid-template-columns' => $width ? 'minmax(0,1fr) minmax(0,' . $width . ')' : ( '' !== $quantity ? $quantity : 'auto' ) . ' minmax(0,1fr)',
				)
			);
			$gap      = self::length( $controls['submit']['column_gap'] ?? $controls['submit']['gap'] ?? '' );
			if ( '' !== $gap ) {
				$row['column-gap'] = $gap;
			}
			$fallback = $row;
			$fact     = self::purchase_row_fact( $graph, $indexes );
			if ( 'stacked' === ( $fact['flow'] ?? null ) ) {
				// Block flow gives each control its own line; the button keeps its captured width.
				$styles['layout:purchase-row'] = array_merge( $full, array( 'display' => 'block' ) );
				$styles['layout:simple-row']   = $styles['layout:purchase-row'];
				// The source's wrappers are gone, so each control takes the space they put around it.
				$box    = $caption_row ? 'layout:quantity-row' : 'layout:quantity-box';
				$margin = array( 'margin' => self::stacked_margin( $fact['items'][ $indexes['quantity'] ] ) );

				$styles['layout:quantity-box']    = array(
					'display' => 'flex',
					'margin'  => '0',
				);
				$styles[ $box ]                   = array_merge( $styles[ $box ], $margin );
				$styles['layout:purchase-button'] = array( 'margin' => self::stacked_margin( $fact['items'][ $indexes['submit'] ] ) );
				$slots                            = array(
					$box                     => $indexes['quantity'],
					'layout:purchase-button' => $indexes['submit'],
				);
				foreach ( $slots as $slot => $member ) {
					$patches = array();
					foreach ( $graph['variants'] ?? array() as $variant ) {
						$query = self::media_query( $variant['condition'] ?? null );
						if ( '' === $query || 'control_row_item' !== ( $variant['role'] ?? '' ) || ( $variant['index'] ?? null ) !== $fact['index'] || ( $variant['member_index'] ?? null ) !== $member || ! is_array( $variant['style_patch'] ?? null ) ) {
							continue;
						}
						$patch = array_intersect_key( $variant['style_patch'], array_flip( array( 'margin_top', 'margin_bottom' ) ) );
						if ( $patch ) {
							$patches[ $query ] = array_merge( $patches[ $query ] ?? array(), $patch );
						}
					}
					// The space another captured device gives a control the source shares between them.
					foreach ( $fact['devices'][ $member ] ?? array() as $device => $patch ) {
						if ( is_array( $patch ) && self::is_device( 'device:' . $device ) ) {
							$patches[ 'device:' . $device ] = $patch;
						}
					}
					foreach ( $patches as $query => $patch ) {
						$margins = array_filter(
							array(
								'margin-top'    => isset( $patch['margin_top'] ) ? self::block_margin( $patch['margin_top'] ) : '',
								'margin-bottom' => isset( $patch['margin_bottom'] ) ? self::block_margin( $patch['margin_bottom'] ) : '',
							),
							static fn( string $value ): bool => '' !== $value
						);

						$styles[ $slot . '@' . $query ] = array_merge( $styles[ $slot . '@' . $query ] ?? array(), $margins );
					}
				}
				return array_map( array( self::class, 'layout_declarations' ), $styles );
			}
			if ( $fact ) {
				$row = self::row_geometry( $fact, $fallback );
			}
			$styles['layout:purchase-row'] = $row;
			$styles['layout:simple-row']   = $row;
			if ( $fact ) {
				$conditions = array();
				foreach ( $graph['variants'] ?? array() as $variant ) {
					if ( ( $variant['index'] ?? null ) !== $fact['index'] || ! in_array( $variant['role'] ?? '', array( 'control_row', 'control_row_item' ), true ) ) {
						continue;
					}
					$query = self::media_query( $variant['condition'] ?? null );
					if ( '' === $query || ! is_array( $variant['style_patch'] ?? null ) ) {
						continue;
					}
					$conditions[ $query ] ??= $fact;
					if ( 'control_row' === $variant['role'] ) {
						$conditions[ $query ]['styles'] = array_merge( $conditions[ $query ]['styles'], $variant['style_patch'] );
					} elseif ( isset( $conditions[ $query ]['items'][ $variant['member_index'] ?? '' ] ) ) {
						$member                                   = $variant['member_index'];
						$conditions[ $query ]['items'][ $member ] = array_merge( $conditions[ $query ]['items'][ $member ], $variant['style_patch'] );
					}
				}
				foreach ( $conditions as $query => $conditional ) {
					foreach ( array( 'purchase-row', 'simple-row' ) as $slot ) {
						$styles[ 'layout:' . $slot . '@' . $query ] = self::row_geometry( $conditional, $fallback );
					}
				}
			}
			if ( array() === $caption_row ) {
				$styles['layout:quantity-caption'] = array( 'grid-column' => '1/-1' );
			}
			$styles['layout:quantity-box']    = array_merge( $caption_row ? array_diff_key( $full, array( 'width' => true ) ) : $full, array( 'margin' => '0' ) );
			$styles['layout:purchase-button'] = array_merge( $full, array( 'margin' => '0' ) );
		}
		return array_map( array( self::class, 'layout_declarations' ), $styles );
	}

	/** The block space a stacked control's source wrappers put around it. */
	private static function stacked_margin( array $item ): string {
		$top    = self::block_margin( $item['margin_top'] ?? '0' );
		$bottom = self::block_margin( $item['margin_bottom'] ?? '0' );
		return '0' === $top && '0' === $bottom ? '0' : $top . ' 0 ' . $bottom;
	}

	/** A captured block margin in pixels; anything else, including a negative one, is no space. */
	private static function block_margin( mixed $value ): string {
		$length = self::absolute_length( $value );
		return '' === $length || 0.0 === (float) $length ? '0' : $length;
	}

	/**
	 * Find the nearest shared horizontal row by positional control identity,
	 * never by source selector. Outer stacks also contain both controls, so the
	 * row with the fewest members wins and column rows never qualify.
	 */
	private static function purchase_row_fact( array $graph, array $indexes ): array {
		if ( ! isset( $indexes['quantity'], $indexes['submit'] ) ) {
			return array();
		}
		$nearest = array();
		foreach ( $graph['control_rows'] ?? array() as $row ) {
			if ( ! is_array( $row ) || ! is_int( $row['index'] ?? null ) || ! is_array( $row['styles'] ?? null ) || str_starts_with( (string) ( $row['styles']['flex_direction'] ?? '' ), 'column' ) ) {
				continue;
			}
			$items   = array();
			$devices = array();
			foreach ( $row['members'] ?? array() as $member ) {
				if ( is_int( $member['index'] ?? null ) && is_array( $member['styles'] ?? null ) ) {
					$items[ $member['index'] ] = $member['styles'];
					if ( is_array( $member['devices'] ?? null ) ) {
						$devices[ $member['index'] ] = $member['devices'];
					}
				}
			}
			if ( isset( $items[ $indexes['quantity'] ], $items[ $indexes['submit'] ] ) && ( ! $nearest || count( $items ) < count( $nearest['items'] ) ) ) {
				$nearest = array(
					'index'   => $row['index'],
					'styles'  => $row['styles'],
					'items'   => $items,
					'devices' => $devices,
					'order'   => array( $indexes['quantity'], $indexes['submit'] ),
					'flow'    => $row['flow'] ?? null,
				);
			}
		}
		return $nearest;
	}

	/** Closed media syntax shared by capture and receipt reconstruction. */
	private static function media_query( mixed $condition ): string {
		if ( ! is_array( $condition ) || array_diff( array_keys( $condition ), array( 'kind', 'query' ) ) || 'media' !== ( $condition['kind'] ?? '' ) || ! is_string( $condition['query'] ?? null ) ) {
			return '';
		}
		$feature = '\\((?:(?:min-|max-)?(?:width|height):\\s*\\d+(?:\\.\\d+)?(?:px|em|rem)|orientation:\\s*(?:portrait|landscape))\\)';
		return preg_match( '/^(?:(?:only )?(?:all|screen|print)(?: and ' . $feature . ')*|' . $feature . '(?: and ' . $feature . ')*)$/D', $condition['query'] ) ? $condition['query'] : '';
	}

	/** Map supported flex distributions; unsupported or wrapped rows retain the fallback. */
	private static function row_geometry( array $fact, array $fallback ): array {
		$row    = $fallback;
		$tracks = array();
		foreach ( $fact['order'] as $index ) {
			$item  = $fact['items'][ $index ];
			$grow  = $item['flex_grow'] ?? '';
			$basis = $item['flex_basis'] ?? '0';
			if ( ! is_string( $grow ) || ! preg_match( '/^(?:\\d+(?:\\.\\d+)?|\\.\\d+)$/D', $grow ) || (float) $grow <= 0 || ( '' === self::absolute_length( $basis ) && ! in_array( $basis, array( '0%', '0.0%' ), true ) ) ) {
				$tracks = array();
				break;
			}
			$tracks[] = 'minmax(' . ( in_array( $basis, array( '0%', '0.0%' ), true ) ? '0' : $basis ) . ',' . $grow . 'fr)';
		}
		if ( 2 === count( $tracks ) && 'wrap' !== ( $fact['styles']['flex_wrap'] ?? '' ) ) {
			$row['grid-template-columns'] = implode( ' ', $tracks );
		}
		$gap = self::absolute_length( $fact['styles']['column_gap'] ?? $fact['styles']['gap'] ?? '' );
		if ( '' !== $gap ) {
			$row['column-gap'] = $gap;
		}
		return $row;
	}

	/** Small layout-only vocabulary, also used to verify serialized receipts. */
	private static function layout_declarations( array $styles ): string {
		$css = '';
		foreach ( $styles as $property => $value ) {
			$allowed = array(
				'width'           => array( '100%', 'fit-content' ),
				'max-width'       => array( 'none' ),
				'min-width'       => array( '0', 'min(100%,20rem)' ),
				'flex-direction'  => array( 'row', 'row-reverse', 'column', 'column-reverse' ),
				'flex-wrap'       => array( 'nowrap', 'wrap', 'wrap-reverse' ),
				'flex-grow'       => array( '1' ),
				'align-items'     => array( 'normal', 'stretch', 'baseline', 'start', 'flex-start', 'center', 'end', 'flex-end' ),
				'justify-content' => array( 'normal', 'start', 'flex-start', 'center', 'end', 'flex-end', 'space-between', 'space-around', 'space-evenly' ),
				'box-sizing'      => array( 'border-box' ),
				'display'         => array( 'block', 'flex', 'grid' ),
				'padding'         => array( '0' ),
				'margin'          => array( '0' ),
				'overflow'        => array( 'visible' ),
				'grid-column'     => array( '1/-1' ),
			);
			$track   = 'grid-template-columns' === $property && self::is_track_list( $value );
			$gap     = in_array( $property, array( 'gap', 'column-gap' ), true ) && ( '' !== self::length( $value ) || ( '' !== $value && self::row_gap( $value ) === $value ) );
			$margin  = 'margin' === $property && is_string( $value ) && preg_match( '/^(\\S+) 0 (\\S+)$/D', $value, $sides ) && '' !== self::absolute_length( $sides[1] ) && '' !== self::absolute_length( $sides[2] );
			$margin  = $margin || ( in_array( $property, array( 'margin-top', 'margin-bottom' ), true ) && '' !== self::absolute_length( $value ) );
			if ( $track || $gap || $margin || in_array( $value, $allowed[ $property ] ?? array(), true ) ) {
				$css .= $property . ':' . $value . ' !important;';
			}
		}
		return $css;
	}

	/** Read serialized inline presentation, not source-platform selectors. */
	private static function inline_styles( string $html ): array {
		$styles = array();
		if ( preg_match( '/\bstyle=["\x27]([^"\x27]*)["\x27]/i', $html, $match ) ) {
			foreach ( explode( ';', html_entity_decode( $match[1], ENT_QUOTES, 'UTF-8' ) ) as $declaration ) {
				$pair = explode( ':', $declaration, 2 );
				if ( 2 === count( $pair ) ) {
					$styles[ trim( strtolower( $pair[0] ) ) ] = trim( $pair[1] );
				}
			}
		}
		return $styles;
	}

	/** Admit only captured lengths, never arbitrary CSS syntax. */
	private static function length( mixed $value ): string {
		return is_string( $value ) && preg_match( '/^(?:0|\d+(?:\.\d+)?(?:px|rem|em|%|vw|vh))$/D', $value ) ? $value : '';
	}

	/** Only captured pixel lengths are independent of the container and font. */
	private static function absolute_length( mixed $value ): string {
		return is_string( $value ) && preg_match( '/^(?:0|\d+(?:\.\d+)?px)$/D', $value ) ? $value : '';
	}

	/** Admit only positive numeric ratios, including the cascade's spaced form. */
	private static function aspect_ratio( mixed $value ): string {
		// A square ratio may be written as one number: `1` is `1/1`.
		if ( is_string( $value ) && preg_match( '/^\d+(?:\.\d+)?$/D', $value ) ) {
			$value .= '/1';
		}
		if ( ! is_string( $value ) || ! preg_match( '/^(\d+(?:\.\d+)?)\s*\/\s*(\d+(?:\.\d+)?)$/D', $value, $parts ) || (float) $parts[1] <= 0 || (float) $parts[2] <= 0 ) {
			return '';
		}
		return $value;
	}

	/** Capture image boxes and strip arrangement before the source subtree is deleted. */
	public static function gallery_attrs( array $node ): array {
		$attrs    = $node['attrs'] ?? array();
		$authored = str_ends_with( (string) ( $node['blockName'] ?? '' ), '/authored-carousel' );
		if ( $authored && ( self::aspect_ratio( $attrs['stageAspectRatio'] ?? '' ) || self::length( $attrs['thumbnailWidth'] ?? '' ) ) ) {
			return array(
				'main'         => array( 'aspectRatio' => self::aspect_ratio( $attrs['stageAspectRatio'] ?? '' ) ),
				'thumbnail'    => empty( $attrs['thumbnails'] ) ? array() : array( 'width' => self::length( $attrs['thumbnailWidth'] ?? '' ) ),
				'position'     => array(
					'left'   => 'left',
					'right'  => 'right',
					'top'    => 'above',
					'bottom' => 'below',
				)[ $attrs['thumbnailPosition'] ?? '' ] ?? 'below',
				'gap'          => self::length( $attrs['stageGap'] ?? '' ),
				'thumbnailGap' => self::length( $attrs['thumbnailGap'] ?? '' ),
			);
		}
		$boxes = array();
		$gaps  = array();
		$walk  = static function ( array $block ) use ( &$walk, &$boxes, &$gaps ): void {
			$start = count( $boxes );
			$html  = $block['innerHTML'] ?? '';
			preg_match_all( '/<img\b[^>]*>/i', $html, $images );
			foreach ( $images[0] as $image ) {
				$css = self::inline_styles( $image );
				$box = array();
				foreach ( array( 'width', 'height' ) as $dimension ) {
					$value = $css[ $dimension ] ?? $block['attrs']['style']['dimensions'][ $dimension ] ?? $block['attrs'][ $dimension ] ?? '';
					if ( '' === $value && preg_match( '/\b' . $dimension . '=["\x27](\d+(?:\.\d+)?)["\x27]/i', $image, $match ) ) {
						$value = $match[1] . 'px';
					}
					$box[ $dimension ] = self::length( is_numeric( $value ) ? $value . 'px' : $value );
				}
				$ratio = self::aspect_ratio( $css['aspect-ratio'] ?? $block['attrs']['style']['dimensions']['aspectRatio'] ?? '' );
				$fit   = $css['object-fit'] ?? $block['attrs']['style']['dimensions']['objectFit'] ?? '';
				if ( $ratio ) {
					$box['aspectRatio'] = $ratio;
				}
				if ( in_array( $fit, array( 'cover', 'contain' ), true ) ) {
					$box['objectFit'] = $fit;
				}
				if ( $ratio || ( str_ends_with( $box['width'], 'px' ) && str_ends_with( $box['height'], 'px' ) ) ) {
					$devices = self::device_boxes( $block );
					$boxes[] = $devices ? $box + array( 'devices' => $devices ) : $box;
				}
			}
			foreach ( $block['innerBlocks'] ?? array() as $child ) {
				$walk( $child );
			}
			$css = self::inline_styles( $html );
			$gap = self::length( $css['gap'] ?? $block['attrs']['style']['spacing']['blockGap'] ?? '' );
			if ( '' !== $gap && count( $boxes ) > $start ) {
				$gaps[] = array(
					'boxes' => array_slice( $boxes, $start ),
					'gap'   => $gap,
				);
			}
		};
		$walk( $node );
		if ( ! $boxes ) {
			return $authored ? array( 'authored' => true ) : array();
		}
		$first = $boxes[0];
		usort( $boxes, static fn( $a, $b ) => (float) $a['width'] <=> (float) $b['width'] );
		$main        = $boxes[ count( $boxes ) - 1 ];
		$thumb       = (float) $boxes[0]['width'] < (float) $main['width'] / 2 ? $boxes[0] : array();
		$root        = self::inline_styles( $node['innerHTML'] ?? '' );
		$direction   = $root['flex-direction'] ?? ( 'vertical' === ( $node['attrs']['layout']['orientation'] ?? '' ) ? 'column' : ( 'flex' === ( $node['attrs']['layout']['type'] ?? '' ) ? 'row' : '' ) );
		$thumb_first = $first === $thumb;
		if ( 'row-reverse' === $direction ) {
			$thumb_first = ! $thumb_first;
		}
		$thumbnail_gap = '';
		foreach ( $gaps as $group ) {
			if ( $thumb && count( $group['boxes'] ) > 1 && ! array_filter( $group['boxes'], static fn( $box ) => $box !== $thumb ) ) {
				$thumbnail_gap = $group['gap'];
				break;
			}
		}
		return array(
			'main'         => $main,
			'thumbnail'    => $thumb,
			'position'     => in_array( $direction, array( 'row', 'row-reverse' ), true ) ? ( $thumb_first ? 'left' : 'right' ) : 'below',
			'gap'          => self::length( $root['gap'] ?? $node['attrs']['style']['spacing']['blockGap'] ?? '' ),
			'thumbnailGap' => $thumbnail_gap,
		);
	}

	/**
	 * The boxes other captured devices give a photo the source shares between them.
	 *
	 * @param array $block Parsed image block.
	 * @return array<string, array{width: string, height: string}> Boxes by device.
	 */
	private static function device_boxes( array $block ): array {
		$evidence = $block['attrs']['metadata']['blocksEngineImageSelection']['deviceInline'] ?? '';
		$styles   = is_string( $evidence ) ? json_decode( $evidence, true ) : null;
		$boxes    = array();
		foreach ( is_array( $styles ) ? $styles : array() as $device => $style ) {
			$css = is_string( $style ) ? self::inline_styles( '<img style="' . htmlspecialchars( $style, ENT_QUOTES, 'UTF-8' ) . '">' ) : array();
			$box = array(
				'width'  => self::absolute_length( $css['width'] ?? '' ),
				'height' => self::absolute_length( $css['height'] ?? '' ),
			);
			if ( '' !== $box['width'] && '' !== $box['height'] && self::is_device( 'device:' . $device ) ) {
				$boxes[ $device ] = $box;
			}
		}
		return $boxes;
	}

	/** Whether a rule condition names a captured device rather than a media query. */
	private static function is_device( string $condition ): bool {
		return 1 === preg_match( '/^device:[a-z][a-z0-9_-]{0,63}$/D', $condition );
	}

	/** Gallery-only property allowlist; shared by capture and receipt validation. */
	private static function gallery_declarations( array $styles ): string {
		$css     = self::declarations( $styles );
		$allowed = array(
			'display'        => array( 'flex', 'none' ),
			'flex-direction' => array( 'row', 'column' ),
			'flex-shrink'    => array( '0' ),
			'flex'           => array( '1 1 0', '0 0 auto', '1 1 100%' ),
			'float'          => array( 'none' ),
			'order'          => array( '-1', '0' ),
			'object-fit'     => array( 'contain', 'cover' ),
			'flex-basis'     => array(),
			'gap'            => array(),
			'margin'         => array(),
			'aspect-ratio'   => array(),
		);
		foreach ( $allowed as $property => $values ) {
			$value  = $styles[ $property ] ?? '';
			$length = in_array( $property, array( 'flex-basis', 'gap', 'margin' ), true ) && '' !== self::length( $value );
			$ratio  = 'aspect-ratio' === $property && self::aspect_ratio( $value );
			if ( is_string( $value ) && ( $length || $ratio || in_array( $value, $values, true ) ) ) {
				$css .= $property . ':' . $value . ' !important;';
			}
		}
		return $css;
	}

	/** Project captured geometry onto the native Woo gallery, never frozen markup. */
	private static function gallery_rules( array $gallery ): array {
		$width  = self::length( $gallery['main']['width'] ?? '' );
		$height = self::length( $gallery['main']['height'] ?? '' );
		$ratio  = self::aspect_ratio( $gallery['main_aspect_ratio'] ?? $gallery['main']['aspectRatio'] ?? '' );
		$plan   = self::gallery_viewport_rules( $gallery, $ratio );
		// Preserve the source width cascade, but not its carousel-only layout.
		$wrapper = $gallery ? array(
			// Keep desktop widths; wrap before the summary becomes unreadable.
			// Capping the floor at 100% also permits narrow mobile containers.
			'layout:product-row'     => self::layout_declarations( array( 'flex-wrap' => 'wrap' ) ),
			'layout:product-summary' => self::layout_declarations( array(
				'min-width' => 'min(100%,20rem)',
				'flex-grow' => '1',
			) ),
			'layout:gallery-block'   => self::layout_declarations( array(
				'display'    => 'block',
				'max-width'  => 'none',
				'min-width'  => '0',
				'box-sizing' => 'border-box',
				'overflow'   => 'visible',
			) ),
		) : array();
		if ( ( ! $width || ! $height ) && ! $ratio ) {
			$styles = array(
				'width' => '100%',
				'float' => 'none',
			);
			if ( true === ( $gallery['reset_outer_margin'] ?? false ) ) {
				$styles['margin'] = '0';
			}
			return $wrapper ? array_merge( $wrapper, array( 'gallery' => self::gallery_declarations( $styles ) ), $plan ) : array();
		}
		$side   = in_array( $gallery['position'] ?? '', array( 'left', 'right' ), true );
		$styles = array(
			'gallery'  => array(
				'width'          => '100%',
				'display'        => 'flex',
				'flex-direction' => $side ? 'row' : 'column',
				'float'          => 'none',
				'gap'            => self::length( $gallery['gap'] ?? '' ),
			),
			'viewport' => array(
				'width'      => $width,
				'height'     => $height,
				'max_width'  => '100%',
				'flex-basis' => $side ? $width : '',
			),
			'image'    => array(
				'width'      => '100%',
				'height'     => $height,
				'object-fit' => 'contain',
			),
		);
		if ( $ratio ) {
			$styles['viewport']              = array(
				'width'        => $side ? 'auto' : '100%',
				'flex'         => $side ? '1 1 0' : '0 0 auto',
				'min-width'    => '0',
				'aspect-ratio' => $ratio,
			);
			$styles['image']['height']       = '100%';
			$styles['image']['aspect-ratio'] = $ratio;
			$styles['image']['object-fit']   = 'cover';
		}
		if ( in_array( $gallery['main']['objectFit'] ?? '', array( 'cover', 'contain' ), true ) ) {
			$styles['image']['object-fit'] = $gallery['main']['objectFit'];
		}
		$thumb_w = self::length( $gallery['thumbnail']['width'] ?? '' );
		$thumb_h = self::length( $gallery['thumbnail']['height'] ?? '' );
		if ( $thumb_w && ( $thumb_h || $ratio ) ) {
			$styles['thumbs'] = array(
				'padding'        => '0',
				'display'        => 'flex',
				'flex-direction' => $side ? 'column' : 'row',
				'flex-shrink'    => '0',
				'gap'            => self::length( $gallery['thumbnailGap'] ?? '' ),
				'order'          => in_array( $gallery['position'] ?? '', array( 'left', 'above' ), true ) ? '-1' : '0',
				'margin'         => '0',
			);
			$styles['thumb']  = array(
				'width'  => $thumb_w,
				'height' => $thumb_h,
				'float'  => 'none',
				'margin' => '0',
			);
			if ( ! $thumb_h ) {
				$styles['thumb']['aspect-ratio'] = $ratio;
				$styles['thumb']['flex-shrink']  = '0';
				if ( $side ) {
					$styles['thumbs']['width'] = $thumb_w;
				}
			}
			$styles['thumbimg'] = array(
				'width'      => '100%',
				'height'     => '100%',
				'object-fit' => 'contain',
			);
		}
		if ( true === ( $gallery['reset_outer_margin'] ?? false ) ) {
			$styles['gallery']['margin'] = '0';
		}
		foreach ( $ratio ? array() : ( $gallery['main']['devices'] ?? array() ) as $device => $box ) {
			$styles[ 'viewport@device:' . $device ] = array(
				'width'      => $box['width'],
				'height'     => $box['height'],
				'max_width'  => '100%',
				'flex-basis' => $side ? $box['width'] : '',
			);
			$styles[ 'image@device:' . $device ]    = array( 'height' => $box['height'] );
		}
		return array_merge( $wrapper, array_map( array( self::class, 'gallery_declarations' ), $styles ), $plan );
	}

	/** Translate the declared thumbnail breakpoint, not the source stylesheet. */
	private static function gallery_viewport_rules( array $gallery, string $ratio ): array {
		$query = $gallery['thumbnail_hide_query'] ?? '';
		if ( ! is_string( $query ) || ! preg_match( '/^\(max-width: \d+(?:\.\d+)?px\)$/D', $query ) ) {
			return array();
		}
		return array(
			'thumbs@' . $query   => self::gallery_declarations( array( 'display' => 'none' ) ),
			'viewport@' . $query => self::gallery_declarations( array(
				'width'        => '100%',
				'height'       => 'auto',
				'min-width'    => '0',
				'flex'         => '1 1 100%',
				'aspect-ratio' => $ratio,
			) ),
		);
	}

	/** Consume the producer's block-style presentation as well as graph facts. */
	private static function block_styles( array $style ): array {
		$styles = array();
		$groups = array(
			'color'      => array(
				'text'       => 'color',
				'background' => 'background_color',
			),
			'typography' => array(
				'fontSize'      => 'font_size',
				'fontFamily'    => 'font_family',
				'fontWeight'    => 'font_weight',
				'fontStyle'     => 'font_style',
				'lineHeight'    => 'line_height',
				'letterSpacing' => 'letter_spacing',
				'textTransform' => 'text_transform',
			),
			'border'     => array(
				'color'  => 'border_color',
				'width'  => 'border_width',
				'style'  => 'border_style',
				'radius' => 'border_radius',
			),
			'dimensions' => array(
				'width'     => 'width',
				'height'    => 'height',
				'minHeight' => 'min_height',
			),
		);
		foreach ( $groups as $group => $properties ) {
			foreach ( $properties as $key => $property ) {
				if ( isset( $style[ $group ][ $key ] ) && is_string( $style[ $group ][ $key ] ) ) {
					$styles[ $property ] = $style[ $group ][ $key ];
				}
			}
		}
		foreach ( array( 'top', 'right', 'bottom', 'left' ) as $side ) {
			if ( isset( $style['spacing']['padding'][ $side ] ) ) {
				$styles[ 'padding_' . $side ] = $style['spacing']['padding'][ $side ];
			}
		}
		return $styles;
	}

	/** Allowlisted computed CSS, with values unable to escape a declaration. */
	private static function declarations( array $styles ): string {
		$properties = array( 'width', 'height', 'min_width', 'max_width', 'min_height', 'max_height', 'box_sizing', 'border', 'border_width', 'border_style', 'border_color', 'border_radius', 'background', 'background_color', 'background_image', 'background_position', 'background_repeat', 'background_size', 'color', 'font_family', 'font_size', 'font_weight', 'font_style', 'line_height', 'letter_spacing', 'text_transform', 'text_align', 'padding', 'padding_top', 'padding_right', 'padding_bottom', 'padding_left', 'padding_inline', 'padding_block', 'padding_inline_start', 'padding_inline_end', 'padding_block_start', 'padding_block_end', 'box_shadow' );
		foreach ( array( 'top', 'right', 'bottom', 'left' ) as $side ) {
			foreach ( array( 'width', 'style', 'color' ) as $part ) {
				$properties[] = 'border_' . $side . '_' . $part;
			}
		}
		foreach ( array( 'top_left', 'top_right', 'bottom_left', 'bottom_right' ) as $corner ) {
			$properties[] = 'border_' . $corner . '_radius';
		}
		$css = '';
		foreach ( $properties as $property ) {
			$value = $styles[ $property ] ?? $styles[ str_replace( '_', '-', $property ) ] ?? null;
			// Only site-root asset paths may paint; the theme asset map rewrites them.
			$probe = is_string( $value ) ? (string) preg_replace( '#url\(/(?!/)(?:(?!\.\.)[A-Za-z0-9_./-])+\)#', '', $value ) : '';
			if ( ! is_string( $value ) || '' === trim( $value ) || preg_match( '/[;{}<>\\\\]|\/\*|url\s*\(|expression\s*\(|@/i', $probe ) ) {
				continue;
			}
			$css .= str_replace( '_', '-', $property ) . ':' . trim( $value ) . ' !important;';
		}
		return $css;
	}

	/** Stored wording is canonical plain text, never HTML or executable syntax. */
	public static function validate_wording( mixed $wording ): ?array {
		if ( ! is_array( $wording ) ) {
			return null;
		}
		foreach ( $wording as $attribute => $row ) {
			if ( ! is_string( $attribute ) || ! preg_match( '/^[a-z0-9_%\-]+$/D', $attribute ) || ! is_array( $row ) || ! $row ) {
				return null;
			}
			foreach ( $row as $key => $text ) {
				if ( ! in_array( $key, array( 'label', 'placeholder' ), true ) || ! is_string( $text ) || '' === $text || trim( $text ) !== $text || preg_match( '/[<>\x00-\x1f\x7f]|\s{2,}/u', $text ) || html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) !== $text ) {
					return null;
				}
			}
		}
		return $wording;
	}

	/** Rebuild a structured artifact before allowing stylesheet publication. */
	public static function validate_overlay( mixed $overlay ): ?array {
		if ( ! is_array( $overlay ) || 'static-site-importer/product-presentation/v1' !== ( $overlay['schema'] ?? '' ) || ! is_array( $overlay['rules'] ?? null ) ) {
			return null;
		}
		if ( isset( $overlay['context_css'] ) ) {
			$expected = self::gallery_width_reset();
			return $expected === $overlay ? $expected : null;
		}
		$controls = array();
		$gallery  = array();
		$layout   = array();
		$frames   = array();
		foreach ( $overlay['rules'] as $slot => $css ) {
			list( $base_slot, $media ) = array_pad( explode( '@', $slot, 2 ), 2, '' );
			$is_conditional            = 'pinned' === $base_slot || ( '' !== $media && 1 === preg_match( '/^(?:variation:\d+|quantity|quantity-frame|quantity-caption|submit|submit-layer)$/D', $base_slot ) );
			$is_gallery                = in_array( $base_slot, array( 'gallery', 'viewport', 'image', 'thumbs', 'thumb', 'thumbimg' ), true );
			$is_device                 = self::is_device( $media ) && in_array( $base_slot, array( 'viewport', 'image', 'layout:quantity-row', 'layout:quantity-box', 'layout:purchase-button' ), true );
			if ( '' !== $media && ! $is_device && ( ! ( $is_gallery || $is_conditional || in_array( $base_slot, array( 'layout:purchase-row', 'layout:simple-row', 'layout:quantity-row', 'layout:quantity-box', 'layout:purchase-button' ), true ) ) || '' === self::media_query(
				array(
					'kind'  => 'media',
					'query' => $media,
				)
			) ) ) {
				return null;
			}
			if ( in_array( $slot, array( 'submit-row', 'submit-before', 'submit-after', 'quantity-icons', 'minus-icon', 'plus-icon' ), true ) ) {
				$icon = is_string( $css ) ? self::validated_icon( $slot, $css ) : null;
				if ( null === $icon ) {
					return null;
				}
				$frames[ $slot ] = $icon;
				continue;
			}
			$is_layout = str_starts_with( $slot, 'layout:' ) && isset( self::LAYOUT_SELECTORS[ substr( $base_slot, 7 ) ] );
			if ( ! is_string( $css ) || ( ! $is_gallery && ! $is_layout && ! $is_conditional && ! preg_match( '/^(?:variation:\d+|quantity|quantity-frame|quantity-button|quantity-minus|quantity-plus|quantity-limit|quantity-stop|quantity-caption|submit|submit-host|submit-layer)$/D', $slot ) ) ) {
				return null;
			}
			$styles = array();
			foreach ( explode( ';', $css ) as $declaration ) {
				if ( '' === $declaration ) {
					continue;
				}
				$pair = explode( ':', $declaration, 2 );
				if ( 2 !== count( $pair ) || ! str_ends_with( $pair[1], ' !important' ) ) {
					return null;
				}
				$styles[ $pair[0] ] = substr( $pair[1], 0, -11 );
			}
			if ( 'pinned' === $base_slot ) {
				$frames[ $slot ] = self::pinned_declarations( $styles, '' === $media );
				continue;
			}
			if ( $is_conditional ) {
				$styles          = array_combine( array_map( static fn( $key ) => str_replace( '-', '_', $key ), array_keys( $styles ) ), $styles );
				$frames[ $slot ] = 'submit-layer' === $base_slot ? self::layer_paint( $styles ) : ( 'quantity-frame' === $base_slot ? self::frame_declarations( $styles ) : ( 'quantity-caption' === $base_slot ? self::caption_declarations( $styles ) : self::declarations( $styles ) ) );
				continue;
			}
			if ( 'quantity-frame' === $slot ) {
				$frames[ $slot ] = self::frame_declarations( $styles );
				continue;
			}
			if ( 'quantity-caption' === $slot ) {
				$frames[ $slot ] = self::caption_declarations( $styles );
				continue;
			}
			if ( 'quantity-button' === $slot ) {
				$frames[ $slot ] = self::button_declarations( $styles );
				continue;
			}
			if ( in_array( $slot, array( 'quantity-minus', 'quantity-plus', 'quantity-limit' ), true ) ) {
				$frames[ $slot ] = self::flank_declarations( $styles );
				continue;
			}
			if ( 'quantity-stop' === $slot ) {
				$frames[ $slot ] = self::STOP_AT_LIMIT;
				continue;
			}
			if ( 'submit-host' === $slot ) {
				$frames[ $slot ] = self::host_declarations();
				continue;
			}
			if ( 'submit-layer' === $slot ) {
				$frames[ $slot ] = self::layer_declarations( array_combine( array_map( static fn( $key ) => str_replace( '-', '_', $key ), array_keys( $styles ) ), $styles ) );
				continue;
			}
			if ( $is_layout ) {
				$layout[ $slot ] = self::layout_declarations( $styles );
				continue;
			}
			if ( $is_gallery ) {
				$gallery[ $slot ] = self::gallery_declarations( $styles );
				continue;
			}
			$controls[] = array(
				'tag'    => str_starts_with( $slot, 'variation:' ) ? 'select' : 'input',
				'type'   => 'quantity' === $slot ? 'number' : 'submit',
				'styles' => $styles,
			);
		}
		$expected  = self::capture( array( 'controls' => $controls ) );
		$rules     = array_filter( $expected['rules'] ?? array(), static fn( $slot ) => ! str_starts_with( $slot, 'layout:' ), ARRAY_FILTER_USE_KEY );
		$canonical = array_merge( $rules, $layout, $frames, $gallery );
		// Slot order is part of the artifact hash: rebuild in the receipt's own
		// order (capture() puts gallery wrapper layout after stepper frames).
		$ordered = array_intersect_key( $overlay['rules'], $canonical );
		if ( count( $ordered ) !== count( $canonical ) ) {
			return null;
		}
		$expected = self::artifact( array_replace( $ordered, $canonical ) );
		if ( array_key_exists( 'variation_wording', $overlay ) ) {
			$wording = self::validate_wording( $overlay['variation_wording'] );
			if ( ! $wording ) {
				return null;
			}
			$expected                      = $expected ? $expected : self::artifact( array(), true );
			$expected['variation_wording'] = $wording;
		}
		if ( array_key_exists( 'purchase_wording', $overlay ) ) {
			$wording = self::validate_wording( $overlay['purchase_wording'] );
			if ( ! $wording || array_diff_key( $wording, array_flip( array( 'quantity', 'submit' ) ) ) || array_filter( $wording, static fn( array $row ): bool => array( 'label' ) !== array_keys( $row ) ) ) {
				return null;
			}
			$expected                     = $expected ? $expected : self::artifact( array(), true );
			$expected['purchase_wording'] = $wording;
		}
		return $expected === $overlay ? $expected : null;
	}
}
