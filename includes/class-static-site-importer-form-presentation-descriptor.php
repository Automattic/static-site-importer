<?php
/**
 * Form presentation descriptors.
 *
 * @package StaticSiteImporter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Describes the provider presentation of source form controls: control parts
 * and roles, phone and country surfaces, source labels and choices, and their
 * editor surface realisations.
 */
final class Static_Site_Importer_Form_Presentation_Descriptor {
	public static function presentation_node_class( string $scope, int $index, string $role ): string {
		return Static_Site_Importer_Form_Presentation::layout_node_class( $scope, 'presentation-' . $index . '-' . $role );
	}

	public static function presentation_destination_class( string $scope, int $index, string $role ): string {
		return self::presentation_node_class( $scope, $index, 'control-' . $role ) . '-destination-' . $role;
	}

	/**
	 * The class the control box's own element carries: the element the runtime
	 * builds around a wrapped control, which the frame's box facts address.
	 *
	 * @internal
	 */
	public static function control_box_destination_class( string $scope, int $index ): string {
		return self::presentation_destination_class( $scope, $index, 'box' );
	}

	/** @return array<int,array<string,bool>> */
	public static function presentation_roles( array $graph ): array {
		$roles = array();
		foreach ( $graph['controls'] ?? array() as $row ) {
			if ( ! is_array( $row ) || ! is_int( $row['index'] ?? null ) ) {
				continue;
			}
			foreach ( array( 'control', 'label', 'required_marker' ) as $role ) {
				if ( isset( $row[ $role ] ) ) {
					$roles[ $row['index'] ][ $role ] = true;
				}
			}
			if ( is_array( $row['control'] ?? null ) && Static_Site_Importer_Form_Presentation::has_sibling_combinator_margin( $row['control']['provenance'] ?? null ) ) {
				$roles[ $row['index'] ]['sibling_stacked_margin'] = true;
			}
			if ( 'none' === strtolower( trim( (string) ( $row['control']['styles']['appearance'] ?? '' ) ) ) ) {
				$roles[ $row['index'] ]['no_native_appearance'] = true;
			}
		}
		foreach ( $graph['control_containers'] ?? array() as $container ) {
			if ( is_array( $container ) && is_int( $container['index'] ?? null ) ) {
				$roles[ $container['index'] ]['control_container'] = true;
			}
		}
		foreach ( $graph['variants'] ?? array() as $variant ) {
			if ( is_array( $variant ) && is_int( $variant['index'] ?? null ) && in_array( $variant['role'] ?? null, array( 'control', 'label', 'required_marker', 'control_container' ), true ) ) {
				$roles[ $variant['index'] ][ $variant['role'] ] = true;
			}
		}
		ksort( $roles, SORT_NUMERIC );
		return $roles;
	}

	/**
	 * Whether the control's source label is taken out of flow and moved
	 * off-screen (`position:absolute; left:-9999px`), a common way to keep a
	 * label for screen readers while hiding it from view.
	 *
	 * @param array<string,mixed> $form Provider form manifest row.
	 */
	public static function source_label_moved_off_screen( array $form, int $index ): bool {
		foreach ( $form['presentation_graph']['controls'] ?? array() as $row ) {
			if ( ! is_array( $row ) || ( $row['index'] ?? null ) !== $index || ! is_array( $row['label']['styles'] ?? null ) ) {
				continue;
			}
			$styles = $row['label']['styles'];
			if ( ! in_array( strtolower( trim( (string) ( $styles['position'] ?? '' ) ) ), array( 'absolute', 'fixed' ), true ) ) {
				return false;
			}
			foreach ( Static_Site_Importer_Form_Presentation::INSET_SIDES as $side ) {
				if ( 1 === preg_match( '/^-([0-9]+(?:\.[0-9]+)?)px$/D', strtolower( trim( (string) ( $styles[ $side ] ?? '' ) ) ), $match ) && (float) $match[1] >= 999.0 ) {
					return true;
				}
			}
			return false;
		}
		return false;
	}

