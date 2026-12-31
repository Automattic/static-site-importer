<?php
/**
 * Field-block markup emit for Jetpack form materialization.
 *
 * @package StaticSiteImporter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Static_Site_Importer_Form_Fallback_Contract' ) ) {
	require_once dirname( __DIR__, 2 ) . '/class-static-site-importer-form-fallback-contract.php';
}

if ( ! class_exists( 'Static_Site_Importer_Jetpack_Forms_Runtime' ) ) {
	require_once __DIR__ . '/class-static-site-importer-jetpack-forms-runtime.php';
}

if ( ! class_exists( 'Static_Site_Importer_Form_Textarea_Rows' ) ) {
	require_once __DIR__ . '/class-static-site-importer-form-textarea-rows.php';
}

if ( ! class_exists( 'Static_Site_Importer_Provider_Form_Runtime_V1' ) ) {
	require_once __DIR__ . '/class-static-site-importer-provider-form-runtime.php';
}

/**
 * Emits Jetpack field and contact-form block markup.
 */
final class Static_Site_Importer_Form_Field_Markup {
	/** Include hidden authored-input slots the producer omits from its control inventory. */
	public static function with_hidden_controls( array $form ): array {
		$walk = static function ( array $block ) use ( &$walk, &$form ): array {
			if ( ! isset( $block['form_control_index'] ) && str_ends_with( (string) ( $block['blockName'] ?? '' ), '/authored-input' ) && 'hidden' === strtolower( (string) ( $block['attrs']['type'] ?? '' ) ) ) {
				$form['controls'][]          = array_merge(
					$block['attrs'],
					array(
						'tag'  => 'input',
						'type' => 'hidden',
					)
				);
				$block['form_control_index'] = array_key_last( $form['controls'] );
			}
			foreach ( $block['innerBlocks'] ?? array() as $index => $child ) {
				$block['innerBlocks'][ $index ] = $walk( $child );
			}
			return $block;
		};
		foreach ( $form['readable_blocks'] ?? array() as $index => $block ) {
			$form['readable_blocks'][ $index ] = $walk( $block );
		}
		return $form;
	}

	/** Jetpack converts defaultValue to its hidden field's shortcode default. */
	public static function hidden_field_block( array $control ): array {
		$name = trim( (string) $control['name'] );
		return array(
			'name'  => 'jetpack/field-hidden',
			'attrs' => array(
				'label'        => $name,
				'id'           => $name,
				'defaultValue' => (string) $control['value'],
			),
		);
	}

	/** The country Jetpack's phone field editor selects when none is set. */
	private const PROVIDER_DEFAULT_COUNTRY = 'US';

	/** Text formatting elements a button's label parts keep in core/button's rich text. */
	private const LABEL_PART_TAGS = array( 'b', 'code', 'em', 'i', 'mark', 's', 'small', 'span', 'strong', 'sub', 'sup', 'u' );

	/** Inline declarations that keep a label readable but unpainted and out of flow. */
	private const VISUALLY_HIDDEN_STYLE = 'position:absolute;top:0;left:0;width:1px;height:1px;padding:0;margin:0;overflow:hidden;clip:rect(0,0,0,0);white-space:nowrap;border:0';

	/** Identify a provider-owned field companion without consuming ordinary buttons. */
	public static function is_provider_auxiliary_button( array $controls, int $control_index ): bool {
		$button = $controls[ $control_index ] ?? array();
		$next   = $controls[ self::control_after_trigger_copies( $controls, $control_index ) ] ?? array();
		if ( ! is_array( $button ) || 'button' !== strtolower( trim( (string) ( $button['tag'] ?? '' ) ) ) ) {
			return false;
		}
		$popup = strtolower( trim( (string) ( $button['aria-haspopup'] ?? $button['aria_haspopup'] ?? '' ) ) );
		if ( 'listbox' === $popup && is_array( $next ) && in_array( strtolower( trim( (string) ( $next['type'] ?? '' ) ) ), array( 'tel', 'phone' ), true ) ) {
			return true;
		}
		$described = preg_split( '/\s+/', trim( (string) ( $button['aria_describedby'] ?? '' ) ) );
		if ( in_array( $popup, array( 'true', 'menu', 'tree', 'grid', 'dialog' ), true ) && false !== $described && ! empty( $described ) ) {
			foreach ( $controls as $field ) {
				if ( is_array( $field ) && ! empty( $field['readonly'] ) && in_array( (string) ( $field['label_id'] ?? '' ), $described, true ) ) {
					return true;
				}
			}
		}
		if ( ! is_array( $next ) || ! in_array( strtolower( trim( (string) ( $next['type'] ?? '' ) ) ), array( 'tel', 'phone' ), true ) ) {
			return false;
		}
		// A capture without a popup binding exposes this relationship only through the
		// button's accessible name, which says what it chooses and which field it is
		// for. Incompatible popup values and ordinary buttons stay native.
		return ( '' === $popup || in_array( $popup, array( 'true', 'menu', 'listbox', 'tree', 'grid', 'dialog' ), true ) )
			&& self::names_country_choice_for( $button, $next );
	}

	/**
	 * The control that follows a button and its copies.
	 *
	 * A capture of a page that serves each device its own markup holds one copy
	 * of a button per device, side by side and under one name, of which a
	 * visitor sees one.
	 *
	 * @param array<int,mixed> $controls Source controls.
	 */
	private static function control_after_trigger_copies( array $controls, int $control_index ): int {
		$name = Static_Site_Importer_Form_Fallback_Contract::control_text( is_array( $controls[ $control_index ] ?? null ) ? $controls[ $control_index ] : array() );
		do {
			++$control_index;
			$next = $controls[ $control_index ] ?? null;
		} while ( '' !== $name && is_array( $next ) && 'button' === strtolower( trim( (string) ( $next['tag'] ?? '' ) ) ) && Static_Site_Importer_Form_Fallback_Contract::control_text( $next ) === $name );
		return $control_index;
	}

	/**
	 * The source country pickers a phone field consumes: the button before it
	 * and that button's copies, in source order.
	 *
	 * @param array<int,mixed> $controls Source controls.
	 * @return list<int>
	 */
	public static function country_triggers( array $controls, int $field_index ): array {
		$triggers = array();
		$index    = $field_index - 1;
		while ( 0 <= $index && self::control_after_trigger_copies( $controls, $index ) === $field_index && self::is_provider_auxiliary_button( $controls, $index ) ) {
			array_unshift( $triggers, $index );
			--$index;
		}
		return $triggers;
	}

	/**
	 * Country and calling-code words of a country picker's accessible name, in
	 * the languages sites are commonly written in. A capture states the name as
	 * the page wrote it, so a picker in any other language stays a native button.
	 */
	private const COUNTRY_CHOICE_WORDS = '/(?<!\p{L})(?:'
		. 'countr(?:y|ies)|dial(?:l?ing)? code|calling code|pays|indicatif|pa[ií]s(?:es)?|indicativo|paese|prefisso'
		. '|land(?:es|e|s)?(?:code|kode|kod|nummer|vorwahl)?|länder\p{L}*|maa(?:koodi|tunnus|numero)?|kraj\p{L}*|zem[ěi]|ország\p{L}*|[țţt]ar[ăa]|ülke\p{L}*'
		. '|χώρας?|стран[аыу]|країн[аиу]|държава|quốc gia|negara'
		. ')(?!\p{L})|vorwahl|מדינה|دولة|الدولة|देश|ประเทศ|国|國|국가/u';

	/** Whether a button's name says it chooses the country of the phone field that follows it. */
	private static function names_country_choice_for( array $button, array $field ): bool {
		$lower = static fn( string $text ): string => function_exists( 'mb_strtolower' ) ? mb_strtolower( $text, 'UTF-8' ) : strtolower( $text );
		$name  = $lower( Static_Site_Importer_Form_Fallback_Contract::control_text( $button ) );
		$label = rtrim( $lower( is_scalar( $field['label'] ?? null ) ? trim( (string) $field['label'] ) : '' ), " \t\n*:" );
		return ( str_contains( $name, 'phone' ) || ( '' !== $label && str_contains( $name, $label ) ) )
			&& 1 === preg_match( self::COUNTRY_CHOICE_WORDS, $name );
	}

	/**
	 * The provider phone field's country selector, for a source field whose
	 * country picker the provider field consumes (is_provider_auxiliary_button()).
	 *
	 * Jetpack renders no selected country without a `default`, and its editor
	 * fills in its own default country whenever the selector is on. A source
	 * picker that paints a selection (a dial code or flag caption) states no
	 * country code the provider can read, so the field keeps the provider's
	 * default: the saved block then renders the selector the editor shows.
	 * A picker that paints only an icon has selected no country; a default
	 * would add a flag and dial code the source does not show, and preset the
	 * number's country for every visitor, so the field gets none.
	 *
	 * @param array<string,mixed> $attrs   Telephone field attributes.
	 * @param array<string,mixed> $trigger The consumed source picker control.
	 * @return array<string,mixed>
	 */
	public static function with_country_selector( array $attrs, array $trigger = array() ): array {
		$attrs['showCountrySelector'] = true;
		if ( '' === trim( (string) ( $attrs['default'] ?? '' ) ) && self::paints_caption( $trigger ) ) {
			$attrs['default'] = self::PROVIDER_DEFAULT_COUNTRY;
		}
		return $attrs;
	}

	/**
	 * Whether a source button paints a caption. Blocks Engine publishes
	 * `visible_text` when the painted caption differs from the accessible name;
	 * otherwise `text` is the caption only when no authored name (`label`)
	 * replaced it: a named control with neither paints only its icon.
	 *
	 * @param array<string,mixed> $control Source control metadata.
	 */
	private static function paints_caption( array $control ): bool {
		if ( '' !== Static_Site_Importer_Form_Fallback_Contract::control_text( array( 'text' => $control['visible_text'] ?? null ) ) ) {
			return true;
		}
		$name = isset( $control['label'] ) && is_scalar( $control['label'] ) ? trim( (string) $control['label'] ) : '';
		$text = isset( $control['text'] ) && is_scalar( $control['text'] ) ? trim( (string) $control['text'] ) : '';
		return '' !== $text && $text !== $name;
	}

