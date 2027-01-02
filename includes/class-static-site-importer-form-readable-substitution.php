<?php
/**
 * Substitute provider fields into the producer's indexed, parsed block tree.
 *
 * @package StaticSiteImporter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Static_Site_Importer_Entity_Materializer_Registry' ) ) {
	require_once __DIR__ . '/class-static-site-importer-entity-materializer-registry.php';
}

use Automattic\BlocksEngine\PhpTransformer\Contract\BoxTree;
use Automattic\BlocksEngine\PhpTransformer\WordPress\RenderMetadataVocabulary;

/** Native wrappers own topology; the provider owns only field semantics. */
class Static_Site_Importer_Form_Readable_Substitution {
	private const LABEL_TEXT_FACTS = array( 'color', 'font', 'font_family', 'font_size', 'font_style', 'font_variant', 'font_weight', 'letter_spacing', 'line_height', 'text_align', 'text_decoration', 'text_transform' );

	/** How a source row arranges its choices, on the provider's option list. */
	private const CHOICE_ROW_PROPERTIES = array( 'display', 'flex_direction', 'flex_wrap', 'grid_template_columns', 'grid_template_rows', 'gap', 'row_gap', 'column_gap', 'align_items', 'justify_content' );

	/** How a field-box label arranges its caption and control. */
	private const FIELD_BOX_ARRANGEMENT_FACTS = array( 'display', 'flex_direction', 'gap', 'align_items', 'justify_content' );

	/** The properties a painted frame states: its fill, border and radius. */
	private const FRAME_PAINT = '/^(?:background(?:_color)?$|border(?:_|$))/D';

	/** The space a painted frame keeps between its border and its control. */
	private const FRAME_PADDING = '/^padding(?:_|$)/D';

	/**
	 * The box and flex-item facts of a control box's source frames that the
	 * control they framed states on itself once the frames are gone. The
	 * frames' own arrangement facts are how they laid their one child out, not
	 * a box the provider control renders, and the frames' paint and inherited
	 * custom properties follow their classes (with_control_box_classes()).
	 */
	private const CONTROL_BOX_ITEM_FACTS = array(
		'width'               => true,
		'min_width'           => true,
		'max_width'           => true,
		'height'              => true,
		'min_height'          => true,
		'max_height'          => true,
		'box_sizing'          => true,
		'flex'                => true,
		'flex_grow'           => true,
		'flex_shrink'         => true,
		'flex_basis'          => true,
		'align_self'          => true,
		'justify_self'        => true,
		'order'               => true,
		'grid_column'         => true,
		'grid_row'            => true,
		'grid_area'           => true,
		'margin'              => true,
		'margin_top'          => true,
		'margin_right'        => true,
		'margin_bottom'       => true,
		'margin_left'         => true,
		'margin_block_start'  => true,
		'margin_block_end'    => true,
		'margin_inline_start' => true,
		'margin_inline_end'   => true,
	);

	private static function provider_markup( string $role ): string {
		$callback = Static_Site_Importer_Entity_Materializer_Registry::operation( 'form_markup_vocabulary' );
		$markup   = null !== $callback ? $callback( array() ) : array();
		return $markup[ $role ] ?? '';
	}

	private static function parsed_block( array $block ): array {
		return Static_Site_Importer_Entity_Materializer_Registry::filter( 'parse_form_block', array(), $block );
	}

	private static function provider_field( string $tag, string $type, array $control, string $class_name = '' ): ?array {
		$callback = Static_Site_Importer_Entity_Materializer_Registry::operation( 'build_form_field' );
		return null !== $callback ? $callback( $tag, $type, $control, $class_name ) : null;
	}

	/** Older or partial producer trees must retain the projection path. */
	public static function supports( array $form ): bool {
		$tree = $form['readable_blocks'] ?? array();
		if ( ! is_array( $tree ) || 1 !== count( $tree ) || 'core/group' !== ( $tree[0]['blockName'] ?? '' ) ) {
			return false;
		}
		// A real form's tree is rooted at its <form>. A formless pseudo-form's
		// tree is rooted at its plain container group.
		if ( ! in_array( $tree[0]['attrs']['tagName'] ?? '', array( 'form', '' ), true ) ) {
			return false;
		}
		$indices = array();
		$groups  = array();
		$valid   = true;
		$walk    = static function ( array $block ) use ( &$walk, &$indices, &$groups, &$valid, $form ): void {
			foreach ( array(
				'form_control_index'      => 'controls',
				'form_choice_group_index' => 'choice_groups',
			) as $key => $collection ) {
				if ( array_key_exists( $key, $block ) ) {
					$index = $block[ $key ];
					if ( ! is_int( $index ) || ! isset( $form[ $collection ][ $index ] ) ) {
						$valid = false;
						continue;
					}
					if ( 'controls' === $collection ) {
						$valid             = $valid && ! isset( $indices[ $index ] );
						$indices[ $index ] = true;
					} else {
						$valid            = $valid && ! isset( $groups[ $index ] );
						$groups[ $index ] = true;
					}
				}
			}
			foreach ( $block['innerBlocks'] ?? array() as $child ) {
				$walk( $child );
			}
		};
		$walk( $tree[0] );
		return $valid && count( $indices ) === count( $form['controls'] ?? array() ) && count( $groups ) === count( $form['choice_groups'] ?? array() );
	}

	/**
	 * A source label that wraps its control is that field's box, which the
	 * producer's field-box shell already states with the source classes. The
	 * provider caption keeps only the label's text, the provider field
	 * wrapper takes the shell's arrangement as if absent, and the box's
	 * paint stays on the shell alone.
	 *
	 * @param array<string,mixed> $descriptor Field presentation descriptor.
	 * @return array<string,mixed>
	 */
	public static function with_field_box_label( array $descriptor, string $scope, int $index ): array {
		$destinations = array();
		foreach ( self::with_item_facts_on_control( $descriptor['destinations'] ) as $destination ) {
			$part = $destination['part'] ?? null;
			if ( in_array( $part, array( 'control_container', 'wrapping_label_reset' ), true ) ) {
				continue;
			}
			if ( 'label' === $part ) {
				$destination['properties'] = array_values( array_intersect( $destination['properties'], self::LABEL_TEXT_FACTS ) );
			}
			if ( 'control' === $part ) {
				// The field box stretches an auto-width control as the source label
				// did, and keeps its intrinsic width as the box's floor. The
				// provider's percentage width drops that floor, so a row of field
				// boxes would stay on one line where the source wraps.
				$destination['resets']['width'] = 'auto';
			}
			$destinations[] = $destination;
		}
		// The provider field wrapper arranges the caption and control as the
		// source label did; the shell states the rest of that box.
		$destinations[] = array(
			'part'       => 'field_box_wrapper',
			'role'       => 'label',
			// The provider renders the field block's class with a `-wrap` suffix.
			'selector'   => '.' . $scope . ' .' . Static_Site_Importer_Form_Presentation::layout_node_class( $scope, 'control-' . $index ) . '-wrap',
			'properties' => self::FIELD_BOX_ARRANGEMENT_FACTS,
			'resets'     => array(
				'margin'     => '0',
				'padding'    => '0',
				'border'     => '0',
				'background' => 'transparent',
			),
			'priority'   => 'important',
			// The editor field block is `display: contents`; its control box holds the caption and control.
			'editor'     => array( 'retarget' => array( '-wrap', self::provider_markup( 'editor_control' ) ) ),
		);
		$descriptor['destinations'] = $destinations;
		return $descriptor;
	}

	/**
	 * A source `<label>` that wraps its checkbox is the choice field's box,
	 * which the producer's field-box shell already states with the source
	 * classes. The provider choice wrap keeps only the label's arrangement
	 * (the input beside its text, and their alignment), released from any box of its own; the
	 * provider field draws no container fill. The box's paint stays on the
	 * shell alone, so the field is one inset row.
	 *
	 * @param array<string,mixed> $descriptor Field presentation descriptor.
	 * @return array<string,mixed>
	 */
	public static function with_choice_box_label( array $descriptor ): array {
		$destinations = array();
		foreach ( $descriptor['destinations'] as $destination ) {
			$part = $destination['part'] ?? null;
			if ( 'control_container' === $part ) {
				continue;
			}
			if ( 'choice_label_box' === $part ) {
				$destination['properties'] = array_values( array_intersect( $destination['properties'], array( ...self::FIELD_BOX_ARRANGEMENT_FACTS, 'text_align' ) ) );
				$destination['resets']     = array(
					'margin'     => '0',
					'padding'    => '0',
					'border'     => '0',
					'background' => 'transparent',
				);
			}
			$destinations[] = $destination;
		}
		$descriptor['destinations'] = $destinations;
		return $descriptor;
	}

	/** The label facts a checkbox field states itself once its label's own group is gone. */
	private const BARE_CHOICE_LABEL_FACTS = array( 'display', 'box_sizing', 'margin', 'margin_top', 'margin_right', 'margin_bottom', 'margin_left' );

	/**
	 * Whether a checkbox's wrapping `<label>` states nothing its field cannot:
	 * no class of its own, no paint, padding or size, and nothing that
	 * changes at another width or state. Its group would only add a level to
	 * the editor's tree ({@see self::without_bare_choice_labels()}).
	 *
	 * @param array<string,mixed> $form  Form entity.
	 * @param int                 $index Control index.
	 * @param array<string,mixed> $label Topology node of the wrapping label.
	 */
	public static function is_bare_choice_label( array $form, int $index, array $label ): bool {
		$graph = $form['presentation_graph'] ?? array();
		if ( array() !== array_filter( Static_Site_Importer_Form_Presentation::class_tokens( $label ), static fn( string $token ): bool => ! self::is_engine_class( $token ) ) || isset( self::choice_proxies( $graph )[ $index ] ) ) {
			return false;
		}
		foreach ( $graph['variants'] ?? array() as $variant ) {
			if ( ( $variant['index'] ?? null ) === $index && in_array( $variant['role'] ?? null, array( 'label', 'control_container' ), true ) ) {
				return false;
			}
		}
		foreach ( $graph['controls'] ?? array() as $control ) {
			if ( ( $control['index'] ?? null ) === $index ) {
				$styles = $control['label']['styles'] ?? array();
				return in_array( $styles['display'] ?? 'inline', array( 'block', 'inline-block' ), true )
					&& array() === array_diff_key( $styles, array_flip( array( ...self::BARE_CHOICE_LABEL_FACTS, ...self::LABEL_TEXT_FACTS ) ) );
			}
		}
		return false;
	}

	/**
	 * Replace each bare choice label's group with the checkbox field it holds.
	 *
	 * @param array<string,mixed> $block   Substituted readable block.
	 * @param array<int,string>   $classes Field class of each bare choice label, by control index.
	 * @return array{0:array<string,mixed>,1:array<int,true>} The block, and the controls whose group went.
	 */
	public static function without_bare_choice_labels( array $block, array $classes ): array {
		$removed = array();
		foreach ( $block['innerBlocks'] ?? array() as $key => $child ) {
			list( $child, $below ) = self::without_bare_choice_labels( $child, $classes );
			$removed              += $below;
			$field                 = $child['innerBlocks'][0] ?? array();
			$tokens                = explode( ' ', (string) ( $field['attrs']['className'] ?? '' ) );
			$index                 = array_key_first( array_intersect( $classes, $tokens ) );
			if ( null !== $index && 'core/group' === ( $child['blockName'] ?? '' ) && 1 === count( $child['innerBlocks'] )
				&& array( 'className' ) === array_keys( $child['attrs'] ?? array() )
				&& array() === array_filter( explode( ' ', (string) $child['attrs']['className'] ), static fn( string $token ): bool => ! self::is_engine_class( $token ) ) ) {
				$child             = $field;
				$removed[ $index ] = true;
			}
			$block['innerBlocks'][ $key ] = $child;
		}
		return array( $block, $removed );
	}

	/** Whether the producer added this class: a compiled selector's, or the marker of a plain `<label>`. */
	private static function is_engine_class( string $token ): bool {
		return str_starts_with( $token, BoxTree::RULE_MATCH_CLASS_PREFIX ) || str_starts_with( $token, 'blocks-engine-source-label-' );
	}

	/**
	 * The choice wrap in place of its bare label's group: the wrap takes the
	 * label's box, and the field around it draws none, so the wrap sits in the
	 * source parent as the label did. The editor's field block draws none either.
	 *
	 * @param array<string,mixed> $descriptor Field presentation descriptor.
	 * @return array<string,mixed>
	 */
	public static function with_bare_choice_label( array $descriptor, string $scope, int $index ): array {
		$descriptor['destinations'][] = array(
			'part'       => 'bare_choice_field',
			'role'       => 'label',
			'selector'   => '.' . $scope . ' .' . Static_Site_Importer_Form_Presentation::layout_node_class( $scope, 'field-' . $index ) . '-wrap',
			'properties' => array(),
			'resets'     => array( 'display' => 'contents' ),
			'editor'     => array( 'drop' => true ),
		);
		return $descriptor;
	}

	/**
	 * The paint a custom-drawn checkbox's source hides on its input and draws
	 * on a sibling proxy instead. The provider has no proxy element, so its own
	 * checkbox input becomes that box: native appearance and the source's
	 * hiding released, the proxy's reported box on the input, and its checked
	 * paint on the input's checked state.
	 */
	private const CHOICE_PROXY_RESETS = array(
		'appearance'    => 'none',
		'opacity'       => '1',
		'visibility'    => 'visible',
		'clip-path'     => 'none',
		// The provider nudges its choice inputs down and anchors its own check
		// mark to that nudge. The proxy sits where the source centres it, so the
		// input releases the nudge and stays the check mark's containing block.
		'position'      => 'relative',
		'inset'         => 'auto',
		'transform'     => 'none',
		// A proxy element's defaults, which the provider checkbox lacks.
		'box-sizing'    => 'content-box',
		'border'        => '0',
		'border-radius' => '0',
		'background'    => 'transparent',
		'margin'        => '0',
		'padding'       => '0',
		'min-width'     => '0',
		'min-height'    => '0',
		'flex'          => 'none',
	);

	/**
	 * Draw the provider checkbox input as the source's reported visual proxy.
	 *
	 * @param array<string,mixed> $descriptor Field presentation descriptor.
	 * @return array<string,mixed>
	 */
	public static function with_choice_proxy( array $descriptor ): array {
		foreach ( $descriptor['destinations'] as &$destination ) {
			if ( 'checkbox_control' !== ( $destination['part'] ?? null ) ) {
				continue;
			}
			$destination = self::choice_proxy_destination( $destination );
		}
		unset( $destination );
		$descriptor['has_presentation'] = true;
		return $descriptor;
	}

	/**
	 * A provider input destination that draws the input as its source proxy.
	 *
	 * @param array<string,mixed> $destination Input destination.
	 * @return array<string,mixed>
	 */
	public static function choice_proxy_destination( array $destination ): array {
		// The input is the proxy's box, so it carries the proxy's whole box vocabulary.
		$destination['properties'] = array_values( array_intersect( self::CHOICE_PROXY_FACTS, array_keys( Static_Site_Importer_Form_Presentation_Overlay::presentation_property_map() ) ) );
		$destination['resets']     = self::CHOICE_PROXY_RESETS;
		$destination['checked']    = $destination['selector'] . ':checked';
		return $destination;
	}

	/** The proxy box facts the provider input takes. */
	private const CHOICE_PROXY_FACTS = array(
		'background',
		'background_color',
		'background_image',
		'background_position',
		'background_repeat',
		'background_size',
		'border',
		'border_color',
		'border_style',
		'border_width',
		'border_top_color',
		'border_right_color',
		'border_bottom_color',
		'border_left_color',
		'border_top_style',
		'border_right_style',
		'border_bottom_style',
		'border_left_style',
		'border_top_width',
		'border_right_width',
		'border_bottom_width',
		'border_left_width',
		'border_radius',
		'border_top_left_radius',
		'border_top_right_radius',
		'border_bottom_right_radius',
		'border_bottom_left_radius',
		'box_sizing',
		'color',
		'flex',
		'flex_shrink',
		'height',
		'width',
		'min_height',
		'min_width',
		'margin',
		'margin_top',
		'margin_right',
		'margin_bottom',
		'margin_left',
		'margin_block_start',
		'margin_block_end',
		'margin_inline_start',
		'margin_inline_end',
	);

	/**
	 * Controls whose source hides the input behind a reported visual proxy.
	 *
	 * @param array<string,mixed> $graph Presentation graph.
	 * @return array<int,true>
	 */
	public static function choice_proxies( array $graph ): array {
		$indices = array();
		foreach ( $graph['controls'] ?? array() as $control ) {
			if ( is_int( $control['index'] ?? null ) && is_array( $control['control_proxy']['styles'] ?? null ) && array() !== $control['control_proxy']['styles'] ) {
				$indices[ $control['index'] ] = true;
			}
		}
		return $indices;
	}

	/**
	 * The proxy's facts as the provider input's own: its box is the control
	 * role, its checked paint the control's checked state. The input's own
	 * hidden paint and positioning describe an element the provider draws as
	 * the proxy, so they leave the graph.
	 *
	 * @param array<string,mixed> $graph   Presentation graph.
	 * @param array<int,true>     $indices Controls drawn as their proxy.
	 * @return array<string,mixed>
	 */
	public static function choice_proxy_presentation( array $graph, array $indices ): array {
		$glyphs = array();
		$bytes  = 0;
		foreach ( $graph['controls'] ?? array() as $control ) {
			$glyph = isset( $indices[ $control['index'] ?? -1 ] ) ? self::choice_proxy_glyph( $control['control_proxy']['glyph'] ?? null ) : null;
			if ( null !== $glyph ) {
				$glyphs[ $control['index'] ] = $glyph;
				$bytes                      += strlen( (string) $glyph['rest'] ) + ( $glyph['checked'] === $glyph['rest'] ? 0 : strlen( (string) $glyph['checked'] ) );
			}
		}
		if ( $bytes > self::MAX_GLYPHS_BYTES ) {
			$glyphs = array();
		}
		foreach ( $graph['controls'] ?? array() as $key => $control ) {
			if ( isset( $indices[ $control['index'] ?? -1 ] ) ) {
				$proxy = $control['control_proxy'];
				unset( $proxy['glyph'] );
				$glyph = $glyphs[ $control['index'] ] ?? null;
				if ( null !== $glyph ) {
					// The glyph shows at rest only when the producer says it does.
					if ( null !== $glyph['rest'] ) {
						$proxy['styles'] = self::with_glyph_paint( $proxy['styles'], $glyph['rest'], $glyph['size'] );
					}
				}
				$graph['controls'][ $key ]['control'] = $proxy;
			}
			unset( $graph['controls'][ $key ]['control_proxy'] );
		}
		$variants = array();
		$checked  = array();
		foreach ( $graph['variants'] ?? array() as $variant ) {
			$proxied = isset( $indices[ $variant['index'] ?? -1 ] );
			if ( 'control_proxy' === ( $variant['role'] ?? null ) ) {
				if ( $proxied ) {
					$checked[ $variant['index'] ] = true;
					$variants[]                   = self::with_checked_glyph( array( 'role' => 'control' ) + $variant, $glyphs[ $variant['index'] ] ?? null );
				}
				continue;
			}
			if ( ! $proxied || 'control' !== ( $variant['role'] ?? null ) ) {
				$variants[] = $variant;
			}
		}
		// A checkmark whose proxy reports no other checked paint still has a checked state.
		foreach ( array_diff_key( $glyphs, $checked ) as $index => $glyph ) {
			if ( $glyph['checked'] === $glyph['rest'] ) {
				continue;
			}
			$variant = self::with_checked_glyph(
				array(
					'index'       => $index,
					'role'        => 'control',
					'condition'   => array(
						'kind'  => 'state',
						'state' => 'checked',
					),
					'style_patch' => array(),
					'precedence'  => array(),
					'provenance'  => array(),
				),
				$glyph
			);
			if ( array() !== $variant['style_patch'] ) {
				$variants[] = $variant;
			}
		}
		if ( isset( $graph['variants'] ) || array() !== $variants ) {
			$graph['variants'] = $variants;
		}
		return $graph;
	}

	/**
	 * What the pictures of one form's choices may add to its stylesheet, whose
	 * size is bounded. Past it the choices show their text instead.
	 */
	private const MAX_GLYPHS_BYTES = 12288;

	/** The glyph paint properties: the image, centred once at the reported size. */
	private const GLYPH_PAINT = array( 'background_image', 'background_position', 'background_repeat', 'background_size' );

	/**
	 * A reported proxy glyph as the images it paints in each state: its
	 * markup with `currentColor` set to that state's reported colour, or null
	 * where the producer reports it hidden.
	 *
	 * @param mixed $glyph Reported `control_proxy.glyph`.
	 * @return array{size: string, rest: ?string, checked: ?string}|null
	 */
	private static function choice_proxy_glyph( mixed $glyph ): ?array {
		if ( ! is_array( $glyph ) || ! is_string( $glyph['markup'] ?? null ) || ! is_string( $glyph['width'] ?? null ) || ! is_string( $glyph['height'] ?? null ) || ! preg_match( '/^[0-9.]+(?:px|em|rem)$/D', $glyph['width'] ) || ! preg_match( '/^[0-9.]+(?:px|em|rem)$/D', $glyph['height'] ) ) {
			return null;
		}
		$images = array();
		foreach ( array( 'rest', 'checked' ) as $state ) {
			$facts            = $glyph[ $state ] ?? null;
			$images[ $state ] = null;
			if ( ! is_array( $facts ) || true !== ( $facts['visible'] ?? null ) ) {
				continue;
			}
			$color  = $facts['color'] ?? null;
			$markup = is_string( $color ) && Static_Site_Importer_Form_Presentation_Overlay::safe_presentation_value( $color ) ? str_ireplace( 'currentColor', $color, $glyph['markup'] ) : $glyph['markup'];
			$image  = Static_Site_Importer_Form_Presentation_Overlay::glyph_image( $markup );
			if ( ! Static_Site_Importer_Form_Presentation_Overlay::safe_glyph_image( $image ) ) {
				return null;
			}
			$images[ $state ] = $image;
		}
		if ( null === $images['rest'] && null === $images['checked'] ) {
			return null;
		}
		return array(
			'size'    => $glyph['width'] . ' ' . $glyph['height'],
			'rest'    => $images['rest'],
			'checked' => $images['checked'],
		);
	}

	/**
	 * Styles with a glyph image painted over the box.
	 *
	 * @param array<string,string> $styles Box styles.
	 * @param string               $image  Glyph image.
	 * @param string               $size   Glyph size.
	 * @return array<string,string>
	 */
	private static function with_glyph_paint( array $styles, string $image, string $size ): array {
		return array_merge(
			$styles,
			array(
				'background_image'    => $image,
				'background_position' => 'center',
				'background_repeat'   => 'no-repeat',
				'background_size'     => $size,
			)
		);
	}