	/** Whether the control's source label is an ancestor that wraps it, rather than a `for` sibling. */
	public static function source_label_wraps_control( array $form, int $index ): bool {
		$nodes  = array_column( $form['control_topology']['nodes'] ?? array(), null, 'id' );
		$parent = current( array_filter( $nodes, static fn( array $node ): bool => 'control' === ( $node['kind'] ?? '' ) && ( $node['control'] ?? null ) === $index ) )['parent'] ?? null;
		while ( is_string( $parent ) && isset( $nodes[ $parent ] ) ) {
			if ( 'label' === ( $nodes[ $parent ]['tag'] ?? '' ) ) {
				return true;
			}
			$parent = $nodes[ $parent ]['parent'] ?? null;
		}
		return false;
	}

	/**
	 * How the text of the label that wraps the control sits beside it: `block`
	 * below the control, `inline-block` as one box on its line when it fits, or
	 * `inline`. The elements the text starts in decide: by the display the
	 * producer states on them, else by their tag.
	 */
	public static function source_label_text_display( array $form, int $index ): string {
		$tags = new WP_HTML_Tag_Processor( self::source_label_markup( $form, $index ) );
		while ( $tags->next_token() ) {
			if ( '#text' === $tags->get_token_type() && '' !== trim( $tags->get_modifiable_text() ) ) {
				break;
			}
			if ( '#tag' !== $tags->get_token_type() || $tags->is_tag_closer() ) {
				continue;
			}
			$style   = $tags->get_attribute( 'style' );
			$display = is_string( $style ) && preg_match_all( '/(?:^|;)\s*display\s*:\s*([a-z-]+)/i', $style, $matches ) ? strtolower( (string) end( $matches[1] ) ) : '';
			if ( in_array( $display, array( 'block', 'flex', 'flow-root', 'grid', 'list-item', 'table' ), true ) ) {
				return 'block';
			}
			if ( in_array( $display, array( 'inline-block', 'inline-flex', 'inline-grid', 'inline-table' ), true ) ) {
				return 'inline-block';
			}
			if ( '' === $display && in_array( $tags->get_tag(), array( 'ADDRESS', 'ARTICLE', 'BLOCKQUOTE', 'DIV', 'DL', 'H1', 'H2', 'H3', 'H4', 'H5', 'H6', 'OL', 'P', 'SECTION', 'UL' ), true ) ) {
				return 'block';
			}
		}
		return 'inline';
	}

	/**
	 * Whether the control's source label is inline text on a line of its own: a
	 * sibling in a block parent, before a control that fills the next line. That
	 * line is as tall as the parent's text, however small the label's.
	 *
	 * @param array<string,mixed> $form Provider form manifest row.
	 */
	public static function source_label_is_inline_line( array $form, int $index ): bool {
		$nodes      = array_column( $form['layout_graph']['nodes'] ?? array(), null, 'id' );
		$control_id = 'control-' . $index;
		$control    = $nodes[ $control_id ] ?? array();
		$parent_id  = $control['parent'] ?? '';
		$parent     = $nodes[ $parent_id ] ?? array();
		$labels     = array();
		foreach ( $nodes as $node ) {
			$labelled = $node['for_control'] ?? null;
			$beside   = $node['parent'] ?? null;
			if ( 'label' === ( $node['kind'] ?? '' ) && $control_id === $labelled && $parent_id === $beside ) {
				$labels[] = $node;
			}
		}
		if ( 1 !== count( $labels ) || 2 !== ( $parent['in_flow_children'] ?? null ) || '100%' !== ( $control['layout']['width'] ?? null ) ) {
			return false;
		}
		$label = $labels[0];
		// Anything that states either box's flow, at any width, decides it instead.
		$facts = array(
			$label['id']   => array_keys( ( $label['layout'] ?? array() ) + ( $label['presentation']['styles'] ?? array() ) ),
			$parent['id']  => array_keys( ( $parent['layout'] ?? array() ) + ( $parent['presentation']['styles'] ?? array() ) ),
			$control['id'] => array(),
		);
		foreach ( $form['layout_graph']['variants'] ?? array() as $variant ) {
			if ( isset( $facts[ $variant['node'] ?? '' ] ) ) {
				$facts[ $variant['node'] ] = array_merge( $facts[ $variant['node'] ], array_keys( $variant['layout_patch'] ?? array() ) );
			}
		}
		$flow = array( 'display', 'float', 'position' );
		return ! array_intersect( $facts[ $label['id'] ], array_merge( $flow, Static_Site_Importer_Form_Presentation::MARGIN_FACTS ) )
			&& ! array_intersect( $facts[ $parent['id'] ], array( 'display' ) )
			&& ! array_intersect( $facts[ $control['id'] ], array_merge( $flow, array( 'width' ) ) );
	}