	/**
	 * Aggregate labelled radios into one provider field. Explicit radiogroup
	 * nodes supply descendant membership regardless of option wrappers; older
	 * topology retains the label-wrapped fallback. The
	 * generic topology supplies membership; the group's label is its fieldset
	 * legend, its ARIA group name, or else the nearest preceding label in the
	 * wrapper that wraps no control. No provider semantics are inferred.
	 *
	 * Radios that no such group names are one group by their shared name, as in
	 * the browser, whatever wraps them. The question beside them stays content,
	 * so the field keeps only the name, unseen, as an unlabelled select does.
	 *
	 * A group named by reference or ARIA that holds only checkboxes is one field
	 * (checkbox_group_members()); its membership is the group, not the name,
	 * since each choice may submit under a name of its own.
	 *
	 * @return array{groups:array<int,array<string,mixed>>,suppressed_controls:array<int,bool>,represented_semantic_nodes:array<int,string>,operations:array<int,array<string,mixed>>}
	 */
	public static function labelled_radio_groups( array $form, array $controls ): array {
		/** @var array{groups:array<int,array<string,mixed>>,suppressed_controls:array<int,bool>,represented_semantic_nodes:array<int,string>,operations:array<int,array<string,mixed>>} $result */
		$result = array(
			'groups'                     => array(),
			'suppressed_controls'        => array(),
			'represented_semantic_nodes' => array(),
			'operations'                 => array(),
		);
		$nodes  = $form['control_topology']['nodes'] ?? null;
		if ( ! is_array( $nodes ) ) {
			return $result;
		}

		$children = array();
		foreach ( $nodes as $node ) {
			if ( ! is_array( $node ) || ! is_string( $node['id'] ?? null ) ) {
				return $result;
			}
			$children[ $node['parent'] ?? '$root' ][] = $node;
		}
		foreach ( $children as &$siblings ) {
			usort( $siblings, static fn ( array $left, array $right ): int => $left['order'] <=> $right['order'] );
		}
		unset( $siblings );

		$descendants = static function ( string $id ) use ( &$descendants, $children ): array {
			$members = array();
			foreach ( $children[ $id ] ?? array() as $child ) {
				if ( 'control' === ( $child['kind'] ?? null ) && is_int( $child['control'] ?? null ) ) {
					$members[] = $child['control'];
				}
				$members = array_merge( $members, $descendants( $child['id'] ) );
			}
			return $members;
		};
		$legends     = self::labelled_fieldset_legends( $form, $nodes );

		$all_radio_names = array();
		foreach ( $controls as $control_index => $control ) {
			if ( ! is_array( $control ) || 'input' !== strtolower( trim( (string) ( $control['tag'] ?? '' ) ) ) || 'radio' !== strtolower( trim( (string) ( $control['type'] ?? '' ) ) ) ) {
				continue;
			}
			$name = trim( (string) ( $control['name'] ?? '' ) );
			if ( '' !== $name ) {
				$all_radio_names[ $name ][] = $control_index;
			}
		}

		$groups = array();
		foreach ( $nodes as $node ) {
			$members = self::checkbox_group_members( $node, $children, $descendants( $node['id'] ), $controls );
			if ( array() !== $members ) {
				$groups[] = $node + array(
					'radio_members' => $members,
					'choice_type'   => 'checkbox',
				);
				continue;
			}
			$radiogroup = 'radiogroup' === ( $node['group_role'] ?? null );
			// A captioned fieldset is the same named group: its legend names the
			// radios however each option is wrapped.
			if ( ! $radiogroup && ! isset( $legends[ $node['id'] ] ) ) {
				$groups[] = $node;
				continue;
			}
			$by_name = array();
			foreach ( $descendants( $node['id'] ) as $index ) {
				$control = $controls[ $index ] ?? array();
				if ( 'input' === strtolower( trim( (string) ( $control['tag'] ?? '' ) ) ) && 'radio' === strtolower( trim( (string) ( $control['type'] ?? '' ) ) ) ) {
					$by_name[ trim( (string) ( $control['name'] ?? '' ) ) ][] = $index;
				}
			}
			// One legend names one radio group; a fieldset of several keeps the
			// per-option label shape below.
			if ( ! $radiogroup && 1 !== count( $by_name ) ) {
				$groups[] = $node;
				continue;
			}
			foreach ( $by_name as $members ) {
				$groups[] = $node + array( 'radio_members' => $members );
			}
		}
		// Last, so a group with a label of its own keeps it.
		foreach ( $all_radio_names as $name => $members ) {
			$groups[] = array(
				'id'            => 'radio-name-' . $name,
				'kind'          => 'wrapper',
				'radio_members' => $members,
				'radio_name'    => (string) $name,
			);
		}
		foreach ( $groups as $group ) {
			if ( ! is_array( $group ) || 'wrapper' !== ( $group['kind'] ?? null ) || 'label' === ( $group['tag'] ?? null ) || ! is_string( $group['id'] ?? null ) ) {
				continue;
			}
			$members           = array();
			$semantic_nodes    = array( $group['id'] );
			$unambiguous_shape = true;
			$labels            = $children[ $group['id'] ] ?? array();
			if ( 1 === count( $labels ) && 'wrapper' === ( $labels[0]['kind'] ?? null ) && 'div' === ( $labels[0]['tag'] ?? null ) ) {
				$labels = $children[ $labels[0]['id'] ];
			}
			$explicit_group = isset( $group['radio_members'] );
			foreach ( $explicit_group ? array() : $labels as $label ) {
				$label_children = $children[ $label['id'] ] ?? array();
				if ( 'wrapper' !== ( $label['kind'] ?? null ) || 'label' !== ( $label['tag'] ?? null ) || 1 !== count( $label_children ) || 'control' !== ( $label_children[0]['kind'] ?? null ) || ! is_int( $label_children[0]['control'] ?? null ) ) {
					$unambiguous_shape = false;
					break;
				}
				$members[]        = $label_children[0]['control'];
				$semantic_nodes[] = $label['id'];
			}
			if ( $explicit_group ) {
				$members = $group['radio_members'];
			}
			$named_group = null;
			if ( isset( $group['radio_name'] ) ) {
				$semantic_nodes = array();
				$named_groups   = array_intersect_key( $result['groups'], array_flip( $members ) );
				$named_group    = array_values( $named_groups )[0] ?? null;
				$members        = array_values( array_filter( $members, static fn( int $index ): bool => ! isset( $result['groups'][ $index ] ) && ! isset( $result['suppressed_controls'][ $index ] ) && ! is_array( $controls[ $index ]['hidden'] ?? null ) ) );
				// Radios sharing a name are one choice, so the ones outside its
				// labelled group join that group's field.
				if ( null !== $named_group && array() !== $members ) {
					$members = array_merge( $named_group['radio_members'], $members );
				}
			}
			if ( ! $unambiguous_shape || count( $members ) < 2 || count( $members ) !== count( array_unique( $members ) ) || ( null === $named_group && isset( $result['groups'][ $members[0] ] ) ) || isset( $result['suppressed_controls'][ $members[0] ] ) ) {
				continue;
			}
			$choice_type    = $group['choice_type'] ?? 'radio';
			$first          = $controls[ $members[0] ] ?? null;
			$name           = is_array( $first ) ? trim( (string) ( $first['name'] ?? '' ) ) : '';
			$options        = array();
			$checked_labels = array();
			$required       = false;
			$enabled        = 0;
			foreach ( $members as $control_index ) {
				$control = $controls[ $control_index ] ?? null;
				if ( ! is_array( $control ) || 'input' !== strtolower( trim( (string) ( $control['tag'] ?? '' ) ) ) || strtolower( trim( (string) ( $control['type'] ?? '' ) ) ) !== $choice_type || ( 'radio' === $choice_type && trim( (string) ( $control['name'] ?? '' ) ) !== $name ) ) {
					$unambiguous_shape = false;
					break;
				}
				if ( ! isset( $control['label'] ) || ! is_scalar( $control['label'] ) || '' === trim( (string) $control['label'] ) ) {
					$unambiguous_shape = false;
					break;
				}
				$option = Static_Site_Importer_Form_Fallback_Contract::control_text( array( 'label' => $control['label'] ) );
				if ( ! empty( $control['checked'] ) ) {
					$checked_labels[] = $option;
				}
				$options[] = $option;
				$enabled  += empty( $control['disabled'] ) ? 1 : 0;
				$required  = $required || ! empty( $control['required'] ) || 'true' === strtolower( trim( (string) ( $control['aria-required'] ?? $control['aria_required'] ?? '' ) ) );
			}
			if ( ! $unambiguous_shape || ( 'radio' === $choice_type && '' === $name ) || ( ! $explicit_group && count( $all_radio_names[ $name ] ?? array() ) !== count( $members ) ) ) {
				continue;
			}
			$is_fieldset = isset( $legends[ $group['id'] ] );
			$group_label = $named_group['label'] ?? $group['radio_name'] ?? self::radio_group_label( $form, $group, (string) ( $first['selector'] ?? '' ) );
			if ( empty( $group['group_label'] ) && $is_fieldset ) {
				$group_label = $legends[ $group['id'] ];
			}
			if ( '' === $group_label ) {
				continue;
			}

			$group_control = $first;
			// The first option's label presentation does not name the group.
			unset( $group_control['label_class'], $group_control['label_classes'], $group_control['label_marker'], $group_control['disabled'], $group_control['required'] );
			$group_control['text']    = $group_label;
			$group_control['label']   = $group_label;
			$group_control['options'] = $options;
			if ( isset( $group['radio_name'] ) && null === $named_group ) {
				$group_control['label_visible'] = false;
			}
			// The one choice the source shows selected is the group's default; more
			// than one is not a radio state, so it is not carried as one.
			if ( 1 === count( $checked_labels ) ) {
				$group_control['checked_option'] = $checked_labels[0];
			}
			// No choice can answer a question whose choices are all disabled.
			if ( $required && 0 < $enabled ) {
				$group_control['required'] = true;
			}
			$result['groups'][ $members[0] ] = $group_control + array( 'radio_members' => $members );
			foreach ( array_slice( $members, 1 ) as $control_index ) {
				$result['suppressed_controls'][ $control_index ] = true;
			}
			$result['represented_semantic_nodes'] = array_merge( $result['represented_semantic_nodes'], $semantic_nodes );
			$result['operations'][]               = array(
				'dimension'     => 'semantic',
				'strategy'      => 'provider_' . $choice_type . ( $is_fieldset ? '_fieldset_equivalent' : '_group_equivalent' ),
				'target_hash'   => hash( 'sha256', $group['id'] ),
				'control_count' => count( $members ),
				'required'      => $required,
			);
		}

		return $result;
	}

