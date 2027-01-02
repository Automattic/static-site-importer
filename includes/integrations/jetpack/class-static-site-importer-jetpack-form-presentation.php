<?php
/**
 * Field presentation helpers for readable Jetpack forms.
 *
 * @package StaticSiteImporter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Static_Site_Importer_Form_Presentation_Overlay' ) ) {
	require_once dirname( __DIR__, 2 ) . '/class-static-site-importer-form-presentation-overlay.php';
}
if ( ! class_exists( 'Static_Site_Importer_Form_Presentation_Descriptor' ) ) {
	require_once dirname( __DIR__, 2 ) . '/class-static-site-importer-form-presentation-descriptor.php';
}

/**
 * Resolves source field visibility, scope and presentation destinations.
 */
final class Static_Site_Importer_Jetpack_Form_Presentation {
	/**
	 * Collapse each field's inactive provider error. Jetpack renders it as a
	 * zero-height flex item, which still takes a gap slot in a flex field box.
	 *
	 * @param array<string,mixed> $overlay  Compiled provider overlay.
	 * @param string              $scope    Provider form scope.
	 * @param bool                $is_steps Whether the form pages through provider steps.
	 * @param bool                $fills    Whether the source form fills the height of its box.
	 * @return array<string,mixed>
	 */
	public static function collapse_inactive_field_errors( array $overlay, string $scope, bool $is_steps = false, bool $fills = false ): array {
		if ( ! isset( $overlay['overlay'] ) || ! is_array( $overlay['overlay'] ) || ! is_string( $overlay['css'] ?? null ) || ! preg_match( '/^' . Static_Site_Importer_Form_Fallback_Contract::SCOPE_PATTERN . '$/D', $scope ) ) {
			return $overlay;
		}
		$overlay['overlay'] = Static_Site_Importer_Form_Presentation_Overlay::with_rules( $overlay['overlay'], array_merge( self::provider_base_rules( $scope, $is_steps ), $fills ? self::fill_rules( $scope ) : array() ) );
		if ( $fills ) {
			$overlay['overlay'] = Static_Site_Importer_Form_Presentation_Overlay::with_rules( $overlay['overlay'], self::editor_fill_rules( $scope ), Static_Site_Importer_Form_Presentation_Overlay::SURFACE_EDITOR );
		}
		$overlay['css'] = $overlay['overlay']['css'];
		return $overlay;
	}

	/**
	 * Show the provider's confirmation as part of the form it replaces.
	 *
	 * The confirmation takes the place of the sent form inside the container,
	 * but the form's text styles sit on its labels, and the provider sizes the
	 * confirmation from the root font size. It takes the look of the form's
	 * first field label instead. It is positioned because a source form can
	 * paint its background with a positioned box, which covers any later
	 * content that is not.
	 *
	 * @param array<string,mixed> $overlay Compiled provider overlay.
	 * @param string              $scope   Provider form scope.
	 * @param array<string,mixed> $form    Source form, with its own presentation graph.
	 * @return array<string,mixed>
	 */
	public static function with_confirmation( array $overlay, string $scope, array $form ): array {
		if ( ! isset( $overlay['overlay'] ) || ! is_array( $overlay['overlay'] ) || ! is_string( $overlay['css'] ?? null ) || ! preg_match( '/^' . Static_Site_Importer_Form_Fallback_Contract::SCOPE_PATTERN . '$/D', $scope ) ) {
			return $overlay;
		}
		$sent  = '.' . $scope . Static_Site_Importer_Jetpack_Form_DOM::CONFIRMATION;
		$text  = self::form_text( $form );
		$size  = $text['size'];
		$rules = array( $sent . '{position:relative' . ( '' === $text['color'] ? '' : ';color:' . $text['color'] ) . ( '' === $text['family'] ? '' : ';font-family:' . $text['family'] ) . ( '' === $size ? '' : ';margin-bottom:0;font-size:' . $size ) . '}' );
		$parts = array_merge( '' === $size ? array() : Static_Site_Importer_Jetpack_Form_DOM::CONFIRMATION_PARTS, '' === $text['color'] ? array() : Static_Site_Importer_Jetpack_Form_DOM::CONFIRMATION_TEXT );
		foreach ( $parts as $part ) {
			$rules[] = $sent . $part;
		}
		if ( '' !== $size ) {
			$rules[] = '@media (max-width:600px){' . $sent . '{font-size:max(' . $size . ',16px)}}';
		}
		$overlay['overlay'] = Static_Site_Importer_Form_Presentation_Overlay::with_rules( $overlay['overlay'], $rules );
		$overlay['css']     = $overlay['overlay']['css'];
		return $overlay;
	}

