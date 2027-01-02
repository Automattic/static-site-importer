<?php
/**
 * Jetpack form presentation destinations and editor surface.
 *
 * @package StaticSiteImporter
 */

defined( 'ABSPATH' ) || exit;

final class Static_Site_Importer_Jetpack_Form_Descriptor {

	/** A wrapped control's placement in its source container, which its field wrapper takes. */
	private const FIELD_WRAPPER_ITEM_PROPERTIES = array( 'align_self', 'justify_self', 'order', 'flex', 'flex_basis', 'flex_grow', 'grid_column', 'grid_row', 'grid_area' );

	/**
	 * Editor `::placeholder` resets: Jetpack's editor placeholder styles yield to
	 * the browser default under the authored control chrome.
	 */
	/** Paint-visibility facts the producer reports on a label or required-marker role. */
	private const LABEL_PAINT_PROPERTIES = array( 'opacity', 'visibility' );

	private const EDITOR_PLACEHOLDER_RESETS = array(
		'color'   => 'revert-layer',
		'opacity' => 'revert-layer',
	);

	/**
	 * Jetpack owns this composite's rendered roles. Captured input presentation
	 * belongs to its value input; the additional provider shell is structural.
	 * Prefix chrome between a reconstructed source flex parent and the trigger
	 * stretches and centres so the trigger keeps the source inner offset.
	 *
	 * Each part declares its own editor realisation (see
	 * `editor_surface_table()`). The editor renders the composite as one
	 * control node, the primary box, so the structural shell, carrier, and
	 * prefix are front-end-only: their resets would otherwise collapse
	 * that box.
	 */
	private static function phone_presentation_destinations( string $scope, int $index ): array {
		return array(
			array(
				'part'       => 'phone_shell',
				'role'       => 'control',
				'class'      => Static_Site_Importer_Form_Presentation_Descriptor::presentation_destination_class( $scope, $index, 'shell' ),
				'selector'   => '.' . $scope . ' .' . Static_Site_Importer_Form_Presentation_Descriptor::presentation_destination_class( $scope, $index, 'shell' ),
				// The country trigger inherits the shell's text (`font:inherit`,
				// `color:inherit`), so the shell carries the control's text paint:
				// the trigger states the selector at the field's own size and colour.
				'properties' => array( 'color', 'font_family', 'font_size', 'font_style', 'font_weight' ),
				'resets'     => array(
					'padding'     => '0',
					'border'      => '0',
					'background'  => 'transparent',
					'text-indent' => '0',
					'gap'         => '0',
					// Inside a control box (a flex frame) the shell fills the frame
					// as the source's trigger and input did together.
					'flex'        => '1 1 auto',
					'min-width'   => '0',
				),
				'priority'   => 'important',
				'editor'     => array( 'drop' => true ),
			),
			array(
				'part'       => 'phone_primary',
				'role'       => 'control',
				'class'      => Static_Site_Importer_Form_Presentation_Descriptor::presentation_destination_class( $scope, $index, 'primary' ),
				'selector'   => '.' . $scope . ' .' . Static_Site_Importer_Form_Presentation_Descriptor::presentation_destination_class( $scope, $index, 'primary' ),
				'properties' => array_keys( Static_Site_Importer_Form_Presentation_Overlay::presentation_property_keys() ),
				'resets'     => array(
					'font-family' => 'revert',
					'line-height' => 'revert',
					'padding'     => 'revert',
					'border'      => 'revert',
					// Without a stated colour the number takes the shell's, which
					// is where Jetpack renders the phone input's colour setting.
					'color'       => 'inherit',
				),
				'priority'   => 'important',
				'editor'     => array(),
			),
			array(
				'part'       => 'phone_carrier',
				'role'       => 'control',
				'class'      => Static_Site_Importer_Form_Presentation_Descriptor::presentation_destination_class( $scope, $index, 'carrier' ),
				'selector'   => '.' . $scope . ' .' . Static_Site_Importer_Form_Presentation_Descriptor::presentation_destination_class( $scope, $index, 'carrier' ),
				'properties' => array(),
				'resets'     => array(
					'flex'      => '1 1 0',
					'min-width' => '0',
				),
				'priority'   => 'important',
				'editor'     => array( 'drop' => true ),
			),
			array(
				'part'       => 'phone_prefix',
				'role'       => 'control',
				'class'      => Static_Site_Importer_Form_Presentation_Descriptor::presentation_destination_class( $scope, $index, 'prefix' ),
				'selector'   => '.' . $scope . ' .' . Static_Site_Importer_Form_Presentation_Descriptor::presentation_destination_class( $scope, $index, 'prefix' ),
				'properties' => array(),
				'resets'     => array(
					'display'     => 'flex',
					'align-items' => 'center',
					// Fill the shell whether or not it states a height: a percentage
					// of an auto height resolves to auto and also stops stretching.
					'align-self'  => 'stretch',
					'height'      => 'auto',
					// The trigger states the field's text paint (the shell's), not
					// a prefix colour the source element's class rule names.
					'color'       => 'inherit',
				),
				'priority'   => 'important',
				'editor'     => array( 'drop' => true ),
			),
		);
	}