	/**
	 * The checkboxes of a named group that is one multiple-choice question.
	 *
	 * The group keeps its separate fields when one provider field could not
	 * carry the source's behavior: another control or a named group inside it,
	 * a box that is required by itself (the provider only requires any one
	 * choice), choices that read the same, or several choices checked at first
	 * (the provider holds one default). A legend keeps its separate fields too:
	 * it already renders above them as the group's heading.
	 *
	 * @param array<string,mixed>                              $node     Topology node.
	 * @param array<int|string,array<int,array<string,mixed>>> $children Topology nodes by parent id.
	 * @param array<int,int>                                   $members  Indexes of every control the node holds.
	 * @param array<int,mixed>                                 $controls Source controls.
	 * @return array<int,int> Member indexes, or none when the node is not such a group.
	 */
	private static function checkbox_group_members( array $node, array $children, array $members, array $controls ): array {
		if ( 'wrapper' !== ( $node['kind'] ?? null ) || count( $members ) < 2 || ! self::is_named_group( $node ) || 'labelled_group' === ( $node['fieldset_semantics'] ?? null ) ) {
			return array();
		}
		$pending = $children[ $node['id'] ] ?? array();
		while ( array() !== $pending ) {
			$inner = array_pop( $pending );
			if ( self::is_named_group( $inner ) || 'labelled_group' === ( $inner['fieldset_semantics'] ?? null ) ) {
				return array();
			}
			$pending = array_merge( $pending, $children[ $inner['id'] ] ?? array() );
		}
		$labels  = array();
		$checked = 0;
		foreach ( $members as $index ) {
			$control = $controls[ $index ] ?? null;
			if ( ! is_array( $control ) || 'input' !== strtolower( trim( (string) ( $control['tag'] ?? '' ) ) ) || 'checkbox' !== strtolower( trim( (string) ( $control['type'] ?? '' ) ) )
				|| ! empty( $control['options'] ) || is_array( $control['hidden'] ?? null )
				|| ! empty( $control['required'] ) || 'true' === strtolower( trim( (string) ( $control['aria-required'] ?? $control['aria_required'] ?? '' ) ) ) ) {
				return array();
			}
			$labels[] = Static_Site_Importer_Form_Fallback_Contract::control_text( array( 'label' => $control['label'] ?? null ) );
			$checked += empty( $control['checked'] ) ? 0 : 1;
		}
		return $checked < 2 && count( array_unique( $labels ) ) === count( $labels ) ? $members : array();
	}

	/**
	 * Whether the producer reports a wrapper as a group with a name of its own.
	 *
	 * @param array<string,mixed> $node Topology node.
	 */
	public static function is_named_group( array $node ): bool {
		return in_array( $node['group_role'] ?? null, array( 'group', 'radiogroup' ), true ) && is_string( $node['group_label'] ?? null ) && '' !== trim( $node['group_label'] );
	}

	/**
	 * The label naming a radio group that has no fieldset legend: the wrapper's
	 * ARIA group name, or else the nearest label before the first radio's label
	 * within the same wrapper that wraps no control. Such a label holds no
	 * control, so it reaches the producer as unrepresented context addressed by
	 * its source selector, a sibling of the radios' wrapping labels.
	 *
	 * @param array<string,mixed> $form           Producer form.
	 * @param array<string,mixed> $wrapper        Group wrapper topology node.
	 * @param string              $first_selector Source selector of the group's first radio.
	 */
	private static function radio_group_label( array $form, array $wrapper, string $first_selector ): string {
		$label = is_string( $wrapper['group_label'] ?? null ) ? preg_replace( '/\s+/', ' ', trim( $wrapper['group_label'] ) ) : '';
		if ( is_string( $label ) && '' !== $label && 200 >= strlen( $label ) ) {
			return $label;
		}
		// The first radio sits in its label, which sits in the group wrapper.
		$steps = explode( ' > ', trim( $first_selector ) );
		if ( count( $steps ) < 3 || 1 !== preg_match( '/^label(?::nth-of-type\(([0-9]+)\))?$/D', $steps[ count( $steps ) - 2 ], $first_label ) ) {
			return '';
		}
		$wrapper_selector = implode( ' > ', array_slice( $steps, 0, -2 ) );
		$first_position   = (int) ( $first_label[1] ?? 1 );
		$nearest          = 0;
		$label            = '';
		$context          = $form['form']['unrepresented_context'] ?? ( $form['unrepresented_context'] ?? array() );
		foreach ( is_array( $context ) ? $context : array() as $item ) {
			$selector = is_array( $item ) && is_string( $item['source_selector'] ?? null ) ? trim( $item['source_selector'] ) : '';
			$text     = is_array( $item ) && is_string( $item['text'] ?? null ) ? preg_replace( '/\s+/', ' ', trim( $item['text'] ) ) : '';
			if ( '' === $selector || ! is_string( $text ) || '' === $text || 200 < strlen( $text ) || ! str_starts_with( $selector, $wrapper_selector . ' > ' ) ) {
				continue;
			}
			if ( 1 !== preg_match( '/^label(?::nth-of-type\(([0-9]+)\))?$/D', substr( $selector, strlen( $wrapper_selector ) + 3 ), $match ) ) {
				continue;
			}
			$position = (int) ( $match[1] ?? 1 );
			if ( $position < $first_position && $position > $nearest ) {
				$nearest = $position;
				$label   = $text;
			}
		}
		return $label;
	}

	/**
	 * Read labelled-fieldset legends from producer topology metadata.
	 *
	 * @param array<int,mixed> $nodes
	 * @return array<string,string>
	 */
	private static function labelled_fieldset_legends( array $form, array $nodes ): array {
		unset( $form );
		$legends = array();
		foreach ( $nodes as $node ) {
			if ( ! is_array( $node ) || 'wrapper' !== ( $node['kind'] ?? null ) || 'fieldset' !== ( $node['tag'] ?? null ) || 'labelled_group' !== ( $node['fieldset_semantics'] ?? null ) || ! is_string( $node['id'] ?? null ) || ! is_string( $node['legend'] ?? null ) ) {
				continue;
			}
			$legend = preg_replace( '/\s+/', ' ', trim( $node['legend'] ) );
			if ( ! is_string( $legend ) || '' === $legend || 200 < strlen( $legend ) ) {
				return array();
			}
			$legends[ $node['id'] ] = $legend;
		}
		return $legends;
	}

	/**
	 * The source's visible required marker, in the label attributes Jetpack
	 * reads it from. A required field states it as its `requiredText`; a
	 * marker without validation keeps the same span on the label, since
	 * Jetpack renders its indicator only for required fields.
	 *
	 * @param array<string, mixed> $control  Source control.
	 * @param string               $label    Label text.
	 * @param bool                 $required Whether the field is required.
	 * @return array<string, string>
	 */
	private static function required_marker_attrs( array $control, string $label, bool $required ): array {
		$text = $control['required_text'] ?? null;
		if ( ! is_string( $text ) || '' === trim( $text ) || strlen( $text ) > 32 ) {
			return array();
		}
		if ( $required ) {
			return array( 'requiredText' => wp_strip_all_tags( $text ) );
		}
		return array( 'label' => $label . '<span class="grunion-label-required" aria-hidden="true">' . esc_html( wp_strip_all_tags( $text ) ) . '</span>' );
	}

	/**
	 * Name a control its source gives no label. Browsers read a placeholder as
	 * the control's name; the `name` attribute is only its submission key.
	 *
	 * @param array<string, mixed> $control Source control.
	 */
	private static function unlabelled_control_name( array $control ): string {
		foreach ( array( 'placeholder', 'name' ) as $key ) {
			$name = isset( $control[ $key ] ) && is_scalar( $control[ $key ] ) ? trim( (string) $control[ $key ] ) : '';
			if ( '' !== $name ) {
				return $name;
			}
		}
		return '';
	}