	/**
	 * The colour, font and size of the form's text: its first field label, or
	 * the caption of its first choice group. A choice's own label is left out,
	 * since it can be painted for the box it sits in. Labels are often set
	 * smaller than what the visitor types, so the larger of both sizes counts.
	 *
	 * @param array<string,mixed> $form Source form.
	 * @return array{color:string,family:string,size:string}
	 */
	private static function form_text( array $form ): array {
		$graph = is_array( $form['presentation_graph'] ?? null ) ? $form['presentation_graph'] : array();
		$rows  = array();
		foreach ( is_array( $graph['controls'] ?? null ) ? $graph['controls'] : array() as $row ) {
			$type = Static_Site_Importer_Form_Presentation::control_type( $form['controls'][ $row['index'] ?? -1 ] ?? array() );
			if ( ! in_array( $type, array( 'radio', 'checkbox', 'submit', 'button', 'hidden' ), true ) ) {
				$rows[] = array( $row['label']['styles'] ?? array(), $row['control']['styles'] ?? array() );
			}
		}
		foreach ( is_array( $graph['group_captions'] ?? null ) ? $graph['group_captions'] : array() as $row ) {
			$rows[] = array( $row['styles'] ?? array(), array() );
		}
		foreach ( $rows as list( $label, $control ) ) {
			if ( empty( $label['color'] ) && empty( $label['font_size'] ) ) {
				continue;
			}
			$safe  = static fn( mixed $value ): string => Static_Site_Importer_Form_Presentation_Overlay::safe_presentation_value( $value ) ? (string) $value : '';
			$sizes = array_values( array_unique( array_filter( array( $label['font_size'] ?? '', $control['font_size'] ?? '' ), static fn( mixed $size ): bool => '' !== $safe( $size ) && preg_match( '/^(?:(?!0+(?:\.0+)?[a-z])[0-9.]+(?:px|rem)|(?:calc|clamp|min|max)\((?:(?![0-9.](?:em|%)).)+\))$/D', $size ) ) ) );
			return array(
				'color'  => $safe( $label['color'] ?? '' ),
				'family' => $safe( $label['font_family'] ?? '' ),
				'size'   => count( $sizes ) > 1 ? 'max(' . implode( ',', $sizes ) . ')' : ( $sizes[0] ?? '' ),
			);
		}
		return array(
			'color'  => '',
			'family' => '',
			'size'   => '',
		);
	}

	/**
	 * Hand the provider container's height down to the source form's own box.
	 *
	 * The container takes the source form's place, so its parent stretches it as
	 * it stretched the form. The provider's own elements between the container
	 * and the form's box are plain blocks: as columns they pass the height on.
	 * A sent form keeps the provider's `display:none`, and a hidden one the
	 * container's.
	 *
	 * @return array<int,string>
	 */
	private static function fill_rules( string $scope ): array {
		$container = '.' . $scope . '.jetpack-contact-form-container';
		$form      = $container . ' > form:not(.submission-success)';
		$body      = $form . ' > .wp-block-jetpack-contact-form.' . $scope;
		return array(
			$container . '{display:flex;flex-direction:column}',
			$form . '{display:flex;flex-direction:column;flex:1 1 auto}',
			$body . '{display:flex;flex-direction:column;flex-wrap:nowrap;align-items:stretch;flex:1 1 auto}',
			$body . ' > .wp-block-group{flex:1 1 auto}',
		);
	}