	/**
	 * The provider field wrapper, the item of the source container.
	 *
	 * @return array<string,mixed>
	 */
	private static function field_wrapper_item_destination( string $scope, int $index, string $type ): array {
		return array(
			'part'       => 'select' === $type ? 'select_wrapper_item' : 'field_wrapper_item',
			'role'       => 'control',
			// The provider renders the field block's class on the wrapper with a `-wrap` suffix.
			'selector'   => '.' . $scope . ' .' . Static_Site_Importer_Form_Presentation::layout_node_class( $scope, 'control-' . $index ) . '-wrap',
			'properties' => self::FIELD_WRAPPER_ITEM_PROPERTIES,
			'resets'     => array( 'width' => 'auto' ),
		);
	}

	/** The declared part of a non-phone control's own (inner) destination. */
	private static function control_part( string $type ): string {
		return match ( $type ) {
			'submit', 'button' => 'submit_link',
			'select'   => 'select_control',
			'checkbox' => 'checkbox_control',
			default    => 'control',
		};
	}

	/**
	 * @param array<int,string> $row_carried_label_margins Label margin properties the rebuilt source row already supplies.
	 * @param string            $caption_display           How a wrapping source label's text sits beside its control: `inline`, `inline-block` or `block`.
	 * @param string            $source_tag                Tag of the source control: a link that submits has no browser button look to restore.
	 * @param string            $link_margin_block         Block margins of the rendered submit link: negative where the source link's padding added no height.
	 * @param bool              $inline_label_line         Whether the source label is inline text on a line of its own.
	 */
	public static function presentation_descriptor( string $scope, int $index, string $type, array $roles, bool $has_caption = false, bool $choice_box = false, bool $wrapping_label = false, array $row_carried_label_margins = array(), string $caption_display = 'inline', string $source_tag = '', string $link_margin_block = '0', bool $inline_label_line = false ): array {
		$control_class      = isset( $roles['control'] ) ? Static_Site_Importer_Form_Presentation_Descriptor::presentation_node_class( $scope, $index, 'control' ) : '';
		$label_class        = isset( $roles['label'] ) || isset( $roles['required_marker'] ) ? Static_Site_Importer_Form_Presentation_Descriptor::presentation_node_class( $scope, $index, 'label' ) : '';
		$phone_destinations = array();
		$destinations       = array();
		// Every source <button> becomes a core/button, whose wrapper and link
		// split the one source element; a native type=button is no different.
		$core_button = in_array( $type, array( 'submit', 'button' ), true );

		if ( '' !== $control_class ) {
			if ( in_array( $type, array( 'phone', 'tel' ), true ) ) {
				$phone_destinations = self::phone_presentation_destinations( $scope, $index );
				$destinations       = array_merge( $phone_destinations, array( self::field_wrapper_item_destination( $scope, $index, $type ) ) );
			} else {
				$properties   = array_keys( $core_button ? Static_Site_Importer_Form_Presentation_Overlay::positioned_control_presentation_property_keys() : Static_Site_Importer_Form_Presentation_Overlay::presentation_property_keys() );
				$inner_suffix = $core_button ? ' > .wp-block-button__link' : ( 'select' === $type ? ' select' : '' );
				if ( '' !== $inner_suffix ) {
					// The wrapper is the item of the source container, so the
					// control's own placement in that container belongs on it.
					$wrapper_properties = array( 'display', 'width', 'min_width', 'max_width', 'align_self', 'justify_self', 'order', 'flex', 'flex_basis', 'flex_grow' );
					if ( $core_button ) {
						// Gutenberg's `is-layout-flex > * { margin:0 }` zeros a submit
						// wrapper's authored class margin. Carry vertical spacing onto
						// that wrapper through the overlay so it outranks the layout
						// reset, and keep it off the inner link (which is also zeroed).
						$wrapper_properties = array_merge(
							$wrapper_properties,
							Static_Site_Importer_Form_Presentation::MARGIN_FACTS
						);
					}
					$wrapper = array(
						'part'       => 'select' === $type ? 'select_wrapper' : 'submit_wrapper',
						'role'       => 'control',
						'selector'   => '.' . $scope . ' .' . $control_class,
						// A nested native control's wrapper shrink-wraps unless source
						// display, width, and min-width reach it. The authored box belongs
						// on the inner control, the same way submit facts reach the link.
						'properties' => $wrapper_properties,
					);
					if ( 'select' === $type ) {
						// Jetpack parks input className on the select wrapper and paints
						// that wrapper as a second box. Neutralize it so only the inner
						// control carries the authored margin, padding, border, and
						// background.
						// The editor's single dropdown toggle is both boxes, so these
						// resets are front-end-only there.
						$wrapper['resets']   = array(
							'margin'     => '0',
							'padding'    => '0',
							'border'     => '0',
							'background' => 'transparent',
						);
						$wrapper['priority'] = 'important';
						$wrapper['editor']   = array(
							'unset_resets' => array_keys( $wrapper['resets'] ),
							'placeholder'  => self::EDITOR_PLACEHOLDER_RESETS,
						);
					}
					$destinations[] = $wrapper;
					$properties     = array_values( array_diff( $properties, $wrapper_properties ) );
					if ( $core_button ) {
						// The link is the source button's inner box, so the button's own
						// display fact reaches it too, beside the justify-content and
						// align-items facts it already carries. The compiler blockifies it
						// to the link's inner display type; the wrapper keeps the item
						// placement display it holds above.
						$properties[] = 'display';
					}
				}
				$destination = array(
					'part'       => self::control_part( $type ),
					'role'       => 'control',
					'selector'   => '.' . $scope . ( 'checkbox' === $type ? ' input.' : ' .' ) . $control_class . $inner_suffix,
					'properties' => $properties,
					// Every native control, the submit `<button>` included, takes its
					// font family, line-height, padding and border from the browser
					// control default unless the source authors them (a reset's
					// `font: inherit`), which the destination carries after this
					// reset. Reverting releases the provider and theme control
					// typography and box to that default.
					'resets'     => array_merge(
						array(
							'font-family' => 'revert',
							'line-height' => 'revert',
							'padding'     => 'revert',
							'border'      => 'revert',
						),
						// Core lets a button link break inside a word, below the
						// width a source `<button>` keeps for its caption.
						// The link is also painted as `wp-element-button`, so the
						// theme's button element default (projected from the site's
						// dominant link buttons) reaches the size, weight, tracking,
						// case and corners the source button never authored. Revert
						// releases them to the `<button>` control default the source
						// rendered; an authored declaration replaces its reset.
						$core_button ? array(
							'min-height'     => '0',
							'word-break'     => 'normal',
							'font-size'      => 'revert',
							'font-weight'    => 'revert',
							'letter-spacing' => 'revert',
							'text-transform' => 'revert',
							'border-radius'  => 'revert',
						) : array(),
						'checkbox' === $type ? array(
							'min-width' => '0',
							'padding'   => '0',
							// Jetpack zeroes the checkbox's default margin.
							'margin'    => 'revert',
						) : array(),
						// Jetpack renders the native control with `appearance: none`,
						// which removes the platform chevron the authored select had.
						// Reverting to `auto` restores it alongside the authored
						// padding and border this destination already carries.
						'select' === $type ? array( 'appearance' => 'auto' ) : array()
					),
				);
				if ( $core_button && ! in_array( $source_tag, array( '', 'button', 'input' ), true ) ) {
					// A link (or other element) that submits is drawn by its author's
					// rules alone: no browser button font, padding, border or corners.
					// Both surfaces state that, so the editor needs no stand-in.
					$destination['part']   = 'submit_element';
					$destination['resets'] = array_merge(
						$destination['resets'],
						array_fill_keys( array( 'font-family', 'line-height', 'font-size', 'font-weight', 'letter-spacing', 'text-transform' ), 'inherit' ),
						array_fill_keys( array( 'padding', 'border', 'border-radius' ), '0' )
					);
				}
				if ( 'select' === $type ) {
					// Jetpack forces `border:0!important` on the nested `<select>`.
					$destination['priority'] = 'important';
					$destination['dropdown'] = true;
					// The editor's dropdown chrome is its toggle, the select wrapper
					// itself, which keeps its own chevron unless the source paints
					// an arrow: the nested-select suffix and the `appearance` reset
					// are front-end-only. A `<select>` with its native look
					// keeps a normal line height whatever the author states
					// (`font: inherit` included); the toggle is not a select, so it
					// is told so after the source facts.
					$destination['editor'] = array(
						'retarget'     => array( $inner_suffix, '' ),
						'unset_resets' => array( 'appearance' ),
						'placeholder'  => self::EDITOR_PLACEHOLDER_RESETS,
					);
					if ( ! isset( $roles['no_native_appearance'] ) ) {
						$destination['editor']['forced'] = array( 'line-height' => 'normal' );
					}
				}
				// Jetpack renders a text-like control inside its field wrapper,
				// which stands where the source control stood. The wrapper is the
				// item of the source container, so the control's placement there
				// belongs on it; otherwise the wrapper keeps Jetpack's full-row
				// `flex: 1 1 100%` and `width: 100%`, and pushes its siblings to
				// the row's end. An auto width fills a block or grid line as that
				// percentage did, and sizes a flex item to its control.
				$field_wrapper = in_array( $destination['part'], array( 'control', 'select_control' ), true );
				if ( $field_wrapper ) {
					$destination['properties'] = array_values( array_diff( $properties, self::FIELD_WRAPPER_ITEM_PROPERTIES ) );
				}
				$destinations[] = $destination;
				if ( $field_wrapper ) {
					$destinations[] = self::field_wrapper_item_destination( $scope, $index, $type );
				}
				if ( $core_button && $has_caption ) {
					// The caption span keeps its source classes, so a source rule
					// that paints the label (Wix's `.mu5PoX .OR4Nv8{color:rgb(var(--txt))}`)
					// still matches it, but the wrapper that defined its variables is
					// gone. Restate the captured text colour with the typography so the
					// label shows the button's own colour, not a fallback.
					$caption        = array( 'color', 'font', 'font_family', 'font_size', 'font_style', 'font_variant', 'font_weight', 'line_height', 'letter_spacing', 'text_transform' );
					$destinations[] = array(
						'part'       => 'submit_caption',
						'role'       => 'control',
						'selector'   => '.' . $scope . ' .' . $control_class . ' > .wp-block-button__link > span',
						'properties' => $caption,
					);
				}
				if ( $core_button ) {
					// A submit control sits as a bare direct child of its source
					// container, unlike every other field, which is wrapped in its own
					// box. A sibling-stacking utility (Tailwind's `space-y-*`) that
					// matches direct children therefore captures a real vertical margin
					// fact against the button itself. The provider's own field gap
					// already reproduces that inter-sibling spacing structurally (the
					// layout graph's own `margin-block-start` reset on this same node
					// already neutralizes the layout-level half of that gap); carrying
					// the captured vertical margin onto the rendered link as well would
					// double it a second time inside the button's own wrapper. The
					// margin properties stay listed above so a captured fact is still
					// represented (not a receipt loss); this unconditional, later,
					// `!important` reset is what actually wins the cascade. It resets
					// the block axis only: an authored inline margin (a newsletter
					// row's `margin-left: 10px` between the email field and its
					// submit) is the row's own spacing, which nothing else carries.
					// An inline source link's vertical padding added no height to its
					// line; the margin then takes that padding back out of the row.
					$destinations[] = array(
						'part'       => 'submit_link_margin_reset',
						'role'       => 'control',
						'selector'   => '.' . $scope . ' .' . $control_class . ' > .wp-block-button__link',
						'properties' => array(),
						'resets'     => array(
							'margin-block' => $link_margin_block,
						),
						'priority'   => 'important',
					);
					// Jetpack floors the submit's `.wp-block-button` wrapper and its link
					// at `min-height: var(--jetpack--contact-form--input-height)`, which
					// its view script sets to the runtime input height. The source button
					// had no such floor, and its captured box height belongs to the
					// link, so the wrapper floor could outgrow it. Releasing the variable here
					// rather than `min-height` itself leaves any authored minimum on the
					// wrapper or the link in charge.
					$destinations[] = array(
						'part'       => 'submit_input_height_reset',
						'role'       => 'control',
						'selector'   => '.' . $scope . ' .' . $control_class,
						'properties' => array(),
						'resets'     => array(
							'--jetpack--contact-form--input-height' => 'auto',
						),
					);
				}
			}
		}
		if ( isset( $roles['control_container'] ) ) {
			$destinations[] = array(
				'part'       => 'control_container',
				'role'       => 'control_container',
				// The source chrome owns the provider field wrapper, not its nested input.
				// The layout hook is placed on that wrapper for every Jetpack field type.
				'selector'   => '.' . $scope . ' .' . Static_Site_Importer_Form_Presentation::layout_node_class( $scope, ( 'submit' === $type ? 'submit-' : 'control-' ) . $index ),
				'properties' => array( 'background', 'background_color', 'border', 'border_color', 'border_style', 'border_width', 'border_top_color', 'border_right_color', 'border_bottom_color', 'border_left_color', 'border_top_style', 'border_right_style', 'border_bottom_style', 'border_left_style', 'border_top_width', 'border_right_width', 'border_bottom_width', 'border_left_width', 'border_radius', 'border_top_left_radius', 'border_top_right_radius', 'border_bottom_right_radius', 'border_bottom_left_radius' ),
			);
		}
		if ( isset( $roles['label'] ) ) {
			$text_properties = array( 'color', 'font', 'font_family', 'font_size', 'font_style', 'font_variant', 'font_weight', 'letter_spacing', 'line_height', 'text_align', 'text_decoration', 'text_transform' );
			if ( $choice_box && $wrapping_label ) {
				// The source label aligns its checkbox and text as one line, so the
				// alignment belongs on the choice box; the text inherits it.
				$text_properties = array_values( array_diff( $text_properties, array( 'text_align' ) ) );
			}
			$destinations[] = array(
				'part'       => $choice_box ? 'choice_label' : 'label',
				'role'       => 'label',
				'selector'   => '.' . $scope . ' .' . $label_class . ( $choice_box ? ' > label' : '' ),
				'properties' => $choice_box ? $text_properties : array_keys( Static_Site_Importer_Form_Presentation_Overlay::presentation_property_keys() ),
				'resets'     => array(
					'margin'      => '0',
					'font-weight' => 'inherit',
				),
			);
			// A source label hidden by its paint (`visibility:hidden`) stays
			// unpainted on the front end, with the marker inside it, and one it
			// mutes (`opacity`) stays muted. The editor keeps the label visible
			// so its text stays editable.
			$destinations[] = array(
				'part'       => $choice_box ? 'choice_label_visibility' : 'label_visibility',
				'role'       => 'label',
				'selector'   => '.' . $scope . ' .' . $label_class . ( $choice_box ? ' > label' : '' ),
				'properties' => self::LABEL_PAINT_PROPERTIES,
				'editor'     => array( 'drop' => true ),
			);
			if ( $wrapping_label && ! $choice_box ) {
				// A source label that wraps its control is the whole field box, and
				// the rebuilt field row already spaces that box. Its block margin
				// on the provider caption would space the caption from its own
				// control a second time.
				$destinations[] = array(
					'part'       => 'wrapping_label_reset',
					'role'       => 'label',
					'selector'   => '.' . $scope . ' .' . $label_class,
					'properties' => array(),
					'resets'     => array( 'margin-block' => '0' ),
					'priority'   => 'important',
				);
			}
			if ( array() !== $row_carried_label_margins && ! $choice_box ) {
				// The producer resolved the source row's gap onto the label as a
				// margin. The front-end runtime rebuilds that row with its source
				// classes, so the stylesheet's gap already spaces the label there.
				// The reset names the rebuilt row: the editor, which loads this
				// overlay too, has no such row and keeps the margin.
				$destinations[] = array(
					'part'       => 'row_gap_label_reset',
					'role'       => 'label',
					'selector'   => '.' . $scope . ' .ssi-field-row > .' . $label_class,
					'properties' => array(),
					'resets'     => array_fill_keys( $row_carried_label_margins, '0' ),
					'priority'   => 'important',
				);
			}
			if ( $inline_label_line && ! $choice_box ) {
				// Jetpack makes every label a block, whose height is its own text's.
				// The source label sits in its parent's line. The editor's label
				// block has no such line, so the rule stays off that surface.
				$destinations[] = array(
					'part'       => 'inline_label_line',
					'role'       => 'label',
					'selector'   => '.' . $scope . ' .' . $label_class,
					'properties' => array(),
					'resets'     => array( 'display' => 'inline' ),
					'editor'     => array( 'drop' => true ),
				);
			}
			if ( $choice_box && $wrapping_label && 'block' !== $caption_display ) {
				// The source text shares the line of the checkbox its label wraps.
				// The provider puts that text in a block `<label>` of its own, which
				// a choice box that is not a flex or grid container breaks onto the
				// next line. A flex or grid box blockifies its items either way.
				$destinations[] = array(
					'part'       => 'choice_label_flow',
					'role'       => 'label',
					'selector'   => '.' . $scope . ' .' . $label_class . ' > label',
					'properties' => array(),
					'resets'     => array( 'display' => $caption_display ),
				);
			}
			if ( $choice_box ) {
				$destinations[] = array(
					'part'       => 'choice_label_box',
					'role'       => 'label',
					'selector'   => '.' . $scope . ' .' . $label_class,
					'properties' => array_values( array_diff( array_keys( Static_Site_Importer_Form_Presentation_Overlay::presentation_property_keys() ), $text_properties ) ),
				);
			}
		}
		if ( isset( $roles['required_marker'] ) ) {
			// The source marker is text of its label: it inherits the label's
			// type and sits flush against it, where Jetpack shrinks, unbolds and
			// spaces its indicator. A choice box's label is the box's `<label>`.
			$destinations[] = array(
				'part'       => $choice_box ? 'choice_required_marker' : 'required_marker',
				'role'       => 'required_marker',
				'selector'   => '.' . $scope . ' .' . $label_class . ( $choice_box ? ' > label' : '' ) . ' > .grunion-label-required',
				'properties' => array_keys( Static_Site_Importer_Form_Presentation_Overlay::presentation_property_keys() ),
				'resets'     => array(
					'font-size'    => 'inherit',
					'font-weight'  => 'inherit',
					'margin-left'  => '0',
					'margin-right' => '0',
				),
				'priority'   => 'important',
			);
			// A marker that declares its own visibility inside a hidden label.
			$destinations[] = array(
				'part'       => $choice_box ? 'choice_required_marker_visibility' : 'required_marker_visibility',
				'role'       => 'required_marker',
				'selector'   => '.' . $scope . ' .' . $label_class . ( $choice_box ? ' > label' : '' ) . ' > .grunion-label-required',
				'properties' => self::LABEL_PAINT_PROPERTIES,
				'priority'   => 'important',
				'editor'     => array( 'drop' => true ),
			);
		}

		if ( isset( $roles['sibling_stacked_margin'] ) && '' !== $control_class && ! $core_button ) {
			// The captured sibling-stacking margin stays represented above. The
			// provider wraps each field and spaces the wrappers with the form gap,
			// so the same margin on the control itself would add a second gap
			// inside every wrapper. Inline margins are left to the source.
			$phone            = in_array( $type, array( 'phone', 'tel' ), true );
			$stacked_selector = $phone
				? '.' . $scope . ' .' . Static_Site_Importer_Form_Presentation_Descriptor::presentation_destination_class( $scope, $index, 'primary' )
				: '.' . $scope . ' .' . $control_class . ( 'select' === $type ? ' select' : '' );
			$stacked          = array(
				'part'       => $phone ? 'phone_sibling_stacked' : ( 'select' === $type ? 'select_sibling_stacked' : 'sibling_stacked' ),
				'role'       => 'control',
				'selector'   => $stacked_selector,
				'properties' => array(),
				'resets'     => array( 'margin-block' => '0' ),
				'priority'   => 'important',
			);
			if ( $phone ) {
				// The editor's phone control node is the primary box itself.
				$stacked['editor'] = array();
			} elseif ( 'select' === $type ) {
				// The editor's dropdown chrome is its toggle, not a nested select.
				$stacked['editor'] = array(
					'retarget'    => array( ' select', '' ),
					'placeholder' => self::EDITOR_PLACEHOLDER_RESETS,
				);
			}
			$destinations[] = $stacked;
		}

		return array(
			'has_presentation'   => ! empty( $roles ),
			'control_class'      => $control_class,
			'label_class'        => $label_class,
			'phone_destinations' => $phone_destinations,
			'destinations'       => $destinations,
		);
	}