	/**
	 * Build a Jetpack field block definition from a source control.
	 *
	 * @param string               $tag     Source control tag.
	 * @param string               $type    Source control type.
	 * @param array<string, mixed> $control Source control metadata.
	 * @return array<string, mixed>|null
	 */
	public static function field_block_from_control( string $tag, string $type, array $control, string $control_class = '', string $label_class = '', array $control_styles = array(), bool $responsive_border = false ): ?array {
		$map = Static_Site_Importer_Jetpack_Forms_Runtime::field_block_map();
		// The file field is plan- and connection-gated; callers only ask for it
		// after Static_Site_Importer_Jetpack_Forms_Runtime::file_upload_available().
		$map['file'] = 'jetpack/field-file';

		$lookup = 'textarea' === $tag ? 'textarea' : ( 'select' === $tag ? 'select' : $type );
		if ( 'select-multiple' === $type ) {
			$lookup = 'select';
		}

		if ( ! isset( $map[ $lookup ] ) ) {
			return null;
		}

		$attrs = array();
		$label = isset( $control['label'] ) && is_scalar( $control['label'] ) ? trim( (string) $control['label'] ) : '';
		if ( '' === $label && in_array( $lookup, array( 'checkbox', 'radio', 'select' ), true ) ) {
			$label = Static_Site_Importer_Form_Fallback_Contract::control_text( $control );
			// A select has no caption of its own, so this text is a name the source never renders.
			if ( 'select' === $lookup ) {
				$control['label_visible'] = false;
			}
		}
		$description = self::control_description( $control );
		if ( '' !== $description && strlen( $label ) > strlen( $description ) && str_ends_with( $label, $description ) ) {
			$label = trim( substr( $label, 0, -strlen( $description ) ) );
		}
		if ( '' !== $label && isset( $control['required_text'] ) && is_scalar( $control['label'] ?? null ) && 1 === preg_match( '/\s$/u', (string) $control['label'] ) ) {
			$label = rtrim( $label ) . ' ';
		}
		// Jetpack has no disabled state. The runtime reads this class and disables
		// the rendered control, which a browser then neither checks nor sends.
		$disabled_class = empty( $control['disabled'] ) ? '' : ' ' . Static_Site_Importer_Provider_Form_Runtime_V1::DISABLED_CLASS;
		if ( '' === $disabled_class && ( ! empty( $control['required'] ) || 'true' === strtolower( trim( (string) ( $control['aria-required'] ?? $control['aria_required'] ?? '' ) ) ) ) ) {
			$attrs['required'] = true;
		}
		if ( false === ( $control['required_indicator'] ?? null ) && '' === trim( (string) ( $control['required_text'] ?? '' ) ) ) {
			$attrs['requiredIndicator'] = false;
		}
		// No field `id` is set: a source ID can repeat across responsive copies,
		// and a fixed ID would repeat in every rendered copy of a reused form.
		// Jetpack derives a unique ID per rendered form instance instead.
		if ( in_array( $lookup, array( 'tel', 'phone' ), true ) ) {
			$attrs['showCountrySelector'] = 'phone' === $lookup;
		}
		$placeholder = isset( $control['placeholder'] ) && is_scalar( $control['placeholder'] ) ? trim( (string) $control['placeholder'] ) : '';
		if ( 'select' === $lookup && '' === $placeholder ) {
			$placeholder = self::select_placeholder_label( $control );
		}

		if ( in_array( $lookup, array( 'select', 'radio', 'checkbox' ), true ) ) {
			$options = self::option_labels( $control, 'select' === $lookup );
			if ( ! empty( $options ) ) {
				$attrs['options'] = $options;
			}
		}
		// The choice the source shows pre-selected is the field's default. Jetpack
		// carries it on the `defaultValue` block attribute and renders it logged
		// out (the field's `default` shortcode attribute), so a captured default
		// maps onto the provider field instead of silently resetting to empty.
		if ( 'select' === $lookup ) {
			$default = self::select_default_label( $control );
			if ( '' !== $default ) {
				$attrs['defaultValue'] = $default;
			}
		}
		// A typed input's authored value is its default the same way: the source
		// shows it filled in, so an imported field must not render empty.
		$value = self::input_default_value( $lookup, $control );
		if ( '' !== $value ) {
			$attrs['defaultValue'] = $value;
		}
		// Jetpack's date field is a text input with its own picker, not a native
		// date control, so an empty one shows nothing where the source shows the
		// browser's date mask. Its format hint is hidden in imports; name the
		// format Jetpack's picker writes (its default `yy-mm-dd`) as the placeholder.
		if ( 'date' === $lookup && '' === $placeholder ) {
			$placeholder = __( 'YYYY-MM-DD', 'static-site-importer' );
		}
		if ( 'radio' === $lookup ) {
			// An option-less Jetpack radio field renders nothing. Callers must
			// report the declined control rather than serialize an invisible field.
			if ( empty( $attrs['options'] ) ) {
				return null;
			}
			$checked_option = isset( $control['checked_option'] ) && is_scalar( $control['checked_option'] ) ? trim( (string) $control['checked_option'] ) : '';
			if ( '' !== $checked_option && in_array( $checked_option, $attrs['options'], true ) ) {
				$attrs['defaultValue'] = $checked_option;
			}
		}
		if ( 'checkbox' === $lookup && ! empty( $attrs['options'] ) ) {
			// Each choice of a checkbox group is an option; the one checked at first is the default.
			if ( is_string( $control['checked_option'] ?? null ) && in_array( $control['checked_option'], $attrs['options'], true ) ) {
				$attrs['defaultValue'] = $control['checked_option'];
			}
			// A multi-checkbox field's rendered options can carry checked states,
			// but the plain group path has no single-value default attribute to
			// hold them; report the dropped default instead of shipping it silently.
			foreach ( (array) ( $control['options'] ?? array() ) as $option ) {
				if ( is_array( $option ) && ! empty( $option['selected'] ) && empty( $option['placeholder'] ) ) {
					$losses[] = array(
						'dimension'         => 'control',
						'reason_code'       => 'unsupported_control_attribute',
						'attribute'         => 'default_option',
						'control_type_hash' => hash( 'sha256', $type ),
					);
					break;
				}
			}
		}

		$losses = array();
		if ( '' !== $description ) {
			// Every jetpack/field-* block declares this attribute (see
			// projects/packages/forms/src/blocks/shared/settings/index.js), but
			// rendering it is opt-in per field type: only a field whose edit
			// passes `helpTextSupport` shows the control in the editor, and only
			// a render_*_field() that calls get_field_descriptions() emits it on
			// the frontend (class-contact-form-field.php). Grouped fields -
			// checkbox and radio, materialized here as jetpack/field-checkbox(-multiple)
			// and jetpack/field-radio - accept the attribute without ever
			// displaying it, so storing it there would ship a value the visitor
			// never sees. Report that as the same unsupported-attribute loss an
			// unrepresentable numeric step already uses instead of doing that.
			if ( self::provider_renders_help_text( $lookup ) ) {
				$attrs['helpText'] = $description;
			} else {
				$losses[] = array(
					'dimension'         => 'control',
					'reason_code'       => 'unsupported_control_attribute',
					'attribute'         => 'description',
					'control_type_hash' => hash( 'sha256', $type ),
				);
			}
		}

		$inner_blocks = array();
		if ( 'checkbox' === $lookup && empty( $attrs['options'] ) ) {
			if ( ! empty( $control['checked'] ) ) {
				$attrs['defaultValue'] = true;
			}
			// A standalone checkbox's label is its option: the source marker
			// rides there, or Jetpack states its own "(required)" instead.
			$inner_blocks[] = array(
				'name'  => 'jetpack/option',
				'attrs' => array_filter( array_merge(
					array(
						'label'        => $label,
						'isStandalone' => true,
					),
					self::required_marker_attrs( $control, $label, ! empty( $attrs['required'] ) ),
					array( 'className' => trim( $control_class . ' ' . $label_class . $disabled_class ) )
				) ),
			);
		} elseif ( '' !== $label || ! in_array( $lookup, array( 'checkbox', 'radio', 'select' ), true ) ) {
			// An omitted label child makes Jetpack synthesize its type's default
			// visible label. A source control without a label keeps its placeholder
			// or name, in that order, as the text of a hidden label instead.
			$label_attrs = array( 'label' => '' !== $label ? $label : self::unlabelled_control_name( $control ) );
			// Jetpack's editor copies this attribute from the field to its label on
			// mount. A label saved with another value, hidden or not, opens the page
			// with unsaved changes.
			if ( isset( $attrs['requiredIndicator'] ) ) {
				$label_attrs['requiredIndicator'] = $attrs['requiredIndicator'];
			}
			if ( '' !== $label ) {
				$label_attrs = array_merge( $label_attrs, self::required_marker_attrs( $control, $label, ! empty( $attrs['required'] ) ) );

				$source_label_class = isset( $control['label_class'] ) && is_scalar( $control['label_class'] ) ? trim( (string) $control['label_class'] ) : '';
				$label_class        = trim( $source_label_class . ' ' . $label_class );
				if ( '' !== $label_class ) {
					$label_attrs['className'] = $label_class;
				}
			}
			if ( '' === $label || false === ( $control['label_visible'] ?? null ) ) {
				// The source names this control without a rendered label box. Jetpack's
				// own label visibility keeps the name as the control's accessible name
				// without adding a label line the source never had.
				$label_attrs['metadata'] = array( 'blockVisibility' => false );
			}
			$inner_blocks[] = array(
				'name'  => 'jetpack/label',
				'attrs' => $label_attrs,
			);
		}

		if ( in_array( $lookup, array( 'radio', 'checkbox' ), true ) && ! empty( $attrs['options'] ) ) {
			$option_blocks = array();
			foreach ( $attrs['options'] as $option ) {
				$option_blocks[] = array(
					'name'  => 'jetpack/option',
					'attrs' => array( 'label' => $option ),
				);
			}
			$inner_blocks[] = array(
				'name'        => 'jetpack/options',
				'attrs'       => array( 'type' => 'radio' === $lookup ? 'radio' : 'checkbox' ),
				'innerBlocks' => $option_blocks,
				'wrapper'     => 'ul',
			);
		} elseif ( 'file' === $lookup ) {
			// Jetpack takes one file of its own accepted types; a source that asks
			// for several files or narrows the types keeps that as a named loss.
			foreach ( array( 'multiple', 'accept' ) as $attribute ) {
				if ( ! empty( $control[ $attribute ] ) ) {
					$losses[] = array(
						'dimension'         => 'control',
						'reason_code'       => 'unsupported_control_attribute',
						'attribute'         => $attribute,
						'control_type_hash' => hash( 'sha256', $type ),
					);
				}
			}
			$inner_blocks[] = array(
				'name'        => 'jetpack/dropzone',
				'attrs'       => array(),
				'innerBlocks' => array(
					array(
						'name'    => 'core/paragraph',
						'attrs'   => array(),
						'wrapper' => 'paragraph',
						'content' => '' !== $placeholder ? $placeholder : __( 'Drag and drop or click to select a file.', 'static-site-importer' ),
					),
				),
				'wrapper'     => 'dropzone',
			);
		} elseif ( ! in_array( $lookup, array( 'checkbox', 'radio' ), true ) ) {
			$input_attrs = array();
			// A source shorthand already owns the border through the presentation
			// overlay. An inline style default would override its style component
			// (including the implicit none in border:0).
			if ( ! $responsive_border && ! isset( $control_styles['border'] ) ) {
				$input_attrs['style'] = array( 'border' => array( 'style' => 'solid' ) );
				if ( in_array( $control_styles['border_style'] ?? null, array( 'none', 'solid', 'dotted', 'dashed', 'double', 'groove', 'ridge', 'inset', 'outset' ), true ) ) {
					$input_attrs['style']['border']['style'] = $control_styles['border_style'];
				}
			}
			$source_class = isset( $control['class'] ) && is_scalar( $control['class'] ) ? trim( (string) $control['class'] ) : '';
			// The provider owns the input's id, so source rules the compiler
			// anchored to that id reach it through the id's editor-anchor class.
			$source_id   = isset( $control['id'] ) && is_string( $control['id'] ) && 1 === preg_match( '/^[A-Za-z][A-Za-z0-9_-]*$/D', $control['id'] ) ? 'blocks-engine-editor-anchor-' . $control['id'] : '';
			$width_count = $control['intrinsic_width_count'] ?? '';
			$width_class = is_string( $width_count ) && preg_match( '/^[1-9][0-9]{0,8}$/D', $width_count ) ? 'ssi-intrinsic-width-' . $width_count : '';
			$input_class = trim( $source_class . ' ' . $source_id . ' ' . $control_class . ( '' === $width_class ? '' : ' ' . $width_class ) . $disabled_class );
			if ( '' !== $input_class ) {
				$input_attrs['className'] = $input_class;
			}
			if ( '' !== $placeholder ) {
				$input_attrs['placeholder'] = $placeholder;
			}
			if ( 'textarea' === $lookup ) {
				$input_attrs['type'] = 'textarea';
				$rows_marker         = Static_Site_Importer_Form_Textarea_Rows::marker_class( $control );
				if ( '' !== $rows_marker ) {
					$input_attrs['className'] = trim( (string) ( $input_attrs['className'] ?? '' ) . ' ' . $rows_marker );
				}
				$height = isset( $control['height'] ) && is_scalar( $control['height'] ) ? trim( (string) $control['height'] ) : '';
				if ( '' !== $height && preg_match( '/^[0-9]{1,4}(?:\.[0-9]+)?(?:px|em|rem|vh|vw|%)$/D', $height ) ) {
					$input_attrs['style']['dimensions']['minHeight'] = $height;
				}
			} elseif ( 'select' === $lookup ) {
				$input_attrs['type'] = 'dropdown';
			}
			if ( 'number' === $lookup ) {
				foreach ( array( 'min', 'max', 'step' ) as $attribute ) {
					if ( ! isset( $control[ $attribute ] ) || ! is_scalar( $control[ $attribute ] ) || '' === trim( (string) $control[ $attribute ] ) ) {
						continue;
					}
					if ( Static_Site_Importer_Jetpack_Forms_Runtime::input_supports_attribute( $lookup, $attribute ) ) {
						$value                     = trim( (string) $control[ $attribute ] );
						$input_attrs[ $attribute ] = is_numeric( $value ) ? 0 + $value : $value;
						continue;
					}
					$losses[] = array(
						'dimension'         => 'control',
						'reason_code'       => 'unsupported_control_attribute',
						'attribute'         => $attribute,
						'control_type_hash' => hash( 'sha256', $type ),
					);
				}
			}
			$inner_blocks[] = array(
				'name'  => in_array( $lookup, array( 'tel', 'phone' ), true ) ? 'jetpack/phone-input' : 'jetpack/input',
				'attrs' => $input_attrs,
			);
		}
		$block_name                    = 'checkbox' === $lookup && ! empty( $attrs['options'] ) ? 'jetpack/field-checkbox-multiple' : $map[ $lookup ];
		$attrs['shareFieldAttributes'] = false;
		return array(
			'name'        => $block_name,
			'attrs'       => $attrs,
			'innerBlocks' => $inner_blocks,
			'wrapper'     => 'div',
			'losses'      => $losses,
		);
	}