	/**
	 * The checked patch with the glyph's checked image, or with the resting
	 * image released when the glyph hides while checked. Glyph facts follow
	 * the patch's own paint, so a checked `background` shorthand keeps them.
	 *
	 * @param array<string,mixed>                                        $variant Checked control variant.
	 * @param array{size: string, rest: ?string, checked: ?string}|null $glyph   Glyph images.
	 * @return array<string,mixed>
	 */
	private static function with_checked_glyph( array $variant, ?array $glyph ): array {
		if ( null === $glyph ) {
			return $variant;
		}
		if ( null !== $glyph['checked'] ) {
			$variant['style_patch'] = self::with_glyph_paint( $variant['style_patch'], $glyph['checked'], $glyph['size'] );
		} elseif ( null !== $glyph['rest'] ) {
			$variant['style_patch']['background_image'] = 'none';
		} else {
			return $variant;
		}
		// Rank the glyph after every checked fact, so no checked shorthand resets it.
		$last = array(
			'source_order' => 0,
			'specificity'  => 0,
			'important'    => false,
		);
		foreach ( $variant['precedence'] ?? array() as $fact ) {
			if ( is_array( $fact ) ) {
				$last['source_order'] = max( $last['source_order'], (int) ( $fact['source_order'] ?? 0 ) );
				$last['specificity']  = max( $last['specificity'], (int) ( $fact['specificity'] ?? 0 ) );
				$last['important']    = $last['important'] || true === ( $fact['important'] ?? false );
			}
		}
		++$last['source_order'];
		foreach ( self::GLYPH_PAINT as $property ) {
			if ( isset( $variant['style_patch'][ $property ] ) ) {
				$variant['precedence'][ str_replace( '_', '-', $property ) ] = $last;
			}
		}
		return $variant;
	}

	/**
	 * The provider renders its caption before every control. A source caption
	 * that follows its control is restored to that place: the field box lays
	 * its children out in a column, and the caption is ordered after the
	 * control and keeps the full row a block caption has.
	 *
	 * @param array<string,mixed> $descriptor Field presentation descriptor.
	 * @param bool                $field_box  Whether the wrapping label already arranges the field box.
	 * @return array<string,mixed>
	 */
	public static function with_caption_after_control( array $descriptor, string $scope, int $index, bool $field_box ): array {
		// The provider renders the field block's class with a `-wrap` suffix.
		$wrapper = '.' . $scope . ' .' . Static_Site_Importer_Form_Presentation::layout_node_class( $scope, 'control-' . $index ) . '-wrap';
		if ( ! $field_box ) {
			$descriptor['destinations'][] = array(
				'part'       => 'caption_after_control_box',
				'role'       => 'label',
				'selector'   => $wrapper,
				'properties' => array(),
				'resets'     => array(
					'display'        => 'flex',
					'flex-direction' => 'column',
					'align-items'    => 'flex-start',
				),
				// The editor field block is `display: contents`; its control box holds the caption and control.
				'editor'     => array( 'retarget' => array( '-wrap', self::provider_markup( 'editor_control' ) ) ),
			);
		}
		$descriptor['destinations'][] = array(
			'part'       => 'caption_after_control',
			'role'       => 'label',
			'selector'   => $wrapper . ' > label',
			'properties' => array(),
			'resets'     => array(
				'order'      => '1',
				'align-self' => 'stretch',
			),
			// The editor caption is the label block inside that control box.
			'editor'     => array( 'retarget' => array( '-wrap > label', self::provider_markup( 'editor_label' ) ) ),
		);
		$descriptor['has_presentation'] = true;
		return $descriptor;
	}

	/**
	 * Lay a single checkbox and its label out as the source row did.
	 *
	 * The provider nests the pair in a choice wrap inside the field wrapper; a
	 * retained source wrapper (`.ssi-field-row`) can sit between the two, and
	 * the field wrapper holds exactly one choice wrap, so the selector descends.
	 *
	 * @param array<string,mixed>  $descriptor   Presentation descriptor.
	 * @param array<string,string> $declarations Source row arrangement.
	 * @return array<string,mixed>
	 */
	public static function with_checkbox_layout( array $descriptor, string $scope, int $index, array $declarations ): array {
		$descriptor['destinations'][]   = array(
			'part'       => 'checkbox_layout',
			'role'       => 'label',
			'selector'   => '.' . $scope . ' .' . Static_Site_Importer_Form_Presentation::layout_node_class( $scope, 'control-' . $index ) . '-wrap' . self::provider_markup( 'checkbox_wrap' ),
			'properties' => array(),
			'resets'     => $declarations,
		);
		$descriptor['has_presentation'] = true;
		return $descriptor;
	}

	/**
	 * Give each laid-out checkbox a label row, so its layout destination
	 * compiles even when the source states no label paint.
	 *
	 * @param array<string,mixed> $graph   Presentation graph.
	 * @param array<int,mixed>    $indices Controls with a checkbox layout.
	 * @return array<string,mixed>
	 */
	public static function with_checkbox_layout_rows( array $graph, array $indices ): array {
		$graph['controls'] = $graph['controls'] ?? array();
		foreach ( array_keys( $indices ) as $index ) {
			$key = array_search( $index, array_map( static fn( $control ) => $control['index'] ?? null, $graph['controls'] ), true );
			if ( false === $key ) {
				$graph['controls'][] = array(
					'index' => $index,
					'label' => array( 'styles' => array() ),
				);
			} elseif ( ! is_array( $graph['controls'][ $key ]['label']['styles'] ?? null ) ) {
				$graph['controls'][ $key ]['label']['styles'] = array();
			}
		}
		return $graph;
	}

	/**
	 * The presentation facts of each field-box label the provider carries: its
	 * text on the caption, its arrangement on the field wrapper. The shell
	 * states the rest of that box.
	 *
	 * @param array<string,mixed> $graph   Presentation graph.
	 * @param array<int,true>     $indices Controls whose label is their field box.
	 * @return array<string,mixed>
	 */
	public static function field_box_presentation( array $graph, array $indices ): array {
		// The producer reports a wrapping label's opacity only from its text element.
		$text = array_flip( array( ...self::LABEL_TEXT_FACTS, 'opacity', ...self::FIELD_BOX_ARRANGEMENT_FACTS ) );
		foreach ( $graph['controls'] ?? array() as $key => $control ) {
			if ( isset( $indices[ $control['index'] ?? -1 ] ) ) {
				unset( $graph['controls'][ $key ]['control_container'] );
				if ( is_array( $control['label']['styles'] ?? null ) ) {
					$graph['controls'][ $key ]['label']['styles'] = array_intersect_key( $control['label']['styles'], $text );
				}
			}
		}
		foreach ( $graph['variants'] ?? array() as $key => $variant ) {
			if ( isset( $indices[ $variant['index'] ?? -1 ] ) && in_array( $variant['role'] ?? null, array( 'label', 'control_container' ), true ) ) {
				$patch = 'label' === $variant['role'] ? array_intersect_key( $variant['style_patch'] ?? array(), $text ) : array();
				if ( array() === $patch ) {
					unset( $graph['variants'][ $key ] );
				} else {
					$graph['variants'][ $key ]['style_patch'] = $patch;
				}
			}
		}
		if ( isset( $graph['variants'] ) ) {
			$graph['variants'] = array_values( $graph['variants'] );
		}
		// The label box is the field's container: the shell paints it.
		if ( isset( $graph['control_containers'] ) ) {
			$graph['control_containers'] = array_values( array_filter( $graph['control_containers'], static fn( $container ): bool => ! isset( $indices[ is_array( $container ) ? ( $container['index'] ?? -1 ) : -1 ] ) ) );
		}
		return $graph;
	}

	/**
	 * A source button's offset from its place. The wrapper takes that place, so
	 * the offset (and a percentage resolved against it) moves the wrapper once;
	 * on the link it would resolve against the wrapper and shift a second time.
	 */
	private const SUBMIT_OFFSET_FACTS = array( 'position', 'inset', 'top', 'right', 'bottom', 'left', 'transform', 'z_index' );

	/**
	 * The source submit is one element, both the item its layout box places
	 * and the painted button; core/button splits it into a wrapper and a link.
	 * The wrapper takes the source button's place: it carries the source
	 * carrier identities (or legacy source classes), so rules that place or size the button reach
	 * it, with the button's own box (an inline-block by default) and none of
	 * its paint. The link fills the wrapper and keeps the paint.
	 *
	 * @param array<string,mixed> $descriptor        Submit presentation descriptor.
	 * @param bool                $shrinks_to_content Whether the source box is as wide as its content.
	 * @return array<string,mixed>
	 */
	public static function with_source_box_submit_wrapper( array $descriptor, bool $shrinks_to_content = false ): array {
		foreach ( $descriptor['destinations'] as $index => $destination ) {
			$part = $destination['part'] ?? null;
			if ( 'submit_wrapper' === $part ) {
				$descriptor['destinations'][ $index ]['properties'] = array_merge( $destination['properties'], array( 'grid_column', 'grid_row', 'grid_area' ), self::SUBMIT_OFFSET_FACTS );
				$descriptor['destinations'][ $index ]['resets']     = array(
					'display'     => 'inline-block',
					// The provider's editor caps every field block at 100%; a source
					// button's own max-width replaces this reset.
					'max-width'   => 'none',
					'padding'     => '0',
					'border'      => '0',
					'background'  => 'transparent',
					// The provider's editor sets the button block's line-height.
					'line-height' => 'inherit',
				);
				if ( $shrinks_to_content ) {
					$descriptor['destinations'][ $index ]['resets']['width'] = 'fit-content';
				}
			} elseif ( in_array( $part, array( 'submit_link', 'submit_element' ), true ) ) {
				$descriptor['destinations'][ $index ]['properties'] = array_values( array_diff( $destination['properties'], array( 'grid_column', 'grid_row', 'grid_area' ), self::SUBMIT_OFFSET_FACTS ) );
				// The editor repeats the wrapper classes on its RichText link.
				// Keep the button paint above the wrapper's box neutralization.
				$descriptor['destinations'][ $index ]['priority'] = 'important';
				$descriptor['destinations'][ $index ]['resets']  += array(
					// A block <button> still shrinks to its content. The button's own
					// display fact reaches the link too, blockified on compile, and
					// leaves this reset standing for every non-flex, non-grid button.
					'display' => 'block',
					'width'   => '100%',
					'margin'  => '0',
				);
			}
		}
		// Source classes also reach this wrapper for native item placement.
		// Their paint (including padding) must only reach the inner button,
		// even when the imported stylesheet scopes those classes more tightly.
		foreach ( $descriptor['destinations'] as $destination ) {
			if ( 'submit_wrapper' === ( $destination['part'] ?? null ) ) {
				$descriptor['destinations'][] = array(
					'part'       => 'source_button_slot',
					'editor'     => array(),
					'role'       => 'control',
					'selector'   => $destination['selector'] . '-destination-slot',
					'properties' => array(),
					'resets'     => array( 'display' => 'contents' ),
					'priority'   => 'important',
				);
				$descriptor['destinations'][] = array(
					'part'       => 'source_submit_wrapper_paint_reset',
					'role'       => 'control',
					'selector'   => $destination['selector'],
					'properties' => array(),
					'resets'     => array(
						'padding'    => '0',
						'border'     => '0',
						'background' => 'transparent',
					),
					'priority'   => 'important',
					// Editor RichText repeats the wrapper's classes on the link.
					// Its existing normal-priority resets let link paint win there.
					'editor'     => array(
						'drop' => true,
					),
				);
				break;
			}
		}
		return $descriptor;
	}

	/** Layout-graph item facts and the presentation properties that carry them. */
	private const ITEM_PLACEMENT_FACTS = array(
		'column'       => 'grid_column',
		'row'          => 'grid_row',
		'area'         => 'grid_area',
		'align_self'   => 'align_self',
		'justify_self' => 'justify_self',
	);

	/**
	 * Carry a control's own placement on the provider wrapper in its place.
	 *
	 * The source rule still reaches the inner control, which is no longer the
	 * item of the source container: its provider wrapper is. The layout graph's
	 * base and responsive placement therefore join the control's presentation,
	 * which the descriptor routes to that wrapper.
	 *
	 * @param array<string,mixed>            $form        Form entity.
	 * @param array<int,array<string,mixed>> $descriptors Presentation descriptors by control index.
	 * @return array<string,mixed> Presentation graph.
	 */
	public static function with_control_item_placement( array $form, array $descriptors ): array {
		$graph = is_array( $form['presentation_graph'] ?? null ) ? $form['presentation_graph'] : array();
		foreach ( $form['layout_graph']['nodes'] ?? array() as $node ) {
			$index  = self::placed_control_index( $form, $descriptors, is_array( $node ) ? ( $node['id'] ?? null ) : null );
			$styles = self::item_placement( is_array( $node ) ? ( $node['layout'] ?? null ) : null );
			if ( null === $index || array() === $styles ) {
				continue;
			}
			$entry = null;
			foreach ( $graph['controls'] ?? array() as $position => $row ) {
				if ( ( $row['index'] ?? null ) === $index ) {
					$entry = $position;
					break;
				}
			}
			if ( null === $entry ) {
				$graph['controls'][] = array( 'index' => $index );
				$entry               = array_key_last( $graph['controls'] );
			}
			$role               = $graph['controls'][ $entry ]['control'] ?? array();
			$role['styles']     = array_merge( is_array( $role['styles'] ?? null ) ? $role['styles'] : array(), $styles );
			$role['provenance'] = is_array( $role['provenance'] ?? null ) ? $role['provenance'] : array();

			$graph['controls'][ $entry ]['control'] = $role;
		}
		foreach ( $form['layout_graph']['variants'] ?? array() as $variant ) {
			$index  = self::placed_control_index( $form, $descriptors, $variant['node'] ?? null );
			$styles = self::item_placement( $variant['layout_patch'] ?? null );
			if ( null === $index || array() === $styles ) {
				continue;
			}
			$graph['variants'][] = array(
				'index'       => $index,
				'role'        => 'control',
				'condition'   => $variant['condition'],
				'style_patch' => $styles,
			);
		}
		return $graph;
	}

	/**
	 * The layout node of the wrapper the provider form replaces inside the
	 * source form, when that wrapper is an item of a flex or grid row the page
	 * keeps.
	 *
	 * A form that also holds copy beside its controls stays a page group, and
	 * the producer binds the provider to the wrapper around the controls
	 * alone. The readable root then holds that wrapper as its only child, so
	 * the child's source classes name a wrapper below the form's own children.
	 *
	 * @param array<string,mixed> $form Provider form manifest row.
	 * @return array<string,mixed>|null
	 */
	public static function control_slot( array $form ): ?array {
		$children = $form['readable_blocks'][0]['innerBlocks'] ?? array();
		$opening  = 1 === count( $children ) ? ( $children[0]['innerContent'][0] ?? null ) : null;
		if ( ! is_string( $opening ) ) {
			return null;
		}
		$tag = new WP_HTML_Tag_Processor( $opening );
		if ( ! $tag->next_tag() ) {
			return null;
		}
		$classes = Static_Site_Importer_Form_Presentation::class_tokens( array( 'class' => (string) $tag->get_attribute( 'class' ) ) );
		$nodes   = array_column( is_array( $form['layout_graph']['nodes'] ?? null ) ? $form['layout_graph']['nodes'] : array(), null, 'id' );
		$matches = array();
		$control = current( array_filter( array_keys( $nodes ), static fn( $node ): bool => str_starts_with( (string) $node, 'control-' ) ) );
		$id      = $nodes[ $control ]['parent'] ?? null;
		while ( is_string( $id ) && 'form' !== $id && isset( $nodes[ $id ] ) ) {
			$source = $nodes[ $id ]['source']['classes'] ?? array();
			if ( array() !== $source && array() === array_diff( $source, $classes ) ) {
				$matches[] = $id;
			}
			$id = $nodes[ $id ]['parent'] ?? null;
		}
		if ( false === $control ) {
			// Controls that state no layout have no node; the wrapper still has.
			foreach ( $nodes as $id => $node ) {
				$source = $node['source']['classes'] ?? array();
				if ( 'form' !== $id && array() !== $source && array() === array_diff( $source, $classes ) ) {
					$matches[] = $id;
				}
			}
		}
		// Ancestors that share the classes leave the slot undecided.
		$parent = 1 === count( $matches ) ? ( $nodes[ $matches[0] ]['parent'] ?? 'form' ) : 'form';
		if ( 'form' === $parent && ( array() === $matches || ! self::page_keeps_form( $form, $nodes[ $matches[0] ] ) ) ) {
			return null;
		}
		$displays = array( $nodes[ $parent ]['layout']['display'] ?? null );
		foreach ( $form['layout_graph']['variants'] ?? array() as $variant ) {
			if ( $parent === $variant['node'] ) {
				$displays[] = $variant['layout_patch']['display'] ?? null;
			}
		}
		return array() !== array_intersect( $displays, array( 'flex', 'inline-flex', 'grid', 'inline-grid' ) ) ? $nodes[ $matches[0] ] : null;
	}

	/**
	 * Whether the provider replaces a wrapper that is the form's own child, so
	 * the page keeps the form around it (a form that draws its background with
	 * an element beside its fields). The replaced block is then the wrapper's.
	 *
	 * @param array<string,mixed> $form Provider form manifest row.
	 * @param array<string,mixed> $slot Layout node of the form's child.
	 */
	private static function page_keeps_form( array $form, array $slot ): bool {
		$tag = new WP_HTML_Tag_Processor( (string) ( $form['bindings'][0]['search_block_markup'] ?? '' ) );
		if ( ! $tag->next_tag() ) {
			return false;
		}
		$replaced = Static_Site_Importer_Form_Presentation::class_tokens( array( 'class' => (string) $tag->get_attribute( 'class' ) ) );
		$own      = array_column( $form['layout_graph']['nodes'], null, 'id' )['form']['source']['classes'] ?? array();
		return array() === array_diff( $slot['source']['classes'], $replaced ) && ( array() === $own || array() !== array_diff( $own, $replaced ) );
	}

	/**
	 * The layout nodes of the block the provider form replaces when the page
	 * keeps the form around that block, or none when the provider form
	 * replaces the form itself.
	 *
	 * The producer's readable root is the form in both cases. Its only child is
	 * the replaced block when the form stays on the page, which already saves
	 * the form's box, id and classes there. The readable root is still needed
	 * when a rule reaches that child as a direct child of the form: the
	 * provider's own element comes between the two on the page.
	 *
	 * @param array<string,mixed> $form Provider form manifest row.
	 * @param array<string,mixed> $root Readable root block.
	 * @return list<string>
	 */
	public static function kept_form_slots( array $form, array $root ): array {
		$children = $root['innerBlocks'] ?? array();
		if ( 1 !== count( $children ) || 'core/group' !== ( $children[0]['blockName'] ?? '' ) ) {
			return array();
		}
		$replaced = self::opening_identity( $form['bindings'][0]['search_block_markup'] ?? null );
		$own      = self::opening_identity( $root['innerContent'][0] ?? null );
		$slot     = self::opening_identity( $form['readable_blocks'][0]['innerBlocks'][0]['innerContent'][0] ?? null );
		if ( array() === $slot || array() !== array_diff( $slot, $replaced ) || array() === array_diff( $own, $replaced ) || self::has_form_child_rule( $form ) ) {
			return array();
		}
		$slots = array();
		foreach ( $form['layout_graph']['nodes'] ?? array() as $node ) {
			$classes = $node['source']['classes'] ?? array();
			if ( 'form' !== $node['id'] && 'control' !== ( $node['kind'] ?? '' ) && array() !== $classes && array() === array_diff( $classes, $slot ) ) {
				$slots[] = (string) $node['id'];
			}
		}
		return $slots;
	}

	/**
	 * The id and the classes of the element a block's saved markup opens with.
	 *
	 * @return list<string>
	 */
	private static function opening_identity( mixed $markup ): array {
		$tag = new WP_HTML_Tag_Processor( is_string( $markup ) ? $markup : '' );
		if ( ! $tag->next_tag() ) {
			return array();
		}
		$id      = $tag->get_attribute( 'id' );
		$classes = Static_Site_Importer_Form_Presentation::class_tokens( array( 'class' => (string) $tag->get_attribute( 'class' ) ) );
		return array_merge( is_string( $id ) && '' !== $id ? array( '#' . $id ) : array(), array_values( array_diff( $classes, array( 'wp-block-group' ) ) ) );
	}

	/**
	 * Whether a rule of the form's layout or presentation names a direct child
	 * of the form.
	 *
	 * @param array<string,mixed> $form Provider form manifest row.
	 */
	private static function has_form_child_rule( array $form ): bool {
		$source = array_column( $form['layout_graph']['nodes'] ?? array(), null, 'id' )['form']['source'] ?? array();
		$names  = array( '(?<![\w.#-])form(?![\w-])', '(?<![\w)\]])\*' );
		foreach ( $source['classes'] ?? array() as $name ) {
			$names[] = '\.' . preg_quote( $name, '/' ) . '(?![\w-])';
		}
		if ( '' !== (string) ( $source['id'] ?? '' ) ) {
			$id      = preg_quote( $source['id'], '/' );
			$names[] = '#' . $id . '(?![\w-])';
			$names[] = '\[id=["\']?' . $id . '["\']?\]';
		}
		$pattern = '/(?:' . implode( '|', $names ) . ')[^\s>+~,]*\s*>/i';
		$states  = static function ( array $facts ) use ( &$states, $pattern ): bool {
			foreach ( $facts as $key => $value ) {
				// A node's `source` locates its element; it states no rule.
				if ( 'source' !== $key && ( is_array( $value ) ? $states( $value ) : 'selector' === $key && is_string( $value ) && 1 === preg_match( $pattern, $value ) ) ) {
					return true;
				}
			}
			return false;
		};
		return $states( array( $form['layout_graph'] ?? array(), $form['presentation_graph'] ?? array() ) );
	}


	/**
	 * Hook the readable root's only child, the control slot, for the overlay.
	 *
	 * @param array<string,mixed> $root       Substituted readable root block.
	 * @param string              $class_name Slot presentation hook.
	 * @return array<string,mixed>
	 */
	public static function with_control_slot_hook( array $root, string $class_name ): array {
		$slot                   = self::with_element_class( $root['innerBlocks'][0], $class_name );
		$slot['innerHTML']      = implode( '', array_filter( $slot['innerContent'], 'is_string' ) );
		$root['innerBlocks'][0] = $slot;
		return $root;
	}

	/**
	 * Add one class to an element a block saves: a layout shell saves its
	 * classes on its wrappers, any other block as its className.
	 *
	 * @param array<string,mixed> $block      Readable block.
	 * @param string              $class_name Class to add.
	 * @param int                 $wrapper    Which of a layout shell's wrappers takes it, outermost first.
	 * @return array<string,mixed>
	 */
	private static function with_element_class( array $block, string $class_name, int $wrapper = 0 ): array {
		if ( ! isset( $block['attrs']['wrappers'][ $wrapper ] ) ) {
			return self::with_saved_class( $block, $class_name );
		}
		$tag = new WP_HTML_Tag_Processor( (string) $block['innerContent'][0] );
		for ( $depth = 0; $depth <= $wrapper; ++$depth ) {
			if ( ! $tag->next_tag() ) {
				return $block;
			}
		}
		$tag->add_class( $class_name );
		$block['innerContent'][0] = $tag->get_updated_html();

		$block['attrs']['wrappers'][ $wrapper ]['attributes']['class'] = trim( ( $block['attrs']['wrappers'][ $wrapper ]['attributes']['class'] ?? '' ) . ' ' . $class_name );
		return $block;
	}

	/** The control a layout node stands for, when a provider wrapper takes its place. */
	private static function placed_control_index( array $form, array $descriptors, mixed $node_id ): ?int {
		if ( ! is_string( $node_id ) || ! preg_match( '/^control-([0-9]+)$/D', $node_id, $match ) ) {
			return null;
		}
		$index   = (int) $match[1];
		$control = $form['controls'][ $index ] ?? array();
		$placed  = 'submit' === ( $control['type'] ?? '' )
			? ! empty( $control['control_carrier_classes'] )
			: array() !== array_intersect( array( 'field_wrapper_item', 'select_wrapper_item' ), array_column( $descriptors[ $index ]['destinations'] ?? array(), 'part' ) );
		return $placed ? $index : null;
	}

