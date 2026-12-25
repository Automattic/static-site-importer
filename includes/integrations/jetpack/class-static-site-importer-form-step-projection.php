<?php
/**
 * Projects a producer-declared form step track onto Jetpack's form steps.
 *
 * @package StaticSiteImporter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Maps `generic/form-steps/v1` onto Jetpack's native multi-step form blocks.
 *
 * The producer proves that a form's panels sit in a clipped track that shows
 * one panel at a time. Jetpack owns that paging natively, so the track becomes
 * its step container and each panel one step. The panel's own group stays
 * inside its step, with the presentation the producer saved.
 */
final class Static_Site_Importer_Form_Step_Projection {
	/** Readable-block key naming the part a source group plays in the step form. */
	public const ROLE_KEY = 'form_step_role';

	/** The form keeps its flat mapping, with every panel visible. */
	private const UNREPRESENTABLE = 'provider_form_steps_unrepresentable';

	/** Source content the native confirmation or navigation cannot hold. */
	private const CONTENT_OMITTED = 'provider_form_step_content_omitted';

	/** Name the track, panels and navigation in the readable tree, once every field has one step. */
	public static function prepare( Static_Site_Importer_Form_Plan_State $state, bool $available ): void {
		if ( ! isset( $state->form['steps'] ) ) {
			return;
		}
		$root = $available && ! Static_Site_Importer_Jetpack_Forms_Runtime::form_steps_available() ? null : self::mark_root( $state );
		if ( null === $root ) {
			$state->step_losses[] = self::loss( self::UNREPRESENTABLE, 'degraded_unit', 'form' );
			return;
		}
		$completion = null;
		$root       = self::map_children(
			$root,
			static function ( array $block ) use ( &$completion ): array {
				if ( 'completion' !== ( $block[ self::ROLE_KEY ] ?? null ) ) {
					return array( $block );
				}
				$completion = $block;
				return array();
			}
		);

		$state->form['readable_blocks'][0] = $root;
		$state->step_form_attributes       = array( 'variationName' => 'multistep' );
		if ( null !== $completion ) {
			$copy                        = self::copy( $completion );
			$state->step_form_attributes = array_merge( $state->step_form_attributes, self::confirmation_attributes( $copy['text'] ) );
			if ( $copy['omitted'] ) {
				$state->step_losses[] = self::loss( self::CONTENT_OMITTED, 'omitted_unit', 'completion' );
			}
		}
	}

	/**
	 * Replace the marked groups with the provider's step blocks.
	 *
	 * @param array<string,mixed>                  $root  Substituted form group.
	 * @param Static_Site_Importer_Form_Plan_State $state Plan state.
	 * @return array<string,mixed>
	 */
	public static function project( array $root, Static_Site_Importer_Form_Plan_State $state ): array {
		if ( array() === $state->step_form_attributes ) {
			return $root;
		}
		// The provider submits from the last step only, through its navigation.
		$submits = array();
		$root    = self::without_submits( $root, $submits );
		$submit  = array_pop( $submits );
		$source  = null;
		$root    = self::map_children(
			$root,
			static function ( array $block ) use ( &$source ): array {
				if ( 'navigation' === ( $block[ self::ROLE_KEY ] ?? null ) ) {
					$source = $block;
				}
				return array( $block );
			}
		);

		$navigation = self::navigation( $source, $submits, $submit, $state );
		return self::map_children(
			$root,
			static function ( array $block ) use ( $source, $navigation ): array {
				if ( 'navigation' === ( $block[ self::ROLE_KEY ] ?? null ) ) {
					return array( $navigation );
				}
				if ( 'track' !== ( $block[ self::ROLE_KEY ] ?? null ) ) {
					return array( $block );
				}
				$steps = array_map( static fn( array $panel ): array => self::block( 'jetpack/form-step', array(), array( $panel ), '<div class="wp-block-jetpack-form-step">', '</div>' ), $block['innerBlocks'] );
				$parts = array(
					self::block( 'jetpack/form-progress-indicator' ),
					self::block( 'jetpack/form-step-container', array(), $steps, '<div class="jetpack-form-steps-wrapper"><div class="wp-block-jetpack-form-step-container jetpack-form-step-container">', '</div></div>' ),
				);
				return null === $source ? array_merge( $parts, array( $navigation ) ) : $parts;
			}
		);
	}