	/**
	 * The same in the editor, where the form's block holds one element around its inner blocks.
	 *
	 * @return array<int,string>
	 */
	private static function editor_fill_rules( string $scope ): array {
		$block = '.editor-styles-wrapper .' . $scope . '.' . $scope;
		$body  = $block . ' > div.jetpack-contact-form';
		return array(
			$block . '{display:flex;flex-direction:column}',
			$body . '{display:flex;flex-direction:column;flex-wrap:nowrap;align-items:stretch;flex:1 1 auto}',
			$body . ' > .wp-block-group{flex:1 1 auto}',
		);
	}

	/**
	 * Inactive field errors take no space, and a placeholder without an
	 * authored colour keeps the browser default over the provider's `inherit`.
	 * Provider-rendered and classless labels inherit source weight and have
	 * no default bottom margin. Authored node weights and margins still win
	 * by specificity. Source labels with their own classes stay with the
	 * source cascade, whose class rules already follow the provider stylesheet.
	 * A step button the provider hides stays hidden over its authored display.
	 * The provider's flex form body holds only the source form's box; as a block
	 * it lets that box's first and last margins collapse out as they do in the
	 * source.
	 */
	private static function provider_base_rules( string $scope, bool $is_steps ): array {
		$rules = array( '.' . $scope . ' .grunion-field-wrap .contact-form__input-error:not(.has-errors){display:none}', '.' . $scope . ' .grunion-field-wrap .grunion-field::placeholder{color:revert-layer}', '.' . $scope . ' label:where([class*="grunion-"],[class*="jetpack-field"],:not([class])){font-weight:inherit;margin-bottom:0}' );
		// The provider puts a caption's and an option's words into spans of its own.
		// A source `span` rule meant for a note beside them must not reach those.
		$rules[] = '.' . $scope . '.' . $scope . ' span:where(.grunion-label-text,.grunion-radio-label,.grunion-field-text){font:inherit;letter-spacing:inherit;text-transform:inherit}';
		// The provider gives the box around a select the size of its own form text.
		$rules[] = '.' . $scope . ' .contact-form__select-wrapper{font-size:inherit}';
		if ( $is_steps ) {
			$rules[] = '.' . $scope . ' .wp-block-jetpack-form-step-navigation .wp-block-button.is-hidden{display:none}';
		} else {
			$rules[] = '.' . $scope . '.' . $scope . ':where(:has(> .wp-block-group:first-child)){display:block}';
		}
		return $rules;
	}

	/**
	 * The leading icon of a consumed phone country trigger, as the front-end
	 * rules' values, or null when the trigger states none.
	 *
	 * A trigger drawing exactly two parts shows an icon and then its arrow. A
	 * lone part may be either, so it names no icon. A part painted in several
	 * colours can be a country's flag, which is a selection rather than the
	 * "no country" icon, so only a single-colour icon is carried.
	 *
	 * @param array<string,mixed> $graph   Source presentation graph.
	 * @param int                 $trigger Source trigger control index.
	 * @return array{width:string,height:string,color:string,image:string,arrow:string,gap:string,arrow_icon:array{width:string,height:string,color:string,image:string}|null}|null
	 */
	public static function phone_country_icon( array $graph, int $trigger ): ?array {
		$parts = array_values( array_filter( is_array( $graph['visual_parts'] ?? null ) ? $graph['visual_parts'] : array(), static fn( $part ): bool => is_array( $part ) && ( $part['index'] ?? null ) === $trigger && 'inline_svg' === ( $part['kind'] ?? null ) && is_string( $part['markup'] ?? null ) ) );
		if ( 2 !== count( $parts ) ) {
			return null;
		}
		$icon = self::part_drawing( $graph, $trigger, $parts[0] );
		if ( null === $icon ) {
			return null;
		}
		$group = self::visual_group_styles( $graph, $parts[0] );
		$gap   = in_array( $group['display'] ?? '', array( 'flex', 'inline-flex', 'grid', 'inline-grid' ), true ) ? (string) ( $group['column_gap'] ?? $group['gap'] ?? '' ) : '';
		$arrow = self::part_drawing( $graph, $trigger, $parts[1] );
		return $icon + array(
			'arrow'      => self::visual_part_length( $parts[1], 'width' ),
			'gap'        => preg_match( '/(?:^|\s)(' . Static_Site_Importer_Jetpack_Form_DOM::ICON_LENGTH . ')$/D', $gap, $length ) ? $length[1] : '0px',
			'arrow_icon' => null === $arrow || '' === $arrow['width'] || '' === $arrow['height'] ? null : $arrow,
		);
	}