	/**
	 * Where each declared part of the front-end target map lives in Jetpack's
	 * block-editor DOM.
	 *
	 * Every layout target and presentation destination the front-end builder
	 * emits carries a `part`. A part's editor realisation is declared exactly
	 * once: either by the destination itself, in its `editor` key, where the
	 * part is declared (the phone composite in `phone_presentation_destinations()`
	 * and the dropdown in `presentation_descriptor()`), or by this table. A
	 * realisation is any of:
	 *
	 * - `drop`: the editor has no such node;
	 * - `selector`: an editor selector replacing the front-end one, with
	 *   `{scope}` standing for the scope selector;
	 * - `retarget`: replace the declared front-end selector suffix `[0]` with
	 *   the editor suffix `[1]` (Jetpack's editor puts a field block's className
	 *   on the block element itself rather than the front-end `-wrap` copy, and
	 *   a dropdown's chrome on its toggle rather than a nested `<select>`);
	 * - `unset_resets` / `add_resets`: front-end resets the editor DOM does not
	 *   need, and editor-only resets;
	 * - `split`: a companion destination at the front-end selector carrying the
	 *   listed layout properties (the label box), with its own resets;
	 * - `placeholder`: a companion `::placeholder` reset destination;
	 * - `forced`: declarations the native control keeps whatever the author
	 *   states, restated on the editor stand-in in a rule after the source facts;
	 * - `textarea_rows`: the part can address a textarea control, so it gets a
	 *   companion realising that control's resolved
	 *   `Static_Site_Importer_Form_Textarea_Rows::editor_resets()`, when there
	 *   are any and the destination carries properties. Only the native control
	 *   destination addresses a textarea's box (its sibling-stacking reset
	 *   carries no properties).
	 *
	 * An emitted part with neither declaration, or with both, fails the editor
	 * derivation.
	 *
	 * @return array<string,array{drop?:bool,selector?:string,replace?:array{0:string,1:string},retarget?:array{0:string,1:string},unset_resets?:array<int,string>,add_resets?:array<string,string>,split?:array{prefixes:array<int,string>,properties:array<int,string>,resets:array<string,string>},placeholder?:array<string,string>,forced?:array<string,string>,textarea_rows?:bool}>
	 */
	public static function editor_surface_table(): array {
		$placeholder = self::EDITOR_PLACEHOLDER_RESETS;
		$label_box   = array(
			'split'      => array(
				'prefixes'   => array( 'margin', 'padding' ),
				'properties' => array( 'display', 'width', 'max_width', 'min_width', 'box_sizing' ),
				'resets'     => array( 'display' => 'block' ),
			),
			'retarget'   => array( '', ' > label' ),
			// The front-end `<label>` holds its text, its required marker and the
			// source's `::before` and `::after` on one line. In the editor those
			// stand beside the text element, so a block there would push each one
			// onto a line of its own and make the field taller.
			'add_resets' => array(
				'display' => 'inline',
				'margin'  => '0',
				'padding' => '0',
			),
		);
		// The editor's submit link is RichText, not a `<button>`, so `revert`
		// cannot reach the browser button default there: the editor states
		// that default (font, padding, border) instead.
		$button_font = array(
			'unset_resets' => array( 'font-family', 'line-height', 'padding', 'border' ),
			'add_resets'   => array(
				'font'    => '-webkit-small-control',
				'padding' => '1px 6px',
				'border'  => '2px outset buttonborder',
			),
		);
		return array(
			// Layout targets.
			'form'                      => array( 'selector' => '{scope}' ),
			'native_form'               => array( 'selector' => '{scope}.ssi-native-form-topology > div.jetpack-contact-form' ),
			'form_box'                  => array(),
			'native_form_box'           => array( 'selector' => '{scope}.ssi-native-form-topology' ),
			'field_list'                => array(),
			// The field block element is the editor's field row: the flex or grid
			// item of the form, rendered for every field type (a checkbox field
			// has no `.jetpack-field__control`). The facts that arrange a field's
			// own label and control reach that control through the editor surface's
			// declared `field_control` split.
			'field'                     => array( 'retarget' => array( '-wrap', '' ) ),
			'wrap'                      => array( 'retarget' => array( '-wrap', '' ) ),
			'box'                       => array(),
			'submit_link_box'           => array(),
			// Presentation destinations: the phone country trigger.
			'country_trigger'           => array(),
			// Native controls.
			'control'                   => array(
				'placeholder'   => $placeholder,
				'textarea_rows' => true,
			),
			// The editor renders the single checkbox and its label inside the
			// option block, the field block's child, instead of a choice wrap.
			'checkbox_layout'           => array( 'retarget' => array( '-wrap .contact-form__checkbox-wrap', ' > .wp-block-jetpack-option' ) ),
			'sibling_stacked'           => array( 'placeholder' => $placeholder ),
			'control_container'         => array(),
			// The editor field block is the item of the source container there,
			// as the front-end field wrapper is.
			'field_wrapper_item'        => array( 'retarget' => array( '-wrap', '' ) ),
			// The editor option block carries the control hook on its wrapper,
			// around the native checkbox. Jetpack's editor nudges that checkbox
			// down (`translateY(0.15em)`), which its front end does only for
			// list styles, so the editor releases it. That checkbox mirrors the
			// block's checked-by-default setting, so a checked paint the front
			// end states on `:checked` stays on the editor input's own `:checked`.
			'checkbox_control'          => array(
				'replace'       => array( ' input.', ' .' ),
				'retarget'      => array( '', ' > input.jetpack-field-option__checkbox' ),
				'add_resets'    => array(
					// The editor draws the checkbox as a flex box, which would break
					// the line it shares with its text in a block choice box.
					'display'   => 'inline-block',
					'transform' => 'none',
				),
				'checked_state' => true,
			),
			// The editor draws a dropdown field as an inline box, which an auto
			// width would shrink to its text.
			'select_wrapper_item'       => array(
				'retarget' => array( '-wrap', '' ),
				'forced'   => array( 'display' => 'flex' ),
			),
			// The submit button.
			'submit_wrapper'            => array( 'placeholder' => $placeholder ),
			'submit_link'               => $button_font,
			'submit_element'            => array(),
			'submit_link_margin_reset'  => array(),
			'submit_caption'            => array(),
			'submit_input_height_reset' => array( 'placeholder' => $placeholder ),
			// Labels.
			'label'                     => $label_box,
			'wrapping_label_reset'      => $label_box,
			'row_gap_label_reset'       => array( 'drop' => true ),
			// The editor's standalone option block is the choice box: it carries
			// the label class only as a choice-label marker, around the native
			// checkbox and the label RichText.
			'choice_label'              => array(
				'replace'    => array( ' .', ' .ssi-source-choice-label--' ),
				'retarget'   => array( ' > label', ' > .jetpack-field-option__label-wrapper > .rich-text' ),
				// Inline in an inline wrapper (`choice_label_flow`); the
				// provider's own grid wrapper blockifies it as before.
				'add_resets' => array( 'display' => 'inline' ),
			),
			'choice_label_flow'         => array(
				'replace'  => array( ' .', ' .ssi-source-choice-label--' ),
				'retarget' => array( ' > label', ' > .jetpack-field-option__label-wrapper' ),
			),
			'choice_label_box'          => array( 'replace' => array( ' .', ' .ssi-source-choice-label--' ) ),
			'required_marker'           => array(),
			// The standalone option states its marker as the `required` span
			// beside the label RichText.
			'choice_required_marker'    => array(
				'replace'  => array( ' .', ' .ssi-source-choice-label--' ),
				'retarget' => array( ' > label > .grunion-label-required', ' > .jetpack-field-option__label-wrapper > .required' ),
			),
		);
	}