	/** @return array<string,string> */
	private static function item_placement( mixed $layout ): array {
		$styles = array();
		foreach ( is_array( $layout ) ? array_intersect_key( self::ITEM_PLACEMENT_FACTS, $layout ) : array() as $fact => $property ) {
			$styles[ $property ] = $layout[ $fact ];
		}
		return $styles;
	}

	/** Preserve saved wrapper fragments, changing only their child slots. */
	public static function substitute( array $block, Static_Site_Importer_Form_Plan_State $state, string $parent_name = '' ): ?array {
		if ( isset( $block['form_choice_group_index'] ) ) {
			return self::choice_field( $block, $state );
		}
		if ( isset( $block['form_control_index'] ) ) {
			$index = $block['form_control_index'];
			if ( isset( $state->suppressed_controls[ $index ] ) || ! isset( $state->field_blocks[ $index ] ) ) {
				return self::handoff_caption( $block, $state );
			}
			$field = $state->field_blocks[ $index ];
			// A choice group's label is its caption; the first choice's own label is an option.
			if ( ! isset( $state->radio_groups['groups'][ $index ] ) && 'control' === ( $block['form_field']['kind'] ?? null ) && is_string( $block['form_field']['label'] ?? null ) ) {
				$framed = self::with_label_text_frame( $field, $block['form_field']['label'] );
				if ( $framed !== $field ) {
					self::release_label_frame_height( $state, $index );
				}
				$field = self::with_label_markup( $framed, $block['form_field']['label'] );
			}
			if ( isset( $state->radio_groups['groups'][ $index ], self::group_caption_rows( $state )[ $index ] ) ) {
				$field = self::with_group_caption( $field, $state, $index );
			}
			if ( 'core/button' === $field['name'] && preg_match_all( '/(?:^|\s)ssi-source-submit--(\S+)/', $field['attrs']['className'] ?? '', $source ) ) {
				// The wrapper is the source button's box (with_source_box_submit_wrapper()).
				$field['attrs']['className'] .= ' ' . implode( ' ', $source[1] );
			}
			// The source control can occupy a group or a captured layout-shell
			// slot. Core buttons require their own immediate buttons parent.
			if ( 'core/button' === $field['name'] && 'core/buttons' !== $parent_name ) {
				$field = array(
					'name'        => 'core/buttons',
					// Keep the required editor parent without introducing a new
					// layout item: the button wrapper still owns the source box.
					'attrs'       => array( 'className' => trim( self::button_slot_class( $field ) . ' ' . implode( ' ', $field['control_carrier_classes'] ?? array() ) ) ),
					'innerBlocks' => array( $field ),
				);
			}
			return self::parsed_block( $field );
		}
		// A step form's panel is never one field's box, whatever it holds.
		if ( isset( $block['form_step_role'] ) ) {
			return self::group_field( $block, $state );
		}
		$member = self::radio_member_slot( $block, $state );
		if ( null !== $member ) {
			return self::substitute( $member, $state, $parent_name );
		}
		if ( isset( $block['form_control_box'] ) && is_int( $block['form_control_box'] ) ) {
			return self::control_box_field( $block, $state, $parent_name );
		}
		$composite = self::composite_control_box_index( $block, $state );
		if ( null !== $composite ) {
			return self::control_box_field( $block, $state, $parent_name, $composite );
		}
		if ( self::is_provider_field_label( $block, $state ) ) {
			return null;
		}
		return self::group_field( $block, $state );
	}

	/**
	 * The caption of a handed-off file input whose row keeps the button that
	 * opens it. The provider has no field for the input, so nothing else
	 * renders the words that name the button. A caption the source does not
	 * show stays out, and one the readable tree holds as its own block is there
	 * already.
	 *
	 * @param array<string,mixed>                  $block Readable slot of the input.
	 * @param Static_Site_Importer_Form_Plan_State $state Plan state.
	 * @return array<string,mixed>|null
	 */
	private static function handoff_caption( array $block, Static_Site_Importer_Form_Plan_State $state ): ?array {
		$index  = $block['form_control_index'];
		$button = self::handoff_button( $index, $state );
		$html   = is_string( $block['form_field']['label'] ?? null ) ? self::caption_markup( $block['form_field']['label'] ) : '';
		if ( null === $button || '' === $html || self::holds_label_block( $state->form['readable_blocks'], trim( (string) ( $state->form['controls'][ $index ]['id'] ?? '' ) ) ) ) {
			return null;
		}
		// Outside a step form nothing reveals a row the source hides.
		if ( array() === $state->step_form_attributes && false === ( $state->form['controls'][ $index ]['workflow_step']['rendered'] ?? null ) ) {
			return null;
		}
		$styles = array_column( $state->form['presentation_graph']['controls'] ?? array(), null, 'index' )[ $index ]['label']['styles'] ?? array();
		$node   = self::label_node( $state->form, $index );
		$label  = null === $node ? null : self::source_frame_element( $state->form, (string) ( $node['source']['selector'] ?? '' ) );
		if ( 'none' === ( $styles['display'] ?? '' ) || 'hidden' === ( $styles['visibility'] ?? '' ) || in_array( $styles['position'] ?? '', array( 'absolute', 'fixed' ), true ) || ( null !== $label && $label->hasAttribute( 'hidden' ) ) ) {
			return null;
		}
		// The label's own display decides the line only inside the button's own
		// container; anywhere else the caption is a line of its own.
		$state->handoff_captions[ $index ] = null !== $node
			&& ( self::control_ancestors( $state->form, $button )[0] ?? 'form' ) === ( $node['parent'] ?? null )
			&& 'block' !== Static_Site_Importer_Form_Presentation_Descriptor::source_label_text_display( $state->form, $index );

		$class   = Static_Site_Importer_Form_Presentation_Descriptor::presentation_node_class( $state->scope, $index, 'label' );
		$caption = '<p class="wp-block-paragraph ' . $class . '">' . $html . '</p>';
		return array(
			'blockName'    => 'core/paragraph',
			'attrs'        => array( 'className' => $class ),
			'innerBlocks'  => array(),
			'innerHTML'    => $caption,
			'innerContent' => array( $caption ),
		);
	}

	/**
	 * The visible button beside a handed-off file input, in the input's own row.
	 *
	 * @param int                                  $index Control index.
	 * @param Static_Site_Importer_Form_Plan_State $state Plan state.
	 */
	private static function handoff_button( int $index, Static_Site_Importer_Form_Plan_State $state ): ?int {
		$contract = $state->field_contract[ $index ] ?? array();
		if ( isset( $state->suppressed_controls[ $index ] ) || 'handoff' !== ( $contract['decision'] ?? null ) || 'file' !== ( $contract['source']['type'] ?? null ) ) {
			return null;
		}
		$styles = array_column( $state->form['presentation_graph']['controls'] ?? array(), null, 'index' );
		$row    = self::control_ancestors( $state->form, $index );
		foreach ( array( $index + 1, $index - 1 ) as $button ) {
			if ( 'core/button' !== ( $state->field_blocks[ $button ]['name'] ?? null ) || 'button' !== ( $state->controls[ $button ]['type'] ?? null ) || 'none' === ( $styles[ $button ]['control']['styles']['display'] ?? '' ) ) {
				continue;
			}
			// One container holds both, directly or for one of them in a wrapper.
			$other = self::control_ancestors( $state->form, $button );
			if ( $row === $other || ( array() !== $row && in_array( $row[0], $other, true ) ) || ( array() !== $other && in_array( $other[0], $row, true ) ) ) {
				return $button;
			}
		}
		return null;
	}

	/** @return array<int,string> Topology wrappers around a control, innermost first. */
	private static function control_ancestors( array $form, int $index ): array {
		$nodes     = array_column( $form['control_topology']['nodes'] ?? array(), null, 'id' );
		$parent    = $nodes[ 'control-' . $index ]['parent'] ?? null;
		$ancestors = array();
		while ( is_string( $parent ) && isset( $nodes[ $parent ] ) && ! in_array( $parent, $ancestors, true ) ) {
			$ancestors[] = $parent;
			$parent      = $nodes[ $parent ]['parent'] ?? null;
		}
		return $ancestors;
	}

	/** Whether the readable tree holds a control's label as a block of its own. */
	private static function holds_label_block( array $blocks, string $id ): bool {
		foreach ( '' === $id ? array() : $blocks as $block ) {
			if ( in_array( $id, array( $block['attrs']['htmlFor'] ?? null, $block['attrs']['metadata'][ RenderMetadataVocabulary::LABEL_FOR ] ?? null ), true ) || self::holds_label_block( $block['innerBlocks'] ?? array(), $id ) ) {
				return true;
			}
		}
		return false;
	}

	/** The layout node of a control's source label, when the producer states one. */
	private static function label_node( array $form, int $index ): ?array {
		$control = 'control-' . $index;
		foreach ( $form['layout_graph']['nodes'] ?? array() as $node ) {
			if ( 'label' === ( $node['kind'] ?? null ) && ( $node['for_control'] ?? null ) === $control ) {
				return $node;
			}
		}
		return null;
	}