	/**
	 * Read a typed input's authored value as a Jetpack field default.
	 *
	 * Telephone fields are left out (their `default` names the country
	 * selector's country) and so are passwords. A date default must use the
	 * ISO form a native date input holds, which is also Jetpack's default
	 * `yy-mm-dd` date format.
	 *
	 * @param string               $lookup  Field-map key.
	 * @param array<string, mixed> $control Source control metadata.
	 */
	private static function input_default_value( string $lookup, array $control ): string {
		if ( ! in_array( $lookup, array( 'text', 'search', 'email', 'url', 'number', 'date' ), true ) ) {
			return '';
		}
		$value = isset( $control['value'] ) && is_scalar( $control['value'] ) ? trim( (string) $control['value'] ) : '';
		if ( 'number' === $lookup && ! is_numeric( $value ) ) {
			return '';
		}
		if ( 'date' === $lookup && 1 !== preg_match( '/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D', $value ) ) {
			return '';
		}
		return $value;
	}

	/**
	 * Carry the classes of an unambiguous source description to provider help.
	 *
	 * Older producers expose description text but not its element's classes.
	 * Resolve only inside the identified control's nearest source container;
	 * never borrow presentation from an equal string elsewhere in the form.
	 *
	 * @param array<string,mixed> $form    Source form including its HTML.
	 * @param array<string,mixed> $control Source control metadata.
	 * @return string Transport classes for the provider field shell.
	 */
	public static function help_class_markers( array $form, array $control ): string {
		$description = self::control_description( $control );
		if ( '' === $description || ! is_string( $form['html'] ?? null ) || ! class_exists( 'DOMDocument' ) ) {
			return '';
		}
		$document = new DOMDocument();
		$previous = libxml_use_internal_errors( true );
		$document->loadHTML( '<?xml encoding="UTF-8">' . $form['html'], LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );
		$candidates = array();
		foreach ( $document->getElementsByTagName( (string) ( $control['tag'] ?? 'input' ) ) as $element ) {
			$id   = (string) ( $control['id'] ?? '' );
			$name = (string) ( $control['name'] ?? '' );
			if ( ( '' !== $id && $element->getAttribute( 'id' ) === $id ) || ( '' === $id && '' !== $name && $element->getAttribute( 'name' ) === $name ) ) {
				$candidates[] = $element;
			}
		}
		if ( 1 !== count( $candidates ) || ! $candidates[0]->parentNode instanceof DOMElement ) {
			return '';
		}
		$matches = array();
		foreach ( $candidates[0]->parentNode->getElementsByTagName( '*' ) as $element ) {
			if ( $element === $candidates[0] || $element->childElementCount > 0 || in_array( strtolower( $element->tagName ), array( 'input', 'select', 'textarea', 'button' ), true ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API.
				continue;
			}
			$text = trim( (string) preg_replace( '/\s+/u', ' ', $element->textContent ) ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API.
			if ( $text === $description ) {
				$matches[] = $element;
			}
		}
		if ( 1 !== count( $matches ) ) {
			return '';
		}
		$markers = array();
		$classes = preg_split( '/\s+/', trim( $matches[0]->getAttribute( 'class' ) ) );
		foreach ( false === $classes ? array() : $classes as $class_name ) {
			if ( preg_match( '/^[A-Za-z_][A-Za-z0-9_-]{0,79}$/D', $class_name ) ) {
				$markers[] = 'ssi-source-help--' . $class_name;
			}
		}
		return implode( ' ', $markers );
	}

	/**
	 * Read a control's own source-authored description, distinct from its label.
	 *
	 * @param array<string, mixed> $control Source control metadata.
	 * @return string
	 */
	private static function control_description( array $control ): string {
		if ( ! isset( $control['description'] ) || ! is_scalar( $control['description'] ) ) {
			return '';
		}
		$description = trim( function_exists( 'wp_strip_all_tags' ) ? wp_strip_all_tags( (string) $control['description'] ) : strip_tags( (string) $control['description'] ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- Fallback only for runtime-free smoke tests.
		return substr( $description, 0, 240 );
	}

	/**
	 * Return whether the mapped Jetpack field block ever displays its shared
	 * `helpText` attribute.
	 *
	 * Every `jetpack/field-*` block declares the attribute so it survives a
	 * type change, but only a field whose editor `edit` component passes
	 * `helpTextSupport` shows the control (jetpack-field-controls.jsx), and
	 * only a `render_*_field()` that calls `get_field_descriptions()` emits it
	 * on the frontend (class-contact-form-field.php). Grouped fields -
	 * checkbox and radio - are the deliberate exception: they carry the
	 * attribute so switching a field's type and back does not discard the
	 * author's text, but neither their editor nor their frontend renderer
	 * ever shows it.
	 *
	 * @param string $lookup Resolved field-block lookup key.
	 * @return bool
	 */
	private static function provider_renders_help_text( string $lookup ): bool {
		return ! in_array( $lookup, array( 'checkbox', 'radio', 'file' ), true );
	}

	/**
	 * Build the Jetpack submit button block.
	 *
	 * @param string $text Submit button label.
	 * @param string $class_name Wrapper class list.
	 * @param array<string, mixed> $presentation Source submit presentation: text
	 *   label element classes and marker, captured leading and trailing inline icon parts,
	 *   provider block attrs, and the source tag with its fallback source tag marker.
	 * @return array<string, mixed>
	 */
	public static function submit_button_block( string $text, string $class_name = '', array $presentation = array() ): array {
		$source_classes = isset( $presentation['classes'] ) && is_array( $presentation['classes'] ) ? array_filter( $presentation['classes'], 'is_string' ) : array();
		$source_tag     = isset( $presentation['source_tag'] ) && is_string( $presentation['source_tag'] ) ? $presentation['source_tag'] : '';
		// The tag marker names the rendered control, not Core's wrapper, so it
		// travels with the source classes the runtime moves onto the button.
		if ( isset( $presentation['source_tag_marker'] ) && is_string( $presentation['source_tag_marker'] ) && '' !== $presentation['source_tag_marker'] && '' !== $source_tag && 'button' !== $source_tag ) {
			$source_classes[] = $presentation['source_tag_marker'];
		}
		$carriers = array_filter( $presentation['control_carrier_classes'] ?? array(), 'is_string' );
		// Like link buttons, projected controls use subject identities instead of
		// repeating the author classes on both the wrapper and the inner button.
		$source_markers = empty( $carriers )
			? implode( ' ', array_map( static fn ( string $source_class ): string => 'ssi-source-submit--' . $source_class, $source_classes ) )
			: implode( ' ', $carriers );
		$block_style    = isset( $presentation['block_attrs']['style'] ) && is_array( $presentation['block_attrs']['style'] ) ? $presentation['block_attrs']['style'] : array();
		$class_name     = trim( 'form-button-submit is-submit ' . $source_markers . ' ' . ( empty( $block_style ) ? '' : 'ssi-provider-submit-presentation' ) . ' ' . $class_name );
		$attrs          = array(
			'tagName'   => 'button',
			'type'      => 'submit',
			'lock'      => array(
				'remove' => true,
			),
			'className' => $class_name,
			'metadata'  => array( 'name' => 'Submit button' ),
		);
		// A text colour the source states plainly is the button's own setting,
		// which core saves on the link and the editor's colour control edits.
		if ( isset( $presentation['text_color'] ) && is_string( $presentation['text_color'] ) && 1 === preg_match( '/^#[0-9a-f]{6}$/D', $presentation['text_color'] ) ) {
			$attrs['style'] = array( 'color' => array( 'text' => $presentation['text_color'] ) );
		}
		// The source governs this button through its own classes and stylesheet,
		// so the block does not claim those styles as attributes. Claiming them
		// made the saved markup disagree with core's save() output, which is
		// what marked every imported form dirty in the editor.
		$block = array(
			'name'                    => 'core/button',
			'attrs'                   => $attrs,
			// An icon-only source button paints no caption; its accessible name
			// (applied at render time) names it instead of a default caption.
			'content'                 => '' !== trim( $text ) || self::has_accessible_name( $presentation['accessible_name'] ?? null ) ? trim( $text ) : 'Submit',
			'wrapper'                 => 'submit',
			'control_carrier_classes' => $carriers,
		);
		// The source can own the label's typography through its own inline element,
		// which sizes the rendered line box. Declare that element so the serializer
		// reproduces it; the text itself stays plain and escaped.
		if ( isset( $presentation['label_classes'] ) && is_array( $presentation['label_classes'] ) ) {
			$block['label'] = array(
				'classes' => $presentation['label_classes'],
				'marker'  => isset( $presentation['label_marker'] ) && is_scalar( $presentation['label_marker'] ) ? (string) $presentation['label_marker'] : '',
			);
		} elseif ( isset( $presentation['label_parts'] ) && is_array( $presentation['label_parts'] ) ) {
			$block['label'] = array( 'parts' => $presentation['label_parts'] );
		} elseif ( isset( $presentation['label_image'] ) && is_string( $presentation['label_image'] ) ) {
			$block['label'] = array( 'image' => $presentation['label_image'] );
		}
		// The source button can own inline icons on either side of the label
		// inside its control box; the authored gap between them already
		// travels with the button's projected classes. Only parts that pass the
		// portable inline-SVG admission are kept, so the serializer reproduces
		// exactly the bounded markup the producer captured.
		foreach ( array( 'icon', 'icon_after' ) as $key ) {
			$icon_parts = isset( $presentation[ $key ] ) && is_array( $presentation[ $key ] ) ? $presentation[ $key ] : array();
			$icon_parts = Static_Site_Importer_Provider_Form_Runtime_V1::valid_icon_parts( $icon_parts );
			if ( ! empty( $icon_parts ) ) {
				$block[ $key ] = array( 'parts' => $icon_parts );
			}
		}

		return self::with_accessible_name( $block, is_string( $presentation['accessible_name'] ?? null ) ? $presentation['accessible_name'] : '' );
	}

	/**
	 * Build a non-submitting source button without changing the form's submission action.
	 *
	 * @param array<string,array<int,string>> $icons Captured inline SVGs keyed `icon` (before the label) and `icon_after`.
	 */
	public static function button_block( string $text, string $class_name = '', array $icons = array(), ?array $label = null, string $accessible_name = '' ): array {
		$block = array(
			'name'    => 'core/button',
			'attrs'   => array(
				'tagName'   => 'button',
				'type'      => 'button',
				'lock'      => array( 'remove' => true ),
				'className' => $class_name,
				'metadata'  => array( 'name' => 'Button' ),
			),
			'content' => '' !== trim( $text ) || self::has_accessible_name( $accessible_name ) ? trim( $text ) : 'Button',
			'wrapper' => 'button',
		);
		if ( null !== $label ) {
			$block['label'] = $label;
		}
		foreach ( array( 'icon', 'icon_after' ) as $key ) {
			$icon_parts = Static_Site_Importer_Provider_Form_Runtime_V1::valid_icon_parts( is_array( $icons[ $key ] ?? null ) ? $icons[ $key ] : array() );
			if ( ! empty( $icon_parts ) ) {
				$block[ $key ] = array( 'parts' => $icon_parts );
			}
		}
		return self::with_accessible_name( $block, $accessible_name );
	}

	/**
	 * Resolve the contact-form block attributes from source form metadata.
	 *
	 * @param array<string, mixed> $form Validated form row.
	 * @return array<string, mixed>
	 */
	public static function contact_form_attributes( array $form, string $scope = '', array $topology_classes = array() ): array {
		$attrs    = array();
		$metadata = isset( $form['form'] ) && is_array( $form['form'] ) ? $form['form'] : array();
		$action   = isset( $metadata['action'] ) && is_scalar( $metadata['action'] ) ? trim( (string) $metadata['action'] ) : '';
		$class    = isset( $metadata['class'] ) && is_scalar( $metadata['class'] ) ? trim( (string) $metadata['class'] ) : '';

		$attrs['className'] = implode( ' ', array_filter( array( $class, implode( ' ', array_filter( $topology_classes, 'is_string' ) ), $scope ), static fn ( string $value ): bool => '' !== trim( $value ) ) );

		if ( '' !== $action && 0 === stripos( $action, 'mailto:' ) ) {
			$recipient = trim( substr( $action, 7 ) );
			$recipient = explode( '?', $recipient, 2 )[0];
			if ( '' !== $recipient && self::is_email( $recipient ) ) {
				$attrs['to'] = $recipient;
			}
		}

		return $attrs;
	}

	/**
	 * The caption a source button paints. Blocks Engine reports `visible_text`
	 * when an author names the button apart from its content (an `aria-label`
	 * on an arrow glyph); `text` is then the accessible name, not the caption.
	 * A present but empty `visible_text` is an icon-only button that paints no
	 * text: its caption is empty, not its name. Metadata without the field
	 * falls back to the control text.
	 *
	 * @param array<string, mixed> $control Source control metadata.
	 * @return string
	 */
	public static function control_caption( array $control ): string {
		if ( array_key_exists( 'visible_text', $control ) && is_string( $control['visible_text'] ) ) {
			return Static_Site_Importer_Form_Fallback_Contract::control_text( array( 'text' => $control['visible_text'] ) );
		}
		return Static_Site_Importer_Form_Fallback_Contract::control_text( $control );
	}

	/**
	 * The accessible name a source button declares apart from its caption, or
	 * '' when the caption is its name.
	 *
	 * @param array<string, mixed> $control Source control metadata.
	 * @return string
	 */
	public static function control_accessible_name( array $control ): string {
		$name = Static_Site_Importer_Form_Fallback_Contract::control_text( array( 'text' => $control['accessible_name'] ?? null ) );
		return '' !== $name && self::control_caption( $control ) !== $name ? $name : '';
	}

	/** Whether a button declares an accessible name that can stand in for an empty caption. */
	private static function has_accessible_name( mixed $accessible_name ): bool {
		return is_string( $accessible_name ) && '' !== trim( $accessible_name );
	}

	/**
	 * Record a button's accessible name on its block. Core's button saves no
	 * `aria-label`, so the provider runtime applies it at render time
	 * ({@see Static_Site_Importer_Provider_Form_Runtime_V1::project_button_accessible_name()}).
	 *
	 * @param array<string, mixed> $block Button block description.
	 * @return array<string, mixed>
	 */
	private static function with_accessible_name( array $block, string $accessible_name ): array {
		if ( '' !== trim( $accessible_name ) ) {
			$block['attrs']['metadata'][ Static_Site_Importer_Provider_Form_Runtime_V1::ACCESSIBLE_NAME_METADATA ] = trim( $accessible_name );
			// Core's button saves an empty element for rich text with no
			// characters (RichText.Content treats a zero-length value as empty),
			// so an icon-only caption would save `<button></button>` in the
			// editor and fail validation against the stored icon. The name is
			// carried as read-but-unpainted text, which keeps the rich text
			// non-empty and still names the control without CSS.
			if ( '' === trim( (string) ( $block['content'] ?? '' ) ) ) {
				$block['hidden_label'] = trim( $accessible_name );
			}
		}
		return $block;
	}

	/**
	 * A read-but-unpainted label. The clip is inline so it holds without theme
	 * CSS, and the label is pinned to its containing block's origin so it
	 * cannot widen a scroller it would otherwise escape.
	 */
	private static function visually_hidden_label_markup( string $label ): string {
		return '<span class="screen-reader-text" style="' . self::VISUALLY_HIDDEN_STYLE . '">' . self::rich_text_markup( $label ) . '</span>';
	}

	/**
	 * The caption elements a source button owns: one label span, or the sibling
	 * inline text elements the compiler reports as label parts. Author rules
	 * address these elements, by tag name too (`.choice strong`), so the
	 * serializer reproduces them inside the button.
	 *
	 * @param array<string, mixed> $control Source control metadata.
	 * @return array<string, mixed>|null
	 */
	public static function control_label( array $control ): ?array {
		$classes = static fn( string $value ): array => array_values( array_filter( (array) preg_split( '/\s+/', trim( $value ) ) ) );
		if ( isset( $control['label_classes'] ) && is_scalar( $control['label_classes'] ) ) {
			return array(
				'classes' => $classes( (string) $control['label_classes'] ),
				'marker'  => is_scalar( $control['label_marker'] ?? null ) ? trim( (string) $control['label_marker'] ) : '',
			);
		}
		$parts = array();
		foreach ( is_array( $control['label_parts'] ?? null ) ? array_slice( $control['label_parts'], 0, 8 ) : array() as $part ) {
			if ( ! is_array( $part ) || ! is_scalar( $part['text'] ?? null ) || ! is_scalar( $part['classes'] ?? '' ) ) {
				return null;
			}
			$parts[] = array(
				'classes' => $classes( (string) ( $part['classes'] ?? '' ) ),
				'marker'  => is_scalar( $part['marker'] ?? null ) ? trim( (string) $part['marker'] ) : '',
				'text'    => substr( trim( (string) $part['text'] ), 0, 200 ),
				'tag'     => is_string( $part['tag'] ?? null ) ? $part['tag'] : 'span',
			);
		}
		if ( count( $parts ) > 1 ) {
			return array( 'parts' => $parts );
		}
		$image = self::caption_image_markup( $control['image'] ?? null );
		return '' !== $image ? array( 'image' => $image ) : null;
	}

	/**
	 * The picture a source button shows as its caption, as the inline image
	 * core/button's own rich text saves. Only the source and the alternative
	 * text (the button's name) are kept; a script or unknown URL is refused.
	 *
	 * @param mixed $markup The producer's `<img>` markup for the control.
	 */
	private static function caption_image_markup( mixed $markup ): string {
		if ( ! is_string( $markup ) || strlen( $markup ) > 12288 || 1 !== preg_match( '/^<img src="([^"<>]+)" alt="([^"<>]+)">$/D', $markup, $image ) ) {
			return '';
		}
		$src = html_entity_decode( $image[1], ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		if ( 1 === preg_match( '/[\x00-\x20]/', $src ) || ( 1 === preg_match( '/^[a-z][a-z0-9+.-]*:/i', $src ) && 1 !== preg_match( '~^(?:https?://|data:image/(?:png|jpe?g|gif|webp|avif);base64,)~i', $src ) ) ) {
			return '';
		}
		return $markup;
	}

	/**
	 * Extract option labels from a select/radio/checkbox control.
	 *
	 * @param array<string, mixed> $control            Source control metadata.
	 * @param bool                 $omit_placeholders  Whether source placeholder options stay off the list.
	 * @return array<int, string>
	 */
	private static function option_labels( array $control, bool $omit_placeholders = false ): array {
		$options = isset( $control['options'] ) && is_array( $control['options'] ) ? $control['options'] : array();
		$labels  = array();

		foreach ( array_values( $options ) as $position => $option ) {
			if ( is_array( $option ) ) {
				if ( $omit_placeholders && self::is_select_prompt( $option, $position ) ) {
					continue;
				}
				$label = isset( $option['label'] ) && is_scalar( $option['label'] ) ? trim( (string) $option['label'] ) : '';
				if ( '' === $label && isset( $option['value'] ) && is_scalar( $option['value'] ) ) {
					$label = trim( (string) $option['value'] );
				}
			} else {
				$label = is_scalar( $option ) ? trim( (string) $option ) : '';
			}

			if ( '' !== $label ) {
				$labels[] = $label;
			}
		}

		return $labels;
	}

	/**
	 * Whether Jetpack's select renders the source's choices from its own attributes.
	 *
	 * Jetpack submits an option's label as its value and selects the option that
	 * equals the default. A list whose values are its labels therefore needs no
	 * separate copy of them. Jetpack passes the list through a comma-separated
	 * shortcode attribute, so a label that transport may change does not count.
	 *
	 * @param mixed                $options Source option metadata.
	 * @param array<string, mixed> $attrs   Provider field attributes.
	 * @return bool
	 */
	public static function provider_renders_choices( mixed $options, array $attrs ): bool {
		if ( ! is_array( $options ) ) {
			return false;
		}
		$labels   = array();
		$selected = array();
		foreach ( array_values( $options ) as $position => $option ) {
			if ( ! is_array( $option ) || ! is_string( $option['label'] ?? null ) || ! is_string( $option['value'] ?? null ) ) {
				return false;
			}
			$label  = $option['label'];
			$chosen = ! empty( $option['selected'] );
			if ( ! empty( $option['placeholder'] ) || ( ! $chosen && self::is_select_prompt( $option, $position ) ) ) {
				continue;
			}
			if ( $option['value'] !== $label || trim( $label ) !== $label || in_array( $label, array( '', '0' ), true ) || 1 === preg_match( '/[,<>\[\]\\\\]|&#?[a-z0-9]+;/i', $label ) ) {
				return false;
			}
			$labels[] = $label;
			if ( $chosen ) {
				$selected[] = $label;
			}
		}
		if ( array() === $labels || array_unique( $labels ) !== $labels || ( $attrs['options'] ?? null ) !== $labels || 1 < count( $selected ) ) {
			return false;
		}
		// The default is compared with the escaped option, so quotes and ampersands may miss.
		return ( $attrs['defaultValue'] ?? null ) === ( $selected[0] ?? null ) && ( array() === $selected || false === strpbrk( $selected[0], '&\'"' ) );
	}

	/**
	 * Return whether a source select option is the field's unselected prompt
	 * rather than a visitor-selectable answer.
	 *
	 * The producer names a prompt with its explicit placeholder flag — an
	 * empty-value option carrying disabled or selected. Source selects can
	 * also open with `<option value="">prompt</option>` and neither marker;
	 * HTML makes that first option the visitor's initial answer and its empty
	 * value submits no choice, so it carries the same prompt semantic.
	 *
	 * @param array<string, mixed> $option   Source option metadata.
	 * @param int                  $position Zero-based source option position.
	 * @return bool
	 */
	private static function is_select_prompt( array $option, int $position ): bool {
		if ( ! empty( $option['placeholder'] ) ) {
			return true;
		}
		if ( 0 !== $position ) {
			return false;
		}
		// The producer always emits the value key: an explicit empty value is the
		// prompt, while a missing value keeps HTML's own value-is-the-label text.
		$value = isset( $option['value'] ) && is_scalar( $option['value'] ) ? trim( (string) $option['value'] ) : null;
		$label = isset( $option['label'] ) && is_scalar( $option['label'] ) ? trim( (string) $option['label'] ) : '';
		return '' === $value && '' !== $label;
	}

	/**
	 * Read a select's source-authored placeholder option, mapped onto Jetpack's
	 * input placeholder / togglelabel rather than kept as a real option.
	 *
	 * Jetpack prepends a synthetic "Select an option" unless togglelabel or a
	 * default is set. The source's prompt option is that text: the flagged
	 * empty-value disabled option, or a leading option whose empty value the
	 * producer left unflagged. A prompt with no text is a no-break space: it
	 * shows nothing, keeps the empty value, and stops Jetpack's own prompt.
	 *
	 * @param array<string, mixed> $control Source control metadata.
	 * @return string
	 */
	private static function select_placeholder_label( array $control ): string {
		$options = isset( $control['options'] ) && is_array( $control['options'] ) ? $control['options'] : array();
		$blank   = false;
		foreach ( array_values( $options ) as $position => $option ) {
			if ( ! is_array( $option ) || ! self::is_select_prompt( $option, $position ) ) {
				continue;
			}
			$blank = $blank || 0 === $position;
			$label = isset( $option['label'] ) && is_scalar( $option['label'] ) ? trim( (string) $option['label'] ) : '';
			if ( '' === $label && isset( $option['value'] ) && is_scalar( $option['value'] ) ) {
				$label = trim( (string) $option['value'] );
			}
			if ( '' !== $label ) {
				return substr( $label, 0, 200 );
			}
		}

		return $blank ? "\u{00a0}" : '';
	}

	/**
	 * Read the one option the source select shows pre-selected, as Jetpack's
	 * `defaultValue` label.
	 *
	 * A flagged prompt option is never a default: it is the field's unselected
	 * state. More than one selected option is not representable on a single
	 * select; the caller reports that through the runtime choice token instead
	 * of shipping a partial default.
	 *
	 * @param array<string, mixed> $control Source control metadata.
	 * @return string
	 */
	private static function select_default_label( array $control ): string {
		$options = isset( $control['options'] ) && is_array( $control['options'] ) ? $control['options'] : array();
		$default = '';
		foreach ( array_values( $options ) as $option ) {
			if ( ! is_array( $option ) || empty( $option['selected'] ) || ! empty( $option['placeholder'] ) ) {
				continue;
			}
			$label = isset( $option['label'] ) && is_scalar( $option['label'] ) ? trim( (string) $option['label'] ) : '';
			if ( '' === $label && isset( $option['value'] ) && is_scalar( $option['value'] ) ) {
				$label = trim( (string) $option['value'] );
			}
			if ( '' === $label || '' !== $default ) {
				return '';
			}
			$default = substr( $label, 0, 200 );
		}
		return $default;
	}

	/**
	 * Serialize a generated block through WordPress's canonical block serializer.
	 *
	 * @param array<string,mixed> $block Generated block: name, attrs, innerBlocks, wrapper, content, label, icon.
	 */
	public static function serialize_block( array $block ): string {
		return serialize_block( self::parsed_block( $block ) );
	}

	/**
	 * Build a parsed block, keeping Jetpack's required saved markup in innerContent.
	 *
	 * Generated blocks travel as one array so a child is recursed without being
	 * taken apart and reassembled, and so saved-markup inputs stay named at every
	 * level instead of arriving positionally.
	 *
	 * @param array<string,mixed> $block Generated block.
	 */
	public static function parsed_block( array $block ): array {
		// Native readable blocks already carry exact saved markup and child slots.
		if ( array_key_exists( 'blockName', $block ) ) {
			return $block;
		}
		$name         = isset( $block['name'] ) ? (string) $block['name'] : '';
		$attrs        = isset( $block['attrs'] ) && is_array( $block['attrs'] ) ? $block['attrs'] : array();
		$inner_blocks = isset( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ? $block['innerBlocks'] : array();
		$wrapper      = isset( $block['wrapper'] ) && is_string( $block['wrapper'] ) ? $block['wrapper'] : '';
		$content      = isset( $block['content'] ) && is_string( $block['content'] ) ? $block['content'] : '';
		$label        = isset( $block['label'] ) && is_array( $block['label'] ) ? $block['label'] : null;
		// Core groups have canonical saved markup. Keep this serializer contract owned
		// here so topology callers cannot accidentally emit comment-only groups.
		if ( 'core/group' === $name && '' === $wrapper ) {
			$wrapper = 'group';
		}
		$children = array();
		foreach ( $inner_blocks as $child ) {
			if ( is_array( $child ) && ( ! empty( $child['name'] ) || ! empty( $child['blockName'] ) ) ) {
				$children[] = self::parsed_block( $child );
			}
		}

		$prefix = '';
		$suffix = '';
		if ( 'jetpack/contact-form' === $name ) {
			$classes = 'wp-block-jetpack-contact-form';
			if ( isset( $attrs['className'] ) && is_scalar( $attrs['className'] ) && '' !== trim( (string) $attrs['className'] ) ) {
				$classes .= ' ' . trim( (string) $attrs['className'] );
			}
			$prefix = "\n<div class=\"" . self::escape_attribute( $classes ) . '">';
			$suffix = "</div>\n";
		} elseif ( 'core/buttons' === $name ) {
			$classes = 'wp-block-buttons';
			if ( isset( $attrs['className'] ) && is_scalar( $attrs['className'] ) && '' !== trim( (string) $attrs['className'] ) ) {
				$classes .= ' ' . trim( (string) $attrs['className'] );
			}
			$prefix = "\n<div class=\"" . self::escape_attribute( $classes ) . '">';
			$suffix = "</div>\n";
		} elseif ( in_array( $wrapper, array( 'submit', 'button' ), true ) ) {
			$classes    = trim( 'wp-block-button ' . (string) ( $attrs['className'] ?? '' ) );
			$type       = 'submit' === $wrapper ? 'submit' : 'button';
			$icon       = self::icon_markup( $block['icon'] ?? null );
			$icon_after = self::icon_markup( $block['icon_after'] ?? null );
			// Core's button save() puts its colour support on the link.
			$text_color = isset( $attrs['style']['color']['text'] ) && is_string( $attrs['style']['color']['text'] ) ? $attrs['style']['color']['text'] : '';
			$link_paint = '' !== $text_color ? ' has-text-color wp-element-button" style="color:' . self::escape_attribute( $text_color ) : ' wp-element-button';
			$prefix     = "\n<div class=\"" . self::escape_attribute( $classes ) . '"><button type="' . $type . '" class="wp-block-button__link' . $link_paint . '">' . $icon . ( '' === $content && is_string( $block['hidden_label'] ?? null ) && '' !== $block['hidden_label'] ? self::visually_hidden_label_markup( $block['hidden_label'] ) : self::rich_text_markup( $content, $label ) ) . $icon_after . "</button></div>\n";
		} elseif ( 'heading' === $wrapper ) {
			$level   = min( 6, max( 1, (int) ( $attrs['level'] ?? 2 ) ) );
			$classes = self::saved_element_classes( $attrs, array( 'wp-block-heading', is_scalar( $attrs['className'] ?? null ) ? trim( (string) $attrs['className'] ) : '' ) );
			$prefix  = "\n<h" . $level . ' class="' . self::escape_attribute( $classes ) . '"' . self::inline_style_attribute( $attrs['style'] ?? null ) . '>' . self::rich_text_markup( $content ) . '</h' . $level . ">\n";
		} elseif ( 'paragraph' === $wrapper ) {
			$classes = self::saved_element_classes( $attrs, is_scalar( $attrs['className'] ?? null ) && '' !== trim( (string) $attrs['className'] ) ? array( 'wp-block-paragraph', trim( (string) $attrs['className'] ) ) : array() );
			$prefix  = "\n<p" . ( '' !== $classes ? ' class="' . self::escape_attribute( $classes ) . '"' : '' ) . self::inline_style_attribute( $attrs['style'] ?? null ) . '>' . self::rich_text_markup( $content ) . "</p>\n";
		} elseif ( 'group' === $wrapper ) {
			$classes = 'wp-block-group' . ( ! empty( $attrs['className'] ) ? ' ' . $attrs['className'] : '' );
			if ( 'flex' === ( $attrs['layout']['type'] ?? '' ) ) {
				$classes .= ' is-layout-flex';
			}
			$id    = ! empty( $attrs['anchor'] ) ? ' id="' . self::escape_attribute( (string) $attrs['anchor'] ) . '"' : '';
			$tag   = ! empty( $attrs['tagName'] ) ? (string) $attrs['tagName'] : 'div';
			$style = '';
			foreach ( array( 'top', 'bottom' ) as $side ) {
				if ( isset( $attrs['style']['spacing']['margin'][ $side ] ) ) {
					$style .= 'margin-' . $side . ':' . $attrs['style']['spacing']['margin'][ $side ] . ';';
				}
			}
			$prefix = "\n<" . $tag . $id . ' class="' . self::escape_attribute( $classes ) . '"' . ( '' !== $style ? ' style="' . self::escape_attribute( rtrim( $style, ';' ) ) . '"' : '' ) . '>';
			$suffix = '</' . $tag . ">\n";
		} elseif ( 'dropzone' === $wrapper ) {
			$prefix = "\n<div class=\"wp-block-jetpack-dropzone\">";
			$suffix = "</div>\n";
		} elseif ( in_array( $wrapper, array( 'div', 'ul' ), true ) ) {
			// The options list saves through useBlockProps.save(): always include the generated class.
			$custom  = 'jetpack/options' === $name && is_string( $attrs['className'] ?? null ) ? trim( $attrs['className'] ) : '';
			$classes = 'jetpack/options' === $name ? 'wp-block-jetpack-options' . ( '' !== $custom ? ' ' . $custom : '' ) : '';
			$prefix  = "\n<" . $wrapper . ( '' !== $classes ? ' class="' . self::escape_attribute( $classes ) . '"' : '' ) . '>';
			$suffix  = '</' . $wrapper . ">\n";
		}

		$inner_content = array();
		if ( '' !== $prefix || '' !== $suffix || ! empty( $children ) ) {
			$inner_content[] = $prefix;
			foreach ( $children as $index => $_child ) {
				$inner_content[] = null;
				if ( $index < count( $children ) - 1 ) {
					$inner_content[] = "\n";
				}
			}
			$inner_content[] = $suffix;
		}

		return array(
			'blockName'    => $name,
			'attrs'        => $attrs,
			'innerBlocks'  => $children,
			'innerHTML'    => implode( '', array_filter( $inner_content, 'is_string' ) ),
			'innerContent' => $inner_content,
		);
	}

	/**
	 * Build the saved markup for a source submit's inline icon.
	 *
	 * The icon is authored control content, captured by the producer as
	 * bounded validated SVG parts. Each part is re-admitted here so only the
	 * portable subset ever reaches the saved markup; an invalid or oversized
	 * part is dropped, never repaired.
	 *
	 * @param array<string,mixed>|null $icon Captured icon parts.
	 * @return string
	 */
	private static function icon_markup( ?array $icon ): string {
		if ( null === $icon || ! isset( $icon['parts'] ) || ! is_array( $icon['parts'] ) ) {
			return '';
		}
		$parts = Static_Site_Importer_Provider_Form_Runtime_V1::valid_icon_parts( $icon['parts'] );
		return implode( '', $parts );
	}

	/**
	 * Build the saved rich-text markup for a generated block.
	 *
	 * Block text is authored content and is always escaped here, which keeps a
	 * single owner for that decision. A source can also carry its text inside its
	 * own inline element, which authored rules address as a descendant, so that
	 * element is reproduced from validated class tokens rather than by trusting a
	 * caller-supplied markup string.
	 *
	 * @param string                   $text  Plain block text.
	 * @param array<string,mixed>|null $label Source label element, when the text owns one.
	 * @return string
	 */
	private static function rich_text_markup( string $text, ?array $label = null ): string {
		if ( isset( $label['parts'] ) && is_array( $label['parts'] ) ) {
			$markup = '';
			foreach ( $label['parts'] as $part ) {
				$markup .= is_array( $part ) && is_scalar( $part['text'] ?? null ) ? self::rich_text_markup( (string) $part['text'], $part ) : '';
			}
			return '' !== $markup ? $markup : self::rich_text_markup( $text );
		}
		if ( isset( $label['image'] ) && is_string( $label['image'] ) ) {
			return $label['image'];
		}
		$markup = htmlspecialchars( $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
		if ( null === $label ) {
			return $markup;
		}
		$classes = array_values(
			array_filter(
				isset( $label['classes'] ) && is_array( $label['classes'] ) ? $label['classes'] : array(),
				static fn ( $class_name ): bool => is_string( $class_name ) && 1 === preg_match( '/^[A-Za-z_][A-Za-z0-9_-]{0,79}$/D', $class_name )
			)
		);
		// Author rules that addressed this element are projected onto its compiler
		// marker, so the marker is reproduced with it.
		$marker     = isset( $label['marker'] ) && is_string( $label['marker'] ) && 1 === preg_match( '/^blocks-engine-richtext-[a-f0-9]{6,32}-[0-9]{1,4}$/D', $label['marker'] ) ? $label['marker'] : '';
		$attributes = ( array() === $classes ? '' : ' class="' . implode( ' ', $classes ) . '"' )
			. ( '' === $marker ? '' : ' data-blocks-engine-richtext-marker="' . $marker . '"' );

		// A label part can be another inline text element than a span; only the
		// formatting elements core/button's rich text keeps are reproduced.
		$tag = isset( $label['tag'] ) && in_array( $label['tag'], self::LABEL_PART_TAGS, true ) ? $label['tag'] : 'span';

		return '<' . $tag . $attributes . '>' . $markup . '</' . $tag . '>';
	}

	/**
	 * Escape a block wrapper attribute without requiring WordPress to be loaded.
	 *
	 * @param string $value Raw attribute value.
	 * @return string
	 */
	private static function escape_attribute( string $value ): string {
		return htmlspecialchars( $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
	}

	/**
	 * The class list a block's saved element carries.
	 *
	 * A captured text color is authored as `style.color.text`, and the
	 * registered block's own save answers it with the `has-text-color`
	 * support class beside the inline declaration; the class list is built
	 * in the same order that save emits it.
	 *
	 * @param array<string,mixed>     $attrs          Block attributes.
	 * @param array<int,string>       $base_classes   Classes the saved element always carries.
	 * @return string
	 */
	private static function saved_element_classes( array $attrs, array $base_classes ): string {
		if ( self::style_has_text_color( $attrs['style'] ?? null ) ) {
			$base_classes[] = 'has-text-color';
		}
		return trim( implode( ' ', array_filter( $base_classes, static fn ( string $class_name ): bool => '' !== trim( $class_name ) ) ) );
	}

	/** @param mixed $style */
	private static function style_has_text_color( mixed $style ): bool {
		return is_array( $style ) && is_array( $style['color'] ?? null ) && isset( $style['color']['text'] ) && is_scalar( $style['color']['text'] ) && '' !== trim( (string) $style['color']['text'] );
	}

	/**
	 * The saved `style` attribute for a block style object.
	 *
	 * The declarations and their order are exactly the ones WordPress's own
	 * save renders for `style.color.text` and `style.typography.*`, so the
	 * stored markup stays what the editor would regenerate and the block
	 * remains valid. Without admitted declarations there is no attribute,
	 * keeping the earlier, attribute-free saved markup unchanged.
	 *
	 * @param mixed $style Block style object.
	 */
	private static function inline_style_attribute( mixed $style ): string {
		if ( ! is_array( $style ) ) {
			return '';
		}
		$declarations = array();
		if ( self::style_has_text_color( $style ) ) {
			$declarations['color'] = trim( (string) $style['color']['text'] );
		}
		$typography = is_array( $style['typography'] ?? null ) ? $style['typography'] : array();
		foreach (
			array(
				'fontFamily'    => 'font-family',
				'fontSize'      => 'font-size',
				'fontStyle'     => 'font-style',
				'fontWeight'    => 'font-weight',
				'letterSpacing' => 'letter-spacing',
				'lineHeight'    => 'line-height',
				'textTransform' => 'text-transform',
			) as $attribute => $property
		) {
			$value = isset( $typography[ $attribute ] ) && is_scalar( $typography[ $attribute ] ) ? trim( (string) $typography[ $attribute ] ) : '';
			if ( '' !== $value ) {
				$declarations[ $property ] = $value;
			}
		}
		if ( array() === $declarations ) {
			return '';
		}
		$rendered = array_map(
			static fn ( string $property, string $value ): string => $property . ':' . self::escape_attribute( $value ),
			array_keys( $declarations ),
			$declarations
		);
		return ' style="' . implode( ';', $rendered ) . '"';
	}

	/**
	 * Validate a candidate recipient email without requiring WordPress helpers.
	 *
	 * @param string $email Candidate email.
	 * @return bool
	 */
	private static function is_email( string $email ): bool {
		if ( function_exists( 'is_email' ) ) {
			return (bool) is_email( $email );
		}

		return false !== filter_var( $email, FILTER_VALIDATE_EMAIL );
	}
}