	/**
	 * The editor realisation declared for one target or destination's part:
	 * the entry's own `editor` declaration, or else the editor table row.
	 *
	 * @param array<string,mixed> $entry A layout target or presentation destination.
	 * @return array{drop?:bool,selector?:string,priority?:string,checked?:bool,checked_state?:bool,replace?:array{0:string,1:string},retarget?:array{0:string,1:string},unset_resets?:array<int,string>,add_resets?:array<string,string>,split?:array{prefixes:array<int,string>,properties:array<int,string>,resets:array<string,string>},placeholder?:array<string,string>,forced?:array<string,string>,textarea_rows?:bool}
	 * @throws LogicException When the part is missing or declares no realisation, or two.
	 */
	public static function editor_surface_part( array $entry ): array {
		$part     = $entry['part'] ?? null;
		$table    = self::editor_surface_table();
		$declared = $entry['editor'] ?? null;
		if ( ! is_string( $part ) || ( ! is_array( $declared ) && ! isset( $table[ $part ] ) ) ) {
			// ssi-error-class: programmer
			throw new LogicException( 'A provider form overlay part has no editor surface realisation.' );
		}
		if ( is_array( $declared ) && isset( $table[ $part ] ) ) {
			// ssi-error-class: programmer
			throw new LogicException( 'A provider form overlay part declares its editor surface realisation twice.' );
		}
		return is_array( $declared ) ? $declared : $table[ $part ];
	}