	/**
	 * A caption's inline markup as paragraph content, without a button its label
	 * wraps too. Markup a paragraph cannot hold leaves the caption's text.
	 *
	 * @param string $html Source label content.
	 */
	private static function caption_markup( string $html ): string {
		$html = (string) preg_replace( '#<button\b.*?</button>#is', '', $html );
		$text = trim( (string) preg_replace( '/[\s\x{a0}]+/u', ' ', html_entity_decode( wp_strip_all_tags( (string) preg_replace( '/(?=<)/', ' ', $html ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
		if ( '' === $text ) {
			return '';
		}
		$tags = new WP_HTML_Tag_Processor( trim( $html ) );
		while ( $tags->next_tag() ) {
			if ( ! in_array( $tags->get_tag(), array( 'A', 'ABBR', 'B', 'BR', 'CODE', 'EM', 'I', 'MARK', 'S', 'SMALL', 'SPAN', 'STRONG', 'SUB', 'SUP', 'U' ), true ) ) {
				return esc_html( $text );
			}
			foreach ( $tags->get_attribute_names_with_prefix( '' ) ?? array() as $name ) {
				$value = (string) $tags->get_attribute( $name );
				$safe  = 'href' === $name
					? 1 !== preg_match( '/^(?!https?:|mailto:|tel:)[a-z][a-z0-9+.-]*:/i', (string) preg_replace( '/[\x00-\x20]+/', '', $value ) )
					: in_array( $name, array( 'aria-hidden', 'class', 'dir', 'lang', 'rel', 'style', 'target', 'title' ), true ) || str_starts_with( $name, 'data-blocks-engine-' );
				if ( ! $safe ) {
					$tags->remove_attribute( $name );
				}
			}
		}
		return $tags->get_updated_html();
	}

	/**
	 * Move a handed-off file input's slot, which its caption takes, to where the
	 * source label stands when the button precedes the input.
	 *
	 * @param array<string,mixed>                  $block Readable block.
	 * @param Static_Site_Importer_Form_Plan_State $state Plan state.
	 * @return array<string,mixed>
	 */
	private static function with_handoff_caption_order( array $block, Static_Site_Importer_Form_Plan_State $state ): array {
		foreach ( $block['innerBlocks'] ?? array() as $slot => $child ) {
			$index = $child['form_control_index'] ?? null;
			if ( ! is_int( $index ) || self::handoff_button( $index, $state ) !== $index - 1 || true === ( $state->form['controls'][ $index ]['label_after_control'] ?? null ) ) {
				continue;
			}
			foreach ( array_slice( $block['innerBlocks'], 0, $slot ) as $at => $sibling ) {
				if ( ! in_array( $index - 1, self::control_indices( $sibling ), true ) ) {
					continue;
				}
				$label = self::label_node( $state->form, $index )['order'] ?? null;
				$input = array_column( $state->form['layout_graph']['nodes'] ?? array(), 'order', 'id' )[ 'control-' . $index ] ?? null;
				if ( is_int( $label ) && is_int( $input ) ) {
					// Copy can stand between the label and the button.
					$at = min( $slot, max( 0, $slot - ( $input - $label - 1 ) ) );
				}
				array_splice( $block['innerBlocks'], $slot, 1 );
				array_splice( $block['innerBlocks'], $at, 0, array( $child ) );
				return $block;
			}
		}
		return $block;
	}

	/**
	 * Presentation of the captions kept for handed-off file inputs: the source
	 * label's own, on the paragraph that takes its place.
	 *
	 * @param Static_Site_Importer_Form_Plan_State $state Plan state.
	 * @param array<string,mixed>                  $graph Producer presentation graph.
	 * @return array{descriptors:array<int,array<string,mixed>>,controls:array<int,array<string,mixed>>}
	 */
	public static function handoff_caption_presentation( Static_Site_Importer_Form_Plan_State $state, array $graph ): array {
		$result = array(
			'descriptors' => array(),
			'controls'    => array(),
		);
		$rows   = array_column( $graph['controls'] ?? array(), null, 'index' );
		foreach ( $state->handoff_captions as $index => $same_line ) {
			$label      = $rows[ $index ]['label'] ?? array(
				'styles'     => array(),
				'provenance' => array(),
			);
			$properties = array_keys( Static_Site_Importer_Form_Presentation_Overlay::presentation_property_keys() );
			if ( Static_Site_Importer_Form_Presentation_Descriptor::source_label_wraps_control( $state->form, $index ) ) {
				// The kept label group states the rest of that box.
				$properties = self::LABEL_TEXT_FACTS;
			} elseif ( ! $same_line && str_starts_with( (string) ( $label['styles']['display'] ?? '' ), 'inline' ) ) {
				$properties = array_values( array_diff( $properties, array( 'display' ) ) );
			}
			$result['controls'][]            = array(
				'index' => $index,
				'label' => $label,
			);
			$result['descriptors'][ $index ] = array(
				'has_presentation' => true,
				'destinations'     => array(
					array(
						'part'       => 'handoff_caption',
						'editor'     => array(),
						'role'       => 'label',
						'selector'   => '.' . $state->scope . ' .' . Static_Site_Importer_Form_Presentation_Descriptor::presentation_node_class( $state->scope, $index, 'label' ),
						'properties' => $properties,
						'resets'     => array(
							'margin'  => '0',
							'display' => $same_line ? 'inline' : 'block',
						),
					),
				),
			);
		}
		return $result;
	}

	/**
	 * The producer's captions of the choice groups that became one field, by
	 * the group's first control, with the spacing their source legends state.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private static function group_caption_rows( Static_Site_Importer_Form_Plan_State $state ): array {
		$rows = array_column( $state->form['presentation_graph']['group_captions'] ?? array(), null, 'index' );
		foreach ( $state->radio_option_groups as $group ) {
			$index   = $group['controls'][0];
			$spacing = self::legend_spacing( $state->form, $group['fieldset'] );
			if ( null !== $group['row'] && Static_Site_Importer_Form_Presentation::fills_its_box( $state->form['layout_graph'] ?? null, $group['row'] ) ) {
				// The caption carries the classes of its text's frame, whose own share
				// of the legend's height would be a share of the whole field here.
				$spacing['height'] = 'auto';
			}
			if ( array() !== $spacing ) {
				$rows[ $index ]            = $rows[ $index ] ?? array(
					'index'      => $index,
					'styles'     => array(),
					'provenance' => array(),
				);
				$rows[ $index ]['styles'] += $spacing;
			}
		}
		return array_intersect_key( $rows, $state->radio_groups['groups'] ?? array() );
	}

	/** The hook a choice group's provider caption carries for its source caption's presentation. */
	private static function group_caption_class( string $scope, int $index ): string {
		return Static_Site_Importer_Form_Presentation_Descriptor::presentation_node_class( $scope, $index, 'label' );
	}

	/**
	 * Hook a choice field's label block for its source caption's presentation,
	 * and save the caption's unconditional colour on it, so the editor's colour
	 * control owns it as it does a field label's
	 * (Form_Presentation::native_text_color()).
	 *
	 * @param array<string,mixed> $field Provider choice field.
	 * @return array<string,mixed>
	 */
	private static function with_group_caption( array $field, Static_Site_Importer_Form_Plan_State $state, int $index ): array {
		foreach ( $field['innerBlocks'] ?? array() as $key => $child ) {
			if ( self::provider_markup( 'label' ) !== ( $child['name'] ?? '' ) ) {
				continue;
			}
			$attrs  = $child['attrs'] ?? array();
			$tokens = preg_split( '/\s+/', (string) ( $attrs['className'] ?? '' ), -1, PREG_SPLIT_NO_EMPTY );
			$graph  = $state->form['presentation_graph'];

			$graph['controls'] = array(
				array(
					'index'         => $index,
					'group_caption' => self::group_caption_rows( $state )[ $index ],
				),
			);

			$color = Static_Site_Importer_Form_Presentation::native_text_color( $graph, $index, 'group_caption', false === $tokens ? array() : $tokens );
			if ( null !== $color ) {
				$attrs = Static_Site_Importer_Form_Presentation::with_text_color( $state->palette, $attrs, $color );

				$state->native_text_colors[ $index ][] = 'group_caption';
			}
			$attrs['className'] = trim( ( $attrs['className'] ?? '' ) . ' ' . self::group_caption_class( $state->scope, $index ) );

			$field['innerBlocks'][ $key ]['attrs'] = $attrs;
		}
		return $field;
	}

	/**
	 * Presentation of choice group captions: the source caption's own, on the
	 * provider's caption of the group.
	 *
	 * The provider paints its legend itself, and drops the attributes a capture
	 * swaps the source's classes by on another device, so the source rules
	 * alone cannot be relied on to reach it.
	 *
	 * @param Static_Site_Importer_Form_Plan_State $state Plan state.
	 * @return array{destinations:array<int,array<string,mixed>>,rows:array<int,array<string,mixed>>}
	 */
	public static function group_caption_presentation( Static_Site_Importer_Form_Plan_State $state ): array {
		$result = array(
			'destinations' => array(),
			'rows'         => array(),
		);
		foreach ( self::group_caption_rows( $state ) as $index => $row ) {
			$result['rows'][ $index ]         = array(
				'styles'     => $row['styles'],
				'provenance' => $row['provenance'],
			);
			$result['destinations'][ $index ] = array(
				'part'       => 'label',
				'role'       => 'group_caption',
				'selector'   => '.' . $state->scope . ' .' . self::group_caption_class( $state->scope, $index ),
				'properties' => array_keys( Static_Site_Importer_Form_Presentation_Overlay::presentation_property_keys() ),
				'resets'     => array(),
			);
		}
		return $result;
	}

	/**
	 * The padding a source fieldset's legend states, which sets its distance to
	 * the choices. The provider clears its own legend's padding, so the browser's
	 * inline default is stated too where the source leaves it. Empty when the
	 * legend states no padding.
	 *
	 * @param array<string,mixed> $form     Producer form.
	 * @param string|null         $fieldset Layout node id of the source fieldset.
	 * @return array<string,string>
	 */
	public static function legend_spacing( array $form, ?string $fieldset ): array {
		foreach ( null === $fieldset ? array() : $form['layout_graph']['nodes'] ?? array() as $node ) {
			if ( ( $node['parent'] ?? null ) !== $fieldset || 'legend' !== ( $node['source']['tag'] ?? null ) ) {
				continue;
			}
			$styles  = $node['presentation']['styles'] ?? $node['layout'] ?? array();
			$padding = array_filter( $styles, static fn( string $property ): bool => 1 === preg_match( '/^padding(?:_|$)/', $property ), ARRAY_FILTER_USE_KEY );
			if ( array() === $padding ) {
				return array();
			}
			return array() === preg_grep( '/^padding(?:$|_inline|_left|_right)/', array_keys( $padding ) ) ? $padding + array( 'padding_inline' => '2px' ) : $padding;
		}
		return array();
	}

	/**
	 * Find the sole option in its source wrapper, without carrying its box onto the field.
	 * The readable tree can lower a label to a group or shell; topology tells us
	 * whether the source label actually wraps this control. Without a label, the
	 * wrapper is the option's own only when its copy is exactly the option's name.
	 *
	 * @param array<string,mixed>                  $block Readable block.
	 * @param Static_Site_Importer_Form_Plan_State $state Plan state.
	 * @return array<string,mixed>|null
	 */
	private static function radio_member_slot( array $block, Static_Site_Importer_Form_Plan_State $state ): ?array {
		if ( empty( $state->radio_groups['groups'] ) ) {
			return null;
		}
		$parts = self::option_parts( $block );
		if ( null === $parts || 1 !== count( $parts['members'] ) ) {
			return null;
		}
		$member = $parts['members'][0];
		$index  = $member['form_control_index'];
		if ( ! isset( $state->radio_groups['groups'][ $index ] ) && 'radio_group_member' !== ( $state->field_contract[ $index ]['reason_code'] ?? null ) ) {
			return null;
		}
		$text  = self::collapsed_text( implode( ' ', $parts['copy'] ) );
		$label = $state->controls[ $index ]['label'] ?? null;
		if ( '' === $text ) {
			return Static_Site_Importer_Form_Presentation_Descriptor::source_label_wraps_control( $state->form, $index ) ? $member : null;
		}
		return is_string( $label ) && self::collapsed_text( $label ) === $text ? $member : null;
	}

	/**
	 * The controls and copy of a wrapper that holds nothing else but text-free
	 * decoration, or null when it holds content of another kind.
	 *
	 * @param array<string,mixed> $block Readable block.
	 * @return array{members:array<int,array<string,mixed>>,copy:array<int,string>}|null
	 */
	private static function option_parts( array $block ): ?array {
		if ( 'group' === ( $block['form_field']['kind'] ?? null )
			|| ( 'core/group' !== ( $block['blockName'] ?? '' ) && ! str_ends_with( (string) ( $block['blockName'] ?? '' ), '/layout-shell' ) ) ) {
			return null;
		}
		$parts = array(
			'members' => array(),
			'copy'    => array(),
		);
		foreach ( $block['innerBlocks'] ?? array() as $child ) {
			if ( isset( $child['form_choice_group_index'] ) ) {
				return null;
			}
			if ( is_int( $child['form_control_index'] ?? null ) ) {
				$parts['members'][] = $child;
			} elseif ( 'core/paragraph' === ( $child['blockName'] ?? '' ) && empty( $child['innerBlocks'] ) && ! preg_match( '/<a\b/i', $child['innerHTML'] ?? '' ) ) {
				$parts['copy'][] = $child['innerHTML'] ?? '';
			} elseif ( ! self::is_content_free_decoration( $child ) ) {
				$nested = self::option_parts( $child );
				if ( null === $nested ) {
					return null;
				}
				$parts['members'] = array_merge( $parts['members'], $nested['members'] );
				$parts['copy']    = array_merge( $parts['copy'], $nested['copy'] );
			}
		}
		return $parts;
	}

	/** The visible text of a fragment, with whitespace collapsed. */
	private static function collapsed_text( string $html ): string {
		return trim( (string) preg_replace( '/\s+/u', ' ', html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
	}

	/**
	 * A shell marked `form_control_box` is the exclusive wrappers between the
	 * caption level and one control (the producer's control-box shell). The
	 * substituted provider field takes the whole shell's place, inside the
	 * field box: the provider field renders the caption too, so the frame's
	 * own arrangement would take the caption and control together where the
	 * source frame held only the control. The frame renders as a real box
	 * around the provider control again: an `<input>` or `<textarea>` paints
	 * no pseudo-element and takes no padding, so the frame's classes travel
	 * as transport markers beside the box's own hook (with_control_box_classes()),
	 * and the render-time runtime builds that box from them. Where the provider
	 * renders no wrappable control markup (a dropdown's wrapper, a choice's
	 * box), the classes stay on the element that carries the control. The
	 * frame's box and flex-item facts rest on the box's own presentation
	 * destination, or on the control itself there (with_control_box_frames()).
	 *
	 * @param array<string,mixed>                  $block Readable block marked as a control box.
	 * @param Static_Site_Importer_Form_Plan_State $state Plan state.
	 * @param string                               $parent_name The block the shell stands in.
	 * @return array<string,mixed>|null
	 */
	private static function control_box_field( array $block, Static_Site_Importer_Form_Plan_State $state, string $parent_name, ?int $composite = null ): ?array {
		$index  = $composite ?? (int) $block['form_control_box'];
		$inner  = is_array( $block['innerBlocks'] ?? null ) ? $block['innerBlocks'] : array();
		$prefix = array();
		if ( null !== $composite ) {
			// The provider composite renders its consumed parts (the country
			// trigger and its captured panel) itself, inside its own control.
			$prefix = self::composite_prefix_classes( $inner, $composite );
			$inner  = array_values( array_filter( $inner, static fn( array $child ): bool => ( $child['form_control_index'] ?? null ) === $composite ) );
		}
		if ( 1 !== count( $inner ) || ( $inner[0]['form_control_index'] ?? null ) !== $index ) {
			// The marker promises one control the shell holds alone; anything
			// else keeps the shell, and the generic substitution walks it.
			return self::group_field( $block, $state );
		}
		$frame = self::control_box_frame( $block, $index, $state );
		$wraps = isset( $state->field_blocks[ $index ] ) && self::control_box_wraps_control( $state->field_blocks[ $index ] );
		if ( isset( $state->field_blocks[ $index ] ) ) {
			$state->field_blocks[ $index ] = self::with_control_box_classes(
				$state->field_blocks[ $index ],
				$frame['classes'],
				$wraps,
				$wraps ? Static_Site_Importer_Form_Presentation_Descriptor::control_box_destination_class( $state->scope, $index ) : '',
				$wraps ? $prefix : array()
			);
		}
		$field = self::substitute( $inner[0], $state, $parent_name );
		if ( null === $field ) {
			// The shell held only a suppressed control: it was that control's
			// box, which renders with it or not at all.
			return null;
		}
		$state->control_box_frames[ $index ] = array(
			'facts'     => $frame['facts'],
			'wrap'      => $wraps,
			'container' => null === $composite ? null : self::composite_container( $state->form, $index, count( self::saved_elements( $block ) ) ),
		);
		return $field;
	}

	/**
	 * The control a shell frames together with the parts its provider field
	 * renders inside itself: a telephone input beside the country trigger the
	 * provider field consumed as its own selector.
	 *
	 * The producer marks a shell `form_control_box` only when it holds one
	 * control, so a frame holding the source's country button and the tel
	 * input arrives unmarked. Yet the provider renders both inside one
	 * control (its phone shell), so the frame is that control's box exactly
	 * as for a lone input: substituting the shell whole would put the field's
	 * caption inside the frame. A shell qualifies only when every other child
	 * holds nothing but the consumed trigger, or is the trigger's captured
	 * listbox panel, and the control is the telephone field that consumed it.
	 * A frame that is the block's only element arrives as a group instead of a
	 * shell. A source frame that holds the caption or other copy too keeps its
	 * place: moving it around the control would take that copy out of the box.
	 *
	 * @param array<string,mixed>                  $block Readable block.
	 * @param Static_Site_Importer_Form_Plan_State $state Plan state.
	 */
	private static function composite_control_box_index( array $block, Static_Site_Importer_Form_Plan_State $state ): ?int {
		if ( ! self::is_plain_wrapper( $block ) ) {
			return null;
		}
		$control  = null;
		$triggers = array();
		foreach ( is_array( $block['innerBlocks'] ?? null ) ? $block['innerBlocks'] : array() as $child ) {
			if ( is_int( $child['form_control_index'] ?? null ) && ! isset( $state->suppressed_controls[ $child['form_control_index'] ] ) ) {
				if ( null !== $control ) {
					return null;
				}
				$control = $child['form_control_index'];
				continue;
			}
			if ( array() !== $triggers && self::is_captured_listbox_panel( $child ) ) {
				continue;
			}
			$indices = self::control_indices( $child );
			if ( array() === $indices || count( $indices ) !== count( array_filter( $indices, static fn( int $index ): bool => 'provider_auxiliary_button' === ( $state->field_contract[ $index ]['reason_code'] ?? null ) ) ) ) {
				return null;
			}
			$triggers = array_merge( $triggers, $indices );
		}
		if ( null === $control || array() === $triggers || Static_Site_Importer_Form_Field_Markup::country_triggers( $state->controls, $control ) !== $triggers ) {
			return null;
		}
		$field = $state->field_blocks[ $control ] ?? array();
		if ( ! in_array( $field['name'] ?? null, array( self::provider_markup( 'field_telephone' ), self::provider_markup( 'field_phone' ) ), true ) || empty( $field['attrs']['showCountrySelector'] ) ) {
			return null;
		}
		$nodes    = array_column( $state->form['layout_graph']['nodes'] ?? array(), null, 'id' );
		$node     = self::painted_ancestor( $state->form, $control, count( self::saved_elements( $block ) ) ) ?? $nodes[ $nodes[ 'control-' . $control ]['parent'] ?? '' ] ?? array();
		$selector = $node['source']['selector'] ?? null;
		// The readable tree already proved that the frame's one button is the trigger.
		if ( isset( $node['foreign_content'] ) ) {
			return array() === array_diff( $node['foreign_content'], array( 'button' ) ) ? $control : null;
		}
		$frame = is_string( $selector ) ? self::source_frame_element( $state->form, $selector ) : null;
		return null === $frame || self::source_element_holds_control_alone( $frame, 'not(ancestor-or-self::button)' ) ? $control : null;
	}

	/**
	 * The innermost painted wrapper of a control, among its nearest ancestors.
	 *
	 * @param array<string,mixed> $form  Producer form.
	 * @param int                 $index Control index.
	 * @param int                 $depth How many ancestors to consider.
	 * @return array<string,mixed>|null Layout graph node.
	 */
	private static function painted_ancestor( array $form, int $index, int $depth ): ?array {
		$nodes = array_column( $form['layout_graph']['nodes'] ?? array(), null, 'id' );
		$node  = $nodes[ $nodes[ 'control-' . $index ]['parent'] ?? '' ] ?? null;
		while ( 0 < $depth-- && is_array( $node ) && 'form' !== $node['id'] ) {
			$styles = array_merge( array( $node['presentation']['styles'] ?? array() ), array_column( $node['presentation']['variants'] ?? array(), 'styles' ) );
			if ( array() !== array_filter( $styles, array( self::class, 'paints_a_frame' ) ) ) {
				return $node;
			}
			$node = $nodes[ $node['parent'] ?? '' ] ?? null;
		}
		return null;
	}

	/**
	 * Whether styles fill or border an element. A radius or a reset paints nothing.
	 *
	 * @param array<string,string> $styles Presentation styles.
	 */
	public static function paints_a_frame( array $styles ): bool {
		$classifier = new \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\SourceElementClassifier();
		foreach ( array( 'background', 'background_color' ) as $property ) {
			if ( $classifier->isVisibleEmptyVisualPaint( $styles[ $property ] ?? '' ) ) {
				return true;
			}
		}
		foreach ( array( 'border', 'border_top', 'border_right', 'border_bottom', 'border_left' ) as $property ) {
			if ( $classifier->isVisibleEmptyVisualBorder( $styles[ $property ] ?? '' ) ) {
				return true;
			}
		}
		foreach ( array( 'border_width', 'border_top_width', 'border_right_width', 'border_bottom_width', 'border_left_width' ) as $property ) {
			if ( $classifier->isPositiveCssLength( $styles[ $property ] ?? '' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The painted frame of a composite control box, in the shape the producer
	 * states a lone control's (`control_containers`). The producer states none
	 * for a frame holding two source controls, but it does state each source
	 * wrapper's presentation.
	 *
	 * @param array<string,mixed> $form  Producer form.
	 * @param int                 $index The composite's control index.
	 * @param int                 $depth How many ancestors the box takes the place of.
	 * @return array{container:array<string,mixed>,variants:array<int,array<string,mixed>>}|null
	 */
	private static function composite_container( array $form, int $index, int $depth ): ?array {
		$node = self::painted_ancestor( $form, $index, $depth );
		if ( null === $node || in_array( $index, array_column( $form['presentation_graph']['control_containers'] ?? array(), 'index' ), true ) ) {
			return null;
		}
		$paint      = static fn( array $styles ): array => array_filter( $styles, static fn( string $property ): bool => 1 === preg_match( self::FRAME_PAINT, $property ), ARRAY_FILTER_USE_KEY );
		$provenance = static function ( array $rows, array $styles ): array {
			foreach ( $rows as $key => $row ) {
				$rows[ $key ]['properties'] = array_values( array_filter( $row['properties'], static fn( string $property ): bool => isset( $styles[ str_replace( '-', '_', $property ) ] ) ) );
			}
			return array_values( array_filter( $rows, static fn( array $row ): bool => array() !== $row['properties'] ) );
		};
		$styles     = $paint( $node['presentation']['styles'] );
		$variants   = array();
		foreach ( $node['presentation']['variants'] as $variant ) {
			$patch = $paint( $variant['styles'] );
			if ( array() !== $patch ) {
				$variants[] = array(
					'index'       => $index,
					'role'        => 'control_container',
					'condition'   => $variant['condition'],
					'style_patch' => $patch,
					'precedence'  => array_filter( $variant['precedence'], static fn( string $property ): bool => isset( $patch[ str_replace( '-', '_', $property ) ] ), ARRAY_FILTER_USE_KEY ),
					'provenance'  => $provenance( $variant['provenance'], $patch ),
				);
			}
		}
		return array(
			'container' => array(
				'index'           => $index,
				'source_selector' => $node['source']['selector'],
				'styles'          => $styles,
				'provenance'      => $provenance( $node['presentation']['provenance'], $styles ),
			),
			'variants'  => $variants,
		);
	}

	/**
	 * The source classes of the element that held a composite box's consumed
	 * trigger inside the frame: the frame's own child the provider's prefix
	 * stands in for. Its class-owned box (the trigger's inset from the frame
	 * edge) then reaches the provider prefix as it did the source element.
	 *
	 * @param array<int,array<string,mixed>> $children The frame shell's children.
	 * @param int                            $control  The composite's control index.
	 * @return array<int,string>
	 */
	private static function composite_prefix_classes( array $children, int $control ): array {
		$classes = array();
		foreach ( $children as $child ) {
			if ( ( $child['form_control_index'] ?? null ) === $control || array() === self::control_indices( $child ) ) {
				continue;
			}
			// A trigger without an element of its own has no classes to carry.
			$outer = isset( $child['form_control_index'] ) ? array() : self::saved_elements( $child )[0];
			foreach ( $outer as $class ) {
				if ( count( $classes ) < 16 && 1 === preg_match( '/^[A-Za-z_][A-Za-z0-9_-]{0,79}$/D', $class ) ) {
					$classes[ $class ] = true;
				}
			}
		}
		return array_keys( $classes );
	}

	/**
	 * Whether the provider field renders the one control a control box frames
	 * as a bare input or textarea, which the runtime can wrap in the frame's
	 * box. A telephone is wrapped too: a plain tel renders as a bare input,
	 * and a country-selector telephone's phone shell (trigger and input
	 * together) is wrapped whole. A dropdown renders inside its own wrapper
	 * div and a standalone choice inside its own box, so each already carries
	 * its frame on a real element.
	 *
	 * @param array<string,mixed> $field_block Provider field block.
	 */
	private static function control_box_wraps_control( array $field_block ): bool {
		foreach ( $field_block['innerBlocks'] ?? array() as $inner ) {
			if ( ! is_array( $inner ) ) {
				continue;
			}
			$name = (string) ( $inner['name'] ?? '' );
			if ( self::provider_markup( 'input' ) === $name ) {
				return 'dropdown' !== strtolower( trim( (string) ( $inner['attrs']['type'] ?? '' ) ) );
			}
			if ( self::provider_markup( 'phone_input' ) === $name ) {
				return true;
			}
			if ( self::provider_markup( 'option' ) === $name && ! empty( $inner['attrs']['isStandalone'] ) ) {
				return false;
			}
		}
		return false;
	}

	/**
	 * The classes and the box facts of a control box's source frames.
	 *
	 * The shell's wrappers carry the source classes; the class-owned rules
	 * that painted the frames (their custom properties and the paint the
	 * control inherited through them) must match the provider control once
	 * the frames are gone. The frames' own box and item facts live in the
	 * layout graph under the control's wrapper ancestors, innermost first, so
	 * the frame nearest the control owns a fact.
	 *
	 * @param array<string,mixed>                  $shell Readable block marked as a control box.
	 * @param int                                  $index The marked control index.
	 * @param Static_Site_Importer_Form_Plan_State $state Plan state.
	 * @return array{classes:array<int,string>,facts:array<string,string>}
	 */
	private static function control_box_frame( array $shell, int $index, Static_Site_Importer_Form_Plan_State $state ): array {
		$wrappers = self::saved_elements( $shell );
		$classes  = array();
		foreach ( $wrappers as $wrapper ) {
			foreach ( $wrapper as $class ) {
				if ( count( $classes ) < 16 && 1 === preg_match( '/^[A-Za-z_][A-Za-z0-9_-]{0,79}$/D', $class ) ) {
					$classes[ $class ] = true;
				}
			}
		}
		$nodes  = array_column( is_array( $state->form['control_topology']['nodes'] ?? null ) ? $state->form['control_topology']['nodes'] : array(), null, 'id' );
		$parent = current( array_filter( $nodes, static fn( array $node ): bool => 'control' === ( $node['kind'] ?? '' ) && ( $node['control'] ?? null ) === $index ) )['parent'] ?? null;
		$layout = array_column( is_array( $state->form['layout_graph']['nodes'] ?? null ) ? $state->form['layout_graph']['nodes'] : array(), null, 'id' );
		$facts  = array();
		$depth  = count( $wrappers );
		while ( 0 < $depth-- && is_string( $parent ) && isset( $nodes[ $parent ], $layout[ $parent ] ) && 'wrapper' === ( $nodes[ $parent ]['kind'] ?? '' ) ) {
			foreach ( array_intersect_key( is_array( $layout[ $parent ]['layout'] ?? null ) ? $layout[ $parent ]['layout'] : array(), self::CONTROL_BOX_ITEM_FACTS ) as $fact => $value ) {
				// An outer frame without a margin takes none away from an inner one.
				if ( is_string( $value ) && '' !== trim( $value ) && ! ( isset( $facts[ $fact ] ) && self::is_zero_margin( (string) $fact, $value ) ) ) {
					$facts[ $fact ] = trim( $value );
				}
			}
			$parent = $nodes[ $parent ]['parent'] ?? null;
		}
		// The box carries the painted frame's border and padding, so a stated size
		// counts them the way that frame did.
		$sizing = self::painted_ancestor( $state->form, $index, count( $wrappers ) )['presentation']['styles']['box_sizing'] ?? null;
		if ( is_string( $sizing ) && array() !== array_intersect_key( $facts, array_flip( array( 'width', 'min_width', 'max_width', 'height', 'min_height', 'max_height' ) ) ) ) {
			$facts['box_sizing'] = $sizing;
		}
		return array(
			'classes' => array_keys( $classes ),
			'facts'   => $facts,
		);
	}

	/**
	 * A control box's source classes join the provider control element. When
	 * the runtime renders the frame as a real box around the control, the
	 * classes travel as `ssi-source-box--` transport markers beside the box's
	 * own hook: the runtime builds the box from them, and the control keeps
	 * only its own classes (the provider suffixes the copies it puts on the field
	 * wrapper, so a source rule never matched the wrapper anyway). Without a
	 * wrappable control, the classes ride the element that carries the
	 * control, which the source stylesheet's rules match directly.
	 *
	 * @param array<string,mixed> $field_block Provider field block.
	 * @param array<int,string>   $classes      Source class tokens.
	 * @param bool                $wraps        Whether the runtime wraps the rendered control in the box.
	 * @param string              $box_class    The box's presentation hook, when it wraps.
	 * @param array<int,string>   $prefix       Source classes of a composite's trigger element, which travel
	 *                                          as `ssi-source-prefix--` markers to the provider's prefix.
	 * @return array<string,mixed>
	 */
	public static function with_control_box_classes( array $field_block, array $classes, bool $wraps = false, string $box_class = '', array $prefix = array() ): array {
		if ( array() === $classes && '' === $box_class ) {
			return $field_block;
		}
		foreach ( $field_block['innerBlocks'] ?? array() as $key => $inner ) {
			if ( ! is_array( $inner ) ) {
				continue;
			}
			$name       = (string) ( $inner['name'] ?? '' );
			$is_control = in_array( $name, array( self::provider_markup( 'input' ), self::provider_markup( 'phone_input' ) ), true )
				|| ( self::provider_markup( 'option' ) === $name && ! empty( $inner['attrs']['isStandalone'] ) );
			if ( $is_control ) {
				$tokens = preg_split( '/\s+/', trim( (string) ( $inner['attrs']['className'] ?? '' ) ) );
				$tokens = false === $tokens ? array() : array_values( array_filter( $tokens ) );
				if ( $wraps ) {
					if ( '' !== $box_class ) {
						$tokens[] = $box_class;
					}
					foreach ( $classes as $class ) {
						$tokens[] = 'ssi-source-box--' . $class;
					}
					foreach ( self::provider_markup( 'phone_input' ) === $name ? $prefix : array() as $class ) {
						$tokens[] = 'ssi-source-prefix--' . $class;
					}
				} else {
					$tokens = array_merge( $tokens, $classes );
				}
				// The frame's classes join the tokens the control already carries.
				$inner['attrs']['className']        = trim( implode( ' ', array_unique( $tokens ) ) );
				$field_block['innerBlocks'][ $key ] = $inner;
				continue;
			}
			if ( ! empty( $inner['innerBlocks'] ) ) {
				$field_block['innerBlocks'][ $key ] = self::with_control_box_classes( $inner, $classes, $wraps, $box_class, $prefix );
			}
		}
		return $field_block;
	}

	/**
	 * Give each wrapped control box a destination of its own: the element the
	 * runtime builds around the rendered control. The frame's box and flex-item
	 * facts state there, so the box keeps the source frame's place and size,
	 * while the control keeps its own captured facts. The editor renders no box
	 * around the control, so its copy of the destination stands in at the
	 * control itself, exactly where the facts restated when the box was flat.
	 *
	 * @param array<int,array<string,mixed>>                                                                                                                      $descriptors Presentation descriptors by control index.
	 * @param string                                                                                                                                              $scope       Provider form scope.
	 * @param array<int,array{facts:array<string,string>,wrap:bool,container?:array{container:array<string,mixed>,variants:array<int,array<string,mixed>>}|null}> $frames      Recorded control-box frames.
	 * @return array<int,array<string,mixed>>
	 */
	public static function with_control_box_destinations( array $descriptors, string $scope, array $frames ): array {
		foreach ( $frames as $index => $frame ) {
			$facts         = $frame['facts'];
			$control_class = isset( $descriptors[ $index ]['control_class'] ) && is_string( $descriptors[ $index ]['control_class'] ) ? trim( $descriptors[ $index ]['control_class'] ) : '';
			if ( empty( $frame['wrap'] ) || ! is_array( $descriptors[ $index ]['destinations'] ?? null ) ) {
				continue;
			}
			$class        = Static_Site_Importer_Form_Presentation_Descriptor::control_box_destination_class( $scope, $index );
			$editor_class = $descriptors[ $index ]['phone_destinations'][0]['class'] ?? $control_class;
			$editor       = array(
				'selector' => '{scope} .' . $editor_class,
				'priority' => 'important',
			);
			if ( isset( $frame['container'] ) ) {
				$descriptors[ $index ]['destinations'][]   = array(
					'part'       => 'control_container',
					'role'       => 'control_container',
					'selector'   => '.' . $scope . ' .' . $class,
					'properties' => array_values( array_filter( array_keys( Static_Site_Importer_Form_Presentation_Overlay::presentation_property_map() ), static fn( string $property ): bool => 1 === preg_match( self::FRAME_PAINT, $property ) ) ),
				);
				$descriptors[ $index ]['has_presentation'] = true;
			}
			$descriptors[ $index ]['destinations'] = self::with_control_box_container( self::with_item_facts_on_control( $descriptors[ $index ]['destinations'] ), $scope, $class, $editor );
			if ( array() === $facts || '' === $control_class ) {
				continue;
			}
			$descriptors[ $index ]['destinations'][]   = array(
				'part'       => 'control_box',
				'role'       => 'control_box',
				'class'      => $class,
				'selector'   => '.' . $scope . ' .' . $class,
				'properties' => array_keys( array_intersect_key( Static_Site_Importer_Form_Presentation_Overlay::presentation_property_map(), self::CONTROL_BOX_ITEM_FACTS ) ),
				'resets'     => array(),
				'editor'     => $editor,
			);
			$descriptors[ $index ]['has_presentation'] = true;
		}
		return $descriptors;
	}

	/**
	 * A field wrapper that stands for a source label or frame around the
	 * control is not where the control stood, so the control keeps its own
	 * placement facts instead of passing them to that wrapper.
	 *
	 * @param array<int,array<string,mixed>> $destinations Descriptor destinations.
	 * @return array<int,array<string,mixed>>
	 */
	private static function with_item_facts_on_control( array $destinations ): array {
		$item = array();
		foreach ( $destinations as $key => $destination ) {
			if ( in_array( $destination['part'] ?? null, array( 'field_wrapper_item', 'select_wrapper_item' ), true ) ) {
				$item = $destination['properties'];
				unset( $destinations[ $key ] );
			}
		}
		foreach ( $destinations as $key => $destination ) {
			if ( 'control' === ( $destination['part'] ?? null ) ) {
				$destinations[ $key ]['properties'] = array_values( array_unique( array_merge( $destination['properties'], $item ) ) );
			}
		}
		return array_values( $destinations );
	}

	/**
	 * The source frame's paint (its background, border, and radius) belongs to
	 * the box the runtime builds around a wrapped control, not to the control.
	 *
	 * The container destination otherwise addresses the field's layout hook,
	 * which the provider copies onto the rendered `<input>` or `<textarea>` itself:
	 * the control would paint the frame a second time inside the box (a second
	 * rounded edge), or, where the control's own descriptor (`border:0`) comes
	 * later at equal specificity, the frame paint would be lost from the
	 * control while the box only carried what its source classes match on
	 * their own. The box is the frame, so it alone paints it. The editor
	 * renders no box, so its copy paints the control or phone-input shell.
	 *
	 * @param array<int,array<string,mixed>> $destinations Descriptor destinations.
	 * @param string                         $scope        Provider form scope.
	 * @param string                         $box_class    The control box's destination class.
	 * @param array<string,string>           $editor       Editor control destination.
	 * @return array<int,array<string,mixed>>
	 */
	private static function with_control_box_container( array $destinations, string $scope, string $box_class, array $editor ): array {
		foreach ( $destinations as $key => $destination ) {
			if ( 'control_container' !== ( $destination['part'] ?? null ) ) {
				continue;
			}
			$destinations[ $key ]['part']       = 'control_box_container';
			$destinations[ $key ]['editor']     = $editor;
			$destinations[ $key ]['selector']   = '.' . $scope . ' .' . $box_class;
			$destinations[ $key ]['properties'] = array_values( array_unique( array_merge( $destination['properties'], self::frame_padding_properties() ) ) );
		}
		return $destinations;
	}

	/**
	 * The box of each control's control-box frame, on the box the provider
	 * renders around the control, or on the control itself where it renders
	 * none.
	 *
	 * The frame is the box the source showed: its sizing and flex-item facts
	 * own the rendered box, and the control's own percentage sizing resolves
	 * against the box again, as it did against the frame in the source. The
	 * field wrapper's auto-width floor yields where the frame states a width:
	 * the overlay keeps an explicit source declaration over its
	 * provider-default resets. A control the provider wraps in no box keeps
	 * the facts on the control itself, replacing the control's own sizing
	 * exactly as before the box existed.
	 *
	 * @param array<string,mixed>                                                                                                                                 $graph  Presentation graph.
	 * @param array<int,array{facts:array<string,string>,wrap:bool,container?:array{container:array<string,mixed>,variants:array<int,array<string,mixed>>}|null}> $frames Box facts by control index.
	 * @return array<string,mixed>
	 */
	public static function with_control_box_frames( array $graph, array $frames ): array {
		foreach ( $frames as $index => $frame ) {
			$facts = $frame['facts'];
			if ( isset( $frame['container'] ) && ! empty( $frame['wrap'] ) ) {
				$graph['control_containers'][] = $frame['container']['container'];
				$graph['variants']             = array_merge( $graph['variants'] ?? array(), $frame['container']['variants'] );
			}
			if ( array() === $facts ) {
				continue;
			}
			if ( ! empty( $frame['wrap'] ) ) {
				$row = null;
				foreach ( $graph['controls'] ?? array() as $key => $control ) {
					if ( ( $control['index'] ?? null ) === $index ) {
						$row = $key;
						break;
					}
				}
				if ( null === $row ) {
					$graph['controls'][] = array(
						'index'       => $index,
						'control_box' => array( 'styles' => $facts ),
					);
				} else {
					$graph['controls'][ $row ]['control_box'] = array( 'styles' => $facts );
				}
				continue;
			}
			foreach ( $graph['controls'] ?? array() as $key => $control ) {
				if ( ( $control['index'] ?? null ) === $index && is_array( $control['control']['styles'] ?? null ) ) {
					$graph['controls'][ $key ]['control']['styles'] = array_merge( $control['control']['styles'], self::folded_box_facts( $facts, $control, $graph['variants'] ?? array() ) );
				}
			}
		}
		return $graph;
	}

	/** @return array<int,string> The padding properties a frame can state. */
	private static function frame_padding_properties(): array {
		return array_values( array_filter( array_keys( Static_Site_Importer_Form_Presentation_Overlay::presentation_property_map() ), static fn( string $property ): bool => 1 === preg_match( self::FRAME_PADDING, $property ) ) );
	}

	/**
	 * Keep a painted frame's padding only where a rendered box stands for the
	 * frame. Anywhere else the paint lands on the control itself, and the
	 * frame's padding would replace the control's own.
	 *
	 * @param array<string,mixed>            $graph       Presentation graph.
	 * @param array<int,array<string,mixed>> $descriptors Presentation descriptors by control index.
	 * @return array<string,mixed>
	 */
	public static function with_boxed_frame_padding( array $graph, array $descriptors ): array {
		$unboxed = array_diff( array_column( $graph['control_containers'] ?? array(), 'index' ), self::boxed_frames( $descriptors ) );
		return self::without_frame_padding( $graph, $unboxed );
	}

	/**
	 * @param array<int,array<string,mixed>> $descriptors Presentation descriptors by control index.
	 * @return array<int,int> The controls whose painted frame is a rendered box.
	 */
	private static function boxed_frames( array $descriptors ): array {
		return array_keys( array_filter( $descriptors, static fn( array $descriptor ): bool => in_array( 'control_box_container', array_column( $descriptor['destinations'] ?? array(), 'part' ), true ) ) );
	}

	/**
	 * @param array<string,mixed> $graph   Presentation graph.
	 * @param array<int,int>      $indexes Controls whose frame states no padding.
	 * @return array<string,mixed>
	 */
	private static function without_frame_padding( array $graph, array $indexes ): array {
		$padding = array_flip( self::frame_padding_properties() );
		foreach ( $graph['control_containers'] ?? array() as $key => $container ) {
			if ( in_array( $container['index'], $indexes, true ) ) {
				$graph['control_containers'][ $key ]['styles'] = array_diff_key( $container['styles'], $padding );
			}
		}
		foreach ( $graph['variants'] ?? array() as $key => $variant ) {
			if ( 'control_container' !== ( $variant['role'] ?? null ) || ! in_array( $variant['index'], $indexes, true ) ) {
				continue;
			}
			$graph['variants'][ $key ]['style_patch'] = array_diff_key( $variant['style_patch'], $padding );
			if ( array() === $graph['variants'][ $key ]['style_patch'] ) {
				unset( $graph['variants'][ $key ] );
			}
		}
		if ( isset( $graph['variants'] ) ) {
			$graph['variants'] = array_values( $graph['variants'] );
		}
		return $graph;
	}

	/**
	 * The editor's presentation graph. The editor renders no box around a
	 * wrapped control, so the box's facts state on the control itself
	 * (with_control_box_destinations()) and share its margin. A phone field
	 * takes them on its shell, a box apart from the input that keeps the margin.
	 * The frame's padding has no box there, so the control keeps its own.
	 *
	 * @param array<string,mixed>            $graph       Presentation graph with control-box rows.
	 * @param array<int,array<string,mixed>> $descriptors Presentation descriptors by control index.
	 * @return array<string,mixed>
	 */
	public static function with_editor_control_box_margins( array $graph, array $descriptors ): array {
		$graph = self::without_frame_padding( $graph, self::boxed_frames( $descriptors ) );
		foreach ( $graph['controls'] ?? array() as $key => $control ) {
			if ( ! isset( $control['control_box']['styles'], $control['control']['styles'] ) || ! empty( $descriptors[ $control['index'] ]['phone_destinations'] ) ) {
				continue;
			}
			$graph['controls'][ $key ]['control_box']['styles'] = self::folded_box_facts( $control['control_box']['styles'], $control, $graph['variants'] ?? array() );
		}
		return $graph;
	}

	/**
	 * A frame's box facts as they apply on the control it framed, where one
	 * element stands for both boxes. The control keeps its own margin: a frame
	 * side of zero adds nothing to it, and any other frame side joins it as the
	 * two nested boxes would. Every other fact replaces the control's own.
	 *
	 * @param array<string,string>           $facts    Frame facts.
	 * @param array<string,mixed>            $control  Presentation graph row of the framed control.
	 * @param array<int,array<string,mixed>> $variants Presentation graph variants.
	 * @return array<string,string>
	 */
	private static function folded_box_facts( array $facts, array $control, array $variants ): array {
		$styles = Static_Site_Importer_Form_Presentation_Overlay::resolve_presentation_cascade( $control['control']['styles'], $control['control']['provenance'] ?? array() );
		$own    = self::own_margin_sides( $styles );
		$stated = array_filter( $own );
		foreach ( $variants as $variant ) {
			if ( ( $variant['index'] ?? null ) === $control['index'] && 'control' === ( $variant['role'] ?? null ) && is_array( $variant['style_patch'] ?? null ) ) {
				$stated += array_filter( self::own_margin_sides( $variant['style_patch'] ) );
			}
		}
		$aliases = array(
			'margin_block_start' => 'margin_top',
			'margin_block_end'   => 'margin_bottom',
		);
		// Which physical side an inline-logical one is depends on the text direction.
		$inline      = array(
			'margin_left'         => array( 'margin_left', 'margin_inline_start', 'margin_inline_end' ),
			'margin_right'        => array( 'margin_right', 'margin_inline_start', 'margin_inline_end' ),
			'margin_inline_start' => array( 'margin_inline_start', 'margin_left', 'margin_right' ),
			'margin_inline_end'   => array( 'margin_inline_end', 'margin_left', 'margin_right' ),
		);
		$block_level = in_array( $styles['display'] ?? '', array( 'block', 'flex', 'grid', 'table', 'flow-root' ), true );
		foreach ( $facts as $fact => $value ) {
			if ( ! in_array( $fact, Static_Site_Importer_Form_Presentation::MARGIN_SIDE_FACTS, true ) ) {
				continue;
			}
			$side = $aliases[ $fact ] ?? $fact;
			if ( self::is_zero_margin( $side, $value ) ) {
				if ( array() !== array_intersect_key( $stated, array_flip( $inline[ $side ] ?? array( $side ) ) ) ) {
					unset( $facts[ $fact ] );
				}
			} elseif ( ! empty( $own[ $side ] ) ) {
				$facts[ $fact ] = self::joined_margin( $own[ $side ], trim( $value ), $block_level && ! isset( $inline[ $side ] ) );
			}
		}
		return $facts;
	}

	/**
	 * The margin each side of a control states, `''` where it is zero. Later
	 * declarations own a side, so styles come in cascade order.
	 *
	 * @param array<string,mixed> $styles Presentation facts.
	 * @return array<string,string>
	 */
	private static function own_margin_sides( array $styles ): array {
		$groups = array(
			'margin'        => array( 'margin_top', 'margin_right', 'margin_bottom', 'margin_left' ),
			'margin_block'  => array( 'margin_top', 'margin_bottom' ),
			'margin_inline' => array( 'margin_inline_start', 'margin_inline_end' ),
		);
		$sides  = array();
		foreach ( $styles as $fact => $value ) {
			if ( ! is_string( $value ) || ! str_starts_with( (string) $fact, 'margin' ) ) {
				continue;
			}
			$names  = $groups[ $fact ] ?? array( str_replace( array( 'block_start', 'block_end' ), array( 'top', 'bottom' ), (string) $fact ) );
			$values = isset( $groups[ $fact ] ) ? \Automattic\BlocksEngine\PhpTransformer\Css\CssValueSplitter::splitTopLevelWhitespace( trim( $value ) ) : array( trim( $value ) );
			foreach ( $names as $position => $name ) {
				// CSS repeats a shorthand's opposite side, then its first value.
				$side           = $values[ $position ] ?? $values[ $position - 2 ] ?? $values[0] ?? '0';
				$sides[ $name ] = self::is_zero_margin( $name, $side ) ? '' : $side;
			}
		}
		return $sides;
	}

	/** Whether a margin side adds no space. A block-axis `auto` is zero in block flow. */
	private static function is_zero_margin( string $fact, string $value ): bool {
		return str_starts_with( $fact, 'margin' ) && ( 1 === preg_match( '/^(?:[+-]?(?:0+(?:\.0*)?|\.0+)(?:[a-z]+|%)?|initial|unset)$/iD', trim( $value ) )
			|| ( 'auto' === trim( $value ) && 1 === preg_match( '/_(?:top|bottom|block_start|block_end)$/D', $fact ) ) );
	}

	/**
	 * One margin for a control and the frame around it: the larger where the
	 * nested block margins collapse, their sum elsewhere. A control's or a
	 * frame's inline `auto` has no sum, so the control's own margin stands.
	 */
	private static function joined_margin( string $own, string $frame, bool $collapses ): string {
		if ( 'auto' === $own || 'auto' === $frame ) {
			return $own;
		}
		if ( ! $collapses || str_starts_with( $own, '-' ) !== str_starts_with( $frame, '-' ) ) {
			return 'calc(' . $own . ' + ' . $frame . ')';
		}
		return ( str_starts_with( $own, '-' ) ? 'min(' : 'max(' ) . $own . ', ' . $frame . ')';
	}

	/**
	 * The preserved wrapper fragments of a shell that is no control box, with
	 * only their child slots changed.
	 *
	 * @param array<string,mixed>                  $block Readable shell block.
	 * @param Static_Site_Importer_Form_Plan_State $state Plan state.
	 * @return array<string,mixed>|null
	 */
	private static function group_field( array $block, Static_Site_Importer_Form_Plan_State $state ): ?array {
		$block   = self::with_handoff_caption_order( $block, $state );
		$painted = self::painted_control_frame( $block, $state );
		if ( null !== $painted ) {
			$state->control_frames[ $painted['control'] ] = $painted['frame'];

			$block = self::with_element_class( $block, self::control_frame_hook( $state->scope, $painted['control'] ), $painted['wrapper'] );
			$block = self::with_control_frame_marker( $block );
		} elseif ( self::is_decorated_control_frame( $block, $state ) ) {
			$block = self::with_control_frame_marker( $block );
		}
		$children = array();
		$slots    = array();
		$index    = 0;
		$consumed = self::field_descriptions( $block, $state );
		$legend   = isset( $consumed['legend'] ) ? null : self::legend_block( $block );
		// A captured listbox panel follows the trigger that opens it. A provider
		// field that consumes the trigger renders its own popup, so the captured
		// panel leaves with the trigger.
		$consumed_trigger = false;
		$popup            = self::linked_choice_popup( $block, $state );
		// Whether every child this wrapper loses left no box in the source
		// wrapper's place: a label its provider field now renders (a grid's
		// label cell), or a hidden input.
		$keeps_box = true;
		foreach ( $block['innerContent'] ?? array() as $part ) {
			if ( null !== $part ) {
				$slots[] = $part;
				if ( null !== $legend ) {
					// The producer states a fieldset's legend once, as the group's
					// label; it renders first, inside the group's opening markup.
					$children[] = $legend;
					$slots[]    = null;
					$legend     = null;
				}
				continue;
			}
			$source = $block['innerBlocks'][ $index++ ];
			if ( isset( $consumed[ $index - 1 ] ) || isset( $popup[ $index - 1 ] ) ) {
				$keeps_box = false;
				continue;
			}
			if ( $consumed_trigger && self::is_captured_listbox_panel( $source ) ) {
				$consumed_trigger = false;
				$keeps_box        = false;
				continue;
			}
			$labelled = self::field_in_row_below( $source, $block['innerBlocks'][ $index ] ?? array(), $state );
			if ( null !== $labelled ) {
				$state->field_blocks[ $labelled ] = self::with_unseen_label( $state->field_blocks[ $labelled ] );

				$children[] = $source;
				$slots[]    = null;
				continue;
			}
			$child            = self::substitute( $source, $state, (string) ( $block['blockName'] ?? '' ) );
			$consumed_trigger = null === $child && self::holds_consumed_listbox_trigger( $source, $state );
			if ( null !== $child ) {
				$children[] = $child;
				$slots[]    = null;
			} elseif ( ! self::is_provider_field_label( $source, $state ) && ! self::is_hidden_input( $source, $state ) ) {
				$keeps_box = false;
			}
		}
		// A wrapper left holding nothing held only suppressed controls: it was
		// their field box, which renders with them or not at all. A wrapper that
		// held only a label its provider field now renders keeps its own box:
		// it is still an item of its parent's layout, and its placement, margin
		// and per-device presentation (a label cell's row spacing) still apply.
		// So does a wrapper that held only hidden inputs: they never rendered,
		// and the empty box still takes a row and a gap of a grid or flex form.
		if ( 0 < $index && array() === $children && ! $keeps_box ) {
			return null;
		}
		$source_children = is_array( $block['innerBlocks'] ?? null ) ? $block['innerBlocks'] : array();
		if ( 1 === count( $children ) && ( self::is_option_box( $block, $state ) || ( isset( $consumed['legend'] ) && self::is_bare_legend_group( $block ) ) ) ) {
			return $children[0];
		}
		$block['innerBlocks']  = $children;
		$block['innerContent'] = $slots;
		if ( 0 < $index && array() === $children ) {
			// The editor shows an empty group as a layout picker, which would push
			// the fields below it down. The editor stylesheet hides it by this class.
			$block = self::with_saved_class( $block, 'static-site-importer-empty-visual-group' );
		}
		$row   = self::radio_row_wrapper( $block, $state, $source_children );
		$block = null === $row ? $block : self::with_saved_class( $block, self::radio_row_wrapper_class( $state->scope, $row ) );
		return self::is_radio_fieldset_wrapper( $block, $state, $source_children ) ? self::without_saved_box( $block ) : $block;
	}

	/**
	 * Whether a group held one radio of a provider radio field with several
	 * options. It was that option's own box, which the provider option now
	 * presents; the field in its place holds every option.
	 */
	private static function is_option_box( array $block, Static_Site_Importer_Form_Plan_State $state ): bool {
		$held = self::control_indices( $block );
		foreach ( $state->radio_option_groups as $group ) {
			if ( 1 === count( $held ) && count( $group['controls'] ) > 1 && in_array( $held[0], $group['controls'], true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether a group is only the producer's holder of a fieldset's legend. The
	 * provider field shows the legend, and the source has no such element: left
	 * in place, it would keep the source fieldset inside it from filling its row.
	 *
	 * @param array<string,mixed> $block Readable group.
	 */
	private static function is_bare_legend_group( array $block ): bool {
		$classes = preg_split( '/\s+/', (string) ( $block['attrs']['className'] ?? '' ), -1, PREG_SPLIT_NO_EMPTY );
		return 'core/group' === ( $block['blockName'] ?? '' ) && array() === array_diff_key( $block['attrs'] ?? array(), array( 'className' => true ) )
			&& array() === array_diff( false === $classes ? array() : $classes, array( 'blocks-engine-css-owned-layout', 'blocks-engine-css-owned-flow' ) );
	}

	/** Whether a readable slot is a source `<input type="hidden">`. */
	private static function is_hidden_input( array $block, Static_Site_Importer_Form_Plan_State $state ): bool {
		$control = $state->controls[ $block['form_control_index'] ?? -1 ] ?? array();
		return 'input' === strtolower( (string) ( $control['tag'] ?? '' ) ) && 'hidden' === strtolower( (string) ( $control['type'] ?? '' ) );
	}

	/**
	 * Save a group's box as zero margin, padding and border: its own settings,
	 * so the source classes it keeps draw none of the box, and a box its owner
	 * sets in the editor shows. Core saves the same declarations.
	 *
	 * @param array<string,mixed> $block Readable group block.
	 * @return array<string,mixed>
	 */
	private static function without_saved_box( array $block ): array {
		$tag = new WP_HTML_Tag_Processor( (string) $block['innerContent'][0] );
		if ( ! $tag->next_tag() ) {
			return $block;
		}
		$sides        = array( 'top', 'right', 'bottom', 'left' );
		$style        = is_array( $block['attrs']['style'] ?? null ) ? $block['attrs']['style'] : array();
		$declarations = array_filter(
			array_map( 'trim', explode( ';', (string) $tag->get_attribute( 'style' ) ) ),
			static fn( string $declaration ): bool => '' !== $declaration && 1 !== preg_match( '/^(?:margin|padding|border-width|border-(?:top|right|bottom|left)-(?:width|style|color))\b/', $declaration )
		);

		$declarations[] = 'border-width:0px';
		foreach ( array( 'margin', 'padding' ) as $property ) {
			$style['spacing'][ $property ] = array_fill_keys( $sides, '0px' );
			foreach ( $sides as $side ) {
				$declarations[] = $property . '-' . $side . ':0px';
			}
		}
		$style['border'] = array( 'width' => '0px' ) + array_diff_key( is_array( $style['border'] ?? null ) ? $style['border'] : array(), array_flip( $sides ) );
		$tag->set_attribute( 'style', implode( ';', $declarations ) );
		$block['innerContent'][0] = $tag->get_updated_html();
		$block['attrs']['style']  = $style;
		return $block;
	}

	/**
	 * Whether a preserved group kept a source fieldset's classes around the
	 * provider choice field standing for that fieldset: the lowest readable
	 * group holding every choice of that field. The provider fieldset takes the
	 * source box, so the group draws none (without_saved_box()). A fieldset with
	 * no classes or no reported box leaves no such group.
	 *
	 * @param array<string,mixed>                  $block           Substituted readable group.
	 * @param Static_Site_Importer_Form_Plan_State $state           Plan state.
	 * @param array<int,array<string,mixed>>       $source_children The group's readable children before substitution.
	 */
	private static function is_radio_fieldset_wrapper( array $block, Static_Site_Importer_Form_Plan_State $state, array $source_children ): bool {
		if ( 'core/group' !== ( $block['blockName'] ?? '' ) || ! is_string( $block['innerContent'][0] ?? null ) ) {
			return false;
		}
		$held = array();
		foreach ( $source_children as $child ) {
			$held = array_merge( $held, self::control_indices( $child ) );
		}
		$block_classes = preg_split( '/\s+/', (string) ( $block['attrs']['className'] ?? '' ) );
		foreach ( $state->radio_option_groups as $position => $group ) {
			if ( array() === $group['fieldset_box'] || ! empty( $group['fieldset_wrapper'] ) || array() !== array_diff( $group['controls'], $held ) ) {
				continue;
			}
			$classes = array();
			foreach ( $state->form['layout_graph']['nodes'] ?? array() as $node ) {
				if ( is_array( $node ) && ( $node['id'] ?? null ) === $group['fieldset'] ) {
					$classes = is_array( $node['source']['classes'] ?? null ) ? $node['source']['classes'] : array();
				}
			}
			if ( array() === $classes || false === $block_classes || array() !== array_diff( $classes, $block_classes ) ) {
				continue;
			}
			$state->radio_option_groups[ $position ]['fieldset_wrapper'] = true;
			return true;
		}
		return false;
	}

	/**
	 * The hook of a source option-group row that now holds only its provider
	 * radio field. The row's layout lays out the provider option list
	 * (choice_row_presentation()), so the row itself must lay out nothing:
	 * its tracks would hold the whole field as one item.
	 */
	public static function radio_row_wrapper_class( string $scope, string $row ): string {
		return Static_Site_Importer_Form_Presentation::layout_node_class( $scope, $row ) . '-destination-row';
	}

	/**
	 * The option-group row a preserved wrapper stands for: the wrapper is the
	 * lowest readable block holding every radio of a provider radio field whose
	 * options took that row (the layout graph's lowest shared ancestor of the
	 * radios), and it carries the row's source classes.
	 *
	 * @param array<string,mixed>                  $block           Substituted readable group.
	 * @param Static_Site_Importer_Form_Plan_State $state           Plan state.
	 * @param array<int,array<string,mixed>>       $source_children The group's readable children before substitution.
	 */
	private static function radio_row_wrapper( array $block, Static_Site_Importer_Form_Plan_State $state, array $source_children ): ?string {
		if ( 'core/group' !== ( $block['blockName'] ?? '' ) || ! is_string( $block['innerContent'][0] ?? null ) ) {
			return null;
		}
		foreach ( $state->radio_option_groups as $position => $group ) {
			if ( null === $group['row'] || ! empty( $group['wrapper'] ) ) {
				continue;
			}
			$holders = 0;
			$held    = array();
			foreach ( $source_children as $child ) {
				$members  = array_intersect( self::control_indices( $child ), $group['controls'] );
				$holders += array() === $members ? 0 : 1;
				$held     = array_merge( $held, $members );
			}
			if ( $holders < 2 || array() !== array_diff( $group['controls'], $held ) ) {
				continue;
			}
			$classes = array();
			foreach ( $state->form['layout_graph']['nodes'] ?? array() as $node ) {
				if ( is_array( $node ) && ( $node['id'] ?? null ) === $group['row'] ) {
					$classes = is_array( $node['source']['classes'] ?? null ) ? $node['source']['classes'] : array();
				}
			}
			$block_classes = preg_split( '/\s+/', (string) ( $block['attrs']['className'] ?? '' ) );
			if ( false === $block_classes || array() !== array_diff( $classes, $block_classes ) ) {
				continue;
			}
			$state->radio_option_groups[ $position ]['wrapper'] = true;
			return $group['row'];
		}
		return null;
	}

	/**
	 * Whether a group frames one control together with content-free decoration
	 * (a leading icon), while the control's caption sits outside the group.
	 *
	 * The producer splits a control's own box only from wrappers holding the
	 * control alone, so this frame stays an ordinary group, and the provider
	 * field (caption and control together) takes the control's slot inside
	 * it. The source frame held only the control: its decoration centres and
	 * paints against the control, not against caption and control. The group
	 * is marked for the runtime, which moves it around the rendered control
	 * (in the provider runtime).
	 * Only a field that renders one bare input or textarea qualifies.
	 *
	 * @param array<string,mixed>                  $block Readable block.
	 * @param Static_Site_Importer_Form_Plan_State $state Plan state.
	 */
	private static function is_decorated_control_frame( array $block, Static_Site_Importer_Form_Plan_State $state ): bool {
		if ( 'core/group' !== ( $block['blockName'] ?? '' ) || ! is_string( $block['innerContent'][0] ?? null ) ) {
			return false;
		}
		$control    = null;
		$decoration = 0;
		foreach ( is_array( $block['innerBlocks'] ?? null ) ? $block['innerBlocks'] : array() as $child ) {
			if ( is_int( $child['form_control_index'] ?? null ) ) {
				if ( null !== $control ) {
					return false;
				}
				$control = $child['form_control_index'];
				continue;
			}
			if ( ! self::is_content_free_decoration( $child ) ) {
				return false;
			}
			++$decoration;
		}
		// The painted frame around this control already moves whole.
		return null !== $control && 0 < $decoration && ! isset( $state->control_frames[ $control ] ) && self::is_frameable_control( $control, $state )
			&& ! self::source_group_holds_copy( $block, $control, $state->form );
	}

	/**
	 * Whether the source drew copy inside a group around one control. The
	 * producer lifts a control's label out of the readable tree wherever the
	 * label stood, so a caption inside the group is visible only in the source.
	 * False when the source element is not known.
	 *
	 * @param array<string,mixed> $block   Readable group block.
	 * @param int                 $control The control the group holds.
	 * @param array<string,mixed> $form    Producer form.
	 */
	private static function source_group_holds_copy( array $block, int $control, array $form ): bool {
		$nodes = array_column( $form['layout_graph']['nodes'] ?? array(), null, 'id' );
		$node  = $nodes[ $nodes[ 'control-' . $control ]['parent'] ?? '' ] ?? null;
		$saved = self::saved_elements( $block )[0] ?? array();
		while ( is_array( $node ) && ( array() === ( $node['source']['classes'] ?? array() ) || array() !== array_diff( $node['source']['classes'], $saved ) ) ) {
			$node = $nodes[ $node['parent'] ?? '' ] ?? null;
		}
		$selector = $node['source']['selector'] ?? null;
		if ( ! is_string( $selector ) ) {
			return false;
		}
		$content = self::stated_foreign_content( $form, $selector, 0 );
		if ( null !== $content ) {
			return array() !== $content;
		}
		$frame = self::source_frame_element( $form, $selector );
		return $frame instanceof DOMElement && ! self::source_element_holds_control_alone( $frame );
	}

	/**
	 * Whether a control's provider field renders one bare input or textarea,
	 * with its caption outside the control, so a frame can move around it.
	 */
	private static function is_frameable_control( int $control, Static_Site_Importer_Form_Plan_State $state ): bool {
		if ( isset( $state->suppressed_controls[ $control ] ) || ! isset( $state->field_blocks[ $control ] )
			|| Static_Site_Importer_Form_Presentation_Descriptor::source_label_wraps_control( $state->form, $control ) ) {
			return false;
		}
		$field = $state->field_blocks[ $control ];
		foreach ( $field['innerBlocks'] ?? array() as $inner ) {
			if ( self::provider_markup( 'input' ) === ( $inner['name'] ?? null ) ) {
				return 'dropdown' !== strtolower( trim( (string) ( $inner['attrs']['type'] ?? '' ) ) );
			}
			// A telephone field renders a bare tel input unless it shows a country selector.
			if ( self::provider_markup( 'phone_input' ) === ( $inner['name'] ?? null ) ) {
				return empty( $field['attrs']['showCountrySelector'] );
			}
		}
		return false;
	}

	/**
	 * The painted source frame a block saves around one control, when the
	 * control sits deeper in it, or beside its captured option list.
	 *
	 * The producer states a control's painted frame (`control_containers`).
	 * The block saving that element is the frame when everything it holds is
	 * the control, content-free decoration, and the control's hidden captured
	 * listbox panel. The source decides whether the frame holds copy: the
	 * producer lifts a control's label out of the readable tree wherever the
	 * label stood, so a caption inside the frame is visible only there.
	 *
	 * @param array<string,mixed>                  $block Readable block.
	 * @param Static_Site_Importer_Form_Plan_State $state Plan state.
	 * @return array{control:int,wrapper:int,frame:array{before:int,after:int,height:string}}|null
	 */
	private static function painted_control_frame( array $block, Static_Site_Importer_Form_Plan_State $state ): ?array {
		$indices = self::control_indices( $block );
		if ( 1 !== count( $indices ) || isset( $state->control_frames[ $indices[0] ] ) || ! is_string( $block['innerContent'][0] ?? null ) || ! self::is_frameable_control( $indices[0], $state ) ) {
			return null;
		}
		$control  = $indices[0];
		$levels   = self::control_frame_levels( $block, $control );
		$selector = array_column( $state->form['presentation_graph']['control_containers'] ?? array(), 'source_selector', 'index' )[ $control ] ?? null;
		if ( null === $levels || ! is_string( $selector ) ) {
			return null;
		}
		$nodes = array_column( $state->form['layout_graph']['nodes'] ?? array(), null, 'id' );
		$node  = $nodes[ $nodes[ 'control-' . $control ]['parent'] ?? '' ] ?? null;
		$depth = 1;
		while ( is_array( $node ) && ( $node['source']['selector'] ?? null ) !== $selector ) {
			$node = $nodes[ $node['parent'] ?? '' ] ?? null;
			++$depth;
		}
		if ( ! is_array( $node ) ) {
			return null;
		}
		$classes  = $node['source']['classes'] ?? array();
		$elements = self::saved_elements( $block );
		$wrapper  = null;
		foreach ( $elements as $key => $element ) {
			$matches = array() === $classes ? $levels + count( $elements ) - $key === $depth : array() === array_diff( $classes, $element );
			$wrapper = $matches ? $key : $wrapper;
		}
		if ( null === $wrapper || ! self::source_frame_holds_control_alone( $state->form, $selector, $wrapper ) ) {
			return null;
		}
		$children = array_values( array_filter( $block['innerBlocks'], static fn( array $child ): bool => ! self::is_hidden_listbox_panel( $child ) ) );
		// Decorations take columns beside the control only when they are the
		// painted element's own children.
		$position = count( $elements ) - 1 === $wrapper ? (int) key( array_filter( $children, static fn( array $child ): bool => array() !== self::control_indices( $child ) ) ) : 0;
		$layout   = $node['layout'] ?? array();
		$height   = (string) ( $layout['min_height'] ?? $layout['height'] ?? '' );
		return array(
			'control' => $control,
			'wrapper' => $wrapper,
			'frame'   => array(
				'before' => $position,
				'after'  => count( $elements ) - 1 === $wrapper ? count( $children ) - 1 - $position : 0,
				'height' => 1 === preg_match( '/^[0-9]{1,4}(?:\.[0-9]{1,4})?(?:px|rem|em)$/D', $height ) ? $height : '',
			),
		);
	}

	/**
	 * How many saved elements stand between a block's own and the control it
	 * holds, or null when the block holds anything beside the control but
	 * decoration and the control's hidden option list.
	 *
	 * @param array<string,mixed> $block   Readable block.
	 * @param int                 $control The control the block holds.
	 */
	private static function control_frame_levels( array $block, int $control ): ?int {
		if ( isset( $block['form_control_box'] ) || ! self::is_plain_wrapper( $block ) ) {
			return null;
		}
		$levels = null;
		foreach ( $block['innerBlocks'] ?? array() as $child ) {
			if ( ( $child['form_control_index'] ?? null ) === $control ) {
				$levels = 0;
				continue;
			}
			if ( array( $control ) === self::control_indices( $child ) ) {
				$inner = self::control_frame_levels( $child, $control );
				if ( null === $inner ) {
					return null;
				}
				$levels = $inner + count( self::saved_elements( $child ) );
				continue;
			}
			if ( ! self::is_hidden_listbox_panel( $child ) && ! self::is_frame_decoration( $child ) ) {
				return null;
			}
		}
		return $levels;
	}

	/**
	 * Whether a block only wraps its children in `div` or `span` elements.
	 *
	 * @param array<string,mixed> $block Readable block.
	 */
	private static function is_plain_wrapper( array $block ): bool {
		$wrappers = $block['attrs']['wrappers'] ?? null;
		if ( str_ends_with( (string) ( $block['blockName'] ?? '' ), '/layout-shell' ) && is_array( $wrappers ) && array() !== $wrappers ) {
			return array() === array_diff( array_map( static fn( mixed $wrapper ): string => strtolower( (string) ( $wrapper['tagName'] ?? 'div' ) ), $wrappers ), array( 'div', 'span' ) );
		}
		return 'core/group' === ( $block['blockName'] ?? '' ) && 'div' === ( $block['attrs']['tagName'] ?? 'div' );
	}

	/**
	 * Content-free decoration, alone or in wrappers of its own.
	 *
	 * @param array<string,mixed> $block Readable block.
	 */
	private static function is_frame_decoration( array $block ): bool {
		if ( ! self::is_plain_wrapper( $block ) ) {
			return self::is_content_free_decoration( $block );
		}
		return array() === array_filter( $block['innerBlocks'] ?? array(), static fn( array $child ): bool => ! self::is_frame_decoration( $child ) );
	}

	/**
	 * The class tokens of each element a wrapper block saves, outermost first.
	 *
	 * @param array<string,mixed> $block Readable wrapper block.
	 * @return array<int,array<int,string>>
	 */
	private static function saved_elements( array $block ): array {
		$wrappers = is_array( $block['attrs']['wrappers'] ?? null ) && array() !== $block['attrs']['wrappers']
			? array_column( $block['attrs']['wrappers'], 'attributes' )
			: array( array( 'class' => $block['attrs']['className'] ?? '' ) );
		return array_map( static fn( mixed $attributes ): array => Static_Site_Importer_Form_Presentation::class_tokens( $attributes ), $wrappers );
	}

	/**
	 * Whether a source frame, and the wrappers its block saves around it, hold
	 * no copy, label or second interaction beside the control and its hidden
	 * option list.
	 *
	 * @param array<string,mixed> $form     Producer form.
	 * @param string              $selector The frame's source selector.
	 * @param int                 $wrappers How many saved wrappers surround the frame.
	 */
	private static function source_frame_holds_control_alone( array $form, string $selector, int $wrappers ): bool {
		$content = self::stated_foreign_content( $form, $selector, $wrappers );
		if ( null !== $content ) {
			return array() === $content;
		}
		$frame = self::source_frame_element( $form, $selector );
		while ( $frame instanceof DOMElement && 0 < $wrappers-- ) {
			$frame = $frame->parentNode;
		}
		return $frame instanceof DOMElement && self::source_element_holds_control_alone( $frame );
	}

	/**
	 * What the producer states an element some levels above a source frame holds
	 * besides controls. Form markup is an excerpt, so a field late in a long form
	 * is known only from this fact.
	 *
	 * @param array<string,mixed> $form     Producer form.
	 * @param string              $selector The frame's source selector.
	 * @param int                 $levels   How many levels above the frame.
	 * @return array<int,string>|null Null when the producer does not state it.
	 */
	private static function stated_foreign_content( array $form, string $selector, int $levels ): ?array {
		$stated = array();
		foreach ( $form['layout_graph']['nodes'] ?? array() as $node ) {
			if ( isset( $node['foreign_content'] ) ) {
				$stated[ $node['source']['selector'] ] = $node['foreign_content'];
			}
		}
		$steps = explode( ' > ', $selector );
		$steps = array_slice( $steps, 0, count( $steps ) - $levels );
		$held  = $stated[ implode( ' > ', $steps ) ] ?? null;
		// The graph leaves out elements without layout. One that holds more than
		// controls says nothing about the element below it; one that does not, does.
		for ( $depth = count( $steps ) - 1; null === $held && 0 < $depth; --$depth ) {
			$outer = $stated[ implode( ' > ', array_slice( $steps, 0, $depth ) ) ] ?? null;
			if ( null !== $outer ) {
				return array() === $outer ? $outer : null;
			}
		}
		return $held;
	}

	/**
	 * The element of a form's source markup a producer selector names.
	 *
	 * @param array<string,mixed> $form     Producer form.
	 * @param string              $selector Source selector inside the form.
	 */
	private static function source_frame_element( array $form, string $selector ): ?DOMElement {
		$root = (string) ( $form['selector'] ?? '' );
		if ( '' === $root || ! str_starts_with( $selector, $root . ' > ' ) || ! is_string( $form['html'] ?? null ) || '' === $form['html'] || ! class_exists( 'DOMDocument' ) ) {
			return null;
		}
		$document = new DOMDocument();
		$previous = libxml_use_internal_errors( true );
		$loaded   = $document->loadHTML( '<?xml encoding="utf-8" ?>' . $form['html'] );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );
		$frame = $loaded ? $document->getElementsByTagName( 'body' )->item( 0 )?->firstElementChild : null;
		foreach ( explode( ' > ', substr( $selector, strlen( $root ) + 3 ) ) as $step ) {
			if ( ! $frame instanceof DOMElement || 1 !== preg_match( '/^([a-z][a-z0-9-]*):nth-of-type\(([0-9]+)\)$/D', $step, $match ) ) {
				return null;
			}
			$position = (int) $match[2];
			$found    = null;
			foreach ( $frame->childNodes as $child ) {
				if ( $child instanceof DOMElement && strtolower( $child->tagName ) === $match[1] && 0 === --$position ) {
					$found = $child;
					break;
				}
			}
			$frame = $found;
		}
		return $frame instanceof DOMElement ? $frame : null;
	}

	/**
	 * Whether a source element holds no copy, label or second interaction
	 * beside its control and the control's hidden option list.
	 *
	 * @param DOMElement $frame  Source element.
	 * @param string     $except XPath condition content must meet to count.
	 */
	private static function source_element_holds_control_alone( DOMElement $frame, string $except = 'true()' ): bool {
		$outside = 'not(ancestor-or-self::*[@hidden and @data-blocks-engine-capture-listbox-panel]) and ' . $except;
		$content = ( new DOMXPath( $frame->ownerDocument ) )->query(
			'.//*[self::label or self::a or self::button or self::select][' . $outside . ']'
			. '|.//text()[translate(normalize-space(.), "' . "\u{a0}\u{200b}" . '", "") != ""][' . $outside . '][not(ancestor::svg or ancestor::style or ancestor::script or ancestor::textarea)]',
			$frame
		);
		return false !== $content && 0 === $content->length;
	}

	/** The hook of a control's painted source frame. */
	private static function control_frame_hook( string $scope, int $index ): string {
		return Static_Site_Importer_Form_Presentation_Descriptor::presentation_node_class( $scope, $index, 'control' ) . '-destination-frame';
	}

	/**
	 * Paint each kept control frame on the frame itself. The container
	 * destination otherwise paints the field's layout hook, which reaches the
	 * control inside the frame, and in the editor the caption with it. The
	 * editor paints the row of the frame that holds the control
	 * (Form_Presentation_Overlay::with_control_frames()).
	 *
	 * @param array<int,array<string,mixed>>                         $descriptors Presentation descriptors by control index.
	 * @param string                                                 $scope       Provider form scope.
	 * @param array<int,array{before:int,after:int,height:string}> $frames      Kept frames by control index.
	 * @return array<int,array<string,mixed>>
	 */
	public static function with_control_frame_destinations( array $descriptors, string $scope, array $frames ): array {
		foreach ( array_keys( array_intersect_key( $frames, $descriptors ) ) as $index ) {
			$hook   = self::control_frame_hook( $scope, $index );
			$editor = array( 'selector' => '{scope} .' . $hook . '::before' );

			$descriptors[ $index ]['destinations'] = self::with_control_box_container( $descriptors[ $index ]['destinations'], $scope, $hook, $editor );
		}
		return $descriptors;
	}

	/**
	 * The hooks and arrangement the editor lays each kept control frame out by.
	 *
	 * @param array<int,array<string,mixed>>                         $descriptors Presentation descriptors by control index.
	 * @param string                                                 $scope       Provider form scope.
	 * @param array<int,array{before:int,after:int,height:string}> $frames      Kept frames by control index.
	 * @return array<int,array{hook:string,control:string,before:int,after:int,height:string}>
	 */
	public static function editor_control_frames( array $descriptors, string $scope, array $frames ): array {
		$rows = array();
		foreach ( $frames as $index => $frame ) {
			$control = $descriptors[ $index ]['phone_destinations'][0]['class'] ?? $descriptors[ $index ]['control_class'] ?? '';
			if ( '' !== $control ) {
				$rows[] = array(
					'hook'    => self::control_frame_hook( $scope, $index ),
					'control' => $control,
				) + $frame;
			}
		}
		return $rows;
	}

	/**
	 * Whether a readable block renders no copy and no interaction: an image
	 * with neither link nor caption, as a lowered inline icon arrives.
	 *
	 * @param array<string,mixed> $block Readable block.
	 */
	private static function is_content_free_decoration( array $block ): bool {
		if ( 'core/image' !== ( $block['blockName'] ?? '' ) || ! empty( $block['innerBlocks'] ) ) {
			return false;
		}
		$html = (string) ( $block['innerHTML'] ?? '' );
		return '' === trim( (string) ( $block['attrs']['href'] ?? '' ) ) && ! preg_match( '/<(?:a|figcaption)\b/i', $html );
	}

	/**
	 * Mark a decorated control frame on its outermost saved element, in both the
	 * block's className and its opening fragment, so the saved markup stays
	 * what core/group saves for that className.
	 *
	 * @param array<string,mixed> $block Readable group block.
	 * @return array<string,mixed>
	 */
	private static function with_control_frame_marker( array $block ): array {
		return self::with_element_class( $block, Static_Site_Importer_Form_Fallback_Contract::CONTROL_FRAME_CLASS );
	}

	/**
	 * Add one class to a group's saved class list, in both the block's
	 * className and its opening fragment.
	 *
	 * @param array<string,mixed> $block      Readable group block.
	 * @param string              $class_name Class to add.
	 * @return array<string,mixed>
	 */
	private static function with_saved_class( array $block, string $class_name ): array {
		$tag = new WP_HTML_Tag_Processor( (string) $block['innerContent'][0] );
		if ( ! $tag->next_tag() ) {
			return $block;
		}
		$tag->add_class( $class_name );
		$block['innerContent'][0]    = $tag->get_updated_html();
		$block['attrs']['className'] = trim( (string) ( $block['attrs']['className'] ?? '' ) . ' ' . $class_name );
		return $block;
	}

	/**
	 * Move source descriptions into the provider field between label and input.
	 * The provider helpText renders after the input, so it cannot own this copy.
	 * A legend naming exactly one field is its caption, not extra group copy.
	 *
	 * @param array<string,mixed>                  $block Readable block.
	 * @param Static_Site_Importer_Form_Plan_State $state Plan state.
	 * @return array<int|string,true> Consumed child slots and legend flag.
	 */
	private static function field_descriptions( array $block, Static_Site_Importer_Form_Plan_State $state ): array {
		$consumed = array();
		$indices  = self::control_indices( $block );
		$legend   = $block['form_field'] ?? array();
		$radio    = $state->radio_groups['groups'][ $indices[0] ?? -1 ] ?? null;
		$html     = $legend['label'] ?? '';
		if ( 'group' === ( $legend['kind'] ?? null ) && is_string( $html ) && is_array( $radio ) && ( $radio['radio_members'] ?? null ) === $indices ) {
			$index   = $indices[0];
			$text    = preg_replace( '/\s+/', ' ', trim( html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
			$others  = array_slice( $indices, 1 );
			$members = array_filter( $others, static fn( int $member ): bool => 'radio_group_member' === ( $state->field_contract[ $member ]['reason_code'] ?? null ) );
			if ( is_string( $text ) && '' !== $text && ( $radio['label'] ?? null ) === $text && isset( $state->field_blocks[ $index ] ) && $others === $members ) {
				$attrs                         = is_array( $legend['label_attributes'] ?? null ) ? $legend['label_attributes'] : array();
				$state->field_blocks[ $index ] = self::with_legend_caption( $state->field_blocks[ $index ], $html, $attrs );
				$consumed['legend']            = true;
			}
		}
		if ( 1 === count( $indices ) && 'group' === ( $legend['kind'] ?? null ) ) {
			$index   = $indices[0];
			$control = $state->form['controls'][ $index ] ?? array();
			if ( is_string( $html ) && '' !== $html && isset( $state->field_blocks[ $index ] ) && class_exists( 'DOMDocument' ) ) {
				$doc      = new DOMDocument();
				$previous = libxml_use_internal_errors( true );
				$doc->loadHTML( '<?xml encoding="UTF-8"><div>' . $html . '</div>' );
				libxml_clear_errors();
				libxml_use_internal_errors( $previous );
				$xpath        = new DOMXPath( $doc );
				$descriptions = array();
				$nodes        = $xpath->query( '//p[contains(concat(" ", normalize-space(@class), " "), " description ")]' );
				foreach ( false === $nodes ? array() : $nodes as $node ) {
					if ( ! $node instanceof DOMElement || null === $node->parentNode ) {
						continue;
					}
					$descriptions[] = array(
						'name'    => 'core/paragraph',
						'attrs'   => array( 'className' => $node->getAttribute( 'class' ) ),
						'wrapper' => 'paragraph',
						'content' => $node->textContent,
					);
					$node->parentNode->removeChild( $node );
				}
				$text   = trim( $doc->textContent );
				$marker = (string) ( $control['required_text'] ?? '' );
				if ( '' !== $marker && str_ends_with( $text, $marker ) ) {
					$text = trim( substr( $text, 0, -strlen( $marker ) ) );
				}
				if ( '' !== $text && trim( (string) ( $control['label'] ?? '' ) ) === $text ) {
					$consumed['legend']            = true;
					$state->field_blocks[ $index ] = self::with_legend_caption( $state->field_blocks[ $index ], $html );
					foreach ( $descriptions as $description ) {
						self::insert_description( $state->field_blocks[ $index ], $description );
					}
				}
			}
		}
		// Copy the source shows after the field keeps its own paragraph there,
		// so the provider must not print the same words again under the control.
		$active = array_values( array_filter( $indices, static fn( int $index ): bool => ! isset( $state->suppressed_controls[ $index ] ) ) );
		$help   = 1 === count( $active ) ? ( $state->field_blocks[ $active[0] ]['attrs']['helpText'] ?? null ) : null;
		if ( is_string( $help ) && '' !== $help && in_array( $help, self::paragraphs_after_control( $block, $active[0] ), true ) ) {
			unset( $state->field_blocks[ $active[0] ]['attrs']['helpText'] );
		}
		foreach ( $block['innerBlocks'] ?? array() as $slot => $child ) {
			// A sibling option label belongs to the control in this wrapper,
			// even when another group reuses its authored id.
			if ( str_ends_with( (string) ( $child['blockName'] ?? '' ), '/authored-label' ) && 1 === count( self::control_indices( $block ) ) ) {
				foreach ( self::control_indices( $block ) as $index ) {
					$control = $state->controls[ $index ] ?? array();
					if ( in_array( $control['type'] ?? '', array( 'radio', 'checkbox' ), true ) && ( isset( $state->radio_groups['groups'][ $index ] ) || isset( $state->suppressed_controls[ $index ] ) ) && '' !== ( $control['id'] ?? '' ) && ( $child['attrs']['htmlFor'] ?? null ) === $control['id'] ) {
						$consumed[ $slot ] = true;
					}
				}
			}
			$captioned = self::captioned_choice_group( $child, $state );
			if ( null !== $captioned && isset( $state->field_blocks[ $captioned ] ) ) {
				// The provider label takes the caption's presentation; the caption
				// itself leaves its slot as any provider-rendered label does
				// (is_provider_field_label()).
				$state->field_blocks[ $captioned ] = self::with_legend_caption( $state->field_blocks[ $captioned ], $child['innerHTML'] ?? '', array_intersect_key( $child['attrs'] ?? array(), array( 'style' => true ) ) );
				continue;
			}
			if ( 'core/paragraph' !== ( $child['blockName'] ?? '' ) || isset( $child['form_control_index'] ) ) {
				continue;
			}
			$next    = $block['innerBlocks'][ $slot + 1 ] ?? array();
			$indices = array_values( array_filter( self::control_indices( $next ), static fn( int $index ): bool => ! isset( $state->suppressed_controls[ $index ] ) ) );
			if ( 1 !== count( $indices ) ) {
				continue;
			}
			$index = $indices[0];
			$field = $state->field_blocks[ $index ] ?? array();
			$text  = trim( html_entity_decode( wp_strip_all_tags( $child['innerHTML'] ?? '' ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
			// A separate group caption becomes the field caption, at this
			// source position, rather than also surviving as paragraph copy.
			// A field label nobody sees takes no caption away.
			$group = $state->radio_groups['groups'][ $index ] ?? null;
			if ( is_array( $group ) && false !== ( $group['label_visible'] ?? null ) && '' !== $text && ( $group['label'] ?? null ) === $text ) {
				$state->field_blocks[ $index ] = self::with_legend_caption( $field, $child['innerHTML'] ?? '' );
				$consumed[ $slot ]             = true;
				continue;
			}
			if ( '' === $text || ( $field['attrs']['helpText'] ?? null ) !== $text ) {
				continue;
			}
			// An unlabelled control's preceding copy is its visible caption,
			// not help that the provider can discard from inside the field block.
			// Only promote copy already bound as this field's description;
			// explicit labels and unrelated paragraphs keep their contracts.
			$control = $state->controls[ $index ] ?? array();
			if ( '' === trim( (string) ( $control['label'] ?? '' ) ) && empty( $control['label_id'] ) ) {
				foreach ( $state->field_blocks[ $index ]['innerBlocks'] ?? array() as $key => $label ) {
					if ( self::provider_markup( 'label' ) !== ( $label['name'] ?? '' ) ) {
						continue;
					}
					$attrs          = &$state->field_blocks[ $index ]['innerBlocks'][ $key ]['attrs'];
					$attrs['label'] = $text;
					unset( $attrs['metadata']['blockVisibility'] );
					if ( empty( $attrs['metadata'] ) ) {
						unset( $attrs['metadata'] );
					}
					$attrs = array_replace( $attrs, array_intersect_key( $child['attrs'] ?? array(), array_flip( array( 'className', 'style' ) ) ) );
					unset( $attrs );
				}
				unset( $state->field_blocks[ $index ]['attrs']['helpText'] );
				$consumed[ $slot ] = true;
				continue;
			}
			self::insert_description( $state->field_blocks[ $index ], array(
				'name'    => 'core/paragraph',
				'attrs'   => $child['attrs'] ?? array(),
				'wrapper' => 'paragraph',
				'content' => $text,
			) );
			$consumed[ $slot ] = true;
		}
		return $consumed;
	}

	/**
	 * Text of the readable paragraphs that follow a control inside a block.
	 *
	 * @param array<string,mixed> $block Readable block.
	 * @param int                 $index Control index.
	 * @param bool                $seen  Whether the control was already passed.
	 * @return array<int,string>
	 */
	private static function paragraphs_after_control( array $block, int $index, bool &$seen = false ): array {
		if ( ( $block['form_control_index'] ?? null ) === $index ) {
			$seen = true;
			return array();
		}
		if ( 'core/paragraph' === ( $block['blockName'] ?? '' ) ) {
			$text = html_entity_decode( wp_strip_all_tags( $block['innerHTML'] ?? '' ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			return $seen ? array( trim( (string) preg_replace( '/\s+/u', ' ', $text ) ) ) : array();
		}
		$paragraphs = array();
		foreach ( $block['innerBlocks'] ?? array() as $child ) {
			array_push( $paragraphs, ...self::paragraphs_after_control( $child, $index, $seen ) );
		}
		return $paragraphs;
	}

	/**
	 * The source legend, or the title element it frames, owns the caption's presentation.
	 *
	 * @param array<string,mixed> $field Provider field.
	 * @param string              $html Source legend content.
	 * @param array<string,mixed> $attrs Readable legend presentation, when carried separately.
	 */
	private static function with_legend_caption( array $field, string $html, array $attrs = array() ): array {
		$field = self::with_label_markup( $field, $html );
		$title = self::text_frame_classes( $html );
		if ( '' === $title && array() === $attrs ) {
			return $field;
		}
		$class = trim( str_replace( 'blocks-engine-synthetic-paragraph', '', ( $attrs['className'] ?? '' ) . ' ' . $title ) );
		foreach ( $field['innerBlocks'] ?? array() as $key => $child ) {
			if ( self::provider_markup( 'label' ) !== ( $child['name'] ?? '' ) ) {
				continue;
			}
			unset( $field['innerBlocks'][ $key ]['attrs']['className'] );
			if ( '' !== $class ) {
				$field['innerBlocks'][ $key ]['attrs']['className'] = $class;
			}
			if ( is_array( $attrs['style'] ?? null ) ) {
				$field['innerBlocks'][ $key ]['attrs']['style'] = $attrs['style'];
			}
		}
		return $field;
	}

	/**
	 * Classes of the elements a caption's markup frames its whole text in,
	 * outermost first (a legend's title, a label's caption-text element).
	 *
	 * The source paints the caption text with those elements' rules, and the
	 * provider caption renders the text directly, so it carries their classes.
	 *
	 * @param string $html Source caption content.
	 */
	private static function text_frame_classes( string $html ): string {
		if ( '' === $html || ! class_exists( 'DOMDocument' ) ) {
			return '';
		}
		$doc      = new DOMDocument();
		$previous = libxml_use_internal_errors( true );
		$doc->loadHTML( '<?xml encoding="UTF-8"><div>' . $html . '</div>', LIBXML_NONET );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );
		$root    = $doc->getElementsByTagName( 'div' )->item( 0 );
		$text    = $root ? trim( $root->textContent ) : ''; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API.
		$classes = array();
		$frame   = '' !== $text ? $root->firstElementChild : null; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API.
		while ( $frame instanceof DOMElement && trim( $frame->textContent ) === $text ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API.
			$classes[] = trim( $frame->getAttribute( 'class' ) );
			$frame     = $frame->firstElementChild; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API.
		}
		return trim( implode( ' ', array_filter( $classes ) ) );
	}

	/**
	 * A provider label also carries the classes of the source label's text frame.
	 *
	 * @param array<string,mixed> $field Provider field.
	 * @param string              $html  Source label content.
	 */
	private static function with_label_text_frame( array $field, string $html ): array {
		$frame = self::text_frame_classes( $html );
		if ( '' === $frame ) {
			return $field;
		}
		foreach ( $field['innerBlocks'] ?? array() as $key => $child ) {
			if ( self::provider_markup( 'label' ) !== ( $child['name'] ?? '' ) ) {
				continue;
			}
			$tokens = preg_split( '/\s+/', trim( (string) ( $child['attrs']['className'] ?? '' ) . ' ' . $frame ), -1, PREG_SPLIT_NO_EMPTY );
			$field['innerBlocks'][ $key ]['attrs']['className'] = implode( ' ', array_unique( false === $tokens ? array() : $tokens ) );
		}
		return $field;
	}

	/**
	 * A text frame sized its height by the source label around it. The provider
	 * label carries the frame's classes itself, and is as tall as its text.
	 */
	private static function release_label_frame_height( Static_Site_Importer_Form_Plan_State $state, int $index ): void {
		foreach ( $state->presentation_descriptors[ $index ]['destinations'] ?? array() as $key => $destination ) {
			if ( 'label' === ( $destination['part'] ?? null ) ) {
				$state->presentation_descriptors[ $index ]['destinations'][ $key ]['resets']['height'] = 'auto';
			}
		}
	}

	/**
	 * A provider label links and styles the same words as the source label.
	 *
	 * The label text is already settled (its description and required marker
	 * moved out), so each source run is placed on its own words there. A label
	 * missing any linked words stays plain text; a styled run whose words moved
	 * out is left out.
	 *
	 * @param array<string,mixed> $field Provider field.
	 * @param string              $html  Source label content.
	 */
	private static function with_label_markup( array $field, string $html ): array {
		if ( ! str_contains( $html, '<' ) || ! class_exists( 'DOMDocument' ) ) {
			return $field;
		}
		$doc      = new DOMDocument();
		$previous = libxml_use_internal_errors( true );
		$doc->loadHTML( '<?xml encoding="UTF-8"><div>' . $html . '</div>', LIBXML_NONET );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );
		$root = $doc->getElementsByTagName( 'div' )->item( 0 );
		foreach ( $root instanceof DOMElement ? $field['innerBlocks'] ?? array() : array() as $key => $child ) {
			if ( ! in_array( $child['name'] ?? '', array( self::provider_markup( 'label' ), self::provider_markup( 'option' ) ), true ) ) {
				continue;
			}
			$label = (string) ( $child['attrs']['label'] ?? '' );
			// An optional field's required marker is already provider markup.
			$end    = strpos( $label, '<span class="grunion-label-required"' );
			$marker = false === $end ? '' : substr( $label, $end );
			$label  = false === $end ? $label : substr( $label, 0, $end );
			$marked = '';
			$offset = 0;
			foreach ( self::label_runs( $root, array( self::label_text( $root ), trim( $label ) ) ) as list( $text, $markup, $linked ) ) {
				$at = strpos( $label, $text, $offset );
				if ( false === $at ) {
					if ( $linked ) {
						continue 2;
					}
					continue;
				}
				$marked .= self::label_html( substr( $label, $offset, $at - $offset ) ) . $markup;
				$offset  = $at + strlen( $text );
			}
			if ( $offset > 0 ) {
				$field['innerBlocks'][ $key ]['attrs']['label'] = $marked . self::label_html( substr( $label, $offset ) ) . $marker;
			}
		}
		return $field;
	}

	/**
	 * The outermost linked or styled runs of a source label, in order.
	 *
	 * A span around the whole label, with or without its required marker, is
	 * the caption itself and not a run in it (see with_label_text_frame()).
	 *
	 * @param DOMElement        $parent_element Label content or an element inside it.
	 * @param array<int,string> $captions       Whole label text in the source and in the provider label.
	 * @return array<int,array{0:string,1:string,2:bool}> Text, markup and whether it holds a link.
	 */
	private static function label_runs( DOMElement $parent_element, array $captions ): array {
		$runs = array();
		foreach ( $parent_element->childNodes as $node ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API.
			if ( ! $node instanceof DOMElement ) {
				continue;
			}
			$text = self::label_text( $node );
			$tags = '' === $text || ( 'span' === $node->tagName && in_array( $text, $captions, true ) ) ? null : self::label_run_tags( $node ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API.
			if ( null === $tags ) {
				$runs = array_merge( $runs, self::label_runs( $node, $captions ) );
				continue;
			}
			$inner  = trim( self::label_run_content( $node ) );
			$runs[] = array( $text, $tags[0] . $inner . $tags[1], str_contains( $tags[0] . $inner, '<a ' ) );
		}
		return $runs;
	}

	/** The content of a label run: its text, with the links and styled runs inside it. */
	private static function label_run_content( DOMElement $element ): string {
		$content = '';
		foreach ( $element->childNodes as $node ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API.
			if ( $node instanceof DOMElement ) {
				$tags     = self::label_run_tags( $node ) ?? array( '', '' );
				$content .= $tags[0] . self::label_run_content( $node ) . $tags[1];
			} elseif ( $node instanceof DOMText ) {
				$content .= self::label_html( (string) preg_replace( '/\s+/u', ' ', $node->data ) );
			}
		}
		return $content;
	}

	/**
	 * The provider rich-text format of a source link, emphasis or styled span.
	 *
	 * RichText keeps a `<mark>` but no bare span. The producer states a styled
	 * span's own paint, and the marker its stylesheet rules select, inline.
	 *
	 * @return array{0:string,1:string}|null Opening and closing tag, or null for no format.
	 */
	private static function label_run_tags( DOMElement $element ): ?array {
		$tag = $element->tagName; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API.
		if ( 'a' === $tag ) {
			$href = (string) preg_replace( '/[\x00-\x20]+/', '', $element->getAttribute( 'href' ) );
			if ( '' === $href || 1 === preg_match( '/^(?!https?:|mailto:|tel:)[a-z][a-z0-9+.-]*:/i', $href ) ) {
				return null;
			}
			return array( '<a href="' . esc_attr( $href ) . '"' . ( '_blank' === $element->getAttribute( 'target' ) ? ' target="_blank"' : '' ) . '>', '</a>' );
		}
		$style = trim( $element->getAttribute( 'style' ) );
		if ( ! str_contains( $style, '--blocks-engine-richtext-marker:' ) ) {
			$style = self::label_text_style( $style );
		}
		if ( in_array( $tag, array( 'em', 'strong', 'i', 'b', 'small', 'sub', 'sup' ), true ) ) {
			return array( '<' . $tag . ( '' === $style ? '' : ' style="' . esc_attr( $style ) . '"' ) . '>', '</' . $tag . '>' );
		}
		if ( 'span' !== $tag || '' === $style ) {
			return null;
		}
		$colored = 1 === preg_match( '/(?:^|;)\s*color\s*:/i', $style );
		if ( ! str_contains( $style, '--blocks-engine-richtext-marker:' ) ) {
			// Browsers paint a `<mark>` black on yellow.
			$style .= ( 1 === preg_match( '/(?:^|;)\s*background-color\s*:/i', $style ) ? '' : ';background-color:transparent' ) . ( $colored ? '' : ';color:inherit' );
		}
		$class = trim( $element->getAttribute( 'class' ) . ( $colored ? ' has-inline-color' : '' ) );
		return array( '<mark style="' . esc_attr( $style ) . '"' . ( '' === $class ? '' : ' class="' . esc_attr( $class ) . '"' ) . '>', '</mark>' );
	}

	/** The text of a label element, with its white space collapsed. */
	private static function label_text( DOMElement $element ): string {
		return trim( (string) preg_replace( '/\s+/u', ' ', $element->textContent ) ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API.
	}

	/** Label text as RichText saves it: the provider stores quotes as written with each submission. */
	private static function label_html( string $text ): string {
		return htmlspecialchars( $text, ENT_NOQUOTES | ENT_HTML5, 'UTF-8' );
	}

	/** The text paint of a label's inline style; layout and markers stay out. */
	private static function label_text_style( string $style ): string {
		$kept = array();
		foreach ( explode( ';', $style ) as $declaration ) {
			list( $property, $value ) = array_map( 'trim', explode( ':', $declaration, 2 ) + array( 1 => '' ) );
			if ( in_array( strtolower( $property ), array( 'background-color', 'color', 'font-size', 'font-style', 'font-weight', 'letter-spacing', 'text-decoration', 'text-transform' ), true ) && 1 === preg_match( '/^[\w\s#%.,()+*\/-]+$/D', $value ) && 1 !== preg_match( '/url\s*\(/i', $value ) ) {
				$kept[] = strtolower( $property ) . ':' . $value;
			}
		}
		return implode( ';', $kept );
	}

	/** Insert visible description copy immediately after the provider caption. */
	private static function insert_description( array &$field, array $description ): void {
		foreach ( $field['innerBlocks'] ?? array() as $index => $child ) {
			if ( self::provider_markup( 'label' ) === ( $child['name'] ?? '' ) ) {
				array_splice( $field['innerBlocks'], $index + 1, 0, array( $description ) );
				unset( $field['attrs']['helpText'] );
				return;
			}
		}
	}

	/**
	 * The captured option list of a visible choice trigger.
	 *
	 * The producer links that pair only across the trigger's captured popup, and
	 * the provider select renders its own option list in its place. Without a
	 * native select, the list is the next child that writes only the choices.
	 *
	 * @param array<string,mixed>                  $block Readable block.
	 * @param Static_Site_Importer_Form_Plan_State $state Plan state.
	 * @return array<int,true> Child positions.
	 */
	private static function linked_choice_popup( array $block, Static_Site_Importer_Form_Plan_State $state ): array {
		$positions = array();
		foreach ( $block['innerBlocks'] ?? array() as $position => $child ) {
			if ( is_int( $child['form_control_index'] ?? null ) ) {
				$positions[ $child['form_control_index'] ] = $position;
			}
		}
		$popup = array();
		foreach ( $state->choice_pairs as $trigger => $carrier ) {
			if ( isset( $positions[ $trigger ], $positions[ $carrier ] ) && $positions[ $carrier ] - $positions[ $trigger ] > 1 ) {
				$popup += array_fill( $positions[ $trigger ] + 1, $positions[ $carrier ] - $positions[ $trigger ] - 1, true );
			}
		}
		// A dropdown without a native select owns the option list right after it.
		foreach ( $positions as $trigger => $position ) {
			$control = $state->controls[ $trigger ] ?? array();
			$options = is_array( $control['options'] ?? null ) ? array_column( $control['options'], 'label' ) : array();
			$next    = $block['innerBlocks'][ $position + 1 ] ?? null;
			if ( 'button' === ( $control['tag'] ?? null ) && 'combobox' === ( $control['role'] ?? null ) && array() !== $options && is_array( $next ) && self::written_text( $next ) === self::text_without_spaces( implode( '', $options ) ) ) {
				$popup[ $position + 1 ] = true;
			}
		}
		return $popup;
	}

	/**
	 * The words a readable block and its children write, without white space.
	 *
	 * @param array<string,mixed> $block Readable block.
	 */
	private static function written_text( array $block ): string {
		$content = $block['attrs']['content'] ?? '';
		$text    = self::text_without_spaces( html_entity_decode( wp_strip_all_tags( is_string( $content ) ? $content : '' ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		foreach ( $block['innerBlocks'] ?? array() as $child ) {
			$text .= is_array( $child ) ? self::written_text( $child ) : '';
		}
		return $text;
	}

	private static function text_without_spaces( string $text ): string {
		return (string) preg_replace( '/\s+/u', '', $text );
	}

	/**
	 * Whether a readable subtree that rendered nothing held a listbox trigger
	 * a provider field consumed as part of itself (a phone field's country
	 * selector, suppressed as its provider auxiliary button).
	 *
	 * @param array<string,mixed> $block Readable block.
	 */
	private static function holds_consumed_listbox_trigger( array $block, Static_Site_Importer_Form_Plan_State $state ): bool {
		foreach ( self::control_indices( $block ) as $index ) {
			$control = $state->controls[ $index ] ?? null;
			if ( is_array( $control )
				&& 'provider_auxiliary_button' === ( $state->field_contract[ $index ]['reason_code'] ?? null )
				&& 'listbox' === strtolower( trim( (string) ( $control['aria_haspopup'] ?? $control['aria-haspopup'] ?? '' ) ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether a readable block is a captured listbox panel: its outermost
	 * element carries the capture's listbox panel binding.
	 *
	 * @param array<string,mixed> $block Readable block.
	 */
	private static function is_captured_listbox_panel( array $block ): bool {
		$opening = $block['innerContent'][0] ?? null;
		if ( ! is_string( $opening ) || '' === $opening ) {
			return false;
		}
		$tag = new WP_HTML_Tag_Processor( $opening );
		return $tag->next_tag() && null !== $tag->get_attribute( 'data-blocks-engine-capture-listbox-panel' );
	}

	/**
	 * Whether a readable block is a captured listbox panel that rests hidden.
	 *
	 * @param array<string,mixed> $block Readable block.
	 */
	private static function is_hidden_listbox_panel( array $block ): bool {
		$source = $block['attrs']['metadata']['blocksEngineControlBox'] ?? null;
		if ( is_array( $source ) && isset( $source['data-blocks-engine-capture-listbox-panel'], $source['hidden'] ) ) {
			return true;
		}
		if ( ! self::is_captured_listbox_panel( $block ) ) {
			return false;
		}
		$tag = new WP_HTML_Tag_Processor( (string) $block['innerContent'][0] );
		return $tag->next_tag() && null !== $tag->get_attribute( 'hidden' );
	}

	/**
	 * Whether a readable block is a source label a provider field now renders.
	 *
	 * The producer rides a control's label on the control (`form_field`), and
	 * the provider field renders it as its own label. A label laid out apart
	 * from its control (a grid's label cell beside its input cell) still reaches
	 * the tree as authored copy, so the field consumes the label that names it:
	 * by `for` against the control's id, or by the label id the producer bound
	 * to the control (an `aria-labelledby` label). The label of a control that
	 * lowers to a core block reaches the tree as a core paragraph recording the
	 * control it names (`metadata.blocksEngineLabelFor`, its id as the anchor).
	 * A label no provider field renders stays authored content.
	 *
	 * @param array<string,mixed> $block Readable block.
	 */
	private static function is_provider_field_label( array $block, Static_Site_Importer_Form_Plan_State $state ): bool {
		if ( null !== self::captioned_choice_group( $block, $state ) ) {
			return true;
		}
		list( $for, $id ) = self::label_association( $block );
		if ( '' === $for && '' === $id ) {
			return false;
		}
		foreach ( $state->field_blocks as $index => $field ) {
			$control = $state->form['controls'][ $index ] ?? null;
			// An option group's caption is its legend, and each option label
			// becomes an option, so only a field's own label is consumed here.
			if ( ! is_array( $control ) || isset( $state->suppressed_controls[ $index ] ) || ! ( '' !== self::provider_markup( 'field_' ) && str_starts_with( (string) ( $field['name'] ?? '' ), self::provider_markup( 'field_' ) ) ) || in_array( $field['name'], array( self::provider_markup( 'field_radio' ), self::provider_markup( 'field_checkbox_multiple' ) ), true ) ) {
				continue;
			}
			if ( ( '' !== $for && (string) ( $control['id'] ?? '' ) === $for ) || ( '' !== $id && (string) ( $control['label_id'] ?? '' ) === $id ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The same source association on an authored label or its core paragraph projection.
	 *
	 * @param array<string,mixed> $block Readable block.
	 * @return array{string,string} The control id and label id, respectively.
	 */
	private static function label_association( array $block ): array {
		$name  = (string) ( $block['blockName'] ?? '' );
		$attrs = $block['attrs'] ?? array();
		if ( str_ends_with( $name, '/authored-label' ) ) {
			return array( trim( (string) ( $attrs['htmlFor'] ?? '' ) ), trim( (string) ( $attrs['id'] ?? '' ) ) );
		}
		if ( 'core/paragraph' === $name && is_string( $attrs['metadata'][ RenderMetadataVocabulary::LABEL_FOR ] ?? null ) ) {
			return array( trim( $attrs['metadata'][ RenderMetadataVocabulary::LABEL_FOR ] ), trim( (string) ( $attrs['anchor'] ?? '' ) ) );
		}
		return array( '', '' );
	}

	/**
	 * The field a label names when the label stands above a row the field shares
	 * with other controls (a search box with its button inside).
	 *
	 * The provider renders a field's label inside the field, which would put it
	 * into that row. There the label stays at its source position.
	 *
	 * @param array<string,mixed> $label Readable block.
	 * @param array<string,mixed> $row   The block after it.
	 */
	private static function field_in_row_below( array $label, array $row, Static_Site_Importer_Form_Plan_State $state ): ?int {
		list( $for ) = self::label_association( $label );
		if ( '' === $for || isset( $row['form_control_index'] ) || ! self::is_provider_field_label( $label, $state ) ) {
			return null;
		}
		$shown = array_values( array_filter( self::control_indices( $row ), static fn( int $index ): bool => isset( $state->field_blocks[ $index ] ) && ! isset( $state->suppressed_controls[ $index ] ) ) );
		if ( 2 > count( $shown ) ) {
			return null;
		}
		foreach ( $shown as $index ) {
			if ( (string) ( $state->form['controls'][ $index ]['id'] ?? '' ) === $for ) {
				return $index;
			}
		}
		return null;
	}

	/**
	 * A provider field whose label names it without showing.
	 *
	 * @param array<string,mixed> $field Provider field.
	 * @return array<string,mixed>
	 */
	private static function with_unseen_label( array $field ): array {
		foreach ( $field['innerBlocks'] ?? array() as $key => $inner ) {
			if ( self::provider_markup( 'label' ) === ( $inner['name'] ?? '' ) ) {
				$field['innerBlocks'][ $key ]['attrs']['metadata']['blockVisibility'] = false;
			}
		}
		return $field;
	}

	/**
	 * The checkbox group a caption outside it names, by its first control.
	 *
	 * A group named by reference (`aria-labelledby`) can keep its caption in
	 * another cell. The producer reports the caption's text as the group's name,
	 * and the provider field renders that name as its label.
	 *
	 * @param array<string,mixed> $block Readable block.
	 */
	private static function captioned_choice_group( array $block, Static_Site_Importer_Form_Plan_State $state ): ?int {
		$name = (string) ( $block['blockName'] ?? '' );
		if ( ( 'core/paragraph' !== $name && ! str_ends_with( $name, '/authored-label' ) ) || isset( $block['form_control_index'] ) ) {
			return null;
		}
		// Only an element another one can refer to is a caption by reference.
		if ( '' === trim( (string) ( $block['attrs']['id'] ?? $block['attrs']['anchor'] ?? '' ) ) ) {
			return null;
		}
		$text = preg_replace( '/\s+/', ' ', trim( html_entity_decode( wp_strip_all_tags( $block['innerHTML'] ?? '' ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
		foreach ( '' === $text ? array() : $state->radio_groups['groups'] as $index => $group ) {
			if ( 'checkbox' === ( $group['type'] ?? null ) && ( $group['label'] ?? null ) === $text ) {
				return $index;
			}
		}
		return null;
	}

	/** The required buttons parent is not another source layout box. */
	private static function button_slot_class( array $field ): string {
		preg_match_all( '/(?<![a-zA-Z0-9_-])' . Static_Site_Importer_Form_Fallback_Contract::NODE_PATTERN . '(?![a-zA-Z0-9_-])/', (string) ( $field['attrs']['className'] ?? '' ), $matches );
		return implode( ' ', array_map( static fn( string $token ): string => $token . '-destination-slot', $matches[0] ) );
	}

	/**
	 * A captured choice group as the provider's choice field.
	 *
	 * The field is the group: a fieldset framing the group names it with its
	 * legend, and the choice the source shows selected is the field's default.
	 * Each option keeps a hook for its source choice's presentation, and the
	 * option list one for the source row that laid the choices out
	 * (choice_presentation()).
	 *
	 * @param array<string,mixed> $block Readable block indexed as the choice group.
	 * @return array<string,mixed>
	 */
	private static function choice_field( array $block, Static_Site_Importer_Form_Plan_State $state ): array {
		$choice   = $state->form['choice_groups'][ $block['form_choice_group_index'] ];
		$options  = array_map(
			static fn( array $option ): array => array(
				'label' => $option['label'],
				'value' => $option['source_value'] ?? $option['label'],
			),
			$choice['choices']
		);
		$selected = $choice['observed_transition']['selected'] ?? array();
		$multiple = 'multiple' === ( $choice['group']['selection_mode'] ?? $choice['group']['mode'] ?? '' )
			|| 1 < count( array_filter( is_array( $selected ) ? $selected : array(), static fn( mixed $value ): bool => true === $value ) );
		$label    = is_string( $choice['group']['label'] ?? null ) ? trim( $choice['group']['label'] ) : '';
		if ( '' === $label && 'group' === ( $block['form_field']['kind'] ?? null ) && is_string( $block['form_field']['label'] ?? null ) ) {
			$label = trim( html_entity_decode( wp_strip_all_tags( $block['form_field']['label'] ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		}
		$field                       = self::provider_field(
			'input',
			$multiple ? 'checkbox' : 'radio',
			array(
				'label'   => $label,
				'options' => $options,
			)
		);
		$token                       = Static_Site_Importer_Entity_Materializer_Registry::filter( 'form_choice_token', '', $options );
		$field['attrs']['className'] = trim( 'is-style-button ' . $token );
		$selected_index              = $choice['observed_transition']['selected_index'] ?? null;
		if ( ! $multiple && is_int( $selected_index ) && isset( $options[ $selected_index ] ) ) {
			$field['attrs']['defaultValue'] = $options[ $selected_index ]['label'];
		}
		$controls = self::control_indices( $block );
		if ( count( $controls ) === count( $options ) ) {
			$row = self::choice_row( $state->form, $controls );
			foreach ( $field['innerBlocks'] as &$inner ) {
				if ( self::provider_markup( 'options' ) !== $inner['name'] ) {
					continue;
				}
				if ( null !== $row ) {
					$inner['attrs']['className'] = Static_Site_Importer_Form_Presentation::layout_node_class( $state->scope, $row );
				}
				foreach ( $inner['innerBlocks'] as $position => &$option ) {
					$option['attrs']['className'] = Static_Site_Importer_Form_Presentation::layout_node_class( $state->scope, 'control-' . $controls[ $position ] );
				}
				unset( $option );
			}
			unset( $inner );
			$state->choice_groups[] = array(
				'controls' => $controls,
				'row'      => $row,
				'selected' => is_array( $selected ) ? array_values( $selected ) : array(),
			);
		}
		$state->mapped_types[] = $field['name'];
		foreach ( self::control_indices( $block ) as $control_index ) {
			$state->record_mapped( $control_index, $field['name'] );
		}
		return self::parsed_block( $field );
	}

	/**
	 * The presentation of each substituted choice group, on the provider's options.
	 *
	 * Each source choice paints its own option, and the source row that laid the
	 * choices out lays out the option list. The source shows one selection; a
	 * choice's paint is a state when every choice the source shows unselected
	 * paints alike, and so does every selected one. Every option then takes the
	 * unselected paint, and the checked option the selected paint's difference.
	 *
	 * @param array<string,mixed> $graph Producer presentation graph.
	 * @return array{descriptors:array<int,array<string,mixed>>,controls:array<int,array<string,mixed>>,variants:array<int,array<string,mixed>>,control_containers:array<int,array<string,mixed>>}
	 */
	public static function choice_presentation( Static_Site_Importer_Form_Plan_State $state, array $graph ): array {
		$out  = array(
			'descriptors'        => array(),
			'controls'           => array(),
			'variants'           => array(),
			'control_containers' => array(),
		);
		$rows = array();
		foreach ( $graph['controls'] ?? array() as $row ) {
			if ( is_array( $row ) && is_int( $row['index'] ?? null ) && is_array( $row['control']['styles'] ?? null ) ) {
				$rows[ $row['index'] ] = $row;
			}
		}
		$nodes = array();
		foreach ( $state->form['layout_graph']['nodes'] ?? array() as $node ) {
			if ( is_array( $node ) && is_string( $node['id'] ?? null ) ) {
				$nodes[ $node['id'] ] = $node;
			}
		}
		foreach ( $state->choice_groups as $group ) {
			$list = self::choice_row_presentation( $state, $nodes[ $group['row'] ?? '' ]['layout'] ?? null, $group['row'] ?? '' );
			if ( null !== $list ) {
				$out['control_containers'][]                 = array(
					'index'  => $group['controls'][0],
					'styles' => $list['styles'],
				);
				$out['descriptors'][ $group['controls'][0] ] = array(
					'has_presentation'   => true,
					'control_class'      => '',
					'label_class'        => '',
					'phone_destinations' => array(),
					'destinations'       => array( $list['destination'] ),
				);
			}
			$painted = array_values( array_filter( $group['controls'], static fn( int $index ): bool => isset( $rows[ $index ] ) ) );
			if ( count( $painted ) !== count( $group['controls'] ) ) {
				continue;
			}
			// A source button sizes its box with its border (the browser default the
			// capture does not restate); the provider option is a label, sized by content.
			foreach ( $group['controls'] as $index ) {
				if ( 'button' === ( $state->form['controls'][ $index ]['tag'] ?? null ) ) {
					$rows[ $index ]['control']['styles'] += array( 'box_sizing' => 'border-box' );
				}
			}
			$state_paint = self::selection_paint( $group, $rows );
			foreach ( $group['controls'] as $position => $index ) {
				$hook        = '.' . $state->scope . ' .' . Static_Site_Importer_Form_Presentation::layout_node_class( $state->scope, 'control-' . $index );
				$destination = array(
					'part'       => 'choice_option',
					'role'       => 'control',
					'selector'   => $hook,
					'properties' => array_keys( Static_Site_Importer_Form_Presentation_Overlay::presentation_property_keys() ),
					'resets'     => array(),
					'priority'   => 'important',
					// The editor option is the option block, which carries the same class.
					'editor'     => array( 'selector' => '{scope} .' . Static_Site_Importer_Form_Presentation::layout_node_class( $state->scope, 'control-' . $index ) ),
				);
				$row = $rows[ $index ];
				if ( null !== $state_paint ) {
					$destination['checked']           = $hook . ':has(> input:checked)';
					$destination['editor']['checked'] = true === ( $group['selected'][ $position ] ?? null );
					$row['control']                   = $state_paint['unselected'];
					if ( array() !== $state_paint['patch']['style_patch'] ) {
						$out['variants'][] = array( 'index' => $index ) + $state_paint['patch'];
					}
				}
				$out['controls'][]                              = $row;
				$out['descriptors'][ $index ]                   = $out['descriptors'][ $index ] ?? array(
					'has_presentation'   => true,
					'control_class'      => '',
					'label_class'        => '',
					'phone_destinations' => array(),
					'destinations'       => array(),
				);
				$out['descriptors'][ $index ]['destinations'][] = $destination;
			}
		}
		return $out;
	}

	/**
	 * The source row that laid out a choice group's choices, presented on the
	 * provider's option list: a flex row or a grid. The list is neither of its
	 * own (the provider stacks its options in a flex column), so the row states
	 * the initial values its source box leaves implicit.
	 *
	 * @param mixed                    $layout     The row's captured layout facts.
	 * @param array<string,mixed>|null $source_row The producer's own fact for the row, when it reports one.
	 * @return array{styles:array<string,string>,destination:array<string,mixed>}|null
	 */
	public static function choice_row_presentation( Static_Site_Importer_Form_Plan_State $state, mixed $layout, string $row_id, ?array $source_row = null ): ?array {
		$display = is_array( $layout ) ? ( $layout['display'] ?? null ) : null;
		if ( 'flex' === $display ) {
			$layout    += array(
				'direction'   => 'row',
				'wrap'        => 'nowrap',
				'align_items' => 'stretch',
			);
			$properties = array(
				'display'         => 'display',
				'direction'       => 'flex_direction',
				'wrap'            => 'flex_wrap',
				'gap'             => 'gap',
				'row_gap'         => 'row_gap',
				'column_gap'      => 'column_gap',
				'align_items'     => 'align_items',
				'justify_content' => 'justify_content',
			);
		} elseif ( 'grid' === $display ) {
			$layout    += array( 'align_items' => 'stretch' );
			$properties = array(
				'display'         => 'display',
				'columns'         => 'grid_template_columns',
				'rows'            => 'grid_template_rows',
				'gap'             => 'gap',
				'row_gap'         => 'row_gap',
				'column_gap'      => 'column_gap',
				'align_items'     => 'align_items',
				'justify_content' => 'justify_content',
			);
		} elseif ( null === $source_row ) {
			return null;
		} else {
			$properties = array();
		}
		$styles = array();
		foreach ( $properties as $fact => $property ) {
			if ( is_string( $layout[ $fact ] ?? null ) && '' !== $layout[ $fact ] ) {
				$styles[ $property ] = $layout[ $fact ];
			}
		}
		if ( null !== $source_row ) {
			// Every fact is stated, so a width that changes one starts from the
			// browser's default rather than from the provider's column of options.
			$defaults = array(
				'display'        => 'block',
				'flex_direction' => 'row',
				'flex_wrap'      => 'nowrap',
				'gap'            => '0',
				'align_items'    => 'stretch',
			);
			$styles   = array_merge( $defaults, array_intersect_key( $source_row['styles'], array_flip( self::CHOICE_ROW_PROPERTIES ) ), $styles );
		}
		$hook = Static_Site_Importer_Form_Presentation::layout_node_class( $state->scope, $row_id );
		return array(
			'styles'      => $styles,
			'destination' => array(
				'part'       => 'choice_row',
				'role'       => 'control_container',
				'selector'   => '.' . $state->scope . ' .' . $hook,
				'properties' => null === $source_row ? array_keys( $styles ) : self::CHOICE_ROW_PROPERTIES,
				'resets'     => array(),
				'priority'   => 'important',
				// The editor list is the options block, which carries the same class.
				'editor'     => array( 'selector' => '{scope} .' . $hook ),
			),
		);
	}

	/**
	 * A choice group's unselected paint, and the selected paint's difference
	 * from it, when the source shows both and each state paints alike.
	 *
	 * @param array{controls:array<int,int>,selected:array<int,?bool>} $group Choice group.
	 * @param array<int,array<string,mixed>>                           $rows  Presentation rows by control index.
	 * @return array{unselected:array<string,mixed>,patch:array<string,mixed>}|null
	 */
	private static function selection_paint( array $group, array $rows ): ?array {
		$states = array();
		foreach ( $group['controls'] as $position => $index ) {
			$selected = $group['selected'][ $position ] ?? null;
			if ( ! is_bool( $selected ) ) {
				return null;
			}
			$states[ (int) $selected ][] = $rows[ $index ]['control'];
		}
		if ( ! isset( $states[0], $states[1] ) ) {
			return null;
		}
		foreach ( $states as $paints ) {
			if ( count( array_unique( array_map( static fn( array $paint ): string => (string) wp_json_encode( $paint['styles'] ), $paints ) ) ) > 1 ) {
				return null;
			}
		}
		$unselected = $states[0][0];
		$selected   = $states[1][0];
		$patch      = array();
		foreach ( $selected['styles'] as $property => $value ) {
			if ( ( $unselected['styles'][ $property ] ?? null ) !== $value ) {
				$patch[ $property ] = $value;
			}
		}
		$changed = array_map( static fn( string $property ): string => str_replace( '_', '-', $property ), array_keys( $patch ) );
		return array(
			'unselected' => $unselected,
			'patch'      => array(
				'role'        => 'control',
				'condition'   => array(
					'kind'  => 'state',
					'state' => 'checked',
				),
				'style_patch' => $patch,
				'provenance'  => array_values(
					array_filter(
						array_map(
							static fn( array $entry ): array => array( 'properties' => array_values( array_intersect( $entry['properties'] ?? array(), $changed ) ) ) + $entry,
							$selected['provenance'] ?? array()
						),
						static fn( array $entry ): bool => array() !== $entry['properties']
					)
				),
			),
		);
	}

	/**
	 * The source controls a readable subtree holds, in source order.
	 *
	 * @param array<string,mixed> $block Readable block.
	 * @return array<int,int>
	 */
	private static function control_indices( array $block ): array {
		$indices = isset( $block['form_control_index'] ) && is_int( $block['form_control_index'] ) ? array( $block['form_control_index'] ) : array();
		foreach ( $block['innerBlocks'] ?? array() as $child ) {
			$indices = array_merge( $indices, self::control_indices( $child ) );
		}
		return $indices;
	}

	/**
	 * The layout node that lays out every choice of a group, when they share one.
	 *
	 * @param array<string,mixed> $form     Producer form.
	 * @param array<int,int>      $controls Choice control indices.
	 */
	private static function choice_row( array $form, array $controls ): ?string {
		$ids     = array_flip( array_map( static fn( int $index ): string => 'control-' . $index, $controls ) );
		$parents = array();
		foreach ( $form['layout_graph']['nodes'] ?? array() as $node ) {
			if ( is_array( $node ) && isset( $ids[ $node['id'] ?? '' ] ) ) {
				$parents[] = $node['parent'] ?? null;
			}
		}
		$row = array_unique( $parents );
		return count( $parents ) === count( $controls ) && 1 === count( $row ) && is_string( $row[0] ) ? $row[0] : null;
	}

	/**
	 * A fieldset group's legend as copy, when not consumed as a field caption.
	 *
	 * @param array<string,mixed> $block Readable block.
	 * @return array<string,mixed>|null
	 */
	private static function legend_block( array $block ): ?array {
		$field = $block['form_field'] ?? null;
		$text  = is_array( $field ) && 'group' === ( $field['kind'] ?? null ) && is_string( $field['label'] ?? null ) ? trim( html_entity_decode( wp_strip_all_tags( $field['label'] ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) : '';
		if ( '' === $text ) {
			return null;
		}
		$attrs = is_array( $field['label_attributes'] ?? null ) ? array_intersect_key( $field['label_attributes'], array_flip( array( 'className', 'style' ) ) ) : array();
		// The legend's title element sizes its text, so the copy keeps its classes.
		$frame = self::text_frame_classes( $field['label'] );
		if ( '' !== $frame ) {
			$attrs['className'] = trim( ( $attrs['className'] ?? '' ) . ' ' . $frame );
		}
		return self::parsed_block( array(
			'name'    => 'core/paragraph',
			'attrs'   => $attrs,
			'wrapper' => 'paragraph',
			'content' => $text,
		) );
	}

	/**
	 * The source arrangement of each proven two-item checkbox/label flex row.
	 *
	 * @param array<string,mixed> $form Provider form manifest row.
	 * @return array<int,array<string,string>> CSS declarations by control index.
	 */
	public static function checkbox_layouts( array $form ): array {
		$graph   = $form['layout_graph'] ?? array();
		$targets = array();
		if ( 'generic/computed-layout-graph/v3' !== ( $graph['schema'] ?? null ) || ! empty( $graph['truncated'] ) ) {
			return $targets;
		}
		$nodes = array_column( $graph['nodes'] ?? array(), null, 'id' );
		foreach ( $nodes as $label ) {
			if ( 'label' !== ( $label['kind'] ?? null ) ) {
				continue;
			}
			$control = $nodes[ $label['for_control'] ?? '' ] ?? array();
			$parent  = $label['parent'] ?? '';
			$wrapper = $nodes[ $parent ] ?? array();
			$layout  = $wrapper['layout'] ?? array();
			$index   = (int) substr( $control['id'] ?? '', 8 );
			if ( 'control' !== ( $control['kind'] ?? null ) || 'checkbox' !== ( $form['controls'][ $index ]['type'] ?? null ) || ! empty( $form['controls'][ $index ]['options'] ) || ( $control['parent'] ?? null ) !== $parent || 2 !== ( $wrapper['in_flow_children'] ?? null ) || ! in_array( $layout['display'] ?? '', array( 'flex', 'inline-flex' ), true ) ) {
				continue;
			}
			$children = array_filter( $nodes, static fn( array $node ): bool => ( $node['parent'] ?? null ) === $parent );
			if ( 2 !== count( $children ) || ! is_int( $control['order'] ?? null ) || ! is_int( $label['order'] ?? null ) || $label['order'] === $control['order'] ) {
				continue;
			}
			$in_flow = true;
			foreach ( array( $control, $label ) as $item ) {
				$item_layout = $item['layout'] ?? array();
				if ( 'none' === ( $item_layout['display'] ?? '' ) || in_array( $item_layout['position'] ?? '', array( 'absolute', 'fixed' ), true ) || ! empty( $item_layout['order'] ) ) {
					$in_flow = false;
				}
			}
			$gaps = self::source_gaps( $layout );
			if ( ! $in_flow || null === $gaps || ( null === $gaps['row'] && null === $gaps['column'] ) ) {
				continue;
			}
			$direction = $layout['direction'] ?? 'row';
			if ( $label['order'] < $control['order'] ) {
				$direction = str_ends_with( $direction, '-reverse' ) ? substr( $direction, 0, -8 ) : $direction . '-reverse';
			}
			$declarations = array(
				'display'        => 'flex',
				'flex-direction' => $direction,
				'align-items'    => $layout['align_items'] ?? 'stretch',
			);
			foreach ( array( 'gap', 'row_gap', 'column_gap', 'justify_content' ) as $property ) {
				if ( isset( $layout[ $property ] ) ) {
					$declarations[ str_replace( '_', '-', $property ) ] = $layout[ $property ];
				}
			}
			$targets[ $index ] = $declarations;
		}
		return $targets;
	}

	/**
	 * Row and column gaps from a layout's gap facts, or null when they conflict.
	 *
	 * @param array<string,mixed> $layout Source layout facts.
	 * @return array{row:?string,column:?string}|null
	 */
	private static function source_gaps( array $layout ): ?array {
		$fact  = static fn ( string $key ): ?string => is_string( $layout[ $key ] ?? null ) && '' !== trim( $layout[ $key ] ) ? trim( $layout[ $key ] ) : null;
		$parts = null === $fact( 'gap' ) ? array() : \Automattic\BlocksEngine\PhpTransformer\Css\CssValueSplitter::splitTopLevelWhitespace( (string) $fact( 'gap' ) );
		if ( count( $parts ) > 2 ) {
			return null;
		}
		$shorthand = array(
			'row'    => $parts[0] ?? null,
			'column' => $parts[1] ?? $parts[0] ?? null,
		);
		$gaps      = array(
			'row'    => $fact( 'row_gap' ) ?? $shorthand['row'],
			'column' => $fact( 'column_gap' ) ?? $shorthand['column'],
		);
		if ( array() !== $parts && $gaps !== $shorthand ) {
			return null;
		}
		return $gaps;
	}
}