	/** The source markup of the label text the producer reports for a control's field block. */
	private static function source_label_markup( array $form, int $index ): string {
		$blocks = is_array( $form['readable_blocks'] ?? null ) ? $form['readable_blocks'] : array();
		while ( array() !== $blocks ) {
			$block = array_shift( $blocks );
			if ( ! is_array( $block ) ) {
				continue;
			}
			if ( ( $block['form_control_index'] ?? null ) === $index && is_string( $block['form_field']['label'] ?? null ) ) {
				return $block['form_field']['label'];
			}
			$blocks = array_merge( $blocks, is_array( $block['innerBlocks'] ?? null ) ? $block['innerBlocks'] : array() );
		}
		return '';
	}

	/**
	 * Label margin properties whose every source rule selects the control's
	 * parent wrapper by classes it carries: a row gap the producer resolved
	 * onto the label. A `for` sibling label shares that parent with its control.
	 *
	 * @return array<int,string> CSS margin properties.
	 */
	public static function source_label_row_carried_margins( array $form, int $index ): array {
		$nodes   = array_column( $form['control_topology']['nodes'] ?? array(), null, 'id' );
		$control = current( array_filter( $nodes, static fn( array $node ): bool => 'control' === ( $node['kind'] ?? '' ) && ( $node['control'] ?? null ) === $index ) );
		$parent  = is_array( $control ) ? ( $nodes[ $control['parent'] ?? '' ] ?? null ) : null;
		if ( ! is_array( $parent ) || 'wrapper' !== ( $parent['kind'] ?? null ) || 'label' === ( $parent['tag'] ?? '' ) ) {
			return array();
		}
		$tokens = Static_Site_Importer_Form_Presentation::class_tokens( $parent );
		$label  = array_column( $form['presentation_graph']['controls'] ?? array(), null, 'index' )[ $index ]['label'] ?? null;
		if ( array() === $tokens || ! is_array( $label ) ) {
			return array();
		}
		$margins = array_intersect_key( Static_Site_Importer_Form_Presentation_Overlay::layout_property_map(), array_flip( Static_Site_Importer_Form_Presentation::MARGIN_SIDE_FACTS ) );
		$facts   = Static_Site_Importer_Form_Presentation::class_carried_box_facts( is_array( $label['styles'] ?? null ) ? $label['styles'] : array(), is_array( $label['provenance'] ?? null ) ? $label['provenance'] : array(), $tokens, $margins );
		return array_values( array_map( static fn( string $fact ): string => $margins[ $fact ], $facts ) );
	}