	/**
	 * Apply a declared editor selector, or swap a declared front-end suffix.
	 *
	 * @param array{selector?:string,replace?:array{0:string,1:string},retarget?:array{0:string,1:string}} $surface Editor realisation.
	 * @throws LogicException When the front-end selector lacks the declared suffix.
	 */
	private static function editor_selector( string $selector, array $surface, string $scope ): string {
		if ( isset( $surface['selector'] ) ) {
			return str_replace( '{scope}', $scope, $surface['selector'] );
		}
		if ( isset( $surface['replace'] ) ) {
			list( $search, $replacement ) = $surface['replace'];
			$at                           = strpos( $selector, $search );
			if ( false === $at ) {
				// ssi-error-class: programmer
				throw new LogicException( 'A provider form overlay selector does not contain its declared editor replacement.' );
			}
			$selector = substr_replace( $selector, $replacement, $at, strlen( $search ) );
		}
		if ( ! isset( $surface['retarget'] ) ) {
			return $selector;
		}
		list( $from, $to ) = $surface['retarget'];
		if ( '' !== $from && ! str_ends_with( $selector, $from ) ) {
			// ssi-error-class: programmer
			throw new LogicException( 'A provider form overlay selector does not end with its declared part suffix.' );
		}
		return substr( $selector, 0, strlen( $selector ) - strlen( $from ) ) . $to;
	}