	/**
	 * Receipt operations for the track and the panels the provider represents.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function operations( Static_Site_Importer_Form_Plan_State $state ): array {
		if ( array() === $state->step_form_attributes ) {
			return array();
		}
		$steps = $state->form['steps'];
		$nodes = array_merge( array( $steps['track'] ), array_column( $steps['steps'], 'wrapper' ), array_filter( array( $steps['completion'] ?? null ) ) );
		return array_map(
			static fn( string $node ): array => array(
				'dimension' => 'topology',
				'strategy'  => 'provider_form_steps',
				'node_hash' => hash( 'sha256', $node ),
			),
			$nodes
		);
	}

	/**
	 * The readable form group with its step parts marked, or null when the
	 * fields cannot be divided among the declared steps.
	 *
	 * @return array<string,mixed>|null
	 */
	private static function mark_root( Static_Site_Importer_Form_Plan_State $state ): ?array {
		$steps   = $state->form['steps'];
		$parents = array_column( $state->form['control_topology']['nodes'] ?? array(), 'parent', 'id' );
		$panels  = array_fill_keys( array_column( $steps['steps'], 'wrapper' ), array() );
		$owners  = array();
		foreach ( $state->form['control_topology']['nodes'] ?? array() as $node ) {
			if ( 'control' !== $node['kind'] ) {
				continue;
			}
			$owner = $node['parent'] ?? null;
			while ( is_string( $owner ) && ! isset( $panels[ $owner ] ) ) {
				$owner = $parents[ $owner ] ?? null;
			}
			$owners[ $node['control'] ] = $owner;
			if ( null !== $owner ) {
				$panels[ $owner ][] = $node['control'];
			}
		}
		// A field outside every panel has no step to live in. One radio field
		// cannot stand in two.
		foreach ( $state->field_blocks as $index => $field ) {
			if ( ! isset( $owners[ $index ] ) && ! isset( $state->suppressed_controls[ $index ] ) && ! in_array( $field['name'], array( 'core/button', 'jetpack/field-hidden' ), true ) ) {
				return null;
			}
		}
		$radios = array_column( $state->radio_groups['groups'], 'radio_members' );
		$named  = array();
		foreach ( $state->controls as $index => $control ) {
			if ( 'radio' === ( $control['type'] ?? '' ) && '' !== (string) ( $control['name'] ?? '' ) ) {
				$named[ $control['name'] ][] = $index;
			}
		}
		foreach ( array_merge( $radios, array_values( $named ) ) as $members ) {
			if ( 1 !== count( array_unique( array_map( static fn( int $index ): ?string => $owners[ $index ] ?? null, $members ) ) ) ) {
				return null;
			}
		}
		$root  = $state->form['readable_blocks'][0];
		$found = false;
		foreach ( $root['innerBlocks'] as $position => $child ) {
			$marked = $found ? null : self::mark_track( $child, array_values( $panels ), isset( $steps['completion'] ), $owners, $state );
			if ( null !== $marked ) {
				$root['innerBlocks'][ $position ] = $marked;
				$found                            = true;
			} elseif ( array() !== self::indices( $child, 'form_choice_group_index' ) ) {
				return null;
			}
		}
		return $found ? self::mark_navigation( $root, $state ) : null;
	}

	/**
	 * The track is the group whose children hold exactly the declared panels'
	 * controls, in order.
	 *
	 * @param array<string,mixed>   $block          Readable block.
	 * @param array<int,array<int>> $panels         Control indices per declared step.
	 * @param bool                  $has_completion Whether a completion panel is declared.
	 * @param array<int,?string>    $owners         Declared step per source control.
	 * @return array<string,mixed>|null
	 */
	private static function mark_track( array $block, array $panels, bool $has_completion, array $owners, Static_Site_Importer_Form_Plan_State $state ): ?array {
		$children = $block['innerBlocks'] ?? array();
		$held     = array_map( static fn( array $child ): array => array_values( array_filter( self::indices( $child, 'form_control_index' ), static fn( int $index ): bool => array_key_exists( $index, $owners ) ) ), $children );
		if ( array_slice( $held, 0, count( $panels ) ) === $panels ) {
			$trailing = count( $children ) - count( $panels );
			if ( $trailing > ( $has_completion ? 1 : 0 ) || ( 1 === $trailing && array() !== self::indices( end( $children ), 'form_control_index' ) ) ) {
				return null;
			}
			foreach ( $children as $position => $child ) {
				$is_step = isset( $panels[ $position ] );
				if ( $is_step && ! self::holds_field( $child, $state ) ) {
					return null;
				}
				$block['innerBlocks'][ $position ][ self::ROLE_KEY ] = $is_step ? 'step' : 'completion';
			}
			$block[ self::ROLE_KEY ] = 'track';
			return $block;
		}
		foreach ( $children as $position => $child ) {
			$marked = self::mark_track( $child, $panels, $has_completion, $owners, $state );
			if ( null !== $marked ) {
				$block['innerBlocks'][ $position ] = $marked;
				return $block;
			}
		}
		return null;
	}