	/**
	 * Block margins that take an inline submit link's vertical padding back out
	 * of its line. The padding of an inline link paints over the lines around it
	 * and adds no height; the provider's button is a box, which the same padding
	 * makes taller.
	 *
	 * @param array<string,mixed> $form Provider form manifest row.
	 * @return string `margin-block` value, `0` when the source link is a box itself.
	 */
	public static function source_inline_link_margin_block( array $form, int $index ): string {
		if ( 'a' !== strtolower( trim( (string) ( $form['controls'][ $index ]['tag'] ?? '' ) ) ) ) {
			return '0';
		}
		$styles = array_column( $form['presentation_graph']['controls'] ?? array(), null, 'index' )[ $index ]['control']['styles'] ?? array();
		$nodes  = array_column( $form['layout_graph']['nodes'] ?? array(), null, 'id' );
		$id     = 'control-' . $index;
		$parent = $nodes[ $id ]['parent'] ?? '';
		if ( ! is_array( $styles ) || ! isset( $nodes[ $id ], $nodes[ $parent ] ) ) {
			return '0';
		}
		// A box by its own rules, or as the item of a flex or grid container.
		$facts = array_merge( $styles, $nodes[ $id ]['layout'] ?? array() );
		if ( ! in_array( $facts['display'] ?? 'inline', array( '', 'inline' ), true ) || ! in_array( $facts['position'] ?? 'static', array( 'static', 'relative' ), true ) || 'none' !== ( $facts['float'] ?? 'none' ) || preg_match( '/flex|grid/', (string) ( $nodes[ $parent ]['layout']['display'] ?? '' ) ) ) {
			return '0';
		}
		// One value cannot follow a link whose box changes with the viewport.
		foreach ( $form['presentation_graph']['variants'] ?? array() as $variant ) {
			if ( ( $variant['index'] ?? null ) === $index && 'control' === ( $variant['role'] ?? null ) && preg_grep( '/^(?:display|position|padding)/', array_keys( $variant['style_patch'] ?? array() ) ) ) {
				return '0';
			}
		}
		foreach ( $form['layout_graph']['variants'] ?? array() as $variant ) {
			if ( in_array( $variant['node'] ?? null, array( $id, $parent ), true ) && isset( $variant['layout_patch']['display'] ) ) {
				return '0';
			}
		}
		$padding = preg_split( '/\s+/', trim( (string) ( $styles['padding'] ?? '0' ) ) );
		$padding = false === $padding ? array( '0' ) : $padding;
		$padding = array(
			$styles['padding_top'] ?? $padding[0],
			$styles['padding_bottom'] ?? $padding[2] ?? $padding[0],
		);
		if ( array() !== preg_grep( '/^(?:0|\d*\.?\d+(?:px|r?em))$/D', $padding, PREG_GREP_INVERT ) ) {
			return '0';
		}
		return implode( ' ', array_map( static fn( string $value ): string => 0.0 === (float) $value ? '0' : '-' . $value, $padding ) );
	}

	/**
	 * Whether a source button without a width of its own is as wide as its
	 * content. A native button is, even with `display:block`, where the
	 * provider's wrapper `<div>` would fill the row. A flex or grid container
	 * sizes its items itself, at any width it applies.
	 *
	 * @param array<string,mixed> $form Provider form manifest row.
	 */
	public static function source_button_shrinks_to_content( array $form, int $index ): bool {
		$tag = strtolower( trim( (string) ( $form['controls'][ $index ]['tag'] ?? '' ) ) );
		if ( ! in_array( $tag, array( 'button', 'input' ), true ) ) {
			return false;
		}
		$nodes    = array_column( $form['layout_graph']['nodes'] ?? array(), null, 'id' );
		$parent   = $nodes[ 'control-' . $index ]['parent'] ?? null;
		$displays = array( $nodes[ $parent ?? '' ]['layout']['display'] ?? '' );
		foreach ( $form['layout_graph']['variants'] ?? array() as $variant ) {
			if ( ( $variant['node'] ?? null ) === $parent ) {
				$displays[] = $variant['layout_patch']['display'] ?? '';
			}
		}
		return isset( $nodes[ $parent ?? '' ] ) && array() === preg_grep( '/flex|grid/', $displays );
	}

	/** A source implicit choice label owns the complete field, not just its input. */
	public static function source_choice_label( array $form, int $index ): ?array {
		if ( 'checkbox' !== ( $form['controls'][ $index ]['type'] ?? '' ) || ! empty( $form['controls'][ $index ]['options'] ) ) {
			return null;
		}
		$nodes   = array_column( $form['control_topology']['nodes'] ?? array(), null, 'id' );
		$control = current( array_filter( $nodes, static fn( array $node ): bool => 'control' === ( $node['kind'] ?? '' ) && ( $node['control'] ?? null ) === $index ) );
		$box     = is_array( $control ) ? self::source_custom_choice_box( $form, $control, $nodes ) : null;
		$label   = null;
		$parent  = $control['parent'] ?? null;
		while ( is_string( $parent ) && isset( $nodes[ $parent ] ) ) {
			if ( 'label' === ( $nodes[ $parent ]['tag'] ?? '' ) ) {
				// The label is the choice box. What groups the field above it (a
				// fieldset, a list item) holds the whole box, not its parts.
				return $nodes[ $parent ];
			}
			if ( 'div' !== ( $nodes[ $parent ]['tag'] ?? '' ) && ( $box['id'] ?? null ) !== $parent ) {
				return null;
			}
			$parent = $nodes[ $parent ]['parent'] ?? null;
		}
		return $box;
	}