	/**
	 * The size, colour and mask image of a part drawn in one colour, or null
	 * for one painted in several.
	 *
	 * @param array<string,mixed> $graph   Source presentation graph.
	 * @param int                 $trigger Source trigger control index.
	 * @param array<string,mixed> $part    Captured inline SVG part.
	 * @return array{width:string,height:string,color:string,image:string}|null
	 */
	private static function part_drawing( array $graph, int $trigger, array $part ): ?array {
		preg_match_all( '/\b(?:fill|stroke|stop-color|flood-color)\s*=\s*["\']\s*([^"\']+)/i', $part['markup'], $paints );
		$paints = array_values( array_diff( array_unique( array_map( static fn( string $paint ): string => strtolower( trim( $paint ) ), $paints[1] ) ), array( 'none', 'transparent' ) ) );
		if ( count( $paints ) > 1 ) {
			return null;
		}
		$color = $paints[0] ?? 'black';
		if ( 'currentcolor' === $color ) {
			$control = array();
			foreach ( is_array( $graph['controls'] ?? null ) ? $graph['controls'] : array() as $row ) {
				if ( is_array( $row ) && ( $row['index'] ?? null ) === $trigger ) {
					$control = $row['control']['styles'] ?? array();
				}
			}
			// A button without an authored colour paints the browser's button text.
			$color = $part['source_css']['styles']['color'] ?? self::visual_group_styles( $graph, $part )['color'] ?? $control['color'] ?? 'buttontext';
			$color = is_string( $color ) && ! in_array( strtolower( $color ), array( 'inherit', 'unset' ), true ) ? $color : 'currentColor';
		}
		$markup = Static_Site_Importer_Provider_Form_Runtime_V1::sanitized_inline_svg( trim( $part['markup'] ) ) ?? '';
		$markup = preg_replace( '/^<svg\b([^>]*?)\sxmlns=(["\'])[^"\']*\2/', '<svg$1', $markup ) ?? '';
		return array(
			'width'  => self::visual_part_length( $part, 'width' ),
			'height' => self::visual_part_length( $part, 'height' ),
			'color'  => $color,
			'image'  => Static_Site_Importer_Form_Presentation_Overlay::glyph_image( '<svg xmlns="http://www.w3.org/2000/svg"' . substr( $markup, 4 ) ),
		);
	}

	/**
	 * The styles of the group that lays a captured part out.
	 *
	 * @param array<string,mixed> $graph Source presentation graph.
	 * @param array<string,mixed> $part  Captured part.
	 * @return array<string,mixed>
	 */
	private static function visual_group_styles( array $graph, array $part ): array {
		$styles = array();
		foreach ( is_array( $graph['visual_groups'] ?? null ) ? $graph['visual_groups'] : array() as $candidate ) {
			if ( is_array( $candidate ) && in_array( $part['id'] ?? '', $candidate['part_ids'] ?? array(), true ) ) {
				$styles = $candidate['source_css']['styles'] ?? array();
			}
		}
		return $styles;
	}

	/** A captured part's authored length, else its intrinsic one, else ''. */
	private static function visual_part_length( array $part, string $side ): string {
		$authored = $part['source_css']['styles'][ $side ] ?? '';
		if ( is_string( $authored ) && preg_match( '/^' . Static_Site_Importer_Jetpack_Form_DOM::ICON_LENGTH . '$/D', $authored ) && substr_count( $authored, '(' ) === substr_count( $authored, ')' ) ) {
			return $authored;
		}
		$intrinsic = $part['intrinsic_size'][ $side ] ?? null;
		return is_numeric( $intrinsic ) && $intrinsic > 0 ? $intrinsic . 'px' : '';
	}