	/**
	 * Same source facts, explicit destinations for Jetpack's editable DOM.
	 *
	 * In the editor the contact-form block wrapper carries the source form's
	 * classes, so it is the source form; Jetpack's inner-blocks container has
	 * no source counterpart and the overlay renders it box-less. Each target
	 * and destination is realised by its declared part through
	 * `editor_surface_part()`; the result carries no part ids or realisations.
	 *
	 * @param array<string,mixed>                                $map       Front-end target map with declared parts.
	 * @param string                                             $scope     Provider form scope class.
	 * @param array<int,Static_Site_Importer_Form_Textarea_Rows> $textareas Resolved textarea row policies keyed by control index.
	 * @return array<string,mixed>
	 */
	public static function editor_layout_target_map( array $map, string $scope, array $textareas = array() ): array {
		$scope_selector = '.' . $scope;
		foreach ( $map['targets'] as &$target ) {
			$target['selector'] = self::editor_selector( $target['selector'], self::editor_surface_part( $target ), $scope_selector );
			unset( $target['part'] );
		}
		unset( $target );
		foreach ( $map['presentation_targets'] as &$target ) {
			$editor = array();
			$extra  = array();
			foreach ( $target['destinations'] as $destination ) {
				$surface = self::editor_surface_part( $destination );
				unset( $destination['part'], $destination['editor'] );
				if ( isset( $surface['priority'] ) ) {
					$destination['priority'] = $surface['priority'];
				}
				if ( ! empty( $surface['drop'] ) ) {
					continue;
				}
				foreach ( $surface['unset_resets'] ?? array() as $reset ) {
					unset( $destination['resets'][ $reset ] );
				}
				if ( empty( $destination['resets'] ) ) {
					unset( $destination['resets'] );
					if ( empty( $destination['properties'] ) ) {
						continue;
					}
				}
				if ( isset( $surface['split'] ) ) {
					$split                     = $surface['split'];
					$box_properties            = array_values( array_filter( $destination['properties'], static fn( string $key ): bool => in_array( $key, $split['properties'], true ) || array() !== array_filter( $split['prefixes'], static fn( string $prefix ): bool => str_starts_with( $key, $prefix ) ) ) );
					$extra[]                   = array(
						'role'       => $destination['role'],
						'selector'   => $destination['selector'],
						'properties' => $box_properties,
						'resets'     => $split['resets'],
					);
					$destination['properties'] = array_values( array_diff( $destination['properties'], $box_properties ) );
				}
				$destination['selector'] = self::editor_selector( $destination['selector'], $surface, $scope_selector );
				// The editor has no checked option: a source-selected choice is painted as the field's default.
				$front_checked = $destination['checked'] ?? null;
				unset( $destination['checked'] );
				if ( true === ( $surface['checked'] ?? false ) ) {
					$destination['checked'] = $destination['selector'];
				} elseif ( is_string( $front_checked ) && true === ( $surface['checked_state'] ?? false ) ) {
					$destination['checked'] = $destination['selector'] . ':checked';
					// Jetpack's editor sizes its checkbox `1em` with `!important`;
					// a checkbox drawn as the source proxy box keeps that box.
					$destination['priority'] = 'important';
				}
				foreach ( $surface['add_resets'] ?? array() as $reset => $value ) {
					$destination['resets'][ $reset ] = $value;
				}
				if ( isset( $surface['placeholder'] ) ) {
					$extra[] = array(
						'role'       => $destination['role'],
						'selector'   => $destination['selector'] . '::placeholder',
						'properties' => array(),
						'resets'     => $surface['placeholder'],
					);
				}
				if ( isset( $surface['forced'] ) ) {
					$extra[] = array_filter(
						array(
							'role'       => $destination['role'],
							'selector'   => $destination['selector'],
							'properties' => array(),
							'resets'     => $surface['forced'],
							'priority'   => $destination['priority'] ?? null,
						),
						static fn( $value ): bool => null !== $value
					);
				}
				$textarea_resets = ! empty( $surface['textarea_rows'] ) && isset( $textareas[ $target['index'] ] ) ? $textareas[ $target['index'] ]->editor_resets() : array();
				if ( array() !== $textarea_resets && ! empty( $destination['properties'] ) ) {
					$extra[] = array(
						'role'       => $destination['role'],
						'selector'   => $destination['selector'],
						'properties' => array(),
						'resets'     => $textarea_resets,
					);
				}
				$editor[] = $destination;
			}
			// Destinations sharing an editor box (a select and its wrapper) declare
			// the same companion once.
			$target['destinations'] = array_merge( $editor, array_values( array_unique( $extra, SORT_REGULAR ) ) );
		}
		unset( $target );
		return $map;
	}
}