	/**
	 * The box of a custom-drawn checkbox: `.box input { display:none }` hides the
	 * native control and the box's sibling label draws its replacement. The
	 * provider's choice wrap holds the same input-then-label pair, so carrying the
	 * box class onto it lets the source's own rules hide and redraw the provider
	 * checkbox. Every display fact must be that unconditional box-keyed rule.
	 *
	 * @param array<string,mixed>               $control Control topology node.
	 * @param array<string,array<string,mixed>> $nodes   Topology nodes by id.
	 * @return array<string,mixed>|null The box's topology node.
	 */
	private static function source_custom_choice_box( array $form, array $control, array $nodes ): ?array {
		$parent = is_string( $control['parent'] ?? null ) ? $control['parent'] : '';
		$box    = $nodes[ $parent ] ?? null;
		if ( ! is_array( $box ) || 'wrapper' !== ( $box['kind'] ?? null ) || ! in_array( $box['tag'] ?? 'div', array( 'div', 'span' ), true ) || '' === trim( (string) ( $form['controls'][ $control['control'] ?? -1 ]['label'] ?? '' ) ) ) {
			return null;
		}
		$box_classes = Static_Site_Importer_Form_Presentation::class_tokens( $box );
		if ( empty( $box_classes ) || 1 !== count( array_filter( $nodes, static fn( array $node ): bool => ( $node['parent'] ?? null ) === $parent ) ) ) {
			return null;
		}
		$layout_node = current( array_filter( $form['layout_graph']['nodes'] ?? array(), static fn( $node ): bool => is_array( $node ) && ( $control['id'] ?? null ) === ( $node['id'] ?? null ) ) );
		if ( ! is_array( $layout_node ) || 'none' !== ( $layout_node['layout']['display'] ?? null ) ) {
			return null;
		}
		$display_facts = 0;
		foreach ( $layout_node['provenance'] ?? array() as $fact ) {
			if ( ! is_array( $fact ) || ! in_array( 'display', $fact['properties'] ?? array(), true ) ) {
				continue;
			}
			++$display_facts;
			$selector = is_string( $fact['selector'] ?? null ) ? trim( $fact['selector'] ) : '';
			if ( null !== ( $fact['condition'] ?? null ) || ! preg_match( '/^([a-z][a-z0-9-]*)?((?:\.[a-zA-Z_][a-zA-Z0-9_-]*)+)\s*(?:>\s*|\s)input(?:\[type=(["\']?)checkbox\3\])?$/D', $selector, $match ) ) {
				return null;
			}
			if ( ( '' !== $match[1] && ( $box['tag'] ?? 'div' ) !== $match[1] ) || array() !== array_diff( explode( '.', substr( $match[2], 1 ) ), $box_classes ) ) {
				return null;
			}
		}
		return 0 < $display_facts ? $box : null;
	}

	/**
	 * The map without its derivation metadata (each entry's `part` and declared
	 * `editor` realisation): the canonical map that
	 * `Form_Presentation_Overlay::validate_map()` and `compile()` accept.
	 *
	 * @param array<string,mixed> $map Front-end or editor target map.
	 * @return array<string,mixed>
	 */
	public static function without_parts( array $map ): array {
		foreach ( is_array( $map['targets'] ?? null ) ? $map['targets'] : array() as $key => $target ) {
			unset( $map['targets'][ $key ]['part'] );
		}
		foreach ( is_array( $map['presentation_targets'] ?? null ) ? $map['presentation_targets'] : array() as $key => $target ) {
			foreach ( is_array( $target['destinations'] ?? null ) ? $target['destinations'] : array() as $destination_key => $destination ) {
				unset( $map['presentation_targets'][ $key ]['destinations'][ $destination_key ]['part'], $map['presentation_targets'][ $key ]['destinations'][ $destination_key ]['editor'] );
			}
		}
		return $map;
	}
}