	/**
	 * Draw a phone field's source trigger icon while no country is selected.
	 *
	 * Jetpack prints the selected country's flag before the arrow and its dial
	 * code after it, and leaves the dial code empty without a selection. The
	 * rules apply only while it is empty, so a chosen country's flag shows
	 * alone. They also give the arrow the space the source arrow held, which
	 * is drawn at its own size in place of the provider's, centred on it, in
	 * either state.
	 *
	 * @param array<string,mixed>  $overlay Compiled provider overlay.
	 * @param string               $scope   Provider form scope.
	 * @param string               $hook    The field's generated prefix hook.
	 * @param array<string,mixed>  $icon    Icon from phone_country_icon().
	 * @return array<string,mixed>|null Null when the overlay cannot admit the icon.
	 */
	public static function with_phone_country_icon( array $overlay, string $scope, string $hook, array $icon ): ?array {
		$button  = '.' . $scope . '.' . $scope . ' .' . $hook . ' .jetpack-combobox-trigger';
		$trigger = $button . ':has(> .jetpack-combobox-selected:last-child:empty)';
		$flag    = $trigger . ' > .jetpack-combobox-selected:not(:last-child)';
		$drawing = static fn( array $part ): string => '{content:"";flex:none;width:' . $part['width'] . ';height:' . $part['height'] . ';background-color:' . $part['color'] . ';mask-image:' . $part['image'] . ';mask-position:center;mask-size:contain;mask-repeat:no-repeat}';
		$rules   = array(
			$flag . '{display:flex;align-items:center}',
			$flag . '::before' . $drawing( $icon ),
		);
		if ( '' !== $icon['arrow'] ) {
			$space   = '(' . $icon['arrow'] . ' - 0.6em) / 2';
			$rules[] = $trigger . '{gap:0}';
			$rules[] = $trigger . ' > .jetpack-combobox-trigger-arrow{margin:0 calc(' . $space . ') 0 calc(' . $icon['gap'] . ' + ' . $space . ')}';
		}
		if ( is_array( $icon['arrow_icon'] ?? null ) ) {
			$rules[] = $button . ' > .jetpack-combobox-trigger-arrow > svg{display:none}';
			$rules[] = $button . ' > .jetpack-combobox-trigger-arrow::before' . $drawing( $icon['arrow_icon'] );
		}
		$result = Static_Site_Importer_Form_Presentation_Overlay::with_rules( $overlay['overlay'], $rules );
		if ( null === Static_Site_Importer_Form_Presentation_Overlay::validate_overlay( $result ) ) {
			return null;
		}
		$overlay['overlay'] = $result;
		$overlay['css']     = $result['css'];
		return $overlay;
	}

	public static function provider_layout_target_map( array $form, string $scope, array $presentation_descriptors ): array {
		$selector_scope       = '.' . $scope;
		$targets              = array();
		$presentation_targets = array();
		foreach ( $presentation_descriptors as $index => $descriptor ) {
			if ( ! $descriptor['has_presentation'] ) {
				continue;
			}
			$target          = array(
				'index'        => $index,
				'destinations' => $descriptor['destinations'],
			);
			$offscreen_label = Static_Site_Importer_Form_Presentation_Descriptor::source_label_moved_off_screen( $form, (int) $index );
			foreach ( $target['destinations'] as &$destination ) {
				unset( $destination['class'] );
				// A label the source moves off-screen keeps its accessible name
				// only while it is out of flow. Its offsets alone would shift a
				// visible caption, so the label destination carries the position
				// too.
				if ( $offscreen_label && 'label' === ( $destination['part'] ?? null ) && ! in_array( 'position', $destination['properties'], true ) ) {
					$destination['properties'][] = 'position';
				}
			}
			unset( $destination );
			$presentation_targets[] = $target;
		}
		return array(
			'schema'               => Static_Site_Importer_Form_Presentation_Overlay::MAP_SCHEMA,
			'provider'             => Static_Site_Importer_Form_Seeder::PROVIDER_ID,
			'scope'                => $selector_scope,
			'targets'              => $targets,
			'presentation_targets' => $presentation_targets,
		);
	}
}