	/** Whether a panel holds something the visitor fills in. */
	private static function holds_field( array $panel, Static_Site_Importer_Form_Plan_State $state ): bool {
		if ( array() !== self::indices( $panel, 'form_choice_group_index' ) ) {
			return true;
		}
		foreach ( self::indices( $panel, 'form_control_index' ) as $index ) {
			if ( ! isset( $state->suppressed_controls[ $index ] ) && ! in_array( $state->field_blocks[ $index ]['name'] ?? 'core/button', array( 'core/button', 'jetpack/field-hidden' ), true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Mark the declared navigation, the form-level group after the track that
	 * carries its source classes and holds no field.
	 *
	 * @param array<string,mixed> $root Marked form group.
	 * @return array<string,mixed>
	 */
	private static function mark_navigation( array $root, Static_Site_Importer_Form_Plan_State $state ): array {
		$declared = $state->form['steps']['navigation'] ?? null;
		if ( null === $declared ) {
			return $root;
		}
		$classes    = array_column( $state->form['layout_graph']['nodes'], 'source', 'id' )[ $declared ]['classes'] ?? array();
		$candidates = array();
		$after      = false;
		foreach ( $root['innerBlocks'] as $position => $child ) {
			if ( ! $after ) {
				$after = self::holds_role( $child, 'track' );
				continue;
			}
			$tag = new WP_HTML_Tag_Processor( (string) ( $child['innerContent'][0] ?? '' ) );
			if ( empty( $child['innerBlocks'] ) || ! $tag->next_tag() || array_filter( $classes, static fn( string $name ): bool => true !== $tag->has_class( $name ) ) ) {
				continue;
			}
			foreach ( self::indices( $child, 'form_control_index' ) as $index ) {
				if ( 'core/button' !== ( $state->field_blocks[ $index ]['name'] ?? 'core/button' ) ) {
					continue 2;
				}
			}
			$candidates[] = $position;
		}
		if ( 1 === count( $candidates ) ) {
			$root['innerBlocks'][ $candidates[0] ][ self::ROLE_KEY ] = 'navigation';
		}
		return $root;
	}

	/**
	 * The provider's navigation, with the source's own step buttons where it has them.
	 *
	 * @param array<string,mixed>|null       $source  Substituted source navigation.
	 * @param array<int,array<string,mixed>> $earlier Source submits before the last one: each advanced a step.
	 * @param array<string,mixed>|null       $submit  Last source submit.
	 * @return array<string,mixed>
	 */
	private static function navigation( ?array $source, array $earlier, ?array $submit, Static_Site_Importer_Form_Plan_State $state ): array {
		$back    = null;
		$next    = null;
		$caption = array() === $earlier ? '' : self::text( $earlier[0]['innerHTML'] );
		if ( null !== $source ) {
			$buttons = array();
			$source  = self::map_children(
				$source,
				static function ( array $block ) use ( &$buttons ): array {
					if ( 'core/button' !== $block['blockName'] ) {
						return array( $block );
					}
					$buttons[] = $block;
					return array();
				}
			);
			// Counts and dots are the progress indicator's to state.
			$worded  = static fn( string $text ): bool => 1 === preg_match( '/\p{L}/u', $text );
			$buttons = array_values( array_filter( $buttons, static fn( array $button ): bool => $worded( self::text( $button['innerHTML'] ) ) ) );
			$copy    = array_values( array_filter( self::copy( $source )['text'], static fn( array $line ): bool => $worded( $line['text'] ) ) );
			if ( in_array( count( $buttons ), array( 1, 2 ), true ) ) {
				$next = array_pop( $buttons );
				$back = array_pop( $buttons );
			} elseif ( array() === $buttons && '' === $caption && 1 === count( $copy ) ) {
				$caption = $copy[0]['text'];
				$copy    = array();
			}
			if ( array() !== $buttons || array() !== $copy ) {
				$state->step_losses[] = self::loss( self::CONTENT_OMITTED, 'omitted_unit', 'navigation' );
			}
		}
		$submit ??= Static_Site_Importer_Form_Field_Markup::parsed_block( Static_Site_Importer_Form_Field_Markup::submit_button_block( $state->submit_text ) );
		$buttons = array(
			self::step_button( $back, '← Back', 'form-button-previous is-previous', 'Previous button', 'is-style-outline ' ),
			self::step_button( $next, '' !== $caption ? $caption : 'Next →', 'form-button-next is-next', 'Next button' ),
			$submit,
		);
		$layout  = array(
			'type'           => 'flex',
			'justifyContent' => 'right',
		);
		return self::block( 'jetpack/form-step-navigation', array( 'layout' => $layout ), $buttons, '<div class="wp-block-jetpack-form-step-navigation__wrapper"><div class="wp-block-jetpack-form-step-navigation">', '</div></div>' );
	}

	/**
	 * A source button that moves between steps, or the provider's own.
	 *
	 * @param array<string,mixed>|null $button Substituted source button.
	 * @return array<string,mixed>
	 */
	private static function step_button( ?array $button, string $text, string $classes, string $name, string $default_style = '' ): array {
		if ( null === $button ) {
			$button = Static_Site_Importer_Form_Field_Markup::parsed_block( Static_Site_Importer_Form_Field_Markup::button_block( $text, $default_style . $classes ) );
		} else {
			$tag = new WP_HTML_Tag_Processor( $button['innerContent'][0] );
			$tag->next_tag();
			foreach ( explode( ' ', $classes ) as $class_name ) {
				$tag->add_class( $class_name );
			}
			$button['innerContent'][0]    = $tag->get_updated_html();
			$button['innerHTML']          = implode( '', array_filter( $button['innerContent'], 'is_string' ) );
			$button['attrs']['className'] = trim( ( $button['attrs']['className'] ?? '' ) . ' ' . $classes );
		}
		$button['attrs']['metadata']['name'] = $name;
		return $button;
	}

	/**
	 * The completion panel's copy as the form's confirmation. The panel is the
	 * whole source confirmation, so the provider adds no summary of its own.
	 *
	 * @param array<int,array{text:string,heading:bool}> $copy Panel copy in source order.
	 * @return array<string,string|bool>
	 */
	private static function confirmation_attributes( array $copy ): array {
		if ( array() === $copy ) {
			return array();
		}
		// Without a source heading the first line leads; the provider would
		// otherwise print a heading the source never showed.
		$lead = (int) array_search( true, array_column( $copy, 'heading' ), true );
		$text = array_column( $copy, 'text' );
		$head = $text[ $lead ];
		unset( $text[ $lead ] );
		return array(
			'confirmationType'      => 'text',
			'customThankyouHeading' => $head,
			// The provider prints the message as markup and keeps its line breaks.
			'customThankyouMessage' => htmlspecialchars( implode( "\n\n", $text ), ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8' ),
			'disableSummary'        => true,
		);
	}

	/**
	 * The text a readable subtree shows, and whether it also holds media or
	 * links that plain text cannot carry.
	 *
	 * @param array<string,mixed> $block Readable block.
	 * @return array{text:array<int,array{text:string,heading:bool}>,omitted:bool}
	 */
	private static function copy( array $block ): array {
		$own     = implode( '', array_filter( $block['innerContent'] ?? array(), 'is_string' ) );
		$text    = self::text( $own );
		$lines   = '' === $text ? array() : array(
			array(
				'text'    => $text,
				'heading' => 'core/heading' === ( $block['blockName'] ?? '' ),
			),
		);
		$omitted = 1 === preg_match( '/<(?:a|img|svg|picture|video|audio|iframe|button)\b/i', $own );
		foreach ( $block['innerBlocks'] ?? array() as $child ) {
			$copy    = self::copy( $child );
			$lines   = array_merge( $lines, $copy['text'] );
			$omitted = $omitted || $copy['omitted'];
		}
		return array(
			'text'    => $lines,
			'omitted' => $omitted || ( '' === trim( $own ) && empty( $block['innerBlocks'] ) ),
		);
	}

	/** Visible text of saved markup. */
	private static function text( string $html ): string {
		$text = html_entity_decode( wp_strip_all_tags( (string) preg_replace( '/<br\b[^>]*>/i', ' ', $html ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		return trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
	}

	/**
	 * Take every submit out of the tree, and the slots that held nothing else.
	 *
	 * @param array<string,mixed>            $block   Substituted block.
	 * @param array<int,array<string,mixed>> $submits Submits in source order.
	 * @return array<string,mixed>
	 */
	private static function without_submits( array $block, array &$submits ): array {
		return self::map_children(
			$block,
			static function ( array $child ) use ( &$submits ): array {
				if ( 'core/button' !== $child['blockName'] || 'submit' !== ( $child['attrs']['type'] ?? '' ) ) {
					return array( $child );
				}
				$submits[] = $child;
				return array();
			}
		);
	}

	/**
	 * Replace each descendant with the blocks the callback returns, parents
	 * first. A wrapper that loses all its children goes with them, unless it
	 * has a part to play or shows something itself.
	 *
	 * @param array<string,mixed> $block Parsed block.
	 * @param callable            $map   Takes one block, returns the blocks in its place.
	 * @return array<string,mixed>
	 */
	private static function map_children( array $block, callable $map ): array {
		$children = array();
		$content  = array();
		$position = 0;
		foreach ( $block['innerContent'] ?? array() as $part ) {
			if ( null !== $part ) {
				$content[] = $part;
				continue;
			}
			foreach ( $map( $block['innerBlocks'][ $position++ ] ) as $child ) {
				$held  = ! empty( $child['innerBlocks'] );
				$child = $held ? self::map_children( $child, $map ) : $child;
				if ( $held && array() === $child['innerBlocks'] && ! isset( $child[ self::ROLE_KEY ] ) && 1 !== preg_match( '/[^\s<>]|<(?:img|svg)\b/i', (string) preg_replace( '/<\/?(?!img\b|svg\b)[a-z][^>]*>/i', '', $child['innerHTML'] ) ) ) {
					continue;
				}
				$children[] = $child;
				$content[]  = null;
			}
		}
		$block['innerBlocks']  = $children;
		$block['innerContent'] = $content;
		return $block;
	}

	/** Whether a subtree holds a block with this role. */
	private static function holds_role( array $block, string $role ): bool {
		if ( ( $block[ self::ROLE_KEY ] ?? null ) === $role ) {
			return true;
		}
		foreach ( $block['innerBlocks'] ?? array() as $child ) {
			if ( self::holds_role( $child, $role ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Source indices a readable subtree holds, in source order.
	 *
	 * @param array<string,mixed> $block Readable block.
	 * @return array<int,int>
	 */
	private static function indices( array $block, string $key ): array {
		$indices = isset( $block[ $key ] ) ? array( $block[ $key ] ) : array();
		foreach ( $block['innerBlocks'] ?? array() as $child ) {
			$indices = array_merge( $indices, self::indices( $child, $key ) );
		}
		return $indices;
	}

	/**
	 * A parsed provider block with the markup its save() writes.
	 *
	 * @param array<string,mixed>            $attrs    Block attributes.
	 * @param array<int,array<string,mixed>> $children Parsed inner blocks.
	 * @return array<string,mixed>
	 */
	private static function block( string $name, array $attrs = array(), array $children = array(), string $open = '', string $close = '' ): array {
		return array(
			'blockName'    => $name,
			'attrs'        => $attrs,
			'innerBlocks'  => $children,
			'innerHTML'    => $open . $close,
			'innerContent' => '' === $open ? array() : array_merge( array( $open ), array_fill( 0, count( $children ), null ), array( $close ) ),
		);
	}

	/** @return array<string,string> An accepted loss: the form stays editable and submits. */
	private static function loss( string $reason, string $loss_class, string $unit ): array {
		return array(
			'dimension'     => 'interaction',
			'reason_code'   => $reason,
			'loss_class'    => $loss_class,
			'unit'          => $unit,
			'acceptability' => 'accepted_reported_loss',
		);
	}
}
