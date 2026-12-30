<?php
/**
 * Portable form presentation facts.
 *
 * @package StaticSiteImporter
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'Static_Site_Importer_Form_Fallback_Contract' ) ) {
	require_once __DIR__ . '/class-static-site-importer-form-fallback-contract.php';
}

if ( ! class_exists( 'Static_Site_Importer_Capture_Evidence' ) ) {
	require_once __DIR__ . '/class-static-site-importer-capture-evidence.php';
}

final class Static_Site_Importer_Form_Presentation {
	/**
	 * The four physical inset sides.
	 *
	 * @internal
	 */
	public const INSET_SIDES = array( 'top', 'right', 'bottom', 'left' );

	/**
	 * Per-side margin facts.
	 *
	 * @internal
	 */
	public const MARGIN_SIDE_FACTS = array( 'margin_top', 'margin_bottom', 'margin_left', 'margin_right', 'margin_block_start', 'margin_block_end', 'margin_inline_start', 'margin_inline_end' );

	/**
	 * The margin shorthand and every margin longhand fact.
	 *
	 * @internal
	 */
	public const MARGIN_FACTS = array( 'margin', 'margin_top', 'margin_right', 'margin_bottom', 'margin_left', 'margin_block_start', 'margin_block_end', 'margin_inline_start', 'margin_inline_end' );

	/**
	 * Canonicalize the CSS identity condition before provider planning.
	 *
	 * A producer may retain a stylesheet's implicit `media="all"` wrapper as a
	 * graph variant. It has no responsive behavior, so an unconflicted patch can
	 * safely become a base fact. Conflicting values remain variants and continue
	 * through the existing fail-closed receipt path.
	 */
	/**
	 * Box facts whose every provenance rule selects the element by classes it
	 * carries in its rightmost compound, so a restored element with those
	 * classes receives the same declaration from the enqueued source stylesheet.
	 *
	 * @param array<string,mixed>            $layout
	 * @param array<int,mixed>               $provenance
	 * @param array<int,string>              $class_tokens
	 * @param array<string,string>|null      $properties   Fact => CSS property; box facts by default.
	 * @param bool                          $subject_only Require a standalone class compound, not an ancestor-dependent selector.
	 * @return array<int,string> Layout fact keys.
	 * @internal
	 */
	public static function class_carried_box_facts( array $layout, array $provenance, array $class_tokens, ?array $properties = null, bool $subject_only = false ): array {
		$box     = $properties ?? Static_Site_Importer_Form_Presentation_Overlay::box_property_map();
		$carried = array();
		foreach ( array_intersect_key( $layout, $box ) as $fact => $value ) {
			$owners = 0;
			foreach ( $provenance as $row ) {
				if ( ! is_array( $row ) || ! in_array( $box[ $fact ], is_array( $row['properties'] ?? null ) ? $row['properties'] : array(), true ) ) {
					continue;
				}
				// A device-document gate scopes the rule to its document, not to
				// an ancestor of the subject.
				$parts     = preg_split( '/\s*[\s>+~]\s*/', Static_Site_Importer_Capture_Evidence::without_device_document_gate( (string) ( $row['selector'] ?? '' ) ) );
				$rightmost = false === $parts ? '' : (string) end( $parts );
				if ( ( $subject_only && ( false === $parts || count( $parts ) !== 1 || ! str_starts_with( $rightmost, '.' ) ) ) || null !== ( $row['condition'] ?? null ) || ! preg_match( '/^(?:[a-z][a-z0-9-]*)?((?:\.[A-Za-z_][A-Za-z0-9_-]*)+)$/D', $rightmost, $compound ) || array_diff( explode( '.', ltrim( $compound[1], '.' ) ), $class_tokens ) ) {
					$owners = -1;
					break;
				}
				++$owners;
			}
			if ( $owners > 0 ) {
				$carried[] = $fact;
			}
		}
		return $carried;
	}

	/** A box value equal to the CSS initial value of that property. */
	public static function is_initial_box_value( string $fact, string $value ): bool {
		$tokens = preg_split( '/\s+/', trim( $value ) );
		if ( false === $tokens || array() === $tokens ) {
			return false;
		}
		foreach ( $tokens as $token ) {
			$initial = 1 === preg_match( '/^(?:0|0?\.?0+(?:px|rem|em|%|vw|vh|vmin|vmax|ch|ex))$/D', $token ) || ( 'min_height' === $fact && 'auto' === $token );
			if ( ! $initial ) {
				return false;
			}
		}
		return true;
	}

	public static function normalize_unconditional_layout_variants( array $form ): array {
		$graph = $form['layout_graph'] ?? null;
		if ( ! is_array( $graph ) || ! is_array( $graph['nodes'] ?? null ) || ! is_array( $graph['variants'] ?? null ) ) {
			return $form;
		}

		$nodes = array();
		foreach ( $graph['nodes'] as $index => $node ) {
			if ( is_array( $node ) && is_string( $node['id'] ?? null ) && is_array( $node['layout'] ?? null ) ) {
				$nodes[ $node['id'] ] = $index;
			}
		}
		$variants = array();
		foreach ( $graph['variants'] as $variant ) {
			$node_id = is_array( $variant ) ? $variant['node'] ?? null : null;
			$patch   = is_array( $variant ) && is_array( $variant['layout_patch'] ?? null ) ? $variant['layout_patch'] : null;
			if ( ! is_string( $node_id ) || ! isset( $nodes[ $node_id ] ) || ! is_array( $patch ) || ! self::is_unconditional_media_variant( $variant ) ) {
				$variants[] = $variant;
				continue;
			}
			$node_index = $nodes[ $node_id ];
			$layout     = $graph['nodes'][ $node_index ]['layout'];
			if ( array_intersect_key( $layout, $patch ) && array_diff_assoc( array_intersect_key( $layout, $patch ), $patch ) ) {
				$variants[] = $variant;
				continue;
			}
			$graph['nodes'][ $node_index ]['layout'] = array_merge( $layout, $patch );
			foreach ( $variant['provenance'] ?? array() as $fact ) {
				if ( ! is_array( $fact ) ) {
					continue;
				}
				$fact['condition']                             = null;
				$graph['nodes'][ $node_index ]['provenance'][] = $fact;
			}
		}
		$graph['variants']    = $variants;
		$form['layout_graph'] = $graph;
		return $form;
	}

	private static function is_unconditional_media_variant( mixed $variant ): bool {
		return is_array( $variant ) && array(
			'kind'  => 'media',
			'query' => 'all',
		) === ( $variant['condition'] ?? null );
	}

	/**
	 * Report whether a source control carries content the provider is expected to represent.
	 *
	 * Hidden inputs carry the source platform's form-handler plumbing, such as endpoint
	 * identifiers and captcha tokens, rather than content an author wrote or a visitor sees.
	 * A provider form supersedes that plumbing, so leaving hidden inputs behind is the intended
	 * conversion rather than a fidelity loss.
	 *
	 * @param string $type Normalized source control type.
	 * @internal
	 */
	public static function control_carries_authored_content( string $type ): bool {
		return 'hidden' !== $type;
	}


	/**
	 * Leave class-owned submit colours with the source stylesheet. Its rules
	 * already bind palette presets and include interaction states; restating a
	 * computed literal at overlay specificity would override both.
	 *
	 * @param array<string,mixed> $graph    Presentation graph.
	 * @param array<int,mixed>    $controls Source controls.
	 * @return array<string,mixed>
	 */
	public static function without_class_carried_submit_colors( array $graph, array $controls ): array {
		foreach ( $graph['controls'] ?? array() as $offset => $row ) {
			$control = $controls[ $row['index'] ] ?? array();
			if ( 'submit' !== ( $control['type'] ?? '' ) ) {
				continue;
			}
			$tokens = preg_split( '/\s+/', trim( (string) ( $control['class'] ?? '' ) ) );
			$tokens = false === $tokens ? array() : $tokens;
			$part   = $row['control'] ?? array();
			$facts  = self::class_carried_box_facts(
				$part['styles'] ?? array(),
				$part['provenance'] ?? array(),
				$tokens,
				array(
					'background'       => 'background',
					'background_color' => 'background-color',
					'color'            => 'color',
				),
				true
			);
			// Never split overlapping shorthand/longhand ownership: a retained
			// overlay background would still win over the source longhand.
			$backgrounds = array_intersect( array_keys( $part['styles'] ?? array() ), array( 'background', 'background_color' ) );
			if ( array_diff( $backgrounds, $facts ) ) {
				$facts = array_diff( $facts, $backgrounds );
			}
			foreach ( $facts as $fact ) {
				unset( $graph['controls'][ $offset ]['control']['styles'][ $fact ] );
			}
		}
		return $graph;
	}

	/**
	 * The text colour a provider block can own natively for one presentation role.
	 *
	 * The editor's colour control only reaches the front end when the block
	 * saves the colour itself; an overlay literal at scope specificity makes the
	 * control a no-op. A colour moves onto the block only when the overlay would
	 * have stated one plain value unconditionally: every source fact for it is
	 * unconditional, no responsive variant changes it, and no interaction
	 * state rule on the role's own source classes can change it, since a saved
	 * inline colour would outrank that state's paint. The graph's
	 * `unsupported_rules` name what such a rule sets; a rule without a row
	 * could set the colour. Anything else stays CSS.
	 *
	 * @param array<string,mixed> $graph   Presentation graph.
	 * @param int                 $index   Control index.
	 * @param string              $role    Presentation role (`label`, `control` or `group_caption`).
	 * @param array<int,string>   $tokens  Source class tokens the role's element carries.
	 * @return string|null Lowercase hex colour, or null when the colour stays CSS.
	 * @internal
	 */
	public static function native_text_color( array $graph, int $index, string $role, array $tokens ): ?string {
		$row = null;
		foreach ( is_array( $graph['controls'] ?? null ) ? $graph['controls'] : array() as $candidate ) {
			if ( is_array( $candidate ) && ( $candidate['index'] ?? null ) === $index ) {
				$row = is_array( $candidate[ $role ] ?? null ) ? $candidate[ $role ] : null;
				break;
			}
		}
		$color = self::hex_color( $row['styles']['color'] ?? null );
		if ( null === $color ) {
			return null;
		}
		foreach ( is_array( $row['provenance'] ?? null ) ? $row['provenance'] : array() as $fact ) {
			if ( is_array( $fact ) && in_array( 'color', (array) ( $fact['properties'] ?? array() ), true ) && null !== ( $fact['condition'] ?? null ) ) {
				return null;
			}
		}
		foreach ( is_array( $graph['variants'] ?? null ) ? $graph['variants'] : array() as $variant ) {
			if ( is_array( $variant ) && ( $variant['index'] ?? null ) === $index && ( $variant['role'] ?? null ) === $role && array_key_exists( 'color', is_array( $variant['style_patch'] ?? null ) ? $variant['style_patch'] : array() ) && self::hex_color( $variant['style_patch']['color'] ) !== $color ) {
				return null;
			}
		}
		$tokens    = array_values( array_filter( $tokens, static fn( string $token ): bool => '' !== $token ) );
		$colorless = array();
		foreach ( is_array( $graph['unsupported_rules'] ?? null ) ? $graph['unsupported_rules'] : array() as $rule ) {
			// A custom property can change any colour that reads it.
			if ( ! preg_grep( '/^(?:color|all|--.*)$/i', $rule['properties'] ) ) {
				$colorless[ 'unsupported_selector:' . $rule['selector'] ] = true;
			}
		}
		foreach ( is_array( $graph['diagnostics'] ?? null ) ? $graph['diagnostics'] : array() as $diagnostic ) {
			if ( ! is_string( $diagnostic ) || isset( $colorless[ $diagnostic ] ) || ! preg_match( '/:(?:hover|focus|focus-within|focus-visible|active)\b/', $diagnostic ) ) {
				continue;
			}
			foreach ( $tokens as $token ) {
				if ( preg_match( '/\.' . preg_quote( $token, '/' ) . '(?![\w-])/', $diagnostic ) ) {
					return null;
				}
			}
		}
		return $color;
	}

	/**
	 * The presentation graph without the text colour of the roles a provider
	 * block now owns natively (see native_text_color()).
	 *
	 * @param array<string,mixed>      $graph  Presentation graph.
	 * @param array<int,array<string>> $native Roles per control index whose colour is native.
	 * @return array<string,mixed>
	 * @internal
	 */
	public static function without_native_text_colors( array $graph, array $native ): array {
		foreach ( is_array( $graph['controls'] ?? null ) ? $graph['controls'] : array() as $offset => $row ) {
			foreach ( $native[ $row['index'] ?? -1 ] ?? array() as $role ) {
				unset( $graph['controls'][ $offset ][ $role ]['styles']['color'] );
			}
		}
		foreach ( is_array( $graph['variants'] ?? null ) ? $graph['variants'] : array() as $offset => $variant ) {
			if ( in_array( $variant['role'] ?? null, $native[ $variant['index'] ?? -1 ] ?? array(), true ) ) {
				unset( $graph['variants'][ $offset ]['style_patch']['color'] );
			}
		}
		return $graph;
	}

	/**
	 * Save a block's text colour as the planned palette preset that has the
	 * same value, so the colour follows Global Styles; any other colour stays
	 * a literal. Core renders the preset class for the same colour.
	 *
	 * @param array<int,mixed>    $palette Theme palette (`settings.color.palette`).
	 * @param array<string,mixed> $attrs   Block attributes.
	 * @return array<string,mixed>
	 * @internal
	 */
	public static function with_text_color( array $palette, array $attrs, string $color ): array {
		$slug = self::palette_slug( $palette, $color );
		if ( null === $slug ) {
			$attrs['style']['color']['text'] = $color;
			return $attrs;
		}
		// An inline colour the block already states would hide the preset.
		unset( $attrs['style']['color']['text'] );
		if ( empty( $attrs['style']['color'] ) ) {
			unset( $attrs['style']['color'] );
		}
		if ( empty( $attrs['style'] ) ) {
			unset( $attrs['style'] );
		}
		$attrs['textColor'] = $slug;
		return $attrs;
	}

	/**
	 * The slug of the first palette entry whose colour is the given colour,
	 * compared as hex so `#ABC` and `#aabbcc` match.
	 *
	 * @param array<int,mixed> $palette Theme palette (`settings.color.palette`).
	 * @internal
	 */
	public static function palette_slug( array $palette, string $color ): ?string {
		$color = self::hex_color( $color );
		foreach ( null === $color ? array() : $palette as $entry ) {
			if ( is_array( $entry ) && is_string( $entry['slug'] ?? null ) && '' !== $entry['slug'] && self::hex_color( $entry['color'] ?? null ) === $color ) {
				return $entry['slug'];
			}
		}
		return null;
	}

	/** A plain opaque CSS colour as lowercase hex, or null. */
	private static function hex_color( mixed $value ): ?string {
		if ( ! is_string( $value ) ) {
			return null;
		}
		$value = strtolower( trim( $value ) );
		if ( preg_match( '/^#([0-9a-f]{3}|[0-9a-f]{6})$/D', $value, $hex ) ) {
			return 3 === strlen( $hex[1] ) ? '#' . $hex[1][0] . $hex[1][0] . $hex[1][1] . $hex[1][1] . $hex[1][2] . $hex[1][2] : $value;
		}
		if ( ! preg_match( '/^rgba?\(\s*(\d{1,3})\s*,\s*(\d{1,3})\s*,\s*(\d{1,3})\s*(?:,\s*(1|1\.0+)\s*)?\)$/D', $value, $rgb ) ) {
			return null;
		}
		$channels = array( (int) $rgb[1], (int) $rgb[2], (int) $rgb[3] );
		if ( max( $channels ) > 255 ) {
			return null;
		}
		return vsprintf( '#%02x%02x%02x', $channels );
	}

	/** Return the allocated scope, or a provisional scope for fingerprinting. */
	public static function layout_scope( array $form ): string {
		$scope = $form['layout_scope'] ?? null;
		return is_string( $scope ) && preg_match( '/^' . Static_Site_Importer_Form_Fallback_Contract::SCOPE_PATTERN . '$/D', $scope ) ? $scope : 'ssi-form-contact--0';
	}

	/** Name provider hooks by role and source position within the form scope. */
	public static function layout_node_class( string $scope, string $node ): string {
		// Preserve hooks for callers compiling an existing legacy scope.
		if ( preg_match( '/^ssi-form-[a-f0-9]{12}$/D', $scope ) ) {
			return 'ssi-node-' . substr( hash( 'sha256', $scope . "\n" . $node ), 0, 12 );
		}
		// Keep the form's identity in the hook as well as in the ancestor selector.
		// The same field index in a different form is not the same CSS destination.
		$prefix = 'ssi-form__' . str_replace( '--', '_', substr( $scope, strlen( 'ssi-form-' ) ) ) . '__';
		if ( preg_match( '/^presentation-([0-9]+)-([a-z]+)(?:-([a-z]+))?$/D', $node, $parts ) ) {
			return $prefix . $parts[2] . '-' . $parts[1] . ( isset( $parts[3] ) ? '--' . $parts[3] : '' );
		}
		return $prefix . ( str_starts_with( $node, 'control-' ) ? 'field-' . substr( $node, 8 ) : $node );
	}

	/**
	 * The layout graph reduced to the form element's own node.
	 *
	 * The readable path keeps the source markup, so the source stylesheet
	 * still owns every box fact it binds to the source form's classes. Only
	 * the form element's own facts need the overlay: the provider wrappers
	 * between the source parent and the source box hold its old slot in the
	 * parent's flex or grid layout, and the outermost one must carry the
	 * parent-referencing item sizing the parent reads.
	 *
	 * @param mixed $graph Producer computed layout graph.
	 * @return array{nodes:array<int,array<string,mixed>>,variants:array<int,array<string,mixed>>}
	 * @internal
	 */
	public static function form_item_layout_graph( mixed $graph ): array {
		$nodes = array();
		foreach ( is_array( $graph['nodes'] ?? null ) ? $graph['nodes'] : array() as $node ) {
			if ( is_array( $node ) && 'form' === ( $node['id'] ?? null ) ) {
				$nodes[] = $node;
				break;
			}
		}
		return array(
			'nodes'    => $nodes,
			'variants' => array_values( array_filter( is_array( $graph['variants'] ?? null ) ? $graph['variants'] : array(), static fn( $variant ): bool => is_array( $variant ) && 'form' === ( $variant['node'] ?? null ) ) ),
		);
	}

	/**
	 * Whether a source element fills the height of its box at any width: it
	 * states a percentage height, or grows in its parent's row or column.
	 *
	 * @param mixed  $graph Producer layout graph.
	 * @param string $id    Layout node id.
	 */
	public static function fills_its_box( mixed $graph, string $id ): bool {
		$facts = array();
		foreach ( is_array( $graph ) ? $graph['nodes'] ?? array() : array() as $node ) {
			if ( ( $node['id'] ?? null ) === $id ) {
				$facts[] = $node['layout'] ?? array();
			}
		}
		foreach ( is_array( $graph ) ? $graph['variants'] ?? array() : array() as $variant ) {
			if ( ( $variant['node'] ?? null ) === $id ) {
				$facts[] = $variant['layout_patch'] ?? array();
			}
		}
		foreach ( $facts as $layout ) {
			if ( str_ends_with( (string) ( $layout['height'] ?? '' ), '%' ) || str_ends_with( (string) ( $layout['min_height'] ?? '' ), '%' )
				|| 0.0 < (float) ( $layout['flex_grow'] ?? 0 ) || 1 === preg_match( '/^(?:auto|0*[1-9]|0*\.0*[1-9])/', (string) ( $layout['flex'] ?? '' ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The item facts of a provider form that replaces one wrapper inside the
	 * source form: that wrapper's own, since the provider container is the
	 * item of the source row now.
	 *
	 * @param array<string,mixed> $graph Producer layout graph.
	 * @param array<string,mixed> $slot  Replaced wrapper's layout node.
	 * @param string              $hook  Selector suffix of the wrapper inside the provider form.
	 * @return array{nodes:array<int,array<string,mixed>>,variants:array<int,array<string,mixed>>}
	 */
	public static function slot_item_layout_graph( array $graph, array $slot, string $hook ): array {
		// Size limits are element presentation, not layout, in the producer graph.
		$limits   = array_flip( array( 'min_width', 'max_width' ) );
		$variants = array();
		foreach ( $graph['variants'] ?? array() as $variant ) {
			if ( $slot['id'] === $variant['node'] ) {
				$variants[] = array( 'node' => 'form' ) + $variant;
			}
		}
		foreach ( $slot['presentation']['variants'] ?? array() as $variant ) {
			$patch = array_intersect_key( $variant['styles'] ?? array(), $limits );
			if ( array() !== $patch ) {
				$variants[] = array(
					'node'         => 'form',
					'condition'    => $variant['condition'] ?? null,
					'layout_patch' => $patch,
				);
			}
		}
		return array(
			'nodes'    => array(
				array(
					'id'     => 'form',
					'layout' => $slot['layout'] + array_intersect_key( $slot['presentation']['styles'] ?? array(), $limits ),
					'box'    => $hook,
				),
			),
			'variants' => $variants,
		);
	}

	/**
	 * Whether a margin fact was captured through a sibling-combinator rule.
	 *
	 * A sibling-stacking utility (Tailwind's `space-y-*`) is authored as
	 * `.x > :not([hidden]) ~ :not([hidden])`, so it lands on every flat control
	 * after the first. Only the combinator is looked at, never a class name.
	 *
	 * @param mixed $provenance
	 * @internal
	 */
	public static function has_sibling_combinator_margin( $provenance ): bool {
		foreach ( is_array( $provenance ) ? $provenance : array() as $entry ) {
			if ( ! is_array( $entry ) || ! is_string( $entry['selector'] ?? null ) || ! is_array( $entry['properties'] ?? null ) ) {
				continue;
			}
			$has_margin = false;
			foreach ( $entry['properties'] as $property ) {
				$has_margin = $has_margin || ( is_string( $property ) && str_starts_with( $property, 'margin' ) );
			}
			if ( ! $has_margin ) {
				continue;
			}
			// Drop attribute selectors and functional arguments, where `~` and `+`
			// are not combinators (`[a~=b]`, `:nth-child(2n+1)`).
			$selector = preg_replace( '/\[[^\]]*\]/', '', $entry['selector'] );
			do {
				$selector = preg_replace( '/\([^()]*\)/', '', (string) $selector, -1, $count );
			} while ( $count > 0 );
			if ( 1 === preg_match( '/[~+]/', (string) $selector ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether source provenance proves every listed CSS property.
	 *
	 * A fact proves a property when it names a safe source path, a SHA-256
	 * source digest and the property, under the given condition. Selector
	 * evidence is required unless the caller proves facts by source alone.
	 *
	 * @param mixed             $facts            Provenance rows.
	 * @param array|null        $condition        Condition the fact must carry.
	 * @param array<int,string> $properties       CSS properties that must all be proven.
	 * @param bool              $require_selector Whether the fact must name its selector.
	 * @param bool              $any_condition    Whether a fact under any condition proves.
	 * @internal
	 */
	public static function has_source_fact( mixed $facts, ?array $condition, array $properties, bool $require_selector = true, bool $any_condition = false ): bool {
		foreach ( is_array( $facts ) ? $facts : array() as $fact ) {
			if ( ! is_array( $fact ) || ( ! $any_condition && ( $fact['condition'] ?? null ) !== $condition ) || ! is_string( $fact['source_path'] ?? null ) || ! is_string( $fact['source_sha256'] ?? null ) || 1 !== preg_match( '/^[a-f0-9]{64}$/D', $fact['source_sha256'] ) || ( $require_selector && ! is_string( $fact['selector'] ?? null ) ) ) {
				continue;
			}
			if ( ! array_diff( $properties, $fact['properties'] ?? array() ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @return array<int,string> A topology node's non-empty source class tokens.
	 *
	 * @internal
	 */
	public static function class_tokens( mixed $node ): array {
		$tokens = preg_split( '/\s+/', trim( (string) ( is_array( $node ) ? ( $node['class'] ?? '' ) : '' ) ) );
		return false === $tokens ? array() : array_values( array_filter( $tokens ) );
	}

	/**
	 * A control's lowercased type, falling back to its tag when asked.
	 *
	 * @internal
	 */
	public static function control_type( mixed $control, bool $tag_fallback = true ): string {
		return strtolower( trim( (string) ( $control['type'] ?? ( $tag_fallback ? $control['tag'] ?? '' : '' ) ) ) );
	}
}
